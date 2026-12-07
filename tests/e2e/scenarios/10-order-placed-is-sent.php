<?php declare(strict_types=1);

/*
 * A storefront order triggers the "Send order to Dropday" flow action, which posts the order to
 * Dropday and stores the returned reference on the order.
 */
return static function (DropdayE2E $e2e): void {
    $e2e->createSendOrderFlow('checkout.order.placed');

    $order = $e2e->placeOrder(quantity: 2);

    $requests = $e2e->mockRequests('POST', '/orders');
    $e2e->assertSame(1, count($requests), 'Exactly one order should reach Dropday.');

    $request = $requests[0];
    $e2e->assertSame('e2e-api-key', $request['headers']['api-key'] ?? null, 'The api-key header is sent.');
    $e2e->assertSame('e2e-account', $request['headers']['account-id'] ?? null, 'The account-id header is sent.');

    $payload = $request['body'];
    $e2e->assertSame($order['orderNumber'], $payload['external_id'] ?? null, 'external_id is the order number.');
    $e2e->assertSame(true, $payload['test'] ?? null, 'Orders are test orders while live mode is off.');
    $e2e->assertSame('Amsterdam', $payload['shipping_address']['city'] ?? null, 'The shipping address is sent.');
    $e2e->assertTrue(str_starts_with((string) ($payload['email'] ?? ''), 'dropday-e2e+'), 'The customer email is sent.');
    $e2e->assertSame(1, count($payload['products'] ?? []), 'One product line is sent.');
    $e2e->assertSame(2, $payload['products'][0]['quantity'] ?? null, 'The ordered quantity is sent.');
    $e2e->assertTrue(($payload['products'][0]['reference'] ?? '') !== '', 'The product number is sent as reference.');

    $stored = $e2e->getOrder($order['id']);
    $customFields = $stored['attributes']['customFields'] ?? $stored['customFields'] ?? [];
    $e2e->assertSame('1000', $customFields['dropday_reference'] ?? null, 'The Dropday reference is stored on the order.');
};
