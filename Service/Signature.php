<?php

declare(strict_types=1);

namespace Yu\LiqPay\Service;

use Magento\Framework\Serialize\Serializer\Json;
use Yu\LiqPay\Exception\LiqPayException;
use Yu\LiqPay\Model\Config;

/**
 * Builds and checks LiqPay "data" and "signature": signature = base64(hash(private_key . data . private_key)).
 */
class Signature
{
    public function __construct(
        private readonly Json $json,
    ) {
    }

    /**
     * Encode parameters into the LiqPay "data" string.
     *
     * @param array<string, mixed> $params
     * @return string
     */
    public function encode(array $params): string
    {
        return base64_encode((string)$this->json->serialize($params));
    }

    /**
     * Decode a LiqPay "data" string into parameters.
     *
     * @param string $data
     * @return array<string, mixed>
     * @throws LiqPayException
     */
    public function decode(string $data): array
    {
        $json = base64_decode($data, true);
        if ($json === false || $json === '') {
            throw new LiqPayException(__('LiqPay data is not valid base64.'));
        }
        try {
            $params = $this->json->unserialize($json);
        } catch (\InvalidArgumentException $e) {
            throw new LiqPayException(__('LiqPay data is not valid JSON.'), $e);
        }
        if (!is_array($params)) {
            throw new LiqPayException(__('LiqPay data is not valid JSON.'));
        }

        return $params;
    }

    /**
     * Sign a "data" string.
     *
     * @param string $data
     * @param string $privateKey
     * @param string $algorithm Config::ALGORITHM_SHA3_256 or Config::ALGORITHM_SHA1
     * @return string
     */
    public function sign(string $data, string $privateKey, string $algorithm): string
    {
        $string = $privateKey . $data . $privateKey;
        $hash = match ($algorithm) {
            Config::ALGORITHM_SHA3_256 => hash('sha3-256', $string, true),
            Config::ALGORITHM_SHA1 => sha1($string, true),
            default => throw new \InvalidArgumentException(
                sprintf('Unsupported LiqPay signature algorithm "%s".', $algorithm)
            ),
        };

        return base64_encode($hash);
    }

    /**
     * Check a signature received from LiqPay.
     *
     * @param string $data
     * @param string $signature
     * @param string $privateKey
     * @param string $algorithm
     * @return bool
     */
    public function verify(string $data, string $signature, string $privateKey, string $algorithm): bool
    {
        return hash_equals($this->sign($data, $privateKey, $algorithm), $signature);
    }
}
