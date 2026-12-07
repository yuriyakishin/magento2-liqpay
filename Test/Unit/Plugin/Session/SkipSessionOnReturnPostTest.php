<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Plugin\Session;

use Magento\Framework\App\Request\Http;
use Magento\Framework\Session\SessionStartChecker;
use PHPUnit\Framework\TestCase;
use Yu\LiqPay\Plugin\Session\SkipSessionOnReturnPost;

class SkipSessionOnReturnPostTest extends TestCase
{
    /**
     * @dataProvider requests
     * @param bool $post
     * @param string $path
     * @param bool $result
     * @param bool $expected
     * @return void
     */
    public function testSessionStart(bool $post, string $path, bool $result, bool $expected): void
    {
        $request = $this->createMock(Http::class);
        $request->method('isPost')->willReturn($post);
        $request->method('getPathInfo')->willReturn($path);

        $actual = (new SkipSessionOnReturnPost($request))
            ->afterCheck($this->createMock(SessionStartChecker::class), $result);

        $this->assertSame($expected, $actual);
    }

    /**
     * Request method, path, core result, expected result.
     *
     * @return array<string, array{bool, string, bool, bool}>
     */
    public static function requests(): array
    {
        return [
            'post to return page' => [true, '/liqpay/checkout/return/', true, false],
            'post without trailing slash' => [true, '/liqpay/checkout/return', true, false],
            'post with action name' => [true, '/liqpay/checkout/return/index/', true, false],
            'post with store code' => [true, '/uk/liqpay/checkout/return/', true, false],
            'post with return path as parameters' => [
                true,
                '/customer/account/loginPost/liqpay/checkout/return/',
                true,
                true,
            ],
            'post to longer action name' => [true, '/liqpay/checkout/returnx/', true, true],
            'get of return page' => [false, '/liqpay/checkout/return/', true, true],
            'post elsewhere' => [true, '/checkout/cart/add/', true, true],
            'cli stays off' => [false, '/liqpay/checkout/return/', false, false],
        ];
    }
}
