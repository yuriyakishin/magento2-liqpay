<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Model;

use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\TestCase;
use Yu\LiqPay\Model\OrderLock;

class OrderLockTest extends TestCase
{
    public function testLockIsPerOrder(): void
    {
        $lockManager = $this->createMock(LockManagerInterface::class);
        $lockManager->expects($this->once())->method('lock')->with('yu_liqpay_order_7', 10)->willReturn(true);
        $lockManager->expects($this->once())->method('unlock')->with('yu_liqpay_order_7');
        $lock = new OrderLock($lockManager);

        $this->assertTrue($lock->lock(7));
        $lock->unlock(7);
    }

    public function testKeptLockIsTakenOnceAndReleasedOnce(): void
    {
        $lockManager = $this->createMock(LockManagerInterface::class);
        $lockManager->expects($this->once())->method('lock')->willReturn(true);
        $lockManager->expects($this->once())->method('unlock')->with('yu_liqpay_order_7');
        $lock = new OrderLock($lockManager);

        $this->assertTrue($lock->lockUntilSaved(7));
        $this->assertTrue($lock->lockUntilSaved(7));
        $lock->releaseKept(7);
        $lock->releaseKept(7);
    }

    public function testLockOfUnsavedOrderIsReleasedAtTheEnd(): void
    {
        $lockManager = $this->createMock(LockManagerInterface::class);
        $lockManager->method('lock')->willReturn(true);
        $lockManager->expects($this->once())->method('unlock')->with('yu_liqpay_order_7');
        $lock = new OrderLock($lockManager);
        $lock->lockUntilSaved(7);

        unset($lock);
    }

    public function testBusyOrderIsNotKept(): void
    {
        $lockManager = $this->createMock(LockManagerInterface::class);
        $lockManager->method('lock')->willReturn(false);
        $lockManager->expects($this->never())->method('unlock');
        $lock = new OrderLock($lockManager);

        $this->assertFalse($lock->lockUntilSaved(7));
        $lock->releaseKept(7);
    }
}
