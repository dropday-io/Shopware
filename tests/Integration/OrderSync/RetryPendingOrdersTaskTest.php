<?php declare(strict_types=1);

namespace Dropday\Shopware\Tests\Integration\OrderSync;

use Dropday\Shopware\OrderSync\OrderSyncStatus;
use Dropday\Shopware\OrderSync\ScheduledTask\RetryPendingOrdersTask;
use Dropday\Shopware\OrderSync\ScheduledTask\RetryPendingOrdersTaskHandler;
use Dropday\Shopware\Tests\Integration\DropdayTestCase;
use Dropday\Shopware\Tests\Integration\Fixture\DropdayHttpRecorder;
use Dropday\Shopware\Tests\Integration\Fixture\OrderSyncFixtureTrait;
use Dropday\Shopware\Tests\Integration\Fixture\RecordingLogger;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;

class RetryPendingOrdersTaskTest extends DropdayTestCase
{
    use OrderSyncFixtureTrait;

    public function testTaskRunsEveryFiveMinutes(): void
    {
        static::assertSame('dropday.retry_pending_orders', RetryPendingOrdersTask::getTaskName());
        static::assertSame(300, RetryPendingOrdersTask::getDefaultInterval());
        static::assertTrue(RetryPendingOrdersTask::shouldRescheduleOnFailure());
    }

    public function testTaskIsRegistered(): void
    {
        static::getContainer()->get('Shopware\Core\Framework\MessageQueue\ScheduledTask\Registry\TaskRegistry')->registerTasks();

        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('name', RetryPendingOrdersTask::getTaskName()));
        $task = static::getContainer()->get('scheduled_task.repository')->search($criteria, Context::createDefaultContext())->getEntities()->first();

        static::assertNotNull($task);
        static::assertSame(RetryPendingOrdersTask::class, $task->getScheduledTaskClass());
        static::assertInstanceOf(RetryPendingOrdersTaskHandler::class, static::getContainer()->get(RetryPendingOrdersTaskHandler::class));
    }

    public function testHandlerSendsDueOrders(): void
    {
        $this->configureDropday();
        $http = new DropdayHttpRecorder();
        $logger = new RecordingLogger();
        $sync = $this->createOrderSyncService($http, $logger);

        $orderId = $this->createDropdayOrder([['productId' => $this->createDropdayProduct()]], ['orderNumber' => 'TASK-1']);
        $sync->enqueue($orderId);
        $this->updateSyncRow($orderId, ['attempts' => 1, 'locked_until' => $this->utc('-1 minute')]);

        $handler = new RetryPendingOrdersTaskHandler(static::getContainer()->get('scheduled_task.repository'), $logger, $sync);
        $handler->run();

        static::assertSame('TASK-1', $http->requestsTo('POST', '/orders')[0]['body']['external_id'] ?? null);
        static::assertSame(OrderSyncStatus::SENT, $this->syncRow($orderId)['status']);
        static::assertSame(2, (int) $this->syncRow($orderId)['attempts']);
    }
}
