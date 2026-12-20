<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$sessions_modal_can_delete = app_can_delete_assessment_records();
?>

<!-- Common Dynamic AJAX Sessions Modal Styles -->
<style>
    /* Clearly Clickable Sessions Button (Main Table) */
    .sessions-modal-btn {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 4px 10px;
        border-radius: 7px;
        background: #f0fdfa;
        color: #0f766e;
        border: 1px solid #5eead4;
        font-size: 11.5px;
        font-weight: 600;
        cursor: pointer;
        box-shadow: 0 1px 2px rgba(15, 118, 110, 0.12);
        transition: all 0.16s ease;
        white-space: nowrap;
    }

    .sessions-modal-btn::after {
        content: "\f054";
        font-family: "Font Awesome 6 Free";
        font-weight: 900;
        font-size: 9px;
        opacity: 0.75;
        margin-left: 2px;
        transition: transform 0.16s ease;
    }

    .sessions-modal-btn:hover {
        background: #0f766e;
        border-color: #0f766e;
        color: #fff;
        transform: translateY(-1px);
        box-shadow: 0 4px 10px rgba(15, 118, 110, 0.25);
    }

    .sessions-modal-btn:hover::after {
        opacity: 1;
        transform: translateX(2px);
    }

    .sessions-modal-btn:active {
        transform: translateY(0);
    }

  /* Smart Compact Sessions Modal */
#commonSessionsModal .modal-dialog {
    max-width: 992px;
    width: 95%;
}



    #commonSessionsModal .modal-header {
        padding: 10px 16px;
    }

    #commonSessionsModal .modal-body {
        padding: 12px 14px;
    }

    /* Compact Modal Table Rows & Cells */
    #commonSessionsTable {
        font-size: 12px;
        margin-bottom: 0;
    }

    #commonSessionsTable thead th {
        padding: 7px 8px;
        font-size: 10.5px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.04em;
        color: #475569;
        white-space: nowrap;
    }

    #commonSessionsTable tbody td {
        padding: 6px 8px;
        line-height: 1.2;
        vertical-align: middle;
        white-space: nowrap;
    }

    #commonSessionsTable .badge {
        font-size: 10.5px;
        padding: 3px 6px;
        font-weight: 600;
    }

    #commonSessionsTable .modal-act-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 26px;
        height: 26px;
        padding: 0;
        font-size: 11.5px;
        border-radius: 6px;
    }

    /* Compact DataTable Controls inside Modal (Arrow Overlap Fixed) */
    #commonSessionsModal .dataTables_wrapper .dataTables_length,
    #commonSessionsModal .dataTables_wrapper .dataTables_filter {
        font-size: 12px;
        margin-bottom: 8px;
    }

    #commonSessionsModal .dataTables_wrapper .dataTables_filter input {
        padding: 3px 10px;
        font-size: 12px;
        border: 1px solid #cbd5e1;
        border-radius: 6px;
    }

    #commonSessionsModal .dataTables_wrapper .dataTables_length select {
        padding: 3px 28px 3px 10px !important;
        min-width: 62px;
        font-size: 12px;
        border: 1px solid #cbd5e1;
        border-radius: 6px;
        background-position: right 8px center;
    }

    #commonSessionsModal .dataTables_wrapper .dataTables_info,
    #commonSessionsModal .dataTables_wrapper .dataTables_paginate {
        font-size: 11.5px;
        padding-top: 8px;
    }
</style>

<!-- Common Dynamic AJAX Sessions Modal -->
<div class="modal fade" id="commonSessionsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg rounded-4 overflow-hidden">
            <div class="modal-header bg-light border-bottom" style="border-left: 4px solid #0f766e;">
                <h6 class="modal-title fw-bold mb-0 fs-6" id="commonSessionsTitle">
                    <i class="fa-solid fa-clock-rotate-left text-secondary me-2"></i>
                    <span>Session History</span>
                </h6>
                <div class="d-flex align-items-center gap-2 ms-auto">
                    <?php if ($sessions_modal_can_delete): ?>
                        <button type="button" id="modalBulkDeleteBtn" class="btn btn-sm btn-danger d-none py-1 px-2" style="font-size:11.5px;">
                            <i class="bi bi-trash me-1"></i> Delete (<span id="modalSelectedCount">0</span>)
                        </button>
                    <?php endif; ?>
                    <a href="#" id="commonProgressBtn" class="btn btn-sm btn-primary d-none py-1 px-2" style="background:#4338ca;border-color:#4338ca;font-size:11.5px;">
                        <i class="fa-solid fa-chart-pie me-1"></i> Progress Report
                    </a>
                    <button type="button" class="btn-close m-0" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
            </div>
            <div class="modal-body">
                <div id="commonSessionsLoader" class="text-center py-4 d-none">
                    <div class="spinner-border mb-2" role="status" style="width: 1.8rem; height: 1.8rem; color: #0f766e;">
                        <span class="visually-hidden">Loading...</span>
                    </div>
                    <div class="text-muted small fw-semibold">Loading patient sessions...</div>
                </div>

                <div id="commonSessionsError" class="alert alert-danger d-none mb-0 small py-2"></div>

                <div id="commonSessionsTableWrap" class="table-responsive">
                    <table id="commonSessionsTable" class="table table-hover align-middle w-100">
                        <thead class="table-light" id="commonSessionsThead"></thead>
                        <tbody id="commonSessionsTbody"></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<?php if ($sessions_modal_can_delete): ?>
<!-- Common Yes / No Delete Confirmation Modal (Single + Bulk) -->
<div class="modal fade" id="commonDeleteModal" tabindex="-1" aria-hidden="true" style="z-index: 1065;">
    <div class="modal-dialog modal-dialog-centered" style="max-width: 390px;">
        <div class="modal-content border-0 shadow-lg rounded-4">
            <div class="modal-body text-center p-4">
                <div class="text-danger fs-2 mb-2">
                    <i class="fa-solid fa-triangle-exclamation"></i>
                </div>
                <h5 class="fw-bold mb-2">Confirm Delete</h5>
                <p class="text-muted small mb-4" id="commonDeleteMsg">Are you sure?</p>
                <form method="post" action="" id="commonDeleteForm" class="d-flex justify-content-center gap-2">
                    <input type="hidden" name="csrf_token" id="commonDeleteCsrf">
                    <div id="commonDeleteInputs"></div>
                    <button type="button" class="btn btn-sm btn-light border px-3 py-2" data-bs-dismiss="modal">No, Cancel</button>
                    <button type="submit" id="commonDeleteSubmit" value="1" class="btn btn-sm btn-danger px-3 py-2">Yes, Delete</button>
                </form>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
$(function () {
    var sessionsDT = null;
    var activeXhr = null;
    var currentPatientName = 'Patient';
    var canDeleteSessions = <?php echo $sessions_modal_can_delete ? 'true' : 'false'; ?>;

    function escapeAttr(str) {
        return String(str == null ? '' : str)
            .replace(/&/g, '&amp;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;');
    }

    function openDeletePopup(opts) {
        if (!canDeleteSessions) return;
        var cfg = window.SESSIONS_MODAL || {};
        $('#commonDeleteMsg').text((opts.msg || 'Are you sure?') + ' This cannot be undone.');
        $('#commonDeleteCsrf').val(cfg.csrf || '');

        var $inputs = $('#commonDeleteInputs').empty();
        if ($.isArray(opts.ids)) {
            $.each(opts.ids, function (_, idVal) {
                $inputs.append($('<input>', { type: 'hidden', name: opts.field, value: idVal }));
            });
        } else {
            $inputs.append($('<input>', { type: 'hidden', name: opts.field, value: opts.id }));
        }

        if (opts.submit) {
            $('#commonDeleteSubmit').attr('name', opts.submit);
        } else {
            $('#commonDeleteSubmit').removeAttr('name');
        }

        bootstrap.Modal.getOrCreateInstance($('#commonDeleteModal')[0]).show();
    }

    /* =====================================================
       1. MAIN TABLE CHECKBOXES & BULK DELETE
       ===================================================== */
    function syncMainBulkUI() {
        if (!canDeleteSessions) return;
        var $boxes = $('.js-main-row-check');
        var $checked = $boxes.filter(':checked');
        $('#mainSelectedCount').text($checked.length);
        $('#mainBulkDeleteBtn').toggleClass('d-none', $checked.length === 0);

        var $all = $('.js-main-select-all');
        if ($all.length) {
            $all.prop('checked', $boxes.length > 0 && $checked.length === $boxes.length);
            $all.prop('indeterminate', $checked.length > 0 && $checked.length < $boxes.length);
        }
    }

    if (canDeleteSessions) {
        $(document).on('change', '.js-main-select-all', function () {
            $('.js-main-row-check').prop('checked', $(this).is(':checked'));
            syncMainBulkUI();
        });

        $(document).on('change', '.js-main-row-check', syncMainBulkUI);

        $(document).on('click', '#mainBulkDeleteBtn', function () {
            var cfg = window.SESSIONS_MODAL || {};
            var ids = $('.js-main-row-check:checked').map(function () { return $(this).val(); }).get();
            if (!ids.length) return;

            openDeletePopup({
                ids: ids,
                field: cfg.bulkMainField || 'patient_ids[]',
                submit: cfg.bulkMainSubmit || 'bulk_delete_patients',
                msg: 'Delete all sessions for ' + ids.length + ' selected patient' + (ids.length === 1 ? '' : 's') + '?'
            });
        });
    }

    /* =====================================================
       2. MODAL TABLE CHECKBOXES & BULK DELETE
       ===================================================== */
    function syncModalBulkUI() {
        if (!canDeleteSessions) return;
        var $boxes = $('#commonSessionsTbody .js-modal-row-check');
        var $checked = $boxes.filter(':checked');
        $('#modalSelectedCount').text($checked.length);
        $('#modalBulkDeleteBtn').toggleClass('d-none', $checked.length === 0);

        var $all = $('#modalSelectAll');
        if ($all.length) {
            $all.prop('checked', $boxes.length > 0 && $checked.length === $boxes.length);
            $all.prop('indeterminate', $checked.length > 0 && $checked.length < $boxes.length);
        }
    }

    if (canDeleteSessions) {
        $(document).on('change', '#modalSelectAll', function () {
            $('#commonSessionsTbody .js-modal-row-check').prop('checked', $(this).is(':checked'));
            syncModalBulkUI();
        });

        $(document).on('change', '#commonSessionsTbody .js-modal-row-check', syncModalBulkUI);

        $(document).on('click', '#modalBulkDeleteBtn', function () {
            var cfg = window.SESSIONS_MODAL || {};
            var ids = $('#commonSessionsTbody .js-modal-row-check:checked').map(function () { return $(this).val(); }).get();
            if (!ids.length) return;

            openDeletePopup({
                ids: ids,
                field: cfg.bulkSessionField || 'session_ids[]',
                submit: cfg.bulkSessionSubmit || 'bulk_delete_sessions',
                msg: 'Delete ' + ids.length + ' selected session' + (ids.length === 1 ? '' : 's') + ' for ' + currentPatientName + '?'
            });
        });
    }

    /* =====================================================
       3. AJAX LOAD SESSIONS MODAL ON CLICK
       ===================================================== */
    $(document).on('click', '.js-open-sessions', function () {
        var cfg = window.SESSIONS_MODAL || {};
        var pid = $(this).data('patient-id');
        currentPatientName = $(this).data('patient-name') || 'Patient';
        var cols = cfg.columns || [];

        // Abort any in-flight request to prevent race conditions
        if (activeXhr && activeXhr.readyState !== 4) {
            activeXhr.abort();
        }

        $('#commonSessionsTitle span').text((cfg.title || 'Assessment') + ' Sessions — ' + currentPatientName);
        $('#modalBulkDeleteBtn').addClass('d-none');
        $('#commonSessionsError').addClass('d-none').text('');

        // Dynamic Progress Report URL (uses progressUrl or auto-builds from cfg.type)
        var progressHref = '';
        if (cfg.progressUrl) {
            progressHref = cfg.progressUrl + encodeURIComponent(pid);
        } else if (cfg.type) {
            progressHref = 'assessment-session-report.php?type=' + encodeURIComponent(cfg.type) + '&patient_id=' + encodeURIComponent(pid);
        }

        if (progressHref) {
            $('#commonProgressBtn').attr('href', progressHref).removeClass('d-none');
        } else {
            $('#commonProgressBtn').addClass('d-none');
        }

        // Destroy old DataTable & clear namespaced listener
        $('#commonSessionsTable').off('draw.dt.sessionsModal');
        if ($.fn.DataTable && $.fn.DataTable.isDataTable('#commonSessionsTable')) {
            $('#commonSessionsTable').DataTable().destroy();
            sessionsDT = null;
        }
        $('#commonSessionsThead').empty();
        $('#commonSessionsTbody').empty();
        $('#commonSessionsTableWrap').addClass('d-none');
        $('#commonSessionsLoader').removeClass('d-none');

        bootstrap.Modal.getOrCreateInstance($('#commonSessionsModal')[0]).show();

        // AJAX GET Request
        activeXhr = $.getJSON(cfg.ajaxUrl || window.location.pathname, { ajax_sessions: 1, patient_id: pid })
            .done(function (res) {
                var rows = (res && $.isArray(res.rows)) ? res.rows : [];
                $('#commonSessionsTitle span').text((cfg.title || 'Assessment') + ' Sessions — ' + currentPatientName + ' (' + rows.length + ')');

                // Add bulk-selection controls only for roles allowed to delete
                var theadHtml = '<tr>';
                if (canDeleteSessions) {
                    theadHtml += '<th class="no-sort text-center" style="width:30px;"><input type="checkbox" id="modalSelectAll" class="form-check-input m-0" aria-label="Select all sessions"></th>';
                }
                $.each(cols, function (_, col) {
                    theadHtml += '<th>' + escapeAttr(col.label) + '</th>';
                });
                theadHtml += '<th class="no-sort">Actions</th></tr>';
                $('#commonSessionsThead').html(theadHtml);

                var tbodyHtml = '';
                $.each(rows, function (idx, row) {
                    tbodyHtml += '<tr>';
                    if (canDeleteSessions) {
                        tbodyHtml += '<td class="text-center"><input type="checkbox" class="form-check-input js-modal-row-check m-0" value="' + escapeAttr(row.id) + '" aria-label="Select session"></td>';
                    }

                    $.each(cols, function (_, col) {
                        var val = row[col.key] !== undefined ? row[col.key] : '—';
                        var latestBadge = (col.key === 'session' && idx === 0)
                            ? ' <span class="badge bg-success-subtle text-success ms-1">Latest</span>' : '';
                        tbodyHtml += '<td>' + val + latestBadge + '</td>';
                    });

                    var actions = '<div class="d-flex align-items-center gap-1">';
                    if (cfg.reportUrl && row.can_report !== false) {
                        actions += '<a href="' + escapeAttr(cfg.reportUrl + row.id) + '" class="btn btn-outline-success modal-act-btn" title="View Report"><i class="fa-solid fa-file-waveform"></i></a>';
                    }
                    if (cfg.editUrl && row.can_edit !== false) {
                        actions += '<a href="' + escapeAttr(cfg.editUrl + row.id) + '" class="btn btn-outline-secondary modal-act-btn" title="Edit"><i class="bi bi-pencil-square"></i></a>';
                    }
                    if (canDeleteSessions && row.can_delete !== false) {
                        var delMsg = 'Delete ' + (row.session_text || 'this session') + ' for ' + currentPatientName + '?';
                        actions += '<button type="button" class="btn btn-outline-danger modal-act-btn js-open-delete"'
                            + ' data-id="' + escapeAttr(row.id) + '"'
                            + ' data-field="' + escapeAttr(cfg.deleteField || 'assessment_id') + '"'
                            + ' data-submit="' + escapeAttr(cfg.deleteSubmit || '') + '"'
                            + ' data-msg="' + escapeAttr(delMsg) + '"'
                            + ' title="Delete"><i class="bi bi-trash"></i></button>';
                    }
                    actions += '</div>';

                    tbodyHtml += '<td>' + actions + '</td></tr>';
                });
                $('#commonSessionsTbody').html(tbodyHtml);

                $('#commonSessionsLoader').addClass('d-none');
                $('#commonSessionsTableWrap').removeClass('d-none');

                // Init DataTable (disable sorting on checkbox col only if present, plus last actions col)
                if ($.fn.DataTable) {
                    sessionsDT = $('#commonSessionsTable').DataTable({
                        pageLength: 10,
                        lengthMenu: [10, 25, 50, 100],
                        order: [],
                        columnDefs: [{ orderable: false, targets: canDeleteSessions ? [0, -1] : [-1] }],
                        language: {
                            emptyTable: 'No sessions found.',
                            search: 'Search:'
                        }
                    });
                    if (canDeleteSessions) {
                        $('#commonSessionsTable').off('draw.dt.sessionsModal').on('draw.dt.sessionsModal', syncModalBulkUI);
                    }
                }
            })
            .fail(function (jqXHR, textStatus) {
                if (textStatus === 'abort') return;
                $('#commonSessionsLoader').addClass('d-none');
                $('#commonSessionsError').text('Failed to load sessions. Please try again.').removeClass('d-none');
            });
    });

    $('#commonSessionsModal').on('shown.bs.modal', function () {
        if (sessionsDT) sessionsDT.columns.adjust();
    });

    /* =====================================================
       4. SINGLE / PATIENT DELETE BUTTON CLICK
       ===================================================== */
    $(document).on('click', '.js-open-delete', function () {
        if (!canDeleteSessions) return;
        var cfg = window.SESSIONS_MODAL || {};
        var $btn = $(this);

        openDeletePopup({
            id: $btn.data('id'),
            field: $btn.data('field') || cfg.deleteField || 'assessment_id',
            submit: $btn.data('submit') !== undefined ? $btn.data('submit') : (cfg.deleteSubmit || ''),
            msg: $btn.data('msg') || 'Are you sure you want to delete this record?'
        });
    });
});
</script>
