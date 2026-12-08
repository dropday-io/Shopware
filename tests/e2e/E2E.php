<?php declare(strict_types=1);

/**
 * Small harness for the end-to-end scenarios in tests/e2e/scenarios. Each scenario file returns
 * a closure that receives this object and throws on failure.
 */
final class DropdayE2E
{
    public const CONFIG_DOMAIN = 'DropdayShopware.config';

    private ?string $adminToken = null;

    /** @var resource|null */
    private $mockProcess;

    private string $mockDir;

    /** @var array<string, mixed> */
    private array $originalConfig = [];

    /** @var list<string> */
    private array $createdFlowIds = [];

    /** @var list<string> */
    private array $createdOrderIds = [];

    /** @var list<string> */
    private array $createdCustomerIds = [];

    /** @var array<string, mixed>|null */
    private ?array $storefront = null;

    /** @var list<array{0: string, 1: string}> entity name and id, deleted at the end of the run */
    private array $createdEntities = [];

    public function __construct(
        public readonly string $shopUrl,
        private readonly string $adminUser,
        private readonly string $adminPassword,
        public readonly int $mockPort,
    ) {
        $this->mockDir = sys_get_temp_dir() . '/dropday-mock-e2e';
    }

    /**
     * @param array<string, \Closure(self): void> $scenarios
     */
    public function run(array $scenarios): int
    {
        $failed = 0;

        try {
            $this->setUp();

            foreach ($scenarios as $name => $scenario) {
                $this->mock('POST', '/__mock/reset');
                $this->setPluginConfig($this->defaultConfig());

                try {
                    $scenario($this);
                    fwrite(\STDOUT, "  \u{2713} {$name}\n");
                } catch (\Throwable $exception) {
                    ++$failed;
                    fwrite(\STDOUT, "  \u{2717} {$name}\n      " . str_replace("\n", "\n      ", $exception->getMessage()) . "\n");
                } finally {
                    $this->removeFlows();
                }
            }
        } catch (\Throwable $exception) {
            fwrite(\STDERR, 'E2E setup failed: ' . $exception->getMessage() . "\n");
            $failed = max(1, $failed);
        } finally {
            $this->tearDown();
        }

        fwrite(\STDOUT, sprintf("\n%d scenario(s), %d failed\n", \count($scenarios), $failed));

        return $failed === 0 ? 0 : 1;
    }

    public function mockBaseUrl(): string
    {
        return sprintf('http://127.0.0.1:%d/api/v1', $this->mockPort);
    }

    /**
     * @return array<string, mixed>
     */
    public function defaultConfig(): array
    {
        return [
            'apiKey' => 'e2e-api-key',
            'accountId' => 'e2e-account',
            'baseUrl' => $this->mockBaseUrl(),
            'liveMode' => false,
        ];
    }

    /**
     * @param array<string, mixed> $values keys without the "DropdayShopware.config." prefix
     */
    public function setPluginConfig(array $values, ?string $salesChannelId = null): void
    {
        $payload = [];
        foreach ($values as $key => $value) {
            $payload[self::CONFIG_DOMAIN . '.' . $key] = $value;
        }

        $query = $salesChannelId !== null ? '?salesChannelId=' . $salesChannelId : '';
        $this->admin('POST', '/api/_action/system-config' . $query, $payload);
    }

    /**
     * Adds an active flow "<event> -> Send order to Dropday" and returns its id.
     */
    public function createSendOrderFlow(string $eventName = 'checkout.order.placed'): string
    {
        $flowId = bin2hex(random_bytes(16));
        $this->admin('POST', '/api/flow', [
            'id' => $flowId,
            'name' => 'Dropday E2E: send order (' . $eventName . ')',
            'eventName' => $eventName,
            'priority' => 1,
            'active' => true,
            'sequences' => [[
                'id' => bin2hex(random_bytes(16)),
                'actionName' => 'action.dropday.send.order',
                'config' => [],
                'position' => 1,
                'trueCase' => false,
            ]],
        ]);
        $this->createdFlowIds[] = $flowId;

        return $flowId;
    }

    /**
     * Places an order through the Store API like a guest customer would.
     *
     * @return array{id: string, orderNumber: string, customerId: string|null, productId: string}
     */
    public function placeOrder(int $quantity = 1, ?string $productId = null): array
    {
        $storefront = $this->storefront();

        $countries = $this->store('POST', '/store-api/country', ['limit' => 1], null, $storefront['accessKey']);
        $salutations = $this->store('POST', '/store-api/salutation', ['limit' => 1], null, $storefront['accessKey']);
        $countryId = $countries['body']['elements'][0]['id'] ?? throw new \RuntimeException('No country available in the storefront.');
        $salutationId = $salutations['body']['elements'][0]['id'] ?? throw new \RuntimeException('No salutation available.');

        $register = $this->store('POST', '/store-api/account/register', [
            'guest' => true,
            'email' => 'dropday-e2e+' . bin2hex(random_bytes(4)) . '@example.com',
            'salutationId' => $salutationId,
            'firstName' => 'Jane',
            'lastName' => 'Dropday',
            'acceptedDataProtection' => true,
            'storefrontUrl' => $storefront['url'],
            'billingAddress' => [
                'firstName' => 'Jane',
                'lastName' => 'Dropday',
                'street' => 'Keizersgracht 1',
                'zipcode' => '1015 CJ',
                'city' => 'Amsterdam',
                'countryId' => $countryId,
            ],
        ], null, $storefront['accessKey']);
        $token = $register['headers']['sw-context-token'] ?? throw new \RuntimeException('Guest registration returned no context token: ' . json_encode($register['body']));
        if (isset($register['body']['id'])) {
            $this->createdCustomerIds[] = $register['body']['id'];
        }

        $productId ??= $this->buyableProductId($storefront['accessKey'], $token);

        $this->store('POST', '/store-api/checkout/cart/line-item', [
            'items' => [['type' => 'product', 'referencedId' => $productId, 'id' => $productId, 'quantity' => $quantity]],
        ], $token, $storefront['accessKey']);

        $order = $this->store('POST', '/store-api/checkout/order', [], $token, $storefront['accessKey']);
        $orderId = $order['body']['id'] ?? throw new \RuntimeException('Checkout failed: ' . json_encode($order['body']));
        $this->createdOrderIds[] = $orderId;

        return [
            'id' => $orderId,
            'orderNumber' => (string) $order['body']['orderNumber'],
            'customerId' => $order['body']['orderCustomer']['customerId'] ?? null,
            'productId' => $productId,
        ];
    }

    /**
     * The id of a product a guest can buy in the storefront.
     */
    public function buyableProduct(): string
    {
        $storefront = $this->storefront();

        return $this->buyableProductId($storefront['accessKey'], '');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function mockRequests(?string $method = null, ?string $path = null): array
    {
        $requests = $this->mock('GET', '/__mock/requests')['body'] ?? [];

        return array_values(array_filter(
            \is_array($requests) ? $requests : [],
            static fn (array $request) => ($method === null || $request['method'] === $method)
                && ($path === null || $request['path'] === $path)
        ));
    }

    /**
     * Answers the next matching request to the fake API with this response. A status of 0 drops
     * the connection without an answer.
     *
     * @param array<string, mixed>|null $body
     */
    public function queueMockResponse(string $method, string $path, int $status, ?array $body = null): void
    {
        $this->mock('POST', '/__mock/queue', ['method' => $method, 'path' => $path, 'status' => $status, 'body' => $body]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getOrder(string $orderId): array
    {
        return $this->admin('GET', '/api/order/' . $orderId)['body']['data'] ?? [];
    }

    /**
     * The order's row in the Dropday retry queue (entity dropday_order_sync), or [] when there is none.
     *
     * @return array<string, mixed>
     */
    public function orderSync(string $orderId): array
    {
        $result = $this->admin('POST', '/api/search/dropday-order-sync', [
            'filter' => [['type' => 'equals', 'field' => 'orderId', 'value' => $orderId]],
            'limit' => 1,
        ]);

        return $result['body']['data'][0] ?? [];
    }

    /**
     * @param array<string, mixed>|null $body
     * @param list<string> $headers extra request headers
     *
     * @return array{status: int, headers: array<string, string>, body: mixed}
     */
    public function admin(string $method, string $path, ?array $body = null, bool $expectSuccess = true, array $headers = []): array
    {
        $response = $this->http($method, $this->shopUrl . $path, $body, array_merge([
            'Authorization: Bearer ' . $this->adminToken(),
        ], $headers));

        if ($expectSuccess && $response['status'] >= 400) {
            throw new \RuntimeException(sprintf('Admin API %s %s failed with %d: %s', $method, $path, $response['status'], json_encode($response['body'])));
        }

        return $response;
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array{status: int, headers: array<string, string>, body: mixed}
     */
    public function store(string $method, string $path, ?array $body, ?string $contextToken, string $accessKey): array
    {
        $headers = ['sw-access-key: ' . $accessKey];
        if ($contextToken !== null) {
            $headers[] = 'sw-context-token: ' . $contextToken;
        }

        $response = $this->http($method, $this->shopUrl . $path, $body, $headers);
        if ($response['status'] >= 400) {
            throw new \RuntimeException(sprintf('Store API %s %s failed with %d: %s', $method, $path, $response['status'], json_encode($response['body'])));
        }

        return $response;
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array{status: int, headers: array<string, string>, body: mixed}
     */
    public function mock(string $method, string $path, ?array $body = null): array
    {
        return $this->http($method, sprintf('http://127.0.0.1:%d%s', $this->mockPort, $path), $body, []);
    }

    /**
     * Sends a raw request, e.g. a webhook delivery, and returns the response.
     *
     * @param list<string> $headers
     *
     * @return array{status: int, headers: array<string, string>, body: mixed}
     */
    public function rawRequest(string $method, string $url, string $rawBody, array $headers = []): array
    {
        return $this->http($method, $url, $rawBody, $headers);
    }

    /**
     * Retries the check until it returns something other than null/false, for up to $seconds.
     */
    public function waitFor(callable $check, int $seconds = 10): mixed
    {
        $deadline = microtime(true) + $seconds;
        do {
            $result = $check();
            if ($result !== null && $result !== false) {
                return $result;
            }
            usleep(250_000);
        } while (microtime(true) < $deadline);

        return $result;
    }

    /**
     * Mails the shop sent to this address (dockware's MailCatcher on port 1080).
     *
     * @return list<array<string, mixed>>
     */
    public function mailsTo(string $email): array
    {
        $messages = json_decode((string) @file_get_contents('http://127.0.0.1:1080/messages'), true);

        return array_values(array_filter(
            \is_array($messages) ? $messages : [],
            static fn (array $message) => \in_array('<' . $email . '>', $message['recipients'] ?? [], true)
        ));
    }

    public function assertTrue(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    }

    public function assertSame(mixed $expected, mixed $actual, string $message): void
    {
        if ($expected !== $actual) {
            throw new \RuntimeException(sprintf("%s\n  expected: %s\n  actual:   %s", $message, var_export($expected, true), var_export($actual, true)));
        }
    }

    /**
     * Runs a console command in this Shopware installation.
     */
    public function console(string $command): string
    {
        $output = [];
        $code = 0;
        exec('cd ' . escapeshellarg($this->projectDir()) . ' && php bin/console ' . $command . ' 2>&1', $output, $code);
        if ($code !== 0) {
            throw new \RuntimeException("bin/console {$command} failed:\n" . implode("\n", $output));
        }

        return implode("\n", $output);
    }

    public function projectDir(): string
    {
        return \dirname(__DIR__, 5);
    }

    private function setUp(): void
    {
        $this->startMock();
        $this->originalConfig = $this->admin('GET', '/api/_action/system-config?domain=' . self::CONFIG_DOMAIN)['body'] ?? [];
        if (!\is_array($this->originalConfig)) {
            $this->originalConfig = [];
        }
    }

    private function tearDown(): void
    {
        try {
            $this->removeFlows();
            foreach ($this->createdOrderIds as $orderId) {
                $this->admin('DELETE', '/api/order/' . $orderId, null, false);
            }
            foreach (array_unique($this->createdCustomerIds) as $customerId) {
                $this->admin('DELETE', '/api/customer/' . $customerId, null, false);
            }
            foreach ($this->createdEntities as [$entity, $id]) {
                $this->admin('DELETE', '/api/' . str_replace('_', '-', $entity) . '/' . $id, null, false);
            }

            if ($this->adminToken !== null) {
                $restore = [];
                $current = $this->admin('GET', '/api/_action/system-config?domain=' . self::CONFIG_DOMAIN)['body'] ?? [];
                foreach (array_keys(\is_array($current) ? $current : []) as $key) {
                    $restore[$key] = null;
                }
                // Webhooks the plugin registered with the fake API are gone with it.
                $restore['DropdayShopware.webhooks'] = null;
                $restore['DropdayShopware.webhookErrors'] = null;
                $this->admin('POST', '/api/_action/system-config', array_merge($restore, $this->originalConfig), false);
            }
        } catch (\Throwable $exception) {
            fwrite(\STDERR, 'E2E cleanup: ' . $exception->getMessage() . "\n");
        }

        if (\is_resource($this->mockProcess)) {
            proc_terminate($this->mockProcess);
            proc_close($this->mockProcess);
        }
    }

    /**
     * Removes the flows the current scenario added, so they don't run in the next one.
     */
    private function removeFlows(): void
    {
        foreach ($this->createdFlowIds as $flowId) {
            $this->admin('DELETE', '/api/flow/' . $flowId, null, false);
        }
        $this->createdFlowIds = [];
    }

    private function startMock(): void
    {
        if (!is_dir($this->mockDir)) {
            mkdir($this->mockDir, 0777, true);
        }

        $this->mockProcess = proc_open(
            ['php', '-S', '127.0.0.1:' . $this->mockPort, __DIR__ . '/mock-dropday-api.php'],
            [0 => ['pipe', 'r'], 1 => ['file', $this->mockDir . '/server.log', 'a'], 2 => ['file', $this->mockDir . '/server.log', 'a']],
            $pipes,
            null,
            array_merge(getenv(), ['DROPDAY_MOCK_DIR' => $this->mockDir])
        );

        for ($attempt = 0; $attempt < 50; ++$attempt) {
            usleep(100_000);
            $response = @file_get_contents(sprintf('http://127.0.0.1:%d/__mock/requests', $this->mockPort));
            if ($response !== false) {
                return;
            }
        }

        throw new \RuntimeException('The fake Dropday API did not start on port ' . $this->mockPort . '.');
    }

    private function adminToken(): string
    {
        if ($this->adminToken !== null) {
            return $this->adminToken;
        }

        $response = $this->http('POST', $this->shopUrl . '/api/oauth/token', [
            'grant_type' => 'password',
            'client_id' => 'administration',
            'username' => $this->adminUser,
            'password' => $this->adminPassword,
            'scopes' => 'write',
        ], []);

        return $this->adminToken = $response['body']['access_token']
            ?? throw new \RuntimeException('Admin login failed: ' . json_encode($response['body']));
    }

    /**
     * @return array{accessKey: string, url: string, id: string}
     */
    private function storefront(): array
    {
        if ($this->storefront !== null) {
            return $this->storefront;
        }

        $result = $this->admin('POST', '/api/search/sales-channel', [
            'limit' => 1,
            'filter' => [['type' => 'equals', 'field' => 'typeId', 'value' => '8a243080f92e4c719546314b577cf82b']],
            'associations' => ['domains' => []],
        ]);
        $salesChannel = $result['body']['data'][0] ?? throw new \RuntimeException('No storefront sales channel found.');
        $attributes = $salesChannel['attributes'] ?? $salesChannel;
        $url = $attributes['domains'][0]['url'] ?? $this->shopUrl;
        foreach ($result['body']['included'] ?? [] as $included) {
            if (($included['type'] ?? '') === 'sales_channel_domain') {
                $url = $included['attributes']['url'];

                break;
            }
        }

        return $this->storefront = [
            'id' => $salesChannel['id'],
            'accessKey' => $attributes['accessKey'],
            'url' => $url,
        ];
    }

    private function buyableProductId(string $accessKey, string $token): string
    {
        $products = $this->store('POST', '/store-api/product', ['limit' => 50], $token !== '' ? $token : null, $accessKey);

        foreach ($products['body']['elements'] ?? [] as $product) {
            if (($product['available'] ?? false) && (int) ($product['childCount'] ?? 0) === 0 && (int) ($product['calculatedMaxPurchase'] ?? 1) > 0) {
                return $product['id'];
            }
        }

        // E.g. the 6.8 preview shop, whose demo data plugin (and with it the demo products) is
        // switched off: bring a product of our own.
        return $this->createTestProduct();
    }

    /**
     * Creates a buyable product with a tag, category and manufacturer, visible in the storefront.
     * Removed again at the end of the run.
     */
    private function createTestProduct(): string
    {
        $suffix = bin2hex(random_bytes(4));
        $ids = [
            'product' => bin2hex(random_bytes(16)),
            'product_manufacturer' => bin2hex(random_bytes(16)),
            'category' => bin2hex(random_bytes(16)),
            'tag' => bin2hex(random_bytes(16)),
        ];
        $taxId = $this->admin('POST', '/api/search/tax', ['limit' => 1])['body']['data'][0]['id']
            ?? throw new \RuntimeException('No tax rate found to create a test product.');

        $this->admin('POST', '/api/product', [
            'id' => $ids['product'],
            'productNumber' => 'DROPDAY-E2E-' . $suffix,
            'name' => 'Dropday E2E product',
            'stock' => 100,
            'active' => true,
            'taxId' => $taxId,
            'price' => [['currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca', 'gross' => 24.95, 'net' => 20.97, 'linked' => true]],
            'manufacturer' => ['id' => $ids['product_manufacturer'], 'name' => 'Dropday E2E brand'],
            'categories' => [['id' => $ids['category'], 'name' => 'Dropday E2E category']],
            'tags' => [['id' => $ids['tag'], 'name' => 'Dropday E2E tag ' . $suffix]],
            'visibilities' => [['salesChannelId' => $this->storefront()['id'], 'visibility' => 30]],
        ]);

        foreach ($ids as $entity => $id) {
            $this->createdEntities[] = [$entity, $id];
        }

        return $ids['product'];
    }

    /**
     * @param array<string, mixed>|string|null $body
     * @param list<string> $headers
     *
     * @return array{status: int, headers: array<string, string>, body: mixed}
     */
    private function http(string $method, string $url, array|string|null $body, array $headers): array
    {
        $curl = curl_init($url);
        $responseHeaders = [];

        $headers[] = 'Accept: application/json';
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($curl, \CURLOPT_POSTFIELDS, \is_string($body) ? $body : json_encode($body, \JSON_UNESCAPED_SLASHES));
        }

        curl_setopt_array($curl, [
            \CURLOPT_CUSTOMREQUEST => $method,
            \CURLOPT_RETURNTRANSFER => true,
            \CURLOPT_HTTPHEADER => $headers,
            \CURLOPT_TIMEOUT => 120,
            \CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                $parts = explode(':', $line, 2);
                if (\count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return \strlen($line);
            },
        ]);

        $raw = curl_exec($curl);
        if ($raw === false) {
            throw new \RuntimeException(sprintf('%s %s failed: %s', $method, $url, curl_error($curl)));
        }
        $status = (int) curl_getinfo($curl, \CURLINFO_RESPONSE_CODE);
        curl_close($curl);

        $decoded = json_decode((string) $raw, true);

        return [
            'status' => $status,
            'headers' => $responseHeaders,
            'body' => json_last_error() === \JSON_ERROR_NONE ? $decoded : $raw,
        ];
    }
}
