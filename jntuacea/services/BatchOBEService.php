<?php
declare(strict_types=1);

namespace Services;

require_once __DIR__ . '/../dbcredentials.class.php';
require_once __DIR__ . '/../logs.class.php';

/**
 * Class BatchOBEService
 *
 * Enterprise service for Master OBE Architecture and Cohort Inheritance:
 * - Master Vision & Mission (Institution / Department Level)
 * - Master Program Educational Objectives (PEOs)
 * - Master Program Outcomes & PSOs (po_pso table)
 * - Master PEO-to-Mission Articulation Matrix
 * - Master PO/PSO-to-PEO Articulation Matrix
 * - Automatic Cohort Inheritance: Batches inherit master standards by Department & Admission Year
 * - Cohort-Specific Target Overrides (batch_peo_targets)
 * - Multi-tier Macro Attainment Rollup & Backtracking
 */
class BatchOBEService extends \DBCredentials
{
    private static ?self $instance = null;

    public function __construct()
    {
        parent::__construct();
    }

    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    // ==========================================
    // 1. Batch Management
    // ==========================================

    /**
     * Get all student cohorts/batches with optional program / specialization filter.
     */
    public function getBatches(?int $programId = null, bool $activeOnly = false, ?int $specId = null): array
    {
        $sql = "SELECT b.id, b.program_id, b.spec_id, b.regulation_id, b.batch_name, 
                       b.admission_year, b.graduation_year, b.is_active, b.created_at,
                       p.program_code, p.prog_shortname, p.prog_fullname,
                       s.spec_code, s.spec_shortname, s.spec_fullname, s.dept_id,
                       r.regulation,
                       (SELECT COUNT(*) FROM classes c WHERE c.batch_id = b.id) AS classes_count
                FROM student_batches b
                LEFT JOIN programs p ON b.program_id = p.id
                LEFT JOIN specialization s ON b.spec_id = s.id
                LEFT JOIN regulations r ON b.regulation_id = r.id
                WHERE 1=1";
        
        $params = [];
        $types = "";

        if ($programId !== null && $programId > 0) {
            $sql .= " AND b.program_id = ?";
            $params[] = $programId;
            $types .= "i";
        }

        if ($specId !== null && $specId > 0) {
            $sql .= " AND b.spec_id = ?";
            $params[] = $specId;
            $types .= "i";
        }

        if ($activeOnly) {
            $sql .= " AND b.is_active = 1";
        }

        $sql .= " ORDER BY b.admission_year DESC, p.id ASC, s.spec_code ASC, b.id DESC";

        $stmt = $this->conn->prepare($sql);
        if (!empty($params)) {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        $res = $stmt->get_result();

        $batches = [];
        $batchIds = [];
        while ($row = $res->fetch_assoc()) {
            $row['sections'] = [];
            $row['sections_label'] = '';
            $batches[] = $row;
            $batchIds[] = (int)$row['id'];
        }

        if (!empty($batchIds)) {
            $in = implode(',', array_fill(0, count($batchIds), '?'));
            $secStmt = $this->conn->prepare("
                SELECT batch_id, section
                FROM student_batch_sections
                WHERE batch_id IN ($in) AND is_active = 1
                ORDER BY (section = '') DESC, section ASC
            ");
            $secTypes = str_repeat('i', count($batchIds));
            $secStmt->bind_param($secTypes, ...$batchIds);
            $secStmt->execute();
            $secRes = $secStmt->get_result();
            $secMap = [];
            while ($sr = $secRes->fetch_assoc()) {
                $secMap[(int)$sr['batch_id']][] = $sr['section'];
            }
            $secStmt->close();

            foreach ($batches as &$b) {
                $secs = $secMap[(int)$b['id']] ?? [];
                $b['sections'] = $secs;
                $labels = array_map(static fn($s) => ($s === '') ? 'Regular' : $s, $secs);
                $b['sections_label'] = implode(', ', $labels);
            }
            unset($b);
        }

        return $batches;
    }

    /**
     * Get a single batch by ID.
     */
    public function getBatchById(int $batchId): ?array
    {
        $stmt = $this->conn->prepare("
            SELECT b.*, p.prog_shortname, p.prog_fullname,
                   s.spec_code, s.spec_shortname, s.spec_fullname, s.dept_id,
                   r.regulation 
            FROM student_batches b
            LEFT JOIN programs p ON b.program_id = p.id
            LEFT JOIN specialization s ON b.spec_id = s.id
            LEFT JOIN regulations r ON b.regulation_id = r.id
            WHERE b.id = ? LIMIT 1
        ");
        $stmt->bind_param("i", $batchId);
        $stmt->execute();
        $res = $stmt->get_result();
        $row = $res->fetch_assoc() ?: null;
        if ($row) {
            $row['sections'] = $this->getBatchSections($batchId);
        }
        return $row;
    }

    /**
     * Get configured active sections for a batch.
     */
    public function getBatchSections(int $batchId): array
    {
        if ($batchId <= 0) {
            return [];
        }
        $stmt = $this->conn->prepare("
            SELECT section
            FROM student_batch_sections
            WHERE batch_id = ? AND is_active = 1
            ORDER BY (section = '') DESC, section ASC
        ");
        $stmt->bind_param("i", $batchId);
        $stmt->execute();
        $res = $stmt->get_result();
        $sections = [];
        while ($r = $res->fetch_assoc()) {
            $sections[] = $r['section'];
        }
        $stmt->close();
        return $sections;
    }

    /**
     * Replace/sync configured sections for a batch.
     */
    public function saveBatchSections(int $batchId, array $sections, int $userId): array
    {
        if ($batchId <= 0) {
            return ['status' => 0, 'err' => 'Invalid batch ID.'];
        }

        $clean = [];
        foreach ($sections as $sec) {
            $s = strtoupper(trim((string)$sec));
            if ($s === 'REGULAR' || $s === 'DEFAULT') {
                $s = '';
            }
            if (strlen($s) > 10) {
                $s = substr($s, 0, 10);
            }
            $clean[$s] = true;
        }
        $uniqueSections = array_keys($clean);
        if (empty($uniqueSections)) {
            $uniqueSections = [''];
        }

        $this->conn->begin_transaction();
        try {
            $del = $this->conn->prepare("DELETE FROM student_batch_sections WHERE batch_id = ?");
            $del->bind_param("i", $batchId);
            $del->execute();
            $del->close();

            $ins = $this->conn->prepare("INSERT INTO student_batch_sections (batch_id, section, is_active) VALUES (?, ?, 1)");
            foreach ($uniqueSections as $sec) {
                $ins->bind_param("is", $batchId, $sec);
                $ins->execute();
            }
            $ins->close();

            $this->conn->commit();
            $label = implode(', ', array_map(static fn($s) => $s === '' ? 'Regular' : $s, $uniqueSections));
            $this->dbActivityLog($userId, "SAVE_BATCH_SECTIONS", "Updated sections for batch ID $batchId: $label", "superadmin", "BATCH", (string)$batchId);
            return ['status' => 1, 'sections' => $uniqueSections, 'msg' => 'Batch sections saved.'];
        } catch (\Throwable $e) {
            $this->conn->rollback();
            return ['status' => 0, 'err' => 'Failed to save batch sections: ' . $e->getMessage()];
        }
    }

    /**
     * Parse section string / checkboxes into a normalized array of section codes.
     */
    public static function parseSectionsInput($rawSections, string $extraCsv = ''): array
    {
        $list = is_array($rawSections) ? $rawSections : [];
        if (trim($extraCsv) !== '') {
            foreach (explode(',', $extraCsv) as $part) {
                $p = trim($part);
                if ($p !== '') {
                    $list[] = $p;
                }
            }
        }
        return $list;
    }

    /**
     * Create a new specialization-level student batch cohort.
     */
    public function createBatch(array $data, int $userId): array
    {
        $specId = (int)($data['spec_id'] ?? 0);
        $programId = (int)($data['program_id'] ?? 0);
        $regulationId = (int)($data['regulation_id'] ?? 0);
        $batchName = trim($data['batch_name'] ?? '');
        $admissionYear = (int)($data['admission_year'] ?? 0);
        $graduationYear = (int)($data['graduation_year'] ?? 0);
        $isActive = isset($data['is_active']) ? (int)$data['is_active'] : 1;

        if ($specId > 0) {
            $spStmt = $this->conn->prepare("SELECT prog_id FROM specialization WHERE id = ? LIMIT 1");
            $spStmt->bind_param("i", $specId);
            $spStmt->execute();
            $spRow = $spStmt->get_result()->fetch_assoc();
            $spStmt->close();
            if (!$spRow) {
                return ['status' => 0, 'err' => 'Selected specialization was not found.'];
            }
            $programId = (int)$spRow['prog_id'];
        }

        if ($specId <= 0 || $programId <= 0 || $regulationId <= 0 || empty($batchName) || $admissionYear <= 0 || $graduationYear <= 0) {
            return ['status' => 0, 'err' => 'All batch parameters (Specialization, Regulation, Batch Name, Admission Year, Graduation Year) are required.'];
        }

        if ($graduationYear <= $admissionYear) {
            return ['status' => 0, 'err' => 'Graduation year must be greater than admission year.'];
        }

        $stmt = $this->conn->prepare("
            INSERT INTO student_batches (program_id, spec_id, regulation_id, batch_name, admission_year, graduation_year, is_active)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->bind_param("iiisiii", $programId, $specId, $regulationId, $batchName, $admissionYear, $graduationYear, $isActive);

        if ($stmt->execute()) {
            $batchId = $this->conn->insert_id;
            $sections = self::parseSectionsInput($data['sections'] ?? [], (string)($data['extra_sections'] ?? ''));
            $this->saveBatchSections($batchId, $sections, $userId);

            $carryMsg = '';
            if (!empty($data['carry_forward']) && is_array($data['carry_forward'])) {
                $sourceBatchId = !empty($data['source_batch_id']) ? (int)$data['source_batch_id'] : null;
                $cfRes = $this->carryForwardBatchOBE($batchId, $sourceBatchId, $data['carry_forward'], $userId);
                if (!empty($cfRes['summary'])) {
                    $carryMsg = ' ' . $cfRes['summary'];
                }
            }

            $this->logs->actLog($userId, "CREATE_BATCH", "Created student batch: $batchName (Spec ID: $specId, ID: $batchId)");
            $this->dbActivityLog($userId, "CREATE_BATCH", "Created student batch: $batchName (Spec ID: $specId, ID: $batchId)", "superadmin", "BATCH", (string)$batchId);
            return ['status' => 1, 'batch_id' => $batchId, 'msg' => 'Student batch created successfully.' . $carryMsg];
        }

        return ['status' => 0, 'err' => $this->conn->error ?: 'Failed to create student batch.'];
    }

    /**
     * Update an existing specialization-level batch.
     */
    public function updateBatch(int $batchId, array $data, int $userId): array
    {
        $specId = (int)($data['spec_id'] ?? 0);
        $programId = (int)($data['program_id'] ?? 0);
        $regulationId = (int)($data['regulation_id'] ?? 0);
        $batchName = trim($data['batch_name'] ?? '');
        $admissionYear = (int)($data['admission_year'] ?? 0);
        $graduationYear = (int)($data['graduation_year'] ?? 0);
        $isActive = isset($data['is_active']) ? (int)$data['is_active'] : 1;

        if ($specId > 0) {
            $spStmt = $this->conn->prepare("SELECT prog_id FROM specialization WHERE id = ? LIMIT 1");
            $spStmt->bind_param("i", $specId);
            $spStmt->execute();
            $spRow = $spStmt->get_result()->fetch_assoc();
            $spStmt->close();
            if ($spRow) {
                $programId = (int)$spRow['prog_id'];
            }
        }

        if ($batchId <= 0 || $specId <= 0 || $programId <= 0 || $regulationId <= 0 || empty($batchName) || $admissionYear <= 0 || $graduationYear <= 0) {
            return ['status' => 0, 'err' => 'All batch parameters are required.'];
        }

        $stmt = $this->conn->prepare("
            UPDATE student_batches 
            SET program_id = ?, spec_id = ?, regulation_id = ?, batch_name = ?, admission_year = ?, graduation_year = ?, is_active = ?
            WHERE id = ?
        ");
        $stmt->bind_param("iiisiiii", $programId, $specId, $regulationId, $batchName, $admissionYear, $graduationYear, $isActive, $batchId);

        if ($stmt->execute()) {
            if (array_key_exists('sections', $data) || array_key_exists('extra_sections', $data)) {
                $sections = self::parseSectionsInput($data['sections'] ?? [], (string)($data['extra_sections'] ?? ''));
                $this->saveBatchSections($batchId, $sections, $userId);
            }
            $this->logs->actLog($userId, "UPDATE_BATCH", "Updated student batch ID: $batchId ($batchName)");
            $this->dbActivityLog($userId, "UPDATE_BATCH", "Updated student batch ID: $batchId ($batchName)", "superadmin", "BATCH", (string)$batchId);
            return ['status' => 1, 'msg' => 'Student batch updated successfully.'];
        }

        return ['status' => 0, 'err' => $this->conn->error ?: 'Failed to update student batch.'];
    }

    /**
     * Bulk create specialization batches + sections for a program cohort.
     * $specConfigs = [ spec_id => ['sections' => [...], 'extra_sections' => '...'] ]
     */
    public function bulkCreateBatchesForProgram(int $programId, int $regulationId, string $batchName, int $admissionYear, int $graduationYear, array $specConfigs, int $userId, int $isActive = 1, array $carryForward = []): array
    {
        $batchName = trim($batchName);
        if ($programId <= 0 || $regulationId <= 0 || empty($batchName) || $admissionYear <= 0 || $graduationYear <= 0) {
            return ['status' => 0, 'err' => 'Program, Regulation, Batch Name, Admission Year, and Graduation Year are required.'];
        }
        if ($graduationYear <= $admissionYear) {
            return ['status' => 0, 'err' => 'Graduation year must be greater than admission year.'];
        }
        if (empty($specConfigs)) {
            return ['status' => 0, 'err' => 'Please select at least one specialization.'];
        }

        $created = 0;
        $skipped = 0;
        foreach ($specConfigs as $specId => $cfg) {
            $specId = (int)$specId;
            if ($specId <= 0) {
                continue;
            }
            $chk = $this->conn->prepare("SELECT id FROM student_batches WHERE spec_id = ? AND batch_name = ? LIMIT 1");
            $chk->bind_param("is", $specId, $batchName);
            $chk->execute();
            $exists = $chk->get_result()->fetch_assoc();
            $chk->close();
            if ($exists) {
                $skipped++;
                continue;
            }

            $res = $this->createBatch([
                'program_id' => $programId,
                'spec_id' => $specId,
                'regulation_id' => $regulationId,
                'batch_name' => $batchName,
                'admission_year' => $admissionYear,
                'graduation_year' => $graduationYear,
                'is_active' => $isActive,
                'sections' => $cfg['sections'] ?? [],
                'extra_sections' => $cfg['extra_sections'] ?? '',
                'carry_forward' => $carryForward,
            ], $userId);
            if ($res['status'] === 1) {
                $created++;
            } else {
                return ['status' => 0, 'err' => $res['err'] ?? 'Bulk batch creation failed.'];
            }
        }

        return ['status' => 1, 'created' => $created, 'skipped' => $skipped, 'msg' => "Created $created specialization batch(es)" . ($skipped > 0 ? " ($skipped already existed)." : '.')];
    }

    /**
     * Selectively carry forward OBE standards and articulation matrices from a prior batch
     * (or department master fallback) onto a newly created batch.
     */
    public function carryForwardBatchOBE(int $newBatchId, ?int $sourceBatchId, array $options, int $userId): array
    {
        $batch = $this->getBatchById($newBatchId);
        if (!$batch) {
            return ['status' => 0, 'err' => 'Target batch not found.'];
        }

        $specId = (int)$batch['spec_id'];
        $deptId = (int)($batch['dept_id'] ?? 0);
        $progId = (int)$batch['program_id'];
        $regId = (int)$batch['regulation_id'];
        $admYear = (int)$batch['admission_year'];
        $regLabel = (string)($batch['regulation'] ?? '');
        $batchName = (string)($batch['batch_name'] ?? '');

        if ($sourceBatchId === null || $sourceBatchId <= 0) {
            $srcStmt = $this->conn->prepare("
                SELECT id FROM student_batches
                WHERE spec_id = ? AND id <> ?
                ORDER BY admission_year DESC, id DESC
                LIMIT 1
            ");
            $srcStmt->bind_param("ii", $specId, $newBatchId);
            $srcStmt->execute();
            $srcRow = $srcStmt->get_result()->fetch_assoc();
            $srcStmt->close();
            $sourceBatchId = $srcRow ? (int)$srcRow['id'] : 0;
        }

        $sourceBatch = ($sourceBatchId > 0) ? $this->getBatchById($sourceBatchId) : null;
        $carryVm = !empty($options['vision_mission']);
        $carryPeos = !empty($options['peos']);
        $carryPos = !empty($options['po_pso']);
        $carryMatrices = !empty($options['matrices']);
        $carryCurrMatrix = !empty($options['curriculum_matrix']);

        $counts = ['vm' => 0, 'peos' => 0, 'pos' => 0, 'peo_mission' => 0, 'po_peo' => 0, 'curr_map' => 0];
        $peoIdMap = [];
        $poIdMap = [];

        // 1. Vision & Mission
        if ($carryVm && $deptId > 0) {
            $srcVm = ($sourceBatchId > 0)
                ? $this->getBatchVisionMission($sourceBatchId, $deptId)
                : $this->getMasterVisionMission($deptId, $admYear);
            if (!empty($srcVm['vision_statement'])) {
                $insVm = $this->conn->prepare("
                    INSERT IGNORE INTO vision_mission (dept_id, batch_id, effective_from_year, vision_statement, mission_statements, created_by, is_active)
                    VALUES (?, ?, ?, ?, ?, ?, 1)
                ");
                $vText = (string)$srcVm['vision_statement'];
                $mJson = (string)$srcVm['mission_statements'];
                $insVm->bind_param("iiissi", $deptId, $newBatchId, $admYear, $vText, $mJson, $userId);
                $insVm->execute();
                if ($insVm->affected_rows > 0) {
                    $counts['vm'] = 1;
                }
                $insVm->close();
            }
        }

        // 2. PEOs
        if ($carryPeos && $deptId > 0) {
            $srcPeos = ($sourceBatchId > 0)
                ? $this->getBatchPEOs($sourceBatchId, $deptId)
                : $this->getMasterPEOs($deptId, $progId, $admYear, $specId, null);
            if (!empty($srcPeos)) {
                $insPeo = $this->conn->prepare("
                    INSERT INTO peos (dept_id, program_id, spec_id, batch_id, peo_code, peo_title, peo_description, target_score, effective_from_year, sort_order, is_active)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
                ");
                foreach ($srcPeos as $p) {
                    $oldPeoId = (int)$p['id'];
                    $code = (string)$p['peo_code'];
                    $title = $p['peo_title'] ?? null;
                    $desc = (string)$p['peo_description'];
                    $target = (float)$p['target_score'];
                    $sort = (int)$p['sort_order'];
                    $insPeo->bind_param("iiiisssdii", $deptId, $progId, $specId, $newBatchId, $code, $title, $desc, $target, $admYear, $sort);
                    if ($insPeo->execute()) {
                        $peoIdMap[$oldPeoId] = (int)$this->conn->insert_id;
                        $counts['peos']++;
                    }
                }
                $insPeo->close();
            }
        }

        // 3. POs & PSOs
        if ($carryPos && $sourceBatchId > 0) {
            $srcPoStmt = $this->conn->prepare("
                SELECT id, po_pso, orderid, code, description, target_score
                FROM po_pso
                WHERE batch_id = ?
                ORDER BY po_pso ASC, orderid ASC, code ASC
            ");
            $srcPoStmt->bind_param("i", $sourceBatchId);
            $srcPoStmt->execute();
            $srcPos = $srcPoStmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $srcPoStmt->close();

            if (!empty($srcPos)) {
                $insPo = $this->conn->prepare("
                    INSERT IGNORE INTO po_pso (acad_year, regulation, specid, batch_id, po_pso, orderid, code, description, reg_id, target_score, effective_from_year)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                foreach ($srcPos as $po) {
                    $oldPoId = (int)$po['id'];
                    $type = (string)$po['po_pso'];
                    $ord = (int)$po['orderid'];
                    $code = (string)$po['code'];
                    $desc = (string)$po['description'];
                    $target = (float)$po['target_score'];
                    $insPo->bind_param("ssiisissidi", $batchName, $regLabel, $specId, $newBatchId, $type, $ord, $code, $desc, $regId, $target, $admYear);
                    if ($insPo->execute() && $insPo->affected_rows > 0) {
                        $poIdMap[$oldPoId] = (int)$this->conn->insert_id;
                        $counts['pos']++;
                    }
                }
                $insPo->close();
            }
        }

        // 4. PEO->Mission & PO->PEO Matrices
        if ($carryMatrices && !empty($peoIdMap)) {
            if ($carryVm) {
                $oldPeoIds = array_keys($peoIdMap);
                $in = implode(',', array_fill(0, count($oldPeoIds), '?'));
                $pmStmt = $this->conn->prepare("SELECT peo_id, mission_key, correlation_level FROM peo_mission_mapping WHERE peo_id IN ($in)");
                $pmTypes = str_repeat('i', count($oldPeoIds));
                $pmStmt->bind_param($pmTypes, ...$oldPeoIds);
                $pmStmt->execute();
                $pmRows = $pmStmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $pmStmt->close();

                if (!empty($pmRows)) {
                    $insPm = $this->conn->prepare("INSERT IGNORE INTO peo_mission_mapping (peo_id, mission_key, correlation_level) VALUES (?, ?, ?)");
                    foreach ($pmRows as $r) {
                        $newPeoId = $peoIdMap[(int)$r['peo_id']] ?? 0;
                        if ($newPeoId > 0) {
                            $mKey = (string)$r['mission_key'];
                            $corr = (int)$r['correlation_level'];
                            $insPm->bind_param("isi", $newPeoId, $mKey, $corr);
                            $insPm->execute();
                            $counts['peo_mission'] += $insPm->affected_rows;
                        }
                    }
                    $insPm->close();
                }
            }

            if ($carryPos && !empty($poIdMap)) {
                $oldPoIds = array_keys($poIdMap);
                $in = implode(',', array_fill(0, count($oldPoIds), '?'));
                $ppStmt = $this->conn->prepare("SELECT po_pso_id, peo_id, correlation_level FROM po_peo_mapping WHERE po_pso_id IN ($in)");
                $ppTypes = str_repeat('i', count($oldPoIds));
                $ppStmt->bind_param($ppTypes, ...$oldPoIds);
                $ppStmt->execute();
                $ppRows = $ppStmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $ppStmt->close();

                if (!empty($ppRows)) {
                    $insPp = $this->conn->prepare("INSERT IGNORE INTO po_peo_mapping (po_pso_id, peo_id, correlation_level) VALUES (?, ?, ?)");
                    foreach ($ppRows as $r) {
                        $newPoId = $poIdMap[(int)$r['po_pso_id']] ?? 0;
                        $newPeoId = $peoIdMap[(int)$r['peo_id']] ?? 0;
                        if ($newPoId > 0 && $newPeoId > 0) {
                            $corr = (int)$r['correlation_level'];
                            $insPp->bind_param("iii", $newPoId, $newPeoId, $corr);
                            $insPp->execute();
                            $counts['po_peo'] += $insPp->affected_rows;
                        }
                    }
                    $insPp->close();
                }
            }
        }

        // 5. Curriculum CO->PO Matrix (when POs carried forward and same regulation)
        if ($carryCurrMatrix && $carryPos && !empty($poIdMap) && $sourceBatch && (int)$sourceBatch['regulation_id'] === $regId) {
            $ccStmt = $this->conn->prepare("SELECT curr_co_id, po_id, weightage FROM curriculum_co_po_mapping WHERE batch_id = ?");
            $ccStmt->bind_param("i", $sourceBatchId);
            $ccStmt->execute();
            $ccRows = $ccStmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $ccStmt->close();

            if (!empty($ccRows)) {
                $insCc = $this->conn->prepare("INSERT IGNORE INTO curriculum_co_po_mapping (batch_id, curr_co_id, po_id, weightage) VALUES (?, ?, ?, ?)");
                foreach ($ccRows as $r) {
                    $newPoId = $poIdMap[(int)$r['po_id']] ?? 0;
                    if ($newPoId > 0) {
                        $currCoId = (int)$r['curr_co_id'];
                        $w = (float)$r['weightage'];
                        $insCc->bind_param("iiid", $newBatchId, $currCoId, $newPoId, $w);
                        $insCc->execute();
                        $counts['curr_map'] += $insCc->affected_rows;
                    }
                }
                $insCc->close();
            }
        }

        $parts = [];
        if ($counts['vm'] > 0) $parts[] = 'Vision/Mission';
        if ($counts['peos'] > 0) $parts[] = $counts['peos'] . ' PEOs';
        if ($counts['pos'] > 0) $parts[] = $counts['pos'] . ' PO/PSOs';
        if ($counts['peo_mission'] + $counts['po_peo'] > 0) $parts[] = 'PEO/PO Matrices';
        if ($counts['curr_map'] > 0) $parts[] = $counts['curr_map'] . ' Curriculum CO-PO links';
        $summary = !empty($parts) ? ('Carried forward: ' . implode(', ', $parts) . '.') : '';

        return ['status' => 1, 'counts' => $counts, 'summary' => $summary];
    }

    // ==========================================
    // 2. Master Vision & Mission Management & Inheritance
    // ==========================================

    /**
     * Fetch master Vision & Mission for a department or institution.
     */
    public function getMasterVisionMission(?int $deptId = null, ?int $effectiveYear = null): array
    {
        $sql = "SELECT * FROM vision_mission WHERE batch_id IS NULL AND ";
        $params = [];
        $types = "";

        if ($deptId !== null && $deptId > 0) {
            $sql .= "dept_id = ?";
            $params[] = $deptId;
            $types .= "i";
        } else {
            $sql .= "dept_id IS NULL";
        }

        if ($effectiveYear !== null && $effectiveYear > 0) {
            $sql .= " AND effective_from_year <= ?";
            $params[] = $effectiveYear;
            $types .= "i";
        }

        $sql .= " AND is_active = 1 ORDER BY effective_from_year DESC LIMIT 1";

        $stmt = $this->conn->prepare($sql);
        if (!empty($params)) {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();

        if ($row) {
            $missions = json_decode($row['mission_statements'] ?? '', true);
            if (!is_array($missions)) {
                $missions = [];
            }
            $row['missions_parsed'] = $missions;
            return $row;
        }

        return [
            'id' => 0,
            'dept_id' => $deptId,
            'effective_from_year' => $effectiveYear ?: 2020,
            'vision_statement' => '',
            'mission_statements' => '[]',
            'missions_parsed' => [],
            'is_active' => 1
        ];
    }

    /**
     * Fetch inherited vision & mission for a batch and department.
     * Batches inherit department statements matching admission_year <= effective_from_year.
     */
    public function getBatchVisionMission(int $batchId, ?int $deptId = null): array
    {
        // 0. Direct batch-owned Vision & Mission snapshot
        if ($batchId > 0) {
            $bStmt = $this->conn->prepare("SELECT * FROM vision_mission WHERE batch_id = ? AND is_active = 1 LIMIT 1");
            $bStmt->bind_param("i", $batchId);
            $bStmt->execute();
            $bRow = $bStmt->get_result()->fetch_assoc();
            $bStmt->close();
            if ($bRow) {
                $missions = json_decode($bRow['mission_statements'] ?? '', true);
                $bRow['missions_parsed'] = is_array($missions) ? $missions : [];
                $bRow['inherited_from'] = 'batch';
                $bRow['is_batch_owned'] = true;
                return $bRow;
            }
        }

        $batch = $this->getBatchById($batchId);
        $admissionYear = $batch ? (int)$batch['admission_year'] : (int)date('Y');

        // 1. Fallback to Department master matching cohort entry year
        if ($deptId !== null && $deptId > 0) {
            $vm = $this->getMasterVisionMission($deptId, $admissionYear);
            if (!empty($vm['vision_statement'])) {
                $vm['inherited_from'] = 'department';
                $vm['batch_id'] = $batchId;
                return $vm;
            }
        }

        // 2. Fallback to Institutional level
        $vmInst = $this->getMasterVisionMission(null, $admissionYear);
        if (!empty($vmInst['vision_statement'])) {
            $vmInst['inherited_from'] = 'institution';
            $vmInst['batch_id'] = $batchId;
            return $vmInst;
        }

        return [
            'id' => 0,
            'batch_id' => $batchId,
            'dept_id' => $deptId,
            'effective_from_year' => $admissionYear,
            'vision_statement' => '',
            'mission_statements' => '[]',
            'missions_parsed' => [],
            'inherited_from' => 'none'
        ];
    }

    /**
     * Save Master Vision & Mission statements (stored once per Department / Institution).
     */
    public function saveMasterVisionMission(?int $deptId, string $vision, array $missions, int $userId, int $effectiveYear = 2020, ?int $batchId = null): array
    {
        $vision = trim($vision);
        if (empty($vision)) {
            return ['status' => 0, 'err' => 'Vision statement is required.'];
        }

        $cleanMissions = [];
        $i = 1;
        foreach ($missions as $m) {
            $stmtText = is_array($m) ? ($m['statement'] ?? $m['text'] ?? '') : (string)$m;
            $stmtText = trim($stmtText);
            if (!empty($stmtText)) {
                $code = (is_array($m) && !empty($m['code'])) ? $m['code'] : "M$i";
                $cleanMissions[$code] = $stmtText;
                $i++;
            }
        }

        if (empty($cleanMissions)) {
            return ['status' => 0, 'err' => 'At least one Mission statement is required.'];
        }

        $missionsJson = json_encode($cleanMissions, JSON_UNESCAPED_UNICODE);

        if ($deptId !== null && $deptId <= 0) {
            $deptId = null;
        }
        if ($batchId !== null && $batchId <= 0) {
            $batchId = null;
        }

        if ($batchId !== null) {
            $b = $this->getBatchById($batchId);
            if ($b) {
                $deptId = !empty($b['dept_id']) ? (int)$b['dept_id'] : $deptId;
                $effectiveYear = (int)$b['admission_year'];
            }
            $stmt = $this->conn->prepare("
                INSERT INTO vision_mission (dept_id, batch_id, effective_from_year, vision_statement, mission_statements, created_by, is_active)
                VALUES (?, ?, ?, ?, ?, ?, 1)
                ON DUPLICATE KEY UPDATE
                    vision_statement = VALUES(vision_statement),
                    mission_statements = VALUES(mission_statements),
                    is_active = 1,
                    updated_at = CURRENT_TIMESTAMP
            ");
            $stmt->bind_param("iiissi", $deptId, $batchId, $effectiveYear, $vision, $missionsJson, $userId);
            $scope = "Batch $batchId";
        } else {
            $chkSql = ($deptId !== null)
                ? "SELECT id FROM vision_mission WHERE dept_id = ? AND batch_id IS NULL AND effective_from_year = ? LIMIT 1"
                : "SELECT id FROM vision_mission WHERE dept_id IS NULL AND batch_id IS NULL AND effective_from_year = ? LIMIT 1";
            $chk = $this->conn->prepare($chkSql);
            if ($deptId !== null) {
                $chk->bind_param("ii", $deptId, $effectiveYear);
            } else {
                $chk->bind_param("i", $effectiveYear);
            }
            $chk->execute();
            $existing = $chk->get_result()->fetch_assoc();
            $chk->close();

            if ($existing) {
                $stmt = $this->conn->prepare("UPDATE vision_mission SET vision_statement = ?, mission_statements = ?, is_active = 1, updated_at = CURRENT_TIMESTAMP WHERE id = ?");
                $eid = (int)$existing['id'];
                $stmt->bind_param("ssi", $vision, $missionsJson, $eid);
            } else {
                $stmt = $this->conn->prepare("INSERT INTO vision_mission (dept_id, batch_id, effective_from_year, vision_statement, mission_statements, created_by, is_active) VALUES (?, NULL, ?, ?, ?, ?, 1)");
                $stmt->bind_param("iissi", $deptId, $effectiveYear, $vision, $missionsJson, $userId);
            }
            $scope = $deptId ? "Master Department $deptId" : "Master Institutional";
        }

        if ($stmt->execute()) {
            $this->logs->actLog($userId, "SAVE_VISION_MISSION", "Saved $scope Vision & Mission (Effective: $effectiveYear)");
            $this->dbActivityLog($userId, "SAVE_VISION_MISSION", "Saved $scope Vision & Mission (Effective: $effectiveYear)", "superadmin", "VISION_MISSION", (string)($batchId ?? $deptId ?? 0));
            return ['status' => 1, 'msg' => "$scope Vision & Mission saved successfully."];
        }

        return ['status' => 0, 'err' => $this->conn->error ?: 'Failed to save Vision & Mission.'];
    }

    // ==========================================
    // 3. Master PEOs & Cohort Inheritance
    // ==========================================

    /**
     * Get PEOs for a department / program / specialization / batch.
     * When $batchId is provided and batch-specific PEOs exist, those are returned directly;
     * otherwise falls back to specialization/department master PEOs.
     */
    public function getMasterPEOs(int $deptId, ?int $programId = null, ?int $effectiveYear = null, ?int $specId = null, ?int $batchId = null): array
    {
        if ($batchId !== null && $batchId > 0) {
            $bStmt = $this->conn->prepare("
                SELECT p.*, d.dept_shortname, pr.prog_shortname, sp.spec_shortname
                FROM peos p
                LEFT JOIN departments d ON p.dept_id = d.id
                LEFT JOIN programs pr ON p.program_id = pr.id
                LEFT JOIN specialization sp ON p.spec_id = sp.id
                WHERE p.batch_id = ? AND p.is_active = 1
                ORDER BY p.sort_order ASC, p.peo_code ASC
            ");
            $bStmt->bind_param("i", $batchId);
            $bStmt->execute();
            $bRows = $bStmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $bStmt->close();
            if (!empty($bRows)) {
                return $bRows;
            }
        }

        $sql = "SELECT p.*, d.dept_shortname, pr.prog_shortname, sp.spec_shortname 
                FROM peos p
                LEFT JOIN departments d ON p.dept_id = d.id
                LEFT JOIN programs pr ON p.program_id = pr.id
                LEFT JOIN specialization sp ON p.spec_id = sp.id
                WHERE p.dept_id = ? AND p.batch_id IS NULL AND p.is_active = 1";
        
        $params = [$deptId];
        $types = "i";

        if ($specId !== null && $specId > 0) {
            $sql .= " AND (p.spec_id = ? OR p.spec_id IS NULL)";
            $params[] = $specId;
            $types .= "i";
        }

        if ($programId !== null && $programId > 0) {
            $sql .= " AND (p.program_id = ? OR p.program_id IS NULL)";
            $params[] = $programId;
            $types .= "i";
        }

        if ($effectiveYear !== null && $effectiveYear > 0) {
            $sql .= " AND p.effective_from_year <= ?";
            $params[] = $effectiveYear;
            $types .= "i";
        }

        $sql .= " ORDER BY (p.spec_id IS NULL) ASC, p.sort_order ASC, p.peo_code ASC";

        $stmt = $this->conn->prepare($sql);
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $res = $stmt->get_result();

        $peos = [];
        while ($row = $res->fetch_assoc()) {
            $peos[] = $row;
        }
        return $peos;
    }

    /**
     * Get inherited or batch-owned PEOs for a specific batch, overlaying any batch-specific target score overrides.
     */
    public function getBatchPEOs(int $batchId, int $deptId): array
    {
        $batch = $this->getBatchById($batchId);
        $progId = $batch ? (int)$batch['program_id'] : null;
        $specId = ($batch && !empty($batch['spec_id'])) ? (int)$batch['spec_id'] : null;
        $admissionYear = $batch ? (int)$batch['admission_year'] : null;

        $masterPeos = $this->getMasterPEOs($deptId, $progId, $admissionYear, $specId, $batchId);
        if (empty($masterPeos)) {
            return [];
        }

        // Fetch any batch-specific target overrides from batch_peo_targets
        $stmt = $this->conn->prepare("SELECT peo_id, target_score FROM batch_peo_targets WHERE batch_id = ?");
        $stmt->bind_param("i", $batchId);
        $stmt->execute();
        $res = $stmt->get_result();
        $overrides = [];
        while ($r = $res->fetch_assoc()) {
            $overrides[(int)$r['peo_id']] = (float)$r['target_score'];
        }

        foreach ($masterPeos as &$peo) {
            $peoId = (int)$peo['id'];
            if (isset($overrides[$peoId])) {
                $peo['target_score'] = $overrides[$peoId];
                $peo['is_custom_target'] = true;
            } else {
                $peo['is_custom_target'] = false;
            }
            $peo['is_batch_owned'] = (!empty($peo['batch_id']) && (int)$peo['batch_id'] === $batchId);
            $peo['batch_id'] = $batchId;
        }
        unset($peo);

        return $masterPeos;
    }

    /**
     * Add or update Master / Batch PEO.
     */
    public function saveMasterPEO(int $deptId, ?int $programId, string $peoCode, string $title, string $description, float $targetScore, int $sortOrder, ?int $id = null, int $effectiveYear = 2020, ?int $specId = null, ?int $batchId = null): array
    {
        $peoCode = strtoupper(trim($peoCode));
        $title = trim($title);
        $description = trim($description);

        if (empty($peoCode) || empty($description)) {
            return ['status' => 0, 'err' => 'PEO Code and Description are required.'];
        }

        if ($programId !== null && $programId <= 0) {
            $programId = null;
        }
        if ($specId !== null && $specId <= 0) {
            $specId = null;
        }
        if ($batchId !== null && $batchId <= 0) {
            $batchId = null;
        }
        if ($batchId !== null) {
            $b = $this->getBatchById($batchId);
            if ($b) {
                $programId = (int)$b['program_id'];
                $specId = (int)$b['spec_id'];
                $effectiveYear = (int)$b['admission_year'];
            }
        }

        if ($id !== null && $id > 0) {
            $stmt = $this->conn->prepare("
                UPDATE peos 
                SET peo_code = ?, peo_title = ?, peo_description = ?, target_score = ?, sort_order = ?, program_id = ?, spec_id = ?, batch_id = ?, effective_from_year = ?
                WHERE id = ? AND dept_id = ?
            ");
            $stmt->bind_param("sssdiiiiiii", $peoCode, $title, $description, $targetScore, $sortOrder, $programId, $specId, $batchId, $effectiveYear, $id, $deptId);
            $action = "Updated";
        } else {
            $stmt = $this->conn->prepare("
                INSERT INTO peos (dept_id, program_id, spec_id, batch_id, peo_code, peo_title, peo_description, target_score, sort_order, effective_from_year, is_active)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
                ON DUPLICATE KEY UPDATE 
                    peo_title = VALUES(peo_title),
                    peo_description = VALUES(peo_description),
                    target_score = VALUES(target_score),
                    sort_order = VALUES(sort_order),
                    is_active = 1
            ");
            $stmt->bind_param("iiiisssdii", $deptId, $programId, $specId, $batchId, $peoCode, $title, $description, $targetScore, $sortOrder, $effectiveYear);
            $action = "Created";
        }

        if ($stmt->execute()) {
            $scope = $batchId ? "Batch" : "Master";
            return ['status' => 1, 'msg' => "$scope $action $peoCode successfully."];
        }

        return ['status' => 0, 'err' => $this->conn->error ?: 'Failed to save PEO.'];
    }

    /**
     * Clone master/inherited PEOs (and their Mission mappings) directly onto a specific batch.
     */
    public function cloneMasterPEOsToBatch(int $batchId, int $userId): array
    {
        $batch = $this->getBatchById($batchId);
        if (!$batch || empty($batch['dept_id'])) {
            return ['status' => 0, 'err' => 'Batch or department not found.'];
        }
        $deptId = (int)$batch['dept_id'];
        $existingStmt = $this->conn->prepare("SELECT COUNT(*) AS cnt FROM peos WHERE batch_id = ? AND is_active = 1");
        $existingStmt->bind_param("i", $batchId);
        $existingStmt->execute();
        $cnt = (int)($existingStmt->get_result()->fetch_assoc()['cnt'] ?? 0);
        $existingStmt->close();
        if ($cnt > 0) {
            return ['status' => 0, 'err' => 'This batch already has batch-specific PEOs configured.'];
        }

        $masters = $this->getMasterPEOs($deptId, (int)$batch['program_id'], (int)$batch['admission_year'], (int)$batch['spec_id'], null);
        if (empty($masters)) {
            return ['status' => 0, 'err' => 'No master PEOs found to copy for this department/program.'];
        }

        $copied = 0;
        foreach ($masters as $m) {
            $res = $this->saveMasterPEO(
                $deptId,
                (int)$batch['program_id'],
                $m['peo_code'],
                $m['peo_title'] ?? '',
                $m['peo_description'],
                (float)$m['target_score'],
                (int)$m['sort_order'],
                null,
                (int)$batch['admission_year'],
                (int)$batch['spec_id'],
                $batchId
            );
            if ($res['status'] === 1) {
                $copied++;
            }
        }
        $this->dbActivityLog($userId, "CLONE_BATCH_PEOS", "Cloned $copied master PEOs to batch ID $batchId", "superadmin", "BATCH", (string)$batchId);
        return ['status' => 1, 'msg' => "Copied $copied PEO(s) to this batch."];
    }

    /**
     * Clone master (specid + reg_id) POs & PSOs directly onto a specific batch.
     */
    public function cloneMasterPOsToBatch(int $batchId, int $userId): array
    {
        $batch = $this->getBatchById($batchId);
        if (!$batch || empty($batch['spec_id'])) {
            return ['status' => 0, 'err' => 'Batch or specialization not found.'];
        }
        $specId = (int)$batch['spec_id'];
        $regId = (int)$batch['regulation_id'];

        $chk = $this->conn->prepare("SELECT COUNT(*) AS cnt FROM po_pso WHERE batch_id = ?");
        $chk->bind_param("i", $batchId);
        $chk->execute();
        $cnt = (int)($chk->get_result()->fetch_assoc()['cnt'] ?? 0);
        $chk->close();
        if ($cnt > 0) {
            return ['status' => 0, 'err' => 'This batch already has batch-specific PO/PSOs configured.'];
        }

        $srcStmt = $this->conn->prepare("
            SELECT acad_year, regulation, po_pso, orderid, code, description, reg_id, target_score, effective_from_year
            FROM po_pso
            WHERE specid = ? AND reg_id = ? AND batch_id IS NULL
            ORDER BY effective_from_year DESC, po_pso ASC, orderid ASC
        ");
        $srcStmt->bind_param("ii", $specId, $regId);
        $srcStmt->execute();
        $rows = $srcStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $srcStmt->close();
        if (empty($rows)) {
            return ['status' => 0, 'err' => 'No master PO/PSOs found for this specialization and regulation.'];
        }

        $seen = [];
        $ins = $this->conn->prepare("
            INSERT INTO po_pso (acad_year, regulation, specid, batch_id, po_pso, orderid, code, description, reg_id, target_score, effective_from_year)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $copied = 0;
        $admYear = (int)$batch['admission_year'];
        foreach ($rows as $r) {
            $key = ($r['po_pso'] ?? '') . '|' . ($r['code'] ?? '');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $ins->bind_param(
                "ssiisissidi",
                $r['acad_year'],
                $r['regulation'],
                $specId,
                $batchId,
                $r['po_pso'],
                $r['orderid'],
                $r['code'],
                $r['description'],
                $regId,
                $r['target_score'],
                $admYear
            );
            if ($ins->execute()) {
                $copied++;
            }
        }
        $ins->close();
        $this->dbActivityLog($userId, "CLONE_BATCH_POS", "Cloned $copied master PO/PSOs to batch ID $batchId", "superadmin", "BATCH", (string)$batchId);
        return ['status' => 1, 'msg' => "Copied $copied PO/PSO record(s) to this batch."];
    }

    /**
     * Save custom PEO target score override for a specific batch.
     */
    public function saveBatchPEOTarget(int $batchId, int $peoId, float $targetScore, int $userId): array
    {
        $stmt = $this->conn->prepare("
            INSERT INTO batch_peo_targets (batch_id, peo_id, target_score)
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE target_score = VALUES(target_score), updated_at = CURRENT_TIMESTAMP
        ");
        $stmt->bind_param("iid", $batchId, $peoId, $targetScore);
        if ($stmt->execute()) {
            $this->logs->actLog($userId, "SAVE_BATCH_PEO_TARGET", "Set target score $targetScore for Batch ID $batchId, PEO ID $peoId");
            $this->dbActivityLog($userId, "SAVE_BATCH_PEO_TARGET", "Set target score $targetScore for Batch ID $batchId, PEO ID $peoId", "superadmin", "BATCH_TARGET", (string)$batchId);
            return ['status' => 1, 'msg' => 'Cohort PEO target updated successfully.'];
        }
        return ['status' => 0, 'err' => $this->conn->error ?: 'Failed to update target score.'];
    }

    /**
     * Delete a Master PEO.
     */
    public function deleteMasterPEO(int $peoId, int $deptId): array
    {
        $stmt = $this->conn->prepare("DELETE FROM peos WHERE id = ? AND dept_id = ?");
        $stmt->bind_param("ii", $peoId, $deptId);
        if ($stmt->execute()) {
            return ['status' => 1, 'msg' => 'Master PEO deleted successfully.'];
        }
        return ['status' => 0, 'err' => $this->conn->error ?: 'Failed to delete PEO.'];
    }

    // ==========================================
    // 4. Master PEO to Mission Articulation Matrix
    // ==========================================

    /**
     * Get Master PEO-to-Mission mapping matrix.
     */
    public function getPeoMissionMatrix(int $deptId, ?int $programId = null, ?int $batchId = null): array
    {
        if ($batchId !== null && $batchId > 0) {
            $peos = $this->getBatchPEOs($batchId, $deptId);
            $vm = $this->getBatchVisionMission($batchId, $deptId);
        } else {
            $peos = $this->getMasterPEOs($deptId, $programId);
            $vm = $this->getMasterVisionMission($deptId);
        }

        $missions = $vm['missions_parsed'] ?? [];

        if (empty($peos) || empty($missions)) {
            return [
                'peos' => $peos,
                'missions' => $missions,
                'matrix' => []
            ];
        }

        $peoIds = array_column($peos, 'id');
        $inClause = implode(',', array_fill(0, count($peoIds), '?'));

        $stmt = $this->conn->prepare("
            SELECT peo_id, mission_key, correlation_level 
            FROM peo_mission_mapping 
            WHERE peo_id IN ($inClause)
        ");
        $types = str_repeat('i', count($peoIds));
        $stmt->bind_param($types, ...$peoIds);
        $stmt->execute();
        $res = $stmt->get_result();

        $matrix = [];
        while ($row = $res->fetch_assoc()) {
            $matrix[$row['peo_id']][$row['mission_key']] = (int)$row['correlation_level'];
        }

        return [
            'peos' => $peos,
            'missions' => $missions,
            'matrix' => $matrix
        ];
    }

    /**
     * Save Master PEO-to-Mission mapping matrix.
     * $matrix = [ peo_id => [ mission_key => correlation_level (0, 1, 2, 3) ] ]
     */
    public function savePeoMissionMatrix(int $deptId, array $matrix, int $userId, ?int $batchId = null): array
    {
        $peos = ($batchId !== null && $batchId > 0)
            ? $this->getBatchPEOs($batchId, $deptId)
            : $this->getMasterPEOs($deptId);
        $validPeoIds = array_map('intval', array_column($peos, 'id'));

        $stmt = $this->conn->prepare("
            INSERT INTO peo_mission_mapping (peo_id, mission_key, correlation_level)
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE correlation_level = VALUES(correlation_level)
        ");

        $count = 0;
        foreach ($matrix as $peoId => $missionsMap) {
            $peoId = (int)$peoId;
            if (!in_array($peoId, $validPeoIds, true)) {
                continue;
            }
            foreach ($missionsMap as $missionKey => $corr) {
                $missionKey = trim((string)$missionKey);
                $corr = max(0, min(3, (int)$corr));
                $stmt->bind_param("isi", $peoId, $missionKey, $corr);
                $stmt->execute();
                $count++;
            }
        }

        $this->logs->actLog($userId, "SAVE_PEO_MISSION_MATRIX", "Updated Master PEO-Mission matrix for Department $deptId ($count cells)");
        $this->dbActivityLog($userId, "SAVE_PEO_MISSION_MATRIX", "Updated Master PEO-Mission matrix for Department $deptId ($count cells)", "superadmin", "PEO_MISSION", (string)$deptId);
        return ['status' => 1, 'msg' => 'Master PEO to Mission articulation matrix saved successfully.'];
    }

    // ==========================================
    // 5. Master PO/PSO to PEO Articulation Matrix
    // ==========================================

    /**
     * Get Master PO/PSO to PEO mapping matrix.
     */
    public function getPoPeoMatrix(int $deptId, ?int $regId = null, ?int $batchId = null): array
    {
        $specId = null;
        if ($batchId !== null && $batchId > 0) {
            $batch = $this->getBatchById($batchId);
            $regId = $batch ? (int)$batch['regulation_id'] : $regId;
            $specId = ($batch && !empty($batch['spec_id'])) ? (int)$batch['spec_id'] : null;
            $peos = $this->getBatchPEOs($batchId, $deptId);
        } else {
            $batch = null;
            $peos = $this->getMasterPEOs($deptId);
        }

        // Prefer batch-owned PO/PSOs if any exist for this batch
        $hasBatchPos = false;
        if ($batchId !== null && $batchId > 0) {
            $chk = $this->conn->prepare("SELECT COUNT(*) AS cnt FROM po_pso WHERE batch_id = ?");
            $chk->bind_param("i", $batchId);
            $chk->execute();
            $hasBatchPos = ((int)($chk->get_result()->fetch_assoc()['cnt'] ?? 0)) > 0;
            $chk->close();
        }

        $sql = "
            SELECT p.id, p.code, p.po_pso, p.orderid, p.description, p.target_score, p.effective_from_year
            FROM po_pso p
            JOIN specialization s ON p.specid = s.id
            WHERE s.dept_id = ?";
        
        $params = [$deptId];
        $types = "i";

        if ($hasBatchPos) {
            $sql .= " AND p.batch_id = ?";
            $params[] = $batchId;
            $types .= "i";
        } else {
            $sql .= " AND p.batch_id IS NULL";
            if ($specId !== null && $specId > 0) {
                $sql .= " AND p.specid = ?";
                $params[] = $specId;
                $types .= "i";
            }
            if ($regId !== null && $regId > 0) {
                $sql .= " AND p.reg_id = ?";
                $params[] = $regId;
                $types .= "i";
            }
        }

        $sql .= " ORDER BY p.effective_from_year DESC, p.po_pso ASC, p.orderid ASC, p.code ASC";

        $stmt = $this->conn->prepare($sql);
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $res = $stmt->get_result();

        $pos = [];
        $poIds = [];
        $seenCodes = [];
        while ($row = $res->fetch_assoc()) {
            $codeKey = ($row['po_pso'] ?? '') . '|' . ($row['code'] ?? '');
            if (isset($seenCodes[$codeKey])) {
                continue;
            }
            $seenCodes[$codeKey] = true;
            $pos[] = $row;
            $poIds[] = (int)$row['id'];
        }
        usort($pos, static function ($a, $b) {
            return strcmp($a['po_pso'] ?? '', $b['po_pso'] ?? '')
                ?: ((int)($a['orderid'] ?? 0) <=> (int)($b['orderid'] ?? 0))
                ?: strcmp($a['code'] ?? '', $b['code'] ?? '');
        });

        $matrix = [];
        if (!empty($poIds) && !empty($peos)) {
            $inClause = implode(',', array_fill(0, count($poIds), '?'));
            $q = "SELECT po_pso_id, peo_id, correlation_level FROM po_peo_mapping WHERE po_pso_id IN ($inClause)";
            $types = str_repeat('i', count($poIds));
            $stmt2 = $this->conn->prepare($q);
            $stmt2->bind_param($types, ...$poIds);
            $stmt2->execute();
            $res2 = $stmt2->get_result();

            while ($r = $res2->fetch_assoc()) {
                $matrix[$r['po_pso_id']][$r['peo_id']] = (int)$r['correlation_level'];
            }
        }

        return [
            'batch' => $batch,
            'peos' => $peos,
            'pos' => $pos,
            'matrix' => $matrix
        ];
    }

    /**
     * Save Master PO/PSO to PEO mapping matrix.
     * $matrix = [ po_pso_id => [ peo_id => correlation_level (0, 1, 2, 3) ] ]
     */
    public function savePoPeoMatrix(int $deptId, array $matrix, int $userId, ?int $regId = null, ?int $batchId = null): array
    {
        $data = $this->getPoPeoMatrix($deptId, $regId, $batchId);
        $validPoIds = array_column($data['pos'], 'id');
        $validPeoIds = array_column($data['peos'], 'id');

        $stmt = $this->conn->prepare("
            INSERT INTO po_peo_mapping (po_pso_id, peo_id, correlation_level)
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE correlation_level = VALUES(correlation_level)
        ");

        $count = 0;
        foreach ($matrix as $poId => $peoMap) {
            $poId = (int)$poId;
            if (!in_array($poId, $validPoIds, true)) {
                continue;
            }
            foreach ($peoMap as $peoId => $corr) {
                $peoId = (int)$peoId;
                if (!in_array($peoId, $validPeoIds, true)) {
                    continue;
                }
                $corr = max(0, min(3, (int)$corr));
                $stmt->bind_param("iii", $poId, $peoId, $corr);
                $stmt->execute();
                $count++;
            }
        }

        $this->logs->actLog($userId, "SAVE_PO_PEO_MATRIX", "Updated Master PO-PEO matrix for Department $deptId ($count cells)");
        $this->dbActivityLog($userId, "SAVE_PO_PEO_MATRIX", "Updated Master PO-PEO matrix for Department $deptId ($count cells)", "superadmin", "PO_PEO", (string)$deptId);
        return ['status' => 1, 'msg' => 'Master PO/PSO to PEO articulation matrix saved successfully.'];
    }

    // ==========================================
    // 6. Macro Attainment Calculation & Backtracking
    // ==========================================

    /**
     * Calculate multi-tier batch attainment summary:
     * Mission <- PEO <- PO/PSO <- Courses (COs)
     */
    public function getBatchMacroAttainment(int $batchId, int $deptId): array
    {
        $batch = $this->getBatchById($batchId);
        if (!$batch) { throw new \InvalidArgumentException('Batch not found.'); }
        $vm = $this->getBatchVisionMission($batchId, $deptId);
        return ['batch' => $batch, 'vision' => $vm['vision_statement'] ?? '', 'missions' => [],
            'peos' => [], 'pos' => [], 'data_status' => 'DATA_UNAVAILABLE',
            'evidence_note' => 'PEO and mission achievement requires independently reviewed evidence. Articulation mappings do not establish measured achievement.'];
    }

    // ==========================================
    // 7. PO/PSO Program Articulation & Exit Surveys (NBA Table 3.2 & 3.3.2)
    // ==========================================

    /**
     * Compute Program Articulation Matrix (NBA Table 3.2) and PO Attainment Matrix (NBA Table 3.3.2)
     * Blends Direct Course Attainment (80%) and Indirect CES Exit Survey Attainment (20%).
     *
     * @param int $batchId Student Cohort/Batch ID (0 for master program scope)
     * @param int $programId Academic Program ID
     * @return array Comprehensive Articulation & Attainment payload
     */
    public function computePOPSOArticulationMatrix(int $batchId, int $programId, ?int $departmentId = null): array
    {
        // 1. Resolve Batch and Program Context
        $batch = ($batchId > 0) ? $this->getBatchById($batchId) : null;
        if($batchId>0 && !$batch){throw new \InvalidArgumentException('Batch not found.');}
        if ($batch && empty($programId)) {
            $programId = (int)$batch['program_id'];
        }

        if ($batch && (int)$batch['program_id'] !== $programId) {
            throw new \InvalidArgumentException('Batch and program do not match.');
        }
        if ($departmentId === null || $departmentId < 1) {
            throw new \InvalidArgumentException('Select a department for program attainment.');
        }
        $stmtProg = $this->conn->prepare('SELECT p.*, d.id dept_id, d.dept_shortname, d.dept_fullname FROM programs p JOIN specialization sp ON sp.prog_id=p.id JOIN departments d ON d.id=sp.dept_id WHERE p.id=? AND d.id=? LIMIT 1');
        $stmtProg->bind_param('ii', $programId, $departmentId); $stmtProg->execute();
        $program = $stmtProg->get_result()->fetch_assoc();
        if (!$program) { throw new \InvalidArgumentException('Department and program do not match.'); }
        $deptId = $departmentId;
        $regId = $batch ? (int)$batch['regulation_id'] : null;
        $specId = ($batch && !empty($batch['spec_id'])) ? (int)$batch['spec_id'] : null;

        // 2. Load POs and PSOs (prefer batch-owned PO/PSOs, fallback to spec/dept + reg)
        $hasBatchPos = false;
        if ($batchId > 0) {
            $chkPos = $this->conn->prepare("SELECT COUNT(*) AS cnt FROM po_pso WHERE batch_id = ?");
            $chkPos->bind_param("i", $batchId);
            $chkPos->execute();
            $hasBatchPos = ((int)($chkPos->get_result()->fetch_assoc()['cnt'] ?? 0)) > 0;
            $chkPos->close();
        }

        $pos = [];
        $sqlPos = "
            SELECT DISTINCT p.id, p.code, p.po_pso, p.orderid, p.description, p.target_score
            FROM po_pso p
            LEFT JOIN specialization s ON p.specid = s.id
            WHERE 1=1
        ";
        $paramsPos = [];
        $typesPos = "";

        if ($hasBatchPos) {
            $sqlPos .= " AND p.batch_id = ?";
            $paramsPos[] = $batchId;
            $typesPos .= "i";
        } else {
            $sqlPos .= " AND p.batch_id IS NULL";
            if ($specId !== null && $specId > 0) {
                $sqlPos .= " AND (p.specid = ? OR p.specid IS NULL)";
                $paramsPos[] = $specId;
                $typesPos .= "i";
            } elseif ($deptId > 0) {
                $sqlPos .= " AND (s.dept_id = ? OR p.specid IS NULL)";
                $paramsPos[] = $deptId;
                $typesPos .= "i";
            }
            if ($regId !== null && $regId > 0) {
                $sqlPos .= " AND (p.reg_id = ? OR p.reg_id IS NULL)";
                $paramsPos[] = $regId;
                $typesPos .= "i";
            }
        }
        $sqlPos .= " ORDER BY p.po_pso ASC, p.orderid ASC, p.code ASC";

        $stmtPos = $this->conn->prepare($sqlPos);
        if (!empty($paramsPos)) {
            $stmtPos->bind_param($typesPos, ...$paramsPos);
        }
        $stmtPos->execute();
        $resPos = $stmtPos->get_result();
        while ($row = $resPos->fetch_assoc()) {
            $pos[$row['code']] = [
                'id' => (int)$row['id'],
                'code' => $row['code'],
                'type' => $row['po_pso'] ?? 'PO',
                'description' => $row['description'] ?? '',
                'target_score' => (float)($row['target_score'] > 0 ? $row['target_score'] : 2.00)
            ];
        }
        $stmtPos->close();

        // 3. Load Courses / Subjects for this Batch / Program
        $subjectList = [];
        $subjectIds = [];
        $currSubIds = [];

        if ($batchId > 0) {
            $sqlSub = "
                SELECT s.id as subject_id, s.subcode, s.sub_fullname, s.sub_shortname, s.sub_type,
                       s.curr_sub_id, cl.yearsem, cl.id as class_id
                FROM subjects s
                JOIN classes cl ON s.class_id = cl.id
                WHERE cl.batch_id = ? AND cl.spec_id IN (SELECT id FROM specialization WHERE dept_id = $deptId)
                ORDER BY cl.yearsem ASC, s.subcode ASC
            ";
            $stmtSub = $this->conn->prepare($sqlSub);
            $stmtSub->bind_param("i", $batchId);
            $stmtSub->execute();
            $resSub = $stmtSub->get_result();
            while ($r = $resSub->fetch_assoc()) {
                $subcode = trim($r['subcode']);
                if (!isset($subjectList[$subcode])) {
                    $subjectList[$subcode] = [
                        'subject_id' => (int)$r['subject_id'],
                        'subcode' => $subcode,
                        'sub_fullname' => $r['sub_fullname'],
                        'sub_shortname' => $r['sub_shortname'],
                        'sub_type' => $r['sub_type'],
                        'yearsem' => $r['yearsem'],
                        'curr_sub_id' => (int)($r['curr_sub_id'] ?? 0),
                        'all_subject_ids' => [(int)$r['subject_id']],
                        'all_curr_sub_ids' => $r['curr_sub_id'] ? [(int)$r['curr_sub_id']] : []
                    ];
                } else {
                    $subjectList[$subcode]['all_subject_ids'][] = (int)$r['subject_id'];
                    if ($r['curr_sub_id']) {
                        $subjectList[$subcode]['all_curr_sub_ids'][] = (int)$r['curr_sub_id'];
                    }
                }
                $subjectIds[] = (int)$r['subject_id'];
                if ($r['curr_sub_id']) {
                    $currSubIds[] = (int)$r['curr_sub_id'];
                }
            }
            $stmtSub->close();
        }

        // Fallback to curriculum subjects if no classes are mapped
        if (empty($subjectList) && $programId > 0) {
            $sqlCurr = "
                SELECT cs.id as curr_sub_id, cs.subcode, cs.sub_fullname, cs.sub_shortname,
                       cs.sub_type, cs.yearsem
                FROM curriculum_subjects cs
                WHERE cs.prog_id = ? AND cs.spec_id IN (SELECT id FROM specialization WHERE dept_id = $deptId)
            ";
            if ($regId) {
                $sqlCurr .= " AND cs.reg_id = ?";
            }
            $sqlCurr .= " ORDER BY cs.yearsem ASC, cs.subcode ASC";

            $stmtCurr = $this->conn->prepare($sqlCurr);
            if ($regId) {
                $stmtCurr->bind_param("ii", $programId, $regId);
            } else {
                $stmtCurr->bind_param("i", $programId);
            }
            $stmtCurr->execute();
            $resCurr = $stmtCurr->get_result();
            while ($r = $resCurr->fetch_assoc()) {
                $subcode = trim($r['subcode']);
                $subjectList[$subcode] = [
                    'subject_id' => 0,
                    'subcode' => $subcode,
                    'sub_fullname' => $r['sub_fullname'],
                    'sub_shortname' => $r['sub_shortname'],
                    'sub_type' => $r['sub_type'],
                    'yearsem' => $r['yearsem'],
                    'curr_sub_id' => (int)$r['curr_sub_id'],
                    'all_subject_ids' => [],
                    'all_curr_sub_ids' => [(int)$r['curr_sub_id']]
                ];
                $currSubIds[] = (int)$r['curr_sub_id'];
            }
            $stmtCurr->close();
        }

        $subjectIds = array_values(array_unique($subjectIds));
        $currSubIds = array_values(array_unique($currSubIds));

        // 4. Load CO-PO Mappings for these subjects
        $coursePoWeights = []; // [subcode => [po_code => [sum, count]]]

        if (!empty($subjectIds) || !empty($currSubIds)) {
            $clauses = [];
            $mapParams = [];
            $mapTypes = "";

            if (!empty($subjectIds)) {
                $inSub = implode(',', array_fill(0, count($subjectIds), '?'));
                $clauses[] = "co.sub_id IN ($inSub)";
                foreach ($subjectIds as $sid) { $mapParams[] = $sid; $mapTypes .= "i"; }
            }
            if (!empty($currSubIds)) {
                $inCurr = implode(',', array_fill(0, count($currSubIds), '?'));
                $clauses[] = "co.curr_sub_id IN ($inCurr)";
                foreach ($currSubIds as $cid) { $mapParams[] = $cid; $mapTypes .= "i"; }
            }

            $whereSql = implode(' OR ', $clauses);

            $sqlMap = "
                SELECT cpm.weightage, p.code as po_code, s.subcode
                FROM co_po_mapping cpm
                JOIN course_outcomes co ON cpm.co_id = co.id
                JOIN po_pso p ON cpm.po_id = p.id
                LEFT JOIN subjects s ON co.sub_id = s.id
                WHERE ($whereSql)
            ";

            $stmtMap = $this->conn->prepare($sqlMap);
            if (!empty($mapParams)) {
                $stmtMap->bind_param($mapTypes, ...$mapParams);
            }
            $stmtMap->execute();
            $resMap = $stmtMap->get_result();
            while ($r = $resMap->fetch_assoc()) {
                $subcode = trim($r['subcode'] ?? '');
                $poCode = trim($r['po_code'] ?? '');
                $w = (float)$r['weightage'];
                if ($subcode && $poCode && $w > 0) {
                    if (!isset($coursePoWeights[$subcode][$poCode])) {
                        $coursePoWeights[$subcode][$poCode] = ['sum' => 0.0, 'count' => 0];
                    }
                    $coursePoWeights[$subcode][$poCode]['sum'] += $w;
                    $coursePoWeights[$subcode][$poCode]['count']++;
                }
            }
            $stmtMap->close();

            // Also check curriculum_co_po_mapping (scoped to batch_id when viewing a batch)
            if (!empty($currSubIds)) {
                $inCurr2 = implode(',', array_fill(0, count($currSubIds), '?'));
                $sqlCurrMap = "
                    SELECT ccpm.weightage, p.code as po_code, cs.subcode
                    FROM curriculum_co_po_mapping ccpm
                    JOIN curriculum_course_outcomes cco ON ccpm.curr_co_id = cco.id
                    JOIN po_pso p ON ccpm.po_id = p.id
                    JOIN curriculum_subjects cs ON cco.curr_sub_id = cs.id
                    WHERE cco.curr_sub_id IN ($inCurr2)
                ";
                $params2 = $currSubIds;
                $types2 = str_repeat('i', count($currSubIds));
                if ($batchId > 0) {
                    $sqlCurrMap .= " AND (ccpm.batch_id = ? OR ccpm.batch_id IS NULL)";
                    $params2[] = $batchId;
                    $types2 .= "i";
                }
                $stmtCurrMap = $this->conn->prepare($sqlCurrMap);
                $stmtCurrMap->bind_param($types2, ...$params2);
                $stmtCurrMap->execute();
                $resCurrMap = $stmtCurrMap->get_result();
                while ($r = $resCurrMap->fetch_assoc()) {
                    $subcode = trim($r['subcode'] ?? '');
                    $poCode = trim($r['po_code'] ?? '');
                    $w = (float)$r['weightage'];
                    if ($subcode && $poCode && $w > 0) {
                        if (!isset($coursePoWeights[$subcode][$poCode])) {
                            $coursePoWeights[$subcode][$poCode] = ['sum' => 0.0, 'count' => 0];
                        }
                        $coursePoWeights[$subcode][$poCode]['sum'] += $w;
                        $coursePoWeights[$subcode][$poCode]['count']++;
                    }
                }
                $stmtCurrMap->close();
            }
        }

        // 5. Build NBA Table 3.2 (Program Articulation Matrix)
        $table3_2Rows = [];
        $colWeightSums = [];
        $colCourseCounts = [];

        foreach ($pos as $code => $p) {
            $colWeightSums[$code] = 0.0;
            $colCourseCounts[$code] = 0;
        }

        $cIndex = 1;
        foreach ($subjectList as $subcode => $sub) {
            $courseId = "C" . $cIndex;
            $rowMappings = [];

            foreach ($pos as $code => $p) {
                if (isset($coursePoWeights[$subcode][$code]) && $coursePoWeights[$subcode][$code]['count'] > 0) {
                    $avgW = round($coursePoWeights[$subcode][$code]['sum'] / $coursePoWeights[$subcode][$code]['count'], 2);
                    $rowMappings[$code] = $avgW;
                    $colWeightSums[$code] += $avgW;
                    $colCourseCounts[$code]++;
                } else {
                    $rowMappings[$code] = null;
                }
            }

            $table3_2Rows[] = [
                'course_index' => $courseId,
                'subcode' => $subcode,
                'course_name' => $sub['sub_fullname'],
                'yearsem' => $sub['yearsem'],
                'type' => $sub['sub_type'],
                'mappings' => $rowMappings
            ];
            $cIndex++;
        }

        $table3_2Averages = [];
        foreach ($pos as $code => $p) {
            if ($colCourseCounts[$code] > 0) {
                $table3_2Averages[$code] = round($colWeightSums[$code] / $colCourseCounts[$code], 2);
            } else {
                $table3_2Averages[$code] = null;
            }
        }

        // Course feedback is not a configured program-outcome survey. No simulated scores.
        $totalCesSubmissions = 0;
        $measured = [];
        require_once __DIR__ . '/../coattainment.class.php';
        require_once __DIR__ . '/../core/ReportValue.php';
        $coService = new \COAttainmentEngine();
        foreach ($subjectList as $course) {
            foreach ($course['all_subject_ids'] ?? [] as $sid) {
                $result = json_decode($coService->getComprehensiveAttainment($sid), true, 512, JSON_THROW_ON_ERROR);
                $directByCo=[];
                foreach($result['cos']??[] as $co){
                    if($co['cia_pct']!==null || $co['see_pct']!==null){$directByCo[(int)$co['co_id']]=$co['direct_attainment'];}
                }
                $stmt=$this->conn->prepare('SELECT m.co_id,m.weightage,p.code FROM co_po_mapping m JOIN course_outcomes co ON co.id=m.co_id JOIN po_pso p ON p.id=m.po_id WHERE co.sub_id=? AND m.weightage>0');
                $stmt->bind_param('i',$sid);$stmt->execute();$byPo=[];$missingPo=[];
                foreach($stmt->get_result() as $mapping){$code=$mapping['code'];$coId=(int)$mapping['co_id'];
                    if(!array_key_exists($coId,$directByCo)){$missingPo[$code]=true;}
                    else{$byPo[$code][]=['value'=>$directByCo[$coId],'weight'=>(float)$mapping['weightage']];}
                }
                foreach($byPo as $code=>$values){if(!isset($missingPo[$code])){$measured[$code][]=['value'=>\College\ReportValue::weighted($values),'weight'=>array_sum(array_column($values,'weight'))];}}

            }
        }
        // 7. Calculate Direct PO Attainment & Blend with Indirect CES (NBA Table 3.3.2)
        $table3_3_2Rows = [];
        $attainedCount = 0;
        $gapCount = 0;
        $totalAttainmentSum = 0.0;

        foreach ($pos as $code => $po) {
            $targetScore = (float)$po['target_score'];

            $directScore = \College\ReportValue::weighted($measured[$code] ?? []);
            $indirectScore = null;
            $indirectSource = 'No approved program-outcome survey evidence';
            $overallAttainment = null;
            $gap = null;
            $status = $directScore === null ? 'DATA UNAVAILABLE' : 'PROVISIONAL';
            $table3_3_2Rows[] = [
                'code' => $code,
                'type' => $po['type'],
                'description' => $po['description'],
                'direct_score' => $directScore,
                'indirect_score' => $indirectScore,
                'indirect_source' => $indirectSource,
                'overall_attainment' => $overallAttainment,
                'target_score' => $targetScore,
                'gap' => $gap,
                'status' => $status
            ];
        }

        $totalPos = count($pos);
        $avgAttainment = null;

        return [
            'status' => 1,
            'batch' => $batch,
            'program' => $program,
            'pos' => $pos,
            'total_courses' => count($table3_2Rows),
            'table_3_2' => [
                'rows' => $table3_2Rows,
                'averages' => $table3_2Averages
            ],
            'table_3_3_2' => [
                'rows' => $table3_3_2Rows,
                'summary' => [
                    'total_outcomes' => $totalPos,
                    'attained_count' => $attainedCount,
                    'gap_count' => $gapCount,
                    'average_attainment' => $avgAttainment,
                    'ces_submissions' => $totalCesSubmissions
                ]
            ]
        ];
    }

    // ==========================================
    // 8. Longitudinal Multi-Batch Quality Analytics (NBA Criterion 1 & NAAC Criterion 2)
    // ==========================================

    /**
     * Compute multi-cohort longitudinal PEO and PO trajectory trends across historical batches.
     *
     * @param int $deptId Academic Department ID
     * @return array Multi-cohort trajectory data for trend visualization and institutional auditing
     */
    public function getLongitudinalCohortAnalytics(int $deptId): array
    {
        // 2. Fetch cohorts/batches for this program (up to 6 historical cohorts)
        $sqlBatches = "
            SELECT b.id, b.batch_name, b.admission_year, b.graduation_year, b.program_id,
                   p.prog_shortname, r.regulation
            FROM student_batches b
            LEFT JOIN programs p ON b.program_id = p.id
            LEFT JOIN regulations r ON b.regulation_id = r.id
            WHERE EXISTS (SELECT 1 FROM specialization sp WHERE sp.prog_id=b.program_id AND sp.dept_id=?)
            ORDER BY b.admission_year DESC
            LIMIT 6
        ";
        $stmtB = $this->conn->prepare($sqlBatches);
        $stmtB->bind_param("i", $deptId);
        $stmtB->execute();
        $batches = array_reverse($stmtB->get_result()->fetch_all(MYSQLI_ASSOC));
        $stmtB->close();

        if (empty($batches)) {
            return [
                'cohorts' => [],
                'po_series' => [],
                'peo_series' => [],
                'summary_trend' => []
            ];
        }

        $cohortSummaries = [];
        $poSeries = [];
        $peoSeries = [];
        $summaryTrend = [];

        foreach ($batches as $b) {
            $batchId = (int)$b['id'];
            $bName = $b['prog_shortname'] . ' — ' . ($b['batch_name'] ?: ($b['admission_year'] . '-' . $b['graduation_year'])) . ' (#' . $batchId . ')';

            // A. Compute NBA 3.3.2 Articulation & PO Attainment for this cohort
            $artData = $this->computePOPSOArticulationMatrix($batchId, (int)$b['program_id'], $deptId);
            $t3_3_2 = $artData['table_3_3_2']['rows'] ?? [];
            $summary = $artData['table_3_3_2']['summary'] ?? [];

            // B. Compute PEO Attainment for this cohort
            $macro = $this->getBatchMacroAttainment($batchId, $deptId);
            $peos = $macro['peos'] ?? [];

            $poAvg = $summary['average_attainment'] ?? null;
            $attainedCount = $summary['attained_count'] ?? 0;
            $gapCount = $summary['gap_count'] ?? 0;

            $peoTotal = 0.0;
            $peoCount = 0;
            foreach ($peos as $peoId => $pInfo) {
                $code = $pInfo['code'];
                $peoSeries[$code][$bName] = $pInfo['attained'];
                if ($pInfo['attained'] !== null) { $peoTotal += (float)$pInfo['attained']; $peoCount++; }
            }
            $peoAvg = ($peoCount > 0) ? round($peoTotal / $peoCount, 2) : null;

            foreach ($t3_3_2 as $r) {
                $code = $r['code'];
                $poSeries[$code][$bName] = $r['overall_attainment'];
            }

            $cohortSummaries[] = [
                'batch_id' => $batchId,
                'batch_name' => $bName,
                'admission_year' => (int)$b['admission_year'],
                'graduation_year' => (int)$b['graduation_year'],
                'regulation' => $b['regulation'] ?? 'R20/R23',
                'po_average' => $poAvg,
                'peo_average' => $peoAvg,
                'attained_outcomes' => $attainedCount,
                'gap_outcomes' => $gapCount,
                'ces_responses' => $summary['ces_submissions'] ?? 0
            ];

            $summaryTrend[] = [
                'cohort' => $bName,
                'po_average' => $poAvg,
                'peo_average' => $peoAvg
            ];
        }

        return [
            'department_id' => $deptId,
            'program_name' => $progRow['prog_shortname'] ?? 'B.Tech',
            'cohorts' => $cohortSummaries,
            'po_series' => $poSeries,
            'peo_series' => $peoSeries,
            'summary_trend' => $summaryTrend
        ];
    }
}

