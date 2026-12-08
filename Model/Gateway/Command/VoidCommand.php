<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model\Gateway\Command;

use Magento\Framework\Exception\LocalizedException;
use Magento\Payment\Gateway\CommandInterface;
use Magento\Payment\Gateway\Helper\SubjectReader;
use Magento\Sales\Model\Order\Payment;
use Yu\LiqPay\Model\Hold\HoldOrderStatus;
use Yu\LiqPay\Model\Hold\HoldReleaser;
use Yu\LiqPay\Model\Hold\HoldState;
use Yu\LiqPay\Model\OrderLock;

/**
 * Releases funds blocked in LiqPay when the order is canceled or the authorization is voided.
 */
class VoidCommand implements CommandInterface
{
    public function __construct(
        private readonly HoldReleaser $holdReleaser,
        private readonly HoldState $holdState,
        private readonly OrderLock $orderLock,
        private readonly HoldOrderStatus $holdOrderStatus,
    ) {
    }

    /**
     * Release the block; a LiqPay refusal is thrown, so the order stays as it is.
     *
     * @param array<string, mixed> $commandSubject
     * @return null
     * @throws LocalizedException
     */
    public function execute(array $commandSubject)
    {
        $payment = SubjectReader::readPayment($commandSubject)->getPayment();
        if (!$payment instanceof Payment || !$this->holdState->isOpen($payment)) {
            return null;
        }
        $order = $payment->getOrder();
        $orderId = (int)$order->getId();
        // kept until the order is saved: a LiqPay callback must not see the release before the cancellation
        if (!$this->orderLock->lockUntilSaved($orderId)) {
            throw new LocalizedException(__('LiqPay is updating this order. Please try again in a minute.'));
        }
        try {
            $this->holdReleaser->release($order, $payment);
        } catch (\Throwable $e) {
            $this->orderLock->releaseKept($orderId);
            throw $e;
        }
        $payment->setIsTransactionClosed(true);
        // a void keeps the order processing; a cancel sets its own status afterwards
        $this->holdOrderStatus->clear($order);

        return null;
    }
}
