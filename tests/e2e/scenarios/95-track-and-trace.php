<?php declare(strict_types=1);

/*
 * Track and trace: saving the API credentials installs the webhook in Dropday; Dropday's signed
 * supplier_order.shipped delivery adds the tracking code to the order delivery, ships it and
 * makes Shopware send the customer its shipping notification.
 */
return static function (DropdayE2E $e2e): void {
    $url = $e2e->shopUrl . '/api/dropday/webhook/e2e-account';

    // Saving the credentials (done before every scenario) installed the webhook.
    $webhook = $e2e->waitFor(static function () use ($e2e, $url) {
        foreach ($e2e->mock('GET', '/__mock/webhooks')['body'] ?? [] as $webhook) {
            if (($webhook['url'] ?? null) === $url) {
                return $webhook;
            }
        }

        return null;
    });
    $e2e->assertTrue(is_array($webhook), 'Saving the API credentials installs the webhook in Dropday.');
    $e2e->assertSame(['supplier_order.shipped'], $webhook['events'] ?? null, 'The webhook listens to shipments.');

    // The "Install webhook" button: updates the webhook it knows, keeps its secret.
    $status = $e2e->admin('POST', '/api/_action/dropday/webhook/install')['body']['accounts'] ?? [];
    $e2e->assertSame([['accountId' => 'e2e-account', 'installed' => true, 'url' => $url, 'error' => null]], $status, 'The webhook is installed.');
    $e2e->assertSame(1, count($e2e->mock('GET', '/__mock/webhooks')['body'] ?? []), 'Still one webhook in Dropday.');

    $e2e->createSendOrderFlow('checkout.order.placed');
    $order = $e2e->placeOrder();
    $line = $e2e->mockRequests('POST', '/orders')[0]['body']['products'][0] ?? [];
    $email = (string) ($e2e->mockRequests('POST', '/orders')[0]['body']['email'] ?? '');
    $mailsBefore = count($e2e->mailsTo($email));

    $deliver = static function (string $trackingCode, ?string $signWith = null) use ($e2e, $url, $order, $line, $webhook): array {
        $body = json_encode([
            'id' => bin2hex(random_bytes(16)),
            'event' => 'supplier_order.shipped',
            'created_at' => gmdate(DATE_ATOM),
            'data' => [
                'supplier_order_id' => 4711,
                'supplier_id' => 12,
                'supplier_name' => 'E2E Supplier',
                'shipped_at' => gmdate(DATE_ATOM),
                'tracking_code' => $trackingCode,
                'tracking_url' => 'https://tracking.example/' . $trackingCode,
                'carrier' => ['code' => 'dhl', 'name' => 'DHL'],
                'order' => [
                    'external_id' => $order['orderNumber'],
                    'order_lines' => [['external_id' => $line['external_id'], 'reference' => $line['reference'], 'quantity' => $line['quantity']]],
                ],
            ],
        ]);

        return $e2e->rawRequest('POST', $url, $body, [
            'X-Dropday-Event: supplier_order.shipped',
            'X-Dropday-Signature: ' . hash_hmac('sha256', $body, $signWith ?? $webhook['secret']),
        ]);
    };

    $e2e->assertSame(401, $deliver('E2E-TRACK-1', 'wrong-secret')['status'], 'A delivery with a wrong signature is refused.');

    $result = $deliver('E2E-TRACK-1');
    $e2e->assertSame(200, $result['status'], 'The delivery is accepted: ' . json_encode($result['body']));
    $e2e->assertSame('Shipment added.', $result['body']['message'] ?? null, 'The shipment is added.');

    $delivery = $e2e->admin('POST', '/api/search/order-delivery', [
        'filter' => [['type' => 'equals', 'field' => 'orderId', 'value' => $order['id']]],
        'associations' => ['stateMachineState' => []],
    ])['body']['data'][0] ?? [];
    $e2e->assertSame(['E2E-TRACK-1'], $delivery['trackingCodes'] ?? null, 'The tracking code is on the delivery.');
    $e2e->assertSame('shipped', $delivery['stateMachineState']['technicalName'] ?? null, 'The delivery is shipped.');

    $shipments = $e2e->admin('GET', '/api/_action/dropday/order/' . $order['id'] . '/shipments')['body']['shipments'] ?? [];
    $e2e->assertSame('https://tracking.example/E2E-TRACK-1', $shipments[0]['trackingUrl'] ?? null, 'The shipment keeps the tracking link.');
    $e2e->assertSame('DHL', $shipments[0]['carrierName'] ?? null, 'The shipment keeps the carrier.');

    $mails = $e2e->waitFor(static fn () => count($e2e->mailsTo($email)) > $mailsBefore ? $e2e->mailsTo($email) : null);
    $e2e->assertTrue(is_array($mails), 'Shopware sent the customer its shipping notification.');

    $e2e->assertSame('Shipment already added.', $deliver('E2E-TRACK-1')['body']['message'] ?? null, 'A repeated delivery changes nothing.');
};
