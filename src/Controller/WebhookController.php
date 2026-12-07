<?php declare(strict_types=1);

namespace Dropday\Shopware\Controller;

use Dropday\Shopware\Shipment\ShipmentService;
use Dropday\Shopware\Webhook\WebhookInstaller;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Context;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Receives Dropday webhook deliveries: POST /api/dropday/webhook/{accountId} (no Admin API
 * login; deliveries are authenticated by their signature).
 *
 * Dropday signs the raw body with HMAC-SHA256 and the webhook's secret, in the
 * X-Dropday-Signature header (https://docs.dropday.io/webhooks/docs/). Any answer other than
 * 2xx makes Dropday retry the delivery (after 1, 5, 15 and 60 minutes).
 */
class WebhookController extends AbstractController
{
    public const SHIPPED_EVENT = 'supplier_order.shipped';

    public function __construct(
        private readonly WebhookInstaller $installer,
        private readonly ShipmentService $shipmentService,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function receive(string $accountId, Request $request, Context $context): JsonResponse
    {
        $body = (string) $request->getContent();
        $secret = $this->installer->secret($accountId);
        $signature = (string) $request->headers->get('X-Dropday-Signature', '');
        $signature = preg_replace('/^sha256=/i', '', trim($signature)) ?? '';

        if ($secret === null || $signature === '' || !hash_equals(hash_hmac('sha256', $body, $secret), strtolower($signature))) {
            return new JsonResponse(['message' => 'Invalid signature.'], 401);
        }

        $payload = json_decode($body, true);
        if (!\is_array($payload) || !isset($payload['event']) || !\is_string($payload['event'])) {
            return new JsonResponse(['message' => 'Invalid payload.'], 400);
        }

        if ($payload['event'] !== self::SHIPPED_EVENT) {
            return new JsonResponse(['message' => 'Event ignored.']);
        }

        try {
            $message = $this->shipmentService->addShipment(\is_array($payload['data'] ?? null) ? $payload['data'] : [], $accountId, $context);
        } catch (\Throwable $exception) {
            $this->logger->error('[dropday] Could not add the shipment: ' . $exception->getMessage(), ['exception' => $exception]);

            return new JsonResponse(['message' => 'The shipment could not be added.'], 500);
        }

        return new JsonResponse(['message' => $message]);
    }
}
