<?php declare(strict_types=1);

namespace Dropday\Shopware\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * Shipments Dropday reported through its supplier_order.shipped webhook: one row per supplier
 * order, with its tracking code, tracking link, carrier and the order lines in it.
 */
class Migration1796601700CreateDropdayShipmentTable extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1796601700;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `dropday_shipment` (
                `id` BINARY(16) NOT NULL,
                `order_id` BINARY(16) NOT NULL,
                `order_version_id` BINARY(16) NOT NULL,
                `order_delivery_id` BINARY(16) NULL,
                `supplier_order_id` BIGINT UNSIGNED NOT NULL,
                `supplier_name` VARCHAR(255) NULL,
                `tracking_code` VARCHAR(255) NULL,
                `tracking_url` VARCHAR(2048) NULL,
                `carrier_code` VARCHAR(64) NULL,
                `carrier_name` VARCHAR(255) NULL,
                `items` JSON NULL,
                `shipped_at` DATETIME(3) NULL,
                `created_at` DATETIME(3) NOT NULL,
                `updated_at` DATETIME(3) NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq.dropday_shipment.supplier_order` (`order_id`, `order_version_id`, `supplier_order_id`),
                CONSTRAINT `json.dropday_shipment.items` CHECK (JSON_VALID(`items`)),
                CONSTRAINT `fk.dropday_shipment.order_id` FOREIGN KEY (`order_id`, `order_version_id`)
                    REFERENCES `order` (`id`, `version_id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
