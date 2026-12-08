<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Model\Gateway\Request;

use Magento\Payment\Gateway\Data\OrderAdapterInterface;
use Magento\Payment\Gateway\Data\PaymentDataObject;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\TestCase;
use Yu\LiqPay\Model\Gateway\SubjectReader;
use Yu\LiqPay\Model\PaymentInfo;

/**
 * Build subjects for request builder tests.
 */
class SubjectFactory
{
    /**
     * Subject with an order mock configured by the given getter results.
     *
     * @param TestCase $test
     * @param array<string, mixed> $orderData getter name => return value
     * @param bool $sandbox
     * @param bool $hold Whether the payment blocks the funds first
     * @return array<string, mixed>
     */
    public static function create(TestCase $test, array $orderData, bool $sandbox = false, bool $hold = false): array
    {
        $generator = $test->getMockBuilder(Order::class)->disableOriginalConstructor();
        $order = $generator->onlyMethods(array_keys($orderData))->getMock();
        foreach ($orderData as $method => $value) {
            $order->method($method)->willReturn($value);
        }
        $payment = $test->getMockBuilder(Payment::class)->disableOriginalConstructor()
            ->onlyMethods(['getAdditionalInformation'])->getMock();
        $info = [PaymentInfo::SANDBOX => $sandbox, PaymentInfo::HOLD => $hold];
        $payment->method('getAdditionalInformation')->willReturnCallback(fn (string $key) => $info[$key] ?? null);
        $orderAdapter = $test->getMockBuilder(OrderAdapterInterface::class)->getMock();

        return [
            SubjectReader::PAYMENT => new PaymentDataObject($orderAdapter, $payment),
            SubjectReader::ORDER => $order,
        ];
    }
}
