<?php
/**
 * api/stage_update.php
 * Memperbarui status tahapan proses pengomposan atau mencatat aktivitas manual dari pengguna.
 *
 * Method : POST (JSON)
 * Auth   : Session login (user)
 * Headers: X-CSRF-Token
 *
 * Body A (Majukan Tahap Sekuensial):
 *   { "action": "advance", "id_stage": 1..8, "note": "opsional" }
 *
 * Body B (Catat Aktivitas Manual Berulang):
 *   { "action": "manual_action", "id_stage": 1..8, "action_name": "Pengadukan media kompos", "note": "opsional" }
 *
 * Body C (Set Status Langsung - Backward Compatibility):
 *   { "id_stage": 1..8, "status": "belum"|"sedang"|"selesai" }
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

$input   = json_decode(file_get_contents('php://input'), true) ?: $_POST;
$action  = trim((string)($input['action'] ?? ''));
$idStage = isset($input['id_stage']) ? (int)$input['id_stage'] : 0;
$note    = isset($input['note']) ? trim((string)$input['note']) : null;

if ($idStage < 1 || $idStage > 8) {
    jsonResponse(['success' => false, 'message' => 'Nomor tahap tidak valid (harus 1 sampai 8).'], 400);
}

// Majukan tahap sekuensial
if ($action === 'advance' || $action === 'selesai' || ($action === '' && ($input['status'] ?? '') === 'selesai')) {
    try {
        $result = advanceStage($pdo, $idStage, $note);
        jsonResponse([
            'success'       => true,
            'message'       => $result['message'],
            'current_stage' => $result['current_stage'],
            'next_stage'    => $result['next_stage'],
            'is_all_done'   => $result['is_all_done'],
        ]);
    } catch (Throwable $e) {
        jsonResponse(['success' => false, 'message' => $e->getMessage()], 500);
    }
}

// Catat aktivitas manual berulang
if ($action === 'manual_action') {
    $actionName = trim((string)($input['action_name'] ?? 'Pengadukan / Perawatan'));
    if ($actionName === '') {
        $actionName = 'Aktivitas Manual Kompos';
    }

    try {
        $result = logStageAction($pdo, $idStage, $actionName, $note);
        jsonResponse([
            'success' => true,
            'message' => $result['message'],
        ]);
    } catch (Throwable $e) {
        jsonResponse(['success' => false, 'message' => $e->getMessage()], 500);
    }
}

// Set status manual (fallback kompatibilitas)
$status = $input['status'] ?? 'sedang';
if (!in_array($status, ['belum', 'sedang', 'selesai', 'dilewati'], true)) {
    jsonResponse(['success' => false, 'message' => 'Status tahap tidak valid.'], 400);
}

try {
    $pdo->beginTransaction();

    if ($status === 'sedang') {
        // Jika mengaktifkan satu tahap, ubah tahap lain yang berstatus 'sedang' menjadi 'belum' tanpa menghapus catatan progres
        $stmtRunning = $pdo->query("SELECT id_stage FROM user_stage_progress WHERE status = 'sedang'");
        while ($row = $stmtRunning->fetch()) {
            if ((int)$row['id_stage'] !== $idStage) {
                $stmtReset = $pdo->prepare("UPDATE user_stage_progress SET status = 'belum' WHERE id_stage = ? AND status = 'sedang'");
                $stmtReset->execute([(int)$row['id_stage']]);
            }
        }
    }

    setStageProgress($pdo, $idStage, $status, $note);

    $stageStmt = $pdo->prepare('SELECT nama_tahap FROM process_stages WHERE id_stage = ?');
    $stageStmt->execute([$idStage]);
    $stage     = $stageStmt->fetch();
    $stageName = $stage ? $stage['nama_tahap'] : "Tahap {$idStage}";

    $message = "Tahap {$idStage} ({$stageName}) diperbarui menjadi " . formatStageStatusLabel($status) . '.';

    $notifStmt = $pdo->prepare('INSERT INTO notification_log (jenis, status_kondisi, pesan, telegram_sent) VALUES (?, ?, ?, 0)');
    $notifStmt->execute(['tahapan', 'progress', $message]);

    $pdo->commit();
    jsonResponse(['success' => true, 'message' => $message]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    jsonResponse(['success' => false, 'message' => $e->getMessage()], 500);
}
