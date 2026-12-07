# Changelog

## Unreleased

- **Shopware 6.8 preview**: a fourth container (`shop-68`, port 8068) runs the newest Shopware 6.7 with the `v6.8.0.0` major feature flag, which switches on the breaking changes of 6.8 (not released yet, planned for 2027). The tests run against it (`make test-68`, part of `make test`) and in GitHub Actions as a job that may fail. A forward-compatibility check, not 6.8 support.
- Development: `bin/upgrade-shopware.sh` upgrades a container in place when dockware's image lags behind the newest Shopware patch.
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
