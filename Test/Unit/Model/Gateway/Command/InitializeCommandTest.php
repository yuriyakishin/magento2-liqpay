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
     * @param bool $sandbox
     * @param string|null $paymentAction
     * @param bool $hold
     */
    public function testOrderWaitsForPaymentWithoutEmail(bool $sandbox, ?string $paymentAction, bool $hold): void
    {
        $order = $this->createMock(Order::class);
        $order->method('getStoreId')->willReturn(2);
        $order->expects($this->once())->method('setCanSendNewEmailFlag')->with(false);
        $payment = $this->createMock(Payment::class);
        $payment->method('getOrder')->willReturn($order);
        $info = [];
        $payment->method('setAdditionalInformation')->willReturnCallback(
            function (string $key, $value) use (&$info, $payment) {
                $info[$key] = $value;
                return $payment;
            }
        );
        $paymentDataObject = $this->createMock(PaymentDataObjectInterface::class);
        $paymentDataObject->method('getPayment')->willReturn($payment);
        $config = $this->createMock(Config::class);
        $config->method('isSandbox')->with(2)->willReturn($sandbox);
        $stateObject = new DataObject();

        (new InitializeCommand($config))->execute([
            'payment' => $paymentDataObject,
            'paymentAction' => $paymentAction,
            'stateObject' => $stateObject,
        ]);

        $this->assertSame([PaymentInfo::SANDBOX => $sandbox, PaymentInfo::HOLD => $hold], $info);
        $this->assertSame(Order::STATE_PENDING_PAYMENT, $stateObject->getData('state'));
        $this->assertSame(Order::STATE_PENDING_PAYMENT, $stateObject->getData('status'));
        $this->assertFalse($stateObject->getData('is_notified'));
    }

    /**
     * Sandbox Mode and Payment Action values.
     *
     * @return array<string, array{bool, string|null, bool}>
     */
    public static function modes(): array
    {
        return [
            'live keys, charge at once' => [false, Config::PAYMENT_ACTION_SALE, false],
            'sandbox keys, charge at once' => [true, Config::PAYMENT_ACTION_SALE, false],
            'block funds' => [false, Config::PAYMENT_ACTION_AUTHORIZE, true],
            'no payment action' => [false, null, false],
        ];
    }
}
