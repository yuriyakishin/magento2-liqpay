<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model\Config\Backend;

use Magento\Framework\Exception\LocalizedException;
use Yu\LiqPay\Model\Config;

/**
 * Keeps LiqPay test keys out of the live fields and live keys out of the sandbox fields.
 */
trait KeyPrefixValidation
{
    /**
     * Trim the entered key and check its "sandbox_" prefix against the field.
     *
     * @return void
     * @throws LocalizedException
     */
    private function validateKeyPrefix(): void
    {
        $value = trim((string)$this->getValue());
        $this->setValue($value);
        // empty clears the key; asterisks mean an unchanged obscured key
        if ($value === '' || preg_match('/^\*+$/', $value)) {
            return;
        }
        $field = substr((string)$this->getPath(), strrpos((string)$this->getPath(), '/') + 1);
        $sandboxField = str_starts_with($field, Config::SANDBOX_KEY_PREFIX);
        $sandboxKey = str_starts_with($value, Config::SANDBOX_KEY_PREFIX);
        if ($sandboxField && !$sandboxKey) {
            throw new LocalizedException(
                __('LiqPay sandbox keys start with "sandbox_". Copy the test keys from your LiqPay account.')
            );
        }
        if (!$sandboxField && $sandboxKey) {
            throw new LocalizedException(
                __('This is a LiqPay sandbox key. Enter it in the sandbox key fields and enable Sandbox Mode.')
            );
        }
    }
}
