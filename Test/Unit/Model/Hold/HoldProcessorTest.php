<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Model\Hold;

use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Sales\Api\Data\OrderStatusHistoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Config as OrderConfig;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Yu\LiqPay\Exception\LiqPayException;
use Yu\LiqPay\Model\Data\LiqPayPayment;
use Yu\LiqPay\Model\Hold\HoldOrderStatus;
use Yu\LiqPay\Model\Hold\HoldProcessor;
use Yu\LiqPay\Model\Hold\HoldReleaser;
use Yu\LiqPay\Model\Hold\HoldState;
use Yu\LiqPay\Model\PaymentInfo;
use Yu\LiqPay\Model\PaymentMatcher;

class HoldProcessorTest extends TestCase
{
    private Order&MockObject $order;
    private Payment&MockObject $payment;
    private OrderRepositoryInterface&MockObject $orderRepository;
    private OrderSender&MockObject $orderSender;
    private HoldReleaser&MockObject $holdReleaser;
    private LoggerInterface&MockObject $logger;
    private HoldProcessor $processor;
    /** @var array<string, mixed> */
    private array $paymentInfo = [PaymentInfo::HOLD => true, PaymentInfo::SANDBOX => false];
    /** @var string[] */
    private array $comments = [];
    private string $state = Order::STATE_PENDING_PAYMENT;
    private string $status = 'pending_payment';
    private ?float $authorizedAmount = null;

    protected function setUp(): void
    {
        $this->payment = $this->createMock(Payment::class);
        $this->payment->method('getAdditionalInformation')
            ->willReturnCallback(fn (string $key) => $this->paymentInfo[$key] ?? null);
        $this->payment->method('setAdditionalInformation')
            ->willReturnCallback(function (string $key, $value) {
                $this->paymentInfo[$key] = $value;
                return $this->payment;
            });

        $this->order = $this->createMock(Order::class);
        $this->order->method('getPayment')->willReturn($this->payment);
        $this->order->method('getIncrementId')->willReturn('000000010');
        $this->order->method('getState')->willReturnCallback(fn () => $this->state);
        $this->order->method('getStatus')->willReturnCallback(fn () => $this->status);
        $this->order->method('setStatus')->willReturnCallback(function (string $status) {
            $this->status = $status;
            return $this->order;
        });
        $orderConfig = $this->createMock(OrderConfig::class);
        $orderConfig->method('getStateStatuses')->with(Order::STATE_PROCESSING, false)
            ->willReturn(['processing', HoldOrderStatus::CODE]);
        $orderConfig->method('getStateDefaultStatus')->willReturn('processing');
        $this->order->method('getConfig')->willReturn($orderConfig);
        // core moves an authorized order to processing with the default status
        $this->payment->method('registerAuthorizationNotification')->willReturnCallback(function (float $amount) {
            $this->authorizedAmount = $amount;
            $this->state = Order::STATE_PROCESSING;
            $this->status = 'processing';
            return $this->payment;
        });
        $this->order->method('getGrandTotal')->willReturn(1000.0);
        $this->order->method('getBaseGrandTotal')->willReturn(25.0);
        $this->order->method('getOrderCurrencyCode')->willReturn('UAH');
        $this->order->method('addCommentToStatusHistory')
            ->willReturnCallback(function ($comment) {
                $this->comments[] = (string)$comment;
                return $this->createMock(OrderStatusHistoryInterface::class);
            });

        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $this->orderSender = $this->createMock(OrderSender::class);
        $timezone = $this->createMock(TimezoneInterface::class);
        $timezone->method('date')->willReturnCallback(fn () => new \DateTime('2026-12-08 12:00:00'));
        $this->holdReleaser = $this->createMock(HoldReleaser::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $this->processor = new HoldProcessor(
            $this->orderRepository,
            $this->orderSender,
            $timezone,
            new HoldState(),
            $this->holdReleaser,
            new PaymentMatcher(),
            new HoldOrderStatus(),
            $this->logger
        );
    }

    public function testBlockedFundsAuthorizeTheOrder(): void
    {
        $this->payment->expects($this->once())->method('setTransactionId')->with('555');
        $this->payment->expects($this->once())->method('setIsTransactionClosed')->with(false);
        $this->payment->expects($this->never())->method('registerCaptureNotification');
        $this->orderRepository->expects($this->once())->method('save')->with($this->order);
        $this->orderSender->expects($this->once())->method('send')->with($this->order);

        $this->assertTrue($this->processor->apply($this->order, $this->payment, $this->liqPay('hold_wait')));

        $this->assertSame(25.0, $this->authorizedAmount);
        $this->assertSame(Order::STATE_PROCESSING, $this->state);
        $this->assertSame(HoldOrderStatus::CODE, $this->status);
        $this->assertSame('555', $this->paymentInfo[PaymentInfo::PAYMENT_ID]);
        $this->assertSame('hold_wait', $this->paymentInfo[PaymentInfo::STATUS]);
        $this->assertCount(1, $this->comments);
        $this->assertStringContainsString('Charge it by 2026-12-15', $this->comments[0]);
    }

    public function testSandboxBlockAuthorizesWithSandboxKeys(): void
    {
        $this->paymentInfo[PaymentInfo::SANDBOX] = true;
        $this->payment->expects($this->once())->method('registerAuthorizationNotification');

        $this->assertTrue($this->processor->apply($this->order, $this->payment, $this->liqPay('sandbox')));

        $this->assertStringContainsString('Sandbox payment', $this->comments[1]);
    }

    public function testRepeatedBlockDoesNothing(): void
    {
        $this->authorized();
        $this->state = Order::STATE_PROCESSING;
        $this->payment->expects($this->never())->method('registerAuthorizationNotification');
        $this->orderRepository->expects($this->never())->method('save');

        $this->assertTrue($this->processor->apply($this->order, $this->payment, $this->liqPay('hold_wait')));
    }

    public function testSandboxStatusAfterBlockIsNotACharge(): void
    {
        $this->authorized();
        $this->paymentInfo[PaymentInfo::SANDBOX] = true;
        $this->state = Order::STATE_PROCESSING;
        $this->payment->expects($this->never())->method('registerCaptureNotification');

        $this->assertTrue($this->processor->apply($this->order, $this->payment, $this->liqPay('sandbox')));

        $this->assertArrayNotHasKey(PaymentInfo::CAPTURED, $this->paymentInfo);
    }

    public function testWrongAmountIsNotAuthorizedAndNotedOnce(): void
    {
        $this->payment->expects($this->never())->method('registerAuthorizationNotification');
        $this->logger->expects($this->once())->method('error');

        $this->processor->apply($this->order, $this->payment, $this->liqPay('hold_wait', 1.0));
        $this->processor->apply($this->order, $this->payment, $this->liqPay('hold_wait', 1.0));

        $this->assertCount(1, $this->comments);
        $this->assertStringContainsString('was not authorized', $this->comments[0]);
    }

    public function testBlockForCanceledOrderIsReleased(): void
    {
        $this->state = Order::STATE_CANCELED;
        $this->holdReleaser->expects($this->once())->method('release')->with($this->order, $this->payment)
            ->willReturn(true);
        $this->payment->expects($this->never())->method('registerAuthorizationNotification');

        $this->assertTrue($this->processor->apply($this->order, $this->payment, $this->liqPay('hold_wait')));

        $this->assertCount(1, $this->comments);
        $this->assertStringContainsString('The funds were released', $this->comments[0]);
    }

    public function testReleasedBlockOfCanceledOrderIsNotReleasedAgain(): void
    {
        $this->state = Order::STATE_CANCELED;
        $this->paymentInfo[PaymentInfo::HOLD_RELEASED] = true;
        $this->holdReleaser->expects($this->never())->method('release');

        $this->processor->apply($this->order, $this->payment, $this->liqPay('hold_wait'));

        $this->assertSame([], $this->comments);
    }

    public function testFailedReleaseIsNotedOnceForTheCron(): void
    {
        $this->state = Order::STATE_CANCELED;
        $this->holdReleaser->method('release')->willThrowException(new LiqPayException(__('LiqPay is down.')));
        $this->logger->expects($this->exactly(2))->method('warning');

        $this->processor->apply($this->order, $this->payment, $this->liqPay('hold_wait'));
        $this->processor->apply($this->order, $this->payment, $this->liqPay('hold_wait'));

        $this->assertCount(1, $this->comments);
        $this->assertStringContainsString('could not be released: LiqPay is down.', $this->comments[0]);
        $this->assertArrayNotHasKey(PaymentInfo::HOLD_RELEASED, $this->paymentInfo);
    }

    public function testBlockAlreadyGoneForCanceledOrderAddsNoComment(): void
    {
        $this->state = Order::STATE_CANCELED;
        $this->holdReleaser->method('release')->willReturn(false);

        $this->processor->apply($this->order, $this->payment, $this->liqPay('hold_wait'));

        $this->assertSame([], $this->comments);
    }

    public function testFullChargeInLiqPayAccountCreatesInvoice(): void
    {
        $this->authorized();
        $this->state = Order::STATE_PROCESSING;
        $this->payment->expects($this->once())->method('setTransactionId')->with('555-capture');
        $this->payment->expects($this->once())->method('setParentTransactionId')->with('555');
        $this->payment->expects($this->once())->method('registerCaptureNotification')->with(25.0);
        $this->orderRepository->expects($this->once())->method('save');

        $this->assertTrue($this->processor->apply($this->order, $this->payment, $this->liqPay('success')));

        $this->assertTrue($this->paymentInfo[PaymentInfo::CAPTURED]);
        $this->assertSame([], $this->comments);
    }

    public function testPartialChargeInLiqPayAccountIsOnlyNoted(): void
    {
        $this->authorized();
        $this->state = Order::STATE_PROCESSING;
        $this->status = HoldOrderStatus::CODE;
        $this->payment->expects($this->never())->method('registerCaptureNotification');

        $this->assertTrue($this->processor->apply($this->order, $this->payment, $this->liqPay('success', 600.0)));

        $this->assertTrue($this->paymentInfo[PaymentInfo::CAPTURED]);
        $this->assertSame('processing', $this->status);
        $this->assertCount(1, $this->comments);
        $this->assertStringContainsString('charged 600 UAH', $this->comments[0]);
        $this->assertStringContainsString('Capture Offline', $this->comments[0]);
    }

    public function testChargeFromInvoiceHereIsNotRecordedAgain(): void
    {
        $this->authorized();
        $this->paymentInfo[PaymentInfo::CAPTURED] = true;
        $this->state = Order::STATE_PROCESSING;
        $this->payment->expects($this->never())->method('registerCaptureNotification');
        $this->orderRepository->expects($this->never())->method('save');

        $this->assertTrue($this->processor->apply($this->order, $this->payment, $this->liqPay('success')));
    }

    public function testChargeBeforeBlockWasSeenFallsBackToOneStepRules(): void
    {
        $this->payment->expects($this->never())->method('registerCaptureNotification');

        $this->assertFalse($this->processor->apply($this->order, $this->payment, $this->liqPay('success')));
    }

    public function testBlockReleasedInLiqPayIsNoted(): void
    {
        $this->authorized();
        $this->state = Order::STATE_PROCESSING;
        $this->status = HoldOrderStatus::CODE;

        $this->assertTrue($this->processor->apply($this->order, $this->payment, $this->liqPay('reversed')));

        $this->assertTrue($this->paymentInfo[PaymentInfo::HOLD_RELEASED]);
        $this->assertSame('processing', $this->status);
        $this->assertCount(1, $this->comments);
        $this->assertStringContainsString('can no longer be charged online', $this->comments[0]);
    }

    public function testBlockReleasedHereAddsNoSecondComment(): void
    {
        $this->authorized();
        $this->paymentInfo[PaymentInfo::HOLD_RELEASED] = true;
        $this->state = Order::STATE_CANCELED;

        $this->assertTrue($this->processor->apply($this->order, $this->payment, $this->liqPay('reversed')));

        $this->assertSame([], $this->comments);
        $this->assertSame('reversed', $this->paymentInfo[PaymentInfo::STATUS]);
    }

    public function testReleaseConfirmationForCanceledOrderAddsNoComment(): void
    {
        $this->state = Order::STATE_CANCELED;
        $this->paymentInfo[PaymentInfo::HOLD_RELEASED] = true;
        $this->paymentInfo[PaymentInfo::STATUS] = 'hold_wait';
        $this->orderRepository->expects($this->once())->method('save');

        $this->assertTrue($this->processor->apply($this->order, $this->payment, $this->liqPay('reversed')));

        $this->assertSame([], $this->comments);
        $this->assertSame('reversed', $this->paymentInfo[PaymentInfo::STATUS]);
    }

    public function testRefundAfterChargeFallsBackToOneStepRules(): void
    {
        $this->authorized();
        $this->paymentInfo[PaymentInfo::CAPTURED] = true;

        $this->assertFalse($this->processor->apply($this->order, $this->payment, $this->liqPay('reversed')));
    }

    public function testFailureFallsBackToOneStepRules(): void
    {
        $this->assertFalse($this->processor->apply($this->order, $this->payment, $this->liqPay('failure')));
    }

    /**
     * Mark the payment as authorized with LiqPay payment 555.
     *
     * @return void
     */
    private function authorized(): void
    {
        $this->paymentInfo[PaymentInfo::PAYMENT_ID] = '555';
        $this->paymentInfo[PaymentInfo::STATUS] = 'hold_wait';
    }

    /**
     * LiqPay payment with the given status.
     *
     * @param string $status
     * @param float $amount
     * @return LiqPayPayment
     */
    private function liqPay(string $status, float $amount = 1000.0): LiqPayPayment
    {
        return (new LiqPayPayment())
            ->setOrderId('000000010')
            ->setStatus($status)
            ->setPaymentId('555')
            ->setAmount($amount)
            ->setCurrency('UAH')
            ->setAction('hold');
    }
}
