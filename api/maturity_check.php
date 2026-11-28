<?php
/**
 * api/maturity_check.php
 * Menyimpan hasil checklist fisik kematangan kompos dari pengguna.
 * Jika semua 6 indikator terpenuhi, proses kompos ditandai selesai (matang).
 *
 * Method : POST (JSON)
 * Auth   : Session login (user)
 * Body   : {
 *   warna_gelap, bau_tanah, tekstur_gembur,
 *   suhu_tidak_panas, bahan_sulit_dikenali, tidak_berlendir : 0|1,
 *   catatan: string (opsional)
 * }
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

$input  = json_decode(file_get_contents('php://input'), true) ?: [];
$fields = ['warna_gelap', 'bau_tanah', 'tekstur_gembur', 'suhu_tidak_panas', 'bahan_sulit_dikenali', 'tidak_berlendir'];
$values = [];
$score  = 0;

foreach ($fields as $field) {
    $value          = isset($input[$field]) && (int) $input[$field] === 1 ? 1 : 0;
    $values[$field] = $value;
    $score         += $value;
}

$result    = getMaturityCheckResult($score);
$process   = getActiveCompostProcess($pdo);
$processId = $process ? (int) $process['id_process'] : null;
$catatan   = trim($input['catatan'] ?? '');

if (!$processId) {
    jsonResponse([
        'success' => false,
        'message' => 'Belum ada proses pengomposan aktif. Mulai proses terlebih dahulu sebelum menyimpan checklist.',
    ], 400);
}

$pdo->beginTransaction();
try {
    $stmt = $pdo->prepare('INSERT INTO maturity_checks
        (id_process, warna_gelap, bau_tanah, tekstur_gembur, suhu_tidak_panas, bahan_sulit_dikenali, tidak_berlendir, score, hasil, catatan)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $stmt->execute([
        $processId,
        $values['warna_gelap'],
        $values['bau_tanah'],
        $values['tekstur_gembur'],
        $values['suhu_tidak_panas'],
        $values['bahan_sulit_dikenali'],
        $values['tidak_berlendir'],
        $score,
        $result['hasil'],
        $catatan ?: null,
    ]);

    if ($score >= 6) {
        markCompostProcessCompleted($pdo, $processId, $catatan ?: 'Semua tanda fisik terpenuhi. Kompos diverifikasi matang dari dashboard.');
        $message = "Kompos matang: semua tanda fisik terpenuhi (skor {$score}/6). Status kesiapan kompos diperbarui menjadi Kompos Matang, umur proses dihentikan, dan riwayat tahapan diperbarui.";
    } else {
        updateNextMaturityReminder($pdo, $processId, 3);
        setStageProgress($pdo, 6, 'sedang', 'Kompos belum matang karena baru ' . $score . '/6 indikator fisik terpenuhi. Proses pematangan dilanjutkan dan monitoring tetap berjalan.');
        setStageProgress($pdo, 7, 'belum',  'Kompos belum dinyatakan matang. Lakukan pengecekan fisik ulang setelah 3 hari.');
        setStageProgress($pdo, 8, 'belum',  'Tahap panen belum dapat dibuka sebelum semua tanda kematangan terpenuhi.');
        $message = "Kompos belum matang: baru {$score}/6 tanda fisik terpenuhi. Proses tidak diulang dari hari ke-0; monitoring suhu dan kelembaban tetap dilanjutkan. Notifikasi cek ulang akan dikirim kembali setelah 3 hari.";
    }

    $notifStmt = $pdo->prepare('INSERT INTO notification_log (jenis, status_kondisi, pesan, telegram_sent) VALUES (?, ?, ?, 0)');
    $notifStmt->execute(['kematangan', $result['hasil'], $message]);
    $notifId = (int)$pdo->lastInsertId();

    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    jsonResponse(['success' => false, 'message' => $e->getMessage()], 500);
}

$telegramMessage = "<b>Smart Komposter</b>\n" . $message;
$telegramSent    = sendTelegramNotification($telegramMessage);
if ($telegramSent && !empty($notifId)) {
    try {
        $stmt = $pdo->prepare('UPDATE notification_log SET telegram_sent = 1 WHERE id_notif = ?');
        $stmt->execute([$notifId]);
    } catch (Throwable $e) {}
}

jsonResponse([
    'success'   => true,
    'score'     => $score,
    'hasil'     => $result['hasil'],
    'is_mature' => $score >= 6,
    'message'   => $message,
]);
