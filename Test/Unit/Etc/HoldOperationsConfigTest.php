<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Etc;

use PHPUnit\Framework\TestCase;
use Yu\LiqPay\Model\Gateway\Config\HoldOperationHandler;

class HoldOperationsConfigTest extends TestCase
{
    /**
     * The payment adapter runs a command only when its can_<command> value is true.
     *
     * @dataProvider commands
     * @param string $command
     */
    public function testEveryHoldCommandHasItsPermission(string $command): void
    {
        $xml = simplexml_load_file(__DIR__ . '/../../../etc/di.xml');
        $handlers = $xml->xpath(
            '//virtualType[@name="Yu\LiqPay\Model\Gateway\ValueHandlerPool"]//argument[@name="handlers"]/item'
        );
        $commands = $xml->xpath(
            '//virtualType[@name="Yu\LiqPay\Model\Gateway\CommandPool"]//argument[@name="commands"]/item'
        );

        $this->assertContains($command, array_map(fn ($item) => (string)$item['name'], $commands));
        $this->assertContains(
            HoldOperationHandler::class,
            array_map(
                fn ($item) => (string)$item,
                array_filter($handlers, fn ($item) => (string)$item['name'] === 'can_' . $command)
            )
        );
    }

    /**
     * Commands of the two-step payment.
     *
     * @return array<string, array{string}>
     */
    public static function commands(): array
    {
        return ['capture' => ['capture'], 'void' => ['void'], 'cancel' => ['cancel']];
    }
}
