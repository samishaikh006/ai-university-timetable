<?php
declare(strict_types=1);

/**
 * AI timetable modification bridge.
 *
 * Actions:
 *   preview_move   - find an exact timetable entry and preview a move/resource change
 *   apply_update   - apply an already confirmed change through save_timetable_edit.php
 *   delete_preview - find an entry and return a confirmation preview
 *   apply_delete   - delete an already confirmed entry through save_timetable_edit.php
 *
 * This file does NOT bypass the existing timetable editor validation.
 */

ob_start();
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../config/database.php';

function out(bool $success, string $message = '', array $extra = [], int $status = 200): never {
    while (ob_get_level() > 0) @ob_end_clean();
    http_response_code($status);
    echo json_encode(
        array_merge(['success' => $success, 'message' => $message], $extra),
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    exit;
}

function fail(string $message, int $status = 400): never {
    out(false, $message, [], $status);
}

function input(): array {
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '', true);
    if (!is_array($data)) $data = $_POST;
    return is_array($data) ? $data : [];
}

function one(mysqli $c, string $sql, array $vals = [], string $types = ''): ?array {
    $st = mysqli_prepare($c, $sql);
    if (!$st) fail('Database error: ' . mysqli_error($c), 500);

    if ($vals) {
        $refs = [$types];
        foreach ($vals as $k => &$v) $refs[] = &$v;
        call_user_func_array([$st, 'bind_param'], $refs);
    }

    if (!mysqli_stmt_execute($st)) {
        $e = mysqli_stmt_error($st);
        mysqli_stmt_close($st);
        fail('Database error: ' . $e, 500);
    }

    $r = mysqli_stmt_get_result($st);
    $row = $r ? mysqli_fetch_assoc($r) : null;
    mysqli_stmt_close($st);
    return $row ?: null;
}

function rows(mysqli $c, string $sql, array $vals = [], string $types = ''): array {
    $st = mysqli_prepare($c, $sql);
    if (!$st) fail('Database error: ' . mysqli_error($c), 500);

    if ($vals) {
        $refs = [$types];
        foreach ($vals as $k => &$v) $refs[] = &$v;
        call_user_func_array([$st, 'bind_param'], $refs);
    }

    if (!mysqli_stmt_execute($st)) {
        $e = mysqli_stmt_error($st);
        mysqli_stmt_close($st);
        fail('Database error: ' . $e, 500);
    }

    $r = mysqli_stmt_get_result($st);
    $out = [];
    if ($r) while ($row = mysqli_fetch_assoc($r)) $out[] = $row;
    mysqli_stmt_close($st);
    return $out;
}

function normalizeDay(string $day): string {
    $day = ucfirst(strtolower(trim($day)));
    $allowed = ['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];
    return in_array($day, $allowed, true) ? $day : '';
}

function findDepartmentId(mysqli $conn, array $d): int {
    $ids = array_values(array_filter(array_map('intval', $d['department_ids'] ?? []), fn($v) => $v > 0));
    if ($ids) return $ids[0];

    $name = trim((string)($d['department_name'] ?? ''));
    if ($name === '') return 0;

    $row = one(
        $conn,
        "SELECT department_id FROM departments
         WHERE LOWER(department_name) LIKE LOWER(CONCAT('%', ?, '%'))
         ORDER BY department_id LIMIT 1",
        [$name],
        's'
    );
    return (int)($row['department_id'] ?? 0);
}

function getEntry(mysqli $conn, int $id): ?array {
    return one(
        $conn,
        "SELECT
            t.timetable_id,
            t.department_id,
            t.semester_id,
            t.division_id,
            t.day,
            t.lecture_slot,
            t.subject_id,
            t.faculty_id,
            t.classroom_id,
            t.lab_id,
            t.type,
            d.division_name,
            dep.department_name,
            sem.semester_number,
            s.subject_name,
            s.subject_code,
            f.name AS faculty_name,
            c.room_no,
            c.room_name,
            l.lab_no,
            l.lab_name
         FROM timetable t
         LEFT JOIN divisions d ON d.division_id=t.division_id
         LEFT JOIN departments dep ON dep.department_id=t.department_id
         LEFT JOIN semesters sem ON sem.semester_id=t.semester_id
         LEFT JOIN subjects s ON s.subject_id=t.subject_id
         LEFT JOIN faculty f ON f.faculty_id=t.faculty_id
         LEFT JOIN classrooms c ON c.room_id=t.classroom_id
         LEFT JOIN laboratories l ON l.lab_id=t.lab_id
         WHERE t.timetable_id=? LIMIT 1",
        [$id],
        'i'
    );
}

function findEntry(mysqli $conn, array $d): ?array {
    $departmentId = findDepartmentId($conn, $d);
    $semester = trim((string)($d['semester_number'] ?? ''));
    $subject = trim((string)($d['subject_name'] ?? ''));
    $day = normalizeDay((string)($d['from_day'] ?? $d['day'] ?? ''));
    $slot = (int)($d['from_slot'] ?? $d['lecture_slot'] ?? 0);
    $division = trim((string)($d['division_name'] ?? ''));

    if ($departmentId <= 0 || $semester === '' || $subject === '') return null;

    $sql = "SELECT
                t.timetable_id,t.department_id,t.semester_id,t.division_id,
                t.day,t.lecture_slot,t.subject_id,t.faculty_id,
                t.classroom_id,t.lab_id,t.type,
                d.division_name,dep.department_name,
                sem.semester_number,s.subject_name,s.subject_code,
                f.name AS faculty_name,c.room_no,c.room_name,
                l.lab_no,l.lab_name
            FROM timetable t
            INNER JOIN departments dep ON dep.department_id=t.department_id
            INNER JOIN semesters sem ON sem.semester_id=t.semester_id
            INNER JOIN subjects s ON s.subject_id=t.subject_id
            LEFT JOIN divisions d ON d.division_id=t.division_id
            LEFT JOIN faculty f ON f.faculty_id=t.faculty_id
            LEFT JOIN classrooms c ON c.room_id=t.classroom_id
            LEFT JOIN laboratories l ON l.lab_id=t.lab_id
            WHERE t.department_id=?
              AND sem.semester_number=?
              AND (
                    LOWER(s.subject_name)=LOWER(?)
                    OR LOWER(s.subject_name) LIKE LOWER(CONCAT('%', ?, '%'))
                )";

    $vals = [$departmentId, (int)$semester, $subject, $subject];
    $types = 'iiss';

    if ($day !== '') {
        $sql .= " AND t.day=?";
        $vals[] = $day;
        $types .= 's';
    }
    if ($slot > 0) {
        $sql .= " AND t.lecture_slot=?";
        $vals[] = $slot;
        $types .= 'i';
    }
    if ($division !== '') {
        $sql .= " AND LOWER(d.division_name)=LOWER(?)";
        $vals[] = $division;
        $types .= 's';
    }

    $sql .= " ORDER BY
                CASE WHEN LOWER(s.subject_name)=LOWER(?) THEN 0 ELSE 1 END,
                t.timetable_id
                LIMIT 2";
    $vals[] = $subject;
    $types .= 's';

    $matches = rows($conn, $sql, $vals, $types);

    if (count($matches) === 1) return $matches[0];
    if (count($matches) > 1) {
        // Exact day+slot should normally make this unique. If it is still
        // ambiguous, return the first two so the AI can ask for division/type.
        return ['ambiguous' => true, 'matches' => $matches];
    }
    return null;
}

function findResource(mysqli $conn, string $type, string $name): ?array {
    $type = strtolower(trim($type));
    $name = trim($name);
    if ($name === '') return null;

    if ($type === 'laboratory') {
        return one(
            $conn,
            "SELECT lab_id,lab_no,lab_name FROM laboratories
             WHERE status='Active'
               AND (LOWER(lab_no)=LOWER(?) OR LOWER(lab_name) LIKE LOWER(CONCAT('%', ?, '%')))
             ORDER BY lab_id LIMIT 1",
            [$name, $name],
            'ss'
        );
    }

    return one(
        $conn,
        "SELECT room_id,room_no,room_name FROM classrooms
         WHERE status='Active'
           AND (LOWER(room_no)=LOWER(?) OR LOWER(room_name) LIKE LOWER(CONCAT('%', ?, '%')))
         ORDER BY room_id LIMIT 1",
        [$name, $name],
        'ss'
    );
}

function conflictPreview(mysqli $conn, array $entry, string $newDay, int $newSlot, ?int $newClassroomId, ?int $newLabId): ?string {
    $id = (int)$entry['timetable_id'];
    $divisionId = (int)$entry['division_id'];
    $facultyId = (int)$entry['faculty_id'];

    $row = one(
        $conn,
        "SELECT
            t.timetable_id,t.division_id,t.faculty_id,t.classroom_id,t.lab_id,
            d.division_name,s.subject_name,f.name AS faculty_name,
            c.room_no,l.lab_no
         FROM timetable t
         LEFT JOIN divisions d ON d.division_id=t.division_id
         LEFT JOIN subjects s ON s.subject_id=t.subject_id
         LEFT JOIN faculty f ON f.faculty_id=t.faculty_id
         LEFT JOIN classrooms c ON c.room_id=t.classroom_id
         LEFT JOIN laboratories l ON l.lab_id=t.lab_id
         WHERE t.day=? AND t.lecture_slot=?
           AND t.timetable_id<>?
           AND (
             t.division_id=?
             OR t.faculty_id=?
             OR (? > 0 AND t.classroom_id=?)
             OR (? > 0 AND t.lab_id=?)
           )
         ORDER BY t.timetable_id LIMIT 1",
        [
            $newDay,$newSlot,$id,$divisionId,$facultyId,
            $newClassroomId ?? 0,$newClassroomId ?? 0,
            $newLabId ?? 0,$newLabId ?? 0
        ],
        'siiiiiiii'
    );

    if ($row) {
        $reasons = [];
        if ((int)$row['division_id'] === $divisionId) $reasons[] = 'division is occupied';
        if ((int)$row['faculty_id'] === $facultyId) $reasons[] = 'faculty is already assigned';
        if ($newClassroomId !== null && (int)($row['classroom_id'] ?? 0) === $newClassroomId) $reasons[] = 'classroom is occupied';
        if ($newLabId !== null && (int)($row['lab_id'] ?? 0) === $newLabId) $reasons[] = 'laboratory is occupied';

        return 'Conflict: ' . implode('; ', $reasons) .
            '. Existing entry: ' . ($row['subject_name'] ?? 'another class') .
            ' (' . ($row['division_name'] ?? 'another division') . ').';
    }

    // Practical classes occupy the next slot too, matching the existing editor.
    if (($entry['type'] ?? '') === 'Practical') {
        $next = $newSlot + 1;
        $row2 = one(
            $conn,
            "SELECT t.timetable_id,s.subject_name,d.division_name
             FROM timetable t
             LEFT JOIN subjects s ON s.subject_id=t.subject_id
             LEFT JOIN divisions d ON d.division_id=t.division_id
             WHERE t.day=? AND t.lecture_slot=? AND t.timetable_id<>?
               AND (t.division_id=? OR t.faculty_id=? OR t.lab_id=?)
             LIMIT 1",
            [$newDay,$next,$id,$divisionId,$facultyId,$newLabId ?? (int)$entry['lab_id']],
            'siiiii'
        );
        if ($row2) {
            return 'Conflict: practical second slot (' . $next . ') is occupied by ' .
                ($row2['subject_name'] ?? 'another class') . ' (' .
                ($row2['division_name'] ?? 'another division') . ').';
        }
    }

    return null;
}

function callSaveEndpoint(array $payload): array {
    // Prefer an explicitly configured public base URL (set APP_BASE_URL on Render).
    $baseUrl = rtrim(trim((string)(getenv('APP_BASE_URL') ?: '')), '/');

    if ($baseUrl === '') {
        $https = (
            (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
            || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
        );
        $scheme = $https ? 'https' : 'http';
        $host = trim((string)($_SERVER['HTTP_HOST'] ?? ''));

        // Do not build a request URL from an absent Host header.
        if ($host === '') {
            return ['success' => false, 'message' => 'Application base URL is not configured. Set APP_BASE_URL.'];
        }

        $basePath = (
            strtolower($host) === 'localhost'
            || str_starts_with(strtolower($host), 'localhost:')
            || str_starts_with(strtolower($host), '127.0.0.1')
        ) ? '/university_timetable' : '';

        $baseUrl = $scheme . '://' . $host . $basePath;
    }

    $url = $baseUrl . '/admin/timetable/save_timetable_edit.php';
    $headers = [
        'Content-Type: application/json',
        'Accept: application/json'
    ];

    // Forward the current login session so the existing editor can authenticate
    // the internal request using the same session.
    $cookie = (string)($_SERVER['HTTP_COOKIE'] ?? '');
    if ($cookie !== '') {
        $headers[] = 'Cookie: ' . $cookie;
    }

    $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($body === false) {
        return ['success' => false, 'message' => 'Could not encode timetable editor request.'];
    }

    $ch = curl_init($url);
    if ($ch === false) {
        return ['success' => false, 'message' => 'Could not initialize timetable editor request.'];
    }

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_FOLLOWLOCATION => false
    ]);

    $response = curl_exec($ch);
    $error = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false || $error !== '') {
        return ['success' => false, 'message' => 'Timetable editor connection failed: ' . ($error ?: 'Unknown error')];
    }

    $json = json_decode((string)$response, true);
    if (!is_array($json)) {
        return ['success' => false, 'message' => 'Timetable editor returned invalid JSON (HTTP ' . $code . ').'];
    }

    if ($code >= 400) $json['success'] = false;
    return $json;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'POST') !== 'POST') {
    fail('POST request required.', 405);
}

$d = input();
$action = strtolower(trim((string)($d['action'] ?? '')));
if ($action === '') fail('Missing action.');

try {
    if ($action === 'preview_move') {
        $entry = findEntry($conn, $d);

        if (!$entry) fail('I could not find a unique timetable entry matching the requested subject, semester, day and slot.', 404);

        if (!empty($entry['ambiguous'])) {
            out(true, 'More than one matching timetable entry was found.', [
                'ambiguous' => true,
                'matches' => $entry['matches']
            ]);
        }

        $newDay = normalizeDay((string)($d['to_day'] ?? ''));
        $newSlot = (int)($d['to_slot'] ?? 0);

        if ($newDay === '' || $newSlot <= 0) fail('A valid target day and slot are required.');

        if ($newDay === ($entry['day'] ?? '') && $newSlot === (int)($entry['lecture_slot'] ?? 0)
            && empty($d['resource_name'])) {
            out(true, 'The timetable entry is already in the requested day and slot.', [
                'can_apply' => false,
                'same_slot' => true,
                'entry' => $entry,
                'proposed' => [
                    'day' => $newDay,
                    'lecture_slot' => $newSlot,
                    'resource_type' => (($entry['type'] ?? '') === 'Practical') ? 'laboratory' : 'classroom',
                    'classroom_id' => $entry['classroom_id'] !== null ? (int)$entry['classroom_id'] : null,
                    'lab_id' => $entry['lab_id'] !== null ? (int)$entry['lab_id'] : null
                ]
            ]);
        }

        $newClassroomId = null;
        $newLabId = null;
        $resourceType = strtolower(trim((string)($d['resource_type'] ?? '')));
        $resourceName = trim((string)($d['resource_name'] ?? ''));

        if ($resourceName !== '') {
            if ($resourceType === '') {
                $resourceType = (($entry['type'] ?? '') === 'Practical') ? 'laboratory' : 'classroom';
            }
            $resource = findResource($conn, $resourceType, $resourceName);
            if (!$resource) fail('The requested '.($resourceType === 'laboratory' ? 'laboratory' : 'classroom').' was not found or is not active.', 404);

            if ($resourceType === 'laboratory') $newLabId = (int)$resource['lab_id'];
            else $newClassroomId = (int)$resource['room_id'];
        } else {
            $newClassroomId = ($entry['classroom_id'] !== null) ? (int)$entry['classroom_id'] : null;
            $newLabId = ($entry['lab_id'] !== null) ? (int)$entry['lab_id'] : null;
        }

        $conflict = conflictPreview($conn, $entry, $newDay, $newSlot, $newClassroomId, $newLabId);

        out(true, $conflict ? 'The requested change has a conflict.' : 'The requested change is available.', [
            'can_apply' => $conflict === null,
            'conflict' => $conflict,
            'entry' => $entry,
            'proposed' => [
                'day' => $newDay,
                'lecture_slot' => $newSlot,
                'resource_type' => $resourceType ?: (($entry['type'] ?? '') === 'Practical' ? 'laboratory' : 'classroom'),
                'classroom_id' => $newClassroomId,
                'lab_id' => $newLabId
            ]
        ]);
    }

    if ($action === 'apply_update') {
        $id = (int)($d['timetable_id'] ?? 0);
        if ($id <= 0) fail('Invalid timetable entry.');

        $entry = getEntry($conn, $id);
        if (!$entry) fail('Timetable entry not found.', 404);

        $day = normalizeDay((string)($d['day'] ?? ''));
        $slot = (int)($d['lecture_slot'] ?? 0);
        if ($day === '' || $slot <= 0) fail('Invalid target day or slot.');

        $resourceType = strtolower(trim((string)($d['resource_type'] ?? '')));
        $resourceId = (int)($d['resource_id'] ?? 0);

        if ($resourceType === '') {
            $resourceType = (($entry['type'] ?? '') === 'Practical') ? 'laboratory' : 'classroom';
        }

        if ($resourceId <= 0) {
            $resourceId = $resourceType === 'laboratory'
                ? (int)($entry['lab_id'] ?? 0)
                : (int)($entry['classroom_id'] ?? 0);
        }

        if (!in_array($resourceType, ['classroom','laboratory'], true) || $resourceId <= 0) {
            fail('A valid classroom/laboratory resource is required.');
        }

        if (($entry['type'] ?? '') === 'Practical' && $resourceType !== 'laboratory') {
            fail('Practical classes require a laboratory.');
        }
        if (($entry['type'] ?? '') === 'Theory' && $resourceType !== 'classroom') {
            fail('Theory lectures require a classroom.');
        }

        $payload = [
            'action' => 'update',
            'timetable_id' => $id,
            'division_id' => (int)$entry['division_id'],
            'subject_id' => (int)$entry['subject_id'],
            'faculty_id' => (int)$entry['faculty_id'],
            'day' => $day,
            'lecture_slot' => $slot,
            'type' => $entry['type'],
            'resource_type' => $resourceType,
            'resource_id' => $resourceId
        ];

        $result = callSaveEndpoint($payload);
        out(
            (bool)($result['success'] ?? false),
            (string)($result['message'] ?? 'Update request completed.'),
            ['updated_entry_id' => $id],
            (int)(($result['success'] ?? false) ? 200 : 409)
        );
    }

    if ($action === 'delete_preview') {
        $entry = findEntry($conn, $d);
        if (!$entry) fail('I could not find a unique timetable entry matching the requested subject, semester, day and slot.', 404);

        if (!empty($entry['ambiguous'])) {
            out(true, 'More than one matching timetable entry was found.', [
                'ambiguous' => true,
                'matches' => $entry['matches']
            ]);
        }

        out(true, 'Confirmation required before deletion.', [
            'requires_confirmation' => true,
            'entry' => $entry
        ]);
    }

    if ($action === 'apply_delete') {
        $id = (int)($d['timetable_id'] ?? 0);
        if ($id <= 0) fail('Invalid timetable entry.');

        $entry = getEntry($conn, $id);
        if (!$entry) fail('Timetable entry not found.', 404);

        $result = callSaveEndpoint([
            'action' => 'delete',
            'timetable_id' => $id
        ]);

        out(
            (bool)($result['success'] ?? false),
            (string)($result['message'] ?? 'Delete request completed.'),
            ['deleted_entry_id' => $id],
            (int)(($result['success'] ?? false) ? 200 : 409)
        );
    }

    fail('Unknown modification action.');
} catch (Throwable $e) {
    fail('Server error: ' . $e->getMessage(), 500);
}
