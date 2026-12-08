<?php declare(strict_types=1);

/*
 * Dropday is down when the order is placed (503): the order waits in the retry queue and the
 * scheduled task "dropday.retry_pending_orders" sends it once it is due.
 */
return static function (DropdayE2E $e2e): void {
    $e2e->createSendOrderFlow('checkout.order.placed');
    $e2e->queueMockResponse('POST', '/orders', 503, ['message' => 'Maintenance']);

    $order = $e2e->placeOrder();

    $sync = $e2e->orderSync($order['id']);
    $e2e->assertSame('pending', $sync['status'] ?? null, 'The order waits for a retry.');
    $e2e->assertSame(1, $sync['attempts'] ?? null, 'One attempt was made.');
    $e2e->assertSame(503, $sync['lastHttpCode'] ?? null, 'The last HTTP code is kept.');
    $e2e->assertTrue(($sync['lockedUntil'] ?? null) !== null, 'The next attempt is scheduled.');

    // Make the retry due now instead of in 5 minutes, then run the scheduled task.
    $e2e->admin('PATCH', '/api/dropday-order-sync/' . $sync['id'], ['lockedUntil' => null]);
    $e2e->console('scheduled-task:register');
    $e2e->console('scheduled-task:run-single dropday.retry_pending_orders');

    $requests = $e2e->mockRequests('POST', '/orders');
    $e2e->assertSame(2, count($requests), 'The order is sent again by the scheduled task.');
    $e2e->assertSame($order['orderNumber'], $requests[1]['body']['external_id'] ?? null, 'The retried order is the same order.');

    $sync = $e2e->orderSync($order['id']);
    $e2e->assertSame('sent', $sync['status'] ?? null, 'The order is sent after the retry.');
    $e2e->assertSame(2, $sync['attempts'] ?? null, 'Two attempts in total.');
    $e2e->assertSame('1000', $sync['dropdayReference'] ?? null, 'The reference is stored.');
};
