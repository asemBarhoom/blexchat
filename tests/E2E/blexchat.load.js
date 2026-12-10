/**
 * Blexchat load test, for a staging (test) environment. Node 20+, no packages.
 *
 * Four scenarios run one after another, each for a fixed time with a fixed number
 * of virtual users that send requests back to back:
 *   public    marketing reads: home, plans, pricing, solutions        (no sign-in)
 *   app       app reads: me, dashboard, automations, inbox, contacts  (one signed-in owner)
 *   login     "email me a sign-in link", at a steady rate under the 30/min per-IP limit
 *   webhooks  signed Instagram comment webhooks for a test channel, each one unique
 *
 * It stops before sending anything unless the back end runs the test payment driver
 * (GET /api/v1/health) and hands out test sign-in links, and it refuses the production hosts.
 *
 * Run:
 *   LOAD_API_URL=https://<staging back end> node tests/E2E/blexchat.load.js
 * Options (environment):
 *   LOAD_DURATION=60          seconds per scenario
 *   LOAD_USERS=20             virtual users for public, app and webhooks
 *   LOAD_LOGIN_PER_MIN=20     sign-in links per minute (the API allows 30 per minute per IP)
 *   LOAD_SCENARIOS=public,app,login,webhooks
 *   LOAD_INSTAGRAM_APP_SECRET the staging back end's INSTAGRAM_APP_SECRET (a test value, never
 *                             the real Meta secret); without it the webhooks scenario is skipped
 *   LOAD_REPORT=load-report.json   where the JSON summary goes
 * Pass: under 1% errors in every scenario and p95 under its target. Exit code 1 otherwise.
 */
const crypto = require('node:crypto');
const fs = require('node:fs');

const API = (process.env.LOAD_API_URL || '').replace(/\/$/, '');
const DURATION = Number(process.env.LOAD_DURATION || 60) * 1000;
const USERS = Number(process.env.LOAD_USERS || 20);
const LOGIN_PER_MIN = Number(process.env.LOAD_LOGIN_PER_MIN || 20);
const SCENARIOS = (process.env.LOAD_SCENARIOS || 'public,app,login,webhooks').split(',').map((s) => s.trim());
const SECRET = process.env.LOAD_INSTAGRAM_APP_SECRET || '';
const REPORT = process.env.LOAD_REPORT || 'load-report.json';
const PRODUCTION_HOSTS = ['blexchat-production-ewv0u6.laravel.cloud'];
const TIMEOUT_MS = 15_000;

/** p95 targets in milliseconds; a scenario passes under these with under 1% errors. */
const P95_TARGET = { public: 800, app: 1000, login: 1500, webhooks: 500 };
const MAX_ERROR_RATE = 0.01;

const run = Date.now().toString(36);

async function request(method, route, { token, body, headers = {}, raw } = {}) {
  const started = performance.now();
  try {
    const res = await fetch(`${API}/api/v1/${route}`, {
      method,
      headers: {
        Accept: 'application/json',
        ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}),
        ...(token ? { Authorization: `Bearer ${token}` } : {}),
        ...headers,
      },
      body: raw ?? (body !== undefined ? JSON.stringify(body) : undefined),
      signal: AbortSignal.timeout(TIMEOUT_MS),
    });
    const text = await res.text();
    return { status: res.status, ms: performance.now() - started, text };
  } catch (error) {
    return { status: error.name === 'TimeoutError' ? 'timeout' : 'network', ms: performance.now() - started, text: String(error) };
  }
}

function json(text) {
  try { return JSON.parse(text); } catch { return null; }
}

function percentile(sorted, p) {
  if (!sorted.length) return 0;
  return sorted[Math.min(sorted.length - 1, Math.ceil((p / 100) * sorted.length) - 1)];
}

/** Sends `next()` requests from `users` loops for the duration; or, with `perMinute`, at a steady rate. */
async function drive(name, next, { users = USERS, perMinute = null } = {}) {
  const results = [];
  const deadline = Date.now() + DURATION;
  if (perMinute) {
    const gap = 60_000 / perMinute;
    const pending = [];
    for (let at = Date.now(); at < deadline; at += gap) {
      await new Promise((r) => setTimeout(r, Math.max(0, at - Date.now())));
      pending.push(next().then((r) => results.push(r)));
    }
    await Promise.all(pending);
  } else {
    await Promise.all(Array.from({ length: users }, async () => {
      while (Date.now() < deadline) results.push(await next());
    }));
  }
  return summarize(name, results);
}

function summarize(name, results) {
  const ms = results.map((r) => r.ms).sort((a, b) => a - b);
  const statuses = {};
  for (const r of results) statuses[r.status] = (statuses[r.status] || 0) + 1;
  const errors = results.filter((r) => !(typeof r.status === 'number' && r.status < 400)).length;
  const summary = {
    scenario: name,
    requests: results.length,
    per_second: +(results.length / (DURATION / 1000)).toFixed(1),
    error_rate: results.length ? +(errors / results.length).toFixed(4) : 1,
    statuses,
    ms: {
      p50: Math.round(percentile(ms, 50)),
      p95: Math.round(percentile(ms, 95)),
      p99: Math.round(percentile(ms, 99)),
      max: Math.round(ms.at(-1) ?? 0),
    },
    p95_target: P95_TARGET[name],
  };
  summary.pass = results.length > 0 && summary.error_rate < MAX_ERROR_RATE && summary.ms.p95 <= summary.p95_target;
  const sample = results.find((r) => !(typeof r.status === 'number' && r.status < 400));
  if (sample) summary.first_error = `${sample.status}: ${sample.text.slice(0, 200)}`;
  return summary;
}

async function guard() {
  if (!API) throw new Error('Set LOAD_API_URL.');
  if (PRODUCTION_HOSTS.includes(new URL(API).host)) throw new Error(`Refusing to load-test production (${API}).`);
  const health = json((await request('GET', 'health')).text);
  if (health?.checks?.payments !== 'fake') {
    throw new Error(`The back end does not run the test payment driver, so it is not a test environment (health: ${JSON.stringify(health)}).`);
  }
}

/** One owner with a test Instagram channel, made through the API with the test drivers. */
async function setUpOwner() {
  const email = `load-${run}@example.test`;
  const sent = json((await request('POST', 'auth/email-link', { body: { email } })).text);
  const devToken = sent?.data?.dev_token;
  if (!devToken) throw new Error('The back end does not expose test sign-in links (AUTH_EXPOSE_LOGIN_LINKS); not a test environment.');
  const session = json((await request('POST', 'auth/email-link/verify', { body: { token: devToken } })).text);
  const token = session?.data?.access_token;
  if (!token) throw new Error(`Sign-in failed: ${JSON.stringify(session).slice(0, 200)}`);

  const me = json((await request('GET', 'auth/me', { token })).text).data;
  const authorize = json((await request('GET', 'channels/instagram/authorize', { token })).text);
  const state = new URL(authorize.data.url).searchParams.get('state');
  // The test driver's consent page answers "business-<owner id>"; its account id is "fake-<owner id>".
  const connected = await request('POST', 'channels/instagram', { token, body: { code: `business-${me.id}`, state } });
  if (connected.status >= 400) throw new Error(`Connecting the test Instagram failed: ${connected.status} ${connected.text.slice(0, 200)}`);
  const channel = json((await request('GET', 'channels', { token })).text).data.find((c) => c.platform === 'instagram');
  return { email, token, userId: me.id, channelId: channel.id, accountId: `fake-${me.id}` };
}

async function main() {
  await guard();
  const owner = SCENARIOS.some((s) => s === 'app' || s === 'webhooks') ? await setUpOwner() : null;
  const summaries = [];
  const log = (s) => console.log(
    `${s.pass ? 'PASS' : 'FAIL'}  ${s.scenario.padEnd(9)} ${String(s.requests).padStart(6)} req  ${String(s.per_second).padStart(6)}/s  `
    + `errors ${(s.error_rate * 100).toFixed(2)}%  p50 ${s.ms.p50}  p95 ${s.ms.p95} (target ${s.p95_target})  p99 ${s.ms.p99}  max ${s.ms.max} ms  `
    + JSON.stringify(s.statuses) + (s.first_error ? `\n      first error: ${s.first_error}` : ''),
  );

  if (SCENARIOS.includes('public')) {
    const routes = ['home', 'plans', 'pricing', 'solutions', 'help', 'checkout'];
    let i = 0;
    summaries.push(await drive('public', () => request('GET', routes[i++ % routes.length])));
    log(summaries.at(-1));
  }

  if (SCENARIOS.includes('app')) {
    const routes = ['auth/me', 'dashboard', 'automations', 'conversations', 'channels', 'contacts', 'subscription', 'stats/overview'];
    let i = 0;
    summaries.push(await drive('app', () => request('GET', routes[i++ % routes.length], { token: owner.token })));
    log(summaries.at(-1));
  }

  if (SCENARIOS.includes('login')) {
    let i = 0;
    summaries.push(await drive('login', () => request('POST', 'auth/email-link', { body: { email: `load-${run}-${i++}@example.test` } }), { perMinute: LOGIN_PER_MIN }));
    log(summaries.at(-1));
  }

  if (SCENARIOS.includes('webhooks')) {
    if (!SECRET) {
      console.log('SKIP  webhooks  set LOAD_INSTAGRAM_APP_SECRET to the staging back end\'s INSTAGRAM_APP_SECRET');
    } else {
      let i = 0;
      summaries.push(await drive('webhooks', () => {
        const n = i++;
        const raw = JSON.stringify({
          object: 'instagram',
          entry: [{
            id: owner.accountId,
            time: Math.floor(Date.now() / 1000),
            changes: [{
              field: 'comments',
              value: {
                id: `load_${run}_${n}`,
                text: `load test comment ${n}`,
                from: { id: `load-fan-${n % 500}`, username: `load_fan_${n % 500}` },
                media: { id: `fake-${owner.channelId}-post-1`, media_product_type: 'FEED' },
              },
            }],
          }],
        });
        const signature = 'sha256=' + crypto.createHmac('sha256', SECRET).update(raw).digest('hex');
        return request('POST', 'webhooks/instagram', { raw, headers: { 'Content-Type': 'application/json', 'X-Hub-Signature-256': signature } });
      }));
      log(summaries.at(-1));
    }
  }

  const report = { api: API, run, started_for_seconds: DURATION / 1000, users: USERS, login_per_minute: LOGIN_PER_MIN, owner: owner && { user_id: owner.userId, channel_id: owner.channelId }, summaries };
  fs.writeFileSync(REPORT, JSON.stringify(report, null, 2));
  console.log(`\nReport: ${REPORT}`);
  if (SCENARIOS.includes('webhooks') && SECRET) {
    console.log('After the run: the comments are handled by the queue worker. Check that the queue drains and that failed_jobs stays at 0.');
  }
  process.exitCode = summaries.length && summaries.every((s) => s.pass) ? 0 : 1;
}

main().catch((error) => {
  console.error(`STOPPED: ${error.message}`);
  process.exitCode = 2;
});
