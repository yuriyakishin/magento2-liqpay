<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\Data\OrderPaymentInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Psr\Log\LoggerInterface;
use Yu\LiqPay\Api\Data\LiqPayPaymentInterface;
use Yu\LiqPay\Service\HttpClient;

/**
 * Settles an order when the customer comes back from the LiqPay page.
 *
 * The return request itself proves nothing: the outcome is always asked from LiqPay.
 */
class ReturnProcessor
{
    // show the order success page
    public const RESULT_SUCCESS = 'success';
    // show the success page with a "payment is being confirmed" note
    public const RESULT_PENDING = 'pending';
    // the order was not paid and is canceled: send the customer back to the cart
    public const RESULT_CANCELED = 'canceled';
    // the customer paid an order that is already canceled: do not invite them to pay again
    public const RESULT_PAID_AFTER_CANCEL = 'paid_after_cancel';
    // the funds were blocked for an order already canceled: they are released, the customer may order again
    public const RESULT_BLOCKED_AFTER_CANCEL = 'blocked_after_cancel';

    // final statuses after which the customer has left LiqPay without paying
    private const UNPAID_STATUSES = [LiqPayStatus::FAILURE, LiqPayStatus::ERROR];

    public function __construct(
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly HttpClient $httpClient,
        private readonly PaymentProcessor $paymentProcessor,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Ask LiqPay about the order's payment and apply the answer.
     *
     * @param int $orderId Order entity ID
     * @return string One of the RESULT_* constants
     * @throws NoSuchEntityException
     */
    public function process(int $orderId): string
    {
        /** @var Order $order */
        $order = $this->orderRepository->get($orderId);
        $payment = $order->getPayment();
        if ($payment === null || $payment->getMethod() !== Config::METHOD_CODE) {
            return self::RESULT_SUCCESS;
        }
        $state = (string)$order->getState();
        if ($state !== Order::STATE_PENDING_PAYMENT && $state !== Order::STATE_CANCELED) {
            return self::RESULT_SUCCESS;
        }
        $sandboxKeys = (bool)$payment->getAdditionalInformation(PaymentInfo::SANDBOX);

        try {
            $liqPayPayment = $this->httpClient->status(
                (string)$order->getIncrementId(),
                (int)$order->getStoreId(),
                $sandboxKeys
            );
            // the state returned is read inside the lock, not from the copy loaded above
            $state = $this->paymentProcessor->process($orderId, $liqPayPayment);
            if ($state === Order::STATE_CANCELED) {
                return $this->canceledResult($liqPayPayment->getStatus(), $sandboxKeys, $payment);
            }
            if ($state !== Order::STATE_PENDING_PAYMENT) {
                return self::RESULT_SUCCESS;
            }
            if ($this->isUnpaid($liqPayPayment) && $this->paymentProcessor->cancelUnpaid(
                $orderId,
                (string)__('The customer returned from LiqPay without paying. The order was canceled.')
            )) {
                return self::RESULT_CANCELED;
            }
        } catch (\Throwable $e) {
            // the customer has just paid or tried to: no error page; the callback or the cron settles the order
            $this->logger->warning(
                'LiqPay return: payment not checked: ' . $e->getMessage(),
                ['order' => $order->getIncrementId()]
            );
            return $state === Order::STATE_CANCELED ? self::RESULT_CANCELED : self::RESULT_PENDING;
        }

        return self::RESULT_PENDING;
    }

    /**
     * What to tell the customer whose order is canceled.
     *
     * @param string $status LiqPay status
     * @param bool $sandboxKeys
     * @param OrderPaymentInterface $payment
     * @return string
     */
    private function canceledResult(string $status, bool $sandboxKeys, OrderPaymentInterface $payment): string
    {
        // a two-step payment's "sandbox" status is a block, not a charge
        if ($payment->getAdditionalInformation(PaymentInfo::HOLD) && LiqPayStatus::isHeld($status, $sandboxKeys)) {
            return self::RESULT_BLOCKED_AFTER_CANCEL;
        }

        return LiqPayStatus::isPaid($status, $sandboxKeys) ? self::RESULT_PAID_AFTER_CANCEL : self::RESULT_CANCELED;
    }

    /**
     * Whether LiqPay has finished with the order without taking the money.
     *
     * @param LiqPayPaymentInterface $liqPayPayment
     * @return bool
     */
    private function isUnpaid(LiqPayPaymentInterface $liqPayPayment): bool
    {
        return in_array($liqPayPayment->getStatus(), self::UNPAID_STATUSES, true);
    }
}
