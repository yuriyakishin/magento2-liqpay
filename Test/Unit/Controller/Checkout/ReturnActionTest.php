<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Controller\Checkout;

use Magento\Checkout\Model\Session;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Redirect as RedirectResult;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Yu\LiqPay\Controller\Checkout\ReturnAction;
use Yu\LiqPay\Model\ReturnProcessor;

class ReturnActionTest extends TestCase
{
    private Session&MockObject $session;
    private ReturnProcessor&MockObject $returnProcessor;
    private ManagerInterface&MockObject $messages;
    private string $path = '';
    private ?int $code = null;
    private bool $post = false;
    private int $now = 1000;
    /** @var array<string, mixed> */
    private array $sessionData = [];
    /** @var array<int, int|null> */
    private array $lastOrderIdSet = [];

    protected function setUp(): void
    {
        $this->session = $this->getMockBuilder(Session::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['restoreQuote', 'getData'])
            ->addMethods(['getLastOrderId', 'setLastOrderId', 'setData'])
            ->getMock();
        $this->session->method('getData')->willReturnCallback(fn (string $key) => $this->sessionData[$key] ?? null);
        $this->session->method('setData')->willReturnCallback(function (string $key, $value) {
            $this->sessionData[$key] = $value;
            return $this->session;
        });
        $this->session->method('setLastOrderId')->willReturnCallback(function ($orderId) {
            $this->lastOrderIdSet[] = $orderId;
            return $this->session;
        });
        $this->returnProcessor = $this->createMock(ReturnProcessor::class);
        $this->messages = $this->createMock(ManagerInterface::class);
    }

    public function testPaidOrderGoesToSuccessPage(): void
    {
        $this->lastOrder(15);
        $this->returnProcessor->method('process')->with(15)->willReturn(ReturnProcessor::RESULT_SUCCESS);
        $this->messages->expects($this->never())->method($this->anything());

        $this->controller()->execute();

        $this->assertSame('checkout/onepage/success', $this->path);
    }

    public function testPendingPaymentGoesToSuccessPageWithNotice(): void
    {
        $this->lastOrder(15);
        $this->returnProcessor->method('process')->willReturn(ReturnProcessor::RESULT_PENDING);
        $this->messages->expects($this->once())->method('addNoticeMessage');

        $this->controller()->execute();

        $this->assertSame('checkout/onepage/success', $this->path);
    }

    public function testCanceledOrderRestoresCart(): void
    {
        $this->lastOrder(15);
        $this->returnProcessor->method('process')->willReturn(ReturnProcessor::RESULT_CANCELED);
        $this->session->expects($this->once())->method('restoreQuote')->willReturn(true);
        $this->messages->expects($this->once())->method('addErrorMessage');

        $this->controller()->execute();

        $this->assertSame('checkout/cart', $this->path);
        $this->assertSame([null], $this->lastOrderIdSet);
    }

    public function testPaidAfterCancelGoesHomeWithWarning(): void
    {
        $this->lastOrder(15);
        $this->returnProcessor->method('process')->willReturn(ReturnProcessor::RESULT_PAID_AFTER_CANCEL);
        $this->session->expects($this->never())->method('restoreQuote');
        $this->messages->expects($this->once())->method('addWarningMessage');

        $this->controller()->execute();

        $this->assertSame('/', $this->path);
        $this->assertSame([null], $this->lastOrderIdSet);
    }

    public function testPaidOrderStaysInSession(): void
    {
        $this->lastOrder(15);
        $this->returnProcessor->method('process')->willReturn(ReturnProcessor::RESULT_SUCCESS);

        $this->controller()->execute();

        $this->assertSame([], $this->lastOrderIdSet);
    }

    public function testRepeatedReturnWithinIntervalDoesNotAskLiqPay(): void
    {
        $this->lastOrder(15);
        $this->returnProcessor->expects($this->once())->method('process')
            ->willReturn(ReturnProcessor::RESULT_PENDING);
        $controller = $this->controller();

        $controller->execute();
        $this->now += 9;
        $this->path = '';
        $controller->execute();

        $this->assertSame('checkout/onepage/success', $this->path);
    }

    public function testReturnAfterIntervalAsksLiqPayAgain(): void
    {
        $this->lastOrder(15);
        $this->returnProcessor->expects($this->exactly(2))->method('process')
            ->willReturn(ReturnProcessor::RESULT_PENDING);
        $controller = $this->controller();

        $controller->execute();
        $this->now += 10;
        $controller->execute();
    }

    public function testRecentCheckOfAnotherOrderDoesNotDelayNewOrder(): void
    {
        $this->sessionData['yu_liqpay_return_last_check'] = ['order' => 14, 'at' => $this->now - 1];
        $this->lastOrder(15);
        $this->returnProcessor->expects($this->once())->method('process')->with(15)
            ->willReturn(ReturnProcessor::RESULT_SUCCESS);

        $this->controller()->execute();
    }

    public function testPostFromLiqPayIsRepeatedAsGet(): void
    {
        $this->post = true;
        $this->session->expects($this->never())->method('getLastOrderId');
        $this->returnProcessor->expects($this->never())->method('process');

        $this->controller()->execute();

        $this->assertSame('liqpay/checkout/return', $this->path);
        $this->assertSame(303, $this->code);
    }

    public function testNoOrderInSessionGoesToCart(): void
    {
        $this->lastOrder(0);
        $this->returnProcessor->expects($this->never())->method('process');
        $this->session->expects($this->never())->method('restoreQuote');

        $this->controller()->execute();

        $this->assertSame('checkout/cart', $this->path);
    }

    public function testMissingOrderGoesToCart(): void
    {
        $this->lastOrder(15);
        $this->returnProcessor->method('process')->willThrowException(new NoSuchEntityException());

        $this->controller()->execute();

        $this->assertSame('checkout/cart', $this->path);
    }

    /**
     * Put the given last order ID into the checkout session.
     *
     * @param int $orderId
     * @return void
     */
    private function lastOrder(int $orderId): void
    {
        $this->session->method('getLastOrderId')->willReturn($orderId ?: null);
    }

    /**
     * Controller that records the redirect path.
     *
     * @return ReturnAction
     */
    private function controller(): ReturnAction
    {
        $redirect = $this->createMock(RedirectResult::class);
        $redirect->method('setPath')->willReturnCallback(function (string $path) use ($redirect) {
            $this->path = $path;
            return $redirect;
        });
        $redirect->method('setHttpResponseCode')->willReturnCallback(function (int $code) use ($redirect) {
            $this->code = $code;
            return $redirect;
        });
        $redirectFactory = $this->createMock(RedirectFactory::class);
        $redirectFactory->method('create')->willReturn($redirect);

        $request = $this->createMock(Http::class);
        $request->method('isPost')->willReturnCallback(fn () => $this->post);

        $dateTime = $this->createMock(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturnCallback(fn () => $this->now);

        return new ReturnAction(
            $request,
            $this->session,
            $this->returnProcessor,
            $redirectFactory,
            $this->messages,
            $dateTime
        );
    }
}
