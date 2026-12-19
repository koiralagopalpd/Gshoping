import assert from 'node:assert/strict';
import test from 'node:test';
import {
  ROLE_DEFINITIONS,
  authenticateUser,
  bootstrapOwner,
  createSession,
  createStaffUser,
  getSession,
  needsOwnerBootstrap,
  toggleStaffUserActive,
  userHasCap,
} from '../src/auth.js';
import { DEFAULT_LANG, createTranslator, formatMoney, normalizeLang } from '../src/i18n.js';
import {
  accounts,
  addBankStatementLine,
  addToCart,
  assignOrderShipping,
  checkoutCart,
  createPurchaseOrder,
  createPurchaseReturn,
  customers,
  getActivePosSession,
  getBankReconciliationSummary,
  getCartItemCount,
  getCartView,
  getDashboardSummary,
  getStockBalance,
  getSupplierPayableSummary,
  getTrialBalance,
  listShipments,
  listUnifiedOrders,
  markPurchaseOrderOrdered,
  openPosSession,
  posCheckout,
  postJournalEntry,
  receivePurchaseOrder,
  reconcileBankLine,
  recordStockMovement,
  recordSupplierPayment,
  returnPosSale,
  saveAccountingPeriod,
  saveProduct,
  saveShippingZone,
  saveSupplier,
  toggleAccountingPeriodStatus,
  unreconcileBankLine,
  updateOnlineOrderStatus,
} from '../src/store.js';
import {
  escapeCsvCell,
  isValidCalendarDate,
  isValidEmail,
  nowKathmandu,
  parseMoneyToCents,
  parsePositiveQty,
  safeRedirectPath,
  todayKathmandu,
} from '../src/utils.js';

test('utils: Kathmandu timezone formatting', () => {
  const fixed = new Date('2026-12-18T18:30:00Z'); // +05:45 => 2026-12-19 00:15:00 in Nepal
  assert.equal(nowKathmandu(fixed), '2026-12-19 00:15:00');
  assert.equal(todayKathmandu(fixed), '2026-12-19');
});

test('utils: strict money and quantity parsing rejects NaN, negatives, and excess decimals', () => {
  assert.equal(parseMoneyToCents('125.50'), 12550);
  assert.equal(parseMoneyToCents('0'), 0);
  assert.equal(parseMoneyToCents('0', { allowZero: false }), null);
  assert.equal(parseMoneyToCents('-10'), null);
  assert.equal(parseMoneyToCents('10.123'), null);
  assert.equal(parseMoneyToCents('NaN'), null);
  assert.equal(parseMoneyToCents('Infinity'), null);

  assert.equal(parsePositiveQty('2.5'), 2.5);
  assert.equal(parsePositiveQty('0'), null);
  assert.equal(parsePositiveQty('-1'), null);
  assert.equal(parsePositiveQty('abc'), null);
  assert.equal(parsePositiveQty('1.5', { integerOnly: true }), null);
  assert.equal(parsePositiveQty('3', { integerOnly: true }), 3);
});

test('utils: CSV formula guard blocks =, +, -, @, tab, and CR prefixes', () => {
  assert.equal(escapeCsvCell('=SUM(A1:A2)'), `"'=SUM(A1:A2)"`);
  assert.equal(escapeCsvCell('+1+1'), `"'+1+1"`);
  assert.equal(escapeCsvCell('-cmd'), `"'-cmd"`);
  assert.equal(escapeCsvCell('@evil'), `"'@evil"`);
  assert.equal(escapeCsvCell('\t=cmd'), `"'\t=cmd"`);
  assert.equal(escapeCsvCell('\r=cmd'), `"'\r=cmd"`);
  assert.equal(escapeCsvCell('Normal "Item"'), '"Normal ""Item"""');
});

test('utils: calendar date, email, and redirect validation', () => {
  assert.equal(isValidCalendarDate('2026-12-18'), true);
  assert.equal(isValidCalendarDate('2026-02-30'), false);
  assert.equal(isValidEmail('owner@example.com'), true);
  assert.equal(isValidEmail('bad email@example.com'), false);
  assert.equal(safeRedirectPath('/pos'), '/pos');
  assert.equal(safeRedirectPath('//evil.com'), '/admin');
  assert.equal(safeRedirectPath('https://evil.com'), '/admin');
});

test('auth: one-time bootstrap, RBAC capabilities, login throttling, and deactivation', () => {
  assert.equal(needsOwnerBootstrap(), true);
  const weak = bootstrapOwner({ name: 'Owner', email: 'owner@test.np', password: 'short' });
  assert.ok(weak.error);

  const boot = bootstrapOwner({ name: 'Gopal Owner', email: 'owner@test.np', password: 'StrongPassword123!' });
  assert.ok(boot.user);
  assert.equal(boot.user.role, 'owner');
  assert.equal(needsOwnerBootstrap(), false);

  const secondBoot = bootstrapOwner({ name: 'Evil', email: 'evil@test.np', password: 'StrongPassword123!' });
  assert.ok(secondBoot.error);

  const ownerAuth = authenticateUser({ email: 'owner@test.np', password: 'StrongPassword123!', ip: '127.0.0.1' });
  assert.equal(ownerAuth.user.email, 'owner@test.np');
  assert.equal(userHasCap(ownerAuth.user, 'manage_users'), true);

  const cashierRes = createStaffUser({
    name: 'Sita Cashier',
    email: 'cashier@test.np',
    role: 'cashier',
    password: 'CashierPassword123!',
  });
  assert.ok(cashierRes.user);
  assert.equal(userHasCap(cashierRes.user, 'use_pos'), true);
  assert.equal(userHasCap(cashierRes.user, 'apply_pos_discount'), false);
  assert.equal(userHasCap(cashierRes.user, 'manage_accounting'), false);
  assert.equal(ROLE_DEFINITIONS.accountant.caps.includes('manage_accounting'), true);

  const { token } = createSession(cashierRes.user);
  assert.ok(getSession(token));
  toggleStaffUserActive(cashierRes.user.id, ownerAuth.user.id);
  assert.equal(getSession(token), null);

  // Re-activate for subsequent POS tests
  toggleStaffUserActive(cashierRes.user.id, ownerAuth.user.id);

  // Login throttling after 5 failed attempts
  for (let i = 0; i < 5; i++) {
    const fail = authenticateUser({ email: 'owner@test.np', password: 'wrong', ip: '10.0.0.99' });
    assert.equal(fail.status, 401);
  }
  const locked = authenticateUser({ email: 'owner@test.np', password: 'StrongPassword123!', ip: '10.0.0.99' });
  assert.equal(locked.status, 429);
});

test('cart: per-visitor isolation, invalid qty rejection, and atomic checkout', () => {
  const cartA = 'a'.repeat(32);
  const cartB = 'b'.repeat(32);

  assert.ok(addToCart(cartA, 101, 'NaN').error);
  assert.ok(addToCart(cartA, 101, '-2').error);
  assert.ok(addToCart(cartA, 101, 2).productId === 101);
  assert.equal(getCartItemCount(cartA), 2);
  assert.equal(getCartItemCount(cartB), 0);
  assert.equal(getCartView(cartB).items.length, 0);

  const before = getStockBalance(1, 101, 0);
  const checkout = checkoutCart(cartA, 'Prakash Customer');
  assert.ok(checkout.order);
  assert.equal(getStockBalance(1, 101, 0), before - 2);
  assert.equal(getCartItemCount(cartA), 0);
});

test('pos: duplicate line aggregation, split payment exactness, discount cap, and idempotency conflict', () => {
  const cashier = { id: 99, name: 'Test Cashier', role: 'cashier' };
  const open = openPosSession('1000.00', cashier);
  assert.ok(open.session_id);

  // Product 108 starts with stock 2; split into two lines of 2 each => combined 4 must fail
  const dup = posCheckout({
    items: [
      { product_id: 108, quantity: 2 },
      { product_id: 108, quantity: 2 },
    ],
    payment_method: 'cash',
    cash_received: '2000',
    request_key: 'pos-test-dup-1',
    actor: cashier,
    canDiscount: false,
  });
  assert.ok(dup.error);
  assert.equal(getStockBalance(1, 108, 0), 2);

  // Cashier cannot apply manual discount
  const discDenied = posCheckout({
    items: [{ product_id: 108, quantity: 1 }],
    payment_method: 'cash',
    cash_received: '500',
    discount_type: 'fixed',
    discount_value: '50',
    request_key: 'pos-test-disc-1',
    actor: cashier,
    canDiscount: false,
  });
  assert.ok(discDenied.error);

  // Split payment must equal exact total and reject negatives
  const badSplit = posCheckout({
    items: [{ product_id: 108, quantity: 1 }],
    payment_method: 'split',
    split_payments: [
      { method: 'cash', amount: '500' },
      { method: 'card', amount: '-10' },
    ],
    request_key: 'pos-test-split-neg',
    actor: cashier,
    canDiscount: true,
  });
  assert.ok(badSplit.error);

  const ok = posCheckout({
    items: [{ product_id: 108, quantity: 1 }],
    payment_method: 'split',
    split_payments: [
      { method: 'cash', amount: '200.00' },
      { method: 'card', amount: '290.00' },
    ],
    request_key: 'pos-test-split-ok',
    actor: cashier,
    canDiscount: false,
  });
  assert.equal(ok.total, '490.00');
  assert.equal(getStockBalance(1, 108, 0), 1);

  // Reusing request_key with same payload is idempotent
  const replay = posCheckout({
    items: [{ product_id: 108, quantity: 1 }],
    payment_method: 'split',
    split_payments: [
      { method: 'cash', amount: '200.00' },
      { method: 'card', amount: '290.00' },
    ],
    request_key: 'pos-test-split-ok',
    actor: cashier,
    canDiscount: false,
  });
  assert.equal(replay.id, ok.id);

  // Reusing request_key with different payload returns 409 conflict
  const conflict = posCheckout({
    items: [{ product_id: 108, quantity: 1 }],
    payment_method: 'cash',
    cash_received: '490.00',
    request_key: 'pos-test-split-ok',
    actor: cashier,
    canDiscount: false,
  });
  assert.equal(conflict.status, 409);
});

test('inventory, accounting, suppliers, and purchases validations', () => {
  const actor = { id: 1, name: 'Gopal Owner', role: 'owner' };

  // Invalid branch rejected
  const badBranch = recordStockMovement({
    branch_id: 999,
    product_id: 101,
    movement_type: 'adjustment_in',
    quantity: 1,
    note: 'Should fail',
    actor,
  });
  assert.ok(badBranch.error);

  // Same-account manual journal rejected
  const sameAcct = postJournalEntry({
    entry_date: '2026-12-18',
    description: 'Invalid self-offset',
    request_key: 'je-same-acct',
    lines: [
      { account_id: 1, debit: '100', credit: '0' },
      { account_id: 1, debit: '0', credit: '100' },
    ],
    actor,
  });
  assert.ok(sameAcct.error);

  // Invalid calendar date rejected
  const badDateJe = postJournalEntry({
    entry_date: '2026-02-30',
    description: 'Invalid date',
    request_key: 'je-bad-date',
    lines: [
      { account_id: 1, debit: '100', credit: '0' },
      { account_id: 10, debit: '0', credit: '100' },
    ],
    actor,
  });
  assert.ok(badDateJe.error);

  // Trial balance always balances across both gross and net columns
  const tb = getTrialBalance();
  assert.equal(tb.total_debits, tb.total_credits);
  assert.equal(tb.net_debits, tb.net_credits);
  assert.equal(accounts.find((a) => a.id === 16).account_code, '5000');

  // Supplier email validation
  assert.ok(saveSupplier({ name: 'Bad Email Co', email: 'not-an-email', is_active: 1 }, 0, actor).error);
  const goodSup = saveSupplier({ name: 'Everest Supply', email: 'hello@everest.example', is_active: 1 }, 0, actor);
  assert.ok(goodSup.supplier);

  // PO expected date before order date rejected
  const badPo = createPurchaseOrder({
    supplier_id: goodSup.supplier.id,
    order_date: '2026-12-18',
    expected_date: '2026-12-10',
    product_id: 101,
    quantity: 5,
    unit_cost: '290.00',
    actor,
  });
  assert.ok(badPo.error);
});

test('products CRUD, online order cancel rollback, GRN receiving, customers, and dashboard summary', () => {
  const owner = { id: 1, name: 'Gopal Owner', role: 'owner' };

  // Create new product with opening stock
  const created = saveProduct(
    {
      name: 'Mustang Dried Apple Slices (100g)',
      sku: 'GRC-APL-100',
      price: '280.00',
      cost_price: '175.00',
      category_id: 1,
      brand_id: 1,
      unit: 'pack',
      low_stock_threshold: 4,
      opening_stock: '10',
      is_active: '1',
    },
    0,
    owner
  );
  assert.ok(created.product);
  assert.equal(getStockBalance(1, created.product.id, 0), 10);

  // Duplicate SKU rejected
  const dupSku = saveProduct(
    {
      name: 'Duplicate SKU Item',
      sku: 'GRC-APL-100',
      price: '100',
      cost_price: '50',
      category_id: 1,
      brand_id: 1,
    },
    0,
    owner
  );
  assert.ok(dupSku.error);

  // Online order with phone/address/COD updates customers list and reduces stock
  const cartId = 'c'.repeat(32);
  addToCart(cartId, created.product.id, 3);
  const co = checkoutCart(cartId, 'Hari Bahadur', {
    phone: '9800000001',
    address: 'Patan, Lalitpur',
    payment_method: 'cod',
  });
  assert.ok(co.order);
  assert.equal(getStockBalance(1, created.product.id, 0), 7);
  assert.ok(customers.some((c) => c.phone === '9800000001'));

  // Cancel order restores stock and keeps trial balance balanced
  const cancelRes = updateOnlineOrderStatus(co.order.id, 'cancelled', owner);
  assert.equal(cancelRes.order.status, 'cancelled');
  assert.equal(getStockBalance(1, created.product.id, 0), 10);
  const reopenFail = updateOnlineOrderStatus(co.order.id, 'confirmed', owner);
  assert.ok(reopenFail.error);

  // Draft PO -> Ordered -> Received (GRN) updates stock and trial balance
  const poRes = createPurchaseOrder({
    supplier_id: 1,
    order_date: '2026-12-18',
    product_id: created.product.id,
    quantity: 5,
    unit_cost: '175.00',
    actor: owner,
  });
  assert.ok(poRes.order);
  markPurchaseOrderOrdered(poRes.order.id, owner);
  const recvRes = receivePurchaseOrder({
    order_id: poRes.order.id,
    branch_id: 1,
    received_date: '2026-12-18',
    actor: owner,
  });
  assert.equal(recvRes.order.status, 'received');
  assert.equal(getStockBalance(1, created.product.id, 0), 15);

  const tb = getTrialBalance();
  assert.equal(tb.total_debits, tb.total_credits);
  assert.equal(tb.net_debits, tb.net_credits);

  const summary = getDashboardSummary();
  assert.ok(summary.product_count >= 9);
  assert.ok(listUnifiedOrders().length >= 1);
});

test('i18n: defaults to Nepali (ne) with clean English (en) switching and currency format', () => {
  assert.equal(DEFAULT_LANG, 'ne');
  assert.equal(normalizeLang(''), 'ne');
  assert.equal(normalizeLang('fr'), 'ne');
  assert.equal(normalizeLang('en'), 'en');

  const tNe = createTranslator('ne');
  const tEn = createTranslator('en');
  assert.equal(tNe('currency_symbol'), 'रु');
  assert.equal(tEn('currency_symbol'), 'NPR');
  assert.ok(tNe('hero_title').includes('नेपाली'));
  assert.ok(tEn('hero_title').includes('Nepali'));
  assert.equal(formatMoney(420, 'ne'), 'रु 420.00');
  assert.equal(formatMoney(420, 'en'), 'NPR 420.00');
});

test('posReturns: restores stock, updates open drawer cash refunds, rejects over-return', () => {
  const cashier = { id: 105, name: 'Return Cashier', role: 'cashier' };
  openPosSession('500.00', cashier);
  const sale = posCheckout({
    items: [{ product_id: 104, quantity: 2 }],
    payment_method: 'cash',
    cash_received: '500.00',
    request_key: 'pos-ret-sale-1',
    actor: cashier,
    canDiscount: false,
  });
  assert.ok(sale.id);
  const stockAfterSale = getStockBalance(1, 104, 0);

  // Over-return rejected
  const tooMany = returnPosSale({
    order_id: sale.id,
    product_id: 104,
    quantity: 3,
    refund_method: 'cash',
    reason: 'Wrong item',
    actor: cashier,
  });
  assert.ok(tooMany.error);

  // Valid partial return of 1 unit
  const okRet = returnPosSale({
    order_id: sale.id,
    product_id: 104,
    quantity: 1,
    refund_method: 'cash',
    reason: 'Damaged lid',
    actor: cashier,
  });
  assert.ok(okRet.posReturn);
  assert.equal(getStockBalance(1, 104, 0), stockAfterSale + 1);
  const sess = getActivePosSession(cashier.id);
  assert.equal(sess.cash_refunds, 240);

  const tb = getTrialBalance();
  assert.equal(tb.total_debits, tb.total_credits);
});

test('accountingPeriods: closed period blocks posting and reopening restores it', () => {
  const owner = { id: 1, name: 'Gopal Owner', role: 'owner' };
  const pRes = saveAccountingPeriod({
    name: 'Test Lock Period',
    start_date: '2026-11-01',
    end_date: '2026-11-30',
    actor: owner,
  });
  assert.ok(pRes.period);

  // Overlap rejected
  const overlap = saveAccountingPeriod({
    name: 'Overlap',
    start_date: '2026-11-15',
    end_date: '2026-12-05',
    actor: owner,
  });
  assert.ok(overlap.error);

  // Close period
  toggleAccountingPeriodStatus(pRes.period.id, 'closed', owner);
  const blocked = postJournalEntry({
    entry_date: '2026-11-15',
    description: 'Should be blocked',
    request_key: 'je-blocked-period',
    lines: [
      { account_id: 17, debit: '100', credit: '0' },
      { account_id: 1, debit: '0', credit: '100' },
    ],
    actor: owner,
  });
  assert.ok(blocked.error);

  // Reopen allows posting
  toggleAccountingPeriodStatus(pRes.period.id, 'open', owner);
  const allowed = postJournalEntry({
    entry_date: '2026-11-15',
    description: 'Now allowed',
    request_key: 'je-reopened-period',
    lines: [
      { account_id: 17, debit: '100', credit: '0' },
      { account_id: 1, debit: '0', credit: '100' },
    ],
    actor: owner,
  });
  assert.ok(allowed.entry);
});

test('purchaseReturns, supplierFinance, bankReconciliation, and shipping', () => {
  const owner = { id: 1, name: 'Gopal Owner', role: 'owner' };

  // Create & receive a fresh PO for supplier 2
  const poRes = createPurchaseOrder({
    supplier_id: 2,
    order_date: '2026-12-18',
    product_id: 106,
    quantity: 4,
    unit_cost: '980.00',
    actor: owner,
  });
  markPurchaseOrderOrdered(poRes.order.id, owner);
  receivePurchaseOrder({ order_id: poRes.order.id, branch_id: 1, received_date: '2026-12-18', actor: owner });

  // Return 1 unit back to supplier 2
  const overPr = createPurchaseReturn({
    purchase_order_id: poRes.order.id,
    product_id: 106,
    quantity: 10,
    return_date: '2026-12-18',
    reason: 'Too many',
    actor: owner,
  });
  assert.ok(overPr.error);

  const okPr = createPurchaseReturn({
    purchase_order_id: poRes.order.id,
    product_id: 106,
    quantity: 1,
    return_date: '2026-12-18',
    reason: 'Defective plug',
    actor: owner,
  });
  assert.ok(okPr.purchaseReturn);

  // Supplier 2 now owes 3 * 980 = 2940
  const sup2 = getSupplierPayableSummary().find((s) => s.supplier_id === 2);
  assert.equal(sup2.owed, 2940);

  // Overpayment rejected
  const overPay = recordSupplierPayment({
    supplier_id: 2,
    payment_date: '2026-12-18',
    payment_method: 'bank_transfer',
    amount: '5000.00',
    actor: owner,
  });
  assert.ok(overPay.error);

  // Pay 2000 via bank transfer -> posts JE touching Bank 1010
  const payRes = recordSupplierPayment({
    supplier_id: 2,
    payment_date: '2026-12-18',
    payment_method: 'bank_transfer',
    amount: '2000.00',
    reference: 'QR-PAY-100',
    actor: owner,
  });
  assert.ok(payRes.payment);
  assert.equal(getSupplierPayableSummary().find((s) => s.supplier_id === 2).owed, 940);

  // Bank Reconciliation: add statement withdrawal & match to the bank journal entry
  const stmtLine = addBankStatementLine({
    statement_date: '2026-12-18',
    reference: 'QR-PAY-100',
    description: 'Bagmati Tech transfer',
    amount: '2000.00',
    direction: 'withdrawal',
    actor: owner,
  });
  const reconBefore = getBankReconciliationSummary();
  assert.ok(reconBefore.bank_entries.length >= 1);
  const targetJe = reconBefore.bank_entries.find((e) => !e.matched);
  const matchRes = reconcileBankLine({ line_id: stmtLine.line.id, journal_entry_id: targetJe.id, actor: owner });
  assert.ok(matchRes.line.matched_journal_id === targetJe.id);
  const unmatchRes = unreconcileBankLine(stmtLine.line.id, owner);
  assert.equal(unmatchRes.line.matched_journal_id, null);

  // Shipping zones & tracking
  const zRes = saveShippingZone({ name: 'Bhaktapur Local', fee: '80', estimated_days: '1 day', actor: owner });
  assert.ok(zRes.zone);
  const shipCart = 'd'.repeat(32);
  addToCart(shipCart, 102, 1);
  const onlineCo = checkoutCart(shipCart, 'Nita Sharma', { phone: '9811111111', address: 'Suryabinayak' });
  const assigned = assignOrderShipping({
    order_id: onlineCo.order.id,
    zone_id: zRes.zone.id,
    courier_name: 'Pathao Parcel',
    tracking_number: 'PTH-9988',
    shipping_status: 'in_transit',
    actor: owner,
  });
  assert.equal(assigned.order.status, 'shipped');
  assert.ok(listShipments().some((s) => s.tracking_number === 'PTH-9988'));

  // Trial balance must remain perfectly balanced after all operations
  const tb = getTrialBalance();
  assert.equal(tb.total_debits, tb.total_credits);
  assert.equal(tb.net_debits, tb.net_credits);
});

