/**
 * Blexchat end-to-end suite, for a staging (test) environment.
 *
 * One new customer goes through the whole product in a real browser, the way a
 * person would: sign up by email link, connect Instagram, answer the survey,
 * pay for a plan, build an automation, receive a comment, see it in the inbox,
 * reply from the inbox, then sign out and back in.
 *
 * The back end must run with test drivers, so nothing reaches Meta or Stripe:
 *   APP_ENV=staging                  (anything but production)
 *   AUTH_EXPOSE_LOGIN_LINKS=true     (the "check your email" page shows the link)
 *   INSTAGRAM_DRIVER=fake  MESSAGING_DRIVER=fake  CHANNEL_OAUTH_DRIVER=fake
 *   PAYMENT_DRIVER=fake  ANTHROPIC_DRIVER=fake
 * The front end is the client site built with VITE_API_URL pointing at that back end.
 *
 * Run (needs Node 20+ and the `playwright` package with Chromium):
 *   E2E_SITE_URL=https://<front end> E2E_API_URL=https://<back end> node --test tests/E2E/blexchat.e2e.js
 * Optional: E2E_HEADED=1 to watch, E2E_SHOTS=<dir> for screenshots (default ./e2e-shots).
 * A JUnit report for CI: add --test-reporter=junit --test-reporter-destination=e2e.xml
 */
const { describe, it, before, after } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('playwright');

const SITE = (process.env.E2E_SITE_URL || '').replace(/\/$/, '');
const API = (process.env.E2E_API_URL || '').replace(/\/$/, '');
const SHOTS = process.env.E2E_SHOTS || path.join(process.cwd(), 'e2e-shots');
const PRODUCTION_HOSTS = ['blexchat-production-ewv0u6.laravel.cloud', 'blexchat-website.vercel.app'];
const STEP_TIMEOUT = 20_000;

/** The customer this run creates; the address is unique so runs never collide. */
const run = Date.now().toString(36);
const customer = { email: `e2e-${run}@example.test`, commenter: `e2e_fan_${run}`, keyword: `PRICE${run.slice(-4).toUpperCase()}` };
customer.dm = `Hi! Here is the price list (${run}):`;
customer.link = `https://example.com/prices-${run}`;
customer.reply = `Thanks for asking, test reply ${run}`;
customer.automation = `E2E price list ${run}`;
const state = { linkSentAt: 0, token: null, channelId: null, automationId: null, conversationId: null };

let browser;
let context;
let page;
const pageErrors = [];

async function api(method, route, body) {
  const res = await fetch(`${API}/api/v1/${route}`, {
    method,
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      ...(state.token ? { Authorization: `Bearer ${state.token}` } : {}),
    },
    body: body ? JSON.stringify(body) : undefined,
  });
  const text = await res.text();
  let json = null;
  try { json = JSON.parse(text); } catch { /* not JSON */ }
  return { status: res.status, json, text };
}

/** Runs one step; on failure keeps a screenshot named after it, then fails the step. */
async function step(name, body) {
  try {
    await body();
  } catch (error) {
    fs.mkdirSync(SHOTS, { recursive: true });
    const file = path.join(SHOTS, `${name.replace(/[^a-z0-9]+/gi, '-')}.png`);
    await page?.screenshot({ path: file, fullPage: true }).catch(() => {});
    error.message += `\n  at ${page?.url()}\n  screenshot: ${file}`;
    throw error;
  }
}

async function readToken() {
  return page.evaluate(() => window.localStorage.getItem('blexchat:token'));
}

before(async () => {
  assert.ok(SITE && API, 'Set E2E_SITE_URL and E2E_API_URL.');
  for (const url of [SITE, API]) {
    assert.ok(!PRODUCTION_HOSTS.includes(new URL(url).host), `Refusing to run against production (${url}).`);
  }
  // Read-only first: a back end with real payments is not a test environment, whatever its address.
  const health = await api('GET', 'health');
  assert.equal(health.json?.checks?.payments, 'fake', `The back end does not run the test payment driver (health: ${health.text.slice(0, 200)}).`);
  // Only a test environment hands out the sign-in link; stop early anywhere else.
  const probe = await api('POST', 'auth/email-link', { email: `e2e-probe-${run}@example.test` });
  assert.equal(probe.status, 202, `email-link answered ${probe.status}: ${probe.text.slice(0, 200)}`);
  assert.ok(probe.json?.data?.dev_token, 'The back end does not expose test sign-in links (AUTH_EXPOSE_LOGIN_LINKS); this is not a test environment.');

  browser = await chromium.launch({ headless: !process.env.E2E_HEADED });
  context = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: 'en-US' });
  context.setDefaultTimeout(STEP_TIMEOUT);
  page = await context.newPage();
  page.on('pageerror', (e) => pageErrors.push(e.message));
});

after(async () => {
  await browser?.close();
});

describe('A new customer, from sign-up to a reply in the inbox', () => {
  it('signs up with an email link', () => step('sign-up', async () => {
    await page.goto(`${SITE}/signup`);
    await page.locator('input[type=email]').fill(customer.email);
    await page.getByRole('button', { name: /continue with email/i }).click();
    await page.waitForURL(/\/verify\?email=/);
    state.linkSentAt = Date.now();
    await page.locator('a[href*="/verify/confirm?token="]').click();
    await page.waitForURL(/\/onboarding\/channel/);
    state.token = await readToken();
    assert.ok(state.token, 'No session token after the email link.');
    const me = await api('GET', 'auth/me');
    assert.equal(me.status, 200);
    assert.equal(me.json.data.email, customer.email);
  }));

  it('connects Instagram', () => step('connect-instagram', async () => {
    await page.getByRole('link', { name: /^instagram/i }).click();
    await page.getByRole('button', { name: /connect via meta/i }).click();
    // The test driver's stand-in for Meta's consent screen.
    await page.getByRole('button', { name: /allow — professional account/i }).click();
    await page.waitForURL(/\/onboarding\/connected/);
    await page.getByRole('heading', { name: /instagram is connected/i }).waitFor();
    const channels = await api('GET', 'channels');
    const instagram = channels.json.data.find((c) => c.platform === 'instagram');
    assert.ok(instagram, 'Instagram is missing from GET /channels.');
    state.channelId = instagram.id;
  }));

  it('answers the survey', () => step('survey', async () => {
    await page.getByRole('link', { name: /^continue/i }).click();
    await page.waitForURL(/\/onboarding\/about/);
    for (let screen = 0; screen < 10 && page.url().includes('/onboarding/about'); screen++) {
      const heading = await page.locator('h1').first().innerText();
      await page.locator('label.sv-opt').first().click();
      await page.locator('button.sv-next').click();
      await page.waitForFunction((h) => !location.pathname.includes('/onboarding/about') || document.querySelector('h1')?.innerText !== h, heading);
    }
    await page.waitForURL(/\/onboarding\/plans/);
    const onboarding = await api('GET', 'onboarding');
    assert.ok(onboarding.json.data.survey_completed_at, 'The survey answers were not saved.');
  }));

  it('pays for a plan through the checkout', () => step('checkout', async () => {
    await page.getByRole('button', { name: /^choose /i }).first().click();
    const dialog = page.getByRole('dialog');
    await dialog.waitFor();
    await dialog.getByText(/^business$/i).click();
    await dialog.getByRole('button', { name: /continue to payment/i }).click();
    // The test driver's stand-in for Stripe's payment page: no card is charged.
    await page.waitForURL(/\/payments\/fake\//);
    await page.getByRole('button', { name: /pay \(test\)/i }).click();
    await page.waitForURL((url) => url.href.startsWith(SITE));
    await page.getByText(/welcome to business/i).first().waitFor();
    const subscription = await api('GET', 'subscription');
    assert.equal(subscription.json.data.plan.id, 'business');
    assert.equal(subscription.json.data.status, 'active');
    assert.equal(subscription.json.data.paid_by_card, true);
  }));

  it('builds a comment automation and starts it', () => step('automation', async () => {
    await page.goto(`${SITE}/app`);
    await page.getByText(/comment to dm/i).first().click();
    const next = page.getByRole('button', { name: /^next/i });

    // 1 of 4: the post (the newest one is picked already).
    await page.waitForURL(/\/onboarding\/automation\/post/);
    await page.getByRole('heading', { name: /pick a post/i }).waitFor();
    await next.click();

    // 2 of 4: the word that triggers it.
    const words = page.locator('.wz-words input');
    await words.fill(customer.keyword);
    await words.press('Enter');
    await page.locator('.wz-words').getByText(customer.keyword, { exact: false }).first().waitFor();
    await next.click();

    // 3 of 4: the opening DM, with its button.
    await page.waitForURL(/\/onboarding\/automation\/message/);
    await page.locator('textarea').first().fill(customer.dm);
    await next.click();

    // 4 of 4: the link behind the button.
    await page.waitForURL(/\/onboarding\/automation\/link/);
    await page.getByRole('button', { name: /^add a link$/i }).click();
    const linkDialog = page.getByRole('dialog');
    await linkDialog.locator('input[type=url]').fill(customer.link);
    await linkDialog.getByRole('button', { name: /save link/i }).click();
    await linkDialog.waitFor({ state: 'hidden' });
    await page.getByRole('button', { name: /^review/i }).click();

    // Review, name it, go live.
    await page.waitForURL(/\/onboarding\/automation\/review/);
    await page.getByRole('heading', { name: /ready to go live/i }).waitFor();
    await page.getByLabel(/automation name/i).fill(customer.automation);
    // The review screen ignores clicks for its first 0.7 s, so a double click on Review cannot go live.
    await page.waitForTimeout(900);
    await page.getByRole('button', { name: /^go live/i }).click();
    await page.waitForURL(/\/app\/automation\/\d+/);
    state.automationId = Number(page.url().match(/\/app\/automation\/(\d+)/)[1]);

    const automation = await api('GET', `automations/${state.automationId}`);
    assert.equal(automation.status, 200);
    const saved = automation.json.data;
    assert.equal(saved.name, customer.automation);
    assert.equal(saved.active, true);
    assert.equal(saved.channel_id, state.channelId);
    assert.ok(saved.keywords.includes(customer.keyword), `keywords: ${saved.keywords}`);
    const dm = saved.actions.find((a) => a.type === 'send_dm_with_button');
    assert.equal(dm?.message, customer.dm);
    assert.equal(dm?.button_url, customer.link);
  }));

  it('answers a comment with the keyword by a DM that carries the link',() => step('comment', async () => {
    // A follower comments on the post; the test driver feeds it through the same handling as Instagram's webhook.
    const event = await api('POST', `channels/${state.channelId}/test-events`, {
      type: 'comment',
      text: `${customer.keyword.toLowerCase()} please`,
      from: customer.commenter,
    });
    assert.equal(event.status, 201, event.text.slice(0, 300));
    assert.equal(event.json.data.automation_id, state.automationId, 'The comment did not run this automation.');
    state.conversationId = event.json.data.conversation_id;
    assert.ok(state.conversationId, 'No conversation was opened for the commenter.');

    const thread = await api('GET', `conversations/${state.conversationId}/messages`);
    assert.equal(thread.status, 200);
    const sent = thread.json.data.find((m) => m.direction === 'outbound' && m.automated);
    assert.ok(sent, 'The automation sent no DM.');
    assert.equal(sent.automation_id, state.automationId);
    assert.equal(sent.content, customer.dm);
    assert.equal(sent.button?.url, customer.link);

    const automation = await api('GET', `automations/${state.automationId}`);
    assert.ok(automation.json.data.runs >= 1, `runs: ${automation.json.data.runs}`);
  }));

  it('shows the conversation in the inbox and sends a reply from there', () => step('inbox', async () => {
    await page.goto(`${SITE}/app/inbox`);
    await page.getByText(customer.commenter).first().click();
    await page.waitForURL(new RegExp(`[?&]c=${state.conversationId}\\b`));
    // The thread holds the comment and the automation's DM with its button.
    await page.getByText(`${customer.keyword.toLowerCase()} please`).first().waitFor();
    await page.getByText(customer.dm).last().waitFor();

    const composer = page.getByPlaceholder(new RegExp(`reply to ${customer.commenter}`, 'i'));
    await composer.fill(customer.reply);
    await page.getByRole('button', { name: /^send$/i }).click();
    await page.getByText(customer.reply).last().waitFor();
    await assert.doesNotReject(composer.waitFor({ state: 'visible' }));
    assert.equal(await composer.inputValue(), '', 'The composer kept the text after sending.');

    const thread = await api('GET', `conversations/${state.conversationId}/messages`);
    const reply = thread.json.data.find((m) => m.direction === 'outbound' && !m.automated && m.content === customer.reply);
    assert.ok(reply, 'The reply is not in the conversation on the server.');
  }));

  it('signs out and back in with a new email link', () => step('sign-in', async () => {
    const logout = await api('POST', 'auth/logout');
    assert.ok([200, 204].includes(logout.status), `logout: ${logout.status}`);
    await page.evaluate(() => window.localStorage.removeItem('blexchat:token'));
    state.token = null;

    await page.goto(`${SITE}/app`);
    await page.waitForURL((url) => !url.pathname.startsWith('/app'));
    await page.goto(`${SITE}/signin`);
    await page.locator('input[type=email]').fill(customer.email);
    // One address gets a new link 59 s after the last one at the earliest.
    await page.waitForTimeout(Math.max(0, state.linkSentAt + 61_000 - Date.now()));
    await page.getByRole('button', { name: /email me a sign-in link/i }).click();
    await page.waitForURL(/\/verify\?email=/);
    await page.locator('a[href*="/verify/confirm?token="]').click();
    await page.waitForURL(/\/app(\/|\?|$)/);
    state.token = await readToken();
    const me = await api('GET', 'auth/me');
    assert.equal(me.json.data.email, customer.email);
    // The same account: its automation and paid plan are still there.
    const automation = await api('GET', `automations/${state.automationId}`);
    assert.equal(automation.status, 200);
    const subscription = await api('GET', 'subscription');
    assert.equal(subscription.json.data.plan.id, 'business');
  }));

  it('fits a phone screen in Arabic on every app page', () => step('phone-arabic', async () => {
    const phone = await browser.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, deviceScaleFactor: 1 });
    phone.setDefaultTimeout(STEP_TIMEOUT);
    await phone.addInitScript((token) => {
      window.localStorage.setItem('blexchat:token', token);
      window.localStorage.setItem('blexchat:lang', 'ar');
    }, state.token);
    const screen = await phone.newPage();
    screen.on('pageerror', (e) => pageErrors.push(`[390 ar] ${e.message}`));
    const pages = ['/app', '/app/automation', `/app/automation/${state.automationId}`, '/app/inbox', '/app/contacts', '/app/settings'];
    const problems = [];
    for (const route of pages) {
      await screen.goto(`${SITE}${route}`);
      await screen.waitForLoadState('networkidle');
      const found = await screen.evaluate(() => ({
        dir: document.documentElement.dir,
        overflow: document.documentElement.scrollWidth - window.innerWidth,
        signedOut: location.pathname.startsWith('/signin'),
      }));
      if (found.signedOut) problems.push(`${route}: sent to sign-in`);
      if (found.dir !== 'rtl') problems.push(`${route}: dir=${found.dir}`);
      if (found.overflow > 1) problems.push(`${route}: ${found.overflow}px wider than the screen`);
      fs.mkdirSync(SHOTS, { recursive: true });
      await screen.screenshot({ path: path.join(SHOTS, `phone-ar${route.replace(/\//g, '-')}.png`) });
    }
    await phone.close();
    assert.deepEqual(problems, []);
  }));

  it('raised no JavaScript errors on any page', () => {
    assert.deepEqual(pageErrors, []);
  });
});
