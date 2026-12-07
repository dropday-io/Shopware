<?php declare(strict_types=1);

/*
 * Product custom fields chosen under "Product custom fields" go into the order line's `custom`
 * data, and the one chosen under "Supplier custom field" into its `supplier`.
 */
return static function (DropdayE2E $e2e): void {
    $productId = $e2e->buyableProduct();
    $original = $e2e->admin('GET', '/api/product/' . $productId)['body']['data']['customFields'] ?? null;

    $e2e->setPluginConfig(['productCustomFields' => 'dropday_e2e_code', 'supplierCustomField' => 'dropday_e2e_supplier']);
    $e2e->admin('PATCH', '/api/product/' . $productId, ['customFields' => array_merge($original ?? [], [
        'dropday_e2e_code' => 'SUP-42',
        'dropday_e2e_supplier' => 'E2E Supplies',
        'dropday_e2e_other' => 'not sent',
    ])]);

    try {
        $e2e->createSendOrderFlow('checkout.order.placed');
        $e2e->placeOrder(1, $productId);

        $line = $e2e->mockRequests('POST', '/orders')[0]['body']['products'][0] ?? [];
        $e2e->assertSame('E2E Supplies', $line['supplier'] ?? null, 'The supplier comes from the chosen custom field.');
        $e2e->assertSame('SUP-42', $line['custom']['dropday_e2e_code'] ?? null, 'The chosen custom field is sent.');
        $e2e->assertTrue(!isset($line['custom']['dropday_e2e_other']), 'Other custom fields are not sent.');
    } finally {
        $e2e->admin('PATCH', '/api/product/' . $productId, ['customFields' => $original]);
    }
};
