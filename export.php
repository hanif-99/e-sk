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

if (!$koneksiLoaded || !isset($conn) || !($conn instanceof mysqli)) {
    http_response_code(500);
    die("Database connection failed");
}

// ===== SECURITY VALIDATION =====
if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    die("Unauthorized");
}

$user_id = (int) $_SESSION['user_id'];

// Quick admin check
if (!isset($_SESSION['_admin_checks_cached'])) {
    $_SESSION['_admin_checks_cached'] = ['has_admin_col' => null, 'has_roles_table' => null];
}

function is_admin_export(mysqli $conn, int $user_id): bool {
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
                return in_array(strtolower((string)$isAdmin), ['1','true','t','y','yes'], true);
            }
            $stmt->close();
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

if (!is_admin_export($conn, $user_id)) {
    http_response_code(403);
    die("Access denied");
}

// ===== CSRF VALIDATION =====
$csrf = $_GET['csrf'] ?? '';
if (empty($_SESSION['csrf_token']) || !hash_equals($csrf, $_SESSION['csrf_token'])) {
    http_response_code(400);
    die("Invalid CSRF token");
}

// ===== FILTER PARAMETERS =====
$filter_tahun = isset($_GET['tahun']) && $_GET['tahun'] !== '' ? $conn->real_escape_string(trim($_GET['tahun'])) : '';
$filter_status = isset($_GET['status']) && $_GET['status'] !== '' ? $conn->real_escape_string(trim($_GET['status'])) : '';

// ===== BUILD QUERY =====
$where_conditions = ["username != 'admin'"];
$params = [];
$types = '';

if (!empty($filter_tahun)) {
    $where_conditions[] = "tahun = ?";
    $params[] = $filter_tahun;
    $types .= 's';
}

if (!empty($filter_status)) {
    $where_conditions[] = "status = ?";
    $params[] = $filter_status;
    $types .= 's';
}

$where = "WHERE " . implode(" AND ", $where_conditions);

// ===== FETCH DATA =====
$sql = "SELECT id, name, username, password, tahun, status FROM users $where ORDER BY tahun DESC, name ASC";
$stmt = $conn->prepare($sql);

if (!empty($params)) {
    $stmt->bind_param($types, ...$params);
}

$stmt->execute();
$result = $stmt->get_result();

$data = [];
while ($row = $result->fetch_assoc()) {
    $data[] = $row;
}

$stmt->close();

// ===== GENERATE CSV =====
$filename = 'E-SK_report_' . date('d-m-Y') . '.csv';

// Set headers untuk download
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Pragma: no-cache');
header('Expires: 0');
header('Cache-Control: must-revalidate, post-check=0, pre-check=0');

// Output ke stdout
$output = fopen('php://output', 'w');

// Set UTF-8 BOM untuk Excel compatibility
fprintf($output, chr(0xEF) . chr(0xBB) . chr(0xBF));

// ===== HEADER ROW =====
$headers = [
    'No.',
    'Nama Pegawai',
    'NIK',
    'NIP',
    'Angkatan',
    'Status Download',
];

fputcsv($output, $headers, ';');

// ===== DATA ROWS =====
$counter = 1;

foreach ($data as $row) {
    $status_label = ($row['status'] === 's') ? 'Sudah' : 'Belum';
    
    // Format NIK dan NIP sebagai text dengan prefix apostrof agar tidak di-convert menjadi notasi ilmiah
    $nik = "'" . trim((string)$row['username']);
    $nip = "'" . trim((string)$row['password']);
    
    $csv_row = [
        $counter++,
        $row['name'],
        $nik,
        $nip,
        $row['tahun'] ?? '-',
        $status_label,
    ];
    
    fputcsv($output, $csv_row, ';');
}

fclose($output);
exit;
?>