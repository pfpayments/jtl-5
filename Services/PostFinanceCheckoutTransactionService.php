<?php declare(strict_types=1);

namespace Plugin\jtl_postfinancecheckout\Services;

use JTL\Alert\Alert;
use JTL\Cart\CartItem;
use JTL\Catalog\Product\EigenschaftWert;
use JTL\Checkout\Bestellung;
use JTL\Checkout\OrderHandler;
use JTL\Checkout\StockUpdater;
use JTL\Checkout\Zahlungsart;
use JTL\DB\ReturnType;
use JTL\Helpers\Tax;
use JTL\Mail\Mail\Mail;
use JTL\Mail\Mailer;
use JTL\Plugin\Payment\Method;
use JTL\Session\Frontend;
use JTL\Shop;
use Plugin\jtl_postfinancecheckout\PostFinanceCheckoutHelper;
use stdClass;
use PostFinanceCheckout\Sdk\ApiClient;
use PostFinanceCheckout\Sdk\ApiException;
use PostFinanceCheckout\Sdk\Model\{AddressCreate,
  CreationEntityState,
  CriteriaOperator,
  EntityQuery,
  EntityQueryFilter,
  EntityQueryFilterType,
  Gender,
  LineItemCreate,
  LineItemType,
  RefundState,
  TaxCreate,
  Transaction,
  TransactionCreate,
  TransactionInvoice,
  TransactionInvoiceState,
  TransactionPending,
  TransactionState,
  WebhookListener,
  WebhookListenerCreate,
  WebhookUrl,
  WebhookUrlCreate,};

class PostFinanceCheckoutTransactionService
{
    private const MAX_RETRIES = 12;
    private const PAUSE_DURATION = 5;
    public const LET_SYNC_TO_WAWI = 'N';
    public const NOT_SYNC_TO_WAWI = 'Y';

    /**
     * Portal states a transaction never comes back from. Only these may cancel the
     * JTL order behind the transaction.
     */
    public const TERMINAL_FAILURE_STATES = [
        TransactionState::FAILED,
        TransactionState::DECLINE,
        TransactionState::VOIDED,
    ];

    /**
     * States in which nothing can have been paid yet, so the shop may still roll its
     * own order back. PENDING means the transaction was never confirmed, CONFIRMED
     * that the customer has not submitted a payment at the portal. A customer who
     * reaches the failure page with one of these is back in the shop with an unpaid
     * order, and the checkout cannot reuse a confirmed transaction - it starts a new
     * one, with a new order - so the old order would stay open forever. PROCESSING is
     * deliberately not here: the portal sets it once the payment is being processed,
     * and it can still succeed afterwards.
     */
    public const ROLLBACK_SAFE_STATES = [
        TransactionState::PENDING,
        TransactionState::CONFIRMED,
    ];

    /**
     * The state in which the portal has settled the payment for good. Only such a
     * transaction may be treated as a finished, paid order.
     */
    public const PAYMENT_SETTLED_STATES = [
        TransactionState::FULFILL,
    ];

    /**
     * States in which the portal has taken the payment over but has not settled it
     * yet. It can still turn into a payment or into a failure, so the shop may
     * neither cancel it nor send the customer back to pick a payment method again -
     * all it can do is say that the payment is being processed.
     */
    public const PAYMENT_IN_PROGRESS_STATES = [
        TransactionState::PROCESSING,
        TransactionState::AUTHORIZED,
        TransactionState::COMPLETED,
    ];

    /**
     * @var ApiClient $apiClient
     */
    protected ApiClient $apiClient;

    /**
     * @var $spaceId
     */
    protected $spaceId;

    /**
     * @var $spaceViewId
     */
    protected $spaceViewId;

    /**
     * @var $plugin
     */
    protected $plugin;

    /**
     * @var $mailService
     *      The email service.
     *
     * @see \Plugin\jtl_postfinancecheckout\Services\PostFinanceCheckoutMailService
     */
    protected $mailService;

    public function __construct(ApiClient $apiClient, $plugin)
    {
        $config = PostFinanceCheckoutHelper::getConfigByID($plugin->getId());
        $spaceId = $config[PostFinanceCheckoutHelper::SPACE_ID];

        $this->plugin = $plugin;
        $this->apiClient = $apiClient;
        $this->spaceId = $spaceId;
        $this->spaceViewId = $config[PostFinanceCheckoutHelper::SPACE_VIEW_ID];

        $mailer = Shop::Container()->get(Mailer::class);
        $mail = new Mail();
        $db = Shop::Container()->getDB();
        $this->mailService = new PostFinanceCheckoutMailService($mailer, $mail, $db, $config);
    }

    /**
     * @param Bestellung $order
     * @return Transaction
     */
    public function createTransaction(Bestellung $order): Transaction
    {
        $transactionPayload = new TransactionCreate();
        $currency = $_SESSION['Waehrung']->getCode() ?? $_SESSION['cWaehrungName'];
        $transactionPayload->setCurrency($currency);
        $transactionPayload->setLanguage(PostFinanceCheckoutHelper::getLanguageString());
        $transactionPayload->setLineItems($this->getLineItems($order->Positionen));

        // GDPR mode: the transaction must not include any customer data until it is confirmed
        $gdprMode = $this->isGdprModeEnabled();
        if (!$gdprMode) {
            $transactionPayload->setBillingAddress($this->createBillingAddress());
            $transactionPayload->setShippingAddress($this->createShippingAddress());
        }

        $transactionPayload->setMetaData([
            'spaceId' => $this->spaceId,
        ]);

        if (!empty($this->spaceViewId)) {
            $transactionPayload->setSpaceViewId($this->spaceViewId);
        }
        $transactionPayload->setAutoConfirmationEnabled(getenv('POSTFINANCECHECKOUT_AUTOCONFIRMATION_ENABLED') ?: false);

        $successUrl = PostFinanceCheckoutHelper::getPluginPageUrl('thank-you-page');
        $failedUrl = PostFinanceCheckoutHelper::getPluginPageUrl('fail-page');

        $transactionPayload->setSuccessUrl($successUrl)
            ->setFailedUrl($failedUrl);

        if (!$gdprMode) {
            $customer = $_SESSION['Kunde'];
            $customerEmail = $this->sanitizeAddressField($customer->cMail ?? '', 254) ?? '';
            $customerId = $customer->kKunde ?? '';

            $transactionPayload->setCustomerEmailAddress($customerEmail)
                ->setCustomerId($customerId);
        }

        $createdTransaction = $this->apiClient->getTransactionService()->create($this->spaceId, $transactionPayload);

        return $createdTransaction;
    }

    /**
     * @param Transaction $transaction
     * @return void
     */
    public function confirmTransaction(Transaction $pendingTransaction): void
    {
        $transactionId = $pendingTransaction->getId();
        $lineItems = $this->getLineItems($_SESSION['Warenkorb']->PositionenArr);
        $pendingTransaction->setLineItems($lineItems);
        $pendingTransaction->setCurrency($_SESSION['cWaehrungName']);
        $pendingTransaction->setLanguage(PostFinanceCheckoutHelper::getLanguageString());
        $pendingTransaction->setBillingAddress($this->createBillingAddress());
        $pendingTransaction->setShippingAddress($this->createShippingAddress());

        if ($this->isGdprModeEnabled()) {
            // GDPR mode: we send customer data only after a transaction is confirmed.
            $this->applyCustomerData($pendingTransaction);
        }

        $obj = Shop::Container()->getDB()->selectSingleRow('tzahlungsart', 'kZahlungsart', (int)$_SESSION['AktiveZahlungsart']);
        $createOrderAfterPayment = (int)$obj->nWaehrendBestellung ?? 1;
        $orderReferenceNumber = null;

        $order = new \stdClass();
        $order->transaction_id = $transactionId;
        $order->payment_method = $_SESSION['possiblePaymentMethodName'];
        $order->space_id = $this->spaceId;
        $order->state = TransactionState::PENDING;
        $order->created_at = date('Y-m-d H:i:s');

        if ($createOrderAfterPayment === 1) {
            if ($this->isPreventFromDuplicatedOrders()) {
                [$orderNr, $orderReferenceNumber] = PostFinanceCheckoutHelper::createOrderNo();
                $transactionByOrderReference = $this->getTransactionByOrderReference($orderNr);

                if ($transactionByOrderReference) {
                    [$orderNr, $orderReferenceNumber] = PostFinanceCheckoutHelper::createOrderNo();
                    $pendingTransaction->setVersion($pendingTransaction->getVersion() + 1);
                    $pendingTransaction->setMerchantReference($orderNr);
                    $this->apiClient->getTransactionService()->update($this->spaceId, $pendingTransaction);
                }
            } else {
                [$orderNr, $orderReferenceNumber] = PostFinanceCheckoutHelper::createOrderNo(false);
            }

            $orderHandler = new OrderHandler(Shop::Container()->getDB(), Frontend::getCustomer(), Frontend::getCart());

            // We create order and add all required related data to it with fuelleBestellung
            $orderData = $orderHandler->finalizeOrder($orderNr, false);
            $orderData->fuelleBestellung(true);

            $orderId = (int) $orderData->kBestellung;
            // We tell to wawi do not synchronise it, because it's not paid yet. Wawi do not have pending state, so, we have to tell that it's already synchronised.
            // Later, when payment is accepted, we change the flag to N and ask Wawi to synchronise it.
            PostFinanceCheckoutHelper::log("confirmTransaction: Order $orderId created. Setting cAbgeholt to NOT_SYNC_TO_WAWI ('" . self::NOT_SYNC_TO_WAWI . "').");
            $this->updateWawiSyncFlag($orderId, self::NOT_SYNC_TO_WAWI);
            $order->data = json_encode([]);
            $order->order_id = $orderId;
        } else {
            $orderId = $_SESSION['kBestellung'] ?? $_SESSION['oBesucher']->kBestellung;
            $orderNr = $_SESSION['BestellNr'] ?? null;
            $order->data = json_encode((array)$order);
            $order->order_id = $orderId;
        }
        $this->createLocalPostFinanceCheckoutTransaction((string)$transactionId, (array)$order);

        $pendingTransaction->setMetaData([
            'orderId' => $orderId,
            'spaceId' => $this->spaceId,
            'orderAfterPayment' => $createOrderAfterPayment,
            'order_nr' => $orderNr,
            'order_no' => $orderReferenceNumber
        ]);

        $pendingTransaction->setMerchantReference($orderNr);
        $successUrl = PostFinanceCheckoutHelper::getPluginPageUrl('thank-you-page');
        $failedUrl = PostFinanceCheckoutHelper::getPluginPageUrl('fail-page');

        $pendingTransaction->setSuccessUrl($successUrl . '?tID=' . $transactionId);
        $pendingTransaction->setFailedUrl($failedUrl . '?tID=' . $transactionId);

        $integration = PostFinanceCheckoutHelper::getIntegrationType($this->plugin->getId());
        if ($integration === PostFinanceCheckoutHelper::INTEGRATION_TYPE_PAYMENT_PAGE) {
            $paymentMethodConfiguration = $this->getTransactionPaymentMethod($pendingTransaction->getId(), $this->spaceId);
            if ($paymentMethodConfiguration) {
                $pendingTransaction->setAllowedPaymentMethodConfigurations([$paymentMethodConfiguration->getId()]);
            }
        }

        try {
            $this->apiClient->getTransactionService()
                ->confirm($this->spaceId, $pendingTransaction);
        } catch (ApiException $e) {
            // The JTL order and the local transaction record were created above
            // before the API call. If confirm fails (e.g. HTTP 442 from server-side
            // address validation), the customer never reaches the payment page and
            // no webhook will ever flip the order out of NOT_SYNC_TO_WAWI — leaving
            // the order stranded. Cancel it explicitly so stock is restored and the
            // order is removed via the native payment-method flow.
            PostFinanceCheckoutHelper::log(
                'confirmTransaction: confirm() failed for transaction ' . $transactionId
                . ' (HTTP ' . $e->getCode() . '): ' . $e->getMessage()
                . '. Rolling back order ' . ($orderId ?? 'n/a') . '.'
            );
            if ($createOrderAfterPayment === 1 && !empty($orderId)) {
                // The fail page runs cancelOrderOnce() again next; it is idempotent.
                $this->cancelOrderAfterConfirmFailure((int)$orderId);
            }
            $this->updateLocalPostFinanceCheckoutTransaction((string)$transactionId, TransactionState::FAILED);
            throw $e;
        }

        if ($createOrderAfterPayment === 1) {
            $this->updateLocalPostFinanceCheckoutTransaction((string)$transactionId);
        }
    }

    /**
     * @return bool
     */
    public function isGdprModeEnabled(): bool
    {
        return PostFinanceCheckoutHelper::isGdprModeEnabled($this->plugin->getId());
    }

    /**
     * Sets the customer's e-mail address and ID on the transaction. Only needed in
     * GDPR mode.
     *
     * @param Transaction|TransactionPending $transaction
     * @return void
     */
    private function applyCustomerData($transaction): void
    {
        $customer = $_SESSION['Kunde'] ?? null;

        $customerEmail = $this->sanitizeAddressField($customer->cMail ?? null, 254);
        if (!empty($customerEmail)) {
            $transaction->setCustomerEmailAddress($customerEmail);
        }

        $customerId = $customer->kKunde ?? null;
        if (!empty($customerId)) {
            $transaction->setCustomerId((string)$customerId);
        }
    }

    /**
     * Cancel a JTL order that was created during confirmTransaction but whose
     * matching Wallee transaction never reached the CONFIRMED state. Mirrors the
     * failed_payment.php recovery path.
     */
    private function cancelOrderAfterConfirmFailure(int $orderId): void
    {
        try {
            $this->cancelOrderOnce($orderId);
        } catch (\Throwable $t) {
            PostFinanceCheckoutHelper::log(
                'cancelOrderAfterConfirmFailure: failed to cancel order ' . $orderId
                . ': ' . $t->getMessage()
            );
        }
    }

    /**
     * @param string $orderNr
     * @return array
     */
	protected function getTransactionByOrderReference(string $orderNr): array
	{
        $entityQueryFilter = (new EntityQueryFilter())
            ->setType(EntityQueryFilterType::_AND)
            ->setChildren([
            $this->getEntityFilter('merchantReference', $orderNr),
        ]);

        $query = (new EntityQuery())->setFilter($entityQueryFilter);

        return $this->apiClient->getTransactionService()->search($this->spaceId, $query);
	}

    /**
     * Creates and returns a new entity filter.
     *
     * @param string $fieldName
     * @param        $value
     * @param string $operator
     *
     * @return \PostFinanceCheckout\Sdk\Model\EntityQueryFilter
     */
    protected function getEntityFilter(string $fieldName, $value, string $operator = CriteriaOperator::EQUALS): EntityQueryFilter
    {
        /** @noinspection PhpParamsInspection */
        return (new EntityQueryFilter())
            ->setType(EntityQueryFilterType::LEAF)
            ->setOperator($operator)
            ->setFieldName($fieldName)
            ->setValue($value);
    }

    /**
     * @param int $transactionId
     * @param bool $withCustomerData
     * @return void
     */
    public function updateTransaction(int $transactionId, bool $withCustomerData = false)
    {
        $pendingTransaction = new TransactionPending();
        $transaction = $this->getTransactionFromPortal($transactionId);

        if (empty($transaction) || empty($transaction->getVersion()) || $transaction->getState() !== TransactionState::PENDING) {
          $_SESSION['transactionId'] = null;
          $translations = PostFinanceCheckoutHelper::getTranslations($this->plugin->getLocalization(), [
            'jtl_postfinancecheckout_transaction_timeout',
            ]);

            Shop::Container()->getAlertService()->addAlert(
            Alert::TYPE_ERROR,
            $translations['jtl_postfinancecheckout_transaction_timeout'],
            'updateTransaction_transaction_timeout'
            );

            $linkHelper = Shop::Container()->getLinkService();
            \header('Location: ' . $linkHelper->getStaticRoute('bestellvorgang.php') . '?editZahlungsart=1');
            exit;
        }

        $pendingTransaction->setId($transactionId);
        $pendingTransaction->setVersion($transaction->getVersion());

        $lineItems = $this->getLineItems($_SESSION['Warenkorb']->PositionenArr);
        $pendingTransaction->setLineItems($lineItems);

        $pendingTransaction->setCurrency($_SESSION['cWaehrungName']);
        $pendingTransaction->setLanguage(PostFinanceCheckoutHelper::getLanguageString());

        $gdprMode = $this->isGdprModeEnabled();
        if (!$gdprMode || $withCustomerData) {
            $pendingTransaction->setBillingAddress($this->createBillingAddress());
            $pendingTransaction->setShippingAddress($this->createShippingAddress());
        }
        if ($gdprMode && $withCustomerData) {
            $this->applyCustomerData($pendingTransaction);
        }

        return $this->apiClient->getTransactionService()
            ->update($this->spaceId, $pendingTransaction);
    }

    /**
     * @param string $transactionId
     * @param int $spaceId
     * @return mixed|null
     */
    public function getTransactionPaymentMethod(int $transactionId, string $spaceId)
    {
        $possiblePaymentMethods = $this->apiClient
            ->getTransactionService()
            ->fetchPaymentMethods(
                $spaceId,
                $transactionId,
                'iframe'
            );

        $paymentMethod = $_SESSION['Zahlungsart'] ?? null;
        if ($paymentMethod) {
            $chosenPaymentMethod = \strtolower($_SESSION['Zahlungsart']->cModulId);
        } else {
            $paymentMethodEntity = new Zahlungsart((int)$_SESSION['AktiveZahlungsart']);
            $chosenPaymentMethod = \strtolower($paymentMethodEntity->cModulId);
        }

        foreach ($possiblePaymentMethods as $possiblePaymentMethod) {
            if (PostFinanceCheckoutHelper::PAYMENT_METHOD_PREFIX . '_' . $possiblePaymentMethod->getId() === $chosenPaymentMethod) {
                return $possiblePaymentMethod;
            }
        }

        return null;
    }

    public function completePortalTransaction($transactionId): void
    {
        $this->apiClient
            ->getTransactionCompletionService()
            ->completeOnline($this->spaceId, $transactionId);
    }

    public function cancelPortalTransaction($transactionId): void
    {
        $this->apiClient
            ->getTransactionVoidService()
            ->voidOnline($this->spaceId, $transactionId);
    }

    /**
     * A transaction in one of the terminal failure states will never turn into a
     * payment, so the order behind it can be cancelled. Every other state -
     * PENDING, CONFIRMED, PROCESSING, AUTHORIZED, COMPLETED, FULFILL - may still
     * end up paid and must be left alone.
     *
     * @param Transaction|null $transaction
     * @return bool
     */
    public function isTerminallyFailed(?Transaction $transaction): bool
    {
        if ($transaction === null) {
            return false;
        }

        return in_array($transaction->getState(), self::TERMINAL_FAILURE_STATES, true);
    }

    /**
     * Whether the portal has settled the payment. Such a transaction belongs to a
     * finished, paid order no matter which page the customer ended up on, so the
     * shop has to treat it as a success.
     *
     * @param Transaction|null $transaction
     * @return bool
     */
    public function isPaymentSettled(?Transaction $transaction): bool
    {
        if ($transaction === null) {
            return false;
        }

        return in_array($transaction->getState(), self::PAYMENT_SETTLED_STATES, true);
    }

    /**
     * Whether the portal has the payment in hand but has not settled it yet. The
     * checkout is over for the customer either way - a payment that fails later is
     * rolled back by the webhook, not by a page the customer happened to open - but
     * the order is not paid yet, so it must not be presented as such.
     *
     * @param Transaction|null $transaction
     * @return bool
     */
    public function isPaymentInProgress(?Transaction $transaction): bool
    {
        if ($transaction === null) {
            return false;
        }

        return in_array($transaction->getState(), self::PAYMENT_IN_PROGRESS_STATES, true);
    }

    /**
     * The shop's own order confirmation URL for an order, or null while the order
     * has no confirmation id - without it there is nothing to show the customer.
     *
     * @param int $orderId
     * @return string|null
     */
    public function getOrderConfirmationUrl(int $orderId): ?string
    {
        $orderConfirmationId = Shop::Container()->getDB()->select('tbestellid', 'kBestellung', $orderId);
        $controlId = (string)($orderConfirmationId->cId ?? '');
        if ($controlId === '') {
            return null;
        }

        return Shop::Container()->getLinkService()->getStaticRoute('bestellabschluss.php') . '?i=' . $controlId;
    }

    /**
     * Decides whether the order behind a transaction may be cancelled. A terminal
     * failure state means the payment will never arrive, and a state in which nothing
     * has been paid yet means the customer is back in the shop with an order that can
     * only ever be paid through a transaction the checkout is about to drop.
     * Everything from PROCESSING on may still turn into a payment and has to be left
     * alone.
     *
     * @param Transaction|null $transaction
     * @return bool
     */
    public function mayCancelUnpaidOrder(?Transaction $transaction): bool
    {
        if ($transaction === null) {
            return false;
        }

        return $this->isTerminallyFailed($transaction)
            || in_array($transaction->getState(), self::ROLLBACK_SAFE_STATES, true);
    }

    /**
     * @param $transactionId
     * @return Transaction|null
     */
    public function getTransactionFromPortal($transactionId): ?Transaction
    {
        return $this->apiClient
            ->getTransactionService()
            ->read($this->spaceId, $transactionId);
    }

    /**
     * @param string $transactionId
     * @return TransactionInvoice|null
     */
    public function getTransactionInvoiceFromPortal(string $transactionId): ?TransactionInvoice
    {
        return $this->apiClient
            ->getTransactionInvoiceService()
            ->read($this->spaceId, $transactionId);
    }

    public function fetchPossiblePaymentMethods(string $transactionId)
    {
        return $this->apiClient->getTransactionService()
            ->fetchPaymentMethods($this->spaceId, $transactionId, 'iframe');
    }

    public function updateTransactionStatus($transactionId, $newStatus)
    {
        Shop::Container()
            ->getDB()->update(
                'postfinancecheckout_transactions',
                ['transaction_id'],
                [$transactionId],
                (object)['state' => $newStatus]
            );
    }

    /**
     * @param string $transactionId
     * @return stdClass|null
     */
    public function getLocalPostFinanceCheckoutTransactionById(string $transactionId): ?\stdClass
    {
        return Shop::Container()->getDB()->getSingleObject(
            'SELECT * FROM postfinancecheckout_transactions WHERE transaction_id = :transaction_id ORDER BY id DESC LIMIT 1',
            ['transaction_id' => $transactionId]
        );
    }

    /**
     * @param string $transactionId
     * @return void
     */
    public function downloadInvoice(string $transactionId): void
    {
        $document = $this->apiClient->getTransactionService()->getInvoiceDocument($this->spaceId, $transactionId);
        if ($document) {
            $this->downloadDocument($document);
        }
    }

    /**
     * @param string $transactionId
     * @return void
     */
    public function downloadPackagingSlip(string $transactionId): void
    {
        $document = $this->apiClient->getTransactionService()->getPackingSlip($this->spaceId, $transactionId);
        if ($document) {
            $this->downloadDocument($document);
        }
    }

    /**
     * @param array $products
     * @return array
     */
    public function getLineItems(array $products): array
    {
        $lineItems = [];
        foreach ($products as $product) {
            switch ($product->nPosTyp) {
                case \C_WARENKORBPOS_TYP_VERSANDPOS:
                    $lineItems [] = $this->createLineItemShippingItem($product);
                    break;

                case \C_WARENKORBPOS_TYP_ARTIKEL:
                case \C_WARENKORBPOS_TYP_KUPON:
                case \C_WARENKORBPOS_TYP_GUTSCHEIN:
                case \C_WARENKORBPOS_TYP_ZAHLUNGSART:
                case \C_WARENKORBPOS_TYP_VERSANDZUSCHLAG:
                case \C_WARENKORBPOS_TYP_NEUKUNDENKUPON:
                case \C_WARENKORBPOS_TYP_NACHNAHMEGEBUEHR:
                case \C_WARENKORBPOS_TYP_VERSAND_ARTIKELABHAENGIG:
                case \C_WARENKORBPOS_TYP_VERPACKUNG:
                case \C_WARENKORBPOS_TYP_GRATISGESCHENK:
                default:
                    $isDiscount = false;
                    if (\in_array($product->nPosTyp, [
                        \C_WARENKORBPOS_TYP_KUPON
                    ], true)) {
                        $isDiscount = true;
                    }
                    $lineItems[] = $this->createLineItemProductItem($product, $isDiscount);
            }
        }

        if ($_SESSION['Bestellung']->GuthabenNutzen ?? 0 === 1) {
            if ($_SESSION['Bestellung']->fGuthabenGenutzt > 0) {
                $product = new CartItem();
                $product->cName = 'Voucher';
                $product->cArtNr = 'voucher-customer-credit';
                $product->nAnzahl = 1;
                $product->fPreis = $_SESSION['Bestellung']->fGuthabenGenutzt;

                $lineItems[] = $this->createLineItemProductItem($product, true, true);
            }
        }

        return $lineItems;
    }

    /**
     * @param string $transactionId
     * @param array $orderData
     * @return void
     */
    public function createLocalPostFinanceCheckoutTransaction(string $transactionId, array $orderData, $state = TransactionState::PENDING): void
    {
        $newTransaction = new \stdClass();
        $newTransaction->transaction_id = $transactionId;
        $newTransaction->data = json_encode($orderData);
        $newTransaction->payment_method = $orderData['payment_method'];
        $newTransaction->order_id = $orderData['order_id'];
        $newTransaction->space_id = $this->spaceId;
        $newTransaction->state = $state;
        $newTransaction->created_at = date('Y-m-d H:i:s');

        Shop::Container()->getDB()->delete('postfinancecheckout_transactions', 'transaction_id', $transactionId);
        Shop::Container()->getDB()->insert('postfinancecheckout_transactions', $newTransaction);
    }

    /**
     * @param string $transactionId
     * @param Bestellung $order
     * @param Transaction $transaction
     * @return void
     */
    public function addIncomingPayment(string $transactionId, Bestellung $order, Transaction $transaction): void
    {
        $orderId = (int)$order->kBestellung;
        if ($orderId === 0) {
            return;
        }
        $this->updateTransactionStatus($transactionId, TransactionState::FULFILL);

        $portalTransaction = $this->getTransactionFromPortal($transactionId);
        if ($portalTransaction->getState() === TransactionState::FULFILL) {
            // tzahlungseingang - table name of incomming payments
            // kBestellung - table field which represents order ID
            $incomingPaymentCheck = Shop::Container()->getDB()->selectSingleRow('tzahlungseingang', 'kBestellung', $orderId);
            // We check if there's record for incomming payment for current order
            if (!empty($incomingPaymentCheck->kZahlungseingang)) {
                return;
            }

            $paymentMethodEntity = new Zahlungsart((int)$order->kZahlungsart);
            $moduleId = $paymentMethodEntity->cModulId ?? '';
            $paymentMethod = new Method($moduleId);
            $paymentMethod->setOrderStatusToPaid($order);
            $incomingPayment = new \stdClass();
            $incomingPayment->fBetrag = $transaction->getAuthorizationAmount();
            $incomingPayment->cISO = $transaction->getCurrency();
            $incomingPayment->cZahlungsanbieter = $order->cZahlungsartName;
            $incomingPayment->cHinweis = $transactionId;
            $paymentMethod->addIncomingPayment($order, $incomingPayment);

            // At this stage, the transaction goes directly to fulfill, so it's also authorized.
            // Even when the sendEmail is invoked here, the email will be or not sent according to several conditions.
            $this->sendEmail($orderId, 'fulfill');
        } else {
            Shop::Container()->getLogService()->error('addIncomingPayment payment was not created, because transaction was not in FULFILL status. TransactionId: ' . $transactionId);
        }
    }

    /**
     * @param string $transactionId
     * @param array $orderData
     * @return void
     */
    public function updateLocalPostFinanceCheckoutTransaction(string $transactionId, $state = null, $orderId = null): void
    {
        if ($state === null) {
            $state = TransactionState::PROCESSING;
        }

        $data = [
            'state' => $state,
            'space_id' => $this->spaceId,
            'updated_at' => date('Y-m-d H:i:s')
        ];

        $paymentMethodName = $_SESSION['possiblePaymentMethodName'];
        if ($paymentMethodName) {
            $data['payment_method'] = $paymentMethodName;
        }

        if ($orderId) {
            $data['order_id'] = $orderId;
        }

        Shop::Container()
            ->getDB()->update(
                'postfinancecheckout_transactions',
                ['transaction_id'],
                [$transactionId],
                (object)$data
            );
    }

    private function downloadDocument($document)
    {
        $filename = preg_replace('/[\x00-\x1F\x7F-\xFF]/', '_', $document->getTitle()) . '.pdf';
        $filedata = base64_decode($document->getData());
        header('Content-Description: File Transfer');
        header('Content-Type: ' . $document->getMimeType());
        header('Content-Disposition: attachment; filename=' . $filename);
        header('Content-Transfer-Encoding: binary');
        header('Expires: 0');
        header('Cache-Control: must-revalidate');
        header('Pragma: public');
        header('Content-Length: ' . strlen($filedata));
        ob_clean();
        flush();
        echo $filedata;
    }

    /**
     * @param CartItem $productData
     * @return LineItemCreate
     */
    private function createLineItemProductItem(CartItem $productData, $isDiscount = false, $isCustomerCredit = false): LineItemCreate
    {
        $lineItem = new LineItemCreate();
        $name = \is_array($productData->cName) ? $productData->cName[$_SESSION['cISOSprache']] : $productData->cName;
        $name = $this->fitToLength(html_entity_decode($name), 150, 1, $productData->cArtNr ?: 'Product');
        $lineItem->setName($name);

        $slug = strtolower(str_replace([' ', '+', '%', '[', ']', '=>'], ['-', '', '', '', '', '-'], $name));
        $slug = preg_replace('/-+/', '-', $slug);
        $slug = trim($slug, '-');

        $uniqueName = $productData->cArtNr ?: $slug;
        $uniqueProperty = $productData->cUnique ?? null;
        if ($uniqueProperty !== null) {
            $uniqueName .= '_' . $productData->cUnique;
        }
        $attributes = $productData->WarenkorbPosEigenschaftArr ?? [];
        if ($isDiscount || $productData->nPosTyp === \C_WARENKORBPOS_TYP_GUTSCHEIN) {
            $uniqueName = $uniqueName . '_' . rand(1, 99999);
        } elseif ($attributes) {
            foreach ($attributes as $attribute) {
                if (strpos(strtolower($attribute->cTyp), 'freifeld') === false) {
                    continue;
                }

                // If there's custom attribute with type TEXT (for example merchant adds his name to be printed on Jacket)
                // them this custom text will be slugified and added to unique id
                // cEigenschaftName - array of attribute name by language
                // cEigenschaftWertName - array of attribute values by language
                $attributeName = strtolower(current($attribute->cEigenschaftName));
                $attributeValue = strtolower($this->slugify((string)current($attribute->cEigenschaftWertName)));
                $uniqueName .= '_' . $attributeName . '_' . $attributeValue;
            }
        }

        $lineItem->setUniqueId($this->fitToLength($uniqueName, 200, 1, 'product'));
        $lineItem->setSku($this->fitToLength((string) $productData->cArtNr ?? '', 200, 1, 'product'));
        $lineItem->setQuantity($productData->nAnzahl);

        $currencyFactor = Frontend::getCurrency()->getConversionFactor();

        if (!$isCustomerCredit) {
            // fPreis is price, nAnzahl is quantity
            $priceDecimal = Tax::getGross(
                $productData->fPreis * $productData->nAnzahl,
                CartItem::getTaxRate($productData)
            );
            $priceDecimal *= $currencyFactor;
            $priceDecimal = (float)number_format($priceDecimal, 2, '.', '');
        } else {
            // For customer credit - do not apply taxes
            $priceDecimal = $productData->fPreis * $productData->nAnzahl;
            $priceDecimal = (float)number_format($priceDecimal, 2, '.', '');
        }

        $type = LineItemType::PRODUCT;
        if ($isDiscount === true) {
            $type = LineItemType::DISCOUNT;
            if ($priceDecimal > 0) {
                $priceDecimal = -1 * $priceDecimal;
            }
        }
        $lineItem->setAmountIncludingTax($priceDecimal);
        $lineItem->setType($type);

        // Taxes
        $tax = $this->createTaxForLineItem($productData);
        $lineItem->setTaxes([$tax]);
        return $lineItem;
    }

    /**
     * @param CartItem $productData
     * @return LineItemCreate
     */
    private function createLineItemShippingItem(CartItem $productData): LineItemCreate
    {
        $lineItem = new LineItemCreate();
        $name = \is_array($productData->cName) ? $productData->cName[$_SESSION['cISOSprache']] : $productData->cName;
        $nameFront = $this->fitToLength('Shipping: ' . html_entity_decode($name), 150, 1, 'Shipping');
        $nameId = $this->fitToLength('shipping: ' . html_entity_decode($name), 200, 1, 'shipping');
        $lineItem->setName($nameFront);
        $lineItem->setUniqueId($nameId);
        $lineItem->setSku($nameId);
        $lineItem->setQuantity(1);
        $currencyFactor = Frontend::getCurrency()->getConversionFactor();
        $priceDecimal = Tax::getGross(
            $productData->fPreis * $productData->nAnzahl,
            CartItem::getTaxRate($productData)
        );
        $priceDecimal *= $currencyFactor;
        $priceDecimal = (float)number_format($priceDecimal, 2, '.', '');

        $lineItem->setAmountIncludingTax($priceDecimal);
        $lineItem->setType(LineItemType::SHIPPING);

        // Taxes
        $tax = $this->createTaxForLineItem($productData);
        $lineItem->setTaxes([$tax]);

        return $lineItem;
    }

    /**
     * @param string $text
     * @return string
     */
    private function slugify(string $text): string {
        // Replace non-letter or digits by -
        $text = preg_replace('~[^\pL\d]+~u', '-', $text);
        // Transliterate to ASCII
        $text = iconv('utf-8', 'us-ascii//TRANSLIT', $text);
        // Remove unwanted characters
        $text = preg_replace('~[^-\w]+~', '', $text);
        // Trim
        $text = trim($text, '-');
        // Remove duplicate -
        $text = preg_replace('~-+~', '-', $text);
        // Lowercase
        $text = strtolower($text);
        // Return the slug
        return !empty($text) ? $text : 'n-a';
    }

    /**
     * Turn the HTML entities JTL stores in the session back into characters, the same way
     * Text::unhtmlentities() does it for the order itself.
     *
     * Numeric references are resolved by hand on purpose: html_entity_decode() keeps
     * everything it considers invalid as literal text, so a Windows-1252 paste stored as
     * &#146; would reach the portal as the visible string "&#146;" instead of a character
     * the strip below can remove.
     */
    private function decodeHtmlEntities(string $value): string
    {
        $decoded = preg_replace_callback(
            '/&#(?:x([\da-fA-F]+)|(\d+));/',
            static function (array $match): string {
                $isHex = isset($match[1]) && $match[1] !== '';
                $codePoint = $isHex ? (int)hexdec($match[1]) : (int)$match[2];
                $char = $codePoint > 0 && $codePoint <= 0x10FFFF ? mb_chr($codePoint, 'UTF-8') : false;

                // No valid code point behind the reference - drop it instead of
                // passing the raw "&#...;" text on to the portal.
                return $char === false ? '' : $char;
            },
            $value
        ) ?? $value;

        return html_entity_decode($decoded, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Decode the HTML entities JTL keeps in the session, strip non-printable control
     * characters (keeping line breaks) and truncate to the SDK / Wallee API limit.
     * Required because the API rejects with 442
     * "The street can contain only printable characters including line breaks."
     * and the SDK throws InvalidArgumentException when length is exceeded —
     * e.g. for Asian addresses where mb_strlen counts characters and city
     * fields can hold extra locality info pushing past 100 chars.
     */
    private function sanitizeAddressField(?string $value, int $maxLength): ?string
    {
        if ($value === null) {
            return null;
        }

        // JTL keeps the checkout form input HTML encoded in the session
        // (Registration\Form::getCustomerData() runs it through Text::htmlentities(), and
        // OrderHandler::unhtmlSession() only decodes it when the order is finally created -
        // long after the transaction payload is built). Sending that straight to the portal
        // shows "M&uuml;ller &amp; Sohn" instead of "Müller & Sohn", so decode first.
        $clean = $this->decodeHtmlEntities($value);

        // The portal rejects address fields with "can contain only printable characters
        // including line breaks" (HTTP 442). Stripping the C0 range alone is not enough:
        // decoding above turns numeric entities into invisible but very much non-printable
        // characters - C1 controls (&#146; from Windows-1252 pastes), soft hyphens (&shy;),
        // zero width spaces (&#8203;) and friends.

        // Drop malformed byte sequences - otherwise every /u pattern below returns null.
        $clean = mb_convert_encoding($clean, 'UTF-8', 'UTF-8');
        // Normalise everything the portal accepts as a line break.
        $clean = preg_replace('/\r\n?|[\x{2028}\x{2029}]/u', "\n", $clean) ?? $clean;
        // Tabs and the exotic Unicode spaces become plain spaces.
        $clean = preg_replace('/[\t\x{00A0}\x{1680}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}]/u', ' ', $clean) ?? $clean;
        // Everything still in the Unicode "Other" category (Cc, Cf, Cs, Co, Cn) is
        // non-printable by definition. Line breaks are explicitly allowed, so keep them.
        $clean = preg_replace('/(?!\n)\p{C}/u', '', $clean) ?? $clean;
        $clean = preg_replace('/ {2,}/', ' ', $clean) ?? $clean;

        $clean = trim($clean);
        if (mb_strlen($clean, 'UTF-8') > $maxLength) {
            $clean = mb_substr($clean, 0, $maxLength, 'UTF-8');
        }
        return $clean;
    }

    /**
     * @return AddressCreate
     */
    private function createBillingAddress(): AddressCreate
    {
        $customer = ($_SESSION['orderData'] ?? null)?->oRechnungsadresse;
        if ($customer === null) {
            $customer = $_SESSION['Kunde'];
        }

        $billingAddress = new AddressCreate();
        $billingAddress->setStreet($this->sanitizeAddressField(($customer->cStrasse ?? '') . ' ' . ($customer->cHausnummer ?? ''), 300));
        $billingAddress->setCity($this->sanitizeAddressField($customer->cOrt ?? null, 100));
        $billingAddress->setCountry($customer->cLand);
        $billingAddress->setEmailAddress($this->sanitizeAddressField($customer->cMail ?? null, 254));
        $billingAddress->setFamilyName($this->sanitizeAddressField($customer->cNachname ?? null, 100));
        $billingAddress->setGivenName($this->sanitizeAddressField($customer->cVorname ?? null, 100));
        $billingAddress->setPostCode($this->sanitizeAddressField($customer->cPLZ ?? null, 40));
        $billingAddress->setPostalState($this->sanitizeAddressField($customer->cLand ?? $customer->cBundesland ?? null, 100));
        $billingAddress->setOrganizationName($this->sanitizeAddressField($customer->cFirma ?? null, 100));
        $billingAddress->setPhoneNumber($this->sanitizeAddressField($customer->cMobil ?? null, 100));

        $company = $customer->cFirma ?? null;
        if ($company) {
            $billingAddress->setOrganizationName($this->sanitizeAddressField($company, 100));
        }

        $mobile = $customer->cMobil ?? null;
        if ($mobile) {
            $billingAddress->setMobilePhoneNumber($this->sanitizeAddressField($mobile, 100));
        }

        $phone = $customer->cTel ?? $mobile;
        if ($phone) {
            $billingAddress->setPhoneNumber($this->sanitizeAddressField($phone, 100));
        }

        $birthDate = $customer->dGeburtstag_formatted ?? null;
        if (!empty($birthDate) && strtotime($birthDate) !== false) {
            $birthday = new \DateTime();
            $birthday->setTimestamp(strtotime($birthDate));
            $birthday = $birthday->format('Y-m-d');
            $billingAddress->setDateOfBirth($birthday);
        }

        $gender = $_SESSION['orderData']?->oRechnungsadresse?->cAnrede ?? '';
        if (empty($gender)) {
            $gender = $_SESSION['orderData']?->oKunde?->cAnrede ?? '';
        }

        if ($gender !== null) {
            $billingAddress->setGender($gender === 'm' ? Gender::MALE : Gender::FEMALE);
            $billingAddress->setSalutation($gender === 'm' ? 'Mr' : 'Ms');
        }

        return $billingAddress;
    }

    /**
     * @return AddressCreate
     */
    private function createShippingAddress(): AddressCreate
    {
        $customer = ($_SESSION['orderData'] ?? null)?->Lieferadresse;
        if ($customer === null) {
            $customer = $_SESSION['Kunde'];
        }

        $shippingAddress = new AddressCreate();
        $shippingAddress->setStreet($this->sanitizeAddressField(($customer->cStrasse ?? '') . ' ' . ($customer->cHausnummer ?? ''), 300));
        $shippingAddress->setCity($this->sanitizeAddressField($customer->cOrt ?? null, 100));
        $shippingAddress->setCountry($customer->cLand);
        $shippingAddress->setEmailAddress($this->sanitizeAddressField($customer->cMail ?? null, 254));
        $shippingAddress->setFamilyName($this->sanitizeAddressField($customer->cNachname ?? null, 100));
        $shippingAddress->setGivenName($this->sanitizeAddressField($customer->cVorname ?? null, 100));
        $shippingAddress->setPostCode($this->sanitizeAddressField($customer->cPLZ ?? null, 40));
        $shippingAddress->setPostalState($this->sanitizeAddressField($customer->cLand ?? $customer->cBundesland ?? null, 100));
        $shippingAddress->setOrganizationName($this->sanitizeAddressField($customer->cFirma ?? null, 100));
        $shippingAddress->setPhoneNumber($this->sanitizeAddressField($customer->cMobil ?? null, 100));
        $shippingAddress->setSalutation($this->sanitizeAddressField($customer->cTitel ?? null, 20));

        $gender = $_SESSION['orderData']?->Lieferadresse?->cAnrede ?? '';
        if (empty($gender)) {
            $gender = $_SESSION['orderData']?->oKunde?->cAnrede ?? null;
        }

        if ($gender !== null) {
            $shippingAddress->setGender($gender === 'm' ? Gender::MALE : Gender::FEMALE);
            $shippingAddress->setSalutation($gender === 'm' ? 'Mr' : 'Ms');
        }

        return $shippingAddress;
    }

    /**
     * @return bool
     */
    public function isPreventFromDuplicatedOrders(): bool
    {
        $config = PostFinanceCheckoutHelper::getConfigByID($this->plugin->getId());
        $preventFromDuplicatedOrders = $config[PostFinanceCheckoutHelper::PREVENT_FROM_DUPLICATED_ORDERS] ?? null;

        return strtolower($preventFromDuplicatedOrders) === 'yes';
    }

    /**
     * @param string $orderReference
     * @return void
     */
    public function handleNextOrderReferenceNumber(string $orderReference): void
    {
        if ($this->isPreventFromDuplicatedOrders() === false) {
            // Updates order number for next order. Increase by 1 if is needed
            PostFinanceCheckoutHelper::createOrderNo(true, $orderReference);
        }
    }

    /**
     * Sends the email for this transaction.
     *
     * @param int $orderId
     *     The order id.
     * @param string $template
     *     The template to use. Currently only 'authorization' and 'fulfill' values are supported.
     */
    public function sendEmail(int $orderId, string $template): void {
        if ($this->markEmailAsSentIfNotAlreadyMarked($orderId, $template)) {
            $this->mailService->sendMail($orderId, $template);
        }
    }

    /**
     * @param int $orderId
     * @param string $template
     * @return bool
     */
    public function markEmailAsSentIfNotAlreadyMarked(int $orderId, string $template): bool
    {
        $log = Shop::Container()->getLogService();
        $db = Shop::Container()->getDB();
        $column = "{$template}_email_sent";

        try {
            $db->executeQuery('START TRANSACTION');

            $status = $db->select(
                'postfinancecheckout_transactions',
                'order_id',
                $orderId
            );

            $emailAlreadySent = !empty($status) && (int)($status->$column ?? 0) === 1;

            if ($emailAlreadySent) {
                $db->executeQuery('ROLLBACK');
                return false;
            }

            $updateData = (object)[
                $column => 1,
                'updated_at' => date('Y-m-d H:i:s')
            ];

            $db->update(
                'postfinancecheckout_transactions',
                'order_id',
                $orderId,
                $updateData
            );

            $db->executeQuery('COMMIT');

            return true;
        } catch (\Throwable $e) {
            $db->executeQuery('ROLLBACK');
            $log->error('markEmailAsSentIfNotAlreadyMarked ERROR', [
                'orderId' => $orderId,
                'template' => $template,
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return false;
        }
    }

    /**
     * Cancels the order once and sends the cancellation email once, each with its own idempotency key:
     *  - cancellation: the status change itself is the claim (UPDATE ... WHERE cStatus != STORNO), so the
     *    business state is only set when the cancellation succeeds; a failure leaves the order open and the
     *    next webhook / fail page call retries it;
     *  - email: cancellation_email_sent, only claimed once the order is cancelled.
     *
     *  - stock: released by restoreStock(), called only on the claim winner, so webhook retries and
     *    the fail page cannot release the same quantity twice.
     *
     * @return bool true if this call cancelled the order
     */
    public function cancelOrderOnce(int $orderId): bool {
        if ($orderId <= 0) {
            return false;
        }

        $order = new Bestellung($orderId);
        if (empty($order->kZahlungsart)) {
            PostFinanceCheckoutHelper::log("cancelOrderOnce: Order $orderId has no payment method.");
            return false;
        }

        // Same status change as JTL\Plugin\Payment\Method::cancelOrder(), but atomic, so concurrent
        // webhooks / fail page requests cannot both cancel the order. Its mail is sent separately below.
        $affected = (int)Shop::Container()->getDB()->queryPrepared(
            'UPDATE tbestellung
                SET cStatus = :storno, dBezahltDatum = NOW()
                WHERE kBestellung = :orderId
                    AND cStatus != :storno',
            ['storno' => \BESTELLUNG_STATUS_STORNO, 'orderId' => $orderId],
            ReturnType::AFFECTED_ROWS
        );
        if ($affected < 1) {
            // NiceDB swallows SQL errors and returns 0 / -1, so "no row changed" can also mean
            // the UPDATE failed. Only an order that really is cancelled counts as done; otherwise
            // throw, so the webhook answers 500 and the portal retries it.
            $current = Shop::Container()->getDB()->getSingleObject(
                'SELECT cStatus FROM tbestellung WHERE kBestellung = :orderId',
                ['orderId' => $orderId]
            );
            if ($current !== null && (int)$current->cStatus === \BESTELLUNG_STATUS_STORNO) {
                PostFinanceCheckoutHelper::log("cancelOrderOnce: Order $orderId is already cancelled.");
                return false;
            }
            PostFinanceCheckoutHelper::log("cancelOrderOnce: Cancelling order $orderId failed, it stays open for a retry.");
            throw new \RuntimeException("Order $orderId could not be cancelled.");
        }
        PostFinanceCheckoutHelper::log("cancelOrderOnce: Order $orderId cancelled.");

        $this->restoreStock($orderId);
        $this->sendCancellationEmailOnce($orderId, (int)$order->kZahlungsart);

        return true;
    }

    /**
     * Releases the stock the shop reserved when the order was created, through the shop's own
     * services rather than statements of our own:
     *  - Bestellung::fuelleBestellung() loads each position with its Artikel and its variation
     *    values, so the stock flags are read the way the shop reads them;
     *  - StockUpdater::updateProductStockLevel() performs the product update, a negative amount
     *    turning the deduction it was written for into the release of the same quantity;
     *  - EigenschaftWert::updateInDB() persists the stock of a variation value, which is where a
     *    product with cLagerVariation = 'Y' keeps it.
     *
     * What JTL skips when deducting is skipped here too: a product that does not watch its stock
     * never had any deducted, and a bill of materials derives its stock from its components, so
     * JTL recalculates it instead of counting it.
     *
     * The quantity is released as it was taken and the result is deliberately not capped to the
     * stock level recorded at order time: that level is a snapshot, and a restock arriving between
     * the order and its cancellation would be thrown away by such a cap.
     *
     * Only cancelOrderOnce() calls this, and only after it has won the atomic status claim, so the
     * quantity is released exactly once no matter how often the portal retries the webhook. A
     * failure here is logged and swallowed: the order is already cancelled, and throwing would only
     * make the portal retry a cancellation that can no longer be claimed.
     */
    private function restoreStock(int $orderId): void
    {
        try {
            $order = new Bestellung($orderId);
            $order->fuelleBestellung(false);

            $stockUpdater = new StockUpdater(
                Shop::Container()->getDB(),
                Frontend::getCustomer(),
                Frontend::getCart()
            );

            foreach ($order->Positionen as $position) {
                if ((int)$position->nPosTyp !== \C_WARENKORBPOS_TYP_ARTIKEL) {
                    continue;
                }

                $product = $position->Artikel ?? null;
                if ($product === null || (int)$product->kArtikel <= 0) {
                    continue;
                }

                $productId = (int)$product->kArtikel;
                if ($product->cLagerBeachten !== 'Y') {
                    continue;
                }
                if ((int)$product->kStueckliste > 0) {
                    PostFinanceCheckoutHelper::log(
                        "restoreStock: Order $orderId product $productId is a bill of materials, "
                        . 'its stock is derived from its components and is left to JTL.'
                    );
                    continue;
                }

                $quantity = (float)$position->nAnzahl;
                if ($quantity <= 0) {
                    continue;
                }
                $unit = (float)$product->fPackeinheit > 0 ? (float)$product->fPackeinheit : 1.0;

                if ($product->cLagerVariation === 'Y') {
                    $this->restoreAttributeStock($position, $quantity);
                }

                $stockUpdater->updateProductStockLevel($productId, -$quantity, $unit);

                if ((int)$product->kVaterArtikel > 0) {
                    $stockUpdater->updateProductStockLevel((int)$product->kVaterArtikel, -$quantity, $unit);
                }

                PostFinanceCheckoutHelper::log(
                    "restoreStock: Order $orderId released $quantity of product $productId."
                );
            }
        } catch (\Throwable $t) {
            PostFinanceCheckoutHelper::log(
                "restoreStock: Releasing the stock of order $orderId failed: " . $t->getMessage()
            );
        }
    }

    /**
     * Releases the stock of a position's variation values, which is where a product with
     * cLagerVariation = 'Y' keeps it. EigenschaftWert normalises an empty packaging unit to 1, the
     * same assumption the deduction makes.
     */
    private function restoreAttributeStock(CartItem $position, float $quantity): void
    {
        foreach ($position->WarenkorbPosEigenschaftArr as $attribute) {
            $value = new EigenschaftWert((int)$attribute->kEigenschaftWert);
            if ((int)$value->kEigenschaftWert <= 0 || $value->fLagerbestand === null) {
                continue;
            }

            $value->fLagerbestand = (float)$value->fLagerbestand + $quantity * (float)$value->fPackeinheit;
            $value->updateInDB();
        }
    }

    private function sendCancellationEmailOnce(int $orderId, int $paymentMethodId): void
    {
        if (PostFinanceCheckoutHelper::checkDBColumnExists('postfinancecheckout_transactions', 'cancellation_email_sent')) {
            $db = Shop::Container()->getDB();
            $affected = (int)$db->queryPrepared(
                "UPDATE postfinancecheckout_transactions
                    SET cancellation_email_sent = 1, updated_at = NOW()
                WHERE order_id = :orderId
                    AND cancellation_email_sent = 0",
                ['orderId' => (string)$orderId],
                ReturnType::AFFECTED_ROWS
            );

            if ($affected < 1 && !empty($db->select('postfinancecheckout_transactions', 'order_id', (string)$orderId))) {
                PostFinanceCheckoutHelper::log("cancelOrderOnce: The cancellation email for order $orderId has already been sent.");
                return;
            }
        }

        try {
            $paymentMethodEntity = new Zahlungsart($paymentMethodId);
            (new Method($paymentMethodEntity->cModulId ?? ''))->sendMail($orderId, \MAILTEMPLATE_BESTELLUNG_STORNO);
        } catch (\Throwable $e) {
            // Mail::createFromTemplate() throws outside of Mailer::send()'s own try/catch when the
            // mail template is missing. The order is already cancelled at this point.
            Shop::Container()->getLogService()->error(
                'PostFinanceCheckout: order {oid} was cancelled, but the cancellation mail could not be created: {err}. '
                . 'Check the "order cancelled" email template - the customer was not notified.',
                ['oid' => $orderId, 'err' => $e->getMessage()]
            );
        }
    }

    /**
     * @param int $orderId
     * @param $flag
     * @return void
     */
    public function updateWawiSyncFlag(int $orderId, $flag) {
        PostFinanceCheckoutHelper::log("updateWawiSyncFlag: Updating Order $orderId cAbgeholt to '$flag'.");
        Shop::Container()
            ->getDB()->update(
            'tbestellung',
            ['kBestellung',],
            [$orderId],
            (object)['cAbgeholt' => $flag]
        );
    }

    /**
     * Creates a TaxCreate object for a given cart item.
     *
     * This function calculates the tax rate and constructs a title for the tax,
     * including the rate and VAT information. It then creates and returns a
     * TaxCreate object with the calculated rate and title.
     *
     * @param CartItem $productData The cart item for which the tax is being created.
     * @return TaxCreate The TaxCreate object containing the tax rate and title.
     */
    protected function createTaxForLineItem(CartItem $productData): TaxCreate {
        $rate = CartItem::getTaxRate($productData);

        // @see lang_steuerposition()
        $showVat = Shop::getSettingValue(\CONF_GLOBAL, 'global_ust_auszeichnung') === 'autoNoVat' ? '' : ($rate . '% ');
        $title = $showVat . Shop::Lang()->get('vat', 'productDetails');

        return new TaxCreate(["rate" => $rate, "title" => $title]);
    }

    /**
     * Fits a string to the given length constraints.
     *
     * Length constraints match those in the PostFinanceCheckout SDK
     * LineItemCreate model. Truncates with a hash suffix and provides
     * a fallback for empty required values.
     *
     * @param string $value
     * @param int $maxLength
     * @param int $minLength
     * @param string $fallback
     * @return string
     */
    private function fitToLength(string $value, int $maxLength, int $minLength = 0, string $fallback = "n/a"): string {
        if (mb_strlen($value) < $minLength) {
            $value = $fallback;
        }
        if (mb_strlen($value) <= $maxLength) {
            return $value;
        }
        $hash = substr(md5($value), 0, 8);
        $prefixLength = max(0, $maxLength - mb_strlen($hash) - 1);
        return mb_substr($value, 0, $prefixLength) . '_' . $hash;
    }
}

