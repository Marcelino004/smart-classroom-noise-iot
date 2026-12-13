/*
 * Firmware Produksi: Smart Classroom Noise Monitor
 * Hardware : ESP32-S3 N16R8 + INMP441 (I2S MEMS Microphone)
 * Backend  : https://your-domain.example/api/noise_api.php?action=ingest
 *
 * Wiring INMP441 -> ESP32-S3 N16R8 (Wajib 3.3V):
 *   VDD -> 3V3    (j21/j22)
 *   GND -> GND    (j1 / rel biru -)
 *   L/R -> GND    (rel biru -)
 *   SCK -> GPIO 4 (j19)
 *   WS  -> GPIO 5 (j18)
 *   SD  -> GPIO 6 (j17)
 *
 * Pengaturan Arduino IDE (Tools) pada COM5 (CH343 UART):
 *   Board           : ESP32S3 Dev Module
 *   Flash Size      : 16MB (128Mb)
 *   Flash Mode      : QIO 80MHz
 *   PSRAM           : OPI PSRAM
 *   USB CDC On Boot : Disabled (untuk port UART COM5)
 */

#include <Arduino.h>
#include <WiFi.h>
#include <WiFiMulti.h>
#include <WiFiClientSecure.h>
#include <HTTPClient.h>
#include <math.h>
#include <esp_arduino_version.h>

#if ESP_ARDUINO_VERSION_MAJOR >= 3
  #include <driver/i2s_std.h>
  #include <driver/gpio.h>
#else
  #include <driver/i2s.h>
#endif

// Konfigurasi pengguna (sesuaikan sebelum upload).

struct WifiCred {
  const char* ssid;
  const char* password;
};

// Bisa isi lebih dari 1 WiFi (misal Hotspot HP saat presentasi + WiFi rumah/kos).
static const WifiCred WIFI_LIST[] = {
  { "YOUR_HOTSPOT_SSID_2_4GHZ", "YOUR_HOTSPOT_PASSWORD" },
  { "YOUR_BACKUP_WIFI_SSID",    "YOUR_BACKUP_WIFI_PASSWORD" }
};
static const size_t WIFI_COUNT = sizeof(WIFI_LIST) / sizeof(WIFI_LIST[0]);

// URL server produksi Anda & Device API Key dari menu Admin Setting (/noise-classroom).
static const char* SERVER_INGEST_URL = "https://your-domain.example/api/noise_api.php?action=ingest";
static const char* DEVICE_API_KEY    = "PASTE_YOUR_ROOM_DEVICE_API_KEY_HERE";
static const char* FIRMWARE_VERSION  = "esp32s3-inmp441-v1.2-dba";

// Jeda pengiriman ke server dalam milidetik (2000 ms / 2 detik; batas server 60 req/menit).
static const uint32_t SEND_INTERVAL_MS = 2000;

// Pin I2S aman untuk ESP32-S3 N16R8 (hindari GPIO 35-37 Octal PSRAM & 19-20 USB).
static const int I2S_SCK_PIN = 4;
static const int I2S_WS_PIN  = 5;
static const int I2S_SD_PIN  = 6;

// Parameter sampling audio (16 kHz, 1024 frame stereo = ~64 ms per blok).
// Referensi INMP441 AES17: -26 dBFS RMS pada 94 dB SPL (0 dBFS sinus RMS = 2^23 / sqrt(2)).
static const uint32_t SAMPLE_RATE            = 16000;
static const size_t   STEREO_FRAMES          = 1024;
static const double   INMP441_RMS_FULL_SCALE = 5931641.6; // 8388608.0 / sqrt(2)
static const double   INMP441_REF_OFFSET     = 120.0;

// Filter A-Weighting IEC 61672 (dBA) 2-tingkat untuk 16 kHz (0.00 dB @ 1 kHz,
// -19.3 dB @ 100 Hz, -30.4 dB @ 50 Hz, -39.7 dB @ 31.5 Hz).
struct BiquadFilter {
  double b0, b1, b2, a1, a2;
  double z1, z2;

  void reset() {
    z1 = 0.0;
    z2 = 0.0;
  }

  double process(double x) {
    double y = b0 * x + z1;
    z1 = b1 * x - a1 * y + z2;
    z2 = b2 * x - a2 * y;
    return y;
  }
};

static BiquadFilter aWeightStage1 = {
  0.9919595623, -1.9839191247, 0.9919595623,
  -1.9838866698, 0.9839515796,
  0.0, 0.0
};
static BiquadFilter aWeightStage2 = {
  1.0662672629, -2.1325345258, 1.0662672629,
  -1.7039451921, 0.7144891894,
  0.0, 0.0
};

// Buffer dan state internal.

static WiFiMulti wifiMulti;
static int32_t stereoBuf[STEREO_FRAMES * 2];

// Ring buffer sederhana untuk menampung data saat WiFi sempat terputus.
struct PendingReading {
  float dbAvg;
  float dbMax;
  float dbMin;
  int rssi;
};

static const size_t QUEUE_CAPACITY = 40;
static PendingReading offlineQueue[QUEUE_CAPACITY];
static size_t queueHead = 0;
static size_t queueCount = 0;

#if ESP_ARDUINO_VERSION_MAJOR >= 3
static i2s_chan_handle_t rxChan = NULL;
#endif

static uint32_t windowStartMs = 0;
static double   windowDbSum   = 0.0;
static double   windowDbMax   = 0.0;
static double   windowDbMin   = 140.0;
static uint32_t windowFrames  = 0;

bool initI2S() {
#if ESP_ARDUINO_VERSION_MAJOR >= 3
  i2s_chan_config_t chanCfg = I2S_CHANNEL_DEFAULT_CONFIG(I2S_NUM_0, I2S_ROLE_MASTER);
  chanCfg.dma_desc_num = 6;
  chanCfg.dma_frame_num = 512;
  if (i2s_new_channel(&chanCfg, NULL, &rxChan) != ESP_OK) {
    return false;
  }

  // Mode stereo 32-bit + pull-down SD mencegah bug slot mono pada ESP32-S3 Core 3.x.
  i2s_std_config_t stdCfg = {
    .clk_cfg = I2S_STD_CLK_DEFAULT_CONFIG(SAMPLE_RATE),
    .slot_cfg = I2S_STD_PHILIPS_SLOT_DEFAULT_CONFIG(I2S_DATA_BIT_WIDTH_32BIT, I2S_SLOT_MODE_STEREO),
    .gpio_cfg = {
      .mclk = I2S_GPIO_UNUSED,
      .bclk = (gpio_num_t)I2S_SCK_PIN,
      .ws   = (gpio_num_t)I2S_WS_PIN,
      .dout = I2S_GPIO_UNUSED,
      .din  = (gpio_num_t)I2S_SD_PIN,
      .invert_flags = { false, false, false },
    },
  };
  stdCfg.slot_cfg.slot_bit_width = I2S_SLOT_BIT_WIDTH_32BIT;
  stdCfg.slot_cfg.slot_mask = I2S_STD_SLOT_BOTH;

  if (i2s_channel_init_std_mode(rxChan, &stdCfg) != ESP_OK) {
    return false;
  }
  gpio_set_pull_mode((gpio_num_t)I2S_SD_PIN, GPIO_PULLDOWN_ONLY);
  return i2s_channel_enable(rxChan) == ESP_OK;
#else
  i2s_config_t i2sCfg = {
    .mode = (i2s_mode_t)(I2S_MODE_MASTER | I2S_MODE_RX),
    .sample_rate = SAMPLE_RATE,
    .bits_per_sample = I2S_BITS_PER_SAMPLE_32BIT,
    .channel_format = I2S_CHANNEL_FMT_RIGHT_LEFT,
    .communication_format = I2S_COMM_FORMAT_STAND_I2S,
    .intr_alloc_flags = ESP_INTR_FLAG_LEVEL1,
    .dma_buf_count = 6,
    .dma_buf_len = 512,
    .use_apll = false,
    .tx_desc_auto_clear = false,
    .fixed_mclk = 0
  };
  i2s_pin_config_t pinCfg = {
    .bck_io_num = I2S_SCK_PIN,
    .ws_io_num = I2S_WS_PIN,
    .data_out_num = I2S_PIN_NO_CHANGE,
    .data_in_num = I2S_SD_PIN
  };
  if (i2s_driver_install(I2S_NUM_0, &i2sCfg, 0, NULL) != ESP_OK) {
    return false;
  }
  return i2s_set_pin(I2S_NUM_0, &pinCfg) == ESP_OK;
#endif
}

size_t readStereoFrames(int32_t* dst, size_t stereoFrames) {
  size_t bytesRead = 0;
  size_t bytesToRead = stereoFrames * 2 * sizeof(int32_t);
#if ESP_ARDUINO_VERSION_MAJOR >= 3
  if (i2s_channel_read(rxChan, dst, bytesToRead, &bytesRead, pdMS_TO_TICKS(400)) != ESP_OK) {
    return 0;
  }
#else
  if (i2s_read(I2S_NUM_0, dst, bytesToRead, &bytesRead, pdMS_TO_TICKS(400)) != ESP_OK) {
    return 0;
  }
#endif
  return bytesRead / (2 * sizeof(int32_t));
}

double computeLeftDbaRms(const int32_t* buf, size_t frames) {
  // Hasil diagnostik hex ESP32-S3 Core 3.x + INMP441 (L/R -> GND):
  // Data 24-bit aktif pada kanal LEFT (offset 0) di bit 31..9 -> geser >> 9.
  double sumSq = 0.0;
  for (size_t i = 0; i < frames; i++) {
    int32_t s24 = buf[i * 2] >> 9;
    double y = aWeightStage2.process(aWeightStage1.process((double)s24));
    sumSq += y * y;
  }
  return sqrt(sumSq / (double)frames);
}

void warmupAudioPipeline(int discardBlocks) {
  // Buang beberapa blok DMA agar transien filter & sisa burst WiFi TX tidak memicu spike palsu.
  aWeightStage1.reset();
  aWeightStage2.reset();
  for (int b = 0; b < discardBlocks; b++) {
    size_t frames = readStereoFrames(stereoBuf, STEREO_FRAMES);
    if (frames > 0) {
      computeLeftDbaRms(stereoBuf, frames);
    }
  }
}

double sampleFrameDb() {
  size_t frames = readStereoFrames(stereoBuf, STEREO_FRAMES);
  if (frames == 0) {
    return -1.0;
  }

  double rms = computeLeftDbaRms(stereoBuf, frames);
  double dbfs = (rms > 1.0) ? (20.0 * log10(rms / INMP441_RMS_FULL_SCALE)) : -96.0;
  return constrain(dbfs + INMP441_REF_OFFSET, 20.0, 130.0);
}

void enqueueReading(const PendingReading& item) {
  if (queueCount == QUEUE_CAPACITY) {
    queueHead = (queueHead + 1) % QUEUE_CAPACITY;
    queueCount--;
  }
  size_t tail = (queueHead + queueCount) % QUEUE_CAPACITY;
  offlineQueue[tail] = item;
  queueCount++;
}

bool postReadingToServer(const PendingReading& item) {
  if (WiFi.status() != WL_CONNECTED) {
    return false;
  }

  WiFiClientSecure client;
  // Cloudflare Tunnel merotasi edge certificate berkala; setInsecure menjaga demo stabil.
  // Untuk produksi ketat dengan CA pinning, ganti dengan client.setCACert(ROOT_CA).
  client.setInsecure();
  client.setTimeout(6);

  HTTPClient http;
  if (!http.begin(client, SERVER_INGEST_URL)) {
    Serial.println("[HTTP] Gagal membuka koneksi ke URL server.");
    return false;
  }

  http.setTimeout(6000);
  http.addHeader("Content-Type", "application/json");
  http.addHeader("X-Device-Key", DEVICE_API_KEY);

  char payload[200];
  snprintf(
    payload,
    sizeof(payload),
    "{\"db_avg\":%.1f,\"db_max\":%.1f,\"db_min\":%.1f,\"rssi\":%d,\"firmware\":\"%s\"}",
    item.dbAvg,
    item.dbMax,
    item.dbMin,
    item.rssi,
    FIRMWARE_VERSION
  );

  int httpCode = http.POST((uint8_t*)payload, strlen(payload));
  if (httpCode > 0) {
    String resp = http.getString();
    Serial.printf("[HTTP %d] Raw=%.1f dB | Max=%.1f | Min=%.1f | RSSI=%d dBm | Resp=%s\n",
                  httpCode, item.dbAvg, item.dbMax, item.dbMin, item.rssi, resp.c_str());
    http.end();
    return (httpCode >= 200 && httpCode < 300);
  }

  Serial.printf("[HTTP GAGAL] Kode=%d (%s)\n", httpCode, http.errorToString(httpCode).c_str());
  http.end();
  return false;
}

void flushOfflineQueue() {
  // Kirim maksimal 3 data tertunda per siklus agar sampling audio tidak macet.
  int sent = 0;
  while (queueCount > 0 && sent < 3 && WiFi.status() == WL_CONNECTED) {
    if (!postReadingToServer(offlineQueue[queueHead])) {
      break;
    }
    queueHead = (queueHead + 1) % QUEUE_CAPACITY;
    queueCount--;
    sent++;
    delay(250);
  }
}

void ensureWifiConnected() {
  if (WiFi.status() == WL_CONNECTED) {
    return;
  }
  Serial.print("[WiFi] Mencoba menyambung...");
  if (wifiMulti.run(5000) == WL_CONNECTED) {
    Serial.printf(" Tersambung ke %s (IP: %s, RSSI: %d dBm)\n",
                  WiFi.SSID().c_str(),
                  WiFi.localIP().toString().c_str(),
                  WiFi.RSSI());
  } else {
    Serial.println(" Belum tersambung (data disimpan sementara di antrean).");
  }
}

void setup() {
  Serial.begin(115200);
  delay(1500);
  Serial.println("\n=== Smart Classroom Noise Monitor (ESP32-S3 N16R8 + INMP441) ===");

  if (!initI2S()) {
    Serial.println("[GAGAL] Inisialisasi I2S INMP441 gagal. Cek pin SCK=4, WS=5, SD=6.");
    while (true) {
      delay(1000);
    }
  }
  Serial.println("[OK] Sensor INMP441 aktif (LEFT-only >>9 + A-Weighting dBA).");

  WiFi.mode(WIFI_STA);
  for (size_t i = 0; i < WIFI_COUNT; i++) {
    wifiMulti.addAP(WIFI_LIST[i].ssid, WIFI_LIST[i].password);
  }
  ensureWifiConnected();

  warmupAudioPipeline(4);
  windowStartMs = millis();
}

void loop() {
  double frameDb = sampleFrameDb();
  if (frameDb > 0.0) {
    windowDbSum += frameDb;
    if (frameDb > windowDbMax) windowDbMax = frameDb;
    if (frameDb < windowDbMin) windowDbMin = frameDb;
    windowFrames++;
  }

  uint32_t nowMs = millis();
  if ((nowMs - windowStartMs) >= SEND_INTERVAL_MS && windowFrames > 0) {
    PendingReading rec;
    rec.dbAvg = (float)(windowDbSum / (double)windowFrames);
    rec.dbMax = (float)windowDbMax;
    rec.dbMin = (float)windowDbMin;
    rec.rssi  = (WiFi.status() == WL_CONNECTED) ? WiFi.RSSI() : -100;

    windowStartMs = nowMs;
    windowDbSum   = 0.0;
    windowDbMax   = 0.0;
    windowDbMin   = 140.0;
    windowFrames  = 0;

    ensureWifiConnected();
    if (WiFi.status() == WL_CONNECTED) {
      if (queueCount > 0) {
        flushOfflineQueue();
      }
      if (!postReadingToServer(rec)) {
        enqueueReading(rec);
      }
    } else {
      enqueueReading(rec);
      Serial.printf("[OFFLINE] Raw=%.1f dB disimpan ke antrean (%u/%u)\n",
                    rec.dbAvg, (unsigned)queueCount, (unsigned)QUEUE_CAPACITY);
    }
    // Segarkan DMA & filter setelah transmisi HTTPS agar burst WiFi tidak jadi spike palsu.
    warmupAudioPipeline(3);
    windowStartMs = millis();
  }
}
