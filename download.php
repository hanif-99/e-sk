<?php
include "koneksi.php";
session_start();

if (isset($_POST['password'])) {
    // sanitize filename input — gunakan basename agar tidak ada path traversal
    $raw = $_POST['password'];
    $safe_name = basename($raw);
    // nama file
    $filename = $safe_name . ".pdf";
    $file = __DIR__ . "/assets/dokumen/" . $filename;

    if (file_exists($file) && is_file($file)) {
        // Update status sebelum pengiriman file (alurnya tetap sama)
        $password = mysqli_real_escape_string($conn, $raw);
        $query = "UPDATE users SET status = 's' WHERE password = '$password'";
        @mysqli_query($conn, $query);

        // Kirim header file PDF
        header('Content-Description: File Transfer');
        header('HTTP/1.1 200 OK');
        header('Content-Encoding: identity');
        header("Content-Type: application/pdf");
        header('Content-Disposition: attachment; filename="' . basename($file) . '"');
        header('Expires: 0');
        header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
        header('Pragma: public');
        header('Content-Length: ' . filesize($file));
        // flush dan readfile
        flush();
        readfile($file);
        exit;
    } else {
        // Jika file tidak ditemukan, set pesan di session lalu redirect ke halaman index2.php
        // sehingga toast di pojok kanan atas akan menampilkan pesan error.
        $_SESSION['alert'] = 'Oops... download gagal. File tidak ditemukan. Silakan coba lagi atau hubungi admin.';
        $_SESSION['alert_type'] = 'error';
        header('Location: index2.php');
        exit;
    }
}

// Jika akses tanpa POST password: redirect kembali
header('Location: index2.php');
exit;
?>