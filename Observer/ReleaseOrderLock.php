<?php

declare(strict_types=1);

namespace Yu\LiqPay\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Yu\LiqPay\Model\OrderLock;

/**
 * Releases the order lock a charge or release command kept until the order was committed.
 *
 * Bound to the order commit only: the REST invoice API commits the invoice before the order,
 * and a callback must not see the invoice without the order's charge flags.
 */
class ReleaseOrderLock implements ObserverInterface
{
    public function __construct(
        private readonly OrderLock $orderLock,
    ) {
    }

    /**
     * Release the lock of the committed order.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $order = $observer->getEvent()->getData('order');
        if ($order instanceof OrderInterface && (int)$order->getEntityId() > 0) {
            $this->orderLock->releaseKept((int)$order->getEntityId());
        }
    }
}
