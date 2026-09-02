<?php

require('koneksi.php');
session_start();

$error = '';
$validate = '';
$flash_message = '';
$flash_type = ''; // 'error' | 'info' | 'success'

function tampilkanAlert($pesan, $type = 'error') {
    global $flash_message, $flash_type;
    $flash_message = $pesan;
    $flash_type = $type;
}

// Jika session sudah ada, arahkan berdasarkan role yang tersimpan di session
if (isset($_SESSION['username'])) {
    if (!empty($_SESSION['is_admin']) && $_SESSION['is_admin'] === true) {
        header('Location: admin.php');
        exit;
    } else {
        header('Location: index2.php');
        exit;
    }
}

//mengecek apakah form disubmit atau tidak
if ( isset($_POST['submit']) ){

    // ambil input
    $username = trim($_POST['username'] ?? '');
    $password = trim($_POST['password'] ?? '');

    // cek kosong
    if ($username === '' || $password === '') {
        $uEmpty = $username === '';
        $pEmpty = $password === '';
        if ($uEmpty && $pEmpty) {
            tampilkanAlert('Silakan masukkan username dan password Anda.', 'info');
        } elseif ($uEmpty) {
            tampilkanAlert('Silakan masukkan username.', 'info');
        } else {
            tampilkanAlert('Silakan masukkan password.', 'info');
        }
    } else {
        // gunakan prepared statement untuk keamanan
        if ($stmt = mysqli_prepare($conn, "SELECT id, name, tahun FROM users WHERE username = ? AND password = ? LIMIT 1")) {
            mysqli_stmt_bind_param($stmt, "ss", $username, $password);
            mysqli_stmt_execute($stmt);
            $res = mysqli_stmt_get_result($stmt);
            if ($res && mysqli_num_rows($res) > 0) {
                $row = mysqli_fetch_assoc($res);
                $user_id = (int)$row['id'];
                $name = $row['name'];
                $tahun_user = (int)($row['tahun'] ?? 0);
                
                // Tutup statement user query
                mysqli_stmt_close($stmt);

                // ===== CEK TAHUN AKTIF =====
                $tahun_aktif = true; // default aktif
                
                if ($tahun_user > 0) {
                    try {
                        $stmt_tahun = $conn->prepare("SELECT status FROM tahun_aktif WHERE tahun = ? LIMIT 1");
                        if ($stmt_tahun) {
                            $stmt_tahun->bind_param('i', $tahun_user);
                            $stmt_tahun->execute();
                            $res_tahun = $stmt_tahun->get_result();
                            
                            if ($res_tahun && $res_tahun->num_rows > 0) {
                                $row_tahun = $res_tahun->fetch_assoc();
                                $tahun_aktif = ($row_tahun['status'] === 'aktif');
                            } else {
                                // Tahun tidak ditemukan di tabel, default aktif
                                $tahun_aktif = true;
                            }
                            $stmt_tahun->close();
                        }
                    } catch (Throwable $e) {
                        error_log('Login: Error cek tahun_aktif: ' . $e->getMessage());
                        $tahun_aktif = true; // default aktif jika ada error
                    }
                }

                // Jika tahun nonaktif, tolak login
                if (!$tahun_aktif) {
                    tampilkanAlert('Tahun angkatan Anda (' . $tahun_user . ') sedang nonaktif. Hubungi administrator untuk informasi lebih lanjut.', 'error');
                } else {
                    // Tahun aktif, lanjutkan login
                    // set session dasar
                    $_SESSION['user_id'] = $user_id;
                    $_SESSION['name'] = $name;
                    $_SESSION['username'] = $username;
                    $_SESSION['password'] = $password; // sesuai struktur lama Anda (pertimbangkan untuk menghapus ini di masa depan)

                    // cek apakah user ini punya role 'admin' (tabel roles & user_roles)
                    $is_admin = false;
                    if ($stmt2 = mysqli_prepare($conn, "SELECT 1 FROM user_roles ur JOIN roles r ON ur.role_id = r.id WHERE ur.user_id = ? AND r.name = 'admin' LIMIT 1")) {
                        mysqli_stmt_bind_param($stmt2, "i", $user_id);
                        mysqli_stmt_execute($stmt2);
                        mysqli_stmt_store_result($stmt2);
                        if (mysqli_stmt_num_rows($stmt2) > 0) {
                            $is_admin = true;
                        }
                        mysqli_stmt_close($stmt2);
                    }
                    // simpan flag role di session
                    $_SESSION['is_admin'] = $is_admin;

                    // redirect berdasarkan role
                    if ($is_admin) {
                        header('Location: admin.php');
                        exit;
                    } else {
                        header('Location: index2.php');
                        exit;
                    }
                }

            } else {
                tampilkanAlert('Username atau password tidak cocok. Periksa kembali kredensial Anda.', 'error');
                mysqli_stmt_close($stmt);
            }
        } else {
            // Jika gagal prepare, tampilkan error sederhana
            tampilkanAlert('Terjadi kesalahan pada server. Coba lagi nanti.', 'error');
        }
    }
}

?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0"/>
    <title>E-SK</title>
    <link rel="icon" type="image/x-icon" href="/img/favicon.ico">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css"/>

    <style>
        :root{
            --card-bg: rgba(246,247,249,0.98);
            --card-blur: 12px;
            --primary-1: #1e66ff;
            --primary-2: #1049d6;
            --muted: #6b7280;
            --input-bg: #ffffff;
            --shadow: 0 18px 40px rgba(2,6,23,0.28);
            --radius-lg: 14px;
        }

        *{box-sizing:border-box}
        html,body{height:100%}
        body{
            margin:0;
            font-family: Inter, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            color:#0f172a;
            -webkit-font-smoothing:antialiased;
            -moz-osx-font-smoothing:grayscale;
            background-color:#0b1220;
        }

        .bg{
            position:fixed;
            inset:0;
            background-image: url('img/background.jpg');
            background-size: cover;
            background-position: center center;
            filter: saturate(60%) brightness(55%) contrast(85%);
            z-index:-2;
        }

        .overlay{
            position:fixed;
            inset:0;
            background: rgba(10,22,35,0.48);
            z-index:-1;
            backdrop-filter: none;
        }

        .center-wrap{
            min-height:100vh;
            display:flex;
            align-items:center;
            justify-content:center;
            padding:32px;
        }

        .card{
			width:100%;
			max-width: 480px;
			background: var(--card-bg);
			border-radius:14px;
			padding:28px;
			box-shadow: 0 18px 40px rgba(2,6,23,0.36);
			border: 1px solid rgba(2,6,23,0.06);
			backdrop-filter: blur(6px) saturate(120%);
		}

        .card-header{
            margin-bottom:12px;
            display:flex;
            align-items:center;
            gap:12px;
        }
        .brand{
            width:42px;
            height:42px;
            border-radius:10px;
            background: linear-gradient(135deg, var(--primary-1), var(--primary-2));
            display:flex;
            align-items:center;
            justify-content:center;
            color:white;
            font-weight:700;
            box-shadow: 0 6px 18px rgba(26, 115, 255, 0.12);
        }

        /* Form fields */
        .form{
            margin-top:6px;
        }

        .field{
            margin-bottom:16px;
        }

        .label{
            display:block;
            font-size:16px; /* diperbesar */
            font-weight:560;
            color:#24303f;
            margin-bottom:10px;
        }

        /* Input group with icon */
        .input-group{
            display:flex;
            align-items:center;
            gap:12px;
            background: var(--input-bg);
            border-radius:10px;
            padding:10px 12px;
            border:1px solid rgba(15,23,42,0.06);
            height:48px;
        }
        .input-left{
            width:44px;
            height:36px;
            border-radius:8px;
            display:flex;
            align-items:center;
            justify-content:center;
            background: #f3f6f8;
            color: #475569;
            flex-shrink:0;
            border:1px solid rgba(15,23,42,0.04);
        }

        input[type="text"],
        input[type="password"]{
            border:0;
            outline:0;
            font-size:15.5px; /* sedikit lebih besar */
            padding:6px 6px;
            background:transparent;
            width:100%;
            color:#0f172a;
        }

        /* fokus style */
        .input-group:focus-within{
            box-shadow: 0 6px 18px rgba(14,86,255,0.08);
            border-color: rgba(14,86,255,0.24);
        }

        /* Password row includes button lihat */
        .password-row{
            display:flex;
            gap:10px;
            align-items:center;
        }
        .lihat-btn{
            background:#fff;
            border:1px solid rgba(15,23,42,0.08);
            padding:8px 12px;
            border-radius:8px;
            cursor:pointer;
            font-weight:700;
            color:#0f172a;
            height:40px;
            min-width:64px;
            box-shadow:none;
        }

        /* Submit button */
        .btn-primary{
            display:block;
            width:100%;
            padding:12px 14px;
            border-radius:10px;
            border:0;
            color:white;
            font-weight:800;
            font-size:16px; 
            cursor:pointer;
            margin-top:10px;
            background: linear-gradient(90deg, var(--primary-1), var(--primary-2));
            box-shadow: 0 8px 20px rgba(16,73,214,0.24);
        }

        .btn-primary:active{ transform: translateY(1px); }

        .footer-note{
            text-align:center;
            margin-top:14px;
            font-size:14px;
            color:#6b7280;
        }

        .toast-wrap{
            position: fixed;
            top: 20px;
            right: 20px;
            z-index: 9999;
            display: flex;
            flex-direction: column;
            gap: 10px;
            align-items: flex-end;
        }
        .toast {
            display:flex;
            align-items:center;
            gap:10px;
            min-width: 260px;
            max-width: 360px;
            padding: 12px 14px;
            border-radius: 10px;
            box-shadow: 0 8px 24px rgba(2,6,23,0.24);
            color: white;
            font-weight:600;
            animation: slideIn 240ms ease;
        }
        .toast.error { background: linear-gradient(90deg,#ef4444,#dc2626); }
        .toast.info  { background: linear-gradient(90deg,#0ea5e9,#0284c7); }
        .toast.success { background: linear-gradient(90deg,#10b981,#059669); }
        .toast .msg { flex:1; font-weight:600; font-size:14px; color: #fff; }
        .toast button.close-toast {
            background: transparent;
            border: none;
            color: rgba(255,255,255,0.9);
            font-size: 18px;
            cursor: pointer;
            padding: 4px 8px;
            line-height:1;
        }
        @keyframes slideIn {
            from { transform: translateY(-8px); opacity:0 }
            to   { transform: translateY(0); opacity:1 }
        }

        /* responsive small */
        @media (max-width:480px){
            .card{ padding:18px; width: 92%; }
            .brand{ width:40px;height:40px;border-radius:8px}
            .card-title{ font-size:16px }
            .toast { min-width: 200px; max-width: 92vw; }
        }
    </style>
</head>
<body>
    <div class="bg" aria-hidden="true"></div>
    <div class="overlay" aria-hidden="true"></div>

    <!-- Toast container -->
    <div class="toast-wrap" aria-live="polite" aria-atomic="true">
        <?php if(!empty($flash_message)) : ?>
            <div id="toast" class="toast <?= htmlspecialchars($flash_type) ?>" role="status">
                <div class="msg"><?= htmlspecialchars($flash_message) ?></div>
                <button class="close-toast" id="toastClose" aria-label="Tutup notifikasi">&times;</button>
            </div>
        <?php endif; ?>
    </div>

    <div class="center-wrap">
        <div class="card" role="main" aria-labelledby="loginTitle">

            <form class="form" action="index.php" method="POST" novalidate>
                <?php if($error != ''){ ?>
                    <div style="margin-bottom:12px; padding:10px; border-radius:8px; background:#fff3f2; color:#7f1d1d; border:1px solid rgba(125, 28, 28, 0.08)"><?= $error; ?></div>
                <?php } ?>

                <div class="field">
                    <label class="label" for="username">Username</label>
                    <div class="input-group" aria-hidden="false">
                        <div class="input-left"><i class="fa-solid fa-user"></i></div>
                        <input id="username" name="username" type="text" placeholder="Masukkan NIK" required autofocus />
                    </div>
                </div>

                <div class="field">
                    <label class="label" for="InputPassword">Password</label>
                    <div class="password-row">
                        <div style="flex:1;">
                            <div class="input-group">
                                <div class="input-left"><i class="fa-solid fa-key"></i></div>
                                <input id="InputPassword" name="password" type="password" placeholder="Masukkan NIP" required />
                            </div>
                        </div>
                        <div>
                            <button type="button" class="lihat-btn" id="togglePwd" aria-pressed="false">Lihat</button>
                        </div>
                    </div>
                    <?php if($validate != '') { ?>
                        <div style="margin-top:8px; color:#b91c1c; font-size:13px;"><?= $validate; ?></div>
                    <?php } ?>
                </div>

                <button type="submit" name="submit" class="btn-primary">Masuk</button>

                <div class="footer-note">© 2026 - Hak Cipta Dilindungi.</div>
            </form>
        </div>
    </div>

    <script>
        // Toggle visibility password
        (function(){
            const btn = document.getElementById('togglePwd');
            const pwd = document.getElementById('InputPassword');

            if (btn && pwd) {
                btn.addEventListener('click', function(){
                    const isPassword = pwd.type === 'password';
                    pwd.type = isPassword ? 'text' : 'password';
                    btn.textContent = isPassword ? 'Sembunyikan' : 'Lihat';
                    btn.setAttribute('aria-pressed', isPassword ? 'true' : 'false');
                });

                // allow Enter to submit when pressing enter in password
                pwd.addEventListener('keyup', function(e){
                    if(e.key === 'Enter'){
                        // The form will submit normally
                    }
                });
            }

            // Toast behavior: auto-hide and close button
            const toast = document.getElementById('toast');
            const toastClose = document.getElementById('toastClose');
            if (toast) {
                // Auto hide after 10 seconds
                const timeout = setTimeout(() => {
                    toast.style.transition = 'opacity 500ms ease, transform 500ms ease';
                    toast.style.opacity = '0';
                    toast.style.transform = 'translateY(-6px)';
                    setTimeout(() => {
                        if (toast && toast.parentNode) toast.parentNode.removeChild(toast);
                    }, 220);
                }, 4000);

                // Close button
                if (toastClose) {
                    toastClose.addEventListener('click', function(){
                        clearTimeout(timeout);
                        if (toast && toast.parentNode) toast.parentNode.removeChild(toast);
                    });
                }
            }
        })();
    </script>
</body>
</html>