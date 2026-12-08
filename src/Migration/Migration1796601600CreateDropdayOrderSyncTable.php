<?php declare(strict_types=1);

namespace Dropday\Shopware\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * One row per order handed to Dropday: its sync status (pending, sending, sent, failed), the
 * attempts so far, the last error and the Dropday reference.
 */
class Migration1796601600CreateDropdayOrderSyncTable extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1796601600;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `dropday_order_sync` (
                `id` BINARY(16) NOT NULL,
                `order_id` BINARY(16) NOT NULL,
                `order_version_id` BINARY(16) NOT NULL,
                `status` VARCHAR(16) NOT NULL,
                `attempts` INT UNSIGNED NOT NULL DEFAULT 0,
                `locked_until` DATETIME(3) NULL,
                `last_http_code` SMALLINT NULL,
                `last_error` LONGTEXT NULL,
                `dropday_reference` VARCHAR(64) NULL,
                `sent_at` DATETIME(3) NULL,
                `created_at` DATETIME(3) NOT NULL,
                `updated_at` DATETIME(3) NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq.dropday_order_sync.order` (`order_id`, `order_version_id`),
                KEY `idx.dropday_order_sync.status` (`status`, `locked_until`, `created_at`),
                CONSTRAINT `fk.dropday_order_sync.order_id` FOREIGN KEY (`order_id`, `order_version_id`)
                    REFERENCES `order` (`id`, `version_id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
