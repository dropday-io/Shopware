<?php declare(strict_types=1);

namespace Dropday\Shopware\OrderSync;

use Shopware\Core\Checkout\Order\OrderDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\DateTimeField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IntField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\LongTextField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ReferenceVersionField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;

class DropdayOrderSyncDefinition extends EntityDefinition
{
    public const ENTITY_NAME = 'dropday_order_sync';

    public function getEntityName(): string
    {
        return self::ENTITY_NAME;
    }

    public function getEntityClass(): string
    {
        return DropdayOrderSyncEntity::class;
    }

    public function getCollectionClass(): string
    {
        return DropdayOrderSyncCollection::class;
    }

    protected function getParentDefinitionClass(): ?string
    {
        return null;
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
            (new FkField('order_id', 'orderId', OrderDefinition::class))->addFlags(new Required()),
            (new ReferenceVersionField(OrderDefinition::class))->addFlags(new Required()),
            (new StringField('status', 'status', 16))->addFlags(new Required()),
            new IntField('attempts', 'attempts', 0),
            new DateTimeField('locked_until', 'lockedUntil'),
            new IntField('last_http_code', 'lastHttpCode'),
            new LongTextField('last_error', 'lastError'),
            new StringField('dropday_reference', 'dropdayReference', 64),
            new DateTimeField('sent_at', 'sentAt'),
            new ManyToOneAssociationField('order', 'order_id', OrderDefinition::class, 'id', false),
        ]);
    }
}
