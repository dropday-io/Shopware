import template from './sw-dropday-webhook.html.twig';
import './sw-dropday-webhook.scss';

/**
 * Track and trace status in the plugin configuration: whether the Dropday webhook is installed
 * for each configured Dropday account, with a button to install it, or to replace it (e.g.
 * after rotating its secret in Dropday).
 */
Shopware.Component.register('sw-dropday-webhook', {
    template,

    inject: ['dropdayWebhookApiService'],

    data() {
        return {
            accounts: [],
            isLoading: false,
            isInstalling: false,
            loadError: null,
        };
    },

    computed: {
        anyInstalled() {
            return this.accounts.some((account) => account.installed);
        },

        buttonLabel() {
            return this.anyInstalled
                ? this.$tc('sw-dropday-webhook.buttonReinstall')
                : this.$tc('sw-dropday-webhook.buttonInstall');
        },
    },

    created() {
        this.loadStatus();
    },

    methods: {
        async loadStatus() {
            this.isLoading = true;
            this.loadError = null;

            try {
                this.accounts = (await this.dropdayWebhookApiService.status()).accounts ?? [];
            } catch (error) {
                this.loadError = this.errorMessage(error);
            } finally {
                this.isLoading = false;
            }
        },

        async onInstall() {
            this.isInstalling = true;
            this.loadError = null;

            try {
                this.accounts = (await this.dropdayWebhookApiService.install(this.anyInstalled)).accounts ?? [];
            } catch (error) {
                this.loadError = this.errorMessage(error);
            } finally {
                this.isInstalling = false;
            }
        },

        errorMessage(error) {
            return error?.response?.data?.errors?.[0]?.detail || error?.message || 'Unknown error';
        },
    },
});
