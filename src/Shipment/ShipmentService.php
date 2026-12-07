<?php declare(strict_types=1);

namespace Dropday\Shopware\Shipment;

use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryDefinition;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineTransition\StateMachineTransitionActions;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\System\StateMachine\Transition;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Adds a shipment from Dropday's `supplier_order.shipped` webhook to the Shopware order:
 *
 * - the shipment is kept in dropday_shipment, one row per supplier order (an order split across
 *   suppliers gets one per supplier), with tracking code, tracking link, carrier and its lines;
 * - its tracking code is added to the order delivery;
 * - the delivery moves to "shipped" when every product of the order is in a shipment, and to
 *   "partially shipped" before that. Those state changes run Shopware's flows, which by default
 *   send the customer the shipping notification.
 *
 * Lines are matched by product id (the order lines' external_id), so lines of orders from other
 * sources in the same Dropday account never match.
 */
class ShipmentService
{
    public function __construct(
        private readonly EntityRepository $orderRepository,
        private readonly EntityRepository $orderDeliveryRepository,
        private readonly EntityRepository $shipmentRepository,
        private readonly StateMachineRegistry $stateMachineRegistry,
        private readonly SystemConfigService $systemConfigService,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param array<string, mixed> $data the `data` of a supplier_order.shipped event
     *
     * @return string what happened, for the webhook response
     */
    public function addShipment(array $data, string $accountId, Context $context): string
    {
        $dropdayOrder = \is_array($data['order'] ?? null) ? $data['order'] : [];
        $orderNumber = trim((string) ($dropdayOrder['external_id'] ?? ''));

        $order = $orderNumber !== '' ? $this->findOrder($orderNumber, $accountId, $context) : null;
        if ($order === null) {
            return 'Order not found.';
        }

        $items = $this->matchItems($order, \is_array($dropdayOrder['order_lines'] ?? null) ? $dropdayOrder['order_lines'] : []);
        if ($items === []) {
            return 'No products of this order found.';
        }

        $supplierOrderId = (int) ($data['supplier_order_id'] ?? 0);
        $carrier = \is_array($data['carrier'] ?? null) ? $data['carrier'] : [];
        $shipment = [
            'supplierName' => $this->text($data['supplier_name'] ?? null),
            'trackingCode' => $this->text($data['tracking_code'] ?? null),
            'trackingUrl' => $this->url($data['tracking_url'] ?? null),
            'carrierCode' => $this->text($carrier['code'] ?? null, 64),
            'carrierName' => $this->text($carrier['name'] ?? null),
            'items' => $items,
        ];

        $delivery = $order->getDeliveries()?->first();
        $existing = $this->findShipment($order->getId(), $supplierOrderId, $context);

        if ($existing !== null && $this->isUnchanged($existing, $shipment)) {
            return 'Shipment already added.';
        }

        $this->shipmentRepository->upsert([array_merge($shipment, [
            'id' => $existing?->getId() ?? Uuid::randomHex(),
            'orderId' => $order->getId(),
            'orderDeliveryId' => $delivery?->getId(),
            'supplierOrderId' => $supplierOrderId,
            'shippedAt' => $this->date($data['shipped_at'] ?? null),
        ])], $context);

        if ($delivery !== null) {
            $this->updateTrackingCodes($delivery, $existing?->getTrackingCode(), $shipment['trackingCode'], $context);
            $this->updateDeliveryState($order, $delivery, $context);
        }

        $this->logger->info(sprintf(
            '[dropday] Shipment of supplier order %d %s for order %s%s.',
            $supplierOrderId,
            $existing !== null ? 'updated' : 'added',
            $orderNumber,
            $shipment['trackingCode'] !== null ? ' (tracking code ' . $shipment['trackingCode'] . ')' : ''
        ));

        return $existing !== null ? 'Shipment updated.' : 'Shipment added.';
    }

    /**
     * The order with this order number. When several sales channels use the same number, the
     * one whose Dropday account sent the webhook.
     */
    private function findOrder(string $orderNumber, string $accountId, Context $context): ?OrderEntity
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('orderNumber', $orderNumber));
        $criteria->addAssociation('lineItems');
        $criteria->addAssociation('deliveries.stateMachineState');

        $orders = $this->orderRepository->search($criteria, $context)->getEntities();
        if ($orders->count() <= 1) {
            $order = $orders->first();

            return $order instanceof OrderEntity ? $order : null;
        }

        foreach ($orders as $order) {
            $orderAccount = (string) $this->systemConfigService->get('DropdayShopware.config.accountId', $order->getSalesChannelId());
            if ($orderAccount === $accountId) {
                return $order;
            }
        }

        return null;
    }

    /**
     * Matches the shipped Dropday lines to the order's product line items.
     *
     * @param array<mixed> $lines Dropday order_lines (external_id, reference, quantity)
     *
     * @return list<array{lineItemId: string, productId: string|null, quantity: int}>
     */
    private function matchItems(OrderEntity $order, array $lines): array
    {
        $lineItems = $order->getLineItems()?->filter(
            static fn (OrderLineItemEntity $lineItem) => $lineItem->getType() === LineItem::PRODUCT_LINE_ITEM_TYPE
        );
        if ($lineItems === null) {
            return [];
        }

        $items = [];
        foreach ($lines as $line) {
            if (!\is_array($line)) {
                continue;
            }

            $quantity = (int) ($line['quantity'] ?? 0);
            $externalId = strtolower(trim((string) ($line['external_id'] ?? '')));
            $reference = trim((string) ($line['reference'] ?? ''));
            if ($quantity <= 0) {
                continue;
            }

            foreach ($lineItems as $lineItem) {
                $productNumber = (string) (($lineItem->getPayload() ?? [])['productNumber'] ?? '');
                $matches = ($externalId !== '' && \in_array($externalId, [$lineItem->getProductId(), $lineItem->getReferencedId(), $lineItem->getId()], true))
                    || ($externalId === '' && $reference !== '' && $reference === $productNumber);

                if ($matches && !isset($items[$lineItem->getId()])) {
                    $items[$lineItem->getId()] = [
                        'lineItemId' => $lineItem->getId(),
                        'productId' => $lineItem->getProductId() ?? $lineItem->getReferencedId(),
                        'quantity' => min($quantity, $lineItem->getQuantity()),
                    ];

                    break;
                }
            }
        }

        return array_values($items);
    }

    private function findShipment(string $orderId, int $supplierOrderId, Context $context): ?DropdayShipmentEntity
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('orderId', $orderId));
        $criteria->addFilter(new EqualsFilter('supplierOrderId', $supplierOrderId));

        $shipment = $this->shipmentRepository->search($criteria, $context)->getEntities()->first();

        return $shipment instanceof DropdayShipmentEntity ? $shipment : null;
    }

    /**
     * @param array<string, mixed> $shipment
     */
    private function isUnchanged(DropdayShipmentEntity $existing, array $shipment): bool
    {
        return $existing->getTrackingCode() === $shipment['trackingCode']
            && $existing->getTrackingUrl() === $shipment['trackingUrl']
            && $existing->getCarrierCode() === $shipment['carrierCode']
            && $existing->getCarrierName() === $shipment['carrierName']
            && $existing->getItems() == $shipment['items'];
    }

    /**
     * Adds the shipment's tracking code to the delivery, replacing the code an earlier delivery
     * of the same shipment had.
     */
    private function updateTrackingCodes(OrderDeliveryEntity $delivery, ?string $previousCode, ?string $code, Context $context): void
    {
        $codes = $delivery->getTrackingCodes();
        if ($previousCode !== null && $previousCode !== $code) {
            $codes = array_values(array_filter($codes, static fn (string $existing) => $existing !== $previousCode));
        }
        if ($code !== null && !\in_array($code, $codes, true)) {
            $codes[] = $code;
        }

        if ($codes !== $delivery->getTrackingCodes()) {
            $this->orderDeliveryRepository->update([['id' => $delivery->getId(), 'trackingCodes' => $codes]], $context);
            $delivery->setTrackingCodes($codes);
        }
    }

    /**
     * "Shipped" when every product line is fully in a shipment, "partially shipped" otherwise,
     * when the delivery's current state allows it (e.g. not after it was cancelled).
     */
    private function updateDeliveryState(OrderEntity $order, OrderDeliveryEntity $delivery, Context $context): void
    {
        $action = $this->isFullyShipped($order, $context)
            ? StateMachineTransitionActions::ACTION_SHIP
            : StateMachineTransitionActions::ACTION_SHIP_PARTIALLY;

        $available = array_map(
            static fn ($transition) => $transition->getActionName(),
            $this->stateMachineRegistry->getAvailableTransitions(OrderDeliveryDefinition::ENTITY_NAME, $delivery->getId(), 'stateId', $context)
        );

        if (!\in_array($action, $available, true)) {
            return;
        }

        $this->stateMachineRegistry->transition(
            new Transition(OrderDeliveryDefinition::ENTITY_NAME, $delivery->getId(), $action, 'stateId'),
            $context
        );
    }

    private function isFullyShipped(OrderEntity $order, Context $context): bool
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('orderId', $order->getId()));

        $shipped = [];
        foreach ($this->shipmentRepository->search($criteria, $context)->getEntities() as $shipment) {
            foreach ($shipment->getItems() ?? [] as $item) {
                $shipped[$item['lineItemId']] = ($shipped[$item['lineItemId']] ?? 0) + (int) $item['quantity'];
            }
        }

        foreach ($order->getLineItems() ?? [] as $lineItem) {
            if ($lineItem->getType() === LineItem::PRODUCT_LINE_ITEM_TYPE && ($shipped[$lineItem->getId()] ?? 0) < $lineItem->getQuantity()) {
                return false;
            }
        }

        return true;
    }

    private function text(mixed $value, int $maxLength = 255): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }

        $text = trim(strip_tags((string) $value));

        return $text !== '' ? mb_substr($text, 0, $maxLength) : null;
    }

    /**
     * Only http(s) links are kept.
     */
    private function url(mixed $value): ?string
    {
        $url = \is_string($value) ? trim($value) : '';
        $scheme = strtolower((string) parse_url($url, \PHP_URL_SCHEME));

        return $url !== '' && \in_array($scheme, ['http', 'https'], true) && filter_var($url, \FILTER_VALIDATE_URL) !== false
            ? mb_substr($url, 0, 2048)
            : null;
    }

    private function date(mixed $value): ?string
    {
        if (!\is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
        } catch (\Exception) {
            return null;
        }
    }
}
