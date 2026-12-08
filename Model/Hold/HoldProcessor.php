<?php

declare(strict_types=1);

namespace Yu\LiqPay\Model\Hold;

use Magento\Framework\Phrase;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\Order\Payment;
use Psr\Log\LoggerInterface;
use Yu\LiqPay\Api\Data\LiqPayPaymentInterface;
use Yu\LiqPay\Exception\LiqPayException;
use Yu\LiqPay\Model\Config;
use Yu\LiqPay\Model\LiqPayStatus;
use Yu\LiqPay\Model\PaymentInfo;
use Yu\LiqPay\Model\PaymentMatcher;

/**
 * Applies LiqPay statuses of a two-step (hold) payment to its order.
 *
 * Called by the payment processor under the order lock, with the order freshly read.
 */
class HoldProcessor
{
    public function __construct(
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly OrderSender $orderSender,
        private readonly TimezoneInterface $timezone,
        private readonly HoldState $holdState,
        private readonly HoldReleaser $holdReleaser,
        private readonly PaymentMatcher $paymentMatcher,
        private readonly HoldOrderStatus $holdOrderStatus,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Apply the status if it concerns the blocked funds.
     *
     * @param Order $order
     * @param Payment $payment A payment with the hold flag
     * @param LiqPayPaymentInterface $liqPayPayment
     * @return bool Whether the status was handled; false leaves it to the one-step rules
     */
    public function apply(Order $order, Payment $payment, LiqPayPaymentInterface $liqPayPayment): bool
    {
        $status = $liqPayPayment->getStatus();
        $sandboxKeys = (bool)$payment->getAdditionalInformation(PaymentInfo::SANDBOX);
        // checked first: a sandbox charge and a sandbox block report the same "sandbox" status
        if (LiqPayStatus::isHeld($status, $sandboxKeys)) {
            $this->applyHeld($order, $payment, $liqPayPayment);
            return true;
        }
        if (!$this->holdState->isAuthorized($payment)) {
            // released for a canceled order before the block was recorded: LiqPay only confirms the release
            if ($status === LiqPayStatus::REVERSED && $payment->getAdditionalInformation(PaymentInfo::HOLD_RELEASED)) {
                $payment->setAdditionalInformation(PaymentInfo::STATUS, $status);
                $this->orderRepository->save($order);
                return true;
            }
            // never blocked here, e.g. charged in the LiqPay account before the block was seen
            return false;
        }
        if ($status === LiqPayStatus::SUCCESS) {
            $this->applyCharged($order, $payment, $liqPayPayment);
            return true;
        }
        if ($status === LiqPayStatus::REVERSED && !$payment->getAdditionalInformation(PaymentInfo::CAPTURED)) {
            $this->applyReleased($order, $payment, $liqPayPayment);
            return true;
        }

        return false;
    }

    /**
     * The funds are blocked: authorize the order, or release the block of a canceled order.
     *
     * @param Order $order
     * @param Payment $payment
     * @param LiqPayPaymentInterface $liqPayPayment
     * @return void
     */
    private function applyHeld(Order $order, Payment $payment, LiqPayPaymentInterface $liqPayPayment): void
    {
        $paymentId = (string)$liqPayPayment->getPaymentId();
        if ($paymentId === '') {
            $this->logger->error('LiqPay reported blocked funds without a payment ID.', $this->context($order));
            return;
        }
        if ($order->getState() === Order::STATE_CANCELED) {
            $this->releaseForCanceled($order, $payment, $liqPayPayment);
            return;
        }
        if ($this->holdState->isAuthorized($payment)) {
            return;
        }
        if ($order->getState() !== Order::STATE_PENDING_PAYMENT) {
            $this->logger->info('LiqPay blocked funds for an order not awaiting payment.', $this->context($order));
            return;
        }
        $status = $liqPayPayment->getStatus();
        if (!$this->paymentMatcher->matchesOrder($order, $liqPayPayment)) {
            if ($status === (string)$payment->getAdditionalInformation(PaymentInfo::STATUS)) {
                return;
            }
            $this->logger->error('LiqPay amount does not match the order.', $this->context($order, $liqPayPayment));
            $this->addComment($order, $payment, $status, __(
                'LiqPay blocked %1 %2 (payment ID %3), the order total is %4 %5. The order was not authorized.',
                $liqPayPayment->getAmount(),
                $liqPayPayment->getCurrency(),
                $paymentId,
                round((float)$order->getGrandTotal(), 2),
                $order->getOrderCurrencyCode()
            ));
            return;
        }

        $payment->setTransactionId($paymentId);
        $payment->setIsTransactionClosed(false);
        $payment->setAdditionalInformation(PaymentInfo::PAYMENT_ID, $paymentId);
        $payment->setAdditionalInformation(PaymentInfo::STATUS, $status);
        // authorizations are kept in the base currency; the order currency amount was checked above
        $payment->registerAuthorizationNotification((float)$order->getBaseGrandTotal());
        $this->holdOrderStatus->markBlocked($order);
        $order->addCommentToStatusHistory((string)__(
            'LiqPay blocked %1 %2 (payment ID %3). Charge it by %4: create an invoice with "Capture Online". '
            . 'Cancel the order to release the funds.',
            round($liqPayPayment->getAmount(), 2),
            $liqPayPayment->getCurrency(),
            $paymentId,
            $this->chargeDeadline()
        ));
        if ($payment->getAdditionalInformation(PaymentInfo::SANDBOX)) {
            $order->addCommentToStatusHistory((string)__('Sandbox payment: no money received.'));
        }
        $this->orderRepository->save($order);
        $this->sendOrderEmail($order);
    }

    /**
     * LiqPay charged the blocked funds without this shop's capture: from the LiqPay account.
     *
     * @param Order $order
     * @param Payment $payment
     * @param LiqPayPaymentInterface $liqPayPayment
     * @return void
     */
    private function applyCharged(Order $order, Payment $payment, LiqPayPaymentInterface $liqPayPayment): void
    {
        // charged from an invoice here, or released: nothing left to record
        if (!$this->holdState->isOpen($payment)) {
            return;
        }
        $paymentId = (string)$payment->getAdditionalInformation(PaymentInfo::PAYMENT_ID);
        $status = $liqPayPayment->getStatus();
        $payment->setAdditionalInformation(PaymentInfo::CAPTURED, true);
        if (!$this->paymentMatcher->matchesOrder($order, $liqPayPayment)) {
            $this->holdOrderStatus->clear($order);
            // core would put a partly paid order on fraud review: which items were charged is not known here
            $this->addComment($order, $payment, $status, __(
                'LiqPay charged %1 %2 of the blocked funds in the LiqPay account (payment ID %3); the order total is '
                . '%4 %5. Create an invoice for the charged items with "Capture Offline".',
                round($liqPayPayment->getAmount(), 2),
                $liqPayPayment->getCurrency(),
                $paymentId,
                round((float)$order->getGrandTotal(), 2),
                $order->getOrderCurrencyCode()
            ));
            return;
        }
        $payment->setTransactionId($paymentId . '-capture');
        $payment->setParentTransactionId($paymentId);
        $payment->setIsTransactionClosed(true);
        $payment->setShouldCloseParentTransaction(true);
        $payment->setAdditionalInformation(PaymentInfo::STATUS, $status);
        // creates and pays the invoice for the whole order
        $payment->registerCaptureNotification((float)$order->getBaseGrandTotal());
        $this->orderRepository->save($order);
    }

    /**
     * LiqPay no longer holds the funds although nothing was charged: the block expired or was released there.
     *
     * @param Order $order
     * @param Payment $payment
     * @param LiqPayPaymentInterface $liqPayPayment
     * @return void
     */
    private function applyReleased(Order $order, Payment $payment, LiqPayPaymentInterface $liqPayPayment): void
    {
        $alreadyReleased = (bool)$payment->getAdditionalInformation(PaymentInfo::HOLD_RELEASED);
        $payment->setAdditionalInformation(PaymentInfo::HOLD_RELEASED, true);
        $this->holdOrderStatus->clear($order);
        if ($alreadyReleased) {
            // released by this shop: the comment was added then
            $payment->setAdditionalInformation(PaymentInfo::STATUS, $liqPayPayment->getStatus());
            $this->orderRepository->save($order);
            return;
        }
        $this->addComment($order, $payment, $liqPayPayment->getStatus(), __(
            'LiqPay released the blocked funds (payment ID %1). The order can no longer be charged online.',
            (string)$payment->getAdditionalInformation(PaymentInfo::PAYMENT_ID)
        ));
    }

    /**
     * Funds were blocked for an order canceled meanwhile: they are of no use to the shop, release them.
     *
     * A failure is noted once; the cron retries, and the card's bank releases the block in 7-10 days anyway.
     *
     * @param Order $order
     * @param Payment $payment
     * @param LiqPayPaymentInterface $liqPayPayment
     * @return void
     */
    private function releaseForCanceled(Order $order, Payment $payment, LiqPayPaymentInterface $liqPayPayment): void
    {
        if ($payment->getAdditionalInformation(PaymentInfo::HOLD_RELEASED)) {
            return;
        }
        $paymentId = (string)$liqPayPayment->getPaymentId();
        $status = $liqPayPayment->getStatus();
        try {
            $released = $this->holdReleaser->release($order, $payment);
        } catch (LiqPayException $e) {
            $this->logger->warning(
                'LiqPay funds blocked for a canceled order were not released: ' . $e->getMessage(),
                $this->context($order, $liqPayPayment)
            );
            if ($status === (string)$payment->getAdditionalInformation(PaymentInfo::STATUS)) {
                return;
            }
            $this->addComment($order, $payment, $status, __(
                'LiqPay blocked funds after the order was canceled (payment ID %1) and they could not be released: '
                . '%2 Another attempt is made automatically; otherwise the card\'s bank releases them in 7-10 days.',
                $paymentId,
                $e->getMessage()
            ));
            return;
        }
        if (!$released) {
            $payment->setAdditionalInformation(PaymentInfo::STATUS, $status);
            $this->orderRepository->save($order);
            return;
        }
        $this->addComment($order, $payment, $status, __(
            'LiqPay blocked funds after the order was canceled (payment ID %1). The funds were released.',
            $paymentId
        ));
    }

    /**
     * Last day the block is guaranteed by every card network, in the default timezone.
     *
     * @return string
     */
    private function chargeDeadline(): string
    {
        return $this->timezone->date()
            ->modify(sprintf('+%d days', Config::HOLD_GUARANTEED_DAYS))
            ->format('Y-m-d');
    }

    /**
     * Send the order email once the funds are blocked, as a one-step payment does once paid.
     *
     * @param Order $order
     * @return void
     */
    private function sendOrderEmail(Order $order): void
    {
        if ($order->getEmailSent()) {
            return;
        }
        try {
            $this->orderSender->send($order);
        } catch (\Throwable $e) {
            $this->logger->error('Order email failed: ' . $e->getMessage(), $this->context($order));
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
