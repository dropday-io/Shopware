<?php declare(strict_types=1);

/*
 * The Dropday card on the order page: an order no flow sent shows "never", "Send to Dropday"
 * sends it, a failure shows the error, and "Send to Dropday again" sends it once more.
 * Exercised through the same Admin API calls the card makes.
 */
return static function (DropdayE2E $e2e): void {
    $order = $e2e->placeOrder();
    $base = '/api/_action/dropday/order/' . $order['id'];

    $status = $e2e->admin('GET', $base . '/sync')['body'];
    $e2e->assertSame('never', $status['status'] ?? null, 'Without a flow the order was never sent.');
    $e2e->assertSame(0, count($e2e->mockRequests('POST', '/orders')), 'Nothing reached Dropday yet.');

    // Dropday refuses it: the card shows the error.
    $e2e->queueMockResponse('POST', '/orders', 422, ['message' => 'Errors', 'errors' => ['shipping_address.postcode' => ['The postcode is invalid.']]]);
    $failed = $e2e->admin('POST', $base . '/send')['body'];
    $e2e->assertSame('failed', $failed['outcome'] ?? null, 'The outcome is failed.');
    $e2e->assertSame('failed', $failed['status'] ?? null, 'The order is marked failed.');
    $e2e->assertTrue(str_contains((string) ($failed['lastError'] ?? ''), 'The postcode is invalid.'), 'The error is shown.');

    // "Send to Dropday" again after fixing the problem.
    $sent = $e2e->admin('POST', $base . '/send')['body'];
    $e2e->assertSame('sent', $sent['status'] ?? null, 'The order is sent.');
    $e2e->assertSame(1, $sent['attempts'] ?? null, 'Attempts start over.');
    $e2e->assertTrue(array_key_exists('lastError', $sent) && $sent['lastError'] === null, 'The old error is cleared.');
    $e2e->assertSame('1000', $sent['reference'] ?? null, 'The reference is returned.');
    $e2e->assertSame('https://dropday.io/dashboard/order/1000', $sent['orderUrl'] ?? null, 'The card links to the order in Dropday.');

    // "Send to Dropday again" on a sent order sends it once more.
    $again = $e2e->admin('POST', $base . '/send')['body'];
    $e2e->assertSame('1001', $again['reference'] ?? null, 'The new reference replaces the old one.');
    $e2e->assertSame(3, count($e2e->mockRequests('POST', '/orders')), 'Three sends reached Dropday.');
};
