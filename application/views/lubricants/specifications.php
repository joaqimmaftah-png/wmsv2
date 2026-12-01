<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Lubricants — OEM Fluid Specifications.
 *
 * Presentation follows the /team/report enterprise design system through the
 * shared lubricants partial. The save form, its validation, and the
 * edit-and-fill behaviour are unchanged.
 */

$lub_esc = function ($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
};
$can_write = !empty($can_write);

include __DIR__ . '/_ui.php';

/* ── Presentation-only counts derived from the rows already loaded ──────── */
$has_scope    = !empty($has_scope);
$stock_lines  = isset($stock_lines) && is_array($stock_lines) ? $stock_lines : array();
$brand_models = isset($brand_models) && is_array($brand_models) ? $brand_models : array();

$spec_total   = count($specs);
$eq_seen      = array();
$lube_seen    = array();
$scope_seen   = array();   // "type|brand|model" combinations that carry a standard
$model_cnt    = 0;         // standards scoped to a brand/model
$class_cnt    = 0;         // class-wide defaults
$interval_cnt = 0;
foreach ($specs as $sp) {
    $sp_brand = $has_scope && isset($sp->brand) ? (string)$sp->brand : '';
    $sp_model = $has_scope && isset($sp->model) ? (string)$sp->model : '';
    $eq_seen[(int)$sp->equipment_type_id] = TRUE;
    $lube_seen[(int)$sp->lube_type_id] = TRUE;
    $scope_seen[(int)$sp->equipment_type_id . '|' . $sp_brand . '|' . $sp_model] = TRUE;
    if ($sp_model !== '' || $sp_brand !== '') $model_cnt++; else $class_cnt++;
    if ($sp->service_interval_hours !== NULL) $interval_cnt++;
}
$lube_count = is_array($lube_types) ? count($lube_types) : 0;
$uncovered  = max(0, $lube_count - count($lube_seen));
$scope_total = count($scope_seen);

/* Machine classes that have equipment in the fleet but no standard at all. */
$types_with_assets = array();
foreach ($brand_models as $bm) {
    $types_with_assets[$bm['type_id']] = $bm['type_name'];
}
$types_uncovered = array();
foreach ($types_with_assets as $tid => $tname) {
    if (!isset($eq_seen[$tid])) $types_uncovered[] = $tname;
}
?>
<style>
/* Page-specific layout for the specification editor. */
.lub-spec-split { display: grid; grid-template-columns: 360px minmax(0, 1fr); gap: 16px; align-items: start; }
.lub-spec-split.is-single { grid-template-columns: minmax(0, 1fr); }
.lub-spec-card {
  background: var(--surface); border: 1px solid var(--sep);
  border-radius: var(--r-lg, 18px); box-shadow: var(--shadow-card); overflow: hidden;
}
.lub-spec-col-type { width: 24%; }
.lub-spec-col-lube { width: 24%; }
.lub-spec-col-qty  { width: 14%; }
.lub-spec-col-int  { width: 10%; }
.lub-spec-col-note { width: 20%; }
.lub-spec-col-act  { width: 100px; }
.lub-scope-chip {
  display: inline-block; margin-top: 4px; padding: 1px 6px; border-radius: 6px;
  font-size: 10px; font-weight: 600; letter-spacing: .02em; white-space: nowrap;
  border: 1px solid var(--sep-strong); color: var(--t2); background: var(--g2);
}
.lub-scope-chip.is-model { border-color: var(--blue); color: var(--blue); background: var(--blue-fill); }
.lub-stock-ref { font-size: 10.5px; color: var(--t3); }
.lub-spec-row-hidden { display: none !important; }

@media (max-width: 900px) {
  .lub-spec-split, .lub-spec-split.is-single { grid-template-columns: minmax(0, 1fr); }
}
</style>

<?= $lub_print_banner('OEM Lubricant Specifications', 'Standards: <strong>' . (int)$spec_total . '</strong> &middot; Machine classes: <strong>' . count($eq_seen) . '</strong>') ?>

<div class="lub-page">

  <?= $lub_nav('specifications') ?>

  <?= $lub_page_head(array(
      'crumb'    => array(array('Lubricants', 'lubricants'), array('OEM Specifications', NULL)),
      'title'    => 'OEM Fluid Specifications',
      'pill'     => (int)$spec_total . ' standard(s)',
      'subtitle' => 'The OEM standard quantity per machine class and fluid — the baseline every consumption issue is measured against.',
      'actions'  => '',
  )) ?>

  <div class="lub-kpi-grid no-print">
    <?= $lub_kpi('Configured Standards', (int)$spec_total, $scope_total . ' machine scope(s) × fluid') ?>
    <?= $lub_kpi('Model-Specific', (int)$model_cnt, $model_cnt > 0
          ? 'Set per brand / model — ' . (int)$class_cnt . ' class default(s) remain'
          : 'All standards are class-wide defaults') ?>
    <?= $lub_kpi('Fluids Covered', count($lube_seen), $uncovered > 0 ? $uncovered . ' catalogued grade(s) without a standard' : 'Every catalogued grade is covered', $uncovered > 0 ? 'warn' : 'good') ?>
    <?= $lub_kpi('Fleet Classes Without a Standard', count($types_uncovered),
          empty($types_uncovered) ? 'Every class in the fleet is specified' : 'Unspecified: ' . $lub_esc(implode(', ', array_slice($types_uncovered, 0, 3))) . (count($types_uncovered) > 3 ? '…' : ''),
          empty($types_uncovered) ? 'good' : 'warn') ?>
  </div>

  <div class="lub-spec-split <?= $can_write ? '' : 'is-single' ?>">

    <?php if ($can_write): ?>
    <div class="lub-spec-card no-print">
      <div class="lub-panel-head">
        <div>
          <div class="lub-panel-title">Set or Update a Standard</div>
          <p class="lub-panel-sub">Choose the machine class, and — when the maker's quantity differs — the brand and model. Leaving brand and model blank sets the class-wide default. Quantity drives PM estimates; the interval is reference-only here. Recorded issues keep their original snapshot.</p>
        </div>
      </div>
      <div class="lub-panel-pad">
        <?= form_open('lubricants/specifications') ?>
        <div style="margin-bottom:12px;">
          <label class="form-label" for="specEquipment">Equipment Type <span class="req">*</span></label>
          <select id="specEquipment" name="equipment_type_id" class="form-select" required>
            <option value="">Select Equipment Type…</option>
            <?php foreach ($eq_types as $et): ?>
            <option value="<?= (int)$et->id ?>"><?= $lub_esc($et->name) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <?php if ($has_scope): ?>
        <div class="lub-form-grid cols-2" style="margin-bottom:12px;">
          <div>
            <label class="form-label" for="specBrand">Brand</label>
            <input type="text" id="specBrand" name="brand" class="form-control" list="specBrandList"
                   maxlength="100" placeholder="e.g. CAT — blank = all brands" autocomplete="off">
            <datalist id="specBrandList">
              <?php $seen_brands = array(); foreach ($brand_models as $bm):
                if (isset($seen_brands[$bm['brand']])) continue; $seen_brands[$bm['brand']] = TRUE; ?>
              <option value="<?= $lub_esc($bm['brand']) ?>"></option>
              <?php endforeach; ?>
            </datalist>
          </div>
          <div>
            <label class="form-label" for="specModel">Model</label>
            <input type="text" id="specModel" name="model" class="form-control" list="specModelList"
                   maxlength="100" placeholder="e.g. 745 — needs a brand" autocomplete="off">
            <datalist id="specModelList"></datalist>
          </div>
        </div>
        <p id="specScopeHint" role="status" style="font-size:11.5px;color:var(--t2);margin:-6px 0 12px;">
          Class-wide default: applies to every <span data-scope-type>machine</span> that has no more specific standard.
        </p>
        <?php endif; ?>
        <?php if (!empty($has_grades)): ?>
        <?php
          // 0021 — a fill holds one Recommended grade plus any approved
          // alternatives. Quantity and interval stay on whichever grade is
          // being entered, because the OEM may approve different fills per
          // grade; the group is what keeps the requirement counted once.
          $rmap = array();
          foreach ($recommended_rows as $rr) {
              $rmap[(int)$rr->id] = $rr;
          }
        ?>
        <div style="margin-bottom:12px;">
          <label class="form-label" for="specRole">Approved grade role</label>
          <select id="specRole" name="role" class="form-select">
            <option value="recommended">Recommended — the OEM first choice</option>
            <option value="alternative">Alternative — an approved substitute</option>
          </select>
          <p id="specRoleHint" style="font-size:11.5px;color:var(--t2);margin:6px 0 0;">
            Recommended establishes the fill and its quantity. An alternative keeps its own quantity
            and interval and must point at the recommended standard it replaces.
            <strong>If an approved grade needs a different fill quantity, it is a separate standard,
            not an alternative</strong> — enter it as Recommended for the fluid it fills.
          </p>
        </div>
        <div id="specGroupWrap" style="margin-bottom:12px;display:none;">
          <label class="form-label" for="specGroup">Replaces which recommended grade? <span class="req">*</span></label>
          <select id="specGroup" name="group_spec_id" class="form-select">
            <option value="">Select the recommended standard…</option>
            <?php foreach ($recommended_rows as $rr):
              $rr_scope = trim((string)$rr->type_name) . ' · '
                  . ((string)$rr->brand !== '' ? (string)$rr->brand : 'All brands')
                  . ((string)$rr->model !== '' ? ' ' . $rr->model : '')
                  . ' · ' . (string)$rr->lube_name
                  . ((string)$rr->lube_grade !== '' ? ' ' . $rr->lube_grade : '');
            ?>
            <option value="<?= (int)$rr->id ?>"
                    data-eq="<?= (int)$rr->equipment_type_id ?>"
                    data-brand="<?= $lub_esc((string)$rr->brand) ?>"
                    data-model="<?= $lub_esc((string)$rr->model) ?>"
                    data-lube="<?= (int)$rr->lube_type_id ?>"><?= $lub_esc($rr_scope) ?></option>
            <?php endforeach; ?>
          </select>
          <p style="font-size:11.5px;color:var(--t2);margin:6px 0 0;">
            Only standards for the same equipment type, brand and model can be substituted,
            and the substitute must be a different grade.
          </p>
        </div>
        <?php endif; ?>
        <div style="margin-bottom:12px;">
          <label class="form-label" for="specLube">Lube / Consumable <span class="req">*</span></label>
          <select id="specLube" name="lube_type_id" class="form-select" required>
            <option value="">Select Lubricant…</option>
            <?php foreach ($lube_types as $lt): ?>
            <option value="<?= (int)$lt->id ?>"><?= $lub_esc($lt->name) ?> (<?= $lub_esc($lt->unit) ?>)</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="lub-form-grid cols-2" style="margin-bottom:12px;">
          <div>
            <label class="form-label" for="specQty"><span id="specQtyLabel">Recommended</span> Qty <span class="req">*</span></label>
            <input type="number" id="specQty" name="recommended_qty" class="form-control" step="0.01" min="0" max="99999999.99" required placeholder="e.g. 28">
          </div>
          <div>
            <label class="form-label" for="specInterval">Interval (hrs)</label>
            <input type="number" id="specInterval" name="service_interval_hours" class="form-control" min="0" max="2147483647" step="1" placeholder="e.g. 250">
          </div>
        </div>
        <div style="margin-bottom:12px;">
          <label class="form-label" for="specNotes">Notes</label>
          <input type="text" id="specNotes" name="notes" class="form-control" maxlength="300" placeholder="OEM manual reference or sump capacity note…">
        </div>
        <p id="specSaveHint" role="status" style="font-size:11.5px;color:var(--t2);margin:0 0 4px;">Select a machine class and fluid to add or update its standard.</p>
        <p style="font-size:11px;color:var(--t3);margin:0 0 8px;">A model-specific standard overrides the class default for that machine only.</p>
        <div class="lub-form-actions">
          <button type="submit" class="btn btn-primary" style="width:100%;">Save Specification</button>
        </div>
        <?= form_close() ?>
      </div>
    </div>
    <?php endif; ?>

    <div class="lub-spec-card">
      <div class="lub-panel-head no-print">
        <div>
          <div class="lub-panel-title">Specifications Master</div>
          <p class="lub-panel-sub"><?= (int)$spec_total ?> configured standard(s) across <?= (int)$scope_total ?> machine scope(s) in <?= count($eq_seen) ?> class(es)</p>
        </div>
        <div class="lub-search-wrap">
          <svg class="lub-search-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
          <input type="search" id="lubSpecSearch" class="lub-search-input" style="width:210px;"
                 placeholder="Filter standards…" aria-label="Filter specifications">
          <kbd class="lub-kbd" aria-hidden="true">/</kbd>
        </div>
      </div>

      <?php if ($spec_total === 0): ?>
        <?= $lub_empty(
            'No OEM standards configured',
            'Without a standard the ledger cannot measure over- or under-consumption. Set the first machine class and fluid quantity.',
            ''
        ) ?>
      <?php else: ?>
      <div class="lub-table-wrap" style="max-height:calc(100vh - 300px);">
        <table class="lub-table" style="min-width:880px;">
          <thead>
            <tr>
              <th scope="col" class="lub-spec-col-type">Equipment Type</th>
              <th scope="col" class="lub-spec-col-lube">Lubricant</th>
              <th scope="col" class="lub-spec-col-qty lub-num">Recommended Qty</th>
              <th scope="col" class="lub-spec-col-int lub-num">Interval</th>
              <th scope="col" class="lub-spec-col-note">Notes</th>
              <?php if ($can_write): ?><th scope="col" class="lub-spec-col-act" style="text-align:right;">Action</th><?php endif; ?>
            </tr>
          </thead>
          <tbody id="lubSpecBody">
          <?php
            // 0021: label an alternative with the standard it substitutes for,
            // and count the approved alternatives each standard carries.
            $group_labels = array();
            $alt_counts   = array();
            if (!empty($has_grades)) {
                foreach ($specs as $sg) {
                    if (isset($sg->role) && (string)$sg->role === 'Alternative') continue;
                    $group_labels[(int)$sg->id] = trim((string)$sg->type_name) . ' · '
                        . ((string)$sg->brand !== '' ? (string)$sg->brand : 'All brands')
                        . ((string)$sg->model !== '' ? ' ' . (string)$sg->model : '')
                        . ' · ' . (string)$sg->lube_name;
                }
                foreach ($specs as $sa) {
                    if (!isset($sa->role) || (string)$sa->role !== 'Alternative') continue;
                    $g = (int)(isset($sa->group_spec_id) ? $sa->group_spec_id : 0);
                    if ($g > 0) $alt_counts[$g] = isset($alt_counts[$g]) ? $alt_counts[$g] + 1 : 1;
                }
            }
          ?>
          <?php foreach ($specs as $s):
            $s_brand = $has_scope && isset($s->brand) ? trim((string)$s->brand) : '';
            $s_model = $has_scope && isset($s->model) ? trim((string)$s->model) : '';
            $is_model_specific = ($s_brand !== '' || $s_model !== '');
            $scope_chip = $is_model_specific
                ? ($s_brand !== '' ? $s_brand : 'All brands') . ($s_model !== '' ? ' · ' . $s_model : ' · all models')
                : 'All brands & models';
            $spec_search = strtolower(trim($s->type_name . ' ' . $s_brand . ' ' . $s_model . ' ' . $s->lube_name . ' ' . ($s->lube_grade ?? '') . ' ' . ($s->notes ?? '')));
            $is_active = (($s->lube_status ?? 'Active') === 'Active');
            $line_refs = isset($stock_lines[(int)$s->lube_type_id]) ? $stock_lines[(int)$s->lube_type_id] : array();
          ?>
            <tr data-spec-row data-search="<?= $lub_esc($spec_search) ?>">
              <td class="lub-spec-col-type">
                <div class="lub-entity">
                  <span class="lub-avatar" aria-hidden="true"><?= $lub_esc(strtoupper(function_exists('mb_substr') ? mb_substr((string)$s->type_name, 0, 2, 'UTF-8') : substr((string)$s->type_name, 0, 2))) ?></span>
                  <div class="lub-entity-info">
                    <span class="lub-entity-name is-plain"><?= $lub_esc($s->type_name) ?></span>
                    <div class="lub-entity-meta">
                      <span class="lub-scope-chip<?= $is_model_specific ? ' is-model' : '' ?>"><?= $lub_esc($scope_chip) ?></span>
                    </div>
                  </div>
                </div>
              </td>
              <td class="lub-spec-col-lube">
                <div class="lub-cell-strong" style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?= $lub_esc($s->lube_name) ?></div>
                <div class="lub-cell-sub">
                  <?= !empty($s->lube_grade) ? $lub_esc($s->lube_grade) : 'Standard' ?>
                  <?php if (!$is_active): ?> · <span style="color:var(--t3);">Discontinued</span><?php endif; ?>
                </div>
                <?php
                  $s_role = isset($s->role) ? (string)$s->role : 'Recommended';
                  $given = isset($group_labels[(int)(isset($s->group_spec_id) ? $s->group_spec_id : 0)])
                      ? $group_labels[(int)$s->group_spec_id] : '';
                ?>
                <?php if ($s_role === 'Alternative'): ?>
                <div class="lub-stock-ref" title="<?= $lub_esc($given !== '' ? 'Approved substitute for ' . $given : 'Approved substitute') ?>">
                  ↳ Alternative<?= $given !== '' ? ' for ' . $lub_esc($given) : '' ?>
                </div>
                <?php elseif (!empty($alt_counts[(int)$s->id])): ?>
                <div class="lub-stock-ref">
                  <?= (int)$alt_counts[(int)$s->id] ?> approved alternative<?= $alt_counts[(int)$s->id] === 1 ? '' : 's' ?>
                </div>
                <?php endif; ?>
                <?php if (!empty($line_refs)): ?>
                <div class="lub-stock-ref" title="<?= $lub_esc(implode(', ', array_map(function ($r) { return $r['item_code'] . ' — ' . $r['description']; }, $line_refs))) ?>">
                  In stock: <?= $lub_esc(implode(', ', array_slice(array_map(function ($r) { return $r['item_code']; }, $line_refs), 0, 2))) ?><?= count($line_refs) > 2 ? ' +' . (count($line_refs) - 2) : '' ?>
                </div>
                <?php endif; ?>
              </td>
              <td class="lub-spec-col-qty lub-num">
                <span class="lub-val-strong"><?= number_format((float)$s->recommended_qty, 2) ?></span>
                <span class="lub-code"><?= $lub_esc($s->unit) ?></span>
              </td>
              <td class="lub-spec-col-int lub-num">
                <?php if ($s->service_interval_hours !== NULL): ?>
                  <span class="lub-num-txt" style="font-size:12px;color:var(--t1);"><?= (int)$s->service_interval_hours ?></span>
                  <span class="lub-code">hrs</span>
                <?php else: ?>
                  <span class="lub-muted-zero">—</span>
                <?php endif; ?>
              </td>
              <td class="lub-spec-col-note">
                <span class="lub-cell-sub" style="margin:0;" title="<?= $lub_esc($s->notes ?: '') ?>"><?= $lub_esc($s->notes ?: '—') ?></span>
              </td>
              <?php if ($can_write): ?>
              <td class="lub-spec-col-act" style="text-align:right;">
                <?php if ($is_active): ?>
                <div class="lub-row-actions">
                  <button type="button" class="lub-act-btn is-primary" data-spec-edit
                          data-eq="<?= (int)$s->equipment_type_id ?>" data-lube="<?= (int)$s->lube_type_id ?>"
                          data-brand="<?= $lub_esc($s_brand) ?>" data-model="<?= $lub_esc($s_model) ?>"
                          data-qty="<?= $lub_esc($s->recommended_qty) ?>"
                          data-interval="<?= $lub_esc($s->service_interval_hours) ?>" data-notes="<?= $lub_esc($s->notes) ?>"
                          data-role="<?= $lub_esc(isset($s->role) ? (string)$s->role : 'Recommended') ?>"
                          data-group="<?= (int)(isset($s->group_spec_id) ? $s->group_spec_id : 0) ?>"
                          aria-label="Edit <?= $lub_esc($s->type_name . ' ' . $scope_chip . ' ' . $s->lube_name) ?> standard">Edit</button>
                </div>
                <?php else: ?>
                <span class="badge b-secondary">Discontinued</span>
                <?php endif; ?>
              </td>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
            <tr id="lubSpecNoMatch" hidden>
              <td colspan="<?= $can_write ? 6 : 5 ?>" style="padding:28px 16px;text-align:center;color:var(--t3);font-size:12.5px;">
                No standard matches that filter.
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <?php endif; ?>
    </div>
  </div>
</div>

<script>
(function () {
  // ── Filter the standards list (client-side; the dataset is already loaded) ──
  var search = document.getElementById('lubSpecSearch');
  var rows   = Array.prototype.slice.call(document.querySelectorAll('[data-spec-row]'));
  var none   = document.getElementById('lubSpecNoMatch');

  if (search && rows.length) {
    search.addEventListener('input', function () {
      var q = search.value.trim().toLowerCase();
      var shown = 0;
      rows.forEach(function (row) {
        var match = q === '' || (row.getAttribute('data-search') || '').indexOf(q) !== -1;
        row.hidden = !match;
        row.classList.toggle('lub-spec-row-hidden', !match);
        if (match) shown++;
      });
      if (none) none.hidden = (shown > 0);
    });
  }
<?php if ($can_write): ?>

  // ── Fill the form from an existing standard ──
  // A standard is identified by (class, brand, model, fluid): the blank scope
  // is the class-wide default, so the comparison is keyed on the same triple
  // the database uses, not on the fluid alone.
  var eq       = document.getElementById('specEquipment');
  var lube     = document.getElementById('specLube');
  var qty      = document.getElementById('specQty');
  var interval = document.getElementById('specInterval');
  var notes    = document.getElementById('specNotes');
  var hint     = document.getElementById('specSaveHint');
  var brand    = document.getElementById('specBrand');
  var model    = document.getElementById('specModel');
  var scopeEl  = document.getElementById('specScopeHint');
  var modelList= document.getElementById('specModelList');
  var edits    = Array.prototype.slice.call(document.querySelectorAll('[data-spec-edit]'));
  if (!eq || !lube || !qty || !interval || !notes || !hint) return;

  function scopeKey(b, m) {
    return String(b || '').trim().toUpperCase() + '|' + String(m || '').trim().toUpperCase();
  }

  var roleEl   = document.getElementById('specRole');
  var groupEl  = document.getElementById('specGroup');
  var groupWrap= document.getElementById('specGroupWrap');
  var qtyLabel = document.getElementById('specQtyLabel');

  function isAlternative() {
    return !!(roleEl && roleEl.value === 'alternative');
  }

  // The parent must be the same fill: same class, brand, model — and a
  // different grade. Mirrored server-side; this is only the early warning.
  function groupProblem() {
    if (!isAlternative() || !groupEl) return '';
    if (!groupEl.value) return 'Choose the recommended standard this grade replaces.';
    var opt = groupEl.options[groupEl.selectedIndex];
    if (!opt) return '';
    if (opt.dataset.eq !== eq.value) return 'That standard belongs to a different equipment type.';
    if (scopeKey(opt.dataset.brand, opt.dataset.model) !== scopeKey(brand && brand.value, model && model.value)) {
      return 'That standard is for a different brand/model.';
    }
    if (lube.value && opt.dataset.lube === lube.value) return 'A substitute must be a different grade.';
    return '';
  }

  function syncRole() {
    if (groupWrap) groupWrap.style.display = isAlternative() ? 'block' : 'none';
    if (qtyLabel) qtyLabel.textContent = isAlternative() ? 'Fill' : 'Recommended';
    if (groupEl && !isAlternative()) groupEl.value = '';
  }

  function updateHint() {
    var key = eq.value + '|' + lube.value + '|' + scopeKey(brand && brand.value, model && model.value);
    var existing = edits.some(function (b) {
      // Only a Recommended row can be "updated" here: an alternative is a
      // separate grade of the same fill and lives in its own row.
      if (b.dataset.role === 'Alternative') return false;
      return b.dataset.eq + '|' + b.dataset.lube + '|'
             + scopeKey(b.dataset.brand, b.dataset.model) === key;
    });
    var problem = groupProblem();
    if (problem) {
      hint.textContent = problem;
      return;
    }
    if (!eq.value || !lube.value) {
      hint.textContent = 'Select a machine class and fluid to add or update its standard.';
      return;
    }
    if (isAlternative()) {
      hint.textContent = 'Saves an approved alternative for that fill. The requirement still counts the recommended quantity once.';
      return;
    }
    hint.textContent = existing
      ? 'This standard already exists. Saving will update it.'
      : 'This standard does not exist yet. Saving will add it.';
  }

  function updateScopeHint() {
    if (!scopeEl) return;
    var picked = (eq.value && eq.options && eq.options[eq.selectedIndex]) ? eq.options[eq.selectedIndex].text : '';
    var typeName = picked || 'machine';
    if (model && model.value.trim() !== '' && (!brand || brand.value.trim() === '')) {
      scopeEl.textContent = 'Choose the brand as well: two makers can share a model code.';
      return;
    }
    if (brand && brand.value.trim() !== '' && model && model.value.trim() !== '') {
      scopeEl.textContent = 'Applies to ' + typeName + ' machines that are ' + brand.value.trim() + ' ' + model.value.trim() + ' only.';
    } else if (brand && brand.value.trim() !== '') {
      scopeEl.textContent = 'Applies to every ' + brand.value.trim() + ' ' + typeName + ', whatever the model.';
    } else {
      scopeEl.textContent = 'Class-wide default: applies to every ' + typeName + ' that has no more specific standard.';
    }
  }

  eq.addEventListener('change', function () { updateHint(); updateScopeHint(); });
  lube.addEventListener('change', updateHint);
  if (roleEl)  roleEl.addEventListener('change', function () { syncRole(); updateHint(); });
  if (groupEl) groupEl.addEventListener('change', updateHint);
  syncRole();
  if (brand) brand.addEventListener('input', function () { updateHint(); updateScopeHint(); });
  if (model) model.addEventListener('input', function () { updateHint(); updateScopeHint(); });

  edits.forEach(function (b) {
    b.addEventListener('click', function () {
      eq.value = b.dataset.eq;
      lube.value = b.dataset.lube;
      if (brand) brand.value = b.dataset.brand || '';
      if (model) model.value = b.dataset.model || '';
      qty.value = b.dataset.qty;
      interval.value = b.dataset.interval;
      notes.value = b.dataset.notes;
      if (roleEl) {
        roleEl.value = (b.dataset.role === 'Alternative') ? 'alternative' : 'recommended';
        syncRole();
      }
      if (groupEl) groupEl.value = b.dataset.group || '';
      updateHint();
      updateScopeHint();
      qty.focus();
    });
  });

  // ── Offer only brand/model pairs the fleet actually contains ──
  var fleet = <?= json_encode(isset($brand_models) ? $brand_models : array()) ?>;
  if (modelList && brand && fleet.length) {
    var fillModels = function () {
      var tid = eq.value;
      var seen = {};
      modelList.innerHTML = '';
      fleet.forEach(function (f) {
        if (String(f.type_id) === String(tid)
            && (brand.value.trim() === '' || f.brand === brand.value.trim().toUpperCase())
            && f.model !== '' && !seen[f.model]) {
          seen[f.model] = true;
          var o = document.createElement('option');
          o.value = f.model;
          modelList.appendChild(o);
        }
      });
    };
    eq.addEventListener('change', fillModels);
    brand.addEventListener('input', fillModels);
    fillModels();
  }
<?php endif; ?>

  document.addEventListener('keydown', function (ev) {
    var tag = (ev.target && ev.target.tagName) ? ev.target.tagName.toLowerCase() : '';
    var inField = (tag === 'input' || tag === 'textarea' || tag === 'select');
    if (ev.key === '/' && !inField && search) {
      ev.preventDefault();
      search.focus();
    }
  });
})();
</script>
