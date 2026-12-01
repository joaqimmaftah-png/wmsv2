<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Materials — the Inventory module (dashboard, list, manual entry, stock
 * movements, Excel export / template / import).
 *
 * Three ways to get inventory data in or out, all sharing the same rules:
 *
 *   Add Manually       create() / edit()   — validated with Inventory_importer
 *   Import from Excel  import_excel()      — Inventory_importer::import()
 *   Export to Excel    export_xlsx()       — Inventory_excel::export_inventory()
 *   Download Template  template_xlsx()     — Inventory_excel::build_template()
 *
 * Stock is only ever changed through Materials_model::add_stock_movement() /
 * set_opening_stock() / log_opening_stock(), so every balance change is
 * recorded in `material_transactions`.
 */
class Materials extends MY_Controller {

    /** Import results and generated workbooks live here (writable, not web-served) */
    const IMPORT_TMP = 'uploads/tmp/';

    /** Hard row limit per import (mirrors Inventory_importer::MAX_ROWS) */
    const IMPORT_MAX_ROWS = 5000;

    /* ── Quick diagnostic — Supervisor only, no server fingerprinting ── */
    public function ping() {
        if (!$this->is_supervisor()) {
            show_error('Forbidden.', 403);
            return;
        }
        $this->load->model('Materials_model');
        $ok    = $this->db->table_exists('materials');
        $count = $ok ? $this->db->count_all('materials') : 0;
        echo '<pre>';
        echo "Controller: OK\n";
        echo "DB connected: OK\n";
        echo "materials table: ".($ok?'EXISTS':'MISSING')."\n";
        echo "Row count: {$count}\n";
        echo "Has material_transactions: ".($this->db->table_exists('material_transactions')?'YES':'NO')."\n";
        echo "Has inventory_import_logs: ".($this->db->table_exists('inventory_import_logs')?'YES':'NO (optional)')."\n";
        echo '</pre>';
        exit;
    }

    public function __construct() {
        parent::__construct();
        $this->load->model('Materials_model');
    }

    private function _csv_guard($val) {
        $s = (string)$val;
        if ($s !== '' && in_array($s[0], array('=', '+', '-', '@', "\t", "\r"), TRUE)) {
            return "'" . $s;
        }
        return $s;
    }

    private function _build_inventory_dataset($paginate = TRUE) {
        $ov      = $this->Materials_model->get_catalogue_overview();
        $allRows = $ov['rows'];

        $tab = strtolower((string)trim((string)$this->input->get('tab', TRUE)));
        $validTabs = array('all', 'in_stock', 'low', 'out', 'movers', 'valued');
        if (!in_array($tab, $validTabs, TRUE)) {
            $tab = 'all';
        }

        $q = trim((string)$this->input->get('q', TRUE));
        if ($q === '') {
            $q = trim((string)$this->input->get('search', TRUE));
        }

        $fCat = trim((string)$this->input->get('category', TRUE));
        $fLoc = trim((string)$this->input->get('location', TRUE));
        $fSup = trim((string)$this->input->get('supplier', TRUE));
        $fStk = strtolower((string)trim((string)$this->input->get('stock', TRUE)));
        if (!in_array($fStk, array('ok', 'low', 'out'), TRUE)) {
            $fStk = '';
        }

        $sort = strtolower((string)trim((string)$this->input->get('sort', TRUE)));
        $allowedSort = array(
            'default', 'item_code', 'category', 'part_number',
            'initial_stock', 'qty_received', 'qty_sortie', 'balance',
            'location', 'last_movement',
        );
        if (!in_array($sort, $allowedSort, TRUE)) {
            $sort = 'default';
        }
        $dir = strtolower((string)trim((string)$this->input->get('dir', TRUE)));
        if (!in_array($dir, array('asc', 'desc'), TRUE)) {
            $dir = in_array($sort, array('qty_received', 'qty_sortie', 'balance', 'last_movement'), TRUE) ? 'desc' : 'asc';
        }

        $viewMode = strtolower((string)trim((string)$this->input->get('view', TRUE)));
        if (!in_array($viewMode, array('table', 'cards'), TRUE)) {
            $viewMode = 'table';
        }

        // Global catalogue KPIs (computed across full warehouse catalogue)
        $kpi = array(
            'total_items'    => count($allRows),
            'in_stock_items' => 0,
            'low_stock'      => 0,
            'out_of_stock'   => 0,
            'total_units'    => 0,
            'total_received' => 0,
            'total_issued'   => 0,
            'reorder_needed' => 0,
        );
        foreach ($allRows as $r) {
            if ($r->stock_state === 'out') {
                $kpi['out_of_stock']++;
            } elseif ($r->stock_state === 'low') {
                $kpi['low_stock']++;
            } else {
                $kpi['in_stock_items']++;
            }
            $kpi['total_units']    += max(0, (int)$r->balance);
            $kpi['total_received'] += (int)$r->qty_received;
            $kpi['total_issued']   += (int)$r->qty_sortie;
            if ((int)$r->qty_to_order > 0 && $r->stock_state !== 'ok') {
                $kpi['reorder_needed'] += (int)$r->qty_to_order;
            }
        }

        // Stage 1: Facet filters
        $faceted = array();
        $qLower  = strtolower($q);
        foreach ($allRows as $r) {
            if ($fCat !== '' && strcasecmp((string)$r->category, $fCat) !== 0) continue;
            if ($fLoc !== '' && strcasecmp((string)$r->location, $fLoc) !== 0) continue;
            if ($fSup !== '' && strcasecmp((string)$r->supplier_display, $fSup) !== 0) continue;
            if ($fStk !== '' && (string)$r->stock_state !== $fStk) continue;

            if ($qLower !== '') {
                $hay = strtolower(implode(' ', array(
                    (string)$r->item_code,
                    (string)$r->description,
                    (string)$r->part_number_size,
                    (string)$r->category,
                    (string)$r->application,
                    (string)$r->location,
                    (string)$r->supplier_display,
                )));
                if (strpos($hay, $qLower) === FALSE) continue;
            }
            $faceted[] = $r;
        }

        // Stage 2: Tab badge counters across faceted slice
        $tabCounts = array(
            'all'      => count($faceted),
            'in_stock' => 0,
            'low'      => 0,
            'out'      => 0,
            'movers'   => 0,
            'valued'   => 0,
        );
        foreach ($faceted as $r) {
            if ($r->stock_state === 'ok')  $tabCounts['in_stock']++;
            if ($r->stock_state === 'low') $tabCounts['low']++;
            if ($r->stock_state === 'out') $tabCounts['out']++;
            if ((int)$r->txn_count > 0)    $tabCounts['movers']++;
            if (!empty($r->has_price))     $tabCounts['valued']++;
        }

        // Stage 3: Active governance tab slice
        $filtered = array();
        foreach ($faceted as $r) {
            if ($tab === 'in_stock' && $r->stock_state !== 'ok') continue;
            if ($tab === 'low' && $r->stock_state !== 'low') continue;
            if ($tab === 'out' && $r->stock_state !== 'out') continue;
            if ($tab === 'movers' && (int)$r->txn_count <= 0) continue;
            if ($tab === 'valued' && empty($r->has_price)) continue;
            $filtered[] = $r;
        }

        // Stage 4: Optional ?ids=1,2,3 subset for multi-select batch export
        $idsRaw = trim((string)$this->input->get('ids', TRUE));
        if (!$paginate && $idsRaw !== '') {
            $idMap = array();
            foreach (explode(',', $idsRaw) as $tok) {
                $v = (int)trim($tok);
                if ($v > 0) $idMap[$v] = TRUE;
            }
            if (!empty($idMap)) {
                $sub = array();
                foreach ($filtered as $r) {
                    if (isset($idMap[(int)$r->id])) $sub[] = $r;
                }
                $filtered = $sub;
            }
        }

        // Filtered-set totals across all matching items
        $filteredTotals = array('initial' => 0, 'received' => 0, 'issued' => 0, 'balance' => 0);
        foreach ($filtered as $r) {
            $filteredTotals['initial']  += (int)$r->initial_stock;
            $filteredTotals['received'] += (int)$r->qty_received;
            $filteredTotals['issued']   += (int)$r->qty_sortie;
            $filteredTotals['balance']  += (int)$r->balance;
        }

        // Stage 5: Deterministic multi-column sorting
        $mult = ($dir === 'asc') ? 1 : -1;
        usort($filtered, function ($a, $b) use ($sort, $mult) {
            if ($sort === 'item_code') {
                return strnatcasecmp((string)$a->item_code, (string)$b->item_code) * $mult;
            }
            if ($sort === 'category') {
                $c = strcasecmp((string)$a->category, (string)$b->category);
                return $c !== 0 ? ($c * $mult) : strnatcasecmp((string)$a->item_code, (string)$b->item_code);
            }
            if ($sort === 'part_number') {
                $c = strnatcasecmp((string)$a->part_number_size, (string)$b->part_number_size);
                return $c !== 0 ? ($c * $mult) : strnatcasecmp((string)$a->item_code, (string)$b->item_code);
            }
            if ($sort === 'initial_stock') {
                $c = ((int)$a->initial_stock) <=> ((int)$b->initial_stock);
                return $c !== 0 ? ($c * $mult) : strnatcasecmp((string)$a->item_code, (string)$b->item_code);
            }
            if ($sort === 'qty_received') {
                $c = ((int)$a->qty_received) <=> ((int)$b->qty_received);
                return $c !== 0 ? ($c * $mult) : strnatcasecmp((string)$a->item_code, (string)$b->item_code);
            }
            if ($sort === 'qty_sortie') {
                $c = ((int)$a->qty_sortie) <=> ((int)$b->qty_sortie);
                return $c !== 0 ? ($c * $mult) : strnatcasecmp((string)$a->item_code, (string)$b->item_code);
            }
            if ($sort === 'balance') {
                $c = ((int)$a->balance) <=> ((int)$b->balance);
                return $c !== 0 ? ($c * $mult) : strnatcasecmp((string)$a->item_code, (string)$b->item_code);
            }
            if ($sort === 'location') {
                $c = strnatcasecmp((string)$a->location, (string)$b->location);
                return $c !== 0 ? ($c * $mult) : strnatcasecmp((string)$a->item_code, (string)$b->item_code);
            }
            if ($sort === 'last_movement') {
                $c = strcmp((string)$a->last_movement_date, (string)$b->last_movement_date);
                return $c !== 0 ? ($c * $mult) : (((int)$a->txn_count <=> (int)$b->txn_count) * $mult);
            }
            // Default catalogue sort: Category ASC -> Item Code natural ASC
            $c = strcasecmp((string)$a->category, (string)$b->category);
            return $c !== 0 ? $c : strnatcasecmp((string)$a->item_code, (string)$b->item_code);
        });

        // Stage 6: Server-side pagination
        $allowedPp     = array(10, 25, 50, 100, 150);
        $perPage       = (int)$this->input->get('per_page', TRUE);
        if (!in_array($perPage, $allowedPp, TRUE)) $perPage = 25;
        $totalFiltered = count($filtered);
        $totalPages    = max(1, (int)ceil($totalFiltered / $perPage));
        $currentPage   = max(1, min($totalPages, (int)$this->input->get('page', TRUE) ?: 1));
        $offset        = ($currentPage - 1) * $perPage;
        $pagedRows     = $paginate ? array_slice($filtered, $offset, $perPage) : $filtered;

        return array(
            'materials'       => $pagedRows,
            'kpi'             => $kpi,
            'filtered_totals' => $filteredTotals,
            'categories'      => $ov['categories'],
            'locations'       => $ov['locations'],
            'suppliers'       => $ov['suppliers'],
            'available'       => $ov['available'],
            'tab_counts'      => $tabCounts,
            'tab'             => $tab,
            'q'               => $q,
            'filter'          => array(
                'category' => $fCat,
                'location' => $fLoc,
                'supplier' => $fSup,
                'stock'    => $fStk,
                'search'   => $q,
            ),
            'sort'            => $sort,
            'dir'             => $dir,
            'view_mode'       => $viewMode,
            'per_page'        => $perPage,
            'allowed_pp'      => $allowedPp,
            'current_page'    => $currentPage,
            'total_pages'     => $totalPages,
            'total_filtered'  => $totalFiltered,
            'offset'          => $offset,
            'can_write'       => $this->can_write(),
            'can_import'      => $this->can_write(),
            'is_supervisor'   => $this->is_supervisor(),
            'role_id'         => $this->role_id,
        );
    }

    /* ── DASHBOARD ───────────────────────────────────────
       Inventory overview.

       Built from get_catalogue_overview() — the SAME row set and the SAME
       derived columns the Inventory list renders — so the dashboard's
       stock-health counts can never disagree with the list. The previous
       version re-derived "low" as a hard-coded `final <= 5` here, which
       ignored each item's own min_stock and disagreed with the list; that
       duplicate logic is gone.
    ────────────────────────────────────────────────────── */
    public function index() {
        $ov  = $this->Materials_model->get_catalogue_overview();
        $rows = $ov['rows'];

        $kpi = array(
            'items'         => 0,
            'in_stock'      => 0,
            'low'           => 0,
            'out'           => 0,
            'units'         => 0,
            'received'      => 0,
            'issued'        => 0,
            'reorder_units' => 0,
            'reorder_items' => 0,
            'valued_items'  => 0,
            'stock_value'   => 0.0,
            'movers'        => 0,
            'dormant'       => 0,
        );
        $by_category    = array();
        $low_items      = array();
        $out_items      = array();
        $reorder_items  = array();
        $movers         = array();

        foreach ($rows as $r) {
            $bal  = (int)$r->balance;
            $kpi['items']++;
            $kpi['units']     += max(0, $bal);
            $kpi['received']  += (int)$r->qty_received;
            $kpi['issued']    += (int)$r->qty_sortie;

            if ($r->stock_state === 'out') {
                $kpi['out']++;
                $out_items[] = $r;
            } elseif ($r->stock_state === 'low') {
                $kpi['low']++;
                $low_items[] = $r;
            } else {
                $kpi['in_stock']++;
            }

            if ((int)$r->qty_to_order > 0) {
                $kpi['reorder_units']  += (int)$r->qty_to_order;
                $kpi['reorder_items']++;
                $reorder_items[] = $r;
            }

            // Price: the UGX column is authoritative when present, otherwise
            // fall back to USD. An item with no price contributes nothing.
            $price = 0.0;
            if (!empty($r->has_price)) {
                if (!empty($r->unit_price_ugx)) {
                    $price = (float)$r->unit_price_ugx;
                } elseif (!empty($r->unit_price_usd)) {
                    $price = (float)$r->unit_price_usd;
                }
            }
            if ($price > 0.0) {
                $kpi['valued_items']++;
                $kpi['stock_value'] += max(0, $bal) * $price;
            }

            if ((int)$r->txn_count > 0) {
                $kpi['movers']++;
                $movers[] = $r;
            } else {
                $kpi['dormant']++;
            }

            // Per-category rollup (items, units, value, health).
            $cat = trim((string)$r->category);
            if ($cat === '') $cat = 'Uncategorised';
            if (!isset($by_category[$cat])) {
                $by_category[$cat] = array(
                    'items' => 0, 'units' => 0, 'received' => 0,
                    'issued' => 0, 'value' => 0.0, 'low' => 0, 'out' => 0,
                );
            }
            $by_category[$cat]['items']++;
            $by_category[$cat]['units']     += max(0, $bal);
            $by_category[$cat]['received']  += (int)$r->qty_received;
            $by_category[$cat]['issued']    += (int)$r->qty_sortie;
            $by_category[$cat]['value']     += max(0, $bal) * $price;
            if ($r->stock_state === 'low') $by_category[$cat]['low']++;
            if ($r->stock_state === 'out') $by_category[$cat]['out']++;
        }

        // Sort exceptions by severity (lowest balance first), cap the lists.
        usort($low_items, function ($a, $b) {
            return ((int)$a->balance <=> (int)$b->balance)
                ?: ((int)$a->qty_to_order <=> (int)$b->qty_to_order);
        });
        usort($out_items, function ($a, $b) {
            return ((int)$a->balance <=> (int)$b->balance);
        });
        usort($reorder_items, function ($a, $b) {
            return ((int)$b->qty_to_order <=> (int)$a->qty_to_order);
        });
        usort($movers, function ($a, $b) {
            return ((int)$b->txn_count <=> (int)$a->txn_count)
                ?: ((int)$a->balance <=> (int)$b->balance);
        });

        $low_items     = array_slice($low_items, 0, 8);
        $out_items     = array_slice($out_items, 0, 8);
        $reorder_items = array_slice($reorder_items, 0, 6);
        $movers        = array_slice($movers, 0, 6);

        // Biggest categories first.
        uasort($by_category, function ($a, $b) {
            return $b['items'] <=> $a['items'];
        });

        $recent = $this->Materials_model->get_recent_movements(10);

        $data = array(
            'kpi'            => $kpi,
            'by_category'    => $by_category,
            'low_items'      => $low_items,
            'out_items'      => $out_items,
            'reorder_items'  => $reorder_items,
            'movers'         => $movers,
            'recent'         => $recent,
            'catalogue_rows' => count($rows),
            'available'      => (bool)$ov['available'],
            'page_title'     => 'Inventory Overview',
            'can_write'      => $this->can_write(),
            'role_id'        => $this->role_id,
        );
        $this->render('materials/dashboard', $data);
    }

    /* ── INVENTORY LIST ────────────────────────────────── */
    public function inventory() {
        $data = $this->_build_inventory_dataset(TRUE);
        $data['import_result']  = $this->_load_import_summary();
        $data['import_history'] = $this->Materials_model->get_import_history(3);
        $data['page_title']     = 'Stock Items';
        $this->render('materials/inventory', $data);
    }

    /* ── UTF-8 BOM CSV EXPORT ──────────────────────────── */
    public function export_csv() {
        $data = $this->_build_inventory_dataset(FALSE);
        $rows = $data['materials'];

        $filename = 'inventory-catalogue-' . date('Y-m-d') . '.csv';
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Pragma: no-cache');
        header('Expires: 0');

        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");

        fputcsv($out, array(
            'Item Code',
            'Category',
            'Description',
            'Part No / Size',
            'Application',
            'Unit',
            'Initial Stock',
            'Total Received',
            'Total Issued',
            'Current Balance',
            'Stock Status',
            'Min Reorder',
            'Max Target',
            'Qty To Order',
            'Warehouse Location',
            'Preferred Supplier',
            'Last Movement Date',
        ));

        foreach ($rows as $r) {
            $stLabel = $r->stock_state === 'out' ? 'Out of Stock' : ($r->stock_state === 'low' ? 'Low Stock' : 'In Stock');
            fputcsv($out, array(
                $this->_csv_guard($r->item_code),
                $this->_csv_guard($r->category),
                $this->_csv_guard($r->description),
                $this->_csv_guard($r->part_number_size),
                $this->_csv_guard($r->application),
                $this->_csv_guard($r->unit),
                (int)$r->initial_stock,
                (int)$r->qty_received,
                (int)$r->qty_sortie,
                (int)$r->balance,
                $stLabel,
                isset($r->min_stock) && $r->min_stock !== NULL ? (int)$r->min_stock : '',
                isset($r->max_stock) && $r->max_stock !== NULL ? (int)$r->max_stock : '',
                (int)$r->qty_to_order,
                $this->_csv_guard($r->location),
                $this->_csv_guard($r->supplier_display),
                $this->_csv_guard($r->last_movement_date),
            ));
        }
        fclose($out);
        exit;
    }

    /* ── SLIDE-OVER ITEM & LEDGER SUMMARY JSON ─────────── */
    public function summary_json($id = NULL) {
        $id = (int)$id;
        if ($id <= 0) {
            $this->json(array('ok' => FALSE, 'error' => 'Invalid item ID.'), 404);
            return;
        }
        $ov    = $this->Materials_model->get_catalogue_overview();
        $found = NULL;
        foreach ($ov['rows'] as $r) {
            if ((int)$r->id === $id) {
                $found = $r;
                break;
            }
        }
        if (!$found) {
            $this->json(array('ok' => FALSE, 'error' => 'Inventory item not found.'), 404);
            return;
        }

        $movesRaw = $this->Materials_model->get_item_recent_movements($id, 8);
        $moves    = array();
        foreach ($movesRaw as $mv) {
            $moves[] = array(
                'id'           => (int)$mv->id,
                'date'         => (string)(isset($mv->movement_date) && $mv->movement_date ? $mv->movement_date : substr((string)$mv->created_at, 0, 10)),
                'type'         => (string)$mv->type,
                'qty'          => (float)$mv->qty,
                'stock_before' => $mv->stock_before !== NULL ? (float)$mv->stock_before : NULL,
                'stock_after'  => $mv->stock_after !== NULL ? (float)$mv->stock_after : NULL,
                'reference_no' => (string)(isset($mv->reference_no) && $mv->reference_no ? $mv->reference_no : ''),
                'allocation'   => (string)(!empty($mv->equipment_code) ? $mv->equipment_code : (isset($mv->allocation_label) ? $mv->allocation_label : '')),
                'person'       => (string)(!empty($mv->person) ? $mv->person : (isset($mv->user_name) ? trim((string)$mv->user_name) : '')),
                'notes'        => (string)(isset($mv->notes) ? $mv->notes : ''),
            );
        }

        $this->json(array(
            'ok'   => TRUE,
            'item' => array(
                'id'                 => (int)$found->id,
                'item_code'          => (string)$found->item_code,
                'category'           => (string)$found->category,
                'description'        => (string)$found->description,
                'part_number_size'   => (string)($found->part_number_size ?: '—'),
                'application'        => (string)($found->application ?: '—'),
                'unit'               => (string)($found->unit ?: 'pcs'),
                'location'           => (string)($found->location ?: 'Unassigned'),
                'supplier_display'   => (string)($found->supplier_display ?: '—'),
                'initial_stock'      => (int)$found->initial_stock,
                'qty_received'       => (int)$found->qty_received,
                'qty_sortie'         => (int)$found->qty_sortie,
                'balance'            => (int)$found->balance,
                'stock_state'        => (string)$found->stock_state,
                'min_stock'          => isset($found->min_stock) && $found->min_stock !== NULL ? (int)$found->min_stock : NULL,
                'effective_min'      => (int)$found->effective_min,
                'max_stock'          => isset($found->max_stock) && $found->max_stock !== NULL ? (int)$found->max_stock : NULL,
                'qty_to_order'       => (int)$found->qty_to_order,
                'unit_price_ugx'     => isset($found->unit_price_ugx) && $found->unit_price_ugx !== NULL ? (float)$found->unit_price_ugx : NULL,
                'unit_price_usd'     => isset($found->unit_price_usd) && $found->unit_price_usd !== NULL ? (float)$found->unit_price_usd : NULL,
                'txn_count'          => (int)$found->txn_count,
                'last_movement_date' => (string)($found->last_movement_date ?: '—'),
                'can_write'          => $this->can_write(),
                'is_supervisor'      => $this->is_supervisor(),
            ),
            'movements' => $moves,
        ));
    }

    /* ── CREATE ITEM (manual entry) ────────────────────── */
    public function create() {
        if (!$this->can_write()) redirect('materials/inventory');
        $this->load->library('inventory_importer', array('model' => $this->Materials_model));

        if ($this->input->post()) {
            $check = $this->inventory_importer->validate_manual($this->input->post(), array('is_update' => false));

            if ($check['ok']) {
                $v = $check['values'];
                $data = array(
                    'item_code'        => $v['item_code'],
                    'category'         => $v['category'] !== '' ? $v['category'] : 'CONSUMABLE',
                    'description'      => $v['description'],
                    'part_number_size' => $v['part_number_size'] !== '' ? $v['part_number_size'] : NULL,
                    'unit'             => $v['unit'] !== '' ? $v['unit'] : 'pcs',
                    'initial_stock'    => $v['initial_stock'] === null ? 0 : $v['initial_stock'],
                    'application'      => $v['application'] !== '' ? $v['application'] : NULL,
                    'location'         => $v['location'] !== '' ? $v['location'] : NULL,
                );
                $data = array_merge($data, $this->_extended_values($v), $this->_lube_link_value());
                $id = $this->Materials_model->insert_item($data);
                if ($id) {
                    // Opening stock is part of the balance, not a "received" quantity:
                    // it is logged as a movement so the history stays traceable.
                    if ((int)$data['initial_stock'] > 0) {
                        $this->Materials_model->log_opening_stock($id, (int)$data['initial_stock'],
                            $this->user_id, 'Opening stock — manual entry');
                    }
                    $this->session->set_flashdata('success', 'Item '.$data['item_code'].' added to inventory'
                        . ((int)$data['initial_stock'] > 0
                            ? ' with an opening stock of '.$data['initial_stock'].' '.$data['unit'].'.'
                            : '.'));
                    redirect('materials/inventory');
                }
                $err = $this->Materials_model->last_db_error();
                $check['errors'][] = 'The item could not be saved'.($err ? ': '.$err : '.').' '
                                   . 'A duplicate item code or a database problem can cause this.';
            }

            $this->session->set_flashdata('error', implode(' ', $check['errors']));
            return $this->_render_form($this->_form_item($this->input->post(), null), $check);
        }

        return $this->_render_form(null, null);
    }

    /* ── EDIT ITEM ─────────────────────────────────────── */
    public function edit($id) {
        if (!$this->can_write()) redirect('materials/inventory');
        $item = $this->Materials_model->get_by_id($id);
        if (!$item) show_404();
        $this->load->library('inventory_importer', array('model' => $this->Materials_model));

        if ($this->input->post()) {
            $check = $this->inventory_importer->validate_manual($this->input->post(),
                array('is_update' => true, 'item_id' => $id));

            // The edit form also exposes the three stock columns.  They are
            // whole units (int columns); anything else is rejected instead of
            // being silently rounded by the database.
            $qtyErrors = array();
            $newInit = $this->_whole_qty($this->input->post('initial_stock'), 'Initial stock', $qtyErrors, (int)$item->initial_stock);
            $newRecv = $this->_whole_qty($this->input->post('qty_received'),  'Total received', $qtyErrors, (int)$item->qty_received);
            $newIss  = $this->_whole_qty($this->input->post('qty_sortie'),    'Total issued',   $qtyErrors, (int)$item->qty_sortie);
            $check['errors'] = array_merge($check['errors'], $qtyErrors);

            if (empty($check['errors'])) {
                $v = $check['values'];
                $data = array(
                    'item_code'        => $v['item_code'],
                    'category'         => $v['category'] !== '' ? $v['category'] : $item->category,
                    'description'      => $v['description'] !== '' ? $v['description'] : $item->description,
                    'part_number_size' => $v['part_number_size'] !== '' ? $v['part_number_size'] : NULL,
                    'unit'             => $v['unit'] !== '' ? $v['unit'] : $item->unit,
                    'application'      => $v['application'] !== '' ? $v['application'] : NULL,
                    'location'         => $v['location'] !== '' ? $v['location'] : NULL,
                    'initial_stock'    => $newInit,
                    'qty_received'     => $newRecv,
                    'qty_sortie'       => $newIss,
                );
                $data = array_merge($data, $this->_extended_values($v), $this->_lube_link_value());
                $ok = $this->Materials_model->update_item($id, $data, true);
                if ($ok) {
                    $this->_log_stock_changes($item, $id, $newInit, $newRecv, $newIss);
                    $final = $newInit + $newRecv - $newIss;
                    $note  = $final < 0 ? ' Note: the resulting stock is negative ('.$final.').' : '';
                    $this->session->set_flashdata('success', 'Item '.$data['item_code'].' updated.'.$note);
                    redirect('materials/inventory');
                }
                $err = $this->Materials_model->last_db_error();
                $check['errors'][] = 'The item could not be updated'.($err ? ': '.$err : '.').'';
            }

            $this->session->set_flashdata('error', implode(' ', $check['errors']));
            return $this->_render_form($this->_form_item($this->input->post(), $item), $check, $item);
        }

        return $this->_render_form($item, null, $item);
    }

    /* ── RECEIVE STOCK ─────────────────────────────────── */
    public function receive($id) {
        if (!$this->can_write()) redirect('materials/inventory');
        $item = $this->Materials_model->get_by_id($id);
        if (!$item) show_404();

        if ($this->input->post()) {
            $errors = array();
            $qty    = $this->_whole_qty($this->input->post('qty'), 'Quantity', $errors, null, 1);
            $notes  = $this->input->post('notes', TRUE);
            if (empty($errors)) {
                $ctx  = $this->_movement_context(false);
                $move = $this->Materials_model->add_stock_movement($id, 'RECEIVE', $qty,
                    $notes !== '' ? $notes : 'Manual receive', $this->user_id, $ctx);
                if ($move !== false) {
                    // Pending Spare Parts Tracking: check whether a pending work
                    // order is waiting for this item and alert the maintenance team.
                    $alert_note = '';
                    $this->load->model('Spareparts_model');
                    $alerts = $this->Spareparts_model->process_receipt(
                        $id, $qty, $move['before'], $move['after'], $this->user_id, 'Manual receive');
                    if (!empty($alerts)) {
                        $refs = array();
                        foreach ($alerts as $al) $refs[] = $al->wo_number;
                        $alert_note = ' ⚡ Required by pending work order'.(count($refs) > 1 ? 's' : '')
                            .' '.implode(', ', array_unique($refs)).' — availability alert'.(count($refs) > 1 ? 's' : '').' sent.';
                    }
                    $this->session->set_flashdata('success', 'Received '.$qty.' '.$item->unit.' of '.$item->item_code
                        .'. New stock: '.$move['after'].' '.$item->unit.'.'.$alert_note);
                    redirect('materials/inventory');
                }
                $errors[] = 'The stock movement could not be saved'
                          .($this->Materials_model->last_db_error() ? ': '.$this->Materials_model->last_db_error() : '.').'';
            }
            $this->session->set_flashdata('error', implode(' ', $errors));
            redirect('materials/receive/'.$id);
        }

        $data = array(
            'item'            => $item,
            'register_fields' => $this->Materials_model->has_movement_fields(),
            'suppliers'       => $this->_supplier_options(),
            'page_title'      => 'Receive Stock — ' . $item->item_code,
        );
        $this->render('materials/transaction', $data);
    }

    /* ── ISSUE STOCK ───────────────────────────────────── */
    public function issue($id) {
        if (!$this->can_write()) redirect('materials/inventory');
        $item = $this->Materials_model->get_by_id($id);
        if (!$item) show_404();

        if ($this->input->post()) {
            $errors = array();
            $qty    = $this->_whole_qty($this->input->post('qty'), 'Quantity', $errors, null, 1);
            $notes  = $this->input->post('notes', TRUE);
            $final  = (int)$item->initial_stock + (int)$item->qty_received - (int)$item->qty_sortie;

            if (empty($errors)) {
                if ($qty > $final) {
                    $errors[] = 'Invalid quantity: only '.$final.' '.$item->unit.' of '.$item->item_code.' are available.';
                } else {
                    $ctx  = $this->_movement_context(true);
                    $move = $this->Materials_model->add_stock_movement($id, 'ISSUE', $qty,
                        $notes !== '' ? $notes : 'Manual issue', $this->user_id, $ctx);
                    if ($move !== false) {
                        $this->session->set_flashdata('success', 'Issued '.$qty.' '.$item->unit.' of '.$item->item_code
                            .'. Remaining stock: '.$move['after'].' '.$item->unit.'.');
                        redirect('materials/inventory');
                    }
                    $errors[] = 'The stock movement could not be saved'
                              .($this->Materials_model->last_db_error() ? ': '.$this->Materials_model->last_db_error() : '.').'';
                }
            }
            $this->session->set_flashdata('error', implode(' ', $errors));
            redirect('materials/issue/'.$id);
        }

        $data = array(
            'item'            => $item,
            'issue_mode'      => true,
            'register_fields' => $this->Materials_model->has_movement_fields(),
            'equipment'       => $this->_equipment_options(),
            'page_title'      => 'Issue Stock — ' . $item->item_code,
        );
        $this->render('materials/transaction', $data);
    }

    /* ── TRANSACTIONS HISTORY (Enterprise Stock Ledger) ── */
    protected function _build_transactions_dataset($paginate = TRUE) {
        $allowedTabs = array('all', 'receive', 'issue', 'equipment', 'valued', 'live');
        $tab = strtolower(trim((string)$this->input->get('tab', TRUE)));
        if (!in_array($tab, $allowedTabs, TRUE)) $tab = 'all';

        $qRaw = trim((string)$this->input->get('q', TRUE));
        if ($qRaw === '') {
            $qRaw = trim((string)$this->input->get('search', TRUE));
        }

        $idsRaw = trim((string)$this->input->get('ids', TRUE));
        $idList = array();
        if ($idsRaw !== '') {
            foreach (explode(',', $idsRaw) as $tok) {
                $iv = (int)trim($tok);
                if ($iv > 0) $idList[$iv] = $iv;
            }
        }

        $filter = array(
            'tab'             => $tab,
            'q'               => $qRaw,
            'type'            => strtoupper(trim((string)$this->input->get('type', TRUE))),
            'source'          => trim((string)$this->input->get('source', TRUE)),
            'category'        => trim((string)$this->input->get('category', TRUE)),
            'allocation_type' => trim((string)$this->input->get('allocation_type', TRUE)),
            'item_code'       => trim((string)$this->input->get('item_code', TRUE)),
            'date_from'       => trim((string)$this->input->get('date_from', TRUE)),
            'date_to'         => trim((string)$this->input->get('date_to', TRUE)),
            'ids'             => array_values($idList),
        );

        $allowedSort = array('txn_date', 'type', 'item_code', 'allocation', 'qty', 'stock_after', 'unit_price');
        $sort = strtolower(trim((string)$this->input->get('sort', TRUE)));
        if (!in_array($sort, $allowedSort, TRUE)) $sort = 'txn_date';
        $dir = strtolower(trim((string)$this->input->get('dir', TRUE))) === 'asc' ? 'asc' : 'desc';

        $view = strtolower(trim((string)$this->input->get('view', TRUE))) === 'cards' ? 'cards' : 'table';

        $allowedPerPage = array(10, 25, 50, 100, 150);
        $perPage = (int)$this->input->get('per_page');
        if (!in_array($perPage, $allowedPerPage, TRUE)) $perPage = 25;
        $reqPage = max(1, (int)$this->input->get('page'));

        if ($paginate) {
            $offset = ($reqPage - 1) * $perPage;
            $ledger = $this->Materials_model->get_transactions_ledger($filter, $sort, $dir, $perPage, $offset);
            $totalFiltered = (int)$ledger['filtered_count'];
            $totalPages = max(1, (int)ceil($totalFiltered / $perPage));
            if ($reqPage > $totalPages) {
                $reqPage = $totalPages;
                $offset  = ($reqPage - 1) * $perPage;
                $ledger  = $this->Materials_model->get_transactions_ledger($filter, $sort, $dir, $perPage, $offset);
            }
        } else {
            $offset = 0;
            $ledger = $this->Materials_model->get_transactions_ledger($filter, $sort, $dir, 0, 0);
            $totalFiltered = (int)$ledger['filtered_count'];
            $totalPages = 1;
        }

        $kpi = $ledger['kpi'];
        $tabCounts = array(
            'all'       => $kpi['total_all'],
            'receive'   => $kpi['receive_count'],
            'issue'     => $kpi['issue_count'],
            'equipment' => $kpi['equip_issues'],
            'valued'    => $kpi['valued_receipts'],
            'live'      => $kpi['live_entries'],
        );

        return array(
            'transactions'    => $ledger['rows'],
            'kpi'             => $kpi,
            'tab_counts'      => $tabCounts,
            'tab'             => $tab,
            'q'               => $qRaw,
            'filter'          => $filter,
            'categories'      => $this->Materials_model->get_categories(),
            'sort'            => $sort,
            'dir'             => $dir,
            'view_mode'       => $view,
            'per_page'        => $perPage,
            'allowed_pp'      => $allowedPerPage,
            'current_page'    => $reqPage,
            'total_pages'     => $totalPages,
            'total_filtered'  => $totalFiltered,
            'offset'          => $offset,
            'filtered_totals' => $ledger['filtered_totals'],
            'can_write'       => $this->can_write(),
            'is_supervisor'   => $this->is_supervisor(),
            'role_id'         => $this->role_id,
        );
    }

    public function transactions() {
        $data = $this->_build_transactions_dataset(TRUE);
        $data['page_title'] = 'Stock Movements';
        $this->render('materials/transactions', $data);
    }

    public function transaction_json($id = NULL) {
        $id = (int)$id;
        if ($id <= 0) {
            $this->json(array('ok' => FALSE, 'error' => 'Invalid transaction ID.'), 404);
            return;
        }
        $row = $this->Materials_model->get_transaction_detail($id);
        if (!$row) {
            $this->json(array('ok' => FALSE, 'error' => 'Stock movement voucher not found.'), 404);
            return;
        }
        $this->json(array(
            'ok'  => TRUE,
            'txn' => array(
                'id'                  => (int)$row->id,
                'material_id'         => (int)$row->material_id,
                'movement_date'       => (string)$row->movement_date,
                'created_at'          => (string)($row->created_at ?? ''),
                'type'                => (string)$row->type,
                'source'              => (string)(isset($row->source) && $row->source !== '' ? $row->source : 'Manual'),
                'reference_no'        => (string)(isset($row->reference_no) && $row->reference_no !== '' ? $row->reference_no : '—'),
                'item_code'           => (string)($row->item_code ?? '—'),
                'description'         => (string)($row->description ?? '—'),
                'part_number_size'    => (string)(isset($row->part_number_size) && $row->part_number_size !== '' ? $row->part_number_size : '—'),
                'category'            => (string)($row->category ?? '—'),
                'location'            => (string)(isset($row->location) && $row->location !== '' ? $row->location : 'Unassigned'),
                'unit'                => (string)(isset($row->unit) && $row->unit !== '' ? $row->unit : 'pcs'),
                'current_sku_balance' => $row->current_sku_balance !== NULL ? (int)$row->current_sku_balance : NULL,
                'equipment_id'        => isset($row->equipment_id) && $row->equipment_id ? (int)$row->equipment_id : NULL,
                'equipment_code'      => (string)(isset($row->equipment_code) ? $row->equipment_code : ''),
                'equip_model_label'   => trim((string)((isset($row->equip_brand) ? $row->equip_brand : '') . ' ' . (isset($row->equip_model) ? $row->equip_model : ''))),
                'allocation_type'     => (string)(isset($row->allocation_type) ? $row->allocation_type : 'Other'),
                'allocation_display'  => (string)($row->allocation_display !== '' ? $row->allocation_display : '—'),
                'supplier_display'    => (string)($row->supplier_display !== '' ? $row->supplier_display : '—'),
                'counterparty'        => (string)($row->counterparty !== '' ? $row->counterparty : '—'),
                'qty'                 => (float)$row->qty,
                'qty_approved'        => isset($row->qty_approved) && $row->qty_approved !== NULL ? (float)$row->qty_approved : NULL,
                'unit_price'          => isset($row->unit_price) && $row->unit_price !== NULL ? (float)$row->unit_price : NULL,
                'currency'            => (string)(isset($row->currency) && $row->currency !== '' ? $row->currency : ''),
                'stock_before'        => $row->stock_before !== NULL ? (float)$row->stock_before : NULL,
                'stock_after'         => $row->stock_after !== NULL ? (float)$row->stock_after : NULL,
                'is_live_balance'     => (bool)$row->is_live_balance,
                'operator_display'    => (string)($row->operator_display !== '' ? $row->operator_display : 'System / Import'),
                'notes'               => (string)(isset($row->notes) && $row->notes !== '' ? $row->notes : '—'),
                'can_write'           => $this->can_write(),
            ),
        ));
    }

    public function transactions_csv() {
        $data = $this->_build_transactions_dataset(FALSE);
        $rows = $data['transactions'];

        $filename = 'stock-transactions-' . date('Y-m-d') . '.csv';
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Pragma: no-cache');
        header('Expires: 0');

        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");

        fputcsv($out, array(
            'Ledger ID',
            'Business Date',
            'Recorded Timestamp',
            'Movement Type',
            'Source Channel',
            'Reference / MRN / R.non',
            'Item Code',
            'Description',
            'Category',
            'Part No / Size',
            'Charged To / Supplier',
            'Allocation Type',
            'Quantity',
            'Unit',
            'Unit Price',
            'Currency',
            'Stock Before',
            'Stock After',
            'Operator / Collector',
            'Notes',
        ));

        foreach ($rows as $t) {
            fputcsv($out, array(
                'TXN-' . (int)$t->id,
                (string)$t->movement_date,
                (string)($t->created_at ?? ''),
                $t->type === 'RECEIVE' ? 'RECEIVE (+In)' : 'ISSUE (-Out)',
                $this->_csv_guard(isset($t->source) ? $t->source : 'Manual'),
                $this->_csv_guard(isset($t->reference_no) ? $t->reference_no : ''),
                $this->_csv_guard($t->item_code ?? ''),
                $this->_csv_guard($t->description ?? ''),
                $this->_csv_guard($t->category ?? ''),
                $this->_csv_guard($t->part_number_size ?? ''),
                $this->_csv_guard($t->counterparty ?? ''),
                $this->_csv_guard(isset($t->allocation_type) ? $t->allocation_type : ''),
                (float)$t->qty,
                $this->_csv_guard($t->unit ?? ''),
                isset($t->unit_price) && $t->unit_price !== NULL ? (float)$t->unit_price : '',
                $this->_csv_guard(isset($t->currency) ? $t->currency : ''),
                $t->stock_before !== NULL ? (float)$t->stock_before : '',
                $t->stock_after !== NULL ? (float)$t->stock_after : '',
                $this->_csv_guard($t->operator_display ?? ''),
                $this->_csv_guard($t->notes ?? ''),
            ));
        }
        fclose($out);
        exit;
    }

    public function transactions_xlsx() {
        $this->load->helper('xlsx');
        $data = $this->_build_transactions_dataset(FALSE);
        $rows = $data['transactions'];

        $xlsx  = new XlsxWriter();
        $sHdr  = 'bold|fontSize:10|fontName:Arial|align:center|valign:middle|bg:1E3A8A|fg:FFFFFF|border:thin|wrap';
        $sCell = 'fontSize:10|fontName:Arial|valign:middle|border:thin|wrap';
        $sC    = 'fontSize:10|fontName:Arial|align:center|valign:middle|border:thin';
        $sIn   = 'bold|fontSize:10|fontName:Arial|align:center|valign:middle|border:thin|bg:DCFCE7|fg:166534';
        $sOut  = 'bold|fontSize:10|fontName:Arial|align:center|valign:middle|border:thin|bg:FEF3C7|fg:92400E';
        foreach (array($sHdr, $sCell, $sC, $sIn, $sOut) as $st) {
            $xlsx->registerStyle($st);
        }

        $xlsx->addSheet('Stock Ledger');
        $widths = array(1=>12, 2=>13, 3=>13, 4=>14, 5=>16, 6=>15, 7=>34, 8=>16, 9=>16, 10=>24, 11=>11, 12=>9, 13=>14, 14=>10, 15=>11, 16=>11, 17=>20, 18=>32);
        foreach ($widths as $col => $w) {
            $xlsx->setColWidth($col, $w);
        }
        $xlsx->writeRow(array(
            'LEDGER ID', 'BUSINESS DATE', 'TYPE', 'SOURCE', 'REF / MRN', 'ITEM CODE',
            'DESCRIPTION', 'CATEGORY', 'PART NO', 'CHARGED TO / SUPPLIER',
            'QTY', 'UNIT', 'UNIT PRICE', 'CURRENCY', 'BEFORE', 'AFTER', 'OPERATOR', 'NOTES',
        ), $sHdr);
        $xlsx->freezePane('A2');
        $xlsx->setAutoFilter('A1:R1');

        foreach ($rows as $t) {
            $isRec = ($t->type === 'RECEIVE');
            $xlsx->writeRowStyled(array(
                array('v' => 'TXN-' . (int)$t->id, 's' => $sC),
                array('v' => (string)$t->movement_date, 's' => $sC),
                array('v' => $isRec ? 'RECEIVE' : 'ISSUE', 's' => $isRec ? $sIn : $sOut),
                array('v' => (string)(isset($t->source) ? $t->source : 'Manual'), 's' => $sC),
                array('v' => (string)(isset($t->reference_no) ? $t->reference_no : ''), 's' => $sC),
                array('v' => (string)($t->item_code ?? ''), 's' => $sC),
                array('v' => (string)($t->description ?? ''), 's' => $sCell),
                array('v' => (string)($t->category ?? ''), 's' => $sC),
                array('v' => (string)($t->part_number_size ?? ''), 's' => $sCell),
                array('v' => (string)($t->counterparty ?? ''), 's' => $sCell),
                array('v' => (float)$t->qty, 's' => $sC),
                array('v' => (string)($t->unit ?? ''), 's' => $sC),
                array('v' => isset($t->unit_price) && $t->unit_price !== NULL ? (float)$t->unit_price : '', 's' => $sC),
                array('v' => (string)(isset($t->currency) ? $t->currency : ''), 's' => $sC),
                array('v' => $t->stock_before !== NULL ? (float)$t->stock_before : '', 's' => $sC),
                array('v' => $t->stock_after !== NULL ? (float)$t->stock_after : '', 's' => $sC),
                array('v' => (string)($t->operator_display ?? ''), 's' => $sCell),
                array('v' => (string)($t->notes ?? ''), 's' => $sCell),
            ));
        }

        $fname = 'Stock_Transactions_' . date('Ymd_His') . '.xlsx';
        $tmp   = $this->_tmp_path($fname);
        $xlsx->save($tmp);
        $this->_send_file($tmp, $fname);
    }

    /* ── REPORT — legacy alias of the Excel export ─────── */
    public function report() {
        return $this->export_xlsx();
    }

    /* ── EXPORT TO EXCEL ───────────────────────────────── */
    public function export_xlsx() {
        $data   = $this->_build_inventory_dataset(FALSE);
        $rows   = $data['materials'];
        $filter = $data['filter'];
        $hasAnyFilter = (
            !empty($filter['category']) || !empty($filter['location'])
            || !empty($filter['supplier']) || !empty($filter['stock'])
            || !empty($filter['search']) || $data['tab'] !== 'all'
            || trim((string)$this->input->get('ids', TRUE)) !== ''
        );

        // Safety net: never hand out a silently empty export because of a
        // database problem when no filter was applied.
        $total = $this->Materials_model->count_items();
        if (!$hasAnyFilter && empty($rows) && $total > 0) {
            log_message('error', 'Inventory export: dataset returned 0 rows but count_items() = '.$total);
            show_error('The inventory export could not read the items ('.$total.' records exist in the database). '
                     . 'Please try again — if the problem continues, check the server log.', 500);
            return;
        }

        $this->load->library('inventory_excel');
        $user      = $this->user_data;
        $fname     = 'Inventory_'.date('Ymd_His').'.xlsx';
        $tmp       = $this->_tmp_path($fname);
        $suppliers = $this->Materials_model->get_supplier_map();

        $this->inventory_excel->export_inventory($rows, $suppliers, $tmp, array(
            'title'        => 'INVENTORY STOCK LIST',
            'generated_by' => wms_user_full_name($user),
            'filter_note'  => $this->_filter_note($filter + array('tab' => $data['tab'])),
        ));
        $this->_send_file($tmp, $fname);
    }

    /* ── DOWNLOAD IMPORT TEMPLATE ──────────────────────── */
    public function template_xlsx() {
        $this->load->library('inventory_excel');
        $fname = 'Inventory_Import_Template.xlsx';
        $tmp   = $this->_tmp_path($fname);
        $this->inventory_excel->build_template($tmp, array(
            'categories' => $this->Materials_model->get_category_lookup(),
            'units'      => $this->Materials_model->get_unit_lookup(),
        ));
        $this->_send_file($tmp, $fname);
    }

    /* ── IMPORT FROM EXCEL ─────────────────────────────── */
    public function import_excel() {
        if (!$this->can_write()) {
            $this->session->set_flashdata('error', 'Only supervisor, technician or store users can import inventory data.');
            redirect('materials/inventory');
        }
        if ($this->input->method() !== 'post') redirect('materials/inventory');

        $opts = array(
            'duplicate_action'        => in_array($this->input->post('duplicate_action'), array('skip','update','fail'), true)
                                         ? $this->input->post('duplicate_action') : 'skip',
            'stock_action'            => in_array($this->input->post('stock_action'), array('ignore','receive','set'), true)
                                         ? $this->input->post('stock_action') : 'ignore',
            'allow_new_categories'    => $this->input->post('allow_new_categories') ? 1 : 0,
            'allow_new_units'         => $this->input->post('allow_new_units') ? 1 : 0,
            'allow_duplicate_records' => $this->input->post('allow_duplicate_records') ? 1 : 0,
            'dry_run'                 => $this->input->post('dry_run') ? 1 : 0,
            'user_id'                 => $this->user_id,
            'max_rows'                => self::IMPORT_MAX_ROWS,
        );

        /* ── 1. Upload ─────────────────────────────────────── */
        $upload_path = FCPATH.self::IMPORT_TMP;
        if (!is_dir($upload_path)) @mkdir($upload_path, 0755, true);

        $config = array(
            'upload_path'   => $upload_path,
            'allowed_types' => 'xlsx',
            'max_size'      => 8192,
            'file_name'     => 'inventory_import_'.date('YmdHis').'_'.mt_rand(1000, 9999),
            'overwrite'     => false,
        );
        $this->load->library('upload', $config);

        if (!$this->upload->do_upload('inventory_file')) {
            $err = $this->upload->display_errors('', '');
            $this->session->set_flashdata('error', 'Import failed — '.$this->_clean_upload_error($err).' '
                .'Download the template to make sure the file is in the right format.');
            redirect('materials/inventory');
        }
        $file = $this->upload->data();
        $path = $file['full_path'];

        try {
            /* ── 2. Parse ──────────────────────────────────── */
            $this->load->library('xlsx_reader');
            $this->load->library('inventory_importer', array('model' => $this->Materials_model));

            $sheet = $this->xlsx_reader->read($path, array('Import Data', 'Failed Rows', 'Inventory', 'Materials'), 0, array(
                'header_hints' => array_keys(Inventory_importer::expected_columns()),
            ));
            if ($sheet === false) {
                throw new RuntimeException($this->xlsx_reader->last_error());
            }

            /* ── 3. Validate + import (all writes in one transaction) ── */
            $result = $this->inventory_importer->import($sheet, $opts + array('file_name' => $file['client_name']));

            /* ── 4. Park the full report, keep the summary in the session ── */
            $token = $this->_new_import_token();
            $result['report_token'] = $token;
            $this->_park_import_summary($result, $token);
            $this->Materials_model->log_import(array(
                'user_id'          => $this->user_id,
                'file_name'        => $file['client_name'],
                'mode'             => $result['mode'],
                'duplicate_action' => $result['duplicate_action'],
                'stock_action'     => $result['stock_action'],
                'total_rows'       => $result['summary']['total_rows'],
                'inserted'         => $result['summary']['inserted'],
                'updated'          => $result['summary']['updated'],
                'skipped'          => $result['summary']['skipped'],
                'failed'           => $result['summary']['failed'],
                'duplicates'       => $result['summary']['duplicates'],
            ));

            $s = $result['summary'];
            if (!empty($result['errors'])) {
                $this->session->set_flashdata('error', 'Import not started — '.implode(' ', $result['errors']));
            } elseif (!empty($result['rolled_back'])) {
                $this->session->set_flashdata('error', 'Import rolled back — '
                    .(isset($result['rollback_reason']) ? $result['rollback_reason'] : 'the database reported an error.')
                    .' Nothing was written; download the report for the details.');
            } elseif ($result['mode'] === 'validate') {
                $this->session->set_flashdata('success', sprintf(
                    'Validation finished: %d row(s) checked — %d new, %d to update, %d skipped (duplicates), '
                    .'%d with errors (%d missing required values, %d invalid values). Nothing was saved.',
                    $s['total_rows'], $s['inserted'], $s['updated'], $s['skipped'],
                    $s['failed'], $s['missing_required'], $s['invalid_values']));
            } else {
                $this->session->set_flashdata('success', sprintf(
                    'Import finished: %d new item(s), %d updated, %d skipped (duplicates), %d failed '
                    .'out of %d row(s). Duplicates detected: %d.',
                    $s['inserted'], $s['updated'], $s['skipped'], $s['failed'], $s['total_rows'], $s['duplicates']));
            }
        } catch (Exception $e) {
            $this->session->set_flashdata('error', 'Import failed — '.$e->getMessage());
        }

        @unlink($path);
        redirect('materials/inventory');
    }

    /* ── IMPORT ERROR REPORT (Excel download) ──────────── */
    public function import_report($token = '') {
        $result = $this->_read_import_report($token);
        if ($result === null) {
            $this->session->set_flashdata('error', 'That import report is no longer available — run the import again.');
            redirect('materials/inventory');
        }
        $this->load->library('inventory_excel');
        $fname = 'Inventory_Import_Report_'.date('Ymd_His').'.xlsx';
        $tmp   = $this->_tmp_path($fname);
        $this->inventory_excel->import_report($result, $tmp);
        $this->_send_file($tmp, $fname);
    }

    /* ── DELETE ────────────────────────────────────────── */
    public function delete($id) {
        if (!$this->require_post()) return;
        if (!$this->is_supervisor()) redirect('materials/inventory');
        $this->Materials_model->delete($id);
        $this->session->set_flashdata('success', 'Item deleted.');
        redirect('materials/inventory');
    }

    /* ── AJAX item lookup (for WO form) ───────────────── */
    public function api_lookup() {
        $code = $this->input->get('code', TRUE);
        if (!$code) { $this->json(array('found'=>false)); return; }
        $item = $this->db->where('item_code', strtoupper((string)($code)))->get('materials')->row();
        if ($item) {
            $stock = (int)$item->initial_stock + (int)$item->qty_received - (int)$item->qty_sortie;
            $this->json(array(
                'found'       => true,
                'description' => $item->description,
                'part_number' => $item->part_number_size ?? '',
                'unit'        => $item->unit,
                'stock'       => $stock,
                'category'    => $item->category,
            ));
        } else {
            $this->json(array('found'=>false,'message'=>'Item not found in inventory.'));
        }
    }

    /* ─────────────────────────────────────────────────────
       PRIVATE helpers
    ───────────────────────────────────────────────────── */

    /** Render the item form (with the shared category/unit options). */
    private function _render_form($item, $check = null, $base = null) {
        $cats  = $this->Materials_model->get_category_lookup();
        $units = $this->Materials_model->get_unit_lookup();
        $isEdit = $item && !empty($item->id);
        $data = array(
            'item'             => $item ? $item : (object)array(),
            'base_item'        => $base,
            'categories'       => $this->Materials_model->get_categories(),
            'locations'        => $this->Materials_model->get_locations(),
            'category_options' => $cats['list'],
            'unit_options'     => $units['list'],
            'has_extended'     => $this->Materials_model->has_extended_fields(),
            'has_lube_link'    => $this->Materials_model->has_lube_link(),
            'lube_types'       => $this->_lube_type_options(),
            'form_errors'      => ($check && !$check['ok']) ? $check['errors'] : array(),
            'form_warnings'    => ($check && !empty($check['warnings'])) ? $check['warnings'] : array(),
            'page_title'       => $isEdit ? 'Edit: '.$item->item_code : 'Add Inventory Item',
            'role_id'          => $this->role_id,
        );
        $this->render('materials/item_form', $data);
    }

    /**
     * Register fields posted with a stock movement.
     *
     * These are the columns the manual Sortie / Receipts sheets carried:
     * the business date, the requisition / MRN number, what an issue is
     * charged to, who collected it, and the supplier / price of a receipt.
     * They are silently ignored when the register columns are missing.
     */
    private function _movement_context($isIssue) {
        if (!$this->Materials_model->has_movement_fields()) return array();

        $date = $this->input->post('txn_date', TRUE);
        $d    = $date ? DateTime::createFromFormat('Y-m-d', $date) : null;
        $ctx  = array(
            'txn_date'     => ($d && $d->format('Y-m-d') === $date) ? $date : date('Y-m-d'),
            'reference_no' => $this->input->post('reference_no', TRUE),
            'source'       => 'Manual',
        );

        if ($isIssue) {
            $eqId  = (int)$this->input->post('equipment_id');
            $label = trim((string)$this->input->post('allocation_label', TRUE));
            if ($eqId > 0) {
                $row = $this->db->select('registration_no')->from('equipment')
                                ->where('id', $eqId)->get()->row();
                $ctx['equipment_id']     = $eqId;
                $ctx['allocation_type']  = 'Equipment';
                $ctx['allocation_label'] = $row ? $row->registration_no : $label;
            } elseif ($label !== '') {
                $ctx['allocation_type']  = 'Department';
                $ctx['allocation_label'] = $label;
            } else {
                $ctx['allocation_type']  = 'Other';
            }
            $ctx['person'] = $this->input->post('person', TRUE);
        } else {
            $sup = trim((string)$this->input->post('supplier_name', TRUE));
            if ($sup !== '') {
                $ctx['supplier_name'] = $sup;
                $row = $this->db->select('id')->from('suppliers')
                                ->where('company_name', $sup)->get()->row();
                if ($row) $ctx['supplier_id'] = (int)$row->id;
            }
            $appr = $this->input->post('qty_approved');
            if ($appr !== null && $appr !== '') $ctx['qty_approved'] = (float)$appr;
            $price = $this->input->post('unit_price');
            if ($price !== null && $price !== '') {
                $ctx['unit_price'] = (float)$price;
                // K-11: the receipt's currency is what the operator picked;
                // it used to be the literal 'UGX' whatever the site used.
                $ctx['currency'] = wms_currency_code($this->input->post('currency'), wms_site_currency());
            }
        }
        return $ctx;
    }

    private function _equipment_options() {
        if (!$this->db->table_exists('equipment')) return array();
        return $this->db->select('id, registration_no')->from('equipment')
                        ->order_by('registration_no')->get()->result();
    }

    private function _supplier_options() {
        if (!$this->db->table_exists('suppliers')) return array();
        return $this->db->select('company_name')->from('suppliers')
                        ->order_by('company_name')->get()->result();
    }

    /** Build a row object out of submitted form values (so nothing is lost). */
    private function _form_item($post, $base) {
        $pick = function($k) use ($post, $base) {
            if (isset($post[$k]) && $post[$k] !== '') return $post[$k];
            if ($base !== null && isset($base->$k)) return $base->$k;
            return '';
        };
        return (object)array(
            'id'               => $base !== null ? $base->id : null,
            'item_code'        => $pick('item_code'),
            'category'         => $pick('category'),
            'description'      => $pick('description'),
            'part_number_size' => $pick('part_number_size'),
            'unit'             => $pick('unit'),
            'initial_stock'    => $pick('initial_stock'),
            'qty_received'     => $pick('qty_received'),
            'qty_sortie'       => $pick('qty_sortie'),
            'application'      => $pick('application'),
            'location'         => $pick('location'),
            'min_stock'        => $pick('min_stock'),
            'max_stock'        => $pick('max_stock'),
            'unit_price_ugx'   => $pick('unit_price_ugx'),
            'supplier_name'    => $pick('supplier_name'),
            'lube_type_id'     => $pick('lube_type_id'),
            'final_qty'        => $base !== null ? $base->final_qty : null,
        );
    }

    /**
     * Active fluid grades for the item form's optional fluid reference.
     * Empty when the catalogue table or the 0020 column is missing, which is
     * also how the view decides whether to render the control at all.
     */
    private function _lube_type_options() {
        if (!$this->Materials_model->has_lube_link() || !$this->db->table_exists('lube_types')) {
            return array();
        }
        return $this->db->select('id, name, grade, unit, category, status')
            ->from('lube_types')
            ->where('status', 'Active')
            ->order_by('category')->order_by('name')
            ->get()->result();
    }

    /**
     * The posted fluid reference, validated against the catalogue.
     *
     * An unknown id is dropped rather than written (the foreign key would
     * reject it anyway) so a stale form cannot fail the whole save. Returns an
     * empty array on a database without the column.
     */
    private function _lube_link_value() {
        if (!$this->Materials_model->has_lube_link()) return array();

        $raw = (int)$this->input->post('lube_type_id');
        if ($raw <= 0) return array('lube_type_id' => NULL);

        $found = $this->db->select('id')->from('lube_types')->where('id', $raw)->get()->row();
        return array('lube_type_id' => $found ? (int)$found->id : NULL);
    }

    /**
     * Re-order / pricing values accepted by the item form.
     *
     * They come straight from Inventory_importer::validate_manual(), so the
     * form and the Excel import apply exactly the same rules, and they are
     * only written when the extended columns exist.
     */
    private function _extended_values($v) {
        if (!$this->Materials_model->has_extended_fields()) return array();
        return array(
            'min_stock'      => isset($v['min_stock'])      ? $v['min_stock']      : NULL,
            'max_stock'      => isset($v['max_stock'])      ? $v['max_stock']      : NULL,
            'unit_price_ugx' => isset($v['unit_price_ugx']) ? $v['unit_price_ugx'] : NULL,
            'supplier_name'  => (isset($v['supplier_name']) && $v['supplier_name'] !== '')
                                    ? $v['supplier_name'] : NULL,
        );
    }

    /**
     * Whole-number quantity from a form field.  The stock columns are INT, so a
     * decimal would be silently rounded by the database — reject it instead.
     * @return int (falls back to $default when the field is empty)
     */
    private function _whole_qty($raw, $label, &$errors, $default = null, $min = 0) {
        $raw = trim((string)$raw);
        if ($raw === '') return $default === null ? 0 : (int)$default;
        $this->load->library('inventory_importer', array('model' => $this->Materials_model));
        $n = $this->inventory_importer->parse_number($raw);
        if ($n === null) {
            $errors[] = $label.' "'.$raw.'" is not a valid number.';
            return $default === null ? 0 : (int)$default;
        }
        if (abs($n - round($n)) > 0.0000001) {
            $errors[] = $label.' must be a whole number (the stock columns store whole units).';
            return $default === null ? 0 : (int)$default;
        }
        $n = (int)round($n);
        if ($n < $min) {
            $errors[] = $label.' must be '.($min > 0 ? 'at least '.$min : 'zero or more').'.';
            return $default === null ? 0 : (int)$default;
        }
        return $n;
    }

    /** Log every stock change made through the item form as a movement. */
    private function _log_stock_changes($old, $id, $newInit, $newRecv, $newIss) {
        $changes = array(
            array('field' => 'initial_stock', 'label' => 'Opening stock',  'old' => (int)$old->initial_stock, 'new' => $newInit),
            array('field' => 'qty_received',  'label' => 'Total received', 'old' => (int)$old->qty_received,  'new' => $newRecv),
            array('field' => 'qty_sortie',    'label' => 'Total issued',   'old' => (int)$old->qty_sortie,    'new' => $newIss),
        );
        $running = (int)$old->initial_stock + (int)$old->qty_received - (int)$old->qty_sortie;
        foreach ($changes as $c) {
            $delta = (int)$c['new'] - (int)$c['old'];
            if ($delta === 0) continue;
            $signed = ($c['field'] === 'qty_sortie') ? -$delta : $delta;
            $this->Materials_model->log_transaction($id,
                $signed > 0 ? 'RECEIVE' : 'ISSUE',
                abs($signed), $running,
                $c['label'].' adjusted via item edit', $this->user_id);
            $running += $signed;
        }
    }

    /** Human readable description of the export filter (used in the workbook). */
    private function _filter_note($filter) {
        $parts = array();
        if (!empty($filter['tab']) && $filter['tab'] !== 'all') $parts[] = 'tab = '.$filter['tab'];
        if (!empty($filter['category'])) $parts[] = 'category = '.$filter['category'];
        if (!empty($filter['stock']))    $parts[] = 'stock = '.$filter['stock'];
        if (!empty($filter['location'])) $parts[] = 'location = '.$filter['location'];
        if (!empty($filter['supplier'])) $parts[] = 'supplier = '.$filter['supplier'];
        if (!empty($filter['search']))   $parts[] = 'search = '.$filter['search'];
        return implode(', ', $parts);
    }

    /* ── Import helpers ────────────────────────────────── */

    private function _clean_upload_error($msg) {
        $msg = trim((string)(strip_tags((string)$msg)));
        $msg = str_replace(array('The filetype you are attempting to upload is not allowed.',
                                 'The uploaded file exceeds the maximum allowed size.'), '', $msg);
        return trim((string)($msg)) !== '' ? trim((string)($msg)) : 'the file could not be uploaded. Save the workbook as .xlsx and try again.';
    }

    private function _tmp_path($fname) {
        $dir = FCPATH.self::IMPORT_TMP;
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        return $dir.$fname;
    }

    /** Send a generated file to the browser and remove it from the server. */
    private function _send_file($path, $downloadName) {
        if (!file_exists($path)) {
            show_error('Could not generate the Excel file. Check that uploads/tmp/ is writable.', 500);
            return;
        }
        while (ob_get_level() > 0) { ob_end_clean(); }
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="'.$downloadName.'"');
        header('Content-Length: '.filesize($path));
        header('Cache-Control: must-revalidate, max-age=0');
        header('Pragma: public');
        readfile($path);
        @unlink($path);
        exit;
    }

    private function _new_import_token() {
        return function_exists('random_bytes')
             ? bin2hex(random_bytes(8))
             : substr(md5(uniqid('wms_inventory_import', true)), 0, 16);
    }

    /**
     * Park the full import result in a temp file: the session only carries a
     * token + summary, so large imports cannot blow up the session store.
     */
    private function _park_import_summary($result, $token = null) {
        if ($token === null) $token = $this->_new_import_token();
        $this->_prune_import_reports();
        $payload = array(
            'user_id' => (int)$this->user_id,
            'created' => time(),
            'result'  => $result,
        );
        file_put_contents($this->_tmp_path('inventory_import_'.$token.'.json'), json_encode($payload));
        $this->session->set_flashdata('inventory_import_token', $token);
        return $token;
    }

    private function _read_import_report($token) {
        if (!preg_match('/^[a-f0-9]{16}$/', (string)$token)) return null;
        $file = $this->_tmp_path('inventory_import_'.$token.'.json');
        if (!is_file($file)) return null;
        $payload = json_decode(file_get_contents($file), true);
        if (!is_array($payload) || !isset($payload['result'])) return null;
        if ((int)$payload['user_id'] !== (int)$this->user_id) return null;
        if ($payload['created'] < time() - 86400) { @unlink($file); return null; }
        return $payload['result'];
    }

    /** Summary of the last import (token + counters) for the inventory page. */
    private function _load_import_summary() {
        $token = $this->session->flashdata('inventory_import_token');
        if (!$token) return null;
        $result = $this->_read_import_report($token);
        if ($result === null) return null;
        $result['report_token'] = $token;
        return $result;
    }

    /** Remove report files older than 24h (best effort housekeeping). */
    private function _prune_import_reports() {
        foreach (glob($this->_tmp_path('inventory_import_*.json')) as $f) {
            if (is_file($f) && filemtime($f) < time() - 86400) @unlink($f);
        }
    }
}
