<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Service;

use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\TestCase;
use Yu\LiqPay\Exception\LiqPayException;
use Yu\LiqPay\Model\Config;
use Yu\LiqPay\Service\Signature;

class SignatureTest extends TestCase
{
    // worked example from the LiqPay checkout documentation
    private const PRIVATE_KEY = 'a4825234f4bae72a0be04eafe9e8e2bada209255';
    private const PARAMS = [
        'public_key' => 'i00000000',
        'version' => 7,
        'action' => 'pay',
        'amount' => '3',
        'currency' => 'UAH',
        'description' => 'test',
        'order_id' => '000001',
    ];
    private const DATA = 'eyJwdWJsaWNfa2V5IjoiaTAwMDAwMDAwIiwidmVyc2lvbiI6NywiYWN0aW9uIjoicGF5IiwiYW1vdW50IjoiMy'
        . 'IsImN1cnJlbmN5IjoiVUFIIiwiZGVzY3JpcHRpb24iOiJ0ZXN0Iiwib3JkZXJfaWQiOiIwMDAwMDEifQ==';
    private const SHA3_SIGNATURE = '0adgJ8F2Ds5HCVkcz4AlmdLMRoIJf7IxsL3QmeFRz/s=';
    private const SHA1_SIGNATURE = 'CZQ2WPZ4+rJnKdg5BT9lSsJtXZk=';

    private Signature $signature;

    protected function setUp(): void
    {
        $this->signature = new Signature(new Json());
    }

    public function testEncodeMatchesDocumentation(): void
    {
        $this->assertSame(self::DATA, $this->signature->encode(self::PARAMS));
    }

    public function testDecodeRestoresParams(): void
    {
        $this->assertSame(self::PARAMS, $this->signature->decode(self::DATA));
    }

    public function testSha3SignatureMatchesDocumentation(): void
    {
        $this->assertSame(
            self::SHA3_SIGNATURE,
            $this->signature->sign(self::DATA, self::PRIVATE_KEY, Config::ALGORITHM_SHA3_256)
        );
    }

    public function testSha1Signature(): void
    {
        $this->assertSame(
            self::SHA1_SIGNATURE,
            $this->signature->sign(self::DATA, self::PRIVATE_KEY, Config::ALGORITHM_SHA1)
        );
    }

    public function testVerifyAcceptsValidSignature(): void
    {
        $this->assertTrue(
            $this->signature->verify(self::DATA, self::SHA3_SIGNATURE, self::PRIVATE_KEY, Config::ALGORITHM_SHA3_256)
        );
    }

    public function testVerifyRejectsWrongKeyOrAlgorithm(): void
    {
        $this->assertFalse(
            $this->signature->verify(self::DATA, self::SHA3_SIGNATURE, 'other_key', Config::ALGORITHM_SHA3_256)
        );
        $this->assertFalse(
            $this->signature->verify(self::DATA, self::SHA3_SIGNATURE, self::PRIVATE_KEY, Config::ALGORITHM_SHA1)
        );
    }

    public function testVerifyRejectsTamperedData(): void
    {
        $tampered = $this->signature->encode(['amount' => '1'] + self::PARAMS);

        $this->assertFalse(
            $this->signature->verify($tampered, self::SHA3_SIGNATURE, self::PRIVATE_KEY, Config::ALGORITHM_SHA3_256)
        );
    }

    public function testUnknownAlgorithmIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->signature->sign(self::DATA, self::PRIVATE_KEY, 'md5');
    }

    public function testDecodeRejectsInvalidBase64(): void
    {
        $this->expectException(LiqPayException::class);

        $this->signature->decode('%%%not base64%%%');
    }

    public function testDecodeRejectsNonJson(): void
    {
        $this->expectException(LiqPayException::class);

        $this->signature->decode(base64_encode('not json'));
    }

    public function testDecodeRejectsScalarJson(): void
    {
        $this->expectException(LiqPayException::class);

        $this->signature->decode(base64_encode('123'));
    }
}
