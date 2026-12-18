import crypto from 'node:crypto';
import { cleanText, isValidEmail, nowKathmandu, randomToken } from './utils.js';

const ALL_CAPS = [
  'view_dashboard',
  'manage_settings',
  'manage_orders',
  'manage_inventory',
  'manage_purchases',
  'use_pos',
  'apply_pos_discount',
  'manage_accounting',
  'view_reports',
  'manage_users',
];

export const ROLE_DEFINITIONS = {
  owner: { label: 'Shop Owner', caps: [...ALL_CAPS] },
  manager: {
    label: 'Shop Manager',
    caps: ['view_dashboard', 'manage_inventory', 'manage_purchases', 'manage_orders', 'use_pos', 'apply_pos_discount', 'view_reports'],
  },
  cashier: { label: 'Cashier', caps: ['use_pos'] },
  stock_staff: { label: 'Stock Staff', caps: ['manage_inventory'] },
  accountant: { label: 'Accountant', caps: ['manage_accounting', 'view_reports'] },
};

// In-memory HMAC secret fallback (never persisted or added to .env.example)
const HMAC_SECRET = process.env.SESSION_SECRET || crypto.randomBytes(32).toString('hex');

const SESSION_TTL_MS = 8 * 60 * 60 * 1000; // 8 hours
const MAX_SESSIONS = 500;
const LOGIN_WINDOW_MS = 15 * 60 * 1000; // 15 minutes
const LOGIN_MAX_ATTEMPTS = 5;

const users = [];
const sessions = new Map();
const loginAttempts = new Map();
let nextUserId = 1;
let ownerClaimed = false;

/**
 * Hash a password with per-user random salt using Node scrypt.
 */
export function hashPassword(password) {
  const salt = crypto.randomBytes(16).toString('hex');
  const derived = crypto.scryptSync(password, salt, 64).toString('hex');
  return `scrypt:${salt}:${derived}`;
}

/**
 * Constant-time password verification.
 */
export function verifyPassword(password, storedHash) {
  if (!password || !storedHash || !storedHash.startsWith('scrypt:')) return false;
  const parts = storedHash.split(':');
  if (parts.length !== 3) return false;
  const [, salt, keyHex] = parts;
  const expected = Buffer.from(keyHex, 'hex');
  const actual = crypto.scryptSync(password, salt, expected.length);
  if (actual.length !== expected.length) return false;
  return crypto.timingSafeEqual(actual, expected);
}

/**
 * Check whether an env-configured admin password overrides the bootstrap setup.
 */
function getEnvAdminConfig() {
  const password = String(process.env.ADMIN_PASSWORD || '').trim();
  const email = String(process.env.ADMIN_EMAIL || 'owner@gshoping.local').trim().toLowerCase();
  if (!password) return null;
  return { email, password };
}

/**
 * Returns true if no env password is set and no Owner has claimed setup yet.
 */
export function needsOwnerBootstrap() {
  if (getEnvAdminConfig()) return false;
  return !ownerClaimed;
}

/**
 * One-time atomic first-run Owner setup when ADMIN_PASSWORD is unset.
 */
export function bootstrapOwner({ name, email, password }) {
  if (!needsOwnerBootstrap()) {
    return { error: 'Owner account is already configured. Please sign in.' };
  }
  const cleanName = cleanText(name, 120);
  const cleanEmail = String(email || '').trim().toLowerCase();
  const rawPassword = String(password || '');
  if (!cleanName) return { error: 'Enter your full name.' };
  if (!isValidEmail(cleanEmail)) return { error: 'Enter a valid email address.' };
  if (rawPassword.length < 8) return { error: 'Password must be at least 8 characters long.' };

  const owner = {
    id: nextUserId++,
    name: cleanName,
    email: cleanEmail,
    role: 'owner',
    password_hash: hashPassword(rawPassword),
    is_active: true,
    created_at: nowKathmandu(),
  };
  users.push(owner);
  ownerClaimed = true;
  return { user: sanitizeUser(owner) };
}

/**
 * Compute HMAC key for login rate-limiting (never stores raw IP or email).
 */
function throttleKey(email, ip) {
  return crypto
    .createHmac('sha256', HMAC_SECRET)
    .update(`${String(email || '').toLowerCase()}|${String(ip || 'unknown')}`)
    .digest('hex');
}

function isThrottled(key) {
  const entry = loginAttempts.get(key);
  if (!entry) return false;
  if (Date.now() - entry.firstAt > LOGIN_WINDOW_MS) {
    loginAttempts.delete(key);
    return false;
  }
  return entry.count >= LOGIN_MAX_ATTEMPTS;
}

function recordFailedAttempt(key) {
  const now = Date.now();
  const entry = loginAttempts.get(key);
  if (!entry || now - entry.firstAt > LOGIN_WINDOW_MS) {
    if (loginAttempts.size > 2000) loginAttempts.clear();
    loginAttempts.set(key, { count: 1, firstAt: now });
  } else {
    entry.count += 1;
  }
}

/**
 * Authenticate a user by email and password with login throttling.
 */
export function authenticateUser({ email, password, ip }) {
  const cleanEmail = String(email || '').trim().toLowerCase();
  const rawPassword = String(password || '');
  const key = throttleKey(cleanEmail, ip);

  if (isThrottled(key)) {
    return { error: 'Too many failed sign-in attempts. Wait 15 minutes and try again.', status: 429 };
  }

  // Env-configured admin credentials always take precedence
  const envAdmin = getEnvAdminConfig();
  if (envAdmin && cleanEmail === envAdmin.email) {
    const expectedBuf = Buffer.from(envAdmin.password);
    const actualBuf = Buffer.from(rawPassword);
    const matches =
      expectedBuf.length === actualBuf.length && crypto.timingSafeEqual(expectedBuf, actualBuf);
    if (matches) {
      loginAttempts.delete(key);
      return {
        user: {
          id: 0,
          name: 'Shop Owner',
          email: envAdmin.email,
          role: 'owner',
          role_label: ROLE_DEFINITIONS.owner.label,
          caps: ROLE_DEFINITIONS.owner.caps,
          is_active: true,
        },
      };
    }
    recordFailedAttempt(key);
    return { error: 'Invalid email or password.', status: 401 };
  }

  const user = users.find((u) => u.email === cleanEmail && u.is_active);
  if (!user || !verifyPassword(rawPassword, user.password_hash)) {
    recordFailedAttempt(key);
    return { error: 'Invalid email or password.', status: 401 };
  }

  loginAttempts.delete(key);
  return { user: sanitizeUser(user) };
}

export function sanitizeUser(user) {
  const def = ROLE_DEFINITIONS[user.role] || { label: user.role, caps: [] };
  return {
    id: user.id,
    name: user.name,
    email: user.email,
    role: user.role,
    role_label: def.label,
    caps: def.caps,
    is_active: user.is_active,
    created_at: user.created_at,
  };
}

export function userHasCap(user, cap) {
  if (!user || !Array.isArray(user.caps)) return false;
  return user.caps.includes(cap);
}

/**
 * Create a new staff user (Owner only).
 */
export function createStaffUser({ name, email, role, password }) {
  const cleanName = cleanText(name, 120);
  const cleanEmail = String(email || '').trim().toLowerCase();
  const cleanRole = String(role || '').trim();
  const rawPassword = String(password || '');

  if (!cleanName) return { error: 'Enter the staff member name.' };
  if (!isValidEmail(cleanEmail)) return { error: 'Enter a valid email address.' };
  if (!Object.prototype.hasOwnProperty.call(ROLE_DEFINITIONS, cleanRole)) {
    return { error: 'Select a valid staff role.' };
  }
  if (rawPassword.length < 8) return { error: 'Password must be at least 8 characters long.' };
  if (users.some((u) => u.email === cleanEmail)) {
    return { error: 'A user with this email already exists.' };
  }
  const envAdmin = getEnvAdminConfig();
  if (envAdmin && cleanEmail === envAdmin.email) {
    return { error: 'That email is reserved for the primary owner.' };
  }

  const created = {
    id: nextUserId++,
    name: cleanName,
    email: cleanEmail,
    role: cleanRole,
    password_hash: hashPassword(rawPassword),
    is_active: true,
    created_at: nowKathmandu(),
  };
  users.push(created);
  return { user: sanitizeUser(created) };
}

export function toggleStaffUserActive(userId, actorUserId) {
  const user = users.find((u) => u.id === Number(userId));
  if (!user) return { error: 'User not found.' };
  if (user.id === Number(actorUserId)) return { error: 'You cannot deactivate your own account.' };
  user.is_active = !user.is_active;
  if (!user.is_active) {
    // Revoke active sessions for deactivated staff
    for (const [token, sess] of sessions.entries()) {
      if (sess.user.id === user.id) sessions.delete(token);
    }
  }
  return { user: sanitizeUser(user) };
}

export function listStaffUsers() {
  return users.map(sanitizeUser);
}

/**
 * Create a server-side session with its own CSRF token.
 */
export function createSession(user) {
  const now = Date.now();
  if (sessions.size >= MAX_SESSIONS) {
    for (const [k, s] of sessions.entries()) {
      if (now > s.expiresAt) sessions.delete(k);
    }
    if (sessions.size >= MAX_SESSIONS) {
      const oldestKey = sessions.keys().next().value;
      if (oldestKey) sessions.delete(oldestKey);
    }
  }
  const token = randomToken(32);
  const csrfToken = randomToken(24);
  const session = {
    user,
    csrfToken,
    createdAt: now,
    expiresAt: now + SESSION_TTL_MS,
  };
  sessions.set(token, session);
  return { token, csrfToken, session };
}

export function getSession(token) {
  if (!token) return null;
  const session = sessions.get(token);
  if (!session) return null;
  if (Date.now() > session.expiresAt) {
    sessions.delete(token);
    return null;
  }
  return session;
}

export function destroySession(token) {
  if (token) sessions.delete(token);
}

/**
 * Constant-time string comparison for CSRF tokens.
 */
export function safeTokenEquals(a, b) {
  const strA = String(a || '');
  const strB = String(b || '');
  if (!strA || !strB || strA.length !== strB.length) return false;
  return crypto.timingSafeEqual(Buffer.from(strA), Buffer.from(strB));
}
