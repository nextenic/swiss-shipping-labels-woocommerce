# Labels for Swiss Post

By Swiss Shipping Labels (Nextenic GmbH).

WordPress plugin (WordPress 5.0+, WooCommerce 3.5+, PHP 7.4+) that connects a WooCommerce store to
[Swiss Shipping Labels](https://swiss-shipping-labels.ch): create Swiss Post
parcel labels and WebStamps from the orders list, and see the tracking number
on each order. The labels themselves are made by the Swiss Shipping Labels
service; the plugin connects the store, opens the app and shows the status.

Guide: [swiss-shipping-labels.ch/docs/woocommerce](https://swiss-shipping-labels.ch/docs/woocommerce)

## Install

Download `swiss-shipping-labels-wporg.zip` from the
[latest release](../../releases/latest), then in WordPress go to
Plugins > Add New > Upload Plugin. After activating it, open
WooCommerce > Swiss Shipping Labels and click Connect.

The WooCommerce authorize screen needs HTTPS and the WooCommerce REST API.

## Where the plugin shows up

| Place | What it does |
| --- | --- |
| Orders list column "Swiss Post" | Badge "Queued", "Failed" or "Label created", with the tracking link |
| Order page action "Create Swiss Post label", button "Create label" | Opens the window of this order: address, labels, new label |
| Bulk action "Create Swiss Post labels" | Opens the window for the selected orders: options, customs, create, results |
| Bulk action "Fulfill with Swiss Post tracking" | Opens the window that completes the orders with a label |
| Tracking box on the order page | Tracking number, label link, "Create label" and "Open this order in Swiss Shipping Labels" |
| Menu "Swiss Shipping Labels", also under WooCommerce | Connection status, settings, automatic updates, "Delete my data" |
| Plugins screen | Dismissible connect notice, hidden once connected |
| WooCommerce Home | Task "Connect Swiss Shipping Labels" |

The brand appears only on the plugin's own page and badge; every notice, task
and action uses the WordPress and WooCommerce look. No emojis, no external
fonts.

## Files

```
swiss-shipping-labels.php        plugin header; stays off when a second copy is already active
includes/bootstrap.php           loads the classes, hooks, HPOS and blocks compatibility
includes/channel.php             SWISSLABELS_CHANNEL build constant ('wporg' or 'woocommerce')
includes/class-connector.php     connect and signed calls to the service
includes/class-admin-page.php    WooCommerce > Swiss Shipping Labels
includes/class-order-actions.php bulk actions, order action, Swiss Post column, tracking box
includes/class-labels-dialog.php loads the windows and makes their admin-ajax calls
includes/class-translations.php  loads the bundled languages
includes/class-assets.php        styles for the plugin page and the orders lists
includes/class-setup-notice.php  connect notice on the Plugins screen
includes/class-task.php          WooCommerce Home task
includes/class-privacy.php       privacy exporter, eraser and policy text
uninstall.php                    disconnects the store and removes the plugin's options
assets/dialog.js                 the windows; dialog-ui.js has their parts, dialog-customs.js the customs form
assets/                          styles, other scripts, icons, fonts (Inter and Bricolage Grotesque, SIL OFL 1.1)
languages/                       German, French and Italian texts (.po)
tests/, tests-js/                PHPUnit (Brain Monkey) and node:test (jsdom)
bin/build-zip.py                 builds the zips into dist/
docker/Dockerfile                PHP 8.3, Composer, PCOV and Xdebug for development
```

## Development

Everything runs in Docker; PHP is not needed on the host. From this folder:

```
docker build -t ssl-woo-dev docker
alias ssl='docker run --rm -v "$PWD":/app -w /app ssl-woo-dev'
ssl composer install
ssl composer test               # PHPUnit
ssl composer test:coverage      # fails below 100 % of statements and methods
ssl composer lint               # PHPCS, WordPress standard
ssl composer compat             # PHP 7.4 to 8.4 compatibility
npm install && npm run test:js  # window scripts, translations and release tests
```

`define( 'SWISSLABELS_API_BASE', 'https://woo.app.example.com' );` in
`wp-config.php` points the plugin at another service address.

## Build and release

```
python3 bin/build-zip.py
```

writes `dist/swiss-shipping-labels-wporg.zip` and
`dist/swiss-shipping-labels-woocommerce.zip`; only `SWISSLABELS_CHANNEL`
differs between them.

`.github/workflows/release.yml` runs all checks on every push. On `main` it
publishes both zips as the release `v<Version>`, replacing it when the version did not change. For a new version, raise
`Version` in `swiss-shipping-labels.php` and `Stable tag` in `readme.txt`
together.

After approval in the workflow run ("Review deployments"), a new version is
published to
[WordPress.org](https://wordpress.org/plugins/swiss-shipping-labels/): the
wporg zip as `trunk/` and `tags/<Version>`, `.wordpress-org/` as `assets/`. A
version that is already there is never changed, so every change for
WordPress.org needs a new version.

## Translations

`languages/*.po` holds the German, French and Italian texts (formal: Sie, vous,
Lei), used for every regional variant. `bin/build-zip.py` compiles them into the
zips as `.mo` (PHP) and `.json` (scripts). A language pack from
translate.wordpress.org wins once one is installed. After changing a text, change
all three files: a test fails when one is missing.

## License

GPL-2.0-or-later, see [LICENSE](LICENSE). Made by
[Nextenic GmbH](https://www.nextenic.com).

## Officially supported versions

Every tested WordPress and WooCommerce combination is listed in `readme.txt`, under
"Which version combinations are officially supported?".
