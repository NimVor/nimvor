// NimVor code editor: CodeMirror 6 for the File Manager. An ES module (public/assets/vendor/code-editor/nim-code-editor.js)
// whose languages are separate chunks that load on demand, so a page only pays for the languages of the files it opens.
// Nothing here talks to the server: the page script (public/assets/js/codeeditor.js) drives it.
//
// The panel's Content-Security-Policy has style-src 'self', so CodeMirror's <style> element would be blocked. The editor
// is mounted in a shadow root, where its styles are applied as constructed stylesheets, which the policy does not
// restrict (the same approach as the PostgreSQL SQL editor). The panel's CSS variables still inherit into the shadow tree.
import { EditorState, Compartment, EditorSelection, Prec } from '@codemirror/state';
import {
  EditorView, keymap, lineNumbers, highlightActiveLine, highlightActiveLineGutter, drawSelection, dropCursor, rectangularSelection,
  crosshairCursor, highlightSpecialChars, hoverTooltip, showPanel
} from '@codemirror/view';
import { defaultKeymap, history, historyKeymap, indentWithTab, toggleComment, indentMore, indentLess } from '@codemirror/commands';
import {
  syntaxHighlighting, HighlightStyle, bracketMatching, indentOnInput, foldGutter, foldKeymap, codeFolding, indentUnit, StreamLanguage, syntaxTree, LanguageDescription
} from '@codemirror/language';
import { searchKeymap, highlightSelectionMatches, openSearchPanel, gotoLine, selectNextOccurrence } from '@codemirror/search';
import { autocompletion, completionKeymap, closeBrackets, closeBracketsKeymap, completeFromList } from '@codemirror/autocomplete';
import { lintGutter, setDiagnostics, lintKeymap } from '@codemirror/lint';
import { tags as t } from '@lezer/highlight';
import { showMinimap } from '@replit/codemirror-minimap';
import { MergeView } from '@codemirror/merge';
import { PHP_KEYWORDS, PHP_FUNCTIONS, PHP_SUPERGLOBALS } from './php-docs.js';

// ---- Languages ---------------------------------------------------------------------------------------------------

// Apache configuration (.htaccess, httpd.conf): directives, <Section> tags, comments, strings and %{VARIABLES}.
const apacheParser = {
  name: 'apache',
  startState: function () { return { inTag: false }; },
  token: function (stream, state) {
    if (stream.sol() && stream.match(/^\s*#.*/)) { return 'comment'; }
    if (stream.eatSpace()) { return null; }
    if (stream.match(/^<\/?[A-Za-z]+/)) { state.inTag = true; return 'tagName'; }
    if (state.inTag && stream.eat('>')) { state.inTag = false; return 'tagName'; }
    if (stream.sol() && stream.match(/^[A-Za-z][A-Za-z0-9_]*/)) { return 'keyword'; }
    if (stream.match(/^"(?:[^"\\]|\\.)*"/) || stream.match(/^'(?:[^'\\]|\\.)*'/)) { return 'string'; }
    if (stream.match(/^[%$]\{[^}]*\}/)) { return 'variableName'; }
    if (stream.match(/^-?\d+(\.\d+)?\b/)) { return 'number'; }
    if (stream.match(/^\[[A-Za-z0-9,=:!;-]+\]/)) { return 'atom'; }
    stream.next();
    return null;
  }
};

// id, label, extensions (lower case, with the dot), exact file names, loader
export const LANGUAGES = [
  { id: 'php', label: 'PHP', ext: ['.php', '.phtml', '.inc', '.php3', '.php4', '.php5', '.php7', '.phps', '.tpl'], load: function () { return import('@codemirror/lang-php').then(function (m) { return m.php(); }); } },
  { id: 'html', label: 'HTML', ext: ['.html', '.htm', '.xhtml', '.shtml', '.vue'], load: function () { return import('@codemirror/lang-html').then(function (m) { return m.html(); }); } },
  { id: 'css', label: 'CSS', ext: ['.css', '.scss', '.less'], load: function () { return import('@codemirror/lang-css').then(function (m) { return m.css(); }); } },
  { id: 'javascript', label: 'JavaScript', ext: ['.js', '.mjs', '.cjs', '.jsx'], load: function () { return import('@codemirror/lang-javascript').then(function (m) { return m.javascript({ jsx: true }); }); } },
  { id: 'typescript', label: 'TypeScript', ext: ['.ts', '.tsx', '.mts', '.cts'], load: function () { return import('@codemirror/lang-javascript').then(function (m) { return m.javascript({ typescript: true, jsx: true }); }); } },
  { id: 'json', label: 'JSON', ext: ['.json', '.map', '.webmanifest', '.lock'], names: ['composer.lock', '.babelrc', '.eslintrc'], load: function () { return import('@codemirror/lang-json').then(function (m) { return m.json(); }); } },
  { id: 'xml', label: 'XML', ext: ['.xml', '.svg', '.xsl', '.xslt', '.rss', '.atom', '.plist'], load: function () { return import('@codemirror/lang-xml').then(function (m) { return m.xml(); }); } },
  { id: 'yaml', label: 'YAML', ext: ['.yml', '.yaml'], load: function () { return import('@codemirror/lang-yaml').then(function (m) { return m.yaml(); }); } },
  { id: 'sql', label: 'SQL', ext: ['.sql'], load: function () { return import('@codemirror/lang-sql').then(function (m) { return m.sql(); }); } },
  { id: 'markdown', label: 'Markdown', ext: ['.md', '.markdown', '.mdown'], load: function () { return import('@codemirror/lang-markdown').then(function (m) { return m.markdown(); }); } },
  { id: 'python', label: 'Python', ext: ['.py', '.pyw'], load: function () { return import('@codemirror/lang-python').then(function (m) { return m.python(); }); } },
  { id: 'go', label: 'Go', ext: ['.go'], load: function () { return import('@codemirror/lang-go').then(function (m) { return m.go(); }); } },
  { id: 'bash', label: 'Bash', ext: ['.sh', '.bash', '.zsh', '.ksh'], names: ['.bashrc', '.profile', '.bash_profile', '.zshrc'], load: function () { return import('@codemirror/legacy-modes/mode/shell').then(function (m) { return StreamLanguage.define(m.shell); }); } },
  { id: 'ini', label: 'INI', ext: ['.ini', '.cnf', '.env', '.properties', '.cfg', '.editorconfig', '.user.ini'], names: ['.env', '.user.ini', 'php.ini', 'my.cnf'], load: function () { return import('@codemirror/legacy-modes/mode/properties').then(function (m) { return StreamLanguage.define(m.properties); }); } },
  { id: 'apache', label: 'Apache config', ext: [], names: ['.htaccess', 'httpd.conf', 'apache2.conf', '.htpasswd'], load: function () { return Promise.resolve(StreamLanguage.define(apacheParser)); } },
  { id: 'nginx', label: 'NGINX config', ext: ['.nginx'], names: ['nginx.conf'], load: function () { return import('@codemirror/legacy-modes/mode/nginx').then(function (m) { return StreamLanguage.define(m.nginx); }); } },
  { id: 'text', label: 'Plain text', ext: ['.txt', '.log', '.csv', '.conf'], load: function () { return Promise.resolve([]); } }
];

export function languageIdFor(filename) {
  var name = String(filename || '').split('/').pop().toLowerCase();
  for (var i = 0; i < LANGUAGES.length; i++) {
    if ((LANGUAGES[i].names || []).indexOf(name) !== -1) { return LANGUAGES[i].id; }
  }
  var dot = name.lastIndexOf('.');
  var ext = dot > 0 || (dot === 0 && name.length > 1) ? name.slice(dot) : '';
  for (var j = 0; j < LANGUAGES.length; j++) {
    if (LANGUAGES[j].ext.indexOf(ext) !== -1) { return LANGUAGES[j].id; }
  }
  return 'text';
}

var loaded = {};
export function languageSupport(id) {
  if (loaded[id]) { return loaded[id]; }
  var lang = LANGUAGES.filter(function (l) { return l.id === id; })[0] || LANGUAGES[LANGUAGES.length - 1];
  loaded[id] = lang.load();
  return loaded[id];
}

// ---- Colours -----------------------------------------------------------------------------------------------------

// Every colour is a CSS variable. "Auto" takes the panel's own Bootstrap variables, so the editor follows its light and
// dark mode; a fixed light or dark theme sets the --nim-ed-* variables on the mount element instead.
const palette = {
  light: { bg: '#ffffff', fg: '#24292f', gutter: '#f6f8fa', gutterFg: '#8c959f', line: '#f3f4f6', sel: '#b6d6fd', keyword: '#cf222e', string: '#0a3069', number: '#0550ae', comment: '#6e7781', fn: '#8250df', type: '#953800', tag: '#116329', attr: '#0550ae', invalid: '#cf222e' },
  dark: { bg: '#0d1117', fg: '#e6edf3', gutter: '#161b22', gutterFg: '#7d8590', line: '#161b22', sel: '#264f78', keyword: '#ff7b72', string: '#a5d6ff', number: '#79c0ff', comment: '#8b949e', fn: '#d2a8ff', type: '#ffa657', tag: '#7ee787', attr: '#79c0ff', invalid: '#ffa198' }
};
const auto = {
  bg: 'var(--bs-body-bg)', fg: 'var(--bs-body-color)', gutter: 'var(--bs-tertiary-bg)', gutterFg: 'var(--bs-secondary-color)', line: 'var(--bs-tertiary-bg)', sel: 'var(--bs-primary-bg-subtle)',
  keyword: 'var(--bs-danger-text-emphasis)', string: 'var(--bs-success-text-emphasis)', number: 'var(--bs-warning-text-emphasis)', comment: 'var(--bs-secondary-color)',
  fn: 'var(--bs-primary-text-emphasis)', type: 'var(--bs-info-text-emphasis)', tag: 'var(--bs-success-text-emphasis)', attr: 'var(--bs-info-text-emphasis)', invalid: 'var(--bs-danger-text-emphasis)'
};

function applyPalette(el, theme) {
  var p = theme === 'light' ? palette.light : (theme === 'dark' ? palette.dark : auto);
  Object.keys(p).forEach(function (k) { el.style.setProperty('--nim-ed-' + k, p[k]); });
  el.style.colorScheme = theme === 'auto' ? '' : theme;
}

const highlight = HighlightStyle.define([
  { tag: [t.keyword, t.operatorKeyword, t.modifier, t.controlKeyword, t.definitionKeyword], color: 'var(--nim-ed-keyword)' },
  { tag: [t.string, t.special(t.string), t.regexp], color: 'var(--nim-ed-string)' },
  { tag: [t.number, t.bool, t.null, t.atom], color: 'var(--nim-ed-number)' },
  { tag: [t.lineComment, t.blockComment, t.comment, t.docComment], color: 'var(--nim-ed-comment)', fontStyle: 'italic' },
  { tag: [t.function(t.variableName), t.function(t.propertyName), t.definition(t.function(t.variableName))], color: 'var(--nim-ed-fn)' },
  { tag: [t.typeName, t.className, t.namespace, t.definition(t.typeName)], color: 'var(--nim-ed-type)' },
  { tag: [t.tagName, t.angleBracket], color: 'var(--nim-ed-tag)' },
  { tag: [t.attributeName, t.propertyName, t.labelName], color: 'var(--nim-ed-attr)' },
  { tag: [t.variableName, t.special(t.variableName)], color: 'var(--nim-ed-fg)' },
  { tag: [t.heading, t.strong], fontWeight: '700' },
  { tag: t.emphasis, fontStyle: 'italic' },
  { tag: t.link, textDecoration: 'underline' },
  { tag: t.invalid, color: 'var(--nim-ed-invalid)' }
]);

const baseTheme = EditorView.theme({
  '&': { height: '100%', backgroundColor: 'var(--nim-ed-bg)', color: 'var(--nim-ed-fg)' },
  '.cm-scroller': { lineHeight: '1.55', overflow: 'auto' },
  '.cm-content': { caretColor: 'var(--nim-ed-fg)' },
  '.cm-cursor': { borderLeftColor: 'var(--nim-ed-fg)' },
  '.cm-gutters': { backgroundColor: 'var(--nim-ed-gutter)', color: 'var(--nim-ed-gutterFg)', border: 'none' },
  '.cm-activeLine': { backgroundColor: 'var(--nim-ed-line)' },
  '.cm-activeLineGutter': { backgroundColor: 'var(--nim-ed-line)', color: 'var(--nim-ed-fg)' },
  '&.cm-focused': { outline: 'none' },
  '&.cm-focused .cm-selectionBackground, .cm-selectionBackground, ::selection': { backgroundColor: 'var(--nim-ed-sel) !important' },
  '.cm-matchingBracket': { outline: '1px solid var(--nim-ed-gutterFg)', backgroundColor: 'transparent' },
  '.cm-panels': { backgroundColor: 'var(--nim-ed-gutter)', color: 'var(--nim-ed-fg)', borderColor: 'var(--bs-border-color, #ccc)' },
  '.cm-panels input, .cm-panels button': { font: 'inherit', fontSize: '.8rem', color: 'inherit' },
  '.cm-panels input[type=text]': { backgroundColor: 'var(--nim-ed-bg)', border: '1px solid var(--bs-border-color, #ccc)', borderRadius: '4px', padding: '2px 6px', margin: '2px' },
  '.cm-panels button': { backgroundColor: 'transparent', border: '1px solid var(--bs-border-color, #ccc)', borderRadius: '4px', padding: '1px 8px', margin: '2px', cursor: 'pointer' },
  '.cm-searchMatch': { backgroundColor: 'rgba(255, 200, 0, .35)' },
  '.cm-searchMatch-selected': { backgroundColor: 'rgba(255, 140, 0, .55)' },
  '.cm-tooltip': { backgroundColor: 'var(--nim-ed-bg)', color: 'var(--nim-ed-fg)', border: '1px solid var(--bs-border-color, #ccc)', borderRadius: '6px' },
  '.cm-tooltip-autocomplete ul li[aria-selected]': { backgroundColor: 'var(--nim-ed-sel)', color: 'var(--nim-ed-fg)' },
  '.cm-foldPlaceholder': { backgroundColor: 'var(--nim-ed-gutter)', color: 'var(--nim-ed-gutterFg)', border: '1px solid var(--bs-border-color, #ccc)' },
  '.nim-hover': { padding: '6px 10px', maxWidth: '420px', fontSize: '.8rem' },
  '.nim-hover code': { display: 'block', fontFamily: 'inherit', fontWeight: '600', marginBottom: '2px', whiteSpace: 'pre-wrap' },
  '.nim-sticky': { backgroundColor: 'var(--nim-ed-gutter)', borderBottom: '1px solid var(--bs-border-color, #ccc)', fontFamily: 'inherit', fontSize: '.85em', padding: '0 8px', boxShadow: '0 2px 4px rgba(0,0,0,.08)' },
  '.nim-sticky div': { whiteSpace: 'pre', overflow: 'hidden', textOverflow: 'ellipsis', cursor: 'pointer', color: 'var(--nim-ed-gutterFg)' }
});

const FONTS = {
  mono: 'var(--bs-font-monospace, ui-monospace, SFMono-Regular, Menlo, Consolas, monospace)',
  system: 'ui-monospace, "Cascadia Code", "SF Mono", Menlo, Consolas, monospace',
  code: '"Fira Code", "JetBrains Mono", "Source Code Pro", ui-monospace, Consolas, monospace'
};

// ---- PHP completion and hover (local table) -----------------------------------------------------------------------

function phpCompletionSource(context) {
  var word = context.matchBefore(/\$?[A-Za-z_][A-Za-z0-9_]*/);
  if (!word || (word.from === word.to && !context.explicit)) { return null; }
  var text = word.text;
  var options = [];
  if (text.charAt(0) === '$') {
    PHP_SUPERGLOBALS.forEach(function (v) { options.push({ label: v, type: 'variable' }); });
    var seen = {};
    var re = /\$[A-Za-z_][A-Za-z0-9_]*/g, m, doc = context.state.doc.toString();
    while ((m = re.exec(doc)) !== null) { if (!seen[m[0]] && m[0] !== text) { seen[m[0]] = true; options.push({ label: m[0], type: 'variable' }); } }
  } else {
    PHP_KEYWORDS.forEach(function (k) { options.push({ label: k, type: 'keyword', boost: -1 }); });
    Object.keys(PHP_FUNCTIONS).forEach(function (f) { options.push({ label: f, type: 'function', detail: PHP_FUNCTIONS[f][0].replace(/^[^(]*/, ''), info: PHP_FUNCTIONS[f][1], apply: f + '()' }); });
    // Class, function and constant names declared in this file.
    var d = context.state.doc.toString(), m2, decl = /\b(?:class|interface|trait|enum|function|const)\s+([A-Za-z_][A-Za-z0-9_]*)/g, seen2 = {};
    while ((m2 = decl.exec(d)) !== null) { if (!seen2[m2[1]]) { seen2[m2[1]] = true; options.push({ label: m2[1], type: 'class', detail: 'this file' }); } }
  }
  return { from: word.from, options: options, validFor: /^\$?[A-Za-z0-9_]*$/ };
}

const phpHover = hoverTooltip(function (view, pos) {
  var line = view.state.doc.lineAt(pos);
  var text = line.text, i = pos - line.from, s = i, e = i;
  while (s > 0 && /[A-Za-z0-9_]/.test(text.charAt(s - 1))) { s--; }
  while (e < text.length && /[A-Za-z0-9_]/.test(text.charAt(e))) { e++; }
  var w = text.slice(s, e);
  if (!w || !PHP_FUNCTIONS[w] || text.charAt(s - 1) === '$' || text.charAt(s - 1) === '>') { return null; }
  var d = PHP_FUNCTIONS[w];
  return {
    pos: line.from + s, end: line.from + e, above: true,
    create: function () {
      var dom = document.createElement('div');
      dom.className = 'nim-hover';
      var code = document.createElement('code'); code.textContent = d[0];
      var p = document.createElement('div'); p.textContent = d[1];
      dom.append(code, p);
      return { dom: dom };
    }
  };
});

// ---- Sticky scroll ------------------------------------------------------------------------------------------------

// The enclosing class/function/method headers of the first visible line, pinned at the top (up to three), from the
// syntax tree; click one to jump to it. Languages without such nodes simply show nothing.
const STICKY = /^(?:ClassDeclaration|ClassDefinition|ClassBody|FunctionDeclaration|FunctionDefinition|MethodDeclaration|MethodDefinition|InterfaceDeclaration|TraitDeclaration|EnumDeclaration|NamespaceDefinition|Element|Block)$/;
function stickyPanel(view) {
  var dom = document.createElement('div');
  dom.className = 'nim-sticky';
  dom.style.display = 'none';
  // Reading the layout is only allowed in a measure phase, not while the editor updates.
  var update = function (v) {
    v.requestMeasure({
      key: 'nim-sticky',
      read: function (view2) { return view2.lineBlockAtHeight(view2.scrollDOM.scrollTop).from; },
      write: function (from, view2) {
        var heads = [], seen = {}, startLine = view2.state.doc.lineAt(from).number;
        syntaxTree(view2.state).iterate({
          from: from, to: from,
          enter: function (n) {
            if (STICKY.test(n.name) && n.name !== 'Block' && n.name !== 'ClassBody' && n.from < from) {
              var line = view2.state.doc.lineAt(n.from);
              if (line.number < startLine && !seen[line.number]) { seen[line.number] = true; heads.push(line); }
            }
          }
        });
        heads = heads.slice(-3);
        dom.replaceChildren.apply(dom, heads.map(function (l) {
          var d = document.createElement('div');
          d.textContent = l.text.trim();
          d.addEventListener('mousedown', function (e) { e.preventDefault(); view2.dispatch({ selection: { anchor: l.from }, effects: EditorView.scrollIntoView(l.from, { y: 'start' }) }); view2.focus(); });
          return d;
        }));
        dom.style.display = heads.length ? '' : 'none';
      }
    });
  };
  update(view);
  return { dom: dom, top: true, update: function (u) { if (u.docChanged || u.viewportChanged || u.geometryChanged) { update(u.view); } } };
}
const stickyExtension = showPanel.of(stickyPanel);

// ---- Commands ----------------------------------------------------------------------------------------------------

function addCursor(dir) {
  return function (view) {
    var sels = view.state.selection.ranges.slice();
    var base = dir < 0 ? sels[0] : sels[sels.length - 1];
    var line = view.state.doc.lineAt(base.head);
    var n = line.number + dir;
    if (n < 1 || n > view.state.doc.lines) { return true; }
    var target = view.state.doc.line(n);
    var col = base.head - line.from;
    sels.push(EditorSelection.cursor(Math.min(target.from + col, target.to)));
    view.dispatch({ selection: EditorSelection.create(sels, sels.length - 1), scrollIntoView: true });
    return true;
  };
}

// ---- The editor --------------------------------------------------------------------------------------------------

function mountPoint(host) {
  if (!host.attachShadow || !window.CSSStyleSheet || !('adoptedStyleSheets' in document)) { return host; }
  var root = host.shadowRoot || host.attachShadow({ mode: 'open' });
  var sheet = new CSSStyleSheet();
  sheet.replaceSync(':host{display:block;height:100%}.nim-cm-mount{height:100%}.nim-hidden{display:none !important}');
  root.adoptedStyleSheets = [sheet];
  var mount = document.createElement('div');
  mount.className = 'nim-cm-mount';
  root.appendChild(mount);
  return mount;
}

/**
 * createEditor(host, opts): opts.prefs (the user's settings), opts.on: { change, cursor, command(name), save }.
 * Each open file keeps its own EditorState (so its undo history survives switching tabs): newState() builds one,
 * setState() shows it. The compartments (language, theme, tab size, wrap, minimap ...) are per state.
 */
export function createEditor(host, opts) {
  opts = opts || {};
  var on = opts.on || {};
  var mount = mountPoint(host);
  var comp = { lang: new Compartment(), tab: new Compartment(), wrap: new Compartment(), font: new Compartment(), minimap: new Compartment(), sticky: new Compartment(), ro: new Compartment(), numbers: new Compartment(), fold: new Compartment(), php: new Compartment() };
  var prefs = Object.assign({}, opts.prefs || {});
  // The go-to-line dialog removes itself on Enter and the browser drops the focus with it (inside a shadow root CodeMirror's own
  // refocus does not stick): give it back once the dialog is gone.
  var refocusAfterDialog = false;

  function minimapExt(p) {
    return p.minimap ? showMinimap.compute(['doc'], function () { return { create: function () { return { dom: document.createElement('div') }; }, displayText: 'blocks', showOverlay: 'always' }; }) : [];
  }
  function tabExt(p) { return [EditorState.tabSize.of(p.tab_size || 4), indentUnit.of(p.insert_spaces === false ? '\t' : ' '.repeat(p.tab_size || 4))]; }
  function fontExt(p) { return EditorView.theme({ '&': { fontSize: (p.font_size || 14) + 'px' }, '.cm-scroller': { fontFamily: FONTS[p.font_family] || FONTS.mono } }); }

  function run(name) { return function () { if (on.command) { on.command(name); } return true; }; }
  var keys = [
    { key: 'Mod-s', run: function () { if (on.save) { on.save(false); } return true; }, preventDefault: true },
    { key: 'Mod-Shift-s', run: function () { if (on.save) { on.save(true); } return true; }, preventDefault: true },
    { key: 'Mod-p', run: run('quickopen'), preventDefault: true },
    { key: 'Mod-Shift-p', run: run('palette'), preventDefault: true },
    { key: 'Mod-Shift-f', run: run('searchfiles'), preventDefault: true },
    { key: 'Alt-Shift-f', run: run('format'), preventDefault: true },
    { key: 'Mod-h', run: function (v) { openSearchPanel(v); return true; }, preventDefault: true },
    { key: 'Mod-g', run: function (v) { refocusAfterDialog = true; return gotoLine(v); }, preventDefault: true },
    { key: 'Mod-/', run: toggleComment },
    { key: 'Mod-d', run: selectNextOccurrence, preventDefault: true },
    { key: 'Mod-Alt-ArrowUp', run: addCursor(-1) },
    { key: 'Mod-Alt-ArrowDown', run: addCursor(1) },
    { key: 'Mod-]', run: indentMore }, { key: 'Mod-[', run: indentLess }
  ];

  function extensions(langId, langExt, ro) {
    return [
      comp.numbers.of(prefs.line_numbers === false ? [] : [lineNumbers(), highlightActiveLineGutter()]),
      comp.fold.of(prefs.fold_gutter === false ? [] : foldGutter()), codeFolding(),
      history(), drawSelection(), dropCursor(), EditorState.allowMultipleSelections.of(true), rectangularSelection(), crosshairCursor(),
      highlightSpecialChars(), indentOnInput(), bracketMatching(), closeBrackets(), highlightActiveLine(), highlightSelectionMatches(),
      syntaxHighlighting(highlight), baseTheme, lintGutter(),
      autocompletion({ activateOnTyping: true }),
      comp.php.of(langId === 'php' ? [phpHover, EditorState.languageData.of(function () { return [{ autocomplete: phpCompletionSource }]; })] : []),
      comp.lang.of(langExt || []), comp.tab.of(tabExt(prefs)), comp.wrap.of(prefs.word_wrap ? EditorView.lineWrapping : []),
      comp.font.of(fontExt(prefs)), comp.minimap.of(minimapExt(prefs)), comp.sticky.of(prefs.sticky_scroll === false ? [] : stickyExtension),
      comp.ro.of([EditorState.readOnly.of(!!ro), EditorView.editable.of(!ro)]),
      Prec.high(keymap.of(keys)),
      keymap.of([indentWithTab, ...closeBracketsKeymap, ...completionKeymap, ...searchKeymap, ...foldKeymap, ...lintKeymap, ...historyKeymap, ...defaultKeymap]),
      EditorView.contentAttributes.of({ spellcheck: 'false', autocapitalize: 'off', autocorrect: 'off', 'aria-label': 'Code editor' }),
      EditorView.updateListener.of(function (u) {
        if (u.docChanged && on.change) { on.change(u); }
        if (refocusAfterDialog && u.selectionSet) { refocusAfterDialog = false; requestAnimationFrame(function () { if (!u.view.hasFocus) { u.view.focus(); } }); }
        if ((u.selectionSet || u.docChanged) && on.cursor) {
          var h = u.state.selection.main.head, l = u.state.doc.lineAt(h);
          on.cursor({ line: l.number, col: h - l.from + 1, selected: u.state.selection.ranges.reduce(function (n, r) { return n + (r.to - r.from); }, 0), cursors: u.state.selection.ranges.length });
        }
      })
    ];
  }

  var view = new EditorView({ parent: mount, state: EditorState.create({ doc: '', extensions: extensions('text', [], true) }) });
  applyPalette(mount, prefs.theme || 'auto');

  var api = {
    view: view,
    /** A state for one file; the language loads in the background and is applied to this state when ready. */
    newState: function (doc, langId, readOnly, eol) {
      // A file with Windows line endings keeps them: the document is split on CRLF and joined with it again on save.
      var st = EditorState.create({ doc: doc, extensions: [extensions(langId, [], readOnly), EditorState.lineSeparator.of(eol === 'crlf' ? '\r\n' : '\n')] });
      return st;
    },
    setState: function (st) { view.setState(st); applyPalette(mount, prefs.theme || 'auto'); },
    getState: function () { return view.state; },
    getValue: function () { return view.state.doc.toString(); },
    setLanguage: function (langId) {
      return languageSupport(langId).then(function (support) {
        view.dispatch({ effects: [comp.lang.reconfigure(support), comp.php.reconfigure(langId === 'php' ? [phpHover, EditorState.languageData.of(function () { return [{ autocomplete: phpCompletionSource }]; })] : [])] });
      });
    },
    setReadOnly: function (ro) { view.dispatch({ effects: comp.ro.reconfigure([EditorState.readOnly.of(!!ro), EditorView.editable.of(!ro)]) }); },
    /** Apply the user's settings to the shown editor (the other open files get them when they are shown). */
    applyPrefs: function (p) {
      prefs = Object.assign(prefs, p || {});
      applyPalette(mount, prefs.theme || 'auto');
      view.dispatch({ effects: [
        comp.tab.reconfigure(tabExt(prefs)), comp.wrap.reconfigure(prefs.word_wrap ? EditorView.lineWrapping : []), comp.font.reconfigure(fontExt(prefs)),
        comp.minimap.reconfigure(minimapExt(prefs)), comp.sticky.reconfigure(prefs.sticky_scroll === false ? [] : stickyExtension),
        comp.numbers.reconfigure(prefs.line_numbers === false ? [] : [lineNumbers(), highlightActiveLineGutter()]), comp.fold.reconfigure(prefs.fold_gutter === false ? [] : foldGutter())
      ] });
    },
    prefs: function () { return prefs; },
    /** Diagnostics from the PHP syntax check: [{line, message, severity}]. */
    setDiagnostics: function (list) {
      var doc = view.state.doc;
      view.dispatch(setDiagnostics(view.state, (list || []).filter(function (d) { return d.line >= 1 && d.line <= doc.lines; }).map(function (d) {
        var l = doc.line(d.line);
        return { from: l.from, to: Math.max(l.from, l.to), severity: d.severity === 'error' ? 'error' : 'warning', message: d.message, source: 'php -l' };
      })));
    },
    goto: function (line, col) {
      var doc = view.state.doc, l = doc.line(Math.max(1, Math.min(doc.lines, line || 1)));
      var pos = Math.min(l.from + Math.max(0, (col || 1) - 1), l.to);
      view.dispatch({ selection: { anchor: pos }, effects: EditorView.scrollIntoView(pos, { y: 'center' }) });
      view.focus();
    },
    replaceAll: function (text) { view.dispatch({ changes: { from: 0, to: view.state.doc.length, insert: text } }); },
    selection: function () { var s = view.state.selection.main; return { from: s.from, to: s.to, text: view.state.sliceDoc(s.from, s.to) }; },
    openFind: function () { openSearchPanel(view); view.focus(); },
    gotoLineDialog: function () { refocusAfterDialog = true; gotoLine(view); },
    focus: function () { view.focus(); },
    languageId: languageIdFor
  };
  return api;
}

/** A side-by-side comparison: createMerge(host, original, modified) shows the changes; returns { getModified, destroy }. */
export function createMerge(host, original, modified, theme, readOnly) {
  var mount = mountPoint(host);
  applyPalette(mount, theme || 'auto');
  var exts = [syntaxHighlighting(highlight), baseTheme, lineNumbers(), EditorView.lineWrapping, EditorState.readOnly.of(true), EditorView.editable.of(false)];
  var mv = new MergeView({
    a: { doc: original, extensions: exts },
    b: { doc: modified, extensions: readOnly === false ? [syntaxHighlighting(highlight), baseTheme, lineNumbers(), EditorView.lineWrapping] : exts },
    parent: mount, root: mount.getRootNode ? mount.getRootNode() : document, gutter: true, highlightChanges: true
  });
  return { getModified: function () { return mv.b.state.doc.toString(); }, destroy: function () { mv.destroy(); } };
}

export { EditorState };
