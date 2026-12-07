<?php

declare(strict_types=1);

namespace Yu\LiqPay\Controller\Checkout;

use Magento\Checkout\Model\Session;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\View\Element\AbstractBlock;
use Magento\Framework\View\Result\PageFactory;
use Yu\LiqPay\Api\CheckoutFormProviderInterface;

/**
 * Page that forwards the customer to LiqPay with the signed form of their last order.
 */
class Redirect implements HttpGetActionInterface
{
    public function __construct(
        private readonly Session $checkoutSession,
        private readonly CheckoutFormProviderInterface $checkoutFormProvider,
        private readonly PageFactory $pageFactory,
        private readonly RedirectFactory $redirectFactory,
        private readonly ManagerInterface $messageManager,
    ) {
    }

    /**
     * Render the auto-submitting form, or go back to the cart.
     *
     * @return ResultInterface
     */
    public function execute(): ResultInterface
    {
        // only the order placed in this browser session can be paid here
        $orderId = (int)$this->checkoutSession->getLastOrderId();
        if ($orderId > 0) {
            try {
                $form = $this->checkoutFormProvider->getByOrderId($orderId);
                $page = $this->pageFactory->create();
                $block = $page->getLayout()->getBlock('yu_liqpay.redirect');
                if ($block instanceof AbstractBlock) {
                    $block->setData('checkout_form', $form);
                }

                return $page;
            } catch (LocalizedException $e) {
                $this->messageManager->addErrorMessage($e->getMessage());
            }
        }

        return $this->redirectFactory->create()->setPath('checkout/cart');
    }
}
