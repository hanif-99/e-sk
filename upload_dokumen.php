<?php
session_start();
header('Content-Type: application/json');

ob_start();
ini_set('display_errors', 0);
ini_set('log_errors', 1);

// ===== CONFIGURATION - OPTIMIZED FOR LARGE BATCH =====
const DISPLAY_TIMEZONE = 'Asia/Jakarta';
const MAX_TOTAL_BYTES = 10 * 1024 * 1024 * 1024; // 10 GB
const MAX_FILE_BYTES = 2 * 1024 * 1024 * 1024; // 2 GB per file
const CHUNK_SIZE = 65536;
const VALIDATE_CHUNK_SIZE = 262144;
const MAX_FILES_PER_REQUEST = 500;

set_time_limit(3600);
ini_set('max_execution_time', 3600);
ini_set('max_input_time', 3600);
ini_set('memory_limit', '512M');

function respond($success, $data = []) {
    $response = array_merge(['success' => $success], $data);
    ob_clean();
    echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// ===== SECURITY VALIDATION =====
if (empty($_SESSION['user_id'])) {
    respond(false, ['message' => 'Access denied.']);
}
if (empty($_SESSION['is_admin']) && !(isset($_SESSION['username']) && strtolower($_SESSION['username']) === 'admin')) {
    respond(false, ['message' => 'Access denied.']);
}

$postedToken = $_POST['csrf_token'] ?? '';
if (empty($_SESSION['csrf_token']) || !hash_equals($postedToken, $_SESSION['csrf_token'])) {
    respond(false, ['message' => 'Invalid CSRF token.']);
}

if (empty($_FILES['files'])) {
    respond(false, ['message' => 'File tidak ditemukan.']);
}

// ===== OPTIMIZED HELPERS =====
function format_local_time_resp($timestamp, $tzIdentifier = 'Asia/Jakarta') {
    static $tz = null;
    static $lastTz = null;
    
    try {
        if ($lastTz !== $tzIdentifier) {
            $tz = new DateTimeZone($tzIdentifier);
            $lastTz = $tzIdentifier;
        }
        
        $dt = new DateTime('@' . intval($timestamp));
        $dt->setTimezone($tz);
        return $dt->format('Y-m-d H:i');
    } catch (Throwable $e) {
        return date('Y-m-d H:i', intval($timestamp));
    }
}

function validate_pdf_fast($filepath) {
    $handle = @fopen($filepath, 'rb');
    if (!$handle) return false;
    
    $header = @fread($handle, 5);
    @fclose($handle);
    
    if ($header !== '%PDF-') {
        return false;
    }
    
    $finfo = @finfo_open(FILEINFO_MIME_TYPE);
    if (!$finfo) return true;
    
    $mime = @finfo_file($finfo, $filepath);
    @finfo_close($finfo);
    
    return $mime === 'application/pdf';
}

function sanitize_filename_fast($filename) {
    $base = basename($filename);
    
    $base = strtr($base, [
        '/' => '_', '\\' => '_', ':' => '_', '*' => '_', 
        '?' => '_', '"' => '_', '<' => '_', '>' => '_', '|' => '_'
    ]);
    
    $base = str_replace("\0", '', $base);
    $base = trim($base);
    
    if ($base === '') return null;
    
    if (strlen($base) > 255) {
        $dotPos = strrpos($base, '.');
        if ($dotPos !== false) {
            $ext = substr($base, $dotPos);
            $base = substr($base, 0, 255 - strlen($ext)) . $ext;
        } else {
            $base = substr($base, 0, 255);
        }
    }
    
    return $base;
}

function get_docs_dir_fast() {
    static $cached_dir = null;
    
    if ($cached_dir !== null) {
        return $cached_dir;
    }
    
    $docs_dir = realpath(__DIR__ . '/assets/dokumen');
    
    if (!$docs_dir) {
        $try = __DIR__ . '/assets/dokumen';
        if (!is_dir($try)) {
            @mkdir($try, 0755, true);
        }
        $docs_dir = realpath($try);
    }
    
    if (!$docs_dir || !is_dir($docs_dir) || !is_writable($docs_dir)) {
        return null;
    }
    
    $basePath = realpath(__DIR__ . '/assets');
    if (!$basePath || strpos($docs_dir, $basePath) !== 0) {
        return null;
    }
    
    $cached_dir = $docs_dir;
    return $cached_dir;
}

// ===== MAIN PROCESSING =====
$docs_dir = get_docs_dir_fast();
if (!$docs_dir) {
    respond(false, ['message' => 'Folder dokumen tidak dapat diakses.']);
}

// ===== PROCESS FILES =====
$files = [];
$fileCount = count($_FILES['files']['name']);

if ($fileCount > MAX_FILES_PER_REQUEST) {
    respond(false, [
        'message' => "Terlalu banyak file (max " . MAX_FILES_PER_REQUEST . ", uploaded " . $fileCount . ")"
    ]);
}

if ($fileCount > 0) {
    $files = array_fill(0, $fileCount, null);
    
    if (is_array($_FILES['files']['name'])) {
        $names = $_FILES['files']['name'];
        $types = $_FILES['files']['type'];
        $tmp_names = $_FILES['files']['tmp_name'];
        $errors = $_FILES['files']['error'];
        $sizes = $_FILES['files']['size'];
        
        for ($i = 0; $i < $fileCount; $i++) {
            $files[$i] = [
                'name' => $names[$i],
                'type' => $types[$i],
                'tmp_name' => $tmp_names[$i],
                'error' => $errors[$i],
                'size' => $sizes[$i],
            ];
        }
    } else {
        $files[0] = $_FILES['files'];
    }
}

// ===== PRE-CHECK TOTAL SIZE =====
$total = 0;
foreach ($files as $f) {
    $size = intval($f['size'] ?? 0);
    $total += $size;
    
    if ($total > MAX_TOTAL_BYTES) {
        respond(false, [
            'message' => 'Total ukuran file melebihi batas ' . round(MAX_TOTAL_BYTES / 1024 / 1024 / 1024) . 'GB. ' .
                        'Saat ini: ' . round($total / 1024 / 1024 / 1024, 1) . 'GB'
        ]);
    }
}

// ===== PROCESS RESULTS =====
$uploaded = [];
$failed = [];
$warnings = [];
$processedCount = 0;
$startTime = time();

foreach ($files as &$f) {
    $origName = &$f['name'];
    $error = $f['error'] ?? UPLOAD_ERR_NO_FILE;
    $size = $f['size'];
    $tmp = &$f['tmp_name'];
    
    // Check timeout every 10 files
    $processedCount++;
    if ($processedCount % 10 === 0) {
        $elapsed = time() - $startTime;
        if ($elapsed > 1800) {
            $warnings[] = [
                'file' => $origName,
                'message' => 'Upload timeout - processed ' . $processedCount . ' files'
            ];
            break;
        }
    }
    
    // ===== VALIDATION =====
    if ($error !== UPLOAD_ERR_OK) {
        $errorMsg = 'Unknown error';
        switch ($error) {
            case UPLOAD_ERR_INI_SIZE:
                $errorMsg = 'File melebihi upload_max_filesize';
                break;
            case UPLOAD_ERR_FORM_SIZE:
                $errorMsg = 'File melebihi MAX_FILE_SIZE';
                break;
            case UPLOAD_ERR_PARTIAL:
                $errorMsg = 'Upload tidak lengkap';
                break;
            case UPLOAD_ERR_NO_FILE:
                $errorMsg = 'Tidak ada file';
                break;
            case UPLOAD_ERR_NO_TMP_DIR:
                $errorMsg = 'Folder temp tidak tersedia';
                break;
            case UPLOAD_ERR_CANT_WRITE:
                $errorMsg = 'Gagal menulis ke disk';
                break;
            case UPLOAD_ERR_EXTENSION:
                $errorMsg = 'Upload dibatalkan oleh extension';
                break;
        }
        
        $failed[] = [
            'file' => $origName,
            'message' => $errorMsg
        ];
        continue;
    }
    
    if ($size > MAX_FILE_BYTES) {
        @unlink($tmp);
        $failed[] = [
            'file' => $origName,
            'message' => 'File terlalu besar (max ' . round(MAX_FILE_BYTES / 1024 / 1024 / 1024, 1) . 'GB, got ' . 
                        round($size / 1024 / 1024 / 1024, 2) . 'GB)'
        ];
        continue;
    }
    
    $base = sanitize_filename_fast($origName);
    if ($base === null) {
        @unlink($tmp);
        $failed[] = ['file' => $origName, 'message' => 'Nama file tidak valid.'];
        continue;
    }
    
    if (substr_compare($base, '.pdf', -4, 4, true) !== 0) {
        @unlink($tmp);
        $failed[] = ['file' => $base, 'message' => 'Hanya PDF yang diizinkan.'];
        continue;
    }
    
    if (!validate_pdf_fast($tmp)) {
        @unlink($tmp);
        $failed[] = ['file' => $base, 'message' => 'File bukan PDF yang valid.'];
        continue;
    }
    
    $target = $docs_dir . DIRECTORY_SEPARATOR . $base;
    
    $isOverwrite = is_file($target);
    $oldSize = $isOverwrite ? @filesize($target) : 0;
    
    if (!@move_uploaded_file($tmp, $target)) {
        $failed[] = ['file' => $base, 'message' => 'Gagal menyimpan file.'];
        continue;
    }
    
    @chmod($target, 0644);
    
    clearstatcache(true, $target);
    $sizeSaved = @filesize($target);
    $mtime = @filemtime($target);
    
    $info = [
        'file' => $base,
        'size' => $sizeSaved,
        'mtime' => $mtime,
        'mtime_local' => format_local_time_resp($mtime)
    ];
    
    if ($isOverwrite) {
        $info['overwritten'] = true;
        $info['old_size'] = $oldSize;
    }
    
    $uploaded[] = $info;
    
    if ($processedCount % 20 === 0) {
        gc_collect_cycles();
    }
}

unset($f);

$success = count($uploaded) > 0;
respond($success, [
    'uploaded' => $uploaded,
    'failed' => $failed,
    'warnings' => $warnings,
    'message' => $success ? 'Upload selesai.' : 'Tidak ada file berhasil diupload.',
    'summary' => [
        'uploaded_count' => count($uploaded),
        'failed_count' => count($failed),
        'warnings_count' => count($warnings),
        'total_processed' => $processedCount
    ]
]);
?>