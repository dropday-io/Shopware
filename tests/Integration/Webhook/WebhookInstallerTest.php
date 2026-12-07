<?php declare(strict_types=1);

namespace Dropday\Shopware\Tests\Integration\Webhook;

use Doctrine\DBAL\Connection;
use Dropday\Shopware\Api\DropdayApiClient;
use Dropday\Shopware\Tests\Integration\DropdayTestCase;
use Dropday\Shopware\Tests\Integration\Fixture\DropdayHttpRecorder;
use Dropday\Shopware\Tests\Integration\Fixture\RecordingLogger;
use Dropday\Shopware\Webhook\WebhookConfigSubscriber;
use Dropday\Shopware\Webhook\WebhookInstaller;
use Shopware\Core\System\SystemConfig\Event\SystemConfigChangedEvent;
use Shopware\Core\System\SystemConfig\SystemConfigService;

class WebhookInstallerTest extends DropdayTestCase
{
    private const URL = 'https://shop.test/api/dropday/webhook/42';

    private DropdayHttpRecorder $http;

    private RecordingLogger $logger;

    private WebhookInstaller $installer;

    protected function setUp(): void
    {
        $this->http = new DropdayHttpRecorder();
        $this->logger = new RecordingLogger();
        $this->installer = $this->createInstaller();
        $this->configureDropday();
        $this->setDropdayConfig(['webhookBaseUrl' => 'https://shop.test/']);
    }

    public function testInstallsTheWebhookAndKeepsItsSecret(): void
    {
        $this->http->queue(200, ['data' => []]);
        $this->http->queue(201, ['data' => ['id' => 7, 'secret' => 'whsec_7', 'url' => self::URL]]);

        $status = $this->installer->installAll();

        static::assertSame([['accountId' => '42', 'installed' => true, 'url' => self::URL, 'error' => null]], $status);
        static::assertSame('whsec_7', $this->installer->secret('42'));
        static::assertSame(['GET /webhooks', 'POST /webhooks'], $this->calls());

        $created = $this->http->requests[1]['body'];
        static::assertSame('Shopware', $created['name']);
        static::assertSame(self::URL, $created['url']);
        static::assertSame(['supplier_order.shipped'], $created['events']);
        static::assertStringContainsString('https://shop.test', $created['description']);
        static::assertSame('test-api-key', $this->http->requests[1]['headers']['api-key']);
    }

    public function testInstallingAgainUpdatesItsOwnWebhook(): void
    {
        $this->installWebhook(7, 'whsec_7');
        $this->http->queue(200, ['data' => [['id' => 7, 'url' => self::URL]]]);
        $this->http->queue(200, ['data' => ['id' => 7]]);

        $this->installer->installAll();

        static::assertSame(['PATCH /webhooks/7'], \array_slice($this->calls(), 3));
        static::assertSame(['events' => ['supplier_order.shipped'], 'active' => true], $this->http->requests[3]['body']);
        static::assertSame('whsec_7', $this->installer->secret('42'), 'The secret stays.');
    }

    public function testWebhookWithThisUrlButUnknownSecretIsReplaced(): void
    {
        $this->http->queue(200, ['data' => [['id' => 3, 'url' => self::URL], ['id' => 4, 'url' => 'https://other.shop/hook']]]);
        $this->http->queue(200, ['message' => 'Webhook deleted']);
        $this->http->queue(201, ['data' => ['id' => 8, 'secret' => 'whsec_8']]);

        $this->installer->installAll();

        static::assertSame(['GET /webhooks', 'DELETE /webhooks/3', 'POST /webhooks'], $this->calls(), 'Webhooks of other shops are left alone.');
        static::assertSame('whsec_8', $this->installer->secret('42'));
    }

    public function testRecreateReplacesTheWebhook(): void
    {
        $this->installWebhook(7, 'whsec_7');
        $this->http->queue(200, ['data' => [['id' => 7, 'url' => self::URL]]]);
        $this->http->queue(200, ['message' => 'Webhook deleted']);
        $this->http->queue(201, ['data' => ['id' => 9, 'secret' => 'whsec_9']]);

        $this->installer->installAll(recreate: true);

        static::assertSame(['GET /webhooks', 'DELETE /webhooks/7', 'POST /webhooks'], \array_slice($this->calls(), 2));
        static::assertSame('whsec_9', $this->installer->secret('42'));
    }

    public function testMovingTheShopRemovesTheWebhookOfTheOldUrl(): void
    {
        $this->installWebhook(7, 'whsec_7');
        $this->setDropdayConfig(['webhookBaseUrl' => 'https://new.shop.test']);
        $this->http->queue(200, ['message' => 'Webhook deleted']);
        $this->http->queue(200, ['data' => []]);
        $this->http->queue(201, ['data' => ['id' => 10, 'secret' => 'whsec_10']]);

        $status = $this->installer->installAll();

        static::assertSame(['DELETE /webhooks/7', 'GET /webhooks', 'POST /webhooks'], \array_slice($this->calls(), 2));
        static::assertSame('https://new.shop.test/api/dropday/webhook/42', $status[0]['url']);
        static::assertTrue($status[0]['installed']);
    }

    public function testFailureIsKeptAndShownInTheStatus(): void
    {
        $this->http->queue(401, ['message' => 'Unauthorized']);

        $status = $this->installer->installAll();

        static::assertFalse($status[0]['installed']);
        static::assertStringContainsString('Unauthorized', (string) $status[0]['error']);
        static::assertNull($this->installer->secret('42'));
        static::assertTrue($this->logger->hasMessageContaining('Webhook installation for account 42 failed', 'warning'));

        // A later successful installation clears the error.
        $this->http->queue(200, ['data' => []]);
        $this->http->queue(201, ['data' => ['id' => 7, 'secret' => 'whsec_7']]);
        static::assertNull($this->installer->installAll()[0]['error']);
    }

    public function testOneWebhookPerDropdayAccount(): void
    {
        $salesChannelId = $this->dropdaySalesChannelId();
        $this->setDropdayConfig(['accountId' => '77', 'apiKey' => 'channel-key'], $salesChannelId);
        for ($i = 0; $i < 2; ++$i) {
            $this->http->queue(200, ['data' => []]);
            $this->http->queue(201, ['data' => ['id' => 20 + $i, 'secret' => 'whsec_' . $i]]);
        }

        $status = $this->installer->installAll();

        static::assertSame(['42', '77'], array_column($status, 'accountId'));
        static::assertSame([true, true], array_column($status, 'installed'));
        $posts = $this->http->requestsTo('POST', '/webhooks');
        static::assertSame(['https://shop.test/api/dropday/webhook/42', 'https://shop.test/api/dropday/webhook/77'], array_map(static fn (array $request) => $request['body']['url'], $posts));
        static::assertSame(['test-api-key', 'channel-key'], array_map(static fn (array $request) => $request['headers']['api-key'], $posts));
    }

    public function testSalesChannelWithTheSameAccountSharesTheWebhook(): void
    {
        $this->setDropdayConfig(['apiKey' => 'another-key-same-account'], $this->dropdaySalesChannelId());

        static::assertSame(['42' => null], $this->installer->accounts());
    }

    public function testNoAccountWithoutCredentials(): void
    {
        $this->setDropdayConfig(['apiKey' => '']);

        static::assertSame([], $this->installer->installAll());
        static::assertSame([], $this->http->requests);
    }

    public function testShopUrlDefaultsToAppUrl(): void
    {
        $this->setDropdayConfig(['webhookBaseUrl' => '']);
        $appUrl = (string) \Shopware\Core\DevOps\Environment\EnvironmentHelper::getVariable('APP_URL', '');

        static::assertSame($appUrl !== '' ? rtrim($appUrl, '/') . '/api/dropday/webhook/42' : null, $this->installer->webhookUrl('42'));
    }

    public function testUninstallDeletesTheWebhooks(): void
    {
        $this->installWebhook(7, 'whsec_7');
        $this->http->queue(200, ['message' => 'Webhook deleted']);

        $this->installer->uninstallAll();

        static::assertSame('DELETE /webhooks/7', $this->calls()[2]);
        static::assertNull($this->installer->secret('42'));
        static::assertFalse($this->installer->status()[0]['installed']);
    }

    public function testChangingTheCredentialsInstallsTheWebhookOnceAtTheEnd(): void
    {
        $subscriber = new WebhookConfigSubscriber($this->installer, $this->logger);
        $subscriber->onConfigChanged(new SystemConfigChangedEvent('DropdayShopware.config.liveMode', true, null));
        static::assertFalse($subscriber->isPending(), 'Live mode does not affect the webhook.');

        $subscriber->onConfigChanged(new SystemConfigChangedEvent('DropdayShopware.config.apiKey', 'new', null));
        $subscriber->onConfigChanged(new SystemConfigChangedEvent('DropdayShopware.config.accountId', '42', null));
        static::assertTrue($subscriber->isPending());
        static::assertSame([], $this->http->requests, 'Nothing happens before the end of the request.');

        $this->http->queue(200, ['data' => []]);
        $this->http->queue(201, ['data' => ['id' => 7, 'secret' => 'whsec_7']]);
        $subscriber->installIfNeeded();
        $subscriber->installIfNeeded();

        static::assertSame(['GET /webhooks', 'POST /webhooks'], $this->calls());
        static::assertFalse($subscriber->isPending());
    }

    public function testSubscriberIsRegistered(): void
    {
        static::assertArrayHasKey(SystemConfigChangedEvent::class, WebhookConfigSubscriber::getSubscribedEvents());
        static::assertInstanceOf(WebhookConfigSubscriber::class, static::getContainer()->get(WebhookConfigSubscriber::class));
    }

    private function installWebhook(int $id, string $secret): void
    {
        $this->http->queue(200, ['data' => []]);
        $this->http->queue(201, ['data' => ['id' => $id, 'secret' => $secret]]);
        $this->installer->installAll();
    }

    /**
     * @return list<string>
     */
    private function calls(): array
    {
        return array_map(static fn (array $request) => $request['method'] . ' ' . $request['path'], $this->http->requests);
    }

    private function createInstaller(): WebhookInstaller
    {
        $container = static::getContainer();
        $systemConfig = $container->get(SystemConfigService::class);

        return new WebhookInstaller(
            new DropdayApiClient($this->http->client(), $systemConfig, $this->logger),
            $systemConfig,
            $container->get(Connection::class),
            $this->logger,
        );
    }
}
