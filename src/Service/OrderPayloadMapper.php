<?php declare(strict_types=1);

namespace Dropday\Shopware\Service;

use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressEntity;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Builds a Dropday "create order" payload (https://docs.dropday.io/orders/docs/) from a
 * fully loaded Shopware OrderEntity.
 */
class OrderPayloadMapper
{
    private const MAX_LABEL_LENGTH = 255;

    private const CONFIG_DOMAIN = 'DropdayShopware.config.';

    public function __construct(
        private readonly EntityRepository $productRepository,
        private readonly SystemConfigService $systemConfigService,
    ) {
    }

    public function map(OrderEntity $order, Context $context): array
    {
        $delivery = $order->getDeliveries()?->first();
        $shippingAddress = $delivery?->getShippingOrderAddress();
        $shippingMethod = $delivery?->getShippingMethod();

        $payload = [
            'external_id' => (string) $order->getOrderNumber(),
            'source' => $order->getSalesChannel()?->getName() ?? 'Shopware',
            'total' => round((float) $order->getAmountTotal(), 2),
            'shipping_cost' => round($this->shippingCost($order), 2),
            'shipping' => [
                'name' => $this->translated($shippingMethod, 'getName') ?? '',
                'description' => $this->translated($shippingMethod, 'getDescription') ?? '',
                'cost' => round($this->shippingCost($order), 2),
                'note' => (string) ($order->getCustomerComment() ?? ''),
                'delivery_date' => $delivery?->getShippingDateEarliest()?->format('d-m-Y') ?? '',
            ],
            'email' => $order->getOrderCustomer()?->getEmail() ?? '',
            'shipping_address' => $this->mapAddress($shippingAddress),
            'products' => $this->mapProducts($order, $context),
        ];

        $custom = $this->orderCustomData($order);
        if ($custom !== []) {
            $payload['custom'] = $custom;
        }

        return $payload;
    }

    /**
     * The order custom fields chosen in the plugin configuration ("Order custom fields"), as
     * Dropday's order-level `custom` data.
     * Only scalar values are sent; booleans as 0/1; empty values are left out.
     *
     * @return array<string, string|int|float>
     */
    private function orderCustomData(OrderEntity $order): array
    {
        $keys = $this->configuredKeys('orderCustomFields', $order->getSalesChannelId());
        $customFields = $order->getCustomFields() ?? [];

        $custom = [];
        foreach ($keys as $key) {
            $value = $customFields[$key] ?? null;
            if (\is_bool($value)) {
                $custom[$key] = (int) $value;
            } elseif (\is_scalar($value) && $value !== '') {
                $custom[$key] = $value;
            }
        }

        return $custom;
    }

    /**
     * A comma-separated list from the plugin configuration, trimmed and without empty entries.
     *
     * @return list<string>
     */
    private function configuredKeys(string $configKey, ?string $salesChannelId): array
    {
        $value = $this->systemConfigService->getString(self::CONFIG_DOMAIN . $configKey, $salesChannelId);

        return array_values(array_unique(array_filter(array_map('trim', explode(',', $value)), static fn (string $key) => $key !== '')));
    }

    private function shippingCost(OrderEntity $order): float
    {
        $total = 0.0;

        foreach ($order->getDeliveries() ?? [] as $orderDelivery) {
            $total += (float) $orderDelivery->getShippingCosts()->getTotalPrice();
        }

        return $total;
    }

    private function mapAddress(?OrderAddressEntity $address): array
    {
        if ($address === null) {
            return [];
        }

        $mapped = [
            'first_name' => $address->getFirstName(),
            'last_name' => $address->getLastName(),
            'company_name' => $address->getCompany(),
            'address1' => trim($address->getStreet()),
            'address2' => $address->getAdditionalAddressLine1(),
            'postcode' => $address->getZipcode(),
            'city' => $address->getCity(),
            'country' => $this->translated($address->getCountry(), 'getName') ?? $address->getCountry()?->getIso() ?? '',
            'phone' => $address->getPhoneNumber(),
        ];

        $state = $address->getCountryState();
        if ($state !== null) {
            $mapped['state'] = $this->translated($state, 'getName');
        }

        return array_filter($mapped, static fn ($value) => $value !== null && $value !== '');
    }

    private function mapProducts(OrderEntity $order, Context $context): array
    {
        $lineItems = $order->getLineItems();
        if ($lineItems === null) {
            return [];
        }

        $productLineItems = $lineItems->filter(
            static fn (OrderLineItemEntity $lineItem) => $lineItem->getType() === 'product'
        );

        $productIds = array_values(array_unique(array_filter(
            $productLineItems->map(static fn (OrderLineItemEntity $lineItem) => $lineItem->getProductId())
        )));

        $products = $this->loadProducts($productIds, $context);

        $salesChannelId = $order->getSalesChannelId();
        $customFieldKeys = $this->configuredKeys('productCustomFields', $salesChannelId);
        $supplierField = trim($this->systemConfigService->getString(self::CONFIG_DOMAIN . 'supplierCustomField', $salesChannelId));

        $result = [];
        foreach ($productLineItems as $lineItem) {
            $result[] = $this->mapProductLine(
                $lineItem,
                $productIds !== [] ? $products->get((string) $lineItem->getProductId()) : null,
                $customFieldKeys,
                $supplierField
            );
        }

        return $result;
    }

    /**
     * @param list<string> $customFieldKeys product custom fields to send as custom data
     */
    private function mapProductLine(OrderLineItemEntity $lineItem, ?ProductEntity $product, array $customFieldKeys = [], string $supplierField = ''): array
    {
        $payload = $lineItem->getPayload() ?? [];

        $line = [
            // The product bought; referencedId keeps it after the product was deleted.
            'external_id' => (string) ($lineItem->getProductId() ?? $lineItem->getReferencedId() ?? $lineItem->getId()),
            'name' => (string) $lineItem->getLabel(),
            'reference' => $product?->getProductNumber() ?? (string) ($payload['productNumber'] ?? ''),
            'quantity' => $lineItem->getQuantity(),
            'price' => round((float) ($lineItem->getPrice()?->getUnitPrice() ?? 0.0), 2),
        ];

        if ($product !== null) {
            if (!empty($product->getEan())) {
                $line['ean13'] = $product->getEan();
            }

            if ($product->getStock() !== null) {
                $line['stock_quantity'] = $product->getStock();
            }

            $purchasePrice = $product->getPurchasePrices()?->first()?->getGross();
            if ($purchasePrice !== null) {
                $line['purchase_price'] = round((float) $purchasePrice, 2);
            }

            $cover = $product->getCover()?->getMedia();
            if ($cover !== null && $cover->getUrl()) {
                $line['image_url'] = $cover->getUrl();
            }

            $manufacturerName = $this->translated($product->getManufacturer(), 'getName');
            if ($manufacturerName) {
                $line['brand'] = $manufacturerName;
            }

            $category = $product->getCategories()?->first();
            $categoryName = $this->translated($category, 'getName');
            if ($categoryName) {
                $line['category'] = $categoryName;
            }

            $labels = $this->labels($product);
            if ($labels !== []) {
                $line['labels'] = $labels;
            }

            $line = array_merge($line, $this->dimensions($product));
        }

        $productCustomFields = $product !== null ? $this->productCustomFields($product) : [];

        if ($supplierField !== '') {
            $supplier = $productCustomFields[$supplierField] ?? null;
            if (is_scalar($supplier) && !\is_bool($supplier) && trim((string) $supplier) !== '') {
                $line['supplier'] = trim((string) $supplier);
            }
        }

        $custom = array_merge(
            $this->scalarValues($productCustomFields, $customFieldKeys),
            $this->mapCustomOptions($payload)
        );
        if ($custom !== []) {
            $line['custom'] = $custom;
        }

        return $line;
    }

    /**
     * The product's tags, categories, manufacturer, properties and variant options as order line
     * labels. A variant uses its parent's tags, categories and properties when it has none of
     * its own; of the property
     * groups that make up the variant (e.g. size), only the variant's own option is sent, not
     * every size of the parent.
     *
     * @return list<string>
     */
    private function labels(ProductEntity $product): array
    {
        $variantGroupIds = [];
        foreach ($product->getOptions() ?? [] as $option) {
            $variantGroupIds[$option->getGroupId()] = true;
        }

        $names = [];
        foreach ([$product->getTags(), $product->getCategories()] as $collection) {
            foreach ($collection ?? [] as $entity) {
                $names[] = $this->translated($entity, 'getName');
            }
        }
        foreach ($product->getProperties() ?? [] as $property) {
            if (!isset($variantGroupIds[$property->getGroupId()])) {
                $names[] = $this->translated($property, 'getName');
            }
        }
        foreach ($product->getOptions() ?? [] as $option) {
            $names[] = $this->translated($option, 'getName');
        }
        $names[] = $this->translated($product->getManufacturer(), 'getName');

        $labels = [];
        foreach ($names as $name) {
            if ($name === null) {
                continue;
            }

            // Dropday rejects labels longer than 255 characters.
            $label = mb_substr(trim(html_entity_decode($name, \ENT_QUOTES | \ENT_HTML5, 'UTF-8')), 0, self::MAX_LABEL_LENGTH);
            if ($label !== '' && !\in_array($label, $labels, true)) {
                $labels[] = $label;
            }
        }

        return $labels;
    }

    /**
     * Height, width and length in centimetres and weight in kilograms. Shopware stores
     * dimensions in millimetres. Dropday doesn't
     * document units; its examples (height 2.5, width 30, weight 0.45) fit cm and kg. Values
     * a product doesn't have are left out.
     *
     * @return array<string, float>
     */
    private function dimensions(ProductEntity $product): array
    {
        $values = [
            'height' => $product->getHeight() !== null ? $product->getHeight() / 10 : null,
            'width' => $product->getWidth() !== null ? $product->getWidth() / 10 : null,
            'length' => $product->getLength() !== null ? $product->getLength() / 10 : null,
            'weight' => $product->getWeight(),
        ];

        $dimensions = [];
        foreach ($values as $key => $value) {
            if ($value !== null && $value > 0) {
                $dimensions[$key] = round((float) $value, 3);
            }
        }

        return $dimensions;
    }

    /**
     * The product's custom fields in the order's language, with fallback to the default language
     * and to the parent product (for a variant without own custom fields).
     *
     * @return array<string, mixed>
     */
    private function productCustomFields(ProductEntity $product): array
    {
        $customFields = $product->getTranslation('customFields') ?? $product->getCustomFields();

        return \is_array($customFields) ? $customFields : [];
    }

    /**
     * The chosen keys' values that Dropday can take as custom data: scalars, booleans as 0/1,
     * without empty values.
     *
     * @param array<string, mixed> $values
     * @param list<string> $keys
     *
     * @return array<string, string|int|float>
     */
    private function scalarValues(array $values, array $keys): array
    {
        $result = [];
        foreach ($keys as $key) {
            $value = $values[$key] ?? null;
            if (\is_bool($value)) {
                $result[$key] = (int) $value;
            } elseif (\is_scalar($value) && $value !== '') {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    private function mapCustomOptions(array $payload): array
    {
        $custom = [];

        foreach ($payload['options'] ?? [] as $option) {
            if (isset($option['group'], $option['option'])) {
                $custom[(string) $option['group']] = (string) $option['option'];
            }
        }

        return $custom;
    }

    private function loadProducts(array $productIds, Context $context): EntityCollection
    {
        if ($productIds === []) {
            return new EntityCollection([]);
        }

        $criteria = new Criteria($productIds);
        $criteria->addAssociation('manufacturer');
        $criteria->addAssociation('categories');
        $criteria->addAssociation('cover.media');
        $criteria->addAssociation('purchasePrices');
        $criteria->addAssociation('tags');
        $criteria->addAssociation('properties');
        $criteria->addAssociation('options');

        // Variants inherit what they don't set themselves (manufacturer, categories, EAN, cover,
        // purchase price, ...) from their parent only when inheritance is considered.
        return $context->enableInheritance(
            fn (Context $inheritanceContext) => $this->productRepository->search($criteria, $inheritanceContext)->getEntities()
        );
    }

    /**
     * @param object|null $entity
     */
    private function translated(?object $entity, string $getter): ?string
    {
        if ($entity === null || !method_exists($entity, $getter)) {
            return null;
        }

        $value = $entity->$getter();

        return $value !== null && $value !== '' ? (string) $value : null;
    }
}
