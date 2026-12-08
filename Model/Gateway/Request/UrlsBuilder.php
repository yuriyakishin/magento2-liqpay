<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model\Gateway\Request;

use Magento\Framework\UrlInterface;
use Magento\Payment\Gateway\Request\BuilderInterface;
use Yu\LiqPay\Model\Gateway\SubjectReader;

/**
 * Callback and customer return URLs on the storefront of the order's store.
 */
class UrlsBuilder implements BuilderInterface
{
    public function __construct(
        private readonly UrlInterface $urlBuilder,
        private readonly SubjectReader $subjectReader,
    ) {
    }

    /**
     * @inheritdoc
     */
    public function build(array $buildSubject): array
    {
        $storeId = (int)$this->subjectReader->readOrder($buildSubject)->getStoreId();

        return [
            'server_url' => $this->getUrl('liqpay/callback', $storeId),
            'result_url' => $this->getUrl('liqpay/checkout/return', $storeId),
        ];
    }

    /**
     * Absolute storefront URL of the given store.
     *
     * @param string $route
     * @param int $storeId
     * @return string
     */
    private function getUrl(string $route, int $storeId): string
    {
        return $this->urlBuilder->getUrl($route, ['_scope' => $storeId, '_secure' => true, '_nosid' => true]);
    }
}
