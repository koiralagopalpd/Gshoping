# Gshoping store operations guide

## 1. Release scope and safety

This guide describes the current development build for **one physical store (Main Store)** with a WooCommerce online storefront. Multi-branch functionality is deferred.

**Current release: 0.1.0-dev / database schema 24. Production use is not approved.** Use a disposable or staging site with synthetic products, customers and orders until mobile/printer/scanner acceptance, owner acceptance, production recovery rehearsal, payment-provider onboarding and Nepal tax/IRD/CBMS verification are complete.

Gshoping POS tenders record how a cashier says a customer paid; they do not themselves charge a bank card or initiate an external gateway refund. A Gshoping receipt is not an IRD/CBMS tax invoice.

## 2. Requirements and installation

Development compatibility baseline:

- WordPress 6.2 or newer.
- PHP 7.4 or newer.
- MySQL 5.7 or newer, or MariaDB 10.4 or newer.
- WooCommerce 8.0 or newer (required).

Installation:

1. Install WordPress and activate WooCommerce first.
2. Upload the `gshoping-core` plugin folder or its ZIP through WordPress Admin → Plugins → Add New → Upload Plugin.
3. Activate **Gshoping Core**.
4. Confirm the Gshoping, Inventory and Point of Sale administration pages are available to the appropriate roles.
5. Confirm the initial **Main Store** exists and the Gshoping database option is schema version `24`.
6. Open the Store readiness page and review each warning/critical item. The page reports configuration; it does not configure settings or certify legal compliance.

Activation creates or upgrades Gshoping tables additively and reconciles the staff capability roles. Later plugin requests automatically run the additive installer when the stored schema version differs. Deactivation and uninstall preserve business records.

## 3. Shop setup before sample transactions

An owner should verify the following in WordPress and WooCommerce:

- Legal shop name, address, phone and receipt contact details.
- NPR currency, Nepal base country and Asia/Kathmandu timezone.
- WooCommerce cart, checkout, account and terms pages.
- Product tax classes and rates with a Nepal-qualified accountant.
- Shipping zones, delivery rates and destinations.
- Payment methods and transactional email delivery.
- HTTPS, administrator accounts, staff roles and password security.

Do not enter live gateway credentials into Git or development files. Do not treat the readiness screen as a tax or payment approval.

## 4. Product catalogue

WooCommerce is the canonical product catalogue.

1. Create products, categories, brands, images, descriptions and selling prices in WooCommerce Products.
2. Set a unique SKU and, where used, a unique Gshoping barcode.
3. Select the product unit (for example pcs, kg, g, L, pack or box).
4. Enter the internal cost price only with an authorized manager/accounting role.
5. For variants, maintain the parent product and each WooCommerce variation.
6. Use WooCommerce's native CSV import/export for supported catalogue fields; cost-price export is permission restricted.

Do not store internal cost price in public product descriptions or customer-facing metadata.

## 5. Opening stock and purchasing

- Record opening stock through the inventory movement screen and provide a clear reason/reference.
- Create suppliers before creating purchase orders.
- A purchase order is a commitment; it does not increase stock.
- Record actual goods received against the ordered lines. Partial receipts are supported; over-receipt and duplicate request replay are rejected.
- Enter supplier invoices and payments against the correct supplier. Supplier return credits must reference the received goods/return workflow.
- Review stock movement history and stock-on-hand reports after receiving goods.
- Do not edit Gshoping stock tables directly. Stock changes must use the inventory ledger workflow/API so quantity, valuation, movement history and audit trail remain consistent.

The inventory ledger uses transactional stock balances and rejects sales that would make stock negative. Online WooCommerce orders and POS sales use the shared sale-batch mechanism. Investigate any order marked with a stock synchronization error; do not silently force a balance.

## 6. Daily POS operation

Before opening:

1. Sign in with an assigned cashier account; do not share administrator credentials.
2. Check the Main Store stock and any low-stock warnings.
3. Open the cashier register session and enter the actual opening cash float.
4. Confirm barcode/SKU lookup returns the intended product, selling price and ledger quantity.

During sales:

1. Scan or enter the exact barcode/SKU and review product, quantity and price.
2. Check discounts; manager-only discount permission applies.
3. Review the final cart, tax and total before checkout.
4. Record the tender(s) accurately. Split tender and cash change are supported.
5. Print the receipt from the receipt page. Thermal print styling targets 80 mm, but the actual printer must be tested before deployment.
6. Park a sale only when needed and resume it through the same register session.

At closing:

1. Resolve parked carts before closing the register.
2. Count the physical cash drawer.
3. Enter counted cash and review expected cash and variance.
4. Close the register and investigate any variance before the next shift.

POS payment methods are accounting records only unless a separately approved payment provider integration is configured and tested.

## 7. Online storefront and fulfilment

The customer-facing pages use WooCommerce data and checkout. The available shortcodes are:

- `[gshoping_storefront]` — product storefront.
- `[gshoping_cart]` — WooCommerce cart.
- `[gshoping_checkout]` — WooCommerce checkout.
- `[gshoping_account]` — customer account and order history.
- `[gshoping_order_tracking]` — guest order tracking.

Order managers can record fulfilment states, carrier, tracking number/link and customer-visible notes. Verify shipping zones, rates, email notifications and actual delivery coverage with sample orders before launch. Live carrier APIs are not included.

Follow [`docs/SHIPPING-SETUP.md`](SHIPPING-SETUP.md) to create specific-first zones, configure only owner-approved NPR rates, keep the unmatched-destination zone closed when service is unavailable, and run the destination acceptance matrix.

## 8. Returns, refunds and customer credits

- Process online order refunds through the WooCommerce order/refund workflow. Gshoping restores only the eligible sold quantity and prevents duplicate refund processing.
- Process counter-sale returns through the POS return/credit-note workflow, checking the original order line and remaining returnable quantity.
- Record whether a return is a cash refund or store credit correctly; the register cash expectation changes only for cash actually paid from that register.
- External card/bank refunds must be completed and confirmed with the payment provider separately.
- Customer credit notes and supplier credits are accounting records; apply them only to the matching customer/supplier.

Do not issue duplicate refunds because a page timed out. Check the original order, refund or credit note history first.

## 9. Accounting and reports

Gshoping includes a starter chart of accounts, double-entry journals, customer receivables, supplier payables, period closing, manual bank-statement reconciliation and management reports.

- Review sales, payment, purchase, stock, supplier and customer reports regularly.
- Reconcile Accounts Receivable, Accounts Payable, inventory valuation, cash/bank and trial balance differences.
- Import bank statement CSVs and match only clear, unique candidates. Unmatched statement rows are not automatically posted.
- Use linked reversal entries for corrections; do not edit posted journal history.
- Review the cash-flow account classifications and chart of accounts with an accountant.

These reports are management tools, not statutory financial statements, VAT returns or tax filings. Manual customer invoices do not calculate tax and are not IRD/CBMS tax invoices. Supplier invoice posting currently assumes the full invoice amount is stock cost; tax and non-stock charges need a separately reviewed workflow.

## 10. Backup, upgrades and recovery

Before every plugin update or schema upgrade:

1. Back up the database.
2. Back up the complete `wp-content/uploads/` directory.
3. Save the exact deployed plugin files and site-specific configuration.
4. Store encrypted copies outside the public web root and retain an off-site copy.
5. Test restoration on a separate staging site.

After an update, confirm the plugin loads, schema version is `24`, the Main Store and existing records remain, and the stock, POS, purchasing and accounting screens open. Run sample transactions only on staging.

Follow [docs/backup-restore.md](backup-restore.md) for the full recovery checklist. The CI database export/import test does not prove that production uploads, configuration or hosting storage can be restored. Do not restore a backup over the live shop as a test.

## 11. Daily control checklist

**Opening:** verify shop settings and email/payment warnings; review low stock; open the register with counted float.

**During the day:** use only assigned accounts; check barcode and price before checkout; record purchases/receipts and returns through their workflows; investigate stock/order errors promptly.

**Closing:** resolve parked carts; count and close each register; review cash variance; reconcile major sales/refund totals; create and verify the scheduled backup.

## 12. Release gates still outstanding

Before real business use, the owner must complete physical phone/tablet usability tests, barcode scanner and receipt-printer acceptance, sample-data user acceptance, shop-profile and tax review, external payment-provider onboarding, Nepal IRD/CBMS verification, and a full staging backup/restore rehearsal including uploads and configuration. Production hosting and go-live require owner approval and a tested rollback plan.
