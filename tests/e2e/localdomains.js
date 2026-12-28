// End-to-end test of the Local domains page in a real browser against the dev instance: the page opens without script
// or CSP errors, is linked from Websites, and the preview of a name shows what would happen (and refuses a name outside the
// local suffixes) without changing anything.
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
    await page.goto(BASE + '/websites');
    await must(page.locator('main a[href="/server/local-domains"]').count().then(n => n > 0), 'no link to Local domains on the Websites page');
    await page.goto(BASE + '/server/local-domains');
    step('Local domains is reached from Websites');
    await must(page.textContent('main').then(t => /How this computer resolves names/.test(t) && /Add a local domain/.test(t)), 'the page is incomplete');
    await page.fill('#ld-name', 'e2e-project.test');
    await Promise.all([page.waitForNavigation(), page.click('button:has-text("Preview")')]);
    await must(page.textContent('#plan').then(t => /will resolve to/.test(t) && /e2e-project\.test/.test(t)), 'no preview of the name');
    step('the preview says what would happen');
    await page.fill('#ld-name', 'shop.example.com');
    await Promise.all([page.waitForNavigation(), page.click('button:has-text("Preview")')]);
    await must(page.textContent('#plan').then(t => /not under a suffix reserved for local use/.test(t)), 'a public-looking name was not flagged');
    await must(page.locator('button:has-text("Add and check")').count().then(n => n === 0), 'a refused name can be applied');
    step('a name outside the local suffixes is refused');
    await page.screenshot({ path: (process.env.E2E_OUT || '/tmp') + '/localdomains.png', fullPage: true });
    if (errors.length) { throw new Error('script/CSP errors:\n' + errors.join('\n')); }
    console.log('OK local domains');
  } catch (e) {
    await page.screenshot({ path: (process.env.E2E_OUT || '/tmp') + '/localdomains-fail.png', fullPage: true }).catch(() => {});
    console.error('FAIL', e.message);
    process.exitCode = 1;
  }
  await browser.close();
})();
