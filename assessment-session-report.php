<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/includes/auth-middleware.php';
$current_role = app_require_roles([1, 2, 3]);
$current_user_id = (int) ($_SESSION['user_id'] ?? 0);
require 'config.php';
require_once 'assessment-session.php';
if (file_exists('assessment-demographics.php')) {
    require_once 'assessment-demographics.php';
}

function session_rep_escape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/* =========================================================
   1. DYNAMIC ASSESSMENT CONFIGURATION
   ========================================================= */
$ASSESSMENT_CONFIGS = [
    'panss' => [
        'code'        => 'PANSS',
        'full_title'  => 'PANSS Longitudinal Session Report',
        'subtitle'    => 'Positive, Negative & General Syndrome Trajectory',
        'source'      => 'dedicated',
        'table'       => 'panss_assessments',
        'schema_file' => 'panss-assessment-schema.php',
        'records_url' => 'panss-assessment-records.php',
        'report_url'  => 'panss-assessment-score.php?id=',
        'max_score'   => 210,
        'higher_better' => false,
        'columns'     => ['Positive', 'Negative', 'General', 'Composite'],
    ],
    'ace' => [
        'code'        => 'ACE-III',
        'full_title'  => 'ACE-III Longitudinal Session Report',
        'subtitle'    => "Addenbrooke's Cognitive Examination Trajectory",
        'source'      => 'dedicated',
        'table'       => 'ace_iii_assessments',
        'schema_file' => 'ace-iii-assessment-schema.php',
        'records_url' => 'ace-iii-assessment-records.php',
        'report_url'  => 'ace-iii-assessment-score.php?id=',
        'max_score'   => 100,
        'higher_better' => true,
        'columns'     => ['Attn /18', 'Mem /26', 'Flu /14', 'Lang /26', 'Visuo /16', 'Status'],
    ],
    'bai' => [
        'code'          => 'BAI',
        'full_title'    => 'BAI Longitudinal Session Report',
        'subtitle'      => 'Beck Anxiety Inventory Trajectory',
        'source'        => 'responses',
        'assessment_id' => 2,
        'table'         => 'assessment_responses',
        'schema_file'   => '',
        'records_url'   => 'bai-assessment-records.php',
        'report_url'    => 'bai-assessment-score.php?id=',
        'max_score'     => 63,
        'higher_better' => false,
        'columns'       => ['Severity'],
    ],
    'bdi' => [
        'code'          => 'BDI',
        'full_title'    => 'BDI Longitudinal Session Report',
        'subtitle'      => 'Beck Depression Inventory Trajectory',
        'source'        => 'responses',
        'assessment_id' => 1,
        'table'         => 'assessment_responses',
        'schema_file'   => '',
        'records_url'   => 'bdi-assessment-records.php',
        'report_url'    => 'bdi-assessment-score.php?id=',
        'max_score'     => 63,
        'higher_better' => false,
        'columns'       => ['Severity'],
    ],
    'bprs' => [
        'code'        => 'BPRS',
        'full_title'  => 'BPRS Longitudinal Session Report',
        'subtitle'    => 'Brief Psychiatric Rating Scale Trajectory',
        'source'      => 'dedicated',
        'table'       => 'bprs_assessments',
        'schema_file' => 'bprs-assessment-schema.php',
        'records_url' => 'bprs-assessment-records.php',
        'report_url'  => 'bprs-assessment-score.php?id=',
        'max_score'   => 126,
        'higher_better' => false,
        'columns'     => ['Severity'],
    ],
    'ymrs' => [
        'code'        => 'YMRS',
        'full_title'  => 'YMRS Longitudinal Session Report',
        'subtitle'    => 'Young Mania Rating Scale Trajectory',
        'source'      => 'dedicated',
        'table'       => 'ymrs_assessments',
        'schema_file' => 'ymrs-assessment-schema.php',
        'records_url' => 'ymrs-assessment-records.php',
        'report_url'  => 'ymrs-assessment-score.php?id=',
        'max_score'   => 60,
        'higher_better' => false,
        'columns'     => ['Severity'],
    ],
];

$raw_type = strtolower(trim((string) ($_GET['type'] ?? 'panss')));
if ($raw_type === 'ace-iii' || $raw_type === 'ace_iii') {
    $raw_type = 'ace';
}

$cfg = $ASSESSMENT_CONFIGS[$raw_type] ?? null;
$patient_id = filter_var($_GET['patient_id'] ?? null, FILTER_VALIDATE_INT);

if ($current_role === 2) {
    $patient_id = (int) ($_SESSION['user_id'] ?? 0);
}

$page_title = ($cfg ? $cfg['code'] . ' Session Report' : 'Session Report') . ' - Vimhans Academic';
$sessions = [];
$load_error = '';

if (!$cfg) {
    http_response_code(400);
    $load_error = 'Invalid assessment type specified.';
} elseif ($patient_id === false || $patient_id < 1) {
    http_response_code(400);
    $load_error = 'Invalid patient reference.';
} else {
    if (!empty($cfg['schema_file']) && file_exists($cfg['schema_file'])) {
        require_once $cfg['schema_file'];
    }
    $table = $cfg['table'];
    assessment_session_ensure_schema($conn, $table);

    if (($cfg['source'] ?? 'dedicated') === 'responses') {
        $target_assessment_id = (int) $cfg['assessment_id'];
        $assignment_filter = '';
        $stmt = $conn->prepare(
            "SELECT ar.*,
                    COALESCE(NULLIF(ar.assessment_date, '0000-00-00'), DATE(aa.assigned_date)) AS assessment_date,
                    TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(NULLIF(u.last_name, '.'), ''))) AS patient_name,
                    '' AS clinician_name
             FROM assessment_responses ar
             INNER JOIN assigned_assessments aa ON aa.id = ar.assignment_id AND aa.assessment_id = ?{$assignment_filter}
             INNER JOIN users u ON u.id = ar.patient_id
                 AND u.role_id = 2
                 AND u.patient_id = " . PATIENT_SCOPE_ID . "
             WHERE ar.patient_id = ?
             ORDER BY COALESCE(NULLIF(ar.session_number, 0), 999999) ASC, ar.id ASC"
        );
        if ($stmt) {
            $stmt->bind_param('ii', $target_assessment_id, $patient_id);
        }
    } else {
        $clinician_filter = '';
        $stmt = $conn->prepare(
            "SELECT p.*,
                    TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(NULLIF(u.last_name, '.'), ''))) AS patient_name,
                    TRIM(CONCAT(COALESCE(c.first_name, ''), ' ', COALESCE(NULLIF(c.last_name, '.'), ''))) AS clinician_name
             FROM {$table} p
             INNER JOIN users u ON u.id = p.patient_id
                 AND u.role_id = 2
                 AND u.patient_id = " . PATIENT_SCOPE_ID . "
             LEFT JOIN users c ON c.id = p.clinician_id
             WHERE p.patient_id = ?{$clinician_filter}
             ORDER BY COALESCE(NULLIF(p.session_number, 0), 999999) ASC, p.assessment_date ASC, p.id ASC"
        );
        if ($stmt) {
            $stmt->bind_param('i', $patient_id);
        }
    }

    if (!$stmt) {
        error_log("Dynamic session report prepare failed ({$table}): " . $conn->error);
        http_response_code(500);
        $load_error = 'The session report could not be loaded. Please try again later.';
    } else {
        if (!$stmt->execute()) {
            error_log("Dynamic session report query failed ({$table}): " . $stmt->error);
            http_response_code(500);
            $load_error = 'The session report could not be loaded. Please try again later.';
        } else {
            $result = $stmt->get_result();
            while ($row = $result->fetch_assoc()) {
                $sessions[] = $row;
            }
            if (empty($sessions)) {
                http_response_code(404);
                $load_error = 'No ' . $cfg['code'] . ' sessions were found for this patient.';
            }
        }
        $stmt->close();
    }
}

/* =========================================================
   2. SEVERITY / INTERPRETATION HELPER
   ========================================================= */
function session_rep_interpretation($type, $total)
{
    if ($type === 'ace') {
        if ($total >= 88) return ['Normal', 'sr-pill-pos'];
        if ($total >= 83) return ['Borderline / MCI', 'sr-pill-info'];
        return ['Abnormal', 'sr-pill-neg'];
    }
    if ($type === 'bai') {
        if ($total <= 21) return ['Low Anxiety', 'sr-pill-pos'];
        if ($total <= 35) return ['Moderate Anxiety', 'sr-pill-warn'];
        return ['Concerning Anxiety', 'sr-pill-neg'];
    }
    if ($type === 'bdi') {
        if ($total <= 10) return ['Normal', 'sr-pill-pos'];
        if ($total <= 16) return ['Mild', 'sr-pill-pos'];
        if ($total <= 20) return ['Borderline', 'sr-pill-info'];
        if ($total <= 30) return ['Moderate', 'sr-pill-warn'];
        if ($total <= 40) return ['Severe', 'sr-pill-neg'];
        return ['Extremely Severe', 'sr-pill-neg'];
    }
    if ($type === 'bprs') {
        if ($total <= 31) return ['Mildly Ill', 'sr-pill-pos'];
        if ($total <= 41) return ['Moderately Ill', 'sr-pill-info'];
        if ($total <= 53) return ['Markedly Ill', 'sr-pill-warn'];
        return ['Severely Ill', 'sr-pill-neg'];
    }
    if ($type === 'ymrs') {
        if ($total <= 12) return ['Remission', 'sr-pill-pos'];
        if ($total <= 19) return ['Minimal / Mild', 'sr-pill-info'];
        if ($total <= 25) return ['Moderate', 'sr-pill-warn'];
        return ['Severe', 'sr-pill-neg'];
    }
    return ['—', 'sr-pill-neutral'];
}

/* =========================================================
   3. PREPARE VIEW DATA & TRAJECTORY METRICS
   ========================================================= */
$patient_name = '';
$latest_clinician = '';
$demographics_list = [];
$total_sessions = count($sessions);
$session_rows = [];
$chart_payload = [];
$sum_total_scores = 0;
$first_total = 0;
$first_date_str = '—';
$latest_total = 0;
$latest_date_str = '—';
$min_record = ['score' => null, 'label' => '—', 'date' => '—'];
$max_record = ['score' => null, 'label' => '—', 'date' => '—'];
$date_range_text = '—';
$max_score = $cfg ? (int) $cfg['max_score'] : 100;
$higher_better = $cfg ? (bool) ($cfg['higher_better'] ?? false) : false;

if (!empty($sessions) && $cfg) {
    $first_session = $sessions[0];
    $latest_session = $sessions[$total_sessions - 1];

    $patient_name = trim((string) ($latest_session['patient_name'] ?? '')) ?: 'Unknown patient';
    $latest_clinician = trim((string) ($latest_session['clinician_name'] ?? '')) ?: 'Clinical Evaluator';

    $first_date_str = !empty($first_session['assessment_date']) ? date('d M Y', strtotime($first_session['assessment_date'])) : '—';
    $latest_date_str = !empty($latest_session['assessment_date']) ? date('d M Y', strtotime($latest_session['assessment_date'])) : '—';
    $date_range_text = $total_sessions === 1 ? $latest_date_str : ($first_date_str . ' – ' . $latest_date_str);

    // Demographics from latest session
    $decoded_demo = json_decode((string) ($latest_session['demographic_data'] ?? ''), true);
    $normalized_demo = (function_exists('assessment_demographics_normalize') && is_array($decoded_demo))
        ? assessment_demographics_normalize($decoded_demo)
        : (is_array($decoded_demo) ? $decoded_demo : []);

    $get_demo = static function (array $keys) use ($normalized_demo): string {
        foreach ($keys as $k) {
            if (!isset($normalized_demo[$k])) continue;
            $v = $normalized_demo[$k];
            $str = is_array($v) ? implode(', ', array_filter($v)) : trim((string) $v);
            if ($str !== '') return $str;
        }
        return '—';
    };

    $age_val = $get_demo(['age']);
    $gender_val = $get_demo(['gender', 'sex']);
    $age_gender_combined = $get_demo(['age_gender', 'age_/_gender']);
    if ($age_gender_combined === '—') {
        $parts = array_filter([$age_val !== '—' ? $age_val : '', $gender_val !== '—' ? $gender_val : '']);
        $age_gender_combined = !empty($parts) ? implode(' / ', $parts) : '—';
    }

    $demographics_list = [
        'Client Name'       => $patient_name,
        'UHID'              => $get_demo(['uhid']),
        'Age / Gender'      => $age_gender_combined,
        'Contact No'        => $get_demo(['contact_no', 'contact_number', 'phone']),
        'Assessment Period' => $date_range_text,
        'Consultant'        => $get_demo(['consultant']),
        'Caregiver'         => $get_demo(['caregiver_name']),
        'Evaluator'         => $latest_clinician,
    ];

    $prev_score = null;

    foreach ($sessions as $idx => $s) {
        $sess_num = (int) ($s['session_number'] ?? 0) > 0 ? (int) $s['session_number'] : ($idx + 1);
        $short_label = 'S' . $sess_num;
        $label = 'Session #' . $sess_num;
        $date_disp = !empty($s['assessment_date']) ? date('d M Y', strtotime($s['assessment_date'])) : '—';

        $extra_cells = [];
        $sub_meta = '';
        $can_view_report = true;

        if ($raw_type === 'panss') {
            $p = max(0, (int) ($s['positive_score'] ?? 0));
            $n = max(0, (int) ($s['negative_score'] ?? 0));
            $g = max(0, (int) ($s['general_score'] ?? 0));
            $comp = (int) ($s['composite_score'] ?? 0);
            $total_score = $p + $n + $g;
            $comp_cls = $comp > 0 ? 'sr-pill-pos' : ($comp < 0 ? 'sr-pill-neg' : 'sr-pill-neutral');

            $extra_cells = [
                '<span class="sr-pill sr-pill-p">' . $p . ' / 49</span>',
                '<span class="sr-pill sr-pill-info">' . $n . ' / 49</span>',
                '<span class="sr-pill sr-pill-g">' . $g . ' / 112</span>',
                '<span class="sr-pill ' . $comp_cls . '">' . ($comp > 0 ? '+' : '') . $comp . '</span>',
            ];
            $sub_meta = "P: {$p} | N: {$n} | G: {$g} | Comp: " . ($comp > 0 ? '+' : '') . $comp;
        } elseif ($raw_type === 'ace') {
            $total_score = max(0, (int) ($s['total_score'] ?? 0));
            $attn = (int) ($s['attention_score'] ?? 0);
            $mem  = (int) ($s['memory_score'] ?? 0);
            $flu  = (int) ($s['fluency_score'] ?? 0);
            $lang = (int) ($s['language_score'] ?? 0);
            $vis  = (int) ($s['visuospatial_score'] ?? 0);
            $st   = strtolower(trim((string) ($s['status'] ?? 'Pending')));
            $can_view_report = ($st === 'success');
            $st_cls = $st === 'success' ? 'sr-pill-pos' : ($st === 'draft' ? 'sr-pill-neutral' : 'sr-pill-warn');

            $extra_cells = [
                '<span class="sr-pill sr-pill-p">' . $attn . '</span>',
                '<span class="sr-pill sr-pill-info">' . $mem . '</span>',
                '<span class="sr-pill sr-pill-g">' . $flu . '</span>',
                '<span class="sr-pill sr-pill-p">' . $lang . '</span>',
                '<span class="sr-pill sr-pill-info">' . $vis . '</span>',
                '<span class="sr-pill ' . $st_cls . '">' . ucfirst($st) . '</span>',
            ];
            $sub_meta = "Attn: {$attn} | Mem: {$mem} | Flu: {$flu} | Lang: {$lang} | Visuo: {$vis}";
        } else {
            $total_score = max(0, (int) ($s['total_score'] ?? 0));
            list($interp_label, $interp_cls) = session_rep_interpretation($raw_type, $total_score);
            if (!empty($s['status_text'])) {
                $interp_label = trim((string) $s['status_text']);
            }
            $extra_cells = [
                '<span class="sr-pill ' . $interp_cls . '">' . session_rep_escape($interp_label) . '</span>',
            ];
            $sub_meta = $interp_label;
        }

        $delta_prev = ($prev_score !== null) ? ($total_score - $prev_score) : null;
        $prev_score = $total_score;

        $sum_total_scores += $total_score;
        if ($idx === 0) $first_total = $total_score;
        if ($idx === $total_sessions - 1) $latest_total = $total_score;

        if ($min_record['score'] === null || $total_score < $min_record['score']) {
            $min_record = ['score' => $total_score, 'label' => $label, 'date' => $date_disp];
        }
        if ($max_record['score'] === null || $total_score > $max_record['score']) {
            $max_record = ['score' => $total_score, 'label' => $label, 'date' => $date_disp];
        }

        $chart_payload[] = [
            'short' => $short_label,
            'label' => $label,
            'date'  => $date_disp,
            'score' => $total_score,
            'meta'  => $sub_meta,
        ];

        $session_rows[] = [
            'id'              => (int) $s['id'],
            'session_num'     => $sess_num,
            'label'           => $label,
            'date'            => $date_disp,
            'total'           => $total_score,
            'delta_prev'      => $delta_prev,
            'clinician'       => trim((string) ($s['clinician_name'] ?? '')) ?: '—',
            'extra_cells'     => $extra_cells,
            'can_view_report' => $can_view_report,
        ];
    }
}

$avg_total = $total_sessions > 0 ? round($sum_total_scores / $total_sessions, 1) : 0;
$overall_delta = $latest_total - $first_total;
$is_improved = $higher_better ? ($overall_delta > 0) : ($overall_delta < 0);
$is_worsened = $higher_better ? ($overall_delta < 0) : ($overall_delta > 0);

require 'layout/base.php';
?>

<style>
    :root {
        --sr-primary: #0f766e;
        --sr-primary-dark: #115e59;
        --sr-primary-soft: #f0fdfa;
        --sr-border: #e2e8f0;
        --sr-border-soft: #f1f5f9;
        --sr-text: #0f172a;
        --sr-muted: #64748b;
        --sr-shadow: 0 4px 20px -2px rgba(15, 23, 42, 0.06), 0 2px 6px -1px rgba(15, 23, 42, 0.04);
    }

    .sr-page { max-width: 1200px; margin: 0 auto; padding: 20px 16px 48px; color: var(--sr-text); font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }

    /* Top Bar */
    .sr-topbar { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 16px; }
    .sr-btn { display: inline-flex; align-items: center; gap: 7px; padding: 8px 15px; border-radius: 9px; font-size: 13px; font-weight: 700; text-decoration: none; cursor: pointer; transition: all 0.16s ease; }
    .sr-btn-back { border: 1px solid #cbd5e1; background: #fff; color: #334155; }
    .sr-btn-back:hover { background: #f8fafc; color: var(--sr-text); border-color: #94a3b8; }
    .sr-btn-print { border: 1px solid var(--sr-primary); background: var(--sr-primary); color: #fff; box-shadow: 0 2px 8px rgba(15, 118, 110, 0.22); }
    .sr-btn-print:hover { background: var(--sr-primary-dark); color: #fff; transform: translateY(-1px); }

    /* Compact Executive Header */
    .sr-hero { position: relative; overflow: hidden; padding: 22px 24px; border-radius: 14px; background: linear-gradient(135deg, #0f3f3c 0%, #0f766e 55%, #0891b2 100%); color: #fff; box-shadow: 0 12px 28px -8px rgba(15, 118, 110, 0.30); }
    .sr-hero-top { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; flex-wrap: wrap; }
    .sr-eyebrow { display: inline-flex; padding: 3px 10px; border-radius: 999px; background: rgba(255, 255, 255, 0.15); color: #ccfbf1; font-size: 10.5px; font-weight: 800; letter-spacing: 0.08em; text-transform: uppercase; margin-bottom: 6px; }
    .sr-hero h1 { margin: 0; font-size: clamp(21px, 3vw, 27px); font-weight: 800; letter-spacing: -0.02em; }
    .sr-subtitle { margin: 4px 0 0; color: #ccfbf1; font-size: 13px; }
    .sr-hero-pill { display: inline-flex; align-items: center; gap: 7px; padding: 6px 14px; border-radius: 999px; background: rgba(255, 255, 255, 0.18); border: 1px solid rgba(255, 255, 255, 0.28); color: #fff; font-size: 12.5px; font-weight: 800; white-space: nowrap; }

    /* 4-Column Compact Demographics */
    .sr-demo-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 8px 10px; margin-top: 16px; padding-top: 14px; border-top: 1px solid rgba(255, 255, 255, 0.18); }
    .sr-demo-item { background: rgba(255, 255, 255, 0.10); border: 1px solid rgba(255, 255, 255, 0.14); border-radius: 8px; padding: 7px 11px; }
    .sr-demo-item span { display: block; font-size: 9.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: #ccfbf1; opacity: 0.9; }
    .sr-demo-item strong { display: block; margin-top: 2px; font-size: 12.5px; font-weight: 700; color: #fff; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

    /* 4-Column Clinical Milestones Strip */
    .sr-kpi-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; margin-top: 16px; }
    .sr-kpi { background: #fff; border: 1px solid var(--sr-border); border-radius: 12px; padding: 14px 16px; box-shadow: 0 2px 8px rgba(15, 23, 42, 0.03); border-top: 3px solid var(--kpi-accent, var(--sr-primary)); }
    .sr-kpi-label { display: block; font-size: 10.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: var(--sr-muted); }
    .sr-kpi-val { display: flex; align-items: baseline; gap: 5px; margin-top: 5px; flex-wrap: wrap; }
    .sr-kpi-val strong { font-size: 24px; font-weight: 800; line-height: 1; color: var(--sr-text); }
    .sr-kpi-val span { font-size: 12.5px; font-weight: 700; color: #94a3b8; }
    .sr-kpi-sub { display: block; margin-top: 5px; font-size: 11px; color: var(--sr-muted); }

    /* Delta Badges */
    .sr-delta { display: inline-flex; align-items: center; gap: 3px; padding: 2px 7px; border-radius: 999px; font-size: 10.5px; font-weight: 700; }
    .sr-delta-good { background: #dcfce7; color: #166534; }
    .sr-delta-bad { background: #fee2e2; color: #991b1b; }
    .sr-delta-flat { background: #f1f5f9; color: #475569; }

    /* Standard Section Card */
    .sr-card { background: #fff; border: 1px solid var(--sr-border); border-radius: 14px; box-shadow: var(--sr-shadow); overflow: hidden; margin-top: 18px; }
    .sr-card-head { background: linear-gradient(to right, #f8fafc, #f1f5f9); border-bottom: 1px solid var(--sr-border); border-left: 4px solid var(--sr-primary); padding: 11px 18px; display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; }
    .sr-card-head h2 { margin: 0; font-size: 13px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em; color: var(--sr-text); }
    .sr-card-body { padding: 18px 20px; }

    /* Chart Controls */
    .sr-chart-controls { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
    .sr-btn-group { display: inline-flex; background: #e2e8f0; padding: 2px; border-radius: 8px; }
    .sr-toggle-btn { border: 0; background: transparent; color: #475569; font-size: 11.5px; font-weight: 700; padding: 4px 10px; border-radius: 6px; cursor: pointer; transition: all 0.15s ease; }
    .sr-toggle-btn.is-active { background: #fff; color: var(--sr-primary); box-shadow: 0 1px 3px rgba(15, 23, 42, 0.12); }

    /* Full-Width Scalable Trend Chart */
    .sr-chart-wrap { position: relative; width: 100%; height: 300px; }
    .sr-chart-legend { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin-top: 12px; padding-top: 10px; border-top: 1px solid var(--sr-border-soft); font-size: 12px; color: var(--sr-muted); }
    .sr-legend-items { display: flex; align-items: center; gap: 16px; flex-wrap: wrap; }
    .sr-legend-dot { display: inline-block; width: 10px; height: 10px; border-radius: 50%; margin-right: 5px; }
    .sr-legend-dash { display: inline-block; width: 16px; height: 0; border-top: 2px dashed #f59e0b; vertical-align: middle; margin-right: 5px; }

    /* Detailed Table */
    .sr-table { width: 100%; border-collapse: separate; border-spacing: 0; }
    .sr-table thead th { background: #f8fafc; color: #475569; font-size: 10.5px; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase; padding: 10px 12px; border-bottom: 1.5px solid var(--sr-border); white-space: nowrap; }
    .sr-table tbody td { padding: 10px 12px; border-bottom: 1px solid var(--sr-border-soft); font-size: 12.5px; color: #334155; vertical-align: middle; }
    .sr-table tbody tr:last-child td { border-bottom: 0; }
    .sr-table tbody tr:hover { background: #f8fafc; }

    /* Score Pills */
    .sr-pill { display: inline-flex; align-items: center; justify-content: center; padding: 3px 8px; border-radius: 6px; font-size: 11.5px; font-weight: 600; white-space: nowrap; }
    .sr-pill-p { background: #eef2ff; color: #4338ca; border: 1px solid #e0e7ff; }
    .sr-pill-info { background: #e0f2fe; color: #0369a1; border: 1px solid #bae6fd; }
    .sr-pill-g { background: #f0fdfa; color: #0f766e; border: 1px solid #ccfbf1; }
    .sr-pill-total { background: #0f766e; color: #fff; font-weight: 700; }
    .sr-pill-pos { background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; }
    .sr-pill-warn { background: #fef3c7; color: #92400e; border: 1px solid #fde68a; }
    .sr-pill-neg { background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; }
    .sr-pill-neutral { background: #f1f5f9; color: #334155; border: 1px solid #e2e8f0; }

    .sr-view-link { display: inline-flex; align-items: center; gap: 5px; padding: 4px 10px; border-radius: 7px; border: 1px solid #99f6e4; background: #f0fdfa; color: #0f766e; font-size: 11.5px; font-weight: 600; text-decoration: none; white-space: nowrap; }
    .sr-view-link:hover { background: #0f766e; color: #fff; }

    /* Signature Footer */
    .sr-sign-footer { display: flex; justify-content: space-between; align-items: flex-end; gap: 40px; margin-top: 28px; padding: 18px 8px 6px; border-top: 1px solid #e2e8f0; break-inside: avoid; page-break-inside: avoid; }
    .sr-sign-block { width: 230px; text-align: center; }
    .sr-sign-line { border-top: 1px solid #334155; margin-top: 40px; padding-top: 7px; }
    .sr-sign-title { font-size: 12.5px; font-weight: 700; color: #0f172a; }
    .sr-sign-sub { font-size: 11px; color: #64748b; margin-top: 2px; }

    .sr-empty { margin: 28px auto; max-width: 640px; padding: 32px; border: 1px solid #fecaca; border-radius: 14px; background: #fef2f2; color: #991b1b; text-align: center; }

    @media (max-width: 992px) {
        .sr-demo-grid, .sr-kpi-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    }
    @media (max-width: 600px) {
        .sr-page { padding: 14px 10px 30px; }
        .sr-demo-grid, .sr-kpi-grid { grid-template-columns: 1fr; }
        .sr-chart-wrap { height: 240px; }
        .sr-sign-footer { flex-direction: column; align-items: stretch; gap: 24px; }
        .sr-sign-block { width: 100%; }
    }

    @page { size: A4 portrait; margin: 0; }
    @media print {
        html, body { -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; background: #fff !important; margin: 0 !important; padding: 0 !important; }
        .sr-topbar, .sr-chart-controls, .admin-sidebar, .admin-navbar, .sidebar-backdrop, .no-print { display: none !important; }
        .sr-page { max-width: 100% !important; padding: 8mm 10mm !important; margin: 0 !important; }
        .sr-hero, .sr-kpi, .sr-card { box-shadow: none !important; }
        .sr-demo-grid, .sr-kpi-grid { grid-template-columns: repeat(4, minmax(0, 1fr)) !important; gap: 8px !important; }
        .sr-chart-wrap { height: 230px !important; }
    }
</style>

<div class="sr-page">
    <div class="sr-topbar">
        <a class="sr-btn sr-btn-back" href="<?php echo session_rep_escape($cfg ? $cfg['records_url'] : 'javascript:history.back()'); ?>">
            <i class="bi bi-arrow-left" aria-hidden="true"></i> Back to Records
        </a>
        <?php if (!empty($sessions)): ?>
            <button class="sr-btn sr-btn-print" type="button" onclick="window.print()">
                <i class="bi bi-printer" aria-hidden="true"></i> Print Report
            </button>
        <?php endif; ?>
    </div>

    <?php if (empty($sessions)): ?>
        <section class="sr-empty" role="alert">
            <h1 style="font-size:20px;margin:0 0 8px;">Session Report Unavailable</h1>
            <p class="mb-0"><?php echo session_rep_escape($load_error); ?></p>
        </section>
    <?php else: ?>
        <!-- COMPACT EXECUTIVE HERO -->
        <header class="sr-hero">
            <div class="sr-hero-top">
                <div>
                    <div class="sr-eyebrow">Longitudinal Clinical Report &middot; <?php echo session_rep_escape($cfg['code']); ?></div>
                    <h1><?php echo session_rep_escape($cfg['full_title']); ?></h1>
                    <p class="sr-subtitle"><?php echo session_rep_escape($cfg['subtitle']); ?></p>
                </div>
                <div>
                    <span class="sr-hero-pill">
                        <i class="bi bi-layers" aria-hidden="true"></i>
                        <?php echo $total_sessions; ?> Session<?php echo $total_sessions === 1 ? '' : 's'; ?>
                    </span>
                </div>
            </div>

            <div class="sr-demo-grid">
                <?php foreach ($demographics_list as $demo_label => $demo_value): ?>
                    <div class="sr-demo-item">
                        <span><?php echo session_rep_escape($demo_label); ?></span>
                        <strong title="<?php echo session_rep_escape($demo_value); ?>"><?php echo session_rep_escape($demo_value); ?></strong>
                    </div>
                <?php endforeach; ?>
            </div>
        </header>

        <!-- 4-COLUMN CLINICAL MILESTONES STRIP -->
        <div class="sr-kpi-grid">
            <div class="sr-kpi" style="--kpi-accent: #0f766e;">
                <span class="sr-kpi-label">Latest Score</span>
                <div class="sr-kpi-val">
                    <strong><?php echo $latest_total; ?></strong>
                    <span>/ <?php echo $max_score; ?></span>
                    <?php if ($total_sessions > 1):
                        $delta_cls = $is_improved ? 'sr-delta-good' : ($is_worsened ? 'sr-delta-bad' : 'sr-delta-flat');
                        $delta_txt = ($overall_delta > 0 ? '+' : '') . $overall_delta . ' vs Baseline';
                    ?>
                        <span class="sr-delta <?php echo $delta_cls; ?>"><?php echo $delta_txt; ?></span>
                    <?php endif; ?>
                </div>
                <span class="sr-kpi-sub">Recorded on <?php echo session_rep_escape($latest_date_str); ?></span>
            </div>

            <div class="sr-kpi" style="--kpi-accent: #4f46e5;">
                <span class="sr-kpi-label">Mean Score (All)</span>
                <div class="sr-kpi-val">
                    <strong><?php echo $avg_total; ?></strong>
                    <span>/ <?php echo $max_score; ?></span>
                </div>
                <span class="sr-kpi-sub">Average across <?php echo $total_sessions; ?> session<?php echo $total_sessions === 1 ? '' : 's'; ?></span>
            </div>

            <div class="sr-kpi" style="--kpi-accent: #10b981;">
                <span class="sr-kpi-label">Lowest Recorded</span>
                <div class="sr-kpi-val">
                    <strong><?php echo (int) $min_record['score']; ?></strong>
                    <span>/ <?php echo $max_score; ?></span>
                </div>
                <span class="sr-kpi-sub"><?php echo session_rep_escape($min_record['label'] . ' · ' . $min_record['date']); ?></span>
            </div>

            <div class="sr-kpi" style="--kpi-accent: #f59e0b;">
                <span class="sr-kpi-label">Peak Recorded</span>
                <div class="sr-kpi-val">
                    <strong><?php echo (int) $max_record['score']; ?></strong>
                    <span>/ <?php echo $max_score; ?></span>
                </div>
                <span class="sr-kpi-sub"><?php echo session_rep_escape($max_record['label'] . ' · ' . $max_record['date']); ?></span>
            </div>
        </div>

        <!-- FULL-WIDTH SCALABLE LONGITUDINAL TREND CHART -->
        <section class="sr-card" aria-labelledby="trendChartTitle">
            <div class="sr-card-head">
                <h2 id="trendChartTitle">Score Progression Over Sessions</h2>
                <div class="sr-chart-controls">
                    <?php if ($total_sessions > 5): ?>
                        <div class="sr-btn-group" role="group" aria-label="Session range filter">
                            <button type="button" class="sr-toggle-btn js-range-btn" data-range="5">Last 5</button>
                            <?php if ($total_sessions > 10): ?>
                                <button type="button" class="sr-toggle-btn js-range-btn" data-range="10">Last 10</button>
                            <?php endif; ?>
                            <button type="button" class="sr-toggle-btn js-range-btn is-active" data-range="all">All (<?php echo $total_sessions; ?>)</button>
                        </div>
                    <?php endif; ?>
                    <div class="sr-btn-group" role="group" aria-label="Chart view toggle">
                        <button type="button" class="sr-toggle-btn js-type-btn is-active" data-type="line">Trend Line</button>
                        <button type="button" class="sr-toggle-btn js-type-btn" data-type="bar">Bar View</button>
                    </div>
                </div>
            </div>
            <div class="sr-card-body">
                <div class="sr-chart-wrap">
                    <canvas id="longitudinalTrendChart" role="img" aria-label="Longitudinal session score progression chart"></canvas>
                </div>
                <div class="sr-chart-legend">
                    <div class="sr-legend-items">
                        <span><span class="sr-legend-dot" style="background:#0f766e;"></span>Session Score (Out of <?php echo $max_score; ?>)</span>
                        <span><span class="sr-legend-dash"></span>Patient Mean (<?php echo $avg_total; ?>)</span>
                    </div>
                    <span>Hover any point for date &amp; breakdown</span>
                </div>
            </div>
        </section>

        <!-- DETAILED SESSION BREAKDOWN TABLE -->
        <section class="sr-card">
            <div class="sr-card-head">
                <h2>Detailed Session Breakdown</h2>
                <span class="sr-pill sr-pill-g"><?php echo $total_sessions; ?> Session<?php echo $total_sessions === 1 ? '' : 's'; ?></span>
            </div>
            <div class="table-responsive">
                <table class="sr-table">
                    <thead>
                        <tr>
                            <th>Session</th>
                            <th>Date</th>
                            <?php foreach ($cfg['columns'] as $col_label): ?>
                                <th><?php echo session_rep_escape($col_label); ?></th>
                            <?php endforeach; ?>
                            <th>Total</th>
                            <th>Change</th>
                            <?php if (($cfg['source'] ?? 'dedicated') !== 'responses'): ?>
                                <th>Clinician</th>
                            <?php endif; ?>
                            <th class="no-print">Report</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($session_rows as $srow):
                            $dp = $srow['delta_prev'];
                            if ($dp === null) {
                                $dp_html = '<span class="sr-delta sr-delta-flat">Baseline</span>';
                            } elseif ($dp === 0) {
                                $dp_html = '<span class="sr-delta sr-delta-flat">0</span>';
                            } else {
                                $dp_good = $higher_better ? ($dp > 0) : ($dp < 0);
                                $dp_cls = $dp_good ? 'sr-delta-good' : 'sr-delta-bad';
                                $dp_html = '<span class="sr-delta ' . $dp_cls . '">' . ($dp > 0 ? '+' : '') . $dp . '</span>';
                            }
                        ?>
                            <tr>
                                <td><strong><?php echo session_rep_escape($srow['label']); ?></strong></td>
                                <td style="white-space:nowrap;"><?php echo session_rep_escape($srow['date']); ?></td>
                                <?php foreach ($srow['extra_cells'] as $cell_html): ?>
                                    <td><?php echo $cell_html; ?></td>
                                <?php endforeach; ?>
                                <td><span class="sr-pill sr-pill-total"><?php echo $srow['total']; ?> / <?php echo $max_score; ?></span></td>
                                <td><?php echo $dp_html; ?></td>
                                <?php if (($cfg['source'] ?? 'dedicated') !== 'responses'): ?>
                                    <td><?php echo session_rep_escape($srow['clinician']); ?></td>
                                <?php endif; ?>
                                <td class="no-print">
                                    <?php if ($srow['can_view_report']): ?>
                                        <a class="sr-view-link" href="<?php echo session_rep_escape($cfg['report_url'] . $srow['id']); ?>">
                                            <i class="fa-solid fa-file-waveform"></i> View
                                        </a>
                                    <?php else: ?>
                                        <span class="text-muted small">—</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <!-- SIGNATURE FOOTER -->
        <div class="sr-sign-footer">
            <div class="sr-sign-block">
                <div class="sr-sign-line">
                    <div class="sr-sign-title"><?php echo session_rep_escape($latest_clinician); ?></div>
                    <div class="sr-sign-sub">Evaluating Clinician</div>
                </div>
            </div>
            <div class="sr-sign-block">
                <div class="sr-sign-line">
                    <div class="sr-sign-title">Authorized Signatory</div>
                    <div class="sr-sign-sub">Clinical Supervisor / Stamp</div>
                </div>
            </div>
        </div>
    <?php endif; ?>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
$(function () {
    var canvas = document.getElementById('longitudinalTrendChart');
    if (!canvas) return;

    var allData = <?php echo json_encode($chart_payload, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_TAG); ?>;
    var maxScore = <?php echo (int) $max_score; ?>;
    var meanScore = <?php echo json_encode((float) $avg_total); ?>;
    var currentRange = 'all';
    var currentType = 'line';
    var trendChart = null;

    function getSlice() {
        if (currentRange === 'all') return allData;
        var n = parseInt(currentRange, 10);
        return (n > 0 && allData.length > n) ? allData.slice(-n) : allData;
    }

    function renderChart() {
        var slice = getSlice();
        var labels = slice.map(function (d) { return slice.length > 10 ? d.short : d.label; });
        var scores = slice.map(function (d) { return d.score; });
        var meanLine = slice.map(function () { return meanScore; });

        var ctx = canvas.getContext('2d');
        var gradient = ctx.createLinearGradient(0, 0, 0, 280);
        gradient.addColorStop(0, 'rgba(15, 118, 110, 0.24)');
        gradient.addColorStop(1, 'rgba(15, 118, 110, 0.01)');

        if (trendChart) {
            trendChart.destroy();
        }

        var mainDataset = currentType === 'line'
            ? {
                type: 'line',
                label: 'Session Score',
                data: scores,
                borderColor: '#0f766e',
                backgroundColor: gradient,
                borderWidth: 2.5,
                fill: true,
                tension: 0.32,
                pointBackgroundColor: '#ffffff',
                pointBorderColor: '#0f766e',
                pointBorderWidth: 2.5,
                pointRadius: slice.length > 20 ? 3 : 5,
                pointHoverRadius: 7
            }
            : {
                type: 'bar',
                label: 'Session Score',
                data: scores,
                backgroundColor: 'rgba(15, 118, 110, 0.82)',
                hoverBackgroundColor: '#0f766e',
                borderRadius: 6,
                maxBarThickness: 42
            };

        trendChart = new Chart(canvas, {
            type: currentType,
            data: {
                labels: labels,
                datasets: [
                    mainDataset,
                    {
                        type: 'line',
                        label: 'Patient Mean',
                        data: meanLine,
                        borderColor: '#f59e0b',
                        borderWidth: 1.8,
                        borderDash: [6, 4],
                        pointRadius: 0,
                        pointHoverRadius: 0,
                        fill: false
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                scales: {
                    y: {
                        beginAtZero: true,
                        suggestedMax: maxScore,
                        grid: { color: '#f1f5f9' },
                        ticks: { color: '#64748b', font: { size: 11, weight: '600' } }
                    },
                    x: {
                        grid: { display: false },
                        ticks: {
                            color: '#475569',
                            font: { size: 11, weight: '600' },
                            autoSkip: true,
                            maxTicksLimit: 12
                        }
                    }
                },
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        backgroundColor: '#0f172a',
                        padding: 11,
                        cornerRadius: 8,
                        callbacks: {
                            title: function (items) {
                                var item = slice[items[0].dataIndex];
                                return item ? (item.label + '  ·  ' + item.date) : '';
                            },
                            label: function (context) {
                                if (context.datasetIndex === 1) {
                                    return ' Patient Mean: ' + meanScore + ' / ' + maxScore;
                                }
                                return ' Score: ' + context.raw + ' / ' + maxScore;
                            },
                            afterBody: function (items) {
                                var item = slice[items[0].dataIndex];
                                return (item && item.meta) ? ('\n' + item.meta) : '';
                            }
                        }
                    }
                }
            }
        });
    }

    $(document).on('click', '.js-range-btn', function () {
        $('.js-range-btn').removeClass('is-active');
        $(this).addClass('is-active');
        currentRange = String($(this).data('range'));
        renderChart();
    });

    $(document).on('click', '.js-type-btn', function () {
        $('.js-type-btn').removeClass('is-active');
        $(this).addClass('is-active');
        currentType = String($(this).data('type'));
        renderChart();
    });

    renderChart();

    window.addEventListener('beforeprint', function () {
        if (trendChart) trendChart.resize();
    });
    window.addEventListener('afterprint', function () {
        if (trendChart) trendChart.resize();
    });
});
</script>
<?php require 'layout/footer.php'; ?>
