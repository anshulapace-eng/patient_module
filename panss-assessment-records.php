<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
ob_start();

require 'config.php';
require 'panss-assessment-schema.php';
require_once 'assessment-session.php';

if (!isset($_SESSION['user_login']) || (int) ($_SESSION['role'] ?? 0) !== 1) {
    header('Location: login.php');
    exit;
}

$page_title = 'PANSS Assessment Records - Vimhans Academic';
$records = [];
$load_error = '';
$panss_schema_ready = $panss_schema_ready && assessment_session_ensure_schema($conn, 'panss_assessments');
$action_success = '';
$action_error = '';

if (!isset($_SESSION['panss_csrf_token'])) {
    $_SESSION['panss_csrf_token'] = bin2hex(random_bytes(32));
}

// Ensure filled_by_type column exists before querying
$has_filled_by_col = false;
if ($panss_schema_ready) {
    $col_check = $conn->query("SHOW COLUMNS FROM panss_assessments LIKE 'filled_by_type'");
    if ($col_check && $col_check->num_rows > 0) {
        $has_filled_by_col = true;
    } else {
        $has_filled_by_col = (bool) $conn->query(
            "ALTER TABLE panss_assessments ADD COLUMN filled_by_type VARCHAR(20) NOT NULL DEFAULT 'clinician'"
        );
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_assessment'])) {
    $posted_token = $_POST['csrf_token'] ?? '';
    $assessment_id = filter_var($_POST['assessment_id'] ?? null, FILTER_VALIDATE_INT);

    if (!is_string($posted_token) || !hash_equals($_SESSION['panss_csrf_token'], $posted_token)) {
        $action_error = 'Your session token expired. Please try again.';
    } elseif ($assessment_id === false || $assessment_id < 1) {
        $action_error = 'Invalid assessment reference.';
    } elseif (!$panss_schema_ready) {
        $action_error = 'Assessment records are unavailable. Please try again later.';
    } else {
        $delete_stmt = $conn->prepare(
            'DELETE p FROM panss_assessments p
             INNER JOIN users u ON u.id = p.patient_id
                 AND u.role_id = 2
                 AND u.patient_id = ' . PATIENT_SCOPE_ID . '
             WHERE p.id = ?'
        );
        if (!$delete_stmt) {
            error_log('PANSS delete prepare failed: ' . $conn->error);
            $action_error = 'The assessment record could not be deleted. Please try again.';
        } else {
            $delete_stmt->bind_param('i', $assessment_id);
            if ($delete_stmt->execute() && $delete_stmt->affected_rows === 1) {
                $delete_stmt->close();
                $_SESSION['panss_action_success'] = 'Assessment record deleted successfully.';
                $_SESSION['panss_csrf_token'] = bin2hex(random_bytes(32));
                header('Location: ' . $_SERVER['PHP_SELF']);
                exit;
            }
            if ($delete_stmt->error !== '') {
                error_log('PANSS delete failed: ' . $delete_stmt->error);
            }
            $delete_stmt->close();
            $action_error = 'The assessment record could not be deleted. It may have already been removed.';
        }
    }
}

if (isset($_SESSION['panss_action_success'])) {
    $action_success = (string) $_SESSION['panss_action_success'];
    unset($_SESSION['panss_action_success']);
}

function panss_records_escape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

$filled_by_select = $has_filled_by_col ? "p.filled_by_type," : "'clinician' AS filled_by_type,";

$records_query = "SELECT p.id, p.patient_id, p.clinician_id, p.assessment_date, p.session_number,
        p.positive_score, p.negative_score, p.general_score, p.composite_score,
        p.score_data, p.clinical_notes, {$filled_by_select}
        TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(NULLIF(u.last_name, '.'), ''))) AS patient_name,
        TRIM(CONCAT(COALESCE(c.first_name, ''), ' ', COALESCE(NULLIF(c.last_name, '.'), ''))) AS clinician_name
    FROM panss_assessments p
    INNER JOIN users u ON u.id = p.patient_id
        AND u.role_id = 2
        AND u.patient_id = " . PATIENT_SCOPE_ID . "
    LEFT JOIN users c ON c.id = p.clinician_id
    ORDER BY p.assessment_date DESC, p.id DESC";

if (!$panss_schema_ready) {
    $load_error = 'Assessment records could not be loaded. Please contact the system administrator.';
} else {
    $records_result = $conn->query($records_query);
    if ($records_result) {
        while ($record = $records_result->fetch_assoc()) {
            $records[] = $record;
        }
    } else {
        error_log('PANSS records query failed: ' . $conn->error);
        $load_error = 'Assessment records could not be loaded. Please contact the system administrator.';
    }
}

require 'layout/base.php';
?>

<style>
    :root {
        --pr-primary: #0f766e;
        --pr-primary-dark: #115e59;
        --pr-primary-soft: #f0fdfa;
        --pr-primary-border: #99f6e4;
        --pr-border: #e2e8f0;
        --pr-border-soft: #f1f5f9;
        --pr-text: #0f172a;
        --pr-muted: #64748b;
        --pr-shadow: 0 4px 20px -2px rgba(15, 23, 42, 0.06), 0 2px 6px -1px rgba(15, 23, 42, 0.04);
    }

    .panss-records-page {
        max-width: 1440px;
        margin: 0 auto;
        padding: 24px 18px 48px;
        font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
    }

    /* Header Card */
    .panss-records-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 20px;
        margin-bottom: 22px;
        padding: 22px 26px;
        background: #fff;
        border: 1px solid var(--pr-border);
        border-top: 4px solid var(--pr-primary);
        border-radius: 14px;
        box-shadow: var(--pr-shadow);
    }

    .panss-eyebrow {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 3px 10px;
        border-radius: 999px;
        background: var(--pr-primary-soft);
        color: var(--pr-primary);
        border: 1px solid var(--pr-primary-border);
        font-size: 10.5px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.07em;
        margin-bottom: 8px;
    }

    .panss-records-header h1 {
        margin: 0 0 4px;
        color: var(--pr-text);
        font-size: 23px;
        font-weight: 700;
        letter-spacing: -0.01em;
    }

    .panss-records-header p {
        margin: 0;
        color: var(--pr-muted);
        font-size: 13.5px;
    }

    .panss-records-action {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        padding: 10px 16px;
        border-radius: 10px;
        background: var(--pr-primary);
        color: #fff;
        font-size: 13px;
        font-weight: 600;
        text-decoration: none;
        box-shadow: 0 3px 10px rgba(15, 118, 110, 0.22);
        transition: all 0.16s ease;
        white-space: nowrap;
    }

    .panss-records-action:hover {
        background: var(--pr-primary-dark);
        color: #fff;
        transform: translateY(-1px);
    }

    /* Main Panel */
    .panss-records-panel {
        overflow: hidden;
        border: 1px solid var(--pr-border);
        border-radius: 14px;
        background: #fff;
        box-shadow: var(--pr-shadow);
    }

    .panss-records-panel-heading {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 12px;
        padding: 15px 22px;
        background: linear-gradient(to right, #f8fafc, #f1f5f9);
        border-bottom: 1px solid var(--pr-border);
    }

    .panss-records-panel-heading h2 {
        margin: 0;
        color: var(--pr-text);
        font-size: 14px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.04em;
    }

    .records-count-pill {
        display: inline-flex;
        align-items: center;
        padding: 4px 12px;
        border-radius: 999px;
        background: var(--pr-primary-soft);
        color: var(--pr-primary);
        border: 1px solid var(--pr-primary-border);
        font-size: 12px;
        font-weight: 600;
    }

    /* Table Styling */
    .panss-records-table-wrap {
        padding: 14px 20px 20px;
    }

    .panss-records-table {
        width: 100%;
        border-collapse: separate;
        border-spacing: 0;
    }

    .panss-records-table thead th {
        background: #f8fafc;
        color: #475569;
        font-size: 11px;
        font-weight: 600;
        letter-spacing: 0.05em;
        text-transform: uppercase;
        padding: 12px 12px;
        border-top: 1px solid var(--pr-border);
        border-bottom: 1.5px solid var(--pr-border);
        white-space: nowrap;
    }

    .panss-records-table tbody tr {
        transition: background-color 0.15s ease;
    }

    .panss-records-table tbody tr:hover {
        background-color: #f8fafc;
    }

    .panss-records-table tbody td {
        padding: 13px 12px;
        border-bottom: 1px solid var(--pr-border-soft);
        color: #334155;
        font-size: 13px;
        font-weight: 400;
        vertical-align: middle;
    }

    .panss-records-table tbody tr:last-child td {
        border-bottom: 0;
    }

    .panss-date-cell,
    .panss-clinician-cell {
        font-weight: 400;
        color: #334155;
        white-space: nowrap;
    }

    .panss-records-client {
        display: block;
        color: var(--pr-text);
        font-weight: 500;
        font-size: 13px;
        white-space: nowrap;
    }

    .panss-session-meta {
        display: inline-block;
        margin-top: 3px;
        padding: 1px 6px;
        border-radius: 4px;
        background: #f1f5f9;
        color: #64748b;
        font-size: 11px;
        font-weight: 500;
        white-space: nowrap;
    }

    /* Color-Coded Score Badges (Lighter Weight) */
    .panss-score {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        padding: 4px 9px;
        border-radius: 6px;
        font-size: 12px;
        font-weight: 500;
        white-space: nowrap;
    }

    .panss-score-p { background: #eef2ff; color: #4338ca; border: 1px solid #e0e7ff; }
    .panss-score-n { background: #e0f2fe; color: #0369a1; border: 1px solid #bae6fd; }
    .panss-score-g { background: #f0fdfa; color: #0f766e; border: 1px solid #ccfbf1; }
    .panss-score-comp-pos { background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; }
    .panss-score-comp-neg { background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; }
    .panss-score-comp-zero { background: #f1f5f9; color: #334155; border: 1px solid #e2e8f0; }

    /* Filled By Badges */
    .filled-by-badge {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 3px 9px;
        border-radius: 999px;
        font-size: 11.5px;
        font-weight: 500;
        white-space: nowrap;
    }

    .filled-by-patient {
        background: #dcfce7;
        color: #15803d;
        border: 1px solid #bbf7d0;
    }

    .filled-by-clinician {
        background: #e0e7ff;
        color: #3730a3;
        border: 1px solid #c7d2fe;
    }

    /* Icon-Only Action Buttons */
    .panss-icon-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 32px;
        height: 32px;
        padding: 0;
        border-radius: 7px;
        font-size: 14px;
        transition: all 0.15s ease;
        cursor: pointer;
    }

    .panss-view-button {
        border: 1px solid var(--pr-primary-border);
        background: var(--pr-primary-soft);
        color: var(--pr-primary);
    }

    .panss-view-button:hover {
        background: var(--pr-primary);
        border-color: var(--pr-primary);
        color: #fff;
    }

    .panss-delete-button {
        border: 1px solid #fecaca;
        background: #fff;
        color: #dc2626;
    }

    .panss-delete-button:hover {
        background: #dc2626;
        border-color: #dc2626;
        color: #fff;
    }

    /* Toast */
    .panss-toast { position: fixed; top: 16px; right: 16px; z-index: 1100; display: flex; width: min(360px, calc(100vw - 32px)); align-items: center; gap: 13px; overflow: hidden; padding: 12px 16px; border-radius: 10px; color: #fff; box-shadow: 0 8px 20px rgba(15,23,42,.2); opacity: 1; transform: translateY(0); transition: opacity .25s ease, transform .25s ease; }
    .panss-toast-success { background: #0f766e; }
    .panss-toast-error { background: #dc2626; }
    .panss-toast.is-hiding { opacity: 0; transform: translateY(-8px); }
    .panss-toast-icon { display: grid; width: 34px; height: 34px; flex: 0 0 auto; place-items: center; border: 2px solid rgba(255,255,255,.9); border-radius: 50%; font-size: 15px; }
    .panss-toast-copy { min-width: 0; }
    .panss-toast-title { margin-right: 8px; font-size: 14px; font-weight: 700; }
    .panss-toast-message { font-size: 12.5px; }
    .panss-toast-progress { position: absolute; right: 0; bottom: 0; left: 0; height: 3px; background: rgba(255,255,255,.35); transform: scaleX(0); transform-origin: left; animation: panss-toast-progress 3s linear forwards; }
    @keyframes panss-toast-progress { to { transform: scaleX(1); } }
    @media (prefers-reduced-motion: reduce) { .panss-toast { transition: none; } .panss-toast-progress { animation: none; } }

    .panss-records-empty, .panss-records-error { padding: 42px 20px; color: var(--pr-muted); font-size: 13.5px; text-align: center; }
    .panss-records-error { color: #991b1b; }

    .panss-score-chart { margin-bottom: 20px; padding: 16px; border: 1px solid #e2e8f0; border-radius: 10px; background: #f8fafc; }
    .panss-score-chart h3 { margin: 0 0 14px; color: #0f172a; font-size: 14px; font-weight: 700; }
    .panss-score-chart-content { display: flex; flex-wrap: wrap; align-items: center; gap: 20px; }
    .panss-score-pie { width: 150px; height: 150px; flex: 0 0 150px; border-radius: 50%; }
    .panss-score-legend { display: grid; gap: 10px; margin: 0; padding: 0; list-style: none; }
    .panss-score-legend li { display: flex; align-items: center; gap: 9px; color: #334155; font-size: 13px; }
    .panss-score-swatch { width: 12px; height: 12px; flex: 0 0 12px; border-radius: 3px; }

    @media (max-width: 768px) {
        .panss-records-page { padding: 16px 10px 30px; }
        .panss-records-header { flex-direction: column; align-items: flex-start; padding: 18px; }
        .panss-records-action { width: 100%; justify-content: center; }
        .panss-records-table-wrap { padding: 10px 12px 16px; }
    }
</style>

<div class="container-fluid py-3 px-2 px-md-4">
    <div class="panss-records-page">
        <?php if ($action_success !== ''): ?>
            <div class="panss-toast panss-toast-success" id="panssDeleteSuccessToast" role="status" aria-live="polite">
                <span class="panss-toast-icon" aria-hidden="true"><i class="fa-solid fa-check"></i></span>
                <span class="panss-toast-copy"><strong class="panss-toast-title">Success!</strong><span class="panss-toast-message"><?php echo panss_records_escape($action_success); ?></span></span>
                <span class="panss-toast-progress" aria-hidden="true"></span>
            </div>
        <?php endif; ?>
        <?php if ($action_error !== ''): ?>
            <div class="panss-toast panss-toast-error" id="panssDeleteErrorToast" role="alert" aria-live="assertive">
                <span class="panss-toast-icon" aria-hidden="true"><i class="fa-solid fa-triangle-exclamation"></i></span>
                <span class="panss-toast-copy"><strong class="panss-toast-title">Error!</strong><span class="panss-toast-message"><?php echo panss_records_escape($action_error); ?></span></span>
                <span class="panss-toast-progress" aria-hidden="true"></span>
            </div>
        <?php endif; ?>

        <div class="panss-records-header">
            <div>
                <div class="panss-eyebrow">
                    <i class="fa-solid fa-clipboard-list" aria-hidden="true"></i> Clinical Evaluation Archive
                </div>
                <h1>PANSS Assessment Records</h1>
                <p>Review saved Positive, Negative, General, and Composite scores with complete item ratings.</p>
            </div>
            <a class="panss-records-action" href="panss-assessments.php">
                <i class="bi bi-plus-lg" aria-hidden="true"></i> New Assessment
            </a>
        </div>

        <section class="panss-records-panel" aria-labelledby="panss-records-title">
            <div class="panss-records-panel-heading">
                <h2 id="panss-records-title">Assessment Listing</h2>
                <span class="records-count-pill">
                    <?php echo count($records); ?> Saved Record<?php echo count($records) === 1 ? '' : 's'; ?>
                </span>
            </div>
            <?php if ($load_error !== ''): ?>
                <div class="panss-records-error" role="alert"><?php echo panss_records_escape($load_error); ?></div>
            <?php elseif (empty($records)): ?>
                <div class="panss-records-empty">No PANSS assessments have been saved yet.</div>
            <?php else: ?>
                <div class="table-responsive panss-records-table-wrap">
                    <table class="panss-records-table custom-datatable">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Patient</th>
                                <th>Positive</th>
                                <th>Negative</th>
                                <th>General</th>
                                <th>Composite</th>
                                <th>Clinician</th>
                                <th>Filled By</th>
                                <th class="no-sort">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($records as $record): ?>
                                <?php
                                $patient_name = trim($record['patient_name']) ?: 'Unknown patient';
                                $clinician_name = trim($record['clinician_name']) ?: 'Unknown clinician';
                                $comp = (int) $record['composite_score'];
                                $comp_class = $comp > 0 ? 'panss-score-comp-pos' : ($comp < 0 ? 'panss-score-comp-neg' : 'panss-score-comp-zero');
                                $is_patient_filled = strtolower(trim((string) ($record['filled_by_type'] ?? 'clinician'))) === 'patient';
                                ?>
                                <tr>
                                    <td class="panss-date-cell" data-order="<?php echo panss_records_escape($record['assessment_date']); ?>">
                                        <?php echo panss_records_escape(date('d M Y', strtotime($record['assessment_date']))); ?>
                                    </td>
                                    <td>
                                        <span class="panss-records-client"><?php echo panss_records_escape($patient_name); ?></span>
                                        <span class="panss-session-meta">Session #<?php echo (int) ($record['session_number'] ?? 0) > 0 ? (int) $record['session_number'] : '—'; ?></span>
                                    </td>
                                    <td><span class="panss-score panss-score-p"><?php echo (int) $record['positive_score']; ?> / 49</span></td>
                                    <td><span class="panss-score panss-score-n"><?php echo (int) $record['negative_score']; ?> / 49</span></td>
                                    <td><span class="panss-score panss-score-g"><?php echo (int) $record['general_score']; ?> / 112</span></td>
                                    <td><span class="panss-score <?php echo $comp_class; ?>"><?php echo $comp > 0 ? '+' : ''; ?><?php echo $comp; ?></span></td>
                                    <td class="panss-clinician-cell"><?php echo panss_records_escape($clinician_name); ?></td>
                                    <td>
                                        <span class="filled-by-badge <?php echo $is_patient_filled ? 'filled-by-patient' : 'filled-by-clinician'; ?>">
                                            <i class="fa-solid <?php echo $is_patient_filled ? 'fa-user' : 'fa-user-doctor'; ?>" aria-hidden="true"></i>
                                            <?php echo $is_patient_filled ? 'Patient' : 'Clinician'; ?>
                                        </span>
                                    </td>
                                    <td>
                                        <div class="d-flex align-items-center gap-2">
                                            <a class="panss-icon-btn panss-view-button text-decoration-none" href="panss-assessment-score.php?id=<?php echo (int) $record['id']; ?>" title="View Report" aria-label="View Report">
                                                <i class="fa-solid fa-file-waveform"></i>
                                            </a>
                                            <form action="" method="post" class="d-inline" onsubmit="return confirm('Are you sure you want to delete this assessment record?');">
                                                <input type="hidden" name="csrf_token" value="<?php echo panss_records_escape($_SESSION['panss_csrf_token']); ?>">
                                                <input type="hidden" name="assessment_id" value="<?php echo (int) $record['id']; ?>">
                                                <button type="submit" name="delete_assessment" value="1" class="panss-icon-btn panss-delete-button" title="Delete Record" aria-label="Delete Record">
                                                    <i class="bi bi-trash" aria-hidden="true"></i>
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    </div>
</div>

<div class="modal fade" id="panssDetailsModal" tabindex="-1" aria-labelledby="panssDetailsTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h2 class="modal-title fs-5 fw-bold" id="panssDetailsTitle">Assessment details</h2>
                    <div class="small text-muted mt-1"><span id="panssModalPatient"></span> · <span id="panssModalDate"></span> · <span id="panssModalClinician"></span></div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="d-flex flex-wrap gap-2 mb-3">
                    <span class="panss-score panss-score-p">Positive: <span id="panssModalPositive" class="ms-1"></span> / 49</span>
                    <span class="panss-score panss-score-n">Negative: <span id="panssModalNegative" class="ms-1"></span> / 49</span>
                    <span class="panss-score panss-score-g">General: <span id="panssModalGeneral" class="ms-1"></span> / 112</span>
                    <span class="panss-score panss-score-comp-zero">Composite: <span id="panssModalComposite" class="ms-1"></span></span>
                </div>
                <section class="panss-score-chart" aria-labelledby="panssScoreChartTitle">
                    <h3 id="panssScoreChartTitle">Score breakdown</h3>
                    <div class="panss-score-chart-content">
                        <div id="panssScorePie" class="panss-score-pie" role="img"></div>
                        <ul id="panssScoreLegend" class="panss-score-legend" aria-label="Score breakdown legend"></ul>
                    </div>
                    <p class="small text-muted mb-0 mt-3">Composite score is not included because it is calculated as Positive minus Negative.</p>
                </section>
                <div class="table-responsive">
                    <table class="table table-sm table-striped">
                        <thead><tr><th>Code</th><th>Item</th><th>Rating</th></tr></thead>
                        <tbody id="panssModalScores"></tbody>
                    </table>
                </div>
                <section id="panssNotesWrap" class="mt-3" hidden>
                    <h3 class="fs-6 fw-bold">Clinical notes</h3>
                    <p id="panssModalNotes" class="mb-0 text-muted" style="white-space:pre-wrap;"></p>
                </section>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button></div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var successToast = document.getElementById('panssDeleteSuccessToast');
    var errorToast = document.getElementById('panssDeleteErrorToast');
    var toast = successToast || errorToast;
    if (toast) {
        window.setTimeout(function () {
            toast.classList.add('is-hiding');
        }, 3000);
    }

    var modal = document.getElementById('panssDetailsModal');
    if (!modal) {
        return;
    }

    modal.addEventListener('show.bs.modal', function (event) {
        var button = event.relatedTarget;
        if (!button) {
            return;
        }

        document.getElementById('panssModalPatient').textContent = button.dataset.patient;
        document.getElementById('panssModalDate').textContent = button.dataset.date;
        document.getElementById('panssModalClinician').textContent = 'Clinician: ' + button.dataset.clinician;
        document.getElementById('panssModalPositive').textContent = button.dataset.positive;
        document.getElementById('panssModalNegative').textContent = button.dataset.negative;
        document.getElementById('panssModalGeneral').textContent = button.dataset.general;
        var composite = Number(button.dataset.composite);
        document.getElementById('panssModalComposite').textContent = composite > 0 ? '+' + composite : String(composite);

        var chartColors = ['#4f46e5', '#0ea5e9', '#14b8a6'];
        var chartScores = [
            { label: 'Positive', value: Number(button.dataset.positive) || 0 },
            { label: 'Negative', value: Number(button.dataset.negative) || 0 },
            { label: 'General', value: Number(button.dataset.general) || 0 }
        ].map(function (item) {
            item.value = Math.max(0, item.value);
            return item;
        });
        var scoreSum = chartScores.reduce(function (sum, item) {
            return sum + item.value;
        }, 0);
        var chartStops = [];
        var chartPosition = 0;
        chartScores.forEach(function (item, index) {
            var nextPosition = scoreSum === 0 ? chartPosition : chartPosition + (item.value / scoreSum) * 100;
            chartStops.push(chartColors[index] + ' ' + chartPosition + '% ' + nextPosition + '%');
            chartPosition = nextPosition;
        });
        var scorePie = document.getElementById('panssScorePie');
        scorePie.style.background = scoreSum === 0 ? '#e2e8f0' : 'conic-gradient(' + chartStops.join(', ') + ')';
        scorePie.setAttribute('aria-label', 'PANSS domain scores: ' + chartScores.map(function (item) {
            return item.label + ' ' + item.value;
        }).join(', '));

        var legend = document.getElementById('panssScoreLegend');
        legend.replaceChildren();
        chartScores.forEach(function (item, index) {
            var entry = document.createElement('li');
            var swatch = document.createElement('span');
            var text = document.createElement('span');
            swatch.className = 'panss-score-swatch';
            swatch.style.backgroundColor = chartColors[index];
            swatch.setAttribute('aria-hidden', 'true');
            text.textContent = item.label + ': ' + item.value;
            entry.append(swatch, text);
            legend.appendChild(entry);
        });

        var scoreBody = document.getElementById('panssModalScores');
        scoreBody.replaceChildren();
        var scores;
        try {
            scores = JSON.parse(button.dataset.scores || '[]');
        } catch (error) {
            scores = [];
        }
        scores.forEach(function (item) {
            var row = document.createElement('tr');
            var code = document.createElement('td');
            var label = document.createElement('td');
            var rating = document.createElement('td');
            code.textContent = item.code;
            label.textContent = item.label;
            rating.textContent = item.rating === null ? '-' : String(item.rating) + ' - ' + item.rating_label;
            row.append(code, label, rating);
            scoreBody.appendChild(row);
        });

        var notes = button.dataset.notes || '';
        document.getElementById('panssNotesWrap').hidden = notes.trim() === '';
        document.getElementById('panssModalNotes').textContent = notes;
    });
});
</script>

<?php require 'layout/footer.php'; ?>