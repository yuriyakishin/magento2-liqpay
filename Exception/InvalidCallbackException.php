<?php

declare(strict_types=1);

namespace Yu\LiqPay\Exception;

use Magento\Framework\Exception\LocalizedException;

/**
 * The callback is not a valid LiqPay notification for a LiqPay order of this shop.
 */
class InvalidCallbackException extends LocalizedException
{
}
