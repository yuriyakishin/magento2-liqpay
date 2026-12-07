<?php

declare(strict_types=1);

namespace Yu\LiqPay\Api;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Yu\LiqPay\Api\Data\CheckoutFormInterface;

/**
 * Builds the signed form that sends the customer to the LiqPay checkout page.
 *
 * The caller must check that the current customer may pay this order:
 * the provider does not know who is asking.
 *
 * @api
 */
interface CheckoutFormProviderInterface
{
    /**
     * Get the signed LiqPay checkout form for an order awaiting payment.
     *
     * @param int $orderId Order entity ID
     * @return \Yu\LiqPay\Api\Data\CheckoutFormInterface
     * @throws NoSuchEntityException The order does not exist
     * @throws LocalizedException The order is not paid with LiqPay or is not awaiting payment
     */
    public function getByOrderId(int $orderId): CheckoutFormInterface;
}
