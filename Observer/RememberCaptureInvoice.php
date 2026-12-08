<?php

declare(strict_types=1);

namespace Yu\LiqPay\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Payment;
use Yu\LiqPay\Model\Config;
use Yu\LiqPay\Model\Gateway\Command\CaptureCommand;

/**
 * Hands the invoice being captured to the capture command.
 *
 * Core dispatches sales_order_payment_capture right before calling the method's capture, which receives
 * only the base amount; LiqPay charges in the order currency, and fiscal data needs the invoice items.
 */
class RememberCaptureInvoice implements ObserverInterface
{
    /**
     * Put the invoice on the payment of a LiqPay order.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $payment = $observer->getEvent()->getData('payment');
        $invoice = $observer->getEvent()->getData('invoice');
        if ($payment instanceof Payment
            && $invoice instanceof Invoice
            && $payment->getMethod() === Config::METHOD_CODE
        ) {
            $payment->setData(CaptureCommand::INVOICE_KEY, $invoice);
        }
    }
}
