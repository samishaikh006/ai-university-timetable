<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../config/database.php';

function jsonResponse(int $status, array $data): never {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function bearerToken(): string {
    $header = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    if ($header === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $key => $value) {
            if (strcasecmp((string)$key, 'Authorization') === 0) {
                $header = (string)$value;
                break;
            }
        }
    }
    return preg_match('/^Bearer\s+(.+)$/i', trim($header), $m) ? trim($m[1]) : '';
}

if (!isset($conn) || !($conn instanceof mysqli)) {
    jsonResponse(500, ['success' => false, 'message' => 'Database connection is unavailable.']);
}

$token = bearerToken();
if ($token === '') {
    jsonResponse(401, ['success' => false, 'message' => 'Missing authentication token.']);
}

$hash = hash('sha256', $token);

$stmt = mysqli_prepare($conn, "
    SELECT ms.id, u.user_id, u.role, u.faculty_id, u.status, ms.expires_at
    FROM mobile_sessions ms
    INNER JOIN users u ON u.user_id = ms.user_id
    WHERE ms.token_hash = ?
    LIMIT 1
");
if (!$stmt) {
    jsonResponse(500, ['success' => false, 'message' => 'Unable to validate session.']);
}
mysqli_stmt_bind_param($stmt, 's', $hash);
mysqli_stmt_execute($stmt);
mysqli_stmt_bind_result($stmt, $sessionId, $userId, $role, $facultyId, $accountStatus, $expiresAt);
$found = mysqli_stmt_fetch($stmt);
mysqli_stmt_close($stmt);

if (!$found) {
    jsonResponse(401, ['success' => false, 'message' => 'Invalid or expired session.']);
}

$now = new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata'));
$expiry = new DateTimeImmutable((string)$expiresAt, new DateTimeZone('Asia/Kolkata'));

if ($expiry <= $now || strtolower((string)$accountStatus) !== 'active') {
    jsonResponse(401, ['success' => false, 'message' => 'Login session has expired or account is inactive.']);
}

if (strtolower((string)$role) !== 'teacher' || (int)$facultyId <= 0) {
    jsonResponse(403, ['success' => false, 'message' => 'Teacher access is required.']);
}

$action = trim((string)($_GET['action'] ?? 'list'));

if ($action === 'mark_all_read') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        jsonResponse(405, ['success' => false, 'message' => 'POST request required.']);
    }

    $facultyId = (int)$facultyId;
    $userId = (int)$userId;

    $stmt = mysqli_prepare($conn, "
        UPDATE teacher_notifications
        SET is_read = 1
        WHERE user_id = ? AND faculty_id = ? AND is_read = 0
    ");

    if (!$stmt) {
        jsonResponse(500, ['success' => false, 'message' => 'Unable to update notifications.']);
    }

    mysqli_stmt_bind_param($stmt, 'ii', $userId, $facultyId);
    $ok = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    jsonResponse($ok ? 200 : 500, [
        'success' => $ok,
        'message' => $ok ? 'All notifications marked as read.' : 'Unable to update notifications.'
    ]);
}

if ($action === 'mark_read') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        jsonResponse(405, ['success' => false, 'message' => 'POST request required.']);
    }

    $notificationId = (int)($_GET['notification_id'] ?? 0);

    if ($notificationId <= 0) {
        jsonResponse(422, ['success' => false, 'message' => 'Invalid notification.']);
    }

    $userId = (int)$userId;
    $stmt = mysqli_prepare($conn, "
        UPDATE teacher_notifications
        SET is_read = 1
        WHERE notification_id = ? AND user_id = ? AND faculty_id = ?
    ");

    if (!$stmt) {
        jsonResponse(500, ['success' => false, 'message' => 'Unable to update notification.']);
    }

    $facultyId = (int)$facultyId;
    mysqli_stmt_bind_param($stmt, 'iii', $notificationId, $userId, $facultyId);
    $ok = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    jsonResponse($ok ? 200 : 500, [
        'success' => $ok,
        'message' => $ok ? 'Notification marked as read.' : 'Unable to update notification.'
    ]);
}

$userId = (int)$userId;
$facultyId = (int)$facultyId;

$stmt = mysqli_prepare($conn, "
    SELECT
        notification_id,
        title,
        message,
        notification_type,
        reference_type,
        reference_id,
        notification_date,
        notification_time,
        is_read,
        created_at
    FROM teacher_notifications
    WHERE user_id = ?
      AND faculty_id = ?
    ORDER BY created_at DESC
    LIMIT 50
");

if (!$stmt) {
    jsonResponse(500, ['success' => false, 'message' => 'Unable to load notifications.']);
}

mysqli_stmt_bind_param($stmt, 'ii', $userId, $facultyId);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);

$notifications = [];
$unread = 0;

if ($result) {
    while ($row = mysqli_fetch_assoc($result)) {
        $isRead = (int)$row['is_read'] === 1;
        if (!$isRead) {
            $unread++;
        }

        $notifications[] = [
            'notification_id' => (int)$row['notification_id'],
            'title' => (string)$row['title'],
            'message' => (string)$row['message'],
            'notification_type' => (string)$row['notification_type'],
            'reference_type' => $row['reference_type'] !== null ? (string)$row['reference_type'] : null,
            'reference_id' => $row['reference_id'] !== null ? (int)$row['reference_id'] : null,
            'notification_date' => $row['notification_date'] !== null ? (string)$row['notification_date'] : null,
            'notification_time' => $row['notification_time'] !== null ? (string)$row['notification_time'] : null,
            'is_read' => $isRead,
            'created_at' => (string)$row['created_at'],
        ];
    }
}
mysqli_stmt_close($stmt);

jsonResponse(200, [
    'success' => true,
    'unread_count' => $unread,
    'notifications' => $notifications,
]);
?>
