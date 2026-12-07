<?php declare(strict_types=1);

namespace Dropday\Shopware\Shipment;

use Shopware\Core\Checkout\Order\OrderDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\DateTimeField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IntField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ReferenceVersionField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;

class DropdayShipmentDefinition extends EntityDefinition
{
    public const ENTITY_NAME = 'dropday_shipment';

    public function getEntityName(): string
    {
        return self::ENTITY_NAME;
    }

    public function getEntityClass(): string
    {
        return DropdayShipmentEntity::class;
    }

    public function getCollectionClass(): string
    {
        return DropdayShipmentCollection::class;
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
            (new FkField('order_id', 'orderId', OrderDefinition::class))->addFlags(new Required()),
            (new ReferenceVersionField(OrderDefinition::class))->addFlags(new Required()),
            new IdField('order_delivery_id', 'orderDeliveryId'),
            (new IntField('supplier_order_id', 'supplierOrderId', 0))->addFlags(new Required()),
            new StringField('supplier_name', 'supplierName'),
            new StringField('tracking_code', 'trackingCode'),
            new StringField('tracking_url', 'trackingUrl', 2048),
            new StringField('carrier_code', 'carrierCode', 64),
            new StringField('carrier_name', 'carrierName'),
            new JsonField('items', 'items'),
            new DateTimeField('shipped_at', 'shippedAt'),
            new ManyToOneAssociationField('order', 'order_id', OrderDefinition::class, 'id', false),
        ]);
    }
}
