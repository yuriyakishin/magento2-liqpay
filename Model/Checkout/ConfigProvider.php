<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model\Checkout;

use Magento\Checkout\Model\ConfigProviderInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;
use Yu\LiqPay\Model\Config;

/**
 * LiqPay data for the Luma checkout: sandbox marker and where to go after "Place Order".
 */
class ConfigProvider implements ConfigProviderInterface
{
    public function __construct(
        private readonly Config $config,
        private readonly StoreManagerInterface $storeManager,
        private readonly UrlInterface $urlBuilder,
    ) {
    }

    /**
     * Data for window.checkoutConfig.
     *
     * @return array<string, mixed>
     */
    public function getConfig(): array
    {
        $storeId = (int)$this->storeManager->getStore()->getId();

        return ['payment' => [Config::METHOD_CODE => [
            'sandbox' => $this->config->isSandbox($storeId),
            'redirectUrl' => $this->urlBuilder->getUrl('liqpay/checkout/redirect'),
        ]]];
    }
}
