<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model\Gateway\Command;

use Magento\Framework\DataObject;
use Magento\Payment\Gateway\CommandInterface;
use Magento\Payment\Gateway\Helper\SubjectReader;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use Yu\LiqPay\Model\Config;
use Yu\LiqPay\Model\PaymentInfo;

/**
 * Keeps a new LiqPay order in "pending payment" until LiqPay confirms the payment.
 */
class InitializeCommand implements CommandInterface
{
    public function __construct(
        private readonly Config $config,
    ) {
    }

    /**
     * Set the initial order state and remember the key pair and payment action the payment uses.
     *
     * @param array<string, mixed> $commandSubject
     * @return null
     */
    public function execute(array $commandSubject)
    {
        $payment = SubjectReader::readPayment($commandSubject)->getPayment();
        if ($payment instanceof Payment) {
            $order = $payment->getOrder();
            // the order email is sent once LiqPay confirms the payment
            $order->setCanSendNewEmailFlag(false);
            $payment->setAdditionalInformation(
                PaymentInfo::SANDBOX,
                $this->config->isSandbox((int)$order->getStoreId())
            );
            // remembered per payment: changing the setting must not affect orders already awaiting payment
            $payment->setAdditionalInformation(
                PaymentInfo::HOLD,
                ($commandSubject['paymentAction'] ?? null) === Config::PAYMENT_ACTION_AUTHORIZE
            );
        }

        /** @var DataObject $stateObject */
        $stateObject = $commandSubject['stateObject'];
        $stateObject->setData('state', Order::STATE_PENDING_PAYMENT);
        $stateObject->setData('status', Order::STATE_PENDING_PAYMENT);
        $stateObject->setData('is_notified', false);

        return null;
    }
}
