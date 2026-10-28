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
    return preg_match('/^Bearer\s+(.+)$/i', trim($header), $m)
        ? trim($m[1]) : '';
}

function authenticateTeacher(mysqli $conn): array {
    $token = bearerToken();
    if ($token === '') {
        jsonResponse(401, ['success' => false, 'message' => 'Missing authentication token.']);
    }

    $hash = hash('sha256', $token);
    $stmt = mysqli_prepare($conn, "
        SELECT ms.id, u.user_id, u.full_name, u.role, u.faculty_id, u.status, ms.expires_at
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
    mysqli_stmt_bind_result($stmt, $sessionId, $userId, $fullName, $role, $facultyId, $status, $expiresAt);
    $found = mysqli_stmt_fetch($stmt);
    mysqli_stmt_close($stmt);

    if (!$found) {
        jsonResponse(401, ['success' => false, 'message' => 'Invalid or expired session.']);
    }

    $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata'));
    $expiry = new DateTimeImmutable((string)$expiresAt, new DateTimeZone('Asia/Kolkata'));

    if ($expiry <= $now) {
        jsonResponse(401, ['success' => false, 'message' => 'Login session has expired.']);
    }

    if (strtolower((string)$role) !== 'teacher' || strtolower((string)$status) !== 'active') {
        jsonResponse(403, ['success' => false, 'message' => 'Teacher access is required.']);
    }

    $facultyId = (int)$facultyId;
    if ($facultyId <= 0) {
        jsonResponse(403, ['success' => false, 'message' => 'Teacher is not linked to a faculty record.']);
    }

    return [
        'user_id' => (int)$userId,
        'faculty_id' => $facultyId,
        'full_name' => (string)$fullName,
    ];
}

if (!isset($conn) || !($conn instanceof mysqli)) {
    jsonResponse(500, ['success' => false, 'message' => 'Database connection is unavailable.']);
}

$auth = authenticateTeacher($conn);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    $stmt = mysqli_prepare($conn, "
        SELECT
            fr.request_id,
            fr.request_type,
            fr.request_date,
            fr.preferred_slot,
            fr.requested_count,
            fr.message,
            fr.status,
            fr.admin_response,
            fr.created_at,
            fr.reviewed_at,
            dep.department_name,
            sem.semester_number,
            d.division_name
        FROM faculty_requests fr
        LEFT JOIN departments dep ON dep.department_id = fr.department_id
        LEFT JOIN semesters sem ON sem.semester_id = fr.semester_id
        LEFT JOIN divisions d ON d.division_id = fr.division_id
        WHERE fr.faculty_id = ?
        ORDER BY fr.created_at DESC
        LIMIT 50
    ");

    if (!$stmt) {
        jsonResponse(500, ['success' => false, 'message' => 'Unable to load requests.']);
    }

    mysqli_stmt_bind_param($stmt, 'i', $auth['faculty_id']);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);

    $requests = [];
    if ($result) {
        while ($row = mysqli_fetch_assoc($result)) {
            $requests[] = [
                'request_id' => (int)$row['request_id'],
                'request_type' => (string)$row['request_type'],
                'request_date' => $row['request_date'] !== null ? (string)$row['request_date'] : null,
                'preferred_slot' => $row['preferred_slot'] !== null ? (string)$row['preferred_slot'] : null,
                'requested_count' => $row['requested_count'] !== null ? (int)$row['requested_count'] : null,
                'message' => (string)$row['message'],
                'status' => (string)$row['status'],
                'admin_response' => $row['admin_response'] !== null ? (string)$row['admin_response'] : null,
                'created_at' => (string)$row['created_at'],
                'reviewed_at' => $row['reviewed_at'] !== null ? (string)$row['reviewed_at'] : null,
                'department_name' => $row['department_name'] !== null ? (string)$row['department_name'] : null,
                'semester_number' => $row['semester_number'] !== null ? (int)$row['semester_number'] : null,
                'division_name' => $row['division_name'] !== null ? (string)$row['division_name'] : null,
            ];
        }
    }
    mysqli_stmt_close($stmt);

    jsonResponse(200, ['success' => true, 'requests' => $requests]);
}

$data = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($data)) {
    jsonResponse(400, ['success' => false, 'message' => 'Invalid JSON request.']);
}

$requestType = strtolower(trim((string)($data['request_type'] ?? 'general')));
$requestDate = trim((string)($data['request_date'] ?? ''));
$preferredSlot = trim((string)($data['preferred_slot'] ?? ''));
$requestedCount = (int)($data['requested_count'] ?? 0);
$departmentId = (int)($data['department_id'] ?? 0);
$semesterId = (int)($data['semester_id'] ?? 0);
$divisionId = (int)($data['division_id'] ?? 0);
$message = trim((string)($data['message'] ?? ''));

$allowedTypes = [
    'unavailable',
    'practical_request',
    'lecture_request',
    'schedule_change',
    'proxy_request',
    'general'
];

if (!in_array($requestType, $allowedTypes, true)) {
    jsonResponse(422, ['success' => false, 'message' => 'Invalid request type.']);
}

if ($message === '') {
    jsonResponse(422, ['success' => false, 'message' => 'Please enter your request.']);
}

if (mb_strlen($message) > 2000) {
    jsonResponse(422, ['success' => false, 'message' => 'Request message is too long.']);
}

$requestDateValue = null;
if ($requestDate !== '') {
    $check = DateTime::createFromFormat('Y-m-d', $requestDate);
    if (!$check || $check->format('Y-m-d') !== $requestDate) {
        jsonResponse(422, ['success' => false, 'message' => 'Invalid request date.']);
    }
    $requestDateValue = $requestDate;
}

$preferredSlotValue = $preferredSlot !== '' ? $preferredSlot : null;
$requestedCountValue = $requestedCount > 0 ? $requestedCount : null;
$departmentIdValue = $departmentId > 0 ? $departmentId : null;
$semesterIdValue = $semesterId > 0 ? $semesterId : null;
$divisionIdValue = $divisionId > 0 ? $divisionId : null;

$stmt = mysqli_prepare($conn, "
    INSERT INTO faculty_requests
    (
        user_id, faculty_id, department_id, semester_id, division_id,
        request_type, request_date, preferred_slot, requested_count, message, status
    )
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending')
");

if (!$stmt) {
    error_log('Mobile request prepare error: ' . mysqli_error($conn));
    jsonResponse(500, ['success' => false, 'message' => 'Unable to create request.']);
}

mysqli_stmt_bind_param(
    $stmt,
    'iiiiisssis',
    $auth['user_id'],
    $auth['faculty_id'],
    $departmentIdValue,
    $semesterIdValue,
    $divisionIdValue,
    $requestType,
    $requestDateValue,
    $preferredSlotValue,
    $requestedCountValue,
    $message
);

if (!mysqli_stmt_execute($stmt)) {
    $error = mysqli_stmt_error($stmt);
    mysqli_stmt_close($stmt);
    error_log('Mobile request insert error: ' . $error);
    jsonResponse(500, ['success' => false, 'message' => 'Unable to submit request.']);
}

$requestId = mysqli_insert_id($conn);
mysqli_stmt_close($stmt);

jsonResponse(201, [
    'success' => true,
    'message' => 'Request sent to Admin.',
    'request_id' => (int)$requestId
]);
?>
