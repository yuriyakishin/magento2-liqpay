<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Observer;

use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Sales\Api\Data\InvoiceInterface;
use Magento\Sales\Api\Data\OrderInterface;
use PHPUnit\Framework\TestCase;
use Yu\LiqPay\Model\OrderLock;
use Yu\LiqPay\Observer\ReleaseOrderLock;

class ReleaseOrderLockTest extends TestCase
{
    public function testCommittedOrderReleasesItsLock(): void
    {
        $order = $this->createMock(OrderInterface::class);
        $order->method('getEntityId')->willReturn(10);
        $lock = $this->createMock(OrderLock::class);
        $lock->expects($this->once())->method('releaseKept')->with(10);

        (new ReleaseOrderLock($lock))->execute(new Observer(['event' => new Event(['order' => $order])]));
    }

    public function testCommittedInvoiceKeepsTheLockUntilTheOrderIsSaved(): void
    {
        $invoice = $this->createMock(InvoiceInterface::class);
        $invoice->method('getOrderId')->willReturn(11);
        $lock = $this->createMock(OrderLock::class);
        $lock->expects($this->never())->method('releaseKept');

        (new ReleaseOrderLock($lock))->execute(new Observer(['event' => new Event(['invoice' => $invoice])]));
    }

    public function testUnsavedOrderIsIgnored(): void
    {
        $lock = $this->createMock(OrderLock::class);
        $lock->expects($this->never())->method('releaseKept');

        (new ReleaseOrderLock($lock))->execute(new Observer(['event' => new Event([])]));
    }
}
