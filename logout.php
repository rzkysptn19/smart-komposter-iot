<?php
/**
 * logout.php
 * Proses logout: hapus semua data session lalu redirect ke halaman login.
 * Dilengkapi proteksi Logout CSRF.
 */
require_once __DIR__ . '/includes/csrf.php';
startSecureSession();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$csrfToken = generateCsrfToken();
$token = $_POST['csrf_token'] ?? ($_GET['csrf_token'] ?? '');

// Jika dipicu via POST valid atau GET dengan token CSRF valid
if (($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrfToken()) ||
    ($_SERVER['REQUEST_METHOD'] === 'GET' && !empty($token) && hash_equals($_SESSION['csrf_token'], $token))) {

    session_unset();
    session_destroy();

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }

    header('Location: login.php');
    exit;
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Konfirmasi Keluar - Smart Komposter</title>
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body class="login-body">
    <main class="login-card">
        <div class="brand-mark" style="color: var(--amber-600); background: var(--amber-50); border-color: var(--amber-border);">
            <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/>
                <line x1="12" y1="9" x2="12" y2="13"/>
                <line x1="12" y1="17" x2="12.01" y2="17"/>
            </svg>
        </div>
        <h1>Konfirmasi Keluar</h1>
        <p>Apakah Anda yakin ingin mengakhiri sesi dan keluar dari akun Smart Komposter?</p>

        <form method="POST" action="logout.php" class="logout-form">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
            <button type="submit" class="btn danger full">Ya, Keluar Sekarang</button>
            <a href="index.php" class="btn secondary full logout-cancel-link">Batal &amp; Kembali ke Dashboard</a>
        </form>
    </main>
</body>
</html>
