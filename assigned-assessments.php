<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
ob_start();

require_once __DIR__ . '/includes/auth-middleware.php';
$current_role = app_require_roles([1, 3]);
app_require_admin_for_delete_action('action', 'delete_assignment');
$can_delete_assignments = app_can_delete_assessment_records();

require 'config.php';
require_once 'includes/toast-helper.php';

$page_title = 'Assigned Assessments - Vimhans Academic';

if (!isset($_SESSION['assigned_csrf'])) {
    $_SESSION['assigned_csrf'] = bin2hex(random_bytes(32));
}

function assigned_esc($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

// 1. Ensure required columns exist safely (works even if live DB schema is older)
$has_form_url = false;
$has_code     = false;

try {
    $col_chk = $conn->query("SHOW COLUMNS FROM assigned_assessments LIKE 'access_token'");
    if ($col_chk && $col_chk->num_rows === 0) {
        $conn->query("ALTER TABLE assigned_assessments ADD COLUMN access_token VARCHAR(64) NULL UNIQUE AFTER status");
    }
} catch (Throwable $e) {
    // Ignore if already exists or ALTER not permitted
}

$form_url_chk = $conn->query("SHOW COLUMNS FROM assessments LIKE 'form_url'");
if ($form_url_chk && $form_url_chk->num_rows > 0) {
    $has_form_url = true;
} else {
    try {
        $conn->query("ALTER TABLE assessments ADD COLUMN form_url VARCHAR(255) NULL DEFAULT NULL AFTER title");
        $has_form_url = true;
    } catch (Throwable $e) {
        $has_form_url = false;
    }
}

$code_chk = $conn->query("SHOW COLUMNS FROM assessments LIKE 'code'");
if ($code_chk && $code_chk->num_rows > 0) {
    $has_code = true;
} else {
    try {
        $conn->query("ALTER TABLE assessments ADD COLUMN code VARCHAR(50) NULL DEFAULT NULL AFTER title");
        $has_code = true;
    } catch (Throwable $e) {
        $has_code = false;
    }
}

// Backfill missing tokens safely
$missing_res = $conn->query("SELECT id FROM assigned_assessments WHERE access_token IS NULL OR access_token = ''");
if ($missing_res && $missing_res->num_rows > 0) {
    $upd = $conn->prepare("UPDATE assigned_assessments SET access_token = ? WHERE id = ? LIMIT 1");
    if ($upd) {
        while ($m = $missing_res->fetch_assoc()) {
            $tok = bin2hex(random_bytes(16));
            $mid = (int) $m['id'];
            $upd->bind_param('si', $tok, $mid);
            $upd->execute();
        }
        $upd->close();
    }
}

// 2. Handle Delete / Revoke Assignment (Admin Only — enforced by middleware above)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_assignment') {
    $csrf   = $_POST['csrf_token'] ?? '';
    $del_id = (int) ($_POST['assign_id'] ?? 0);

    if (is_string($csrf) && hash_equals($_SESSION['assigned_csrf'], $csrf) && $del_id > 0) {
        $del_stmt = $conn->prepare(
            "DELETE aa FROM assigned_assessments aa
             INNER JOIN users u ON u.id = aa.patient_id AND u.role_id = 2 AND u.patient_id = " . (int) PATIENT_SCOPE_ID . "
             WHERE aa.id = ?"
        );
        if ($del_stmt) {
            $del_stmt->bind_param('i', $del_id);
            if ($del_stmt->execute() && $del_stmt->affected_rows > 0) {
                $_SESSION['success_msg'] = 'Assigned assessment removed successfully.';
            } else {
                $_SESSION['error_msg'] = 'Record not found or already removed.';
            }
            $del_stmt->close();
        } else {
            $_SESSION['error_msg'] = 'Could not process delete request.';
        }
    } else {
        $_SESSION['error_msg'] = 'Invalid request. Please try again.';
    }
    header('Location: assigned-assessments.php');
    exit;
}

function build_assigned_url(string $form_url, string $token): string
{
    $scheme   = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host     = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $base_dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
    $target   = trim($form_url) !== '' ? ltrim(trim($form_url), '/') : 'take-assessment.php';
    $sep      = (strpos($target, '?') !== false) ? '&' : '?';
    return "{$scheme}://{$host}{$base_dir}/{$target}{$sep}token=" . urlencode($token);
}

// 3. Filters
$filter_status = trim((string) ($_GET['status'] ?? ''));
$filter_asmt   = (int) ($_GET['assessment_id'] ?? 0);

// Fetch Assessments for Filter Dropdown (safe column selection)
$asmt_list = [];
$dropdown_code_col = $has_code ? 'code' : "'' AS code";
$a_res = $conn->query("SELECT id, title, {$dropdown_code_col} FROM assessments ORDER BY title ASC");
if ($a_res) {
    while ($a = $a_res->fetch_assoc()) {
        $asmt_list[] = $a;
    }
}

// 4. Fetch All Assigned Assessments (Admin & Doctor both see all records in scope)
$scope  = (int) PATIENT_SCOPE_ID;
$where  = [];
$params = [];
$types  = '';

if ($filter_status !== '' && in_array($filter_status, ['Pending', 'Completed'], true)) {
    $where[]  = 'aa.status = ?';
    $params[] = $filter_status;
    $types   .= 's';
}
if ($filter_asmt > 0) {
    $where[]  = 'aa.assessment_id = ?';
    $params[] = $filter_asmt;
    $types   .= 'i';
}

$sql_code_col     = $has_code ? 'a.code AS assessment_code' : "'' AS assessment_code";
$sql_form_url_col = $has_form_url ? 'a.form_url' : "'' AS form_url";

$sql = "
    SELECT aa.id, aa.status, aa.assigned_date, aa.access_token,
           u.first_name, u.last_name, u.phone, u.email,
           a.title AS assessment_title, {$sql_code_col}, {$sql_form_url_col}
    FROM assigned_assessments aa
    INNER JOIN users u ON u.id = aa.patient_id AND u.role_id = 2 AND u.patient_id = {$scope}
    INNER JOIN assessments a ON a.id = aa.assessment_id
";
if (!empty($where)) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
$sql .= ' ORDER BY aa.id DESC';

$records = [];
if (!empty($params)) {
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        $stmt->bind_param($types, ...$params);
        if ($stmt->execute()) {
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $records[] = $row;
            }
        }
        $stmt->close();
    }
} else {
    $res = $conn->query($sql);
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $records[] = $row;
        }
    }
}

// 5. Overall KPI counts (All records in PATIENT_SCOPE_ID for both Admin & Doctor)
$kpi = ['total' => 0, 'pending' => 0, 'completed' => 0];
$kpi_sql = "
    SELECT COUNT(*) AS total,
           SUM(CASE WHEN LOWER(aa.status) = 'completed' THEN 1 ELSE 0 END) AS completed,
           SUM(CASE WHEN LOWER(aa.status) != 'completed' THEN 1 ELSE 0 END) AS pending
    FROM assigned_assessments aa
    INNER JOIN users u ON u.id = aa.patient_id AND u.role_id = 2 AND u.patient_id = {$scope}
";
$kpi_res = $conn->query($kpi_sql);
if ($kpi_res && ($k = $kpi_res->fetch_assoc())) {
    $kpi['total']     = (int) ($k['total'] ?? 0);
    $kpi['pending']   = (int) ($k['pending'] ?? 0);
    $kpi['completed'] = (int) ($k['completed'] ?? 0);
}

$flash_success = $_SESSION['success_msg'] ?? '';
$flash_error   = $_SESSION['error_msg'] ?? '';
unset($_SESSION['success_msg'], $_SESSION['error_msg']);

require 'layout/base.php';

if ($flash_success !== '') {
    render_app_toast('success', $flash_success, '', 3500);
}
if ($flash_error !== '') {
    render_app_toast('error', $flash_error, '', 4000);
}
?>

<style>
    .border-teal { border-color: #0f766e !important; }
    .bg-teal { background-color: #0f766e !important; color: #fff !important; }
    .text-teal { color: #0f766e !important; }
    .btn-teal { background-color: #0f766e; border-color: #0f766e; color: #fff; font-weight: 600; }
    .btn-teal:hover, .btn-teal:focus { background-color: #115e59; border-color: #115e59; color: #fff; }

    .kpi-card {
        border: 1px solid #e2e8f0;
        border-radius: 10px;
        background: #fff;
        padding: 14px 18px;
        display: flex;
        justify-content: space-between;
        align-items: center;
    }
    .kpi-icon {
        width: 40px;
        height: 40px;
        border-radius: 10px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 18px;
    }

    #assignedTable {
        border-collapse: separate;
        border-spacing: 0;
        border: 1px solid #e2e8f0;
        border-radius: 10px;
        overflow: hidden;
    }
    #assignedTable thead th {
        background: linear-gradient(180deg, #f8fafc 0%, #f1f5f9 100%);
        color: #334155;
        font-size: 12px;
        font-weight: 700;
        letter-spacing: 0.04em;
        text-transform: uppercase;
        border-bottom: 2px solid #cbd5e1;
        padding: 0.75rem 0.85rem !important;
        white-space: nowrap;
    }
    #assignedTable tbody td {
        padding: 0.7rem 0.85rem !important;
        vertical-align: middle;
        border-bottom: 1px solid #f1f5f9;
        font-size: 13.5px;
    }
    #assignedTable tbody tr:hover { background-color: #f0fdfa !important; }

    .badge-code {
        background: #f0fdfa;
        color: #0f766e;
        border: 1px solid #99f6e4;
        font-weight: 700;
        font-size: 11px;
        padding: 2px 7px;
        border-radius: 5px;
    }
    .link-preview-input {
        max-width: 190px;
        font-size: 11.5px;
        background: #f8fafc;
        color: #475569;
    }
    .act-btn {
        padding: 4px 8px;
        font-size: 12px;
        font-weight: 600;
        border-radius: 6px;
        display: inline-flex;
        align-items: center;
        gap: 4px;
    }
</style>

<div class="container-xl py-3">

    <!-- Page Header -->
    <div class="card border-0 border-top border-4 border-teal shadow-sm rounded-3 mb-3">
        <div class="card-body py-3 px-3 px-md-4 d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <h1 class="h5 fw-bold text-dark mb-0">Assigned Assessments</h1>
                <p class="text-muted small mb-0">View all patient assessment assignments, status, and shareable links.</p>
            </div>
            <a href="assign-assessments.php" class="btn btn-teal btn-sm px-3 py-2">
                <i class="bi bi-plus-lg me-1"></i> Assign Assessment
            </a>
        </div>
    </div>

    <!-- Summary KPI Row -->
    <div class="row g-3 mb-3">
        <div class="col-md-4">
            <div class="kpi-card shadow-sm">
                <div>
                    <div class="text-muted small fw-semibold text-uppercase">Total Assigned</div>
                    <div class="h4 fw-bold text-dark mb-0"><?php echo $kpi['total']; ?></div>
                </div>
                <div class="kpi-icon bg-teal"><i class="bi bi-clipboard2-check"></i></div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="kpi-card shadow-sm">
                <div>
                    <div class="text-muted small fw-semibold text-uppercase">Pending</div>
                    <div class="h4 fw-bold text-warning-emphasis mb-0"><?php echo $kpi['pending']; ?></div>
                </div>
                <div class="kpi-icon bg-warning-subtle text-warning-emphasis"><i class="bi bi-hourglass-split"></i></div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="kpi-card shadow-sm">
                <div>
                    <div class="text-muted small fw-semibold text-uppercase">Completed</div>
                    <div class="h4 fw-bold text-success mb-0"><?php echo $kpi['completed']; ?></div>
                </div>
                <div class="kpi-icon bg-success-subtle text-success"><i class="bi bi-check2-circle"></i></div>
            </div>
        </div>
    </div>

    <!-- Filter Bar -->
    <div class="card border-0 shadow-sm rounded-3 mb-3">
        <div class="card-body py-2 px-3 px-md-4">
            <form method="GET" class="row g-2 align-items-end">
                <div class="col-md-5">
                    <label class="form-label small fw-semibold text-secondary mb-1">Filter by Assessment</label>
                    <select name="assessment_id" class="form-select form-select-sm">
                        <option value="0">All Assessments</option>
                        <?php foreach ($asmt_list as $a): ?>
                            <option value="<?php echo (int) $a['id']; ?>" <?php echo $filter_asmt === (int) $a['id'] ? 'selected' : ''; ?>>
                                <?php echo assigned_esc($a['title']); ?>
                                <?php echo !empty($a['code']) ? ' (' . assigned_esc($a['code']) . ')' : ''; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label small fw-semibold text-secondary mb-1">Status</label>
                    <select name="status" class="form-select form-select-sm">
                        <option value="">All Status</option>
                        <option value="Pending" <?php echo $filter_status === 'Pending' ? 'selected' : ''; ?>>Pending</option>
                        <option value="Completed" <?php echo $filter_status === 'Completed' ? 'selected' : ''; ?>>Completed</option>
                    </select>
                </div>
                <div class="col-md-4 d-flex gap-2">
                    <button type="submit" class="btn btn-teal btn-sm px-3">
                        <i class="bi bi-funnel me-1"></i> Apply
                    </button>
                    <a href="assigned-assessments.php" class="btn btn-outline-secondary btn-sm px-3">
                        <i class="bi bi-arrow-counterclockwise me-1"></i> Reset
                    </a>
                </div>
            </form>
        </div>
    </div>

    <!-- Main Data Table -->
    <div class="card border-0 shadow-sm rounded-3">
        <div class="card-body p-3 p-md-4">
            <div class="table-responsive">
                <table class="table align-middle w-100 custom-datatable" id="assignedTable" data-order='[]'>
                    <thead>
                        <tr>
                            <th class="text-center" style="width: 60px;">Sr. No.</th>
                            <th>Patient Details</th>
                            <th>Assessment</th>
                            <th class="text-center" style="width: 140px;">Assigned Date</th>
                            <th class="text-center" style="width: 105px;">Status</th>
                            <th>Assessment Link</th>
                            <?php if ($can_delete_assignments): ?>
                                <th class="text-center" style="width: 75px;">Action</th>
                            <?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php $sr = 1;
                        foreach ($records as $r):
                            $full_name = trim(($r['first_name'] ?? '') . ' ' . (($r['last_name'] ?? '') === '.' ? '' : ($r['last_name'] ?? '')));
                            $is_done   = strtolower((string) $r['status']) === 'completed';
                            $share_url = build_assigned_url((string) ($r['form_url'] ?? ''), (string) $r['access_token']);
                            $wa_phone  = preg_replace('/\D+/', '', (string) ($r['phone'] ?? ''));
                            $wa_text   = urlencode("Hello {$full_name}, please complete your {$r['assessment_title']} assessment here: {$share_url}");
                            $wa_url    = $wa_phone !== '' ? "https://wa.me/{$wa_phone}?text={$wa_text}" : "https://wa.me/?text={$wa_text}";
                        ?>
                            <tr>
                                <td class="text-center fw-bold text-secondary"><?php echo $sr++; ?></td>

                                <td>
                                    <div class="fw-semibold text-dark"><?php echo assigned_esc($full_name); ?></div>
                                    <div class="text-muted small">
                                        <i class="bi bi-telephone me-1"></i><?php echo assigned_esc($r['phone'] ?? '-'); ?>
                                        <?php if (!empty($r['email'])): ?>
                                            <span class="ms-2"><i class="bi bi-envelope me-1"></i><?php echo assigned_esc($r['email']); ?></span>
                                        <?php endif; ?>
                                    </div>
                                </td>

                                <td>
                                    <span class="fw-semibold text-dark"><?php echo assigned_esc($r['assessment_title']); ?></span>
                                    <?php if (!empty($r['assessment_code'])): ?>
                                        <span class="badge-code ms-1"><?php echo assigned_esc($r['assessment_code']); ?></span>
                                    <?php endif; ?>
                                </td>

                                <td class="text-center text-muted small">
                                    <?php echo !empty($r['assigned_date']) ? date('d M Y, h:i A', strtotime($r['assigned_date'])) : '-'; ?>
                                </td>

                                <td class="text-center">
                                    <?php if ($is_done): ?>
                                        <span class="badge rounded-pill bg-success-subtle text-success border border-success-subtle px-3 py-1">Completed</span>
                                    <?php else: ?>
                                        <span class="badge rounded-pill bg-warning-subtle text-warning-emphasis border border-warning-subtle px-3 py-1">Pending</span>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <?php if ($is_done): ?>
                                        <div class="d-inline-flex align-items-center gap-2 px-2 py-1 rounded-2 bg-light border text-secondary small">
                                            <i class="bi bi-lock-fill text-success"></i>
                                            <span class="fw-semibold">Link Closed</span>
                                            <span class="text-muted">(Submitted)</span>
                                        </div>
                                    <?php else: ?>
                                        <div class="d-flex align-items-center gap-1 flex-nowrap">
                                            <input type="text" class="form-control form-control-sm link-preview-input" value="<?php echo assigned_esc($share_url); ?>" readonly onclick="this.select()">
                                            <button type="button" class="btn btn-outline-secondary act-btn btn-copy-link" data-link="<?php echo assigned_esc($share_url); ?>" title="Copy Link">
                                                <i class="bi bi-clipboard"></i>
                                            </button>
                                            <a href="<?php echo assigned_esc($share_url); ?>" target="_blank" class="btn btn-outline-primary act-btn" title="Open Link">
                                                <i class="bi bi-box-arrow-up-right"></i>
                                            </a>
                                            <a href="<?php echo assigned_esc($wa_url); ?>" target="_blank" class="btn btn-outline-success act-btn" title="Share on WhatsApp">
                                                <i class="bi bi-whatsapp"></i>
                                            </a>
                                        </div>
                                    <?php endif; ?>
                                </td>

                                <?php if ($can_delete_assignments): ?>
                                    <td class="text-center">
                                        <button type="button"
                                                class="btn btn-outline-danger act-btn btn-delete-assign"
                                                data-id="<?php echo (int) $r['id']; ?>"
                                                data-name="<?php echo assigned_esc($full_name . ' — ' . $r['assessment_title']); ?>"
                                                title="Remove Assignment">
                                            <i class="bi bi-trash"></i>
                                        </button>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php if ($can_delete_assignments): ?>
<!-- Delete Confirmation Modal -->
<div class="modal fade" id="deleteAssignModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm" style="max-width: 370px;">
        <form method="POST" class="modal-content border-0 shadow-lg rounded-4 overflow-hidden">
            <input type="hidden" name="csrf_token" value="<?php echo assigned_esc($_SESSION['assigned_csrf']); ?>">
            <input type="hidden" name="action" value="delete_assignment">
            <input type="hidden" name="assign_id" id="deleteAssignId" value="">

            <div class="modal-body text-center p-4">
                <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-danger-subtle text-danger mb-2" style="width:48px;height:48px;font-size:20px;">
                    <i class="bi bi-trash"></i>
                </div>
                <h5 class="fw-bold text-dark mb-1">Remove Assignment?</h5>
                <p class="text-muted small mb-0" id="deleteAssignLabel"></p>
            </div>
            <div class="modal-footer border-0 bg-light justify-content-center gap-2 py-3">
                <button type="button" class="btn btn-outline-secondary btn-sm fw-semibold px-4" data-bs-dismiss="modal">No</button>
                <button type="submit" class="btn btn-danger btn-sm fw-semibold px-4">Yes, Remove</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php require 'layout/footer.php'; ?>
<script>
$(document).ready(function () {
    // Keep DB DESC order, always number Sr. No. 1, 2, 3... (ASC)
    if ($.fn.DataTable && $.fn.DataTable.isDataTable('#assignedTable')) {
        const dt = $('#assignedTable').DataTable();
        function updateSrNo() {
            let i = 1;
            dt.column(0, { search: 'applied', order: 'applied' }).nodes().each(function (cell) {
                cell.innerHTML = i++;
            });
        }
        dt.order([]).draw(false);
        updateSrNo();
        dt.on('order.dt search.dt draw.dt', updateSrNo);
    }

    // 1-Click Copy Link
    $(document).on('click', '.btn-copy-link', function () {
        const $btn = $(this);
        const link = $btn.data('link');
        navigator.clipboard.writeText(link).then(function () {
            const orig = $btn.html();
            $btn.html('<i class="bi bi-check2"></i>').addClass('btn-success text-white').removeClass('btn-outline-secondary');
            setTimeout(function () {
                $btn.html(orig).removeClass('btn-success text-white').addClass('btn-outline-secondary');
            }, 1600);
        });
    });

    <?php if ($can_delete_assignments): ?>
    // Delete Confirmation Modal
    const deleteModal = new bootstrap.Modal(document.getElementById('deleteAssignModal'));
    $(document).on('click', '.btn-delete-assign', function () {
        $('#deleteAssignId').val($(this).data('id'));
        $('#deleteAssignLabel').text($(this).data('name'));
        deleteModal.show();
    });
    <?php endif; ?>
});
</script>
<?php ob_end_flush(); ?>
