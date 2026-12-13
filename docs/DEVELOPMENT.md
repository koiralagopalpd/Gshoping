# Development setup

## Provisional compatibility baseline

The first development target is WordPress 6.2+, PHP 7.4+, MySQL 5.7+ or MariaDB 10.4+, and WooCommerce 8.0+. These are development baselines, not a guarantee that every supported combination has been tested. Before production, test the current supported WordPress/WooCommerce releases and the chosen PHP/database versions together.

## Local setup

1. Install a local WordPress environment (for example, WordPress Studio, Local, or a Docker-based WordPress environment).
2. Install and activate WooCommerce for integration testing.
3. Copy the `gshoping-core` directory into `wp-content/plugins/`.
4. Activate Gshoping Core from WordPress Admin → Plugins.
5. Confirm that the Gshoping menu appears and that the Main Store is listed.
6. Use only synthetic sample products, users and orders. Never use real customer/payment data in development.
7. Do not connect a live payment gateway, live IRD/CBMS account or production store.

## PHP quality checks

Install Composer, then run:

```sh
composer install
composer lint
composer cs
```

The GitHub Actions workflow runs PHP syntax checks and WordPress Coding Standards checks for pushes and pull requests.

## Configuration and secrets

- Keep credentials in local environment configuration or the hosting secret manager.
- Never commit `.env`, `wp-config.php`, database dumps, API keys, payment credentials or customer exports.
- The committed `.env.example` contains names/placeholders only; it must never contain real values.

## Database and migration safety

- Take a database backup and verify that it can be restored before applying schema changes to any non-disposable environment.
- Schema changes must be additive and versioned; do not drop or rewrite business tables during routine upgrades.
- Test upgrades against a copy of representative synthetic data.
- Record the plugin database schema version and test both fresh installation and upgrade from the previous version.
- Keep a rollback copy of plugin files and database before deployment.
- Never test destructive migrations on a live shop.

## Backup and restore rehearsal

1. Export the WordPress database and copy `wp-content/uploads/` and required configuration separately.
2. Store backups encrypted and outside the public web root.
3. Restore into a separate test environment, not over the live shop.
4. Verify WordPress login, WooCommerce products/orders, Gshoping branches, stock movement and audit records.
5. Record restore duration, missing files and any data mismatch before approving a release.

## Current shop-specific decisions still awaiting owner confirmation

The project defaults to NPR and Asia/Kathmandu for planning, but shop legal name/address, VAT/PAN status, tax rates, invoice wording, receipt contact details and opening hours must be supplied/confirmed before tax and receipt features are implemented. No legal tax assumptions are hard-coded at this stage.
