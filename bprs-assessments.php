<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
ob_start();

require 'config.php';
require 'assessment-demographics.php';
require 'assessment-session.php';

// URL patient_id & LMS lock detection
$url_patient_raw = $_GET['patient_id'] ?? ($_POST['url_patient_id'] ?? 0);
$url_patient_id = filter_var($url_patient_raw, FILTER_VALIDATE_INT);
$url_patient_id = ($url_patient_id === false || $url_patient_id < 1) ? 0 : (int) $url_patient_id;
$is_patient_locked = $url_patient_id > 0;

$session_role = (int) ($_SESSION['role'] ?? 0);
$is_patient_view = ($session_role === 2);
$is_authorized = isset($_SESSION['user_login']) && (
    $session_role === 1 ||
    ($is_patient_locked && $session_role === 2)
);

if (!$is_authorized) {
    header('Location: login.php');
    exit;
}

$page_title = 'BPRS Assessment - Vimhans Academic';
$bprs_items = [
    1 => [
        'field' => 'q1_somatic_concern',
        'title' => '1. SOMATIC CONCERN',
        'desc' => 'Degree of concern over present bodily health. Rate the degree to which physical health is perceived as a problem by the patient, whether complaints have a realistic basis or not.',
    ],
    2 => [
        'field' => 'q2_anxiety',
        'title' => '2. ANXIETY',
        'desc' => "Worry, fear, or over-concern for present or future. Rate solely on the basis of verbal report of patient's own subjective experiences. Do not infer anxiety from physical signs or from neurotic defense mechanisms.",
    ],
    3 => [
        'field' => 'q3_emotional_withdrawal',
        'title' => '3. EMOTIONAL WITHDRAWAL',
        'desc' => 'Deficiency in relating to the interviewer and to the interviewer situation. Rate only the degree to which the patient gives the impression of failing to be in emotional contact with other people in the interview situation.',
    ],
    4 => [
        'field' => 'q4_conceptual_disorganization',
        'title' => '4. CONCEPTUAL DISORGANIZATION',
        'desc' => "Degree to which the thought processes are confused, disconnected, or disorganized. Rate on the basis of integration of the verbal products of the patient; do not rate on the basis of the patient's subjective impression of their own level of functioning.",
    ],
    5 => [
        'field' => 'q5_guilt_feelings',
        'title' => '5. GUILT FEELINGS',
        'desc' => "Over-concern or remorse for past behavior. Rate on the basis of the patient's subjective experiences of guilt as evidenced by verbal report with appropriate affect; do not infer guilt feelings from depression, anxiety or neurotic defenses.",
    ],
    6 => [
        'field' => 'q6_tension',
        'title' => '6. TENSION',
        'desc' => 'Physical and motor manifestations of tension (nervousness) and heightened activation level. Tension should be rated solely on the basis of physical signs and motor behavior, and not on subjective experiences of tension reported by the patient.',
    ],
    7 => [
        'field' => 'q7_mannerisms_posturing',
        'title' => '7. MANNERISMS AND POSTURING',
        'desc' => 'Unusual and unnatural motor behavior, the type of motor behavior which causes certain mental patients to stand out in a crowd of normal people. Rate only abnormality of movements; do not rate simple heightened motor activity here.',
    ],
    8 => [
        'field' => 'q8_grandiosity',
        'title' => '8. GRANDIOSITY',
        'desc' => "Exaggerated self-opinion, conviction of unusual ability or powers. Rate only on the basis of the patient's statements about themself or self-in-relation-to-others, not on the basis of their demeanor in the interview situation.",
    ],
    9 => [
        'field' => 'q9_depressive_mood',
        'title' => '9. DEPRESSIVE MOOD',
        'desc' => 'Despondency in mood, sadness. Rate only degree of despondency; do not rate on the basis of inferences concerning depression based upon general retardation and somatic complaints.',
    ],
    10 => [
        'field' => 'q10_hostility',
        'title' => '10. HOSTILITY',
        'desc' => 'Animosity, contempt, belligerence, disdain for other people outside the interview situation. Rate solely on the basis of verbal report of feelings and actions toward others; do not infer hostility from neurotic defenses, anxiety, or somatic complaints. Rate attitude toward interviewer under uncooperativeness.',
    ],
    11 => [
        'field' => 'q11_suspiciousness',
        'title' => '11. SUSPICIOUSNESS',
        'desc' => 'Belief (delusional or otherwise) that others have now, or have had in the past, malicious or discriminatory intent toward the patient. On the basis of verbal report, rate only those suspicions which are currently held whether they concern past or present circumstances.',
    ],
    12 => [
        'field' => 'q12_hallucinatory_behavior',
        'title' => '12. HALLUCINATORY BEHAVIOR',
        'desc' => 'Perceptions without normal external stimulus correspondence. Rate only experiences reported to have occurred within the last week and described as distinctly different from the thought and imagery processes of normal people.',
    ],
    13 => [
        'field' => 'q13_motor_retardation',
        'title' => '13. MOTOR RETARDATION',
        'desc' => "Reduction in energy level evidenced in slowed movements. Rate on the basis of observed behavior of the patient only; do not rate on the basis of the patient's subjective impression of their own energy level.",
    ],
    14 => [
        'field' => 'q14_uncooperativeness',
        'title' => '14. UNCOOPERATIVENESS',
        'desc' => "Evidence of resistance, unfriendliness, resentment, and lack of readiness to cooperate with the interviewer. Rate only on the basis of the patient's attitude and responses to the interviewer and interview situation; do not rate on reported resentment or uncooperativeness outside the interview.",
    ],
    15 => [
        'field' => 'q15_unusual_thought_content',
        'title' => '15. UNUSUAL THOUGHT CONTENT',
        'desc' => 'Unusual, odd, strange or bizarre thought content. Rate here the degree of unusualness, not the degree of disorganization of thought processes.',
    ],
    16 => [
        'field' => 'q16_blunted_affect',
        'title' => '16. BLUNTED AFFECT',
        'desc' => 'Reduced emotional tone, apparent lack of normal feeling or involvement.',
    ],
    17 => [
        'field' => 'q17_excitement',
        'title' => '17. EXCITEMENT',
        'desc' => 'Heightened emotional tone, agitation, increased reactivity.',
    ],
    18 => [
        'field' => 'q18_disorientation',
        'title' => '18. DISORIENTATION',
        'desc' => 'Confusion or lack of proper association for person, place or time.',
    ],
];
$rating_scale = [
    0 => 'Not Assessed',
    1 => 'Not Present',
    2 => 'Very Mild',
    3 => 'Mild',
    4 => 'Moderate',
    5 => 'Moderately Severe',
    6 => 'Severe',
    7 => 'Extremely Severe',
];
$patients = [];
$success_msg = '';
$error_msg = '';
$score_errors = [];
$submitted_scores = is_array($_POST['scores'] ?? null) ? $_POST['scores'] : [];

$assignment_id = filter_var($_POST['assignment_id'] ?? ($_GET['assignment_id'] ?? 0), FILTER_VALIDATE_INT);
$assignment_id = ($assignment_id === false || $assignment_id < 1) ? 0 : (int) $assignment_id;
$lms_course_id = filter_var($_POST['course_id'] ?? ($_GET['course_id'] ?? 0), FILTER_VALIDATE_INT);
$lms_course_id = ($lms_course_id === false || $lms_course_id < 1) ? 0 : (int) $lms_course_id;
$lms_lesson_id = filter_var($_POST['lesson_id'] ?? ($_GET['lesson_id'] ?? 0), FILTER_VALIDATE_INT);
$lms_lesson_id = ($lms_lesson_id === false || $lms_lesson_id < 1) ? 0 : (int) $lms_lesson_id;

// Capture return URL (where the form was opened from)
$return_url = trim((string) ($_POST['return_url'] ?? ($_GET['return_url'] ?? '')));
if ($return_url === '' && !empty($_SERVER['HTTP_REFERER'])) {
    $referer = (string) $_SERVER['HTTP_REFERER'];
    if (stripos($referer, 'bprs-assessments.php') === false) {
        $return_url = $referer;
    }
}

$form_patient_input = $is_patient_locked ? $url_patient_id : ($_POST['patient_id'] ?? '');
$form_patient_id = is_string($form_patient_input) || is_int($form_patient_input)
    ? filter_var($form_patient_input, FILTER_VALIDATE_INT)
    : false;
$form_patient_id = ($form_patient_id === false || $form_patient_id < 1) ? 0 : (int) $form_patient_id;

$form_date_input = $_POST['assessment_date'] ?? date('Y-m-d');
$form_date = is_string($form_date_input) ? $form_date_input : date('Y-m-d');
$form_notes_input = $_POST['clinical_notes'] ?? '';
$form_notes = is_string($form_notes_input) ? $form_notes_input : '';
$clinician_name = trim((string) ($_SESSION['name'] ?? ''));
$demographics = assessment_demographics_normalize($_POST['demographics'] ?? []);
$demographics['date'] = $demographics['date'] ?: $form_date;

if (!isset($_SESSION['bprs_csrf_token'])) {
    $_SESSION['bprs_csrf_token'] = bin2hex(random_bytes(32));
}

// Check if showing LMS submission confirmation view
$show_submitted_view = false;
$submitted_info = null;
if (isset($_GET['submitted']) && $_GET['submitted'] === '1' && !empty($_SESSION['bprs_lms_submitted'])) {
    $show_submitted_view = true;
    $submitted_info = $_SESSION['bprs_lms_submitted'];
    unset($_SESSION['bprs_lms_submitted']);
}

$schema_sql = "CREATE TABLE IF NOT EXISTS bprs_assessments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    patient_id INT NOT NULL,
    clinician_id INT NOT NULL,
    assessment_date DATE NOT NULL,
    total_score SMALLINT UNSIGNED NOT NULL,
    score_data LONGTEXT NOT NULL,
    clinical_notes TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_bprs_patient_date (patient_id, assessment_date),
    INDEX idx_bprs_clinician (clinician_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
$schema_ready = $conn->query($schema_sql);

if (!$schema_ready) {
    error_log('BPRS table initialization failed: ' . $conn->error);
    $error_msg = 'The BPRS assessment table could not be initialized. Please contact the system administrator.';
}

if ($schema_ready) {
    $schema_ready = assessment_session_ensure_schema($conn, 'bprs_assessments');
    if (!$schema_ready) {
        $error_msg = 'The session number could not be prepared. Please contact the system administrator.';
    }
    $patient_result = $conn->query(
        "SELECT id, first_name, last_name, email FROM users WHERE role_id = 2 AND patient_id = " . PATIENT_SCOPE_ID . " ORDER BY first_name, last_name"
    );
    if ($patient_result) {
        while ($patient = $patient_result->fetch_assoc()) {
            $patients[] = $patient;
        }
    } else {
        error_log('BPRS patient list query failed: ' . $conn->error);
        $error_msg = 'The patient list could not be loaded. Please contact the system administrator.';
    }

    $bprs_extra_columns = [
        'demographic_data' => "ALTER TABLE bprs_assessments ADD COLUMN demographic_data LONGTEXT NULL AFTER clinical_notes",
        'assignment_id'    => "ALTER TABLE bprs_assessments ADD COLUMN assignment_id INT NULL AFTER demographic_data",
        'course_id'        => "ALTER TABLE bprs_assessments ADD COLUMN course_id INT NULL AFTER assignment_id",
        'lesson_id'        => "ALTER TABLE bprs_assessments ADD COLUMN lesson_id INT NULL AFTER course_id",
        'filled_by_type'   => "ALTER TABLE bprs_assessments ADD COLUMN filled_by_type VARCHAR(20) NOT NULL DEFAULT 'clinician' AFTER lesson_id",
    ];
    foreach ($bprs_extra_columns as $col_name => $alter_sql) {
        $col_check = $conn->query("SHOW COLUMNS FROM bprs_assessments LIKE '" . $conn->real_escape_string($col_name) . "'");
        if ($col_check && $col_check->num_rows === 0) {
            $conn->query($alter_sql);
        }
    }
}
$session_number_preview = $schema_ready
    ? assessment_session_next_number($conn, 'bprs_assessments', $form_patient_id)
    : false;
$session_numbers_by_patient = $schema_ready
    ? assessment_session_next_numbers($conn, 'bprs_assessments')
    : [];
if (($session_number_preview === false || $session_numbers_by_patient === false) && $schema_ready) {
    $error_msg = 'The session number could not be prepared. Please contact the system administrator.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_bprs']) && $schema_ready) {
    $posted_token = $_POST['csrf_token'] ?? '';
    if (!is_string($posted_token) || !hash_equals($_SESSION['bprs_csrf_token'], $posted_token)) {
        $error_msg = 'Your form session expired. Reload the page and submit the assessment again.';
    } else {
        $patient_input = $is_patient_locked ? $url_patient_id : ($_POST['patient_id'] ?? null);
        $patient_id = is_string($patient_input) || is_int($patient_input)
            ? filter_var($patient_input, FILTER_VALIDATE_INT)
            : false;
        $assessment_date = $_POST['assessment_date'] ?? '';
        $notes_input = $_POST['clinical_notes'] ?? '';
        $clinical_notes = is_string($notes_input) ? trim($notes_input) : '';
        $scores = [];
        $total_score = 0;

        if ($patient_id === false || $patient_id === null || $patient_id < 1) {
            $error_msg = 'Please select a valid patient.';
        } elseif (!is_string($assessment_date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $assessment_date)) {
            $error_msg = 'Please enter a valid assessment date.';
        } else {
            [$year, $month, $day] = array_map('intval', explode('-', $assessment_date));
            if (!checkdate($month, $day, $year)) {
                $error_msg = 'Please enter a valid assessment date.';
            }
        }

        if ($error_msg === '' && !is_string($notes_input)) {
            $error_msg = 'Please enter valid clinical notes.';
        } elseif ($error_msg === '' && strlen($clinical_notes) > 5000) {
            $error_msg = 'Clinical notes must be 5,000 characters or fewer.';
        }

        $posted_scores = $_POST['scores'] ?? [];
        if (!is_array($posted_scores)) {
            $posted_scores = [];
        }
        foreach ($bprs_items as $item) {
            $field = $item['field'];
            $score_input = $posted_scores[$field] ?? null;
            $score = is_string($score_input) || is_int($score_input)
                ? filter_var($score_input, FILTER_VALIDATE_INT)
                : false;
            if ($score === false || $score === null || $score < 0 || $score > 7) {
                $score_errors[$field] = 'Please select a rating for this question.';
                continue;
            }
            $scores[$field] = $score;
            $total_score += $score;
        }
        if ($error_msg === '' && !empty($score_errors)) {
            $error_msg = 'Please select a rating for each highlighted question.';
        }

        if ($error_msg === '' && empty($score_errors)) {
            $patient_stmt = $conn->prepare(
                'SELECT id FROM users WHERE id = ? AND role_id = 2 AND patient_id = ' . PATIENT_SCOPE_ID . ' LIMIT 1'
            );
            if (!$patient_stmt) {
                error_log('BPRS patient validation prepare failed: ' . $conn->error);
                $error_msg = 'The selected patient could not be validated. Please try again.';
            } else {
                $patient_stmt->bind_param('i', $patient_id);
                $patient_stmt->execute();
                $patient_stmt->store_result();
                $patient_exists = $patient_stmt->num_rows === 1;
                $patient_stmt->close();

                if (!$patient_exists) {
                    $error_msg = 'The selected patient could not be found.';
                }
            }
        }

        if ($error_msg === '') {
            $demographics = assessment_demographics_normalize($_POST['demographics'] ?? []);
            $demographics['date'] = $demographics['date'] ?: $form_date;
            $demographics['filled_by'] = $demographics['filled_by'] ?: $clinician_name;
            $score_data = json_encode($scores);
            $clinician_id = (int) ($_SESSION['user_id'] ?? 0);
            $demographic_json = $is_patient_locked ? null : json_encode($demographics, JSON_UNESCAPED_UNICODE);
            $assignment_id_db = $assignment_id > 0 ? $assignment_id : null;
            $lms_course_id_db = $lms_course_id > 0 ? $lms_course_id : null;
            $lms_lesson_id_db = $lms_lesson_id > 0 ? $lms_lesson_id : null;
            $filled_by_type = ($session_role === 2) ? 'patient' : 'clinician';
            $session_number = assessment_session_next_number($conn, 'bprs_assessments', $patient_id);

            if ($session_number === false) {
                $error_msg = 'The session number could not be generated. Please try again.';
            } else {
                $insert_stmt = $conn->prepare(
                    'INSERT INTO bprs_assessments
                        (patient_id, session_number, clinician_id, assessment_date, total_score, score_data,
                         clinical_notes, demographic_data, assignment_id, course_id, lesson_id, filled_by_type)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                if (!$insert_stmt) {
                    error_log('BPRS insert prepare failed: ' . $conn->error);
                    $error_msg = 'The assessment could not be saved. Please try again.';
                } else {
                    $insert_stmt->bind_param(
                        'iiisisssiiis',
                        $patient_id,
                        $session_number,
                        $clinician_id,
                        $assessment_date,
                        $total_score,
                        $score_data,
                        $clinical_notes,
                        $demographic_json,
                        $assignment_id_db,
                        $lms_course_id_db,
                        $lms_lesson_id_db,
                        $filled_by_type
                    );
                    if ($insert_stmt->execute()) {
                        $saved_record_id = (int) $insert_stmt->insert_id;
                        $insert_stmt->close();
                        $_SESSION['bprs_saved_score'] = $total_score;
                        $_SESSION['bprs_csrf_token'] = bin2hex(random_bytes(32));

                        if ($is_patient_locked) {
                            if ($lms_lesson_id > 0) {
                                $prog_stmt = $conn->prepare(
                                    'UPDATE patient_progress
                                     SET status = 2, watch_percentage = 100, completed_at = NOW()
                                     WHERE patient_id = ? AND lesson_id = ?'
                                );
                                if ($prog_stmt) {
                                    $prog_stmt->bind_param('ii', $patient_id, $lms_lesson_id);
                                    $prog_stmt->execute();
                                    $prog_stmt->close();
                                }
                            }
                            $_SESSION['bprs_lms_submitted'] = [
                                'return_url' => $return_url,
                                'assessment_date' => $assessment_date,
                                'session_number' => $session_number,
                            ];
                            header('Location: bprs-assessments.php?submitted=1&patient_id=' . $patient_id);
                            exit;
                        }

                        header('Location: bprs-assessment-score.php?id=' . $saved_record_id);
                        exit;
                    }
                    error_log('BPRS insert failed: ' . $insert_stmt->error);
                    $insert_stmt->close();
                    $error_msg = 'The assessment could not be saved. Please try again.';
                }
            }
        }
    }
}

if (isset($_GET['saved']) && $_GET['saved'] === '1') {
    $saved_score = filter_var($_SESSION['bprs_saved_score'] ?? null, FILTER_VALIDATE_INT);
    $success_msg = 'BPRS assessment saved successfully. Total score: ' . ($saved_score === false ? '0' : $saved_score) . ' / 126.';
    unset($_SESSION['bprs_saved_score']);
}

function bprs_escape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

if ($is_patient_view):
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo bprs_escape($page_title); ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
</head>
<body class="bg-light patient-standalone-mode">
<?php
else:
    require 'layout/base.php';
endif;
?>

<style>
    :root {
        --teal-primary: #0f766e;
        --teal-hover: #115e59;
        --teal-light: #f0fdfa;
        --border-color: #e2e8f0;
        --text-main: #0f172a;
        --text-muted: #64748b;
    }
    .bprs-page { max-width: 1440px; margin: 0 auto; padding: 28px 20px 42px; }

    /* Hide sidebar and header/navbar when patient opens the form */
    body.patient-standalone-mode .sidebar,
    body.patient-standalone-mode .admin-sidebar,
    body.patient-standalone-mode .left-sidebar,
    body.patient-standalone-mode #sidebar,
    body.patient-standalone-mode #accordionSidebar,
    body.patient-standalone-mode .navbar,
    body.patient-standalone-mode .admin-navbar,
    body.patient-standalone-mode .topbar,
    body.patient-standalone-mode .main-header,
    body.patient-standalone-mode .sidebar-backdrop,
    body.patient-standalone-mode footer,
    body.patient-standalone-mode .admin-footer {
        display: none !important;
    }

    body.patient-standalone-mode .main-content,
    body.patient-standalone-mode .content-wrapper,
    body.patient-standalone-mode #content-wrapper,
    body.patient-standalone-mode .page-wrapper {
        margin: 0 !important;
        padding: 0 !important;
        width: 100% !important;
        max-width: 100% !important;
    }

    /* Locked Field Styling (Not-Allowed Cursor) */
    .is-locked-field,
    .is-locked-field *,
    .is-locked-field:disabled,
    .is-locked-field + .select2-container,
    .is-locked-field + .select2-container .select2-selection,
    .is-locked-field + .select2-container .select2-selection__rendered {
        cursor: not-allowed !important;
        user-select: none;
    }
    .is-locked-field:not(.session-lock-wrap),
    .is-locked-field:disabled {
        background-color: #f1f5f9 !important;
        color: #475569 !important;
        opacity: 0.9;
    }

    /* Submitted Confirmation Card */
    .bprs-submitted-card {
        max-width: 620px;
        margin: 48px auto;
        background: #fff;
        border: 1px solid var(--border-color);
        border-top: 4px solid var(--teal-primary);
        border-radius: 16px;
        padding: 40px 32px;
        text-align: center;
        box-shadow: 0 4px 20px -2px rgba(15, 23, 42, 0.06);
    }
    .bprs-submitted-icon {
        width: 72px;
        height: 72px;
        margin: 0 auto 20px;
        border-radius: 50%;
        background: #dcfce7;
        color: #15803d;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 34px;
    }
    .bprs-submitted-card h2 { margin: 0 0 10px; font-size: 22px; font-weight: 800; color: var(--text-main); }
    .bprs-submitted-card p { margin: 0 0 26px; color: var(--text-muted); font-size: 14px; line-height: 1.6; }

    /* Header Card */
    .bprs-header-card { position: sticky; top: 72px; z-index: 25; display: flex; justify-content: space-between; align-items: center; gap: 20px; margin-bottom: 24px; padding: 20px 24px; border-radius: 12px; background: #fff; border: 1px solid var(--border-color); box-shadow: 0 2px 8px rgba(0,0,0,.03); }
    .bprs-header-card h1 { margin: 0 0 4px; color: var(--teal-primary); font-size: 20px; font-weight: 800; }
    .bprs-header-card p { margin: 0; color: var(--text-muted); font-size: 12px; }
    .bprs-header-score { min-width: 120px; padding: 8px 14px; border: 1px solid var(--border-color); border-radius: 8px; background: var(--teal-light); text-align: center; }
    .bprs-header-score small { display: block; color: var(--text-muted); font-size: 10px; font-weight: 700; text-transform: uppercase; }
    .bprs-header-score strong { font-size: 22px; color: var(--teal-primary); }

    /* Toast Notifications */
    .bprs-toast { position: fixed; top: 14px; right: 16px; z-index: 1100; display: flex; width: min(360px, calc(100vw - 32px)); align-items: center; gap: 13px; overflow: hidden; padding: 12px 16px; border-radius: 6px; color: #fff; box-shadow: 0 4px 12px rgba(15,23,42,.2); opacity: 1; transform: translateY(0); transition: opacity .25s ease, transform .25s ease; }
    .bprs-toast-success { background: #0f766e; }
    .bprs-toast-error { background: #dc3545; }
    .bprs-toast.is-hiding { opacity: 0; transform: translateY(-8px); }
    .bprs-toast-icon { display: grid; width: 36px; height: 36px; flex: 0 0 auto; place-items: center; border: 3px solid rgba(255,255,255,.9); border-radius: 50%; font-size: 16px; }
    .bprs-toast-copy { min-width: 0; }
    .bprs-toast-title { margin-right: 8px; font-size: 15px; font-weight: 800; }
    .bprs-toast-message { font-size: 12.5px; }
    .bprs-toast-progress { position: absolute; right: 0; bottom: 0; left: 0; height: 3px; background: rgba(255,255,255,.35); transform: scaleX(0); transform-origin: left; animation: bprs-toast-progress 3s linear forwards; }
    @keyframes bprs-toast-progress { to { transform: scaleX(1); } }

    /* Scale Legend */
    .bprs-scale-legend { position: sticky; top: 10px; z-index: 20; margin-bottom: 24px; padding: 14px 18px; border: 1px solid var(--border-color); border-left: 4px solid var(--teal-primary); border-radius: 10px; background: #fff; box-shadow: 0 2px 6px rgba(0,0,0,.02); }
    .bprs-scale-legend-title { margin-bottom: 8px; color: var(--text-main); font-size: 11px; font-weight: 800; letter-spacing: .04em; text-transform: uppercase; }
    .bprs-scale-badges { display: flex; flex-wrap: wrap; gap: 6px; }
    .bprs-scale-badge { display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px; border: 1px solid var(--border-color); border-radius: 16px; background: #f8fafc; color: var(--text-main); font-size: 11px; font-weight: 600; }
    .bprs-scale-badge b { display: inline-grid; width: 18px; height: 18px; place-items: center; border-radius: 50%; background: var(--teal-primary); color: #fff; font-size: 9.5px; }

    /* Metadata Card */
    .patient-info-card { margin-bottom: 24px; padding: 20px; border: 1px solid var(--border-color); border-radius: 12px; background: #fff; box-shadow: 0 2px 6px rgba(0,0,0,.02); }
    .patient-info-card .form-label { margin-bottom: 6px; color: var(--text-muted); font-size: 11px; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; }
    .patient-info-card .form-control, .patient-info-card .form-select { min-height: 40px; padding: 8px 12px; border-color: var(--border-color); border-radius: 8px; font-size: 13px; }
    .patient-info-card .form-control:focus, .patient-info-card .form-select:focus { border-color: var(--teal-primary); box-shadow: 0 0 0 3px rgba(15,118,110,.12); }

    /* Unified Questions Card container */
    .unified-questions-card { border: 1px solid var(--border-color); border-radius: 12px; background: #fff; box-shadow: 0 2px 6px rgba(0,0,0,.02); overflow: hidden; margin-bottom: 24px; }
    .unified-questions-header { padding: 16px 20px; border-bottom: 1px solid var(--border-color); background: #f8fafc; color: var(--text-main); font-weight: 800; font-size: 13px; text-transform: uppercase; letter-spacing: .03em; }

    /* Individual Question Row inside Unified Card */
    .symptom-row { padding: 20px; border-bottom: 1px solid var(--border-color); transition: background .15s ease; }
    .symptom-row:last-child { border-bottom: none; }
    .symptom-row.rated-active { background: var(--teal-light); }
    .symptom-row.has-score-error { background: #fef2f2; border-left: 4px solid #dc3545; }

    .symptom-title { display: flex; align-items: flex-start; justify-content: space-between; gap: 8px; margin-bottom: 6px; color: var(--text-main); font-size: 13px; font-weight: 800; }
    .symptom-title-text { line-height: 1.4; }
    .selected-score-pill { flex: 0 0 auto; padding: 3px 8px; border-radius: 6px; background: #e2e8f0; color: var(--text-main); font-size: 10px; font-weight: 800; white-space: nowrap; }
    .symptom-row.rated-active .selected-score-pill { background: #ccfbf1; color: var(--teal-primary); }
    .symptom-desc { margin-bottom: 12px; color: var(--text-muted); font-size: 12px; line-height: 1.5; }

    /* Exactly 4 Options per Row */
    .checkbox-scale-group { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 8px; padding: 8px; border: 1px solid var(--border-color); border-radius: 8px; background: #f8fafc; }
    .score-checkbox-item { position: relative; display: flex; min-width: 0; min-height: 36px; align-items: center; padding: 5px 8px; border: 1px solid var(--border-color); border-radius: 6px; background: #fff; cursor: pointer; user-select: none; transition: background .15s ease, border-color .15s ease; }
    .score-checkbox-item:hover { border-color: var(--teal-primary); background: #f0fdfa; }
    .score-checkbox-item input { width: 14px; height: 14px; flex: 0 0 auto; margin: 0 6px 0 0; accent-color: var(--teal-primary); cursor: pointer; }
    .score-checkbox-item .score-num { margin-right: 4px; color: var(--text-main); font-size: 11.5px; font-weight: 800; }
    .score-checkbox-item .score-text { overflow: hidden; color: var(--text-muted); font-size: 11px; line-height: 1.15; text-overflow: ellipsis; white-space: nowrap; }
    .score-checkbox-item.active-check { border-color: var(--teal-primary); background: #ccfbf1; box-shadow: 0 0 0 1px var(--teal-primary); }
    .score-checkbox-item.active-check .score-num, .score-checkbox-item.active-check .score-text { color: #134e4a; font-weight: 700; }

    .score-question-error { display: none; margin: 6px 0 0; color: #dc3545; font-size: 11px; font-weight: 700; }
    .symptom-row.has-score-error .score-question-error { display: block; }

    /* Footer Action Bar */
    .bprs-footer-bar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 15px; margin-top: 24px; padding: 18px 24px; border: 1px solid var(--border-color); border-radius: 12px; background: #fff; box-shadow: 0 2px 6px rgba(0,0,0,.02); }
    .total-score-box { display: flex; align-items: center; gap: 14px; }
    .total-score-number { min-width: 72px; padding: 6px 12px; border: 1px solid var(--border-color); border-radius: 8px; background: var(--teal-light); color: var(--teal-primary); font-size: 24px; font-weight: 800; text-align: center; }
    .bprs-save-button { border-color: var(--teal-primary) !important; background: var(--teal-primary) !important; }
    .bprs-save-button:hover { border-color: var(--teal-hover) !important; background: var(--teal-hover) !important; }

    .bprs-disclaimer { margin: 16px 0 0; padding: 0 4px; color: var(--text-muted); font-size: 11px; line-height: 1.5; }

    @media (max-width: 991.98px) { .checkbox-scale-group { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    @media (max-width: 575.98px) { .bprs-page { padding: 16px 10px 24px; } .bprs-header-card { flex-direction: column; align-items: flex-start; padding: 16px; } .bprs-header-score { width: 100%; text-align: left; } .bprs-scale-legend { position: static; } .patient-info-card { padding: 16px; } .bprs-footer-bar { flex-direction: column; align-items: stretch; padding: 16px; } .bprs-footer-bar .action-buttons { display: grid !important; grid-template-columns: 1fr; width: 100%; } .checkbox-scale-group { grid-template-columns: 1fr; } }
</style>

<div class="container-fluid py-4 px-3 px-md-4">
    <div class="bprs-page">
        <?php if ($show_submitted_view): ?>
            <?php $back_href = !empty($submitted_info['return_url']) ? $submitted_info['return_url'] : ''; ?>
            <div class="bprs-submitted-card">
                <div class="bprs-submitted-icon">
                    <i class="fa-solid fa-check"></i>
                </div>
                <h2>BPRS Assessment Submitted Successfully!</h2>
                <p>
                    Your BPRS assessment form has been recorded successfully.
                    <?php if (!empty($submitted_info['session_number'])): ?>
                        <br><strong>Session #<?php echo (int) $submitted_info['session_number']; ?></strong>
                    <?php endif; ?>
                </p>
                <?php if ($back_href !== ''): ?>
                    <a href="<?php echo bprs_escape($back_href); ?>" class="btn btn-primary bprs-save-button px-4 py-2 fw-bold">
                        <i class="fa-solid fa-arrow-left me-1"></i> Back to Previous Page
                    </a>
                <?php else: ?>
                    <button type="button" onclick="window.history.go(-2);" class="btn btn-primary bprs-save-button px-4 py-2 fw-bold">
                        <i class="fa-solid fa-arrow-left me-1"></i> Back to Previous Page
                    </button>
                <?php endif; ?>
            </div>
        <?php else: ?>
        <?php if ($success_msg !== ''): ?>
            <div class="bprs-toast bprs-toast-success" role="status"><span class="bprs-toast-icon"><i class="fa-solid fa-check"></i></span><span class="bprs-toast-copy"><strong class="bprs-toast-title">Success!</strong><span class="bprs-toast-message"><?php echo bprs_escape($success_msg); ?></span></span></div>
        <?php endif; ?>
        <?php if ($error_msg !== ''): ?>
            <div class="bprs-toast bprs-toast-error" role="alert"><span class="bprs-toast-icon"><i class="fa-solid fa-triangle-exclamation"></i></span><span class="bprs-toast-copy"><strong class="bprs-toast-title">Error!</strong><span class="bprs-toast-message"><?php echo bprs_escape($error_msg); ?></span></span></div>
        <?php endif; ?>

        <div class="bprs-header-card">
            <div>
                <span class="badge mb-1 px-2 py-1" style="background:var(--teal-light);color:var(--teal-primary);border:1px solid #ccfbf1;">Clinical Rating Scale</span>
                <h1>Brief Psychiatric Rating Scale (BPRS)</h1>
                <p>Select the rating that best describes the patient's condition for each item.</p>
            </div>
            <div class="d-flex align-items-center gap-3">
                <?php if ($is_patient_locked && $return_url !== ''): ?>
                    <a href="<?php echo bprs_escape($return_url); ?>" class="btn btn-outline-secondary btn-sm fw-bold">
                        <i class="fa-solid fa-arrow-left me-1"></i> Back
                    </a>
                <?php endif; ?>
                <div class="bprs-header-score"><small>Live Total</small><strong id="headerLiveScore">0</strong><span>/126</span></div>
            </div>
        </div>

        <div class="bprs-scale-legend">
            <div class="bprs-scale-legend-title">Rating scale key</div>
            <div class="bprs-scale-badges">
                <?php foreach ($rating_scale as $num => $label): ?>
                    <span class="bprs-scale-badge"><b><?php echo (int) $num; ?></b><?php echo bprs_escape($label); ?></span>
                <?php endforeach; ?>
            </div>
        </div>

        <?php
        $bprs_action_params = array_filter([
            'patient_id' => $is_patient_locked ? $url_patient_id : null,
            'assignment_id' => $assignment_id > 0 ? $assignment_id : null,
            'course_id' => $lms_course_id > 0 ? $lms_course_id : null,
            'lesson_id' => $lms_lesson_id > 0 ? $lms_lesson_id : null,
        ]);
        $bprs_form_action = 'bprs-assessments.php' . (!empty($bprs_action_params) ? '?' . http_build_query($bprs_action_params) : '');
        ?>
        <form action="<?php echo bprs_escape($bprs_form_action); ?>" method="post" id="bprsForm" novalidate>
            <input type="hidden" name="csrf_token" value="<?php echo bprs_escape($_SESSION['bprs_csrf_token']); ?>">
            <?php if ($is_patient_locked): ?>
                <input type="hidden" name="url_patient_id" value="<?php echo (int) $url_patient_id; ?>">
                <input type="hidden" name="patient_id" value="<?php echo (int) $form_patient_id; ?>">
                <input type="hidden" name="assessment_date" value="<?php echo bprs_escape($form_date); ?>">
                <input type="hidden" name="assignment_id" value="<?php echo (int) $assignment_id; ?>">
                <input type="hidden" name="course_id" value="<?php echo (int) $lms_course_id; ?>">
                <input type="hidden" name="lesson_id" value="<?php echo (int) $lms_lesson_id; ?>">
                <input type="hidden" name="return_url" value="<?php echo bprs_escape($return_url); ?>">
            <?php endif; ?>

            <section class="patient-info-card" aria-label="Assessment details">
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label" for="patient_id">Client name <span class="text-danger">*</span></label>
                        <select id="patient_id" <?php echo $is_patient_locked ? 'disabled title="Patient is locked from link"' : 'name="patient_id"'; ?> class="form-select<?php echo $is_patient_locked ? ' is-locked-field' : ''; ?>" data-placeholder="-- Search & Select Patient --" required>
                            <option value="">Select a patient</option>
                            <?php foreach ($patients as $patient): ?>
                                <?php $patient_name = trim(($patient['first_name'] ?? '') . ' ' . ($patient['last_name'] ?? '')) ?: ($patient['email'] ?? 'Patient'); ?>
                                <option value="<?php echo (int) $patient['id']; ?>" <?php echo $form_patient_id === (int) $patient['id'] ? 'selected' : ''; ?>><?php echo bprs_escape($patient_name); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="assessment_date">Date <span class="text-danger">*</span></label>
                        <input type="date" id="assessment_date" <?php echo $is_patient_locked ? 'disabled' : 'name="assessment_date"'; ?> class="form-control<?php echo $is_patient_locked ? ' is-locked-field' : ''; ?>" value="<?php echo bprs_escape($form_date); ?>" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="clinician_name">Clinician</label>
                        <input type="text" id="clinician_name" class="form-control bg-light<?php echo $is_patient_locked ? ' is-locked-field' : ''; ?>" value="<?php echo bprs_escape($clinician_name); ?>" readonly <?php echo $is_patient_locked ? 'disabled' : ''; ?>>
                    </div>
                    <div class="col-md-4<?php echo $is_patient_locked ? ' session-lock-wrap is-locked-field' : ''; ?>">
                        <?php echo assessment_session_field($session_number_preview, 'bprs_session_number'); ?>
                    </div>
                    <?php echo assessment_session_bind_patient_select('patient_id', 'bprs_session_number', $session_numbers_by_patient); ?>
                </div>

                <?php if (!$is_patient_locked): ?>
                    <?php $demographics['date'] = $demographics['date'] ?: $form_date; $demographics['filled_by'] = $demographics['filled_by'] ?: $clinician_name; echo assessment_demographics_html('demographics', $demographics, ['hide_fields' => ['date', 'client_name']]); ?>
                <?php endif; ?>
            </section>

            <div class="unified-questions-card">
                <div class="unified-questions-header">Assessment Questions (18 Items)</div>
                <?php foreach ($bprs_items as $item): ?>
                    <?php $field = $item['field']; ?>
                    <div class="symptom-row<?php echo !empty($score_errors[$field]) ? ' has-score-error' : ''; ?>">
                        <div class="symptom-title"><span class="symptom-title-text"><?php echo bprs_escape($item['title']); ?></span><span class="selected-score-pill" id="badge_<?php echo bprs_escape($field); ?>">Score: 0</span></div>
                        <p class="symptom-desc"><?php echo bprs_escape($item['desc']); ?></p>
                        <div class="checkbox-scale-group" data-field="<?php echo bprs_escape($field); ?>">
                            <?php foreach ($rating_scale as $score_val => $score_text): ?>
                                <?php $is_checked = isset($submitted_scores[$field]) && (string) $submitted_scores[$field] === (string) $score_val; ?>
                                <label class="score-checkbox-item<?php echo $is_checked ? ' active-check' : ''; ?>">
                                    <input type="radio" name="scores[<?php echo bprs_escape($field); ?>]" value="<?php echo (int) $score_val; ?>" <?php echo $is_checked ? 'checked' : ''; ?> required>
                                    <span class="score-num"><?php echo (int) $score_val; ?></span><span class="score-text"><?php echo bprs_escape($score_text); ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <p class="score-question-error" role="alert"><?php echo bprs_escape($score_errors[$field] ?? ''); ?></p>
                    </div>
                <?php endforeach; ?>
            </div>

            <section class="patient-info-card mb-0">
                <label class="form-label" for="clinical_notes">Clinical Notes</label>
                <textarea id="clinical_notes" name="clinical_notes" class="form-control" rows="4" maxlength="5000"><?php echo bprs_escape($form_notes); ?></textarea>
            </section>

            <div class="bprs-footer-bar">
                <div class="total-score-box"><span><strong>Live Total</strong><br><small>Maximum 126</small></span><span class="total-score-number" id="footerLiveScore">0</span></div>
                <button type="submit" name="submit_bprs" value="1" class="btn btn-primary bprs-save-button">Save BPRS Assessment</button>
            </div>
        </form>
        <?php endif; ?>
    </div>
</div>

<?php if (!$show_submitted_view): ?>
<script>
(function () {
    const fields = <?php echo json_encode(array_values(array_column($bprs_items, 'field'))); ?>;
    function updateTotal() {
        let total = 0;
        fields.forEach(function (field) {
            const checked = document.querySelector('input[name="scores[' + field + ']"]:checked');
            const value = checked ? Number(checked.value) : 0;
            total += value;
            const badge = document.getElementById('badge_' + field);
            if (badge) badge.textContent = 'Score: ' + value;
            const group = document.querySelector('.checkbox-scale-group[data-field="' + field + '"]');
            if (group) {
                group.querySelectorAll('.score-checkbox-item').forEach(function (lbl) {
                    const inp = lbl.querySelector('input[type="radio"]');
                    lbl.classList.toggle('active-check', !!(inp && inp.checked));
                });
                const row = group.closest('.symptom-row');
                if (row) row.classList.toggle('rated-active', !!checked);
            }
        });
        document.getElementById('headerLiveScore').textContent = total;
        document.getElementById('footerLiveScore').textContent = total;
    }
    document.querySelectorAll('#bprsForm input[type="radio"]').forEach(function (input) { input.addEventListener('change', updateTotal); });
    updateTotal();
})();
</script>
<?php endif; ?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<?php
if ($is_patient_view):
?>
</body>
</html>
<?php
else:
    require 'layout/footer.php';
endif;
?>