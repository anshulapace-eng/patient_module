(function () {
    document.addEventListener('DOMContentLoaded', function () {
        var form = document.getElementById('baiForm');
        if (!form) return;

        var questionCards = document.querySelectorAll('.bai-question');
        var totalQuestions = questionCards.length;
        var answeredTop = document.getElementById('baiAnsweredTop');
        var answeredSticky = document.getElementById('baiAnsweredSticky');
        var progressFill = document.getElementById('baiProgressFill');
        var liveScoreEl = document.getElementById('baiLiveScore');
        var liveStatusEl = document.getElementById('baiLiveStatus');

        function showErrorToast(message) {
            if (typeof window.showAppToast === 'function') {
                window.showAppToast({
                    type: 'error',
                    message: message
                });
            }
        }

        function getBaiStatus(score) {
            if (score <= 21) return 'Low anxiety';
            if (score <= 35) return 'Moderate anxiety';
            return 'Concerning levels of anxiety';
        }

        function updateBaiState() {
            var answered = 0;
            var totalScore = 0;

            questionCards.forEach(function (card) {
                var checked = card.querySelector('.bai-radio:checked');
                card.querySelectorAll('.bai-option').forEach(function (opt) {
                    var input = opt.querySelector('.bai-radio');
                    opt.classList.toggle('is-selected', !!(input && input.checked));
                });

                if (checked) {
                    answered++;
                    totalScore += Number(checked.value) || 0;
                    card.classList.add('is-answered');
                    card.classList.remove('is-missing');
                } else {
                    card.classList.remove('is-answered');
                }
            });

            if (answeredTop) answeredTop.textContent = String(answered);
            if (answeredSticky) answeredSticky.textContent = String(answered);
            if (liveScoreEl) liveScoreEl.textContent = String(totalScore);
            if (liveStatusEl) liveStatusEl.textContent = getBaiStatus(totalScore);
            if (progressFill && totalQuestions > 0) {
                progressFill.style.width = Math.round((answered / totalQuestions) * 100) + '%';
            }
        }

        document.querySelectorAll('.bai-radio').forEach(function (radio) {
            radio.addEventListener('change', updateBaiState);
        });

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

            var firstMissing = null;
            questionCards.forEach(function (card) {
                var checked = card.querySelector('.bai-radio:checked');
                if (!checked) {
                    card.classList.add('is-missing');
                    if (!firstMissing) firstMissing = card;
                } else {
                    card.classList.remove('is-missing');
                }
            });

            if (firstMissing) {
                e.preventDefault();
                showErrorToast('Please answer every highlighted question.');
                firstMissing.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
        });

        updateBaiState();
    });
})();