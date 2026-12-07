<?php declare(strict_types=1);

namespace Dropday\Shopware\Api;

use Psr\Log\LoggerInterface;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Thin wrapper around the Dropday REST API (https://docs.dropday.io).
 *
 * Order endpoints: createOrder(), getOrders() and getOrder(); products endpoint: getProducts().
 */
class DropdayApiClient
{
    private const CONFIG_DOMAIN = 'DropdayShopware.config.';
    private const DEFAULT_BASE_URL = 'https://dropday.io/api/v1';
    private const TIMEOUT_SECONDS = 15;
    private const MAX_DURATION_SECONDS = 30;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly SystemConfigService $systemConfigService,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Submit a new order for fulfilment.
     *
     * If live mode is disabled for the sales channel, "test" is forced to true so Dropday
     * validates the payload without routing it to a real supplier.
     *
     * An order Dropday already has (409, or a 422 on a duplicate external_id) is not an error:
     * the result then has "duplicate" => true, and "reference" when Dropday returned one.
     *
     * @throws DropdayApiException
     */
    public function createOrder(array $data, ?string $salesChannelId = null): array
    {
        $response = $this->sendOrder($data, $salesChannelId);

        if ($response->isDuplicateOrder()) {
            $this->logger->info(sprintf(
                '[dropday] Order %s already exists at Dropday (HTTP %d), treating it as sent.',
                (string) ($data['external_id'] ?? ''),
                (int) $response->status
            ));

            return array_merge($response->content, [
                'message' => 'Order already exists at Dropday',
                'reference' => $response->reference(),
                'duplicate' => true,
            ]);
        }

        return $this->throwOnError($response);
    }

    /**
     * Submit a new order and return the raw outcome, without throwing for HTTP or transport
     * errors, so the caller can decide what to retry. Throws only when the API credentials are
     * not configured.
     *
     * @throws DropdayApiException
     */
    public function sendOrder(array $data, ?string $salesChannelId = null): DropdayResponse
    {
        if (!$this->isLiveMode($salesChannelId)) {
            $data['test'] = true;
        }

        return $this->send('POST', '/orders', $salesChannelId, ['json' => $data]);
    }

    /**
     * @throws DropdayApiException
     */
    public function getOrders(array $filters = [], ?string $salesChannelId = null): array
    {
        return $this->request('GET', '/orders', $salesChannelId, ['query' => $filters]);
    }

    /**
     * @throws DropdayApiException
     */
    public function getOrder(string $reference, ?string $salesChannelId = null): array
    {
        return $this->request('GET', '/orders/' . rawurlencode($reference), $salesChannelId);
    }

    /**
     * @throws DropdayApiException
     */
    public function getProducts(int $page = 1, ?string $salesChannelId = null): array
    {
        return $this->request('GET', '/products', $salesChannelId, ['query' => ['page' => $page]]);
    }

    /**
     * Verify that the configured credentials can reach the Dropday API for a given sales
     * channel. Never throws - failures are captured in the returned result so callers (console
     * command, admin controller) don't need their own try/catch.
     */
    public function testConnection(?string $salesChannelId = null): array
    {
        if (!$this->isConfigured($salesChannelId)) {
            return [
                'success' => false,
                'message' => 'Dropday API key or account ID is not configured for this sales channel.',
            ];
        }

        try {
            $this->request('GET', '/products', $salesChannelId, ['query' => ['page' => 1]]);

            return [
                'success' => true,
                'message' => 'Connection successful.',
            ];
        } catch (DropdayApiException $exception) {
            return [
                'success' => false,
                'message' => $exception->getMessage(),
            ];
        }
    }

    /**
     * The account's webhooks (https://docs.dropday.io/webhooks/docs/list/). Secrets are never
     * included.
     *
     * @throws DropdayApiException
     *
     * @return list<array<string, mixed>>
     */
    public function listWebhooks(?string $salesChannelId = null): array
    {
        $result = $this->request('GET', '/webhooks', $salesChannelId);

        return array_values(array_filter((array) ($result['data'] ?? []), 'is_array'));
    }

    /**
     * Creates a webhook. The answer is the only time Dropday returns its secret.
     *
     * @param array{name: string, url: string, events: list<string>, description?: string, active?: bool} $data
     *
     * @throws DropdayApiException
     *
     * @return array<string, mixed> the webhook, including "id" and "secret"
     */
    public function createWebhook(array $data, ?string $salesChannelId = null): array
    {
        $result = $this->request('POST', '/webhooks', $salesChannelId, ['json' => $data]);

        return (array) ($result['data'] ?? []);
    }

    /**
     * @param array<string, mixed> $data only the fields to change
     *
     * @throws DropdayApiException
     *
     * @return array<string, mixed>
     */
    public function updateWebhook(int $id, array $data, ?string $salesChannelId = null): array
    {
        $result = $this->request('PATCH', '/webhooks/' . $id, $salesChannelId, ['json' => $data]);

        return (array) ($result['data'] ?? []);
    }

    /**
     * Deletes a webhook; one that no longer exists counts as deleted.
     *
     * @throws DropdayApiException
     */
    public function deleteWebhook(int $id, ?string $salesChannelId = null): void
    {
        try {
            $this->request('DELETE', '/webhooks/' . $id, $salesChannelId);
        } catch (DropdayApiException $exception) {
            if ($exception->getCode() !== 404) {
                throw $exception;
            }
        }
    }

    public function isConfigured(?string $salesChannelId = null): bool
    {
        return (bool) $this->config('apiKey', $salesChannelId) && (bool) $this->config('accountId', $salesChannelId);
    }

    private function isLiveMode(?string $salesChannelId): bool
    {
        return (bool) $this->config('liveMode', $salesChannelId, false);
    }

    private function config(string $key, ?string $salesChannelId, mixed $default = null): mixed
    {
        $value = $this->systemConfigService->get(self::CONFIG_DOMAIN . $key, $salesChannelId);

        return $value ?? $default;
    }

    /**
     * @throws DropdayApiException
     */
    private function request(string $method, string $path, ?string $salesChannelId, array $options = []): array
    {
        return $this->throwOnError($this->send($method, $path, $salesChannelId, $options));
    }

    /**
     * Performs the request. HTTP and transport errors are returned, not thrown; only missing
     * credentials throw.
     *
     * @throws DropdayApiException
     */
    private function send(string $method, string $path, ?string $salesChannelId, array $options = []): DropdayResponse
    {
        $baseUrl = rtrim((string) $this->config('baseUrl', $salesChannelId, self::DEFAULT_BASE_URL), '/');
        $apiKey = (string) $this->config('apiKey', $salesChannelId, '');
        $accountId = (string) $this->config('accountId', $salesChannelId, '');

        if ($apiKey === '' || $accountId === '') {
            throw new DropdayApiException('Dropday API key or account ID is not configured for this sales channel.');
        }

        // Stay well within the retry queue's claim (OrderSyncService::LOCK_MINUTES).
        $options['timeout'] ??= self::TIMEOUT_SECONDS;
        $options['max_duration'] ??= self::MAX_DURATION_SECONDS;

        $options['headers'] = array_merge($options['headers'] ?? [], [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'api-key' => $apiKey,
            'account-id' => $accountId,
        ]);

        try {
            $response = $this->httpClient->request($method, $baseUrl . $path, $options);
            $status = $response->getStatusCode();
            $content = $response->getContent(false);
        } catch (HttpClientExceptionInterface $exception) {
            $this->logger->error('[dropday] Transport error: ' . $exception->getMessage());

            return DropdayResponse::transportError($exception->getMessage());
        }

        $decoded = $content === '' ? [] : json_decode($content, true);

        return new DropdayResponse($status, \is_array($decoded) ? $decoded : []);
    }

    /**
     * @throws DropdayApiException
     */
    private function throwOnError(DropdayResponse $response): array
    {
        if ($response->isTransportError()) {
            throw new DropdayApiException($response->errorMessage());
        }

        if ($response->status === 422) {
            $this->logger->error('[dropday] Validation error: ' . json_encode($response->content['errors'] ?? $response->content, \JSON_THROW_ON_ERROR));

            throw new DropdayApiException($response->errorMessage(), 422);
        }

        if ((int) $response->status >= 400) {
            $message = $response->errorMessage();
            $this->logger->error('[dropday] ' . $message);

            throw new DropdayApiException($message, (int) $response->status);
        }

        return $response->content;
    }
}
