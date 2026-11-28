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

$stages = $pdo->query('SELECT s.*, p.status, p.note, p.updated_at FROM process_stages s LEFT JOIN user_stage_progress p ON s.id_stage = p.id_stage ORDER BY s.urutan ASC')->fetchAll();
$process = getDisplayCompostProcess($pdo);
$ageDays = getCompostAgeDays($process);
$isProcessActive = $process !== null && ($process['status'] ?? '') === 'aktif';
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

$stageVisuals = [
    1 => [
        'photo_guide' => 'Foto dokumentasi pemilahan sampah hijau (sisa sayur, kulit buah) dan sampah cokelat (daun kering, sekam) rasio 2:1 di luar komposter, dipastikan bersih dari batu/logam.',
        'hint' => 'Tujuan: Menyiapkan bahan organik berimbang dan memastikan tidak ada benda keras yang dapat merusak pisau mesin pencacah Ruang 1.',
        'required' => [
            'Pilah sampah hijau (sayur, kulit buah, sisa makanan) dan sampah cokelat (daun kering, sekam padi, serbuk gergaji)',
            'Pastikan rasio volume sekitar 2 bagian bahan hijau (Nitrogen) : 1 bagian bahan cokelat (Karbon)',
            'Pisahkan total benda non-organik berbahaya: plastik, kaca, kawat, batu, dan tulang keras besar yang dapat merusak pisau pencacah',
        ],
        'tips' => 'Rasio C/N ideal (25:1 hingga 30:1) mencegah timbulnya aroma busuk amonia dan mempercepat pembentukan koloni mikroba pengurai.',
        'sensor_note' => 'Bahan masih berada di luar komposter sehingga sensor suhu dan kelembaban pada Ruang 2 belum aktif membaca bahan ini.',
    ],
    2 => [
        'photo_guide' => 'Foto bahan organik dimasukkan ke corong Ruang 1 (atas) dan mesin pencacah diaktifkan hingga hasil cacahan 1–3 cm jatuh ke Ruang 2 (bawah).',
        'hint' => 'Tujuan: Mencacah bahan menjadi ukuran seragam 1–3 cm di Ruang 1 atas agar langsung jatuh ke ruang pengomposan (Ruang 2) di bawahnya.',
        'required' => [
            'Masukkan bahan organik yang sudah dipilah ke dalam corong/hopper Ruang 1 bagian atas',
            'Nyalakan mesin pencacah listrik secara aman dan biarkan pisau mencacah bahan hingga berukuran 1–3 cm',
            'Amati hasil cacahan yang jatuh secara gravitasi langsung ke ruang pengomposan (Ruang 2) di bawahnya',
            'Matikan mesin pencacah setelah seluruh bahan di Ruang 1 selesai dicacah dan turun ke Ruang 2',
        ],
        'tips' => 'Hasil cacahan 1–3 cm meningkatkan luas bidang kontak bakteri secara eksponensial dan mencegah motor pengaduk DC di Ruang 2 mengalami beban berlebih.',
        'sensor_note' => 'Bahan yang jatuh ke Ruang 2 mulai menutupi probe sensor DS18B20 dan sensor kelembaban tanah di dasar komposter.',
    ],
    3 => [
        'photo_guide' => 'Foto pintu akrilik Ruang 2 (bawah) dibuka untuk menyemprotkan bioaktivator EM4 merata, pengujian kepal (50–60%), lalu pintu akrilik dikunci rapat.',
        'hint' => 'Tujuan: Menginokulasi mikroba pengurai EM4, meratakan kelembaban awal (50–60%) dengan tuas pengaduk motor DC, dan mengunci pintu akrilik.',
        'required' => [
            'Buka pintu akrilik transparan pada Ruang 2 (bawah) menggunakan slot pengunci',
            'Semprotkan larutan bioaktivator (1–2 tutup botol EM4 + sedikit molase + air non-kaporit) secara merata ke permukaan cacahan',
            'Tekan tombol kontrol pengaduk motor DC selama 10–20 detik dari dashboard web untuk meratakan cairan aktivator ke seluruh tumpukan',
            'Lakukan uji kepal (squeeze test): genggam segenggam bahan, pastikan terasa lembap seperti spons diperas tanpa air menetes (target 50%–60%)',
            'Tutup dan kunci kembali pintu akrilik transparan, lalu tekan tombol [Mulai Siklus Pengomposan] untuk mengaktifkan perhitungan hari',
        ],
        'tips' => 'Jangan gunakan air PDAM langsung karena kandungan kaporit/klorin dapat membunuh koloni mikroba EM4. Gunakan air sumur atau air endapan.',
        'sensor_note' => 'Setelah pintu akrilik dikunci, periksa pembacaan kelembaban pada menu Monitoring. Nilai awal ideal berada di rentang 50%–60%.',
    ],
    4 => [
        'photo_guide' => 'Foto pemantauan visual dari balik pintu akrilik transparan saat fase dekomposisi aktif termofilik 45°C–60°C tanpa membuka pintu alat.',
        'hint' => 'Tujuan: Memastikan aktivitas mikroba aerobik melonjak ke zona suhu termofilik (45°C–60°C) untuk pasteurisasi patogen alami.',
        'required' => [
            'Pastikan pintu akrilik Ruang 2 tetap tertutup dan terkunci rapat selama 2–5 hari pertama agar panas alami tidak terbuang',
            'Pantau kenaikan grafik suhu di menu Monitoring hingga mencapai zona termofilik 45°C–60°C',
            'Lakukan inspeksi visual dari balik kaca akrilik transparan: amati pengembunan uap air dan perubahan warna awal',
            'Pastikan kelembaban terjaga pada rentang 40%–60%',
        ],
        'tips' => 'Suhu termofilik 45°C–60°C mematikan telur cacing, bakteri patogenik (Salmonella, E. coli), serta benih gulma yang terbawa sisa sayuran.',
        'sensor_note' => 'Jika suhu terdeteksi melebihi batas aman 65°C, kipas exhaust fan otomatis menyala untuk membuang panas berlebih dan mencegah kematian mikroba dekomposer.',
    ],
    5 => [
        'photo_guide' => 'Foto pengadukan media kompos di Ruang 2 menggunakan tuas motor DC (20–30 detik) dan sirkulasi udara dari kipas aerasi exhaust fan.',
        'hint' => 'Tujuan: Menjaga ketersediaan oksigen mikroba aerob melalui pengadukan berkala dengan tuas motor DC dan aerasi kipas exhaust fan.',
        'required' => [
            'Lakukan pengadukan rutin setiap 2–3 hari sekali dengan menekan tombol Kontrol Pengaduk (durasi 20–30 detik) pada web',
            'Pengaduk motor DC memutar tuas di dalam Ruang 2 untuk memecah kantong panas (hotspot) dan memasok oksigen ke lapisan terdalam',
            'Nyalakan kipas aerasi dari web atau biarkan otomatis menyala jika sensor mendeteksi kelembaban di atas 65%',
            'Amati kondisi media dari pintu akrilik: jika media tampak terlalu basah, tambahkan sedikit serbuk kayu/sekam kering melalui pintu akrilik',
        ],
        'tips' => 'Fase pemeliharaan berlangsung 2–3 minggu. Anda dapat mencatat pengadukan harian dan menjalankan motor/kipas kapan saja tanpa merusak urutan tahap.',
        'sensor_note' => 'Pengadukan menyebabkan fluktuasi sementara pada pembacaan sensor karena media terbalik dan terisi udara segar.',
    ],
    6 => [
        'photo_guide' => 'Foto media kompos di Ruang 2 yang mulai stabil menghitam remah dari balik pintu akrilik, dan grafik suhu melandai ke 28°C–32°C.',
        'hint' => 'Tujuan: Membiarkan fase pendinginan (curing) berlangsung di mana jamur aktinomisetes mematangkan humus dan suhu melandai.',
        'required' => [
            'Biarkan media kompos di Ruang 2 mengalami pendinginan alami hingga grafik suhu turun stabil ke kisaran 28°C–32°C',
            'DILARANG KERAS memasukkan atau mencacah sampah basah baru dari Ruang 1 atas agar proses pematangan tidak terulang dari nol',
            'Pantau dari balik pintu akrilik: media berubah warna menjadi cokelat tua kehitaman dan volume menyusut sekitar 30%–50%',
            'Aroma kompos mulai berubah segar seperti aroma tanah hutan (senyawa geosmin)',
        ],
        'tips' => 'Fase curing sangat penting agar senyawa fitotoksin (asam organik volatil) terurai tuntas sehingga kompos aman bagi perakaran tanaman.',
        'sensor_note' => 'Sensor suhu DS18B20 akan menunjukkan kestabilan mendekati suhu lingkungan selama minimal 3–5 hari berturut-turut.',
    ],
    7 => [
        'photo_guide' => 'Foto pembukaan pintu akrilik Ruang 2 untuk mengambil sampel kompos dan menguji 6 parameter fisik kematangan di menu Uji Kematangan.',
        'hint' => 'Tujuan: Mengambil sampel fisik kompos dari Ruang 2 dan memverifikasi kematangan sempurna (skor 6/6) sesuai standar SNI 19-7030-2004.',
        'required' => [
            'Buka kunci pintu akrilik transparan pada Ruang 2 bawah setelah umur proses mencapai minimal 21 hari dan suhu sudah dingin',
            'Ambil segenggam sampel kompos dari beberapa titik (tengah dan samping)',
            'Buka menu Uji Kematangan di web dan centang seluruh 6 indikator fisik: warna gelap, bau tanah, remah, dingin, hancur, dan bebas lendir',
            'Pastikan skor mencapai 6/6 untuk memvalidasi kematangan secara resmi dan membuka akses ke tahap pemanenan',
        ],
        'tips' => 'Uji tambahan ilmiah: masukkan segenggam kompos lembap ke kantong plastik kedap udara (ziplock) selama 24 jam. Jika kantong tidak menggelembung dan tidak berbau asam, kompos terbukti 100% matang.',
        'sensor_note' => 'Setelah form checklist 6 parameter disubmit dan bernilai 6/6, sistem akan otomatis mencatat status Kompos Matang.',
    ],
    8 => [
        'photo_guide' => 'Foto pemanenan kompos dari pintu akrilik Ruang 2 menggunakan sekop kecil, pengayakan dengan saringan kawat (mesh 3–5 mm), dan pengemasan pupuk.',
        'hint' => 'Tujuan: Mengeluarkan pupuk kompos dari Ruang 2 melalui pintu akrilik, mengayak partikel halus, dan menyisakan serat kasar sebagai starter.',
        'required' => [
            'Buka penuh pintu akrilik berengsel pada Ruang 2 komposter',
            'Keluarkan hasil kompos menggunakan sekop kecil atau sendok semen ke dalam wadah penampung',
            'Ayak kompos menggunakan saringan kawat ram (ukuran lubang kawat/mesh 3–5 mm)',
            'Kemas kompos halus ke dalam karung berventilasi untuk pupuk tanaman berkualitas tinggi',
            'Masukkan sisa serat kasar hasil ayakan kembali ke dasar Ruang 2 sebagai starter mikroba kaya inokulum untuk siklus berikutnya',
        ],
        'tips' => 'Kompos matang dapat langsung dicampurkan dengan tanah pot (perbandingan 1:3) untuk media tanam yang kaya nutrisi dan mikroorganisme bermanfaat.',
        'sensor_note' => 'Setelah Ruang 2 dibersihkan, Anda dapat memulai siklus pengomposan berikutnya dari Tahap 1.',
    ],
];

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

$dashboardStages = [];
foreach ($stages as $stage) {
    $order  = (int)$stage['urutan'];
    $status = $stage['status'] ?? 'belum';
    if ($status === 'sedang') {
        $state = 'active';
    } elseif ($status === 'selesai') {
        $state = 'done';
    } else {
        if (!$isProcessActive && $order === 1) {
            $state = 'ready';
        } else {
            $state = 'locked';
        }
    }
    $visual = $stageVisuals[$order] ?? $stageVisuals[1];
    $dashboardStages[] = [
        'id_stage'       => (int)$stage['id_stage'],
        'order'          => $order,
        'label'          => $stage['nama_tahap'],
        'deskripsi'      => $stage['deskripsi'],
        'edukasi'        => $stage['edukasi'],
        'photo_guide'    => $visual['photo_guide'],
        'hint'           => $visual['hint'] ?? '',
        'required'       => $visual['required'] ?? [],
        'tips'           => $visual['tips'] ?? '',
        'sensor_note'    => $visual['sensor_note'] ?? '',
        'state'          => $state,
        'status'         => $status,
        'note'           => $stage['note'] ?? '',
        'updated_at'     => $stage['updated_at'] ?? '',
        'is_optional'    => !empty($stage['is_optional']),
        'stage'          => $stage,
    ];
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=5.0">
    <title>8 Tahap Kompos - Smart Komposter</title>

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
            <a class="nav-item active" href="tahapan.php">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg>
                <span>8 Tahap Kompos</span>
            </a>
            <a class="nav-item" href="kematangan.php">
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
                <span class="eyebrow">Panduan Edukasi Alur Sekuensial</span>
                <h1>8 Tahapan Alur Pengomposan</h1>
                <p class="muted section-subtitle">Panduan langkah-demi-langkah bagi pemula dari pemilahan sampah dapur hingga panen pupuk organik matang.</p>
            </div>
            <div class="last-update">
                <span class="last-update-title">Status Siklus Saat Ini</span>
                <strong><?= $isProcessActive ? 'Hari ke-' . (int)$ageDays . ' (Aktif)' : 'Belum Dimulai' ?></strong>
                <small class="connection-age"><?= $isProcessActive ? 'Tahap ' . (int)$activeStageOrder . ' sedang berjalan' : 'Mulai siklus pengomposan melalui Tahap 1 di bawah atau menu Monitoring &amp; Kontrol' ?></small>
            </div>
        </header>

        <!-- SECTION ALUR EDUKASI 8 TAHAPAN PENGOMPOSAN -->
        <section class="card stage-management-section" id="tahapanPengomposan">
            <div class="stage-section-header">
                <div>
                    <h2>Progres Alur Komposter 2 Ruang</h2>
                    <p class="muted section-subtitle">Ikuti langkah secara berurutan agar mikroorganisme pengurai bekerja optimal dan menghasilkan kompos berkualitas tinggi.</p>
                </div>
                <div class="stage-overall-progress">
                    <div class="progress-stats">
                        <span class="progress-label">Progres Tahapan</span>
                        <strong class="progress-value"><?= $doneCount ?> dari <?= $totalStages ?> Tahap Selesai (<?= $stageProgressPercent ?>%)</strong>
                    </div>
                    <div class="stage-progress-bar-wrap">
                        <div class="stage-progress-bar-fill" style="width: <?= $stageProgressPercent ?>%;"></div>
                    </div>
                </div>
            </div>

            <!-- Stepper Navigasi Horizontal 8 Langkah -->
            <div class="stage-stepper-container">
                <div class="stage-stepper-track">
                    <?php foreach ($dashboardStages as $step): ?>
                        <?php $isSelected = ($step['order'] === (int)$activeStageOrder); ?>
                        <button type="button" 
                                class="stepper-step <?= htmlspecialchars($step['state']) ?> <?= $isSelected ? 'is-selected' : '' ?>" 
                                data-step-order="<?= (int)$step['order'] ?>">
                            <div class="stepper-circle">
                                <span><?= (int)$step['order'] ?></span>
                            </div>
                            <span class="stepper-title"><?= htmlspecialchars($step['label']) ?></span>
                            <span class="stepper-badge <?= htmlspecialchars($step['state']) ?>">
                                <?php
                                if ($step['state'] === 'done') echo 'Selesai';
                                elseif ($step['state'] === 'active') echo 'Aktif';
                                elseif ($step['state'] === 'ready') echo 'Siap Dimulai';
                                else echo 'Terkunci';
                                ?>
                            </span>
                        </button>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- Panel Sorotan Tahap Terpilih (Hero Stage Card) -->
            <div class="stage-hero-display" id="stageHeroDisplay" data-active-order="<?= (int)$activeStageOrder ?>">
                <?php foreach ($dashboardStages as $step): ?>
                    <?php $isHero = ($step['order'] === (int)$activeStageOrder); ?>
                    <article class="stage-hero-card <?= $isHero ? 'is-visible' : 'hidden' ?>" 
                             id="stage-hero-<?= (int)$step['order'] ?>" 
                             data-order="<?= (int)$step['order'] ?>">
                        
                        <!-- 1. Baris Header Penuh: Judul & Ringkasan Tahap -->
                        <div class="hero-stage-top-header">
                            <div class="hero-stage-meta">
                                <span class="hero-step-tag">Tahap <?= (int)$step['order'] ?> dari 8</span>
                                <span class="badge <?= $step['state'] === 'done' ? 'success' : ($step['state'] === 'active' ? 'warning' : ($step['state'] === 'ready' ? 'info' : 'secondary')) ?>">
                                    <?php
                                    if ($step['state'] === 'done') echo 'Selesai';
                                    elseif ($step['state'] === 'active') echo 'Aktif Berjalan';
                                    elseif ($step['state'] === 'ready') echo 'Siap Dimulai';
                                    else echo 'Terkunci';
                                    ?>
                                </span>
                            </div>
                            <h3 class="hero-stage-name"><?= htmlspecialchars($step['label']) ?></h3>
                            <p class="hero-stage-desc"><?= htmlspecialchars($step['deskripsi']) ?></p>
                        </div>

                        <!-- 2. Baris Body 2 Kolom Seimbang (Foto Statis Kiri | Panduan Kanan) -->
                        <div class="hero-stage-body-grid">
                            <!-- Kolom Kiri: Wadah Gambar (Utuh / Uncropped & Tidak Sticky) -->
                            <div class="hero-stage-media">
                                <?php $stageImg = getStageImagePath((int)$step['order']); ?>
                                <?php if ($stageImg): ?>
                                    <div class="stage-image-container">
                                        <img src="<?= htmlspecialchars($stageImg) ?>" 
                                             alt="Foto Dokumentasi Tahap <?= (int)$step['order'] ?>: <?= htmlspecialchars($step['label']) ?>" 
                                             class="stage-real-image" 
                                             width="400" 
                                             height="300" 
                                             loading="lazy">
                                        <div class="stage-image-overlay-info">
                                            <span class="image-stage-tag">Tahap <?= (int)$step['order'] ?></span>
                                        </div>
                                        <div class="slot-state-badge <?= htmlspecialchars($step['state']) ?>">
                                            <?php
                                            if ($step['state'] === 'done') echo 'Tahap Sudah Selesai';
                                            elseif ($step['state'] === 'active') echo 'Tahap Sedang Dikerjakan';
                                            elseif ($step['state'] === 'ready') echo 'Tahap Siap Dimulai';
                                            else echo 'Tahap Masih Terkunci';
                                            ?>
                                        </div>
                                    </div>
                                <?php else: ?>
                                    <div class="wireframe-image-slot">
                                        <div class="wireframe-slot-header">
                                            <span class="slot-badge">Wadah Foto Tahap <?= (int)$step['order'] ?></span>
                                            <span class="slot-badge" style="background: var(--slate-100); color: var(--slate-700);">Rasio 4:3</span>
                                        </div>
                                        <div class="wireframe-slot-body">
                                            <svg class="wireframe-camera-icon" width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" aria-hidden="true">
                                                <rect x="3" y="3" width="18" height="18" rx="3" ry="3"/>
                                                <circle cx="8.5" cy="8.5" r="1.5"/>
                                                <polyline points="21 15 16 10 5 21"/>
                                            </svg>
                                            <strong class="slot-title">Foto Dokumentasi: Tahap <?= (int)$step['order'] ?></strong>
                                            <p class="slot-hint"><?= htmlspecialchars($step['photo_guide']) ?></p>
                                            <span class="slot-status-tag pending">[Slot Siap Diisi Foto Riil: Stage <?= (int)$step['order'] ?>.jpg]</span>
                                        </div>
                                        <div class="slot-state-badge <?= htmlspecialchars($step['state']) ?>">
                                            <?php
                                            if ($step['state'] === 'done') echo 'Tahap Sudah Selesai';
                                            elseif ($step['state'] === 'active') echo 'Tahap Sedang Dikerjakan';
                                            elseif ($step['state'] === 'ready') echo 'Tahap Siap Dimulai';
                                            else echo 'Tahap Masih Terkunci';
                                            ?>
                                        </div>
                                    </div>
                                <?php endif; ?>
                                <?php if (!empty($step['note'])): ?>
                                    <div class="stage-log-note">
                                        <strong>Catatan Aktivitas Pengguna:</strong>
                                        <p><?= htmlspecialchars($step['note']) ?></p>
                                    </div>
                                <?php endif; ?>
                            </div>

                            <!-- Kolom Kanan: Panduan Komprehensif -->
                            <div class="hero-stage-content">
                                <!-- Poin Tindakan Wajib -->
                                <?php if (!empty($step['required'])): ?>
                                    <div class="stage-info-box guide-box">
                                        <div class="box-title">Tindakan Fisik yang Harus Dilakukan:</div>
                                        <ul class="stage-checklist-items">
                                            <?php foreach ($step['required'] as $req): ?>
                                                 <li><?= htmlspecialchars($req) ?></li>
                                            <?php endforeach; ?>
                                        </ul>
                                    </div>
                                <?php endif; ?>

                                <!-- Sub-grid: Edukasi & Sensor -->
                                <div class="stage-boxes-row">
                                    <!-- Edukasi & Prinsip Pengomposan -->
                                    <div class="stage-info-box edu-box">
                                        <div class="box-title">Dasar Edukasi &amp; Pengetahuan:</div>
                                        <p><?= htmlspecialchars($step['edukasi']) ?></p>
                                        <?php if (!empty($step['tips'])): ?>
                                            <div class="stage-sub-tip"><strong>Tips Praktis:</strong> <?= htmlspecialchars($step['tips']) ?></div>
                                        <?php endif; ?>
                                    </div>

                                    <!-- Peran Sensor & Mesin Otomatis -->
                                    <?php if (!empty($step['sensor_note'])): ?>
                                        <div class="stage-info-box sensor-box">
                                            <div class="box-title">Peran Sensor &amp; Mesin Komposter:</div>
                                            <p><?= htmlspecialchars($step['sensor_note']) ?></p>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <!-- 3. Baris Bawah Penuh: Tombol Aksi Maju Tahap (Selalu 1 Tombol Mulai Siklus di Tahap 1) -->
                        <?php
                        $showActionsBar = $isProcessActive || $step['order'] > 1;
                        if ($showActionsBar):
                        ?>
                        <!-- 3. Baris Bawah Penuh: Tombol Aksi Tahap -->
                        <div class="hero-stage-actions">
                            <div id="stageActionMessage-<?= (int)$step['order'] ?>" class="mini-message"></div>

                            <?php if (!$isProcessActive && $step['order'] === 1): ?>
                                <div class="stage-status-notice unstarted-notice">
                                    <strong>Siklus Belum Dimulai:</strong> Masukkan sampah organik yang telah dipilah ke dalam komposter. Klik tombol di bawah ini untuk memulai pencatatan hari (Hari ke-0) dan mengaktifkan Tahap 1 secara resmi.
                                </div>
                                <button type="button" 
                                        class="btn primary large-btn btn-trigger-start-process">
                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="vertical-align:-3px; margin-right:6px;" aria-hidden="true"><polygon points="5 3 19 12 5 21 5 3"/></svg>
                                    Mulai Siklus Pengomposan (Mulai Tahap 1)
                                </button>
                            <?php elseif ($step['state'] === 'active'): ?>
                                <button type="button" 
                                        class="btn primary large-btn btn-advance-stage" 
                                         data-stage-id="<?= (int)$step['id_stage'] ?>"
                                         data-stage-order="<?= (int)$step['order'] ?>"
                                         data-stage-name="<?= htmlspecialchars($step['label']) ?>">
                                    Konfirmasi Selesai &amp; Lanjut ke Tahap Berikutnya
                                </button>
                            <?php elseif ($step['state'] === 'done'): ?>
                                <div class="stage-status-notice done-notice">
                                    <span>Tahap ini telah selesai dikerjakan. Alur tahapan bersifat sekuensial dan terus berjalan maju.</span>
                                </div>
                            <?php elseif (!$isProcessActive): ?>
                                <div class="stage-status-notice locked-notice split-notice">
                                    <span>Siklus pengomposan belum dimulai. Silakan buka <strong>Tahap 1</strong> terlebih dahulu untuk memulai siklus.</span>
                                    <button type="button" class="btn small secondary btn-inspect-stage" data-inspect-order="1">Kembali ke Tahap 1</button>
                                </div>
                            <?php else: ?>
                                <div class="stage-status-notice locked-notice">
                                    <span>Tahap ini masih terkunci. Harap tuntaskan tahap sebelumnya terlebih dahulu agar media terfermentasi sempurna.</span>
                                </div>
                            <?php endif; ?>

                            <!-- Aksi Berkala untuk Tahap 5 -->
                            <?php if ($step['order'] === 5): ?>
                                <div class="repeatable-actions-bar">
                                    <div class="repeatable-label">Aksi Pemeliharaan Rutin (Dapat Dicatat Berulang Kali):</div>
                                    <div class="repeatable-btns">
                                        <button type="button" 
                                                class="btn secondary small-btn btn-manual-action" 
                                                data-stage-id="<?= (int)$step['id_stage'] ?>" 
                                                data-action-name="Pengadukan Media Kompos">
                                            Catat Pengadukan Hari Ini
                                        </button>
                                        <button type="button" 
                                                class="btn secondary small-btn btn-manual-action" 
                                                data-stage-id="<?= (int)$step['id_stage'] ?>" 
                                                data-action-name="Aerasi & Pengecekan Suhu/Kelembaban">
                                            Catat Aerasi Kipas
                                        </button>
                                        <a href="index.php#controlSection" class="btn small-btn outline-btn">
                                            Buka Tombol Motor &amp; Kipas
                                        </a>
                                    </div>
                                </div>
                            <?php elseif ($step['order'] === 7): ?>
                                <div class="repeatable-actions-bar">
                                    <a href="kematangan.php" class="btn primary small-btn">
                                        Buka Halaman Uji Kematangan Kompos (SNI)
                                    </a>
                                </div>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>

            <!-- Peta Ringkas 8 Tahapan (Grid Overview) -->
            <div class="stage-overview-section">
                <div class="section-title">
                    <div>
                        <h3>Peta Keseluruhan 8 Tahap Pengomposan</h3>
                        <p class="muted section-subtitle">Klik kartu atau nomor tahap mana saja di atas untuk membuka panduan edukasi lengkapnya.</p>
                    </div>
                    <span class="badge info">Navigasi Langsung</span>
                </div>
                <div class="stage-card-grid">
                    <?php foreach ($dashboardStages as $step): ?>
                        <?php $isActiveCard = ($step['order'] === (int)$activeStageOrder); ?>
                        <div class="stage-mini-card <?= htmlspecialchars($step['state']) ?> <?= $isActiveCard ? 'is-active-card' : '' ?>" 
                             data-card-order="<?= (int)$step['order'] ?>">
                            <div class="mini-card-top">
                                <span class="mini-card-order">Tahap 0<?= (int)$step['order'] ?></span>
                                <span class="stage-badge-tag <?= htmlspecialchars($step['state']) ?>">
                                    <?php
                                    if ($step['state'] === 'done') echo 'Selesai';
                                    elseif ($step['state'] === 'active') echo 'Sedang Aktif';
                                    elseif ($step['state'] === 'ready') echo 'Siap Dimulai';
                                    else echo 'Terkunci';
                                    ?>
                                </span>
                            </div>
                            <?php $miniImg = getStageImagePath((int)$step['order']); ?>
                            <?php if ($miniImg): ?>
                                <div class="mini-card-image-slot">
                                    <img src="<?= htmlspecialchars($miniImg) ?>" 
                                         alt="Thumbnail Tahap <?= (int)$step['order'] ?>" 
                                         class="mini-card-real-image" 
                                         width="200" 
                                         height="150" 
                                         loading="lazy">
                                </div>
                            <?php else: ?>
                                <div class="mini-card-wireframe-slot">
                                    <span class="slot-text-tiny">Wadah Foto Tahap 0<?= (int)$step['order'] ?></span>
                                </div>
                            <?php endif; ?>
                            <h4 class="mini-card-title"><?= htmlspecialchars($step['label']) ?></h4>
                            <p class="mini-card-desc"><?= htmlspecialchars($step['hint']) ?></p>
                            <button type="button" class="btn small mini-card-btn btn-inspect-stage" data-inspect-order="<?= (int)$step['order'] ?>">
                                Buka Panduan Tahap Ini
                            </button>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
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
