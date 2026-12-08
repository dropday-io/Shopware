<?php declare(strict_types=1);

namespace Dropday\Shopware\Shipment;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;

/**
 * @extends EntityCollection<DropdayShipmentEntity>
 */
class DropdayShipmentCollection extends EntityCollection
{
    protected function getExpectedClass(): string
    {
        return DropdayShipmentEntity::class;
    }
}
