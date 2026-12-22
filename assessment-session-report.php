<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/includes/auth-middleware.php';
$current_role    = app_require_roles([1, 2, 3]);
$current_user_id = (int) ($_SESSION['user_id'] ?? 0);

require 'config.php';
require_once 'assessment-session.php';
if (file_exists('assessment-demographics.php')) {
    require_once 'assessment-demographics.php';
}

function session_rep_escape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/* =========================================================
   1. DYNAMIC ASSESSMENT CONFIGURATION
   ========================================================= */
$ASSESSMENT_CONFIGS = [
    'panss' => [
        'code'          => 'PANSS',
        'full_title'    => 'PANSS Longitudinal Session Report',
        'subtitle'      => 'Positive, Negative & General Syndrome Trajectory',
        'source'        => 'dedicated',
        'table'         => 'panss_assessments',
        'schema_file'   => 'panss-assessment-schema.php',
        'records_url'   => 'panss-assessment-records.php',
        'report_url'    => 'panss-assessment-score.php?id=',
        'max_score'     => 210,
        'higher_better' => false,
        'profile_title' => 'PANSS Domain Profile',
        'columns'       => ['Positive', 'Negative', 'General', 'Composite'],
    ],
    'ace' => [
        'code'          => 'ACE-III',
        'full_title'    => 'ACE-III Longitudinal Session Report',
        'subtitle'      => "Addenbrooke's Cognitive Examination Trajectory",
        'source'        => 'dedicated',
        'table'         => 'ace_iii_assessments',
        'schema_file'   => 'ace-iii-assessment-schema.php',
        'records_url'   => 'ace-iii-assessment-records.php',
        'report_url'    => 'ace-iii-assessment-score.php?id=',
        'max_score'     => 100,
        'higher_better' => true,
        'profile_title' => 'ACE-III Cognitive Domains',
        'columns'       => ['Attn /18', 'Mem /26', 'Flu /14', 'Lang /26', 'Visuo /16', 'Status'],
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
        'profile_title' => 'BAI Anxiety Severity Distribution',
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
        'profile_title' => 'BDI Depression Severity Distribution',
        'columns'       => ['Severity'],
    ],
    'bprs' => [
        'code'          => 'BPRS',
        'full_title'    => 'BPRS Longitudinal Session Report',
        'subtitle'      => 'Brief Psychiatric Rating Scale Trajectory',
        'source'        => 'dedicated',
        'table'         => 'bprs_assessments',
        'schema_file'   => 'bprs-assessment-schema.php',
        'records_url'   => 'bprs-assessment-records.php',
        'report_url'    => 'bprs-assessment-score.php?id=',
        'max_score'     => 126,
        'higher_better' => false,
        'profile_title' => 'BPRS Score Breakdown',
        'columns'       => ['Items Evaluated', 'Symptoms Present'],
    ],
    'ymrs' => [
        'code'          => 'YMRS',
        'full_title'    => 'YMRS Longitudinal Session Report',
        'subtitle'      => 'Young Mania Rating Scale Trajectory',
        'source'        => 'dedicated',
        'table'         => 'ymrs_assessments',
        'schema_file'   => 'ymrs-assessment-schema.php',
        'records_url'   => 'ymrs-assessment-records.php',
        'report_url'    => 'ymrs-assessment-score.php?id=',
        'max_score'     => 60,
        'higher_better' => false,
        'profile_title' => 'YMRS Mania Severity Distribution',
        'columns'       => ['Severity'],
    ],
];

$raw_type = strtolower(trim((string) ($_GET['type'] ?? 'panss')));
if ($raw_type === 'ace-iii' || $raw_type === 'ace_iii') {
    $raw_type = 'ace';
}

$cfg        = $ASSESSMENT_CONFIGS[$raw_type] ?? null;
$patient_id = filter_var($_GET['patient_id'] ?? null, FILTER_VALIDATE_INT);

if ($current_role === 2) {
    $patient_id = (int) ($_SESSION['user_id'] ?? 0);
}

$page_title = ($cfg ? $cfg['code'] . ' Session Report' : 'Session Report') . ' - Vimhans Academic';
$sessions   = [];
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
        $stmt = $conn->prepare(
            "SELECT ar.*,
                    COALESCE(NULLIF(ar.assessment_date, '0000-00-00'), DATE(aa.assigned_date)) AS assessment_date,
                    TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(NULLIF(u.last_name, '.'), ''))) AS patient_name,
                    u.email AS patient_email,
                    u.phone AS patient_phone,
                    u.gender AS patient_gender,
                    u.age AS patient_age,
                    '' AS clinician_name
             FROM assessment_responses ar
             INNER JOIN assigned_assessments aa ON aa.id = ar.assignment_id AND aa.assessment_id = ?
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
        $stmt = $conn->prepare(
            "SELECT p.*,
                    TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(NULLIF(u.last_name, '.'), ''))) AS patient_name,
                    u.email AS patient_email,
                    u.phone AS patient_phone,
                    u.gender AS patient_gender,
                    u.age AS patient_age,
                    TRIM(CONCAT(COALESCE(c.first_name, ''), ' ', COALESCE(NULLIF(c.last_name, '.'), ''))) AS clinician_name
             FROM {$table} p
             INNER JOIN users u ON u.id = p.patient_id
                 AND u.role_id = 2
                 AND u.patient_id = " . PATIENT_SCOPE_ID . "
             LEFT JOIN users c ON c.id = p.clinician_id
             WHERE p.patient_id = ?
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
function session_rep_interpretation(string $type, int $total): array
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
   3. PREPARE PATIENT DETAILS, PROFILE & SESSION PIE DATA
   ========================================================= */
$patient_name      = '';
$latest_clinician  = '';
$patient_details   = [];
$total_sessions    = count($sessions);
$session_rows      = [];
$chart_payload     = [];
$profile_views     = [];
$sum_total_scores  = 0;
$first_total       = 0;
$first_date_str    = '—';
$latest_total      = 0;
$latest_date_str   = '—';
$min_record        = ['score' => null, 'label' => '—', 'date' => '—'];
$max_record        = ['score' => null, 'label' => '—', 'date' => '—'];
$date_range_text   = '—';
$max_score         = $cfg ? (int) $cfg['max_score'] : 100;
$higher_better     = $cfg ? (bool) ($cfg['higher_better'] ?? false) : false;

$panss_sums  = ['p' => 0, 'n' => 0, 'g' => 0];
$ace_sums    = ['attn' => 0, 'mem' => 0, 'flu' => 0, 'lang' => 0, 'vis' => 0];
$band_counts = [];

if (!empty($sessions) && $cfg) {
    $first_session    = $sessions[0];
    $latest_session   = $sessions[$total_sessions - 1];
    $patient_name     = trim((string) ($latest_session['patient_name'] ?? '')) ?: 'Unknown Patient';
    $latest_clinician = trim((string) ($latest_session['clinician_name'] ?? '')) ?: 'Clinical Evaluator';

    $first_date_str  = !empty($first_session['assessment_date']) ? date('d M Y', strtotime($first_session['assessment_date'])) : '—';
    $latest_date_str = !empty($latest_session['assessment_date']) ? date('d M Y', strtotime($latest_session['assessment_date'])) : '—';
    $date_range_text = $total_sessions === 1 ? $latest_date_str : ($first_date_str . ' – ' . $latest_date_str);

    // Fallback demographics if users table fields are empty
    $decoded_demo    = json_decode((string) ($latest_session['demographic_data'] ?? ''), true);
    $normalized_demo = (function_exists('assessment_demographics_normalize') && is_array($decoded_demo))
        ? assessment_demographics_normalize($decoded_demo)
        : (is_array($decoded_demo) ? $decoded_demo : []);

    $get_demo = static function (array $keys) use ($normalized_demo): string {
        foreach ($keys as $k) {
            if (!isset($normalized_demo[$k])) continue;
            $v   = $normalized_demo[$k];
            $str = is_array($v) ? implode(', ', array_filter($v)) : trim((string) $v);
            if ($str !== '') return $str;
        }
        return '';
    };

    $p_email         = trim((string) ($latest_session['patient_email'] ?? '')) ?: ($get_demo(['email']) ?: '—');
    $p_phone         = trim((string) ($latest_session['patient_phone'] ?? '')) ?: ($get_demo(['contact_no', 'contact_number', 'phone']) ?: '—');
    $p_gender        = trim((string) ($latest_session['patient_gender'] ?? '')) ?: $get_demo(['gender', 'sex']);
    $p_age           = !empty($latest_session['patient_age']) ? (string) ((int) $latest_session['patient_age']) . ' yrs' : $get_demo(['age']);
    $p_gender_disp   = $p_gender !== '' ? ucfirst(strtolower($p_gender)) : '';
    $age_gender_disp = trim(implode(' / ', array_filter([$p_age, $p_gender_disp]))) ?: '—';

    $patient_details = [
        ['label' => 'Patient Name', 'value' => $patient_name,    'icon' => 'bi-person-fill'],
        ['label' => 'Email',        'value' => $p_email,         'icon' => 'bi-envelope-fill'],
        ['label' => 'Contact No',   'value' => $p_phone,         'icon' => 'bi-telephone-fill'],
        ['label' => 'Age / Gender', 'value' => $age_gender_disp, 'icon' => 'bi-gender-ambiguous'],
    ];

    if ($raw_type === 'bai') {
        $band_defs = [
            ['label' => 'Low Anxiety',        'short' => 'Low',        'range' => '0–21',  'color' => '#22c55e', 'span' => 21],
            ['label' => 'Moderate Anxiety',   'short' => 'Moderate',   'range' => '22–35', 'color' => '#eab308', 'span' => 14],
            ['label' => 'Concerning Anxiety', 'short' => 'Concerning', 'range' => '36–63', 'color' => '#ef4444', 'span' => 28],
        ];
    } elseif ($raw_type === 'bdi') {
        $band_defs = [
            ['label' => 'Normal',           'short' => 'Normal',      'range' => '0–10',  'color' => '#22c55e', 'span' => 10],
            ['label' => 'Mild',             'short' => 'Mild',        'range' => '11–16', 'color' => '#16a34a', 'span' => 6],
            ['label' => 'Borderline',       'short' => 'Borderline',  'range' => '17–20', 'color' => '#ec4899', 'span' => 4],
            ['label' => 'Moderate',         'short' => 'Moderate',    'range' => '21–30', 'color' => '#eab308', 'span' => 10],
            ['label' => 'Severe',           'short' => 'Severe',      'range' => '31–40', 'color' => '#ef4444', 'span' => 10],
            ['label' => 'Extremely Severe', 'short' => 'Ext. Severe', 'range' => '41–63', 'color' => '#dc2626', 'span' => 23],
        ];
    } elseif ($raw_type === 'ymrs') {
        $band_defs = [
            ['label' => 'Normal / Remission', 'short' => 'Remission', 'range' => '0–12',  'color' => '#0f766e', 'span' => 12],
            ['label' => 'Minimal / Mild',     'short' => 'Minimal',   'range' => '13–19', 'color' => '#d97706', 'span' => 7],
            ['label' => 'Moderate Mania',     'short' => 'Moderate',  'range' => '20–25', 'color' => '#ea580c', 'span' => 6],
            ['label' => 'Severe Mania',       'short' => 'Severe',    'range' => '26–60', 'color' => '#dc2626', 'span' => 35],
        ];
    } else {
        $band_defs = [];
    }

    foreach ($band_defs as $bi => $bd) {
        $band_counts[$bi] = 0;
    }

    $prev_score = null;

    foreach ($sessions as $idx => $s) {
        $sess_num        = (int) ($s['session_number'] ?? 0) > 0 ? (int) $s['session_number'] : ($idx + 1);
        $short_label     = 'S' . $sess_num;
        $label           = 'Session #' . $sess_num;
        $view_key        = 's_' . $sess_num . '_' . $idx;
        $date_disp       = !empty($s['assessment_date']) ? date('d M Y', strtotime($s['assessment_date'])) : '—';
        $extra_cells     = [];
        $sub_meta        = '';
        $meta_cls        = 'sr-pill-g';
        $can_view_report = true;

        if ($raw_type === 'panss') {
            $p           = max(0, (int) ($s['positive_score'] ?? 0));
            $n           = max(0, (int) ($s['negative_score'] ?? 0));
            $g           = max(0, (int) ($s['general_score'] ?? 0));
            $comp        = (int) ($s['composite_score'] ?? ($p - $n));
            $total_score = $p + $n + $g;
            $comp_cls    = $comp > 0 ? 'sr-pill-pos' : ($comp < 0 ? 'sr-pill-neg' : 'sr-pill-neutral');

            $panss_sums['p'] += $p;
            $panss_sums['n'] += $n;
            $panss_sums['g'] += $g;

            $extra_cells = [
                '<span class="sr-pill sr-pill-p">' . $p . ' / 49</span>',
                '<span class="sr-pill sr-pill-info">' . $n . ' / 49</span>',
                '<span class="sr-pill sr-pill-g">' . $g . ' / 112</span>',
                '<span class="sr-pill ' . $comp_cls . '">' . ($comp > 0 ? '+' : '') . $comp . '</span>',
            ];
            $sub_meta = "P:{$p} N:{$n} G:{$g}";
            $meta_cls = 'sr-pill-g';

            $profile_views[$view_key] = [
                'option_label' => $label . ' (' . $date_disp . ')',
                'center_main'  => (string) $total_score,
                'center_sub'   => '/ ' . $max_score,
                'center_note'  => $label,
                'segments'     => [
                    ['label' => 'Positive symptoms',       'callout' => 'Positive (' . $p . ')', 'value' => $p, 'display' => $p . ' / 49',  'color' => '#4f46e5', 'active' => false],
                    ['label' => 'Negative symptoms',       'callout' => 'Negative (' . $n . ')', 'value' => $n, 'display' => $n . ' / 49',  'color' => '#0ea5e9', 'active' => false],
                    ['label' => 'General psychopathology', 'callout' => 'General (' . $g . ')',  'value' => $g, 'display' => $g . ' / 112', 'color' => '#0f766e', 'active' => false],
                ],
            ];
        } elseif ($raw_type === 'ace') {
            $total_score     = max(0, (int) ($s['total_score'] ?? 0));
            $attn            = (int) ($s['attention_score'] ?? 0);
            $mem             = (int) ($s['memory_score'] ?? 0);
            $flu             = (int) ($s['fluency_score'] ?? 0);
            $lang            = (int) ($s['language_score'] ?? 0);
            $vis             = (int) ($s['visuospatial_score'] ?? 0);
            $st              = strtolower(trim((string) ($s['status'] ?? 'Pending')));
            $can_view_report = $st === 'success';
            $st_cls          = $st === 'success' ? 'sr-pill-pos' : ($st === 'draft' ? 'sr-pill-neutral' : 'sr-pill-warn');

            $ace_sums['attn'] += $attn;
            $ace_sums['mem']  += $mem;
            $ace_sums['flu']  += $flu;
            $ace_sums['lang'] += $lang;
            $ace_sums['vis']  += $vis;

            $extra_cells = [
                '<span class="sr-pill sr-pill-p">' . $attn . '</span>',
                '<span class="sr-pill sr-pill-info">' . $mem . '</span>',
                '<span class="sr-pill sr-pill-g">' . $flu . '</span>',
                '<span class="sr-pill sr-pill-p">' . $lang . '</span>',
                '<span class="sr-pill sr-pill-info">' . $vis . '</span>',
                '<span class="sr-pill ' . $st_cls . '">' . ucfirst($st) . '</span>',
            ];
            list($ace_interp, $ace_cls) = session_rep_interpretation('ace', $total_score);
            $sub_meta = $ace_interp;
            $meta_cls = $ace_cls;

            $profile_views[$view_key] = [
                'option_label' => $label . ' (' . $date_disp . ')',
                'center_main'  => (string) $total_score,
                'center_sub'   => '/ ' . $max_score,
                'center_note'  => $label,
                'segments'     => [
                    ['label' => 'Attention & Orientation', 'callout' => 'Attention (' . $attn . ')',    'value' => $attn, 'display' => $attn . ' / 18', 'color' => '#0ea5e9', 'active' => false],
                    ['label' => 'Memory',                  'callout' => 'Memory (' . $mem . ')',        'value' => $mem,  'display' => $mem . ' / 26',  'color' => '#8b5cf6', 'active' => false],
                    ['label' => 'Fluency',                 'callout' => 'Fluency (' . $flu . ')',       'value' => $flu,  'display' => $flu . ' / 14',  'color' => '#14b8a6', 'active' => false],
                    ['label' => 'Language',                'callout' => 'Language (' . $lang . ')',     'value' => $lang, 'display' => $lang . ' / 26', 'color' => '#f59e0b', 'active' => false],
                    ['label' => 'Visuospatial',            'callout' => 'Visuospatial (' . $vis . ')',  'value' => $vis,  'display' => $vis . ' / 16',  'color' => '#ef4444', 'active' => false],
                ],
            ];
        } else {
            $total_score = max(0, (int) ($s['total_score'] ?? 0));
            list($interp_label, $interp_cls) = session_rep_interpretation($raw_type, $total_score);
            if (!empty($s['status_text'])) {
                $interp_label = trim((string) $s['status_text']);
            }
            $meta_cls = $interp_cls;

            if ($raw_type === 'bprs') {
                $decoded_item_scores = json_decode((string) ($s['score_data'] ?? ''), true);
                $decoded_item_scores = is_array($decoded_item_scores) ? $decoded_item_scores : [];
                $rated_items         = 0;
                $symptoms_present    = 0;
                foreach ($decoded_item_scores as $item_field => $item_score) {
                    if (preg_match('/^q(?:[1-9]|1[0-8])_/', (string) $item_field) && is_numeric($item_score) && (int) $item_score > 0) {
                        $rated_items++;
                        if ((int) $item_score > 1) {
                            $symptoms_present++;
                        }
                    }
                }
                $extra_cells = [
                    '<span class="sr-pill sr-pill-info">' . $rated_items . ' / 18</span>',
                    '<span class="sr-pill sr-pill-warn">' . $symptoms_present . ' / 18</span>',
                ];
                $sub_meta          = $interp_label;
                $profile_total     = max(0, min($max_score, $total_score));
                $profile_remaining = $max_score - $profile_total;

                $profile_views[$view_key] = [
                    'option_label' => $label . ' (' . $date_disp . ')',
                    'center_main'  => (string) $total_score,
                    'center_sub'   => '/ ' . $max_score,
                    'center_note'  => $label,
                    'segments'     => [
                        ['label' => 'BPRS total score',      'callout' => 'Score (' . $profile_total . ')',          'value' => $profile_total,     'display' => $profile_total . ' / ' . $max_score, 'color' => '#0f766e', 'active' => true],
                        ['label' => 'Remaining scale range', 'callout' => 'Remaining (' . $profile_remaining . ')', 'value' => $profile_remaining, 'display' => $profile_remaining . ' pts',           'color' => '#e2e8f0', 'active' => false],
                    ],
                ];
            } else {
                $extra_cells = [
                    '<span class="sr-pill ' . $interp_cls . '">' . session_rep_escape($interp_label) . '</span>',
                ];
                $sub_meta = $interp_label;

                if ($raw_type === 'bai') {
                    $active_band = $total_score <= 21 ? 0 : ($total_score <= 35 ? 1 : 2);
                } elseif ($raw_type === 'bdi') {
                    if ($total_score <= 10) $active_band = 0;
                    elseif ($total_score <= 16) $active_band = 1;
                    elseif ($total_score <= 20) $active_band = 2;
                    elseif ($total_score <= 30) $active_band = 3;
                    elseif ($total_score <= 40) $active_band = 4;
                    else $active_band = 5;
                } else {
                    $active_band = $total_score >= 26 ? 3 : ($total_score >= 20 ? 2 : ($total_score >= 13 ? 1 : 0));
                }

                $band_counts[$active_band] = ($band_counts[$active_band] ?? 0) + 1;

                $sess_segments = [];
                foreach ($band_defs as $bi => $bd) {
                    $sess_segments[] = [
                        'label'   => $bd['label'],
                        'callout' => $bd['short'] . ' (' . $bd['range'] . ')',
                        'value'   => $bd['span'],
                        'display' => $bd['range'],
                        'color'   => $bd['color'],
                        'active'  => ($bi === $active_band),
                    ];
                }
                $profile_views[$view_key] = [
                    'option_label' => $label . ' (' . $date_disp . ')',
                    'center_main'  => (string) $total_score,
                    'center_sub'   => '/ ' . $max_score,
                    'center_note'  => $interp_label,
                    'segments'     => $sess_segments,
                ];
            }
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
            'view_key'         => $view_key,
            'short'            => $short_label,
            'label'            => $label,
            'date'             => $date_disp,
            'score'            => $total_score,
            'meta'             => $sub_meta,
            'meta_cls'         => $meta_cls,
            'profile_segments' => $profile_views[$view_key]['segments'] ?? [],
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

    // Build DEFAULT "All Sessions (Overall)" Doughnut View
    $avg_total_calc = round($sum_total_scores / $total_sessions, 1);

    if ($raw_type === 'panss') {
        $mp = round($panss_sums['p'] / $total_sessions, 1);
        $mn = round($panss_sums['n'] / $total_sessions, 1);
        $mg = round($panss_sums['g'] / $total_sessions, 1);
        $all_view = [
            'option_label' => 'All Sessions (' . $total_sessions . ' Avg)',
            'center_main'  => (string) $avg_total_calc,
            'center_sub'   => 'Mean / ' . $max_score,
            'center_note'  => $total_sessions . ' Sessions',
            'segments'     => [
                ['label' => 'Positive symptoms (Avg)',        'callout' => 'Positive (' . $mp . ')', 'value' => $mp, 'display' => $mp . ' / 49',  'color' => '#4f46e5', 'active' => false],
                ['label' => 'Negative symptoms (Avg)',        'callout' => 'Negative (' . $mn . ')', 'value' => $mn, 'display' => $mn . ' / 49',  'color' => '#0ea5e9', 'active' => false],
                ['label' => 'General psychopathology (Avg)', 'callout' => 'General (' . $mg . ')',  'value' => $mg, 'display' => $mg . ' / 112', 'color' => '#0f766e', 'active' => false],
            ],
        ];
    } elseif ($raw_type === 'ace') {
        $ma = round($ace_sums['attn'] / $total_sessions, 1);
        $mm = round($ace_sums['mem'] / $total_sessions, 1);
        $mf = round($ace_sums['flu'] / $total_sessions, 1);
        $ml = round($ace_sums['lang'] / $total_sessions, 1);
        $mv = round($ace_sums['vis'] / $total_sessions, 1);
        $all_view = [
            'option_label' => 'All Sessions (' . $total_sessions . ' Avg)',
            'center_main'  => (string) $avg_total_calc,
            'center_sub'   => 'Mean / ' . $max_score,
            'center_note'  => $total_sessions . ' Sessions',
            'segments'     => [
                ['label' => 'Attention & Orientation (Avg)', 'callout' => 'Attention (' . $ma . ')',    'value' => $ma, 'display' => $ma . ' / 18', 'color' => '#0ea5e9', 'active' => false],
                ['label' => 'Memory (Avg)',                  'callout' => 'Memory (' . $mm . ')',       'value' => $mm, 'display' => $mm . ' / 26', 'color' => '#8b5cf6', 'active' => false],
                ['label' => 'Fluency (Avg)',                 'callout' => 'Fluency (' . $mf . ')',      'value' => $mf, 'display' => $mf . ' / 14', 'color' => '#14b8a6', 'active' => false],
                ['label' => 'Language (Avg)',                'callout' => 'Language (' . $ml . ')',     'value' => $ml, 'display' => $ml . ' / 26', 'color' => '#f59e0b', 'active' => false],
                ['label' => 'Visuospatial (Avg)',            'callout' => 'Visuospatial (' . $mv . ')', 'value' => $mv, 'display' => $mv . ' / 16', 'color' => '#ef4444', 'active' => false],
            ],
        ];
    } elseif ($raw_type === 'bprs') {
        $mean_clamped = max(0, min($max_score, $avg_total_calc));
        $rem_mean     = round($max_score - $mean_clamped, 1);
        $all_view = [
            'option_label' => 'All Sessions (' . $total_sessions . ' Avg)',
            'center_main'  => (string) $avg_total_calc,
            'center_sub'   => 'Mean / ' . $max_score,
            'center_note'  => $total_sessions . ' Sessions',
            'segments'     => [
                ['label' => 'BPRS mean score',       'callout' => 'Mean (' . $mean_clamped . ')',  'value' => $mean_clamped, 'display' => $mean_clamped . ' / ' . $max_score, 'color' => '#0f766e', 'active' => true],
                ['label' => 'Remaining scale range', 'callout' => 'Remaining (' . $rem_mean . ')', 'value' => $rem_mean,     'display' => $rem_mean . ' pts',                   'color' => '#e2e8f0', 'active' => false],
            ],
        ];
    } else {
        $dist_segments = [];
        foreach ($band_defs as $bi => $bd) {
            $cnt = (int) ($band_counts[$bi] ?? 0);
            $pct = $total_sessions > 0 ? round(($cnt / $total_sessions) * 100) : 0;
            $dist_segments[] = [
                'label'   => $bd['label'] . ' (' . $bd['range'] . ')',
                'callout' => $bd['short'] . ' (' . $cnt . ')',
                'value'   => $cnt,
                'display' => $cnt . ' session' . ($cnt === 1 ? '' : 's') . ' (' . $pct . '%)',
                'color'   => $bd['color'],
                'active'  => $cnt > 0,
            ];
        }
        $all_view = [
            'option_label' => 'All Sessions (' . $total_sessions . ' Total)',
            'center_main'  => (string) $total_sessions,
            'center_sub'   => 'Sessions',
            'center_note'  => 'Mean: ' . $avg_total_calc . '/' . $max_score,
            'segments'     => $dist_segments,
        ];
    }

    $profile_views = array_merge(['all' => $all_view], $profile_views);
}

$avg_total     = $total_sessions > 0 ? round($sum_total_scores / $total_sessions, 1) : 0;
$overall_delta = $latest_total - $first_total;
$is_improved   = $higher_better ? ($overall_delta > 0) : ($overall_delta < 0);
$is_worsened   = $higher_better ? ($overall_delta < 0) : ($overall_delta > 0);
$default_view  = $profile_views['all'] ?? null;
$latest_point  = !empty($chart_payload) ? $chart_payload[count($chart_payload) - 1] : null;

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

    .sr-page { max-width: 1200px; margin: 0 auto; padding: 18px 14px 48px; color: var(--sr-text); font-family: 'Inter', system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }

    /* Top Bar */
    .sr-topbar { display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-bottom: 14px; flex-wrap: wrap; }
    .sr-btn { display: inline-flex; align-items: center; gap: 7px; padding: 8px 15px; border-radius: 9px; font-size: 13px; font-weight: 700; text-decoration: none; cursor: pointer; transition: all 0.16s ease; }
    .sr-btn-back { border: 1px solid #cbd5e1; background: #fff; color: #334155; }
    .sr-btn-back:hover { background: #f8fafc; color: var(--sr-text); border-color: #94a3b8; }
    .sr-btn-print { border: 1px solid var(--sr-primary); background: var(--sr-primary); color: #fff; box-shadow: 0 2px 8px rgba(15, 118, 110, 0.22); }
    .sr-btn-print:hover { background: var(--sr-primary-dark); color: #fff; }

    /* Executive Hero Header */
    .sr-hero { padding: 20px 22px; border-radius: 14px; background: linear-gradient(135deg, #0f3f3c 0%, #0f766e 55%, #0891b2 100%); color: #fff; box-shadow: 0 12px 28px -8px rgba(15, 118, 110, 0.30); }
    .sr-hero-top { display: flex; justify-content: space-between; align-items: flex-start; gap: 14px; flex-wrap: wrap; }
    .sr-eyebrow { display: inline-flex; padding: 3px 10px; border-radius: 999px; background: rgba(255, 255, 255, 0.15); color: #ccfbf1; font-size: 10.5px; font-weight: 800; letter-spacing: 0.08em; text-transform: uppercase; margin-bottom: 6px; }
    .sr-hero h1 { margin: 0; font-size: clamp(19px, 2.8vw, 26px); font-weight: 800; letter-spacing: -0.02em; }
    .sr-subtitle { margin: 4px 0 0; color: #ccfbf1; font-size: 13px; }
    .sr-hero-badges { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
    .sr-hero-pill { display: inline-flex; align-items: center; gap: 6px; padding: 6px 13px; border-radius: 999px; background: rgba(255, 255, 255, 0.18); border: 1px solid rgba(255, 255, 255, 0.28); color: #fff; font-size: 12px; font-weight: 700; white-space: nowrap; }

    /* Clean 4-Column Patient Details Strip */
    .sr-demo-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 10px; margin-top: 16px; padding-top: 14px; border-top: 1px solid rgba(255, 255, 255, 0.18); }
    .sr-demo-item { background: rgba(255, 255, 255, 0.12); border: 1px solid rgba(255, 255, 255, 0.16); border-radius: 10px; padding: 9px 12px; min-width: 0; }
    .sr-demo-item span { display: flex; align-items: center; gap: 5px; font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: #ccfbf1; opacity: 0.92; }
    .sr-demo-item strong { display: block; margin-top: 3px; font-size: 13px; font-weight: 700; color: #fff; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

    /* 4-Column KPI Strip */
    .sr-kpi-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; margin-top: 14px; }
    .sr-kpi { background: #fff; border: 1px solid var(--sr-border); border-radius: 12px; padding: 14px 16px; box-shadow: 0 2px 8px rgba(15, 23, 42, 0.03); border-top: 3px solid var(--kpi-accent, var(--sr-primary)); }
    .sr-kpi-label { display: block; font-size: 10.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: var(--sr-muted); }
    .sr-kpi-val { display: flex; align-items: baseline; gap: 5px; margin-top: 5px; flex-wrap: wrap; }
    .sr-kpi-val strong { font-size: 23px; font-weight: 800; line-height: 1; color: var(--sr-text); font-variant-numeric: tabular-nums; }
    .sr-kpi-val span { font-size: 12px; font-weight: 700; color: #94a3b8; }
    .sr-kpi-sub { display: block; margin-top: 5px; font-size: 11px; color: var(--sr-muted); }

    /* Delta Badges */
    .sr-delta { display: inline-flex; align-items: center; gap: 3px; padding: 2px 7px; border-radius: 999px; font-size: 10.5px; font-weight: 700; }
    .sr-delta-good { background: #dcfce7; color: #166534; }
    .sr-delta-bad { background: #fee2e2; color: #991b1b; }
    .sr-delta-flat { background: #f1f5f9; color: #475569; }

    /* Section Card */
    .sr-card { background: #fff; border: 1px solid var(--sr-border); border-radius: 14px; box-shadow: var(--sr-shadow); overflow: hidden; margin-top: 16px; }
    .sr-card-head { background: linear-gradient(to right, #f8fafc, #f1f5f9); border-bottom: 1px solid var(--sr-border); border-left: 4px solid var(--sr-primary); padding: 11px 16px; display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; }
    .sr-card-head h2 { margin: 0; font-size: 13px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em; color: var(--sr-text); }
    .sr-card-body { padding: 18px; }

    /* Session Select for Profile Chart */
    .sr-select {
        border: 1px solid #cbd5e1; border-radius: 8px; background: #fff; color: var(--sr-text);
        font-size: 12px; font-weight: 700; padding: 5px 10px; cursor: pointer; outline: none;
    }
    .sr-select:focus { border-color: var(--sr-primary); box-shadow: 0 0 0 3px rgba(15, 118, 110, 0.12); }

    /* Upper Profile Doughnut Layout */
    .sr-profile-layout { display: grid; grid-template-columns: 450px minmax(0, 1fr); align-items: center; gap: 22px; }
    .sr-profile-chart-wrap { position: relative; width: 100%; height: 255px; margin: 0 auto; }
    .sr-profile-legend { display: grid; gap: 8px; }
    .sr-profile-item { display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 9px 12px; border: 1px solid var(--sr-border-soft); border-radius: 9px; background: #fff; }
    .sr-profile-item.is-active { border-color: var(--sr-primary); background: var(--sr-primary-soft); }
    .sr-profile-item-label { display: flex; align-items: center; gap: 9px; color: #334155; font-size: 12.5px; font-weight: 600; }
    .sr-profile-swatch { flex: 0 0 10px; width: 10px; height: 10px; border-radius: 50%; }
    .sr-profile-item strong { color: var(--sr-text); font-size: 12px; white-space: nowrap; }

    /* Lower Session-Wise Pie Chart */
    .sr-chart-controls { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
    .sr-btn-group { display: inline-flex; background: #e2e8f0; padding: 2px; border-radius: 8px; }
    .sr-toggle-btn { border: 0; background: transparent; color: #475569; font-size: 11.5px; font-weight: 700; padding: 4px 10px; border-radius: 6px; cursor: pointer; }
    .sr-toggle-btn.is-active { background: #fff; color: var(--sr-primary); box-shadow: 0 1px 3px rgba(15, 23, 42, 0.12); }

    .sr-session-pie-wrap {
        position: relative;
        width: 100%;
        max-width: 860px;
        height: 410px;
        margin: 0 auto;
    }

    /* Clean Active Session Spotlight Bar */
    .sr-spotlight {
        margin-top: 12px;
        padding: 10px 14px;
        border-radius: 10px;
        background: #f8fafc;
        border: 1px solid var(--sr-border);
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        flex-wrap: wrap;
        transition: border-color 0.15s ease, background-color 0.15s ease;
    }
    .sr-spotlight.is-hovering { background: #f0fdfa; border-color: #99f6e4; }
    .sr-spotlight-left { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
    .sr-spotlight-session { font-size: 12.5px; font-weight: 800; color: var(--sr-text); }
    .sr-spotlight-date { font-size: 11.5px; font-weight: 600; color: var(--sr-muted); }
    .sr-spotlight-metrics { display: flex; align-items: center; gap: 14px; flex-wrap: wrap; }
    .sr-spot-metric { display: inline-flex; align-items: center; gap: 6px; font-size: 12px; color: #334155; font-weight: 600; }
    .sr-spot-metric strong { color: var(--sr-text); font-weight: 800; }
    .sr-spot-sq { width: 9px; height: 9px; border-radius: 2px; display: inline-block; }
    .sr-spot-sq-score { background: #0f766e; }
    .sr-spot-sq-mean { background: #fef3c7; border: 1.8px solid #f59e0b; }

    /* Responsive Table (Desktop Table -> Mobile Cards) */
    .sr-table { width: 100%; border-collapse: separate; border-spacing: 0; }
    .sr-table thead th { background: #f8fafc; color: #475569; font-size: 10.5px; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase; padding: 10px 12px; border-bottom: 1.5px solid var(--sr-border); white-space: nowrap; }
    .sr-table tbody td { padding: 10px 12px; border-bottom: 1px solid var(--sr-border-soft); font-size: 12.5px; color: #334155; vertical-align: middle; }
    .sr-table tbody tr:last-child td { border-bottom: 0; }
    .sr-table tbody tr:hover { background: #f8fafc; }

    /* Score Pills */
    .sr-pill { display: inline-flex; align-items: center; justify-content: center; padding: 3px 9px; border-radius: 6px; font-size: 11.5px; font-weight: 700; white-space: nowrap; }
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
    .sr-sign-footer { display: flex; justify-content: space-between; align-items: flex-end; gap: 36px; margin-top: 26px; padding: 16px 8px 6px; border-top: 1px solid #e2e8f0; break-inside: avoid; page-break-inside: avoid; }
    .sr-sign-block { width: 220px; text-align: center; }
    .sr-sign-line { border-top: 1px solid #334155; margin-top: 38px; padding-top: 7px; }
    .sr-sign-title { font-size: 12.5px; font-weight: 700; color: #0f172a; }
    .sr-sign-sub { font-size: 11px; color: #64748b; margin-top: 2px; }

    .sr-empty { margin: 28px auto; max-width: 640px; padding: 32px; border: 1px solid #fecaca; border-radius: 14px; background: #fef2f2; color: #991b1b; text-align: center; }

    /* Tablet Breakpoint */
    @media (max-width: 991px) {
        .sr-demo-grid, .sr-kpi-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .sr-profile-layout { grid-template-columns: 1fr; gap: 18px; }
    }

    /* Mobile Breakpoint (Stacked Cards for Table) */
    @media (max-width: 767px) {
        .sr-page { padding: 12px 10px 30px; }
        .sr-hero { padding: 16px; }
        .sr-demo-grid { grid-template-columns: 1fr; gap: 8px; }
        .sr-kpi-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
        .sr-kpi { padding: 12px; }
        .sr-kpi-val strong { font-size: 20px; }
        .sr-card-body { padding: 14px; }
        .sr-profile-chart-wrap { height: 235px; }
        .sr-session-pie-wrap { height: 320px; }
        .sr-sign-footer { flex-direction: column; align-items: stretch; gap: 20px; }
        .sr-sign-block { width: 100%; }

        .sr-table thead { display: none; }
        .sr-table tbody { display: flex; flex-direction: column; gap: 10px; padding: 12px; }
        .sr-table tbody tr {
            display: block; border: 1px solid var(--sr-border);
            border-radius: 11px; padding: 10px 12px; background: #fff;
        }
        .sr-table tbody td {
            display: flex; justify-content: space-between; align-items: center;
            padding: 6px 0; border-bottom: 1px dashed var(--sr-border-soft); text-align: right;
        }
        .sr-table tbody td:last-child { border-bottom: 0; }
        .sr-table tbody td::before {
            content: attr(data-label);
            font-size: 11px; font-weight: 700; text-transform: uppercase;
            color: var(--sr-muted); text-align: left; padding-right: 12px;
        }
    }

    /* =========================================================
       PRINT / PDF LAYOUT (Page 1: Charts | Page 2: Table)
       ========================================================= */
    @page {
        size: A4 portrait;
        margin: 8mm 10mm;
    }

    @media print {
        html, body {
            -webkit-print-color-adjust: exact !important;
            print-color-adjust: exact !important;
            background: #fff !important;
            margin: 0 !important;
            padding: 0 !important;
        }

        .sr-topbar,
        .sr-chart-controls,
        .sr-select,
        .admin-sidebar,
        .admin-navbar,
        .sidebar-backdrop,
        .no-print {
            display: none !important;
        }

        .sr-page { max-width: 100% !important; padding: 0 !important; margin: 0 !important; }
        .sr-hero { padding: 12px 16px !important; box-shadow: none !important; }
        .sr-hero h1 { font-size: 19px !important; }
        .sr-demo-grid { grid-template-columns: repeat(4, minmax(0, 1fr)) !important; gap: 8px !important; margin-top: 9px !important; padding-top: 9px !important; }
        .sr-demo-item { padding: 6px 9px !important; }

        .sr-kpi-grid { grid-template-columns: repeat(4, minmax(0, 1fr)) !important; gap: 8px !important; margin-top: 9px !important; }
        .sr-kpi { padding: 9px 12px !important; box-shadow: none !important; }
        .sr-kpi-val strong { font-size: 18px !important; }

        .sr-card { margin-top: 10px !important; box-shadow: none !important; overflow: hidden !important; break-inside: avoid; page-break-inside: avoid; }
        .sr-card-head { padding: 8px 14px !important; }
        .sr-card-body { padding: 10px 14px !important; }

        .sr-profile-layout { display: grid !important; grid-template-columns: 360px minmax(0, 1fr) !important; gap: 16px !important; align-items: center !important; }
        .sr-profile-chart-wrap { width: 100% !important; height: 215px !important; margin: 0 auto !important; display: flex !important; justify-content: center !important; align-items: center !important; }
        .sr-profile-chart-wrap canvas { margin: 0 auto !important; display: block !important; }
        .sr-profile-item { padding: 6px 10px !important; font-size: 11.5px !important; }

        .sr-session-pie-wrap { width: 100% !important; max-width: 660px !important; height: 265px !important; margin: 0 auto !important; }
        .sr-spotlight { margin-top: 8px !important; padding: 8px 12px !important; }

        .sr-breakdown-card { break-before: page !important; page-break-before: always !important; margin-top: 0 !important; break-inside: auto !important; page-break-inside: auto !important; }

        .table-responsive { overflow: visible !important; }
        .sr-table { display: table !important; width: 100% !important; border-collapse: collapse !important; }
        .sr-table thead { display: table-header-group !important; }
        .sr-table tbody { display: table-row-group !important; padding: 0 !important; }
        .sr-table tr { display: table-row !important; border: none !important; border-radius: 0 !important; padding: 0 !important; break-inside: avoid; page-break-inside: avoid; }
        .sr-table th, .sr-table td { display: table-cell !important; text-align: left !important; padding: 8px 8px !important; font-size: 11.5px !important; border-bottom: 1px solid #e2e8f0 !important; }
        .sr-table th.no-print, .sr-table td.no-print { display: none !important; }
        .sr-table tbody td::before { display: none !important; content: none !important; }

        .sr-sign-footer { display: flex !important; flex-direction: row !important; justify-content: space-between !important; align-items: flex-end !important; gap: 40px !important; margin-top: 36px !important; }
        .sr-sign-block { width: 220px !important; text-align: center !important; }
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

        <!-- 1. EXECUTIVE HERO WITH CLEAN PATIENT DETAILS ONLY -->
        <header class="sr-hero">
            <div class="sr-hero-top">
                <div>
                    <div class="sr-eyebrow">Longitudinal Clinical Report &middot; <?php echo session_rep_escape($cfg['code']); ?></div>
                    <h1><?php echo session_rep_escape($cfg['full_title']); ?></h1>
                    <p class="sr-subtitle"><?php echo session_rep_escape($cfg['subtitle']); ?></p>
                </div>
                <div class="sr-hero-badges">
                    <span class="sr-hero-pill">
                        <i class="bi bi-calendar-range" aria-hidden="true"></i>
                        <?php echo session_rep_escape($date_range_text); ?>
                    </span>
                    <span class="sr-hero-pill">
                        <i class="bi bi-layers" aria-hidden="true"></i>
                        <?php echo $total_sessions; ?> Session<?php echo $total_sessions === 1 ? '' : 's'; ?>
                    </span>
                </div>
            </div>

            <div class="sr-demo-grid">
                <?php foreach ($patient_details as $pd): ?>
                    <div class="sr-demo-item">
                        <span><i class="bi <?php echo session_rep_escape($pd['icon']); ?>" aria-hidden="true"></i> <?php echo session_rep_escape($pd['label']); ?></span>
                        <strong title="<?php echo session_rep_escape($pd['value']); ?>"><?php echo session_rep_escape($pd['value']); ?></strong>
                    </div>
                <?php endforeach; ?>
            </div>
        </header>

        <!-- 2. 4-COLUMN CLINICAL MILESTONES STRIP -->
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

        <!-- 3. INTERACTIVE ALL-SESSIONS + PER-SESSION DOUGHNUT PROFILE -->
        <?php if ($default_view): ?>
        <section class="sr-card" aria-labelledby="assessmentProfileTitle">
            <div class="sr-card-head">
                <h2 id="assessmentProfileTitle"><?php echo session_rep_escape($cfg['profile_title']); ?></h2>
                <div class="d-flex align-items-center gap-2">
                    <select id="profileSessionSelect" class="sr-select" aria-label="Select session for chart">
                        <?php foreach ($profile_views as $vk => $pv): ?>
                            <option value="<?php echo session_rep_escape($vk); ?>">
                                <?php echo session_rep_escape($pv['option_label']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div class="sr-card-body">
                <div class="sr-profile-layout">
                    <div class="sr-profile-chart-wrap">
                        <canvas id="assessmentProfileChart" role="img" aria-label="<?php echo session_rep_escape($cfg['profile_title']); ?>"></canvas>
                    </div>
                    <div class="sr-profile-legend" id="profileLegendList">
                        <?php foreach ($default_view['segments'] as $segment): ?>
                            <div class="sr-profile-item<?php echo !empty($segment['active']) ? ' is-active' : ''; ?>">
                                <span class="sr-profile-item-label">
                                    <span class="sr-profile-swatch" style="background:<?php echo session_rep_escape($segment['color']); ?>;"></span>
                                    <?php echo session_rep_escape($segment['label']); ?>
                                </span>
                                <strong><?php echo session_rep_escape($segment['display']); ?></strong>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </section>
        <?php endif; ?>

        <!-- 4. SESSION-WISE SCORE DISTRIBUTION PIE CHART -->
        <section class="sr-card" aria-labelledby="trendChartTitle">
            <div class="sr-card-head">
                <h2 id="trendChartTitle">Session-Wise Score Distribution</h2>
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
                </div>
            </div>
            <div class="sr-card-body">
                <div class="sr-session-pie-wrap">
                    <canvas id="longitudinalTrendChart" role="img" aria-label="Session-wise score distribution pie chart"></canvas>
                </div>

                <!-- CLEAN INTERACTIVE SESSION SPOTLIGHT BAR -->
                <?php if ($latest_point): ?>
                <div class="sr-spotlight" id="trendSpotlight">
                    <div class="sr-spotlight-left">
                        <span class="sr-spotlight-session" id="spotSessionLabel"><?php echo session_rep_escape($latest_point['label']); ?></span>
                        <span class="sr-spotlight-date" id="spotSessionDate">&middot; <?php echo session_rep_escape($latest_point['date']); ?></span>
                    </div>
                    <div class="sr-spotlight-metrics">
                        <span class="sr-spot-metric">
                            <span class="sr-spot-sq sr-spot-sq-score"></span>
                            Score: <strong id="spotScoreVal"><?php echo (int) $latest_point['score']; ?> / <?php echo $max_score; ?></strong>
                        </span>
                        <span class="sr-spot-metric">
                            <span class="sr-spot-sq sr-spot-sq-mean"></span>
                            Patient Mean: <strong id="spotMeanVal"><?php echo $avg_total; ?> / <?php echo $max_score; ?></strong>
                        </span>
                        <span class="sr-pill <?php echo session_rep_escape($latest_point['meta_cls']); ?>" id="spotMetaPill">
                            <?php echo session_rep_escape($latest_point['meta'] ?: '—'); ?>
                        </span>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </section>

        <!-- 5. RESPONSIVE DETAILED SESSION BREAKDOWN TABLE (PAGE 2 IN PRINT) -->
        <section class="sr-card sr-breakdown-card">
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
                                $dp_cls  = $dp_good ? 'sr-delta-good' : 'sr-delta-bad';
                                $dp_html = '<span class="sr-delta ' . $dp_cls . '">' . ($dp > 0 ? '+' : '') . $dp . '</span>';
                            }
                        ?>
                            <tr>
                                <td data-label="Session"><strong><?php echo session_rep_escape($srow['label']); ?></strong></td>
                                <td data-label="Date" style="white-space:nowrap;"><?php echo session_rep_escape($srow['date']); ?></td>
                                <?php foreach ($srow['extra_cells'] as $c_idx => $cell_html): ?>
                                    <td data-label="<?php echo session_rep_escape($cfg['columns'][$c_idx] ?? 'Metric'); ?>"><?php echo $cell_html; ?></td>
                                <?php endforeach; ?>
                                <td data-label="Total"><span class="sr-pill sr-pill-total"><?php echo $srow['total']; ?> / <?php echo $max_score; ?></span></td>
                                <td data-label="Change"><?php echo $dp_html; ?></td>
                                <?php if (($cfg['source'] ?? 'dedicated') !== 'responses'): ?>
                                    <td data-label="Clinician"><?php echo session_rep_escape($srow['clinician']); ?></td>
                                <?php endif; ?>
                                <td data-label="Report" class="no-print">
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

        <!-- 6. SIGNATURE FOOTER -->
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
    // 1. UPPER INTERACTIVE PROFILE DOUGHNUT CHART (ALL SESSIONS + PER-SESSION)
    var profileViews  = <?php echo json_encode($profile_views, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_TAG); ?>;
    var profileCanvas = document.getElementById('assessmentProfileChart');
    var profileChart  = null;

    function escHtml(str) {
        return String(str).replace(/[&<>"']/g, function (m) {
            return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[m];
        });
    }

    function renderProfile(viewKey) {
        if (!profileCanvas || !profileViews[viewKey]) return;
        var view = profileViews[viewKey];
        var segs = view.segments || [];

        var legendHtml = segs.map(function (item) {
            return '<div class="sr-profile-item' + (item.active ? ' is-active' : '') + '">'
                + '<span class="sr-profile-item-label">'
                + '<span class="sr-profile-swatch" style="background:' + escHtml(item.color) + ';"></span>'
                + escHtml(item.label)
                + '</span>'
                + '<strong>' + escHtml(item.display) + '</strong>'
                + '</div>';
        }).join('');
        $('#profileLegendList').html(legendHtml);

        if (profileChart) profileChart.destroy();

        var profileCalloutAndCenter = {
            id: 'profileCalloutAndCenter',
            afterDatasetsDraw: function (chart) {
                var ctx  = chart.ctx;
                var meta = chart.getDatasetMeta(0);
                var data = chart.data.datasets[0].data;

                if (!meta.data || !meta.data.length) return;

                ctx.save();

                var centerX = meta.data[0].x;
                var centerY = meta.data[0].y;
                ctx.textAlign    = 'center';
                ctx.textBaseline = 'middle';
                ctx.fillStyle    = '#0f172a';
                ctx.font         = '900 28px system-ui, -apple-system, sans-serif';
                ctx.fillText(String(view.center_main || ''), centerX, centerY - 10);

                ctx.fillStyle = '#64748b';
                ctx.font      = '700 11.5px system-ui, -apple-system, sans-serif';
                ctx.fillText(String(view.center_sub || ''), centerX, centerY + 10);

                if (view.center_note) {
                    ctx.fillStyle = '#0f766e';
                    ctx.font      = '700 10px system-ui, -apple-system, sans-serif';
                    ctx.fillText(String(view.center_note), centerX, centerY + 24);
                }

                var rightItems = [];
                var leftItems  = [];

                meta.data.forEach(function (arc, index) {
                    var value = Number(data[index] || 0);
                    if (!value || value <= 0) return;

                    var seg   = segs[index] || {};
                    var angle = (arc.startAngle + arc.endAngle) / 2;
                    var cos   = Math.cos(angle);
                    var sin   = Math.sin(angle);
                    var item  = {
                        text: String(seg.callout || seg.label || ''),
                        color: seg.color || '#475569',
                        active: !!seg.active,
                        x1: arc.x + cos * (arc.outerRadius + 2),
                        y1: arc.y + sin * (arc.outerRadius + 2),
                        x2: arc.x + cos * (arc.outerRadius + 11),
                        y2: arc.y + sin * (arc.outerRadius + 11),
                        isRight: cos >= 0
                    };
                    if (item.isRight) rightItems.push(item);
                    else leftItems.push(item);
                });

                function drawSide(items) {
                    if (!items.length) return;
                    items.sort(function (a, b) { return a.y2 - b.y2; });
                    var minGap = 22;
                    for (var i = 1; i < items.length; i++) {
                        if (items[i].y2 - items[i - 1].y2 < minGap) {
                            items[i].y2 = items[i - 1].y2 + minGap;
                        }
                    }

                    var maxY = chart.height - 14;
                    if (items[items.length - 1].y2 > maxY) {
                        var shift = items[items.length - 1].y2 - maxY;
                        for (var j = items.length - 1; j >= 0; j--) {
                            items[j].y2 -= shift;
                            if (j > 0 && items[j].y2 - items[j - 1].y2 < minGap) {
                                items[j - 1].y2 = items[j].y2 - minGap;
                            }
                        }
                    }
                    if (items[0].y2 < 14) {
                        items[0].y2 = 14;
                    }

                    ctx.font         = '700 10.5px system-ui, -apple-system, sans-serif';
                    ctx.textBaseline = 'middle';

                    items.forEach(function (item) {
                        var x3 = item.x2 + (item.isRight ? 8 : -8);
                        ctx.beginPath();
                        ctx.moveTo(item.x1, item.y1);
                        ctx.lineTo(item.x2, item.y2);
                        ctx.lineTo(x3, item.y2);
                        ctx.strokeStyle = item.active ? item.color : '#475569';
                        ctx.lineWidth   = item.active ? 1.5 : 1.15;
                        ctx.stroke();

                        ctx.fillStyle = '#0f172a';
                        ctx.textAlign = item.isRight ? 'left' : 'right';
                        ctx.fillText(item.text, x3 + (item.isRight ? 4 : -4), item.y2);
                    });
                }

                drawSide(rightItems);
                drawSide(leftItems);

                ctx.restore();
            }
        };

        profileChart = new Chart(profileCanvas, {
            type: 'doughnut',
            data: {
                labels: segs.map(function (item) { return item.label; }),
                datasets: [{
                    data: segs.map(function (item) { return item.value; }),
                    backgroundColor: segs.map(function (item) { return item.color; }),
                    borderColor: '#ffffff',
                    borderWidth: 2,
                    hoverOffset: 5
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                cutout: '64%',
                layout: {
                    padding: { top: 22, bottom: 22, left: 108, right: 108 }
                },
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        backgroundColor: '#0f172a',
                        padding: 10,
                        cornerRadius: 8,
                        callbacks: {
                            label: function (context) {
                                var item = segs[context.dataIndex];
                                return item ? ' ' + item.label + ': ' + item.display : '';
                            }
                        }
                    }
                }
            },
            plugins: [profileCalloutAndCenter]
        });
    }

    if (profileCanvas && profileViews.all) {
        renderProfile('all');
        $('#profileSessionSelect').on('change', function () {
            renderProfile(String($(this).val()));
        });
    }

    // 2. LOWER CHART: SESSION-WISE PIE CHART (EACH SLICE = ONE SESSION)
    var canvas = document.getElementById('longitudinalTrendChart');
    if (!canvas) return;

    var allData        = <?php echo json_encode($chart_payload, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_TAG); ?>;
    var maxScore       = <?php echo (int) $max_score; ?>;
    var currentRange   = 'all';
    var sessionPie     = null;

    var sessionPalette = [
        '#0f766e', '#4f46e5', '#0ea5e9', '#f59e0b', '#ec4899', '#10b981',
        '#8b5cf6', '#ef4444', '#14b8a6', '#f97316', '#3b82f6', '#84cc16'
    ];

    function getSlice() {
        if (currentRange === 'all') return allData;
        var n = parseInt(currentRange, 10);
        return (n > 0 && allData.length > n) ? allData.slice(-n) : allData;
    }

    function updateSpotlight(item, isHovering) {
        if (!item) return;
        $('#spotSessionLabel').text(item.label);
        $('#spotSessionDate').text('· ' + item.date);
        $('#spotScoreVal').text(item.score + ' / ' + maxScore);
        $('#spotMetaPill')
            .attr('class', 'sr-pill ' + (item.meta_cls || 'sr-pill-g'))
            .text(item.meta || '—');
        $('#trendSpotlight').toggleClass('is-hovering', !!isHovering);
    }

    function renderSessionPie() {
        var slice = getSlice();
        var totalInRange = slice.reduce(function (sum, s) {
            return sum + Number(s.score || 0);
        }, 0);

        var labels = slice.map(function (s) { return s.label; });
        var values = slice.map(function (s) { return Number(s.score || 0); });
        var colors = slice.map(function (_, idx) {
            return sessionPalette[idx % sessionPalette.length];
        });

        if (sessionPie) sessionPie.destroy();

        if (slice.length) {
            updateSpotlight(slice[slice.length - 1], false);
            var rangeMean = totalInRange / slice.length;
            $('#spotMeanVal').text(rangeMean.toFixed(1) + ' / ' + maxScore);
        }

        var sessionPieLabelsPlugin = {
            id: 'sessionPieLabelsPlugin',
            afterDatasetsDraw: function (chart) {
                var ctx  = chart.ctx;
                var meta = chart.getDatasetMeta(0);
                if (!meta || !meta.data || !meta.data.length) return;

                ctx.save();

                var rightItems = [];
                var leftItems  = [];
                var dense      = slice.length > 8;

                meta.data.forEach(function (arc, index) {
                    var sess = slice[index];
                    if (!sess || Number(sess.score) <= 0) return;

                    var angle = (arc.startAngle + arc.endAngle) / 2;
                    var cos   = Math.cos(angle);
                    var sin   = Math.sin(angle);
                    var r     = arc.outerRadius;
                    var span  = Math.abs(arc.endAngle - arc.startAngle);

                    var detailText = sess.meta ? sess.meta : sess.date;
                    var lblText = dense
                        ? (sess.short + ': ' + sess.score + '/' + maxScore + (sess.meta ? ' · ' + sess.meta : ''))
                        : (sess.short + ' (' + sess.score + '/' + maxScore + ') · ' + detailText);


                    var obj = {
                        text: lblText,
                        needsLeader: span < 0.45,
                        x1: arc.x + cos * r,
                        y1: arc.y + sin * r,
                        x2: arc.x + cos * (r + 12),
                        y2: arc.y + sin * (r + 12),
                        isRight: cos >= 0
                    };
                    if (obj.isRight) rightItems.push(obj);
                    else leftItems.push(obj);
                });

                function drawSide(items) {
                    if (!items.length) return;
                    items.sort(function (a, b) { return a.y2 - b.y2; });

                    var minGap = dense ? 14 : 18;
                    for (var i = 1; i < items.length; i++) {
                        if (items[i].y2 - items[i - 1].y2 < minGap) {
                            items[i].y2 = items[i - 1].y2 + minGap;
                            items[i].needsLeader = true;
                        }
                    }

                    var maxY = chart.height - 10;
                    if (items[items.length - 1].y2 > maxY) {
                        var shift = items[items.length - 1].y2 - maxY;
                        for (var j = items.length - 1; j >= 0; j--) {
                            items[j].y2 -= shift;
                            if (j > 0 && items[j].y2 - items[j - 1].y2 < minGap) {
                                items[j - 1].y2 = items[j].y2 - minGap;
                                items[j - 1].needsLeader = true;
                            }
                        }
                    }
                    if (items[0].y2 < 10) {
                        items[0].y2 = 10;
                    }

                    ctx.font         = (dense ? '600 10px' : '600 11px') + ' system-ui, -apple-system, sans-serif';
                    ctx.textBaseline = 'middle';

                    items.forEach(function (item) {
                        var x3 = item.x2 + (item.isRight ? 10 : -10);

                        if (item.needsLeader) {
                            ctx.beginPath();
                            ctx.moveTo(item.x1, item.y1);
                            ctx.lineTo(item.x2, item.y2);
                            ctx.lineTo(x3, item.y2);
                            ctx.strokeStyle = '#334155';
                            ctx.lineWidth   = 0.9;
                            ctx.stroke();
                        }

                        var textX = item.needsLeader
                            ? (x3 + (item.isRight ? 4 : -4))
                            : (item.x2 + (item.isRight ? 2 : -2));

                        ctx.fillStyle = '#0f172a';
                        ctx.textAlign = item.isRight ? 'left' : 'right';
                        ctx.fillText(item.text, textX, item.y2);
                    });
                }

                drawSide(rightItems);
                drawSide(leftItems);

                ctx.restore();
            }
        };

        sessionPie = new Chart(canvas, {
            type: 'pie',
            data: {
                labels: labels,
                datasets: [{
                    data: values,
                    backgroundColor: colors,
                    borderColor: '#ffffff',
                    borderWidth: 2,
                    hoverOffset: 8
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                layout: {
                    padding: { top: 26, bottom: 26, left: 215, right: 215 }
                },
                onHover: function (event, elements) {
                    if (elements && elements.length > 0) {
                        var idx = elements[0].index;
                        if (slice[idx]) updateSpotlight(slice[idx], true);
                    } else if (slice.length) {
                        updateSpotlight(slice[slice.length - 1], false);
                    }
                },
                onClick: function (event, elements) {
                    if (!elements || !elements.length) return;
                    var sess = slice[elements[0].index];
                    if (sess && sess.view_key && profileViews[sess.view_key]) {
                        $('#profileSessionSelect').val(sess.view_key);
                        renderProfile(sess.view_key);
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
                                var idx = items[0].dataIndex;
                                var s = slice[idx];
                                return s ? (s.label + ' · ' + s.date) : '';
                            },
                            label: function (context) {
                                var s = slice[context.dataIndex];
                                if (!s) return '';
                                var lines = [' Score: ' + s.score + ' / ' + maxScore];
                                if (s.meta) {
                                    lines.push(' Details: ' + s.meta);
                                }
                                return lines;
                            }
                        }
                    }
                }
            },
            plugins: [sessionPieLabelsPlugin]
        });
    }

    $(document).on('click', '.js-range-btn', function () {
        $('.js-range-btn').removeClass('is-active');
        $(this).addClass('is-active');
        currentRange = String($(this).data('range'));
        renderSessionPie();
    });

    renderSessionPie();

    window.addEventListener('beforeprint', function () {
        if (profileChart) { profileChart.resize(360, 215); profileChart.update('none'); }
        if (sessionPie)   { sessionPie.resize(660, 265);   sessionPie.update('none'); }
    });
    window.addEventListener('afterprint', function () {
        if (profileChart) { profileChart.resize(); profileChart.update('none'); }
        if (sessionPie)   { sessionPie.resize();   sessionPie.update('none'); }
    });
});
</script>
<?php require 'layout/footer.php'; ?>
