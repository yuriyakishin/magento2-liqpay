<?php

declare(strict_types=1);

namespace Yu\LiqPay\Test\Unit\Model;

use Magento\Framework\Serialize\Serializer\Json;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\ResourceModel\Order\Collection;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Yu\LiqPay\Api\Data\LiqPayPaymentInterface;
use Yu\LiqPay\Api\Data\LiqPayPaymentInterfaceFactory;
use Yu\LiqPay\Exception\InvalidCallbackException;
use Yu\LiqPay\Model\CallbackHandler;
use Yu\LiqPay\Model\Config;
use Yu\LiqPay\Model\Data\LiqPayPayment;
use Yu\LiqPay\Model\PaymentInfo;
use Yu\LiqPay\Model\PaymentProcessor;
use Yu\LiqPay\Service\PaymentMapper;
use Yu\LiqPay\Service\Signature;

class CallbackHandlerTest extends TestCase
{
    private Signature $signature;
    private Config&MockObject $config;
    private PaymentProcessor&MockObject $processor;
    /** @var Order[] */
    private array $orders = [];
    private CallbackHandler $handler;

    protected function setUp(): void
    {
        $this->signature = new Signature(new Json());
        $this->config = $this->createMock(Config::class);
        $this->config->method('getPublicKey')->willReturnCallback(
            fn (int $storeId, bool $sandbox) => ($sandbox ? 'sandbox_pub_' : 'pub_') . $storeId
        );
        $this->config->method('getPrivateKey')->willReturnCallback(
            fn (int $storeId, bool $sandbox) => ($sandbox ? 'sandbox_priv_' : 'priv_') . $storeId
        );
        $this->config->method('getSignatureAlgorithm')->willReturn(Config::ALGORITHM_SHA3_256);

        $collection = $this->createMock(Collection::class);
        $collection->method('addFieldToFilter')->willReturnSelf();
        $collection->method('getIterator')->willReturnCallback(fn () => new \ArrayIterator($this->orders));
        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturn($collection);

        $paymentFactory = $this->createMock(LiqPayPaymentInterfaceFactory::class);
        $paymentFactory->method('create')->willReturnCallback(fn () => new LiqPayPayment());
        $this->processor = $this->createMock(PaymentProcessor::class);

        $this->handler = new CallbackHandler(
            $this->signature,
            $this->config,
            $collectionFactory,
            new PaymentMapper($paymentFactory),
            $this->processor,
            $this->createMock(LoggerInterface::class)
        );
    }

    public function testSignedCallbackIsProcessed(): void
    {
        $this->orders = [$this->order(11, 1, false)];
        [$data, $signature] = $this->liqPayCallback('pub_1', 'priv_1');
        $this->processor->expects($this->once())->method('process')->with(
            11,
            $this->callback(fn (LiqPayPaymentInterface $payment) => $payment->getStatus() === 'success'
                && $payment->getPaymentId() === '555')
        );

        $this->handler->handle($data, $signature);
    }

    public function testSandboxPaymentIsCheckedWithSandboxKeys(): void
    {
        $this->orders = [$this->order(11, 1, true)];
        [$data, $signature] = $this->liqPayCallback('sandbox_pub_1', 'sandbox_priv_1');
        $this->processor->expects($this->once())->method('process');

        $this->handler->handle($data, $signature);
    }

    public function testSameNumberInAnotherStoreIsFoundBySignature(): void
    {
        $this->orders = [$this->order(11, 1, false), $this->order(22, 2, false)];
        [$data, $signature] = $this->liqPayCallback('pub_2', 'priv_2');
        $this->processor->expects($this->once())->method('process')->with(22, $this->anything());

        $this->handler->handle($data, $signature);
    }

    public function testForgedSignatureIsRejected(): void
    {
        $this->orders = [$this->order(11, 1, false)];
        [$data] = $this->liqPayCallback('pub_1', 'priv_1');
        $this->processor->expects($this->never())->method('process');

        $this->expectException(InvalidCallbackException::class);

        $this->handler->handle($data, $this->signature->sign($data, 'attacker_key', Config::ALGORITHM_SHA3_256));
    }

    public function testForeignPublicKeyIsRejected(): void
    {
        $this->orders = [$this->order(11, 1, false)];
        [$data, $signature] = $this->liqPayCallback('other_pub', 'priv_1');

        $this->expectException(InvalidCallbackException::class);

        $this->handler->handle($data, $signature);
    }

    public function testLiveKeysDoNotPassForSandboxPayment(): void
    {
        $this->orders = [$this->order(11, 1, true)];
        [$data, $signature] = $this->liqPayCallback('pub_1', 'priv_1');

        $this->expectException(InvalidCallbackException::class);

        $this->handler->handle($data, $signature);
    }

    public function testOtherMethodOrderIsRejected(): void
    {
        $this->orders = [$this->order(11, 1, false, 'checkmo')];
        [$data, $signature] = $this->liqPayCallback('pub_1', 'priv_1');

        $this->expectException(InvalidCallbackException::class);

        $this->handler->handle($data, $signature);
    }

    public function testUnknownOrderIsRejected(): void
    {
        [$data, $signature] = $this->liqPayCallback('pub_1', 'priv_1');

        $this->expectException(InvalidCallbackException::class);

        $this->handler->handle($data, $signature);
    }

    public function testBrokenDataIsRejected(): void
    {
        $this->expectException(InvalidCallbackException::class);

        $this->handler->handle('%%%', 'x');
    }

    public function testEmptyCallbackIsRejected(): void
    {
        $this->expectException(InvalidCallbackException::class);

        $this->handler->handle('', '');
    }

    /**
     * LiqPay order for the test.
     *
     * @param int $id
     * @param int $storeId
     * @param bool $sandbox
     * @param string $method
     * @return Order
     */
    private function order(int $id, int $storeId, bool $sandbox, string $method = Config::METHOD_CODE): Order
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn($method);
        $payment->method('getAdditionalInformation')->with(PaymentInfo::SANDBOX)->willReturn($sandbox);
        $order = $this->createMock(Order::class);
        $order->method('getEntityId')->willReturn($id);
        $order->method('getStoreId')->willReturn($storeId);
        $order->method('getPayment')->willReturn($payment);

        return $order;
    }

    /**
     * Callback "data" and "signature" as LiqPay sends them.
     *
     * @param string $publicKey
     * @param string $privateKey
     * @return string[]
     */
    private function liqPayCallback(string $publicKey, string $privateKey): array
    {
        $data = $this->signature->encode([
            'public_key' => $publicKey,
            'order_id' => '000000011',
            'payment_id' => 555,
            'status' => 'success',
            'amount' => 100,
            'currency' => 'UAH',
            'action' => 'pay',
        ]);

        return [$data, $this->signature->sign($data, $privateKey, Config::ALGORITHM_SHA3_256)];
    }
}
