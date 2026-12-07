<?php declare(strict_types=1);

namespace Dropday\Shopware\OrderSync;

/**
 * Sync states of an order (stored in dropday_order_sync.status), plus the outcomes of one send
 * attempt.
 */
final class OrderSyncStatus
{
    /** Waiting to be sent (first time, or again after a temporary failure). */
    public const PENDING = 'pending';

    /** Claimed by a process that is sending it right now. */
    public const SENDING = 'sending';

    /** Dropday has the order. Final. */
    public const SENT = 'sent';

    /** Dropday refused the order, or it could not be built. Final until sent again by hand. */
    public const FAILED = 'failed';

    /** Outcome: a temporary failure (network, 408, 429, 5xx), the order stays pending. */
    public const OUTCOME_RETRY = 'retry';

    /** Outcome: another process is sending this order, or it is waiting for its next attempt. */
    public const OUTCOME_NOT_CLAIMED = 'not_claimed';

    private function __construct()
    {
    }
}
