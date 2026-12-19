import { getSession, safeTokenEquals, userHasCap } from './auth.js';
import { createTranslator, DEFAULT_LANG, formatMoney, normalizeLang } from './i18n.js';
import { getCartItemCount, storeConfig } from './store.js';
import { parseCookies, randomToken, setAppCookie } from './utils.js';

export const AUTH_COOKIE = 'gshoping_sid';
export const CART_COOKIE = 'gshoping_cart';
export const LANG_COOKIE = 'gshoping_lang';

// Ephemeral CSRF token for anonymous storefront forms (bound per cartId)
const anonCsrfTokens = new Map();

function getOrCreateCartId(req, res) {
  const cookies = parseCookies(req);
  const existing = cookies[CART_COOKIE];
  if (existing && /^[a-f0-9]{32}$/.test(existing)) {
    return existing;
  }
  const cartId = randomToken(16);
  setAppCookie(res, CART_COOKIE, cartId, { maxAgeSeconds: 60 * 60 * 24 * 7 });
  return cartId;
}

function getAnonCsrf(cartId) {
  if (!anonCsrfTokens.has(cartId)) {
    if (anonCsrfTokens.size > 5000) anonCsrfTokens.clear();
    anonCsrfTokens.set(cartId, randomToken(24));
  }
  return anonCsrfTokens.get(cartId);
}

/**
 * Extract the authenticated session from cookie or Authorization Bearer header.
 */
export function attachSessionAndLocals(req, res, next) {
  const cookies = parseCookies(req);
  let token = cookies[AUTH_COOKIE] || '';
  const authHeader = req.headers.authorization || '';
  if (!token && authHeader.startsWith('Bearer ')) {
    token = authHeader.slice(7).trim();
  }

  const session = getSession(token);
  const cartId = getOrCreateCartId(req, res);
  const lang = cookies[LANG_COOKIE] ? normalizeLang(cookies[LANG_COOKIE]) : DEFAULT_LANG;
  const t = createTranslator(lang);

  req.sessionToken = token;
  req.session = session;
  req.user = session ? session.user : null;
  req.cartId = cartId;
  req.lang = lang;
  req.t = t;
  req.csrfToken = session ? session.csrfToken : getAnonCsrf(cartId);

  res.locals.storeConfig = storeConfig;
  res.locals.currentPath = req.path;
  res.locals.currentUrl = req.originalUrl || req.path;
  res.locals.currentUser = req.user;
  res.locals.csrfToken = req.csrfToken;
  res.locals.lang = lang;
  res.locals.t = t;
  res.locals.cartCount = getCartItemCount(cartId);
  res.locals.hasCap = (cap) => userHasCap(req.user, cap);
  res.locals.money = (val) => formatMoney(val, lang);
  next();
}

/**
 * Verify Origin matches Host / X-Forwarded-Host when Origin header is present.
 */
function isOriginAllowed(req) {
  const origin = req.headers.origin;
  if (!origin) return true; // Non-browser clients still checked by CSRF token below
  try {
    const parsedOrigin = new URL(origin);
    const forwardedHost = String(req.headers['x-forwarded-host'] || '').split(',')[0].trim();
    const expectedHost = forwardedHost || String(req.headers.host || '').trim();
    if (!expectedHost) return false;
    return parsedOrigin.host.toLowerCase() === expectedHost.toLowerCase();
  } catch {
    return false;
  }
}

/**
 * Protect state-changing routes against cross-site request forgery.
 */
export function csrfProtect(req, res, next) {
  const method = req.method.toUpperCase();
  if (!['POST', 'PUT', 'PATCH', 'DELETE'].includes(method)) return next();

  if (!isOriginAllowed(req)) {
    if (req.path.startsWith('/api/')) {
      return res.status(403).json({ success: false, data: { message: 'Cross-origin request rejected.' } });
    }
    return res.status(403).render('error', {
      title: 'Forbidden',
      statusCode: 403,
      message: 'Cross-origin form submission was rejected for your security.',
    });
  }

  // Require matching CSRF token on form posts and AJAX mutations
  const provided =
    (req.body && req.body._csrf) ||
    req.headers['x-csrf-token'] ||
    '';

  if (safeTokenEquals(provided, req.csrfToken)) {
    return next();
  }

  // Allow Bearer-token API clients without cookie CSRF
  const authHeader = req.headers.authorization || '';
  if (authHeader.startsWith('Bearer ') && req.session) {
    return next();
  }

  if (req.path.startsWith('/api/')) {
    return res.status(403).json({ success: false, data: { message: 'Invalid or expired security token. Refresh the page and try again.' } });
  }
  return res.status(403).render('error', {
    title: 'Invalid request',
    statusCode: 403,
    message: 'Your session security token expired. Please go back, refresh the page, and try again.',
  });
}

/**
 * Require a signed-in user.
 */
export function requireAuth(req, res, next) {
  if (req.user) return next();
  if (req.path.startsWith('/api/')) {
    return res.status(401).json({ success: false, data: { message: 'Authentication required.' } });
  }
  const nextUrl = encodeURIComponent(req.originalUrl || '/admin');
  return res.redirect(`/login?next=${nextUrl}`);
}

/**
 * Require a specific capability from the RBAC matrix.
 */
export function requireCap(cap) {
  return (req, res, next) => {
    if (!req.user) {
      if (req.path.startsWith('/api/')) {
        return res.status(401).json({ success: false, data: { message: 'Authentication required.' } });
      }
      const nextUrl = encodeURIComponent(req.originalUrl || '/admin');
      return res.redirect(`/login?next=${nextUrl}`);
    }
    if (userHasCap(req.user, cap)) return next();

    if (req.path.startsWith('/api/')) {
      return res.status(403).json({ success: false, data: { message: 'You do not have permission to perform this action.' } });
    }
    return res.status(403).render('error', {
      title: 'Access denied',
      statusCode: 403,
      message: 'Your account role does not have permission to access this page.',
    });
  };
}
