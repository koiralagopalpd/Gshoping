# Gshoping backup and restore procedure

## What must be backed up

A complete shop recovery set includes all of the following:

1. A consistent MySQL/MariaDB database export.
2. The complete WordPress `wp-content/uploads/` directory (product images, receipts or other media).
3. The deployed Gshoping plugin and any site-specific code/configuration.
4. The WordPress configuration and deployment notes needed to reconnect the site to its database and storage.

A database export alone is not a complete shop backup because product images and uploaded documents are stored in the filesystem/object storage.

## Database backup

Run the following from the WordPress installation directory using WP-CLI:

```sh
wp db export /secure-backup-path/gshoping-$(date +%F-%H%M%S).sql
```

Store backups outside the public web root, restrict access to the backup location, encrypt off-site copies, and apply a documented retention schedule. Never commit backups to Git.

## Restore rehearsal

Use a separate staging site with the same supported WordPress, PHP, database and WooCommerce versions. Restore the database and matching uploads/code snapshot, then:

1. Run `wp db check`.
2. Run `wp core is-installed` and confirm wp-admin loads.
3. Confirm WooCommerce products, variations, orders and customer records are present.
4. Confirm Gshoping branches, stock balances/movements, purchase records, POS sessions, journals and reconciliation reports are present.
5. Confirm `wp option get gshoping_db_version` matches the plugin schema version.
6. Reconcile a sample of stock and accounting control balances against the pre-backup snapshot.
7. Record the backup timestamp, restore timestamp, software versions, checks performed and any discrepancy.

Do not rehearse a restore against the live production database. Do not issue live receipts or accept real orders from a staging restore.

## Automated CI rehearsal

The WordPress/WooCommerce integration workflow exports the disposable CI database, resets it, imports the export, runs a database integrity check and verifies the Gshoping schema version. This verifies database export/import compatibility in CI; it does not replace a production restore rehearsal or a backup of uploads and deployment configuration.

## Retention and privacy

Keep accounting evidence only for the period required by applicable Nepalese tax, accounting and other legal obligations. Gshoping's WordPress privacy eraser anonymizes customer identifiers in its own invoice and credit ledgers while retaining financial amounts and receipt links where required. Confirm retention periods with a qualified local accountant/legal adviser before configuring production deletion schedules.
