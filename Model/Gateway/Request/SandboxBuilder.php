<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model\Gateway\Request;

use Magento\Payment\Gateway\Request\BuilderInterface;
use Yu\LiqPay\Model\Gateway\SubjectReader;

/**
 * Sandbox flag for payments made with the sandbox key pair.
 */
class SandboxBuilder implements BuilderInterface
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
        return $this->subjectReader->isSandbox($buildSubject) ? ['sandbox' => 1] : [];
    }
}
