(function () {
    document.addEventListener('DOMContentLoaded', function () {
        var config = window.aceIiiConfig || {};
        var isPatient = !!config.isPatient;
        var aceForm = document.getElementById('aceForm');
        if (!aceForm) return;

        var draftIdInput = document.getElementById('draft_record_id');
        var statusEl = document.getElementById('ace_iii_autosave_status');
        var dateInput = document.getElementById('assessment_date');
        var hiddenDemoDate = document.getElementById('demographics_date_hidden');

        function showErrorToast(message) {
            if (typeof window.showAppToast === 'function') {
                window.showAppToast({
                    type: 'error',
                    message: message
                });
            }
        }

        if (dateInput && hiddenDemoDate) {
            dateInput.addEventListener('change', function () {
                hiddenDemoDate.value = dateInput.value;
            });
        }

        if (isPatient) {
            document.querySelectorAll('.ace-score').forEach(function (input) {
                input.disabled = true;
                input.required = false;
                input.value = '';
                input.setAttribute('tabindex', '-1');
                input.setAttribute('aria-hidden', 'true');
                var wrapper = input.closest('.ace-inline-score');
                if (wrapper) {
                    wrapper.style.display = 'none';
                }
            });

            document.querySelectorAll('.ace-canvas').forEach(function (canvas) {
                canvas.style.pointerEvents = 'none';
                canvas.setAttribute('aria-disabled', 'true');
            });

            document.querySelectorAll('.ace-clear').forEach(function (button) {
                button.disabled = true;
                button.setAttribute('tabindex', '-1');
            });
        }

        var scores = document.querySelectorAll('.ace-score');

        function updateTotals() {
            var totals = {
                attention: 0,
                memory: 0,
                fluency: 0,
                language: 0,
                visuospatial: 0
            };
            var subGroups = {
                orient_time: 0,
                orient_place: 0,
                retro_mem: 0,
                lang_cmd: 0,
                lang_naming: 0,
                lang_comp: 0,
                visuo_dots: 0,
                visuo_letters: 0
            };

            scores.forEach(function (input) {
                var value = Number(input.value);
                var maximum = Number(input.max);
                if (input.value !== '' && Number.isFinite(value) && value >= 0 && value <= maximum) {
                    input.classList.remove('is-invalid-score');
                    var name = input.name.match(/^scores\[([^\]]+)\]$/);
                    if (!name) return;
                    var field = name[1];

                    var section = field.indexOf('orientation_') === 0 || field === 'registration' || field === 'subtraction' ? 'attention' :
                        field === 'word_recall' || field.indexOf('address_') === 0 || field.indexOf('memory_') === 0 ? 'memory' :
                        field.indexOf('letter_fluency') === 0 || field.indexOf('animal_fluency') === 0 ? 'fluency' :
                        field.indexOf('dots_') === 0 || field.indexOf('letters_') === 0 || ['infinity', 'cube', 'clock'].indexOf(field) !== -1 ? 'visuospatial' :
                        'language';
                    totals[section] += value;

                    if (['orientation_day', 'orientation_date', 'orientation_month', 'orientation_year', 'orientation_season'].indexOf(field) !== -1) subGroups.orient_time += value;
                    if (['orientation_floor', 'orientation_street', 'orientation_city', 'orientation_state', 'orientation_country'].indexOf(field) !== -1) subGroups.orient_place += value;
                    if (field.indexOf('memory_') === 0) subGroups.retro_mem += value;
                    if (field.indexOf('command_') === 0) subGroups.lang_cmd += value;
                    if (field.indexOf('naming_') === 0) subGroups.lang_naming += value;
                    if (field.indexOf('comprehension_') === 0) subGroups.lang_comp += value;
                    if (field.indexOf('dots_') === 0) subGroups.visuo_dots += value;
                    if (field.indexOf('letters_') === 0) subGroups.visuo_letters += value;
                }
            });

            var grand = 0;
            Object.keys(totals).forEach(function (section) {
                var valStr = String(totals[section]);
                var totalEl = document.getElementById('total_' + section);
                var badgeEl = document.getElementById('badge_' + section);
                var stickyEl = document.getElementById('sticky_' + section);
                if (totalEl) totalEl.textContent = valStr;
                if (badgeEl) badgeEl.textContent = valStr;
                if (stickyEl) stickyEl.textContent = valStr;
                grand += totals[section];
            });

            var subMap = {
                orient_time_sub: subGroups.orient_time,
                orient_place_sub: subGroups.orient_place,
                retro_mem_sub: subGroups.retro_mem,
                lang_cmd_sub: subGroups.lang_cmd,
                lang_naming_sub: subGroups.lang_naming,
                lang_comp_sub: subGroups.lang_comp,
                visuo_dots_sub: subGroups.visuo_dots,
                visuo_letters_sub: subGroups.visuo_letters
            };
            Object.keys(subMap).forEach(function (id) {
                var el = document.getElementById(id);
                if (el) el.textContent = String(subMap[id]);
            });

            var grandStr = String(grand);
            var totalAllEl = document.getElementById('total_all');
            var stickyTotalEl = document.getElementById('sticky_total');
            if (totalAllEl) totalAllEl.textContent = grandStr;
            if (stickyTotalEl) stickyTotalEl.textContent = grandStr;

            var interpretation = '82-Below - Abnormal Cognitive Function';
            var interpretationClass = 'text-danger';
            if (grand >= 88) {
                interpretation = '88-100 - Normal Cognitive Function';
                interpretationClass = 'text-success';
            } else if (grand >= 83) {
                interpretation = '83-87 - Borderline/ Mild Cognitive Impairment';
                interpretationClass = 'text-warning';
            }

            var interpretationEl = document.getElementById('ace_iii_interpretation');
            if (interpretationEl) {
                interpretationEl.textContent = interpretation;
                interpretationEl.className = 'fw-bold ' + interpretationClass;
            }
        }

        scores.forEach(function (input) {
            input.addEventListener('input', updateTotals);
        });
        updateTotals();

        /* =========================================================
           ROBUST AUTOSAVE ENGINE
           ========================================================= */
        var autosaveTimeout = null;
        var isAutosaving = false;
        var isDirty = false;
        var pendingAutosave = false;
        var isSubmitting = false;

        function setAutosaveStatus(message, stateClass) {
            if (!statusEl) return;
            statusEl.textContent = message;
            statusEl.className = 'ace-autosave-badge' + (stateClass ? ' ' + stateClass : '');
        }

        function syncEditIdInUrl(draftId) {
            if (!draftId || !window.history || !window.history.replaceState) return;
            try {
                var url = new URL(window.location.href);
                if (url.searchParams.get('edit_id') !== String(draftId)) {
                    url.searchParams.set('edit_id', String(draftId));
                    window.history.replaceState(null, '', url.toString());
                }
            } catch (e) {
                // Ignore URL update error in older browsers
            }
        }

        function autosaveDraft() {
            if (isSubmitting || !isDirty) return;

            if (isAutosaving) {
                pendingAutosave = true;
                return;
            }

            var patient = aceForm.querySelector('[name="patient_id"]');
            if (!patient || !patient.value) {
                setAutosaveStatus('Select patient to autosave', 'is-error');
                return;
            }

            isAutosaving = true;
            isDirty = false;
            setAutosaveStatus('Saving draft...', 'is-saving');

            var formData = new FormData(aceForm);
            formData.append('autosave_ace_iii', '1');

            fetch(window.location.href, {
                method: 'POST',
                body: formData,
                credentials: 'same-origin',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json'
                }
            })
                .then(function (response) {
                    return response.text().then(function (text) {
                        var data;
                        try {
                            data = JSON.parse(text);
                        } catch (err) {
                            throw new Error('Invalid server response (HTTP ' + response.status + ')');
                        }
                        if (!response.ok || !data.ok) {
                            throw new Error(data.message || ('Autosave failed (HTTP ' + response.status + ')'));
                        }
                        return data;
                    });
                })
                .then(function (data) {
                    if (data.draft_id && draftIdInput) {
                        draftIdInput.value = String(data.draft_id);
                        syncEditIdInUrl(data.draft_id);
                    }
                    if (!pendingAutosave && !isDirty) {
                        setAutosaveStatus('Draft saved at ' + data.saved_at, 'is-saved');
                    }
                })
                .catch(function (error) {
                    isDirty = true;
                    setAutosaveStatus(error.message || 'Draft autosave failed', 'is-error');
                })
                .finally(function () {
                    isAutosaving = false;
                    if (pendingAutosave) {
                        pendingAutosave = false;
                        isDirty = true;
                        autosaveDraft();
                    }
                });
        }

        function queueAutosave() {
            if (isSubmitting) return;
            isDirty = true;
            setAutosaveStatus('Unsaved changes...', 'is-dirty');
            clearTimeout(autosaveTimeout);
            autosaveTimeout = setTimeout(autosaveDraft, 1200);
        }

        aceForm.querySelectorAll('input, textarea, select').forEach(function (control) {
            if (control.type === 'hidden') return;
            control.addEventListener('input', queueAutosave);
            control.addEventListener('change', queueAutosave);
        });

        // Canvas Drawing Setup
        document.querySelectorAll('.ace-canvas').forEach(function (canvas) {
            var context = canvas.getContext('2d');
            var hidden = document.querySelector('input[name="answers[drawing_' + canvas.dataset.drawing + ']"]');
            var clearBtn = canvas.closest('.ace-canvas-card').querySelector('.ace-clear');

            function fitCanvas() {
                var ratio = window.devicePixelRatio || 1;
                var width = canvas.clientWidth || 380;
                var height = 190;
                var previous = hidden ? hidden.value : '';
                canvas.width = width * ratio;
                canvas.height = height * ratio;
                context.setTransform(1, 0, 0, 1, 0, 0);
                context.scale(ratio, ratio);
                context.lineWidth = 3;
                context.lineCap = 'round';
                context.strokeStyle = '#0f172a';
                if (previous) {
                    var image = new Image();
                    image.onload = function () {
                        context.drawImage(image, 0, 0, width, height);
                    };
                    image.src = previous;
                }
            }
            fitCanvas();

            var drawing = false;

            function point(event) {
                var rect = canvas.getBoundingClientRect();
                return {
                    x: event.clientX - rect.left,
                    y: event.clientY - rect.top
                };
            }

            canvas.addEventListener('pointerdown', function (event) {
                drawing = true;
                canvas.setPointerCapture(event.pointerId);
                var p = point(event);
                context.beginPath();
                context.moveTo(p.x, p.y);
            });

            canvas.addEventListener('pointermove', function (event) {
                if (!drawing) return;
                var p = point(event);
                context.lineTo(p.x, p.y);
                context.stroke();
            });

            function finishDrawing() {
                if (!drawing) return;
                drawing = false;
                if (hidden) hidden.value = canvas.toDataURL('image/png');
                queueAutosave();
            }

            canvas.addEventListener('pointerup', finishDrawing);
            canvas.addEventListener('pointercancel', finishDrawing);

            if (clearBtn) {
                clearBtn.addEventListener('click', function () {
                    context.clearRect(0, 0, canvas.width, canvas.height);
                    if (hidden) hidden.value = '';
                    queueAutosave();
                });
            }
        });

        // Backup autosave interval
        setInterval(function () {
            if (isDirty && !isAutosaving && !isSubmitting) {
                autosaveDraft();
            }
        }, 20000);

        // Client-side validation with Common Toast on final submit
        aceForm.addEventListener('submit', function (event) {
            var patientField = document.getElementById('patient_id');
            if (!isPatient && patientField && !patientField.value) {
                event.preventDefault();
                showErrorToast('Please select a valid patient before saving.');
                patientField.scrollIntoView({ behavior: 'smooth', block: 'center' });
                patientField.focus();
                return;
            }

            if (dateInput && !dateInput.value) {
                event.preventDefault();
                showErrorToast('Please enter a valid assessment date.');
                dateInput.scrollIntoView({ behavior: 'smooth', block: 'center' });
                dateInput.focus();
                return;
            }

            if (!isPatient) {
                var firstInvalid = null;
                scores.forEach(function (input) {
                    if (input.disabled) return;
                    var val = Number(input.value);
                    var max = Number(input.max);
                    var valid = input.value !== '' && Number.isInteger(val) && val >= 0 && val <= max;
                    input.classList.toggle('is-invalid-score', !valid);
                    if (!valid && !firstInvalid) {
                        firstInvalid = input;
                    }
                });

                if (firstInvalid) {
                    event.preventDefault();
                    showErrorToast('Please enter a valid score for every highlighted item.');
                    firstInvalid.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    firstInvalid.focus();
                    return;
                }
            }

            isSubmitting = true;
            isDirty = false;
            clearTimeout(autosaveTimeout);
        });

        window.addEventListener('beforeunload', function (event) {
            if (isDirty && !isSubmitting) {
                event.preventDefault();
                event.returnValue = '';
            }
        });
    });
})();