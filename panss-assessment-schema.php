<?php
$panss_schema_sql = "CREATE TABLE IF NOT EXISTS panss_assessments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    patient_id INT NOT NULL,
    clinician_id INT NOT NULL,
    assessment_date DATE NOT NULL,
    positive_score SMALLINT UNSIGNED NOT NULL,
    negative_score SMALLINT UNSIGNED NOT NULL,
    general_score SMALLINT UNSIGNED NOT NULL,
    composite_score SMALLINT NOT NULL,
    score_data LONGTEXT NOT NULL,
    clinical_notes TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_panss_patient_date (patient_id, assessment_date),
    INDEX idx_panss_clinician (clinician_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
$panss_schema_ready = $conn->query($panss_schema_sql);

if (!$panss_schema_ready) {
    error_log('PANSS table initialization failed: ' . $conn->error);
} else {
    $panss_extra_columns = [
        'demographic_data' => "ALTER TABLE panss_assessments ADD COLUMN demographic_data LONGTEXT NULL AFTER clinical_notes",
        'assignment_id'    => "ALTER TABLE panss_assessments ADD COLUMN assignment_id INT NULL AFTER demographic_data",
        'course_id'        => "ALTER TABLE panss_assessments ADD COLUMN course_id INT NULL AFTER assignment_id",
        'lesson_id'        => "ALTER TABLE panss_assessments ADD COLUMN lesson_id INT NULL AFTER course_id",
        'filled_by_type'   => "ALTER TABLE panss_assessments ADD COLUMN filled_by_type VARCHAR(20) NOT NULL DEFAULT 'clinician' AFTER lesson_id",
    ];

    foreach ($panss_extra_columns as $col_name => $alter_sql) {
        $col_check = $conn->query("SHOW COLUMNS FROM panss_assessments LIKE '" . $conn->real_escape_string($col_name) . "'");
        if ($col_check && $col_check->num_rows === 0) {
            $conn->query($alter_sql);
        }
    }
}