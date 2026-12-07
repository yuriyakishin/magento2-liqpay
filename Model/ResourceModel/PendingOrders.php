<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model\ResourceModel;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Sales\Model\Order;
use Yu\LiqPay\Model\Config;

/**
 * Finds LiqPay orders whose payment may still change.
 */
class PendingOrders
{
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
