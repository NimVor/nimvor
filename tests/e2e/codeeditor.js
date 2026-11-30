// End-to-end test of the code editor (File Manager) against a running dev panel (tests/e2e/run.sh starts one).
// It creates its own website, puts a few files in it through the File Manager API, and drives the editor like a person.
const { chromium } = require('playwright');
const BASE = process.env.E2E_BASE || 'http://127.0.0.1:8095';
const OUT = process.env.E2E_OUT || '/tmp';
(async () => {
  const browser = await chromium.launch();
  const page = await browser.newPage({ viewport: { width: 1500, height: 900 } });
  const errors = [];
  page.on('pageerror', e => errors.push('pageerror: ' + e.message));
  // The panel's strict Content-Security-Policy must hold: a violation is a failure (a 4xx answer is a tested refusal, not one).
  page.on('console', m => { if (m.type() === 'error' && !/status of 4\d\d/.test(m.text())) { errors.push('console: ' + m.text().slice(0, 300)); } });
  const step = (s) => console.log('STEP', s);
  const check = (name, cond) => { if (!cond) { throw new Error('FAILED: ' + name); } step(name); };

  await page.goto(BASE + '/login');
  await page.fill('#username', 'admin'); await page.fill('#password', 'dev-password-change-me');
  await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);

  await page.goto(BASE + '/websites/new');
  const dom = 'ce' + Date.now() + '.test';
  await page.click('label[for^="f-kind-"]:has-text("Static site")');
  await page.click('label.nim-choice:has(input[name=owner_mode][value=none])');
  await page.fill('#f-domain', dom);
  await page.click('[data-nim-wizard-next]'); await page.click('[data-nim-wizard-next]');
  await Promise.all([page.waitForNavigation(), page.click('form button[type=submit].btn-primary')]);
  const siteId = (page.url().match(/sites\/(\d+)/) || [])[1];
  if (!siteId) { throw new Error('website not created'); }

  // Files, through the File Manager API (the same one the editor uses).
  const api = (body) => page.evaluate(async ([url, body]) => {
    const r = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': document.querySelector('meta[name=csrf-token]').content }, body: JSON.stringify(body) });
    return { status: r.status, body: await r.json() };
  }, [`${BASE}/sites/${siteId}/files/api`, body]);
  let big = '<?php\n\nnamespace Demo;\n\nclass Big\n{\n';
  for (let i = 0; i < 40; i++) { big += `    public function method${i}(): int\n    {\n        return ${i};\n    }\n\n`; }
  big += '}\n';
  await page.goto(`${BASE}/sites/${siteId}/files`);
  await api({ op: 'mkdir', path: 'public_html/app' });
  await api({ op: 'write', path: 'public_html/index.php', content: '<?php\necho "hello world";\n' });
  await api({ op: 'write', path: 'public_html/big.php', content: big });
  await api({ op: 'write', path: 'public_html/app/config.json', content: '{"name":"demo","v":1}\n' });
  await api({ op: 'write', path: 'public_html/.htaccess', content: 'RewriteEngine On\n' });
  await api({ op: 'write', path: 'public_html/win.txt', content: 'a\r\nb\r\n' });

  const shadow = (sel) => page.evaluate((sel) => document.querySelector('[data-ce-editor="0"]').shadowRoot.querySelectorAll(sel).length, sel);
  const text = () => page.evaluate(() => document.querySelector('[data-ce-editor="0"]').shadowRoot.querySelector('.cm-content').innerText.replace(/​/g, ''));
  const state = () => page.textContent('[data-ce-state]');

  // ---- opening, languages, status bar
  await page.goto(`${BASE}/sites/${siteId}/files/edit?path=public_html/index.php`);
  await page.waitForSelector('.nim-ce-tab'); await page.waitForTimeout(1000);
  check('PHP file opens with its language', (await page.textContent('[data-ce-lang]')) === 'PHP' && (await text()).includes('hello world'));
  check('the editor lives in a shadow root with line numbers', (await shadow('.cm-gutters')) > 0);
  check('static site: syntax check is off', await page.isDisabled('[data-ce-lint]'));

  // ---- typing, unsaved marker, save, history
  await page.click('[data-ce-editor="0"]');
  await page.keyboard.press('Control+End'); await page.keyboard.type('// more');
  await page.waitForTimeout(200);
  check('modified file is marked on the tab and in the status bar', (await state()).includes('Unsaved') && (await page.$('.nim-ce-tab .nim-ce-dot')) !== null);
  await page.keyboard.press('Control+s');
  await page.waitForFunction(() => /^Saved/.test(document.querySelector('[data-ce-state]').textContent));
  const read = await api({ op: 'read', path: 'public_html/index.php' });
  check('Ctrl+S saved to the server', read.body.data.content.includes('// more'));
  const hist = await api({ op: 'history_list', path: 'public_html/index.php' });
  check('the previous content was kept as a version', hist.body.data.versions.length === 1);

  // ---- tree, tabs, languages, line endings
  await page.waitForSelector('.nim-ce-node');
  await page.click('.nim-ce-node:has-text("public_html")'); await page.waitForTimeout(500);
  await page.click('.nim-ce-node:has-text(".htaccess")'); await page.waitForTimeout(600);
  check('Apache configuration gets its own language', (await page.textContent('[data-ce-lang]')) === 'Apache config');
  await page.click('.nim-ce-node:has-text("win.txt")'); await page.waitForTimeout(600);
  check('Windows line endings are detected', (await page.textContent('[data-ce-eol]')) === 'CRLF');
  check('several files stay open as tabs', (await page.$$eval('.nim-ce-tab', e => e.length)) === 3);

  // ---- quick open and the command palette
  await page.keyboard.press('Control+p'); await page.waitForTimeout(300);
  await page.keyboard.type('config'); await page.waitForTimeout(900);
  check('Quick open finds a file by name on the server', (await page.$$eval('.nim-ce-pitem', e => e.map(x => x.textContent))).some(t => t.includes('config.json')));
  await page.keyboard.press('Enter'); await page.waitForTimeout(700);
  check('Quick open opens it', (await page.textContent('[data-ce-lang]')) === 'JSON');
  await page.click('[data-ce-format]'); await page.waitForTimeout(400);
  check('JSON is formatted', (await text()).includes('"name": "demo"'));
  await page.keyboard.press('Control+Shift+p'); await page.waitForTimeout(300);
  check('the command palette lists commands', (await page.$$eval('.nim-ce-pitem', e => e.length)) > 15);
  await page.keyboard.press('Escape');

  // ---- search and replace across the website
  await page.click('[data-ce-sidetab="search"]');
  await page.fill('[data-ce-searchform] [name=q]', 'hello'); await page.click('[data-ce-searchform] button[type=submit]'); await page.waitForTimeout(900);
  check('search across the website finds the line', (await page.textContent('[data-ce-results]')).includes('index.php'));
  await page.fill('[data-ce-searchform] [name=r]', 'goodbye'); await page.click('[data-ce-replacepreview]'); await page.waitForTimeout(900);
  check('replace preview lists files and changes nothing', (await page.$$('[data-ce-results] input[type=checkbox]')).length === 1 && (await api({ op: 'read', path: 'public_html/index.php' })).body.data.content.includes('hello'));
  await page.click('[data-ce-results] button:has-text("Replace in selected files")'); await page.waitForTimeout(400);
  await page.click('.modal.show button:has-text("Replace")'); await page.waitForTimeout(1500);
  check('replace in files wrote the file', (await api({ op: 'read', path: 'public_html/index.php' })).body.data.content.includes('goodbye world'));
  check('and kept the previous version', (await api({ op: 'history_list', path: 'public_html/index.php' })).body.data.versions.length === 2);
  await page.click('[data-ce-sidetab="explorer"]');

  // ---- history compare and restore
  await page.click('.nim-ce-tab:has-text("index.php")'); await page.waitForTimeout(800);
  await page.click('[data-ce-history]'); await page.waitForTimeout(1000);
  const items = await page.$$('.modal.show .list-group-item');
  check('history lists the versions', items.length === 2);
  await items[1].click(); await page.waitForTimeout(1200);
  const merge = await page.evaluate(() => { const r = document.querySelector('.modal.show .nim-ce-merge').shadowRoot; return { editors: r.querySelectorAll('.cm-editor').length, changes: r.querySelectorAll('.cm-changedLine, .cm-insertedLine, .cm-deletedChunk').length }; });
  check('the comparison shows both sides with the changes marked', merge.editors === 2 && merge.changes > 0);
  await page.click('.modal.show button:has-text("Restore this version")'); await page.waitForTimeout(500);
  await page.click('.modal.show button:has-text("Restore")'); await page.waitForTimeout(1500);
  check('restoring puts the version back', (await api({ op: 'read', path: 'public_html/index.php' })).body.data.content.includes('hello world'));

  // ---- someone else changed the file: conflict dialog, nothing lost
  await page.click('.nim-ce-tab:has-text("config.json")'); await page.waitForTimeout(500);
  await page.click('[data-ce-editor="0"]'); await page.keyboard.type(' ');
  await api({ op: 'write', path: 'public_html/app/config.json', content: '{"changed":"outside"}\n' });
  await page.keyboard.press('Control+s'); await page.waitForTimeout(1200);
  check('an external change opens the conflict dialog', (await page.textContent('.modal.show .modal-title')) === 'This file changed on the server');
  check('with the three choices', (await page.textContent('.modal.show .modal-footer')).match(/Compare changes.*Reload from disk.*Save my version anyway/s) !== null);
  await page.click('.modal.show button:has-text("Reload from disk")'); await page.waitForTimeout(1200);
  check('reloading keeps my version in its own tab', (await page.$$eval('.nim-ce-tab', e => e.map(x => x.textContent))).some(t => t.includes('(my version)')));

  // ---- editing features
  await page.goto(`${BASE}/sites/${siteId}/files/edit?path=public_html/big.php`);
  await page.waitForSelector('.nim-ce-tab'); await page.waitForTimeout(1200);
  check('code folding is offered', (await shadow('.cm-foldGutter .cm-gutterElement span')) > 0);
  await page.evaluate(() => { document.querySelector('[data-ce-editor="0"]').shadowRoot.querySelector('.cm-scroller').scrollTop = 900; });
  await page.waitForTimeout(600);
  check('sticky scroll pins the class header', await page.evaluate(() => { const s = document.querySelector('[data-ce-editor="0"]').shadowRoot.querySelector('.nim-sticky'); return !!s && s.style.display !== 'none' && /class Big/.test(s.textContent); }));
  await page.click('[data-ce-editor="0"]'); await page.keyboard.press('Control+End'); await page.keyboard.type('\nstr_con');
  await page.waitForTimeout(600);
  check('PHP completion offers built-in functions', (await page.evaluate(() => Array.from(document.querySelector('[data-ce-editor="0"]').shadowRoot.querySelectorAll('.cm-tooltip-autocomplete li')).map(x => x.textContent))).some(t => t.includes('str_contains')));
  await page.keyboard.press('Escape');
  await page.keyboard.press('Control+g'); await page.waitForTimeout(300);
  check('Ctrl+G opens go to line', (await shadow('.cm-goto-line')) > 0);
  await page.keyboard.type('5'); await page.keyboard.press('Enter'); await page.waitForTimeout(300);
  check('and jumps there', (await page.textContent('[data-ce-pos]')).startsWith('Ln 5,'));
  await page.keyboard.press('Control+f'); await page.waitForTimeout(300);
  check('Ctrl+F opens find and replace (also after go to line)', (await shadow('.cm-search')) > 0);
  await page.keyboard.press('Escape');
  await page.keyboard.press('Control+Home'); for (let i = 0; i < 3; i++) { await page.keyboard.press('ArrowDown'); }
  await page.keyboard.press('Control+Alt+ArrowDown'); await page.waitForTimeout(200);
  check('multiple cursors', /2 cursors/.test(await page.textContent('[data-ce-pos]')));

  // ---- settings, minimap, split
  await page.click('[data-ce-settings]'); await page.waitForTimeout(500);
  await page.check('.modal.show input[name=minimap]'); await page.selectOption('.modal.show select[name=theme]', 'dark');
  await page.click('.modal.show button:has-text("Save settings")'); await page.waitForTimeout(900);
  check('minimap appears', (await shadow('canvas')) > 0);
  await page.reload(); await page.waitForSelector('.nim-ce-tab');
  const prefs = JSON.parse(await page.getAttribute('#nim-ce', 'data-prefs'));
  check('settings are kept for the user', prefs.theme === 'dark' && prefs.minimap === true);
  await page.click('[data-bs-toggle=dropdown]'); await page.click('.dropdown-menu.show button:has-text("Split right")'); await page.waitForTimeout(500);
  check('the editor can be split', await page.isVisible('[data-ce-pane-host="1"]'));
  await page.screenshot({ path: OUT + '/ce-final.png' });

  // ---- leaving with unsaved changes asks
  await page.click('[data-ce-editor="0"]'); await page.keyboard.type('x'); await page.waitForTimeout(200);
  await page.click('.nim-ce-tab button[aria-label^="Close"]'); await page.waitForTimeout(400);
  check('closing a modified file asks first', (await page.textContent('.modal.show .modal-title')) === 'Unsaved changes');

  await browser.close();
  if (errors.length) { console.log(errors.join('\n')); throw new Error('browser errors (including Content-Security-Policy violations)'); }
  console.log('code editor: ok');
})().catch(e => { console.error('FAILED', e.message); process.exit(1); });
