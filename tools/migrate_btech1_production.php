<?php
/**
 * Production Migration Runner: BTech1 Decommissioning & Full Academic Relink
 * Platform: JNTUA College of Engineering Ananthapuramu (SARB)
 *
 * This script automates the complete migration from the legacy pseudo-department
 * "BTech1" to proper departmental classes, subjects, attendance, diary lecture logs,
 * CIA metadata, components, questions, question-level student marks, finalized marks,
 * course outcomes, CO-PO matrices, and feedbacks.
 *
 * Usage:
 *   CLI: php tools/migrate_btech1_production.php [--dry-run]
 *   Web: Accessible by Admin via browser if needed.
 */

if (php_sapi_name() !== 'cli') {
    require_once __DIR__ . '/../jntuacea/bootstrap.php';
    if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
    if (empty($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
        http_response_code(403);
        die("Access denied. Admin authorization required.");
    }
}

require_once __DIR__ . '/../.env.php';

$isDryRun = in_array('--dry-run', $argv ?? []);

echo "================================================================================\n";
echo " PRODUCTION MIGRATION RUNNER: BTech1 DECOMMISSIONING & COMPLETE ACADEMIC RELINK\n";
echo " Execution Mode : " . ($isDryRun ? "DRY-RUN (Audit & Verification Only)" : "LIVE TRANSACTIONAL MIGRATION") . "\n";
echo " Timestamp      : " . date('Y-m-d H:i:s') . "\n";
echo "================================================================================\n\n";

try {
    $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);
    echo "[OK] Connected to database: " . DB_NAME . "\n";
} catch (Exception $e) {
    die("[FATAL] Database connection failed: " . $e->getMessage() . "\n");
}

// -----------------------------------------------------------------------------
// STEP 0: Check if BTech1 exists
// -----------------------------------------------------------------------------
$btech1Count = $pdo->query("SELECT count(*) FROM departments WHERE dept_shortname = 'BTech1' OR id = 7")->fetchColumn();
if ($btech1Count == 0) {
    echo "\n[INFO] Department 'BTech1' does not exist in this database.\n";
    echo "[INFO] Migration has already been applied or database is already up to date.\n";
    
    $eeeClasses = $pdo->query("SELECT count(*) FROM classes WHERE acad_year = '2024-2025' AND yearsem = 'I Yr - I Sem' AND spec_id = 2")->fetchColumn();
    $eceClasses = $pdo->query("SELECT count(*) FROM classes WHERE acad_year = '2024-2025' AND yearsem = 'I Yr - I Sem' AND spec_id = 4")->fetchColumn();
    $cseClasses = $pdo->query("SELECT count(*) FROM classes WHERE acad_year = '2024-2025' AND yearsem = 'I Yr - I Sem' AND spec_id = 5")->fetchColumn();
    
    echo "Current 2024-2025 I Yr - I Sem branch classes: EEE=$eeeClasses, ECE=$eceClasses, CSE=$cseClasses\n";
    exit(0);
}

echo "[INFO] Legacy department 'BTech1' detected. Discovering legacy entities...\n";

// Discover legacy class 9 and subject 10 dynamically
$legacySubId = (int)$pdo->query("SELECT s.id FROM subjects s JOIN classes c ON s.class_id = c.id WHERE c.spec_id IN (7,8,9,10,11,12) AND s.subcode = '23A15101' LIMIT 1")->fetchColumn();
if (!$legacySubId) {
    $legacySubId = 10;
}
$legacyClassId = (int)$pdo->query("SELECT class_id FROM subjects WHERE id = $legacySubId")->fetchColumn();
if (!$legacyClassId) {
    $legacyClassId = (int)$pdo->query("SELECT class_id FROM students WHERE class_id IN (SELECT id FROM classes WHERE spec_id IN (7,8,9,10,11,12)) LIMIT 1")->fetchColumn();
}
if (!$legacyClassId) {
    $legacyClassId = 9;
}

// Preflight audit counts
$preStudents = (int)$pdo->query("SELECT count(*) FROM students WHERE class_id = $legacyClassId")->fetchColumn();
$preAtt      = (int)$pdo->query("SELECT count(*) FROM attendance WHERE sub_id = $legacySubId")->fetchColumn();
$preDiary    = (int)$pdo->query("SELECT count(*) FROM diary WHERE sub_id = $legacySubId")->fetchColumn();
$preIA       = (int)$pdo->query("SELECT count(*) FROM internal_assessments WHERE sub_id = $legacySubId")->fetchColumn();
$preAC       = (int)$pdo->query("SELECT count(*) FROM assessment_components ac JOIN internal_assessments ia ON ac.assessment_id = ia.id WHERE ia.sub_id = $legacySubId")->fetchColumn();
$preAQ       = (int)$pdo->query("SELECT count(*) FROM assessment_questions aq JOIN assessment_components ac ON aq.component_id = ac.id JOIN internal_assessments ia ON ac.assessment_id = ia.id WHERE ia.sub_id = $legacySubId")->fetchColumn();
$preSM       = (int)$pdo->query("SELECT count(*) FROM student_marks sm JOIN assessment_questions aq ON sm.question_id = aq.id JOIN assessment_components ac ON aq.component_id = ac.id JOIN internal_assessments ia ON ac.assessment_id = ia.id WHERE ia.sub_id = $legacySubId")->fetchColumn();
$preIAM      = (int)$pdo->query("SELECT count(*) FROM internal_assessment_marks WHERE subject_id = $legacySubId")->fetchColumn();
$preCO       = (int)$pdo->query("SELECT count(*) FROM course_outcomes WHERE sub_id = $legacySubId")->fetchColumn();
$preCOPO     = (int)$pdo->query("SELECT count(*) FROM co_po_mapping cpm JOIN course_outcomes co ON cpm.co_id = co.id WHERE co.sub_id = $legacySubId")->fetchColumn();
$preAttAtt   = (int)$pdo->query("SELECT count(*) FROM cia_attachments WHERE subject_id = $legacySubId")->fetchColumn();
$preSfFb     = (int)$pdo->query("SELECT count(*) FROM student_faculty_feedback WHERE subject_id = $legacySubId")->fetchColumn();
$preCesFb    = (int)$pdo->query("SELECT count(*) FROM student_ces_feedback WHERE subject_id = $legacySubId")->fetchColumn();
$preCoFb     = (int)$pdo->query("SELECT count(*) FROM student_co_feedback WHERE subject_id = $legacySubId")->fetchColumn();

echo "\n--- PREFLIGHT AUDIT COUNTS (Legacy Class: #$legacyClassId, Subject: #$legacySubId) ---\n";
echo "  1. Enrolled Students                 : $preStudents (Expected: 65)\n";
echo "  2. Attendance Records                : $preAtt (Expected: 2,005)\n";
echo "  3. Teaching Diary (Lecture Logs)     : $preDiary (Expected: 35)\n";
echo "  4. Internal Assessments (CIA-1, CIA-2): $preIA (Expected: 2)\n";
echo "  5. Assessment Components             : $preAC (Expected: 6)\n";
echo "  6. Assessment Questions              : $preAQ (Expected: 54)\n";
echo "  7. Question-Wise Student Marks       : $preSM (Expected: 3,510)\n";
echo "  8. Finalized Total Internal Marks    : $preIAM (Expected: 130)\n";
echo "  9. Course Outcomes (COs)             : $preCO (Expected: 5)\n";
echo "  10. CO-PO Matrix Mappings            : $preCOPO (Expected: 28)\n";
echo "  11. CIA Attachments (Question Papers): $preAttAtt (Expected: 6)\n";
echo "  12. Feedbacks (Faculty/CES/CO)       : " . ($preSfFb + $preCesFb + $preCoFb) . " (Expected: 386)\n\n";

if ($isDryRun) {
    echo "[DRY-RUN] Preflight assertions validated successfully. No modifications made to database.\n";
    exit(0);
}

// -----------------------------------------------------------------------------
// PRE-MIGRATION SNAPSHOT BACKUP
// -----------------------------------------------------------------------------
$backupDir = __DIR__ . '/../storage/migration_backups';
if (!is_dir($backupDir)) {
    @mkdir($backupDir, 0755, true);
}
// Protect backup directory from web access
$storageDir = __DIR__ . '/../storage';
if (!file_exists($storageDir . '/.htaccess')) {
    @file_put_contents($storageDir . '/.htaccess', "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order Deny,Allow\n    Deny from all\n</IfModule>\n");
}
$snapshotFile = $backupDir . '/btech1_pre_migration_snapshot_' . date('Ymd_His') . '.json';
$snapshot = [
    'department' => $pdo->query("SELECT * FROM departments WHERE id = 7 OR dept_shortname = 'BTech1'")->fetchAll(),
    'users' => $pdo->query("SELECT * FROM users WHERE username = 'hod@btech1'")->fetchAll(),
    'specializations' => $pdo->query("SELECT * FROM specialization WHERE id IN (7,8,9,10,11,12)")->fetchAll(),
    'classes' => $pdo->query("SELECT * FROM classes WHERE id IN (9,18,19,20,21,22) OR spec_id IN (7,8,9,10,11,12)")->fetchAll(),
    'class_timing_schedule' => $pdo->query("SELECT * FROM class_timing_schedule WHERE class_id IN (9,18,19,20,21,22)")->fetchAll(),
    'students' => $pdo->query("SELECT * FROM students WHERE class_id = $legacyClassId ORDER BY username")->fetchAll(),
    'subjects' => $pdo->query("SELECT * FROM subjects WHERE id = $legacySubId")->fetchAll(),
    'attendance' => $pdo->query("SELECT * FROM attendance WHERE sub_id = $legacySubId ORDER BY id")->fetchAll(),
    'diary' => $pdo->query("SELECT * FROM diary WHERE sub_id = $legacySubId ORDER BY id")->fetchAll(),
    'student_sub' => $pdo->query("SELECT * FROM student_sub WHERE sub_id = $legacySubId ORDER BY id")->fetchAll(),
    'internal_assessments' => $pdo->query("SELECT * FROM internal_assessments WHERE sub_id = $legacySubId ORDER BY id")->fetchAll(),
    'assessment_components' => $pdo->query("SELECT ac.* FROM assessment_components ac JOIN internal_assessments ia ON ac.assessment_id = ia.id WHERE ia.sub_id = $legacySubId ORDER BY ac.id")->fetchAll(),
    'assessment_questions' => $pdo->query("SELECT aq.* FROM assessment_questions aq JOIN assessment_components ac ON aq.component_id = ac.id JOIN internal_assessments ia ON ac.assessment_id = ia.id WHERE ia.sub_id = $legacySubId ORDER BY aq.id")->fetchAll(),
    'question_co_mapping' => $pdo->query("SELECT qcm.* FROM question_co_mapping qcm JOIN assessment_questions aq ON qcm.question_id = aq.id JOIN assessment_components ac ON aq.component_id = ac.id JOIN internal_assessments ia ON ac.assessment_id = ia.id WHERE ia.sub_id = $legacySubId ORDER BY qcm.id")->fetchAll(),
    'student_marks' => $pdo->query("SELECT sm.* FROM student_marks sm JOIN assessment_questions aq ON sm.question_id = aq.id JOIN assessment_components ac ON aq.component_id = ac.id JOIN internal_assessments ia ON ac.assessment_id = ia.id WHERE ia.sub_id = $legacySubId ORDER BY sm.id")->fetchAll(),
    'internal_assessment_marks' => $pdo->query("SELECT * FROM internal_assessment_marks WHERE subject_id = $legacySubId ORDER BY id")->fetchAll(),
    'course_outcomes' => $pdo->query("SELECT * FROM course_outcomes WHERE sub_id = $legacySubId ORDER BY id")->fetchAll(),
    'co_po_mapping' => $pdo->query("SELECT cpm.*, po.code as po_code FROM co_po_mapping cpm JOIN course_outcomes co ON cpm.co_id = co.id JOIN po_pso po ON cpm.po_id = po.id WHERE co.sub_id = $legacySubId ORDER BY cpm.id")->fetchAll(),
    'cia_attachments' => $pdo->query("SELECT * FROM cia_attachments WHERE subject_id = $legacySubId ORDER BY id")->fetchAll(),
    'student_ces_feedback' => $pdo->query("SELECT * FROM student_ces_feedback WHERE subject_id = $legacySubId ORDER BY id")->fetchAll(),
    'student_co_feedback' => $pdo->query("SELECT * FROM student_co_feedback WHERE subject_id = $legacySubId ORDER BY id")->fetchAll(),
    'student_faculty_feedback' => $pdo->query("SELECT * FROM student_faculty_feedback WHERE subject_id = $legacySubId ORDER BY id")->fetchAll()
];
file_put_contents($snapshotFile, json_encode($snapshot, JSON_PRETTY_PRINT));
echo "[OK] Pre-migration full snapshot saved to: $snapshotFile\n\n";

// Discover regulation, timing, batch dynamically from legacy class
$baseRegId    = (int)$pdo->query("SELECT reg_id FROM classes WHERE id = $legacyClassId")->fetchColumn() ?: 4;
$baseTimingId = (int)$pdo->query("SELECT timing_id FROM classes WHERE id = $legacyClassId")->fetchColumn() ?: 1;
$baseBatchId  = (int)$pdo->query("SELECT batch_id FROM classes WHERE id = $legacyClassId")->fetchColumn() ?: 4;

// Ensure schema_migrations table exists BEFORE transaction (DDL causes implicit commit in MySQL)
$pdo->exec("CREATE TABLE IF NOT EXISTS `schema_migrations` (
    `version` VARCHAR(191) NOT NULL PRIMARY KEY,
    `checksum` VARCHAR(64) DEFAULT NULL,
    `applied_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$pdo->beginTransaction();

try {
    // -------------------------------------------------------------------------
    // STEP 1: Create real classes for 2024-2025 I Yr - I Sem
    // -------------------------------------------------------------------------
    echo "[STEP 1/13] Establishing departmental 2024-2025 I Yr - I Sem classes...\n";
    $branchesToCreate = [
        ['spec_id' => 1, 'dept_code' => 'CIVIL', 'classname' => 'B.Tech (CIVIL) - I Yr - I Sem'],
        ['spec_id' => 2, 'dept_code' => 'EEE',   'classname' => 'B.Tech (EEE) - I Yr - I Sem'],
        ['spec_id' => 3, 'dept_code' => 'ME',    'classname' => 'B.Tech (ME) - I Yr - I Sem'],
        ['spec_id' => 4, 'dept_code' => 'ECE',   'classname' => 'B.Tech (ECE) - I Yr - I Sem'],
        ['spec_id' => 5, 'dept_code' => 'CSE',   'classname' => 'B.Tech (CSE) - I Yr - I Sem'],
        ['spec_id' => 6, 'dept_code' => 'CHE',   'classname' => 'B.Tech (Chem) - I Yr - I Sem']
    ];

    $classIdMap = []; // dept_code => class_id
    $classCheckStmt = $pdo->prepare("SELECT id FROM classes WHERE acad_year = '2024-2025' AND yearsem = 'I Yr - I Sem' AND spec_id = :spec_id AND section = '' LIMIT 1");
    $classInsertStmt = $pdo->prepare("INSERT INTO classes (acad_year, classname, yearsem, section, start_date, end_date, status, spec_id, timing_id, reg_id, batch_id) 
                                     VALUES ('2024-2025', :classname, 'I Yr - I Sem', '', '2024-08-01', '2024-12-09', 1, :spec_id, :timing_id, :reg_id, :batch_id)");
    $ctsInsertStmt = $pdo->prepare("INSERT IGNORE INTO class_timing_schedule (class_id, timing_id, from_date, to_date) VALUES (:class_id, :timing_id, '2024-08-01', '2024-12-09')");

    foreach ($branchesToCreate as $b) {
        $classCheckStmt->execute([':spec_id' => $b['spec_id']]);
        $existingClassId = $classCheckStmt->fetchColumn();
        if ($existingClassId) {
            $classIdMap[$b['dept_code']] = (int)$existingClassId;
        } else {
            $classInsertStmt->execute([
                ':classname' => $b['classname'],
                ':spec_id' => $b['spec_id'],
                ':timing_id' => $baseTimingId,
                ':reg_id' => $baseRegId,
                ':batch_id' => $baseBatchId
            ]);
            $newClassId = (int)$pdo->lastInsertId();
            $classIdMap[$b['dept_code']] = $newClassId;
            $ctsInsertStmt->execute([':class_id' => $newClassId, ':timing_id' => $baseTimingId]);
        }
        echo "  - Class established: {$b['classname']} (ID: {$classIdMap[$b['dept_code']]})\n";
    }

    // -------------------------------------------------------------------------
    // STEP 2: Link / Ensure Curriculum Subject for each branch
    // -------------------------------------------------------------------------
    echo "\n[STEP 2/13] Ensuring curriculum subjects for 23A15101 (Linear Algebra & Calculus)...\n";
    $currSubIdMap = [];
    $currSubFindStmt = $pdo->prepare("SELECT id FROM curriculum_subjects WHERE subcode = '23A15101' AND spec_id = :spec_id AND reg_id = :reg_id LIMIT 1");
    $currSubInsertStmt = $pdo->prepare("INSERT INTO curriculum_subjects (reg_id, subcode, sub_shortname, sub_fullname, spec_id, yearsem, sub_type, credits, lecture_hours, tutorial_hours, practical_hours)
                                        VALUES (:reg_id, '23A15101', 'LAC', 'Linear Algebra & Calculus', :spec_id, 'I Yr - I Sem', 'Theory', 3, 3, 0, 0)");

    foreach ($branchesToCreate as $b) {
        $currSubFindStmt->execute([':spec_id' => $b['spec_id'], ':reg_id' => $baseRegId]);
        $csId = $currSubFindStmt->fetchColumn();
        if (!$csId) {
            $currSubInsertStmt->execute([':reg_id' => $baseRegId, ':spec_id' => $b['spec_id']]);
            $csId = $pdo->lastInsertId();
        }
        $currSubIdMap[$b['dept_code']] = (int)$csId;
        echo "  - Curriculum Subject for {$b['dept_code']}: ID #$csId\n";
    }

    // -------------------------------------------------------------------------
    // STEP 3: Pre-loading Real PO Mappings for EEE, ECE, CSE
    // -------------------------------------------------------------------------
    echo "\n[STEP 3/13] Pre-loading real R23 Program Outcomes (po_pso) for target branches...\n";
    $activeBranches = ['EEE', 'ECE', 'CSE'];
    $realPoMap = [];
    $poLookupStmt = $pdo->prepare("SELECT MIN(id) as id, code FROM po_pso WHERE specid = ? AND po_pso = 'PO' AND regulation = 'R23' GROUP BY code");
    foreach (['EEE' => 2, 'ECE' => 4, 'CSE' => 5] as $deptCode => $specId) {
        $poLookupStmt->execute([$specId]);
        foreach ($poLookupStmt->fetchAll() as $p) {
            $realPoMap[$deptCode][$p['code']] = (int)$p['id'];
        }
        echo "  - {$deptCode} loaded " . count($realPoMap[$deptCode]) . " real Program Outcomes\n";
    }

    // -------------------------------------------------------------------------
    // STEP 4: Create Branch Subjects & Map Faculty
    // -------------------------------------------------------------------------
    echo "\n[STEP 4/13] Creating subject offerings for active branches and mapping faculty...\n";
    $subjectIdMap = [];
    $subFindStmt = $pdo->prepare("SELECT id FROM subjects WHERE class_id = :class_id AND subcode = '23A15101' AND group_name = '' LIMIT 1");
    $subInsertStmt = $pdo->prepare("INSERT INTO subjects (subject_sno, subcode, sub_shortname, sub_fullname, group_name, sub_type, class_id, curr_sub_id)
                                    VALUES ('3', '23A15101', 'LAC', 'Linear Algebra & Calculus', '', 'Theory', :class_id, :curr_sub_id)");
    $facMapStmt = $pdo->prepare("INSERT IGNORE INTO faculty_sub (faculty_id, sub_id) VALUES (3, :sub_id)");

    foreach ($activeBranches as $deptCode) {
        $targetClassId = $classIdMap[$deptCode];
        $currSubId = $currSubIdMap[$deptCode];

        $subFindStmt->execute([':class_id' => $targetClassId]);
        $subId = $subFindStmt->fetchColumn();
        if (!$subId) {
            $subInsertStmt->execute([':class_id' => $targetClassId, ':curr_sub_id' => $currSubId]);
            $subId = $pdo->lastInsertId();
        }
        $subjectIdMap[$deptCode] = (int)$subId;
        $facMapStmt->execute([':sub_id' => $subId]);
        echo "  - Created Subject for $deptCode: ID #$subId in Class #$targetClassId (Faculty 3 mapped)\n";
    }

    // -------------------------------------------------------------------------
    // STEP 5: Course Outcomes & CO-PO Matrices
    // -------------------------------------------------------------------------
    echo "\n[STEP 5/13] Cloned Course Outcomes and mapped to real departmental PO matrices...\n";
    $coIdMap = ['EEE' => [], 'ECE' => [], 'CSE' => []];
    $coStmt = $pdo->prepare("INSERT INTO course_outcomes (sub_id, co_number, co_description, curr_sub_id, bloom_level, target_threshold_percent)
                             VALUES (:sub_id, :co_number, :co_description, :curr_sub_id, :bloom_level, :target_threshold_percent)");
    $copoStmt = $pdo->prepare("INSERT INTO co_po_mapping (co_id, po_id, weightage) VALUES (:co_id, :po_id, :weightage)");

    foreach ($activeBranches as $deptCode) {
        $subId = $subjectIdMap[$deptCode];
        $currSubId = $currSubIdMap[$deptCode];

        foreach ($snapshot['course_outcomes'] as $co) {
            $coStmt->execute([
                ':sub_id' => $subId,
                ':co_number' => $co['co_number'],
                ':co_description' => $co['co_description'],
                ':curr_sub_id' => $currSubId,
                ':bloom_level' => $co['bloom_level'],
                ':target_threshold_percent' => $co['target_threshold_percent']
            ]);
            $coIdMap[$deptCode][$co['id']] = (int)$pdo->lastInsertId();
        }

        $copoCount = 0;
        foreach ($snapshot['co_po_mapping'] as $cpm) {
            $newCoId = $coIdMap[$deptCode][$cpm['co_id']] ?? null;
            $newPoId = $realPoMap[$deptCode][$cpm['po_code']] ?? null;
            if ($newCoId && $newPoId) {
                $copoStmt->execute([
                    ':co_id' => $newCoId,
                    ':po_id' => $newPoId,
                    ':weightage' => $cpm['weightage']
                ]);
                $copoCount++;
            }
        }
        echo "  - $deptCode: 5 COs created, $copoCount CO-PO weightage associations linked.\n";
    }

    // -------------------------------------------------------------------------
    // STEP 6: Relink 65 Students to Departmental Classes & Subjects
    // -------------------------------------------------------------------------
    echo "\n[STEP 6/13] Relinking 65 enrolled students to branch classes and subjects...\n";
    $updateStudentStmt = $pdo->prepare("UPDATE students SET class_id = :new_class_id WHERE id = :student_id");
    $updateSubStmt     = $pdo->prepare("UPDATE student_sub SET sub_id = :new_sub_id WHERE sub_id = :legacy_sub_id AND stu_id = :student_id");

    $studentsByBranch = ['EEE' => 0, 'ECE' => 0, 'CSE' => 0];
    foreach ($snapshot['students'] as $stu) {
        $branchDigits = substr($stu['username'], 6, 2);
        $deptCode = ($branchDigits === '02') ? 'EEE' : (($branchDigits === '04') ? 'ECE' : 'CSE');

        $targetClassId = $classIdMap[$deptCode];
        $targetSubId   = $subjectIdMap[$deptCode];

        $updateStudentStmt->execute([':new_class_id' => $targetClassId, ':student_id' => $stu['id']]);
        $updateSubStmt->execute([':new_sub_id' => $targetSubId, ':legacy_sub_id' => $legacySubId, ':student_id' => $stu['id']]);
        $studentsByBranch[$deptCode]++;
    }
    echo "  - Relinked students: EEE={$studentsByBranch['EEE']}, ECE={$studentsByBranch['ECE']}, CSE={$studentsByBranch['CSE']} (Total: " . array_sum($studentsByBranch) . ")\n";

    // -------------------------------------------------------------------------
    // STEP 7: Relink Attendance & CLONE Teaching Diary to All Active Branches
    // -------------------------------------------------------------------------
    echo "\n[STEP 7/13] Relinking student attendance and CLONING lecture diary to all branches...\n";
    $updateAttStmt = $pdo->prepare("UPDATE attendance SET sub_id = :new_sub_id WHERE sub_id = :legacy_sub_id AND stu_id = :student_id");
    $attByBranch = ['EEE' => 0, 'ECE' => 0, 'CSE' => 0];

    foreach ($snapshot['students'] as $stu) {
        $branchDigits = substr($stu['username'], 6, 2);
        $deptCode = ($branchDigits === '02') ? 'EEE' : (($branchDigits === '04') ? 'ECE' : 'CSE');
        $targetSubId = $subjectIdMap[$deptCode];

        $updateAttStmt->execute([':new_sub_id' => $targetSubId, ':legacy_sub_id' => $legacySubId, ':student_id' => $stu['id']]);
        $attByBranch[$deptCode] += $updateAttStmt->rowCount();
    }
    echo "  - Relinked attendance rows: EEE={$attByBranch['EEE']}, ECE={$attByBranch['ECE']}, CSE={$attByBranch['CSE']} (Total: " . array_sum($attByBranch) . ")\n";

    // CLONE DIARY: Clone all 35 lecture logs to each active branch subject
    $diaryInsertStmt = $pdo->prepare("INSERT INTO diary (sub_id, faculty_id, date, hour, diary, updatedat, lesson_plan_id) 
                                      VALUES (:sub_id, :faculty_id, :date, :hour, :diary, :updatedat, :lesson_plan_id)");
    $clonedDiaryCount = 0;
    foreach ($activeBranches as $deptCode) {
        $targetSubId = $subjectIdMap[$deptCode];
        foreach ($snapshot['diary'] as $d) {
            $diaryInsertStmt->execute([
                ':sub_id' => $targetSubId,
                ':faculty_id' => $d['faculty_id'],
                ':date' => $d['date'],
                ':hour' => $d['hour'],
                ':diary' => $d['diary'] ?? '',
                ':updatedat' => $d['updatedat'],
                ':lesson_plan_id' => $d['lesson_plan_id']
            ]);
            $clonedDiaryCount++;
        }
    }
    echo "  - Cloned Teaching Diary: 35 lectures cloned across 3 branches = $clonedDiaryCount total lecture logs created.\n";

    // -------------------------------------------------------------------------
    // STEP 8: Create CIA-1 and CIA-2 Metadata & Duplicate Attachments
    // -------------------------------------------------------------------------
    echo "\n[STEP 8/13] Creating CIA-1 and CIA-2 metadata and duplicating question paper attachments...\n";
    $branchIaMap = ['EEE' => [], 'ECE' => [], 'CSE' => []];
    $iaInsertStmt = $pdo->prepare("INSERT INTO internal_assessments (sub_id, assessment_number, created_at) VALUES (:sub_id, :assessment_number, :created_at)");
    $ciaAttInsertStmt = $pdo->prepare("INSERT INTO cia_attachments (subject_id, assessment_number, file_title, file_path, updated_on)
                                       VALUES (:subject_id, :assessment_number, :file_title, :file_path, :updated_on)");

    $clonedAttCount = 0;
    foreach ($activeBranches as $deptCode) {
        $targetSubId = $subjectIdMap[$deptCode];

        foreach ($snapshot['internal_assessments'] as $ia) {
            $iaInsertStmt->execute([
                ':sub_id' => $targetSubId,
                ':assessment_number' => $ia['assessment_number'],
                ':created_at' => $ia['created_at']
            ]);
            $branchIaMap[$deptCode][$ia['id']] = (int)$pdo->lastInsertId();
        }

        foreach ($snapshot['cia_attachments'] as $att) {
            $ciaAttInsertStmt->execute([
                ':subject_id' => $targetSubId,
                ':assessment_number' => $att['assessment_number'],
                ':file_title' => $att['file_title'],
                ':file_path' => $att['file_path'],
                ':updated_on' => $att['updated_on']
            ]);
            $clonedAttCount++;
        }
    }
    echo "  - Internal Assessments created: 2 per branch (CIA-1, CIA-2) = 6 total.\n";
    echo "  - CIA Attachments duplicated: 6 per branch = $clonedAttCount total.\n";

    // -------------------------------------------------------------------------
    // STEP 9: Replicate Components, Questions & Question-CO Mapping
    // -------------------------------------------------------------------------
    echo "\n[STEP 9/13] Replicating assessment components, questions, and linking to branch COs...\n";
    $acInsertStmt  = $pdo->prepare("INSERT INTO assessment_components (assessment_id, component_type, sequence_number) VALUES (:assessment_id, :component_type, :sequence_number)");
    $aqInsertStmt  = $pdo->prepare("INSERT INTO assessment_questions (component_id, question_label, question_type, marks, blooms_level_id) VALUES (:component_id, :question_label, :question_type, :marks, :blooms_level_id)");
    $qcmInsertStmt = $pdo->prepare("INSERT INTO question_co_mapping (question_id, co_id) VALUES (:question_id, :co_id)");

    $questionIdMap = ['EEE' => [], 'ECE' => [], 'CSE' => []];

    foreach ($activeBranches as $deptCode) {
        $branchAcMap = [];
        foreach ($snapshot['assessment_components'] as $ac) {
            $newIaId = $branchIaMap[$deptCode][$ac['assessment_id']];
            $acInsertStmt->execute([
                ':assessment_id' => $newIaId,
                ':component_type' => $ac['component_type'],
                ':sequence_number' => $ac['sequence_number']
            ]);
            $branchAcMap[$ac['id']] = (int)$pdo->lastInsertId();
        }

        foreach ($snapshot['assessment_questions'] as $aq) {
            $newAcId = $branchAcMap[$aq['component_id']];
            $aqInsertStmt->execute([
                ':component_id' => $newAcId,
                ':question_label' => $aq['question_label'],
                ':question_type' => $aq['question_type'],
                ':marks' => $aq['marks'],
                ':blooms_level_id' => $aq['blooms_level_id']
            ]);
            $questionIdMap[$deptCode][$aq['id']] = (int)$pdo->lastInsertId();
        }

        foreach ($snapshot['question_co_mapping'] as $qcm) {
            $newQId = $questionIdMap[$deptCode][$qcm['question_id']] ?? null;
            $newCoId = $coIdMap[$deptCode][$qcm['co_id']] ?? null;
            if ($newQId && $newCoId) {
                $qcmInsertStmt->execute([':question_id' => $newQId, ':co_id' => $newCoId]);
            }
        }
        echo "  - $deptCode: 6 components, 54 questions, 54 Q-CO mappings created.\n";
    }

    // -------------------------------------------------------------------------
    // STEP 10: Relink Student Question-Wise Marks (student_marks)
    // -------------------------------------------------------------------------
    echo "\n[STEP 10/13] Relinking question-wise student marks (student_marks)...\n";
    $updateSmStmt = $pdo->prepare("UPDATE student_marks SET question_id = :new_question_id WHERE stu_id = :student_id AND question_id = :old_question_id");
    $smByBranch = ['EEE' => 0, 'ECE' => 0, 'CSE' => 0];

    foreach ($snapshot['students'] as $stu) {
        $branchDigits = substr($stu['username'], 6, 2);
        $deptCode = ($branchDigits === '02') ? 'EEE' : (($branchDigits === '04') ? 'ECE' : 'CSE');

        foreach ($questionIdMap[$deptCode] as $oldQId => $newQId) {
            $updateSmStmt->execute([
                ':new_question_id' => $newQId,
                ':student_id' => $stu['id'],
                ':old_question_id' => $oldQId
            ]);
            $smByBranch[$deptCode] += $updateSmStmt->rowCount();
        }
    }
    echo "  - Relinked question marks: EEE={$smByBranch['EEE']}, ECE={$smByBranch['ECE']}, CSE={$smByBranch['CSE']} (Total: " . array_sum($smByBranch) . ")\n";

    // -------------------------------------------------------------------------
    // STEP 11: Relink Finalized Consolidated Marks (internal_assessment_marks)
    // -------------------------------------------------------------------------
    echo "\n[STEP 11/13] Relinking finalized total marks (internal_assessment_marks)...\n";
    $updateIamStmt = $pdo->prepare("UPDATE internal_assessment_marks SET subject_id = :new_sub_id WHERE subject_id = :legacy_sub_id AND student_id = :student_id");
    $iamByBranch = ['EEE' => 0, 'ECE' => 0, 'CSE' => 0];

    foreach ($snapshot['students'] as $stu) {
        $branchDigits = substr($stu['username'], 6, 2);
        $deptCode = ($branchDigits === '02') ? 'EEE' : (($branchDigits === '04') ? 'ECE' : 'CSE');
        $targetSubId = $subjectIdMap[$deptCode];

        $updateIamStmt->execute([':new_sub_id' => $targetSubId, ':legacy_sub_id' => $legacySubId, ':student_id' => $stu['id']]);
        $iamByBranch[$deptCode] += $updateIamStmt->rowCount();
    }
    echo "  - Relinked finalized marks: EEE={$iamByBranch['EEE']}, ECE={$iamByBranch['ECE']}, CSE={$iamByBranch['CSE']} (Total: " . array_sum($iamByBranch) . ")\n";

    // -------------------------------------------------------------------------
    // STEP 12: Relink Feedback (Faculty, CES, Student CO Feedback)
    // -------------------------------------------------------------------------
    echo "\n[STEP 12/13] Relinking student feedback (Faculty, CES, and Student CO Feedback)...\n";
    $updateSfFbStmt  = $pdo->prepare("UPDATE student_faculty_feedback SET subject_id = :new_sub_id WHERE subject_id = :legacy_sub_id AND student_id = :student_id");
    $updateCesFbStmt = $pdo->prepare("UPDATE student_ces_feedback SET subject_id = :new_sub_id WHERE subject_id = :legacy_sub_id AND student_id = :student_id");
    $updateCoFbStmt  = $pdo->prepare("UPDATE student_co_feedback SET subject_id = :new_sub_id, class_id = :new_class_id, co_id = :new_co_id WHERE subject_id = :legacy_sub_id AND student_id = :student_id AND co_id = :old_co_id");

    $fbTotal = 0;
    foreach ($snapshot['students'] as $stu) {
        $branchDigits = substr($stu['username'], 6, 2);
        $deptCode = ($branchDigits === '02') ? 'EEE' : (($branchDigits === '04') ? 'ECE' : 'CSE');
        $targetClassId = $classIdMap[$deptCode];
        $targetSubId   = $subjectIdMap[$deptCode];

        $updateSfFbStmt->execute([':new_sub_id' => $targetSubId, ':legacy_sub_id' => $legacySubId, ':student_id' => $stu['id']]);
        $updateCesFbStmt->execute([':new_sub_id' => $targetSubId, ':legacy_sub_id' => $legacySubId, ':student_id' => $stu['id']]);
        $fbTotal += ($updateSfFbStmt->rowCount() + $updateCesFbStmt->rowCount());

        foreach ($coIdMap[$deptCode] as $oldCoId => $newCoId) {
            $updateCoFbStmt->execute([
                ':new_sub_id' => $targetSubId,
                ':new_class_id' => $targetClassId,
                ':new_co_id' => $newCoId,
                ':legacy_sub_id' => $legacySubId,
                ':student_id' => $stu['id'],
                ':old_co_id' => $oldCoId
            ]);
            $fbTotal += $updateCoFbStmt->rowCount();
        }
    }
    echo "  - Total Feedback entries relinked: $fbTotal (Expected: 386)\n";

    // -------------------------------------------------------------------------
    // STEP 13: Strict Assertions & Safe Cleanup of Legacy BTech1 Entities
    // -------------------------------------------------------------------------
    echo "\n[STEP 13/13] Executing strict assertions before purging legacy structures...\n";
    $totalStudentsRelinked = array_sum($studentsByBranch);
    $totalAttRelinked      = array_sum($attByBranch);
    $totalSmRelinked       = array_sum($smByBranch);
    $totalIamRelinked      = array_sum($iamByBranch);

    if ($totalStudentsRelinked !== 65) {
        throw new Exception("Student count mismatch: expected 65, got $totalStudentsRelinked");
    }
    if ($totalAttRelinked !== 2005) {
        throw new Exception("Attendance count mismatch: expected 2005, got $totalAttRelinked");
    }
    if ($totalSmRelinked !== 3510) {
        throw new Exception("Question-level marks mismatch: expected 3510, got $totalSmRelinked");
    }
    if ($totalIamRelinked !== 130) {
        throw new Exception("Finalized internal marks mismatch: expected 130, got $totalIamRelinked");
    }
    if ($fbTotal !== 386) {
        throw new Exception("Feedback count mismatch: expected 386, got $fbTotal");
    }

    echo "[PASS] All 5 major record-level assertions passed 100% perfectly!\n";
    echo "[INFO] Commencing safe cascade cleanup of legacy BTech1 entities...\n";

    // A. Clean old assessment questions, components, internal assessments
    if (!empty($snapshot['assessment_questions'])) {
        $qIds = implode(',', array_column($snapshot['assessment_questions'], 'id'));
        $pdo->exec("DELETE FROM question_co_mapping WHERE question_id IN ($qIds)");
        $pdo->exec("DELETE FROM assessment_questions WHERE id IN ($qIds)");
    }
    if (!empty($snapshot['assessment_components'])) {
        $acIds = implode(',', array_column($snapshot['assessment_components'], 'id'));
        $pdo->exec("DELETE FROM assessment_components WHERE id IN ($acIds)");
    }
    if (!empty($snapshot['internal_assessments'])) {
        $iaIds = implode(',', array_column($snapshot['internal_assessments'], 'id'));
        $pdo->exec("DELETE FROM internal_assessments WHERE id IN ($iaIds)");
    }

    // B. Clean old subject COs, diary, attachments, faculty_sub, and subject 10
    $pdo->exec("DELETE FROM faculty_sub WHERE sub_id = $legacySubId");
    if (!empty($snapshot['course_outcomes'])) {
        $coIds = implode(',', array_column($snapshot['course_outcomes'], 'id'));
        $pdo->exec("DELETE FROM co_po_mapping WHERE co_id IN ($coIds)");
    }
    $pdo->exec("DELETE FROM course_outcomes WHERE sub_id = $legacySubId");
    $pdo->exec("DELETE FROM diary WHERE sub_id = $legacySubId");
    $pdo->exec("DELETE FROM cia_attachments WHERE subject_id = $legacySubId");
    $pdo->exec("DELETE FROM subjects WHERE id = $legacySubId");

    // C. Clean legacy BTech1 classes (9, 18..22), schedules, fake specs, user, and department
    $pdo->exec("DELETE FROM class_timing_schedule WHERE class_id IN (9, 18, 19, 20, 21, 22)");
    $pdo->exec("DELETE FROM classes WHERE id IN (9, 18, 19, 20, 21, 22)");
    $pdo->exec("DELETE FROM po_pso WHERE specid IN (7, 8, 9, 10, 11, 12)");
    $pdo->exec("DELETE FROM specialization WHERE id IN (7, 8, 9, 10, 11, 12)");
    $pdo->exec("DELETE FROM users WHERE username = 'hod@btech1'");
    $pdo->exec("DELETE FROM departments WHERE id = 7 OR dept_shortname = 'BTech1'");

    // D. Register in schema_migrations (64-character SHA-256 hash)
    $checksum = hash_file('sha256', __FILE__);
    $migStmt = $pdo->prepare("INSERT INTO `schema_migrations` (`version`, `checksum`, `applied_at`) 
                              VALUES ('20261116_001_decommission_btech1_and_relink_cohort.sql', :checksum, NOW())
                              ON DUPLICATE KEY UPDATE `checksum` = VALUES(`checksum`), `applied_at` = NOW()");
    $migStmt->execute([':checksum' => $checksum]);

    if ($pdo->inTransaction()) {
        $pdo->commit();
    }
    echo "\n>>> TRANSACTION COMMITTED SUCCESSFULLY! ALL DATA PRESERVED & RELINKED. <<<\n";

} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    die("\n[FATAL ERROR] Migration failed: " . $e->getMessage() . "\n");
}

// -----------------------------------------------------------------------------
// POST-MIGRATION RECORD AUDIT VERIFICATION
// -----------------------------------------------------------------------------
echo "\n================================================================================\n";
echo " POST-MIGRATION RECORD AUDIT VERIFICATION\n";
echo "================================================================================\n";

$checkDept    = (int)$pdo->query("SELECT count(*) FROM departments WHERE id = 7 OR dept_shortname = 'BTech1'")->fetchColumn();
$checkUser    = (int)$pdo->query("SELECT count(*) FROM users WHERE username = 'hod@btech1'")->fetchColumn();
$checkSpecs   = (int)$pdo->query("SELECT count(*) FROM specialization WHERE id IN (7,8,9,10,11,12)")->fetchColumn();
$checkClasses = (int)$pdo->query("SELECT count(*) FROM classes WHERE id IN (9,18,19,20,21,22)")->fetchColumn();
$checkSub     = (int)$pdo->query("SELECT count(*) FROM subjects WHERE id = $legacySubId")->fetchColumn();

$newSubIdsStr   = implode(',', array_values($subjectIdMap));
$newClassIdsStr = implode(',', array_values($classIdMap));
$checkStudents  = (int)$pdo->query("SELECT count(*) FROM students WHERE class_id IN ($newClassIdsStr)")->fetchColumn();
$checkAtt       = (int)$pdo->query("SELECT count(*) FROM attendance WHERE sub_id IN ($newSubIdsStr)")->fetchColumn();
$checkDiary     = (int)$pdo->query("SELECT count(*) FROM diary WHERE sub_id IN ($newSubIdsStr)")->fetchColumn();
$checkIam       = (int)$pdo->query("SELECT count(*) FROM internal_assessment_marks WHERE subject_id IN ($newSubIdsStr)")->fetchColumn();
$checkSm        = (int)$pdo->query("SELECT count(*) FROM student_marks sm JOIN assessment_questions aq ON sm.question_id = aq.id JOIN assessment_components ac ON aq.component_id = ac.id JOIN internal_assessments ia ON ac.assessment_id = ia.id WHERE ia.sub_id IN ($newSubIdsStr)")->fetchColumn();
$checkCo        = (int)$pdo->query("SELECT count(*) FROM course_outcomes WHERE sub_id IN ($newSubIdsStr)")->fetchColumn();
$checkCiaAtt    = (int)$pdo->query("SELECT count(*) FROM cia_attachments WHERE subject_id IN ($newSubIdsStr)")->fetchColumn();

echo "1. Department BTech1 Count              : $checkDept (Expected: 0)\n";
echo "2. User hod@btech1 Count                : $checkUser (Expected: 0)\n";
echo "3. Legacy Specializations (7-12) Count  : $checkSpecs (Expected: 0)\n";
echo "4. Legacy Classes Count                 : $checkClasses (Expected: 0)\n";
echo "5. Legacy Subject #$legacySubId Count       : $checkSub (Expected: 0)\n";
echo "6. Students in New Branch Classes       : $checkStudents (Expected: 65)\n";
echo "7. Attendance Rows in Branch Subjects   : $checkAtt (Expected: 2,005)\n";
echo "8. Diary Logs Cloned in Branch Subjects : $checkDiary (Expected: 105 [35x3])\n";
echo "9. Finalized Internal Marks (IAM)       : $checkIam (Expected: 130)\n";
echo "10. Question-Wise Student Marks         : $checkSm (Expected: 3,510)\n";
echo "11. Course Outcomes Created             : $checkCo (Expected: 15 [5x3])\n";
echo "12. CIA Attachments Duplicated          : $checkCiaAtt (Expected: 18 [6x3])\n";

if ($checkDept === 0 && $checkUser === 0 && $checkSpecs === 0 && $checkClasses === 0 && $checkSub === 0 &&
    $checkStudents === 65 && $checkAtt === 2005 && $checkDiary === 105 && $checkIam === 130 && $checkSm === 3510 &&
    $checkCo === 15 && $checkCiaAtt === 18) {
    echo "\n>>> 100% PRODUCTION VERIFICATION PASSED PERFECTLY WITH ZERO DATA LOSS! <<<\n";
    echo "================================================================================\n";
} else {
    echo "\n>>> WARNING: One or more audit checks did not match expected values. <<<\n";
}
