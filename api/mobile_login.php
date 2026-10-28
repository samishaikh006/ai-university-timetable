<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Allow-Methods: POST, OPTIONS');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'POST request required.']);
    exit;
}

require_once __DIR__ . '/../config/database.php';

function jsonResponse(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (!isset($conn) || !($conn instanceof mysqli)) {
    jsonResponse(500, ['success' => false, 'message' => 'Database connection is unavailable.']);
}

$data = json_decode(file_get_contents('php://input') ?: '', true);

if (!is_array($data)) {
    jsonResponse(400, ['success' => false, 'message' => 'Invalid JSON request.']);
}

$identifier = trim((string)($data['username'] ?? $data['email'] ?? ''));
$password = (string)($data['password'] ?? '');
$selectedRole = strtolower(trim((string)($data['role'] ?? '')));

$allowedRoles = ['student', 'tr', 'teacher', 'admin', 'principal'];

if ($identifier === '' || $password === '' || $selectedRole === '') {
    jsonResponse(422, ['success' => false, 'message' => 'Please enter username/email, password and role.']);
}

if (!in_array($selectedRole, $allowedRoles, true)) {
    jsonResponse(422, ['success' => false, 'message' => 'Invalid login type.']);
}

$sql = "SELECT user_id, username, email, password_hash, full_name, role,
               faculty_id, student_id, status
        FROM users
        WHERE LOWER(email) = LOWER(?)
           OR LOWER(username) = LOWER(?)
        LIMIT 1";

$stmt = mysqli_prepare($conn, $sql);

if (!$stmt) {
    error_log('Mobile login prepare error: ' . mysqli_error($conn));
    jsonResponse(500, ['success' => false, 'message' => 'Unable to prepare login request.']);
}

mysqli_stmt_bind_param($stmt, 'ss', $identifier, $identifier);

if (!mysqli_stmt_execute($stmt)) {
    $error = mysqli_stmt_error($stmt);
    mysqli_stmt_close($stmt);
    error_log('Mobile login execute error: ' . $error);
    jsonResponse(500, ['success' => false, 'message' => 'Unable to process login request.']);
}

mysqli_stmt_bind_result(
    $stmt,
    $userId,
    $dbUsername,
    $dbEmail,
    $passwordHash,
    $fullName,
    $dbRole,
    $dbFacultyId,
    $dbStudentId,
    $dbStatus
);

$found = mysqli_stmt_fetch($stmt);
mysqli_stmt_close($stmt);

if (!$found) {
    jsonResponse(401, ['success' => false, 'message' => 'No account was found for this email address or username.']);
}

$dbRole = strtolower(trim((string)$dbRole));
$dbStatus = strtolower(trim((string)$dbStatus));

if ($dbStatus !== 'active') {
    jsonResponse(403, ['success' => false, 'message' => 'This account is inactive. Please contact the administrator.']);
}

if (!in_array($dbRole, $allowedRoles, true)) {
    jsonResponse(403, ['success' => false, 'message' => 'This account has an invalid role configuration.']);
}

if ($dbRole !== $selectedRole) {
    jsonResponse(403, ['success' => false, 'message' => 'The selected login type does not match this account.']);
}

if (!password_verify($password, (string)$passwordHash)) {
    jsonResponse(401, ['success' => false, 'message' => 'Incorrect email or password.']);
}

try {
    $plainToken = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
} catch (Throwable $e) {
    error_log('Mobile token generation error: ' . $e->getMessage());
    jsonResponse(500, ['success' => false, 'message' => 'Unable to create login session.']);
}

$tokenHash = hash('sha256', $plainToken);
$expiresAt = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))
    ->modify('+30 days')
    ->format('Y-m-d H:i:s');

$userAgent = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
$ipAddress = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);

$insertStmt = mysqli_prepare(
    $conn,
    "INSERT INTO mobile_sessions (user_id, token_hash, expires_at, user_agent, ip_address)
     VALUES (?, ?, ?, ?, ?)"
);

if (!$insertStmt) {
    error_log('Mobile session prepare error: ' . mysqli_error($conn));
    jsonResponse(500, ['success' => false, 'message' => 'Unable to create mobile session.']);
}

mysqli_stmt_bind_param($insertStmt, 'issss', $userId, $tokenHash, $expiresAt, $userAgent, $ipAddress);

if (!mysqli_stmt_execute($insertStmt)) {
    $error = mysqli_stmt_error($insertStmt);
    mysqli_stmt_close($insertStmt);
    error_log('Mobile session insert error: ' . $error);
    jsonResponse(500, ['success' => false, 'message' => 'Unable to create mobile session.']);
}

mysqli_stmt_close($insertStmt);

jsonResponse(200, [
    'success' => true,
    'message' => 'Login successful.',
    'token' => $plainToken,
    'expires_at' => $expiresAt,
    'user' => [
        'user_id' => (int)$userId,
        'username' => (string)$dbUsername,
        'email' => (string)$dbEmail,
        'full_name' => (string)$fullName,
        'role' => $dbRole,
        'faculty_id' => $dbFacultyId !== null ? (int)$dbFacultyId : null,
        'student_id' => $dbStudentId !== null ? (int)$dbStudentId : null
    ]
]);
?>
