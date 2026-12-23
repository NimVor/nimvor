// End-to-end test of SSL/TLS → Local CA in a real browser against the dev instance (the agent is real, the system trust
// tool is simulated and does nothing): create a CA, issue a certificate, download the public CA certificate (never a key),
// and see that trusting the CA on the server is NOT reported as done when the system bundle does not contain it.
const { chromium } = require('playwright');
const BASE = process.env.E2E_BASE || 'http://127.0.0.1:8095';

(async () => {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ viewport: { width: 1300, height: 900 }, acceptDownloads: true });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', e => errors.push('pageerror: ' + e.message + ' (' + page.url() + ')'));
  page.on('console', m => { if (m.type() === 'error' && !/status of 4/.test(m.text())) errors.push('console: ' + m.text().slice(0, 200)); });
  const step = (s) => console.log('STEP', s);
  const must = async (cond, what) => { if (!(await cond)) { throw new Error(what); } };
  try {
    await page.goto(BASE + '/login');
    await page.fill('#username', 'admin'); await page.fill('#password', 'dev-password-change-me');
    await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);

    await page.goto(BASE + '/ssl/local');
    await must(page.locator('nav.nim-pagetabs a', { hasText: 'Local CA' }).count().then(n => n > 0), 'no Local CA tab');
    await must(page.textContent('body').then(t => /Create a local CA/.test(t)), 'no create form on a fresh server');
    step('the Local CA tab is there and offers to create a CA');

    await Promise.all([page.waitForNavigation(), page.click('form[action$="/ssl/local/create"] button')]);
    await must(page.textContent('body').then(t => /NimVor Local CA/.test(t) && /Fingerprint/.test(t)), 'the CA was not created');
    await must(page.textContent('body').then(t => /Not trusted yet|Trust tool missing/.test(t)), 'a new CA must not be shown as trusted');
    step('CA created; it is not shown as trusted');
    await page.screenshot({ path: (process.env.E2E_OUT || '/tmp') + '/localca-created.png', fullPage: true });

    await page.fill('#ci-names', 'localhost 127.0.0.1 project.test *.shop.test');
    await Promise.all([page.waitForNavigation(), page.click('form[action$="/ssl/local/issue"] button')]);
    await must(page.textContent('body').then(t => /project\.test/.test(t) && /Valid/.test(t)), 'the certificate is not listed');
    step('a certificate for localhost, 127.0.0.1, project.test and *.shop.test was issued');

    await page.fill('#ci-names', 'google.com');
    await Promise.all([page.waitForNavigation(), page.click('form[action$="/ssl/local/issue"] button')]);
    await must(page.textContent('body').then(t => /not a local name/.test(t)), 'a public name was not refused');
    step('a public name is refused with an explanation');

    const dl = await page.request.get(BASE + '/ssl/local/download?what=ca');
    const body = await dl.text();
    await must(Promise.resolve(dl.ok() && /BEGIN CERTIFICATE/.test(body) && !/PRIVATE KEY/.test(body)), 'the CA download is wrong');
    const chain = await page.request.get(BASE + '/ssl/local/download?what=chain&id=' + encodeURIComponent((await page.getAttribute('a[href*="what=chain"]', 'href')).match(/id=([^&]+)/)[1]));
    await must(Promise.resolve(chain.ok() && !/PRIVATE KEY/.test(await chain.text())), 'the chain download contains a key');
    step('downloads carry certificates only, never a key');

    // Trusting needs the checkbox; with the simulated tool the bundle never contains the CA, so it must fail honestly.
    await page.check('#lt-confirm');
    await Promise.all([page.waitForNavigation(), page.click('form[action$="/ssl/local/trust"] button')]);
    const text = await page.textContent('body');
    await must(Promise.resolve(!/Trusted by this server/.test(text)), 'the CA is shown as trusted although nothing verified it');
    step('the server does not claim trust that could not be verified');

    // Clean up so a re-run starts fresh.
    await page.fill('#ld-confirm', 'delete');
    await Promise.all([page.waitForNavigation(), page.click('form[action$="/ssl/local/destroy"] button')]);
    await must(page.textContent('body').then(t => /Create a local CA/.test(t)), 'the CA was not deleted');
    step('the CA can be deleted');

    if (errors.length) { throw new Error('script/CSP errors:\n' + errors.join('\n')); }
    console.log('localca: ok');
  } catch (e) {
    await page.screenshot({ path: (process.env.E2E_OUT || '/tmp') + '/localca-fail.png', fullPage: true }).catch(() => {});
    console.error('FAIL', e.message);
    process.exitCode = 1;
  } finally {
    await browser.close();
  }
})();
