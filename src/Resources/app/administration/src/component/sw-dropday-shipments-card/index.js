import template from './sw-dropday-shipments-card.html.twig';
import './sw-dropday-shipments-card.scss';

/**
 * The shipments Dropday reported for the order (one per supplier), with carrier and tracking
 * link. Shown on the order page only when there are any.
 */
Shopware.Component.register('sw-dropday-shipments-card', {
    template,

    inject: ['dropdayWebhookApiService'],

    props: {
        orderId: {
            type: String,
            required: true,
        },
    },

    data() {
        return {
            shipments: [],
        };
    },

    watch: {
        orderId() {
            this.loadShipments();
        },
    },

    created() {
        this.loadShipments();
    },

    methods: {
        async loadShipments() {
            try {
                this.shipments = (await this.dropdayWebhookApiService.shipments(this.orderId)).shipments ?? [];
            } catch {
                this.shipments = [];
            }
        },

        formatDate(value) {
            return value ? Shopware.Utils.format.date(value, { hour: '2-digit', minute: '2-digit' }) : '';
        },
    },
});
