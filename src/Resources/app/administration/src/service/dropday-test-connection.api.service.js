const { ApiService } = Shopware.Classes;

/**
 * Thin wrapper around POST /api/_action/dropday/test-connection, following Shopware's
 * standard pattern for calling custom admin API actions (see developer.shopware.com ->
 * Administration -> Add your own service).
 */
class DropdayTestConnectionApiService extends ApiService {
    constructor(httpClient, loginService, apiEndpoint = 'dropday/test-connection') {
        super(httpClient, loginService, apiEndpoint);
    }

    testConnection(salesChannelId = null) {
        const headers = this.getBasicHeaders();

        return this.httpClient
            .post('_action/dropday/test-connection', { salesChannelId }, { headers })
            .then((response) => ApiService.handleResponse(response));
    }
}

export default DropdayTestConnectionApiService;
