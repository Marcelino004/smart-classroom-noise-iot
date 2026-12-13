# Firmware ESP32-S3 N16R8 + INMP441 (`v1.2-dba`)

## Daftar Sketch
1. `test_inmp441_serial/test_inmp441_serial.ino`: Sketch diagnostik lokal untuk membandingkan pembacaan **Filter A-Weighting (`dBA`)** vs **Raw (`dBZ`)** dan memverifikasi bit alignment I2S lewat Serial Monitor (`115200 baud`).
2. `smart_classroom_noise_esp32s3/smart_classroom_noise_esp32s3.ino`: Firmware produksi (`v1.2-dba`) yang menerapkan koreksi geser bit `>> 9`, filter IEC 61672 A-Weighting 2-tingkat, flush 3 blok DMA pasca-HTTPS, antrean offline 40 paket, serta pengiriman HTTPS POST tiap 2 detik.

## Pengkabelan (Wiring) INMP441 ke ESP32-S3 N16R8
> **Peringatan:** Pin `VDD` INMP441 **wajib 3.3V** (jangan dihubungkan ke `5V`). Hindari GPIO `35-37` (Octal PSRAM pada N16R8) dan GPIO `19-20` (USB Native).

| Pin INMP441 | Pin ESP32-S3 N16R8 | Fungsi |
| :--- | :--- | :--- |
| `VDD` | `3V3` | Catu daya 3.3V |
| `GND` | `GND` | Referensi ground bersama |
| `L/R` | `GND` | Memilih kanal Left (kiri) |
| `SCK` | `GPIO 4` | Serial Clock (BCLK) |
| `WS` | `GPIO 5` | Word Select (LRCLK) |
| `SD` | `GPIO 6` | Serial Data (DOUT, dengan internal pull-down) |

## Pengaturan Arduino IDE (Board Manager `esp32` Core 3.x)
- **Board:** `ESP32S3 Dev Module`
- **Flash Size:** `16MB (128Mb)`
- **Flash Mode:** `QIO 80MHz`
- **PSRAM:** `OPI PSRAM`
- **USB CDC On Boot:** `Disabled` (bila memakai port UART CH343; ubah `Enabled` bila memakai port USB OTG native)

## Konfigurasi Sebelum Upload
Buka `smart_classroom_noise_esp32s3/smart_classroom_noise_esp32s3.ino` lalu isi:
1. `WIFI_LIST[]` (wajib WiFi **2.4 GHz**; ESP32-S3 tidak mendukung 5 GHz).
2. `SERVER_INGEST_URL` (contoh: `https://your-domain.example/api/noise_api.php?action=ingest`).
3. `DEVICE_API_KEY` yang dihasilkan dari menu **Admin Setting** di dashboard web.

> Jangan pernah meng-commit WiFi password atau `DEVICE_API_KEY` asli ke Git.
