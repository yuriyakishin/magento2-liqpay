<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;
use Magento\Framework\Phrase;

/**
 * Payment types the LiqPay checkout page can offer ("paytypes").
 */
class PayType implements OptionSourceInterface
{
    /**
     * Options for the admin multiselect.
     *
     * @return array<int, array{value: string, label: Phrase}>
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => 'card', 'label' => __('Card')],
            ['value' => 'privat24', 'label' => __('Privat24')],
            ['value' => 'apay', 'label' => __('Apple Pay')],
            ['value' => 'gpay', 'label' => __('Google Pay')],
            ['value' => 'qr', 'label' => __('QR code')],
            ['value' => 'moment_part', 'label' => __('Instant installments (PrivatBank)')],
            ['value' => 'paypart', 'label' => __('Payment in parts (PrivatBank)')],
            ['value' => 'cash', 'label' => __('Cash')],
            ['value' => 'invoice', 'label' => __('Invoice by email')],
        ];
    }
}
