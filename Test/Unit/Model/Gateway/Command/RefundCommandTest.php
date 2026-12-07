<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Model\Gateway\Command;

use Magento\Framework\Exception\LocalizedException;
use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\ResourceModel\Order\Creditmemo\Collection as CreditmemoCollection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Yu\LiqPay\Exception\LiqPayException;
use Yu\LiqPay\Model\Data\LiqPayPayment;
use Yu\LiqPay\Model\Gateway\Command\RefundCommand;
use Yu\LiqPay\Model\PaymentInfo;
use Yu\LiqPay\Service\HttpClient;

class RefundCommandTest extends TestCase
{
    private Payment&MockObject $payment;
    private HttpClient&MockObject $httpClient;
    private RefundCommand $command;
    private ?string $transactionId = null;

    protected function setUp(): void
    {
        $creditmemos = $this->createMock(CreditmemoCollection::class);
        $creditmemos->method('getSize')->willReturn(1);
        $order = $this->createMock(Order::class);
        $order->method('getIncrementId')->willReturn('000000010');
        $order->method('getStoreId')->willReturn(2);
        $order->method('getCreditmemosCollection')->willReturn($creditmemos);

        $creditmemo = $this->createMock(Creditmemo::class);
        // order currency amount, base would be 10.0
        $creditmemo->method('getGrandTotal')->willReturn(400.0);

        $this->payment = $this->getMockBuilder(Payment::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'getOrder',
                'getAdditionalInformation',
                'setTransactionId',
                'setIsTransactionClosed',
                'getCreditmemo',
            ])
            ->getMock();
        $this->payment->method('getOrder')->willReturn($order);
        $this->payment->method('getCreditmemo')->willReturn($creditmemo);
        $this->payment->method('getAdditionalInformation')->willReturnCallback(
            fn (string $key) => [PaymentInfo::SANDBOX => true, PaymentInfo::PAYMENT_ID => '555'][$key] ?? null
        );
        $this->payment->method('setTransactionId')->willReturnCallback(function ($id) {
            $this->transactionId = $id;
            return $this->payment;
        });
        $this->payment->method('setIsTransactionClosed')->willReturnSelf();

        $this->httpClient = $this->createMock(HttpClient::class);
        $this->command = new RefundCommand($this->httpClient);
    }

    public function testRefundsCreditMemoTotalInOrderCurrency(): void
    {
        $this->httpClient->expects($this->once())->method('refund')
            ->with('000000010', 400.0, 2, true)
            ->willReturn((new LiqPayPayment())->setStatus('reversed')->setPaymentId('555'));

        $this->command->execute($this->subject(10.0));

        $this->assertSame('555-refund-2', $this->transactionId);
    }

    public function testLiqPayErrorStopsCreditMemo(): void
    {
        $this->httpClient->method('refund')
            ->willThrowException(new LiqPayException(__('LiqPay refused the refund: %1', 'Insufficient funds')));

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Insufficient funds');

        $this->command->execute($this->subject(10.0));
    }

    /**
     * Command subject as the payment adapter builds it.
     *
     * @param float $baseAmount
     * @return array<string, mixed>
     */
    private function subject(float $baseAmount): array
    {
        $paymentDO = $this->createMock(PaymentDataObjectInterface::class);
        $paymentDO->method('getPayment')->willReturn($this->payment);

        return ['payment' => $paymentDO, 'amount' => $baseAmount];
    }
}
