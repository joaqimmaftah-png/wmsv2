<?php
defined('BASEPATH') OR exit('No direct script access allowed');

class Lubricant_model extends CI_Model {

    public static $CATEGORIES = array(
        'Engine Oil',
        'Hydraulic Oil',
        'Transmission Oil',
        'Differential Oil',
        'Grease',
        'Coolant',
        'Compressor Oil',
        'Filter',
        'Other',
    );

    /** Normalize category strictly to valid `lube_types.category` ENUM values. */
    public static function clean_category($val) {
        $s = trim((string)$val);
        return in_array($s, self::$CATEGORIES, TRUE) ? $s : 'Other';
    }

    /** Cached result of the 0020 brand/model scope probe. */
    protected $_has_model_scope = NULL;

    /** Cached result of the 0021 approved-alternative probe. */
    protected $_has_alternatives = NULL;

    /** Grade id => the Recommended grade id it substitutes for (0021). */
    protected $gradeToFill = array();

    /** Roles a specification row may carry (0021). */
    const ROLE_RECOMMENDED = 'Recommended';
    const ROLE_ALTERNATIVE = 'Alternative';

    /**
     * Does this database have the 0021 approved-grade columns?
     *
     * Until migration 0021 has run, every row is a Recommended row and a fill
     * carries exactly one grade — the pre-0021 behaviour — so the screens and
     * the arithmetic keep working unchanged.
     */
    public function has_alternatives() {
        if ($this->_has_alternatives === NULL) {
            $this->_has_alternatives = $this->has_model_scope()
                && $this->db->field_exists('role', 'lube_specifications')
                && $this->db->field_exists('group_spec_id', 'lube_specifications');
        }
        return $this->_has_alternatives;
    }

    /** Validate YYYY-MM month string; fall back to current month on malformed input. */
    public static function clean_month($raw) {
        $s = trim((string)$raw);
        if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $s, $m)) {
            $y = (int)$m[1];
            $mo = (int)$m[2];
            if ($y >= 2000 && $y <= 2100 && checkdate($mo, 1, $y)) {
                return sprintf('%04d-%02d', $y, $mo);
            }
        }
        return date('Y-m');
    }

    public function get_all_types() {
        return $this->db->where('status', 'Active')->order_by('category')->order_by('name')->get('lube_types')->result();
    }

    public function get_type_by_id($id) {
        return $this->db->where('id', (int)$id)->get('lube_types')->row();
    }

    public function get_all_specs() {
        return $this->db->select('ls.*, et.name as type_name, lt.name as lube_name, lt.grade as lube_grade, lt.unit, lt.status as lube_status')
            ->from('lube_specifications ls')
            ->join('equipment_types et', 'et.id = ls.equipment_type_id')
            ->join('lube_types lt', 'lt.id = ls.lube_type_id')
            ->order_by('et.name')->order_by('ls.brand')->order_by('ls.model')->order_by('lt.name')->get()->result();
    }

    /** True when the OEM standards carry the brand/model scope columns (0020). */
    public function has_model_scope() {
        if ($this->_has_model_scope === NULL) {
            $this->_has_model_scope = $this->db->table_exists('lube_specifications')
                && $this->db->field_exists('brand', 'lube_specifications')
                && $this->db->field_exists('model', 'lube_specifications');
        }
        return $this->_has_model_scope;
    }

    /**
     * The OEM standard that governs one grade on one machine.
     *
     * Resolution order (most specific first):
     *   1. the brand + model row      ADT · CAT · 745
     *   2. the brand row              ADT · CAT · (any model)
     *   3. the model row              ADT · (any brand) · 745
     *   4. the class default row      ADT · (any brand/model)
     *
     * A machine with no brand/model on file resolves step 4 only, which is the
     * behaviour every caller had before model-level standards existed. When
     * the scope columns are missing (pre-0020 database) the class default is
     * returned, so no screen breaks while a migration is pending.
     *
     * @param  int         $equipment_type_id machine class
     * @param  int         $lube_type_id      fluid grade
     * @param  string|null $brand             asset brand, may be NULL/empty
     * @param  string|null $model             asset model, may be NULL/empty
     * @return object|null
     */
    /** Is this row an approved alternative rather than a standing standard? */
    protected static function _is_alternative($row) {
        return isset($row->role) && (string)$row->role === self::ROLE_ALTERNATIVE;
    }

    /**
     * Turn one fill's rows into ONE standing standard plus its approved grades.
     *
     * A fill (equipment type + brand + model + fluid compartment) may hold one
     * Recommended grade and any number of approved Alternatives. The machine
     * takes exactly one of them, so every consumer that must count a fill once
     * — requirement, forecast, budget, compliance — goes through here and adds
     * `entry['spec']->recommended_qty` a single time.
     *
     * Alternatives that point outside the resolved group are ignored rather
     * than silently promoted: a substitute must have been approved for this
     * exact fill.
     *
     * @param  object[] $rows lube_specifications rows already resolved for this
     *                        fill (scope and Active filtering already applied)
     * @return array|null     ['spec'=>object,'grades'=>object[],'has_alternatives'=>bool]
     *                        where `grades` is every approved grade (Recommended
     *                        first, then Alternatives); NULL when the fill has
     *                        no Recommended row, because an Alternative alone
     *                        does not establish a requirement.
     */
    public static function group_fill($rows) {
        if (!is_array($rows) || !$rows) return NULL;

        $recommended = NULL;
        $alternatives = array();
        foreach ($rows as $row) {
            $role = isset($row->role) ? (string)$row->role : self::ROLE_RECOMMENDED;
            if ($role === self::ROLE_ALTERNATIVE) {
                $alternatives[] = $row;
            } elseif ($recommended === NULL) {
                // More than one Recommended row for one fill should be
                // impossible (the unique key forbids it); if an old database
                // has it, the first by id wins and the rest are ignored, so a
                // fill is still never counted twice.
                $recommended = $row;
            }
        }
        if ($recommended === NULL) return NULL;

        $group = array();
        foreach ($alternatives as $alt) {
            $points = isset($alt->group_spec_id) ? (int)$alt->group_spec_id : 0;
            // Only the id this row actually stores decides its fill. Accepting
            // a second, caller-supplied pointer would let a grade approved for
            // one machine join another machine's group.
            if ($points !== (int)$recommended->id) continue;
            $group[] = $alt;
        }

        return array(
            'spec'             => $recommended,
            'grades'           => array_merge(array($recommended), $group),
            'has_alternatives' => !empty($group),
        );
    }

    /**
     * Map of grade id => the Recommended grade id whose requirement it fills.
     *
     * Populated by get_pm_driven_requirement(); a grade that is not a
     * substitute maps to itself, so callers can fold consumption with a single
     * lookup and no special case for rows with no alternatives.
     */
    public function grade_map() {
        return $this->gradeToFill;
    }

    /**
     * Ids of every approved grade for a fill, so consumption of a substitute
     * counts towards the requirement of the grade it replaces.
     *
     * @return int[] the Recommended grade's own id is always included.
     */
    public static function grade_ids($group) {
        $ids = array();
        if (empty($group['grades'])) return $ids;
        foreach ($group['grades'] as $g) $ids[] = (int)$g->lube_type_id;
        return array_values(array_unique($ids));
    }

    /**
     * The standing (Recommended) standard for one fill.
     *
     * An approved Alternative is not a standard in its own right: it can only
     * be issued in place of the Recommended grade, so quantity/interval and the
     * requirement always come from the Recommended row. Call
     * get_grades_for_equipment() when the alternatives are also wanted.
     */
    /**
     * Baseline for a consumption line: the OEM approved quantity for the grade
     * actually issued.
     *
     * `get_spec()` answers with the standing standard (and, for a grade that is
     * only an approved alternative, with the standard it replaces) because that
     * is what requirement, forecast and budget must count once. A consumption
     * line is different: 0021 gives every approved grade its own fill quantity,
     * so the variance shown against an entry must be that grade's own figure.
     * Falls back to the standing standard when the grade carries none.
     */
    public function get_grade_spec($equipment_type_id, $lube_type_id, $brand = NULL, $model = NULL) {
        $type_id = (int)$equipment_type_id;
        $lube_id = (int)$lube_type_id;
        if ($type_id <= 0 || $lube_id <= 0) return NULL;

        $standing = $this->get_spec($type_id, $lube_id, $brand, $model);
        if (!$this->has_alternatives()) return $standing;

        $want_brand = $this->has_model_scope() ? self::clean_scope_key($brand) : '';
        $want_model = $this->has_model_scope() ? self::clean_scope_key($model) : '';

        // The grade itself: most specific scope first, then the class default.
        $candidates = array();
        if ($want_brand !== '' || $want_model !== '') {
            $candidates[] = array($want_brand, $want_model);
            $candidates[] = array($want_brand, '');
            $candidates[] = array('', '');
        } else {
            $candidates[] = array('', '');
        }

        $rows = $this->db->where('equipment_type_id', $type_id)
            ->where('lube_type_id', $lube_id)
            ->order_by('id', 'ASC')
            ->get('lube_specifications')->result();

        foreach ($candidates as $pair) {
            foreach ($rows as $row) {
                if ($this->has_model_scope()) {
                    if (self::clean_scope_key(isset($row->brand) ? $row->brand : '') !== $pair[0]) continue;
                    if (self::clean_scope_key(isset($row->model) ? $row->model : '') !== $pair[1]) continue;
                }
                return $row;
            }
        }
        return $standing;
    }

    public function get_spec($equipment_type_id, $lube_type_id, $brand = NULL, $model = NULL) {
        $type_id = (int)$equipment_type_id;
        $lube_id = (int)$lube_type_id;
        if ($type_id <= 0 || $lube_id <= 0) return NULL;

        if (!$this->has_model_scope()) {
            return $this->db->where('equipment_type_id', $type_id)
                ->where('lube_type_id', $lube_id)->get('lube_specifications')->row();
        }

        $want_brand = self::clean_scope_key($brand);
        $want_model = self::clean_scope_key($model);

        // Ordered candidates, each an exact (brand, model) pair. A blank key
        // means "no restriction", never "the row whose brand is empty" — the
        // pair is matched literally below.
        $candidates = array();
        if ($want_brand !== '' && $want_model !== '') $candidates[] = array($want_brand, $want_model);
        if ($want_brand !== '')                         $candidates[] = array($want_brand, '');
        if ($want_model !== '')                         $candidates[] = array('', $want_model);
        $candidates[] = array('', '');

        $rows = $this->db->from('lube_specifications')
            ->where('equipment_type_id', $type_id)
            ->where('lube_type_id', $lube_id)
            ->order_by('id', 'ASC')
            ->get()->result();

        // A standing standard always wins for the scope it covers.
        foreach ($candidates as $pair) {
            foreach ($rows as $row) {
                if (self::_is_alternative($row)) continue;
                $row_brand = self::clean_scope_key(isset($row->brand) ? $row->brand : '');
                $row_model = self::clean_scope_key(isset($row->model) ? $row->model : '');
                if ($row_brand === $pair[0] && $row_model === $pair[1]) return $row;
            }
        }

        // Nothing standing for this scope: the fluid asked about may itself be
        // an approved alternative, which has no quantity of its own. Answer with
        // the standard it substitutes for — but only one whose scope covers this
        // machine, or another brand's group would answer for it.
        if ($this->has_alternatives()) {
            foreach ($candidates as $pair) {
                foreach ($rows as $row) {
                    if (!self::_is_alternative($row)) continue;
                    if (self::clean_scope_key(isset($row->brand) ? $row->brand : '') !== $pair[0]) continue;
                    if (self::clean_scope_key(isset($row->model) ? $row->model : '') !== $pair[1]) continue;
                    $parent = isset($row->group_spec_id) ? (int)$row->group_spec_id : 0;
                    if ($parent <= 0) continue;
                    $parentRow = $this->db->where('id', $parent)
                        ->get('lube_specifications')->row();
                    if ($parentRow && !self::_is_alternative($parentRow)) return $parentRow;
                }
            }
        }
        return NULL;
    }

    /**
     * Every standard that applies to one machine, most specific first, with the
     * resolution note a screen can print ("CAT 745", "CAT (all models)",
     * "class default").
     *
     * @param  int         $equipment_type_id
     * @param  string|null $brand
     * @param  string|null $model
     * @return array[] each: ['spec'=>object,'scope'=>'model'|'brand'|'class','label'=>string]
     */
    /**
     * Scope rank of a spec row for a given machine, or NULL when the row is for
     * a different brand/model and therefore does not govern this asset.
     *
     * @return array|null ['rank'=>int 1..4, 'scope'=>string, 'label'=>string]
     */
    protected static function _scope_rank($row, $want_brand, $want_model) {
        $row_brand = self::clean_scope_key(isset($row->brand) ? $row->brand : '');
        $row_model = self::clean_scope_key(isset($row->model) ? $row->model : '');

        if ($row_brand === '' && $row_model === '') {
            return array('rank' => 1, 'scope' => 'class', 'label' => 'Class default');
        }
        if ($want_brand !== '' && $want_model !== ''
            && $row_brand === $want_brand && $row_model === $want_model) {
            return array('rank' => 4, 'scope' => 'model', 'label' => $row_brand . ' ' . $row_model);
        }
        if ($want_brand !== '' && $row_brand === $want_brand && $row_model === '') {
            return array('rank' => 3, 'scope' => 'brand', 'label' => $row_brand . ' (all models)');
        }
        if ($want_model !== '' && $row_model === $want_model && $row_brand === '') {
            return array('rank' => 2, 'scope' => 'brand', 'label' => 'All brands · ' . $row_model);
        }
        return NULL;
    }

    /**
     * The standards that govern a machine: ONE standing standard per fluid
     * compartment, each carrying its approved grades.
     *
     * The most specific scope wins per fluid (model → brand → class), and the
     * fill is counted once no matter how many approved grades it has. Each
     * entry is:
     *
     *   `spec`             the Recommended row — the quantity and interval that
     *                      the requirement, forecast and budget use
     *   `scope`, `label`   which scope level answered
     *   `grades`           every approved grade, Recommended first
     *   `has_alternatives` true when the fill has substitutes (0021)
     *
     * A row that is itself an Alternative never becomes a standard: an
     * alternative only exists as a substitute for the Recommended grade of its
     * own fill, so a fill without a Recommended row has no requirement at all.
     */
    public function get_specs_for_equipment($equipment_type_id, $brand = NULL, $model = NULL) {
        $type_id = (int)$equipment_type_id;
        if ($type_id <= 0) return array();

        $rows = $this->db->select('ls.*, lt.name as lube_name, lt.grade as lube_grade, lt.unit, lt.category, lt.status as lube_status')
            ->from('lube_specifications ls')
            ->join('lube_types lt', 'lt.id = ls.lube_type_id')
            ->where('ls.equipment_type_id', $type_id)
            ->order_by('lt.category')->order_by('lt.name')->order_by('ls.id')
            ->get()->result();

        $scoped = $this->has_model_scope();
        $want_brand = $scoped ? self::clean_scope_key($brand) : '';
        $want_model = $scoped ? self::clean_scope_key($model) : '';

        // 1. The best-ranked Recommended row per fluid.
        $byLube = array();
        foreach ($rows as $r) {
            // A discontinued grade keeps its historical standards but no longer
            // governs what is issued today — as an alternative, too.
            if ((string)(isset($r->lube_status) ? $r->lube_status : 'Active') !== 'Active') continue;
            if (self::_is_alternative($r)) continue;

            if ($scoped) {
                $ranked = self::_scope_rank($r, $want_brand, $want_model);
                if ($ranked === NULL) continue;
            } else {
                $ranked = array('rank' => 1, 'scope' => 'class', 'label' => 'Class default');
            }

            $lid = (int)$r->lube_type_id;
            if (!isset($byLube[$lid]) || $byLube[$lid]['rank'] < $ranked['rank']) {
                $byLube[$lid] = array(
                    'rank'  => $ranked['rank'],
                    'scope' => $ranked['scope'],
                    'label' => $ranked['label'],
                    'spec'  => $r,
                    'alts'  => array(),
                );
            }
        }

        // 2. Attach the approved alternatives that belong to the chosen row.
        //    Matching on the parent id (not on the scope) is what stops one
        //    machine's approved substitute leaking onto another machine.
        if ($this->has_alternatives()) {
            $chosen = array();
            foreach ($byLube as $lid => $entry) $chosen[(int)$entry['spec']->id] = $lid;

            foreach ($rows as $r) {
                if (!self::_is_alternative($r)) continue;
                if ((string)(isset($r->lube_status) ? $r->lube_status : 'Active') !== 'Active') continue;
                $parent = isset($r->group_spec_id) ? (int)$r->group_spec_id : 0;
                if (!isset($chosen[$parent])) continue;
                // The fill's slot is the PARENT's fluid — an alternative is a
                // different grade, so keying by its own fluid would never match.
                $lid = $chosen[$parent];
                if (!isset($byLube[$lid])) continue;
                // And only when that slot's standing standard is this parent.
                if ((int)$byLube[$lid]['spec']->id !== $parent) continue;
                $byLube[$lid]['alts'][] = $r;
            }
        }

        // 3. Present it as one entry per fill.
        $out = array();
        foreach ($byLube as $entry) {
            $out[] = array(
                'spec'             => $entry['spec'],
                'scope'            => $entry['scope'],
                'label'            => $entry['label'],
                'grades'           => array_merge(array($entry['spec']), $entry['alts']),
                'has_alternatives' => !empty($entry['alts']),
            );
        }
        return $out;
    }

    /**
     * The exact row for one scope, used by the upsert so re-saving a standard
     * updates it rather than adding a near-duplicate. Blank brand/model on a
     * pre-0020 database resolves to the single class-wide row.
     */
    /**
     * The existing row for one exact grade of a fill, if any.
     *
     * `role`/`group_spec_id` are part of the identity since 0021: the standing
     * standard and each approved alternative are separate rows for the same
     * (scope, fluid) when they share a grade, and conflating them would let
     * saving an alternative overwrite the recommended standard.
     */
    public function find_scope_spec($equipment_type_id, $lube_type_id, $brand = '', $model = '',
                                   $role = self::ROLE_RECOMMENDED, $group_spec_id = 0) {
        $type_id = (int)$equipment_type_id;
        $lube_id = (int)$lube_type_id;
        if ($type_id <= 0 || $lube_id <= 0) return NULL;

        $is_alt   = ((string)$role === self::ROLE_ALTERNATIVE);
        $group_id = $is_alt ? (int)$group_spec_id : 0;

        if (!$this->has_alternatives()) {
            // Pre-0021 database: one row per (scope, fluid), as before.
            return $this->find_scope_spec_legacy($type_id, $lube_id, $brand, $model);
        }

        $want_brand = self::clean_scope_key($brand);
        $want_model = self::clean_scope_key($model);

        $rows = $this->db->where('equipment_type_id', $type_id)
            ->where('lube_type_id', $lube_id)
            ->order_by('id', 'ASC')
            ->get('lube_specifications')->result();

        foreach ($rows as $row) {
            $row_group = isset($row->group_spec_id) ? (int)$row->group_spec_id : 0;
            $row_is_alt = self::_is_alternative($row);
            if ($row_is_alt !== $is_alt) continue;
            if ($is_alt && $row_group !== $group_id) continue;
            if (self::clean_scope_key(isset($row->brand) ? $row->brand : '') !== $want_brand) continue;
            if (self::clean_scope_key(isset($row->model) ? $row->model : '') !== $want_model) continue;
            return $row;
        }
        return NULL;
    }

    /** Scope lookup for a database that has not run 0021 (one row per scope). */
    protected function find_scope_spec_legacy($type_id, $lube_id, $brand, $model) {
        if (!$this->has_model_scope()) {
            return $this->db->where('equipment_type_id', $type_id)
                ->where('lube_type_id', $lube_id)->get('lube_specifications')->row();
        }

        $want_brand = self::clean_scope_key($brand);
        $want_model = self::clean_scope_key($model);

        $rows = $this->db->where('equipment_type_id', $type_id)
            ->where('lube_type_id', $lube_id)
            ->order_by('id', 'ASC')
            ->get('lube_specifications')->result();

        // Compare in PHP, not in SQL: a scope saved before the key was
        // normalised must still be found, or saving would add a second row.
        foreach ($rows as $row) {
            if (self::clean_scope_key(isset($row->brand) ? $row->brand : '') === $want_brand
                && self::clean_scope_key(isset($row->model) ? $row->model : '') === $want_model) {
                return $row;
            }
        }

        // A class-wide row written before 0020 has brand/model NULL rather than
        // the blank-string default, so normalise as we look.
        return $this->db->where('equipment_type_id', $type_id)
            ->where('lube_type_id', $lube_id)
            ->where('brand IS NULL', NULL, FALSE)
            ->where('model IS NULL', NULL, FALSE)
            ->get('lube_specifications')->row();
    }

    /**
     * Brand / model combinations actually present in the asset register, so the
     * specification editor offers what the fleet really is instead of asking
     * for free text that will never match an asset.
     *
     * @return array[] each: ['type_id'=>int,'type_name'=>string,'brand'=>string,
     *                        'model'=>string,'assets'=>int]
     */
    public function get_fleet_brand_models() {
        if (!$this->db->table_exists('equipment')) return array();

        $rows = $this->db->select('e.equipment_type_id, e.brand, e.model, et.name AS type_name, COUNT(*) AS assets')
            ->from('equipment e')
            ->join('equipment_types et', 'et.id = e.equipment_type_id', 'left')
            ->where('e.status !=', 'Retired')
            ->where('e.brand IS NOT NULL', NULL, FALSE)
            ->where('e.brand !=', '')
            ->group_by('e.equipment_type_id, e.brand, e.model, et.name')
            ->order_by('et.name')->order_by('e.brand')->order_by('e.model')
            ->get()->result();

        $out = array();
        foreach ($rows as $r) {
            $out[] = array(
                'type_id'   => (int)$r->equipment_type_id,
                'type_name' => (string)($r->type_name ?: '—'),
                'brand'     => self::clean_scope_key($r->brand),
                'model'     => self::clean_scope_key(isset($r->model) ? $r->model : ''),
                'assets'    => (int)$r->assets,
            );
        }
        return $out;
    }

    /**
     * Inventory lines that hold a fluid grade (`materials.lube_type_id`, 0020).
     *
     * Purely a read for the specification register: lubricants are not stock
     * items in this application, so this link never moves stock and never
     * touches the consumption ledger. Returns an empty map on a database where
     * the column or table is missing.
     *
     * @return array lube_type_id => array of ['item_code','description','balance','location']
     */
    public function get_stock_lines_by_lube() {
        $out = array();
        if (!$this->db->table_exists('materials')
            || !$this->db->field_exists('lube_type_id', 'materials')) {
            return $out;
        }

        $rows = $this->db->select('id, item_code, description, final_qty, location, lube_type_id')
            ->from('materials')
            ->where('lube_type_id IS NOT NULL', NULL, FALSE)
            ->order_by('item_code')
            ->get()->result();

        foreach ($rows as $r) {
            $lid = (int)$r->lube_type_id;
            if (!isset($out[$lid])) $out[$lid] = array();
            $out[$lid][] = array(
                'id'          => (int)$r->id,
                'item_code'   => (string)$r->item_code,
                'description' => (string)$r->description,
                'balance'     => (float)$r->final_qty,
                'location'    => (string)($r->location ?: ''),
            );
        }
        return $out;
    }

    /**
     * Normalise a scope key for comparison. Case and runs of whitespace are
     * ignored ("cat 745" ≡ "CAT  745") and an empty/NULL value means "not
     * restricted", stored as '' in the table.
     */
    public static function clean_scope_key($value) {
        $s = trim((string)$value);
        if ($s === '') return '';
        $s = preg_replace('/\s+/', ' ', $s);
        if (function_exists('mb_strtoupper')) $s = mb_strtoupper($s, 'UTF-8');
        else $s = strtoupper($s);
        return $s;
    }

    public function get_consumption_by_id($id) {
        $row = $this->db->select('lc.*, lt.name as lube_name, lt.grade as lube_grade, lt.unit, lt.category, lt.unit_cost,
                                  e.registration_no, e.brand, e.model, et.name as type_name,
                                  wo.wo_number, wo.title as wo_title, wo.status as wo_status,
                                  CONCAT(u.first_name," ",u.last_name) as recorded_by_name')
            ->from('lube_consumption lc')
            ->join('lube_types lt', 'lt.id = lc.lube_type_id')
            ->join('equipment e', 'e.id = lc.equipment_id')
            ->join('equipment_types et', 'et.id = e.equipment_type_id', 'left')
            ->join('work_orders wo', 'wo.id = lc.work_order_id', 'left')
            ->join('users u', 'u.id = lc.recorded_by', 'left')
            ->where('lc.id', (int)$id)
            ->get()
            ->row();
        if ($row) {
            $row->line_cost = round((float)$row->quantity_used * (float)($row->unit_cost ?? 0), 2);
        }
        return $row;
    }

    /**
     * Single-pass O(1) SQL Ledger Overview (<= 5 flat SQL queries regardless of
     * fleet/log size) hydrating the entire `/lubricants` board, KPIs, monthly
     * summary cards, budget burn, and PM compliance matrix.
     */
    public function get_ledger_overview($monthRaw) {
        $month = self::clean_month($monthRaw);
        $parts = explode('-', $month);
        $year  = (int)$parts[0];
        $mNum  = (int)$parts[1];
        $from  = $month . '-01';
        $to    = date('Y-m-t', strtotime($from));

        $rows = $this->db->select('lc.*, lt.name as lube_name, lt.grade as lube_grade, lt.unit, lt.category, lt.unit_cost,
                                   e.registration_no, e.brand, e.model, et.name as type_name,
                                   wo.wo_number, wo.title as wo_title,
                                   CONCAT(u.first_name," ",u.last_name) as recorded_by_name')
            ->from('lube_consumption lc')
            ->join('lube_types lt', 'lt.id = lc.lube_type_id')
            ->join('equipment e', 'e.id = lc.equipment_id')
            ->join('equipment_types et', 'et.id = e.equipment_type_id', 'left')
            ->join('work_orders wo', 'wo.id = lc.work_order_id', 'left')
            ->join('users u', 'u.id = lc.recorded_by', 'left')
            ->where('lc.consumption_date >=', $from)
            ->where('lc.consumption_date <=', $to)
            ->order_by('lc.consumption_date', 'DESC')
            ->order_by('lc.id', 'DESC')
            ->get()
            ->result();

        $lubeTypes  = $this->get_all_types();
        $budgetRows = $this->db->where('year', $year)->where('month', $mNum)->get('lube_budget')->result();
        $pmReq      = $this->get_pm_driven_requirement($from, $to);

        $budgetByType = array();
        $totalBudgetCost = 0.0;
        foreach ($budgetRows as $b) {
            $lid = (int)$b->lube_type_id;
            $budgetByType[$lid] = $b;
            $totalBudgetCost += (float)($b->budget_cost ?? 0);
        }

        $actualByType = array();
        $totalActualCost = 0.0;
        $totalQtyUsed    = 0.0;
        $overSpecCnt     = 0;
        $linkedWoCnt     = 0;
        $machinesMap     = array();

        foreach ($rows as $r) {
            $lid  = (int)$r->lube_type_id;
            $qty  = (float)$r->quantity_used;
            $uCost = isset($budgetByType[$lid]) && (float)$budgetByType[$lid]->unit_cost > 0
                ? (float)$budgetByType[$lid]->unit_cost
                : (float)($r->unit_cost ?? 0);
            $r->effective_unit_cost = $uCost;
            $r->line_cost           = round($qty * $uCost, 2);

            $totalActualCost += $r->line_cost;
            $totalQtyUsed    += $qty;
            if ($r->variance !== NULL && (float)$r->variance > 0.0001) $overSpecCnt++;
            if (!empty($r->work_order_id)) $linkedWoCnt++;
            if (!empty($r->registration_no)) $machinesMap[(string)$r->registration_no] = TRUE;

            if (!isset($actualByType[$lid])) {
                $actualByType[$lid] = (object)array(
                    'lube_type_id' => $lid,
                    'lube_name'    => (string)$r->lube_name,
                    'lube_grade'   => (string)($r->lube_grade ?? ''),
                    'category'     => (string)$r->category,
                    'unit'         => (string)$r->unit,
                    'total_used'   => 0.0,
                    'total_rec'    => 0.0,
                    'total_cost'   => 0.0,
                    'records'      => 0,
                );
            }
            $actualByType[$lid]->total_used += $qty;
            $actualByType[$lid]->total_rec  += (float)($r->recommended_qty ?? 0);
            $actualByType[$lid]->total_cost += $r->line_cost;
            $actualByType[$lid]->records++;
        }

        foreach ($actualByType as $s) {
            $s->avg_used = $s->records > 0 ? round($s->total_used / $s->records, 2) : 0.0;
        }

        // Fold approved substitutes into the fill they replace, exactly as
        // get_compliance_report() does — otherwise the two screens disagree
        // for the same month. A grade that is its own fill maps to itself.
        $gradeMap = $this->grade_map();
        $folded = array();
        foreach ($actualByType as $lid => $s) {
            $fill = isset($gradeMap[$lid]) ? (int)$gradeMap[$lid] : (int)$lid;
            if (!isset($folded[$fill])) $folded[$fill] = $s;
            else {
                $folded[$fill]->total_used += $s->total_used;
                $folded[$fill]->total_rec  += $s->total_rec;
                $folded[$fill]->total_cost += $s->total_cost;
                $folded[$fill]->records    += $s->records;
                $folded[$fill]->avg_used    = $folded[$fill]->records > 0
                    ? round($folded[$fill]->total_used / $folded[$fill]->records, 2) : 0.0;
            }
        }
        $actualByType = $folded;

        // Build PM Compliance rows identically to get_compliance_report() without extra DB queries
        $compliance = array();
        foreach ($lubeTypes as $t) {
            $lid    = (int)$t->id;
            $reqQty = isset($pmReq[$lid]) ? (float)$pmReq[$lid]['qty'] : 0.0;
            $reqSvc = isset($pmReq[$lid]) ? (int)$pmReq[$lid]['services'] : 0;
            $actQty = isset($actualByType[$lid]) ? (float)$actualByType[$lid]->total_used : 0.0;
            $actRec = isset($actualByType[$lid]) ? (int)$actualByType[$lid]->records : 0;
            $bgtQty = isset($budgetByType[$lid]) ? (float)($budgetByType[$lid]->budget_qty ?? 0) : 0.0;

            if ($reqQty <= 0 && $actQty <= 0 && $bgtQty <= 0) continue;

            $var = round($actQty - $reqQty, 2);
            $compliance[] = array(
                'lube_type_id'      => $lid,
                'lube_name'         => (string)$t->name,
                'grade'             => (string)($t->grade ?? ''),
                'category'          => (string)$t->category,
                'unit'              => (string)$t->unit,
                'required_qty'      => $reqQty,
                'required_services' => $reqSvc,
                'budget_qty'        => $bgtQty,
                'actual_qty'        => $actQty,
                'actual_records'    => $actRec,
                'variance'          => $var,
                'variance_pct'      => $reqQty > 0 ? round(($var / $reqQty) * 100, 1) : NULL,
            );
        }

        return array(
            'month'      => $month,
            'year'       => $year,
            'month_num'  => $mNum,
            'rows'       => $rows,
            'lube_types' => $lubeTypes,
            'summary'    => array_values($actualByType),
            'compliance' => $compliance,
            'kpi'        => array(
                'records'         => count($rows),
                'total_qty'       => round($totalQtyUsed, 1),
                'actual_cost'     => round($totalActualCost, 2),
                'budget_cost'     => round($totalBudgetCost, 2),
                'over_spec_count' => $overSpecCnt,
                'linked_wo_count' => $linkedWoCnt,
                'machines_count'  => count($machinesMap),
            ),
        );
    }

    /**
     * Single-pass O(1) SQL Budget Overview (<= 5 flat SQL queries) hydrating
     * `/lubricants/budget` with Planned Budget vs PM Requirement vs Actual MTD Spend.
     */
    public function get_budget_overview($year, $month) {
        $year  = max(2000, min(2100, (int)$year));
        $month = max(1, min(12, (int)$month));
        $ym    = sprintf('%04d-%02d', $year, $month);
        $from  = $ym . '-01';
        $to    = date('Y-m-t', strtotime($from));

        $lubeTypes  = $this->get_all_types();
        $budgetData = $this->get_budget($year, $month);
        $pmReq      = $this->get_pm_driven_requirement($from, $to);

        $actualRows = $this->db->select('lc.lube_type_id, SUM(lc.quantity_used) as actual_qty, COUNT(*) as records')
            ->from('lube_consumption lc')
            ->where('lc.consumption_date >=', $from)
            ->where('lc.consumption_date <=', $to)
            ->group_by('lc.lube_type_id')
            ->get()
            ->result();
        $actualMap = array();
        foreach ($actualRows as $ar) {
            $actualMap[(int)$ar->lube_type_id] = $ar;
        }

        $lines = array();
        $totals = array(
            'budget_qty'  => 0.0,
            'budget_cost' => 0.0,
            'pm_req_qty'  => 0.0,
            'actual_qty'  => 0.0,
            'actual_cost' => 0.0,
        );

        foreach ($lubeTypes as $lt) {
            $lid   = (int)$lt->id;
            $b     = isset($budgetData[$lid]) ? $budgetData[$lid] : NULL;
            $bQty  = $b ? (float)$b->budget_qty : 0.0;
            $bCost = ($b && (float)$b->unit_cost > 0) ? (float)$b->unit_cost : (float)($lt->unit_cost ?? 0);
            $bTot  = $b ? (float)$b->budget_cost : 0.0;

            $reqQty = isset($pmReq[$lid]) ? (float)$pmReq[$lid]['qty'] : 0.0;
            $reqSvc = isset($pmReq[$lid]) ? (int)$pmReq[$lid]['services'] : 0;

            $actQty  = isset($actualMap[$lid]) ? (float)$actualMap[$lid]->actual_qty : 0.0;
            $actRecs = isset($actualMap[$lid]) ? (int)$actualMap[$lid]->records : 0;
            $actCost = round($actQty * $bCost, 2);

            $totals['budget_qty']  += $bQty;
            $totals['budget_cost'] += $bTot;
            $totals['pm_req_qty']  += $reqQty;
            $totals['actual_qty']  += $actQty;
            $totals['actual_cost'] += $actCost;

            $lines[] = (object)array(
                'id'              => $lid,
                'name'            => (string)$lt->name,
                'grade'           => (string)($lt->grade ?? ''),
                'category'        => (string)$lt->category,
                'unit'            => (string)$lt->unit,
                'default_cost'    => (float)($lt->unit_cost ?? 0),
                'has_saved_row'   => ($b !== NULL),
                'budget_qty'      => $b ? (float)$b->budget_qty : NULL,
                'unit_cost'       => $b ? (float)$b->unit_cost : (float)($lt->unit_cost ?? 0),
                'budget_cost'     => $bTot,
                'pm_req_qty'      => $reqQty,
                'pm_services'     => $reqSvc,
                'actual_qty'      => $actQty,
                'actual_records'  => $actRecs,
                'actual_cost'     => $actCost,
                'remaining_cost'  => round($bTot - $actCost, 2),
                'utilization_pct' => $bTot > 0 ? round(($actCost / $bTot) * 100, 1) : NULL,
            );
        }

        $totals['remaining_cost']  = round($totals['budget_cost'] - $totals['actual_cost'], 2);
        $totals['utilization_pct'] = $totals['budget_cost'] > 0
            ? round(($totals['actual_cost'] / $totals['budget_cost']) * 100, 1)
            : NULL;

        return array(
            'year'        => $year,
            'month'       => $month,
            'lube_types'  => $lubeTypes,
            'budget_data' => $budgetData,
            'lines'       => $lines,
            'totals'      => $totals,
        );
    }

    public function get_consumption($filter = array()) {
        $this->db->select('lc.*, lt.name as lube_name, lt.grade as lube_grade, lt.unit, lt.category, lt.unit_cost,
                           e.registration_no, wo.wo_number,
                           CONCAT(u.first_name," ",u.last_name) as recorded_by_name')
            ->from('lube_consumption lc')
            ->join('lube_types lt', 'lt.id = lc.lube_type_id')
            ->join('equipment e', 'e.id = lc.equipment_id')
            ->join('work_orders wo', 'wo.id = lc.work_order_id', 'left')
            ->join('users u', 'u.id = lc.recorded_by', 'left');

        if (!empty($filter['month'])) {
            $cleanMonth = self::clean_month($filter['month']);
            $from = $cleanMonth . '-01';
            $to   = date('Y-m-t', strtotime($from));
            $this->db->where('lc.consumption_date >=', $from)->where('lc.consumption_date <=', $to);
        }
        if (!empty($filter['equipment_id'])) $this->db->where('lc.equipment_id', (int)$filter['equipment_id']);
        if (!empty($filter['lube_type_id'])) $this->db->where('lc.lube_type_id', (int)$filter['lube_type_id']);

        return $this->db->order_by('lc.consumption_date', 'DESC')->get()->result();
    }

    public function get_by_equipment($equipment_id) {
        return $this->db->select('lc.*, lt.name as lube_name, lt.unit')->from('lube_consumption lc')
            ->join('lube_types lt', 'lt.id = lc.lube_type_id')
            ->where('lc.equipment_id', (int)$equipment_id)->order_by('lc.consumption_date', 'DESC')->get()->result();
    }

    public function get_monthly_summary($month) {
        $cleanMonth = self::clean_month($month);
        $from = $cleanMonth . '-01';
        $to   = date('Y-m-t', strtotime($from));
        return $this->db->select('lc.lube_type_id, lt.name as lube_name, lt.category, lt.unit,
                                  SUM(lc.quantity_used) as total_used, AVG(lc.quantity_used) as avg_used,
                                  SUM(lc.recommended_qty) as total_rec, COUNT(*) as records')
            ->from('lube_consumption lc')
            ->join('lube_types lt', 'lt.id = lc.lube_type_id')
            ->where('lc.consumption_date >=', $from)
            ->where('lc.consumption_date <=', $to)
            ->group_by('lc.lube_type_id, lt.name, lt.category, lt.unit')
            ->order_by('lt.category')->get()->result();
    }

    public function get_budget($year, $month) {
        $records = $this->db->select('lb.*, lt.name as lube_name, lt.unit')
            ->from('lube_budget lb')->join('lube_types lt', 'lt.id = lb.lube_type_id')
            ->where('lb.year', (int)$year)->where('lb.month', (int)$month)->get()->result();
        $indexed = array();
        foreach ($records as $r) { $indexed[$r->lube_type_id] = $r; }
        return $indexed;
    }

    /**
     * Batch O(1) SQL 2-Month PM Lubricant Forecast (<= 2 SQL queries total;
     * eliminates legacy 2 + 2N per-schedule query explosion).
     */
    public function get_monthly_forecast() {
        $m0 = date('Y-m');
        // Anchor to the first day: '+1 month' from Jan 31 can skip February.
        $m1 = date('Y-m', strtotime($m0 . '-01 +1 month'));
        $globalFrom = $m0 . '-01';
        $globalTo   = date('Y-m-t', strtotime($m1 . '-01'));

        $schedules = $this->db->select('ps.next_due_date, e.equipment_type_id, e.brand, e.model')
            ->from('pm_schedules ps')
            ->join('equipment e', 'e.id = ps.equipment_id')
            ->where('ps.status', 'Active')
            ->where('ps.next_due_date >=', $globalFrom)
            ->where('ps.next_due_date <=', $globalTo)
            ->get()
            ->result();

        // Same machine-specific resolution as get_pm_driven_requirement():
        // a model-level standard replaces its class default for that machine.
        $specCache = array();
        $result = array($m0 => array(), $m1 => array());
        foreach ($schedules as $pm) {
            $ym = substr((string)$pm->next_due_date, 0, 7);
            if (!isset($result[$ym])) continue;
            $et = (int)$pm->equipment_type_id;
            $key = $et . '|' . self::clean_scope_key(isset($pm->brand) ? $pm->brand : '')
                        . '|' . self::clean_scope_key(isset($pm->model) ? $pm->model : '');
            if (!isset($specCache[$key])) {
                $specCache[$key] = $this->get_specs_for_equipment($et,
                    isset($pm->brand) ? $pm->brand : NULL,
                    isset($pm->model) ? $pm->model : NULL);
            }
            foreach ($specCache[$key] as $entry) {
                $spec = $entry['spec'];
                $lid  = (int)$spec->lube_type_id;
                if (!isset($result[$ym][$lid])) $result[$ym][$lid] = 0.0;
                $result[$ym][$lid] += (float)$spec->recommended_qty;
            }
        }
        return $result;
    }

    /* ─── PM-DRIVEN LUBE REQUIREMENT (date + hours based) ────────────── */
    public function get_pm_driven_requirement($from, $to, $avg_daily_hrs = 20) {
        $schedules = $this->db->select('ps.*, e.equipment_type_id, e.current_hours, e.brand, e.model')
            ->from('pm_schedules ps')
            ->join('equipment e', 'e.id = ps.equipment_id')
            ->where('ps.status', 'Active')
            ->get()->result();

        // Specs are resolved per MACHINE, not per class: a CAT 745 and an XCMG
        // XDA45 of the same class may carry different sump capacities. The
        // resolution itself is memoised per (class, brand, model) so a large
        // fleet still runs a fixed number of lookups.
        $specCache = array();
        $specsFor = function ($type_id, $brand, $model) use (&$specCache) {
            $key = (int)$type_id . '|' . self::clean_scope_key($brand) . '|' . self::clean_scope_key($model);
            if (!isset($specCache[$key])) {
                $specCache[$key] = $this->get_specs_for_equipment($type_id, $brand, $model);
            }
            return $specCache[$key];
        };

        $today = date('Y-m-d');
        $requirement = array();

        foreach ($schedules as $ps) {
            $due_in_period = false;

            if (!empty($ps->next_due_date) && $ps->next_due_date >= $from && $ps->next_due_date <= $to) {
                $due_in_period = true;
            }

            if (!$due_in_period && $ps->interval_type === 'Hours'
                && $ps->next_due_hours !== null && $ps->current_hours !== null) {
                $hrs_remaining = (float)$ps->next_due_hours - (float)$ps->current_hours;
                if ($hrs_remaining < 0) $hrs_remaining = 0;
                if ($avg_daily_hrs > 0) {
                    $days_until     = (int)ceil($hrs_remaining / $avg_daily_hrs);
                    $projected_date = date('Y-m-d', strtotime($today . " +{$days_until} days"));
                    if ($projected_date >= $from && $projected_date <= $to) {
                        $due_in_period = true;
                    }
                }
            }

            if (!$due_in_period) continue;

            $applicable = $specsFor($ps->equipment_type_id,
                isset($ps->brand) ? $ps->brand : NULL,
                isset($ps->model) ? $ps->model : NULL);

            foreach ($applicable as $entry) {
                // `spec` is the Recommended grade, so a fill with approved
                // alternatives is still counted ONCE — the machine needs one
                // fill, whichever of its approved grades is used.
                $spec = $entry['spec'];
                $lid  = (int)$spec->lube_type_id;
                if (!isset($requirement[$lid])) {
                    $requirement[$lid] = array('lube_type_id' => $lid, 'qty' => 0.0, 'services' => 0);
                }
                $requirement[$lid]['qty'] += (float)$spec->recommended_qty;
                $requirement[$lid]['services']++;

                // Consumption is recorded against the grade actually used, so
                // an approved substitute has to be credited to this fill.
                $this->gradeToFill[$lid] = $lid;
                foreach (self::grade_ids($entry) as $grade_id) {
                    $this->gradeToFill[(int)$grade_id] = $lid;
                }
            }
        }

        return $requirement;
    }

    /* ─── COMPLIANCE REPORT: required (PM-driven) vs actual consumption ── */
    public function get_compliance_report($from, $to, $avg_daily_hrs = 20) {
        $required = $this->get_pm_driven_requirement($from, $to, $avg_daily_hrs);

        $actual = $this->db->select('lc.lube_type_id, SUM(lc.quantity_used) as total_used, COUNT(*) as records')
            ->from('lube_consumption lc')
            ->where('lc.consumption_date >=', $from)
            ->where('lc.consumption_date <=', $to)
            ->group_by('lc.lube_type_id')
            ->get()->result();

        $types = $this->db->order_by('category')->get('lube_types')->result();
        $byId = array();
        foreach ($types as $t) {
            $byId[$t->id] = array(
                'lube_type_id'      => $t->id,
                'lube_name'         => $t->name,
                'category'          => $t->category,
                'unit'              => $t->unit,
                'required_qty'      => 0.0,
                'required_services' => 0,
                'actual_qty'        => 0.0,
                'actual_records'    => 0,
            );
        }
        foreach ($required as $lid => $r) {
            if (isset($byId[$lid])) {
                $byId[$lid]['required_qty']      = $r['qty'];
                $byId[$lid]['required_services'] = $r['services'];
            }
        }
        // Consumption is recorded against the grade actually issued. An
        // approved substitute credits the fill it replaces, otherwise using the
        // alternative would read as a shortfall on the recommended grade.
        $gradeMap = $this->grade_map();
        foreach ($actual as $a) {
            $used = (int)$a->lube_type_id;
            $fill = isset($gradeMap[$used]) ? (int)$gradeMap[$used] : $used;
            if (!isset($byId[$fill])) continue;
            $byId[$fill]['actual_qty']     += (float)$a->total_used;
            $byId[$fill]['actual_records'] += (int)$a->records;
        }

        $rows = array();
        foreach ($byId as $row) {
            if ($row['required_qty'] <= 0 && $row['actual_qty'] <= 0) continue;
            $row['variance']     = round($row['actual_qty'] - $row['required_qty'], 2);
            $row['variance_pct'] = $row['required_qty'] > 0
                ? round($row['variance'] / $row['required_qty'] * 100, 1)
                : null;
            $rows[] = $row;
        }
        return $rows;
    }

    /* ─── YEARLY ROLLUP: 12 months of compliance + annual totals ───────── */
    public function get_yearly_compliance($year, $avg_daily_hrs = 20) {
        $year   = (int)$year;
        $months = array();
        $totals = array();

        for ($m = 1; $m <= 12; $m++) {
            $month_str = sprintf('%04d-%02d', $year, $m);
            $from = $month_str . '-01';
            $to   = date('Y-m-t', strtotime($from));

            $rows = $this->get_compliance_report($from, $to, $avg_daily_hrs);
            $months[$month_str] = $rows;

            foreach ($rows as $r) {
                $lid = $r['lube_type_id'];
                if (!isset($totals[$lid])) {
                    $totals[$lid] = array(
                        'lube_type_id'      => $r['lube_type_id'],
                        'lube_name'         => $r['lube_name'],
                        'category'          => $r['category'],
                        'unit'              => $r['unit'],
                        'required_qty'      => 0.0,
                        'required_services' => 0,
                        'actual_qty'        => 0.0,
                        'actual_records'    => 0,
                    );
                }
                $totals[$lid]['required_qty']      += $r['required_qty'];
                $totals[$lid]['required_services'] += $r['required_services'];
                $totals[$lid]['actual_qty']        += $r['actual_qty'];
                $totals[$lid]['actual_records']    += $r['actual_records'];
            }
        }

        $totalsOut = array();
        foreach ($totals as $t) {
            $t['variance']     = round($t['actual_qty'] - $t['required_qty'], 2);
            $t['variance_pct'] = $t['required_qty'] > 0
                ? round($t['variance'] / $t['required_qty'] * 100, 1)
                : null;
            $totalsOut[] = $t;
        }

        return array('year' => $year, 'months' => $months, 'totals' => $totalsOut);
    }
}
