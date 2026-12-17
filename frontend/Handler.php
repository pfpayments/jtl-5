<?php declare(strict_types=1);

namespace Plugin\jtl_postfinancecheckout\frontend;

use JTL\Alert\Alert;
use JTL\Checkout\Bestellung;
use JTL\DB\DbInterface;
use JTL\Plugin\PluginInterface;
use JTL\Shop;
use JTL\Smarty\JTLSmarty;
use Plugin\jtl_postfinancecheckout\Services\PostFinanceCheckoutRefundService;
use Plugin\jtl_postfinancecheckout\Services\PostFinanceCheckoutTransactionService;
use Plugin\jtl_postfinancecheckout\PostFinanceCheckoutHelper;
use PostFinanceCheckout\Sdk\ApiClient;
use PostFinanceCheckout\Sdk\ApiException;
use PostFinanceCheckout\Sdk\Model\TransactionState;

final class Handler
{
    /** @var PluginInterface */
    private $plugin;

    /** @var ApiClient|null */
    private $apiClient;

    /** @var DbInterface|null */
    private $db;

    /** @var PostFinanceCheckoutTransactionService */
    private $transactionService;

    /**
     * @var PostFinanceCheckoutRefundService $refundService
     */
    protected $refundService;

    /**
     * Handler constructor.
     * @param PluginInterface $plugin
     * @param DbInterface|null $db
     * @param ApiClient $apiClient
     */
    public function __construct(PluginInterface $plugin, ApiClient $apiClient, ?DbInterface $db = null)
    {
        $this->plugin = $plugin;
        $this->apiClient = $apiClient;
        $this->db = $db ?? Shop::Container()->getDB();
        $this->transactionService = new PostFinanceCheckoutTransactionService($this->apiClient, $this->plugin);
        $this->refundService = new PostFinanceCheckoutRefundService($this->apiClient, $this->plugin);
    }

    /**
     * @return string
     */
    public function createTransaction(): int
    {
        $transactionId = $_SESSION['transactionId'] ?? null;
        if (!$transactionId) {
            $order = new Bestellung();
            $order->Positionen = $_SESSION['Warenkorb']->PositionenArr;

            $randomString = substr(str_shuffle('abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789'), 0, 16);
            $order->cBestellNr = $randomString;

            $createdTransaction = $this->transactionService->createTransaction($order);
            $transactionId = $createdTransaction->getId();

            $_SESSION['transactionId'] = $transactionId;
        }

        return (int)$transactionId;
    }

    public function fetchPossiblePaymentMethods(string $transactionId)
    {
        return $this->transactionService->fetchPossiblePaymentMethods($transactionId);
    }

    public function getPaymentMethodsForForm(JTLSmarty $smarty): array
    {
        $this->handleTransaction();
        $arrayOfPossibleMethods = $_SESSION['arrayOfPossibleMethods'] ?? [];
        $paymentMethods = $smarty->getTemplateVars('Zahlungsarten');
        foreach ($paymentMethods as $key => $paymentMethod) {
            if (empty($paymentMethod->cAnbieter) || strtolower($paymentMethod->cAnbieter) !== 'postfinancecheckout') {
                continue;
            }

            if (!\in_array($paymentMethod->cModulId, $arrayOfPossibleMethods, true)) {
                unset($paymentMethods[$key]);
            }
        }
        return $paymentMethods;
    }

    /**
     * Guard around the portal round trip that keeps the checkout transaction in sync.
     *
     * This runs from HOOK_SMARTY_OUTPUTFILTER, so anything thrown in here takes down the
     * whole checkout page with an HTTP 500. A rejected transaction is a data problem
     * (invalid address characters, unsupported currency, line item mismatch) or a
     * temporary portal outage - in either case the shop has to degrade gracefully: hide
     * our payment methods, tell the customer, and let them pick a different one.
     *
     * @return void
     */
    private function handleTransaction(): void
    {
        try {
            $this->doHandleTransaction();
        } catch (\Throwable $e) {
            PostFinanceCheckoutHelper::log(
                'handleTransaction: failed (' . get_class($e) . ' / HTTP ' . $e->getCode() . '): ' . $e->getMessage()
            );

            // The transaction is dropped here as well, so the order behind it would be
            // just as stranded as after a reset.
            $this->cancelOrderOfAbandonedTransaction($_SESSION['transactionId'] ?? null);
            $_SESSION['transactionId'] = null;
            $_SESSION['arrayOfPossibleMethods'] = [];
            // Drop the fingerprints as well, otherwise the next request would consider
            // the cart unchanged and skip the retry once the underlying data is fixed.
            unset(
                $_SESSION['addressCheck'],
                $_SESSION['lineItemsCheck'],
                $_SESSION['currencyCheck'],
                $_SESSION['paymentMethodsCheck']
            );

            $this->addPaymentUnavailableAlert();
        }
    }

    /**
     * @return void
     */
    private function doHandleTransaction(): void
    {
        $createdTransactionId = $_SESSION['transactionId'] ?? null;

        $arrayOfPossibleMethods = $_SESSION['arrayOfPossibleMethods'] ?? [];
        $addressCheck = $_SESSION['addressCheck'] ?? null;
        $currencyCheck = $_SESSION['currencyCheck'] ?? null;
        $lineItemsCheck = $_SESSION['lineItemsCheck'] ?? null;
        $paymentMethodCheck = $_SESSION['paymentMethodsCheck'] ?? null;

        $md5LieferadresseCheck = isset($_SESSION['Lieferadresse']) && is_array($_SESSION['Lieferadresse']) ? md5(json_encode($_SESSION['Lieferadresse'])) : null;
        $md5LineItemsCheck = md5(json_encode((array)$_SESSION['Warenkorb']->PositionenArr));
        if ($addressCheck !== $md5LieferadresseCheck
          || $lineItemsCheck !== $md5LineItemsCheck
          || $currencyCheck !== $_SESSION['cWaehrungName']
          || $paymentMethodCheck !== $_SESSION['Zahlungsart']
        ) {
            $arrayOfPossibleMethods = null;
            if ($createdTransactionId) {
                $transaction = $this->transactionService->getTransactionFromPortal($createdTransactionId);
                if ($transaction->getState() === TransactionState::PENDING) {
                    $this->transactionService->updateTransaction($createdTransactionId);
                } else {
                    $this->resetTransaction();
                    $createdTransactionId = $_SESSION['transactionId'];
                }
            }

            $_SESSION['addressCheck'] = md5(json_encode((array)$_SESSION['Lieferadresse']));
            $_SESSION['lineItemsCheck'] = md5(json_encode((array)$_SESSION['Warenkorb']->PositionenArr));
            $_SESSION['currencyCheck'] = $_SESSION['cWaehrungName'];
            $_SESSION['paymentMethodsCheck'] = $_SESSION['Zahlungsart'] ?? null;
        }

        if (!$createdTransactionId || !$arrayOfPossibleMethods) {
            if (!$createdTransactionId) {
                $this->resetTransaction();
                $createdTransactionId = $_SESSION['transactionId'];
            } else {
                $config = PostFinanceCheckoutHelper::getConfigByID($this->plugin->getId());
                $spaceId = $config[PostFinanceCheckoutHelper::SPACE_ID];
                $transaction = $this->apiClient->getTransactionService()->read($spaceId, $createdTransactionId);

                $statesToUpdate = [
                  TransactionState::DECLINE,
                  TransactionState::FAILED,
                  TransactionState::VOIDED,
                  TransactionState::PROCESSING
                ];

                if (empty($transaction) || empty($transaction->getVersion()) || in_array($transaction->getState(), $statesToUpdate)) {
                    $this->resetTransaction();
                } else {
                    $this->transactionService->updateTransaction($createdTransactionId);
                }
            }

            $possiblePaymentMethods = $this->fetchPossiblePaymentMethods((string)$createdTransactionId);
            $arrayOfPossibleMethods = [];
            foreach ($possiblePaymentMethods as $possiblePaymentMethod) {
                $arrayOfPossibleMethods[] = PostFinanceCheckoutHelper::PAYMENT_METHOD_PREFIX . '_' . $possiblePaymentMethod->getId();
            }
            $_SESSION['arrayOfPossibleMethods'] = $arrayOfPossibleMethods;
        }
    }

    /**
     * @param array $args
     * @return void
     */
    public function completeOrderAfterWawi(array $args): void
    {
        $order = $args['oBestellung'] ?? [];
        if (!$order || (int)$args['status'] !== \BESTELLUNG_STATUS_BEZAHLT) {
            return;
        }

        $obj = Shop::Container()->getDB()->selectSingleRow('postfinancecheckout_transactions', 'order_id', $order->kBestellung);
        $transactionId = $obj->transaction_id ?? '';
        if (empty($transactionId)) {
            return;
        }

        $transaction = $this->transactionService->getLocalPostFinanceCheckoutTransactionById((string)$transactionId);
        if ($transaction->state === TransactionState::AUTHORIZED) {
            $this->transactionService->completePortalTransaction($transactionId);
        }
    }

    /**
     * @param array $args
     * @return void
     */
    public function cancelOrderAfterWawi(array $args): void
    {
        $order = $args['oBestellung'] ?? [];

        $obj = Shop::Container()->getDB()->selectSingleRow('postfinancecheckout_transactions', 'order_id', $order->kBestellung);
        $transactionId = $obj->transaction_id ?? '';
        if (empty($transactionId)) {
            return;
        }

        $transaction = $this->transactionService->getLocalPostFinanceCheckoutTransactionById((string)$transactionId);

        switch ((int)$order->cStatus) {
            case \BESTELLUNG_STATUS_IN_BEARBEITUNG:
                if ($transaction->state === TransactionState::AUTHORIZED) {
                    $this->transactionService->cancelPortalTransaction($transactionId);
                }
                break;

            case \BESTELLUNG_STATUS_BEZAHLT:
                try {
                    $portalTransaction = $this->transactionService->getTransactionFromPortal($transactionId);
                    $this->refundService->makeRefund((string)$transactionId, (float)$portalTransaction->getAuthorizationAmount());
                } catch (\Exception $e) {

                }
                break;
        }
    }

    /**
     * @param string $spaceId
     * @param int $transactionId
     * @return void
     */
    public function confirmTransaction(string $spaceId, int $transactionId): void
    {
        $transaction = $this->apiClient->getTransactionService()->read($spaceId, $transactionId);

        $statesToUpdate = [
          TransactionState::DECLINE,
          TransactionState::FAILED,
          TransactionState::VOIDED,
          TransactionState::PROCESSING
        ];

        if (empty($transaction) || empty($transaction->getVersion()) || in_array($transaction->getState(), $statesToUpdate)) {
            $_SESSION['transactionId'] = null;
            $linkHelper = Shop::Container()->getLinkService();
            \header('Location: ' . $linkHelper->getStaticRoute('bestellvorgang.php') . '?editZahlungsart=1');
            exit;
        }

        $this->transactionService->confirmTransaction($transaction);
    }

    public function getRedirectUrlAfterCreatedTransaction($orderData): string
    {
        $config = PostFinanceCheckoutHelper::getConfigByID($this->plugin->getId());
        $spaceId = $config[PostFinanceCheckoutHelper::SPACE_ID];

        $createdTransactionId = (int)$_SESSION['transactionId'] ?? null;

        if (empty($createdTransactionId)) {
            $failedUrl = PostFinanceCheckoutHelper::getPluginPageUrl('fail-page');
            header("Location: " . $failedUrl);
            exit;
        }

        $_SESSION['transactionId'] = $createdTransactionId;

        if (PostFinanceCheckoutHelper::isGdprModeEnabled($this->plugin->getId())) {
            $_SESSION['orderData'] = $orderData;
            try {
                $this->transactionService->updateTransaction($createdTransactionId, true);
            } catch (\Throwable $e) {
                PostFinanceCheckoutHelper::log(
                    'getRedirectUrlAfterCreatedTransaction: GDPR mode customer data update failed ('
                    . get_class($e) . ' / HTTP ' . $e->getCode() . '): ' . $e->getMessage()
                );
                return PostFinanceCheckoutHelper::getPluginPageUrl('fail-page');
            }
        }

        $_SESSION['javascriptUrl'] = $this->apiClient->getTransactionIframeService()
          ->javascriptUrl($spaceId, $createdTransactionId);
        $_SESSION['appJsUrl'] = $this->plugin->getPaths()->getBaseURL() . 'frontend/js/postfinancecheckout-app.js?' . time();

        $paymentMethod = $this->transactionService->getTransactionPaymentMethod($createdTransactionId, $spaceId);
        if (empty($paymentMethod)) {
            // The shop gives up on this checkout here, so the fail page has to roll
            // the order back even though the portal never reported a failure. Only
            // this marker allows it to cancel a transaction that is not in a
            // terminal failure state.
            $this->markCheckoutAbortedByShop($createdTransactionId);
            $failedUrl = PostFinanceCheckoutHelper::getPluginPageUrl('fail-page');
            header("Location: " . $failedUrl);
            exit;
        }

        $_SESSION['possiblePaymentMethodId'] = $paymentMethod->getId();
        $_SESSION['possiblePaymentMethodName'] = $paymentMethod->getName();
        $_SESSION['orderData'] = $orderData;

        try {
            $this->confirmTransaction($spaceId, $createdTransactionId);
        } catch (ApiException $e) {
            // The service already cancelled the JTL order it had just created.
            // Redirect to the standard fail page so the user sees a sensible
            // error instead of an unhandled exception.
            PostFinanceCheckoutHelper::log(
                'getRedirectUrlAfterCreatedTransaction: confirm failed (HTTP '
                . $e->getCode() . '): ' . $e->getMessage()
            );
            // The service only rolls back the order it created itself. With
            // nWaehrendBestellung = 0 the order already existed, so the fail page
            // still has to cancel it - and the transaction never left PENDING.
            $this->markCheckoutAbortedByShop($createdTransactionId);

            return PostFinanceCheckoutHelper::getPluginPageUrl('fail-page');
        }

		$integration = PostFinanceCheckoutHelper::getIntegrationType($this->plugin->getId());
		if ($integration === PostFinanceCheckoutHelper::INTEGRATION_TYPE_PAYMENT_PAGE) {
            $redirectUrl = $this->apiClient->getTransactionPaymentPageService()
              ->paymentPageUrl($spaceId, $createdTransactionId);

            return $redirectUrl;
        }

        return PostFinanceCheckoutHelper::getPluginPageUrl('payment-page');
    }

    /**
     * Remember that the shop - not the portal - gave up on this checkout. The fail
     * page reads the marker to tell a genuine payment failure from an abort of our
     * own, which is the only case in which it may cancel an order whose transaction
     * is still payable in theory.
     *
     * @param $transactionId
     * @return void
     */
    private function markCheckoutAbortedByShop($transactionId): void
    {
        if (empty($transactionId)) {
            return;
        }

        PostFinanceCheckoutHelper::log(
            'markCheckoutAbortedByShop: checkout aborted by the shop for transaction ' . $transactionId . '.'
        );
        $_SESSION['pfcn_shop_aborted_transaction_id'] = (string)$transactionId;
    }

    public function contentUpdate(array $args): void
    {
        global $step;

        switch (Shop::getPageType()) {
            case \PAGE_BESTELLVORGANG:
                if ($step !== 'accountwahl') {
                    $this->handleTransaction();
                }
                $this->setPaymentMethodLogoSize();
                break;

            case \PAGE_BESTELLABSCHLUSS:
                if ($this->isSelectedPostFinanceCheckoutMethod()
                    && (int)($_SESSION['Zahlungsart']->nWaehrendBestellung ?? 0) === 1
                ) {
                    $smarty = $args['smarty'];
                    $order = $smarty->getTemplateVars('Bestellung');

                    if (!empty($order)) {
                        try {
                            $redirectUrl = $this->getRedirectUrlAfterCreatedTransaction($order);
                        } catch (\Throwable $e) {
                            // Same reasoning as handleTransaction(): this runs inside the
                            // output filter, so an unhandled exception here would render an
                            // HTTP 500 instead of the checkout. Send the customer to the
                            // fail page, which performs the order/stock rollback.
                            PostFinanceCheckoutHelper::log(
                                'contentUpdate: redirect after created transaction failed ('
                                . get_class($e) . ' / HTTP ' . $e->getCode() . '): ' . $e->getMessage()
                            );
                            // confirm() may well have succeeded before this threw, which
                            // leaves the transaction CONFIRMED and the order waiting for a
                            // payment the customer can no longer make.
                            $this->markCheckoutAbortedByShop($_SESSION['transactionId'] ?? null);
                            $redirectUrl = PostFinanceCheckoutHelper::getPluginPageUrl('fail-page');
                        }

                        header("Location: " . $redirectUrl);
                        exit;
                    }
                }
                break;
        }
    }

    /**
     * Whether the payment method the customer selected is one of PostFinanceCheckout.
     *
     * @return bool
     */
    private function isSelectedPostFinanceCheckoutMethod(): bool
    {
        $paymentMethod = $_SESSION['Zahlungsart'] ?? null;
        if (!\is_object($paymentMethod)) {
            return false;
        }

        return \strtolower((string)($paymentMethod->cAnbieter ?? '')) === 'postfinancecheckout'
            || \str_contains(\strtolower((string)($paymentMethod->cModulId ?? '')), 'postfinancecheckout');
    }

    /**
     * Tell the customer why our payment methods disappeared from the checkout.
     *
     * @return void
     */
    private function addPaymentUnavailableAlert(): void
    {
        try {
            $translations = PostFinanceCheckoutHelper::getTranslations($this->plugin->getLocalization(), [
                'jtl_postfinancecheckout_payment_temporarily_unavailable',
            ], false);
            $message = $translations['jtl_postfinancecheckout_payment_temporarily_unavailable'] ?? '';
            if ($message === '') {
                return;
            }

            Shop::Container()->getAlertService()->addAlert(
                Alert::TYPE_ERROR,
                $message,
                'postfinancecheckout_payment_unavailable',
                ['saveInSession' => true]
            );
        } catch (\Throwable $e) {
            PostFinanceCheckoutHelper::log('addPaymentUnavailableAlert: ' . $e->getMessage());
        }
    }

    public function setPaymentMethodLogoSize(): void
    {
        global $step;

        if (\in_array($step, ['Zahlung', 'Versand'])) {
            $paymentMethodsCss = '<link rel="stylesheet" href="' . $this->plugin->getPaths()->getBaseURL() . 'frontend/css/checkout-payment-methods.css">';
            pq('head')->append($paymentMethodsCss);
        }
    }

    /**
     * @return void
     */
    private function resetTransaction(): void
    {
        $this->cancelOrderOfAbandonedTransaction($_SESSION['transactionId'] ?? null);
        $_SESSION['transactionId'] = null;
        $createdTransactionId = $this->createTransaction();
        $_SESSION['transactionId'] = $createdTransactionId;
    }

    /**
     * The checkout is about to throw this transaction away and start a new one, which
     * will create an order of its own. A transaction that was already confirmed has an
     * order behind it that can only ever be paid through this very transaction - the
     * portal does not let the shop update it any more - so leaving it alone would
     * leave an open order nobody can pay. Roll it back, unless the portal already has
     * the payment in hand, in which case the order is none of the checkout's business.
     *
     * @param $transactionId
     * @return void
     */
    private function cancelOrderOfAbandonedTransaction($transactionId): void
    {
        if (empty($transactionId)) {
            return;
        }

        try {
            $transaction = $this->transactionService->getTransactionFromPortal($transactionId);
            if (!$this->transactionService->mayCancelUnpaidOrder($transaction)) {
                return;
            }

            $localTransaction = $this->transactionService
                ->getLocalPostFinanceCheckoutTransactionById((string)$transactionId);
            $localOrderId = (int)($localTransaction->order_id ?? 0);
            $metaDataOrderId = (int)($transaction->getMetaData()['orderId'] ?? 0);
            // Two sources for the same answer. If they disagree we do not know which
            // order this transaction created, and guessing would cancel a stranger's.
            if ($localOrderId > 0 && $metaDataOrderId > 0 && $localOrderId !== $metaDataOrderId) {
                PostFinanceCheckoutHelper::log(
                    "resetTransaction: Transaction $transactionId points at order $metaDataOrderId but is stored for"
                    . " order $localOrderId. Leaving both alone."
                );

                return;
            }

            $orderId = $localOrderId > 0 ? $localOrderId : $metaDataOrderId;
            if ($orderId <= 0) {
                return;
            }

            PostFinanceCheckoutHelper::log(
                "resetTransaction: Dropping transaction $transactionId in state " . $transaction->getState()
                . ". Cancelling order $orderId."
            );
            // Cancelling is idempotent and stock is left to JTL-Wawi, which owns it.
            $this->transactionService->cancelOrderOnce($orderId);
        } catch (\Throwable $e) {
            // The checkout page must render either way - a stranded order is bad, a
            // checkout the customer cannot use is worse.
            PostFinanceCheckoutHelper::log(
                'resetTransaction: could not cancel the order of transaction ' . $transactionId
                . ' (' . get_class($e) . '): ' . $e->getMessage()
            );
        }
    }

}
