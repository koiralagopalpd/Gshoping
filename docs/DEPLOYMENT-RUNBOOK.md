# Gshoping deployment runbook

This runbook defines the safe sequence for staging and production deployment of the single-store Gshoping release. It is intentionally host-neutral: no provider is selected, no infrastructure is provisioned and no production credentials are assumed. Complete the applicable Nepal legal/data-location checks before selecting a host.

## 1. Hosting decision gate

Do not choose production hosting until the owner and qualified local adviser have confirmed:
- WordPress, WooCommerce, required PHP version/extensions and MySQL/MariaDB compatibility.
- Hosting location, backups, support access and any applicable Nepal data-location, privacy, tax or sector obligations.
- Adequate CPU, memory, PHP workers, database capacity, storage and traffic limits for WooCommerce and POS usage.
- TLS certificate support, DNS control, outbound transactional email and scheduled task reliability.
- Automated database and uploads backups, retention, off-site storage and a documented restore path.
- Access controls, MFA availability, security patching, malware response and incident support.
- Exportability of database, uploads and configuration, and a practical exit/migration path.

Record the provider, plan, region, technical limits, backup retention, support contact, renewal cost and owner approval outside Git. Never commit credentials, private keys, customer exports or production database dumps.

## 2. Staging environment

1. Create a separate staging site and database; do not test deployment against production.
2. Install supported WordPress, WooCommerce and the exact Gshoping plugin release candidate.
3. Enforce HTTPS and restrict staging access with authentication or network controls.
4. Disable real payment settlement. Use provider sandbox credentials only if the owner has an approved test account.
5. Route all mail to a controlled test mailbox or disable external delivery.
6. Use synthetic products, suppliers, customers and orders. If production data is ever needed, obtain approval and minimize/anonymize it first.
7. Record WordPress, WooCommerce, PHP, database, plugin and schema versions.

## 3. Release and installation

1. Select a reviewed commit from main; confirm the associated GitHub Actions run is green, including the WordPress/WooCommerce integration job and every supported PHP quality job.
2. Review the commit diff and release notes. Do not deploy a failed, queued or partially completed workflow.
3. Back up the staging database and uploads before updating.
4. Install/update the plugin through the approved WordPress deployment method.
5. Confirm activation and schema upgrade complete without warnings. Check the stored Gshoping schema version against the plugin's current schema version.
6. Open the Gshoping dashboard, Store readiness, products, inventory, purchasing, POS, accounting and reports. Confirm expected menus and role restrictions.
7. Run the full owner acceptance checklist in docs/RELEASE-ACCEPTANCE.md. Record evidence, date, tester and outcome for each applicable check.

## 4. Data migration

For an existing shop, prepare a migration inventory before moving any live data:
- Product and variation counts, SKU/barcode uniqueness, categories, brands and stock units.
- Customers and orders, including refunds and order statuses.
- Suppliers, purchase orders, receipts, supplier invoices, payments and credits.
- Stock balances and immutable movement history.
- POS registers, sales, returns and cash reconciliation.
- Accounts, journal entries, customer/supplier balances and bank reconciliation records.
- WordPress users, roles, pages, media uploads, settings and required plugin configuration.

Before migration, freeze stock-changing activity or agree a controlled cutover window. Take a complete source backup. Import into staging first, then compare source and destination counts and financial/stock totals. Investigate every difference; do not silently adjust ledger records to force a match. Keep the source system read-only until owner sign-off and rollback expiry.

## 5. Production security and operations

Before opening public traffic:
- Enforce HTTPS across login, admin, account, checkout and storefront; redirect HTTP to HTTPS.
- Use unique named staff accounts, least-privilege Gshoping roles and MFA where supported. Remove unused accounts.
- Set strong unique administrator credentials and protect hosting, DNS, email and payment-provider accounts.
- Keep WordPress core, WooCommerce, Gshoping and other plugins updated through a tested change process.
- Disable unused plugins, themes, file editing and unnecessary services. Restrict database and server administration.
- Configure transactional email and verify delivery to real owner-controlled mailboxes.
- Configure backups for both database and uploads, off-site retention and access restrictions. Back up deployment configuration separately without exposing secrets.
- Configure uptime, PHP/database error, disk-capacity, backup-failure and security alerts. Do not log passwords, payment secrets or unnecessary customer personal data.
- Document who responds to incidents, how to suspend checkout, and how to contact the host/provider.

## 6. Backup and restore acceptance

A database-only restore is insufficient for a complete WordPress recovery. Include:
- Database dump with schema and business records.
- WordPress uploads/media.
- Gshoping plugin release and other required code/configuration.
- Safe copies of required deployment settings and secret references (not plaintext secrets in the repository).

Perform a restore into an isolated environment. Verify WordPress login, plugin activation, schema version, product/media links, stock ledger balances, open/closed register records, purchasing, accounting totals, customer order history and audit history. Record recovery time and any data loss window. Do not claim production recovery readiness until the host-specific rehearsal passes.

## 7. Go-live and rollback

Go-live requires all of the following:
- Owner-approved shop identity, NPR currency, Nepal timezone, tax treatment and receipt content.
- Tested delivery zones, rates and unsupported-destination behavior.
- Real mailbox delivery test and owner-approved payment provider onboarding/test evidence.
- Mobile usability and actual printer/barcode-scanner acceptance on the shop's devices.
- User acceptance testing with representative staff and sample data.
- Accountant/tax-professional review where applicable, plus separate official IRD/CBMS confirmation before statutory invoicing claims.
- Successful full backup/restore rehearsal, monitoring, incident contacts and a written rollback plan.
- Owner's explicit approval of the cutover window.

Rollback plan:
1. Stop new online checkout and POS activity using the agreed operational procedure.
2. Record the cutover time and preserve logs/audit evidence.
3. Restore the last verified database, uploads and matching code/configuration set in the approved recovery environment.
4. Verify stock, orders, payments, register cash, supplier balances and accounting totals before reopening.
5. Reconcile any transactions created after the backup from provider and paper records; never discard or recreate financial/stock activity without an audited correction.
6. Reopen only after the owner confirms the restored system is correct.

## 8. Deployment record

Keep a deployment record outside Git containing:
- Environment and hosting provider/region.
- Release commit SHA, plugin version and schema version.
- WordPress, WooCommerce, PHP and database versions.
- Backup identifiers and restore-test evidence.
- Migration counts and reconciliation sign-off.
- Acceptance test evidence and unresolved issues.
- Deployment start/end, operator, owner approval and rollback decision.

**Current boundary:** this document is a procedure, not proof of deployment. Hosting selection, legal verification, provider onboarding, production migration and go-live remain blocked until the owner supplies the required decisions and evidence.