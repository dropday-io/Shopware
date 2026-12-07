<?php declare(strict_types=1);

namespace Dropday\Shopware\Controller;

use Dropday\Shopware\Shipment\DropdayShipmentEntity;
use Dropday\Shopware\Webhook\WebhookInstaller;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Admin API for track and trace (routes in Resources/config/routes.php):
 *
 *   GET  /api/_action/dropday/webhook/status              webhook status per Dropday account
 *   POST /api/_action/dropday/webhook/install             install, {"recreate": true} replaces them
 *   GET  /api/_action/dropday/order/{orderId}/shipments   shipments Dropday reported for an order
 */
class WebhookAdminController extends AbstractController
{
    public function __construct(
        private readonly WebhookInstaller $installer,
        private readonly EntityRepository $shipmentRepository,
    ) {
    }

    public function status(): JsonResponse
    {
        return new JsonResponse(['accounts' => $this->installer->status()]);
    }

    public function install(Request $request): JsonResponse
    {
        $recreate = (bool) $request->request->get('recreate', false);

        return new JsonResponse(['accounts' => $this->installer->installAll($recreate)]);
    }

    public function shipments(string $orderId, Context $context): JsonResponse
    {
        if (!Uuid::isValid($orderId)) {
            return new JsonResponse(['errors' => [['status' => '400', 'detail' => 'Invalid order id.']]], 400);
        }

        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('orderId', $orderId));
        $criteria->addSorting(new FieldSorting('createdAt', FieldSorting::ASCENDING));

        $shipments = [];
        foreach ($this->shipmentRepository->search($criteria, $context)->getEntities() as $shipment) {
            /** @var DropdayShipmentEntity $shipment */
            $shipments[] = [
                'id' => $shipment->getId(),
                'supplierOrderId' => $shipment->getSupplierOrderId(),
                'supplierName' => $shipment->getSupplierName(),
                'trackingCode' => $shipment->getTrackingCode(),
                'trackingUrl' => $shipment->getTrackingUrl(),
                'carrierCode' => $shipment->getCarrierCode(),
                'carrierName' => $shipment->getCarrierName(),
                'quantity' => array_sum(array_map(static fn (array $item) => (int) $item['quantity'], $shipment->getItems() ?? [])),
                'shippedAt' => ($shipment->getShippedAt() ?? $shipment->getCreatedAt())?->format(\DATE_ATOM),
            ];
        }

        return new JsonResponse(['shipments' => $shipments]);
    }
}
