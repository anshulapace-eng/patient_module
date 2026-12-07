<?php
if (!function_exists('assessment_token_resolve')) {
    function assessment_token_resolve($conn, $token, $expectedForm)
    {
        if (!is_string($token) || !preg_match('/^[a-f0-9]{32}$/i', $token)) {
            return ['status' => 'invalid'];
        }

        $stmt = $conn->prepare(
            'SELECT aa.id AS assignment_id, aa.patient_id, aa.assessment_id, aa.status AS assignment_status, a.form_url
             FROM assigned_assessments aa
             INNER JOIN assessments a ON a.id = aa.assessment_id
             INNER JOIN users u ON u.id = aa.patient_id
                AND u.role_id = 2
                AND u.patient_id = ' . (int) PATIENT_SCOPE_ID . '
             WHERE aa.access_token = ?
             LIMIT 1'
        );
        if (!$stmt) {
            error_log('Assessment token validation prepare failed: ' . $conn->error);
            return ['status' => 'error'];
        }

        $stmt->bind_param('s', $token);
        if (!$stmt->execute()) {
            error_log('Assessment token validation failed: ' . $stmt->error);
            $stmt->close();
            return ['status' => 'error'];
        }
        $assignment = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$assignment) {
            return ['status' => 'invalid'];
        }

        $form_path = parse_url((string) ($assignment['form_url'] ?? ''), PHP_URL_PATH);
        if (!is_string($form_path) || strcasecmp(basename($form_path), basename($expectedForm)) !== 0) {
            return ['status' => 'invalid'];
        }

        $assignment['status'] = strcasecmp((string) $assignment['assignment_status'], 'completed') === 0
            ? 'completed'
            : 'valid';
        return $assignment;
    }
}

if (!function_exists('assessment_token_prevent_caching')) {
    function assessment_token_prevent_caching()
    {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
    }
}

if (!function_exists('assessment_token_assignment_completed')) {
    function assessment_token_assignment_completed($conn, $assignmentId)
    {
        $stmt = $conn->prepare("UPDATE assigned_assessments SET status = 'completed' WHERE id = ? LIMIT 1");
        if (!$stmt) {
            error_log('Assessment token completion prepare failed: ' . $conn->error);
            return false;
        }

        $assignmentId = (int) $assignmentId;
        $stmt->bind_param('i', $assignmentId);
        $updated = $stmt->execute();
        if (!$updated) {
            error_log('Assessment token completion update failed: ' . $stmt->error);
        }
        $stmt->close();
        return $updated;
    }
}

if (!function_exists('assessment_token_redirect_success')) {
    function assessment_token_redirect_success($token, $message)
    {
        $page = basename((string) ($_SERVER['SCRIPT_NAME'] ?? 'assessment-form.php'));
        $sessionKey = 'assessment_token_success_' . md5($page . '|' . $token);
        $_SESSION[$sessionKey] = (string) $message;
        header('Location: ' . $page . '?' . http_build_query([
            'token' => $token,
            'submitted' => '1',
        ]));
        exit;
    }
}

if (!function_exists('assessment_token_consume_success')) {
    function assessment_token_consume_success($token)
    {
        if (($_GET['submitted'] ?? '') !== '1' || !is_string($token) || $token === '') {
            return '';
        }

        $page = basename((string) ($_SERVER['SCRIPT_NAME'] ?? 'assessment-form.php'));
        $sessionKey = 'assessment_token_success_' . md5($page . '|' . $token);
        $message = is_string($_SESSION[$sessionKey] ?? null) ? $_SESSION[$sessionKey] : '';
        unset($_SESSION[$sessionKey]);
        return $message;
    }
}

if (!function_exists('assessment_token_page_success_message')) {
    function assessment_token_page_success_message($token, $isCompleted)
    {
        if ($isCompleted) {
            $flashMessage = assessment_token_consume_success($token);
            if ($flashMessage !== '') {
                return $flashMessage;
            }

            return 'This assessment has already been submitted successfully.';
        }

        return assessment_token_consume_success($token);
    }
}
