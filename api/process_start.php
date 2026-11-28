<?php
/**
 * api/process_start.php
 * Memulai proses pengomposan baru dari hari ke-0.
 * Proses aktif sebelumnya (jika ada) ditandai selesai secara manual.
 *
 * Method : POST (JSON)
 * Auth   : Session login (user)
 * Body   : { "note": string (opsional) }
 */
require_once __DIR__ . '/../includes/csrf.php';
startSecureSession();
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}
if (($_SESSION['role'] ?? '') !== 'admin') {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Akses ditolak: Operasi ini memerlukan hak akses Administrator.'], JSON_UNESCAPED_UNICODE);
    exit;
}

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/csrf.php';
initializeApplicationSchema($pdo);
verifyCsrfTokenOrFail();

$isOnline = isEspOnline($pdo);
$statusNote = $isOnline ? 'Alat ESP32 online.' : 'Catatan: Alat ESP32 sedang offline, data sensor akan mulai terekam saat mikrokontroler terhubung ke WiFi.';

$input = json_decode(file_get_contents('php://input'), true) ?: [];
$note  = trim($input['note'] ?? '');

$activeProcess = $pdo->query("SELECT id_process, started_at FROM compost_process WHERE status = 'aktif' LIMIT 1")->fetch();
$confirm = !empty($input['confirm']);
if ($activeProcess && !$confirm) {
    jsonResponse([
        'success'       => false,
        'needs_confirm' => true,
        'message'       => 'Masih ada siklus kompos aktif yang sedang berjalan. Kirim konfirmasi (confirm: true) untuk menyelesaikan siklus lama dan memulai siklus baru dari Hari ke-0.'
    ], 409);
}

$pdo->beginTransaction();
try {
    $pdo->exec("UPDATE compost_process
        SET status          = 'selesai',
            completed_at    = COALESCE(completed_at, NOW()),
            maturity_status = IF(maturity_status = 'Kompos Matang', maturity_status, 'selesai manual'),
            updated_at      = NOW()
        WHERE status = 'aktif'");

    $stmt = $pdo->prepare('INSERT INTO compost_process (started_at, status, maturity_status, next_check_at, note)
        VALUES (NOW(), "aktif", "berjalan", DATE_ADD(NOW(), INTERVAL 21 DAY), ?)');
    $stmt->execute([$note ?: 'Proses kompos dimulai dari dashboard. Notifikasi pengecekan kematangan pertama dijadwalkan pada hari ke-21.']);

    resetStageProgressForNewProcess($pdo);

    $notifStmt = $pdo->prepare('INSERT INTO notification_log (jenis, status_kondisi, pesan, telegram_sent) VALUES (?, ?, ?, 0)');
    $notifStmt->execute(['proses', 'mulai', 'Siklus pengomposan resmi dimulai. Tahap 1 (Pemilahan Bahan) kini aktif. Umur kompos mulai dihitung dari Hari ke-0.']);

    $pdo->commit();
    jsonResponse([
        'success' => true, 
        'message' => 'Siklus pengomposan berhasil dimulai dari Hari ke-0! Tahap 1 (Pemilahan Bahan) kini aktif. ' . $statusNote
    ]);
} catch (Throwable $e) {
    $pdo->rollBack();
    jsonResponse(['success' => false, 'message' => $e->getMessage()], 500);
}
