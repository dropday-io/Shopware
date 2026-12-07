<?php declare(strict_types=1);

namespace Dropday\Shopware\Tests\Integration\Flow;

use Dropday\Shopware\Tests\Integration\DropdayTestCase;
use Dropday\Shopware\Api\DropdayApiClient;
use Dropday\Shopware\Flow\SendOrderToDropdayAction;
use Dropday\Shopware\Service\OrderPayloadMapper;
use Dropday\Shopware\Tests\Integration\Fixture\DropdayHttpRecorder;
use Dropday\Shopware\Tests\Integration\Fixture\RecordingLogger;
use Shopware\Core\Content\Flow\Dispatching\StorableFlow;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Event\OrderAware;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;

class SendOrderToDropdayActionTest extends DropdayTestCase
{

    private DropdayHttpRecorder $http;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->http = new DropdayHttpRecorder();
        $this->logger = new RecordingLogger();
        $this->configureDropday();
    }

    public function testIsRegisteredAsFlowActionForOrderEvents(): void
    {
        static::assertSame('action.dropday.send.order', SendOrderToDropdayAction::getName());
        static::assertSame([OrderAware::class], $this->action()->requirements());
        static::assertInstanceOf(SendOrderToDropdayAction::class, static::getContainer()->get(SendOrderToDropdayAction::class));
    }

    public function testSendsTheOrderAndStoresTheDropdayReference(): void
    {
        $orderId = $this->createDropdayOrder([['productId' => $this->createDropdayProduct()]], ['orderNumber' => 'FLOW-1']);

        $this->action()->handleFlow($this->flowFor($orderId));

        $orders = $this->http->requestsTo('POST', '/orders');
        static::assertCount(1, $orders);
        static::assertSame('FLOW-1', $orders[0]['body']['external_id']);
        static::assertTrue($orders[0]['body']['test']);

        static::assertSame('1000', $this->customFields($orderId)['dropday_reference'] ?? null);
        static::assertTrue($this->logger->hasMessageContaining('sent to Dropday', 'info'));
    }

    public function testFailedRequestIsLoggedAndNoReferenceIsStored(): void
    {
        $orderId = $this->createDropdayOrder([['productId' => $this->createDropdayProduct()]], ['orderNumber' => 'FLOW-2']);
        $this->http->queue(422, ['message' => 'Errors', 'errors' => ['shipping_address.city' => ['Required']]]);

        $this->action()->handleFlow($this->flowFor($orderId));

        static::assertArrayNotHasKey('dropday_reference', $this->customFields($orderId));
        static::assertTrue($this->logger->hasMessageContaining('Failed to send order FLOW-2', 'error'));
    }

    public function testOrderThatAlreadyExistsAtDropdayIsNotAnError(): void
    {
        $orderId = $this->createDropdayOrder([['productId' => $this->createDropdayProduct()]], ['orderNumber' => 'FLOW-3']);
        $this->http->queue(409, ['message' => 'Order already exists', 'reference' => 555]);

        $this->action()->handleFlow($this->flowFor($orderId));

        static::assertSame('555', $this->customFields($orderId)['dropday_reference'] ?? null);
        static::assertSame([], $this->logger->messages('error'));
    }

    public function testUnknownOrderIsSkipped(): void
    {
        $this->action()->handleFlow($this->flowFor(Uuid::randomHex()));

        static::assertSame([], $this->http->requests);
        static::assertTrue($this->logger->hasMessageContaining('could not be loaded', 'warning'));
    }

    public function testFlowWithoutOrderIdDoesNothing(): void
    {
        $this->action()->handleFlow(new StorableFlow('checkout.order.placed', Context::createDefaultContext()));

        static::assertSame([], $this->http->requests);
    }

    private function action(): SendOrderToDropdayAction
    {
        $container = static::getContainer();

        return new SendOrderToDropdayAction(
            $container->get(OrderPayloadMapper::class),
            new DropdayApiClient($this->http->client(), $container->get(SystemConfigService::class), $this->logger),
            $container->get('order.repository'),
            $this->logger,
        );
    }

    private function flowFor(string $orderId): StorableFlow
    {
        return new StorableFlow('checkout.order.placed', Context::createDefaultContext(), [], [OrderAware::ORDER_ID => $orderId]);
    }

    /**
     * @return array<string, mixed>
     */
    private function customFields(string $orderId): array
    {
        $order = static::getContainer()->get('order.repository')
            ->search(new \Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria([$orderId]), Context::createDefaultContext())
            ->first();

        return $order?->getCustomFields() ?? [];
    }
}
