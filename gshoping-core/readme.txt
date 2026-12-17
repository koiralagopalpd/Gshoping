=== Gshoping Core ===
Contributors: koiralagopalpd
Requires at least: 6.2
Requires PHP: 7.4
Requires Plugins: woocommerce
Stable tag: 0.1.0
License: Proprietary

Gshoping Core is a WordPress + WooCommerce retail management plugin for a Nepal-based shop. The current development release is scoped to one physical Main Store with an online WooCommerce storefront.

== Requirements ==

* WordPress 6.2 or newer.
* PHP 7.4 or newer.
* MySQL 5.7 or newer, or MariaDB 10.4 or newer.
* WooCommerce 8.0 or newer (required).

== Installation ==

1. Install WordPress and activate WooCommerce.
2. Upload the `gshoping-core` folder or ZIP through WordPress Admin → Plugins → Add New → Upload Plugin.
3. Activate **Gshoping Core**.
4. Confirm the Gshoping, Inventory and Point of Sale administration pages are available to the assigned roles.
5. Confirm the Main Store exists and the database schema option is version 23.
6. Review the read-only Store readiness page and resolve owner-specific settings before testing.

Activation creates the initial Main Store, schema tables and staff capabilities. Existing sites are upgraded additively when the stored schema version differs. Deactivation and uninstall preserve business records.

== Features ==

* WooCommerce-native product catalogue, variations, brands, SKUs, barcodes, units and restricted internal cost prices.
* Append-only stock movement ledger with transactional balances, weighted-average cost, low-stock and reconciliation reports.
* Supplier records, purchase orders, partial goods receiving, supplier invoices, payments and purchase returns/credits.
* POS cashier screen with barcode/SKU lookup, register opening/closing, parked carts, discounts, split tenders, receipts and customer returns/credit notes.
* WooCommerce storefront, cart, checkout, customer account, guest order tracking and fulfilment status.
* Double-entry accounting, journal reversals, customer receivables, supplier payables, bank statement reconciliation and accounting-period controls.
* Sales, product/category/staff performance, purchase, stock, profit/loss and management cash-flow reports.
* Staff capability controls, audit trail, login throttling and WordPress personal-data export/erasure integration.
* Additive schema upgrade and record-preservation integration tests.

== Important limitations ==

* Version 0.1.0-dev; not approved for production transactions.
* Current release supports one physical Main Store. Multi-branch development is deferred.
* A Gshoping receipt is not an IRD/CBMS tax invoice. No IRD/CBMS certification or integration is claimed.
* POS tender records do not themselves charge cards or initiate external gateway refunds.
* Live bank feeds and carrier APIs are not included.
* Physical receipt printers and barcode scanners require owner acceptance testing.
* Full production recovery must include database, uploads, plugin files and site configuration.

== Development tests ==

The repository CI runs PHP syntax, smoke and WordPress Coding Standards checks across PHP 7.4, 8.1, 8.2, 8.3 and 8.4. A disposable WordPress + WooCommerce integration environment checks migrations, business workflows, accounting and refunds. A separate concurrent-process test verifies that simultaneous sales cannot oversell the same stock balance. CI also exports and restores its disposable database and checks schema version 23.

See `docs/STORE-OPERATIONS.md`, `docs/DEVELOPMENT.md` and `docs/backup-restore.md` for operating, development and recovery procedures.
