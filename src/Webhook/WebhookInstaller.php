<?php declare(strict_types=1);

namespace Dropday\Shopware\Webhook;

use Doctrine\DBAL\Connection;
use Dropday\Shopware\Api\DropdayApiClient;
use Dropday\Shopware\Api\DropdayApiException;
use Psr\Log\LoggerInterface;
use Shopware\Core\DevOps\Environment\EnvironmentHelper;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Keeps a Dropday webhook for `supplier_order.shipped` pointing at this shop, so Dropday can send
 * track and trace back (https://docs.dropday.io/webhooks/docs/).
 *
 * There is one webhook per Dropday account: the account in the default configuration, plus any
 * other account a sales channel is configured with. Each points at
 * {shop URL}/api/dropday/webhook/{account id}. Dropday returns a webhook's secret only when it is
 * created, so the id and secret are stored (system config "DropdayShopware.webhooks"); a webhook
 * with this shop's URL whose secret is unknown is replaced.
 */
class WebhookInstaller
{
    public const EVENTS = ['supplier_order.shipped'];
    public const WEBHOOKS_KEY = 'DropdayShopware.webhooks';
    public const ERRORS_KEY = 'DropdayShopware.webhookErrors';
    public const ROUTE_PATH = '/api/dropday/webhook/';

    private const CONFIG_DOMAIN = 'DropdayShopware.config.';

    public function __construct(
        private readonly DropdayApiClient $apiClient,
        private readonly SystemConfigService $systemConfigService,
        private readonly Connection $connection,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Installs (or updates) the webhook of every configured Dropday account.
     *
     * @param bool $recreate replace the webhooks in Dropday instead of updating them, which gives
     *                       them new secrets (e.g. after rotating a secret in Dropday)
     *
     * @return list<array<string, mixed>> the status of each account, see status()
     */
    public function installAll(bool $recreate = false): array
    {
        foreach ($this->accounts() as $accountId => $salesChannelId) {
            $this->install((string) $accountId, $salesChannelId, $recreate);
        }

        return $this->status();
    }

    /**
     * @return bool whether the webhook is installed
     */
    public function install(string $accountId, ?string $salesChannelId, bool $recreate = false): bool
    {
        $url = $this->webhookUrl($accountId);
        if ($url === null) {
            $this->storeError($accountId, 'The shop URL is unknown: set "Webhook base URL" in the plugin configuration or APP_URL.');

            return false;
        }

        try {
            $webhook = $this->register($accountId, $salesChannelId, $url, $recreate);
        } catch (DropdayApiException $exception) {
            $this->logger->warning(sprintf('[dropday] Webhook installation for account %s failed: %s', $accountId, $exception->getMessage()));
            $this->storeError($accountId, $exception->getMessage());

            return false;
        }

        $webhooks = $this->storedWebhooks();
        $webhooks[$accountId] = $webhook;
        $this->systemConfigService->set(self::WEBHOOKS_KEY, $webhooks);
        $this->storeError($accountId, null);

        return true;
    }

    /**
     * Deletes the webhooks this shop installed in Dropday, e.g. when the plugin is deactivated.
     */
    public function uninstallAll(): void
    {
        foreach ($this->storedWebhooks() as $accountId => $webhook) {
            try {
                $this->apiClient->deleteWebhook((int) $webhook['id'], $webhook['salesChannelId'] ?? null);
            } catch (DropdayApiException $exception) {
                $this->logger->warning(sprintf('[dropday] Could not delete the webhook of account %s: %s', $accountId, $exception->getMessage()));
            }
        }

        $this->systemConfigService->delete(self::WEBHOOKS_KEY);
        $this->systemConfigService->delete(self::ERRORS_KEY);
    }

    /**
     * The webhook's secret, when this shop installed a webhook for the account at the current URL.
     */
    public function secret(string $accountId): ?string
    {
        $webhook = $this->storedWebhooks()[$accountId] ?? null;

        return \is_array($webhook) && !empty($webhook['secret']) ? (string) $webhook['secret'] : null;
    }

    /**
     * @return list<array{accountId: string, installed: bool, url: string|null, error: string|null}>
     */
    public function status(): array
    {
        $webhooks = $this->storedWebhooks();
        $errors = $this->systemConfigService->get(self::ERRORS_KEY);
        $errors = \is_array($errors) ? $errors : [];

        $status = [];
        foreach (array_keys($this->accounts()) as $accountId) {
            $accountId = (string) $accountId;
            $url = $this->webhookUrl($accountId);
            $webhook = $webhooks[$accountId] ?? null;
            $installed = \is_array($webhook) && $url !== null && ($webhook['url'] ?? null) === $url && !empty($webhook['secret']);

            $status[] = [
                'accountId' => $accountId,
                'installed' => $installed,
                'url' => $url,
                'error' => $installed ? null : ($errors[$accountId] ?? null),
            ];
        }

        return $status;
    }

    /**
     * The Dropday accounts to install a webhook for: account id => the sales channel whose API
     * credentials to use (null for the default configuration).
     *
     * @return array<string, string|null>
     */
    public function accounts(): array
    {
        $accounts = [];

        $scopes = array_merge([null], $this->connection->fetchFirstColumn('SELECT LOWER(HEX(`id`)) FROM `sales_channel`'));
        foreach ($scopes as $salesChannelId) {
            $accountId = trim((string) $this->systemConfigService->get(self::CONFIG_DOMAIN . 'accountId', $salesChannelId));
            $apiKey = trim((string) $this->systemConfigService->get(self::CONFIG_DOMAIN . 'apiKey', $salesChannelId));

            if ($accountId !== '' && $apiKey !== '' && !\array_key_exists($accountId, $accounts)) {
                $accounts[$accountId] = $salesChannelId;
            }
        }

        return $accounts;
    }

    public function webhookUrl(string $accountId): ?string
    {
        $base = trim((string) $this->systemConfigService->get(self::CONFIG_DOMAIN . 'webhookBaseUrl'));
        if ($base === '') {
            $base = trim((string) EnvironmentHelper::getVariable('APP_URL', ''));
        }

        if ($base === '' || !preg_match('#^https?://#i', $base)) {
            return null;
        }

        return rtrim($base, '/') . self::ROUTE_PATH . rawurlencode($accountId);
    }

    /**
     * Creates or updates the webhook in Dropday.
     *
     * @throws DropdayApiException
     *
     * @return array{id: int, secret: string, url: string, accountId: string, salesChannelId: string|null}
     */
    private function register(string $accountId, ?string $salesChannelId, string $url, bool $recreate): array
    {
        $stored = $this->storedWebhooks()[$accountId] ?? null;

        // The shop moved to another URL: remove the webhook that points at the old one.
        if (\is_array($stored) && ($stored['url'] ?? null) !== $url) {
            $this->apiClient->deleteWebhook((int) $stored['id'], $salesChannelId);
            $stored = null;
        }

        foreach ($this->apiClient->listWebhooks($salesChannelId) as $existing) {
            if (($existing['url'] ?? null) !== $url || !isset($existing['id'])) {
                continue;
            }

            if (!$recreate && \is_array($stored) && (int) $stored['id'] === (int) $existing['id'] && !empty($stored['secret'])) {
                $this->apiClient->updateWebhook((int) $existing['id'], ['events' => self::EVENTS, 'active' => true], $salesChannelId);

                return array_merge($stored, ['salesChannelId' => $salesChannelId]);
            }

            // Dropday returns the secret only on creation: replace a webhook we don't know it of.
            $this->apiClient->deleteWebhook((int) $existing['id'], $salesChannelId);
        }

        $created = $this->apiClient->createWebhook([
            'name' => 'Shopware',
            'description' => 'Installed by the Dropday plugin for Shopware on ' . (string) preg_replace('#/api/dropday/webhook/.*$#', '', $url),
            'url' => $url,
            'events' => self::EVENTS,
        ], $salesChannelId);

        if (empty($created['id']) || empty($created['secret'])) {
            throw new DropdayApiException('Dropday returned no webhook id or secret.');
        }

        return [
            'id' => (int) $created['id'],
            'secret' => (string) $created['secret'],
            'url' => $url,
            'accountId' => $accountId,
            'salesChannelId' => $salesChannelId,
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function storedWebhooks(): array
    {
        $webhooks = $this->systemConfigService->get(self::WEBHOOKS_KEY);

        return \is_array($webhooks) ? $webhooks : [];
    }

    private function storeError(string $accountId, ?string $error): void
    {
        $errors = $this->systemConfigService->get(self::ERRORS_KEY);
        $errors = \is_array($errors) ? $errors : [];

        if ($error === null) {
            if (!\array_key_exists($accountId, $errors)) {
                return;
            }
            unset($errors[$accountId]);
        } else {
            $errors[$accountId] = $error;
        }

        $this->systemConfigService->set(self::ERRORS_KEY, $errors === [] ? null : $errors);
    }
}
