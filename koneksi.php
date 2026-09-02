<?php
/**
 * koneksi.php (diperbarui)
 *
 * - Menggunakan mysqli (OO) dengan pengecekan error yang jelas.
 * - Mengatur charset ke utf8mb4.
 * - Menulis error ke error_log tanpa membocorkan kredensial ke client.
 * - Menginisialisasi $conn sebagai mysqli instance untuk kompatibilitas dengan kode yang ada.
 *
 * Catatan:
 * - Simpan file ini di: /var/www/vhosts/ppik.cianjurkab.go.id/public_html/e-sk/koneksi.php
 * - Setelah deployment, jangan tampilkan detail error di production.
 */

$host     = 'localhost';
$user     = 'ppiks_pppk_e-sk';
$password = 'db_SK-PPPK-4ll';
$db       = 'ppiks_db_e-sk';

/**
 * Inisialisasi koneksi jika belum ada.
 * Menggunakan fungsi agar include berkali-kali tidak mengganti koneksi yang sudah ada.
 */
if (!isset($conn) || !($conn instanceof mysqli)) {
    // Aktifkan mysqli exception reporting untuk memudahkan debugging (opsional di dev)
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

    try {
        $conn = new mysqli($host, $user, $password, $db);
        $conn->set_charset('utf8mb4');
    } catch (Throwable $e) {
        // Log detail error ke error log server (aman)
        error_log('koneksi.php: DB connection error: ' . $e->getMessage());

        // Jangan tampilkan detail error sensitif ke user di production.
        // Jika ingin men-debug di lingkungan development, ubah perilaku ini sesuai kebutuhan.
        if (php_sapi_name() === 'cli' || (isset($_SERVER['REMOTE_ADDR']) && $_SERVER['REMOTE_ADDR'] === '127.0.0.1')) {
            // Untuk lingkungan lokal/CLI tampilkan pesan (opsional)
            echo "DB connection error: " . htmlspecialchars($e->getMessage());
        } else {
            http_response_code(500);
            echo "Internal Server Error: cannot connect to database.";
        }
        exit;
    }
}
?>