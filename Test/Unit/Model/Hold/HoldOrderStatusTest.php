<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Model\Hold;

use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Config as OrderConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Yu\LiqPay\Model\Hold\HoldOrderStatus;

class HoldOrderStatusTest extends TestCase
{
    private Order&MockObject $order;
    private OrderConfig&MockObject $orderConfig;
    private string $state = Order::STATE_PROCESSING;
    private ?string $status = 'processing';

    protected function setUp(): void
    {
        $this->orderConfig = $this->createMock(OrderConfig::class);
        $this->orderConfig->method('getStateDefaultStatus')->willReturn('processing');
        $this->order = $this->createMock(Order::class);
        $this->order->method('getConfig')->willReturn($this->orderConfig);
        $this->order->method('getState')->willReturnCallback(fn () => $this->state);
        $this->order->method('getStatus')->willReturnCallback(fn () => $this->status);
        $this->order->method('setStatus')->willReturnCallback(function (string $status) {
            $this->status = $status;
            return $this->order;
        });
    }

    public function testProcessingOrderIsMarkedBlocked(): void
    {
        $this->assigned(['processing', HoldOrderStatus::CODE]);

        (new HoldOrderStatus())->markBlocked($this->order);

        $this->assertSame(HoldOrderStatus::CODE, $this->status);
    }

    public function testStatusUnassignedByTheShopIsNotUsed(): void
    {
        $this->assigned(['processing']);

        (new HoldOrderStatus())->markBlocked($this->order);

        $this->assertSame('processing', $this->status);
    }

    public function testOrderInReviewIsNotMarked(): void
    {
        $this->state = Order::STATE_PAYMENT_REVIEW;
        $this->status = 'fraud';
        $this->assigned(['processing', HoldOrderStatus::CODE]);

        (new HoldOrderStatus())->markBlocked($this->order);

        $this->assertSame('fraud', $this->status);
    }

    public function testBlockedStatusIsCleared(): void
    {
        $this->status = HoldOrderStatus::CODE;

        (new HoldOrderStatus())->clear($this->order);

        $this->assertSame('processing', $this->status);
    }

    public function testOtherStatusIsKept(): void
    {
        $this->status = 'custom_processing';

        (new HoldOrderStatus())->clear($this->order);

        $this->assertSame('custom_processing', $this->status);
    }

    /**
     * Statuses the shop assigned to the processing state.
     *
     * @param string[] $statuses
     * @return void
     */
    private function assigned(array $statuses): void
    {
        $this->orderConfig->method('getStateStatuses')->with(Order::STATE_PROCESSING, false)->willReturn($statuses);
    }
}
