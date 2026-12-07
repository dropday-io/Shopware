<?php declare(strict_types=1);

namespace Dropday\Shopware\Tests\Integration\Api;

use Dropday\Shopware\Tests\Integration\DropdayTestCase;
use Dropday\Shopware\Api\DropdayApiClient;
use Dropday\Shopware\Api\DropdayApiException;
use Dropday\Shopware\Tests\Integration\Fixture\DropdayHttpRecorder;
use Dropday\Shopware\Tests\Integration\Fixture\RecordingLogger;
use Shopware\Core\System\SystemConfig\SystemConfigService;

class DropdayApiClientTest extends DropdayTestCase
{

    private DropdayHttpRecorder $http;

    private RecordingLogger $logger;

    private DropdayApiClient $client;

    protected function setUp(): void
    {
        $this->http = new DropdayHttpRecorder();
        $this->logger = new RecordingLogger();
        $this->client = new DropdayApiClient(
            $this->http->client(),
            static::getContainer()->get(SystemConfigService::class),
            $this->logger
        );
    }

    public function testCreateOrderSendsCredentialsAndForcesTestFlagWhenNotLive(): void
    {
        $this->configureDropday(liveMode: false);

        $result = $this->client->createOrder(['external_id' => '10001']);

        static::assertSame(['message' => 'Order created', 'reference' => 1000], $result);
        static::assertCount(1, $this->http->requests);

        $request = $this->http->requests[0];
        static::assertSame('POST', $request['method']);
        static::assertSame('https://dropday.test/api/v1/orders', $request['url']);
        static::assertSame('test-api-key', $request['headers']['api-key']);
        static::assertSame('42', $request['headers']['account-id']);
        static::assertSame('application/json', $request['headers']['accept']);
        static::assertSame(['external_id' => '10001', 'test' => true], $request['body']);
    }

    public function testCreateOrderOmitsTestFlagInLiveMode(): void
    {
        $this->configureDropday(liveMode: true);

        $this->client->createOrder(['external_id' => '10001']);

        static::assertArrayNotHasKey('test', $this->http->lastBody());
    }

    public function testSalesChannelSpecificCredentialsAreUsed(): void
    {
        $this->configureDropday();
        $salesChannelId = $this->dropdaySalesChannelId();
        $this->setDropdayConfig(['apiKey' => 'channel-key', 'accountId' => '7'], $salesChannelId);

        $this->client->createOrder(['external_id' => '10001'], $salesChannelId);

        static::assertSame('channel-key', $this->http->requests[0]['headers']['api-key']);
        static::assertSame('7', $this->http->requests[0]['headers']['account-id']);
    }

    public function testMissingCredentialsThrowWithoutCallingTheApi(): void
    {
        $this->setDropdayConfig(['apiKey' => '', 'accountId' => '']);

        try {
            $this->client->createOrder(['external_id' => '10001']);
            static::fail('Expected a DropdayApiException.');
        } catch (DropdayApiException $exception) {
            static::assertStringContainsString('not configured', $exception->getMessage());
        }

        static::assertSame([], $this->http->requests);
        static::assertFalse($this->client->isConfigured());
    }

    public function testValidationErrorThrowsWithStatus422AndTheErrors(): void
    {
        $this->configureDropday();
        $this->http->queue(422, ['message' => 'Errors', 'errors' => ['products.0.external_id' => ['The external id field is required.']]]);

        try {
            $this->client->createOrder(['external_id' => '10001']);
            static::fail('Expected a DropdayApiException.');
        } catch (DropdayApiException $exception) {
            static::assertSame(422, $exception->getCode());
            static::assertStringContainsString('products.0.external_id', $exception->getMessage());
        }

        static::assertTrue($this->logger->hasMessageContaining('Validation error', 'error'));
    }

    public function testServerErrorThrowsWithItsStatus(): void
    {
        $this->configureDropday();
        $this->http->queue(503, ['message' => 'Service unavailable']);

        try {
            $this->client->createOrder(['external_id' => '10001']);
            static::fail('Expected a DropdayApiException.');
        } catch (DropdayApiException $exception) {
            static::assertSame(503, $exception->getCode());
            static::assertStringContainsString('Service unavailable', $exception->getMessage());
        }
    }

    public function testTransportErrorThrows(): void
    {
        $this->configureDropday();
        $this->http->queueTransportError();

        $this->expectException(DropdayApiException::class);
        $this->expectExceptionMessage('Could not reach the Dropday API');

        $this->client->createOrder(['external_id' => '10001']);
    }

    public function testWebhookEndpoints(): void
    {
        $this->configureDropday();
        $this->http->queue(200, ['data' => [['id' => 3, 'url' => 'https://shop.test/hook']]]);
        $this->http->queue(201, ['data' => ['id' => 4, 'secret' => 'whsec_new']]);
        $this->http->queue(200, ['data' => ['id' => 4]]);
        $this->http->queue(200, ['message' => 'Webhook deleted']);
        $this->http->queue(404, ['message' => 'Webhook not found']);

        static::assertSame([['id' => 3, 'url' => 'https://shop.test/hook']], $this->client->listWebhooks());
        static::assertSame(['id' => 4, 'secret' => 'whsec_new'], $this->client->createWebhook(['name' => 'Shopware', 'url' => 'https://shop.test/hook', 'events' => ['supplier_order.shipped']]));
        $this->client->updateWebhook(4, ['events' => ['supplier_order.shipped']]);
        $this->client->deleteWebhook(4);
        $this->client->deleteWebhook(4); // 404: already gone

        static::assertSame(
            ['GET /webhooks', 'POST /webhooks', 'PATCH /webhooks/4', 'DELETE /webhooks/4', 'DELETE /webhooks/4'],
            array_map(static fn (array $request) => $request['method'] . ' ' . $request['path'], $this->http->requests)
        );
        static::assertSame(['supplier_order.shipped'], $this->http->requests[1]['body']['events']);
    }

    public function testDeletingAWebhookFailsOnOtherErrors(): void
    {
        $this->configureDropday();
        $this->http->queue(403, ['message' => 'Forbidden']);

        $this->expectException(DropdayApiException::class);
        $this->expectExceptionCode(403);

        $this->client->deleteWebhook(4);
    }

    public function testTestConnectionReportsSuccessAndFailure(): void
    {
        $this->configureDropday();
        $this->http->queue(200, ['data' => []]);
        $this->http->queue(401, ['message' => 'Unauthorized']);

        static::assertTrue($this->client->testConnection()['success']);

        $failed = $this->client->testConnection();
        static::assertFalse($failed['success']);
        static::assertStringContainsString('401', $failed['message']);
    }

    public function testTestConnectionWithoutCredentialsDoesNotCallTheApi(): void
    {
        $this->setDropdayConfig(['apiKey' => '', 'accountId' => '']);

        $result = $this->client->testConnection();

        static::assertFalse($result['success']);
        static::assertSame([], $this->http->requests);
    }
}
