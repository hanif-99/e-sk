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
    error_log('setting_tahun.php: koneksi.php not found.');
    http_response_code(500);
    echo "Internal Server Error: database connection file not found.";
    exit;
}

if (!isset($conn) || !($conn instanceof mysqli)) {
    http_response_code(500);
    echo "Database connection not available.";
    exit;
}

// Validasi session & admin
if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    echo "Unauthorized";
    exit;
}

// Fungsi admin check
function is_admin(mysqli $conn, int $user_id): bool {
    if (!empty($_SESSION['is_admin'])) return true;
    if (!empty($_SESSION['username']) && strtolower($_SESSION['username']) === 'admin') return true;

    try {
        $hasRoles = $conn->query("SHOW TABLES LIKE 'roles'");
    } catch (Throwable $e) {
        $hasRoles = false;
    }
    if ($hasRoles && $hasRoles->num_rows > 0) {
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

$user_id = (int) $_SESSION['user_id'];

if (!is_admin($conn, $user_id)) {
    http_response_code(403);
    echo "Access denied.";
    exit;
}

// CSRF Token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(16));
}
$csrf_token = $_SESSION['csrf_token'];

// Ambil semua tahun dari users
$tahun_list = [];
try {
    $result = $conn->query("SELECT DISTINCT tahun FROM users WHERE tahun IS NOT NULL AND tahun != '' ORDER BY tahun DESC");
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $tahun_list[] = (int)$row['tahun'];
        }
        $result->free();
    }
} catch (Throwable $e) {
    error_log('setting_tahun.php: failed to fetch tahun: ' . $e->getMessage());
}

// Ambil status tahun aktif
$tahun_status = [];
try {
    $result = $conn->query("SELECT tahun, status FROM tahun_aktif");
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $tahun_status[(int)$row['tahun']] = $row['status'];
        }
        $result->free();
    }
} catch (Throwable $e) {
    error_log('setting_tahun.php: failed to fetch tahun_aktif: ' . $e->getMessage());
}

// Handle POST - Ubah status tahun atau SKP user
$flash_message = '';
$flash_type = '';
$active_tab = 'tahun'; // Default tab

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['csrf_token'])) {
    if ($_POST['csrf_token'] !== $csrf_token) {
        $flash_message = 'CSRF token tidak valid.';
        $flash_type = 'error';
    } else {
        $action = $_POST['action'] ?? '';
        
        if ($action === 'update_status') {
            $active_tab = 'tahun';
            $tahun = (int)($_POST['tahun'] ?? 0);
            $status = $_POST['status'] ?? '';

            if ($tahun <= 0 || !in_array($status, ['aktif', 'nonaktif'], true)) {
                $flash_message = 'Data tidak valid.';
                $flash_type = 'error';
            } else {
                try {
                    $stmt = $conn->prepare("INSERT INTO tahun_aktif (tahun, status) VALUES (?, ?) ON DUPLICATE KEY UPDATE status = VALUES(status)");
                    if ($stmt) {
                        $stmt->bind_param('is', $tahun, $status);
                        if ($stmt->execute()) {
                            $tahun_status[$tahun] = $status;
                            $flash_message = "Angkatan $tahun berhasil diubah menjadi $status.";
                            $flash_type = 'success';
                        } else {
                            $flash_message = 'Gagal mengubah status tahun.';
                            $flash_type = 'error';
                        }
                        $stmt->close();
                    }
                } catch (Throwable $e) {
                    error_log('setting_tahun.php: failed to update tahun_aktif: ' . $e->getMessage());
                    $flash_message = 'Terjadi kesalahan pada server.';
                    $flash_type = 'error';
                }
            }
        } elseif ($action === 'toggle_skp_single') {
            $active_tab = 'skp';
            $user_id_target = (int)($_POST['user_id'] ?? 0);
            $new_skp_required = isset($_POST['set_belum']) ? 1 : 0;

            if ($user_id_target <= 0) {
                $flash_message = 'Data user tidak valid.';
                $flash_type = 'error';
            } else {
                try {
                    if ($new_skp_required) {
                        $bulk_message = 'Anda belum menyelesaikan SKP Tahun 2025. Segera lengkapi seluruh tahapan laporan tersebut agar fitur unduh Surat Keputusan (SK) dapat diaktifkan.';
                        $stmt = $conn->prepare("UPDATE users SET skp_required = 1, skp_message = ? WHERE id = ?");
                        if ($stmt) {
                            $stmt->bind_param('si', $bulk_message, $user_id_target);
                            if ($stmt->execute()) {
                                $flash_message = "User berhasil diatur belum SKP.";
                                $flash_type = 'success';
                            }
                            $stmt->close();
                        }
                    } else {
                        $stmt = $conn->prepare("UPDATE users SET skp_required = 0, skp_message = NULL WHERE id = ?");
                        if ($stmt) {
                            $stmt->bind_param('i', $user_id_target);
                            if ($stmt->execute()) {
                                $flash_message = "User berhasil diatur sudah SKP.";
                                $flash_type = 'success';
                            }
                            $stmt->close();
                        }
                    }
                } catch (Throwable $e) {
                    error_log('setting_tahun.php: failed to toggle skp: ' . $e->getMessage());
                    $flash_message = 'Terjadi kesalahan pada server.';
                    $flash_type = 'error';
                }
            }
        }
    }
}

// Pagination untuk tab SKP
$page = max(1, (int)($_GET['page'] ?? 1));
$per_page = 10;
$offset = ($page - 1) * $per_page;

// Hitung total user
$total_result = $conn->query("SELECT COUNT(*) as total FROM users WHERE username != 'admin'");
$total_data = $total_result ? $total_result->fetch_assoc() : ['total' => 0];
$total_users = (int)$total_data['total'];
$total_pages = ceil($total_users / $per_page);

// Ambil user dengan pagination
$users_skp = [];
try {
    $result = $conn->query("SELECT id, name, username, password, tahun, skp_required, skp_message FROM users WHERE username != 'admin' ORDER BY tahun DESC, name ASC LIMIT $offset, $per_page");
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $users_skp[] = $row;
        }
        $result->free();
    }
} catch (Throwable $e) {
    error_log('setting_tahun.php: failed to fetch users for skp: ' . $e->getMessage());
    $users_skp = [];
}

// Ambil SEMUA user untuk search (tanpa pagination)
$all_users_skp = [];
try {
    $result = $conn->query("SELECT id, name, username, password, tahun, skp_required, skp_message FROM users WHERE username != 'admin' ORDER BY tahun DESC, name ASC");
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $all_users_skp[] = $row;
        }
        $result->free();
    }
} catch (Throwable $e) {
    error_log('setting_tahun.php: failed to fetch all users for search: ' . $e->getMessage());
    $all_users_skp = [];
}

?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<title>Admin E-SK</title>
<meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="icon" type="image/x-icon" href="/img/favicon.ico">
<link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css"/>

<style>
@import url('https://fonts.googleapis.com/css2?family=Inter:wght@300;400;600;700&display=swap');

:root {
  --card-bg: #ffffff;
  --primary-color: #6c5ce7;
  --success-color: #10b981;
  --danger-color: #ef4444;
  --warning-color: #f59e0b;
  --muted: #6c757d;
  --radius: 10px;
}

body {
  background: #f5f7fa;
  font-family: Inter, system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial;
  padding: 16px;
  color: #243b53;
  min-height: 100vh;
}

.container {
  max-width: 800px;
}

.header-back {
  display: flex;
  align-items: center;
  gap: 12px;
  margin-bottom: 24px;
}

.back-link {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 36px;
  height: 36px;
  border-radius: 8px;
  background: #ffffff;
  border: 1px solid #e5e7eb;
  color: var(--primary-color);
  text-decoration: none;
  transition: all .2s ease;
}

.back-link:hover {
  background: var(--primary-color);
  color: white;
}

.header-back h1 {
  font-size: 24px;
  font-weight: 700;
  margin: 0;
  color: #243b53;
}

.card {
  border-radius: var(--radius);
  border: none;
  box-shadow: 0 2px 8px rgba(0,0,0,0.06);
  background: var(--card-bg);
  overflow: hidden;
}

.card-body {
  padding: 0;
}

/* Tabs */
.nav-tabs {
  border-bottom: 2px solid #e5e7eb;
  background: #fafbfc;
  margin: 0;
  padding: 0 20px;
}

.nav-tabs .nav-link {
  color: #6c757d;
  border: none;
  border-bottom: 3px solid transparent;
  font-weight: 600;
  font-size: 14px;
  padding: 14px 20px;
  transition: color .2s ease;
}

.nav-tabs .nav-link:hover {
  color: var(--primary-color);
  border-bottom-color: transparent;
}

.nav-tabs .nav-link.active {
  color: var(--primary-color);
  border-bottom-color: var(--primary-color);
  background: transparent;
}

.tab-content {
  padding: 20px;
}

/* Tahun Item */
.tahun-item {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 14px;
  background: #f9fafb;
  border-radius: 8px;
  margin-bottom: 10px;
  border-left: 3px solid var(--primary-color);
  transition: all .2s ease;
}

.tahun-item:hover {
  background: #f0f3ff;
  box-shadow: 0 2px 8px rgba(108, 92, 231, 0.08);
}

.tahun-left {
  display: flex;
  align-items: center;
  gap: 12px;
  flex: 1;
}

.tahun-badge {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 44px;
  height: 44px;
  border-radius: 8px;
  background: linear-gradient(135deg, #6c5ce7, #00b4d8);
  color: white;
  font-weight: 700;
  font-size: 16px;
}

.tahun-label {
  display: flex;
  flex-direction: column;
}

.tahun-title {
  font-weight: 600;
  color: #243b53;
  font-size: 14px;
  margin-bottom: 2px;
}

.tahun-info {
  font-size: 12px;
  color: #6c757d;
  display: flex;
  gap: 12px;
}

.tahun-info-item {
  display: flex;
  align-items: center;
  gap: 4px;
}

.tahun-info-badge {
  padding: 2px 6px;
  border-radius: 4px;
  font-weight: 600;
  font-size: 11px;
}

.tahun-info-badge.success {
  background: rgba(16, 185, 129, 0.1);
  color: #059500;
}

.tahun-info-badge.warning {
  background: rgba(239, 68, 68, 0.1);
  color: #991b1b;
}

.tahun-right {
  display: flex;
  gap: 8px;
  align-items: center;
}

/* Toggle Switch */
.toggle-switch {
  position: relative;
  display: inline-block;
  width: 50px;
  height: 26px;
}

.toggle-switch input {
  opacity: 0;
  width: 0;
  height: 0;
}

.toggle-slider {
  position: absolute;
  cursor: pointer;
  top: 0;
  left: 0;
  right: 0;
  bottom: 0;
  background-color: #e5e7eb;
  transition: .3s;
  border-radius: 26px;
}

.toggle-slider:before {
  position: absolute;
  content: "";
  height: 20px;
  width: 20px;
  left: 3px;
  bottom: 3px;
  background-color: white;
  transition: .3s;
  border-radius: 50%;
}

input:checked + .toggle-slider {
  background-color: #10b981;
}

input:checked + .toggle-slider:before {
  transform: translateX(24px);
}

/* SKP User Row */
.skp-user-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 12px;
  background: #f9fafb;
  border-radius: 8px;
  margin-bottom: 8px;
  border-left: 3px solid var(--primary-color);
  transition: all .2s ease;
}

.skp-user-row:hover {
  background: #f0f3ff;
  box-shadow: 0 2px 8px rgba(108, 92, 231, 0.08);
}

.skp-user-row.hidden {
  display: none;
}

.skp-user-info {
  flex: 1;
}

.skp-user-name {
  font-weight: 600;
  color: #243b53;
  font-size: 13px;
  margin-bottom: 2px;
}

.skp-user-meta {
  font-size: 11px;
  color: #6c757d;
}

.skp-badge {
  padding: 3px 8px;
  border-radius: 4px;
  font-weight: 600;
  font-size: 10px;
  text-transform: uppercase;
  white-space: nowrap;
  margin: 0 12px;
}

.skp-badge.active {
  background: rgba(239, 68, 68, 0.1);
  color: #991b1b;
}

.skp-badge.inactive {
  background: rgba(59, 130, 246, 0.1);
  color: #1e40af;
}

.skp-action {
  opacity: 0;
  transition: opacity .2s ease;
}

.skp-user-row:hover .skp-action {
  opacity: 1;
}

.skp-action-btn {
  padding: 4px 12px;
  border-radius: 6px;
  border: none;
  font-weight: 600;
  font-size: 11px;
  cursor: pointer;
  transition: all .2s ease;
  background: rgba(108, 92, 231, 0.1);
  color: var(--primary-color);
}

.skp-action-btn:hover {
  background: var(--primary-color);
  color: white;
}

/* Pagination */
.pagination-wrapper {
  display: flex;
  justify-content: center;
  align-items: center;
  margin-top: 16px;
  gap: 6px;
}

.pagination-wrapper a,
.pagination-wrapper span {
  padding: 6px 8px;
  border-radius: 6px;
  border: 1px solid #e5e7eb;
  font-size: 12px;
  font-weight: 600;
  text-decoration: none;
  color: #243b53;
  transition: all .2s ease;
  min-width: 32px;
  text-align: center;
}

.pagination-wrapper a:hover:not(.disabled) {
  background: var(--primary-color);
  color: white;
  border-color: var(--primary-color);
}

.pagination-wrapper .active {
  background: var(--primary-color);
  color: white;
  border-color: var(--primary-color);
}

.pagination-wrapper .disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

/* Search Box */
.search-box {
  margin-bottom: 16px;
}

.search-box input {
  width: 100%;
  padding: 8px 12px;
  border: 1px solid #e5e7eb;
  border-radius: 6px;
  font-size: 13px;
}

.search-box input:focus {
  outline: none;
  border-color: var(--primary-color);
  box-shadow: 0 0 0 2px rgba(108, 92, 231, 0.1);
}

/* Toast */
.toast-container {
  position: fixed;
  top: 16px;
  right: 16px;
  z-index: 9999;
}

.toast-alert {
  min-width: 240px;
  padding: 12px 14px;
  border-radius: 8px;
  color: white;
  font-size: 12px;
  box-shadow: 0 4px 12px rgba(0,0,0,0.15);
  animation: slideIn .3s ease;
  margin-bottom: 8px;
}

.toast-alert.success {
  background: linear-gradient(90deg, #10b981, #059669);
}

.toast-alert.error {
  background: linear-gradient(90deg, #ef4444, #dc2626);
}

@keyframes slideIn {
  from { transform: translateX(400px); opacity: 0; }
  to { transform: translateX(0); opacity: 1; }
}

.empty-state {
  text-align: center;
  padding: 32px 20px;
}

.empty-state-icon {
  font-size: 40px;
  margin-bottom: 10px;
  opacity: 0.4;
}

.empty-state-title {
  font-size: 14px;
  font-weight: 600;
  color: #243b53;
  margin-bottom: 4px;
}

.empty-state-text {
  font-size: 12px;
  color: #6c757d;
}

@media (max-width: 640px) {
  body {
    padding: 12px;
  }

  .header-back h1 {
    font-size: 20px;
  }

  .tahun-item {
    flex-wrap: wrap;
    gap: 12px;
  }

  .tahun-right {
    width: 100%;
    order: 3;
  }

  .toast-alert {
    min-width: 280px;
  }

  .skp-user-row {
    flex-wrap: wrap;
  }

  .skp-action-btn {
    width: 100%;
    margin-top: 8px;
  }
}
</style>
</head>
<body>

<div class="container">
  <!-- Header -->
  <div class="header-back">
    <a href="admin.php" class="back-link" title="Kembali">
      <i class="fas fa-chevron-left"></i>
    </a>
    <h1>Setting</h1>
  </div>

  <!-- Toast -->
  <?php if (!empty($flash_message)): ?>
    <div class="toast-container">
      <div class="toast-alert <?= htmlspecialchars($flash_type) ?>" role="status" aria-live="polite">
        <?= htmlspecialchars($flash_message) ?>
      </div>
    </div>
  <?php endif; ?>

  <!-- Main Card -->
  <div class="card">
    <!-- Tabs -->
    <ul class="nav nav-tabs" role="tablist">
      <li class="nav-item">
        <a class="nav-link <?= $active_tab === 'tahun' ? 'active' : '' ?>" id="tahun-tab" data-toggle="tab" href="#tahun" role="tab">
          <i class="fas fa-calendar"></i> Angkatan
        </a>
      </li>
      <li class="nav-item">
        <a class="nav-link <?= $active_tab === 'skp' ? 'active' : '' ?>" id="skp-tab" data-toggle="tab" href="#skp" role="tab">
          <i class="fas fa-check-circle"></i> Syarat SKP
        </a>
      </li>
    </ul>

    <div class="tab-content">
      
      <!-- Tab 1: Tahun Akses -->
      <div id="tahun" class="tab-pane <?= $active_tab === 'tahun' ? 'active' : '' ?>" role="tabpanel">
        <?php if (empty($tahun_list)): ?>
          <div class="empty-state">
            <div class="empty-state-icon">📚</div>
            <div class="empty-state-title">Belum ada tahun angkatan</div>
            <div class="empty-state-text">Tidak ada data user dengan tahun angkatan.</div>
          </div>
        <?php else: ?>
          <div>
            <?php foreach ($tahun_list as $tahun): 
              $current_status = $tahun_status[$tahun] ?? 'aktif';
              $is_aktif = ($current_status === 'aktif');

              // Hitung total user dan yang belum SKP
              $count_result = $conn->query("SELECT COUNT(*) as total, SUM(CASE WHEN skp_required = 1 THEN 1 ELSE 0 END) as belum_skp FROM users WHERE tahun = $tahun");
              $count_data = $count_result ? $count_result->fetch_assoc() : ['total' => 0, 'belum_skp' => 0];
              $user_count = (int)$count_data['total'];
              $belum_skp_count = (int)$count_data['belum_skp'];
              $sudah_skp_count = $user_count - $belum_skp_count;
            ?>
              <div class="tahun-item">
                <div class="tahun-left">
                  <div class="tahun-badge"><?= htmlspecialchars($tahun) ?></div>
                  <div class="tahun-label">
                    <div class="tahun-title">PPPK Tahun <?= htmlspecialchars($tahun) ?></div>
                    <div class="tahun-info">
                      <div class="tahun-info-item">
                        <i class="fas fa-users" style="font-size: 10px;"></i> 
                        jumlah <?= $user_count ?> user
                      </div>
                      <div class="tahun-info-item">
                        <span class="tahun-info-badge success">✓ <?= $sudah_skp_count ?> sudah SKP</span>
                      </div>
                      <div class="tahun-info-item">
                        <span class="tahun-info-badge warning">⚠ <?= $belum_skp_count ?> belum SKP</span>
                      </div>
                    </div>
                  </div>
                </div>
                <div class="tahun-right">
                  <form method="POST" style="display: inline; margin: 0;">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                    <input type="hidden" name="action" value="update_status">
                    <input type="hidden" name="tahun" value="<?= htmlspecialchars($tahun) ?>">
                    <input type="hidden" name="status" value="<?= $is_aktif ? 'nonaktif' : 'aktif' ?>">
                    <label class="toggle-switch">
                      <input type="checkbox" <?= $is_aktif ? 'checked' : '' ?> onchange="this.form.submit();">
                      <span class="toggle-slider"></span>
                    </label>
                  </form>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>

      <!-- Tab 2: Syarat SKP -->
      <div id="skp" class="tab-pane <?= $active_tab === 'skp' ? 'active' : '' ?>" role="tabpanel">
        <!-- Search -->
        <div class="search-box">
          <input type="text" id="skpUserSearch" placeholder="Cari nama atau NIP..." autocomplete="off">
        </div>

        <!-- User List Container -->
        <div id="skpListContainer">
          <!-- Pagination View (Default) -->
          <div id="skpUserList">
            <?php if (empty($users_skp)): ?>
              <div class="empty-state">
                <div class="empty-state-icon">👤</div>
                <div class="empty-state-title">Belum ada user</div>
                <div class="empty-state-text">Tidak ada data user.</div>
              </div>
            <?php else: ?>
              <?php foreach ($users_skp as $user): 
                $skp_active = (bool)$user['skp_required'];
              ?>
                <div class="skp-user-row" data-search="<?= strtolower(htmlspecialchars($user['name'] . ' ' . $user['password'])) ?>">
                  <div class="skp-user-info">
                    <div class="skp-user-name"><?= htmlspecialchars($user['name']) ?></div>
                    <div class="skp-user-meta">NIP: <?= htmlspecialchars($user['password']) ?> | Tahun: <?= htmlspecialchars($user['tahun'] ?? '-') ?></div>
                  </div>
                  <span class="skp-badge <?= $skp_active ? 'active' : 'inactive' ?>">
                    <?= $skp_active ? '⚠ Belum SKP' : '✓ Sudah' ?>
                  </span>
                  <form method="POST" style="display: inline;" class="skp-action">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                    <input type="hidden" name="action" value="toggle_skp_single">
                    <input type="hidden" name="user_id" value="<?= $user['id'] ?>">
                    <?php if ($skp_active): ?>
                      <button type="submit" class="skp-action-btn" title="Ubah menjadi Sudah SKP">✓ Sudah</button>
                    <?php else: ?>
                      <input type="hidden" name="set_belum" value="1">
                      <button type="submit" class="skp-action-btn" title="Ubah menjadi Belum SKP">⚠ Belum</button>
                    <?php endif; ?>
                  </form>
                </div>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>

          <!-- Search Results View -->
          <div id="skpSearchResults" style="display: none;">
            <!-- Dynamically populated -->
          </div>
        </div>

        <!-- Pagination -->
        <?php if ($total_pages > 1): ?>
          <div class="pagination-wrapper" id="paginationWrapper">
            <?php if ($page > 1): ?>
              <a href="?page=1">&laquo;</a>
              <a href="?page=<?= $page - 1 ?>">&lt;</a>
            <?php else: ?>
              <span class="disabled">&laquo;</span>
              <span class="disabled">&lt;</span>
            <?php endif; ?>

            <span style="margin: 0 8px; color: #6c757d; font-size: 12px;">
              <?= $page ?> / <?= $total_pages ?>
            </span>

            <?php if ($page < $total_pages): ?>
              <a href="?page=<?= $page + 1 ?>">&gt;</a>
              <a href="?page=<?= $total_pages ?>">&raquo;</a>
            <?php else: ?>
              <span class="disabled">&gt;</span>
              <span class="disabled">&raquo;</span>
            <?php endif; ?>
          </div>
        <?php endif; ?>
      </div>

    </div>
  </div>
</div>

<!-- Hidden Data for Search -->
<div id="allUsersData" style="display: none;">
  <?php foreach ($all_users_skp as $user): 
    $skp_active = (bool)$user['skp_required'];
  ?>
    <div class="user-data" data-id="<?= $user['id'] ?>" data-name="<?= htmlspecialchars($user['name']) ?>" data-nip="<?= htmlspecialchars($user['password']) ?>" data-tahun="<?= htmlspecialchars($user['tahun'] ?? '-') ?>" data-skp="<?= $skp_active ? '1' : '0' ?>" data-search="<?= strtolower(htmlspecialchars($user['name'] . ' ' . $user['password'])) ?>"></div>
  <?php endforeach; ?>
</div>

<script src="https://code.jquery.com/jquery-3.5.1.slim.min.js"></script>
<script src="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/js/bootstrap.min.js"></script>

<script>
  // Auto-hide toast
  setTimeout(() => {
    const toast = document.querySelector('.toast-alert');
    if (toast) {
      toast.style.opacity = '0';
      setTimeout(() => toast.remove(), 300);
    }
  }, 4000);

  // Search functionality
  const searchInput = document.getElementById('skpUserSearch');
  const skpUserList = document.getElementById('skpUserList');
  const skpSearchResults = document.getElementById('skpSearchResults');
  const paginationWrapper = document.getElementById('paginationWrapper');
  const allUsersData = document.getElementById('allUsersData');
  const csrf_token = '<?= htmlspecialchars($csrf_token) ?>';

  searchInput.addEventListener('input', function() {
    const searchValue = this.value.toLowerCase().trim();

    if (searchValue.length === 0) {
      // Show paginated list
      skpUserList.style.display = '';
      skpSearchResults.style.display = 'none';
      if (paginationWrapper) paginationWrapper.style.display = 'flex';
      return;
    }

    // Hide paginated list and show search results
    skpUserList.style.display = 'none';
    if (paginationWrapper) paginationWrapper.style.display = 'none';

    // Build search results HTML
    let resultsHTML = '';
    let foundCount = 0;

    const userDataElements = allUsersData.querySelectorAll('.user-data');
    userDataElements.forEach(userData => {
      const searchText = userData.dataset.search;
      if (searchText.includes(searchValue)) {
        foundCount++;
        const userId = userData.dataset.id;
        const userName = userData.dataset.name;
        const userNip = userData.dataset.nip;
        const userTahun = userData.dataset.tahun;
        const userSkp = parseInt(userData.dataset.skp);
        const skpActive = userSkp === 1;

        resultsHTML += `
          <div class="skp-user-row">
            <div class="skp-user-info">
              <div class="skp-user-name">${userName}</div>
              <div class="skp-user-meta">NIP: ${userNip} | Tahun: ${userTahun}</div>
            </div>
            <span class="skp-badge ${skpActive ? 'active' : 'inactive'}">
              ${skpActive ? '⚠ Belum SKP' : '✓ Sudah'}
            </span>
            <form method="POST" style="display: inline;" class="skp-action">
              <input type="hidden" name="csrf_token" value="${csrf_token}">
              <input type="hidden" name="action" value="toggle_skp_single">
              <input type="hidden" name="user_id" value="${userId}">
              ${skpActive ? `<button type="submit" class="skp-action-btn" title="Ubah menjadi Sudah SKP">✓ Sudah</button>` : `<input type="hidden" name="set_belum" value="1"><button type="submit" class="skp-action-btn" title="Ubah menjadi Belum SKP">⚠ Belum</button>`}
            </form>
          </div>
        `;
      }
    });

    if (foundCount === 0) {
      skpSearchResults.innerHTML = `
        <div class="empty-state">
          <div class="empty-state-icon">🔍</div>
          <div class="empty-state-title">Tidak ditemukan</div>
          <div class="empty-state-text">User tidak sesuai pencarian.</div>
        </div>
      `;
    } else {
      skpSearchResults.innerHTML = resultsHTML;
    }

    skpSearchResults.style.display = '';
  });

  // Tabs
  document.querySelectorAll('.nav-link').forEach(link => {
    link.addEventListener('click', function() {
      sessionStorage.setItem('activeTab', this.id.replace('-tab', ''));
    });
  });

  // Restore active tab
  const activeTab = sessionStorage.getItem('activeTab');
  if (activeTab) {
    const tabLink = document.getElementById(activeTab + '-tab');
    if (tabLink) tabLink.click();
  }
</script>

</body>
</html>