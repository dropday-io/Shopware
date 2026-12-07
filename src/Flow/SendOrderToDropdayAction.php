<?php declare(strict_types=1);

namespace Dropday\Shopware\Flow;

use Dropday\Shopware\OrderSync\OrderSyncService;
use Dropday\Shopware\OrderSync\OrderSyncStatus;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Flow\Dispatching\Action\FlowAction;
use Shopware\Core\Content\Flow\Dispatching\StorableFlow;
use Shopware\Core\Framework\Event\OrderAware;

/**
 * Custom Flow Builder action: "Send order to Dropday".
 *
 * Instead of a fixed config field listing which order statuses trigger the call, merchants
 * attach this action to any Flow Builder flow (e.g. "Order state changed to Done", "Order
 * transaction state changed to Paid", with optional conditions) via Settings > Shop > Flow
 * Builder.
 *
 * The order goes through the retry queue (OrderSyncService): an order that was already sent,
 * or that failed for good, is not sent again when another flow fires for it. When Dropday is
 * reachable, a few older orders that wait for a retry are sent right after it.
 */
class SendOrderToDropdayAction extends FlowAction
{
    public function __construct(
        private readonly OrderSyncService $orderSync,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getName(): string
    {
        return 'action.dropday.send.order';
    }

    public function requirements(): array
    {
        return [OrderAware::class];
    }

    public function handleFlow(StorableFlow $flow): void
    {
        if (!$flow->hasData(OrderAware::ORDER_ID)) {
            return;
        }

        $orderId = (string) $flow->getData(OrderAware::ORDER_ID);
        $context = $flow->getContext();

        if ($this->orderSync->isFinalized($orderId)) {
            $this->logger->info(sprintf('[dropday] Order %s was already handled by Dropday, not sending it again.', $orderId));

            return;
        }

        if (!$this->orderSync->enqueue($orderId)) {
            $this->logger->warning(sprintf('[dropday] Order %s could not be loaded, skipping.', $orderId));

            return;
        }

        $outcome = $this->orderSync->process($orderId, $context);

        if ($outcome === OrderSyncStatus::SENT) {
            $this->orderSync->processPending(OrderSyncService::BATCH_SIZE, $context, $orderId);
        }
    }
}
