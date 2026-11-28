<?php
/**
 * login.php
 * Halaman autentikasi pengguna.
 * Menggunakan bcrypt (password_verify), rate-limiting, dan session yang aman.
 */
require_once __DIR__ . '/includes/csrf.php';
startSecureSession();

// Jika sudah login, langsung ke dashboard
if (isset($_SESSION['user_id'])) {
    header('Location: index.php');
    exit;
}

// Security headers
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data:;");
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');

require_once __DIR__ . '/includes/db.php';

$error = '';
$clientIp = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

// Inisialisasi pelacakan brute-force berbasis IP di database
$throttle = [];
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS login_throttle (
        ip_address VARCHAR(45) PRIMARY KEY,
        attempts INT NOT NULL DEFAULT 1,
        locked_until INT NOT NULL DEFAULT 0,
        last_attempt INT NOT NULL DEFAULT 0
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $stmtThrottle = $pdo->prepare('SELECT attempts, locked_until FROM login_throttle WHERE ip_address = ?');
    $stmtThrottle->execute([$clientIp]);
    $throttle = $stmtThrottle->fetch() ?: [];
} catch (Throwable $e) {
    $throttle = [];
}

// Cek apakah IP klien sedang dikunci karena terlalu banyak percobaan gagal
$lockoutUntil = (int)($throttle['locked_until'] ?? 0);
if ($lockoutUntil > time()) {
    $remaining = $lockoutUntil - time();
    $error = "Terlalu banyak percobaan login gagal dari IP Anda ({$clientIp}). Silakan tunggu {$remaining} detik sebelum mencoba lagi.";
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        $error = 'Sesi keamanan tidak valid atau telah kedaluwarsa. Silakan muat ulang halaman.';
    } else {
        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';

        if ($username === '' || $password === '') {
            $error = 'Username dan password wajib diisi.';
        } else {
            $stmt = $pdo->prepare('SELECT id_user, username, password, role FROM users WHERE username = ? LIMIT 1');
            $stmt->execute([$username]);
            $user = $stmt->fetch();

            if ($user && password_verify($password, $user['password'])) {
                // Reset counter percobaan gagal untuk IP ini
                try {
                    $stmtReset = $pdo->prepare('DELETE FROM login_throttle WHERE ip_address = ?');
                    $stmtReset->execute([$clientIp]);
                } catch (Throwable $e) {}

                // Regenerate session ID untuk mencegah session fixation
                session_regenerate_id(true);

                $_SESSION['user_id']  = $user['id_user'];
                $_SESSION['username'] = $user['username'];
                $_SESSION['role']     = $user['role'] ?? 'admin';

                // Peringatkan pengguna jika masih menggunakan kata sandi bawaan / default
                if (in_array($password, ['admin123', 'password'], true)) {
                    $_SESSION['default_password_warning'] = true;
                } else {
                    unset($_SESSION['default_password_warning']);
                }

                header('Location: index.php');
                exit;
            }

            // Catat percobaan gagal berbasis IP (5 kali gagal -> lockout 5 menit)
            $attempts = (int)($throttle['attempts'] ?? 0) + 1;
            $newLockout = $attempts >= 5 ? (time() + 300) : 0;

            try {
                $stmtSave = $pdo->prepare("INSERT INTO login_throttle (ip_address, attempts, locked_until, last_attempt)
                    VALUES (?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE attempts = VALUES(attempts), locked_until = VALUES(locked_until), last_attempt = VALUES(last_attempt)");
                $stmtSave->execute([$clientIp, $attempts, $newLockout, time()]);
            } catch (Throwable $e) {}

            if ($attempts >= 5) {
                $error = "Terlalu banyak percobaan login gagal dari IP Anda. Akun dikunci sementara selama 5 menit.";
            } else {
                usleep(500_000);
                $remainingAttempts = 5 - $attempts;
                $error = "Username atau password salah. (Sisa percobaan: {$remainingAttempts})";
            }
        }
    }
}

$csrfToken = generateCsrfToken();
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - Smart Komposter</title>
    <link rel="stylesheet" href="assets/css/style.css?v=<?= filemtime(__DIR__ . '/assets/css/style.css') ?>">
</head>
<body class="login-body">
    <main class="login-card">
        <div class="brand-mark">
            <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M12 2L2 7l10 5 10-5-10-5zM2 17l10 5 10-5M2 12l10 5 10-5"/>
            </svg>
        </div>
        <h1>Smart Komposter</h1>
        <p>Masuk untuk memantau dan mengelola proses pengomposan.</p>

        <?php if ($error): ?>
            <div class="alert danger"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
            <label for="loginUsername">Username</label>
            <input type="text" id="loginUsername" name="username" required autocomplete="username" placeholder="">

            <label for="loginPassword">Password</label>
            <input type="password" id="loginPassword" name="password" required autocomplete="current-password" placeholder="">

            <button type="submit" class="btn primary full">Masuk ke Sistem</button>
        </form>
    </main>
</body>
</html>
