const { ApiService } = Shopware.Classes;

/**
 * Admin API calls behind the Dropday card on the order page:
 *   GET  /api/_action/dropday/order/{orderId}/sync
 *   POST /api/_action/dropday/order/{orderId}/send
 */
class DropdayOrderSyncApiService extends ApiService {
    constructor(httpClient, loginService, apiEndpoint = 'dropday') {
        super(httpClient, loginService, apiEndpoint);
    }

    getSync(orderId) {
        return this.httpClient
            .get(`_action/dropday/order/${orderId}/sync`, { headers: this.getBasicHeaders() })
            .then((response) => ApiService.handleResponse(response));
    }

    send(orderId) {
        return this.httpClient
            .post(`_action/dropday/order/${orderId}/send`, {}, { headers: this.getBasicHeaders() })
            .then((response) => ApiService.handleResponse(response));
    }
}

export default DropdayOrderSyncApiService;
