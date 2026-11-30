// End-to-end test of the file manager against a running dev panel
// (tests/e2e/run.sh starts one).
const { chromium } = require('playwright');
const fs = require('fs');
const BASE = process.env.E2E_BASE || 'http://127.0.0.1:8095';
const OUT = process.env.E2E_OUT || '/tmp';
(async () => {
  const browser = await chromium.launch();
  const page = await browser.newPage({ viewport: { width: 1400, height: 900 } });
  const errors = [];
  page.on('pageerror', e => errors.push('pageerror: ' + e.message + ' (' + page.url() + ')\n' + (e.stack || '')));
  page.on('console', m => { if (m.type() === 'error') errors.push('console: ' + m.text()); });
  const step = (s) => console.log('STEP', s);

  await page.goto(BASE + '/login');
  await page.fill('#username', 'admin'); await page.fill('#password', 'dev-password-change-me');
  await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
  step('logged in: ' + page.url());

  await page.goto(BASE + '/websites/new');
  const dom = 'fm' + Date.now() + '.test';
  await page.click('label[for^="f-kind-"]:has-text("Static site")'); // the type card opens the form
  await page.click('label.nim-choice:has(input[name=owner_mode][value=none])'); // an administrator says who owns it
  await page.fill('#f-domain', dom);
  await page.click('[data-nim-wizard-next]'); await page.click('[data-nim-wizard-next]'); // settings, then review
  await Promise.all([page.waitForNavigation(), page.click('form button[type=submit].btn-primary')]);
  step('site created: ' + page.url());
  const m = page.url().match(/sites\/(\d+)/);
  if (!m) { throw new Error('website not created: ' + (await page.locator('.alert, .invalid-feedback').allTextContents()).join(' | ')); }
  const siteId = m[1];

  await page.goto(`${BASE}/sites/${siteId}/files`);
  await page.waitForSelector('[data-fm-rows] tr[data-path]');
  step('manager loaded, rows=' + await page.locator('[data-fm-rows] tr[data-path]').count() + ' path=' + await page.inputValue('[data-fm-path]'));
  await page.screenshot({ path: OUT + '/fm-1.png' });

  // New folder
  await page.click('[data-fm-cmd="newfolder"]');
  await page.fill('#fm-dialog input', 'assets');
  await page.click('[data-fm-dialog-ok]');
  await page.waitForSelector('[data-fm-rows] tr[data-path="public_html/assets"]');
  step('folder created');
  // tree shows it
  await page.waitForSelector('[data-fm-tree] li[data-path="public_html/assets"]');
  step('tree updated');

  // New file -> editor page
  await page.click('[data-fm-cmd="newfile"]');
  await page.fill('#fm-dialog input', 'hello.txt');
  await Promise.all([page.waitForNavigation(), page.click('[data-fm-dialog-ok]')]);
  step('editor: ' + page.url());
  await page.waitForSelector('.nim-ce-tab');
  await page.waitForTimeout(800);
  // The editor is CodeMirror inside a shadow root; its text is read from there.
  const val = () => page.evaluate(() => document.querySelector('[data-ce-editor="0"]').shadowRoot.querySelector('.cm-content').innerText.replace(/\u200b/g, ''));
  const saved = () => page.waitForFunction(() => /^Saved/.test(document.querySelector('[data-ce-state]').textContent));
  await page.click('[data-ce-editor="0"]');
  await page.keyboard.type('line one\nline two');
  await page.keyboard.press('Control+s');
  await saved();
  step('saved; editor shows ' + JSON.stringify(await val()));
  // Editor keys: Tab on a selection indents every selected line, Shift+Tab outdents, undo and redo walk back and forth.
  await page.keyboard.press('Control+a');
  await page.keyboard.press('Tab');
  await page.waitForTimeout(600); // edits closer together than half a second are one undo step
  if (await val() !== '    line one\n    line two') { throw new Error('Tab did not indent the selection: ' + JSON.stringify(await val())); }
  await page.keyboard.press('Shift+Tab');
  await page.waitForTimeout(600);
  if (await val() !== 'line one\nline two') { throw new Error('Shift+Tab did not outdent: ' + JSON.stringify(await val())); }
  await page.keyboard.press('Control+z');
  if (await val() !== '    line one\n    line two') { throw new Error('undo of the outdent failed: ' + JSON.stringify(await val())); }
  await page.keyboard.press('Control+z');
  if (await val() !== 'line one\nline two') { throw new Error('undo of the indent failed: ' + JSON.stringify(await val())); }
  await page.keyboard.press('Control+y');
  if (await val() !== '    line one\n    line two') { throw new Error('redo failed: ' + JSON.stringify(await val())); }
  await page.keyboard.press('Control+z');
  await page.keyboard.press('Control+s');
  await saved();
  step('editor: Tab indents a selection, Shift+Tab outdents, undo and redo work, Ctrl+S saves');
  await page.screenshot({ path: OUT + '/fe.png' });
  await Promise.all([page.waitForNavigation(), page.click('[data-fe-close]')]);
  await page.waitForSelector('[data-fm-rows] tr[data-path="public_html/hello.txt"]');
  step('back in folder: ' + await page.inputValue('[data-fm-path]'));

  // Upload via input
  fs.writeFileSync(OUT + '/up.css', 'body{color:red}');
  await page.setInputFiles('[data-fm-upload-input]', OUT + '/up.css');
  await page.waitForSelector('[data-fm-rows] tr[data-path="public_html/up.css"]', { timeout: 15000 });
  step('uploaded');

  // Rename via F2
  await page.click('[data-fm-rows] tr[data-path="public_html/up.css"] td.nim-fm-name');
  await page.focus('[data-fm-drop]');
  await page.keyboard.press('F2');
  await page.fill('#fm-dialog input', 'style.css');
  await page.click('[data-fm-dialog-ok]');
  await page.waitForSelector('[data-fm-rows] tr[data-path="public_html/style.css"]');
  step('renamed');

  // Permissions
  await page.click('[data-fm-rows] tr[data-path="public_html/style.css"] td.nim-fm-name');
  await page.click('[data-fm-cmd="perms"]');
  await page.fill('#fm-dialog input.font-monospace', '600');
  await page.click('[data-fm-dialog-ok]');
  await page.waitForFunction(() => { const r = document.querySelector('[data-fm-rows] tr[data-path="public_html/style.css"]'); return r && r.textContent.includes('0600'); });
  step('chmod 600');

  // Multi-select with ctrl and compress
  await page.click('[data-fm-rows] tr[data-path="public_html/hello.txt"] td.nim-fm-name');
  await page.click('[data-fm-rows] tr[data-path="public_html/style.css"] td.nim-fm-name', { modifiers: ['Control'] });
  step('status: ' + await page.textContent('[data-fm-status]'));
  await page.click('[data-fm-cmd="compress"]');
  await page.fill('#fm-dialog input', 'pack.zip');
  await page.click('[data-fm-dialog-ok]');
  await page.waitForSelector('[data-fm-rows] tr[data-path="public_html/pack.zip"]', { timeout: 20000 });
  step('compressed');

  // Extract into assets via context menu
  await page.click('[data-fm-rows] tr[data-path="public_html/pack.zip"] td.nim-fm-name', { button: 'right' });
  await page.click('[data-fm-menu] [data-fm-cmd="extract"]');
  await page.fill('#fm-dialog input.font-monospace', 'public_html/assets');
  await page.click('[data-fm-dialog-ok]');
  await page.waitForTimeout(2500);
  await page.dblclick('[data-fm-rows] tr[data-path="public_html/assets"] td.nim-fm-name');
  await page.waitForSelector('[data-fm-rows] tr[data-path="public_html/assets/hello.txt"]', { timeout: 15000 });
  step('extracted into assets');
  await page.screenshot({ path: OUT + '/fm-2.png' });

  // Up, search
  await page.click('[data-fm-cmd="up"]');
  await page.fill('[data-fm-search]', 'hello');
  await page.press('[data-fm-search]', 'Enter');
  await page.waitForSelector('[data-fm-banner]:not(.d-none)');
  step('search rows=' + await page.locator('[data-fm-rows] tr[data-path]').count());
  await page.click('[data-fm-banner] [data-fm-cmd="reload"]');
  await page.waitForSelector('[data-fm-banner].d-none', { state: 'attached' });

  // Delete via keyboard
  await page.click('[data-fm-rows] tr[data-path="public_html/pack.zip"] td.nim-fm-name');
  await page.focus('[data-fm-drop]');
  await page.keyboard.press('Delete');
  await page.click('[data-fm-dialog-ok]');
  await page.waitForSelector('[data-fm-rows] tr[data-path="public_html/pack.zip"]', { state: 'detached' });
  step('deleted (moved to the trash)');

  // Trash: listed with where it was, restored to its place
  await page.click('[data-fm-cmd="trash"]');
  await page.waitForSelector('#fm-trash.show');
  const trow = page.locator('#fm-trash [data-fm-trash-rows] tr', { hasText: 'pack.zip' });
  await trow.waitFor();
  if (!(await trow.textContent()).includes('/public_html')) { throw new Error('trash row lacks the folder: ' + await trow.textContent()); }
  await trow.locator('input[type=checkbox]').check();
  await page.click('[data-fm-trash-restore]');
  await page.waitForSelector('[data-fm-rows] tr[data-path="public_html/pack.zip"]', { timeout: 15000 });
  await page.waitForSelector('#fm-trash.show [data-fm-trash-rows] td[colspan]');
  step('restored from the trash');
  await page.click('#fm-trash .btn-close');
  await page.waitForSelector('#fm-trash', { state: 'hidden' });

  // Permanent delete skips the trash
  await page.click('[data-fm-rows] tr[data-path="public_html/pack.zip"] td.nim-fm-name');
  await page.click('[data-fm-cmd="delete"]');
  await page.check('#fm-dialog .form-check-input');
  await page.click('[data-fm-dialog-ok]');
  await page.waitForSelector('[data-fm-rows] tr[data-path="public_html/pack.zip"]', { state: 'detached' });
  await page.click('[data-fm-cmd="trash"]');
  await page.waitForSelector('#fm-trash.show [data-fm-trash-rows] td[colspan]');
  step('deleted permanently; the trash stays empty');
  await page.click('#fm-trash .btn-close');
  await page.waitForSelector('#fm-trash', { state: 'hidden' });

  // Copy and move onto names that already exist: one question for the whole selection, a loader while it works
  await page.click('[data-fm-rows] tr[data-path="public_html/hello.txt"] td.nim-fm-name');
  await page.click('[data-fm-rows] tr[data-path="public_html/style.css"] td.nim-fm-name', { modifiers: ['Control'] });
  await page.click('[data-fm-cmd="move"]');
  await page.fill('#fm-dialog input.font-monospace', 'public_html/assets');
  await page.click('[data-fm-dialog-ok]');
  await page.waitForFunction(() => { const d = document.getElementById('fm-dialog'); return d && d.classList.contains('show') && /Replace 2 items/.test(d.textContent); }, null, { timeout: 15000 });
  const q = await page.textContent('#fm-dialog');
  if (!q.includes('hello.txt') || !q.includes('style.css')) { throw new Error('the replace question does not name both files: ' + q); }
  await page.click('#fm-dialog .modal-footer .btn-outline-secondary');
  await page.waitForSelector('#fm-dialog', { state: 'hidden' });
  await page.waitForTimeout(800);
  if (!(await page.locator('[data-fm-rows] tr[data-path="public_html/hello.txt"]').count())) { throw new Error('cancelling the replace question still moved the files'); }
  step('replace question names both files; cancelling does nothing');

  await page.route('**/files/api', async (route) => {
    if ((route.request().postData() || '').includes('"op":"copy"')) { await new Promise((r) => setTimeout(r, 1500)); }
    await route.continue();
  });
  await page.click('[data-fm-cmd="copy"]');
  await page.fill('#fm-dialog input.font-monospace', 'public_html/assets');
  await page.click('[data-fm-dialog-ok]');
  await page.waitForFunction(() => { const d = document.getElementById('fm-dialog'); return d && d.classList.contains('show') && /Replace 2 items/.test(d.textContent); }, null, { timeout: 15000 });
  await page.click('#fm-dialog [data-fm-dialog-ok]');
  await page.waitForSelector('.nim-fm-busy:not([hidden])', { timeout: 5000 });
  if (!/Copying/.test(await page.textContent('.nim-fm-busy'))) { throw new Error('the loader does not say what is happening'); }
  step('loader shown while copying');
  await page.waitForSelector('.nim-fm-busy', { state: 'hidden', timeout: 15000 });
  await page.waitForTimeout(1000);
  if (await page.locator('#fm-dialog.show').count()) { throw new Error('a second replace question appeared'); }
  await page.unroute('**/files/api');
  step('replaced after one question, no second question');

  // Empty trash asks first, then the trash window comes back empty
  await page.click('[data-fm-rows] tr[data-path="public_html/assets"] td.nim-fm-name');
  await page.click('[data-fm-cmd="delete"]');
  await page.click('[data-fm-dialog-ok]');
  await page.waitForSelector('[data-fm-rows] tr[data-path="public_html/assets"]', { state: 'detached' });
  await page.click('[data-fm-cmd="trash"]');
  await page.locator('#fm-trash [data-fm-trash-rows] tr', { has: page.locator('td:text-is("assets")') }).waitFor();
  await page.click('[data-fm-trash-empty]');
  await page.waitForSelector('#fm-dialog.show');
  if (!(await page.textContent('#fm-dialog')).includes('cannot be undone')) { throw new Error('empty trash without a warning'); }
  await page.click('[data-fm-dialog-ok]');
  await page.waitForSelector('#fm-trash.show [data-fm-trash-rows] td[colspan]');
  step('trash emptied after confirmation');
  await page.screenshot({ path: OUT + '/fm-trash.png' });
  await page.keyboard.press('Escape');

  // Mobile width screenshot
  await page.setViewportSize({ width: 390, height: 800 });
  await page.screenshot({ path: OUT + '/fm-mobile.png' });
  await browser.close();
  if (errors.length) { console.error('JavaScript errors:', errors); process.exit(1); }
  console.log('file manager: ok');
})().catch(e => { console.error('FAILED', e.message); process.exit(1); });
