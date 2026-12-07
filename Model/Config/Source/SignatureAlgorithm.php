<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;
use Magento\Framework\Phrase;
use Yu\LiqPay\Model\Config;

/**
 * Signature algorithms accepted by LiqPay.
 */
class SignatureAlgorithm implements OptionSourceInterface
{
    /**
     * Options for the admin select.
     *
     * @return array<int, array{value: string, label: Phrase}>
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => Config::ALGORITHM_SHA3_256, 'label' => __('SHA3-256 (recommended)')],
            ['value' => Config::ALGORITHM_SHA1, 'label' => __('SHA-1 (older LiqPay accounts)')],
        ];
    }
}
