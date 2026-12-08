<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model;

/**
 * Keys the module keeps in the order payment's additional information.
 */
class PaymentInfo
{
    // which key pair signed the payment: true means the sandbox keys
    public const SANDBOX = 'liqpay_sandbox';
    public const PAYMENT_ID = 'liqpay_payment_id';
    // last LiqPay status noted on the order, so repeated callbacks do not repeat comments
    public const STATUS = 'liqpay_status';
    // the funds are blocked first and charged from an invoice (two-step payment)
    public const HOLD = 'liqpay_hold';
    // the blocked funds were charged: LiqPay allows one charge, the rest is released by LiqPay
    public const CAPTURED = 'liqpay_captured';
    // the block was released: nothing can be charged any more
    public const HOLD_RELEASED = 'liqpay_hold_released';
}
