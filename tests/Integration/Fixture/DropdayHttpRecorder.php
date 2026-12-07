<?php declare(strict_types=1);

namespace Dropday\Shopware\Tests\Integration\Fixture;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A fake Dropday API for tests: records every request and answers from a queue of responses
 * (or with a successful "Order created" by default).
 *
 *     $http = new DropdayHttpRecorder();
 *     $http->queue(503, ['message' => 'Down']);
 *     $http->queueTransportError();
 *     $client = new DropdayApiClient($http->client(), $systemConfig, $logger);
 */
final class DropdayHttpRecorder
{
    /** @var list<array{method: string, url: string, path: string, headers: array<string, string>, body: mixed}> */
    public array $requests = [];

    /** @var list<MockResponse|\Closure> */
    private array $queue = [];

    private int $nextReference = 1000;

    public function client(): MockHttpClient
    {
        return new MockHttpClient(fn (string $method, string $url, array $options) => $this->respond($method, $url, $options), 'https://dropday.test');
    }

    /**
     * @param array<string, mixed>|string|null $body
     */
    public function queue(int $status, array|string|null $body = null): self
    {
        $this->queue[] = new MockResponse(
            \is_array($body) ? json_encode($body, \JSON_THROW_ON_ERROR) : (string) $body,
            ['http_code' => $status, 'response_headers' => ['content-type' => 'application/json']]
        );

        return $this;
    }

    public function queueTransportError(string $message = 'Could not resolve host: dropday.test'): self
    {
        $this->queue[] = new MockResponse('', ['error' => $message]);

        return $this;
    }

    /**
     * Answers the next request with whatever the callback returns (a MockResponse).
     *
     * @param \Closure(string, string, array<string, mixed>): MockResponse $callback
     */
    public function queueCallback(\Closure $callback): self
    {
        $this->queue[] = $callback;

        return $this;
    }

    /**
     * @return list<array{method: string, url: string, path: string, headers: array<string, string>, body: mixed}>
     */
    public function requestsTo(string $method, string $path): array
    {
        return array_values(array_filter(
            $this->requests,
            static fn (array $request) => $request['method'] === $method && $request['path'] === $path
        ));
    }

    /**
     * @return array<string, mixed>
     */
    public function lastBody(): array
    {
        $last = end($this->requests);

        return \is_array($last['body'] ?? null) ? $last['body'] : [];
    }

    /**
     * @param array<string, mixed> $options
     */
    private function respond(string $method, string $url, array $options): MockResponse
    {
        $headers = [];
        foreach ($options['headers'] ?? [] as $header) {
            [$name, $value] = array_map('trim', explode(':', (string) $header, 2)) + [1 => ''];
            $headers[strtolower($name)] = $value;
        }

        $body = $options['body'] ?? null;
        if (\is_string($body) && $body !== '') {
            $decoded = json_decode($body, true);
            $body = json_last_error() === \JSON_ERROR_NONE ? $decoded : $body;
        }

        $this->requests[] = [
            'method' => $method,
            'url' => $url,
            'path' => (string) preg_replace('#^/api/v1#', '', (string) parse_url($url, \PHP_URL_PATH)),
            'headers' => $headers,
            'body' => $body,
        ];

        $next = array_shift($this->queue);
        if ($next instanceof \Closure) {
            return $next($method, $url, $options);
        }

        if ($next instanceof MockResponse) {
            return $next;
        }

        return new MockResponse(
            json_encode(['message' => 'Order created', 'reference' => $this->nextReference++], \JSON_THROW_ON_ERROR),
            ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']]
        );
    }
}
