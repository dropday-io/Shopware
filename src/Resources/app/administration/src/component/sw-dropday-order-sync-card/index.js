import template from './sw-dropday-order-sync-card.html.twig';
import './sw-dropday-order-sync-card.scss';

// Shopware 6.7 renders sw-alert as the Meteor mt-banner, which names its variants differently.
const USES_METEOR_BANNER = (() => {
    const [major, minor] = String(Shopware.Context.app.config.version ?? '').split('.').map(Number);

    return major > 6 || (major === 6 && minor >= 7);
})();

const STATUS_VARIANTS = {
    never: 'neutral',
    pending: 'warning',
    sending: 'info',
    sent: 'success',
    failed: 'danger',
};

/**
 * The order's Dropday status on the order page (Orders > order > Details), with a button to
 * send the order now: "Send to Dropday" when it was never sent, "Send to Dropday again"
 * otherwise (with a confirmation when Dropday already has it).
 */
Shopware.Component.register('sw-dropday-order-sync-card', {
    template,

    inject: ['dropdayOrderSyncApiService', 'acl'],

    mixins: [Shopware.Mixin.getByName('notification')],

    props: {
        orderId: {
            type: String,
            required: true,
        },
    },

    data() {
        return {
            sync: null,
            isLoading: false,
            isSending: false,
            showConfirmModal: false,
        };
    },

    computed: {
        status() {
            return this.sync?.status ?? 'never';
        },

        statusVariant() {
            return STATUS_VARIANTS[this.status] ?? 'neutral';
        },

        statusLabel() {
            return this.$tc(`sw-dropday-order-sync.status.${this.status}`);
        },

        buttonLabel() {
            return this.status === 'never'
                ? this.$tc('sw-dropday-order-sync.buttonSend')
                : this.$tc('sw-dropday-order-sync.buttonSendAgain');
        },

        canSend() {
            return this.acl.can('order.editor');
        },

        isBeingSent() {
            return this.status === 'sending';
        },

        errorVariant() {
            if (this.status === 'failed') {
                return USES_METEOR_BANNER ? 'critical' : 'error';
            }

            return USES_METEOR_BANNER ? 'attention' : 'warning';
        },
    },

    watch: {
        orderId() {
            this.loadSync();
        },
    },

    created() {
        this.loadSync();
    },

    methods: {
        async loadSync() {
            this.isLoading = true;

            try {
                this.sync = await this.dropdayOrderSyncApiService.getSync(this.orderId);
            } catch (error) {
                this.sync = null;
                this.createNotificationError({ message: this.errorMessage(error) });
            } finally {
                this.isLoading = false;
            }
        },

        onSendClick() {
            if (this.status === 'sent') {
                this.showConfirmModal = true;

                return;
            }

            this.send();
        },

        onConfirmResend() {
            this.showConfirmModal = false;
            this.send();
        },

        onCloseModal() {
            this.showConfirmModal = false;
        },

        async send() {
            this.isSending = true;

            try {
                const result = await this.dropdayOrderSyncApiService.send(this.orderId);
                this.sync = result;
                this.notifyOutcome(result);
            } catch (error) {
                this.createNotificationError({ message: this.errorMessage(error) });
            } finally {
                this.isSending = false;
            }
        },

        notifyOutcome(result) {
            if (result.outcome === 'sent') {
                this.createNotificationSuccess({ message: this.$tc('sw-dropday-order-sync.notificationSent') });
            } else if (result.outcome === 'retry') {
                this.createNotificationWarning({ message: this.$tc('sw-dropday-order-sync.notificationRetry') });
            } else if (result.outcome === 'not_claimed') {
                this.createNotificationInfo({ message: this.$tc('sw-dropday-order-sync.notificationBusy') });
            } else {
                this.createNotificationError({ message: this.$tc('sw-dropday-order-sync.notificationFailed') });
            }
        },

        formatDate(value) {
            if (!value) {
                return '';
            }

            return Shopware.Utils.format.date(value, {
                hour: '2-digit',
                minute: '2-digit',
            });
        },

        errorMessage(error) {
            return error?.response?.data?.errors?.[0]?.detail || error?.message || this.$tc('sw-dropday-order-sync.notificationFailed');
        },
    },
});
