<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
ob_start();

require_once __DIR__ . '/includes/auth-middleware.php';
$current_role = app_require_roles([1, 2, 3]);
$current_user_id = (int) ($_SESSION['user_id'] ?? 0);
$can_delete_records = app_can_delete_assessment_records();
app_require_admin_for_delete_post(['delete_assessment', 'delete_patient_assessments', 'bulk_delete_patients', 'bulk_delete_sessions']);

require 'config.php';
require 'ymrs-assessment-schema.php';
require_once 'assessment-session.php';

$page_title = 'YMRS Assessment Records - Vimhans Academic';
$records = [];
$grouped_patients = [];
$load_error = '';
$ymrs_schema_ready = $ymrs_schema_ready && assessment_session_ensure_schema($conn, 'ymrs_assessments');
$action_success = '';
$action_error = '';

if (!isset($_SESSION['ymrs_csrf_token'])) {
    $_SESSION['ymrs_csrf_token'] = bin2hex(random_bytes(32));
}

function ymrs_records_escape($v)
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

function ymrs_get_initials($name)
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

function ymrs_format_date($date)
{
    $d = trim((string) $date);
    if ($d === '' || $d === '0000-00-00' || strtotime($d) === false) {
        return '—';
    }
    return date('d M Y', strtotime($d));
}

function ymrs_severity_info($score)
{
    $sc = (int) $score;
    if ($sc >= 26) {
        return ['Severe Mania', 'severe', 'bg-danger-subtle text-danger'];
    }
    if ($sc >= 20) {
        return ['Moderate Mania', 'moderate', 'bg-warning-subtle text-warning-emphasis'];
    }
    if ($sc >= 13) {
        return ['Minimal / Mild', 'mild', 'bg-info-subtle text-info-emphasis'];
    }
    return ['Normal / Remission', 'normal', 'bg-success-subtle text-success'];
}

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
    if ($current_role === 2) {
        $ajax_pid = $current_user_id;
    }
    if (!$ymrs_schema_ready || $ajax_pid === false || $ajax_pid < 1) {
        echo json_encode(['status' => 'error', 'rows' => []]);
        exit;
    }

    $ajax_sql = "SELECT y.id, y.assessment_date, y.session_number, y.total_score,
            TRIM(CONCAT(COALESCE(c.first_name, ''), ' ', COALESCE(NULLIF(c.last_name, '.'), ''))) AS clinician_name
        FROM ymrs_assessments y
        INNER JOIN users u ON u.id = y.patient_id
            AND u.role_id = 2
            AND u.patient_id = " . PATIENT_SCOPE_ID . "
        LEFT JOIN users c ON c.id = y.clinician_id
        WHERE y.patient_id = ?
        ORDER BY y.assessment_date DESC, y.id DESC";

    $stmt = $conn->prepare($ajax_sql);
    $rows = [];
    if ($stmt) {
        $stmt->bind_param('i', $ajax_pid);
        if ($stmt->execute()) {
            $res = $stmt->get_result();
            while ($r = $res->fetch_assoc()) {
                $sc = max(0, (int) $r['total_score']);
                $sess_num = (int) ($r['session_number'] ?? 0);
                $sess_label = $sess_num > 0 ? ('Session #' . $sess_num) : 'Session';
                $clinician_name = trim((string) $r['clinician_name']) ?: 'Unknown clinician';
                list($sev_label, , $sev_badge) = ymrs_severity_info($sc);

                $rows[] = [
                    'id'           => (int) $r['id'],
                    'session_text' => $sess_label,
                    'session'      => '<strong>' . ymrs_records_escape($sess_label) . '</strong>',
                    'date'         => ymrs_format_date($r['assessment_date'] ?? ''),
                    'total'        => '<span class="badge bg-dark">' . $sc . ' / 60</span>',
                    'severity'     => '<span class="badge ' . $sev_badge . '">' . ymrs_records_escape($sev_label) . '</span>',
                    'clinician'    => ymrs_records_escape($clinician_name),
                    'can_delete'   => $can_delete_records,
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
    $self_url = basename($_SERVER['PHP_SELF']);

    if (!is_string($posted_token) || !hash_equals($_SESSION['ymrs_csrf_token'], $posted_token)) {
        $action_error = 'Your session token expired. Please try again.';
    } elseif (!$ymrs_schema_ready) {
        $action_error = 'Assessment records are unavailable. Please try again later.';
    } elseif (isset($_POST['delete_assessment'])) {
        $assessment_id = filter_var($_POST['assessment_id'] ?? null, FILTER_VALIDATE_INT);
        if ($assessment_id === false || $assessment_id < 1) {
            $action_error = 'Invalid assessment reference.';
        } else {
            $delete_stmt = $conn->prepare(
                'DELETE y FROM ymrs_assessments y
                 INNER JOIN users u ON u.id = y.patient_id
                     AND u.role_id = 2
                     AND u.patient_id = ' . PATIENT_SCOPE_ID . '
                 WHERE y.id = ?'
            );
            if ($delete_stmt) {
                $delete_stmt->bind_param('i', $assessment_id);
                if ($delete_stmt->execute() && $delete_stmt->affected_rows === 1) {
                    $delete_stmt->close();
                    $_SESSION['ymrs_action_success'] = 'YMRS session record deleted successfully.';
                    $_SESSION['ymrs_csrf_token'] = bin2hex(random_bytes(32));
                    header('Location: ' . $self_url);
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
                'DELETE y FROM ymrs_assessments y
                 INNER JOIN users u ON u.id = y.patient_id
                     AND u.role_id = 2
                     AND u.patient_id = ' . PATIENT_SCOPE_ID . '
                 WHERE y.patient_id = ?'
            );
            if ($delete_stmt) {
                $delete_stmt->bind_param('i', $del_patient_id);
                if ($delete_stmt->execute() && $delete_stmt->affected_rows >= 1) {
                    $deleted_count = $delete_stmt->affected_rows;
                    $delete_stmt->close();
                    $_SESSION['ymrs_action_success'] = $deleted_count . ' YMRS session record' . ($deleted_count === 1 ? '' : 's') . ' deleted successfully.';
                    $_SESSION['ymrs_csrf_token'] = bin2hex(random_bytes(32));
                    header('Location: ' . $self_url);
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
                "DELETE y FROM ymrs_assessments y
                 INNER JOIN users u ON u.id = y.patient_id
                     AND u.role_id = 2
                     AND u.patient_id = " . PATIENT_SCOPE_ID . "
                 WHERE y.patient_id IN ($placeholders)"
            );
            if ($stmt) {
                $stmt->bind_param($types, ...$valid_ids);
                if ($stmt->execute() && $stmt->affected_rows >= 1) {
                    $deleted_count = $stmt->affected_rows;
                    $stmt->close();
                    $_SESSION['ymrs_action_success'] = $deleted_count . ' YMRS session record' . ($deleted_count === 1 ? '' : 's') . ' deleted successfully.';
                    $_SESSION['ymrs_csrf_token'] = bin2hex(random_bytes(32));
                    header('Location: ' . $self_url);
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
                "DELETE y FROM ymrs_assessments y
                 INNER JOIN users u ON u.id = y.patient_id
                     AND u.role_id = 2
                     AND u.patient_id = " . PATIENT_SCOPE_ID . "
                 WHERE y.id IN ($placeholders)"
            );
            if ($stmt) {
                $stmt->bind_param($types, ...$valid_ids);
                if ($stmt->execute() && $stmt->affected_rows >= 1) {
                    $deleted_count = $stmt->affected_rows;
                    $stmt->close();
                    $_SESSION['ymrs_action_success'] = $deleted_count . ' YMRS session record' . ($deleted_count === 1 ? '' : 's') . ' deleted successfully.';
                    $_SESSION['ymrs_csrf_token'] = bin2hex(random_bytes(32));
                    header('Location: ' . $self_url);
                    exit;
                }
                $stmt->close();
            }
            $action_error = 'Selected sessions could not be deleted.';
        }
    }
}

if (isset($_SESSION['ymrs_action_success'])) {
    $action_success = (string) $_SESSION['ymrs_action_success'];
    unset($_SESSION['ymrs_action_success']);
}

/* =========================================================
   MAIN TABLE QUERY (Lightweight Summary per Patient)
   ========================================================= */
$normal_count = 0;
$elevated_count = 0;

if (!$ymrs_schema_ready) {
    $load_error = 'Assessment records are unavailable. Please contact the system administrator.';
} else {
    $sql = "SELECT y.id, y.patient_id, y.assessment_date, y.session_number, y.total_score,
                   TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(NULLIF(u.last_name,'.'),''))) AS patient_name,
                   TRIM(CONCAT(COALESCE(c.first_name,''),' ',COALESCE(NULLIF(c.last_name,'.'),''))) AS clinician_name
            FROM ymrs_assessments y
            INNER JOIN users u ON u.id = y.patient_id AND u.role_id = 2 AND u.patient_id = " . PATIENT_SCOPE_ID . "
            LEFT JOIN users c ON c.id = y.clinician_id
            ORDER BY y.assessment_date DESC, y.id DESC";
    if ($current_role === 2) {
        $sql = str_replace('ORDER BY y.assessment_date DESC, y.id DESC', 'WHERE y.patient_id = ' . $current_user_id . ' ORDER BY y.assessment_date DESC, y.id DESC', $sql);
    }
    $res = $conn->query($sql);
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $records[] = $r;
            $pid = (int) $r['patient_id'];
            $patient_name = trim((string) $r['patient_name']) ?: 'Unknown patient';
            $total_score = max(0, (int) $r['total_score']);

            if ($total_score < 13) {
                $normal_count++;
            } elseif ($total_score >= 20) {
                $elevated_count++;
            }

            if (!isset($grouped_patients[$pid])) {
                $grouped_patients[$pid] = [
                    'patient_id'    => $pid,
                    'patient_name'  => $patient_name,
                    'latest'        => $r,
                    'latest_total'  => $total_score,
                    'prev_total'    => null,
                    'session_count' => 1,
                ];
            } else {
                if ($grouped_patients[$pid]['prev_total'] === null) {
                    $grouped_patients[$pid]['prev_total'] = $total_score;
                }
                $grouped_patients[$pid]['session_count']++;
            }
        }
    } else {
        error_log('YMRS records query failed: ' . $conn->error);
        $load_error = 'Assessment records could not be loaded.';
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
        --yr-primary: #0f766e;
        --yr-primary-dark: #115e59;
        --yr-primary-soft: #f0fdfa;
        --yr-primary-border: #99f6e4;
        --yr-border: #e2e8f0;
        --yr-border-soft: #f1f5f9;
        --yr-text: #0f172a;
        --yr-muted: #64748b;
        --yr-shadow: 0 4px 20px -2px rgba(15, 23, 42, 0.06), 0 2px 6px -1px rgba(15, 23, 42, 0.04);
    }

    .ymrs-records-page {
        max-width: 1440px;
        margin: 0 auto;
        padding: 20px 16px 40px;
        font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
    }

    /* Header Card */
    .ymrs-records-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 20px;
        margin-bottom: 18px;
        padding: 18px 24px;
        background: #fff;
        border: 1px solid var(--yr-border);
        border-top: 4px solid var(--yr-primary);
        border-radius: 14px;
        box-shadow: var(--yr-shadow);
    }

    .ymrs-eyebrow {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 3px 10px;
        border-radius: 999px;
        background: var(--yr-primary-soft);
        color: var(--yr-primary);
        border: 1px solid var(--yr-primary-border);
        font-size: 10.5px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.07em;
        margin-bottom: 6px;
    }

    .ymrs-records-header h1 { margin: 0 0 3px; color: var(--yr-text); font-size: 22px; font-weight: 700; letter-spacing: -0.01em; }
    .ymrs-records-header p { margin: 0; color: var(--yr-muted); font-size: 13px; }

    .ymrs-new-btn {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        padding: 9px 16px;
        border-radius: 10px;
        background: var(--yr-primary);
        color: #fff;
        font-size: 13px;
        font-weight: 600;
        text-decoration: none;
        box-shadow: 0 3px 10px rgba(15, 118, 110, 0.22);
        transition: all 0.16s ease;
        white-space: nowrap;
    }
    .ymrs-new-btn:hover { background: var(--yr-primary-dark); color: #fff; transform: translateY(-1px); }

    /* 4-Column KPI Strip */
    .ymrs-kpi-strip { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; margin-bottom: 18px; }
    .ymrs-kpi-card { background: #fff; border: 1px solid var(--yr-border); border-radius: 12px; padding: 14px 18px; box-shadow: 0 2px 10px rgba(15, 23, 42, 0.035); display: flex; align-items: center; justify-content: space-between; gap: 12px; transition: transform 0.16s ease, box-shadow 0.16s ease; }
    .ymrs-kpi-card:hover { transform: translateY(-2px); box-shadow: 0 8px 20px -4px rgba(15, 23, 42, 0.08); }
    .kpi-label { font-size: 10.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: var(--yr-muted); margin-bottom: 3px; }
    .kpi-value { font-size: 22px; font-weight: 800; color: var(--yr-text); line-height: 1.1; }
    .kpi-value small { font-size: 12.5px; font-weight: 600; color: #94a3b8; }
    .kpi-sub { font-size: 11px; color: var(--yr-muted); margin-top: 3px; }
    .kpi-icon-box { width: 40px; height: 40px; border-radius: 10px; display: grid; place-items: center; font-size: 16px; flex-shrink: 0; }
    .kpi-icon-teal { background: #f0fdfa; color: #0f766e; border: 1px solid #ccfbf1; }
    .kpi-icon-indigo { background: #eef2ff; color: #4338ca; border: 1px solid #e0e7ff; }
    .kpi-icon-sky { background: #e0f2fe; color: #0369a1; border: 1px solid #bae6fd; }
    .kpi-icon-rose { background: #fef2f2; color: #dc2626; border: 1px solid #fecaca; }

    /* Main Panel */
    .ymrs-panel { overflow: hidden; border: 1px solid var(--yr-border); border-radius: 14px; background: #fff; box-shadow: var(--yr-shadow); }
    .ymrs-panel-head { display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 12px 20px; background: linear-gradient(to right, #f8fafc, #f1f5f9); border-bottom: 1px solid var(--yr-border); flex-wrap: wrap; }
    .ymrs-panel-head h2 { margin: 0; color: var(--yr-text); font-size: 13.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; }
    .records-count-pill { display: inline-flex; align-items: center; gap: 6px; padding: 3px 11px; border-radius: 999px; background: var(--yr-primary-soft); color: var(--yr-primary); border: 1px solid var(--yr-primary-border); font-size: 11.5px; font-weight: 600; }

    /* Compact Table Styling */
    .ymrs-table-wrap { padding: 12px 18px 16px; }
    .ymrs-table { width: 100%; border-collapse: separate; border-spacing: 0; }
    .ymrs-table thead th { background: #f8fafc; color: #475569; font-size: 10.5px; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase; padding: 9px 12px; border-top: 1px solid var(--yr-border); border-bottom: 1.5px solid var(--yr-border); white-space: nowrap; }
    .ymrs-table tbody tr { transition: background-color 0.15s ease; }
    .ymrs-table tbody tr:hover { background-color: #f8fafc; }
    .ymrs-table tbody td { padding: 8px 12px; border-bottom: 1px solid var(--yr-border-soft); color: #334155; font-size: 12.5px; vertical-align: middle; line-height: 1.25; }
    .ymrs-table tbody tr:last-child td { border-bottom: 0; }

    /* Compact Patient Identity */
    .patient-identity { display: flex; align-items: center; gap: 9px; }
    .patient-avatar { width: 28px; height: 28px; border-radius: 7px; background: linear-gradient(135deg, #0f766e, #0891b2); color: #fff; font-size: 11px; font-weight: 700; display: grid; place-items: center; flex-shrink: 0; }
    .ymrs-patient-name { display: block; color: var(--yr-text); font-weight: 600; font-size: 13px; white-space: nowrap; }
    .ymrs-date-cell, .ymrs-clinician-cell { font-weight: 500; color: #334155; white-space: nowrap; }

    /* Compact Score + Trend */
    .score-summary-cell { min-width: 145px; }
    .score-summary-top { display: flex; align-items: center; justify-content: space-between; gap: 6px; margin-bottom: 4px; }
    .score-total-num { font-size: 12.5px; font-weight: 700; color: var(--yr-text); white-space: nowrap; }
    .score-total-num span { font-size: 10.5px; font-weight: 500; color: #94a3b8; }
    .trend-pill { display: inline-flex; align-items: center; gap: 3px; padding: 1px 6px; border-radius: 999px; font-size: 10px; font-weight: 700; white-space: nowrap; }
    .trend-down { background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; }
    .trend-up { background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; }
    .trend-flat { background: #f1f5f9; color: #475569; border: 1px solid #e2e8f0; }
    .mini-score-track { height: 5px; border-radius: 999px; background: #edf2f7; overflow: hidden; }
    .mini-score-fill { display: block; height: 100%; border-radius: 999px; background: linear-gradient(90deg, #0f766e, #14b8a6); }

    /* Severity Pill */
    .ymrs-severity { display: inline-flex; align-items: center; gap: 5px; padding: 2px 8px; border-radius: 999px; font-size: 11px; font-weight: 600; white-space: nowrap; }
    .ymrs-severity::before { content: ""; width: 6px; height: 6px; border-radius: 50%; background: currentColor; }
    .ymrs-severity.normal { background: #dcfce7; color: #166534; }
    .ymrs-severity.mild { background: #e0f2fe; color: #0369a1; }
    .ymrs-severity.moderate { background: #fef3c7; color: #92400e; }
    .ymrs-severity.severe { background: #fee2e2; color: #991b1b; }

    /* Compact Action Buttons */
    .ymrs-icon-btn { display: inline-flex; align-items: center; justify-content: center; width: 28px; height: 28px; padding: 0; border-radius: 7px; font-size: 12.5px; transition: all 0.15s ease; cursor: pointer; }
    .ymrs-chart-btn { border: 1px solid #c7d2fe; background: #eef2ff; color: #4338ca; }
    .ymrs-chart-btn:hover { background: #4338ca; border-color: #4338ca; color: #fff; }
    .ymrs-delete-btn { border: 1px solid #fecaca; background: #fff; color: #dc2626; }
    .ymrs-delete-btn:hover { background: #dc2626; border-color: #dc2626; color: #fff; }

    /* Toast */
    .ymrs-toast { position: fixed; top: 16px; right: 16px; z-index: 1100; display: flex; width: min(360px, calc(100vw - 32px)); align-items: center; gap: 13px; overflow: hidden; padding: 12px 16px; border-radius: 10px; color: #fff; box-shadow: 0 8px 20px rgba(15,23,42,.2); opacity: 1; transform: translateY(0); transition: opacity .25s ease, transform .25s ease; }
    .ymrs-toast-success { background: #0f766e; }
    .ymrs-toast-error { background: #dc2626; }
    .ymrs-toast.is-hiding { opacity: 0; transform: translateY(-8px); }
    .ymrs-toast-icon { display: grid; width: 34px; height: 34px; flex: 0 0 auto; place-items: center; border: 2px solid rgba(255,255,255,.9); border-radius: 50%; font-size: 15px; }
    .ymrs-toast-copy { min-width: 0; }
    .ymrs-toast-title { margin-right: 8px; font-size: 14px; font-weight: 700; }
    .ymrs-toast-message { font-size: 12.5px; }
    .ymrs-toast-progress { position: absolute; right: 0; bottom: 0; left: 0; height: 3px; background: rgba(255,255,255,.35); transform: scaleX(0); transform-origin: left; animation: ymrs-toast-progress 3s linear forwards; }
    @keyframes ymrs-toast-progress { to { transform: scaleX(1); } }
    @media (prefers-reduced-motion: reduce) { .ymrs-toast { transition: none; } .ymrs-toast-progress { animation: none; } }

    .ymrs-empty, .ymrs-error { padding: 42px 20px; color: var(--yr-muted); font-size: 13.5px; text-align: center; }
    .ymrs-error { color: #991b1b; }

    @media (max-width: 1024px) { .ymrs-kpi-strip { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    @media (max-width: 768px) {
        .ymrs-records-page { padding: 14px 10px 28px; }
        .ymrs-records-header { flex-direction: column; align-items: flex-start; padding: 16px; }
        .ymrs-new-btn { width: 100%; justify-content: center; }
        .ymrs-table-wrap { padding: 10px 12px 14px; }
    }
    @media (max-width: 520px) { .ymrs-kpi-strip { grid-template-columns: 1fr; } }
</style>

<div class="container-fluid py-2 px-2 px-md-4">
    <div class="ymrs-records-page">
        <?php if ($action_success !== ''): ?>
            <div class="ymrs-toast ymrs-toast-success" id="ymrsSuccessToast" role="status" aria-live="polite">
                <span class="ymrs-toast-icon" aria-hidden="true"><i class="fa-solid fa-check"></i></span>
                <span class="ymrs-toast-copy"><strong class="ymrs-toast-title">Success!</strong><span class="ymrs-toast-message"><?php echo ymrs_records_escape($action_success); ?></span></span>
                <span class="ymrs-toast-progress" aria-hidden="true"></span>
            </div>
        <?php endif; ?>
        <?php if ($action_error !== ''): ?>
            <div class="ymrs-toast ymrs-toast-error" id="ymrsErrorToast" role="alert" aria-live="assertive">
                <span class="ymrs-toast-icon" aria-hidden="true"><i class="fa-solid fa-triangle-exclamation"></i></span>
                <span class="ymrs-toast-copy"><strong class="ymrs-toast-title">Error!</strong><span class="ymrs-toast-message"><?php echo ymrs_records_escape($action_error); ?></span></span>
                <span class="ymrs-toast-progress" aria-hidden="true"></span>
            </div>
        <?php endif; ?>

        <!-- Header -->
        <div class="ymrs-records-header">
            <div>
                <div class="ymrs-eyebrow">
                    <i class="fa-solid fa-clipboard-list" aria-hidden="true"></i> Clinical Rating Scale
                </div>
                <h1>YMRS Assessment Records</h1>
                <p>Patient-wise Young Mania Rating Scale overview. Click any patient's Sessions button to load individual scores on demand.</p>
            </div>
            <a class="ymrs-new-btn" href="ymrs-assessments.php">
                <i class="bi bi-plus-lg" aria-hidden="true"></i> New Assessment
            </a>
        </div>

        <!-- 4-Column KPI Summary Strip -->
        <div class="ymrs-kpi-strip">
            <div class="ymrs-kpi-card">
                <div>
                    <div class="kpi-label">Total Patients</div>
                    <div class="kpi-value"><?php echo $total_patients_count; ?></div>
                    <div class="kpi-sub">Active evaluated profiles</div>
                </div>
                <div class="kpi-icon-box kpi-icon-teal"><i class="fa-solid fa-users"></i></div>
            </div>
            <div class="ymrs-kpi-card">
                <div>
                    <div class="kpi-label">Total Sessions</div>
                    <div class="kpi-value"><?php echo $total_sessions_count; ?></div>
                    <div class="kpi-sub">Avg <?php echo $avg_sessions_per_patient; ?> sessions / patient</div>
                </div>
                <div class="kpi-icon-box kpi-icon-indigo"><i class="fa-solid fa-layer-group"></i></div>
            </div>
            <div class="ymrs-kpi-card">
                <div>
                    <div class="kpi-label">Avg Latest Score</div>
                    <div class="kpi-value"><?php echo $avg_latest_score; ?> <small>/ 60</small></div>
                    <div class="kpi-sub">Mean latest YMRS total</div>
                </div>
                <div class="kpi-icon-box kpi-icon-sky"><i class="fa-solid fa-chart-line"></i></div>
            </div>
            <div class="ymrs-kpi-card">
                <div>
                    <div class="kpi-label">Remission / Elevated</div>
                    <div class="kpi-value"><?php echo $normal_count; ?> <small>/ <?php echo $elevated_count; ?></small></div>
                    <div class="kpi-sub">Normal (&lt;13) vs Mod/Sev (&ge;20)</div>
                </div>
                <div class="kpi-icon-box kpi-icon-rose"><i class="fa-solid fa-heart-pulse"></i></div>
            </div>
        </div>

        <!-- Main Patient Directory Table -->
        <section class="ymrs-panel" aria-labelledby="ymrs-records-title">
            <div class="ymrs-panel-head">
                <h2 id="ymrs-records-title">Patient Assessment Directory</h2>
                <div class="d-flex align-items-center gap-2">
                    <?php if ($can_delete_records): ?>
                        <button type="button" id="mainBulkDeleteBtn" class="btn btn-sm btn-danger d-none">
                            <i class="bi bi-trash me-1"></i> Delete Selected (<span id="mainSelectedCount">0</span>)
                        </button>
                    <?php endif; ?>
                    <span class="records-count-pill">
                        <?php echo $total_patients_count; ?> Patient<?php echo $total_patients_count === 1 ? '' : 's'; ?>
                        &middot;
                        <?php echo $total_sessions_count; ?> Session<?php echo $total_sessions_count === 1 ? '' : 's'; ?>
                    </span>
                </div>
            </div>

            <?php if ($load_error !== ''): ?>
                <div class="ymrs-error" role="alert"><?php echo ymrs_records_escape($load_error); ?></div>
            <?php elseif (empty($grouped_patients)): ?>
                <div class="ymrs-empty">No YMRS assessments have been saved yet.</div>
            <?php else: ?>
                <div class="table-responsive ymrs-table-wrap">
                    <table id="ymrsRecordsTable" class="ymrs-table custom-datatable">
                        <thead>
                            <tr>
                                <?php if ($can_delete_records): ?>
                                    <th class="no-sort text-center" style="width: 34px;">
                                        <input type="checkbox" class="form-check-input js-main-select-all" aria-label="Select all patients">
                                    </th>
                                <?php endif; ?>
                                <th>Patient</th>
                                <th>Latest Date</th>
                                <th>Sessions</th>
                                <th>Latest Score &amp; Trend</th>
                                <th>Severity</th>
                                <th>Clinician</th>
                                <th class="no-sort">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($grouped_patients as $pid => $group): ?>
                                <?php
                                $latest = $group['latest'];
                                $session_count = (int) $group['session_count'];
                                $patient_name = $group['patient_name'];
                                $initials = ymrs_get_initials($patient_name);
                                $clinician_name = trim((string) $latest['clinician_name']) ?: 'Unknown clinician';
                                $latest_date_raw = (string) ($latest['assessment_date'] ?? '');
                                $latest_date_display = ymrs_format_date($latest_date_raw);

                                $latest_total = (int) $group['latest_total'];
                                $prev_total = $group['prev_total'];
                                $score_pct = min(100, round(($latest_total / 60) * 100));
                                list($sev_label, $sev_class) = ymrs_severity_info($latest_total);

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
                                    <?php if ($can_delete_records): ?>
                                        <td class="text-center">
                                            <input type="checkbox" class="form-check-input js-main-row-check" value="<?php echo $pid; ?>" aria-label="Select <?php echo ymrs_records_escape($patient_name); ?>">
                                        </td>
                                    <?php endif; ?>
                                    <td>
                                        <div class="patient-identity">
                                            <span class="patient-avatar" aria-hidden="true"><?php echo ymrs_records_escape($initials); ?></span>
                                            <span class="ymrs-patient-name"><?php echo ymrs_records_escape($patient_name); ?></span>
                                        </div>
                                    </td>
                                    <td class="ymrs-date-cell" data-order="<?php echo ymrs_records_escape($latest_date_raw); ?>">
                                        <i class="fa-regular fa-calendar me-1 text-muted"></i>
                                        <?php echo ymrs_records_escape($latest_date_display); ?>
                                    </td>
                                    <td data-order="<?php echo $session_count; ?>">
                                        <button type="button"
                                                class="sessions-modal-btn js-open-sessions"
                                                data-patient-id="<?php echo $pid; ?>"
                                                data-patient-name="<?php echo ymrs_records_escape($patient_name); ?>">
                                            <i class="fa-solid fa-layer-group fa-xs" aria-hidden="true"></i>
                                            <span><?php echo $session_count; ?> Session<?php echo $session_count === 1 ? '' : 's'; ?></span>
                                        </button>
                                    </td>
                                    <td data-order="<?php echo $latest_total; ?>">
                                        <div class="score-summary-cell">
                                            <div class="score-summary-top">
                                                <span class="score-total-num"><?php echo $latest_total; ?> <span>/ 60</span></span>
                                                <?php echo $trend_html; ?>
                                            </div>
                                            <div class="mini-score-track" aria-hidden="true">
                                                <span class="mini-score-fill" style="width: <?php echo $score_pct; ?>%;"></span>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        <span class="ymrs-severity <?php echo $sev_class; ?>">
                                            <?php echo ymrs_records_escape($sev_label); ?>
                                        </span>
                                    </td>
                                    <td class="ymrs-clinician-cell"><?php echo ymrs_records_escape($clinician_name); ?></td>
                                    <td>
                                        <div class="d-flex align-items-center gap-2">
                                            <a class="ymrs-icon-btn ymrs-chart-btn text-decoration-none"
                                               href="assessment-session-report.php?type=ymrs&patient_id=<?php echo $pid; ?>"
                                               title="Session Progress Report"
                                               aria-label="Session Progress Report">
                                                <i class="fa-solid fa-chart-pie"></i>
                                            </a>
                                            <?php if ($can_delete_records): ?>
                                                <button type="button"
                                                        class="ymrs-icon-btn ymrs-delete-btn js-open-delete"
                                                        data-id="<?php echo $pid; ?>"
                                                        data-field="patient_id"
                                                        data-submit="delete_patient_assessments"
                                                        data-msg="Delete all <?php echo $session_count; ?> YMRS session<?php echo $session_count === 1 ? '' : 's'; ?> for <?php echo ymrs_records_escape($patient_name); ?>?"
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
    var $toast = $('#ymrsSuccessToast, #ymrsErrorToast');
    if ($toast.length) {
        setTimeout(function () {
            $toast.addClass('is-hiding');
        }, 3000);
    }
});

// Configure Common AJAX jQuery Sessions Modal for YMRS
window.SESSIONS_MODAL = {
    type: 'ymrs',
    title: 'YMRS',
    ajaxUrl: 'ymrs-assessment-records.php',
    csrf: <?php echo json_encode($_SESSION['ymrs_csrf_token']); ?>,
    canDelete: <?php echo $can_delete_records ? 'true' : 'false'; ?>,
    deleteField: 'assessment_id',
    deleteSubmit: 'delete_assessment',
    bulkMainField: 'patient_ids[]',
    bulkMainSubmit: 'bulk_delete_patients',
    bulkSessionField: 'session_ids[]',
    bulkSessionSubmit: 'bulk_delete_sessions',
    reportUrl: 'ymrs-assessment-score.php?id=',
    editUrl: '',
    columns: [
        { key: 'session',   label: 'Session' },
        { key: 'date',      label: 'Date' },
        { key: 'total',     label: 'YMRS Total' },
        { key: 'severity',  label: 'Severity' },
        { key: 'clinician', label: 'Clinician' }
    ]
};
</script>

<?php
require 'partials/sessions-modal.php';
require 'layout/footer.php';
ob_end_flush();
?>
