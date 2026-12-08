<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model\Gateway\Request;

use Magento\Payment\Gateway\Request\BuilderInterface;
use Magento\Store\Model\StoreManagerInterface;
use Yu\LiqPay\Model\Config;
use Yu\LiqPay\Model\Gateway\SubjectReader;

/**
 * Core "pay" or "hold" parameters: API version, public key, action, amount and currency of the order.
 */
class PaymentDataBuilder implements BuilderInterface
{
    public function __construct(
        private readonly Config $config,
        private readonly StoreManagerInterface $storeManager,
        private readonly SubjectReader $subjectReader,
    ) {
    }

    /**
     * @inheritdoc
     */
    public function build(array $buildSubject): array
    {
        $order = $this->subjectReader->readOrder($buildSubject);
        $storeId = (int)$order->getStoreId();
        $sandbox = $this->subjectReader->isSandbox($buildSubject);

        return [
            'version' => Config::API_VERSION,
            'public_key' => (string)$this->config->getPublicKey($storeId, $sandbox),
            'action' => $this->subjectReader->isHold($buildSubject) ? 'hold' : 'pay',
            'amount' => round((float)$order->getGrandTotal(), 2),
            'currency' => (string)$order->getOrderCurrencyCode(),
            'description' => (string)__(
                'Order #%1, %2',
                $order->getIncrementId(),
                $this->storeManager->getStore($storeId)->getFrontendName()
            ),
            'order_id' => (string)$order->getIncrementId(),
        ];
    }
}
