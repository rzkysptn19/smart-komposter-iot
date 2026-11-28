<?php
/**
 * includes/csrf.php
 * Helper untuk membuat dan memverifikasi CSRF token berbasis session.
 *
 * Digunakan oleh:
 *  - Halaman PHP yang punya form POST (kalibrasi_sensor.php, dll.)
 *  - API endpoint yang dipanggil oleh fetch() dari dashboard (via header X-CSRF-Token)
 *
 * Cara pakai di halaman PHP:
 *   require_once __DIR__ . '/csrf.php';
 *   $csrfToken = generateCsrfToken();
 *   // Di form: <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
 *
 * Cara pakai di API (session endpoint):
 *   require_once __DIR__ . '/../includes/csrf.php';
 *   verifyCsrfTokenOrFail();
 */

/**
 * Inisialisasi sesi dengan konfigurasi cookie yang aman.
 */
function startSecureSession(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                   || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443);

        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'domain'   => '',
            'secure'   => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
        ini_set('session.use_strict_mode', '1');
        session_start();
    }
}

/**
 * Buat atau kembalikan CSRF token yang disimpan di session.
 * Token tidak akan diperbarui selama session aktif.
 */
function generateCsrfToken(): string
{
    startSecureSession();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Verifikasi CSRF token yang dikirim oleh klien.
 * Mendukung tiga cara pengiriman:
 *  1. Header HTTP X-CSRF-Token (untuk fetch/AJAX)
 *  2. POST field csrf_token (untuk form HTML biasa)
 *  3. JSON body field csrf_token
 *
 * @return bool true jika valid
 */
function verifyCsrfToken(): bool
{
    startSecureSession();
    $expected = $_SESSION['csrf_token'] ?? '';
    if ($expected === '') return false;

    // Cek header terlebih dahulu (fetch/AJAX), lalu POST field, lalu JSON body
    $provided = '';
    if (isset($_SERVER['HTTP_X_CSRF_TOKEN'])) {
        $provided = trim($_SERVER['HTTP_X_CSRF_TOKEN']);
    } elseif (isset($_POST['csrf_token'])) {
        $provided = trim($_POST['csrf_token']);
    } else {
        $raw = file_get_contents('php://input');
        if ($raw !== false && $raw !== '') {
            $json = json_decode($raw, true);
            if (is_array($json) && !empty($json['csrf_token'])) {
                $provided = trim((string)$json['csrf_token']);
            }
        }
    }

    return $provided !== '' && hash_equals($expected, $provided);
}

/**
 * Verifikasi CSRF token dan langsung terminate dengan JSON 403 jika tidak valid.
 * Digunakan di API endpoint session-protected.
 */
function verifyCsrfTokenOrFail(): void
{
    if (!verifyCsrfToken()) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'Permintaan ditolak: token keamanan tidak valid atau sudah kedaluwarsa. Muat ulang halaman dan coba lagi.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
}
