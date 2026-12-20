<?php
if (session_status() === PHP_SESSION_NONE) session_start();
ob_start();
require_once __DIR__ . '/includes/auth-middleware.php';
app_require_roles([1, 3]);
app_require_admin_for_delete_action('action', 'delete');
$can_delete_assessments = app_can_delete_assessment_records();
require 'config.php';
require_once 'includes/toast-helper.php';

$page_title = 'Assessments - Vimhans Academic';
$error_msg = '';
$success_msg = '';

if (!isset($_SESSION['assessments_crud_csrf'])) {
    $_SESSION['assessments_crud_csrf'] = bin2hex(random_bytes(32));
}

// 1. Ensure `assessments` table & columns exist
$conn->query("
    CREATE TABLE IF NOT EXISTS assessments (
        id INT AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(150) NOT NULL,
        code VARCHAR(50) NULL,
        description TEXT NULL,
        form_url VARCHAR(255) NULL,
        max_score INT DEFAULT 0,
        status ENUM('Active', 'Inactive') DEFAULT 'Active',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

$extra_columns = [
    'code'        => "ALTER TABLE assessments ADD COLUMN code VARCHAR(50) NULL AFTER title",
    'description' => "ALTER TABLE assessments ADD COLUMN description TEXT NULL AFTER code",
    'form_url'    => "ALTER TABLE assessments ADD COLUMN form_url VARCHAR(255) NULL AFTER description",
    'max_score'   => "ALTER TABLE assessments ADD COLUMN max_score INT DEFAULT 0 AFTER form_url",
    'status'      => "ALTER TABLE assessments ADD COLUMN status ENUM('Active','Inactive') DEFAULT 'Active' AFTER max_score",
];
foreach ($extra_columns as $col => $sql) {
    $chk = $conn->query("SHOW COLUMNS FROM assessments LIKE '{$col}'");
    if ($chk && $chk->num_rows === 0) {
        $conn->query($sql);
    }
}

// 2. Handle Create / Update / Toggle Status / Delete POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token  = $_POST['csrf_token'] ?? '';
    $action = $_POST['action'] ?? '';

    if (!is_string($token) || !hash_equals($_SESSION['assessments_crud_csrf'], $token)) {
        $error_msg = 'Session expired. Please reload and try again.';
    } elseif ($action === 'create' || $action === 'update') {
        $id          = (int) ($_POST['id'] ?? 0);
        $title       = trim((string) ($_POST['title'] ?? ''));
        $code        = strtoupper(trim((string) ($_POST['code'] ?? '')));
        $description = trim((string) ($_POST['description'] ?? ''));
        $form_url    = trim((string) ($_POST['form_url'] ?? ''));
        $max_score   = max(0, (int) ($_POST['max_score'] ?? 0));
        $status      = ($_POST['status'] ?? 'Active') === 'Inactive' ? 'Inactive' : 'Active';

        if ($title === '' || $code === '' || $form_url === '') {
            $error_msg = 'Assessment Name, Short Code, and Form URL are required.';
        } else {
            if ($action === 'create') {
                $stmt = $conn->prepare("INSERT INTO assessments (title, code, description, form_url, max_score, status) VALUES (?, ?, ?, ?, ?, ?)");
                $stmt->bind_param('ssssis', $title, $code, $description, $form_url, $max_score, $status);
                if ($stmt->execute()) {
                    $success_msg = 'Assessment created successfully!';
                } else {
                    $error_msg = 'Failed to create assessment.';
                }
                $stmt->close();
            } else {
                $stmt = $conn->prepare("UPDATE assessments SET title = ?, code = ?, description = ?, form_url = ?, max_score = ?, status = ? WHERE id = ? LIMIT 1");
                $stmt->bind_param('ssssisi', $title, $code, $description, $form_url, $max_score, $status, $id);
                if ($stmt->execute()) {
                    $success_msg = 'Assessment updated successfully!';
                } else {
                    $error_msg = 'Failed to update assessment.';
                }
                $stmt->close();
            }
        }
    } elseif ($action === 'toggle_status') {
        $id         = (int) ($_POST['id'] ?? 0);
        $new_status = ($_POST['new_status'] ?? '') === 'Inactive' ? 'Inactive' : 'Active';
        if ($id > 0) {
            $stmt = $conn->prepare("UPDATE assessments SET status = ? WHERE id = ? LIMIT 1");
            $stmt->bind_param('si', $new_status, $id);
            if ($stmt->execute()) {
                $success_msg = "Assessment status changed to {$new_status}!";
            } else {
                $error_msg = 'Failed to update status.';
            }
            $stmt->close();
        }
    } elseif ($action === 'delete') {
        $id = (int) ($_POST['id'] ?? 0);
        if ($id > 0) {
            $stmt = $conn->prepare("DELETE FROM assessments WHERE id = ? LIMIT 1");
            $stmt->bind_param('i', $id);
            if ($stmt->execute()) {
                $success_msg = 'Assessment deleted successfully!';
            } else {
                $error_msg = 'Could not delete assessment. It may be linked to existing records.';
            }
            $stmt->close();
        }
    }
}

// 3. Fetch all assessments in DESC order
$assessments = [];
$res = $conn->query("SELECT * FROM assessments ORDER BY id DESC");
if ($res) {
    while ($row = $res->fetch_assoc()) {
        $assessments[] = $row;
    }
}

function asmt_esc($val): string {
    return htmlspecialchars((string) $val, ENT_QUOTES, 'UTF-8');
}

require 'layout/base.php';
echo '<link rel="stylesheet" href="assets/css/assessment.css">';

if ($success_msg !== '') {
    render_app_toast('success', $success_msg, '', 2500);
}
if ($error_msg !== '') {
    render_app_toast('error', $error_msg, '', 3500);
}
?>

<!-- Client-side Validation Error Toast -->
<div id="asmtJsToast" class="asmt-js-toast" role="alert" aria-live="assertive">
    <div class="d-flex align-items-center gap-2">
        <i class="bi bi-exclamation-circle-fill fs-5"></i>
        <span id="asmtJsToastMsg"></span>
    </div>
    <button type="button" id="asmtJsToastClose" class="asmt-js-toast-close" aria-label="Close">&times;</button>
</div>

<div class="container-xl py-3">
    <!-- Header Card -->
    <div class="card border-0 border-top border-4 border-teal shadow-sm rounded-3 mb-3">
        <div class="card-body py-3 px-3 px-md-4 d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <h1 class="h5 fw-bold text-dark mb-0">Assessments</h1>
                <p class="text-muted small mb-0">Create, edit, toggle status, and manage clinical assessments.</p>
            </div>
            <button type="button" class="btn btn-teal btn-sm fw-semibold d-inline-flex align-items-center gap-1 px-3 py-2" id="openCreateModalBtn">
                <i class="bi bi-plus-lg"></i> Create Assessment
            </button>
        </div>
    </div>

    <!-- Table Card -->
    <div class="card border-0 shadow-sm rounded-3">
        <div class="card-header bg-white border-bottom py-3 px-3 px-md-4 d-flex justify-content-between align-items-center">
            <span class="fw-bold text-dark d-inline-flex align-items-center gap-2" style="font-size: 15px;">
                <i class="bi bi-list-ul text-teal"></i>
                Assessment Directory
                <span class="badge bg-teal rounded-pill"><?php echo count($assessments); ?></span>
            </span>
        </div>

        <div class="card-body p-3 p-md-4">
            <div class="table-responsive">
                <table class="table align-middle w-100 custom-datatable" id="assessmentsTable" data-order='[]'>
                    <thead>
                        <tr>
                            <th class="text-center" style="width: 70px;">Sr. No.</th>
                            <th>Assessment Name</th>
                            <th class="text-center" style="width: 90px;">Info</th>
                            <th class="text-center" style="width: 100px;">Code</th>
                            <th style="width: 180px;">Form URL</th>
                            <th class="text-center" style="width: 110px;">Max Score</th>
                            <th class="text-center" style="width: 115px;">Status</th>
                            <th class="text-end" style="width: 145px;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php $sr = 1; 
                        foreach ($assessments as $row):
                            $is_active   = ($row['status'] ?? 'Active') === 'Active';
                            $next_status = $is_active ? 'Inactive' : 'Active';
                            $desc        = trim((string) ($row['description'] ?? ''));
                        ?>
                            <tr>
                                <td class="text-center fw-bold text-secondary"><?php echo $sr++; ?></td>

                                <td class="fw-semibold text-dark">
                                    <?php echo asmt_esc($row['title']); ?>
                                </td>

                                <!-- Green Info Icon with Hover Tooltip -->
                                <td class="text-center">
                                    <?php if ($desc !== ''): ?>
                                        <span
                                            class="desc-info-icon"
                                            data-bs-toggle="tooltip"
                                            data-bs-placement="top"
                                            data-bs-title="<?php echo asmt_esc($desc); ?>"
                                            tabindex="0"
                                            aria-label="View description"
                                        >
                                            <i class="bi bi-info-circle-fill"></i>
                                        </span>
                                    <?php else: ?>
                                        <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </td>

                                <td class="text-center">
                                    <?php if (!empty($row['code'])): ?>
                                        <span class="badge-code"><?php echo asmt_esc($row['code']); ?></span>
                                    <?php else: ?>
                                        <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <?php if (!empty($row['form_url'])): ?>
                                        <a href="<?php echo asmt_esc($row['form_url']); ?>" class="text-decoration-none fw-semibold text-teal" target="_blank">
                                            <?php echo asmt_esc($row['form_url']); ?> <i class="bi bi-box-arrow-up-right ms-1 small"></i>
                                        </a>
                                    <?php else: ?>
                                        <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </td>

                                <td class="text-center">
                                    <span class="badge-score"><?php echo (int) ($row['max_score'] ?? 0); ?></span>
                                </td>

                                <td class="text-center">
                                    <span class="badge rounded-pill px-3 py-2 <?php echo $is_active ? 'bg-success-subtle text-success border border-success-subtle' : 'bg-danger-subtle text-danger border border-danger-subtle'; ?>" style="font-size: 12px;">
                                        <span class="status-dot <?php echo $is_active ? 'bg-success' : 'bg-danger'; ?>"></span><?php echo $is_active ? 'Active' : 'Inactive'; ?>
                                    </span>
                                </td>

                                <td class="text-end">
                                    <div class="d-inline-flex align-items-center gap-2">
                                        <!-- Status Change Button (Active = Green, Inactive = Red) -->
                                        <button
                                            type="button"
                                            class="btn-action-soft <?php echo $is_active ? 'btn-action-status-active' : 'btn-action-status-inactive'; ?> btn-toggle-status"
                                            data-id="<?php echo (int) $row['id']; ?>"
                                            data-title="<?php echo asmt_esc($row['title']); ?>"
                                            data-next-status="<?php echo $next_status; ?>"
                                            data-bs-toggle="tooltip"
                                            data-bs-title="<?php echo $is_active ? 'Active (Click to Deactivate)' : 'Inactive (Click to Activate)'; ?>"
                                        >
                                            <i class="bi <?php echo $is_active ? 'bi-toggle-on' : 'bi-toggle-off'; ?>"></i>
                                        </button>

                                        <!-- Edit Button -->
                                        <button
                                            type="button"
                                            class="btn-action-soft btn-action-edit btn-edit-asmt"
                                            data-asmt='<?php echo asmt_esc(json_encode($row, JSON_UNESCAPED_UNICODE)); ?>'
                                            data-bs-toggle="tooltip"
                                            data-bs-title="Edit Assessment"
                                        >
                                            <i class="bi bi-pencil-square"></i>
                                        </button>

                                        <?php if ($can_delete_assessments): ?>
                                        <!-- Delete Button -->
                                        <button
                                            type="button"
                                            class="btn-action-soft btn-action-delete btn-delete-asmt"
                                            data-id="<?php echo (int) $row['id']; ?>"
                                            data-title="<?php echo asmt_esc($row['title']); ?>"
                                            data-bs-toggle="tooltip"
                                            data-bs-title="Delete Assessment"
                                        >
                                            <i class="bi bi-trash"></i>
                                        </button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Create / Edit Modal -->
<div class="modal fade" id="assessmentModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="post" class="modal-content border-0 shadow rounded-3 overflow-hidden" id="assessmentForm" novalidate>
            <div class="modal-header bg-teal py-2 px-3">
                <h5 class="modal-title fw-bold fs-6" id="assessmentModalTitle">Create Assessment</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-3">
                <input type="hidden" name="csrf_token" value="<?php echo asmt_esc($_SESSION['assessments_crud_csrf']); ?>">
                <input type="hidden" name="action" id="asmtAction" value="create">
                <input type="hidden" name="id" id="asmtId" value="0">

                <div class="mb-2">
                    <label class="form-label fw-semibold small mb-1" for="asmtTitle">Assessment Name <span class="text-danger">*</span></label>
                    <input type="text" class="form-control form-control-sm" id="asmtTitle" name="title" placeholder="e.g., Beck Depression Inventory (BDI)">
                    <div class="field-error">This field is required</div>
                </div>

                <div class="row g-2 mb-2">
                    <div class="col-6">
                        <label class="form-label fw-semibold small mb-1" for="asmtCode">Short Code <span class="text-danger">*</span></label>
                        <input type="text" class="form-control form-control-sm" id="asmtCode" name="code" placeholder="e.g., BDI">
                        <div class="field-error">This field is required</div>
                    </div>
                    <div class="col-6">
                        <label class="form-label fw-semibold small mb-1" for="asmtMaxScore">Max Score</label>
                        <input type="number" class="form-control form-control-sm" id="asmtMaxScore" name="max_score" min="0" value="0">
                    </div>
                </div>

                <div class="row g-2 mb-2">
                    <div class="col-7">
                        <label class="form-label fw-semibold small mb-1" for="asmtFormUrl">Form File / URL <span class="text-danger">*</span></label>
                        <input type="text" class="form-control form-control-sm" id="asmtFormUrl" name="form_url" placeholder="e.g., bdi-assessments.php">
                        <div class="field-error">This field is required</div>
                    </div>
                    <div class="col-5">
                        <label class="form-label fw-semibold small mb-1" for="asmtStatus">Status</label>
                        <select class="form-select form-select-sm" id="asmtStatus" name="status">
                            <option value="Active">Active</option>
                            <option value="Inactive">Inactive</option>
                        </select>
                    </div>
                </div>

                <div class="mb-0">
                    <label class="form-label fw-semibold small mb-1" for="asmtDescription">Description</label>
                    <textarea class="form-control form-control-sm" id="asmtDescription" name="description" rows="3" placeholder="Brief clinical purpose or instructions..."></textarea>
                </div>
            </div>
            <div class="modal-footer bg-light py-2 px-3">
                <button type="button" class="btn btn-outline-secondary btn-sm px-3" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-teal btn-sm fw-semibold px-3 d-inline-flex align-items-center gap-1">
                    <i class="bi bi-check2-circle"></i> Save
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Yes / No Confirmation Modal (Status Change & Delete) -->
<div class="modal fade" id="confirmActionModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm" style="max-width: 380px;">
        <form method="post" class="modal-content border-0 shadow-lg rounded-4 overflow-hidden">
            <input type="hidden" name="csrf_token" value="<?php echo asmt_esc($_SESSION['assessments_crud_csrf']); ?>">
            <input type="hidden" name="action" id="confirmActionType" value="">
            <input type="hidden" name="id" id="confirmActionId" value="0">
            <input type="hidden" name="new_status" id="confirmNewStatus" value="">

            <div class="modal-body text-center p-4">
                <div class="confirm-icon-circle" id="confirmIconWrap">
                    <i class="bi" id="confirmIcon"></i>
                </div>
                <h5 class="fw-bold text-dark mb-2" id="confirmModalTitle">Confirm Action</h5>
                <p class="text-muted small mb-0" id="confirmModalMessage">Are you sure you want to proceed?</p>
            </div>

            <div class="modal-footer border-0 bg-light justify-content-center gap-2 py-3">
                <button type="button" class="btn btn-outline-secondary btn-sm fw-semibold px-4" data-bs-dismiss="modal">
                    No
                </button>
                <button type="submit" class="btn btn-sm fw-semibold px-4" id="confirmYesBtn">
                    Yes
                </button>
            </div>
        </form>
    </div>
</div>

<?php require 'layout/footer.php'; ?>
<script src="assets/js/assessment.js"></script>
<?php ob_end_flush(); ?>
