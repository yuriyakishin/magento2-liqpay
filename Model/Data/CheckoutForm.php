<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model\Data;

use Yu\LiqPay\Api\Data\CheckoutFormInterface;

/**
 * Signed LiqPay checkout form.
 */
class CheckoutForm implements CheckoutFormInterface
{
    private string $action = '';
    private string $data = '';
    private string $signature = '';

    /**
     * @inheritdoc
     */
    public function getAction(): string
    {
        return $this->action;
    }

    /**
     * @inheritdoc
     */
    public function setAction(string $action): self
    {
        $this->action = $action;
        return $this;
    }

    /**
     * @inheritdoc
     */
    public function getData(): string
    {
        return $this->data;
    }

    /**
     * @inheritdoc
     */
    public function setData(string $data): self
    {
        $this->data = $data;
        return $this;
    }

    /**
     * @inheritdoc
     */
    public function getSignature(): string
    {
        return $this->signature;
    }

    /**
     * @inheritdoc
     */
    public function setSignature(string $signature): self
    {
        $this->signature = $signature;
        return $this;
    }
}
