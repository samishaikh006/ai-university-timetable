<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Allow-Methods: GET, OPTIONS');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../config/database.php';

function jsonResponse(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function bearerToken(): string
{
    $header = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');

    if ($header === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $key => $value) {
            if (strcasecmp((string)$key, 'Authorization') === 0) {
                $header = (string)$value;
                break;
            }
        }
    }

    return preg_match('/^Bearer\s+(.+)$/i', trim($header), $m)
        ? trim($m[1])
        : '';
}

if (!isset($conn) || !($conn instanceof mysqli)) {
    jsonResponse(500, ['success' => false, 'message' => 'Database connection is unavailable.']);
}

$token = bearerToken();

if ($token === '') {
    jsonResponse(401, ['success' => false, 'message' => 'Missing authentication token.']);
}

$tokenHash = hash('sha256', $token);

$sql = "SELECT ms.id, u.user_id, u.username, u.email, u.full_name, u.role,
               u.faculty_id, u.student_id, u.status, ms.expires_at
        FROM mobile_sessions ms
        INNER JOIN users u ON u.user_id = ms.user_id
        WHERE ms.token_hash = ?
        LIMIT 1";

$stmt = mysqli_prepare($conn, $sql);

if (!$stmt) {
    jsonResponse(500, ['success' => false, 'message' => 'Unable to validate session.']);
}

mysqli_stmt_bind_param($stmt, 's', $tokenHash);
mysqli_stmt_execute($stmt);

mysqli_stmt_bind_result(
    $stmt,
    $sessionId,
    $userId,
    $username,
    $email,
    $fullName,
    $role,
    $facultyId,
    $studentId,
    $status,
    $expiresAt
);

$found = mysqli_stmt_fetch($stmt);
mysqli_stmt_close($stmt);

if (!$found) {
    jsonResponse(401, ['success' => false, 'message' => 'Invalid or expired login session.']);
}

$now = new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata'));
$expiry = new DateTimeImmutable((string)$expiresAt, new DateTimeZone('Asia/Kolkata'));

if ($expiry <= $now || strtolower((string)$status) !== 'active') {
    $deleteStmt = mysqli_prepare($conn, 'DELETE FROM mobile_sessions WHERE id = ?');
    if ($deleteStmt) {
        mysqli_stmt_bind_param($deleteStmt, 'i', $sessionId);
        mysqli_stmt_execute($deleteStmt);
        mysqli_stmt_close($deleteStmt);
    }

    jsonResponse(401, ['success' => false, 'message' => 'Login session has expired or the account is inactive.']);
}

$updateStmt = mysqli_prepare($conn, 'UPDATE mobile_sessions SET last_used_at = NOW() WHERE id = ?');
if ($updateStmt) {
    mysqli_stmt_bind_param($updateStmt, 'i', $sessionId);
    mysqli_stmt_execute($updateStmt);
    mysqli_stmt_close($updateStmt);
}

jsonResponse(200, [
    'success' => true,
    'user' => [
        'user_id' => (int)$userId,
        'username' => (string)$username,
        'email' => (string)$email,
        'full_name' => (string)$fullName,
        'role' => strtolower(trim((string)$role)),
        'faculty_id' => $facultyId !== null ? (int)$facultyId : null,
        'student_id' => $studentId !== null ? (int)$studentId : null
    ]
]);
?>
