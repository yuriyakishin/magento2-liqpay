<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model\Gateway\Command;

use Magento\Framework\Exception\LocalizedException;
use Magento\Payment\Gateway\CommandInterface;
use Magento\Payment\Gateway\Helper\SubjectReader;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\Payment;
use Yu\LiqPay\Model\PaymentInfo;
use Yu\LiqPay\Service\HttpClient;

/**
 * Refunds a credit memo online through LiqPay, fully or partly.
 */
class RefundCommand implements CommandInterface
{
    public function __construct(
        private readonly HttpClient $httpClient,
    ) {
    }

    /**
     * Ask LiqPay to return the credit memo total to the customer.
     *
     * A LiqPay refusal is thrown, so the credit memo is not saved.
     *
     * @param array<string, mixed> $commandSubject
     * @return null
     * @throws LocalizedException
     */
    public function execute(array $commandSubject)
    {
        $payment = SubjectReader::readPayment($commandSubject)->getPayment();
        $creditmemo = $payment instanceof Payment ? $payment->getCreditmemo() : null;
        if (!$creditmemo instanceof Creditmemo) {
            throw new LocalizedException(__('The refund can be made online from a credit memo only.'));
        }
        $order = $payment->getOrder();

        // LiqPay refunds in the payment currency, which is the order currency; the subject amount is base
        $this->httpClient->refund(
            (string)$order->getIncrementId(),
            (float)$creditmemo->getGrandTotal(),
            (int)$order->getStoreId(),
            (bool)$payment->getAdditionalInformation(PaymentInfo::SANDBOX)
        );

        // one capture can be refunded several times: each refund needs its own transaction ID
        $refundNumber = (int)$order->getCreditmemosCollection()->getSize() + 1;
        $payment->setTransactionId(
            sprintf('%s-refund-%d', (string)$payment->getAdditionalInformation(PaymentInfo::PAYMENT_ID), $refundNumber)
        );
        $payment->setIsTransactionClosed(true);

        return null;
    }
}
