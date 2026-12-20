<?php
if (session_status() === PHP_SESSION_NONE) session_start();
ob_start();
require 'config.php';
require 'assessment-demographics.php';
require 'assessment-session.php';
require_once 'assessment-token.php';
require_once 'includes/toast-helper.php';

$assessment_id = 2;
$assessment_token = is_string($_GET['token'] ?? null) ? trim($_GET['token']) : '';
$token_assignment = null;
$is_token_mode = $assessment_token !== '';
$is_token_completed = false;
if ($is_token_mode) {
    $token_assignment = assessment_token_resolve($conn, $assessment_token, basename(__FILE__));
    $is_token_completed = ($token_assignment['status'] ?? '') === 'completed';
    if (!in_array($token_assignment['status'] ?? '', ['valid', 'completed'], true) || (int) $token_assignment['assessment_id'] !== $assessment_id) {
        http_response_code(($token_assignment['status'] ?? '') === 'error' ? 500 : 403);
        exit('This assessment link is invalid or unavailable.');
    }
    assessment_token_prevent_caching();
}

if (!$is_token_mode) {
    require_once __DIR__ . '/includes/auth-middleware.php';
    app_require_roles([1, 3]);
}

$page_title = 'BAI Assessment - Vimhans Academic';
$patients = [];
$questions = [];
$error_msg = '';
$success_msg = '';
$redirect_url = '';
$form_patient_id = $is_token_mode
    ? (int) $token_assignment['patient_id']
    : filter_var($_POST['patient_id'] ?? ($_GET['patient_id'] ?? 0), FILTER_VALIDATE_INT);
$form_patient_id = $form_patient_id === false ? 0 : (int) $form_patient_id;
$form_date = is_string($_POST['assessment_date'] ?? null) ? $_POST['assessment_date'] : date('Y-m-d');
$form_notes = is_string($_POST['clinical_notes'] ?? null) ? trim($_POST['clinical_notes']) : '';
$clinician_name = trim((string) ($_SESSION['name'] ?? ''));
$demographics = assessment_demographics_normalize($_POST['demographics'] ?? []);
$demographics['date'] = $demographics['date'] ?: $form_date;
$demographics['filled_by'] = $demographics['filled_by'] ?: $clinician_name;

if (!isset($_SESSION['bai_csrf_token'])) $_SESSION['bai_csrf_token'] = bin2hex(random_bytes(32));
$token_success_message = $is_token_mode ? assessment_token_page_success_message($assessment_token, $is_token_completed) : '';

assessment_demographics_ensure_column($conn, 'assessment_responses', 'status_text');

// Ensure clinical_notes column exists in assessment_responses
$notes_col_check = $conn->query("SHOW COLUMNS FROM assessment_responses LIKE 'clinical_notes'");
if ($notes_col_check && $notes_col_check->num_rows === 0) {
    $conn->query("ALTER TABLE assessment_responses ADD COLUMN clinical_notes TEXT NULL AFTER demographic_data");
}

$session_schema_ready = assessment_session_ensure_schema($conn, 'assessment_responses');
$session_number_preview = $session_schema_ready
    ? assessment_session_next_number($conn, 'assessment_responses', $form_patient_id, $assessment_id)
    : false;
$session_numbers_by_patient = $session_schema_ready
    ? assessment_session_next_numbers($conn, 'assessment_responses', $assessment_id)
    : [];
if (!$session_schema_ready || $session_number_preview === false || $session_numbers_by_patient === false) {
    $error_msg = 'The session number could not be prepared. Please contact the system administrator.';
}

$result = $conn->query("SELECT id, first_name, last_name, phone, email FROM users WHERE role_id = 2 AND patient_id = " . PATIENT_SCOPE_ID . " ORDER BY first_name, last_name");
if ($result) while ($row = $result->fetch_assoc()) $patients[] = $row;

$q_result = $conn->prepare('SELECT id, question_text, sort_order FROM assessment_questions WHERE assessment_id = ? ORDER BY sort_order ASC, id ASC');
$q_result->bind_param('i', $assessment_id);
$q_result->execute();
$q_rows = $q_result->get_result();
while ($question = $q_rows->fetch_assoc()) {
    $options = [];
    $o_stmt = $conn->prepare('SELECT option_text, score_value FROM assessment_options WHERE question_id = ? ORDER BY id ASC');
    $o_stmt->bind_param('i', $question['id']);
    $o_stmt->execute();
    $o_rows = $o_stmt->get_result();
    while ($option = $o_rows->fetch_assoc()) $options[] = $option;
    $o_stmt->close();
    $question['options'] = $options;
    $questions[] = $question;
}
$q_result->close();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $session_schema_ready && !$is_token_completed) {
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['bai_csrf_token'], $token)) {
        $error_msg = 'Your form session expired. Reload and submit again.';
    } elseif ($form_patient_id < 1) {
        $error_msg = 'Please select a patient.';
    } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $form_date)) {
        $error_msg = 'Please enter a valid assessment date.';
    } elseif (strlen($form_notes) > 5000) {
        $error_msg = 'Description / clinical notes must be 5,000 characters or fewer.';
    } else {
        $patient_check = $conn->prepare('SELECT id FROM users WHERE id = ? AND role_id = 2 AND patient_id = ' . PATIENT_SCOPE_ID . ' LIMIT 1');
        $patient_check->bind_param('i', $form_patient_id);
        $patient_check->execute();
        $patient_check->store_result();
        if ($patient_check->num_rows !== 1) $error_msg = 'The selected patient could not be found.';
        $patient_check->close();
    }

    if ($error_msg === '') {
        $total = 0;
        $responses = [];
        foreach ($questions as $question) {
            $raw = $_POST['q_' . $question['id']] ?? null;
            $score = filter_var($raw, FILTER_VALIDATE_INT);
            if ($score === false) {
                $error_msg = 'Please answer every question.';
                break;
            }
            $selected_text = '';
            $matched = false;
            foreach ($question['options'] as $option) {
                if ((int) $option['score_value'] === (int) $score) {
                    $selected_text = $option['option_text'];
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                $error_msg = 'Please select a valid option for every question.';
                break;
            }
            $total += (int) $score;
            $responses[$question['id']] = [
                'question' => $question['question_text'],
                'selected_score' => (int) $score,
                'selected_text' => $selected_text,
            ];
        }

        if ($error_msg === '') {
            $status = $total <= 21 ? 'Low anxiety' : ($total <= 35 ? 'Moderate anxiety' : 'Concerning levels of anxiety');
            if ($is_token_mode) {
                $assignment_id = (int) $token_assignment['assignment_id'];
            } else {
                $assignment_id = 0;
                $a_find = $conn->prepare("SELECT id FROM assigned_assessments WHERE patient_id = ? AND assessment_id = ? ORDER BY CASE WHEN status = 'Pending' THEN 0 ELSE 1 END, id DESC LIMIT 1");
                $a_find->bind_param('ii', $form_patient_id, $assessment_id);
                $a_find->execute();
                $a_row = $a_find->get_result()->fetch_assoc();
                $a_find->close();
                if ($a_row) {
                    $assignment_id = (int) $a_row['id'];
                } else {
                    $a_insert = $conn->prepare("INSERT INTO assigned_assessments (patient_id, assessment_id, status, assigned_date) VALUES (?, ?, 'Pending', NOW())");
                    $a_insert->bind_param('ii', $form_patient_id, $assessment_id);
                    $a_insert->execute();
                    $assignment_id = (int) $conn->insert_id;
                    $a_insert->close();
                }
            }

            $patient_name = '';
            $patient_phone = '';
            $patient_email = '';
            $p_stmt = $conn->prepare('SELECT first_name, last_name, phone, email FROM users WHERE id = ? LIMIT 1');
            $p_stmt->bind_param('i', $form_patient_id);
            $p_stmt->execute();
            $p_row = $p_stmt->get_result()->fetch_assoc();
            $p_stmt->close();
            if ($p_row) {
                $patient_name = trim(($p_row['first_name'] ?? '') . ' ' . (($p_row['last_name'] ?? '.') === '.' ? '' : ($p_row['last_name'] ?? '')));
                $patient_phone = (string) ($p_row['phone'] ?? '');
                $patient_email = (string) ($p_row['email'] ?? '');
            }

            $demographics = assessment_demographics_normalize($_POST['demographics'] ?? []);
            $demographics['date'] = $demographics['date'] ?: $form_date;
            $demographics['client_name'] = $demographics['client_name'] ?: $patient_name;
            $demographics['contact_no'] = $demographics['contact_no'] ?: $patient_phone;
            $demographics['email_id'] = $demographics['email_id'] ?: $patient_email;
            $demographics['filled_by'] = $demographics['filled_by'] ?: $clinician_name;

            $json = json_encode($responses, JSON_UNESCAPED_UNICODE);
            $demographic_json = $is_token_mode ? null : json_encode($demographics, JSON_UNESCAPED_UNICODE);
            $session_number = assessment_session_next_number($conn, 'assessment_responses', $form_patient_id, $assessment_id);
            if ($session_number === false) {
                $error_msg = 'The session number could not be generated. Please try again.';
            } else {
                $insert = $conn->prepare('INSERT INTO assessment_responses (patient_id, assessment_id, assignment_id, user_name, user_email, user_mobile, assessment_date, total_score, status_text, responses_data, demographic_data, clinical_notes, session_number) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                if (!$insert) {
                    error_log('BAI insert prepare failed: ' . $conn->error);
                    $error_msg = 'The assessment could not be saved. Please try again.';
                } else {
                    $insert->bind_param('iiissssissssi', $form_patient_id, $assessment_id, $assignment_id, $patient_name, $patient_email, $patient_phone, $form_date, $total, $status, $json, $demographic_json, $form_notes, $session_number);
                    if ($insert->execute()) {
                        $new_response_id = (int) $insert->insert_id;
                        $insert->close();

                        $update = $conn->prepare("UPDATE assigned_assessments SET status = 'completed' WHERE id = ? LIMIT 1");
                        $update->bind_param('i', $assignment_id);
                        $update->execute();
                        $update->close();

                        $_SESSION['bai_csrf_token'] = bin2hex(random_bytes(32));
                        $success_msg = 'BAI assessment saved!';
                        if ($is_token_mode) {
                            assessment_token_assignment_completed($conn, $assignment_id);
                            assessment_token_redirect_success($assessment_token, 'BAI assessment submitted successfully.');
                        }
                        $redirect_url = 'bai-assessment-score.php?id=' . $new_response_id;
                    } else {
                        error_log('BAI insert failed: ' . $insert->error);
                        $insert->close();
                        $error_msg = 'The assessment could not be saved. Please try again.';
                    }
                }
            }
        }
    }
}

$total_questions = count($questions);
function bai_escape($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }

if ($is_token_mode) {
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title><?php echo bai_escape($page_title); ?></title>
        <link rel="stylesheet" href="assets/css/bootstrap.min.css">
        <link rel="stylesheet" href="assets/vendors/bootstrap-icons/bootstrap-icons.css">
        <link rel="stylesheet" href="assets/css/common-toast.css">
        <link rel="stylesheet" href="assets/css/bai-assessments.css">
        <script src="assets/js/assessment-token-once.js" defer></script>
        <script src="assets/js/common-toast.js" defer></script>
    </head>
    <body class="bg-light">
    <?php
} else {
    require 'layout/base.php';
    echo '<link rel="stylesheet" href="assets/css/bai-assessments.css">';
}

// Render Common Toast Notification
if ($success_msg !== '') {
    render_app_toast('success', $success_msg, $redirect_url, 2500);
}
if ($error_msg !== '') {
    render_app_toast('error', $error_msg, '', 3500);
}
?>

<div class="bai-page">
    <?php if ($token_success_message !== ''): ?>
        <section class="bai-card">
            <div class="bai-card-body text-center py-5">
                <h1 class="h3 text-success">Assessment Submitted Successfully!</h1>
                <p class="mb-0"><?php echo bai_escape($token_success_message); ?></p>
            </div>
        </section>
    <?php else: ?>
    <!-- Header Banner -->
    <?php if (!$is_token_mode): ?>
    <header class="bai-header">
        <div>
            <div class="bai-eyebrow">
                <i class="bi bi-clipboard2-pulse" aria-hidden="true"></i> Clinical Psychiatric Evaluation
            </div>
            <h1>Beck Anxiety Inventory (BAI)</h1>
            <p>Indicate how much the patient has been bothered by each symptom during the past month, including today.</p>
        </div>
        <div class="bai-progress-pill" aria-live="polite">
            Answered: <strong id="baiAnsweredTop">0</strong> / <?php echo $total_questions; ?>
        </div>
    </header>
    <?php endif; ?>

    <form method="post" id="baiForm" novalidate>
        <input type="hidden" name="csrf_token" value="<?php echo bai_escape($_SESSION['bai_csrf_token']); ?>">

        <!-- Patient & Assessment Details -->
        <section class="bai-card">
            <div class="bai-card-head">
                <h2>Patient &amp; Assessment Details</h2>
            </div>
            <div class="bai-card-body">
                <div class="bai-grid">
                    <div class="bai-field">
                        <label for="patient_id">Client Name <span class="text-danger">*</span></label>
                        <?php if ($is_token_mode): ?>
                            <?php
                            $token_patient_name = 'Patient';
                            foreach ($patients as $patient) {
                                if ((int) $patient['id'] === $form_patient_id) {
                                    $token_patient_name = trim(($patient['first_name'] ?? '') . ' ' . ($patient['last_name'] ?? '')) ?: ($patient['email'] ?? 'Patient');
                                    break;
                                }
                            }
                            ?>
                            <input type="hidden" name="patient_id" value="<?php echo $form_patient_id; ?>">
                            <div class="form-control bg-light"><?php echo bai_escape($token_patient_name); ?></div>
                        <?php else: ?>
                        <select name="patient_id" id="patient_id" class="form-select" data-placeholder="-- Search & Select Patient --" required>
                            <option value="">-- Select Patient --</option>
                            <?php foreach ($patients as $patient):
                                $name = trim(($patient['first_name'] ?? '') . ' ' . ($patient['last_name'] ?? '')) ?: ($patient['email'] ?? 'Patient');
                            ?>
                                <option value="<?php echo (int) $patient['id']; ?>" <?php echo $form_patient_id == (int) $patient['id'] ? 'selected' : ''; ?>>
                                    <?php echo bai_escape($name); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <?php endif; ?>
                    </div>
                    <div class="bai-field">
                        <label for="assessment_date">Assessment Date <span class="text-danger">*</span></label>
                        <input type="date" name="assessment_date" id="assessment_date" class="form-control" value="<?php echo bai_escape($form_date); ?>" required>
                    </div>
                    <?php if (!$is_token_mode): ?>
                    <div class="bai-field">
                        <label for="clinician_name">Evaluating Clinician</label>
                        <input type="text" id="clinician_name" class="form-control bg-light" value="<?php echo bai_escape($clinician_name); ?>" readonly>
                    </div>
                    <?php endif; ?>
                    <div class="bai-field">
                        <?php echo assessment_session_field($session_number_preview); ?>
                    </div>
                </div>
                <?php if (!$is_token_mode): ?>
                    <?php echo assessment_session_bind_patient_select('patient_id', 'session_number', $session_numbers_by_patient); ?>
                <?php endif; ?>
                <?php
                if (!$is_token_mode) {
                    $demographics['date'] = $demographics['date'] ?: $form_date;
                    $demographics['filled_by'] = $demographics['filled_by'] ?: $clinician_name;
                    echo assessment_demographics_html('demographics', $demographics, ['hide_fields' => ['date', 'client_name']]);
                }
                ?>
            </div>
        </section>

        <div class="bai-info-banner">
            <i class="bi bi-info-circle-fill" aria-hidden="true"></i>
            <span>Each symptom is rated from 0 (Not at all) to 3 (Severely). Please ensure all <?php echo $total_questions; ?> items are answered before submitting.</span>
        </div>

        <!-- All Questions Card -->
        <section class="bai-card">
            <div class="bai-card-head">
                <h2>BAI Questionnaire (<?php echo $total_questions; ?> Items)</h2>
                <span class="bai-card-badge">Scale: 0 – 3 per item</span>
            </div>
            <div class="bai-progress-track">
                <div class="bai-progress-fill" id="baiProgressFill"></div>
            </div>
            <div class="bai-card-body">
                <div class="bai-question-list">
                    <?php $counter = 1; foreach ($questions as $question):
                        $q_key = 'q_' . (int) $question['id'];
                        $posted_val = isset($_POST[$q_key]) ? (string) $_POST[$q_key] : '';
                    ?>
                        <div class="bai-question<?php echo $posted_val !== '' ? ' is-answered' : ''; ?>" data-question-id="<?php echo (int) $question['id']; ?>">
                            <div class="bai-q-head">
                                <span class="bai-q-num"><?php echo str_pad((string) $counter++, 2, '0', STR_PAD_LEFT); ?></span>
                                <p class="bai-q-title"><?php echo bai_escape($question['question_text']); ?></p>
                            </div>
                            <div class="bai-options">
                                <?php foreach ($question['options'] as $option):
                                    $opt_val = (string) (int) $option['score_value'];
                                    $is_checked = ($posted_val !== '' && $posted_val === $opt_val);
                                ?>
                                    <label class="bai-option<?php echo $is_checked ? ' is-selected' : ''; ?>">
                                        <span class="bai-option-left">
                                            <input type="radio" class="bai-radio" name="<?php echo $q_key; ?>" value="<?php echo (int) $option['score_value']; ?>" <?php echo $is_checked ? 'checked' : ''; ?> required>
                                            <span class="bai-option-text"><?php echo bai_escape($option['option_text']); ?></span>
                                        </span>
                                        <span class="bai-option-score"><?php echo (int) $option['score_value']; ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>

        <!-- Description / Clinical Notes Card -->
        <section class="bai-card">
            <div class="bai-card-head">
                <h2>Description / Clinical Notes</h2>
            </div>
            <div class="bai-card-body">
                <label class="form-label fw-bold text-uppercase small text-muted" for="clinical_notes">Observations / Additional Notes (Optional)</label>
                <textarea id="clinical_notes" name="clinical_notes" class="form-control" rows="4" maxlength="5000" placeholder="Enter description, observations, or additional notes..."><?php echo bai_escape($form_notes); ?></textarea>

                <div class="bai-form-footer">
                    <button type="submit" class="bai-submit">
                        <i class="bi bi-check2-circle" aria-hidden="true"></i> Submit BAI Assessment
                    </button>
                </div>
            </div>
        </section>

        <!-- Sticky Live Score Bar -->
        <div class="bai-sticky-bar" aria-live="polite">
            <div class="bai-sticky-metrics">
                <div><span>Answered:</span><strong id="baiAnsweredSticky">0</strong> / <?php echo $total_questions; ?></div>
                <div><span>Total Score:</span><strong id="baiLiveScore">0</strong> / 63</div>
            </div>
            <div class="bai-sticky-status" id="baiLiveStatus">Low anxiety</div>
        </div>
    </form>
    <?php endif; ?>
</div>

<?php if ($token_success_message === ''): ?>
<script src="assets/js/bai-assessments.js"></script>
<?php endif; ?>
<?php if ($is_token_mode): ?>
</body>
</html>
<?php else: ?>
<?php require 'layout/footer.php'; ?>
<?php endif; ob_end_flush(); ?>
