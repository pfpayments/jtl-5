<?php declare(strict_types=1);

use JTL\Checkout\Bestellung;
use JTL\Shop;
use Plugin\jtl_postfinancecheckout\Services\PostFinanceCheckoutTransactionService;
use Plugin\jtl_postfinancecheckout\PostFinanceCheckoutApiClient;
use Plugin\jtl_postfinancecheckout\PostFinanceCheckoutHelper;
use PostFinanceCheckout\Sdk\Model\TransactionState;

/** @global \JTL\Smarty\JTLSmarty $smarty */
/** @global JTL\Plugin\PluginInterface $plugin */

$transactionId = (int)($_GET['tID'] ?? 0);
$orderId = 0;

if ($transactionId > 0) {
    $transactionService = null;
    try {
        $apiClient = new PostFinanceCheckoutApiClient($plugin->getId());
        $transactionService = new PostFinanceCheckoutTransactionService($apiClient->getApiClient(), $plugin);

        $transaction = $transactionService->getTransactionFromPortal($transactionId);
        Shop::Container()->getLogService()->notice(
            "Transaction found. Starting to create order."
        );
        $createAfterPayment = (int)($transaction->getMetaData()['orderAfterPayment'] ?? 1);
        if ($createAfterPayment) {
            $order = new Bestellung((int)($transaction->getMetaData()['orderId'] ?? 0));
            $orderId = (int)$order->kBestellung;
        } else {
            Shop::Container()->getLogService()->notice(
                "Order was not created. We created it previously and returning the ID."
            );
            $localTransaction = $transactionService->getLocalPostFinanceCheckoutTransactionById((string)$transactionId);
            $orderId = (int)($localTransaction->order_id ?? 0);
        }

        if ($orderId > 0) {
            $state = $transaction->getState();
            // Fallback for JTL-Wawi synchronization.
            if ($state === TransactionState::FULFILL || $state === TransactionState::AUTHORIZED) {
                PostFinanceCheckoutHelper::log("thank_you_page: Transaction $transactionId is successful ($state). Resetting cAbgeholt to LET_SYNC_TO_WAWI ('N').");
                $transactionService->updateWawiSyncFlag($orderId, $transactionService::LET_SYNC_TO_WAWI);
            }
        }
    } catch (\Throwable $e) {
        PostFinanceCheckoutHelper::log(
            'thank_you_page: processing failed for transaction ' . $transactionId
            . ' (' . get_class($e) . ' / HTTP ' . $e->getCode() . '): ' . $e->getMessage()
        );
    }

    // The portal could not be reached: the local record still knows the order.
    if ($orderId === 0 && $transactionService !== null) {
        try {
            $localTransaction = $transactionService->getLocalPostFinanceCheckoutTransactionById((string)$transactionId);
            $orderId = (int)($localTransaction->order_id ?? 0);
        } catch (\Throwable $e) {
            PostFinanceCheckoutHelper::log('thank_you_page: local transaction lookup failed: ' . $e->getMessage());
        }
    }
} else {
    Shop::Container()->getLogService()->notice(
        "No transaction ID."
    );
}

$_SESSION['transactionId'] = null;
$_SESSION['Warenkorb'] = null;
$_SESSION['arrayOfPossibleMethods'] = null;

$linkHelper = Shop::Container()->getLinkService();
$bestellid = $orderId > 0
    ? Shop::Container()->getDB()->select('tbestellid', 'kBestellung', $orderId)
    : null;
$controlId = (string)($bestellid->cId ?? '');
if ($controlId === '') {
    // The confirmation id is a one shot: the shop deletes it as soon as the order
    // confirmation page has been shown once. Reaching this page again - a refresh, a
    // back navigation, or the fail page handing a settled payment over - must not
    // redirect to bestellabschluss.php?i=, which answers with an empty cart although
    // the order is paid. Send the customer to their own orders instead.
    PostFinanceCheckoutHelper::log(
        "thank_you_page: Order $orderId has no order confirmation id left."
        . ' Telling the customer what became of the payment instead.'
    );

    // Without the confirmation page there is nothing left that would tell the customer
    // what became of their payment, so the state of the transaction has to say it - on
    // a page of our own, where the message cannot be missed.
    $messageKey = '';
    if (isset($transactionService, $transaction)) {
        if ($transactionService->isPaymentSettled($transaction)) {
            $messageKey = 'jtl_postfinancecheckout_payment_received';
        } elseif ($transactionService->isPaymentInProgress($transaction)) {
            $messageKey = 'jtl_postfinancecheckout_payment_in_progress';
        }
    }

    $message = $messageKey === '' ? '' : (PostFinanceCheckoutHelper::getTranslations(
        $plugin->getLocalization(),
        [$messageKey],
        false
    )[$messageKey] ?? '');

    if ($message !== '') {
        PostFinanceCheckoutHelper::assignPaymentStatusPage($smarty, $plugin, $message);

        return;
    }

    \header('Location: ' . PostFinanceCheckoutHelper::getCustomerOrdersUrl());
    exit;
}

\header('Location: ' . $linkHelper->getStaticRoute('bestellabschluss.php') . '?i=' . $controlId);
exit;
