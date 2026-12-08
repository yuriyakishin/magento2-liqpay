<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model;

/**
 * LiqPay payment status values the module acts on.
 */
class LiqPayStatus
{
    public const SUCCESS = 'success';
    // successful test payment
    public const SANDBOX = 'sandbox';
    public const FAILURE = 'failure';
    public const ERROR = 'error';
    public const REVERSED = 'reversed';
    // funds are blocked on the payer's card, waiting for hold_completion
    public const HOLD_WAIT = 'hold_wait';
    public const SUBSCRIBED = 'subscribed';
    public const UNSUBSCRIBED = 'unsubscribed';

    // statuses that will not change on their own
    public const FINAL = [
        self::SUCCESS,
        self::SANDBOX,
        self::FAILURE,
        self::ERROR,
        self::REVERSED,
        self::SUBSCRIBED,
        self::UNSUBSCRIBED,
    ];

    /**
     * Whether the status means the money was paid.
     *
     * A "sandbox" (test) payment counts only for a payment signed with the sandbox keys.
     *
     * @param string $status
     * @param bool $sandboxKeys Whether the payment was signed with the sandbox keys
     * @return bool
     */
    public static function isPaid(string $status, bool $sandboxKeys): bool
    {
        return $status === self::SUCCESS || ($status === self::SANDBOX && $sandboxKeys);
    }

    /**
     * Whether the status means the funds are blocked and not charged yet.
     *
     * A "sandbox" (test) status counts only for a two-step payment signed with the sandbox keys.
     *
     * @param string $status
     * @param bool $sandboxKeys Whether the payment was signed with the sandbox keys
     * @return bool
     */
    public static function isHeld(string $status, bool $sandboxKeys): bool
    {
        return $status === self::HOLD_WAIT || ($status === self::SANDBOX && $sandboxKeys);
    }
}
