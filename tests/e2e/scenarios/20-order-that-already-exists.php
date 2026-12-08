<?php declare(strict_types=1);

/*
 * Dropday answers that it already has the order (409): the plugin treats it as sent and stores
 * the reference Dropday returned.
 */
return static function (DropdayE2E $e2e): void {
    $e2e->createSendOrderFlow('checkout.order.placed');
    $e2e->queueMockResponse('POST', '/orders', 409, ['message' => 'Order already exists', 'reference' => 555]);

    $order = $e2e->placeOrder();

    $e2e->assertSame(1, count($e2e->mockRequests('POST', '/orders')), 'The order is sent once.');

    $stored = $e2e->getOrder($order['id']);
    $customFields = $stored['attributes']['customFields'] ?? $stored['customFields'] ?? [];
    $e2e->assertSame('555', $customFields['dropday_reference'] ?? null, 'The reference from the 409 answer is stored.');
};
