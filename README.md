# Smart Classroom Noise Monitoring System (IoT)

Sistem pemantauan tingkat kebisingan ruang kelas secara real-time berbasis **ESP32-S3 N16R8**, mikrofon MEMS digital **INMP441 (I2S 24-bit)**, filter digital **IEC 61672 A-Weighting (`dBA`)** di sisi edge, serta dashboard web mandiri (**PHP 8 + MariaDB + Vanilla JS/SVG**).

Dirancang dengan prinsip **privasi penuh tanpa rekaman suara**: seluruh sampel audio diolah langsung di RAM ESP32-S3 menjadi angka statistik intensitas desibel (`avg`, `max`, `min`) lalu segera dibuang.

---

## Fitur Utama

- **Edge Processing Tanpa Rekaman Audio:** Pengambilan sampel I2S 16 kHz dilakukan langsung di ESP32-S3; 0 berkas suara disimpan atau dikirim ke server.
- **Filter Digital A-Weighting IEC 61672 (`dBA`):** Cascade 2-tingkat biquad IIR presisi ganda pada FPU ESP32-S3 (`0,0 dB @ 1 kHz`, `-19,3 dB @ 100 Hz`, `-30,4 dB @ 50 Hz`, `-39,7 dB @ 31,5 Hz`) untuk meredam getaran meja, dengung 50 Hz, dan derau frekuensi rendah.
- **Perbaikan I2S ESP32-S3 Core 3.x:** Mode Stereo 32-bit + internal `GPIO_PULLDOWN_ONLY` pada pin `SD` (GPIO 6) + koreksi geser bit `>> 9` + flush 3 blok DMA pasca-HTTPS untuk mencegah glitch skala penuh `2^23` dan spike radio WiFi.
- **Tahan Putus Koneksi (Store-and-Forward):** Ring buffer RAM berkapasitas 40 paket menyimpan pembacaan saat WiFi terputus dan mengirim ulang otomatis saat koneksi pulih.
- **Dashboard Web Mandiri & Responsif:** Tampilan publik unlisted (`/noise-classroom`), grafik tren SVG real-time (`15 Menit`, `1 Jam`, `6 Jam`, `24 Jam`), dukungan multi-ruangan dinamis, jam server tersinkronisasi per detik, dan kontras WCAG AA.
- **Panel Admin Setting Aman:** Manajemen multi-ruangan, kalibrasi offset jarak jauh tanpa upload ulang ESP32 (menyimpan `raw_db_avg` sekaligus `db_avg`), regenerasi Device API Key (hash SHA-256), pengaturan mode akses (*Unlisted* vs *Privat Ketat*), retensi otomatis log database, dan **Export Laporan CSV**.

---

## Arsitektur Sistem (Input - Process - Output)

![Block Diagram IPO](docs/images/block-diagram-ipo.png)

---

## Perangkat Keras & Pengkabelan (Wiring)

![Wiring Diagram](docs/images/wiring-diagram.png)

| Pin INMP441 | Pin ESP32-S3 N16R8 | Fungsi |
| :--- | :--- | :--- |
| `VDD` | `3V3` *(wajib 3.3V, bukan 5V)* | Catu daya modul MEMS |
| `GND` | `GND` | Ground bersama |
| `L/R` | `GND` | Kanal audio Left (kiri) |
| `SCK` | `GPIO 4` | Serial Clock (BCLK) |
| `WS` | `GPIO 5` | Word Select (LRCLK) |
| `SD` | `GPIO 6` | Serial Data (DOUT) |

> **Catatan ESP32-S3 N16R8:** Hindari `GPIO 35, 36, 37` (dipakai Octal PSRAM internal) dan `GPIO 19, 20` (USB Native).

---

## Flowchart Firmware (`v1.2-dba`) & Backend

![System Flowchart](docs/images/flowchart.png)

---

## Struktur Repositori

```text
smart-classroom-noise-iot/
├── noise-classroom.html                         # Halaman utama dashboard (Classroom + Login/Admin)
├── css/noise-classroom.css                      # Stylesheet responsif (WCAG AA)
├── js/noise-classroom.js                        # Polling real-time, grafik SVG, jam server, kontrol Admin
├── api/noise_api.php                            # REST API (ingest ESP32, public_status, admin CRUD, CSV)
├── config/database.example.php                  # Template koneksi PDO & validasi Origin (salin ke database.php)
├── database/schema.sql                          # Skema MariaDB/MySQL mandiri
├── firmware/
│   ├── README.md                                # Panduan setup Arduino IDE ESP32-S3 N16R8
│   ├── smart_classroom_noise_esp32s3/           # Firmware produksi v1.2-dba (kirim tiap 2 detik)
│   └── test_inmp441_serial/                     # Sketch diagnostik Filter dBA vs Raw dBZ
└── docs/
    ├── nginx-noise-classroom.example.conf       # Contoh konfigurasi Nginx + header noindex
    └── images/                                  # Diagram blok IPO, wiring, dan flowchart
```

---

## Panduan Instalasi Cepat

### 1. Database & Backend Web (PHP 8 + MariaDB + Nginx/Apache)
1. Impor skema database:
   ```bash
   mysql -u root -p < database/schema.sql
   ```
2. Buat akun Admin pertama di tabel `users` (gunakan hash bcrypt dari `password_hash()` PHP).
3. Salin template konfigurasi database dan sesuaikan kredensial lokal Anda (berkas ini otomatis diabaikan oleh `.gitignore`):
   ```bash
   cp config/database.example.php config/database.php
   ```
4. Konfigurasikan virtual host Nginx sesuai contoh di `docs/nginx-noise-classroom.example.conf`, lalu akses `/noise-classroom` dan login sebagai Admin untuk menambahkan ruang kelas pertama serta menyalin **Device API Key**.

### 2. Firmware ESP32-S3 (Arduino IDE)
1. Instal board package **esp32 by Espressif** (versi `3.x`) di Arduino IDE.
2. Pilih **Board:** `ESP32S3 Dev Module`, **Flash Size:** `16MB (128Mb)`, **Flash Mode:** `QIO 80MHz`, **PSRAM:** `OPI PSRAM`.
3. Uji rangkaian terlebih dahulu memakai `firmware/test_inmp441_serial/test_inmp441_serial.ino` (`115200 baud`).
4. Buka `firmware/smart_classroom_noise_esp32s3/smart_classroom_noise_esp32s3.ino`, isi `WIFI_LIST[]` (2.4 GHz), `SERVER_INGEST_URL`, dan `DEVICE_API_KEY`, lalu upload ke ESP32-S3.
5. Cocokkan pembacaan dengan aplikasi *Sound Level Meter* dan atur **Offset Kalibrasi Sensor (dB)** langsung melalui menu **Admin Setting** tanpa perlu upload ulang firmware.

---

## Keamanan
Detail arsitektur keamanan dan checklist deployment tersedia pada [SECURITY.md](SECURITY.md).

## Lisensi
Proyek ini dirilis di bawah lisensi [MIT](LICENSE).
