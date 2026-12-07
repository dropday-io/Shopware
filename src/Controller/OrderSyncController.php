<?php declare(strict_types=1);

namespace Dropday\Shopware\Controller;

use Dropday\Shopware\OrderSync\DropdayOrderSyncEntity;
use Dropday\Shopware\OrderSync\OrderSyncService;
use Dropday\Shopware\OrderSync\OrderSyncStatus;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Admin API for the Dropday card on the order page (routes in Resources/config/routes.php):
 *
 *   GET  /api/_action/dropday/order/{orderId}/sync   the order's Dropday status
 *   POST /api/_action/dropday/order/{orderId}/send   send it now, also when it was sent before
 */
class OrderSyncController extends AbstractController
{
    public const DROPDAY_ORDER_URL = 'https://dropday.io/dashboard/order/';

    public function __construct(
        private readonly OrderSyncService $orderSync,
        private readonly EntityRepository $orderRepository,
    ) {
    }

    public function status(string $orderId, Context $context): JsonResponse
    {
        if (($notFound = $this->assertOrderExists($orderId, $context)) !== null) {
            return $notFound;
        }

        return new JsonResponse($this->serialize($this->orderSync->getSync($orderId, $context)));
    }

    public function send(string $orderId, Context $context): JsonResponse
    {
        if (($notFound = $this->assertOrderExists($orderId, $context)) !== null) {
            return $notFound;
        }

        $outcome = $this->orderSync->resend($orderId, $context);

        return new JsonResponse(array_merge(
            $this->serialize($this->orderSync->getSync($orderId, $context)),
            ['outcome' => $outcome]
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function serialize(?DropdayOrderSyncEntity $sync): array
    {
        if ($sync === null) {
            return [
                'status' => 'never',
                'attempts' => 0,
                'reference' => null,
                'orderUrl' => null,
                'lastError' => null,
                'lastHttpCode' => null,
                'sentAt' => null,
                'nextAttemptAt' => null,
                'updatedAt' => null,
            ];
        }

        $reference = $sync->getDropdayReference();
        $isWaiting = $sync->getStatus() === OrderSyncStatus::PENDING;

        return [
            'status' => $sync->getStatus(),
            'attempts' => $sync->getAttempts(),
            'reference' => $reference,
            'orderUrl' => $reference !== null ? self::DROPDAY_ORDER_URL . rawurlencode($reference) : null,
            'lastError' => $sync->getLastError(),
            'lastHttpCode' => $sync->getLastHttpCode(),
            'sentAt' => $sync->getSentAt()?->format(\DATE_ATOM),
            'nextAttemptAt' => $isWaiting ? $sync->getLockedUntil()?->format(\DATE_ATOM) : null,
            'updatedAt' => ($sync->getUpdatedAt() ?? $sync->getCreatedAt())?->format(\DATE_ATOM),
        ];
    }

    private function assertOrderExists(string $orderId, Context $context): ?JsonResponse
    {
        if (!Uuid::isValid($orderId)) {
            return new JsonResponse(['errors' => [['status' => '400', 'detail' => 'Invalid order id.']]], 400);
        }

        $exists = $this->orderRepository->searchIds(new Criteria([$orderId]), $context)->getTotal() > 0;

        return $exists ? null : new JsonResponse(['errors' => [['status' => '404', 'detail' => 'Order not found.']]], 404);
    }
}
