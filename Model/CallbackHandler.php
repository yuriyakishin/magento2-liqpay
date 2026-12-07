<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model;

use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;
use Psr\Log\LoggerInterface;
use Yu\LiqPay\Exception\InvalidCallbackException;
use Yu\LiqPay\Exception\LiqPayException;
use Yu\LiqPay\Service\PaymentMapper;
use Yu\LiqPay\Service\Signature;

/**
 * Checks a LiqPay server callback and applies it to its order.
 */
class CallbackHandler
{
    public function __construct(
        private readonly Signature $signature,
        private readonly Config $config,
        private readonly CollectionFactory $orderCollectionFactory,
        private readonly PaymentMapper $paymentMapper,
        private readonly PaymentProcessor $paymentProcessor,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Verify and process a callback.
     *
     * @param string $data Base64 JSON from LiqPay
     * @param string $signature
     * @return void
     * @throws InvalidCallbackException Not a valid LiqPay callback for a LiqPay order of this shop
     * @throws LocalizedException Temporary failure; LiqPay or cron retries
     */
    public function handle(string $data, string $signature): void
    {
        if ($data === '' || $signature === '') {
            throw new InvalidCallbackException(__('The LiqPay callback is empty.'));
        }
        try {
            $params = $this->signature->decode($data);
        } catch (LiqPayException $e) {
            throw new InvalidCallbackException(__('The LiqPay callback data is invalid.'), $e);
        }
        $order = $this->findSignedOrder($params, $data, $signature);
        $payment = $this->paymentMapper->fromArray($params);
        if ($this->config->isDebug((int)$order->getStoreId())) {
            $this->logger->info('LiqPay callback', [
                'order_id' => $payment->getOrderId(),
                'status' => $payment->getStatus(),
                'payment_id' => $payment->getPaymentId(),
                'amount' => $payment->getAmount(),
                'currency' => $payment->getCurrency(),
                'err_code' => $payment->getErrCode(),
            ]);
        }
        $this->paymentProcessor->process((int)$order->getEntityId(), $payment);
    }

    /**
     * Find the LiqPay order whose key pair signed the callback.
     *
     * Increment IDs are unique per store only, so every order with the number is tried.
     *
     * @param array<string, mixed> $params
     * @param string $data
     * @param string $signature
     * @return Order
     * @throws InvalidCallbackException
     */
    private function findSignedOrder(array $params, string $data, string $signature): Order
    {
        $incrementId = is_scalar($params['order_id'] ?? null) ? (string)$params['order_id'] : '';
        $publicKey = is_scalar($params['public_key'] ?? null) ? (string)$params['public_key'] : '';
        if ($incrementId !== '' && $publicKey !== '') {
            $orders = $this->orderCollectionFactory->create()->addFieldToFilter('increment_id', $incrementId);
            /** @var Order $order */
            foreach ($orders as $order) {
                if ($this->isSignedFor($order, $publicKey, $data, $signature)) {
                    return $order;
                }
            }
        }
        if ($this->config->isDebug()) {
            $this->logger->info(
                'LiqPay callback rejected: no order matches the signature.',
                ['order_id' => $incrementId]
            );
        }
        throw new InvalidCallbackException(__('The LiqPay callback does not match any order.'));
    }

    /**
     * Whether the callback was signed with the key pair the order's payment used.
     *
     * @param Order $order
     * @param string $publicKey
     * @param string $data
     * @param string $signature
     * @return bool
     */
    private function isSignedFor(Order $order, string $publicKey, string $data, string $signature): bool
    {
        $payment = $order->getPayment();
        if ($payment === null || $payment->getMethod() !== Config::METHOD_CODE) {
            return false;
        }
        $storeId = (int)$order->getStoreId();
        $sandbox = (bool)$payment->getAdditionalInformation(PaymentInfo::SANDBOX);
        $privateKey = $this->config->getPrivateKey($storeId, $sandbox);

        return $privateKey !== null
            && $publicKey === $this->config->getPublicKey($storeId, $sandbox)
            && $this->signature->verify($data, $signature, $privateKey, $this->config->getSignatureAlgorithm($storeId));
    }
}
