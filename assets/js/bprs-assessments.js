(function () {
    document.addEventListener('DOMContentLoaded', function () {
        const form = document.getElementById('bprsForm');
        if (!form) return;

        const steps = Array.from(form.querySelectorAll('.bprs-step'));
        const totalSteps = steps.length;
        const questionCount = steps.filter(function (s) {
            return s.dataset.stepType === 'question';
        }).length;

        const prevBtn = document.getElementById('bprsPrevBtn');
        const nextBtn = document.getElementById('bprsNextBtn');
        const submitBtn = document.getElementById('bprsSubmitBtn');
        const progressFill = document.getElementById('bprsProgressFill');
        const stepCounterEl = document.getElementById('bprsStepCounter');
        const answeredCountEl = document.getElementById('bprsAnsweredCount');
        const headerLiveScore = document.getElementById('headerLiveScore');
        const finalLiveScore = document.getElementById('finalLiveScore');

        let currentStep = 0;
        const firstErrorIdx = steps.findIndex(function (step) {
            return step.classList.contains('has-score-error');
        });
        if (firstErrorIdx !== -1) {
            currentStep = firstErrorIdx;
        }

        function isStepAnswered(stepEl) {
            if (!stepEl || stepEl.dataset.stepType !== 'question') {
                return true;
            }
            return !!stepEl.querySelector('input[type="radio"]:checked');
        }

        function updateScoresAndProgress() {
            let totalScore = 0;
            let answeredCount = 0;

            steps.forEach(function (step) {
                if (step.dataset.stepType !== 'question') return;

                const field = step.dataset.field;
                const checked = step.querySelector('input[type="radio"]:checked');
                const value = checked ? Number(checked.value) : 0;

                if (checked) {
                    totalScore += value;
                    answeredCount += 1;
                    step.classList.remove('has-score-error');
                }

                const badge = document.getElementById('badge_' + field);
                if (badge) {
                    badge.textContent = checked ? ('Selected: ' + value) : 'Not selected';
                    badge.classList.toggle('is-selected', !!checked);
                }

                step.querySelectorAll('.score-option-card').forEach(function (card) {
                    const inp = card.querySelector('input[type="radio"]');
                    card.classList.toggle('active-check', !!(inp && inp.checked));
                });
            });

            if (headerLiveScore) headerLiveScore.textContent = String(totalScore);
            if (finalLiveScore) finalLiveScore.textContent = String(totalScore);
            if (answeredCountEl) answeredCountEl.textContent = answeredCount + ' / ' + questionCount + ' answered';

            if (progressFill) {
                const pct = Math.round(((currentStep + 1) / totalSteps) * 100);
                progressFill.style.width = pct + '%';
            }
        }

        function renderStep(shouldScroll) {
            steps.forEach(function (step, index) {
                step.hidden = index !== currentStep;
            });

            const activeStep = steps[currentStep];
            const isFirst = currentStep === 0;
            const isLast = currentStep === totalSteps - 1;

            if (stepCounterEl) {
                if (activeStep && activeStep.dataset.stepType === 'question') {
                    stepCounterEl.textContent = 'Question ' + (currentStep + 1) + ' of ' + questionCount;
                } else {
                    stepCounterEl.textContent = 'Final Step: Notes & Submit';
                }
            }

            if (prevBtn) prevBtn.hidden = isFirst;

            if (nextBtn) {
                nextBtn.hidden = isLast;
                nextBtn.disabled = !isStepAnswered(activeStep);
                nextBtn.innerHTML = (currentStep === questionCount - 1)
                    ? 'Review &amp; Notes <i class="fa-solid fa-arrow-right ms-1"></i>'
                    : 'Next <i class="fa-solid fa-arrow-right ms-1"></i>';
            }

            if (submitBtn) submitBtn.hidden = !isLast;

            updateScoresAndProgress();

            if (shouldScroll) {
                const wizardCard = document.getElementById('bprsWizardCard');
                if (wizardCard) {
                    wizardCard.scrollIntoView({ behavior: 'smooth', block: 'start' });
                }
            }
        }

        form.querySelectorAll('input[type="radio"]').forEach(function (radio) {
            radio.addEventListener('change', function () {
                updateScoresAndProgress();
                if (nextBtn && !nextBtn.hidden) {
                    nextBtn.disabled = !isStepAnswered(steps[currentStep]);
                }
            });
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

        form.addEventListener('submit', function (event) {
            const patientSelect = document.getElementById('patient_id');
            if (patientSelect && !patientSelect.disabled && !patientSelect.value) {
                event.preventDefault();
                if (typeof window.showAppToast === 'function') {
                    window.showAppToast({
                        type: 'error',
                        message: 'Please select a client name before saving the assessment.'
                    });
                }
                patientSelect.scrollIntoView({ behavior: 'smooth', block: 'center' });
                patientSelect.focus();
                return;
            }

            const firstUnansweredIdx = steps.findIndex(function (step) {
                return step.dataset.stepType === 'question' && !isStepAnswered(step);
            });

            if (firstUnansweredIdx !== -1) {
                event.preventDefault();
                currentStep = firstUnansweredIdx;
                steps[firstUnansweredIdx].classList.add('has-score-error');
                renderStep(true);
            }
        });

        renderStep(false);
    });
})();