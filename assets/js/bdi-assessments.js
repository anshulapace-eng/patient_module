(function () {
    document.addEventListener('DOMContentLoaded', function () {
        var form = document.getElementById('bdiForm');
        if (!form) return;

        var steps = Array.from(form.querySelectorAll('.bdi-step'));
        var totalSteps = steps.length;
        var questionSteps = steps.filter(function (s) {
            return s.dataset.stepType === 'question';
        });
        var totalQuestions = questionSteps.length;
        if (totalSteps === 0) return;

        var prevBtn = document.getElementById('bdiPrevBtn');
        var nextBtn = document.getElementById('bdiNextBtn');
        var submitBtn = document.getElementById('bdiSubmitBtn');
        var progressFill = document.getElementById('bdiProgressFill');
        var stepCounterEl = document.getElementById('bdiStepCounter');
        var answeredCountEl = document.getElementById('bdiAnsweredCount');
        var headerLiveScore = document.getElementById('bdiHeaderScore');
        var answeredSticky = document.getElementById('bdiAnsweredSticky');
        var liveScoreEl = document.getElementById('bdiLiveScore');
        var liveStatusEl = document.getElementById('bdiLiveStatus');
        var finalScoreEl = document.getElementById('bdiFinalScore');
        var finalStatusEl = document.getElementById('bdiFinalStatus');

        var currentStep = 0;

        function showErrorToast(message) {
            if (typeof window.showAppToast === 'function') {
                window.showAppToast({
                    type: 'error',
                    message: message
                });
            }
        }

        function getBdiStatus(score) {
            if (score <= 10) return 'Normal';
            if (score <= 16) return 'Mild';
            if (score <= 20) return 'Borderline';
            if (score <= 30) return 'Moderate';
            if (score <= 40) return 'Severe';
            return 'Extremely Severe';
        }

        function isStepAnswered(stepEl) {
            if (!stepEl || stepEl.dataset.stepType !== 'question') {
                return true;
            }
            return !!stepEl.querySelector('.bdi-radio:checked');
        }

        function updateState() {
            var answered = 0;
            var totalScore = 0;

            questionSteps.forEach(function (step) {
                var qId = step.dataset.questionId;
                var checked = step.querySelector('.bdi-radio:checked');

                step.querySelectorAll('.bdi-option').forEach(function (opt) {
                    var input = opt.querySelector('.bdi-radio');
                    opt.classList.toggle('is-selected', !!(input && input.checked));
                });

                var badge = document.getElementById('bdiBadge_' + qId);
                if (checked) {
                    var val = Number(checked.value) || 0;
                    answered++;
                    totalScore += val;
                    step.classList.remove('is-missing');
                    if (badge) {
                        badge.textContent = 'Score: ' + val;
                        badge.classList.add('is-selected');
                    }
                } else {
                    if (badge) {
                        badge.textContent = 'Not selected';
                        badge.classList.remove('is-selected');
                    }
                }
            });

            var statusText = getBdiStatus(totalScore);

            if (headerLiveScore) headerLiveScore.textContent = String(totalScore);
            if (liveScoreEl) liveScoreEl.textContent = String(totalScore);
            if (liveStatusEl) liveStatusEl.textContent = statusText;
            if (finalScoreEl) finalScoreEl.textContent = String(totalScore);
            if (finalStatusEl) finalStatusEl.textContent = statusText;
            if (answeredSticky) answeredSticky.textContent = String(answered);
            if (answeredCountEl) answeredCountEl.textContent = answered + ' / ' + totalQuestions + ' answered';

            if (progressFill) {
                var pct = Math.round(((currentStep + 1) / totalSteps) * 100);
                progressFill.style.width = pct + '%';
            }

            var activeAnswered = isStepAnswered(steps[currentStep]);
            if (nextBtn && !nextBtn.hidden) nextBtn.disabled = !activeAnswered;
            if (submitBtn && !submitBtn.hidden) submitBtn.disabled = false;
        }

        function renderStep(shouldScroll) {
            steps.forEach(function (step, index) {
                step.hidden = index !== currentStep;
            });

            var activeStep = steps[currentStep];
            var isFirst = currentStep === 0;
            var isLast = currentStep === totalSteps - 1;

            if (stepCounterEl) {
                if (activeStep && activeStep.dataset.stepType === 'question') {
                    stepCounterEl.textContent = 'Question ' + (currentStep + 1) + ' of ' + totalQuestions;
                } else {
                    stepCounterEl.textContent = 'Final Step: Description & Submit';
                }
            }

            if (prevBtn) prevBtn.hidden = isFirst;

            if (nextBtn) {
                nextBtn.hidden = isLast;
                nextBtn.innerHTML = (currentStep === totalQuestions - 1)
                    ? 'Description &amp; Submit <i class="fa-solid fa-arrow-right ms-1"></i>'
                    : 'Next <i class="fa-solid fa-arrow-right ms-1"></i>';
            }

            if (submitBtn) submitBtn.hidden = !isLast;

            updateState();

            if (shouldScroll) {
                var wizardCard = document.getElementById('bdiWizardCard');
                if (wizardCard) {
                    wizardCard.scrollIntoView({ behavior: 'smooth', block: 'center' });
                }
            }
        }

        form.querySelectorAll('.bdi-radio').forEach(function (radio) {
            radio.addEventListener('change', updateState);
        });

        if (nextBtn) {
            nextBtn.addEventListener('click', function () {
                if (!isStepAnswered(steps[currentStep])) return;
                if (currentStep < totalSteps - 1) {
                    currentStep += 1;
                    renderStep(true);
                }
            });
        }

        if (prevBtn) {
            prevBtn.addEventListener('click', function () {
                if (currentStep > 0) {
                    currentStep -= 1;
                    renderStep(true);
                }
            });
        }

        form.addEventListener('submit', function (e) {
            var patientSelect = document.getElementById('patient_id');
            if (patientSelect && patientSelect.value === '') {
                e.preventDefault();
                showErrorToast('Please select a patient before submitting.');
                patientSelect.scrollIntoView({ behavior: 'smooth', block: 'center' });
                patientSelect.focus();
                return;
            }

            var dateInput = document.getElementById('assessment_date');
            if (dateInput && dateInput.value === '') {
                e.preventDefault();
                showErrorToast('Please enter a valid assessment date.');
                dateInput.scrollIntoView({ behavior: 'smooth', block: 'center' });
                dateInput.focus();
                return;
            }

            var firstMissingIdx = steps.findIndex(function (step) {
                return step.dataset.stepType === 'question' && !isStepAnswered(step);
            });

            if (firstMissingIdx !== -1) {
                e.preventDefault();
                currentStep = firstMissingIdx;
                steps[firstMissingIdx].classList.add('is-missing');
                showErrorToast('Please answer every question before submitting.');
                renderStep(true);
            }
        });

        renderStep(false);
    });
})();