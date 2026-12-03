(function () {
    document.addEventListener('DOMContentLoaded', function () {
        var config = window.ymrsConfig || {};
        var fields = Array.isArray(config.fields) ? config.fields : [];
        var nextSessionMap = config.nextSessionMap || {};
        var totalItems = fields.length;

        var form = document.getElementById('ymrsForm');
        var patientSelect = document.getElementById('ymrs_patient_id');
        var assessmentDate = document.getElementById('ymrs_assessment_date');
        var sessionInput = document.getElementById('ymrs_session_number');
        var sessionBox = document.getElementById('ymrsSessionBox');
        var sessionVal = document.getElementById('ymrsSessionVal');
        var sessionTag = document.getElementById('ymrsSessionTag');

        function showErrorToast(message) {
            if (typeof window.showAppToast === 'function') {
                window.showAppToast({
                    type: 'error',
                    message: message
                });
            }
        }

        function updateSessionPreview() {
            if (!patientSelect || !sessionInput || !sessionBox || !sessionVal || !sessionTag) return;
            var pid = patientSelect.value;

            if (!pid) {
                sessionInput.value = '';
                sessionVal.textContent = 'Select a patient';
                sessionBox.classList.remove('is-ready');
                sessionTag.textContent = 'Auto';
                sessionTag.className = 'ymrs-session-tag is-idle';
                return;
            }

            var nextNum = nextSessionMap[pid] ? Number(nextSessionMap[pid]) : 1;
            var padded = nextNum < 10 ? '0' + nextNum : String(nextNum);

            sessionInput.value = String(nextNum);
            sessionVal.textContent = 'Session ' + padded;
            sessionBox.classList.add('is-ready');

            if (nextNum === 1) {
                sessionTag.textContent = 'Baseline';
                sessionTag.className = 'ymrs-session-tag is-baseline';
            } else {
                sessionTag.textContent = 'Follow-up';
                sessionTag.className = 'ymrs-session-tag is-followup';
            }
        }

        if (patientSelect) {
            patientSelect.addEventListener('change', updateSessionPreview);
            updateSessionPreview();
        }

        function getSeverity(total) {
            if (total >= 26) return { label: 'Severe Mania', cls: 'severe' };
            if (total >= 20) return { label: 'Moderate Mania', cls: 'moderate' };
            if (total >= 13) return { label: 'Minimal / Mild', cls: 'mild' };
            return { label: 'Normal / Remission', cls: 'normal' };
        }

        function update() {
            var total = 0;
            var rated = 0;

            fields.forEach(function (field) {
                var checked = document.querySelector('input[name="scores[' + field + ']"]:checked');
                var row = document.querySelector('.ymrs-row[data-field="' + field + '"]');
                var badge = document.getElementById('badge_' + field);

                if (checked) {
                    var value = Number(checked.value);
                    total += value;
                    rated++;
                    if (badge) badge.textContent = 'Score: ' + value;
                    if (row) {
                        row.classList.add('is-answered');
                        row.classList.remove('error');
                    }
                } else {
                    if (badge) badge.textContent = 'Not rated';
                    if (row) row.classList.remove('is-answered');
                }
            });

            var severity = getSeverity(total);
            var pct = totalItems > 0 ? Math.round((rated / totalItems) * 100) : 0;

            var liveTotal = document.getElementById('liveTotal');
            var footerTotal = document.getElementById('footerTotal');
            var ratedCount = document.getElementById('ratedCount');
            var footerRated = document.getElementById('footerRated');
            var cardBadge = document.getElementById('cardProgressBadge');
            var progressFill = document.getElementById('progressFill');
            var liveSeverity = document.getElementById('liveSeverity');
            var footerSeverity = document.getElementById('footerSeverity');

            if (liveTotal) liveTotal.textContent = total;
            if (footerTotal) footerTotal.textContent = total;
            if (ratedCount) ratedCount.textContent = rated;
            if (footerRated) footerRated.textContent = rated;
            if (cardBadge) cardBadge.textContent = rated + ' / ' + totalItems + ' Completed';
            if (progressFill) progressFill.style.width = pct + '%';

            if (liveSeverity) {
                liveSeverity.textContent = severity.label;
                liveSeverity.className = 'ymrs-severity-pill ' + severity.cls;
            }
            if (footerSeverity) {
                footerSeverity.textContent = severity.label;
            }
        }

        document.querySelectorAll('#ymrsForm input[type="radio"]').forEach(function (radio) {
            radio.addEventListener('change', update);
        });

        // Clinical notes character counter
        var notesEl = document.getElementById('ymrs_clinical_notes');
        var notesCountEl = document.getElementById('notesCharCount');
        function updateNotesCount() {
            if (notesEl && notesCountEl) {
                notesCountEl.textContent = notesEl.value.length.toLocaleString();
            }
        }
        if (notesEl) {
            notesEl.addEventListener('input', updateNotesCount);
            updateNotesCount();
        }

        // Client-side validation with Common Toast
        if (form) {
            form.addEventListener('submit', function (event) {
                if (patientSelect && !patientSelect.value) {
                    event.preventDefault();
                    showErrorToast('Please select a valid patient.');
                    patientSelect.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    patientSelect.focus();
                    return;
                }

                if (assessmentDate && !assessmentDate.value) {
                    event.preventDefault();
                    showErrorToast('Please enter a valid assessment date.');
                    assessmentDate.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    assessmentDate.focus();
                    return;
                }

                var firstMissingRow = null;
                fields.forEach(function (field) {
                    var checked = document.querySelector('input[name="scores[' + field + ']"]:checked');
                    var row = document.querySelector('.ymrs-row[data-field="' + field + '"]');
                    if (!checked && row) {
                        row.classList.add('error');
                        if (!firstMissingRow) firstMissingRow = row;
                    }
                });

                if (firstMissingRow) {
                    event.preventDefault();
                    showErrorToast('Please select a rating for each highlighted item.');
                    firstMissingRow.scrollIntoView({ behavior: 'smooth', block: 'center' });
                }
            });
        }

        // Smooth scroll to first server-side error row if validation failed
        var firstError = document.querySelector('.ymrs-row.error');
        if (firstError) {
            firstError.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }

        update();
    });
})();