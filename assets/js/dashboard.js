// Helper: ambil CSRF token yang di-emit oleh index.php ke window.csrfToken
function getCsrf() {
    return window.csrfToken || '';
}

// Helper: Deteksi dan tangani respons sesi login / CSRF kedaluwarsa secara terpusat
function checkAuthOrCsrfResponse(res, data) {
    if (res && res.status === 401) {
        window.location.href = 'login.php';
        return true;
    }
    if (res && res.status === 403 && data && typeof data.message === 'string' && data.message.toLowerCase().includes('token keamanan')) {
        window.location.reload();
        return true;
    }
    return false;
}

document.addEventListener('DOMContentLoaded', () => {
    const chartCanvas = document.getElementById('monitoringChart');
    const chartEmptyState = document.getElementById('chartEmptyState');
    const chartWrap = document.getElementById('monitoringChartWrap');
    let monitoringChartInstance = null;

    function createChartGradient(ctx, colorTop, colorBottom) {
        const gradient = ctx.createLinearGradient(0, 0, 0, 260);
        gradient.addColorStop(0, colorTop);
        gradient.addColorStop(1, colorBottom);
        return gradient;
    }

    function renderOrUpdateMonitoringChart(labels, temps, moistures) {
        if (!chartCanvas) return;
        const hasData = Array.isArray(labels) && labels.length > 0;

        if (chartEmptyState) chartEmptyState.classList.toggle('hidden', hasData);
        if (chartWrap) chartWrap.classList.toggle('is-empty', !hasData);
        chartCanvas.classList.toggle('hidden', !hasData);

        if (!hasData || !window.Chart) return;

        if (monitoringChartInstance) {
            monitoringChartInstance.data.labels = labels;
            monitoringChartInstance.data.datasets[0].data = temps;
            monitoringChartInstance.data.datasets[1].data = moistures;
            monitoringChartInstance.update('none');
            return;
        }

        const ctx = chartCanvas.getContext('2d');
        const tempFill = createChartGradient(ctx, 'rgba(217, 119, 6, 0.22)', 'rgba(217, 119, 6, 0.01)');
        const moistFill = createChartGradient(ctx, 'rgba(2, 132, 199, 0.20)', 'rgba(2, 132, 199, 0.01)');

        monitoringChartInstance = new Chart(chartCanvas, {
            type: 'line',
            data: {
                labels: labels,
                datasets: [
                    {
                        label: 'Suhu (°C)',
                        data: temps,
                        yAxisID: 'yTemp',
                        borderColor: '#d97706',
                        backgroundColor: tempFill,
                        pointBackgroundColor: '#d97706',
                        pointBorderColor: '#ffffff',
                        pointBorderWidth: 2,
                        pointRadius: 4,
                        pointHoverRadius: 6,
                        fill: true,
                        tension: 0.35,
                        borderWidth: 2.5,
                    },
                    {
                        label: 'Kelembaban (%)',
                        data: moistures,
                        yAxisID: 'yMoist',
                        borderColor: '#0284c7',
                        backgroundColor: moistFill,
                        pointBackgroundColor: '#0284c7',
                        pointBorderColor: '#ffffff',
                        pointBorderWidth: 2,
                        pointRadius: 4,
                        pointHoverRadius: 6,
                        fill: true,
                        tension: 0.35,
                        borderWidth: 2.5,
                    },
                ],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: {
                        position: 'bottom',
                        labels: {
                            usePointStyle: true,
                            padding: 16,
                            font: { size: 12, weight: '600' },
                        },
                    },
                    tooltip: {
                        backgroundColor: '#0f172a',
                        padding: 10,
                        cornerRadius: 8,
                        callbacks: {
                            label: (context) => {
                                const unit = context.dataset.yAxisID === 'yTemp' ? '°C' : '%';
                                return ` ${context.dataset.label.split(' ')[0]}: ${context.parsed.y} ${unit}`;
                            },
                        },
                    },
                },
                scales: {
                    x: {
                        grid: { display: false },
                        ticks: { color: '#64748b', font: { size: 11 } },
                    },
                    yTemp: {
                        type: 'linear',
                        position: 'left',
                        suggestedMin: 20,
                        suggestedMax: 75,
                        grid: { color: 'rgba(148, 163, 184, 0.18)' },
                        ticks: {
                            color: '#c2410c',
                            font: { size: 11, weight: '600' },
                            callback: (val) => `${val}°C`,
                        },
                    },
                    yMoist: {
                        type: 'linear',
                        position: 'right',
                        min: 0,
                        max: 100,
                        grid: { drawOnChartArea: false },
                        ticks: {
                            color: '#0369a1',
                            font: { size: 11, weight: '600' },
                            callback: (val) => `${val}%`,
                        },
                    },
                },
            },
        });
    }

    renderOrUpdateMonitoringChart(
        window.chartLabels || [],
        window.temperatureData || [],
        window.moistureData || []
    );

    const actuatorButtons = Array.from(document.querySelectorAll('.actuator-btn'));
    const controlMessage = document.getElementById('controlMessage');
    const runningTimer = document.getElementById('runningTimer');
    const timerKipas = document.getElementById('timer-kipas');
    const timerPengaduk = document.getElementById('timer-pengaduk');
    const espConnectionBadge = document.getElementById('espConnectionBadge');
    const lastUpdateText = document.getElementById('lastUpdateText');
    const lastUpdateAge = document.getElementById('lastUpdateAge');
    const sensorStatusValue = document.getElementById('statusValue');
    const recommendationText = document.getElementById('recommendationText');
    const temperatureValue = document.getElementById('temperatureValue');
    const moistureValue = document.getElementById('moistureValue');
    const heroTemperatureValue = document.getElementById('heroTemperatureValue');
    const heroMoistureValue = document.getElementById('heroMoistureValue');
    let pollInterval = null;
    let sensorPollInterval = null;
    let activeCommandId = null;
    let espIsOnline = espConnectionBadge ? espConnectionBadge.dataset.espOnline === '1' : false;
    const requiresEspControls = Array.from(document.querySelectorAll('[data-requires-esp="1"]'));

    function showOfflineMessage(targetId = 'controlMessage') {
        const target = document.getElementById(targetId) || controlMessage;
        if (target) {
            target.textContent = 'Aksi ini dikunci karena ESP32 offline. Hubungkan WiFi ESP32 sampai status menjadi Alat Online.';
        }
    }

    function updateEspLockedControls() {
        requiresEspControls.forEach((el) => {
            const keepEnabled = el.id === 'autoModeToggle' && (el.dataset.mode || 'off') === 'on';
            if ('disabled' in el) {
                el.disabled = !espIsOnline && !keepEnabled;
            }
            el.classList.toggle('is-esp-locked', !espIsOnline && !keepEnabled);
        });
        document.querySelectorAll('[data-requires-esp="1"] input, [data-requires-esp="1"] textarea, [data-requires-esp="1"] select').forEach((el) => {
            el.disabled = !espIsOnline;
            el.classList.toggle('is-esp-locked', !espIsOnline);
        });
    }

    function setEspLockedMessage() {
        if (controlMessage && !espIsOnline) {
            controlMessage.textContent = 'Tombol alat dikunci karena ESP32 offline. Hubungkan WiFi ESP32 sampai status menjadi Alat Online.';
        }
    }

    function formatDateTimeReadable(value) {
        if (!value) return 'Belum ada data';
        const normalized = String(value).replace(' ', 'T');
        const date = new Date(normalized);
        if (Number.isNaN(date.getTime())) return value;
        const months = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
        const day = date.getDate();
        const month = months[date.getMonth()];
        const year = date.getFullYear();
        const hours = String(date.getHours()).padStart(2, '0');
        const minutes = String(date.getMinutes()).padStart(2, '0');
        return `${day} ${month} ${year}, ${hours}:${minutes}`;
    }

    function cleanEspMessage(message) {
        if (!message) return '';
        if (message.startsWith('TIMEOUT:')) return ' • Alat terlalu lama merespons. Periksa listrik atau jaringan.';
        if (message.startsWith('STOP_REQUESTED:')) return ' • Tombol OFF sudah ditekan. Menunggu alat berhenti.';
        if (message.startsWith('MANUAL:')) return '';
        if (message.startsWith('AUTO_FAILSAFE:')) return ' • Pengaman otomatis sedang membantu kondisi kompos.';
        return ` • ${message}`;
    }

    function formatSeconds(totalSeconds) {
        const secs = Math.max(0, Number(totalSeconds || 0));
        const mins = Math.floor(secs / 60);
        const rem = secs % 60;
        return `${String(mins).padStart(2, '0')}:${String(rem).padStart(2, '0')}`;
    }

    function timerElementForDevice(device) {
        return device === 'kipas' ? timerKipas : timerPengaduk;
    }

    function hideAllTimers() {
        [timerKipas, timerPengaduk, runningTimer].forEach((el) => {
            if (!el) return;
            el.classList.add('hidden');
            el.textContent = '';
        });
    }

    function updateButtonVisual(btn, state) {
        btn.classList.remove('is-active', 'is-available', 'is-disabled-soft', 'is-waiting', 'is-stop-requested');
        if (state) btn.classList.add(state);
    }

    function setButtonStateIdle() {
        actuatorButtons.forEach((btn) => {
            const isOn = btn.dataset.action === 'ON';
            if (!espIsOnline) {
                btn.disabled = true;
                btn.setAttribute('aria-pressed', 'false');
                updateButtonVisual(btn, 'is-disabled-soft');
                return;
            }
            btn.disabled = !isOn;
            btn.setAttribute('aria-pressed', isOn ? 'false' : 'true');
            updateButtonVisual(btn, isOn ? 'is-available' : 'is-disabled-soft');
        });
    }

    function setButtonStateForDevice(device, status = 'running') {
        if (!espIsOnline && status !== 'running' && status !== 'stop_requested') {
            setButtonStateIdle();
            return;
        }
        actuatorButtons.forEach((btn) => {
            const sameDevice = btn.dataset.device === device;
            const isOn = btn.dataset.action === 'ON';
            const isOff = btn.dataset.action === 'OFF';

            if (isOn) {
                btn.disabled = true;
                btn.setAttribute('aria-pressed', sameDevice ? 'true' : 'false');
                updateButtonVisual(btn, sameDevice ? (status === 'pending' ? 'is-waiting' : 'is-active') : 'is-disabled-soft');
                return;
            }

            if (isOff) {
                btn.disabled = !sameDevice;
                btn.setAttribute('aria-pressed', sameDevice ? 'false' : 'true');
                updateButtonVisual(btn, sameDevice ? (status === 'stop_requested' ? 'is-stop-requested' : 'is-available') : 'is-disabled-soft');
            }
        });
    }

    function renderCommandStatus(command) {
        if (!command) {
            hideAllTimers();
            setButtonStateIdle();
            activeCommandId = null;
            return;
        }

        const label = command.device === 'kipas' ? 'Kipas aerasi' : 'Pengaduk kompos';
        const timerEl = timerElementForDevice(command.device);
        const elapsed = Number(command.elapsed_seconds || 0);
        const remaining = Number(command.remaining_seconds || 0);
        const duration = Number(command.duration || 0);
        const extra = cleanEspMessage(command.esp_message || '');

        hideAllTimers();

        if (command.status === 'pending') {
            if (runningTimer) {
                runningTimer.classList.remove('hidden');
                runningTimer.textContent = `${label}: perintah sudah dikirim, menunggu alat merespons.`;
            }
            if (timerEl) {
                timerEl.classList.remove('hidden');
                timerEl.textContent = 'Waktu akan mulai dihitung saat alat benar-benar menyala.';
            }
            setButtonStateForDevice(command.device, 'pending');
            activeCommandId = Number(command.id_command || 0);
            return;
        }

        if (command.status === 'running') {
            if (runningTimer) {
                runningTimer.classList.remove('hidden');
                const stopNote = command.stop_requested ? ' • Tombol OFF sudah ditekan, menunggu alat berhenti.' : '';
                runningTimer.textContent = `${label}: sedang berjalan.${stopNote}${extra}`;
            }
            if (timerEl) {
                timerEl.classList.remove('hidden');
                timerEl.textContent = `Sudah berjalan: ${formatSeconds(elapsed)} • Batas aman: ${formatSeconds(duration)} • Sisa waktu: ${formatSeconds(remaining)}`;
            }
            setButtonStateForDevice(command.device, command.stop_requested ? 'stop_requested' : 'running');
            activeCommandId = Number(command.id_command || 0);
            return;
        }

        if (command.status === 'done') {
            if (runningTimer) {
                runningTimer.classList.remove('hidden');
                runningTimer.textContent = `${label}: selesai.${extra}`;
            }
            if (timerEl) {
                timerEl.classList.remove('hidden');
                timerEl.textContent = `Total waktu berjalan: ${formatSeconds(elapsed || duration - remaining || 0)}`;
            }
            setButtonStateIdle();
            activeCommandId = null;
            setTimeout(() => hideAllTimers(), 4000);
            return;
        }

        if (command.status === 'failed') {
            if (runningTimer) {
                runningTimer.classList.remove('hidden');
                runningTimer.textContent = `${label}: berhenti atau gagal.${extra}`;
            }
            setButtonStateIdle();
            activeCommandId = null;
            setTimeout(() => hideAllTimers(), 4000);
            return;
        }
    }

    async function pollCommandStatus(idCommand) {
        const suffix = idCommand ? `?id_command=${encodeURIComponent(idCommand)}` : '';
        try {
            const response = await fetch(`api/get_command_status.php${suffix}`);
            const data = await response.json();
            if (!data.success || !data.has_command) {
                renderCommandStatus(null);
                return;
            }
            renderCommandStatus(data.command);
            if (data.command.status === 'done' || data.command.status === 'failed') {
                if (pollInterval) {
                    clearInterval(pollInterval);
                    pollInterval = null;
                }
            }
        } catch (error) {
            if (controlMessage) controlMessage.textContent = 'Gagal membaca status alat.';
        }
    }

    function startStatusPolling(idCommand) {
        activeCommandId = idCommand || null;
        if (pollInterval) clearInterval(pollInterval);
        pollCommandStatus(activeCommandId);
        pollInterval = setInterval(() => pollCommandStatus(activeCommandId), 1000);
    }

    function formatAge(seconds) {
        const value = Math.max(0, Number(seconds || 0));
        if (value < 60) return `${value} detik lalu`;
        const minutes = Math.floor(value / 60);
        if (minutes < 60) return `${minutes} menit lalu`;
        const hours = Math.floor(minutes / 60);
        return `${hours} jam lalu`;
    }

    function updateEspConnection(connection) {
        if (!connection) return;
        espIsOnline = connection.status === 'online' || connection.is_online === true;

        if (espConnectionBadge) {
            espConnectionBadge.textContent = connection.label || 'Belum Ada Data';
            espConnectionBadge.dataset.espOnline = espIsOnline ? '1' : '0';
            espConnectionBadge.classList.remove('success', 'warning', 'danger', 'info');
            espConnectionBadge.classList.add(connection.class || 'warning');
        }

        if (lastUpdateText) {
            lastUpdateText.textContent = formatDateTimeReadable(connection.last_seen);
        }

        if (lastUpdateAge) {
            lastUpdateAge.textContent = connection.age_seconds === null || connection.age_seconds === undefined
                ? 'Menunggu data pertama dari alat'
                : `Masuk ${formatAge(connection.age_seconds)}`;
            lastUpdateAge.classList.remove('is-online', 'is-delayed', 'is-offline');
            if (connection.status === 'online') lastUpdateAge.classList.add('is-online');
            if (connection.status === 'delayed') lastUpdateAge.classList.add('is-delayed');
            if (connection.status === 'offline') lastUpdateAge.classList.add('is-offline');
        }

        if (!activeCommandId) setButtonStateIdle();
        updateEspLockedControls();
        const autoModeToggleEl = document.getElementById('autoModeToggle');
        if (autoModeToggleEl) {
            const currentMode = autoModeToggleEl.dataset.mode || 'off';
            autoModeToggleEl.disabled = !espIsOnline && currentMode !== 'on';
        }
        if (!espIsOnline) setEspLockedMessage();
    }

    function updateLatestSensor(latest) {
        if (!latest) return;
        if (sensorStatusValue && latest.status_kondisi) sensorStatusValue.textContent = latest.status_kondisi;
        if (recommendationText && latest.rekomendasi) recommendationText.textContent = latest.rekomendasi;
        if (temperatureValue && latest.suhu !== undefined && latest.suhu !== null) temperatureValue.textContent = latest.suhu;
        if (moistureValue && latest.kelembaban !== undefined && latest.kelembaban !== null) moistureValue.textContent = latest.kelembaban;
        if (heroTemperatureValue && latest.suhu !== undefined && latest.suhu !== null) heroTemperatureValue.textContent = `${latest.suhu}°C`;
        if (heroMoistureValue && latest.kelembaban !== undefined && latest.kelembaban !== null) heroMoistureValue.textContent = `${latest.kelembaban}%`;
    }

    function updateWifiPageState(connection) {
        if (!connection) return;
        const onlineNow = connection.status === 'online' || connection.is_online === true;
        const ssidEl = document.getElementById('wifiCurrentSsid');
        const ipEl = document.getElementById('wifiCurrentLocalIp');
        const seenEl = document.getElementById('wifiLastSeenText');
        const pillEl = document.getElementById('wifiOnlineStatusPill');
        const bannerEl = document.getElementById('wifiModeBanner');
        const bannerTitleEl = document.getElementById('wifiModeBannerTitle');
        const bannerDescEl = document.getElementById('wifiModeBannerDesc');
        const submitBtnEl = document.getElementById('wifiSwitchSubmitBtn');
        const resetBtnEl = document.getElementById('wifiResetPortalBtn');

        if (ssidEl) ssidEl.textContent = connection.wifi_ssid || 'Belum Terhubung';
        if (ipEl) ipEl.textContent = connection.local_ip || '-';
        if (seenEl && connection.last_seen) {
            seenEl.textContent = `Terakhir terhubung: ${formatDateTimeReadable(connection.last_seen)} WITA`;
        }
        if (pillEl) {
            pillEl.className = `badge ${onlineNow ? 'success' : 'secondary'}`;
            pillEl.textContent = onlineNow ? 'Siap Ganti Wi-Fi Jarak Jauh' : 'Mode Koneksi Awal / Langsung';
        }
        if (bannerEl && bannerTitleEl && bannerDescEl) {
            const currentMode = bannerEl.classList.contains('is-online') ? 'online' : 'offline';
            const newMode = onlineNow ? 'online' : 'offline';
            if (currentMode !== newMode) {
                bannerEl.className = `wifi-mode-banner ${onlineNow ? 'is-online' : 'is-offline'}`;
                bannerTitleEl.textContent = onlineNow
                    ? 'Mode Alat Online: Siap Ganti Wi-Fi Tanpa Kabel'
                    : 'Mode Koneksi Awal / Alat Offline: Tetap Atur Langsung di Halaman Ini';
                bannerDescEl.innerHTML = onlineNow
                    ? 'Isi nama &amp; kata sandi Wi-Fi baru di bawah untuk memindahkan ESP32 ke router atau hotspot lain secara jarak jauh.'
                    : 'Sambungkan Wi-Fi HP/laptop ke hotspot <strong>SmartKomposter-Setup</strong> (sandi: <code>komposter123</code>) atau colok kabel USB ESP32, lalu scan, isi, dan simpan langsung dari form ini.';
            }
        }
        if (submitBtnEl) {
            submitBtnEl.textContent = onlineNow
                ? 'Simpan & Ganti Wi-Fi Alat (Jarak Jauh)'
                : 'Simpan & Sambungkan Wi-Fi Alat (Lewat Hotspot)';
        }
        if (resetBtnEl) {
            resetBtnEl.style.display = onlineNow ? '' : 'none';
        }
    }

    async function pollLatestSensor() {
        try {
            const response = await fetch('api/get_latest.php', { cache: 'no-store' });
            const data = await response.json();
            if (!data.success) return;
            updateEspConnection(data.esp_connection);
            updateLatestSensor(data.latest);
            updateWifiPageState(data.esp_connection);

            if (Array.isArray(data.chart_rows)) {
                const labels = data.chart_rows.map(r => r.waktu);
                const temps = data.chart_rows.map(r => Number(r.suhu));
                const moists = data.chart_rows.map(r => Number(r.kelembaban));
                renderOrUpdateMonitoringChart(labels, temps, moists);
            }
        } catch (error) {
            if (espConnectionBadge) {
                espConnectionBadge.textContent = 'Dashboard Tidak Terhubung';
                espConnectionBadge.classList.remove('success', 'warning', 'danger', 'info');
                espConnectionBadge.classList.add('danger');
            }
            if (lastUpdateAge) {
                lastUpdateAge.textContent = 'Gagal membaca data terbaru dari server';
                lastUpdateAge.classList.remove('is-online', 'is-delayed');
                lastUpdateAge.classList.add('is-offline');
            }
        }
    }

    actuatorButtons.forEach((button) => {
        button.addEventListener('click', async () => {
            if (!espIsOnline) {
                setButtonStateIdle();
                setEspLockedMessage();
                return;
            }
            const device = button.dataset.device;
            const action = button.dataset.action;
            button.disabled = true;
            updateButtonVisual(button, 'is-waiting');
            if (controlMessage) {
                controlMessage.textContent = action === 'ON'
                    ? `Mengirim perintah ON untuk ${device === 'kipas' ? 'kipas' : 'pengaduk'}...`
                    : `Mengirim perintah OFF untuk ${device === 'kipas' ? 'kipas' : 'pengaduk'}...`;
            }

            try {
                const response = await fetch('api/control.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': getCsrf() },
                    body: JSON.stringify({ device, action }),
                });
                const data = await response.json();
                if (checkAuthOrCsrfResponse(response, data)) return;
                if (!data.success) {
                    if (controlMessage) controlMessage.textContent = data.message || 'Perintah gagal dikirim.';
                    await pollCommandStatus(activeCommandId);
                    return;
                }

                if (controlMessage) controlMessage.textContent = data.message || 'Perintah berhasil dikirim.';
                startStatusPolling(data.id_command || activeCommandId || null);
            } catch (error) {
                if (controlMessage) controlMessage.textContent = 'Gagal mengirim perintah.';
                await pollCommandStatus(activeCommandId);
            }
        });
    });

    // cek jika ada command aktif saat halaman dibuka / direfresh
    pollCommandStatus(null).then(() => {
        if (activeCommandId) startStatusPolling(activeCommandId);
        else setButtonStateIdle();
    });

    pollLatestSensor();
    if (sensorPollInterval) clearInterval(sensorPollInterval);
    sensorPollInterval = setInterval(pollLatestSensor, 5000);
    updateEspLockedControls();

    const toggleWifiPassword = document.getElementById('toggleWifiPassword');
    const wifiPasswordInput = document.getElementById('wifiPasswordInput');
    if (toggleWifiPassword && wifiPasswordInput) {
        toggleWifiPassword.addEventListener('click', () => {
            const isPassword = wifiPasswordInput.type === 'password';
            wifiPasswordInput.type = isPassword ? 'text' : 'password';
            toggleWifiPassword.textContent = isPassword ? 'Sembunyikan' : 'Lihat';
        });
    }

    // Controller: Pengaturan Wi-Fi Jarak Jauh (wifi.php)
    const wifiRemoteForm = document.getElementById('wifiRemoteForm');
    // Controller: Pengaturan Wi-Fi Terpadu (Awal & Ganti Wi-Fi di wifi.php)
    const wifiUnifiedForm = document.getElementById('wifiUnifiedForm');
    const wifiConfigMessage = document.getElementById('wifiConfigMessage');
    const wifiResetPortalBtn = document.getElementById('wifiResetPortalBtn');
    const wifiCancelPendingBtn = document.getElementById('wifiCancelPendingBtn');
    const wifiScanHotspotBtn = document.getElementById('wifiScanHotspotBtn');
    const wifiScanSelectWrap = document.getElementById('wifiScanSelectWrap');
    const wifiScannedSelect = document.getElementById('wifiScannedSelect');
    const wifiDirectApBtn = document.getElementById('wifiDirectApBtn');
    const wifiUsbSerialBtn = document.getElementById('wifiUsbSerialBtn');
    const newWifiSsidInput = document.getElementById('newWifiSsid');

    function setWifiMessage(text, statusClass = '') {
        if (!wifiConfigMessage) return;
        wifiConfigMessage.className = statusClass ? `mini-message ${statusClass}` : 'mini-message';
        wifiConfigMessage.textContent = text;
    }

    function getValidatedWifiInput() {
        const ssid = newWifiSsidInput ? newWifiSsidInput.value.trim() : '';
        const password = wifiPasswordInput ? wifiPasswordInput.value : '';
        if (!ssid) {
            setWifiMessage('Masukkan atau pilih nama Wi-Fi (SSID) 2.4GHz terlebih dahulu.', 'status-failed');
            if (newWifiSsidInput) newWifiSsidInput.focus();
            return null;
        }
        return { ssid, password };
    }

    function populateScannedWifiOptions(networks, sourceLabel) {
        if (!wifiScannedSelect || !wifiScanSelectWrap) return;
        wifiScannedSelect.innerHTML = '';
        const placeholder = document.createElement('option');
        placeholder.value = '';
        placeholder.textContent = networks.length > 0
            ? `-- Pilih salah satu dari ${networks.length} Wi-Fi terdeteksi (${sourceLabel}) --`
            : '-- Tidak ada Wi-Fi 2.4GHz terdeteksi di sekitar alat --';
        wifiScannedSelect.appendChild(placeholder);

        networks.forEach((net) => {
            const opt = document.createElement('option');
            opt.value = net.ssid || '';
            const sec = net.open ? 'Terbuka' : 'Terkunci';
            const rssi = typeof net.rssi === 'number' ? ` (${net.rssi} dBm)` : '';
            opt.textContent = `${net.ssid}: ${sec}${rssi}`;
            wifiScannedSelect.appendChild(opt);
        });

        wifiScanSelectWrap.style.display = 'block';
        setWifiMessage(
            networks.length > 0
                ? `Berhasil mendeteksi ${networks.length} jaringan Wi-Fi dari ESP32. Pilih dari daftar atau ketik manual.`
                : 'Scan selesai, tetapi belum ada Wi-Fi sekitar yang terdeteksi. Pastikan router 2.4GHz aktif atau ketik SSID manual.',
            networks.length > 0 ? 'status-done' : ''
        );
    }

    async function sendWifiRemoteAction(payload) {
        if (wifiConfigMessage) {
            wifiConfigMessage.className = 'mini-message';
            wifiConfigMessage.textContent = 'Mengirim pengaturan Wi-Fi ke server...';
        }
        setWifiMessage('Mengirim pengaturan Wi-Fi ke server untuk diteruskan ke ESP32...');
        try {
            const res = await fetch('api/wifi_config.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': getCsrf() },
                body: JSON.stringify(payload),
            });
            const data = await res.json();
            if (checkAuthOrCsrfResponse(res, data)) return;
            if (wifiConfigMessage) {
                wifiConfigMessage.className = `mini-message ${data.success ? 'status-done' : 'status-failed'}`;
                wifiConfigMessage.textContent = data.message || (data.success ? 'Berhasil disimpan.' : 'Gagal memproses permintaan.');
            }
            setWifiMessage(
                data.message || (data.success ? 'Berhasil disimpan.' : 'Gagal memproses permintaan.'),
                data.success ? 'status-done' : 'status-failed'
            );
            if (data.success) {
                setTimeout(() => window.location.reload(), 1400);
            }
        } catch (err) {
            if (wifiConfigMessage) {
                wifiConfigMessage.className = 'mini-message status-failed';
                wifiConfigMessage.textContent = 'Terjadi gangguan jaringan saat menghubungi server.';
            }
            setWifiMessage('Terjadi gangguan jaringan saat menghubungi server.', 'status-failed');
        }
    }

    if (wifiRemoteForm) {
        wifiRemoteForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            const ssidInput = document.getElementById('newWifiSsid');
            const ssid = ssidInput ? ssidInput.value.trim() : '';
            const password = wifiPasswordInput ? wifiPasswordInput.value : '';
            if (!ssid) {
                if (wifiConfigMessage) wifiConfigMessage.textContent = 'Masukkan nama Wi-Fi (SSID) baru terlebih dahulu.';
                return;
            }
            if (!confirm(`Kirim Wi-Fi baru "${ssid}" ke ESP32?\n\nAlat akan merestart dan mencoba terhubung ke jaringan tersebut dalam maksimal 10 detik.`)) {
                return;
            }
            await sendWifiRemoteAction({ action: 'switch', ssid, password });
        });
    }

    async function scanWifiFromHotspot() {
        setWifiMessage('Memindai Wi-Fi sekitar lewat hotspot ESP32 (192.168.4.1)...');
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), 5500);
        try {
            const res = await fetch('http://192.168.4.1/api/scan', {
                method: 'GET',
                cache: 'no-store',
                signal: controller.signal,
            });
            clearTimeout(timer);
            const data = await res.json();
            if (data && data.success && Array.isArray(data.networks)) {
                populateScannedWifiOptions(data.networks, 'Hotspot 192.168.4.1');
                if (data.current_ssid) {
                    const ssidEl = document.getElementById('wifiCurrentSsid');
                    if (ssidEl && !espIsOnline) ssidEl.textContent = data.current_ssid;
                }
                return;
            }
            setWifiMessage('Respon scan dari ESP32 tidak lengkap. Anda tetap bisa mengetik SSID secara manual.', 'status-failed');
        } catch (err) {
            clearTimeout(timer);
            if (window.location.protocol === 'https:') {
                setWifiMessage('Browser memblokir scan lokal 192.168.4.1 dari halaman HTTPS. Ketik nama Wi-Fi secara manual lalu klik "Kirim via Kabel USB", atau akses dashboard lewat alamat HTTP lokal.', 'status-failed');
            } else {
                setWifiMessage('ESP32 tidak merespon di 192.168.4.1. Pastikan HP/laptop Anda sudah terhubung ke hotspot "SmartKomposter-Setup" (sandi: komposter123), atau ketik nama Wi-Fi manual lalu simpan via Kabel USB.', 'status-failed');
            }
        }
    }

    async function sendWifiDirectHotspot(ssid, password) {
        setWifiMessage(`Mengirim Wi-Fi "${ssid}" langsung ke hotspot ESP32 (192.168.4.1)...`);
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), 8000);
        try {
            const res = await fetch('http://192.168.4.1/api/wifi', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ ssid, password }),
                signal: controller.signal,
            });
            clearTimeout(timer);
            const data = await res.json();
            if (data && data.success) {
                setWifiMessage(
                    `${data.message || 'Wi-Fi tersimpan.'} Sambungkan kembali HP/laptop ke Wi-Fi rumah "${ssid}" dan tunggu ±15 detik sampai status berubah menjadi Alat Online.`,
                    'status-done'
                );
            } else {
                setWifiMessage((data && data.message) || 'ESP32 menolak pengaturan Wi-Fi.', 'status-failed');
            }
        } catch (err) {
            clearTimeout(timer);
            if (window.location.protocol === 'https:') {
                setWifiMessage('Halaman HTTPS tidak mengizinkan pengiriman langsung ke http://192.168.4.1. Gunakan tombol "Kirim via Kabel USB (Serial)" di bawah atau buka versi HTTP lokal.', 'status-failed');
            } else {
                setWifiMessage('Gagal menghubungi ESP32 di http://192.168.4.1. Pastikan Wi-Fi HP/laptop tersambung ke hotspot "SmartKomposter-Setup" (sandi: komposter123) terlebih dahulu.', 'status-failed');
            }
        }
    }

    async function sendWifiViaUsbSerial(ssid, password) {
        if (!('serial' in navigator)) {
            setWifiMessage('Browser ini tidak mendukung koneksi USB Serial. Gunakan Google Chrome atau Microsoft Edge pada komputer/laptop untuk mengirim Wi-Fi lewat kabel USB.', 'status-failed');
            return;
        }
        let port = null;
        try {
            setWifiMessage('Pilih port USB ESP32 pada jendela browser yang muncul...');
            port = await navigator.serial.requestPort();
            await port.open({ baudRate: 115200 });
            setWifiMessage(`Mengirim Wi-Fi "${ssid}" lewat kabel USB ke ESP32...`);

            const encoder = new TextEncoder();
            const writer = port.writable.getWriter();
            try {
                const payloadLine = JSON.stringify({ cmd: 'set_wifi', ssid, pass: password }) + '\n';
                await writer.write(encoder.encode(payloadLine));
            } finally {
                writer.releaseLock();
            }

            let feedbackMsg = `Wi-Fi "${ssid}" telah dikirim lewat kabel USB! ESP32 sedang restart dan mencoba terhubung ke jaringan tersebut (±10-15 detik).`;
            if (port.readable) {
                const decoder = new TextDecoder();
                const reader = port.readable.getReader();
                let deadline = Date.now() + 2500;
                let buffer = '';
                try {
                    while (Date.now() < deadline) {
                        const timeoutPromise = new Promise((resolve) => setTimeout(() => resolve({ value: null, done: true, timedOut: true }), Math.max(100, deadline - Date.now())));
                        const res = await Promise.race([reader.read(), timeoutPromise]);
                        if (res.timedOut || res.done) break;
                        if (res.value) {
                            buffer += decoder.decode(res.value, { stream: true });
                            const lines = buffer.split('\n');
                            buffer = lines.pop() || '';
                            for (const rawLine of lines) {
                                const trimmed = rawLine.trim();
                                if (!trimmed.startsWith('{')) continue;
                                try {
                                    const parsed = JSON.parse(trimmed);
                                    if (parsed && parsed.message) {
                                        feedbackMsg = parsed.message;
                                        deadline = 0;
                                        break;
                                    }
                                } catch (_) {}
                            }
                        }
                    }
                } finally {
                    try { await reader.cancel(); } catch (_) {}
                    reader.releaseLock();
                }
            }

            setWifiMessage(feedbackMsg, 'status-done');
        } catch (err) {
            if (err && err.name === 'NotFoundError') {
                setWifiMessage('Pemilihan port USB dibatalkan oleh pengguna.', '');
            } else {
                setWifiMessage('Gagal mengirim lewat kabel USB. Pastikan driver ESP32 terpasang dan Serial Monitor Arduino IDE sedang tertutup.', 'status-failed');
            }
        } finally {
            if (port) {
                try { await port.close(); } catch (_) {}
            }
        }
    }

    if (wifiScanHotspotBtn) {
        wifiScanHotspotBtn.addEventListener('click', scanWifiFromHotspot);
    }

    if (wifiScannedSelect && newWifiSsidInput) {
        wifiScannedSelect.addEventListener('change', (e) => {
            if (e.target.value) {
                newWifiSsidInput.value = e.target.value;
                setWifiMessage(`Wi-Fi "${e.target.value}" dipilih. Masukkan kata sandinya lalu klik simpan.`, '');
            }
        });
    }

    if (wifiUnifiedForm) {
        wifiUnifiedForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            const creds = getValidatedWifiInput();
            if (!creds) return;

            if (espIsOnline) {
                if (!confirm(`Kirim Wi-Fi baru "${creds.ssid}" ke ESP32 dari jarak jauh?\n\nAlat akan restart dan berpindah ke jaringan tersebut dalam maksimal 10 detik.`)) {
                    return;
                }
                await sendWifiRemoteAction({ action: 'switch', ssid: creds.ssid, password: creds.password });
            } else {
                if (!confirm(`Sambungkan ESP32 ke Wi-Fi "${creds.ssid}" langsung lewat hotspot alat (192.168.4.1)?\n\nPastikan HP/laptop Anda sedang tersambung ke hotspot "SmartKomposter-Setup".`)) {
                    return;
                }
                await sendWifiDirectHotspot(creds.ssid, creds.password);
            }
        });
    }

    if (wifiDirectApBtn) {
        wifiDirectApBtn.addEventListener('click', async () => {
            const creds = getValidatedWifiInput();
            if (!creds) return;
            await sendWifiDirectHotspot(creds.ssid, creds.password);
        });
    }

    if (wifiUsbSerialBtn) {
        wifiUsbSerialBtn.addEventListener('click', async () => {
            const creds = getValidatedWifiInput();
            if (!creds) return;
            await sendWifiViaUsbSerial(creds.ssid, creds.password);
        });
    }

    if (wifiResetPortalBtn) {
        wifiResetPortalBtn.addEventListener('click', async () => {
            if (!confirm('Reset Wi-Fi tersimpan pada ESP32 dan buka ulang hotspot "SmartKomposter-Setup"?\n\nAlat akan memutus koneksi Wi-Fi sekarang agar Anda dapat memilih Wi-Fi ulang lewat 192.168.4.1.')) {
                return;
            }
            await sendWifiRemoteAction({ action: 'reset' });
        });
    }

    if (wifiCancelPendingBtn) {
        wifiCancelPendingBtn.addEventListener('click', async () => {
            await sendWifiRemoteAction({ action: 'cancel' });
        });
    }

    const autoModeToggle = document.getElementById('autoModeToggle');
    const autoModeMessage = document.getElementById('autoModeMessage');
    const autoModeBadge = document.getElementById('autoModeBadge');
    const autoModeTitle = document.getElementById('autoModeTitle');
    const autoModeHelp = document.getElementById('autoModeHelp');

    if (autoModeToggle) {
        autoModeToggle.addEventListener('click', async () => {
            const currentMode = autoModeToggle.dataset.mode || 'off';
            const nextMode = currentMode === 'on' ? 'off' : 'on';
            if (nextMode === 'on' && !espIsOnline) {
                if (autoModeMessage) autoModeMessage.textContent = 'Mode otomatis belum bisa dinyalakan karena ESP32 offline.';
                return;
            }
            const confirmText = nextMode === 'on'
                ? 'Aktifkan mode otomatis? Pastikan alat tertutup, sensor terbaca normal, dan alat tidak sedang dibersihkan.'
                : 'Matikan mode otomatis? Sistem tetap membaca data, tetapi kipas/pengaduk hanya berjalan jika tombol manual ditekan.';

            if (!confirm(confirmText)) return;

            autoModeToggle.disabled = true;
            if (autoModeMessage) autoModeMessage.textContent = 'Menyimpan mode otomatis...';

            try {
                const response = await fetch('api/auto_mode.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': getCsrf() },
                    body: JSON.stringify({ mode: nextMode }),
                });
                const data = await response.json();
                if (checkAuthOrCsrfResponse(response, data)) return;

                if (!data.success) {
                    if (autoModeMessage) autoModeMessage.textContent = data.message || 'Gagal mengubah mode otomatis.';
                    return;
                }

                autoModeToggle.dataset.mode = data.mode;
                autoModeToggle.textContent = data.mode === 'on' ? 'Matikan Mode Otomatis' : 'Aktifkan Mode Otomatis';
                autoModeToggle.classList.toggle('primary', data.mode === 'off');
                autoModeToggle.classList.toggle('secondary', data.mode === 'on');

                if (autoModeBadge) {
                    autoModeBadge.textContent = data.mode.toUpperCase();
                    autoModeBadge.classList.toggle('success', data.mode === 'on');
                    autoModeBadge.classList.toggle('warning', data.mode === 'off');
                }

                if (autoModeTitle) {
                    autoModeTitle.textContent = data.mode === 'on' ? 'ON - Pengaman otomatis aktif' : 'OFF - Hanya pantau data';
                }
                if (autoModeHelp) {
                    autoModeHelp.textContent = data.mode === 'on'
                        ? 'Sistem boleh menyalakan kipas atau pengaduk sebentar jika kompos terlalu panas, terlalu basah, atau terlalu kering.'
                        : 'Sistem tetap membaca data dan memberi saran. Kipas dan pengaduk hanya menyala jika tombol manual ditekan.';
                }
                if (autoModeMessage) autoModeMessage.textContent = data.message;
            } catch (error) {
                if (autoModeMessage) autoModeMessage.textContent = 'Gagal mengubah mode otomatis.';
            } finally {
                autoModeToggle.disabled = false;
            }
        });
    }

    // Pemicu Mulai Siklus Pengomposan Baru / Restart Hari ke-0
    const triggerStartBtns = document.querySelectorAll('.btn-trigger-start-process, #startProcessBtn');
    triggerStartBtns.forEach((btn) => {
        btn.addEventListener('click', async (e) => {
            e.preventDefault();
            const target = document.getElementById('processMessage');
            const isRestart = btn.id === 'startProcessBtn' && !btn.classList.contains('small-btn');
            const confirmMsg = isRestart
                ? 'Apakah Anda ingin mengulang hitungan hari proses kompos dari Hari ke-0 lagi? Gunakan ini jika Anda memasukkan bahan kompos baru.'
                : 'Mulai siklus pengomposan baru dari Hari ke-0? Tahap 1 (Pemilahan Bahan) akan diaktifkan dan pencatatan hari proses dimulai.';
            if (!confirm(confirmMsg)) return;

            btn.disabled = true;
            if (target) target.textContent = 'Menyimpan hari mulai proses...';

            try {
                const response = await fetch('api/process_start.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': getCsrf() },
                    body: JSON.stringify({ note: 'Siklus pengomposan dimulai dari dashboard', confirm: true }),
                });
                const data = await response.json();
                if (checkAuthOrCsrfResponse(response, data)) return;
                if (data.success) {
                    window.location.reload();
                } else {
                    if (target) {
                        target.textContent = data.message || 'Gagal memulai proses.';
                    }
                    btn.disabled = false;
                }
            } catch (error) {
                if (target) {
                    target.textContent = 'Gagal memulai proses karena gangguan jaringan.';
                }
                btn.disabled = false;
            }
        });
    });

    const maturityForm = document.getElementById('maturityForm');
    if (maturityForm) {
        maturityForm.addEventListener('submit', async (event) => {
            event.preventDefault();
            const target = document.getElementById('maturityMessage');
            const fields = ['warna_gelap', 'bau_tanah', 'tekstur_gembur', 'suhu_tidak_panas', 'bahan_sulit_dikenali', 'tidak_berlendir'];
            const payload = {};
            let score = 0;
            fields.forEach((field) => {
                const input = maturityForm.querySelector(`[name="${field}"]`);
                const checked = input && input.checked;
                payload[field] = checked ? '1' : '0';
                if (checked) score += 1;
            });
            payload.catatan = score === fields.length
                ? 'Semua tanda fisik terpenuhi. Kompos diverifikasi matang dari dashboard.'
                : `Baru ${score}/${fields.length} tanda fisik terpenuhi. Lanjutkan monitoring beberapa hari dan cek ulang.`;

            if (target) {
                target.textContent = score === fields.length
                    ? 'Semua tanda sudah dicentang. Menyimpan hasil kompos matang...'
                    : `Masih ada tanda yang belum dicentang (${score}/${fields.length}). Menyimpan arahan lanjut monitoring...`;
            }

            try {
                const response = await fetch('api/maturity_check.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': getCsrf() },
                    body: JSON.stringify(payload),
                });
                const data = await response.json();
                if (target) target.textContent = data.message || 'Checklist berhasil disimpan.';
                if (data.success) {
                    setTimeout(() => window.location.reload(), 1100);
                }
            } catch (error) {
                if (target) target.textContent = 'Gagal menyimpan checklist.';
            }
        });
    }

    // Logika Interaktif 8 Tahapan Pengomposan
    const stepperButtons = Array.from(document.querySelectorAll('.stepper-step'));
    const heroCards = Array.from(document.querySelectorAll('.stage-hero-card'));
    const miniCards = Array.from(document.querySelectorAll('.stage-mini-card'));
    const inspectButtons = Array.from(document.querySelectorAll('.btn-inspect-stage'));

    function selectStageView(order) {
        const orderNum = Number(order);
        if (!orderNum) return;

        // Tampilkan kartu hero yang dipilih
        heroCards.forEach((card) => {
            const cardOrder = Number(card.dataset.order);
            const isMatch = cardOrder === orderNum;
            card.classList.toggle('hidden', !isMatch);
            card.classList.toggle('is-visible', isMatch);
        });

        // Tandai step pada stepper
        stepperButtons.forEach((btn) => {
            const btnOrder = Number(btn.dataset.stepOrder);
            btn.classList.toggle('is-selected', btnOrder === orderNum);
        });

        // Tandai kartu mini di overview grid
        miniCards.forEach((card) => {
            const cardOrder = Number(card.dataset.cardOrder);
            card.classList.toggle('is-active-card', cardOrder === orderNum);
        });
    }

    stepperButtons.forEach((btn) => {
        btn.addEventListener('click', () => {
            const order = btn.dataset.stepOrder;
            selectStageView(order);
        });
    });

    inspectButtons.forEach((btn) => {
        btn.addEventListener('click', () => {
            const order = btn.dataset.inspectOrder;
            selectStageView(order);
            const heroDisplay = document.getElementById('stageHeroDisplay');
            if (heroDisplay) {
                heroDisplay.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            }
        });
    });

    // Tombol: Selesaikan Tahap Ini & Lanjut ke Tahap Berikutnya (Sekuensial)
    document.querySelectorAll('.btn-advance-stage').forEach((button) => {
        button.addEventListener('click', async () => {
            const idStage = Number(button.dataset.stageId);
            const order = button.dataset.stageOrder;
            const stageName = button.dataset.stageName || `Tahap ${order}`;
            const targetMsg = document.getElementById(`stageActionMessage-${order}`);

            const confirmed = confirm(
                `Apakah Anda yakin sudah selesai melakukan "${stageName}"?\n\nAlur akan melangkah ke tahap selanjutnya dan tahapan ini akan ditandai selesai.`
            );
            if (!confirmed) return;

            button.disabled = true;
            if (targetMsg) {
                targetMsg.textContent = 'Menyimpan dan memajukan alur tahapan...';
            }

            try {
                const response = await fetch('api/stage_update.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': getCsrf() },
                    body: JSON.stringify({ action: 'advance', id_stage: idStage }),
                });
                const data = await response.json();
                if (checkAuthOrCsrfResponse(response, data)) return;
                if (data.success) {
                    if (targetMsg) targetMsg.textContent = data.message || 'Tahap berhasil diperbarui!';
                    setTimeout(() => window.location.reload(), 700);
                } else {
                    if (targetMsg) targetMsg.textContent = data.message || 'Gagal memperbarui tahapan.';
                    button.disabled = false;
                }
            } catch (error) {
                if (targetMsg) targetMsg.textContent = 'Terjadi kesalahan saat memproses tahapan.';
                button.disabled = false;
            }
        });
    });

    // Tombol: Aksi Manual Berulang (Repeatable Manual Action, misal: Pengadukan/Aerasi)
    document.querySelectorAll('.btn-manual-action').forEach((button) => {
        button.addEventListener('click', async () => {
            const idStage = Number(button.dataset.stageId);
            const actionName = button.dataset.actionName || 'Aktivitas Manual';
            const heroCard = button.closest('.stage-hero-card');
            const order = heroCard ? heroCard.dataset.order : '5';
            const targetMsg = document.getElementById(`stageActionMessage-${order}`);

            const confirmed = confirm(`Catat aktivitas "${actionName}" ke riwayat pemeliharaan hari ini?`);
            if (!confirmed) return;

            button.disabled = true;
            if (targetMsg) {
                targetMsg.textContent = `Mencatat ${actionName}...`;
            }

            try {
                const response = await fetch('api/stage_update.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': getCsrf() },
                    body: JSON.stringify({
                        action: 'manual_action',
                        id_stage: idStage,
                        action_name: actionName,
                    }),
                });
                const data = await response.json();
                if (targetMsg) {
                    targetMsg.textContent = data.message || `Aktivitas ${actionName} berhasil dicatat!`;
                }
            } catch (error) {
                if (targetMsg) targetMsg.textContent = 'Gagal mencatat aktivitas manual.';
            } finally {
                setTimeout(() => {
                    button.disabled = false;
                }, 1000);
            }
        });
    });

    // Controller: Modal Interaktif Kalibrasi Sensor
    const calModalBackdrop = document.getElementById('calibrationModalBackdrop');
    const openCalBtn = document.getElementById('openCalibrationModalBtn');
    const closeCalBtn = document.getElementById('closeCalibrationModalBtn');
    const calAlert = document.getElementById('calModalAlert');
    let calPollTimer = null;

    function showCalAlert(message, isSuccess = true) {
        if (!calAlert) return;
        calAlert.className = `mini-message ${isSuccess ? 'status-done' : 'status-failed'}`;
        calAlert.textContent = message;
        calAlert.style.display = 'block';
        setTimeout(() => {
            if (calAlert) calAlert.style.display = 'none';
        }, 4500);
    }

    async function fetchCalibrationData() {
        try {
            const res = await fetch('api/calibration.php');
            const data = await res.json();
            if (data.success) {
                const curAdc = document.getElementById('calCurrentAdcVal');
                const lastUpd = document.getElementById('calLastUpdateText');
                const curPct = document.getElementById('calCurrentPercentVal');
                const orderNote = document.getElementById('calOrderNote');
                const dryDsp = document.getElementById('calDryDisplay');
                const idealDsp = document.getElementById('calIdealDisplay');
                const wetDsp = document.getElementById('calWetDisplay');
                const inDry = document.getElementById('inputDryAdc');
                const inIdeal = document.getElementById('inputIdealAdc');
                const inWet = document.getElementById('inputWetAdc');

                if (curAdc) curAdc.textContent = data.current_adc;
                if (lastUpd) lastUpd.textContent = data.last_update || '-';
                if (curPct) curPct.textContent = `${data.current_percent}%`;
                if (orderNote) orderNote.textContent = `Pola: ${data.order_text || '-'}`;
                if (dryDsp) dryDsp.textContent = data.dry_adc;
                if (idealDsp) idealDsp.textContent = data.ideal_adc;
                if (wetDsp) wetDsp.textContent = data.wet_adc;

                // Jangan menimpa form jika pengguna sedang mengetik
                if (inDry && document.activeElement !== inDry && !inDry.dataset.touched) inDry.value = data.dry_adc;
                if (inIdeal && document.activeElement !== inIdeal && !inIdeal.dataset.touched) inIdeal.value = data.ideal_adc;
                if (inWet && document.activeElement !== inWet && !inWet.dataset.touched) inWet.value = data.wet_adc;
            }
        } catch (e) {
            console.error('Gagal mengambil data kalibrasi:', e);
        }
    }

    function openCalibrationModal() {
        if (!calModalBackdrop) return;
        calModalBackdrop.classList.add('is-open');
        calModalBackdrop.setAttribute('aria-hidden', 'false');
        document.body.style.overflow = 'hidden';
        fetchCalibrationData();
        clearInterval(calPollTimer);
        calPollTimer = setInterval(fetchCalibrationData, 2500);
    }

    function closeCalibrationModal() {
        if (!calModalBackdrop) return;
        calModalBackdrop.classList.remove('is-open');
        calModalBackdrop.setAttribute('aria-hidden', 'true');
        document.body.style.overflow = '';
        clearInterval(calPollTimer);
        calPollTimer = null;
        ['inputDryAdc', 'inputIdealAdc', 'inputWetAdc'].forEach(id => {
            const el = document.getElementById(id);
            if (el) delete el.dataset.touched;
        });
    }

    // Buka modal kalibrasi dari tombol header, tombol kartu kelembaban, maupun ID spesifik
    document.querySelectorAll('.btn-open-calibration, #openCalibrationModalBtn, #openCalibrationHeaderBtn, #openCalibrationCardBtn').forEach((btn) => {
        btn.addEventListener('click', (e) => {
            e.preventDefault();
            openCalibrationModal();
        });
    });

    if (closeCalBtn) {
        closeCalBtn.addEventListener('click', closeCalibrationModal);
    }

    if (calModalBackdrop) {
        calModalBackdrop.addEventListener('click', (e) => {
            if (e.target === calModalBackdrop) {
                closeCalibrationModal();
            }
        });
    }

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && calModalBackdrop && calModalBackdrop.classList.contains('is-open')) {
            closeCalibrationModal();
        }
    });

    // Otomatis buka modal jika URL mengandung parameter ?open=calibration atau hash #calibration
    if (window.location.search.includes('open=calibration') || window.location.hash === '#calibration') {
        openCalibrationModal();
    }

    // Aksi tombol simpan instan (One-Click Preset)
    document.querySelectorAll('.btn-cal-action').forEach((btn) => {
        btn.addEventListener('click', async () => {
            const action = btn.dataset.action;
            btn.disabled = true;
            try {
                const res = await fetch('api/calibration.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': getCsrf() },
                    body: JSON.stringify({ action: action }),
                });
                const data = await res.json();
                if (data.success) {
                    showCalAlert(data.message, true);
                    fetchCalibrationData();
                } else {
                    showCalAlert(data.message || 'Gagal menyimpan kalibrasi.', false);
                }
            } catch (e) {
                showCalAlert('Terjadi gangguan jaringan saat menghubungi server.', false);
            } finally {
                btn.disabled = false;
            }
        });
    });

    // Form input manual
    const calManualForm = document.getElementById('calManualForm');
    if (calManualForm) {
        ['inputDryAdc', 'inputIdealAdc', 'inputWetAdc'].forEach(id => {
            const el = document.getElementById(id);
            if (el) {
                el.addEventListener('input', () => { el.dataset.touched = '1'; });
            }
        });

        calManualForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            const submitBtn = calManualForm.querySelector('button[type="submit"]');
            if (submitBtn) submitBtn.disabled = true;

            const payload = {
                action: 'save_manual',
                dry_adc: Number(document.getElementById('inputDryAdc').value),
                ideal_adc: Number(document.getElementById('inputIdealAdc').value),
                wet_adc: Number(document.getElementById('inputWetAdc').value),
            };

            try {
                const res = await fetch('api/calibration.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': getCsrf() },
                    body: JSON.stringify(payload),
                });
                const data = await res.json();
                if (data.success) {
                    showCalAlert(data.message, true);
                    ['inputDryAdc', 'inputIdealAdc', 'inputWetAdc'].forEach(id => {
                        const el = document.getElementById(id);
                        if (el) delete el.dataset.touched;
                    });
                    fetchCalibrationData();
                } else {
                    showCalAlert(data.message || 'Gagal menyimpan manual.', false);
                }
            } catch (err) {
                showCalAlert('Terjadi gangguan saat menyimpan data ke server.', false);
            } finally {
                if (submitBtn) submitBtn.disabled = false;
            }
        });
    }

    // Tombol reset default
    const calResetDefaultBtn = document.getElementById('calResetDefaultBtn');
    if (calResetDefaultBtn) {
        calResetDefaultBtn.addEventListener('click', async () => {
            const confirmed = confirm('Kembalikan nilai kalibrasi sensor ke default pabrik (Kering: 370, Ideal: 460, Basah: 630)?');
            if (!confirmed) return;

            calResetDefaultBtn.disabled = true;
            try {
                const res = await fetch('api/calibration.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': getCsrf() },
                    body: JSON.stringify({ action: 'reset_default' }),
                });
                const data = await res.json();
                if (data.success) {
                    showCalAlert(data.message, true);
                    fetchCalibrationData();
                } else {
                    showCalAlert(data.message || 'Gagal mereset nilai kalibrasi.', false);
                }
            } catch (e) {
                showCalAlert('Terjadi gangguan koneksi.', false);
            } finally {
                calResetDefaultBtn.disabled = false;
            }
        });
    }

    // Navigasi Anchor Link dan Kompatibilitas Bookmark Hash
    document.addEventListener('click', (e) => {
        const link = e.target.closest('a[href^="#"]');
        if (!link) return;

        const href = link.getAttribute('href');
        if (href === '#calibration') {
            e.preventDefault();
            openCalibrationModal();
        } else if (href === '#tahapan' || href === '#tahapanPengomposan') {
            if (!window.location.pathname.endsWith('tahapan.php')) {
                window.location.href = 'tahapan.php';
            }
        } else if (href === '#kematangan' || href === '#maturityChecklist') {
            if (!window.location.pathname.endsWith('kematangan.php')) {
                window.location.href = 'kematangan.php';
            }
        } else if (href === '#monitoring' || href === '#monitoringSection' || href === '#controlSection' || href === '#activitySection') {
            const targetEl = document.querySelector(href);
            if (targetEl) {
                e.preventDefault();
                targetEl.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        }
    });

    const initialHash = window.location.hash;
    if (initialHash === '#tahapan' || initialHash === '#tahapanPengomposan') {
        if (!window.location.pathname.endsWith('tahapan.php')) {
            window.location.href = 'tahapan.php';
        }
    } else if (initialHash === '#kematangan' || initialHash === '#maturityChecklist') {
        if (!window.location.pathname.endsWith('kematangan.php')) {
            window.location.href = 'kematangan.php';
        }
    }
});
