<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model\Config\Backend;

use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;

/**
 * LiqPay public key field (live or sandbox).
 */
class PublicKey extends Value
{
    use KeyPrefixValidation;

    /**
     * Validate the key before saving.
     *
     * @return $this
     * @throws LocalizedException
     */
    public function beforeSave()
    {
        $this->validateKeyPrefix();

        return parent::beforeSave();
    }
}
