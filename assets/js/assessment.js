$(document).ready(function () {
    const assessmentModalEl = document.getElementById('assessmentModal');
    const confirmModalEl    = document.getElementById('confirmActionModal');
    if (!assessmentModalEl || !confirmModalEl) return;

    const assessmentModal = new bootstrap.Modal(assessmentModalEl);
    const confirmModal    = new bootstrap.Modal(confirmModalEl);
    let toastTimer        = null;

    function showErrorToast(message) {
        const $toast = $('#asmtJsToast');
        $('#asmtJsToastMsg').text(message);
        $toast.stop(true, true).css('display', 'flex').hide().fadeIn(180);

        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () {
            $toast.fadeOut(220);
        }, 3500);
    }

    $('#asmtJsToastClose').on('click', function () {
        clearTimeout(toastTimer);
        $('#asmtJsToast').fadeOut(180);
    });

    function clearFormValidation() {
        $('#asmtTitle, #asmtCode, #asmtFormUrl').removeClass('is-invalid');
    }

    function initTooltips() {
        document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(function (el) {
            const existing = bootstrap.Tooltip.getInstance(el);
            if (existing) existing.dispose();
            new bootstrap.Tooltip(el, { trigger: 'hover focus' });
        });
    }

    initTooltips();

    // Sr. No. ko hamesha 1 se start rakhna (chahe custom-datatable me default desc order laga ho)
    if ($.fn.DataTable && $.fn.DataTable.isDataTable('#assessmentsTable')) {
        const dt = $('#assessmentsTable').DataTable();
        dt.order([]).draw(false);

        dt.on('order.dt search.dt draw.dt', function () {
            let i = 1;
            dt.cells(null, 0, { search: 'applied', order: 'applied' }).every(function () {
                this.data(i++);
            });
        });
    }

    // Re-init tooltips jab custom-datatable paginate ya search par redraw ho
    $('#assessmentsTable').on('draw.dt', function () {
        initTooltips();
    });

    // Live error removal jaise hi user type kare
    $('#asmtTitle, #asmtCode, #asmtFormUrl').on('input', function () {
        if ($.trim($(this).val()) !== '') {
            $(this).removeClass('is-invalid');
        }
    });

    // Custom Form Validation on Submit
    $('#assessmentForm').on('submit', function (e) {
        const requiredFields = ['#asmtTitle', '#asmtCode', '#asmtFormUrl'];
        let firstInvalid = null;

        requiredFields.forEach(function (selector) {
            const $input = $(selector);
            if ($.trim($input.val()) === '') {
                $input.addClass('is-invalid');
                if (!firstInvalid) {
                    firstInvalid = $input;
                }
            } else {
                $input.removeClass('is-invalid');
            }
        });

        if (firstInvalid) {
            e.preventDefault();
            showErrorToast('Please fill all required fields (Name, Short Code, and Form URL).');
            firstInvalid.focus();
        }
    });

    // Open Create Modal
    $('#openCreateModalBtn').on('click', function () {
        clearFormValidation();
        $('#assessmentModalTitle').text('Create Assessment');
        $('#asmtAction').val('create');
        $('#asmtId').val(0);
        $('#asmtTitle, #asmtCode, #asmtFormUrl, #asmtDescription').val('');
        $('#asmtMaxScore').val(0);
        $('#asmtStatus').val('Active');
        assessmentModal.show();
    });

    // Open Edit Modal
    $(document).on('click', '.btn-edit-asmt', function () {
        clearFormValidation();
        const data = $(this).data('asmt') || {};
        $('#assessmentModalTitle').text('Edit Assessment');
        $('#asmtAction').val('update');
        $('#asmtId').val(data.id || 0);
        $('#asmtTitle').val(data.title || '');
        $('#asmtCode').val(data.code || '');
        $('#asmtMaxScore').val(data.max_score || 0);
        $('#asmtFormUrl').val(data.form_url || '');
        $('#asmtStatus').val(data.status || 'Active');
        $('#asmtDescription').val(data.description || '');
        assessmentModal.show();
    });

    // Open Yes/No Confirmation Modal for Status Toggle
    $(document).on('click', '.btn-toggle-status', function () {
        const id           = $(this).data('id');
        const title        = $(this).data('title');
        const nextStatus   = $(this).data('next-status');
        const isActivating = nextStatus === 'Active';

        $('#confirmActionType').val('toggle_status');
        $('#confirmActionId').val(id);
        $('#confirmNewStatus').val(nextStatus);

        $('#confirmIconWrap')
            .removeClass('bg-danger-subtle text-danger bg-success-subtle text-success')
            .addClass(isActivating ? 'bg-success-subtle text-success' : 'bg-danger-subtle text-danger');
        $('#confirmIcon')
            .removeClass()
            .addClass(isActivating ? 'bi bi-check-circle-fill' : 'bi bi-x-circle-fill');

        $('#confirmModalTitle').text('Change Status?');
        $('#confirmModalMessage').html(
            'Are you sure you want to mark <strong>' + $('<div>').text(title).html() + '</strong> as <strong>' + nextStatus + '</strong>?'
        );

        $('#confirmYesBtn')
            .removeClass('btn-danger btn-success btn-teal')
            .addClass(isActivating ? 'btn-success' : 'btn-danger')
            .text('Yes, ' + (isActivating ? 'Activate' : 'Deactivate'));

        confirmModal.show();
    });

    // Open Yes/No Confirmation Modal for Delete
    $(document).on('click', '.btn-delete-asmt', function () {
        const id    = $(this).data('id');
        const title = $(this).data('title');

        $('#confirmActionType').val('delete');
        $('#confirmActionId').val(id);
        $('#confirmNewStatus').val('');

        $('#confirmIconWrap')
            .removeClass('bg-danger-subtle text-danger bg-success-subtle text-success')
            .addClass('bg-danger-subtle text-danger');
        $('#confirmIcon')
            .removeClass()
            .addClass('bi bi-trash3-fill');

        $('#confirmModalTitle').text('Delete Assessment?');
        $('#confirmModalMessage').html(
            'Are you sure you want to delete <strong>' + $('<div>').text(title).html() + '</strong>? This action cannot be undone.'
        );

        $('#confirmYesBtn')
            .removeClass('btn-danger btn-success btn-teal')
            .addClass('btn-danger')
            .text('Yes, Delete');

        confirmModal.show();
    });
});