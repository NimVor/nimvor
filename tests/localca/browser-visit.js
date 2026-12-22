// Opens each URL in headless Chromium and prints one JSON line per URL:
for (const k of Object.keys(process.env)) if (/^(https?|all|no)_proxy$/i.test(k)) delete process.env[k];
// {"url":..., "ok":true|false, "error":"net::ERR_..."|null, "body":"..."}.
// HOME decides which NSS certificate database Chromium reads
// ($HOME/.pki/nssdb); the caller sets it to an isolated folder.
// usage: node browser-visit.js "MAP project.test 127.0.0.1" URL...
const { chromium } = require('playwright');
(async () => {
  const [rules, ...urls] = process.argv.slice(2);
  const browser = await chromium.launch({ args: ['--host-resolver-rules=' + rules, '--no-sandbox', '--no-proxy-server'] });
  for (const url of urls) {
    const ctx = await browser.newContext();
    const page = await ctx.newPage();
    let out = { url, ok: false, error: null, body: '' };
    try {
      const res = await page.goto(url, { timeout: 15000 });
      out.ok = !!res && res.ok();
      out.body = (await page.textContent('body') || '').trim().slice(0, 40);
    } catch (e) {
      out.error = (String(e.message).match(/net::ERR_[A-Z_]+/) || [String(e.message).slice(0, 80)])[0];
    }
    console.log(JSON.stringify(out));
    await ctx.close();
  }
  await browser.close();
})();
