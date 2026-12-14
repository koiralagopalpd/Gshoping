# Gshoping Core

Core WordPress plugin for the Gshoping Nepal Retail Management System.

## Requirements
- WordPress 6.2+
- PHP 7.4+
- MySQL 5.7+ or MariaDB 10.4+
- WooCommerce 8.0+ is required for planned commerce integration; the current foundation can show its admin status without it.

## Installation
1. Upload the `gshoping-core` folder to `wp-content/plugins/`, or install its ZIP from WordPress Admin → Plugins → Add New → Upload Plugin.
2. Activate **Gshoping Core**.
3. Open the **Gshoping** menu in WordPress Admin.
4. Activation creates the initial Main Store, InnoDB stock movement/balance tables, audit table, and capability-based staff roles. Existing installations are upgraded additively to schema version 2.

## Current scope (0.1.0)
- Plugin bootstrap and activation.
- Additive database schema installation using WordPress `dbDelta`.
- Initial Main Store branch.
- Base role/capability definitions.
- Append-only audit helper with hashed IP address.
- Admin dashboard foundation.
- WooCommerce-backed product brand taxonomy.
- Product inventory barcode field with duplicate-code lookup.
- Append-only inventory movement ledger with per-branch/product/variation balances.
- Transactional stock movement API with InnoDB row locking, rollback on insufficient stock, movement history and audit records.
- Inventory admin page for authorized staff to record opening stock, receipts, returns, adjustments, damage, expiry and transfers, review recent ledger movements, see low-stock items using WooCommerce product/global thresholds, and view cost-based stock valuation restricted to accounting/manager capabilities.
- Opening/adjustment reason validation and cashier POS permission for sale movements.

## Inventory API (internal integration)
Use `Gshoping_Inventory::record_movement()` for stock changes; do not write directly to stock tables. Supported movement types are `opening`, `purchase`, `sale_return`, `adjustment_in`, `transfer_in`, `sale`, `purchase_return`, `adjustment_out`, `damaged`, `expired` and `transfer_out`. Manual opening, adjustment, damage and expiry movements require a reason in `note`. Cashiers may record `sale` and `sale_return`; other movements require `gshoping_manage_inventory`.

The API returns a movement ID on success or `WP_Error` on failure. Use `Gshoping_Inventory::get_stock_balance()` and `Gshoping_Inventory::get_movement_history()` to read the ledger state. The API does not yet synchronize WooCommerce `_stock` or automatically process online orders; those integrations are still pending.

## Not implemented yet
POS screens and transaction orchestration, WooCommerce stock synchronization, online-order reservations, purchasing workflows, accounting postings, tax invoices, payment processing, multi-branch transfer workflows and production deployment. Automatic low-stock notifications, concurrent load testing, browser-based inventory administration acceptance, branch management and POS/online-order stock integration are still pending.

**Do not use this development build for real business transactions.**
