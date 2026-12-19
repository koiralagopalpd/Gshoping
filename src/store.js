import crypto from 'node:crypto';
import {
  centsToNumber,
  centsToString,
  cleanText,
  isValidCalendarDate,
  isValidEmail,
  nowKathmandu,
  parseMoneyToCents,
  parsePositiveInt,
  parsePositiveQty,
  pushBoundedFront,
  todayKathmandu,
} from './utils.js';

/**
 * Hardened in-memory store for Gshoping NRMS (Nepal Retail Management System).
 * Uses Asia/Kathmandu timestamps, exact integer cent (paisa) arithmetic,
 * atomic multi-line rollback, per-visitor carts, and bounded audit/movement logs.
 */

const MAX_AUDIT_LOGS = 2000;
const MAX_MOVEMENTS = 5000;
const MAX_POS_REQUEST_KEYS = 2000;

export const storeConfig = {
  shopName: 'Gshoping Store',
  currency: 'NPR',
  country: 'NP',
  timezone: 'Asia/Kathmandu',
  pluginVersion: '0.1.0',
  dbVersion: '24',
  lowStockThreshold: 5,
};

export const branches = [
  {
    id: 1,
    name: 'Main Store',
    code: 'MAIN',
    address: 'New Road, Kathmandu',
    is_active: 1,
    created_at: nowKathmandu(),
  },
];

export const categories = [
  { id: 1, name: 'Groceries & Staples', slug: 'groceries' },
  { id: 2, name: 'Beverages & Tea', slug: 'beverages' },
  { id: 3, name: 'Personal Care', slug: 'personal-care' },
  { id: 4, name: 'Electronics & Accessories', slug: 'electronics' },
];

export const brands = [
  { id: 1, name: 'Himalayan Harvest' },
  { id: 2, name: 'Ilam Gold' },
  { id: 3, name: 'Kathmandu Care' },
  { id: 4, name: 'Sagarmatha Tech' },
];

export const HERO_IMAGE_URL = '/src/assets/images/hero_gshoping_store_1797619335978.jpg';

export const products = new Map([
  [
    101,
    {
      id: 101,
      variation_id: 0,
      name: 'Ilam Orthodox Loose Leaf Tea (250g)',
      sku: 'TEA-ILM-250',
      barcode: '890100100101',
      price: 420.0,
      cost_price: 290.0,
      unit: 'pack',
      category_id: 2,
      brand_id: 2,
      low_stock_threshold: 5,
      is_active: 1,
      image_url: '/src/assets/images/product_ilam_tea_1797619336152.jpg',
      short_description: 'Single-origin orthodox black tea harvested from Ilam hills.',
      description: 'Hand-rolled Ilam orthodox tea leaves with a floral aroma and crisp finish. Ideal for daily brewing.',
      created_at: '2026-12-01 09:00:00',
    },
  ],
  [
    102,
    {
      id: 102,
      variation_id: 0,
      name: 'Mustang Marpha Buckwheat Flour (1kg)',
      sku: 'GRC-BCK-1KG',
      barcode: '890100100102',
      price: 310.0,
      cost_price: 215.0,
      unit: 'kg',
      category_id: 1,
      brand_id: 1,
      low_stock_threshold: 8,
      is_active: 1,
      image_url: '/src/assets/images/product_buckwheat_flour_1797619336767.jpg',
      short_description: 'Stone-ground organic buckwheat flour from Mustang.',
      description: 'Naturally gluten-free Phapar ko Pitho sourced directly from high-altitude farms in Mustang.',
      created_at: '2026-12-02 10:30:00',
    },
  ],
  [
    103,
    {
      id: 103,
      variation_id: 0,
      name: 'Jumla Marsi Red Rice (2kg)',
      sku: 'GRC-MRS-2KG',
      barcode: '890100100103',
      price: 580.0,
      cost_price: 430.0,
      unit: 'pack',
      category_id: 1,
      brand_id: 1,
      low_stock_threshold: 6,
      is_active: 1,
      image_url: '/src/assets/images/product_marsi_rice_1797619336060.jpg',
      short_description: 'Aromatic heirloom red rice cultivated in Jumla.',
      description: 'Traditional cold-climate Jumli Marsi rice prized for its nutty flavor and rich mineral profile.',
      created_at: '2026-12-03 11:15:00',
    },
  ],
  [
    104,
    {
      id: 104,
      variation_id: 0,
      name: 'Himalayan Pink Salt Grinder (200g)',
      sku: 'GRC-SLT-200',
      barcode: '890100100104',
      price: 240.0,
      cost_price: 150.0,
      unit: 'pcs',
      category_id: 1,
      brand_id: 1,
      low_stock_threshold: 10,
      is_active: 1,
      image_url: '',
      short_description: 'Coarse mineral-rich pink rock salt in reusable grinder.',
      description: 'Pure unrefined Himalayan rock salt packed in a convenient ceramic-burr tabletop grinder.',
      created_at: '2026-12-04 14:00:00',
    },
  ],
  [
    105,
    {
      id: 105,
      variation_id: 0,
      name: 'Chiuri Butter Herbal Soap (100g)',
      sku: 'PRC-SOP-100',
      barcode: '890100100105',
      price: 165.0,
      cost_price: 95.0,
      unit: 'pcs',
      category_id: 3,
      brand_id: 3,
      low_stock_threshold: 10,
      is_active: 1,
      image_url: '/src/assets/images/product_chiuri_soap_1797619337554.jpg',
      short_description: 'Cold-processed moisturizing bar with wild Nepal chiuri butter.',
      description: 'Gentle everyday bath soap blended with wild-harvested Nepali chiuri butter and lemongrass oil.',
      created_at: '2026-12-05 16:45:00',
    },
  ],
  [
    106,
    {
      id: 106,
      variation_id: 0,
      name: 'USB-C Fast Wall Adapter (30W)',
      sku: 'ELC-CHG-30W',
      barcode: '890100100106',
      price: 1450.0,
      cost_price: 980.0,
      unit: 'pcs',
      category_id: 4,
      brand_id: 4,
      low_stock_threshold: 4,
      is_active: 1,
      image_url: '/src/assets/images/product_usbc_charger_1797619338037.jpg',
      short_description: 'Compact 30W PD charger compatible with Nepal Type-C/D sockets.',
      description: 'Surge-protected 30W USB-C Power Delivery wall adapter designed for phones and tablets.',
      created_at: '2026-12-06 12:20:00',
    },
  ],
  [
    107,
    {
      id: 107,
      variation_id: 0,
      name: 'Masala Chai Spice Blend (150g)',
      sku: 'TEA-MSC-150',
      barcode: '890100100107',
      price: 275.0,
      cost_price: 180.0,
      unit: 'pack',
      category_id: 2,
      brand_id: 2,
      low_stock_threshold: 6,
      is_active: 1,
      image_url: '',
      short_description: 'Cardamom, cinnamon, ginger and clove masala tea blend.',
      description: 'Balanced Nepali chiya spice mix blended with black CTC tea for rich milk tea.',
      created_at: '2026-12-07 08:50:00',
    },
  ],
  [
    108,
    {
      id: 108,
      variation_id: 0,
      name: 'Braided USB-C Charging Cable (1.5m)',
      sku: 'ELC-CBL-150',
      barcode: '890100100108',
      price: 490.0,
      cost_price: 260.0,
      unit: 'pcs',
      category_id: 4,
      brand_id: 4,
      low_stock_threshold: 5,
      is_active: 1,
      image_url: '',
      short_description: 'Durable nylon-braided 60W USB-C to USB-C cable.',
      description: 'Reinforced strain-relief cable supporting fast charging and high-speed data transfer.',
      created_at: '2026-12-08 13:10:00',
    },
  ],
]);
let nextProductId = 109;
let nextCustomerId = 1;
export const customers = [];

// Keyed by `${branch_id}:${product_id}:${variation_id}`
export const stockBalances = new Map([
  ['1:101:0', { branch_id: 1, product_id: 101, variation_id: 0, quantity: 24, inventory_value_cents: 24 * 29000, cost_complete: 1, updated_at: nowKathmandu() }],
  ['1:102:0', { branch_id: 1, product_id: 102, variation_id: 0, quantity: 18, inventory_value_cents: 18 * 21500, cost_complete: 1, updated_at: nowKathmandu() }],
  ['1:103:0', { branch_id: 1, product_id: 103, variation_id: 0, quantity: 4, inventory_value_cents: 4 * 43000, cost_complete: 1, updated_at: nowKathmandu() }],
  ['1:104:0', { branch_id: 1, product_id: 104, variation_id: 0, quantity: 30, inventory_value_cents: 30 * 15000, cost_complete: 1, updated_at: nowKathmandu() }],
  ['1:105:0', { branch_id: 1, product_id: 105, variation_id: 0, quantity: 3, inventory_value_cents: 3 * 9500, cost_complete: 1, updated_at: nowKathmandu() }],
  ['1:106:0', { branch_id: 1, product_id: 106, variation_id: 0, quantity: 12, inventory_value_cents: 12 * 98000, cost_complete: 1, updated_at: nowKathmandu() }],
  ['1:107:0', { branch_id: 1, product_id: 107, variation_id: 0, quantity: 15, inventory_value_cents: 15 * 18000, cost_complete: 1, updated_at: nowKathmandu() }],
  ['1:108:0', { branch_id: 1, product_id: 108, variation_id: 0, quantity: 2, inventory_value_cents: 2 * 26000, cost_complete: 1, updated_at: nowKathmandu() }],
]);

let nextMovementId = 1009;
export const stockMovements = [
  { id: 1008, branch_id: 1, product_id: 108, variation_id: 0, movement_type: 'opening', quantity: 2, unit_cost: 260, total_cost: 520, total_cost_cents: 52000, cost_status: 'known', reference_type: 'manual', reference_id: 0, note: 'Initial store opening count', reversed: false, created_at: '2026-12-08 13:15:00' },
  { id: 1007, branch_id: 1, product_id: 107, variation_id: 0, movement_type: 'opening', quantity: 15, unit_cost: 180, total_cost: 2700, total_cost_cents: 270000, cost_status: 'known', reference_type: 'manual', reference_id: 0, note: 'Initial store opening count', reversed: false, created_at: '2026-12-07 08:55:00' },
  { id: 1006, branch_id: 1, product_id: 106, variation_id: 0, movement_type: 'opening', quantity: 12, unit_cost: 980, total_cost: 11760, total_cost_cents: 1176000, cost_status: 'known', reference_type: 'manual', reference_id: 0, note: 'Initial store opening count', reversed: false, created_at: '2026-12-06 12:25:00' },
  { id: 1005, branch_id: 1, product_id: 105, variation_id: 0, movement_type: 'opening', quantity: 3, unit_cost: 95, total_cost: 285, total_cost_cents: 28500, cost_status: 'known', reference_type: 'manual', reference_id: 0, note: 'Initial store opening count', reversed: false, created_at: '2026-12-05 16:50:00' },
  { id: 1004, branch_id: 1, product_id: 104, variation_id: 0, movement_type: 'opening', quantity: 30, unit_cost: 150, total_cost: 4500, total_cost_cents: 450000, cost_status: 'known', reference_type: 'manual', reference_id: 0, note: 'Initial store opening count', reversed: false, created_at: '2026-12-04 14:05:00' },
  { id: 1003, branch_id: 1, product_id: 103, variation_id: 0, movement_type: 'opening', quantity: 4, unit_cost: 430, total_cost: 1720, total_cost_cents: 172000, cost_status: 'known', reference_type: 'manual', reference_id: 0, note: 'Initial store opening count', reversed: false, created_at: '2026-12-03 11:20:00' },
  { id: 1002, branch_id: 1, product_id: 102, variation_id: 0, movement_type: 'opening', quantity: 18, unit_cost: 215, total_cost: 3870, total_cost_cents: 387000, cost_status: 'known', reference_type: 'manual', reference_id: 0, note: 'Initial store opening count', reversed: false, created_at: '2026-12-02 10:35:00' },
  { id: 1001, branch_id: 1, product_id: 101, variation_id: 0, movement_type: 'opening', quantity: 24, unit_cost: 290, total_cost: 6960, total_cost_cents: 696000, cost_status: 'known', reference_type: 'manual', reference_id: 0, note: 'Initial store opening count', reversed: false, created_at: '2026-12-01 09:05:00' },
];

// POS state
let nextSessionId = 1;
let nextParkedId = 1;
let nextOrderId = 5001;
let nextOnlineOrderId = 9001;
export const registerSessions = [];
export const parkedSales = [];
export const posOrders = new Map();
export const onlineOrders = new Map();
const posSaleRequests = new Map(); // request_key -> { fingerprint, order }

// Per-visitor shopping carts keyed by random cartId cookie (NO global shared cart)
const storefrontCarts = new Map();
const MAX_CARTS = 5000;

// Accounting state (20 default accounts)
export const accounts = [
  { id: 1, account_code: '1000', name: 'Cash on Hand', account_type: 'asset', normal_balance: 'debit', is_system: 1, is_active: 1 },
  { id: 2, account_code: '1010', name: 'Bank Account', account_type: 'asset', normal_balance: 'debit', is_system: 1, is_active: 1 },
  { id: 3, account_code: '1020', name: 'Card Clearing', account_type: 'asset', normal_balance: 'debit', is_system: 1, is_active: 1 },
  { id: 4, account_code: '1030', name: 'Other Payment Clearing', account_type: 'asset', normal_balance: 'debit', is_system: 1, is_active: 1 },
  { id: 5, account_code: '1100', name: 'Accounts Receivable', account_type: 'asset', normal_balance: 'debit', is_system: 1, is_active: 1 },
  { id: 6, account_code: '1200', name: 'Inventory', account_type: 'asset', normal_balance: 'debit', is_system: 1, is_active: 1 },
  { id: 7, account_code: '2000', name: 'Accounts Payable', account_type: 'liability', normal_balance: 'credit', is_system: 1, is_active: 1 },
  { id: 8, account_code: '2100', name: 'Tax Payable - verify local treatment', account_type: 'liability', normal_balance: 'credit', is_system: 1, is_active: 1 },
  { id: 9, account_code: '2200', name: 'Customer Credit Notes Payable', account_type: 'liability', normal_balance: 'credit', is_system: 1, is_active: 1 },
  { id: 10, account_code: '3000', name: 'Owner Capital', account_type: 'equity', normal_balance: 'credit', is_system: 1, is_active: 1 },
  { id: 11, account_code: '3100', name: 'Retained Earnings', account_type: 'equity', normal_balance: 'credit', is_system: 1, is_active: 1 },
  { id: 12, account_code: '4000', name: 'Sales Revenue', account_type: 'income', normal_balance: 'credit', is_system: 1, is_active: 1 },
  { id: 13, account_code: '4100', name: 'Sales Returns and Allowances', account_type: 'income', normal_balance: 'debit', is_system: 1, is_active: 1 },
  { id: 14, account_code: '4200', name: 'Shipping Income', account_type: 'income', normal_balance: 'credit', is_system: 1, is_active: 1 },
  { id: 15, account_code: '4300', name: 'Other Sales Income', account_type: 'income', normal_balance: 'credit', is_system: 1, is_active: 1 },
  { id: 16, account_code: '5000', name: 'Cost of Goods Sold', account_type: 'expense', normal_balance: 'debit', is_system: 1, is_active: 1 },
  { id: 17, account_code: '6000', name: 'Operating Expenses', account_type: 'expense', normal_balance: 'debit', is_system: 1, is_active: 1 },
  { id: 18, account_code: '6100', name: 'Rent Expense', account_type: 'expense', normal_balance: 'debit', is_system: 1, is_active: 1 },
  { id: 19, account_code: '6200', name: 'Salaries and Wages', account_type: 'expense', normal_balance: 'debit', is_system: 1, is_active: 1 },
  { id: 20, account_code: '6300', name: 'Utilities Expense', account_type: 'expense', normal_balance: 'debit', is_system: 1, is_active: 1 },
];

let nextJournalId = 2;
export const journalEntries = [
  {
    id: 1,
    entry_number: 'JE-00000001',
    entry_date: '2026-12-01',
    description: 'Initial inventory and owner capital opening balance',
    source_type: 'manual',
    status: 'posted',
    request_key: 'seed-opening-1',
    reversed_entry_id: null,
    created_at: '2026-12-01 09:10:00',
    lines: [
      { account_id: 6, account_code: '1200', account_name: 'Inventory', debit: 32315.0, credit: 0.0, debit_cents: 3231500, credit_cents: 0, memo: 'Opening stock valuation' },
      { account_id: 10, account_code: '3000', account_name: 'Owner Capital', debit: 0.0, credit: 32315.0, debit_cents: 0, credit_cents: 3231500, memo: 'Owner opening contribution' },
    ],
  },
];

// Suppliers and Purchase Orders
let nextSupplierId = 3;
export const suppliers = [
  {
    id: 1,
    name: 'Himalayan Agro Traders Pvt. Ltd.',
    contact_person: 'Sita Gurung',
    phone: '+977-1-4220190',
    email: 'orders@himalayanagro.example',
    tax_id: 'PAN-601234567',
    address: 'Kalimati, Kathmandu',
    notes: 'Primary grain, salt and tea supplier',
    is_active: 1,
  },
  {
    id: 2,
    name: 'Bagmati Tech Distributors',
    contact_person: 'Ramesh Shrestha',
    phone: '+977-1-5528841',
    email: 'sales@bagmatitech.example',
    tax_id: 'VAT-309876543',
    address: 'Putalisadak, Kathmandu',
    notes: 'Mobile accessories and USB-C hardware',
    is_active: 1,
  },
];

let nextPurchaseOrderId = 2;
export const purchaseOrders = [
  {
    id: 1,
    order_number: 'PO-00000001',
    supplier_id: 1,
    supplier_name: 'Himalayan Agro Traders Pvt. Ltd.',
    status: 'ordered',
    order_date: '2026-12-10',
    expected_date: '2026-12-17',
    notes: 'Monthly tea & marsi rice restock',
    subtotal: 7200.0,
    subtotal_cents: 720000,
    items: [
      { product_id: 101, variation_id: 0, product_name: 'Ilam Orthodox Loose Leaf Tea (250g)', quantity: 10, unit_cost: 290.0, line_total: 2900.0 },
      { product_id: 103, variation_id: 0, product_name: 'Jumla Marsi Red Rice (2kg)', quantity: 10, unit_cost: 430.0, line_total: 4300.0 },
    ],
    created_at: '2026-12-10 10:00:00',
  },
];

// Audit log (bounded)
let nextAuditId = 2;
export const auditLogs = [
  {
    id: 1,
    user: 'System',
    role: 'system',
    action: 'plugin_initialized',
    object_type: 'system',
    object_id: 1,
    details: { store: 'Main Store', timezone: storeConfig.timezone, db_version: '24' },
    created_at: '2026-12-01 09:00:00',
  },
];

export function recordAudit(action, objectType, objectId, details = {}, actor = null) {
  const entry = {
    id: nextAuditId++,
    user: actor?.name || 'Guest',
    role: actor?.role || 'guest',
    action: cleanText(action, 100),
    object_type: cleanText(objectType, 80),
    object_id: Number(objectId || 0),
    details,
    created_at: nowKathmandu(),
  };
  pushBoundedFront(auditLogs, entry, MAX_AUDIT_LOGS);
}

// --- Per-Visitor Storefront Cart Helpers ---

function getCartMap(cartId) {
  if (!cartId) return new Map();
  let cart = storefrontCarts.get(cartId);
  if (!cart) {
    if (storefrontCarts.size >= MAX_CARTS) {
      const oldestKey = storefrontCarts.keys().next().value;
      if (oldestKey) storefrontCarts.delete(oldestKey);
    }
    cart = new Map();
    storefrontCarts.set(cartId, cart);
  }
  return cart;
}

export function getCartItemCount(cartId) {
  const cart = storefrontCarts.get(cartId);
  if (!cart) return 0;
  let total = 0;
  for (const qty of cart.values()) total += qty;
  return total;
}

export function getCartView(cartId) {
  const cart = storefrontCarts.get(cartId);
  const items = [];
  let totalCents = 0;
  if (!cart) return { items, total: 0, total_cents: 0 };

  for (const [productId, qty] of cart.entries()) {
    const product = products.get(productId);
    if (!product || qty <= 0) {
      cart.delete(productId);
      continue;
    }
    const unitCents = Math.round(product.price * 100);
    const lineCents = unitCents * qty;
    totalCents += lineCents;
    items.push({
      product,
      quantity: qty,
      lineTotal: centsToNumber(lineCents),
      stock: getStockBalance(1, product.id, 0),
    });
  }
  return { items, total: centsToNumber(totalCents), total_cents: totalCents };
}

export function addToCart(cartId, rawProductId, rawQty) {
  const productId = parsePositiveInt(rawProductId);
  const qty = parsePositiveQty(rawQty, { integerOnly: true, max: 9999 });
  if (!productId) return { error: 'Invalid product.' };
  if (!qty) return { error: 'Enter a valid whole-number quantity of at least 1.' };
  const product = products.get(productId);
  if (!product) return { error: 'Product not found.' };

  const available = getStockBalance(1, product.id, product.variation_id);
  const cart = getCartMap(cartId);
  const currentInCart = cart.get(productId) || 0;
  if (currentInCart + qty > available) {
    return { error: `Only ${available} units available in Main Store.` };
  }
  cart.set(productId, currentInCart + qty);
  return { productId, quantity: currentInCart + qty };
}

export function removeFromCart(cartId, rawProductId) {
  const productId = parsePositiveInt(rawProductId);
  const cart = storefrontCarts.get(cartId);
  if (cart && productId) cart.delete(productId);
}

export function checkoutCart(cartId, rawCustomerName, details = {}) {
  const cart = storefrontCarts.get(cartId);
  if (!cart || cart.size === 0) return { error: 'Cart is empty.' };
  const customerName = cleanText(rawCustomerName, 120);
  if (!customerName) return { error: 'Enter your name to place the order.' };
  const phone = cleanText(details?.phone, 40);
  const address = cleanText(details?.address, 250);
  const paymentMethod = ['cod', 'bank_transfer'].includes(details?.payment_method)
    ? details.payment_method
    : 'cod';

  // Validate all lines atomically before mutating stock
  const lines = [];
  let totalCents = 0;
  for (const [productId, qty] of cart.entries()) {
    const product = products.get(productId);
    if (!product || !Number.isFinite(qty) || qty <= 0) {
      return { error: 'Cart contains an invalid product or quantity.' };
    }
    const available = getStockBalance(1, product.id, 0);
    if (available < qty - 0.000001) {
      return { error: `Insufficient stock for ${product.name}. Available: ${available}.` };
    }
    const unitCents = Math.round(product.price * 100);
    lines.push({ product, qty, lineCents: unitCents * qty });
    totalCents += unitCents * qty;
  }

  const orderId = nextOnlineOrderId++;
  const orderNumber = `ORD-${String(orderId).padStart(6, '0')}`;

  // Apply stock movements with snapshot rollback if any line or journal fails
  const applied = [];
  let totalCogsCents = 0;
  for (const line of lines) {
    const snap = snapshotBalance(1, line.product.id, 0);
    const mov = recordStockMovement({
      branch_id: 1,
      product_id: line.product.id,
      variation_id: 0,
      movement_type: 'sale',
      quantity: line.qty,
      reference_type: 'online_order',
      reference_id: orderId,
      note: `Online order ${orderNumber} for ${customerName}`,
      allowInternal: true,
    });
    if (mov.error) {
      rollbackMovements(applied);
      return { error: mov.error };
    }
    applied.push({ snap, movementId: mov.id });
    totalCogsCents += mov.movement.total_cost_cents;
  }

  const arAcct = accounts.find((a) => a.account_code === '1100');
  const salesAcct = accounts.find((a) => a.account_code === '4000');
  const cogsAcct = accounts.find((a) => a.account_code === '5000');
  const invAcct = accounts.find((a) => a.account_code === '1200');

  if (arAcct && salesAcct && totalCents > 0) {
    const journalLines = [
      { account_id: arAcct.id, debit_cents: totalCents, credit_cents: 0, memo: `Online order ${orderNumber}` },
      { account_id: salesAcct.id, debit_cents: 0, credit_cents: totalCents, memo: `Online sales ${orderNumber}` },
    ];
    if (cogsAcct && invAcct && totalCogsCents > 0) {
      journalLines.push({ account_id: cogsAcct.id, debit_cents: totalCogsCents, credit_cents: 0, memo: `COGS ${orderNumber}` });
      journalLines.push({ account_id: invAcct.id, debit_cents: 0, credit_cents: totalCogsCents, memo: `Inventory issue ${orderNumber}` });
    }
    const jeRes = postJournalEntry({
      entry_date: todayKathmandu(),
      description: `Online Order ${orderNumber} (${customerName})`,
      source_type: 'online_order',
      request_key: `online-order-${orderId}`,
      lines: journalLines,
      actor: { name: customerName, role: 'customer' },
    });
    if (jeRes.error) {
      rollbackMovements(applied);
      return { error: `Order could not be completed due to accounting error: ${jeRes.error}` };
    }
  }

  const order = {
    id: orderId,
    order_number: orderNumber,
    channel: 'online',
    status: 'pending',
    customer_name: customerName,
    phone,
    address,
    payment_method: paymentMethod,
    items: lines.map((l) => ({
      product_id: l.product.id,
      name: l.product.name,
      quantity: l.qty,
      total: centsToNumber(l.lineCents),
    })),
    total: centsToString(totalCents),
    total_cents: totalCents,
    currency: storeConfig.currency,
    created_at: nowKathmandu(),
  };
  onlineOrders.set(orderId, order);

  // Upsert customer record for CRM directory
  const existingCustomer = customers.find(
    (c) => (phone && c.phone === phone) || c.name.toLowerCase() === customerName.toLowerCase()
  );
  if (existingCustomer) {
    existingCustomer.order_count += 1;
    existingCustomer.total_spent_cents += totalCents;
    existingCustomer.total_spent = centsToNumber(existingCustomer.total_spent_cents);
    if (phone && !existingCustomer.phone) existingCustomer.phone = phone;
    if (address && !existingCustomer.address) existingCustomer.address = address;
    existingCustomer.last_order_at = order.created_at;
  } else {
    customers.unshift({
      id: nextCustomerId++,
      name: customerName,
      phone,
      email: '',
      address,
      order_count: 1,
      total_spent_cents: totalCents,
      total_spent: centsToNumber(totalCents),
      last_order_at: order.created_at,
      created_at: order.created_at,
    });
  }

  cart.clear();
  recordAudit(
    'online_order_placed',
    'online_order',
    orderId,
    { order_number: orderNumber, customer: customerName, total: order.total, payment_method: paymentMethod },
    { name: customerName, role: 'customer' }
  );
  return { order };
}

// --- Inventory Helpers (with Snapshot Rollback) ---

function isActiveBranch(branchId) {
  return branches.some((b) => b.id === Number(branchId) && b.is_active === 1);
}

function snapshotBalance(branchId, productId, variationId = 0) {
  const key = `${branchId}:${productId}:${variationId}`;
  const existing = stockBalances.get(key);
  return {
    key,
    existed: Boolean(existing),
    data: existing ? { ...existing } : null,
  };
}

function rollbackMovements(applied) {
  for (let i = applied.length - 1; i >= 0; i--) {
    const { snap, movementId } = applied[i];
    if (snap.existed && snap.data) {
      stockBalances.set(snap.key, snap.data);
    } else {
      stockBalances.delete(snap.key);
    }
    const idx = stockMovements.findIndex((m) => m.id === movementId);
    if (idx !== -1) stockMovements.splice(idx, 1);
  }
}

export function getStockBalance(branchId, productId, variationId = 0) {
  const row = stockBalances.get(`${branchId}:${productId}:${variationId}`);
  return row ? Number(row.quantity) : 0;
}

export function getStockOnHandReport(branchId = 0, limit = 500) {
  const cleanBranch = branchId ? parsePositiveInt(branchId) : 0;
  const items = [];
  let totalQuantity = 0;
  let matchingCount = 0;
  for (const row of stockBalances.values()) {
    if (cleanBranch && row.branch_id !== cleanBranch) continue;
    matchingCount += 1;
    totalQuantity += Number(row.quantity);
    if (items.length < limit) {
      const product = products.get(row.product_id);
      const branch = branches.find((b) => b.id === row.branch_id);
      items.push({
        branch_id: row.branch_id,
        branch_name: branch ? branch.name : `Store #${row.branch_id}`,
        product_id: row.product_id,
        variation_id: row.variation_id,
        product_name: product ? product.name : `Product #${row.product_id}`,
        quantity: Number(row.quantity),
        unit: product ? product.unit : '',
      });
    }
  }
  return {
    items,
    total_quantity: Number(totalQuantity.toFixed(6)),
    balance_count: matchingCount,
    truncated: matchingCount > items.length,
  };
}

export function getLowStockItems(limit = 500, branchId = 0) {
  const cleanBranch = branchId ? parsePositiveInt(branchId) : 0;
  const items = [];
  for (const row of stockBalances.values()) {
    if (cleanBranch && row.branch_id !== cleanBranch) continue;
    const product = products.get(row.product_id);
    const threshold = product ? product.low_stock_threshold : storeConfig.lowStockThreshold;
    if (Number(row.quantity) <= threshold) {
      items.push({
        branch_id: row.branch_id,
        product_id: row.product_id,
        variation_id: row.variation_id,
        product_name: product ? product.name : `Product #${row.product_id}`,
        quantity: Number(row.quantity),
        threshold,
        unit: product ? product.unit : '',
      });
      if (items.length >= limit) break;
    }
  }
  return items;
}

export function getStockValuation(limit = 500) {
  const items = [];
  const unvaluedItems = [];
  let totalCents = 0;
  let unvaluedQty = 0;
  let matchingCount = 0;

  for (const row of stockBalances.values()) {
    const qty = Number(row.quantity);
    if (qty <= 0) continue;
    matchingCount += 1;
    const product = products.get(row.product_id);
    if (!row.cost_complete) {
      unvaluedQty += qty;
      if (unvaluedItems.length < limit) {
        unvaluedItems.push({
          branch_id: row.branch_id,
          product_id: row.product_id,
          product_name: product ? product.name : `Product #${row.product_id}`,
          quantity: qty,
        });
      }
      continue;
    }
    const valCents = Number(row.inventory_value_cents || 0);
    totalCents += valCents;
    if (items.length < limit) {
      items.push({
        branch_id: row.branch_id,
        product_id: row.product_id,
        product_name: product ? product.name : `Product #${row.product_id}`,
        quantity: qty,
        unit_cost: centsToNumber(valCents / qty),
        stock_value: centsToNumber(valCents),
      });
    }
  }
  return {
    items,
    unvalued_items: unvaluedItems,
    unvalued_count: unvaluedItems.length,
    unvalued_quantity: Number(unvaluedQty.toFixed(6)),
    balance_count: matchingCount,
    truncated: matchingCount > items.length + unvaluedItems.length,
    total: centsToNumber(totalCents),
  };
}

const INBOUND_TYPES = new Set(['opening', 'purchase', 'sale_return', 'adjustment_in', 'transfer_in']);
const OUTBOUND_TYPES = new Set(['sale', 'purchase_return', 'adjustment_out', 'damaged', 'expired', 'transfer_out']);

export function recordStockMovement({
  branch_id,
  product_id,
  variation_id = 0,
  movement_type,
  quantity,
  unit_cost = null,
  reference_type = 'manual',
  reference_id = 0,
  note = '',
  allowInternal = false,
  actor = null,
}) {
  const manualTypes = new Set(['opening', 'adjustment_in', 'adjustment_out', 'damaged', 'expired']);
  if (!allowInternal && !manualTypes.has(movement_type)) {
    return { error: 'Sales, returns, purchases and transfers must use their dedicated workflow.' };
  }

  const branchId = parsePositiveInt(branch_id);
  const productId = parsePositiveInt(product_id);
  const qty = parsePositiveQty(quantity);
  const cleanNote = cleanText(note, 500);

  if (!branchId || !isActiveBranch(branchId)) {
    return { error: 'Select a valid active store branch.' };
  }
  if (!productId || !products.has(productId)) {
    return { error: 'Select a valid product.' };
  }
  if (!qty) {
    return { error: 'Enter a valid positive quantity (up to 6 decimals).' };
  }
  if (!allowInternal && !cleanNote) {
    return { error: 'A reason / note is required for manual stock movements.' };
  }

  const varId = Number(variation_id || 0);
  const key = `${branchId}:${productId}:${varId}`;
  const current = stockBalances.get(key) || {
    branch_id: branchId,
    product_id: productId,
    variation_id: varId,
    quantity: 0,
    inventory_value_cents: 0,
    cost_complete: 1,
    updated_at: nowKathmandu(),
  };

  const product = products.get(productId);
  let unitCostCents = Math.round(Number(product.cost_price || 0) * 100);
  if (unit_cost !== null && unit_cost !== '') {
    const parsedCost = parseMoneyToCents(unit_cost, { allowZero: true });
    if (parsedCost === null) return { error: 'Enter a valid non-negative unit cost.' };
    unitCostCents = parsedCost;
  }

  let movementCostCents = 0;
  if (OUTBOUND_TYPES.has(movement_type)) {
    if (current.quantity < qty - 0.000001) {
      return { error: `Insufficient stock for ${product.name}. Available: ${current.quantity}` };
    }
    const avgCostCents = current.quantity > 0 ? current.inventory_value_cents / current.quantity : unitCostCents;
    movementCostCents = Math.round(avgCostCents * qty);
    current.quantity = Number((current.quantity - qty).toFixed(6));
    if (current.quantity <= 0) {
      current.quantity = 0;
      current.inventory_value_cents = 0;
    } else {
      current.inventory_value_cents = Math.max(0, current.inventory_value_cents - movementCostCents);
    }
  } else if (INBOUND_TYPES.has(movement_type)) {
    movementCostCents = Math.round(unitCostCents * qty);
    current.quantity = Number((current.quantity + qty).toFixed(6));
    current.inventory_value_cents += movementCostCents;
  } else {
    return { error: 'Invalid movement type.' };
  }

  current.updated_at = nowKathmandu();
  stockBalances.set(key, current);

  const movement = {
    id: nextMovementId++,
    branch_id: branchId,
    product_id: productId,
    variation_id: varId,
    movement_type,
    quantity: qty,
    unit_cost: centsToNumber(movementCostCents / qty),
    total_cost: centsToNumber(movementCostCents),
    total_cost_cents: movementCostCents,
    cost_status: 'known',
    reference_type,
    reference_id,
    note: cleanNote,
    reversed: false,
    created_at: nowKathmandu(),
  };
  pushBoundedFront(stockMovements, movement, MAX_MOVEMENTS);
  if (!allowInternal) {
    recordAudit('stock_movement_recorded', 'stock_movement', movement.id, { movement_type, quantity: qty }, actor);
  }
  return { id: movement.id, movement };
}

export function reverseStockMovement(rawMovementId, actor = null) {
  const movementId = parsePositiveInt(rawMovementId);
  if (!movementId) return { error: 'Invalid movement ID.' };
  const original = stockMovements.find((m) => m.id === movementId);
  if (!original) return { error: 'Movement not found.' };
  if (original.reversed) return { error: 'This movement has already been reversed.' };
  const manualTypes = new Set(['opening', 'adjustment_in', 'adjustment_out', 'damaged', 'expired']);
  if (!manualTypes.has(original.movement_type)) {
    return { error: 'Only manual movements can be reversed here.' };
  }
  const oppositeType = INBOUND_TYPES.has(original.movement_type) ? 'adjustment_out' : 'adjustment_in';
  const res = recordStockMovement({
    branch_id: original.branch_id,
    product_id: original.product_id,
    variation_id: original.variation_id,
    movement_type: oppositeType,
    quantity: original.quantity,
    unit_cost: original.unit_cost.toFixed(2),
    reference_type: 'movement_reversal',
    reference_id: original.id,
    note: `Reversal of movement #${original.id}`,
    allowInternal: true,
    actor,
  });
  if (res.error) return res;
  original.reversed = true;
  recordAudit('stock_movement_reversed', 'stock_movement', original.id, { reversal_id: res.id }, actor);
  return res;
}

// --- POS Helpers (Cashier-Scoped & Exact Cent Arithmetic) ---

export function getActivePosSession(userId = null) {
  if (userId !== null && userId !== undefined) {
    return registerSessions.find((s) => s.status === 'open' && s.user_id === Number(userId)) || null;
  }
  return registerSessions.find((s) => s.status === 'open') || null;
}

export function openPosSession(rawOpeningCash, actor) {
  const cents = parseMoneyToCents(rawOpeningCash, { allowZero: true });
  if (cents === null) {
    return { error: 'Enter a valid non-negative opening cash amount (up to 2 decimal places).' };
  }
  if (getActivePosSession(actor?.id)) {
    return { error: 'You already have an open register session.' };
  }
  const session = {
    id: nextSessionId++,
    branch_id: 1,
    user_id: actor?.id ?? 0,
    cashier_name: actor?.name || 'Cashier',
    opening_cash_cents: cents,
    cash_sales_cents: 0,
    cash_refunds_cents: 0,
    opening_cash: centsToNumber(cents),
    cash_sales: 0,
    cash_refunds: 0,
    expected_cash: centsToNumber(cents),
    counted_cash: null,
    cash_difference: null,
    status: 'open',
    opened_at: nowKathmandu(),
    closed_at: null,
    note: '',
  };
  registerSessions.push(session);
  recordAudit('pos_register_opened', 'pos_register_session', session.id, { opening_cash: centsToString(cents) }, actor);
  return { session_id: session.id, session };
}

export function closePosSession(rawCountedCash, note = '', actor) {
  const session = getActivePosSession(actor?.id);
  if (!session) return { error: 'No open register session found for your account.' };
  const pendingParked = parkedSales.filter((p) => p.session_id === session.id && p.status === 'parked');
  if (pendingParked.length > 0) {
    return { error: 'Resume or complete all parked sales before closing the register.' };
  }
  const countedCents = parseMoneyToCents(rawCountedCash, { allowZero: true });
  if (countedCents === null) {
    return { error: 'Enter a valid non-negative counted cash amount.' };
  }
  const expectedCents = session.opening_cash_cents + session.cash_sales_cents - session.cash_refunds_cents;
  const diffCents = countedCents - expectedCents;
  session.expected_cash = centsToNumber(expectedCents);
  session.counted_cash = centsToNumber(countedCents);
  session.cash_difference = centsToNumber(diffCents);
  session.status = 'closed';
  session.closed_at = nowKathmandu();
  session.note = cleanText(note, 500);
  recordAudit(
    'pos_register_closed',
    'pos_register_session',
    session.id,
    { expected: centsToString(expectedCents), counted: centsToString(countedCents), diff: centsToString(diffCents) },
    actor
  );
  return {
    session_id: session.id,
    expected_cash: centsToString(expectedCents),
    counted_cash: centsToString(countedCents),
    cash_difference: centsToString(diffCents),
  };
}

export function findProductByCode(code) {
  const clean = cleanText(code, 100).toLowerCase();
  if (!clean) return { error: 'Enter a valid barcode or SKU.' };
  for (const prod of products.values()) {
    if (prod.sku.toLowerCase() === clean || prod.barcode.toLowerCase() === clean) {
      return {
        product_id: prod.id,
        variation_id: prod.variation_id,
        name: prod.name,
        sku: prod.sku,
        barcode: prod.barcode,
        price: prod.price.toFixed(2),
        price_html: `${storeConfig.currency} ${prod.price.toFixed(2)}`,
        stock: getStockBalance(1, prod.id, prod.variation_id),
        unit: prod.unit,
      };
    }
  }
  return { error: 'No purchasable product matches this barcode or SKU.' };
}

function validateDiscount(discountType, rawDiscountValue, canDiscount) {
  const type = ['none', 'fixed', 'percent'].includes(discountType) ? discountType : 'none';
  if (type === 'none') {
    return { type: 'none', valueStr: '0.00', cents: 0, percent: 0 };
  }
  const cents = parseMoneyToCents(rawDiscountValue === '' ? '0' : rawDiscountValue, { allowZero: true });
  if (cents === null) {
    return { error: 'Enter a valid non-negative discount amount (up to 2 decimal places).' };
  }
  if (cents > 0 && !canDiscount) {
    return { error: 'Only a Shop Owner or Manager can apply manual POS discounts.' };
  }
  if (type === 'percent' && cents > 10000) {
    return { error: 'Percentage discount must be between 0 and 100.' };
  }
  return { type, valueStr: centsToString(cents), cents, percent: cents / 100 };
}

export function parkPosSale({ items, discount_type = 'none', discount_value = '0', label = '', actor, canDiscount = false }) {
  const session = getActivePosSession(actor?.id);
  if (!session) return { error: 'Open your register before parking a sale.' };
  if (!Array.isArray(items) || items.length === 0 || items.length > 100) {
    return { error: 'The parked cart must contain between 1 and 100 items.' };
  }
  const disc = validateDiscount(discount_type, discount_value, canDiscount);
  if (disc.error) return disc;

  const cleanItems = [];
  for (const line of items) {
    const productId = parsePositiveInt(line?.product_id);
    const qty = parsePositiveQty(line?.quantity);
    if (!productId || !products.has(productId) || !qty) {
      return { error: 'A parked sale contains an invalid product or quantity.' };
    }
    cleanItems.push({ product_id: productId, variation_id: 0, quantity: qty });
  }
  const parked = {
    id: nextParkedId++,
    session_id: session.id,
    user_id: actor?.id ?? 0,
    items: cleanItems,
    discount_type: disc.type,
    discount_value: disc.valueStr,
    label: cleanText(label, 190),
    status: 'parked',
    created_at: nowKathmandu(),
  };
  parkedSales.push(parked);
  return { parked_id: parked.id };
}

export function listParkedPosSales(actor) {
  const session = getActivePosSession(actor?.id);
  if (!session) return [];
  return parkedSales
    .filter((p) => p.session_id === session.id && p.status === 'parked')
    .map((p) => ({
      id: p.id,
      label: p.label,
      created_at: p.created_at,
    }));
}

export function resumeParkedPosSale(rawParkedId, actor) {
  const parkedId = parsePositiveInt(rawParkedId);
  if (!parkedId) return { error: 'Invalid parked sale ID.' };
  const session = getActivePosSession(actor?.id);
  if (!session) return { error: 'Open your register before resuming a sale.' };
  const sale = parkedSales.find((p) => p.id === parkedId && p.session_id === session.id && p.status === 'parked');
  if (!sale) return { error: 'Parked sale not found or already resumed.' };

  const hydratedItems = [];
  for (const line of sale.items) {
    const prod = products.get(line.product_id);
    if (!prod) return { error: 'A product in this parked sale is no longer available.' };
    hydratedItems.push({
      product_id: prod.id,
      variation_id: prod.variation_id,
      name: prod.name,
      sku: prod.sku,
      barcode: prod.barcode,
      price: prod.price.toFixed(2),
      price_html: `${storeConfig.currency} ${prod.price.toFixed(2)}`,
      stock: getStockBalance(1, prod.id, prod.variation_id),
      unit: prod.unit,
      quantity: line.quantity,
    });
  }
  sale.status = 'resumed';
  return {
    items: hydratedItems,
    discount_type: sale.discount_type,
    discount_value: sale.discount_value,
  };
}

const VALID_TENDER_METHODS = new Set(['cash', 'card', 'bank_transfer', 'other']);

export function posCheckout({
  items,
  payment_method,
  cash_received = '',
  discount_type = 'none',
  discount_value = '0',
  split_payments = [],
  request_key,
  actor,
  canDiscount = false,
}) {
  const cleanKey = cleanText(request_key, 128);
  if (!cleanKey) return { error: 'The checkout request key is missing. Refresh the POS screen and try again.' };

  const fingerprint = crypto
    .createHash('sha256')
    .update(JSON.stringify({ items, payment_method, cash_received, discount_type, discount_value, split_payments, user: actor?.id ?? 0 }))
    .digest('hex');

  if (posSaleRequests.has(cleanKey)) {
    const cached = posSaleRequests.get(cleanKey);
    if (cached.fingerprint !== fingerprint) {
      return { error: 'This checkout request key was already used for a different cart. Refresh the POS screen.', status: 409 };
    }
    return cached.order;
  }

  const session = getActivePosSession(actor?.id);
  if (!session) return { error: 'Open your register before completing a sale.' };
  if (!Array.isArray(items) || items.length === 0 || items.length > 100) {
    return { error: 'Add between 1 and 100 valid cart items before checkout.' };
  }

  const disc = validateDiscount(discount_type, discount_value, canDiscount);
  if (disc.error) return disc;

  // Aggregate duplicate product lines so combined qty cannot bypass stock checks
  const aggregated = new Map();
  for (const line of items) {
    const productId = parsePositiveInt(line?.product_id);
    const qty = parsePositiveQty(line?.quantity);
    if (!productId || !products.has(productId) || !qty) {
      return { error: 'Cart contains an invalid product or quantity.' };
    }
    aggregated.set(productId, Number(((aggregated.get(productId) || 0) + qty).toFixed(6)));
  }

  let subtotalCents = 0;
  const orderItems = [];
  for (const [productId, qty] of aggregated.entries()) {
    const prod = products.get(productId);
    const available = getStockBalance(1, prod.id, prod.variation_id);
    if (available < qty - 0.000001) {
      return { error: `Insufficient stock for ${prod.name}. Available: ${available}` };
    }
    const unitCents = Math.round(prod.price * 100);
    const lineTotalCents = Math.round(unitCents * qty);
    subtotalCents += lineTotalCents;
    orderItems.push({
      product_id: prod.id,
      variation_id: prod.variation_id,
      name: prod.name,
      sku: prod.sku,
      unit: prod.unit,
      price: centsToNumber(unitCents),
      quantity: qty,
      total: centsToNumber(lineTotalCents),
    });
  }

  let discountCents = 0;
  if (disc.type === 'fixed') {
    if (disc.cents > subtotalCents) {
      return { error: 'Fixed discount cannot exceed the cart subtotal.' };
    }
    discountCents = disc.cents;
  } else if (disc.type === 'percent') {
    discountCents = Math.round((subtotalCents * disc.cents) / 10000);
  }

  const netTotalCents = subtotalCents - discountCents;
  const taxCents = 0; // VAT calculation pending owner/tax-professional configuration
  const grandTotalCents = netTotalCents + taxCents;

  const tenders = [];
  let cashTenderedCents = 0;
  let changeCents = 0;

  if (payment_method === 'split') {
    if (!Array.isArray(split_payments) || split_payments.length === 0) {
      return { error: 'Enter split payment amounts.' };
    }
    let splitSumCents = 0;
    for (const sp of split_payments) {
      const method = String(sp?.method || '').trim();
      if (!VALID_TENDER_METHODS.has(method)) {
        return { error: 'Select valid payment methods for split tenders.' };
      }
      const amtStr = sp?.amount === '' || sp?.amount === undefined ? '0' : sp.amount;
      const amtCents = parseMoneyToCents(amtStr, { allowZero: true });
      if (amtCents === null) {
        return { error: 'Enter valid non-negative amounts for split tenders.' };
      }
      if (amtCents > 0) {
        splitSumCents += amtCents;
        tenders.push({ method, amount: centsToNumber(amtCents), amount_cents: amtCents });
        if (method === 'cash') cashTenderedCents += amtCents;
      }
    }
    if (splitSumCents !== grandTotalCents) {
      return {
        error: `Split payment total (${centsToString(splitSumCents)}) must exactly equal sale total (${centsToString(grandTotalCents)}).`,
      };
    }
  } else if (payment_method === 'cash') {
    const receivedCents = cash_received === '' ? grandTotalCents : parseMoneyToCents(cash_received, { allowZero: true });
    if (receivedCents === null || receivedCents < grandTotalCents) {
      return { error: `Cash received must be at least ${centsToString(grandTotalCents)}.` };
    }
    cashTenderedCents = grandTotalCents;
    changeCents = receivedCents - grandTotalCents;
    tenders.push({ method: 'cash', amount: centsToNumber(grandTotalCents), amount_cents: grandTotalCents, received: centsToNumber(receivedCents) });
  } else if (VALID_TENDER_METHODS.has(payment_method)) {
    tenders.push({ method: payment_method, amount: centsToNumber(grandTotalCents), amount_cents: grandTotalCents });
  } else {
    return { error: 'Select a valid payment method.' };
  }

  const orderId = nextOrderId++;
  const orderNumber = `POS-${String(orderId).padStart(6, '0')}`;

  // Atomic stock deduction with snapshot rollback
  const applied = [];
  let totalCogsCents = 0;
  for (const item of orderItems) {
    const snap = snapshotBalance(1, item.product_id, item.variation_id);
    const mov = recordStockMovement({
      branch_id: 1,
      product_id: item.product_id,
      variation_id: item.variation_id,
      movement_type: 'sale',
      quantity: item.quantity,
      reference_type: 'pos_order',
      reference_id: orderId,
      note: `POS sale ${orderNumber}`,
      allowInternal: true,
      actor,
    });
    if (mov.error) {
      rollbackMovements(applied);
      return mov;
    }
    applied.push({ snap, movementId: mov.id });
    totalCogsCents += mov.movement.total_cost_cents;
  }

  // Post accounting journal and verify success before finalizing sale
  const tenderAccountMap = { cash: '1000', bank_transfer: '1010', card: '1020', other: '1030' };
  const journalLines = [];
  for (const t of tenders) {
    const code = tenderAccountMap[t.method] || '1030';
    const acct = accounts.find((a) => a.account_code === code);
    if (acct && t.amount_cents > 0) {
      journalLines.push({ account_id: acct.id, debit_cents: t.amount_cents, credit_cents: 0, memo: `POS ${t.method} tender` });
    }
  }
  const salesAcct = accounts.find((a) => a.account_code === '4000');
  if (salesAcct && grandTotalCents > 0) {
    journalLines.push({ account_id: salesAcct.id, debit_cents: 0, credit_cents: grandTotalCents, memo: `POS sale ${orderNumber}` });
  }
  if (totalCogsCents > 0) {
    const cogsAcct = accounts.find((a) => a.account_code === '5000');
    const invAcct = accounts.find((a) => a.account_code === '1200');
    if (cogsAcct && invAcct) {
      journalLines.push({ account_id: cogsAcct.id, debit_cents: totalCogsCents, credit_cents: 0, memo: `COGS ${orderNumber}` });
      journalLines.push({ account_id: invAcct.id, debit_cents: 0, credit_cents: totalCogsCents, memo: `Inventory issue ${orderNumber}` });
    }
  }
  if (journalLines.length >= 2) {
    const jeRes = postJournalEntry({
      entry_date: todayKathmandu(),
      description: `POS Sale ${orderNumber}`,
      source_type: 'pos_sale',
      request_key: `pos-sale-${orderId}`,
      lines: journalLines,
      actor,
    });
    if (jeRes.error) {
      rollbackMovements(applied);
      return { error: `Sale rolled back because accounting journal failed: ${jeRes.error}` };
    }
  }

  // Only update register cash after both stock and journal succeeded
  session.cash_sales_cents += cashTenderedCents;
  session.cash_sales = centsToNumber(session.cash_sales_cents);
  session.expected_cash = centsToNumber(session.opening_cash_cents + session.cash_sales_cents - session.cash_refunds_cents);

  const order = {
    id: orderId,
    order_number: orderNumber,
    session_id: session.id,
    cashier_name: actor?.name || 'Cashier',
    items: orderItems,
    subtotal: centsToString(subtotalCents),
    discount: centsToString(discountCents),
    tax: centsToString(taxCents),
    total: centsToString(grandTotalCents),
    change: centsToString(changeCents),
    currency: storeConfig.currency,
    payment_method,
    tenders: tenders.map(({ method, amount, received }) => (received !== undefined ? { method, amount, received } : { method, amount })),
    receipt_url: `/pos/receipt/${orderId}`,
    created_at: nowKathmandu(),
  };

  posOrders.set(orderId, order);
  if (posSaleRequests.size >= MAX_POS_REQUEST_KEYS) {
    const oldest = posSaleRequests.keys().next().value;
    if (oldest) posSaleRequests.delete(oldest);
  }
  posSaleRequests.set(cleanKey, { fingerprint, order });
  recordAudit('pos_sale_completed', 'pos_order', orderId, { order_number: orderNumber, total: order.total }, actor);
  return order;
}

// --- Accounting Helpers (Exact Integer Paisa Arithmetic) ---

export function postJournalEntry({ entry_date, description, source_type = 'manual', request_key, lines, actor = null }) {
  const cleanKey = cleanText(request_key, 128) || crypto.randomUUID();
  const existing = journalEntries.find((j) => j.request_key === cleanKey);
  if (existing) return { entry: existing, idempotent: true };

  const cleanDate = entry_date ? cleanText(entry_date, 20) : todayKathmandu();
  if (!isValidCalendarDate(cleanDate)) {
    return { error: 'Enter a valid journal date in YYYY-MM-DD format.' };
  }
  const closedPeriod = accountingPeriods.find(
    (p) => p.status === 'closed' && cleanDate >= p.start_date && cleanDate <= p.end_date
  );
  if (closedPeriod) {
    return { error: `Accounting period "${closedPeriod.name}" is closed for ${cleanDate}. Reopen it before posting.` };
  }
  if (!Array.isArray(lines) || lines.length < 2) {
    return { error: 'A journal entry requires at least two lines.' };
  }

  let debitSum = 0;
  let creditSum = 0;
  const resolvedLines = [];
  for (const l of lines) {
    const acctId = parsePositiveInt(l?.account_id);
    const acct = acctId ? accounts.find((a) => a.id === acctId && a.is_active === 1) : null;
    if (!acct) return { error: 'Select valid active accounts for all journal lines.' };

    const debitCents = l.debit_cents !== undefined ? Math.round(Number(l.debit_cents)) : parseMoneyToCents(l.debit ?? '0', { allowZero: true });
    const creditCents = l.credit_cents !== undefined ? Math.round(Number(l.credit_cents)) : parseMoneyToCents(l.credit ?? '0', { allowZero: true });
    if (debitCents === null || creditCents === null || !Number.isSafeInteger(debitCents) || !Number.isSafeInteger(creditCents)) {
      return { error: 'Enter valid non-negative amounts with up to two decimal places.' };
    }
    if ((debitCents === 0 && creditCents === 0) || (debitCents > 0 && creditCents > 0)) {
      return { error: 'Each journal line must have either a positive debit or a positive credit.' };
    }
    debitSum += debitCents;
    creditSum += creditCents;
    resolvedLines.push({
      account_id: acct.id,
      account_code: acct.account_code,
      account_name: acct.name,
      debit: centsToNumber(debitCents),
      credit: centsToNumber(creditCents),
      debit_cents: debitCents,
      credit_cents: creditCents,
      memo: cleanText(l.memo, 255),
    });
  }

  // Prevent manual 2-line self-offsetting entry on the same account
  if (source_type === 'manual' && resolvedLines.length === 2 && resolvedLines[0].account_id === resolvedLines[1].account_id) {
    return { error: 'Debit and credit accounts must be different for a manual journal entry.' };
  }

  if (debitSum === 0 || debitSum !== creditSum) {
    return { error: `Journal entry must balance. Debits: ${centsToString(debitSum)}, Credits: ${centsToString(creditSum)}` };
  }

  const id = nextJournalId++;
  const entry = {
    id,
    entry_number: `JE-${String(id).padStart(8, '0')}`,
    entry_date: cleanDate,
    description: cleanText(description, 255) || 'Manual journal entry',
    source_type: cleanText(source_type, 50),
    status: 'posted',
    request_key: cleanKey,
    reversed_entry_id: null,
    created_at: nowKathmandu(),
    lines: resolvedLines,
  };
  journalEntries.unshift(entry);
  recordAudit('journal_entry_posted', 'journal_entry', id, { entry_number: entry.entry_number, amount: centsToString(debitSum) }, actor);
  return { entry };
}

export function getTrialBalance() {
  const balances = new Map();
  for (const acct of accounts) {
    balances.set(acct.id, {
      account_id: acct.id,
      account_code: acct.account_code,
      name: acct.name,
      account_type: acct.account_type,
      normal_balance: acct.normal_balance,
      debit_cents: 0,
      credit_cents: 0,
    });
  }
  for (const je of journalEntries) {
    if (je.status !== 'posted') continue;
    for (const line of je.lines) {
      const row = balances.get(line.account_id);
      if (row) {
        row.debit_cents += line.debit_cents !== undefined ? line.debit_cents : Math.round(line.debit * 100);
        row.credit_cents += line.credit_cents !== undefined ? line.credit_cents : Math.round(line.credit * 100);
      }
    }
  }
  const rows = [];
  let totalDebitsCents = 0;
  let totalCreditsCents = 0;
  let netDebitsCents = 0;
  let netCreditsCents = 0;

  for (const row of balances.values()) {
    if (row.debit_cents > 0 || row.credit_cents > 0) {
      totalDebitsCents += row.debit_cents;
      totalCreditsCents += row.credit_cents;
      const diff = row.debit_cents - row.credit_cents;
      const closingDebit = diff > 0 ? diff : 0;
      const closingCredit = diff < 0 ? -diff : 0;
      netDebitsCents += closingDebit;
      netCreditsCents += closingCredit;
      rows.push({
        account_id: row.account_id,
        account_code: row.account_code,
        name: row.name,
        account_type: row.account_type,
        normal_balance: row.normal_balance,
        debit_total: centsToNumber(row.debit_cents),
        credit_total: centsToNumber(row.credit_cents),
        closing_debit: centsToNumber(closingDebit),
        closing_credit: centsToNumber(closingCredit),
      });
    }
  }
  return {
    rows,
    total_debits: centsToNumber(totalDebitsCents),
    total_credits: centsToNumber(totalCreditsCents),
    net_debits: centsToNumber(netDebitsCents),
    net_credits: centsToNumber(netCreditsCents),
  };
}

// --- Suppliers & Purchases Helpers ---

export function saveSupplier(input, rawSupplierId = 0, actor = null) {
  const name = cleanText(input?.name, 190);
  if (!name) return { error: 'Enter a supplier name of no more than 190 characters.' };

  const rawEmail = cleanText(input?.email, 190);
  if (rawEmail && !isValidEmail(rawEmail)) {
    return { error: 'Enter a valid supplier email address.' };
  }

  const data = {
    name,
    contact_person: cleanText(input?.contact_person, 190),
    phone: cleanText(input?.phone, 80),
    email: rawEmail,
    tax_id: cleanText(input?.tax_id, 100),
    address: cleanText(input?.address, 500),
    notes: cleanText(input?.notes, 500),
    is_active: input?.is_active ? 1 : 0,
  };

  const supplierId = rawSupplierId ? parsePositiveInt(rawSupplierId) : 0;
  if (supplierId) {
    const existing = suppliers.find((s) => s.id === supplierId);
    if (!existing) return { error: 'Supplier not found.' };
    Object.assign(existing, data);
    recordAudit('supplier_updated', 'supplier', existing.id, { active: Boolean(data.is_active) }, actor);
    return { supplier: existing };
  }
  const created = { id: nextSupplierId++, ...data };
  suppliers.push(created);
  recordAudit('supplier_created', 'supplier', created.id, { active: Boolean(data.is_active) }, actor);
  return { supplier: created };
}

export function createPurchaseOrder({ supplier_id, order_date, expected_date, notes, product_id, quantity, unit_cost, items, actor = null }) {
  const supplierId = parsePositiveInt(supplier_id);
  const supplier = supplierId ? suppliers.find((s) => s.id === supplierId && s.is_active === 1) : null;
  if (!supplier) return { error: 'Select an active supplier.' };

  const cleanOrderDate = order_date ? cleanText(order_date, 20) : todayKathmandu();
  const cleanExpectedDate = expected_date ? cleanText(expected_date, 20) : '';
  if (!isValidCalendarDate(cleanOrderDate)) {
    return { error: 'Enter a valid order date in YYYY-MM-DD format.' };
  }
  if (cleanExpectedDate && (!isValidCalendarDate(cleanExpectedDate) || cleanExpectedDate < cleanOrderDate)) {
    return { error: 'Expected date must be a valid calendar date on or after the order date.' };
  }

  // Support both multi-line items[] array and single-item form payload
  const rawLines = Array.isArray(items) && items.length > 0 ? items : [{ product_id, quantity, unit_cost }];
  const parsedLines = [];
  let subtotalCents = 0;

  for (const line of rawLines) {
    const pid = parsePositiveInt(line?.product_id);
    const product = pid ? products.get(pid) : null;
    const qty = parsePositiveQty(line?.quantity);
    const costCents = parseMoneyToCents(line?.unit_cost, { allowZero: true });
    if (!product || !qty || costCents === null) {
      return { error: 'Each item needs a valid product, positive quantity and non-negative unit cost.' };
    }
    const lineCents = Math.round(costCents * qty);
    subtotalCents += lineCents;
    parsedLines.push({
      product_id: product.id,
      variation_id: 0,
      product_name: product.name,
      quantity: qty,
      unit_cost: centsToNumber(costCents),
      line_total: centsToNumber(lineCents),
    });
  }

  if (parsedLines.length === 0 || parsedLines.length > 100) {
    return { error: 'Add between 1 and 100 valid purchase order items.' };
  }

  const id = nextPurchaseOrderId++;
  const po = {
    id,
    order_number: `PO-${String(id).padStart(8, '0')}`,
    supplier_id: supplier.id,
    supplier_name: supplier.name,
    status: 'draft',
    order_date: cleanOrderDate,
    expected_date: cleanExpectedDate,
    notes: cleanText(notes, 500),
    subtotal: centsToNumber(subtotalCents),
    subtotal_cents: subtotalCents,
    items: parsedLines,
    created_at: nowKathmandu(),
  };
  purchaseOrders.unshift(po);
  recordAudit('purchase_order_created', 'purchase_order', po.id, { order_number: po.order_number, subtotal: centsToString(subtotalCents) }, actor);
  return { order: po };
}

export function markPurchaseOrderOrdered(rawOrderId, actor = null) {
  const orderId = parsePositiveInt(rawOrderId);
  if (!orderId) return { error: 'Invalid purchase order ID.' };
  const po = purchaseOrders.find((p) => p.id === orderId);
  if (!po || po.status !== 'draft') return { error: 'Only draft purchase orders can be marked as ordered.' };
  po.status = 'ordered';
  recordAudit('purchase_order_ordered', 'purchase_order', po.id, { order_number: po.order_number }, actor);
  return { order: po };
}

// --- Product Catalogue Management (Unified Storefront + POS + Inventory) ---

export function saveProduct(input, rawProductId = 0, actor = null) {
  const name = cleanText(input?.name, 160);
  const sku = cleanText(input?.sku, 60).toUpperCase();
  const barcode = cleanText(input?.barcode, 60);
  const unit = cleanText(input?.unit, 20) || 'pcs';
  const priceCents = parseMoneyToCents(input?.price, { allowZero: false });
  const costCents = parseMoneyToCents(input?.cost_price ?? '0', { allowZero: true });
  const categoryId = parsePositiveInt(input?.category_id);
  const brandId = parsePositiveInt(input?.brand_id);
  const lowThreshold = Number.isFinite(Number(input?.low_stock_threshold))
    ? Math.max(0, Math.min(100000, Math.floor(Number(input.low_stock_threshold))))
    : storeConfig.lowStockThreshold;
  const shortDescription = cleanText(input?.short_description, 240);
  const description = cleanText(input?.description, 1000);
  const isActive = input?.is_active === undefined || input?.is_active === '1' || input?.is_active === 1 || input?.is_active === true ? 1 : 0;

  if (!name) return { error: 'Enter a product name.' };
  if (!sku) return { error: 'Enter a unique SKU.' };
  if (priceCents === null) return { error: 'Enter a valid selling price greater than 0.' };
  if (costCents === null) return { error: 'Enter a valid non-negative cost price.' };
  if (!categoryId || !categories.some((c) => c.id === categoryId)) {
    return { error: 'Select a valid product category.' };
  }
  if (!brandId || !brands.some((b) => b.id === brandId)) {
    return { error: 'Select a valid brand.' };
  }

  const productId = rawProductId ? parsePositiveInt(rawProductId) : 0;
  for (const existing of products.values()) {
    if (existing.id === productId) continue;
    if (existing.sku.toLowerCase() === sku.toLowerCase()) {
      return { error: `SKU "${sku}" is already used by ${existing.name}.` };
    }
    if (barcode && existing.barcode && existing.barcode.toLowerCase() === barcode.toLowerCase()) {
      return { error: `Barcode "${barcode}" is already used by ${existing.name}.` };
    }
  }

  if (productId) {
    const existing = products.get(productId);
    if (!existing) return { error: 'Product not found.' };
    existing.name = name;
    existing.sku = sku;
    existing.barcode = barcode || existing.barcode;
    existing.price = centsToNumber(priceCents);
    existing.cost_price = centsToNumber(costCents);
    existing.unit = unit;
    existing.category_id = categoryId;
    existing.brand_id = brandId;
    existing.low_stock_threshold = lowThreshold;
    existing.short_description = shortDescription;
    existing.description = description;
    existing.is_active = isActive;
    recordAudit('product_updated', 'product', existing.id, { sku, price: centsToString(priceCents), active: Boolean(isActive) }, actor);
    return { product: existing };
  }

  const newId = nextProductId++;
  const product = {
    id: newId,
    variation_id: 0,
    name,
    sku,
    barcode: barcode || `89010010${String(newId).padStart(4, '0')}`,
    price: centsToNumber(priceCents),
    cost_price: centsToNumber(costCents),
    unit,
    category_id: categoryId,
    brand_id: brandId,
    low_stock_threshold: lowThreshold,
    is_active: isActive,
    image_url: '',
    short_description: shortDescription || name,
    description: description || shortDescription || name,
    created_at: nowKathmandu(),
  };
  products.set(newId, product);

  // Ensure initial balance row exists for Main Store
  const key = `1:${newId}:0`;
  if (!stockBalances.has(key)) {
    stockBalances.set(key, {
      branch_id: 1,
      product_id: newId,
      variation_id: 0,
      quantity: 0,
      inventory_value_cents: 0,
      cost_complete: 1,
      updated_at: nowKathmandu(),
    });
  }

  // Optional opening stock on product creation
  const openingQtyRaw = String(input?.opening_stock ?? '').trim();
  if (openingQtyRaw !== '' && Number(openingQtyRaw) > 0) {
    const movRes = recordStockMovement({
      branch_id: 1,
      product_id: newId,
      movement_type: 'opening',
      quantity: openingQtyRaw,
      unit_cost: centsToString(costCents),
      note: 'Opening stock at product creation',
      allowInternal: true,
      actor,
    });
    if (movRes.error) {
      products.delete(newId);
      stockBalances.delete(key);
      return movRes;
    }
  }

  recordAudit('product_created', 'product', newId, { sku, price: centsToString(priceCents) }, actor);
  return { product };
}

// --- Unified Orders, Status Transitions & Goods Receiving (GRN) ---

export const ONLINE_ORDER_STATUSES = ['pending', 'confirmed', 'packed', 'shipped', 'delivered', 'cancelled'];

export function listUnifiedOrders() {
  const rows = [];
  for (const o of onlineOrders.values()) {
    rows.push({
      id: o.id,
      order_number: o.order_number,
      channel: 'online',
      customer_name: o.customer_name,
      phone: o.phone || '',
      address: o.address || '',
      payment_method: o.payment_method || 'cod',
      status: o.status || 'pending',
      item_count: o.items.reduce((acc, i) => acc + Number(i.quantity || 0), 0),
      total: o.total,
      currency: o.currency,
      receipt_url: '',
      created_at: o.created_at,
    });
  }
  for (const o of posOrders.values()) {
    rows.push({
      id: o.id,
      order_number: o.order_number,
      channel: 'pos',
      customer_name: 'Walk-in Store Customer',
      phone: '',
      address: 'Main Store Counter',
      payment_method: o.payment_method,
      status: 'completed',
      item_count: o.items.reduce((acc, i) => acc + Number(i.quantity || 0), 0),
      total: o.total,
      currency: o.currency,
      receipt_url: o.receipt_url,
      created_at: o.created_at,
    });
  }
  rows.sort((a, b) => b.created_at.localeCompare(a.created_at));
  return rows;
}

export function updateOnlineOrderStatus(rawOrderId, nextStatus, actor = null) {
  const orderId = parsePositiveInt(rawOrderId);
  const order = orderId ? onlineOrders.get(orderId) : null;
  if (!order) return { error: 'Online order not found.' };
  const cleanStatus = String(nextStatus || '').trim();
  if (!ONLINE_ORDER_STATUSES.includes(cleanStatus)) {
    return { error: 'Select a valid order status.' };
  }
  if (order.status === 'cancelled') {
    return { error: 'Cancelled orders cannot be reopened.' };
  }
  if (order.status === 'delivered' && cleanStatus !== 'delivered') {
    return { error: 'Delivered orders cannot be changed back.' };
  }
  if (order.status === cleanStatus) return { order };

  if (cleanStatus === 'cancelled') {
    // Restore inventory atomically
    const applied = [];
    let restoredCostCents = 0;
    for (const item of order.items) {
      const prod = products.get(item.product_id);
      const snap = snapshotBalance(1, item.product_id, 0);
      const mov = recordStockMovement({
        branch_id: 1,
        product_id: item.product_id,
        variation_id: 0,
        movement_type: 'sale_return',
        quantity: item.quantity,
        unit_cost: prod ? Number(prod.cost_price || 0).toFixed(2) : '0.00',
        reference_type: 'online_order_cancel',
        reference_id: order.id,
        note: `Cancelled online order ${order.order_number}`,
        allowInternal: true,
        actor,
      });
      if (mov.error) {
        rollbackMovements(applied);
        return mov;
      }
      applied.push({ snap, movementId: mov.id });
      restoredCostCents += mov.movement.total_cost_cents;
    }

    const arAcct = accounts.find((a) => a.account_code === '1100');
    const returnsAcct = accounts.find((a) => a.account_code === '4100');
    const invAcct = accounts.find((a) => a.account_code === '1200');
    const cogsAcct = accounts.find((a) => a.account_code === '5000');
    const totalCents = order.total_cents !== undefined ? order.total_cents : parseMoneyToCents(order.total, { allowZero: true }) || 0;
    if (arAcct && returnsAcct && totalCents > 0) {
      const lines = [
        { account_id: returnsAcct.id, debit_cents: totalCents, credit_cents: 0, memo: `Cancel ${order.order_number}` },
        { account_id: arAcct.id, debit_cents: 0, credit_cents: totalCents, memo: `Reverse AR ${order.order_number}` },
      ];
      if (invAcct && cogsAcct && restoredCostCents > 0) {
        lines.push({ account_id: invAcct.id, debit_cents: restoredCostCents, credit_cents: 0, memo: `Restock ${order.order_number}` });
        lines.push({ account_id: cogsAcct.id, debit_cents: 0, credit_cents: restoredCostCents, memo: `Reverse COGS ${order.order_number}` });
      }
      const jeRes = postJournalEntry({
        entry_date: todayKathmandu(),
        description: `Cancelled Online Order ${order.order_number}`,
        source_type: 'online_order_cancel',
        request_key: `online-cancel-${order.id}`,
        lines,
        actor,
      });
      if (jeRes.error) {
        rollbackMovements(applied);
        return jeRes;
      }
    }
  }

  order.status = cleanStatus;
  recordAudit('online_order_status_updated', 'online_order', order.id, { order_number: order.order_number, status: cleanStatus }, actor);
  return { order };
}

export function receivePurchaseOrder({ order_id, branch_id = 1, received_date = '', note = '', actor = null }) {
  const poId = parsePositiveInt(order_id);
  const branchId = parsePositiveInt(branch_id);
  if (!poId) return { error: 'Select a valid purchase order.' };
  if (!branchId || !isActiveBranch(branchId)) return { error: 'Select an active store branch.' };
  const po = purchaseOrders.find((p) => p.id === poId);
  if (!po) return { error: 'Purchase order not found.' };
  if (po.status !== 'ordered') return { error: 'Only ordered purchase orders can be received.' };

  const cleanDate = received_date ? cleanText(received_date, 20) : todayKathmandu();
  if (!isValidCalendarDate(cleanDate)) {
    return { error: 'Enter a valid receiving date (YYYY-MM-DD).' };
  }

  const applied = [];
  let totalCostCents = 0;
  for (const item of po.items) {
    const snap = snapshotBalance(branchId, item.product_id, item.variation_id || 0);
    const mov = recordStockMovement({
      branch_id: branchId,
      product_id: item.product_id,
      variation_id: item.variation_id || 0,
      movement_type: 'purchase',
      quantity: item.quantity,
      unit_cost: Number(item.unit_cost).toFixed(2),
      reference_type: 'purchase_order',
      reference_id: po.id,
      note: cleanText(note, 250) || `Goods received for ${po.order_number}`,
      allowInternal: true,
      actor,
    });
    if (mov.error) {
      rollbackMovements(applied);
      return mov;
    }
    applied.push({ snap, movementId: mov.id });
    totalCostCents += mov.movement.total_cost_cents;
  }

  const invAcct = accounts.find((a) => a.account_code === '1200');
  const apAcct = accounts.find((a) => a.account_code === '2000');
  if (invAcct && apAcct && totalCostCents > 0) {
    const jeRes = postJournalEntry({
      entry_date: cleanDate,
      description: `Goods Received (${po.order_number} — ${po.supplier_name})`,
      source_type: 'purchase_receive',
      request_key: `po-receive-${po.id}`,
      lines: [
        { account_id: invAcct.id, debit_cents: totalCostCents, credit_cents: 0, memo: `Received ${po.order_number}` },
        { account_id: apAcct.id, debit_cents: 0, credit_cents: totalCostCents, memo: `Payable ${po.supplier_name}` },
      ],
      actor,
    });
    if (jeRes.error) {
      rollbackMovements(applied);
      return jeRes;
    }
  }

  po.status = 'received';
  po.received_date = cleanDate;
  recordAudit('purchase_order_received', 'purchase_order', po.id, { order_number: po.order_number, total: centsToString(totalCostCents) }, actor);
  return { order: po };
}

// --- Customers Directory & Dashboard Metrics ---

export function saveCustomer(input, actor = null) {
  const name = cleanText(input?.name, 120);
  const phone = cleanText(input?.phone, 40);
  const email = cleanText(input?.email, 190);
  const address = cleanText(input?.address, 250);
  if (!name) return { error: 'Enter the customer name.' };
  if (email && !isValidEmail(email)) return { error: 'Enter a valid email address.' };

  const created = {
    id: nextCustomerId++,
    name,
    phone,
    email,
    address,
    order_count: 0,
    total_spent_cents: 0,
    total_spent: 0,
    last_order_at: '',
    created_at: nowKathmandu(),
  };
  customers.unshift(created);
  recordAudit('customer_created', 'customer', created.id, { name }, actor);
  return { customer: created };
}

export function getDashboardSummary() {
  const today = todayKathmandu();
  let todaySalesCents = 0;
  let onlinePendingCount = 0;
  for (const o of onlineOrders.values()) {
    if (o.status !== 'cancelled' && o.created_at.startsWith(today)) {
      todaySalesCents += o.total_cents !== undefined ? o.total_cents : Math.round(Number(o.total || 0) * 100);
    }
    if (o.status === 'pending' || o.status === 'confirmed' || o.status === 'packed') {
      onlinePendingCount += 1;
    }
  }
  for (const o of posOrders.values()) {
    if (o.created_at.startsWith(today)) {
      todaySalesCents += Math.round(Number(o.total || 0) * 100);
    }
  }
  const valuation = getStockValuation(500);
  const orderedPoCount = purchaseOrders.filter((p) => p.status === 'ordered').length;
  return {
    today_sales: centsToNumber(todaySalesCents),
    online_pending_count: onlinePendingCount,
    total_orders: onlineOrders.size + posOrders.size,
    inventory_value: valuation.total,
    low_stock_count: getLowStockItems(500, 0).length,
    product_count: products.size,
    branch_count: branches.filter((b) => b.is_active === 1).length,
    ordered_po_count: orderedPoCount,
    customer_count: customers.length,
    recent_orders: listUnifiedOrders().slice(0, 6),
  };
}

// ============================================================
// SECONDARY MODULES (All 6 Previously Stubbed Features)
// ============================================================

// --- 1. Accounting Periods ---

let nextPeriodId = 2;
export const accountingPeriods = [
  {
    id: 1,
    name: 'FY 2026-12 (Mangsir/Poush)',
    start_date: '2026-12-01',
    end_date: '2026-12-31',
    status: 'open',
    closed_at: null,
    closed_by: null,
    created_at: '2026-12-01 09:00:00',
  },
];

export function listAccountingPeriods() {
  return [...accountingPeriods].sort((a, b) => b.start_date.localeCompare(a.start_date));
}

export function saveAccountingPeriod({ name, start_date, end_date, actor = null }) {
  const cleanName = cleanText(name, 120);
  const start = cleanText(start_date, 20);
  const end = cleanText(end_date, 20);
  if (!cleanName) return { error: 'Enter a period name.' };
  if (!isValidCalendarDate(start) || !isValidCalendarDate(end)) {
    return { error: 'Enter valid start and end dates (YYYY-MM-DD).' };
  }
  if (end < start) {
    return { error: 'End date must be on or after the start date.' };
  }
  const overlap = accountingPeriods.find((p) => !(end < p.start_date || start > p.end_date));
  if (overlap) {
    return { error: `Date range overlaps with existing period "${overlap.name}".` };
  }
  const period = {
    id: nextPeriodId++,
    name: cleanName,
    start_date: start,
    end_date: end,
    status: 'open',
    closed_at: null,
    closed_by: null,
    created_at: nowKathmandu(),
  };
  accountingPeriods.push(period);
  recordAudit('accounting_period_created', 'accounting_period', period.id, { name: cleanName, start, end }, actor);
  return { period };
}

export function toggleAccountingPeriodStatus(rawPeriodId, nextStatus, actor = null) {
  const periodId = parsePositiveInt(rawPeriodId);
  const period = periodId ? accountingPeriods.find((p) => p.id === periodId) : null;
  if (!period) return { error: 'Accounting period not found.' };
  const target = nextStatus === 'closed' ? 'closed' : nextStatus === 'open' ? 'open' : '';
  if (!target) return { error: 'Invalid period status.' };
  period.status = target;
  if (target === 'closed') {
    period.closed_at = nowKathmandu();
    period.closed_by = actor?.name || 'System';
  } else {
    period.closed_at = null;
    period.closed_by = null;
  }
  recordAudit(`accounting_period_${target}`, 'accounting_period', period.id, { name: period.name }, actor);
  return { period };
}

// --- 2. POS Returns & Refunds ---

let nextPosReturnId = 1;
export const posReturns = [];

function getReturnedQtyForPosItem(orderId, productId) {
  let qty = 0;
  for (const ret of posReturns) {
    if (ret.order_id !== orderId) continue;
    for (const item of ret.items) {
      if (item.product_id === productId) qty += Number(item.quantity);
    }
  }
  return Number(qty.toFixed(6));
}

export function listPosReturns() {
  return posReturns;
}

export function getReturnablePosOrders() {
  const rows = [];
  for (const order of posOrders.values()) {
    const returnableItems = order.items
      .map((item) => {
        const returned = getReturnedQtyForPosItem(order.id, item.product_id);
        const remaining = Number((Number(item.quantity) - returned).toFixed(6));
        return { ...item, returned_qty: returned, remaining_qty: Math.max(0, remaining) };
      })
      .filter((item) => item.remaining_qty > 0);
    if (returnableItems.length > 0) {
      rows.push({
        id: order.id,
        order_number: order.order_number,
        created_at: order.created_at,
        payment_method: order.payment_method,
        total: order.total,
        items: returnableItems,
      });
    }
  }
  return rows.sort((a, b) => b.id - a.id);
}

export function returnPosSale({ order_id, product_id, quantity, items, refund_method = 'cash', reason = '', actor = null }) {
  const orderId = parsePositiveInt(order_id);
  const order = orderId ? posOrders.get(orderId) : null;
  if (!order) return { error: 'POS sale order not found.' };

  const cleanReason = cleanText(reason, 300);
  if (!cleanReason) return { error: 'Enter a reason for the return.' };
  const method = VALID_TENDER_METHODS.has(refund_method) ? refund_method : 'cash';

  const rawItems = Array.isArray(items) && items.length > 0 ? items : [{ product_id, quantity }];
  const subtotalCents = parseMoneyToCents(order.subtotal, { allowZero: true }) || 0;
  const grandTotalCents = parseMoneyToCents(order.total, { allowZero: true }) || 0;
  const ratio = subtotalCents > 0 ? grandTotalCents / subtotalCents : 1;

  const aggregated = new Map();
  for (const line of rawItems) {
    const pid = parsePositiveInt(line?.product_id);
    const qty = parsePositiveQty(line?.quantity);
    if (!pid || !qty) return { error: 'Enter a valid product and positive return quantity.' };
    aggregated.set(pid, Number(((aggregated.get(pid) || 0) + qty).toFixed(6)));
  }

  const returnItems = [];
  let totalRefundCents = 0;
  for (const [pid, qty] of aggregated.entries()) {
    const soldItem = order.items.find((i) => i.product_id === pid);
    if (!soldItem) return { error: 'Selected product was not part of this POS sale.' };
    const alreadyReturned = getReturnedQtyForPosItem(order.id, pid);
    const maxReturnable = Number((Number(soldItem.quantity) - alreadyReturned).toFixed(6));
    if (qty > maxReturnable + 0.000001) {
      return { error: `Cannot return ${qty} of ${soldItem.name}. Remaining returnable: ${maxReturnable}.` };
    }
    const unitCents = Math.round(Number(soldItem.price) * 100);
    const lineRefundCents = Math.round(unitCents * qty * ratio);
    totalRefundCents += lineRefundCents;
    returnItems.push({
      product_id: pid,
      name: soldItem.name,
      quantity: qty,
      refund_amount: centsToNumber(lineRefundCents),
      refund_cents: lineRefundCents,
    });
  }

  const returnId = nextPosReturnId++;
  const returnNumber = `RET-${String(returnId).padStart(6, '0')}`;

  // Restore inventory with atomic snapshot rollback
  const applied = [];
  let restoredCostCents = 0;
  for (const ri of returnItems) {
    const prod = products.get(ri.product_id);
    const snap = snapshotBalance(1, ri.product_id, 0);
    const mov = recordStockMovement({
      branch_id: 1,
      product_id: ri.product_id,
      variation_id: 0,
      movement_type: 'sale_return',
      quantity: ri.quantity,
      unit_cost: prod ? Number(prod.cost_price || 0).toFixed(2) : '0.00',
      reference_type: 'pos_return',
      reference_id: returnId,
      note: `POS return ${returnNumber} (${order.order_number}): ${cleanReason}`,
      allowInternal: true,
      actor,
    });
    if (mov.error) {
      rollbackMovements(applied);
      return mov;
    }
    applied.push({ snap, movementId: mov.id });
    restoredCostCents += mov.movement.total_cost_cents;
  }

  const returnsAcct = accounts.find((a) => a.account_code === '4100');
  const tenderAccountMap = { cash: '1000', bank_transfer: '1010', card: '1020', other: '1030' };
  const refundAcct = accounts.find((a) => a.account_code === (tenderAccountMap[method] || '1000'));
  const invAcct = accounts.find((a) => a.account_code === '1200');
  const cogsAcct = accounts.find((a) => a.account_code === '5000');

  if (returnsAcct && refundAcct && totalRefundCents > 0) {
    const lines = [
      { account_id: returnsAcct.id, debit_cents: totalRefundCents, credit_cents: 0, memo: `POS Return ${returnNumber}` },
      { account_id: refundAcct.id, debit_cents: 0, credit_cents: totalRefundCents, memo: `Refund (${method}) ${returnNumber}` },
    ];
    if (invAcct && cogsAcct && restoredCostCents > 0) {
      lines.push({ account_id: invAcct.id, debit_cents: restoredCostCents, credit_cents: 0, memo: `Restock ${returnNumber}` });
      lines.push({ account_id: cogsAcct.id, debit_cents: 0, credit_cents: restoredCostCents, memo: `Reverse COGS ${returnNumber}` });
    }
    const jeRes = postJournalEntry({
      entry_date: todayKathmandu(),
      description: `POS Return ${returnNumber} (${order.order_number})`,
      source_type: 'pos_return',
      request_key: `pos-return-${returnId}`,
      lines,
      actor,
    });
    if (jeRes.error) {
      rollbackMovements(applied);
      return { error: `Return cancelled because accounting failed: ${jeRes.error}` };
    }
  }

  // Track cash refund against active register session so drawer balance stays accurate
  if (method === 'cash') {
    const targetSession = getActivePosSession(actor?.id) || registerSessions.find((s) => s.id === order.session_id && s.status === 'open');
    if (targetSession) {
      targetSession.cash_refunds_cents += totalRefundCents;
      targetSession.cash_refunds = centsToNumber(targetSession.cash_refunds_cents);
      targetSession.expected_cash = centsToNumber(
        targetSession.opening_cash_cents + targetSession.cash_sales_cents - targetSession.cash_refunds_cents
      );
    }
  }

  const record = {
    id: returnId,
    return_number: returnNumber,
    order_id: order.id,
    order_number: order.order_number,
    refund_method: method,
    total_refund: centsToNumber(totalRefundCents),
    total_refund_cents: totalRefundCents,
    reason: cleanReason,
    items: returnItems,
    processed_by: actor?.name || 'Staff',
    created_at: nowKathmandu(),
  };
  posReturns.unshift(record);
  recordAudit('pos_sale_returned', 'pos_return', returnId, { return_number: returnNumber, order_number: order.order_number, refund: centsToString(totalRefundCents) }, actor);
  return { posReturn: record };
}

// --- 3. Bank Reconciliation ---

let nextBankLineId = 1;
export const bankStatementLines = [];

export function addBankStatementLine({ statement_date, reference = '', description = '', amount, direction = 'deposit', actor = null }) {
  const cleanDate = statement_date ? cleanText(statement_date, 20) : todayKathmandu();
  if (!isValidCalendarDate(cleanDate)) {
    return { error: 'Enter a valid statement date (YYYY-MM-DD).' };
  }
  const amountCents = parseMoneyToCents(amount, { allowZero: false });
  if (amountCents === null) {
    return { error: 'Enter a valid positive amount.' };
  }
  const dir = direction === 'withdrawal' ? 'withdrawal' : 'deposit';
  const cleanDesc = cleanText(description, 200);
  if (!cleanDesc) return { error: 'Enter a description from your bank statement.' };

  const line = {
    id: nextBankLineId++,
    statement_date: cleanDate,
    reference: cleanText(reference, 80),
    description: cleanDesc,
    direction: dir,
    amount_cents: amountCents,
    amount: centsToNumber(amountCents),
    signed_cents: dir === 'deposit' ? amountCents : -amountCents,
    matched_journal_id: null,
    matched_entry_number: null,
    reconciled_at: null,
    reconciled_by: null,
    created_at: nowKathmandu(),
  };
  bankStatementLines.unshift(line);
  recordAudit('bank_statement_line_added', 'bank_statement_line', line.id, { direction: dir, amount: centsToString(amountCents) }, actor);
  return { line };
}

export function reconcileBankLine({ line_id, journal_entry_id, actor = null }) {
  const lineId = parsePositiveInt(line_id);
  const jeId = parsePositiveInt(journal_entry_id);
  const line = lineId ? bankStatementLines.find((l) => l.id === lineId) : null;
  if (!line) return { error: 'Bank statement line not found.' };
  if (line.matched_journal_id) return { error: 'This statement line is already reconciled.' };

  const je = jeId ? journalEntries.find((j) => j.id === jeId && j.status === 'posted') : null;
  if (!je) return { error: 'Select a valid posted journal entry.' };

  const hasBankLine = je.lines.some((l) => l.account_code === '1010');
  if (!hasBankLine) {
    return { error: 'Selected journal entry does not affect Bank Account (1010).' };
  }
  const alreadyUsed = bankStatementLines.find((l) => l.matched_journal_id === je.id);
  if (alreadyUsed) {
    return { error: `Journal entry ${je.entry_number} is already matched to statement line #${alreadyUsed.id}.` };
  }

  line.matched_journal_id = je.id;
  line.matched_entry_number = je.entry_number;
  line.reconciled_at = nowKathmandu();
  line.reconciled_by = actor?.name || 'Accountant';
  recordAudit('bank_line_reconciled', 'bank_statement_line', line.id, { entry_number: je.entry_number }, actor);
  return { line };
}

export function unreconcileBankLine(rawLineId, actor = null) {
  const lineId = parsePositiveInt(rawLineId);
  const line = lineId ? bankStatementLines.find((l) => l.id === lineId) : null;
  if (!line) return { error: 'Bank statement line not found.' };
  if (!line.matched_journal_id) return { error: 'Line is not currently reconciled.' };
  const prevEntry = line.matched_entry_number;
  line.matched_journal_id = null;
  line.matched_entry_number = null;
  line.reconciled_at = null;
  line.reconciled_by = null;
  recordAudit('bank_line_unreconciled', 'bank_statement_line', line.id, { previous_entry: prevEntry }, actor);
  return { line };
}

export function getBankReconciliationSummary() {
  let glBalanceCents = 0;
  const bankJournalEntries = [];
  for (const je of journalEntries) {
    if (je.status !== 'posted') continue;
    let delta = 0;
    for (const l of je.lines) {
      if (l.account_code === '1010') {
        const d = l.debit_cents !== undefined ? l.debit_cents : Math.round(Number(l.debit) * 100);
        const c = l.credit_cents !== undefined ? l.credit_cents : Math.round(Number(l.credit) * 100);
        delta += d - c;
      }
    }
    if (delta !== 0 || je.lines.some((l) => l.account_code === '1010')) {
      glBalanceCents += delta;
      bankJournalEntries.push({
        id: je.id,
        entry_number: je.entry_number,
        entry_date: je.entry_date,
        description: je.description,
        bank_delta_cents: delta,
        bank_delta: centsToNumber(delta),
        matched: bankStatementLines.some((s) => s.matched_journal_id === je.id),
      });
    }
  }

  let statementNetCents = 0;
  let matchedCount = 0;
  let unmatchedCount = 0;
  for (const line of bankStatementLines) {
    statementNetCents += line.signed_cents;
    if (line.matched_journal_id) matchedCount += 1;
    else unmatchedCount += 1;
  }

  return {
    gl_balance: centsToNumber(glBalanceCents),
    statement_net: centsToNumber(statementNetCents),
    difference: centsToNumber(glBalanceCents - statementNetCents),
    matched_count: matchedCount,
    unmatched_count: unmatchedCount,
    lines: bankStatementLines,
    bank_entries: bankJournalEntries,
  };
}

// --- 4. Purchase Returns ---

let nextPurchaseReturnId = 1;
export const purchaseReturns = [];

function getReturnedQtyForPoItem(poId, productId) {
  let qty = 0;
  for (const ret of purchaseReturns) {
    if (ret.purchase_order_id !== poId) continue;
    for (const item of ret.items) {
      if (item.product_id === productId) qty += Number(item.quantity);
    }
  }
  return Number(qty.toFixed(6));
}

export function listPurchaseReturns() {
  return purchaseReturns;
}

export function getReturnablePurchaseOrders() {
  const rows = [];
  for (const po of purchaseOrders) {
    if (po.status !== 'received') continue;
    const items = po.items
      .map((item) => {
        const returned = getReturnedQtyForPoItem(po.id, item.product_id);
        const remaining = Number((Number(item.quantity) - returned).toFixed(6));
        return { ...item, returned_qty: returned, remaining_qty: Math.max(0, remaining) };
      })
      .filter((item) => item.remaining_qty > 0);
    if (items.length > 0) {
      rows.push({
        id: po.id,
        order_number: po.order_number,
        supplier_id: po.supplier_id,
        supplier_name: po.supplier_name,
        received_date: po.received_date || po.order_date,
        items,
      });
    }
  }
  return rows;
}

export function createPurchaseReturn({ purchase_order_id, product_id, quantity, items, return_date = '', reason = '', actor = null }) {
  const poId = parsePositiveInt(purchase_order_id);
  const po = poId ? purchaseOrders.find((p) => p.id === poId) : null;
  if (!po) return { error: 'Purchase order not found.' };
  if (po.status !== 'received') return { error: 'Only received purchase orders can be returned to suppliers.' };

  const cleanDate = return_date ? cleanText(return_date, 20) : todayKathmandu();
  if (!isValidCalendarDate(cleanDate)) return { error: 'Enter a valid return date (YYYY-MM-DD).' };
  const cleanReason = cleanText(reason, 300);
  if (!cleanReason) return { error: 'Enter a reason for returning stock to the supplier.' };

  const rawItems = Array.isArray(items) && items.length > 0 ? items : [{ product_id, quantity }];
  const aggregated = new Map();
  for (const line of rawItems) {
    const pid = parsePositiveInt(line?.product_id);
    const qty = parsePositiveQty(line?.quantity);
    if (!pid || !qty) return { error: 'Enter a valid product and positive return quantity.' };
    aggregated.set(pid, Number(((aggregated.get(pid) || 0) + qty).toFixed(6)));
  }

  const returnItems = [];
  let totalReturnCents = 0;
  for (const [pid, qty] of aggregated.entries()) {
    const poItem = po.items.find((i) => i.product_id === pid);
    if (!poItem) return { error: 'Selected product was not part of this purchase order.' };
    const returned = getReturnedQtyForPoItem(po.id, pid);
    const maxReturnable = Number((Number(poItem.quantity) - returned).toFixed(6));
    if (qty > maxReturnable + 0.000001) {
      return { error: `Cannot return ${qty} of ${poItem.product_name}. Remaining returnable: ${maxReturnable}.` };
    }
    const costCents = Math.round(Number(poItem.unit_cost) * 100);
    const lineCents = Math.round(costCents * qty);
    totalReturnCents += lineCents;
    returnItems.push({
      product_id: pid,
      product_name: poItem.product_name,
      quantity: qty,
      unit_cost: centsToNumber(costCents),
      line_total: centsToNumber(lineCents),
      line_cents: lineCents,
    });
  }

  const returnId = nextPurchaseReturnId++;
  const returnNumber = `PR-${String(returnId).padStart(6, '0')}`;

  // Deduct stock atomically
  const applied = [];
  for (const ri of returnItems) {
    const snap = snapshotBalance(1, ri.product_id, 0);
    const mov = recordStockMovement({
      branch_id: 1,
      product_id: ri.product_id,
      variation_id: 0,
      movement_type: 'purchase_return',
      quantity: ri.quantity,
      unit_cost: ri.unit_cost.toFixed(2),
      reference_type: 'purchase_return',
      reference_id: returnId,
      note: `Purchase return ${returnNumber} (${po.order_number}): ${cleanReason}`,
      allowInternal: true,
      actor,
    });
    if (mov.error) {
      rollbackMovements(applied);
      return mov;
    }
    applied.push({ snap, movementId: mov.id });
  }

  const apAcct = accounts.find((a) => a.account_code === '2000');
  const invAcct = accounts.find((a) => a.account_code === '1200');
  if (apAcct && invAcct && totalReturnCents > 0) {
    const jeRes = postJournalEntry({
      entry_date: cleanDate,
      description: `Purchase Return ${returnNumber} (${po.order_number} — ${po.supplier_name})`,
      source_type: 'purchase_return',
      request_key: `purchase-return-${returnId}`,
      lines: [
        { account_id: apAcct.id, debit_cents: totalReturnCents, credit_cents: 0, memo: `Debit note ${po.supplier_name}` },
        { account_id: invAcct.id, debit_cents: 0, credit_cents: totalReturnCents, memo: `Returned stock ${returnNumber}` },
      ],
      actor,
    });
    if (jeRes.error) {
      rollbackMovements(applied);
      return { error: `Purchase return cancelled because accounting failed: ${jeRes.error}` };
    }
  }

  const record = {
    id: returnId,
    return_number: returnNumber,
    purchase_order_id: po.id,
    order_number: po.order_number,
    supplier_id: po.supplier_id,
    supplier_name: po.supplier_name,
    return_date: cleanDate,
    reason: cleanReason,
    total_amount: centsToNumber(totalReturnCents),
    total_cents: totalReturnCents,
    items: returnItems,
    created_at: nowKathmandu(),
  };
  purchaseReturns.unshift(record);
  recordAudit('purchase_return_created', 'purchase_return', returnId, { return_number: returnNumber, total: centsToString(totalReturnCents) }, actor);
  return { purchaseReturn: record };
}

// --- 5. Supplier Finance / Payments ---

let nextSupplierPaymentId = 1;
export const supplierPayments = [];

export function listSupplierPayments() {
  return supplierPayments;
}

export function getSupplierPayableSummary() {
  return suppliers.map((s) => {
    let billedCents = 0;
    for (const po of purchaseOrders) {
      if (po.supplier_id === s.id && po.status === 'received') {
        billedCents += po.subtotal_cents !== undefined ? po.subtotal_cents : Math.round(Number(po.subtotal) * 100);
      }
    }
    let returnedCents = 0;
    for (const pr of purchaseReturns) {
      if (pr.supplier_id === s.id) {
        returnedCents += pr.total_cents !== undefined ? pr.total_cents : Math.round(Number(pr.total_amount) * 100);
      }
    }
    let paidCents = 0;
    for (const pay of supplierPayments) {
      if (pay.supplier_id === s.id) {
        paidCents += pay.amount_cents;
      }
    }
    const owedCents = Math.max(0, billedCents - returnedCents - paidCents);
    return {
      supplier_id: s.id,
      supplier_name: s.name,
      contact_person: s.contact_person,
      phone: s.phone,
      billed: centsToNumber(billedCents),
      returned: centsToNumber(returnedCents),
      paid: centsToNumber(paidCents),
      owed: centsToNumber(owedCents),
      owed_cents: owedCents,
    };
  });
}

export function recordSupplierPayment({ supplier_id, payment_date = '', payment_method = 'bank_transfer', amount, reference = '', note = '', actor = null }) {
  const supplierId = parsePositiveInt(supplier_id);
  const summary = getSupplierPayableSummary().find((row) => row.supplier_id === supplierId);
  if (!summary) return { error: 'Select a valid supplier.' };

  const cleanDate = payment_date ? cleanText(payment_date, 20) : todayKathmandu();
  if (!isValidCalendarDate(cleanDate)) return { error: 'Enter a valid payment date (YYYY-MM-DD).' };

  const amountCents = parseMoneyToCents(amount, { allowZero: false });
  if (amountCents === null) return { error: 'Enter a valid positive payment amount.' };
  if (amountCents > summary.owed_cents) {
    return { error: `Amount exceeds balance owed (${centsToString(summary.owed_cents)}) for ${summary.supplier_name}.` };
  }

  const method = payment_method === 'cash' ? 'cash' : 'bank_transfer';
  const apAcct = accounts.find((a) => a.account_code === '2000');
  const payAcct = accounts.find((a) => a.account_code === (method === 'cash' ? '1000' : '1010'));
  const paymentId = nextSupplierPaymentId++;
  const paymentNumber = `SPY-${String(paymentId).padStart(6, '0')}`;

  if (apAcct && payAcct) {
    const jeRes = postJournalEntry({
      entry_date: cleanDate,
      description: `Supplier Payment ${paymentNumber} (${summary.supplier_name})`,
      source_type: 'supplier_payment',
      request_key: `supplier-pay-${paymentId}`,
      lines: [
        { account_id: apAcct.id, debit_cents: amountCents, credit_cents: 0, memo: `Paid ${summary.supplier_name}` },
        { account_id: payAcct.id, debit_cents: 0, credit_cents: amountCents, memo: `Payment ${method}` },
      ],
      actor,
    });
    if (jeRes.error) return jeRes;
  }

  const payment = {
    id: paymentId,
    payment_number: paymentNumber,
    supplier_id: summary.supplier_id,
    supplier_name: summary.supplier_name,
    payment_date: cleanDate,
    payment_method: method,
    amount_cents: amountCents,
    amount: centsToNumber(amountCents),
    reference: cleanText(reference, 80),
    note: cleanText(note, 250),
    recorded_by: actor?.name || 'Staff',
    created_at: nowKathmandu(),
  };
  supplierPayments.unshift(payment);
  recordAudit('supplier_payment_recorded', 'supplier_payment', paymentId, { payment_number: paymentNumber, amount: centsToString(amountCents) }, actor);
  return { payment };
}

// --- 6. Shipping Zones & Delivery Tracking ---

let nextShippingZoneId = 4;
export const shippingZones = [
  { id: 1, name: 'Kathmandu Valley', fee: 100.0, fee_cents: 10000, estimated_days: 'Same day / 1 day', is_active: 1 },
  { id: 2, name: 'Pokhara & Major Cities', fee: 180.0, fee_cents: 18000, estimated_days: '2–3 days', is_active: 1 },
  { id: 3, name: 'Nationwide Courier', fee: 250.0, fee_cents: 25000, estimated_days: '3–5 days', is_active: 1 },
];

export const SHIPPING_STATUSES = ['pending', 'packed', 'in_transit', 'delivered', 'failed'];

export function listShippingZones() {
  return shippingZones;
}

export function saveShippingZone({ name, fee, estimated_days = '', is_active = 1, actor = null }) {
  const cleanName = cleanText(name, 100);
  if (!cleanName) return { error: 'Enter a delivery zone name.' };
  const feeCents = parseMoneyToCents(fee, { allowZero: true });
  if (feeCents === null) return { error: 'Enter a valid non-negative delivery fee.' };
  const zone = {
    id: nextShippingZoneId++,
    name: cleanName,
    fee: centsToNumber(feeCents),
    fee_cents: feeCents,
    estimated_days: cleanText(estimated_days, 60) || '1–3 days',
    is_active: is_active ? 1 : 0,
  };
  shippingZones.push(zone);
  recordAudit('shipping_zone_created', 'shipping_zone', zone.id, { name: cleanName, fee: centsToString(feeCents) }, actor);
  return { zone };
}

export function listShipments() {
  return Array.from(onlineOrders.values())
    .filter((o) => o.status !== 'cancelled')
    .sort((a, b) => b.id - a.id)
    .map((o) => ({
      order_id: o.id,
      order_number: o.order_number,
      customer_name: o.customer_name,
      phone: o.phone || '',
      address: o.address || '',
      order_status: o.status,
      total: o.total,
      zone_id: o.shipping_zone_id || null,
      zone_name: o.shipping_zone_name || '',
      shipping_fee: o.shipping_fee || 0,
      courier_name: o.courier_name || '',
      tracking_number: o.tracking_number || '',
      shipping_status: o.shipping_status || 'pending',
      created_at: o.created_at,
    }));
}

export function assignOrderShipping({ order_id, zone_id, courier_name = '', tracking_number = '', shipping_status = 'packed', actor = null }) {
  const orderId = parsePositiveInt(order_id);
  const order = orderId ? onlineOrders.get(orderId) : null;
  if (!order) return { error: 'Online order not found.' };
  if (order.status === 'cancelled') return { error: 'Cannot assign shipping to a cancelled order.' };

  const zoneId = parsePositiveInt(zone_id);
  const zone = zoneId ? shippingZones.find((z) => z.id === zoneId) : null;
  const cleanStatus = SHIPPING_STATUSES.includes(shipping_status) ? shipping_status : 'packed';

  order.shipping_zone_id = zone ? zone.id : null;
  order.shipping_zone_name = zone ? zone.name : '';
  order.shipping_fee = zone ? zone.fee : 0;
  order.courier_name = cleanText(courier_name, 100);
  order.tracking_number = cleanText(tracking_number, 80);
  order.shipping_status = cleanStatus;
  if (cleanStatus === 'in_transit' && ['pending', 'confirmed', 'packed'].includes(order.status)) {
    order.status = 'shipped';
  } else if (cleanStatus === 'delivered') {
    order.status = 'delivered';
  }
  recordAudit(
    'order_shipping_updated',
    'online_order',
    order.id,
    { order_number: order.order_number, courier: order.courier_name, tracking: order.tracking_number, status: cleanStatus },
    actor
  );
  return { order };
}

