# Dropday for Shopware

Official Dropday plugin for [Shopware 6](https://www.shopware.com) — [Dropday](https://dropday.io) · [API docs](https://docs.dropday.io)

Send orders to dropshipping suppliers and track fulfilment status from your Shopware store. **Dropday** is an order automation platform that connects your store to dropshipping suppliers: you push an order through the API, Dropday routes it to the right supplier, handles the fulfilment flow, and keeps you updated on status.

The plugin uses Shopware's native extension points, so it fits into your order process without custom code.

## Requirements

- PHP 8.1+
- Shopware 6.5, 6.6, or 6.7
- Shopware 6.8 is not released yet (planned for 2027). The plugin is checked against its breaking changes ahead of time, see [Shopware 6.8 preview](#shopware-68-preview).

## Installation

```bash
composer require dropday-io/shopware
bin/console plugin:refresh
bin/console plugin:install --activate DropdayShopware
bin/console cache:clear
```

Or upload/extract the plugin into `custom/plugins/DropdayShopware` and install it from **Settings > System > Plugins** in the administration.

## Configuration

Go to **Settings > System > Plugins > Dropday** and fill in:

| Field | Description |
|---|---|
| Live mode | When disabled, orders are sent flagged as `test: true` — Dropday validates them but does not route them to a real supplier. |
| Account ID | From your Dropday account settings. |
| API key | From your Dropday account settings. |
| API base URL | Defaults to `https://dropday.io/api/v1`. Only change this to point at a staging environment. |

These settings can also be configured per sales channel, since Shopware's system config supports sales-channel-specific overrides.

## Choosing when orders are sent (Flow Builder)

Instead of a fixed list of order statuses in its configuration, the plugin registers a **custom Flow Builder action**: *"Send order to Dropday"*. You decide in Flow Builder when an order is sent.

To wire it up:

1. Go to **Settings > Shop > Flow Builder** and create a new flow.
2. Choose a trigger, e.g. `Order transaction state changed` → `Paid` (orders are sent once they are paid), or `Order state changed` → `Done`, or any other trigger/condition combination you need.
3. Add the **"Send order to Dropday"** action.
4. Save and activate the flow.

You can add conditions (e.g. only for a specific sales channel, minimum order value, shipping country), combine multiple triggers, or attach additional actions (tagging, emails) to the same flow.

## What gets sent

On trigger, the order is mapped to the [Dropday "create order"](https://docs.dropday.io/orders/docs/) payload:

| Dropday field | Shopware source |
|---|---|
| `external_id` | Order number |
| `source` | Sales channel name |
| `total` | Order total |
| `shipping_cost` / `shipping.cost` | Sum of delivery shipping costs |
| `shipping.name` / `shipping.description` | Shipping method name/description |
| `shipping.note` | Customer comment |
| `shipping.delivery_date` | Earliest shipping date of the delivery |
| `email` | Order customer's email |
| `shipping_address.*` | Order delivery's shipping address (name, company, street, zip, city, state, country, phone) |
| `products[].external_id` | Product ID |
| `products[].name` | Line item label |
| `products[].reference` | Product number (SKU) |
| `products[].quantity` / `price` | Line item quantity / unit price |
| `products[].ean13` | Product EAN |
| `products[].stock_quantity` | Product stock |
| `products[].purchase_price` | Product purchase price |
| `products[].image_url` | Product cover image URL |
| `products[].brand` | Manufacturer name |
| `products[].category` | First assigned category name |
| `products[].custom` | Variant option group/option pairs, if any |
| `test` | `true` whenever Live mode is disabled |

After a successful call, the Dropday reference number returned by the API is stored on the order as a custom field (**Dropday > Dropday reference**, visible in the order detail's custom fields tab), so support staff can cross-reference orders without leaving Shopware.

## Error handling

Failures are logged (Dropday validation errors, transport errors, missing credentials) via Shopware's default logger and do not interrupt the rest of the flow sequence, so a failure never blocks the checkout or the order process.

## API client

`Dropday\Shopware\Api\DropdayApiClient` wraps the Dropday API (`createOrder`, `getOrders`, `getOrder`, `getProducts`) with Symfony's HTTP client, for custom integrations. The Flow Builder action uses it, so no custom code is needed to start sending orders.

## Local demo environment

Spin up full Shopware 6 demos with this plugin installed and activated using [dockware](https://dockware.io) — one container per supported major version (6.5, 6.6, 6.7), plus a [Shopware 6.8 preview](#shopware-68-preview), running concurrently on their own ports so the plugin can be exercised against all of them without switching versions:

```bash
cp .env.example .env   # optional: set Dropday credentials
make up
```

| Version | Storefront | Admin | Adminer |
|---|---|---|---|
| 6.5 | http://localhost:8065 | http://localhost:8065/admin | http://localhost:8865 |
| 6.6 | http://localhost:8066 | http://localhost:8066/admin | http://localhost:8866 |
| 6.7 | http://localhost:8067 | http://localhost:8067/admin | http://localhost:8867 |
| 6.8 preview | http://localhost:8068 | http://localhost:8068/admin | http://localhost:8868 |

Admin login is `admin` / `shopware` on all of them; Adminer uses MySQL `root` / `root` (host `127.0.0.1`).

Useful commands:

```bash
make logs    # follow logs for all containers
make down    # stop all containers
make reset   # wipe volumes and start fresh

# Or target a single version:
make up-65   # / up-66 / up-67 / up-68
make down-65 # / down-66 / down-67 / down-68
make logs-65 # / logs-66 / logs-67 / logs-68
```

The images are dockware's `6.5-latest`, `6.6-latest` and `6.7-latest`. When dockware hasn't published the newest Shopware patch yet, upgrade a running container in place:

```bash
bin/upgrade-shopware.sh 67 6.7.17.0   # container (65/66/67/68), Shopware version
```

The upgrade lasts until the container is recreated from its image.

### Shopware 6.8 preview

**Shopware 6.8 is not released yet** ([planned for 2027](https://shopware.com/en/news/next-major-version-6-8-planned-for-2027/)), but Shopware 6.7 already contains its breaking changes, switched off behind the major feature flag `v6.8.0.0`. The `shop-68` container (port 8068) runs the newest 6.7 with that flag switched on, so the plugin meets 6.8's changes now instead of on release day:

- `SHOPWARE_FEATURE_FLAGS=V6_8_0_0` makes `docker/boot_end.sh` write `V6_8_0_0=1` to `.env.local` (the shop) and `.env.test.local` (the PHPUnit tests).
- `SHOPWARE_DEACTIVATE_PLUGINS=SwagPlatformDemoData,DockwareSamplePlugin` deactivates dockware's demo data and sample plugins first: they don't work with the flag yet. The demo products stay.
- The tests run against it like against any other version: `make test-68`, and `make test` includes it.
- In GitHub Actions it is a separate job that is allowed to fail while 6.8 is still changing: a red preview job is an early warning, not a broken build.

Passing the preview is a forward-compatibility check, not a promise of 6.8 support: Shopware can still change 6.8 before its release.

### Dropday credentials

Optional. If set in `.env`, they are written into the plugin config on container boot:

```bash
DROPDAY_ACCOUNT_ID=...
DROPDAY_API_KEY=...
DROPDAY_BASE_URL=https://dropday.io/api/v1   # optional override
DROPDAY_LIVE_MODE=false                      # optional override
```

After boot, wire a Flow Builder flow (see above) so orders are sent to Dropday when they reach the state you want.

## Tests

The plugin is tested inside the dockware containers from `docker-compose.yml`, against Shopware 6.5, 6.6, 6.7 and the [6.8 preview](#shopware-68-preview):

```bash
make test        # PHPUnit + end-to-end on all versions, including the 6.8 preview
make test-67     # one version (test-68: the 6.8 preview)
make test-phpunit
make test-e2e
```

- **PHPUnit integration tests** (`tests/Integration`) boot Shopware's test kernel with the plugin installed, using Shopware's own test database (`shopware_test`, created on the first run). The Dropday API is replaced by `DropdayHttpRecorder`, a Symfony `MockHttpClient` that records requests and returns queued responses.
- **End-to-end smoke test** (`tests/e2e`) starts a fake Dropday API (`tests/e2e/mock-dropday-api.php`) inside the container, points the plugin at it, adds a Flow Builder flow, places a real order through the Store API and checks what reached the fake API. Each file in `tests/e2e/scenarios` is one scenario. The test removes its flow and order and restores the plugin configuration afterwards.

GitHub Actions (`.github/workflows/ci.yml`) runs both suites for every Shopware version, and for the 6.8 preview as a job that is allowed to fail.

## Development notes

- The Flow Builder administration registration in `src/Resources/app/administration/src/main.js` uses the `flowBuilderService` extension API. Verify the exact call signature against the [Shopware Flow Builder extension docs](https://developer.shopware.com/docs/guides/plugins/plugins/framework/flow/add-flow-action.html) for your target version before shipping to production, since this part of the Administration API has evolved across 6.5/6.6/6.7.
- A **test connection** feature is available via:
  - **Console command**: `bin/console dropday:test-connection` (optionally `--sales-channel=<id>`, or `--all` to test every sales channel)
  - **Administration**: A "Test connection" button in the plugin configuration (Settings > System > Plugins > Dropday)
  - **API endpoint**: `POST /api/_action/dropday/test-connection` (optional JSON body `{"salesChannelId": "..."}`; omit to test the default config)
- The `DropdayApiClient::testConnection()` method can also be used programmatically.

## Releases

GitHub Actions (`.github/workflows/release.yml`) prepares releases: when a push to `main` changes the version in `composer.json`, it builds the plugin zip and creates a **draft release** `v<version>` with it, using that version's section of `CHANGELOG.md` as release notes. Nothing happens when a release for the version already exists.

To release a new version:

1. Raise `version` in `composer.json` and add a `## <version>` section to `CHANGELOG.md`.
2. Merge to `main`.
3. Review the draft release on GitHub and publish it. Publishing creates the tag.

The zip is built the same way locally:

```bash
make zip                  # dist/DropdayShopware.zip from the checked-out commit
bin/build-zip.sh v1.2.0   # from any commit, branch or tag
```

`bin/build-zip.sh` uses `git archive`: the zip holds the committed files of that commit, without the development files listed in `.gitattributes`, so the same commit always gives the same zip. Install it under **Extensions > My extensions > Upload extension**, or extract it to `custom/plugins/`.

## License

MIT
