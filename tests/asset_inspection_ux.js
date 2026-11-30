// Asset-linked inspection form — source and interaction regression checks.
// Run with: node tests/asset_inspection_ux.js
// A PHP + MySQL integration run (migration 0020) is still required before release.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

const root = path.join(__dirname, '..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');

const view = read('application/views/inspections/fill.php');
const controller = read('application/controllers/Inspections.php');
const model = read('application/models/Inspection_model.php');
const migration = read('database/migrations/0020_oem_model_specs_and_asset_inspections.sql');

/* ── The fleet number is chosen, never typed ──────────────────────────────── */
assert.match(view, /<select id="asset-select"/, 'the form must offer the registered fleet');
assert.doesNotMatch(view, /<input type="text" name="fleet_number"/,
  'the fleet number must no longer be a free-text field on a writable form');
assert.match(view, /name="fleet_number" id="fld-fleet"/, 'the chosen fleet number travels in a hidden field');
assert.match(view, /name="equipment_type" id="fld-type"/, 'the equipment type is carried from the register');
assert.match(view, /name="brand" id="fld-brand"/, 'the brand is carried from the register');
assert.match(view, /name="serial_number" id="fld-sn"/, 'the serial number is carried from the register');
assert.match(view, /name="model" id="fld-model"/, 'the model is carried from the register');
assert.match(view, /name="equipment_id" id="fld-equipment-id"/, 'the asset id is what the server validates');
assert.match(view, /readonly tabindex="-1"/, 'register-derived fields are locked, not editable');
assert.match(view, /Only fleet numbers in the asset register can be inspected/,
  'the operator must be told the list is authoritative');
assert.match(view, /inspection cannot be filed until it is available/,
  'an unavailable register must block the form, not silently allow typing');
assert.match(view, /insp-asset-error/, 'a rejected asset must have a visible error slot');

/* ── The server enforces it, not the client ──────────────────────────────── */
assert.match(controller, /private function _resolve_inspection_asset/,
  'the save path must resolve the asset server-side');
assert.match(controller, /get_by_registration_no/, 'an unknown fleet number must be rejectable');
assert.match(controller, /that asset is not in the equipment register/,
  'the rejection message must be explicit');
assert.match(controller, /'fleet_number'\s*=>\s*\$asset \? \(string\)\$asset->registration_no/,
  'the stored fleet number must come from the register');
assert.match(controller, /'equipment_type'\s*=>\s*\$asset \?/,
  'the stored equipment type must come from the register');
assert.match(controller, /'serial_number'\s*=>\s*\$asset \?/,
  'the stored serial number must come from the register');
assert.match(controller, /'model'\s*=>\s*\$asset \?/,
  'the stored model must come from the register');
assert.match(controller, /'equipment_id'\s*=>\s*\$asset \?/,
  'the record must stay linked to the asset for its history');
assert.match(controller, /if \(\$asset && \$this->_has_inspection_column\('brand'\)\)/,
  'the brand snapshot must tolerate a database without 0020');
assert.match(model, /et\.name AS equip_type_name/, 'the register must read the type from the asset');
assert.match(model, /fk_ir_equipment|equip_reg_no/, 'the record keeps its asset link');

/* ── A historic record without an asset keeps its own header ─────────────── */
assert.match(controller, /if \(\$existing && empty\(\$existing->equipment_id\) && \$equipment_id <= 0\)/,
  'editing an unlinked historic record must preserve what it stored');
// Three outcomes are distinguishable, and an unmatched-but-present asset is an
// error rather than a silent NULL link.
assert.match(controller, /that asset is not in the equipment register/, 'a wrong asset is refused');
assert.match(controller, /select the asset being inspected/, 'a missing selection is refused');
assert.match(controller, /\$asset = \$this->Equipment_model->get_by_id\(\$equipment_id\)/,
  'a posted id is resolved first');
assert.match(controller, /\$asset = \$this->Equipment_model->get_by_registration_no\(\$fleetRaw\)/,
  'a posted fleet number is the fallback');

/* ── The selected asset populates the header ─────────────────────────────── */
const script = view.match(/<script>([\s\S]*?)<\/script>/)[1];
assert.match(script, /document\.getElementById\('asset-select'\)/, 'the picker must drive the header');
assert.match(script, /put\('fld-brand', brand\)/, 'choosing an asset must write the brand');
assert.match(script, /put\('fld-equipment-id', opt\.value\)/, 'choosing an asset must write its id');
assert.match(script, /dataset\.touched/, 'a reading already typed must not be overwritten by the register meter');

const observed = {};
const el = (id, value) => {
  observed[id] = value;
  return {id, dataset: {}, value, getAttribute: () => null, addEventListener(n, f) { this[n] = f; }};
};
const fields = {};
const get = id => (fields[id] = fields[id] || el(id, ''));
const select = {
  value: '7',
  options: [{value: '', getAttribute: () => null}, {
    value: '7',
    getAttribute: name => ({
      'data-fleet': 'C-HEADT 007', 'data-type': 'ADT', 'data-brand': 'XCMG',
      'data-model': 'XDA45', 'data-sn': 'XUG009', 'data-smr': '1200', 'data-km': '',
    })[name],
  }],
  selectedIndex: 1,
  addEventListener(n, f) { this[n] = f; },
};
const document = {
  getElementById: id => (id === 'asset-select' ? select : (['fld-equipment-id','fld-fleet','fld-type','fld-brand','fld-model','fld-sn','disp-type','disp-brand','disp-model','disp-sn','fld-smr'].includes(id) ? get(id) : null)),
};
vm.runInNewContext(script.replace(/<\?=[\s\S]*?\?>/g, 'false').replace(/<\?php[\s\S]*?\?>/g, ''), {document, window: {addEventListener() {}}});
assert.equal(fields['fld-fleet'].value, 'C-HEADT 007');
assert.equal(fields['fld-type'].value, 'ADT');
assert.equal(fields['fld-brand'].value, 'XCMG');
assert.equal(fields['fld-model'].value, 'XDA45');
assert.equal(fields['fld-sn'].value, 'XUG009');
assert.equal(fields['disp-brand'].value, 'XCMG');
assert.equal(fields['fld-smr'].value, '1200');

/* ── Migration 0020 ──────────────────────────────────────────────────────── */
assert.match(migration, /ADD COLUMN `brand` varchar\(100\) DEFAULT NULL/,
  '0020 must record the asset brand on the inspection');
assert.match(migration, /INNER JOIN `equipment` e ON e\.`id` = ir\.`equipment_id`/,
  'the back-fill must only use an asset the record is linked to');

console.log('Asset-linked inspection form checks: passed');
