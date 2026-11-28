<?php
/**
 * kalibrasi_sensor.php
 * Endpoint fallback: Modul Kalibrasi ADC Sensor kini terintegrasi langsung
 * ke dalam modal interaktif Dashboard utama (index.php?open=calibration).
 */
require_once __DIR__ . '/includes/csrf.php';
startSecureSession();
if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

header('Location: index.php?open=calibration');
exit;
