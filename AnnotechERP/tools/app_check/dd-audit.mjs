// Dropdown search audit (user, 2026-12-08: "a dropdown searched, then an option clicked, is not picked").
// For every screen given (and every tab of it), each searchable dropdown is opened, the search box gets
// a middle option's label, that option is clicked, and the trigger is read back: picked or not.
// usage: node dd-audit.mjs <outdir> <path> [<path> …]
import fs from 'node:fs';
import { createRequire } from 'node:module';
const require = createRequire('C:/wamp64/www/machinery-maintenance/frontend/package.json');
const { chromium } = require('@playwright/test');

const [outdir, ...paths] = process.argv.slice(2);
const envFile = 'C:/wamp64/www/machinery-maintenance/.annotech-erp-audit.env';
const env = fs.existsSync(envFile)
  ? Object.fromEntries(fs.readFileSync(envFile, 'utf8').split(/\r?\n/).map((l) => l.match(/^\s*([A-Z_]+)\s*=\s*(.*)$/)).filter(Boolean).map((m) => [m[1], m[2].replace(/^["']|["']$/g, '')]))
  : {};
const base = env.APP_URL || 'http://localhost:3010';
fs.mkdirSync(outdir, { recursive: true });

const browser = await chromium.launch();
const page = await (await browser.newContext({ viewport: { width: 1600, height: 1000 } })).newPage();
const settle = async (ms = 1500) => { await page.waitForLoadState('networkidle', { timeout: 90000 }).catch(() => {}); await page.waitForTimeout(ms); };

await page.goto(`${base}/login`, { timeout: 120000 });
await page.locator('form input:not([type=password]):not([type=hidden]):not([type=checkbox])').first().fill(env.APP_USER || 'owner@delta.test');
await page.locator('form input[type=password]').first().fill(env.APP_PASS || 'password123');
await page.locator('form button[type=submit]').first().click();
await page.waitForURL((u) => u.pathname !== '/login', { timeout: 180000, waitUntil: 'commit' });
await settle();

const results = [];
const log = (r) => { results.push(r); console.log(JSON.stringify(r)); };

async function auditPage(url) {
  if (!(await open(url))) { log({ url, result: 'ERROR', error: 'page did not open' }); return 0; }
  await page.waitForTimeout(500);
  const triggers = page.locator('[data-slot=select-trigger]:visible');
  const n = await triggers.count();
  for (let i = 0; i < n; i++) {
    const t = page.locator('[data-slot=select-trigger]:visible').nth(i);
    if (await t.isDisabled().catch(() => true)) continue;
    const name = (await t.getAttribute('aria-label')) || (await t.evaluate((el) => el.closest('label, div')?.querySelector('label, span')?.textContent?.trim() || '')).slice(0, 40);
    try {
      await t.click({ timeout: 8000 });
      await page.waitForTimeout(600);
      const box = page.locator('[role=listbox][data-open]').last();
      const search = box.locator('input').first();
      const hasSearch = await search.isVisible().catch(() => false);
      const labels = await box.locator('[role=option]:visible').allInnerTexts();
      const clean = labels.map((l) => l.trim()).filter((l) => l && l !== '—' && !/^all\b/i.test(l));
      if (!hasSearch || clean.length < 2) {
        await page.keyboard.press('Escape');
        log({ url, i, name, search: hasSearch, options: labels.length, result: 'skip' });
        continue;
      }
      const target = clean[Math.floor(clean.length / 2)];
      await search.fill(target.slice(0, Math.min(target.length, 12)));
      await page.waitForTimeout(500);
      const before = page.url();
      const esc = target.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
      const exact = new RegExp('^\\s*' + esc + '\\s*$');
      await box.locator('[role=option]:visible').filter({ hasText: exact }).first().click({ timeout: 8000 });
      // A pick that opens another page (a role, a user) takes a while in development: wait for the address to change.
      await page.waitForURL((u) => u.href !== before, { timeout: 30000 }).catch(() => {});
      if (page.url() !== before) await settle(1500);
      else await page.waitForTimeout(1500);
      const after = page.url();
      const shown = (await page.locator('[data-slot=select-trigger]:visible').nth(i).innerText().catch(() => '')).trim();
      const ok = shown.includes(target.slice(0, 20)) || after !== before;
      log({ url, i, name, options: clean.length, target, shown: shown.slice(0, 60), navigated: after !== before, result: ok ? 'ok' : 'FAIL' });
      if (!ok) await page.screenshot({ path: `${outdir}/fail-${url.replace(/[^a-z0-9]+/gi, '_')}-${i}.png` });
      if (after !== before) { await page.goto(base + url, { timeout: 120000 }); await settle(2000); }
    } catch (e) {
      await page.keyboard.press('Escape').catch(() => {});
      log({ url, i, name, result: 'ERROR', error: e.message.split('\n')[0].slice(0, 120) });
    }
  }
  return n;
}

// A first visit after a cache wipe compiles the page (minutes in development): retry, and never stop the run.
async function open(url) {
  for (let k = 0; k < 3; k++) {
    try { await page.goto(base + url, { timeout: 180000 }); await settle(2000); return true; } catch { /* again */ }
  }
  return false;
}

for (const p of paths) {
  if (!(await open(p))) { log({ url: p, result: 'ERROR', error: 'page did not open' }); continue; }
  // The screen's tabs: links to the same path with ?tab=.
  const tabs = await page.evaluate((path) => [...new Set([...document.querySelectorAll('a[href]')].map((a) => new URL(a.href)).filter((u) => u.pathname === path && u.searchParams.get('tab')).map((u) => `${u.pathname}?tab=${u.searchParams.get('tab')}`))], p);
  for (const url of [p, ...tabs.filter((h) => !/tab=records$/.test(h))]) {
    const n = await auditPage(url);
    console.log(`# ${url}: ${n} dropdown(s)`);
  }
}
fs.writeFileSync(`${outdir}/results.json`, JSON.stringify(results, null, 1));
await browser.close();
