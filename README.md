# Gshoping — NRMS (Nepal Retail Management System)

A unified retail management platform for a Nepal-based shop. The first release supports one physical store, with a data model designed to allow additional branches later.

**Development rule:** build and test the software before choosing production hosting. Do not connect real customer payments or issue tax invoices until the relevant integrations and legal requirements have been verified.

## Project principles

- WordPress + WooCommerce as the foundation.
- Custom Gshoping modules for POS, inventory, purchasing, accounting, staff controls and reporting.
- One shared product, customer, order and stock data source; avoid duplicate records.
- Online orders and counter sales must use the same inventory ledger.
- Stock-changing operations must be atomic and protected against overselling.
- Keep the system modular, documented, versioned and testable.
- Nepali and English interface support.
- Phone-friendly administration and POS screens.
- Never store passwords, API keys, payment secrets or customer data in Git.
- Keep IRD/CBMS e-invoicing integration as a separately verified compliance phase. Do not claim IRD approval without confirmation.

## Ordered development roadmap

Status legend: `[ ]` Not started · `[~]` In progress · `[x]` Implemented · `[!]` Blocked / needs external verification.

### Phase 0 — Project foundation and requirements
- [x] Create the Gshoping GitHub repository.
- [x] Record the ordered development roadmap in this README.
- [ ] Confirm shop profile, currency (NPR), timezone (Asia/Kathmandu), tax settings and receipt details.
- [x] Define provisional supported WordPress, PHP, MySQL/MariaDB and WooCommerce development baselines (final compatibility matrix requires runtime testing).
- [x] Establish initial WordPress coding standards, module boundaries, Composer checks and versioning baseline.
- [x] Add development setup instructions and a placeholder-only sample configuration.
- [x] Document backup, restore rehearsal and additive migration safety procedures.

### Phase 1 — WordPress/WooCommerce core integration
- [~] Create installable Gshoping Core plugin with activation and additive schema installation (runtime installation test still pending).
- [~] Add capability-based roles and permissions (owner, manager, cashier, stock staff, accountant); runtime permission tests still pending.
- [~] Add admin navigation and basic audit logging; settings and health checks still pending.
- [~] Add WooCommerce hooks for product saves, customer creation, order status changes and refunds; live WordPress/WooCommerce event tests still pending.
- [x] Add safe uninstall/deactivation policy that preserves all business records (destructive deletion is not exposed).
- [~] Add automated foundation smoke tests for schema creation, initial store, role capabilities, hashed-IP audit logging and WooCommerce hook registration. A Docker-based `wp-env` environment with real WordPress + WooCommerce integration checks is now wired into CI; migration/upgrade paths, full role matrix and complete order/refund event coverage remain pending.

### Phase 2 — Product catalogue
- [~] Use WooCommerce as the canonical product/category manager; add a Gshoping product-brand taxonomy (runtime admin verification pending).
- [~] Use WooCommerce SKU handling and add a Gshoping barcode field with duplicate checking (real WordPress/WooCommerce save, duplicate rejection and CSV callback persistence now pass CI; full admin-screen verification remains pending).
- [~] Product variants, selling prices, images and descriptions use WooCommerce native variable products and product fields; real WooCommerce CI now verifies variable parent/variation creation, variation cost-price save, invalid-value rejection, blank clearing and nonce rejection (variation editor visual workflow remains pending); Gshoping product-level unit selector added for pcs, kg, g, L, ml, m, cm, pack, box and dozen (runtime editor verification pending).
- [~] Add private internal cost-price field with numeric/non-negative validation and capability/nonce checks; base-product and variation-specific cost fields with automated validation added (runtime verification and cost history remain pending). Selling price and tax class remain WooCommerce-native; price history remains pending.
- [~] Extend WooCommerce product search to include barcode; add barcode/unit list columns and brand/unit filters (real WordPress CI now verifies rendered barcode/unit columns, main-query unit/brand filters and barcode search SQL; full browser admin-screen verification remains pending). Add native WooCommerce CSV columns and import handling for barcode, unit, brand and internal cost price; cost-price export/import is restricted to WooCommerce managers and import validates units, barcode length/uniqueness and non-negative cost (automated tests and real WooCommerce native CSV exporter/importer round-trip now pass CI for barcode, unit and manager-only cost price; browser admin workflow remains pending).
- [~] Add Nepali translations for all Gshoping catalogue labels, CSV headings and catalogue validation messages when the WordPress site locale is `ne_NP`; English remains the default and Unicode Nepali product text is supported by WordPress/WooCommerce (automated locale, CSV-heading, validation-message and Unicode smoke checks added; real admin-screen and content-entry verification pending).

### Phase 3 — Unified inventory
- [ ] Branch and store-location foundation (one active store initially).
- [ ] Stock ledger and stock movement history.
- [ ] Opening stock and controlled stock adjustments with reasons.
- [ ] Atomic stock deduction/reservation for POS and online orders.
- [ ] Prevent overselling under simultaneous checkout/counter sales.
- [ ] Returns, damaged/expired stock and reversal movements.
- [ ] Low-stock alerts and stock valuation.
- [ ] Reconciliation report comparing ledger and on-hand quantities.

### Phase 4 — Purchasing and suppliers
- [ ] Supplier records and contact details.
- [ ] Purchase orders and purchase order items.
- [ ] Goods receiving with partial/full receipt support.
- [ ] Update inventory through auditable receiving transactions.
- [ ] Supplier invoices, payments and outstanding balances.
- [ ] Purchase returns and supplier credit records.

### Phase 5 — Point of Sale (POS)
- [ ] Fast, responsive cashier screen.
- [ ] Barcode scanner input and product lookup.
- [ ] Cart, quantity, discount and tax calculation.
- [ ] Cash, card and split-payment recording (payment gateway integration separately).
- [ ] Complete sale using the shared inventory ledger.
- [ ] Receipt layout and print support.
- [ ] Park/resume sale and cashier register sessions.
- [ ] Returns, exchanges, refunds and credit notes.
- [ ] Cash drawer opening/closing and shift reconciliation.

### Phase 6 — Online shopping storefront
- [ ] Responsive storefront home page and navigation.
- [ ] Product listing, categories, brands, search and filters.
- [ ] Product details, variants, gallery and availability.
- [ ] Cart, checkout and customer account.
- [ ] Order history, order status and delivery tracking.
- [ ] Delivery zones, shipping rates and fulfilment workflow.
- [ ] Coupons and promotions.
- [ ] Online orders use the same stock controls as POS.

### Phase 7 — Accounting and financial records
- [ ] Chart of accounts and double-entry journal foundation.
- [ ] Sales, purchases, receipts, payments and refunds posting rules.
- [ ] Expenses and income entries.
- [ ] Cash/bank accounts and cash-flow reporting.
- [ ] Cost of goods sold and gross/net profit reports.
- [ ] Customer receivables and supplier payables.
- [ ] Tax summaries and exportable records.
- [ ] Period closing and correction/reversal audit trail.
- [ ] Reconciliation tests for sales, stock, cash and journal totals.

### Phase 8 — Staff, security and audit
- [ ] Role-based access control for every sensitive action.
- [ ] Audit trail for price, stock, sale, refund, user and settings changes.
- [ ] Secure REST/AJAX endpoints, nonce checks and input validation.
- [ ] Rate limiting and safe session handling where applicable.
- [ ] Privacy-conscious customer data handling and retention settings.
- [ ] Backup/restore verification and security review.

### Phase 9 — Reports and business dashboard
- [ ] Daily/monthly sales and payment reports.
- [ ] Product, category and staff performance reports.
- [ ] Stock-on-hand, stock movement and low-stock reports.
- [ ] Purchase and supplier balance reports.
- [ ] Profit/loss, cash flow and tax summary reports.
- [ ] Export to CSV/PDF where appropriate.

### Phase 10 — Multi-branch readiness
- [ ] Branch-specific stock and registers.
- [ ] Inter-branch transfers and transfer audit trail.
- [ ] Branch permissions and consolidated reporting.
- [ ] Test data isolation and concurrent stock operations across branches.

### Phase 11 — Nepal tax / IRD / CBMS compliance (external verification required)
- [ ] Confirm current legal requirements for this business and invoice type with IRD/tax professional.
- [ ] Verify approved/registered provider and Nepal data-location requirements before selecting production hosting.
- [ ] Confirm required agreement, notification and data-separation obligations.
- [ ] Implement the required invoice format and numbering rules only after verification.
- [ ] Integrate CBMS/IRD web service/API according to current official specifications.
- [ ] Test submission, acknowledgement, retry, correction, cancellation and audit records in the authorized test environment.
- [ ] Obtain formal confirmation before production use.

### Phase 12 — Quality assurance and release
- [ ] Unit, integration, security and regression test suites.
- [ ] Test simultaneous online/POS sales and stock race conditions.
- [ ] Test refunds, returns, partial receipts and accounting reversals.
- [ ] Mobile usability and printer/scanner compatibility tests.
- [ ] Backup/restore and migration rehearsal.
- [ ] User acceptance testing with sample data.
- [ ] Document installation, upgrades, recovery and daily operation.
- [ ] Tag a release only after its acceptance tests pass.

### Phase 13 — Hosting and deployment (after software is ready)
- [ ] Compare development/staging and production hosting requirements.
- [ ] Choose hosting based on WordPress compatibility, reliability, security, backups and applicable Nepal compliance.
- [ ] Deploy staging and run full acceptance tests.
- [ ] Configure HTTPS, DNS, backups, monitoring and access controls.
- [ ] Migrate verified data and validate record counts/totals.
- [ ] Go live only after owner approval and rollback plan are ready.

## Data ownership and integration boundaries

- WooCommerce owns the canonical product, customer, online order and refund records wherever practical.
- Gshoping owns POS/register, stock ledger, purchasing, supplier, accounting, branch, audit and operational records.
- Every sale channel must create consistent stock and accounting events; no direct unlogged stock edits.
- External payment providers, delivery providers and IRD/CBMS are integrations, not sources of truth for the internal ledger.
- Never place live credentials or production personal data in this repository.

## Development tracking

For every task:
1. Inspect the current repository and relevant code before editing.
2. Implement only the next unfinished roadmap item (or a clearly required subtask).
3. Add/update tests and documentation.
4. Run available checks; report checks that could not be run.
5. Commit with a clear message.
6. Update this README status only when the code is actually implemented and verified.
7. Do not mark a feature complete merely because files were created.
8. Do not break or silently remove previously working functionality.

## Development integration test environment

- `.wp-env.json` provisions a disposable WordPress + WooCommerce environment using Docker; it is for automated testing only and contains no production credentials or business data.
- `gshoping-core/tests/wp-env-integration.php` checks real database tables, initial store, role capabilities, brand taxonomy, WooCommerce product CRUD, barcode duplicate rejection, unit/cost metadata, CSV import, manager-only cost export and audit writes.
- GitHub Actions runs this integration suite separately from the five-version PHP syntax/smoke/coding-standards matrix. A green result is required before marking the relevant runtime checks complete.
- Local command sequence (requires Docker and Node.js): `npm install --global @wordpress/env`, `wp-env start`, then `wp-env run cli wp --user=1 eval-file /var/www/html/wp-content/plugins/gshoping-core/tests/wp-env-integration.php`, and finally `wp-env stop`.

## Current release status

- Version: `0.1.0-dev`
- Current phase: Phase 2 — Product catalogue (catalogue features and Nepali labels implemented; real WordPress/WooCommerce CI integration suite passes (including DB tables, roles, barcode duplicate rejection, CSV callback persistence and manager-only cost export); variation CRUD/validation, catalogue query/column integration and native WooCommerce CSV export-import round-trip checks now pass CI; visual wp-admin workflows remain incomplete)
- Production readiness: **Not ready**
- Real sales, tax invoices and payment processing: **Not enabled**
