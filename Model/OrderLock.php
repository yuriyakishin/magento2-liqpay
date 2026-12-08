<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model;

use Magento\Framework\Lock\LockManagerInterface;

/**
 * One lock per order shared by LiqPay status processing and the admin charge/release commands.
 *
 * A command keeps the lock until its order is committed, so a LiqPay callback arriving meanwhile
 * waits and then sees the saved result instead of the state before the command.
 */
class OrderLock
{
    private const PREFIX = 'yu_liqpay_order_';
    private const TIMEOUT = 10;

    /**
     * Orders whose lock is kept until they are saved.
     *
     * @var array<int, true>
     */
    private array $kept = [];

    public function __construct(
        private readonly LockManagerInterface $lockManager,
    ) {
    }

    /**
     * Lock the order, waiting a few seconds for another holder.
     *
     * @param int $orderId Order entity ID
     * @return bool Whether the lock was taken
     */
    public function lock(int $orderId): bool
    {
        return $this->lockManager->lock(self::PREFIX . $orderId, self::TIMEOUT);
    }

    /**
     * Release the order lock.
     *
     * @param int $orderId Order entity ID
     * @return void
     */
    public function unlock(int $orderId): void
    {
        $this->lockManager->unlock(self::PREFIX . $orderId);
    }

    /**
     * Lock the order until it is committed, see releaseKept().
     *
     * If the save fails, the lock is released when this object is destroyed at the end of the request.
     *
     * @param int $orderId Order entity ID
     * @return bool Whether the lock is held
     */
    public function lockUntilSaved(int $orderId): bool
    {
        if (isset($this->kept[$orderId])) {
            return true;
        }
        if (!$this->lock($orderId)) {
            return false;
        }
        $this->kept[$orderId] = true;

        return true;
    }

    /**
     * Release a lock taken with lockUntilSaved(); nothing happens if there is none.
     *
     * @param int $orderId Order entity ID
     * @return void
     */
    public function releaseKept(int $orderId): void
    {
        if (isset($this->kept[$orderId])) {
            unset($this->kept[$orderId]);
            $this->unlock($orderId);
        }
    }

    /**
     * Release locks whose order was never committed, e.g. after a failed save.
     *
     * Not every lock backend releases locks when the process ends.
     *
     * @return void
     */
    public function __destruct()
    {
        foreach (array_keys($this->kept) as $orderId) {
            $this->releaseKept($orderId);
        }
    }
}
