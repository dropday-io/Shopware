# Changelog

## Unreleased

- New setting "Product custom fields": product custom fields to send with each order line as `custom` data.
- New setting "Supplier custom field": the product custom field sent as the order line's `supplier` (Shopware has no supplier of its own).
- Fix: variants now send the data they inherit from their parent product (brand, category, EAN, image, purchase price) instead of leaving it out.
- Fix: a line whose product was deleted keeps the product id as `external_id` instead of switching to the line item id.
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
