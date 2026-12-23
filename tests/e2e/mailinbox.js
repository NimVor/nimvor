// End-to-end test of Server → Mail inbox in a real browser against the dev instance: the page opens without script or
// CSP errors, is in the Server menu, says how applications connect, and searching an empty inbox says so.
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
    await page.goto(BASE + '/server/mail-inbox');
    await must(page.locator('aside a[href="/server/mail-inbox"], nav a[href="/server/mail-inbox"]').count().then(n => n > 0), 'no "Mail inbox" entry in the sidebar');
    step('Mail inbox is in the Server menu');
    const text = await page.textContent('main');
    await must(Promise.resolve(/Development mail inbox/.test(text) && /127\.0\.0\.1/.test(text) && /never delivered|delivers none/.test(text)), 'the page does not say how the inbox works');
    step('the page says how applications connect and that nothing is delivered');
    await page.fill('main input[name=q]', 'nothing-matches-this');
    await Promise.all([page.waitForNavigation(), page.click('main button:has-text("Search")')]);
    await must(page.textContent('main').then(t => /No message matches your search|The inbox is empty/.test(t)), 'searching an empty inbox says nothing');
    step('a search with no result says so');
    await page.goto(BASE + '/server/mail-inbox/20260101T000000-000000000000');
    await must(page.textContent('main').then(t => /no longer in the inbox|not found/i.test(t)), 'an unknown message is not reported');
    step('an unknown message is reported, not crashed');
    await page.screenshot({ path: (process.env.E2E_OUT || '/tmp') + '/mailinbox.png', fullPage: true });
    if (errors.length) { throw new Error('script/CSP errors:\n' + errors.join('\n')); }
    console.log('OK mail inbox');
  } catch (e) {
    await page.screenshot({ path: (process.env.E2E_OUT || '/tmp') + '/mailinbox-fail.png', fullPage: true }).catch(() => {});
    console.error('FAIL', e.message);
    process.exitCode = 1;
  }
  await browser.close();
})();
