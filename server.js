import crypto from 'node:crypto';
import express from 'express';
import rateLimit from 'express-rate-limit';
import helmet from 'helmet';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import {
  ROLE_DEFINITIONS,
  authenticateUser,
  bootstrapOwner,
  createSession,
  createStaffUser,
  destroySession,
  listStaffUsers,
  needsOwnerBootstrap,
  toggleStaffUserActive,
  userHasCap,
} from './src/auth.js';
import { SUPPORTED_LANGS, normalizeLang } from './src/i18n.js';
import {
  AUTH_COOKIE,
  LANG_COOKIE,
  attachSessionAndLocals,
  csrfProtect,
  requireCap,
} from './src/middleware.js';
import {
  HERO_IMAGE_URL,
  ONLINE_ORDER_STATUSES,
  SHIPPING_STATUSES,
  accounts,
  addBankStatementLine,
  addToCart,
  assignOrderShipping,
  auditLogs,
  branches,
  brands,
  categories,
  checkoutCart,
  closePosSession,
  createPurchaseOrder,
  createPurchaseReturn,
  customers,
  findProductByCode,
  getActivePosSession,
  getBankReconciliationSummary,
  getCartView,
  getDashboardSummary,
  getLowStockItems,
  getReturnablePosOrders,
  getReturnablePurchaseOrders,
  getStockBalance,
  getStockOnHandReport,
  getStockValuation,
  getSupplierPayableSummary,
  getTrialBalance,
  journalEntries,
  listAccountingPeriods,
  listParkedPosSales,
  listPosReturns,
  listPurchaseReturns,
  listShipments,
  listShippingZones,
  listSupplierPayments,
  listUnifiedOrders,
  markPurchaseOrderOrdered,
  openPosSession,
  parkPosSale,
  posCheckout,
  posOrders,
  postJournalEntry,
  products,
  purchaseOrders,
  receivePurchaseOrder,
  reconcileBankLine,
  recordAudit,
  recordStockMovement,
  recordSupplierPayment,
  registerSessions,
  removeFromCart,
  resumeParkedPosSale,
  returnPosSale,
  reverseStockMovement,
  saveAccountingPeriod,
  saveCustomer,
  saveProduct,
  saveShippingZone,
  saveSupplier,
  stockMovements,
  storeConfig,
  suppliers,
  toggleAccountingPeriodStatus,
  unreconcileBankLine,
  updateOnlineOrderStatus,
} from './src/store.js';
import {
  clearAppCookie,
  escapeCsvCell,
  nowKathmandu,
  parsePositiveInt,
  safeRedirectPath,
  setAppCookie,
  todayKathmandu,
} from './src/utils.js';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);

const app = express();
const PORT = Number(process.env.PORT || 3000);

app.set('trust proxy', 1);
app.disable('x-powered-by');
app.set('view engine', 'ejs');
app.set('views', path.join(__dirname, 'views'));

// Security headers (CSP and frameguard disabled for inline EJS scripts/styles and preview iframe)
app.use(
  helmet({
    contentSecurityPolicy: false,
    frameguard: false,
    crossOriginEmbedderPolicy: false,
  })
);

// Static assets (unified stylesheet and generated product imagery)
app.use('/public', express.static(path.join(__dirname, 'public'), { maxAge: '1h' }));
app.use('/src/assets/images', express.static(path.join(__dirname, 'src/assets/images'), { maxAge: '7d' }));

// Strict body size limits
app.use(express.urlencoded({ extended: true, limit: '100kb' }));
app.use(express.json({ limit: '100kb' }));

// Rate limiters
const authLimiter = rateLimit({
  windowMs: 15 * 60 * 1000,
  limit: 20,
  standardHeaders: 'draft-7',
  legacyHeaders: false,
  handler: (req, res) => {
    res.status(429).render('error', {
      title: 'Too many attempts',
      statusCode: 429,
      message: 'Too many sign-in or setup attempts. Please wait 15 minutes and try again.',
    });
  },
});

const apiLimiter = rateLimit({
  windowMs: 60 * 1000,
  limit: 120,
  standardHeaders: 'draft-7',
  legacyHeaders: false,
  handler: (req, res) => {
    if (req.path.startsWith('/api/')) {
      return res.status(429).json({
        success: false,
        data: { message: 'Too many requests. Please slow down and try again.' },
      });
    }
    return res.status(429).render('error', {
      title: 'Too many requests',
      statusCode: 429,
      message: 'Too many requests in a short time. Please wait a moment and try again.',
    });
  },
});

// Session, per-visitor cart cookie, language preference, template locals, and CSRF protection
app.use(attachSessionAndLocals);
app.use(csrfProtect);

// Language switcher (Nepali default, English optional)
app.get('/lang/:code', (req, res) => {
  const raw = String(req.params.code || '').toLowerCase();
  const chosen = SUPPORTED_LANGS.includes(raw) ? normalizeLang(raw) : 'ne';
  setAppCookie(res, LANG_COOKIE, chosen, { maxAgeSeconds: 60 * 60 * 24 * 365 });
  const nextUrl = safeRedirectPath(req.query.next, '/');
  return res.redirect(nextUrl);
});

// ==========================================
// 1. AUTHENTICATION & FIRST-RUN SETUP
// ==========================================

app.get('/login', (req, res) => {
  const next = safeRedirectPath(req.query.next, '/admin');
  if (req.user) {
    return res.redirect(userHasCap(req.user, 'view_dashboard') ? next : '/pos');
  }
  res.render('login', {
    title: needsOwnerBootstrap() ? 'Owner Setup — Gshoping' : 'Sign In — Gshoping',
    needsBootstrap: needsOwnerBootstrap(),
    next,
    errorMsg: String(req.query.error || ''),
    email: '',
  });
});

app.post('/bootstrap', authLimiter, (req, res) => {
  const next = safeRedirectPath(req.body.next, '/admin');
  if (!needsOwnerBootstrap()) {
    return res.status(403).render('login', {
      title: 'Sign In — Gshoping',
      needsBootstrap: false,
      next,
      errorMsg: 'Owner account is already configured. Please sign in.',
      email: '',
    });
  }
  const result = bootstrapOwner({
    name: req.body.name,
    email: req.body.email,
    password: req.body.password,
  });
  if (result.error) {
    return res.status(400).render('login', {
      title: 'Owner Setup — Gshoping',
      needsBootstrap: true,
      next,
      errorMsg: result.error,
      email: String(req.body.email || ''),
    });
  }
  const { token } = createSession(result.user);
  setAppCookie(res, AUTH_COOKIE, token, { maxAgeSeconds: 60 * 60 * 8 });
  recordAudit('owner_account_initialized', 'user', result.user.id, { email: result.user.email }, result.user);
  return res.redirect(next);
});

app.post('/login', authLimiter, (req, res) => {
  const next = safeRedirectPath(req.body.next, '/admin');
  const result = authenticateUser({
    email: req.body.email,
    password: req.body.password,
    ip: req.ip,
  });
  if (result.error) {
    return res.status(result.status || 401).render('login', {
      title: needsOwnerBootstrap() ? 'Owner Setup — Gshoping' : 'Sign In — Gshoping',
      needsBootstrap: needsOwnerBootstrap(),
      next,
      errorMsg: result.error,
      email: String(req.body.email || ''),
    });
  }
  const { token } = createSession(result.user);
  setAppCookie(res, AUTH_COOKIE, token, { maxAgeSeconds: 60 * 60 * 8 });
  recordAudit('user_signed_in', 'user', result.user.id, { email: result.user.email }, result.user);
  const fallback = userHasCap(result.user, 'view_dashboard')
    ? '/admin'
    : userHasCap(result.user, 'use_pos')
      ? '/pos'
      : userHasCap(result.user, 'manage_inventory')
        ? '/inventory'
        : userHasCap(result.user, 'manage_accounting')
          ? '/accounting'
          : '/';
  const destination = req.body.next ? safeRedirectPath(req.body.next, fallback) : fallback;
  return res.redirect(destination);
});

app.post('/logout', (req, res) => {
  if (req.user) {
    recordAudit('user_signed_out', 'user', req.user.id, {}, req.user);
  }
  destroySession(req.sessionToken);
  clearAppCookie(res, AUTH_COOKIE);
  res.redirect('/');
});

// ==========================================
// 2. PUBLIC STOREFRONT (Per-Visitor Cart)
// ==========================================

app.get('/', (req, res) => {
  const search = String(req.query.gshoping_search || '').trim().slice(0, 120);
  const categoryId = parsePositiveInt(req.query.gshoping_category) || 0;
  const brandId = parsePositiveInt(req.query.gshoping_brand) || 0;
  const sort = ['newest', 'price_low', 'price_high', 'name'].includes(req.query.gshoping_sort)
    ? req.query.gshoping_sort
    : 'newest';
  const requestedPage = parsePositiveInt(req.query.gshoping_page) || 1;
  const limit = 12;

  let list = Array.from(products.values())
    .filter((p) => p.is_active !== 0)
    .map((p) => ({
      ...p,
      stock: getStockBalance(1, p.id, p.variation_id),
      category: categories.find((c) => c.id === p.category_id)?.name || '',
      brand: brands.find((b) => b.id === p.brand_id)?.name || '',
    }));

  if (search) {
    const q = search.toLowerCase();
    list = list.filter(
      (p) =>
        p.name.toLowerCase().includes(q) ||
        p.sku.toLowerCase().includes(q) ||
        p.barcode.toLowerCase().includes(q)
    );
  }
  if (categoryId) list = list.filter((p) => p.category_id === categoryId);
  if (brandId) list = list.filter((p) => p.brand_id === brandId);

  if (sort === 'price_low') list.sort((a, b) => a.price - b.price);
  else if (sort === 'price_high') list.sort((a, b) => b.price - a.price);
  else if (sort === 'name') list.sort((a, b) => a.name.localeCompare(b.name));
  else list.sort((a, b) => b.created_at.localeCompare(a.created_at));

  const totalPages = Math.max(1, Math.ceil(list.length / limit));
  const page = Math.min(requestedPage, totalPages);
  const pagedProducts = list.slice((page - 1) * limit, page * limit);
  const activeCategory = categories.find((c) => c.id === categoryId) || null;
  const activeBrand = brands.find((b) => b.id === brandId) || null;

  res.render('storefront', {
    title: storeConfig.shopName,
    heroImageUrl: HERO_IMAGE_URL,
    products: pagedProducts,
    categories,
    brands,
    search,
    categoryId,
    brandId,
    sort,
    page,
    totalPages,
    activeCategory,
    activeBrand,
  });
});

app.get('/product/:id', (req, res) => {
  const id = parsePositiveInt(req.params.id);
  const product = id ? products.get(id) : null;
  if (!product || product.is_active === 0) {
    return res.status(404).render('error', {
      title: 'Product not found',
      statusCode: 404,
      message: 'The requested product could not be found.',
    });
  }
  const stock = getStockBalance(1, product.id, product.variation_id);
  const category = categories.find((c) => c.id === product.category_id)?.name || '';
  const brand = brands.find((b) => b.id === product.brand_id)?.name || '';
  res.render('product', {
    title: `${product.name} — ${storeConfig.shopName}`,
    product,
    stock,
    category,
    brand,
    added: req.query.added === '1',
    error: String(req.query.error || ''),
  });
});

app.post('/cart/add', (req, res) => {
  const result = addToCart(req.cartId, req.body.product_id, req.body.quantity);
  if (result.error) {
    const pid = parsePositiveInt(req.body.product_id);
    if (pid && products.has(pid)) {
      return res.redirect(`/product/${pid}?error=${encodeURIComponent(result.error)}`);
    }
    return res.redirect(`/cart?error=${encodeURIComponent(result.error)}`);
  }
  if (req.body.redirect === 'cart') return res.redirect('/cart');
  res.redirect(`/product/${result.productId}?added=1`);
});

app.get('/cart', (req, res) => {
  const cartView = getCartView(req.cartId);
  res.render('cart', {
    title: `Cart — ${storeConfig.shopName}`,
    items: cartView.items,
    total: cartView.total,
    message: String(req.query.message || ''),
    error: String(req.query.error || ''),
  });
});

app.post('/cart/remove', (req, res) => {
  removeFromCart(req.cartId, req.body.product_id);
  res.redirect('/cart');
});

app.post('/cart/checkout', apiLimiter, (req, res) => {
  const result = checkoutCart(req.cartId, req.body.customer_name, {
    phone: req.body.phone,
    address: req.body.address,
    payment_method: req.body.payment_method,
  });
  if (result.error) {
    return res.redirect('/cart?error=' + encodeURIComponent(result.error));
  }
  const { order } = result;
  res.redirect(
    '/cart?message=' +
      encodeURIComponent(
        `Order ${order.order_number} confirmed (${order.currency} ${order.total}). We will prepare it from Main Store.`
      )
  );
});

// ==========================================
// 3. ADMIN DASHBOARD, PRODUCTS, ORDERS, CUSTOMERS, USERS, READINESS & AUDIT
// ==========================================

app.get('/admin', requireCap('view_dashboard'), (req, res) => {
  res.render('admin-dashboard', {
    title: 'Overview',
    summary: getDashboardSummary(),
    activeSession: getActivePosSession(req.user.id),
  });
});

app.get('/admin/products', requireCap('manage_inventory'), (req, res) => {
  const editId = parsePositiveInt(req.query.edit_product) || 0;
  const editProduct = editId ? products.get(editId) || {} : {};
  const list = Array.from(products.values())
    .sort((a, b) => b.id - a.id)
    .map((p) => ({
      ...p,
      stock: getStockBalance(1, p.id, p.variation_id),
      category: categories.find((c) => c.id === p.category_id)?.name || '',
      brand: brands.find((b) => b.id === p.brand_id)?.name || '',
    }));
  res.render('products', {
    title: 'Products',
    products: list,
    categories,
    brands,
    product: editProduct,
    editId,
    result: String(req.query.result || ''),
    errorMsg: String(req.query.error || ''),
  });
});

app.post('/api/products', apiLimiter, requireCap('manage_inventory'), (req, res) => {
  const productId = parsePositiveInt(req.body.product_id) || 0;
  const result = saveProduct(req.body, productId, req.user);
  if (result.error) {
    const qs = productId ? `&edit_product=${productId}` : '';
    return res.redirect(`/admin/products?result=error${qs}&error=${encodeURIComponent(result.error)}`);
  }
  res.redirect('/admin/products?result=saved');
});

app.get('/admin/orders', requireCap('manage_orders'), (req, res) => {
  res.render('orders', {
    title: 'Orders',
    orders: listUnifiedOrders(),
    statuses: ONLINE_ORDER_STATUSES,
    result: String(req.query.result || ''),
    errorMsg: String(req.query.error || ''),
  });
});

app.post('/api/orders/:id/status', apiLimiter, requireCap('manage_orders'), (req, res) => {
  const result = updateOnlineOrderStatus(req.params.id, req.body.status, req.user);
  if (result.error) {
    return res.redirect(`/admin/orders?result=error&error=${encodeURIComponent(result.error)}`);
  }
  res.redirect('/admin/orders?result=updated');
});

app.get('/customers', requireCap('view_dashboard'), (req, res) => {
  res.render('customers', {
    title: 'Customers',
    customers,
    result: String(req.query.result || ''),
    errorMsg: String(req.query.error || ''),
  });
});

app.post('/api/customers', apiLimiter, requireCap('view_dashboard'), (req, res) => {
  const result = saveCustomer(req.body, req.user);
  if (result.error) {
    return res.redirect(`/customers?result=error&error=${encodeURIComponent(result.error)}`);
  }
  res.redirect('/customers?result=saved');
});

app.get('/receiving', requireCap('manage_purchases'), (req, res) => {
  res.render('receiving', {
    title: 'Receive Stock',
    branches: branches.filter((b) => b.is_active === 1),
    orderedOrders: purchaseOrders.filter((po) => po.status === 'ordered'),
    receivedOrders: purchaseOrders.filter((po) => po.status === 'received'),
    today: todayKathmandu(),
    result: String(req.query.result || ''),
    errorMsg: String(req.query.error || ''),
  });
});

app.post('/api/receiving', apiLimiter, requireCap('manage_purchases'), (req, res) => {
  const result = receivePurchaseOrder({
    order_id: req.body.order_id,
    branch_id: req.body.branch_id,
    received_date: req.body.received_date,
    note: req.body.note,
    actor: req.user,
  });
  if (result.error) {
    return res.redirect(`/receiving?result=error&error=${encodeURIComponent(result.error)}`);
  }
  res.redirect('/receiving?result=received');
});

app.get('/admin/users', requireCap('manage_users'), (req, res) => {
  res.render('users', {
    title: 'Staff Accounts — Gshoping',
    staffUsers: listStaffUsers(),
    roles: ROLE_DEFINITIONS,
    result: String(req.query.result || ''),
    errorMsg: String(req.query.error || ''),
  });
});

app.post('/api/users', apiLimiter, requireCap('manage_users'), (req, res) => {
  const result = createStaffUser({
    name: req.body.name,
    email: req.body.email,
    role: req.body.role,
    password: req.body.password,
  });
  if (result.error) {
    return res.redirect(`/admin/users?result=error&error=${encodeURIComponent(result.error)}`);
  }
  recordAudit(
    'staff_user_created',
    'user',
    result.user.id,
    { email: result.user.email, role: result.user.role },
    req.user
  );
  res.redirect('/admin/users?result=created');
});

app.post('/api/users/:id/toggle', apiLimiter, requireCap('manage_users'), (req, res) => {
  const result = toggleStaffUserActive(req.params.id, req.user.id);
  if (result.error) {
    return res.redirect(`/admin/users?result=error&error=${encodeURIComponent(result.error)}`);
  }
  recordAudit(
    result.user.is_active ? 'staff_user_activated' : 'staff_user_deactivated',
    'user',
    result.user.id,
    { email: result.user.email },
    req.user
  );
  res.redirect('/admin/users?result=updated');
});

app.get('/admin/readiness', requireCap('manage_settings'), (req, res) => {
  const checks = [
    { status: 'good', label: 'Core Ledger & Runtime', detail: 'Gshoping Node.js/Express runtime is active and owns the operational ledger.' },
    { status: 'good', label: 'Access Control & CSRF', detail: 'Role-based staff authentication, per-visitor carts, security headers, and form CSRF checks are enabled.' },
    { status: 'good', label: 'Store currency', detail: `Current currency: ${storeConfig.currency}. Nepal shops commonly use NPR; verify this with the store owner.` },
    { status: 'good', label: 'Store base country', detail: `Current base country: ${storeConfig.country}. Confirm the legal business address and tax jurisdiction.` },
    { status: 'good', label: 'Timezone', detail: `Current timezone: ${storeConfig.timezone}. All ledger, POS, and audit timestamps use Nepal time.` },
    { status: 'warning', label: 'Online payment methods', detail: 'No external payment gateway is connected. Configure a provider only after verifying availability and fees in Nepal.' },
    { status: 'warning', label: 'Tax configuration', detail: 'Confirm the correct tax treatment with a Nepal tax professional before enabling statutory tax invoices (IRD/CBMS).' },
    { status: 'warning', label: 'Data persistence', detail: 'Running with in-memory store for preview. Connect a persistent database before production deployment.' },
  ];
  res.render('readiness', { title: 'Store readiness', checks });
});

app.get('/admin/audit', requireCap('manage_settings'), (req, res) => {
  res.render('audit', {
    title: 'Audit log',
    logs: auditLogs.slice(0, 100),
  });
});

// ==========================================
// 4. POINT OF SALE (POS)
// ==========================================

app.get('/pos', requireCap('use_pos'), (req, res) => {
  res.render('pos', {
    title: 'Point of Sale',
    activeSession: getActivePosSession(req.user.id),
    canDiscount: userHasCap(req.user, 'apply_pos_discount'),
    sampleProducts: Array.from(products.values()).map((p) => ({
      ...p,
      stock: getStockBalance(1, p.id, p.variation_id),
    })),
  });
});

app.get('/pos/receipt/:orderId', requireCap('use_pos'), (req, res) => {
  const orderId = parsePositiveInt(req.params.orderId);
  const order = orderId ? posOrders.get(orderId) : null;
  if (!order) {
    return res.status(404).render('error', {
      title: 'Receipt not found',
      statusCode: 404,
      message: 'The requested POS receipt could not be found.',
    });
  }
  if (!userHasCap(req.user, 'view_dashboard')) {
    const sess = registerSessions.find((s) => s.id === order.session_id);
    if (!sess || sess.user_id !== req.user.id) {
      return res.status(403).render('error', {
        title: 'Access denied',
        statusCode: 403,
        message: 'Cashiers can only view receipts from their own register session.',
      });
    }
  }
  res.render('pos-receipt', { title: `Receipt ${order.order_number}`, order });
});

app.post('/api/pos', apiLimiter, requireCap('use_pos'), (req, res) => {
  const action = String(req.body.action || '');
  const canDiscount = userHasCap(req.user, 'apply_pos_discount');

  if (action === 'gshoping_pos_lookup') {
    const result = findProductByCode(req.body.code);
    if (result.error) return res.status(404).json({ success: false, data: { message: result.error } });
    return res.json({ success: true, data: result });
  }
  if (action === 'gshoping_pos_open_session') {
    const result = openPosSession(req.body.opening_cash, req.user);
    if (result.error) return res.status(400).json({ success: false, data: { message: result.error } });
    return res.json({ success: true, data: { session_id: result.session_id } });
  }
  if (action === 'gshoping_pos_close_session') {
    const result = closePosSession(req.body.counted_cash, req.body.note, req.user);
    if (result.error) return res.status(400).json({ success: false, data: { message: result.error } });
    return res.json({ success: true, data: result });
  }
  if (action === 'gshoping_pos_park_sale') {
    let items = [];
    try {
      items = JSON.parse(req.body.items || '[]');
    } catch {
      return res.status(400).json({ success: false, data: { message: 'Invalid parked cart payload.' } });
    }
    const result = parkPosSale({
      items,
      discount_type: req.body.discount_type,
      discount_value: req.body.discount_value,
      label: req.body.label,
      actor: req.user,
      canDiscount,
    });
    if (result.error) return res.status(400).json({ success: false, data: { message: result.error } });
    return res.json({ success: true, data: result });
  }
  if (action === 'gshoping_pos_list_parked') {
    return res.json({ success: true, data: listParkedPosSales(req.user) });
  }
  if (action === 'gshoping_pos_resume_sale') {
    const result = resumeParkedPosSale(req.body.parked_id, req.user);
    if (result.error) return res.status(400).json({ success: false, data: { message: result.error } });
    return res.json({ success: true, data: result });
  }
  if (action === 'gshoping_pos_checkout') {
    let items = [];
    let splitPayments = [];
    try {
      items = JSON.parse(req.body.items || '[]');
      splitPayments = JSON.parse(req.body.split_payments || '[]');
    } catch {
      return res.status(400).json({ success: false, data: { message: 'Invalid checkout payload.' } });
    }
    const result = posCheckout({
      items,
      payment_method: req.body.payment_method,
      cash_received: req.body.cash_received,
      discount_type: req.body.discount_type,
      discount_value: req.body.discount_value,
      split_payments: splitPayments,
      request_key: req.body.request_key,
      actor: req.user,
      canDiscount,
    });
    if (result.error) {
      return res.status(result.status || 400).json({ success: false, data: { message: result.error } });
    }
    return res.json({ success: true, data: result });
  }
  return res.status(400).json({ success: false, data: { message: 'Unknown POS action.' } });
});

// ==========================================
// 5. INVENTORY LEDGER
// ==========================================

app.get('/inventory', requireCap('manage_inventory'), (req, res) => {
  const selectedBranch = parsePositiveInt(req.query.branch_id) || 0;
  const selectedProduct = parsePositiveInt(req.query.product_id) || 0;
  const stockOnHand = getStockOnHandReport(selectedBranch, 500);
  const lowStockItems = getLowStockItems(500, selectedBranch);
  const stockValuation = getStockValuation(500);
  const recentMovements = stockMovements
    .filter((m) => !selectedBranch || m.branch_id === selectedBranch)
    .slice(0, 50)
    .map((m) => ({
      ...m,
      product_name: products.get(m.product_id)?.name || `Product #${m.product_id}`,
      branch_name: branches.find((b) => b.id === m.branch_id)?.name || `Store #${m.branch_id}`,
    }));

  res.render('inventory', {
    title: 'Inventory',
    branches,
    products: Array.from(products.values()),
    selectedBranch,
    selectedProduct,
    selectedBalance:
      selectedBranch && selectedProduct ? getStockBalance(selectedBranch, selectedProduct) : null,
    stockOnHand,
    lowStockItems,
    stockValuation,
    recentMovements,
    result: String(req.query.gshoping_result || ''),
    errorMsg: String(req.query.error || ''),
  });
});

app.post('/api/inventory/movements', apiLimiter, requireCap('manage_inventory'), (req, res) => {
  const result = recordStockMovement({
    branch_id: req.body.branch_id,
    product_id: req.body.product_id,
    variation_id: req.body.variation_id || 0,
    movement_type: String(req.body.movement_type || ''),
    quantity: req.body.quantity,
    note: req.body.note,
    actor: req.user,
  });
  if (result.error) {
    return res.redirect(`/inventory?gshoping_result=error&error=${encodeURIComponent(result.error)}`);
  }
  res.redirect('/inventory?gshoping_result=success');
});

app.post('/api/inventory/reverse', apiLimiter, requireCap('manage_inventory'), (req, res) => {
  const result = reverseStockMovement(req.body.movement_id, req.user);
  if (result.error) {
    return res.redirect(`/inventory?gshoping_result=error&error=${encodeURIComponent(result.error)}`);
  }
  res.redirect('/inventory?gshoping_result=success');
});

app.post('/api/inventory/export-csv', apiLimiter, requireCap('manage_inventory'), (req, res) => {
  const ALLOWED_REPORTS = {
    low_stock: 'gshoping-low-stock.csv',
    stock_on_hand: 'gshoping-stock-on-hand.csv',
  };
  const reportType = req.body.report_type === 'low_stock' ? 'low_stock' : 'stock_on_hand';
  const branchId = parsePositiveInt(req.body.branch_id) || 0;
  const lines = ['\uFEFF'];
  if (reportType === 'low_stock') {
    lines[0] += ['Branch ID', 'Product ID', 'Variation ID', 'Product', 'Current quantity', 'Low-stock threshold', 'Unit']
      .map(escapeCsvCell)
      .join(',');
    for (const item of getLowStockItems(500, branchId)) {
      lines.push(
        [item.branch_id, item.product_id, item.variation_id, item.product_name, item.quantity, item.threshold, item.unit]
          .map(escapeCsvCell)
          .join(',')
      );
    }
  } else {
    lines[0] += ['Branch ID', 'Store', 'Product ID', 'Variation ID', 'Product', 'Quantity on hand', 'Unit']
      .map(escapeCsvCell)
      .join(',');
    for (const item of getStockOnHandReport(branchId, 1000).items) {
      lines.push(
        [item.branch_id, item.branch_name, item.product_id, item.variation_id, item.product_name, item.quantity, item.unit]
          .map(escapeCsvCell)
          .join(',')
      );
    }
  }
  res.setHeader('Content-Type', 'text/csv; charset=utf-8');
  res.setHeader('Content-Disposition', `attachment; filename="${ALLOWED_REPORTS[reportType]}"`);
  res.send(lines.join('\n'));
});

app.get('/inventory/print', requireCap('manage_inventory'), (req, res) => {
  const reportType = req.query.report_type === 'low_stock' ? 'low_stock' : 'stock_on_hand';
  const branchId = parsePositiveInt(req.query.branch_id) || 0;
  const rows =
    reportType === 'stock_on_hand'
      ? getStockOnHandReport(branchId, 1000)
      : getLowStockItems(500, branchId);
  res.render('inventory-print', {
    title: reportType === 'stock_on_hand' ? 'Stock on hand' : 'Low stock report',
    reportType,
    branchId,
    rows,
    generatedAt: nowKathmandu().slice(0, 16),
  });
});

// ==========================================
// 6. ACCOUNTING & PURCHASING
// ==========================================

app.get('/accounting', requireCap('manage_accounting'), (req, res) => {
  res.render('accounting', {
    title: 'Accounting',
    accounts,
    trialBalance: getTrialBalance(),
    journalEntries: journalEntries.slice(0, 50),
    today: todayKathmandu(),
    requestKey: `manual-${crypto.randomUUID()}`,
    result: String(req.query.result || ''),
    errorMsg: String(req.query.error || ''),
  });
});

app.post('/api/accounting/journal', apiLimiter, requireCap('manage_accounting'), (req, res) => {
  const result = postJournalEntry({
    entry_date: req.body.entry_date,
    description: req.body.description,
    request_key: req.body.request_key,
    lines: [
      { account_id: req.body.debit_account_id, debit: req.body.amount, credit: 0, memo: req.body.memo || '' },
      { account_id: req.body.credit_account_id, debit: 0, credit: req.body.amount, memo: req.body.memo || '' },
    ],
    actor: req.user,
  });
  if (result.error) {
    return res.redirect(`/accounting?result=error&error=${encodeURIComponent(result.error)}`);
  }
  res.redirect('/accounting?result=saved');
});

app.get('/suppliers', requireCap('manage_purchases'), (req, res) => {
  const editId = parsePositiveInt(req.query.edit_supplier) || 0;
  const supplier = editId ? suppliers.find((s) => s.id === editId) || {} : {};
  res.render('suppliers', {
    title: 'Suppliers',
    suppliers,
    supplier,
    editId,
    result: String(req.query.supplier_result || ''),
    errorMsg: String(req.query.error || ''),
  });
});

app.post('/api/suppliers', apiLimiter, requireCap('manage_purchases'), (req, res) => {
  const supplierId = parsePositiveInt(req.body.supplier_id) || 0;
  const result = saveSupplier(req.body, supplierId, req.user);
  if (result.error) {
    return res.redirect(`/suppliers?supplier_result=error&error=${encodeURIComponent(result.error)}`);
  }
  res.redirect('/suppliers?supplier_result=saved');
});

app.get('/purchases', requireCap('manage_purchases'), (req, res) => {
  res.render('purchases', {
    title: 'Purchase orders',
    suppliers: suppliers.filter((s) => s.is_active === 1),
    products: Array.from(products.values()),
    purchaseOrders,
    today: todayKathmandu(),
    result: String(req.query.result || ''),
    errorMsg: String(req.query.error || ''),
  });
});

app.post('/api/purchases', apiLimiter, requireCap('manage_purchases'), (req, res) => {
  const result = createPurchaseOrder({ ...req.body, actor: req.user });
  if (result.error) {
    return res.redirect(`/purchases?result=error&error=${encodeURIComponent(result.error)}`);
  }
  res.redirect('/purchases?result=saved');
});

app.post('/api/purchases/:id/order', apiLimiter, requireCap('manage_purchases'), (req, res) => {
  const result = markPurchaseOrderOrdered(req.params.id, req.user);
  if (result.error) {
    return res.redirect(`/purchases?result=error&error=${encodeURIComponent(result.error)}`);
  }
  res.redirect('/purchases?result=ordered');
});

// ==========================================
// 7. RETURNS, FINANCE, PERIODS, RECONCILIATION & SHIPPING
// ==========================================

// POS Returns & Refunds
app.get('/pos/returns', requireCap('use_pos'), (req, res) => {
  res.render('pos-returns', {
    title: req.t('title_pos_returns'),
    returnableOrders: getReturnablePosOrders(),
    returnsList: listPosReturns(),
    activeSession: getActivePosSession(req.user.id),
    result: String(req.query.result || ''),
    errorMsg: String(req.query.error || ''),
  });
});

app.post('/api/pos/returns', apiLimiter, requireCap('use_pos'), (req, res) => {
  const result = returnPosSale({
    order_id: req.body.order_id,
    product_id: req.body.product_id,
    quantity: req.body.quantity,
    refund_method: req.body.refund_method,
    reason: req.body.reason,
    actor: req.user,
  });
  if (result.error) {
    return res.redirect(`/pos/returns?result=error&error=${encodeURIComponent(result.error)}`);
  }
  res.redirect('/pos/returns?result=saved');
});

// Accounting Periods
app.get('/accounting/periods', requireCap('manage_accounting'), (req, res) => {
  res.render('accounting-periods', {
    title: req.t('title_periods'),
    periods: listAccountingPeriods(),
    today: todayKathmandu(),
    result: String(req.query.result || ''),
    errorMsg: String(req.query.error || ''),
  });
});

app.post('/api/accounting/periods', apiLimiter, requireCap('manage_accounting'), (req, res) => {
  const result = saveAccountingPeriod({
    name: req.body.name,
    start_date: req.body.start_date,
    end_date: req.body.end_date,
    actor: req.user,
  });
  if (result.error) {
    return res.redirect(`/accounting/periods?result=error&error=${encodeURIComponent(result.error)}`);
  }
  res.redirect('/accounting/periods?result=saved');
});

app.post('/api/accounting/periods/:id/status', apiLimiter, requireCap('manage_accounting'), (req, res) => {
  const result = toggleAccountingPeriodStatus(req.params.id, req.body.status, req.user);
  if (result.error) {
    return res.redirect(`/accounting/periods?result=error&error=${encodeURIComponent(result.error)}`);
  }
  res.redirect('/accounting/periods?result=updated');
});

// Bank Reconciliation
app.get('/accounting/bank-reconciliation', requireCap('manage_accounting'), (req, res) => {
  res.render('bank-reconciliation', {
    title: req.t('title_bank_recon'),
    recon: getBankReconciliationSummary(),
    today: todayKathmandu(),
    result: String(req.query.result || ''),
    errorMsg: String(req.query.error || ''),
  });
});

app.post('/api/accounting/bank-reconciliation', apiLimiter, requireCap('manage_accounting'), (req, res) => {
  const result = addBankStatementLine({
    statement_date: req.body.statement_date,
    reference: req.body.reference,
    description: req.body.description,
    amount: req.body.amount,
    direction: req.body.direction,
    actor: req.user,
  });
  if (result.error) {
    return res.redirect(`/accounting/bank-reconciliation?result=error&error=${encodeURIComponent(result.error)}`);
  }
  res.redirect('/accounting/bank-reconciliation?result=saved');
});

app.post('/api/accounting/bank-reconciliation/:id/match', apiLimiter, requireCap('manage_accounting'), (req, res) => {
  const result = reconcileBankLine({
    line_id: req.params.id,
    journal_entry_id: req.body.journal_entry_id,
    actor: req.user,
  });
  if (result.error) {
    return res.redirect(`/accounting/bank-reconciliation?result=error&error=${encodeURIComponent(result.error)}`);
  }
  res.redirect('/accounting/bank-reconciliation?result=matched');
});

app.post('/api/accounting/bank-reconciliation/:id/unmatch', apiLimiter, requireCap('manage_accounting'), (req, res) => {
  const result = unreconcileBankLine(req.params.id, req.user);
  if (result.error) {
    return res.redirect(`/accounting/bank-reconciliation?result=error&error=${encodeURIComponent(result.error)}`);
  }
  res.redirect('/accounting/bank-reconciliation?result=unmatched');
});

// Supplier Finance & Payments
app.get('/supplier-finance', requireCap('manage_purchases'), (req, res) => {
  res.render('supplier-finance', {
    title: req.t('title_supplier_finance'),
    summary: getSupplierPayableSummary(),
    payments: listSupplierPayments(),
    today: todayKathmandu(),
    result: String(req.query.result || ''),
    errorMsg: String(req.query.error || ''),
  });
});

app.post('/api/supplier-finance', apiLimiter, requireCap('manage_purchases'), (req, res) => {
  const result = recordSupplierPayment({
    supplier_id: req.body.supplier_id,
    payment_date: req.body.payment_date,
    payment_method: req.body.payment_method,
    amount: req.body.amount,
    reference: req.body.reference,
    note: req.body.note,
    actor: req.user,
  });
  if (result.error) {
    return res.redirect(`/supplier-finance?result=error&error=${encodeURIComponent(result.error)}`);
  }
  res.redirect('/supplier-finance?result=saved');
});

// Purchase Returns
app.get('/purchase-returns', requireCap('manage_purchases'), (req, res) => {
  res.render('purchase-returns', {
    title: req.t('title_purchase_returns'),
    returnableOrders: getReturnablePurchaseOrders(),
    returnsList: listPurchaseReturns(),
    today: todayKathmandu(),
    result: String(req.query.result || ''),
    errorMsg: String(req.query.error || ''),
  });
});

app.post('/api/purchase-returns', apiLimiter, requireCap('manage_purchases'), (req, res) => {
  const result = createPurchaseReturn({
    purchase_order_id: req.body.purchase_order_id,
    product_id: req.body.product_id,
    quantity: req.body.quantity,
    return_date: req.body.return_date,
    reason: req.body.reason,
    actor: req.user,
  });
  if (result.error) {
    return res.redirect(`/purchase-returns?result=error&error=${encodeURIComponent(result.error)}`);
  }
  res.redirect('/purchase-returns?result=saved');
});

// Shipping & Delivery Tracking
app.get('/shipping', requireCap('manage_orders'), (req, res) => {
  res.render('shipping', {
    title: req.t('title_shipping'),
    zones: listShippingZones(),
    shipments: listShipments(),
    shippingStatuses: SHIPPING_STATUSES,
    result: String(req.query.result || ''),
    errorMsg: String(req.query.error || ''),
  });
});

app.post('/api/shipping/zones', apiLimiter, requireCap('manage_orders'), (req, res) => {
  const result = saveShippingZone({
    name: req.body.name,
    fee: req.body.fee,
    estimated_days: req.body.estimated_days,
    is_active: 1,
    actor: req.user,
  });
  if (result.error) {
    return res.redirect(`/shipping?result=error&error=${encodeURIComponent(result.error)}`);
  }
  res.redirect('/shipping?result=zone_saved');
});

app.post('/api/shipping/assign', apiLimiter, requireCap('manage_orders'), (req, res) => {
  const result = assignOrderShipping({
    order_id: req.body.order_id,
    zone_id: req.body.zone_id,
    courier_name: req.body.courier_name,
    tracking_number: req.body.tracking_number,
    shipping_status: req.body.shipping_status,
    actor: req.user,
  });
  if (result.error) {
    return res.redirect(`/shipping?result=error&error=${encodeURIComponent(result.error)}`);
  }
  res.redirect('/shipping?result=updated');
});

// ==========================================
// 8. 404 & GLOBAL ERROR HANDLERS
// ==========================================

app.use((req, res) => {
  if (req.path.startsWith('/api/')) {
    return res.status(404).json({ success: false, data: { message: 'Route not found.' } });
  }
  return res.status(404).render('error', {
    title: 'Page not found',
    statusCode: 404,
    message: 'The page you requested does not exist.',
  });
});

app.use((err, req, res, next) => {
  if (res.headersSent) return next(err);
  const statusCode = err?.type === 'entity.too.large' ? 413 : err?.type === 'entity.parse.failed' ? 400 : 500;
  const message =
    statusCode === 413
      ? 'Request payload is too large.'
      : statusCode === 400
        ? 'Malformed request payload.'
        : 'An unexpected error occurred. Please try again.';
  if (statusCode === 500) {
    console.error('[Gshoping Error]', err?.message || err);
  }
  if (req.path.startsWith('/api/')) {
    return res.status(statusCode).json({ success: false, data: { message } });
  }
  return res.status(statusCode).render('error', {
    title: statusCode === 500 ? 'Server error' : 'Request error',
    statusCode,
    message,
  });
});

app.listen(PORT, '0.0.0.0', () => {
  console.log(`Gshoping NRMS running on http://0.0.0.0:${PORT}`);
});
