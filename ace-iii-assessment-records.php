<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
ob_start();

require_once __DIR__ . '/includes/auth-middleware.php';
$current_role = app_require_roles([1, 2, 3]);
$current_user_id = (int) ($_SESSION['user_id'] ?? 0);
$can_delete_records = app_can_delete_assessment_records();
app_require_admin_for_delete_post(['delete_record_id', 'delete_patient_assessments', 'bulk_delete_patients', 'bulk_delete_sessions']);

require 'config.php';
require 'ace-iii-assessment-schema.php';
require_once 'assessment-session.php';

$page_title = 'ACE-III Assessment Records - Vimhans Academic';
$records = [];
$grouped_patients = [];
$load_error = '';
$ace_iii_schema_ready = $ace_iii_schema_ready && assessment_session_ensure_schema($conn, 'ace_iii_assessments');

$success_msg = (string) ($_SESSION['ace_iii_saved'] ?? '');
unset($_SESSION['ace_iii_saved']);
$error_msg = (string) ($_SESSION['ace_iii_error'] ?? '');
unset($_SESSION['ace_iii_error']);

if (!isset($_SESSION['ace_iii_records_csrf'])) {
    $_SESSION['ace_iii_records_csrf'] = bin2hex(random_bytes(32));
}

function ace_iii_records_escape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function ace_iii_get_initials($name)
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

function ace_iii_interpretation_meta($total)
{
    $sc = (float) $total;
    if ($sc >= 88) {
        return ['88–100 · Normal', 'normal'];
    }
    if ($sc >= 83) {
        return ['83–87 · Borderline / MCI', 'borderline'];
    }
    return ['≤82 · Abnormal', 'abnormal'];
}

function ace_iii_status_meta($status)
{
    $st = strtolower(trim((string) $status));
    if ($st === 'success') {
        return ['Success', 'success'];
    }
    if ($st === 'draft') {
        return ['Draft', 'draft'];
    }
    return ['Pending', 'pending'];
}

/* =========================================================
   AJAX ENDPOINT: Fetch ACE-III Sessions for a Single Patient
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

    if (!$ace_iii_schema_ready || $ajax_pid === false || $ajax_pid < 1) {
        echo json_encode(['status' => 'error', 'rows' => []]);
        exit;
    }

    $ajax_sql = "SELECT a.id, a.patient_id, a.assessment_date, a.session_number, a.total_score,
                a.attention_score, a.memory_score, a.fluency_score, a.language_score,
                a.visuospatial_score, a.status,
                TRIM(CONCAT(COALESCE(c.first_name, ''), ' ', COALESCE(NULLIF(c.last_name, '.'), ''))) AS clinician_name
         FROM ace_iii_assessments a
         INNER JOIN users u ON u.id = a.patient_id
             AND u.role_id = 2
             AND u.patient_id = " . PATIENT_SCOPE_ID . "
         LEFT JOIN users c ON c.id = a.clinician_id
         WHERE a.patient_id = ?
         ORDER BY a.assessment_date DESC, a.id DESC";

    $stmt = $conn->prepare($ajax_sql);
    $rows = [];
    if ($stmt) {
        $stmt->bind_param('i', $ajax_pid);
        if ($stmt->execute()) {
            $res = $stmt->get_result();
            while ($r = $res->fetch_assoc()) {
                $sess_num = (int) ($r['session_number'] ?? 0);
                $sess_label = $sess_num > 0 ? ('Session #' . $sess_num) : 'Session';
                $total = (int) $r['total_score'];
                list($interp_label, $interp_class) = ace_iii_interpretation_meta($total);
                list($st_label, $st_class) = ace_iii_status_meta($r['status'] ?? 'Pending');

                $can_edit = in_array($current_role, [1, 3], true)
                    || ($current_role === 2 && (int) $r['patient_id'] === $current_user_id);
                $can_report = ($st_class === 'success');
                $clinician_name = trim((string) $r['clinician_name']) ?: 'Waiting for scorer';

                $rows[] = [
                    'id'             => (int) $r['id'],
                    'session_text'   => $sess_label,
                    'session'        => '<strong>' . ace_iii_records_escape($sess_label) . '</strong>',
                    'date'           => !empty($r['assessment_date']) ? date('d M Y', strtotime($r['assessment_date'])) : '—',
                    'attn'           => '<span class="ace-domain-num">' . (int) $r['attention_score'] . '</span>',
                    'mem'            => '<span class="ace-domain-num">' . (int) $r['memory_score'] . '</span>',
                    'flu'            => '<span class="ace-domain-num">' . (int) $r['fluency_score'] . '</span>',
                    'lang'           => '<span class="ace-domain-num">' . (int) $r['language_score'] . '</span>',
                    'visuo'          => '<span class="ace-domain-num">' . (int) $r['visuospatial_score'] . '</span>',
                    'total'          => '<span class="ace-records-total">' . $total . ' / 100</span>',
                    'interpretation' => '<span class="ace-records-interpretation ' . $interp_class . '">' . ace_iii_records_escape($interp_label) . '</span>',
                    'status'         => '<span class="ace-records-status ' . $st_class . '">' . ace_iii_records_escape($st_label) . '</span>',
                    'clinician'      => ace_iii_records_escape($clinician_name),
                    'can_report'     => $can_report,
                    'can_edit'       => $can_edit,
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
    $_SERVER['REQUEST_METHOD'] === 'POST' && $ace_iii_schema_ready && (
        isset($_POST['delete_record_id']) ||
        isset($_POST['delete_patient_assessments']) ||
        isset($_POST['bulk_delete_patients']) ||
        isset($_POST['bulk_delete_sessions'])
    )
) {
    $posted_token = $_POST['csrf_token'] ?? '';

    if (!is_string($posted_token) || !hash_equals($_SESSION['ace_iii_records_csrf'], $posted_token)) {
        $_SESSION['ace_iii_error'] = 'Session expired. Please reload and try again.';
    } elseif (isset($_POST['delete_record_id'])) {
        // 1. Delete Single Session
        $delete_id = filter_var($_POST['delete_record_id'], FILTER_VALIDATE_INT);
        if ($delete_id === false || $delete_id < 1) {
            $_SESSION['ace_iii_error'] = 'Invalid assessment record selected.';
        } else {
            $sql = 'DELETE a FROM ace_iii_assessments a
                    INNER JOIN users u ON u.id = a.patient_id AND u.role_id = 2 AND u.patient_id = ' . PATIENT_SCOPE_ID . '
                    WHERE a.id = ?';
            $del_stmt = $conn->prepare($sql);
            if ($del_stmt) {
                $del_stmt->bind_param('i', $delete_id);
                if ($del_stmt->execute() && $del_stmt->affected_rows === 1) {
                    $_SESSION['ace_iii_saved'] = 'ACE-III session deleted successfully.';
                    $_SESSION['ace_iii_records_csrf'] = bin2hex(random_bytes(32));
                } else {
                    $_SESSION['ace_iii_error'] = 'Record not found or could not be deleted.';
                }
                $del_stmt->close();
            } else {
                $_SESSION['ace_iii_error'] = 'Could not prepare delete request.';
            }
        }
    } elseif (isset($_POST['delete_patient_assessments'])) {
        // 2. Delete All Sessions of One Patient
        $del_pid = filter_var($_POST['patient_id'] ?? null, FILTER_VALIDATE_INT);
        if ($del_pid === false || $del_pid < 1) {
            $_SESSION['ace_iii_error'] = 'Invalid patient reference.';
        } else {
            $del_stmt = $conn->prepare(
                'DELETE a FROM ace_iii_assessments a
                 INNER JOIN users u ON u.id = a.patient_id AND u.role_id = 2 AND u.patient_id = ' . PATIENT_SCOPE_ID . '
                 WHERE a.patient_id = ?'
            );
            if ($del_stmt) {
                $del_stmt->bind_param('i', $del_pid);
                if ($del_stmt->execute() && $del_stmt->affected_rows >= 1) {
                    $cnt = $del_stmt->affected_rows;
                    $_SESSION['ace_iii_saved'] = $cnt . ' ACE-III assessment' . ($cnt === 1 ? '' : 's') . ' deleted successfully.';
                    $_SESSION['ace_iii_records_csrf'] = bin2hex(random_bytes(32));
                } else {
                    $_SESSION['ace_iii_error'] = 'No matching records were deleted.';
                }
                $del_stmt->close();
            }
        }
    } elseif (isset($_POST['bulk_delete_patients'])) {
        // 3. Bulk Delete Selected Patients (Main Table)
        $raw_ids = isset($_POST['patient_ids']) && is_array($_POST['patient_ids']) ? $_POST['patient_ids'] : [];
        $valid_ids = array_values(array_unique(array_filter(array_map('intval', $raw_ids), function ($v) { return $v > 0; })));

        if (empty($valid_ids)) {
            $_SESSION['ace_iii_error'] = 'Please select at least one patient.';
        } else {
            $placeholders = implode(',', array_fill(0, count($valid_ids), '?'));
            $types = str_repeat('i', count($valid_ids));
            $stmt = $conn->prepare(
                "DELETE a FROM ace_iii_assessments a
                 INNER JOIN users u ON u.id = a.patient_id AND u.role_id = 2 AND u.patient_id = " . PATIENT_SCOPE_ID . "
                 WHERE a.patient_id IN ($placeholders)"
            );
            if ($stmt) {
                $stmt->bind_param($types, ...$valid_ids);
                if ($stmt->execute() && $stmt->affected_rows >= 1) {
                    $cnt = $stmt->affected_rows;
                    $_SESSION['ace_iii_saved'] = $cnt . ' ACE-III assessment' . ($cnt === 1 ? '' : 's') . ' deleted successfully.';
                    $_SESSION['ace_iii_records_csrf'] = bin2hex(random_bytes(32));
                } else {
                    $_SESSION['ace_iii_error'] = 'Selected patient records could not be deleted.';
                }
                $stmt->close();
            }
        }
    } elseif (isset($_POST['bulk_delete_sessions'])) {
        // 4. Bulk Delete Selected Sessions (Modal Table)
        $raw_ids = isset($_POST['session_ids']) && is_array($_POST['session_ids']) ? $_POST['session_ids'] : [];
        $valid_ids = array_values(array_unique(array_filter(array_map('intval', $raw_ids), function ($v) { return $v > 0; })));

        if (empty($valid_ids)) {
            $_SESSION['ace_iii_error'] = 'Please select at least one session.';
        } else {
            $placeholders = implode(',', array_fill(0, count($valid_ids), '?'));
            $sql = "DELETE a FROM ace_iii_assessments a
                    INNER JOIN users u ON u.id = a.patient_id AND u.role_id = 2 AND u.patient_id = " . PATIENT_SCOPE_ID . "
                    WHERE a.id IN ($placeholders)";
            $types = str_repeat('i', count($valid_ids));
            $params = $valid_ids;
            $stmt = $conn->prepare($sql);
            if ($stmt) {
                $stmt->bind_param($types, ...$params);
                if ($stmt->execute() && $stmt->affected_rows >= 1) {
                    $cnt = $stmt->affected_rows;
                    $_SESSION['ace_iii_saved'] = $cnt . ' ACE-III assessment' . ($cnt === 1 ? '' : 's') . ' deleted successfully.';
                    $_SESSION['ace_iii_records_csrf'] = bin2hex(random_bytes(32));
                } else {
                    $_SESSION['ace_iii_error'] = 'Selected sessions could not be deleted.';
                }
                $stmt->close();
            }
        }
    }

    header('Location: ace-iii-assessment-records.php');
    exit;
}

/* =========================================================
   MAIN TABLE QUERY (Grouped Summary per Patient)
   ========================================================= */
$completed_count = 0;
$pending_draft_count = 0;
$completed_score_sum = 0;

if (!$ace_iii_schema_ready) {
    $load_error = 'Assessment records are unavailable. Please contact the system administrator.';
} else {
    $query = "SELECT a.id, a.patient_id, a.assessment_date, a.session_number, a.total_score,
                a.attention_score, a.memory_score, a.fluency_score, a.language_score,
                a.visuospatial_score, a.status,
                TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(NULLIF(u.last_name, '.'), ''))) AS patient_name,
                TRIM(CONCAT(COALESCE(c.first_name, ''), ' ', COALESCE(NULLIF(c.last_name, '.'), ''))) AS clinician_name
         FROM ace_iii_assessments a
         INNER JOIN users u ON u.id = a.patient_id AND u.role_id = 2 AND u.patient_id = " . PATIENT_SCOPE_ID . "
         LEFT JOIN users c ON c.id = a.clinician_id";
    if ($current_role === 2) {
        $query .= ' WHERE a.patient_id = ' . $current_user_id;
    }
    $query .= ' ORDER BY a.assessment_date DESC, a.id DESC';

    $result = $conn->query($query);
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $records[] = $row;
            $pid = (int) $row['patient_id'];
            $patient_name = trim((string) $row['patient_name']) ?: 'Unknown patient';
            $st = strtolower(trim((string) ($row['status'] ?? 'Pending')));

            if ($st === 'success') {
                $completed_count++;
                $completed_score_sum += (int) $row['total_score'];
            } else {
                $pending_draft_count++;
            }

            if (!isset($grouped_patients[$pid])) {
                $grouped_patients[$pid] = [
                    'patient_id'      => $pid,
                    'patient_name'    => $patient_name,
                    'latest'          => $row,
                    'session_count'   => 1,
                    'attn_sum'        => (int) $row['attention_score'],
                    'mem_sum'         => (int) $row['memory_score'],
                    'flu_sum'         => (int) $row['fluency_score'],
                    'lang_sum'        => (int) $row['language_score'],
                    'visuo_sum'       => (int) $row['visuospatial_score'],
                    'total_sum'       => (int) $row['total_score'],
                    'has_pending'     => ($st !== 'success' && $st !== 'draft'),
                    'has_draft'       => ($st === 'draft'),
                    'has_success'     => ($st === 'success'),
                ];
            } else {
                $grouped_patients[$pid]['session_count']++;
                $grouped_patients[$pid]['attn_sum']  += (int) $row['attention_score'];
                $grouped_patients[$pid]['mem_sum']   += (int) $row['memory_score'];
                $grouped_patients[$pid]['flu_sum']   += (int) $row['fluency_score'];
                $grouped_patients[$pid]['lang_sum']  += (int) $row['language_score'];
                $grouped_patients[$pid]['visuo_sum'] += (int) $row['visuospatial_score'];
                $grouped_patients[$pid]['total_sum'] += (int) $row['total_score'];
                if ($st === 'success') {
                    $grouped_patients[$pid]['has_success'] = true;
                } elseif ($st === 'draft') {
                    $grouped_patients[$pid]['has_draft'] = true;
                } else {
                    $grouped_patients[$pid]['has_pending'] = true;
                }
            }
        }
    } else {
        error_log('ACE-III records query failed: ' . $conn->error);
        $load_error = 'Assessment records could not be loaded. Please try again later.';
    }
}

$total_count = count($records);
$total_patients = count($grouped_patients);
$avg_completed_score = $completed_count > 0 ? round($completed_score_sum / $completed_count, 1) : 0;

require 'layout/base.php';
?>
<style>
    :root {
        --ar-primary: #0f766e;
        --ar-primary-dark: #115e59;
        --ar-primary-soft: #f0fdfa;
        --ar-primary-border: #99f6e4;
        --ar-border: #e2e8f0;
        --ar-border-soft: #f1f5f9;
        --ar-text: #0f172a;
        --ar-muted: #64748b;
        --ar-shadow: 0 4px 20px -2px rgba(15, 23, 42, 0.06), 0 2px 6px -1px rgba(15, 23, 42, 0.04);
    }

    .ace-records {
        max-width: 1440px;
        margin: 0 auto;
        padding: 20px 16px 40px;
        color: var(--ar-text);
        font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
    }

    /* Top-Right Corner Toast Popup */
    .ace-toast-stack {
        position: fixed;
        top: 20px;
        right: 20px;
        z-index: 9999;
        display: flex;
        flex-direction: column;
        gap: 10px;
        max-width: 380px;
        width: calc(100% - 32px);
    }

    .ace-toast-popup {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        padding: 13px 16px;
        border-radius: 10px;
        font-size: 13.5px;
        font-weight: 600;
        box-shadow: 0 10px 25px -5px rgba(15, 23, 42, 0.18), 0 4px 10px -2px rgba(15, 23, 42, 0.08);
        animation: aceToastIn 0.25s ease forwards;
        transition: opacity 0.25s ease, transform 0.25s ease;
    }

    .ace-toast-popup.is-success { background: #ecfdf5; border: 1px solid #a7f3d0; border-left: 4px solid #0f766e; color: #065f46; }
    .ace-toast-popup.is-error { background: #fef2f2; border: 1px solid #fecaca; border-left: 4px solid #dc2626; color: #991b1b; }
    .ace-toast-popup.is-hiding { opacity: 0; transform: translateX(20px); }
    .ace-toast-close { background: transparent; border: none; color: inherit; font-size: 18px; line-height: 1; cursor: pointer; opacity: 0.7; padding: 0 2px; }
    .ace-toast-close:hover { opacity: 1; }
    @keyframes aceToastIn { from { opacity: 0; transform: translateX(24px); } to { opacity: 1; transform: translateX(0); } }

    /* Header Banner */
    .ace-records-head {
        background: #fff;
        border: 1px solid var(--ar-border);
        border-top: 4px solid var(--ar-primary);
        border-radius: 14px;
        padding: 18px 24px;
        margin-bottom: 18px;
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 18px;
        box-shadow: var(--ar-shadow);
    }

    .ace-head-eyebrow {
        display: inline-flex;
        align-items: center;
        padding: 3px 10px;
        border-radius: 999px;
        background: var(--ar-primary-soft);
        color: var(--ar-primary);
        border: 1px solid var(--ar-primary-border);
        font-size: 10.5px;
        font-weight: 800;
        text-transform: uppercase;
        letter-spacing: 0.07em;
        margin-bottom: 6px;
    }

    .ace-records-head h1 { margin: 0 0 3px; color: var(--ar-text); font-size: 22px; font-weight: 800; letter-spacing: -0.01em; }
    .ace-records-head p { margin: 0; color: var(--ar-muted); font-size: 13px; }

    .ace-new-btn {
        display: inline-flex;
        align-items: center;
        gap: 7px;
        padding: 9px 16px;
        border-radius: 9px;
        background: var(--ar-primary);
        border: 1px solid var(--ar-primary);
        color: #fff;
        font-size: 13px;
        font-weight: 700;
        text-decoration: none;
        white-space: nowrap;
        box-shadow: 0 2px 8px rgba(15, 118, 110, 0.22);
        transition: all 0.16s ease;
    }
    .ace-new-btn:hover { background: var(--ar-primary-dark); border-color: var(--ar-primary-dark); color: #fff; transform: translateY(-1px); }

    /* Summary KPI Cards */
    .ace-kpi-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; margin-bottom: 18px; }
    .ace-kpi-card { background: #fff; border: 1px solid var(--ar-border); border-radius: 12px; padding: 14px 18px; box-shadow: 0 2px 8px rgba(15, 23, 42, 0.03); display: flex; flex-direction: column; gap: 3px; }
    .ace-kpi-label { font-size: 10.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: var(--ar-muted); }
    .ace-kpi-value { font-size: 22px; font-weight: 800; line-height: 1.15; color: var(--ar-text); }
    .ace-kpi-value.is-teal { color: var(--ar-primary); }
    .ace-kpi-value.is-amber { color: #b45309; }

    /* Table Panel */
    .ace-records-panel { overflow: hidden; border: 1px solid var(--ar-border); border-radius: 14px; background: #fff; box-shadow: var(--ar-shadow); }
    .ace-panel-head { background: linear-gradient(to right, #f8fafc, #f1f5f9); border-bottom: 1px solid var(--ar-border); border-left: 4px solid var(--ar-primary); padding: 12px 20px; display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; }
    .ace-panel-head h2 { margin: 0; font-size: 13.5px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em; color: var(--ar-text); }
    .ace-count-pill { background: var(--ar-primary-soft); color: var(--ar-primary); border: 1px solid var(--ar-primary-border); padding: 3px 11px; border-radius: 999px; font-size: 11.5px; font-weight: 700; }

    /* Compact Table */
    .ace-table-wrap { padding: 12px 18px 16px; }
    .ace-records-table { width: 100% !important; border-collapse: separate; border-spacing: 0; }
    .ace-records-table thead th { background: #f8fafc; color: #475569; font-size: 10.5px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em; padding: 9px 10px; border-top: 1px solid var(--ar-border); border-bottom: 1.5px solid var(--ar-border); white-space: nowrap; text-align: left; }
    .ace-records-table tbody td { padding: 8px 10px; border-bottom: 1px solid var(--ar-border-soft); font-size: 12.5px; color: #334155; vertical-align: middle; line-height: 1.25; }
    .ace-records-table tbody tr { transition: background-color 0.15s ease; }
    .ace-records-table tbody tr:hover { background: #f8fafc; }
    .ace-records-table tbody tr:last-child td { border-bottom: 0; }

    /* Patient Identity */
    .patient-identity { display: flex; align-items: center; gap: 9px; }
    .patient-avatar { width: 28px; height: 28px; border-radius: 7px; background: linear-gradient(135deg, #0f766e, #0891b2); color: #fff; font-size: 11px; font-weight: 700; display: grid; place-items: center; flex-shrink: 0; }
    .ace-patient-name { font-weight: 700; color: var(--ar-text); white-space: nowrap; }
    .ace-domain-num { font-weight: 600; color: #475569; text-align: center; }

    /* Total, Interpretation & Status Designs */
    .ace-records-total {
        display: inline-flex;
        align-items: center;
        padding: 4px 10px;
        border-radius: 999px;
        background: var(--ar-primary-soft);
        color: var(--ar-primary);
        border: 1px solid var(--ar-primary-border);
        font-weight: 800;
        font-size: 12px;
        white-space: nowrap;
    }

    .ace-records-interpretation {
        display: inline-block;
        padding: 4px 10px;
        border-radius: 7px;
        font-weight: 700;
        font-size: 11.5px;
        white-space: nowrap;
    }
    .ace-records-interpretation.normal { background: #dcfce7; color: #166534; }
    .ace-records-interpretation.borderline { background: #fef3c7; color: #92400e; }
    .ace-records-interpretation.abnormal { background: #fee2e2; color: #991b1b; }

    .ace-records-status {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 4px 10px;
        border-radius: 999px;
        font-weight: 700;
        font-size: 11.5px;
        white-space: nowrap;
    }
    .ace-records-status::before { content: ""; width: 6px; height: 6px; border-radius: 50%; background: currentColor; }
    .ace-records-status.success { background: #dcfce7; color: #166534; }
    .ace-records-status.pending { background: #fef3c7; color: #92400e; }
    .ace-records-status.draft { background: #e2e8f0; color: #475569; }

    /* Compact Action Buttons */
    .ace-icon-btn { display: inline-flex; align-items: center; justify-content: center; width: 28px; height: 28px; padding: 0; border-radius: 7px; font-size: 12.5px; transition: all 0.15s ease; cursor: pointer; }
    .ace-chart-btn { border: 1px solid #c7d2fe; background: #eef2ff; color: #4338ca; }
    .ace-chart-btn:hover { background: #4338ca; border-color: #4338ca; color: #fff; }
    .ace-delete-btn { border: 1px solid #fecaca; background: #fff; color: #dc2626; }
    .ace-delete-btn:hover { background: #dc2626; border-color: #dc2626; color: #fff; }

    .ace-records-empty { padding: 44px 20px; color: var(--ar-muted); text-align: center; font-size: 13.5px; }

    @media (max-width: 1024px) { .ace-kpi-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    @media (max-width: 768px) {
        .ace-records { padding: 14px 10px 28px; }
        .ace-records-head { flex-direction: column; align-items: flex-start; padding: 16px; }
        .ace-new-btn { width: 100%; justify-content: center; }
        .ace-table-wrap { padding: 10px 12px 14px; }
    }
    @media (max-width: 480px) { .ace-kpi-grid { grid-template-columns: 1fr; } }
</style>

<div class="container-fluid py-2 px-2 px-md-4">
    <div class="ace-records">
        <!-- Top-Right Toast Popup -->
        <?php if ($success_msg !== '' || $error_msg !== ''): ?>
            <div class="ace-toast-stack" id="aceToastStack">
                <?php if ($success_msg !== ''): ?>
                    <div class="ace-toast-popup is-success" role="status">
                        <span><?php echo ace_iii_records_escape($success_msg); ?></span>
                        <button type="button" class="ace-toast-close" aria-label="Close">&times;</button>
                    </div>
                <?php endif; ?>
                <?php if ($error_msg !== ''): ?>
                    <div class="ace-toast-popup is-error" role="alert">
                        <span><?php echo ace_iii_records_escape($error_msg); ?></span>
                        <button type="button" class="ace-toast-close" aria-label="Close">&times;</button>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <!-- Header Banner -->
        <header class="ace-records-head">
            <div>
                <div class="ace-head-eyebrow">Cognitive Assessments</div>
                <h1>ACE-III Assessment Records</h1>
                <p>Saved Addenbrooke's Cognitive Examination scores by patient and examination date.</p>
            </div>
            <a class="ace-new-btn" href="ace-iii-assessments.php">
                <i class="bi bi-plus-lg" aria-hidden="true"></i>
                <span>New Assessment</span>
            </a>
        </header>

        <!-- KPI Summary Row -->
        <?php if ($load_error === '' && !empty($records)): ?>
            <div class="ace-kpi-grid">
                <div class="ace-kpi-card">
                    <span class="ace-kpi-label">Total Assessments</span>
                    <span class="ace-kpi-value"><?php echo (int) $total_count; ?></span>
                </div>
                <div class="ace-kpi-card">
                    <span class="ace-kpi-label">Completed (Success)</span>
                    <span class="ace-kpi-value is-teal"><?php echo (int) $completed_count; ?></span>
                </div>
                <div class="ace-kpi-card">
                    <span class="ace-kpi-label">Pending / Draft</span>
                    <span class="ace-kpi-value is-amber"><?php echo (int) $pending_draft_count; ?></span>
                </div>
                <div class="ace-kpi-card">
                    <span class="ace-kpi-label">Avg. Completed Score</span>
                    <span class="ace-kpi-value is-teal">
                        <?php echo $completed_count > 0 ? ace_iii_records_escape($avg_completed_score . ' / 100') : '—'; ?>
                    </span>
                </div>
            </div>
        <?php endif; ?>

        <!-- Records Table Panel -->
        <section class="ace-records-panel">
            <div class="ace-panel-head">
                <h2>Assessment History</h2>
                <div class="d-flex align-items-center gap-2">
                    <?php if ($can_delete_records): ?>
                        <button type="button" id="mainBulkDeleteBtn" class="btn btn-sm btn-danger d-none">
                            <i class="bi bi-trash me-1"></i> Delete Selected (<span id="mainSelectedCount">0</span>)
                        </button>
                    <?php endif; ?>
                    <span class="ace-count-pill">
                        <?php echo $total_patients; ?> Patient<?php echo $total_patients === 1 ? '' : 's'; ?>
                        &middot;
                        <?php echo $total_count; ?> Session<?php echo $total_count === 1 ? '' : 's'; ?>
                    </span>
                </div>
            </div>

            <?php if ($load_error !== ''): ?>
                <div class="ace-records-empty text-danger" role="alert"><?php echo ace_iii_records_escape($load_error); ?></div>
            <?php elseif (empty($grouped_patients)): ?>
                <div class="ace-records-empty">No ACE-III assessments have been saved yet.</div>
            <?php else: ?>
                <div class="table-responsive ace-table-wrap">
                    <table id="aceRecordsTable" class="ace-records-table custom-datatable">
                        <thead>
                            <tr>
                                <?php if ($can_delete_records): ?>
                                    <th class="no-sort text-center" style="width: 34px;">
                                        <input type="checkbox" class="form-check-input js-main-select-all" aria-label="Select all patients">
                                    </th>
                                <?php endif; ?>
                                <th>Date</th>
                                <th>Patient</th>
                                <th>Sessions</th>
                                <th>Status</th>
                                <th>Clinician</th>
                                <th class="no-sort">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($grouped_patients as $pid => $group):
                                $latest = $group['latest'];
                                $session_count = (int) $group['session_count'];
                                $patient_name = $group['patient_name'];
                                $initials = ace_iii_get_initials($patient_name);

                                if ($group['has_pending']) {
                                    $status_label = 'Pending';
                                    $status_class = 'pending';
                                } elseif ($group['has_draft']) {
                                    $status_label = 'Draft';
                                    $status_class = 'draft';
                                } else {
                                    $status_label = 'Success';
                                    $status_class = 'success';
                                }

                                $can_progress_report = ($status_class === 'success');
                                $clinician_name = trim((string) $latest['clinician_name']) ?: 'Waiting for scorer';
                            ?>
                                <tr>
                                    <?php if ($can_delete_records): ?>
                                        <td class="text-center">
                                            <input type="checkbox" class="form-check-input js-main-row-check" value="<?php echo $pid; ?>" aria-label="Select <?php echo ace_iii_records_escape($patient_name); ?>">
                                        </td>
                                    <?php endif; ?>
                                    <td data-order="<?php echo ace_iii_records_escape($latest['assessment_date']); ?>" style="white-space:nowrap;">
                                        <?php echo ace_iii_records_escape(date('d M Y', strtotime($latest['assessment_date']))); ?>
                                    </td>
                                    <td>
                                        <div class="patient-identity">
                                            <span class="patient-avatar" aria-hidden="true"><?php echo ace_iii_records_escape($initials); ?></span>
                                            <span class="ace-patient-name"><?php echo ace_iii_records_escape($patient_name); ?></span>
                                        </div>
                                    </td>
                                    <td data-order="<?php echo $session_count; ?>">
                                        <button type="button"
                                                class="sessions-modal-btn js-open-sessions"
                                                data-patient-id="<?php echo $pid; ?>"
                                                data-patient-name="<?php echo ace_iii_records_escape($patient_name); ?>"
                                                data-can-progress="<?php echo $can_progress_report ? '1' : '0'; ?>">
                                            <i class="fa-solid fa-layer-group fa-xs" aria-hidden="true"></i>
                                            <span><?php echo $session_count; ?> Session<?php echo $session_count === 1 ? '' : 's'; ?></span>
                                        </button>
                                    </td>
                                    <td>
                                        <span class="ace-records-status <?php echo $status_class; ?>">
                                            <?php echo ace_iii_records_escape($status_label); ?>
                                        </span>
                                    </td>
                                    <td style="white-space:nowrap;">
                                        <?php echo ace_iii_records_escape($clinician_name); ?>
                                    </td>
                                    <td>
                                        <div class="d-flex align-items-center gap-2">
                                            <?php if ($can_progress_report): ?>
                                                <a class="ace-icon-btn ace-chart-btn text-decoration-none"
                                                   href="assessment-session-report.php?type=ace&patient_id=<?php echo $pid; ?>"
                                                   title="Session Progress Report"
                                                   aria-label="Session Progress Report">
                                                    <i class="fa-solid fa-chart-pie"></i>
                                                </a>
                                            <?php endif; ?>

                                            <?php if ($can_delete_records): ?>
                                                <button type="button"
                                                        class="ace-icon-btn ace-delete-btn js-open-delete"
                                                        data-id="<?php echo $pid; ?>"
                                                        data-field="patient_id"
                                                        data-submit="delete_patient_assessments"
                                                        data-msg="Delete all <?php echo $session_count; ?> ACE-III session<?php echo $session_count === 1 ? '' : 's'; ?> for <?php echo ace_iii_records_escape($patient_name); ?>?"
                                                        title="Delete All Sessions"
                                                        aria-label="Delete All Sessions">
                                                    <i class="bi bi-trash" aria-hidden="true"></i>
                                                </button>
                                            <?php endif; ?>

                                            <?php if (!$can_progress_report && !$can_delete_records): ?>
                                                <span class="text-muted small">—</span>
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
    // Top-Right Toast Auto-Hide
    $('.ace-toast-popup').each(function () {
        var $toast = $(this);
        var dismiss = function () {
            $toast.addClass('is-hiding');
            setTimeout(function () { $toast.remove(); }, 260);
        };
        $toast.find('.ace-toast-close').on('click', dismiss);
        setTimeout(dismiss, 4000);
    });
});

// Configure Common AJAX jQuery Sessions Modal for ACE-III
window.SESSIONS_MODAL = {
    type: 'ace',
    title: 'ACE-III',
    ajaxUrl: 'ace-iii-assessment-records.php',
    csrf: <?php echo json_encode($_SESSION['ace_iii_records_csrf']); ?>,
    canDelete: <?php echo $can_delete_records ? 'true' : 'false'; ?>,
    deleteField: 'delete_record_id',
    deleteSubmit: '',
    bulkMainField: 'patient_ids[]',
    bulkMainSubmit: 'bulk_delete_patients',
    bulkSessionField: 'session_ids[]',
    bulkSessionSubmit: 'bulk_delete_sessions',
    reportUrl: 'ace-iii-assessment-score.php?id=',
    editUrl: 'ace-iii-assessments.php?edit_id=',
    columns: [
        { key: 'session',        label: 'Session' },
        { key: 'date',           label: 'Date' },
        { key: 'attn',           label: 'Attn /18' },
        { key: 'mem',            label: 'Mem /26' },
        { key: 'flu',            label: 'Flu /14' },
        { key: 'lang',           label: 'Lang /26' },
        { key: 'visuo',          label: 'Visuo /16' },
        { key: 'total',          label: 'Total /100' },
        { key: 'interpretation', label: 'Interpretation' },
        { key: 'status',         label: 'Status' },
        { key: 'clinician',      label: 'Clinician' }
    ]
};
</script>

<?php
require 'partials/sessions-modal.php';
require 'layout/footer.php';
ob_end_flush();
?>
