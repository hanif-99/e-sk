<?php
// Path: /var/www/html/e-sk/reset_ajax.php
// AJAX endpoint to reset status: single or bulk. Returns JSON.
// Requires session + koneksi.php

session_start();
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/koneksi.php';
if (!isset($conn) || !($conn instanceof mysqli)) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database connection not available.']);
    exit;
}

// basic auth: logged + admin
if (empty($_SESSION['user_id'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Not authenticated.']);
    exit;
}
$user_id = (int) $_SESSION['user_id'];

// optional role check
function is_admin_ajax(mysqli $conn, int $user_id): bool {
    if (!empty($_SESSION['is_admin'])) return true;
    $res = $conn->query("SHOW TABLES LIKE 'roles'");
    if ($res && $res->num_rows > 0) {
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
if (!is_admin_ajax($conn, $user_id)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Access denied (not admin).']);
    exit;
}

// CSRF
$csrf = $_POST['csrf_token'] ?? '';
if (empty($csrf) || !isset($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $csrf)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid CSRF token.']);
    exit;
}

$action = $_POST['action'] ?? '';
if ($action === 'reset_single') {
    $id = intval($_POST['id'] ?? 0);
    if ($id <= 0) {
        echo json_encode(['success' => false, 'message' => 'Invalid id.']);
        exit;
    }
    $stmt = $conn->prepare("UPDATE users SET status = 'b' WHERE id = ? AND status = 's'");
    if (!$stmt) {
        echo json_encode(['success' => false, 'message' => 'Prepare failed: ' . $conn->error]);
        exit;
    }
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $affected = $stmt->affected_rows;
    $stmt->close();
    if ($affected > 0) {
        echo json_encode(['success' => true, 'updated' => $affected, 'status' => 'b']);
    } else {
        // either already b or no such id
        echo json_encode(['success' => false, 'message' => 'Tidak ada perubahan (mungkin status sudah \'b\' atau id tidak ada).']);
    }
    exit;
}

if ($action === 'reset_bulk') {
    $ids = $_POST['ids'] ?? null;
    if (!is_array($ids) || count($ids) === 0) {
        echo json_encode(['success' => false, 'message' => 'No ids provided.']);
        exit;
    }
    // sanitize ints
    $idsInt = array_map('intval', $ids);
    $idsInt = array_filter($idsInt, function($v){ return $v > 0; });
    if (count($idsInt) === 0) {
        echo json_encode(['success' => false, 'message' => 'Invalid ids.']);
        exit;
    }
    // dynamic placeholders
    $placeholders = implode(',', array_fill(0, count($idsInt), '?'));
    $types = str_repeat('i', count($idsInt));
    $sql = "UPDATE users SET status = 'b' WHERE id IN ($placeholders) AND status = 's'";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        echo json_encode(['success' => false, 'message' => 'Prepare failed: ' . $conn->error]);
        exit;
    }
    // bind dynamic
    $bind_names = [];
    $bind_names[] = $types;
    for ($i = 0; $i < count($idsInt); $i++) {
        $bind_name = 'id' . $i;
        $$bind_name = $idsInt[$i];
        $bind_names[] = &$$bind_name;
    }
    call_user_func_array([$stmt, 'bind_param'], $bind_names);
    $stmt->execute();
    $affected = $stmt->affected_rows;
    $stmt->close();
    echo json_encode(['success' => true, 'updated' => $affected]);
    exit;
}

echo json_encode(['success' => false, 'message' => 'Unknown action.']);
exit;
?>