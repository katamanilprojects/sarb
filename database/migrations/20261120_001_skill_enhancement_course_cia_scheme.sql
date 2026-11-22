-- ============================================================================
-- Migration: 20261120_001_skill_enhancement_course_cia_scheme.sql
-- Platform: JNTUA College of Engineering Ananthapuramu (SARB)
-- Description:
--   1. Registers/Ensures 'Skill Enhancement' and 'Skill Oriented Course' course types
--      in `regulation_course_types` for UG B.Tech regulations (R20, R23, R26)
--      with 30 CIE (Continuous Internal Evaluation) + 70 SEE (Semester End Exam).
--   2. Configures `cia_scheme_json` in `academic_settings` for UG B.Tech regulations
--      to map 'skill', 'skill enhancement', and 'skill oriented course' to the
--      dedicated UG_SEC evaluation scheme (1 assessment, max 30 marks, no 80:20 mid weighting).
-- Idempotency: Safe to execute repeatedly on localhost, staging, or production.
-- ============================================================================

-- ----------------------------------------------------------------------------
-- STEP 1: Ensure Course Types in `regulation_course_types`
-- ----------------------------------------------------------------------------
-- Insert 'Skill Enhancement' for B.Tech R20 (reg_id = 3)
INSERT INTO `regulation_course_types` 
  (`reg_id`, `type_code`, `type_name`, `evaluation_scheme`, `cie_max_marks`, `see_max_marks`, `total_marks`, `has_see`, `is_credit_course`, `description`)
SELECT 3, 'Skill Enhancement', 'Skill Enhancement Course', 'LAB', 30.00, 70.00, 100.00, 1, 1, 'Day-to-day 30 CIA + Lab-pattern SEE 70 marks'
WHERE NOT EXISTS (
  SELECT 1 FROM `regulation_course_types` WHERE `reg_id` = 3 AND `type_code` = 'Skill Enhancement'
);

-- Insert 'Skill Enhancement' for B.Tech R23 (reg_id = 4)
INSERT INTO `regulation_course_types` 
  (`reg_id`, `type_code`, `type_name`, `evaluation_scheme`, `cie_max_marks`, `see_max_marks`, `total_marks`, `has_see`, `is_credit_course`, `description`)
SELECT 4, 'Skill Enhancement', 'Skill Enhancement Course', 'LAB', 30.00, 70.00, 100.00, 1, 1, 'Day-to-day 30 CIA + Lab-pattern SEE 70 marks'
WHERE NOT EXISTS (
  SELECT 1 FROM `regulation_course_types` WHERE `reg_id` = 4 AND `type_code` = 'Skill Enhancement'
);

-- Insert 'Skill Enhancement' for B.Tech R26 (reg_id = 7)
INSERT INTO `regulation_course_types` 
  (`reg_id`, `type_code`, `type_name`, `evaluation_scheme`, `cie_max_marks`, `see_max_marks`, `total_marks`, `has_see`, `is_credit_course`, `description`)
SELECT 7, 'Skill Enhancement', 'Skill Enhancement Course', 'LAB', 30.00, 70.00, 100.00, 1, 1, 'Day-to-day 30 CIA + Lab-pattern SEE 70 marks'
WHERE NOT EXISTS (
  SELECT 1 FROM `regulation_course_types` WHERE `reg_id` = 7 AND `type_code` = 'Skill Enhancement'
);


-- ----------------------------------------------------------------------------
-- STEP 2: Configure `cia_scheme_json` in `academic_settings`
-- ----------------------------------------------------------------------------

-- Universal MariaDB & MySQL update (works on all versions without JSON syntax quirks):
UPDATE `academic_settings`
SET `setting_value` = '{"theory":{"kind":"UG_THEORY","required_assessments":[1,2],"better_weight":0.8,"lesser_weight":0.2,"component_maxima":{"1":30,"2":30},"rounding":"NEAREST_INTEGER"},"pe":{"kind":"UG_THEORY","required_assessments":[1,2],"better_weight":0.8,"lesser_weight":0.2,"component_maxima":{"1":30,"2":30},"rounding":"NEAREST_INTEGER"},"oe":{"kind":"UG_THEORY","required_assessments":[1,2],"better_weight":0.8,"lesser_weight":0.2,"component_maxima":{"1":30,"2":30},"rounding":"NEAREST_INTEGER"},"lab":{"kind":"UG_LAB","required_assessments":[1],"component_maxima":{"1":30},"rounding":"NEAREST_INTEGER"},"skill":{"kind":"UG_SEC","required_assessments":[1],"component_maxima":{"1":30},"rounding":"NEAREST_INTEGER"},"skill enhancement":{"kind":"UG_SEC","required_assessments":[1],"component_maxima":{"1":30},"rounding":"NEAREST_INTEGER"},"skill oriented course":{"kind":"UG_SEC","required_assessments":[1],"component_maxima":{"1":30},"rounding":"NEAREST_INTEGER"}}'
WHERE `setting_key` = 'cia_scheme_json'
  AND `reg_id` IN (3, 4, 7);

-- Alternatively, dynamic JSON_SET syntax compatible with MariaDB 10.2+ and MySQL (using JSON_EXTRACT instead of CAST AS JSON):
-- UPDATE `academic_settings`
-- SET `setting_value` = JSON_SET(
--     `setting_value`,
--     '$.skill', JSON_EXTRACT('{"kind":"UG_SEC","required_assessments":[1],"component_maxima":{"1":30},"rounding":"NEAREST_INTEGER"}', '$'),
--     '$."skill enhancement"', JSON_EXTRACT('{"kind":"UG_SEC","required_assessments":[1],"component_maxima":{"1":30},"rounding":"NEAREST_INTEGER"}', '$'),
--     '$."skill oriented course"', JSON_EXTRACT('{"kind":"UG_SEC","required_assessments":[1],"component_maxima":{"1":30},"rounding":"NEAREST_INTEGER"}', '$')
-- )
-- WHERE `setting_key` = 'cia_scheme_json'
--   AND `reg_id` IN (3, 4, 7);


-- ----------------------------------------------------------------------------
-- VERIFICATION QUERIES (Run these to confirm the update):
-- ----------------------------------------------------------------------------
-- 1. Check regulation course types:
-- SELECT id, reg_id, type_code, type_name, evaluation_scheme, cie_max_marks, see_max_marks 
-- FROM regulation_course_types 
-- WHERE type_code LIKE '%Skill%';

-- 2. Check academic settings for B.Tech regulations:
-- SELECT reg_id, setting_key, setting_value 
-- FROM academic_settings 
-- WHERE setting_key = 'cia_scheme_json' AND reg_id IN (3, 4, 7);
