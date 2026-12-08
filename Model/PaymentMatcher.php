<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model;

use Magento\Sales\Api\Data\OrderInterface;
use Yu\LiqPay\Api\Data\LiqPayPaymentInterface;

/**
 * Compares a LiqPay payment with its order.
 */
class PaymentMatcher
{
    /**
     * Whether LiqPay reports the order total in the order currency.
     *
     * @param OrderInterface $order
     * @param LiqPayPaymentInterface $liqPayPayment
     * @return bool
     */
    public function matchesOrder(OrderInterface $order, LiqPayPaymentInterface $liqPayPayment): bool
    {
        return $liqPayPayment->getCurrency() === $order->getOrderCurrencyCode()
            && abs(round($liqPayPayment->getAmount(), 2) - round((float)$order->getGrandTotal(), 2)) < 0.005;
    }
}
