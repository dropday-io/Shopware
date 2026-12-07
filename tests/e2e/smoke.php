<?php declare(strict_types=1);

/*
 * End-to-end smoke test, run inside a Shopware container (see bin/run-tests.sh):
 *
 *     php custom/plugins/DropdayShopware/tests/e2e/smoke.php
 *
 * It starts the fake Dropday API (tests/e2e/mock-dropday-api.php), points the plugin at it,
 * adds a Flow Builder flow "order placed -> Send order to Dropday", places a real order through
 * the Store API and checks what reached the fake API. Afterwards it removes the flow and the
 * order and restores the plugin configuration.
 *
 * Environment: SHOP_URL (default http://localhost), ADMIN_USER / ADMIN_PASSWORD
 * (default admin / shopware), MOCK_PORT (default 8099).
 */

require __DIR__ . '/E2E.php';

$e2e = new DropdayE2E(
    shopUrl: getenv('SHOP_URL') ?: 'http://localhost',
    adminUser: getenv('ADMIN_USER') ?: 'admin',
    adminPassword: getenv('ADMIN_PASSWORD') ?: 'shopware',
    mockPort: (int) (getenv('MOCK_PORT') ?: 8099),
);

$scenarios = [];
foreach (glob(__DIR__ . '/scenarios/*.php') ?: [] as $file) {
    $scenarios[basename($file, '.php')] = require $file;
}
ksort($scenarios);

$only = $argv[1] ?? null;

exit($e2e->run(array_filter(
    $scenarios,
    static fn (string $name) => $only === null || str_contains($name, $only),
    ARRAY_FILTER_USE_KEY
)));
