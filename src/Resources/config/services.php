<?php declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Dropday\Shopware\Api\DropdayApiClient;
use Dropday\Shopware\Command\TestConnectionCommand;
use Dropday\Shopware\Command\WebhookInstallCommand;
use Dropday\Shopware\Controller\OrderSyncController;
use Dropday\Shopware\Controller\TestConnectionController;
use Dropday\Shopware\Controller\WebhookAdminController;
use Dropday\Shopware\Controller\WebhookController;
use Dropday\Shopware\Flow\SendOrderToDropdayAction;
use Dropday\Shopware\OrderSync\DropdayOrderSyncDefinition;
use Dropday\Shopware\OrderSync\OrderSyncService;
use Dropday\Shopware\OrderSync\ScheduledTask\RetryPendingOrdersTask;
use Dropday\Shopware\OrderSync\ScheduledTask\RetryPendingOrdersTaskHandler;
use Dropday\Shopware\Service\OrderPayloadMapper;
use Dropday\Shopware\Shipment\DropdayShipmentDefinition;
use Dropday\Shopware\Shipment\ShipmentService;
use Dropday\Shopware\Webhook\WebhookConfigSubscriber;
use Dropday\Shopware\Webhook\WebhookInstaller;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/*
 * Service definitions in PHP: Shopware 6.8 no longer loads XML service definitions (with the
 * v6.8.0.0 feature flag, 6.7 already refuses them), and 6.5-6.7 load services.php as well.
 */
return static function (ContainerConfigurator $configurator): void {
    $services = $configurator->services()
        ->defaults()
            ->autowire()
            ->autoconfigure()
            ->public();

    // Dropday API
    $services->set(DropdayApiClient::class)
        ->args([service(HttpClientInterface::class), service(SystemConfigService::class)]);

    $services->set(OrderPayloadMapper::class)
        ->args([service('product.repository'), service(SystemConfigService::class)]);

    // Sending orders: retry queue and Flow Builder action
    $services->set(DropdayOrderSyncDefinition::class)
        ->tag('shopware.entity.definition', ['entity' => 'dropday_order_sync']);

    $services->set(OrderSyncService::class)
        ->args([
            service(Connection::class),
            service('order.repository'),
            service('dropday_order_sync.repository'),
            service(OrderPayloadMapper::class),
            service(DropdayApiClient::class),
            service('logger'),
        ]);

    $services->set(SendOrderToDropdayAction::class)
        ->args([service(OrderSyncService::class), service('logger')])
        ->tag('flow.action', ['key' => 'action.dropday.send.order']);

    $services->set(OrderSyncController::class)
        ->args([service(OrderSyncService::class), service('order.repository')])
        ->tag('controller.service_arguments');

    $services->set(RetryPendingOrdersTask::class)
        ->tag('shopware.scheduled.task');

    // Registered as message handler through its #[AsMessageHandler] attribute.
    $services->set(RetryPendingOrdersTaskHandler::class)
        ->args([service('scheduled_task.repository'), service('logger'), service(OrderSyncService::class)]);

    // Test connection
    $services->set(TestConnectionCommand::class)
        ->args([service(DropdayApiClient::class), service('sales_channel.repository')])
        ->tag('console.command');

    $services->set(TestConnectionController::class)
        ->args([service(DropdayApiClient::class)])
        ->tag('controller.service_arguments');

    // Track and trace
    $services->set(DropdayShipmentDefinition::class)
        ->tag('shopware.entity.definition', ['entity' => 'dropday_shipment']);

    $services->set(ShipmentService::class)
        ->args([
            service('order.repository'),
            service('order_delivery.repository'),
            service('dropday_shipment.repository'),
            service(StateMachineRegistry::class),
            service(SystemConfigService::class),
            service('logger'),
        ]);

    $services->set(WebhookInstaller::class)
        ->args([
            service(DropdayApiClient::class),
            service(SystemConfigService::class),
            service(Connection::class),
            service('logger'),
        ]);

    $services->set(WebhookConfigSubscriber::class)
        ->args([service(WebhookInstaller::class), service('logger')])
        ->tag('kernel.event_subscriber');

    $services->set(WebhookController::class)
        ->args([service(WebhookInstaller::class), service(ShipmentService::class), service('logger')])
        ->tag('controller.service_arguments');

    $services->set(WebhookAdminController::class)
        ->args([service(WebhookInstaller::class), service('dropday_shipment.repository')])
        ->tag('controller.service_arguments');

    $services->set(WebhookInstallCommand::class)
        ->args([service(WebhookInstaller::class)])
        ->tag('console.command');
};
