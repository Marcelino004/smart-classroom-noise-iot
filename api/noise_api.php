<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

date_default_timezone_set('Asia/Jakarta');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
header('X-Robots-Tag: noindex, nofollow, noarchive');

function noiseJson(array $payload, int $status = 200): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function noiseReadBody(): array {
    $raw = file_get_contents('php://input');
    if (!$raw) {
        return $_POST ?: [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : ($_POST ?: []);
}

function noiseClientIp(): string {
    $remoteAddr = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    if (in_array($remoteAddr, ['127.0.0.1', '::1'], true)) {
        foreach ([$_SERVER['HTTP_CF_CONNECTING_IP'] ?? '', $_SERVER['HTTP_X_REAL_IP'] ?? ''] as $ip) {
            $clean = trim((string)$ip);
            if ($clean !== '' && filter_var($clean, FILTER_VALIDATE_IP)) {
                return $clean;
            }
        }
    }
    if ($remoteAddr !== '' && filter_var($remoteAddr, FILTER_VALIDATE_IP)) {
        return $remoteAddr;
    }
    return '0.0.0.0';
}

function noiseDeviceSummary(): string {
    $ua = trim((string)($_SERVER['HTTP_USER_AGENT'] ?? 'Unknown Browser'));
    return mb_substr($ua, 0, 240);
}

function noiseEnsureSchema(PDO $pdo): void {
    static $ready = false;
    if ($ready) {
        return;
    }

    // Ensure session, rate-limit, and noise monitoring tables exist.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS igts_user_sessions (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            token_hash CHAR(64) NOT NULL UNIQUE,
            role VARCHAR(20) NOT NULL DEFAULT 'reporter',
            device_info VARCHAR(255) NOT NULL DEFAULT '',
            ip_address VARCHAR(60) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            expires_at DATETIME NOT NULL,
            INDEX idx_sess_user (user_id),
            INDEX idx_sess_exp (expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS igts_rate_limits (
            bucket_key CHAR(64) NOT NULL PRIMARY KEY,
            attempts INT UNSIGNED NOT NULL DEFAULT 0,
            window_started_at DATETIME NOT NULL,
            blocked_until DATETIME NULL DEFAULT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS noise_rooms (
            id INT AUTO_INCREMENT PRIMARY KEY,
            room_code VARCHAR(40) NOT NULL UNIQUE,
            room_name VARCHAR(120) NOT NULL,
            location_label VARCHAR(150) NOT NULL DEFAULT '',
            device_key_hash CHAR(64) NOT NULL UNIQUE,
            device_key_preview VARCHAR(24) NOT NULL DEFAULT '',
            threshold_warn DECIMAL(5,1) NOT NULL DEFAULT 50.0,
            threshold_danger DECIMAL(5,1) NOT NULL DEFAULT 65.0,
            calibration_offset DECIMAL(5,1) NOT NULL DEFAULT 0.0,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            last_raw_db_avg DECIMAL(5,1) NULL DEFAULT NULL,
            last_db_avg DECIMAL(5,1) NULL DEFAULT NULL,
            last_db_max DECIMAL(5,1) NULL DEFAULT NULL,
            last_db_min DECIMAL(5,1) NULL DEFAULT NULL,
            last_status VARCHAR(20) NOT NULL DEFAULT 'offline',
            last_rssi SMALLINT NULL DEFAULT NULL,
            last_firmware VARCHAR(40) NULL DEFAULT NULL,
            last_seen_at DATETIME NULL DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_noise_rooms_active (is_active, room_code)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS noise_readings (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            room_id INT NOT NULL,
            raw_db_avg DECIMAL(5,1) NOT NULL,
            db_avg DECIMAL(5,1) NOT NULL,
            db_max DECIMAL(5,1) NOT NULL,
            db_min DECIMAL(5,1) NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'quiet',
            rssi SMALLINT NULL DEFAULT NULL,
            recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_noise_room_time (room_id, recorded_at),
            INDEX idx_noise_recorded_at (recorded_at),
            CONSTRAINT fk_noise_readings_room
                FOREIGN KEY (room_id) REFERENCES noise_rooms(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS noise_settings (
            setting_key VARCHAR(64) NOT NULL PRIMARY KEY,
            setting_value VARCHAR(255) NOT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $defaults = [
        'access_mode' => 'unlisted',
        'offline_timeout_sec' => '15',
        'refresh_interval_sec' => '3',
        'retention_days' => '14',
    ];
    $stmtSeed = $pdo->prepare("INSERT IGNORE INTO noise_settings (setting_key, setting_value) VALUES (:k, :v)");
    foreach ($defaults as $k => $v) {
        $stmtSeed->execute([':k' => $k, ':v' => $v]);
    }

    $ready = true;
}

function noiseGetSettings(PDO $pdo): array {
    $rows = $pdo->query("SELECT setting_key, setting_value FROM noise_settings")->fetchAll(PDO::FETCH_KEY_PAIR);
    $accessMode = in_array((string)($rows['access_mode'] ?? 'unlisted'), ['unlisted', 'admin_only'], true)
        ? (string)$rows['access_mode']
        : 'unlisted';
    $offlineTimeout = max(5, min(300, (int)($rows['offline_timeout_sec'] ?? 15)));
    $refreshInterval = (int)($rows['refresh_interval_sec'] ?? 3);
    if (!in_array($refreshInterval, [2, 3, 5, 10], true)) {
        $refreshInterval = 3;
    }
    $retentionDays = max(1, min(90, (int)($rows['retention_days'] ?? 14)));

    return [
        'accessMode' => $accessMode,
        'offlineTimeoutSec' => $offlineTimeout,
        'refreshIntervalSec' => $refreshInterval,
        'retentionDays' => $retentionDays,
    ];
}

function noiseClassifyDb(float $dbAvg, float $warnThreshold, float $dangerThreshold): string {
    if ($dbAvg >= $dangerThreshold) {
        return 'loud';
    }
    if ($dbAvg >= $warnThreshold) {
        return 'moderate';
    }
    return 'quiet';
}

function noiseClampDb(float $val): float {
    return round(max(0.0, min(140.0, $val)), 1);
}

function noiseGetSessionToken(array $body = []): string {
    $hdr = trim((string)($_SERVER['HTTP_X_IGTS_SESSION_TOKEN'] ?? ''));
    if ($hdr !== '') {
        return $hdr;
    }
    $auth = trim((string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
    if (stripos($auth, 'Bearer ') === 0) {
        return trim(substr($auth, 7));
    }
    return trim((string)($body['sessionToken'] ?? ''));
}

function noiseAuthenticateAdmin(PDO $pdo, array $body = []): ?array {
    $token = noiseGetSessionToken($body);
    if ($token === '' || strlen($token) < 16 || strlen($token) > 256) {
        return null;
    }
    $tokenHash = hash('sha256', $token);
    $stmt = $pdo->prepare("
        SELECT u.id, u.user_code, u.username, u.name, u.email, u.role,
               COALESCE(u.account_status, 'active') AS account_status,
               s.id AS session_row_id,
               (s.expires_at > NOW()) AS is_not_expired
        FROM igts_user_sessions s
        INNER JOIN users u ON u.id = s.user_id
        WHERE s.token_hash = :th
          AND LOWER(u.role) = 'admin'
          AND COALESCE(u.account_status, 'active') = 'active'
          AND COALESCE(u.is_deleted, 0) = 0
        LIMIT 1
    ");
    $stmt->execute([':th' => $tokenHash]);
    $admin = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$admin) {
        return null;
    }
    if (empty($admin['is_not_expired'])) {
        $pdo->prepare("DELETE FROM igts_user_sessions WHERE id = :sid")->execute([':sid' => (int)$admin['session_row_id']]);
        return null;
    }
    $pdo->prepare("UPDATE igts_user_sessions SET last_seen_at = NOW(), expires_at = :exp WHERE id = :sid")
        ->execute([':exp' => date('Y-m-d H:i:s', time() + 86400 * 14), ':sid' => (int)$admin['session_row_id']]);
    return $admin;
}

function noiseRequireAdmin(PDO $pdo, array $body = []): array {
    $admin = noiseAuthenticateAdmin($pdo, $body);
    if (!$admin) {
        noiseJson([
            'ok' => false,
            'sessionInvalid' => true,
            'message' => 'Sesi Admin tidak ditemukan atau sudah berakhir. Silakan login sebagai Admin.'
        ], 401);
    }
    return $admin;
}

function noiseCheckRateLimit(PDO $pdo, string $scope, string $identifier, int $maxAttempts, int $windowSec, int $blockSec, bool $consume): array {
    $bucketKey = hash('sha256', $scope . '|' . strtolower(trim($identifier)));
    $nowTs = time();
    $nowStr = date('Y-m-d H:i:s', $nowTs);

    $stmt = $pdo->prepare("SELECT attempts, window_started_at, blocked_until FROM igts_rate_limits WHERE bucket_key = :k LIMIT 1");
    $stmt->execute([':k' => $bucketKey]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($row && !empty($row['blocked_until'])) {
        $blockedTs = strtotime((string)$row['blocked_until']);
        if ($blockedTs !== false && $blockedTs > $nowTs) {
            return ['allowed' => false, 'retryAfter' => max(1, $blockedTs - $nowTs)];
        }
    }

    $attempts = 0;
    $winStart = $nowStr;
    if ($row) {
        $winTs = strtotime((string)$row['window_started_at']);
        $expired = ($winTs === false) || (($nowTs - $winTs) >= $windowSec);
        if (!$expired) {
            $attempts = (int)$row['attempts'];
            $winStart = (string)$row['window_started_at'];
        }
    }

    if (!$consume) {
        if ($attempts >= $maxAttempts) {
            $winTs = strtotime($winStart) ?: $nowTs;
            return ['allowed' => false, 'retryAfter' => max(1, $winTs + $windowSec - $nowTs)];
        }
        return ['allowed' => true, 'retryAfter' => 0];
    }

    $attempts++;
    $blockedUntil = ($attempts >= $maxAttempts) ? date('Y-m-d H:i:s', $nowTs + $blockSec) : null;
    $up = $pdo->prepare("
        INSERT INTO igts_rate_limits (bucket_key, attempts, window_started_at, blocked_until)
        VALUES (:k, :a, :w, :b)
        ON DUPLICATE KEY UPDATE
            attempts = VALUES(attempts),
            window_started_at = VALUES(window_started_at),
            blocked_until = VALUES(blocked_until)
    ");
    $up->execute([
        ':k' => $bucketKey,
        ':a' => $attempts,
        ':w' => $winStart,
        ':b' => $blockedUntil,
    ]);

    if ($blockedUntil !== null) {
        return ['allowed' => false, 'retryAfter' => $blockSec];
    }
    return ['allowed' => true, 'retryAfter' => 0];
}

function noiseResetRateLimit(PDO $pdo, string $scope, string $identifier): void {
    $bucketKey = hash('sha256', $scope . '|' . strtolower(trim($identifier)));
    $pdo->prepare("DELETE FROM igts_rate_limits WHERE bucket_key = :k")->execute([':k' => $bucketKey]);
}

function noiseGenerateDeviceKey(): array {
    $rawKey = 'nc_' . bin2hex(random_bytes(20));
    $hash = hash('sha256', $rawKey);
    $preview = substr($rawKey, 0, 8) . '...' . substr($rawKey, -6);
    return ['raw' => $rawKey, 'hash' => $hash, 'preview' => $preview];
}

function noiseFormatRoom(array $row, int $offlineTimeoutSec, bool $includeAdminFields): array {
    $lastSeenAt = $row['last_seen_at'] ?? null;
    $secondsAgo = null;
    $isOnline = false;
    if ($lastSeenAt) {
        $ts = strtotime((string)$lastSeenAt);
        if ($ts !== false) {
            $secondsAgo = max(0, time() - $ts);
            $isOnline = ($secondsAgo <= $offlineTimeoutSec);
        }
    }

    $hasReading = ($row['last_db_avg'] !== null);
    $effectiveStatus = $isOnline && $hasReading ? (string)$row['last_status'] : ($hasReading ? 'offline' : 'waiting');

    $data = [
        'id' => (int)$row['id'],
        'roomCode' => (string)$row['room_code'],
        'roomName' => (string)$row['room_name'],
        'locationLabel' => (string)$row['location_label'],
        'thresholdWarn' => (float)$row['threshold_warn'],
        'thresholdDanger' => (float)$row['threshold_danger'],
        'isActive' => (int)$row['is_active'] === 1,
        'isOnline' => $isOnline,
        'hasReading' => $hasReading,
        'dbAvg' => $hasReading ? (float)$row['last_db_avg'] : null,
        'dbMax' => ($row['last_db_max'] !== null) ? (float)$row['last_db_max'] : null,
        'dbMin' => ($row['last_db_min'] !== null) ? (float)$row['last_db_min'] : null,
        'status' => $effectiveStatus,
        'rssi' => ($row['last_rssi'] !== null) ? (int)$row['last_rssi'] : null,
        'lastSeenAt' => $lastSeenAt,
        'secondsAgo' => $secondsAgo,
    ];

    if ($includeAdminFields) {
        $data['deviceKeyPreview'] = (string)($row['device_key_preview'] ?? '');
        $data['calibrationOffset'] = (float)$row['calibration_offset'];
        $data['rawDbAvg'] = ($row['last_raw_db_avg'] !== null) ? (float)$row['last_raw_db_avg'] : null;
        $data['firmware'] = $row['last_firmware'] ?? null;
        $data['totalReadings'] = (int)($row['total_readings'] ?? 0);
        $data['createdAt'] = $row['created_at'] ?? null;
    }

    return $data;
}

function noiseFetchHistory(PDO $pdo, int $roomId, string $range): array {
    $rangeMap = [
        '15m' => 15,
        '1h'  => 60,
        '6h'  => 360,
        '24h' => 1440,
    ];
    $minutes = $rangeMap[$range] ?? 15;
    $since = date('Y-m-d H:i:s', time() - ($minutes * 60));

    $stmt = $pdo->prepare("
        SELECT db_avg, db_max, db_min, status, recorded_at
        FROM noise_readings
        WHERE room_id = :rid AND recorded_at >= :since
        ORDER BY recorded_at ASC
        LIMIT 2000
    ");
    $stmt->execute([':rid' => $roomId, ':since' => $since]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $count = count($rows);
    if ($count === 0) {
        return [
            'points' => [],
            'summary' => [
                'sampleCount' => 0,
                'avgDb' => null,
                'maxDb' => null,
                'minDb' => null,
                'loudCount' => 0,
            ],
        ];
    }

    $sumAvg = 0.0;
    $maxDb = -999.0;
    $minDb = 999.0;
    $loudCount = 0;
    foreach ($rows as $r) {
        $avg = (float)$r['db_avg'];
        $mx = (float)$r['db_max'];
        $mn = (float)$r['db_min'];
        $sumAvg += $avg;
        if ($mx > $maxDb) {
            $maxDb = $mx;
        }
        if ($mn < $minDb) {
            $minDb = $mn;
        }
        if ($r['status'] === 'loud') {
            $loudCount++;
        }
    }

    // Downsample to at most 120 points so chart stays responsive on long windows.
    $maxPoints = 120;
    $points = [];
    if ($count <= $maxPoints) {
        foreach ($rows as $r) {
            $points[] = [
                't' => (string)$r['recorded_at'],
                'avg' => (float)$r['db_avg'],
                'max' => (float)$r['db_max'],
                'min' => (float)$r['db_min'],
                'status' => (string)$r['status'],
            ];
        }
    } else {
        $bucketSize = (int)ceil($count / $maxPoints);
        for ($i = 0; $i < $count; $i += $bucketSize) {
            $slice = array_slice($rows, $i, $bucketSize);
            $sAvg = 0.0;
            $sMax = -999.0;
            $sMin = 999.0;
            $lastRow = $slice[count($slice) - 1];
            foreach ($slice as $item) {
                $sAvg += (float)$item['db_avg'];
                $sMax = max($sMax, (float)$item['db_max']);
                $sMin = min($sMin, (float)$item['db_min']);
            }
            $points[] = [
                't' => (string)$lastRow['recorded_at'],
                'avg' => round($sAvg / count($slice), 1),
                'max' => round($sMax, 1),
                'min' => round($sMin, 1),
                'status' => (string)$lastRow['status'],
            ];
        }
    }

    return [
        'points' => $points,
        'summary' => [
            'sampleCount' => $count,
            'avgDb' => round($sumAvg / $count, 1),
            'maxDb' => round($maxDb, 1),
            'minDb' => round($minDb, 1),
            'loudCount' => $loudCount,
        ],
    ];
}

function noisePruneOldReadings(PDO $pdo, int $retentionDays): int {
    $cutoff = date('Y-m-d H:i:s', time() - ($retentionDays * 86400));
    $stmt = $pdo->prepare("DELETE FROM noise_readings WHERE recorded_at < :cutoff");
    $stmt->execute([':cutoff' => $cutoff]);
    return $stmt->rowCount();
}

function noiseCsvSafe(string $val): string {
    if ($val !== '' && preg_match('/^[=+\-@]/', $val)) {
        return "'" . $val;
    }
    return $val;
}

function noiseValidateRoomInput(array $body, bool $isCreate): array {
    $roomCode = strtoupper(trim((string)($body['roomCode'] ?? '')));
    $roomName = trim((string)($body['roomName'] ?? ''));
    $locationLabel = trim((string)($body['locationLabel'] ?? ''));
    $thresholdWarn = isset($body['thresholdWarn']) ? (float)$body['thresholdWarn'] : 50.0;
    $thresholdDanger = isset($body['thresholdDanger']) ? (float)$body['thresholdDanger'] : 65.0;
    $calibrationOffset = isset($body['calibrationOffset']) ? (float)$body['calibrationOffset'] : 0.0;
    $isActive = isset($body['isActive']) ? ((bool)$body['isActive'] ? 1 : 0) : 1;

    if ($roomCode === '' || !preg_match('/^[A-Z0-9][A-Z0-9._-]{1,35}$/', $roomCode)) {
        noiseJson(['ok' => false, 'message' => 'Kode ruang harus 2-36 karakter (huruf, angka, strip, titik, atau garis bawah).'], 400);
    }
    if ($roomName === '' || mb_strlen($roomName) < 2 || mb_strlen($roomName) > 120) {
        noiseJson(['ok' => false, 'message' => 'Nama ruang kelas wajib diisi (2-120 karakter).'], 400);
    }
    if (mb_strlen($locationLabel) > 150) {
        noiseJson(['ok' => false, 'message' => 'Keterangan lokasi maksimal 150 karakter.'], 400);
    }
    if ($thresholdWarn < 20.0 || $thresholdWarn > 110.0 || $thresholdDanger < 25.0 || $thresholdDanger > 125.0) {
        noiseJson(['ok' => false, 'message' => 'Ambang batas dB harus berada pada rentang yang wajar (20-125 dB).'], 400);
    }
    if ($thresholdDanger <= $thresholdWarn + 2.0) {
        noiseJson(['ok' => false, 'message' => 'Batas Bising (Merah) harus lebih tinggi minimal 3 dB dari Batas Ramai (Kuning).'], 400);
    }
    if ($calibrationOffset < -40.0 || $calibrationOffset > 40.0) {
        noiseJson(['ok' => false, 'message' => 'Offset kalibrasi harus di antara -40.0 dB sampai +40.0 dB.'], 400);
    }

    return [
        'room_code' => $roomCode,
        'room_name' => $roomName,
        'location_label' => $locationLabel,
        'threshold_warn' => round($thresholdWarn, 1),
        'threshold_danger' => round($thresholdDanger, 1),
        'calibration_offset' => round($calibrationOffset, 1),
        'is_active' => $isActive,
    ];
}

try {
    $pdo = getIgtsDbConnection();
    noiseEnsureSchema($pdo);
} catch (Throwable $e) {
    noiseJson(['ok' => false, 'message' => 'Koneksi database server tidak tersedia saat ini.'], 503);
}

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$action = trim((string)($_GET['action'] ?? 'public_status'));

if ($method === 'POST' && $action !== 'ingest' && hasIgtsUntrustedOriginOrReferer()) {
    noiseJson(['ok' => false, 'message' => 'Permintaan ditolak: origin tidak diizinkan.'], 403);
}

// 1. IoT telemetry ingest from ESP32-S3 + INMP441
if ($action === 'ingest') {
    if ($method !== 'POST') {
        noiseJson(['ok' => false, 'message' => 'Metode harus POST.'], 405);
    }

    $body = noiseReadBody();
    $deviceKey = trim((string)($_SERVER['HTTP_X_DEVICE_KEY'] ?? ''));
    if ($deviceKey === '') {
        $auth = trim((string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
        if (stripos($auth, 'Bearer ') === 0) {
            $deviceKey = trim(substr($auth, 7));
        }
    }
    if ($deviceKey === '') {
        $deviceKey = trim((string)($body['device_key'] ?? ''));
    }

    if ($deviceKey === '' || strlen($deviceKey) < 16 || strlen($deviceKey) > 128) {
        noiseJson(['ok' => false, 'message' => 'Header X-Device-Key wajib disertakan.'], 401);
    }

    $keyHash = hash('sha256', $deviceKey);
    $stmt = $pdo->prepare("SELECT * FROM noise_rooms WHERE device_key_hash = :kh LIMIT 1");
    $stmt->execute([':kh' => $keyHash]);
    $room = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$room || !hash_equals((string)$room['device_key_hash'], $keyHash)) {
        $rlFail = noiseCheckRateLimit($pdo, 'noise_bad_key', noiseClientIp(), 30, 300, 300, true);
        if (!$rlFail['allowed']) {
            noiseJson(['ok' => false, 'message' => 'Terlalu banyak Device Key tidak valid.'], 429);
        }
        noiseJson(['ok' => false, 'message' => 'Device API Key tidak valid.'], 401);
    }

    // Cap writes to 60 requests per minute per room to protect storage and DB CPU.
    $rlDevice = noiseCheckRateLimit($pdo, 'noise_ingest_room', (string)$room['id'], 60, 60, 15, true);
    if (!$rlDevice['allowed']) {
        noiseJson(['ok' => false, 'message' => 'Interval pengiriman terlalu cepat. Gunakan jeda minimal 2 detik.'], 429);
    }

    $rawAvgInput = $body['db_avg'] ?? $body['raw_db_avg'] ?? null;
    if ($rawAvgInput === null || !is_numeric($rawAvgInput)) {
        noiseJson(['ok' => false, 'message' => 'Field numerik db_avg wajib dikirim.'], 400);
    }

    $rawAvg = (float)$rawAvgInput;
    $rawMax = isset($body['db_max']) && is_numeric($body['db_max']) ? (float)$body['db_max'] : $rawAvg;
    $rawMin = isset($body['db_min']) && is_numeric($body['db_min']) ? (float)$body['db_min'] : $rawAvg;

    if ($rawAvg < 0.0 || $rawAvg > 140.0 || $rawMax < 0.0 || $rawMax > 140.0 || $rawMin < 0.0 || $rawMin > 140.0) {
        noiseJson(['ok' => false, 'message' => 'Nilai dB berada di luar rentang sensor (0-140 dB).'], 400);
    }

    $rawMax = max($rawMax, $rawAvg);
    $rawMin = min($rawMin, $rawAvg);
    $offset = (float)$room['calibration_offset'];

    $calAvg = noiseClampDb($rawAvg + $offset);
    $calMax = noiseClampDb($rawMax + $offset);
    $calMin = noiseClampDb($rawMin + $offset);

    $status = noiseClassifyDb($calAvg, (float)$room['threshold_warn'], (float)$room['threshold_danger']);
    $rssi = (isset($body['rssi']) && is_numeric($body['rssi'])) ? max(-120, min(0, (int)$body['rssi'])) : null;
    $firmware = isset($body['firmware']) ? mb_substr(trim((string)$body['firmware']), 0, 40) : null;
    $nowStr = date('Y-m-d H:i:s');

    $pdo->prepare("
        INSERT INTO noise_readings (room_id, raw_db_avg, db_avg, db_max, db_min, status, rssi, recorded_at)
        VALUES (:rid, :raw_avg, :avg, :mx, :mn, :st, :rssi, :ts)
    ")->execute([
        ':rid' => (int)$room['id'],
        ':raw_avg' => round($rawAvg, 1),
        ':avg' => $calAvg,
        ':mx' => $calMax,
        ':mn' => $calMin,
        ':st' => $status,
        ':rssi' => $rssi,
        ':ts' => $nowStr,
    ]);

    $pdo->prepare("
        UPDATE noise_rooms
        SET last_raw_db_avg = :raw_avg,
            last_db_avg = :avg,
            last_db_max = :mx,
            last_db_min = :mn,
            last_status = :st,
            last_rssi = :rssi,
            last_firmware = COALESCE(:fw, last_firmware),
            last_seen_at = :ts
        WHERE id = :rid
    ")->execute([
        ':raw_avg' => round($rawAvg, 1),
        ':avg' => $calAvg,
        ':mx' => $calMax,
        ':mn' => $calMin,
        ':st' => $status,
        ':rssi' => $rssi,
        ':fw' => ($firmware !== '' ? $firmware : null),
        ':ts' => $nowStr,
        ':rid' => (int)$room['id'],
    ]);

    // Periodic pruning keeps disk usage low on the Ubuntu laptop server.
    if (random_int(1, 30) === 1) {
        try {
            $settings = noiseGetSettings($pdo);
            noisePruneOldReadings($pdo, $settings['retentionDays']);
        } catch (Throwable $ePrune) {
        }
    }

    noiseJson([
        'ok' => true,
        'roomCode' => (string)$room['room_code'],
        'rawDbAvg' => round($rawAvg, 1),
        'calibrationOffset' => $offset,
        'dbAvg' => $calAvg,
        'dbMax' => $calMax,
        'dbMin' => $calMin,
        'status' => $status,
        'thresholdWarn' => (float)$room['threshold_warn'],
        'thresholdDanger' => (float)$room['threshold_danger'],
        'recordedAt' => $nowStr,
    ]);
}

// 2. Public (unlisted) monitoring readout for Classroom tab
if ($action === 'public_status') {
    $settings = noiseGetSettings($pdo);
    $adminUser = noiseAuthenticateAdmin($pdo);

    if ($settings['accessMode'] === 'admin_only' && !$adminUser) {
        noiseJson([
            'ok' => true,
            'accessLocked' => true,
            'accessMode' => $settings['accessMode'],
            'refreshIntervalSec' => $settings['refreshIntervalSec'],
            'offlineTimeoutSec' => $settings['offlineTimeoutSec'],
            'serverTime' => date('Y-m-d H:i:s'),
            'serverEpochMs' => (int)round(microtime(true) * 1000),
            'rooms' => [],
            'selectedRoomId' => null,
            'history' => [],
            'summary' => null,
        ]);
    }

    $rows = $pdo->query("
        SELECT * FROM noise_rooms
        WHERE is_active = 1
        ORDER BY id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $rooms = [];
    foreach ($rows as $row) {
        $rooms[] = noiseFormatRoom($row, $settings['offlineTimeoutSec'], false);
    }

    $reqRoomId = isset($_GET['room_id']) && is_numeric($_GET['room_id']) ? (int)$_GET['room_id'] : 0;
    $range = trim((string)($_GET['range'] ?? '15m'));
    if (!in_array($range, ['15m', '1h', '6h', '24h'], true)) {
        $range = '15m';
    }

    $selectedRoomId = null;
    foreach ($rooms as $r) {
        if ($r['id'] === $reqRoomId) {
            $selectedRoomId = $r['id'];
            break;
        }
    }
    if ($selectedRoomId === null && count($rooms) > 0) {
        $selectedRoomId = $rooms[0]['id'];
    }

    $historyData = ['points' => [], 'summary' => null];
    if ($selectedRoomId !== null) {
        $historyData = noiseFetchHistory($pdo, $selectedRoomId, $range);
    }

    noiseJson([
        'ok' => true,
        'accessLocked' => false,
        'accessMode' => $settings['accessMode'],
        'refreshIntervalSec' => $settings['refreshIntervalSec'],
        'offlineTimeoutSec' => $settings['offlineTimeoutSec'],
        'serverTime' => date('Y-m-d H:i:s'),
        'serverEpochMs' => (int)round(microtime(true) * 1000),
        'isAdminLoggedIn' => $adminUser !== null,
        'rooms' => $rooms,
        'selectedRoomId' => $selectedRoomId,
        'range' => $range,
        'history' => $historyData['points'],
        'summary' => $historyData['summary'],
    ]);
}

// 3. Admin-only login using existing IGTS users table
if ($action === 'admin_login') {
    if ($method !== 'POST') {
        noiseJson(['ok' => false, 'message' => 'Metode harus POST.'], 405);
    }

    $body = noiseReadBody();
    $identifier = trim((string)($body['identifier'] ?? ''));
    $password = trim((string)($body['password'] ?? ''));

    if ($identifier === '' || $password === '') {
        noiseJson(['ok' => false, 'message' => 'Username/Email dan Password wajib diisi.'], 400);
    }

    $ip = noiseClientIp();
    $rlIp = noiseCheckRateLimit($pdo, 'noise_admin_login_ip', $ip, 15, 900, 900, false);
    if (!$rlIp['allowed']) {
        noiseJson(['ok' => false, 'message' => 'Terlalu banyak percobaan login gagal. Coba beberapa menit lagi.'], 429);
    }
    $rlId = noiseCheckRateLimit($pdo, 'noise_admin_login_id', $identifier, 8, 900, 900, false);
    if (!$rlId['allowed']) {
        noiseJson(['ok' => false, 'message' => 'Akun ini sementara dikunci karena percobaan gagal berulang.'], 429);
    }

    $stmt = $pdo->prepare("SELECT * FROM users WHERE LOWER(username) = LOWER(:id1) OR LOWER(email) = LOWER(:id2) LIMIT 1");
    $stmt->execute([':id1' => $identifier, ':id2' => $identifier]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    $validPassword = false;
    if ($user) {
        $stored = (string)($user['password'] ?? '');
        if (preg_match('/^\$(2[ayb]|argon2)/', $stored)) {
            $validPassword = password_verify($password, $stored);
        } elseif ($stored !== '' && hash_equals($stored, $password)) {
            $validPassword = true;
            try {
                $pdo->prepare("UPDATE users SET password = :h WHERE id = :uid")
                    ->execute([':h' => password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]), ':uid' => (int)$user['id']]);
            } catch (Throwable $eUp) {
            }
        }
    } else {
        password_verify($password, '$2y$12$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ01234');
    }

    if (!$user || !$validPassword) {
        noiseCheckRateLimit($pdo, 'noise_admin_login_ip', $ip, 15, 900, 900, true);
        noiseCheckRateLimit($pdo, 'noise_admin_login_id', $identifier, 8, 900, 900, true);
        noiseJson(['ok' => false, 'message' => 'Username/Email atau Password tidak sesuai.'], 401);
    }

    $role = strtolower(trim((string)($user['role'] ?? '')));
    $status = strtolower(trim((string)($user['account_status'] ?? 'active')));
    $isDeleted = (int)($user['is_deleted'] ?? 0) === 1 || $status === 'deleted';

    if ($isDeleted || $status !== 'active') {
        noiseJson(['ok' => false, 'message' => 'Akun tidak aktif dan tidak dapat digunakan.'], 403);
    }
    if ($role !== 'admin') {
        noiseJson(['ok' => false, 'message' => 'Akses ditolak: hanya akun Admin yang diizinkan masuk ke Admin Setting.'], 403);
    }

    noiseResetRateLimit($pdo, 'noise_admin_login_id', $identifier);

    $newToken = bin2hex(random_bytes(24));
    $tokenHash = hash('sha256', $newToken);
    $expiresAt = date('Y-m-d H:i:s', time() + 86400 * 14);
    $uid = (int)$user['id'];

    $pdo->prepare("DELETE FROM igts_user_sessions WHERE user_id = :uid AND expires_at <= NOW()")->execute([':uid' => $uid]);
    $pdo->prepare("
        INSERT INTO igts_user_sessions (user_id, token_hash, role, device_info, ip_address, created_at, last_seen_at, expires_at)
        VALUES (:uid, :th, 'admin', :dev, :ip, NOW(), NOW(), :exp)
    ")->execute([
        ':uid' => $uid,
        ':th' => $tokenHash,
        ':dev' => 'NoiseClassroom: ' . noiseDeviceSummary(),
        ':ip' => $ip,
        ':exp' => $expiresAt,
    ]);

    noiseJson([
        'ok' => true,
        'sessionToken' => $newToken,
        'admin' => [
            'name' => (string)$user['name'],
            'username' => (string)$user['username'],
            'email' => (string)$user['email'],
            'role' => 'admin',
        ],
    ]);
}

// 4. Admin logout (only removes current session token)
if ($action === 'admin_logout') {
    if ($method !== 'POST') {
        noiseJson(['ok' => false, 'message' => 'Metode harus POST.'], 405);
    }
    $body = noiseReadBody();
    $token = noiseGetSessionToken($body);
    if ($token !== '') {
        $pdo->prepare("DELETE FROM igts_user_sessions WHERE token_hash = :th")->execute([':th' => hash('sha256', $token)]);
    }
    noiseJson(['ok' => true, 'message' => 'Sesi Admin berhasil diakhiri.']);
}

// 5. Admin state (all rooms including hidden, calibration raw values, global settings)
if ($action === 'admin_state') {
    $admin = noiseRequireAdmin($pdo);
    $settings = noiseGetSettings($pdo);

    $rows = $pdo->query("
        SELECT r.*,
               (SELECT COUNT(*) FROM noise_readings nr WHERE nr.room_id = r.id) AS total_readings
        FROM noise_rooms r
        ORDER BY r.id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $rooms = [];
    $totalAllReadings = 0;
    foreach ($rows as $row) {
        $formatted = noiseFormatRoom($row, $settings['offlineTimeoutSec'], true);
        $totalAllReadings += $formatted['totalReadings'];
        $rooms[] = $formatted;
    }

    $scheme = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') ? 'https' : 'http';
    $host = trim((string)($_SERVER['HTTP_HOST'] ?? 'your-domain.example'));
    $ingestEndpoint = $scheme . '://' . $host . '/api/noise_api.php?action=ingest';

    noiseJson([
        'ok' => true,
        'admin' => [
            'name' => (string)$admin['name'],
            'username' => (string)$admin['username'],
            'email' => (string)$admin['email'],
            'role' => 'admin',
        ],
        'settings' => $settings,
        'rooms' => $rooms,
        'stats' => [
            'roomCount' => count($rooms),
            'activeRoomCount' => count(array_filter($rooms, static fn(array $r): bool => $r['isActive'])),
            'onlineRoomCount' => count(array_filter($rooms, static fn(array $r): bool => $r['isOnline'])),
            'totalReadings' => $totalAllReadings,
        ],
        'ingestEndpoint' => $ingestEndpoint,
        'serverTime' => date('Y-m-d H:i:s'),
        'serverEpochMs' => (int)round(microtime(true) * 1000),
    ]);
}

// 6. Admin create room
if ($action === 'room_create') {
    if ($method !== 'POST') {
        noiseJson(['ok' => false, 'message' => 'Metode harus POST.'], 405);
    }
    $body = noiseReadBody();
    noiseRequireAdmin($pdo, $body);
    $data = noiseValidateRoomInput($body, true);

    $stmtDup = $pdo->prepare("SELECT id FROM noise_rooms WHERE room_code = :c LIMIT 1");
    $stmtDup->execute([':c' => $data['room_code']]);
    if ($stmtDup->fetch()) {
        noiseJson(['ok' => false, 'message' => 'Kode ruang tersebut sudah digunakan. Pilih kode lain.'], 409);
    }

    $keyInfo = noiseGenerateDeviceKey();
    $stmtIns = $pdo->prepare("
        INSERT INTO noise_rooms (
            room_code, room_name, location_label,
            device_key_hash, device_key_preview,
            threshold_warn, threshold_danger, calibration_offset, is_active
        ) VALUES (
            :code, :name, :loc,
            :kh, :kp,
            :tw, :td, :cal, :act
        )
    ");
    $stmtIns->execute([
        ':code' => $data['room_code'],
        ':name' => $data['room_name'],
        ':loc' => $data['location_label'],
        ':kh' => $keyInfo['hash'],
        ':kp' => $keyInfo['preview'],
        ':tw' => $data['threshold_warn'],
        ':td' => $data['threshold_danger'],
        ':cal' => $data['calibration_offset'],
        ':act' => $data['is_active'],
    ]);

    $newId = (int)$pdo->lastInsertId();
    noiseJson([
        'ok' => true,
        'message' => 'Ruang kelas berhasil ditambahkan. Simpan Device API Key berikut untuk ESP32-S3.',
        'roomId' => $newId,
        'deviceKey' => $keyInfo['raw'],
        'deviceKeyPreview' => $keyInfo['preview'],
    ], 201);
}

// 7. Admin update room (including live threshold and calibration recalculation)
if ($action === 'room_update') {
    if ($method !== 'POST') {
        noiseJson(['ok' => false, 'message' => 'Metode harus POST.'], 405);
    }
    $body = noiseReadBody();
    noiseRequireAdmin($pdo, $body);

    $roomId = isset($body['id']) && is_numeric($body['id']) ? (int)$body['id'] : 0;
    if ($roomId <= 0) {
        noiseJson(['ok' => false, 'message' => 'ID ruang tidak valid.'], 400);
    }

    $stmtOld = $pdo->prepare("SELECT * FROM noise_rooms WHERE id = :id LIMIT 1");
    $stmtOld->execute([':id' => $roomId]);
    $existing = $stmtOld->fetch(PDO::FETCH_ASSOC);
    if (!$existing) {
        noiseJson(['ok' => false, 'message' => 'Ruang kelas tidak ditemukan.'], 404);
    }

    $data = noiseValidateRoomInput($body, false);

    $stmtDup = $pdo->prepare("SELECT id FROM noise_rooms WHERE room_code = :c AND id <> :id LIMIT 1");
    $stmtDup->execute([':c' => $data['room_code'], ':id' => $roomId]);
    if ($stmtDup->fetch()) {
        noiseJson(['ok' => false, 'message' => 'Kode ruang tersebut sudah dipakai ruangan lain.'], 409);
    }

    $newLastDbAvg = $existing['last_db_avg'];
    $newLastDbMax = $existing['last_db_max'];
    $newLastDbMin = $existing['last_db_min'];
    $newLastStatus = $existing['last_status'];
    $deltaOffset = $data['calibration_offset'] - (float)$existing['calibration_offset'];
    if ($existing['last_raw_db_avg'] !== null) {
        $newLastDbAvg = noiseClampDb((float)$existing['last_raw_db_avg'] + $data['calibration_offset']);
        if ($existing['last_db_max'] !== null) {
            $newLastDbMax = noiseClampDb((float)$existing['last_db_max'] + $deltaOffset);
        }
        if ($existing['last_db_min'] !== null) {
            $newLastDbMin = noiseClampDb((float)$existing['last_db_min'] + $deltaOffset);
        }
        $newLastStatus = noiseClassifyDb($newLastDbAvg, $data['threshold_warn'], $data['threshold_danger']);
    }

    $pdo->prepare("
        UPDATE noise_rooms
        SET room_code = :code,
            room_name = :name,
            location_label = :loc,
            threshold_warn = :tw,
            threshold_danger = :td,
            calibration_offset = :cal,
            is_active = :act,
            last_db_avg = :lavg,
            last_db_max = :lmax,
            last_db_min = :lmin,
            last_status = :lst
        WHERE id = :id
    ")->execute([
        ':code' => $data['room_code'],
        ':name' => $data['room_name'],
        ':loc' => $data['location_label'],
        ':tw' => $data['threshold_warn'],
        ':td' => $data['threshold_danger'],
        ':cal' => $data['calibration_offset'],
        ':act' => $data['is_active'],
        ':lavg' => $newLastDbAvg,
        ':lmax' => $newLastDbMax,
        ':lmin' => $newLastDbMin,
        ':lst' => $newLastStatus,
        ':id' => $roomId,
    ]);

    noiseJson([
        'ok' => true,
        'message' => 'Pengaturan ruang kelas berhasil diperbarui.',
    ]);
}

// 8. Admin regenerate Device API Key
if ($action === 'room_regenerate_key') {
    if ($method !== 'POST') {
        noiseJson(['ok' => false, 'message' => 'Metode harus POST.'], 405);
    }
    $body = noiseReadBody();
    noiseRequireAdmin($pdo, $body);

    $roomId = isset($body['id']) && is_numeric($body['id']) ? (int)$body['id'] : 0;
    if ($roomId <= 0) {
        noiseJson(['ok' => false, 'message' => 'ID ruang tidak valid.'], 400);
    }

    $keyInfo = noiseGenerateDeviceKey();
    $stmt = $pdo->prepare("UPDATE noise_rooms SET device_key_hash = :kh, device_key_preview = :kp WHERE id = :id");
    $stmt->execute([':kh' => $keyInfo['hash'], ':kp' => $keyInfo['preview'], ':id' => $roomId]);

    if ($stmt->rowCount() === 0) {
        noiseJson(['ok' => false, 'message' => 'Ruang kelas tidak ditemukan.'], 404);
    }

    noiseJson([
        'ok' => true,
        'message' => 'Device API Key baru berhasil dibuat. Perbarui token pada firmware ESP32-S3.',
        'deviceKey' => $keyInfo['raw'],
        'deviceKeyPreview' => $keyInfo['preview'],
    ]);
}

// 9. Admin delete room
if ($action === 'room_delete') {
    if ($method !== 'POST') {
        noiseJson(['ok' => false, 'message' => 'Metode harus POST.'], 405);
    }
    $body = noiseReadBody();
    noiseRequireAdmin($pdo, $body);

    $roomId = isset($body['id']) && is_numeric($body['id']) ? (int)$body['id'] : 0;
    if ($roomId <= 0) {
        noiseJson(['ok' => false, 'message' => 'ID ruang tidak valid.'], 400);
    }

    $stmt = $pdo->prepare("DELETE FROM noise_rooms WHERE id = :id");
    $stmt->execute([':id' => $roomId]);
    if ($stmt->rowCount() === 0) {
        noiseJson(['ok' => false, 'message' => 'Ruang kelas tidak ditemukan.'], 404);
    }

    noiseJson(['ok' => true, 'message' => 'Ruang kelas dan seluruh riwayatnya berhasil dihapus.']);
}

// 10. Admin clear logs (single room or all rooms)
if ($action === 'room_clear_logs') {
    if ($method !== 'POST') {
        noiseJson(['ok' => false, 'message' => 'Metode harus POST.'], 405);
    }
    $body = noiseReadBody();
    noiseRequireAdmin($pdo, $body);

    $roomId = isset($body['roomId']) && is_numeric($body['roomId']) ? (int)$body['roomId'] : 0;
    if ($roomId > 0) {
        $stmt = $pdo->prepare("DELETE FROM noise_readings WHERE room_id = :rid");
        $stmt->execute([':rid' => $roomId]);
        $deleted = $stmt->rowCount();
        $pdo->prepare("
            UPDATE noise_rooms
            SET last_raw_db_avg = NULL, last_db_avg = NULL, last_db_max = NULL,
                last_db_min = NULL, last_status = 'offline', last_seen_at = NULL
            WHERE id = :rid
        ")->execute([':rid' => $roomId]);
        noiseJson(['ok' => true, 'deleted' => $deleted, 'message' => "Berhasil menghapus {$deleted} log pengukuran pada ruangan terpilih."]);
    }

    $deleted = (int)$pdo->exec("DELETE FROM noise_readings");
    $pdo->exec("
        UPDATE noise_rooms
        SET last_raw_db_avg = NULL, last_db_avg = NULL, last_db_max = NULL,
            last_db_min = NULL, last_status = 'offline', last_seen_at = NULL
    ");
    noiseJson(['ok' => true, 'deleted' => $deleted, 'message' => "Berhasil mereset seluruh {$deleted} log pengukuran."]);
}

// 11. Admin save global settings
if ($action === 'settings_save') {
    if ($method !== 'POST') {
        noiseJson(['ok' => false, 'message' => 'Metode harus POST.'], 405);
    }
    $body = noiseReadBody();
    noiseRequireAdmin($pdo, $body);

    $accessMode = (string)($body['accessMode'] ?? 'unlisted');
    if (!in_array($accessMode, ['unlisted', 'admin_only'], true)) {
        noiseJson(['ok' => false, 'message' => 'Mode akses tidak valid.'], 400);
    }
    $offlineTimeout = max(5, min(300, (int)($body['offlineTimeoutSec'] ?? 15)));
    $refreshInterval = (int)($body['refreshIntervalSec'] ?? 3);
    if (!in_array($refreshInterval, [2, 3, 5, 10], true)) {
        $refreshInterval = 3;
    }
    $retentionDays = max(1, min(90, (int)($body['retentionDays'] ?? 14)));

    $pairs = [
        'access_mode' => $accessMode,
        'offline_timeout_sec' => (string)$offlineTimeout,
        'refresh_interval_sec' => (string)$refreshInterval,
        'retention_days' => (string)$retentionDays,
    ];
    $stmtUp = $pdo->prepare("
        INSERT INTO noise_settings (setting_key, setting_value)
        VALUES (:k, :v)
        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
    ");
    foreach ($pairs as $k => $v) {
        $stmtUp->execute([':k' => $k, ':v' => $v]);
    }

    $pruned = noisePruneOldReadings($pdo, $retentionDays);
    noiseJson([
        'ok' => true,
        'pruned' => $pruned,
        'settings' => noiseGetSettings($pdo),
        'message' => 'Pengaturan sistem berhasil disimpan.',
    ]);
}

// 12. Admin export CSV (token sent via header, downloaded via Blob in JS)
if ($action === 'export_csv') {
    noiseRequireAdmin($pdo);

    $roomId = isset($_GET['room_id']) && is_numeric($_GET['room_id']) ? (int)$_GET['room_id'] : 0;
    $days = isset($_GET['days']) && is_numeric($_GET['days']) ? max(1, min(90, (int)$_GET['days'])) : 7;
    $since = date('Y-m-d H:i:s', time() - ($days * 86400));

    $sql = "
        SELECT nr.recorded_at, r.room_code, r.room_name,
               nr.raw_db_avg, nr.db_avg, nr.db_max, nr.db_min, nr.status, nr.rssi
        FROM noise_readings nr
        INNER JOIN noise_rooms r ON r.id = nr.room_id
        WHERE nr.recorded_at >= :since
    ";
    $params = [':since' => $since];
    if ($roomId > 0) {
        $sql .= " AND nr.room_id = :rid";
        $params[':rid'] = $roomId;
    }
    $sql .= " ORDER BY nr.recorded_at DESC LIMIT 20000";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $filename = 'noise-classroom-export-' . date('Ymd-His') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, [
        'Waktu (WIB)', 'Kode Ruang', 'Nama Ruang',
        'Raw dB Avg', 'Calibrated dB Avg', 'dB Max', 'dB Min', 'Status', 'RSSI (dBm)'
    ]);
    foreach ($rows as $r) {
        fputcsv($out, [
            (string)$r['recorded_at'],
            noiseCsvSafe((string)$r['room_code']),
            noiseCsvSafe((string)$r['room_name']),
            (string)$r['raw_db_avg'],
            (string)$r['db_avg'],
            (string)$r['db_max'],
            (string)$r['db_min'],
            (string)$r['status'],
            $r['rssi'] !== null ? (string)$r['rssi'] : '',
        ]);
    }
    fclose($out);
    exit;
}

noiseJson(['ok' => false, 'message' => 'Aksi API tidak dikenali.'], 404);
