# Gshoping single-store release acceptance

This checklist is the final manual acceptance gate for the single-store release. Automated CI is necessary but does not prove that the shop's real devices, settings, staff procedures, payment provider or legal invoice setup work. Do not enable live payments, issue statutory tax invoices or announce production readiness until every applicable gate below has recorded evidence and owner approval.

## 1. Test environment and safety

- Use a staging WordPress site with the same PHP, database, WordPress and WooCommerce versions intended for production.
- Use synthetic customers, products, supplier details and orders. Do not copy production personal data into GitHub or test logs.
- Confirm staging email is directed to a test mailbox and payment gateways are in sandbox/test mode.
- Record the plugin version, schema version, WordPress/PHP/WooCommerce versions, device/browser and test date.
- Start with a database backup and retain the backup outside the web root.

## 2. Store configuration gate

| Check | Expected result | Evidence |
| --- | --- | --- |
| Store identity and address | Legal business name, address, phone and receipt details match owner-approved records | Screenshot/export of settings |
| Currency and locale | NPR and intended Nepali/English locale are configured | Settings screenshot |
| Timezone | Asia/Kathmandu; opening, closing and report dates match Nepal local time | Settings + dated report |
| Customer pages | Published cart, checkout, account and terms pages are assigned and usable | Page URLs/screenshots |
| Shipping | Every intended delivery area has a tested method/rate; excluded areas cannot check out | Test orders for each zone |
| Tax | Tax settings and displayed tax treatment are approved by Nepal tax professional | Written approval; do not infer from green diagnostics |
| Email | Order, refund and account emails arrive at the intended mailbox with correct sender and content | Received test emails |
| HTTPS | Login, account, checkout and admin operate only over valid HTTPS | Browser/security check |

## 3. Product, stock and purchasing gate

Use at least three products: a normal item, a variable product and a barcode-labelled item. Include a fractional unit if the shop sells by weight or length.

1. Create/edit products, variations, SKU, barcode, unit, selling price and internal cost. Verify permissions prevent cashier access to internal cost.
2. Import and export a small CSV containing Unicode Nepali text, barcode and supported product fields. Confirm no duplicate barcode is silently accepted and no formula-like text becomes an executable spreadsheet formula.
3. Enter opening stock with a reason. Verify the stock balance and movement history.
4. Create a supplier and purchase order; receive part of the order, then the remainder. Verify stock increases only on receiving, not on creating/ordering the purchase order.
5. Attempt over-receipt and duplicate receipt submission. Both must be rejected without changing stock.
6. Record a supplier invoice, partial payment, purchase return and supplier credit application. Verify supplier due and accounting reconciliation.
7. Make an adjustment with a reason and confirm the audit/movement record identifies the actor and time.
8. Compare WooCommerce-managed stock with the Gshoping ledger. Any difference must be visible and investigated; never force a reconciliation by silently editing balances.

## 4. POS and cashier gate

1. Open a register with a known opening float. Verify cashier and opening amount.
2. Attempt a second open register for the same cashier/session; it must be rejected.
3. Scan/search products and complete cash, card/bank and split-tender sales. Check discounts, tax calculation, cash received, change and receipt totals.
4. Park a cart, list it, resume it and verify exact quantities. A resumed cart cannot be resumed twice.
5. Try to close a register while a cart is parked; closure must be blocked.
6. Close the register with a counted cash amount. Verify expected cash, counted cash and variance.
7. Try to create a sale after closure; it must be rejected.
8. Test a return and cash refund in a currently open register. Verify stock, credit note, cash drawer and accounting entries.
9. Retry the same refund request. It must return the original result without a second stock movement or journal.
10. Attempt a new cash refund after the paying register is closed; it must be blocked until a valid register is open.

Record the expected and actual cash amounts and retain the printed or PDF receipts.

## 5. Online storefront and order gate

1. Browse the storefront on a phone and desktop. Test search, category/brand filters, sorting, pagination, product gallery and variable options.
2. Configure a test sale price and product-restricted percentage/fixed coupon in WooCommerce. Apply the coupon in the cart, verify the discount and order totals, then test invalid, expired and non-applicable coupons.
3. Place a staging order as a guest and as a registered customer. Verify order history and guest tracking.
4. Verify stock is deducted once when an order enters the supported processing/completed state.
5. Repeat status transitions and webhook/retry events. Stock must not be deducted twice.
6. Test insufficient stock and concurrent checkout attempts. No negative stock or duplicate sale is allowed.
7. Test partial refund, full refund and cancellation. Only eligible quantities are restored once.
8. Test shipment status, carrier, tracking number/link and customer-visible progress.
9. Test shipping coverage and charges for each intended destination. A zone that is not served must not receive an invented rate.

Do not use live payment credentials during acceptance. A provider-approved sandbox transaction is not proof of live settlement.

## 6. Accounting and reporting gate

Using the same test period and orders:

- Confirm POS and supported WooCommerce sales post once to the journal with correct net sales, tax, shipping/fees and tender accounts.
- Confirm refunds, returns, supplier invoices/payments/credits, customer receipts and credit applications create balanced, linked entries.
- Confirm request retries do not duplicate journals.
- Confirm trial balance debits equal credits.
- Compare AR control account with customer receivables and AP control account with supplier balances.
- Compare inventory control account with known-cost stock valuation; unvalued stock and differences must remain visible.
- Confirm cash/bank balances and manual bank reconciliation match the test statement, with unmatched rows visible and never auto-posted.
- Confirm closed accounting periods reject backdated postings.
- Export reports/CSV and inspect date filters, totals, UTF-8 Nepali text and spreadsheet-formula protection.

Management reports are not statutory tax filings. Have an accountant review the chart of accounts, mappings and reports before relying on them for statutory accounts.

## 7. Staff, permissions, privacy and security gate

- Test each configured role with a separate account. Verify each role can access only its intended screens and actions.
- Verify unauthorized users cannot access exports, cost prices, refunds, accounting actions or owner settings by direct URL/AJAX request.
- Verify nonce failures and unauthenticated requests are rejected.
- Verify login throttling after repeated failures and successful-login reset.
- Verify audit events for stock, sales, refunds, settings and role changes. Confirm secrets, passwords and setting values are not copied into audit records.
- Exercise WordPress personal-data export/erasure using synthetic records. Confirm legally retained financial records remain linked but customer identifiers are anonymized as documented.

## 8. Phone, printer, scanner and cash-drawer gate

Test on the actual phone/tablet and intended browser, not only desktop emulation.

- Login, product search, barcode entry, cart editing, checkout and register close are usable at the actual screen size.
- Test the actual barcode scanner in keyboard-wedge mode and verify suffix/prefix settings do not corrupt the search field.
- Print the 80mm receipt on the intended thermal printer. Verify paper width, wrapping, Nepali glyphs, totals, tax labels, QR/barcode if used, and cut behavior.
- Test browser print and save-to-PDF fallback.
- If a cash drawer is used, verify the actual POS/printer connection and opening behavior. The software receipt alone does not prove drawer compatibility.
- Repeat after browser refresh, loss of connectivity and device sleep where applicable.

Record device make/model, OS/browser, scanner model, printer model, connection type and pass/fail evidence.

## 9. Backup and restore gate

- Create a full staging backup containing database, uploads, plugin/theme files and deployment configuration, stored outside the web root.
- Restore it to a clean staging target using the documented procedure.
- Verify database integrity, schema version, product/customer/order counts, stock balances, supplier balances, journal totals, uploaded product images and login/admin access.
- Compare key totals before and after restore; investigate any difference before acceptance.
- Record restore duration and the exact backup location/retention policy. A CI database-only rehearsal does not replace this production-like restore.

## 10. Approval and release decision

A release can be tagged only when all applicable checks above pass and the owner signs off on the evidence. Keep these separate from automated CI:

- [ ] Owner confirms shop identity, address, currency, timezone, terms and delivery coverage.
- [ ] Owner accepts phone/tablet, scanner, printer and cash-drawer behavior.
- [ ] Owner completes sample-data acceptance and signs off on stock, POS, refunds and reports.
- [ ] Accountant/tax professional confirms accounting mappings and applicable tax treatment.
- [ ] Payment provider confirms merchant onboarding and live settlement; credentials are configured privately, never committed.
- [ ] IRD/CBMS requirements and authorized integration path are confirmed in writing before any statutory invoice claim.
- [ ] Full staging backup/restore is signed off.
- [ ] Hosting, HTTPS, DNS, monitoring, access controls, backup retention and rollback plan are approved.
- [ ] Owner authorizes production launch.

**Release rule:** Any failed, untested or externally unverified applicable gate means production readiness remains **Not ready**. Do not mark a gate passed based only on code review or a green CI run.
