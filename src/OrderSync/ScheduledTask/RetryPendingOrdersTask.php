<?php declare(strict_types=1);

namespace Dropday\Shopware\OrderSync\ScheduledTask;

use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;

/**
 * Every 5 minutes, sends orders that wait for a retry because Dropday couldn't be reached.
 */
class RetryPendingOrdersTask extends ScheduledTask
{
    public static function getTaskName(): string
    {
        return 'dropday.retry_pending_orders';
    }

    public static function getDefaultInterval(): int
    {
        return 300;
    }

    public static function shouldRescheduleOnFailure(): bool
    {
        return true;
    }
}
