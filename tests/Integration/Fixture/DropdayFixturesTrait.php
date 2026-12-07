<?php declare(strict_types=1);

namespace Dropday\Shopware\Tests\Integration\Fixture;

use Doctrine\DBAL\Connection;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\QuantityPriceDefinition;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryStates;
use Shopware\Core\Checkout\Order\OrderStates;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\TestDefaults;

/**
 * Builds products and orders through the DAL, so the tests don't depend on demo data or on the
 * checkout. Works on Shopware 6.5, 6.6 and 6.7.
 *
 * Use together with Shopware's IntegrationTestBehaviour (each test runs in a rolled-back
 * transaction).
 */
trait DropdayFixturesTrait
{
    protected function dropdaySalesChannelId(): string
    {
        $connection = static::getContainer()->get(Connection::class);

        $id = $connection->fetchOne(
            'SELECT LOWER(HEX(id)) FROM sales_channel WHERE id = :id',
            ['id' => Uuid::fromHexToBytes(TestDefaults::SALES_CHANNEL)]
        );

        if (\is_string($id) && $id !== '') {
            return $id;
        }

        return (string) $connection->fetchOne('SELECT LOWER(HEX(id)) FROM sales_channel ORDER BY created_at ASC LIMIT 1');
    }

    protected function dropdayStateId(string $stateMachine, string $state): string
    {
        return (string) static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT LOWER(HEX(s.id))
             FROM state_machine_state s
             INNER JOIN state_machine m ON m.id = s.state_machine_id
             WHERE m.technical_name = :machine AND s.technical_name = :state',
            ['machine' => $stateMachine, 'state' => $state]
        );
    }

    protected function dropdayAnyId(string $table): string
    {
        return (string) static::getContainer()->get(Connection::class)->fetchOne(
            sprintf('SELECT LOWER(HEX(id)) FROM `%s` LIMIT 1', $table)
        );
    }

    /**
     * Sets plugin config values (key without the "DropdayShopware.config." prefix).
     *
     * @param array<string, mixed> $values
     */
    protected function setDropdayConfig(array $values, ?string $salesChannelId = null): void
    {
        $systemConfig = static::getContainer()->get(SystemConfigService::class);

        foreach ($values as $key => $value) {
            $systemConfig->set('DropdayShopware.config.' . $key, $value, $salesChannelId);
        }
    }

    protected function configureDropday(bool $liveMode = false): void
    {
        $this->setDropdayConfig([
            'apiKey' => 'test-api-key',
            'accountId' => '42',
            'baseUrl' => 'https://dropday.test/api/v1',
            'liveMode' => $liveMode,
        ]);
    }

    /**
     * Creates a product and returns its id. Pass any product fields to override the defaults.
     *
     * @param array<string, mixed> $overrides
     */
    protected function createDropdayProduct(array $overrides = []): string
    {
        $id = $overrides['id'] ?? Uuid::randomHex();

        $product = array_replace([
            'id' => $id,
            'productNumber' => 'DD-' . substr($id, -12),
            'stock' => 25,
            'name' => 'Dropday test product',
            'ean' => '8712345678906',
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 24.2, 'net' => 20.0, 'linked' => false]],
            'purchasePrices' => [['currencyId' => Defaults::CURRENCY, 'gross' => 12.1, 'net' => 10.0, 'linked' => false]],
            'tax' => ['id' => Uuid::randomHex(), 'name' => 'Dropday tax', 'taxRate' => 21.0],
            'manufacturer' => ['id' => Uuid::randomHex(), 'name' => 'Acme'],
            'categories' => [['id' => Uuid::randomHex(), 'name' => 'Garden']],
            'active' => true,
        ], $overrides);

        // A null override removes the field, e.g. to let a variant inherit it from its parent.
        $product = array_filter($product, static fn ($value) => $value !== null);

        $this->productRepository()->create([$product], Context::createDefaultContext());

        return $id;
    }

    /**
     * Creates an order and returns its id.
     *
     * Each line is ['productId' => string|null, 'quantity' => int, 'unitPrice' => float,
     * 'label' => string, 'productNumber' => string, 'payload' => array, 'type' => string].
     *
     * @param list<array<string, mixed>> $lines
     * @param array<string, mixed> $overrides order fields
     */
    protected function createDropdayOrder(array $lines, array $overrides = []): string
    {
        $orderId = $overrides['id'] ?? Uuid::randomHex();
        $salesChannelId = $this->dropdaySalesChannelId();
        $countryId = $this->dropdayAnyId('country');
        $salutationId = $this->dropdayAnyId('salutation');
        $billingAddressId = Uuid::randomHex();
        $shippingAddressId = Uuid::randomHex();

        $lineItems = [];
        $total = 0.0;
        foreach (array_values($lines) as $position => $line) {
            $quantity = (int) ($line['quantity'] ?? 1);
            $unitPrice = (float) ($line['unitPrice'] ?? 24.2);
            $lineTotal = $unitPrice * $quantity;
            $total += $lineTotal;
            $productId = $line['productId'] ?? null;

            $lineItems[] = [
                'id' => $line['id'] ?? Uuid::randomHex(),
                'identifier' => $productId ?? Uuid::randomHex(),
                'referencedId' => $productId,
                'productId' => $productId,
                'quantity' => $quantity,
                'type' => $line['type'] ?? LineItem::PRODUCT_LINE_ITEM_TYPE,
                'label' => $line['label'] ?? 'Dropday test product',
                'payload' => $line['payload'] ?? ['productNumber' => $line['productNumber'] ?? 'DD-PAYLOAD'],
                'price' => new CalculatedPrice($unitPrice, $lineTotal, new CalculatedTaxCollection(), new TaxRuleCollection(), $quantity),
                'priceDefinition' => new QuantityPriceDefinition($unitPrice, new TaxRuleCollection(), $quantity),
                'good' => true,
                'position' => $position + 1,
            ];
        }

        $shippingCost = (float) ($overrides['shippingCost'] ?? 4.95);
        unset($overrides['shippingCost']);
        $total += $shippingCost;

        $address = [
            'salutationId' => $salutationId,
            'firstName' => 'Jane',
            'lastName' => 'Doe',
            'street' => 'Keizersgracht 1',
            'zipcode' => '1015 CJ',
            'city' => 'Amsterdam',
            'company' => 'Doe BV',
            'phoneNumber' => '+31 20 123 4567',
            'countryId' => $countryId,
        ];

        $order = array_replace([
            'id' => $orderId,
            'orderNumber' => 'DD' . substr($orderId, -10),
            'orderDateTime' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            'salesChannelId' => $salesChannelId,
            'currencyId' => Defaults::CURRENCY,
            'languageId' => Defaults::LANGUAGE_SYSTEM,
            'currencyFactor' => 1.0,
            'stateId' => $this->dropdayStateId(OrderStates::STATE_MACHINE, OrderStates::STATE_OPEN),
            'billingAddressId' => $billingAddressId,
            'customerComment' => 'Please ring twice',
            'price' => new CartPrice($total, $total, $total - $shippingCost, new CalculatedTaxCollection(), new TaxRuleCollection(), CartPrice::TAX_STATE_GROSS),
            'shippingCosts' => new CalculatedPrice($shippingCost, $shippingCost, new CalculatedTaxCollection(), new TaxRuleCollection()),
            'itemRounding' => ['decimals' => 2, 'interval' => 0.01, 'roundForNet' => true],
            'totalRounding' => ['decimals' => 2, 'interval' => 0.01, 'roundForNet' => true],
            'orderCustomer' => [
                'email' => 'jane.doe@example.com',
                'firstName' => 'Jane',
                'lastName' => 'Doe',
                'salutationId' => $salutationId,
                'customerNumber' => '10001',
            ],
            'addresses' => [
                array_merge($address, ['id' => $billingAddressId]),
                array_merge($address, ['id' => $shippingAddressId]),
            ],
            'deliveries' => [[
                'stateId' => $this->dropdayStateId(OrderDeliveryStates::STATE_MACHINE, OrderDeliveryStates::STATE_OPEN),
                'shippingMethodId' => $this->dropdayAnyId('shipping_method'),
                'shippingOrderAddressId' => $shippingAddressId,
                'shippingCosts' => new CalculatedPrice($shippingCost, $shippingCost, new CalculatedTaxCollection(), new TaxRuleCollection()),
                'shippingDateEarliest' => '2026-12-24 00:00:00',
                'shippingDateLatest' => '2026-12-27 00:00:00',
                'trackingCodes' => [],
            ]],
            'lineItems' => $lineItems,
        ], $overrides);

        static::getContainer()->get('order.repository')->create([$order], Context::createDefaultContext());

        return $orderId;
    }

    protected function productRepository(): EntityRepository
    {
        return static::getContainer()->get('product.repository');
    }
}
