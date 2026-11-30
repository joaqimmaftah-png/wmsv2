-- =============================================================================
-- Migration 0020: Model-level OEM fluid standards & asset-linked inspections
-- =============================================================================
-- Two additive changes, both derived from the workshop review:
--
--   1. OEM fluid specifications may now name the equipment BRAND and MODEL
--      (e.g. ADT / CAT / 745, ADT / XCMG / XDA45), not only the machine class.
--      A row that leaves brand+model empty stays the class-wide default, so
--      every existing specification, PM prerequisite and compliance figure is
--      unchanged. `Lubricant_model::get_spec()` resolves the most specific row:
--      brand+model → class default. The UNIQUE key that used to be
--      (equipment_type_id, lube_type_id) becomes
--      (equipment_type_id, brand, model, lube_type_id) with normalised blank
--      strings ('' = class-wide), because MySQL/MariaDB treat NULLs as
--      distinct and would otherwise allow duplicate class-wide rows.
--
--   2. An inspection record stores the asset BRAND alongside the fleet
--      number, type, serial number and model it already carried, so a
--      submitted inspection is a faithful snapshot of the asset register
--      (site review 2026-11 §2 "Automatic Data Retrieval").
--
--   3. An inventory item may reference the fluid grade it stocks
--      (`materials.lube_type_id`). Lubricants are not stock items in this
--      application, so the link is a reference only: it never moves stock and
--      never changes the issue ledger. It lets the OEM standards show which
--      stock line supplies each grade.
--
-- Additive and re-runnable: nothing is rewritten, dropped or back-filled with
-- invented data. Refs: site review 2026-11 "OEM Fluid Specifications &
-- Inspection Form Requirements" (§1, §3).
-- =============================================================================

SET NAMES utf8mb4;

-- ─── 1. lube_specifications: brand / model scope ─────────────────────────────

SET @_wms_chk := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lube_specifications' AND COLUMN_NAME = 'brand');
SET @_wms_ddl := IF(@_wms_chk = 0, 'ALTER TABLE `lube_specifications` ADD COLUMN `brand` varchar(100) NOT NULL DEFAULT '''' COMMENT ''Manufacturer brand this standard applies to; empty = the whole equipment class'' AFTER `equipment_type_id`', 'SELECT ''lube_specifications.brand exists'' AS migration_note');
PREPARE _wms_stmt FROM @_wms_ddl;
EXECUTE _wms_stmt;
DEALLOCATE PREPARE _wms_stmt;

SET @_wms_chk := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lube_specifications' AND COLUMN_NAME = 'model');
SET @_wms_ddl := IF(@_wms_chk = 0, 'ALTER TABLE `lube_specifications` ADD COLUMN `model` varchar(100) NOT NULL DEFAULT '''' COMMENT ''Model within the brand; empty = every model of the brand or class'' AFTER `brand`', 'SELECT ''lube_specifications.model exists'' AS migration_note');
PREPARE _wms_stmt FROM @_wms_ddl;
EXECUTE _wms_stmt;
DEALLOCATE PREPARE _wms_stmt;

-- Normalise the scope of rows that predate the columns. Adding a NOT NULL
-- column gives existing rows the '' default on both engines, but a manual
-- edit or a dump restored without strict mode can leave NULLs behind, and
-- NULLs would both dodge the unique key and hide the row from the resolver.
UPDATE `lube_specifications` SET `brand` = '' WHERE `brand` IS NULL;
UPDATE `lube_specifications` SET `model` = '' WHERE `model` IS NULL;

SET @_wms_chk := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lube_specifications' AND INDEX_NAME = 'uq_lube_spec_eq_lube');
SET @_wms_ddl := IF(@_wms_chk > 0, 'ALTER TABLE `lube_specifications` DROP INDEX `uq_lube_spec_eq_lube`', 'SELECT ''lube_specifications.uq_lube_spec_eq_lube already dropped'' AS migration_note');
PREPARE _wms_stmt FROM @_wms_ddl;
EXECUTE _wms_stmt;
DEALLOCATE PREPARE _wms_stmt;

SET @_wms_chk := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lube_specifications' AND INDEX_NAME = 'uq_lube_spec_scope');
SET @_wms_ddl := IF(@_wms_chk = 0, 'ALTER TABLE `lube_specifications` ADD UNIQUE INDEX `uq_lube_spec_scope` (`equipment_type_id`,`brand`,`model`,`lube_type_id`)', 'SELECT ''lube_specifications.uq_lube_spec_scope exists'' AS migration_note');
PREPARE _wms_stmt FROM @_wms_ddl;
EXECUTE _wms_stmt;
DEALLOCATE PREPARE _wms_stmt;

SET @_wms_chk := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lube_specifications' AND INDEX_NAME = 'idx_lube_spec_eq_lube');
SET @_wms_ddl := IF(@_wms_chk = 0, 'ALTER TABLE `lube_specifications` ADD INDEX `idx_lube_spec_eq_lube` (`equipment_type_id`,`lube_type_id`)', 'SELECT ''lube_specifications.idx_lube_spec_eq_lube exists'' AS migration_note');
PREPARE _wms_stmt FROM @_wms_ddl;
EXECUTE _wms_stmt;
DEALLOCATE PREPARE _wms_stmt;

-- ─── 2. inspection_records: the asset brand ──────────────────────────────────

SET @_wms_chk := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'inspection_records' AND COLUMN_NAME = 'brand');
SET @_wms_ddl := IF(@_wms_chk = 0, 'ALTER TABLE `inspection_records` ADD COLUMN `brand` varchar(100) DEFAULT NULL COMMENT ''Asset brand copied from the register when the record was submitted'' AFTER `equipment_type`', 'SELECT ''inspection_records.brand exists'' AS migration_note');
PREPARE _wms_stmt FROM @_wms_ddl;
EXECUTE _wms_stmt;
DEALLOCATE PREPARE _wms_stmt;

-- Back-fill only where the linked asset is unambiguous. Historic rows that
-- never referenced an asset keep their blank brand; nothing is invented.
UPDATE `inspection_records` ir
INNER JOIN `equipment` e ON e.`id` = ir.`equipment_id`
SET ir.`brand` = e.`brand`
WHERE (ir.`brand` IS NULL OR ir.`brand` = '') AND e.`brand` IS NOT NULL AND e.`brand` <> '';

-- ─── 3. materials: the fluid grade an inventory line stocks ──────────────────

SET @_wms_chk := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'materials' AND COLUMN_NAME = 'lube_type_id');
SET @_wms_ddl := IF(@_wms_chk = 0, 'ALTER TABLE `materials` ADD COLUMN `lube_type_id` int(11) DEFAULT NULL COMMENT ''Lubricant grade this stock line holds (reference only — lubricants are not stock items)'' AFTER `application`', 'SELECT ''materials.lube_type_id exists'' AS migration_note');
PREPARE _wms_stmt FROM @_wms_ddl;
EXECUTE _wms_stmt;
DEALLOCATE PREPARE _wms_stmt;

SET @_wms_chk := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'materials' AND INDEX_NAME = 'idx_mat_lube_type');
SET @_wms_ddl := IF(@_wms_chk = 0, 'ALTER TABLE `materials` ADD INDEX `idx_mat_lube_type` (`lube_type_id`)', 'SELECT ''materials.idx_mat_lube_type exists'' AS migration_note');
PREPARE _wms_stmt FROM @_wms_ddl;
EXECUTE _wms_stmt;
DEALLOCATE PREPARE _wms_stmt;

UPDATE `materials` SET `lube_type_id` = NULL WHERE `lube_type_id` IS NOT NULL AND `lube_type_id` NOT IN (SELECT `id` FROM `lube_types`);

SET @_wms_chk := (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'materials' AND CONSTRAINT_NAME = 'fk_mat_lube_type' AND CONSTRAINT_TYPE = 'FOREIGN KEY');
SET @_wms_ddl := IF(@_wms_chk = 0, 'ALTER TABLE `materials` ADD CONSTRAINT `fk_mat_lube_type` FOREIGN KEY (`lube_type_id`) REFERENCES `lube_types` (`id`) ON DELETE SET NULL', 'SELECT ''materials.fk_mat_lube_type exists'' AS migration_note');
PREPARE _wms_stmt FROM @_wms_ddl;
EXECUTE _wms_stmt;
DEALLOCATE PREPARE _wms_stmt;
