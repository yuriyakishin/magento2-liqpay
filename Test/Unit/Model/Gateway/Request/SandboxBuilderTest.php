<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Model\Gateway\Request;

use PHPUnit\Framework\TestCase;
use Yu\LiqPay\Model\Gateway\Request\SandboxBuilder;
use Yu\LiqPay\Model\Gateway\SubjectReader;

class SandboxBuilderTest extends TestCase
{
    public function testSandboxPaymentIsFlagged(): void
    {
        $this->assertSame(
            ['sandbox' => 1],
            (new SandboxBuilder(new SubjectReader()))->build(SubjectFactory::create($this, [], true))
        );
    }

    public function testLivePaymentIsNotFlagged(): void
    {
        $this->assertSame(
            [],
            (new SandboxBuilder(new SubjectReader()))->build(SubjectFactory::create($this, []))
        );
    }
}
