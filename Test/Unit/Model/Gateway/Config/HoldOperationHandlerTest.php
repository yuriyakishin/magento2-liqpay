<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Model\Gateway\Config;

use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\TestCase;
use Yu\LiqPay\Model\Gateway\Config\HoldOperationHandler;
use Yu\LiqPay\Model\Hold\HoldState;
use Yu\LiqPay\Model\PaymentInfo;

class HoldOperationHandlerTest extends TestCase
{
    /**
     * @dataProvider payments
     * @param array<string, mixed> $info
     * @param bool $expected
     */
    public function testOnlyOpenBlockAllowsOnlineOperations(array $info, bool $expected): void
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getAdditionalInformation')->willReturnCallback(fn (string $key) => $info[$key] ?? null);
        $paymentDataObject = $this->createMock(PaymentDataObjectInterface::class);
        $paymentDataObject->method('getPayment')->willReturn($payment);

        $handler = new HoldOperationHandler(new HoldState());

        $this->assertSame($expected, $handler->handle(['field' => 'can_capture', 'payment' => $paymentDataObject]));
    }

    /**
     * Payment states and whether funds can be charged or released online.
     *
     * @return array<string, array{array<string, mixed>, bool}>
     */
    public static function payments(): array
    {
        $blocked = [PaymentInfo::HOLD => true, PaymentInfo::PAYMENT_ID => '555'];

        return [
            'blocked' => [$blocked, true],
            'charge at once, paid' => [[PaymentInfo::PAYMENT_ID => '555'], false],
            'waiting for the block' => [[PaymentInfo::HOLD => true], false],
            'charged' => [$blocked + [PaymentInfo::CAPTURED => true], false],
            'released' => [$blocked + [PaymentInfo::HOLD_RELEASED => true], false],
        ];
    }

    public function testNoPaymentMeansNo(): void
    {
        $this->assertFalse((new HoldOperationHandler(new HoldState()))->handle(['field' => 'can_void']));
    }
}
