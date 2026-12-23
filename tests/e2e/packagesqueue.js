// End-to-end test of the Packages page: stats on top, Updates and
// Components tabs, and the installation queue. "Install" adds the component
// to a queue without reloading the page; the queue window has the queue on
// the left (each component's state, a list to add several more at once) and
// the output of the selected component on the right; rows turn into
// "Installed". (The dev instance simulates system commands: nothing is
// really installed.)
const { chromium } = require('playwright');
const BASE = process.env.E2E_BASE || 'http://127.0.0.1:8095';
const OUT = process.env.E2E_OUT || '/tmp';

(async () => {
  const browser = await chromium.launch();
  const page = await browser.newPage({ viewport: { width: 1400, height: 900 } });
  const errors = [];
  page.on('pageerror', e => errors.push('pageerror: ' + e.message + ' (' + page.url() + ')\n' + (e.stack || '')));
  page.on('console', m => { if (m.type() === 'error') errors.push('console: ' + m.text()); });
  const step = (s) => console.log('STEP', s);
  const modal = '#nim-queue';
  try {
    await page.goto(BASE + '/login');
    await page.fill('#username', 'admin'); await page.fill('#password', 'dev-password-change-me');
    await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
    await page.goto(BASE + '/packages');
    const tabs = await page.$$eval('.nim-subtabs [role=tab]', b => b.map(x => x.textContent.replace(/\s*\d+\s*$/, '').trim()));
    if (JSON.stringify(tabs) !== JSON.stringify(['Updates', 'Components'])) { throw new Error('tabs: ' + JSON.stringify(tabs)); }
    const statText = (await page.textContent('.nim-pkg-stats')).replace(/\s+/g, ' ');
    for (const w of ['Updates pending', 'Security updates', 'Package index', 'Components installed', 'Not installed', 'Failed / not usable', 'In the queue']) {
      if (!statText.includes(w)) { throw new Error('stat missing: ' + w + ' in ' + statText); }
    }
    const statNum = async k => parseInt(await page.textContent(`[data-nim-pkg-stat="${k}"]`), 10);
    const installed0 = await statNum('installed');
    await page.click('[data-bs-target="#components"]');
    step('stats on top; Updates and Components tabs');

    const names = await page.$$eval('[data-nim-pkg]', rows => rows.filter(r => r.querySelector('[data-nim-pkg-install]')).map(r => r.getAttribute('data-nim-pkg')));
    if (names.length < 2) { throw new Error('fewer than two components to install: ' + names); }
    const [a, b] = names;
    const row = n => `[data-nim-pkg="${n}"]`;

    // Install adds the component to the queue in the background: a toast says so and the row shows it is queued.
    const queued = n => `${modal} [data-nim-queue-item]:has-text("${n}")`;
    await page.click(`${row(a)} [data-nim-pkg-install] button`);
    await page.waitForSelector(`#nim-toasts .toast:has-text("Install ${a} was added to the queue")`);
    step('first component queued: a message says so');

    await page.click(`${row(b)} [data-nim-pkg-install] button`);
    await page.waitForSelector(`#nim-toasts .toast:has-text("Install ${b} was added to the queue")`);
    step('second component queued');

    // The dev instance simulates the system's package tools, so the package database never changes and the rows keep
    // offering Install; what is checked here is the queue: both tasks finish ("Installed" badge in the queue window).
    // The queue window lists both tasks; a finished task shows its output.
    await page.click('main [data-nim-queue-open]');
    await page.waitForSelector(`${modal}.show`);
    await page.waitForSelector(queued(a)); await page.waitForSelector(queued(b));
    for (const n of [a, b]) { await page.waitForSelector(`${queued(n)} .badge:text-is("Installed")`, { timeout: 60000 }); }
    step('both tasks finished');
    await page.click(queued(b));
    await page.waitForFunction(m => { const t = document.querySelector(m + ' [data-nim-queue-log]').textContent.trim(); return t.length > 0 && !/^Select a task/.test(t); }, modal, { timeout: 10000 });
    if (!(await page.textContent(`${modal} [data-nim-queue-logname]`)).includes(b)) { throw new Error('the output shown is not ' + b + "'s: " + await page.textContent(`${modal} [data-nim-queue-logname]`)); }
    step('the queue window lists both and shows the output of a finished task');
    if (await page.isVisible(`${modal} [data-nim-queue-clearbtn]`)) {
      await page.click(`${modal} [data-nim-queue-clearbtn]`);
      await page.waitForSelector(`${modal} [data-nim-queue-empty]`, { state: 'visible', timeout: 10000 });
      step('finished tasks cleared');
    }

    await page.waitForTimeout(400);
    await page.screenshot({ path: OUT + '/packages-queue.png', fullPage: false });
    if (errors.length) { throw new Error(errors.join('\n')); }
    console.log('OK packages queue');
  } catch (e) {
    await page.screenshot({ path: OUT + '/packages-queue-failure.png', fullPage: true });
    console.error(e);
    process.exitCode = 1;
  } finally {
    await browser.close();
  }
})();
