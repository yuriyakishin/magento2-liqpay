<?php

declare(strict_types=1);

namespace Yu\LiqPay\Controller\Checkout;

use Magento\Checkout\Model\Session;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Yu\LiqPay\Model\ReturnProcessor;
use Yu\LiqPay\Plugin\Session\SkipSessionOnReturnPost;

/**
 * LiqPay result_url: where the customer comes back after the LiqPay page.
 */
class ReturnAction implements HttpGetActionInterface, HttpPostActionInterface, CsrfAwareActionInterface
{
    // "see other": the browser repeats the request with GET, which carries the session cookie
    private const HTTP_SEE_OTHER = 303;

    // each return asks LiqPay with the shop's keys: one check of an order per session in this many seconds
    private const CHECK_INTERVAL = 10;

    private const SESSION_LAST_CHECK = 'yu_liqpay_return_last_check';

    public function __construct(
        private readonly Http $request,
        private readonly Session $checkoutSession,
        private readonly ReturnProcessor $returnProcessor,
        private readonly RedirectFactory $redirectFactory,
        private readonly ManagerInterface $messageManager,
        private readonly DateTime $dateTime,
    ) {
    }

    /**
     * Settle the last order of this session and show the outcome.
     *
     * @return ResultInterface
     */
    public function execute(): ResultInterface
    {
        if ($this->request->isPost()) {
            // a cross-site POST has no session cookie, see SkipSessionOnReturnPost
            return $this->redirectFactory->create()
                ->setHttpResponseCode(self::HTTP_SEE_OTHER)
                ->setPath(SkipSessionOnReturnPost::RETURN_PATH);
        }

        // the order number is never taken from the request: only this session's order is checked
        $orderId = (int)$this->checkoutSession->getLastOrderId();
        if ($orderId <= 0) {
            return $this->redirectFactory->create()->setPath('checkout/cart');
        }
        $now = $this->dateTime->gmtTimestamp();
        $checked = $this->checkoutSession->getData(self::SESSION_LAST_CHECK);
        if (is_array($checked) && ($checked['order'] ?? null) === $orderId
            && $now - (int)($checked['at'] ?? 0) < self::CHECK_INTERVAL
        ) {
            // the callback or the cron settles the order anyway
            return $this->redirectFactory->create()->setPath('checkout/onepage/success');
        }
        $this->checkoutSession->setData(self::SESSION_LAST_CHECK, ['order' => $orderId, 'at' => $now]);
        try {
            $result = $this->returnProcessor->process($orderId);
        } catch (NoSuchEntityException $e) {
            return $this->redirectFactory->create()->setPath('checkout/cart');
        }

        switch ($result) {
            case ReturnProcessor::RESULT_CANCELED:
                $this->checkoutSession->restoreQuote();
                // a settled order is not checked again on the next visit
                $this->checkoutSession->setLastOrderId(null);
                $this->messageManager->addErrorMessage(__('Payment was not completed. Please try again.'));
                return $this->redirectFactory->create()->setPath('checkout/cart');
            case ReturnProcessor::RESULT_BLOCKED_AFTER_CANCEL:
                $this->checkoutSession->restoreQuote();
                $this->checkoutSession->setLastOrderId(null);
                $this->messageManager->addWarningMessage(
                    __('The order was canceled before your payment was confirmed. Nothing was charged: '
                        . 'the blocked amount will be released. You can place the order again.')
                );
                return $this->redirectFactory->create()->setPath('checkout/cart');
            case ReturnProcessor::RESULT_PAID_AFTER_CANCEL:
                $this->checkoutSession->setLastOrderId(null);
                $this->messageManager->addWarningMessage(
                    __('We received your payment after the order was canceled. Please contact us: '
                        . 'we will refund the payment or restore the order. Do not pay again.')
                );
                return $this->redirectFactory->create()->setPath('/');
            case ReturnProcessor::RESULT_PENDING:
                $this->messageManager->addNoticeMessage(
                    __('Your payment is being confirmed. We will email you as soon as the order is paid.')
                );
                break;
        }

        return $this->redirectFactory->create()->setPath('checkout/onepage/success');
    }

    /**
     * @inheritdoc
     */
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    /**
     * LiqPay may return the customer with a POST that has no form key; the POST only redirects to GET.
     *
     * @param RequestInterface $request
     * @return bool|null
     */
    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }
}
