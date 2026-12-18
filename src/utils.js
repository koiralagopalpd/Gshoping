import crypto from 'node:crypto';

export const NEPAL_TIMEZONE = 'Asia/Kathmandu';

/**
 * Format current timestamp as YYYY-MM-DD HH:mm:ss in Asia/Kathmandu timezone.
 */
export function nowKathmandu(date = new Date()) {
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: NEPAL_TIMEZONE,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
    hour12: false,
  }).formatToParts(date);

  const map = {};
  for (const p of parts) map[p.type] = p.value;
  const hour = map.hour === '24' ? '00' : map.hour;
  return `${map.year}-${map.month}-${map.day} ${hour}:${map.minute}:${map.second}`;
}

/**
 * Return current date as YYYY-MM-DD in Asia/Kathmandu timezone.
 */
export function todayKathmandu(date = new Date()) {
  return nowKathmandu(date).slice(0, 10);
}

/**
 * Parse a decimal amount strictly into integer cents (paisa).
 * Rejects NaN, Infinity, negative numbers (unless allowNegative), and > 2 decimals.
 */
export function parseMoneyToCents(value, { allowZero = true, maxCents = 99999999999 } = {}) {
  if (value === null || value === undefined) return null;
  const str = String(value).trim();
  if (str === '') return null;
  if (!/^\d{1,11}(?:\.\d{1,2})?$/.test(str)) return null;
  const [wholePart, fracPart = ''] = str.split('.');
  const cents = Number(wholePart) * 100 + Number(fracPart.padEnd(2, '0'));
  if (!Number.isSafeInteger(cents) || cents > maxCents) return null;
  if (!allowZero && cents === 0) return null;
  return cents;
}

/**
 * Convert integer cents to a fixed 2-decimal string (e.g. 1050 -> "10.50").
 */
export function centsToString(cents) {
  return (Number(cents || 0) / 100).toFixed(2);
}

/**
 * Convert integer cents to a 2-decimal JS number for display/JSON.
 */
export function centsToNumber(cents) {
  return Number((Number(cents || 0) / 100).toFixed(2));
}

/**
 * Parse a positive decimal quantity (up to 6 decimals, e.g. kg/L/pcs).
 * Never returns NaN; returns null on invalid input.
 */
export function parsePositiveQty(value, { max = 1000000, integerOnly = false } = {}) {
  if (value === null || value === undefined) return null;
  const str = String(value).trim();
  if (str === '') return null;
  const pattern = integerOnly ? /^\d{1,7}$/ : /^\d{1,7}(?:\.\d{1,6})?$/;
  if (!pattern.test(str)) return null;
  const num = Number(str);
  if (!Number.isFinite(num) || num <= 0 || num > max) return null;
  return Number(num.toFixed(6));
}

/**
 * Parse a strictly positive safe integer ID.
 */
export function parsePositiveInt(value) {
  if (value === null || value === undefined) return null;
  const str = String(value).trim();
  if (!/^\d{1,12}$/.test(str)) return null;
  const num = Number(str);
  if (!Number.isSafeInteger(num) || num <= 0) return null;
  return num;
}

/**
 * Validate a real calendar date string in YYYY-MM-DD format.
 */
export function isValidCalendarDate(value) {
  const str = String(value || '').trim();
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(str);
  if (!match) return false;
  const year = Number(match[1]);
  const month = Number(match[2]);
  const day = Number(match[3]);
  const dt = new Date(Date.UTC(year, month - 1, day));
  return dt.getUTCFullYear() === year && dt.getUTCMonth() === month - 1 && dt.getUTCDate() === day;
}

/**
 * Basic strict email validation (rejects whitespace and malformed domains).
 */
export function isValidEmail(value) {
  const str = String(value || '').trim();
  if (str.length > 190) return false;
  return /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(str);
}

/**
 * Safely sanitize a text field with trimming and max length.
 */
export function cleanText(value, maxLen = 255) {
  return String(value ?? '')
    .replace(/[\u0000-\u0008\u000B\u000C\u000E-\u001F\u007F]/g, '')
    .trim()
    .slice(0, maxLen);
}

/**
 * Protect CSV cells against spreadsheet formula execution (including leading tab/CR).
 */
export function escapeCsvCell(value) {
  const raw = String(value ?? '');
  const safe = /^[\s\t\r]*[=+\-@\t\r]/.test(raw) ? `'${raw}` : raw;
  return `"${safe.replace(/"/g, '""')}"`;
}

/**
 * Keep an array capped to a maximum number of entries (removes oldest from end).
 */
export function pushBoundedFront(arr, item, maxItems = 1000) {
  arr.unshift(item);
  if (arr.length > maxItems) {
    arr.length = maxItems;
  }
}

/**
 * Parse HTTP Cookie header without external dependencies.
 */
export function parseCookies(req) {
  const header = req.headers?.cookie;
  const cookies = {};
  if (!header) return cookies;
  for (const part of header.split(';')) {
    const idx = part.indexOf('=');
    if (idx === -1) continue;
    const key = part.slice(0, idx).trim();
    const val = part.slice(idx + 1).trim();
    if (!key) continue;
    try {
      cookies[key] = decodeURIComponent(val);
    } catch {
      cookies[key] = val;
    }
  }
  return cookies;
}

/**
 * Set a secure iframe-compatible cookie.
 */
export function setAppCookie(res, name, value, { maxAgeSeconds = 60 * 60 * 8 } = {}) {
  const attrs = [
    `${name}=${encodeURIComponent(value)}`,
    'Path=/',
    `Max-Age=${maxAgeSeconds}`,
    'HttpOnly',
    'Secure',
    'SameSite=None',
    'Partitioned',
  ];
  res.append('Set-Cookie', attrs.join('; '));
}

/**
 * Clear an application cookie.
 */
export function clearAppCookie(res, name) {
  const attrs = [
    `${name}=`,
    'Path=/',
    'Max-Age=0',
    'HttpOnly',
    'Secure',
    'SameSite=None',
    'Partitioned',
  ];
  res.append('Set-Cookie', attrs.join('; '));
}

/**
 * Validate a redirect path so open redirects cannot occur.
 */
export function safeRedirectPath(value, fallback = '/admin') {
  const str = String(value || '').trim();
  if (!str.startsWith('/') || str.startsWith('//') || str.includes('\\') || /[\r\n]/.test(str)) {
    return fallback;
  }
  return str;
}

/**
 * Generate a random opaque token.
 */
export function randomToken(bytes = 32) {
  return crypto.randomBytes(bytes).toString('hex');
}
