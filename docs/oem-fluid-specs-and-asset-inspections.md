# Response to the review — OEM fluid specifications & asset-linked inspections

**Reviewer brief.** §1 OEM Fluid Specifications (inventory & supplies), §2
Inspection Form Requirements, §3 the architecture diagram
(*Equipment Master Register → OEM Fluid Specifications / Inspection Module*).

**What was done.** The register is now the only place a machine's identity is
authored. OEM standards *select* on it (type + brand + model) and inspections
*copy* from it, so there is one equipment record and one set of values. This
document answers the review point by point, names the file that carries each
change, and states what has — and has not — been run.

| # | Reviewer requirement | Answer | Where |
|---|---|---|---|
| 1 | Specs tied to equipment **type + brand + model**, not type only | **Done** | `0020…sql`, `Lubricant_model` |
| 2 | Cover engine / transmission / hydraulic / differential oil, coolant, others | **Done** (no schema change needed) | `lube_types` vocabulary |
| 3 | Same standardised approach across all categories | **Done** — the scope is generic, not per-category | `lubricants/specifications` |
| 4 | Inventory must reference the correct OEM spec | **Done**, reference-only | `materials.lube_type_id` |
| 5 | Add / update / manage specs as manuals change | **Done** — upsert by scope | `Lubricants::specifications` |
| 6 | Inspection form linked to a **registered** asset | **Done** | `Inspections::_resolve_inspection_asset` |
| 7 | Auto-retrieve Fleet No. / Type / Serial No. / Model (+ Brand) | **Done** | `views/inspections/fill.php` |
| 8 | Only the selected asset's information; consistent with the register | **Done** — snapshot + live precedence | `Inspection_model::get_register_dataset` |
| 9 | Validation: fleet numbers not in the register cannot be chosen | **Done** — no typed escape hatch | form + server |
| 10 | Every inspection recorded against that asset | **Done** — `equipment_id` required for new records | `Inspections::save` |
| 11 | No duplicate equipment records; register changes propagate | **Done** — one-way derivation, documented | `SYSTEM.md` §7.2 |
| 12 | (Diagram) Equipment Master Register is the single upstream source | **Done** — stated as a rule, not just an implementation detail | `SYSTEM.md` §5.3/§7.2 |

---

## §1 — OEM fluid specifications

### 1.1 Type + brand + model, not type only  ✅

`lube_specifications` gains `brand` and `model` (both `NOT NULL DEFAULT ''`, where
`''` means "this level and everything below it"). The old unique key
`(equipment_type_id, lube_type_id)` becomes
`uq_lube_spec_scope (equipment_type_id, brand, model, lube_type_id)`, so a class
can hold one standard per brand/model/fluid pair without permitting duplicates.

Blank strings — not `NULL` — encode "class-wide", because MySQL and MariaDB treat
`NULL`s in a unique key as distinct and would otherwise let duplicate
class-wide rows through.

Resolution (`Lubricant_model::get_spec($type, $lube, $brand, $model)`) is
most-specific-first:

```
(brand, model) → (brand, '') → ('', model) → ('', '')
```

and `get_specs_for_equipment()` returns **one** row per Active fluid, with its
`scope` (`model` / `brand` / `class`) and a human label. A machine is therefore
never shown two competing quantities for the same fluid. Examples the reviewer
gave are both representable:

| Type | Brand | Model | Meaning |
|---|---|---|---|
| ADT (Articulated Dump Truck) | CAT | 745 | CAT 745 only |
| ADT | XCMG | XDA45 | XCMG XDA45 only |
| ADT | CAT | *(empty)* | every CAT model in the class |
| ADT | *(empty)* | *(empty)* | the class default |

Scope keys are normalised on **write and read** (`clean_scope_key()`: trim,
collapse inner whitespace, upper-case), so `cat`, `Cat` and ` CAT ` are one
brand — a real source of "why isn't my spec applying" in a fleet register whose
brands were hand-entered.

*Deliberate rule:* a model without a brand is refused by the screen. "745" alone
would silently apply to every manufacturer's 745.

### 1.2 All the listed fluids  ✅ (no schema change required)

`lube_types.category` is already an enum covering
`Engine Oil, Hydraulic Oil, Transmission Oil, Differential Oil, Grease,
Coolant, Compressor Oil, Filter, Other`, and a specification row is per
*fluid*, so a machine carries one row per compartment. Nothing in the new scope
logic is category-specific, which is also the answer to point 3 (the same
mechanism works for ADTs, drills, light vehicles, buses and forklifts).

### 1.4 Inventory references the OEM spec  ✅ reference-only

`materials.lube_type_id` (FK → `lube_types`, `ON DELETE SET NULL`) lets a stock
line nominate the grade it holds; the item form offers a fluid-grade dropdown
and the specification master prints the matching stock lines
("In stock: …"), which is the storekeeper's cross-check before issuing.

As agreed, this is a **reference only**: choosing a grade moves no stock, writes
no `material_transactions` row and cannot alter the issue ledger. `SYSTEM.md`
§7.8 now says so explicitly, because "lubricant" and "stock item" are different
things in this system and someone will eventually try to make them the same.

### 1.5 Adding/updating as manuals change  ✅

The editor is an upsert keyed on the resolved scope (`find_scope_spec()`), not an
insert: saving an existing (type, brand, model, fluid) pair updates that row, so
a revised OEM quantity cannot quietly create a second standard. The flash names
the scope that was saved, so a supervisor editing a class default cannot
mistake it for a model-specific row.

---

## §2 — Inspection form

### 2.1/2.2 Asset-linked, auto-retrieved  ✅

The fleet field is a `<select>` over `equipment` rows, each option carrying the
register's fleet number, type, brand, model and serial number as `data-*`. The
visible header fields are `readonly` mirrors of hidden inputs that the script
fills on change; nothing in the header is typed.

### 2.3 Consistency with the register  ✅

The client is a convenience, so the server repeats the resolution:
`Inspections::_resolve_inspection_asset()` looks up the posted `equipment_id`
(then the fleet number, for older forms) and **overwrites** `fleet_number`,
`equipment_type`, `brand`, `model` and `serial_number` from the register before
the INSERT. `equipment_id` is stored, so the record is part of that machine's
history — which is what makes the inspection list, the CSV and the PDF agree
with the register.

`Inspection_model::get_register_dataset()` applies the same precedence for
already-submitted rows: the **live** asset row wins, the stored snapshot is the
fallback for records with no asset. One rule, one place, three consumers
(screen, CSV, PDF). Both exports now carry Brand — Date, Fleet, Type, Brand,
Model, S/N, Meter.

*Trade-off, stated plainly:* historical records keep the values they were
filed with when the asset is missing, and are *not* rewritten when the register
is later corrected — a submitted inspection is a snapshot of what was on the
machine that day. If the review wants historical rows to follow register
corrections instead, that is a different (and, I'd argue, worse) design and a
small change to the precedence in one method.

### 2.4 Validation — no non-existent fleet numbers  ✅

Chosen behaviour (per your answer): **no typed fallback**. With an empty or
unavailable register the form is blocked with an explanation rather than
degrading to free text. Server-side, an unresolvable asset redirects back with a
bilingual error and **nothing is written** — not a record with a blank
`equipment_id`, not a record with the posted fleet number.

### 2.5 Record association  ✅

`inspection_records.equipment_id` is now populated for every new record (the
form cannot submit without an asset), and the brand column is added by 0020. The
defect engine and the backlog already key on `equipment_id`, so failed items
now always land on the right machine.

---

## §3 — Architecture

```
        ┌──────────────────────────────────────────────┐
        │  Equipment Master Register (equipment)       │
        │  Fleet No. · Type · Brand · Model · Serial   │
        └───────────────┬──────────────┬───────────────┘
                        │              │
        select on type/brand/model    copy on submit
                        │              │
        ┌───────────────▼───┐   ┌──────▼─────────────────┐
        │ OEM Fluid Specs   │   │ Inspection Module      │
        │ (lube_specif.)    │   │ (inspection_records)   │
        └───────────────┬───┘   └────────────────────────┘
                        │ grade reference (no stock effect)
        ┌───────────────▼───┐
        │ Inventory lines   │
        │ (materials)       │
        └───────────────────┘
```

Both arrows are one-way: nothing downstream writes back to `equipment`, and no
downstream table re-authors a machine. `SYSTEM.md` §5.3 and §7.2 state this as a
rule ("the register is the upstream source") so the next change to either module
has an explicit constraint to respect.

---

## What changed, file by file

| File | Change |
|---|---|
| `database/migrations/0020_oem_model_specs_and_asset_inspections.sql` | New. Brand/model scope + scoped unique key, `inspection_records.brand` (+ guarded back-fill from the linked asset), `materials.lube_type_id` + FK. Every `ALTER` is guarded via `information_schema`; re-runnable. SHA-256 `a0427ae0…f98e44`. |
| `database/schema.sql` | Baseline mirrors 0020 (same DDL before the ledger insert) and records `0020` with the matching checksum. |
| `application/models/Lubricant_model.php` | `get_spec()` scope resolution, `get_specs_for_equipment()`, `find_scope_spec()`, `has_model_scope()`, `get_fleet_brand_models()`, `get_stock_lines_by_lube()`, `clean_scope_key()`; PM/forecast/ledger/budget/compliance reads resolve per machine; non-Active grades excluded. |
| `application/controllers/Lubricants.php` | `specifications()` accepts brand/model, upserts the exact scope, refuses model-without-brand, exposes brand/model options and stock lines. `record()` posts the machine's scope and builds the per-machine OEM panel. |
| `application/models/Workorder_model.php` | WO oil lines resolve the standard for that machine, not just its class. |
| `application/views/lubricants/specifications.php` | Scope inputs with brand/model datalists, scope chips in the master, in-stock references, live "what this scope covers" hint. |
| `application/views/lubricants/record.php` | OEM quantity/variance panel driven by the resolved standard. |
| `application/models/Equipment_model.php` | `get_by_registration_no()` (server-side fleet validation). |
| `application/controllers/Inspections.php` | `_resolve_inspection_asset()`, `_has_inspection_column()`, register-derived header on save, Brand in CSV and PDF payload. |
| `application/models/Inspection_model.php` | Register dataset joins `equipment`/`equipment_types` and prefers live asset values. |
| `application/libraries/Inspection_pdf.php` | Header grid: Date, Fleet, Type, Brand, Model, S/N, Meter. |
| `application/views/inspections/fill.php` | Asset picker, locked mirrors, hidden twins, meter-prefill that respects a typed reading, blocked state when the register is empty. |
| `application/views/inspections/index.php` | Type · brand · model subtitle. |
| `application/models/Materials_model.php`, `application/controllers/Materials.php`, `application/views/materials/item_form.php` | Fluid-grade reference (`LUBE_LINK_FIELD`, `has_lube_link()`, dropdown), reference-only. |
| `application/controllers/Equipment.php`, `application/views/maintenance/equipment_view.php` | Read-only OEM fluid card on the machine detail page. |
| `scripts/migrate.php` | `--verify` asserts 0020's end state and ledger checksum. |
| `tests/run.php` | Baseline-vs-0020 structure, guarded/re-runnable SQL, and the resolver contract (precedence, case-insensitive scope, no cross-brand leakage, pre-0020 fallback). |
| `tests/asset_inspection_ux.js` | New: picker-only fleet field, locked mirrors, server re-derivation, auto-fill simulation, 0020 back-fill scoping. |
| `tests/lubricant_masters_ux.js` | Scope controls + stock references; empty-state assertion aligned with the shipped copy (see below). |
| `.github/workflows/tests.yml` | New job: revert a fresh schema to the pre-0020 shape, migrate, prove the existing standard survived, then `--force` to prove idempotency. |
| `README.md`, `SYSTEM.md`, `database/migrations/README.md`, `tests/README.md` | Documented scope semantics, the upstream-source rule, the 0020 rollout and the new tests. |

---

## Verification status — read this before merging

**Run here:**
- `php tests/run.php` — **580 passed, 0 failed** (run on PHP 8.2 via php-wasm,
  the first time the new cases have actually executed).
- `php tests/backlog_workflow.php` — 97 passed, 0 failed.
- `node tests/{page_titles,navigation_shell,table_ux,reorder_ux,global_find_attention,inspection_templates_ux,lubricant_masters_ux,asset_inspection_ux}.js` — all pass.
- All 377 PHP files parse (`php-parser`); every `materials` INSERT row in
  `schema.sql` was re-checked for column arity after the baseline change.

**Not run here (no MySQL, no browser):**
- The migration itself against MySQL 8 / MariaDB 10.4. The CI job added above is
  the gate for that; run it before deploying.
- Authenticated HTTP/browser passes (`tests/ui_e2e.js`, `tests/live_e2e.py`).
- The `--verify` additions in `scripts/migrate.php`.

**Pre-existing failure, now fixed:** `tests/lubricant_masters_ux.js` was already
failing on the untouched tree — it expected the types catalogue's empty state to
read "No active lubricant types found", but the view ships "No lubricant types
registered". The view copy is correct for the empty catalogue, so the assertion
was aligned with it; the test also needed its DOM stub extended for the new
scope fields. Nothing about that mismatch was introduced by this change, but it
means the Node suite was red before this work started — worth knowing if CI has
been showing it.

## Not in scope / still open

- **Lube quantities are not stock.** Fluids are recorded as consumption, not as
  `materials` with balances (see §7.5/§7.6). Making coolant and oil real stock
  items with balances is a larger change; the grade reference above is
  deliberately the smallest step that answers the review without moving stock
  semantics.
- **`lube_types` is the fluid vocabulary**, not a per-machine parts catalogue;
  the OEM row points at it, so a new grade is one row in Lubricants → Types.
- **Spec rows are not versioned.** Editing a quantity changes it everywhere it
  is read. Consumption rows copy `recommended_qty` at entry, so history keeps
  the figure it was judged against, but the specification master has no audit
  trail of its own.
