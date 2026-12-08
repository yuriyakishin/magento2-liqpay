<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Cron;

use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use Magento\Store\Model\StoresConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Yu\LiqPay\Cron\SyncPendingPayments;
use Yu\LiqPay\Exception\LiqPayException;
use Yu\LiqPay\Model\Data\LiqPayPayment;
use Yu\LiqPay\Model\PaymentInfo;
use Yu\LiqPay\Model\PaymentProcessor;
use Yu\LiqPay\Model\ResourceModel\PendingOrders;
use Yu\LiqPay\Service\HttpClient;

class SyncPendingPaymentsTest extends TestCase
{
    private StoresConfig&MockObject $storesConfig;
    private PendingOrders&MockObject $pendingOrders;
    private HttpClient&MockObject $httpClient;
    private PaymentProcessor&MockObject $paymentProcessor;
    private LoggerInterface&MockObject $logger;
    private DateTime&MockObject $dateTime;
    private SyncPendingPayments $cron;
    /** @var array<int, Order> */
    private array $orders = [];

    protected function setUp(): void
    {
        $this->storesConfig = $this->createMock(StoresConfig::class);
        $this->pendingOrders = $this->createMock(PendingOrders::class);
        $orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $orderRepository->method('get')->willReturnCallback(fn (int $id) => $this->orders[$id]);
        $this->httpClient = $this->createMock(HttpClient::class);
        $this->paymentProcessor = $this->createMock(PaymentProcessor::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->dateTime = $this->createMock(DateTime::class);
        $this->dateTime->method('gmtDate')->with('G')->willReturn('13');

        $this->cron = new SyncPendingPayments(
            $this->storesConfig,
            $this->pendingOrders,
            $orderRepository,
            $this->httpClient,
            $this->paymentProcessor,
            $this->dateTime,
            $this->logger
        );
    }

    public function testFoundPaymentsAreProcessed(): void
    {
        $this->lifetimes([1 => '480']);
        $this->order(21, '000000021', true);
        $this->pendingOrders->expects($this->once())->method('getIds')
            ->with(1, 15, 480, $this->greaterThan(0))
            ->willReturn([21]);
        $liqPay = $this->liqPay('555');
        $this->httpClient->expects($this->once())->method('status')->with('000000021', 1, true)->willReturn($liqPay);
        $this->paymentProcessor->expects($this->once())->method('process')->with(21, $liqPay);

        $this->cron->execute();
    }

    public function testShortLifetimeShortensWait(): void
    {
        $this->lifetimes([1 => '20']);
        $this->pendingOrders->expects($this->once())->method('getIds')->with(1, 10, 20)->willReturn([]);

        $this->cron->execute();
    }

    public function testOrderWithoutPaymentIsLeftForCore(): void
    {
        $this->lifetimes([1 => '480']);
        $this->order(21, '000000021', false);
        $this->pendingOrders->method('getIds')->willReturn([21]);
        $this->httpClient->method('status')->willReturn($this->liqPay(null));
        $this->paymentProcessor->expects($this->never())->method('process');

        $this->cron->execute();
    }

    public function testOneFailureDoesNotStopOthers(): void
    {
        $this->lifetimes([1 => '480']);
        $this->order(21, '000000021', false);
        $this->order(22, '000000022', false);
        $this->pendingOrders->method('getIds')->willReturn([21, 22]);
        $this->httpClient->method('status')->willReturnCallback(
            fn (string $incrementId) => $incrementId === '000000021'
                ? throw new LiqPayException(__('LiqPay is not reachable.'))
                : $this->liqPay('556')
        );
        $this->logger->expects($this->once())->method('warning');
        $this->paymentProcessor->expects($this->once())->method('process')->with(22);

        $this->cron->execute();
    }

    public function testRepeatedFailuresStopTheStoreOnly(): void
    {
        $this->lifetimes([1 => '480', 2 => '480']);
        foreach ([21, 22, 23, 24] as $id) {
            $this->order($id, '0000000' . $id, false);
        }
        $this->order(31, '000000031', false);
        $this->pendingOrders->method('getIds')
            ->willReturnCallback(fn (int $storeId) => $storeId === 1 ? [21, 22, 23, 24] : [31]);
        $asked = [];
        $this->httpClient->method('status')->willReturnCallback(
            function (string $incrementId) use (&$asked) {
                $asked[] = $incrementId;
                if ($incrementId !== '000000031') {
                    throw new LiqPayException(__('LiqPay is not reachable.'));
                }
                return $this->liqPay('557');
            }
        );
        $this->paymentProcessor->expects($this->once())->method('process')->with(31);

        $this->cron->execute();

        $this->assertSame(['000000021', '000000022', '000000023', '000000031'], $asked);
    }

    public function testCanceledOrderPaidLaterIsNoted(): void
    {
        $this->lifetimes([1 => '480']);
        $this->order(41, '000000041', false, Order::STATE_CANCELED);
        $this->pendingOrders->method('getIds')->willReturn([]);
        $this->pendingOrders->expects($this->once())->method('getCanceledIds')->with(1, 480)->willReturn([41]);
        $liqPay = $this->liqPay('558');
        $this->httpClient->method('status')->willReturn($liqPay);
        $this->paymentProcessor->expects($this->once())->method('process')->with(41, $liqPay);

        $this->cron->execute();
    }

    public function testCanceledUnpaidOrderGetsNoComment(): void
    {
        $this->lifetimes([1 => '480']);
        $this->order(41, '000000041', false, Order::STATE_CANCELED);
        $this->pendingOrders->method('getCanceledIds')->willReturn([41]);
        $this->httpClient->method('status')->willReturn($this->liqPay('558', 'failure'));
        $this->paymentProcessor->expects($this->never())->method('process');

        $this->cron->execute();
    }

    public function testCanceledOrderAlreadyNotedIsNotAskedAgain(): void
    {
        $this->lifetimes([1 => '480']);
        $this->order(41, '000000041', false, Order::STATE_CANCELED, 'success');
        $this->pendingOrders->method('getCanceledIds')->willReturn([41]);
        $this->httpClient->expects($this->never())->method('status');

        $this->cron->execute();
    }

    public function testFundsBlockedForCanceledOrderAreProcessed(): void
    {
        $this->lifetimes([1 => '480']);
        $this->order(41, '000000041', false, Order::STATE_CANCELED, 'hold_wait', [PaymentInfo::HOLD => true]);
        $this->pendingOrders->method('getCanceledIds')->willReturn([41]);
        $liqPay = $this->liqPay('558', 'hold_wait');
        $this->httpClient->method('status')->willReturn($liqPay);
        // the processor releases the block, retrying an earlier failure
        $this->paymentProcessor->expects($this->once())->method('process')->with(41, $liqPay);

        $this->cron->execute();
    }

    public function testFailedReleaseIsRetriedAfterThePaymentLinkExpired(): void
    {
        $this->lifetimes([1 => '480']);
        $this->order(41, '000000041', false, Order::STATE_CANCELED, 'hold_wait', [PaymentInfo::HOLD => true]);
        $this->pendingOrders->method('getCanceledIds')->willReturn([]);
        $this->pendingOrders->expects($this->once())->method('getUnreleasedHoldIds')->with(1, 10)->willReturn([41]);
        $liqPay = $this->liqPay('558', 'hold_wait');
        $this->httpClient->method('status')->willReturn($liqPay);
        $this->paymentProcessor->expects($this->once())->method('process')->with(41, $liqPay);

        $this->cron->execute();
    }

    public function testOrderFoundTwiceIsCheckedOnce(): void
    {
        $this->lifetimes([1 => '480']);
        $this->order(41, '000000041', false, Order::STATE_CANCELED, 'hold_wait', [PaymentInfo::HOLD => true]);
        $this->pendingOrders->method('getCanceledIds')->willReturn([41]);
        $this->pendingOrders->method('getUnreleasedHoldIds')->willReturn([41]);
        $this->httpClient->expects($this->once())->method('status')->willReturn($this->liqPay('558', 'hold_wait'));

        $this->cron->execute();
    }

    public function testCanceledHoldOrderNotedAsChargedIsNotAskedAgain(): void
    {
        $this->lifetimes([1 => '480']);
        $this->order(41, '000000041', false, Order::STATE_CANCELED, 'success', [PaymentInfo::HOLD => true]);
        $this->pendingOrders->method('getCanceledIds')->willReturn([41]);
        $this->httpClient->expects($this->never())->method('status');

        $this->cron->execute();
    }

    /**
     * @dataProvider changesInTheLiqPayAccount
     * @param string $status
     */
    public function testChargeOrReleaseInTheLiqPayAccountIsProcessed(string $status): void
    {
        $this->lifetimes([1 => '480']);
        $this->order(51, '000000051', false, Order::STATE_PROCESSING, 'hold_wait', [PaymentInfo::HOLD => true]);
        $this->pendingOrders->expects($this->once())->method('getBlockedIds')->with(1, 10, 200, 13)->willReturn([51]);
        $liqPay = $this->liqPay('559', $status);
        $this->httpClient->method('status')->willReturn($liqPay);
        $this->paymentProcessor->expects($this->once())->method('process')->with(51, $liqPay);

        $this->cron->executeBlocked();
    }

    /**
     * Statuses after a charge or release in the LiqPay account.
     *
     * @return array<string, array{string}>
     */
    public static function changesInTheLiqPayAccount(): array
    {
        return ['charged' => ['success'], 'released' => ['reversed']];
    }

    /**
     * @dataProvider unchangedBlocks
     * @param string $status
     * @param bool $sandbox
     */
    public function testStillBlockedOrderIsLeftAsItIs(string $status, bool $sandbox): void
    {
        $this->lifetimes([1 => '480']);
        $this->order(51, '000000051', $sandbox, Order::STATE_PROCESSING, 'hold_wait', [PaymentInfo::HOLD => true]);
        $this->pendingOrders->method('getBlockedIds')->willReturn([51]);
        $this->httpClient->method('status')->willReturn($this->liqPay('559', $status));
        $this->paymentProcessor->expects($this->never())->method('process');

        $this->cron->executeBlocked();
    }

    /**
     * Statuses that leave a blocked order unchanged.
     *
     * @return array<string, array{string, bool}>
     */
    public static function unchangedBlocks(): array
    {
        return [
            'blocked' => ['hold_wait', false],
            'sandbox block' => ['sandbox', true],
            'unexpected status' => ['failure', false],
        ];
    }

    public function testBlockedCheckDoesNotAskPendingOrders(): void
    {
        $this->lifetimes([1 => '480']);
        $this->pendingOrders->method('getBlockedIds')->willReturn([]);
        $this->pendingOrders->expects($this->never())->method('getIds');
        $this->httpClient->expects($this->never())->method('status');

        $this->cron->executeBlocked();
    }

    public function testReleasedBlockOfCanceledOrderIsNotAskedAgain(): void
    {
        $this->lifetimes([1 => '480']);
        $this->order(41, '000000041', false, Order::STATE_CANCELED, 'hold_wait', [
            PaymentInfo::HOLD => true,
            PaymentInfo::HOLD_RELEASED => true,
        ]);
        $this->pendingOrders->method('getCanceledIds')->willReturn([41]);
        $this->httpClient->expects($this->never())->method('status');

        $this->cron->execute();
    }

    public function testBlockStatusOfOneStepCanceledOrderIsIgnored(): void
    {
        $this->lifetimes([1 => '480']);
        $this->order(41, '000000041', false, Order::STATE_CANCELED);
        $this->pendingOrders->method('getCanceledIds')->willReturn([41]);
        $this->httpClient->method('status')->willReturn($this->liqPay('558', 'hold_wait'));
        $this->paymentProcessor->expects($this->never())->method('process');

        $this->cron->execute();
    }

    /**
     * Pending order lifetime per store, as core config returns it.
     *
     * @param array<int, string> $lifetimes
     * @return void
     */
    private function lifetimes(array $lifetimes): void
    {
        $this->storesConfig->method('getStoresConfigByPath')
            ->with('sales/orders/delete_pending_after')
            ->willReturn($lifetimes);
    }

    /**
     * Register a LiqPay order.
     *
     * @param int $id
     * @param string $incrementId
     * @param bool $sandbox
     * @param string $state
     * @param string|null $noted Last LiqPay status noted on the order
     * @param array<string, mixed> $info Other payment additional information
     * @return void
     */
    private function order(
        int $id,
        string $incrementId,
        bool $sandbox,
        string $state = Order::STATE_PENDING_PAYMENT,
        ?string $noted = null,
        array $info = []
    ): void {
        $info += [PaymentInfo::SANDBOX => $sandbox, PaymentInfo::STATUS => $noted];
        $payment = $this->createMock(Payment::class);
        $payment->method('getAdditionalInformation')->willReturnCallback(fn (string $key) => $info[$key] ?? null);
        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getIncrementId')->willReturn($incrementId);
        $order->method('getStoreId')->willReturn(1);
        $order->method('getState')->willReturn($state);
        $this->orders[$id] = $order;
    }

    /**
     * LiqPay status answer.
     *
     * @param string|null $paymentId Null when LiqPay has no payment
     * @param string $status Status when there is a payment
     * @return LiqPayPayment
     */
    private function liqPay(?string $paymentId, string $status = 'success'): LiqPayPayment
    {
        return (new LiqPayPayment())
            ->setStatus($paymentId === null ? 'error' : $status)
            ->setPaymentId($paymentId);
    }
}
