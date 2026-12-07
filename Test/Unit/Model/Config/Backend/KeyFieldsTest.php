<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Model\Config\Backend;

use Magento\Framework\App\Config\Value;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use PHPUnit\Framework\TestCase;
use Yu\LiqPay\Model\Config\Backend\PrivateKey;
use Yu\LiqPay\Model\Config\Backend\PublicKey;

class KeyFieldsTest extends TestCase
{
    private ObjectManager $objectManager;

    protected function setUp(): void
    {
        $this->objectManager = new ObjectManager($this);
    }

    /**
     * Fields, values and whether saving must fail.
     *
     * @return array<string, array{string, string, string, bool}>
     */
    public static function keys(): array
    {
        return [
            'live public key' => [PublicKey::class, 'public_key', 'i12345678', false],
            'sandbox key in live public field' => [PublicKey::class, 'public_key', 'sandbox_i12345678', true],
            'sandbox public key' => [PublicKey::class, 'sandbox_public_key', 'sandbox_i12345678', false],
            'live key in sandbox public field' => [PublicKey::class, 'sandbox_public_key', 'i12345678', true],
            'live private key' => [PrivateKey::class, 'private_key', 'abc123', false],
            'sandbox key in live private field' => [PrivateKey::class, 'private_key', 'sandbox_abc123', true],
            'sandbox private key' => [PrivateKey::class, 'sandbox_private_key', 'sandbox_abc123', false],
            'live key in sandbox private field' => [PrivateKey::class, 'sandbox_private_key', 'abc123', true],
            'empty sandbox field' => [PublicKey::class, 'sandbox_public_key', '', false],
            'unchanged obscured key' => [PrivateKey::class, 'sandbox_private_key', '******', false],
        ];
    }

    /**
     * @dataProvider keys
     */
    public function testKeyPrefix(string $class, string $field, string $value, bool $fails): void
    {
        $model = $this->create($class, $field, $value);
        if ($fails) {
            $this->expectException(LocalizedException::class);
        }

        $model->beforeSave();

        $this->addToAssertionCount(1);
    }

    public function testValueIsTrimmed(): void
    {
        $model = $this->create(PublicKey::class, 'sandbox_public_key', '  sandbox_i1  ');

        $model->beforeSave();

        $this->assertSame('sandbox_i1', $model->getValue());
    }

    public function testPrivateKeyIsStillEncrypted(): void
    {
        $encryptor = $this->createMock(EncryptorInterface::class);
        $encryptor->expects($this->once())->method('encrypt')->with('sandbox_abc')->willReturn('0:3:secret');
        $model = $this->objectManager->getObject(PrivateKey::class, ['encryptor' => $encryptor]);
        $model->setPath('payment/yu_liqpay/sandbox_private_key');
        $model->setValue(' sandbox_abc ');

        $model->beforeSave();

        $this->assertSame('0:3:secret', $model->getValue());
    }

    /**
     * Backend model for a field of the LiqPay group.
     *
     * @param string $class
     * @param string $field
     * @param string $value
     * @return Value
     */
    private function create(string $class, string $field, string $value): Value
    {
        $model = $this->objectManager->getObject(
            $class,
            ['encryptor' => $this->createMock(EncryptorInterface::class)]
        );
        $model->setPath('payment/yu_liqpay/' . $field);
        $model->setValue($value);

        return $model;
    }
}
