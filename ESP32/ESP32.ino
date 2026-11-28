/**
 * ESP32/ESP32.ino
 * Firmware Smart Komposter: ESP32
 *
 * Fungsi utama:
 *  - Membaca suhu kompos via sensor DS18B20 (OneWire)
 *  - Membaca kelembaban via sensor kapasitif (ADC 12-bit)
 *  - Mengirim data sensor ke server setiap 10 detik
 *  - Menerima perintah ON/OFF kipas aerasi & motor pengaduk dari dashboard
 *  - Mengirim heartbeat agar dashboard dapat mendeteksi status online/offline
 *  - Portal WiFi captive (hotspot SmartKomposter-Setup) jika belum terhubung WiFi
 *
 * Library yang dibutuhkan (instal via Library Manager):
 *  - ArduinoJson (v6 atau v7)
 *  - OneWire
 *  - DallasTemperature
 *
 * Hardware:
 *  - ESP32 (board package 2.x atau 3.x)
 *  - Sensor suhu  : DS18B20 → GPIO 4
 *  - Sensor kelembaban: kapasitif → GPIO 34 (ADC)
 *  - Motor pengaduk: driver BTS7960 → RPWM GPIO 25, LPWM GPIO 26, REN GPIO 18, LEN GPIO 19
 *  - Kipas aerasi  : relay → GPIO 27
 */

#include <WiFi.h>
#include <HTTPClient.h>
#include <WiFiClientSecure.h>
#include <WebServer.h>
#include <DNSServer.h>
#include <Preferences.h>
#include <ESP.h>
#include <ArduinoJson.h>
#include <OneWire.h>
#include <DallasTemperature.h>
#include <esp_arduino_version.h>

// Konfigurasi Server & Keamanan
// Ganti BASE_URL dengan URL server Anda.
const char* BASE_URL = "https://domain-server-anda.com";

// Token perangkat: harus sama persis dengan SMART_COMPOSTER_DEVICE_TOKEN
// pada file includes/config.php di server.
const char* DEVICE_TOKEN = "ISI_DEVICE_TOKEN_ANDA";

// Sertifikat Root CA (Let's Encrypt ISRG Root X1, opsional untuk verifikasi SSL ketat).
// Jika diisi (tidak kosong), ESP32 akan memverifikasi sertifikat SSL server dan menolak serangan MitM.
// Jika string kosong "", fallback ke client.setInsecure() untuk kemudahan konfigurasi awal di lingkungan lab/lokal.
const char* ROOT_CA_CERT = "";

// Konfigurasi Portal WiFi (Captive Portal / Hotspot Setup)
// Disarankan mengganti WIFI_AP_PASSWORD di lingkungan produksi agar hotspot setup tidak mudah diakses pihak luar
const char* WIFI_AP_NAME     = "SmartKomposter-Setup";
const char* WIFI_AP_PASSWORD = "komposter123";
const byte  DNS_PORT         = 53;

// Konfigurasi Pin GPIO
const int PIN_DS18B20  = 4;   // Sensor suhu DS18B20 (OneWire)
const int PIN_MOISTURE = 34;  // Sensor kelembaban kapasitif (ADC)

// Driver motor BTS7960 (pengaduk)
const int PIN_BTS_RPWM = 25;
const int PIN_BTS_LPWM = 26;
const int PIN_BTS_REN  = 18;
const int PIN_BTS_LEN  = 19;

const int PIN_FAN = 27;  // Relay kipas aerasi

const int FAN_ON  = HIGH;
const int FAN_OFF = LOW;

// Kalibrasi Sensor Kelembaban (nilai ADC 12-bit, 0–4095)
// Kalibrasi dapat diperbarui dari dashboard tanpa upload ulang firmware.
const int DEFAULT_MOISTURE_DRY_ADC   = 370;
const int DEFAULT_MOISTURE_IDEAL_ADC = 460;
const int DEFAULT_MOISTURE_WET_ADC   = 630;

int moistureDryAdc   = DEFAULT_MOISTURE_DRY_ADC;
int moistureIdealAdc = DEFAULT_MOISTURE_IDEAL_ADC;
int moistureWetAdc   = DEFAULT_MOISTURE_WET_ADC;

// Konfigurasi PWM Motor Pengaduk (BTS7960)
const int BTS_PWM_FREQ       = 20000;
const int BTS_PWM_RESOLUTION = 8;   // 8-bit: nilai 0–255
const int BTS_CHANNEL_RPWM  = 0;
const int BTS_CHANNEL_LPWM  = 1;

int  MIXER_SPEED             = 255;   // PWM penuh untuk motor wormgear 12V 27 RPM
bool mixerPwmReady           = false;

const int  MIXER_SOFT_START_STEP     = 20;   // Kenaikan PWM per langkah soft-start
const int  MIXER_SOFT_START_DELAY_MS = 80;   // Jeda antar langkah soft-start (ms)
const bool MIXER_REVERSE_DIRECTION   = false; // true jika arah putaran motor terbalik

// Interval Pengiriman & Pengecekan (dalam milidetik)
const unsigned long SENSOR_SEND_INTERVAL_MS      = 10000;  // Kirim data sensor setiap 10 detik
const unsigned long COMMAND_CHECK_INTERVAL_MS    = 3000;   // Cek perintah pending setiap 3 detik
const unsigned long WIFI_RETRY_INTERVAL_MS       = 5000;   // Coba reconnect WiFi setiap 5 detik
const unsigned long HEARTBEAT_SEND_INTERVAL_MS   = 10000;  // Kirim heartbeat setiap 10 detik
const unsigned long CALIBRATION_FETCH_INTERVAL_MS= 60000;  // Ambil kalibrasi setiap 1 menit
const unsigned long ADC_REPORT_INTERVAL_MS       = 10000;  // Lapor ADC kelembaban setiap 10 detik
const unsigned long STOP_CHECK_INTERVAL_MS       = 1000;   // Cek permintaan stop setiap 1 detik
const unsigned long WIFI_CONFIG_CHECK_INTERVAL_MS= 5000;   // Cek perintah ganti Wi-Fi dari web setiap 5 detik

// Objek Library
OneWire          oneWire(PIN_DS18B20);
DallasTemperature ds18b20(&oneWire);

Preferences wifiPrefs;
WebServer   setupServer(80);
DNSServer   dnsServer;

// State Global
bool   wifiPortalActive    = false;
bool   setupServerStarted  = false;
String savedWifiSsid       = "";
String savedWifiPassword   = "";

unsigned long lastSensorSend       = 0;
unsigned long lastCommandCheck     = 0;
unsigned long lastWiFiRetry        = 0;
unsigned long lastHeartbeatSend    = 0;
unsigned long lastCalibrationFetch = 0;
unsigned long lastAdcReport        = 0;
unsigned long lastStopCheck        = 0;
unsigned long lastWifiConfigCheck  = 0;

int  lastMoistureAdc     = 0;
int  lastMoisturePercent = 0;

// State perintah aktif
bool          commandRunning       = false;
int           activeCommandId      = 0;
String        activeDevice         = "";
unsigned long activeCommandEndAt   = 0;
unsigned long activeCommandStartedAt = 0;


// setup(): dijalankan sekali saat ESP32 menyala / restart
void setup() {
  Serial.begin(115200);
  delay(500);

  Serial.println();
  Serial.println("=== ESP32 Smart Komposter ===");

  pinMode(PIN_MOISTURE, INPUT);
  analogReadResolution(12);
  analogSetPinAttenuation(PIN_MOISTURE, ADC_11db);

  // FAIL-SAFE BOOT: paksa semua aktuator OFF dulu sebelum koneksi siap.
  // Mencegah aktuator bergerak tak terduga saat listrik mati lalu menyala kembali.
  pinMode(PIN_FAN, OUTPUT);
  digitalWrite(PIN_FAN, FAN_OFF);

  pinMode(PIN_BTS_REN, OUTPUT);
  pinMode(PIN_BTS_LEN, OUTPUT);
  digitalWrite(PIN_BTS_REN, LOW);
  digitalWrite(PIN_BTS_LEN, LOW);

  mixerPwmReady = setupMixerPWM();
  stopMixer();

  if (!mixerPwmReady) {
    Serial.println("PERINGATAN: PWM BTS7960 gagal disiapkan. Motor pengaduk tidak dapat dijalankan.");
  }

  Serial.println("Fail-safe boot aktif: kipas OFF dan motor pengaduk OFF.");

  ds18b20.begin();
  connectWiFi();
}


// loop(): dijalankan berulang
void loop() {
  ensureWiFiConnected();
  handleSerialWifiSetup();

  unsigned long now = millis();

  if (WiFi.status() == WL_CONNECTED && now - lastHeartbeatSend >= HEARTBEAT_SEND_INTERVAL_MS) {
    lastHeartbeatSend = now;
    sendDeviceHeartbeat("loop_online");
  }

  if (WiFi.status() == WL_CONNECTED && now - lastCalibrationFetch >= CALIBRATION_FETCH_INTERVAL_MS) {
    lastCalibrationFetch = now;
    fetchMoistureCalibration();
  }

  if (now - lastSensorSend >= SENSOR_SEND_INTERVAL_MS) {
    lastSensorSend = now;
    readAndSendSensorData();
  }

  if (!commandRunning && now - lastCommandCheck >= COMMAND_CHECK_INTERVAL_MS) {
    lastCommandCheck = now;
    checkPendingCommand();
  }

  if (!commandRunning && WiFi.status() == WL_CONNECTED && now - lastWifiConfigCheck >= WIFI_CONFIG_CHECK_INTERVAL_MS) {
    lastWifiConfigCheck = now;
    checkRemoteWifiConfig();
  }

  if (commandRunning && now - lastStopCheck >= STOP_CHECK_INTERVAL_MS) {
    lastStopCheck = now;
    checkStopRequest();
  }

  if (commandRunning && timeReached(activeCommandEndAt)) {
    finishActiveCommand();
  }
}


// Portal WiFi: Captive Portal untuk pengaturan WiFi via browser
String htmlEscape(String value) {
  value.replace("&", "&amp;");
  value.replace("<", "&lt;");
  value.replace(">", "&gt;");
  value.replace("\"", "&quot;");
  return value;
}

String getSavedWifiSsid() {
  wifiPrefs.begin("wifi", true);
  String ssid = wifiPrefs.getString("ssid", "");
  wifiPrefs.end();
  return ssid;
}

String getSavedWifiPassword() {
  wifiPrefs.begin("wifi", true);
  String pass = wifiPrefs.getString("pass", "");
  wifiPrefs.end();
  return pass;
}

void saveWifiCredential(String ssid, String password) {
  wifiPrefs.begin("wifi", false);
  wifiPrefs.putString("ssid", ssid);
  wifiPrefs.putString("pass", password);
  wifiPrefs.end();
}

void clearWifiCredential() {
  wifiPrefs.begin("wifi", false);
  wifiPrefs.clear();
  wifiPrefs.end();
}

String buildWifiOptions() {
  String options = "<option value='' disabled selected>Pilih WiFi yang terdeteksi ESP32</option>";
  String seen    = "|";

  // Scan jaringan WiFi di sekitar ESP32.
  int n     = WiFi.scanNetworks(false, false);
  int added = 0;

  for (int i = 0; i < n; i++) {
    String ssid = WiFi.SSID(i);
    ssid.trim();
    if (ssid.length() == 0) continue;

    String marker = "|" + ssid + "|";
    if (seen.indexOf(marker) >= 0) continue; // Hindari SSID duplikat
    seen += ssid + "|";

    String secureText = WiFi.encryptionType(i) == WIFI_AUTH_OPEN ? "Terbuka" : "Terkunci";
    String label      = ssid + " - " + secureText + " - Sinyal " + String(WiFi.RSSI(i)) + " dBm";
    options += "<option value=\"" + htmlEscape(ssid) + "\">" + htmlEscape(label) + "</option>";
    added++;
  }

  WiFi.scanDelete();

  if (added == 0) {
    options = "<option value='' disabled selected>Tidak ada WiFi terdeteksi. Tekan Scan Ulang.</option>";
  }
  return options;
}

String buildSetupPage(String message = "") {
  String ipText      = WiFi.status() == WL_CONNECTED ? WiFi.localIP().toString() : WiFi.softAPIP().toString();
  String currentSsid = WiFi.status() == WL_CONNECTED ? WiFi.SSID() : savedWifiSsid;
  String statusText  = WiFi.status() == WL_CONNECTED ? "ESP32 sudah terhubung ke WiFi." : "ESP32 belum terhubung ke WiFi rumah.";

  String html = "<!doctype html><html lang='id'><head><meta name='viewport' content='width=device-width, initial-scale=1'>";
  html += "<title>Setup WiFi Smart Komposter</title><style>body{font-family:system-ui,-apple-system,Segoe UI,Arial,sans-serif;font-style:normal;background:#f3f7f2;color:#1f2a24;margin:0;padding:20px}main{max-width:520px;margin:auto;background:white;border-radius:22px;padding:22px;box-shadow:0 12px 35px rgba(31,95,54,.12)}h1{font-size:24px;margin:0 0 8px}.muted{color:#68786e;line-height:1.5}.ok{background:#e3f8e7;color:#24763d;padding:10px 12px;border-radius:12px}.warn{background:#fff4df;color:#8a5a1d;padding:10px 12px;border-radius:12px}label{font-weight:800;display:block;margin:14px 0 7px}input,select{width:100%;box-sizing:border-box;padding:14px;border:1px solid #dce8dc;border-radius:12px;font-size:16px;background:#fff}select{appearance:auto}button,a.btn{display:inline-block;width:100%;box-sizing:border-box;margin-top:16px;border:0;border-radius:14px;background:#2f7d46;color:white;font-weight:800;padding:14px;text-align:center;text-decoration:none;font-size:16px}.secondary{background:#e5efe6!important;color:#236236!important}.danger{background:#ffe9e8!important;color:#a13430!important}.hint{font-size:14px;color:#68786e;margin-top:8px;line-height:1.45}</style></head><body><main>";
  html += "<h1>Setup WiFi Smart Komposter</h1><p class='muted'>Pilih WiFi rumah yang terdeteksi oleh ESP32, masukkan password, lalu simpan. Gunakan jaringan <b>2.4GHz</b>, bukan 5GHz.</p>";
  if (message.length() > 0) html += "<p class='warn'>" + htmlEscape(message) + "</p>";
  html += String("<p class='") + (WiFi.status() == WL_CONNECTED ? "ok" : "warn") + "'>" + statusText + "<br>IP: " + ipText + "<br>WiFi saat ini: " + htmlEscape(currentSsid.length() ? currentSsid : "belum ada") + "</p>";
  html += "<form method='POST' action='/save'>";
  html += "<label>Pilih WiFi 2.4GHz</label><select name='ssid_select' required>" + buildWifiOptions() + "</select>";
  html += "<p class='hint'>Daftar ini berasal dari hasil scan ESP32. Jika WiFi belum muncul, dekatkan ESP32 ke router lalu tekan Scan Ulang.</p>";
  html += "<label>Password WiFi</label><input name='password' type='password' placeholder='Password WiFi'>";
  html += "<button type='submit'>Simpan dan Restart ESP32</button></form>";
  html += "<a class='btn secondary' href='/'>Scan Ulang WiFi</a>";
  html += "<form method='POST' action='/reset' onsubmit='return confirm(\"Hapus WiFi tersimpan?\")'><button class='danger' type='submit'>Hapus WiFi Tersimpan</button></form>";
  html += "<p class='muted'>Jika halaman ini tidak terbuka otomatis, buka alamat <b>192.168.4.1</b> saat tersambung ke hotspot <b>SmartKomposter-Setup</b>.</p>";
  html += "</main></body></html>";
  return html;
}

void handleSetupRoot() { setupServer.send(200, "text/html", buildSetupPage()); }

void handleSaveWifi() {
  String ssid     = setupServer.arg("ssid_select");
  String password = setupServer.arg("password");
  ssid.trim();

  if (ssid.length() == 0) {
    setupServer.send(400, "text/html", buildSetupPage("Pilih nama WiFi terlebih dahulu."));
    return;
  }

  saveWifiCredential(ssid, password);
  setupServer.send(200, "text/html", "<!doctype html><html><meta name='viewport' content='width=device-width, initial-scale=1'><body style='font-family:Arial;padding:24px'><h2>WiFi disimpan.</h2><p>ESP32 restart dalam 3 detik. Jika berhasil, status di dashboard menjadi Alat Online.</p></body></html>");
  delay(3000);
  ESP.restart();
}

void handleResetWifi() {
  clearWifiCredential();
  setupServer.send(200, "text/html", "<!doctype html><html><meta name='viewport' content='width=device-width, initial-scale=1'><body style='font-family:Arial;padding:24px'><h2>WiFi tersimpan dihapus.</h2><p>ESP32 restart dan membuka mode setup lagi.</p></body></html>");
  delay(2500);
  ESP.restart();
}

void sendCorsHeaders() {
  setupServer.sendHeader("Access-Control-Allow-Origin", "*");
  setupServer.sendHeader("Access-Control-Allow-Methods", "GET, POST, OPTIONS");
  setupServer.sendHeader("Access-Control-Allow-Headers", "Content-Type");
  setupServer.sendHeader("Access-Control-Allow-Private-Network", "true");
}

void handleApiOptions() {
  sendCorsHeaders();
  setupServer.send(204, "text/plain", "");
}

String buildWifiScanJson(String cmdLabel = "") {
  StaticJsonDocument<2048> doc;
  doc["success"] = true;
  if (cmdLabel.length() > 0) doc["cmd"] = cmdLabel;
  doc["ap_ip"]     = WiFi.softAPIP().toString();
  doc["connected"] = (WiFi.status() == WL_CONNECTED);
  if (WiFi.status() == WL_CONNECTED) {
    doc["current_ssid"] = WiFi.SSID();
    doc["local_ip"]     = WiFi.localIP().toString();
  } else {
    doc["current_ssid"] = savedWifiSsid;
    doc["local_ip"]     = "";
  }

  JsonArray networks = doc.createNestedArray("networks");
  String seen = "|";
  int n = WiFi.scanNetworks(false, false);
  int added = 0;

  for (int i = 0; i < n && added < 15; i++) {
    String ssid = WiFi.SSID(i);
    ssid.trim();
    if (ssid.length() == 0) continue;

    String marker = "|" + ssid + "|";
    if (seen.indexOf(marker) >= 0) continue;
    seen += ssid + "|";

    JsonObject item = networks.createNestedObject();
    item["ssid"] = ssid;
    item["rssi"] = WiFi.RSSI(i);
    item["open"] = (WiFi.encryptionType(i) == WIFI_AUTH_OPEN);
    added++;
  }
  WiFi.scanDelete();

  String out;
  serializeJson(doc, out);
  return out;
}

void handleApiWifiStatus() {
  sendCorsHeaders();
  StaticJsonDocument<384> doc;
  doc["success"]      = true;
  doc["connected"]    = (WiFi.status() == WL_CONNECTED);
  doc["current_ssid"] = WiFi.status() == WL_CONNECTED ? WiFi.SSID() : savedWifiSsid;
  doc["local_ip"]     = WiFi.status() == WL_CONNECTED ? WiFi.localIP().toString() : "";
  doc["ap_ip"]        = WiFi.softAPIP().toString();
  String out;
  serializeJson(doc, out);
  setupServer.send(200, "application/json", out);
}

void handleApiScanWifi() {
  sendCorsHeaders();
  setupServer.send(200, "application/json", buildWifiScanJson("scan_wifi"));
}

void handleApiSaveWifi() {
  sendCorsHeaders();
  String ssid     = "";
  String password = "";

  if (setupServer.hasArg("plain")) {
    StaticJsonDocument<384> doc;
    if (!deserializeJson(doc, setupServer.arg("plain"))) {
      ssid     = doc["ssid"]     | "";
      password = doc["password"] | (doc["pass"] | "");
    }
  }
  if (ssid.length() == 0 && setupServer.hasArg("ssid")) {
    ssid     = setupServer.arg("ssid");
    password = setupServer.arg("password");
  }

  ssid.trim();
  if (ssid.length() == 0) {
    setupServer.send(400, "application/json", "{\"success\":false,\"message\":\"Nama Wi-Fi (SSID) wajib diisi.\"}");
    return;
  }

  saveWifiCredential(ssid, password);
  savedWifiSsid     = ssid;
  savedWifiPassword = password;

  StaticJsonDocument<384> resDoc;
  resDoc["success"] = true;
  resDoc["ssid"]    = ssid;
  resDoc["message"] = "Wi-Fi baru (" + ssid + ") tersimpan! ESP32 sedang restart dan menyambung.";
  String out;
  serializeJson(resDoc, out);
  setupServer.send(200, "application/json", out);

  Serial.println("Kredensial Wi-Fi disimpan via API lokal (" + ssid + "). Restart ESP32...");
  delay(1200);
  ESP.restart();
}

void handleApiResetWifi() {
  sendCorsHeaders();
  bool confirmed = false;
  if (setupServer.hasArg("plain")) {
    StaticJsonDocument<128> doc;
    if (!deserializeJson(doc, setupServer.arg("plain"))) {
      confirmed = doc["confirm"] | false;
    }
  }
  if (!confirmed && setupServer.hasArg("confirm")) {
    confirmed = (setupServer.arg("confirm") == "1" || setupServer.arg("confirm") == "true");
  }

  if (!confirmed) {
    setupServer.send(400, "application/json", "{\"success\":false,\"message\":\"Konfirmasi reset diperlukan (confirm: true).\"}");
    return;
  }

  clearWifiCredential();
  savedWifiSsid     = "";
  savedWifiPassword = "";
  setupServer.send(200, "application/json", "{\"success\":true,\"message\":\"Wi-Fi tersimpan dihapus. ESP32 restart ke mode hotspot.\"}");
  delay(1000);
  ESP.restart();
}

void handleSerialWifiSetup() {
  static String serialBuffer = "";
  while (Serial.available() > 0) {
    char ch = (char)Serial.read();
    if (ch == '\r') continue;
    if (ch == '\n') {
      String line = serialBuffer;
      serialBuffer = "";
      line.trim();
      if (!line.startsWith("{")) continue;

      StaticJsonDocument<384> doc;
      if (deserializeJson(doc, line)) {
        Serial.println("{\"success\":false,\"message\":\"Format JSON perintah serial tidak valid.\"}");
        continue;
      }

      String cmd = doc["cmd"] | "";
      if (cmd == "set_wifi") {
        String ssid = doc["ssid"] | "";
        String pass = doc["pass"] | (doc["password"] | "");
        ssid.trim();
        if (ssid.length() == 0) {
          Serial.println("{\"success\":false,\"message\":\"Nama Wi-Fi (SSID) wajib diisi.\"}");
          continue;
        }
        saveWifiCredential(ssid, pass);
        savedWifiSsid     = ssid;
        savedWifiPassword = pass;

        StaticJsonDocument<384> resDoc;
        resDoc["success"] = true;
        resDoc["cmd"]     = "set_wifi";
        resDoc["ssid"]    = ssid;
        resDoc["message"] = "Wi-Fi tersimpan via USB (" + ssid + "). ESP32 sedang restart.";
        String out;
        serializeJson(resDoc, out);
        Serial.println(out);
        Serial.flush();
        delay(800);
        ESP.restart();
      } else if (cmd == "reset_wifi") {
        clearWifiCredential();
        savedWifiSsid     = "";
        savedWifiPassword = "";
        Serial.println("{\"success\":true,\"cmd\":\"reset_wifi\",\"message\":\"Wi-Fi dihapus via USB. ESP32 restart membuka hotspot.\"}");
        Serial.flush();
        delay(800);
        ESP.restart();
      } else if (cmd == "scan_wifi") {
        Serial.println(buildWifiScanJson("scan_wifi"));
      }
    } else if (serialBuffer.length() < 512) {
      serialBuffer += ch;
    }
  }
}

void startSetupServer() {
  if (setupServerStarted) return;
  setupServer.on("/",      HTTP_GET,  handleSetupRoot);
  setupServer.on("/save",  HTTP_POST, handleSaveWifi);
  setupServer.on("/reset", HTTP_POST, handleResetWifi);
  setupServer.on("/",           HTTP_GET,     handleSetupRoot);
  setupServer.on("/save",       HTTP_POST,    handleSaveWifi);
  setupServer.on("/reset",      HTTP_POST,    handleResetWifi);
  setupServer.on("/api/status", HTTP_GET,     handleApiWifiStatus);
  setupServer.on("/api/status", HTTP_OPTIONS, handleApiOptions);
  setupServer.on("/api/scan",   HTTP_GET,     handleApiScanWifi);
  setupServer.on("/api/scan",   HTTP_OPTIONS, handleApiOptions);
  setupServer.on("/api/wifi",   HTTP_POST,    handleApiSaveWifi);
  setupServer.on("/api/wifi",   HTTP_OPTIONS, handleApiOptions);
  setupServer.on("/api/reset",  HTTP_POST,    handleApiResetWifi);
  setupServer.on("/api/reset",  HTTP_OPTIONS, handleApiOptions);
  setupServer.onNotFound([]() {
    if (setupServer.method() == HTTP_OPTIONS) {
      handleApiOptions();
      return;
    }
    setupServer.sendHeader("Location", String("http://") + WiFi.softAPIP().toString(), true);
    setupServer.send(302, "text/plain", "");
  });
  setupServer.begin();
  setupServerStarted = true;
  Serial.println("Web setup WiFi aktif.");
  Serial.println("Web setup & API WiFi lokal aktif.");
}

void startWifiPortal() {
  if (wifiPortalActive) return;

  Serial.println("Membuka hotspot setup WiFi...");
  WiFi.mode(WIFI_AP_STA);
  WiFi.softAP(WIFI_AP_NAME, WIFI_AP_PASSWORD);
  delay(300);
  dnsServer.start(DNS_PORT, "*", WiFi.softAPIP());
  wifiPortalActive = true;
  startSetupServer();

  Serial.print("Hotspot: ");   Serial.println(WIFI_AP_NAME);
  Serial.print("Password: ");  Serial.println(WIFI_AP_PASSWORD);
  Serial.print("Buka: http://"); Serial.println(WiFi.softAPIP());
}

void handleWifiPortal() {
  if (wifiPortalActive)    dnsServer.processNextRequest();
  if (setupServerStarted) setupServer.handleClient();
}

void connectWiFi() {
  savedWifiSsid     = getSavedWifiSsid();
  savedWifiPassword = getSavedWifiPassword();

  if (savedWifiSsid.length() == 0) {
    Serial.println("Belum ada WiFi tersimpan. Masuk mode setup.");
    startWifiPortal();
    return;
  }

  Serial.print("Menghubungkan WiFi tersimpan: ");
  Serial.println(savedWifiSsid);

  WiFi.mode(WIFI_STA);
  WiFi.begin(savedWifiSsid.c_str(), savedWifiPassword.c_str());

  int attempt = 0;
  while (WiFi.status() != WL_CONNECTED && attempt < 30) {
    handleWifiPortal();
    delay(500);
    Serial.print(".");
    attempt++;
  }

  if (WiFi.status() == WL_CONNECTED) {
    Serial.println();
    Serial.println("WiFi terhubung.");
    Serial.print("IP ESP32: ");
    Serial.println(WiFi.localIP());
    lastHeartbeatSend = 0;
    sendDeviceHeartbeat("wifi_connected");
    fetchMoistureCalibration();
    startSetupServer();
  } else {
    Serial.println();
    Serial.println("WiFi belum terhubung. Mode setup dibuka agar WiFi bisa diganti dari browser.");
    startWifiPortal();
  }
}

void ensureWiFiConnected() {
  handleWifiPortal();

  if (WiFi.status() == WL_CONNECTED) return;

  if (!wifiPortalActive) startWifiPortal();

  unsigned long now = millis();
  if (savedWifiSsid.length() > 0 && now - lastWiFiRetry >= WIFI_RETRY_INTERVAL_MS) {
    lastWiFiRetry = now;
    Serial.println("WiFi belum terhubung. Mencoba koneksi ulang ke WiFi tersimpan...");
    WiFi.begin(savedWifiSsid.c_str(), savedWifiPassword.c_str());
  }
}


// Pembacaan Sensor
float readSingleTemperatureC() {
  ds18b20.requestTemperatures();
  float tempC = ds18b20.getTempCByIndex(0);
  if (tempC == DEVICE_DISCONNECTED_C || tempC < -50 || tempC > 125) return NAN;
  return tempC;
}

float readTemperatureC() {
  const int sampleCount = 5;
  float total      = 0;
  int   validCount = 0;

  for (int i = 0; i < sampleCount; i++) {
    float tempC = readSingleTemperatureC();
    if (!isnan(tempC)) { total += tempC; validCount++; }
    delay(150);
  }

  if (validCount == 0) {
    Serial.println("Sensor DS18B20 tidak terbaca.");
    return NAN;
  }

  float avg = total / validCount;
  Serial.print("Rata-rata suhu DS18B20 dari "); Serial.print(validCount);
  Serial.print(" sample: "); Serial.print(avg); Serial.println(" °C");
  return avg;
}

int convertMoistureAdcToPercent(int adcValue) {
  int dry   = moistureDryAdc;
  int ideal = moistureIdealAdc;
  int wet   = moistureWetAdc;

  if (dry == ideal || ideal == wet || dry == wet) {
    Serial.println("Nilai kalibrasi tidak valid. Memakai nilai default.");
    dry   = DEFAULT_MOISTURE_DRY_ADC;
    ideal = DEFAULT_MOISTURE_IDEAL_ADC;
    wet   = DEFAULT_MOISTURE_WET_ADC;
  }

  int moisturePercent = 0;

  // Mendukung dua pola sensor:
  //   (1) ADC kecil = kering, ADC besar = basah
  //   (2) ADC besar = kering, ADC kecil = basah
  if (dry < wet) {
    moisturePercent = (adcValue <= ideal)
      ? map(adcValue, dry, ideal, 0, 50)
      : map(adcValue, ideal, wet, 50, 100);
  } else {
    moisturePercent = (adcValue >= ideal)
      ? map(adcValue, dry, ideal, 0, 50)
      : map(adcValue, ideal, wet, 50, 100);
  }

  return constrain(moisturePercent, 0, 100);
}

int readMoistureAdc() {
  const int sampleCount = 20;
  long total = 0;
  for (int i = 0; i < sampleCount; i++) { total += analogRead(PIN_MOISTURE); delay(50); }
  return total / sampleCount;
}

int readMoisturePercent() {
  int adcValue        = readMoistureAdc();
  int moisturePercent = convertMoistureAdcToPercent(adcValue);

  lastMoistureAdc     = adcValue;
  lastMoisturePercent = moisturePercent;

  Serial.print("ADC kelembaban rata-rata: "); Serial.print(adcValue);
  Serial.print(" | Kelembaban: ");            Serial.print(moisturePercent); Serial.println("%");
  return moisturePercent;
}

float roundToOneDecimal(float value) { return round(value * 10.0) / 10.0; }


// Komunikasi ke Server
void sendDeviceHeartbeat(String message) {
  if (WiFi.status() != WL_CONNECTED) { Serial.println("Tidak kirim heartbeat: WiFi belum terhubung."); return; }

  String url = String(BASE_URL) + "/api/device_heartbeat.php";

  StaticJsonDocument<384> doc;
  doc["device_name"] = "ESP32 Smart Komposter";
  doc["local_ip"]    = WiFi.localIP().toString();
  doc["wifi_ssid"]   = WiFi.SSID();
  doc["firmware"]    = "smart-komposter-v1";
  doc["message"]     = message;

  String payload, response;
  serializeJson(doc, payload);

  int httpCode = httpPostJson(url, payload, response);
  Serial.print("Kirim heartbeat HTTP code: "); Serial.println(httpCode);
  Serial.println(response);
}

void readAndSendSensorData() {
  if (WiFi.status() != WL_CONNECTED) { Serial.println("Tidak kirim sensor: WiFi belum terhubung."); return; }

  float suhu      = readTemperatureC();
  int   kelembaban = readMoisturePercent();

  if (isnan(suhu)) { Serial.println("Data suhu tidak valid, tidak dikirim."); return; }

  Serial.print("Suhu: "); Serial.print(suhu);
  Serial.print(" °C | Kelembaban: "); Serial.print(kelembaban); Serial.println("%");

  String url = String(BASE_URL) + "/api/receive_sensor.php";

  StaticJsonDocument<256> doc;
  doc["suhu"]         = roundToOneDecimal(suhu);
  doc["kelembaban"]   = kelembaban;
  doc["moisture_adc"] = lastMoistureAdc;

  String payload, response;
  serializeJson(doc, payload);

  int httpCode = httpPostJson(url, payload, response);
  Serial.print("Kirim sensor HTTP code: "); Serial.println(httpCode);
  Serial.println(response);

  if (nowMillisSinceLastAdcReport()) {
    sendMoistureAdcToServer(lastMoistureAdc, kelembaban);
  }
}

bool nowMillisSinceLastAdcReport() {
  unsigned long now = millis();
  if (now - lastAdcReport >= ADC_REPORT_INTERVAL_MS) { lastAdcReport = now; return true; }
  return false;
}

void sendMoistureAdcToServer(int adcValue, int percentValue) {
  if (WiFi.status() != WL_CONNECTED) return;

  String url = String(BASE_URL) + "/api/device_moisture_adc.php";

  StaticJsonDocument<256> doc;
  doc["adc"]     = adcValue;
  doc["percent"] = percentValue;

  String payload, response;
  serializeJson(doc, payload);

  int httpCode = httpPostJson(url, payload, response);
  Serial.print("Kirim ADC kelembaban HTTP code: "); Serial.println(httpCode);
  Serial.println(response);
}

void fetchMoistureCalibration() {
  if (WiFi.status() != WL_CONNECTED) return;

  String url = String(BASE_URL) + "/api/get_moisture_calibration.php";
  String response;
  int httpCode = httpGet(url, response);

  if (httpCode != 200) { Serial.print("Gagal ambil kalibrasi. HTTP code: "); Serial.println(httpCode); return; }

  StaticJsonDocument<384> doc;
  DeserializationError error = deserializeJson(doc, response);
  if (error) { Serial.print("JSON kalibrasi tidak valid: "); Serial.println(error.c_str()); return; }

  bool ok = doc["ok"] | doc["success"] | false;
  if (!ok) { Serial.println("Server menolak data kalibrasi."); Serial.println(response); return; }

  int dry   = doc["dry_adc"]   | moistureDryAdc;
  int ideal = doc["ideal_adc"] | moistureIdealAdc;
  int wet   = doc["wet_adc"]   | moistureWetAdc;

  bool validRange = dry >= 0 && dry <= 4095 && ideal >= 0 && ideal <= 4095 && wet >= 0 && wet <= 4095;
  bool ascending  = dry < ideal && ideal < wet;
  bool descending = dry > ideal && ideal > wet;

  if (!validRange || (!ascending && !descending)) {
    Serial.println("Nilai kalibrasi dari server tidak valid. Nilai lama tetap dipakai.");
    return;
  }

  moistureDryAdc   = dry;
  moistureIdealAdc = ideal;
  moistureWetAdc   = wet;

  Serial.print("Kalibrasi diperbarui. Dry: "); Serial.print(moistureDryAdc);
  Serial.print(" | Ideal: ");                  Serial.print(moistureIdealAdc);
  Serial.print(" | Wet: ");                    Serial.println(moistureWetAdc);
}

void ackRemoteWifiConfig(String message) {
  if (WiFi.status() != WL_CONNECTED) return;
  String url = String(BASE_URL) + "/api/get_wifi_config.php";
  StaticJsonDocument<256> doc;
  doc["ack"]     = true;
  doc["message"] = message;
  String payload, response;
  serializeJson(doc, payload);
  httpPostJson(url, payload, response);
}

void checkRemoteWifiConfig() {
  if (WiFi.status() != WL_CONNECTED) return;

  String url = String(BASE_URL) + "/api/get_wifi_config.php";
  String response;
  int httpCode = httpGet(url, response);
  if (httpCode != 200) return;

  StaticJsonDocument<512> doc;
  if (deserializeJson(doc, response)) return;

  bool success   = doc["success"]    | false;
  bool hasUpdate = doc["has_update"] | false;
  if (!success || !hasUpdate) return;

  String action  = doc["action"]   | "";
  String newSsid = doc["ssid"]     | "";
  String newPass = doc["password"] | "";
  newSsid.trim();

  if (action == "reset") {
    Serial.println("Menerima perintah reset WiFi dari web. Membuka mode setup...");
    ackRemoteWifiConfig("ESP32 mereset WiFi dan membuka hotspot SmartKomposter-Setup.");
    clearWifiCredential();
    delay(600);
    ESP.restart();
    return;
  }

  if (action == "switch" && newSsid.length() > 0) {
    Serial.print("Menerima perintah ganti WiFi dari web ke SSID: ");
    Serial.println(newSsid);
    ackRemoteWifiConfig("ESP32 menyimpan WiFi baru (" + newSsid + ") dan sedang restart.");
    saveWifiCredential(newSsid, newPass);
    delay(600);
    ESP.restart();
  }
}


// Manajemen Perintah (Command)
void checkPendingCommand() {
  if (WiFi.status() != WL_CONNECTED) return;

  String url = String(BASE_URL) + "/api/get_pending_command.php";
  String response;
  int httpCode = httpGet(url, response);

  if (httpCode != 200) { Serial.print("Gagal cek perintah. HTTP code: "); Serial.println(httpCode); return; }

  StaticJsonDocument<768> doc;
  DeserializationError error = deserializeJson(doc, response);
  if (error) { Serial.print("JSON perintah tidak valid: "); Serial.println(error.c_str()); return; }

  bool success    = doc["success"]    | false;
  bool hasCommand = doc["has_command"] | false;
  if (!success || !hasCommand) return;

  int    idCommand = doc["command"]["id_command"] | 0;
  String device    = doc["command"]["device"]     | "";
  int    duration  = doc["command"]["duration"]   | 0;

  if (idCommand <= 0 || duration <= 0) { Serial.println("Perintah tidak valid."); return; }

  Serial.println("Perintah baru diterima:");
  Serial.print("ID: ");      Serial.println(idCommand);
  Serial.print("Device: ");  Serial.println(device);
  Serial.print("Durasi: ");  Serial.print(duration); Serial.println(" detik");

  startCommand(idCommand, device, duration);
}

void startCommand(int idCommand, String device, int durationSeconds) {
  if (commandRunning) {
    sendCommandStatus(idCommand, "failed", "ESP32 masih menjalankan perintah lain");
    return;
  }

  // Batas durasi maksimum: sesuai rule di server.
  int maxDuration = 0;
  if      (device == "kipas")    maxDuration = 300;
  else if (device == "pengaduk") maxDuration = 30;
  else { sendCommandStatus(idCommand, "failed", "Device tidak dikenal oleh ESP32"); return; }

  if (durationSeconds < 1 || durationSeconds > maxDuration) {
    sendCommandStatus(idCommand, "failed", "Durasi perintah di luar batas aman untuk device " + device);
    return;
  }

  if (device == "pengaduk") {
    if (!startMixerForward(MIXER_SPEED)) {
      stopMixer();
      sendCommandStatus(idCommand, "failed", "PWM BTS7960 gagal diterapkan. Periksa pin RPWM/LPWM, board package ESP32, dan wiring driver motor.");
      return;
    }
    sendCommandStatus(idCommand, "running", "ESP32 mengaktifkan PWM motor pengaduk");
  } else if (device == "kipas") {
    digitalWrite(PIN_FAN, FAN_ON);
    sendCommandStatus(idCommand, "running", "ESP32 mengaktifkan relay kipas");
  }

  commandRunning        = true;
  activeCommandId       = idCommand;
  activeDevice          = device;
  activeCommandStartedAt = millis();
  activeCommandEndAt    = activeCommandStartedAt + ((unsigned long) durationSeconds * 1000UL);
}

void finishActiveCommand() {
  if (!commandRunning) return;

  if (activeDevice == "pengaduk") {
    stopMixer();
    sendCommandStatus(activeCommandId, "done", "ESP32 selesai menjalankan motor pengaduk");
  } else if (activeDevice == "kipas") {
    digitalWrite(PIN_FAN, FAN_OFF);
    sendCommandStatus(activeCommandId, "done", "ESP32 selesai menjalankan kipas");
  } else {
    sendCommandStatus(activeCommandId, "failed", "Device aktif tidak dikenal saat penyelesaian");
  }

  commandRunning        = false;
  activeCommandId       = 0;
  activeDevice          = "";
  activeCommandEndAt    = 0;
  activeCommandStartedAt = 0;
}

bool timeReached(unsigned long targetTime) {
  return (long)(millis() - targetTime) >= 0;
}

void checkStopRequest() {
  if (!commandRunning || WiFi.status() != WL_CONNECTED || activeCommandId <= 0) return;

  String url = String(BASE_URL) + "/api/get_stop_request.php?id_command=" + String(activeCommandId);
  String response;
  int httpCode = httpGet(url, response);
  if (httpCode != 200) return;

  StaticJsonDocument<384> doc;
  if (deserializeJson(doc, response)) return;

  bool success       = doc["success"]                          | false;
  bool stopRequested = doc["command"]["stop_requested"]        | false;
  if (success && stopRequested) stopActiveCommandEarly();
}

void stopActiveCommandEarly() {
  if (!commandRunning) return;

  if (activeDevice == "pengaduk") {
    stopMixer();
    sendCommandStatus(activeCommandId, "done", "ESP32 menghentikan motor pengaduk lebih awal karena user menekan OFF");
  } else if (activeDevice == "kipas") {
    digitalWrite(PIN_FAN, FAN_OFF);
    sendCommandStatus(activeCommandId, "done", "ESP32 menghentikan kipas lebih awal karena user menekan OFF");
  } else {
    sendCommandStatus(activeCommandId, "failed", "ESP32 gagal menghentikan device aktif karena device tidak dikenali");
  }

  commandRunning        = false;
  activeCommandId       = 0;
  activeDevice          = "";
  activeCommandEndAt    = 0;
  activeCommandStartedAt = 0;
}

void sendCommandStatus(int idCommand, String status, String message) {
  if (WiFi.status() != WL_CONNECTED) { Serial.println("Tidak kirim status command: WiFi belum terhubung."); return; }

  String url = String(BASE_URL) + "/api/command_status.php";

  StaticJsonDocument<384> doc;
  doc["id_command"] = idCommand;
  doc["status"]     = status;
  doc["message"]    = message;

  String payload, response;
  serializeJson(doc, payload);

  int httpCode = httpPostJson(url, payload, response);
  Serial.print("Kirim status command: "); Serial.print(status);
  Serial.print(" | HTTP code: ");         Serial.println(httpCode);
  Serial.println(response);
}


// Kontrol Aktuator: Motor Pengaduk (BTS7960)
bool setupMixerPWM() {
#if ESP_ARDUINO_VERSION_MAJOR >= 3
  // Board package v3.x: channel dipilih otomatis
  bool rpwmOk = ledcAttach(PIN_BTS_RPWM, BTS_PWM_FREQ, BTS_PWM_RESOLUTION);
  bool lpwmOk = ledcAttach(PIN_BTS_LPWM, BTS_PWM_FREQ, BTS_PWM_RESOLUTION);
#else
  // Board package v2.x: format lama dengan channel eksplisit
  double rpwmFreq = ledcSetup(BTS_CHANNEL_RPWM, BTS_PWM_FREQ, BTS_PWM_RESOLUTION);
  double lpwmFreq = ledcSetup(BTS_CHANNEL_LPWM, BTS_PWM_FREQ, BTS_PWM_RESOLUTION);
  ledcAttachPin(PIN_BTS_RPWM, BTS_CHANNEL_RPWM);
  ledcAttachPin(PIN_BTS_LPWM, BTS_CHANNEL_LPWM);
  bool rpwmOk = rpwmFreq > 0;
  bool lpwmOk = lpwmFreq > 0;
#endif

  Serial.print("Setup PWM RPWM GPIO "); Serial.print(PIN_BTS_RPWM); Serial.print(": "); Serial.println(rpwmOk ? "OK" : "GAGAL");
  Serial.print("Setup PWM LPWM GPIO "); Serial.print(PIN_BTS_LPWM); Serial.print(": "); Serial.println(lpwmOk ? "OK" : "GAGAL");
  return rpwmOk && lpwmOk;
}

bool writeBtsRpwm(int dutyValue) {
  dutyValue = constrain(dutyValue, 0, 255);
#if ESP_ARDUINO_VERSION_MAJOR >= 3
  return ledcWrite(PIN_BTS_RPWM, dutyValue);
#else
  ledcWrite(BTS_CHANNEL_RPWM, dutyValue);
  return true;
#endif
}

bool writeBtsLpwm(int dutyValue) {
  dutyValue = constrain(dutyValue, 0, 255);
#if ESP_ARDUINO_VERSION_MAJOR >= 3
  return ledcWrite(PIN_BTS_LPWM, dutyValue);
#else
  ledcWrite(BTS_CHANNEL_LPWM, dutyValue);
  return true;
#endif
}

bool writeMixerPWM(int speedValue) {
  speedValue = constrain(speedValue, 0, 255);
  if (MIXER_REVERSE_DIRECTION) return writeBtsRpwm(0) && writeBtsLpwm(speedValue);
  return writeBtsLpwm(0) && writeBtsRpwm(speedValue);
}

bool startMixerForward(int speedValue) {
  speedValue = constrain(speedValue, 0, 255);
  if (!mixerPwmReady) { Serial.println("GAGAL: PWM BTS7960 belum siap."); return false; }

  digitalWrite(PIN_BTS_REN, HIGH);
  digitalWrite(PIN_BTS_LEN, HIGH);

  // Soft-start: naikkan PWM bertahap agar tidak ada lonjakan arus
  for (int pwm = MIXER_SOFT_START_STEP; pwm <= speedValue; pwm += MIXER_SOFT_START_STEP) {
    if (!writeMixerPWM(pwm)) { Serial.println("GAGAL: Tidak dapat mengirim PWM soft-start ke BTS7960."); return false; }
    delay(MIXER_SOFT_START_DELAY_MS);
  }

  if (!writeMixerPWM(speedValue)) { Serial.println("GAGAL: Tidak dapat mengirim PWM akhir ke BTS7960."); return false; }

  Serial.print("Motor pengaduk diperintah ON. Speed PWM: "); Serial.println(speedValue);
#if ESP_ARDUINO_VERSION_MAJOR >= 3
  Serial.print("Duty RPWM terbaca: "); Serial.println(ledcRead(PIN_BTS_RPWM));
  Serial.print("Duty LPWM terbaca: "); Serial.println(ledcRead(PIN_BTS_LPWM));
#endif
  return true;
}

void stopMixer() {
  bool rpwmStopped = writeBtsRpwm(0);
  bool lpwmStopped = writeBtsLpwm(0);

  // Fail-safe: nonaktifkan driver sepenuhnya saat motor berhenti
  digitalWrite(PIN_BTS_REN, LOW);
  digitalWrite(PIN_BTS_LEN, LOW);

  Serial.println(
    (rpwmStopped && lpwmStopped)
      ? "Motor pengaduk OFF dan BTS7960 dinonaktifkan."
      : "PERINGATAN: gagal memastikan PWM motor OFF."
  );
}


// HTTP Helper: GET & POST JSON dengan autentikasi Device Token
int httpGet(String url, String &response) {
  HTTPClient http;
  int httpCode = -1;

  if (url.startsWith("https://")) {
    WiFiClientSecure client;
    if (strlen(ROOT_CA_CERT) > 0) {
      client.setCACert(ROOT_CA_CERT);
    } else {
      client.setInsecure(); // Peringatan keamanan: Sertifikat SSL belum diverifikasi (ROOT_CA_CERT kosong)
    }
    http.begin(client, url);
  } else {
    http.begin(url);
  }

  http.setTimeout(8000);
  http.addHeader("X-Device-Token", DEVICE_TOKEN);
  httpCode = http.GET();
  response = http.getString();
  http.end();

  return httpCode;
}

int httpPostJson(String url, String payload, String &response) {
  HTTPClient http;
  int httpCode = -1;

  if (url.startsWith("https://")) {
    WiFiClientSecure client;
    if (strlen(ROOT_CA_CERT) > 0) {
      client.setCACert(ROOT_CA_CERT);
    } else {
      client.setInsecure(); // Peringatan keamanan: Sertifikat SSL belum diverifikasi (ROOT_CA_CERT kosong)
    }
    http.begin(client, url);
  } else {
    http.begin(url);
  }

  http.setTimeout(8000);
  http.addHeader("Content-Type",  "application/json");
  http.addHeader("X-Device-Token", DEVICE_TOKEN);
  httpCode = http.POST(payload);
  response = http.getString();
  http.end();

  return httpCode;
}
