<?php
session_start();

// ===== STRICT SECURITY =====
if (empty($_SESSION['user_id'])) {
    header('Location: index.php');
    exit;
}

$isAdmin = (!empty($_SESSION['is_admin']) || 
           (!empty($_SESSION['username']) && strtolower($_SESSION['username']) === 'admin'));

if (!$isAdmin) {
    http_response_code(403);
    echo "Access denied.";
    exit;
}

// Prevent session fixation
if (!isset($_SESSION['_session_init_time'])) {
    $_SESSION['_session_init_time'] = time();
    session_regenerate_id(true);
}

// Session timeout (30 menit)
$SESSION_TIMEOUT = 1800;
if (time() - $_SESSION['_session_init_time'] > $SESSION_TIMEOUT) {
    session_destroy();
    header('Location: index.php?expired=1');
    exit;
}

const VERIF_TTL = 1800;
const VERIFICATION_THRESHOLD = 5;
const VERIFICATION_BLOCK_SECONDS = 900;
const DISPLAY_TIMEZONE = 'Asia/Jakarta';

// ===== ACCESS CODE LOADING =====
$ACCESS_CODE = getenv('DOC_ACCESS_CODE');
if (!$ACCESS_CODE) {
    $access_file_candidates = [
        __DIR__ . '/../.doc_access',
        __DIR__ . '/.doc_access',
    ];
    foreach ($access_file_candidates as $af) {
        if (is_readable($af)) {
            $content = @file_get_contents($af);
            if ($content) {
                $ACCESS_CODE = trim($content);
                break;
            }
        }
    }
}

if (!is_string($ACCESS_CODE) || strlen($ACCESS_CODE) === 0) {
    $ACCESS_CODE = null;
}

// ===== VERIFICATION TRACKING =====
if (!isset($_SESSION['doc_verify_attempts']) || !is_array($_SESSION['doc_verify_attempts'])) {
    $_SESSION['doc_verify_attempts'] = [
        'count' => 0,
        'last' => 0,
        'blocked_until' => 0
    ];
}

// Determine verification state
$doc_verified = false;
$ua_hash = hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? '');

if (!empty($_SESSION['doc_verified_at']) && is_numeric($_SESSION['doc_verified_at']) &&
    !empty($_SESSION['doc_verified_ua']) && $_SESSION['doc_verified_ua'] === $ua_hash) {
    
    $elapsed = time() - intval($_SESSION['doc_verified_at']);
    if ($elapsed <= VERIF_TTL) {
        $doc_verified = true;
    } else {
        unset($_SESSION['doc_verified_at'], $_SESSION['doc_verified_ua']);
        $doc_verified = false;
    }
}

// ===== CSRF TOKEN =====
if (empty($_SESSION['csrf_token'])) {
    try {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    } catch (Exception $e) {
        $_SESSION['csrf_token'] = bin2hex(openssl_random_pseudo_bytes(32));
    }
}
$csrf_token = $_SESSION['csrf_token'];

// ===== REQUEST HANDLING =====
function respond_json($success, $data = []) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-cache, no-store, must-revalidate');
    echo json_encode(array_merge(['success' => $success], $data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// ===== UTILITIES =====
function format_local_time($timestamp, $tzIdentifier = 'Asia/Jakarta') {
    try {
        $dt = new DateTime('@' . intval($timestamp));
        $tz = new DateTimeZone($tzIdentifier);
        $dt->setTimezone($tz);
        return $dt->format('d M, Y, H.i');
    } catch (Throwable $e) {
        return date('d M, Y, H.i', intval($timestamp));
    }
}

function fmt_bytes($b) {
    $b = intval($b);
    if ($b >= 1073741824) return number_format($b / 1073741824, 2) . ' GB';
    if ($b >= 1048576) return number_format($b / 1048576, 2) . ' MB';
    if ($b >= 1024) return number_format($b / 1024, 2) . ' KB';
    return $b . ' B';
}

// ===== POST REQUEST HANDLERS =====
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Get raw body for JSON requests
    $input = file_get_contents('php://input');
    
    // Try to parse as JSON, fallback to $_POST
    $data = json_decode($input, true);
    if (!is_array($data)) {
        $data = $_POST;
    }
    
    $action = $data['action'] ?? '';
    $csrf = $data['_csrf'] ?? '';
    
    // Verify CSRF
    if (empty($csrf) || !hash_equals($csrf, $csrf_token)) {
        respond_json(false, ['error' => 'Invalid CSRF token']);
    }
    
    // ===== VERIFY_DOC ACTION =====
    if ($action === 'verify_doc') {
        $attempts = &$_SESSION['doc_verify_attempts'];
        
        // Check if blocked
        if (!empty($attempts['blocked_until']) && time() < intval($attempts['blocked_until'])) {
            $wait = intval($attempts['blocked_until']) - time();
            respond_json(false, [
                'error' => "Terlalu banyak percobaan. Coba lagi dalam {$wait} detik.",
                'blocked_until' => $attempts['blocked_until']
            ]);
        }
        
        // Check if code available
        if ($ACCESS_CODE === null) {
            respond_json(false, ['error' => 'Verifikasi tidak tersedia']);
        }
        
        $code = (string)($data['code'] ?? '');
        $verified = false;
        
        // Verify code
        if (strlen($ACCESS_CODE) > 0 && $ACCESS_CODE[0] === '$') {
            $verified = @password_verify($code, $ACCESS_CODE);
        } else {
            $verified = hash_equals($ACCESS_CODE, $code);
        }
        
        if ($verified) {
            $_SESSION['doc_verified_at'] = time();
            $_SESSION['doc_verified_ua'] = $ua_hash;
            $_SESSION['doc_verify_attempts'] = ['count' => 0, 'last' => 0, 'blocked_until' => 0];
            session_write_close();
            
            respond_json(true, ['message' => 'Verifikasi berhasil', 'ttl' => VERIF_TTL]);
        } else {
            $attempts['count'] = intval($attempts['count'] ?? 0) + 1;
            $attempts['last'] = time();
            
            if ($attempts['count'] >= VERIFICATION_THRESHOLD) {
                $attempts['blocked_until'] = time() + VERIFICATION_BLOCK_SECONDS;
                $attempts['count'] = 0;
                respond_json(false, [
                    'error' => 'Terlalu banyak percobaan. Diblokir sementara.',
                    'blocked_until' => $attempts['blocked_until']
                ]);
            }
            
            respond_json(false, ['error' => 'Kode salah']);
        }
    }
    
    // ===== LOCK_DOC ACTION =====
    if ($action === 'lock_doc') {
        unset($_SESSION['doc_verified_at'], $_SESSION['doc_verified_ua']);
        respond_json(true, ['message' => 'Akses telah dikunci']);
    }
    
    // ===== GET_FILES ACTION =====
    if ($action === 'get_files') {
        if (!$doc_verified) {
            respond_json(false, ['error' => 'Verification required']);
        }
        
        $page = intval($data['page'] ?? 1);
        $per_page = intval($data['per_page'] ?? 10);
        $search = trim($data['search'] ?? '');
        $sort_by = $data['sort_by'] ?? 'name';
        $sort_order = $data['sort_order'] ?? 'asc';
        
        if ($page < 1) $page = 1;
        if ($per_page < 1 || $per_page > 100) $per_page = 10;
        if (!in_array($sort_by, ['name', 'mtime'])) $sort_by = 'name';
        if (!in_array($sort_order, ['asc', 'desc'])) $sort_order = 'asc';
        
        $docs_dir = realpath(__DIR__ . '/assets/dokumen');
        $files = [];
        
        if ($docs_dir && is_dir($docs_dir) && is_readable($docs_dir)) {
            $all_files = @scandir($docs_dir);
            if (is_array($all_files)) {
                foreach ($all_files as $f) {
                    if ($f === '.' || $f === '..') continue;
                    $full_path = $docs_dir . DIRECTORY_SEPARATOR . $f;
                    if (!is_file($full_path)) continue;
                    if (!preg_match('/\.pdf$/i', $f)) continue;
                    
                    if ($search && stripos($f, $search) === false) continue;
                    
                    $files[] = [
                        'name' => $f,
                        'size' => @filesize($full_path),
                        'mtime' => @filemtime($full_path),
                        'mtime_local' => format_local_time(@filemtime($full_path), DISPLAY_TIMEZONE),
                    ];
                }
            }
        }
        
        // Sorting
        usort($files, function($a, $b) use ($sort_by, $sort_order) {
            $cmp = 0;
            if ($sort_by === 'mtime') {
                $cmp = intval($a['mtime']) - intval($b['mtime']);
            } else {
                $cmp = strcasecmp($a['name'], $b['name']);
            }
            return $sort_order === 'desc' ? -$cmp : $cmp;
        });
        
        $total = count($files);
        $start = ($page - 1) * $per_page;
        $paginated = array_slice($files, $start, $per_page);
        
        respond_json(true, [
            'files' => $paginated,
            'total' => $total,
            'page' => $page,
            'per_page' => $per_page,
            'pages' => $total > 0 ? ceil($total / $per_page) : 1,
            'sort_by' => $sort_by,
            'sort_order' => $sort_order
        ]);
    }
    
    // ===== DELETE_FILE ACTION =====
    if ($action === 'delete_file') {
        if (!$doc_verified) {
            respond_json(false, ['error' => 'Verification required']);
        }
        
        $filename = basename($data['filename'] ?? '');
        if (empty($filename)) {
            respond_json(false, ['error' => 'Filename required']);
        }
        
        $docs_dir = realpath(__DIR__ . '/assets/dokumen');
        $file_path = $docs_dir . DIRECTORY_SEPARATOR . $filename;
        
        // Security checks
        if (!$docs_dir || !realpath($file_path) || strpos(realpath($file_path), $docs_dir) !== 0) {
            respond_json(false, ['error' => 'Invalid file path']);
        }
        
        if (!is_file($file_path) || !preg_match('/\.pdf$/i', $filename)) {
            respond_json(false, ['error' => 'File not found']);
        }
        
        if (@unlink($file_path)) {
            respond_json(true, ['message' => 'File deleted']);
        } else {
            respond_json(false, ['error' => 'Failed to delete file']);
        }
    }
}

// Count total files for verified users
$total_files = 0;
if ($doc_verified) {
    $docs_dir = realpath(__DIR__ . '/assets/dokumen');
    if ($docs_dir && is_dir($docs_dir) && is_readable($docs_dir)) {
        $all_files = @scandir($docs_dir);
        if (is_array($all_files)) {
            foreach ($all_files as $f) {
                if ($f !== '.' && $f !== '..' && preg_match('/\.pdf$/i', $f)) {
                    $total_files++;
                }
            }
        }
    }
}

$docs_dir = realpath(__DIR__ . '/assets/dokumen');
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Admin E-SK</title>
    <link rel="icon" type="image/x-icon" href="/img/favicon.ico">
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <style>
* {
  font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
}
body {
  background: #f3f6f8;
  font-size: 13px;
}
.container {
  max-width: 1200px;
  margin-top: 20px;
  margin-bottom: 40px;
}
.card {
  border-radius: 8px;
  box-shadow: 0 2px 8px rgba(0,0,0,0.1);
  border: none;
}
.table {
  font-size: 14px;
  margin-bottom: 0;
}
.table thead th {
  font-size: 12px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.4px;
  padding: 10px 8px;
  border-bottom: 2px solid #e5e7eb;
  background: #f9fafb;
  color: #374151;
  user-select: none;
}
.table thead th.sortable {
  cursor: pointer;
  transition: background 0.2s;
}
.table thead th.sortable:hover {
  background: #f0f1f3;
}
.table tbody td {
  font-size: 14px;
  padding: 10px 8px;
  vertical-align: middle;
  border-top: 1px solid #f0f0f0;
}
.table tbody tr:hover {
  background: #f9fafb;
}
.sort-indicator {
  margin-left: 6px;
  font-size: 11px;
  color: #999;
  opacity: 0.5;
}
.sort-indicator.active {
  color: #0b9444;
  opacity: 1;
  font-weight: bold;
}
.filename {
  max-width: 220px;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  font-family: "Courier New", monospace;
  font-size: 13px;
  color: #1f2937;
}
.controls {
  display: flex;
  gap: 8px;
  align-items: center;
  flex-wrap: wrap;
}
.upload-area {
  border: 2px dashed #d7eedd;
  border-radius: 8px;
  padding: 20px;
  background: #fbfefb;
  margin-bottom: 12px;
  display: flex;
  gap: 16px;
  align-items: flex-start;
  min-height: 140px;
}
.upload-area.dragover {
  background: #eefef6;
  border-color: #9ee6b7;
}
.upload-drop {
  flex: 1;
  display: flex;
  flex-direction: column;
  justify-content: center;
  align-items: center;
  color: #0b9444;
  text-align: center;
}
.upload-drop > div:first-child {
  font-size: 15px;
  font-weight: 600;
  margin-bottom: 6px;
}
.upload-controls {
  width: 300px;
  flex: 0 0 300px;
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 6px;
}
#chosenList {
  min-height: 35px;
  max-height: 180px;
  overflow: auto;
  padding: 6px;
  width: 100%;
  font-size: 11px;
  color: #333;
  background: white;
  border: 1px solid #e0e0e0;
  border-radius: 4px;
}
.chosen-file {
  font-family: "Courier New", monospace;
  font-size: 10px;
  margin-bottom: 3px;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.btn-sm-xs {
  padding: 0.25rem 0.6rem;
  font-size: 0.8rem;
  height: 30px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 60px;
}
.btn-delete {
  background: transparent;
  color: #dc3545;
  border: 1px solid #dc3545;
  transition: all 0.2s;
  cursor: pointer;
}
.btn-delete:hover {
  background: #dc3545;
  color: white;
}
.btn-outline-primary {
  color: #0066cc;
  border-color: #0066cc;
  cursor: pointer;
}
.btn-outline-primary:hover {
  background: #0066cc;
  color: white;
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
#toastContainer {
  position: fixed;
  top: 20px;
  right: 20px;
  z-index: 1090;
  width: 100%;
  max-width: 360px;
}
.toast-item {
  padding: 12px 14px;
  border-radius: 6px;
  box-shadow: 0 2px 8px rgba(0,0,0,0.1);
  font-size: 12px;
  display: flex;
  align-items: center;
  gap: 10px;
  animation: slideIn 0.3s ease-out;
  margin-bottom: 8px;
}
.toast-item.toast-success {
  background: #10b981;
  color: white;
  border-left: 4px solid #059669;
}
.toast-item.toast-danger {
  background: #ef4444;
  color: white;
  border-left: 4px solid #dc2626;
}
.toast-item.toast-warning {
  background: #f59e0b;
  color: white;
  border-left: 4px solid #d97706;
}
.toast-item.toast-info {
  background: #3b82f6;
  color: white;
  border-left: 4px solid #1d4ed8;
}
.toast-close {
  margin-left: auto;
  cursor: pointer;
  font-weight: bold;
  opacity: 0.7;
}
.toast-close:hover {
  opacity: 1;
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
.progress {
  background-color: #e9ecef;
  border-radius: 4px;
  overflow: hidden;
  height: 22px;
}
.progress-bar {
  background: linear-gradient(90deg, #10b981, #059669);
  transition: width 0.4s ease;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 10px;
  font-weight: 600;
  color: white;
  text-shadow: 0 1px 2px rgba(0,0,0,0.2);
  min-width: 30px;
}
.pagination-controls {
  margin-top: 0;
  padding: 10px 14px;
  border-top: 1px solid #e5e7eb;
  display: flex;
  gap: 12px;
  align-items: center;
  justify-content: center;
  flex-wrap: wrap;
  background: #fafbfc;
  font-size: 12px;
}
.pagination-info {
  font-size: 12px;
  color: #666;
  text-align: center;
}
.pagination-info .total {
  color: #999;
  font-size: 11px;
}
.loading-spinner {
  display: inline-block;
  width: 18px;
  height: 18px;
  border: 2px solid #f3f3f3;
  border-top: 2px solid #0b9444;
  border-radius: 50%;
  animation: spin 1s linear infinite;
}
@keyframes spin {
  0% { transform: rotate(0deg); }
  100% { transform: rotate(360deg); }
}
.empty-state {
  text-align: center;
  padding: 40px;
  color: #6b7280;
}
.empty-state-icon {
  font-size: 44px;
  margin-bottom: 10px;
}
.btn-pagination {
  padding: 5px 12px;
  font-size: 12px;
  font-weight: 600;
}
.btn-pagination:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}
    </style>
</head>
<body>

<div id="toastContainer" role="region" aria-live="polite"></div>

<div class="container">
  <div class="d-flex justify-content-between align-items-center mb-3">
    <div class="controls">
      <a href="admin.php" class="btn btn-outline-secondary btn-sm">Kembali</a>
      <button id="deleteSelectedBtn" class="btn btn-danger btn-sm" disabled>Hapus</button>
      <button id="toggleUploadBtn" class="btn btn-outline-success btn-sm" <?php echo $doc_verified ? '' : 'disabled'; ?>>Upload PDF</button>
    </div>
    <div>
      <?php if ($doc_verified): ?>
        <button id="lockDocBtn" class="btn btn-outline-warning btn-sm">Kunci</button>
      <?php else: ?>
        <button id="openVerifyBtn" class="btn btn-outline-primary btn-sm">Verifikasi</button>
      <?php endif; ?>
    </div>
  </div>

  <div class="card p-0 mb-4">
    <div id="uploadContainer" style="display:<?php echo $doc_verified ? 'block' : 'none'; ?>; padding: 16px;">
      <div id="uploadArea" class="upload-area">
        <div class="upload-drop">
          <div>Drop files here or click to select</div>
          <input id="fileInput" type="file" accept=".pdf" multiple style="display:none">
          <button id="chooseFileBtn" class="btn btn-light btn-sm" style="margin-top: 6px; font-size: 12px;">Pilih file</button>
          <div id="uploadProgressOuter" style="display:none; width:100%; margin-top:10px;">
            <div class="progress">
              <div id="uploadProgressBar" class="progress-bar" role="progressbar" style="width:1%;">1%</div>
            </div>
          </div>
        </div>
        <div class="upload-controls">
          <div id="chosenList">Belum ada file</div>
          <div style="display:flex; gap:4px; width:100%;">
            <button id="cancelUploadBtn" class="btn btn-warning btn-sm btn-sm-xs flex-grow-1">Batal</button>
            <button id="uploadNowBtn" class="btn btn-success btn-sm btn-sm-xs flex-grow-1">Upload</button>
          </div>
        </div>
      </div>
    </div>

    <?php if (!$docs_dir || !is_dir($docs_dir)): ?>
      <div class="alert alert-warning mb-0" style="border-radius: 0; border: none; margin: 0;">Folder dokumen tidak ditemukan: <code>assets/dokumen</code></div>
    <?php else: ?>
      <div class="table-header-controls">
        <div class="table-header-left">
          <span style="font-size: 12px; color: #666;">Rows per page:</span>
          <div class="rows-per-page">
            <button class="perpage-btn active" data-perpage="10">10</button>
            <button class="perpage-btn" data-perpage="25">25</button>
            <button class="perpage-btn" data-perpage="50">50</button>
            <button class="perpage-btn" data-perpage="100">100</button>
          </div>
        </div>
        <div class="table-header-right" style="margin-left: auto;">
          <input id="searchInput" type="text" class="form-control search-box" placeholder="Cari file..." autocomplete="off">
        </div>
      </div>

      <div class="table-responsive" style="border-radius: 0;">
        <table id="dokumenTable" class="table table-sm table-hover mb-0">
          <thead class="thead-light">
            <tr>
              <th class="select-col"><input type="checkbox" id="selectAll" <?php echo $doc_verified ? '' : 'disabled'; ?>></th>
              <th class="no-col">No.</th>
              <th>Nama File</th>
              <th style="width: 90px; text-align: center;">Ukuran</th>
              <th class="sortable" style="width: 160px; text-align: center;" data-sort="mtime">
                Waktu
                <span class="sort-indicator" data-indicator="mtime">▼</span>
              </th>
              <th style="width: 140px; text-align: center;">Actions</th>
            </tr>
          </thead>
          <tbody id="fileTableBody">
            <?php if ($doc_verified): ?>
              <tr id="loadingRow">
                <td colspan="6" style="text-align:center; padding:40px;">
                  <div class="loading-spinner"></div>
                  <div style="margin-top:10px; color:#6b7280; font-size:12px;">Memuat file...</div>
                </td>
              </tr>
            <?php else: ?>
              <tr>
                <td colspan="6" style="text-align:center; padding:40px; color:#6b7280; font-size:14px;">
                  Verifikasi terlebih dahulu untuk melihat atau mengelola file
                </td>
              </tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>

      <div id="paginationControls" class="pagination-controls" style="display:none;">
        <button id="prevPageBtn" class="btn btn-sm btn-outline-secondary btn-pagination" disabled>Prev</button>
        <div class="pagination-info">
          page <span id="currentPage">1</span> from <span id="totalPages">1</span>
          <br>
          <span class="total"><span id="totalFiles">0</span> total file </span>
        </div>
        <button id="nextPageBtn" class="btn btn-sm btn-outline-secondary btn-pagination">Next</button>
      </div>
    <?php endif; ?>
  </div>
</div>

<!-- VERIFICATION MODAL -->
<div class="modal fade" id="verifyModal" tabindex="-1" role="dialog" aria-labelledby="verifyModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered" role="document">
    <div class="modal-content">
      <div class="modal-header border-0 pb-0">
        <h6 class="modal-title" id="verifyModalLabel">Verifikasi Akses Dokumen</h6>
      </div>
      <div class="modal-body">
        <div class="form-group">
          <input type="password" id="verifyCode" class="form-control" placeholder="Masukkan kode akses anda" autocomplete="off">
          <small id="verifyMsg" style="color:#dc3545; display:none; margin-top:8px;"></small>
        </div>
      </div>
      <div class="modal-footer border-0 pt-0">
        <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Batal</button>
        <button type="button" id="verifyBtn" class="btn btn-primary btn-sm">Verifikasi</button>
      </div>
    </div>
  </div>
</div>

<!-- CONFIRM DELETE MODAL -->
<div class="modal fade" id="confirmModal" tabindex="-1" role="dialog" aria-labelledby="confirmModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="confirmModalLabel">Konfirmasi Hapus</h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close">
          <span aria-hidden="true">&times;</span>
        </button>
      </div>
      <div class="modal-body">
        <p>Anda akan menghapus file berikut:</p>
        <ul id="confirmFilesList" style="padding-left:20px; font-size:13px; max-height:200px; overflow:auto;"></ul>
        <p style="color:#6b7280; font-size:12px; margin-top:12px;">Tindakan ini tidak dapat dibatalkan.</p>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-dismiss="modal">Batal</button>
        <button type="button" id="confirmYesBtn" class="btn btn-danger">Hapus</button>
      </div>
    </div>
  </div>
</div>

<script src="https://code.jquery.com/jquery-3.5.1.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/popper.js@1.16.1/dist/umd/popper.min.js"></script>
<script src="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/js/bootstrap.min.js"></script>

<script>
$(document).ready(function() {
    'use strict';
    
    const CONFIG = {
        CSRF_TOKEN: <?php echo json_encode($csrf_token); ?>,
        DOC_VERIFIED: <?php echo json_encode($doc_verified ? true : false); ?>,
        INITIAL_FILE_COUNT: <?php echo intval($total_files); ?>
    };

    // Toast notification
    const Toast = {
        show: function(msg, type, timeout) {
            type = type || 'info';
            timeout = timeout !== undefined ? timeout : 3000;
            
            const $toast = $('<div/>').addClass('toast-item toast-' + type).html(
                '<span>' + msg + '</span><span class="toast-close">×</span>'
            );
            
            $('#toastContainer').append($toast);
            
            $toast.find('.toast-close').on('click', function() {
                $toast.fadeOut(300, function() { $(this).remove(); });
            });
            
            if (timeout > 0) {
                setTimeout(function() {
                    $toast.fadeOut(300, function() { $(this).remove(); });
                }, timeout);
            }
        }
    };

    // File manager
    const FileManager = {
        page: 1,
        perpage: 10,
        search: '',
        sort_by: 'name',
        sort_order: 'asc',
        totalPages: 1,
        totalFiles: CONFIG.INITIAL_FILE_COUNT,
        isLoading: false,

        loadFiles: function() {
            if (!CONFIG.DOC_VERIFIED || this.isLoading) return;
            
            this.isLoading = true;
            const self = this;
            
            $.ajax({
                url: location.pathname,
                type: 'POST',
                dataType: 'json',
                contentType: 'application/json',
                data: JSON.stringify({
                    action: 'get_files',
                    page: this.page,
                    per_page: this.perpage,
                    search: this.search,
                    sort_by: this.sort_by,
                    sort_order: this.sort_order,
                    _csrf: CONFIG.CSRF_TOKEN
                }),
                success: function(data) {
                    if (data.success) {
                        self.totalFiles = data.total;
                        self.totalPages = data.pages;
                        self.sort_by = data.sort_by;
                        self.sort_order = data.sort_order;
                        self.renderTable(data.files);
                        self.updatePagination();
                        self.updateSortIndicators();
                    } else {
                        $('#fileTableBody').html('<tr><td colspan="6" style="color:#dc3545;text-align:center;padding:30px;">Gagal: ' + (data.error || '') + '</td></tr>');
                    }
                    self.isLoading = false;
                },
                error: function(xhr, status, error) {
                    $('#fileTableBody').html('<tr><td colspan="6" style="color:#dc3545;text-align:center;padding:30px;">Error: ' + error + '</td></tr>');
                    self.isLoading = false;
                }
            });
        },

        renderTable: function(files) {
            const $body = $('#fileTableBody');
            
            if (!files || files.length === 0) {
                $body.html('<tr><td colspan="6"><div class="empty-state"><div class="empty-state-icon">📁</div><div>Neangan naon atuh mang !!!</div></div></td></tr>');
                return;
            }

            let html = '';
            const self = this;
            
            files.forEach(function(f, idx) {
                const num = (self.page - 1) * self.perpage + idx + 1;
                const name = f.name;
                const encoded = encodeURIComponent(name);
                const escaped = $('<div/>').text(name).html();
                
                html += '<tr data-fname="' + escaped + '">' +
                    '<td class="select-col"><input type="checkbox" class="row-check" value="' + escaped + '"></td>' +
                    '<td class="no-col">' + num + '</td>' +
                    '<td><span class="filename" title="' + escaped + '">' + escaped + '</span></td>' +
                    '<td style="text-align:center;">' + (f.size ? self.formatBytes(f.size) : 'N/A') + '</td>' +
                    '<td style="text-align:center;">' + f.mtime_local + '</td>' +
                    '<td style="text-align:center;"><a href="view_dokumen.php?f=' + encoded + '" target="_blank" class="btn btn-sm btn-outline-primary btn-sm-xs">Lihat</a> <button type="button" class="btn btn-sm btn-delete btn-sm-xs btn-delete-single" data-fname="' + escaped + '">Hapus</button></td>' +
                    '</tr>';
            });
            
            $body.html(html);
        },

        updatePagination: function() {
            $('#currentPage').text(this.page);
            $('#totalPages').text(this.totalPages);
            $('#totalFiles').text(this.totalFiles);
            $('#prevPageBtn').prop('disabled', this.page === 1);
            $('#nextPageBtn').prop('disabled', this.page >= this.totalPages);
            $('#paginationControls').toggle(this.totalFiles > 0);
        },

        updateSortIndicators: function() {
            $('.sort-indicator').removeClass('active').text('▼');
            const $active = $('.sort-indicator[data-indicator="' + this.sort_by + '"]');
            $active.addClass('active').text(this.sort_order === 'asc' ? '▲' : '▼');
        },

        formatBytes: function(b) {
            b = parseInt(b);
            if (b >= 1073741824) return (b / 1073741824).toFixed(2) + ' GB';
            if (b >= 1048576) return (b / 1048576).toFixed(2) + ' MB';
            if (b >= 1024) return (b / 1024).toFixed(2) + ' KB';
            return b + ' B';
        },

        deleteFile: function(filename) {
            const self = this;
            
            $.ajax({
                url: location.pathname,
                type: 'POST',
                dataType: 'json',
                contentType: 'application/json',
                data: JSON.stringify({
                    action: 'delete_file',
                    filename: filename,
                    _csrf: CONFIG.CSRF_TOKEN
                }),
                success: function(data) {
                    if (data.success) {
                        Toast.show('File dihapus', 'success');
                        self.loadFiles();
                    } else {
                        Toast.show(data.error || 'Gagal menghapus file', 'danger');
                    }
                },
                error: function() {
                    Toast.show('Error menghapus file', 'danger');
                }
            });
        },

        deleteFiles: function(filenames) {
            const self = this;
            let deleted = 0;
            let failed = 0;
            
            if (filenames.length === 0) return;
            
            const processDelete = function(idx) {
                if (idx >= filenames.length) {
                    Toast.show((deleted > 0 ? deleted + ' file dihapus' : '') + (failed > 0 ? (deleted > 0 ? ', ' : '') + failed + ' gagal' : ''), deleted > 0 ? 'success' : 'danger');
                    self.loadFiles();
                    return;
                }
                
                $.ajax({
                    url: location.pathname,
                    type: 'POST',
                    dataType: 'json',
                    contentType: 'application/json',
                    data: JSON.stringify({
                        action: 'delete_file',
                        filename: filenames[idx],
                        _csrf: CONFIG.CSRF_TOKEN
                    }),
                    success: function(data) {
                        if (data.success) deleted++;
                        else failed++;
                        setTimeout(function() { processDelete(idx + 1); }, 100);
                    },
                    error: function() {
                        failed++;
                        setTimeout(function() { processDelete(idx + 1); }, 100);
                    }
                });
            };
            
            processDelete(0);
        }
    };

    // Initialize
    if (CONFIG.DOC_VERIFIED) {
        FileManager.loadFiles();
    }

    // Events - Rows per page
    $(document).on('click', '.perpage-btn', function() {
        FileManager.perpage = parseInt($(this).data('perpage'));
        FileManager.page = 1;
        $('.perpage-btn').removeClass('active');
        $(this).addClass('active');
        FileManager.loadFiles();
    });

    // Pagination
    $('#prevPageBtn').on('click', function() {
        if (FileManager.page > 1) {
            FileManager.page--;
            FileManager.loadFiles();
        }
    });

    $('#nextPageBtn').on('click', function() {
        if (FileManager.page < FileManager.totalPages) {
            FileManager.page++;
            FileManager.loadFiles();
        }
    });

    // Sorting
    $(document).on('click', '.table thead th.sortable', function() {
        const sortBy = $(this).data('sort');
        if (FileManager.sort_by === sortBy) {
            FileManager.sort_order = FileManager.sort_order === 'asc' ? 'desc' : 'asc';
        } else {
            FileManager.sort_by = sortBy;
            FileManager.sort_order = 'asc';
        }
        FileManager.page = 1;
        FileManager.loadFiles();
    });

    // Search
    let searchTimeout;
    $('#searchInput').on('keyup', function() {
        clearTimeout(searchTimeout);
        FileManager.search = $(this).val().trim();
        FileManager.page = 1;
        searchTimeout = setTimeout(function() {
            FileManager.loadFiles();
        }, 500);
    });

    // Checkboxes - Single row
    $(document).on('change', '.row-check', function() {
        const count = $('.row-check:checked').length;
        $('#deleteSelectedBtn').prop('disabled', count === 0).text(count > 0 ? 'Hapus (' + count + ')' : 'Hapus');
    });

    // Checkboxes - Select all
    $(document).on('change', '#selectAll', function() {
        $('.row-check').prop('checked', this.checked).trigger('change');
    });

    // Delete single file
    $(document).on('click', '.btn-delete-single', function(e) {
        e.preventDefault();
        const fname = $(this).data('fname');
        
        const $list = $('#confirmFilesList').empty();
        $list.append('<li>' + $('<div/>').text(fname).html() + '</li>');
        
        $('#confirmModal').modal('show');
        
        $('#confirmYesBtn').off('click').on('click', function() {
            $('#confirmModal').modal('hide');
            FileManager.deleteFile(fname);
        });
    });

    // Delete selected files
    $('#deleteSelectedBtn').on('click', function() {
        const selected = $('.row-check:checked').map(function() {
            return $(this).val();
        }).get();
        
        if (selected.length === 0) {
            Toast.show('Pilih file terlebih dahulu', 'warning');
            return;
        }
        
        const $list = $('#confirmFilesList').empty();
        selected.forEach(function(f) {
            $list.append('<li>' + $('<div/>').text(f).html() + '</li>');
        });
        
        $('#confirmModal').modal('show');
        
        $('#confirmYesBtn').off('click').on('click', function() {
            $('#confirmModal').modal('hide');
            FileManager.deleteFiles(selected);
        });
    });

    // Verification
        $('#verifyModal').on('shown.bs.modal', function () {
        $('#verifyCode').trigger('focus');
    });
 
    $('#openVerifyBtn').on('click', function() {
        $('#verifyModal').modal('show');
        $('#verifyCode').focus();
    });

    $('#verifyCode').on('keypress', function(e) {
        if (e.which === 13) {
            $('#verifyBtn').click();
        }
    });

    $('#verifyBtn').on('click', function() {
        const code = $('#verifyCode').val().trim();
        if (!code) {
            $('#verifyMsg').text('Masukkan kode').show();
            return;
        }

        $(this).prop('disabled', true);
        $('#verifyMsg').hide();

        $.ajax({
            url: location.pathname,
            type: 'POST',
            dataType: 'json',
            contentType: 'application/json',
            data: JSON.stringify({
                action: 'verify_doc',
                code: code,
                _csrf: CONFIG.CSRF_TOKEN
            }),
            success: function(data) {
                if (data.success) {
                    $('#verifyModal').modal('hide');
                    Toast.show('Verifikasi berhasil!', 'success', 2000);
                    setTimeout(function() { location.reload(); }, 800);
                } else {
                    $('#verifyMsg').text(data.error || 'Verifikasi gagal').show();
                    $('#verifyCode').val('').focus();
                    $('#verifyBtn').prop('disabled', false);
                }
            },
            error: function() {
                $('#verifyMsg').text('Kesalahan jaringan').show();
                $('#verifyBtn').prop('disabled', false);
            }
        });
    });

    // Lock
    $('#lockDocBtn').on('click', function() {
        if (!confirm('Kunci akses dokumen?')) return;
        
        $.ajax({
            url: location.pathname,
            type: 'POST',
            dataType: 'json',
            contentType: 'application/json',
            data: JSON.stringify({
                action: 'lock_doc',
                _csrf: CONFIG.CSRF_TOKEN
            }),
            success: function(data) {
                if (data.success) {
                    Toast.show('Akses dikunci', 'success', 2000);
                    setTimeout(function() { location.reload(); }, 800);
                }
            }
        });
    });

    // Upload
    $('#toggleUploadBtn').on('click', function() {
        if (!CONFIG.DOC_VERIFIED) {
            Toast.show('Verifikasi diperlukan', 'warning');
            return;
        }
        $('#uploadContainer').slideToggle();
    });

    $('#chooseFileBtn').on('click', function() {
        $('#fileInput').click();
    });

    $('#fileInput').on('change', function() {
        const files = this.files;
        const $list = $('#chosenList');
        
        if (!files.length) {
            $list.html('Belum ada file');
            return;
        }

        let total = 0;
        for (let i = 0; i < files.length; i++) total += files[i].size;
        
        let html = '<div>';
        for (let i = 0; i < Math.min(files.length, 8); i++) {
            html += '<div class="chosen-file">' + files[i].name + '</div>';
        }
        if (files.length > 8) {
            html += '<div style="color:#999;font-size:10px;margin-top:4px;">+' + (files.length - 8) + ' lainnya</div>';
        }
        html += '<div style="margin-top:6px;border-top:1px solid #e0e0e0;padding-top:4px;font-size:11px;color:#666;"><strong>' + files.length + '</strong> file • ' + (total / 1024 / 1024).toFixed(1) + 'MB</div></div>';
        $list.html(html);
    });

    const $uploadArea = $('#uploadArea');
    $uploadArea.on('dragenter dragover', function(e) {
        e.preventDefault();
        $uploadArea.addClass('dragover');
    }).on('dragleave dragend', function(e) {
        e.preventDefault();
        $uploadArea.removeClass('dragover');
    }).on('drop', function(e) {
        e.preventDefault();
        $uploadArea.removeClass('dragover');
        const dt = e.originalEvent.dataTransfer;
        $('#fileInput')[0].files = dt.files;
        $('#fileInput').trigger('change');
    });

    $('#cancelUploadBtn').on('click', function() {
        $('#fileInput').val('');
        $('#chosenList').html('Belum ada file');
        $('#uploadProgressOuter').hide();
    });

    $('#uploadNowBtn').on('click', function() {
        const files = $('#fileInput')[0].files;
        if (files.length === 0) {
            Toast.show('Pilih file terlebih dahulu', 'warning');
            return;
        }

        const fd = new FormData();
        for (let i = 0; i < files.length; i++) {
            fd.append('files[]', files[i]);
        }
        fd.append('csrf_token', CONFIG.CSRF_TOKEN);

        $('#uploadNowBtn').prop('disabled', true).text('Uploading...');
        $('#uploadProgressOuter').show();
        $('#uploadProgressBar').css('width', '5%').text('5%');

        $.ajax({
            url: 'upload_dokumen.php',
            type: 'POST',
            data: fd,
            processData: false,
            contentType: false,
            xhr: function() {
                const xhr = new XMLHttpRequest();
                xhr.upload.addEventListener('progress', function(e) {
                    if (e.lengthComputable) {
                        const percent = Math.round((e.loaded / e.total) * 95) + 5;
                        $('#uploadProgressBar').css('width', percent + '%').text(percent + '%');
                    }
                });
                return xhr;
            },
            success: function(data) {
                $('#uploadProgressBar').css('width', '100%').text('100%');
                Toast.show('Upload selesai', 'success', 2000);
                setTimeout(function() {
                    $('#fileInput').val('');
                    $('#chosenList').html('Belum ada file');
                    $('#uploadProgressOuter').hide();
                    $('#uploadNowBtn').prop('disabled', false).text('Upload');
                    $('#uploadContainer').slideUp();
                    FileManager.loadFiles();
                }, 800);
            },
            error: function() {
                Toast.show('Upload gagal', 'danger');
                $('#uploadProgressOuter').hide();
                $('#uploadNowBtn').prop('disabled', false).text('Upload');
            }
        });
    });
});
</script>
</body>
</html>