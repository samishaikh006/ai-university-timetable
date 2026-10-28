<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../config/database.php';

function sendJson(int $status, array $data): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    exit;
}

function tableExists(mysqli $conn, string $table): bool
{
    $safe = mysqli_real_escape_string($conn, $table);
    $result = mysqli_query(
        $conn,
        "SHOW TABLES LIKE '$safe'"
    );

    return $result
        && mysqli_num_rows($result) > 0;
}

function bearerToken(): string
{
    $header =
        (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');

    if (
        $header === ''
        && function_exists('getallheaders')
    ) {
        foreach (getallheaders() as $key => $value) {
            if (
                strcasecmp(
                    (string)$key,
                    'Authorization'
                ) === 0
            ) {
                $header = (string)$value;
                break;
            }
        }
    }

    return preg_match(
        '/^Bearer\s+(.+)$/i',
        trim($header),
        $m
    )
        ? trim($m[1])
        : '';
}

function authenticate(mysqli $conn): array
{
    $token = bearerToken();

    if ($token === '') {
        sendJson(401, [
            'success' => false,
            'message' =>
                'Missing mobile authentication token.'
        ]);
    }

    if (!tableExists($conn, 'mobile_sessions')) {
        sendJson(500, [
            'success' => false,
            'message' =>
                'mobile_sessions table is missing.'
        ]);
    }

    $tokenHash = hash(
        'sha256',
        $token
    );

    $stmt = mysqli_prepare(
        $conn,
        "
        SELECT
            ms.id,
            u.user_id,
            u.role,
            u.faculty_id,
            u.status,
            ms.expires_at
        FROM mobile_sessions ms
        INNER JOIN users u
            ON u.user_id = ms.user_id
        WHERE ms.token_hash = ?
        LIMIT 1
        "
    );

    if (!$stmt) {
        sendJson(500, [
            'success' => false,
            'message' =>
                'Unable to validate mobile session.'
        ]);
    }

    mysqli_stmt_bind_param(
        $stmt,
        's',
        $tokenHash
    );

    mysqli_stmt_execute($stmt);

    mysqli_stmt_bind_result(
        $stmt,
        $sessionId,
        $userId,
        $role,
        $facultyId,
        $accountStatus,
        $expiresAt
    );

    $found =
        mysqli_stmt_fetch($stmt);

    mysqli_stmt_close($stmt);

    if (!$found) {
        sendJson(401, [
            'success' => false,
            'message' =>
                'Invalid or expired mobile login session.'
        ]);
    }

    $now = new DateTimeImmutable(
        'now',
        new DateTimeZone('Asia/Kolkata')
    );

    $expiry = new DateTimeImmutable(
        (string)$expiresAt,
        new DateTimeZone('Asia/Kolkata')
    );

    if (
        $expiry <= $now
        ||
        strtolower(
            trim(
                (string)$accountStatus
            )
        ) !== 'active'
    ) {
        sendJson(401, [
            'success' => false,
            'message' =>
                'Mobile session expired or account is inactive.'
        ]);
    }

    $touch = mysqli_prepare(
        $conn,
        "
        UPDATE mobile_sessions
        SET last_used_at = NOW()
        WHERE id = ?
        "
    );

    if ($touch) {
        mysqli_stmt_bind_param(
            $touch,
            'i',
            $sessionId
        );
        mysqli_stmt_execute($touch);
        mysqli_stmt_close($touch);
    }

    return [
        'user_id' =>
            (int)$userId,
        'role' =>
            strtolower(
                trim(
                    (string)$role
                )
            ),
        'faculty_id' =>
            $facultyId !== null
                ? (int)$facultyId
                : 0
    ];
}

function ensureTable(mysqli $conn): void
{
    $sql = "
        CREATE TABLE IF NOT EXISTS mobile_fcm_tokens (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id INT NOT NULL,
            role VARCHAR(30) NOT NULL,
            faculty_id INT NULL,
            platform VARCHAR(20) NOT NULL DEFAULT 'android',
            fcm_token TEXT NOT NULL,
            token_hash CHAR(64) NOT NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_token_hash (token_hash),
            KEY idx_user_active (user_id, is_active),
            KEY idx_faculty_active (faculty_id, is_active)
        ) ENGINE=InnoDB
          DEFAULT CHARSET=utf8mb4
          COLLATE=utf8mb4_unicode_ci
    ";

    if (!mysqli_query($conn, $sql)) {
        sendJson(500, [
            'success' => false,
            'message' =>
                'Unable to create mobile_fcm_tokens table.',
            'error' =>
                mysqli_error($conn)
        ]);
    }
}

$auth = authenticate($conn);
ensureTable($conn);

$method =
    strtoupper(
        (string)(
            $_SERVER['REQUEST_METHOD'] ?? ''
        )
    );

$body = [];

if ($method === 'POST') {
    $raw =
        file_get_contents('php://input');

    $decoded =
        json_decode(
            $raw ?: '',
            true
        );

    $body =
        is_array($decoded)
            ? $decoded
            : $_POST;
}

$action =
    strtolower(
        trim(
            (string)(
                $body['action'] ??
                $_GET['action'] ??
                ''
            )
        )
    );

if ($action === 'register') {
    $fcmToken =
        trim(
            (string)(
                $body['fcm_token'] ??
                ''
            )
        );

    $platform =
        strtolower(
            trim(
                (string)(
                    $body['platform'] ??
                    'android'
                )
            )
        );

    if ($fcmToken === '') {
        sendJson(400, [
            'success' => false,
            'message' =>
                'FCM token is required.'
        ]);
    }

    if ($platform !== 'android') {
        sendJson(400, [
            'success' => false,
            'message' =>
                'This endpoint is currently configured for Android FCM.'
        ]);
    }

    $tokenHash =
        hash(
            'sha256',
            $fcmToken
        );

    $stmt = mysqli_prepare(
        $conn,
        "
        INSERT INTO mobile_fcm_tokens
        (
            user_id,
            role,
            faculty_id,
            platform,
            fcm_token,
            token_hash,
            is_active,
            last_seen_at,
            created_at
        )
        VALUES (?, ?, ?, ?, ?, ?, 1, NOW(), NOW())
        ON DUPLICATE KEY UPDATE
            user_id = VALUES(user_id),
            role = VALUES(role),
            faculty_id = VALUES(faculty_id),
            platform = VALUES(platform),
            fcm_token = VALUES(fcm_token),
            is_active = 1,
            last_seen_at = NOW()
        "
    );

    if (!$stmt) {
        sendJson(500, [
            'success' => false,
            'message' =>
                'Unable to prepare FCM token registration.'
        ]);
    }

    $facultyId =
        (int)$auth['faculty_id'];

    mysqli_stmt_bind_param(
        $stmt,
        'isisss',
        $auth['user_id'],
        $auth['role'],
        $facultyId,
        $platform,
        $fcmToken,
        $tokenHash
    );

    if (!mysqli_stmt_execute($stmt)) {
        $error =
            mysqli_stmt_error($stmt);

        mysqli_stmt_close($stmt);

        sendJson(500, [
            'success' => false,
            'message' =>
                'Unable to save FCM token.',
            'error' => $error
        ]);
    }

    mysqli_stmt_close($stmt);

    sendJson(200, [
        'success' => true,
        'message' =>
            'FCM token registered successfully.',
        'role' =>
            $auth['role'],
        'user_id' =>
            $auth['user_id']
    ]);
}

if ($action === 'deactivate') {
    $fcmToken =
        trim(
            (string)(
                $body['fcm_token'] ??
                ''
            )
        );

    if ($fcmToken === '') {
        sendJson(400, [
            'success' => false,
            'message' =>
                'FCM token is required.'
        ]);
    }

    $tokenHash =
        hash(
            'sha256',
            $fcmToken
        );

    $stmt = mysqli_prepare(
        $conn,
        "
        UPDATE mobile_fcm_tokens
        SET is_active = 0,
            updated_at = NOW()
        WHERE token_hash = ?
          AND user_id = ?
        "
    );

    if (!$stmt) {
        sendJson(500, [
            'success' => false,
            'message' =>
                'Unable to prepare FCM deactivation.'
        ]);
    }

    mysqli_stmt_bind_param(
        $stmt,
        'si',
        $tokenHash,
        $auth['user_id']
    );

    mysqli_stmt_execute($stmt);

    $affected =
        mysqli_stmt_affected_rows($stmt);

    mysqli_stmt_close($stmt);

    sendJson(200, [
        'success' => true,
        'message' =>
            $affected > 0
                ? 'FCM token deactivated.'
                : 'FCM token was already inactive or not found.'
    ]);
}

if ($action === 'status') {
    $stmt = mysqli_prepare(
        $conn,
        "
        SELECT
            COUNT(*) AS total,
            SUM(is_active = 1) AS active
        FROM mobile_fcm_tokens
        WHERE user_id = ?
        "
    );

    if (!$stmt) {
        sendJson(500, [
            'success' => false,
            'message' =>
                'Unable to read FCM token status.'
        ]);
    }

    mysqli_stmt_bind_param(
        $stmt,
        'i',
        $auth['user_id']
    );

    mysqli_stmt_execute($stmt);

    mysqli_stmt_bind_result(
        $stmt,
        $total,
        $active
    );

    mysqli_stmt_fetch($stmt);
    mysqli_stmt_close($stmt);

    sendJson(200, [
        'success' => true,
        'role' => $auth['role'],
        'total_devices' => (int)$total,
        'active_devices' => (int)$active
    ]);
}

sendJson(400, [
    'success' => false,
    'message' => 'Unknown FCM action.'
]);
