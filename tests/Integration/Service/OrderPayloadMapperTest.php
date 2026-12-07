<?php declare(strict_types=1);

namespace Dropday\Shopware\Tests\Integration\Service;

use Dropday\Shopware\Tests\Integration\DropdayTestCase;
use Dropday\Shopware\Service\OrderPayloadMapper;
use Dropday\Shopware\Tests\Integration\Fixture\OrderLoaderTrait;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;

class OrderPayloadMapperTest extends DropdayTestCase
{
    use OrderLoaderTrait;

    public function testMapsOrderFieldsAndProductLines(): void
    {
        $productId = $this->createDropdayProduct(['productNumber' => 'DD-MAP-1', 'stock' => 7]);
        $orderId = $this->createDropdayOrder(
            [['productId' => $productId, 'quantity' => 2, 'unitPrice' => 24.2, 'label' => 'Garden chair']],
            ['orderNumber' => 'MAP-10001', 'shippingCost' => 4.95]
        );

        $payload = $this->mapper()->map($this->loadOrderForDropday($orderId), Context::createDefaultContext());

        static::assertSame('MAP-10001', $payload['external_id']);
        static::assertIsString($payload['source']);
        static::assertNotSame('', $payload['source']);
        static::assertSame(53.35, $payload['total']);
        static::assertSame(4.95, $payload['shipping_cost']);
        static::assertSame('jane.doe@example.com', $payload['email']);

        static::assertSame(4.95, $payload['shipping']['cost']);
        static::assertSame('Please ring twice', $payload['shipping']['note']);
        static::assertSame('24-12-2026', $payload['shipping']['delivery_date']);
        static::assertIsString($payload['shipping']['name']);

        $address = $payload['shipping_address'];
        static::assertSame('Jane', $address['first_name']);
        static::assertSame('Doe', $address['last_name']);
        static::assertSame('Doe BV', $address['company_name']);
        static::assertSame('Keizersgracht 1', $address['address1']);
        static::assertSame('1015 CJ', $address['postcode']);
        static::assertSame('Amsterdam', $address['city']);
        static::assertSame('+31 20 123 4567', $address['phone']);
        static::assertArrayHasKey('country', $address);

        static::assertCount(1, $payload['products']);
        $line = $payload['products'][0];
        static::assertSame($productId, $line['external_id']);
        static::assertSame('Garden chair', $line['name']);
        static::assertSame('DD-MAP-1', $line['reference']);
        static::assertSame(2, $line['quantity']);
        static::assertSame(24.2, $line['price']);
        static::assertSame('8712345678906', $line['ean13']);
        // The product's current stock: 6.6+ lower it when the order is written (7 - 2), 6.5 doesn't.
        $stock = $this->productRepository()->search(new Criteria([$productId]), Context::createDefaultContext())->first()?->getStock();
        static::assertContains($stock, [5, 7]);
        static::assertSame($stock, $line['stock_quantity']);
        static::assertSame(12.1, $line['purchase_price']);
        static::assertSame('Acme', $line['brand']);
        static::assertSame('Garden', $line['category']);
    }

    public function testOnlyProductLineItemsAreSent(): void
    {
        $productId = $this->createDropdayProduct();
        $orderId = $this->createDropdayOrder([
            ['productId' => $productId, 'quantity' => 1],
            ['productId' => null, 'type' => LineItem::PROMOTION_LINE_ITEM_TYPE, 'label' => '10% off', 'unitPrice' => -2.42, 'payload' => []],
        ]);

        $payload = $this->mapper()->map($this->loadOrderForDropday($orderId), Context::createDefaultContext());

        static::assertCount(1, $payload['products']);
        static::assertSame($productId, $payload['products'][0]['external_id']);
    }

    public function testVariantOptionsFromThePayloadAreSentAsCustom(): void
    {
        $productId = $this->createDropdayProduct();
        $orderId = $this->createDropdayOrder([[
            'productId' => $productId,
            'payload' => [
                'productNumber' => 'DD-VARIANT',
                'options' => [
                    ['group' => 'Colour', 'option' => 'Red'],
                    ['group' => 'Size', 'option' => 'XL'],
                ],
            ],
        ]]);

        $payload = $this->mapper()->map($this->loadOrderForDropday($orderId), Context::createDefaultContext());

        static::assertSame(['Colour' => 'Red', 'Size' => 'XL'], $payload['products'][0]['custom']);
    }

    public function testDeletedProductFallsBackToTheLineItemPayload(): void
    {
        $productId = $this->createDropdayProduct(['productNumber' => 'DD-GONE']);
        $orderId = $this->createDropdayOrder([[
            'productId' => $productId,
            'label' => 'Discontinued lamp',
            'payload' => ['productNumber' => 'DD-GONE'],
        ]]);
        $this->productRepository()->delete([['id' => $productId]], Context::createDefaultContext());

        $payload = $this->mapper()->map($this->loadOrderForDropday($orderId), Context::createDefaultContext());

        $line = $payload['products'][0];
        // Without the product the line item id is used as external_id.
        static::assertNotSame($productId, $line['external_id']);
        static::assertSame('Discontinued lamp', $line['name']);
        static::assertSame('DD-GONE', $line['reference']);
        static::assertArrayNotHasKey('brand', $line);
    }

    public function testChosenOrderCustomFieldsAreSentAsCustomOrderData(): void
    {
        $this->setDropdayConfig(['orderCustomFields' => ' gift_message, floor,express ,empty, list, unknown, gift_message']);
        $orderId = $this->createDropdayOrder([['productId' => $this->createDropdayProduct()]], [
            'customFields' => [
                'gift_message' => 'Happy birthday!',
                'floor' => 3,
                'express' => true,
                'empty' => '',
                'list' => ['a', 'b'],
                'not_chosen' => 'secret',
            ],
        ]);

        $payload = $this->mapper()->map($this->loadOrderForDropday($orderId), Context::createDefaultContext());

        static::assertSame(['gift_message' => 'Happy birthday!', 'floor' => 3, 'express' => 1], $payload['custom']);
    }

    public function testNoCustomOrderDataWithoutConfiguredFields(): void
    {
        $orderId = $this->createDropdayOrder([['productId' => $this->createDropdayProduct()]], [
            'customFields' => ['gift_message' => 'Happy birthday!'],
        ]);

        $payload = $this->mapper()->map($this->loadOrderForDropday($orderId), Context::createDefaultContext());

        static::assertArrayNotHasKey('custom', $payload);
    }

    public function testOrderCustomFieldsCanBeChosenPerSalesChannel(): void
    {
        $this->setDropdayConfig(['orderCustomFields' => 'gift_message']);
        $this->setDropdayConfig(['orderCustomFields' => 'floor'], $this->dropdaySalesChannelId());
        $orderId = $this->createDropdayOrder([['productId' => $this->createDropdayProduct()]], [
            'customFields' => ['gift_message' => 'Hi', 'floor' => 2],
        ]);

        $payload = $this->mapper()->map($this->loadOrderForDropday($orderId), Context::createDefaultContext());

        static::assertSame(['floor' => 2], $payload['custom']);
    }

    private function mapper(): OrderPayloadMapper
    {
        return static::getContainer()->get(OrderPayloadMapper::class);
    }
}
