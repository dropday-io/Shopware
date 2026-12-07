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
| Order custom fields | Comma-separated technical names of order custom fields (e.g. extra checkout fields) to send as the order's `custom` data. Empty by default. |
| Product custom fields | Comma-separated technical names of product custom fields to send with each order line as `custom` data. Empty by default. |
| Supplier custom field | Technical name of the product custom field that holds the product's supplier, sent as the line's `supplier` (Shopware has no supplier of its own). Empty by default. |
| Webhook base URL | The public URL of this shop, which Dropday sends track and trace to. Empty: the shop URL (`APP_URL`). |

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

On trigger, the order is mapped to the [Dropday "create order"](https://docs.dropday.io/orders/docs/) payload. A variant uses its parent's data for anything it doesn't set itself (manufacturer, categories, EAN, cover image, purchase price), the way Shopware's storefront does:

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
| `products[].external_id` | Product ID (kept after the product is deleted) |
| `products[].name` | Line item label |
| `products[].reference` | Product number (SKU) |
| `products[].quantity` / `price` | Line item quantity / unit price |
| `products[].ean13` | Product EAN |
| `products[].stock_quantity` | Product stock |
| `products[].purchase_price` | Product purchase price |
| `products[].image_url` | Product cover image URL |
| `products[].brand` | Manufacturer name |
| `products[].category` | First assigned category name |
| `products[].labels` | Names of the product's tags, categories, properties, variant options and manufacturer (no duplicates, at most 255 characters each; left out when there are none). A variant sends its own option (e.g. `M`) rather than every size its parent lists. |
| `products[].height` / `width` / `length` | Product dimensions in **centimetres** (Shopware stores millimetres); left out when not set |
| `products[].weight` | Product weight in kilograms; left out when not set |
| `products[].supplier` | The product custom field chosen under **Supplier custom field** |
| `products[].custom` | The product custom fields chosen under **Product custom fields** (scalar values, booleans as `0`/`1`), plus variant option group/option pairs |
| `custom` | The order custom fields chosen under **Order custom fields**: scalar values only, booleans as `0`/`1`, empty values left out |
| `test` | `true` whenever Live mode is disabled |

After a successful call, the Dropday reference number returned by the API is stored on the order as a custom field (**Dropday > Dropday reference**, visible in the order detail's custom fields tab), so support staff can cross-reference orders without leaving Shopware.

Dropday doesn't document the units of `height`, `width`, `length` and `weight`. The plugin sends centimetres and kilograms, which match the examples in the Dropday API docs.

## Track and trace

When a supplier ships its part of an order, Dropday sends the tracking code, tracking link, carrier and the products in that shipment to the shop:

- The tracking code is added to the order delivery (**Track and trace codes**).
- The delivery moves to **Shipped** once every product of the order is in a shipment, and to **Shipped (partially)** before that. These are Shopware's own delivery states, so the default flows "Shipment enters status shipped / partially shipped" send the customer the shipping notification, and any flows of your own run too.
- An order split across suppliers gets a shipment per supplier. The order page shows them in a **Dropday shipments** card, with supplier, carrier, a tracking link and the number of items.
- A repeated delivery changes nothing; a new tracking code for the same shipment replaces the old one. A cancelled delivery keeps its state.

This uses a Dropday [webhook](https://docs.dropday.io/webhooks/docs/) for the `supplier_order.shipped` event, one per Dropday account (the default configuration's, plus any other account a sales channel is configured with). The plugin installs it in Dropday:

- when the API key, account ID, API base URL or webhook base URL are saved;
- with the **Install webhook** / **Reinstall webhook** button under **Track and trace** in the plugin configuration, which also shows whether it is installed. Reinstalling replaces the webhook with a new one, e.g. after rotating its secret in Dropday;
- with `bin/console dropday:webhook:install` (`--recreate` to replace, `--status` to only show the status).

Deactivating the plugin deletes the webhooks from Dropday.

Dropday delivers to `{shop URL}/api/dropday/webhook/{account ID}`. The shop must be reachable from the internet at that URL; set **Webhook base URL** when `APP_URL` is not the public URL. Deliveries are authenticated by their HMAC-SHA256 signature (`X-Dropday-Signature`) with the webhook's secret, which Dropday returns only when the webhook is created and the plugin keeps in the system configuration. Shipments are matched to order lines by product ID, so orders from other sources in the same Dropday account are ignored.


## Error handling and retries

Every order the flow action handles gets a row in the `dropday_order_sync` table (entity `dropday_order_sync`, also readable through the Admin API):

| Status | Meaning |
|---|---|
| `pending` | Waiting to be sent: new, or waiting for a retry after a temporary failure. |
| `sending` | Being sent right now. The claim expires after 2 minutes, so an order abandoned mid-send is picked up again. |
| `sent` | Dropday has the order. The reference is kept in the row and in the order's **Dropday reference** custom field. |
| `failed` | Dropday refused the order (e.g. a validation error) or it could not be built. The error is kept in `last_error`. |

How Dropday's answer is handled:

- **2xx**, or an order Dropday already has (`409`, or a `422` whose only error is a duplicate `external_id`, which is how [Dropday documents duplicates](https://docs.dropday.io/orders/docs/create/)): **sent**.
- **Network error, `408`, `429`, `5xx`**: stays **pending**. The next attempt waits 5 minutes, doubling up to 6 hours; after 25 attempts the order is marked **failed**.
- **Any other answer** (e.g. `401`, `422` validation errors): **failed**.

Pending orders are sent by the scheduled task `dropday.retry_pending_orders` (every 5 minutes, oldest first, stopping at the first temporary failure), and right after any order is sent successfully. Make sure scheduled tasks run, e.g. with `bin/console scheduled-task:run` and `bin/console messenger:consume`, as [Shopware recommends](https://developer.shopware.com/docs/guides/hosting/infrastructure/message-queue.html).

A flow never sends an order again once it is sent or failed, so several flows (e.g. "order placed" and "payment paid") can carry the action without duplicates. Failures are also logged via Shopware's logger and never interrupt the rest of the flow or the checkout.

Requests to Dropday time out after 15 seconds (30 seconds in total).

### Dropday status on the order page

**Orders > (order) > Details** shows a **Dropday** card (above the custom fields) with the order's status (never sent, waiting to be sent, being sent, sent, failed), the number of attempts, the time it was sent or the next attempt, the last error, and the Dropday reference linking to the order in the Dropday dashboard.

Users allowed to edit orders get a **Send to Dropday** button (**Send to Dropday again** once it was sent or failed). It sends the order immediately, whatever the conditions of your flows, and starts the attempts over. For an order Dropday already has, it asks for confirmation first, since Dropday may process the order twice.

The card uses two Admin API routes, which integrations can use too:

| Route | Privilege | Returns |
|---|---|---|
| `GET /api/_action/dropday/order/{orderId}/sync` | `order:read` | `status` (`never`, `pending`, `sending`, `sent`, `failed`), `attempts`, `reference`, `orderUrl`, `lastError`, `lastHttpCode`, `sentAt`, `nextAttemptAt`, `updatedAt` |
| `POST /api/_action/dropday/order/{orderId}/send` | `order:update` | The same, plus `outcome` (`sent`, `retry`, `failed`, or `not_claimed` when it is being sent right now) |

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

What the preview found, and what changed for 6.8:

| 6.8 change | What the plugin does |
|---|---|
| XML service and route definitions in plugins are no longer loaded | `services.php` and `routes.php` instead of `services.xml` and `routes.xml` (6.5–6.7 load them too) |
| `EntitySearchResult::first()` / `count()` are removed | The plugin and its tests use `getEntities()->first()` / `->count()` |
| Flows run after the order is saved (`FLOW_EXECUTION_AFTER_BUSINESS_PROCESS`) | Works as is: the "Send order to Dropday" action and the retry queue pass every test |
| The new administration (navigation, Meteor components) | The order page cards and the configuration components work as is |
| dockware's demo data and sample plugins don't boot with the flag | Deactivated in the preview container; the end-to-end tests create their own product when the shop has none |

Status: all PHPUnit tests and end-to-end scenarios pass on the preview (Shopware 6.7.17.0 with `v6.8.0.0`).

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

### Administration assets

The built administration files in `src/Resources/public/administration` are committed. After changing anything in `src/Resources/app/administration`, rebuild them with `make build-admin` (runs `bin/build-admin.sh`): Vite in the 6.7 container (`.vite/`, `assets/`), then webpack in the 6.6 container (`js/`, `css/`, also loaded by 6.5). Vite empties the folder first, so the order matters.

## Development notes

- The Flow Builder administration registration in `src/Resources/app/administration/src/main.js` uses the `flowBuilderService` extension API. Verify the exact call signature against the [Shopware Flow Builder extension docs](https://developer.shopware.com/docs/guides/plugins/plugins/framework/flow/add-flow-action.html) for your target version before shipping to production, since this part of the Administration API has evolved across 6.5/6.6/6.7.
- A **test connection** feature is available via:
  - **Console command**: `bin/console dropday:test-connection` (optionally `--sales-channel=<id>`, or `--all` to test every sales channel)
  - **Administration**: A "Test connection" button in the plugin configuration (Settings > System > Plugins > Dropday)
  - **API endpoint**: `POST /api/_action/dropday/test-connection` (optional JSON body `{"salesChannelId": "..."}`; omit to test the default config)
- The `DropdayApiClient::testConnection()` method can also be used programmatically.
- `DropdayApiClient` also wraps the webhooks API: `listWebhooks()`, `createWebhook()`, `updateWebhook()`, `deleteWebhook()`.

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
