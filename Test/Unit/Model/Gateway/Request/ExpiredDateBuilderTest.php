<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Model\Gateway\Request;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\TestCase;
use Yu\LiqPay\Model\Gateway\Request\ExpiredDateBuilder;
use Yu\LiqPay\Model\Gateway\SubjectReader;

class ExpiredDateBuilderTest extends TestCase
{
    public function testExpiresWhenCoreCancelsTheOrder(): void
    {
        $subject = SubjectFactory::create($this, ['getStoreId' => 1, 'getCreatedAt' => '2026-12-05 22:30:00']);

        $this->assertSame(
            ['expired_date' => '2026-12-06 06:30:00'],
            $this->builderWithLifetime('480')->build($subject)
        );
    }

    /**
     * @dataProvider noExpiryProvider
     * @param string|null $lifetime
     * @param string|null $createdAt
     */
    public function testNoExpiryWithoutLifetimeOrDate(?string $lifetime, ?string $createdAt): void
    {
        $subject = SubjectFactory::create($this, ['getStoreId' => 1, 'getCreatedAt' => $createdAt]);

        $this->assertSame([], $this->builderWithLifetime($lifetime)->build($subject));
    }

    /**
     * Lifetime settings and creation dates that give no expiry.
     *
     * @return array<string, array{string|null, string|null}>
     */
    public static function noExpiryProvider(): array
    {
        return [
            'lifetime disabled' => ['0', '2026-12-05 10:00:00'],
            'lifetime not set' => [null, '2026-12-05 10:00:00'],
            'order not saved yet' => ['480', null],
        ];
    }

    /**
     * Builder with the given pending payment order lifetime, in minutes.
     *
     * @param string|null $lifetime
     * @return ExpiredDateBuilder
     */
    private function builderWithLifetime(?string $lifetime): ExpiredDateBuilder
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')
            ->with(ExpiredDateBuilder::XML_PATH_PENDING_LIFETIME, ScopeInterface::SCOPE_STORE, 1)
            ->willReturn($lifetime);

        return new ExpiredDateBuilder($scopeConfig, new SubjectReader());
    }
}
