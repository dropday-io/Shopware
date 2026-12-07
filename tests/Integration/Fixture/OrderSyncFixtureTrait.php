<?php declare(strict_types=1);

namespace Dropday\Shopware\Tests\Integration\Fixture;

use Doctrine\DBAL\Connection;
use Dropday\Shopware\Api\DropdayApiClient;
use Dropday\Shopware\OrderSync\OrderSyncService;
use Dropday\Shopware\Service\OrderPayloadMapper;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Builds an OrderSyncService that talks to a DropdayHttpRecorder, and reads or changes queue
 * rows directly.
 */
trait OrderSyncFixtureTrait
{
    protected function createOrderSyncService(DropdayHttpRecorder $http, RecordingLogger $logger): OrderSyncService
    {
        $container = static::getContainer();

        return new OrderSyncService(
            $container->get(Connection::class),
            $container->get('order.repository'),
            $container->get('dropday_order_sync.repository'),
            $container->get(OrderPayloadMapper::class),
            new DropdayApiClient($http->client(), $container->get(SystemConfigService::class), $logger),
            $logger,
        );
    }

    /**
     * @return array<string, mixed>|null the queue row, with hex order id
     */
    protected function syncRow(string $orderId): ?array
    {
        $row = static::getContainer()->get(Connection::class)->fetchAssociative(
            'SELECT `status`, `attempts`, `locked_until`, `last_http_code`, `last_error`, `dropday_reference`, `sent_at`, `created_at`
             FROM `dropday_order_sync` WHERE `order_id` = :id AND `order_version_id` = :version',
            ['id' => Uuid::fromHexToBytes($orderId), 'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)]
        );

        return $row === false ? null : $row;
    }

    /**
     * @param array<string, mixed> $values column => value
     */
    protected function updateSyncRow(string $orderId, array $values): void
    {
        static::getContainer()->get(Connection::class)->update(
            'dropday_order_sync',
            $values,
            ['order_id' => Uuid::fromHexToBytes($orderId)]
        );
    }

    protected function utc(string $modify = 'now'): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify($modify)->format(Defaults::STORAGE_DATE_TIME_FORMAT);
    }
}
