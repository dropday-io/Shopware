<?php declare(strict_types=1);

/*
 * Order custom fields chosen under "Order custom fields" are sent as the order's `custom` data.
 * The flow here runs on a later order state ("in progress"), after the field was filled in.
 */
return static function (DropdayE2E $e2e): void {
    $e2e->setPluginConfig(['orderCustomFields' => 'dropday_e2e_gift_message, dropday_e2e_floor']);
    $e2e->createSendOrderFlow('state_enter.order.state.in_progress');

    $order = $e2e->placeOrder();
    $e2e->assertSame(0, count($e2e->mockRequests('POST', '/orders')), 'Not sent when the order is placed.');

    $e2e->admin('PATCH', '/api/order/' . $order['id'], [
        'customFields' => ['dropday_e2e_gift_message' => 'Happy birthday!', 'dropday_e2e_floor' => 3, 'dropday_e2e_other' => 'not sent'],
    ]);
    $e2e->admin('POST', '/api/_action/order/' . $order['id'] . '/state/process');

    $requests = $e2e->mockRequests('POST', '/orders');
    $e2e->assertSame(1, count($requests), 'Sent when the order goes in progress.');
    $e2e->assertSame(
        ['dropday_e2e_gift_message' => 'Happy birthday!', 'dropday_e2e_floor' => 3],
        $requests[0]['body']['custom'] ?? null,
        'Only the chosen custom fields are sent.'
    );
};
