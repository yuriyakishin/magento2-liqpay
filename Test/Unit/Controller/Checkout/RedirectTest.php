<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Controller\Checkout;

use Magento\Checkout\Model\Session;
use Magento\Framework\Controller\Result\Redirect as RedirectResult;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\LayoutInterface;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;
use PHPUnit\Framework\TestCase;
use Yu\LiqPay\Api\CheckoutFormProviderInterface;
use Yu\LiqPay\Controller\Checkout\Redirect;
use Yu\LiqPay\Model\Data\CheckoutForm;

class RedirectTest extends TestCase
{
    public function testFormOfLastOrderIsRendered(): void
    {
        $form = new CheckoutForm();
        $provider = $this->createMock(CheckoutFormProviderInterface::class);
        $provider->expects($this->once())->method('getByOrderId')->with(15)->willReturn($form);
        $block = $this->createMock(Template::class);
        $block->expects($this->once())->method('setData')->with('checkout_form', $form);
        $layout = $this->createMock(LayoutInterface::class);
        $layout->method('getBlock')->with('yu_liqpay.redirect')->willReturn($block);
        $page = $this->createMock(Page::class);
        $page->method('getLayout')->willReturn($layout);
        $pageFactory = $this->createMock(PageFactory::class);
        $pageFactory->method('create')->willReturn($page);

        $result = $this->controller(15, $provider, $pageFactory)->execute();

        $this->assertSame($page, $result);
    }

    public function testNoOrderGoesToCart(): void
    {
        $provider = $this->createMock(CheckoutFormProviderInterface::class);
        $provider->expects($this->never())->method('getByOrderId');

        $result = $this->controller(0, $provider, $this->createMock(PageFactory::class))->execute();

        $this->assertInstanceOf(RedirectResult::class, $result);
    }

    public function testRefusedOrderGoesToCartWithMessage(): void
    {
        $provider = $this->createMock(CheckoutFormProviderInterface::class);
        $provider->method('getByOrderId')
            ->willThrowException(new LocalizedException(__('This order cannot be paid online.')));
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects($this->once())->method('addErrorMessage');

        $result = $this->controller(15, $provider, $this->createMock(PageFactory::class), $messages)->execute();

        $this->assertInstanceOf(RedirectResult::class, $result);
    }

    /**
     * Controller whose checkout session holds the given last order.
     *
     * @param int $lastOrderId
     * @param CheckoutFormProviderInterface $provider
     * @param PageFactory $pageFactory
     * @param ManagerInterface|null $messages
     * @return Redirect
     */
    private function controller(
        int $lastOrderId,
        CheckoutFormProviderInterface $provider,
        PageFactory $pageFactory,
        ?ManagerInterface $messages = null
    ): Redirect {
        $session = $this->getMockBuilder(Session::class)
            ->disableOriginalConstructor()
            ->addMethods(['getLastOrderId'])
            ->getMock();
        $session->method('getLastOrderId')->willReturn($lastOrderId ?: null);
        $redirect = $this->createMock(RedirectResult::class);
        $redirect->method('setPath')->willReturnSelf();
        $redirectFactory = $this->createMock(RedirectFactory::class);
        $redirectFactory->method('create')->willReturn($redirect);

        return new Redirect(
            $session,
            $provider,
            $pageFactory,
            $redirectFactory,
            $messages ?? $this->createMock(ManagerInterface::class)
        );
    }
}
