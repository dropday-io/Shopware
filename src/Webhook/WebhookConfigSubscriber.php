<?php declare(strict_types=1);

namespace Dropday\Shopware\Webhook;

use Psr\Log\LoggerInterface;
use Shopware\Core\System\SystemConfig\Event\SystemConfigChangedEvent;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * (Re)installs the Dropday webhooks after the API credentials, the API base URL or the webhook
 * base URL change. Saving the
 * plugin configuration changes several keys at once, so the installation runs once, at the end
 * of the request or console command.
 */
class WebhookConfigSubscriber implements EventSubscriberInterface
{
    private const WATCHED_KEYS = [
        'DropdayShopware.config.apiKey',
        'DropdayShopware.config.accountId',
        'DropdayShopware.config.baseUrl',
        'DropdayShopware.config.webhookBaseUrl',
    ];

    private bool $pending = false;

    public function __construct(
        private readonly WebhookInstaller $installer,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            SystemConfigChangedEvent::class => 'onConfigChanged',
            KernelEvents::TERMINATE => 'installIfNeeded',
            ConsoleEvents::TERMINATE => 'installIfNeeded',
        ];
    }

    public function onConfigChanged(SystemConfigChangedEvent $event): void
    {
        if (\in_array($event->getKey(), self::WATCHED_KEYS, true)) {
            $this->pending = true;
        }
    }

    public function isPending(): bool
    {
        return $this->pending;
    }

    public function installIfNeeded(): void
    {
        if (!$this->pending) {
            return;
        }
        $this->pending = false;

        try {
            $this->installer->installAll();
        } catch (\Throwable $exception) {
            $this->logger->error('[dropday] Webhook installation failed: ' . $exception->getMessage(), ['exception' => $exception]);
        }
    }
}
