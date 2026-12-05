<?php
declare(strict_types=1);

/**
 * CLI Verification Data Exporter for classattendance.in (jntuacea_sarb)
 *
 * Read-only tool that exports all required structural, governance, curriculum,
 * OBE mapping, delivery, coverage-summary, and data-integrity check CSVs into
 * a timestamped folder under storage/verification_exports/.
 *
 * Usage (macOS MAMP / Windows XAMPP):
 *   php tools/export_verification_data.php
 *   php tools/export_verification_data.php --database=jntuacea_sarb
 *   php tools/export_verification_data.php --out=/custom/output/dir
 *
 * Strictly CLI-only and read-only. Excludes passwords, Aadhar/personal PII,
 * audit logs, temp tables, and AI job queues.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$workspace = dirname(__DIR__);
$clockFile = $workspace . '/jntuacea/core/Clock.php';
if (is_file($clockFile)) {
    require_once $clockFile;
    \College\Clock::configure();
} else {
    date_default_timezone_set('Asia/Kolkata');
}

$envFile = $workspace . '/.env.php';
if (!is_file($envFile)) {
    fwrite(STDERR, "ERROR: .env.php not found at {$envFile}\n");
    exit(1);
}
require_once $envFile;

$options = getopt('', ['database:', 'out:']);
$dbName = (string)($options['database'] ?? DB_NAME);

// Handle host:port format cleanly for both MAMP (localhost:8889) and XAMPP (localhost)
$host = DB_HOST;
$port = null;
if (str_contains($host, ':')) {
    [$hostPart, $portPart] = explode(':', $host, 2);
    if (is_numeric($portPart)) {
        $host = $hostPart;
        $port = (int)$portPart;
    }
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = $port !== null
    ? new mysqli($host, DB_USER, DB_PASS, $dbName, $port)
    : new mysqli($host, DB_USER, DB_PASS, $dbName);
$db->set_charset('utf8mb4');

$timestamp = date('Ymd_His');
$outDir = isset($options['out']) && trim((string)$options['out']) !== ''
    ? rtrim((string)$options['out'], '/\\')
    : $workspace . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'verification_exports' . DIRECTORY_SEPARATOR . 'export_' . $timestamp;

if (!is_dir($outDir) && !mkdir($outDir, 0750, true) && !is_dir($outDir)) {
    fwrite(STDERR, "ERROR: Unable to create output directory: {$outDir}\n");
    exit(1);
}

/**
 * Helper: write query result to CSV and return row count.
 */
function exportQueryToCsv(mysqli $db, string $sql, string $filePath): int
{
    $dir = dirname($filePath);
    if (!is_dir($dir)) {
        mkdir($dir, 0750, true);
    }

    $result = $db->query($sql, MYSQLI_USE_RESULT);
    $fp = fopen($filePath, 'wb');
    if ($fp === false) {
        $result->free();
        throw new RuntimeException("Cannot open file for writing: {$filePath}");
    }

    // Write UTF-8 BOM for clean Excel opening on Windows & macOS
    fwrite($fp, "\xEF\xBB\xBF");

    $fields = $result->fetch_fields();
    $headers = array_map(static fn($f) => $f->name, $fields);
    fputcsv($fp, $headers);

    $count = 0;
    while ($row = $result->fetch_row()) {
        $clean = array_map(static fn($v) => $v === null ? '' : (string)$v, $row);
        fputcsv($fp, $clean);
        $count++;
    }

    fclose($fp);
    $result->free();
    return $count;
}

/**
 * Fetch list of existing tables in the target database so missing optional tables never crash the export.
 */
$existingTables = [];
$tRes = $db->query("SHOW TABLES");
while ($tRow = $tRes->fetch_row()) {
    $existingTables[$tRow[0]] = true;
}
$tRes->free();

/**
 * Required master, blueprint, OBE, and delivery tables grouped by pillar.
 */
$tableGroups = [
    '01_org_governance' => [
        'academic_years'               => 'SELECT * FROM `academic_years` ORDER BY id',
        'buildings'                    => 'SELECT * FROM `buildings` ORDER BY id',
        'halls'                        => 'SELECT * FROM `halls` ORDER BY building_id, id',
        'departments'                  => 'SELECT * FROM `departments` ORDER BY id',
        'programs'                     => 'SELECT * FROM `programs` ORDER BY id',
        'specialization'               => 'SELECT * FROM `specialization` ORDER BY prog_id, dept_id, id',
        'regulations'                  => 'SELECT * FROM `regulations` ORDER BY prog_id, id',
        'regulation_course_categories' => 'SELECT * FROM `regulation_course_categories` ORDER BY reg_id, id',
        'regulation_course_types'      => 'SELECT * FROM `regulation_course_types` ORDER BY reg_id, id',
        'academic_settings'            => 'SELECT * FROM `academic_settings` ORDER BY reg_id, category, setting_key',
        'attendance_rules'             => 'SELECT * FROM `attendance_rules` ORDER BY reg_id, id',
        'attainment_policies'          => 'SELECT * FROM `attainment_policies` ORDER BY regulation_id, subject_type',
        'blooms_levels'                => 'SELECT * FROM `blooms_levels` ORDER BY id',
        'class_timings'                => 'SELECT * FROM `class_timings` ORDER BY timing_id, id',
        'system_feature_modules'       => 'SELECT * FROM `system_feature_modules` ORDER BY sort_order, id',
        'role_module_permissions'      => 'SELECT * FROM `role_module_permissions` ORDER BY role, module_key, action',
    ],
    '02_batches_and_obe_master' => [
        'student_batches'        => 'SELECT * FROM `student_batches` ORDER BY admission_year DESC, program_id, spec_id, id',
        'student_batch_sections' => 'SELECT * FROM `student_batch_sections` ORDER BY batch_id, section',
        'vision_mission'         => 'SELECT * FROM `vision_mission` ORDER BY dept_id, effective_from_year',
        'peos'                   => 'SELECT * FROM `peos` ORDER BY dept_id, program_id, spec_id, batch_id, sort_order, id',
        'batch_peo_targets'      => 'SELECT * FROM `batch_peo_targets` ORDER BY batch_id, peo_id',
        'po_pso'                 => 'SELECT * FROM `po_pso` ORDER BY specid, reg_id, batch_id, po_pso, orderid, id',
        'peo_mission_mapping'    => 'SELECT * FROM `peo_mission_mapping` ORDER BY peo_id, mission_key',
        'po_peo_mapping'         => 'SELECT * FROM `po_peo_mapping` ORDER BY po_pso_id, peo_id',
    ],
    '03_curriculum_master' => [
        'curriculum_subjects'        => 'SELECT * FROM `curriculum_subjects` ORDER BY reg_id, spec_id, yearsem, subject_sno, id',
        'curriculum_course_outcomes' => 'SELECT * FROM `curriculum_course_outcomes` ORDER BY curr_sub_id, co_number',
        'curriculum_co_po_mapping'   => 'SELECT * FROM `curriculum_co_po_mapping` ORDER BY curr_co_id, po_id',
    ],
    '04_delivery_and_mappings' => [
        'classes'               => 'SELECT * FROM `classes` ORDER BY acad_year DESC, spec_id, yearsem, section, id',
        'class_timing_schedule' => 'SELECT * FROM `class_timing_schedule` ORDER BY class_id, from_date',
        'subjects'              => 'SELECT * FROM `subjects` ORDER BY class_id, subject_sno, id',
        'faculties'             => 'SELECT id, username, designation, facultyid, dept_id, sort_order, status, updatedat FROM `faculties` ORDER BY dept_id, sort_order, id',
        'faculty_sub'           => 'SELECT * FROM `faculty_sub` ORDER BY sub_id, faculty_id',
        'class_timetables'      => 'SELECT * FROM `class_timetables` ORDER BY class_id, weekday, Hour',
        'course_outcomes'       => 'SELECT * FROM `course_outcomes` ORDER BY sub_id, co_number',
        'co_po_mapping'         => 'SELECT * FROM `co_po_mapping` ORDER BY co_id, po_id',
        'lesson_plans'          => 'SELECT * FROM `lesson_plans` ORDER BY sub_id, unit_number, lecture_number',
        'exam_notifications'    => 'SELECT * FROM `exam_notifications` ORDER BY academic_year DESC, id DESC',
    ],
];

/**
 * Aggregated coverage summaries for high-volume / PII-containing tables.
 */
$coverageSummaries = [
    'summary_students_by_class' => "
        SELECT
            c.id AS class_id,
            c.acad_year,
            c.classname,
            c.yearsem,
            c.section,
            c.batch_id,
            sb.batch_name,
            d.dept_shortname,
            sp.spec_shortname,
            r.regulation,
            COUNT(st.id) AS total_students,
            SUM(CASE WHEN st.status = 1 THEN 1 ELSE 0 END) AS active_students,
            SUM(CASE WHEN st.date_of_joining IS NULL THEN 1 ELSE 0 END) AS missing_doj,
            SUM(CASE WHEN st.date_of_ending IS NULL THEN 1 ELSE 0 END) AS missing_doe,
            COUNT(sp2.id) AS profiles_present
        FROM classes c
        LEFT JOIN student_batches sb ON sb.id = c.batch_id
        LEFT JOIN specialization sp ON sp.id = c.spec_id
        LEFT JOIN departments d ON d.id = sp.dept_id
        LEFT JOIN regulations r ON r.id = c.reg_id
        LEFT JOIN students st ON st.class_id = c.id
        LEFT JOIN student_profiles sp2 ON sp2.roll_no = st.username
        GROUP BY c.id
        ORDER BY c.acad_year DESC, d.dept_shortname, c.yearsem, c.id
    ",
    'summary_subject_delivery_coverage' => "
        SELECT
            s.id AS subject_id,
            c.acad_year,
            c.batch_id,
            sb.batch_name,
            d.dept_shortname,
            sp.spec_shortname,
            r.regulation,
            c.yearsem,
            c.classname,
            s.subcode,
            s.sub_fullname,
            s.sub_type,
            s.group_name,
            s.curr_sub_id,
            (SELECT COUNT(*) FROM faculty_sub fs WHERE fs.sub_id = s.id) AS faculty_count,
            (SELECT COUNT(*) FROM student_sub ss WHERE ss.sub_id = s.id) AS enrolled_students,
            (SELECT COUNT(*) FROM course_outcomes co WHERE co.sub_id = s.id) AS co_count,
            (SELECT COUNT(*) FROM co_po_mapping cpm JOIN course_outcomes co2 ON co2.id = cpm.co_id WHERE co2.sub_id = s.id) AS co_po_links,
            (SELECT COUNT(*) FROM lesson_plans lp WHERE lp.sub_id = s.id) AS lesson_plan_rows,
            (SELECT COUNT(*) FROM diary dy WHERE dy.sub_id = s.id) AS diary_hours,
            (SELECT COUNT(*) FROM attendance at WHERE at.sub_id = s.id) AS attendance_rows,
            (SELECT COUNT(*) FROM internal_assessments ia WHERE ia.sub_id = s.id) AS internal_assessment_sets,
            (SELECT COUNT(*) FROM assessment_questions aq JOIN assessment_components ac ON ac.id = aq.component_id JOIN internal_assessments ia2 ON ia2.id = ac.assessment_id WHERE ia2.sub_id = s.id) AS assessment_questions_count,
            (SELECT COUNT(*) FROM student_marks sm JOIN assessment_questions aq2 ON aq2.id = sm.question_id JOIN assessment_components ac2 ON ac2.id = aq2.component_id JOIN internal_assessments ia3 ON ia3.id = ac2.assessment_id WHERE ia3.sub_id = s.id) AS question_marks_rows,
            (SELECT COUNT(*) FROM external_assessment_marks eam WHERE eam.subject_id = s.id AND eam.is_current = 1) AS see_marks_rows,
            (SELECT COUNT(*) FROM exam_results er WHERE er.subject_id = s.id) AS exam_result_rows,
            (SELECT COUNT(DISTINCT scf.student_id) FROM student_co_feedback scf WHERE scf.subject_id = s.id) AS co_feedback_students,
            (SELECT COUNT(*) FROM student_ces_feedback ces WHERE ces.subject_id = s.id) AS ces_feedback_rows,
            (SELECT COUNT(*) FROM student_faculty_feedback sff WHERE sff.subject_id = s.id) AS faculty_feedback_rows,
            (SELECT COUNT(*) FROM course_completion_audits cca WHERE cca.sub_id = s.id) AS completion_audit_rows,
            (SELECT COUNT(*) FROM course_cqi_actions cqi WHERE cqi.sub_id = s.id) AS cqi_action_rows
        FROM subjects s
        JOIN classes c ON c.id = s.class_id
        LEFT JOIN student_batches sb ON sb.id = c.batch_id
        LEFT JOIN specialization sp ON sp.id = c.spec_id
        LEFT JOIN departments d ON d.id = sp.dept_id
        LEFT JOIN regulations r ON r.id = c.reg_id
        ORDER BY c.acad_year DESC, d.dept_shortname, c.yearsem, s.subcode, s.id
    ",
    'summary_exam_results_by_notification' => "
        SELECT
            en.id AS notification_id,
            en.notification_code,
            en.academic_year,
            p.prog_shortname,
            r.regulation,
            en.yearsem,
            en.exam_type,
            en.workflow_status,
            COUNT(er.id) AS total_rows,
            COUNT(DISTINCT er.htno) AS distinct_students,
            SUM(CASE WHEN er.student_id IS NULL THEN 1 ELSE 0 END) AS unlinked_student_rows,
            SUM(CASE WHEN er.subject_id IS NULL THEN 1 ELSE 0 END) AS unlinked_subject_rows,
            SUM(CASE WHEN er.result_status = 'PASS' THEN 1 ELSE 0 END) AS pass_rows,
            SUM(CASE WHEN er.result_status = 'FAIL' THEN 1 ELSE 0 END) AS fail_rows
        FROM exam_notifications en
        LEFT JOIN programs p ON p.id = en.program_id
        LEFT JOIN regulations r ON r.id = en.regulation_id
        LEFT JOIN exam_results er ON er.notification_id = en.id
        GROUP BY en.id
        ORDER BY en.academic_year DESC, en.id DESC
    ",
    'summary_batch_obe_readiness' => "
        SELECT
            sb.id AS batch_id,
            sb.batch_name,
            sb.admission_year,
            sb.graduation_year,
            sb.is_active,
            p.prog_shortname,
            d.dept_shortname,
            sp.spec_shortname,
            r.regulation,
            (SELECT COUNT(*) FROM student_batch_sections sbs WHERE sbs.batch_id = sb.id AND sbs.is_active = 1) AS active_sections,
            (SELECT COUNT(*) FROM classes c WHERE c.batch_id = sb.id) AS linked_classes,
            (SELECT COUNT(*) FROM subjects s JOIN classes c2 ON c2.id = s.class_id WHERE c2.batch_id = sb.id) AS total_subjects,
            (SELECT COUNT(*) FROM subjects s2 JOIN classes c3 ON c3.id = s2.class_id WHERE c3.batch_id = sb.id AND s2.curr_sub_id IS NOT NULL) AS subjects_with_curr_link,
            (SELECT COUNT(*) FROM vision_mission vm WHERE vm.dept_id = sp.dept_id AND vm.is_active = 1 AND vm.effective_from_year <= sb.admission_year) AS matching_vision_mission,
            (SELECT COUNT(*) FROM peos pe WHERE pe.dept_id = sp.dept_id AND pe.is_active = 1 AND (pe.batch_id = sb.id OR (pe.batch_id IS NULL AND (pe.spec_id = sb.spec_id OR pe.spec_id IS NULL)))) AS matching_peos,
            (SELECT COUNT(*) FROM po_pso po WHERE po.batch_id = sb.id OR (po.batch_id IS NULL AND po.specid = sb.spec_id AND po.reg_id = sb.regulation_id)) AS matching_po_pso,
            (SELECT COUNT(*) FROM peo_mission_mapping pmm JOIN peos pe2 ON pe2.id = pmm.peo_id WHERE pe2.dept_id = sp.dept_id AND pmm.correlation_level > 0) AS peo_mission_links,
            (SELECT COUNT(*) FROM po_peo_mapping ppm JOIN po_pso po2 ON po2.id = ppm.po_pso_id WHERE po2.specid = sb.spec_id AND ppm.correlation_level > 0) AS po_peo_links
        FROM student_batches sb
        LEFT JOIN programs p ON p.id = sb.program_id
        LEFT JOIN specialization sp ON sp.id = sb.spec_id
        LEFT JOIN departments d ON d.id = sp.dept_id
        LEFT JOIN regulations r ON r.id = sb.regulation_id
        ORDER BY sb.admission_year DESC, d.dept_shortname, sp.spec_shortname
    ",
];

/**
 * Automated integrity & missing/incorrect data checks.
 */
$integrityChecks = [
    'check_classes_missing_batch' => "
        SELECT c.id, c.acad_year, c.classname, c.yearsem, c.section, c.spec_id, sp.spec_shortname, c.reg_id, r.regulation, c.status
        FROM classes c
        LEFT JOIN specialization sp ON sp.id = c.spec_id
        LEFT JOIN regulations r ON r.id = c.reg_id
        WHERE c.batch_id IS NULL
        ORDER BY c.acad_year DESC, c.id
    ",
    'check_classes_batch_mismatch' => "
        SELECT c.id AS class_id, c.acad_year, c.classname, c.spec_id AS class_spec_id, sb.spec_id AS batch_spec_id,
               c.reg_id AS class_reg_id, sb.regulation_id AS batch_reg_id, c.batch_id, sb.batch_name
        FROM classes c
        JOIN student_batches sb ON sb.id = c.batch_id
        WHERE c.spec_id <> sb.spec_id OR c.reg_id <> sb.regulation_id
        ORDER BY c.id
    ",
    'check_subjects_missing_curr_sub' => "
        SELECT s.id AS subject_id, c.acad_year, c.batch_id, c.classname, c.yearsem, r.regulation, sp.spec_shortname,
               s.subcode, s.sub_fullname, s.sub_type, s.group_name,
               (SELECT GROUP_CONCAT(cs.id ORDER BY cs.id)
                FROM curriculum_subjects cs
                WHERE cs.reg_id = c.reg_id AND cs.spec_id = c.spec_id AND cs.yearsem = c.yearsem AND cs.subcode = s.subcode) AS candidate_curr_sub_ids
        FROM subjects s
        JOIN classes c ON c.id = s.class_id
        LEFT JOIN specialization sp ON sp.id = c.spec_id
        LEFT JOIN regulations r ON r.id = c.reg_id
        WHERE s.curr_sub_id IS NULL
        ORDER BY c.acad_year DESC, c.id, s.id
    ",
    'check_subjects_curr_mismatch' => "
        SELECT s.id AS subject_id, c.acad_year, c.classname, s.subcode AS subj_code, cs.subcode AS curr_code,
               c.reg_id AS class_reg_id, cs.reg_id AS curr_reg_id,
               c.spec_id AS class_spec_id, cs.spec_id AS curr_spec_id,
               s.curr_sub_id
        FROM subjects s
        JOIN classes c ON c.id = s.class_id
        JOIN curriculum_subjects cs ON cs.id = s.curr_sub_id
        WHERE s.subcode <> cs.subcode OR c.reg_id <> cs.reg_id OR c.spec_id <> cs.spec_id
        ORDER BY s.id
    ",
    'check_subjects_without_faculty' => "
        SELECT s.id AS subject_id, c.acad_year, c.classname, c.yearsem, s.subcode, s.sub_fullname, s.group_name
        FROM subjects s
        JOIN classes c ON c.id = s.class_id
        LEFT JOIN faculty_sub fs ON fs.sub_id = s.id
        WHERE fs.id IS NULL
        ORDER BY c.acad_year DESC, c.id, s.id
    ",
    'check_subjects_without_cos' => "
        SELECT s.id AS subject_id, c.acad_year, c.batch_id, c.classname, c.yearsem, s.subcode, s.sub_fullname, s.curr_sub_id
        FROM subjects s
        JOIN classes c ON c.id = s.class_id
        LEFT JOIN course_outcomes co ON co.sub_id = s.id
        WHERE co.id IS NULL
        ORDER BY c.acad_year DESC, c.id, s.id
    ",
    'check_cos_without_po_mapping' => "
        SELECT co.id AS co_id, co.sub_id, c.acad_year, c.classname, s.subcode, co.co_number, co.bloom_level
        FROM course_outcomes co
        JOIN subjects s ON s.id = co.sub_id
        JOIN classes c ON c.id = s.class_id
        LEFT JOIN co_po_mapping cpm ON cpm.co_id = co.id
        WHERE cpm.id IS NULL
        ORDER BY c.acad_year DESC, s.id, co.co_number
    ",
    'check_curriculum_subjects_without_cos' => "
        SELECT cs.id AS curr_sub_id, r.regulation, sp.spec_shortname, cs.yearsem, cs.subcode, cs.sub_fullname, cs.sub_type, cs.credits
        FROM curriculum_subjects cs
        LEFT JOIN regulations r ON r.id = cs.reg_id
        LEFT JOIN specialization sp ON sp.id = cs.spec_id
        LEFT JOIN curriculum_course_outcomes cco ON cco.curr_sub_id = cs.id
        WHERE cs.status = 1 AND cco.id IS NULL
        ORDER BY r.regulation, sp.spec_shortname, cs.yearsem, cs.subject_sno
    ",
    'check_po_pso_missing_reg_or_spec' => "
        SELECT id, acad_year, regulation, reg_id, specid, batch_id, po_pso, code, target_score, effective_from_year
        FROM po_pso
        WHERE reg_id IS NULL OR specid IS NULL OR code IS NULL OR TRIM(code) = ''
        ORDER BY id
    ",
    'check_exam_results_unlinked' => "
        SELECT er.id, er.notification_id, en.notification_code, en.academic_year, er.htno, er.student_id,
               er.subject_code, er.subject_name, er.subject_id, er.result_status
        FROM exam_results er
        JOIN exam_notifications en ON en.id = er.notification_id
        WHERE er.student_id IS NULL OR er.subject_id IS NULL
        ORDER BY en.academic_year DESC, er.notification_id, er.id
    ",
    'check_questions_without_co_mapping' => "
        SELECT aq.id AS question_id, ia.sub_id, c.acad_year, c.classname, s.subcode,
               ia.assessment_number, ac.component_type, aq.question_label, aq.marks
        FROM assessment_questions aq
        JOIN assessment_components ac ON ac.id = aq.component_id
        JOIN internal_assessments ia ON ia.id = ac.assessment_id
        JOIN subjects s ON s.id = ia.sub_id
        JOIN classes c ON c.id = s.class_id
        LEFT JOIN question_co_mapping qcm ON qcm.question_id = aq.id
        WHERE qcm.id IS NULL
        ORDER BY c.acad_year DESC, ia.sub_id, aq.id
    ",
    'check_attendance_outside_class_dates' => "
        SELECT s.id AS subject_id, c.id AS class_id, c.acad_year, c.classname, s.subcode,
               c.start_date, c.end_date, MIN(a.date) AS min_att_date, MAX(a.date) AS max_att_date, COUNT(*) AS out_of_range_rows
        FROM attendance a
        JOIN subjects s ON s.id = a.sub_id
        JOIN classes c ON c.id = s.class_id
        WHERE a.date < c.start_date OR a.date > c.end_date
        GROUP BY s.id, c.id
        ORDER BY c.acad_year DESC, out_of_range_rows DESC
    ",
];

$manifest = [
    'generated_at' => date(DATE_ATOM),
    'database'     => $dbName,
    'output_dir'   => $outDir,
    'tables'       => [],
    'summaries'    => [],
    'checks'       => [],
    'skipped'      => [],
];

$db->query('SET TRANSACTION READ ONLY');
$db->begin_transaction();

try {
    // 1. Export required tables by pillar
    foreach ($tableGroups as $groupDir => $tables) {
        foreach ($tables as $tableName => $sql) {
            if (!isset($existingTables[$tableName])) {
                $manifest['skipped'][] = "{$groupDir}/{$tableName} (table not found)";
                continue;
            }
            $relPath = $groupDir . DIRECTORY_SEPARATOR . $tableName . '.csv';
            $rows = exportQueryToCsv($db, $sql, $outDir . DIRECTORY_SEPARATOR . $relPath);
            $manifest['tables'][$tableName] = ['file' => str_replace('\\', '/', $relPath), 'rows' => $rows];
        }
    }

    // 2. Export aggregated coverage summaries
    foreach ($coverageSummaries as $name => $sql) {
        $relPath = '05_coverage_summaries' . DIRECTORY_SEPARATOR . $name . '.csv';
        try {
            $rows = exportQueryToCsv($db, $sql, $outDir . DIRECTORY_SEPARATOR . $relPath);
            $manifest['summaries'][$name] = ['file' => str_replace('\\', '/', $relPath), 'rows' => $rows];
        } catch (Throwable $e) {
            $manifest['skipped'][] = "05_coverage_summaries/{$name} (error: {$e->getMessage()})";
        }
    }

    // 3. Export automated integrity checks
    foreach ($integrityChecks as $name => $sql) {
        $relPath = '06_integrity_checks' . DIRECTORY_SEPARATOR . $name . '.csv';
        try {
            $rows = exportQueryToCsv($db, $sql, $outDir . DIRECTORY_SEPARATOR . $relPath);
            $manifest['checks'][$name] = ['file' => str_replace('\\', '/', $relPath), 'rows' => $rows];
        } catch (Throwable $e) {
            $manifest['skipped'][] = "06_integrity_checks/{$name} (error: {$e->getMessage()})";
        }
    }
} finally {
    $db->rollback();
    $db->close();
}

// Write JSON manifest
file_put_contents(
    $outDir . DIRECTORY_SEPARATOR . '00_manifest.json',
    json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL
);

// Write readable Markdown verification report
$md = [];
$md[] = "# Live Database Verification Export";
$md[] = "";
$md[] = "- **Generated:** " . $manifest['generated_at'];
$md[] = "- **Database:** `{$dbName}`";
$md[] = "- **Output Folder:** `{$outDir}`";
$md[] = "";
$md[] = "## 1. Automated Integrity Checks (Non-Zero = Needs Review)";
$md[] = "";
$md[] = "| Check | Issue Rows | CSV File |";
$md[] = "| :--- | ---: | :--- |";
foreach ($manifest['checks'] as $name => $info) {
    $flag = $info['rows'] > 0 ? "**{$info['rows']}**" : "0";
    $md[] = "| `{$name}` | {$flag} | `{$info['file']}` |";
}
$md[] = "";
$md[] = "## 2. Aggregated Coverage Summaries";
$md[] = "";
$md[] = "| Summary | Rows | CSV File |";
$md[] = "| :--- | ---: | :--- |";
foreach ($manifest['summaries'] as $name => $info) {
    $md[] = "| `{$name}` | {$info['rows']} | `{$info['file']}` |";
}
$md[] = "";
$md[] = "## 3. Exported Core Tables (" . count($manifest['tables']) . " Tables)";
$md[] = "";
$md[] = "| Table | Rows | CSV File |";
$md[] = "| :--- | ---: | :--- |";
foreach ($manifest['tables'] as $name => $info) {
    $md[] = "| `{$name}` | {$info['rows']} | `{$info['file']}` |";
}
if (!empty($manifest['skipped'])) {
    $md[] = "";
    $md[] = "## 4. Skipped / Errors";
    $md[] = "";
    foreach ($manifest['skipped'] as $s) {
        $md[] = "- {$s}";
    }
}
$md[] = "";
$md[] = "## Excluded Tables (By Design)";
$md[] = "- **Credentials & Sensitive PII:** `users`, `student_profiles`, `student_documents`, `student_custodial_records`, `student_certificate_requests`";
$md[] = "- **Logs, Snapshots, Temp & AI Queues:** `audit_logs`, `academic_settings_audit`, `academic_record_snapshots`, `academic_policy_versions`, `workflow_review_history`, `report_snapshots`, `student_risk_snapshots`, `schema_migrations`, `certificate_sequences`, `attendance_delete_requests`, `temp_*`, `ai_*`, `attainment_import_batches`, `subject_attainment_overrides`, `lab_rubric_*`, `subject_questionnaire_questions`, `student_questionnaire_responses`";

file_put_contents($outDir . DIRECTORY_SEPARATOR . '00_verification_report.md', implode(PHP_EOL, $md) . PHP_EOL);

echo "Verification export completed: {$outDir}\n";
echo "  Core tables exported : " . count($manifest['tables']) . "\n";
echo "  Coverage summaries   : " . count($manifest['summaries']) . "\n";
echo "  Integrity checks     : " . count($manifest['checks']) . "\n";
echo "  Report               : {$outDir}" . DIRECTORY_SEPARATOR . "00_verification_report.md\n";
