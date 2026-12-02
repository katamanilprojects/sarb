-- Migration: Specialization-level Student Batches & Batch Sections
-- Date: 2026-12-02
-- Purpose:
--   1. Move student_batches from degree-level (program_id) to specialization-level (spec_id).
--   2. Create student_batch_sections (batch_id, section) to define Regular / SS / SF / A / B per batch.
--   3. Add spec_id and batch_id to peos for batch-level OBE attachment.
--   4. Backfill all 52 classes that currently have batch_id IS NULL and re-link classes.batch_id
--      to the corresponding specialization-level batch.

SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------------
-- 1. Create student_batch_sections table
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `student_batch_sections` (
  `id` int NOT NULL AUTO_INCREMENT,
  `batch_id` int NOT NULL,
  `section` varchar(10) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT 'Empty = Regular, SS = Self-Supporting, SF = Self-Financed, R = Regular, A/B = Section',
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_batch_section` (`batch_id`, `section`),
  KEY `idx_sbs_batch` (`batch_id`),
  CONSTRAINT `fk_sbs_batch` FOREIGN KEY (`batch_id`) REFERENCES `student_batches` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Sections configured per specialization batch cohort';

-- ---------------------------------------------------------------------------
-- 2. Alter peos to support spec_id and batch_id
-- ---------------------------------------------------------------------------
SET @col_peos_spec := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'peos' AND COLUMN_NAME = 'spec_id'
);
SET @sql_peos_spec := IF(@col_peos_spec = 0,
  'ALTER TABLE `peos` ADD COLUMN `spec_id` int DEFAULT NULL AFTER `program_id`, ADD KEY `idx_peos_spec` (`spec_id`), ADD CONSTRAINT `fk_peos_spec` FOREIGN KEY (`spec_id`) REFERENCES `specialization` (`id`) ON DELETE CASCADE ON UPDATE CASCADE',
  'SELECT 1'
);
PREPARE stmt FROM @sql_peos_spec;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @col_peos_batch := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'peos' AND COLUMN_NAME = 'batch_id'
);
SET @sql_peos_batch := IF(@col_peos_batch = 0,
  'ALTER TABLE `peos` ADD COLUMN `batch_id` int DEFAULT NULL AFTER `spec_id`, ADD KEY `idx_peos_batch` (`batch_id`), ADD CONSTRAINT `fk_peos_batch` FOREIGN KEY (`batch_id`) REFERENCES `student_batches` (`id`) ON DELETE CASCADE ON UPDATE CASCADE',
  'SELECT 1'
);
PREPARE stmt FROM @sql_peos_batch;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Replace uk_dept_prog_peocode_year so different specializations/batches in same dept+program do not collide
SET @idx_peo_old := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'peos' AND INDEX_NAME = 'uk_dept_prog_peocode_year'
);
SET @sql_drop_peo_old := IF(@idx_peo_old > 0,
  'ALTER TABLE `peos` DROP INDEX `uk_dept_prog_peocode_year`',
  'SELECT 1'
);
PREPARE stmt FROM @sql_drop_peo_old;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @idx_peo_new := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'peos' AND INDEX_NAME = 'uk_peo_scope_code_year'
);
SET @sql_add_peo_new := IF(@idx_peo_new = 0,
  'ALTER TABLE `peos` ADD UNIQUE KEY `uk_peo_scope_code_year` (`dept_id`, `program_id`, `spec_id`, `batch_id`, `peo_code`, `effective_from_year`)',
  'SELECT 1'
);
PREPARE stmt FROM @sql_add_peo_new;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- 3. Alter student_batches to prepare for spec_id
-- ---------------------------------------------------------------------------
SET @col_sb_spec := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_batches' AND COLUMN_NAME = 'spec_id'
);
SET @sql_sb_spec := IF(@col_sb_spec = 0,
  'ALTER TABLE `student_batches` ADD COLUMN `spec_id` int DEFAULT NULL AFTER `program_id`, ADD KEY `idx_sb_program` (`program_id`), ADD KEY `idx_sb_spec` (`spec_id`), ADD CONSTRAINT `fk_sb_spec` FOREIGN KEY (`spec_id`) REFERENCES `specialization` (`id`) ON UPDATE CASCADE',
  'SELECT 1'
);
PREPARE stmt FROM @sql_sb_spec;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Drop old unique key uk_program_batch (program_id, batch_name) if present
SET @idx_uk_prog := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_batches' AND INDEX_NAME = 'uk_program_batch'
);
SET @sql_drop_uk_prog := IF(@idx_uk_prog > 0,
  'ALTER TABLE `student_batches` DROP INDEX `uk_program_batch`',
  'SELECT 1'
);
PREPARE stmt FROM @sql_drop_uk_prog;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- 4. Ensure missing program-level cohorts exist before specialization expansion
-- ---------------------------------------------------------------------------
-- 2026-2028 M.Tech (R25, reg_id=6)
INSERT INTO `student_batches` (`program_id`, `spec_id`, `regulation_id`, `batch_name`, `admission_year`, `graduation_year`, `is_active`)
SELECT 3, NULL, 6, '2026-2028', 2026, 2028, 1
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM `student_batches` WHERE `program_id` = 3 AND `batch_name` = '2026-2028'
);

-- 2026-2028 M.C.A (R26, reg_id=8)
INSERT INTO `student_batches` (`program_id`, `spec_id`, `regulation_id`, `batch_name`, `admission_year`, `graduation_year`, `is_active`)
SELECT 2, NULL, 8, '2026-2028', 2026, 2028, 1
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM `student_batches` WHERE `program_id` = 2 AND `batch_name` = '2026-2028'
);

-- ---------------------------------------------------------------------------
-- 5. Backfill the 52 classes where batch_id IS NULL (to program-level batches)
-- ---------------------------------------------------------------------------
-- B.Tech 2026-2027 II Yr - II Sem -> 2025-2029
UPDATE `classes` c
JOIN `specialization` s ON s.id = c.spec_id
JOIN `student_batches` b ON b.program_id = 1 AND b.spec_id IS NULL AND b.batch_name = '2025-2029'
SET c.batch_id = b.id
WHERE c.batch_id IS NULL AND s.prog_id = 1 AND c.acad_year = '2026-2027' AND c.yearsem = 'II Yr - II Sem';

-- B.Tech 2026-2027 III Yr - II Sem -> 2024-2028
UPDATE `classes` c
JOIN `specialization` s ON s.id = c.spec_id
JOIN `student_batches` b ON b.program_id = 1 AND b.spec_id IS NULL AND b.batch_name = '2024-2028'
SET c.batch_id = b.id
WHERE c.batch_id IS NULL AND s.prog_id = 1 AND c.acad_year = '2026-2027' AND c.yearsem = 'III Yr - II Sem';

-- B.Tech 2026-2027 IV Yr - II Sem -> 2023-2027
UPDATE `classes` c
JOIN `specialization` s ON s.id = c.spec_id
JOIN `student_batches` b ON b.program_id = 1 AND b.spec_id IS NULL AND b.batch_name = '2023-2027'
SET c.batch_id = b.id
WHERE c.batch_id IS NULL AND s.prog_id = 1 AND c.acad_year = '2026-2027' AND c.yearsem = 'IV Yr - II Sem';

-- M.Tech 2025-2026 II Sem & 2026-2027 III Sem -> 2025-2027
UPDATE `classes` c
JOIN `specialization` s ON s.id = c.spec_id
JOIN `student_batches` b ON b.program_id = 3 AND b.spec_id IS NULL AND b.batch_name = '2025-2027'
SET c.batch_id = b.id
WHERE c.batch_id IS NULL AND s.prog_id = 3
  AND ((c.acad_year = '2025-2026' AND c.yearsem = 'II Sem') OR (c.acad_year = '2026-2027' AND c.yearsem = 'III Sem'));

-- M.Tech 2026-2027 I Sem -> 2026-2028
UPDATE `classes` c
JOIN `specialization` s ON s.id = c.spec_id
JOIN `student_batches` b ON b.program_id = 3 AND b.spec_id IS NULL AND b.batch_name = '2026-2028'
SET c.batch_id = b.id
WHERE c.batch_id IS NULL AND s.prog_id = 3 AND c.acad_year = '2026-2027' AND c.yearsem = 'I Sem';

-- M.C.A 2026-2027 I Sem -> 2026-2028
UPDATE `classes` c
JOIN `specialization` s ON s.id = c.spec_id
JOIN `student_batches` b ON b.program_id = 2 AND b.spec_id IS NULL AND b.batch_name = '2026-2028'
SET c.batch_id = b.id
WHERE c.batch_id IS NULL AND s.prog_id = 2 AND c.acad_year = '2026-2027' AND c.yearsem = 'I Sem';

-- ---------------------------------------------------------------------------
-- 6. Expand program-level student_batches into specialization-level batches
-- ---------------------------------------------------------------------------
INSERT INTO `student_batches` (`program_id`, `spec_id`, `regulation_id`, `batch_name`, `admission_year`, `graduation_year`, `is_active`, `created_at`)
SELECT
  b.program_id,
  s.id AS spec_id,
  b.regulation_id,
  b.batch_name,
  b.admission_year,
  b.graduation_year,
  b.is_active,
  b.created_at
FROM `student_batches` b
JOIN `specialization` s ON s.prog_id = b.program_id
WHERE b.spec_id IS NULL
  AND (
    s.status = 1
    OR EXISTS (SELECT 1 FROM `classes` c WHERE c.batch_id = b.id AND c.spec_id = s.id)
  )
  AND NOT EXISTS (
    SELECT 1 FROM `student_batches` existing
    WHERE existing.spec_id = s.id AND existing.batch_name = b.batch_name
  );

-- Re-link classes.batch_id from old program-level batch to new specialization-level batch
UPDATE `classes` c
JOIN `student_batches` old_b ON old_b.id = c.batch_id AND old_b.spec_id IS NULL
JOIN `student_batches` new_b ON new_b.spec_id = c.spec_id AND new_b.batch_name = old_b.batch_name
SET c.batch_id = new_b.id;

-- Re-link po_pso.batch_id if any rows reference an old program-level batch
UPDATE `po_pso` p
JOIN `student_batches` old_b ON old_b.id = p.batch_id AND old_b.spec_id IS NULL
JOIN `student_batches` new_b ON new_b.spec_id = p.specid AND new_b.batch_name = old_b.batch_name
SET p.batch_id = new_b.id;

-- Remove old program-level (spec_id IS NULL) rows from student_batches
DELETE FROM `student_batches` WHERE `spec_id` IS NULL;

-- Enforce NOT NULL and UNIQUE (spec_id, batch_name) on student_batches
ALTER TABLE `student_batches`
  MODIFY COLUMN `spec_id` int NOT NULL;

SET @idx_uk_spec := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_batches' AND INDEX_NAME = 'uk_spec_batch'
);
SET @sql_add_uk_spec := IF(@idx_uk_spec = 0,
  'ALTER TABLE `student_batches` ADD UNIQUE KEY `uk_spec_batch` (`spec_id`, `batch_name`)',
  'SELECT 1'
);
PREPARE stmt FROM @sql_add_uk_spec;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- 7. Seed student_batch_sections from existing classes (and default '' if none)
-- ---------------------------------------------------------------------------
INSERT IGNORE INTO `student_batch_sections` (`batch_id`, `section`, `is_active`)
SELECT DISTINCT `batch_id`, `section`, 1
FROM `classes`
WHERE `batch_id` IS NOT NULL;

INSERT IGNORE INTO `student_batch_sections` (`batch_id`, `section`, `is_active`)
SELECT `id`, '', 1
FROM `student_batches` b
WHERE NOT EXISTS (
  SELECT 1 FROM `student_batch_sections` sbs WHERE sbs.batch_id = b.id
);

SET FOREIGN_KEY_CHECKS = 1;
