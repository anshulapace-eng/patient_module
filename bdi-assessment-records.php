<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
ob_start();

require_once __DIR__ . '/includes/auth-middleware.php';
$current_role = app_require_roles([1, 2, 3]);
$current_user_id = (int) ($_SESSION['user_id'] ?? 0);
$can_delete_records = app_can_delete_assessment_records();
app_require_admin_for_delete_post(['delete_response_id', 'delete_patient_responses', 'bulk_delete_patients', 'bulk_delete_sessions']);

require 'config.php';
require_once 'assessment-session.php';

$assessment_id = 1;
$page_title = 'BDI Assessment Records - Vimhans Academic';
$records = [];
$grouped_patients = [];
$load_error = '';
$session_schema_ready = assessment_session_ensure_schema($conn, 'assessment_responses');
$flash_success = '';
$flash_error = '';

if (!isset($_SESSION['bdi_records_csrf'])) {
    $_SESSION['bdi_records_csrf'] = bin2hex(random_bytes(32));
}

function bdi_rec_escape($val)
{
    return htmlspecialchars((string) $val, ENT_QUOTES, 'UTF-8');
}

function bdi_get_initials($name)
{
    $parts = preg_split('/\s+/', trim((string) $name));
    $initials = '';
    foreach ($parts as $part) {
        if ($part !== '') {
            $initials .= strtoupper(substr($part, 0, 1));
            if (strlen($initials) === 2) {
                break;
            }
        }
    }
    return $initials !== '' ? $initials : 'PT';
}

function bdi_result_meta($score)
{
    $sc = (float) $score;
    if ($sc <= 10) {
        return ['Normal', '#16a34a'];
    }
    if ($sc <= 16) {
        return ['Mild', '#15803d'];
    }
    if ($sc <= 20) {
        return ['Borderline', '#db2777'];
    }
    if ($sc <= 30) {
        return ['Moderate', '#d97706'];
    }
    if ($sc <= 40) {
        return ['Severe', '#ef4444'];
    }
    return ['Extremely Severe', '#b91c1c'];
}

/* =========================================================
   AJAX ENDPOINT: Fetch BDI Sessions for a Single Patient
   ========================================================= */
if (isset($_GET['ajax_sessions']) && (int) $_GET['ajax_sessions'] === 1) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');

    $ajax_pid = filter_var($_GET['patient_id'] ?? null, FILTER_VALIDATE_INT);
    if ($current_role === 2) {
        $ajax_pid = $current_user_id;
    }
    if (!$session_schema_ready || !isset($conn) || $ajax_pid === false || $ajax_pid < 1) {
        echo json_encode(['status' => 'error', 'rows' => []]);
        exit;
    }

    $ajax_sql = "SELECT
            ar.id AS response_id,
            aa.assigned_date,
            a.title AS assessment_title,
            ar.total_score,
            ar.session_number,
            ar.status_text AS result_status,
            COALESCE(NULLIF(ar.assessment_date, '0000-00-00'), DATE(aa.assigned_date)) AS completed_date
        FROM assessment_responses ar
        INNER JOIN assigned_assessments aa ON aa.id = ar.assignment_id AND aa.assessment_id = ?
        INNER JOIN users u ON u.id = ar.patient_id
            AND u.role_id = 2
            AND u.patient_id = " . PATIENT_SCOPE_ID . "
        INNER JOIN assessments a ON a.id = aa.assessment_id
        WHERE ar.patient_id = ?
        ORDER BY ar.id DESC";

    $stmt = $conn->prepare($ajax_sql);
    $rows = [];
    if ($stmt) {
        $stmt->bind_param('ii', $assessment_id, $ajax_pid);
        if ($stmt->execute()) {
            $res = $stmt->get_result();
            while ($r = $res->fetch_assoc()) {
                $sess_num = (int) ($r['session_number'] ?? 0);
                $sess_label = $sess_num > 0 ? ('Session #' . $sess_num) : 'Session';
                $score = max(0, (int) $r['total_score']);
                list($default_label, $res_color) = bdi_result_meta($score);
                $status_txt = trim((string) ($r['result_status'] ?: $default_label));
                $comp_date = !empty($r['completed_date'])
                    ? date('d M Y', strtotime($r['completed_date']))
                    : '—';

                $rows[] = [
                    'id'             => (int) $r['response_id'],
                    'session_text'   => $sess_label,
                    'session'        => '<strong>' . bdi_rec_escape($sess_label) . '</strong>',
                    'assessment'     => bdi_rec_escape($r['assessment_title']),
                    'status'         => '<span class="status-pill"><i class="bi bi-check-circle-fill" aria-hidden="true"></i> Completed</span>',
                    'result_score'   => '<span class="result-text" style="color:' . $res_color . ';">' . bdi_rec_escape($status_txt) . '</span><br><span class="result-score">Score: ' . $score . ' / 63</span>',
                    'completed_date' => $comp_date,
                    'can_delete'     => $can_delete_records,
                ];
            }
        }
        $stmt->close();
    }

    echo json_encode(['status' => 'ok', 'rows' => $rows], JSON_UNESCAPED_UNICODE);
    exit;
}

/* =========================================================
   DELETE HANDLERS (Single, Patient, Bulk Patients, Bulk Sessions)
   ========================================================= */
if (
    $_SERVER['REQUEST_METHOD'] === 'POST' && isset($conn) && (
        isset($_POST['delete_response_id']) ||
        isset($_POST['delete_patient_responses']) ||
        isset($_POST['bulk_delete_patients']) ||
        isset($_POST['bulk_delete_sessions'])
    )
) {
    $posted_token = $_POST['csrf_token'] ?? '';

    if (!is_string($posted_token) || !hash_equals($_SESSION['bdi_records_csrf'], $posted_token)) {
        $_SESSION['bdi_records_error'] = 'Session expired. Please reload and try again.';
    } elseif (!$session_schema_ready) {
        $_SESSION['bdi_records_error'] = 'Assessment records are unavailable. Please try again later.';
    } elseif (isset($_POST['delete_response_id'])) {
        $del_id = filter_var($_POST['delete_response_id'], FILTER_VALIDATE_INT);
        if ($del_id === false || $del_id < 1) {
            $_SESSION['bdi_records_error'] = 'Invalid record selected.';
        } else {
            $del_stmt = $conn->prepare(
                "DELETE ar FROM assessment_responses ar
                 INNER JOIN assigned_assessments aa ON aa.id = ar.assignment_id AND aa.assessment_id = ?
                 INNER JOIN users u ON u.id = ar.patient_id
                     AND u.role_id = 2
                     AND u.patient_id = " . PATIENT_SCOPE_ID . "
                 WHERE ar.id = ?"
            );
            if ($del_stmt) {
                $del_stmt->bind_param('ii', $assessment_id, $del_id);
                if ($del_stmt->execute() && $del_stmt->affected_rows === 1) {
                    $_SESSION['bdi_records_csrf'] = bin2hex(random_bytes(32));
                    $_SESSION['bdi_records_success'] = 'BDI session record deleted successfully.';
                } else {
                    $_SESSION['bdi_records_error'] = 'Record not found or could not be deleted.';
                }
                $del_stmt->close();
            } else {
                $_SESSION['bdi_records_error'] = 'Could not delete the record. Please try again.';
            }
        }
    } elseif (isset($_POST['delete_patient_responses'])) {
        $del_pid = filter_var($_POST['patient_id'] ?? null, FILTER_VALIDATE_INT);
        if ($del_pid === false || $del_pid < 1) {
            $_SESSION['bdi_records_error'] = 'Invalid patient selected.';
        } else {
            $del_stmt = $conn->prepare(
                "DELETE ar FROM assessment_responses ar
                 INNER JOIN assigned_assessments aa ON aa.id = ar.assignment_id AND aa.assessment_id = ?
                 INNER JOIN users u ON u.id = ar.patient_id
                     AND u.role_id = 2
                     AND u.patient_id = " . PATIENT_SCOPE_ID . "
                 WHERE ar.patient_id = ?"
            );
            if ($del_stmt) {
                $del_stmt->bind_param('ii', $assessment_id, $del_pid);
                if ($del_stmt->execute() && $del_stmt->affected_rows >= 1) {
                    $cnt = $del_stmt->affected_rows;
                    $_SESSION['bdi_records_csrf'] = bin2hex(random_bytes(32));
                    $_SESSION['bdi_records_success'] = $cnt . ' BDI session record' . ($cnt === 1 ? '' : 's') . ' deleted successfully.';
                } else {
                    $_SESSION['bdi_records_error'] = 'No records were deleted.';
                }
                $del_stmt->close();
            } else {
                $_SESSION['bdi_records_error'] = 'Could not delete records. Please try again.';
            }
        }
    } elseif (isset($_POST['bulk_delete_patients'])) {
        $raw_ids = isset($_POST['patient_ids']) && is_array($_POST['patient_ids']) ? $_POST['patient_ids'] : [];
        $valid_ids = array_values(array_unique(array_filter(array_map('intval', $raw_ids), function ($v) { return $v > 0; })));

        if (empty($valid_ids)) {
            $_SESSION['bdi_records_error'] = 'Please select at least one patient.';
        } else {
            $placeholders = implode(',', array_fill(0, count($valid_ids), '?'));
            $types = 'i' . str_repeat('i', count($valid_ids));
            $stmt = $conn->prepare(
                "DELETE ar FROM assessment_responses ar
                 INNER JOIN assigned_assessments aa ON aa.id = ar.assignment_id AND aa.assessment_id = ?
                 INNER JOIN users u ON u.id = ar.patient_id
                     AND u.role_id = 2
                     AND u.patient_id = " . PATIENT_SCOPE_ID . "
                 WHERE ar.patient_id IN ($placeholders)"
            );
            if ($stmt) {
                $stmt->bind_param($types, $assessment_id, ...$valid_ids);
                if ($stmt->execute() && $stmt->affected_rows >= 1) {
                    $cnt = $stmt->affected_rows;
                    $_SESSION['bdi_records_csrf'] = bin2hex(random_bytes(32));
                    $_SESSION['bdi_records_success'] = $cnt . ' BDI session record' . ($cnt === 1 ? '' : 's') . ' deleted successfully.';
                } else {
                    $_SESSION['bdi_records_error'] = 'Selected patient records could not be deleted.';
                }
                $stmt->close();
            }
        }
    } elseif (isset($_POST['bulk_delete_sessions'])) {
        $raw_ids = isset($_POST['session_ids']) && is_array($_POST['session_ids']) ? $_POST['session_ids'] : [];
        $valid_ids = array_values(array_unique(array_filter(array_map('intval', $raw_ids), function ($v) { return $v > 0; })));

        if (empty($valid_ids)) {
            $_SESSION['bdi_records_error'] = 'Please select at least one session.';
        } else {
            $placeholders = implode(',', array_fill(0, count($valid_ids), '?'));
            $types = 'i' . str_repeat('i', count($valid_ids));
            $stmt = $conn->prepare(
                "DELETE ar FROM assessment_responses ar
                 INNER JOIN assigned_assessments aa ON aa.id = ar.assignment_id AND aa.assessment_id = ?
                 INNER JOIN users u ON u.id = ar.patient_id
                     AND u.role_id = 2
                     AND u.patient_id = " . PATIENT_SCOPE_ID . "
                 WHERE ar.id IN ($placeholders)"
            );
            if ($stmt) {
                $stmt->bind_param($types, $assessment_id, ...$valid_ids);
                if ($stmt->execute() && $stmt->affected_rows >= 1) {
                    $cnt = $stmt->affected_rows;
                    $_SESSION['bdi_records_csrf'] = bin2hex(random_bytes(32));
                    $_SESSION['bdi_records_success'] = $cnt . ' BDI session record' . ($cnt === 1 ? '' : 's') . ' deleted successfully.';
                } else {
                    $_SESSION['bdi_records_error'] = 'Selected sessions could not be deleted.';
                }
                $stmt->close();
            }
        }
    }

    header('Location: ' . basename($_SERVER['PHP_SELF']));
    exit;
}

if (isset($_SESSION['bdi_records_success'])) {
    $flash_success = (string) $_SESSION['bdi_records_success'];
    unset($_SESSION['bdi_records_success']);
}
if (isset($_SESSION['bdi_records_error'])) {
    $flash_error = (string) $_SESSION['bdi_records_error'];
    unset($_SESSION['bdi_records_error']);
}

/* =========================================================
   MAIN TABLE QUERY (Grouped Summary per Patient)
   ========================================================= */
if (!$session_schema_ready) {
    $load_error = 'Assessment session numbers could not be loaded. Please contact the system administrator.';
} elseif (isset($conn)) {
    $query = "SELECT
        ar.id AS response_id,
        aa.id AS assignment_id,
        ar.patient_id,
        aa.assessment_id,
        aa.assigned_date,
        TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(NULLIF(u.last_name, '.'), ''))) AS patient_name,
        u.phone,
        u.email,
        a.title AS assessment_title,
        ar.total_score,
        ar.session_number,
        ar.status_text AS result_status,
        COALESCE(NULLIF(ar.assessment_date, '0000-00-00'), DATE(aa.assigned_date)) AS completed_date
    FROM assessment_responses ar
    INNER JOIN assigned_assessments aa ON aa.id = ar.assignment_id AND aa.assessment_id = ?
    INNER JOIN users u ON u.id = ar.patient_id
        AND u.role_id = 2
        AND u.patient_id = " . PATIENT_SCOPE_ID . "
    INNER JOIN assessments a ON a.id = aa.assessment_id
    ORDER BY ar.id DESC";
    if ($current_role === 2) {
        $query = str_replace('ORDER BY ar.id DESC', 'WHERE ar.patient_id = ' . $current_user_id . ' ORDER BY ar.id DESC', $query);
    }

    $stmt = $conn->prepare($query);
    if ($stmt) {
        $stmt->bind_param('i', $assessment_id);
        if ($stmt->execute()) {
            $result = $stmt->get_result();
            while ($row = $result->fetch_assoc()) {
                $records[] = $row;
                $pid = (int) $row['patient_id'];
                $patient_name = trim((string) $row['patient_name']) ?: 'Unnamed patient';
                $score = max(0, (int) $row['total_score']);

                if (!isset($grouped_patients[$pid])) {
                    $grouped_patients[$pid] = [
                        'patient_id'    => $pid,
                        'patient_name'  => $patient_name,
                        'latest'        => $row,
                        'session_count' => 1,
                        'score_sum'     => $score,
                    ];
                } else {
                    $grouped_patients[$pid]['session_count']++;
                    $grouped_patients[$pid]['score_sum'] += $score;
                }
            }
        } else {
            $load_error = 'BDI assessment records could not be loaded. Please contact the administrator.';
        }
        $stmt->close();
    } else {
        $load_error = 'BDI assessment records could not be loaded. Please contact the administrator.';
    }
}

$total_completed = count($records);
$unique_patients = count($grouped_patients);

require 'layout/base.php';
?>

<style>
    :root {
        --br-primary: #0f766e;
        --br-primary-dark: #115e59;
        --br-primary-soft: #f0fdfa;
        --br-primary-border: #99f6e4;
        --br-border: #e2e8f0;
        --br-border-soft: #f1f5f9;
        --br-text: #0f172a;
        --br-muted: #64748b;
        --br-shadow: 0 4px 20px -2px rgba(15, 23, 42, 0.06), 0 2px 6px -1px rgba(15, 23, 42, 0.04);
    }

    .records-wrap {
        max-width: 1440px;
        margin: 0 auto;
        padding: 20px 16px 40px;
        color: var(--br-text);
        font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
    }

    /* Executive Header */
    .records-header {
        background: #fff;
        border: 1px solid var(--br-border);
        border-top: 4px solid var(--br-primary);
        border-radius: 14px;
        padding: 18px 24px;
        margin-bottom: 18px;
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 18px;
        box-shadow: var(--br-shadow);
    }

    .records-eyebrow {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 3px 10px;
        border-radius: 999px;
        background: var(--br-primary-soft);
        color: var(--br-primary);
        border: 1px solid var(--br-primary-border);
        font-size: 10.5px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.07em;
        margin-bottom: 6px;
    }

    .records-header h1 { margin: 0 0 3px; font-size: 22px; font-weight: 700; letter-spacing: -0.01em; color: var(--br-text); }
    .records-header p { margin: 0; color: var(--br-muted); font-size: 13px; }

    .records-action {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        padding: 9px 16px;
        border-radius: 10px;
        background: var(--br-primary);
        color: #fff;
        text-decoration: none;
        font-size: 13px;
        font-weight: 600;
        white-space: nowrap;
        box-shadow: 0 3px 10px rgba(15, 118, 110, 0.22);
        transition: all 0.16s ease;
    }
    .records-action:hover { background: var(--br-primary-dark); color: #fff; transform: translateY(-1px); }

    /* KPI Strip */
    .summary-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; margin-bottom: 18px; }
    .summary-card { background: #fff; border: 1px solid var(--br-border); border-radius: 12px; padding: 14px 18px; box-shadow: 0 2px 10px rgba(15, 23, 42, 0.035); display: flex; justify-content: space-between; align-items: center; }
    .summary-label { display: block; color: var(--br-muted); font-size: 10.5px; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase; }
    .summary-value { display: block; margin-top: 4px; color: var(--br-text); font-size: 22px; font-weight: 800; line-height: 1.1; }
    .summary-icon { width: 40px; height: 40px; border-radius: 10px; display: grid; place-items: center; font-size: 16px; background: var(--kpi-bg, var(--br-primary-soft)); color: var(--kpi-color, var(--br-primary)); flex-shrink: 0; }

    /* Main Panel */
    .records-panel { background: #fff; border: 1px solid var(--br-border); border-radius: 14px; box-shadow: var(--br-shadow); overflow: hidden; }
    .panel-top { background: linear-gradient(to right, #f8fafc, #f1f5f9); border-bottom: 1px solid var(--br-border); padding: 12px 20px; display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; }
    .panel-top h2 { margin: 0; color: var(--br-text); font-size: 13.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; }
    .panel-count-pill { display: inline-flex; align-items: center; gap: 6px; padding: 3px 11px; border-radius: 999px; background: var(--br-primary-soft); color: var(--br-primary); border: 1px solid var(--br-primary-border); font-size: 11.5px; font-weight: 600; }

    /* Compact Table */
    .records-table-wrap { padding: 12px 18px 16px; }
    .records-table { width: 100%; border-collapse: separate; border-spacing: 0; }
    .records-table thead th { background: #f8fafc; color: #475569; font-size: 10.5px; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase; padding: 9px 12px; border-top: 1px solid var(--br-border); border-bottom: 1.5px solid var(--br-border); white-space: nowrap; }
    .records-table tbody tr { transition: background-color 0.15s ease; }
    .records-table tbody tr:hover { background-color: #f8fafc; }
    .records-table tbody td { padding: 8px 12px; border-bottom: 1px solid var(--br-border-soft); color: #334155; font-size: 12.5px; vertical-align: middle; line-height: 1.25; }
    .records-table tbody tr:last-child td { border-bottom: 0; }

    /* Patient Identity */
    .patient-identity { display: flex; align-items: center; gap: 9px; }
    .patient-avatar { width: 28px; height: 28px; border-radius: 7px; background: linear-gradient(135deg, #0f766e, #0891b2); color: #fff; font-size: 11px; font-weight: 700; display: grid; place-items: center; flex-shrink: 0; }
    .patient-name { display: block; color: var(--br-text); font-weight: 600; font-size: 13px; white-space: nowrap; }
    .assessment-title { color: #1e293b; font-weight: 600; white-space: nowrap; }

    /* Status Pill & Result Text */
    .status-pill {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 4px 10px;
        border-radius: 999px;
        font-size: 11px;
        font-weight: 800;
        white-space: nowrap;
        background: #dcfce7;
        color: #166534;
    }

    .result-text { font-weight: 700; font-size: 13px; }
    .result-score { display: inline-block; margin-top: 2px; font-size: 11.5px; font-weight: 600; color: var(--br-muted); }

    /* Compact Action Buttons */
    .bdi-icon-btn { display: inline-flex; align-items: center; justify-content: center; width: 28px; height: 28px; padding: 0; border-radius: 7px; font-size: 12.5px; transition: all 0.15s ease; cursor: pointer; }
    .bdi-chart-btn { border: 1px solid #c7d2fe; background: #eef2ff; color: #4338ca; }
    .bdi-chart-btn:hover { background: #4338ca; border-color: #4338ca; color: #fff; }
    .bdi-delete-btn { border: 1px solid #fecaca; background: #fff; color: #dc2626; }
    .bdi-delete-btn:hover { background: #dc2626; border-color: #dc2626; color: #fff; }

    /* Toast */
    .bdi-toast { position: fixed; top: 16px; right: 16px; z-index: 1100; display: flex; width: min(360px, calc(100vw - 32px)); align-items: center; gap: 13px; overflow: hidden; padding: 12px 16px; border-radius: 10px; color: #fff; box-shadow: 0 8px 20px rgba(15,23,42,.2); opacity: 1; transform: translateY(0); transition: opacity .25s ease, transform .25s ease; }
    .bdi-toast-success { background: #0f766e; }
    .bdi-toast-error { background: #dc2626; }
    .bdi-toast.is-hiding { opacity: 0; transform: translateY(-8px); }
    .bdi-toast-icon { display: grid; width: 34px; height: 34px; flex: 0 0 auto; place-items: center; border: 2px solid rgba(255,255,255,.9); border-radius: 50%; font-size: 15px; }
    .bdi-toast-copy { min-width: 0; }
    .bdi-toast-title { margin-right: 8px; font-size: 14px; font-weight: 700; }
    .bdi-toast-message { font-size: 12.5px; }
    .bdi-toast-progress { position: absolute; right: 0; bottom: 0; left: 0; height: 3px; background: rgba(255,255,255,.35); transform: scaleX(0); transform-origin: left; animation: bdi-toast-progress 3s linear forwards; }
    @keyframes bdi-toast-progress { to { transform: scaleX(1); } }

    .empty-state, .error-state { padding: 42px 20px; text-align: center; color: var(--br-muted); font-size: 13.5px; }
    .error-state { color: #991b1b; }

    @media (max-width: 768px) {
        .records-wrap { padding: 14px 10px 28px; }
        .records-header { flex-direction: column; align-items: flex-start; padding: 16px; }
        .records-action { width: 100%; justify-content: center; }
        .summary-grid { grid-template-columns: 1fr; }
        .records-table-wrap { padding: 10px 12px 14px; }
    }
</style>

<div class="container-fluid py-2 px-2 px-md-4">
    <div class="records-wrap">
        <?php if ($flash_success !== ''): ?>
            <div class="bdi-toast bdi-toast-success" id="bdiSuccessToast" role="status" aria-live="polite">
                <span class="bdi-toast-icon" aria-hidden="true"><i class="fa-solid fa-check"></i></span>
                <span class="bdi-toast-copy"><strong class="bdi-toast-title">Success!</strong><span class="bdi-toast-message"><?php echo bdi_rec_escape($flash_success); ?></span></span>
                <span class="bdi-toast-progress" aria-hidden="true"></span>
            </div>
        <?php endif; ?>
        <?php if ($flash_error !== ''): ?>
            <div class="bdi-toast bdi-toast-error" id="bdiErrorToast" role="alert" aria-live="assertive">
                <span class="bdi-toast-icon" aria-hidden="true"><i class="fa-solid fa-triangle-exclamation"></i></span>
                <span class="bdi-toast-copy"><strong class="bdi-toast-title">Error!</strong><span class="bdi-toast-message"><?php echo bdi_rec_escape($flash_error); ?></span></span>
                <span class="bdi-toast-progress" aria-hidden="true"></span>
            </div>
        <?php endif; ?>

        <!-- Header -->
        <header class="records-header">
            <div>
                <div class="records-eyebrow">
                    <i class="bi bi-journal-medical" aria-hidden="true"></i> Assessment Registry
                </div>
                <h1>BDI Assessment Records</h1>
                <p>View completed Beck Depression Inventory reports and manage saved patient records.</p>
            </div>
            <a class="records-action" href="bdi-assessments.php">
                <i class="bi bi-plus-lg" aria-hidden="true"></i> New Assessment
            </a>
        </header>

        <!-- KPI Summary Strip -->
        <div class="summary-grid">
            <div class="summary-card" style="--kpi-color: #059669; --kpi-bg: #ecfdf5;">
                <div>
                    <span class="summary-label">Completed Assessments</span>
                    <strong class="summary-value"><?php echo $total_completed; ?></strong>
                </div>
                <span class="summary-icon" aria-hidden="true"><i class="bi bi-check2-circle"></i></span>
            </div>
            <div class="summary-card" style="--kpi-color: #0f766e; --kpi-bg: #f0fdfa;">
                <div>
                    <span class="summary-label">Patients Assessed</span>
                    <strong class="summary-value"><?php echo $unique_patients; ?></strong>
                </div>
                <span class="summary-icon" aria-hidden="true"><i class="bi bi-people"></i></span>
            </div>
        </div>

        <!-- Records Table Card -->
        <section class="records-panel">
            <div class="panel-top">
                <h2>Completed Records</h2>
                <div class="d-flex align-items-center gap-2">
                    <?php if ($can_delete_records): ?>
                        <button type="button" id="mainBulkDeleteBtn" class="btn btn-sm btn-danger d-none">
                            <i class="bi bi-trash me-1"></i> Delete Selected (<span id="mainSelectedCount">0</span>)
                        </button>
                    <?php endif; ?>
                    <span class="panel-count-pill">
                        <?php echo $unique_patients; ?> Patient<?php echo $unique_patients === 1 ? '' : 's'; ?>
                        &middot;
                        <?php echo $total_completed; ?> Completed
                    </span>
                </div>
            </div>

            <?php if ($load_error !== ''): ?>
                <div class="error-state" role="alert"><?php echo bdi_rec_escape($load_error); ?></div>
            <?php elseif (empty($grouped_patients)): ?>
                <div class="empty-state">No completed BDI assessments found yet.</div>
            <?php else: ?>
                <div class="table-responsive records-table-wrap">
                    <table class="records-table custom-datatable" id="bdiRecordsTable">
                        <thead>
                            <tr>
                                <?php if ($can_delete_records): ?>
                                    <th class="no-sort text-center" style="width: 34px;">
                                        <input type="checkbox" class="form-check-input js-main-select-all" aria-label="Select all patients">
                                    </th>
                                <?php endif; ?>
                                <th>Patient</th>
                                <th>Assessment</th>
                                <th>Sessions</th>
                                <th>Status</th>
                                <th>Result &amp; Score</th>
                                <th>Completed Date</th>
                                <th class="no-sort">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($grouped_patients as $pid => $group): ?>
                            <?php
                            $latest = $group['latest'];
                            $session_count = (int) $group['session_count'];
                            $patient_name = $group['patient_name'];
                            $initials = bdi_get_initials($patient_name);
                            $avg_score = $session_count > 0 ? round($group['score_sum'] / $session_count, 1) : 0;
                            list($avg_label, $avg_color) = bdi_result_meta($avg_score);
                            $display_label = $session_count > 1 ? $avg_label : ($latest['result_status'] ?: $avg_label);
                            $comp_raw = !empty($latest['completed_date']) ? $latest['completed_date'] : '';
                            $comp_display = $comp_raw !== '' ? date('d M Y', strtotime($comp_raw)) : '—';
                            ?>
                            <tr>
                                <?php if ($can_delete_records): ?>
                                    <td class="text-center">
                                        <input type="checkbox" class="form-check-input js-main-row-check" value="<?php echo $pid; ?>" aria-label="Select <?php echo bdi_rec_escape($patient_name); ?>">
                                    </td>
                                <?php endif; ?>
                                <td>
                                    <div class="patient-identity">
                                        <span class="patient-avatar" aria-hidden="true"><?php echo bdi_rec_escape($initials); ?></span>
                                        <span class="patient-name"><?php echo bdi_rec_escape($patient_name); ?></span>
                                    </div>
                                </td>
                                <td>
                                    <span class="assessment-title"><?php echo bdi_rec_escape($latest['assessment_title']); ?></span>
                                </td>
                                <td data-order="<?php echo $session_count; ?>">
                                    <button type="button"
                                            class="sessions-modal-btn js-open-sessions"
                                            data-patient-id="<?php echo $pid; ?>"
                                            data-patient-name="<?php echo bdi_rec_escape($patient_name); ?>">
                                        <i class="fa-solid fa-layer-group fa-xs" aria-hidden="true"></i>
                                        <span><?php echo $session_count; ?> Session<?php echo $session_count === 1 ? '' : 's'; ?></span>
                                    </button>
                                </td>
                                <td>
                                    <span class="status-pill">
                                        <i class="bi bi-check-circle-fill" aria-hidden="true"></i> Completed
                                    </span>
                                </td>
                                <td data-order="<?php echo $avg_score; ?>">
                                    <span class="result-text" style="color: <?php echo $avg_color; ?>;">
                                        <?php echo bdi_rec_escape($display_label); ?>
                                    </span><br>
                                    <span class="result-score">
                                        Score: <?php echo $avg_score; ?> / 63<?php echo $session_count > 1 ? ' Avg' : ''; ?>
                                    </span>
                                </td>
                                <td data-order="<?php echo bdi_rec_escape($comp_raw); ?>" style="white-space: nowrap;">
                                    <?php echo bdi_rec_escape($comp_display); ?>
                                </td>
                                <td>
                                    <div class="d-flex align-items-center gap-2">
                                        <a class="bdi-icon-btn bdi-chart-btn text-decoration-none"
                                           href="assessment-session-report.php?type=bdi&patient_id=<?php echo $pid; ?>"
                                           title="Session Progress Report"
                                           aria-label="Session Progress Report">
                                            <i class="fa-solid fa-chart-pie"></i>
                                        </a>
                                        <?php if ($can_delete_records): ?>
                                            <button type="button"
                                                    class="bdi-icon-btn bdi-delete-btn js-open-delete"
                                                    data-id="<?php echo $pid; ?>"
                                                    data-field="patient_id"
                                                    data-submit="delete_patient_responses"
                                                    data-msg="Delete all <?php echo $session_count; ?> BDI session<?php echo $session_count === 1 ? '' : 's'; ?> for <?php echo bdi_rec_escape($patient_name); ?>?"
                                                    title="Delete All Sessions"
                                                    aria-label="Delete All Sessions">
                                                <i class="bi bi-trash" aria-hidden="true"></i>
                                            </button>
                                        <?php endif; ?>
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

<script>
$(function () {
    var $toast = $('#bdiSuccessToast, #bdiErrorToast');
    if ($toast.length) {
        setTimeout(function () {
            $toast.addClass('is-hiding');
        }, 3000);
    }
});

// Configure Common AJAX jQuery Sessions Modal for BDI
window.SESSIONS_MODAL = {
    type: 'bdi',
    title: 'BDI',
    ajaxUrl: 'bdi-assessment-records.php',
    csrf: <?php echo json_encode($_SESSION['bdi_records_csrf']); ?>,
    canDelete: <?php echo $can_delete_records ? 'true' : 'false'; ?>,
    deleteField: 'delete_response_id',
    deleteSubmit: '',
    bulkMainField: 'patient_ids[]',
    bulkMainSubmit: 'bulk_delete_patients',
    bulkSessionField: 'session_ids[]',
    bulkSessionSubmit: 'bulk_delete_sessions',
    reportUrl: 'bdi-assessment-score.php?id=',
    editUrl: '',
    columns: [
        { key: 'session',        label: 'Session' },
        { key: 'assessment',     label: 'Assessment' },
        { key: 'status',         label: 'Status' },
        { key: 'result_score',   label: 'Result & Score' },
        { key: 'completed_date', label: 'Completed Date' }
    ]
};
</script>

<?php
require 'partials/sessions-modal.php';
require 'layout/footer.php';
ob_end_flush();
?>
