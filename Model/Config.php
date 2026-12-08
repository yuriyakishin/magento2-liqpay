<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * LiqPay settings, read per call in the given store scope.
 */
class Config
{
    public const METHOD_CODE = 'yu_liqpay';
    public const API_VERSION = 7;
    public const CHECKOUT_URL = 'https://www.liqpay.ua/api/3/checkout';
    public const API_URL = 'https://www.liqpay.ua/api/request';
    public const ALGORITHM_SHA3_256 = 'sha3-256';
    public const ALGORITHM_SHA1 = 'sha1';
    // LiqPay test keys always start with this prefix
    public const SANDBOX_KEY_PREFIX = 'sandbox_';
    // currencies LiqPay accepts without a separate agreement
    public const SUPPORTED_CURRENCIES = ['UAH', 'USD', 'EUR'];
    // payment_action values: charge at once, or block the funds and charge them from an invoice
    public const PAYMENT_ACTION_SALE = 'sale';
    public const PAYMENT_ACTION_AUTHORIZE = 'authorize';
    // shortest period a card network guarantees the block (Mastercard; Visa is 10 days)
    public const HOLD_GUARANTEED_DAYS = 7;

    public const XML_PATH_ACTIVE = 'payment/yu_liqpay/active';
    public const XML_PATH_PUBLIC_KEY = 'payment/yu_liqpay/public_key';
    public const XML_PATH_PRIVATE_KEY = 'payment/yu_liqpay/private_key';
    public const XML_PATH_SANDBOX = 'payment/yu_liqpay/sandbox';
    public const XML_PATH_SANDBOX_PUBLIC_KEY = 'payment/yu_liqpay/sandbox_public_key';
    public const XML_PATH_SANDBOX_PRIVATE_KEY = 'payment/yu_liqpay/sandbox_private_key';
    public const XML_PATH_SIGNATURE_ALGORITHM = 'payment/yu_liqpay/signature_algorithm';
    public const XML_PATH_PAYTYPES = 'payment/yu_liqpay/paytypes';
    public const XML_PATH_DEBUG = 'payment/yu_liqpay/debug';

    // encrypted values start with "<key version>:<cipher version>:"
    private const ENCRYPTED_PATTERN = '/^\d+:\d+:/';

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly EncryptorInterface $encryptor,
    ) {
    }

    /**
     * Whether the payment method is enabled.
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isActive(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_ACTIVE, ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * Public key of the given mode, or null when not set.
     *
     * @param int|null $storeId
     * @param bool|null $sandbox Key pair to use; null means the current Sandbox Mode setting
     * @return string|null
     */
    public function getPublicKey(?int $storeId = null, ?bool $sandbox = null): ?string
    {
        $value = trim((string)$this->scopeConfig->getValue(
            $this->isSandboxPair($storeId, $sandbox) ? self::XML_PATH_SANDBOX_PUBLIC_KEY : self::XML_PATH_PUBLIC_KEY,
            ScopeInterface::SCOPE_STORE,
            $storeId
        ));

        return $value === '' ? null : $value;
    }

    /**
     * Decrypted private key of the given mode, or null when not set.
     *
     * @param int|null $storeId
     * @param bool|null $sandbox Key pair to use; null means the current Sandbox Mode setting
     * @return string|null
     */
    public function getPrivateKey(?int $storeId = null, ?bool $sandbox = null): ?string
    {
        $value = trim((string)$this->scopeConfig->getValue(
            $this->isSandboxPair($storeId, $sandbox) ? self::XML_PATH_SANDBOX_PRIVATE_KEY : self::XML_PATH_PRIVATE_KEY,
            ScopeInterface::SCOPE_STORE,
            $storeId
        ));
        if ($value === '') {
            return null;
        }
        // a plain key set outside the admin (env.php, config.php) is used as is
        if (preg_match(self::ENCRYPTED_PATTERN, $value)) {
            $value = trim($this->encryptor->decrypt($value));
        }

        return $value === '' ? null : $value;
    }

    /**
     * Whether both keys of the current mode are set.
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isConfigured(?int $storeId = null): bool
    {
        return $this->getPublicKey($storeId) !== null && $this->getPrivateKey($storeId) !== null;
    }

    /**
     * Whether payments use the sandbox keys.
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isSandbox(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_SANDBOX, ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * Signature hash algorithm; anything unknown falls back to sha3-256.
     *
     * @param int|null $storeId
     * @return string
     */
    public function getSignatureAlgorithm(?int $storeId = null): string
    {
        $value = (string)$this->scopeConfig->getValue(
            self::XML_PATH_SIGNATURE_ALGORITHM,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        return $value === self::ALGORITHM_SHA1 ? self::ALGORITHM_SHA1 : self::ALGORITHM_SHA3_256;
    }

    /**
     * Payment types offered on the LiqPay page; empty means the LiqPay account settings.
     *
     * @param int|null $storeId
     * @return string[]
     */
    public function getPayTypes(?int $storeId = null): array
    {
        $value = (string)$this->scopeConfig->getValue(self::XML_PATH_PAYTYPES, ScopeInterface::SCOPE_STORE, $storeId);

        return array_values(array_filter(array_map('trim', explode(',', $value)), 'strlen'));
    }

    /**
     * Whether the sandbox key pair is meant.
     *
     * @param int|null $storeId
     * @param bool|null $sandbox
     * @return bool
     */
    private function isSandboxPair(?int $storeId, ?bool $sandbox): bool
    {
        return $sandbox ?? $this->isSandbox($storeId);
    }

    /**
     * Whether debug logging is enabled.
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isDebug(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_DEBUG, ScopeInterface::SCOPE_STORE, $storeId);
    }
}
