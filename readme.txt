=== AJSB – Shopify to Woo Price Sync ===
Contributors: atishbachhar
Author: Shuddha Coding
Author URI: https://shuddha.co.in/
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Manually copy prices, stock and descriptions from Shopify to existing WooCommerce products with one click.

== Description ==

* Four buttons under Products → Shopify Sync: Sync Prices, Sync Stock,
  Sync Descriptions and Sync All. Each shows when it last ran.
* Strictly manual: no cron jobs, no scheduled or background syncing.
* Updates only the chosen data of existing products and variations, through
  WooCommerce CRUD methods. Never creates products; images, categories,
  attributes and anything not chosen are untouched.
* Supports Shopify variants and WooCommerce variations.
* Progress bar, summary, detailed log (filterable, downloadable as CSV) and a dry-run mode.
* Handles Shopify API pagination, rate limits (cost-based throttling, HTTP 429) and retries.

= Price =

* Shopify compare-at price higher than price → regular price = compare-at price, sale price = price.
* Otherwise → regular price = price, sale price removed.
* Prices are copied as numbers; no currency conversion. The page warns when the currencies differ.

= Stock =

* Inventory tracked in Shopify → "Manage stock" on, quantity = Shopify available
  quantity (sum of all locations), backorders allowed when Shopify continues selling
  when out of stock, otherwise not allowed.
* Inventory not tracked in Shopify → "Manage stock" off, marked in stock.
* External/affiliate products cannot hold stock in WooCommerce and are skipped.

= Description =

* The Shopify product description (HTML) replaces the WooCommerce product
  description, filtered with wp_kses_post(). The short description is not changed.
* Set once per product; for variable products it goes on the parent product.

= Product matching (in this order) =

1. Shopify variant ID saved on the WooCommerce product or variation (product edit screen).
2. SKU (optional setting).
3. Parent product by saved Shopify product ID, or by the Shopify product URL in the
   Product URL field of external products (optional setting). For variable products,
   the variation whose attributes equal the Shopify variant options is used.
   A product without variations takes the price and stock of the Shopify product's first variant.

== Installation ==

1. Create a custom app in Shopify (Settings → Apps and sales channels → Develop apps)
   with the Admin API scopes `read_products` and `read_inventory`, install it, and copy
   the Admin API access token.
2. Activate the plugin, open Products → Shopify Sync, enter the
   your-store.myshopify.com address and the token, and click "Test connection".

Alternatively define the credentials in wp-config.php; they take precedence:

    define( 'SHOPIFY_STORE_URL', 'your-store.myshopify.com' );
    define( 'SHOPIFY_ACCESS_TOKEN', 'shpat_...' );

== Changelog ==

= 1.1.0 =
* Stock and description sync, with separate buttons for price, stock, description and all.
* Last run time per sync type.
* Log always keeps every update and error; "not matched" and "unchanged" rows are capped at 2,000.

= 1.0.0 =
* First release.
