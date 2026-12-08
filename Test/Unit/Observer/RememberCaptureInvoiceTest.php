<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Observer;

use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\TestCase;
use Yu\LiqPay\Model\Config;
use Yu\LiqPay\Model\Gateway\Command\CaptureCommand;
use Yu\LiqPay\Observer\RememberCaptureInvoice;

class RememberCaptureInvoiceTest extends TestCase
{
    public function testInvoiceIsHandedToLiqPayPayment(): void
    {
        $invoice = $this->createMock(Invoice::class);
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn(Config::METHOD_CODE);
        $payment->expects($this->once())->method('setData')->with(CaptureCommand::INVOICE_KEY, $invoice);

        (new RememberCaptureInvoice())->execute($this->observer($payment, $invoice));
    }

    public function testOtherMethodsAreNotTouched(): void
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn('checkmo');
        $payment->expects($this->never())->method('setData');

        (new RememberCaptureInvoice())->execute($this->observer($payment, $this->createMock(Invoice::class)));
    }

    /**
     * Observer of sales_order_payment_capture.
     *
     * @param Payment $payment
     * @param Invoice $invoice
     * @return Observer
     */
    private function observer(Payment $payment, Invoice $invoice): Observer
    {
        return new Observer(['event' => new Event(['payment' => $payment, 'invoice' => $invoice])]);
    }
}
