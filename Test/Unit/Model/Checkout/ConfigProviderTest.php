<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Model\Checkout;

use Magento\Framework\UrlInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Yu\LiqPay\Model\Checkout\ConfigProvider;
use Yu\LiqPay\Model\Config;

class ConfigProviderTest extends TestCase
{
    public function testCheckoutConfig(): void
    {
        $store = $this->createMock(StoreInterface::class);
        $store->method('getId')->willReturn(3);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);
        $config = $this->createMock(Config::class);
        $config->method('isSandbox')->with(3)->willReturn(true);
        $urlBuilder = $this->createMock(UrlInterface::class);
        $urlBuilder->method('getUrl')->with('liqpay/checkout/redirect')
            ->willReturn('https://shop.test/liqpay/checkout/redirect/');

        $result = (new ConfigProvider($config, $storeManager, $urlBuilder))->getConfig();

        $this->assertSame(
            ['payment' => ['yu_liqpay' => [
                'sandbox' => true,
                'redirectUrl' => 'https://shop.test/liqpay/checkout/redirect/',
            ]]],
            $result
        );
    }
}
