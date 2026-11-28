<?php
/**
 * ganti_password.php
 * Halaman untuk mengubah kata sandi akun pengguna.
 * Dilengkapi proteksi CSRF, verifikasi kata sandi lama, dan hashing bcrypt.
 */
require_once __DIR__ . '/includes/csrf.php';
startSecureSession();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

// Security headers
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data:;");
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');

require_once __DIR__ . '/includes/db.php';

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        $error = 'Sesi keamanan tidak valid atau telah kedaluwarsa. Silakan muat ulang halaman.';
    } else {
        $oldPassword     = $_POST['old_password'] ?? '';
        $newPassword     = $_POST['new_password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';

        if ($oldPassword === '' || $newPassword === '' || $confirmPassword === '') {
            $error = 'Semua bidang kata sandi wajib diisi.';
        } elseif (strlen($newPassword) < 8) {
            $error = 'Kata sandi baru minimal harus terdiri dari 8 karakter.';
        } elseif ($newPassword !== $confirmPassword) {
            $error = 'Konfirmasi kata sandi baru tidak cocok.';
        } elseif ($newPassword === $oldPassword) {
            $error = 'Kata sandi baru harus berbeda dengan kata sandi saat ini.';
        } else {
            $stmt = $pdo->prepare('SELECT id_user, password FROM users WHERE id_user = ? LIMIT 1');
            $stmt->execute([(int)$_SESSION['user_id']]);
            $user = $stmt->fetch();

            if (!$user || !password_verify($oldPassword, $user['password'])) {
                $error = 'Kata sandi saat ini (lama) salah.';
            } else {
                $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
                $stmtUpdate = $pdo->prepare('UPDATE users SET password = ? WHERE id_user = ?');
                $stmtUpdate->execute([$newHash, (int)$_SESSION['user_id']]);

                unset($_SESSION['default_password_warning']);
                $success = 'Kata sandi berhasil diperbarui. Silakan kembali ke dashboard atau gunakan kata sandi baru saat login berikutnya.';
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
    <title>Ganti Kata Sandi - Smart Komposter</title>
    <link rel="stylesheet" href="assets/css/style.css?v=<?= filemtime(__DIR__ . '/assets/css/style.css') ?>">
</head>
<body class="login-body">
    <main class="login-card">
        <div class="brand-mark" style="color: var(--emerald-600); background: var(--emerald-50); border-color: var(--emerald-border);">
            <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <rect x="3" y="11" width="18" height="11" rx="2" ry="2"/>
                <path d="M7 11V7a5 5 0 0 1 10 0v4"/>
            </svg>
        </div>
        <h1>Ganti Kata Sandi</h1>
        <p>Perbarui kata sandi akun <?= htmlspecialchars($_SESSION['username'] ?? 'pengguna') ?> untuk menjaga keamanan sistem.</p>

        <?php if ($error): ?>
            <div class="alert danger"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <?php if ($success): ?>
            <div class="alert success"><?= htmlspecialchars($success) ?></div>
        <?php endif; ?>

        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
            
            <label for="oldPassword">Kata Sandi Saat Ini (Lama)</label>
            <input type="password" id="oldPassword" name="old_password" required autocomplete="current-password" placeholder="Masukkan kata sandi lama">

            <label for="newPassword">Kata Sandi Baru</label>
            <input type="password" id="newPassword" name="new_password" required minlength="8" autocomplete="new-password" placeholder="Minimal 8 karakter">

            <label for="confirmPassword">Konfirmasi Kata Sandi Baru</label>
            <input type="password" id="confirmPassword" name="confirm_password" required minlength="8" autocomplete="new-password" placeholder="Ulangi kata sandi baru">

            <button type="submit" class="btn primary full">Simpan Kata Sandi Baru</button>
            <a href="index.php" class="btn secondary full logout-cancel-link" style="margin-top: 0.5rem; text-align: center; display: block; text-decoration: none;">Kembali ke Dashboard</a>
        </form>
    </main>
</body>
</html>
