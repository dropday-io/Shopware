<?php declare(strict_types=1);

namespace Dropday\Shopware\Tests\Integration\Service;

use Dropday\Shopware\Tests\Integration\DropdayTestCase;
use Dropday\Shopware\Service\OrderPayloadMapper;
use Dropday\Shopware\Tests\Integration\Fixture\OrderLoaderTrait;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Uuid\Uuid;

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
        $stock = $this->productRepository()->search(new Criteria([$productId]), Context::createDefaultContext())->getEntities()->first()?->getStock();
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
        // The product id is still the product that was bought.
        static::assertSame($productId, $line['external_id']);
        static::assertSame('Discontinued lamp', $line['name']);
        static::assertSame('DD-GONE', $line['reference']);
        static::assertArrayNotHasKey('brand', $line);
    }

    public function testVariantInheritsProductDataFromItsParent(): void
    {
        $parentId = $this->createDropdayProduct([
            'productNumber' => 'DD-PARENT',
            'ean' => '8712345678913',
            'manufacturer' => ['name' => 'Parent brand'],
            'categories' => [['name' => 'Parent category']],
        ]);
        $variantId = $this->createDropdayProduct([
            'parentId' => $parentId,
            'productNumber' => 'DD-PARENT.1',
            'name' => null,
            'price' => null,
            'tax' => null,
            'ean' => null,
            'manufacturer' => null,
            'categories' => null,
            'purchasePrices' => null,
            'stock' => 3,
        ]);
        $orderId = $this->createDropdayOrder([['productId' => $variantId, 'payload' => ['productNumber' => 'DD-PARENT.1']]]);

        $line = $this->mapper()->map($this->loadOrderForDropday($orderId), Context::createDefaultContext())['products'][0];

        static::assertSame($variantId, $line['external_id']);
        static::assertSame('DD-PARENT.1', $line['reference']);
        static::assertSame('8712345678913', $line['ean13']);
        static::assertSame('Parent brand', $line['brand']);
        static::assertSame('Parent category', $line['category']);
        static::assertSame(12.1, $line['purchase_price']);
    }

    public function testTagsCategoriesPropertiesAndManufacturerAreSentAsLabels(): void
    {
        $productId = $this->createDropdayProduct([
            'tags' => [['name' => 'Outdoor'], ['name' => 'Sale']],
            'categories' => [['name' => 'Garden'], ['name' => 'Sale']],
            'manufacturer' => ['name' => 'Acme &amp; Sons'],
            'properties' => [['name' => 'Red', 'group' => ['name' => 'Colour']]],
        ]);
        $orderId = $this->createDropdayOrder([['productId' => $productId]]);

        $line = $this->mapper()->map($this->loadOrderForDropday($orderId), Context::createDefaultContext())['products'][0];

        $labels = $line['labels'];
        sort($labels);
        static::assertSame(['Acme & Sons', 'Garden', 'Outdoor', 'Red', 'Sale'], $labels, 'Unique names, HTML entities decoded.');
    }

    public function testVariantLabelsCombineInheritedTermsWithItsOwnOptions(): void
    {
        $sizeGroupId = Uuid::randomHex();
        $sizeM = Uuid::randomHex();
        $sizeXl = Uuid::randomHex();
        $parentId = $this->createDropdayProduct([
            'productNumber' => 'DD-LABEL-PARENT',
            'tags' => [['name' => 'Outdoor']],
            'categories' => [['name' => 'Chairs']],
            'manufacturer' => ['name' => 'Acme'],
            // Like Shopware's variant generator: the parent lists every size as a property.
            'properties' => [
                ['name' => 'Teak', 'group' => ['name' => 'Material']],
                ['id' => $sizeM, 'name' => 'M', 'group' => ['id' => $sizeGroupId, 'name' => 'Size']],
                ['id' => $sizeXl, 'name' => 'XL', 'groupId' => $sizeGroupId],
            ],
        ]);
        $variantId = $this->createDropdayProduct([
            'parentId' => $parentId,
            'productNumber' => 'DD-LABEL-PARENT.M',
            'name' => null,
            'price' => null,
            'tax' => null,
            'manufacturer' => null,
            'categories' => null,
            'options' => [['id' => $sizeM]],
        ]);
        $orderId = $this->createDropdayOrder([['productId' => $variantId]]);

        $labels = $this->mapper()->map($this->loadOrderForDropday($orderId), Context::createDefaultContext())['products'][0]['labels'];
        sort($labels);

        static::assertSame(['Acme', 'Chairs', 'M', 'Outdoor', 'Teak'], $labels, 'Only the bought size, not every size of the parent.');
    }

    public function testLabelOfTheMaximumLengthIsSentWhole(): void
    {
        // Shopware limits these names to 255 characters, Dropday limits labels to 255: the
        // mapper's cut is only a safeguard, so the longest name must pass unchanged.
        $longest = str_repeat('é', 255);
        $productId = $this->createDropdayProduct(['tags' => [['name' => $longest]], 'manufacturer' => null, 'categories' => null]);
        $orderId = $this->createDropdayOrder([['productId' => $productId]]);

        $labels = $this->mapper()->map($this->loadOrderForDropday($orderId), Context::createDefaultContext())['products'][0]['labels'];

        static::assertSame([$longest], $labels);
    }

    public function testProductWithoutTermsHasNoLabels(): void
    {
        $productId = $this->createDropdayProduct(['manufacturer' => null, 'categories' => null]);
        $orderId = $this->createDropdayOrder([['productId' => $productId]]);

        $line = $this->mapper()->map($this->loadOrderForDropday($orderId), Context::createDefaultContext())['products'][0];

        static::assertArrayNotHasKey('labels', $line);
    }

    public function testDimensionsInCentimetresAndWeightInKilograms(): void
    {
        $productId = $this->createDropdayProduct(['height' => 25.0, 'width' => 300.0, 'length' => 452.5, 'weight' => 0.45]);
        $orderId = $this->createDropdayOrder([['productId' => $productId]]);

        $line = $this->mapper()->map($this->loadOrderForDropday($orderId), Context::createDefaultContext())['products'][0];

        static::assertSame(2.5, $line['height']);
        static::assertSame(30.0, $line['width']);
        static::assertSame(45.25, $line['length']);
        static::assertSame(0.45, $line['weight']);
    }

    public function testVariantInheritsDimensionsItDoesNotSet(): void
    {
        $parentId = $this->createDropdayProduct(['productNumber' => 'DD-DIM-PARENT', 'height' => 100.0, 'width' => 200.0, 'length' => 300.0, 'weight' => 2.0]);
        $variantId = $this->createDropdayProduct([
            'parentId' => $parentId,
            'productNumber' => 'DD-DIM-PARENT.1',
            'name' => null,
            'price' => null,
            'tax' => null,
            'manufacturer' => null,
            'categories' => null,
            'weight' => 2.5,
        ]);
        $orderId = $this->createDropdayOrder([['productId' => $variantId]]);

        $line = $this->mapper()->map($this->loadOrderForDropday($orderId), Context::createDefaultContext())['products'][0];

        static::assertSame(10.0, $line['height']);
        static::assertSame(20.0, $line['width']);
        static::assertSame(30.0, $line['length']);
        static::assertSame(2.5, $line['weight'], 'The variant\'s own weight wins.');
    }

    public function testMissingOrZeroDimensionsAreLeftOut(): void
    {
        $productId = $this->createDropdayProduct(['height' => 0.0, 'weight' => 1.2]);
        $orderId = $this->createDropdayOrder([['productId' => $productId]]);

        $line = $this->mapper()->map($this->loadOrderForDropday($orderId), Context::createDefaultContext())['products'][0];

        static::assertArrayNotHasKey('height', $line);
        static::assertArrayNotHasKey('width', $line);
        static::assertArrayNotHasKey('length', $line);
        static::assertSame(1.2, $line['weight']);
    }

    public function testChosenProductCustomFieldsAndSupplierAreSent(): void
    {
        $this->setDropdayConfig([
            'productCustomFields' => 'supplier_code, is_fragile, empty, nested, unknown',
            'supplierCustomField' => 'supplier_name',
        ]);
        $productId = $this->createDropdayProduct(['customFields' => [
            'supplier_code' => 'SUP-1',
            'is_fragile' => true,
            'empty' => '',
            'nested' => ['a' => 1],
            'supplier_name' => ' Acme Supplies ',
            'not_chosen' => 'x',
        ]]);
        $orderId = $this->createDropdayOrder([[
            'productId' => $productId,
            'payload' => ['productNumber' => 'DD-CF', 'options' => [['group' => 'Size', 'option' => 'XL']]],
        ]]);

        $line = $this->mapper()->map($this->loadOrderForDropday($orderId), Context::createDefaultContext())['products'][0];

        static::assertSame('Acme Supplies', $line['supplier']);
        static::assertSame(['supplier_code' => 'SUP-1', 'is_fragile' => 1, 'Size' => 'XL'], $line['custom']);
    }

    public function testVariantInheritsProductCustomFields(): void
    {
        $this->setDropdayConfig(['productCustomFields' => 'supplier_code', 'supplierCustomField' => 'supplier_name']);
        $parentId = $this->createDropdayProduct(['productNumber' => 'DD-CF-PARENT', 'customFields' => ['supplier_code' => 'SUP-P', 'supplier_name' => 'Parent Supplier']]);
        $variantId = $this->createDropdayProduct([
            'parentId' => $parentId,
            'productNumber' => 'DD-CF-PARENT.1',
            'name' => null,
            'price' => null,
            'tax' => null,
            'manufacturer' => null,
            'categories' => null,
        ]);
        $orderId = $this->createDropdayOrder([['productId' => $variantId]]);

        $line = $this->mapper()->map($this->loadOrderForDropday($orderId), Context::createDefaultContext())['products'][0];

        static::assertSame('Parent Supplier', $line['supplier']);
        static::assertSame(['supplier_code' => 'SUP-P'], $line['custom']);
    }

    public function testProductCustomFieldsAreNotSentByDefault(): void
    {
        $productId = $this->createDropdayProduct(['customFields' => ['supplier_code' => 'SUP-1', 'supplier_name' => 'Acme']]);
        $orderId = $this->createDropdayOrder([['productId' => $productId]]);

        $line = $this->mapper()->map($this->loadOrderForDropday($orderId), Context::createDefaultContext())['products'][0];

        static::assertArrayNotHasKey('supplier', $line);
        static::assertArrayNotHasKey('custom', $line);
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
