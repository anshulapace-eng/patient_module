<?php 
if (session_status() === PHP_SESSION_NONE) {
    session_start(); 
}

if (!isset($_SESSION['user_login'])) { 
    header("Location: login.php");
    exit();
}

header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");
?> 
<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="description" content="adminHMD professional admin dashboard template">
  <title><?php echo isset($page_title) ? htmlspecialchars($page_title, ENT_QUOTES, 'UTF-8') : 'Dashboard | adminHMD'; ?></title>

  <link rel="stylesheet" href="assets/css/bootstrap.min.css">
  <link rel="stylesheet" href="assets/vendors/bootstrap-icons/bootstrap-icons.css">
  <link rel="stylesheet" href="assets/css/style.css">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    
  <!-- FontAwesome for Icons -->
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

  <!-- DataTables Bootstrap 5 CSS -->
  <link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css">

  <!-- Select2 CSS (Global) -->
  <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
<link rel="stylesheet" href="assets/css/common-toast.css">
  <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>

  <!-- Custom CSS for Dropdown Animation, DataTables & Select2 -->
  <style>
    /* Menu Items Alignment */
    .sidebar-nav .nav-item {
      width: 100%;
    }

    /* Arrow icon transition */
    .collapse-indicator i {
      transition: transform 0.3s ease;
      display: inline-block;
    }

    /* Rotate arrow when dropdown is open */
    .nav-link[aria-expanded="true"] .collapse-indicator i {
      transform: rotate(180deg);
    }

    /* DataTables Search & Pagination Styling */
    .dataTables_wrapper .row {
        align-items: center;
        margin-bottom: 15px;
    }
    
    .dataTables_filter input {
        border: 1px solid #cbd5e1;
        border-radius: 8px;
        padding: 6px 12px;
        box-shadow: inset 0 1px 2px rgba(0,0,0,0.02);
    }

    .dataTables_filter input:focus {
        border-color: #3b82f6;
        outline: none;
        box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.2);
    }

    .dataTables_length select {
        border-radius: 6px;
        padding: 4px 28px 4px 10px;
        border: 1px solid #cbd5e1;
    }

    .page-item.active .page-link {
        background-color: #4f46e5;
        border-color: #4f46e5;
        border-radius: 6px;
    }

    .page-link {
        color: #475569;
        border-radius: 6px;
        margin: 0 3px;
        border: none;
    }

    /* Global Select2 Styling */
    .select2-container {
        width: 100% !important;
    }

    .select2-container--default .select2-selection--single {
        height: 41px;
        border: 1px solid #cbd5e1;
        border-radius: 8px;
        display: flex;
        align-items: center;
        padding: 0 8px;
        background-color: #fff;
        transition: border-color 0.15s ease, box-shadow 0.15s ease;
    }

    .select2-container--default.select2-container--focus .select2-selection--single,
    .select2-container--default.select2-container--open .select2-selection--single {
        border-color: #0f766e;
        box-shadow: 0 0 0 3px rgba(15, 118, 110, 0.14);
    }

    .select2-container--default .select2-selection--single .select2-selection__rendered {
        color: #0f172a;
        font-size: 13.5px;
        padding-left: 4px;
        padding-right: 24px;
        line-height: normal;
    }

    .select2-container--default .select2-selection--single .select2-selection__placeholder {
        color: #64748b;
    }

    .select2-container--default .select2-selection--single .select2-selection__arrow {
        height: 39px;
        right: 8px;
    }

    .select2-container--default .select2-selection--single .select2-selection__clear {
        margin-right: 6px;
        color: #94a3b8;
        font-size: 16px;
    }

    .select2-dropdown {
        border: 1px solid #cbd5e1;
        border-radius: 8px;
        box-shadow: 0 10px 25px -5px rgba(15, 23, 42, 0.12);
        overflow: hidden;
        z-index: 1060;
    }

    .select2-container--default .select2-search--dropdown .select2-search__field {
        border: 1px solid #cbd5e1;
        border-radius: 6px;
        padding: 6px 10px;
        font-size: 13px;
        outline: none;
    }

    .select2-container--default .select2-search--dropdown .select2-search__field:focus {
        border-color: #0f766e;
    }

    .select2-container--default .select2-results__option--highlighted.select2-results__option--selectable {
        background-color: #0f766e;
        color: #fff;
    }

    .select2-results__option {
        font-size: 13.5px;
        padding: 8px 12px;
    }

    /* Mobile view adjustments */
    @media (max-width: 767.98px) {
        .card-box { padding: 15px; }
        .dataTables_wrapper .row > div {
            margin-bottom: 10px;
            text-align: left !important;
        }
        .dataTables_filter {
            text-align: left !important;
            width: 100%;
        }
        .dataTables_filter input { width: 100%; margin-left: 0; margin-top: 5px; }
        
        .action-buttons {
            width: 100%;
            justify-content: space-between;
        }
        .action-buttons .btn { flex: 1; justify-content: center; }
    }
  </style>
</head>

<body class="<?php echo ((int)($_SESSION['role'] ?? 0) === 2 ? 'ace-role-patient' : 'ace-role-admin'); ?>">
  <div class="admin-shell">
    <div class="sidebar-backdrop" data-sidebar-close></div>
     <?php require('sidebar.php') ?>

    <div class="admin-main">
      <?php require('header.php') ?>

      <main class="dashboard-content">