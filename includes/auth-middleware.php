<?php
/**
 * Shared session and role authorization helpers for the assessment module.
 */

if (!function_exists('app_current_role_id')) {
    function app_current_role_id(): int
    {
        return (int) ($_SESSION['role'] ?? 0);
    }
}

if (!function_exists('app_require_roles')) {
    function app_require_roles(array $allowed_roles, bool $json_response = false, ?array $json_payload = null): int
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        if (empty($_SESSION['user_login'])) {
            if ($json_response) {
                http_response_code(401);
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode($json_payload ?? ['error' => 'Authentication required.']);
                exit;
            }
            header('Location: login.php');
            exit;
        }

        $role_id = app_current_role_id();
        $allowed_roles = array_map('intval', $allowed_roles);
        if (!in_array($role_id, $allowed_roles, true)) {
            http_response_code(403);
            if ($json_response) {
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode($json_payload ?? ['error' => 'Access denied.']);
                exit;
            }
            exit('Access denied.');
        }

        return $role_id;
    }
}

if (!function_exists('app_can_delete_assessment_records')) {
    function app_can_delete_assessment_records(): bool
    {
        return app_current_role_id() === 1;
    }
}

if (!function_exists('app_require_admin_for_delete_post')) {
    function app_require_admin_for_delete_post(array $delete_fields): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            return;
        }

        foreach ($delete_fields as $field) {
            if (array_key_exists((string) $field, $_POST)) {
                if (!app_can_delete_assessment_records()) {
                    http_response_code(403);
                    exit('Access denied. Only administrators can delete records.');
                }
                return;
            }
        }
    }
}

if (!function_exists('app_require_admin_for_delete_action')) {
    function app_require_admin_for_delete_action(string $field, string $delete_value): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
            && isset($_POST[$field])
            && (string) $_POST[$field] === $delete_value
            && !app_can_delete_assessment_records()) {
            http_response_code(403);
            exit('Access denied. Only administrators can delete records.');
        }
    }
}

if (!function_exists('app_require_admin_for_delete_query')) {
    function app_require_admin_for_delete_query(array $delete_fields): void
    {
        foreach ($delete_fields as $field) {
            if (array_key_exists((string) $field, $_GET) && !app_can_delete_assessment_records()) {
                http_response_code(403);
                exit('Access denied. Only administrators can delete records.');
            }
        }
    }
}
