<?php

declare(strict_types=1);

namespace Yu\LiqPay\Cron;

use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\StoresConfig;
use Psr\Log\LoggerInterface;
use Yu\LiqPay\Model\LiqPayStatus;
use Yu\LiqPay\Model\PaymentInfo;
use Yu\LiqPay\Model\PaymentProcessor;
use Yu\LiqPay\Model\ResourceModel\PendingOrders;
use Yu\LiqPay\Service\HttpClient;

/**
 * Asks LiqPay about orders whose callback may have been lost.
 *
 * A paid order awaiting payment is settled; a canceled order paid later gets a "paid after cancel" note,
 * funds blocked for a canceled order are released (retried here when the first attempt failed).
 * Unpaid orders are left as they are: the core "delete pending after" cron cancels them.
 * executeBlocked() looks for funds charged or released in the LiqPay account of processing orders.
 */
class SyncPendingPayments
{
    private const LIFETIME_PATH = 'sales/orders/delete_pending_after';
    // give the customer time to pay and the callback time to arrive
    private const MIN_AGE_MINUTES = 15;
    // status requests per store, order state and run
    private const BATCH_SIZE = 200;
    // how long LiqPay may still hold blocked funds: Visa blocks last up to 10 days
    private const BLOCK_MAX_DAYS = 10;
    // LiqPay is probably down or the keys are wrong: stop instead of waiting for every request to time out
    private const MAX_FAILURES_IN_A_ROW = 3;

    /**
     * Failed checks in a row for the current store.
     *
     * @var int
     */
    private int $failuresInARow = 0;

    public function __construct(
        private readonly StoresConfig $storesConfig,
        private readonly PendingOrders $pendingOrders,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly HttpClient $httpClient,
        private readonly PaymentProcessor $paymentProcessor,
        private readonly DateTime $dateTime,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Check pending and recently canceled LiqPay orders of every store.
     *
     * @return void
     */
    public function execute(): void
    {
        foreach ($this->storesConfig->getStoresConfigByPath(self::LIFETIME_PATH) as $storeId => $lifetime) {
            // counted per store: one store's wrong keys must not stop the others
            $this->failuresInARow = 0;
            $lifetime = (int)$lifetime;
            // a lifetime shorter than the usual wait must still leave time to check the order before core cancels it
            $minAge = $lifetime > 0 ? min(self::MIN_AGE_MINUTES, intdiv($lifetime, 2)) : self::MIN_AGE_MINUTES;
            $storeId = (int)$storeId;
            $orderIds = array_unique([
                ...$this->pendingOrders->getIds($storeId, $minAge, $lifetime, self::BATCH_SIZE),
                ...$this->pendingOrders->getCanceledIds($storeId, $lifetime, self::BATCH_SIZE),
                ...$this->pendingOrders->getUnreleasedHoldIds($storeId, self::BLOCK_MAX_DAYS, self::BATCH_SIZE),
            ]);
            foreach ($orderIds as $orderId) {
                if ($this->failuresInARow >= self::MAX_FAILURES_IN_A_ROW) {
                    $this->logger->warning(
                        'LiqPay pending payment check of the store stopped after repeated failures.',
                        ['store_id' => $storeId]
                    );
                    break;
                }
                $this->sync($orderId);
            }
        }
    }

    /**
     * Check processing orders whose funds wait to be charged: they may have been charged or released
     * in the LiqPay account while its callback was lost.
     *
     * Runs hourly and asks about one group of orders per run, so each order is asked about once a day:
     * such orders stay blocked for days, and the callback usually arrives anyway.
     *
     * @return void
     */
    public function executeBlocked(): void
    {
        $group = (int)$this->dateTime->gmtDate('G');
        // the lifetime setting is read only to list the stores
        foreach (array_keys($this->storesConfig->getStoresConfigByPath(self::LIFETIME_PATH)) as $storeId) {
            $this->failuresInARow = 0;
            $orderIds = $this->pendingOrders->getBlockedIds(
                (int)$storeId,
                self::BLOCK_MAX_DAYS,
                self::BATCH_SIZE,
                $group
            );
            foreach ($orderIds as $orderId) {
                if ($this->failuresInARow >= self::MAX_FAILURES_IN_A_ROW) {
                    $this->logger->warning(
                        'LiqPay blocked payment check of the store stopped after repeated failures.',
                        ['store_id' => $storeId]
                    );
                    break;
                }
                $this->sync((int)$orderId);
            }
        }
    }

    /**
     * Check one order; a failure is logged and does not stop the others.
     *
     * @param int $orderId
     * @return void
     */
    private function sync(int $orderId): void
    {
        try {
            /** @var Order $order */
            $order = $this->orderRepository->get($orderId);
            $payment = $order->getPayment();
            $sandboxKeys = (bool)$payment?->getAdditionalInformation(PaymentInfo::SANDBOX);
            $canceled = $order->getState() === Order::STATE_CANCELED;
            $hold = (bool)$payment?->getAdditionalInformation(PaymentInfo::HOLD);
            // a canceled order already noted as paid, or whose block is released, needs no more requests;
            // a two-step payment's "sandbox" status is a block, so only "success" counts as paid there
            if ($canceled && (
                ($hold && $payment?->getAdditionalInformation(PaymentInfo::HOLD_RELEASED))
                || ($hold && $payment?->getAdditionalInformation(PaymentInfo::STATUS) === LiqPayStatus::SUCCESS)
                || (!$hold && LiqPayStatus::isPaid(
                    (string)$payment?->getAdditionalInformation(PaymentInfo::STATUS),
                    $sandboxKeys
                ))
            )) {
                return;
            }
            $liqPayPayment = $this->httpClient->status(
                (string)$order->getIncrementId(),
                (int)$order->getStoreId(),
                $sandboxKeys
            );
            $this->failuresInARow = 0;
            // no payment yet: the customer left or is still paying
            if ($liqPayPayment->getPaymentId() === null) {
                return;
            }
            // a processing order is checked for a charge or release made in the LiqPay account only
            if ($order->getState() === Order::STATE_PROCESSING
                && !in_array($liqPayPayment->getStatus(), [LiqPayStatus::SUCCESS, LiqPayStatus::REVERSED], true)
            ) {
                return;
            }
            // a canceled order only matters once paid or blocked; failures on it are not worth a comment
            if ($canceled
                && !LiqPayStatus::isPaid($liqPayPayment->getStatus(), $sandboxKeys)
                && !($hold && LiqPayStatus::isHeld($liqPayPayment->getStatus(), $sandboxKeys))
            ) {
                return;
            }
            $this->paymentProcessor->process($orderId, $liqPayPayment);
        } catch (\Throwable $e) {
            $this->failuresInARow++;
            $this->logger->warning(
                'LiqPay pending payment check failed: ' . $e->getMessage(),
                ['order_entity_id' => $orderId]
            );
        }
    }
}
