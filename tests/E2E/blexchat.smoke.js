/**
 * Blexchat smoke test: safe to run on production.
 *
 * It only reads. It creates no account, sends no email, takes no payment and
 * calls no automation. Requests that would change something are sent unsigned
 * or invalid on purpose, and the test checks that the server refuses them.
 *
 * Run (needs Node 20+ and the `playwright` package with Chromium):
 *   node --test tests/E2E/blexchat.smoke.js
 * Defaults to production; point it elsewhere with SMOKE_SITE_URL and SMOKE_API_URL.
 * SMOKE_SHOTS=<dir> saves a screenshot of each page (default: none).
 */
const { describe, it, before, after } = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');
const { chromium } = require('playwright');

const SITE = (process.env.SMOKE_SITE_URL || 'https://blexchat-website.vercel.app').replace(/\/$/, '');
const API = (process.env.SMOKE_API_URL || 'https://blexchat-production-ewv0u6.laravel.cloud').replace(/\/$/, '');
const SHOTS = process.env.SMOKE_SHOTS || '';
const PAGES = ['/', '/pricing', '/solutions/e-commerce', '/help', '/legal/privacy', '/signup', '/signin', '/this-page-does-not-exist'];
const WIDTHS = [1440, 390];
const LANGS = ['en', 'ar'];

const api = (p, init = {}) => fetch(API + p, { redirect: 'manual', ...init, headers: { Accept: 'application/json', ...(init.headers || {}) } });
const post = (p, body = {}, headers = {}) => api(p, { method: 'POST', body: JSON.stringify(body), headers: { 'Content-Type': 'application/json', ...headers } });

describe('API', () => {
  it('health answers, with the database and cache up', async () => {
    const res = await api('/api/v1/health');
    assert.equal(res.status, 200);
    const { status, checks } = await res.json();
    console.log(`  health: ${status} ${JSON.stringify(checks)}`);
    assert.equal(checks.database, true, 'database');
    assert.equal(checks.cache, true, 'cache');
  });

  it('plans and pricing load', async () => {
    const plans = await (await api('/api/v1/plans')).json();
    assert.ok(plans.data.length >= 2, 'at least two plans');
    assert.equal((await api('/api/v1/pricing')).status, 200);
    assert.equal((await api('/api/v1/solutions')).status, 200);
  });

  it('Google sign-in hands out a Google link', async () => {
    const res = await api('/api/v1/auth/google');
    assert.equal(res.status, 200);
    assert.match((await res.json()).data.url, /^https:\/\/accounts\.google\.com\//);
  });

  it('the email sign-in link refuses an invalid address (nothing is sent)', async () => {
    const res = await post('/api/v1/auth/email-link', { email: 'not-an-email' });
    assert.equal(res.status, 422);
  });
});

describe('Security boundaries', () => {
  it('account endpoints need a sign-in', async () => {
    for (const p of ['/api/v1/auth/me', '/api/v1/subscription', '/api/v1/conversations']) {
      assert.equal((await api(p)).status, 401, p);
    }
    assert.equal((await post('/api/v1/checkout/session', { plan: 'pro' })).status, 401, 'checkout session');
  });

  it('unsigned webhooks are refused', async () => {
    assert.equal((await post('/api/v1/webhooks/stripe')).status, 400, 'stripe');
    for (const p of ['instagram', 'tiktok', 'messenger', 'whatsapp']) {
      assert.equal((await post(`/api/v1/webhooks/${p}`)).status, 403, p);
    }
  });

  it('the Instagram webhook check refuses a wrong verify token', async () => {
    const res = await api('/api/v1/webhooks/instagram?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=1');
    assert.equal(res.status, 403);
  });

  it('API docs and Telescope are hidden, the admin login is up', async () => {
    assert.equal((await api('/docs/api')).status, 404);
    assert.equal((await api('/telescope')).status, 404);
    assert.equal((await fetch(API + '/admin/login')).status, 200);
  });

  it('CORS allows the client site and no one else', async () => {
    const preflight = (origin) => api('/api/v1/plans', { method: 'OPTIONS', headers: { Origin: origin, 'Access-Control-Request-Method': 'GET' } });
    assert.equal((await preflight(SITE)).headers.get('access-control-allow-origin'), SITE);
    assert.equal((await preflight('https://evil.example')).headers.get('access-control-allow-origin'), null);
  });

  it('plain http moves to https', async () => {
    const res = await fetch(API.replace(/^https:/, 'http:') + '/up', { redirect: 'manual' });
    assert.ok([301, 302, 307, 308].includes(res.status), `status ${res.status}`);
  });
});

describe('Client site', () => {
  let browser;
  before(async () => { browser = await chromium.launch(); });
  after(async () => { await browser?.close(); });

  for (const lang of LANGS) {
    for (const width of WIDTHS) {
      it(`${lang} at ${width}px: ${PAGES.length} pages load cleanly`, async () => {
        const context = await browser.newContext({ viewport: { width, height: 900 }, reducedMotion: 'reduce' });
        const problems = [];
        let apiCalls = 0;
        for (const p of PAGES) {
          const page = await context.newPage();
          page.on('pageerror', (e) => problems.push(`${p} error: ${String(e.message).slice(0, 120)}`));
          page.on('response', (res) => {
            const url = res.url();
            if (url.startsWith(API)) apiCalls++;
            if (res.status() >= 400 && (url.startsWith(API) || url.startsWith(SITE))) problems.push(`${p} ${res.status()} ${url.replace(/^https?:\/\//, '').slice(0, 100)}`);
          });
          await page.goto(`${SITE}${p}?lang=${lang}`, { waitUntil: 'networkidle', timeout: 45_000 });
          const info = await page.evaluate(() => ({ sw: document.documentElement.scrollWidth, cw: document.documentElement.clientWidth, dir: document.documentElement.dir }));
          if (info.sw > info.cw + 1) problems.push(`${p} scrolls sideways (${info.sw} > ${info.cw})`);
          if (lang === 'ar' && info.dir !== 'rtl') problems.push(`${p} dir=${info.dir || 'none'}`);
          if (SHOTS) await page.screenshot({ path: path.join(SHOTS, `${lang}-${width}${p.replace(/\//g, '-') || '-home'}.png`) });
          await page.close();
        }
        await context.close();
        assert.ok(apiCalls > 0, `the site called no API at ${API}`);
        assert.deepEqual(problems, []);
      });
    }
  }

  it('sign-in offers Google and the email link', async () => {
    const page = await browser.newPage();
    await page.goto(`${SITE}/signin?lang=en`, { waitUntil: 'networkidle' });
    await page.getByRole('button', { name: /email me a sign-in link/i }).waitFor({ timeout: 10_000 });
    assert.ok(await page.getByText(/google/i).count() > 0, 'no Google option');
    await page.close();
  });
});
