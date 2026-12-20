<?php
session_start();
header('Content-Type: application/json; charset=UTF-8');
require_once __DIR__ . '/includes/auth-middleware.php';
app_require_roles([1,3], true);

require 'config.php';
require 'assessment-demographics.php';

$patientId = filter_var($_GET['patient_id'] ?? 0, FILTER_VALIDATE_INT);
$patientId = $patientId === false ? 0 : (int) $patientId;

if ($patientId < 1) {
    echo json_encode(['success' => false, 'data' => assessment_demographics_normalize([])]);
    exit;
}

$data = assessment_demographics_load_for_patient($conn, $patientId);
echo json_encode(['success' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
