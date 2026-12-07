<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\UrlInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Yu\LiqPay\Api\Data\CheckoutFormInterfaceFactory;
use Yu\LiqPay\Model\CheckoutFormProvider;
use Yu\LiqPay\Model\Config;
use Yu\LiqPay\Model\Data\CheckoutForm;
use Yu\LiqPay\Model\PaymentInfo;
use Yu\LiqPay\Service\Signature;

class CheckoutFormProviderTest extends TestCase
{
    private const ORDER_ID = 42;
    private const STORE_ID = 1;

    private Order&MockObject $order;
    private Payment&MockObject $payment;
    private Config&MockObject $config;
    private Signature $signature;
    private CheckoutFormProvider $provider;
    /** @var array<string, mixed> */
    private array $paymentInfo = [PaymentInfo::SANDBOX => true];
    private string $locale = 'uk_UA';

    protected function setUp(): void
    {
        $this->payment = $this->createMock(Payment::class);
        $this->payment->method('getMethod')->willReturn(Config::METHOD_CODE);
        $this->payment->method('getAdditionalInformation')
            ->willReturnCallback(fn (string $key) => $this->paymentInfo[$key] ?? null);
        $this->order = $this->createMock(Order::class);
        $this->order->method('getPayment')->willReturn($this->payment);
        $this->order->method('getState')->willReturn(Order::STATE_PENDING_PAYMENT);
        $this->order->method('getStoreId')->willReturn(self::STORE_ID);
        $this->order->method('getGrandTotal')->willReturn(1234.567);
        $this->order->method('getOrderCurrencyCode')->willReturn('UAH');
        $this->order->method('getIncrementId')->willReturn('000000042');
        $this->order->method('getCreatedAt')->willReturn('2026-12-05 10:00:00');
        $orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $orderRepository->method('get')->with(self::ORDER_ID)->willReturn($this->order);

        $this->config = $this->createMock(Config::class);
        $this->config->method('getPublicKey')
            ->willReturnCallback(fn (int $storeId, bool $sandbox) => $sandbox ? 'sandbox_pub' : 'i_pub');
        $this->config->method('getPrivateKey')
            ->willReturnCallback(fn (int $storeId, bool $sandbox) => $sandbox ? 'sandbox_priv' : 'live_priv');
        $this->config->method('getSignatureAlgorithm')->willReturn(Config::ALGORITHM_SHA3_256);
        $this->config->method('getPayTypes')->willReturn(['card', 'gpay']);

        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(fn (string $path) => match ($path) {
            CheckoutFormProvider::XML_PATH_PENDING_LIFETIME => '480',
            CheckoutFormProvider::XML_PATH_LOCALE => $this->locale,
            default => null,
        });
        $store = $this->createMock(Store::class);
        $store->method('getFrontendName')->willReturn('Demo Store');
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->with(self::STORE_ID)->willReturn($store);
        $urlBuilder = $this->createMock(UrlInterface::class);
        $urlBuilder->method('getUrl')->willReturnCallback(fn (string $route) => 'https://shop.test/' . $route . '/');
        $formFactory = $this->createMock(CheckoutFormInterfaceFactory::class);
        $formFactory->method('create')->willReturnCallback(fn () => new CheckoutForm());

        $this->signature = new Signature(new Json());
        $this->provider = new CheckoutFormProvider(
            $orderRepository,
            $this->config,
            $this->signature,
            $formFactory,
            $scopeConfig,
            $storeManager,
            $urlBuilder,
            $this->createMock(LoggerInterface::class)
        );
    }

    public function testSandboxFormIsSignedWithSandboxKeys(): void
    {
        $form = $this->provider->getByOrderId(self::ORDER_ID);

        $this->assertSame(Config::CHECKOUT_URL, $form->getAction());
        $this->assertTrue($this->signature->verify(
            $form->getData(),
            $form->getSignature(),
            'sandbox_priv',
            Config::ALGORITHM_SHA3_256
        ));
        $this->assertSame([
            'version' => 7,
            'public_key' => 'sandbox_pub',
            'action' => 'pay',
            'amount' => 1234.57,
            'currency' => 'UAH',
            'description' => 'Order #000000042, Demo Store',
            'order_id' => '000000042',
            'language' => 'uk',
            'server_url' => 'https://shop.test/liqpay/callback/',
            'result_url' => 'https://shop.test/liqpay/checkout/return/',
            'expired_date' => '2026-12-05 18:00:00',
            'paytypes' => 'card,gpay',
            'sandbox' => 1,
        ], $this->signature->decode($form->getData()));
    }

    public function testLiveFormHasNoSandboxFlag(): void
    {
        $this->paymentInfo[PaymentInfo::SANDBOX] = false;
        $this->locale = 'ru_RU';

        $form = $this->provider->getByOrderId(self::ORDER_ID);
        $params = $this->signature->decode($form->getData());

        $this->assertSame('i_pub', $params['public_key']);
        $this->assertSame('en', $params['language']);
        $this->assertArrayNotHasKey('sandbox', $params);
        $this->assertTrue($this->signature->verify(
            $form->getData(),
            $form->getSignature(),
            'live_priv',
            Config::ALGORITHM_SHA3_256
        ));
    }

    public function testOtherMethodIsRefused(): void
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn('checkmo');
        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getState')->willReturn(Order::STATE_PENDING_PAYMENT);

        $this->expectException(LocalizedException::class);

        $this->providerFor($order)->getByOrderId(self::ORDER_ID);
    }

    public function testOrderNotAwaitingPaymentIsRefused(): void
    {
        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn($this->payment);
        $order->method('getState')->willReturn(Order::STATE_PROCESSING);

        $this->expectException(LocalizedException::class);

        $this->providerFor($order)->getByOrderId(self::ORDER_ID);
    }

    public function testUnsupportedCurrencyIsRefused(): void
    {
        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn($this->payment);
        $order->method('getState')->willReturn(Order::STATE_PENDING_PAYMENT);
        $order->method('getOrderCurrencyCode')->willReturn('PLN');

        $this->expectException(LocalizedException::class);

        $this->providerFor($order)->getByOrderId(self::ORDER_ID);
    }

    public function testMissingKeysAreRefused(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getPublicKey')->willReturn(null);
        $orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $orderRepository->method('get')->willReturn($this->order);
        $provider = new CheckoutFormProvider(
            $orderRepository,
            $config,
            $this->signature,
            $this->createMock(CheckoutFormInterfaceFactory::class),
            $this->createMock(ScopeConfigInterface::class),
            $this->createMock(StoreManagerInterface::class),
            $this->createMock(UrlInterface::class),
            $this->createMock(LoggerInterface::class)
        );

        $this->expectException(LocalizedException::class);

        $provider->getByOrderId(self::ORDER_ID);
    }

    /**
     * Provider that loads the given order.
     *
     * @param Order $order
     * @return CheckoutFormProvider
     */
    private function providerFor(Order $order): CheckoutFormProvider
    {
        $orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $orderRepository->method('get')->willReturn($order);

        return new CheckoutFormProvider(
            $orderRepository,
            $this->config,
            $this->signature,
            $this->createMock(CheckoutFormInterfaceFactory::class),
            $this->createMock(ScopeConfigInterface::class),
            $this->createMock(StoreManagerInterface::class),
            $this->createMock(UrlInterface::class),
            $this->createMock(LoggerInterface::class)
        );
    }
}
