# Changelog

## Unreleased

- New setting "Order custom fields": order custom fields (e.g. extra checkout fields) to send as the order's `custom` data. Can differ per sales channel.
- Development: PHPUnit integration tests and an end-to-end smoke test (checkout -> Flow Builder -> fake Dropday API), run in the Shopware 6.5, 6.6 and 6.7 containers with `make test` and in GitHub Actions.
- Development: the container health check now requests the storefront domain (`http://localhost`), so the 6.5 and 6.7 containers report healthy.

## 1.1.0

- Added test connection feature for Dropday API:
  - New console command `dropday:test-connection` with options `--sales-channel` and `--all`
  - "Test connection" button in plugin configuration (Settings > System > Plugins > Dropday)
  - API endpoint `POST /api/_action/dropday/test-connection`
  - New `DropdayApiClient::testConnection()` method

## 1.0.0

- Initial release.
- Custom Flow Builder action "Send order to Dropday" to push orders to the Dropday API.
- Plugin configuration for API key, account ID, live mode, and API base URL.
- Stores the Dropday reference number on the order as a custom field after a successful sync.
