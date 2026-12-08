<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model\Hold;

use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use Yu\LiqPay\Exception\LiqPayException;
use Yu\LiqPay\Model\LiqPayStatus;
use Yu\LiqPay\Model\PaymentInfo;
use Yu\LiqPay\Service\HttpClient;

/**
 * Releases funds blocked by a two-step LiqPay payment.
 *
 * LiqPay releases a block through its refund API. The status is asked first: if the funds were charged
 * meanwhile (for example in the LiqPay account), the same request would refund real money.
 */
class HoldReleaser
{
    public function __construct(
        private readonly HttpClient $httpClient,
    ) {
    }

    /**
     * Release the funds blocked for the order, if LiqPay still holds them.
     *
     * The caller saves the payment: on success it is marked as released.
     *
     * @param Order $order
     * @param Payment $payment
     * @return bool Whether this call released the funds; false if LiqPay holds nothing any more
     * @throws LiqPayException LiqPay is unreachable, refused, or has already charged the funds
     */
    public function release(Order $order, Payment $payment): bool
    {
        if ($payment->getAdditionalInformation(PaymentInfo::HOLD_RELEASED)) {
            return false;
        }
        $orderId = (string)$order->getIncrementId();
        $storeId = (int)$order->getStoreId();
        $sandboxKeys = (bool)$payment->getAdditionalInformation(PaymentInfo::SANDBOX);

        $current = $this->httpClient->status($orderId, $storeId, $sandboxKeys);
        $status = $current->getStatus();
        if ($current->getPaymentId() === null || $status === LiqPayStatus::REVERSED) {
            $payment->setAdditionalInformation(PaymentInfo::HOLD_RELEASED, true);
            return false;
        }
        if (!LiqPayStatus::isHeld($status, $sandboxKeys)) {
            throw new LiqPayException(__(
                'The LiqPay payment status is "%1": the funds are no longer blocked and were not released.',
                $status
            ));
        }
        $this->httpClient->refund($orderId, $current->getAmount(), $storeId, $sandboxKeys);
        $payment->setAdditionalInformation(PaymentInfo::HOLD_RELEASED, true);

        return true;
    }
}
