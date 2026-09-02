<?php
session_start();
header('Content-Type: application/json');

// Akses hanya untuk admin (berbasis session)
if (empty($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Access denied.']);
    exit;
}
if (empty($_SESSION['is_admin']) && !( !empty($_SESSION['username']) && strtolower($_SESSION['username']) === 'admin' )) {
    echo json_encode(['success' => false, 'message' => 'Access denied.']);
    exit;
}

// CSRF
$postedToken = $_POST['csrf_token'] ?? '';
if (empty($_SESSION['csrf_token']) || $postedToken !== $_SESSION['csrf_token']) {
    echo json_encode(['success' => false, 'message' => 'Invalid CSRF token.']);
    exit;
}

// Collect filenames: accept single 'f' or array 'f'/'f[]'
$inputF = [];
if (isset($_POST['f']) && is_array($_POST['f'])) {
    $inputF = $_POST['f'];
} elseif (isset($_POST['f']) && is_string($_POST['f'])) {
    $inputF = [$_POST['f']];
} elseif (isset($_POST['f']) === false && isset($_POST['f[]'])) {
    // jQuery traditional:true might send f[] as key
    $inputF = is_array($_POST['f[]']) ? $_POST['f[]'] : [$_POST['f[]']];
}

if (empty($inputF)) {
    echo json_encode(['success' => false, 'message' => 'File tidak ditentukan.']);
    exit;
}

$docs_dir = realpath(__DIR__ . '/assets/dokumen');
if (!$docs_dir || !is_dir($docs_dir)) {
    echo json_encode(['success' => false, 'message' => 'Folder dokumen tidak tersedia.']);
    exit;
}

$deleted = [];
$failed = [];

foreach ($inputF as $raw) {
    // sanitize and prevent traversal
    $fname = basename($raw);
    if ($fname === '') {
        $failed[] = ['file' => $raw, 'message' => 'Nama file tidak valid.'];
        continue;
    }

    // only allow pdf
    if (!preg_match('/\.pdf$/i', $fname)) {
        $failed[] = ['file' => $fname, 'message' => 'Tipe file tidak diizinkan.'];
        continue;
    }

    $fullpath = realpath($docs_dir . DIRECTORY_SEPARATOR . $fname);
    if (!$fullpath || !is_file($fullpath)) {
        $failed[] = ['file' => $fname, 'message' => 'File tidak ditemukan.'];
        continue;
    }

    // ensure path is inside docs_dir
    if (strpos($fullpath, $docs_dir) !== 0) {
        $failed[] = ['file' => $fname, 'message' => 'Akses terlarang.'];
        continue;
    }

    if (!is_writable($fullpath)) {
        $failed[] = ['file' => $fname, 'message' => 'File tidak dapat dihapus (permission).'];
        continue;
    }

    if (!@unlink($fullpath)) {
        $failed[] = ['file' => $fname, 'message' => 'Gagal menghapus file.'];
        continue;
    }

    $deleted[] = $fname;
}

$success = count($deleted) > 0;

echo json_encode([
    'success' => $success,
    'deleted' => $deleted,
    'failed' => $failed,
    'message' => $success ? 'Berhasil menghapus ' . count($deleted) . ' file.' : 'Tidak ada file yang dihapus.'
]);
exit;
?>