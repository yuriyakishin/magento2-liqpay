<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Model\Gateway\Request;

use Magento\Framework\UrlInterface;
use PHPUnit\Framework\TestCase;
use Yu\LiqPay\Model\Gateway\Request\UrlsBuilder;
use Yu\LiqPay\Model\Gateway\SubjectReader;

class UrlsBuilderTest extends TestCase
{
    public function testUrlsPointToTheOrderStore(): void
    {
        $urlBuilder = $this->createMock(UrlInterface::class);
        $urlBuilder->method('getUrl')->willReturnCallback(
            function (string $route, array $params): string {
                $this->assertSame(['_scope' => 5, '_secure' => true, '_nosid' => true], $params);

                return 'https://store5.test/' . $route . '/';
            }
        );
        $builder = new UrlsBuilder($urlBuilder, new SubjectReader());

        $this->assertSame([
            'server_url' => 'https://store5.test/liqpay/callback/',
            'result_url' => 'https://store5.test/liqpay/checkout/return/',
        ], $builder->build(SubjectFactory::create($this, ['getStoreId' => 5])));
    }
}
