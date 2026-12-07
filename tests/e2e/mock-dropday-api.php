<?php declare(strict_types=1);

/*
 * A fake Dropday API for end-to-end tests, run with PHP's built-in web server:
 *
 *     php -S 127.0.0.1:8099 tests/e2e/mock-dropday-api.php
 *
 * Point the plugin's "API base URL" at http://127.0.0.1:8099/api/v1. State lives in
 * DROPDAY_MOCK_DIR (default /tmp/dropday-mock), so the test script and the shop can both see it.
 *
 * Dropday endpoints (same shapes as https://docs.dropday.io):
 *   GET    /api/v1                    connection check
 *   GET    /api/v1/products           empty product list
 *   POST   /api/v1/orders             200 {"message":"Order created","reference":<n>}
 *   GET    /api/v1/webhooks/events    available webhook events
 *   GET    /api/v1/webhooks           {"data":[...]} (never includes the secret)
 *   POST   /api/v1/webhooks           201 {"data":{..., "secret":"whsec_..."}}, 422 on a duplicate url
 *   PATCH  /api/v1/webhooks/{id}      200 / 404
 *   DELETE /api/v1/webhooks/{id}      200 / 404
 *
 * Control endpoints for the test script:
 *   POST /__mock/reset                 forget requests, queued responses and webhooks
 *   POST /__mock/queue                 {"method":"POST","path":"/orders","status":503,"body":{...}}
 *                                      answers the next matching request with this response
 *   GET  /__mock/requests              every request received so far
 *   GET  /__mock/webhooks              stored webhooks, including their secrets
 */

$dir = getenv('DROPDAY_MOCK_DIR') ?: '/tmp/dropday-mock';
if (!is_dir($dir)) {
    mkdir($dir, 0777, true);
}

$method = $_SERVER['REQUEST_METHOD'];
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$rawBody = (string) file_get_contents('php://input');
$body = json_decode($rawBody, true);

/**
 * @return mixed
 */
function mock_read(string $dir, string $name, mixed $default): mixed
{
    $file = $dir . '/' . $name . '.json';

    return is_file($file) ? json_decode((string) file_get_contents($file), true) : $default;
}

function mock_write(string $dir, string $name, mixed $value): void
{
    file_put_contents($dir . '/' . $name . '.json', json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
}

function mock_respond(int $status, mixed $payload): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
}

// Control endpoints
if (str_starts_with($path, '/__mock/')) {
    switch ($method . ' ' . $path) {
        case 'POST /__mock/reset':
            foreach (['requests', 'queue', 'webhooks', 'counters'] as $name) {
                @unlink($dir . '/' . $name . '.json');
            }
            mock_respond(200, ['message' => 'reset']);

            return;
        case 'POST /__mock/queue':
            $queue = mock_read($dir, 'queue', []);
            $queue[] = $body;
            mock_write($dir, 'queue', $queue);
            mock_respond(200, ['queued' => count($queue)]);

            return;
        case 'GET /__mock/requests':
            mock_respond(200, mock_read($dir, 'requests', []));

            return;
        case 'GET /__mock/webhooks':
            mock_respond(200, mock_read($dir, 'webhooks', []));

            return;
    }

    mock_respond(404, ['message' => 'Unknown mock endpoint']);

    return;
}

$apiPath = '/' . ltrim((string) preg_replace('#^/api/v1#', '', $path), '/');
$apiPath = $apiPath === '/' ? '/' : rtrim($apiPath, '/');

$headers = [];
foreach ($_SERVER as $key => $value) {
    if (str_starts_with($key, 'HTTP_')) {
        $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
    }
}

$requests = mock_read($dir, 'requests', []);
$requests[] = [
    'method' => $method,
    'path' => $apiPath,
    'query' => $_GET,
    'headers' => $headers,
    'body' => $body ?? $rawBody,
    'time' => date(DATE_ATOM),
];
mock_write($dir, 'requests', $requests);

// Authentication, like the real API
if (($headers['api-key'] ?? '') === '' || ($headers['account-id'] ?? '') === '') {
    mock_respond(401, ['message' => 'Unauthorized', 'error' => 'Invalid or missing api-key or account-id header']);

    return;
}

// A queued response for this request wins over the default behaviour
$queue = mock_read($dir, 'queue', []);
foreach ($queue as $index => $queued) {
    if (strtoupper((string) ($queued['method'] ?? '')) === $method && ($queued['path'] ?? '') === $apiPath) {
        array_splice($queue, $index, 1);
        mock_write($dir, 'queue', $queue);

        if (($queued['status'] ?? 0) === 0) {
            // Simulate a dropped connection
            exit;
        }

        mock_respond((int) $queued['status'], $queued['body'] ?? new stdClass());

        return;
    }
}

$counters = mock_read($dir, 'counters', ['reference' => 1000, 'webhook' => 1]);
$webhooks = mock_read($dir, 'webhooks', []);

if ($method === 'GET' && $apiPath === '/') {
    mock_respond(200, ['message' => 'OK']);

    return;
}

if ($method === 'GET' && $apiPath === '/products') {
    mock_respond(200, ['data' => [], 'current_page' => 1]);

    return;
}

if ($method === 'POST' && $apiPath === '/orders') {
    $reference = $counters['reference']++;
    mock_write($dir, 'counters', $counters);
    mock_respond(200, ['message' => 'Order created', 'reference' => $reference]);

    return;
}

if ($method === 'GET' && $apiPath === '/webhooks/events') {
    mock_respond(200, ['data' => [
        ['name' => 'supplier_order.created', 'description' => 'A supplier order was created', 'category' => 'supplier_order'],
        ['name' => 'supplier_order.opened', 'description' => 'A supplier opened the order', 'category' => 'supplier_order'],
        ['name' => 'supplier_order.shipped', 'description' => 'A supplier shipped the order', 'category' => 'supplier_order'],
        ['name' => 'products.updated', 'description' => 'A product feed was updated', 'category' => 'products'],
    ]]);

    return;
}

$withoutSecret = static function (array $webhook): array {
    unset($webhook['secret']);

    return $webhook;
};

if ($method === 'GET' && $apiPath === '/webhooks') {
    mock_respond(200, ['data' => array_values(array_map($withoutSecret, array_reverse($webhooks)))]);

    return;
}

if ($method === 'POST' && $apiPath === '/webhooks') {
    $errors = [];
    foreach (['name', 'url'] as $field) {
        if (empty($body[$field])) {
            $errors[$field] = ['The ' . $field . ' field is required.'];
        }
    }
    if (empty($body['events']) || !is_array($body['events'])) {
        $errors['events'] = ['The events field is required.'];
    }
    foreach ($webhooks as $existing) {
        if (($existing['url'] ?? null) === ($body['url'] ?? null)) {
            $errors['url'] = ['A webhook with this URL already exists.'];
        }
    }
    if ($errors !== []) {
        mock_respond(422, ['message' => 'The given data was invalid.', 'errors' => $errors]);

        return;
    }

    $id = $counters['webhook']++;
    mock_write($dir, 'counters', $counters);
    $webhook = [
        'id' => $id,
        'name' => $body['name'],
        'description' => $body['description'] ?? null,
        'url' => $body['url'],
        'events' => array_values($body['events']),
        'active' => $body['active'] ?? true,
        'secret' => 'whsec_' . bin2hex(random_bytes(16)),
        'created_at' => date(DATE_ATOM),
        'updated_at' => date(DATE_ATOM),
    ];
    $webhooks[(string) $id] = $webhook;
    mock_write($dir, 'webhooks', $webhooks);
    mock_respond(201, ['data' => $webhook]);

    return;
}

if (preg_match('#^/webhooks/(\d+)$#', $apiPath, $match)) {
    $id = $match[1];
    if (!isset($webhooks[$id])) {
        mock_respond(404, ['message' => 'Webhook not found']);

        return;
    }

    if ($method === 'PATCH') {
        foreach (['name', 'description', 'url', 'events', 'active'] as $field) {
            if (is_array($body) && array_key_exists($field, $body)) {
                $webhooks[$id][$field] = $body[$field];
            }
        }
        $webhooks[$id]['updated_at'] = date(DATE_ATOM);
        mock_write($dir, 'webhooks', $webhooks);
        mock_respond(200, ['data' => $withoutSecret($webhooks[$id])]);

        return;
    }

    if ($method === 'DELETE') {
        unset($webhooks[$id]);
        mock_write($dir, 'webhooks', $webhooks);
        mock_respond(200, ['message' => 'Webhook deleted']);

        return;
    }

    if ($method === 'GET') {
        mock_respond(200, ['data' => $withoutSecret($webhooks[$id])]);

        return;
    }
}

mock_respond(404, ['message' => 'Not found']);
