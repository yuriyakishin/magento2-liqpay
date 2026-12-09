<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model;

use Magento\Framework\Event\ManagerInterface as EventManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Phrase;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\Order\Payment\Transaction\ManagerInterface as TransactionManagerInterface;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Psr\Log\LoggerInterface;
use Yu\LiqPay\Api\Data\LiqPayPaymentInterface;
use Yu\LiqPay\Model\Hold\HoldProcessor;

/**
 * Applies a payment status reported by LiqPay to its order. Safe to call again with the same payment.
 *
 * Announces every applied status with EVENT_PROCESSED, so other modules can read the full LiqPay data.
 */
class PaymentProcessor
{
    // data: "order" and "liqpay_payment"; fired for every callback, return and cron check, repeats included
    public const EVENT_PROCESSED = 'yu_liqpay_payment_processed';

    public function __construct(
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly OrderCollectionFactory $orderCollectionFactory,
        private readonly OrderLock $orderLock,
        private readonly TransactionManagerInterface $transactionManager,
        private readonly OrderSender $orderSender,
        private readonly PaymentMatcher $paymentMatcher,
        private readonly HoldProcessor $holdProcessor,
        private readonly LoggerInterface $logger,
        private readonly EventManagerInterface $eventManager,
    ) {
    }

    /**
     * Apply the LiqPay payment to the order.
     *
     * @param int $orderId Order entity ID
     * @param LiqPayPaymentInterface $liqPayPayment
     * @return string Order state afterwards
     * @throws LocalizedException The order is being processed by another request; try again later
     * @throws NoSuchEntityException
     */
    public function process(int $orderId, LiqPayPaymentInterface $liqPayPayment): string
    {
        if (!$this->orderLock->lock($orderId)) {
            throw new LocalizedException(__('The order is being processed. Please try again later.'));
        }
        try {
            $order = $this->loadOrder($orderId);
            $payment = $order->getPayment();
            if ($payment instanceof Payment && $payment->getMethod() === Config::METHOD_CODE) {
                $this->apply($order, $payment, $liqPayPayment);
                $this->announce($order, $liqPayPayment);
            }

            return (string)$order->getState();
        } finally {
            $this->orderLock->unlock($orderId);
        }
    }

    /**
     * Cancel an order that is still awaiting payment.
     *
     * Runs under the same lock as payment processing, so a payment confirmed meanwhile is never canceled.
     *
     * @param int $orderId Order entity ID
     * @param string $comment Order comment explaining the cancellation
     * @return bool Whether the order was canceled
     * @throws NoSuchEntityException
     */
    public function cancelUnpaid(int $orderId, string $comment): bool
    {
        if (!$this->orderLock->lock($orderId)) {
            return false;
        }
        try {
            $order = $this->loadOrder($orderId);
            if ($order->getState() !== Order::STATE_PENDING_PAYMENT || !$order->canCancel()) {
                return false;
            }
            $order->cancel();
            $order->addCommentToStatusHistory($comment);
            $this->orderRepository->save($order);

            return true;
        } finally {
            $this->orderLock->unlock($orderId);
        }
    }

    /**
     * Read the order from the database, not from the repository's in-memory copy.
     *
     * Called after locking, so changes made by a parallel callback, return or cron are seen.
     *
     * @param int $orderId
     * @return Order
     * @throws NoSuchEntityException
     */
    private function loadOrder(int $orderId): Order
    {
        /** @var Order $order */
        $order = $this->orderCollectionFactory->create()
            ->addFieldToFilter('entity_id', $orderId)
            ->getFirstItem();
        if (!$order->getEntityId()) {
            throw NoSuchEntityException::singleField('entity_id', $orderId);
        }

        return $order;
    }

    /**
     * Tell other modules the status was applied; their errors must not fail the LiqPay callback.
     *
     * Runs under the order lock, so observers see the order as the status left it.
     *
     * @param Order $order
     * @param LiqPayPaymentInterface $liqPayPayment
     * @return void
     */
    private function announce(Order $order, LiqPayPaymentInterface $liqPayPayment): void
    {
        try {
            $this->eventManager->dispatch(
                self::EVENT_PROCESSED,
                ['order' => $order, 'liqpay_payment' => $liqPayPayment]
            );
        } catch (\Throwable $e) {
            $this->logger->error(
                'An observer of ' . self::EVENT_PROCESSED . ' failed: ' . $e->getMessage(),
                $this->context($order, $liqPayPayment) + ['exception' => $e]
            );
        }
    }

    /**
     * Decide what the status means for the order.
     *
     * @param Order $order
     * @param Payment $payment
     * @param LiqPayPaymentInterface $liqPayPayment
     * @return void
     */
    private function apply(Order $order, Payment $payment, LiqPayPaymentInterface $liqPayPayment): void
    {
        if ($payment->getAdditionalInformation(PaymentInfo::HOLD)
            && $this->holdProcessor->apply($order, $payment, $liqPayPayment)
        ) {
            return;
        }
        $status = $liqPayPayment->getStatus();
        $sandboxKeys = (bool)$payment->getAdditionalInformation(PaymentInfo::SANDBOX);
        if (LiqPayStatus::isPaid($status, $sandboxKeys)) {
            $this->registerPayment($order, $payment, $liqPayPayment, $sandboxKeys);
            return;
        }
        if ($status === (string)$payment->getAdditionalInformation(PaymentInfo::STATUS)) {
            return;
        }
        $message = match ($status) {
            LiqPayStatus::SANDBOX => __(
                'LiqPay reported a test (sandbox) payment for the live keys: no money was received. '
                . 'The order is not paid.'
            ),
            LiqPayStatus::FAILURE, LiqPayStatus::ERROR => __(
                'LiqPay payment failed: %1.',
                $liqPayPayment->getErrDescription() ?? $liqPayPayment->getErrCode() ?? $status
            ),
            LiqPayStatus::REVERSED => __(
                'LiqPay reports that payment %1 was refunded. Create a credit memo offline if needed.',
                (string)$liqPayPayment->getPaymentId()
            ),
            default => __('LiqPay payment status: %1.', $status),
        };
        $this->addComment($order, $payment, $status, $message);
    }

    /**
     * Mark the order as paid unless the payment was already registered or does not match the order.
     *
     * @param Order $order
     * @param Payment $payment
     * @param LiqPayPaymentInterface $liqPayPayment
     * @param bool $sandboxKeys
     * @return void
     */
    private function registerPayment(
        Order $order,
        Payment $payment,
        LiqPayPaymentInterface $liqPayPayment,
        bool $sandboxKeys
    ): void {
        $paymentId = (string)$liqPayPayment->getPaymentId();
        if ($paymentId === '') {
            $this->logger->error('LiqPay reported a paid order without a payment ID.', $this->context($order));
            return;
        }
        if ($this->transactionManager->isTransactionExists($paymentId, $payment->getId(), $order->getId())) {
            return;
        }
        $status = $liqPayPayment->getStatus();
        // LiqPay repeats callbacks: a problem already noted on the order is not noted again
        $alreadyNoted = $status === (string)$payment->getAdditionalInformation(PaymentInfo::STATUS);
        if ($order->getState() === Order::STATE_CANCELED) {
            if ($alreadyNoted) {
                return;
            }
            $this->logger->warning('LiqPay payment for a canceled order.', $this->context($order, $liqPayPayment));
            $this->addComment($order, $payment, $status, __(
                'Paid in LiqPay after the order was canceled (payment ID %1). '
                . 'Refund the payment in LiqPay or create the order again.',
                $paymentId
            ));
            return;
        }
        if ($order->getState() !== Order::STATE_PENDING_PAYMENT) {
            $this->logger->info('LiqPay payment for an order not awaiting payment.', $this->context($order));
            return;
        }
        if (!$this->paymentMatcher->matchesOrder($order, $liqPayPayment)) {
            if ($alreadyNoted) {
                return;
            }
            $this->logger->error('LiqPay amount does not match the order.', $this->context($order, $liqPayPayment));
            $this->addComment($order, $payment, $status, __(
                'LiqPay reported %1 %2 (payment ID %3), the order total is %4 %5. The order was not marked as paid.',
                $liqPayPayment->getAmount(),
                $liqPayPayment->getCurrency(),
                $paymentId,
                round((float)$order->getGrandTotal(), 2),
                $order->getOrderCurrencyCode()
            ));
            return;
        }

        $payment->setTransactionId($paymentId);
        $payment->setIsTransactionClosed(true);
        $payment->setAdditionalInformation(PaymentInfo::PAYMENT_ID, $paymentId);
        $payment->setAdditionalInformation(PaymentInfo::STATUS, $status);
        // invoices are kept in the base currency; the order currency amount was checked above
        $payment->registerCaptureNotification((float)$order->getBaseGrandTotal());
        if ($sandboxKeys) {
            $order->addCommentToStatusHistory((string)__('Sandbox payment: no money received.'));
        }
        $this->orderRepository->save($order);

        if (!$order->getEmailSent()) {
            try {
                $this->orderSender->send($order);
            } catch (\Throwable $e) {
                $this->logger->error('Order email failed: ' . $e->getMessage(), $this->context($order));
            }
        }
    }

    /**
     * Remember the status and add an order comment.
     *
     * @param Order $order
     * @param Payment $payment
     * @param string $status
     * @param Phrase $message
     * @return void
     */
    private function addComment(Order $order, Payment $payment, string $status, Phrase $message): void
    {
        $payment->setAdditionalInformation(PaymentInfo::STATUS, $status);
        $order->addCommentToStatusHistory((string)$message);
        $this->orderRepository->save($order);
    }

    /**
     * Log context without personal data.
     *
     * @param Order $order
     * @param LiqPayPaymentInterface|null $liqPayPayment
     * @return array<string, mixed>
     */
    private function context(Order $order, ?LiqPayPaymentInterface $liqPayPayment = null): array
    {
        $context = ['order' => $order->getIncrementId()];
        if ($liqPayPayment !== null) {
            $context += [
                'payment_id' => $liqPayPayment->getPaymentId(),
                'status' => $liqPayPayment->getStatus(),
                'amount' => $liqPayPayment->getAmount(),
                'currency' => $liqPayPayment->getCurrency(),
            ];
        }

        return $context;
    }
}
