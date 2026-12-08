<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model\Gateway\Request;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Payment\Gateway\Request\BuilderInterface;
use Magento\Store\Model\ScopeInterface;
use Yu\LiqPay\Model\Gateway\SubjectReader;

/**
 * UTC time after which LiqPay stops accepting the payment: when core cancels the unpaid order.
 */
class ExpiredDateBuilder implements BuilderInterface
{
    public const XML_PATH_PENDING_LIFETIME = 'sales/orders/delete_pending_after';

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
        $order = $this->subjectReader->readOrder($buildSubject);
        $minutes = (int)$this->scopeConfig->getValue(
            self::XML_PATH_PENDING_LIFETIME,
            ScopeInterface::SCOPE_STORE,
            (int)$order->getStoreId()
        );
        if ($minutes <= 0 || !$order->getCreatedAt()) {
            return [];
        }
        // order created_at is stored in UTC
        $created = new \DateTimeImmutable((string)$order->getCreatedAt(), new \DateTimeZone('UTC'));

        return ['expired_date' => $created->modify(sprintf('+%d minutes', $minutes))->format('Y-m-d H:i:s')];
    }
}
