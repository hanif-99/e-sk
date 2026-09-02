<?php
session_start();
include "koneksi.php";

// Jika belum login, arahkan ke index.php
if (!isset($_SESSION['username'])) {
    $_SESSION['alert'] = 'Anda harus login untuk mengakses halaman ini.';
    $_SESSION['alert_type'] = 'error';
    header('Location: index.php');
    exit;
}

// Ambil flash message jika ada
$flash_message = '';
$flash_type = '';
if (!empty($_SESSION['alert'])) {
    $flash_message = $_SESSION['alert'];
    $flash_type = !empty($_SESSION['alert_type']) ? $_SESSION['alert_type'] : 'info';
    unset($_SESSION['alert'], $_SESSION['alert_type']);
}

// Cek status user
$password = isset($_SESSION['password']) ? $_SESSION['password'] : '';
$showButton = false;
$skp_blocking_message = '';
$skp_required = false;
$user_status = '';

if ($password !== '') {
    $pw_safe = mysqli_real_escape_string($conn, $password);
    $q = mysqli_query($conn, "SELECT status, skp_required, skp_message FROM users WHERE password = '$pw_safe' LIMIT 1");
    if ($q && mysqli_num_rows($q) > 0) {
        $d = mysqli_fetch_assoc($q);
        $user_status = $d['status'];
        if ($d['status'] !== 's') {
            // CEK SKP USER
            if ($d['skp_required']) {
                $skp_required = true;
                $skp_blocking_message = $d['skp_message'] ?? "Anda belum menyelesaikan SKP Tahun 2025. Segera lengkapi seluruh tahapan laporan tersebut agar fitur unduh Surat Keputusan (SK) dapat diaktifkan.";
            } else {
                $showButton = true;
            }
        }
    }
}
?>
<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width,initial-scale=1" />
  <title>E-SK</title>
  <link rel="icon" type="image/x-icon" href="img/favicon.ico">
  <style>
    :root{
      --bg-img-url: url('img/background.jpg');
      --accent-1: #2b64ff;
      --accent-2: #14c9b7;
      --muted: #6b7280;
      --card-radius: 14px;
      --glass-shadow: 0 18px 40px rgba(2,6,23,0.12);
      --max-width: 960px;
      --white-trans: rgba(255,255,255,0.86);
      --warning-color: #ef4444;
      --success-color: #10b981;
      --info-color: #0ea5e9;
    }

    *{box-sizing:border-box;margin:0;padding:0}
    html,body{height:100%;font-family:Inter, "Segoe UI", Roboto, Arial, sans-serif;-webkit-font-smoothing:antialiased;}
    body{
      min-height:100vh;
      color:#0f172a;
      background:#f3f4f6;
      position:relative;
    }

    .bg {
      position:fixed;
      inset:0;
      background-image: var(--bg-img-url);
      background-size:cover;
      background-position:center;
      filter: saturate(72%) brightness(52%) contrast(95%);
      z-index:-30;
    }
    .bg::after{
      content:"";
      position:absolute;
      inset:0;
      background: rgba(8,12,20,0.34);
    }

    /* Container */
    .page {
      max-width: var(--max-width);
      margin: 36px auto;
      padding: 0 20px;
      position:relative;
    }

    .logout-btn {
      position: fixed;
      top: 18px;
      right: 18px;
      z-index: 80;
      display:inline-flex;
      align-items:center;
      gap:8px;
      background: linear-gradient(180deg, #ffffff, #fbfdff);
      color:#0f172a;
      border-radius: 12px;
      padding:10px 14px;
      font-weight:800;
      box-shadow: 0 8px 28px rgba(3,10,35,0.12);
      border: 1px solid rgba(15,23,42,0.06);
      text-decoration:none;
      transition: all .2s ease;
      font-size: 14px;
    }
    .logout-btn:hover{ 
      transform: translateY(-3px); 
      box-shadow: 0 12px 32px rgba(3,10,35,0.16);
    }

    /* Header / Hero */
    .hero {
      background: linear-gradient(90deg, rgba(28,61,106,1) 0%, rgba(35,113,214,1) 55%, rgba(21,194,168,1) 100%);
      color:#fff;
      border-radius: 18px;
      padding:42px 28px;
      box-shadow: var(--glass-shadow);
      text-align:center;
    }
    .hero h2{ font-size:34px; font-weight:900; letter-spacing:0.4px; margin-bottom:12px; }
    .hero p{ margin:0; font-weight:700; font-size:18px; opacity:0.98; text-transform:uppercase; letter-spacing:0.8px; }

    .card {
      margin-top:22px;
      background: linear-gradient(180deg, rgba(255,255,255,0.94), rgba(255,255,255,0.88));
      border-radius: 18px;
      padding:36px;
      box-shadow: 0 18px 40px rgba(6,18,38,0.06);
      display:flex;
      flex-direction:column;
      align-items:center;
      position:relative;
    }
    .welcome { font-weight:900; font-size:18px; color:#24303f; margin-bottom:20px; text-align:center; }

    .btn-download {
      display:inline-flex;
      align-items:center;
      gap:12px;
      background: linear-gradient(90deg,var(--accent-1), var(--accent-2));
      color:white;
      padding:14px 28px;
      border-radius: 14px;
      font-weight:900;
      font-size:15px;
      border:0;
      cursor:pointer;
      box-shadow: 0 20px 46px rgba(34,104,255,0.14), inset 0 -6px 24px rgba(255,255,255,0.06);
      transition: transform .12s ease, box-shadow .12s ease, opacity .12s ease;
    }
    .btn-download:active{ transform: translateY(1px); }
    .btn-download[disabled]{ opacity:.56; cursor:not-allowed; }
    .btn-download:hover:not([disabled]) {
      transform: translateY(-2px);
      box-shadow: 0 24px 52px rgba(34,104,255,0.18), inset 0 -6px 24px rgba(255,255,255,0.08);
    }

    .download-card {
      display:flex;
      align-items:flex-start;
      gap:20px;
      background: linear-gradient(180deg, rgba(255,255,255,0.95), rgba(245,246,248,0.7));
      border-radius: 12px;
      padding:24px 28px;
      box-shadow: 0 10px 30px rgba(6,18,38,0.08);
      border-left: 6px solid rgba(43,100,255,0.12);
      width: 100%;
      max-width:700px;
    }
    .download-card .icon {
      width:64px;
      height:64px;
      border-radius:12px;
      background: linear-gradient(90deg,var(--accent-1), var(--accent-2));
      display:flex;align-items:center;justify-content:center;color:white;font-weight:900;font-size:28px;
      box-shadow: 0 8px 28px rgba(43,100,255,0.12);
      flex-shrink:0;
    }
    .download-card .content {
      text-align:left;
      flex:1;
    }
    .download-card .title {
      font-size:18px; font-weight:900; color:#0f172a; margin-bottom:8px;
    }
    .download-card .desc {
      font-size:14px; color:var(--muted); font-weight:600; line-height:1.6;
    }

    /* SKP Blocking Card - Enhanced */
    .download-card.skp-blocked {
      border-left-color: var(--warning-color);
      background: linear-gradient(180deg, rgba(239,68,68,0.03), rgba(239,68,68,0.08));
    }

    .download-card.skp-blocked .icon {
      background: linear-gradient(90deg, #ef4444, #dc2626);
      box-shadow: 0 8px 28px rgba(239,68,68,0.2);
    }

    .download-card.skp-blocked .title {
      color: #991b1b;
    }

    .download-card.skp-blocked .desc {
      color: #7f1d1d;
      font-weight: 600;
    }

    /* SKP Steps Card */
    .skp-steps-card {
      margin-top: 24px;
      background: linear-gradient(180deg, rgba(59,130,246,0.05), rgba(59,130,246,0.02));
      border-radius: 12px;
      padding: 20px 24px;
      border: 1px solid rgba(59,130,246,0.1);
      border-left: 4px solid #3b82f6;
    }

    .skp-steps-card .subtitle {
      font-size: 13px;
      font-weight: 700;
      color: #1e40af;
      text-transform: uppercase;
      margin-bottom: 14px;
      letter-spacing: 0.5px;
    }

    .skp-steps-card .steps-list {
      display: flex;
      flex-direction: column;
      gap: 10px;
    }

    .skp-steps-card .step-item {
      display: flex;
      gap: 12px;
      align-items: flex-start;
      font-size: 13px;
      color: #1e3a8a;
      font-weight: 600;
    }

    .skp-steps-card .step-item::before {
      content: '';
      display: inline-block;
      width: 20px;
      height: 20px;
      border-radius: 50%;
      background: #3b82f6;
      color: white;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 12px;
      font-weight: 700;
      flex-shrink: 0;
      margin-top: 2px;
    }

    .skp-steps-card .step-item:nth-child(1)::before { content: '1'; }
    .skp-steps-card .step-item:nth-child(2)::before { content: '2'; }
    .skp-steps-card .step-item:nth-child(3)::before { content: '3'; }
    .skp-steps-card .step-item:nth-child(4)::before { content: '4'; }

    /* Success/Already Downloaded Card */
    .download-card.success {
      border-left-color: var(--success-color);
      background: linear-gradient(180deg, rgba(16,185,129,0.03), rgba(16,185,129,0.08));
    }

    .download-card.success .icon {
      background: linear-gradient(90deg, var(--success-color), #059669);
      box-shadow: 0 8px 28px rgba(16,185,129,0.2);
    }

    .download-card.success .title {
      color: #065f46;
    }

    .download-card.success .desc {
      color: #047857;
    }

    /* Toast container */
    .toast-wrap{
      position: fixed;
      top: 18px;
      right: 110px;
      z-index: 79;
      display:flex;
      flex-direction:column;
      gap:10px;
      align-items:flex-end;
    }
    .toast {
      min-width:260px; max-width:420px; padding:14px 16px; border-radius:10px; color:#fff; font-weight:700;
      box-shadow: 0 12px 30px rgba(3,10,35,0.12); display:flex; gap:12px; align-items:center; justify-content:space-between;
    }
    .toast.info{ background: linear-gradient(90deg,var(--info-color),#0284c7); }
    .toast.error{ background: linear-gradient(90deg,var(--warning-color),#dc2626); }
    .toast.success{ background: linear-gradient(90deg,var(--success-color),#059669); }
    .toast .txt{ flex:1; font-size:14px; line-height:1.4; }
    .toast .close{ background:none; border:0; color:rgba(255,255,255,0.95); font-weight:800; font-size:18px; cursor:pointer; padding:0 4px; }

    @media (max-width:820px){
      .page{ padding:12px; margin:20px auto; }
      .hero h2{ font-size:22px; }
      .hero p{ font-size:14px; }
      .card{ padding:20px; }
      .toast-wrap{ right: 12px; top: 72px; }
      .logout-btn{ top:12px; right:12px; padding:8px 10px; font-size:13px; }
      .download-card { 
        padding:18px 20px; 
        gap:16px;
        flex-direction: column;
        align-items: center;
        text-align: center;
      }
      .download-card .icon { width:56px; height:56px; font-size:24px; border-radius:10px; }
      .download-card .content { text-align: center; }
      .skp-steps-card { padding: 16px 18px; }
    }
  </style>
</head>
<body>
  <div class="bg" aria-hidden="true"></div>

  <!-- Logout button (top-right) -->
  <a href="logout.php" class="logout-btn" role="button" aria-label="Keluar">Keluar</a>

  <!-- Toast container (server messages) -->
  <div class="toast-wrap" id="toastWrap" aria-live="polite" aria-atomic="true">
    <?php if (!empty($flash_message)): ?>
      <div id="serverToast" class="toast <?= htmlspecialchars($flash_type) ?>">
        <div class="txt"><?= htmlspecialchars($flash_message) ?></div>
        <button class="close" onclick="dismissToast('serverToast')" aria-label="Tutup notifikasi">&times;</button>
      </div>
    <?php endif; ?>
  </div>

  <main class="page" role="main">
    <header class="hero" role="banner" aria-label="Header Dokumen SK PPPK">
      <h2>Dokumen Surat Keputusan PPPK</h2>
      <p class="sub"><?= htmlspecialchars($_SESSION['name'] ?? '') ?></p>
    </header>

    <section class="card" aria-labelledby="mainTitle" style="margin-bottom:60px;">

      <div id="downloadArea" style="width:100%;display:flex;justify-content:center;align-items:center;flex-direction:column;">
        <?php if ($showButton): ?>
          <div style="width:100%;display:flex;justify-content:center;flex-direction:column;align-items:center;">
            <button id="downloadBtn" class="btn-download" type="button" aria-label="Download SK">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" style="transform:translateY(1px);"><path d="M12 3v12" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/><path d="M8 11l4 4 4-4" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/><path d="M21 21H3" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
              Klik disini untuk download dokumen
            </button>
            <div class="download-card success" style="margin-top:24px;flex-direction:column;text-align:center;align-items:center;border-left:none;border-top:4px solid var(--success-color);max-width:100%;">
              <div class="content">
                <div class="desc" style="font-size:14px;">Dokumen Anda telah disiapkan dan siap diunduh. Klik tombol di atas untuk memulai.</div>
              </div>
            </div>
          </div>
        <?php elseif ($skp_required): ?>
          <div style="width:100%;display:flex;justify-content:center;flex-direction:column;align-items:center;">
            <div id="skpBlockWrapper" class="download-card skp-blocked" role="alert" aria-live="polite">
              <div class="icon">⚠️</div>
              <div class="content">
                <div class="title">Belum Bisa Download</div>
                <div class="desc"><?= htmlspecialchars($skp_blocking_message) ?></div>
              </div>
            </div>
          </div>
        <?php else: ?>
          <div id="alreadyWrapper" class="download-card success" role="status" aria-live="polite" style="flex-direction:column;text-align:center;align-items:center;border-left:none;border-top:4px solid var(--success-color);max-width:100%;">
            <div class="icon">✓</div>
            <div class="content">
              <div class="title">Dokumen Telah Diunduh</div>
              <div class="desc">Terima kasih. Dokumen Surat Keputusan Anda telah berhasil diunduh. Hubungi administrator jika perlu bantuan lebih lanjut atau ingin mengunduh kembali.</div>
            </div>
          </div>
        <?php endif; ?>
      </div>
    </section>
  </main>

  <script>
    // Dismiss toast helper
    function dismissToast(id){
      const el = document.getElementById(id);
      if(!el) return;
      el.style.transition = 'opacity 160ms ease, transform 160ms ease';
      el.style.opacity = '0';
      el.style.transform = 'translateY(-8px)';
      setTimeout(()=> el.remove(), 180);
    }

    // Auto-dismiss server toast
    (function(){
      const t = document.getElementById('serverToast');
      if(t) setTimeout(()=> dismissToast('serverToast'), 5200);
    })();

    // Ensure we have the password value from PHP safely
    const userPassword = <?= json_encode($password) ?>;

    // Helper to show stylish "already downloaded" card client-side
    function showDownloadedCard() {
      const area = document.getElementById('downloadArea');
      if(!area) return;
      area.innerHTML = `
        <div id="alreadyWrapper" class="download-card success" role="status" aria-live="polite" style="flex-direction:column;text-align:center;align-items:center;border-left:none;border-top:4px solid var(--success-color);max-width:100%;">
          <div class="icon">✓</div>
          <div class="content">
            <div class="title">Dokumen Telah Diunduh</div>
            <div class="desc">Terima kasih. Dokumen Surat Keputusan Anda telah berhasil diunduh. Hubungi administrator jika perlu bantuan lebih lanjut atau ingin mengunduh kembali.</div>
          </div>
        </div>
      `;
    }

    // Programmatic submit to open download in new tab (POST) and then reload once.
    (function(){
      const btn = document.getElementById('downloadBtn');
      if(!btn) return;

      btn.addEventListener('click', function(e){
        // Build temporary form (POST) and submit to new tab — this is user-initiated so popup blockers won't block
        const tempForm = document.createElement('form');
        tempForm.method = 'POST';
        tempForm.action = 'download.php';
        tempForm.target = '_self';
        tempForm.style.display = 'none';

        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = 'password';
        input.value = userPassword || '';
        tempForm.appendChild(input);

        document.body.appendChild(tempForm);

        // Immediately show client-side downloaded card for best UX
        showDownloadedCard();

        // Submit form (will open new tab and start download)
        try {
          tempForm.submit();
        } catch(err) {
          // fallback: open in new window with query param (not ideal but fallback)
          const fallbackUrl = 'download.php?password=' + encodeURIComponent(userPassword || '');
          window.open(fallbackUrl, '_self');
        }

        // Remove temp form
        setTimeout(()=> tempForm.remove(), 500);

        // Wait enough time for server-side update (download.php updates DB),
        // then reload the current page once to reflect server-side status.
        // Use a slightly longer delay for reliability.
        setTimeout(function(){
          // Use location.replace with same path to avoid adding entry in history
          try {
            window.location.replace(window.location.pathname + window.location.search);
          } catch(e) {
            window.location.reload();
          }
        }, 1400);
      });
    })();
  </script>
</body>
</html>