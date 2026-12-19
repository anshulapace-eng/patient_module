<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
ob_start();

require 'config.php';
require_once 'assessment-session.php';

if (!isset($_SESSION['user_login']) || (int) ($_SESSION['role'] ?? 0) !== 1) {
    header('Location: login.php');
    exit;
}

$page_title = 'BPRS Assessment Records - Vimhans Academic';
$records = [];
$grouped_patients = [];
$load_error = '';
$session_schema_ready = assessment_session_ensure_schema($conn, 'bprs_assessments');
$action_success = '';
$action_error = '';

if (!isset($_SESSION['bprs_csrf_token'])) {
    $_SESSION['bprs_csrf_token'] = bin2hex(random_bytes(32));
}

function bprs_records_escape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function bprs_get_initials($name)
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

// Ensure filled_by_type column exists before querying
$has_filled_by_col = false;
if ($session_schema_ready) {
    $col_check = $conn->query("SHOW COLUMNS FROM bprs_assessments LIKE 'filled_by_type'");
    if ($col_check && $col_check->num_rows > 0) {
        $has_filled_by_col = true;
    } else {
        $has_filled_by_col = (bool) $conn->query(
            "ALTER TABLE bprs_assessments ADD COLUMN filled_by_type VARCHAR(20) NOT NULL DEFAULT 'clinician'"
        );
    }
}

$filled_by_select = $has_filled_by_col ? "b.filled_by_type," : "'clinician' AS filled_by_type,";

/* =========================================================
   AJAX ENDPOINT: Fetch Sessions for a Single Patient
   ========================================================= */
if (isset($_GET['ajax_sessions']) && (int) $_GET['ajax_sessions'] === 1) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');

    $ajax_pid = filter_var($_GET['patient_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$session_schema_ready || $ajax_pid === false || $ajax_pid < 1) {
        echo json_encode(['status' => 'error', 'rows' => []]);
        exit;
    }

    $ajax_sql = "SELECT b.id, b.assessment_date, b.session_number, b.total_score,
            {$filled_by_select}
            TRIM(CONCAT(COALESCE(c.first_name, ''), ' ', COALESCE(NULLIF(c.last_name, '.'), ''))) AS clinician_name
        FROM bprs_assessments b
        INNER JOIN users p ON p.id = b.patient_id
            AND p.role_id = 2
            AND p.patient_id = " . PATIENT_SCOPE_ID . "
        LEFT JOIN users c ON c.id = b.clinician_id
        WHERE b.patient_id = ?
        ORDER BY b.assessment_date DESC, b.id DESC";

    $stmt = $conn->prepare($ajax_sql);
    $rows = [];
    if ($stmt) {
        $stmt->bind_param('i', $ajax_pid);
        if ($stmt->execute()) {
            $res = $stmt->get_result();
            while ($record = $res->fetch_assoc()) {
                $total_score = max(0, (int) $record['total_score']);
                $sess_num = (int) ($record['session_number'] ?? 0);
                $sess_label = $sess_num > 0 ? ('Session #' . $sess_num) : 'Session';
                $clinician_name = trim((string) $record['clinician_name']) ?: 'Unknown doctor';
                $filled_by = strtolower(trim((string) ($record['filled_by_type'] ?? 'clinician'))) === 'patient' ? 'patient' : 'clinician';

                $rows[] = [
                    'id'           => (int) $record['id'],
                    'session_text' => $sess_label,
                    'session'      => '<strong>' . bprs_records_escape($sess_label) . '</strong>',
                    'date'         => !empty($record['assessment_date']) ? date('d M Y', strtotime($record['assessment_date'])) : '—',
                    'total'        => '<span class="badge bg-dark">' . $total_score . ' / 126</span>',
                    'clinician'    => bprs_records_escape($clinician_name),
                    'filled_by'    => $filled_by === 'patient'
                        ? '<span class="badge bg-success-subtle text-success"><i class="fa-solid fa-user me-1"></i>Patient</span>'
                        : '<span class="badge bg-primary-subtle text-primary"><i class="fa-solid fa-user-doctor me-1"></i>Clinician</span>',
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
    $_SERVER['REQUEST_METHOD'] === 'POST' && (
        isset($_POST['delete_assessment']) ||
        isset($_POST['delete_patient_assessments']) ||
        isset($_POST['bulk_delete_patients']) ||
        isset($_POST['bulk_delete_sessions'])
    )
) {
    $posted_token = $_POST['csrf_token'] ?? '';

    if (!is_string($posted_token) || !hash_equals($_SESSION['bprs_csrf_token'], $posted_token)) {
        $action_error = 'Your session token expired. Please try again.';
    } elseif (!$session_schema_ready) {
        $action_error = 'Assessment records are unavailable. Please try again later.';
    } elseif (isset($_POST['delete_assessment'])) {
        $assessment_id = filter_var($_POST['assessment_id'] ?? null, FILTER_VALIDATE_INT);
        if ($assessment_id === false || $assessment_id < 1) {
            $action_error = 'Invalid assessment reference.';
        } else {
            $delete_stmt = $conn->prepare(
                'DELETE b FROM bprs_assessments b
                 INNER JOIN users p ON p.id = b.patient_id
                     AND p.role_id = 2
                     AND p.patient_id = ' . PATIENT_SCOPE_ID . '
                 WHERE b.id = ?'
            );
            if ($delete_stmt) {
                $delete_stmt->bind_param('i', $assessment_id);
                if ($delete_stmt->execute() && $delete_stmt->affected_rows === 1) {
                    $delete_stmt->close();
                    $_SESSION['bprs_action_success'] = 'BPRS session record deleted successfully.';
                    $_SESSION['bprs_csrf_token'] = bin2hex(random_bytes(32));
                    header('Location: ' . $_SERVER['PHP_SELF']);
                    exit;
                }
                $delete_stmt->close();
            }
            $action_error = 'The assessment record could not be deleted.';
        }
    } elseif (isset($_POST['delete_patient_assessments'])) {
        $del_patient_id = filter_var($_POST['patient_id'] ?? null, FILTER_VALIDATE_INT);
        if ($del_patient_id === false || $del_patient_id < 1) {
            $action_error = 'Invalid patient reference.';
        } else {
            $delete_stmt = $conn->prepare(
                'DELETE b FROM bprs_assessments b
                 INNER JOIN users p ON p.id = b.patient_id
                     AND p.role_id = 2
                     AND p.patient_id = ' . PATIENT_SCOPE_ID . '
                 WHERE b.patient_id = ?'
            );
            if ($delete_stmt) {
                $delete_stmt->bind_param('i', $del_patient_id);
                if ($delete_stmt->execute() && $delete_stmt->affected_rows >= 1) {
                    $deleted_count = $delete_stmt->affected_rows;
                    $delete_stmt->close();
                    $_SESSION['bprs_action_success'] = $deleted_count . ' BPRS session record' . ($deleted_count === 1 ? '' : 's') . ' deleted successfully.';
                    $_SESSION['bprs_csrf_token'] = bin2hex(random_bytes(32));
                    header('Location: ' . $_SERVER['PHP_SELF']);
                    exit;
                }
                $delete_stmt->close();
            }
            $action_error = 'No assessment records were deleted.';
        }
    } elseif (isset($_POST['bulk_delete_patients'])) {
        $raw_ids = isset($_POST['patient_ids']) && is_array($_POST['patient_ids']) ? $_POST['patient_ids'] : [];
        $valid_ids = array_values(array_unique(array_filter(array_map('intval', $raw_ids), function ($v) { return $v > 0; })));

        if (empty($valid_ids)) {
            $action_error = 'Please select at least one patient.';
        } else {
            $placeholders = implode(',', array_fill(0, count($valid_ids), '?'));
            $types = str_repeat('i', count($valid_ids));
            $stmt = $conn->prepare(
                "DELETE b FROM bprs_assessments b
                 INNER JOIN users p ON p.id = b.patient_id
                     AND p.role_id = 2
                     AND p.patient_id = " . PATIENT_SCOPE_ID . "
                 WHERE b.patient_id IN ($placeholders)"
            );
            if ($stmt) {
                $stmt->bind_param($types, ...$valid_ids);
                if ($stmt->execute() && $stmt->affected_rows >= 1) {
                    $deleted_count = $stmt->affected_rows;
                    $stmt->close();
                    $_SESSION['bprs_action_success'] = $deleted_count . ' BPRS session record' . ($deleted_count === 1 ? '' : 's') . ' deleted successfully.';
                    $_SESSION['bprs_csrf_token'] = bin2hex(random_bytes(32));
                    header('Location: ' . $_SERVER['PHP_SELF']);
                    exit;
                }
                $stmt->close();
            }
            $action_error = 'Selected patient records could not be deleted.';
        }
    } elseif (isset($_POST['bulk_delete_sessions'])) {
        $raw_ids = isset($_POST['session_ids']) && is_array($_POST['session_ids']) ? $_POST['session_ids'] : [];
        $valid_ids = array_values(array_unique(array_filter(array_map('intval', $raw_ids), function ($v) { return $v > 0; })));

        if (empty($valid_ids)) {
            $action_error = 'Please select at least one session.';
        } else {
            $placeholders = implode(',', array_fill(0, count($valid_ids), '?'));
            $types = str_repeat('i', count($valid_ids));
            $stmt = $conn->prepare(
                "DELETE b FROM bprs_assessments b
                 INNER JOIN users p ON p.id = b.patient_id
                     AND p.role_id = 2
                     AND p.patient_id = " . PATIENT_SCOPE_ID . "
                 WHERE b.id IN ($placeholders)"
            );
            if ($stmt) {
                $stmt->bind_param($types, ...$valid_ids);
                if ($stmt->execute() && $stmt->affected_rows >= 1) {
                    $deleted_count = $stmt->affected_rows;
                    $stmt->close();
                    $_SESSION['bprs_action_success'] = $deleted_count . ' BPRS session record' . ($deleted_count === 1 ? '' : 's') . ' deleted successfully.';
                    $_SESSION['bprs_csrf_token'] = bin2hex(random_bytes(32));
                    header('Location: ' . $_SERVER['PHP_SELF']);
                    exit;
                }
                $stmt->close();
            }
            $action_error = 'Selected sessions could not be deleted.';
        }
    }
}

if (isset($_SESSION['bprs_action_success'])) {
    $action_success = (string) $_SESSION['bprs_action_success'];
    unset($_SESSION['bprs_action_success']);
}

/* =========================================================
   MAIN TABLE QUERY (Lightweight Summary per Patient)
   ========================================================= */
$clinician_filled_count = 0;
$patient_filled_count = 0;

if (!$session_schema_ready) {
    $load_error = 'Assessment session numbers could not be loaded. Please contact the system administrator.';
} else {
    $records_query = "SELECT b.id, b.patient_id, b.assessment_date, b.session_number, b.total_score,
            {$filled_by_select}
            TRIM(CONCAT(COALESCE(p.first_name, ''), ' ', COALESCE(NULLIF(p.last_name, '.'), ''))) AS patient_name,
            TRIM(CONCAT(COALESCE(c.first_name, ''), ' ', COALESCE(NULLIF(c.last_name, '.'), ''))) AS clinician_name
        FROM bprs_assessments b
        INNER JOIN users p ON p.id = b.patient_id
            AND p.role_id = 2
            AND p.patient_id = " . PATIENT_SCOPE_ID . "
        LEFT JOIN users c ON c.id = b.clinician_id
        ORDER BY b.assessment_date DESC, b.id DESC";

    $records_result = $conn->query($records_query);
    if ($records_result) {
        while ($record = $records_result->fetch_assoc()) {
            $records[] = $record;
            $pid = (int) $record['patient_id'];
            $patient_name = trim((string) $record['patient_name']) ?: 'Unknown client';
            $filled_by = strtolower(trim((string) ($record['filled_by_type'] ?? 'clinician'))) === 'patient' ? 'patient' : 'clinician';
            $total_score = max(0, (int) $record['total_score']);

            if ($filled_by === 'patient') {
                $patient_filled_count++;
            } else {
                $clinician_filled_count++;
            }

            if (!isset($grouped_patients[$pid])) {
                $grouped_patients[$pid] = [
                    'patient_id'    => $pid,
                    'patient_name'  => $patient_name,
                    'latest'        => $record,
                    'latest_total'  => $total_score,
                    'prev_total'    => null,
                    'session_count' => 1,
                    'score_sum'     => $total_score,
                ];
            } else {
                if ($grouped_patients[$pid]['prev_total'] === null) {
                    $grouped_patients[$pid]['prev_total'] = $total_score;
                }
                $grouped_patients[$pid]['session_count']++;
                $grouped_patients[$pid]['score_sum'] += $total_score;
            }
        }
    } else {
        error_log('BPRS records query failed: ' . $conn->error);
        $load_error = 'Assessment records could not be loaded. Please contact the system administrator.';
    }
}

$total_patients_count = count($grouped_patients);
$total_sessions_count = count($records);
$avg_sessions_per_patient = $total_patients_count > 0 ? round($total_sessions_count / $total_patients_count, 1) : 0;

$sum_latest_totals = 0;
foreach ($grouped_patients as $g) {
    $sum_latest_totals += $g['latest_total'];
}
$avg_latest_score = $total_patients_count > 0 ? round($sum_latest_totals / $total_patients_count, 1) : 0;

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

    .bprs-records-page {
        max-width: 1440px;
        margin: 0 auto;
        padding: 20px 16px 40px;
        font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
    }

    /* Header Card */
    .bprs-records-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 20px;
        margin-bottom: 18px;
        padding: 18px 24px;
        background: #fff;
        border: 1px solid var(--br-border);
        border-top: 4px solid var(--br-primary);
        border-radius: 14px;
        box-shadow: var(--br-shadow);
    }

    .bprs-eyebrow {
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

    .bprs-records-header h1 { margin: 0 0 3px; color: var(--br-text); font-size: 22px; font-weight: 700; letter-spacing: -0.01em; }
    .bprs-records-header p { margin: 0; color: var(--br-muted); font-size: 13px; }

    .bprs-new-btn {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        padding: 9px 16px;
        border-radius: 10px;
        background: var(--br-primary);
        color: #fff;
        font-size: 13px;
        font-weight: 600;
        text-decoration: none;
        box-shadow: 0 3px 10px rgba(15, 118, 110, 0.22);
        transition: all 0.16s ease;
        white-space: nowrap;
    }
    .bprs-new-btn:hover { background: var(--br-primary-dark); color: #fff; transform: translateY(-1px); }

    /* 4-Column KPI Strip */
    .bprs-kpi-strip { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; margin-bottom: 18px; }
    .bprs-kpi-card { background: #fff; border: 1px solid var(--br-border); border-radius: 12px; padding: 14px 18px; box-shadow: 0 2px 10px rgba(15, 23, 42, 0.035); display: flex; align-items: center; justify-content: space-between; gap: 12px; transition: transform 0.16s ease, box-shadow 0.16s ease; }
    .bprs-kpi-card:hover { transform: translateY(-2px); box-shadow: 0 8px 20px -4px rgba(15, 23, 42, 0.08); }
    .kpi-label { font-size: 10.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: var(--br-muted); margin-bottom: 3px; }
    .kpi-value { font-size: 22px; font-weight: 800; color: var(--br-text); line-height: 1.1; }
    .kpi-value small { font-size: 12.5px; font-weight: 600; color: #94a3b8; }
    .kpi-sub { font-size: 11px; color: var(--br-muted); margin-top: 3px; }
    .kpi-icon-box { width: 40px; height: 40px; border-radius: 10px; display: grid; place-items: center; font-size: 16px; flex-shrink: 0; }
    .kpi-icon-teal { background: #f0fdfa; color: #0f766e; border: 1px solid #ccfbf1; }
    .kpi-icon-indigo { background: #eef2ff; color: #4338ca; border: 1px solid #e0e7ff; }
    .kpi-icon-sky { background: #e0f2fe; color: #0369a1; border: 1px solid #bae6fd; }
    .kpi-icon-emerald { background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; }

    /* Main Panel */
    .bprs-panel { overflow: hidden; border: 1px solid var(--br-border); border-radius: 14px; background: #fff; box-shadow: var(--br-shadow); }
    .bprs-panel-head { display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 12px 20px; background: linear-gradient(to right, #f8fafc, #f1f5f9); border-bottom: 1px solid var(--br-border); flex-wrap: wrap; }
    .bprs-panel-head h2 { margin: 0; color: var(--br-text); font-size: 13.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; }
    .records-count-pill { display: inline-flex; align-items: center; gap: 6px; padding: 3px 11px; border-radius: 999px; background: var(--br-primary-soft); color: var(--br-primary); border: 1px solid var(--br-primary-border); font-size: 11.5px; font-weight: 600; }

    /* Compact Table Styling */
    .bprs-table-wrap { padding: 12px 18px 16px; }
    .bprs-table { width: 100%; border-collapse: separate; border-spacing: 0; }
    .bprs-table thead th { background: #f8fafc; color: #475569; font-size: 10.5px; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase; padding: 9px 12px; border-top: 1px solid var(--br-border); border-bottom: 1.5px solid var(--br-border); white-space: nowrap; }
    .bprs-table tbody tr { transition: background-color 0.15s ease; }
    .bprs-table tbody tr:hover { background-color: #f8fafc; }
    .bprs-table tbody td { padding: 8px 12px; border-bottom: 1px solid var(--br-border-soft); color: #334155; font-size: 12.5px; vertical-align: middle; line-height: 1.25; }
    .bprs-table tbody tr:last-child td { border-bottom: 0; }

    /* Compact Patient Identity */
    .patient-identity { display: flex; align-items: center; gap: 9px; }
    .patient-avatar { width: 28px; height: 28px; border-radius: 7px; background: linear-gradient(135deg, #0f766e, #0891b2); color: #fff; font-size: 11px; font-weight: 700; display: grid; place-items: center; flex-shrink: 0; }
    .bprs-patient-name { display: block; color: var(--br-text); font-weight: 600; font-size: 13px; white-space: nowrap; }
    .bprs-date-cell, .bprs-clinician-cell { font-weight: 500; color: #334155; white-space: nowrap; }

    /* Compact Score + Trend + Combined Meta */
    .score-summary-cell { min-width: 155px; }
    .score-summary-top { display: flex; align-items: center; justify-content: space-between; gap: 6px; margin-bottom: 4px; }
    .score-total-num { font-size: 12.5px; font-weight: 700; color: var(--br-text); white-space: nowrap; }
    .score-total-num span { font-size: 10.5px; font-weight: 500; color: #94a3b8; }
    .trend-pill { display: inline-flex; align-items: center; gap: 3px; padding: 1px 6px; border-radius: 999px; font-size: 10px; font-weight: 700; white-space: nowrap; }
    .trend-down { background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; }
    .trend-up { background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; }
    .trend-flat { background: #f1f5f9; color: #475569; border: 1px solid #e2e8f0; }
    .mini-score-track { height: 5px; border-radius: 999px; background: #edf2f7; overflow: hidden; }
    .mini-score-fill { display: block; height: 100%; border-radius: 999px; background: linear-gradient(90deg, #0f766e, #14b8a6); }
    .score-meta-line { margin-top: 3px; font-size: 10.5px; color: #64748b; white-space: nowrap; }
    .score-meta-line strong { color: #334155; font-weight: 600; }

    /* Filled By Badges */
    .filled-by-badge { display: inline-flex; align-items: center; gap: 5px; padding: 2px 8px; border-radius: 999px; font-size: 11px; font-weight: 500; white-space: nowrap; }
    .filled-by-patient { background: #dcfce7; color: #15803d; border: 1px solid #bbf7d0; }
    .filled-by-clinician { background: #e0e7ff; color: #3730a3; border: 1px solid #c7d2fe; }

    /* Compact Action Buttons */
    .bprs-icon-btn { display: inline-flex; align-items: center; justify-content: center; width: 28px; height: 28px; padding: 0; border-radius: 7px; font-size: 12.5px; transition: all 0.15s ease; cursor: pointer; }
    .bprs-chart-btn { border: 1px solid #c7d2fe; background: #eef2ff; color: #4338ca; }
    .bprs-chart-btn:hover { background: #4338ca; border-color: #4338ca; color: #fff; }
    .bprs-delete-btn { border: 1px solid #fecaca; background: #fff; color: #dc2626; }
    .bprs-delete-btn:hover { background: #dc2626; border-color: #dc2626; color: #fff; }

    /* Toast */
    .bprs-toast { position: fixed; top: 16px; right: 16px; z-index: 1100; display: flex; width: min(360px, calc(100vw - 32px)); align-items: center; gap: 13px; overflow: hidden; padding: 12px 16px; border-radius: 10px; color: #fff; box-shadow: 0 8px 20px rgba(15,23,42,.2); opacity: 1; transform: translateY(0); transition: opacity .25s ease, transform .25s ease; }
    .bprs-toast-success { background: #0f766e; }
    .bprs-toast-error { background: #dc2626; }
    .bprs-toast.is-hiding { opacity: 0; transform: translateY(-8px); }
    .bprs-toast-icon { display: grid; width: 34px; height: 34px; flex: 0 0 auto; place-items: center; border: 2px solid rgba(255,255,255,.9); border-radius: 50%; font-size: 15px; }
    .bprs-toast-copy { min-width: 0; }
    .bprs-toast-title { margin-right: 8px; font-size: 14px; font-weight: 700; }
    .bprs-toast-message { font-size: 12.5px; }
    .bprs-toast-progress { position: absolute; right: 0; bottom: 0; left: 0; height: 3px; background: rgba(255,255,255,.35); transform: scaleX(0); transform-origin: left; animation: bprs-toast-progress 3s linear forwards; }
    @keyframes bprs-toast-progress { to { transform: scaleX(1); } }
    @media (prefers-reduced-motion: reduce) { .bprs-toast { transition: none; } .bprs-toast-progress { animation: none; } }

    .bprs-empty, .bprs-error { padding: 42px 20px; color: var(--br-muted); font-size: 13.5px; text-align: center; }
    .bprs-error { color: #991b1b; }

    @media (max-width: 1024px) { .bprs-kpi-strip { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    @media (max-width: 768px) {
        .bprs-records-page { padding: 14px 10px 28px; }
        .bprs-records-header { flex-direction: column; align-items: flex-start; padding: 16px; }
        .bprs-new-btn { width: 100%; justify-content: center; }
        .bprs-table-wrap { padding: 10px 12px 14px; }
    }
    @media (max-width: 520px) { .bprs-kpi-strip { grid-template-columns: 1fr; } }
</style>

<div class="container-fluid py-2 px-2 px-md-4">
    <div class="bprs-records-page">
        <?php if ($action_success !== ''): ?>
            <div class="bprs-toast bprs-toast-success" id="bprsSuccessToast" role="status" aria-live="polite">
                <span class="bprs-toast-icon" aria-hidden="true"><i class="fa-solid fa-check"></i></span>
                <span class="bprs-toast-copy"><strong class="bprs-toast-title">Success!</strong><span class="bprs-toast-message"><?php echo bprs_records_escape($action_success); ?></span></span>
                <span class="bprs-toast-progress" aria-hidden="true"></span>
            </div>
        <?php endif; ?>
        <?php if ($action_error !== ''): ?>
            <div class="bprs-toast bprs-toast-error" id="bprsErrorToast" role="alert" aria-live="assertive">
                <span class="bprs-toast-icon" aria-hidden="true"><i class="fa-solid fa-triangle-exclamation"></i></span>
                <span class="bprs-toast-copy"><strong class="bprs-toast-title">Error!</strong><span class="bprs-toast-message"><?php echo bprs_records_escape($action_error); ?></span></span>
                <span class="bprs-toast-progress" aria-hidden="true"></span>
            </div>
        <?php endif; ?>

        <!-- Header -->
        <div class="bprs-records-header">
            <div>
                <div class="bprs-eyebrow">
                    <i class="fa-solid fa-clipboard-list" aria-hidden="true"></i> Clinical Rating Scale
                </div>
                <h1>BPRS Assessment Records</h1>
                <p>Patient-wise Brief Psychiatric Rating Scale overview. Click any patient's Sessions button to load individual scores on demand.</p>
            </div>
            <a class="bprs-new-btn" href="bprs-assessments.php">
                <i class="bi bi-plus-lg" aria-hidden="true"></i> New Assessment
            </a>
        </div>

        <!-- 4-Column KPI Summary Strip -->
        <div class="bprs-kpi-strip">
            <div class="bprs-kpi-card">
                <div>
                    <div class="kpi-label">Total Patients</div>
                    <div class="kpi-value"><?php echo $total_patients_count; ?></div>
                    <div class="kpi-sub">Active evaluated profiles</div>
                </div>
                <div class="kpi-icon-box kpi-icon-teal"><i class="fa-solid fa-users"></i></div>
            </div>
            <div class="bprs-kpi-card">
                <div>
                    <div class="kpi-label">Total Sessions</div>
                    <div class="kpi-value"><?php echo $total_sessions_count; ?></div>
                    <div class="kpi-sub">Avg <?php echo $avg_sessions_per_patient; ?> sessions / patient</div>
                </div>
                <div class="kpi-icon-box kpi-icon-indigo"><i class="fa-solid fa-layer-group"></i></div>
            </div>
            <div class="bprs-kpi-card">
                <div>
                    <div class="kpi-label">Avg Latest Score</div>
                    <div class="kpi-value"><?php echo $avg_latest_score; ?> <small>/ 126</small></div>
                    <div class="kpi-sub">Mean latest BPRS total</div>
                </div>
                <div class="kpi-icon-box kpi-icon-sky"><i class="fa-solid fa-chart-line"></i></div>
            </div>
            <div class="bprs-kpi-card">
                <div>
                    <div class="kpi-label">Submissions Split</div>
                    <div class="kpi-value"><?php echo $clinician_filled_count; ?> <small>/ <?php echo $patient_filled_count; ?></small></div>
                    <div class="kpi-sub">Clinician vs Patient filled</div>
                </div>
                <div class="kpi-icon-box kpi-icon-emerald"><i class="fa-solid fa-user-doctor"></i></div>
            </div>
        </div>

        <!-- Main Patient Directory Table -->
        <section class="bprs-panel" aria-labelledby="bprs-records-title">
            <div class="bprs-panel-head">
                <h2 id="bprs-records-title">Patient Assessment Directory</h2>
                <div class="d-flex align-items-center gap-2">
                    <button type="button" id="mainBulkDeleteBtn" class="btn btn-sm btn-danger d-none">
                        <i class="bi bi-trash me-1"></i> Delete Selected (<span id="mainSelectedCount">0</span>)
                    </button>
                    <span class="records-count-pill">
                        <?php echo $total_patients_count; ?> Patient<?php echo $total_patients_count === 1 ? '' : 's'; ?>
                        &middot;
                        <?php echo $total_sessions_count; ?> Session<?php echo $total_sessions_count === 1 ? '' : 's'; ?>
                    </span>
                </div>
            </div>

            <?php if ($load_error !== ''): ?>
                <div class="bprs-error" role="alert"><?php echo bprs_records_escape($load_error); ?></div>
            <?php elseif (empty($grouped_patients)): ?>
                <div class="bprs-empty">No BPRS assessments have been saved yet.</div>
            <?php else: ?>
                <div class="table-responsive bprs-table-wrap">
                    <table id="bprsRecordsTable" class="bprs-table custom-datatable">
                        <thead>
                            <tr>
                                <th class="no-sort text-center" style="width: 34px;">
                                    <input type="checkbox" class="form-check-input js-main-select-all" aria-label="Select all patients">
                                </th>
                                <th>Client</th>
                                <th>Latest Date</th>
                                <th>Sessions</th>
                                <th>BPRS Total Score</th>
                                <th>Doctor Name</th>
                                <th>Filled By</th>
                                <th class="no-sort">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($grouped_patients as $pid => $group): ?>
                                <?php
                                $latest = $group['latest'];
                                $session_count = (int) $group['session_count'];
                                $patient_name = $group['patient_name'];
                                $initials = bprs_get_initials($patient_name);
                                $clinician_name = trim((string) $latest['clinician_name']) ?: 'Unknown doctor';
                                $is_patient_filled = strtolower(trim((string) ($latest['filled_by_type'] ?? 'clinician'))) === 'patient';

                                $latest_total = (int) $group['latest_total'];
                                $prev_total = $group['prev_total'];
                                $score_sum = (int) $group['score_sum'];
                                $avg_patient_score = $session_count > 0 ? round($score_sum / $session_count, 1) : 0;
                                $max_combined = $session_count * 126;
                                $score_pct = min(100, round(($avg_patient_score / 126) * 100));

                                if ($prev_total === null) {
                                    $trend_html = '<span class="trend-pill trend-flat">Baseline</span>';
                                } else {
                                    $delta = $latest_total - $prev_total;
                                    if ($delta < 0) {
                                        $trend_html = '<span class="trend-pill trend-down"><i class="fa-solid fa-arrow-down fa-2xs"></i> ' . $delta . '</span>';
                                    } elseif ($delta > 0) {
                                        $trend_html = '<span class="trend-pill trend-up"><i class="fa-solid fa-arrow-up fa-2xs"></i> +' . $delta . '</span>';
                                    } else {
                                        $trend_html = '<span class="trend-pill trend-flat">No change</span>';
                                    }
                                }
                                ?>
                                <tr>
                                    <td class="text-center">
                                        <input type="checkbox" class="form-check-input js-main-row-check" value="<?php echo $pid; ?>" aria-label="Select <?php echo bprs_records_escape($patient_name); ?>">
                                    </td>
                                    <td>
                                        <div class="patient-identity">
                                            <span class="patient-avatar" aria-hidden="true"><?php echo bprs_records_escape($initials); ?></span>
                                            <span class="bprs-patient-name"><?php echo bprs_records_escape($patient_name); ?></span>
                                        </div>
                                    </td>
                                    <td class="bprs-date-cell" data-order="<?php echo bprs_records_escape($latest['assessment_date']); ?>">
                                        <i class="fa-regular fa-calendar me-1 text-muted"></i>
                                        <?php echo bprs_records_escape(date('d M Y', strtotime($latest['assessment_date']))); ?>
                                    </td>
                                    <td data-order="<?php echo $session_count; ?>">
                                        <button type="button"
                                                class="sessions-modal-btn js-open-sessions"
                                                data-patient-id="<?php echo $pid; ?>"
                                                data-patient-name="<?php echo bprs_records_escape($patient_name); ?>">
                                            <i class="fa-solid fa-layer-group fa-xs" aria-hidden="true"></i>
                                            <span><?php echo $session_count; ?> Session<?php echo $session_count === 1 ? '' : 's'; ?></span>
                                        </button>
                                    </td>
                                    <td data-order="<?php echo $avg_patient_score; ?>">
    <div class="score-summary-cell">
        <div class="score-summary-top">
            <span class="score-total-num">
                <?php echo $avg_patient_score; ?>
                <span>/ 126<?php echo $session_count > 1 ? ' Avg' : ''; ?></span>
            </span>
        </div>
        <div class="mini-score-track" aria-hidden="true">
            <span class="mini-score-fill" style="width: <?php echo $score_pct; ?>%;"></span>
        </div>
    </div>
</td>

                                    <td class="bprs-clinician-cell"><?php echo bprs_records_escape($clinician_name); ?></td>
                                    <td>
                                        <span class="filled-by-badge <?php echo $is_patient_filled ? 'filled-by-patient' : 'filled-by-clinician'; ?>">
                                            <i class="fa-solid <?php echo $is_patient_filled ? 'fa-user' : 'fa-user-doctor'; ?>" aria-hidden="true"></i>
                                            <?php echo $is_patient_filled ? 'Patient' : 'Clinician'; ?>
                                        </span>
                                    </td>
                                    <td>
                                        <div class="d-flex align-items-center gap-2">
                                            <a class="bprs-icon-btn bprs-chart-btn text-decoration-none"
                                               href="assessment-session-report.php?type=bprs&patient_id=<?php echo $pid; ?>"
                                               title="Session Progress Report (Pie Chart)"
                                               aria-label="Session Progress Report">
                                                <i class="fa-solid fa-chart-pie"></i>
                                            </a>
                                            <button type="button"
                                                    class="bprs-icon-btn bprs-delete-btn js-open-delete"
                                                    data-id="<?php echo $pid; ?>"
                                                    data-field="patient_id"
                                                    data-submit="delete_patient_assessments"
                                                    data-msg="Delete all <?php echo $session_count; ?> BPRS session<?php echo $session_count === 1 ? '' : 's'; ?> for <?php echo bprs_records_escape($patient_name); ?>?"
                                                    title="Delete All Sessions"
                                                    aria-label="Delete All Sessions">
                                                <i class="bi bi-trash" aria-hidden="true"></i>
                                            </button>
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
    var $toast = $('#bprsSuccessToast, #bprsErrorToast');
    if ($toast.length) {
        setTimeout(function () {
            $toast.addClass('is-hiding');
        }, 3000);
    }
});

// Configure Common AJAX jQuery Sessions Modal for BPRS
window.SESSIONS_MODAL = {
    type: 'bprs',
    title: 'BPRS',
    ajaxUrl: 'bprs-assessment-records.php',
    csrf: <?php echo json_encode($_SESSION['bprs_csrf_token']); ?>,
    deleteField: 'assessment_id',
    deleteSubmit: 'delete_assessment',
    bulkMainField: 'patient_ids[]',
    bulkMainSubmit: 'bulk_delete_patients',
    bulkSessionField: 'session_ids[]',
    bulkSessionSubmit: 'bulk_delete_sessions',
    reportUrl: 'bprs-assessment-score.php?id=',
    editUrl: '',
    columns: [
        { key: 'session',   label: 'Session' },
        { key: 'date',      label: 'Date' },
        { key: 'total',     label: 'BPRS Total' },
        { key: 'clinician', label: 'Doctor Name' },
        { key: 'filled_by', label: 'Filled By' }
    ]
};
</script>

<?php
require 'partials/sessions-modal.php';
require 'layout/footer.php';
?>
