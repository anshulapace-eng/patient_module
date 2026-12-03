</main>

      <!-- <footer class="admin-footer">
        <div class="container-fluid px-3 px-lg-4">
          <span>Copyright 2026 adminHMD. <br> Developed by <a target="_blank" class="fw-bold text-success"
              href="https://github.com/HasanMahmudDev">Md. Hasan Mahmud</a> • Distributed by <a target="_blank"
              class="fw-bold text-success" href="https://themewagon.com">ThemeWagon</a> </span>
          <span>Professional dashboard template.</span>
        </div>
      </footer> -->
    </div>
  </div>

<script>
window.addEventListener("pageshow", function (event) {
    // Agar page browser cache (bfcache) se load hua hai toh page ko forcefully reload karein
    if (event.persisted) {
        window.location.reload();
    }
});
</script>
  <script src="assets/js/bootstrap.bundle.min.js"></script>
  <script src="assets/js/main.js"></script>
  <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
  <script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
  <!-- Select2 JS (Global) -->
  <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
  <script src="assets/js/common-toast.js" defer></script>

  <script>
$(document).ready(function() {
    // 1. Global DataTables Init
    if ($('.custom-datatable').length) {
        $('.custom-datatable').DataTable({
            "pageLength": 10,
            "responsive": true,
            "language": {
                "search": "",
                "searchPlaceholder": "Search here...", 
                "lengthMenu": "Show _MENU_ entries",
                "info": "Showing _START_ to _END_ of _TOTAL_ entries",
                "paginate": {
                    "previous": "<i class='fa-solid fa-chevron-left'></i>",
                    "next": "<i class='fa-solid fa-chevron-right'></i>"
                }
            },
            "order": [[0, "desc"]],
            "columnDefs": [
                { "orderable": false, "targets": "no-sort" } 
            ]
        });
    }

    // 2. Global Select2 Init (All patient_id dropdowns + any .select2-search dropdown)
    if ($.fn.select2) {
        $('select[name="patient_id"], select.select2-search').each(function() {
            var $el = $(this);
            if ($el.hasClass('select2-hidden-accessible')) return;

            var placeholderText = $el.data('placeholder') || '-- Search & Select Patient --';
            $el.select2({
                placeholder: placeholderText,
                allowClear: true,
                width: '100%'
            });

            // Select2 value change par native 'change' event fire karein
            $el.on('select2:select select2:clear', function() {
                this.dispatchEvent(new Event('change', { bubbles: true }));
            });
        });
    }
});
</script>
</body>

</html>