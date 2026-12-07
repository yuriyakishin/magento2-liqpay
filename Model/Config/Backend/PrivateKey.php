<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model\Config\Backend;

use Magento\Config\Model\Config\Backend\Encrypted;
use Magento\Framework\Exception\LocalizedException;

/**
 * LiqPay private key field (live or sandbox), stored encrypted.
 */
class PrivateKey extends Encrypted
{
    use KeyPrefixValidation;

    /**
     * Validate the key, then encrypt it.
     *
     * @return void
     * @throws LocalizedException
     */
    public function beforeSave()
    {
        $this->validateKeyPrefix();
        parent::beforeSave();
    }
}
