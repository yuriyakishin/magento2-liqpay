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
}
