<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Model\Gateway\Request;

use PHPUnit\Framework\TestCase;
use Yu\LiqPay\Model\Config;
use Yu\LiqPay\Model\Gateway\Request\PayTypesBuilder;
use Yu\LiqPay\Model\Gateway\SubjectReader;

class PayTypesBuilderTest extends TestCase
{
    public function testSelectedTypesAreJoined(): void
    {
        $this->assertSame(['paytypes' => 'card,privat24,qr'], $this->build(['card', 'privat24', 'qr']));
    }

    public function testNothingSelectedLeavesAccountSettings(): void
    {
        $this->assertSame([], $this->build([]));
    }

    /**
     * Build for an order of store 4 with the given configured payment types.
     *
     * @param string[] $payTypes
     * @return array<string, mixed>
     */
    private function build(array $payTypes): array
    {
        $config = $this->createMock(Config::class);
        $config->method('getPayTypes')->with(4)->willReturn($payTypes);

        return (new PayTypesBuilder($config, new SubjectReader()))
            ->build(SubjectFactory::create($this, ['getStoreId' => 4]));
    }
}
