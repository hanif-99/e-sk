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
    die(json_encode(['error' => 'Database connection failed']));
}

if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    die(json_encode(['error' => 'Unauthorized']));
}

$user_id = (int) $_SESSION['user_id'];

// Quick admin check (cached)
if (!isset($_SESSION['_admin_checks_cached'])) {
    $_SESSION['_admin_checks_cached'] = ['has_admin_col' => null, 'has_roles_table' => null];
}

function is_admin_quick(mysqli $conn, int $user_id): bool {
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

if (!is_admin_quick($conn, $user_id)) {
    http_response_code(403);
    die(json_encode(['error' => 'Access denied']));
}

// DataTables Server-Side Processing Parameters
$draw = (int)($_POST['draw'] ?? 1);
$start = (int)($_POST['start'] ?? 0);
$length = (int)($_POST['length'] ?? 10);
$search = $_POST['search']['value'] ?? '';
$tahun_filter = $_POST['tahun_filter'] ?? '';
$status_filter = $_POST['status_filter'] ?? '';

// Sorting parameters
$order = $_POST['order'] ?? [['column' => 5, 'dir' => 'asc']];
$columns = $_POST['columns'] ?? [];

// Sanitize length
if ($length > 100) $length = 100;
if ($length < 1) $length = 10;

// Build base query
$where_conditions = ["username != 'admin'"];
$params = [];
$types = '';

// Search filter
if (!empty($search)) {
    $search_term = '%' . $conn->real_escape_string($search) . '%';
    $where_conditions[] = "(name LIKE ? OR username LIKE ? OR password LIKE ?)";
    $params = [$search_term, $search_term, $search_term];
    $types = 'sss';
}

// Year filter
if (!empty($tahun_filter)) {
    $tahun_filter = $conn->real_escape_string($tahun_filter);
    $where_conditions[] = "tahun = ?";
    $params[] = $tahun_filter;
    $types .= 's';
}

// Status filter
if (!empty($status_filter)) {
    $status_filter = $conn->real_escape_string($status_filter);
    $where_conditions[] = "status = ?";
    $params[] = $status_filter;
    $types .= 's';
}

$where = "WHERE " . implode(" AND ", $where_conditions);

// Count total records
$countSql = "SELECT COUNT(*) as total FROM users $where";
$countStmt = $conn->prepare($countSql);
if (!empty($params)) {
    $countStmt->bind_param($types, ...$params);
}
$countStmt->execute();
$countResult = $countStmt->get_result();
$recordsTotal = $recordsFiltered = $countResult->fetch_assoc()['total'];
$countStmt->close();

// Build order clause
$order_clause = "ORDER BY id DESC";
if (!empty($order) && is_array($order) && count($order) > 0) {
    $order_col = (int)$order[0]['column'];
    $order_dir = strtoupper($order[0]['dir']) === 'ASC' ? 'ASC' : 'DESC';
    
    // Map column index to column name
    $column_map = ['no' => 'id', 'employee' => 'name', 'username' => 'username', 'password' => 'password', 'tahun' => 'tahun', 'status' => 'status', 'actions' => 'id'];
    $column_names = array_keys($column_map);
    
    if ($order_col === 5) { // Status column
        $order_clause = "ORDER BY status $order_dir, id DESC";
    } else if (isset($column_names[$order_col])) {
        $col_name = $column_map[$column_names[$order_col]];
        $order_clause = "ORDER BY $col_name $order_dir";
    }
}

// Fetch paginated data
$sql = "SELECT id, name, username, password, status, tahun FROM users $where $order_clause LIMIT $start, $length";
$stmt = $conn->prepare($sql);
if (!empty($params)) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$result = $stmt->get_result();

$data = [];
$counter = $start + 1;
while ($row = $result->fetch_assoc()) {
    $status = $row['status'];
    $canReset = ($status === 's');
    
    $statusBadge = ($status === 's') 
        ? '<span class="badge-status badge-sudah">Sudah</span>'
        : '<span class="badge-status badge-belum">Belum</span>';
    
    $resetBtn = $canReset
        ? '<button class="btn btn-reset-row btn-sm btn-reset" data-id="' . intval($row['id']) . '" data-username="' . htmlspecialchars($row['username'], ENT_QUOTES) . '" data-name="' . htmlspecialchars($row['name'], ENT_QUOTES) . '" data-status="' . htmlspecialchars($status, ENT_QUOTES) . '">Reset</button>'
        : '<button class="btn btn-reset-row btn-sm btn-reset" disabled>Reset</button>';
    
    $data[] = [
        'no' => $counter++,
        'employee' => '<div class="username">' . htmlspecialchars($row['password']) . '</div><div class="small-muted">' . htmlspecialchars($row['name']) . '</div>',
        'username' => htmlspecialchars($row['username']),
        'password' => htmlspecialchars($row['password']),
        'tahun' => htmlspecialchars($row['tahun'] ?? '-'),
        'status' => $statusBadge,
        'actions' => $resetBtn
    ];
}
$stmt->close();

header('Content-Type: application/json');
echo json_encode([
    'draw' => $draw,
    'recordsTotal' => $recordsTotal,
    'recordsFiltered' => $recordsFiltered,
    'data' => $data
]);