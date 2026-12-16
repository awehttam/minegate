import express from 'express';
import cookieSession from 'cookie-session';
import QRCode from 'qrcode';
import crypto from 'node:crypto';
import fs from 'node:fs';
import * as store from './lib/store.js';
import { page, message, esc } from './lib/views.js';
import { config } from './lib/config.js';

const env = process.env;
const PUBLIC_URL = config.publicUrl;
const PORT = config.port;
const TOS_VERSION = config.tosVersion;
const SERVER_NAME = config.serverName;
const SERVER_ADDR = config.serverAddress;
const PLAY_TEMPLATE = config.playUrlTemplate;

for (const k of ['SESSION_SECRET', 'ADMIN_PASSWORD', 'SERVER_API_KEY']) {
  if (!env[k] || env[k] === 'change-me' || env[k].startsWith('generate-')) {
    if (env.NODE_ENV === 'production') { console.error(`${k} must be set`); process.exit(1); }
    console.warn(`WARNING: ${k} is unset/default; fine for local testing only`);
  }
}

const sha = (s) => crypto.createHash('sha256').update(String(s)).digest();
const safeEq = (a, b) => crypto.timingSafeEqual(sha(a), sha(b));
const tosText = fs.readFileSync(new URL('./tos.txt', import.meta.url), 'utf8');
const playUrl = () => PLAY_TEMPLATE.replaceAll('{address}', SERVER_ADDR).replaceAll('{name}', encodeURIComponent(SERVER_NAME));
const dashed = (u) => `${u.slice(0, 8)}-${u.slice(8, 12)}-${u.slice(12, 16)}-${u.slice(16, 20)}-${u.slice(20)}`;
const fmt = (t) => (t ? new Date(t).toISOString().slice(0, 16).replace('T', ' ') : '-');

const app = express();
app.disable('x-powered-by');
app.set('trust proxy', 1);
app.use(express.urlencoded({ extended: false }));
app.use(express.json({ limit: '4kb' }));
app.use((req, res, next) => {
  res.set({
    'X-Content-Type-Options': 'nosniff',
    'X-Frame-Options': 'DENY',
    'Referrer-Policy': 'same-origin',
    'Content-Security-Policy': "default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'",
  });
  next();
});
app.use(cookieSession({
  name: 'mg', keys: [config.sessionSecret], maxAge: config.sessionMaxAgeMs,
  httpOnly: true, sameSite: 'lax', secure: PUBLIC_URL.startsWith('https'),
}));

const csrf = (req) => (req.session.csrf ||= crypto.randomBytes(16).toString('hex'));
const csrfField = (req) => `<input type="hidden" name="_csrf" value="${csrf(req)}">`;
const checkCsrf = (req, res, next) => {
  if (req.body?._csrf && req.session.csrf && safeEq(req.body._csrf, req.session.csrf)) return next();
  res.status(403).send(message('Session expired', 'Please go back, reload the page and try again.'));
};

// ---------- guest flow: invite -> ToS -> redeem code -> /redeem in game
app.get('/', (req, res) => {
  if (req.session.claimId && store.getClaim(req.session.claimId)) return res.redirect('/claim');
  res.send(message(SERVER_NAME, 'This server is invite-only. Ask the owner for an invite link or QR code.'));
});

app.get('/i/:token', (req, res) => {
  const inv = store.findInviteByToken(req.params.token);
  const problem = store.inviteProblem(inv);
  if (problem) return res.status(410).send(message('Invite unavailable', problem));
  res.send(page('Terms of Service', `<div class="card"><h1>You're invited to ${esc(SERVER_NAME)}</h1>
    <p class="mut">Please read and accept the terms. You'll then get a short code to enter in Minecraft, which links the invite to your account.</p>
    <div class="tos">${esc(tosText)}</div>
    <form method="post" action="/i/${esc(inv.token)}/accept">${csrfField(req)}
      <p><label style="display:flex;gap:10px;align-items:center;color:var(--fg)"><input type="checkbox" name="agree" value="1" required style="width:auto"> I have read and accept the Terms of Service</label></p>
      <button class="btn big" type="submit">Accept &amp; get my code</button></form></div>`));
});

app.post('/i/:token/accept', checkCsrf, (req, res) => {
  if (req.body.agree !== '1') return res.redirect(`/i/${encodeURIComponent(req.params.token)}`);
  const r = store.createClaim({ inviteToken: req.params.token, tosVersion: TOS_VERSION });
  if (!r.ok) return res.status(410).send(message('Invite unavailable', r.error));
  req.session.claimId = r.claim.id;
  res.redirect('/claim');
});

app.get('/claim', (req, res) => {
  const claim = req.session.claimId && store.getClaim(req.session.claimId);
  if (!claim) return res.redirect('/');
  if (claim.redeemedBy) {
    const u = store.getUser(claim.redeemedBy);
    return res.send(page('Play now', `<div class="card"><h1>You're in${u ? ', ' + esc(u.name) : ''}!</h1>
      <p class="mut">Your account is validated. Join the server at any time.</p>
      <p><a class="btn big" href="${esc(playUrl())}">Play now</a></p>
      <p class="mut" style="font-size:.9rem">Button not opening Minecraft? Java Edition has no official launch link (it works if a handler such as McURL is installed). Otherwise use Multiplayer → Add Server with address:</p>
      <p><code>${esc(SERVER_ADDR)}</code></p></div>`));
  }
  if (claim.expiresAt < Date.now()) {
    return res.send(message('Code expired', 'Your code expired. Open your invite link again to get a new one.'));
  }
  const code = store.formatCode(claim.code);
  res.send(`${page('Your code', `<div class="card"><h1>Almost there</h1>
    <ol class="mut" style="padding-left:20px"><li>Open Minecraft: Java Edition and join <code>${esc(SERVER_ADDR)}</code> (<a href="${esc(playUrl())}">Play now</a>, or Multiplayer → Add Server).</li>
    <li>You'll be held in place. In chat, type:</li></ol>
    <p><code style="font-size:1.4rem;padding:10px 14px;display:block;text-align:center">/redeem ${esc(code)}</code></p>
    <p class="mut" style="font-size:.9rem">Do this within a few minutes of joining or the server will remove you; you can rejoin and try again. Code valid for ${store.CLAIM_TTL_MS / 60000} minutes. This page checks every few seconds and will switch to the next step once your code is redeemed.</p></div>`)
    .replace('<head>', '<head><meta http-equiv="refresh" content="5">')}`);
});

// ---------- API for the Fabric mod
const modAuth = (req, res, next) => {
  const m = /^Bearer (.+)$/.exec(req.get('authorization') || '');
  if (!m || !env.SERVER_API_KEY || !safeEq(m[1], env.SERVER_API_KEY)) return res.sendStatus(401);
  next();
};
const normUuid = (u) => String(u || '').replaceAll('-', '').toLowerCase();
const isUuid = (u) => /^[0-9a-f]{32}$/.test(u);

app.get('/api/verify/:uuid', modAuth, (req, res) => {
  const uuid = normUuid(req.params.uuid);
  if (!isUuid(uuid)) return res.sendStatus(400);
  res.set('Cache-Control', 'no-store').json({ allowed: store.isAllowed(uuid) });
});

// Global brake on wrong codes, so a flood of guesses can't brute-force the code space.
let fails = [];
app.post('/api/redeem', modAuth, (req, res) => {
  const uuid = normUuid(req.body?.uuid);
  const name = String(req.body?.name || '').slice(0, 16);
  if (!isUuid(uuid) || !name || typeof req.body?.code !== 'string') return res.status(400).json({ ok: false, error: 'Bad request.' });
  const t = Date.now();
  fails = fails.filter((f) => f > t - 60e3);
  if (fails.length >= 30) return res.status(429).json({ ok: false, error: 'Too many wrong codes right now. Try again in a minute.' });
  const r = store.redeemClaim({ code: req.body.code, uuid, name });
  if (!r.ok) fails.push(t);
  res.set('Cache-Control', 'no-store').json(r);
});

// ---------- admin
const attempts = new Map();
const adminOnly = (req, res, next) => (req.session.admin ? next() : res.redirect('/admin/login'));

app.get('/admin/login', (req, res) => res.send(page('Admin', `<div class="card"><h1>Admin</h1>
  <form method="post" action="/admin/login">${csrfField(req)}<label>Password</label><input type="password" name="password" required autofocus>
  <p><button class="btn" type="submit">Sign in</button></p></form></div>`)));

app.post('/admin/login', checkCsrf, (req, res) => {
  const a = attempts.get(req.ip) || { n: 0, t: Date.now() };
  if (Date.now() - a.t > 15 * 60e3) { a.n = 0; a.t = Date.now(); }
  if (a.n >= 5) return res.status(429).send(message('Too many attempts', 'Try again in 15 minutes.'));
  if (env.ADMIN_PASSWORD && safeEq(req.body.password || '', env.ADMIN_PASSWORD)) {
    attempts.delete(req.ip);
    req.session.admin = true;
    return res.redirect('/admin');
  }
  a.n++; attempts.set(req.ip, a);
  res.status(401).send(message('Wrong password', 'Incorrect password.', ['/admin/login', 'Try again']));
});

app.get('/admin', adminOnly, (req, res) => {
  const invRows = store.listInvites().map((i) => {
    const bad = store.inviteProblem(i);
    return `<tr><td>${esc(i.label) || '<span class="mut">(no label)</span>'}</td><td>${i.uses}/${i.maxUses}</td><td>${fmt(i.expiresAt)}</td>
      <td>${bad ? `<span class="mut">${esc(bad)}</span>` : 'active'}</td>
      <td><a class="btn sm ghost" href="/admin/invite/${i.id}">QR / link</a>
      ${i.revoked ? '' : `<form method="post" action="/admin/invite/${i.id}/revoke" style="display:inline">${csrfField(req)}<button class="btn sm danger">Revoke</button></form>`}</td></tr>`;
  }).join('');
  const userRows = store.listUsers().map((u) => `<tr><td>${esc(u.name)}</td><td><code>${dashed(u.uuid)}</code></td><td>${fmt(u.acceptedAt)}</td>
    <td>${u.revoked ? 'revoked' : 'validated'}</td><td><form method="post" action="/admin/user/${u.uuid}/${u.revoked ? 'restore' : 'revoke'}">${csrfField(req)}
    <button class="btn sm ${u.revoked ? 'ghost' : 'danger'}">${u.revoked ? 'Restore' : 'Revoke access'}</button></form></td></tr>`).join('');
  res.send(page('Admin', `<div class="card"><h1>Create invite</h1>
    <form method="post" action="/admin/invite">${csrfField(req)}<div class="row">
      <div><label>Label (who is it for?)</label><input name="label" maxlength="80"></div>
      <div><label>Max uses</label><input name="maxUses" type="number" min="1" max="1000" value="1"></div>
      <div><label>Expires in (days, blank = never)</label><input name="days" type="number" min="1" max="365" value="7"></div>
      <div><button class="btn" type="submit">Create</button></div></div></form></div>
    <div class="card"><h2>Invites</h2><table><tr><th>Label</th><th>Used</th><th>Expires</th><th>Status</th><th></th></tr>${invRows || '<tr><td colspan=5 class="mut">None yet</td></tr>'}</table></div>
    <div class="card"><h2>Validated players</h2><table><tr><th>Name</th><th>UUID</th><th>Accepted ToS</th><th>Status</th><th></th></tr>${userRows || '<tr><td colspan=5 class="mut">None yet</td></tr>'}</table></div>
    <p class="mut"><a href="/admin/logout">Sign out</a></p>`, { wide: true }));
});

app.post('/admin/invite', adminOnly, checkCsrf, (req, res) => {
  const maxUses = Math.min(1000, Math.max(1, parseInt(req.body.maxUses, 10) || 1));
  const days = parseInt(req.body.days, 10);
  const inv = store.createInvite({ label: String(req.body.label || '').slice(0, 80), maxUses, expiresInDays: days > 0 ? Math.min(days, 365) : null });
  res.redirect(`/admin/invite/${inv.id}`);
});

app.get('/admin/invite/:id', adminOnly, async (req, res) => {
  const inv = store.getInvite(req.params.id);
  if (!inv) return res.sendStatus(404);
  const url = `${PUBLIC_URL}/i/${inv.token}`;
  const svg = await QRCode.toString(url, { type: 'svg', margin: 1, errorCorrectionLevel: 'M' });
  res.send(page('Invite', `<div class="card"><h1>${esc(inv.label) || 'Invite'}</h1>
    <div class="qr">${svg}</div><p><code>${esc(url)}</code></p>
    <p class="mut">${inv.uses}/${inv.maxUses} used · expires ${fmt(inv.expiresAt)}</p>
    <p class="noprint"><button class="btn" onclick="window.print()">Print / display</button> <a class="btn ghost" href="/admin">Back</a></p></div>`));
});

app.post('/admin/invite/:id/revoke', adminOnly, checkCsrf, (req, res) => { store.revokeInvite(req.params.id); res.redirect('/admin'); });
app.post('/admin/user/:uuid/:action', adminOnly, checkCsrf, (req, res) => {
  if (isUuid(req.params.uuid) && ['revoke', 'restore'].includes(req.params.action)) {
    store.setUserRevoked(req.params.uuid, req.params.action === 'revoke');
  }
  res.redirect('/admin');
});
app.get('/admin/logout', (req, res) => { req.session = null; res.redirect('/'); });

app.listen(PORT, () => console.log(`MineGate portal on ${PUBLIC_URL} (port ${PORT})`));
