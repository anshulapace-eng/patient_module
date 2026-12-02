<?php

if (!function_exists('assessment_session_ensure_schema')) {
    function assessment_session_ensure_schema($conn, $tableName)
    {
        $allowedTables = [
            'assessment_responses',
            'bprs_assessments',
            'panss_assessments',
            'ymrs_assessments',
            'ace_iii_assessments',
        ];
        if (!in_array($tableName, $allowedTables, true)) {
            return false;
        }

        $assessmentColumnAdded = false;
        if ($tableName === 'assessment_responses') {
            $assessmentColumn = $conn->query("SHOW COLUMNS FROM `assessment_responses` LIKE 'assessment_id'");
            if (!$assessmentColumn) {
                error_log('Assessment session assessment_id check failed: ' . $conn->error);
                return false;
            }
            $assessmentColumnAdded = $assessmentColumn->num_rows === 0;
            if ($assessmentColumnAdded) {
                if (!$conn->query('ALTER TABLE assessment_responses ADD COLUMN assessment_id INT UNSIGNED NULL AFTER assignment_id')) {
                    error_log('Assessment session assessment_id migration failed: ' . $conn->error);
                    $assessmentColumn->free();
                    return false;
                }
            }
            $assessmentColumn->free();
        }

        $column = $conn->query("SHOW COLUMNS FROM `{$tableName}` LIKE 'session_number'");
        if (!$column) {
            error_log('Assessment session column check failed for ' . $tableName . ': ' . $conn->error);
            return false;
        }
        $columnAdded = $column->num_rows === 0;
        $column->free();

        if ($columnAdded && !$conn->query("ALTER TABLE `{$tableName}` ADD COLUMN session_number INT UNSIGNED NULL AFTER patient_id")) {
            error_log('Assessment session column migration failed for ' . $tableName . ': ' . $conn->error);
            return false;
        }

        if ($tableName === 'assessment_responses' && ($columnAdded || $assessmentColumnAdded)) {
            if (!$conn->query(
                'UPDATE assessment_responses ar
                 INNER JOIN assigned_assessments aa ON aa.id = ar.assignment_id AND aa.patient_id = ar.patient_id
                 SET ar.assessment_id = aa.assessment_id
                 WHERE ar.assessment_id IS NULL'
            )) {
                error_log('Assessment session legacy type migration failed: ' . $conn->error);
                return false;
            }
        }

        $notDraftCondition = $tableName === 'ace_iii_assessments' ? " AND status <> 'Draft'" : '';
        $nullRows = $conn->query(
            "SELECT id FROM `{$tableName}` WHERE session_number IS NULL{$notDraftCondition} LIMIT 1"
        );
        if (!$nullRows) {
            error_log('Assessment session migration check failed for ' . $tableName . ': ' . $conn->error);
            return false;
        }
        $hasNullRows = $nullRows->num_rows > 0;
        $nullRows->free();
        if (!$hasNullRows) {
            return true;
        }

        $scopeColumn = $tableName === 'assessment_responses' ? ', assessment_id' : '';
        $maxRows = $conn->query(
            "SELECT patient_id{$scopeColumn}, MAX(session_number) AS max_number
             FROM `{$tableName}`
             WHERE session_number IS NOT NULL{$notDraftCondition}
             GROUP BY patient_id" . ($scopeColumn !== '' ? ', assessment_id' : '')
        );
        if (!$maxRows) {
            error_log('Assessment session max lookup failed for ' . $tableName . ': ' . $conn->error);
            return false;
        }
        $counts = [];
        while ($row = $maxRows->fetch_assoc()) {
            $key = (int) $row['patient_id'];
            if ($tableName === 'assessment_responses') {
                $key .= ':' . (int) ($row['assessment_id'] ?? 0);
            }
            $counts[$key] = (int) $row['max_number'];
        }
        $maxRows->free();

        $rows = $conn->query(
            "SELECT id, patient_id{$scopeColumn}
             FROM `{$tableName}`
             WHERE session_number IS NULL{$notDraftCondition}
             ORDER BY patient_id ASC" . ($scopeColumn !== '' ? ', assessment_id ASC' : '') . ', id ASC'
        );
        if (!$rows) {
            error_log('Assessment session legacy record lookup failed for ' . $tableName . ': ' . $conn->error);
            return false;
        }
        $update = $conn->prepare("UPDATE `{$tableName}` SET session_number = ? WHERE id = ?");
        if (!$update) {
            error_log('Assessment session backfill prepare failed for ' . $tableName . ': ' . $conn->error);
            $rows->free();
            return false;
        }

        while ($row = $rows->fetch_assoc()) {
            if ($tableName === 'ace_iii_assessments' && ($row['status'] ?? '') === 'Draft') {
                continue;
            }

            $key = (int) $row['patient_id'];
            if ($tableName === 'assessment_responses') {
                $key .= ':' . (int) ($row['assessment_id'] ?? 0);
            }
            $counts[$key] = ($counts[$key] ?? 0) + 1;
            $sessionNumber = $counts[$key];
            $recordId = (int) $row['id'];
            $update->bind_param('ii', $sessionNumber, $recordId);
            if (!$update->execute()) {
                error_log('Assessment session backfill failed for ' . $tableName . ': ' . $update->error);
                $update->close();
                $rows->free();
                return false;
            }
        }

        $update->close();
        $rows->free();
        return true;
    }
}

if (!function_exists('assessment_session_next_number')) {
    function assessment_session_next_number($conn, $tableName, $patientId, $assessmentId = null)
    {
        $patientId = (int) $patientId;
        if ($patientId < 1) {
            return 0;
        }

        $allowedTables = [
            'assessment_responses',
            'bprs_assessments',
            'panss_assessments',
            'ymrs_assessments',
            'ace_iii_assessments',
        ];
        if (!in_array($tableName, $allowedTables, true)) {
            return false;
        }

        $sql = "SELECT COALESCE(MAX(session_number), 0) + 1 AS next_number
                FROM `{$tableName}` WHERE patient_id = ?";
        if ($tableName === 'assessment_responses') {
            $sql .= ' AND assessment_id = ?';
        } elseif ($tableName === 'ace_iii_assessments') {
            $sql .= " AND status <> 'Draft'";
        }

        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            error_log('Assessment session number prepare failed for ' . $tableName . ': ' . $conn->error);
            return false;
        }
        if ($tableName === 'assessment_responses') {
            $assessmentId = (int) $assessmentId;
            $stmt->bind_param('ii', $patientId, $assessmentId);
        } else {
            $stmt->bind_param('i', $patientId);
        }
        if (!$stmt->execute()) {
            error_log('Assessment session number lookup failed for ' . $tableName . ': ' . $stmt->error);
            $stmt->close();
            return false;
        }
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return (int) ($row['next_number'] ?? 0);
    }
}

if (!function_exists('assessment_session_next_numbers')) {
    function assessment_session_next_numbers($conn, $tableName, $assessmentId = null)
    {
        $allowedTables = [
            'assessment_responses',
            'bprs_assessments',
            'panss_assessments',
            'ymrs_assessments',
            'ace_iii_assessments',
        ];
        if (!in_array($tableName, $allowedTables, true)) {
            return false;
        }

        $sql = "SELECT session_rows.patient_id, COALESCE(MAX(session_rows.session_number), 0) + 1 AS next_number
                FROM `{$tableName}` AS session_rows
                INNER JOIN users AS session_patients
                    ON session_patients.id = session_rows.patient_id
                    AND session_patients.role_id = 2
                    AND session_patients.patient_id = " . (int) PATIENT_SCOPE_ID;
        if ($tableName === 'assessment_responses') {
            $sql .= ' WHERE session_rows.assessment_id = ?';
        } elseif ($tableName === 'ace_iii_assessments') {
            $sql .= " WHERE session_rows.status <> 'Draft'";
        }
        $sql .= ' GROUP BY session_rows.patient_id';

        if ($tableName === 'assessment_responses') {
            $stmt = $conn->prepare($sql);
            if (!$stmt) {
                error_log('Assessment session map prepare failed for ' . $tableName . ': ' . $conn->error);
                return false;
            }
            $assessmentId = (int) $assessmentId;
            $stmt->bind_param('i', $assessmentId);
            if (!$stmt->execute()) {
                error_log('Assessment session map lookup failed for ' . $tableName . ': ' . $stmt->error);
                $stmt->close();
                return false;
            }
            $rows = $stmt->get_result();
        } else {
            $rows = $conn->query($sql);
            if (!$rows) {
                error_log('Assessment session map lookup failed for ' . $tableName . ': ' . $conn->error);
                return false;
            }
        }

        $nextNumbers = [];
        while ($row = $rows->fetch_assoc()) {
            $nextNumbers[(int) $row['patient_id']] = (int) $row['next_number'];
        }
        if ($tableName === 'assessment_responses') {
            $stmt->close();
        } else {
            $rows->free();
        }

        return $nextNumbers;
    }
}

if (!function_exists('assessment_session_field')) {
    function assessment_session_field($sessionNumber, $fieldId = 'session_number', $emptyLabel = 'Select a patient')
    {
        $fieldId = htmlspecialchars($fieldId, ENT_QUOTES, 'UTF-8');
        $number = (int) $sessionNumber;
        $ready = $number > 0;
        $formatted = $ready ? 'Session ' . str_pad((string) $number, 2, '0', STR_PAD_LEFT) : htmlspecialchars($emptyLabel, ENT_QUOTES, 'UTF-8');
        $tag = !$ready ? 'Auto' : ($number === 1 ? 'Baseline' : 'Follow-up');
        $tagClass = !$ready ? 'is-idle' : ($number === 1 ? 'is-baseline' : 'is-followup');

        return '<style>
            .assessment-session-box{display:flex;align-items:center;justify-content:space-between;gap:8px;min-height:41px;padding:4px 10px 4px 12px;background:#f8fafc;border:1px solid #cbd5e1;border-radius:8px;transition:all .2s ease}
            .assessment-session-box.is-ready{background:#f0fdfa;border-color:#99f6e4}
            .assessment-session-left{display:flex;align-items:center;gap:8px;min-width:0}
            .assessment-session-hash{display:inline-flex;align-items:center;justify-content:center;width:22px;height:22px;border-radius:6px;background:#e2e8f0;color:#475569;font-size:11px;font-weight:800;flex-shrink:0}
            .assessment-session-box.is-ready .assessment-session-hash{background:#0f766e;color:#fff}
            .assessment-session-val{font-size:13.5px;font-weight:700;color:#64748b;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;font-variant-numeric:tabular-nums}
            .assessment-session-box.is-ready .assessment-session-val{color:#0f172a}
            .assessment-session-tag{display:inline-flex;align-items:center;padding:2px 8px;border-radius:999px;font-size:10.5px;font-weight:800;letter-spacing:.03em;text-transform:uppercase;white-space:nowrap;flex-shrink:0}
            .assessment-session-tag.is-idle{background:#e2e8f0;color:#64748b}
            .assessment-session-tag.is-baseline{background:#dcfce7;color:#166534}
            .assessment-session-tag.is-followup{background:#e0f2fe;color:#0369a1}
        </style>' .
            '<label class="form-label" for="' . $fieldId . '">Session Number</label>' .
            '<input type="hidden" id="' . $fieldId . '" name="session_number" value="' . ($ready ? $number : '') . '">' .
            '<div class="assessment-session-box' . ($ready ? ' is-ready' : '') . '" id="' . $fieldId . '_box" aria-live="polite">' .
                '<div class="assessment-session-left"><span class="assessment-session-hash">#</span>' .
                    '<span class="assessment-session-val" id="' . $fieldId . '_value">' . htmlspecialchars($formatted, ENT_QUOTES, 'UTF-8') . '</span></div>' .
                '<span class="assessment-session-tag ' . $tagClass . '" id="' . $fieldId . '_tag">' . $tag . '</span>' .
            '</div>';
    }
}

if (!function_exists('assessment_session_bind_patient_select')) {
    function assessment_session_bind_patient_select($selectId, $fieldId, $nextNumbers)
    {
        if (!is_array($nextNumbers)) {
            return '';
        }
        $selectId = json_encode((string) $selectId);
        $fieldId = (string) $fieldId;
        $fieldIdJson = json_encode($fieldId);
        $boxIdJson = json_encode($fieldId . '_box');
        $valueIdJson = json_encode($fieldId . '_value');
        $tagIdJson = json_encode($fieldId . '_tag');
        $nextNumbers = json_encode($nextNumbers);
        return '<script>(function(){var select=document.getElementById(' . $selectId . ');var field=document.getElementById(' . $fieldIdJson . ');var box=document.getElementById(' . $boxIdJson . ');var value=document.getElementById(' . $valueIdJson . ');var tag=document.getElementById(' . $tagIdJson . ');var nextNumbers=' . $nextNumbers . ';if(!select||!field||!box||!value||!tag)return;function render(number){number=Number(number);if(!number||number<1){field.value="";value.textContent="Select a patient";box.classList.remove("is-ready");tag.textContent="Auto";tag.className="assessment-session-tag is-idle";return;}field.value=String(number);value.textContent="Session "+(number<10?"0":"")+number;box.classList.add("is-ready");if(number===1){tag.textContent="Baseline";tag.className="assessment-session-tag is-baseline";}else{tag.textContent="Follow-up";tag.className="assessment-session-tag is-followup";}}function update(){var patientId=select.value;if(!patientId){render(0);return;}render(nextNumbers[patientId]||1);}select.addEventListener("change",update);if(select.value&&field.value){render(field.value);}else{update();}})();</script>';
    }
}
