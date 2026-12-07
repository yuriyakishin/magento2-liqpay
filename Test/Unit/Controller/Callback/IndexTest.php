<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Controller\Callback;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Yu\LiqPay\Controller\Callback\Index;
use Yu\LiqPay\Exception\InvalidCallbackException;
use Yu\LiqPay\Model\CallbackHandler;

class IndexTest extends TestCase
{
    /**
     * @dataProvider outcomes
     */
    public function testResponseCode(?\Exception $exception, int $code): void
    {
        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->willReturnMap([['data', null, 'DATA'], ['signature', null, 'SIG']]);
        $handler = $this->createMock(CallbackHandler::class);
        $call = $handler->expects($this->once())->method('handle')->with('DATA', 'SIG');
        if ($exception) {
            $call->willThrowException($exception);
        }
        $raw = $this->createMock(Raw::class);
        $raw->expects($this->once())->method('setHttpResponseCode')->with($code)->willReturnSelf();
        $raw->method('setContents')->willReturnSelf();
        $rawFactory = $this->createMock(RawFactory::class);
        $rawFactory->method('create')->willReturn($raw);

        $controller = new Index($request, $handler, $rawFactory, $this->createMock(LoggerInterface::class));

        $this->assertSame($raw, $controller->execute());
        $this->assertTrue($controller->validateForCsrf($request));
    }

    /**
     * Handler outcome and expected HTTP code.
     *
     * @return array<string, array{\Exception|null, int}>
     */
    public static function outcomes(): array
    {
        return [
            'processed' => [null, 200],
            'invalid' => [new InvalidCallbackException(__('bad')), 400],
            'temporary' => [new LocalizedException(__('busy')), 500],
        ];
    }
}
