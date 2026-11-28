<?php
/**
 * api/calibration.php
 * Endpoint API untuk membaca dan menyimpan kalibrasi sensor kelembaban kapasitif via AJAX Modal.
 *
 * Method : GET (baca data kalibrasi terkini) | POST (simpan kalibrasi)
 * Auth   : Sesi Pengguna Aktif + CSRF Token
 */
require_once __DIR__ . '/../includes/csrf.php';
startSecureSession();
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'Sesi telah berakhir. Silakan login kembali.']);
    exit;
}

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/csrf.php';
initializeApplicationSchema($pdo);

function calAdcInRange(int $value): bool
{
    return $value >= 0 && $value <= 4095;
}

function calIsValidOrder(int $dry, int $ideal, int $wet): bool
{
    return ($dry < $ideal && $ideal < $wet) || ($dry > $ideal && $ideal > $wet);
}

function calCalcPercent(int $adc, int $dry, int $ideal, int $wet): int
{
    if (!calIsValidOrder($dry, $ideal, $wet)) {
        return 0;
    }
    if ($dry < $wet) {
        if ($adc <= $ideal) {
            $percent = ($ideal === $dry) ? 0 : (($adc - $dry) * 50 / ($ideal - $dry));
        } else {
            $percent = 50 + (($adc - $ideal) * 50 / ($wet - $ideal));
        }
    } else {
        if ($adc >= $ideal) {
            $percent = ($ideal === $dry) ? 0 : (($adc - $dry) * 50 / ($ideal - $dry));
        } else {
            $percent = 50 + (($adc - $ideal) * 50 / ($wet - $ideal));
        }
    }
    return max(0, min(100, (int)round($percent)));
}

$defaults = [
    'moisture_dry_adc'                => '370',
    'moisture_ideal_adc'              => '460',
    'moisture_wet_adc'                => '630',
    'moisture_current_adc'            => '0',
    'moisture_current_percent'        => '0',
    'moisture_current_adc_updated_at' => '-',
];
foreach ($defaults as $k => $v) {
    $stmt = $pdo->prepare('INSERT IGNORE INTO app_settings (setting_key, setting_value) VALUES (?, ?)');
    $stmt->execute([$k, $v]);
}

$dryAdc     = (int)getSetting($pdo, 'moisture_dry_adc', '370');
$idealAdc   = (int)getSetting($pdo, 'moisture_ideal_adc', '460');
$wetAdc     = (int)getSetting($pdo, 'moisture_wet_adc', '630');
$currentAdc = (int)getSetting($pdo, 'moisture_current_adc', '0');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (($_SESSION['role'] ?? '') !== 'admin') {
        jsonResponse(['success' => false, 'message' => 'Akses ditolak: Operasi kalibrasi sensor memerlukan hak akses Administrator.'], 403);
    }
    verifyCsrfTokenOrFail();

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = $_POST;
    }

    $action = trim((string)($input['action'] ?? ''));

    try {
        if ($action === 'save_current_dry') {
            if (!calAdcInRange($currentAdc)) {
                throw new RuntimeException('Nilai ADC saat ini belum valid dari ESP32.');
            }
            $dryAdc = $currentAdc;
            setSetting($pdo, 'moisture_dry_adc', (string)$dryAdc);
            $msg = 'Nilai ADC ' . $dryAdc . ' berhasil disimpan sebagai titik KERING.';
        } elseif ($action === 'save_current_ideal') {
            if (!calAdcInRange($currentAdc)) {
                throw new RuntimeException('Nilai ADC saat ini belum valid dari ESP32.');
            }
            $idealAdc = $currentAdc;
            setSetting($pdo, 'moisture_ideal_adc', (string)$idealAdc);
            $msg = 'Nilai ADC ' . $idealAdc . ' berhasil disimpan sebagai titik IDEAL.';
        } elseif ($action === 'save_current_wet') {
            if (!calAdcInRange($currentAdc)) {
                throw new RuntimeException('Nilai ADC saat ini belum valid dari ESP32.');
            }
            $wetAdc = $currentAdc;
            setSetting($pdo, 'moisture_wet_adc', (string)$wetAdc);
            $msg = 'Nilai ADC ' . $wetAdc . ' berhasil disimpan sebagai titik BASAH.';
        } elseif ($action === 'save_manual') {
            $newDry   = (int)($input['dry_adc']   ?? -1);
            $newIdeal = (int)($input['ideal_adc'] ?? -1);
            $newWet   = (int)($input['wet_adc']   ?? -1);

            if (!calAdcInRange($newDry) || !calAdcInRange($newIdeal) || !calAdcInRange($newWet)) {
                throw new RuntimeException('Nilai ADC harus berada pada rentang 0 sampai 4095.');
            }
            if (!calIsValidOrder($newDry, $newIdeal, $newWet)) {
                throw new RuntimeException('Urutan nilai harus konsisten: Kering < Ideal < Basah (atau sebaliknya).');
            }

            $dryAdc   = $newDry;
            $idealAdc = $newIdeal;
            $wetAdc   = $newWet;
            setSetting($pdo, 'moisture_dry_adc',   (string)$dryAdc);
            setSetting($pdo, 'moisture_ideal_adc', (string)$idealAdc);
            setSetting($pdo, 'moisture_wet_adc',   (string)$wetAdc);
            $msg = 'Nilai kalibrasi manual berhasil diperbarui.';
        } elseif ($action === 'reset_default') {
            $dryAdc   = 370;
            $idealAdc = 460;
            $wetAdc   = 630;
            setSetting($pdo, 'moisture_dry_adc',   '370');
            setSetting($pdo, 'moisture_ideal_adc', '460');
            setSetting($pdo, 'moisture_wet_adc',   '630');
            $msg = 'Nilai kalibrasi berhasil dikembalikan ke standar awal (370 / 460 / 630).';
        } else {
            throw new RuntimeException('Aksi kalibrasi tidak dikenal.');
        }

        $currentPercent = calCalcPercent($currentAdc, $dryAdc, $idealAdc, $wetAdc);

        jsonResponse([
            'success'         => true,
            'message'         => $msg,
            'dry_adc'         => $dryAdc,
            'ideal_adc'       => $idealAdc,
            'wet_adc'         => $wetAdc,
            'current_adc'     => $currentAdc,
            'current_percent' => $currentPercent,
            'esp_percent'     => (int)getSetting($pdo, 'moisture_current_percent', '0'),
            'last_update'     => getSetting($pdo, 'moisture_current_adc_updated_at', '-'),
            'order_valid'     => calIsValidOrder($dryAdc, $idealAdc, $wetAdc),
            'order_text'      => $dryAdc < $wetAdc ? 'ADC kecil = kering, ADC besar = basah' : 'ADC besar = kering, ADC kecil = basah',
        ]);
    } catch (Throwable $e) {
        jsonResponse([
            'success' => false,
            'message' => $e->getMessage(),
        ], 422);
    }
}

$currentPercent = calCalcPercent($currentAdc, $dryAdc, $idealAdc, $wetAdc);
$espPercent     = (int)getSetting($pdo, 'moisture_current_percent', '0');
$lastUpdate     = getSetting($pdo, 'moisture_current_adc_updated_at', '-');
$orderValid     = calIsValidOrder($dryAdc, $idealAdc, $wetAdc);
$orderText      = $dryAdc < $wetAdc ? 'ADC kecil = kering, ADC besar = basah' : 'ADC besar = kering, ADC kecil = basah';

jsonResponse([
    'success'         => true,
    'dry_adc'         => $dryAdc,
    'ideal_adc'       => $idealAdc,
    'wet_adc'         => $wetAdc,
    'current_adc'     => $currentAdc,
    'current_percent' => $currentPercent,
    'esp_percent'     => max(0, min(100, $espPercent)),
    'last_update'     => $lastUpdate,
    'order_valid'     => $orderValid,
    'order_text'      => $orderText,
]);
