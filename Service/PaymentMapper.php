<?php

declare(strict_types=1);

namespace Yu\LiqPay\Service;

use Yu\LiqPay\Api\Data\LiqPayPaymentInterface;
use Yu\LiqPay\Api\Data\LiqPayPaymentInterfaceFactory;

/**
 * Turns LiqPay callback or response fields into a payment object.
 */
class PaymentMapper
{
    public function __construct(
        private readonly LiqPayPaymentInterfaceFactory $paymentFactory,
    ) {
    }

    /**
     * Build a payment from LiqPay fields; non-scalar values of known fields are ignored, all fields stay raw.
     *
     * @param array<string, mixed> $data
     * @return LiqPayPaymentInterface
     */
    public function fromArray(array $data): LiqPayPaymentInterface
    {
        $payment = $this->paymentFactory->create();
        $payment->setOrderId((string)$this->scalar($data, 'order_id'))
            ->setPaymentId($this->scalar($data, 'payment_id'))
            ->setStatus((string)$this->scalar($data, 'status'))
            ->setAmount((float)$this->scalar($data, 'amount'))
            ->setCurrency((string)$this->scalar($data, 'currency'))
            ->setAction((string)$this->scalar($data, 'action'))
            ->setErrCode($this->scalar($data, 'err_code'))
            ->setErrDescription($this->scalar($data, 'err_description'))
            ->setRawData($data);

        return $payment;
    }

    /**
     * Scalar field as a string, or null when missing, empty or not scalar.
     *
     * @param array<string, mixed> $data
     * @param string $key
     * @return string|null
     */
    private function scalar(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;
        if (!is_scalar($value) || (string)$value === '') {
            return null;
        }

        return (string)$value;
    }
}
