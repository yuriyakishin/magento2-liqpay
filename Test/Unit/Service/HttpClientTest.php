<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Service;

use Magento\Framework\HTTP\ClientFactory;
use Magento\Framework\HTTP\ClientInterface;
use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Yu\LiqPay\Api\Data\LiqPayPaymentInterfaceFactory;
use Yu\LiqPay\Exception\LiqPayException;
use Yu\LiqPay\Model\Config;
use Yu\LiqPay\Model\Data\LiqPayPayment;
use Yu\LiqPay\Service\HttpClient;
use Yu\LiqPay\Service\PaymentMapper;
use Yu\LiqPay\Service\Signature;

class HttpClientTest extends TestCase
{
    private const STORE_ID = 3;
    private const PUBLIC_KEY = 'i_live_public';
    private const PRIVATE_KEY = 'live_private';
    private const SANDBOX_PUBLIC_KEY = 'sandbox_i_public';
    private const SANDBOX_PRIVATE_KEY = 'sandbox_private';

    private ClientInterface&MockObject $client;
    private Config&MockObject $config;
    private LoggerInterface&MockObject $logger;
    private Signature $signature;
    private HttpClient $httpClient;
    /** @var array<string, string> */
    private array $posted = [];
    private string $postedUrl = '';

    protected function setUp(): void
    {
        $this->client = $this->createMock(ClientInterface::class);
        $this->client->method('post')->willReturnCallback(function (string $url, array $params): void {
            $this->postedUrl = $url;
            $this->posted = $params;
        });
        $clientFactory = $this->createMock(ClientFactory::class);
        $clientFactory->method('create')->willReturn($this->client);

        $this->config = $this->createMock(Config::class);
        $this->config->method('getPublicKey')->willReturnCallback(
            fn (int $storeId, bool $sandbox) => $storeId === self::STORE_ID
                ? ($sandbox ? self::SANDBOX_PUBLIC_KEY : self::PUBLIC_KEY)
                : null
        );
        $this->config->method('getPrivateKey')->willReturnCallback(
            fn (int $storeId, bool $sandbox) => $storeId === self::STORE_ID
                ? ($sandbox ? self::SANDBOX_PRIVATE_KEY : self::PRIVATE_KEY)
                : null
        );
        $this->config->method('getSignatureAlgorithm')->willReturn(Config::ALGORITHM_SHA3_256);

        $paymentFactory = $this->createMock(LiqPayPaymentInterfaceFactory::class);
        $paymentFactory->method('create')->willReturnCallback(fn () => new LiqPayPayment());

        $this->logger = $this->createMock(LoggerInterface::class);
        $this->signature = new Signature(new Json());
        $this->httpClient = new HttpClient(
            $clientFactory,
            $this->config,
            $this->signature,
            new PaymentMapper($paymentFactory),
            new Json(),
            $this->logger
        );
    }

    public function testStatusSendsSignedRequest(): void
    {
        $this->respond(['result' => 'ok', 'status' => 'success', 'payment_id' => 77, 'order_id' => '100']);

        $payment = $this->httpClient->status('100', self::STORE_ID, false);

        $this->assertSame(Config::API_URL, $this->postedUrl);
        $this->assertSame(
            ['version' => 7, 'public_key' => self::PUBLIC_KEY, 'action' => 'status', 'order_id' => '100'],
            $this->signature->decode($this->posted['data'])
        );
        $this->assertTrue($this->signature->verify(
            $this->posted['data'],
            $this->posted['signature'],
            self::PRIVATE_KEY,
            Config::ALGORITHM_SHA3_256
        ));
        $this->assertSame('success', $payment->getStatus());
        $this->assertSame('77', $payment->getPaymentId());
    }

    public function testSandboxPaymentIsSignedWithSandboxKeys(): void
    {
        $this->respond(['result' => 'ok', 'status' => 'sandbox', 'payment_id' => 78]);

        $this->httpClient->status('100', self::STORE_ID, true);

        $this->assertSame(self::SANDBOX_PUBLIC_KEY, $this->signature->decode($this->posted['data'])['public_key']);
        $this->assertTrue($this->signature->verify(
            $this->posted['data'],
            $this->posted['signature'],
            self::SANDBOX_PRIVATE_KEY,
            Config::ALGORITHM_SHA3_256
        ));
    }

    public function testStatusOfUnknownPaymentIsNotAnException(): void
    {
        $this->respond(['result' => 'error', 'status' => 'error', 'err_code' => 'payment_not_found']);

        $payment = $this->httpClient->status('100', self::STORE_ID, false);

        $this->assertNull($payment->getPaymentId());
        $this->assertSame('error', $payment->getStatus());
        $this->assertSame('payment_not_found', $payment->getErrCode());
    }

    public function testUnknownPaymentWithoutStatusFieldIsNotAnException(): void
    {
        $this->respond(['result' => 'error', 'err_code' => 'payment_not_found']);

        $payment = $this->httpClient->status('100', self::STORE_ID, false);

        $this->assertNull($payment->getPaymentId());
        $this->assertSame('error', $payment->getStatus());
    }

    public function testHoldCompletionChargesWithSignedRequest(): void
    {
        $this->respond(['result' => 'ok', 'status' => 'success', 'payment_id' => 77, 'amount' => 600]);

        $payment = $this->httpClient->holdCompletion(
            ['order_id' => '100', 'amount' => 600.0, 'rro_info' => ['delivery_emails' => ['a@example.com']]],
            self::STORE_ID,
            false
        );

        $this->assertSame(Config::API_URL, $this->postedUrl);
        $this->assertSame([
            'version' => 7,
            'public_key' => self::PUBLIC_KEY,
            'order_id' => '100',
            'amount' => 600,
            'rro_info' => ['delivery_emails' => ['a@example.com']],
            'action' => 'hold_completion',
        ], $this->signature->decode($this->posted['data']));
        $this->assertSame('success', $payment->getStatus());
    }

    public function testHoldCompletionActionCannotBeChanged(): void
    {
        $this->respond(['result' => 'ok', 'status' => 'success', 'payment_id' => 77]);

        $this->httpClient->holdCompletion(
            ['order_id' => '100', 'amount' => 1.0, 'action' => 'refund'],
            self::STORE_ID,
            false
        );

        $this->assertSame('hold_completion', $this->signature->decode($this->posted['data'])['action']);
    }

    /**
     * @dataProvider refusedCharges
     * @param array<string, mixed> $response
     */
    public function testRefusedHoldCompletionIsAnException(array $response): void
    {
        $this->respond($response);

        $this->expectException(LiqPayException::class);

        $this->httpClient->holdCompletion(['order_id' => '100', 'amount' => 1.0], self::STORE_ID, false);
    }

    /**
     * LiqPay answers that did not charge the funds.
     *
     * @return array<string, array{array<string, mixed>}>
     */
    public static function refusedCharges(): array
    {
        return [
            'error result' => [['result' => 'error', 'err_description' => 'Not allowed']],
            'failure status' => [['result' => 'ok', 'status' => 'failure']],
        ];
    }

    public function testHoldCompletionNeedsOrderAndAmount(): void
    {
        $this->client->expects($this->never())->method('post');

        $this->expectException(LiqPayException::class);

        $this->httpClient->holdCompletion(['order_id' => '100'], self::STORE_ID, false);
    }

    public function testResponsesAreNotLoggedWithoutDebug(): void
    {
        $this->config->method('isDebug')->willReturn(false);
        $this->respond(['result' => 'ok', 'status' => 'success', 'payment_id' => 77]);
        $this->logger->expects($this->never())->method('info');

        $this->httpClient->status('100', self::STORE_ID, false);
    }

    public function testDebugLogHasNoKeysOrSignature(): void
    {
        $this->config->method('isDebug')->willReturn(true);
        $this->respond([
            'result' => 'ok',
            'status' => 'success',
            'payment_id' => 77,
            'public_key' => self::PUBLIC_KEY,
            'sender_card_mask2' => '424242*42',
            'ip' => '192.0.2.1',
        ]);
        $logged = [];
        $this->logger->method('info')->willReturnCallback(function (string $message, array $context) use (&$logged) {
            $logged[] = $message . ' ' . json_encode($context);
        });

        $this->httpClient->status('100', self::STORE_ID, false);

        $this->assertCount(1, $logged);
        $this->assertStringContainsString('"status":"success"', $logged[0]);
        foreach ([self::PUBLIC_KEY, self::PRIVATE_KEY, $this->posted['signature'], '424242', '192.0.2.1'] as $secret) {
            $this->assertStringNotContainsString($secret, $logged[0]);
        }
    }

    public function testStatusErrorIsAnException(): void
    {
        $this->respond(['result' => 'error', 'status' => 'error', 'err_code' => 'public_key_not_found']);

        $this->expectException(LiqPayException::class);

        $this->httpClient->status('100', self::STORE_ID, false);
    }

    public function testStatusWithoutStatusFieldIsAnException(): void
    {
        $this->respond(['result' => 'ok']);

        $this->expectException(LiqPayException::class);

        $this->httpClient->status('100', self::STORE_ID, false);
    }

    public function testConnectionFailureIsAnException(): void
    {
        $this->client = $this->createMock(ClientInterface::class);
        $this->client->method('post')->willThrowException(new \Exception('Operation timed out'));
        $clientFactory = $this->createMock(ClientFactory::class);
        $clientFactory->method('create')->willReturn($this->client);
        $paymentFactory = $this->createMock(LiqPayPaymentInterfaceFactory::class);
        $httpClient = new HttpClient(
            $clientFactory,
            $this->config,
            $this->signature,
            new PaymentMapper($paymentFactory),
            new Json(),
            $this->logger
        );
        $this->logger->expects($this->once())->method('error');

        $this->expectException(LiqPayException::class);

        $httpClient->status('100', self::STORE_ID, false);
    }

    public function testNonJsonResponseIsAnException(): void
    {
        $this->client->method('getBody')->willReturn('<html>Bad gateway</html>');

        $this->expectException(LiqPayException::class);

        $this->httpClient->status('100', self::STORE_ID, false);
    }

    public function testRefundSendsRoundedAmount(): void
    {
        $this->respond(['result' => 'ok', 'status' => 'reversed', 'payment_id' => 77]);

        $payment = $this->httpClient->refund('100', 10.456, self::STORE_ID, false);

        $params = $this->signature->decode($this->posted['data']);
        $this->assertSame('refund', $params['action']);
        $this->assertSame(10.46, $params['amount']);
        $this->assertSame('reversed', $payment->getStatus());
    }

    public function testRefundErrorCarriesLiqPayMessage(): void
    {
        $this->respond(['result' => 'error', 'status' => 'error', 'err_description' => 'Insufficient funds']);

        $this->expectException(LiqPayException::class);
        $this->expectExceptionMessage('Insufficient funds');

        $this->httpClient->refund('100', 10.0, self::STORE_ID, false);
    }

    public function testMissingKeysAreAnException(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getPublicKey')->willReturn(null);
        $paymentFactory = $this->createMock(LiqPayPaymentInterfaceFactory::class);
        $clientFactory = $this->createMock(ClientFactory::class);
        $clientFactory->expects($this->never())->method('create');
        $httpClient = new HttpClient(
            $clientFactory,
            $config,
            $this->signature,
            new PaymentMapper($paymentFactory),
            new Json(),
            $this->logger
        );

        $this->expectException(LiqPayException::class);

        $httpClient->status('100', self::STORE_ID, false);
    }

    /**
     * Make the HTTP client answer with this JSON.
     *
     * @param array<string, mixed> $response
     * @return void
     */
    private function respond(array $response): void
    {
        $this->client->method('getBody')->willReturn(json_encode($response));
    }
}
