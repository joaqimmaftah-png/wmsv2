<?php
defined('BASEPATH') OR exit('No direct script access allowed');

class Lubricants extends MY_Controller {

    public function __construct() {
        parent::__construct();
        $this->load->model('Lubricant_model');
        $this->load->model('Equipment_model');
    }

    /** Only Supervisor (1) and Storekeeper (3) may mutate lubricant records, specs & budgets. */
    protected function _can_lube_write() {
        return in_array((int)$this->role_id, array(1, 3), TRUE);
    }

    /** Common RBAC & currency context injected into every Lubricants view. */
    protected function _base_view_flags() {
        return array(
            'can_write'        => $this->_can_lube_write(),
            'can_manage_types' => $this->is_supervisor(),
            'can_view_reports' => in_array((int)$this->role_id, array(1, 4), TRUE),
            'currency_code'    => wms_site_currency(),
        );
    }

    /** Neutralize spreadsheet formula prefixes in both CSV and OpenXML XLSX cells. */
    protected function _csv_guard($val) {
        $s = (string)$val;
        if ($s !== '' && in_array($s[0], array('=', '+', '-', '@', "\t", "\r"), TRUE)) {
            return "'" . $s;
        }
        return $s;
    }

    /**
     * Build the filtered, sorted, machine-grouped, and optionally paginated
     * Lubricant Consumption dataset shared across index(), export_csv(), and export_xlsx().
     */
    protected function _build_ledger_dataset($paginate = TRUE) {
        $month = Lubricant_model::clean_month($this->input->get('month', TRUE));
        $ov    = $this->Lubricant_model->get_ledger_overview($month);
        $all   = $ov['rows'];

        $allowedTabs = array('all', 'over_variance', 'linked_wo', 'engine_hyd', 'unlinked');
        $tab = strtolower(trim((string)$this->input->get('tab', TRUE)));
        if (!in_array($tab, $allowedTabs, TRUE)) $tab = 'all';

        $qRaw = trim((string)$this->input->get('q', TRUE));
        if ($qRaw === '') {
            $qRaw = trim((string)$this->input->get('search', TRUE));
        }

        $eqFilter   = (int)$this->input->get('equipment_id');
        $lubeFilter = (int)$this->input->get('lube_type_id');
        $catFilter  = trim((string)$this->input->get('category', TRUE));

        $idsRaw = trim((string)$this->input->get('ids', TRUE));
        $idSet  = array();
        if ($idsRaw !== '') {
            foreach (explode(',', $idsRaw) as $tok) {
                $iv = (int)trim($tok);
                if ($iv > 0) $idSet[$iv] = TRUE;
            }
        }

        $tabCounts = array(
            'all'           => count($all),
            'over_variance' => 0,
            'linked_wo'     => 0,
            'engine_hyd'    => 0,
            'unlinked'      => 0,
        );
        foreach ($all as $r) {
            if ($r->variance !== NULL && (float)$r->variance > 0.0001) $tabCounts['over_variance']++;
            if (!empty($r->work_order_id)) $tabCounts['linked_wo']++;
            else $tabCounts['unlinked']++;
            if (in_array((string)$r->category, array('Engine Oil', 'Hydraulic Oil'), TRUE)) $tabCounts['engine_hyd']++;
        }

        $qLower = strtolower($qRaw);
        $filtered = array();
        foreach ($all as $c) {
            if (!empty($idSet) && !isset($idSet[(int)$c->id])) continue;

            if ($tab === 'over_variance' && !($c->variance !== NULL && (float)$c->variance > 0.0001)) continue;
            if ($tab === 'linked_wo' && empty($c->work_order_id)) continue;
            if ($tab === 'unlinked' && !empty($c->work_order_id)) continue;
            if ($tab === 'engine_hyd' && !in_array((string)$c->category, array('Engine Oil', 'Hydraulic Oil'), TRUE)) continue;

            if ($eqFilter > 0 && (int)$c->equipment_id !== $eqFilter) continue;
            if ($lubeFilter > 0 && (int)$c->lube_type_id !== $lubeFilter) continue;
            if ($catFilter !== '' && strcasecmp((string)$c->category, $catFilter) !== 0) continue;

            if ($qLower !== '') {
                $hay = strtolower(
                    (string)$c->registration_no . ' '
                    . (string)($c->brand ?? '') . ' '
                    . (string)($c->model ?? '') . ' '
                    . (string)$c->lube_name . ' '
                    . (string)($c->lube_grade ?? '') . ' '
                    . (string)$c->category . ' '
                    . (string)($c->wo_number ?? '') . ' '
                    . (string)($c->recorded_by_name ?? '') . ' '
                    . (string)($c->variance_reason ?? '') . ' '
                    . (string)($c->notes ?? '')
                );
                if (strpos($hay, $qLower) === FALSE) continue;
            }
            $filtered[] = $c;
        }

        $allowedSort = array('date', 'equipment', 'lube', 'qty', 'variance', 'cost');
        $sort = strtolower(trim((string)$this->input->get('sort', TRUE)));
        if (!in_array($sort, $allowedSort, TRUE)) $sort = 'date';
        $defaultDir = in_array($sort, array('date', 'qty', 'variance', 'cost'), TRUE) ? 'desc' : 'asc';
        $dirParam   = strtolower(trim((string)$this->input->get('dir', TRUE)));
        $dir        = in_array($dirParam, array('asc', 'desc'), TRUE) ? $dirParam : $defaultDir;
        $mul        = ($dir === 'asc') ? 1 : -1;

        usort($filtered, function ($a, $b) use ($sort, $mul) {
            switch ($sort) {
                case 'equipment':
                    $cmp = strcasecmp((string)$a->registration_no, (string)$b->registration_no);
                    break;
                case 'lube':
                    $cmp = strcasecmp((string)$a->lube_name, (string)$b->lube_name);
                    break;
                case 'qty':
                    $cmp = ((float)$a->quantity_used <=> (float)$b->quantity_used);
                    break;
                case 'variance':
                    $va = $a->variance !== NULL ? (float)$a->variance : -999999.0;
                    $vb = $b->variance !== NULL ? (float)$b->variance : -999999.0;
                    $cmp = ($va <=> $vb);
                    break;
                case 'cost':
                    $cmp = ((float)$a->line_cost <=> (float)$b->line_cost);
                    break;
                case 'date':
                default:
                    $cmp = strcmp((string)$a->consumption_date, (string)$b->consumption_date);
                    break;
            }
            if ($cmp === 0) {
                $cmp = ((int)$a->id <=> (int)$b->id);
            }
            return $cmp * $mul;
        });

        $viewMode = strtolower(trim((string)$this->input->get('view', TRUE)));
        if (!in_array($viewMode, array('table', 'groups', 'cards'), TRUE)) $viewMode = 'table';

        $allowedPP     = array(10, 25, 50, 100, 150);
        $perPage       = (int)$this->input->get('per_page');
        if (!in_array($perPage, $allowedPP, TRUE)) $perPage = 25;
        $totalFiltered = count($filtered);
        $totalPages    = max(1, (int)ceil($totalFiltered / $perPage));
        $page          = max(1, min((int)$this->input->get('page') ?: 1, $totalPages));
        $offset        = ($page - 1) * $perPage;
        $rows          = $paginate ? array_slice($filtered, $offset, $perPage) : $filtered;

        // Group current-page filtered records by verbatim Fleet Asset (`registration_no`) for "By Machine" view
        $groupsMap = array();
        foreach ($rows as $c) {
            $reg = (string)($c->registration_no ?: ('Asset #' . (int)$c->equipment_id));
            if (!isset($groupsMap[$reg])) {
                $groupsMap[$reg] = (object)array(
                    'registration_no' => $reg,
                    'model_label'     => trim((string)($c->brand ?? '') . ' ' . (string)($c->model ?? '')),
                    'records'         => array(),
                    'total_qty'       => 0.0,
                    'total_cost'      => 0.0,
                );
            }
            $g = $groupsMap[$reg];
            $g->records[]   = $c;
            $g->total_qty  += (float)$c->quantity_used;
            $g->total_cost += (float)$c->line_cost;
        }


        return array_merge($this->_base_view_flags(), array(
            'consumption'    => $rows,
            'groups'         => array_values($groupsMap),
            'summary'        => $ov['summary'],
            'compliance'     => $ov['compliance'],
            'kpi'            => $ov['kpi'],
            'lube_types'     => $ov['lube_types'],
            'equipment'      => $this->Equipment_model->get_all_active(),
            'tab_counts'     => $tabCounts,
            'tab'            => $tab,
            'q'              => $qRaw,
            'filter'         => array(
                'month'        => $month,
                'equipment_id' => $eqFilter > 0 ? $eqFilter : '',
                'lube_type_id' => $lubeFilter > 0 ? $lubeFilter : '',
                'category'     => $catFilter,
                'search'       => $qRaw,
            ),
            'sort'           => $sort,
            'dir'            => $dir,
            'view_mode'      => $viewMode,
            'per_page'       => $perPage,
            'allowed_pp'     => $allowedPP,
            'current_page'   => $page,
            'total_pages'    => $totalPages,
            'total_filtered' => $totalFiltered,
            'offset'         => $offset,
            'page_title'     => 'Lubricants & Consumables',
        ));
    }

    /* ── LEDGER BOARD ───────────────────────────────────── */
    public function index() {
        $data = $this->_build_ledger_dataset(TRUE);
        $this->render('lubricants/index', $data);
    }

    /* ── SLIDE-OVER CONSUMPTION DOSSIER JSON ────────────── */
    public function summary_json($id) {
        $row = $this->Lubricant_model->get_consumption_by_id((int)$id);
        if (!$row) {
            $this->json(array('ok' => FALSE, 'error' => 'Consumption record not found.'), 404);
            return;
        }
        $this->json(array(
            'ok'     => TRUE,
            'record' => array(
                'id'               => (int)$row->id,
                'consumption_date' => (string)$row->consumption_date,
                'equipment_id'     => (int)$row->equipment_id,
                'registration_no'  => (string)$row->registration_no,
                'machine_meta'     => trim((string)($row->brand ?? '') . ' ' . (string)($row->model ?? '')),
                'type_name'        => (string)($row->type_name ?: '—'),
                'equipment_hours'  => $row->equipment_hours !== NULL ? (float)$row->equipment_hours : NULL,
                'lube_name'        => (string)$row->lube_name,
                'lube_grade'       => (string)($row->lube_grade ?: '—'),
                'category'         => (string)$row->category,
                'unit'             => (string)$row->unit,
                'quantity_used'    => (float)$row->quantity_used,
                'recommended_qty'  => $row->recommended_qty !== NULL ? (float)$row->recommended_qty : NULL,
                'variance'         => $row->variance !== NULL ? (float)$row->variance : NULL,
                'variance_reason'  => (string)($row->variance_reason ?: '—'),
                'notes'            => (string)($row->notes ?: '—'),
                'unit_cost'        => (float)($row->unit_cost ?? 0),
                'line_cost'        => (float)$row->line_cost,
                'currency'         => wms_site_currency(),
                'work_order_id'    => $row->work_order_id ? (int)$row->work_order_id : NULL,
                'wo_number'        => (string)($row->wo_number ?: ''),
                'wo_title'         => (string)($row->wo_title ?: ''),
                'recorded_by_name' => trim((string)($row->recorded_by_name ?: 'System')),
                'can_write'        => $this->_can_lube_write(),
            ),
        ));
    }

    /* ── UTF-8 BOM CSV EXPORT (CONSUMPTION LEDGER) ──────── */
    public function export_csv() {
        $data = $this->_build_ledger_dataset(FALSE);
        $rows = $data['consumption'];
        $ccy  = $data['currency_code'];

        $filename = 'lubricants-' . $data['filter']['month'] . '.csv';
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Pragma: no-cache');
        header('Expires: 0');

        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");

        fputcsv($out, array(
            'Record ID', 'Date', 'Fleet Asset', 'Machine Brand/Model', 'SMR Hours',
            'Lubricant', 'Grade', 'Category', 'Unit',
            'Qty Used', 'OEM Recommended', 'Variance',
            'Unit Cost (' . $ccy . ')', 'Line Cost (' . $ccy . ')',
            'Work Order', 'Recorded By', 'Variance Reason', 'Notes',
        ));

        foreach ($rows as $c) {
            fputcsv($out, array(
                (int)$c->id,
                (string)$c->consumption_date,
                $this->_csv_guard($c->registration_no ?? ''),
                $this->_csv_guard(trim((string)($c->brand ?? '') . ' ' . (string)($c->model ?? ''))),
                $c->equipment_hours !== NULL ? (float)$c->equipment_hours : '',
                $this->_csv_guard($c->lube_name ?? ''),
                $this->_csv_guard($c->lube_grade ?? ''),
                $this->_csv_guard($c->category ?? ''),
                $this->_csv_guard($c->unit ?? 'L'),
                number_format((float)$c->quantity_used, 2, '.', ''),
                $c->recommended_qty !== NULL ? number_format((float)$c->recommended_qty, 2, '.', '') : '',
                $c->variance !== NULL ? number_format((float)$c->variance, 2, '.', '') : '',
                number_format((float)($c->effective_unit_cost ?? 0), 2, '.', ''),
                number_format((float)($c->line_cost ?? 0), 2, '.', ''),
                $this->_csv_guard($c->wo_number ?? ''),
                $this->_csv_guard(trim((string)($c->recorded_by_name ?? ''))),
                $this->_csv_guard($c->variance_reason ?? ''),
                $this->_csv_guard($c->notes ?? ''),
            ));
        }
        fclose($out);
        exit;
    }

    /* ── STYLED OPENXML XLSX EXPORT (CONSUMPTION LEDGER) ── */
    public function export_xlsx() {
        $this->load->helper('xlsx');
        $data = $this->_build_ledger_dataset(FALSE);
        $rows = $data['consumption'];
        $ccy  = $data['currency_code'];

        $xlsx  = new XlsxWriter();
        $sHdr  = 'bold|fontSize:10|fontName:Arial|align:center|valign:middle|bg:1E3A8A|fg:FFFFFF|border:thin|wrap';
        $sCell = 'fontSize:10|fontName:Arial|valign:middle|border:thin|wrap';
        $sC    = 'fontSize:10|fontName:Arial|align:center|valign:middle|border:thin';
        $sOver = 'bold|fontSize:10|fontName:Arial|align:center|valign:middle|border:thin|bg:FEE2E2|fg:991B1B';
        $sGood = 'bold|fontSize:10|fontName:Arial|align:center|valign:middle|border:thin|bg:DCFCE7|fg:166534';
        foreach (array($sHdr, $sCell, $sC, $sOver, $sGood) as $st) {
            $xlsx->registerStyle($st);
        }

        $xlsx->addSheet('Lubricants ' . $data['filter']['month']);
        $widths = array(1=>10, 2=>13, 3=>16, 4=>12, 5=>20, 6=>12, 7=>16, 8=>8, 9=>12, 10=>12, 11=>12, 12=>14, 13=>15, 14=>18, 15=>24);
        foreach ($widths as $col => $w) {
            $xlsx->setColWidth($col, $w);
        }
        $xlsx->writeRow(array(
            'ID', 'DATE', 'FLEET ASSET', 'SMR HRS', 'LUBRICANT', 'GRADE', 'CATEGORY', 'UNIT',
            'QTY USED', 'OEM STD', 'VARIANCE', 'COST (' . $ccy . ')', 'WORK ORDER', 'RECORDED BY', 'VARIANCE REASON',
        ), $sHdr);
        $xlsx->freezePane('A2');
        $xlsx->setAutoFilter('A1:O1');

        foreach ($rows as $c) {
            $vStyle = ($c->variance !== NULL && (float)$c->variance > 0.0001) ? $sOver : ($c->variance !== NULL ? $sGood : $sC);
            $xlsx->writeRowStyled(array(
                array('v' => (int)$c->id, 's' => $sC),
                array('v' => (string)$c->consumption_date, 's' => $sC),
                array('v' => $this->_csv_guard($c->registration_no ?? ''), 's' => $sC),
                array('v' => $c->equipment_hours !== NULL ? (float)$c->equipment_hours : '', 's' => $sC),
                array('v' => $this->_csv_guard($c->lube_name ?? ''), 's' => $sCell),
                array('v' => $this->_csv_guard($c->lube_grade ?? ''), 's' => $sC),
                array('v' => $this->_csv_guard($c->category ?? ''), 's' => $sC),
                array('v' => $this->_csv_guard($c->unit ?? 'L'), 's' => $sC),
                array('v' => round((float)$c->quantity_used, 2), 's' => $sC),
                array('v' => $c->recommended_qty !== NULL ? round((float)$c->recommended_qty, 2) : '', 's' => $sC),
                array('v' => $c->variance !== NULL ? round((float)$c->variance, 2) : '', 's' => $vStyle),
                array('v' => round((float)($c->line_cost ?? 0), 2), 's' => $sC),
                array('v' => $this->_csv_guard($c->wo_number ?? ''), 's' => $sC),
                array('v' => $this->_csv_guard(trim((string)($c->recorded_by_name ?? ''))), 's' => $sCell),
                array('v' => $this->_csv_guard($c->variance_reason ?? ''), 's' => $sCell),
            ));
        }

        $fname = 'Lubricants_' . str_replace('-', '', $data['filter']['month']) . '_' . date('His') . '.xlsx';
        $tmp   = wms_temp_path($fname);
        $xlsx->save($tmp);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $fname . '"');
        header('Content-Length: ' . filesize($tmp));
        header('Cache-Control: max-age=0');
        readfile($tmp);
        @unlink($tmp);
        exit;
    }

    /* ── RECORD CONSUMPTION ─────────────────────────────── */
    public function record() {
        if (!$this->_can_lube_write()) {
            $this->session->set_flashdata('error', 'Access denied.');
            redirect('lubricants');
            return;
        }

        if ($this->input->method() === 'post') {
            $lube_type_id = (int)$this->input->post('lube_type_id', TRUE);
            $equipment_id = (int)$this->input->post('equipment_id', TRUE);
            $qty_used     = (float)$this->input->post('quantity_used', TRUE);
            $wo_id        = (int)$this->input->post('work_order_id', TRUE);

            $eq = $equipment_id > 0 ? $this->Equipment_model->get_by_id($equipment_id) : NULL;
            if (!$eq) {
                $this->session->set_flashdata('error', 'The selected equipment was not found.');
                redirect('lubricants/record');
                return;
            }

            $lt = $lube_type_id > 0 ? $this->Lubricant_model->get_type_by_id($lube_type_id) : NULL;
            if (!$lt) {
                $this->session->set_flashdata('error', 'The selected lubricant type was not found.');
                redirect('lubricants/record');
                return;
            }

            if ($qty_used <= 0) {
                $this->session->set_flashdata('error', 'Quantity used must be greater than zero.');
                redirect('lubricants/record');
                return;
            }

            if ($wo_id > 0) {
                $wo = $this->db->select('id, equipment_id')->where('id', $wo_id)->get('work_orders')->row();
                if (!$wo || (int)$wo->equipment_id !== $equipment_id) {
                    $this->session->set_flashdata('error', 'The selected work order does not belong to that machine.');
                    redirect('lubricants/record');
                    return;
                }
            }

            $dateRaw = trim((string)$this->input->post('consumption_date', TRUE));
            $cDate   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateRaw) ? $dateRaw : date('Y-m-d');
            $hrsRaw  = trim((string)$this->input->post('equipment_hours', TRUE));
            $eqHours = ($hrsRaw !== '' && is_numeric($hrsRaw)) ? max(0.0, (float)$hrsRaw) : NULL;

            // The baseline that governs THIS machine AND this grade: a
            // brand/model row beats the class default (review 2026-11 §1), and
            // an approved alternative is measured against its own OEM quantity
            // (0021) rather than the recommended grade's.
            $spec     = $this->Lubricant_model->get_grade_spec($eq->equipment_type_id, $lube_type_id,
                                                               $eq->brand, $eq->model);
            $rec_qty  = $spec ? (float)$spec->recommended_qty : NULL;
            $variance = $rec_qty !== NULL ? round($qty_used - $rec_qty, 2) : NULL;

            $row = array(
                'work_order_id'    => $wo_id > 0 ? $wo_id : NULL,
                'equipment_id'     => $equipment_id,
                'lube_type_id'     => $lube_type_id,
                'quantity_used'    => round($qty_used, 2),
                'recommended_qty'  => $rec_qty,
                'variance'         => $variance,
                'variance_reason'  => trim((string)$this->input->post('variance_reason', TRUE)) ?: NULL,
                'consumption_date' => $cDate,
                'recorded_by'      => $this->user_id,
                'equipment_hours'  => $eqHours,
                'notes'            => trim((string)$this->input->post('notes', TRUE)) ?: NULL,
            );

            $this->db->insert('lube_consumption', $row);
            $this->session->set_flashdata('success', 'Consumption recorded.');
            redirect('lubricants?month=' . substr($cDate, 0, 7));
            return;
        }

        // The standards that apply to each machine, so the form can show the
        // OEM quantity for the selected asset (and flag a typed quantity that
        // differs) before the entry is saved. Keyed by equipment id.
        $specs_by_equipment = array();
        foreach ($this->Equipment_model->get_all_active() as $eq_row) {
            $applicable = $this->Lubricant_model->get_specs_for_equipment(
                $eq_row->equipment_type_id, $eq_row->brand, $eq_row->model);
            $map = array();
            foreach ($applicable as $entry) {
                // Each approved grade carries its OWN fill quantity (0021): a
                // substitute's baseline is that grade's quantity, not the
                // recommended row's, so the variance shown is the one the OEM
                // specifies for the fluid actually being issued. The fill itself
                // is still counted once for requirement and compliance.
                $alts = array();
                foreach ($entry['grades'] as $g) {
                    $alts[] = trim((string)$g->lube_name . ((string)$g->lube_grade !== '' ? ' ' . $g->lube_grade : ''));
                }
                foreach ($entry['grades'] as $g) {
                    $is_fill = (int)$g->lube_type_id === (int)$entry['spec']->lube_type_id;
                    $grade_qty = isset($g->recommended_qty) ? (float)$g->recommended_qty : 0.0;
                    if ($grade_qty <= 0) $grade_qty = (float)$entry['spec']->recommended_qty;
                    $map[(int)$g->lube_type_id] = array(
                        'qty'        => $grade_qty,
                        'unit'       => (string)(isset($g->unit) && $g->unit !== '' ? $g->unit : $entry['spec']->unit),
                        'scope'      => $entry['label'],
                        'is_fill'    => $is_fill,
                        'grades'     => $alts,
                    );
                }
            }
            $specs_by_equipment[(int)$eq_row->id] = $map;
        }

        $data = array_merge($this->_base_view_flags(), array(
            'lube_types'         => $this->Lubricant_model->get_all_types(),
            'equipment'          => $this->Equipment_model->get_all_active(),
            'specs_by_equipment' => $specs_by_equipment,
            'open_wos'   => $this->db->select('w.id, w.wo_number, w.title, w.equipment_id, e.registration_no')
                ->from('work_orders w')
                ->join('equipment e', 'e.id = w.equipment_id', 'left')
                ->where_in('w.status', array('Open', 'In Progress', 'Waiting Parts', 'Waiting Tools'))
                ->order_by('w.created_at', 'DESC')->limit(300)->get()->result(),
            'page_title' => 'Record Consumption',
        ));
        $this->render('lubricants/record', $data);
    }

    /* ── LUBE TYPES MASTER ──────────────────────────────── */
    public function types() {
        if ($this->input->method() === 'post') {
            if (!$this->is_supervisor()) {
                $this->session->set_flashdata('error', 'Access denied.');
                redirect('lubricants/types');
                return;
            }
            $name = trim((string)$this->input->post('name', TRUE));
            $category = trim((string)$this->input->post('category', TRUE));
            $unit = trim((string)$this->input->post('unit', TRUE)) ?: 'L';
            $grade = trim((string)$this->input->post('grade', TRUE));
            $description = trim((string)$this->input->post('description', TRUE));
            $costRaw = trim((string)$this->input->post('unit_cost', TRUE));
            $cost = $costRaw === '' ? 0.0 : (is_numeric($costRaw) ? (float)$costRaw : -1.0);
            if ($name === '' || strlen($name) > 100 || strlen($grade) > 50
                || strlen($description) > 300 || !in_array($category, Lubricant_model::$CATEGORIES, TRUE)
                || !in_array($unit, array('L', 'Kg', 'Pcs'), TRUE)
                || !is_finite($cost) || $cost < 0 || $cost > 99999999.99) {
                $this->session->set_flashdata('error', 'Type not saved: check name, category, unit, cost and field lengths.');
                redirect('lubricants/types');
                return;
            }
            $row = array(
                'name'        => $name,
                'category'    => $category,
                'grade'       => $grade !== '' ? $grade : NULL,
                'unit'        => $unit,
                'unit_cost'   => round($cost, 2),
                'description' => $description !== '' ? $description : NULL,
            );
            if (!$this->db->insert('lube_types', $row)) {
                $this->session->set_flashdata('error', 'Lube type could not be saved. Please try again.');
            } else {
                $this->session->set_flashdata('success', 'Lube type added.');
            }
            redirect('lubricants/types');
            return;
        }

        $data = array_merge($this->_base_view_flags(), array(
            'lube_types' => $this->Lubricant_model->get_all_types(),
            'categories' => Lubricant_model::$CATEGORIES,
            'page_title' => 'Lube Types Master',
        ));
        $this->render('lubricants/types', $data);
    }

    /* ── OEM FLUID SPECIFICATIONS ───────────────────────── */
    /**
     * The OEM fluid standard register.
     *
     * A standard is scoped by machine class (equipment type) and, optionally,
     * by the equipment brand and model — the manufacturer decides the sump
     * capacity, so an ADT from CAT and an ADT from XCMG do not share one
     * quantity just because they are both "ADT". Leaving brand and model blank
     * keeps the class-wide default.
     *
     * The POST still writes through the original upsert; the scope is now part
     * of the identity of a row, so saving an existing pair updates that row
     * instead of creating a duplicate.
     */
    public function specifications() {
        $has_scope = $this->Lubricant_model->has_model_scope();

        if ($this->input->method() === 'post') {
            if (!$this->_can_lube_write()) {
                $this->session->set_flashdata('error', 'Access denied.');
                redirect('lubricants/specifications');
                return;
            }
            $eq_type_id   = (int)$this->input->post('equipment_type_id', TRUE);
            $lube_type_id = (int)$this->input->post('lube_type_id', TRUE);
            $eqType       = $eq_type_id > 0 ? $this->db->where('id', $eq_type_id)->get('equipment_types')->row() : NULL;
            $lubeType     = $lube_type_id > 0 ? $this->Lubricant_model->get_type_by_id($lube_type_id) : NULL;
            if (!$eqType || !$lubeType || $lubeType->status !== 'Active') {
                $this->session->set_flashdata('error', 'Valid equipment type and lubricant type are required.');
                redirect('lubricants/specifications');
                return;
            }

            // Brand / model are free text so a new machine can be specified
            // before it is registered. Whitespace is collapsed and compared
            // case-insensitively; an empty value means "every brand/model".
            $brandRaw = trim((string)$this->input->post('brand', TRUE));
            $modelRaw = trim((string)$this->input->post('model', TRUE));
            $brand    = $has_scope ? $this->Lubricant_model->clean_scope_key($brandRaw) : '';
            $model    = $has_scope ? $this->Lubricant_model->clean_scope_key($modelRaw) : '';

            $recRaw = trim((string)$this->input->post('recommended_qty', TRUE));
            $intRaw = trim((string)$this->input->post('service_interval_hours', TRUE));
            $notes  = trim((string)$this->input->post('notes', TRUE));
            $recQty = is_numeric($recRaw) ? (float)$recRaw : -1.0;
            if (!is_finite($recQty) || $recQty < 0 || $recQty > 99999999.99
                || ($intRaw !== '' && (!ctype_digit($intRaw) || (float)$intRaw > 2147483647))
                || strlen($notes) > 300
                || strlen($brandRaw) > 100 || strlen($modelRaw) > 100) {
                $this->session->set_flashdata('error', 'Specification not saved: check quantity, interval, brand/model and notes.');
                redirect('lubricants/specifications');
                return;
            }

            // A model without a brand cannot be resolved against an asset
            // (two makers may use the same model code), so it is refused
            // rather than silently stored as an unusable row.
            if ($model !== '' && $brand === '') {
                $this->session->set_flashdata('error', 'Specification not saved: choose the brand as well when the standard is model-specific.');
                redirect('lubricants/specifications');
                return;
            }

            $row = array(
                'equipment_type_id'      => $eq_type_id,
                'lube_type_id'           => $lube_type_id,
                'recommended_qty'        => round($recQty, 2),
                'service_interval_hours' => $intRaw !== '' ? (int)$intRaw : NULL,
                'notes'                  => $notes !== '' ? $notes : NULL,
            );
            if ($has_scope) {
                $row['brand'] = $brand;
                $row['model'] = $model;
            }

            // ── Approved grade (0021) ────────────────────────────────────────
            // An Alternative is an approved substitute for a Recommended row of
            // the SAME fill. It carries its own quantity and interval (the
            // approved grades may differ), but it never establishes a
            // requirement on its own, so it must name a parent that exists.
            $has_grades = $this->Lubricant_model->has_alternatives();
            $role       = $has_grades
                ? strtolower(trim((string)$this->input->post('role', TRUE)))
                : 'recommended';
            if ($role !== 'alternative') $role = 'recommended';
            $group_id = $has_grades ? (int)$this->input->post('group_spec_id', TRUE) : 0;

            $parent = NULL;
            if ($role === 'alternative') {
                $parent = $group_id > 0
                    ? $this->db->where('id', $group_id)->get('lube_specifications')->row()
                    : NULL;

                $problem = NULL;
                if (!$parent) {
                    $problem = 'choose the recommended standard this grade may replace.';
                } elseif ((int)$parent->equipment_type_id !== $eq_type_id
                       || $this->Lubricant_model->clean_scope_key(isset($parent->brand) ? $parent->brand : '') !== $brand
                       || $this->Lubricant_model->clean_scope_key(isset($parent->model) ? $parent->model : '') !== $model) {
                    $problem = 'an approved grade must belong to the same equipment type, brand and model as the standard it replaces.';
                } elseif (isset($parent->role) && (string)$parent->role === Lubricant_model::ROLE_ALTERNATIVE) {
                    $problem = 'an approved grade can only replace a recommended standard, not another alternative.';
                } elseif ((int)$parent->lube_type_id === $lube_type_id) {
                    $problem = 'pick a different grade — a substitute cannot be the same lubricant it replaces.';
                }
                if ($problem !== NULL) {
                    $this->session->set_flashdata('error', 'Specification not saved: ' . $problem);
                    redirect('lubricants/specifications');
                    return;
                }
                $row['group_spec_id'] = (int)$parent->id;
            } elseif ($has_grades) {
                $row['group_spec_id'] = NULL;
            }
            if ($has_grades) $row['role'] = $role === 'alternative' ? 'Alternative' : 'Recommended';

            $existing = $this->Lubricant_model->find_scope_spec(
                $eq_type_id, $lube_type_id, $brand, $model, $role,
                ($role === 'alternative' && $parent) ? (int)$parent->id : 0);

            // Turning the standing standard into an alternative would leave the
            // fill with no requirement at all; refuse rather than silently
            // detach any grades already hanging off it.
            if ($role === 'alternative' && $existing) {
                $this->session->set_flashdata('error',
                    'Specification not saved: that grade is already the recommended standard for this fill. '
                    . 'To add an approved alternative, choose a different grade.');
                redirect('lubricants/specifications');
                return;
            }

            $saved = $existing
                ? $this->db->where('id', (int)$existing->id)->update('lube_specifications', $row)
                : $this->db->insert('lube_specifications', $row);
            if ($saved) {
                $scope = ($brand !== '')
                    ? ' for ' . $brand . ($model !== '' ? ' ' . $model : ' (all models)')
                    : ' for the whole ' . (string)$eqType->name . ' class';
                $this->session->set_flashdata('success',
                    ($role === 'alternative' ? 'Approved alternative' : 'Specification')
                    . ' ' . ($existing ? 'updated' : 'added') . $scope . '.');
            } else {
                $this->session->set_flashdata('error', 'Specification could not be saved. Please try again.');
            }
            redirect('lubricants/specifications');
            return;
        }

        $specs = $this->Lubricant_model->get_all_specs();
        $stock = $this->Lubricant_model->get_stock_lines_by_lube();

        // 0021: the Recommended rows an approved alternative may attach to.
        $recommended_rows = array();
        if ($this->Lubricant_model->has_alternatives()) {
            foreach ($specs as $sp) {
                if (isset($sp->role) && (string)$sp->role === Lubricant_model::ROLE_ALTERNATIVE) continue;
                $recommended_rows[] = $sp;
            }
        }

        $data = array_merge($this->_base_view_flags(), array(
            'specs'        => $specs,
            'eq_types'     => $this->db->order_by('name', 'ASC')->get('equipment_types')->result(),
            'lube_types'   => $this->Lubricant_model->get_all_types(),
            'brand_models' => $has_scope ? $this->Lubricant_model->get_fleet_brand_models() : array(),
            'stock_lines'  => $stock,
            'has_scope'    => $has_scope,
            'has_grades'   => $this->Lubricant_model->has_alternatives(),
            'recommended_rows' => $recommended_rows,
            'page_title'   => 'Lube Specifications',
        ));
        $this->render('lubricants/specifications', $data);
    }

    /* ── MONTHLY LUBRICANT BUDGET (SUPERVISOR & STORE ONLY) ── */
    public function budget() {
        if (!$this->_can_lube_write()) {
            $this->session->set_flashdata('error', 'Access denied.');
            redirect('lubricants');
            return;
        }

        if ($this->input->method() === 'post') {
            $year  = max(2000, min(2100, (int)$this->input->post('year', TRUE) ?: (int)date('Y')));
            $month = max(1, min(12, (int)$this->input->post('month', TRUE) ?: (int)date('m')));
            $validTypes = array();
            foreach ($this->Lubricant_model->get_all_types() as $lt) {
                $validTypes[(int)$lt->id] = TRUE;
            }

            $items = $this->input->post('budget');
            $validated = array();
            if (is_array($items)) {
                foreach ($items as $lube_id => $vals) {
                    $lid = (int)$lube_id;
                    if (!isset($validTypes[$lid]) || !is_array($vals)) continue;
                    $qtyRaw  = isset($vals['qty']) ? trim((string)$vals['qty']) : '';
                    $costRaw = isset($vals['cost']) ? trim((string)$vals['cost']) : '';
                    // Empty quantity is an intentional zero allocation. Invalid/negative values
                    // must not silently overwrite an existing budget with zero.
                    if (($qtyRaw !== '' && !is_numeric($qtyRaw)) || ($costRaw !== '' && !is_numeric($costRaw))) {
                        $validated = NULL;
                        break;
                    }
                    $qty  = $qtyRaw === '' ? 0.0 : (float)$qtyRaw;
                    $cost = $costRaw === '' ? 0.0 : (float)$costRaw;
                    if (!is_finite($qty) || !is_finite($cost) || $qty < 0 || $cost < 0
                        || $qty > 99999999.99 || $cost > 99999999.99 || $qty * $cost > 99999999.99) {
                        $validated = NULL;
                        break;
                    }
                    $qty = round($qty, 2);
                    $cost = round($cost, 2);
                    if ($qty * $cost > 99999999.99) {
                        $validated = NULL;
                        break;
                    }
                    $validated[] = array(
                        'lube_type_id' => $lid,
                        'year'         => $year,
                        'month'        => $month,
                        'budget_qty'   => round($qty, 2),
                        'unit_cost'    => round($cost, 2),
                        'budget_cost'  => round($qty * $cost, 2),
                    );
                }
            }
            if ($validated === NULL) {
                $this->session->set_flashdata('error', 'Budget not saved: enter non-negative numbers within the supported range.');
                redirect('lubricants/budget?year=' . $year . '&month=' . $month);
                return;
            }
            $this->db->trans_begin();
            foreach ($validated as $entry) {
                $this->db->replace('lube_budget', $entry);
            }
            if ($this->db->trans_status() === FALSE) {
                $this->db->trans_rollback();
                $this->session->set_flashdata('error', 'Budget could not be saved. Please try again.');
            } else {
                $this->db->trans_commit();
                $this->session->set_flashdata('success', 'Budget saved.');
            }
            redirect('lubricants/budget?year=' . $year . '&month=' . $month);
            return;
        }

        $year  = max(2000, min(2100, (int)$this->input->get('year', TRUE) ?: (int)date('Y')));
        $month = max(1, min(12, (int)$this->input->get('month', TRUE) ?: (int)date('m')));
        $bOv   = $this->Lubricant_model->get_budget_overview($year, $month);

        $data = array_merge($this->_base_view_flags(), array(
            'lube_types'  => $bOv['lube_types'],
            'budget_data' => $bOv['budget_data'],
            'lines'       => $bOv['lines'],
            'totals'      => $bOv['totals'],
            'year'        => $bOv['year'],
            'month'       => $bOv['month'],
            'page_title'  => 'Lube Budget',
        ));
        $this->render('lubricants/budget', $data);
    }

    /* ── BUDGET CSV & XLSX EXPORTS ──────────────────────── */
    public function budget_csv() {
        if (!$this->_can_lube_write()) {
            show_error('Forbidden.', 403);
            return;
        }
        $year  = max(2000, min(2100, (int)$this->input->get('year', TRUE) ?: (int)date('Y')));
        $month = max(1, min(12, (int)$this->input->get('month', TRUE) ?: (int)date('m')));
        $bOv   = $this->Lubricant_model->get_budget_overview($year, $month);
        $ccy   = wms_site_currency();

        $filename = sprintf('lube-budget-%04d-%02d.csv', $year, $month);
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Pragma: no-cache');
        header('Expires: 0');

        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, array(
            'Lubricant', 'Grade', 'Category', 'Unit',
            'PM Required Qty', 'Budget Qty', 'Unit Cost (' . $ccy . ')', 'Budget Cost (' . $ccy . ')',
            'Actual MTD Qty', 'Actual MTD Cost (' . $ccy . ')', 'Remaining (' . $ccy . ')', 'Utilization %',
        ));
        foreach ($bOv['lines'] as $ln) {
            fputcsv($out, array(
                $this->_csv_guard($ln->name),
                $this->_csv_guard($ln->grade),
                $this->_csv_guard($ln->category),
                $this->_csv_guard($ln->unit),
                number_format((float)$ln->pm_req_qty, 2, '.', ''),
                number_format((float)($ln->budget_qty ?? 0), 2, '.', ''),
                number_format((float)$ln->unit_cost, 2, '.', ''),
                number_format((float)$ln->budget_cost, 2, '.', ''),
                number_format((float)$ln->actual_qty, 2, '.', ''),
                number_format((float)$ln->actual_cost, 2, '.', ''),
                number_format((float)$ln->remaining_cost, 2, '.', ''),
                $ln->utilization_pct !== NULL ? ($ln->utilization_pct . '%') : '',
            ));
        }
        fclose($out);
        exit;
    }

    public function budget_xlsx() {
        if (!$this->_can_lube_write()) {
            show_error('Forbidden.', 403);
            return;
        }
        $this->load->helper('xlsx');
        $year  = max(2000, min(2100, (int)$this->input->get('year', TRUE) ?: (int)date('Y')));
        $month = max(1, min(12, (int)$this->input->get('month', TRUE) ?: (int)date('m')));
        $bOv   = $this->Lubricant_model->get_budget_overview($year, $month);
        $ccy   = wms_site_currency();

        $xlsx  = new XlsxWriter();
        $sHdr  = 'bold|fontSize:10|fontName:Arial|align:center|valign:middle|bg:1E3A8A|fg:FFFFFF|border:thin|wrap';
        $sCell = 'fontSize:10|fontName:Arial|valign:middle|border:thin|wrap';
        $sC    = 'fontSize:10|fontName:Arial|align:center|valign:middle|border:thin';
        foreach (array($sHdr, $sCell, $sC) as $st) {
            $xlsx->registerStyle($st);
        }

        $xlsx->addSheet(sprintf('Budget %04d-%02d', $year, $month));
        foreach (array(1=>22, 2=>12, 3=>18, 4=>8, 5=>13, 6=>13, 7=>14, 8=>16, 9=>13, 10=>16, 11=>16) as $col => $w) {
            $xlsx->setColWidth($col, $w);
        }
        $xlsx->writeRow(array(
            'LUBRICANT', 'GRADE', 'CATEGORY', 'UNIT', 'PM REQ QTY', 'BUDGET QTY',
            'UNIT COST (' . $ccy . ')', 'BUDGET COST (' . $ccy . ')',
            'ACTUAL QTY', 'ACTUAL COST (' . $ccy . ')', 'REMAINING (' . $ccy . ')',
        ), $sHdr);
        $xlsx->freezePane('A2');
        $xlsx->setAutoFilter('A1:K1');

        foreach ($bOv['lines'] as $ln) {
            $xlsx->writeRowStyled(array(
                array('v' => $this->_csv_guard($ln->name), 's' => $sCell),
                array('v' => $this->_csv_guard($ln->grade), 's' => $sC),
                array('v' => $this->_csv_guard($ln->category), 's' => $sC),
                array('v' => $this->_csv_guard($ln->unit), 's' => $sC),
                array('v' => round((float)$ln->pm_req_qty, 2), 's' => $sC),
                array('v' => round((float)($ln->budget_qty ?? 0), 2), 's' => $sC),
                array('v' => round((float)$ln->unit_cost, 2), 's' => $sC),
                array('v' => round((float)$ln->budget_cost, 2), 's' => $sC),
                array('v' => round((float)$ln->actual_qty, 2), 's' => $sC),
                array('v' => round((float)$ln->actual_cost, 2), 's' => $sC),
                array('v' => round((float)$ln->remaining_cost, 2), 's' => $sC),
            ));
        }

        $fname = sprintf('Lube_Budget_%04d_%02d.xlsx', $year, $month);
        $tmp   = wms_temp_path($fname);
        $xlsx->save($tmp);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $fname . '"');
        header('Content-Length: ' . filesize($tmp));
        header('Cache-Control: max-age=0');
        readfile($tmp);
        @unlink($tmp);
        exit;
    }

    /* ── 2-MONTH PM CONSUMPTION FORECAST ────────────────── */
    public function forecast() {
        $data = array_merge($this->_base_view_flags(), array(
            'forecast'   => $this->Lubricant_model->get_monthly_forecast(),
            'lube_types' => $this->Lubricant_model->get_all_types(),
            'page_title' => 'Consumption Forecast',
        ));
        $this->render('lubricants/forecast', $data);
    }
}
