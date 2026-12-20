<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
ob_start();

require 'config.php';
require 'assessment-demographics.php';
require 'assessment-session.php';
require_once 'assessment-token.php';
require_once 'includes/toast-helper.php';

$assessment_token = is_string($_GET['token'] ?? null) ? trim($_GET['token']) : '';
$token_assignment = null;
$is_token_mode = $assessment_token !== '';
$is_token_completed = false;
if ($is_token_mode) {
    $token_assignment = assessment_token_resolve($conn, $assessment_token, basename(__FILE__));
    $is_token_completed = ($token_assignment['status'] ?? '') === 'completed';
    if (!in_array($token_assignment['status'] ?? '', ['valid', 'completed'], true)) {
        http_response_code(($token_assignment['status'] ?? '') === 'error' ? 500 : 403);
        exit('This assessment link is invalid or unavailable.');
    }
    assessment_token_prevent_caching();
}

require_once __DIR__ . '/includes/auth-middleware.php';

// URL patient_id & LMS lock detection
$url_patient_raw = $is_token_mode
    ? $token_assignment['patient_id']
    : ($_GET['patient_id'] ?? ($_POST['url_patient_id'] ?? 0));
$url_patient_id = filter_var($url_patient_raw, FILTER_VALIDATE_INT);
$url_patient_id = ($url_patient_id === false || $url_patient_id < 1) ? 0 : (int) $url_patient_id;
$is_patient_locked = $url_patient_id > 0 || $is_token_mode;

$session_role = app_current_role_id();

// Security: Logged-in Patient (Role 2) can only submit for themselves
if (!$is_token_mode && $session_role === 2) {
    $url_patient_id = (int) ($_SESSION['user_id'] ?? 0);
    $is_patient_locked = true;
}

$is_patient_view = ($session_role === 2 || $is_token_mode);
if (!$is_token_mode) {
    app_require_roles($is_patient_locked ? [1, 2, 3] : [1, 3]);
}

$page_title = 'BPRS Assessment - Vimhans Academic';
$bprs_items = [
    1 => ['field' => 'q1_somatic_concern', 'title' => '1. SOMATIC CONCERN', 'desc' => 'Degree of concern over present bodily health. Rate the degree to which physical health is perceived as a problem by the patient, whether complaints have a realistic basis or not.'],
    2 => ['field' => 'q2_anxiety', 'title' => '2. ANXIETY', 'desc' => "Worry, fear, or over-concern for present or future. Rate solely on the basis of verbal report of patient's own subjective experiences. Do not infer anxiety from physical signs or from neurotic defense mechanisms."],
    3 => ['field' => 'q3_emotional_withdrawal', 'title' => '3. EMOTIONAL WITHDRAWAL', 'desc' => 'Deficiency in relating to the interviewer and to the interviewer situation. Rate only the degree to which the patient gives the impression of failing to be in emotional contact with other people in the interview situation.'],
    4 => ['field' => 'q4_conceptual_disorganization', 'title' => '4. CONCEPTUAL DISORGANIZATION', 'desc' => "Degree to which the thought processes are confused, disconnected, or disorganized. Rate on the basis of integration of the verbal products of the patient; do not rate on the basis of the patient's subjective impression of their own level of functioning."],
    5 => ['field' => 'q5_guilt_feelings', 'title' => '5. GUILT FEELINGS', 'desc' => "Over-concern or remorse for past behavior. Rate on the basis of the patient's subjective experiences of guilt as evidenced by verbal report with appropriate affect; do not infer guilt feelings from depression, anxiety or neurotic defenses."],
    6 => ['field' => 'q6_tension', 'title' => '6. TENSION', 'desc' => 'Physical and motor manifestations of tension (nervousness) and heightened activation level. Tension should be rated solely on the basis of physical signs and motor behavior, and not on subjective experiences of tension reported by the patient.'],
    7 => ['field' => 'q7_mannerisms_posturing', 'title' => '7. MANNERISMS AND POSTURING', 'desc' => 'Unusual and unnatural motor behavior, the type of motor behavior which causes certain mental patients to stand out in a crowd of normal people. Rate only abnormality of movements; do not rate simple heightened motor activity here.'],
    8 => ['field' => 'q8_grandiosity', 'title' => '8. GRANDIOSITY', 'desc' => "Exaggerated self-opinion, conviction of unusual ability or powers. Rate only on the basis of the patient's statements about themself or self-in-relation-to-others, not on the basis of their demeanor in the interview situation."],
    9 => ['field' => 'q9_depressive_mood', 'title' => '9. DEPRESSIVE MOOD', 'desc' => 'Despondency in mood, sadness. Rate only degree of despondency; do not rate on the basis of inferences concerning depression based upon general retardation and somatic complaints.'],
    10 => ['field' => 'q10_hostility', 'title' => '10. HOSTILITY', 'desc' => 'Animosity, contempt, belligerence, disdain for other people outside the interview situation. Rate solely on the basis of verbal report of feelings and actions toward others; do not infer hostility from neurotic defenses, anxiety, or somatic complaints. Rate attitude toward interviewer under uncooperativeness.'],
    11 => ['field' => 'q11_suspiciousness', 'title' => '11. SUSPICIOUSNESS', 'desc' => 'Belief (delusional or otherwise) that others have now, or have had in the past, malicious or discriminatory intent toward the patient. On the basis of verbal report, rate only those suspicions which are currently held whether they concern past or present circumstances.'],
    12 => ['field' => 'q12_hallucinatory_behavior', 'title' => '12. HALLUCINATORY BEHAVIOR', 'desc' => 'Perceptions without normal external stimulus correspondence. Rate only experiences reported to have occurred within the last week and described as distinctly different from the thought and imagery processes of normal people.'],
    13 => ['field' => 'q13_motor_retardation', 'title' => '13. MOTOR RETARDATION', 'desc' => "Reduction in energy level evidenced in slowed movements. Rate on the basis of observed behavior of the patient only; do not rate on the basis of the patient's subjective impression of their own energy level."],
    14 => ['field' => 'q14_uncooperativeness', 'title' => '14. UNCOOPERATIVENESS', 'desc' => "Evidence of resistance, unfriendliness, resentment, and lack of readiness to cooperate with the interviewer. Rate only on the basis of the patient's attitude and responses to the interviewer and interview situation; do not rate on reported resentment or uncooperativeness outside the interview."],
    15 => ['field' => 'q15_unusual_thought_content', 'title' => '15. UNUSUAL THOUGHT CONTENT', 'desc' => 'Unusual, odd, strange or bizarre thought content. Rate here the degree of unusualness, not the degree of disorganization of thought processes.'],
    16 => ['field' => 'q16_blunted_affect', 'title' => '16. BLUNTED AFFECT', 'desc' => 'Reduced emotional tone, apparent lack of normal feeling or involvement.'],
    17 => ['field' => 'q17_excitement', 'title' => '17. EXCITEMENT', 'desc' => 'Heightened emotional tone, agitation, increased reactivity.'],
    18 => ['field' => 'q18_disorientation', 'title' => '18. DISORIENTATION', 'desc' => 'Confusion or lack of proper association for person, place or time.'],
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
$locked_patient_name = 'Patient';
$success_msg = '';
$redirect_url = '';
$error_msg = '';
$score_errors = [];
$submitted_scores = is_array($_POST['scores'] ?? null) ? $_POST['scores'] : [];

$assignment_id = filter_var($_POST['assignment_id'] ?? ($_GET['assignment_id'] ?? 0), FILTER_VALIDATE_INT);
$assignment_id = ($assignment_id === false || $assignment_id < 1) ? 0 : (int) $assignment_id;
if ($is_token_mode) {
    $assignment_id = (int) $token_assignment['assignment_id'];
}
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
$token_success_message = $is_token_mode ? assessment_token_page_success_message($assessment_token, $is_token_completed) : '';
if ($token_success_message !== '') {
    $show_submitted_view = true;
    $submitted_info = ['message' => $token_success_message];
}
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

    if ($is_patient_locked) {
        // Privacy: Fetch only the single locked patient's name
        if ($form_patient_id > 0) {
            $lp_stmt = $conn->prepare(
                "SELECT first_name, last_name, email FROM users WHERE id = ? AND role_id = 2 AND patient_id = " . PATIENT_SCOPE_ID . " LIMIT 1"
            );
            if ($lp_stmt) {
                $lp_stmt->bind_param('i', $form_patient_id);
                if ($lp_stmt->execute()) {
                    $lp_row = $lp_stmt->get_result()->fetch_assoc();
                    if ($lp_row) {
                        $full = trim(($lp_row['first_name'] ?? '') . ' ' . (($lp_row['last_name'] ?? '.') === '.' ? '' : ($lp_row['last_name'] ?? '')));
                        $locked_patient_name = $full !== '' ? $full : ($lp_row['email'] ?? 'Patient');
                    }
                }
                $lp_stmt->close();
            }
        }
    } else {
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
$session_numbers_by_patient = ($schema_ready && !$is_patient_locked)
    ? assessment_session_next_numbers($conn, 'bprs_assessments')
    : [];
if (($session_number_preview === false || $session_numbers_by_patient === false) && $schema_ready) {
    $error_msg = 'The session number could not be prepared. Please contact the system administrator.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_bprs']) && $schema_ready && !$is_token_completed) {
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
            $clinician_id = ($is_token_mode || $session_role === 2) ? 0 : (int) ($_SESSION['user_id'] ?? 0);
            $demographic_json = $is_patient_locked ? null : json_encode($demographics, JSON_UNESCAPED_UNICODE);
            $assignment_id_db = $assignment_id > 0 ? $assignment_id : null;
            $lms_course_id_db = $lms_course_id > 0 ? $lms_course_id : null;
            $lms_lesson_id_db = $lms_lesson_id > 0 ? $lms_lesson_id : null;
            $filled_by_type = ($is_token_mode || $session_role === 2) ? 'patient' : 'clinician';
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

                        if ($is_token_mode) {
                            assessment_token_assignment_completed($conn, $assignment_id);
                            assessment_token_redirect_success($assessment_token, 'BPRS assessment submitted successfully.');
                        } elseif ($is_patient_locked) {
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
                            $success_msg = 'BPRS assessment submitted!';
                            $redirect_url = $return_url !== ''
                                ? $return_url
                                : 'bprs-assessments.php?submitted=1&patient_id=' . $patient_id;
                        } else {
                            $success_msg = 'BPRS assessment saved!';
                            $redirect_url = 'bprs-assessment-score.php?id=' . $saved_record_id;
                        }
                    } else {
                        error_log('BPRS insert failed: ' . $insert_stmt->error);
                        $insert_stmt->close();
                        $error_msg = 'The assessment could not be saved. Please try again.';
                    }
                }
            }
        }
    }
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
    <link rel="stylesheet" href="assets/css/common-toast.css">
    <link rel="stylesheet" href="assets/css/bprs-assessments.css">
    <?php if ($is_token_mode): ?>
    <script src="assets/js/assessment-token-once.js" defer></script>
    <?php endif; ?>
    <script src="assets/js/common-toast.js" defer></script>
</head>
<body class="bg-light patient-standalone-mode">
<?php
else:
    require 'layout/base.php';
    echo '<link rel="stylesheet" href="assets/css/bprs-assessments.css">';
endif;

// Render Common Toast on Success or Error
if ($success_msg !== '') {
    render_app_toast('success', $success_msg, $redirect_url, 2500);
}
if ($error_msg !== '') {
    render_app_toast('error', $error_msg, '', 3500);
}
?>

<div class="container-fluid py-3 px-2 px-md-4">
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
                <?php if ($is_token_mode): ?>
                    <p class="text-success fw-semibold"><?php echo bprs_escape($token_success_message); ?></p>
                <?php elseif ($back_href !== ''): ?>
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
        <?php if (!$is_token_mode): ?>
        <div class="bprs-header-card">
            <div>
                <div class="bprs-eyebrow">
                    <i class="fa-solid fa-notes-medical" aria-hidden="true"></i> Clinical Rating Scale
                </div>
                <h1>Brief Psychiatric Rating Scale (BPRS)</h1>
                <p>Answer each question carefully to proceed through the 18-item evaluation.</p>
            </div>
            <div class="d-flex align-items-center gap-3">
                <?php if ($is_patient_locked && $return_url !== ''): ?>
                    <a href="<?php echo bprs_escape($return_url); ?>" class="btn btn-outline-secondary btn-sm fw-bold">
                        <i class="fa-solid fa-arrow-left me-1"></i> Back
                    </a>
                <?php endif; ?>
                <div class="bprs-header-score">
                    <small>Live Total</small>
                    <strong id="headerLiveScore">0</strong><span>/126</span>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <?php
        $bprs_action_params = array_filter([
            'patient_id' => $is_patient_locked ? $url_patient_id : null,
            'assignment_id' => $assignment_id > 0 ? $assignment_id : null,
            'course_id' => $lms_course_id > 0 ? $lms_course_id : null,
            'lesson_id' => $lms_lesson_id > 0 ? $lms_lesson_id : null,
            'token' => $is_token_mode ? $assessment_token : null,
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
                        <?php if ($is_patient_locked): ?>
                            <div class="form-control bg-light is-locked-field"><?php echo bprs_escape($locked_patient_name); ?></div>
                        <?php else: ?>
                            <select id="patient_id" name="patient_id" class="form-select" data-placeholder="-- Search & Select Patient --" required>
                                <option value="">Select a patient</option>
                                <?php foreach ($patients as $patient): ?>
                                    <?php $patient_name = trim(($patient['first_name'] ?? '') . ' ' . ($patient['last_name'] ?? '')) ?: ($patient['email'] ?? 'Patient'); ?>
                                    <option value="<?php echo (int) $patient['id']; ?>" <?php echo $form_patient_id === (int) $patient['id'] ? 'selected' : ''; ?>><?php echo bprs_escape($patient_name); ?></option>
                                <?php endforeach; ?>
                            </select>
                        <?php endif; ?>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="assessment_date">Date <span class="text-danger">*</span></label>
                        <input type="date" id="assessment_date" <?php echo $is_patient_locked ? 'disabled' : 'name="assessment_date"'; ?> class="form-control<?php echo $is_patient_locked ? ' is-locked-field' : ''; ?>" value="<?php echo bprs_escape($form_date); ?>" required>
                    </div>
                    <?php if (!$is_patient_view): ?>
                    <div class="col-md-4">
                        <label class="form-label" for="clinician_name">Clinician</label>
                        <input type="text" id="clinician_name" class="form-control bg-light" value="<?php echo bprs_escape($clinician_name); ?>" readonly>
                    </div>
                    <?php endif; ?>
                    <div class="col-md-4<?php echo $is_patient_locked ? ' session-lock-wrap is-locked-field' : ''; ?>">
                        <?php echo assessment_session_field($session_number_preview, 'bprs_session_number'); ?>
                    </div>
                    <?php if (!$is_patient_locked): ?>
                        <?php echo assessment_session_bind_patient_select('patient_id', 'bprs_session_number', $session_numbers_by_patient); ?>
                    <?php endif; ?>
                </div>

                <?php if (!$is_patient_locked): ?>
                    <?php
                    $demographics['date'] = $demographics['date'] ?: $form_date;
                    $demographics['filled_by'] = $demographics['filled_by'] ?: $clinician_name;
                    echo assessment_demographics_html('demographics', $demographics, ['hide_fields' => ['date', 'client_name']]);
                    ?>
                <?php endif; ?>
            </section>

            <!-- One-Question-At-A-Time Wizard -->
            <div class="bprs-wizard-card" id="bprsWizardCard">
                <div class="bprs-wizard-top">
                    <div class="bprs-wizard-meta">
                        <span class="bprs-step-counter" id="bprsStepCounter">Question 1 of 18</span>
                        <span class="bprs-answered-count" id="bprsAnsweredCount">0 / 18 answered</span>
                    </div>
                    <div class="bprs-progress-track">
                        <div class="bprs-progress-fill" id="bprsProgressFill"></div>
                    </div>
                </div>

                <?php foreach ($bprs_items as $index => $item): ?>
                    <?php $field = $item['field']; ?>
                    <div class="bprs-step<?php echo !empty($score_errors[$field]) ? ' has-score-error' : ''; ?>"
                         data-step-type="question"
                         data-field="<?php echo bprs_escape($field); ?>"
                         <?php echo $index > 1 ? 'hidden' : ''; ?>>
                        <div class="bprs-question-head">
                            <h2 class="bprs-question-title"><?php echo bprs_escape($item['title']); ?></h2>
                            <span class="bprs-selected-pill" id="badge_<?php echo bprs_escape($field); ?>">Not selected</span>
                        </div>
                        <p class="bprs-question-desc"><?php echo bprs_escape($item['desc']); ?></p>

                        <div class="bprs-options-grid">
                            <?php foreach ($rating_scale as $score_val => $score_text): ?>
                                <?php $is_checked = isset($submitted_scores[$field]) && (string) $submitted_scores[$field] === (string) $score_val; ?>
                                <label class="score-option-card<?php echo $is_checked ? ' active-check' : ''; ?>">
                                    <input type="radio"
                                           name="scores[<?php echo bprs_escape($field); ?>]"
                                           value="<?php echo (int) $score_val; ?>"
                                           <?php echo $is_checked ? 'checked' : ''; ?>
                                           required>
                                    <span class="option-num-badge"><?php echo (int) $score_val; ?></span>
                                    <span class="option-label-text"><?php echo bprs_escape($score_text); ?></span>
                                    <i class="fa-solid fa-circle-check option-check-icon" aria-hidden="true"></i>
                                </label>
                            <?php endforeach; ?>
                        </div>

                        <div class="bprs-step-error" role="alert">
                            <?php echo bprs_escape($score_errors[$field] ?? 'Please select a rating for this question.'); ?>
                        </div>
                    </div>
                <?php endforeach; ?>

                <!-- Final Step: Clinical Notes & Submit -->
                <div class="bprs-step" data-step-type="summary" hidden>
                    <div class="bprs-final-summary">
                        <div>
                            <strong>All 18 Items Completed</strong>
                            <div class="small text-muted">Review your total score and add optional clinical notes below.</div>
                        </div>
                        <div class="bprs-final-score-pill">
                            <span id="finalLiveScore">0</span> <small class="fs-6 fw-normal text-muted">/ 126</small>
                        </div>
                    </div>

                    <div class="mb-2">
                        <label class="form-label fw-bold text-uppercase small text-muted" for="clinical_notes">Clinical Notes (Optional)</label>
                        <textarea id="clinical_notes" name="clinical_notes" class="form-control" rows="4" maxlength="5000" placeholder="Enter behavioral observations or additional clinical context..."><?php echo bprs_escape($form_notes); ?></textarea>
                    </div>
                </div>

                <!-- Wizard Footer: Back on Left, Next / Save on Right -->
                <div class="bprs-wizard-footer">
                    <div class="bprs-nav-left">
                        <button type="button" id="bprsPrevBtn" class="bprs-btn-back" hidden>
                            <i class="fa-solid fa-arrow-left"></i> Back
                        </button>
                    </div>
                    <div class="bprs-nav-right">
                        <button type="button" id="bprsNextBtn" class="bprs-btn-next" disabled>
                            Next <i class="fa-solid fa-arrow-right ms-1"></i>
                        </button>
                        <button type="submit" id="bprsSubmitBtn" name="submit_bprs" value="1" class="bprs-save-button" hidden>
                            <i class="bi bi-check2-circle"></i> Save BPRS Assessment
                        </button>
                    </div>
                </div>
            </div>
        </form>
        <?php endif; ?>
    </div>
</div>

<?php if (!$show_submitted_view): ?>
<script src="assets/js/bprs-assessments.js"></script>
<?php endif; ?>

<?php
if ($is_patient_view):
?>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
<?php
else:
    require 'layout/footer.php';
endif;
ob_end_flush();
?>
