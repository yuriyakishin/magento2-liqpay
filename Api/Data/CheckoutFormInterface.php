<?php

declare(strict_types=1);

namespace Yu\LiqPay\Api\Data;

/**
 * Signed LiqPay checkout form: POST "data" and "signature" to the action URL.
 *
 * @api
 */
interface CheckoutFormInterface
{
    public const ACTION = 'action';
    public const DATA = 'data';
    public const SIGNATURE = 'signature';

    /**
     * Get the LiqPay checkout URL the form is posted to.
     *
     * @return string
     */
    public function getAction(): string;

    /**
     * Set the LiqPay checkout URL.
     *
     * @param string $action
     * @return $this
     */
    public function setAction(string $action): self;

    /**
     * Get the base64-encoded JSON payment parameters.
     *
     * @return string
     */
    public function getData(): string;

    /**
     * Set the base64-encoded JSON payment parameters.
     *
     * @param string $data
     * @return $this
     */
    public function setData(string $data): self;

    /**
     * Get the signature of the payment parameters.
     *
     * @return string
     */
    public function getSignature(): string;

    /**
     * Set the signature of the payment parameters.
     *
     * @param string $signature
     * @return $this
     */
    public function setSignature(string $signature): self;
}
