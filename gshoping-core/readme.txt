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
4. Activation creates the initial Main Store, stock movement and audit tables, and capability-based staff roles.

## Current scope (0.1.0)
- Plugin bootstrap and activation.
- Additive database schema installation using WordPress `dbDelta`.
- Initial Main Store branch.
- Base role/capability definitions.
- Append-only audit helper with hashed IP address.
- Admin dashboard foundation.
- WooCommerce-backed product brand taxonomy.
- Product inventory barcode field with duplicate-code lookup.

## Not implemented yet
POS transactions, stock balance calculations, WooCommerce stock synchronization, purchasing workflows, accounting postings, tax invoices, payment processing, multi-branch transfers and production deployment. Product brand/barcode features still require runtime WordPress/WooCommerce acceptance testing.

**Do not use this development build for real business transactions.**
