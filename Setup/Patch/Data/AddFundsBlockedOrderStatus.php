<?php

declare(strict_types=1);

namespace Yu\LiqPay\Setup\Patch\Data;

use Magento\Framework\Setup\Patch\DataPatchInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\StatusFactory;
use Magento\Sales\Model\ResourceModel\Order\Status as StatusResource;
use Yu\LiqPay\Model\Hold\HoldOrderStatus;

/**
 * Adds the "Funds Blocked" order status to the processing state.
 *
 * Visible on the storefront: a status hidden there would hide the order from the customer's account.
 */
class AddFundsBlockedOrderStatus implements DataPatchInterface
{
    public function __construct(
        private readonly StatusFactory $statusFactory,
        private readonly StatusResource $statusResource,
    ) {
    }

    /**
     * Create the status unless the shop already has it, and assign it to the processing state.
     *
     * @return $this
     */
    public function apply(): self
    {
        $status = $this->statusFactory->create();
        $this->statusResource->load($status, HoldOrderStatus::CODE);
        if (!$status->getStatus()) {
            $status->setData(['status' => HoldOrderStatus::CODE, 'label' => HoldOrderStatus::LABEL]);
            $this->statusResource->save($status);
        }
        $this->statusResource->assignState(HoldOrderStatus::CODE, Order::STATE_PROCESSING, false, true);

        return $this;
    }

    /**
     * @inheritdoc
     */
    public static function getDependencies(): array
    {
        return [];
    }

    /**
     * @inheritdoc
     */
    public function getAliases(): array
    {
        return [];
    }
}
