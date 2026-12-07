<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Model\Gateway\Command;

use Magento\Framework\DataObject;
use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\TestCase;
use Yu\LiqPay\Model\Config;
use Yu\LiqPay\Model\Gateway\Command\InitializeCommand;
use Yu\LiqPay\Model\PaymentInfo;

class InitializeCommandTest extends TestCase
{
    /**
     * @dataProvider modes
     */
    public function testOrderWaitsForPaymentWithoutEmail(bool $sandbox): void
    {
        $order = $this->createMock(Order::class);
        $order->method('getStoreId')->willReturn(2);
        $order->expects($this->once())->method('setCanSendNewEmailFlag')->with(false);
        $payment = $this->createMock(Payment::class);
        $payment->method('getOrder')->willReturn($order);
        $payment->expects($this->once())->method('setAdditionalInformation')->with(PaymentInfo::SANDBOX, $sandbox);
        $paymentDataObject = $this->createMock(PaymentDataObjectInterface::class);
        $paymentDataObject->method('getPayment')->willReturn($payment);
        $config = $this->createMock(Config::class);
        $config->method('isSandbox')->with(2)->willReturn($sandbox);
        $stateObject = new DataObject();

        (new InitializeCommand($config))->execute(['payment' => $paymentDataObject, 'stateObject' => $stateObject]);

        $this->assertSame(Order::STATE_PENDING_PAYMENT, $stateObject->getData('state'));
        $this->assertSame(Order::STATE_PENDING_PAYMENT, $stateObject->getData('status'));
        $this->assertFalse($stateObject->getData('is_notified'));
    }

    /**
     * Sandbox Mode values.
     *
     * @return array<string, array{bool}>
     */
    public static function modes(): array
    {
        return ['live keys' => [false], 'sandbox keys' => [true]];
    }
}
