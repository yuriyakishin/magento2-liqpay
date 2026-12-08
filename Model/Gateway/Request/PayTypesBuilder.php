<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model\Gateway\Request;

use Magento\Payment\Gateway\Request\BuilderInterface;
use Yu\LiqPay\Model\Config;
use Yu\LiqPay\Model\Gateway\SubjectReader;

/**
 * Payment types shown on the LiqPay page; none configured means the LiqPay account settings apply.
 */
class PayTypesBuilder implements BuilderInterface
{
    public function __construct(
        private readonly Config $config,
        private readonly SubjectReader $subjectReader,
    ) {
    }

    /**
     * @inheritdoc
     */
    public function build(array $buildSubject): array
    {
        $payTypes = $this->config->getPayTypes((int)$this->subjectReader->readOrder($buildSubject)->getStoreId());

        return $payTypes ? ['paytypes' => implode(',', $payTypes)] : [];
    }
}
