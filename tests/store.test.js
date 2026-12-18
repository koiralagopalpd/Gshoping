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
import {
  accounts,
  addToCart,
  checkoutCart,
  createPurchaseOrder,
  customers,
  getCartItemCount,
  getCartView,
  getDashboardSummary,
  getStockBalance,
  getTrialBalance,
  listUnifiedOrders,
  markPurchaseOrderOrdered,
  openPosSession,
  posCheckout,
  postJournalEntry,
  receivePurchaseOrder,
  recordStockMovement,
  saveProduct,
  saveSupplier,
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
