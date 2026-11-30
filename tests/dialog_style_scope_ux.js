// Dialogs rendered outside their page shell must still get the shell palette.
// Run with: node tests/dialog_style_scope_ux.js
//
// Several screens declare a `--xx-*` palette on a shell element (`.in-shell`,
// `.bl-shell`) and then render their drawer/modal as a *sibling* after that
// shell closes. Custom properties inherit down the DOM, not through the
// stylesheet, so on those dialogs every `var(--xx-surface)` resolves to
// nothing: the panel background becomes `transparent` and its contents paint
// straight over the records table underneath. This test is the regression
// guard for that class of bug.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..');
const read = rel => fs.readFileSync(path.join(root, rel), 'utf8');

/** Index of the </div> that closes the element opened at `start`. */
function matchingClose(html, start) {
  const re = /<div\b|<\/div>/g;
  re.lastIndex = start;
  let depth = 0, m;
  while ((m = re.exec(html)) !== null) {
    depth += m[0] === '</div>' ? -1 : 1;
    if (depth === 0) return m.index;
  }
  return -1;
}

/** All CSS rules in the page's single inline <style> block. */
function rules(html) {
  const open = html.indexOf('<style>');
  const close = html.indexOf('</style>', open);
  assert.ok(open > -1 && close > open, 'page must have an inline <style> block');
  const css = html.slice(open + 7, close);
  const out = [];
  const ruleRe = /([^{}]+)\{([^{}]*)\}/g;
  let m;
  while ((m = ruleRe.exec(css)) !== null) {
    out.push({ selector: m[1].trim(), body: m[2] });
  }
  return out;
}

const PAGES = [
  {
    file: 'application/views/inspections/index.php',
    shell: 'inShell',
    prefix: '--in-',
    dialogs: [
      { id: 'inDrawer', panel: '.in-drawer-panel', what: 'records drawer' },
      { id: 'inNewModal', panel: '.in-modal-dialog', what: 'New Inspection launcher' },
    ],
  },
  {
    file: 'application/views/materials/inventory.php',
    shell: 'invShell',
    prefix: '--inv-',
    dialogs: [
      { id: 'invDrawer', panel: '.inv-drawer-panel', what: 'stock item drawer' },
      { id: 'invMoveModal', panel: '.inv-modal-dialog', what: 'stock movement modal' },
    ],
  },
  {
    file: 'application/views/backlog/index.php',
    shell: 'blShell',
    prefix: '--bl-',
    dialogs: [
      { id: 'blDrawer', panel: '.bl-drawer-panel', what: 'defect drawer' },
      { id: 'blCloseModal', panel: '.bl-modal-dialog', what: 'supervisor close modal' },
    ],
  },
];

for (const page of PAGES) {
  const html = read(page.file);
  const allRules = rules(html);

  const shellAt = html.indexOf('id="' + page.shell + '"');
  assert.ok(shellAt > -1, page.file + ': #' + page.shell + ' must exist');
  const shellClose = matchingClose(html, html.lastIndexOf('<div', shellAt));
  assert.ok(shellClose > -1, page.file + ': #' + page.shell + ' must have a matching close');

  for (const dialog of page.dialogs) {
    const at = html.indexOf('id="' + dialog.id + '"');
    assert.ok(at > -1, page.file + ': #' + dialog.id + ' must exist');
    assert.ok(at > shellClose,
      page.file + ': #' + dialog.id + ' renders outside #' + page.shell +
      ' — its palette must therefore be declared for it explicitly');

    // Every token the dialog subtree uses must be declared on a selector that
    // actually matches the dialog, not only on the shell.
    const declaredOnDialog = new Set();
    for (const rule of allRules) {
      if (!rule.selector.split(',').some(x => x.trim() === '#' + dialog.id)) continue;
      for (const hit of rule.body.matchAll(/(--[a-z0-9-]+)\s*:/g)) declaredOnDialog.add(hit[1]);
    }
    const usedByDialog = new Set();
    for (const rule of allRules) {
      const sel = rule.selector;
      const targetsDialog = sel.includes('#' + dialog.id) ||
        // Children of the dialog (.in-drawer-panel etc.) inherit from it.
        sel.startsWith('.') && html.includes('class="' + sel.split(/[ .,:]/)[0].replace('.', ''));
      if (!targetsDialog) continue;
      for (const hit of rule.body.matchAll(new RegExp('var\\(\\s*(' + page.prefix + '[a-z0-9-]+)', 'g'))) {
        usedByDialog.add(hit[1]);
      }
    }
    const missing = [...usedByDialog].filter(t => !declaredOnDialog.has(t)).sort();
    assert.deepEqual(missing, [],
      page.file + ': ' + dialog.what + ' uses ' + missing.join(', ') +
      ' but does not declare them — those colours resolve to nothing and the ' +
      'panel paints transparent over the page');

    // It must declare the whole palette used anywhere on the page, so a new
    // token cannot be added to the shell only.
    const shellOnly = new Set();
    for (const rule of allRules) {
      const selectors = rule.selector.split(',').map(x => x.trim());
      if (!selectors.some(x => x === '#' + page.shell || x.startsWith('#' + page.shell + ' '))) continue;
      for (const hit of rule.body.matchAll(/(--[a-z0-9-]+)\s*:/g)) shellOnly.add(hit[1]);
    }
    const orphaned = [...shellOnly].filter(t => !declaredOnDialog.has(t)).sort();
    assert.deepEqual(orphaned, [],
      page.file + ': ' + orphaned.join(', ') + ' is declared on #' + page.shell +
      ' only — the ' + dialog.what + ' would lose that colour');

    // An opaque surface is the thing that actually breaks when this regresses.
    const panelRule = allRules.find(r =>
      r.selector.split(',').map(s => s.trim()).includes(dialog.panel));
    assert.ok(panelRule, page.file + ': ' + dialog.panel + ' must be styled');
    // Either a token or a literal is fine, as long as it is not transparent.
    assert.match(panelRule.body, /background:\s*(var\(|#[0-9A-Fa-f]{3,8}|rgb)/,
      page.file + ': ' + dialog.panel + ' needs an opaque background');
    assert.doesNotMatch(panelRule.body, /background:\s*(transparent|none)/,
      page.file + ': ' + dialog.panel + ' must not paint transparent');
  }

  // The backdrop must dim the page, or a transparent panel is unreadable.
  const backdrop = allRules.find(r =>
    /^\.(in-drawer-backdrop|bl-backdrop|inv-backdrop)$/.test(r.selector.trim()));
  assert.ok(backdrop, page.file + ': a backdrop must be styled');
  assert.match(backdrop.body, /rgba\(/, page.file + ': the backdrop must dim the page');
}

/* The shell's layout rules must not leak onto a fixed full-viewport dialog. */
const insp = read('application/views/inspections/index.php');
const shellRule = rules(insp).find(r => r.selector.trim() === '.in-shell');
assert.ok(shellRule, '.in-shell must keep its own layout rule');
assert.match(shellRule.body, /overflow-x:\s*clip/,
  '.in-shell keeps the clipping; it must not be applied to the dialogs');

console.log('Dialog style-scope checks: passed');
