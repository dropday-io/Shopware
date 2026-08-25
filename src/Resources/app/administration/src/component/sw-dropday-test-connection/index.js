import template from './sw-dropday-test-connection.html.twig';
import './sw-dropday-test-connection.scss';

Shopware.Component.register('sw-dropday-test-connection', {
    template,

    inject: ['dropdayTestConnectionApiService'],

    data() {
        return {
            isLoading: false,
            result: null,
        };
    },

    computed: {
        // Present only when editing a sales-channel-specific config override; null on the
        // global default config screen, which is what the API treats as "no override".
        salesChannelId() {
            return this.$route.params.id || null;
        },
    },

    methods: {
        async onTestConnection() {
            this.isLoading = true;
            this.result = null;

            try {
                this.result = await this.dropdayTestConnectionApiService.testConnection(this.salesChannelId);
            } catch (error) {
                this.result = {
                    success: false,
                    message: error.response?.data?.message || error.message || 'Unknown error',
                };
            } finally {
                this.isLoading = false;
            }
        },
    },
});
