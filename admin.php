<?php

session_start();

$DEBUG = false;
if ($DEBUG) { ini_set('display_errors', 1); error_reporting(E_ALL); } else { ini_set('display_errors', 0); }

$absKoneksi = '/var/www/vhosts/ppik.cianjurkab.go.id/public_html/e-sk/koneksi.php';

$koneksiCandidates = [
    $absKoneksi,
    (isset($_SERVER['DOCUMENT_ROOT']) ? rtrim($_SERVER['DOCUMENT_ROOT'], '/\\') . '/e-sk/koneksi.php' : null),
    __DIR__ . '/koneksi.php',
    __DIR__ . '/../koneksi.php',
];

$koneksiCandidates = array_filter($koneksiCandidates);

$koneksiLoaded = false;
foreach ($koneksiCandidates as $candidate) {
    if (file_exists($candidate)) {
        require_once $candidate;
        $koneksiLoaded = true;
        break;
    }
}

if (!$koneksiLoaded) {
    error_log('admin.php: koneksi.php not found. Tried: ' . implode(', ', $koneksiCandidates));
    http_response_code(500);
    echo "Internal Server Error: database connection file not found. Check koneksi.php path.";
    exit;
}

if (!isset($conn) || !($conn instanceof mysqli)) {
    error_log('admin.php: $conn invalid or not mysqli instance. Value: ' . var_export(isset($conn) ? $conn : null, true));
    http_response_code(500);
    echo "Database connection not available. Check koneksi.php (should set \$conn as mysqli).";
    exit;
}

if (empty($_SESSION['user_id'])) {
    header('Location: index.php');
    exit;
}
$user_id = (int) $_SESSION['user_id'];

// OPTIMASI: Cache hasil pengecekan struktur table di session
if (!isset($_SESSION['_admin_checks_cached'])) {
    $_SESSION['_admin_checks_cached'] = ['has_admin_col' => null, 'has_roles_table' => null];
}

function is_admin(mysqli $conn, int $user_id): bool {
    if (!empty($_SESSION['is_admin'])) return true;
    if (!empty($_SESSION['username']) && strtolower($_SESSION['username']) === 'admin') return true;

    if ($_SESSION['_admin_checks_cached']['has_admin_col'] === null) {
        try {
            $cols = $conn->query("SHOW COLUMNS FROM `users` LIKE 'is_admin'");
            $_SESSION['_admin_checks_cached']['has_admin_col'] = ($cols && $cols->num_rows > 0);
        } catch (Throwable $e) {
            $_SESSION['_admin_checks_cached']['has_admin_col'] = false;
        }
    }
    
    if ($_SESSION['_admin_checks_cached']['has_admin_col']) {
        $stmt = $conn->prepare("SELECT is_admin FROM users WHERE id = ? LIMIT 1");
        if ($stmt) {
            $stmt->bind_param('i', $user_id);
            $stmt->execute();
            $stmt->bind_result($isAdmin);
            if ($stmt->fetch()) {
                $stmt->close();
                $val = strtolower((string)$isAdmin);
                if (in_array($val, ['1','true','t','y','yes'], true)) return true;
            } else {
                $stmt->close();
            }
        }
    }

    if ($_SESSION['_admin_checks_cached']['has_roles_table'] === null) {
        try {
            $hasRoles = $conn->query("SHOW TABLES LIKE 'roles'");
            $_SESSION['_admin_checks_cached']['has_roles_table'] = ($hasRoles && $hasRoles->num_rows > 0);
        } catch (Throwable $e) {
            $_SESSION['_admin_checks_cached']['has_roles_table'] = false;
        }
    }
    
    if ($_SESSION['_admin_checks_cached']['has_roles_table']) {
        $stmt = $conn->prepare("SELECT 1 FROM user_roles ur JOIN roles r ON ur.role_id = r.id WHERE ur.user_id = ? AND r.name = 'admin' LIMIT 1");
        if ($stmt) {
            $stmt->bind_param('i', $user_id);
            $stmt->execute();
            $stmt->store_result();
            $is = $stmt->num_rows > 0;
            $stmt->close();
            return $is;
        }
    }

    return false;
}

if (!is_admin($conn, $user_id)) {
    http_response_code(403);
    echo "Access denied.";
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(16));
}
$csrf_token = $_SESSION['csrf_token'];

$admin_fs = realpath(__FILE__);
$protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'ppik.cianjurkab.go.id';
$script_dir = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
$admin_url = $protocol . '://' . $host . ($script_dir === '/' ? '' : $script_dir) . '/admin.php';

?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<title>Admin E-SK</title>
<meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="icon" type="image/x-icon" href="/img/favicon.ico">
<link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap4.min.css">

<style>
@import url('https://fonts.googleapis.com/css2?family=Inter:wght@300;400;600;700&display=swap');

:root{
  --card-bg: #ffffff;
  --muted: #6c757d;
  --accent-a: #6c5ce7;
  --accent-b: #00b4d8;
  --confirm-a: #10b981;
  --confirm-b: #06b6d4;
  --icon-border: rgba(47, 65, 85, 0.08);
  --icon-color: #334155;
  --icon-hover: linear-gradient(90deg,#6c5ce7,#00b4d8);
  --radius: 12px;
}

* {
  margin: 0;
  padding: 0;
  box-sizing: border-box;
}

html, body {
  width: 100%;
  height: 100%;
  overflow-x: hidden;
}

body {
  background: linear-gradient(180deg, #f7fbff 0%, #f5f7fa 100%);
  font-family: Inter, system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial;
  padding: 18px;
  color: #243b53;
  min-height: 100vh;
  overflow-x: hidden;
}

.container-fluid {
  padding-left: 0;
  padding-right: 0;
  width: 100%;
  max-width: 100%;
  margin: 0 auto;
}

.topbar {
  display:flex;
  align-items:center;
  justify-content:space-between;
  margin-bottom: 16px;
  padding: 18px 28px 8px 28px;
  background: transparent;
}

.top-actions {
  display:flex;
  gap:8px;
  align-items:center;
}

.btn-icon {
  width:40px;
  height:40px;
  display:inline-flex;
  align-items:center;
  justify-content:center;
  padding:0;
  border-radius:10px;
  color: var(--icon-color);
  background: transparent;
  border: 1px solid var(--icon-border);
  transition: transform .08s ease, background .12s ease, color .12s ease;
  box-shadow: none;
  cursor: pointer;
}
.btn-icon svg { width:20px; height:20px; stroke:currentColor; fill:none; }
.btn-icon:hover {
  background: var(--icon-hover);
  color: #fff;
  text-decoration:none;
  transform: translateY(-2px);
}

.search-wrap {
  flex: 1;
  max-width: 300px;
}

.card {
  border-radius: var(--radius);
  border: none;
  box-shadow: 0 8px 28px rgba(35,50,80,0.06);
  background: var(--card-bg);
  margin: 0 28px 16px 28px;
}

.table {
  border-collapse: separate;
  border-spacing: 0 8px;
  width: 100%;
}

.table thead th {
  background: transparent;
  border: none;
  color: #4b5563;
  font-weight: 700;
  padding: 12px 12px;
  white-space: nowrap;
  cursor: pointer;
  user-select: none;
}

.table thead th.sortable:hover {
  color: var(--accent-a);
}

.table thead th.sorting::after {
  content: ' ⇅';
  font-size: 0.8em;
  opacity: 0.5;
}

.table thead th.sorting_asc::after {
  content: ' ↑';
  font-size: 0.8em;
  opacity: 1;
}

.table thead th.sorting_desc::after {
  content: ' ↓';
  font-size: 0.8em;
  opacity: 1;
}

.table tbody tr {
  background: #fff;
  border-radius: 10px;
  box-shadow: inset 0 -1px 0 rgba(0,0,0,0.02);
}

.table tbody tr td {
  vertical-align: middle;
  border: none;
  padding: 12px 12px;
}

.table td .username {
  display: block;
  max-width: 320px;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  font-weight: 700;
  color: #1f3b5a;
}

.table td .small-muted {
  color: var(--muted);
  font-size:0.9rem;
  display:block;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.badge-status {
  font-weight:700;
  padding: 0.35em 0.55em;
  border-radius: 999px;
  font-size: 0.85rem;
}
.badge-sudah { background:#e6f9ea; color:#059500; }
.badge-belum { background:#fff0f0; color:#ff3c3c; }

.btn-reset-row {
  background: linear-gradient(90deg, var(--accent-a), var(--accent-b));
  border: none;
  color: #fff;
  font-weight:600;
  border-radius:11px;
  padding:3px 10px;
  font-size:0.90rem;
  box-shadow: 0 2px 6px rgba(99,102,241,0.12);
  transition: all 0.2s ease;
}
.btn-reset-row:not(:disabled):hover {
  transform: translateY(-2px);
  box-shadow: 0 4px 12px rgba(99,102,241,0.24);
}
.btn-reset-row.btn-sm { padding:3px 10px; font-size:0.8rem; }
.btn-reset-row:disabled { opacity: 0.45; cursor: not-allowed; box-shadow: none; }

.btn-confirm {
  background: linear-gradient(90deg, var(--confirm-a), var(--confirm-b));
  border: none;
  color: #fff;
  font-weight:700;
  border-radius:6px;
  padding:6px 12px;
}
.btn-confirm:disabled { opacity:0.6; cursor:not-allowed; }

.col-center { text-align:center; }

#dtSearchContainer input {
  min-width: 220px;
  border-radius: 8px;
  padding: 8px 10px;
  border: 1px solid #d2d8e0;
  font-size: 0.9rem;
}

.dataTables_wrapper {
  padding: 0 !important;
}

.dataTables_processing {
  position: fixed;
  top: 50%;
  left: 50%;
  transform: translate(-50%, -50%);
  background: rgba(0,0,0,0.8);
  color: #fff;
  padding: 20px 40px;
  border-radius: 8px;
  z-index: 1000;
}

.dataTables_wrapper .dataTables_length {
  display: flex;
  align-items: center;
  gap: 8px;
  margin: 0;
  padding: 0;
}

.dataTables_wrapper .dataTables_length label {
  margin: 0;
  font-weight: 600;
  color: #4b5563;
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 0.9rem;
}

.dataTables_wrapper .dataTables_length select {
  padding: 6px 10px;
  border: 1px solid #d2d8e0;
  border-radius: 8px;
  background: #fff;
  color: #243b53;
  font-size: 0.9rem;
  cursor: pointer;
}

.dataTables_top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 15px;
  padding: 12px 12px;
  flex-wrap: wrap;
}

.dataTables_left {
  display: flex;
  align-items: center;
  gap: 15px;
  flex-wrap: wrap;
}

.dataTables_left .dataTables_length {
  margin: 0 !important;
  padding: 0 !important;
}

.filter-wrapper {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-left: auto;
  flex-wrap: wrap;
}

.filter-label {
  font-weight: 600;
  color: #4b5563;
  font-size: 0.9rem;
  white-space: nowrap;
}

.filter-select {
  min-width: 140px;
  border-radius: 8px;
  padding: 6px 10px;
  border: 1px solid #d2d8e0;
  background: #fff;
  color: #243b53;
  font-size: 0.9rem;
  transition: border-color .2s ease;
  cursor: pointer;
}

.filter-select:focus {
  outline: none;
  border-color: var(--accent-a);
  box-shadow: 0 0 0 3px rgba(108, 92, 231, 0.1);
}

.dataTables_bottom {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 12px 12px;
  gap: 15px;
  flex-wrap: wrap;
}

.dataTables_wrapper .dataTables_paginate {
  gap: 0;  /* Menghilangkan gap antar button */
  margin: 0;
}

.dataTables_wrapper .dataTables_paginate .paginate_button {
  margin: 0 !important;
  font-size: 0.8rem !important;
  border-radius: 4px;
  min-width: 28px;
  text-align: center;
}

.dataTables_wrapper .dataTables_info {
  padding: 0 !important;
  font-size: 0.8rem;
  color: #6c757d;
  white-space: nowrap;
}

th.select-col, td.select-col {
  width: 36px;
  text-align: center;
  padding: 10px 4px !important;
}

th.no-col, td.no-col {
  width: 50px;
  text-align: center;
  padding: 10px 4px !important;
}

.table-header-controls {
  padding: 12px 14px;
  border-bottom: 1px solid #e5e7eb;
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 12px;
  flex-wrap: wrap;
  background: #f9fafb;
}

.table-header-left {
  display: flex;
  gap: 10px;
  align-items: center;
  flex-wrap: wrap;
}

.table-header-right {
  display: flex;
  gap: 8px;
  align-items: center;
  flex-wrap: wrap;
}

.rows-per-page {
  display: flex;
  gap: 6px;
  align-items: center;
  font-size: 12px;
}

.rows-per-page button {
  padding: 4px 10px;
  font-size: 11px;
  border: 1px solid #d1d5db;
  background: white;
  color: #374151;
  border-radius: 4px;
  cursor: pointer;
  transition: all 0.2s;
}

.rows-per-page button:hover {
  background: #f3f4f6;
  border-color: #9ca3af;
}

.rows-per-page button.active {
  background: #0b9444;
  color: white;
  border-color: #0b9444;
}

.search-box {
  width: 200px;
  font-size: 12px;
  padding: 5px 10px !important;
}

/* Toast Notification */
.export-toast {
  position: fixed;
  bottom: 20px;
  right: 20px;
  background: linear-gradient(90deg, #10b981, #059669);
  color: white;
  padding: 14px 18px;
  border-radius: 8px;
  box-shadow: 0 4px 12px rgba(16, 185, 129, 0.3);
  font-size: 13px;
  font-weight: 600;
  z-index: 1000;
  animation: slideIn 0.3s ease-out;
}

.export-toast.error {
  background: linear-gradient(90deg, #ef4444, #dc2626);
  box-shadow: 0 4px 12px rgba(239, 68, 68, 0.3);
}

@keyframes slideIn {
  from {
    transform: translateX(400px);
    opacity: 0;
  }
  to {
    transform: translateX(0);
    opacity: 1;
  }
}

@media (max-width: 1400px) {
  .topbar {
    padding: 15px 20px 8px 20px;
  }
  
  .card {
    margin: 0 20px 16px 20px;
  }
  
  .dataTables_top,
  .dataTables_bottom {
    padding: 10px 10px;
  }
}

@media (max-width: 1024px) {
  .topbar {
    flex-direction: column;
    align-items: flex-start;
    gap: 12px;
    padding: 12px 16px 8px 16px;
  }

  .search-wrap {
    width: 100%;
    max-width: 100%;
  }

  .dataTables_top {
    flex-direction: column;
    align-items: stretch;
    padding: 10px 10px;
  }

  .dataTables_left {
    width: 100%;
  }

  .filter-wrapper {
    margin-left: 0;
    width: 100%;
    justify-content: flex-start;
  }

  .filter-select {
    flex: 1;
    min-width: 100px;
  }

  .card {
    margin: 0 16px 16px 16px;
  }

  .dataTables_bottom {
    flex-direction: column;
    align-items: stretch;
    padding: 10px 10px;
  }

  .dataTables_wrapper .dataTables_paginate {
    justify-content: center;
    width: 100%;
  }

  .dataTables_wrapper .dataTables_info {
    text-align: center;
    width: 100%;
    margin-bottom: 8px;
  }
}

@media (max-width: 768px) {
  body {
    padding: 10px;
  }

  .topbar {
    padding: 10px 12px 8px 12px;
    flex-direction: column;
    align-items: flex-start;
  }

  .top-actions {
    width: 100%;
    justify-content: flex-start;
  }

  .card {
    margin: 0 0 16px 0;
    padding: 10px !important;
  }

  .table {
    font-size: 0.8rem;
  }

  .table thead th,
  .table tbody tr td {
    padding: 8px 6px;
  }

  .btn-reset-row {
    padding: 2px 6px;
    font-size: 0.7rem;
  }

  .dataTables_top {
    flex-direction: column;
    padding: 8px 6px;
    gap: 8px;
  }

  .dataTables_left {
    width: 100%;
  }

  .filter-wrapper {
    width: 100%;
    margin-left: 0;
  }

  .filter-select {
    flex: 1;
    min-width: 80px;
    font-size: 0.8rem;
  }

  .dataTables_wrapper .dataTables_length label {
    font-size: 0.8rem;
  }

  .dataTables_bottom {
    flex-direction: column;
    align-items: stretch;
    padding: 8px 6px;
    gap: 8px;
  }

  .dataTables_wrapper .dataTables_paginate {
    justify-content: center;
    width: 100%;
  }

  .dataTables_wrapper .dataTables_paginate .paginate_button {
    padding: 4px 6px !important;
    margin: 1px 1px !important;
    font-size: 0.7rem !important;
    min-width: 24px;
  }

  .dataTables_wrapper .dataTables_info {
    text-align: center;
    width: 100%;
    font-size: 0.75rem;
    margin-bottom: 8px;
  }

  #dtSearchContainer input {
    min-width: 100%;
    width: 100%;
    font-size: 0.85rem;
  }
}

@media (max-width: 480px) {
  body {
    padding: 8px;
  }

  .topbar {
    padding: 8px 8px 6px 8px;
    margin-bottom: 8px;
  }

  .btn-icon {
    width: 36px;
    height: 36px;
  }

  .card {
    margin: 0 0 12px 0;
    padding: 8px !important;
  }

  .table {
    font-size: 0.75rem;
  }

  .table thead th,
  .table tbody tr td {
    padding: 6px 4px;
  }

  .btn-reset-row {
    padding: 2px 4px;
    font-size: 0.65rem;
  }

  .dataTables_top,
  .dataTables_bottom {
    padding: 6px 4px;
    gap: 4px;
  }

  .dataTables_wrapper .dataTables_paginate .paginate_button {
    padding: 3px 5px !important;
    margin: 1px !important;
    font-size: 0.65rem !important;
    min-width: 20px;
  }

  .dataTables_wrapper .dataTables_info {
    font-size: 0.7rem;
  }

  .filter-select {
    min-width: 60px;
    font-size: 0.8rem;
    padding: 4px 6px;
  }

  #dtSearchContainer input {
    font-size: 0.8rem;
    padding: 6px 8px;
  }
}
</style>
</head>
<body>
<div class="container-fluid">

  <!-- Topbar with Export Button -->
  <div class="mb-3 topbar">
    <div class="top-actions">
      <a href="logout.php" class="btn-icon" title="Logout" aria-label="Logout">
         <svg 
           viewBox="0 0 24 24"  
           stroke="currentColor" 
           stroke-width="1.6" 
           stroke-linecap="round" 
           stroke-linejoin="round"
		   aria-hidden="true"
		   fill="none">
		   <path d="M18.36 6.64a9 9 0 1 1-12.73 0"></path>
           <line x1="12" y1="2" x2="12" y2="12"></line>
         </svg>
      </a>

      <a href="dokumen.php" class="btn-icon" title="Dokumen" aria-label="Dokumen">
        <svg 
          viewBox="0 0 24 24" 
          stroke="currentColor" 
          stroke-width="1.6" 
          stroke-linecap="round" 
          stroke-linejoin="round" 
          aria-hidden="true">
          <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
          <polyline points="14 2 14 8 20 8"></polyline>
        </svg>
      </a>

      <button id="exportCsvBtn" class="btn-icon" title="Export CSV" aria-label="Export CSV">
        <svg 
          viewBox="0 0 24 24" 
          stroke="currentColor" 
          stroke-width="1.6" 
          stroke-linecap="round" 
          stroke-linejoin="round" 
          aria-hidden="true"
          fill="none">
          <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
          <polyline points="7 10 12 15 17 10"></polyline>
          <line x1="12" y1="15" x2="12" y2="3"></line>
        </svg>
      </button>
    </div>

    <div class="search-wrap">
      <div id="dtSearchContainer"></div>
    </div>
  </div>

  <!-- Data Table Card -->
  <div class="card p-3 mb-3">
    <div class="table-responsive">
      <table id="usersTable" class="table table-hover table-sm">
        <thead class="thead-light">
          <tr>
            <th class="col-center" style="width:40px">No.</th>
            <th>Nama Pegawai</th>
            <th>NIK</th>
            <th>NIP</th>
            <th>Angkatan</th>
            <th style="width:80px" class="sortable">Status</th>
            <th style="width:100px">Aksi</th>
          </tr>
        </thead>
        <tbody>
        </tbody>
      </table>
    </div>
  </div>
</div>

<!-- Modal konfirmasi Reset -->
<div class="modal fade" id="confirmResetModal" tabindex="-1" role="dialog" aria-labelledby="confirmResetModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-sm modal-dialog-centered" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="confirmResetModalLabel">Konfirmasi Reset</h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Tutup">
          <span aria-hidden="true">&times;</span>
        </button>
      </div>
      <div class="modal-body">
        <div>Reset download untuk:</div>
        <div class="person-name" id="modalPersonName"></div>
      </div>
      <div class="modal-footer">
        <button type="button" id="confirmCancelBtn" class="btn btn-secondary btn-sm" data-dismiss="modal">Batal</button>
        <button type="button" id="confirmResetBtn" class="btn btn-confirm btn-sm">Konfirmasi</button>
      </div>
    </div>
  </div>
</div>

<!-- Modal Export CSV -->
<div class="modal fade" id="exportModal" tabindex="-1" role="dialog" aria-labelledby="exportModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered" role="document">
    <div class="modal-content">
      <div class="modal-body">
        <p>Pilih opsi :</p>
        <div style="display: flex; flex-direction: column; gap: 12px;">
          <button class="btn btn-outline-primary btn-sm btn-block text-left" id="exportAllBtn" style="padding: 20px; text-align: left;">
            <strong>Export Semua Data</strong>
            <br><small style="color:#4b4b4b;">Ekspor seluruh data user tanpa filter</small>
          </button>
          <button class="btn btn-outline-success btn-sm btn-block text-left" id="exportFilteredBtn" style="padding: 20px; text-align: left;">
            <strong>Export Dengan Filter</strong>
            <br><small style="color:#4b4b4b;" id="filterInfo">Ekspor data sesuai filter yang aktif</small>
          </button>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- Scripts -->
<script src="https://code.jquery.com/jquery-3.5.1.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap4.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/popper.js@1.16.1/dist/umd/popper.min.js"></script>
<script src="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/js/bootstrap.min.js"></script>

<script>
const CSRF_TOKEN = <?= json_encode($csrf_token) ?>;

$(document).ready(function() {
  var table = $('#usersTable').DataTable({
    lengthMenu: [[10,25,50,100], [10,25,50,100]],
    pageLength: 10,
    processing: true,
    serverSide: true,
    ajax: {
      url: 'admin-data.php',
      type: 'POST',
      data: function(d) {
        d.csrf_token = CSRF_TOKEN;
        d.tahun_filter = $('#filterYear').val() || '';
        d.status_filter = $('#filterStatus').val() || '';
      }
    },
    columns: [
      { data: 'no', orderable: false, className: 'col-center' },
      { data: 'employee', orderable: false },
      { data: 'username', orderable: false },
      { data: 'password', orderable: false },
      { data: 'tahun', orderable: false, className: 'col-center' },
      { data: 'status', orderable: true, className: 'col-center' },
      { data: 'actions', orderable: false }
    ],
    columnDefs: [
      { orderable: false, targets: [0,1,2,3,4,6] },
      { orderable: true, targets: [5] },
      { className: "col-center", targets: [0,4,5] }
    ],
    order: [[5, 'asc']],
    dom: '<"dataTables_top"<"dataTables_left"l><"filter-wrapper">>rt<"dataTables_bottom"ip><"clear">',
    language: { 
      search: "",
      processing: "Loading data...",
      info: "Showing _START_ to _END_ of _TOTAL_ entries"
    },
    initComplete: function() {
      var $searchBox = $('#usersTable_filter input').detach();
      if ($searchBox.length === 0) {
        $searchBox = $('<input type="search" class="form-control form-control-sm" placeholder="Cari nama, NIK, NIP ...">');
        $searchBox.on('input', function() { 
          table.search(this.value).draw(); 
        });
      } else {
        $searchBox.on('input', function() { 
          table.search(this.value).draw(); 
        });
      }
      $('#dtSearchContainer').append($searchBox);
      $('#usersTable_filter').hide();

      var $filterWrapper = $('.filter-wrapper');
      var $filterHTML = $(`
        <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
          <select id="filterStatus" class="filter-select">
            <option value="">Semua Status</option>
            <option value="s">Sudah</option>
            <option value="b">Belum</option>
          </select>
          <select id="filterYear" class="filter-select">
            <option value="">Semua Tahun</option>
            <option value="2021">2021</option>
            <option value="2022">2022</option>
            <option value="2023">2023</option>
            <option value="2024">2024</option>
            <option value="2025">2025</option>
          </select>
        </div>
      `);
      $filterWrapper.append($filterHTML);

      $('#filterStatus').on('change', function() {
        table.draw();
      });

      $('#filterYear').on('change', function() {
        table.draw();
      });

      // Add sort indicators
      $('#usersTable thead th.sortable').on('click', function() {
        var $th = $(this);
        $('#usersTable thead th').removeClass('sorting sorting_asc sorting_desc');
        if (table.order()[0][1] === 'asc') {
          $th.addClass('sorting_asc');
        } else {
          $th.addClass('sorting_desc');
        }
      });

      table.on('order.dt', function() {
        var order = table.order();
        $('#usersTable thead th').removeClass('sorting sorting_asc sorting_desc');
        if (order.length > 0) {
          var sortCol = order[0][0];
          var sortDir = order[0][1];
          var $th = $('#usersTable thead th').eq(sortCol);
          if (sortDir === 'asc') {
            $th.addClass('sorting_asc');
          } else {
            $th.addClass('sorting_desc');
          }
        }
      });
    }
  });

  var currentReset = { id: null, btnElem: null };

  $('#usersTable').on('click', '.btn-reset', function(e) {
    e.preventDefault();
    var btn = $(this);
    if (btn.prop('disabled')) return;
    currentReset.id = btn.data('id');
    currentReset.btnElem = btn;
    var personName = btn.data('name') || btn.data('username') || '';
    $('#modalPersonName').text(personName);
    $('#confirmResetBtn').prop('disabled', false).text('Konfirmasi');
    $('#confirmResetModal').modal('show');
  });

  $('#confirmResetBtn').on('click', function() {
    var btn = $(this);
    if (!currentReset.id) return;
    btn.prop('disabled', true).text('Resetting...');
    $.ajax({
      url: 'reset.php',
      method: 'POST',
      dataType: 'json',
      data: { action: 'reset_single', id: currentReset.id, csrf_token: CSRF_TOKEN }
    }).done(function(res) {
      if (res && res.success) {
        $('#confirmResetModal').modal('hide');
        showToast('Reset berhasil!', 'success');
        table.draw();
      } else {
        showToast(res && res.message ? res.message : 'Gagal reset download.', 'error');
      }
    }).fail(function(xhr,status,err){
      showToast('Request error: ' + err, 'error');
    }).always(function(){
      btn.prop('disabled', false).text('Konfirmasi');
      currentReset.id = null;
      currentReset.btnElem = null;
    });
  });

  // ===== EXPORT CSV FUNCTIONALITY =====
  const ExportCSV = {
    generateUrl: function(filterType) {
      const tahunFilter = document.getElementById('filterYear') ? document.getElementById('filterYear').value : '';
      const statusFilter = document.getElementById('filterStatus') ? document.getElementById('filterStatus').value : '';
      
      let url = 'export.php?csrf=' + encodeURIComponent(CSRF_TOKEN);
      
      if (filterType === 'filtered') {
        if (tahunFilter) url += '&tahun=' + encodeURIComponent(tahunFilter);
        if (statusFilter) url += '&status=' + encodeURIComponent(statusFilter);
      }
      
      return url;
    },
    
    download: function(url) {
      const link = document.createElement('a');
      link.href = url;
      link.style.display = 'none';
      document.body.appendChild(link);
      link.click();
      document.body.removeChild(link);
      showToast('File CSV berhasil diunduh!', 'success');
    }
  };

  // Export CSV button click handler
  document.getElementById('exportCsvBtn').addEventListener('click', function() {
    const tahunFilter = document.getElementById('filterYear') ? document.getElementById('filterYear').value : '';
    const statusFilter = document.getElementById('filterStatus') ? document.getElementById('filterStatus').value : '';
    const hasFilter = tahunFilter || statusFilter;
    
    // Update filter info
    let filterInfoText = 'Ekspor data sesuai filter yang aktif';
    if (hasFilter) {
      filterInfoText = 'Filter aktif: ';
      if (tahunFilter) filterInfoText += 'Tahun ' + tahunFilter;
      if (statusFilter) {
        if (tahunFilter) filterInfoText += ' + ';
        filterInfoText += 'Status ' + (statusFilter === 's' ? 'Sudah' : 'Belum');
      }
    } else {
      filterInfoText += ' (tidak ada filter aktif)';
    }
    
    document.getElementById('filterInfo').textContent = filterInfoText;
    document.getElementById('exportFilteredBtn').disabled = !hasFilter;
    
    $('#exportModal').modal('show');
  });

  document.getElementById('exportAllBtn').addEventListener('click', function() {
    ExportCSV.download(ExportCSV.generateUrl('all'));
    $('#exportModal').modal('hide');
  });

  document.getElementById('exportFilteredBtn').addEventListener('click', function() {
    if (!this.disabled) {
      ExportCSV.download(ExportCSV.generateUrl('filtered'));
      $('#exportModal').modal('hide');
    }
  });

  // Toast notification function
  function showToast(message, type = 'success') {
    const toast = document.createElement('div');
    toast.className = 'export-toast ' + (type === 'error' ? 'error' : '');
    toast.textContent = message;
    document.body.appendChild(toast);
    
    setTimeout(() => {
      toast.style.opacity = '0';
      toast.style.transform = 'translateX(400px)';
      setTimeout(() => toast.remove(), 300);
    }, 3000);
  }
});
</script>
</body>
</html>