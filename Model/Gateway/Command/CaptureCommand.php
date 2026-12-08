<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model\Gateway\Command;

use Magento\Framework\Exception\LocalizedException;
use Magento\Payment\Gateway\CommandInterface;
use Magento\Payment\Gateway\Helper\SubjectReader as CoreSubjectReader;
use Magento\Payment\Gateway\Request\BuilderInterface;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Payment;
use Yu\LiqPay\Model\Gateway\SubjectReader;
use Yu\LiqPay\Model\Hold\HoldState;
use Yu\LiqPay\Model\LiqPayStatus;
use Yu\LiqPay\Model\OrderLock;
use Yu\LiqPay\Model\PaymentInfo;
use Yu\LiqPay\Service\HttpClient;

/**
 * Charges funds blocked in LiqPay for an invoice ("Capture Online"), fully or partly.
 *
 * LiqPay allows one charge: after a partial charge it releases the rest of the block.
 */
class CaptureCommand implements CommandInterface
{
    // payment data key the capture observer puts the invoice under: core passes only the base amount
    public const INVOICE_KEY = 'yu_liqpay_capture_invoice';

    public function __construct(
        private readonly BuilderInterface $requestBuilder,
        private readonly HttpClient $httpClient,
        private readonly HoldState $holdState,
        private readonly OrderLock $orderLock,
    ) {
    }

    /**
     * Charge the invoice total in the order currency.
     *
     * LiqPay is asked for the current status first; a refusal is thrown, so the invoice is not saved.
     *
     * @param array<string, mixed> $commandSubject
     * @return null
     * @throws LocalizedException
     */
    public function execute(array $commandSubject)
    {
        $paymentDataObject = CoreSubjectReader::readPayment($commandSubject);
        $payment = $paymentDataObject->getPayment();
        if (!$payment instanceof Payment || !$this->holdState->isOpen($payment)) {
            throw new LocalizedException(__(
                'Only funds blocked in LiqPay can be charged online, once per order. Use "Capture Offline".'
            ));
        }
        $invoice = $payment->getData(self::INVOICE_KEY);
        if (!$invoice instanceof Invoice) {
            throw new LocalizedException(__('LiqPay funds can be charged online from an invoice only.'));
        }
        $order = $payment->getOrder();
        $orderId = (int)$order->getId();
        $storeId = (int)$order->getStoreId();
        $sandboxKeys = (bool)$payment->getAdditionalInformation(PaymentInfo::SANDBOX);
        // kept until the order is saved: a LiqPay callback must not see the charge before the invoice
        if (!$this->orderLock->lockUntilSaved($orderId)) {
            throw new LocalizedException(__('LiqPay is updating this order. Please try again in a minute.'));
        }
        try {
            // the order was loaded before the lock: the funds may have been charged or released meanwhile
            $current = $this->httpClient->status((string)$order->getIncrementId(), $storeId, $sandboxKeys);
            if (!LiqPayStatus::isHeld($current->getStatus(), $sandboxKeys)) {
                throw new LocalizedException(__(
                    'The LiqPay payment status is "%1": the funds are no longer blocked and were not charged.',
                    $current->getStatus()
                ));
            }
            $params = $this->requestBuilder->build([
                SubjectReader::PAYMENT => $paymentDataObject,
                SubjectReader::ORDER => $order,
                SubjectReader::INVOICE => $invoice,
                // LiqPay charges in the payment currency, which is the order currency; the subject amount is base
                SubjectReader::AMOUNT => round((float)$invoice->getGrandTotal(), 2),
            ]);
            $this->httpClient->holdCompletion($params, $storeId, $sandboxKeys);
        } catch (\Throwable $e) {
            $this->orderLock->releaseKept($orderId);
            throw $e;
        }

        $payment->setIsTransactionClosed(true);
        $payment->setShouldCloseParentTransaction(true);
        $payment->setAdditionalInformation(PaymentInfo::CAPTURED, true);

        return null;
    }
}
