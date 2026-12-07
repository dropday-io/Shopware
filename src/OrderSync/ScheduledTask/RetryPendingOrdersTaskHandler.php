<?php declare(strict_types=1);

namespace Dropday\Shopware\OrderSync\ScheduledTask;

use Dropday\Shopware\OrderSync\OrderSyncService;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskHandler;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(handles: RetryPendingOrdersTask::class)]
class RetryPendingOrdersTaskHandler extends ScheduledTaskHandler
{
    public const BATCH_SIZE = 25;

    public function __construct(
        EntityRepository $scheduledTaskRepository,
        LoggerInterface $exceptionLogger,
        private readonly OrderSyncService $orderSync,
    ) {
        parent::__construct($scheduledTaskRepository, $exceptionLogger);
    }

    public function run(): void
    {
        $this->orderSync->processPending(self::BATCH_SIZE, Context::createDefaultContext());
    }
}
