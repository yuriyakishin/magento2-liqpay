<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;
use Magento\Framework\Phrase;
use Yu\LiqPay\Model\Config;

/**
 * Charge at once, or block the funds and charge them from an invoice.
 */
class PaymentAction implements OptionSourceInterface
{
    /**
     * Options for the admin select.
     *
     * @return array<int, array{value: string, label: Phrase}>
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => Config::PAYMENT_ACTION_SALE, 'label' => __('Charge at once')],
            [
                'value' => Config::PAYMENT_ACTION_AUTHORIZE,
                'label' => __('Block funds, charge when an invoice is created'),
            ],
        ];
    }
}
