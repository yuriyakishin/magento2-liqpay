<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Model;

use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Yu\LiqPay\Exception\LiqPayException;
use Yu\LiqPay\Model\Config;
use Yu\LiqPay\Model\Data\LiqPayPayment;
use Yu\LiqPay\Model\PaymentInfo;
use Yu\LiqPay\Model\PaymentProcessor;
use Yu\LiqPay\Model\ReturnProcessor;
use Yu\LiqPay\Service\HttpClient;

class ReturnProcessorTest extends TestCase
{
    private const ORDER_ID = 10;

    private HttpClient&MockObject $httpClient;
    private PaymentProcessor&MockObject $paymentProcessor;
    private ReturnProcessor $returnProcessor;
    // state of the copy the return page loads; the processor reports the fresh state separately
    private string $loadedState = Order::STATE_PENDING_PAYMENT;
    private string $method = Config::METHOD_CODE;
    private bool $sandboxKeys = true;
    private bool $hold = false;

    protected function setUp(): void
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturnCallback(fn () => $this->method);
        $payment->method('getAdditionalInformation')
            ->willReturnCallback(fn (string $key) => [
                PaymentInfo::SANDBOX => $this->sandboxKeys,
                PaymentInfo::HOLD => $this->hold,
            ][$key] ?? null);

        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getIncrementId')->willReturn('000000010');
        $order->method('getStoreId')->willReturn(2);
        $order->method('getState')->willReturnCallback(fn () => $this->loadedState);

        $orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $orderRepository->method('get')->with(self::ORDER_ID)->willReturn($order);
        $this->httpClient = $this->createMock(HttpClient::class);
        $this->paymentProcessor = $this->createMock(PaymentProcessor::class);

        $this->returnProcessor = new ReturnProcessor(
            $orderRepository,
            $this->httpClient,
            $this->paymentProcessor,
            $this->createMock(LoggerInterface::class)
        );
    }

    public function testPaidOrderShowsSuccess(): void
    {
        $liqPay = $this->liqPay('success');
        $this->httpClient->expects($this->once())->method('status')->with('000000010', 2, true)->willReturn($liqPay);
        $this->paymentProcessor->expects($this->once())->method('process')
            ->with(self::ORDER_ID, $liqPay)
            ->willReturn(Order::STATE_PROCESSING);
        $this->paymentProcessor->expects($this->never())->method('cancelUnpaid');

        $this->assertSame(ReturnProcessor::RESULT_SUCCESS, $this->returnProcessor->process(self::ORDER_ID));
    }

    public function testOrderPaidByCallbackIsNotAskedAgain(): void
    {
        $this->loadedState = Order::STATE_PROCESSING;
        $this->httpClient->expects($this->never())->method('status');

        $this->assertSame(ReturnProcessor::RESULT_SUCCESS, $this->returnProcessor->process(self::ORDER_ID));
    }

    public function testFailedPaymentCancelsOrder(): void
    {
        $this->httpClient->method('status')->willReturn($this->liqPay('failure'));
        $this->paymentProcessor->method('process')->willReturn(Order::STATE_PENDING_PAYMENT);
        $this->paymentProcessor->expects($this->once())->method('cancelUnpaid')
            ->with(self::ORDER_ID, $this->stringContains('without paying'))
            ->willReturn(true);

        $this->assertSame(ReturnProcessor::RESULT_CANCELED, $this->returnProcessor->process(self::ORDER_ID));
    }

    public function testMissingPaymentCancelsOrder(): void
    {
        $this->httpClient->method('status')->willReturn($this->liqPay('error', null));
        $this->paymentProcessor->method('process')->willReturn(Order::STATE_PENDING_PAYMENT);
        $this->paymentProcessor->expects($this->once())->method('cancelUnpaid')->willReturn(true);

        $this->assertSame(ReturnProcessor::RESULT_CANCELED, $this->returnProcessor->process(self::ORDER_ID));
    }

    public function testOrderPaidMeanwhileIsNotReportedCanceled(): void
    {
        // the processor refused to cancel: a callback paid the order after the status request
        $this->httpClient->method('status')->willReturn($this->liqPay('failure'));
        $this->paymentProcessor->method('process')->willReturn(Order::STATE_PENDING_PAYMENT);
        $this->paymentProcessor->method('cancelUnpaid')->willReturn(false);

        $this->assertSame(ReturnProcessor::RESULT_PENDING, $this->returnProcessor->process(self::ORDER_ID));
    }

    public function testFreshStateWinsOverLoadedCopy(): void
    {
        // the loaded copy still says "pending payment", the order was paid meanwhile
        $this->httpClient->method('status')->willReturn($this->liqPay('failure'));
        $this->paymentProcessor->method('process')->willReturn(Order::STATE_PROCESSING);
        $this->paymentProcessor->expects($this->never())->method('cancelUnpaid');

        $this->assertSame(ReturnProcessor::RESULT_SUCCESS, $this->returnProcessor->process(self::ORDER_ID));
    }

    public function testIntermediateStatusShowsPending(): void
    {
        $this->httpClient->method('status')->willReturn($this->liqPay('processing'));
        $this->paymentProcessor->method('process')->willReturn(Order::STATE_PENDING_PAYMENT);
        $this->paymentProcessor->expects($this->never())->method('cancelUnpaid');

        $this->assertSame(ReturnProcessor::RESULT_PENDING, $this->returnProcessor->process(self::ORDER_ID));
    }

    public function testPaidButNotMatchingIsNotCanceled(): void
    {
        // amount mismatch: the processor leaves the order waiting, money may have been taken
        $this->httpClient->method('status')->willReturn($this->liqPay('success'));
        $this->paymentProcessor->method('process')->willReturn(Order::STATE_PENDING_PAYMENT);
        $this->paymentProcessor->expects($this->never())->method('cancelUnpaid');

        $this->assertSame(ReturnProcessor::RESULT_PENDING, $this->returnProcessor->process(self::ORDER_ID));
    }

    public function testLiqPayUnreachableShowsPending(): void
    {
        $this->httpClient->method('status')->willThrowException(new LiqPayException(__('LiqPay is not reachable.')));
        $this->paymentProcessor->expects($this->never())->method('process');
        $this->paymentProcessor->expects($this->never())->method('cancelUnpaid');

        $this->assertSame(ReturnProcessor::RESULT_PENDING, $this->returnProcessor->process(self::ORDER_ID));
    }

    public function testDatabaseErrorShowsPending(): void
    {
        $this->httpClient->method('status')->willReturn($this->liqPay('success'));
        $this->paymentProcessor->method('process')->willThrowException(new \RuntimeException('Deadlock found'));

        $this->assertSame(ReturnProcessor::RESULT_PENDING, $this->returnProcessor->process(self::ORDER_ID));
    }

    public function testCanceledUnpaidOrderGoesBackToCart(): void
    {
        $this->loadedState = Order::STATE_CANCELED;
        $this->httpClient->method('status')->willReturn($this->liqPay('failure'));
        $this->paymentProcessor->method('process')->willReturn(Order::STATE_CANCELED);

        $this->assertSame(ReturnProcessor::RESULT_CANCELED, $this->returnProcessor->process(self::ORDER_ID));
    }

    public function testCanceledButPaidOrderIsReported(): void
    {
        $this->loadedState = Order::STATE_CANCELED;
        $liqPay = $this->liqPay('success');
        $this->httpClient->method('status')->willReturn($liqPay);
        // the processor notes "paid after cancel" on the order
        $this->paymentProcessor->expects($this->once())->method('process')->with(self::ORDER_ID, $liqPay)
            ->willReturn(Order::STATE_CANCELED);

        $this->assertSame(
            ReturnProcessor::RESULT_PAID_AFTER_CANCEL,
            $this->returnProcessor->process(self::ORDER_ID)
        );
    }

    public function testCanceledOrderWithSandboxStatusOnLiveKeysIsNotPaid(): void
    {
        $this->loadedState = Order::STATE_CANCELED;
        $this->sandboxKeys = false;
        $this->httpClient->method('status')->willReturn($this->liqPay('sandbox'));
        $this->paymentProcessor->method('process')->willReturn(Order::STATE_CANCELED);

        $this->assertSame(ReturnProcessor::RESULT_CANCELED, $this->returnProcessor->process(self::ORDER_ID));
    }

    public function testBlockedFundsShowSuccess(): void
    {
        $this->hold = true;
        $this->httpClient->method('status')->willReturn($this->liqPay('hold_wait'));
        $this->paymentProcessor->method('process')->willReturn(Order::STATE_PROCESSING);

        $this->assertSame(ReturnProcessor::RESULT_SUCCESS, $this->returnProcessor->process(self::ORDER_ID));
    }

    /**
     * @dataProvider blockStatuses
     * @param string $status
     */
    public function testFundsBlockedForCanceledOrderAreReported(string $status): void
    {
        $this->hold = true;
        $this->loadedState = Order::STATE_CANCELED;
        $this->httpClient->method('status')->willReturn($this->liqPay($status));
        // the processor releases the block
        $this->paymentProcessor->expects($this->once())->method('process')->willReturn(Order::STATE_CANCELED);

        $this->assertSame(
            ReturnProcessor::RESULT_BLOCKED_AFTER_CANCEL,
            $this->returnProcessor->process(self::ORDER_ID)
        );
    }

    /**
     * Statuses of blocked funds; "sandbox" counts with the sandbox keys.
     *
     * @return array<string, array{string}>
     */
    public static function blockStatuses(): array
    {
        return ['blocked' => ['hold_wait'], 'sandbox block' => ['sandbox']];
    }

    public function testOtherMethodIsNotTouched(): void
    {
        $this->method = 'checkmo';
        $this->httpClient->expects($this->never())->method('status');

        $this->assertSame(ReturnProcessor::RESULT_SUCCESS, $this->returnProcessor->process(self::ORDER_ID));
    }

    /**
     * LiqPay payment with the given status.
     *
     * @param string $status
     * @param string|null $paymentId
     * @return LiqPayPayment
     */
    private function liqPay(string $status, ?string $paymentId = '555'): LiqPayPayment
    {
        return (new LiqPayPayment())
            ->setOrderId('000000010')
            ->setStatus($status)
            ->setPaymentId($paymentId)
            ->setAmount(1000.0)
            ->setCurrency('UAH')
            ->setAction('pay');
    }
}
