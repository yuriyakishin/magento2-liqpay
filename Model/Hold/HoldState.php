<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model\Hold;

use Magento\Payment\Model\InfoInterface;
use Yu\LiqPay\Model\PaymentInfo;

/**
 * Where a two-step (hold) LiqPay payment stands, read from the order payment.
 */
class HoldState
{
    /**
     * Whether the payment blocks the funds first and charges them from an invoice.
     *
     * @param InfoInterface $payment
     * @return bool
     */
    public function isHold(InfoInterface $payment): bool
    {
        return (bool)$payment->getAdditionalInformation(PaymentInfo::HOLD);
    }

    /**
     * Whether LiqPay reported the funds as blocked and the order recorded the authorization.
     *
     * @param InfoInterface $payment
     * @return bool
     */
    public function isAuthorized(InfoInterface $payment): bool
    {
        return $this->isHold($payment) && (string)$payment->getAdditionalInformation(PaymentInfo::PAYMENT_ID) !== '';
    }

    /**
     * Whether the blocked funds can still be charged or released online.
     *
     * @param InfoInterface $payment
     * @return bool
     */
    public function isOpen(InfoInterface $payment): bool
    {
        return $this->isAuthorized($payment)
            && !$payment->getAdditionalInformation(PaymentInfo::CAPTURED)
            && !$payment->getAdditionalInformation(PaymentInfo::HOLD_RELEASED);
    }
}
