<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model\Hold;

use Magento\Sales\Model\Order;

/**
 * "Funds blocked" status of a processing order whose LiqPay funds wait to be charged.
 *
 * Only a status, not a state: invoicing and canceling stay available. Core resets it to the default
 * processing status when the funds are charged from an invoice.
 */
class HoldOrderStatus
{
    public const CODE = 'yu_liqpay_funds_blocked';
    public const LABEL = 'Funds Blocked';

    /**
     * Show that the order's funds are blocked, if the shop keeps the status assigned to "processing".
     *
     * @param Order $order
     * @return void
     */
    public function markBlocked(Order $order): void
    {
        if ($order->getState() !== Order::STATE_PROCESSING) {
            return;
        }
        $statuses = $order->getConfig()->getStateStatuses(Order::STATE_PROCESSING, false);
        if (in_array(self::CODE, (array)$statuses, true)) {
            $order->setStatus(self::CODE);
        }
    }

    /**
     * Return the order to the default status of its state once the funds are no longer blocked.
     *
     * @param Order $order
     * @return void
     */
    public function clear(Order $order): void
    {
        if ($order->getStatus() === self::CODE) {
            $order->setStatus($order->getConfig()->getStateDefaultStatus((string)$order->getState()));
        }
    }
}
