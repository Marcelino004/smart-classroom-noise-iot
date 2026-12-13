/*
 * Tahap 1 (Diagnostik Stereo): Uji Sensor INMP441 pada ESP32-S3 N16R8
 * Membaca kanal LEFT dan RIGHT sekaligus beserta sampel HEX mentah untuk
 * memastikan I2S ESP32-S3 Core 3.x dan wiring INMP441 bekerja akurat.
 *
 * Wiring (Wajib 3.3V):
 *   INMP441 VDD -> 3V3    (j21/j22)
 *   INMP441 GND -> GND    (j1 / rel biru -)
 *   INMP441 L/R -> GND    (rel biru -)
 *   INMP441 SCK -> GPIO 4 (j19)
 *   INMP441 WS  -> GPIO 5 (j18)
 *   INMP441 SD  -> GPIO 6 (j17)
 */

#include <Arduino.h>
#include <math.h>
#include <esp_arduino_version.h>

#if ESP_ARDUINO_VERSION_MAJOR >= 3
  #include <driver/i2s_std.h>
  #include <driver/gpio.h>
#else
  #include <driver/i2s.h>
#endif

static const int I2S_SCK_PIN = 4;
static const int I2S_WS_PIN  = 5;
static const int I2S_SD_PIN  = 6;

static const uint32_t SAMPLE_RATE            = 16000;
static const size_t   STEREO_FRAMES          = 1024; // 1024 pasangan L+R (~64 ms)
static const double   INMP441_RMS_FULL_SCALE = 5931641.6; // 8388608.0 / sqrt(2)
static const double   INMP441_REF_OFFSET     = 120.0;

struct BiquadFilter {
  double b0, b1, b2, a1, a2;
  double z1, z2;

  void reset() { z1 = 0.0; z2 = 0.0; }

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

static int32_t stereoBuf[STEREO_FRAMES * 2];

#if ESP_ARDUINO_VERSION_MAJOR >= 3
static i2s_chan_handle_t rxChan = NULL;
#endif

bool initI2S() {
#if ESP_ARDUINO_VERSION_MAJOR >= 3
  i2s_chan_config_t chanCfg = I2S_CHANNEL_DEFAULT_CONFIG(I2S_NUM_0, I2S_ROLE_MASTER);
  chanCfg.dma_desc_num = 6;
  chanCfg.dma_frame_num = 512;
  if (i2s_new_channel(&chanCfg, NULL, &rxChan) != ESP_OK) {
    return false;
  }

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
  // Aktifkan pull-down lemah pada SD agar slot kosong tidak mengambang menangkap noise 50 Hz.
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

size_t readStereo(int32_t* dst, size_t stereoFrames) {
  size_t bytesRead = 0;
  size_t bytesToRead = stereoFrames * 2 * sizeof(int32_t);
#if ESP_ARDUINO_VERSION_MAJOR >= 3
  if (i2s_channel_read(rxChan, dst, bytesToRead, &bytesRead, pdMS_TO_TICKS(500)) != ESP_OK) {
    return 0;
  }
#else
  if (i2s_read(I2S_NUM_0, dst, bytesToRead, &bytesRead, pdMS_TO_TICKS(500)) != ESP_OK) {
    return 0;
  }
#endif
  return bytesRead / (2 * sizeof(int32_t));
}

void computeDbaVsRaw(const int32_t* buf, size_t frames,
                     double& outDba, double& outDbz, int32_t& outPeakDba, uint32_t& sampleHex) {
  double sum = 0.0;
  for (size_t i = 0; i < frames; i++) {
    int32_t s24 = buf[i * 2] >> 9;
    sum += (double)s24;
  }
  double mean = sum / (double)frames;

  double sumSqRaw = 0.0;
  double sumSqDba = 0.0;
  int32_t peakDba = 0;
  for (size_t i = 0; i < frames; i++) {
    int32_t s24 = buf[i * 2] >> 9;
    double ac = (double)s24 - mean;
    sumSqRaw += ac * ac;

    double y = aWeightStage2.process(aWeightStage1.process((double)s24));
    sumSqDba += y * y;
    int32_t a = (int32_t)fabs(y);
    if (a > peakDba) peakDba = a;
  }

  double rmsRaw = sqrt(sumSqRaw / (double)frames);
  double rmsDba = sqrt(sumSqDba / (double)frames);
  double dbfsRaw = (rmsRaw > 1.0) ? (20.0 * log10(rmsRaw / INMP441_RMS_FULL_SCALE)) : -96.0;
  double dbfsDba = (rmsDba > 1.0) ? (20.0 * log10(rmsDba / INMP441_RMS_FULL_SCALE)) : -96.0;

  outDbz = constrain(dbfsRaw + INMP441_REF_OFFSET, 20.0, 130.0);
  outDba = constrain(dbfsDba + INMP441_REF_OFFSET, 20.0, 130.0);
  outPeakDba = peakDba;
  sampleHex = (uint32_t)buf[0];
}

void setup() {
  Serial.begin(115200);
  delay(1200);
  Serial.println("\n=== Diagnostik dBA vs Raw INMP441 (ESP32-S3 N16R8) ===");
  if (!initI2S()) {
    Serial.println("[GAGAL] Inisialisasi I2S gagal.");
    while (true) delay(1000);
  }
  Serial.println("[OK] I2S Stereo aktif (LEFT >>9 + Filter A-Weighting dBA).");

  // Warm-up 4 blok agar transien DC awal stabil sebelum mencetak hasil.
  aWeightStage1.reset();
  aWeightStage2.reset();
  for (int b = 0; b < 4; b++) {
    size_t f = readStereo(stereoBuf, STEREO_FRAMES);
    if (f > 0) {
      double d1, d2; int32_t p; uint32_t h;
      computeDbaVsRaw(stereoBuf, f, d1, d2, p, h);
    }
  }
}

void loop() {
  // Baca kontinyu 5 blok (~320 ms) tanpa delay agar state filter A-Weighting tetap mulus.
  double dbaSum = 0.0, dbzSum = 0.0;
  int32_t maxPk = 0;
  uint32_t lastHex = 0;
  int okBlocks = 0;

  for (int b = 0; b < 5; b++) {
    size_t frames = readStereo(stereoBuf, STEREO_FRAMES);
    if (frames == 0) continue;
    double dba = 0, dbz = 0;
    int32_t pk = 0;
    computeDbaVsRaw(stereoBuf, frames, dba, dbz, pk, lastHex);
    dbaSum += dba;
    dbzSum += dbz;
    if (pk > maxPk) maxPk = pk;
    okBlocks++;
  }

  if (okBlocks == 0) {
    Serial.println("[PERINGATAN] Tidak ada sampel I2S.");
    delay(300);
    return;
  }

  Serial.printf("Filter dBA: %5.1f dB | Raw dBZ: %5.1f dB | Peak_dBA=%6ld | L_hex=0x%08lX\n",
                dbaSum / okBlocks, dbzSum / okBlocks, (long)maxPk, (unsigned long)lastHex);
}
