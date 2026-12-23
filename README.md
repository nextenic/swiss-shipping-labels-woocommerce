# Swiss Shipping Labels – Parcel Labels for Swiss Post and WooCommerce

Thin WordPress connector plugin (PHP 7.4+). It connects a WooCommerce store to the
Swiss Shipping Labels API, opens the web app and shows tracking. It has no label
logic. Design: `docs/woocommerce-plan.md` (5.2, 5.2b, 5.3, 5.10). Not a TerraForge item.

```
swiss-shipping-labels.php     plugin header, hooks, HPOS + blocks compatibility
includes/channel.php          SWISSLABELS_CHANNEL build constant ('wporg' | 'woocommerce')
includes/class-connector.php  connect, claim, signed calls
includes/class-admin-page.php WooCommerce > Swiss Shipping Labels
includes/class-order-actions.php bulk actions, order action, Swiss Post status column, tracking box (HPOS and legacy)
includes/class-labels-dialog.php loads assets/dialog.js and answers its two admin-ajax calls (signed calls to the API)
includes/class-assets.php     enqueues assets/admin.css (our page, orders lists) and notice.js (Plugins)
includes/class-setup-notice.php dismissible connect notice on the Plugins screen
includes/class-task.php       WooCommerce Home task (loaded only when WooCommerce has the Task class)
assets/                       admin.css, dialog.js (create labels dialog), notice.js, icon-64.png, icon-128.png (brand icon from the web app), fonts/ (Inter and Bricolage Grotesque, SIL OFL 1.1)
includes/class-privacy.php    privacy exporter, eraser, policy text
uninstall.php                 signed POST /api/woo/uninstall (the service disconnects the shop, deletes its data after 30 days), deletes options
languages/                    .pot, de_CH, fr_CH, it_CH (.po, .mo, .l10n.php) and the dialog strings as JSON (swiss-shipping-labels-<locale>-swisslabels-dialog.json)
tests/                        PHPUnit + Brain Monkey (no WordPress needed)
tests-js/                     node:test + jsdom for assets/dialog.js (core components mocked): npm install, npm run test:js
bin/build-zip.py              builds both zips into dist/
bin/check-coverage.php        fails under 100 % statements or methods
docker/Dockerfile             php 8.3 + composer + pcov + xdebug
```

## Where the plugin shows up

| Place | Hooks | Style |
| --- | --- | --- |
| Orders list column "Swiss Post" | `manage_woocommerce_page_wc-orders_columns` and `_custom_column` (HPOS), `manage_edit-shop_order_columns` and `manage_shop_order_posts_custom_column` (legacy) | Brand badge (black `#07070a`, yellow `#FFD800`): "Queued" or "Failed" from `_swisslabels_status` (the failure reason from `_swisslabels_status_reason` is in the title and for screen readers), "Label created" plus tracking link from `_swisslabels_tracking`; a dash when there is none |
| Order page action "Create Swiss Post label" | `woocommerce_order_actions`, `woocommerce_order_action_swisslabels_create_label` | WooCommerce standard; `assets/dialog.js` opens the create labels dialog for this order. Without JavaScript it redirects to the app for this order, checks `manage_woocommerce` |
| Bulk actions "Create Swiss Post parcel labels", "Create WebStamps" | `bulk_actions-*` | `assets/dialog.js` opens the dialog (WordPress core components, full-screen below 600 px). "Open in Swiss Shipping Labels" opens the app |
| Delete my data card | `admin_post_swisslabels_delete_now` | Link, then a confirm step with a nonce; calls `/api/woo/delete-now`, then removes the local options |
| Setup notice, Plugins screen only | `admin_notices`, `wp_ajax_swisslabels_dismiss_notice` | Standard `notice notice-info is-dismissible`, no brand colors. Hidden once connected; dismissal is stored per user (user meta `swisslabels_setup_notice_dismissed`) |
| WooCommerce Home task "Connect Swiss Shipping Labels" | `TaskLists::add_task( 'extended', ... )` on `init`, only if `Task` exists | WooCommerce standard; complete when connected |
| WooCommerce > Swiss Shipping Labels | `admin_menu` | Brand: logo, cards, black and yellow buttons, status badge. `assets/admin.css` loads only on this page and the two orders screens |

Design follows the WooCommerce extension UX guidelines: our brand appears only in our own page and on
our own badge; every notice, task and action uses the WordPress and WooCommerce look. No emojis,
no external fonts.

## Development (everything runs in Docker, PHP is not needed on the host)

Run from this folder:

```
docker build -t ssl-woo-dev docker
alias ssl='docker run --rm -v "$PWD":/app -w /app ssl-woo-dev'
ssl composer install
ssl composer test               # PHPUnit
ssl composer test:coverage      # PCOV, fails below 100 % of statements and methods
ssl composer lint               # PHPCS, WordPress standard + PHPCompatibilityWP
ssl composer compat             # PHPCompatibility 7.4-8.4 on the plugin code
```

Branch and path coverage (Xdebug, informational):

```
ssl php -d pcov.enabled=0 -d zend_extension=xdebug -d xdebug.mode=coverage \
  vendor/bin/phpunit --coverage-text
```

Zips (`dist/swiss-shipping-labels-wporg.zip` and `-woocommerce.zip`; only
`SWISSLABELS_CHANNEL` in `includes/channel.php` differs):

```
python3 bin/build-zip.py
```

## Releases

The plugin is edited in the main repository. Every push to `main` that
changes `woocommerce/` copies the folder to the public repository
[nextenic/swiss-shipping-labels-woocommerce](https://github.com/nextenic/swiss-shipping-labels-woocommerce)
(`.github/workflows/woo-plugin-mirror.yml` in the main repository). There,
`.github/workflows/release.yml` runs the tests and, on `main`, publishes both
zips as the GitHub release `v<Version>`. To release, raise `Version` in
`swiss-shipping-labels.php` and `Stable tag` in `readme.txt` together; a
version that is already released is not built again.

Dev zips: the main repository's `.github/workflows/woo-plugin-dev-build.yml`
builds both zips with `--api-base` set to the dev app host
on every push to `main` that changes `woocommerce/` (or by hand with "Run
workflow") and publishes them as the pre-release `dev` of the main
repository, replaced by each run. They need no `SWISSLABELS_API_BASE` in
`wp-config.php`.

## Settings for development

* The plugin talks to the WooCommerce app host `https://woo.app.swiss-shipping-labels.ch` (API calls,
  the wc-auth callback and the app it opens; docs/woocommerce-plan.md section 5.12).
* `define( 'SWISSLABELS_API_BASE', 'https://woo.app.example.com' );` in `wp-config.php`
  points the plugin at the dev environment, or any other API (no trailing slash needed).
* The WooCommerce authorize screen needs HTTPS and the WooCommerce REST API.

## Contract with the API

| Call | Auth | Body |
| --- | --- | --- |
| `POST /api/woo/connect/start` | unsigned (new store) or signed (reconnect, bound to the stored id) | `{siteUrl, claimHash}`; `siteUrl` = scheme and host of `home_url()` |
| `POST /api/woo/connect` | WooCommerce keys (sent by WooCommerce) | `callback_url`; `user_id = sha256hex(claimKey)` (the claim hash) |
| `POST /api/woo/connect/claim` | claim key | `{claimKey, channel}` -> `{shop, connectorSecret}`; the plugin stores both and the current host |
| `POST /api/woo/site` | signed | `{siteUrl}` after a domain change |
| `POST /api/woo/session` | signed | `{}` -> `{code}`; browser goes to `<API>/?woo_code=<code>[&orders=1,2]` |
| `POST /api/woo/uninstall` | signed | `{}`: the shop is disconnected now and deleted after 30 days |
| `POST /api/woo/delete-now` | signed | `{}`: "Delete my data now", deleted right away (a customer record is kept) |
| `GET /api/woo/shipping-options` | signed (empty body) | what the dialog shows: services, stamp products, label defaults, plan allowance |
| `POST /api/woo/labels` | signed | `{orderIds (max 100), kind: parcel or letter, service (parcel) or product and format (letter)}` -> `{queued, skipped: [{orderId, reason}]}`; 402/422 bodies carry the text the dialog shows |
| `POST /api/woo/privacy/export` | signed | `{orderIds:[...]}` (max 100) |
| `POST /api/woo/privacy/erase` | signed | `{orderIds:[...]}` (max 100) |

Signed calls send `X-SSL-Shop`, `X-SSL-Timestamp` (unix seconds), `X-SSL-Nonce` (32 lowercase hex characters, new
per request) and `X-SSL-Signature = hex(HMAC-SHA256(timestamp \n nonce \n METHOD \n path-with-query \n shop \n rawBody, connectorSecret))`
(`rawBody` is empty for GET).

The shop id is `woo:<uuid>`, made by the API and stored as option `swisslabels_shop_id`. The
plugin never builds it from the URL. On admin page loads (`admin_init`, `manage_woocommerce`, at most
once per hour through a transient, production environment only) the plugin compares the host of `home_url()` with the host stored at
connect. If it differs and the store is connected, it sends `POST /api/woo/site`; on success it stores
the new host, on failure it keeps the old host and the error and waits for the next hour. Design:
`docs/woocommerce-plan.md` 5.2b.

A `409 {movedTo}` on a signed call means an earlier shop was linked to this store (plan 5.2c): the
plugin stores the new shop id and sends the call once more.

The service writes the order meta `_swisslabels_status` (`queued`, `created`, `failed`), `_swisslabels_status_reason`
and `_swisslabels_kind` (`parcel` or `letter`); the workers set `created` or `failed`. The orders list column reads them.

A `401` on a signed call keeps the connector secret (a firewall, proxy or clock skew can cause it) and records
"The service refused the request. If this keeps happening, click Reconnect." as last error. A `401` on the claim
call is a normal HTTP error.

Uninstall sends `POST /api/woo/uninstall` only from the production environment on the stored host, so a staging
copy of the database cannot act on the live shop. The local data is always removed.

## Translations

`languages/*.po` are the sources (formal address: Sie, vous, Lei). Regenerate the
binary files after editing with WP-CLI in Docker:
`docker run --rm -v "$PWD":/app -w /app wordpress:cli i18n make-mo languages` and
`... i18n make-php languages`.
