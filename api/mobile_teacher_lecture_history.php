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

function jsonOut(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    exit;
}

function tableExists(string $table): bool
{
    global $conn;

    $safe = mysqli_real_escape_string($conn, $table);
    $r = mysqli_query($conn, "SHOW TABLES LIKE '$safe'");

    return $r && mysqli_num_rows($r) > 0;
}

function bearer(): string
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

    return preg_match(
        '/^Bearer\s+(.+)$/i',
        trim($header),
        $m
    ) ? trim($m[1]) : '';
}

function authenticate(): array
{
    global $conn;

    $token = bearer();

    if ($token === '') {
        jsonOut(401, [
            'success' => false,
            'message' => 'Missing mobile authentication token.'
        ]);
    }

    if (!tableExists('mobile_sessions')) {
        jsonOut(500, [
            'success' => false,
            'message' => 'mobile_sessions table is missing.'
        ]);
    }

    $tokenHash = hash('sha256', $token);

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
        jsonOut(500, [
            'success' => false,
            'message' => 'Unable to validate mobile session.'
        ]);
    }

    $hashForBind = $tokenHash;
    mysqli_stmt_bind_param($stmt, 's', $hashForBind);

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

    $found = mysqli_stmt_fetch($stmt);
    mysqli_stmt_close($stmt);

    if (!$found) {
        jsonOut(401, [
            'success' => false,
            'message' => 'Invalid mobile session.'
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
        $expiry <= $now ||
        strtolower((string)$accountStatus) !== 'active'
    ) {
        jsonOut(401, [
            'success' => false,
            'message' => 'Mobile session expired or inactive.'
        ]);
    }

    if (strtolower((string)$role) !== 'teacher') {
        jsonOut(403, [
            'success' => false,
            'message' => 'Lecture history is available to Teachers.'
        ]);
    }

    if ((int)$facultyId <= 0) {
        jsonOut(403, [
            'success' => false,
            'message' => 'Your teacher account is not linked to a faculty record.'
        ]);
    }

    $touch = mysqli_prepare(
        $conn,
        'UPDATE mobile_sessions SET last_used_at = NOW() WHERE id = ?'
    );
    if ($touch) {
        mysqli_stmt_bind_param($touch, 'i', $sessionId);
        mysqli_stmt_execute($touch);
        mysqli_stmt_close($touch);
    }

    return [
        'faculty_id' => (int)$facultyId
    ];
}

$auth = authenticate();
$facultyId = $auth['faculty_id'];

$from = trim((string)($_GET['from'] ?? ''));
$to = trim((string)($_GET['to'] ?? ''));

$fromObj = $from !== ''
    ? DateTime::createFromFormat('Y-m-d', $from)
    : false;

$toObj = $to !== ''
    ? DateTime::createFromFormat('Y-m-d', $to)
    : false;

$fromValid =
    $fromObj &&
    $fromObj->format('Y-m-d') === $from;

$toValid =
    $toObj &&
    $toObj->format('Y-m-d') === $to;

if (!$fromValid) {
    $from = (new DateTimeImmutable(
        'now',
        new DateTimeZone('Asia/Kolkata')
    ))->modify('first day of this month')->format('Y-m-d');
}

if (!$toValid) {
    $to = (new DateTimeImmutable(
        'now',
        new DateTimeZone('Asia/Kolkata')
    ))->format('Y-m-d');
}

if ($from > $to) {
    [$from, $to] = [$to, $from];
}

$stmt = mysqli_prepare(
    $conn,
    "
    SELECT
        t.timetable_id,
        t.day,
        t.lecture_slot,
        t.type,
        s.subject_name,
        d.division_name,
        dep.department_name,
        sem.semester_number,
        c.room_no,
        l.lab_no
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
    WHERE t.faculty_id = ?
    ORDER BY
        FIELD(
            t.day,
            'Monday',
            'Tuesday',
            'Wednesday',
            'Thursday',
            'Friday',
            'Saturday'
        ),
        t.lecture_slot
    "
);

if (!$stmt) {
    jsonOut(500, [
        'success' => false,
        'message' => 'Unable to load timetable history.'
    ]);
}

mysqli_stmt_bind_param($stmt, 'i', $facultyId);
mysqli_stmt_execute($stmt);

mysqli_stmt_bind_result(
    $stmt,
    $timetableId,
    $day,
    $lectureSlot,
    $type,
    $subjectName,
    $divisionName,
    $departmentName,
    $semesterNumber,
    $roomNo,
    $labNo
);

$weeklyRows = [];

while (mysqli_stmt_fetch($stmt)) {
    $weeklyRows[] = [
        'timetable_id' => (int)$timetableId,
        'day' => (string)$day,
        'lecture_slot' => (int)$lectureSlot,
        'type' => (string)$type,
        'subject_name' => (string)($subjectName ?? ''),
        'division_name' => (string)($divisionName ?? ''),
        'department_name' => (string)($departmentName ?? ''),
        'semester_number' => $semesterNumber !== null
            ? (int)$semesterNumber
            : null,
        'room_no' => (string)($roomNo ?? ''),
        'lab_no' => (string)($labNo ?? '')
    ];
}

mysqli_stmt_close($stmt);

$statusMap = [];

if (
    $weeklyRows &&
    tableExists('lecture_status')
) {
    $statusStmt = mysqli_prepare(
        $conn,
        "
        SELECT
            timetable_id,
            lecture_date,
            status,
            reason,
            marked_at
        FROM lecture_status
        WHERE lecture_date BETWEEN ? AND ?
          AND timetable_id IN (
              SELECT timetable_id
              FROM timetable
              WHERE faculty_id = ?
          )
        "
    );

    if ($statusStmt) {
        mysqli_stmt_bind_param(
            $statusStmt,
            'ssi',
            $from,
            $to,
            $facultyId
        );

        mysqli_stmt_execute($statusStmt);

        mysqli_stmt_bind_result(
            $statusStmt,
            $statusTimetableId,
            $statusDate,
            $status,
            $reason,
            $markedAt
        );

        while (mysqli_stmt_fetch($statusStmt)) {
            $statusMap[
                $statusTimetableId . '|' . $statusDate
            ] = [
                'status' => (string)$status,
                'reason' => (string)($reason ?? ''),
                'marked_at' => (string)($markedAt ?? '')
            ];
        }

        mysqli_stmt_close($statusStmt);
    }
}

$rows = [];

$summary = [
    'scheduled' => 0,
    'conducted' => 0,
    'not_conducted' => 0,
    'pending' => 0
];

$cursor = new DateTimeImmutable($from);
$end = new DateTimeImmutable($to);

while ($cursor <= $end) {
    $dayName = $cursor->format('l');

    if ($dayName !== 'Sunday') {
        $date = $cursor->format('Y-m-d');

        foreach ($weeklyRows as $item) {
            if (
                strcasecmp(
                    $item['day'],
                    $dayName
                ) !== 0
            ) {
                continue;
            }

            $key =
                $item['timetable_id'] .
                '|' .
                $date;

            $statusRecord =
                $statusMap[$key] ?? null;

            $status =
                $statusRecord['status'] ??
                'pending';

            if (!in_array(
                $status,
                [
                    'pending',
                    'conducted',
                    'not_conducted'
                ],
                true
            )) {
                $status = 'pending';
            }

            $summary['scheduled']++;
            $summary[$status]++;

            $resource =
                $item['lab_no'] !== ''
                    ? 'Lab ' . $item['lab_no']
                    : (
                        $item['room_no'] !== ''
                            ? 'Room ' . $item['room_no']
                            : '—'
                    );

            $rows[] = [
                'date' => $date,
                'day' => $dayName,
                'slot' => $item['lecture_slot'],
                'subject' => $item['subject_name'] !== ''
                    ? $item['subject_name']
                    : 'Unassigned',
                'type' => $item['type'],
                'division' => $item['division_name'],
                'department' => $item['department_name'],
                'semester' => $item['semester_number'],
                'resource' => $resource,
                'status' => $status,
                'reason' => $statusRecord['reason'] ?? '',
                'marked_at' => $statusRecord['marked_at'] ?? ''
            ];
        }
    }

    $cursor = $cursor->modify('+1 day');
}

usort(
    $rows,
    static function (array $a, array $b): int {
        $dateCompare =
            strcmp(
                (string)$a['date'],
                (string)$b['date']
            );

        if ($dateCompare !== 0) {
            return $dateCompare;
        }

        return ((int)$a['slot']) <=> ((int)$b['slot']);
    }
);

$rate = null;
if ($summary['conducted'] + $summary['not_conducted'] > 0) {
    $rate = (int)round(
        (
            $summary['conducted'] /
            (
                $summary['conducted'] +
                $summary['not_conducted']
            )
        ) * 100
    );
}

jsonOut(200, [
    'success' => true,
    'from' => $from,
    'to' => $to,
    'summary' => $summary,
    'conducted_rate' => $rate,
    'rows' => $rows
]);
