=== Labels for Swiss Post ===
Contributors: nextenic
Tags: swiss post, shipping labels, schweizerische post, la poste suisse, posta svizzera
Requires at least: 5.0
Tested up to: 7.2
Requires PHP: 7.4
Requires Plugins: woocommerce
Stable tag: 1.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Swiss Post labels for WooCommerce: create Swiss Post parcel labels and WebStamps for your orders and send tracking to your customers.

== Description ==

Swiss Shipping Labels connects your WooCommerce store to the Swiss Shipping Labels service. The service creates Swiss Post (Schweizerische Post, La Poste Suisse, Posta Svizzera) shipping labels for parcels (PDF and ZPL2) and WebStamps for your orders, including international parcels with customs forms, and adds the tracking number to the order and the customer email.

Swiss Shipping Labels is an independent service and is not affiliated with or endorsed by Swiss Post (Die Schweizerische Post AG).

This plugin is a thin connector. It is free to install. The label features run in the Swiss Shipping Labels web app, which has a Free plan with 5 labels per month. Paid plans are billed on the service's own pricing page. The plugin itself never charges you. Already paying for another shipping label solution? Switch and get up to 6 months free: send us a support request and we will enable it for you.

What the plugin does:

* Adds its own Swiss Shipping Labels menu (also linked under WooCommerce) with a Connect button and a status section (PHP, WordPress and WooCommerce versions, connection state, last error).
* Connects the store through WooCommerce's own authorization screen (REST API keys that you approve).
* Opens the Swiss Shipping Labels app in a new tab with one click, signed in for 60 seconds with a one-time code.
* Adds the bulk action "Create Swiss Post labels" to the orders list. It opens a window where you choose parcel or letter, the delivery method for Switzerland and abroad, the notifications or the WebStamp product, and see a summary with the cost of letters. Orders abroad get their customs declaration there, filled in from your products. You can also create the labels and fulfill the orders in one step.
* Shows the result per order in the same window: print, open or share each label, and fulfill one or all orders.
* Adds "Fulfill with Swiss Post tracking" as a bulk action and an order action: the order is completed with the tracking number of its Swiss Post label, with a customer note and the Shipment Tracking entry. In the bulk window you choose the label when an order has more than one, and see which orders are skipped.
* Adds a Swiss Post column to the orders list: Queued, Label created with the tracking number and an "Open label" button, or Failed with the reason.
* Adds a box to the order screen with the tracking number, an "Open label" button, a tracking link and "Create label". "Create label" and the order action "Create Swiss Post label" open the window of this order: its address, its labels and everything needed for a new one.
* "Open in Swiss Shipping Labels" opens the selected orders or this order in the app.
* Speaks German, French, Italian and English.
* "Open label" opens the label page in a new tab, with Print, Download, Copy and Share.
* Adds a "Delete my data now" button to its page.
* Supports High-Performance Order Storage (HPOS) and the block cart and checkout.
* Connects to WordPress privacy tools: the exporter and eraser forward your customers' order ids to the service.

= External services =

This plugin needs one external service: Swiss Shipping Labels, operated by Nextenic GmbH, at https://swiss-shipping-labels.ch. Without it the plugin does nothing. The plugin talks only to https://woo.app.swiss-shipping-labels.ch, the WooCommerce address of that service. Swiss Post label creation happens inside that service. Stripe is used only by the service as its payment processor for paid plans; the plugin never contacts Stripe.

Every call the plugin or your store makes to the service, and the data it sends:

* Connect (you click Connect and approve the WooCommerce authorization screen): WooCommerce itself sends a request to https://woo.app.swiss-shipping-labels.ch/api/woo/connect (the wc-auth callback). It carries your store's domain name, the WooCommerce REST API consumer key and secret that you approved, and the key permissions. The service uses this key to read orders and products, to write order notes, order status and tracking, and, for support, to read which version of this plugin is installed from the list of active plugins in the WooCommerce system status. The rest of that list is not stored or shown.
* Claim (right after you approve): the plugin sends your store's domain name, a random one-time claim key and the edition name to https://woo.app.swiss-shipping-labels.ch/api/woo/connect/claim and receives a connector secret, which is stored in your database. The service uses the secret to verify later requests from this plugin.
* Fulfill (you choose Fulfill with Swiss Post tracking, or Fulfill in one of the windows): a signed request to https://woo.app.swiss-shipping-labels.ch/api/woo/fulfill with the ids of the orders and of the labels you chose. The service then completes those orders in your store through the WooCommerce REST API.
* Session code (you click Open Swiss Shipping Labels, use the bulk action or the order action): a signed request to https://woo.app.swiss-shipping-labels.ch/api/woo/session. It carries your store's domain name and a signature, and no order data. The answer is a one-time sign-in code that is valid for 60 seconds.
* Open app link (your browser): the plugin sends your browser to https://woo.app.swiss-shipping-labels.ch with the one-time code in the woo_code address parameter and, when you started from an order or the bulk action, the ids of the selected orders. The plugin itself makes no request here; your browser opens the page in a new tab.
* Label windows (you open one from the orders list or an order): a signed request to https://woo.app.swiss-shipping-labels.ch/api/woo/shipping-options that carries no order data and returns the delivery methods you made visible, your label defaults and your remaining labels this month, and a signed request to https://woo.app.swiss-shipping-labels.ch/api/woo/orders with the ids of the selected orders. The service reads those orders from your store and returns what the window shows: recipient, contents and existing labels.
* Create labels (you click a create button in a window): a signed request to https://woo.app.swiss-shipping-labels.ch/api/woo/labels with the ids of the orders, the kind (parcel or letter), the delivery method or WebStamp product, the notifications, whether to fulfill the orders, and for parcels abroad the customs declaration you see in the window (description, quantity, value, weight, tariff code and origin of each item, reason, currency, and your IOSS, UK VAT and EORI numbers). The service reads the orders from your store and queues the labels.
* Label status (after you create labels, while the window is open): signed requests to https://woo.app.swiss-shipping-labels.ch/api/woo/orders/labels with the ids of those orders, every few seconds for at most about a minute, until the labels are there.
* Uninstall (you delete the plugin): a signed request to https://woo.app.swiss-shipping-labels.ch/api/woo/uninstall with your store's domain name. The service disconnects the store and cancels the subscription of a paid plan. The store's labels and settings are deleted 30 days after the uninstall; a customer record is kept. Deactivating the plugin sends nothing.
* Delete my data now (you confirm the button on the plugin page): a signed request to https://woo.app.swiss-shipping-labels.ch/api/woo/delete-now. The service deletes the store's labels and settings right away; a customer record is kept. The plugin then removes its own options.
* Privacy export and erase (you use Tools > Export Personal Data or Erase Personal Data in WordPress): signed requests to https://woo.app.swiss-shipping-labels.ch/api/woo/privacy/export and /api/woo/privacy/erase with the ids of the orders that belong to the customer's email address.
* Label creation (in the app, not in the plugin): the service reads order details (order number, shipping address, email address, phone number, parcel contents and value) from your store and sends the data needed for the label to Swiss Post.

Signed requests carry the headers X-SSL-Shop, X-SSL-Timestamp, X-SSL-Nonce and X-SSL-Signature (an HMAC made with the connector secret over the timestamp, a one-time nonce, the method, the path, the shop and the body). The plugin sends no usage statistics and loads no remote code.

* Service: https://swiss-shipping-labels.ch
* Privacy policy: https://swiss-shipping-labels.ch/privacy
* Terms of service: https://swiss-shipping-labels.ch/terms

Payments for paid plans are made on Stripe's own pages, which you reach from the app. Stripe's privacy policy: https://stripe.com/privacy

= Bundled fonts =

The plugin ships two font files in assets/fonts and loads nothing from a font service: Inter (variable, Latin subset) and Bricolage Grotesque (weight 800, Latin subset). Both are licensed under the SIL Open Font License 1.1, which allows bundling and redistribution with software. Inter: Copyright The Inter Project Authors (https://github.com/rsms/inter). Bricolage Grotesque: Copyright The Bricolage Grotesque Project Authors (https://github.com/ateliertriay/bricolage). License text: https://openfontlicense.org

== Installation ==

Your store must run on HTTPS at the root of its own domain (not in a subfolder), and be reachable from the internet. Under Settings > Permalinks, any structure except Plain must be chosen.

= Connect the store =

1. Install and activate WooCommerce, then this plugin.
2. Go to WooCommerce > Swiss Shipping Labels and click Connect.
3. Approve the connection on the WooCommerce screen. You come back to the plugin page, which now shows Connected.

= Set up the app (once) =

1. On the plugin page, click Open Swiss Shipping Labels. The app opens in a new tab, already signed in.
2. Choose "Set up as a new shop". Only choose "Connect an earlier shop" if you used Swiss Shipping Labels before and want to keep its labels and plan.
3. Follow the setup: your sender details, whether you send parcels, letters or both, and your Swiss Post credentials (franking licence and API access for parcels, WebStamp account for letters). The setup guide links show where to find them at Swiss Post.
4. Pick the delivery methods you use and your label defaults (print size, notifications). Then choose a plan; the Free plan includes 5 labels per month.

Full guide with screenshots: https://swiss-shipping-labels.ch/docs/woocommerce

= Create labels from the order pages =

For everyday work you do not need to leave WordPress.

1. Orders list: select one or more orders and choose "Create Swiss Post labels" in Bulk actions.
2. A window opens. Choose Parcel or Letter, the delivery method and the notifications, or the WebStamp product. For orders abroad, check the customs declaration. Click "Create labels", or "Create labels and fulfill" to complete the orders too.
3. The window shows the result per order. Print, open or share each label there, or fulfill the orders. You can close the window at any time; the Swiss Post column shows Queued, then Label created with the tracking number.
4. Click "Open label" in the Swiss Post column to open the label in a new tab. Print it, download it, copy it or share it from there.
5. Order screen: click "Create label" in the Swiss Post tracking box, or choose the order action "Create Swiss Post label". The window shows the address and the labels of this order, and creates a new one.
6. To complete orders later, choose "Fulfill with Swiss Post tracking" in Bulk actions or in the order actions.

= Work in the app =

Use the app for everything else: address checks, changing a label's details, deleting a label, statistics and your settings.

1. Click Open Swiss Shipping Labels on the plugin page, or choose "Open in Swiss Shipping Labels" as a bulk action or an order action. The app opens with the selected orders already chosen.
2. Select orders and create labels or WebStamps there. On the label you can print, download, copy the link or share it, on a computer and on a phone.
3. Labels made in the app show up in the WooCommerce orders list and order screen too.

If something does not work, the Status section on the plugin page shows the last error. If you changed the address of your store, open the plugin page and click Move to this address. Do not do this on a staging copy.

== Frequently Asked Questions ==

= Does it cost money? =

The plugin is free. The service has a Free plan with 5 labels per month. Paid plans are billed by the service.

= I already pay for another shipping label solution. Can I switch? =

Yes. Switch to Swiss Shipping Labels and get up to 6 months free. Send a support request from the app, or email contact@swiss-shipping-labels.ch, and we will enable it for you.

= Where are the labels stored? =

In the service's storage, not in your WordPress uploads folder.

= What happens when I delete the plugin? =

The plugin tells the service that the store is gone and removes its own options. Your data is deleted 30 days after the uninstall, or right away with Delete my data now on the plugin page. A customer record is kept. Deactivating the plugin changes nothing.

= Do I have to connect my store again after an update? =

No. An update keeps the connection, your settings and your labels. To let WordPress install updates by itself, click Turn on automatic updates on the plugin page (WordPress 5.5 or newer). Do not delete the plugin to update it: deleting it disconnects the store.

= Does it work with the block checkout and with HPOS? =

Yes. The plugin declares compatibility with High-Performance Order Storage and the cart and checkout blocks. Orders are read through the WooCommerce REST API, so the checkout type does not matter.

= Can I ship outside Switzerland? =

Yes. International parcels are supported with their customs forms. You check the customs declaration in the label window or in the app.

= Which languages does the plugin have? =

German, French, Italian and English. It follows the language of your WordPress user.

= Do WebStamps cost extra? =

Yes. Swiss Post bills them to your WebStamp account as soon as they are created. The window shows the total before you create them.

= Which label formats are available? =

PDF and ZPL2 for thermal label printers.

= Does it work for a store in a subfolder? =

No. The store must be on HTTPS at the root of its own domain or subdomain.

= Which WordPress and WooCommerce versions work? =

WordPress 5.0 and newer with WooCommerce 3.5 and newer, on PHP 7.4 or newer.

We recommend the latest versions of WordPress, WooCommerce and PHP. Older versions work with the plugin, but they may no longer get security fixes, which puts your store and your customers' data at risk.

= Which version combinations are officially supported? =

These combinations are tested with this version of the plugin and officially supported. All of them ran on PHP 7.4, and nine from WordPress 6.3 to 7.2 also on PHP 8.3. WordPress 7.2 with WooCommerce 11.4.1 is also tested on PHP 8.4, 8.5 and 8.6. High-Performance Order Storage is tested with WooCommerce 7.9 and newer.

* WordPress 7.2: WooCommerce 11.4.1
* WordPress 7.1.5: WooCommerce 11.2.3
* WordPress 7.0.9: WooCommerce 11.3.2, 11.2.3, 11.1.3, 11.0.2, 10.8.2
* WordPress 6.9.12: WooCommerce 10.9.5, 10.8.2, 10.6.3, 10.4.5
* WordPress 6.8.13: WooCommerce 10.7.1, 10.5.4, 10.4.5, 10.2.5, 10.0.7, 9.8.8
* WordPress 6.7.12: WooCommerce 10.3.9, 10.1.5, 10.0.7, 9.9.8, 9.6.4, 9.4.5
* WordPress 6.6.12: WooCommerce 9.7.3, 9.6.4, 9.5.4, 9.2.5
* WordPress 6.5.15: WooCommerce 9.3.6, 9.2.5, 9.1.6, 9.0.4, 8.8.7
* WordPress 6.4.15: WooCommerce 8.9.5, 8.8.7, 8.6.4, 8.4.3
* WordPress 6.3.15: WooCommerce 8.7.3, 8.5.5, 8.4.3, 8.3.4, 8.2.5, 8.0.5
* WordPress 6.2.16: WooCommerce 8.1.4, 8.0.5, 7.8.4, 7.6.2
* WordPress 6.1.17: WooCommerce 7.9.2, 7.4.2, 7.2.4
* WordPress 6.0.19: WooCommerce 7.7.3
* WordPress 5.9.21: WooCommerce 7.5.2, 7.3.1
* WordPress 5.8.20: WooCommerce 6.3.2
* WordPress 5.7.22: WooCommerce 5.6.3, 5.5.5, 5.4.5, 5.3.3, 5.2.5, 5.1.3
* WordPress 5.6.24: WooCommerce 5.6.3, 5.5.5, 5.4.5, 5.3.3, 5.2.5, 5.1.3, 5.0.3, 4.9.5, 4.8.3
* WordPress 5.5.25: WooCommerce 5.5.5, 5.4.5, 5.3.3, 5.2.5, 5.1.3, 5.0.3, 4.9.5, 4.8.3, 4.7.4, 4.6.5, 4.5.5, 4.4.4, 4.3.6
* WordPress 5.4.26: WooCommerce 5.1.3, 5.0.3, 4.9.5, 4.8.3, 4.7.4, 4.6.5, 4.5.5, 4.4.4, 4.3.6, 4.2.5, 4.1.4, 4.0.4
* WordPress 5.3.28: WooCommerce 4.9.5, 4.8.3, 4.7.4, 4.6.5, 4.5.5, 4.4.4, 4.3.6, 4.2.5, 4.1.4, 4.0.4, 3.9.5, 3.8.3
* WordPress 5.2.31: WooCommerce 4.4.4, 4.3.6, 4.2.5, 4.1.4, 4.0.4, 3.9.5, 3.8.3, 3.7.3, 3.6.7
* WordPress 5.1.29: WooCommerce 4.1.4, 4.0.4, 3.9.5, 3.8.3, 3.7.3, 3.6.7, 3.5.10
* WordPress 5.0.32: WooCommerce 3.8.3, 3.7.3, 3.6.7, 3.5.10

Other combinations from WordPress 5.0 and WooCommerce 3.5 on usually work too, but we have not tested them.

Not supported: WordPress 5.0 with WooCommerce 3.9, 4.0 or 4.1. These WooCommerce versions need WordPress 5.1 or newer for their API.

= What does the customer receive? =

When an order ships, the service adds a customer note with the tracking number and a tracking link to the order. WooCommerce sends it by email. The note is written in the language of your store (German, French, Italian or English).

= Connecting fails. What can I check? =

Under Settings > Permalinks, choose any structure except Plain, for example Post name. With Plain, WordPress shows your home page instead of the WooCommerce approve page.

A security plugin or your host may block the WooCommerce REST API (/wp-json/wc/) or remove the Authorization header. See the guide at https://swiss-shipping-labels.ch/docs/woocommerce.

== Screenshots ==

1. The Swiss Shipping Labels page under WooCommerce, with the Connect button and the status section.
2. The setup notice on the Plugins screen until the store is connected.
3. The orders list with the bulk actions, the create labels window and the Swiss Post column.
4. The order screen with the "Swiss Post tracking" box and the window of one order.
5. The Swiss Shipping Labels app with the selected orders, ready to create labels.

== Changelog ==

= 1.2.0 =
* The plugin page has a button that turns on automatic updates in WordPress, and the status shows whether they are on.

= 1.1.0 =
* One bulk action for parcels and letters: "Create Swiss Post labels". Its window has all options, a summary, the customs declaration for orders abroad and "Create labels and fulfill".
* The window shows the result per order, with print, open, share and fulfill.
* The fulfill window lets you choose the label, and shows skipped orders and errors.
* The order screen has a "Create label" button that opens a window with the address, the labels and everything for a new label.
* The plugin comes in German, French, Italian and English.
* The windows also work on WordPress 5.0 and 5.1.

= 1.0.4 =
* Added the plugin icon on WordPress.org.

= 1.0.3 =
* Works with WordPress 5.0 and newer and WooCommerce 3.5 and newer.
* Added the list of officially supported version combinations to the FAQ.
* Stores with the permalink setting "Plain" are told what to change before they connect.
* A changed store address must be confirmed on the plugin page, so a staging copy can no longer take over the live store.
* Reconnecting removes the WooCommerce API keys of earlier connections.
* The last connection error is shown only to users who can manage WooCommerce.
* Fixed the labels dialog with High-Performance Order Storage on WooCommerce 8.0 and older.

= 1.0.2 =
* Clearer plugin description.
* Translations now come from translate.wordpress.org instead of the plugin package.

= 1.0.1 =
* Shorter plugin name: Labels for Swiss Post, translated into German, French and Italian.

= 1.0.0 =
* First release.
