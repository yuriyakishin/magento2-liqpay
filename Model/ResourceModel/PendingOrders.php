<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model\ResourceModel;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Sales\Model\Order;
use Yu\LiqPay\Model\Config;
use Yu\LiqPay\Model\LiqPayStatus;
use Yu\LiqPay\Model\PaymentInfo;

/**
 * Finds LiqPay orders whose payment may still change.
 */
class PendingOrders
{
    // blocked orders are split into this many groups, one group checked per hour: each order once a day
    public const BLOCKED_GROUPS = 24;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
    ) {
    }

    /**
     * IDs of a store's LiqPay orders awaiting payment, oldest first.
     *
     * @param int $storeId
     * @param int $minAgeMinutes Skip orders placed more recently: the customer may still be paying
     * @param int $lifetimeMinutes Skip orders untouched for this long: core cancels them; 0 means no limit
     * @param int $limit
     * @return int[]
     */
    public function getIds(int $storeId, int $minAgeMinutes, int $lifetimeMinutes, int $limit): array
    {
        $select = $this->select($storeId, Order::STATE_PENDING_PAYMENT, $limit)
            // same clock as the core cron that cancels expired orders
            ->where('TIME_TO_SEC(TIMEDIFF(CURRENT_TIMESTAMP, o.created_at)) >= ?', $minAgeMinutes * 60);
        if ($lifetimeMinutes > 0) {
            $select->where('TIME_TO_SEC(TIMEDIFF(CURRENT_TIMESTAMP, o.updated_at)) < ?', $lifetimeMinutes * 60);
        }

        return $this->fetchIds($select);
    }

    /**
     * IDs of a store's canceled LiqPay orders whose LiqPay payment link may still be paid, oldest first.
     *
     * The link expires one lifetime after the order was placed (see the checkout form's expired_date).
     *
     * @param int $storeId
     * @param int $lifetimeMinutes
     * @param int $limit
     * @return int[]
     */
    public function getCanceledIds(int $storeId, int $lifetimeMinutes, int $limit): array
    {
        if ($lifetimeMinutes <= 0) {
            return [];
        }
        $select = $this->select($storeId, Order::STATE_CANCELED, $limit)
            ->where('TIME_TO_SEC(TIMEDIFF(CURRENT_TIMESTAMP, o.created_at)) < ?', $lifetimeMinutes * 60);

        return $this->fetchIds($select);
    }

    /**
     * IDs of a store's canceled orders with funds blocked in LiqPay that a release attempt failed to free.
     *
     * Kept longer than the payment link: the block itself lasts until the card's bank drops it.
     *
     * @param int $storeId
     * @param int $days Skip orders placed earlier
     * @param int $limit
     * @return int[]
     */
    public function getUnreleasedHoldIds(int $storeId, int $days, int $limit): array
    {
        return $this->fetchIds($this->heldSelect($storeId, Order::STATE_CANCELED, $days, $limit));
    }

    /**
     * IDs of a store's processing orders whose funds were last seen blocked in LiqPay, oldest first.
     *
     * The funds may have been charged or released in the LiqPay account meanwhile. Only one of
     * BLOCKED_GROUPS groups is returned, so that each order is asked about once per round of groups.
     *
     * @param int $storeId
     * @param int $days Skip orders placed earlier
     * @param int $limit
     * @param int $group From 0 to BLOCKED_GROUPS - 1
     * @return int[]
     */
    public function getBlockedIds(int $storeId, int $days, int $limit, int $group): array
    {
        $select = $this->heldSelect($storeId, Order::STATE_PROCESSING, $days, $limit)
            ->where('p.additional_information NOT LIKE ?', $this->jsonPair(PaymentInfo::CAPTURED, true))
            ->where('MOD(o.entity_id, ' . self::BLOCKED_GROUPS . ') = ?', $group % self::BLOCKED_GROUPS);

        return $this->fetchIds($select);
    }

    /**
     * Two-step payments in the given state, placed within the given days, whose last known LiqPay status
     * is a block not released by this shop.
     *
     * @param int $storeId
     * @param string $state
     * @param int $days
     * @param int $limit
     * @return Select
     */
    private function heldSelect(int $storeId, string $state, int $days, int $limit): Select
    {
        $connection = $this->resourceConnection->getConnection('sales');
        // additional_information is stored as JSON; matching its text keeps the query portable
        $blocked = implode(' OR ', array_map(
            fn (string $status) => $connection->quoteInto(
                'p.additional_information LIKE ?',
                $this->jsonPair(PaymentInfo::STATUS, $status)
            ),
            [LiqPayStatus::HOLD_WAIT, LiqPayStatus::SANDBOX]
        ));

        return $this->select($storeId, $state, $limit)
            ->where('TIME_TO_SEC(TIMEDIFF(CURRENT_TIMESTAMP, o.created_at)) < ?', $days * 86400)
            ->where('p.additional_information LIKE ?', $this->jsonPair(PaymentInfo::HOLD, true))
            ->where('p.additional_information NOT LIKE ?', $this->jsonPair(PaymentInfo::HOLD_RELEASED, true))
            ->where($blocked);
    }

    /**
     * LIKE pattern of a key-value pair in the JSON-encoded additional information.
     *
     * @param string $key
     * @param string|bool $value
     * @return string
     */
    private function jsonPair(string $key, string|bool $value): string
    {
        return '%' . json_encode($key) . ':' . json_encode($value) . '%';
    }

    /**
     * Base query: a store's LiqPay orders in the given state.
     *
     * @param int $storeId
     * @param string $state
     * @param int $limit
     * @return Select
     */
    private function select(int $storeId, string $state, int $limit): Select
    {
        $connection = $this->resourceConnection->getConnection('sales');

        return $connection->select()
            ->from(['o' => $this->resourceConnection->getTableName('sales_order', 'sales')], ['entity_id'])
            ->join(
                ['p' => $this->resourceConnection->getTableName('sales_order_payment', 'sales')],
                'p.parent_id = o.entity_id',
                []
            )
            ->where('o.store_id = ?', $storeId)
            ->where('o.state = ?', $state)
            ->where('p.method = ?', Config::METHOD_CODE)
            ->order('o.entity_id ASC')
            ->limit($limit);
    }

    /**
     * Run the query and return integer IDs.
     *
     * @param Select $select
     * @return int[]
     */
    private function fetchIds(Select $select): array
    {
        return array_map('intval', $this->resourceConnection->getConnection('sales')->fetchCol($select));
    }
}
