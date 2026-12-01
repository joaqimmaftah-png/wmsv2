# Response to the review — OEM-approved alternative grades

**Reviewer brief (field feedback).** One fill can use more than one type of oil.
The screen must show the **Recommended oil** and any **Alternative(s)**, while
keeping the equipment type, brand, model, fluid specification, approved
alternatives and fill quantities structured consistently — **with quantities
linked to the applicable OEM-approved fluid grade**.

**What was done.** A fill is now one *group*: exactly one Recommended grade plus
any number of approved alternatives, each an ordinary specification row of the
same (type, brand, model) scope for a **different** fluid grade. Quantities and
intervals stay on **each grade**, not on the group. Because the machine takes
only one of them, everything that counts a requirement counts the fill **once**,
and everything that records what was poured measures the grade that was poured.

The point that matters most, and the one this change was built around: **a
second row for the same fill used to double the requirement and score a correct
substitute fill as 50 % compliance.** That is now impossible by construction, not
by convention.

| # | Reviewer requirement | Answer | Where |
|---|---|---|---|
| 1 | Show a Recommended oil | **Done** — the standing standard of each fill | `Lubricant_model::get_specs_for_equipment` |
| 2 | Show the approved alternative(s) | **Done** — listed under the recommended grade | `views/maintenance/equipment_view.php`, `views/lubricants/record.php` |
| 3 | Keep quantity **and** interval | **Done** — per grade, never inherited | `0021…sql`, `Lubricants::specifications` |
| 4 | Quantities linked to the OEM-approved grade | **Done** — a consumption line is measured against the grade actually used | `Lubricant_model::get_grade_spec` |
| 5 | One consistent structure | **Done** — same (type, brand, model) scope for both roles | `SYSTEM.md` §lubricants |
| 6 | Standardise model names like the 0020 scope keys | **Carried through** — `CAT 745` = `cat 745` = `Cat 745` | `clean_scope_key` |
| 7 | Verify the approved grades against the OEM manual | **Needs the manual** — see §4, this is the one open item | — |
| 8 | Different fill quantity ⇒ separate standard, not a substitute | **Stated in the form** and enforced by what the model returns | role hint, `group_fill` |

---

## §1 — Why two oils are two different things

The feedback ("one fill can use more than one type of oil") covers two cases that
must not be solved the same way:

1. **Two fluids in two compartments** — engine oil *and* hydraulic oil. Already
   handled: they are two rows with two `lube_type_id`s and two requirements.
2. **Two acceptable grades for the same fill** — 15W-40 *or* 10W-30 in the same
   sump. This was the real gap.

A naive second row for case 2 makes the requirement 28 L + 28 L = 56 L, and a
maintenance team that correctly fills 28 L of the approved substitute is scored
at 50 % compliance. The fix therefore had to be structural.

## §2 — The structure

`lube_specifications` gains three columns:

| Column | Meaning |
|---|---|
| `role` | `Recommended` (the OEM first choice, the default for every existing row) or `Alternative` (an approved substitute) |
| `group_spec_id` | the Recommended row an Alternative replaces; NULL on a Recommended row |
| `group_key` | STORED generated `IFNULL(group_spec_id,0)`; exists only so one unique key can cover a nullable column |

Uniqueness, `uq_lube_spec_grade` (type, brand, model, fluid, `group_key`),
enforces both rules the reviewer's structure implies:

- a fill holds **exactly one** Recommended grade (`group_key` = 0), so a second
  one cannot silently double the requirement;
- an approved alternative appears **once** per Recommended row.

`fk_lube_spec_group` is `RESTRICT`, so a standard with alternatives cannot be
deleted out from under them. `group_key` is a stored generated column rather than
a functional index because MariaDB 10.4 — the XAMPP engine this project is
installed on — has no functional indexes, and because NULLs in a unique key are
distinct on both MySQL and MariaDB.

Model names normalise through the same `clean_scope_key()` the 0020 scope keys
use, so `CAT 745`, `cat 745` and `Cat 745` are one machine for the scope, the
group and the duplicate check alike.

## §3 — Quantities belong to the grade, not to the fill

The reviewer asked for quantities *linked to the applicable OEM-approved grade*.
That rule drives three separate behaviours, and keeping them apart is the whole
design:

| Consumer | Uses | Why |
|---|---|---|
| Requirement, forecast, budget | the **Recommended** quantity, once per fill | the machine needs one fill, whichever approved grade is used |
| Compliance | consumption of **every** grade in the group, folded onto the fill | filling with the substitute must not read as a shortfall |
| A consumption line (manual issue or work-order oil line) | the **issued grade's own** quantity | the variance shown is the one the OEM specifies for the fluid actually poured |

`get_spec()` answers with the standing standard (and, for a grade that is only an
approved alternative, with the standard it replaces) because its callers count
the fill once. `get_grade_spec()` answers with the grade itself because its
callers measure a physical pour. Using one for the other is the specific mistake
this split prevents.

## §4 — Approved grades must be traceable to the OEM manual

The system does not invent equivalences: an alternative is only ever the grade a
supervisor enters and points at the standard it replaces, and the application
refuses a parent from another equipment type, brand or model, a parent that is
itself an alternative, and a substitute for its own grade.

**One thing could not be done here, and it is the reviewer's own check:** this
environment has no access to the CAT 745 O&M fluid table, so the specific grades
have not been verified against the manual. The rule the reviewer set out is in
place and stated on the form — *if two approved grades require different fill
quantities they are separate standards, not substitutes* — but the data entry
still has to come from the manual. Recommended process:

1. Take the fluid table for the 745 from the O&M manual.
2. For each fill, enter the OEM first choice as **Recommended** with the manual's
   capacity and interval.
3. For each other grade the manual lists for that **same** fill *and the same
   capacity*, enter **Alternative**, pointing at the recommended grade, with that
   grade's own capacity and interval.
4. If the manual gives a grade a **different** capacity, stop: that is a separate
   standard, not a substitute. Enter it as Recommended for the fluid it fills.

## §5 — Migration behaviour

`0021_oem_approved_alternatives.sql` is additive, guarded on
`information_schema`, and re-runnable (verified in CI on MariaDB 10.4 and MySQL
8.0). On an existing database:

- every row becomes `role='Recommended'` with no group — **exactly what it meant
  before**, so no quantity, interval or scope changes and every figure on every
  screen is identical;
- rows that are *already* inconsistent (an alternative pointing at a standard
  that does not exist, another scope, another grade) are demoted to Recommended
  with their figures untouched, because a grade with no parent has nothing to
  substitute for;
- the unique key is what keeps that honest: if demoting a row would give a fill a
  second Recommended grade, the index build fails loudly instead of silently
  double-counting that fill's requirement.

## §6 — Tests

| Check | Result |
|---|---|
| `php tests/run.php` | **616 passed, 0 failed** (baseline before this change: 581) |
| `php tests/backlog_workflow.php` | 97 passed, 0 failed |
| `node tests/lubricant_masters_ux.js` | passed — spec editor, plus the role/parent warnings |
| all 24 JS suites | passed |
| Migration, both engines | CI job *Verify 0021 upgrades an existing database without touching its standards* — passes on MariaDB 10.4 **and** MySQL 8.0 |

Three pre-existing CI steps had to be repaired as part of this, because 0021
changes what a correct database looks like and they were asserting the 0020
shape:

- **`migrate.php --verify`** demanded `uq_lube_spec_scope`, which 0021
  deliberately drops. A fresh install therefore failed its own health check
  while the schema was correct. The 0020 block now asserts only that the older
  class-wide key is gone; the 0021 block asserts what took over.
- **the 0020 upgrade rehearsal** dropped structures 0021 had already removed, so
  its own fixture failed before the migrator ran.
- **the 0020 rehearsal also needed 0021's artifacts stripped** — with them
  present the database was not pre-0020 and the upgrade under test never ran.

Both rehearsals now build the state they claim to build, guard every drop on
`information_schema`, and fail with a check-run annotation naming what went
wrong instead of a bare `exit code 1` (via `scripts/ci_verify.sh`).

The new resolution tests are the ones worth reading: a fill with alternatives is
**one** requirement; a substitute issued is credited to its fill and is **not** a
shortfall; another machine's approved grades never join the group; an alternative
alone establishes no requirement; a grade approved for another fill is never
adopted; and a consumption line uses the substitute's own approved quantity.

## §7 — Files

| File | Change |
|---|---|
| `database/migrations/0021_oem_approved_alternatives.sql` | new — columns, keys, FK, demotion of inconsistent rows |
| `database/schema.sql` | table definition, embedded 0021 block, ledger row |
| `application/models/Lubricant_model.php` | `group_fill()`, `grade_ids()`, `grade_map()`, `has_alternatives()`, `get_grade_spec()`, group-aware requirement/compliance/ledger, scoped `get_spec()` |
| `application/controllers/Lubricants.php` | role/parent validation on save, approved-grade map for the record screen |
| `application/models/Workorder_model.php` | oil lines measured against the issued grade |
| `application/views/lubricants/specifications.php` | role + parent pickers, early warnings, role chips in the list |
| `application/views/lubricants/record.php` | OEM panel names the approved grades |
| `application/views/maintenance/equipment_view.php` | alternatives listed with their own quantities |
| `scripts/migrate.php` | `--verify` checks for 0021 |
| `tests/run.php`, `tests/lubricant_masters_ux.js` | coverage for the above |
