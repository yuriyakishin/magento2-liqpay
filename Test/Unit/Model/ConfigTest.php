<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Yu\LiqPay\Model\Config;

class ConfigTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $settings = [];
    private EncryptorInterface&MockObject $encryptor;
    private Config $config;

    protected function setUp(): void
    {
        $this->settings = [];
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')
            ->willReturnCallback(fn (string $path) => $this->settings[$path] ?? null);
        $scopeConfig->method('isSetFlag')
            ->willReturnCallback(fn (string $path) => (bool)($this->settings[$path] ?? false));
        $this->encryptor = $this->createMock(EncryptorInterface::class);
        $this->config = new Config($scopeConfig, $this->encryptor);
    }

    public function testPrivateKeyIsDecrypted(): void
    {
        $this->settings[Config::XML_PATH_PRIVATE_KEY] = '0:3:encrypted';
        $this->encryptor->method('decrypt')->with('0:3:encrypted')->willReturn(' sandbox_private ');

        $this->assertSame('sandbox_private', $this->config->getPrivateKey(1));
    }

    public function testUndecryptableKeyIsNull(): void
    {
        $this->settings[Config::XML_PATH_PRIVATE_KEY] = '9:3:encrypted-with-old-key';
        $this->encryptor->method('decrypt')->willReturn('');

        $this->assertNull($this->config->getPrivateKey(1));
    }

    public function testPlainPrivateKeyIsUsedAsIs(): void
    {
        $this->settings[Config::XML_PATH_PRIVATE_KEY] = 'sandbox_plain';
        $this->encryptor->expects($this->never())->method('decrypt');

        $this->assertSame('sandbox_plain', $this->config->getPrivateKey(1));
    }

    public function testEmptyKeysAreNull(): void
    {
        $this->settings[Config::XML_PATH_PUBLIC_KEY] = '  ';

        $this->assertNull($this->config->getPublicKey(1));
        $this->assertNull($this->config->getPrivateKey(1));
        $this->assertFalse($this->config->isConfigured(1));
    }

    public function testConfiguredWhenBothKeysSet(): void
    {
        $this->settings[Config::XML_PATH_PUBLIC_KEY] = 'sandbox_public';
        $this->settings[Config::XML_PATH_PRIVATE_KEY] = 'sandbox_private';

        $this->assertTrue($this->config->isConfigured(1));
    }

    public function testSandboxModeUsesSandboxKeys(): void
    {
        $this->settings[Config::XML_PATH_PUBLIC_KEY] = 'i_live';
        $this->settings[Config::XML_PATH_PRIVATE_KEY] = 'live_private';
        $this->settings[Config::XML_PATH_SANDBOX_PUBLIC_KEY] = 'sandbox_i_test';
        $this->settings[Config::XML_PATH_SANDBOX_PRIVATE_KEY] = 'sandbox_private';
        $this->settings[Config::XML_PATH_SANDBOX] = '1';

        $this->assertSame('sandbox_i_test', $this->config->getPublicKey(1));
        $this->assertSame('sandbox_private', $this->config->getPrivateKey(1));
    }

    public function testExplicitModeOverridesSetting(): void
    {
        $this->settings[Config::XML_PATH_PUBLIC_KEY] = 'i_live';
        $this->settings[Config::XML_PATH_SANDBOX_PUBLIC_KEY] = 'sandbox_i_test';
        $this->settings[Config::XML_PATH_SANDBOX] = '1';

        $this->assertSame('i_live', $this->config->getPublicKey(1, false));
        $this->settings[Config::XML_PATH_SANDBOX] = '0';
        $this->assertSame('sandbox_i_test', $this->config->getPublicKey(1, true));
    }

    public function testConfiguredChecksKeysOfCurrentMode(): void
    {
        $this->settings[Config::XML_PATH_PUBLIC_KEY] = 'i_live';
        $this->settings[Config::XML_PATH_PRIVATE_KEY] = 'live_private';
        $this->settings[Config::XML_PATH_SANDBOX] = '1';

        $this->assertFalse($this->config->isConfigured(1));
    }

    public function testUnknownAlgorithmFallsBackToSha3(): void
    {
        $this->settings[Config::XML_PATH_SIGNATURE_ALGORITHM] = 'md5';

        $this->assertSame(Config::ALGORITHM_SHA3_256, $this->config->getSignatureAlgorithm(1));
    }

    public function testSha1AlgorithmIsKept(): void
    {
        $this->settings[Config::XML_PATH_SIGNATURE_ALGORITHM] = 'sha1';

        $this->assertSame(Config::ALGORITHM_SHA1, $this->config->getSignatureAlgorithm(1));
    }

    public function testPayTypesAreSplit(): void
    {
        $this->settings[Config::XML_PATH_PAYTYPES] = 'card, privat24,,gpay';

        $this->assertSame(['card', 'privat24', 'gpay'], $this->config->getPayTypes(1));
    }

    public function testNoPayTypesGiveEmptyList(): void
    {
        $this->assertSame([], $this->config->getPayTypes(1));
    }

    public function testFlags(): void
    {
        $this->settings[Config::XML_PATH_ACTIVE] = '1';
        $this->settings[Config::XML_PATH_SANDBOX] = '1';

        $this->assertTrue($this->config->isActive(1));
        $this->assertTrue($this->config->isSandbox(1));
        $this->settings[Config::XML_PATH_SANDBOX] = '0';
        $this->assertFalse($this->config->isSandbox(1));
        $this->assertFalse($this->config->isDebug(1));
    }
}
