import template from './sw-order-detail-details.html.twig';

/**
 * Adds Dropday's shipments to the order page (Orders > order > Details), above the custom
 * fields. The block exists in Shopware 6.5, 6.6 and 6.7.
 */
Shopware.Component.override('sw-order-detail-details', {
    template,
});
