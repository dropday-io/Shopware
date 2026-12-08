const { ApiService } = Shopware.Classes;

/**
 * Admin API calls for track and trace:
 *   GET  /api/_action/dropday/webhook/status
 *   POST /api/_action/dropday/webhook/install
 *   GET  /api/_action/dropday/order/{orderId}/shipments
 */
class DropdayWebhookApiService extends ApiService {
    constructor(httpClient, loginService, apiEndpoint = 'dropday') {
        super(httpClient, loginService, apiEndpoint);
    }

    status() {
        return this.httpClient
            .get('_action/dropday/webhook/status', { headers: this.getBasicHeaders() })
            .then((response) => ApiService.handleResponse(response));
    }

    install(recreate = false) {
        return this.httpClient
            .post('_action/dropday/webhook/install', { recreate }, { headers: this.getBasicHeaders() })
            .then((response) => ApiService.handleResponse(response));
    }

    shipments(orderId) {
        return this.httpClient
            .get(`_action/dropday/order/${orderId}/shipments`, { headers: this.getBasicHeaders() })
            .then((response) => ApiService.handleResponse(response));
    }
}

export default DropdayWebhookApiService;
