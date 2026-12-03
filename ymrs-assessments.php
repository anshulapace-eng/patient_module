<?php
if (session_status() === PHP_SESSION_NONE) session_start();
ob_start();
require 'config.php';
require 'ymrs-assessment-items.php';
require 'ymrs-assessment-schema.php';
require 'assessment-demographics.php';
require 'assessment-session.php';
require_once 'includes/toast-helper.php';

if (!isset($_SESSION['user_login']) || (int)($_SESSION['role'] ?? 0) !== 1) {
    header('Location: login.php');
    exit;
}

$page_title = 'YMRS Assessment - Vimhans Academic';
$patients = [];
$patient_next_sessions = [];
$success_msg = '';
$redirect_url = '';
$error_msg = '';
$score_errors = [];
$submitted_scores = is_array($_POST['scores'] ?? null) ? $_POST['scores'] : [];
$form_patient_input = $_POST['patient_id'] ?? '';
$form_patient_id = filter_var($form_patient_input, FILTER_VALIDATE_INT);
$form_patient_id = $form_patient_id === false ? 0 : (int)$form_patient_id;
$form_date = is_string($_POST['assessment_date'] ?? null) ? $_POST['assessment_date'] : date('Y-m-d');
$form_notes = is_string($_POST['clinical_notes'] ?? null) ? $_POST['clinical_notes'] : '';
$clinician_name = trim((string)($_SESSION['name'] ?? ''));

$raw_demo = is_array($_POST['demographics'] ?? null) ? $_POST['demographics'] : [];
$demographics = assessment_demographics_normalize($raw_demo);
$demographics['date'] = $demographics['date'] ?: $form_date;
$demographics['contact_no_of_caregiver'] = trim((string)($raw_demo['contact_no_of_caregiver'] ?? ($demographics['contact_no_of_caregiver'] ?? '')));
$demographics['gender'] = trim((string)($raw_demo['gender'] ?? ($demographics['gender'] ?? '')));

$ymrs_schema_ready = $ymrs_schema_ready && assessment_session_ensure_schema($conn, 'ymrs_assessments');
if (!$ymrs_schema_ready) {
    $error_msg = 'The session number could not be prepared. Please contact the system administrator.';
}

if (!isset($_SESSION['ymrs_csrf_token'])) {
    $_SESSION['ymrs_csrf_token'] = bin2hex(random_bytes(32));
}

$session_number_preview = '';
if ($ymrs_schema_ready) {
    $result = $conn->query('SELECT id, first_name, last_name, email FROM users WHERE role_id = 2 AND patient_id = ' . PATIENT_SCOPE_ID . ' ORDER BY first_name, last_name');
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $patients[] = $row;
            $patient_next_sessions[(int)$row['id']] = 1;
        }
    }

    // Har patient ka next session number pre-calculate karein
    $sess_res = $conn->query('SELECT patient_id, COALESCE(MAX(session_number), 0) AS max_session FROM ymrs_assessments GROUP BY patient_id');
    if ($sess_res) {
        while ($srow = $sess_res->fetch_assoc()) {
            $pid = (int)$srow['patient_id'];
            $patient_next_sessions[$pid] = ((int)$srow['max_session']) + 1;
        }
    }

    if ($form_patient_id > 0) {
        $session_number_preview = $patient_next_sessions[$form_patient_id] ?? 1;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_ymrs']) && $ymrs_schema_ready) {
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['ymrs_csrf_token'], $token)) {
        $error_msg = 'Your form session expired. Reload and submit again.';
    } elseif ($form_patient_id < 1) {
        $error_msg = 'Please select a valid patient.';
    } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $form_date) || !checkdate((int)substr($form_date, 5, 2), (int)substr($form_date, 8, 2), (int)substr($form_date, 0, 4))) {
        $error_msg = 'Please enter a valid assessment date.';
    } elseif (strlen($form_notes) > 5000) {
        $error_msg = 'Clinical notes must be 5,000 characters or fewer.';
    } else {
        $scores = [];
        $total = 0;
        foreach ($ymrs_items as $field => $item) {
            $raw = $submitted_scores[$field] ?? null;
            $score = is_string($raw) || is_int($raw) ? filter_var($raw, FILTER_VALIDATE_INT) : false;
            if ($score === false || !array_key_exists((int)$score, $item['ratings'])) {
                $score_errors[$field] = 'Please select a rating.';
            } else {
                $scores[$field] = (int)$score;
                $total += (int)$score;
            }
        }
        if (!empty($score_errors)) {
            $error_msg = 'Please select a rating for each highlighted item.';
        }

        if ($error_msg === '') {
            $stmt = $conn->prepare('SELECT id FROM users WHERE id = ? AND role_id = 2 AND patient_id = ' . PATIENT_SCOPE_ID . ' LIMIT 1');
            $stmt->bind_param('i', $form_patient_id);
            $stmt->execute();
            $stmt->store_result();
            if ($stmt->num_rows !== 1) {
                $error_msg = 'The selected patient could not be found.';
            }
            $stmt->close();
        }

        if ($error_msg === '') {
            $session_number = assessment_session_next_number($conn, 'ymrs_assessments', $form_patient_id);
            if ($session_number === false) {
                $error_msg = 'The session number could not be generated. Please try again.';
            } else {
                $demographics = assessment_demographics_normalize($raw_demo);
                $demographics['date'] = $demographics['date'] ?: $form_date;
                $demographics['filled_by'] = $demographics['filled_by'] ?: $clinician_name;
                $demographics['session_number'] = (string)$session_number;
                $demographics['contact_no_of_caregiver'] = trim((string)($raw_demo['contact_no_of_caregiver'] ?? ''));
                $demographics['gender'] = trim((string)($raw_demo['gender'] ?? ''));

                $stmt = $conn->prepare('INSERT INTO ymrs_assessments (patient_id, session_number, clinician_id, assessment_date, total_score, score_data, clinical_notes, demographic_data) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
                if (!$stmt) {
                    error_log('YMRS insert prepare failed: ' . $conn->error);
                    $error_msg = 'The assessment could not be saved. Please try again.';
                } else {
                    $score_json = json_encode($scores);
                    $demographic_json = json_encode($demographics, JSON_UNESCAPED_UNICODE);
                    $clinician_id = (int)($_SESSION['user_id'] ?? 0);
                    $stmt->bind_param('iiisisss', $form_patient_id, $session_number, $clinician_id, $form_date, $total, $score_json, $form_notes, $demographic_json);
                    if ($stmt->execute()) {
                        $saved_record_id = (int)$stmt->insert_id;
                        $_SESSION['ymrs_saved_score'] = $total;
                        $_SESSION['ymrs_csrf_token'] = bin2hex(random_bytes(32));
                        $stmt->close();

                        $success_msg = 'YMRS assessment saved!';
                        $redirect_url = 'ymrs-assessment-score.php?id=' . $saved_record_id;
                    } else {
                        error_log('YMRS insert failed: ' . $stmt->error);
                        $stmt->close();
                        $error_msg = 'The assessment could not be saved. Please try again.';
                    }
                }
            }
        }
    }
}

if (isset($_GET['saved'])) {
    $saved = filter_var($_SESSION['ymrs_saved_score'] ?? null, FILTER_VALIDATE_INT);
    $success_msg = 'YMRS assessment saved successfully. Total score: ' . ($saved === false ? 0 : $saved) . ' / 60.';
    unset($_SESSION['ymrs_saved_score']);
}

function ymrs_escape($v)
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

$total_items_count = count($ymrs_items);
require 'layout/base.php';
echo '<link rel="stylesheet" href="assets/css/ymrs-assessments.css">';

// Render Common Toast Notification
if ($success_msg !== '') {
    render_app_toast('success', $success_msg, $redirect_url, 2500);
}
if ($error_msg !== '') {
    render_app_toast('error', $error_msg, '', 3500);
}
?>

<div class="ymrs-page">
    <!-- Header Banner -->
    <header class="ymrs-header">
        <div class="ymrs-header-info">
            <div class="ymrs-eyebrow">Clinical Rating Scale</div>
            <h1>Young Mania Rating Scale (YMRS)</h1>
            <p>11-item clinician-rated mania assessment using the standard YMRS scoring guide.</p>
        </div>
        <div class="ymrs-score-widget" aria-live="polite">
            <div class="ymrs-score-metric">
                <small>Live Total</small>
                <div class="ymrs-score-line">
                    <strong id="liveTotal">0</strong>
                    <span>/60</span>
                </div>
            </div>
            <div class="ymrs-score-meta">
                <small>Severity &amp; Progress</small>
                <span class="ymrs-severity-pill normal" id="liveSeverity">Normal / Remission</span>
                <span class="ymrs-progress-text"><span id="ratedCount">0</span> of <?php echo (int)$total_items_count; ?> items rated</span>
            </div>
        </div>
    </header>

    <form method="post" action="ymrs-assessments.php" id="ymrsForm" novalidate>
        <input type="hidden" name="csrf_token" value="<?php echo ymrs_escape($_SESSION['ymrs_csrf_token']); ?>">

        <!-- Patient & Demographics Card -->
        <section class="ymrs-section">
            <div class="ymrs-section-head">
                <h2>Patient &amp; Assessment Details</h2>
            </div>
            <div class="ymrs-section-body">
                <!-- Top Row: Responsive across Desktop (lg), Tablet (sm/md), Mobile (12) -->
                <div class="row g-3 mb-3">
                    <div class="col-12 col-sm-6 col-lg-4">
                        <label class="form-label" for="ymrs_patient_id">Patient *</label>
                        <select name="patient_id" id="ymrs_patient_id" class="form-select" data-placeholder="-- Search & Select Patient --" required>
                            <option value="">-- Select Patient --</option>
                            <?php foreach ($patients as $p):
                                $name = trim(($p['first_name'] ?? '') . ' ' . ($p['last_name'] ?? '')) ?: ($p['email'] ?? 'Patient');
                            ?>
                                <option value="<?php echo (int)$p['id']; ?>" <?php echo $form_patient_id == (int)$p['id'] ? 'selected' : ''; ?>>
                                    <?php echo ymrs_escape($name); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12 col-sm-6 col-lg-4">
                        <label class="form-label" for="ymrs_assessment_date">Assessment Date *</label>
                        <input type="date" name="assessment_date" id="ymrs_assessment_date" class="form-control" value="<?php echo ymrs_escape($form_date); ?>" required>
                    </div>

                    <div class="col-12 col-sm-6 col-lg-4">
                        <label class="form-label" for="ymrs_clinician">Clinician</label>
                        <input type="text" id="ymrs_clinician" class="form-control bg-light" value="<?php echo ymrs_escape($clinician_name); ?>" readonly>
                    </div>

                    <div class="col-12 col-sm-6 col-lg-4">
                        <label class="form-label" for="ymrs_session_number">Session Number</label>
                        <input
                            type="hidden"
                            name="demographics[session_number]"
                            id="ymrs_session_number"
                            value="<?php echo $session_number_preview !== '' ? ymrs_escape($session_number_preview) : ''; ?>"
                        >
                        <div class="ymrs-session-box<?php echo $session_number_preview !== '' ? ' is-ready' : ''; ?>" id="ymrsSessionBox" aria-live="polite">
                            <div class="ymrs-session-left">
                                <span class="ymrs-session-hash">#</span>
                                <span class="ymrs-session-val" id="ymrsSessionVal">
                                    <?php echo $session_number_preview !== '' ? 'Session ' . str_pad((string)$session_number_preview, 2, '0', STR_PAD_LEFT) : 'Select a patient'; ?>
                                </span>
                            </div>
                            <span class="ymrs-session-tag <?php echo $session_number_preview === '' ? 'is-idle' : ((int)$session_number_preview === 1 ? 'is-baseline' : 'is-followup'); ?>" id="ymrsSessionTag">
                                <?php echo $session_number_preview === '' ? 'Auto' : ((int)$session_number_preview === 1 ? 'Baseline' : 'Follow-up'); ?>
                            </span>
                        </div>
                    </div>
                </div>

                <!-- Demographic Details Box -->
                <div id="ymrsDemographicsWrap">
                    <?php
                    $demographics['date'] = $demographics['date'] ?: $form_date;
                    $demographics['filled_by'] = $demographics['filled_by'] ?: $clinician_name;
                    echo assessment_demographics_html('demographics', $demographics, ['hide_fields' => ['date', 'client_name']]);
                    ?>
                </div>
            </div>
        </section>

        <!-- 11 Assessment Items Card -->
        <section class="ymrs-section">
            <div class="ymrs-section-head">
                <h2>Assessment Items (<?php echo (int)$total_items_count; ?>)</h2>
                <span class="ymrs-item-badge" id="cardProgressBadge">0 / <?php echo (int)$total_items_count; ?> Completed</span>
            </div>
            <div class="ymrs-progress-track">
                <div class="ymrs-progress-fill" id="progressFill"></div>
            </div>

            <?php
            $item_index = 0;
            foreach ($ymrs_items as $field => $item):
                $item_index++;
                $has_error = isset($score_errors[$field]);
                $selected_val = (string)($submitted_scores[$field] ?? '');
            ?>
                <div class="ymrs-row<?php echo $has_error ? ' error' : ''; ?>" data-field="<?php echo ymrs_escape($field); ?>">
                    <div class="ymrs-item-header">
                        <div class="ymrs-item-title-wrap">
                            <span class="ymrs-item-num"><?php echo str_pad((string)$item_index, 2, '0', STR_PAD_LEFT); ?></span>
                            <span class="ymrs-item-title"><?php echo ymrs_escape($item['title']); ?></span>
                        </div>
                        <span class="ymrs-item-badge" id="badge_<?php echo ymrs_escape($field); ?>">Not rated</span>
                    </div>

                    <div class="ymrs-options">
                        <?php foreach ($item['ratings'] as $value => $label): ?>
                            <label class="ymrs-option">
                                <input
                                    type="radio"
                                    name="scores[<?php echo ymrs_escape($field); ?>]"
                                    value="<?php echo (int)$value; ?>"
                                    <?php echo ($selected_val !== '' && $selected_val === (string)$value) ? 'checked' : ''; ?>
                                    required
                                >
                                <span class="ymrs-option-score"><?php echo (int)$value; ?></span>
                                <span class="ymrs-option-text"><?php echo ymrs_escape($label); ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>

                    <p class="ymrs-score-error">Please select a rating for this item.</p>
                </div>
            <?php endforeach; ?>
        </section>

        <!-- Clinical Notes Card -->
        <section class="ymrs-section">
            <div class="ymrs-section-head">
                <h2>Clinical Notes &amp; Observations</h2>
            </div>
            <div class="ymrs-section-body">
                <div class="ymrs-notes-head">
                    <label class="form-label mb-0" for="ymrs_clinical_notes">Examiner Notes (Optional)</label>
                    <span class="ymrs-char-count"><span id="notesCharCount">0</span> / 5,000</span>
                </div>
                <textarea
                    name="clinical_notes"
                    id="ymrs_clinical_notes"
                    class="form-control"
                    rows="4"
                    maxlength="5000"
                    placeholder="Enter clinical observations, behavioral notes, or context for the rating..."
                ><?php echo ymrs_escape($form_notes); ?></textarea>
            </div>
        </section>

        <!-- Sticky Footer Action Bar -->
        <div class="ymrs-sticky-footer" aria-live="polite">
            <div class="ymrs-footer-left">
                <div class="ymrs-footer-total">Total: <span id="footerTotal">0</span> / 60</div>
                <div class="ymrs-footer-meta">
                    Severity: <strong id="footerSeverity">Normal / Remission</strong>
                    &nbsp;&bull;&nbsp;
                    Rated: <strong id="footerRated">0</strong> / <?php echo (int)$total_items_count; ?>
                </div>
            </div>
            <button type="submit" name="submit_ymrs" value="1" class="ymrs-save-btn">
                Save YMRS Assessment
            </button>
        </div>
    </form>
</div>

<script>
window.ymrsConfig = {
    fields: <?php echo json_encode(array_keys($ymrs_items)); ?>,
    nextSessionMap: <?php echo json_encode($patient_next_sessions); ?>
};
</script>
<script src="assets/js/ymrs-assessments.js"></script>
<?php require 'layout/footer.php'; ?>