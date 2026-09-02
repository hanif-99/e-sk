<?php
session_start();

// Akses hanya untuk admin (berbasis session)
if (empty($_SESSION['user_id'])) {
    http_response_code(403);
    echo "Access denied.";
    exit;
}
if (empty($_SESSION['is_admin']) && !( !empty($_SESSION['username']) && strtolower($_SESSION['username']) === 'admin' )) {
    http_response_code(403);
    echo "Access denied.";
    exit;
}

if (empty($_GET['f'])) {
    http_response_code(400);
    echo "File tidak ditentukan.";
    exit;
}

$fileParam = $_GET['f'];
// hindari path traversal dengan mengambil basename terlebih dahulu
$fname = basename($fileParam);

// direktori dokumen
$docs_dir = realpath(__DIR__ . '/assets/dokumen');
if (!$docs_dir || !is_dir($docs_dir)) {
    http_response_code(500);
    echo "Folder dokumen tidak tersedia.";
    exit;
}

$fullpath = realpath($docs_dir . DIRECTORY_SEPARATOR . $fname);
if (!$fullpath || !is_file($fullpath) || !is_readable($fullpath)) {
    http_response_code(404);
    echo "File tidak ditemukan.";
    exit;
}

// pastikan file berada di dalam folder dokumen
if (strpos($fullpath, $docs_dir) !== 0) {
    http_response_code(403);
    echo "Akses terlarang.";
    exit;
}

// hanya izinkan PDF
if (!preg_match('/\.pdf$/i', $fullpath)) {
    http_response_code(403);
    echo "Tipe file tidak diizinkan.";
    exit;
}

// Serve file inline
$filesize = filesize($fullpath);
header('Content-Type: application/pdf');
header('Content-Disposition: inline; filename="' . basename($fullpath) . '"');
header('Content-Length: ' . $filesize);
header('Cache-Control: public, max-age=86400');
readfile($fullpath);
exit;
?>