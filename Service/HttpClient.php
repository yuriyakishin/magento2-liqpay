<?php

declare(strict_types=1);

namespace Yu\LiqPay\Service;

use Magento\Framework\HTTP\ClientFactory;
use Magento\Framework\Serialize\Serializer\Json;
use Psr\Log\LoggerInterface;
use Yu\LiqPay\Api\Data\LiqPayPaymentInterface;
use Yu\LiqPay\Exception\LiqPayException;
use Yu\LiqPay\Model\Config;
use Yu\LiqPay\Model\LiqPayStatus;

/**
 * Server-to-server LiqPay requests: payment status, refund and charging blocked funds.
 */
class HttpClient
{
    // err_code LiqPay returns for an order it has no payment for
    public const NOT_FOUND_CODES = ['payment_not_found'];

    private const RESULT_OK = 'ok';

    public function __construct(
        private readonly ClientFactory $clientFactory,
        private readonly Config $config,
        private readonly Signature $signature,
        private readonly PaymentMapper $paymentMapper,
        private readonly Json $json,
        private readonly LoggerInterface $logger,
        private readonly int $timeout = 15,
    ) {
    }

    /**
     * Ask LiqPay for the payment of an order.
     *
     * @param string $orderId Order increment ID sent to LiqPay
     * @param int $storeId Store of the order, for its keys
     * @param bool $sandbox Whether the payment was made with the sandbox keys
     * @return LiqPayPaymentInterface Payment ID is null when LiqPay has no payment for the order
     * @throws LiqPayException
     */
    public function status(string $orderId, int $storeId, bool $sandbox): LiqPayPaymentInterface
    {
        $response = $this->request(['action' => 'status', 'order_id' => $orderId], $storeId, $sandbox);
        $notFound = in_array($response['err_code'] ?? null, self::NOT_FOUND_CODES, true);
        if (($response['result'] ?? null) !== self::RESULT_OK && !$notFound) {
            throw new LiqPayException(__('LiqPay refused the status request: %1', $this->errorText($response)));
        }
        if ($notFound) {
            return $this->paymentMapper->fromArray($response)
                ->setStatus(LiqPayStatus::ERROR)
                ->setPaymentId(null);
        }
        if (!isset($response['status'])) {
            throw new LiqPayException(__('LiqPay returned an unexpected response.'));
        }
        $payment = $this->paymentMapper->fromArray($response);

        return $payment;
    }

    /**
     * Refund a paid order, fully or partly.
     *
     * @param string $orderId Order increment ID sent to LiqPay
     * @param float $amount Amount in the payment currency
     * @param int $storeId Store of the order, for its keys
     * @param bool $sandbox Whether the payment was made with the sandbox keys
     * @return LiqPayPaymentInterface
     * @throws LiqPayException
     */
    public function refund(string $orderId, float $amount, int $storeId, bool $sandbox): LiqPayPaymentInterface
    {
        $response = $this->request(
            ['action' => 'refund', 'order_id' => $orderId, 'amount' => round($amount, 2)],
            $storeId,
            $sandbox
        );
        if (($response['result'] ?? null) !== self::RESULT_OK) {
            throw new LiqPayException(__('LiqPay refused the refund: %1', $this->errorText($response)));
        }

        return $this->paymentMapper->fromArray($response);
    }

    /**
     * Charge funds blocked by a two-step payment, fully or partly; LiqPay releases the rest.
     *
     * @param array<string, mixed> $params Request parameters from the capture builders; "order_id" and "amount"
     *     are required, "action" is always hold_completion
     * @param int $storeId Store of the order, for its keys
     * @param bool $sandbox Whether the payment was made with the sandbox keys
     * @return LiqPayPaymentInterface
     * @throws LiqPayException
     */
    public function holdCompletion(array $params, int $storeId, bool $sandbox): LiqPayPaymentInterface
    {
        if (!isset($params['order_id'], $params['amount'])) {
            throw new LiqPayException(__('The LiqPay charge request has no order or amount.'));
        }
        $params['action'] = 'hold_completion';
        $response = $this->request($params, $storeId, $sandbox);
        $status = $response['status'] ?? null;
        if (($response['result'] ?? null) !== self::RESULT_OK
            || in_array($status, [LiqPayStatus::FAILURE, LiqPayStatus::ERROR], true)
        ) {
            throw new LiqPayException(
                __('LiqPay refused to charge the blocked funds: %1', $this->errorText($response))
            );
        }

        return $this->paymentMapper->fromArray($response);
    }

    /**
     * Send a signed request and decode the JSON answer.
     *
     * @param array<string, mixed> $params
     * @param int $storeId
     * @param bool $sandbox
     * @return array<string, mixed>
     * @throws LiqPayException
     */
    private function request(array $params, int $storeId, bool $sandbox): array
    {
        $publicKey = $this->config->getPublicKey($storeId, $sandbox);
        $privateKey = $this->config->getPrivateKey($storeId, $sandbox);
        if ($publicKey === null || $privateKey === null) {
            throw new LiqPayException(__('LiqPay keys are not configured.'));
        }
        $params = ['version' => Config::API_VERSION, 'public_key' => $publicKey] + $params;
        $data = $this->signature->encode($params);
        $signature = $this->signature->sign($data, $privateKey, $this->config->getSignatureAlgorithm($storeId));
        $context = ['action' => $params['action'], 'order_id' => $params['order_id']];

        $client = $this->clientFactory->create();
        $client->setTimeout($this->timeout);
        try {
            $client->post(Config::API_URL, ['data' => $data, 'signature' => $signature]);
        } catch (\Exception $e) {
            $this->logger->error('LiqPay request failed: ' . $e->getMessage(), $context);
            throw new LiqPayException(__('LiqPay is not reachable. Please try again later.'), $e);
        }

        try {
            $response = $this->json->unserialize((string)$client->getBody());
        } catch (\InvalidArgumentException $e) {
            $this->logger->error('LiqPay returned a non-JSON response.', $context + ['http' => $client->getStatus()]);
            throw new LiqPayException(__('LiqPay returned an unexpected response.'), $e);
        }
        if (!is_array($response)) {
            throw new LiqPayException(__('LiqPay returned an unexpected response.'));
        }
        if ($this->config->isDebug($storeId)) {
            $this->logger->info('LiqPay response', $context + [
                'result' => $response['result'] ?? null,
                'status' => $response['status'] ?? null,
                'payment_id' => $response['payment_id'] ?? null,
                'err_code' => $response['err_code'] ?? null,
            ]);
        }

        return $response;
    }

    /**
     * Readable error from a LiqPay response.
     *
     * @param array<string, mixed> $response
     * @return string
     */
    private function errorText(array $response): string
    {
        foreach (['err_description', 'err_code', 'status'] as $key) {
            if (isset($response[$key]) && is_scalar($response[$key]) && (string)$response[$key] !== '') {
                return (string)$response[$key];
            }
        }

        return 'unknown error';
    }
}
