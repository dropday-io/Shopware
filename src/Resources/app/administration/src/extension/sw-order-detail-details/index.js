import template from './sw-order-detail-details.html.twig';

/**
 * Adds Dropday's cards to the order page (Orders > order > Details), above the custom fields:
 * the order's sync status with the send button, and the shipments Dropday reported.
 * The block exists in Shopware 6.5, 6.6 and 6.7.
 */
Shopware.Component.override('sw-order-detail-details', {
    template,
});
