<?php declare(strict_types=1);

use JTL\Checkout\Bestellung;
use JTL\Session\Frontend;
use JTL\Shop;
use JTL\Alert\Alert;
use Plugin\jtl_postfinancecheckout\Services\PostFinanceCheckoutTransactionService;
use Plugin\jtl_postfinancecheckout\PostFinanceCheckoutApiClient;
use Plugin\jtl_postfinancecheckout\PostFinanceCheckoutHelper;
use PostFinanceCheckout\Sdk\Model\TransactionState;

/** @global \JTL\Smarty\JTLSmarty $smarty */
/** @global JTL\Plugin\PluginInterface $plugin */

// This page has exactly one job: clean up after a failed or cancelled payment and send
// the customer back to the payment step. Every step below talks to the portal, the
// database or the mailer, so all of it is wrapped - a failing cleanup must never turn
// into an HTTP 500 that traps the customer outside the checkout.
$transactionId = $_SESSION['transactionId'] ?? null;
$requestedTransactionId = $_GET['tID'] ?? null;
PostFinanceCheckoutHelper::log("failed_payment: User landed on failure page. TransactionId: " . ($transactionId ?? 'NONE'));

// The portal appends ?tID to the failed URL. A tID naming a different transaction
// than the one this session is paying for means the request is not our fresh failure
// redirect: an old tab, the browser history, a late redirect. Worth a log line, but
// it must not stop the cleanup. This page only ever looks at the transaction of the
// session, never at the one from the URL, and the redirect back into the checkout
// abandons a confirmed transaction no matter what the URL said - so the order behind
// it has to be dealt with here, or it stays open with nobody able to pay it.
if ($transactionId !== null
    && $requestedTransactionId !== null
    && (string)$requestedTransactionId !== (string)$transactionId
) {
    PostFinanceCheckoutHelper::log(
        "failed_payment: tID $requestedTransactionId does not belong to this session (transaction $transactionId)."
        . ' Deciding on the session transaction instead.'
    );
}

// Every way out of this page that has nothing to say ends in the checkout - but only
// if there is still something to check out. The payment step answers an empty cart
// with "your cart is empty", which is what a customer whose payment went through would
// get here, so they are handed their own orders instead.
$backToCheckout = static function (): void {
    if (!Frontend::getCart()->posTypEnthalten(\C_WARENKORBPOS_TYP_ARTIKEL)) {
        PostFinanceCheckoutHelper::log(
            'failed_payment: No cart left to pay for. Redirecting to the orders instead of the payment step.'
        );
        \header('Location: ' . PostFinanceCheckoutHelper::getCustomerOrdersUrl());
        exit;
    }

    \header(
        'Location: ' . Shop::Container()->getLinkService()->getStaticRoute('bestellvorgang.php')
        . '?editZahlungsart=1'
    );
    exit;
};

// Nothing in the session but a transaction in the URL: the checkout is long over and
// the customer came back here through the browser history, an old tab or a bookmarked
// failure URL. There is nothing left to clean up, and without a session transaction
// there is no way to prove whose transaction this is - so no order is touched and no
// order detail is shown. What must not happen is silence about a payment that went
// through, which is exactly what a customer who paid and pressed back would get.
if (empty($transactionId) && !empty($requestedTransactionId)) {
    try {
        $translations = PostFinanceCheckoutHelper::getTranslations($plugin->getLocalization(), [
            'jtl_postfinancecheckout_payment_received',
            'jtl_postfinancecheckout_payment_in_progress',
        ], false);

        $apiClient = new PostFinanceCheckoutApiClient($plugin->getId());
        $transactionService = new PostFinanceCheckoutTransactionService($apiClient->getApiClient(), $plugin);
        $transaction = $transactionService->getTransactionFromPortal($requestedTransactionId);

        $message = '';
        if ($transactionService->isPaymentSettled($transaction)) {
            $message = $translations['jtl_postfinancecheckout_payment_received'] ?? '';
        } elseif ($transactionService->isPaymentInProgress($transaction)) {
            $message = $translations['jtl_postfinancecheckout_payment_in_progress'] ?? '';
        }

        PostFinanceCheckoutHelper::log(
            "failed_payment: No transaction in the session. tID $requestedTransactionId is in state "
            . ($transaction?->getState() ?? '') . ($message === '' ? ', nothing to tell the customer.'
                : ', telling the customer about the payment.')
        );

        if ($message !== '') {
            PostFinanceCheckoutHelper::assignPaymentStatusPage($smarty, $plugin, $message);

            return;
        }
    } catch (\Throwable $e) {
        // A page that only explains itself must never be the one that breaks.
        PostFinanceCheckoutHelper::log(
            'failed_payment: could not read transaction ' . $requestedTransactionId . ' from the portal ('
            . get_class($e) . '): ' . $e->getMessage()
        );
    }
}

// Tracks whether the customer already got an explanation. If the cleanup blows up
// before that, the catch below has to supply a generic one.
$customerNotified = false;

if ($transactionId) {
    try {
        $translations = PostFinanceCheckoutHelper::getTranslations($plugin->getLocalization(), [
            'jtl_postfinancecheckout_payment_cancelled',
            'jtl_postfinancecheckout_payment_in_progress',
        ], false);

        $apiClient = new PostFinanceCheckoutApiClient($plugin->getId());
        $transactionService = new PostFinanceCheckoutTransactionService($apiClient->getApiClient(), $plugin);
        // Set by Handler when the shop itself gave up on the checkout: the customer
        // never reached the portal, so the order has to be rolled back even though
        // the transaction is not in a failure state. Read before the portal call so
        // the marker is consumed even if that call throws.
        $shopAborted = (string)($_SESSION['pfcn_shop_aborted_transaction_id'] ?? '') === (string)$transactionId;
        unset($_SESSION['pfcn_shop_aborted_transaction_id']);

        $transaction = $transactionService->getTransactionFromPortal($transactionId);
        $state = $transaction?->getState() ?? '';

        // Which order this transaction belongs to has to be settled before anything
        // else happens: both the payment in progress notice and the cleanup further
        // down need it, and the wrong answer would either show the customer someone
        // else's order or cancel an order that is none of this request's business.
        $metaDataOrderId = (int)($transaction?->getMetaData()['orderId'] ?? 0);
        $localTransaction = $transactionService->getLocalPostFinanceCheckoutTransactionById((string)$transactionId);
        $localOrderId = (int)($localTransaction->order_id ?? 0);
        $orderId = $metaDataOrderId > 0 ? $metaDataOrderId : $localOrderId;

        // The order the portal points at and the one we stored for this transaction
        // have to be the same one. If they are not, we do not know which order this
        // request is about, and guessing would cancel the wrong one.
        if ($metaDataOrderId > 0 && $localOrderId > 0 && $metaDataOrderId !== $localOrderId) {
            PostFinanceCheckoutHelper::log(
                "failed_payment: Transaction $transactionId points at order $metaDataOrderId but is stored for order"
                . " $localOrderId. Treating the order as unknown."
            );
            $orderId = 0;
        }

        // And it has to be an order of the customer who is sitting in this session.
        if ($orderId > 0) {
            $orderCustomerId = (int)((new Bestellung($orderId))->kKunde ?? 0);
            $sessionCustomerId = (int)($_SESSION['Kunde']->kKunde ?? 0);
            if ($orderCustomerId > 0 && $sessionCustomerId > 0 && $orderCustomerId !== $sessionCustomerId) {
                PostFinanceCheckoutHelper::log(
                    "failed_payment: Order $orderId belongs to customer $orderCustomerId, not to the customer in this"
                    . ' session. Treating the order as unknown.'
                );
                $orderId = 0;
            }
        }

        // A PENDING transaction was never confirmed: it has no order behind it and the
        // checkout can still use it. Landing here with one is no payment failure - a
        // stale redirect, a back navigation or a hand typed URL - so say nothing, clean
        // up nothing, and above all keep it in the session. Dropping it would send the
        // customer back into a checkout that immediately creates yet another PENDING
        // transaction in the portal for every visit to this page.
        if (!$shopAborted && $state === TransactionState::PENDING) {
            PostFinanceCheckoutHelper::log(
                "failed_payment: Transaction $transactionId is still PENDING and can be paid."
                . ' Keeping it in the session, nothing to clean up.'
            );
            $backToCheckout();
        }

        // The payment is settled: this page was reached by a race with the redirect,
        // a back navigation or a request to the route by hand, not by a failure.
        // Telling the customer the payment was cancelled and asking for a payment
        // method again would both contradict the order and - with the cart still in
        // the session - let them order and pay a second time. Hand them to the
        // regular success page instead, which clears the cart and shows the order
        // confirmation. The shop abort marker is irrelevant here: money beats our own
        // marker, and this state is not cancellable on an abort anyway.
        if ($transactionService->isPaymentSettled($transaction)) {
            PostFinanceCheckoutHelper::log(
                "failed_payment: Transaction $transactionId is in state $state, the payment is settled."
                . ' Redirecting to the thank you page instead of reporting a failure.'
            );
            \header(
                'Location: ' . PostFinanceCheckoutHelper::getPluginPageUrl('thank-you-page')
                . '?tID=' . $transactionId
            );
            exit;
        }

        // The portal has the payment but has not settled it yet. It is not a failure
        // and the shop cannot take it back, so the customer gets the order they
        // already have plus the one thing that is actually true: the payment is being
        // processed and can no longer be cancelled. A payment that fails after this
        // is rolled back by the webhook, not by a page the customer happened to open.
        if ($transactionService->isPaymentInProgress($transaction)) {
            PostFinanceCheckoutHelper::log(
                "failed_payment: Transaction $transactionId is in state $state, the payment is still being processed."
                . ' Telling the customer it can no longer be cancelled instead of reporting a failure.'
            );
            $progressMessage = $translations['jtl_postfinancecheckout_payment_in_progress'] ?? '';

            // The checkout is over for this customer whatever the payment does next.
            // Clearing the cart and the payment session is what keeps them from
            // ordering and paying for the same basket a second time.
            $_SESSION['transactionId'] = null;
            $_SESSION['Warenkorb'] = null;
            $_SESSION['arrayOfPossibleMethods'] = null;

            // The order confirmation page is the best answer, because it shows the
            // order itself - but its id is a one shot the shop deletes once the page
            // has been seen, so most of the time there is none left and the notice has
            // to carry the page on its own.
            $confirmationUrl = $orderId > 0 ? $transactionService->getOrderConfirmationUrl($orderId) : null;
            if ($confirmationUrl !== null) {
                if ($progressMessage !== '') {
                    Shop::Container()->getAlertService()->addAlert(
                        Alert::TYPE_INFO,
                        $progressMessage,
                        md5($progressMessage),
                        ['saveInSession' => true]
                    );
                }
                \header(
                    'Location: ' . $confirmationUrl
                    . ($progressMessage !== '' ? PostFinanceCheckoutHelper::ALERT_ANCHOR : '')
                );
                exit;
            }

            PostFinanceCheckoutHelper::log(
                "failed_payment: No order confirmation page for transaction $transactionId (order $orderId)."
                . ' Showing the notice on the payment status page.'
            );
            if ($progressMessage !== '') {
                PostFinanceCheckoutHelper::assignPaymentStatusPage($smarty, $plugin, $progressMessage);

                return;
            }

            $backToCheckout();
        }

        unset($_SESSION['transactionId']);

        // A transaction the customer aborted himself carries no user failure message,
        // and AlertService silently drops empty messages - the customer would end up
        // back in the checkout without any explanation. Fall back to our own text.
        $errorMessage = $transaction?->getUserFailureMessage() ?: '';
        if ($errorMessage === '') {
            $errorMessage = $translations['jtl_postfinancecheckout_payment_cancelled'] ?? '';
        }

        if ($errorMessage !== '') {
            $alertHelper = Shop::Container()->getAlertService();
            $alertHelper->addAlert(Alert::TYPE_ERROR, $errorMessage, md5($errorMessage), ['saveInSession' => true]);
            $customerNotified = true;
        }

        if (str_contains(strtolower($errorMessage), 'timeout')) {
            unset($_SESSION['arrayOfPossibleMethods']);
        }

        if ($orderId > 0) {
            if (!$transactionService->mayCancelUnpaidOrder($transaction)) {
                // Landing on this page proves nothing about the payment: the customer
                // may have come back with the browser, the redirect may be late, or an
                // asynchronous payment may still be on its way. Only the portal state
                // decides, and a payment that can still arrive keeps its order.
                PostFinanceCheckoutHelper::log(
                    "failed_payment: Transaction $transactionId is in state $state (shopAborted: "
                    . ($shopAborted ? 'yes' : 'no') . "). Leaving order $orderId untouched."
                );
            } else {
                // Cancelling is idempotent: a second visit, a webhook for the same
                // transaction or the rollback in confirmTransaction() cannot cancel the
                // order twice. Stock is left to JTL-Wawi, which owns it.
                PostFinanceCheckoutHelper::log(
                    "failed_payment: Transaction $transactionId is in state $state. Cancelling order $orderId."
                );
                $transactionService->cancelOrderOnce($orderId);
            }
        }
    } catch (\Throwable $e) {
        unset($_SESSION['transactionId']);
        PostFinanceCheckoutHelper::log(
            'failed_payment: cleanup failed (' . get_class($e) . ' / HTTP ' . $e->getCode() . '): ' . $e->getMessage()
        );

        // The customer is redirected back to the payment step either way. If the failure
        // happened before the portal message could be shown, they would land there
        // without a single word of explanation - so fall back to a generic alert.
        if (!$customerNotified) {
            try {
                $fallbackTranslations = PostFinanceCheckoutHelper::getTranslations($plugin->getLocalization(), [
                    'jtl_postfinancecheckout_payment_failed_generic',
                ], false);
                $fallbackMessage = $fallbackTranslations['jtl_postfinancecheckout_payment_failed_generic'] ?? '';
                if ($fallbackMessage !== '') {
                    Shop::Container()->getAlertService()->addAlert(
                        Alert::TYPE_ERROR,
                        $fallbackMessage,
                        'postfinancecheckout_payment_failed',
                        ['saveInSession' => true]
                    );
                }
            } catch (\Throwable $alertError) {
                // Nothing left to do - never block the redirect over a missing alert.
                PostFinanceCheckoutHelper::log(
                    'failed_payment: generic alert could not be shown: ' . $alertError->getMessage()
                );
            }
        }

        // Also report it where a merchant actually looks, otherwise a stranded order
        // looks like "the customer simply never paid".
        try {
            Shop::Container()->getLogService()->error(
                'PostFinanceCheckout: cleanup on the failed payment page did not complete for transaction {tid}. '
                . 'The order may still need to be cancelled manually. ({err})',
                ['tid' => $transactionId, 'err' => $e->getMessage()]
            );
        } catch (\Throwable $loggingError) {
            // Nothing left to do - never block the redirect over a logging problem.
        }
    }
}

$backToCheckout();
