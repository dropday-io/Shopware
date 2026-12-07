<?php declare(strict_types=1);

/*
 * Order lines carry the product's tags, categories, properties, options and manufacturer as
 * labels (strings of at most 255 characters, no duplicates). A variant sends its own options,
 * not every value its parent lists for the same property group.
 */
return static function (DropdayE2E $e2e): void {
    $e2e->createSendOrderFlow('checkout.order.placed');

    $order = $e2e->placeOrder();

    $line = $e2e->mockRequests('POST', '/orders')[0]['body']['products'][0] ?? [];
    // Read the product the way the plugin does: with the data a variant inherits from its parent.
    $product = $e2e->admin('POST', '/api/search/product', [
        'ids' => [$order['productId']],
        'associations' => ['categories' => [], 'manufacturer' => [], 'tags' => [], 'properties' => [], 'options' => []],
    ], true, ['sw-inheritance: 1'])['body']['data'][0] ?? [];

    $variantGroups = array_column($product['options'] ?? [], 'groupId');
    $expected = [];
    foreach (['categories', 'tags', 'options'] as $association) {
        foreach ($product[$association] ?? [] as $entity) {
            $expected[] = $entity['translated']['name'] ?? $entity['name'];
        }
    }
    foreach ($product['properties'] ?? [] as $property) {
        if (!in_array($property['groupId'], $variantGroups, true)) {
            $expected[] = $property['translated']['name'] ?? $property['name'];
        }
    }
    if (isset($product['manufacturer'])) {
        $expected[] = $product['manufacturer']['translated']['name'] ?? $product['manufacturer']['name'];
    }
    $expected = array_values(array_unique(array_filter($expected)));
    $e2e->assertTrue($expected !== [], 'The demo product has categories or a manufacturer.');

    $labels = $line['labels'] ?? [];
    sort($labels);
    sort($expected);
    $e2e->assertSame($expected, $labels, 'The labels are the product\'s term names.');
};
