=== Comptably Connect ===
Contributors: hamzanachite
Tags: accounting, invoices, quotes, woocommerce, morocco
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Show your Comptably products on WordPress and save orders as draft quotes or invoices in your accounting.

== Description ==

Comptably Connect links your WordPress site to your [Comptably](https://www.comptably.ma) account (accounting and invoicing software for Moroccan businesses).

* **Ready-made shop**: one click creates a page with the product list, product details, cart and checkout. Orders are saved in Comptably as a draft quote or invoice (or the customer chooses).
* **Shortcodes**: `[comptably_shop]`, `[comptably_products]` (product grid), `[comptably_order]` (order form).
* **WooCommerce**: send orders to Comptably as draft invoices or quotes. Lines are matched to your Comptably products by SKU; failed pushes can be retried from the order actions.
* **Dashboard card**: connection status, product, quote and invoice counts, month totals and the latest documents.
* **Safe by design**: prices and tax are always read from Comptably on the server, never from the browser. Orders are drafts: nothing is issued until you validate it in Comptably. The shop form has a honeypot, a nonce, a rate limit and duplicate protection.
* Ready for translation on translate.wordpress.org.

You need a Comptably account on the Team or Business plan with API access. Create the API key from the company account (not an Office account) in Comptably under Settings > API.

== External services ==

This plugin connects to the Comptably API of **your own Comptably account** to read your products and to create customers, quotes and invoices. No other service is contacted.

* Service: Comptably, https://www.comptably.ma
* API address: the one you enter in the plugin settings (default `https://app.comptably.ma/api/v1`).
* When: when the admin tests the connection or opens the dashboard card (reads status, counts and recent documents); when a visitor views a page with a shop or product shortcode (reads products, cached for the time you set); when a visitor sends an order, or a WooCommerce order reaches the status you chose (sends the customer's name, email, phone, address and city, and the order lines).
* Data is sent only to your own Comptably account, with the API key you provide.
* Terms: https://www.comptably.ma/terms
* Privacy: https://www.comptably.ma/privacy

== Installation ==

1. Upload the `comptably-connect` folder to `/wp-content/plugins/`, or install it from the Plugins screen, then activate it.
2. In Comptably, open Settings > API, create a key of type "WordPress" with "Read and write" access.
3. In WordPress, open Settings > Comptably, paste your API key and click "Test connection".
4. Click "Create the shop page", or add `[comptably_shop]` to any page.

== Frequently Asked Questions ==

= Which Comptably plan do I need? =
Team or Business. The API key must be of type "WordPress" and created from the company account, not from an Office account.

= Are orders issued automatically? =
No. Every order is saved as a draft quote or invoice. You review and validate it in Comptably.

= Can the key modify my accounting? =
A "read" key only lists products. A "write" key can create customers and draft quotes or invoices. It cannot delete anything and can be revoked at any time in Comptably.

= The connection test fails with a certificate error on my local site =
On a local development site, add `define( 'CMPT_SSL_VERIFY', false );` to `wp-config.php`. Never use this on a live site. The better fix is to give PHP a CA bundle.

= Are product images shown? =
Not yet: the Comptably API does not provide them. A letter placeholder is shown.

== Screenshots ==

1. Welcome guide in Settings > Comptably.
2. The ready-made shop: product list.
3. Product details and cart.
4. The Comptably card on the WordPress dashboard.

== Changelog ==

= 1.0.0 =
* First release: shop page, shortcodes, WooCommerce push, dashboard card, welcome guide.

== Upgrade Notice ==

= 1.0.0 =
First release.
