<?php declare(strict_types=1);

use Dropday\Shopware\Controller\OrderSyncController;
use Dropday\Shopware\Controller\TestConnectionController;
use Dropday\Shopware\Controller\WebhookAdminController;
use Dropday\Shopware\Controller\WebhookController;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/*
 * Route definitions in PHP: Shopware 6.8 no longer loads XML routes (with the v6.8.0.0 feature
 * flag, 6.7 already refuses them), and 6.5-6.7 load routes.php as well.
 */
return static function (RoutingConfigurator $routes): void {
    $routes->add('api.action.dropday.test.connection', '/api/_action/dropday/test-connection')
        ->controller(TestConnectionController::class . '::testConnection')
        ->methods(['POST'])
        ->defaults(['_routeScope' => ['api']]);

    // The Dropday card on the order page
    $routes->add('api.action.dropday.order.sync', '/api/_action/dropday/order/{orderId}/sync')
        ->controller(OrderSyncController::class . '::status')
        ->methods(['GET'])
        ->defaults(['_routeScope' => ['api'], '_acl' => ['order:read']]);

    $routes->add('api.action.dropday.order.send', '/api/_action/dropday/order/{orderId}/send')
        ->controller(OrderSyncController::class . '::send')
        ->methods(['POST'])
        ->defaults(['_routeScope' => ['api'], '_acl' => ['order:update']]);

    // Track and trace. Called by Dropday: authenticated by the delivery's signature, not by an
    // Admin API login.
    $routes->add('api.dropday.webhook.receive', '/api/dropday/webhook/{accountId}')
        ->controller(WebhookController::class . '::receive')
        ->methods(['POST'])
        ->defaults(['_routeScope' => ['api'], 'auth_required' => false]);

    $routes->add('api.action.dropday.webhook.status', '/api/_action/dropday/webhook/status')
        ->controller(WebhookAdminController::class . '::status')
        ->methods(['GET'])
        ->defaults(['_routeScope' => ['api'], '_acl' => ['system_config:read']]);

    $routes->add('api.action.dropday.webhook.install', '/api/_action/dropday/webhook/install')
        ->controller(WebhookAdminController::class . '::install')
        ->methods(['POST'])
        ->defaults(['_routeScope' => ['api'], '_acl' => ['system_config:update']]);

    $routes->add('api.action.dropday.order.shipments', '/api/_action/dropday/order/{orderId}/shipments')
        ->controller(WebhookAdminController::class . '::shipments')
        ->methods(['GET'])
        ->defaults(['_routeScope' => ['api'], '_acl' => ['order:read']]);
};
