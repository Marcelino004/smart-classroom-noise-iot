# Security Policy & Architecture

## Privacy-by-Design (Edge Audio Processing)
- Raw audio PCM samples captured by the **INMP441** microphone are processed strictly inside ESP32-S3 RAM to compute **A-weighted dBA** statistics (`db_avg`, `db_max`, `db_min`).
- Raw audio buffers are immediately discarded; **zero audio recordings** are stored on the device or transmitted to the server.

## Built-In Security Controls
- **Hashed Device Authentication:** Per-room `X-Device-Key` tokens are displayed once on creation and stored exclusively as **SHA-256** hashes (`noise_rooms.device_key_hash`), verified with `hash_equals()`.
- **Admin-Only RBAC:** Administrative actions (room CRUD, calibration offset, API key regeneration, log reset, system settings, CSV export) require an authenticated `role = admin` session token; non-admin accounts receive `HTTP 403`.
- **Rate Limiting & Input Validation:** Ingest endpoint enforces range validation (`0-140 dB`) and per-room rate limiting (`60 requests/min`), plus brute-force login throttling.
- **Injection & Crawler Protection:** All SQL queries use **PDO Prepared Statements** (`ATTR_EMULATE_PREPARES => false`), DOM rendering escapes untrusted text, CSV exports neutralize formula injection (`=`, `+`, `-`, `@`), and unlisted routes send `X-Robots-Tag: noindex, nofollow, noarchive`.

## Safe Deployment Checklist
1. Never commit `config/database.php`, `config/db.local.php`, `.env`, WiFi credentials, or real `DEVICE_API_KEY` values.
2. Always serve `/noise-classroom` and `api/noise_api.php` over **HTTPS (TLS)**.
3. For strict TLS certificate verification on ESP32-S3, replace `client.setInsecure()` in firmware with `client.setCACert(ROOT_CA)` pinned to your CA certificate.
