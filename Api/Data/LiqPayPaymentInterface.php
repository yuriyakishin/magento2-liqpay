<?php

declare(strict_types=1);

namespace Yu\LiqPay\Api\Data;

/**
 * Payment as reported by LiqPay in a callback or a status/refund response.
 */
interface LiqPayPaymentInterface
{
    public const ORDER_ID = 'order_id';
    public const PAYMENT_ID = 'payment_id';
    public const STATUS = 'status';
    public const AMOUNT = 'amount';
    public const CURRENCY = 'currency';
    public const ACTION = 'action';
    public const ERR_CODE = 'err_code';
    public const ERR_DESCRIPTION = 'err_description';

    /**
     * Get the shop order ID sent to LiqPay (order increment ID).
     *
     * @return string
     */
    public function getOrderId(): string;

    /**
     * Set the shop order ID.
     *
     * @param string $orderId
     * @return $this
     */
    public function setOrderId(string $orderId): self;

    /**
     * Get the LiqPay payment ID; null when LiqPay has no payment for the order.
     *
     * @return string|null
     */
    public function getPaymentId(): ?string;

    /**
     * Set the LiqPay payment ID.
     *
     * @param string|null $paymentId
     * @return $this
     */
    public function setPaymentId(?string $paymentId): self;

    /**
     * Get the LiqPay payment status, e.g. "success", "failure", "processing".
     *
     * @return string
     */
    public function getStatus(): string;

    /**
     * Set the LiqPay payment status.
     *
     * @param string $status
     * @return $this
     */
    public function setStatus(string $status): self;

    /**
     * Get the paid amount in the payment currency.
     *
     * @return float
     */
    public function getAmount(): float;

    /**
     * Set the paid amount.
     *
     * @param float $amount
     * @return $this
     */
    public function setAmount(float $amount): self;

    /**
     * Get the payment currency code.
     *
     * @return string
     */
    public function getCurrency(): string;

    /**
     * Set the payment currency code.
     *
     * @param string $currency
     * @return $this
     */
    public function setCurrency(string $currency): self;

    /**
     * Get the LiqPay action, e.g. "pay".
     *
     * @return string
     */
    public function getAction(): string;

    /**
     * Set the LiqPay action.
     *
     * @param string $action
     * @return $this
     */
    public function setAction(string $action): self;

    /**
     * Get the LiqPay error code, if any.
     *
     * @return string|null
     */
    public function getErrCode(): ?string;

    /**
     * Set the LiqPay error code.
     *
     * @param string|null $errCode
     * @return $this
     */
    public function setErrCode(?string $errCode): self;

    /**
     * Get the LiqPay error description, if any.
     *
     * @return string|null
     */
    public function getErrDescription(): ?string;

    /**
     * Set the LiqPay error description.
     *
     * @param string|null $errDescription
     * @return $this
     */
    public function setErrDescription(?string $errDescription): self;

    /**
     * Whether the status is final and will not change on its own.
     *
     * @return bool
     */
    public function isFinal(): bool;

    /**
     * Every field of the LiqPay callback or response, including the ones this object has no getter for.
     *
     * @return mixed[] Field name => value, as LiqPay sent it
     */
    public function getRawData(): array;

    /**
     * Set every field of the LiqPay callback or response.
     *
     * @param mixed[] $rawData Field name => value, as LiqPay sent it
     * @return $this
     */
    public function setRawData(array $rawData): self;
}
