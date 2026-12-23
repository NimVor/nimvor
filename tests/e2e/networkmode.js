// End-to-end test of Server → Network access in a real browser against the dev instance: the page opens without script
// or CSP errors, is in the Server menu, and says plainly when the panel's Nginx site is not there to change (the dev
// instance has no panel site); no change is offered then.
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
    await page.goto(BASE + '/server/network');
    await must(page.locator('aside a[href="/server/network"], nav a[href="/server/network"]').count().then(n => n > 0), 'no "Network access" entry in the sidebar');
    step('Network access is in the Server menu');
    const text = await page.textContent('main');
    await must(Promise.resolve(/Network access/.test(await page.title() + text)), 'the page has no title');
    await must(Promise.resolve(/is not served over HTTPS by Nginx|How the panel is reached now/.test(text)), 'the page says neither how the panel is reached nor why it cannot be changed');
    if (/is not served over HTTPS/.test(text)) {
      await must(page.locator('button:has-text("Preview the change")').count().then(n => n === 0), 'a change is offered although there is no panel site');
      step('without a panel site, no change is offered and the reason is given');
    } else {
      await page.check('#nm-localhost');
      await Promise.all([page.waitForNavigation(), page.click('button:has-text("Preview the change")')]);
      await must(page.textContent('#plan').then(t => /What the change would do/.test(t)), 'no preview');
      step('the preview shows what would change');
    }
    await page.screenshot({ path: (process.env.E2E_OUT || '/tmp') + '/networkmode.png', fullPage: true });
    if (errors.length) { throw new Error('script/CSP errors:\n' + errors.join('\n')); }
    console.log('OK network mode');
  } catch (e) {
    await page.screenshot({ path: (process.env.E2E_OUT || '/tmp') + '/networkmode-fail.png', fullPage: true }).catch(() => {});
    console.error('FAIL', e.message);
    process.exitCode = 1;
  } finally {
    await browser.close();
  }
})();
