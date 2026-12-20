$(document).ready(function () {
    let toastTimer    = null;
    let allExpanded   = false;
    let baseSortOrder = 0;
    let pendingReset  = null;
    const resetModalEl = document.getElementById('resetConfirmModal');
    const resetModal   = resetModalEl ? new bootstrap.Modal(resetModalEl) : null;

    function showToast(msg) {
        $('#qbToastMsg').text(msg);
        $('#qbToast').stop(true, true).css('display', 'flex').hide().fadeIn(160);
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => $('#qbToast').fadeOut(200), 3500);
    }

    function escapeHtml(str) {
        return $('<div>').text(str || '').html();
    }

    // Safe HTML-to-text conversion without executing inline scripts/handlers
    function stripHtml(html) {
        const doc = new DOMParser().parseFromString(html || '', 'text/html');
        return (doc.body.textContent || '').replace(/\s+/g, ' ').trim();
    }

    // Initialize Summernote on a Question Card
    function initSummernote($card, initialHtml = '') {
        const $editor = $card.find('.q-text');
        $editor.summernote({
            placeholder: 'Enter question statement (optional for statement-only scales)...',
            tabsize: 2,
            height: 110,
            fontNames: ['Nunito', 'Inter', 'Arial', 'Courier New', 'Georgia', 'Times New Roman', 'Verdana'],
            fontNamesIgnoreCheck: ['Nunito', 'Inter'],
            toolbar: [
                ['style', ['style']],
                ['font', ['bold', 'underline', 'clear']],
                ['fontname', ['fontname']],
                ['color', ['color']],
                ['para', ['ul', 'ol', 'paragraph']],
                ['table', ['table']],
                ['insert', ['link', 'picture', 'video']],
                ['view', ['fullscreen', 'codeview', 'help']]
            ],
            callbacks: {
                onChange: function () {
                    updateCardSummary($card);
                }
            }
        });
        if (initialHtml) {
            $editor.summernote('code', initialHtml);
        }
    }

    function buildOptionRow(text = '', score = 0) {
        const removeOptionButton = window.QB_CAN_REMOVE_ITEMS
            ? '<button type="button" class="qb-icon-btn danger btn-del-opt" title="Remove Option"><i class="bi bi-x-lg"></i></button>'
            : '';
        return `
            <div class="qb-opt-row">
                <span class="qb-radio-dot"></span>
                <div class="qb-opt-input-wrap">
                    <input type="text" class="form-control form-control-sm opt-text" value="${escapeHtml(text)}" placeholder="Option text">
                    <div class="field-error">This field is required</div>
                </div>
                <input type="number" class="form-control form-control-sm qb-score-input opt-score" value="${escapeHtml(String(score ?? 0))}" title="Score" placeholder="Score">
                ${removeOptionButton}
            </div>
        `;
    }

    function buildQuestionCard(qHtml = '', options = null) {
        const removeQuestionButton = window.QB_CAN_REMOVE_ITEMS
            ? '<button type="button" class="qb-icon-btn danger btn-remove-q" title="Delete Question"><i class="bi bi-trash"></i></button>'
            : '';
        const opts = options && options.length ? options : [
            { text: '', score: 0 }, { text: '', score: 1 }, { text: '', score: 2 }, { text: '', score: 3 }
        ];
        const optsHtml = opts.map(o => buildOptionRow(o.text, o.score)).join('');

        return $(`
            <div class="qb-card is-active">
                <div class="qb-card-top">
                    <div class="qb-summary-left">
                        <span class="qb-num">Q#1</span>
                        <span class="qb-preview-text text-muted fw-normal">Untitled question...</span>
                        <span class="qb-opt-count">${opts.length} options</span>
                    </div>
                    <div class="d-flex align-items-center gap-1 flex-shrink-0">
                        <button type="button" class="qb-icon-btn btn-move-up" title="Move Up"><i class="bi bi-arrow-up"></i></button>
                        <button type="button" class="qb-icon-btn btn-move-down" title="Move Down"><i class="bi bi-arrow-down"></i></button>
                        <button type="button" class="qb-icon-btn btn-duplicate" title="Duplicate Question"><i class="bi bi-copy"></i></button>
                        <button type="button" class="qb-icon-btn warn btn-reset-q" title="Reset This Question"><i class="bi bi-arrow-counterclockwise"></i></button>
                        ${removeQuestionButton}
                        <i class="bi bi-chevron-down qb-chevron ms-1"></i>
                    </div>
                </div>
                <div class="qb-card-body p-3">
                    <div class="row g-2 mb-3 align-items-start">
                        <div class="col-md-10">
                            <label class="form-label small fw-semibold text-secondary mb-1">Question Statement</label>
                            <textarea class="form-control q-text"></textarea>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small fw-semibold text-secondary mb-1">Order</label>
                            <input type="number" class="form-control form-control-sm text-center q-order" value="1" min="1">
                        </div>
                    </div>

                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="small fw-bold text-secondary">Options &amp; Score</span>
                        <span class="text-muted" style="font-size: 11.5px;">Score = points per option</span>
                    </div>

                    <div class="options-list">${optsHtml}</div>

                    <button type="button" class="btn btn-link text-teal text-decoration-none p-0 mt-1 small fw-bold btn-add-opt">
                        <i class="bi bi-plus-circle me-1"></i> Add Option
                    </button>
                </div>
            </div>
        `);
    }

    function updateCardSummary($card) {
        const $editor = $card.find('.q-text');
        const rawHtml = $editor.data('summernote') ? $editor.summernote('code') : $editor.val();
        const text = stripHtml(rawHtml);
        const optCount = $card.find('.qb-opt-row').length;
        const $preview = $card.find('.qb-preview-text');

        if (text !== '') {
            $preview.text(text).removeClass('text-muted fw-normal');
        } else {
            const firstOpt = $.trim($card.find('.opt-text').first().val());
            if (firstOpt !== '') {
                $preview.text('(' + firstOpt + '...)').addClass('text-muted fw-normal');
            } else {
                $preview.text('Untitled question...').addClass('text-muted fw-normal');
            }
        }
        $card.find('.qb-opt-count').text(optCount + (optCount === 1 ? ' option' : ' options'));
    }

    function focusAndExpandCard($targetCard) {
        if (!allExpanded) {
            $('#questionsWrapper .qb-card').not($targetCard).addClass('is-collapsed').removeClass('is-active');
        } else {
            $('#questionsWrapper .qb-card').not($targetCard).removeClass('is-active');
        }
        $targetCard.removeClass('is-collapsed').addClass('is-active');
    }

    function reindexAll(forceOrderReset = false) {
        const $cards = $('#questionsWrapper .qb-card');
        $cards.each(function (qIdx) {
            const $c = $(this);
            const displayOrder = baseSortOrder + qIdx + 1;
            const $orderInput = $c.find('.q-order');

            $c.find('.qb-num').text('Q#' + displayOrder);
            $c.find('.q-text').attr('name', `questions[${qIdx}][text]`);
            $orderInput.attr('name', `questions[${qIdx}][sort_order]`);

            if (forceOrderReset || !$orderInput.data('manual-order')) {
                $orderInput.val(displayOrder);
                if (forceOrderReset) {
                    $orderInput.data('manual-order', false);
                }
            }

            $c.find('.btn-remove-q').toggle($cards.length > 1);
            $c.find('.btn-move-up').prop('disabled', qIdx === 0);
            $c.find('.btn-move-down').prop('disabled', qIdx === $cards.length - 1);

            const $opts = $c.find('.qb-opt-row');
            $opts.each(function (optIdx) {
                $(this).find('.opt-text')
                    .attr('name', `questions[${qIdx}][options][${optIdx}][text]`)
                    .attr('placeholder', 'Option ' + (optIdx + 1));
                $(this).find('.opt-score').attr('name', `questions[${qIdx}][options][${optIdx}][score]`);
                $(this).find('.btn-del-opt').toggle($opts.length > 1);
            });

            updateCardSummary($c);
        });
        $('#qCountBadge').text($cards.length + ($cards.length === 1 ? ' Question' : ' Questions'));
    }

    // Track manual order edits so reindexAll() doesn't overwrite them
    $(document).on('input', '.q-order', function () {
        $(this).data('manual-order', $.trim($(this).val()) !== '');
    });

    // Smart Assessment Change Handler
    function handleAssessmentChange() {
        const $selected = $('#mainAssessmentSelect option:selected');
        const asmtId    = $('#mainAssessmentSelect').val();

        if (!asmtId) {
            baseSortOrder = 0;
            $('#existingAsmtBanner, #freshAsmtBanner').hide();
            reindexAll(true);
            return;
        }

        const existingCount = parseInt($selected.data('count'), 10) || 0;
        const maxOrder      = parseInt($selected.data('max-order'), 10) || 0;
        baseSortOrder       = maxOrder;

        if (existingCount > 0) {
            $('#existingCountText').text(existingCount);
            $('#nextOrderText').text(maxOrder + 1);
            $('#viewExistingLink').attr('href', 'view-assessment-questions.php?assessment_id=' + encodeURIComponent(asmtId));
            $('#freshAsmtBanner').hide();
            $('#existingAsmtBanner').fadeIn(150);
        } else {
            $('#existingAsmtBanner').hide();
            $('#freshAsmtBanner').fadeIn(150);
        }

        reindexAll(true);
    }

    $('#mainAssessmentSelect').on('change', handleAssessmentChange);

    // Init first card with Summernote
    const $firstCard = buildQuestionCard();
    $('#questionsWrapper').append($firstCard);
    initSummernote($firstCard);
    reindexAll(true);

    // Toggle collapse/expand on header click
    $(document).on('click', '.qb-card-top', function (e) {
        if ($(e.target).closest('button').length) return;
        const $card = $(this).closest('.qb-card');
        if ($card.hasClass('is-collapsed')) {
            focusAndExpandCard($card);
        } else {
            $card.addClass('is-collapsed').removeClass('is-active');
        }
    });

    // Expand All / Collapse All toggle
    $('#toggleAllBtn').on('click', function () {
        allExpanded = !allExpanded;
        if (allExpanded) {
            $('#questionsWrapper .qb-card').removeClass('is-collapsed');
            $(this).html('<i class="bi bi-arrows-collapse me-1"></i> Collapse All');
        } else {
            const $cards = $('#questionsWrapper .qb-card');
            $cards.addClass('is-collapsed').removeClass('is-active');
            $cards.last().removeClass('is-collapsed').addClass('is-active');
            $(this).html('<i class="bi bi-arrows-expand me-1"></i> Expand All');
        }
    });

    // Live update 1-line summary when option text changes
    $(document).on('input', '.opt-text', function () {
        updateCardSummary($(this).closest('.qb-card'));
    });

    // Add Question
    $('#addQuestionBtn').on('click', function () {
        const $card = buildQuestionCard();
        $('#questionsWrapper').append($card);
        initSummernote($card);
        focusAndExpandCard($card);
        reindexAll();
        $card[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
        $card.find('.q-text').summernote('focus');
    });

    // Duplicate Question (Copies options & scores)
    $(document).on('click', '.btn-duplicate', function (e) {
        e.stopPropagation();
        const $src = $(this).closest('.qb-card');
        const opts = [];
        $src.find('.qb-opt-row').each(function () {
            opts.push({
                text: $(this).find('.opt-text').val(),
                score: $(this).find('.opt-score').val()
            });
        });
        const $copy = buildQuestionCard('', opts);
        $src.after($copy);
        initSummernote($copy);
        focusAndExpandCard($copy);
        reindexAll();
        $copy[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
        $copy.find('.q-text').summernote('focus');
    });

    // Move Up / Down (recalculates order cleanly)
    $(document).on('click', '.btn-move-up', function (e) {
        e.stopPropagation();
        const $c = $(this).closest('.qb-card');
        if ($c.prev('.qb-card').length) {
            $c.prev('.qb-card').before($c);
            reindexAll(true);
        }
    });
    $(document).on('click', '.btn-move-down', function (e) {
        e.stopPropagation();
        const $c = $(this).closest('.qb-card');
        if ($c.next('.qb-card').length) {
            $c.next('.qb-card').after($c);
            reindexAll(true);
        }
    });

    // Delete Question (keep at least 1 card)
    $(document).on('click', '.btn-remove-q', function (e) {
        e.stopPropagation();
        if ($('#questionsWrapper .qb-card').length <= 1) return;
        const $card = $(this).closest('.qb-card');
        if ($card.find('.q-text').data('summernote')) {
            $card.find('.q-text').summernote('destroy');
        }
        $card.remove();
        reindexAll();
    });

    // RESET SINGLE QUESTION (Yes/No Modal)
    $(document).on('click', '.btn-reset-q', function (e) {
        e.stopPropagation();
        const $card  = $(this).closest('.qb-card');
        const qLabel = $card.find('.qb-num').text();

        pendingReset = function () {
            if ($card.find('.q-text').data('summernote')) {
                $card.find('.q-text').summernote('code', '');
            } else {
                $card.find('.q-text').val('');
            }
            const freshOpts = [0, 1, 2, 3].map(s => buildOptionRow('', s)).join('');
            $card.find('.options-list').html(freshOpts);
            $card.find('.q-order').data('manual-order', false);
            $card.removeClass('has-error').find('.is-invalid').removeClass('is-invalid');
            reindexAll();
        };

        $('#resetConfirmTitle').text('Reset ' + qLabel + '?');
        $('#resetConfirmMsg').text('This will clear the statement and all options for ' + qLabel + '.');
        if (resetModal) resetModal.show();
    });

    // RESET ENTIRE FORM (Yes/No Modal)
    $('#resetAllBtn').on('click', function () {
        pendingReset = function () {
            $('#questionsWrapper .q-text').each(function () {
                if ($(this).data('summernote')) $(this).summernote('destroy');
            });
            $('#mainAssessmentSelect').val('').removeClass('is-invalid');
            baseSortOrder = 0;
            $('#existingAsmtBanner, #freshAsmtBanner').hide();

            const $freshCard = buildQuestionCard();
            $('#questionsWrapper').empty().append($freshCard);
            initSummernote($freshCard);

            allExpanded = false;
            $('#toggleAllBtn').html('<i class="bi bi-arrows-expand me-1"></i> Expand All');
            reindexAll(true);
        };

        $('#resetConfirmTitle').text('Reset Entire Form?');
        $('#resetConfirmMsg').text('All unsaved questions and options will be cleared.');
        if (resetModal) resetModal.show();
    });

    $('#resetConfirmYesBtn').on('click', function () {
        if (typeof pendingReset === 'function') {
            pendingReset();
            pendingReset = null;
        }
        if (resetModal) resetModal.hide();
    });

    // Add / Remove Option
    $(document).on('click', '.btn-add-opt', function () {
        const $card = $(this).closest('.qb-card');
        const nextScore = $card.find('.qb-opt-row').length;
        $card.find('.options-list').append(buildOptionRow('', nextScore));
        reindexAll();
    });
    $(document).on('click', '.btn-del-opt', function () {
        const $card = $(this).closest('.qb-card');
        if ($card.find('.qb-opt-row').length <= 1) return;
        $(this).closest('.qb-opt-row').remove();
        reindexAll();
    });

    // Clear validation on input/change
    $(document).on('input change', '.is-invalid', function () {
        if ($.trim($(this).val()) !== '') {
            $(this).removeClass('is-invalid');
            const $card = $(this).closest('.qb-card');
            if ($card.length && $card.find('.is-invalid').length === 0) {
                $card.removeClass('has-error');
            }
        }
    });

    // Custom Validation & Summernote Sync on Submit
    $('#builderForm').on('submit', function (e) {
        let firstInvalid = null;

        // Sync every Summernote editor content back into its textarea
        $('#questionsWrapper .q-text').each(function () {
            if ($(this).data('summernote')) {
                $(this).val($(this).summernote('code'));
            }
        });

        const $asmt = $('#mainAssessmentSelect');
        if (!$asmt.val()) {
            $asmt.addClass('is-invalid');
            firstInvalid = $asmt;
        }

        $('#questionsWrapper .qb-card').each(function () {
            const $card = $(this);
            let cardHasErr = false;

            $card.find('.opt-text').each(function () {
                if ($.trim($(this).val()) === '') {
                    $(this).addClass('is-invalid');
                    cardHasErr = true;
                    if (!firstInvalid) firstInvalid = $(this);
                }
            });

            if (cardHasErr) {
                $card.addClass('has-error').removeClass('is-collapsed');
            } else {
                $card.removeClass('has-error');
            }
        });

        if (firstInvalid) {
            e.preventDefault();
            showToast('Please fill all required fields highlighted in red.');
            firstInvalid[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
            firstInvalid.focus();
        }
    });

    // CSV Modal Logic, Existing Warning & Reset
    function updateCsvExistingWarn() {
        const cnt = parseInt($('#modalAssessmentSelect option:selected').data('count'), 10) || 0;
        if (cnt > 0) {
            $('#csvExistingCount').text(cnt);
            $('#csvExistingWarn').show();
        } else {
            $('#csvExistingWarn').hide();
        }
    }

    $('#modalAssessmentSelect').on('change', updateCsvExistingWarn);

    $('#csvImportModal').on('show.bs.modal', function () {
        const val = $('#mainAssessmentSelect').val();
        if (val) {
            $('#modalAssessmentSelect').val(val).removeClass('is-invalid');
        }
        updateCsvExistingWarn();
    });

    $('#resetCsvModalBtn').on('click', function () {
        $('#modalAssessmentSelect').val('').removeClass('is-invalid');
        $('#csvExistingWarn').hide();
        $('#csvFileInput').val('');
        $('#csvFileName').text('Click here to choose CSV file');
        $('#csvFileError').hide();
    });

    $('#csvDrop').on('click', function (e) {
        if (e.target.id !== 'csvFileInput') $('#csvFileInput').trigger('click');
    });

    $('#csvFileInput').on('change', function () {
        const file = this.files[0];
        if (file) {
            $('#csvFileName').html('<span class="text-teal"><i class="bi bi-check-circle-fill me-1"></i>' + escapeHtml(file.name) + '</span>');
            $('#csvFileError').hide();
        } else {
            $('#csvFileName').text('Click here to choose CSV file');
        }
    });

    $('#csvImportForm').on('submit', function (e) {
        let valid = true;
        if (!$('#modalAssessmentSelect').val()) {
            $('#modalAssessmentSelect').addClass('is-invalid');
            valid = false;
        }
        if (!$('#csvFileInput').val()) {
            $('#csvFileError').show();
            valid = false;
        }
        if (!valid) {
            e.preventDefault();
            showToast('Please select an Assessment and upload a CSV file.');
        }
    });
});
