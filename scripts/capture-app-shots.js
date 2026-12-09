#!/usr/bin/env node
/*
 * Captures the screenshots shown in the application installer's "View details" window.
 *
 * You install each application on a demo website first (the panel's Applications page), then point this script at it.
 * It opens real pages in a headless browser and saves JPEGs to panel/public/assets/img/apps/shots/<slug>/1.jpg, 2.jpg ...
 * The details window picks them up by itself: no code change.
 *
 * Usage:
 *   node scripts/capture-app-shots.js wordpress=https://wp-demo.example.com
 *   node scripts/capture-app-shots.js wordpress=https://wp-demo.example.com --paths /,/wp-login.php,/wp-admin/
 *   node scripts/capture-app-shots.js --file shots.json
 *
 * shots.json:  { "wordpress": { "url": "https://wp-demo.example.com", "paths": ["/", "/wp-login.php"] },
 *                "kirby":     { "url": "https://kirby-demo.example.com" } }
 *
 * Options:
 *   --paths a,b,c   pages to capture for the NAME=URL form (default: /)
 *   --out DIR       where to write (default: panel/public/assets/img/apps/shots)
 *   --width/--height viewport (default 1280x800)
 *   --keep          keep existing files in the application's folder (default: replace them)
 *
 * Only public pages are captured. Do not point it at a page that shows real customer data, passwords or e-mail
 * addresses: what it saves is published with the panel. Requires: npm i playwright (a Chromium it can launch).
 */
'use strict';
const fs = require('fs');
const path = require('path');
const { chromium } = require('playwright');

const args = process.argv.slice(2);
const opt = { paths: ['/'], out: path.join(__dirname, '..', 'panel', 'public', 'assets', 'img', 'apps', 'shots'), width: 1280, height: 800, keep: false, file: '' };
const jobs = {};
for (let i = 0; i < args.length; i++) {
    const a = args[i];
    if (a === '--paths') { opt.paths = String(args[++i]).split(',').filter(Boolean); }
    else if (a === '--out') { opt.out = path.resolve(args[++i]); }
    else if (a === '--width') { opt.width = parseInt(args[++i], 10); }
    else if (a === '--height') { opt.height = parseInt(args[++i], 10); }
    else if (a === '--keep') { opt.keep = true; }
    else if (a === '--file') { opt.file = args[++i]; }
    else if (a === '-h' || a === '--help') { console.log(fs.readFileSync(__filename, 'utf8').split('*/')[0].replace(/^\/\*\n?| \* ?/gm, '')); process.exit(0); }
    else if (/^[a-z0-9-]{1,60}=https?:\/\//.test(a)) { const k = a.indexOf('='); jobs[a.slice(0, k)] = { url: a.slice(k + 1), paths: opt.paths }; }
    else { console.error('Unknown argument: ' + a); process.exit(2); }
}
if (opt.file) {
    const j = JSON.parse(fs.readFileSync(opt.file, 'utf8'));
    for (const k of Object.keys(j)) { jobs[k] = { url: j[k].url, paths: j[k].paths || ['/'] }; }
}
// --paths given after NAME=URL still applies to those entries.
for (const k of Object.keys(jobs)) { if (!opt.file && args.includes('--paths')) { jobs[k].paths = opt.paths; } }
if (Object.keys(jobs).length === 0) { console.error('Nothing to capture. Run with --help.'); process.exit(2); }
for (const slug of Object.keys(jobs)) {
    if (!/^[a-z0-9-]{1,60}$/.test(slug)) { console.error('Bad application name: ' + slug); process.exit(2); }
}

(async () => {
    const browser = await chromium.launch();
    let failed = 0;
    for (const [slug, job] of Object.entries(jobs)) {
        const dir = path.join(opt.out, slug);
        fs.mkdirSync(dir, { recursive: true });
        if (!opt.keep) { for (const f of fs.readdirSync(dir)) { if (/\.(jpe?g|png|webp|gif)$/i.test(f)) { fs.unlinkSync(path.join(dir, f)); } } }
        let n = fs.readdirSync(dir).filter((f) => /\.(jpe?g|png|webp|gif)$/i.test(f)).length;
        const ctx = await browser.newContext({ viewport: { width: opt.width, height: opt.height }, deviceScaleFactor: 1 });
        const page = await ctx.newPage();
        for (const p of job.paths) {
            const url = new URL(p, job.url).toString();
            try {
                const res = await page.goto(url, { waitUntil: 'networkidle', timeout: 45000 });
                if (!res || res.status() >= 400) { throw new Error('HTTP ' + (res ? res.status() : 'none')); }
                await page.waitForTimeout(800);
                n++;
                await page.screenshot({ path: path.join(dir, n + '.jpg'), type: 'jpeg', quality: 82 });
                console.log('ok    ' + slug + '/' + n + '.jpg  ← ' + url);
            } catch (e) {
                failed++;
                console.error('FAIL  ' + slug + '  ' + url + '  (' + e.message + ')');
            }
        }
        await ctx.close();
    }
    await browser.close();
    process.exit(failed > 0 ? 1 : 0);
})();
