<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Model\Gateway\Request;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\TestCase;
use Yu\LiqPay\Model\Gateway\Request\LanguageBuilder;
use Yu\LiqPay\Model\Gateway\SubjectReader;

class LanguageBuilderTest extends TestCase
{
    /**
     * @dataProvider localeProvider
     * @param string|null $locale
     * @param string $expected
     */
    public function testLanguageFollowsStoreLocale(?string $locale, string $expected): void
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')
            ->with(LanguageBuilder::XML_PATH_LOCALE, ScopeInterface::SCOPE_STORE, 2)
            ->willReturn($locale);
        $builder = new LanguageBuilder($scopeConfig, new SubjectReader());

        $this->assertSame(
            ['language' => $expected],
            $builder->build(SubjectFactory::create($this, ['getStoreId' => 2]))
        );
    }

    /**
     * Store locales and the LiqPay page language.
     *
     * @return array<string, array{string|null, string}>
     */
    public static function localeProvider(): array
    {
        return [
            'ukrainian' => ['uk_UA', 'uk'],
            'other' => ['de_DE', 'en'],
            'not set' => [null, 'en'],
        ];
    }
}
