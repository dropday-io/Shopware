<?php declare(strict_types=1);

namespace Dropday\Shopware\OrderSync;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;

/**
 * @extends EntityCollection<DropdayOrderSyncEntity>
 */
class DropdayOrderSyncCollection extends EntityCollection
{
    protected function getExpectedClass(): string
    {
        return DropdayOrderSyncEntity::class;
    }
}
