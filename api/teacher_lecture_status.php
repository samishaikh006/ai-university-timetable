<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type');
header('Access-Control-Allow-Methods: POST, OPTIONS');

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

$data = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($data)) {
    jsonResponse(400, ['success' => false, 'message' => 'Invalid JSON request.']);
}

$timetableId = (int)($data['timetable_id'] ?? 0);
$lectureDate = trim((string)($data['lecture_date'] ?? $now->format('Y-m-d')));
$newStatus = trim((string)($data['status'] ?? ''));
$reason = trim((string)($data['reason'] ?? ''));

if ($timetableId <= 0) {
    jsonResponse(422, ['success' => false, 'message' => 'Invalid timetable entry.']);
}

if (!in_array($newStatus, ['conducted', 'not_conducted'], true)) {
    jsonResponse(422, ['success' => false, 'message' => 'Invalid lecture status.']);
}

$dateObject = DateTime::createFromFormat('Y-m-d', $lectureDate);
if (!$dateObject || $dateObject->format('Y-m-d') !== $lectureDate) {
    jsonResponse(422, ['success' => false, 'message' => 'Invalid lecture date.']);
}

if (mb_strlen($reason) > 500) {
    jsonResponse(422, ['success' => false, 'message' => 'Reason must be 500 characters or fewer.']);
}

$weekday = $dateObject->format('l');

$verify = mysqli_prepare($conn, "
    SELECT day
    FROM timetable
    WHERE timetable_id = ?
      AND faculty_id = ?
    LIMIT 1
");
if (!$verify) {
    jsonResponse(500, ['success' => false, 'message' => 'Unable to validate timetable entry.']);
}
$facultyId = (int)$facultyId;
mysqli_stmt_bind_param($verify, 'ii', $timetableId, $facultyId);
mysqli_stmt_execute($verify);
mysqli_stmt_bind_result($verify, $entryDay);
$valid = mysqli_stmt_fetch($verify);
mysqli_stmt_close($verify);

if (!$valid || strcasecmp((string)$entryDay, $weekday) !== 0) {
    jsonResponse(403, ['success' => false, 'message' => 'This lecture does not belong to your timetable on the selected date.']);
}

$stmt = mysqli_prepare($conn, "
    INSERT INTO lecture_status
    (
        timetable_id, lecture_date, status, reason,
        marked_by_user_id, marked_at
    )
    VALUES (?, ?, ?, NULLIF(?, ''), ?, NOW())
    ON DUPLICATE KEY UPDATE
        status = VALUES(status),
        reason = VALUES(reason),
        marked_by_user_id = VALUES(marked_by_user_id),
        marked_at = NOW()
");

if (!$stmt) {
    jsonResponse(500, ['success' => false, 'message' => 'Unable to prepare status update.']);
}

$reasonValue = $reason;
$userId = (int)$userId;

mysqli_stmt_bind_param(
    $stmt,
    'isssi',
    $timetableId,
    $lectureDate,
    $newStatus,
    $reasonValue,
    $userId
);

$ok = mysqli_stmt_execute($stmt);
$error = mysqli_stmt_error($stmt);
mysqli_stmt_close($stmt);

if (!$ok) {
    error_log('Mobile lecture status error: ' . $error);
    jsonResponse(500, ['success' => false, 'message' => 'Could not save lecture status.']);
}

jsonResponse(200, [
    'success' => true,
    'message' => $newStatus === 'conducted'
        ? 'Lecture marked as conducted.'
        : 'Lecture marked as not conducted.'
]);
?>
