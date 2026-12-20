<?php
if (session_status() === PHP_SESSION_NONE) session_start();
ob_start();
require_once __DIR__ . '/includes/auth-middleware.php';
app_require_roles([1, 3]);
require 'config.php';
require_once 'includes/toast-helper.php';

// =========================================================================
// 1. DOWNLOAD SAMPLE CSV
// =========================================================================
if (isset($_GET['download_sample_csv']) && $_GET['download_sample_csv'] === '1') {
    if (ob_get_length()) ob_end_clean();

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="sample_assessment_questions.csv"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['sort_order', 'question_text', 'option_1', 'score_1', 'option_2', 'score_2', 'option_3', 'score_3', 'option_4', 'score_4']);
    fputcsv($out, [1, 'Numbness or tingling', 'Not at all', 0, 'Mildly, but it did not bother me much', 1, 'Moderately - it was not pleasant at times', 2, 'Severely - it bothered me a lot', 3]);
    fputcsv($out, [2, 'Feeling hot', 'Never', 0, 'Sometimes', 1, 'Frequently', 2, '', '']);
    fclose($out);
    exit;
}

$page_title = 'Question Builder - Vimhans Academic';
$error_msg  = '';

if (!isset($_SESSION['qbank_csrf'])) {
    $_SESSION['qbank_csrf'] = bin2hex(random_bytes(32));
}

// Helper: Clean empty Summernote HTML like "<p><br></p>" -> ""
function clean_summernote_html(string $html): string {
    $html = trim($html);
    $plain = trim(str_replace("\xC2\xA0", ' ', html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8')));
    $has_media = (bool) preg_match('/<(img|iframe|video|table)\b/i', $html);
    return ($plain === '' && !$has_media) ? '' : $html;
}

// =========================================================================
// 2. HANDLE POST (Manual Save & CSV Import)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf_token    = $_POST['csrf_token'] ?? '';
    $action        = $_POST['action'] ?? '';
    $assessment_id = (int) ($_POST['assessment_id'] ?? 0);

    if (!is_string($csrf_token) || !hash_equals($_SESSION['qbank_csrf'], $csrf_token)) {
        $error_msg = 'Session expired. Please reload and try again.';
    } elseif ($assessment_id <= 0) {
        $error_msg = 'Please select an Assessment first.';
    } elseif ($action === 'manual_save') {
        $questions = $_POST['questions'] ?? [];

        if (!is_array($questions) || empty($questions)) {
            $error_msg = 'Please add at least one question.';
        } else {
            $conn->begin_transaction();
            try {
                $stmt_check  = $conn->prepare("SELECT id FROM assessment_questions WHERE assessment_id = ? AND question_text = ? LIMIT 1");
                $stmt_q      = $conn->prepare("INSERT INTO assessment_questions (assessment_id, question_text, sort_order) VALUES (?, ?, ?)");
                $stmt_opt    = $conn->prepare("INSERT INTO assessment_options (question_id, option_text, score_value) VALUES (?, ?, ?)");
                $added_count = 0;

                foreach ($questions as $idx => $q) {
                    $q_text  = clean_summernote_html((string) ($q['text'] ?? ''));
                    $q_sort  = max(1, (int) ($q['sort_order'] ?? ($idx + 1)));
                    $options = $q['options'] ?? [];

                    $valid_options = [];
                    if (is_array($options)) {
                        foreach ($options as $opt) {
                            $opt_text  = trim((string) ($opt['text'] ?? ''));
                            $opt_score = (int) ($opt['score'] ?? 0);
                            if ($opt_text !== '') {
                                $valid_options[] = ['text' => $opt_text, 'score' => $opt_score];
                            }
                        }
                    }

                    if (empty($valid_options)) {
                        throw new Exception('Question #' . ($idx + 1) . ' must have at least one option.');
                    }

                    if ($q_text !== '') {
                        $stmt_check->bind_param('is', $assessment_id, $q_text);
                        $stmt_check->execute();
                        $stmt_check->store_result();
                        if ($stmt_check->num_rows > 0) {
                            $plain_preview = mb_substr(trim(strip_tags($q_text)), 0, 60);
                            throw new Exception('Question already exists: "' . htmlspecialchars($plain_preview, ENT_QUOTES, 'UTF-8') . '"');
                        }
                    }

                    $stmt_q->bind_param('isi', $assessment_id, $q_text, $q_sort);
                    $stmt_q->execute();
                    $new_qid = $conn->insert_id;

                    foreach ($valid_options as $vopt) {
                        $stmt_opt->bind_param('isi', $new_qid, $vopt['text'], $vopt['score']);
                        $stmt_opt->execute();
                    }
                    $added_count++;
                }

                $stmt_check->close();
                $stmt_q->close();
                $stmt_opt->close();
                $conn->commit();

                $_SESSION['success_msg'] = "{$added_count} question(s) added successfully!";
                header("Location: view-assessment-questions.php?assessment_id={$assessment_id}");
                exit;
            } catch (Exception $e) {
                $conn->rollback();
                $error_msg = $e->getMessage();
            }
        }
    } elseif ($action === 'csv_import') {
        if (!isset($_FILES['csv_file']) || $_FILES['csv_file']['error'] !== UPLOAD_ERR_OK) {
            $error_msg = 'Please select a valid CSV file.';
        } else {
            $ext = strtolower(pathinfo($_FILES['csv_file']['name'], PATHINFO_EXTENSION));
            if ($ext !== 'csv') {
                $error_msg = 'Only .csv files are allowed.';
            } else {
                $handle = fopen($_FILES['csv_file']['tmp_name'], 'r');
                if (!$handle) {
                    $error_msg = 'Could not read the uploaded CSV file.';
                } else {
                    $conn->begin_transaction();
                    try {
                        $stmt_check  = $conn->prepare("SELECT id FROM assessment_questions WHERE assessment_id = ? AND question_text = ? LIMIT 1");
                        $stmt_q      = $conn->prepare("INSERT INTO assessment_questions (assessment_id, question_text, sort_order) VALUES (?, ?, ?)");
                        $stmt_opt    = $conn->prepare("INSERT INTO assessment_options (question_id, option_text, score_value) VALUES (?, ?, ?)");
                        $row_num     = 0;
                        $added_count = 0;

                        while (($row = fgetcsv($handle, 0, ',')) !== false) {
                            $row_num++;
                            if ($row_num === 1 || trim(implode('', $row)) === '') continue;

                            $q_sort        = max(1, (int) trim((string) ($row[0] ?? $row_num - 1)));
                            $q_text        = trim((string) ($row[1] ?? ''));
                            $valid_options = [];
                            $col_count     = count($row);

                            for ($c = 2; $c < $col_count; $c += 2) {
                                $opt_text  = trim((string) ($row[$c] ?? ''));
                                $opt_score = (int) trim((string) ($row[$c + 1] ?? 0));
                                if ($opt_text !== '') {
                                    $valid_options[] = ['text' => $opt_text, 'score' => $opt_score];
                                }
                            }

                            if (empty($valid_options)) {
                                throw new Exception("CSV Row #{$row_num}: At least one option is required.");
                            }

                            if ($q_text !== '') {
                                $stmt_check->bind_param('is', $assessment_id, $q_text);
                                $stmt_check->execute();
                                $stmt_check->store_result();
                                if ($stmt_check->num_rows > 0) {
                                    throw new Exception("CSV Row #{$row_num}: Duplicate question found.");
                                }
                            }

                            $stmt_q->bind_param('isi', $assessment_id, $q_text, $q_sort);
                            $stmt_q->execute();
                            $new_qid = $conn->insert_id;

                            foreach ($valid_options as $vopt) {
                                $stmt_opt->bind_param('isi', $new_qid, $vopt['text'], $vopt['score']);
                                $stmt_opt->execute();
                            }
                            $added_count++;
                        }

                        fclose($handle);
                        $stmt_check->close();
                        $stmt_q->close();
                        $stmt_opt->close();

                        if ($added_count === 0) {
                            throw new Exception('No valid questions found in CSV.');
                        }

                        $conn->commit();
                        $_SESSION['success_msg'] = "{$added_count} question(s) imported via CSV successfully!";
                        header("Location: view-assessment-questions.php?assessment_id={$assessment_id}");
                        exit;
                    } catch (Exception $e) {
                        if (is_resource($handle)) fclose($handle);
                        $conn->rollback();
                        $error_msg = $e->getMessage();
                    }
                }
            }
        }
    }
}

// =========================================================================
// 3. FETCH ASSESSMENTS WITH EXISTING QUESTION COUNT & MAX SORT ORDER
// =========================================================================
$assessments = [];
$a_res = $conn->query("
    SELECT a.id, a.title, a.code,
           COUNT(q.id) AS existing_count,
           COALESCE(MAX(q.sort_order), 0) AS max_sort_order
    FROM assessments a
    LEFT JOIN assessment_questions q ON q.assessment_id = a.id
    GROUP BY a.id
    ORDER BY a.id DESC
");
if ($a_res) {
    while ($a_row = $a_res->fetch_assoc()) {
        $assessments[] = $a_row;
    }
}

require 'layout/base.php';

if ($error_msg !== '') {
    render_app_toast('error', $error_msg, '', 4000);
}
?>

<!-- Summernote Lite CSS (Bootstrap 5 Compatible) -->
<link href="https://cdn.jsdelivr.net/npm/summernote@0.8.20/dist/summernote-lite.min.css" rel="stylesheet">
<link rel="stylesheet" href="assets/css/add-assessment-questions.css">

<!-- Validation Toast -->
<div id="qbToast" class="qb-toast" role="alert">
    <i class="bi bi-exclamation-circle-fill fs-5"></i>
    <span id="qbToastMsg"></span>
</div>

<div class="container-xl py-3">
    <div class="qb-shell">

        <!-- Header -->
        <div class="card border-0 border-top border-4 border-teal shadow-sm rounded-3 mb-3">
            <div class="card-body py-3 px-3 px-md-4 d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div>
                    <h1 class="h5 fw-bold text-dark mb-0">Question Builder</h1>
                    <p class="text-muted small mb-0">Add rich-formatted questions with auto-collapse view, or bulk import via CSV.</p>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <button type="button" class="btn btn-outline-teal btn-sm px-3 py-2" data-bs-toggle="modal" data-bs-target="#csvImportModal">
                        <i class="bi bi-filetype-csv me-1"></i> Import CSV
                    </button>
                    <a href="view-assessment-questions.php" class="btn btn-outline-secondary btn-sm fw-semibold px-3 py-2">
                        <i class="bi bi-list-ul me-1"></i> View List
                    </a>
                </div>
            </div>
        </div>

        <form method="POST" id="builderForm" novalidate>
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['qbank_csrf']); ?>">
            <input type="hidden" name="action" value="manual_save">

            <!-- Assessment Selector + Smart Existing Questions Guardrail -->
            <div class="card border-0 shadow-sm rounded-3 mb-3">
                <div class="card-body p-3 px-md-4">
                    <div class="row g-2 align-items-end">
                        <div class="col-md-8">
                            <label class="form-label fw-bold small text-dark mb-1" for="mainAssessmentSelect">
                                Select Assessment <span class="text-danger">*</span>
                            </label>
                            <select name="assessment_id" id="mainAssessmentSelect" class="form-select form-select-sm">
                                <option value="">-- Choose Assessment --</option>
                                <?php foreach ($assessments as $a):
                                    $cnt = (int) $a['existing_count'];
                                    $maxOrd = (int) $a['max_sort_order'];
                                    $statusTag = $cnt > 0 ? "[{$cnt} Questions Added]" : "[Empty]";
                                ?>
                                    <option
                                        value="<?php echo (int) $a['id']; ?>"
                                        data-count="<?php echo $cnt; ?>"
                                        data-max-order="<?php echo $maxOrd; ?>"
                                    >
                                        <?php echo htmlspecialchars($a['title']); ?>
                                        <?php echo !empty($a['code']) ? ' (' . htmlspecialchars($a['code']) . ')' : ''; ?>
                                        — <?php echo $statusTag; ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <div class="field-error">This field is required</div>
                        </div>
                        <div class="col-md-4 text-md-end">
                            <button type="button" class="btn btn-light border btn-sm fw-semibold text-secondary" id="toggleAllBtn">
                                <i class="bi bi-arrows-expand me-1"></i> Expand All
                            </button>
                        </div>
                    </div>

                    <!-- Smart Warning Banner when Assessment ALREADY has questions -->
                    <div id="existingAsmtBanner" class="existing-asmt-banner">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <div class="small text-dark">
                                <i class="bi bi-exclamation-triangle-fill text-warning me-1"></i>
                                <strong>Already Configured:</strong> This assessment already has
                                <strong id="existingCountText">0</strong> question(s).
                                New questions will continue from <strong>Order #<span id="nextOrderText">1</span></strong>.
                            </div>
                            <a href="#" id="viewExistingLink" target="_blank" class="btn btn-warning btn-sm fw-semibold text-dark py-1 px-2" style="font-size: 12px;">
                                <i class="bi bi-eye me-1"></i> View Existing
                            </a>
                        </div>
                    </div>

                    <!-- Subtle Info Banner when Assessment is fresh/empty -->
                    <div id="freshAsmtBanner" class="fresh-asmt-banner small text-teal fw-semibold">
                        <i class="bi bi-check-circle-fill me-1"></i>
                        Fresh assessment — no questions added yet. Starting from Order #1.
                    </div>
                </div>
            </div>

            <!-- Adjustable Collapsible Question Cards -->
            <div id="questionsWrapper"></div>

            <!-- Sticky Bottom Bar with Reset All -->
            <div class="qb-sticky-bar d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div class="d-flex align-items-center gap-2">
                    <button type="button" class="btn btn-outline-teal btn-sm px-3 py-2" id="addQuestionBtn">
                        <i class="bi bi-plus-lg me-1"></i> Add Question
                    </button>
                    <span class="text-muted small fw-semibold d-none d-sm-inline" id="qCountBadge">1 Question</span>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <button type="button" class="btn btn-outline-danger btn-sm fw-semibold px-3 py-2" id="resetAllBtn">
                        <i class="bi bi-arrow-counterclockwise me-1"></i> Reset All
                    </button>
                    <button type="submit" class="btn btn-teal btn-sm px-4 py-2">
                        <i class="bi bi-check2-circle me-1"></i> Save Questions
                    </button>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- CSV Import Modal -->
<div class="modal fade" id="csvImportModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" enctype="multipart/form-data" class="modal-content border-0 shadow rounded-3 overflow-hidden" id="csvImportForm" novalidate>
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['qbank_csrf']); ?>">
            <input type="hidden" name="action" value="csv_import">

            <div class="modal-header bg-teal py-2 px-3">
                <h5 class="modal-title fw-bold fs-6"><i class="bi bi-filetype-csv me-1"></i> Import Questions via CSV</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            <div class="modal-body p-3">
                <div class="bg-light border rounded-3 p-2 px-3 mb-3 d-flex justify-content-between align-items-center gap-2">
                    <div class="small">
                        <div class="fw-bold text-dark">1. Download Sample CSV</div>
                        <div class="text-muted" style="font-size: 12px;">Fill questions &amp; options in this format.</div>
                    </div>
                    <a href="add-assessment-questions.php?download_sample_csv=1" class="btn btn-outline-teal btn-sm text-nowrap">
                        <i class="bi bi-download me-1"></i> Sample CSV
                    </a>
                </div>

                <div class="mb-2">
                    <label class="form-label fw-bold small mb-1" for="modalAssessmentSelect">2. Select Assessment <span class="text-danger">*</span></label>
                    <select name="assessment_id" id="modalAssessmentSelect" class="form-select form-select-sm">
                        <option value="">-- Choose Assessment --</option>
                        <?php foreach ($assessments as $a):
                            $cnt = (int) $a['existing_count'];
                            $statusTag = $cnt > 0 ? "[{$cnt} Questions Added]" : "[Empty]";
                        ?>
                            <option value="<?php echo (int) $a['id']; ?>" data-count="<?php echo $cnt; ?>">
                                <?php echo htmlspecialchars($a['title']); ?>
                                <?php echo !empty($a['code']) ? ' (' . htmlspecialchars($a['code']) . ')' : ''; ?>
                                — <?php echo $statusTag; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="field-error">This field is required</div>
                </div>

                <!-- CSV Modal Existing Questions Warning -->
                <div id="csvExistingWarn" class="alert alert-warning py-2 px-3 small mb-3" style="display:none; font-size: 12px;">
                    <i class="bi bi-exclamation-triangle-fill me-1"></i>
                    This assessment already has <strong id="csvExistingCount">0</strong> question(s). Avoid re-uploading duplicate questions.
                </div>

                <label class="form-label fw-bold small mb-1 mt-1">3. Upload CSV File <span class="text-danger">*</span></label>
                <div class="csv-drop" id="csvDrop">
                    <input type="file" name="csv_file" id="csvFileInput" accept=".csv" class="d-none">
                    <i class="bi bi-cloud-arrow-up fs-2 text-teal d-block mb-1"></i>
                    <div class="fw-semibold small text-dark" id="csvFileName">Click here to choose CSV file</div>
                    <div class="text-muted" style="font-size: 11.5px;">Supports dynamic options (2, 3, 4, 5+ per question)</div>
                </div>
                <div class="field-error" id="csvFileError">Please choose a CSV file</div>
            </div>

            <div class="modal-footer bg-light py-2 px-3 d-flex justify-content-between">
                <button type="button" class="btn btn-outline-warning text-dark btn-sm fw-semibold px-3" id="resetCsvModalBtn">
                    <i class="bi bi-arrow-counterclockwise me-1"></i> Reset
                </button>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-outline-secondary btn-sm px-3" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-teal btn-sm px-4"><i class="bi bi-upload me-1"></i> Upload &amp; Import</button>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- Reset Confirmation Modal (Yes / No) -->
<div class="modal fade" id="resetConfirmModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm" style="max-width: 360px;">
        <div class="modal-content border-0 shadow-lg rounded-4 overflow-hidden">
            <div class="modal-body text-center p-4">
                <div class="confirm-icon-circle bg-warning-subtle text-warning">
                    <i class="bi bi-arrow-counterclockwise"></i>
                </div>
                <h5 class="fw-bold text-dark mb-2" id="resetConfirmTitle">Reset?</h5>
                <p class="text-muted small mb-0" id="resetConfirmMsg">Are you sure you want to reset?</p>
            </div>
            <div class="modal-footer border-0 bg-light justify-content-center gap-2 py-3">
                <button type="button" class="btn btn-outline-secondary btn-sm fw-semibold px-4" data-bs-dismiss="modal">No</button>
                <button type="button" class="btn btn-danger btn-sm fw-semibold px-4" id="resetConfirmYesBtn">Yes, Reset</button>
            </div>
        </div>
    </div>
</div>

<?php require 'layout/footer.php'; ?>

<!-- Summernote Lite JS -->
<script src="https://cdn.jsdelivr.net/npm/summernote@0.8.20/dist/summernote-lite.min.js"></script>
<script>window.QB_CAN_REMOVE_ITEMS = <?php echo app_can_delete_assessment_records() ? 'true' : 'false'; ?>;</script>
<script src="assets/js/add-assessment-questions.js"></script>

<?php ob_end_flush(); ?>
