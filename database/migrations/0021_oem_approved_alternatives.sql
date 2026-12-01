-- =============================================================================
-- Migration 0021: OEM-approved fluid grades and their alternatives
-- =============================================================================
-- Field feedback on 0020: one fill may have more than one OEM-approved grade —
-- the OEM's own fluid ("Recommended") plus approved equivalents ("Alternative").
-- They are not two requirements: the machine takes ONE of them, to ONE fill
-- quantity, so the group must be counted once by requirement, forecast, budget
-- and compliance.
--
-- Each approved grade keeps its OWN fill quantity and service interval, because
-- the approved grades may differ. An alternative is its own row in the same
-- scope (equipment type, brand, model) and a DIFFERENT fluid grade, linked to
-- the Recommended row it may stand in for.
--
-- New columns on `lube_specifications`:
--
--   `role`           'Recommended' (default; every pre-0021 row is this) or
--                    'Alternative'.
--   `group_spec_id`  the Recommended row an Alternative substitutes for
--                    (NULL on a Recommended row).
--   `group_key`      STORED generated: IFNULL(group_spec_id, 0). It exists only
--                    so the unique key below can constrain a nullable column —
--                    MySQL and MariaDB treat NULLs in a unique key as distinct.
--
-- Uniqueness: one row per (scope, fluid grade, group). Two rules come from it:
--   * a fill can hold exactly ONE Recommended grade (group_key = 0);
--   * an approved alternative appears once per Recommended row.
--
-- Integrity: an Alternative must point at a Recommended row in the SAME
-- equipment type, brand and model, for a DIFFERENT fluid grade. Anything else
-- is demoted back to Recommended with no group — which is exactly what the row
-- meant before 0021 — so an inconsistent database cannot block the migration.
-- Delete is RESTRICT: a Recommended row that still has alternatives cannot be
-- removed until they are, so no approved grade is ever orphaned silently.
--
-- Additive and re-runnable: no quantity, interval or scope is rewritten, no row
-- is deleted, and every ALTER is guarded through information_schema. The only
-- rows 0021 can change are already-inconsistent alternatives, which are demoted
-- to Recommended (see section 2) — their figures are never touched.
--
-- Refs: field feedback 2026-12 — "Keep equipment type, brand, model, fluid
-- specification, approved alternatives and fill quantities structured
-- consistently, with quantities linked to the applicable OEM-approved grade."
-- =============================================================================

SET NAMES utf8mb4;

-- ─── 1. the new columns ──────────────────────────────────────────────────────

SET @_wms_chk := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lube_specifications' AND COLUMN_NAME = 'role');
SET @_wms_ddl := IF(@_wms_chk = 0, 'ALTER TABLE `lube_specifications` ADD COLUMN `role` varchar(20) NOT NULL DEFAULT ''Recommended'' COMMENT ''Recommended = the OEM first choice; Alternative = an approved substitute for group_spec_id'' AFTER `notes`', 'SELECT ''lube_specifications.role exists'' AS migration_note');
PREPARE _wms_stmt FROM @_wms_ddl;
EXECUTE _wms_stmt;
DEALLOCATE PREPARE _wms_stmt;

SET @_wms_chk := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lube_specifications' AND COLUMN_NAME = 'group_spec_id');
SET @_wms_ddl := IF(@_wms_chk = 0, 'ALTER TABLE `lube_specifications` ADD COLUMN `group_spec_id` int(11) DEFAULT NULL COMMENT ''For an Alternative: the Recommended row it substitutes for'' AFTER `role`', 'SELECT ''lube_specifications.group_spec_id exists'' AS migration_note');
PREPARE _wms_stmt FROM @_wms_ddl;
EXECUTE _wms_stmt;
DEALLOCATE PREPARE _wms_stmt;

-- A STORED generated column, not a functional key part: MariaDB 10.4 (the XAMPP
-- engine) has no functional indexes, and the unique key below needs to treat
-- "no group" as one value rather than as an unlimited number of NULLs.
SET @_wms_chk := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lube_specifications' AND COLUMN_NAME = 'group_key');
SET @_wms_ddl := IF(@_wms_chk = 0, 'ALTER TABLE `lube_specifications` ADD COLUMN `group_key` int(11) AS (IFNULL(`group_spec_id`,0)) STORED COMMENT ''Generated: 0 for a Recommended row, else its group''', 'SELECT ''lube_specifications.group_key exists'' AS migration_note');
PREPARE _wms_stmt FROM @_wms_ddl;
EXECUTE _wms_stmt;
DEALLOCATE PREPARE _wms_stmt;

-- Rows written before this migration are the OEM first choice.
UPDATE `lube_specifications` SET `role` = 'Recommended'
 WHERE `role` IS NULL OR `role` NOT IN ('Recommended', 'Alternative');

-- ─── 2. demote anything that is not a coherent alternative ───────────────────
-- Same scope, different grade, parent is a real Recommended row that is not
-- itself. This can only affect rows that are already inconsistent, because the
-- application refuses to create them.

UPDATE `lube_specifications` AS `alt`
LEFT JOIN `lube_specifications` AS `grp` ON `grp`.`id` = `alt`.`group_spec_id`
SET `alt`.`role` = 'Recommended', `alt`.`group_spec_id` = NULL
WHERE `alt`.`role` = 'Alternative'
  AND (`grp`.`id` IS NULL
       OR `grp`.`id` = `alt`.`id`
       OR `grp`.`role` <> 'Recommended'
       OR `grp`.`equipment_type_id` <> `alt`.`equipment_type_id`
       OR `grp`.`brand` <> `alt`.`brand`
       OR `grp`.`model` <> `alt`.`model`
       OR `grp`.`lube_type_id` = `alt`.`lube_type_id`);

UPDATE `lube_specifications` SET `group_spec_id` = NULL
 WHERE `role` = 'Recommended' AND `group_spec_id` IS NOT NULL;

-- The unique key below is what keeps the demotion honest: resolving a dangling
-- pointer awards that row a Recommended slot of its own, so a second Recommended
-- row for the same fill makes the index build fail loudly instead of silently
-- double-counting that fill's requirement.

-- ─── 3. keys ─────────────────────────────────────────────────────────────────
-- 0020's key allowed exactly one row per (scope, fluid). 0021 replaces it with
-- one key that also lets a fill carry its approved alternatives.

SET @_wms_ddl := IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lube_specifications'
       AND INDEX_NAME = 'uq_lube_spec_scope') > 0,
  'ALTER TABLE `lube_specifications` DROP INDEX `uq_lube_spec_scope`',
  'SELECT ''lube_specifications.uq_lube_spec_scope already dropped'' AS migration_note');
PREPARE _wms_stmt FROM @_wms_ddl;
EXECUTE _wms_stmt;
DEALLOCATE PREPARE _wms_stmt;

SET @_wms_ddl := IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lube_specifications'
       AND INDEX_NAME = 'uq_lube_spec_grade') = 0,
  'ALTER TABLE `lube_specifications` ADD UNIQUE INDEX `uq_lube_spec_grade` (`equipment_type_id`,`brand`,`model`,`lube_type_id`,`group_key`)',
  'SELECT ''lube_specifications.uq_lube_spec_grade exists'' AS migration_note');
PREPARE _wms_stmt FROM @_wms_ddl;
EXECUTE _wms_stmt;
DEALLOCATE PREPARE _wms_stmt;

SET @_wms_ddl := IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lube_specifications'
       AND INDEX_NAME = 'idx_lube_spec_group') = 0,
  'ALTER TABLE `lube_specifications` ADD INDEX `idx_lube_spec_group` (`group_spec_id`)',
  'SELECT ''lube_specifications.idx_lube_spec_group exists'' AS migration_note');
PREPARE _wms_stmt FROM @_wms_ddl;
EXECUTE _wms_stmt;
DEALLOCATE PREPARE _wms_stmt;

-- The self-reference is added last and only when nothing dangles.
SET @_wms_chk := (SELECT COUNT(*) FROM `lube_specifications` AS `a`
                   LEFT JOIN `lube_specifications` AS `b` ON `b`.`id` = `a`.`group_spec_id`
                  WHERE `a`.`group_spec_id` IS NOT NULL AND `b`.`id` IS NULL);
SET @_wms_ddl := IF(@_wms_chk = 0 AND
  (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
     WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'lube_specifications'
       AND CONSTRAINT_NAME = 'fk_lube_spec_group') = 0,
  'ALTER TABLE `lube_specifications` ADD CONSTRAINT `fk_lube_spec_group` FOREIGN KEY (`group_spec_id`) REFERENCES `lube_specifications` (`id`)',
  'SELECT ''lube_specifications.fk_lube_spec_group skipped or exists'' AS migration_note');
PREPARE _wms_stmt FROM @_wms_ddl;
EXECUTE _wms_stmt;
DEALLOCATE PREPARE _wms_stmt;
