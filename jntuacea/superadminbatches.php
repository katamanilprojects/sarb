<?php
require_once __DIR__ . '/bootstrap.php';

/**
 * Controller: Superadmin Student Cohorts & Batches Management
 * 
 * Part of Batch-Centric Governance Architecture.
 * Allows Superadmin to configure student cohorts (e.g. 2025-2029),
 * map them to autonomous regulations, and launch batch OBE setup.
 */

if (session_status() === PHP_SESSION_NONE) {
    if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
}

$role = $_SESSION['role'] ?? '';
if ($role !== 'superadmin') {
    header('Location: ./');
    exit();
}

require_once __DIR__ . '/services/FeatureManager.php';
\FeatureManager::requireAccess('MOD_BATCH_GOVERNANCE');

$page_title = "Student Batches";

require_once __DIR__ . '/header.php';
require_once __DIR__ . '/superadminmenu.php';
require_once __DIR__ . '/services/BatchOBEService.php';
require_once __DIR__ . '/programs.class.php';
require_once __DIR__ . '/regulations.class.php';
require_once __DIR__ . '/superadmin.class.php';

$batchService = \Services\BatchOBEService::getInstance();
$programsObj = new \Programs();
$regulationsObj = new \Regulations();
$superadminObj = new \SuperAdmin();

$programs = $programsObj->getAllPrograms()['data'] ?? [];
$regulations = $regulationsObj->getAllRegulations()['data'] ?? [];
$specializations = $superadminObj->getActiveSpecializations()['data'] ?? [];

$succMsg = '';
$errMsg = '';

// Handle Create / Edit / Bulk Create POST
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    \FeatureManager::requireWriteAccess('MOD_BATCH_GOVERNANCE');
    $token = $_POST['secretcode'] ?? '';
    if (empty($token) || empty($_SESSION['secretcode']) || !hash_equals($_SESSION['secretcode'], $token)) {
        $errMsg = "Security validation failed (CSRF mismatch).";
    } else {
        $action = $_POST['action'] ?? '';
        $userId = (int)($_SESSION['userid'] ?? $_SESSION['user_id'] ?? 1);

        $carryForward = [
            'vision_mission'    => !empty($_POST['carry_vision_mission']),
            'peos'              => !empty($_POST['carry_peos']),
            'po_pso'            => !empty($_POST['carry_po_pso']),
            'matrices'          => !empty($_POST['carry_matrices']),
            'curriculum_matrix' => !empty($_POST['carry_curriculum_matrix']),
        ];

        if ($action === 'create_batch') {
            $payload = $_POST;
            $payload['carry_forward'] = $carryForward;
            $res = $batchService->createBatch($payload, $userId);
            if ($res['status'] === 1) {
                $succMsg = $res['msg'];
            } else {
                $errMsg = $res['err'];
            }
        } elseif ($action === 'update_batch') {
            $batchId = (int)($_POST['batch_id'] ?? 0);
            $res = $batchService->updateBatch($batchId, $_POST, $userId);
            if ($res['status'] === 1) {
                $succMsg = $res['msg'];
            } else {
                $errMsg = $res['err'];
            }
        } elseif ($action === 'bulk_create_batches') {
            $progId = (int)($_POST['program_id'] ?? 0);
            $regId = (int)($_POST['regulation_id'] ?? 0);
            $batchName = trim($_POST['batch_name'] ?? '');
            $admYear = (int)($_POST['admission_year'] ?? 0);
            $gradYear = (int)($_POST['graduation_year'] ?? 0);
            $isActive = isset($_POST['is_active']) ? 1 : 0;
            $selectedSpecs = $_POST['spec_enabled'] ?? [];
            $specSections = $_POST['spec_sections'] ?? [];
            $specExtra = $_POST['spec_extra'] ?? [];

            $specConfigs = [];
            foreach ($selectedSpecs as $sid => $on) {
                $sid = (int)$sid;
                if ($sid > 0) {
                    $specConfigs[$sid] = [
                        'sections' => $specSections[$sid] ?? [],
                        'extra_sections' => $specExtra[$sid] ?? '',
                    ];
                }
            }
            $res = $batchService->bulkCreateBatchesForProgram($progId, $regId, $batchName, $admYear, $gradYear, $specConfigs, $userId, $isActive, $carryForward);
            if ($res['status'] === 1) {
                $succMsg = $res['msg'];
            } else {
                $errMsg = $res['err'];
            }
        }
    }
}

// Generate CSRF token
$_SESSION['secretcode'] = bin2hex(random_bytes(32));

$selectedProgram = isset($_GET['prog_id']) ? (int)$_GET['prog_id'] : 0;
$selectedSpec = isset($_GET['spec_id']) ? (int)$_GET['spec_id'] : 0;
$batches = $batchService->getBatches($selectedProgram > 0 ? $selectedProgram : null, false, $selectedSpec > 0 ? $selectedSpec : null);
?>

<div class="container my-4">
    <!-- Breadcrumb / Header -->
    <div class="card shadow-sm border-0 mb-4 bg-white">
        <div class="card-body p-4">
            <div class="d-flex flex-wrap justify-content-between align-items-center">
                <div>
                    <h4 class="mb-1 text-primary fw-bold">
                        <i class="bi bi-people-fill me-2"></i> Student Batches (Cohorts)
                    </h4>
                    <p class="text-muted mb-0 small">
                        Anchor academic regulations, vision/mission, PEOs, and POs/PSOs to permanent student graduation batches.
                    </p>
                </div>
                <div class="mt-2 mt-md-0 d-flex gap-2">
                    <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#createBatchModal">
                        <i class="bi bi-plus-circle me-1"></i> Add Batch
                    </button>
                    <button class="btn btn-outline-primary" data-bs-toggle="modal" data-bs-target="#bulkBatchModal">
                        <i class="bi bi-collection me-1"></i> Bulk Create Program Batches
                    </button>
                    <a href="superadminbatchobe.php" class="btn btn-outline-success">
                        <i class="bi bi-diagram-3 me-1"></i> Batch OBE & Attainment
                    </a>
                </div>
            </div>
        </div>
    </div>

    <?php if (!empty($succMsg)): ?>
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <i class="bi bi-check-circle-fill me-2"></i> <?= htmlspecialchars($succMsg); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <?php if (!empty($errMsg)): ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <i class="bi bi-exclamation-triangle-fill me-2"></i> <?= htmlspecialchars($errMsg); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <!-- Filter by Program -->
    <div class="card shadow-sm border-0 mb-4">
        <div class="card-body py-3">
            <form method="GET" class="row g-2 align-items-center">
                <div class="col-auto">
                    <label class="form-label mb-0 fw-semibold text-secondary small">Filter by Degree Program:</label>
                </div>
                <div class="col-auto">
                    <select name="prog_id" class="form-select form-select-sm" onchange="this.form.submit()">
                        <option value="0">All Programs</option>
                        <?php foreach ($programs as $prog): ?>
                            <option value="<?= (int)$prog['id']; ?>" <?= ($selectedProgram === (int)$prog['id']) ? 'selected' : ''; ?>>
                                <?= htmlspecialchars($prog['prog_shortname'] . ' - ' . $prog['prog_fullname']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-auto">
                    <select name="spec_id" class="form-select form-select-sm" onchange="this.form.submit()">
                        <option value="0">All Specializations</option>
                        <?php foreach ($specializations as $sp): ?>
                            <?php if ($selectedProgram > 0 && (int)$sp['prog_id'] !== $selectedProgram) continue; ?>
                            <option value="<?= (int)$sp['id']; ?>" <?= ($selectedSpec === (int)$sp['id']) ? 'selected' : ''; ?>>
                                <?= htmlspecialchars($sp['spec_shortname']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-auto">
                    <span class="badge bg-secondary"><?= count($batches); ?> Batches</span>
                </div>
            </form>
        </div>
    </div>

    <!-- Batches Table -->
    <div class="card shadow-sm border-0">
        <div class="card-header bg-light py-3 border-0">
            <h6 class="mb-0 fw-bold text-dark"><i class="bi bi-list-columns-reverse me-2"></i> Admitted Student Batches</h6>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3">#</th>
                        <th>Batch Name</th>
                        <th>Program</th>
                        <th>Specialization</th>
                        <th>Regulation</th>
                        <th>Sections</th>
                        <th>Years</th>
                        <th>Classes</th>
                        <th>Status</th>
                        <th class="text-end pe-3">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($batches)): ?>
                        <tr>
                            <td colspan="10" class="text-center py-4 text-muted">No student batches found.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($batches as $idx => $b): ?>
                            <tr>
                                <td class="ps-3 text-muted"><?= $idx + 1; ?></td>
                                <td>
                                    <span class="fw-bold text-primary"><?= htmlspecialchars($b['batch_name']); ?></span>
                                </td>
                                <td>
                                    <span class="badge bg-light text-dark border"><?= htmlspecialchars($b['prog_shortname'] ?? ''); ?></span>
                                </td>
                                <td>
                                    <span class="fw-semibold text-dark"><?= htmlspecialchars($b['spec_shortname'] ?? 'Unassigned'); ?></span>
                                </td>
                                <td>
                                    <span class="badge bg-info text-dark"><?= htmlspecialchars($b['regulation'] ?? ''); ?></span>
                                </td>
                                <td>
                                    <?php if (!empty($b['sections'])): ?>
                                        <?php foreach ($b['sections'] as $sec): ?>
                                            <span class="badge bg-primary-subtle text-primary border border-primary-subtle me-1">
                                                <?= htmlspecialchars($sec === '' ? 'Regular' : $sec); ?>
                                            </span>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <span class="text-muted small">None</span>
                                    <?php endif; ?>
                                </td>
                                <td class="small"><?= (int)$b['admission_year']; ?> - <?= (int)$b['graduation_year']; ?></td>
                                <td>
                                    <span class="badge bg-secondary"><?= (int)$b['classes_count']; ?> classes</span>
                                </td>
                                <td>
                                    <?php if ($b['is_active']): ?>
                                        <span class="badge bg-success">Active</span>
                                    <?php else: ?>
                                        <span class="badge bg-secondary">Archived</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end pe-3">
                                    <a href="superadminbatchobe.php?batch_id=<?= (int)$b['id']; ?>" class="btn btn-sm btn-outline-success me-1" title="Configure Vision, Mission, PEOs & POs">
                                        <i class="bi bi-diagram-3"></i> OBE Setup
                                    </a>
                                    <button class="btn btn-sm btn-outline-primary edit-batch-btn" 
                                            data-bs-toggle="modal" 
                                            data-bs-target="#editBatchModal"
                                            data-id="<?= (int)$b['id']; ?>"
                                            data-prog="<?= (int)$b['program_id']; ?>"
                                            data-spec="<?= (int)($b['spec_id'] ?? 0); ?>"
                                            data-reg="<?= (int)$b['regulation_id']; ?>"
                                            data-name="<?= htmlspecialchars($b['batch_name']); ?>"
                                            data-admin="<?= (int)$b['admission_year']; ?>"
                                            data-grad="<?= (int)$b['graduation_year']; ?>"
                                            data-active="<?= (int)$b['is_active']; ?>"
                                            data-sections="<?= htmlspecialchars(json_encode($b['sections'] ?? [])); ?>"
                                            title="Edit Batch & Sections">
                                        <i class="bi bi-pencil-square"></i>
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Modal: Create Batch -->
<div class="modal fade" id="createBatchModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" class="modal-content border-0 shadow">
            <input type="hidden" name="secretcode" value="<?= htmlspecialchars($_SESSION['secretcode']); ?>">
            <input type="hidden" name="action" value="create_batch">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title fw-bold"><i class="bi bi-plus-circle me-2"></i> Add New Student Batch</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="mb-3">
                    <label class="form-label fw-semibold">Specialization (Program) <span class="text-danger">*</span></label>
                    <select name="spec_id" class="form-select" required>
                        <option value="">-- Select Specialization --</option>
                        <?php foreach ($specializations as $sp): ?>
                            <option value="<?= (int)$sp['id']; ?>">
                                <?= htmlspecialchars($sp['prog_shortname'] . ' - ' . $sp['spec_shortname']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Autonomous Regulation <span class="text-danger">*</span></label>
                    <select name="regulation_id" class="form-select" required>
                        <option value="">-- Select Regulation --</option>
                        <?php foreach ($regulations as $reg): ?>
                            <option value="<?= (int)$reg['id']; ?>">
                                <?= htmlspecialchars($reg['regulation']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Batch Name (Cohort) <span class="text-danger">*</span></label>
                    <input type="text" name="batch_name" class="form-control" placeholder="e.g. 2026-2030" required>
                    <div class="form-text small">Standard format: Entry Year - Exit Year (e.g. 2026-2030 for 4-year B.Tech).</div>
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label class="form-label fw-semibold">Admission Year <span class="text-danger">*</span></label>
                        <input type="number" name="admission_year" class="form-control" value="<?= date('Y'); ?>" min="2000" max="2099" required>
                    </div>
                    <div class="col-6">
                        <label class="form-label fw-semibold">Graduation Year <span class="text-danger">*</span></label>
                        <input type="number" name="graduation_year" class="form-control" value="<?= date('Y') + 4; ?>" min="2000" max="2099" required>
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Sections Present in Batch</label>
                    <div class="d-flex flex-wrap gap-3 mb-2">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="sections[]" value="" id="createSecReg" checked>
                            <label class="form-check-label" for="createSecReg">Regular (Default)</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="sections[]" value="R" id="createSecR">
                            <label class="form-check-label" for="createSecR">R</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="sections[]" value="SS" id="createSecSS">
                            <label class="form-check-label" for="createSecSS">SS (Self-Supporting)</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="sections[]" value="SF" id="createSecSF">
                            <label class="form-check-label" for="createSecSF">SF (Self-Financed)</label>
                        </div>
                    </div>
                    <input type="text" name="extra_sections" class="form-control form-control-sm" placeholder="Other sections comma-separated (e.g. A, B)">
                </div>
                <div class="mb-3">
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" name="is_active" value="1" id="createBatchActive" checked>
                        <label class="form-check-label fw-semibold" for="createBatchActive">Active Studying Cohort</label>
                    </div>
                </div>
                <div class="border rounded p-3 bg-light mb-2">
                    <div class="fw-semibold small text-primary mb-2"><i class="bi bi-arrow-repeat me-1"></i> Selective Carry-Forward from Previous Batch</div>
                    <div class="form-text small mb-2">Tick sections to carry forward automatically; untick any section you want to enter fresh/revised.</div>
                    <div class="form-check form-check-sm">
                        <input class="form-check-input" type="checkbox" name="carry_vision_mission" value="1" id="cfVm" checked>
                        <label class="form-check-label small" for="cfVm">Vision &amp; Mission</label>
                    </div>
                    <div class="form-check form-check-sm">
                        <input class="form-check-input" type="checkbox" name="carry_peos" value="1" id="cfPeos" checked>
                        <label class="form-check-label small" for="cfPeos">PEOs</label>
                    </div>
                    <div class="form-check form-check-sm">
                        <input class="form-check-input" type="checkbox" name="carry_po_pso" value="1" id="cfPos" checked>
                        <label class="form-check-label small" for="cfPos">POs &amp; PSOs</label>
                    </div>
                    <div class="form-check form-check-sm">
                        <input class="form-check-input" type="checkbox" name="carry_matrices" value="1" id="cfMat" checked>
                        <label class="form-check-label small" for="cfMat">PEO&rarr;Mission &amp; PO/PSO&rarr;PEO Matrices</label>
                    </div>
                    <div class="form-check form-check-sm">
                        <input class="form-check-input" type="checkbox" name="carry_curriculum_matrix" value="1" id="cfCurrMat" checked>
                        <label class="form-check-label small" for="cfCurrMat">Curriculum CO&rarr;PO Articulation Matrix (if same regulation)</label>
                    </div>
                </div>
            </div>
            <div class="modal-footer bg-light border-0">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary fw-bold"><i class="bi bi-save me-1"></i> Create Batch</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal: Edit Batch -->
<div class="modal fade" id="editBatchModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" class="modal-content border-0 shadow">
            <input type="hidden" name="secretcode" value="<?= htmlspecialchars($_SESSION['secretcode']); ?>">
            <input type="hidden" name="action" value="update_batch">
            <input type="hidden" name="batch_id" id="editBatchId">
            <div class="modal-header bg-dark text-white">
                <h5 class="modal-title fw-bold"><i class="bi bi-pencil-square me-2"></i> Edit Student Batch & Sections</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="mb-3">
                    <label class="form-label fw-semibold">Specialization (Program) <span class="text-danger">*</span></label>
                    <select name="spec_id" id="editSpecId" class="form-select" required>
                        <?php foreach ($specializations as $sp): ?>
                            <option value="<?= (int)$sp['id']; ?>">
                                <?= htmlspecialchars($sp['prog_shortname'] . ' - ' . $sp['spec_shortname']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Autonomous Regulation <span class="text-danger">*</span></label>
                    <select name="regulation_id" id="editRegulationId" class="form-select" required>
                        <?php foreach ($regulations as $reg): ?>
                            <option value="<?= (int)$reg['id']; ?>">
                                <?= htmlspecialchars($reg['regulation']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Batch Name <span class="text-danger">*</span></label>
                    <input type="text" name="batch_name" id="editBatchName" class="form-control" required>
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label class="form-label fw-semibold">Admission Year <span class="text-danger">*</span></label>
                        <input type="number" name="admission_year" id="editAdmissionYear" class="form-control" required>
                    </div>
                    <div class="col-6">
                        <label class="form-label fw-semibold">Graduation Year <span class="text-danger">*</span></label>
                        <input type="number" name="graduation_year" id="editGraduationYear" class="form-control" required>
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Sections Present in Batch</label>
                    <div class="d-flex flex-wrap gap-3 mb-2">
                        <div class="form-check">
                            <input class="form-check-input edit-sec-cb" type="checkbox" name="sections[]" value="" id="editSecReg">
                            <label class="form-check-label" for="editSecReg">Regular (Default)</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input edit-sec-cb" type="checkbox" name="sections[]" value="R" id="editSecR">
                            <label class="form-check-label" for="editSecR">R</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input edit-sec-cb" type="checkbox" name="sections[]" value="SS" id="editSecSS">
                            <label class="form-check-label" for="editSecSS">SS</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input edit-sec-cb" type="checkbox" name="sections[]" value="SF" id="editSecSF">
                            <label class="form-check-label" for="editSecSF">SF</label>
                        </div>
                    </div>
                    <input type="text" name="extra_sections" id="editExtraSections" class="form-control form-control-sm" placeholder="Other sections comma-separated (e.g. A, B)">
                </div>
                <div class="mb-3">
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" name="is_active" value="1" id="editBatchActive">
                        <label class="form-check-label fw-semibold" for="editBatchActive">Active Studying Cohort</label>
                    </div>
                </div>
            </div>
            <div class="modal-footer bg-light border-0">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-dark fw-bold"><i class="bi bi-save me-1"></i> Save Changes</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal: Bulk Create Program Batches -->
<div class="modal fade" id="bulkBatchModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <form method="POST" class="modal-content border-0 shadow">
            <input type="hidden" name="secretcode" value="<?= htmlspecialchars($_SESSION['secretcode']); ?>">
            <input type="hidden" name="action" value="bulk_create_batches">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title fw-bold"><i class="bi bi-collection me-2"></i> Bulk Create Specialization Batches for Program</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="row g-3 mb-3">
                    <div class="col-md-4">
                        <label class="form-label fw-semibold">Degree Program <span class="text-danger">*</span></label>
                        <select name="program_id" id="bulkProgramId" class="form-select" required onchange="filterBulkSpecs()">
                            <option value="">-- Select Program --</option>
                            <?php foreach ($programs as $prog): ?>
                                <option value="<?= (int)$prog['id']; ?>"><?= htmlspecialchars($prog['prog_shortname']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-semibold">Regulation <span class="text-danger">*</span></label>
                        <select name="regulation_id" class="form-select" required>
                            <option value="">-- Select Regulation --</option>
                            <?php foreach ($regulations as $reg): ?>
                                <option value="<?= (int)$reg['id']; ?>"><?= htmlspecialchars($reg['regulation']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-semibold">Batch Name <span class="text-danger">*</span></label>
                        <input type="text" name="batch_name" class="form-control" placeholder="e.g. 2026-2030" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-semibold">Admission Year <span class="text-danger">*</span></label>
                        <input type="number" name="admission_year" class="form-control" value="<?= date('Y'); ?>" min="2000" max="2099" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-semibold">Graduation Year <span class="text-danger">*</span></label>
                        <input type="number" name="graduation_year" class="form-control" value="<?= date('Y') + 4; ?>" min="2000" max="2099" required>
                    </div>
                    <div class="col-md-4 d-flex align-items-end">
                        <div class="form-check form-switch mb-2">
                            <input class="form-check-input" type="checkbox" name="is_active" value="1" id="bulkBatchActive" checked>
                            <label class="form-check-label fw-semibold" for="bulkBatchActive">Active Cohort</label>
                        </div>
                    </div>
                </div>

                <div class="border rounded p-3 bg-light mb-3">
                    <div class="fw-semibold small text-primary mb-2"><i class="bi bi-arrow-repeat me-1"></i> Selective Carry-Forward from Previous Batch (Per Specialization)</div>
                    <div class="d-flex flex-wrap gap-3">
                        <div class="form-check"><input class="form-check-input" type="checkbox" name="carry_vision_mission" value="1" id="bcfVm" checked><label class="form-check-label small" for="bcfVm">Vision &amp; Mission</label></div>
                        <div class="form-check"><input class="form-check-input" type="checkbox" name="carry_peos" value="1" id="bcfPeos" checked><label class="form-check-label small" for="bcfPeos">PEOs</label></div>
                        <div class="form-check"><input class="form-check-input" type="checkbox" name="carry_po_pso" value="1" id="bcfPos" checked><label class="form-check-label small" for="bcfPos">POs &amp; PSOs</label></div>
                        <div class="form-check"><input class="form-check-input" type="checkbox" name="carry_matrices" value="1" id="bcfMat" checked><label class="form-check-label small" for="bcfMat">PEO/PO Matrices</label></div>
                        <div class="form-check"><input class="form-check-input" type="checkbox" name="carry_curriculum_matrix" value="1" id="bcfCurrMat" checked><label class="form-check-label small" for="bcfCurrMat">Curriculum CO&rarr;PO Matrix</label></div>
                    </div>
                </div>

                <h6 class="fw-bold border-bottom pb-2 mb-2">Specializations &amp; Sections</h6>
                <div class="table-responsive">
                    <table class="table table-sm align-middle">
                        <thead class="table-light">
                            <tr>
                                <th>Include</th>
                                <th>Specialization</th>
                                <th>Sections</th>
                                <th>Extra (e.g. A, B)</th>
                            </tr>
                        </thead>
                        <tbody id="bulkSpecsBody">
                            <?php foreach ($specializations as $sp): $sid = (int)$sp['id']; ?>
                                <tr class="bulk-spec-row" data-prog-id="<?= (int)$sp['prog_id']; ?>">
                                    <td>
                                        <input type="checkbox" class="form-check-input bulk-spec-enable" name="spec_enabled[<?= $sid; ?>]" value="1" checked>
                                    </td>
                                    <td class="fw-semibold"><?= htmlspecialchars($sp['spec_shortname']); ?></td>
                                    <td>
                                        <label class="me-2 small"><input type="checkbox" name="spec_sections[<?= $sid; ?>][]" value="" checked> Reg</label>
                                        <label class="me-2 small"><input type="checkbox" name="spec_sections[<?= $sid; ?>][]" value="R"> R</label>
                                        <label class="me-2 small"><input type="checkbox" name="spec_sections[<?= $sid; ?>][]" value="SS"> SS</label>
                                        <label class="small"><input type="checkbox" name="spec_sections[<?= $sid; ?>][]" value="SF"> SF</label>
                                    </td>
                                    <td>
                                        <input type="text" name="spec_extra[<?= $sid; ?>]" class="form-control form-control-sm" placeholder="A, B">
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer bg-light border-0">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary fw-bold"><i class="bi bi-save me-1"></i> Create Batches</button>
            </div>
        </form>
    </div>
</div>

<script>
const standardSections = ['', 'R', 'SS', 'SF'];
document.querySelectorAll('.edit-batch-btn').forEach(btn => {
    btn.addEventListener('click', function() {
        document.getElementById('editBatchId').value = this.dataset.id;
        document.getElementById('editSpecId').value = this.dataset.spec;
        document.getElementById('editRegulationId').value = this.dataset.reg;
        document.getElementById('editBatchName').value = this.dataset.name;
        document.getElementById('editAdmissionYear').value = this.dataset.admin;
        document.getElementById('editGraduationYear').value = this.dataset.grad;
        document.getElementById('editBatchActive').checked = (parseInt(this.dataset.active) === 1);

        let secs = [];
        try { secs = JSON.parse(this.dataset.sections || '[]'); } catch (e) { secs = []; }
        document.querySelectorAll('.edit-sec-cb').forEach(cb => {
            cb.checked = secs.includes(cb.value);
        });
        const extras = secs.filter(s => !standardSections.includes(s));
        document.getElementById('editExtraSections').value = extras.join(', ');
    });
});

function filterBulkSpecs() {
    const progId = document.getElementById('bulkProgramId').value;
    document.querySelectorAll('.bulk-spec-row').forEach(row => {
        const match = (!progId || row.dataset.progId === progId);
        row.style.display = match ? '' : 'none';
        const cb = row.querySelector('.bulk-spec-enable');
        if (cb) cb.disabled = !match;
    });
}
filterBulkSpecs();
</script>

<?php require_once __DIR__ . '/footer.php'; ?>
