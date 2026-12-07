<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Observer;

use Magento\Framework\DataObject;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Payment\Model\MethodInterface;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Api\Data\CurrencyInterface;
use PHPUnit\Framework\TestCase;
use Yu\LiqPay\Model\Config;
use Yu\LiqPay\Observer\PaymentMethodAvailability;

class PaymentMethodAvailabilityTest extends TestCase
{
    /**
     * @dataProvider cases
     */
    public function testAvailability(string $code, bool $configured, string $currency, bool $expected): void
    {
        $config = $this->createMock(Config::class);
        $config->method('isConfigured')->with(4)->willReturn($configured);
        $result = new DataObject(['is_available' => true]);

        (new PaymentMethodAvailability($config))->execute($this->observer($code, $currency, $result));

        $this->assertSame($expected, $result->getData('is_available'));
    }

    /**
     * Method code, keys set, quote currency, expected availability.
     *
     * @return array<string, array{string, bool, string, bool}>
     */
    public static function cases(): array
    {
        return [
            'UAH with keys' => ['yu_liqpay', true, 'UAH', true],
            'EUR with keys' => ['yu_liqpay', true, 'EUR', true],
            'no keys' => ['yu_liqpay', false, 'UAH', false],
            'unsupported currency' => ['yu_liqpay', true, 'PLN', false],
            'currency not known yet' => ['yu_liqpay', true, '', true],
            'other method untouched' => ['checkmo', false, 'PLN', true],
        ];
    }

    public function testAlreadyUnavailableStaysUnavailable(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('isConfigured')->willReturn(true);
        $result = new DataObject(['is_available' => false]);

        (new PaymentMethodAvailability($config))->execute($this->observer('yu_liqpay', 'UAH', $result));

        $this->assertFalse($result->getData('is_available'));
    }

    /**
     * Event observer as Method\Adapter::isAvailable() dispatches it.
     *
     * @param string $code
     * @param string $currency
     * @param DataObject $result
     * @return Observer
     */
    private function observer(string $code, string $currency, DataObject $result): Observer
    {
        $method = $this->createMock(MethodInterface::class);
        $method->method('getCode')->willReturn($code);
        $quoteCurrency = $this->createMock(CurrencyInterface::class);
        $quoteCurrency->method('getQuoteCurrencyCode')->willReturn($currency === '' ? null : $currency);
        $quote = $this->createMock(CartInterface::class);
        $quote->method('getStoreId')->willReturn(4);
        $quote->method('getCurrency')->willReturn($quoteCurrency);

        return new Observer([
            'event' => new Event(['result' => $result, 'method_instance' => $method, 'quote' => $quote]),
        ]);
    }
}
