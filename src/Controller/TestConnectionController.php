<?php declare(strict_types=1);

namespace Dropday\Shopware\Controller;

use Dropday\Shopware\Api\DropdayApiClient;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Route registration lives in Resources/config/routes.xml (explicit XML route, incl.
 * "_routeScope: [api]") rather than PHP attributes, so it does not depend on the
 * attribute-vs-annotation route loader picking up #[Route]/#[RouteScope] correctly.
 */
class TestConnectionController extends AbstractController
{
    public function __construct(
        private readonly DropdayApiClient $apiClient,
    ) {
    }

    public function testConnection(Request $request): JsonResponse
    {
        $salesChannelId = $request->request->get('salesChannelId');
        $salesChannelId = is_string($salesChannelId) && $salesChannelId !== '' ? $salesChannelId : null;

        $result = $this->apiClient->testConnection($salesChannelId);

        return new JsonResponse($result, $result['success'] ? 200 : 422);
    }
}
