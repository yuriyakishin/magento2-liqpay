<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model;

use Magento\Framework\Exception\LocalizedException;
use Magento\Payment\Gateway\Data\PaymentDataObjectFactoryInterface;
use Magento\Payment\Gateway\Request\BuilderInterface;
use Magento\Payment\Model\InfoInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Psr\Log\LoggerInterface;
use Yu\LiqPay\Api\CheckoutFormProviderInterface;
use Yu\LiqPay\Api\Data\CheckoutFormInterface;
use Yu\LiqPay\Api\Data\CheckoutFormInterfaceFactory;
use Yu\LiqPay\Model\Gateway\SubjectReader;
use Yu\LiqPay\Service\Signature;

/**
 * Builds the signed LiqPay checkout form for an order awaiting payment.
 *
 * The parameters come from the request builder composite configured in di.xml, so other modules can add
 * or replace parameters; the result is signed last.
 */
class CheckoutFormProvider implements CheckoutFormProviderInterface
{
    public function __construct(
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly Config $config,
        private readonly Signature $signature,
        private readonly CheckoutFormInterfaceFactory $formFactory,
        private readonly BuilderInterface $requestBuilder,
        private readonly PaymentDataObjectFactoryInterface $paymentDataObjectFactory,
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
        if (!$payment instanceof InfoInterface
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

        try {
            $params = $this->requestBuilder->build([
                SubjectReader::PAYMENT => $this->paymentDataObjectFactory->create($payment),
                SubjectReader::ORDER => $order,
            ]);
        } catch (LocalizedException $e) {
            throw $e;
        } catch (\Exception $e) {
            // the redirect page only handles LocalizedException; a failing third-party builder must not crash it
            $this->logger->error(
                'LiqPay checkout request could not be built: ' . $e->getMessage(),
                ['order_id' => $orderId, 'exception' => $e]
            );
            throw new LocalizedException(__('This order cannot be paid online.'), $e);
        }

        $data = $this->signature->encode($params);
        $form = $this->formFactory->create();
        $form->setAction(Config::CHECKOUT_URL)
            ->setData($data)
            ->setSignature(
                $this->signature->sign($data, $privateKey, $this->config->getSignatureAlgorithm($storeId))
            );

        return $form;
    }
}
