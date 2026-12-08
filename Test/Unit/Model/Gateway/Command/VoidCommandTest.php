<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Model\Gateway\Command;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Config as OrderConfig;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Yu\LiqPay\Exception\LiqPayException;
use Yu\LiqPay\Model\Gateway\Command\VoidCommand;
use Yu\LiqPay\Model\Hold\HoldOrderStatus;
use Yu\LiqPay\Model\Hold\HoldReleaser;
use Yu\LiqPay\Model\Hold\HoldState;
use Yu\LiqPay\Model\OrderLock;
use Yu\LiqPay\Model\PaymentInfo;

class VoidCommandTest extends TestCase
{
    private Payment&MockObject $payment;
    private Order&MockObject $order;
    private PaymentDataObjectInterface&MockObject $paymentDataObject;
    private HoldReleaser&MockObject $holdReleaser;
    private LockManagerInterface&MockObject $lockManager;
    private VoidCommand $command;
    /** @var array<string, mixed> */
    private array $paymentInfo = [PaymentInfo::HOLD => true, PaymentInfo::PAYMENT_ID => '555'];

    protected function setUp(): void
    {
        $this->order = $this->createMock(Order::class);
        $this->order->method('getId')->willReturn(10);
        $this->payment = $this->createMock(Payment::class);
        $this->payment->method('getOrder')->willReturn($this->order);
        $this->payment->method('getAdditionalInformation')
            ->willReturnCallback(fn (string $key) => $this->paymentInfo[$key] ?? null);
        $this->paymentDataObject = $this->createMock(PaymentDataObjectInterface::class);
        $this->paymentDataObject->method('getPayment')->willReturn($this->payment);
        $this->holdReleaser = $this->createMock(HoldReleaser::class);
        $this->lockManager = $this->createMock(LockManagerInterface::class);
        $this->lockManager->method('lock')->willReturn(true);
        $this->command = new VoidCommand(
            $this->holdReleaser,
            new HoldState(),
            new OrderLock($this->lockManager),
            new HoldOrderStatus()
        );
    }

    public function testCancelReleasesTheBlock(): void
    {
        $this->holdReleaser->expects($this->once())->method('release')->with($this->order, $this->payment)
            ->willReturn(true);
        $this->payment->expects($this->once())->method('setIsTransactionClosed')->with(true);
        $this->lockManager->expects($this->never())->method('unlock');
        $this->order->method('getStatus')->willReturn(HoldOrderStatus::CODE);
        $this->order->method('getState')->willReturn(Order::STATE_PROCESSING);
        $config = $this->createMock(OrderConfig::class);
        $config->method('getStateDefaultStatus')->with(Order::STATE_PROCESSING)->willReturn('processing');
        $this->order->method('getConfig')->willReturn($config);
        // a void without cancel leaves the order processing: the "funds blocked" status must go
        $this->order->expects($this->once())->method('setStatus')->with('processing');

        $this->command->execute(['payment' => $this->paymentDataObject]);
    }

    public function testNothingBlockedMeansPlainCancel(): void
    {
        $this->paymentInfo[PaymentInfo::PAYMENT_ID] = null;
        $this->holdReleaser->expects($this->never())->method('release');
        $this->lockManager->expects($this->never())->method('lock');

        $this->assertNull($this->command->execute(['payment' => $this->paymentDataObject]));
    }

    public function testRefusalStopsTheCancellation(): void
    {
        $this->holdReleaser->method('release')->willThrowException(new LiqPayException(__('Charged already.')));
        $this->lockManager->expects($this->once())->method('unlock')->with('yu_liqpay_order_10');

        $this->expectException(LiqPayException::class);

        $this->command->execute(['payment' => $this->paymentDataObject]);
    }

    public function testBusyOrderIsNotCanceled(): void
    {
        $lockManager = $this->createMock(LockManagerInterface::class);
        $lockManager->method('lock')->willReturn(false);
        $this->holdReleaser->expects($this->never())->method('release');

        $this->expectException(LocalizedException::class);

        (new VoidCommand($this->holdReleaser, new HoldState(), new OrderLock($lockManager), new HoldOrderStatus()))
            ->execute(['payment' => $this->paymentDataObject]);
    }
}
