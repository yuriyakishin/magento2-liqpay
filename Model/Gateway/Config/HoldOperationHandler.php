<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model\Gateway\Config;

use Magento\Payment\Gateway\Config\ValueHandlerInterface;
use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Yu\LiqPay\Model\Gateway\SubjectReader;
use Yu\LiqPay\Model\Hold\HoldState;

/**
 * Answers can_capture, can_void and can_cancel: only funds blocked in LiqPay are charged or released online.
 *
 * Charge-at-once payments keep the 1.0 behaviour: invoices are created by the module, cancel is offline.
 */
class HoldOperationHandler implements ValueHandlerInterface
{
    public function __construct(
        private readonly HoldState $holdState,
    ) {
    }

    /**
     * @inheritdoc
     */
    public function handle(array $subject, $storeId = null): bool
    {
        $paymentDataObject = $subject[SubjectReader::PAYMENT] ?? null;

        return $paymentDataObject instanceof PaymentDataObjectInterface
            && $this->holdState->isOpen($paymentDataObject->getPayment());
    }
}
