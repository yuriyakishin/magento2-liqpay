<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Model\Gateway\Command;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Payment\Gateway\Request\BuilderInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Yu\LiqPay\Exception\LiqPayException;
use Yu\LiqPay\Model\Data\LiqPayPayment;
use Yu\LiqPay\Model\Gateway\Command\CaptureCommand;
use Yu\LiqPay\Model\Gateway\SubjectReader;
use Yu\LiqPay\Model\Hold\HoldState;
use Yu\LiqPay\Model\OrderLock;
use Yu\LiqPay\Model\PaymentInfo;
use Yu\LiqPay\Service\HttpClient;

class CaptureCommandTest extends TestCase
{
    private Payment&MockObject $payment;
    private Order&MockObject $order;
    private Invoice&MockObject $invoice;
    private PaymentDataObjectInterface&MockObject $paymentDataObject;
    private BuilderInterface&MockObject $requestBuilder;
    private HttpClient&MockObject $httpClient;
    private LockManagerInterface&MockObject $lockManager;
    private CaptureCommand $command;
    private string $liqPayStatus = 'sandbox';
    /** @var array<string, mixed> */
    private array $paymentInfo = [
        PaymentInfo::HOLD => true,
        PaymentInfo::PAYMENT_ID => '555',
        PaymentInfo::SANDBOX => true,
    ];

    protected function setUp(): void
    {
        $this->order = $this->createMock(Order::class);
        $this->order->method('getId')->willReturn(10);
        $this->order->method('getStoreId')->willReturn(2);
        $this->order->method('getIncrementId')->willReturn('000000010');
        $this->invoice = $this->createMock(Invoice::class);
        $this->invoice->method('getGrandTotal')->willReturn(600.004);
        $this->payment = $this->createMock(Payment::class);
        $this->payment->method('getOrder')->willReturn($this->order);
        $this->payment->method('getData')->willReturnCallback(
            fn ($key) => $key === CaptureCommand::INVOICE_KEY ? $this->invoice : null
        );
        $this->payment->method('getAdditionalInformation')
            ->willReturnCallback(fn (string $key) => $this->paymentInfo[$key] ?? null);
        $this->payment->method('setAdditionalInformation')
            ->willReturnCallback(function (string $key, $value) {
                $this->paymentInfo[$key] = $value;
                return $this->payment;
            });
        $this->paymentDataObject = $this->createMock(PaymentDataObjectInterface::class);
        $this->paymentDataObject->method('getPayment')->willReturn($this->payment);

        $this->requestBuilder = $this->createMock(BuilderInterface::class);
        $this->httpClient = $this->createMock(HttpClient::class);
        $this->lockManager = $this->createMock(LockManagerInterface::class);
        $this->lockManager->method('lock')->willReturn(true);
        $this->httpClient->method('status')->willReturnCallback(
            fn () => (new LiqPayPayment())->setStatus($this->liqPayStatus)->setPaymentId('555')
        );
        $this->command = new CaptureCommand(
            $this->requestBuilder,
            $this->httpClient,
            new HoldState(),
            new OrderLock($this->lockManager)
        );
    }

    public function testInvoiceTotalIsChargedInOrderCurrency(): void
    {
        $this->requestBuilder->expects($this->once())->method('build')
            ->with($this->callback(fn (array $subject) => $subject[SubjectReader::AMOUNT] === 600.0
                && $subject[SubjectReader::INVOICE] === $this->invoice
                && $subject[SubjectReader::ORDER] === $this->order
                && $subject[SubjectReader::PAYMENT] === $this->paymentDataObject))
            ->willReturn(['order_id' => '000000010', 'amount' => 600.0]);
        $this->httpClient->expects($this->once())->method('holdCompletion')
            ->with(['order_id' => '000000010', 'amount' => 600.0], 2, true)
            ->willReturn(new LiqPayPayment());
        $this->payment->expects($this->once())->method('setIsTransactionClosed')->with(true);
        $this->payment->expects($this->once())->method('setShouldCloseParentTransaction')->with(true);
        // the lock is kept until the order is saved
        $this->lockManager->expects($this->never())->method('unlock');

        $this->command->execute(['payment' => $this->paymentDataObject, 'amount' => 15.0]);

        $this->assertTrue($this->paymentInfo[PaymentInfo::CAPTURED]);
    }

    /**
     * @dataProvider closedPayments
     * @param array<string, mixed> $info
     */
    public function testOnlyOpenBlockCanBeCharged(array $info): void
    {
        $this->paymentInfo = $info + $this->paymentInfo;
        $this->httpClient->expects($this->never())->method('holdCompletion');

        $this->expectException(LocalizedException::class);

        $this->command->execute(['payment' => $this->paymentDataObject]);
    }

    /**
     * Payments whose funds cannot be charged online.
     *
     * @return array<string, array{array<string, mixed>}>
     */
    public static function closedPayments(): array
    {
        return [
            'charge at once' => [[PaymentInfo::HOLD => false]],
            'not blocked yet' => [[PaymentInfo::PAYMENT_ID => null]],
            'already charged' => [[PaymentInfo::CAPTURED => true]],
            'released' => [[PaymentInfo::HOLD_RELEASED => true]],
        ];
    }

    public function testRefusalReleasesTheLockAndKeepsTheInvoiceUnsaved(): void
    {
        $this->requestBuilder->method('build')->willReturn(['order_id' => '000000010', 'amount' => 600.0]);
        $this->httpClient->method('holdCompletion')->willThrowException(new LiqPayException(__('Declined.')));
        $this->lockManager->expects($this->once())->method('unlock')->with('yu_liqpay_order_10');

        $this->expectException(LiqPayException::class);

        try {
            $this->command->execute(['payment' => $this->paymentDataObject]);
        } finally {
            $this->assertArrayNotHasKey(PaymentInfo::CAPTURED, $this->paymentInfo);
        }
    }

    /**
     * @dataProvider chargedOrReleased
     * @param string $status
     * @param bool $sandboxKeys
     */
    public function testFundsChargedOrReleasedMeanwhileAreNotChargedAgain(string $status, bool $sandboxKeys): void
    {
        $this->paymentInfo[PaymentInfo::SANDBOX] = $sandboxKeys;
        $this->liqPayStatus = $status;
        $this->httpClient->expects($this->never())->method('holdCompletion');
        $this->lockManager->expects($this->once())->method('unlock')->with('yu_liqpay_order_10');

        $this->expectException(LocalizedException::class);

        $this->command->execute(['payment' => $this->paymentDataObject]);
    }

    /**
     * Statuses after which the funds are no longer blocked.
     *
     * @return array<string, array{string, bool}>
     */
    public static function chargedOrReleased(): array
    {
        return [
            'charged in the LiqPay account' => ['success', false],
            'released' => ['reversed', true],
            'sandbox status with live keys' => ['sandbox', false],
        ];
    }

    public function testLiveBlockIsCharged(): void
    {
        $this->paymentInfo[PaymentInfo::SANDBOX] = false;
        $this->liqPayStatus = 'hold_wait';
        $this->requestBuilder->method('build')->willReturn(['order_id' => '000000010', 'amount' => 600.0]);
        $this->httpClient->expects($this->once())->method('status')->with('000000010', 2, false);
        $this->httpClient->expects($this->once())->method('holdCompletion')
            ->with(['order_id' => '000000010', 'amount' => 600.0], 2, false)
            ->willReturn(new LiqPayPayment());

        $this->command->execute(['payment' => $this->paymentDataObject]);

        $this->assertTrue($this->paymentInfo[PaymentInfo::CAPTURED]);
    }

    public function testBusyOrderIsNotCharged(): void
    {
        $lockManager = $this->createMock(LockManagerInterface::class);
        $lockManager->method('lock')->willReturn(false);
        $command = new CaptureCommand(
            $this->requestBuilder,
            $this->httpClient,
            new HoldState(),
            new OrderLock($lockManager)
        );
        $this->httpClient->expects($this->never())->method('holdCompletion');

        $this->expectException(LocalizedException::class);

        $command->execute(['payment' => $this->paymentDataObject]);
    }

    public function testChargeNeedsTheInvoice(): void
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getAdditionalInformation')
            ->willReturnCallback(fn (string $key) => $this->paymentInfo[$key] ?? null);
        $paymentDataObject = $this->createMock(PaymentDataObjectInterface::class);
        $paymentDataObject->method('getPayment')->willReturn($payment);
        $this->httpClient->expects($this->never())->method('holdCompletion');

        $this->expectException(LocalizedException::class);

        $this->command->execute(['payment' => $paymentDataObject]);
    }
}
