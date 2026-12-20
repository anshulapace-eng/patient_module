<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
ob_start();

require_once __DIR__ . '/includes/auth-middleware.php';
$current_role = app_require_roles([1, 3]);
$page_title = "Assign Assessments - Vimhans Academic";
require('layout/base.php');

include 'config.php';
$success_msg     = '';
$error_msg       = '';
$generated_links = [];
if (!isset($_SESSION['assignment_csrf'])) {
    $_SESSION['assignment_csrf'] = bin2hex(random_bytes(32));
}

// Ensure `access_token` and `form_url` columns exist
$has_form_url = false;
if (isset($conn)) {
    $col_chk = $conn->query("SHOW COLUMNS FROM assigned_assessments LIKE 'access_token'");
    if ($col_chk && $col_chk->num_rows === 0) {
        $conn->query("ALTER TABLE assigned_assessments ADD COLUMN access_token VARCHAR(64) NULL UNIQUE AFTER status");
    }

    $form_url_chk = $conn->query("SHOW COLUMNS FROM assessments LIKE 'form_url'");
    if ($form_url_chk && $form_url_chk->num_rows > 0) {
        $has_form_url = true;
    } else {
        try {
            $conn->query("ALTER TABLE assessments ADD COLUMN form_url VARCHAR(255) NULL DEFAULT NULL AFTER title");
            $has_form_url = true;
        } catch (Throwable $e) {
            $has_form_url = false;
        }
    }
}

// Helper: Build full shareable URL dynamically (works on localhost & live domain)
function build_assessment_link(string $form_url, string $token): string {
    $scheme   = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host     = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $base_dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
    $target   = trim($form_url) !== '' ? ltrim(trim($form_url), '/') : 'take-assessment.php';
    $sep      = (strpos($target, '?') !== false) ? '&' : '?';
    return "{$scheme}://{$host}{$base_dir}/{$target}{$sep}token=" . urlencode($token);
}

$assessments = [];
$assessments_map = [];
if (isset($conn)) {
    $select_cols = $has_form_url ? "id, title, form_url" : "id, title, '' AS form_url";
    $res = $conn->query("SELECT {$select_cols} FROM assessments ORDER BY id ASC");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $assessments[] = $row;
            $assessments_map[(int) $row['id']] = $row;
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['assign_assessments'])) {
    $patient_type   = $_POST['patient_type'] ?? 'existing';
    $patient_id     = 0;
    $assessment_ids = (isset($_POST['assessment_ids']) && is_array($_POST['assessment_ids'])) ? $_POST['assessment_ids'] : [];
    $csrf_token     = $_POST['csrf_token'] ?? '';

    if (!is_string($csrf_token) || !hash_equals($_SESSION['assignment_csrf'], $csrf_token)) {
        $error_msg = 'Session expired. Please reload and try again.';
    } elseif ($current_role === 3 && $patient_type === 'new') {
        $error_msg = 'Doctors and therapists can assign assessments only to existing registered patients.';
    } elseif (empty($assessment_ids)) {
        $error_msg = "Please select at least one assessment to assign.";
    } else {
        if ($patient_type === 'new') {
            $first_name   = trim((string) ($_POST['first_name'] ?? ''));
            $last_name    = trim((string) ($_POST['last_name'] ?? '.'));
            $phone        = trim((string) ($_POST['phone'] ?? ''));
            $email        = trim((string) ($_POST['email'] ?? ''));
            $address      = trim((string) ($_POST['address'] ?? ''));
            $raw_password = trim((string) ($_POST['password'] ?? ''));
            $password_to_store = !empty($raw_password) ? sha1($raw_password) : sha1('12345678');

            if ($first_name === '' || $phone === '') {
                $error_msg = "First name and mobile number are required.";
            } else {
                $check = $conn->prepare("SELECT id FROM users WHERE phone = ? LIMIT 1");
                if ($check) {
                    $check->bind_param("s", $phone);
                    $check->execute();
                    $check->store_result();

                    if ($check->num_rows > 0) {
                        $error_msg = "This phone number is already registered! Please use 'Existing Registered Patient' option.";
                    } elseif (!empty($email)) {
                        $check_email = $conn->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
                        if ($check_email) {
                            $check_email->bind_param("s", $email);
                            $check_email->execute();
                            $check_email->store_result();

                            if ($check_email->num_rows > 0) {
                                $error_msg = "This email address is already registered! Please use another email or log in.";
                            }
                            $check_email->close();
                        }
                    }
                    $check->close();
                } else {
                    $error_msg = "Could not verify patient details. Please try again.";
                }
            }

            if (empty($error_msg)) {
                $stmt_ins = $conn->prepare("INSERT INTO users (first_name, last_name, phone, email, address, password, status, role_id, patient_id) VALUES (?, ?, ?, ?, ?, ?, 1, 2, " . PATIENT_SCOPE_ID . ")");
                if ($stmt_ins) {
                    $stmt_ins->bind_param("ssssss", $first_name, $last_name, $phone, $email, $address, $password_to_store);
                    if ($stmt_ins->execute()) {
                        $patient_id = $conn->insert_id;
                    } else {
                        $error_msg = "The patient could not be registered. Please try again.";
                    }
                    $stmt_ins->close();
                } else {
                    $error_msg = "The patient could not be registered. Please try again.";
                }
            }
        } else {
            $patient_id = intval($_POST['existing_patient_id'] ?? 0);
            if ($patient_id === 0) {
                $error_msg = "Please search and select a valid patient.";
            }
        }

        if ($patient_id > 0 && empty($error_msg)) {
            $patient_check = $conn->prepare(
                "SELECT id FROM users WHERE id = ? AND role_id = 2 AND patient_id = " . PATIENT_SCOPE_ID . " LIMIT 1"
            );
            if (!$patient_check) {
                $error_msg = "The selected patient could not be validated. Please try again.";
            } else {
                $patient_check->bind_param("i", $patient_id);
                $patient_check->execute();
                $patient_check->store_result();
                if ($patient_check->num_rows !== 1) {
                    $error_msg = "Please select a valid patient.";
                }
                $patient_check->close();
            }
        }

        if ($patient_id > 0 && empty($error_msg)) {
            $newly_assigned_count  = 0;
            $already_pending_count = 0;

            $check_stmt  = $conn->prepare("SELECT id, access_token FROM assigned_assessments WHERE patient_id = ? AND assessment_id = ? AND status = 'Pending' LIMIT 1");
            $stmt_assign = $assignment_owner_ready
                ? $conn->prepare("INSERT INTO assigned_assessments (patient_id, assessment_id, status, access_token, assigned_by) VALUES (?, ?, 'Pending', ?, ?)")
                : false;
            $assigned_by = (int) ($_SESSION['user_id'] ?? 0);

            if (!$check_stmt) {
                $error_msg = 'Could not verify existing assignments. Please try again.';
            } else {
                foreach ($assessment_ids as $a_id) {
                    $a_id = (int) $a_id;
                    if ($a_id < 1) {
                        continue;
                    }
                    $check_stmt->bind_param("ii", $patient_id, $a_id);
                    $check_stmt->execute();
                    $check_res = $check_stmt->get_result();

                    if ($check_res && $check_res->num_rows > 0) {
                        $already_pending_count++;
                    } else {
                        $token = bin2hex(random_bytes(16));
                        if (!$stmt_assign) {
                            $error_msg = 'Assignment ownership could not be saved. Please contact the system administrator.';
                            break;
                        }
                        $stmt_assign->bind_param("iisi", $patient_id, $a_id, $token, $assigned_by);
                        if ($stmt_assign->execute()) {
                            $newly_assigned_count++;
                            $asmt_info = $assessments_map[$a_id] ?? ['title' => 'Assessment #' . $a_id, 'form_url' => ''];
                            $generated_links[] = [
                                'title' => $asmt_info['title'],
                                'url'   => build_assessment_link((string) ($asmt_info['form_url'] ?? ''), $token),
                            ];
                        }
                    }
                }
                $check_stmt->close();
            }

            if ($stmt_assign) {
                $stmt_assign->close();
            }

            if ($newly_assigned_count > 0 && $already_pending_count === 0) {
                $success_msg = "$newly_assigned_count Assessment(s) successfully assigned to the patient!";
            } elseif ($newly_assigned_count > 0 && $already_pending_count > 0) {
                $success_msg = "$newly_assigned_count assessment(s) assigned! ($already_pending_count skipped because they are already 'Pending').";
            } elseif ($newly_assigned_count === 0 && $already_pending_count > 0) {
                $error_msg = "Selected assessment(s) are already 'Pending' for this patient. Patient must complete them first.";
            } elseif (empty($error_msg)) {
                $error_msg = "Failed to assign assessments. Please try again.";
            }
        }
    }
}
?>

<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />

<style>
    :root {
        --primary: #0f766e;
        --primary-dark: #115e59;
        --bg: #f8fafc;
        --card: #ffffff;
        --border: #cbd5e1;
    }
    body { background-color: var(--bg); font-family: 'Plus Jakarta Sans', sans-serif; color: #0f172a; }
    .main-container { max-width: 820px; margin: 28px auto; padding: 0 15px; }
    .custom-card {
        background: var(--card);
        padding: 24px 28px;
        border-radius: 12px;
        box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05);
        border: 1px solid #e2e8f0;
        margin-bottom: 20px;
    }
    .section-title {
        font-size: 16px;
        font-weight: 800;
        border-bottom: 2px solid var(--primary);
        display: inline-block;
        padding-bottom: 5px;
        margin-bottom: 18px;
        color: var(--primary);
    }
    .select2-container .select2-selection--single {
        min-height: 42px;
        border: 1px solid var(--border);
        border-radius: 6px;
        padding: 4px;
        font-size: 14px;
    }
    .select2-container--default .select2-selection--single .select2-selection__arrow { height: 40px; }
    .btn-custom {
        background: var(--primary);
        color: #fff;
        font-weight: 700;
        padding: 12px 20px;
        border-radius: 8px;
        border: none;
        width: 100%;
        transition: all 0.2s;
        font-size: 15px;
    }
    .btn-custom:hover { background: var(--primary-dark); color: white; }
    .form-label {
        font-size: 12px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.05em;
        color: #64748b;
        margin-bottom: 6px;
    }
    .form-control { border-radius: 6px; font-size: 14px; padding: 9px 12px; border-color: var(--border); }
    .form-control:focus { border-color: var(--primary); box-shadow: 0 0 0 3px rgba(15, 118, 110, 0.12); }
    .radio-group { display: flex; gap: 12px; margin-bottom: 20px; flex-wrap: wrap; }
    .radio-card {
        flex: 1;
        min-width: 240px;
        border: 1.5px solid var(--border);
        padding: 14px;
        border-radius: 8px;
        cursor: pointer;
        transition: all 0.2s;
        display: flex;
        align-items: center;
        gap: 10px;
        background: #fff;
        margin: 0;
    }
    .radio-card.active { border-color: var(--primary); background: #f0fdfa; color: var(--primary); font-weight: 700; }
    input[type="radio"], input[type="checkbox"] { cursor: pointer; width: 17px; height: 17px; accent-color: var(--primary); }
    .assessments-box { max-height: 240px; overflow-y: auto; border: 1px solid var(--border); border-radius: 8px; padding: 12px; background: #fafafa; }
    .assessment-item { display: flex; align-items: center; gap: 10px; padding: 7px 10px; border-radius: 6px; cursor: pointer; }
    .assessment-item:hover { background: #f0fdfa; }
    .gen-link-box { background: #f0fdfa; border: 1px solid #99f6e4; border-left: 4px solid #0f766e; border-radius: 10px; padding: 16px; margin-bottom: 20px; }
</style>

<div class="main-container">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <h2 class="h4 fw-bold mb-0">Assign Assessments</h2>
        <a href="assigned-assessments.php" class="btn btn-outline-secondary btn-sm fw-semibold px-3 py-2">
            <i class="bi bi-table me-1"></i> View Assigned Records
        </a>
    </div>

    <?php if ($success_msg): ?>
        <div class="alert alert-success fw-semibold border-0 shadow-sm">
            <i class="bi bi-check-circle-fill me-1"></i> <?php echo htmlspecialchars($success_msg, ENT_QUOTES, 'UTF-8'); ?>
        </div>
    <?php endif; ?>
    <?php if ($error_msg): ?>
        <div class="alert alert-danger fw-semibold border-0 shadow-sm">
            <i class="bi bi-exclamation-triangle-fill me-1"></i> <?php echo htmlspecialchars($error_msg, ENT_QUOTES, 'UTF-8'); ?>
        </div>
    <?php endif; ?>

    <!-- Generated Shareable Links Card -->
    <?php if (!empty($generated_links)): ?>
        <div class="gen-link-box shadow-sm">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <span class="fw-bold text-dark small text-uppercase">
                    <i class="bi bi-link-45deg text-success fs-5 align-middle"></i> Generated Assessment Link(s)
                </span>
                <a href="assigned-assessments.php" class="small fw-bold text-decoration-none" style="color:#0f766e;">
                    View All in Table &rarr;
                </a>
            </div>
            <?php foreach ($generated_links as $lnk): ?>
                <div class="bg-white border rounded-2 p-2 mb-2">
                    <div class="fw-bold small text-dark mb-1"><?php echo htmlspecialchars($lnk['title'], ENT_QUOTES, 'UTF-8'); ?></div>
                    <div class="input-group input-group-sm">
                        <input type="text" class="form-control bg-light" value="<?php echo htmlspecialchars($lnk['url'], ENT_QUOTES, 'UTF-8'); ?>" readonly>
                        <button type="button" class="btn btn-outline-secondary btn-copy-link" data-link="<?php echo htmlspecialchars($lnk['url'], ENT_QUOTES, 'UTF-8'); ?>">
                            <i class="bi bi-clipboard"></i> Copy
                        </button>
                        <a href="<?php echo htmlspecialchars($lnk['url'], ENT_QUOTES, 'UTF-8'); ?>" target="_blank" class="btn btn-success">
                            <i class="bi bi-box-arrow-up-right"></i> Open
                        </a>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <form method="POST" action="">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['assignment_csrf'], ENT_QUOTES, 'UTF-8'); ?>">
        <!-- 1. PATIENT SELECTION CARD -->
        <div class="custom-card">
            <div class="section-title">1. Patient Details</div>

            <?php if ($current_role === 1): ?>
                <div class="radio-group">
                    <label class="radio-card active" id="lbl_existing">
                        <input type="radio" name="patient_type" value="existing" checked> Existing Registered Patient
                    </label>
                    <label class="radio-card" id="lbl_new">
                        <input type="radio" name="patient_type" value="new"> Register New Patient
                    </label>
                </div>
            <?php endif; ?>

            <div id="existing_patient_section">
                <label class="form-label">Search Patient (By Phone or Name) *</label>
                <select name="existing_patient_id" id="patient_search" class="form-control" required style="width: 100%;">
                    <option value=""></option>
                </select>
                <small class="text-muted d-block mt-2">Start typing a mobile number or name to search...</small>
            </div>

            <?php if ($current_role === 1): ?>
            <div id="new_patient_section" style="display: none;">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label">First Name *</label>
                        <input type="text" name="first_name" id="req_fname" class="form-control" placeholder="E.g. Rahul">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Last Name</label>
                        <input type="text" name="last_name" class="form-control" placeholder="E.g. Sharma">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Mobile Number *</label>
                        <input type="text" name="phone" id="req_phone" class="form-control" placeholder="10 digit number">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Email Address</label>
                        <input type="email" name="email" class="form-control" placeholder="Optional">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Password</label>
                        <input type="password" name="password" class="form-control" placeholder="Leave blank for default (12345678)">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Address</label>
                        <input type="text" name="address" class="form-control" placeholder="City / Area">
                    </div>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <!-- 2. ASSESSMENT ASSIGNMENT CARD -->
        <div class="custom-card">
            <div class="section-title">2. Select Assessments</div>
            <div class="d-flex justify-content-between align-items-center mb-2">
                <label class="form-label mb-0">Choose Assessment(s) to Assign *</label>
                <div>
                    <button type="button" id="select_all_btn" class="btn btn-sm btn-outline-success py-0 px-2">Select All</button>
                    <button type="button" id="deselect_all_btn" class="btn btn-sm btn-outline-secondary py-0 px-2 ms-1">Deselect All</button>
                </div>
            </div>

            <div class="assessments-box">
                <?php if (empty($assessments)): ?>
                    <p class="text-muted text-center my-2">No assessments found in database.</p>
                <?php else: ?>
                    <?php foreach ($assessments as $asm): ?>
                        <label class="assessment-item w-100 mb-1">
                            <input type="checkbox" name="assessment_ids[]" value="<?php echo (int) $asm['id']; ?>" class="assessment-checkbox">
                            <span class="fw-medium text-dark"><?php echo htmlspecialchars($asm['title'], ENT_QUOTES, 'UTF-8'); ?></span>
                        </label>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
            <small class="text-muted d-block mt-2">You can select multiple assessments via checkboxes.</small>

            <button type="submit" name="assign_assessments" class="btn-custom mt-4">
                Assign Assessments &amp; Generate Link
            </button>
        </div>
    </form>
</div>

<?php require('layout/footer.php'); ?>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script>
$(document).ready(function () {
    $('#patient_search').select2({
        placeholder: 'Search patient by phone number or name...',
        allowClear: true,
        width: '100%',
        minimumInputLength: 2,
        ajax: {
            url: 'ajax_get_users.php',
            dataType: 'json',
            delay: 300,
            data: function (params) { return { q: params.term }; },
            processResults: function (data) { return { results: data }; },
            cache: true
        }
    });

    $('#select_all_btn').on('click', function () { $('.assessment-checkbox').prop('checked', true); });
    $('#deselect_all_btn').on('click', function () { $('.assessment-checkbox').prop('checked', false); });

    $('input[name="patient_type"]').on('change', function () {
        var selectedVal = $(this).val();
        $('.radio-card').removeClass('active');
        $(this).closest('.radio-card').addClass('active');

        if (selectedVal === 'new') {
            $('#existing_patient_section').hide();
            $('#new_patient_section').fadeIn();
            $('#new_patient_section :input').prop('disabled', false);
            $('#patient_search').prop('disabled', true);
            $('#req_fname, #req_phone').prop('required', true);
            $('#patient_search').prop('required', false);
        } else {
            $('#new_patient_section').hide();
            $('#existing_patient_section').fadeIn();
            $('#new_patient_section :input').prop('disabled', true);
            $('#patient_search').prop('disabled', false);
            $('#req_fname, #req_phone').prop('required', false);
            $('#patient_search').prop('required', true);
        }
    });

    $('input[name="patient_type"]:checked').trigger('change');

    // Copy generated link
    $(document).on('click', '.btn-copy-link', function () {
        const $btn = $(this);
        const link = $btn.data('link');
        navigator.clipboard.writeText(link).then(function () {
            const orig = $btn.html();
            $btn.html('<i class="bi bi-check2"></i> Copied').addClass('btn-success text-white').removeClass('btn-outline-secondary');
            setTimeout(function () {
                $btn.html(orig).removeClass('btn-success text-white').addClass('btn-outline-secondary');
            }, 1800);
        });
    });
});
</script>
<?php ob_end_flush(); ?>
