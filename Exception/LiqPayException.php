<?php

declare(strict_types=1);

namespace Yu\LiqPay\Exception;

use Magento\Framework\Exception\LocalizedException;

/**
 * LiqPay refused a request, answered with something unexpected, or could not be reached.
 */
class LiqPayException extends LocalizedException
{
}
