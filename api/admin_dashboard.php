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

    echo json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );

    exit;
}

function getBearerToken(): string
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

    if (
        preg_match(
            '/^Bearer\s+(.+)$/i',
            trim($header),
            $matches
        )
    ) {
        return trim($matches[1]);
    }

    return '';
}

if (!isset($conn) || !($conn instanceof mysqli)) {
    jsonResponse(500, [
        'success' => false,
        'message' => 'Database connection is unavailable.'
    ]);
}

$token = getBearerToken();

if ($token === '') {
    jsonResponse(401, [
        'success' => false,
        'message' => 'Missing authentication token.'
    ]);
}

$tokenHash = hash('sha256', $token);

/*
|--------------------------------------------------------------------------
| Validate mobile session
|--------------------------------------------------------------------------
*/

$userSql = "
    SELECT
        ms.id,
        u.user_id,
        u.username,
        u.email,
        u.full_name,
        u.role,
        u.status,
        ms.expires_at
    FROM mobile_sessions ms
    INNER JOIN users u
        ON u.user_id = ms.user_id
    WHERE ms.token_hash = ?
    LIMIT 1
";

$stmt = mysqli_prepare($conn, $userSql);

if (!$stmt) {
    jsonResponse(500, [
        'success' => false,
        'message' => 'Unable to validate mobile session.'
    ]);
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
    $status,
    $expiresAt
);

$found = mysqli_stmt_fetch($stmt);

mysqli_stmt_close($stmt);

if (!$found) {
    jsonResponse(401, [
        'success' => false,
        'message' => 'Invalid or expired login session.'
    ]);
}

if (
    strtolower(trim((string)$role)) !== 'admin' ||
    strtolower(trim((string)$status)) !== 'active'
) {
    jsonResponse(403, [
        'success' => false,
        'message' => 'Admin dashboard access is not available for this account.'
    ]);
}

/*
|--------------------------------------------------------------------------
| Check session expiry
|--------------------------------------------------------------------------
*/

try {
    $now = new DateTimeImmutable(
        'now',
        new DateTimeZone('Asia/Kolkata')
    );

    $expiry = new DateTimeImmutable(
        (string)$expiresAt,
        new DateTimeZone('Asia/Kolkata')
    );

    if ($expiry <= $now) {
        jsonResponse(401, [
            'success' => false,
            'message' => 'Login session has expired.'
        ]);
    }
} catch (Throwable $e) {
    jsonResponse(401, [
        'success' => false,
        'message' => 'Invalid login session.'
    ]);
}

/*
|--------------------------------------------------------------------------
| Dashboard statistics
|--------------------------------------------------------------------------
*/

function countRows(mysqli $conn, string $sql): int
{
    $result = mysqli_query($conn, $sql);

    if (!$result) {
        return 0;
    }

    $row = mysqli_fetch_assoc($result);

    return (int)($row['total'] ?? 0);
}

$studentCount = countRows(
    $conn,
    "SELECT COUNT(*) AS total FROM students"
);

$facultyCount = countRows(
    $conn,
    "SELECT COUNT(*) AS total FROM faculty"
);

$subjectCount = countRows(
    $conn,
    "SELECT COUNT(*) AS total FROM subjects"
);

$departmentCount = countRows(
    $conn,
    "SELECT COUNT(*) AS total FROM departments"
);

$classroomCount = countRows(
    $conn,
    "SELECT COUNT(*) AS total
     FROM classrooms
     WHERE status = 'Active'"
);

$laboratoryCount = countRows(
    $conn,
    "SELECT COUNT(*) AS total
     FROM laboratories
     WHERE status = 'Active'"
);

/*
|--------------------------------------------------------------------------
| Timetable count
|--------------------------------------------------------------------------
*/

$timetableCount = countRows(
    $conn,
    "SELECT COUNT(*) AS total FROM timetable"
);

/*
|--------------------------------------------------------------------------
| Pending student requests
|--------------------------------------------------------------------------
*/

$studentPendingRequests = countRows(
    $conn,
    "SELECT COUNT(*) AS total
     FROM student_requests
     WHERE status = 'Pending'"
);

/*
|--------------------------------------------------------------------------
| Pending faculty requests
|--------------------------------------------------------------------------
*/

$facultyPendingRequests = countRows(
    $conn,
    "SELECT COUNT(*) AS total
     FROM faculty_requests
     WHERE status = 'pending'"
);

/*
|--------------------------------------------------------------------------
| Response
|--------------------------------------------------------------------------
*/

jsonResponse(200, [
    'success' => true,

    'user' => [
        'user_id' => (int)$userId,
        'username' => (string)$username,
        'email' => (string)$email,
        'full_name' => (string)$fullName,
        'role' => (string)$role
    ],

    'statistics' => [
        'students' => $studentCount,
        'faculty' => $facultyCount,
        'subjects' => $subjectCount,
        'departments' => $departmentCount,
        'classrooms' => $classroomCount,
        'laboratories' => $laboratoryCount,
        'timetable_entries' => $timetableCount,
        'pending_student_requests' => $studentPendingRequests,
        'pending_faculty_requests' => $facultyPendingRequests
    ]
]);