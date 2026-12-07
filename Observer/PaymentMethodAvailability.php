<?php

declare(strict_types=1);

namespace Yu\LiqPay\Observer;

use Magento\Framework\DataObject;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Payment\Model\MethodInterface;
use Magento\Quote\Api\Data\CartInterface;
use Yu\LiqPay\Model\Config;

/**
 * Hides LiqPay when the keys of the current mode are missing or the cart currency is not accepted by LiqPay.
 */
class PaymentMethodAvailability implements ObserverInterface
{
    public function __construct(
        private readonly Config $config,
    ) {
    }

    /**
     * Handle "payment_method_is_active".
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $event = $observer->getEvent();
        $method = $event->getData('method_instance');
        $quote = $event->getData('quote');
        $result = $event->getData('result');
        if (!$method instanceof MethodInterface
            || $method->getCode() !== Config::METHOD_CODE
            || !$quote instanceof CartInterface
            || !$result instanceof DataObject
            || !$result->getData('is_available')
        ) {
            return;
        }
        // LiqPay charges in the cart currency, not in the base currency core checks
        $currency = (string)$quote->getCurrency()?->getQuoteCurrencyCode();
        $currencySupported = $currency === '' || in_array($currency, Config::SUPPORTED_CURRENCIES, true);
        if (!$currencySupported || !$this->config->isConfigured((int)$quote->getStoreId())) {
            $result->setData('is_available', false);
        }
    }
}
