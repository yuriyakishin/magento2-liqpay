<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Model\Gateway\Request;

use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Yu\LiqPay\Model\Config;
use Yu\LiqPay\Model\Gateway\Request\PaymentDataBuilder;
use Yu\LiqPay\Model\Gateway\SubjectReader;

class PaymentDataBuilderTest extends TestCase
{
    private PaymentDataBuilder $builder;

    protected function setUp(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getPublicKey')
            ->willReturnCallback(fn (int $storeId, bool $sandbox) => $storeId === 3 && $sandbox ? 'sb_pub' : 'pub');
        $store = $this->createMock(Store::class);
        $store->method('getFrontendName')->willReturn('Demo Store');
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->with(3)->willReturn($store);

        $this->builder = new PaymentDataBuilder($config, $storeManager, new SubjectReader());
    }

    public function testBuildsPaymentInOrderCurrency(): void
    {
        $subject = SubjectFactory::create($this, [
            'getStoreId' => 3,
            'getGrandTotal' => 99.999,
            'getOrderCurrencyCode' => 'USD',
            'getIncrementId' => '100000007',
        ], true);

        $this->assertSame([
            'version' => Config::API_VERSION,
            'public_key' => 'sb_pub',
            'action' => 'pay',
            'amount' => 100.0,
            'currency' => 'USD',
            'description' => 'Order #100000007, Demo Store',
            'order_id' => '100000007',
        ], $this->builder->build($subject));
    }

    public function testHoldPaymentOnlyBlocksTheFunds(): void
    {
        $subject = SubjectFactory::create($this, [
            'getStoreId' => 3,
            'getGrandTotal' => 10.0,
            'getOrderCurrencyCode' => 'UAH',
            'getIncrementId' => '100000009',
        ], false, true);

        $this->assertSame('hold', $this->builder->build($subject)['action']);
    }

    public function testLivePaymentUsesLiveKey(): void
    {
        $subject = SubjectFactory::create($this, [
            'getStoreId' => 3,
            'getGrandTotal' => 10.0,
            'getOrderCurrencyCode' => 'UAH',
            'getIncrementId' => '100000008',
        ]);

        $this->assertSame('pub', $this->builder->build($subject)['public_key']);
    }
}
