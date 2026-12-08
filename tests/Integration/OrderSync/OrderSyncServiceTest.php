<?php declare(strict_types=1);

namespace Dropday\Shopware\Tests\Integration\OrderSync;

use Dropday\Shopware\Api\DropdayResponse;
use Dropday\Shopware\OrderSync\OrderSyncService;
use Dropday\Shopware\OrderSync\OrderSyncStatus;
use Dropday\Shopware\Tests\Integration\DropdayTestCase;
use Dropday\Shopware\Tests\Integration\Fixture\DropdayHttpRecorder;
use Dropday\Shopware\Tests\Integration\Fixture\OrderSyncFixtureTrait;
use Dropday\Shopware\Tests\Integration\Fixture\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Uuid\Uuid;

class OrderSyncServiceTest extends DropdayTestCase
{
    use OrderSyncFixtureTrait;

    private DropdayHttpRecorder $http;

    private RecordingLogger $logger;

    private OrderSyncService $sync;

    protected function setUp(): void
    {
        $this->http = new DropdayHttpRecorder();
        $this->logger = new RecordingLogger();
        $this->sync = $this->createOrderSyncService($this->http, $this->logger);
        $this->configureDropday();
    }

    /**
     * @return iterable<string, array{DropdayResponse, string}>
     */
    public static function responses(): iterable
    {
        yield '200 created' => [new DropdayResponse(200, ['reference' => 1]), OrderSyncStatus::SENT];
        yield '201 created' => [new DropdayResponse(201), OrderSyncStatus::SENT];
        yield '409 already exists' => [new DropdayResponse(409), OrderSyncStatus::SENT];
        yield '422 duplicate external_id' => [new DropdayResponse(422, ['errors' => ['external_id' => ['The external id has already been taken.']]]), OrderSyncStatus::SENT];
        yield 'network error' => [DropdayResponse::transportError('Connection refused'), OrderSyncStatus::OUTCOME_RETRY];
        yield '408 timeout' => [new DropdayResponse(408), OrderSyncStatus::OUTCOME_RETRY];
        yield '429 too many requests' => [new DropdayResponse(429), OrderSyncStatus::OUTCOME_RETRY];
        yield '500 server error' => [new DropdayResponse(500), OrderSyncStatus::OUTCOME_RETRY];
        yield '503 unavailable' => [new DropdayResponse(503), OrderSyncStatus::OUTCOME_RETRY];
        yield '400 bad request' => [new DropdayResponse(400), OrderSyncStatus::FAILED];
        yield '401 unauthorized' => [new DropdayResponse(401), OrderSyncStatus::FAILED];
        yield '404 not found' => [new DropdayResponse(404), OrderSyncStatus::FAILED];
        yield '422 validation error' => [new DropdayResponse(422, ['errors' => ['shipping_address.city' => ['Required']]]), OrderSyncStatus::FAILED];
    }

    #[DataProvider('responses')]
    public function testClassifiesDropdayAnswers(DropdayResponse $response, string $expected): void
    {
        static::assertSame($expected, OrderSyncService::classify($response));
    }

    public function testRetryDelayDoublesUpToSixHours(): void
    {
        static::assertSame([5, 10, 20, 40, 80, 160, 320, 360, 360], array_map(
            static fn (int $attempts) => OrderSyncService::retryDelayMinutes($attempts),
            [1, 2, 3, 4, 5, 6, 7, 8, 20]
        ));
    }

    public function testEnqueueAddsAPendingRowOnce(): void
    {
        $orderId = $this->createOrder();

        static::assertTrue($this->sync->enqueue($orderId));
        static::assertTrue($this->sync->enqueue($orderId));

        $row = $this->syncRow($orderId);
        static::assertNotNull($row);
        static::assertSame(OrderSyncStatus::PENDING, $row['status']);
        static::assertSame(0, (int) $row['attempts']);
        static::assertFalse($this->sync->isFinalized($orderId));
    }

    public function testEnqueueRefusesAnOrderThatDoesNotExist(): void
    {
        static::assertFalse($this->sync->enqueue(Uuid::randomHex()));
    }

    public function testSuccessfulSendMarksTheOrderSent(): void
    {
        $orderId = $this->createOrder('SYNC-OK');
        $this->sync->enqueue($orderId);

        static::assertSame(OrderSyncStatus::SENT, $this->sync->process($orderId, Context::createDefaultContext()));

        $row = $this->syncRow($orderId);
        static::assertSame(OrderSyncStatus::SENT, $row['status']);
        static::assertSame(1, (int) $row['attempts']);
        static::assertSame(200, (int) $row['last_http_code']);
        static::assertNull($row['last_error']);
        static::assertNull($row['locked_until']);
        static::assertSame('1000', $row['dropday_reference']);
        static::assertNotNull($row['sent_at']);
        static::assertTrue($this->sync->isFinalized($orderId));

        static::assertSame('SYNC-OK', $this->http->requestsTo('POST', '/orders')[0]['body']['external_id']);
        static::assertSame('1000', $this->orderCustomFields($orderId)['dropday_reference'] ?? null);
        static::assertTrue($this->logger->hasMessageContaining('Order SYNC-OK sent to Dropday: reference 1000', 'info'));

        $entity = $this->sync->getSync($orderId, Context::createDefaultContext());
        static::assertNotNull($entity);
        static::assertSame(OrderSyncStatus::SENT, $entity->getStatus());
        static::assertSame('1000', $entity->getDropdayReference());
    }

    public function testServerErrorKeepsTheOrderPendingAndBacksOff(): void
    {
        $orderId = $this->createOrder('SYNC-503');
        $this->sync->enqueue($orderId);
        $this->http->queue(503, ['message' => 'Maintenance']);

        static::assertSame(OrderSyncStatus::OUTCOME_RETRY, $this->sync->process($orderId, Context::createDefaultContext()));

        $row = $this->syncRow($orderId);
        static::assertSame(OrderSyncStatus::PENDING, $row['status']);
        static::assertSame(1, (int) $row['attempts']);
        static::assertSame(503, (int) $row['last_http_code']);
        static::assertSame('Dropday API error (503): Maintenance', $row['last_error']);
        static::assertGreaterThan($this->utc('+4 minutes'), $row['locked_until']);
        static::assertLessThan($this->utc('+6 minutes'), $row['locked_until']);
        static::assertTrue($this->logger->hasMessageContaining('retrying in 5 minutes', 'warning'));

        // Not due yet: not sent again.
        static::assertSame(OrderSyncStatus::OUTCOME_NOT_CLAIMED, $this->sync->process($orderId, Context::createDefaultContext()));
        static::assertCount(1, $this->http->requests);
    }

    public function testNetworkErrorKeepsTheOrderPending(): void
    {
        $orderId = $this->createOrder();
        $this->sync->enqueue($orderId);
        $this->http->queueTransportError('Connection timed out');

        static::assertSame(OrderSyncStatus::OUTCOME_RETRY, $this->sync->process($orderId, Context::createDefaultContext()));

        $row = $this->syncRow($orderId);
        static::assertSame(OrderSyncStatus::PENDING, $row['status']);
        static::assertNull($row['last_http_code']);
        static::assertStringContainsString('Connection timed out', (string) $row['last_error']);
    }

    public function testValidationErrorFailsTheOrderForGood(): void
    {
        $orderId = $this->createOrder('SYNC-422');
        $this->sync->enqueue($orderId);
        $this->http->queue(422, ['message' => 'Errors', 'errors' => ['shipping_address.postcode' => ['The postcode is invalid.']]]);

        static::assertSame(OrderSyncStatus::FAILED, $this->sync->process($orderId, Context::createDefaultContext()));

        $row = $this->syncRow($orderId);
        static::assertSame(OrderSyncStatus::FAILED, $row['status']);
        static::assertSame(422, (int) $row['last_http_code']);
        static::assertStringContainsString('The postcode is invalid.', (string) $row['last_error']);
        static::assertTrue($this->sync->isFinalized($orderId));
        static::assertTrue($this->logger->hasMessageContaining('Failed to send order SYNC-422', 'error'));
    }

    public function testDuplicateCountsAsSent(): void
    {
        $orderId = $this->createOrder();
        $this->sync->enqueue($orderId);
        $this->http->queue(422, ['message' => 'Errors', 'errors' => ['external_id' => ['The external id has already been taken.']]]);

        static::assertSame(OrderSyncStatus::SENT, $this->sync->process($orderId, Context::createDefaultContext()));
        static::assertNull($this->syncRow($orderId)['dropday_reference']);
        static::assertTrue($this->logger->hasMessageContaining('already existed at Dropday', 'info'));
    }

    public function testMissingCredentialsFailTheOrder(): void
    {
        $this->setDropdayConfig(['apiKey' => '']);
        $orderId = $this->createOrder();
        $this->sync->enqueue($orderId);

        static::assertSame(OrderSyncStatus::FAILED, $this->sync->process($orderId, Context::createDefaultContext()));
        static::assertStringContainsString('not configured', (string) $this->syncRow($orderId)['last_error']);
        static::assertSame([], $this->http->requests);
    }

    public function testOrderThatIsNotQueuedIsNotSent(): void
    {
        $orderId = $this->createOrder();

        static::assertSame(OrderSyncStatus::OUTCOME_NOT_CLAIMED, $this->sync->process($orderId, Context::createDefaultContext()));
        static::assertSame([], $this->http->requests);
    }

    public function testOrderClaimedByAnotherProcessIsNotSentTwice(): void
    {
        $orderId = $this->createOrder();
        $this->sync->enqueue($orderId);
        $this->updateSyncRow($orderId, ['status' => OrderSyncStatus::SENDING, 'locked_until' => $this->utc('+1 minute')]);

        static::assertSame(OrderSyncStatus::OUTCOME_NOT_CLAIMED, $this->sync->process($orderId, Context::createDefaultContext()));
        static::assertSame([], $this->http->requests);
    }

    public function testAbandonedClaimIsTakenOver(): void
    {
        $orderId = $this->createOrder();
        $this->sync->enqueue($orderId);
        $this->updateSyncRow($orderId, ['status' => OrderSyncStatus::SENDING, 'attempts' => 1, 'locked_until' => $this->utc('-1 minute')]);

        static::assertSame(OrderSyncStatus::SENT, $this->sync->process($orderId, Context::createDefaultContext()));
        static::assertSame(2, (int) $this->syncRow($orderId)['attempts']);
    }

    public function testGivesUpAfterTheMaximumNumberOfAttempts(): void
    {
        $orderId = $this->createOrder('SYNC-GIVE-UP');
        $this->sync->enqueue($orderId);
        $this->updateSyncRow($orderId, ['attempts' => OrderSyncService::MAX_ATTEMPTS - 1]);
        $this->http->queue(500, ['message' => 'Boom']);

        static::assertSame(OrderSyncStatus::FAILED, $this->sync->process($orderId, Context::createDefaultContext()));

        $row = $this->syncRow($orderId);
        static::assertSame(OrderSyncStatus::FAILED, $row['status']);
        static::assertStringContainsString('Gave up after 25 attempts', (string) $row['last_error']);
    }

    public function testProcessPendingSendsDueOrdersOldestFirstAndSkipsOthers(): void
    {
        $context = Context::createDefaultContext();
        $first = $this->createOrder('PENDING-1');
        $second = $this->createOrder('PENDING-2');
        $waiting = $this->createOrder('PENDING-WAITING');
        $sent = $this->createOrder('PENDING-SENT');
        foreach ([$first, $second, $waiting, $sent] as $index => $orderId) {
            $this->sync->enqueue($orderId);
            $this->updateSyncRow($orderId, ['created_at' => $this->utc(sprintf('-%d minutes', 10 - $index))]);
        }
        $this->updateSyncRow($waiting, ['locked_until' => $this->utc('+10 minutes')]);
        $this->updateSyncRow($sent, ['status' => OrderSyncStatus::SENT]);

        $outcomes = $this->sync->processPending(10, $context);

        static::assertSame([$first => OrderSyncStatus::SENT, $second => OrderSyncStatus::SENT], $outcomes);
        static::assertSame(
            ['PENDING-1', 'PENDING-2'],
            array_map(static fn (array $request) => $request['body']['external_id'], $this->http->requestsTo('POST', '/orders'))
        );
    }

    public function testProcessPendingStopsWhenDropdayIsUnreachable(): void
    {
        $first = $this->createOrder('DOWN-1');
        $second = $this->createOrder('DOWN-2');
        $this->sync->enqueue($first);
        $this->sync->enqueue($second);
        $this->updateSyncRow($first, ['created_at' => $this->utc('-2 minutes')]);
        $this->http->queueTransportError();

        $outcomes = $this->sync->processPending(10, Context::createDefaultContext());

        static::assertSame([$first => OrderSyncStatus::OUTCOME_RETRY], $outcomes);
        static::assertSame(OrderSyncStatus::PENDING, $this->syncRow($second)['status']);
        static::assertSame(0, (int) $this->syncRow($second)['attempts']);
    }

    public function testProcessPendingCanSkipAnOrder(): void
    {
        $orderId = $this->createOrder();
        $this->sync->enqueue($orderId);

        static::assertSame([], $this->sync->processPending(10, Context::createDefaultContext(), $orderId));
    }

    public function testDeletingTheOrderDeletesItsQueueRow(): void
    {
        $orderId = $this->createOrder();
        $this->sync->enqueue($orderId);

        static::getContainer()->get('order.repository')->delete([['id' => $orderId]], Context::createDefaultContext());

        static::assertNull($this->syncRow($orderId));
    }

    public function testQueueRowsAreAvailableThroughTheDal(): void
    {
        $orderId = $this->createOrder();
        $this->sync->enqueue($orderId);

        $criteria = new Criteria();
        $criteria->addAssociation('order');
        $rows = static::getContainer()->get('dropday_order_sync.repository')->search($criteria, Context::createDefaultContext())->getEntities();

        static::assertSame(1, $rows->count());
        static::assertSame($orderId, $rows->first()->getOrderId());
        static::assertSame($orderId, $rows->first()->getOrder()?->getId());
    }

    private function createOrder(?string $orderNumber = null): string
    {
        return $this->createDropdayOrder(
            [['productId' => $this->createDropdayProduct()]],
            ['orderNumber' => $orderNumber ?? 'SYNC-' . substr(Uuid::randomHex(), 0, 8)]
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function orderCustomFields(string $orderId): array
    {
        return static::getContainer()->get('order.repository')
            ->search(new Criteria([$orderId]), Context::createDefaultContext())
            ->getEntities()
            ->first()
            ?->getCustomFields() ?? [];
    }
}
