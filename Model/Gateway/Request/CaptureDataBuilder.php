<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model\Gateway\Request;

use Magento\Payment\Gateway\Request\BuilderInterface;
use Yu\LiqPay\Model\Gateway\SubjectReader;

/**
 * Core hold_completion parameters: the order and the amount to charge in the order currency.
 */
class CaptureDataBuilder implements BuilderInterface
{
    public function __construct(
        private readonly SubjectReader $subjectReader,
    ) {
    }

    /**
     * @inheritdoc
     */
    public function build(array $buildSubject): array
    {
        return [
            'action' => 'hold_completion',
            'order_id' => (string)$this->subjectReader->readOrder($buildSubject)->getIncrementId(),
            'amount' => round($this->subjectReader->readAmount($buildSubject), 2),
        ];
    }
}
