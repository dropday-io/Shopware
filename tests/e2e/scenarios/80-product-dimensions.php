<?php declare(strict_types=1);

/*
 * Order lines carry the product's height, width and length in centimetres (Shopware stores
 * millimetres) and its weight in kilograms.
 */
return static function (DropdayE2E $e2e): void {
    $productId = $e2e->buyableProduct();
    $original = $e2e->admin('GET', '/api/product/' . $productId)['body']['data'] ?? [];

    $e2e->admin('PATCH', '/api/product/' . $productId, ['height' => 25, 'width' => 300, 'length' => 452.5, 'weight' => 0.45]);

    try {
        $e2e->createSendOrderFlow('checkout.order.placed');
        $e2e->placeOrder(1, $productId);

        $line = $e2e->mockRequests('POST', '/orders')[0]['body']['products'][0] ?? [];
        $e2e->assertSame(2.5, $line['height'] ?? null, 'Height in cm.');
        $e2e->assertSame(30, (int) round($line['width'] ?? 0), 'Width in cm.');
        $e2e->assertSame(45.25, $line['length'] ?? null, 'Length in cm.');
        $e2e->assertSame(0.45, $line['weight'] ?? null, 'Weight in kg.');
    } finally {
        $e2e->admin('PATCH', '/api/product/' . $productId, [
            'height' => $original['height'] ?? null,
            'width' => $original['width'] ?? null,
            'length' => $original['length'] ?? null,
            'weight' => $original['weight'] ?? null,
        ]);
    }
};
