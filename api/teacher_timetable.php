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

    if (preg_match('/^Bearer\s+(.+)$/i', trim($header), $matches)) {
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

$userSql = "
    SELECT
        ms.id,
        u.user_id,
        u.username,
        u.email,
        u.full_name,
        u.role,
        u.faculty_id,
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
    $facultyId,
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
    strtolower(trim((string)$role)) !== 'teacher' ||
    strtolower(trim((string)$status)) !== 'active'
) {
    jsonResponse(403, [
        'success' => false,
        'message' => 'Teacher timetable access is not available for this account.'
    ]);
}

$now = new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata'));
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

$facultyId = (int)$facultyId;

if ($facultyId <= 0) {
    jsonResponse(403, [
        'success' => false,
        'message' => 'Your teacher account is not linked to a faculty record.'
    ]);
}

$todayDate = $now->format('Y-m-d');
$todayName = $now->format('l');

$slotStartTimes = [
    1 => '07:30',
    2 => '08:30',
    3 => '09:30',
    4 => null,
    5 => '11:00',
    6 => '12:00',
];

$sql = "
    SELECT
        t.timetable_id,
        t.day,
        t.lecture_slot,
        t.type,
        t.subject_id,
        s.subject_code,
        s.subject_name,
        d.division_name,
        dep.department_name,
        sem.semester_number,
        c.room_no,
        c.room_name,
        l.lab_no,
        l.lab_name,
        ls.status AS lecture_status,
        ls.reason AS lecture_status_reason,
        ls.marked_at AS lecture_status_marked_at
    FROM timetable t
    LEFT JOIN subjects s
        ON s.subject_id = t.subject_id
    LEFT JOIN divisions d
        ON d.division_id = t.division_id
    LEFT JOIN departments dep
        ON dep.department_id = t.department_id
    LEFT JOIN semesters sem
        ON sem.semester_id = t.semester_id
    LEFT JOIN classrooms c
        ON c.room_id = t.classroom_id
    LEFT JOIN laboratories l
        ON l.lab_id = t.lab_id
    LEFT JOIN lecture_status ls
        ON ls.timetable_id = t.timetable_id
       AND ls.lecture_date = ?
    WHERE t.faculty_id = ?
    ORDER BY
        FIELD(
            t.day,
            'Monday',
            'Tuesday',
            'Wednesday',
            'Thursday',
            'Friday',
            'Saturday',
            'Sunday'
        ),
        t.lecture_slot
";

$stmt = mysqli_prepare($conn, $sql);

if (!$stmt) {
    jsonResponse(500, [
        'success' => false,
        'message' => 'Unable to load teacher timetable.'
    ]);
}

mysqli_stmt_bind_param($stmt, 'si', $todayDate, $facultyId);
mysqli_stmt_execute($stmt);

$result = mysqli_stmt_get_result($stmt);
$weekly = [];

if ($result) {
    while ($row = mysqli_fetch_assoc($result)) {
        $slot = (int)($row['lecture_slot'] ?? 0);

        $resource = 'Room/Lab not assigned';

        if (!empty($row['lab_no'])) {
            $resource = 'Lab ' . $row['lab_no'];
        } elseif (!empty($row['lab_name'])) {
            $resource = 'Lab ' . $row['lab_name'];
        } elseif (!empty($row['room_no'])) {
            $resource = 'Room ' . $row['room_no'];
        } elseif (!empty($row['room_name'])) {
            $resource = 'Room ' . $row['room_name'];
        }

        $startTime = $slotStartTimes[$slot] ?? null;
        $endTime = null;

        if ($startTime !== null) {
            $start = DateTimeImmutable::createFromFormat(
                'H:i',
                $startTime,
                new DateTimeZone('Asia/Kolkata')
            );

            if ($start) {
                $endTime = $start
                    ->modify('+1 hour')
                    ->format('H:i');
            }
        }

        $weekly[] = [
            'timetable_id' => (int)$row['timetable_id'],
            'day' => (string)($row['day'] ?? ''),
            'lecture_slot' => $slot,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'type' => (string)($row['type'] ?? 'Theory'),
            'subject_id' => $row['subject_id'] !== null
                ? (int)$row['subject_id']
                : null,
            'subject_code' => (string)($row['subject_code'] ?? ''),
            'subject_name' => (string)($row['subject_name'] ?? 'Unassigned'),
            'division_name' => (string)($row['division_name'] ?? ''),
            'department_name' => (string)($row['department_name'] ?? ''),
            'semester_number' => $row['semester_number'] !== null
                ? (int)$row['semester_number']
                : null,
            'resource' => $resource,
            'lecture_status' => $row['lecture_status'] !== null
                ? (string)$row['lecture_status']
                : null,
            'status' => $row['lecture_status'] !== null
                ? (string)$row['lecture_status']
                : null,
            'lecture_status_reason' => $row['lecture_status_reason'] !== null
                ? (string)$row['lecture_status_reason']
                : null,
            'lecture_status_marked_at' => $row['lecture_status_marked_at'] !== null
                ? (string)$row['lecture_status_marked_at']
                : null,
        ];
    }
}

mysqli_stmt_close($stmt);

$today = array_values(
    array_filter(
        $weekly,
        static function (array $row) use ($todayName): bool {
            return strcasecmp(
                (string)$row['day'],
                $todayName
            ) === 0;
        }
    )
);

jsonResponse(200, [
    'success' => true,
    'server_date' => $todayDate,
    'server_weekday' => $todayName,
    'user' => [
        'user_id' => (int)$userId,
        'username' => (string)$username,
        'full_name' => (string)$fullName,
        'role' => 'teacher',
        'faculty_id' => $facultyId
    ],
    'stats' => [
        'weekly_classes' => count($weekly),
        'today_classes' => count($today),
        'practical_classes' => count(
            array_filter(
                $weekly,
                static fn(array $row): bool =>
                    strcasecmp(
                        (string)$row['type'],
                        'Practical'
                    ) === 0
            )
        )
    ],
    'today' => array_values($today),
    'weekly' => $weekly
]);
?>
