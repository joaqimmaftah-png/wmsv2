// Source/interaction regression checks; run with `node tests/lubricant_masters_ux.js`.
// A PHP + MySQL integration run is still required before release.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const root = path.join(__dirname, '..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');
const view = page => read('application/views/lubricants/' + page + '.php');

for (const page of ['budget', 'specifications', 'types', 'forecast']) {
  const css = view(page).split('</style>')[0];
  assert.doesNotMatch(css, /var\(--card\s*,/, page + ' has an undefined dark fallback');
  assert.match(css, /background:\s*var\(--surface\)/, page + ' must use the shared surface');
}
const budget = view('budget');
assert.match(budget, /min="2000" max="2100"/, 'historical budget year remains selectable');
assert.match(budget, /step="0.01" min="0"\s+data-id/, 'saved two-decimal budget quantities should remain valid inputs');
assert.match(budget, /PM Plan Coverage/, 'mixed units must not be summed in a KPI');
assert.doesNotMatch(budget, /number_format\(\(float\)\$totals\['(?:budget_qty|pm_req_qty|actual_qty)'\]/, 'mixed-unit KPI reintroduced');
const forecast = view('forecast');
assert.match(forecast, /\$has_visible_demand/, 'two empty month keys need a real empty state');
assert.match(forecast, /lub-forecast-months/, 'small-screen month cards required');
assert.match(forecast, /Hour-based projections and specification intervals are not included/, 'forecast method must be explicit');
assert.match(read('application/models/Lubricant_model.php'), /strtotime\(\$m0 \. '-01 \+1 month'\)/, 'month rollover must start at day one');
const spec = view('specifications');
assert.match(spec, /data-spec-edit/, 'existing standard should be editable with the existing POST');
assert.match(spec, /for="specQty"/, 'quantity label must target input');
assert.match(spec, /service_interval_hours !== NULL/, 'zero hours and absent interval must be distinct');
const types = view('types');
// The empty state is the visible "No lubricant types registered" panel (the
// view copy; the assertion previously expected a different wording).
assert.match(types, /No lubricant types registered/, 'catalog needs empty state');
assert.match(spec, /name="brand"/, 'specification editor must capture the brand');
assert.match(spec, /name="model"/, 'specification editor must capture the model');
assert.match(spec, /data-brand=/, 'each standard must carry its scope for edit');
assert.match(spec, /lub-scope-chip/, 'the master must show whether a standard is model-specific');
assert.match(spec, /In stock:/, 'the master must reference the inventory line that holds the grade');
assert.match(spec, /id="specScopeHint"/, 'the editor must explain what the chosen scope covers');
const controller = read('application/controllers/Lubricants.php');
assert.match(controller, /clean_scope_key\(\$brandRaw\)/, 'posted brand must be normalised');
assert.match(controller, /if \(\$model !== '' && \$brand === ''\)/, 'a model without a brand must be refused');
assert.match(controller, /find_scope_spec\(/, 'saving must update the same scoped row, not add a duplicate');
assert.match(read('application/models/Lubricant_model.php'), /public function get_specs_for_equipment/, 'machine-scoped resolution must exist');
assert.match(read('application/models/Lubricant_model.php'), /public function has_model_scope/, 'the 0020 columns must be probed, not assumed');
assert.match(controller, /!is_finite\(\$recQty\) \|\| \$recQty < 0/, 'invalid specs must not overwrite existing standard with zero');
assert.match(controller, /!in_array\(\$unit, array\('L', 'Kg', 'Pcs'\), TRUE\)/, 'posted unit should match existing form options');

// Run the actual inline spec editor without PHP or a browser, verifying correct row pairing.
const script = spec.match(/<script>\s*([\s\S]*?)\s*<\/script>/)[1];
function field(value = '') {
  return {value, handlers: {}, addEventListener(type, cb) { this.handlers[type] = cb; },
    focus() { this.focused = true; }};
}
const eqField = field('');
eqField.options = [{text: 'ADT'}, {text: 'ADT'}];
const els = {specEquipment: eqField, specLube: field(''), specQty: field(''), specBrand: field(''),
  specInterval: field(''), specNotes: field(''), specSaveHint: {textContent: ''},
  specScopeHint: {textContent: ''}, specModel: field(''), specModelList: {innerHTML: ''}};
const button = {dataset: {eq:'3', lube:'5', brand:'', model:'', qty:'28.50', interval:'250', notes:'OEM manual'}, handlers: {},
  addEventListener(type, cb) { this.handlers[type] = cb; }};
const document = {getElementById: id => els[id], querySelectorAll: selector => selector === '[data-spec-edit]' ? [button] : [],
  addEventListener() {}};
// The controller-side branches are PHP; the browser only ever receives the
// echoed markup, so the tags are substituted the same way PHP would.
const browserScript = script
  .replace(/<\?=[\s\S]*?\?>/g, '[]')   // inline echoes (the fleet datalist)
  .replace(/<\?php[\s\S]*?\?>/g, '');   // conditional wrappers
vm.runInNewContext(browserScript, {document, Array});
button.handlers.click();
assert.equal(els.specEquipment.value, '3');
assert.equal(els.specLube.value, '5');
assert.equal(els.specQty.value, '28.50');
assert.equal(els.specInterval.value, '250');
assert.equal(els.specNotes.value, 'OEM manual');
assert.equal(els.specSaveHint.textContent, 'This standard already exists. Saving will update it.');
assert.equal(els.specQty.focused, true);

/* ── Approved alternatives (0021) ────────────────────────────────────────────
   The same script must (a) never treat an existing alternative as "the standard
   already exists", and (b) warn before an invalid group is saved. */
assert.match(spec, /id="specRole"/, 'the form must offer the approved grade role');
assert.match(spec, /id="specGroup"/, 'the form must offer the standard a grade replaces');
assert.match(spec, /data-role=/, 'each row must carry its role for the client checks');

// A fresh set of elements each time: handlers are bound per context, so sharing
// the first boot's objects would run the wrong script's listeners.
function boot(extraEls, edits) {
  const local = Object.assign({
    specEquipment: field(''), specLube: field(''), specQty: field(''), specBrand: field(''),
    specInterval: field(''), specNotes: field(''), specSaveHint: {textContent: ''},
    specScopeHint: {textContent: ''}, specModel: field(''), specModelList: {innerHTML: ''},
  }, extraEls);
  const doc = {getElementById: id => local[id] || null,
    querySelectorAll: sel => sel === '[data-spec-edit]' ? edits : [],
    addEventListener() {}};
  vm.runInNewContext(browserScript, {document: doc, Array});
  local.specEquipment.value = '3';
  local.specLube.value = '5';
  return local;
}

// The script may listen on either event; poke whichever it bound.
function poke(el) { ['input', 'change'].forEach(t => el.handlers[t] && el.handlers[t]()); }

// An alternative already on the books for this fill must not be reported as an
// existing recommended standard — it is not the row a save would update.
const altEdit = {dataset: {eq:'3', lube:'5', brand:'', model:'', qty:'30.00', interval:'250',
  notes:'approved', role:'Alternative', group:'7'}, addEventListener() {}};
const altEls = boot({specRole: field(''), specGroup: field(''),
  specGroupWrap: {style: {}}, specQtyLabel: {textContent: ''}}, [altEdit]);
poke(altEls.specLube);
assert.equal(altEls.specSaveHint.textContent, 'This standard does not exist yet. Saving will add it.',
  'an existing alternative is not an existing recommended standard');

// Choosing Alternative must ask for the parent, and must refuse to save without it.
const roleSel = field('');
roleSel.options = [{value: 'recommended', text: 'Recommended'}, {value: 'alternative', text: 'Alternative'}];
const parentSel = field('');
parentSel.options = [{value: '7', dataset: {eq: '3', brand: '', model: '', lube: '5'}}];
const grpEls = boot({specRole: roleSel, specGroup: parentSel,
  specGroupWrap: {style: {}}, specQtyLabel: {textContent: ''}}, [button]);
roleSel.value = 'alternative';
roleSel.selectedIndex = 1;
roleSel.handlers.change && roleSel.handlers.change();
assert.equal(grpEls.specGroupWrap.style.display, 'block', 'the parent picker must appear');
assert.equal(grpEls.specQtyLabel.textContent, 'Fill', 'the quantity is that grade\'s own fill');

// The hint is re-evaluated on the parent picker's change, not on the quantity.
parentSel.value = '';
poke(parentSel);
assert.equal(grpEls.specSaveHint.textContent, 'Choose the recommended standard this grade replaces.',
  'an alternative cannot be saved without the standard it replaces');

// A substitute must be a different grade from the one it replaces.
parentSel.value = '7';
parentSel.options = [{value: '7', dataset: {eq: '3', brand: '', model: '', lube: '5'}}];
parentSel.selectedIndex = 0;
poke(parentSel);
assert.equal(grpEls.specSaveHint.textContent, 'A substitute must be a different grade.',
  'the same grade cannot be its own alternative');

console.log('Lubricant master/forecast UX source and spec editor checks: passed');
