// End-to-end test of a website's PHP settings page: its sections are tabs (version and limits, PHP directives, process
// profile, configuration files), not one long page.
// - only the first tab is shown; the others are really hidden (they take no room), and each opens on a click
// - the address follows the tab, a reload or #php-tab-directives keeps it, and #php-config opens the files tab
// - Save from the directives tab submits the whole form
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
  // Really shown: not display:none (a pane that is only transparent still takes room on the page).
  const shown = (id) => page.evaluate((i) => { const e = document.getElementById(i); return !!e && e.offsetParent !== null && getComputedStyle(e).display !== 'none'; }, id);
  const must = async (cond, what) => { if (!(await cond)) { throw new Error(what); } };
  try {
    await page.goto(BASE + '/login');
    await page.fill('#username', 'admin'); await page.fill('#password', 'dev-password-change-me');
    await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
    const domain = 'tabs' + Date.now().toString(36) + '.example.test';
    await page.goto(BASE + '/websites/new');
    await page.click('label.nim-type-card >> nth=0');
    await page.click('label.nim-choice:has(input[name=owner_mode][value=none])');
    await page.fill('#f-domain', domain);
    await page.click('[data-nim-wizard-next]'); await page.click('[data-nim-wizard-next]');
    await Promise.all([page.waitForNavigation(), page.click('main form[action="/websites/new"] button[type=submit]')]);
    await page.goto(BASE + '/websites');
    const link = await page.$(`tr:has-text("${domain}") a[href^="/sites/"]`) || await page.$(`a[href^="/sites/"]:has-text("${domain}")`);
    const site = (await link.getAttribute('href')).replace(/\/$/, '');

    await page.goto(BASE + site + '/php');
    await must(shown('php-tab-settings'), 'the first tab is not shown');
    for (const id of ['php-tab-directives', 'php-tab-files']) { await must(!(await shown(id)), id + ' is shown before its tab is clicked'); }
    step('only the first tab is shown');

    await page.click('[data-bs-target="#php-tab-directives"]'); await page.waitForTimeout(400);
    await must(shown('php-tab-directives'), 'the directives tab did not open');
    await must(!(await shown('php-tab-settings')), 'the settings pane stayed after opening another tab');
    if (!page.url().endsWith('#php-tab-directives')) { throw new Error('the address does not follow the tab: ' + page.url()); }
    step('a tab opens, the other pane goes, the address follows');

    if (await page.locator('[data-bs-target="#php-tab-profile"]').count()) {
      await page.click('[data-bs-target="#php-tab-profile"]'); await page.waitForTimeout(400);
      await must(shown('php-tab-profile') && !(await shown('php-tab-directives')), 'the process profile tab did not open');
      step('process profile tab');
    }
    await page.click('[data-bs-target="#php-tab-files"]'); await page.waitForTimeout(400);
    await must(shown('php-tab-files') && shown('php-config'), 'the configuration files tab did not open');
    await page.goto(BASE + site + '/php#php-config'); await page.waitForTimeout(600);
    await must(shown('php-tab-files'), '#php-config did not open the files tab');
    await page.goto(BASE + site + '/php#php-tab-directives'); await page.waitForTimeout(600);
    await must(shown('php-tab-directives'), 'a reload lost the directives tab');
    step('deep links open their tab');

    await Promise.all([page.waitForNavigation(), page.click('#php-tab-directives button[type=submit]')]);
    const flash = (await page.$('.alert-success, .alert-danger')) ? (await page.textContent('.alert-success, .alert-danger')).trim() : '';
    if (!/saved/i.test(flash)) { throw new Error('saving from the directives tab: ' + flash); }
    step('Save from the directives tab saves the form');
    if (errors.length) { throw new Error(errors.join('\n')); }
    console.log('OK website PHP tabs');
  } catch (e) {
    console.log('FAIL ' + e.message);
    await page.screenshot({ path: (process.env.E2E_OUT || '/tmp') + '/sitephptabs-failure.png', fullPage: true }).catch(() => {});
    process.exitCode = 1;
  } finally {
    await browser.close();
  }
})();
