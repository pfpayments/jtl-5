<?php declare(strict_types=1);

namespace Plugin\jtl_postfinancecheckout\Services;

use JTL\Shop;
use Plugin\jtl_postfinancecheckout\PostFinanceCheckoutHelper;
use PostFinanceCheckout\Sdk\ApiClient;

class PostFinanceCheckoutOrderService
{
	public function updateOrderStatus($orderId, $currentStatus, $newStatus)
	{
		return Shop::Container()
		    ->getDB()->update(
			    'tbestellung',
			    ['kBestellung', 'cStatus'],
			    [$orderId, $currentStatus],
			    (object)['cStatus' => $newStatus]
		    );
	}

	/**
	 * Cancels the order from any of the statuses it may legitimately be in, and makes a failure
	 * visible to the caller instead of swallowing it.
	 *
	 * updateOrderStatus() only reports how many rows changed, and NiceDB swallows SQL errors and
	 * answers 0 / -1, so "nothing changed" means either the order was not in the expected status
	 * or the UPDATE failed. Only an order that really is cancelled counts as done: an order that is
	 * already STORNO is treated as success, so a repeated webhook stays harmless, and anything else
	 * throws, so the webhook answers 500 and the portal retries it.
	 *
	 * @param int[] $expectedStatuses the statuses the order may be in before it is cancelled
	 * @throws \RuntimeException when the order is not cancelled after this call
	 */
	public function cancelOrderOrFail(int $orderId, array $expectedStatuses): void
	{
		foreach ($expectedStatuses as $expectedStatus) {
			if ((int)$this->updateOrderStatus($orderId, $expectedStatus, \BESTELLUNG_STATUS_STORNO) > 0) {
				return;
			}
		}

		$current = Shop::Container()->getDB()->getSingleObject(
			'SELECT cStatus FROM tbestellung WHERE kBestellung = :orderId',
			['orderId' => $orderId]
		);
		if ($current !== null && (int)$current->cStatus === \BESTELLUNG_STATUS_STORNO) {
			PostFinanceCheckoutHelper::log("cancelOrderOrFail: Order $orderId is already cancelled.");
			return;
		}

		PostFinanceCheckoutHelper::log(
			"cancelOrderOrFail: Cancelling order $orderId failed, it stays open for a retry."
		);
		throw new \RuntimeException("Order $orderId could not be cancelled.");
	}
}
