=== PayNimbo for WooCommerce ===
Contributors: paynimbo
Tags: woocommerce, payment gateway, usdc, base, paynimbo
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.1.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept USDC on Base in WooCommerce via PayNimbo, confirmed by webhook. Converts non-USD store currencies to USD at checkout.

== Description ==

PayNimbo for WooCommerce connects WooCommerce to the PayNimbo checkout flow.

Features:

* Classic WooCommerce gateway using `WC_Payment_Gateway`.
* WooCommerce Blocks payment method integration.
* HPOS compatibility declaration.
* Webhook confirmation with HMAC signature verification.
* Automatic USD conversion for non-USD store currencies.
* Test and live modes.

The plugin uses the PayNimbo API compatible with Coinbase Commerce.

Supported store currencies:

* USD
* USDC
* Other store currencies are converted to USD automatically before the charge is created.

To use the gateway, configure:

1. API key
2. Webhook secret
3. Mode (test or live)
4. Optional FX margin for non-USD store currencies

The plugin does not store card data.

== External services ==

This plugin connects to the following external services:

* PayNimbo API (`https://paynimbo.com/api/commerce`) - creates charges and receives webhook confirmations.
  * Data sent: order total, currency, order name, description, order ID, order number, order key, billing e-mail address, return URL, and cancel URL.
  * When used: at checkout when the customer confirms the order with this payment method, and again when PayNimbo sends webhook events back to the store.
  * Terms: https://paynimbo.com/terms
  * Privacy: https://paynimbo.com/privacy

* Frankfurter API (`https://frankfurter.dev`) - provides exchange rates based on ECB data.
  * Data sent: only the store currency code.
  * No personal data is sent.
  * When used: only for stores whose currency is not USD/USDC, at checkout before the charge is created.
  * Cache: exchange rates are cached locally for 1 hour per currency.
  * Terms of use: https://frankfurter.dev/license/
  * Privacy: https://frankfurter.dev/#faq (the API does not collect or log personal data or IP addresses)

== Installation ==

1. Upload the `paynimbo-for-woocommerce` folder to `/wp-content/plugins/`.
2. Activate the plugin in WordPress.
3. Enable WooCommerce and configure the PayNimbo gateway settings.

== Frequently Asked Questions ==

= Which service does this plugin call? =

It calls PayNimbo only for charge creation and webhooks, and Frankfurter only to look up FX rates for non-USD store currencies.

= Does it work with WooCommerce Blocks? =

Yes.

= Does it support HPOS? =

Yes, the plugin declares compatibility with WooCommerce High-Performance Order Storage.

= Does it only support USD? =

No. USD and USDC are supported natively, and other store currencies are converted to USD automatically before the charge is created.

== Changelog ==

= 1.1.2 =
* The WooCommerce Blocks integration is only loaded when the Blocks payment API is available.
* Gateway settings are removed when the plugin is deleted.

= 1.1.1 =
* Added Requires PHP / Requires at least headers and a PHP version check before loading the plugin.
* Documented terms and privacy links for all external services.
* Removed bundled translation files; translations are handled by translate.wordpress.org.

= 1.1.0 =
* Added automatic currency conversion to USD for non-USD store currencies with a configurable FX margin.
* Added webhook detection for underpaid charges using confirmed payments data.
* Removed the manual `load_plugin_textdomain()` call for WordPress.org compatibility.

= 1.0.1 =
* Security: the webhook now checks that the charge amount and currency match the order total and currency before marking an order as paid; mismatches put the order on hold with a note.
* Security: orders found through webhook metadata must have the same saved PayNimbo charge ID as the confirmed charge.
* Repeated webhook events are ignored (event IDs are saved on the order).

= 1.0.0 =
* Initial release.
