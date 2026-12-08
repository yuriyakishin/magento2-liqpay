<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Model\Hold;

use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Yu\LiqPay\Exception\LiqPayException;
use Yu\LiqPay\Model\Data\LiqPayPayment;
use Yu\LiqPay\Model\Hold\HoldReleaser;
use Yu\LiqPay\Model\PaymentInfo;
use Yu\LiqPay\Service\HttpClient;

class HoldReleaserTest extends TestCase
{
    private Order&MockObject $order;
    private Payment&MockObject $payment;
    private HttpClient&MockObject $httpClient;
    private HoldReleaser $releaser;
    /** @var array<string, mixed> */
    private array $paymentInfo = [PaymentInfo::SANDBOX => false];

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
        $this->order->method('getIncrementId')->willReturn('000000010');
        $this->order->method('getStoreId')->willReturn(2);
        $this->httpClient = $this->createMock(HttpClient::class);
        $this->releaser = new HoldReleaser($this->httpClient);
    }

    public function testBlockedFundsAreReleasedForTheBlockedAmount(): void
    {
        $this->httpClient->expects($this->once())->method('status')->with('000000010', 2, false)
            ->willReturn($this->liqPay('hold_wait', 812.5));
        $this->httpClient->expects($this->once())->method('refund')->with('000000010', 812.5, 2, false);

        $this->assertTrue($this->releaser->release($this->order, $this->payment));

        $this->assertTrue($this->paymentInfo[PaymentInfo::HOLD_RELEASED]);
    }

    public function testSandboxBlockIsReleasedWithSandboxKeys(): void
    {
        $this->paymentInfo[PaymentInfo::SANDBOX] = true;
        $this->httpClient->method('status')->with('000000010', 2, true)->willReturn($this->liqPay('sandbox'));
        $this->httpClient->expects($this->once())->method('refund')->with('000000010', 100.0, 2, true);

        $this->assertTrue($this->releaser->release($this->order, $this->payment));
    }

    public function testChargedFundsAreNeverRefunded(): void
    {
        $this->httpClient->method('status')->willReturn($this->liqPay('success'));
        $this->httpClient->expects($this->never())->method('refund');

        $this->expectException(LiqPayException::class);

        try {
            $this->releaser->release($this->order, $this->payment);
        } finally {
            $this->assertArrayNotHasKey(PaymentInfo::HOLD_RELEASED, $this->paymentInfo);
        }
    }

    public function testBlockAlreadyGoneIsMarkedReleased(): void
    {
        $this->httpClient->method('status')->willReturn($this->liqPay('reversed'));
        $this->httpClient->expects($this->never())->method('refund');

        $this->assertFalse($this->releaser->release($this->order, $this->payment));

        $this->assertTrue($this->paymentInfo[PaymentInfo::HOLD_RELEASED]);
    }

    public function testUnknownPaymentHasNothingToRelease(): void
    {
        $this->httpClient->method('status')->willReturn($this->liqPay('error')->setPaymentId(null));
        $this->httpClient->expects($this->never())->method('refund');

        $this->assertFalse($this->releaser->release($this->order, $this->payment));
    }

    public function testReleasedPaymentIsNotAskedAgain(): void
    {
        $this->paymentInfo[PaymentInfo::HOLD_RELEASED] = true;
        $this->httpClient->expects($this->never())->method('status');

        $this->assertFalse($this->releaser->release($this->order, $this->payment));
    }

    /**
     * LiqPay status answer.
     *
     * @param string $status
     * @param float $amount
     * @return LiqPayPayment
     */
    private function liqPay(string $status, float $amount = 100.0): LiqPayPayment
    {
        return (new LiqPayPayment())->setStatus($status)->setPaymentId('555')->setAmount($amount);
    }
}
