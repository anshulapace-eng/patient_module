<?php
if (!function_exists('render_app_toast')) {
    function render_app_toast(string $type, string $message, string $redirect_url = '', int $duration = 2500, string $title = ''): void
    {
        if (trim($message) === '') {
            return;
        }

        $type = in_array($type, ['success', 'error', 'warning'], true) ? $type : 'success';
        $default_titles = [
            'success' => 'Success!',
            'error'   => 'Error!',
            'warning' => 'Warning!',
        ];
        $icons = [
            'success' => 'fa-check',
            'error'   => 'fa-triangle-exclamation',
            'warning' => 'fa-circle-exclamation',
        ];

        $final_title = $title !== '' ? $title : $default_titles[$type];
        $icon = $icons[$type];
        $role = $type === 'error' ? 'alert' : 'status';
        $live = $type === 'error' ? 'assertive' : 'polite';

        echo '<div class="app-toast-container">';
        echo '<div class="app-toast app-toast-' . $type . '" data-auto-init="true"'
            . ' data-duration="' . (int) $duration . '"'
            . ' data-redirect="' . htmlspecialchars($redirect_url, ENT_QUOTES, 'UTF-8') . '"'
            . ' role="' . $role . '" aria-live="' . $live . '">';
        echo '<span class="app-toast-icon" aria-hidden="true"><i class="fa-solid ' . $icon . '"></i></span>';
        echo '<span class="app-toast-copy">'
            . '<strong class="app-toast-title">' . htmlspecialchars($final_title, ENT_QUOTES, 'UTF-8') . '</strong>'
            . '<span class="app-toast-message">' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</span>'
            . '</span>';
        echo '<span class="app-toast-progress" aria-hidden="true"></span>';
        echo '</div>';
        echo '</div>';
    }
}