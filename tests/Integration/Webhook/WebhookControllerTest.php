<?php declare(strict_types=1);

namespace Dropday\Shopware\Tests\Integration\Webhook;

use Doctrine\DBAL\Connection;
use Dropday\Shopware\Tests\Integration\DropdayTestCase;
use Dropday\Shopware\Webhook\WebhookInstaller;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryStates;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Test\TestCaseBase\AdminApiTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Webhook deliveries through the real route (POST /api/dropday/webhook/{accountId}, no login).
 */
class WebhookControllerTest extends DropdayTestCase
{
    use AdminApiTestBehaviour;

    private const ACCOUNT = '42';
    private const SECRET = 'whsec_test_secret';

    protected function setUp(): void
    {
        $this->configureDropday();
        static::getContainer()->get(SystemConfigService::class)->set(WebhookInstaller::WEBHOOKS_KEY, [
            self::ACCOUNT => ['id' => 7, 'secret' => self::SECRET, 'url' => 'https://shop.test/api/dropday/webhook/42', 'accountId' => self::ACCOUNT, 'salesChannelId' => null],
        ]);
    }

    public function testDeliveryWithoutValidSignatureIsRefused(): void
    {
        $body = json_encode(['event' => 'supplier_order.shipped', 'data' => []], \JSON_THROW_ON_ERROR);

        static::assertSame(401, $this->deliver($body, 'not-the-signature')['status']);
        static::assertSame(401, $this->deliver($body, null)['status']);
        static::assertSame(401, $this->deliver($body, hash_hmac('sha256', $body, 'wrong-secret'))['status']);
        static::assertSame(401, $this->deliver($body, hash_hmac('sha256', $body, self::SECRET), 'unknown-account')['status']);
    }

    public function testSignatureMayCarryAPrefix(): void
    {
        $body = json_encode(['event' => 'products.updated', 'data' => []], \JSON_THROW_ON_ERROR);

        static::assertSame(200, $this->deliver($body, 'sha256=' . hash_hmac('sha256', $body, self::SECRET))['status']);
    }

    public function testInvalidPayloadAndOtherEvents(): void
    {
        static::assertSame(400, $this->deliverSigned('not json')['status']);
        static::assertSame(400, $this->deliverSigned('{"data": {}}')['status']);

        $ignored = $this->deliverSigned(json_encode(['event' => 'supplier_order.opened', 'data' => []], \JSON_THROW_ON_ERROR));
        static::assertSame(200, $ignored['status']);
        static::assertSame('Event ignored.', $ignored['body']['message']);
    }

    public function testShipmentOfTheWholeOrderShipsTheDelivery(): void
    {
        $productId = $this->createDropdayProduct();
        $orderId = $this->createDropdayOrder([['productId' => $productId, 'quantity' => 2]], ['orderNumber' => 'TT-1']);

        $result = $this->deliverShipment('TT-1', 501, [['external_id' => $productId, 'quantity' => 2]], 'JVGL0001', 'https://track.example/JVGL0001');

        static::assertSame(200, $result['status'], json_encode($result['body']));
        static::assertSame('Shipment added.', $result['body']['message']);

        $delivery = $this->delivery($orderId);
        static::assertSame(['JVGL0001'], $delivery['trackingCodes']);
        static::assertSame(OrderDeliveryStates::STATE_SHIPPED, $delivery['state']);

        $shipment = $this->shipments($orderId)[0];
        static::assertSame(501, $shipment['supplierOrderId']);
        static::assertSame('JVGL0001', $shipment['trackingCode']);
        static::assertSame('https://track.example/JVGL0001', $shipment['trackingUrl']);
        static::assertSame('dhl', $shipment['carrierCode']);
        static::assertSame('DHL', $shipment['carrierName']);
        static::assertSame('Supplier BV', $shipment['supplierName']);
        static::assertSame(2, $shipment['quantity']);
    }

    public function testOrderSplitAcrossSuppliersIsShippedPartiallyThenFully(): void
    {
        $chair = $this->createDropdayProduct();
        $table = $this->createDropdayProduct();
        $orderId = $this->createDropdayOrder([['productId' => $chair], ['productId' => $table]], ['orderNumber' => 'TT-2']);

        $this->deliverShipment('TT-2', 601, [['external_id' => $chair, 'quantity' => 1]], 'CHAIR-1');
        $delivery = $this->delivery($orderId);
        static::assertSame(OrderDeliveryStates::STATE_PARTIALLY_SHIPPED, $delivery['state']);
        static::assertSame(['CHAIR-1'], $delivery['trackingCodes']);

        $this->deliverShipment('TT-2', 602, [['external_id' => $table, 'quantity' => 1]], 'TABLE-1');
        $delivery = $this->delivery($orderId);
        static::assertSame(OrderDeliveryStates::STATE_SHIPPED, $delivery['state']);
        static::assertSame(['CHAIR-1', 'TABLE-1'], $delivery['trackingCodes']);
        static::assertCount(2, $this->shipments($orderId));
    }

    public function testRepeatedDeliveryIsAddedOnceAndANewTrackingCodeReplacesTheOld(): void
    {
        $productId = $this->createDropdayProduct();
        $orderId = $this->createDropdayOrder([['productId' => $productId]], ['orderNumber' => 'TT-3']);

        $this->deliverShipment('TT-3', 701, [['external_id' => $productId, 'quantity' => 1]], 'OLD-CODE');
        $again = $this->deliverShipment('TT-3', 701, [['external_id' => $productId, 'quantity' => 1]], 'OLD-CODE');
        static::assertSame('Shipment already added.', $again['body']['message']);

        $updated = $this->deliverShipment('TT-3', 701, [['external_id' => $productId, 'quantity' => 1]], 'NEW-CODE');
        static::assertSame('Shipment updated.', $updated['body']['message']);
        static::assertSame(['NEW-CODE'], $this->delivery($orderId)['trackingCodes']);
        static::assertCount(1, $this->shipments($orderId));
    }

    public function testShipmentWithoutTrackingCodeStillShipsTheDelivery(): void
    {
        $productId = $this->createDropdayProduct();
        $orderId = $this->createDropdayOrder([['productId' => $productId]], ['orderNumber' => 'TT-4']);

        $this->deliverShipment('TT-4', 801, [['external_id' => $productId, 'quantity' => 1]], null, null, null);

        $delivery = $this->delivery($orderId);
        static::assertSame([], $delivery['trackingCodes']);
        static::assertSame(OrderDeliveryStates::STATE_SHIPPED, $delivery['state']);
    }

    public function testCancelledDeliveryKeepsItsState(): void
    {
        $productId = $this->createDropdayProduct();
        $orderId = $this->createDropdayOrder([['productId' => $productId]], ['orderNumber' => 'TT-5']);
        $deliveryId = (string) static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT LOWER(HEX(id)) FROM order_delivery WHERE order_id = :id',
            ['id' => Uuid::fromHexToBytes($orderId)]
        );
        static::getContainer()->get('order_delivery.repository')->update([[
            'id' => $deliveryId,
            'stateId' => $this->dropdayStateId(OrderDeliveryStates::STATE_MACHINE, OrderDeliveryStates::STATE_CANCELLED),
        ]], Context::createDefaultContext());

        $result = $this->deliverShipment('TT-5', 901, [['external_id' => $productId, 'quantity' => 1]], 'LATE-1');

        static::assertSame('Shipment added.', $result['body']['message']);
        static::assertSame(OrderDeliveryStates::STATE_CANCELLED, $this->delivery($orderId)['state']);
        static::assertSame(['LATE-1'], $this->delivery($orderId)['trackingCodes']);
    }

    public function testUnknownOrderOrProducts(): void
    {
        $productId = $this->createDropdayProduct();
        $this->createDropdayOrder([['productId' => $productId]], ['orderNumber' => 'TT-6']);

        static::assertSame('Order not found.', $this->deliverShipment('NO-SUCH-ORDER', 1, [['external_id' => $productId, 'quantity' => 1]], 'X')['body']['message']);
        static::assertSame('No products of this order found.', $this->deliverShipment('TT-6', 1, [['external_id' => Uuid::randomHex(), 'quantity' => 1]], 'X')['body']['message']);
    }

    public function testUnsafeTrackingLinkIsDropped(): void
    {
        $productId = $this->createDropdayProduct();
        $orderId = $this->createDropdayOrder([['productId' => $productId]], ['orderNumber' => 'TT-7']);

        $this->deliverShipment('TT-7', 1001, [['external_id' => $productId, 'quantity' => 1]], '<b>CODE</b>', 'javascript:alert(1)');

        $shipment = $this->shipments($orderId)[0];
        static::assertNull($shipment['trackingUrl']);
        static::assertSame('CODE', $shipment['trackingCode']);
    }

    public function testAdminRoutesRequirePrivileges(): void
    {
        $orderId = $this->createDropdayOrder([['productId' => $this->createDropdayProduct()]]);
        $browser = $this->getBrowser(true, [], ['order:read']);

        $browser->request('GET', '/api/_action/dropday/order/' . $orderId . '/shipments');
        static::assertSame(200, $browser->getResponse()->getStatusCode());

        $browser->request('GET', '/api/_action/dropday/webhook/status');
        static::assertSame(403, $browser->getResponse()->getStatusCode());

        $browser->request('POST', '/api/_action/dropday/webhook/install');
        static::assertSame(403, $browser->getResponse()->getStatusCode());
    }

    /**
     * @param list<array<string, mixed>> $lines
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    private function deliverShipment(string $orderNumber, int $supplierOrderId, array $lines, ?string $trackingCode, ?string $trackingUrl = null, ?array $carrier = ['code' => 'dhl', 'name' => 'DHL']): array
    {
        return $this->deliverSigned(json_encode([
            'id' => Uuid::randomHex(),
            'event' => 'supplier_order.shipped',
            'created_at' => '2026-12-07T10:00:00Z',
            'data' => [
                'supplier_order_id' => $supplierOrderId,
                'supplier_id' => 3,
                'supplier_name' => 'Supplier BV',
                'shipped_at' => '2026-12-07T09:58:00Z',
                'tracking_code' => $trackingCode,
                'tracking_url' => $trackingUrl,
                'carrier' => $carrier,
                'order' => ['external_id' => $orderNumber, 'order_lines' => $lines],
            ],
        ], \JSON_THROW_ON_ERROR));
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    private function deliverSigned(string $body, string $accountId = self::ACCOUNT): array
    {
        return $this->deliver($body, hash_hmac('sha256', $body, self::SECRET), $accountId);
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    private function deliver(string $body, ?string $signature, string $accountId = self::ACCOUNT): array
    {
        // A fresh client without Admin API login, like Dropday's delivery.
        $browser = $this->createClient(null, false, false);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_DROPDAY_EVENT' => 'supplier_order.shipped'];
        if ($signature !== null) {
            $server['HTTP_X_DROPDAY_SIGNATURE'] = $signature;
        }

        $browser->request('POST', '/api/dropday/webhook/' . $accountId, [], [], $server, $body);
        $response = $browser->getResponse();

        return [
            'status' => $response->getStatusCode(),
            'body' => json_decode((string) $response->getContent(), true) ?? [],
        ];
    }

    /**
     * @return array{trackingCodes: list<string>, state: string}
     */
    private function delivery(string $orderId): array
    {
        $criteria = (new Criteria())->addAssociation('stateMachineState');
        $criteria->addFilter(new \Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter('orderId', $orderId));
        $delivery = static::getContainer()->get('order_delivery.repository')->search($criteria, Context::createDefaultContext())->getEntities()->first();

        return [
            'trackingCodes' => $delivery->getTrackingCodes(),
            'state' => $delivery->getStateMachineState()->getTechnicalName(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function shipments(string $orderId): array
    {
        $browser = $this->createClient();
        $browser->request('GET', '/api/_action/dropday/order/' . $orderId . '/shipments');

        return json_decode((string) $browser->getResponse()->getContent(), true)['shipments'] ?? [];
    }
}
