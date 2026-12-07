<?php declare(strict_types=1);

namespace Dropday\Shopware\Tests\Integration\Controller;

use Dropday\Shopware\Controller\OrderSyncController;
use Dropday\Shopware\OrderSync\OrderSyncStatus;
use Dropday\Shopware\Tests\Integration\DropdayTestCase;
use Dropday\Shopware\Tests\Integration\Fixture\DropdayHttpRecorder;
use Dropday\Shopware\Tests\Integration\Fixture\OrderSyncFixtureTrait;
use Dropday\Shopware\Tests\Integration\Fixture\RecordingLogger;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Test\TestCaseBase\AdminApiTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\JsonResponse;

class OrderSyncControllerTest extends DropdayTestCase
{
    use AdminApiTestBehaviour;
    use OrderSyncFixtureTrait;

    private DropdayHttpRecorder $http;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->http = new DropdayHttpRecorder();
        $this->logger = new RecordingLogger();
        $this->configureDropday();
    }

    public function testStatusOfAnOrderThatWasNeverSent(): void
    {
        $orderId = $this->createDropdayOrder([['productId' => $this->createDropdayProduct()]]);

        $data = $this->json($this->controller()->status($orderId, Context::createDefaultContext()));

        static::assertSame('never', $data['status']);
        static::assertSame(0, $data['attempts']);
        static::assertNull($data['reference']);
        static::assertNull($data['orderUrl']);
    }

    public function testSendingANeverSentOrder(): void
    {
        $orderId = $this->createDropdayOrder([['productId' => $this->createDropdayProduct()]], ['orderNumber' => 'BTN-1']);

        $data = $this->json($this->controller()->send($orderId, Context::createDefaultContext()));

        static::assertSame(OrderSyncStatus::SENT, $data['outcome']);
        static::assertSame('sent', $data['status']);
        static::assertSame(1, $data['attempts']);
        static::assertSame('1000', $data['reference']);
        static::assertSame('https://dropday.io/dashboard/order/1000', $data['orderUrl']);
        static::assertNotNull($data['sentAt']);
        static::assertSame('BTN-1', $this->http->requestsTo('POST', '/orders')[0]['body']['external_id']);
    }

    public function testResendingASentOrderSendsItAgain(): void
    {
        $orderId = $this->createDropdayOrder([['productId' => $this->createDropdayProduct()]]);
        $controller = $this->controller();
        $controller->send($orderId, Context::createDefaultContext());

        $data = $this->json($controller->send($orderId, Context::createDefaultContext()));

        static::assertSame('sent', $data['status']);
        static::assertSame('1001', $data['reference']);
        static::assertCount(2, $this->http->requestsTo('POST', '/orders'));
    }

    public function testResendingAFailedOrderResetsItsAttemptsAndError(): void
    {
        $orderId = $this->createDropdayOrder([['productId' => $this->createDropdayProduct()]]);
        $controller = $this->controller();
        $this->http->queue(422, ['message' => 'Errors', 'errors' => ['shipping_address.city' => ['Required']]]);
        $failed = $this->json($controller->send($orderId, Context::createDefaultContext()));
        static::assertSame('failed', $failed['status']);
        static::assertStringContainsString('shipping_address.city', (string) $failed['lastError']);
        static::assertSame(422, $failed['lastHttpCode']);

        $data = $this->json($controller->send($orderId, Context::createDefaultContext()));

        static::assertSame('sent', $data['status']);
        static::assertSame(1, $data['attempts']);
        static::assertNull($data['lastError']);
    }

    public function testResendingAPendingOrderSendsItBeforeItsRetryIsDue(): void
    {
        $orderId = $this->createDropdayOrder([['productId' => $this->createDropdayProduct()]]);
        $controller = $this->controller();
        $this->http->queue(503, ['message' => 'Down']);
        $pending = $this->json($controller->send($orderId, Context::createDefaultContext()));
        static::assertSame('pending', $pending['status']);
        static::assertNotNull($pending['nextAttemptAt']);

        $data = $this->json($controller->send($orderId, Context::createDefaultContext()));

        static::assertSame('sent', $data['status']);
        static::assertNull($data['nextAttemptAt']);
    }

    public function testAnOrderBeingSentRightNowIsNotSentTwice(): void
    {
        $orderId = $this->createDropdayOrder([['productId' => $this->createDropdayProduct()]]);
        $sync = $this->createOrderSyncService($this->http, $this->logger);
        $sync->enqueue($orderId);
        $this->updateSyncRow($orderId, ['status' => OrderSyncStatus::SENDING, 'locked_until' => $this->utc('+1 minute')]);

        $data = $this->json($this->controller()->send($orderId, Context::createDefaultContext()));

        static::assertSame(OrderSyncStatus::OUTCOME_NOT_CLAIMED, $data['outcome']);
        static::assertSame('sending', $data['status']);
        static::assertSame([], $this->http->requests);
    }

    public function testUnknownOrInvalidOrder(): void
    {
        static::assertSame(404, $this->controller()->status(Uuid::randomHex(), Context::createDefaultContext())->getStatusCode());
        static::assertSame(404, $this->controller()->send(Uuid::randomHex(), Context::createDefaultContext())->getStatusCode());
        static::assertSame(400, $this->controller()->status('not-a-uuid', Context::createDefaultContext())->getStatusCode());
    }

    public function testStatusRouteThroughTheAdminApi(): void
    {
        $orderId = $this->createDropdayOrder([['productId' => $this->createDropdayProduct()]]);
        $browser = $this->getBrowser();

        $browser->request('GET', '/api/_action/dropday/order/' . $orderId . '/sync');

        static::assertSame(200, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());
        static::assertSame('never', json_decode((string) $browser->getResponse()->getContent(), true)['status']);
    }

    public function testStatusRouteRequiresOrderReadPrivilege(): void
    {
        $orderId = $this->createDropdayOrder([['productId' => $this->createDropdayProduct()]]);
        $browser = $this->getBrowser(true, [], []);

        $browser->request('GET', '/api/_action/dropday/order/' . $orderId . '/sync');

        static::assertSame(403, $browser->getResponse()->getStatusCode());
    }

    public function testSendRouteRequiresOrderUpdatePrivilege(): void
    {
        $orderId = $this->createDropdayOrder([['productId' => $this->createDropdayProduct()]]);
        $browser = $this->getBrowser(true, [], ['order:read']);

        $browser->request('GET', '/api/_action/dropday/order/' . $orderId . '/sync');
        static::assertSame(200, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());

        $browser->request('POST', '/api/_action/dropday/order/' . $orderId . '/send');
        static::assertSame(403, $browser->getResponse()->getStatusCode());
        static::assertStringContainsString('order:update', (string) $browser->getResponse()->getContent());
    }

    public function testRoutesRequireAuthentication(): void
    {
        $browser = $this->getBrowser(false);

        $browser->request('GET', '/api/_action/dropday/order/' . Uuid::randomHex() . '/sync');

        static::assertSame(401, $browser->getResponse()->getStatusCode());
    }

    private function controller(): OrderSyncController
    {
        return new OrderSyncController(
            $this->createOrderSyncService($this->http, $this->logger),
            static::getContainer()->get('order.repository'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function json(JsonResponse $response): array
    {
        static::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }
}
