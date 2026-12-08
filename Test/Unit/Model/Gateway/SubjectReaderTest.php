<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Model\Gateway;

use Magento\Payment\Gateway\Data\OrderAdapterInterface;
use Magento\Payment\Gateway\Data\PaymentDataObject;
use Magento\Sales\Api\Data\InvoiceInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\TestCase;
use Yu\LiqPay\Model\Gateway\SubjectReader;
use Yu\LiqPay\Model\PaymentInfo;

class SubjectReaderTest extends TestCase
{
    private SubjectReader $reader;

    protected function setUp(): void
    {
        $this->reader = new SubjectReader();
    }

    public function testReadsOrder(): void
    {
        $order = $this->createMock(OrderInterface::class);

        $this->assertSame($order, $this->reader->readOrder([SubjectReader::ORDER => $order]));
    }

    public function testMissingOrderIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->reader->readOrder([SubjectReader::ORDER => 'not an order']);
    }

    public function testReadsCaptureInvoiceAndAmount(): void
    {
        $invoice = $this->createMock(InvoiceInterface::class);
        $subject = [SubjectReader::INVOICE => $invoice, SubjectReader::AMOUNT => '12.5'];

        $this->assertSame($invoice, $this->reader->readInvoice($subject));
        $this->assertSame(12.5, $this->reader->readAmount($subject));
    }

    public function testMissingInvoiceIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->reader->readInvoice([]);
    }

    public function testMissingPaymentIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->reader->isSandbox([]);
    }

    /**
     * @dataProvider sandboxProvider
     * @param mixed $stored
     * @param bool $expected
     */
    public function testSandboxFlagComesFromPayment(mixed $stored, bool $expected): void
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getAdditionalInformation')->with(PaymentInfo::SANDBOX)->willReturn($stored);
        $paymentDO = new PaymentDataObject($this->createMock(OrderAdapterInterface::class), $payment);

        $this->assertSame($expected, $this->reader->isSandbox([SubjectReader::PAYMENT => $paymentDO]));
    }

    /**
     * Stored flag values and how they are read.
     *
     * @return array<string, array{mixed, bool}>
     */
    public static function sandboxProvider(): array
    {
        return [
            'sandbox' => [true, true],
            'live' => [false, false],
            'not stored' => [null, false],
        ];
    }
}
