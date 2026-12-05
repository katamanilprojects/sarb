<?php
declare(strict_types=1);

/**
 * Migration Runner: Batch-Owned OBE Architecture (Step 1)
 *
 * Implements the locked hybrid architecture:
 *  - Curriculum Master (curriculum_subjects, curriculum_course_outcomes) stays Regulation-owned (reg_id).
 *  - OBE Governance & Articulation (vision_mission, peos, po_pso, curriculum_co_po_mapping)
 *    becomes Batch-owned (batch_id) with clean 1-to-1 IDs per student_batches.id.
 *  - Subject-level co_po_mapping (where course_outcomes.sub_id IS NOT NULL) is safely
 *    repointed to each subject's class batch_id PO/PSO ID (deduplicating prior multi-year
 *    duplicate (co_id, po_code) pairs by keeping the latest mapping row).
 *  - Legacy master/template rows (batch_id IS NULL) are preserved untouched during Step 1
 *    so existing PHP pages and legacy sub_id IS NULL course_outcomes remain 100% unbroken
 *    until Step 2 updates PHP queries.
 *
 * Usage:
 *   php tools/migrate_batch_obe_ownership.php               (DRY-RUN by default, zero DB writes)
 *   php tools/migrate_batch_obe_ownership.php --apply       (Applies schema + data migration with backup)
 *   php tools/migrate_batch_obe_ownership.php --database=db_name [--apply]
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

$options = getopt('', ['apply', 'database:']);
$apply = array_key_exists('apply', $options);
$dbName = (string)($options['database'] ?? DB_NAME);

// Handle host:port for both macOS MAMP and Windows XAMPP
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

echo "====================================================================\n";
echo " Batch-Owned OBE Architecture Migration — " . ($apply ? "APPLY MODE" : "DRY-RUN MODE") . "\n";
echo " Database: {$dbName} | Time: " . date(DATE_ATOM) . "\n";
echo "====================================================================\n\n";

// --- Helper functions ---
function hasColumn(mysqli $db, string $table, string $column): bool
{
    $stmt = $db->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
    $stmt->bind_param('ss', $table, $column);
    $stmt->execute();
    $cnt = (int)$stmt->get_result()->fetch_row()[0];
    $stmt->close();
    return $cnt > 0;
}

function hasIndex(mysqli $db, string $table, string $index): bool
{
    $stmt = $db->prepare("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?");
    $stmt->bind_param('ss', $table, $index);
    $stmt->execute();
    $cnt = (int)$stmt->get_result()->fetch_row()[0];
    $stmt->close();
    return $cnt > 0;
}

function hasConstraint(mysqli $db, string $table, string $constraint): bool
{
    $stmt = $db->prepare("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?");
    $stmt->bind_param('ss', $table, $constraint);
    $stmt->execute();
    $cnt = (int)$stmt->get_result()->fetch_row()[0];
    $stmt->close();
    return $cnt > 0;
}

// ====================================================================
// 1. Pre-flight Inspection (Read-Only Analysis)
// ====================================================================

$allBatches = $db->query("
    SELECT sb.id, sb.program_id, sb.spec_id, sb.regulation_id, sb.batch_name,
           sb.admission_year, sb.graduation_year, sp.dept_id, r.regulation
    FROM student_batches sb
    JOIN specialization sp ON sp.id = sb.spec_id
    JOIN regulations r ON r.id = sb.regulation_id
    ORDER BY sb.admission_year ASC, sb.id ASC
")->fetch_all(MYSQLI_ASSOC);

$btechBatches = array_values(array_filter($allBatches, static fn($b) => (int)$b['program_id'] === 1));

// Master vision_mission by dept_id (only batch_id IS NULL master rows)
$vmMasters = [];
$vmBatchFilter = hasColumn($db, 'vision_mission', 'batch_id') ? " AND batch_id IS NULL" : "";
$vmRes = $db->query("
    SELECT dept_id, vision_statement, mission_statements, effective_from_year
    FROM vision_mission
    WHERE dept_id IS NOT NULL{$vmBatchFilter} AND is_active = 1
    ORDER BY effective_from_year DESC
");
while ($row = $vmRes->fetch_assoc()) {
    $did = (int)$row['dept_id'];
    if (!isset($vmMasters[$did])) {
        $vmMasters[$did] = $row;
    }
}

// Master PEOs by dept_id (B.Tech program_id = 1, batch_id IS NULL)
$peoMasters = [];
$peoRes = $db->query("
    SELECT dept_id, peo_code, peo_title, peo_description, target_score, sort_order
    FROM peos
    WHERE program_id = 1 AND batch_id IS NULL AND is_active = 1
    ORDER BY dept_id ASC, sort_order ASC, peo_code ASC
");
while ($row = $peoRes->fetch_assoc()) {
    $peoMasters[(int)$row['dept_id']][] = $row;
}

// Canonical PO/PSO templates from live data:
//   - Pre-2026 revision (12 POs + branch PSOs): reg_id = 4, acad_year = '2026-2027' (verified identical to R20 & covers all 7 B.Tech specs)
//   - 2026+ revision   (11 POs + branch PSOs): reg_id = 7, acad_year = '2026-2027' (covers all 7 B.Tech specs)
$poTemplatePre2026 = [];
$poTemplate2026 = [];
$poRes = $db->query("
    SELECT specid, po_pso, orderid, code, description, target_score, reg_id
    FROM po_pso
    WHERE batch_id IS NULL AND acad_year = '2026-2027' AND reg_id IN (4, 7)
    ORDER BY specid ASC, po_pso ASC, orderid ASC, code ASC
");
while ($row = $poRes->fetch_assoc()) {
    $sid = (int)$row['specid'];
    if ((int)$row['reg_id'] === 4) {
        $poTemplatePre2026[$sid][] = $row;
    } elseif ((int)$row['reg_id'] === 7) {
        $poTemplate2026[$sid][] = $row;
    }
}

// Check existing subject-level co_po_mapping rows and duplicates
$copoRows = $db->query("
    SELECT cpm.id, cpm.co_id, cpm.po_id, cpm.weightage,
           co.sub_id, c.batch_id, p.code AS po_code, p.batch_id AS current_po_batch_id
    FROM co_po_mapping cpm
    JOIN course_outcomes co ON co.id = cpm.co_id
    JOIN subjects s ON s.id = co.sub_id
    JOIN classes c ON c.id = s.class_id
    JOIN po_pso p ON p.id = cpm.po_id
    WHERE co.sub_id IS NOT NULL
    ORDER BY cpm.id ASC
")->fetch_all(MYSQLI_ASSOC);

$copoLegacyNullSubCount = (int)$db->query("
    SELECT COUNT(*)
    FROM co_po_mapping cpm
    JOIN course_outcomes co ON co.id = cpm.co_id
    WHERE co.sub_id IS NULL
")->fetch_row()[0];

$copoDedupKeep = [];
$copoDupIds = [];
$copoUnmappedBatches = 0;
foreach ($copoRows as $r) {
    if (empty($r['batch_id'])) {
        $copoUnmappedBatches++;
        continue;
    }
    $key = $r['co_id'] . '|' . $r['po_code'];
    if (isset($copoDedupKeep[$key])) {
        // Keep the newer (higher id) mapping row, mark older duplicate for removal
        $copoDupIds[] = (int)$copoDedupKeep[$key]['id'];
    }
    $copoDedupKeep[$key] = $r;
}

// Check curriculum_co_po_mapping rows (currently 259 rows, all R26)
$ccopoRows = $db->query("
    SELECT ccpm.id, ccpm.curr_co_id, ccpm.po_id, ccpm.weightage,
           cs.reg_id AS curr_reg_id, cs.spec_id AS curr_spec_id,
           p.code AS po_code, p.batch_id AS current_po_batch_id
    FROM curriculum_co_po_mapping ccpm
    JOIN curriculum_course_outcomes cco ON cco.id = ccpm.curr_co_id
    JOIN curriculum_subjects cs ON cs.id = cco.curr_sub_id
    JOIN po_pso p ON p.id = ccpm.po_id
    ORDER BY ccpm.id ASC
")->fetch_all(MYSQLI_ASSOC);

// Map (reg_id, spec_id) -> matching batches for curriculum_co_po_mapping
$batchesByRegSpec = [];
foreach ($btechBatches as $b) {
    $batchesByRegSpec[(int)$b['regulation_id'] . '|' . (int)$b['spec_id']][] = $b;
}

// Estimate planned counts
$vmPlanned = 0;
foreach ($allBatches as $b) {
    if (isset($vmMasters[(int)$b['dept_id']])) {
        $vmPlanned++;
    }
}

$peoPlanned = 0;
$poPlanned = 0;
$missingPoTemplates = [];
foreach ($btechBatches as $b) {
    $did = (int)$b['dept_id'];
    $sid = (int)$b['spec_id'];
    $adm = (int)$b['admission_year'];
    $peoPlanned += count($peoMasters[$did] ?? []);
    $tpl = ($adm >= 2026) ? ($poTemplate2026[$sid] ?? []) : ($poTemplatePre2026[$sid] ?? []);
    if (empty($tpl)) {
        $missingPoTemplates[] = "batch_id={$b['id']} ({$b['batch_name']}, spec_id={$sid}, adm={$adm})";
    }
    $poPlanned += count($tpl);
}

echo "1. Schema Changes Planned:\n";
echo "   - vision_mission           : " . (hasIndex($db, 'vision_mission', 'uk_vm_batch') ? "batch_id + uk_vm_batch already exist" : "ADD batch_id + uk_vm_batch + fk_vm_batch") . "\n";
echo "   - po_pso                   : " . (hasIndex($db, 'po_pso', 'uk_popso_batch_code') ? "uk_popso_batch_code already exists" : "ADD uk_popso_batch_code (batch_id, code) + fk_popso_reg") . "\n";
echo "   - curriculum_co_po_mapping : " . (hasColumn($db, 'curriculum_co_po_mapping', 'batch_id') ? "batch_id already exists" : "ADD batch_id + fk_ccpm_batch") . "\n\n";

echo "2. Batch Snapshot Backfill Plan:\n";
echo "   - Total student_batches            : " . count($allBatches) . " (" . count($btechBatches) . " B.Tech)\n";
echo "   - vision_mission batch rows        : {$vmPlanned} (1 per batch, keeping 11 master rows intact)\n";
echo "   - peos batch rows (B.Tech)         : {$peoPlanned} (keeping 20 master rows intact)\n";
echo "   - po_pso batch rows (B.Tech)       : {$poPlanned} (2021-2025: 12 POs + PSOs; 2026: 11 POs + PSOs; keeping legacy rows intact)\n";
if (!empty($missingPoTemplates)) {
    echo "   ! WARNING missing PO templates     : " . implode(', ', $missingPoTemplates) . "\n";
}
echo "\n3. Mapping Repoint Plan:\n";
echo "   - co_po_mapping (sub_id NOT NULL)  : " . count($copoRows) . " total -> " . count($copoDedupKeep) . " unique (co_id, po_code) repointed, " . count($copoDupIds) . " duplicate multi-year rows removed\n";
echo "   - co_po_mapping (sub_id IS NULL)   : {$copoLegacyNullSubCount} legacy curriculum-CO rows preserved untouched\n";
echo "   - co_po_mapping unmapped batches   : {$copoUnmappedBatches}\n";
echo "   - curriculum_co_po_mapping rows    : " . count($ccopoRows) . " rows repointed to their matching batch_id + batch po_id\n\n";

if ($copoUnmappedBatches > 0 || !empty($missingPoTemplates)) {
    fwrite(STDERR, "ABORT: Pre-flight check found unmapped batches or missing PO templates.\n");
    exit(1);
}

if (!$apply) {
    echo "DRY-RUN COMPLETE. No database changes were made.\n";
    echo "To apply this migration (with an automatic JSON backup in storage/migration_backups/), run:\n";
    echo "  php tools/migrate_batch_obe_ownership.php --apply\n";
    exit(0);
}

// ====================================================================
// 2. Save Pre-Migration Backup Snapshot (JSON)
// ====================================================================
$backupDir = $workspace . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'migration_backups';
if (!is_dir($backupDir)) {
    mkdir($backupDir, 0750, true);
}
$backupFile = $backupDir . DIRECTORY_SEPARATOR . 'batch_obe_pre_migration_' . date('Ymd_His') . '.json';
$backupPayload = [
    'generated_at'             => date(DATE_ATOM),
    'database'                 => $dbName,
    'vision_mission'           => $db->query("SELECT * FROM vision_mission")->fetch_all(MYSQLI_ASSOC),
    'peos'                     => $db->query("SELECT * FROM peos")->fetch_all(MYSQLI_ASSOC),
    'po_pso'                   => $db->query("SELECT * FROM po_pso")->fetch_all(MYSQLI_ASSOC),
    'co_po_mapping'            => $db->query("SELECT * FROM co_po_mapping")->fetch_all(MYSQLI_ASSOC),
    'curriculum_co_po_mapping' => $db->query("SELECT * FROM curriculum_co_po_mapping")->fetch_all(MYSQLI_ASSOC),
];
file_put_contents($backupFile, json_encode($backupPayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
echo "Pre-migration backup saved: {$backupFile}\n\n";

// ====================================================================
// 3. Apply DDL Schema Changes (MySQL DDL auto-commits; each is idempotent)
// ====================================================================
echo "Applying schema updates...\n";

// 3a. vision_mission: add batch_id + unique key on (batch_id) + FK
//     (Avoids STORED generated column on FK CASCADE column, which MySQL 8.0 rejects with Error 3108)
if (!hasColumn($db, 'vision_mission', 'batch_id')) {
    $db->query("ALTER TABLE `vision_mission` ADD COLUMN `batch_id` INT DEFAULT NULL AFTER `dept_id`");
}
if (!hasIndex($db, 'vision_mission', 'uk_vm_batch')) {
    $db->query("ALTER TABLE `vision_mission` ADD UNIQUE KEY `uk_vm_batch` (`batch_id`)");
}
if (!hasConstraint($db, 'vision_mission', 'fk_vm_batch')) {
    $db->query("ALTER TABLE `vision_mission` ADD CONSTRAINT `fk_vm_batch` FOREIGN KEY (`batch_id`) REFERENCES `student_batches` (`id`) ON DELETE CASCADE ON UPDATE CASCADE");
}
if (hasIndex($db, 'vision_mission', 'uk_dept_effective_year')) {
    // Allow multiple batches of the same dept_id and effective_from_year
    $db->query("ALTER TABLE `vision_mission` DROP INDEX `uk_dept_effective_year`");
}

// 3b. po_pso: add unique key on (batch_id, code) + fk_popso_reg
if (!hasIndex($db, 'po_pso', 'uk_popso_batch_code')) {
    $db->query("ALTER TABLE `po_pso` ADD UNIQUE KEY `uk_popso_batch_code` (`batch_id`, `code`)");
}
if (hasIndex($db, 'po_pso', 'regulation')) {
    // Drop legacy (acad_year, regulation, specid, code) unique key so multiple batches under same regulation don't collide
    $db->query("ALTER TABLE `po_pso` DROP INDEX `regulation`");
}
if (!hasConstraint($db, 'po_pso', 'fk_popso_reg')) {
    $db->query("ALTER TABLE `po_pso` ADD CONSTRAINT `fk_popso_reg` FOREIGN KEY (`reg_id`) REFERENCES `regulations` (`id`) ON DELETE SET NULL ON UPDATE CASCADE");
}

// 3c. curriculum_co_po_mapping: add batch_id + FK
if (!hasColumn($db, 'curriculum_co_po_mapping', 'batch_id')) {
    $db->query("ALTER TABLE `curriculum_co_po_mapping` ADD COLUMN `batch_id` INT DEFAULT NULL AFTER `id`");
}
if (!hasIndex($db, 'curriculum_co_po_mapping', 'idx_ccpm_batch')) {
    $db->query("ALTER TABLE `curriculum_co_po_mapping` ADD KEY `idx_ccpm_batch` (`batch_id`)");
}
if (!hasConstraint($db, 'curriculum_co_po_mapping', 'fk_ccpm_batch')) {
    $db->query("ALTER TABLE `curriculum_co_po_mapping` ADD CONSTRAINT `fk_ccpm_batch` FOREIGN KEY (`batch_id`) REFERENCES `student_batches` (`id`) ON DELETE CASCADE ON UPDATE CASCADE");
}

echo "Schema updates applied.\n\n";

// ====================================================================
// 4. Transactional Data Migration
// ====================================================================
$db->begin_transaction();
try {
    // 4a. Backfill vision_mission per batch
    $vmInserted = 0;
    $insVm = $db->prepare("
        INSERT IGNORE INTO `vision_mission` (`dept_id`, `batch_id`, `effective_from_year`, `vision_statement`, `mission_statements`, `is_active`)
        VALUES (?, ?, ?, ?, ?, 1)
    ");
    foreach ($allBatches as $b) {
        $did = (int)$b['dept_id'];
        if (!isset($vmMasters[$did])) {
            continue;
        }
        $bid = (int)$b['id'];
        $adm = (int)$b['admission_year'];
        $vText = $vmMasters[$did]['vision_statement'];
        $mJson = $vmMasters[$did]['mission_statements'];
        $insVm->bind_param('iiiss', $did, $bid, $adm, $vText, $mJson);
        $insVm->execute();
        if ($insVm->affected_rows > 0) {
            $vmInserted++;
        }
    }
    $insVm->close();

    // 4b. Backfill peos per B.Tech batch
    $peoInserted = 0;
    $chkPeo = $db->prepare("SELECT COUNT(*) FROM `peos` WHERE `batch_id` = ?");
    $insPeo = $db->prepare("
        INSERT INTO `peos` (`dept_id`, `program_id`, `spec_id`, `batch_id`, `peo_code`, `peo_title`, `peo_description`, `target_score`, `effective_from_year`, `sort_order`, `is_active`)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
    ");
    foreach ($btechBatches as $b) {
        $bid = (int)$b['id'];
        $chkPeo->bind_param('i', $bid);
        $chkPeo->execute();
        if ((int)$chkPeo->get_result()->fetch_row()[0] > 0) {
            continue;
        }
        $did = (int)$b['dept_id'];
        $pid = (int)$b['program_id'];
        $sid = (int)$b['spec_id'];
        $adm = (int)$b['admission_year'];
        foreach ($peoMasters[$did] ?? [] as $pm) {
            $code = $pm['peo_code'];
            $title = $pm['peo_title'];
            $desc = $pm['peo_description'];
            $target = (float)$pm['target_score'];
            $sort = (int)$pm['sort_order'];
            $insPeo->bind_param('iiiisssdii', $did, $pid, $sid, $bid, $code, $title, $desc, $target, $adm, $sort);
            $insPeo->execute();
            $peoInserted++;
        }
    }
    $chkPeo->close();
    $insPeo->close();

    // 4c. Backfill po_pso per B.Tech batch
    $poInserted = 0;
    $insPo = $db->prepare("
        INSERT IGNORE INTO `po_pso` (`acad_year`, `regulation`, `specid`, `batch_id`, `po_pso`, `orderid`, `code`, `description`, `reg_id`, `target_score`, `effective_from_year`)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    foreach ($btechBatches as $b) {
        $bid = (int)$b['id'];
        $sid = (int)$b['spec_id'];
        $rid = (int)$b['regulation_id'];
        $regLabel = $b['regulation'];
        $adm = (int)$b['admission_year'];
        $ayLabel = $b['batch_name'];
        $tpl = ($adm >= 2026) ? ($poTemplate2026[$sid] ?? []) : ($poTemplatePre2026[$sid] ?? []);
        foreach ($tpl as $pt) {
            $type = $pt['po_pso'];
            $ord = (int)$pt['orderid'];
            $code = $pt['code'];
            $desc = $pt['description'];
            $target = (float)$pt['target_score'];
            $insPo->bind_param('ssiisissidi', $ayLabel, $regLabel, $sid, $bid, $type, $ord, $code, $desc, $rid, $target, $adm);
            $insPo->execute();
            if ($insPo->affected_rows > 0) {
                $poInserted++;
            }
        }
    }
    $insPo->close();

    // Build lookup map: (batch_id, code) -> new batch po_pso.id
    $batchPoLookup = [];
    $bpRes = $db->query("SELECT id, batch_id, code FROM `po_pso` WHERE `batch_id` IS NOT NULL");
    while ($r = $bpRes->fetch_assoc()) {
        $batchPoLookup[(int)$r['batch_id'] . '|' . $r['code']] = (int)$r['id'];
    }

    // 4d. Deduplicate & repoint subject-level co_po_mapping
    $copoDeletedDups = 0;
    if (!empty($copoDupIds)) {
        $delCpm = $db->prepare("DELETE FROM `co_po_mapping` WHERE `id` = ?");
        foreach ($copoDupIds as $dupId) {
            $delCpm->bind_param('i', $dupId);
            $delCpm->execute();
            $copoDeletedDups += $delCpm->affected_rows;
        }
        $delCpm->close();
    }

    $copoRepointed = 0;
    $updCpm = $db->prepare("UPDATE `co_po_mapping` SET `po_id` = ? WHERE `id` = ?");
    foreach ($copoDedupKeep as $r) {
        $targetKey = (int)$r['batch_id'] . '|' . $r['po_code'];
        if (!isset($batchPoLookup[$targetKey])) {
            throw new RuntimeException("Missing batch PO for key {$targetKey} (co_po_mapping.id={$r['id']})");
        }
        $newPoId = $batchPoLookup[$targetKey];
        if ((int)$r['po_id'] !== $newPoId) {
            $rowId = (int)$r['id'];
            $updCpm->bind_param('ii', $newPoId, $rowId);
            $updCpm->execute();
            $copoRepointed++;
        }
    }
    $updCpm->close();

    // 4e. Repoint curriculum_co_po_mapping to batch_id + batch po_id
    $ccopoRepointed = 0;
    $updCcpm = $db->prepare("UPDATE `curriculum_co_po_mapping` SET `batch_id` = ?, `po_id` = ? WHERE `id` = ?");
    foreach ($ccopoRows as $r) {
        $regSpecKey = (int)$r['curr_reg_id'] . '|' . (int)$r['curr_spec_id'];
        $matchingBatches = $batchesByRegSpec[$regSpecKey] ?? [];
        if (empty($matchingBatches)) {
            continue;
        }
        // Assign to the first (primary) batch for this regulation+spec (e.g. 2026-2030 for R26)
        $targetBatchId = (int)$matchingBatches[0]['id'];
        $poKey = $targetBatchId . '|' . $r['po_code'];
        if (!isset($batchPoLookup[$poKey])) {
            throw new RuntimeException("Missing batch PO for curriculum mapping key {$poKey} (id={$r['id']})");
        }
        $newPoId = $batchPoLookup[$poKey];
        $rowId = (int)$r['id'];
        $updCcpm->bind_param('iii', $targetBatchId, $newPoId, $rowId);
        $updCcpm->execute();
        $ccopoRepointed++;
    }
    $updCcpm->close();

    $db->commit();

    echo "====================================================================\n";
    echo " MIGRATION APPLIED SUCCESSFULLY\n";
    echo "====================================================================\n";
    echo "  vision_mission batch rows inserted   : {$vmInserted}\n";
    echo "  peos batch rows inserted             : {$peoInserted}\n";
    echo "  po_pso batch rows inserted           : {$poInserted}\n";
    echo "  co_po_mapping duplicate rows removed : {$copoDeletedDups}\n";
    echo "  co_po_mapping rows repointed         : {$copoRepointed}\n";
    echo "  curriculum_co_po_mapping repointed   : {$ccopoRepointed}\n";
    echo "  Legacy master rows preserved intact  : YES\n";
    echo "====================================================================\n";
} catch (Throwable $e) {
    $db->rollback();
    fwrite(STDERR, "ERROR (rolled back cleanly): " . $e->getMessage() . "\n");
    exit(1);
} finally {
    $db->close();
}
