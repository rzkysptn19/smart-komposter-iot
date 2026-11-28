# Smart Komposter Web

> **Tugas Akhir** — Sistem monitoring, kontrol aktuator, dan panduan edukasi pada rancang bangun alat **Smart Komposter Tertutup Berbasis ESP32** untuk pengolahan sampah organik rumah tangga.

![Dashboard Smart Komposter v2.0](docs/dashboard-desktop.png)

---

## 📖 Tentang Proyek

**Smart Komposter** adalah inovasi komposter tertutup pintar yang dirancang untuk mengolah limbah organik skala rumah tangga secara higienis, terukur, dan terotomatisasi. Alat fisik ditenagai oleh mikrokontroler **ESP32** yang membaca telemetri suhu (*DS18B20*) dan kelembaban (*Capacitive Soil Moisture*), menggerakkan aerasi kipas pendingin (*relay*), dan memutar pengaduk mekanis (*BTS7960 motor driver*).

Sistem web ini berfungsi sebagai pusat kendali (*command center*) yang menyediakan:
1. **Monitoring Real-time Telemetri:** Visualisasi suhu dan kelembaban berkala dengan *moving average* dan filter kestabilan (*hysteresis*).
2. **Kontrol Aktuator & Pengaman (Failsafe):** Pengoperasian manual dan otomatis aktuator dengan batas waktu operasi aman (Kipas maks 300 detik, Pengaduk maks 30 detik) dan *cooldown* 15 menit.
3. **Edukasi & 8 Tahapan Berurutan:** Panduan interaktif alur pengomposan tertutup dari pemilahan, pencacahan, pemberian bioaktivator EM4, pemeliharaan rutin, hingga pemanenan pupuk.
4. **Verifikasi Kematangan 21 Hari & 6 Parameter Fisik:** Notifikasi cerdas ke bot Telegram yang diisolasi mulai hari ke-21 dan evaluasi checklist sensori fisik 6 kriteria sebelum panen dibuka.

Proyek ini dikembangkan sebagai karya tugas akhir akademik dengan judul:
> *"Rancang Bangun Smart Komposter Tertutup Berbasis ESP32 untuk Pengolahan Sampah Organik Rumah Tangga"*

---

## 📸 Dokumentasi Prototipe, Antarmuka & Pengujian Sistem

### 1. Perangkat Keras Fisik & Dashboard Utama (v2.0)
| Prototipe Alat Fisik (ESP32) | Dashboard Desktop (v2.0) | Dashboard Mobile (v2.0) |
| :---: | :---: | :---: |
| <img src="docs/alat-komposter.jpg" width="260" alt="Alat Komposter Fisik"> | <img src="docs/dashboard-desktop.png" width="400" alt="Dashboard Desktop"> | <img src="docs/dashboard-mobile.jpg" width="180" alt="Dashboard Mobile"> |

### 2. Alur 8 Tahap Pengomposan & Verifikasi Kematangan Fisik
| Alur 8 Tahapan Terstruktur (`tahapan.php`) | Checklist 6 Parameter Kematangan (`kematangan.php`) |
| :---: | :---: |
| <img src="docs/tahapan-proses.jpg" width="420" alt="Alur 8 Tahapan Kompos"> | <img src="docs/uji-kematangan.jpg" width="420" alt="Uji Kematangan Kompos"> |

### 3. Audit Trail, Histori Telemetri & Log Pengoperasian
| Audit Data Sensor & Telemetri | Riwayat Progres Tahapan Kompos | Riwayat Kontrol Aktuator & Notifikasi |
| :---: | :---: | :---: |
| <img src="docs/histori-sensor.jpg" width="280" alt="Histori Data Sensor"> | <img src="docs/histori-tahapan.jpg" width="280" alt="Riwayat Tahapan Kompos"> | <img src="docs/histori-aktuator-notifikasi.jpg" width="280" alt="Riwayat Aktuator & Notifikasi"> |

### 4. Validasi Notifikasi & Video Demonstrasi Alat
| Bukti Notifikasi Real-time Telegram | Demonstrasi Pengujian Alat Fisik |
| :---: | :---: |
| <img src="docs/telegram-notification.jpg" width="280" alt="Notifikasi Bot Telegram"> | **▶️ [Tonton Video Demonstrasi Pengujian Alat (Google Drive)](https://drive.google.com/file/d/1_LtvYwcR_qFhXvldswijaQ39X9NtowwY/view?usp=sharing)**<br><br>*(Pengujian fungsionalitas putaran motor pengaduk, sensor telemetri, dan relay kipas)* |

> **Catatan Rekayasa (Iterasi UI/UX v1.0 ke v2.0):**  
> Video demonstrasi di atas mendokumentasikan pengujian integrasi fisik antara hardware mikrokontroler ESP32, motor pengaduk BTS7960, relay kipas aerasi, dan pembacaan sensor dengan antarmuka web versi 1.0.  
> Setelah pengujian fungsi hardware berhasil diverifikasi, sistem antarmuka web diperbarui ke **Versi 2.0 (tampilan saat ini)** untuk meningkatkan kebersihan tata letak (*clean UI*), kenyamanan antarmuka perangkat bergerak (*mobile-first UX*), serta penguatan sistem proteksi tombol kontrol (*failsafe & anti-deadlock*).


---

## ✨ Fitur Utama

| Fitur | Deskripsi Teknis |
|:---|:---|
| 📊 **Monitoring Real-time** | Pembaruan data suhu & kelembaban berkala dari ESP32 dengan grafik tren interaktif (*Chart.js*) |
| 🎛️ **Kontrol Aktuator Failsafe** | Kontrol ON/OFF Kipas & Pengaduk dengan proteksi hardware (*timeout*, *stop request*, dan *deadlock prevention*) |
| 🤖 **Mode Otomatis Cerdas** | Sistem mengevaluasi 13 matriks kondisi suhu/kelembaban untuk memicu aktuator otomatis |
| 🧑‍🌾 **Rekomendasi Intervensi Manusia** | Panduan aksi fisik nyata (penyemprotan 150–250 ml air, penambahan serbuk gergaji/sekam bakar, penambahan sampah hijau/EM4) |
| 📈 **Alur 8 Tahapan Terstruktur** | Alur sekuensial interaktif dengan gambar edukasi, validasi tahapan, dan pencatatan aktivitas rutin berulang |
| 🌿 **Validasi Kematangan Ilmiah** | Notifikasi Telegram terisolasi pada hari ke-21 dan checklist 6 parameter fisik (skor 6/6 untuk panen, pengingat 3 hari jika belum matang) |
| 🔔 **Notifikasi Telegram Anti-Spam** | Alert status kritis dan kematangan kompos via Telegram Bot dengan *rate-limit debounce* |
| 🔧 **Kalibrasi Kelembaban Browser** | Kalibrasi mapping 2 zona ADC kapasitif (kering, ideal, basah) tanpa perlu upload ulang kode firmware ESP32 |
| 🛡️ **Keamanan Berlapis (Defense-in-Depth)** | Proteksi CSRF Token pada form login & dashboard, PDO Prepared Statements, Hash timing-safe (`hash_equals`), dan Security Headers |

---

## 🛠️ Tech Stack

### Web & Backend Application
- **Bahasa & Runtime:** PHP 8.0+ (Native Modern, PSR Compliance, Object-Oriented PDO)
- **Basis Data:** MySQL 5.7+ / MariaDB 10.4+ (InnoDB Engine, utf8mb4)
- **Containerization:** Docker & Docker Compose (Multi-container stack)
- **Web Server:** Apache (mod_rewrite, mod_headers) / Nginx Reverse Proxy (SSL TLS 1.3)

### Antarmuka Pengguna (Frontend)
- **Markup & Styling:** HTML5 Semantik, CSS3 Modern (Mobile-First Responsive Grid & Flexbox)
- **Client Logic:** Vanilla JavaScript Modern (Fetch API, Polling Asinkron, DOM Rendering)
- **Visualisasi Data:** Chart.js (Real-time dynamic canvas charting)

### Perangkat Keras (Hardware & Firmware)
- **Mikrokontroler:** ESP32 NodeMCU-32S (Wi-Fi 802.11 b/g/n)
- **Sensor Suhu:** DS18B20 Waterproof Probe (Protokol OneWire)
- **Sensor Kelembaban:** Capacitive Soil Moisture Sensor v1.2 (ADC 12-bit)
- **Driver Pengaduk:** Motor Driver BTS7960 (43A High Current H-Bridge) + Motor DC High Torque
- **Relay Modul:** Relay 5V Optocoupler (Kontrol Kipas Aerasi 12V DC)
- **Manajemen Jaringan:** WiFiManager (Hotspot Captive Portal `SmartKomposter-Setup`)

---

## 📐 Arsitektur Sistem

```
┌─────────────────┐    HTTP POST (JSON)     ┌──────────────────────┐
│  ESP32 + Sensor │ ───────────────────────▶│  Nginx Reverse Proxy │
│  • DS18B20      │   Header X-Device-Token │  • Rate Limiting     │
│  • Kapasitif ADC│◀─────────────────────── │  • SSL / TLS 1.3     │
│  • Motor BTS7960│   Polling Perintah ON/OFF└──────────┬───────────┘
│  • Relay Kipas  │                                     │ Proxy Pass (Port 8080)
└─────────────────┘                                     ▼
                                            ┌──────────────────────┐
                                            │  PHP Web Application │
                                            │  • Ingesti Telemetri │
                                            │  • 13-Rule Engine    │
                                            │  • 21-Day Lifecycle  │
                                            └──────────┬───────────┘
                                                       │
                           ┌───────────────────────────┴───────────────────────────┐
                           ▼                                                       ▼
               ┌───────────────────────┐                               ┌───────────────────────┐
               │  MariaDB / MySQL      │                               │  Telegram Bot API     │
               │  • sensor_data        │                               │  • Alert Suhu Kritis  │
               │  • control_command    │                               │  • Pengingat Cek Fisik│
               │  • compost_process    │                               │  • Konfirmasi Panen   │
               └───────────────────────┘                               └───────────────────────┘
                           │
                           ▼ HTTP Session / Cookie
               ┌───────────────────────┐
               │  Browser User / HP    │
               │  • Dashboard Realtime │
               │  • 8 Tahapan Edukasi  │
               │  • Checklist Fisik    │
               └───────────────────────┘
```

> Rincian lengkap arsitektur perangkat lunak, diagram sekuensial, dan state machine kontrol dapat dibaca pada [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md).

---

## 🗂️ Struktur Direktori Proyek

```
Smart-Komposter-Web/
├── api/                             # REST API Endpoints (Gateway Telemetri & Kontrol)
│   ├── auto_mode.php                # Pengaturan sakelar mode otomatis (ON/OFF)
│   ├── command_done.php             # Laporan konfirmasi tuntas (legacy)
│   ├── command_status.php           # Status eksekusi aktuator dari ESP32 (running/done/failed)
│   ├── control.php                  # Penerima perintah ON/OFF aktuator dari dashboard
│   ├── device_heartbeat.php         # Heartbeat koneksi online perangkat ESP32
│   ├── device_moisture_adc.php      # Laporan nilai ADC mentah sensor kelembaban
│   ├── get_command_status.php       # Polling status aktuator terkini untuk dashboard
│   ├── get_latest.php               # Data agregat telemetri sensor untuk UI real-time
│   ├── get_moisture_calibration.php # Pengambilan konfigurasi kalibrasi ADC untuk ESP32
│   ├── get_pending_command.php      # Pengambilan perintah antrean oleh ESP32
│   ├── get_stop_request.php         # Pengecekan permintaan interupsi manual (tombol OFF)
│   ├── maturity_check.php           # Pemrosesan verifikasi checklist fisik 6 parameter
│   ├── process_start.php            # Inisiasi proses pengomposan baru (Hari ke-0)
│   ├── receive_sensor.php           # Ingesti telemetri sensor dari ESP32 & evaluasi kondisi
│   └── stage_update.php             # Pembaruan progres 8 tahapan & catatan aktivitas manual
│
├── assets/                          # Aset Statis Aplikasi
│   ├── css/style.css                # Desain antarmuka responsif mobile-friendly
│   ├── js/dashboard.js              # Logika polling AJAX, Chart.js, dan interaktivitas UI
│   └── img/stages/                  # Ilustrasi edukatif resmi untuk 8 tahapan pengomposan
│
├── Database/
│   └── smartkomposter.sql           # Skema basis data lengkap & data inisialisasi awal
│
├── deploy/                          # Konfigurasi & Otomasi Deployment Produksi
│   ├── nginx.conf                   # Template reverse proxy Nginx + SSL + Rate Limiting
│   └── deploy.sh                    # Skrip bash deployment 1-langkah untuk VPS Linux
│
├── docs/                            # Dokumentasi Teknis
│   ├── ARCHITECTURE.md              # Blueprint teknis arsitektur rekayasa sistem
│   └── dashboard-preview.jpg        # Screenshot antarmuka dashboard
│
├── ESP32/
│   └── ESP32.ino                    # Kode sumber firmware mikrokontroler Arduino/C++
│
├── includes/                        # Modul Inti Backend
│   ├── config.php                   # Konfigurasi token, credentials, dan aturan kematangan
│   ├── csrf.php                     # Helper proteksi token CSRF berbasis sesi
│   ├── db.php                       # Koneksi PDO toleran multi-lingkungan (Local/Docker)
│   └── functions.php                # Mesin logika bisnis, failsafe, evaluasi sensor & Telegram
│
├── .env.example                     # Template konfigurasi variabel lingkungan
├── .gitignore                       # Berkas pengecualian Git
├── AppArchitect.md                  # File dongle aktivasi arsitektur sistem
├── Dockerfile                       # Definisi container image PHP 8.2 Apache
├── docker-compose.yml               # Orkestrasi multi-container Web + MariaDB
├── histori.php                      # Halaman audit trail & riwayat sensor lengkap
├── index.php                        # Dashboard utama monitoring, kontrol & tahapan
├── kalibrasi_sensor.php             # Halaman kalibrasi 2 zona sensor kelembaban kapasitif
├── login.php                        # Halaman masuk terproteksi CSRF & anti-bruteforce
├── logout.php                       # Terminasi sesi otentikasi
├── prd.md                           # Product Requirements Document (Master Context)
├── README.md                        # Panduan instalasi dan dokumentasi utama
└── revisi.md                        # Catatan revisi & riwayat validasi pengujian
```

---

## 🚀 Panduan Instalasi & Menjalankan Aplikasi

Aplikasi mendukung 4 pilihan deployment sesuai kebutuhan Anda:

### Opsi A: Menjalankan di Komputer Lokal (XAMPP - Rekomendasi Tugas Akhir)

1. **Unduh & Pasang XAMPP:**
   Pastikan XAMPP memiliki PHP minimal versi 8.0 ke atas. Nyalakan modul **Apache** dan **MySQL** melalui XAMPP Control Panel.
2. **Kloning / Salin Proyek:**
   Tempatkan folder proyek ke dalam direktori web root XAMPP:
   - Windows: `C:\xampp\htdocs\Smart-Komposter-Web`
   - Linux: `/opt/lampp/htdocs/Smart-Komposter-Web`
3. **Impor Basis Data:**
   - Buka phpMyAdmin di browser: `http://localhost/phpmyadmin`
   - Buat database baru dengan nama `smartkomposter` (Collation: `utf8mb4_unicode_ci`).
   - Impor file `Database/smartkomposter.sql`.
4. **Konfigurasi Kredensial:**
   Sesuaikan `includes/db.php` jika user/password MySQL lokal berbeda:
   ```php
   $DB_NAME = 'smartkomposter';
   $DB_USER = 'root';
   $DB_PASS = '';
   ```
   Buka `includes/config.php` dan masukkan token bot Telegram serta device token ESP32 Anda.
5. **Akses Aplikasi:**
   Buka browser dan arahkan ke:
   👉 **`http://localhost/Smart-Komposter-Web/login.php`**
   - Username: `admin`
   - Password: `admin123`

---

### Opsi B: Menjalankan Menggunakan Docker Compose (Multi-Container 1-Langkah)

Solusi tercepat tanpa perlu menginstal PHP atau MySQL secara manual di komputer:

1. **Salin Variabel Lingkungan:**
   ```bash
   cp .env.example .env
   ```
   Sesuaikan nilai variabel di dalam file `.env` (Token Telegram, Device Token, Password Database).
2. **Nyalakan Stack Container:**
   ```bash
   docker compose up -d --build
   ```
   Docker akan otomatis:
   - Membangun container `smartkomposter-web` (PHP 8.2 Apache dengan ekstensi PDO).
   - Menjalankan container `smartkomposter-db` (MariaDB 10.11).
   - Menginisialisasi basis data dari `Database/smartkomposter.sql` secara otomatis.
3. **Akses Dashboard:**
   Aplikasi siap diakses pada:
   👉 **`http://localhost:8080/login.php`**

---

### Opsi C: Deployment Server VPS Linux (Ubuntu / Debian + Nginx Reverse Proxy)

1. **Kloning Repositori ke VPS:**
   ```bash
   git clone https://github.com/username-anda/Smart-Komposter-Web.git /var/www/smartkomposter
   cd /var/www/smartkomposter
   ```
2. **Jalankan Skrip Deployment Otomatis:**
   ```bash
   chmod +x deploy/deploy.sh
   ./deploy/deploy.sh
   ```
3. **Konfigurasi Nginx & SSL (Certbot):**
   Salin file konfigurasi Nginx:
   ```bash
   sudo cp deploy/nginx.conf /etc/nginx/sites-available/smartkomposter.conf
   sudo ln -s /etc/nginx/sites-available/smartkomposter.conf /etc/nginx/sites-enabled/
   ```
   Ganti nama domain pada file tersebut, lalu pasang sertifikat SSL gratis:
   ```bash
   sudo certbot --nginx -d komposter.domainanda.com
   sudo systemctl reload nginx
   ```

---

### Opsi D: Deployment ke Shared Hosting / cPanel (Rumahweb / Niagahoster)

1. Kompres seluruh isi folder proyek menjadi berkas `.zip` (tanpa menyertakan `.git`, `.vscode`, `Dockerfile`, dan `docker-compose.yml`).
2. Masuk ke **cPanel File Manager**, unggah file `.zip` ke folder `public_html` (atau subdomain Anda), lalu ekstrak.
3. Buat database baru di menu **cPanel MySQL Databases**, buat pengguna database, lalu berikan hak akses (*ALL PRIVILEGES*).
4. Buka **phpMyAdmin** di cPanel, pilih database yang baru dibuat, lalu impor berkas `Database/smartkomposter.sql`.
5. Buka `includes/db.php` di cPanel File Manager, sesuaikan nama database, pengguna, dan password.
6. Buka `includes/config.php`, masukkan token Telegram dan token ESP32. Selesai!

---

## 🔌 Dokumentasi REST API

### Autentikasi API
Aplikasi menggunakan 2 model autentikasi:
1. **Perangkat IoT (ESP32):** Mengirimkan header HTTP `X-Device-Token: <TOKEN_RAHASIA>`. Diverifikasi dengan fungsi *constant-time comparison* `hash_equals()`.
2. **Pengguna Dashboard (Browser):** Memanfaatkan Session Cookie PHP (`PHPSESSID`) yang diautentikasi dengan token proteksi `X-CSRF-Token` pada setiap request mutasi (POST).

### Endpoint Perangkat ESP32

| Method | Endpoint | Format | Keterangan |
|:---|:---|:---|:---|
| **POST** | `/api/receive_sensor.php` | JSON | Mengirimkan data telemetri: `{"suhu": 45.2, "kelembaban": 58.0, "moisture_adc": 450}` |
| **GET** | `/api/get_pending_command.php` | Query | Mengambil perintah aktuator yang sedang berstatus `pending` |
| **POST** | `/api/command_status.php` | JSON | Memperbarui status perintah aktif: `{"id_command": 12, "status": "running"\|"done"\|"failed"}` |
| **GET** | `/api/get_stop_request.php` | Query | Memeriksa apakah pengguna menekan tombol OFF manual di dashboard |
| **POST** | `/api/device_heartbeat.php` | JSON | Mengirimkan sinyal detak online perangkat: `{"device_name": "ESP32", "local_ip": "192.168.1.50"}` |
| **GET** | `/api/get_moisture_calibration.php` | JSON | Mengambil konfigurasi nilai kalibrasi ADC (*dry_adc*, *ideal_adc*, *wet_adc*) |

### Endpoint Antarmuka Dashboard

| Method | Endpoint | Format | Keterangan |
|:---|:---|:---|:---|
| **GET** | `/api/get_latest.php` | JSON | Polling data telemetri terbaru, status kondisi kompos, mode otomatis, dan status koneksi ESP32 |
| **POST** | `/api/control.php` | JSON | Mengirim perintah manual aktuator: `{"device": "kipas"\|"pengaduk", "action": "ON"\|"OFF"}` |
| **POST** | `/api/auto_mode.php` | JSON | Mengubah mode otomasi sistem: `{"mode": "on"\|"off"}` |
| **POST** | `/api/process_start.php` | JSON | Memulai siklus pengomposan baru dari Hari ke-0 |
| **POST** | `/api/maturity_check.php` | JSON | Menyimpan hasil checklist 6 parameter fisik kematangan kompos |
| **POST** | `/api/stage_update.php` | JSON | Memajukan tahapan (`action: "advance"`) atau mencatat aktivitas manual (`action: "manual_action"`) |

---

## 🔒 Standar Keamanan & Perlindungan Siber

- **SQL Injection Prevention:** 100% query database menggunakan parameter PDO binding.
- **Cross-Site Scripting (XSS) Prevention:** Output HTML dinamis disaring dengan fungsi `htmlspecialchars()` dan rendering DOM berbasis `.textContent`.
- **Cross-Site Request Forgery (CSRF) Mitigation:** Seluruh formulir POST HTML dan request Fetch dilindungi token kriptografis unik berbasis sesi.
- **Session Security:** ID sesi otomatis diregenerasi (`session_regenerate_id(true)`) pasca login berhasil untuk mencegah *Session Fixation*, serta atribut cookie `HttpOnly` dan `SameSite=Lax`.
- **Brute Force Throttling:** Penundaan respons buatan sebesar 500ms (`usleep(500000)`) pada setiap percobaan autentikasi yang gagal.
- **Fail-Safe Mechanism:** Aktuator otomatis mati jika melampaui batas waktu operasi maksimal (*Kipas 300s, Pengaduk 30s*) bahkan saat koneksi server terputus.

---

## 👤 Pengembang Proyek

**Rizky Septian Anggara Putra Nawarsyah**  
Program Studi Rekayasa Sistem Komputer  
Institut Bisnis dan Teknologi Indonesia (INSTIKI)  
Tahun Akademik 2025/2026  

---

## 📄 Lisensi

Proyek ini dibuat dan dikembangkan sebagai karya **Tugas Akhir Akademik**. Seluruh kode sumber, skema arsitektur, dan dokumentasi dilindungi hak cipta penuh pengembang dan dapat dijadikan sebagai referensi riset, edukasi lingkungan, serta pengembangan teknologi Internet of Things (IoT) di bidang pertanian perkotaan dan pengelolaan sampah organik.
