<?php declare(strict_types=1);

namespace Dropday\Shopware\Tests\Integration\Flow;

use Dropday\Shopware\Flow\SendOrderToDropdayAction;
use Dropday\Shopware\OrderSync\OrderSyncStatus;
use Dropday\Shopware\Tests\Integration\DropdayTestCase;
use Dropday\Shopware\Tests\Integration\Fixture\DropdayHttpRecorder;
use Dropday\Shopware\Tests\Integration\Fixture\OrderSyncFixtureTrait;
use Dropday\Shopware\Tests\Integration\Fixture\RecordingLogger;
use Shopware\Core\Content\Flow\Dispatching\StorableFlow;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Event\OrderAware;
use Shopware\Core\Framework\Uuid\Uuid;

class SendOrderToDropdayActionTest extends DropdayTestCase
{
    use OrderSyncFixtureTrait;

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
        static::assertSame(OrderSyncStatus::SENT, $this->syncRow($orderId)['status'] ?? null);
        static::assertTrue($this->logger->hasMessageContaining('sent to Dropday', 'info'));
    }

    public function testFailedRequestIsLoggedAndNoReferenceIsStored(): void
    {
        $orderId = $this->createDropdayOrder([['productId' => $this->createDropdayProduct()]], ['orderNumber' => 'FLOW-2']);
        $this->http->queue(422, ['message' => 'Errors', 'errors' => ['shipping_address.city' => ['Required']]]);

        $this->action()->handleFlow($this->flowFor($orderId));

        static::assertArrayNotHasKey('dropday_reference', $this->customFields($orderId));
        static::assertSame(OrderSyncStatus::FAILED, $this->syncRow($orderId)['status'] ?? null);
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

    public function testSentOrderIsNotSentAgainWhenAnotherFlowFires(): void
    {
        $orderId = $this->createDropdayOrder([['productId' => $this->createDropdayProduct()]]);

        $this->action()->handleFlow($this->flowFor($orderId));
        $this->action()->handleFlow($this->flowFor($orderId));

        static::assertCount(1, $this->http->requestsTo('POST', '/orders'));
        static::assertTrue($this->logger->hasMessageContaining('already handled by Dropday', 'info'));
    }

    public function testFailedOrderIsNotSentAgainWhenAnotherFlowFires(): void
    {
        $orderId = $this->createDropdayOrder([['productId' => $this->createDropdayProduct()]]);
        $this->http->queue(422, ['message' => 'Errors', 'errors' => ['shipping_address.city' => ['Required']]]);

        $this->action()->handleFlow($this->flowFor($orderId));
        $this->action()->handleFlow($this->flowFor($orderId));

        static::assertCount(1, $this->http->requestsTo('POST', '/orders'));
        static::assertSame(OrderSyncStatus::FAILED, $this->syncRow($orderId)['status'] ?? null);
    }

    public function testUnreachableDropdayQueuesTheOrderForARetry(): void
    {
        $orderId = $this->createDropdayOrder([['productId' => $this->createDropdayProduct()]]);
        $this->http->queueTransportError();

        $this->action()->handleFlow($this->flowFor($orderId));
        // A second trigger while the order waits for its retry doesn't send it early.
        $this->action()->handleFlow($this->flowFor($orderId));

        static::assertCount(1, $this->http->requestsTo('POST', '/orders'));
        static::assertSame(OrderSyncStatus::PENDING, $this->syncRow($orderId)['status'] ?? null);
        static::assertSame(1, (int) ($this->syncRow($orderId)['attempts'] ?? 0));
    }

    public function testSuccessfulSendAlsoRetriesOlderPendingOrders(): void
    {
        $sync = $this->createOrderSyncService($this->http, $this->logger);
        $older = $this->createDropdayOrder([['productId' => $this->createDropdayProduct()]], ['orderNumber' => 'FLOW-OLDER']);
        $sync->enqueue($older);
        $this->updateSyncRow($older, ['created_at' => $this->utc('-1 hour')]);

        $orderId = $this->createDropdayOrder([['productId' => $this->createDropdayProduct()]], ['orderNumber' => 'FLOW-NEW']);
        $this->action()->handleFlow($this->flowFor($orderId));

        static::assertSame(
            ['FLOW-NEW', 'FLOW-OLDER'],
            array_map(static fn (array $request) => $request['body']['external_id'], $this->http->requestsTo('POST', '/orders'))
        );
        static::assertSame(OrderSyncStatus::SENT, $this->syncRow($older)['status'] ?? null);
    }

    public function testUnknownOrderIsSkipped(): void
    {
        $orderId = Uuid::randomHex();

        $this->action()->handleFlow($this->flowFor($orderId));

        static::assertSame([], $this->http->requests);
        static::assertNull($this->syncRow($orderId), 'No queue row for an order that does not exist.');
        static::assertTrue($this->logger->hasMessageContaining('could not be loaded', 'warning'));
    }

    public function testFlowWithoutOrderIdDoesNothing(): void
    {
        $this->action()->handleFlow(new StorableFlow('checkout.order.placed', Context::createDefaultContext()));

        static::assertSame([], $this->http->requests);
    }

    private function action(): SendOrderToDropdayAction
    {
        return new SendOrderToDropdayAction($this->createOrderSyncService($this->http, $this->logger), $this->logger);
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
            ->search(new Criteria([$orderId]), Context::createDefaultContext())
            ->getEntities()
            ->first();

        return $order?->getCustomFields() ?? [];
    }
}
