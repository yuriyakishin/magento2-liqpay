<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Model\ResourceModel;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\SelectRenderer;
use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Yu\LiqPay\Model\PaymentInfo;
use Yu\LiqPay\Model\ResourceModel\PendingOrders;

class PendingOrdersTest extends TestCase
{
    private Mysql&MockObject $connection;
    private PendingOrders $pendingOrders;
    private ?Select $select = null;

    protected function setUp(): void
    {
        $this->connection = $this->createMock(Mysql::class);
        $this->connection->method('select')->willReturnCallback(
            fn () => new Select($this->connection, $this->createMock(SelectRenderer::class))
        );
        $this->connection->method('quoteInto')->willReturnCallback(
            fn (string $text, $value) => str_replace('?', "'" . $value . "'", $text)
        );
        $this->connection->method('fetchCol')->willReturnCallback(function (Select $select) {
            $this->select = $select;
            return ['7', '9'];
        });
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $this->pendingOrders = new PendingOrders($resource);
    }

    public function testBlockedOrdersAreOpenProcessingBlocks(): void
    {
        $this->assertSame([7, 9], $this->pendingOrders->getBlockedIds(3, 10, 50, 13));

        $where = $this->where();
        $this->assertStringContainsString("MOD(o.entity_id, 24) = '13'", $where);
        $this->assertStringContainsString("o.state = 'processing'", $where);
        $this->assertStringContainsString("o.store_id = '3'", $where);
        $this->assertStringContainsString("< '864000'", $where);
        $this->assertQueryAccepts(
            [PaymentInfo::HOLD => true, PaymentInfo::STATUS => 'hold_wait'],
            [PaymentInfo::HOLD => true, PaymentInfo::STATUS => 'sandbox'],
        );
        $this->assertQueryRejects(
            [PaymentInfo::HOLD => false, PaymentInfo::STATUS => 'hold_wait'],
            [PaymentInfo::HOLD => true, PaymentInfo::STATUS => 'success'],
            [PaymentInfo::HOLD => true, PaymentInfo::STATUS => 'hold_wait', PaymentInfo::CAPTURED => true],
            [PaymentInfo::HOLD => true, PaymentInfo::STATUS => 'hold_wait', PaymentInfo::HOLD_RELEASED => true],
        );
    }

    public function testUnreleasedHoldsAreCanceledOrdersStillBlocked(): void
    {
        $this->pendingOrders->getUnreleasedHoldIds(3, 10, 50);

        $this->assertStringContainsString("o.state = 'canceled'", $this->where());
        $this->assertQueryAccepts([PaymentInfo::HOLD => true, PaymentInfo::STATUS => 'hold_wait']);
        $this->assertQueryRejects(
            [PaymentInfo::HOLD => true, PaymentInfo::STATUS => 'hold_wait', PaymentInfo::HOLD_RELEASED => true],
            [PaymentInfo::HOLD => true, PaymentInfo::STATUS => 'reversed'],
        );
    }

    /**
     * WHERE clause of the last query.
     *
     * @return string
     */
    private function where(): string
    {
        $this->assertNotNull($this->select);

        return implode(' ', $this->select->getPart(Select::WHERE));
    }

    /**
     * Assert the additional_information conditions of the last query accept each stored payment info.
     *
     * @param array<string, mixed> ...$infos
     * @return void
     */
    private function assertQueryAccepts(array ...$infos): void
    {
        foreach ($infos as $info) {
            $this->assertTrue($this->queryAccepts($info), json_encode($info));
        }
    }

    /**
     * Assert the additional_information conditions of the last query reject each stored payment info.
     *
     * @param array<string, mixed> ...$infos
     * @return void
     */
    private function assertQueryRejects(array ...$infos): void
    {
        foreach ($infos as $info) {
            $this->assertFalse($this->queryAccepts($info), json_encode($info));
        }
    }

    /**
     * Evaluate the LIKE conditions on additional_information as MySQL would for the JSON core stores.
     *
     * @param array<string, mixed> $info
     * @return bool
     */
    private function queryAccepts(array $info): bool
    {
        $stored = (new Json())->serialize(['method_title' => 'LiqPay'] + $info);
        $like = fn (string $pattern) => (bool)preg_match(
            '/^' . strtr(preg_quote($pattern, '/'), ['%' => '.*', '_' => '.']) . '$/s',
            $stored
        );
        foreach ($this->select->getPart(Select::WHERE) as $condition) {
            if (!str_contains($condition, 'p.additional_information')) {
                continue;
            }
            preg_match_all("/p\.additional_information (NOT )?LIKE '([^']*)'/", $condition, $found, PREG_SET_ORDER);
            $results = array_map(fn (array $m) => $like($m[2]) !== ($m[1] === 'NOT '), $found);
            // conditions joined by OR inside one WHERE part, AND between parts
            $accepted = str_contains($condition, ' OR ')
                ? in_array(true, $results, true)
                : !in_array(false, $results, true);
            if (!$accepted) {
                return false;
            }
        }

        return true;
    }
}
