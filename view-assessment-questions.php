<?php
// Output buffering start karein taaki header redirection ki warnings na aayein
ob_start();

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/includes/auth-middleware.php';
app_require_roles([1, 3]);

// Load the database before any layout output
require_once __DIR__ . '/config.php';

$can_delete_questions = app_can_delete_assessment_records();
$page_title = 'Admin - View Questions';

// Log errors on the server; do not expose database details to visitors
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

$success_msg = '';
$error_msg   = '';

if (!isset($_SESSION['question_edit_csrf'])) {
    $_SESSION['question_edit_csrf'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['update_question_id']) || isset($_POST['delete_question_id']))) {
    $posted_csrf = $_POST['csrf_token'] ?? '';
    if (!is_string($posted_csrf) || !hash_equals($_SESSION['question_edit_csrf'], $posted_csrf)) {
        http_response_code(419);
        exit('Session expired. Reload the page and try again.');
    }

    $assess_id = filter_var($_POST['assessment_id_redirect'] ?? null, FILTER_VALIDATE_INT);
    if ($assess_id === false || $assess_id < 1) {
        $_SESSION['error_msg'] = 'Invalid assessment reference.';
        if (ob_get_length()) ob_clean();
        header('Location: view-assessment-questions.php');
        exit;
    }

    // 1. UPDATE QUESTION AND ITS OPTIONS
    if (isset($_POST['update_question_id'])) {
        $q_id         = filter_var($_POST['update_question_id'], FILTER_VALIDATE_INT);
        $q_text       = trim((string) ($_POST['edit_question_text'] ?? ''));
        $q_sort       = filter_var($_POST['edit_sort_order'] ?? null, FILTER_VALIDATE_INT);
        $options_text = $_POST['edit_options_text'] ?? [];

        if ($q_id === false || $q_id < 1 || $q_text === '' || $q_sort === false || $q_sort < 1 || !is_array($options_text)) {
            $_SESSION['error_msg'] = 'Please provide a valid question, sort order, and options.';
            if (ob_get_length()) ob_clean();
            header('Location: view-assessment-questions.php?assessment_id=' . (int) $assess_id);
            exit;
        }

        try {
            $conn->begin_transaction();

            $question_assessment_stmt = $conn->prepare('SELECT assessment_id FROM assessment_questions WHERE id = ? LIMIT 1');
            if (!$question_assessment_stmt) {
                throw new Exception('Unable to validate the question.');
            }
            $question_assessment_stmt->bind_param('i', $q_id);
            if (!$question_assessment_stmt->execute()) {
                $question_assessment_stmt->close();
                throw new Exception('Unable to validate the question.');
            }
            $question_assessment = $question_assessment_stmt->get_result()->fetch_assoc();
            $question_assessment_stmt->close();

            if (!$question_assessment || (int) $question_assessment['assessment_id'] !== (int) $assess_id) {
                throw new Exception('The question does not belong to the selected assessment.');
            }

            $stmt_check = $conn->prepare('SELECT id FROM assessment_questions WHERE assessment_id = ? AND question_text = ? AND id != ? LIMIT 1');
            if (!$stmt_check) {
                throw new Exception('Unable to check duplicate question.');
            }
            $stmt_check->bind_param('isi', $assess_id, $q_text, $q_id);
            if (!$stmt_check->execute()) {
                $stmt_check->close();
                throw new Exception('Unable to check duplicate question.');
            }
            $stmt_check->store_result();
            $duplicate_found = $stmt_check->num_rows > 0;
            $stmt_check->close();

            if ($duplicate_found) {
                throw new Exception('This question already exists in the selected assessment.');
            }

            $stmt_up_q = $conn->prepare('UPDATE assessment_questions SET question_text = ?, sort_order = ? WHERE id = ? AND assessment_id = ?');
            if (!$stmt_up_q) {
                throw new Exception('Unable to prepare question update.');
            }
            $stmt_up_q->bind_param('siii', $q_text, $q_sort, $q_id, $assess_id);
            if (!$stmt_up_q->execute()) {
                $stmt_up_q->close();
                throw new Exception('Question update failed.');
            }
            $stmt_up_q->close();

            $stmt_up_opt = $conn->prepare('UPDATE assessment_options SET option_text = ? WHERE id = ? AND question_id = ?');
            if (!$stmt_up_opt) {
                throw new Exception('Unable to prepare option update.');
            }
            foreach ($options_text as $opt_id => $opt_val) {
                $opt_id  = filter_var($opt_id, FILTER_VALIDATE_INT);
                $opt_val = trim((string) $opt_val);
                if ($opt_id === false || $opt_id < 1 || $opt_val === '') {
                    $stmt_up_opt->close();
                    throw new Exception('All answer options must contain valid text.');
                }
                $stmt_up_opt->bind_param('sii', $opt_val, $opt_id, $q_id);
                if (!$stmt_up_opt->execute()) {
                    $stmt_up_opt->close();
                    throw new Exception('An answer option could not be updated.');
                }
                if ($stmt_up_opt->affected_rows === 0) {
                    $verify_opt = $conn->prepare('SELECT id FROM assessment_options WHERE id = ? AND question_id = ? LIMIT 1');
                    if (!$verify_opt) {
                        $stmt_up_opt->close();
                        throw new Exception('Unable to validate answer option.');
                    }
                    $verify_opt->bind_param('ii', $opt_id, $q_id);
                    $verify_opt->execute();
                    $option_exists = (bool) $verify_opt->get_result()->fetch_assoc();
                    $verify_opt->close();
                    if (!$option_exists) {
                        $stmt_up_opt->close();
                        throw new Exception('An answer option does not belong to this question.');
                    }
                }
            }
            $stmt_up_opt->close();

            $conn->commit();
            $_SESSION['success_msg'] = 'Question updated successfully!';
        } catch (Throwable $e) {
            $conn->rollback();
            error_log('Question update failed: ' . $e->getMessage());
            $_SESSION['error_msg'] = 'Update failed. Please try again.';
        }

        if (ob_get_length()) ob_clean();
        header('Location: view-assessment-questions.php?assessment_id=' . (int) $assess_id);
        exit;
    }

    // 2. DELETE QUESTION (POST + CSRF + permission + assessment ownership)
    if (isset($_POST['delete_question_id'])) {
        if (!$can_delete_questions) {
            http_response_code(403);
            exit('You are not allowed to delete assessment questions.');
        }

        $del_id = filter_var($_POST['delete_question_id'], FILTER_VALIDATE_INT);
        if ($del_id === false || $del_id < 1) {
            $_SESSION['error_msg'] = 'Invalid question reference.';
            if (ob_get_length()) ob_clean();
            header('Location: view-assessment-questions.php?assessment_id=' . (int) $assess_id);
            exit;
        }

        try {
            $conn->begin_transaction();

            $check_question = $conn->prepare('SELECT id FROM assessment_questions WHERE id = ? AND assessment_id = ? LIMIT 1');
            if (!$check_question) {
                throw new Exception('Unable to validate question ownership.');
            }
            $check_question->bind_param('ii', $del_id, $assess_id);
            if (!$check_question->execute()) {
                $check_question->close();
                throw new Exception('Unable to validate question ownership.');
            }
            $question_exists = (bool) $check_question->get_result()->fetch_assoc();
            $check_question->close();

            if (!$question_exists) {
                throw new Exception('Question does not belong to the selected assessment.');
            }

            $stmt_opt_del = $conn->prepare('DELETE FROM assessment_options WHERE question_id = ?');
            if (!$stmt_opt_del) {
                throw new Exception('Unable to prepare option deletion.');
            }
            $stmt_opt_del->bind_param('i', $del_id);
            if (!$stmt_opt_del->execute()) {
                $stmt_opt_del->close();
                throw new Exception('Unable to delete question options.');
            }
            $stmt_opt_del->close();

            $stmt_q_del = $conn->prepare('DELETE FROM assessment_questions WHERE id = ? AND assessment_id = ?');
            if (!$stmt_q_del) {
                throw new Exception('Unable to prepare question deletion.');
            }
            $stmt_q_del->bind_param('ii', $del_id, $assess_id);
            if (!$stmt_q_del->execute() || $stmt_q_del->affected_rows !== 1) {
                $stmt_q_del->close();
                throw new Exception('Question could not be deleted.');
            }
            $stmt_q_del->close();

            $conn->commit();
            $_SESSION['success_msg'] = 'Question deleted successfully!';
        } catch (Throwable $e) {
            $conn->rollback();
            error_log('Question delete failed: ' . $e->getMessage());
            $_SESSION['error_msg'] = 'Delete failed. Please try again.';
        }

        if (ob_get_length()) ob_clean();
        header('Location: view-assessment-questions.php?assessment_id=' . (int) $assess_id);
        exit;
    }
}

// Session Messages Handling
if (isset($_SESSION['success_msg'])) {
    $success_msg = (string) $_SESSION['success_msg'];
    unset($_SESSION['success_msg']);
}
if (isset($_SESSION['error_msg'])) {
    $error_msg = (string) $_SESSION['error_msg'];
    unset($_SESSION['error_msg']);
}

$selected_assessment_id = intval($_GET['assessment_id'] ?? 0);

$assessments = [];
$assessments_result = $conn->query('SELECT id, title FROM assessments ORDER BY id ASC');
if ($assessments_result && $assessments_result->num_rows > 0) {
    while ($row = $assessments_result->fetch_assoc()) {
        $assessments[] = $row;
    }
}

$questions = [];
if ($selected_assessment_id > 0) {
    $q_stmt = $conn->prepare('SELECT id, question_text, sort_order FROM assessment_questions WHERE assessment_id = ? ORDER BY sort_order ASC, id ASC');
    if ($q_stmt) {
        $q_stmt->bind_param('i', $selected_assessment_id);
        if ($q_stmt->execute()) {
            $q_result = $q_stmt->get_result();
            while ($q_row = $q_result->fetch_assoc()) {
                $q_id    = (int) $q_row['id'];
                $options = [];
                $opt_stmt = $conn->prepare('SELECT id, option_text FROM assessment_options WHERE question_id = ? ORDER BY id ASC');
                if ($opt_stmt) {
                    $opt_stmt->bind_param('i', $q_id);
                    if ($opt_stmt->execute()) {
                        $opt_result = $opt_stmt->get_result();
                        while ($opt_row = $opt_result->fetch_assoc()) {
                            $options[] = $opt_row;
                        }
                    }
                    $opt_stmt->close();
                }
                $q_row['options'] = $options;
                $questions[]      = $q_row;
            }
        }
        $q_stmt->close();
    }
}

// Render the shared layout only after authentication, DB setup, and page data are ready
require 'layout/base.php';
?>

<!-- GOOGLE FONTS & STYLING -->
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
:root {
    --primary-color: #4f46e5;
    --primary-hover: #4338ca;
    --bg-main: #f1f5f9;
    --card-bg: #ffffff;
    --border-color: #e2e8f0;
    --text-main: #0f172a;
    --text-muted: #64748b;
}

body {
    background-color: var(--bg-main);
    font-family: 'Plus Jakarta Sans', sans-serif;
    color: var(--text-main);
}

.question-page {
    max-width: 1050px;
    margin: 40px auto 80px auto;
    padding: 0 20px;
}

.page-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 28px;
    background: linear-gradient(135deg, #ffffff 0%, #f8fafc 100%);
    border: 1px solid var(--border-color);
    padding: 24px 28px;
    border-radius: 16px;
    box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.02);
}
.page-title {
    font-size: 24px;
    font-weight: 800;
    color: var(--text-main);
    letter-spacing: -0.03em;
    margin: 0;
}

.filter-card {
    background: var(--card-bg);
    border: 1px solid var(--border-color);
    border-radius: 16px;
    padding: 22px 28px;
    margin-bottom: 24px;
    box-shadow: 0 1px 3px rgba(0, 0, 0, 0.02);
}
.form-select, .form-control {
    border-color: var(--border-color) !important;
    padding: 11px 14px;
    font-size: 14px;
    border-radius: 12px;
    box-shadow: none !important;
    font-weight: 500;
}
.form-select:focus, .form-control:focus {
    border-color: var(--primary-color) !important;
    box-shadow: 0 0 0 4px rgba(79, 70, 229, 0.1) !important;
}

.question-card {
    background: var(--card-bg);
    border: 1px solid var(--border-color);
    border-radius: 16px;
    margin-bottom: 20px;
    box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.02);
    transition: all 0.25s ease;
    overflow: hidden;
}
.question-card:hover {
    border-color: #cbd5e1;
    box-shadow: 0 10px 15px -3px rgba(79, 70, 229, 0.05);
}
.question-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 14px 24px;
    background: #fafafa;
    border-bottom: 1px solid var(--border-color);
}
.question-number {
    background: var(--primary-color);
    color: #fff;
    padding: 5px 12px;
    border-radius: 8px;
    font-size: 12px;
    font-weight: 700;
}
.question-body {
    padding: 22px 24px;
}
.question-text {
    font-size: 15px;
    font-weight: 700;
    color: var(--text-main);
    margin-bottom: 16px;
    line-height: 1.5;
}

.options-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 12px;
}
.option-box {
    display: flex;
    align-items: center;
    background: #f8fafc;
    border: 1.5px solid var(--border-color);
    padding: 10px 14px;
    border-radius: 12px;
    font-size: 13px;
}

.modal-content {
    border-radius: 20px !important;
    border: 1px solid var(--border-color);
    box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.15) !important;
    overflow: hidden;
}
.modal-header {
    background: linear-gradient(135deg, #ffffff 0%, #f8fafc 100%);
    border-bottom: 1px solid var(--border-color);
    padding: 20px 24px;
}
.modal-body {
    padding: 28px;
    background: #ffffff;
}
.modal-footer {
    background: #f8fafc;
    border-top: 1px solid var(--border-color);
    padding: 16px 24px;
}
.modal-option-box {
    display: flex;
    align-items: center;
    background: #f8fafc;
    border: 1.5px solid var(--border-color);
    padding: 6px 10px;
    border-radius: 12px;
    transition: all 0.2s ease;
}
.modal-option-box:focus-within {
    border-color: var(--primary-color);
    box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.08);
    background: #ffffff;
}
.modal-option-badge {
    width: 30px;
    height: 30px;
    display: flex;
    align-items: center;
    justify-content: center;
    background: #e2e8f0;
    border-radius: 8px;
    font-size: 12px;
    font-weight: 800;
    color: #475569;
    margin-right: 10px;
    flex-shrink: 0;
}
.modal-option-input {
    border: none !important;
    background: transparent !important;
    box-shadow: none !important;
    padding: 4px 0 !important;
    font-size: 13px !important;
    width: 100%;
}

.empty-state {
    text-align: center;
    padding: 50px 20px;
    background: var(--card-bg);
    border: 1px solid var(--border-color);
    border-radius: 16px;
    color: var(--text-muted);
    font-size: 14px;
    font-weight: 500;
}

@media (max-width: 768px) {
    .options-grid { grid-template-columns: 1fr; }
    .page-header { flex-direction: column; align-items: flex-start; gap: 16px; }
}
</style>

<div class="question-page">

    <div class="page-header">
        <div>
            <h1 class="page-title"><i class="bi bi-journal-text text-indigo me-2"></i>View Assessment Questions</h1>
        </div>
        <div>
            <a href="add-assessment-questions.php" class="btn btn-primary btn-sm fw-bold px-4 py-2 shadow-sm rounded-pill">
                <i class="bi bi-plus-lg me-1"></i> Add Questions
            </a>
        </div>
    </div>

    <?php if ($success_msg !== ''): ?>
        <div id="success-flash-message" class="alert alert-success border-0 shadow-sm py-3 mb-4 rounded-3 fw-medium" style="font-size: 14px; background: #dcfce7; color: #166534;">
            <i class="bi bi-check-circle-fill me-2"></i><?php echo htmlspecialchars($success_msg, ENT_QUOTES, 'UTF-8'); ?>
        </div>
    <?php endif; ?>

    <?php if ($error_msg !== ''): ?>
        <div id="error-flash-message" class="alert alert-danger border-0 shadow-sm py-3 mb-4 rounded-3 fw-medium" style="font-size: 14px; background: #fee2e2; color: #991b1b;">
            <i class="bi bi-exclamation-triangle-fill me-2"></i><?php echo htmlspecialchars($error_msg, ENT_QUOTES, 'UTF-8'); ?>
        </div>
    <?php endif; ?>

    <!-- FILTER BY ASSESSMENT -->
    <div class="filter-card">
        <form method="GET" action="" class="row g-3 align-items-end">
            <div class="col-md-10">
                <label class="form-label fw-bold text-muted text-uppercase" style="font-size: 11px; letter-spacing: 0.08em;">Select Assessment Target *</label>
                <select name="assessment_id" class="form-select" onchange="this.form.submit()" required>
                    <option value="">-- Choose Assessment --</option>
                    <?php foreach ($assessments as $assessment): ?>
                        <option value="<?php echo (int) $assessment['id']; ?>" <?php echo ($selected_assessment_id === (int) $assessment['id']) ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($assessment['title'], ENT_QUOTES, 'UTF-8'); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </form>
    </div>

    <!-- QUESTIONS DISPLAY AREA -->
    <?php if ($selected_assessment_id > 0): ?>
        <?php if (!empty($questions)): ?>
            <div id="questions-list">
                <?php foreach ($questions as $index => $q): ?>
                    <div class="question-card">
                        <div class="question-header">
                            <div>
                                <span class="question-number">Question #<?php echo $index + 1; ?></span>
                                <span class="text-muted ms-2" style="font-size: 12px; font-weight: 600;">(Order: <?php echo (int) $q['sort_order']; ?>)</span>
                            </div>
                            <div class="d-flex gap-2">
                                <!-- EDIT BUTTON -->
                                <button type="button" class="btn btn-outline-primary btn-sm py-1 px-3 fw-semibold rounded-pill" style="font-size: 12px;"
                                    onclick="openEditModal(this)"
                                    data-question="<?php echo htmlspecialchars(json_encode($q, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP), ENT_QUOTES, 'UTF-8'); ?>">
                                    <i class="bi bi-pencil-square me-1"></i> Edit
                                </button>
                                <?php if ($can_delete_questions): ?>
                                <!-- DELETE FORM (POST + CSRF) -->
                                <form method="POST" action="" class="d-inline" onsubmit="return confirm('Are you sure you want to delete this question and its options?');">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['question_edit_csrf'], ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="delete_question_id" value="<?php echo (int) $q['id']; ?>">
                                    <input type="hidden" name="assessment_id_redirect" value="<?php echo (int) $selected_assessment_id; ?>">
                                    <button type="submit" class="btn btn-outline-danger btn-sm py-1 px-3 fw-semibold rounded-pill" style="font-size: 12px;">
                                        <i class="bi bi-trash3 me-1"></i> Delete
                                    </button>
                                </form>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="question-body">
                            <div class="question-text">
                                <?php echo htmlspecialchars($q['question_text'], ENT_QUOTES, 'UTF-8'); ?>
                            </div>

                            <div class="text-muted fw-bold mb-3" style="font-size: 11px; text-transform: uppercase; letter-spacing: 0.06em;">
                                <i class="bi bi-list-check me-1"></i> Answer Options
                            </div>

                            <div class="options-grid">
                                <?php if (!empty($q['options'])): ?>
                                    <?php foreach ($q['options'] as $opt_idx => $opt): ?>
                                        <div class="option-box">
                                            <div><strong class="text-secondary me-2"><?php echo chr(65 + $opt_idx); ?>.</strong> <?php echo htmlspecialchars($opt['option_text'], ENT_QUOTES, 'UTF-8'); ?></div>
                                        </div>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <div class="text-muted fst-italic" style="font-size: 13px;">No options found for this question.</div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <div class="empty-state">
                <i class="bi bi-inbox fs-2 text-muted mb-2 d-block"></i>
                No questions found for this assessment. Use the button above to add some!
            </div>
        <?php endif; ?>
    <?php else: ?>
        <div class="empty-state">
            <i class="bi bi-arrow-up-circle fs-2 text-indigo mb-2 d-block"></i>
            Please select an assessment from the dropdown filter above to load its questions.
        </div>
    <?php endif; ?>

</div>

<!-- EDIT QUESTION BOOTSTRAP MODAL -->
<div class="modal fade" id="editQuestionModal" tabindex="-1" aria-labelledby="editQuestionModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <form method="POST" action="">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold text-dark fs-5" id="editQuestionModalLabel">
                        <i class="bi bi-pencil-square text-indigo me-2"></i>Edit Question, Order &amp; Options
                    </h5>
                    <button type="button" class="btn-close shadow-none" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>

                <div class="modal-body">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['question_edit_csrf'], ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="update_question_id" id="modal_question_id">
                    <input type="hidden" name="assessment_id_redirect" value="<?php echo (int) $selected_assessment_id; ?>">

                    <div class="row g-3 mb-4">
                        <div class="col-md-9">
                            <label class="form-label fw-bold text-muted text-uppercase" style="font-size: 11px; letter-spacing: 0.08em;">Question Statement *</label>
                            <input type="text" name="edit_question_text" id="modal_question_text" class="form-control fw-medium" required maxlength="10000">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-bold text-muted text-uppercase" style="font-size: 11px; letter-spacing: 0.08em;">Sort Order *</label>
                            <input type="number" name="edit_sort_order" id="modal_sort_order" class="form-control fw-bold text-center" min="1" required>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold text-muted text-uppercase" style="font-size: 11px; letter-spacing: 0.08em;">Answer Options (A, B, C, D) *</label>
                    </div>

                    <div class="row g-3" id="modal_options_container">
                        <!-- Dynamic Option Boxes Injected via JS -->
                    </div>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-light border px-4 py-2 rounded-pill fw-semibold btn-sm text-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary px-4 py-2 rounded-pill fw-bold btn-sm shadow-sm">Save Changes</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- JAVASCRIPT FOR MODAL HANDLING -->
<script>
function openEditModal(button) {
    const questionData = JSON.parse(button.getAttribute('data-question'));

    document.getElementById('modal_question_id').value = questionData.id;
    document.getElementById('modal_question_text').value = questionData.question_text || '';
    document.getElementById('modal_sort_order').value = questionData.sort_order || 1;

    const container = document.getElementById('modal_options_container');
    container.innerHTML = '';

    const labels = ['A', 'B', 'C', 'D'];

    if (questionData.options) {
        questionData.options.forEach((opt, index) => {
            const labelName = labels[index] || (index + 1);
            const colDiv = document.createElement('div');
            colDiv.className = 'col-md-6';

            colDiv.innerHTML = `
                <div class="modal-option-box">
                    <div class="modal-option-badge">${labelName}</div>
                    <input type="text" name="edit_options_text[${opt.id}]" class="form-control modal-option-input" value="${escapeHtml(opt.option_text)}" required>
                </div>
            `;
            container.appendChild(colDiv);
        });
    }

    const myModal = new bootstrap.Modal(document.getElementById('editQuestionModal'));
    myModal.show();
}

function escapeHtml(text) {
    if (!text) return '';
    return String(text)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

setTimeout(function () {
    document.querySelectorAll('#success-flash-message, #error-flash-message').forEach(function (alertBox) {
        alertBox.style.transition = 'opacity 0.5s ease';
        alertBox.style.opacity = '0';
        setTimeout(function () {
            alertBox.remove();
        }, 500);
    });
}, 3000);
</script>

<?php
require 'layout/footer.php';
ob_end_flush();
?>
