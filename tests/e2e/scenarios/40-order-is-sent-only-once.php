<?php declare(strict_types=1);

/*
 * Two flows send the same order (e.g. "order placed" and "payment paid" both have the action):
 * Dropday receives it once, because a sent order is never sent again by a flow.
 */
return static function (DropdayE2E $e2e): void {
    $e2e->createSendOrderFlow('checkout.order.placed');
    $e2e->createSendOrderFlow('checkout.order.placed');

    $order = $e2e->placeOrder();

    $e2e->assertSame(1, count($e2e->mockRequests('POST', '/orders')), 'The order reaches Dropday once.');
    $e2e->assertSame('sent', $e2e->orderSync($order['id'])['status'] ?? null, 'The order is marked as sent.');
};
