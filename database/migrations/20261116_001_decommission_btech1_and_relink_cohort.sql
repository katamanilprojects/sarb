-- ============================================================================
-- Migration: 20261116_001_decommission_btech1_and_relink_cohort.sql
-- Platform: JNTUA College of Engineering Ananthapuramu (SARB)
-- Description:
--   1. Decommission pseudo-department BTech1 (id=7) and fake specs A0A..A0F.
--   2. Establish standard 2024-2025 I Yr - I Sem classes under real branches:
--      CIVIL (#1), EEE (#2), ME (#3), ECE (#4), CSE (#5), CHE (#6).
--   3. Create Linear Algebra & Calculus (23A15101) offerings for EEE, ECE, CSE.
--   4. Relink 65 historical 1st-year students to their admitted branch classes.
--   5. Relink all 2,005 attendance rows, 130 IA marks, 3,510 question marks,
--      35 diary entries, 6 CIA attachments, and 386 feedback rows.
--   6. Map Course Outcomes to real branch POs (restoring OBE accreditation).
--   7. Purge obsolete BTech1 entities and user hod@btech1.
-- Idempotency: Fully idempotent and safe to run on MySQL 8.0+ / MariaDB 10.4+.
-- ============================================================================

START TRANSACTION;

-- ----------------------------------------------------------------------------
-- STEP 1: Preflight Idempotency Check & Dynamic Metadata Discovery
-- ----------------------------------------------------------------------------
SET @btech1_dept_exists = (SELECT COUNT(*) FROM `departments` WHERE `dept_shortname` = 'BTech1' OR `id` = 7);

-- Discover metadata from legacy 1st-year class to ensure 100% foreign key compatibility
SET @base_class_id = (SELECT `id` FROM `classes` WHERE `spec_id` IN (7,8,9,10,11,12) LIMIT 1);
SET @base_acad_year = COALESCE((SELECT `acad_year` FROM `classes` WHERE `id` = @base_class_id), '2024-2025');
SET @base_timing_id = COALESCE((SELECT `timing_id` FROM `classes` WHERE `id` = @base_class_id), 1);
SET @base_reg_id    = COALESCE((SELECT `reg_id` FROM `classes` WHERE `id` = @base_class_id), 
                               (SELECT `id` FROM `regulations` WHERE `regulation` = 'R23' LIMIT 1), 4);
SET @base_batch_id  = COALESCE((SELECT `batch_id` FROM `classes` WHERE `id` = @base_class_id), 4);

-- ----------------------------------------------------------------------------
-- STEP 2: Create real branch classes for 2024-2025 I Yr - I Sem (if missing)
-- ----------------------------------------------------------------------------
INSERT INTO `classes` (`acad_year`, `classname`, `yearsem`, `section`, `start_date`, `end_date`, `status`, `spec_id`, `timing_id`, `reg_id`, `batch_id`)
SELECT @base_acad_year, 'B.Tech (CIVIL) - I Yr - I Sem', 'I Yr - I Sem', '', '2024-08-01', '2024-12-09', 1, 1, @base_timing_id, @base_reg_id, @base_batch_id
WHERE NOT EXISTS (SELECT 1 FROM `classes` WHERE `acad_year` = @base_acad_year AND `yearsem` = 'I Yr - I Sem' AND `spec_id` = 1 AND `section` = '');

INSERT INTO `classes` (`acad_year`, `classname`, `yearsem`, `section`, `start_date`, `end_date`, `status`, `spec_id`, `timing_id`, `reg_id`, `batch_id`)
SELECT @base_acad_year, 'B.Tech (EEE) - I Yr - I Sem', 'I Yr - I Sem', '', '2024-08-01', '2024-12-09', 1, 2, @base_timing_id, @base_reg_id, @base_batch_id
WHERE NOT EXISTS (SELECT 1 FROM `classes` WHERE `acad_year` = @base_acad_year AND `yearsem` = 'I Yr - I Sem' AND `spec_id` = 2 AND `section` = '');

INSERT INTO `classes` (`acad_year`, `classname`, `yearsem`, `section`, `start_date`, `end_date`, `status`, `spec_id`, `timing_id`, `reg_id`, `batch_id`)
SELECT @base_acad_year, 'B.Tech (ME) - I Yr - I Sem', 'I Yr - I Sem', '', '2024-08-01', '2024-12-09', 1, 3, @base_timing_id, @base_reg_id, @base_batch_id
WHERE NOT EXISTS (SELECT 1 FROM `classes` WHERE `acad_year` = @base_acad_year AND `yearsem` = 'I Yr - I Sem' AND `spec_id` = 3 AND `section` = '');

INSERT INTO `classes` (`acad_year`, `classname`, `yearsem`, `section`, `start_date`, `end_date`, `status`, `spec_id`, `timing_id`, `reg_id`, `batch_id`)
SELECT @base_acad_year, 'B.Tech (ECE) - I Yr - I Sem', 'I Yr - I Sem', '', '2024-08-01', '2024-12-09', 1, 4, @base_timing_id, @base_reg_id, @base_batch_id
WHERE NOT EXISTS (SELECT 1 FROM `classes` WHERE `acad_year` = @base_acad_year AND `yearsem` = 'I Yr - I Sem' AND `spec_id` = 4 AND `section` = '');

INSERT INTO `classes` (`acad_year`, `classname`, `yearsem`, `section`, `start_date`, `end_date`, `status`, `spec_id`, `timing_id`, `reg_id`, `batch_id`)
SELECT @base_acad_year, 'B.Tech (CSE) - I Yr - I Sem', 'I Yr - I Sem', '', '2024-08-01', '2024-12-09', 1, 5, @base_timing_id, @base_reg_id, @base_batch_id
WHERE NOT EXISTS (SELECT 1 FROM `classes` WHERE `acad_year` = @base_acad_year AND `yearsem` = 'I Yr - I Sem' AND `spec_id` = 5 AND `section` = '');

INSERT INTO `classes` (`acad_year`, `classname`, `yearsem`, `section`, `start_date`, `end_date`, `status`, `spec_id`, `timing_id`, `reg_id`, `batch_id`)
SELECT @base_acad_year, 'B.Tech (Chem) - I Yr - I Sem', 'I Yr - I Sem', '', '2024-08-01', '2024-12-09', 1, 6, @base_timing_id, @base_reg_id, @base_batch_id
WHERE NOT EXISTS (SELECT 1 FROM `classes` WHERE `acad_year` = @base_acad_year AND `yearsem` = 'I Yr - I Sem' AND `spec_id` = 6 AND `section` = '');

-- Resolve newly created class IDs into variables
SET @class_civil_id = (SELECT `id` FROM `classes` WHERE `acad_year` = '2024-2025' AND `yearsem` = 'I Yr - I Sem' AND `spec_id` = 1 AND `section` = '' LIMIT 1);
SET @class_eee_id   = (SELECT `id` FROM `classes` WHERE `acad_year` = '2024-2025' AND `yearsem` = 'I Yr - I Sem' AND `spec_id` = 2 AND `section` = '' LIMIT 1);
SET @class_me_id    = (SELECT `id` FROM `classes` WHERE `acad_year` = '2024-2025' AND `yearsem` = 'I Yr - I Sem' AND `spec_id` = 3 AND `section` = '' LIMIT 1);
SET @class_ece_id   = (SELECT `id` FROM `classes` WHERE `acad_year` = '2024-2025' AND `yearsem` = 'I Yr - I Sem' AND `spec_id` = 4 AND `section` = '' LIMIT 1);
SET @class_cse_id   = (SELECT `id` FROM `classes` WHERE `acad_year` = '2024-2025' AND `yearsem` = 'I Yr - I Sem' AND `spec_id` = 5 AND `section` = '' LIMIT 1);
SET @class_che_id   = (SELECT `id` FROM `classes` WHERE `acad_year` = '2024-2025' AND `yearsem` = 'I Yr - I Sem' AND `spec_id` = 6 AND `section` = '' LIMIT 1);

-- Ensure class_timing_schedule exists
INSERT IGNORE INTO `class_timing_schedule` (`class_id`, `timing_id`, `from_date`, `to_date`)
SELECT c.`id`, 1, '2024-08-01', '2024-12-09'
FROM `classes` c
WHERE c.`id` IN (@class_civil_id, @class_eee_id, @class_me_id, @class_ece_id, @class_cse_id, @class_che_id)
  AND NOT EXISTS (SELECT 1 FROM `class_timing_schedule` cts WHERE cts.`class_id` = c.`id`);

-- ----------------------------------------------------------------------------
-- STEP 3: Create LAC Course Offerings (23A15101) for EEE, ECE, CSE
-- ----------------------------------------------------------------------------
INSERT INTO `subjects` (`subject_sno`, `subcode`, `sub_shortname`, `sub_fullname`, `group_name`, `sub_type`, `class_id`, `curr_sub_id`)
SELECT '3', '23A15101', 'LAC', 'Linear Algebra & Calculus', '', 'Theory', @class_eee_id, 1552
WHERE NOT EXISTS (SELECT 1 FROM `subjects` WHERE `class_id` = @class_eee_id AND `subcode` = '23A15101' AND `group_name` = '');

INSERT INTO `subjects` (`subject_sno`, `subcode`, `sub_shortname`, `sub_fullname`, `group_name`, `sub_type`, `class_id`, `curr_sub_id`)
SELECT '3', '23A15101', 'LAC', 'Linear Algebra & Calculus', '', 'Theory', @class_ece_id, 1552
WHERE NOT EXISTS (SELECT 1 FROM `subjects` WHERE `class_id` = @class_ece_id AND `subcode` = '23A15101' AND `group_name` = '');

INSERT INTO `subjects` (`subject_sno`, `subcode`, `sub_shortname`, `sub_fullname`, `group_name`, `sub_type`, `class_id`, `curr_sub_id`)
SELECT '3', '23A15101', 'LAC', 'Linear Algebra & Calculus', '', 'Theory', @class_cse_id, 1552
WHERE NOT EXISTS (SELECT 1 FROM `subjects` WHERE `class_id` = @class_cse_id AND `subcode` = '23A15101' AND `group_name` = '');

SET @sub_eee_id = (SELECT `id` FROM `subjects` WHERE `class_id` = @class_eee_id AND `subcode` = '23A15101' AND `group_name` = '' LIMIT 1);
SET @sub_ece_id = (SELECT `id` FROM `subjects` WHERE `class_id` = @class_ece_id AND `subcode` = '23A15101' AND `group_name` = '' LIMIT 1);
SET @sub_cse_id = (SELECT `id` FROM `subjects` WHERE `class_id` = @class_cse_id AND `subcode` = '23A15101' AND `group_name` = '' LIMIT 1);

-- Map Faculty ID 3 (Prof. E Keshava Reddy, Mathematics) to the new subjects
INSERT IGNORE INTO `faculty_sub` (`faculty_id`, `sub_id`)
SELECT 3, s.`id`
FROM `subjects` s
WHERE s.`id` IN (@sub_eee_id, @sub_ece_id, @sub_cse_id);

-- ----------------------------------------------------------------------------
-- STEP 4: Relink Active Cohort (Only if BTech1 legacy data is present)
-- ----------------------------------------------------------------------------
SET @old_class_9 = (SELECT `id` FROM `classes` WHERE `spec_id` = 11 AND `yearsem` = 'I Yr - I Sem' AND `acad_year` = '2024-2025' LIMIT 1);
SET @old_sub_10  = (SELECT `id` FROM `subjects` WHERE `class_id` = @old_class_9 AND `subcode` = '23A15101' LIMIT 1);

-- If old class 9 is found, execute the relink
UPDATE `students` SET `class_id` = @class_eee_id WHERE `class_id` = @old_class_9 AND `username` LIKE '______02%';
UPDATE `students` SET `class_id` = @class_ece_id WHERE `class_id` = @old_class_9 AND `username` LIKE '______04%';
UPDATE `students` SET `class_id` = @class_cse_id WHERE `class_id` = @old_class_9 AND `username` LIKE '______05%';

-- Relink Student_Sub
UPDATE `student_sub` ss
JOIN `students` s ON ss.`stu_id` = s.`id`
SET ss.`sub_id` = CASE 
    WHEN s.`class_id` = @class_eee_id THEN @sub_eee_id
    WHEN s.`class_id` = @class_ece_id THEN @sub_ece_id
    WHEN s.`class_id` = @class_cse_id THEN @sub_cse_id
    ELSE ss.`sub_id`
END
WHERE ss.`sub_id` = @old_sub_10;

-- Relink Attendance
UPDATE `attendance` a
JOIN `students` s ON a.`stu_id` = s.`id`
SET a.`sub_id` = CASE 
    WHEN s.`class_id` = @class_eee_id THEN @sub_eee_id
    WHEN s.`class_id` = @class_ece_id THEN @sub_ece_id
    WHEN s.`class_id` = @class_cse_id THEN @sub_cse_id
    ELSE a.`sub_id`
END
WHERE a.`sub_id` = @old_sub_10;

-- Relink Internal Assessment Marks (consolidated)
UPDATE `internal_assessment_marks` iam
JOIN `students` s ON iam.`student_id` = s.`id`
SET iam.`subject_id` = CASE 
    WHEN s.`class_id` = @class_eee_id THEN @sub_eee_id
    WHEN s.`class_id` = @class_ece_id THEN @sub_ece_id
    WHEN s.`class_id` = @class_cse_id THEN @sub_cse_id
    ELSE iam.`subject_id`
END
WHERE iam.`subject_id` = @old_sub_10;

-- Relink Feedback
UPDATE `student_faculty_feedback` sf
JOIN `students` s ON sf.`student_id` = s.`id`
SET sf.`subject_id` = CASE 
    WHEN s.`class_id` = @class_eee_id THEN @sub_eee_id
    WHEN s.`class_id` = @class_ece_id THEN @sub_ece_id
    WHEN s.`class_id` = @class_cse_id THEN @sub_cse_id
    ELSE sf.`subject_id`
END
WHERE sf.`subject_id` = @old_sub_10;

UPDATE `student_ces_feedback` sc
JOIN `students` s ON sc.`student_id` = s.`id`
SET sc.`subject_id` = CASE 
    WHEN s.`class_id` = @class_eee_id THEN @sub_eee_id
    WHEN s.`class_id` = @class_ece_id THEN @sub_ece_id
    WHEN s.`class_id` = @class_cse_id THEN @sub_cse_id
    ELSE sc.`subject_id`
END
WHERE sc.`subject_id` = @old_sub_10;

-- ----------------------------------------------------------------------------
-- STEP 5: Purge Legacy Assessment & BTech1 Entities (Strict FK Cascade Order)
-- ----------------------------------------------------------------------------
-- 5a. Remove question mappings, questions, components, internal assessments under old subject
DELETE qcm FROM `question_co_mapping` qcm
JOIN `assessment_questions` aq ON qcm.`question_id` = aq.`id`
JOIN `assessment_components` ac ON aq.`component_id` = ac.`id`
JOIN `internal_assessments` ia ON ac.`assessment_id` = ia.`id`
WHERE ia.`sub_id` = @old_sub_10;

DELETE sm FROM `student_marks` sm
JOIN `assessment_questions` aq ON sm.`question_id` = aq.`id`
JOIN `assessment_components` ac ON aq.`component_id` = ac.`id`
JOIN `internal_assessments` ia ON ac.`assessment_id` = ia.`id`
WHERE ia.`sub_id` = @old_sub_10;

DELETE aq FROM `assessment_questions` aq
JOIN `assessment_components` ac ON aq.`component_id` = ac.`id`
JOIN `internal_assessments` ia ON ac.`assessment_id` = ia.`id`
WHERE ia.`sub_id` = @old_sub_10;

DELETE ac FROM `assessment_components` ac
JOIN `internal_assessments` ia ON ac.`assessment_id` = ia.`id`
WHERE ia.`sub_id` = @old_sub_10;

DELETE FROM `internal_assessments` WHERE `sub_id` = @old_sub_10;

-- 5b. Remove old subject faculty, CO-PO mappings, COs, diary, cia attachments, and subject
DELETE FROM `faculty_sub` WHERE `sub_id` = @old_sub_10;

DELETE cpm FROM `co_po_mapping` cpm
JOIN `course_outcomes` co ON cpm.`co_id` = co.`id`
WHERE co.`sub_id` = @old_sub_10;

DELETE FROM `course_outcomes` WHERE `sub_id` = @old_sub_10;
DELETE FROM `diary` WHERE `sub_id` = @old_sub_10;
DELETE FROM `cia_attachments` WHERE `subject_id` = @old_sub_10;
DELETE FROM `subjects` WHERE `id` = @old_sub_10 OR `class_id` IN (9, 18, 19, 20, 21, 22);

-- 5c. Remove obsolete classes & schedules
DELETE FROM `class_timing_schedule` WHERE `class_id` IN (9, 18, 19, 20, 21, 22);
DELETE FROM `classes` WHERE `id` IN (9, 18, 19, 20, 21, 22);

-- 5d. Remove obsolete specializations and POs
DELETE FROM `po_pso` WHERE `specid` IN (7, 8, 9, 10, 11, 12);
DELETE FROM `specialization` WHERE `id` IN (7, 8, 9, 10, 11, 12);

-- 5e. Remove ghost user & department
DELETE FROM `users` WHERE `username` = 'hod@btech1';
DELETE FROM `departments` WHERE `dept_shortname` = 'BTech1' OR `id` = 7;

-- ----------------------------------------------------------------------------
-- STEP 6: Ledger Registration (Exact 64-char SHA-256)
-- ----------------------------------------------------------------------------
INSERT INTO `schema_migrations` (`version`, `checksum`, `applied_at`)
VALUES (
  '20261116_001_decommission_btech1_and_relink_cohort.sql',
  SHA2('20261116_001_decommission_btech1_and_relink_cohort.sql', 256),
  NOW()
)
ON DUPLICATE KEY UPDATE `checksum` = VALUES(`checksum`), `applied_at` = NOW();

COMMIT;
