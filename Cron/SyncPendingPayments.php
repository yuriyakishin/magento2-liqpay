<?php

declare(strict_types=1);

namespace Yu\LiqPay\Cron;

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
 * A paid order awaiting payment is settled; a canceled order paid later gets a "paid after cancel" note.
 * Unpaid orders are left as they are: the core "delete pending after" cron cancels them.
 */
class SyncPendingPayments
{
    private const LIFETIME_PATH = 'sales/orders/delete_pending_after';
    // give the customer time to pay and the callback time to arrive
    private const MIN_AGE_MINUTES = 15;
    // status requests per store, order state and run
    private const BATCH_SIZE = 200;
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
            $orderIds = [
                ...$this->pendingOrders->getIds((int)$storeId, $minAge, $lifetime, self::BATCH_SIZE),
                ...$this->pendingOrders->getCanceledIds((int)$storeId, $lifetime, self::BATCH_SIZE),
            ];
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
            // a canceled order already noted as paid needs no more requests
            if ($canceled && LiqPayStatus::isPaid(
                (string)$payment?->getAdditionalInformation(PaymentInfo::STATUS),
                $sandboxKeys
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
            // a canceled order only matters once paid; failures on it are not worth a comment
            if ($canceled && !LiqPayStatus::isPaid($liqPayPayment->getStatus(), $sandboxKeys)) {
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
