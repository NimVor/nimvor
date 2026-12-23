// End-to-end test of Server → Sleep and recovery in a real browser against the dev instance: the page opens without
// script or CSP errors, is in the Server menu, says what recovery does and that it is off by default.
const { chromium } = require('playwright');
const BASE = process.env.E2E_BASE || 'http://127.0.0.1:8095';

(async () => {
  const browser = await chromium.launch();
  const page = await (await browser.newContext({ viewport: { width: 1300, height: 900 } })).newPage();
  const errors = [];
  page.on('pageerror', e => errors.push('pageerror: ' + e.message + ' (' + page.url() + ')'));
  page.on('console', m => { if (m.type() === 'error' && !/status of 4/.test(m.text())) errors.push('console: ' + m.text().slice(0, 200)); });
  const step = (s) => console.log('STEP', s);
  const must = async (cond, what) => { if (!(await cond)) { throw new Error(what); } };
  try {
    await page.goto(BASE + '/login');
    await page.fill('#username', 'admin'); await page.fill('#password', 'dev-password-change-me');
    await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
    await page.goto(BASE + '/server/recovery');
    await must(page.locator('aside a[href="/server/recovery"], nav a[href="/server/recovery"]').count().then(n => n > 0), 'no "Sleep and recovery" entry in the sidebar');
    step('Sleep and recovery is in the Server menu');
    const text = await page.textContent('main');
    await must(Promise.resolve(/Automatic recovery/.test(text) && /at most three restarts/.test(text) && /never SSH/.test(text)), 'the page does not say what recovery does');
    await must(Promise.resolve(/Status: off/.test(text.replace(/\s+/g, ' '))), 'recovery is not off by default');
    step('the page says what recovery does, and it is off by default');
    await must(page.locator('button:has-text("Turn on automatic recovery")').count().then(n => n === 1), 'no switch to turn it on');
    await page.screenshot({ path: (process.env.E2E_OUT || '/tmp') + '/recovery.png', fullPage: true });
    if (errors.length) { throw new Error('script/CSP errors:\n' + errors.join('\n')); }
    console.log('OK recovery');
  } catch (e) {
    await page.screenshot({ path: (process.env.E2E_OUT || '/tmp') + '/recovery-fail.png', fullPage: true }).catch(() => {});
    console.error('FAIL', e.message);
    process.exitCode = 1;
  }
  await browser.close();
})();
