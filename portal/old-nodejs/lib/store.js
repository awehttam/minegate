import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';

const FILE = path.resolve('data', 'db.json');
let db = { invites: [], users: {}, claims: [] };

if (fs.existsSync(FILE)) db = JSON.parse(fs.readFileSync(FILE, 'utf8'));
db.claims ||= [];
fs.mkdirSync(path.dirname(FILE), { recursive: true });

function save() {
  const tmp = FILE + '.tmp';
  fs.writeFileSync(tmp, JSON.stringify(db, null, 2));
  fs.renameSync(tmp, FILE);
}

const now = () => Date.now();
export const newToken = (n = 16) => crypto.randomBytes(n).toString('base64url');

export function createInvite({ label, maxUses, expiresInDays }) {
  const inv = {
    id: newToken(6),
    token: newToken(16),
    label: label || '',
    maxUses: maxUses || 1,
    uses: 0,
    createdAt: now(),
    expiresAt: expiresInDays ? now() + expiresInDays * 864e5 : null,
    revoked: false,
  };
  db.invites.push(inv);
  save();
  return inv;
}

export const listInvites = () => [...db.invites].reverse();
export const getInvite = (id) => db.invites.find((i) => i.id === id);
export const findInviteByToken = (t) => db.invites.find((i) => i.token === t);

export function inviteProblem(inv) {
  if (!inv) return 'This invite link is not valid.';
  if (inv.revoked) return 'This invite has been revoked.';
  if (inv.expiresAt && inv.expiresAt < now()) return 'This invite has expired.';
  if (inv.uses >= inv.maxUses) return 'This invite has already been used.';
  return null;
}

export function revokeInvite(id) {
  const inv = getInvite(id);
  if (inv) { inv.revoked = true; save(); }
}

export const getUser = (uuid) => db.users[uuid];
export const listUsers = () => Object.values(db.users).sort((a, b) => b.acceptedAt - a.acceptedAt);

const CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
export const CLAIM_TTL_MS = 30 * 60e3;
const normCode = (c) => String(c || '').toUpperCase().replace(/[^A-Z0-9]/g, '');

function newCode() {
  let c = '';
  const bytes = crypto.randomBytes(8);
  for (const b of bytes) c += CODE_ALPHABET[b % CODE_ALPHABET.length];
  return c;
}

export const formatCode = (c) => `${c.slice(0, 4)}-${c.slice(4)}`;

/** Guest accepted the ToS for an invite; hand out a code to redeem in-game. */
export function createClaim({ inviteToken, tosVersion }) {
  const inv = findInviteByToken(inviteToken);
  const problem = inviteProblem(inv);
  if (problem) return { ok: false, error: problem };
  const t = now();
  db.claims = db.claims.filter((c) => c.expiresAt > t - 864e5); // drop day-old junk
  if (db.claims.filter((c) => c.inviteId === inv.id && !c.redeemedBy && c.expiresAt > t).length >= 10) {
    return { ok: false, error: 'Too many pending codes for this invite. Wait a few minutes and try again.' };
  }
  let code;
  do { code = newCode(); } while (db.claims.some((c) => c.code === code));
  const claim = { id: newToken(8), code, inviteId: inv.id, acceptedAt: t, tosVersion, expiresAt: t + CLAIM_TTL_MS, redeemedBy: null };
  db.claims.push(claim);
  save();
  return { ok: true, claim };
}

export const getClaim = (id) => db.claims.find((c) => c.id === id);

/** Called by the game server with a player's authenticated UUID. Consumes one invite use. */
export function redeemClaim({ code, uuid, name }) {
  const claim = db.claims.find((c) => c.code === normCode(code));
  if (!claim || claim.redeemedBy || claim.expiresAt < now()) return { ok: false, error: 'That code is invalid or expired.' };
  const inv = getInvite(claim.inviteId);
  const problem = inviteProblem(inv);
  if (problem) return { ok: false, error: problem };
  inv.uses += 1;
  claim.redeemedBy = uuid;
  db.users[uuid] = { uuid, name, acceptedAt: claim.acceptedAt, tosVersion: claim.tosVersion, inviteId: inv.id, revoked: false };
  save();
  return { ok: true, name };
}

export function setUserRevoked(uuid, revoked) {
  const u = db.users[uuid];
  if (u) { u.revoked = revoked; save(); }
}

export const isAllowed = (uuid) => {
  const u = db.users[uuid];
  return !!u && !u.revoked;
};
