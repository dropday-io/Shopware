<?php declare(strict_types=1);

namespace Dropday\Shopware\Tests\Integration\Fixture;

use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;

/**
 * Loads an order with the associations SendOrderToDropdayAction loads before mapping it.
 */
trait OrderLoaderTrait
{
    protected function loadOrderForDropday(string $orderId): OrderEntity
    {
        $criteria = new Criteria([$orderId]);
        $criteria->addAssociation('lineItems');
        $criteria->addAssociation('orderCustomer');
        $criteria->addAssociation('salesChannel');
        $criteria->addAssociation('deliveries.shippingMethod');
        $criteria->addAssociation('deliveries.shippingOrderAddress.country');
        $criteria->addAssociation('deliveries.shippingOrderAddress.countryState');

        $order = static::getContainer()->get('order.repository')
            ->search($criteria, Context::createDefaultContext())
            ->getEntities()
            ->first();

        static::assertInstanceOf(OrderEntity::class, $order);

        return $order;
    }
}
