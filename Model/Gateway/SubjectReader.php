<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model\Gateway;

use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Payment\Gateway\Helper\SubjectReader as CoreSubjectReader;
use Magento\Sales\Api\Data\InvoiceInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Yu\LiqPay\Model\PaymentInfo;

/**
 * Reads the build subject passed to LiqPay request builders.
 *
 * The subject holds the standard "payment" data object and the full "order": the order adapter
 * inside the data object gives base-currency totals, while LiqPay is paid in the order currency.
 * Capture builders also get the "invoice" and the "amount" to charge in the order currency.
 */
class SubjectReader
{
    public const PAYMENT = 'payment';
    public const ORDER = 'order';
    // capture only: the invoice being paid and its total in the order currency
    public const INVOICE = 'invoice';
    public const AMOUNT = 'amount';

    /**
     * Payment data object of the subject.
     *
     * @param array<string, mixed> $subject
     * @return PaymentDataObjectInterface
     * @throws \InvalidArgumentException
     */
    public function readPayment(array $subject): PaymentDataObjectInterface
    {
        return CoreSubjectReader::readPayment($subject);
    }

    /**
     * Order being paid.
     *
     * @param array<string, mixed> $subject
     * @return OrderInterface
     * @throws \InvalidArgumentException
     */
    public function readOrder(array $subject): OrderInterface
    {
        if (!isset($subject[self::ORDER]) || !$subject[self::ORDER] instanceof OrderInterface) {
            throw new \InvalidArgumentException('Order should be provided.');
        }

        return $subject[self::ORDER];
    }

    /**
     * Invoice being captured.
     *
     * @param array<string, mixed> $subject
     * @return InvoiceInterface
     * @throws \InvalidArgumentException
     */
    public function readInvoice(array $subject): InvoiceInterface
    {
        if (!isset($subject[self::INVOICE]) || !$subject[self::INVOICE] instanceof InvoiceInterface) {
            throw new \InvalidArgumentException('Invoice should be provided.');
        }

        return $subject[self::INVOICE];
    }

    /**
     * Amount to capture, in the order currency.
     *
     * @param array<string, mixed> $subject
     * @return float
     * @throws \InvalidArgumentException
     */
    public function readAmount(array $subject): float
    {
        return (float)CoreSubjectReader::readAmount($subject);
    }

    /**
     * Whether the payment is made with the sandbox key pair.
     *
     * @param array<string, mixed> $subject
     * @return bool
     * @throws \InvalidArgumentException
     */
    public function isSandbox(array $subject): bool
    {
        return (bool)$this->readPayment($subject)->getPayment()->getAdditionalInformation(PaymentInfo::SANDBOX);
    }

    /**
     * Whether the funds are blocked first and charged from an invoice.
     *
     * @param array<string, mixed> $subject
     * @return bool
     * @throws \InvalidArgumentException
     */
    public function isHold(array $subject): bool
    {
        return (bool)$this->readPayment($subject)->getPayment()->getAdditionalInformation(PaymentInfo::HOLD);
    }
}
