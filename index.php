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

$latest = getLatestRealtimeSensor($pdo);
$avgSensor = getAverageSensor($pdo, 5);
$chartRows = $pdo->query("SELECT suhu, kelembaban, DATE_FORMAT(created_at, '%H:%i') AS waktu FROM sensor_data WHERE data_source = 'sensor_device' ORDER BY created_at DESC, id_data DESC LIMIT 10")->fetchAll();
$chartRows = array_reverse($chartRows);
$stages = $pdo->query('SELECT s.*, p.status, p.note, p.updated_at FROM process_stages s LEFT JOIN user_stage_progress p ON s.id_stage = p.id_stage ORDER BY s.urutan ASC')->fetchAll();
$notifications = $pdo->query('SELECT * FROM notification_log ORDER BY id_notif DESC LIMIT 5')->fetchAll();
$commands = $pdo->query('SELECT * FROM control_command ORDER BY id_command DESC LIMIT 3')->fetchAll();
$autoModeEnabled = isAutoModeEnabled($pdo);
$hasActiveCommand = hasActiveCommand($pdo);

$latestAgeSeconds = ($latest && isset($latest['age_seconds'])) ? max(0, (int) $latest['age_seconds']) : null;
$latestSensorReadable = $latest ? formatDateTimeReadable($latest['created_at']) : 'Belum ada data';
$espConnection = getEspConnectionState($pdo);
$espStatusLabel = $espConnection['label'];
$espStatusClass = $espConnection['class'];
$isEspOnline = !empty($espConnection['is_online']);
$process = getDisplayCompostProcess($pdo);
$ageDays = getCompostAgeDays($process);
$latestCheck = getLatestMaturityCheck($pdo, $process ? (int) $process['id_process'] : null);
$checkScore = $latestCheck ? (int) $latestCheck['score'] : 0;
$maturityStatus = getMaturityStatus($ageDays, $avgSensor['suhu'], $avgSensor['kelembaban'], $checkScore, $process, $latestCheck);
$csrfToken = generateCsrfToken();

$currentStage = null;
foreach ($stages as $stage) {
    if ($stage['status'] === 'sedang') {
        $currentStage = $stage;
        break;
    }
}
if (!$currentStage && count($stages) > 0) {
    $currentStage = $stages[0];
}

$activeStage = null;
$doneCount = 0;
foreach ($stages as $stage) {
    if ($stage['status'] === 'sedang') {
        $activeStage = $stage;
    }
    if ($stage['status'] === 'selesai') {
        $doneCount++;
    }
}
if (!$activeStage && count($stages) > 0) {
    foreach ($stages as $stage) {
        if ($stage['status'] === 'belum') {
            $activeStage = $stage;
            break;
        }
    }
    if (!$activeStage) {
        $activeStage = end($stages);
    }
}
$activeStageOrder = $activeStage ? (int)$activeStage['urutan'] : 1;
$totalStages = count($stages);
$stageProgressPercent = $totalStages > 0 ? round(($doneCount / $totalStages) * 100) : 0;

$isProcessActive = $process !== null && ($process['status'] ?? '') === 'aktif';
$processButtonLabel = $isProcessActive ? 'Mulai Dari Hari 0 Lagi' : 'Mulai Hitung Hari Proses';
$processButtonHelper = $isProcessActive
    ? 'Gunakan tombol ini hanya jika Anda memasukkan bahan kompos baru dan ingin mengulang hitungan hari dari awal.'
    : 'Tekan tombol ini setelah bahan kompos dimasukkan ke dalam alat agar penghitungan umur siklus dimulai.';



// Evaluasi Alert Kritis di Bagian Paling Atas
$topAlert = null;
if (!$isEspOnline) {
    $topAlert = [
        'level' => 'danger',
        'title' => 'Pemberitahuan Alat: Komposter Belum Terhubung',
        'desc'  => 'Alat komposter belum mengirim data sensor lebih dari 60 detik. Periksa adaptor listrik, kabel sensor, atau pastikan alat sudah tersambung ke Wi-Fi.',
        'action_label' => null,
        'action_href'  => null
    ];
} elseif ($latest) {
    $tempVal = (float)$latest['suhu'];
    $moistVal = (float)$latest['kelembaban'];
    if ($tempVal > 65.0) {
        $topAlert = [
            'level' => 'danger',
            'title' => 'Peringatan Suhu: Terlalu Panas (' . number_format($tempVal, 1) . '°C)',
            'desc'  => 'Suhu melebihi batas maksimal aman (65°C). Panas berlebih dapat mengganggu mikroba pengurai. Nyalakan kipas buang aerasi segera.',
            'action_label' => 'Buka Kontrol Kipas',
            'action_href'  => '#controlSection'
        ];
    } elseif ($moistVal > 75.0) {
        $topAlert = [
            'level' => 'warning',
            'title' => 'Peringatan Kelembaban: Media Terlalu Basah (' . number_format($moistVal, 1) . '%)',
            'desc'  => 'Kadar air terlalu tinggi menghambat sirkulasi udara dan memicu bau kurang sedap. Tambahkan daun kering/sekam dan lakukan pengadukan.',
            'action_label' => 'Buka Kontrol Mesin',
            'action_href'  => '#controlSection'
        ];
    } elseif ($moistVal < 35.0 && $tempVal > 40.0) {
        $topAlert = [
            'level' => 'warning',
            'title' => 'Peringatan Kelembaban: Media Terlalu Kering (' . number_format($moistVal, 1) . '%)',
            'desc'  => 'Kelembaban di bawah 35% membuat bahan terlalu kering sehingga proses pengomposan melambat. Percikkan air bersih atau bioaktivator secukupnya.',
            'action_label' => 'Lihat Saran Tindakan',
            'action_href'  => '#monitoringSection'
        ];
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=5.0">
    <title>Smart Komposter - Pemantauan &amp; Panduan Pengomposan</title>
    
    <!-- PWA (Progressive Web App) Support -->
    <link rel="manifest" href="manifest.json">
    <meta name="theme-color" content="#059669">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="Smart Komposter">
    <link rel="apple-touch-icon" href="assets/img/apple-touch-icon.png">
    
    <link rel="stylesheet" href="assets/css/style.css?v=<?= filemtime(__DIR__ . '/assets/css/style.css') ?>">
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js" crossorigin="anonymous"></script>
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
            <a class="nav-item active" href="index.php" id="navMonitoring">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/></svg>
                <span>Monitoring &amp; Kontrol</span>
            </a>
            <a class="nav-item" href="tahapan.php" id="navTahapan">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg>
                <span>8 Tahap Kompos</span>
            </a>
            <a class="nav-item" href="kematangan.php" id="navKematangan">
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

        <!-- TOPBAR -->
        <header class="topbar">
            <div>
                <span class="eyebrow">Sistem Pemantauan, Edukasi &amp; Kontrol Komposter</span>
                <h1>Dashboard Smart Komposter</h1>
                <div class="topbar-status-row">
                    <span class="status-item">
                        <span class="status-label">Alat ESP32:</span>
                        <span id="espConnectionBadge" class="badge <?= htmlspecialchars($espStatusClass) ?>" data-esp-online="<?= $isEspOnline ? '1' : '0' ?>" data-last-sensor="<?= $latest ? htmlspecialchars($latest['created_at']) : '' ?>" data-server-now="<?= htmlspecialchars(date('Y-m-d H:i:s')) ?>"><?= htmlspecialchars($espStatusLabel) ?></span>
                    </span>
                    <span class="status-item">
                        <span class="status-label">Mode Otomatis:</span>
                        <span id="autoModeBadge" class="badge <?= $autoModeEnabled ? 'success' : 'warning' ?>"><?= $autoModeEnabled ? 'Aktif' : 'Nonaktif' ?></span>
                    </span>
                </div>
            </div>
            <div class="last-update">
                <span class="last-update-title">Pembaruan Sensor Terakhir (WITA)</span>
                <strong id="lastUpdateText"><?= htmlspecialchars($latestSensorReadable) ?></strong>
                <small id="lastUpdateAge" class="connection-age"><?= $latestAgeSeconds !== null ? 'Diterima ' . formatDurationShort((int)$latestAgeSeconds) . ' yang lalu' : 'Menunggu data pertama dari alat' ?></small>
            </div>
        </header>

        <div class="dashboard-main-container">

            <?php if (!empty($_SESSION['default_password_warning'])): ?>
            <div class="alert-box default-password-alert">
                <div class="default-password-content">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                    <div>
                        <strong class="default-password-title">Peringatan Keamanan:</strong>
                        <span class="default-password-desc"> Akun Anda terdeteksi masih menggunakan kata sandi default. Segera ganti demi keamanan sistem.</span>
                    </div>
                </div>
                <a href="ganti_password.php" class="btn warning btn-sm default-password-btn">Ganti Kata Sandi</a>
            </div>
            <?php endif; ?>

            <!-- 1. KOLOM PERINGATAN KRITIS ALAT -->
            <?php if ($topAlert): ?>
                <div class="top-alert-banner alert-<?= htmlspecialchars($topAlert['level']) ?>">
                    <div class="alert-icon-wrap">
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                    </div>
                    <div class="alert-content">
                        <strong><?= htmlspecialchars($topAlert['title']) ?></strong>
                        <p><?= htmlspecialchars($topAlert['desc']) ?></p>
                    </div>
                    <?php if (!empty($topAlert['action_label']) && !empty($topAlert['action_href'])): ?>
                        <a href="<?= htmlspecialchars($topAlert['action_href']) ?>" class="btn small alert-action-btn"><?= htmlspecialchars($topAlert['action_label']) ?></a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <!-- KARTU RINGKAS TUGAS TAHAPAN HARI INI (LAY-USER CALLOUT) -->
            <?php
            $deviceImg = getDeviceImagePath();
            if (!$isProcessActive): ?>
                <div class="active-stage-callout-card callout-idle">
                    <div class="callout-header-row">
                        <div class="callout-stage-tag">
                            <span class="status-dot dot-idle"></span>
                            <span>Status Siklus: <strong>Belum Dimulai</strong></span>
                        </div>
                        <span class="badge secondary">Belum Dimulai</span>
                    </div>
                    <div class="callout-body-row">
                        <?php if ($deviceImg): ?>
                            <div class="callout-device-thumb">
                                <img src="<?= htmlspecialchars($deviceImg) ?>" alt="Alat Smart Komposter IoT" class="device-thumb-img" width="80" height="80">
                            </div>
                        <?php endif; ?>
                        <div class="callout-text">
                            <h3>Siap Memulai Siklus Pengomposan Baru?</h3>
                            <p>Sampah organik yang telah dipilah dapat dimasukkan ke dalam komposter. Setelah siap, tekan tombol di samping untuk mengaktifkan Tahap 1 dan memulai perhitungan Hari ke-0 secara resmi.</p>
                        </div>
                        <div class="callout-action" style="display: flex; gap: 8px; flex-wrap: wrap;">
                            <button type="button" class="btn primary small-btn btn-trigger-start-process">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="vertical-align: -2px; margin-right: 4px;" aria-hidden="true"><polygon points="5 3 19 12 5 21 5 3"/></svg>
                                <span>Mulai Siklus Pengomposan</span>
                            </button>
                            <a href="tahapan.php" class="btn secondary small-btn">
                                <span>Lihat 8 Tahap</span>
                            </a>
                        </div>
                    </div>
                </div>
            <?php else: ?>
                <div class="active-stage-callout-card">
                    <div class="callout-header-row">
                        <div class="callout-stage-tag">
                            <span class="live-dot pulse"></span>
                            <span>Tahap Aktif Hari Ini: <strong>Tahap <?= (int)$activeStageOrder ?> dari <?= (int)$totalStages ?></strong></span>
                        </div>
                        <span class="badge warning">SOP Sedang Berjalan</span>
                    </div>
                    <div class="callout-body-row">
                        <?php if ($deviceImg): ?>
                            <div class="callout-device-thumb">
                                <img src="<?= htmlspecialchars($deviceImg) ?>" alt="Alat Smart Komposter IoT" class="device-thumb-img" width="80" height="80">
                            </div>
                        <?php endif; ?>
                        <div class="callout-text">
                            <h3><?= htmlspecialchars($activeStage['nama_tahap'] ?? $activeStage['stage_name'] ?? 'Tahap 1: Pemilahan Sampah') ?></h3>
                            <p><?= htmlspecialchars($activeStage['deskripsi'] ?? 'Pemilahan sampah hijau (N) dan cokelat (C) rasio 2:1 sedang dilakukan. Pastikan bebas benda keras/logam agar pisau pencacah Ruang 1 aman.') ?></p>
                        </div>
                        <div class="callout-action">
                            <a href="tahapan.php" class="btn primary small-btn">
                                <span>Buka Panduan &amp; SOP Lengkap</span>
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><polyline points="9 18 15 12 9 6"/></svg>
                            </a>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <!-- 2. SECTION PEMANTAUAN SENSOR & KONDISI KOMPOS -->
        <section class="card monitoring-section" id="monitoringSection">
            <div class="section-title">
                <div>
                    <h2>Pemantauan Sensor &amp; Kondisi Kompos</h2>
                    <p class="muted section-subtitle">Pembacaan langsung dari sensor suhu dan kelembaban tanah di dalam ruang komposter tertutup.</p>
                </div>
                <span class="badge info">Data Waktu Nyata</span>
            </div>

            <!-- 4 Grid Metrik Terpadu dengan Ikon Visual -->
            <div class="metrics-grid-four">
                <!-- Card 1: Suhu Media -->
                <article class="metric-card metric-temp">
                    <div class="metric-header">
                        <div class="metric-title-wrap">
                            <div class="metric-icon-badge icon-temp">
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M14 14.76V3.5a2.5 2.5 0 0 0-5 0v11.26a4.5 4.5 0 1 0 5 0z"/>
                                </svg>
                            </div>
                            <span class="metric-label">Suhu Kompos</span>
                        </div>
                        <span class="metric-badge"><?= $latest && (float)$latest['suhu'] >= 45.0 ? 'Fase Panas Aktif' : 'Suhu Normal' ?></span>
                    </div>
                    <div class="metric-value-row">
                        <strong class="metric-large-num" id="temperatureValue"><?= $latest ? htmlspecialchars($latest['suhu']) : '--' ?></strong>
                        <span class="metric-unit">°C</span>
                    </div>
                    <div class="metric-footer-note">
                        <span>Rentang Optimal: <strong>45°C – 60°C</strong></span>
                        <span id="heroTemperatureValue" class="hidden"><?= $latest ? htmlspecialchars($latest['suhu']) . '°C' : '--' ?></span>
                    </div>
                </article>

                <!-- Card 2: Kelembaban Media -->
                <article class="metric-card metric-moist">
                    <div class="metric-header">
                        <div class="metric-title-wrap">
                            <div class="metric-icon-badge icon-moist">
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M12 2.69l5.66 5.66a8 8 0 1 1-11.31 0z"/>
                                </svg>
                            </div>
                            <span class="metric-label">Kelembaban Tanah</span>
                        </div>
                        <span class="metric-badge"><?= $latest && (float)$latest['kelembaban'] >= 50.0 && (float)$latest['kelembaban'] <= 60.0 ? 'Ideal' : 'Perlu Pantau' ?></span>
                    </div>
                    <div class="metric-value-row">
                        <strong class="metric-large-num" id="moistureValue"><?= $latest ? htmlspecialchars($latest['kelembaban']) : '--' ?></strong>
                        <span class="metric-unit">%</span>
                    </div>
                    <div class="metric-footer-note">
                        <span>Rentang Optimal: <strong>50% – 60%</strong></span>
                        <span id="heroMoistureValue" class="hidden"><?= $latest ? htmlspecialchars($latest['kelembaban']) . '%' : '--' ?></span>
                    </div>
                </article>

                <!-- Card 3: Umur Pengomposan -->
                <article class="metric-card metric-age">
                    <div class="metric-header">
                        <div class="metric-title-wrap">
                            <div class="metric-icon-badge icon-age">
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <rect x="3" y="4" width="18" height="18" rx="2" ry="2"/>
                                    <line x1="16" y1="2" x2="16" y2="6"/>
                                    <line x1="8" y1="2" x2="8" y2="6"/>
                                    <line x1="3" y1="10" x2="21" y2="10"/>
                                </svg>
                            </div>
                            <span class="metric-label">Umur Kompos</span>
                        </div>
                        <span class="metric-badge <?= $isProcessActive ? 'active' : 'inactive' ?>"><?= $isProcessActive ? 'Sedang Berjalan' : 'Belum Dimulai' ?></span>
                    </div>
                    <div class="metric-value-row">
                        <strong class="metric-large-num"><?= $isProcessActive ? (int)$ageDays : '0' ?></strong>
                        <span class="metric-unit">Hari</span>
                    </div>
                    <div class="metric-footer-note">
                        <?php if (!$isProcessActive): ?>
                            <span class="text-muted" style="font-size: 12px; color: var(--muted);">Proses belum dijalankan</span>
                        <?php else: ?>
                            <button class="btn-text-action btn-trigger-start-process" id="startProcessBtn">Mulai Ulang Siklus</button>
                        <?php endif; ?>
                    </div>
                    <div id="processMessage" class="mini-message"></div>
                </article>

                <!-- Card 4: Diagnosis Kondisi -->
                <article class="metric-card metric-status">
                    <div class="metric-header">
                        <div class="metric-title-wrap">
                            <div class="metric-icon-badge icon-status">
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                                    <polyline points="22 4 12 14.01 9 11.01"/>
                                </svg>
                            </div>
                            <span class="metric-label">Kondisi Kompos</span>
                        </div>
                        <span class="metric-badge info"><?= htmlspecialchars($maturityStatus['status']) ?></span>
                    </div>
                    <div class="metric-status-title">
                        <h3 id="statusValue"><?= $latest ? htmlspecialchars($latest['status_kondisi']) : 'Menunggu Data' ?></h3>
                    </div>
                    <div class="metric-footer-note">
                        <span>Evaluasi: <?= htmlspecialchars($maturityStatus['message']) ?></span>
                    </div>
                </article>
            </div>

            <!-- Banner Rekomendasi Tindakan Manusia -->
            <div class="recommendation-box">
                <div class="recommendation-header">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                    <strong>Panduan Tindakan Pengguna Saat Ini:</strong>
                </div>
                <p id="recommendationText"><?= $latest ? htmlspecialchars($latest['rekomendasi']) : 'Nyalakan alat dan pastikan ESP32 terhubung ke Wi-Fi agar rekomendasi tindakan muncul berdasarkan pembacaan sensor.' ?></p>
            </div>

            <!-- Grafik Tren Suhu & Kelembaban -->
            <div class="chart-container-card">
                <div class="chart-header-row">
                    <div>
                        <h3 class="chart-title">Grafik Fluktuasi Suhu &amp; Kelembaban</h3>
                        <p class="muted chart-subtitle">Pantauan 10 pembacaan terakhir dari sensor suhu (°C) dan kelembaban media (%)</p>
                    </div>
                    <div class="chart-pills-row">
                        <span class="chart-range-pill temp-pill">Suhu Ideal: 45–60°C</span>
                        <span class="chart-range-pill moist-pill">Kelembaban Ideal: 50–60%</span>
                        <span class="chart-legend-tag">10 Data Terakhir</span>
                    </div>
                </div>
                <div class="canvas-wrap <?= empty($chartRows) ? 'is-empty' : '' ?>" id="monitoringChartWrap">
                    <div class="chart-empty-state <?= empty($chartRows) ? '' : 'hidden' ?>" id="chartEmptyState">
                        <div class="chart-empty-icon">
                            <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/>
                            </svg>
                        </div>
                        <strong>Belum Ada Data Grafik Sensor</strong>
                        <p>Grafik fluktuasi suhu (°C) dan kelembaban (%) akan digambar otomatis setelah ESP32 terhubung ke Wi-Fi dan mengirim data pertama.</p>
                    </div>
                    <canvas id="monitoringChart" class="<?= empty($chartRows) ? 'hidden' : '' ?>"></canvas>
                </div>
            </div>
        </section>

        <!-- 3. SECTION PANEL KONTROL MESIN KOMPOSTER (KIPAS & MOTOR PENGADUK) -->
        <section class="card control-panel" id="controlSection">
            <div class="section-title">
                <div>
                    <h2>Kontrol Mesin Komposter</h2>
                    <p class="muted section-subtitle">Pengendalian kipas ventilasi pembuang panas dan motor pengaduk media kompos.</p>
                </div>
                <span class="badge info">Sistem Pengaman Otomatis</span>
            </div>

            <!-- Sakelar Mode Otomatis -->
            <div class="auto-mode-card <?= $autoModeEnabled ? 'is-on' : 'is-off' ?>">
                <div class="auto-mode-info">
                    <span class="eyebrow">Pengaturan Sistem</span>
                    <h3 id="autoModeTitle"><?= $autoModeEnabled ? 'Mode Otomatis Aktif (Penjaga Suhu &amp; Kelembaban)' : 'Mode Manual Aktif (Kontrol Lewat Tombol)' ?></h3>
                    <p id="autoModeHelp">
                        <?= $autoModeEnabled
                            ? 'Sistem otomatis menyalakan kipas pembuang panas atau motor pengaduk jika suhu terlalu panas (>60°C) atau kelembaban terlalu tinggi (>70%).'
                            : 'Mesin pengaduk dan kipas hanya akan menyala jika Anda menekan tombol manual di bawah ini. Sensor tetap membaca kondisi kompos.' ?>
                    </p>
                </div>
                <div class="auto-mode-action">
                    <button class="btn <?= $autoModeEnabled ? 'secondary' : 'primary' ?>" id="autoModeToggle" data-mode="<?= $autoModeEnabled ? 'on' : 'off' ?>" data-requires-esp="1" <?= (!$isEspOnline && !$autoModeEnabled) ? 'disabled' : '' ?>>
                        <?= $autoModeEnabled ? 'Matikan Mode Otomatis' : 'Aktifkan Mode Otomatis' ?>
                    </button>
                </div>
            </div>

            <!-- Catatan Kapan ON vs Kapan OFF -->
            <div class="guide-grid-two">
                <div class="guide-box">
                    <strong>Kapan Mengaktifkan Mode Otomatis?</strong>
                    <p>Saat komposter telah diisi sampah cacahan, bioaktivator sudah masuk, pintu akrilik terkunci rapat, dan Anda ingin alat menjaga kondisi mikroba secara mandiri.</p>
                </div>
                <div class="guide-box">
                    <strong>Kapan Mematikan Mode Otomatis?</strong>
                    <p>Saat Anda sedang membuka pintu akrilik untuk mengambil sampel, menambahkan bahan baru, memeriksa isi drum, atau saat proses kompos telah selesai dipanen.</p>
                </div>
            </div>

            <!-- Kartu Kontrol Masing-Masing Mesin -->
            <div class="actuator-cards-grid">
                <!-- Mesin 1: Kipas Aerasi -->
                <div class="actuator-card">
                    <div class="actuator-header">
                        <div class="actuator-title-group">
                            <div class="actuator-icon-badge">
                                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9.59 4.59A2 2 0 1 1 11 8H2m10.59 11.41A2 2 0 1 0 14 16H2m15.73-8.27A2.5 2.5 0 1 1 19.5 12H2"/></svg>
                            </div>
                            <div>
                                <h3>Kipas Aerasi (Ventilasi)</h3>
                                <span class="actuator-sub">Pembuang Panas &amp; Uap Air Berlebih</span>
                            </div>
                        </div>
                        <span class="actuator-badge">Maksimal 5 Menit</span>
                    </div>
                    <p class="actuator-desc">Nyalakan kipas untuk membuang panas berlebih atau mengeringkan media yang terlalu basah.</p>
                    <div class="actuator-button-group">
                        <button class="btn primary actuator-btn" data-device="kipas" data-action="ON" data-requires-esp="1" <?= $isEspOnline ? '' : 'disabled' ?>>Nyalakan Kipas</button>
                        <button class="btn danger actuator-btn actuator-off" data-device="kipas" data-action="OFF" data-requires-esp="1" disabled>Hentikan</button>
                    </div>
                    <div class="actuator-timer hidden" id="timer-kipas"></div>
                    <small class="actuator-footnote">Dilindungi batas otomatis mati maksimal 300 detik (5 menit) untuk keamanan dan hemat daya.</small>
                </div>

                <!-- Mesin 2: Motor Pengaduk -->
                <div class="actuator-card">
                    <div class="actuator-header">
                        <div class="actuator-title-group">
                            <div class="actuator-icon-badge">
                                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="23 4 23 10 17 10"/><polyline points="1 20 1 14 7 14"/><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"/></svg>
                            </div>
                            <div>
                                <h3>Motor Pengaduk Kompos</h3>
                                <span class="actuator-sub">Pembalik Sampah &amp; Pemerata Udara</span>
                            </div>
                        </div>
                        <span class="actuator-badge">Maksimal 30 Detik</span>
                    </div>
                    <p class="actuator-desc">Nyalakan untuk membalik sampah cacahan, meratakan kelembaban, dan memasukkan oksigen ke lapisan dalam.</p>
                    <div class="actuator-button-group">
                        <button class="btn primary actuator-btn" data-device="pengaduk" data-action="ON" data-requires-esp="1" <?= $isEspOnline ? '' : 'disabled' ?>>Nyalakan Pengaduk</button>
                        <button class="btn danger actuator-btn actuator-off" data-device="pengaduk" data-action="OFF" data-requires-esp="1" disabled>Hentikan</button>
                    </div>
                    <div class="actuator-timer hidden" id="timer-pengaduk"></div>
                    <small class="actuator-footnote">Dilindungi batas otomatis mati maksimal 30 detik untuk mencegah beban motor berlebih.</small>
                </div>
            </div>

            <?php if ($hasActiveCommand): ?>
                <div class="warning-box">Perintah sedang dikirim dan diproses oleh mikrokontroler ESP32. Harap tunggu hingga selesai atau tekan tombol OFF jika ingin menginterupsi.</div>
            <?php endif; ?>
            <div id="controlMessage" class="mini-message"><?= !$isEspOnline ? 'Tombol alat dikunci karena ESP32 offline. Hubungkan WiFi ESP32 sampai status menjadi Alat Online.' : '' ?></div>
            <div id="autoModeMessage" class="mini-message"></div>
            <div id="runningTimer" class="running-timer hidden"></div>

            <!-- Area Khusus Pemeliharaan Perangkat (Teknisi / Admin) -->
            <div class="technician-maintenance-card">
                <div class="tech-info">
                    <strong>Pemeliharaan Sensor (Khusus Teknisi / Admin)</strong>
                    <p>Sensor kelembaban tanah telah dikalibrasi otomatis dengan nilai default pabrik. Pengguna awam tidak perlu mengubah pengaturan ini kecuali jika mengganti probe sensor baru.</p>
                </div>
                <button type="button" class="btn small secondary btn-open-calibration" id="openCalibrationTechBtn">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true" style="vertical-align: -2px; margin-right: 4px;"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
                    Kalibrasi ADC Sensor
                </button>
            </div>
        </section>

        <!-- 3. SECTION RIWAYAT PERINGATAN & AKTIVITAS TERBARU (DI TAB MONITORING & KONTROL) -->
        <section class="card notification-summary-card" id="activitySection">
            <div class="section-title">
                <div>
                    <h2>Riwayat Aktivitas &amp; Peringatan Terbaru</h2>
                    <p class="muted section-subtitle">Log kronologis perintah aktuator dan audit pesan notifikasi Telegram yang dikirim sistem.</p>
                </div>
                <a href="histori.php" class="btn small secondary">Lihat Seluruh Histori Data</a>
            </div>

            <!-- Riwayat Perintah Aktuator Terakhir -->
            <?php if (!empty($commands)): ?>
                <div class="recent-command-box">
                    <strong class="command-box-title">3 Perintah Aktuator Terakhir:</strong>
                    <ul class="command-summary-list">
                        <?php foreach ($commands as $command): ?>
                            <li>
                                <span class="cmd-device"><?= htmlspecialchars(formatDeviceLabel($command['device'])) ?></span>
                                <span class="cmd-duration"><?= (int)$command['duration'] ?> detik</span>
                                <span class="cmd-status status-<?= htmlspecialchars($command['status']) ?>"><?= htmlspecialchars(formatCommandStatusLabel($command['status'])) ?></span>
                                <span class="cmd-msg"><?= htmlspecialchars(formatEspMessageForUser($command['esp_message'] ?? null)) ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <!-- Riwayat Notifikasi Telegram Terakhir -->
            <?php if (count($notifications) === 0): ?>
                <p class="muted">Belum ada catatan aktivitas peringatan pada siklus ini.</p>
            <?php else: ?>
                <ul class="notification-list compact-notif-list">
                    <?php foreach ($notifications as $notif): ?>
                        <li>
                            <div class="notif-time"><?= htmlspecialchars(formatDateTimeReadable($notif['created_at'])) ?> WITA</div>
                            <p class="notif-text"><?= htmlspecialchars($notif['pesan']) ?></p>
                            <small class="notif-meta">Kategori: <?= htmlspecialchars($notif['jenis']) ?> • Notifikasi Telegram: <?= $notif['telegram_sent'] ? 'Terkirim' : 'Tidak Aktif' ?></small>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
        </div> <!-- END dashboard-main-container -->
    </main>

    <!-- Modal Interaktif: Kalibrasi Sensor Kelembaban Media -->
    <div class="modal-backdrop" id="calibrationModalBackdrop" aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="calModalTitle">
        <div class="modal-dialog">
            <div class="modal-header">
                <div class="modal-header-text">
                    <span class="badge info">Pengaturan Sensor IoT</span>
                    <h2 id="calModalTitle" class="modal-title">Kalibrasi Sensor Kelembaban Media</h2>
                    <p class="modal-subtitle">Konfigurasi batas ADC mentah (raw sensor) untuk kondisi Kering, Ideal, dan Basah langsung dari web tanpa perlu kabel laptop ke ESP32.</p>
                </div>
                <button type="button" class="modal-close-btn" id="closeCalibrationModalBtn" aria-label="Tutup Kalibrasi">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <line x1="18" y1="6" x2="6" y2="18"></line>
                        <line x1="6" y1="6" x2="18" y2="18"></line>
                    </svg>
                </button>
            </div>

            <div class="modal-body">
                <!-- Alert Feedback Mini Di Dalam Modal -->
                <div id="calModalAlert" class="mini-message" style="display: none; margin-bottom: 16px;"></div>

                <div class="modal-grid-2col">
                    <!-- Kolom Kiri: Status Realtime & Tombol Aksi Cepat -->
                    <div class="modal-panel-card">
                        <div class="panel-header-row">
                            <span class="panel-label">Nilai ADC Terbaca Saat Ini</span>
                            <span class="panel-live-pill"><span class="live-dot"></span> Live ESP32</span>
                        </div>

                        <div class="cal-adc-display">
                            <span id="calCurrentAdcVal" class="adc-number">--</span>
                            <span class="adc-unit">ADC Raw</span>
                        </div>

                        <div class="cal-info-meta">
                            <span>Terakhir diperbarui: <strong id="calLastUpdateText">Memuat data...</strong></span>
                            <span>Estimasi Kelembaban: <strong id="calCurrentPercentVal" style="color: var(--primary);">--%</strong></span>
                            <span id="calOrderNote" style="font-size: 11px; color: var(--text-muted);">Pola: Memuat...</span>
                        </div>

                        <div class="cal-limits-grid">
                            <div class="limit-mini-box">
                                <span class="limit-tag">Batas Kering</span>
                                <strong id="calDryDisplay" class="limit-val">--</strong>
                            </div>
                            <div class="limit-mini-box">
                                <span class="limit-tag">Batas Ideal</span>
                                <strong id="calIdealDisplay" class="limit-val">--</strong>
                            </div>
                            <div class="limit-mini-box">
                                <span class="limit-tag">Batas Basah</span>
                                <strong id="calWetDisplay" class="limit-val">--</strong>
                            </div>
                        </div>

                        <div class="panel-divider"></div>

                        <div class="preset-action-section">
                            <span class="section-subheading">Aksi Simpan Nilai Saat Ini (One-Click):</span>
                            <div class="preset-btns-stack">
                                <button type="button" class="btn secondary btn-cal-action" data-action="save_current_dry">
                                    Simpan ADC Ini sbg Titik KERING
                                </button>
                                <button type="button" class="btn primary btn-cal-action" data-action="save_current_ideal">
                                    Simpan ADC Ini sbg Titik IDEAL
                                </button>
                                <button type="button" class="btn secondary btn-cal-action" data-action="save_current_wet">
                                    Simpan ADC Ini sbg Titik BASAH
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- Kolom Kanan: Panduan Langkah & Form Input Manual -->
                    <div class="modal-panel-card">
                        <span class="section-subheading">Tata Cara Kalibrasi Sensor:</span>
                        <ol class="cal-steps-ordered">
                            <li><strong>Titik Kering:</strong> Letakkan sensor di udara atau media kompos kering. Setelah angka ADC stabil, klik <em>Simpan sbg Titik KERING</em>.</li>
                            <li><strong>Titik Ideal:</strong> Tancapkan sensor ke media kompos berkelembaban optimal (50%–60%, terasa lembab seperti spons diperas). Klik <em>Simpan sbg Titik IDEAL</em>.</li>
                            <li><strong>Titik Basah:</strong> Masukkan sensor ke media sangat basah atau air. Klik <em>Simpan sbg Titik BASAH</em>.</li>
                            <li>ESP32 mengambil kalibrasi baru otomatis via polling API maksimal dalam 60 detik.</li>
                        </ol>

                        <div class="panel-divider"></div>

                        <div class="manual-input-section">
                            <span class="section-subheading">Input Manual Nilai ADC:</span>
                            <form id="calManualForm">
                                <div class="manual-fields-row">
                                    <div class="manual-input-group">
                                        <label for="inputDryAdc">Kering</label>
                                        <input type="number" id="inputDryAdc" name="dry_adc" min="0" max="4095" required>
                                    </div>
                                    <div class="manual-input-group">
                                        <label for="inputIdealAdc">Ideal</label>
                                        <input type="number" id="inputIdealAdc" name="ideal_adc" min="0" max="4095" required>
                                    </div>
                                    <div class="manual-input-group">
                                        <label for="inputWetAdc">Basah</label>
                                        <input type="number" id="inputWetAdc" name="wet_adc" min="0" max="4095" required>
                                    </div>
                                </div>
                                <div class="manual-btns-row">
                                    <button type="submit" class="btn primary small-btn">Simpan Manual</button>
                                    <button type="button" class="btn danger small-btn" id="calResetDefaultBtn">Reset Default</button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script>
        window.chartLabels = <?= json_encode(array_column($chartRows, 'waktu')) ?>;
        window.temperatureData = <?= json_encode(array_map('floatval', array_column($chartRows, 'suhu'))) ?>;
        window.moistureData = <?= json_encode(array_map('floatval', array_column($chartRows, 'kelembaban'))) ?>;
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