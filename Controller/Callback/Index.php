<?php

declare(strict_types=1);

namespace Yu\LiqPay\Controller\Callback;

use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\ResultInterface;
use Psr\Log\LoggerInterface;
use Yu\LiqPay\Exception\InvalidCallbackException;
use Yu\LiqPay\Model\CallbackHandler;

/**
 * LiqPay server_url: payment status notifications.
 */
class Index implements HttpPostActionInterface, CsrfAwareActionInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly CallbackHandler $callbackHandler,
        private readonly RawFactory $rawFactory,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Process the callback; 400 for a foreign or forged one, 500 for a temporary failure.
     *
     * @return ResultInterface
     */
    public function execute(): ResultInterface
    {
        $result = $this->rawFactory->create();
        try {
            $this->callbackHandler->handle(
                (string)$this->request->getParam('data'),
                (string)$this->request->getParam('signature')
            );
            $result->setHttpResponseCode(200)->setContents('OK');
        } catch (InvalidCallbackException $e) {
            $result->setHttpResponseCode(400)->setContents('Bad Request');
        } catch (\Throwable $e) {
            $this->logger->error('LiqPay callback failed: ' . $e->getMessage());
            $result->setHttpResponseCode(500)->setContents('Error');
        }

        return $result;
    }

    /**
     * @inheritdoc
     */
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    /**
     * LiqPay cannot send a form key; the callback signature is checked instead.
     *
     * @param RequestInterface $request
     * @return bool|null
     */
    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }
}
