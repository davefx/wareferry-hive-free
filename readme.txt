=== Wareferry for Hive ===
Contributors: davefx
Tags: woocommerce, fulfillment, hive, warehouse, tracking
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 7.4
WC requires at least: 10.0
WC tested up to: 11.3
Stable tag: 0.1.3
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Send WooCommerce orders to Hive fulfillment, keep your stock in sync and track every parcel, without giving Hive access to your store.

== Description ==

Wareferry connects your WooCommerce store with Hive, the European fulfillment company (hive.app), using your own Hive account. Your stock sits in Hive's fulfillment centers; the plugin sends each order there, and Hive picks, packs and ships it.

I built it because most fulfilment connectors work the other way round: they ask for your WooCommerce API keys and then read your whole store. Hive's own WooCommerce integration works like that too. Wareferry pushes each order to Hive with only the fields needed to ship it, through Hive's Merchant API. Hive never gets credentials to your store.

**Heads-up:** the plugin is written against Hive's official API documentation (Merchant API v2) and tested against scripted API answers, but it has not been run against a Hive account yet. On development sites it uses a simulated warehouse automatically.

**What you need from Hive:** API keys. Hive lets admins of merchants on its Hive Pro+ plan generate them; on other plans you have to request them from Hive.

= Free version =

No order limits, no trial period.

* Your own Hive API key, production or staging, with a connection test that also finds your "Hive API" sales channel.
* Hive chooses the warehouse that ships each order. Leave the carrier to Hive, or name your preferred carrier.
* A "Fulfilled by" selector on products and variations, and an optional SKU override for Hive.
* Send an order from the order screen; Hive's answer is checked in the background, including orders Hive puts on hold or blocks.
* Hive order number and carrier tracking on the order (also when Hive ships it in several parcels), the current delivery status on demand, and cancellation while Hive still accepts it.
* Tracking number and link in the customer emails and in My Account, and for Advanced Shipment Tracking or WooCommerce Shipment Tracking if you use them.
* A "Fulfilled by" column and filter on the products list, and "Fulfilled by" in bulk edit.
* Masked request log (no personal data or secrets) for troubleshooting, and a section in WooCommerce → Status.

= Several fulfillers in one store =

Wareferry is a family of plugins, one per fulfiller (Hive, ShipBob, JD Logistics, WINIT and more to come). With more than one active, they work as one: a single fulfilment panel on each order, a single orders column, a warning if products are left assigned to a fulfiller whose plugin is gone, and Tools → "Wareferry: switch fulfiller" to move products from one fulfiller to another with a preview.

= Pro =

For stores that ship in volume:

* Automatic sending when an order reaches a status, bulk actions, tracking updates every two hours and, optionally, order completion on delivery.
* Stock sync every hour from Hive's available quantities (for all Hive warehouses or one), minus orders Hive has not received yet, with a minimum shelf life to sell for batch-tracked products.
* Batches and expiry dates: per-product panel, a batch report with CSV export, a weekly "batches expiring" email, an optional "Best before" date on product pages, and traceability (which batch each order received, with a recall search).
* Routing rules when a product is stocked at more than one fulfiller (by country, by stock, by priority), a "partially shipped" email, scheduled switches and re-sending of unpicked orders.
* Product registration at Hive from WooCommerce (name, weight, barcode, country of origin, HS code, image, batch tracking).

Hive's API has no shipping quotes and no list of delivery services, so this plugin offers neither cost estimates nor a carrier picker.

= Compatibility =

* WooCommerce High-Performance Order Storage (HPOS) and the legacy order storage.
* WooCommerce Cart and Checkout blocks.
* Translations: Spanish.

= Disclaimer =

Wareferry for Hive is an independent project. It is not affiliated with, endorsed by or sponsored by Hive or Hive Technologies GmbH. "Hive" is used only to describe what the plugin connects to.

== External services ==

The "More plugins" link at the bottom of this plugin's settings (WooCommerce > Settings > Integration) lists the author's other plugins from a list included in this plugin; nothing is downloaded. When an administrator opens it, the browser shows those plugins' icons from WordPress.org (ps.w.org), as WordPress's own plugin installer does.

== Frequently Asked Questions ==

= What do I need from Hive? =

A Hive account with stock in its fulfillment centers, and an API key. In the Hive app, go to Settings → Sales channels, click Set up on the Hive API card and generate a key under API keys. Keys are self-serve for admins on Hive Pro+; if the card shows Request instead of Set up, Hive has to enable it for you.

= Which sales channel do orders go to? =

To your Hive API sales channel. If your Hive account has only one sales channel, the plugin uses it. If it has several, the connection test lists them with their IDs, and you enter the ID of the Hive API one in the settings.

= Should I keep Hive's own WooCommerce integration? =

Not for the same store: both would send the same orders. The plugin warns you if it finds a WooCommerce API key whose description mentions Hive.

= How do I try it without a Hive account? =

Hive gives staging accounts through its account managers. Without any account, sites whose environment type is `local` or `development` use a simulated warehouse; you can turn it on elsewhere with `define( 'WFHIVE_MOCK_API', true );` in `wp-config.php`. Never use it on a live store: simulated orders are not shipped.

= Does it work with HPOS? =

Yes. The plugin declares compatibility with High-Performance Order Storage and only reads and writes order data through the WooCommerce order API.

= Does Hive get access to my store? =

No. Hive's own WooCommerce integration asks you to share WooCommerce API keys with Hive, which lets it read all your orders and customers. This plugin works the other way round: your store sends each order to Hive, and Hive never gets credentials to your store.

= What data is sent to Hive? =

Only what is needed to ship an order that goes to Hive: the recipient's name and address, the email and the phone only if you turn each of them on, and the SKUs, quantities and unit prices (Hive uses prices for customs papers and return labels), with the order date and currency. Other orders, other customers and your order history are never sent.

== Changelog ==

= 0.1.3 =
* Pro: fixed a fatal error ("Class WC_Email not found") that could stop the Pro version from loading.
* On local and development sites, the settings screen and the connection test say when the simulated warehouse is in use and how to turn it off, and its warehouse and service lists are no longer kept after switching to the real API.
* The "More plugins" list is included in the plugin: nothing is downloaded from davefx.com any more.
* An order check that finds the same state again no longer adds an order note.
* The fulfiller assigned to each order line is no longer shown as item meta on the order screen.
* Pro: the batches panel shows only on products this plugin handles, with a Warehouse column when the batches are in more than one warehouse.
* Pro: the batch report names variations in plain text.

= 0.1.2 =
* When the store cancels or fully refunds an order already sent, the plugin asks Hive to cancel it too.
* The site administrator gets an email when Hive rejects an order (filter `wfhive_failure_notice_recipient` to change or turn off the recipient).
* An unexpected error while sending an order no longer leaves it stuck: it is checked again like a connection error.
* Pro: one order that fails during the scheduled tracking sync no longer stops the others.
* Pro stock sync: an incomplete or malformed stock answer from Hive stops the sync and changes nothing, instead of setting products to 0.
* Pro stock sync: orders cancelled at the warehouse while still open in the store count as pending; refunded units do not.
* Pro stock sync: the stock is moved by the difference, so a sale made while the sync runs is not given back; products are saved only when their batches change; only one run at a time, and a run that reads too slowly writes nothing.
* The styles of the "More plugins" list are loaded with wp_add_inline_style() instead of a <style> tag.

= 0.1.1 =
* Optional "Order reference prefix" setting: goes before the order number in the reference sent to the warehouse, so stores that share one warehouse account, or a reinstalled store numbering again, do not have orders rejected as duplicates.

= 0.1.0 =
* First release: Hive Merchant API v2 client (orders, status, tracking, cancellation, warehouses, stock by batch with expiry dates, shipped batches, product registration), privacy text, Spanish translation.
