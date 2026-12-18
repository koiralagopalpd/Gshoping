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
- [x] Create installable Gshoping Core plugin with activation and additive schema installation; real WordPress/WooCommerce CI verifies schema creation, version-23 upgrade, repeated-install data preservation and default account seeding.
- [x] Add capability-based roles and permissions (owner, manager, cashier, stock staff, accountant); real WordPress CI verifies the exact Gshoping capability allow-list for all five shop roles and the administrator, including removal of stale permissions.
- [x] Add admin navigation, audit logging, store readiness diagnostics and settings-change auditing; real WordPress CI verifies menu/handler registration, readiness diagnostics and that secret option values are never written to audit logs.
- [x] Add WooCommerce hooks for product saves, customer creation, order status changes and refunds; real WordPress/WooCommerce integration tests exercise catalogue persistence, order-to-ledger synchronization, duplicate status transitions, refunds and privacy-safe customer records.
- [x] Add safe uninstall/deactivation policy that preserves all business records (destructive deletion is not exposed).
- [x] Add automated foundation smoke tests and Docker-based `wp-env` real WordPress + WooCommerce integration checks in CI, including additive migration/upgrade paths, repeated installation, the full role matrix, order/refund events, audit privacy and readiness diagnostics.

### Phase 2 — Product catalogue
- [x] Use WooCommerce as the canonical product/category manager; add a Gshoping product-brand taxonomy (real WordPress CI verifies taxonomy registration, term creation and filtering).
- [x] Use WooCommerce SKU handling and add a Gshoping barcode field with duplicate checking (real WordPress/WooCommerce save, duplicate rejection, editor field rendering and CSV round-trip pass CI).
- [x] Product variants, selling prices, images and descriptions use WooCommerce native variable products and product fields; real WooCommerce CI verifies variable parent/variation creation and variation cost-price validation/save. Gshoping product-level unit selector supports pcs, kg, g, L, ml, m, cm, pack, box and dozen, with real editor field rendering checks.
- [x] Add private internal cost-price field with numeric/non-negative validation and capability/nonce checks; real WooCommerce CI verifies product/variation persistence and manager-only CSV export/import. Selling price and tax class remain WooCommerce-native; price history remains a later enhancement.
- [x] Extend WooCommerce product search to include barcode; add barcode/unit list columns and brand/unit filters (real WordPress CI verifies rendered columns, main-query unit/brand filters and barcode search SQL). Add native WooCommerce CSV columns and import/export for barcode, unit, brand and internal cost price; real native CSV export-import round-trip passes CI for barcode, unit and manager-only cost price.
- [x] Complete Nepali translations for all 36 Gshoping catalogue admin labels, brand taxonomy controls, unit choices, CSV headings, field help and validation messages when the WordPress site locale is `ne_NP`; English remains the default, other text domains and unmapped strings are unchanged, and Unicode Nepali product text is preserved. The smoke suite checks every catalogue string plus locale/domain fallbacks.

### Phase 3 — Unified inventory
- [x] Branch and store-location schema foundation (one active Main Store initially; branch management UI remains future work).
- [x] Append-only stock movement ledger, current per-branch/product/variation balances and movement-history query API.
- [x] Opening stock and controlled adjustment form with required reasons; the inventory admin page records movements and shows recent ledger history.
- [x] Transactional single-line stock movement API, atomic multi-line sale batches and idempotent WooCommerce order synchronization. Orders entering processing/completed sync their exact order lines to the Main Store ledger, including webhook execution; repeated status transitions cannot deduct twice. Insufficient stock or mismatched order lines are logged on the order for review. Idempotent partial/full refund and cancellation stock returns restore only quantities from recorded sales; refund replay and over-return checks are covered by real WordPress/WooCommerce integration tests.
- [x] Reject insufficient stock atomically. CI runs independent concurrent WordPress processes racing to sell the same balance and verifies that only one deduction commits and stock never becomes negative; duplicate idempotency-key races are also covered.
- [x] Manual damage, expiry and adjustment movements require reasons. Eligible unlinked manual movements can be reversed exactly once through a locked, linked opposite ledger entry; sales, purchases and supplier returns are deliberately excluded and must be corrected through their source workflow. Supplier purchase returns already write linked immutable stock movements and enforce received/remaining quantities and available stock.
- [x] Ledger-based low-stock report respects product-specific or store-wide WooCommerce thresholds. A daily email digest alerts the configured WooCommerce low-stock recipient (falling back to the site administrator), deduplicates an unchanged alert set, clears its fingerprint after recovery, and audits successful sends. Email delivery still depends on the owner configuring and verifying WordPress mail delivery; push notifications are not included.
- [x] Stock valuation uses moving weighted-average cost captured in immutable stock movements, excludes incomplete-cost stock with a separate warning, and calculates the full value across all positive-stock balances even when the detail table is limited.
- [x] Read-only reconciliation report compares WooCommerce-managed stock with the combined ledger quantity, includes managed items with no ledger row, and flags differences without changing either stock source.
- [x] Stock valuation uses moving weighted-average cost captured in immutable stock movements, excludes incomplete-cost stock with a separate warning, and calculates the full value across all positive-stock balances even when the detail table is limited.
- [x] Read-only reconciliation report compares WooCommerce-managed stock with the combined ledger quantity, includes managed items with no ledger row, and flags differences without changing either stock source (real WordPress/WooCommerce CI verifies mismatch reporting).

### Phase 4 — Purchasing and suppliers
- [x] Supplier records and contact details: add/edit supplier name, contact person, phone, email, PAN/VAT reference, address, notes and active/archive status; purchase-manager permission and audit events are enforced and covered by real WordPress integration tests.
- [x] Purchase orders and purchase order items: create numbered draft orders for active suppliers, validate WooCommerce products/variations and quantities/costs, calculate line totals and subtotal, atomically save header/items, audit creation and mark drafts as ordered. Real WordPress/WooCommerce integration tests verify order creation, item totals, invalid quantity rejection, archived-supplier rejection, draft-to-ordered transition, repeat-transition rejection and that creating/ordering a PO does not change stock. Goods receiving remains a separate pending workflow.
- [x] Goods receiving: record partial/full receipts against ordered purchase-order lines, prevent over-receipt, use unique request keys to block duplicate submissions, and transactionally update the Main Store balance ledger and immutable purchase movements (real WordPress/WooCommerce integration and PHP 7.4/8.1/8.2/8.3/8.4 CI passed in workflow #206).
- [x] Update inventory through auditable receiving transactions; each receipt stores its own header and line records and writes an audit event (real WordPress/WooCommerce integration CI passed in workflow #206).
- [x] Supplier invoices, partial/full payments and outstanding balances: schema v7; duplicate invoice numbers and payment request keys are rejected, partial/full payments update outstanding balances, and overpayments are blocked (real WordPress/WooCommerce + PHP 7.4/8.1/8.2/8.3/8.4 CI passed in workflow #216).
- [x] Purchase returns and supplier credit records: schema v8 and admin workflow link returns to received receipt lines, prevent over-return/replay, deduct stock transactionally, and create pending supplier credit records using original purchase cost. Real WordPress/WooCommerce integration plus PHP 7.4/8.1/8.2/8.3/8.4 syntax, smoke and coding-standard checks all passed in workflow #235.
- [x] Supplier-credit settlement: schema v9 tracks credited invoice balances and credit applications; authorized staff can apply a supplier's return credit to that same supplier's outstanding invoices. Transaction locks, duplicate request keys, over-application, invoice balance updates and admin controls passed real WordPress/WooCommerce integration and all five PHP quality checks in workflow #243.
- [x] All-time supplier balance reconciliation: supplier-wise invoice totals, payments, credits issued/applied, unused credits, closing due and posted Accounts Payable balance are displayed together; credit applications are not double-counted. Differences remain visible for investigation, and access is limited to accounting-capable users.
- [x] CSV exports for purchase activity, supplier balance reconciliation and the income statement: date validation, capability checks, nonces, UTF-8 BOM, CSV quoting and spreadsheet-formula protection are applied. Purchase order/receipt commitment values remain separate from supplier invoice liabilities.
- [x] Inventory CSV exports: stock-on-hand (up to 1,000 balances) and low-stock (up to 500 matches from the first 5,000 scanned ledger rows) can be exported for all stores or the selected active store; capability, nonce, branch validation and spreadsheet-formula protection are enforced.
- [x] Store settings audit: additions, updates and deletions under `gshoping_` and `woocommerce_` option namespaces create audit events containing only the option name and change type; previous/new values (including credentials and secrets) are never copied into the log.

### Phase 5 — Point of Sale (POS)
- [x] Responsive cashier screen, exact barcode/SKU lookup and editable cart preview (workflow #248 passed).
- [x] POS checkout creates WooCommerce orders, recalculates WooCommerce tax totals, records cash/card/bank/other payment method and cash change, and atomically deducts stock from the shared ledger with a unique sale key; insufficient cash and overselling are rejected (real WordPress/WooCommerce integration and PHP 7.4/8.1/8.2/8.3/8.4 checks passed in workflow #252).
- [x] POS fixed/percentage discounts and split tender recording are implemented with manager-only discount permission, proportional pre-tax allocation, exact tender-total reconciliation, and cash-change handling (WordPress/WooCommerce integration and PHP 7.4/8.1/8.2/8.3/8.4 checks passed in workflow #261). External payment gateway processing remains pending.
- [x] POS receipt page renders order items, discount, tax, totals, payment tenders, cash/change and store details, with a nonce-protected link and 80mm thermal-print CSS (real WordPress/WooCommerce integration and PHP 7.4/8.1/8.2/8.3/8.4 checks passed in workflow #270). This is a sales receipt, not an IRD/CBMS tax invoice.
- [x] Schema v10 adds cashier register sessions (opening float, expected/count cash, variance and open/close audit) and session-scoped parked carts with one-time resume. Checkout requires an open register; unresolved parked carts block register close. Real WordPress/WooCommerce integration (including v9→v10 additive migration, park/resume replay protection, cash reconciliation) and PHP 7.4/8.1/8.2/8.3/8.4 checks all passed in workflow #290.
- [x] POS customer returns and numbered credit notes are implemented with order-line quantity limits, request-key idempotency, fractional quantities, transactional stock restoration and balanced return journals. Cash refunds reduce the originating register session's expected drawer balance; store-credit returns do not change physical cash. Register close records cash sales, cash refunds, counted cash and variance. Card/bank gateway refunds are not performed.
- [x] Cashier register opening/closing and shift cash reconciliation with opening float, expected cash, counted cash, variance and audit records (verified in workflow #290). Physical cash-drawer hardware integration remains pending.

### Phase 6 — Online shopping storefront
- [x] Responsive storefront homepage and category navigation via the [gshoping_storefront] shortcode; displays published WooCommerce products in a mobile-responsive grid and includes product search and category filters (all six CI jobs passed in workflow #320).
- [x] Product listing supports category and brand filters, product search, sorting by newest/price/name, and pagination; brand filtering and sort controls verified in workflow #324.
- [x] Responsive WooCommerce product detail page with full description, image/gallery, stock/availability and native purchase options (real WordPress/WooCommerce integration and all six CI jobs passed in workflow #331).
- [x] Product details, variable-product options, gallery and availability are rendered through WooCommerce native product data (verified in workflow #331).
- [x] Cart and checkout shortcodes delegate to WooCommerce native cart/checkout pages; customer account shortcode delegates to native account/login/order-history functionality (all six CI jobs passed in workflows #333–#335).
- [x] Customer order history is available through the WooCommerce account page; guest order tracking uses the native order number + billing email form (all six CI jobs passed in workflows #335–#337).
- [x] Manual shipment fulfilment and customer tracking: order managers can record packed/dispatched/in-transit/delivered/issue states, carrier, tracking number, HTTP(S) tracking link and customer-visible notes; customer order details show current status and chronological progress history. WooCommerce CRUD metadata is used for HPOS compatibility, and dispatch requires a tracking number (all six CI jobs passed in workflow #355).
- [ ] Configure and test WooCommerce delivery zones, shipping rates and destination coverage; live carrier API integrations remain future work. The read-only Store readiness page now inventories each zone, location rule and enabled/disabled method, while owner destination/rate sign-off remains outstanding. Follow `docs/SHIPPING-SETUP.md`.
- [x] Customer coupon discounts and sale pricing use WooCommerce's native coupon and sale-price engine; Gshoping cart/checkout shortcodes retain native coupon validation, restrictions, totals and order records. Real WordPress/WooCommerce CI verifies sale-price rendering, product-restricted percentage coupon application, recalculated cart discount and coupon controls. Campaign scheduling, loyalty points and bespoke promotion automation are not included.
- [x] Online WooCommerce orders use the shared inventory ledger and idempotent refund/cancellation restoration, verified in workflows #156 and #169.

### Phase 6A — Store configuration and launch readiness
- [x] Add a read-only Store readiness admin page covering WooCommerce activation, NPR currency, Nepal base country, Kathmandu timezone, cart/checkout/account pages, terms page, payment methods, shipping methods, tax settings, HTTPS and transactional email review (real WordPress/WooCommerce integration and all five PHP quality jobs passed in workflow #341). The checklist detects configuration only; it does not change settings or certify legal, tax, payment or delivery compliance.
- [ ] Verify actual shop address, currency, timezone, terms, tax treatment, delivery coverage, payment provider credentials and transactional email delivery with the owner before launch.

### Phase 7 — Accounting and financial records
- [x] Add the v13 chart-of-accounts and journal schema with 15 default accounts, balanced manual double-entry posting, integer-cent validation, idempotent request keys, append-only posted entries, audit records, full reversal service and trial-balance view. The Accounting admin page and real WordPress/WooCommerce integration tests passed with all five PHP quality jobs in workflow #374. The default chart is a starting template, not an accountant-approved statutory chart.
- [x] Add accountant-facing custom account creation/editing and full journal reversal controls. System accounts are locked; accounts with posted activity keep their code/type/normal balance and cannot be deactivated; reversal creates a linked opposite entry and cannot be repeated. Real WordPress/WooCommerce integration and all five PHP quality jobs passed in workflow #384.
- [x] Add Trial Balance, account General Ledger with opening/running/closing balances, date-filtered Income Statement and as-of Balance Sheet with unclosed earnings. Reports use posted journal entries only and were integration-tested in workflow #395. These are management reports, not approved statutory/tax filings.
- [x] Automatically post finalized POS cash/bank/card/other tenders against net sales, shipping/fee income and tax; post POS checkout requests use a persistent request key to prevent duplicate orders and stock deductions when a cashier retries after a network interruption.
POS cash refunds and store-credit returns with linked, idempotent journal entries. POS return records retain net/tax split and use a customer credit-note liability account.
- [x] Post known weighted-average inventory cost and COGS for POS sales/returns and supported online WooCommerce sales/refunds/cancellations. Entries use immutable stock-cost movements; incomplete historical cost is flagged rather than guessed. Stock valuation and cost-posting integration tests pass.
- [x] Post online WooCommerce order revenue, shipping, fee and tax components to Accounts Receivable; post refund/cancellation reversals and idempotent payment settlement from AR to cash, bank, cheque or card-clearing accounts based on payment method. COD settlement and revenue retry behavior are integration-tested. External gateway onboarding, provider-side settlement feeds and fee reconciliation remain separate integrations.
- [x] Record immediate cash/bank income and expense transactions using balanced, idempotent double-entry journals, validated income/expense categories and active cash/bank asset accounts. Integration tests cover balanced entries, replay protection and invalid-account rejection (workflow #476).
- [x] Automatically post supplier stock invoices to Inventory and Accounts Payable, and partial/full cash, bank, cheque, card or other payments to Accounts Payable and the matching payment asset account. Posting is idempotent and supplier records are rolled back if journal posting fails. This basic invoice posting assumes the full invoice is stock cost; tax and non-stock charges need separate workflows.
- [x] Add a supplier subledger reconciliation report comparing invoice totals, payments, issued/applied/unused supplier credits and net supplier due against posted Accounts Payable journals. Supplier purchase returns post an idempotent journal. An owner/accountant-only repair action retries missing invoice, payment and return-credit journals from their durable source records using deterministic journal keys; every success/failure is audit-logged. Integration tests verify recovery from a missing supplier invoice journal and safe repeated retries.
- [x] Add a direct cash-flow summary from posted 10xx cash, bank and clearing ledger activity, including opening balance, period inflows/outflows, net movement and closing balance. Operating/investing/financing classifications are derived from counterpart account-code ranges, with an explicit unclassified remainder that reconciles to net cash movement. This is a management estimate, not a statutory cash-flow statement; account mapping needs accountant review.
- [x] Add manual bank statement reconciliation with non-overlapping periods, one-to-one posted-ledger matching, outstanding entries, closing-difference checks and immutable finalization. CSV imports persist statement rows, reject duplicate files/rows, validate date/amount ranges, and auto-match only unique date-and-signed-amount ledger candidates. Unmatched statement-only rows remain visible and are never auto-posted. Integration tests cover matching, duplicate-file protection, malformed rows, zero-difference reconciliation and finalized-period locking. Live bank feeds and automated journal creation for unmatched statement-only rows remain pending.
- [x] Complete customer receivables and supplier payables accounting integration. Supported WooCommerce orders, manual invoices, partial/final receipts, excess customer-credit liabilities, credit notes/applications, supplier invoices/payments/credits and repair/retry flows reconcile against AR/AP control accounts. Integration coverage verifies unpaid COD, settlement clearing, manual invoice/receipt/credit lifecycle, supplier credit allocation and idempotent journal recovery. Manual customer invoices are separate from WooCommerce/POS and do not calculate tax or qualify as IRD/CBMS tax invoices. Supplier invoices, payments and credits are journal-integrated with a read-only AP reconciliation. Supported online WooCommerce orders now show outstanding receivables by order, with payment, refund and cancellation movements grouped against account 1100; unsupported/manual postings remain visible as an unallocated difference. Integration tests verify unpaid COD balances, payment settlement clearing and ledger reconciliation. Standalone manual customer invoices and partial cash/bank/card/cheque/other receipts now post to Accounts Receivable and the selected payment account, with per-invoice receipt locking, idempotent journals and outstanding balances. Customer credit notes now debit sales returns and credit the customer-credit liability; matching customer credits can be applied partially to manual invoices with identity checks, idempotency, serialized balance updates and AR reconciliation. Receipt overpayments are split into the invoice-applied amount and a posted customer-credit liability; the receipt journal debits the full payment, the excess is available for later same-customer invoice applications, and replay protection plus receivables reconciliation are integration-tested. A recent receipt history shows invoice/customer details and received/applied/credit amounts, with a nonce- and capability-protected date-filtered CSV export capped at 5,000 rows and spreadsheet-formula protection. These invoices are separate from WooCommerce/POS orders and do not calculate tax or qualify as IRD/CBMS tax invoices.
- [x] Add exportable accounting records: posted journal lines, income statement, trial balance and account general ledger are downloadable as UTF-8 CSV with capability/nonce checks, validated date ranges, running balances and spreadsheet-formula protection for text values. Tax-control account movement is available as a non-statutory report; statutory VAT/IRD returns remain pending official specification and local tax review.
- [x] Add immutable accounting-period close records, overlap protection, posted-journal balance validation, audit events, and a posting guard that prevents new or retry journals from being backdated into closed periods. Corrections must be posted in an open period; closed periods cannot be silently edited. Integration tests cover closing, overlapping ranges, page rendering and blocked backdated journals.
- [x] Complete end-to-end accounting control-ledger reconciliation: compare AR 1100 to customer subledger, AP 2000 to supplier subledger, Inventory 1200 to known-cost stock valuation, trial-balance debit/credit totals and aggregate cash/bank 10xx balances. Differences, unsupported/unallocated postings, inventory valuation truncation and unvalued stock are surfaced for review rather than silently treated as reconciled. End-to-end POS/online order, stock-cost/COGS, refund/return and cash/AR settlement paths are covered by real WordPress/WooCommerce integration scenarios. Unmatched statement-only rows are not auto-posted; live bank feeds, provider settlement feeds and external gateway onboarding remain separate integrations.

### Phase 8 — Staff, security and audit
- [x] Reconcile the five Gshoping staff roles against an explicit capability allow-list on activation and schema upgrade; remove stale Gshoping permissions from existing roles and test the complete role matrix.
- [x] Audit trail records WooCommerce product price-field changes (field names only, never amounts), WordPress role changes, stock/sale/refund/order-status events and Gshoping/WooCommerce setting additions, updates and deletions without storing setting values. The paginated audit screen is restricted to shop owners and administrators.
- [x] Review all registered admin-post and POS AJAX endpoints: handlers use authenticated WordPress hooks, capability checks, nonce verification, sanitization and bounded exports; Gshoping registers no public unauthenticated AJAX or REST routes.
- [x] Add username-and-client-IP keyed login throttling after five failed attempts in a 15-minute window; clear the counter after successful authentication, store only an HMAC-derived transient key, and retain HTTPS secure-cookie defaults. WordPress core remains responsible for session and cookie issuance.
- [x] Integrate WordPress personal-data export and erasure for Gshoping customer invoices, receipts and credits. Erasure anonymizes customer identifiers but retains financial records and receipt links where accounting/statutory retention applies.
- [x] Add an automated WordPress/WooCommerce database backup-and-restore rehearsal to CI: export the disposable test database, reset it, restore it, run database integrity checks and verify schema version 23. The full production recovery set must also include uploads and deployment configuration; the host-specific rehearsal is documented in `docs/backup-restore.md` and remains a deployment gate.

### Phase 9 — Reports and business dashboard
- [x] Daily/monthly sales and payment reports: aggregate WooCommerce and POS orders once using HPOS-compatible WooCommerce CRUD, exclude cancelled/failed orders, report gross sales, discounts, net sales, tax, shipping, order totals and refunds by refund date, and break out paid tender totals including POS split tenders. Real WordPress/WooCommerce integration tests cover POS inclusion, one-time counting, payment breakdown, monthly grouping and invalid dates. Management reporting only; not a tax filing.
- [x] Product, category and staff performance reports: WooCommerce order lines are aggregated once, category revenue is split evenly across assigned categories, POS cashier attribution uses the linked register session, and partial/full refund line quantities and net sales are deducted from product, category and staff totals. Real WordPress/WooCommerce integration tests verify partial-refund effects across all three breakdowns.
- [x] Stock-on-hand and low-stock reports list product and variation balances by store or across all stores, with bounded detail tables, filters, CSV exports and print-friendly pages that can be saved as PDF from the browser. Recent stock movements and low-stock alerts respect the selected store filter; integration tests cover opening balances, empty branches, movement filtering and print/export handler registration. Low-stock scanning inspects up to 5,000 balance rows per report request; the daily email digest is implemented, with delivery dependent on owner mail configuration.
- [x] Purchase activity report with inclusive date filters separates purchase-order commitments, actual receipt costs, supplier invoices, payments and supplier-return credits to prevent double counting; supplier balances are reconciled per supplier against posted Accounts Payable journals, including issued/applied/unused credits and any posting difference. Integration tests cover purchase/receipt/invoice/payment/return totals and invalid dates.
- [x] Profit/loss and management cash-flow reports. Cash-flow classification uses configurable chart-code heuristics with an explicit unclassified remainder; tax control report summarizes account 2100 movements only and is not a VAT/IRD return. Accountant review is required.
- [x] CSV exports for posted journal lines, income statement, trial balance, general ledger and customer receivables reconciliation. PDF export remains deferred.

### Phase 10 — Multi-branch readiness (deferred; current release is single-store)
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
- [x] Automated foundation smoke/unit-style tests, real WordPress/WooCommerce integration scenarios, role/endpoint/security checks and regression coverage. POS integration now exercises register opening/duplicate-open rejection/closing cash reconciliation, parked-cart listing, resume/replay protection and prevention of closing with pending carts. PHP syntax, smoke and WordPress Coding Standards checks pass on PHP 7.4, 8.1, 8.2, 8.3 and 8.4; CI requires both runtime integration and quality matrix jobs to pass.
- [x] Stress-test simultaneous POS/online stock deductions with two independent WordPress processes racing to sell the same five-unit balance; verify exactly one sale commits, the competing sale is rejected, stock never goes negative, and only one movement is recorded.
- [x] Verify concurrent duplicate sale idempotency claims: two independent requests using the same sale key must create exactly one stock deduction and one movement.
- [x] Verify WooCommerce partial refunds and full returns, POS returns/credit notes, partial/full customer receipts, supplier partial receipts/payments/returns and linked accounting reversals through real WordPress/WooCommerce integration scenarios.
- [ ] Mobile usability and printer/scanner compatibility tests.
- [x] Automate disposable WordPress database export/reset/restore, integrity check and schema-version verification in CI; test additive installer upgrades and repeated installation against populated business tables. Full production recovery rehearsal must still include uploads, configuration and a staging restore.
- [ ] User acceptance testing with sample data.
- [x] Document plugin installation, schema upgrades, stock/POS/purchasing/accounting workflows, daily opening/closing and operational limitations in `docs/STORE-OPERATIONS.md` and the plugin readme.
- [ ] Tag a release only after its acceptance tests pass.

**Phase 12 manual gate:** `docs/RELEASE-ACCEPTANCE.md` contains the complete single-store owner acceptance procedure for store settings, products/stock, purchasing, POS, online orders, accounting, permissions, mobile hardware and full backup/restore. These checks require the owner's real shop configuration, devices, provider accounts and sign-off; they cannot be truthfully marked complete by automated CI.

### Phase 13 — Hosting and deployment (after software is ready)
- [x] Document host-neutral staging/production deployment gates, migration verification, monitoring, backup/restore and rollback sequence in `docs/DEPLOYMENT-RUNBOOK.md`; choosing a host and executing deployment remain owner decisions.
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
5. Group related phase work into one commit after implementation, review and all available checks pass.
6. Update this README status only when the code is actually implemented and verified.
7. Do not mark a feature complete merely because files were created.
8. Do not break or silently remove previously working functionality.

## Development integration test environment

- `.wp-env.json` provisions a disposable WordPress + WooCommerce environment using Docker; it is for automated testing only and contains no production credentials or business data.
- `gshoping-core/tests/wp-env-integration.php` checks real database tables, initial store, role capabilities, brand taxonomy, WooCommerce product CRUD, barcode duplicate rejection, unit/cost metadata, CSV import, manager-only cost export, audit writes and POS register/parked-sale lifecycle and cash reconciliation.
- The integration suite re-runs the additive installer against populated test tables and verifies that the Main Store, chart-of-account records and audit history are preserved without duplicate seed records.
- GitHub Actions runs this integration suite separately from the five-version PHP syntax/smoke/coding-standards matrix. A green result is required before marking the relevant runtime checks complete.
- Local command sequence (requires Docker and Node.js): `npm install --global @wordpress/env`, `wp-env start`, run `wp-env run cli wp --user=1 eval-file /var/www/html/wp-content/plugins/gshoping-core/tests/wp-env-integration.php`, then run `wp-env run cli wp --user=1 eval-file /var/www/html/wp-content/plugins/gshoping-core/tests/stock-race-integration.php`, and finally `wp-env stop`.

## Current release status

- Version: `0.1.0-dev`
- Current phase: Phase 12 — Quality assurance and release, scoped to a single physical store. Accounting, bank reconciliation, staff/security/audit and core management reports have real WordPress/WooCommerce integration coverage. Refund/return/partial-receipt/reversal flows, additive installer safety, database backup/restore and concurrent stock deductions are automated in CI. Multi-branch development is explicitly deferred until the owner requests it. Remaining gates include mobile/printer/scanner acceptance, owner user-acceptance testing and shop-settings verification, external payment/provider onboarding, live bank feeds, Nepal tax/IRD/CBMS verification and a full production backup/restore rehearsal.
- Production readiness: **Not ready**
- Automated stock race-condition test: implemented in CI; hardware/mobile acceptance, live provider onboarding, legal tax verification and production recovery rehearsal remain outstanding.
- Real sales, tax invoices and payment processing: **Not enabled**

### POS refund register attribution

New POS refunds are recorded against the currently open register session that actually pays the refund. This keeps cash reconciliation accurate when a customer returns goods after the original sale's register has closed. Exact retries still return the original credit note without requiring a new register session.
