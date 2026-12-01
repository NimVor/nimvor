// End-to-end test of the Secure Kernel page (Server → Secure Kernel): its own page with two tabs (kernel and restart, live
// patching), a sidebar entry under Server, and a Server page that no longer carries the kernel section.
// No script or CSP errors.
const { chromium } = require('playwright');
const BASE = process.env.E2E_BASE || 'http://127.0.0.1:8095';

(async () => {
  const browser = await chromium.launch();
  const page = await (await browser.newContext({ viewport: { width: 1300, height: 900 } })).newPage();
  const errors = [];
  page.on('pageerror', e => errors.push('pageerror: ' + e.message + ' (' + page.url() + ')'));
  page.on('console', m => { if (m.type() === 'error' && !/status of 4/.test(m.text())) errors.push('console: ' + m.text().slice(0, 200)); });
  const step = (s) => console.log('STEP', s);
  const shown = (id) => page.evaluate((i) => { const e = document.getElementById(i); return !!e && e.offsetParent !== null && getComputedStyle(e).display !== 'none'; }, id);
  const must = async (cond, what) => { if (!(await cond)) { throw new Error(what); } };
  try {
    await page.goto(BASE + '/login');
    await page.fill('#username', 'admin'); await page.fill('#password', 'dev-password-change-me');
    await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);

    await page.goto(BASE + '/server/swap');
    const link = page.locator('aside a[href="/server/kernel"], nav a[href="/server/kernel"]').first();
    await must(link.count().then(n => n > 0), 'no "Secure Kernel" entry in the sidebar');
    await must(link.textContent().then(t => /Secure Kernel/.test(t)), 'the sidebar entry is not named Secure Kernel');
    step('Secure Kernel is in the sidebar under Server');

    await Promise.all([page.waitForNavigation(), link.click()]);
    await must(page.textContent('h1, .nim-title, header').then(t => /Secure Kernel/.test(t)).catch(() => false) || page.title().then(t => /Secure Kernel/.test(t)), 'the page is not titled Secure Kernel');
    await must(shown('kernel-tab-status'), 'the first tab is not shown');
    await must(!(await shown('kernel-tab-livepatch')), 'the live patching tab is shown before it is clicked');
    step('the page opens on Kernel and restart; the other tab is really hidden');

    await page.screenshot({ path: (process.env.E2E_OUT || '/tmp') + '/securekernel-status.png', fullPage: true });
    await page.click('[data-bs-target="#kernel-tab-livepatch"]'); await page.waitForTimeout(400);
    await must(shown('kernel-tab-livepatch') && !(await shown('kernel-tab-status')), 'the live patching tab did not open');
    if (!page.url().endsWith('#kernel-tab-livepatch')) { throw new Error('the address does not follow the tab: ' + page.url()); }
    await page.screenshot({ path: (process.env.E2E_OUT || '/tmp') + '/securekernel-livepatch.png', fullPage: true });
    step('Live patching tab opens and the address follows it');

    await page.goto(BASE + '/server/kernel#kernel-tab-livepatch'); await page.waitForTimeout(600);
    await must(shown('kernel-tab-livepatch'), 'a link to #kernel-tab-livepatch did not open that tab');
    step('a deep link opens its tab');

    await page.goto(BASE + '/server'); await page.waitForTimeout(300);
    for (const id of ['livepatch', 'kernel-status', 'credential-notes']) {
      await must(page.locator('#' + id).count().then(n => n === 0), 'the Server page still has #' + id);
    }
    step('the Server page no longer carries the kernel section');
    if (errors.length) { throw new Error(errors.join('\n')); }
    console.log('OK secure kernel');
  } catch (e) {
    console.log('FAIL ' + e.message);
    await page.screenshot({ path: (process.env.E2E_OUT || '/tmp') + '/securekernel-failure.png', fullPage: true }).catch(() => {});
    process.exitCode = 1;
  } finally {
    await browser.close();
  }
})();
