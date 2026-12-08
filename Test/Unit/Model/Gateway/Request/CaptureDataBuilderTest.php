<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Model\Gateway\Request;

use PHPUnit\Framework\TestCase;
use Yu\LiqPay\Model\Gateway\Request\CaptureDataBuilder;
use Yu\LiqPay\Model\Gateway\SubjectReader;

class CaptureDataBuilderTest extends TestCase
{
    public function testChargesTheGivenAmountOfTheOrder(): void
    {
        $subject = SubjectFactory::create($this, ['getIncrementId' => '100000007'], false, true)
            + [SubjectReader::AMOUNT => 600.004];

        $this->assertSame(
            ['action' => 'hold_completion', 'order_id' => '100000007', 'amount' => 600.0],
            (new CaptureDataBuilder(new SubjectReader()))->build($subject)
        );
    }

    public function testAmountIsRequired(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new CaptureDataBuilder(new SubjectReader()))
            ->build(SubjectFactory::create($this, ['getIncrementId' => '100000007']));
    }
}
