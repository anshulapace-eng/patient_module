<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
ob_start();

require 'config.php';
require 'panss-assessment-items.php';
require 'panss-assessment-schema.php';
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

$page_title = 'PANSS Assessment - Vimhans Academic';
$patients = [];
$locked_patient_name = 'Patient';
$success_msg = '';
$redirect_url = '';
$error_msg = '';
$field_errors = [];
$score_errors = [];
$session_numbers_by_patient = [];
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
    if (stripos($referer, 'panss-assessments.php') === false) {
        $return_url = $referer;
    }
}

$patient_input = $is_patient_locked ? $url_patient_id : ($_POST['patient_id'] ?? '');
$form_patient_id = is_string($patient_input) || is_int($patient_input)
    ? filter_var($patient_input, FILTER_VALIDATE_INT)
    : false;
$form_patient_id = ($form_patient_id === false || $form_patient_id < 1) ? 0 : (int) $form_patient_id;

$date_input = $_POST['assessment_date'] ?? date('Y-m-d');
$form_date = is_string($date_input) ? $date_input : date('Y-m-d');
$notes_input = $_POST['clinical_notes'] ?? '';
$form_notes = is_string($notes_input) ? $notes_input : '';
$clinician_name = trim((string) ($_SESSION['name'] ?? ''));
$demographics = assessment_demographics_normalize($_POST['demographics'] ?? []);
$demographics['date'] = $demographics['date'] ?: $form_date;
$session_number_preview = false;
$session_numbers_by_patient = [];

if (!isset($_SESSION['panss_csrf_token'])) {
    $_SESSION['panss_csrf_token'] = bin2hex(random_bytes(32));
}

if (isset($_SESSION['panss_form_success'])) {
    $success_msg = (string) $_SESSION['panss_form_success'];
    unset($_SESSION['panss_form_success']);
}

// Check if showing LMS submission confirmation view
$show_submitted_view = false;
$submitted_info = null;
$token_success_message = $is_token_mode ? assessment_token_page_success_message($assessment_token, $is_token_completed) : '';
if ($token_success_message !== '') {
    $show_submitted_view = true;
    $submitted_info = ['message' => $token_success_message];
}
if (isset($_GET['submitted']) && $_GET['submitted'] === '1' && !empty($_SESSION['panss_lms_submitted'])) {
    $show_submitted_view = true;
    $submitted_info = $_SESSION['panss_lms_submitted'];
    unset($_SESSION['panss_lms_submitted']);
}

$schema_ready = $panss_schema_ready;
if ($schema_ready) {
    $schema_ready = assessment_session_ensure_schema($conn, 'panss_assessments');
}
if (!$schema_ready) {
    $error_msg = 'The assessment table could not be initialized. Please contact the system administrator.';
} else {
    if ($is_patient_locked) {
        if ($form_patient_id > 0) {
            $lp_stmt = $conn->prepare(
                'SELECT first_name, last_name, email
                 FROM users
                 WHERE id = ? AND role_id = 2 AND patient_id = ' . PATIENT_SCOPE_ID . '
                 LIMIT 1'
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
        $patients_result = $conn->query(
            'SELECT id, first_name, last_name, email
             FROM users
             WHERE role_id = 2 AND patient_id = ' . PATIENT_SCOPE_ID . '
             ORDER BY first_name, last_name'
        );
        if ($patients_result) {
            while ($patient = $patients_result->fetch_assoc()) {
                $patients[] = $patient;
            }
        } else {
            error_log('PANSS patient list query failed: ' . $conn->error);
            $error_msg = 'The patient list could not be loaded. Please contact the system administrator.';
        }
    }

    if ($error_msg === '') {
        $session_number_preview = assessment_session_next_number($conn, 'panss_assessments', $form_patient_id);
        $session_numbers_by_patient = !$is_patient_locked
            ? assessment_session_next_numbers($conn, 'panss_assessments')
            : [];
        if ($session_number_preview === false || $session_numbers_by_patient === false) {
            $error_msg = 'The session number could not be prepared. Please contact the system administrator.';
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_panss']) && $schema_ready && !$is_token_completed) {
    $posted_token = $_POST['csrf_token'] ?? '';
    if (!is_string($posted_token) || !hash_equals($_SESSION['panss_csrf_token'], $posted_token)) {
        $error_msg = 'Your form session expired. Reload the page and submit the assessment again.';
    } elseif ($form_patient_id < 1) {
        $error_msg = 'Please select a valid patient.';
        $field_errors['patient_id'] = 'Please select a valid patient.';
    }

    if ($error_msg === '') {
        if (!is_string($date_input) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date_input)) {
            $error_msg = 'Please enter a valid assessment date.';
            $field_errors['assessment_date'] = $error_msg;
        } else {
            [$year, $month, $day] = array_map('intval', explode('-', $date_input));
            if (!checkdate($month, $day, $year)) {
                $error_msg = 'Please enter a valid assessment date.';
                $field_errors['assessment_date'] = $error_msg;
            }
        }
    }

    if ($error_msg === '' && !is_string($notes_input)) {
        $error_msg = 'Please enter valid clinical notes.';
        $field_errors['clinical_notes'] = $error_msg;
    } elseif ($error_msg === '' && strlen($form_notes) > 5000) {
        $error_msg = 'Clinical notes must be 5,000 characters or fewer.';
        $field_errors['clinical_notes'] = $error_msg;
    }

    $scores = [];
    $section_totals = ['P' => 0, 'N' => 0, 'G' => 0];
    if (!is_array($_POST['scores'] ?? null)) {
        $submitted_scores = [];
    }
    foreach ($panss_items as $prefix => $items) {
        foreach ($items as $code => $label) {
            $raw_score = $submitted_scores[$code] ?? null;
            $score = is_string($raw_score) || is_int($raw_score)
                ? filter_var($raw_score, FILTER_VALIDATE_INT)
                : false;
            if ($score === false || $score === null || $score < 1 || $score > 7) {
                $score_errors[$code] = 'Please select a rating for this item.';
                continue;
            }
            $scores[$code] = $score;
            $section_totals[$prefix] += $score;
        }
    }
    if ($error_msg === '' && !empty($score_errors)) {
        $error_msg = 'Please rate every item from 1 to 7.';
    }

    if ($error_msg === '' && empty($score_errors)) {
        $patient_stmt = $conn->prepare(
            'SELECT id FROM users
             WHERE id = ? AND role_id = 2 AND patient_id = ' . PATIENT_SCOPE_ID . '
             LIMIT 1'
        );
        if (!$patient_stmt) {
            error_log('PANSS patient validation prepare failed: ' . $conn->error);
            $error_msg = 'The selected patient could not be validated. Please try again.';
        } else {
            $patient_stmt->bind_param('i', $form_patient_id);
            $patient_stmt->execute();
            $patient_stmt->store_result();
            $patient_exists = $patient_stmt->num_rows === 1;
            $patient_stmt->close();
            if (!$patient_exists) {
                $error_msg = 'The selected patient could not be found.';
                $field_errors['patient_id'] = $error_msg;
            }
        }
    }

    if ($error_msg === '') {
        $positive_score = $section_totals['P'];
        $negative_score = $section_totals['N'];
        $general_score = $section_totals['G'];
        $composite_score = $positive_score - $negative_score;
        $session_number = assessment_session_next_number($conn, 'panss_assessments', $form_patient_id);
        $score_data = json_encode($scores);
        $clinician_id = ($is_token_mode || $session_role === 2) ? 0 : (int) ($_SESSION['user_id'] ?? 0);
        $demographic_json = $is_patient_locked ? null : json_encode($demographics, JSON_UNESCAPED_UNICODE);
        $assignment_id_db = $assignment_id > 0 ? $assignment_id : null;
        $lms_course_id_db = $lms_course_id > 0 ? $lms_course_id : null;
        $lms_lesson_id_db = $lms_lesson_id > 0 ? $lms_lesson_id : null;
        $filled_by_type = ($is_token_mode || $session_role === 2) ? 'patient' : 'clinician';

        if ($session_number === false) {
            $error_msg = 'The session number could not be generated. Please try again.';
        } else {
            $insert_stmt = $conn->prepare(
                'INSERT INTO panss_assessments
                    (patient_id, session_number, clinician_id, assessment_date, positive_score, negative_score,
                     general_score, composite_score, score_data, clinical_notes, demographic_data,
                     assignment_id, course_id, lesson_id, filled_by_type)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            if (!$insert_stmt) {
                error_log('PANSS insert prepare failed: ' . $conn->error);
                $error_msg = 'The assessment could not be saved. Please try again.';
            } else {
                $insert_stmt->bind_param(
                    'iiisiiiisssiiis',
                    $form_patient_id,
                    $session_number,
                    $clinician_id,
                    $form_date,
                    $positive_score,
                    $negative_score,
                    $general_score,
                    $composite_score,
                    $score_data,
                    $form_notes,
                    $demographic_json,
                    $assignment_id_db,
                    $lms_course_id_db,
                    $lms_lesson_id_db,
                    $filled_by_type
                );
                if ($insert_stmt->execute()) {
                    $saved_record_id = (int) $insert_stmt->insert_id;
                    $insert_stmt->close();
                    $_SESSION['panss_csrf_token'] = bin2hex(random_bytes(32));

                    if ($is_token_mode) {
                        assessment_token_assignment_completed($conn, $assignment_id);
                        assessment_token_redirect_success($assessment_token, 'PANSS assessment submitted successfully.');
                    } elseif ($is_patient_locked) {
                        if ($lms_lesson_id > 0) {
                            $prog_stmt = $conn->prepare(
                                'UPDATE patient_progress
                                 SET status = 2, watch_percentage = 100, completed_at = NOW()
                                 WHERE patient_id = ? AND lesson_id = ?'
                            );
                            if ($prog_stmt) {
                                $prog_stmt->bind_param('ii', $form_patient_id, $lms_lesson_id);
                                $prog_stmt->execute();
                                $prog_stmt->close();
                            }
                        }
                        $_SESSION['panss_lms_submitted'] = [
                            'return_url' => $return_url,
                            'assessment_date' => $form_date,
                            'session_number' => $session_number,
                        ];
                        $success_msg = 'PANSS assessment submitted!';
                        $redirect_url = $return_url !== ''
                            ? $return_url
                            : 'panss-assessments.php?submitted=1&patient_id=' . $form_patient_id;
                    } else {
                        $success_msg = 'PANSS assessment saved!';
                        $redirect_url = 'panss-assessment-score.php?id=' . $saved_record_id;
                    }
                } else {
                    error_log('PANSS insert failed: ' . $insert_stmt->error);
                    $insert_stmt->close();
                    $error_msg = 'The assessment could not be saved. Please try again.';
                }
            }
        }
    }
}

if (isset($_GET['saved']) && $_GET['saved'] === '1') {
    $success_msg = $success_msg !== '' ? $success_msg : 'Assessment saved successfully.';
}

function panss_form_escape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

if ($is_patient_view):
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo panss_form_escape($page_title); ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/common-toast.css?v=2">
    <link rel="stylesheet" href="assets/css/panss-assessments.css">
    <?php if ($is_token_mode): ?>
    <script src="assets/js/assessment-token-once.js" defer></script>
    <?php endif; ?>
    <script src="assets/js/common-toast.js" defer></script>
</head>
<body class="bg-light patient-standalone-mode">
<?php
else:
    require 'layout/base.php';
    echo '<link rel="stylesheet" href="assets/css/panss-assessments.css">';
endif;

// Render Common Toast Notification
if ($success_msg !== '') {
    render_app_toast('success', $success_msg, $redirect_url, 2500);
}
if ($error_msg !== '') {
    render_app_toast('error', $error_msg, '', 3500);
}
?>

<div class="panss-page">
    <?php if ($show_submitted_view): ?>
        <?php $back_href = !empty($submitted_info['return_url']) ? $submitted_info['return_url'] : ''; ?>
        <div class="panss-submitted-card">
            <div class="panss-submitted-icon">
                <i class="fa-solid fa-check"></i>
            </div>
            <h2>PANSS Assessment Submitted Successfully!</h2>
            <p>
                Your PANSS assessment form has been recorded successfully.
                <?php if (!empty($submitted_info['session_number'])): ?>
                    <br><strong>Session #<?php echo (int) $submitted_info['session_number']; ?></strong>
                <?php endif; ?>
            </p>
            <?php if ($is_token_mode): ?>
                <p class="text-success fw-semibold"><?php echo panss_form_escape($token_success_message); ?></p>
            <?php elseif ($back_href !== ''): ?>
                <a href="<?php echo panss_form_escape($back_href); ?>" class="panss-btn-primary">
                    <i class="fa-solid fa-arrow-left"></i> Back to Previous Page
                </a>
            <?php else: ?>
                <button type="button" onclick="window.history.go(-2);" class="panss-btn-primary">
                    <i class="fa-solid fa-arrow-left"></i> Back to Previous Page
                </button>
            <?php endif; ?>
        </div>
    <?php else: ?>
    <!-- Header Banner -->
    <?php if (!$is_token_mode): ?>
    <header class="panss-header">
        <div>
            <div class="panss-eyebrow">
                <i class="fa-solid fa-notes-medical" aria-hidden="true"></i> Psychiatric Clinical Evaluation
            </div>
            <h1>PANSS Assessment Module</h1>
            <p>Rate all 30 coded items across Positive, Negative, and General Psychopathology scales.</p>
        </div>
        <div class="panss-header-right">
            <div class="panss-progress-pill" aria-live="polite">
                Progress: <strong id="overallRatedCount">0</strong> / 30
            </div>
            <?php if (!$is_patient_locked): ?>
                <a class="panss-link" href="panss-assessment-records.php">
                    <i class="bi bi-table" aria-hidden="true"></i> View Records
                </a>
            <?php elseif ($return_url !== ''): ?>
                <a class="panss-link" href="<?php echo panss_form_escape($return_url); ?>">
                    <i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Back
                </a>
            <?php endif; ?>
        </div>
    </header>
    <?php endif; ?>

    <?php
    $panss_action_params = array_filter([
        'patient_id' => $is_patient_locked ? $url_patient_id : null,
        'assignment_id' => $assignment_id > 0 ? $assignment_id : null,
        'course_id' => $lms_course_id > 0 ? $lms_course_id : null,
        'lesson_id' => $lms_lesson_id > 0 ? $lms_lesson_id : null,
        'token' => $is_token_mode ? $assessment_token : null,
    ]);
    $panss_form_action = 'panss-assessments.php' . (!empty($panss_action_params) ? '?' . http_build_query($panss_action_params) : '');
    ?>
    <form method="post" action="<?php echo panss_form_escape($panss_form_action); ?>" id="panssForm" novalidate>
        <input type="hidden" name="csrf_token" value="<?php echo panss_form_escape($_SESSION['panss_csrf_token']); ?>">
        <?php if ($is_patient_locked): ?>
            <input type="hidden" name="url_patient_id" value="<?php echo (int) $url_patient_id; ?>">
            <input type="hidden" name="patient_id" value="<?php echo (int) $form_patient_id; ?>">
            <input type="hidden" name="assessment_date" value="<?php echo panss_form_escape($form_date); ?>">
            <input type="hidden" name="assignment_id" value="<?php echo (int) $assignment_id; ?>">
            <input type="hidden" name="course_id" value="<?php echo (int) $lms_course_id; ?>">
            <input type="hidden" name="lesson_id" value="<?php echo (int) $lms_lesson_id; ?>">
            <input type="hidden" name="return_url" value="<?php echo panss_form_escape($return_url); ?>">
        <?php endif; ?>

        <!-- Patient & Assessment Details -->
        <section class="panss-card" id="topDetailsPanel">
            <div class="panss-card-head">
                <h2>Patient &amp; Assessment Details</h2>
            </div>
            <div class="panss-card-body">
                <div class="panss-meta">
                    <div class="panss-field<?php echo isset($field_errors['patient_id']) ? ' has-error' : ''; ?>" id="patient_idField">
                        <label for="patient_id">Client Name <span class="text-danger">*</span></label>
                        <?php if ($is_patient_locked): ?>
                            <div class="form-control bg-light is-locked-field"><?php echo panss_form_escape($locked_patient_name); ?></div>
                        <?php else: ?>
                            <select class="form-select" id="patient_id" name="patient_id" data-placeholder="-- Search & Select Patient --" required aria-describedby="error_patient_id">
                                <option value="">-- Select Patient --</option>
                                <?php foreach ($patients as $patient): ?>
                                    <?php
                                    $patient_name = trim(($patient['first_name'] ?? '') . ' ' . ($patient['last_name'] ?? ''));
                                    $patient_name = $patient_name !== '' ? $patient_name : ($patient['email'] ?? 'Patient');
                                    ?>
                                    <option value="<?php echo (int) $patient['id']; ?>" <?php echo $form_patient_id === (int) $patient['id'] ? 'selected' : ''; ?>>
                                        <?php echo panss_form_escape($patient_name); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        <?php endif; ?>
                        <small class="panss-field-error" id="error_patient_id" role="alert" <?php echo isset($field_errors['patient_id']) ? '' : 'hidden'; ?>><?php echo panss_form_escape($field_errors['patient_id'] ?? ''); ?></small>
                    </div>
                    <div class="panss-field<?php echo isset($field_errors['assessment_date']) ? ' has-error' : ''; ?>" id="assessment_dateField">
                        <label for="assessment_date">Assessment Date <span class="text-danger">*</span></label>
                        <input class="form-control<?php echo $is_patient_locked ? ' is-locked-field' : ''; ?>" type="date" id="assessment_date" <?php echo $is_patient_locked ? 'disabled' : 'name="assessment_date"'; ?> value="<?php echo panss_form_escape($form_date); ?>" required aria-describedby="error_assessment_date">
                        <small class="panss-field-error" id="error_assessment_date" role="alert" <?php echo isset($field_errors['assessment_date']) ? '' : 'hidden'; ?>><?php echo panss_form_escape($field_errors['assessment_date'] ?? ''); ?></small>
                    </div>
                    <?php if (!$is_patient_view): ?>
                    <div class="panss-field">
                        <label for="clinician_name">Evaluating Clinician</label>
                        <input class="form-control bg-light" type="text" id="clinician_name" value="<?php echo panss_form_escape($clinician_name); ?>" readonly>
                    </div>
                    <?php endif; ?>
                    <div class="panss-field<?php echo $is_patient_locked ? ' session-lock-wrap is-locked-field' : ''; ?>">
                        <?php echo assessment_session_field($session_number_preview, 'panss_session_number'); ?>
                    </div>
                    <?php if (!$is_patient_locked): ?>
                        <?php echo assessment_session_bind_patient_select('patient_id', 'panss_session_number', $session_numbers_by_patient); ?>
                    <?php endif; ?>
                </div>

                <?php if (!$is_patient_locked): ?>
                    <?php echo assessment_demographics_html('demographics', $demographics, ['hide_fields' => ['date', 'client_name']]); ?>
                <?php endif; ?>
            </div>
        </section>

        <div class="panss-note">
            <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
            <span>Item names reflect standard clinical terminology for rating criteria. Rate each item from 1 (Absent) to 7 (Extreme).</span>
        </div>

        <!-- 4-Step Navigation Stepper -->
        <div class="panss-tabs" role="tablist">
            <button type="button" class="panss-tab-btn active" data-tab="tab-P" role="tab" aria-selected="true">
                <span class="step-num">01</span>
                <span class="step-copy">
                    <span class="step-title">Positive Scale</span>
                    <span class="step-sub" id="stepSubP">0 / 7 rated</span>
                </span>
            </button>
            <button type="button" class="panss-tab-btn" data-tab="tab-N" role="tab" aria-selected="false" disabled>
                <span class="step-num">02</span>
                <span class="step-copy">
                    <span class="step-title">Negative Scale</span>
                    <span class="step-sub" id="stepSubN">0 / 7 rated</span>
                </span>
            </button>
            <button type="button" class="panss-tab-btn" data-tab="tab-G" role="tab" aria-selected="false" disabled>
                <span class="step-num">03</span>
                <span class="step-copy">
                    <span class="step-title">General Scale</span>
                    <span class="step-sub" id="stepSubG">0 / 16 rated</span>
                </span>
            </button>
            <button type="button" class="panss-tab-btn" data-tab="tab-summary" role="tab" aria-selected="false" disabled>
                <span class="step-num">04</span>
                <span class="step-copy">
                    <span class="step-title">Summary &amp; Save</span>
                    <span class="step-sub">Review &amp; submit</span>
                </span>
            </button>
        </div>

        <!-- Tab Content Sections -->
        <?php foreach ($panss_sections as $prefix => $section): ?>
            <?php
            $minimum = $section['count'];
            $maximum = $section['count'] * 7;
            $is_first = ($prefix === 'P');
            ?>
            <div class="panss-tab-pane" id="tab-<?php echo panss_form_escape($prefix); ?>" <?php echo $is_first ? '' : 'hidden'; ?>>
                <section class="panss-card" aria-labelledby="section-<?php echo panss_form_escape($prefix); ?>">
                    <div class="panss-card-head">
                        <h2 id="section-<?php echo panss_form_escape($prefix); ?>"><?php echo panss_form_escape($section['title']); ?> (<?php echo (int) $section['count']; ?> Items)</h2>
                        <span class="panss-range">Range: <?php echo $minimum; ?>–<?php echo $maximum; ?></span>
                    </div>
                    <div class="section-progress-track">
                        <div class="section-progress-fill" id="progressFill_<?php echo panss_form_escape($prefix); ?>"></div>
                    </div>
                    <div class="table-responsive">
                        <table class="panss-table">
                            <thead>
                                <tr>
                                    <th style="width: 90px;">Code</th>
                                    <th>Symptom / Item Description</th>
                                    <th style="width: 270px;">Severity Rating (1–7)</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($panss_items[$prefix] as $code => $label): ?>
                                    <?php
                                    $raw_score = $submitted_scores[$code] ?? '';
                                    $selected_score = is_string($raw_score) || is_int($raw_score) ? (string) $raw_score : '';
                                    ?>
                                    <tr class="<?php echo $selected_score !== '' ? 'is-rated' : ''; ?>">
                                        <td><span class="panss-item-code"><?php echo panss_form_escape($code); ?></span></td>
                                        <td class="fw-semibold text-dark"><?php echo panss_form_escape($label); ?></td>
                                        <td class="panss-item-row<?php echo isset($score_errors[$code]) ? ' has-error' : ''; ?>" id="row_<?php echo panss_form_escape($code); ?>">
                                            <select class="form-select form-select-sm panss-rating<?php echo isset($score_errors[$code]) ? ' has-error' : ''; ?>" name="scores[<?php echo panss_form_escape($code); ?>]" data-code="<?php echo panss_form_escape($code); ?>" data-section="<?php echo panss_form_escape($prefix); ?>" required aria-label="Rating for <?php echo panss_form_escape($code); ?>" aria-describedby="error_<?php echo panss_form_escape($code); ?>">
                                                <option value="">Select rating...</option>
                                                <?php foreach ($panss_rating_labels as $rating => $rating_label): ?>
                                                    <option value="<?php echo $rating; ?>" <?php echo $selected_score === (string) $rating ? 'selected' : ''; ?>><?php echo $rating . ' — ' . panss_form_escape($rating_label); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <?php if (isset($score_errors[$code])): ?>
                                                <small class="panss-item-error" id="error_<?php echo panss_form_escape($code); ?>" role="alert"><?php echo panss_form_escape($score_errors[$code]); ?></small>
                                            <?php else: ?>
                                                <small class="panss-item-error" id="error_<?php echo panss_form_escape($code); ?>" role="alert" hidden></small>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </section>

                <div class="panss-actions">
                    <?php if ($prefix !== 'P'): ?>
                        <button type="button" class="panss-btn-secondary panss-prev-btn">&larr; Previous Step</button>
                    <?php else: ?>
                        <div></div>
                    <?php endif; ?>
                    <button type="button" class="panss-btn-primary panss-next-btn">Next Step &rarr;</button>
                </div>
            </div>
        <?php endforeach; ?>

        <!-- Tab 4: Summary & Submit -->
        <div class="panss-tab-pane" id="tab-summary" hidden>
            <section class="panss-card">
                <div class="panss-card-head">
                    <h2>Score Summary</h2>
                    <span class="panss-range">Auto-Calculated</span>
                </div>
                <div class="panss-card-body">
                    <div class="panss-score-grid">
                        <div class="panss-score-chip" style="--chip-accent: #4f46e5;">
                            <span>Positive Scale</span>
                            <strong id="positiveTotal">0</strong>
                            <small>Range: 7 – 49</small>
                        </div>
                        <div class="panss-score-chip" style="--chip-accent: #0ea5e9;">
                            <span>Negative Scale</span>
                            <strong id="negativeTotal">0</strong>
                            <small>Range: 7 – 49</small>
                        </div>
                        <div class="panss-score-chip" style="--chip-accent: #0f766e;">
                            <span>General Psychopathology</span>
                            <strong id="generalTotal">0</strong>
                            <small>Range: 16 – 112</small>
                        </div>
                        <div class="panss-score-chip" style="--chip-accent: #10b981;">
                            <span>Composite Score (P − N)</span>
                            <strong id="compositeTotal">0</strong>
                            <small>Range: −42 to +42</small>
                        </div>
                    </div>
                </div>
            </section>

            <section class="panss-card">
                <div class="panss-card-head">
                    <h2>Clinical Observations &amp; Notes</h2>
                </div>
                <div class="panss-card-body">
                    <div class="panss-field<?php echo isset($field_errors['clinical_notes']) ? ' has-error' : ''; ?>" id="clinical_notesField">
                        <div class="notes-head">
                            <label for="clinical_notes" class="mb-0">Examiner Notes <span class="text-muted fw-normal">(Optional)</span></label>
                            <span class="notes-counter"><span id="notesCharCount">0</span> / 5,000</span>
                        </div>
                        <textarea class="form-control" id="clinical_notes" name="clinical_notes" rows="4" maxlength="5000" placeholder="Enter behavioral observations or additional clinical context..." aria-describedby="error_clinical_notes"><?php echo panss_form_escape($form_notes); ?></textarea>
                        <small class="panss-field-error" id="error_clinical_notes" role="alert" <?php echo isset($field_errors['clinical_notes']) ? '' : 'hidden'; ?>><?php echo panss_form_escape($field_errors['clinical_notes'] ?? ''); ?></small>
                    </div>
                </div>
            </section>

            <div class="panss-actions">
                <button type="button" class="panss-btn-secondary panss-prev-btn">&larr; Previous Step</button>
                <button class="panss-btn-primary" type="submit" name="submit_panss" value="1" <?php echo (!$is_patient_locked && empty($patients)) || !$schema_ready ? 'disabled' : ''; ?>>
                    <i class="bi bi-check2-circle" aria-hidden="true"></i> Save PANSS Assessment
                </button>
            </div>
        </div>

        <!-- Sticky Live Score Footer -->
        <div class="panss-sticky-bar" aria-live="polite">
            <div class="panss-sticky-scores">
                <div><span>Positive:</span><strong id="stickyP">0</strong>/49</div>
                <div><span>Negative:</span><strong id="stickyN">0</strong>/49</div>
                <div><span>General:</span><strong id="stickyG">0</strong>/112</div>
            </div>
            <div class="panss-sticky-comp">Composite: <span id="stickyComp">0</span></div>
        </div>
    </form>
    <?php endif; ?>
</div>

<?php if (!$show_submitted_view): ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    function showJsError(message) {
        if (typeof window.showAppToast === 'function') {
            window.showAppToast({
                type: 'error',
                message: message
            });
        }
    }

    var tabs = document.querySelectorAll('.panss-tab-btn');
    var panes = document.querySelectorAll('.panss-tab-pane');
    var tabOrder = ['tab-P', 'tab-N', 'tab-G', 'tab-summary'];
    var controls = document.querySelectorAll('.panss-rating');
    var form = document.getElementById('panssForm');
    var patientSelect = document.getElementById('patient_id');
    var assessmentDate = document.getElementById('assessment_date');
    var notesInput = document.getElementById('clinical_notes');
    var notesCountEl = document.getElementById('notesCharCount');
    var targets = {
        P: document.getElementById('positiveTotal'),
        N: document.getElementById('negativeTotal'),
        G: document.getElementById('generalTotal')
    };

    function setFieldError(field, message) {
        var fieldContainer = document.getElementById(field + 'Field');
        var error = document.getElementById('error_' + field);
        if (!fieldContainer || !error) return;
        fieldContainer.classList.toggle('has-error', message !== '');
        error.textContent = message;
        error.hidden = message === '';
    }

    function setRatingError(control, message) {
        var row = document.getElementById('row_' + control.dataset.code);
        var error = document.getElementById('error_' + control.dataset.code);
        control.classList.toggle('has-error', message !== '');
        if (row) row.classList.toggle('has-error', message !== '');
        if (error) {
            error.textContent = message;
            error.hidden = message === '';
        }
    }

    function isSectionComplete(sectionPrefix) {
        var sectionControls = document.querySelectorAll('.panss-rating[data-section="' + sectionPrefix + '"]');
        var complete = true;
        sectionControls.forEach(function (ctrl) {
            if (ctrl.value === '') complete = false;
        });
        return complete;
    }

    function validateSectionWithInlineErrors(sectionPrefix) {
        var sectionControls = document.querySelectorAll('.panss-rating[data-section="' + sectionPrefix + '"]');
        var firstMissing = null;
        sectionControls.forEach(function (ctrl) {
            if (ctrl.value === '') {
                setRatingError(ctrl, 'Please select a rating for this item.');
                if (!firstMissing) firstMissing = ctrl;
            } else {
                setRatingError(ctrl, '');
            }
        });
        return firstMissing;
    }

    function updateTabAccessibility() {
        var pComplete = isSectionComplete('P');
        var nComplete = isSectionComplete('N');
        var gComplete = isSectionComplete('G');

        tabs.forEach(function (tab) {
            var target = tab.dataset.tab;
            if (target === 'tab-P') {
                tab.classList.toggle('is-done', pComplete);
            } else if (target === 'tab-N') {
                tab.disabled = !pComplete;
                tab.classList.toggle('is-done', nComplete);
            } else if (target === 'tab-G') {
                tab.disabled = !(pComplete && nComplete);
                tab.classList.toggle('is-done', gComplete);
            } else if (target === 'tab-summary') {
                tab.disabled = !(pComplete && nComplete && gComplete);
            }
        });
    }

    function switchTab(targetId) {
        var targetTabBtn = document.querySelector('.panss-tab-btn[data-tab="' + targetId + '"]');
        if (targetTabBtn) targetTabBtn.disabled = false;

        tabs.forEach(function (t) {
            var active = t.dataset.tab === targetId;
            t.classList.toggle('active', active);
            t.setAttribute('aria-selected', active ? 'true' : 'false');
        });
        panes.forEach(function (p) {
            p.hidden = p.id !== targetId;
        });
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    tabs.forEach(function (tab) {
        tab.addEventListener('click', function () {
            if (!tab.disabled) switchTab(tab.dataset.tab);
        });
    });

    document.querySelectorAll('.panss-next-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var currentPane = btn.closest('.panss-tab-pane');
            var currentIndex = tabOrder.indexOf(currentPane.id);

            var sectionMap = {
                'tab-P': { code: 'P', name: 'Positive Scale' },
                'tab-N': { code: 'N', name: 'Negative Scale' },
                'tab-G': { code: 'G', name: 'General Psychopathology' }
            };

            if (sectionMap[currentPane.id]) {
                var sec = sectionMap[currentPane.id];
                var firstMissing = validateSectionWithInlineErrors(sec.code);
                if (firstMissing) {
                    showJsError('Please rate all items in the ' + sec.name + ' before proceeding.');
                    firstMissing.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    firstMissing.focus();
                    return;
                }
            }

            updateTabAccessibility();
            if (currentIndex !== -1 && currentIndex < tabOrder.length - 1) {
                switchTab(tabOrder[currentIndex + 1]);
            }
        });
    });

    document.querySelectorAll('.panss-prev-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var currentPane = btn.closest('.panss-tab-pane');
            var currentIndex = tabOrder.indexOf(currentPane.id);
            if (currentIndex > 0) switchTab(tabOrder[currentIndex - 1]);
        });
    });

    function updateTotals() {
        var totals = { P: 0, N: 0, G: 0 };
        var counts = { P: 0, N: 0, G: 0 };
        var maxCounts = { P: 7, N: 7, G: 16 };
        var totalRated = 0;

        controls.forEach(function (control) {
            var sec = control.dataset.section;
            var value = Number(control.value);
            var tr = control.closest('tr');
            if (value >= 1 && value <= 7) {
                totals[sec] += value;
                counts[sec]++;
                totalRated++;
                if (tr) tr.classList.add('is-rated');
            } else {
                if (tr) tr.classList.remove('is-rated');
            }
        });

        targets.P.textContent = String(totals.P);
        targets.N.textContent = String(totals.N);
        targets.G.textContent = String(totals.G);

        var composite = totals.P - totals.N;
        var compStr = composite > 0 ? '+' + composite : String(composite);
        document.getElementById('compositeTotal').textContent = compStr;

        var stickyP = document.getElementById('stickyP');
        var stickyN = document.getElementById('stickyN');
        var stickyG = document.getElementById('stickyG');
        var stickyComp = document.getElementById('stickyComp');
        var overallRated = document.getElementById('overallRatedCount');

        if (stickyP) stickyP.textContent = String(totals.P);
        if (stickyN) stickyN.textContent = String(totals.N);
        if (stickyG) stickyG.textContent = String(totals.G);
        if (stickyComp) stickyComp.textContent = compStr;
        if (overallRated) overallRated.textContent = String(totalRated);

        ['P', 'N', 'G'].forEach(function (sec) {
            var subEl = document.getElementById('stepSub' + sec);
            if (subEl) subEl.textContent = counts[sec] + ' / ' + maxCounts[sec] + ' rated';
            var fillEl = document.getElementById('progressFill_' + sec);
            if (fillEl) fillEl.style.width = Math.round((counts[sec] / maxCounts[sec]) * 100) + '%';
        });
    }

    controls.forEach(function (control) {
        control.addEventListener('change', function () {
            updateTotals();
            updateTabAccessibility();
            if (control.value !== '') setRatingError(control, '');
        });
    });

    if (patientSelect) {
        patientSelect.addEventListener('change', function () {
            if (patientSelect.value !== '') setFieldError('patient_id', '');
            updateTabAccessibility();
        });
    }
    if (assessmentDate) {
        assessmentDate.addEventListener('change', function () {
            if (assessmentDate.value !== '') setFieldError('assessment_date', '');
            updateTabAccessibility();
        });
    }

    function updateNotesCount() {
        if (notesInput && notesCountEl) {
            notesCountEl.textContent = notesInput.value.length.toLocaleString();
        }
    }
    if (notesInput) {
        notesInput.addEventListener('input', function () {
            updateNotesCount();
            if (notesInput.value.length <= 5000) setFieldError('clinical_notes', '');
        });
        updateNotesCount();
    }

    form.addEventListener('submit', function (event) {
        var hasErrors = false;
        var firstTopErrorControl = null;

        if (patientSelect && !patientSelect.disabled && patientSelect.value === '') {
            setFieldError('patient_id', 'Please select a patient.');
            hasErrors = true;
            firstTopErrorControl = patientSelect;
        } else {
            setFieldError('patient_id', '');
        }

        if (assessmentDate && !assessmentDate.disabled && (assessmentDate.value === '' || !assessmentDate.validity.valid)) {
            setFieldError('assessment_date', 'Please enter a valid assessment date.');
            hasErrors = true;
            if (!firstTopErrorControl) firstTopErrorControl = assessmentDate;
        } else {
            setFieldError('assessment_date', '');
        }

        if (notesInput && notesInput.value.length > 5000) {
            setFieldError('clinical_notes', 'Clinical notes must be 5,000 characters or fewer.');
            hasErrors = true;
        } else {
            setFieldError('clinical_notes', '');
        }

        var firstErrorControl = null;
        controls.forEach(function (control) {
            if (control.value === '') {
                setRatingError(control, 'Please select a rating for this item.');
                hasErrors = true;
                if (!firstErrorControl) firstErrorControl = control;
            } else {
                setRatingError(control, '');
            }
        });

        if (hasErrors) {
            event.preventDefault();
            if (firstTopErrorControl) {
                showJsError('Please select the client name and assessment date.');
                firstTopErrorControl.scrollIntoView({ behavior: 'smooth', block: 'center' });
                firstTopErrorControl.focus();
                return;
            }
            if (firstErrorControl) {
                showJsError('Please complete all required ratings before submitting.');
                var pane = firstErrorControl.closest('.panss-tab-pane');
                if (pane) switchTab(pane.id);
                window.setTimeout(function () {
                    firstErrorControl.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    firstErrorControl.focus();
                }, 150);
            }
        }
    });

    updateTotals();
    updateTabAccessibility();
});
</script>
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
