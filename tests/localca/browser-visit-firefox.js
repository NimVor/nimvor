// Opens each URL in Firefox (Playwright's build) with the profile folder given in PROFILE_DIR and prints one JSON line per URL
// (see browser-visit.js). The profile's certificate database (cert9.db) decides what is trusted. network.dns.localDomains makes
// the listed names resolve to this machine.
// usage: PROFILE_DIR=... ENTERPRISE_ROOTS=0|1 node browser-visit-firefox.js "a.test,b.test" URL...
for (const k of Object.keys(process.env)) if (/^(https?|all|no)_proxy$/i.test(k)) delete process.env[k];
const { firefox } = require('playwright');
(async () => {
  const [domains, ...urls] = process.argv.slice(2);
  const ctx = await firefox.launchPersistentContext(process.env.PROFILE_DIR, {
    headless: true,
    firefoxUserPrefs: {
      'network.dns.localDomains': domains,
      'network.proxy.type': 0,
      'security.enterprise_roots.enabled': process.env.ENTERPRISE_ROOTS === '1',
      'security.certerrors.mitm.priming.enabled': false,
    },
  });
  for (const url of urls) {
    const page = await ctx.newPage();
    const out = { url, ok: false, error: null, body: '' };
    try {
      const res = await page.goto(url, { timeout: 20000 });
      out.ok = !!res && res.ok();
      out.body = ((await page.textContent('body')) || '').trim().slice(0, 40);
    } catch (e) {
      out.error = (String(e.message).match(/(SEC_ERROR_\w+|SSL_ERROR_\w+|MOZILLA_PKIX_ERROR_\w+|NS_ERROR_\w+)/) || [String(e.message).slice(0, 80)])[0];
    }
    console.log(JSON.stringify(out));
    await page.close();
  }
  await ctx.close();
})();
