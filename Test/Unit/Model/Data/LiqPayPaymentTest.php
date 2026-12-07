<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Model\Data;

use PHPUnit\Framework\TestCase;
use Yu\LiqPay\Model\Data\LiqPayPayment;

class LiqPayPaymentTest extends TestCase
{
    /**
     * Statuses and whether they are final.
     *
     * @return array<string, array{string, bool}>
     */
    public static function statuses(): array
    {
        return [
            'success' => ['success', true],
            'sandbox' => ['sandbox', true],
            'failure' => ['failure', true],
            'error' => ['error', true],
            'reversed' => ['reversed', true],
            'processing' => ['processing', false],
            'wait_accept' => ['wait_accept', false],
            '3ds_verify' => ['3ds_verify', false],
            'empty' => ['', false],
        ];
    }

    /**
     * @dataProvider statuses
     */
    public function testIsFinal(string $status, bool $final): void
    {
        $payment = (new LiqPayPayment())->setStatus($status);

        $this->assertSame($final, $payment->isFinal());
    }

    public function testDefaults(): void
    {
        $payment = new LiqPayPayment();

        $this->assertSame('', $payment->getOrderId());
        $this->assertNull($payment->getPaymentId());
        $this->assertSame(0.0, $payment->getAmount());
        $this->assertNull($payment->getErrCode());
    }
}
