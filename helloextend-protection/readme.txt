=== Extend Protection For WooCommerce ===
Plugin Name: Extend Protection For WooCommerce
Plugin URI: https://www.extend.com/
Contributors: santiagoenciso33, jmbextend, alexsmithext, helloextend
Tags: extend, protection, tracking
Requires at least: 4.1
Tested up to: 7.1
Stable tag: 1.4.0
Requires PHP: 7.4
License: GPLv2 or later
License URI: http://www.gnu.org/licenses/gpl-2.0.html

Extend helps merchants generate revenue and protect customers from damage and loss through modern product and shipping protection solutions.

== Description ==

**About Extend**

Extend helps merchants generate revenue and protect customers from damage and loss through modern product and shipping protection solutions. No cost. Total profit. Win-win.

**Extend Products**

- **Extend Product Protection**: When a product fails or is damaged accidentally, Extend repairs or replaces it. Customers buy again, merchants boost revenue on plans and new purchases.
- **Extend Shipping Protection**: When a package is lost, stolen, or damaged, Extend refunds the customer and the merchant. Customers buy again, merchants boost revenue on plans and new purchases.

== Installation ==

= Minimum Requirements =

* PHP 7.4 or greater is required (PHP 8.0 or greater is recommended)
* MySQL 5.6 or greater is recommended
* WooCommerce 7.0 or greater must be installed and activated

Visit the [Extend Documentation](https://docs.extend.com/docs/welcome-to-extend) page for more information about the Extend API.

= Automatic installation =

Automatic installation is the easiest option -- WordPress will handle the file transfer, and you won’t need to leave your web browser. To do an automatic install of Extend Protection For WooCommerce, log in to your WordPress dashboard, navigate to the Plugins menu, and click “Add New.”

In the search field type “Extend Protection For WooCommerce,” then click “Search Plugins.” Click “Install Now,” and then click "Activate".

= Manual installation =

Manual installation method requires downloading the Extend Protection For WooCommerce plugin and uploading it to your web server via your favorite FTP application. The WordPress codex contains [instructions on how to do this here](https://wordpress.org/support/article/managing-plugins/#manual-plugin-installation).

= Updating =

Automatic updates should work like a charm; as always, though, ensure you back up your site just in case.

== Frequently Asked Questions ==

= What is Extend? =

Extend helps merchants generate revenue and protect customers from damage and loss through modern product and shipping protection solutions. No cost. Total profit. Win-win.

= What do I need for the plugin to work?  =

You need to have WooCommerce 7.0 or greater installed and activated. You also need to have an Extend account and API key. For more information, visit the [Extend Documentation](https://docs.extend.com/docs/welcome-to-extend) page.

== External services ==

Extend Protection For WooCommerce relies on the Extend API to send and receive contract information. It also uses the Extend SDK to render offers. The plugin communicates with the following services:
- [Extend API](https://docs.extend.com/reference/ordersupsert-1): used to create and manage protection plans, contracts, claims, and upsell leads. In the plugin you will see the URL `https://api.helloextend.com` and `https://api-demo.helloextend.com`, which is the API endpoint for Extend's API.
- [Extend SDK](https://helloextend.github.io/extend-sdk-client): The plugin also uses Extend's SDK via `sdk.helloextend.com` to render protection offers in the frontend.
- [Extend Merchant Portal](https://merchants.extend.com/): is available for users to manage products, plans, contracts, claims, and upsell leads. It also provides enhanced reporting & dashboards: customer segmentation, catalog analysis, trends, and performance.

The plugin sends order information to the Extend API when the action `woocommerce_checkout_order_processed` is triggered, and when an order reaches one of the fulfillment order statuses configured in the plugin settings (Completed by default, via `woocommerce_order_status_{status}`), to create a contract and send the customer an email with the contract details.

When a shopper adds a protection plan, opts in to shipping protection, changes a cart that has shipping protection, or submits the checkout, the plugin asks the Extend API for the current price. These requests send the Extend store ID, product, plan and cart details, the lead token for post-purchase offers, and the shopper's IP address, so Extend can show the offers and prices for the shopper's location.

For more information on our terms of service and privacy policy, visit the links below:
- https://www.extend.com/terms
- https://www.extend.com/privacy

== Screenshots ==

1. Kaley is our automated claims agent, who adjudicates 98% of claims adjudicated in second.
2. Sell protection plans online, in-store, and in-app.
3. Extend’s Merchant Portal enables self-service management for products, plans, contracts, claims, and upsell leads. Along with Enhanced reporting & dashboards: customer segmentation, catalog analysis, trends and performance.
4. Extend's settings page in wp-admin.

== Changelog ==
= 1.4.0 2026-12-15 =
* Security - product protection and shipping protection prices are now set on the server from Extend, instead of being taken from the browser
* Security - the storefront cart endpoint now requires a nonce
* Change - the shopper's IP address is sent to Extend so offers and prices match their location. Sites behind a proxy or CDN, see Extend > Documentation
* Change - Extend responses are cached only on sites with a persistent object cache
* Add - orders sent to Extend include the offer each protection plan was sold from
* Fix - block checkout orders now record the shipping protection quote
* Note - protection plans already in shoppers' carts when the plugin is updated are removed once and can be added again

= 1.3.3 2026-12-13 =
* Security - the Extend API client secrets and cached access tokens are stored encrypted in the database, with a key derived from each environment's Store ID. Existing secrets are encrypted automatically on update. Changing a Store ID re-encrypts the saved secret, so it does not need to be re-entered

= 1.3.2 2026-12-12 =
* Security - outgoing HTTPS requests verify TLS certificates again. A global override had turned verification off for the whole site, including the request that sends the Extend API client ID and secret
* Security - contract links on the admin order screen no longer carry the store's API access token
* Security - saved client secrets are no longer sent back to the browser on the settings page. Leave the field blank to keep the saved secret
* Security - log viewer and ignored-category actions require the manage_options capability and a nonce, and no longer accept logged-out requests. The storefront log endpoint requires a nonce
* Fix - uninstalling the plugin removes its settings, credentials, cached tokens and logs, on every site of a multisite network

= 1.3.1 2026-11-12 =
* Fix - the product protection offer did not appear at all on themes whose product template fires none of WooCommerce's add to cart hooks, because the offer's scripts were loaded from that same hook. They now load on every product page, and the offer is placed next to the add to cart button when the theme renders nowhere for it to go
* Fix - turning off "Display offers on product page" also stopped the offer modal opening on add to cart, even with "Display offers in a modal (PDP and cart)" switched on. The two settings are independent again

= 1.3 2026-10-23 =
* Add - "Extend Simple Offer" block, so the product protection offer can be placed anywhere in a block (FSE) theme's product template instead of depending on a classic template hook
* Add - "Extend Shipping Protection" block for the WooCommerce Cart and Checkout blocks, with the fee applied through the Store API
* Add - "Extend Protection" category in the block inserter, grouping the plugin's blocks together
* Fix - add to cart on the product page is intercepted in the capture phase, so the protection offer still applies on themes that drive add to cart from their own capture-phase listener and stop the event before anything else sees it
* Fix - the add to cart button could be left unresponsive when adding the protection plan failed; the add to cart now continues either way
* Fix - cart normalization could re-enter itself through WooCommerce's quantity update hook until the request exhausted the memory limit
* Fix - the plugin's scripts were served with a fixed `ver=1.0.0` cache-buster, so updating the plugin left CDNs and browsers serving the previous release's JavaScript. Each script is now versioned by its own modified time

= 1.2.14 2026-10-07 =
* Add - "Fulfillment Order Statuses" setting (Product Protection tab) to choose which order statuses fulfill product protection contracts and activate shipping protection, including custom statuses such as "Delivered". Defaults to Completed, so existing stores are unchanged
* Add - `helloextend_fulfillment_order_statuses` filter to set the fulfillment statuses in code
* Fix - an order moving through more than one selected fulfillment status is only fulfilled once

= 1.2.13 2026-09-28 =
* Fix - checkout refreshed twice every time shipping protection was added, updated or removed. The second refresh was meant for "SP as line item" mode only, but the setting reached the browser as the string "0", which JavaScript treats as true, so fee mode also refreshed twice
* Fix - in "SP as line item" mode the shipping protection product is now added and removed when the shopper toggles the offer, instead of during the cart totals calculation, so a single checkout refresh shows the correct total

= 1.2.12 2026-09-25 =
* Fix - Affirm itemization for the shipping protection fee: woocommerce-gateway-affirm (3.0.8) sent fee line items in dollars while product lines were in cents, so a $6.00 fee reached Affirm as $0.06. Fee `unit_price` is now converted to cents from the order's fee totals (left untouched if already in cents), only during an Affirm checkout
* Fix - give each fee line sent to Affirm its own SKU instead of reusing the previous product's ID
* Fix - shipping protection fees of $1,000 or more were truncated to $1 because `number_format` added a thousands separator

= 1.2.11 2026-09-15 =
* Fix - the PDP "Offer Location" setting was ignored: every built-in dropdown hook fell through to `woocommerce_before_add_to_cart_button`, so the offer never moved. Only the "other" custom hook was ever honored
* Fix - the same defect pinned the shipping protection "Offer Location" to `woocommerce_review_order_before_payment`
* Fix - align the shipping protection offer location fallback with the default shown in the admin UI (`woocommerce_review_order_before_payment`)

= 1.2.10 2026-08-07 =
* Fix - variable products with a price ending in .99 get a javascript rounding error. This is standard floating-point imprecision. 74.99 can't be represented exactly in binary floating point (IEEE 754 double)

= 1.2.9 2026-07-15 =
* Fix - keep the warranty "Product"/Term metadata visible in the block Cart/Checkout order summary (it was dropped on the Store API cart refresh)

= 1.2.8 2026-07-14 =
* Fix - show the Extend plan price (not the $1 base) in the block-based Cart/Checkout (Store API) order summary
* Fix - stamp the plan price on the WooCommerce order line item so placing an order no longer reverts the warranty to $1 and skews the order total

= 1.2.7 2026-07-10 =
* Fix - keep Extend plan price on cart line when Advanced Coupons is active

= 1.2.6 2026-07-09 =
### Performance
- **Cache the Extend Product Protection product ID.** `helloextend_product_protection_id()` previously ran an unindexed `wp_postmeta.meta_value` scan on every call, across many code paths per request. The resolved ID is now stored in an autoloaded option (`helloextend_product_protection_id`) and served from memory, with a single fully-indexed query to validate it still points to a live product.
- **Self-validating cache.** On each read the cached ID is checked for existence, non-trashed status, and matching SKU; if the product is trashed, deleted, or its SKU changed, the cache re-resolves and refreshes automatically (returns null when no valid product exists).
- **Cheaper cold-path resolution.** When the cache is empty/stale, the ID is resolved via WooCommerce's `wc_product_meta_lookup` table (one row per product) instead of scanning `wp_postmeta`, with a fallback to `wp_postmeta` when the lookup table is unavailable.
- **Cache priming.** The cached ID is populated proactively on plugin activation, after plugin updates (upgrade routine), and whenever the protection product is created, so the slow resolution effectively never runs on a live request.
- Add-to-cart (AJAX) now uses the cached lookup instead of `wc_get_product_id_by_sku()` on every request.

### Fixed
- **Fatal error on load/activation** (`Call to undefined function wc_get_product_id_by_sku()`). The plugin now bootstraps on `plugins_loaded` (after WooCommerce is guaranteed loaded) instead of at file-include time, and the ID lookup no longer depends on WooCommerce functions being available.
- Activation no longer fatals when its logging/settings classes aren't yet loaded; the activation path now loads its own dependencies.
- Hardened the activator's product check against a null/false product result and replaced the deprecated `->status` access with `->get_status()`.

### Added
- Graceful admin notice when WooCommerce is not active, instead of a fatal error.
- Removal of the cached product-ID option on plugin uninstall.

= 1.2.5 2026-06-18 =
* Fix - Add to cart on an empty cart did not add the warranty item because of the cart normalization running before the item was in cart
* Fix - upgrading the module would default to disable the module and lose the enable product protection setting. 

= 1.2.4 2026-05-08 =
* Fix - Increased priority for warranty price hook so that plan prices are properly set in more scenarios.
* Fix - Fixed a bug where product prices were incorrectly set when orders were sent to Extend.


= 1.2.3 2026-03-25 =
* Feature - Added support for cart offers in WooCommerce side cart

= 1.2.0 2025-09-09 =
 * Feature - Customers now have the option to purchase a protection plan after their initial purchase. Contact Extend to learn more.
 * Fix - Any protection plans on an order will be cancelled when the line items or entire order is refunded or cancelled
 * Fix - Small bug fixes and improvements

= 1.1.3 2025-08-28 =
 * Enhancement - Product images are now synced to Extend store

= 1.1.2 2025-08-25 =
 * Fix - Versioning patch

= 1.1.1 2025-08-01 =
 * Fix - When Shipping Protection as a line item is enabled, the cart total would not correctly update when selecting or deselecting - this has been fixed
 * Fix - Resolved an issue where the default add to cart behavior was not always prevented in the modal offer
 * Feature - Logs are now passed to the backend from the site. You can now view cart offer debug logs.

= 1.1.0 2025-04-15 =
* Fix — PDP offers now pass correct quantity from input element. If the input element does not exists, it defaults to 1.
* Feature — Adds the ability to add Shipping Protection as a line item instead of a checkout fee.

= 1.0.0 2025-03-27 =
* Extend Protection For WooCommerce plugin launch.
* Initial release. Supports product and shipping protection.


