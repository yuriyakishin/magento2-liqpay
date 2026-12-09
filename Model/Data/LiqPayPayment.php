<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model\Data;

use Yu\LiqPay\Api\Data\LiqPayPaymentInterface;
use Yu\LiqPay\Model\LiqPayStatus;

class LiqPayPayment implements LiqPayPaymentInterface
{
    private string $orderId = '';
    private ?string $paymentId = null;
    private string $status = '';
    private float $amount = 0.0;
    private string $currency = '';
    private string $action = '';
    private ?string $errCode = null;
    private ?string $errDescription = null;
    private array $rawData = [];

    /**
     * @inheritdoc
     */
    public function getOrderId(): string
    {
        return $this->orderId;
    }

    /**
     * @inheritdoc
     */
    public function setOrderId(string $orderId): self
    {
        $this->orderId = $orderId;
        return $this;
    }

    /**
     * @inheritdoc
     */
    public function getPaymentId(): ?string
    {
        return $this->paymentId;
    }

    /**
     * @inheritdoc
     */
    public function setPaymentId(?string $paymentId): self
    {
        $this->paymentId = $paymentId;
        return $this;
    }

    /**
     * @inheritdoc
     */
    public function getStatus(): string
    {
        return $this->status;
    }

    /**
     * @inheritdoc
     */
    public function setStatus(string $status): self
    {
        $this->status = $status;
        return $this;
    }

    /**
     * @inheritdoc
     */
    public function getAmount(): float
    {
        return $this->amount;
    }

    /**
     * @inheritdoc
     */
    public function setAmount(float $amount): self
    {
        $this->amount = $amount;
        return $this;
    }

    /**
     * @inheritdoc
     */
    public function getCurrency(): string
    {
        return $this->currency;
    }

    /**
     * @inheritdoc
     */
    public function setCurrency(string $currency): self
    {
        $this->currency = $currency;
        return $this;
    }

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
    public function getErrCode(): ?string
    {
        return $this->errCode;
    }

    /**
     * @inheritdoc
     */
    public function setErrCode(?string $errCode): self
    {
        $this->errCode = $errCode;
        return $this;
    }

    /**
     * @inheritdoc
     */
    public function getErrDescription(): ?string
    {
        return $this->errDescription;
    }

    /**
     * @inheritdoc
     */
    public function setErrDescription(?string $errDescription): self
    {
        $this->errDescription = $errDescription;
        return $this;
    }

    /**
     * @inheritdoc
     */
    public function isFinal(): bool
    {
        return in_array($this->status, LiqPayStatus::FINAL, true);
    }

    /**
     * @inheritdoc
     */
    public function getRawData(): array
    {
        return $this->rawData;
    }

    /**
     * @inheritdoc
     */
    public function setRawData(array $rawData): self
    {
        $this->rawData = $rawData;
        return $this;
    }
}
