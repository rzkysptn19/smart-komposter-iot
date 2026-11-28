<?php
require_once __DIR__ . '/includes/csrf.php';
startSecureSession();
if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

// Security headers
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; style-src 'self' 'unsafe-inline'; img-src 'self' data:; connect-src 'self' http://192.168.4.1;");
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/csrf.php';
initializeApplicationSchema($pdo);

try { $pdo->exec("SET time_zone = '+08:00'"); } catch (Throwable $e) {}

$process = getDisplayCompostProcess($pdo);
$ageDays = getCompostAgeDays($process);
$isProcessActive = $process !== null && ($process['status'] ?? '') === 'aktif';
$latestCheck = getLatestMaturityCheck($pdo, $process ? (int) $process['id_process'] : null);
$checkScore = $latestCheck ? (int) $latestCheck['score'] : 0;
$csrfToken = generateCsrfToken();

$maturityCards = [
    1 => [
        'name' => 'warna_gelap',
        'title' => 'Warna Cokelat Tua / Kehitaman',
        'desc' => 'Media sudah berubah warna gelap merata menyerupai tanah humus, bukan hijau segar.',
        'sample' => 'Warna Gelap'
    ],
    2 => [
        'name' => 'bau_tanah',
        'title' => 'Bau Segar Seperti Tanah Hutan',
        'desc' => 'Tidak berbau busuk, tidak menyengat amonia, dan tidak beraroma asam fermentasi.',
        'sample' => 'Aroma Tanah'
    ],
    3 => [
        'name' => 'tekstur_gembur',
        'title' => 'Tekstur Gembur & Remah',
        'desc' => 'Mudah hancur saat digenggam dan diremas, tidak menggumpal padat liat atau becek.',
        'sample' => 'Tekstur Gembur'
    ],
    4 => [
        'name' => 'suhu_tidak_panas',
        'title' => 'Suhu Tidak Terasa Panas (&lt; 35°C)',
        'desc' => 'Suhu media kompos sudah stabil turun dan mendekati suhu udara lingkungan sekitar.',
        'sample' => 'Suhu Dingin'
    ],
    5 => [
        'name' => 'bahan_sulit_dikenali',
        'title' => 'Bahan Awal Sulit Dikenali',
        'desc' => 'Bentuk potongan sayuran atau daun awal sudah hancur terdekomposisi sempurna.',
        'sample' => 'Bahan Hancur'
    ],
    6 => [
        'name' => 'tidak_berlendir',
        'title' => 'Tidak Berlendir & Tidak Berminyak',
        'desc' => 'Permukaan materi tidak licin saat disentuh dan tidak meninggalkan cairan lendir di tangan.',
        'sample' => 'Bebas Lendir'
    ],
];
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=5.0">
    <title>Uji Kematangan Kompos - Smart Komposter</title>

    <!-- PWA (Progressive Web App) Support -->
    <link rel="manifest" href="manifest.json">
    <meta name="theme-color" content="#059669">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="Smart Komposter">
    <link rel="apple-touch-icon" href="assets/img/apple-touch-icon.png">

    <link rel="stylesheet" href="assets/css/style.css?v=<?= filemtime(__DIR__ . '/assets/css/style.css') ?>">
</head>
<body>
    <aside class="sidebar">
        <div class="brand-box">
            <div class="brand-icon">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M12 2L2 7l10 5 10-5-10-5zM2 17l10 5 10-5M2 12l10 5 10-5"/>
                </svg>
            </div>
            <div class="brand-text">
                <h2>Smart Komposter</h2>
                <span>Sistem Tertutup IoT</span>
            </div>
        </div>
        <nav class="nav-menu">
            <a class="nav-item" href="index.php">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/></svg>
                <span>Monitoring &amp; Kontrol</span>
            </a>
            <a class="nav-item" href="tahapan.php">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg>
                <span>8 Tahap Kompos</span>
            </a>
            <a class="nav-item active" href="kematangan.php">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
                <span>Uji Kematangan</span>
            </a>
            <a class="nav-item" href="histori.php">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                <span>Histori Data</span>
            </a>
            <a class="nav-item nav-wifi-desktop" href="wifi.php">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.55a11 11 0 0 1 14.08 0"/><path d="M1.42 9a16 16 0 0 1 21.16 0"/><path d="M8.53 16.11a6 6 0 0 1 6.95 0"/><line x1="12" y1="20" x2="12.01" y2="20"/></svg>
                <span>Koneksi Wi-Fi</span>
            </a>
            <a class="nav-item" href="ganti_password.php">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                <span>Ganti Sandi</span>
            </a>
            <a class="nav-item nav-logout" href="logout.php">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
                <span>Keluar Akun</span>
            </a>
        </nav>
    </aside>

    <main class="main-content">
        <!-- Header Bar Khusus Tampilan Ponsel (Mobile Header) -->
        <div class="mobile-header-bar">
            <div class="mobile-brand">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 2L2 7l10 5 10-5-10-5zM2 17l10 5 10-5M2 12l10 5 10-5"/></svg>
                <span>Smart Komposter</span>
            </div>
            <div class="mobile-header-actions">
                <a href="wifi.php" class="mobile-wifi-btn" title="Pengaturan Wi-Fi Alat">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.55a11 11 0 0 1 14.08 0"/><path d="M8.53 16.11a6 6 0 0 1 6.95 0"/><line x1="12" y1="20" x2="12.01" y2="20"/></svg>
                    <span>Wi-Fi</span>
                </a>
                <a href="logout.php" class="mobile-logout-btn" title="Keluar Akun">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
                    <span>Keluar</span>
                </a>
            </div>
        </div>

        <header class="topbar">
            <div>
                <span class="eyebrow">Standar Uji Fisik SNI 19-7030-2004</span>
                <h1>Panduan &amp; Checklist Kematangan Kompos</h1>
                <p class="muted section-subtitle">Verifikasi fisik kualitas kompos sebelum dipanen. Evaluasi ini dianjurkan setelah umur proses mencapai minimal 21 hari.</p>
            </div>
            <div class="last-update">
                <span class="last-update-title">Umur Kompos Saat Ini</span>
                <strong><?= $isProcessActive ? (int)$ageDays . ' Hari' : '0 Hari (Belum Dimulai)' ?></strong>
                <small class="connection-age">
                    <?php if (!$isProcessActive): ?>
                        Mulai siklus terlebih dahulu; uji kematangan dilakukan minimal hari ke-21
                    <?php elseif ($ageDays >= 21): ?>
                        Memenuhi syarat umur uji (&ge; 21 hari)
                    <?php else: ?>
                        Tunggu hingga minimal 21 hari sebelum panen
                    <?php endif; ?>
                </small>
            </div>
        </header>

        <!-- SECTION PANDUAN & CHECKLIST KEMATANGAN KOMPOS -->
        <section class="card maturity-guide-card" id="maturityChecklist">
            <div class="section-title maturity-title-row">
                <div>
                    <h2>Checklist 6 Indikator Kematangan Fisik</h2>
                    <p class="muted section-subtitle">Amati sampel kompos dari pintu akrilik Ruang 2, lalu cocokkan dengan 6 kriteria fisik di bawah ini.</p>
                </div>
                <span class="badge warning">Verifikasi Fisik</span>
            </div>

            <?php if ($latestCheck): ?>
                <div class="latest-check-result">
                    <strong>Hasil Verifikasi Terakhir: <?= htmlspecialchars($latestCheck['hasil']) ?></strong>
                    <span>Skor <?= (int)$latestCheck['score'] ?>/6 • Diperiksa pada <?= htmlspecialchars(formatDateTimeReadable($latestCheck['created_at'])) ?> WITA</span>
                </div>
            <?php endif; ?>

            <form id="maturityForm" class="maturity-wireframe-form">
                <div class="maturity-checklist-grid">
                    <?php
                    foreach ($maturityCards as $mIdx => $mCard):
                        $matImg = getMaturityImagePath($mIdx);
                    ?>
                        <label class="maturity-check-card">
                            <?php if ($matImg): ?>
                                <div class="sample-image-box">
                                    <img src="<?= htmlspecialchars($matImg) ?>" alt="<?= htmlspecialchars($mCard['sample']) ?>" class="sample-real-image" width="320" height="240" loading="lazy">
                                </div>
                            <?php else: ?>
                                <div class="wireframe-sample-box" title="Rasio 4:3 - [Slot Siap Diisi Foto Riil]">
                                    <span class="sample-label">Rasio 4:3</span>
                                    <span class="sample-name"><?= htmlspecialchars($mCard['sample']) ?></span>
                                    <span class="sample-slot-tag">[Siap Diisi Foto Riil]</span>
                                </div>
                            <?php endif; ?>
                            <div class="check-input-area">
                                <input type="checkbox" name="<?= htmlspecialchars($mCard['name']) ?>" value="1">
                            </div>
                            <div class="check-desc-area">
                                <strong><?= $mCard['title'] ?></strong>
                                <small><?= htmlspecialchars($mCard['desc']) ?></small>
                            </div>
                        </label>
                    <?php endforeach; ?>
                </div>

                <input type="hidden" name="catatan" value="">
                <div class="maturity-submit-row">
                    <button class="btn primary large-btn maturity-verify-btn" type="submit">Verifikasi Kematangan Kompos</button>
                    <div class="maturity-rules-note">
                        <strong>Aturan Validasi:</strong> Kompos dinyatakan <strong>MATANG</strong> jika seluruh 6 tanda fisik tercentang (Skor 6/6). Jika ada satu saja yang belum terpenuhi, lanjutkan pematangan dan lakukan pengecekan ulang 3 hari ke depan.
                    </div>
                </div>
            </form>
            <div id="maturityMessage" class="mini-message"></div>
        </section>
    </main>

    <script>
        window.csrfToken = <?= json_encode($csrfToken) ?>;
    </script>
    <script src="assets/js/dashboard.js?v=<?= filemtime(__DIR__ . '/assets/js/dashboard.js') ?>"></script>
    <script>
        if ('serviceWorker' in navigator) {
            window.addEventListener('load', function() {
                navigator.serviceWorker.register('sw.js').catch(function(err) {
                    console.log('PWA ServiceWorker error:', err);
                });
            });
        }
    </script>
</body>
</html>
