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

function jsonResponse(int $status, array $payload): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function getBearerToken(): string {
    $header = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    if ($header === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $key => $value) {
            if (strcasecmp((string)$key, 'Authorization') === 0) {
                $header = (string)$value;
                break;
            }
        }
    }
    return preg_match('/^Bearer\s+(.+)$/i', trim($header), $matches)
        ? trim($matches[1]) : '';
}

if (!isset($conn) || !($conn instanceof mysqli)) {
    jsonResponse(500, ['success' => false, 'message' => 'Database connection is unavailable.']);
}

$token = getBearerToken();
if ($token === '') {
    jsonResponse(401, ['success' => false, 'message' => 'Missing authentication token.']);
}

$tokenHash = hash('sha256', $token);
$stmt = mysqli_prepare($conn, "
    SELECT u.user_id, u.role, u.faculty_id, u.status, ms.expires_at
    FROM mobile_sessions ms
    INNER JOIN users u ON u.user_id = ms.user_id
    WHERE ms.token_hash = ?
    LIMIT 1
");
if (!$stmt) {
    error_log('Notification settings auth prepare error: ' . mysqli_error($conn));
    jsonResponse(500, ['success' => false, 'message' => 'Unable to validate session.']);
}
mysqli_stmt_bind_param($stmt, 's', $tokenHash);
mysqli_stmt_execute($stmt);
mysqli_stmt_bind_result($stmt, $userId, $role, $facultyId, $accountStatus, $expiresAt);
$found = mysqli_stmt_fetch($stmt);
mysqli_stmt_close($stmt);

if (!$found) {
    jsonResponse(401, ['success' => false, 'message' => 'Invalid or expired session.']);
}
if (strtolower((string)$accountStatus) !== 'active') {
    jsonResponse(403, ['success' => false, 'message' => 'User account is inactive.']);
}
if (strtolower((string)$role) !== 'teacher' || (int)$facultyId <= 0) {
    jsonResponse(403, ['success' => false, 'message' => 'Teacher access is required.']);
}
$now = new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata'));
$expiry = new DateTimeImmutable((string)$expiresAt, new DateTimeZone('Asia/Kolkata'));
if ($expiry <= $now) {
    jsonResponse(401, ['success' => false, 'message' => 'Login session has expired.']);
}
$facultyId = (int)$facultyId;
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($method === 'GET') {
    $stmt = mysqli_prepare($conn, "
        SELECT alert_minutes
        FROM teacher_notification_settings
        WHERE faculty_id = ?
        ORDER BY id DESC
        LIMIT 1
    ");
    if (!$stmt) {
        error_log('Notification settings select prepare error: ' . mysqli_error($conn));
        jsonResponse(500, ['success' => false, 'message' => 'Unable to load notification settings.']);
    }
    mysqli_stmt_bind_param($stmt, 'i', $facultyId);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_bind_result($stmt, $alertMinutes);
    $hasSettings = mysqli_stmt_fetch($stmt);
    mysqli_stmt_close($stmt);

    if (!$hasSettings) {
        $alertMinutes = 10;
    }
    jsonResponse(200, [
        'success' => true,
        'message' => 'Notification settings loaded successfully.',
        'alert_minutes' => (int)$alertMinutes,
        'settings' => ['alert_minutes' => (int)$alertMinutes]
    ]);
}

if ($method === 'POST') {
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '', true);
    if (!is_array($data)) {
        jsonResponse(400, ['success' => false, 'message' => 'Invalid JSON request.']);
    }

    $alertMinutes = filter_var($data['alert_minutes'] ?? null, FILTER_VALIDATE_INT);
    if ($alertMinutes === false || !in_array((int)$alertMinutes, [-1, 0, 5, 10], true)) {
        jsonResponse(422, [
            'success' => false,
            'message' => 'alert_minutes must be one of -1, 0, 5, or 10.'
        ]);
    }
    $alertMinutes = (int)$alertMinutes;

    // This table may contain legacy duplicate faculty rows, so update the latest row.
    $stmt = mysqli_prepare($conn, "
        SELECT id
        FROM teacher_notification_settings
        WHERE faculty_id = ?
        ORDER BY id DESC
        LIMIT 1
    ");
    if (!$stmt) {
        error_log('Notification settings lookup prepare error: ' . mysqli_error($conn));
        jsonResponse(500, ['success' => false, 'message' => 'Unable to save notification settings.']);
    }
    mysqli_stmt_bind_param($stmt, 'i', $facultyId);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_bind_result($stmt, $settingsId);
    $hasSettings = mysqli_stmt_fetch($stmt);
    mysqli_stmt_close($stmt);

    if ($hasSettings) {
        $stmt = mysqli_prepare($conn, "
            UPDATE teacher_notification_settings
            SET alert_minutes = ?
            WHERE id = ?
        ");
        if (!$stmt) {
            error_log('Notification settings update prepare error: ' . mysqli_error($conn));
            jsonResponse(500, ['success' => false, 'message' => 'Unable to save notification settings.']);
        }
        mysqli_stmt_bind_param($stmt, 'ii', $alertMinutes, $settingsId);
    } else {
        $stmt = mysqli_prepare($conn, "
            INSERT INTO teacher_notification_settings (faculty_id, alert_minutes)
            VALUES (?, ?)
        ");
        if (!$stmt) {
            error_log('Notification settings insert prepare error: ' . mysqli_error($conn));
            jsonResponse(500, ['success' => false, 'message' => 'Unable to save notification settings.']);
        }
        mysqli_stmt_bind_param($stmt, 'ii', $facultyId, $alertMinutes);
    }

    $ok = mysqli_stmt_execute($stmt);
    if (!$ok) {
        error_log('Notification settings save error: ' . mysqli_stmt_error($stmt));
    }
    mysqli_stmt_close($stmt);

    if (!$ok) {
        jsonResponse(500, ['success' => false, 'message' => 'Unable to save notification settings.']);
    }
    jsonResponse(200, [
        'success' => true,
        'message' => 'Lecture alert preference saved successfully.',
        'alert_minutes' => $alertMinutes,
        'settings' => ['alert_minutes' => $alertMinutes]
    ]);
}

header('Allow: GET, POST, OPTIONS');
jsonResponse(405, ['success' => false, 'message' => 'Unsupported request method.']);
