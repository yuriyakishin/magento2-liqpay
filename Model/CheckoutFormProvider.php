<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\UrlInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use Yu\LiqPay\Api\CheckoutFormProviderInterface;
use Yu\LiqPay\Api\Data\CheckoutFormInterface;
use Yu\LiqPay\Api\Data\CheckoutFormInterfaceFactory;
use Yu\LiqPay\Service\Signature;

/**
 * Builds the signed LiqPay checkout form for an order awaiting payment.
 */
class CheckoutFormProvider implements CheckoutFormProviderInterface
{
    public const XML_PATH_PENDING_LIFETIME = 'sales/orders/delete_pending_after';
    public const XML_PATH_LOCALE = 'general/locale/code';

    public function __construct(
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly Config $config,
        private readonly Signature $signature,
        private readonly CheckoutFormInterfaceFactory $formFactory,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly StoreManagerInterface $storeManager,
        private readonly UrlInterface $urlBuilder,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @inheritdoc
     */
    public function getByOrderId(int $orderId): CheckoutFormInterface
    {
        $order = $this->orderRepository->get($orderId);
        $payment = $order->getPayment();
        if ($payment === null
            || $payment->getMethod() !== Config::METHOD_CODE
            || $order->getState() !== Order::STATE_PENDING_PAYMENT
            || !in_array($order->getOrderCurrencyCode(), Config::SUPPORTED_CURRENCIES, true)
        ) {
            throw new LocalizedException(__('This order cannot be paid online.'));
        }
        $storeId = (int)$order->getStoreId();
        $sandbox = (bool)$payment->getAdditionalInformation(PaymentInfo::SANDBOX);
        $publicKey = $this->config->getPublicKey($storeId, $sandbox);
        $privateKey = $this->config->getPrivateKey($storeId, $sandbox);
        if ($publicKey === null || $privateKey === null) {
            $this->logger->error('LiqPay keys are not configured.', ['store_id' => $storeId, 'sandbox' => $sandbox]);
            throw new LocalizedException(__('This order cannot be paid online.'));
        }

        $data = $this->signature->encode($this->buildParams($order, $publicKey, $sandbox));
        $form = $this->formFactory->create();
        $form->setAction(Config::CHECKOUT_URL)
            ->setData($data)
            ->setSignature(
                $this->signature->sign($data, $privateKey, $this->config->getSignatureAlgorithm($storeId))
            );

        return $form;
    }

    /**
     * LiqPay "pay" parameters for the order.
     *
     * @param OrderInterface $order
     * @param string $publicKey
     * @param bool $sandbox
     * @return array<string, mixed>
     */
    private function buildParams(OrderInterface $order, string $publicKey, bool $sandbox): array
    {
        $storeId = (int)$order->getStoreId();
        $params = [
            'version' => Config::API_VERSION,
            'public_key' => $publicKey,
            'action' => 'pay',
            'amount' => round((float)$order->getGrandTotal(), 2),
            'currency' => (string)$order->getOrderCurrencyCode(),
            'description' => (string)__(
                'Order #%1, %2',
                $order->getIncrementId(),
                $this->storeManager->getStore($storeId)->getFrontendName()
            ),
            'order_id' => (string)$order->getIncrementId(),
            'language' => $this->getLanguage($storeId),
            'server_url' => $this->getUrl('liqpay/callback', $storeId),
            'result_url' => $this->getUrl('liqpay/checkout/return', $storeId),
        ];
        $expiredDate = $this->getExpiredDate($order);
        if ($expiredDate !== null) {
            $params['expired_date'] = $expiredDate;
        }
        $payTypes = $this->config->getPayTypes($storeId);
        if ($payTypes) {
            $params['paytypes'] = implode(',', $payTypes);
        }
        if ($sandbox) {
            $params['sandbox'] = 1;
        }

        return $params;
    }

    /**
     * LiqPay page language: Ukrainian for Ukrainian stores, English otherwise.
     *
     * @param int $storeId
     * @return string
     */
    private function getLanguage(int $storeId): string
    {
        $locale = (string)$this->scopeConfig->getValue(self::XML_PATH_LOCALE, ScopeInterface::SCOPE_STORE, $storeId);

        return $locale === 'uk_UA' ? 'uk' : 'en';
    }

    /**
     * UTC time after which LiqPay stops accepting the payment: when core cancels the unpaid order.
     *
     * @param OrderInterface $order
     * @return string|null
     */
    private function getExpiredDate(OrderInterface $order): ?string
    {
        $minutes = (int)$this->scopeConfig->getValue(
            self::XML_PATH_PENDING_LIFETIME,
            ScopeInterface::SCOPE_STORE,
            (int)$order->getStoreId()
        );
        if ($minutes <= 0 || !$order->getCreatedAt()) {
            return null;
        }
        // order created_at is stored in UTC
        $created = new \DateTimeImmutable((string)$order->getCreatedAt(), new \DateTimeZone('UTC'));

        return $created->modify(sprintf('+%d minutes', $minutes))->format('Y-m-d H:i:s');
    }

    /**
     * Absolute storefront URL of the order's store.
     *
     * @param string $route
     * @param int $storeId
     * @return string
     */
    private function getUrl(string $route, int $storeId): string
    {
        return $this->urlBuilder->getUrl($route, ['_scope' => $storeId, '_secure' => true, '_nosid' => true]);
    }
}
