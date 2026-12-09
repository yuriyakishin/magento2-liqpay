<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Model;

use Magento\Framework\Event\ManagerInterface as EventManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Api\Data\OrderStatusHistoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\Order\Payment\Transaction\ManagerInterface as TransactionManagerInterface;
use Magento\Sales\Model\ResourceModel\Order\Collection as OrderCollection;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Yu\LiqPay\Model\Config;
use Yu\LiqPay\Model\Data\LiqPayPayment;
use Yu\LiqPay\Model\Hold\HoldProcessor;
use Yu\LiqPay\Model\OrderLock;
use Yu\LiqPay\Model\PaymentInfo;
use Yu\LiqPay\Model\PaymentMatcher;
use Yu\LiqPay\Model\PaymentProcessor;

class PaymentProcessorTest extends TestCase
{
    private const ORDER_ID = 10;

    private Order&MockObject $order;
    private Payment&MockObject $payment;
    private OrderRepositoryInterface&MockObject $orderRepository;
    private OrderCollectionFactory&MockObject $orderCollectionFactory;
    private LockManagerInterface&MockObject $lockManager;
    private TransactionManagerInterface&MockObject $transactionManager;
    private OrderSender&MockObject $orderSender;
    private LoggerInterface&MockObject $logger;
    private HoldProcessor&MockObject $holdProcessor;
    private EventManagerInterface&MockObject $eventManager;
    private PaymentProcessor $processor;
    /** @var array<string, mixed> */
    private array $paymentInfo = [PaymentInfo::SANDBOX => false];
    /** @var string[] */
    private array $comments = [];
    private string $state = Order::STATE_PENDING_PAYMENT;
    private string $paymentMethod = Config::METHOD_CODE;

    protected function setUp(): void
    {
        $this->payment = $this->createMock(Payment::class);
        $this->payment->method('getMethod')->willReturnCallback(fn () => $this->paymentMethod);
        $this->payment->method('getId')->willReturn(7);
        $this->payment->method('getAdditionalInformation')
            ->willReturnCallback(fn (string $key) => $this->paymentInfo[$key] ?? null);
        $this->payment->method('setAdditionalInformation')
            ->willReturnCallback(function (string $key, $value) {
                $this->paymentInfo[$key] = $value;
                return $this->payment;
            });
        $this->payment->method('setTransactionId')->willReturnSelf();
        $this->payment->method('setIsTransactionClosed')->willReturnSelf();

        $this->order = $this->createMock(Order::class);
        $this->order->method('getPayment')->willReturn($this->payment);
        $this->order->method('getId')->willReturn(self::ORDER_ID);
        $this->order->method('getEntityId')->willReturn(self::ORDER_ID);
        $this->order->method('getIncrementId')->willReturn('000000010');
        $this->order->method('getState')->willReturnCallback(fn () => $this->state);
        $this->order->method('getGrandTotal')->willReturn(1000.0);
        $this->order->method('getBaseGrandTotal')->willReturn(25.0);
        $this->order->method('getOrderCurrencyCode')->willReturn('UAH');
        $this->order->method('getEmailSent')->willReturn(null);
        $this->order->method('addCommentToStatusHistory')
            ->willReturnCallback(function ($comment) {
                $this->comments[] = (string)$comment;
                return $this->createMock(OrderStatusHistoryInterface::class);
            });

        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
        // the repository keeps loaded orders in memory: the processor must not read through it
        $this->orderRepository->expects($this->never())->method('get');
        $collection = $this->createMock(OrderCollection::class);
        $collection->method('addFieldToFilter')->with('entity_id', self::ORDER_ID)->willReturnSelf();
        $collection->method('getFirstItem')->willReturn($this->order);
        $this->orderCollectionFactory = $this->createMock(OrderCollectionFactory::class);
        $this->orderCollectionFactory->method('create')->willReturn($collection);
        $this->lockManager = $this->createMock(LockManagerInterface::class);
        $this->lockManager->method('lock')->willReturn(true);
        $this->transactionManager = $this->createMock(TransactionManagerInterface::class);
        $this->orderSender = $this->createMock(OrderSender::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $this->holdProcessor = $this->createMock(HoldProcessor::class);
        $this->eventManager = $this->createMock(EventManagerInterface::class);
        $this->processor = $this->processorWith($this->lockManager);
    }

    public function testSuccessCreatesInvoiceInBaseCurrency(): void
    {
        $this->payment->expects($this->once())->method('registerCaptureNotification')->with(25.0);
        $this->payment->expects($this->once())->method('setTransactionId')->with('555');
        $this->orderRepository->expects($this->once())->method('save')->with($this->order);
        $this->orderSender->expects($this->once())->method('send')->with($this->order);
        $this->lockManager->expects($this->once())->method('unlock')->with('yu_liqpay_order_10');

        $this->processor->process(self::ORDER_ID, $this->liqPay('success'));

        $this->assertSame('555', $this->paymentInfo[PaymentInfo::PAYMENT_ID]);
        $this->assertSame([], $this->comments);
    }

    public function testRepeatedSuccessDoesNothing(): void
    {
        $this->transactionManager->method('isTransactionExists')->with('555', 7, self::ORDER_ID)->willReturn(true);
        $this->payment->expects($this->never())->method('registerCaptureNotification');
        $this->orderRepository->expects($this->never())->method('save');

        $this->processor->process(self::ORDER_ID, $this->liqPay('success'));
    }

    public function testWrongAmountIsNotPaid(): void
    {
        $this->payment->expects($this->never())->method('registerCaptureNotification');
        $this->logger->expects($this->once())->method('error');

        $this->processor->process(self::ORDER_ID, $this->liqPay('success', 1.0));

        $this->assertCount(1, $this->comments);
        $this->assertStringContainsString('not marked as paid', $this->comments[0]);
    }

    public function testWrongCurrencyIsNotPaid(): void
    {
        $this->payment->expects($this->never())->method('registerCaptureNotification');

        $this->processor->process(self::ORDER_ID, $this->liqPay('success', 1000.0, 'USD'));

        $this->assertCount(1, $this->comments);
    }

    public function testRoundedAmountMatches(): void
    {
        $this->payment->expects($this->once())->method('registerCaptureNotification');

        $this->processor->process(self::ORDER_ID, $this->liqPay('success', 1000.004));
    }

    public function testPaidAfterCancelIsOnlyNoted(): void
    {
        $this->state = Order::STATE_CANCELED;
        $this->payment->expects($this->never())->method('registerCaptureNotification');
        $this->logger->expects($this->once())->method('warning');

        $this->processor->process(self::ORDER_ID, $this->liqPay('success'));

        $this->assertStringContainsString('after the order was canceled', $this->comments[0]);
    }

    public function testRepeatedProblemSuccessIsNotedOnce(): void
    {
        $this->payment->expects($this->never())->method('registerCaptureNotification');
        $this->logger->expects($this->once())->method('error');

        $this->processor->process(self::ORDER_ID, $this->liqPay('success', 1.0));
        $this->processor->process(self::ORDER_ID, $this->liqPay('success', 1.0));

        $this->assertCount(1, $this->comments);
    }

    public function testRepeatedPaidAfterCancelIsNotedOnce(): void
    {
        $this->state = Order::STATE_CANCELED;

        $this->processor->process(self::ORDER_ID, $this->liqPay('success'));
        $this->processor->process(self::ORDER_ID, $this->liqPay('success'));

        $this->assertCount(1, $this->comments);
    }

    public function testAlreadyProcessingOrderIsLeftAlone(): void
    {
        $this->state = Order::STATE_PROCESSING;
        $this->payment->expects($this->never())->method('registerCaptureNotification');
        $this->orderRepository->expects($this->never())->method('save');

        $this->processor->process(self::ORDER_ID, $this->liqPay('success'));
    }

    public function testSandboxStatusWithSandboxKeysIsPaid(): void
    {
        $this->paymentInfo[PaymentInfo::SANDBOX] = true;
        $this->payment->expects($this->once())->method('registerCaptureNotification');

        $this->processor->process(self::ORDER_ID, $this->liqPay('sandbox'));

        $this->assertStringContainsString('Sandbox payment', $this->comments[0]);
    }

    public function testSandboxStatusWithLiveKeysIsNotPaid(): void
    {
        $this->payment->expects($this->never())->method('registerCaptureNotification');

        $this->processor->process(self::ORDER_ID, $this->liqPay('sandbox'));

        $this->assertStringContainsString('not paid', $this->comments[0]);
    }

    public function testFailureIsNotedOnce(): void
    {
        $this->payment->expects($this->never())->method('registerCaptureNotification');

        $this->processor->process(self::ORDER_ID, $this->liqPay('failure')->setErrDescription('Limit exceeded'));
        $this->processor->process(self::ORDER_ID, $this->liqPay('failure')->setErrDescription('Limit exceeded'));

        $this->assertCount(1, $this->comments);
        $this->assertStringContainsString('Limit exceeded', $this->comments[0]);
        $this->assertSame('failure', $this->paymentInfo[PaymentInfo::STATUS]);
    }

    public function testIntermediateStatusIsNoted(): void
    {
        $this->processor->process(self::ORDER_ID, $this->liqPay('processing'));

        $this->assertStringContainsString('processing', $this->comments[0]);
    }

    public function testProcessedPaymentIsAnnounced(): void
    {
        $liqPay = $this->liqPay('success');
        $this->eventManager->expects($this->once())->method('dispatch')
            ->with(PaymentProcessor::EVENT_PROCESSED, ['order' => $this->order, 'liqpay_payment' => $liqPay]);

        $this->processor->process(self::ORDER_ID, $liqPay);
    }

    public function testFailingObserverDoesNotBreakProcessing(): void
    {
        $this->eventManager->method('dispatch')->willThrowException(new \RuntimeException('Observer bug'));
        $this->logger->expects($this->once())->method('error');
        $this->lockManager->expects($this->once())->method('unlock');

        $this->assertSame(
            Order::STATE_PENDING_PAYMENT,
            $this->processor->process(self::ORDER_ID, $this->liqPay('failure'))
        );
    }

    public function testOtherMethodIsNotAnnounced(): void
    {
        $this->paymentMethod = 'checkmo';
        $this->eventManager->expects($this->never())->method('dispatch');

        $this->processor->process(self::ORDER_ID, $this->liqPay('success'));
    }

    public function testOtherMethodIsIgnored(): void
    {
        $this->paymentMethod = 'checkmo';
        $this->orderRepository->expects($this->never())->method('save');

        $this->processor->process(self::ORDER_ID, $this->liqPay('success'));
    }

    public function testBusyOrderIsATemporaryError(): void
    {
        $lockManager = $this->createMock(LockManagerInterface::class);
        $lockManager->method('lock')->willReturn(false);
        $this->orderCollectionFactory->expects($this->never())->method('create');
        $processor = $this->processorWith($lockManager);

        $this->expectException(LocalizedException::class);

        $processor->process(self::ORDER_ID, $this->liqPay('success'));
    }

    public function testProcessReturnsFreshState(): void
    {
        $this->payment->method('registerCaptureNotification')->willReturnCallback(function () {
            $this->state = Order::STATE_PROCESSING;
            return $this->payment;
        });

        $state = $this->processor->process(self::ORDER_ID, $this->liqPay('success'));

        $this->assertSame(Order::STATE_PROCESSING, $state);
    }

    public function testUnpaidOrderIsCanceledUnderLock(): void
    {
        $this->order->method('canCancel')->willReturn(true);
        $this->order->expects($this->once())->method('cancel');
        $this->orderRepository->expects($this->once())->method('save')->with($this->order);
        $this->lockManager->expects($this->once())->method('unlock')->with('yu_liqpay_order_10');

        $this->assertTrue($this->processor->cancelUnpaid(self::ORDER_ID, 'Returned without paying.'));
        $this->assertSame(['Returned without paying.'], $this->comments);
    }

    public function testOrderPaidMeanwhileIsNotCanceled(): void
    {
        $this->state = Order::STATE_PROCESSING;
        $this->order->method('canCancel')->willReturn(true);
        $this->order->expects($this->never())->method('cancel');
        $this->orderRepository->expects($this->never())->method('save');

        $this->assertFalse($this->processor->cancelUnpaid(self::ORDER_ID, 'Returned without paying.'));
    }

    public function testBusyOrderIsNotCanceled(): void
    {
        $lockManager = $this->createMock(LockManagerInterface::class);
        $lockManager->method('lock')->willReturn(false);
        $this->order->expects($this->never())->method('cancel');
        $processor = $this->processorWith($lockManager);

        $this->assertFalse($processor->cancelUnpaid(self::ORDER_ID, 'Returned without paying.'));
    }

    /**
     * LiqPay payment for the test order.
     *
     * @param string $status
     * @param float $amount
     * @param string $currency
     * @return LiqPayPayment
     */
    private function liqPay(string $status, float $amount = 1000.0, string $currency = 'UAH'): LiqPayPayment
    {
        return (new LiqPayPayment())
            ->setOrderId('000000010')
            ->setPaymentId('555')
            ->setStatus($status)
            ->setAmount($amount)
            ->setCurrency($currency)
            ->setAction('pay');
    }

    public function testHoldPaymentGoesToHoldProcessor(): void
    {
        $this->paymentInfo[PaymentInfo::HOLD] = true;
        $this->holdProcessor->expects($this->once())->method('apply')->willReturn(true);
        $this->payment->expects($this->never())->method('registerCaptureNotification');

        $this->processor->process(self::ORDER_ID, $this->liqPay('hold_wait'));

        $this->assertSame([], $this->comments);
    }

    public function testHoldStatusNotHandledFallsBackToOneStepRules(): void
    {
        $this->paymentInfo[PaymentInfo::HOLD] = true;
        $this->holdProcessor->method('apply')->willReturn(false);
        $this->payment->expects($this->once())->method('registerCaptureNotification')->with(25.0);

        $this->processor->process(self::ORDER_ID, $this->liqPay('success'));
    }

    public function testOneStepPaymentSkipsHoldProcessor(): void
    {
        $this->holdProcessor->expects($this->never())->method('apply');

        $this->processor->process(self::ORDER_ID, $this->liqPay('success'));
    }

    /**
     * Processor using the given lock manager.
     *
     * @param LockManagerInterface $lockManager
     * @return PaymentProcessor
     */
    private function processorWith(LockManagerInterface $lockManager): PaymentProcessor
    {
        return new PaymentProcessor(
            $this->orderRepository,
            $this->orderCollectionFactory,
            new OrderLock($lockManager),
            $this->transactionManager,
            $this->orderSender,
            new PaymentMatcher(),
            $this->holdProcessor,
            $this->logger,
            $this->eventManager
        );
    }
}
