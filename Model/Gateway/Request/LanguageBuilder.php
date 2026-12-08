<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model\Gateway\Request;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Payment\Gateway\Request\BuilderInterface;
use Magento\Store\Model\ScopeInterface;
use Yu\LiqPay\Model\Gateway\SubjectReader;

/**
 * LiqPay page language: Ukrainian for Ukrainian stores, English otherwise.
 */
class LanguageBuilder implements BuilderInterface
{
    public const XML_PATH_LOCALE = 'general/locale/code';

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly SubjectReader $subjectReader,
    ) {
    }

    /**
     * @inheritdoc
     */
    public function build(array $buildSubject): array
    {
        $storeId = (int)$this->subjectReader->readOrder($buildSubject)->getStoreId();
        $locale = (string)$this->scopeConfig->getValue(self::XML_PATH_LOCALE, ScopeInterface::SCOPE_STORE, $storeId);

        return ['language' => $locale === 'uk_UA' ? 'uk' : 'en'];
    }
}
