<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Yu\LiqPay\Api\Data\LiqPayPaymentInterfaceFactory;
use Yu\LiqPay\Model\Data\LiqPayPayment;
use Yu\LiqPay\Service\PaymentMapper;

class PaymentMapperTest extends TestCase
{
    private PaymentMapper $mapper;

    protected function setUp(): void
    {
        $factory = $this->createMock(LiqPayPaymentInterfaceFactory::class);
        $factory->method('create')->willReturnCallback(fn () => new LiqPayPayment());
        $this->mapper = new PaymentMapper($factory);
    }

    public function testMapsFields(): void
    {
        $payment = $this->mapper->fromArray([
            'order_id' => '000000123',
            'payment_id' => 2417662437,
            'status' => 'success',
            'amount' => 150.5,
            'currency' => 'UAH',
            'action' => 'pay',
            'err_code' => 'limit',
            'err_description' => 'Limit exceeded',
        ]);

        $this->assertSame('000000123', $payment->getOrderId());
        $this->assertSame('2417662437', $payment->getPaymentId());
        $this->assertSame('success', $payment->getStatus());
        $this->assertSame(150.5, $payment->getAmount());
        $this->assertSame('UAH', $payment->getCurrency());
        $this->assertSame('pay', $payment->getAction());
        $this->assertSame('limit', $payment->getErrCode());
        $this->assertSame('Limit exceeded', $payment->getErrDescription());
    }

    public function testKeepsTheWholeResponse(): void
    {
        $data = ['order_id' => '000000123', 'status' => 'success', 'receipt' => ['number' => 'R-1']];

        $this->assertSame($data, $this->mapper->fromArray($data)->getRawData());
    }

    public function testMissingFieldsGiveDefaults(): void
    {
        $payment = $this->mapper->fromArray(['status' => 'error']);

        $this->assertSame('', $payment->getOrderId());
        $this->assertNull($payment->getPaymentId());
        $this->assertSame(0.0, $payment->getAmount());
        $this->assertNull($payment->getErrCode());
    }

    public function testNonScalarValuesAreIgnored(): void
    {
        $payment = $this->mapper->fromArray([
            'order_id' => ['x'],
            'payment_id' => '',
            'err_description' => ['nested' => true],
        ]);

        $this->assertSame('', $payment->getOrderId());
        $this->assertNull($payment->getPaymentId());
        $this->assertNull($payment->getErrDescription());
    }
}
