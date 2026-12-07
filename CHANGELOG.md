# Changelog

## 1.2.0

Reliable sending with retries, track and trace, and more order data for Dropday. Tested on Shopware 6.5.8.19, 6.6.10.32 and 6.7.17.0, and checked against the breaking changes of the coming Shopware 6.8.

### Shopware 6.8 preview (forward compatibility)

- Shopware 6.8 is not released yet (planned for 2027), but 6.7 ships its breaking changes behind the major feature flag `v6.8.0.0`. A fourth container (`shop-68`, port 8068) runs the newest 6.7 with that flag on; the tests run against it (`make test-68`, part of `make test`) and in GitHub Actions as a job that may fail. A forward-compatibility check, not 6.8 support. See "Shopware 6.8 preview" in the README.

### Reliable sending

- Retry queue for orders Dropday can't receive right now: every order gets a `dropday_order_sync` row (pending, sending, sent, failed) with attempts, last HTTP code, last error and reference. Network errors, 408, 429 and 5xx are retried by the scheduled task `dropday.retry_pending_orders` with back-off (5 minutes up to 6 hours, at most 25 attempts); other errors fail for good.
- A sent or failed order is never sent again by a flow, so several flows can carry the "Send order to Dropday" action.
- An order Dropday already has (HTTP 409, or a 422 on a duplicate `external_id`) is treated as sent instead of logged as an error.
- Dropday card on the order page (Orders > order > Details): sync status, attempts, sent time or next attempt, last error, and the reference linking to the order in Dropday.
- "Send to Dropday" / "Send to Dropday again" button on that card (needs the order edit privilege): sends the order now, whatever the flows' conditions; asks for confirmation when Dropday already has the order.
- Admin API routes `GET /api/_action/dropday/order/{orderId}/sync` and `POST /api/_action/dropday/order/{orderId}/send`.
- Requests to the Dropday API time out after 15 seconds.

### Track and trace

- A Dropday webhook for `supplier_order.shipped` (installed when the credentials are saved, with an Install/Reinstall button in the plugin configuration, or `bin/console dropday:webhook:install`; deleted on deactivation) delivers shipments to `/api/dropday/webhook/{accountId}`, verified by their HMAC-SHA256 signature. Each shipment adds its tracking code to the order delivery and moves it to "Shipped (partially)" or "Shipped", which sends the customer Shopware's shipping notification. Shipments are listed on the order page.
- New setting "Webhook base URL" for shops whose public URL is not `APP_URL`.

### More order data

- Order lines send the product's tags, categories, properties, variant options and manufacturer as `labels`. Variants use their parent's terms plus their own options.
- Order lines send the product's `height`, `width` and `length` (in centimetres) and `weight` (in kilograms). Variants inherit what they don't set.
- New setting "Order custom fields": order custom fields (e.g. extra checkout fields) to send as the order's `custom` data.
- New setting "Product custom fields": product custom fields to send with each order line as `custom` data.
- New setting "Supplier custom field": the product custom field sent as the order line's `supplier` (Shopware has no supplier of its own).

### Shopware 6.8 readiness

- Service and route definitions moved from XML (`services.xml`, `routes.xml`) to PHP (`services.php`, `routes.php`): Shopware 6.8 no longer loads XML definitions from plugins (6.7 refuses them with the `v6.8.0.0` flag). 6.5, 6.6 and 6.7 load the PHP files too.
- Tests use `EntitySearchResult::getEntities()` before `first()` / `count()`, which 6.8 removes from the search result.
- The end-to-end tests create their own product when the shop has none (the 6.8 preview shop runs without dockware's demo data), and remove it afterwards.
- With these, all PHPUnit tests and end-to-end scenarios pass on the 6.8 preview (6.7.17.0 with `v6.8.0.0`), including the new administration and flows running after the order is saved.

### Fixes

- Variants send the data they inherit from their parent product (brand, category, EAN, image, purchase price) instead of leaving it out.
- A line whose product was deleted keeps the product id as `external_id` instead of switching to the line item id.
- The test connection button shows its loading and result icons (the icon names didn't exist).

### Development

- `DropdayApiClient::sendOrder()` returns a `DropdayResponse` (status, body or transport error) without throwing; `DropdayApiClient` also wraps the webhooks API.
- PHPUnit integration tests and end-to-end tests (checkout -> Flow Builder -> fake Dropday API, webhooks), run in the Shopware 6.5, 6.6 and 6.7 containers with `make test` and in GitHub Actions.
- `make build-admin` rebuilds the administration assets for 6.5/6.6 (webpack) and 6.7 (Vite).
- `bin/upgrade-shopware.sh` upgrades a container in place when dockware's image lags behind the newest Shopware patch.
- The container health check requests the storefront domain (`http://localhost`), so the 6.5 and 6.7 containers report healthy.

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
