<?php declare(strict_types=1);

namespace Dropday\Shopware\OrderSync;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Dropday\Shopware\Api\DropdayApiClient;
use Dropday\Shopware\Api\DropdayApiException;
use Dropday\Shopware\Api\DropdayResponse;
use Dropday\Shopware\Service\OrderPayloadMapper;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Sends orders to Dropday through a retry queue (the dropday_order_sync table):
 *
 * - enqueue() adds an order once; an order that was sent or failed is never queued again, only
 *   resend() (the button on the order page) sends it again.
 * - process() claims the order with an atomic UPDATE (so two processes can't send it at the same
 *   time; a claim abandoned mid-send expires after LOCK_MINUTES), sends it and classifies the
 *   answer: sent (2xx, or Dropday already has it), retry (network error, 408, 429, 5xx) or
 *   failed (any other answer).
 * - processPending() retries due orders, oldest first, and stops as soon as Dropday looks
 *   unreachable. It runs from a scheduled task and after every successful send.
 *
 * Retries back off (5 minutes, doubling up to 6 hours) and give up after MAX_ATTEMPTS, so a
 * payload Dropday keeps rejecting with a 5xx doesn't retry forever.
 */
class OrderSyncService
{
    public const LOCK_MINUTES = 2;
    public const BATCH_SIZE = 5;
    public const MAX_ATTEMPTS = 25;
    public const FIRST_RETRY_MINUTES = 5;
    public const MAX_RETRY_MINUTES = 360;

    public function __construct(
        private readonly Connection $connection,
        private readonly EntityRepository $orderRepository,
        private readonly EntityRepository $orderSyncRepository,
        private readonly OrderPayloadMapper $payloadMapper,
        private readonly DropdayApiClient $apiClient,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Sorts an answer from Dropday into SENT, OUTCOME_RETRY or FAILED.
     */
    public static function classify(DropdayResponse $response): string
    {
        if ($response->isTransportError()) {
            return OrderSyncStatus::OUTCOME_RETRY;
        }

        if ($response->isSuccessful() || $response->isDuplicateOrder()) {
            return OrderSyncStatus::SENT;
        }

        $status = (int) $response->status;
        if ($status === 408 || $status === 429 || $status >= 500) {
            return OrderSyncStatus::OUTCOME_RETRY;
        }

        return OrderSyncStatus::FAILED;
    }

    /**
     * Minutes to wait before the next attempt after $attempts temporary failures.
     */
    public static function retryDelayMinutes(int $attempts): int
    {
        $exponent = max(0, min($attempts - 1, 10));

        return (int) min(self::FIRST_RETRY_MINUTES * (2 ** $exponent), self::MAX_RETRY_MINUTES);
    }

    /**
     * Adds the order to the queue. An order that is already queued, sent or failed is left as it
     * is: a sent or failed order is only sent again through resend().
     *
     * @return bool false when the order does not exist
     */
    public function enqueue(string $orderId): bool
    {
        $now = $this->now();

        try {
            $this->connection->executeStatement(
                'INSERT INTO `dropday_order_sync` (`id`, `order_id`, `order_version_id`, `status`, `attempts`, `created_at`)
                 VALUES (:id, :orderId, :versionId, :status, 0, :now)
                 ON DUPLICATE KEY UPDATE `id` = `id`',
                [
                    'id' => Uuid::randomBytes(),
                    'orderId' => Uuid::fromHexToBytes($orderId),
                    'versionId' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
                    'status' => OrderSyncStatus::PENDING,
                    'now' => $now->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                ]
            );
        } catch (ForeignKeyConstraintViolationException) {
            return false;
        }

        return true;
    }

    /**
     * Sends the order now, whatever its sync status and whatever the flows' conditions: the
     * "Send to Dropday (again)" button on the order page. Resets the attempts and the last error.
     *
     * @return string the outcome, see process(); OUTCOME_NOT_CLAIMED when the order is being sent
     *                by another process right now
     */
    public function resend(string $orderId, Context $context): string
    {
        $now = $this->now()->format(Defaults::STORAGE_DATE_TIME_FORMAT);

        if (!$this->enqueue($orderId)) {
            return OrderSyncStatus::FAILED;
        }

        $affected = $this->connection->executeStatement(
            'UPDATE `dropday_order_sync`
             SET `status` = :pending, `attempts` = 0, `last_error` = NULL, `last_http_code` = NULL,
                 `locked_until` = NULL, `updated_at` = :now
             WHERE `order_id` = :orderId AND `order_version_id` = :versionId
               AND NOT (`status` = :sending AND `locked_until` > :now)',
            [
                'pending' => OrderSyncStatus::PENDING,
                'sending' => OrderSyncStatus::SENDING,
                'now' => $now,
                'orderId' => Uuid::fromHexToBytes($orderId),
                'versionId' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            ]
        );

        if ((int) $affected === 0 && $this->fetchStatus($orderId) === OrderSyncStatus::SENDING) {
            return OrderSyncStatus::OUTCOME_NOT_CLAIMED;
        }

        return $this->process($orderId, $context);
    }

    /**
     * Whether the order is done: sent, or failed for good.
     */
    public function isFinalized(string $orderId): bool
    {
        return \in_array($this->fetchStatus($orderId), [OrderSyncStatus::SENT, OrderSyncStatus::FAILED], true);
    }

    /**
     * Claims, sends and classifies one queued order.
     *
     * @return string OrderSyncStatus::SENT, ::OUTCOME_RETRY, ::FAILED, or ::OUTCOME_NOT_CLAIMED when
     *                the order isn't queued, is being sent elsewhere or waits for its next attempt
     */
    public function process(string $orderId, Context $context): string
    {
        if (!$this->claim($orderId)) {
            return OrderSyncStatus::OUTCOME_NOT_CLAIMED;
        }

        $order = $this->loadOrder($orderId, $context);
        if ($order === null) {
            $this->finish($orderId, OrderSyncStatus::FAILED, null, 'Order not found.');
            $this->logger->error(sprintf('[dropday] Order %s could not be loaded, marked as failed.', $orderId));

            return OrderSyncStatus::FAILED;
        }

        $orderNumber = (string) $order->getOrderNumber();

        try {
            $payload = $this->payloadMapper->map($order, $context);
            $response = $this->apiClient->sendOrder($payload, $order->getSalesChannelId());
        } catch (DropdayApiException $exception) {
            $this->finish($orderId, OrderSyncStatus::FAILED, null, $exception->getMessage());
            $this->logger->error(sprintf('[dropday] Failed to send order %s to Dropday: %s', $orderNumber, $exception->getMessage()));

            return OrderSyncStatus::FAILED;
        } catch (\Throwable $exception) {
            $message = 'The order could not be prepared for Dropday: ' . $exception->getMessage();
            $this->finish($orderId, OrderSyncStatus::FAILED, null, $message);
            $this->logger->error(sprintf('[dropday] Failed to send order %s to Dropday: %s', $orderNumber, $message), ['exception' => $exception]);

            return OrderSyncStatus::FAILED;
        }

        $outcome = self::classify($response);

        if ($outcome === OrderSyncStatus::SENT) {
            $reference = $response->reference();
            $this->finish($orderId, OrderSyncStatus::SENT, $response->status, null, $reference);
            if ($reference !== null) {
                $this->storeReferenceOnOrder($order, $reference, $context);
            }

            $this->logger->info(sprintf(
                '[dropday] Order %s sent to Dropday: %s',
                $orderNumber,
                $response->isDuplicateOrder() ? 'it already existed at Dropday' : ($reference !== null ? 'reference ' . $reference : 'ok')
            ));

            return OrderSyncStatus::SENT;
        }

        if ($outcome === OrderSyncStatus::OUTCOME_RETRY) {
            $attempts = $this->fetchAttempts($orderId);

            if ($attempts >= self::MAX_ATTEMPTS) {
                $message = sprintf('Gave up after %d attempts. Last error: %s', $attempts, $response->errorMessage());
                $this->finish($orderId, OrderSyncStatus::FAILED, $response->status, $message);
                $this->logger->error(sprintf('[dropday] Failed to send order %s to Dropday: %s', $orderNumber, $message));

                return OrderSyncStatus::FAILED;
            }

            $delay = self::retryDelayMinutes($attempts);
            $this->finish(
                $orderId,
                OrderSyncStatus::PENDING,
                $response->status,
                $response->errorMessage(),
                null,
                $this->now()->modify(sprintf('+%d minutes', $delay))
            );
            $this->logger->warning(sprintf(
                '[dropday] Order %s could not be sent to Dropday (attempt %d), retrying in %d minutes: %s',
                $orderNumber,
                $attempts,
                $delay,
                $response->errorMessage()
            ));

            return OrderSyncStatus::OUTCOME_RETRY;
        }

        $this->finish($orderId, OrderSyncStatus::FAILED, $response->status, $response->errorMessage());
        $this->logger->error(sprintf('[dropday] Failed to send order %s to Dropday: %s', $orderNumber, $response->errorMessage()));

        return OrderSyncStatus::FAILED;
    }

    /**
     * Sends due pending orders (and orders whose claim expired), oldest first. Stops at the first
     * temporary failure: Dropday is probably unreachable, so the rest would only wait for timeouts.
     *
     * @return array<string, string> outcome per order id
     */
    public function processPending(int $limit, Context $context, ?string $exceptOrderId = null): array
    {
        $now = $this->now()->format(Defaults::STORAGE_DATE_TIME_FORMAT);

        $orderIds = $this->connection->fetchFirstColumn(
            'SELECT LOWER(HEX(`order_id`))
             FROM `dropday_order_sync`
             WHERE ((`status` = :pending AND (`locked_until` IS NULL OR `locked_until` <= :now))
                 OR (`status` = :sending AND `locked_until` <= :now))
               AND `order_id` != :except
             ORDER BY `created_at` ASC
             LIMIT ' . max(1, $limit),
            [
                'pending' => OrderSyncStatus::PENDING,
                'sending' => OrderSyncStatus::SENDING,
                'now' => $now,
                'except' => $exceptOrderId !== null ? Uuid::fromHexToBytes($exceptOrderId) : '',
            ]
        );

        $outcomes = [];
        foreach ($orderIds as $orderId) {
            $outcome = $this->process((string) $orderId, $context);
            $outcomes[(string) $orderId] = $outcome;

            if ($outcome === OrderSyncStatus::OUTCOME_RETRY) {
                break;
            }
        }

        return $outcomes;
    }

    public function getSync(string $orderId, Context $context): ?DropdayOrderSyncEntity
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('orderId', $orderId));
        $criteria->setLimit(1);

        $sync = $this->orderSyncRepository->search($criteria, $context)->getEntities()->first();

        return $sync instanceof DropdayOrderSyncEntity ? $sync : null;
    }

    /**
     * Atomically claims a due row for sending (and reclaims a row whose claim expired). Counts the
     * attempt.
     */
    private function claim(string $orderId): bool
    {
        $now = $this->now();

        $affected = $this->connection->executeStatement(
            'UPDATE `dropday_order_sync`
             SET `status` = :sending, `locked_until` = :lockedUntil, `attempts` = `attempts` + 1, `updated_at` = :now
             WHERE `order_id` = :orderId AND `order_version_id` = :versionId
               AND ((`status` = :pending AND (`locked_until` IS NULL OR `locked_until` <= :now))
                 OR (`status` = :sending AND `locked_until` <= :now))',
            [
                'sending' => OrderSyncStatus::SENDING,
                'pending' => OrderSyncStatus::PENDING,
                'lockedUntil' => $now->modify(sprintf('+%d minutes', self::LOCK_MINUTES))->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                'now' => $now->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                'orderId' => Uuid::fromHexToBytes($orderId),
                'versionId' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            ]
        );

        return (int) $affected === 1;
    }

    private function finish(
        string $orderId,
        string $status,
        ?int $httpCode,
        ?string $error,
        ?string $reference = null,
        ?\DateTimeImmutable $nextAttemptAt = null,
    ): void {
        $now = $this->now()->format(Defaults::STORAGE_DATE_TIME_FORMAT);

        $this->connection->executeStatement(
            'UPDATE `dropday_order_sync`
             SET `status` = :status,
                 `last_http_code` = :httpCode,
                 `last_error` = :error,
                 `locked_until` = :lockedUntil,
                 `dropday_reference` = COALESCE(:reference, `dropday_reference`),
                 `sent_at` = IF(:status = :sent, :now, `sent_at`),
                 `updated_at` = :now
             WHERE `order_id` = :orderId AND `order_version_id` = :versionId',
            [
                'status' => $status,
                'sent' => OrderSyncStatus::SENT,
                'httpCode' => $httpCode,
                'error' => $error !== null ? mb_substr($error, 0, 2000) : null,
                'lockedUntil' => $nextAttemptAt?->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                'reference' => $reference !== null ? mb_substr($reference, 0, 64) : null,
                'now' => $now,
                'orderId' => Uuid::fromHexToBytes($orderId),
                'versionId' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            ]
        );
    }

    private function fetchStatus(string $orderId): ?string
    {
        $status = $this->connection->fetchOne(
            'SELECT `status` FROM `dropday_order_sync` WHERE `order_id` = :orderId AND `order_version_id` = :versionId',
            ['orderId' => Uuid::fromHexToBytes($orderId), 'versionId' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)]
        );

        return \is_string($status) ? $status : null;
    }

    private function fetchAttempts(string $orderId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT `attempts` FROM `dropday_order_sync` WHERE `order_id` = :orderId AND `order_version_id` = :versionId',
            ['orderId' => Uuid::fromHexToBytes($orderId), 'versionId' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)]
        );
    }

    private function loadOrder(string $orderId, Context $context): ?OrderEntity
    {
        $criteria = new Criteria([$orderId]);
        $criteria->addAssociation('lineItems');
        $criteria->addAssociation('orderCustomer');
        $criteria->addAssociation('salesChannel');
        $criteria->addAssociation('deliveries.shippingMethod');
        $criteria->addAssociation('deliveries.shippingOrderAddress.country');
        $criteria->addAssociation('deliveries.shippingOrderAddress.countryState');

        $order = $this->orderRepository->search($criteria, $context)->getEntities()->first();

        return $order instanceof OrderEntity ? $order : null;
    }

    /**
     * Keeps the reference in the order's "Dropday reference" custom field too, as before the
     * queue existed.
     */
    private function storeReferenceOnOrder(OrderEntity $order, string $reference, Context $context): void
    {
        $this->orderRepository->update([[
            'id' => $order->getId(),
            'customFields' => array_merge($order->getCustomFields() ?? [], [
                'dropday_reference' => $reference,
            ]),
        ]], $context);
    }

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
