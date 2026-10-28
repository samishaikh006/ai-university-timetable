<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Allow-Methods: POST, OPTIONS');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../config/gemini.php';
require_once __DIR__ . '/../config/database.php';

function sendJson(int $status, array $data): never
{
    /*
     * The AI Assistant frontend uses SSE when stream=true.
     * Timetable handlers can finish early (for example when asking for a
     * department or reporting an API error), so those responses must use
     * the same SSE protocol instead of returning plain JSON.
     */
    if (!empty($GLOBALS['chatStream'])) {
        while (ob_get_level() > 0) @ob_end_clean();

        http_response_code($status);
        header('Content-Type: text/event-stream; charset=utf-8');
        header('Cache-Control: no-cache, no-transform');
        header('X-Accel-Buffering: no');
        header('Connection: keep-alive');

        $message = (string)($data['message'] ?? 'Request completed.');

        echo "event: status\n";
        echo 'data: ' . json_encode(
            ['message' => 'Preparing response...'],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ) . "\n\n";

        echo "event: delta\n";
        echo 'data: ' . json_encode(
            ['text' => $message],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ) . "\n\n";

        echo "event: complete\n";
        echo 'data: ' . json_encode(
            [
                'interaction_id' => null,
                'model' => 'timetable-system',
                'syllabus_used' => false,
                'success' => ($data['success'] ?? false)
            ],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ) . "\n\n";

        echo "event: done\ndata: [DONE]\n\n";
        @flush();
        exit;
    }

    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function sendSse(string $event, array $data): void
{
    echo 'event: ' . $event . "\n";
    echo 'data: ' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
    @ob_flush();
    @flush();
}

function existingColumn(mysqli $conn, string $table, array $candidates): ?string
{
    $result = mysqli_query($conn, "SHOW COLUMNS FROM `" . mysqli_real_escape_string($conn, $table) . "`");
    if (!$result) return null;

    $columns = [];
    while ($row = mysqli_fetch_assoc($result)) {
        $columns[] = $row['Field'];
    }

    foreach ($candidates as $candidate) {
        if (in_array($candidate, $columns, true)) return $candidate;
    }
    return null;
}

function tableExists(mysqli $conn, string $table): bool
{
    $safe = mysqli_real_escape_string($conn, $table);
    $r = mysqli_query($conn, "SHOW TABLES LIKE '$safe'");
    return $r && mysqli_num_rows($r) > 0;
}
function callTimetableAI(array $payload): array
{
    $url =
        'http://localhost/university_timetable/admin/timetable/timetable_ai_api.php';

    $ch = curl_init($url);

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Accept: application/json'
        ],
        CURLOPT_POSTFIELDS =>
            json_encode(
                $payload,
                JSON_UNESCAPED_UNICODE |
                JSON_UNESCAPED_SLASHES
            ),
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 130
    ]);

    $response = curl_exec($ch);

    $error = curl_error($ch);

    $httpCode =
        (int)curl_getinfo(
            $ch,
            CURLINFO_HTTP_CODE
        );

    curl_close($ch);

    if (
        $response === false
        ||
        $error !== ''
    ) {
        return [
            'success' => false,
            'message' =>
                'Timetable API connection failed: ' .
                ($error ?: 'Unknown error')
        ];
    }

    $decoded =
        json_decode(
            $response,
            true
        );

    if (!is_array($decoded)) {
        return [
            'success' => false,
            'message' =>
                'Timetable API returned invalid JSON.'
        ];
    }

    if ($httpCode >= 400) {
        $decoded['success'] = false;
    }

    return $decoded;
}

function callTimetableModifyAI(array $payload): array
{
    $url = 'http://localhost/university_timetable/admin/timetable/timetable_ai_modify_api.php';

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Accept: application/json'
        ],
        CURLOPT_POSTFIELDS => json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ),
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 30
    ]);

    $response = curl_exec($ch);
    $error = curl_error($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false || $error !== '') {
        return [
            'success' => false,
            'message' => 'Timetable modification API connection failed: ' . ($error ?: 'Unknown error')
        ];
    }

    $decoded = json_decode($response, true);
    if (!is_array($decoded)) {
        return [
            'success' => false,
            'message' => 'Timetable modification API returned invalid JSON.'
        ];
    }

    if ($httpCode >= 400) $decoded['success'] = false;
    return $decoded;
}

function parseTimetableModification(string $message): array
{
    $out = [
        'is_modification' => false,
        'is_confirmation' => false,
        'is_delete' => false,
        'subject_name' => '',
        'from_day' => '',
        'from_slot' => 0,
        'to_day' => '',
        'to_slot' => 0,
        'resource_type' => '',
        'resource_name' => ''
    ];

    $lower = strtolower(trim($message));
    $confirmWords = [
        'yes', 'yes please', 'confirm', 'confirmed', 'do it',
        'apply it', 'apply', 'go ahead', 'okay', 'ok'
    ];
    if (in_array($lower, $confirmWords, true)) {
        $out['is_confirmation'] = true;
        return $out;
    }

    if (!preg_match('/\b(move|shift|change|modify|update|reschedule|delete|remove)\b/i', $message)) {
        return $out;
    }

    $out['is_modification'] = true;
    $out['is_delete'] = (bool)preg_match('/\b(delete|remove)\b/i', $message);

    $days = 'Monday|Tuesday|Wednesday|Thursday|Friday|Saturday';
    $slotPattern = '(?:slot|period|lecture\s*slot)\s*(\d{1,2})';

    // Subject between a command and "from/to" or "on".
    if (preg_match('/\b(?:move|shift|change|modify|update|reschedule|delete|remove)\b\s+(.+?)(?=\s+\bfrom\b|\s+\bon\b|\s+\bto\b|\s*$)/i', $message, $m)) {
        $subject = trim($m[1]);
        $subject = preg_replace('/\s+\b(?:from|to|on)\b.*$/i', '', $subject);
        $out['subject_name'] = trim($subject, " \t\n\r\0\x0B.,");
    }

    if (preg_match('/\bfrom\s+(' . $days . ')\s*,?\s*(?:' . $slotPattern . ')\b/i', $message, $m)) {
        $out['from_day'] = ucfirst(strtolower($m[1]));
        $out['from_slot'] = (int)$m[2];
    } elseif (preg_match('/\bon\s+(' . $days . ')\s*,?\s*(?:' . $slotPattern . ')\b/i', $message, $m)) {
        $out['from_day'] = ucfirst(strtolower($m[1]));
        $out['from_slot'] = (int)$m[2];
    }

    if (preg_match('/\bto\s+(' . $days . ')\s*,?\s*(?:' . $slotPattern . ')\b/i', $message, $m)) {
        $out['to_day'] = ucfirst(strtolower($m[1]));
        $out['to_slot'] = (int)$m[2];
    }

    // Resource changes such as "change ... to Room 205" / "Lab 3".
    if (preg_match('/\bto\s+(?:room|classroom)\s*([A-Za-z0-9_-]+)/i', $message, $m)) {
        $out['resource_type'] = 'classroom';
        $out['resource_name'] = trim($m[1]);
    } elseif (preg_match('/\bto\s+(?:lab|laboratory)\s*([A-Za-z0-9_-]+)/i', $message, $m)) {
        $out['resource_type'] = 'laboratory';
        $out['resource_name'] = trim($m[1]);
    }

    return $out;
}

function loadSyllabusContext(mysqli $conn, int $subjectId): string
{
    if ($subjectId <= 0) return '';
    if (!tableExists($conn, 'syllabus_units') || !tableExists($conn, 'syllabus_topics')) return '';

    /*
     * Actual syllabus structure:
     * syllabus_units -> subject_id, unit_id, unit_number, unit_title
     * syllabus_topics -> unit_id, topic_id, topic_name, description
     *
     * IMPORTANT: syllabus_topics does NOT contain subject_id.
     * We therefore join topics through syllabus_units.
     */
    $unitIdCol = existingColumn($conn, 'syllabus_units', ['unit_id', 'id']);
    $unitSubjectCol = existingColumn($conn, 'syllabus_units', ['subject_id']);
    $unitNumberCol = existingColumn($conn, 'syllabus_units', ['unit_number', 'unit_no', 'number']);
    $unitTitleCol = existingColumn($conn, 'syllabus_units', ['unit_title', 'unit_name', 'name', 'title']);

    $topicIdCol = existingColumn($conn, 'syllabus_topics', ['topic_id', 'id']);
    $topicUnitCol = existingColumn($conn, 'syllabus_topics', ['unit_id']);
    $topicNameCol = existingColumn($conn, 'syllabus_topics', ['topic_name', 'name', 'topic', 'title']);
    $topicContentCol = existingColumn($conn, 'syllabus_topics', ['description', 'topic_content', 'content', 'details']);

    if (!$unitIdCol || !$unitSubjectCol || !$topicUnitCol || !$topicNameCol) return '';

    $select = [];
    $select[] = "u.`" . $unitIdCol . "` AS unit_id";
    $select[] = $unitNumberCol ? "u.`" . $unitNumberCol . "` AS unit_number" : "0 AS unit_number";
    $select[] = $unitTitleCol ? "u.`" . $unitTitleCol . "` AS unit_title" : "'' AS unit_title";
    $select[] = "t.`" . $topicNameCol . "` AS topic_name";
    if ($topicContentCol) {
        $select[] = "t.`" . $topicContentCol . "` AS topic_content";
    }

    $sql = "SELECT " . implode(', ', $select) .
           " FROM `syllabus_units` u
             INNER JOIN `syllabus_topics` t
                 ON t.`" . $topicUnitCol . "` = u.`" . $unitIdCol . "`
             WHERE u.`" . $unitSubjectCol . "` = ?";

    if ($unitNumberCol) {
        $sql .= " ORDER BY u.`" . $unitNumberCol . "`, ";
    } else {
        $sql .= " ORDER BY u.`" . $unitIdCol . "`, ";
    }

    $sql .= $topicIdCol ? "t.`" . $topicIdCol . "`" : "t.`" . $topicNameCol . "`";

    $stmt = mysqli_prepare($conn, $sql);
    if (!$stmt) return '';

    mysqli_stmt_bind_param($stmt, 'i', $subjectId);
    if (!mysqli_stmt_execute($stmt)) {
        mysqli_stmt_close($stmt);
        return '';
    }

    $result = mysqli_stmt_get_result($stmt);
    $units = [];

    while ($row = mysqli_fetch_assoc($result)) {
        $unitNumber = (int)($row['unit_number'] ?? 0);
        $unitTitle = trim((string)($row['unit_title'] ?? ''));
        $topicName = trim((string)($row['topic_name'] ?? ''));

        if ($topicName === '') continue;

        $key = $unitNumber . '|' . $unitTitle;
        if (!isset($units[$key])) {
            $units[$key] = [
                'number' => $unitNumber,
                'title' => $unitTitle,
                'topics' => []
            ];
        }

        $topicLine = $topicName;
        if (isset($row['topic_content'])) {
            $content = trim((string)$row['topic_content']);
            if ($content !== '' && strcasecmp($content, 'Selected from syllabus PDF') !== 0) {
                $topicLine .= ' — ' . $content;
            }
        }

        $units[$key]['topics'][] = $topicLine;
    }

    mysqli_stmt_close($stmt);

    if (!$units) return '';

    $lines = ["SELECTED SUBJECT SYLLABUS:"];

    foreach ($units as $unit) {
        $heading = 'Module ' . $unit['number'];
        if ($unit['title'] !== '' && strcasecmp($unit['title'], $heading) !== 0) {
            $heading .= ': ' . $unit['title'];
        }

        $lines[] = $heading;
        foreach ($unit['topics'] as $i => $topic) {
            $lines[] = ($i + 1) . '. ' . $topic;
        }
        $lines[] = '';
    }

    $context = trim(implode("\n", $lines));

    // Keep enough syllabus information for follow-up questions.
    $maxChars = 14000;
    if (strlen($context) > $maxChars) {
        $context = substr($context, 0, $maxChars) .
            "\n[Remaining syllabus context omitted for this request.]";
    }

    return $context;
}

function extractOutputText(array $result): string
{
    $outputText = '';
    if (isset($result['steps']) && is_array($result['steps'])) {
        foreach ($result['steps'] as $step) {
            if (!is_array($step) || ($step['type'] ?? '') !== 'model_output') continue;
            $content = $step['content'] ?? [];
            if (!is_array($content)) continue;
            foreach ($content as $part) {
                if (is_array($part) && ($part['type'] ?? '') === 'text' && isset($part['text'])) {
                    $outputText .= (string)$part['text'];
                }
            }
        }
    }
    if (trim($outputText) === '' && isset($result['output_text']) && is_string($result['output_text'])) {
        $outputText = $result['output_text'];
    }
    return trim($outputText);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendJson(405, ['success' => false, 'message' => 'POST request required.']);
}

if (GEMINI_API_KEY === '') {
    sendJson(500, ['success' => false, 'message' => 'Gemini API key is not configured. Check GEMINI_API_KEY and restart Apache.']);
}

$data = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($data)) {
    sendJson(400, [
        'success' => false,
        'message' => 'Invalid JSON request.'
    ]);
}

$message = trim((string)($data['message'] ?? ''));
$previousInteractionId =
    trim((string)($data['previous_interaction_id'] ?? ''));
$subjectId = (int)($data['subject_id'] ?? 0);

/*
 * Mobile requests always use JSON mode.
 * The website assistant can stream SSE, but Flutter only needs the final
 * structured JSON response. This also avoids a second response protocol.
 */
$stream = false;
$GLOBALS['chatStream'] = false;

/*
 * ============================================================
 * MOBILE BEARER AUTHENTICATION
 * ============================================================
 * The same user/role permissions used by the website are preserved.
 * The mobile token is only an authentication bridge; it does not add
 * permissions.
 */
function mobileBearerToken(): string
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

function mobileAuthenticate(mysqli $conn): void
{
    $token = mobileBearerToken();

    if ($token === '') {
        sendJson(401, [
            'success' => false,
            'message' => 'Missing mobile authentication token.'
        ]);
    }

    $tokenHash = hash('sha256', $token);

    if (!tableExists($conn, 'mobile_sessions')) {
        sendJson(500, [
            'success' => false,
            'message' => 'Mobile session table is not configured.'
        ]);
    }

    $stmt = mysqli_prepare(
        $conn,
        "
        SELECT
            ms.id,
            u.user_id,
            u.username,
            u.email,
            u.full_name,
            u.role,
            u.faculty_id,
            u.student_id,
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
        sendJson(500, [
            'success' => false,
            'message' => 'Unable to validate mobile session.'
        ]);
    }

    mysqli_stmt_bind_param(
        $stmt,
        's',
        $tokenHash
    );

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
        sendJson(401, [
            'success' => false,
            'message' => 'Invalid or expired mobile login session.'
        ]);
    }

    $now = new DateTimeImmutable(
        'now',
        new DateTimeZone('Asia/Kolkata')
    );

    $expires = new DateTimeImmutable(
        (string)$expiresAt,
        new DateTimeZone('Asia/Kolkata')
    );

    if (
        $expires <= $now
        || strtolower(trim((string)$status)) !== 'active'
    ) {
        sendJson(401, [
            'success' => false,
            'message' =>
                'Mobile login session has expired or the account is inactive.'
        ]);
    }

    $_SESSION['logged_in'] = true;
    $_SESSION['user_id'] = (int)$userId;
    $_SESSION['username'] = (string)$username;
    $_SESSION['email'] = (string)$email;
    $_SESSION['full_name'] = (string)$fullName;
    $_SESSION['role'] = strtolower(trim((string)$role));
    $_SESSION['faculty_id'] =
        $facultyId !== null ? (int)$facultyId : 0;
    $_SESSION['student_id'] =
        $studentId !== null ? (int)$studentId : 0;

    /*
     * Touch last_used_at without changing permissions.
     */
    $touch = mysqli_prepare(
        $conn,
        'UPDATE mobile_sessions SET last_used_at = NOW() WHERE id = ?'
    );

    if ($touch) {
        mysqli_stmt_bind_param(
            $touch,
            'i',
            $sessionId
        );
        mysqli_stmt_execute($touch);
        mysqli_stmt_close($touch);
    }
}

mobileAuthenticate($conn);

/*
 * Refresh the exact variables used by chat(4).php after mobile
 * authentication. This is what makes the selected role actually visible
 * to the website assistant logic.
 */
$chatUserRole = strtolower(
    trim((string)($_SESSION['role'] ?? ''))
);
$chatUserId = (int)($_SESSION['user_id'] ?? 0);
$chatFacultyId = (int)($_SESSION['faculty_id'] ?? 0);
$chatStudentId = (int)($_SESSION['student_id'] ?? 0);


/*
 * ============================================================
 * CHATBOT SYSTEM ACCESS LAYER
 * ============================================================
 * The chatbot is an operational interface to the same application,
 * with permissions based on the currently authenticated role.
 *
 * Admin:
 *   - timetable viewing / conflicts / statistics
 *   - timetable generation
 *   - timetable move / delete through the existing validated APIs
 *   - teacher request review
 *
 * Teacher:
 *   - own timetable / own requests
 *   - send timetable/availability requests to Admin
 *
 * Student:
 *   - academic/general chat
 *   - timetable access remains restricted to the existing app APIs
 *
 * Principal:
 *   - timetable viewing / conflicts / statistics
 *
 * Sensitive fields such as passwords are never exposed.
 * ============================================================
 */

function chatRoleAllows(string $action): bool
{
    global $chatUserRole;

    return match ($action) {
        'admin_manage' =>
            $chatUserRole === 'admin',

        'timetable_generate' =>
            in_array(
                $chatUserRole,
                ['admin', 'principal'],
                true
            ),

        'timetable_view' =>
            in_array(
                $chatUserRole,
                ['admin', 'principal', 'teacher', 'student'],
                true
            ),

        default =>
            false
    };
}

function chatLocalDateFromMessage(string $message): ?string
{
    $text = strtolower($message);

    $today = new DateTimeImmutable(
        'today',
        new DateTimeZone('Asia/Kolkata')
    );

    if (preg_match('/\bday after tomorrow\b/i', $text)) {
        return $today->modify('+2 days')->format('Y-m-d');
    }

    if (preg_match('/\btomorrow\b/i', $text)) {
        return $today->modify('+1 day')->format('Y-m-d');
    }

    if (preg_match('/\btoday\b/i', $text)) {
        return $today->format('Y-m-d');
    }

    if (preg_match(
        '/\b(0?[1-9]|[12][0-9]|3[01])[-\/.](0?[1-9]|1[0-2])[-\/.](20[0-9]{2})\b/',
        $message,
        $m
    )) {
        $dateString = sprintf(
            '%04d-%02d-%02d',
            (int)$m[3],
            (int)$m[2],
            (int)$m[1]
        );

        $date = DateTimeImmutable::createFromFormat(
            'Y-m-d',
            $dateString
        );

        if ($date && $date->format('Y-m-d') === $dateString) {
            return $dateString;
        }
    }

    if (preg_match(
        '/\b(20[0-9]{2})[-\/](0?[1-9]|1[0-2])[-\/](0?[1-9]|[12][0-9]|3[01])\b/',
        $message,
        $m
    )) {
        $dateString = sprintf(
            '%04d-%02d-%02d',
            (int)$m[1],
            (int)$m[2],
            (int)$m[3]
        );

        $date = DateTimeImmutable::createFromFormat(
            'Y-m-d',
            $dateString
        );

        if ($date && $date->format('Y-m-d') === $dateString) {
            return $dateString;
        }
    }

    return null;
}

function chatNumber(string $message): ?int
{
    if (preg_match('/\b(\d{1,2})\b/', $message, $m)) {
        $n = (int)$m[1];

        if ($n >= 1 && $n <= 10) {
            return $n;
        }
    }

    $words = [
        'one' => 1,
        'two' => 2,
        'three' => 3,
        'four' => 4,
        'five' => 5,
        'six' => 6,
        'seven' => 7,
        'eight' => 8,
        'nine' => 9,
        'ten' => 10
    ];

    foreach ($words as $word => $number) {
        if (preg_match('/\b' . preg_quote($word, '/') . '\b/i', $message)) {
            return $number;
        }
    }

    return null;
}

function chatRequestType(string $message): string
{
    $lower = strtolower($message);

    if (preg_match(
        '/\b(not available|unavailable|not able|cannot|can\'t|unable|leave|don\'t assign|dont assign|do not assign|no lecture|no lectures)\b/i',
        $lower
    )) {
        return 'unavailable';
    }

    if (preg_match('/\b(practical|practicals)\b/i', $lower)) {
        return 'practical_request';
    }

    if (preg_match('/\b(proxy|proxy lecture)\b/i', $lower)) {
        return 'proxy_request';
    }

    if (preg_match('/\b(class test|classtest)\b/i', $lower)) {
        return 'lecture_request';
    }

    if (preg_match(
        '/\b(move|shift|change|reschedule|schedule)\b/i',
        $lower
    )) {
        return 'schedule_change';
    }

    if (preg_match('/\b(lecture|lectures)\b/i', $lower)) {
        return 'lecture_request';
    }

    return 'general';
}

function chatLooksLikeTeacherRequest(string $message): bool
{
    $operational =
        preg_match(
            '/\b(not available|unavailable|not able|cannot|can\'t|unable|leave|don\'t assign|dont assign|do not assign|put|assign|schedule|reschedule|move|shift|practical|practicals|class test|classtest|proxy|lecture|lectures|request|note|tell admin|inform admin)\b/i',
            $message
        );

    $dateContext =
        preg_match(
            '/\b(today|tomorrow|day after tomorrow|monday|tuesday|wednesday|thursday|friday|saturday|sunday|20[0-9]{2}[-\/.])\b/i',
            $message
        );

    $timetableContext =
        preg_match(
            '/\b(fycs|sycs|tycs|fyit|syit|tyit|semester|sem|timetable|schedule|lecture|practical|admin)\b/i',
            $message
        );

    $explicitAdmin =
        preg_match(
            '/\b(tell|inform|message|send|submit|request)\s+(?:the\s+)?admin\b/i',
            $message
        );

    return (bool)(
        $operational
        &&
        ($dateContext || $timetableContext || $explicitAdmin)
    );
}

function chatDepartmentId(mysqli $conn, string $name): int
{
    if ($name === '') {
        return 0;
    }

    $stmt = mysqli_prepare(
        $conn,
        "SELECT department_id
         FROM departments
         WHERE LOWER(department_name) LIKE LOWER(CONCAT('%', ?, '%'))
         ORDER BY department_id
         LIMIT 1"
    );

    if (!$stmt) {
        return 0;
    }

    mysqli_stmt_bind_param($stmt, 's', $name);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_bind_result($stmt, $id);

    $found = mysqli_stmt_fetch($stmt);

    mysqli_stmt_close($stmt);

    return $found ? (int)$id : 0;
}

function chatSemesterId(mysqli $conn, string $semesterNumber): int
{
    if ($semesterNumber === '') {
        return 0;
    }

    $number = (int)$semesterNumber;

    $stmt = mysqli_prepare(
        $conn,
        "SELECT semester_id
         FROM semesters
         WHERE semester_number = ?
         ORDER BY semester_id
         LIMIT 1"
    );

    if (!$stmt) {
        return 0;
    }

    mysqli_stmt_bind_param($stmt, 'i', $number);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_bind_result($stmt, $id);

    $found = mysqli_stmt_fetch($stmt);

    mysqli_stmt_close($stmt);

    return $found ? (int)$id : 0;
}

function chatDivision(
    mysqli $conn,
    string $divisionName,
    int $departmentId = 0,
    int $semesterId = 0
): ?array {
    if ($divisionName === '') {
        return null;
    }

    $sql = "
        SELECT
            division_id,
            division_name,
            department_id,
            semester_id
        FROM divisions
        WHERE LOWER(division_name) = LOWER(?)
    ";

    $types = 's';
    $name = $divisionName;
    $params = [$name];

    if ($departmentId > 0) {
        $sql .= " AND department_id = ?";
        $types .= 'i';
        $params[] = $departmentId;
    }

    if ($semesterId > 0) {
        $sql .= " AND semester_id = ?";
        $types .= 'i';
        $params[] = $semesterId;
    }

    $sql .= " ORDER BY division_id LIMIT 1";

    $stmt = mysqli_prepare($conn, $sql);

    if (!$stmt) {
        return null;
    }

    if (count($params) === 1) {
        mysqli_stmt_bind_param($stmt, 's', $params[0]);
    } elseif (count($params) === 2) {
        mysqli_stmt_bind_param($stmt, 'si', $params[0], $params[1]);
    } else {
        mysqli_stmt_bind_param(
            $stmt,
            'sii',
            $params[0],
            $params[1],
            $params[2]
        );
    }

    mysqli_stmt_execute($stmt);

    mysqli_stmt_bind_result(
        $stmt,
        $divisionId,
        $dbDivisionName,
        $dbDepartmentId,
        $dbSemesterId
    );

    $found = mysqli_stmt_fetch($stmt);

    mysqli_stmt_close($stmt);

    if (!$found) {
        return null;
    }

    return [
        'division_id' => (int)$divisionId,
        'division_name' => (string)$dbDivisionName,
        'department_id' => (int)$dbDepartmentId,
        'semester_id' => (int)$dbSemesterId
    ];
}

function chatDetectedDivision(string $message): string
{
    if (preg_match(
        '/\b(FYCS|SYCS|TYCS|FYIT|SYIT|TYIT)\b/i',
        $message,
        $m
    )) {
        return strtoupper($m[1]);
    }

    return '';
}

function chatDetectedSemester(string $message): string
{
    if (preg_match(
        '/\b(?:semester|sem)\s*([1-6])\b/i',
        $message,
        $m
    )) {
        return (string)$m[1];
    }

    return '';
}

function chatDetectedDepartment(string $message): string
{
    if (preg_match('/\bcomputer\s+science\b/i', $message)) {
        return 'computer science';
    }

    if (preg_match('/\binformation\s+technology\b/i', $message)) {
        return 'information technology';
    }

    return '';
}

function chatPreferredSlot(string $message): ?string
{
    if (preg_match(
        '/\b(?:slot|period|lecture\s*slot)\s*(\d{1,2})\b/i',
        $message,
        $m
    )) {
        return 'Slot ' . (int)$m[1];
    }

    return null;
}

function chatSubmitTeacherRequest(
    mysqli $conn,
    string $message
): array {
    global $chatUserRole, $chatUserId, $chatFacultyId;

    if ($chatUserRole !== 'teacher') {
        return ['handled' => false];
    }

    if (!chatLooksLikeTeacherRequest($message)) {
        return ['handled' => false];
    }

    if ($chatUserId <= 0 || $chatFacultyId <= 0) {
        return [
            'handled' => true,
            'success' => false,
            'message' =>
                "I could not identify your linked faculty account.\n\n" .
                "Please ask an Admin to link your Teacher account to a faculty member."
        ];
    }

    $requestType = chatRequestType($message);
    $requestDate = chatLocalDateFromMessage($message);
    $departmentName = chatDetectedDepartment($message);
    $semesterNumber = chatDetectedSemester($message);
    $divisionName = chatDetectedDivision($message);
    $preferredSlot = chatPreferredSlot($message);
    $requestedCount = null;

    if (
        $requestType === 'practical_request'
        ||
        $requestType === 'lecture_request'
    ) {
        $requestedCount = chatNumber($message);

        if (
            $requestedCount === null
            &&
            preg_match('/\b(class test|classtest)\b/i', $message)
        ) {
            $requestedCount = 1;
        }
    }

    /*
     * Scheduling requests need a date. General notes can be date-less.
     */
    if (
        in_array(
            $requestType,
            [
                'unavailable',
                'practical_request',
                'lecture_request',
                'schedule_change',
                'proxy_request'
            ],
            true
        )
        &&
        $requestDate === null
    ) {
        return [
            'handled' => true,
            'success' => true,
            'message' =>
                "I can send this to the Admin.\n\n" .
                "Please tell me the **date**.\n\n" .
                "Example: **tomorrow** or **20-09-2026**."
        ];
    }

    $departmentId =
        chatDepartmentId(
            $conn,
            $departmentName
        );

    $semesterId =
        chatSemesterId(
            $conn,
            $semesterNumber
        );

    $division = chatDivision(
        $conn,
        $divisionName,
        $departmentId,
        $semesterId
    );

    /*
     * When the division is found, use the database's actual
     * department/semester mapping.
     */
    if ($division) {
        $departmentId =
            (int)$division['department_id'];

        $semesterId =
            (int)$division['semester_id'];
    }

    if (
        $divisionName !== ''
        &&
        !$division
        &&
        in_array(
            $requestType,
            ['practical_request', 'lecture_request'],
            true
        )
    ) {
        return [
            'handled' => true,
            'success' => true,
            'message' =>
                "I could not find the division **{$divisionName}** in the database.\n\n" .
                "Please check the division name and try again."
        ];
    }

    if (!tableExists($conn, 'faculty_requests')) {
        return [
            'handled' => true,
            'success' => false,
            'message' =>
                'The teacher request table is not available.'
        ];
    }

    /*
     * Avoid duplicate requests created by double-clicks or repeated sends.
     */
    $dateValue = $requestDate ?? '';

    $duplicateStmt = mysqli_prepare(
        $conn,
        "SELECT request_id
         FROM faculty_requests
         WHERE faculty_id = ?
           AND request_type = ?
           AND request_date = NULLIF(?, '')
           AND message = ?
           AND created_at >= (NOW() - INTERVAL 5 MINUTE)
         ORDER BY request_id DESC
         LIMIT 1"
    );

    if ($duplicateStmt) {

        mysqli_stmt_bind_param(
            $duplicateStmt,
            'isss',
            $chatFacultyId,
            $requestType,
            $dateValue,
            $message
        );

        mysqli_stmt_execute($duplicateStmt);
        mysqli_stmt_bind_result($duplicateStmt, $existingId);

        $isDuplicate =
            mysqli_stmt_fetch($duplicateStmt);

        mysqli_stmt_close($duplicateStmt);

        if ($isDuplicate) {

            return [
                'handled' => true,
                'success' => true,
                'message' =>
                    "ℹ️ This request was already sent to the Admin.\n\n" .
                    "**Status:** Pending\n" .
                    "**Request ID:** #" . (int)$existingId
            ];
        }
    }

    $departmentBind = $departmentId > 0
        ? $departmentId
        : 0;

    $semesterBind = $semesterId > 0
        ? $semesterId
        : 0;

    $divisionBind = $division
        ? (int)$division['division_id']
        : 0;

    $countBind = $requestedCount ?? 0;

    $stmt = mysqli_prepare(
        $conn,
        "INSERT INTO faculty_requests
        (
            user_id,
            faculty_id,
            department_id,
            semester_id,
            division_id,
            request_type,
            request_date,
            preferred_slot,
            requested_count,
            message,
            status
        )
        VALUES
        (
            ?,
            ?,
            NULLIF(?, 0),
            NULLIF(?, 0),
            NULLIF(?, 0),
            ?,
            NULLIF(?, ''),
            ?,
            NULLIF(?, 0),
            ?,
            'pending'
        )"
    );

    if (!$stmt) {
        return [
            'handled' => true,
            'success' => false,
            'message' =>
                'I could not prepare the request. Please try again.'
        ];
    }

    /*
     * Use an empty string when there is no preferred slot.
     * The database column accepts NULL, so the SQL converts it.
     */
    $slotBind = $preferredSlot ?? '';

    mysqli_stmt_bind_param(
        $stmt,
        'iiiiisssis',
        $chatUserId,
        $chatFacultyId,
        $departmentBind,
        $semesterBind,
        $divisionBind,
        $requestType,
        $dateValue,
        $slotBind,
        $countBind,
        $message
    );

    if (!mysqli_stmt_execute($stmt)) {
        $error = mysqli_stmt_error($stmt);
        mysqli_stmt_close($stmt);

        error_log(
            'Teacher chatbot request error: ' .
            $error
        );

        return [
            'handled' => true,
            'success' => false,
            'message' =>
                'I could not send the request to Admin.'
        ];
    }

    $requestId = mysqli_insert_id($conn);

    mysqli_stmt_close($stmt);

    $typeLabel = match ($requestType) {
        'unavailable' => 'Unavailable',
        'practical_request' => 'Practical Request',
        'lecture_request' => 'Lecture Request',
        'schedule_change' => 'Schedule Change',
        'proxy_request' => 'Proxy Request',
        default => 'General Note'
    };

    $lines = [
        "✅ **Request sent to Admin**",
        "",
        "**Type:** {$typeLabel}",
        "**Status:** Pending",
        "**Request ID:** #{$requestId}"
    ];

    if ($requestDate !== null) {
        $lines[] =
            "**Date:** " .
            date('d M Y', strtotime($requestDate));
    }

    if ($division) {
        $lines[] =
            "**Division:** " .
            $division['division_name'];
    }

    if ($requestedCount !== null) {
        $lines[] =
            "**Sessions:** " .
            $requestedCount;
    }

    if ($preferredSlot !== null) {
        $lines[] =
            "**Preferred Slot:** " .
            $preferredSlot;
    }

    $lines[] = "";
    $lines[] =
        "The Admin can now review this request from the notification bell.";
    $lines[] =
        "The timetable will **not** be changed automatically until the Admin reviews it.";

    return [
        'handled' => true,
        'success' => true,
        'message' => implode("\n", $lines)
    ];
}

function chatShowMyTimetable(
    mysqli $conn,
    string $message
): ?array {
    global $chatUserRole, $chatFacultyId;

    if ($chatUserRole !== 'teacher' || $chatFacultyId <= 0) {
        return null;
    }

    if (!preg_match(
        '/\b(my timetable|my schedule|my lectures|my classes|when is my lecture|when are my lectures)\b/i',
        $message
    )) {
        return null;
    }

    $rows = [];

    $stmt = mysqli_prepare(
        $conn,
        "SELECT
            t.day,
            t.lecture_slot,
            s.subject_name,
            t.type,
            d.division_name,
            c.room_no,
            l.lab_no
         FROM timetable t
         LEFT JOIN subjects s
            ON s.subject_id = t.subject_id
         LEFT JOIN divisions d
            ON d.division_id = t.division_id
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
                'Saturday',
                'Sunday'
            ),
            t.lecture_slot
         LIMIT 100"
    );

    if (!$stmt) {
        return [
            'success' => false,
            'message' => 'I could not load your timetable.'
        ];
    }

    mysqli_stmt_bind_param(
        $stmt,
        'i',
        $chatFacultyId
    );

    if (!mysqli_stmt_execute($stmt)) {
        mysqli_stmt_close($stmt);

        return [
            'success' => false,
            'message' => 'I could not load your timetable.'
        ];
    }

    mysqli_stmt_bind_result(
        $stmt,
        $day,
        $lectureSlot,
        $subjectName,
        $type,
        $divisionName,
        $roomNo,
        $labNo
    );

    while (mysqli_stmt_fetch($stmt)) {
        $rows[] = [
            'day' => $day,
            'lecture_slot' => $lectureSlot,
            'subject_name' => $subjectName,
            'type' => $type,
            'division_name' => $divisionName,
            'room_no' => $roomNo,
            'lab_no' => $labNo
        ];
    }

    mysqli_stmt_close($stmt);

    if (!$rows) {
        return [
            'success' => true,
            'message' =>
                "### My Timetable\n\n" .
                "No timetable entries are currently assigned to your faculty account."
        ];
    }

    $lines = [
        "### My Timetable",
        "",
        "| Day | Slot | Subject | Type | Division | Room/Lab |",
        "|---|---:|---|---|---|---|"
    ];

    foreach ($rows as $row) {

        $resource =
            !empty($row['lab_no'])
            ? 'Lab ' . $row['lab_no']
            : (
                !empty($row['room_no'])
                ? 'Room ' . $row['room_no']
                : '—'
            );

        $lines[] =
            '| ' .
            ($row['day'] ?? '—') . ' | ' .
            (int)($row['lecture_slot'] ?? 0) . ' | ' .
            ($row['subject_name'] ?? '—') . ' | ' .
            ($row['type'] ?? '—') . ' | ' .
            ($row['division_name'] ?? '—') . ' | ' .
            $resource .
            ' |';
    }

    return [
        'success' => true,
        'message' => implode("\n", $lines)
    ];
}

function chatShowMyRequests(
    mysqli $conn,
    string $message
): ?array {
    global $chatUserRole, $chatFacultyId;

    if ($chatUserRole !== 'teacher' || $chatFacultyId <= 0) {
        return null;
    }

    if (!preg_match(
        '/\b(my requests|my notes|my requests to admin|request status)\b/i',
        $message
    )) {
        return null;
    }

    $rows = [];

    $stmt = mysqli_prepare(
        $conn,
        "SELECT
            request_id,
            request_type,
            request_date,
            preferred_slot,
            requested_count,
            message,
            status,
            admin_response,
            created_at
         FROM faculty_requests
         WHERE faculty_id = ?
         ORDER BY created_at DESC
         LIMIT 30"
    );

    if (!$stmt) {
        return [
            'success' => false,
            'message' => 'I could not load your requests.'
        ];
    }

    mysqli_stmt_bind_param(
        $stmt,
        'i',
        $chatFacultyId
    );

    if (!mysqli_stmt_execute($stmt)) {
        mysqli_stmt_close($stmt);

        return [
            'success' => false,
            'message' => 'I could not load your requests.'
        ];
    }

    mysqli_stmt_bind_result(
        $stmt,
        $requestId,
        $requestType,
        $requestDate,
        $preferredSlot,
        $requestedCount,
        $requestMessage,
        $status,
        $adminResponse,
        $createdAt
    );

    while (mysqli_stmt_fetch($stmt)) {
        $rows[] = [
            'request_id' => $requestId,
            'request_type' => $requestType,
            'request_date' => $requestDate,
            'preferred_slot' => $preferredSlot,
            'requested_count' => $requestedCount,
            'message' => $requestMessage,
            'status' => $status,
            'admin_response' => $adminResponse,
            'created_at' => $createdAt
        ];
    }

    mysqli_stmt_close($stmt);

    if (!$rows) {
        return [
            'success' => true,
            'message' =>
                "### My Requests\n\nYou have no requests stored in the system."
        ];
    }

    $lines = [
        "### My Requests",
        ""
    ];

    foreach ($rows as $row) {

        $type = ucfirst(
            str_replace(
                '_',
                ' ',
                (string)$row['request_type']
            )
        );

        $lines[] =
            "**#{$row['request_id']} — {$type} — " .
            ucfirst((string)$row['status']) . "**";

        if (!empty($row['request_date'])) {
            $lines[] =
                "Date: " .
                date(
                    'd M Y',
                    strtotime((string)$row['request_date'])
                );
        }

        if (!empty($row['requested_count'])) {
            $lines[] =
                "Sessions: " .
                (int)$row['requested_count'];
        }

        $lines[] =
            "> " .
            str_replace(
                "\n",
                " ",
                (string)$row['message']
            );

        if (!empty($row['admin_response'])) {
            $lines[] =
                "Admin: " .
                str_replace(
                    "\n",
                    " ",
                    (string)$row['admin_response']
                );
        }

        $lines[] = "";
    }

    return [
        'success' => true,
        'message' => implode("\n", $lines)
    ];
}



/*
 * ============================================================
 * DIRECT TIMETABLE VIEW
 * ============================================================
 * For operational timetable viewing, avoid asking Gemini to decide
 * whether a department is needed. The application queries MySQL
 * directly and returns the real timetable.
 *
 * Principal/Admin:
 *   "Show me the timetable created till now" -> all timetable rows.
 *
 * Principal/Admin with filters:
 *   "Show Computer Science Semester 1 timetable"
 *   "Show Information Technology Semester 3 timetable"
 *
 * This also makes timetable viewing significantly faster because
 * no Gemini round-trip is required just to display database rows.
 * ============================================================
 */
function chatDirectTimetableView(
    mysqli $conn,
    string $message,
    string $role
): ?array {
    if (
        !in_array(
            $role,
            ['admin', 'principal'],
            true
        )
    ) {
        return null;
    }

    $looksLikeView =
        preg_match(
            '/\b(show|display|view|see|get|give|tell)\b.*\b(timetable|schedule)\b/i',
            $message
        )
        ||
        preg_match(
            '/\b(timetable|schedule)\b.*\b(created|generated|available|current|now)\b/i',
            $message
        );

    /*
     * A Principal/Admin answering with just a department name after a
     * previous "which department?" prompt should still be interpreted
     * as a timetable view request.
     */
    $departmentName = '';

    if (preg_match(
        '/\b(computer\s+science)\b/i',
        $message
    )) {
        $departmentName = 'computer science';
    } elseif (preg_match(
        '/\b(information\s+technology)\b/i',
        $message
    )) {
        $departmentName = 'information technology';
    }

    $isJustDepartment =
        $departmentName !== ''
        &&
        !preg_match(
            '/\b(generate|create|make|conflict|conflicts|clash|clashes|attendance|request|move|shift|delete|remove)\b/i',
            $message
        );

    if (!$looksLikeView && !$isJustDepartment) {
        return null;
    }

    /*
     * Extract semester when supplied.
     */
    $semesterNumber = '';

    if (preg_match(
        '/\b(?:semester|sem)\s*([1-6])\b/i',
        $message,
        $m
    )) {
        $semesterNumber = (string)$m[1];
    }

    /*
     * Build a safe query with optional department + semester filters.
     */
    $where = [];
    $params = [];
    $types = '';

    if ($departmentName !== '') {
        $where[] =
            "LOWER(dep.department_name) LIKE LOWER(?)";
        $params[] = '%' . $departmentName . '%';
        $types .= 's';
    }

    if ($semesterNumber !== '') {
        $where[] =
            "sem.semester_number = ?";
        $params[] = (int)$semesterNumber;
        $types .= 'i';
    }

    $sql = "
        SELECT
            t.day,
            t.lecture_slot,
            s.subject_name,
            t.type,
            f.name AS faculty_name,
            dep.department_name,
            sem.semester_number,
            d.division_name,
            c.room_no,
            l.lab_no
        FROM timetable t
        LEFT JOIN subjects s
            ON s.subject_id = t.subject_id
        LEFT JOIN faculty f
            ON f.faculty_id = t.faculty_id
        LEFT JOIN departments dep
            ON dep.department_id = t.department_id
        LEFT JOIN semesters sem
            ON sem.semester_id = t.semester_id
        LEFT JOIN divisions d
            ON d.division_id = t.division_id
        LEFT JOIN classrooms c
            ON c.room_id = t.classroom_id
        LEFT JOIN laboratories l
            ON l.lab_id = t.lab_id
    ";

    if ($where) {
        $sql .= " WHERE " . implode(" AND ", $where);
    }

    $sql .= "
        ORDER BY
            dep.department_name,
            sem.semester_number,
            d.division_name,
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
        LIMIT 300
    ";

    $stmt = mysqli_prepare($conn, $sql);

    if (!$stmt) {
        return [
            'success' => false,
            'message' =>
                'I could not load the timetable from the database.'
        ];
    }

    if ($params) {
        mysqli_stmt_bind_param(
            $stmt,
            $types,
            ...$params
        );
    }

    if (!mysqli_stmt_execute($stmt)) {
        $error = mysqli_stmt_error($stmt);
        mysqli_stmt_close($stmt);

        error_log(
            'Direct timetable view error: ' .
            $error
        );

        return [
            'success' => false,
            'message' =>
                'I could not load the timetable from the database.'
        ];
    }

    mysqli_stmt_bind_result(
        $stmt,
        $day,
        $lectureSlot,
        $subjectName,
        $type,
        $facultyName,
        $departmentDbName,
        $semesterDbNumber,
        $divisionName,
        $roomNo,
        $labNo
    );

    $rows = [];

    while (mysqli_stmt_fetch($stmt)) {
        $rows[] = [
            'day' => (string)$day,
            'slot' => (int)$lectureSlot,
            'subject' => (string)($subjectName ?? '—'),
            'type' => (string)($type ?? '—'),
            'faculty' => (string)($facultyName ?? '—'),
            'department' => (string)($departmentDbName ?? '—'),
            'semester' => $semesterDbNumber !== null
                ? (string)$semesterDbNumber
                : '—',
            'division' => (string)($divisionName ?? '—'),
            'resource' =>
                !empty($labNo)
                ? 'Lab ' . $labNo
                : (
                    !empty($roomNo)
                    ? 'Room ' . $roomNo
                    : '—'
                )
        ];
    }

    mysqli_stmt_close($stmt);

    if (!$rows) {
        $scope = [];

        if ($departmentName !== '') {
            $scope[] =
                ucwords($departmentName);
        }

        if ($semesterNumber !== '') {
            $scope[] =
                'Semester ' . $semesterNumber;
        }

        $scopeText =
            $scope
            ? ' for ' . implode(' — ', $scope)
            : '';

        return [
            'success' => true,
            'message' =>
                "### Timetable\n\n" .
                "No timetable entries were found" .
                $scopeText . "."
        ];
    }

    /*
     * Grouping information for the heading.
     */
    $scopeParts = [];

    if ($departmentName !== '') {
        $scopeParts[] =
            ucwords($departmentName);
    } else {
        $scopeParts[] =
            'All Departments';
    }

    if ($semesterNumber !== '') {
        $scopeParts[] =
            'Semester ' . $semesterNumber;
    } else {
        $scopeParts[] =
            'All Semesters';
    }

    $lines = [
        "### Current Timetable",
        "",
        "**Scope:** " .
        implode(' • ', $scopeParts),
        "",
        "| Day | Slot | Subject | Type | Faculty | Division | Room/Lab |",
        "|---|---:|---|---|---|---|---|"
    ];

    foreach ($rows as $row) {
        $lines[] =
            "| " .
            $row['day'] .
            " | " .
            $row['slot'] .
            " | " .
            $row['subject'] .
            " | " .
            $row['type'] .
            " | " .
            $row['faculty'] .
            " | " .
            $row['division'] .
            " | " .
            $row['resource'] .
            " |";
    }

    $lines[] = "";
    $lines[] =
        "**Total entries shown:** " .
        count($rows);

    return [
        'success' => true,
        'message' => implode(
            "\n",
            $lines
        ),
        'entries' => $rows,
        'entry_count' => count($rows)
    ];
}

function chatPrincipalReport(
    mysqli $conn,
    string $message
): ?array {
    global $chatUserRole;

    if ($chatUserRole !== 'principal') {
        return null;
    }

    if (!tableExists($conn, 'faculty_attendance')) {
        if (preg_match(
            '/\b(attendance|absent|present|late|leave|faculty performance|teacher performance)\b/i',
            $message
        )) {
            return [
                'success' => false,
                'message' =>
                    "The faculty attendance module is not configured yet.\n\n" .
                    "Please ask the Admin to create the **faculty_attendance** table and start marking attendance."
            ];
        }

        return null;
    }

    $lower = strtolower($message);

    $isAttendanceQuery = preg_match(
        '/\b(attendance|absent|present|late|leave|attending|faculty performance|teacher performance|faculty report|teacher report)\b/i',
        $lower
    );

    if (!$isAttendanceQuery) {
        return null;
    }

    $today = new DateTimeImmutable(
        'today',
        new DateTimeZone('Asia/Kolkata')
    );

    /*
     * Date selection:
     * - today by default
     * - yesterday
     * - explicit dd-mm-yyyy / dd/mm/yyyy
     */
    $reportDate = null;

    if (preg_match('/\byesterday\b/i', $lower)) {
        $reportDate = $today->modify('-1 day')->format('Y-m-d');
    } elseif (preg_match('/\btoday\b/i', $lower)) {
        $reportDate = $today->format('Y-m-d');
    } elseif (preg_match(
        '/\b(0?[1-9]|[12][0-9]|3[01])[-\/.](0?[1-9]|1[0-2])[-\/.](20[0-9]{2})\b/',
        $message,
        $m
    )) {
        $candidate = sprintf(
            '%04d-%02d-%02d',
            (int)$m[3],
            (int)$m[2],
            (int)$m[1]
        );

        $date = DateTimeImmutable::createFromFormat(
            'Y-m-d',
            $candidate
        );

        if ($date && $date->format('Y-m-d') === $candidate) {
            $reportDate = $candidate;
        }
    }

    /*
     * "today / attending / absent / present" -> daily report.
     */
    $dailyQuery = $reportDate !== null;

    if (
        $dailyQuery &&
        !preg_match(
            '/\b(report|performance|overall|summary|statistics|statistics|attendance report)\b/i',
            $message
        )
    ) {
        $rows = [];

        $stmt = mysqli_prepare(
            $conn,
            "SELECT
                f.name AS faculty_name,
                COALESCE(fa.attendance_status, 'Not Marked') AS attendance_status,
                COALESCE(fa.notes, '') AS notes
             FROM faculty f
             LEFT JOIN faculty_attendance fa
                ON fa.faculty_id = f.faculty_id
               AND fa.attendance_date = ?
             ORDER BY f.name"
        );

        if (!$stmt) {
            return [
                'success' => false,
                'message' => 'I could not load faculty attendance.'
            ];
        }

        mysqli_stmt_bind_param(
            $stmt,
            's',
            $reportDate
        );

        mysqli_stmt_execute($stmt);

        mysqli_stmt_bind_result(
            $stmt,
            $facultyName,
            $attendanceStatus,
            $notes
        );

        while (mysqli_stmt_fetch($stmt)) {
            $rows[] = [
                'faculty_name' => (string)$facultyName,
                'attendance_status' => (string)$attendanceStatus,
                'notes' => (string)$notes
            ];
        }

        mysqli_stmt_close($stmt);

        $lines = [
            "### Faculty Attendance — " .
            date('d M Y', strtotime($reportDate)),
            "",
            "| Faculty | Status | Note |",
            "|---|---|---|"
        ];

        foreach ($rows as $row) {
            $note = trim($row['notes']);

            if (mb_strlen($note) > 60) {
                $note = mb_substr($note, 0, 60) . '…';
            }

            $lines[] =
                "| " .
                $row['faculty_name'] .
                " | " .
                $row['attendance_status'] .
                " | " .
                (
                    $note !== ''
                    ? $note
                    : '—'
                ) .
                " |";
        }

        if (!$rows) {
            $lines[] = "| — | No faculty records | — |";
        }

        $lines[] = "";
        $lines[] =
            "**Important:** “Not Marked” means there is no attendance record for that faculty member; it is not treated as absent.";

        return [
            'success' => true,
            'message' => implode("\n", $lines)
        ];
    }

    /*
     * Monthly / overall attendance report.
     */
    $month = $today->format('Y-m');

    if (preg_match('/\bthis month\b/i', $lower)) {
        $month = $today->format('Y-m');
    } elseif (preg_match('/\blast month\b/i', $lower)) {
        $month = $today->modify('-1 month')->format('Y-m');
    } elseif (preg_match(
        '/\b(20[0-9]{2})[-\/](0?[1-9]|1[0-2])\b/',
        $message,
        $m
    )) {
        $month = sprintf(
            '%04d-%02d',
            (int)$m[1],
            (int)$m[2]
        );
    }

    $monthObj = DateTime::createFromFormat(
        '!Y-m',
        $month
    );

    if (!$monthObj) {
        $monthObj = $today->modify('first day of this month');
    }

    $monthStart = $monthObj->format('Y-m-01');
    $monthEnd = $monthObj
        ->modify('last day of this month')
        ->format('Y-m-d');

    $rows = [];

    $stmt = mysqli_prepare(
        $conn,
        "SELECT
            f.name AS faculty_name,

            COALESCE(
                SUM(
                    CASE
                        WHEN fa.attendance_status = 'Present'
                        THEN 1 ELSE 0
                    END
                ),
                0
            ) AS present_days,

            COALESCE(
                SUM(
                    CASE
                        WHEN fa.attendance_status = 'Late'
                        THEN 1 ELSE 0
                    END
                ),
                0
            ) AS late_days,

            COALESCE(
                SUM(
                    CASE
                        WHEN fa.attendance_status = 'Absent'
                        THEN 1 ELSE 0
                    END
                ),
                0
            ) AS absent_days,

            COALESCE(
                SUM(
                    CASE
                        WHEN fa.attendance_status = 'Leave'
                        THEN 1 ELSE 0
                    END
                ),
                0
            ) AS leave_days,

            COUNT(fa.attendance_id) AS marked_days

         FROM faculty f

         LEFT JOIN faculty_attendance fa
            ON fa.faculty_id = f.faculty_id
           AND fa.attendance_date BETWEEN ? AND ?

         GROUP BY
            f.faculty_id,
            f.name

         ORDER BY
            f.name"
    );

    if (!$stmt) {
        return [
            'success' => false,
            'message' => 'I could not load the faculty attendance report.'
        ];
    }

    mysqli_stmt_bind_param(
        $stmt,
        'ss',
        $monthStart,
        $monthEnd
    );

    mysqli_stmt_execute($stmt);

    mysqli_stmt_bind_result(
        $stmt,
        $facultyName,
        $presentDays,
        $lateDays,
        $absentDays,
        $leaveDays,
        $markedDays
    );

    while (mysqli_stmt_fetch($stmt)) {

        $marked = (int)$markedDays;
        $attended =
            (int)$presentDays +
            (int)$lateDays;

        $rate = $marked > 0
            ? round(
                ($attended / $marked) * 100,
                1
            )
            : null;

        $rows[] = [
            'faculty_name' => (string)$facultyName,
            'present' => (int)$presentDays,
            'late' => (int)$lateDays,
            'absent' => (int)$absentDays,
            'leave' => (int)$leaveDays,
            'marked' => $marked,
            'rate' => $rate
        ];
    }

    mysqli_stmt_close($stmt);

    $totalPresent = 0;
    $totalLate = 0;
    $totalAbsent = 0;
    $totalLeave = 0;
    $totalMarked = 0;

    foreach ($rows as $row) {
        $totalPresent += $row['present'];
        $totalLate += $row['late'];
        $totalAbsent += $row['absent'];
        $totalLeave += $row['leave'];
        $totalMarked += $row['marked'];
    }

    $overallRate = $totalMarked > 0
        ? round(
            (
                ($totalPresent + $totalLate)
                / $totalMarked
            ) * 100,
            1
        )
        : null;

    $lines = [
        "### Faculty Attendance Report — " .
        $monthObj->format('F Y'),
        "",
        "**Overall marked attendance:** " .
        (
            $overallRate === null
            ? 'No attendance records'
            : $overallRate . '%'
        ),
        "",
        "- Present: **{$totalPresent}**",
        "- Late: **{$totalLate}**",
        "- Absent: **{$totalAbsent}**",
        "- Leave: **{$totalLeave}**",
        "- Total marked records: **{$totalMarked}**",
        "",
        "| Faculty | Present | Late | Absent | Leave | Marked | Attendance Rate |",
        "|---|---:|---:|---:|---:|---:|---:|"
    ];

    foreach ($rows as $row) {
        $rateText =
            $row['rate'] === null
            ? 'Not marked'
            : $row['rate'] . '%';

        $lines[] =
            "| " .
            $row['faculty_name'] .
            " | " .
            $row['present'] .
            " | " .
            $row['late'] .
            " | " .
            $row['absent'] .
            " | " .
            $row['leave'] .
            " | " .
            $row['marked'] .
            " | " .
            $rateText .
            " |";
    }

    $lines[] = "";
    $lines[] =
        "**Attendance rate:** (Present + Late) ÷ Marked Records × 100.";
    $lines[] =
        "**Note:** Attendance data is descriptive; this report does not assign a performance score or rank faculty.";

    return [
        'success' => true,
        'message' => implode("\n", $lines)
    ];
}

function chatAdminTeacherRequests(
    mysqli $conn,
    string $message
): ?array {
    global $chatUserRole;

    if ($chatUserRole !== 'admin') {
        return null;
    }

    /*
     * "pending teacher requests" / "teacher requests"
     */
    if (preg_match(
        '/\b(pending|show|list|view)?\s*teacher\s+requests?\b/i',
        $message
    )) {
        $rows = [];

        $result = mysqli_query(
            $conn,
            "SELECT
                fr.request_id,
                fr.request_type,
                fr.request_date,
                fr.requested_count,
                fr.message,
                fr.status,
                fr.created_at,
                f.name AS faculty_name
             FROM faculty_requests fr
             LEFT JOIN faculty f
                ON f.faculty_id = fr.faculty_id
             WHERE fr.status = 'pending'
             ORDER BY fr.created_at DESC
             LIMIT 30"
        );

        if ($result) {
            while ($row = mysqli_fetch_assoc($result)) {
                $rows[] = $row;
            }
        }

        if (!$rows) {
            return [
                'success' => true,
                'message' =>
                    "### Teacher Requests\n\n" .
                    "There are no pending teacher requests."
            ];
        }

        $lines = [
            "### Pending Teacher Requests",
            "",
            "| ID | Teacher | Type | Date | Sessions | Message |",
            "|---:|---|---|---|---:|---|"
        ];

        foreach ($rows as $row) {
            $messageText =
                preg_replace(
                    '/\s+/',
                    ' ',
                    (string)$row['message']
                );

            if (mb_strlen($messageText) > 70) {
                $messageText =
                    mb_substr($messageText, 0, 70) . '…';
            }

            $dateText =
                !empty($row['request_date'])
                ? date(
                    'd M Y',
                    strtotime((string)$row['request_date'])
                )
                : '—';

            $lines[] =
                '| ' .
                (int)$row['request_id'] . ' | ' .
                ($row['faculty_name'] ?? 'Teacher') . ' | ' .
                ucfirst(
                    str_replace(
                        '_',
                        ' ',
                        (string)$row['request_type']
                    )
                ) . ' | ' .
                $dateText . ' | ' .
                (
                    !empty($row['requested_count'])
                    ? (int)$row['requested_count']
                    : '—'
                ) . ' | ' .
                $messageText .
                ' |';
        }

        $lines[] = "";
        $lines[] =
            "Use **Approve request #ID**, **Reject request #ID**, or **Complete request #ID** to update a request.";

        return [
            'success' => true,
            'message' => implode("\n", $lines)
        ];
    }

    /*
     * Request status changes from the chatbot.
     */
    if (preg_match(
        '/\b(approve|reject|complete)\s+(?:teacher\s+)?request\s*#?\s*(\d+)\b/i',
        $message,
        $m
    )) {
        $action = strtolower($m[1]);
        $requestId = (int)$m[2];

        $status = match ($action) {
            'approve' => 'approved',
            'reject' => 'rejected',
            default => 'completed'
        };

        $stmt = mysqli_prepare(
            $conn,
            "UPDATE faculty_requests
             SET status = ?,
                 reviewed_by = ?,
                 reviewed_at = NOW()
             WHERE request_id = ?
             LIMIT 1"
        );

        if (!$stmt) {
            return [
                'success' => false,
                'message' => 'I could not prepare that request update.'
            ];
        }

        $adminId = (int)($_SESSION['user_id'] ?? 0);

        mysqli_stmt_bind_param(
            $stmt,
            'sii',
            $status,
            $adminId,
            $requestId
        );

        $ok = mysqli_stmt_execute($stmt);
        $affected = mysqli_stmt_affected_rows($stmt);

        mysqli_stmt_close($stmt);

        if (!$ok || $affected <= 0) {
            return [
                'success' => false,
                'message' =>
                    "I could not find or update teacher request **#{$requestId}**."
            ];
        }

        return [
            'success' => true,
            'message' =>
                "✅ Teacher request **#{$requestId}** is now **" .
                ucfirst($status) .
                "**."
        ];
    }

    return null;
}



/*
 * ============================================================
 * ROLE-AWARE CHAT COMMANDS
 * ============================================================
 */

/* Teacher: "my timetable", "my requests", or an operational note. */
$chatTeacherTimetable =
    chatShowMyTimetable(
        $conn,
        $message
    );

if (is_array($chatTeacherTimetable)) {
    sendJson(
        200,
        $chatTeacherTimetable
    );
}

$chatTeacherRequests =
    chatShowMyRequests(
        $conn,
        $message
    );

if (is_array($chatTeacherRequests)) {
    sendJson(
        200,
        $chatTeacherRequests
    );
}

$chatTeacherRequest =
    chatSubmitTeacherRequest(
        $conn,
        $message
    );

if (
    ($chatTeacherRequest['handled'] ?? false)
    === true
) {
    sendJson(
        200,
        [
            'success' =>
                (bool)(
                    $chatTeacherRequest['success']
                    ?? false
                ),
            'message' =>
                (string)(
                    $chatTeacherRequest['message']
                    ?? 'Request processed.'
                )
        ]
    );
}

/* Direct timetable view for Admin/Principal. */
$chatDirectView =
    chatDirectTimetableView(
        $conn,
        $message,
        $chatUserRole
    );

if (is_array($chatDirectView)) {
    sendJson(
        200,
        $chatDirectView
    );
}

/* Principal: deterministic attendance/status reports. */

$chatPrincipalReport =
    chatPrincipalReport(
        $conn,
        $message
    );

if (is_array($chatPrincipalReport)) {
    sendJson(
        200,
        $chatPrincipalReport
    );
}

/* Admin: teacher request inbox/status operations. */
$chatAdminRequests =
    chatAdminTeacherRequests(
        $conn,
        $message
    );

if (is_array($chatAdminRequests)) {
    sendJson(
        200,
        $chatAdminRequests
    );
}

/*
 * ============================================================
 * EARLY AI TIMETABLE MODIFICATION ROUTER
 * ============================================================
 *
 * This runs BEFORE normal timetable/Gemini routing.
 * Explicit move/delete requests are handled by the PHP timetable
 * layer first. Gemini is used only for normal natural-language
 * responses, never as the gate for a database modification preview.
 */
$earlyModificationMessage = $message;
$earlyIsConfirmation = in_array(
    strtolower(trim($earlyModificationMessage)),
    ['yes','yes please','confirm','confirmed','do it','apply it','apply','go ahead','okay','ok'],
    true
);

$chatLooksLikeTimetableMutation =
    preg_match(
        '/\b(move|shift|reschedule|delete|remove)\b.*\b(timetable|schedule|lecture|class|practical)\b/i',
        $message
    )
    ||
    preg_match(
        '/\b(change|modify|update)\b.*\b(timetable|schedule|lecture|class|practical|room|lab)\b/i',
        $message
    );

if (
    ($earlyIsConfirmation || $chatLooksLikeTimetableMutation)
    &&
    $chatUserRole !== 'admin'
) {
    /*
     * Teachers can ask for a schedule change through the request
     * workflow, but they cannot directly mutate the live timetable.
     */
    if ($chatUserRole === 'teacher') {
        sendJson(200, [
            'success' => true,
            'message' =>
                "I can help you submit this as a **request to Admin**, " .
                "but only an Admin can directly change or delete the live timetable."
        ]);
    }

    if ($earlyIsConfirmation && empty($_SESSION['ai_timetable_pending'])) {
        sendJson(200, [
            'success' => true,
            'message' =>
                "There is no pending timetable change waiting for your confirmation."
        ]);
    }

    sendJson(403, [
        'success' => false,
        'message' =>
            "Only an **Admin** can directly modify the live timetable."
    ]);
}

if ($earlyIsConfirmation && !empty($_SESSION['ai_timetable_pending'])) {
    $pending = $_SESSION['ai_timetable_pending'];

    if (($pending['action'] ?? '') === 'update') {
        unset($_SESSION['ai_timetable_pending']);

        $apply = callTimetableModifyAI([
            'action' => 'apply_update',
            'timetable_id' => (int)$pending['timetable_id'],
            'day' => (string)$pending['day'],
            'lecture_slot' => (int)$pending['lecture_slot'],
            'resource_type' => (string)$pending['resource_type'],
            'resource_id' => (int)$pending['resource_id']
        ]);

        if (($apply['success'] ?? false) === true) {
            sendJson(200, [
                'success' => true,
                'message' => "### ✅ Timetable Updated\n\n" .
                    ($apply['message'] ?? 'The timetable entry was updated successfully.')
            ]);
        }

        sendJson(200, [
            'success' => false,
            'message' => "### ❌ Update Failed\n\n" .
                ($apply['message'] ?? 'The existing timetable validation rejected the change.')
        ]);
    }

    if (($pending['action'] ?? '') === 'delete') {
        unset($_SESSION['ai_timetable_pending']);

        $apply = callTimetableModifyAI([
            'action' => 'apply_delete',
            'timetable_id' => (int)$pending['timetable_id']
        ]);

        if (($apply['success'] ?? false) === true) {
            sendJson(200, [
                'success' => true,
                'message' => "### ✅ Timetable Entry Deleted\n\n" .
                    ($apply['message'] ?? 'The timetable entry was deleted successfully.')
            ]);
        }

        sendJson(200, [
            'success' => false,
            'message' => "### ❌ Delete Failed\n\n" .
                ($apply['message'] ?? 'The application rejected the deletion.')
        ]);
    }
}

if (!$earlyIsConfirmation && preg_match(
    '/\b(move|shift|reschedule)\b/i',
    $earlyModificationMessage
)) {
    $earlySubject = '';
    $earlyFromDay = '';
    $earlyFromSlot = 0;
    $earlyToDay = '';
    $earlyToSlot = 0;
    $earlyDepartment = '';
    $earlySemester = '';

    if (preg_match(
        '/\b(?:move|shift|reschedule)\b\s+(.+?)(?=\s+\bfrom\b|\s*$)/i',
        $earlyModificationMessage,
        $m
    )) {
        $earlySubject = trim($m[1], " \t\n\r\0\x0B.,");
    }

    if (preg_match(
        '/\bfrom\s+(Monday|Tuesday|Wednesday|Thursday|Friday|Saturday)\s*,?\s*(?:slot|period|lecture\s*slot)\s*(\d{1,2})\b/i',
        $earlyModificationMessage,
        $m
    )) {
        $earlyFromDay = ucfirst(strtolower($m[1]));
        $earlyFromSlot = (int)$m[2];
    }

    if (preg_match(
        '/\bto\s+(Monday|Tuesday|Wednesday|Thursday|Friday|Saturday)\s*,?\s*(?:slot|period|lecture\s*slot)\s*(\d{1,2})\b/i',
        $earlyModificationMessage,
        $m
    )) {
        $earlyToDay = ucfirst(strtolower($m[1]));
        $earlyToSlot = (int)$m[2];
    }

    if (preg_match('/\b(?:semester|sem)\s*([1-6])\b/i', $earlyModificationMessage, $m)) {
        $earlySemester = (string)$m[1];
    }

    if (preg_match('/\b(computer\s+science)\b/i', $earlyModificationMessage, $m)) {
        $earlyDepartment = 'Computer Science';
    } elseif (preg_match('/\b(information\s+technology)\b/i', $earlyModificationMessage, $m)) {
        $earlyDepartment = 'Information Technology';
    }

    if ($earlySubject === '' || $earlyFromDay === '' || $earlyFromSlot <= 0 ||
        $earlyToDay === '' || $earlyToSlot <= 0 || $earlyDepartment === '' || $earlySemester === '') {
        sendJson(200, [
            'success' => true,
            'message' => "Please provide the subject, current day/slot, target day/slot, department and semester.\n\n" .
                "Example: **Move Statistical Method from Monday slot 1 to Tuesday slot 3 in Computer Science Semester 1.**"
        ]);
    }

    $earlyDeptRow = one(
        $conn,
        "SELECT department_id FROM departments
         WHERE LOWER(department_name) LIKE LOWER(CONCAT('%', ?, '%'))
         ORDER BY department_id LIMIT 1",
        [$earlyDepartment],
        's'
    );

    $earlyDeptId = (int)($earlyDeptRow['department_id'] ?? 0);

    if ($earlyDeptId <= 0) {
        sendJson(200, [
            'success' => false,
            'message' => "I could not find the **{$earlyDepartment}** department in the database."
        ]);
    }

    $earlyPreview = callTimetableModifyAI([
        'action' => 'preview_move',
        'department_ids' => [$earlyDeptId],
        'semester_number' => $earlySemester,
        'subject_name' => $earlySubject,
        'from_day' => $earlyFromDay,
        'from_slot' => $earlyFromSlot,
        'to_day' => $earlyToDay,
        'to_slot' => $earlyToSlot
    ]);

    if (($earlyPreview['success'] ?? false) !== true) {
        sendJson(200, [
            'success' => false,
            'message' => "### ❌ Could Not Prepare Change\n\n" .
                ($earlyPreview['message'] ?? 'The timetable entry could not be found.')
        ]);
    }

    if (!empty($earlyPreview['ambiguous'])) {
        $items = [];
        foreach (($earlyPreview['matches'] ?? []) as $m) {
            $items[] = '- **' . ($m['subject_name'] ?? 'Subject') . '** — ' .
                ($m['day'] ?? '') . ' Slot ' . ($m['lecture_slot'] ?? '') .
                ' — ' . ($m['division_name'] ?? 'Division');
        }

        sendJson(200, [
            'success' => true,
            'message' => "### More Than One Matching Entry\n\n" .
                "Please specify the **division**:\n\n" . implode("\n", $items)
        ]);
    }

    if (!($earlyPreview['can_apply'] ?? false)) {
        sendJson(200, [
            'success' => true,
            'message' => "### ⚠️ Change Cannot Be Applied\n\n" .
                ($earlyPreview['conflict'] ?? 'The requested target slot has a conflict.')
        ]);
    }

    $entry = $earlyPreview['entry'] ?? [];
    $proposed = $earlyPreview['proposed'] ?? [];

    $currentResource = ($entry['lab_no'] ?? '') !== ''
        ? 'Lab ' . $entry['lab_no']
        : (($entry['room_no'] ?? '') !== '' ? 'Room ' . $entry['room_no'] : 'Unassigned');

    $_SESSION['ai_timetable_pending'] = [
        'action' => 'update',
        'timetable_id' => (int)($entry['timetable_id'] ?? 0),
        'day' => (string)($proposed['day'] ?? ''),
        'lecture_slot' => (int)($proposed['lecture_slot'] ?? 0),
        'resource_type' => (string)($proposed['resource_type'] ?? 'classroom'),
        'resource_id' => (int)(
            ($proposed['resource_type'] ?? '') === 'laboratory'
            ? ($proposed['lab_id'] ?? 0)
            : ($proposed['classroom_id'] ?? 0)
        )
    ];

    sendJson(200, [
        'success' => true,
        'message' => "### ⚠️ Confirm Timetable Change\n\n" .
            "**Subject:** " . ($entry['subject_name'] ?? $earlySubject) . "\n" .
            "**Faculty:** " . ($entry['faculty_name'] ?? 'Unassigned') . "\n" .
            "**Division:** " . ($entry['division_name'] ?? 'N/A') . "\n\n" .
            "**Current:** " . ($entry['day'] ?? '') . " — Slot " . ($entry['lecture_slot'] ?? '') .
                " — {$currentResource}\n" .
            "**Proposed:** " . ($proposed['day'] ?? '') . " — Slot " .
                ($proposed['lecture_slot'] ?? '') . " — {$currentResource}\n\n" .
            "The application checked the requested target and found no conflict.\n\n" .
            "**The database has NOT been changed yet.**\n\n" .
            "Reply **Yes** to apply this change."
    ]);
}


/*
 * ============================================================
 * TIMETABLE AI COMMAND DETECTION
 * ============================================================
 */

$lowerMessage =
    strtolower($message);


/*
 * Department IDs can be supplied later from the UI.
 *
 * For now, if no department is explicitly selected,
 * the assistant can ask the user.
 */

$aiDepartmentIds =
    array_values(
        array_filter(
            array_map(
                'intval',
                $data['department_ids'] ?? []
            ),
            fn($v) => $v > 0
        )
    );


/*
 * Detect semester.
 *
 * Examples:
 *   Semester 1
 *   Sem 1
 *   sem 1
 */

$detectedSemester = '';

if (
    preg_match(
        '/(?:semester|sem)\s*([1-6])\b/i',
        $message,
        $m
    )
) {
    $detectedSemester =
        (string)$m[1];
}


/*
 * Detect day.
 */

$detectedDay = '';

foreach (
    [
        'Monday',
        'Tuesday',
        'Wednesday',
        'Thursday',
        'Friday',
        'Saturday'
    ]
    as $dayName
) {

    if (
        stripos(
            $message,
            $dayName
        ) !== false
    ) {
        $detectedDay =
            $dayName;

        break;
    }
}


/*
 * ============================================================
 * AI TIMETABLE MODIFICATION
 * ============================================================
 */
$modification = parseTimetableModification($message);

/*
 * A confirmation only acts on a pending change created by this
 * assistant session. It never deletes/updates anything by itself.
 */
if ($modification['is_confirmation'] && !empty($_SESSION['ai_timetable_pending'])) {
    $pending = $_SESSION['ai_timetable_pending'];
    unset($_SESSION['ai_timetable_pending']);

    if (($pending['action'] ?? '') === 'update') {
        $apply = callTimetableModifyAI([
            'action' => 'apply_update',
            'timetable_id' => (int)$pending['timetable_id'],
            'day' => $pending['day'],
            'lecture_slot' => (int)$pending['lecture_slot'],
            'resource_type' => $pending['resource_type'],
            'resource_id' => (int)$pending['resource_id']
        ]);

        if (!($apply['success'] ?? false)) {
            sendJson(200, [
                'success' => false,
                'message' => '❌ I could not apply the timetable change.\n\n' .
                    ($apply['message'] ?? 'The existing timetable validation rejected the change.')
            ]);
        }

        $entryId = (int)$pending['timetable_id'];
        sendJson(200, [
            'success' => true,
            'message' => "### ✅ Timetable Updated\n\n" .
                ($apply['message'] ?? 'The timetable entry was updated successfully.') .
                "\n\n**Timetable entry ID:** {$entryId}"
        ]);
    } elseif (($pending['action'] ?? '') === 'delete') {
        $apply = callTimetableModifyAI([
            'action' => 'apply_delete',
            'timetable_id' => (int)$pending['timetable_id']
        ]);

        if (!($apply['success'] ?? false)) {
            sendJson(200, [
                'success' => false,
                'message' => '❌ I could not delete the timetable entry.\n\n' .
                    ($apply['message'] ?? 'The application rejected the deletion.')
            ]);
        }

        $entryId = (int)$pending['timetable_id'];
        sendJson(200, [
            'success' => true,
            'message' => "### ✅ Timetable Entry Deleted\n\n" .
                ($apply['message'] ?? 'The timetable entry was deleted successfully.') .
                "\n\n**Deleted timetable entry ID:** {$entryId}"
        ]);
    } else {
        sendJson(200, [
            'success' => true,
            'message' => 'There is no pending timetable change waiting for confirmation.'
        ]);
    }
} elseif ($modification['is_modification']) {
    /*
     * For now, support explicit move/reschedule and resource-change requests.
     * If the target slot is missing, ask the user rather than guessing.
     */
    if ($modification['subject_name'] === '') {
        sendJson(200, [
            'success' => true,
            'message' => "Which subject should I modify?\n\nExample: **Move Statistical Method from Monday slot 1 to Tuesday slot 3.**"
        ]);
    }

    $departmentName = '';
    if (preg_match('/\bcomputer\s+science\b/i', $message)) {
        $departmentName = 'Computer Science';
    } elseif (preg_match('/\binformation\s+technology\b/i', $message)) {
        $departmentName = 'Information Technology';
    }

    if (!$aiDepartmentIds && $departmentName !== '') {
        $row = one($conn,
            "SELECT department_id FROM departments
             WHERE LOWER(department_name) LIKE LOWER(CONCAT('%', ?, '%'))
             ORDER BY department_id LIMIT 1",
            [$departmentName], 's'
        );
        if ($row) $aiDepartmentIds[] = (int)$row['department_id'];
    }

    if (!$aiDepartmentIds) {
        sendJson(200, [
            'success' => true,
            'message' => "Which department should I modify?\n\nExample: **Move Statistical Method from Monday slot 1 to Tuesday slot 3 in Computer Science Semester 1.**"
        ]);
    }

    if ($detectedSemester === '') {
        sendJson(200, [
            'success' => true,
            'message' => "Which semester should I modify? Please specify it, for example **Semester 1**."
        ]);
    }

    if ($modification['from_day'] === '' || $modification['from_slot'] <= 0) {
        sendJson(200, [
            'success' => true,
            'message' => "Please specify the current day and slot.\n\nExample: **Move Statistical Method from Monday slot 1 to Tuesday slot 3.**"
        ]);
    }

    if (!$modification['is_delete'] && ($modification['to_day'] === '' || $modification['to_slot'] <= 0) && $modification['resource_name'] === '') {
        sendJson(200, [
            'success' => true,
            'message' => "Please specify the new day and slot, or the new room/lab."
        ]);
    }

    if ($modification['is_delete']) {
        $preview = callTimetableModifyAI([
            'action' => 'delete_preview',
            'department_ids' => $aiDepartmentIds,
            'semester_number' => $detectedSemester,
            'subject_name' => $modification['subject_name'],
            'from_day' => $modification['from_day'],
            'from_slot' => $modification['from_slot']
        ]);

        if (!($preview['success'] ?? false)) {
            sendJson(200, [
                'success' => false,
                'message' => '❌ ' . ($preview['message'] ?? 'Could not find the timetable entry.')
            ]);
        }

        if (!empty($preview['ambiguous'])) {
            $items = [];
            foreach (($preview['matches'] ?? []) as $m) {
                $items[] = '- ' . ($m['subject_name'] ?? 'Subject') .
                    ' — ' . ($m['day'] ?? '') .
                    ' Slot ' . ($m['lecture_slot'] ?? '') .
                    ' — ' . ($m['division_name'] ?? 'Division');
            }
            sendJson(200, [
                'success' => true,
                'message' => "### More than one matching entry found\n\nPlease specify the **division**:\n\n" . implode("\n", $items)
            ]);
        }

        $entry = $preview['entry'] ?? null;
        if (!$entry) sendJson(200, ['success'=>false,'message'=>'The timetable entry could not be identified.']);

        $_SESSION['ai_timetable_pending'] = [
            'action' => 'delete',
            'timetable_id' => (int)$entry['timetable_id']
        ];

        $subjectLabel = $entry['subject_name'] ?? 'Subject';
        $facultyLabel = $entry['faculty_name'] ?? 'Unassigned';
        $resourceLabel = ($entry['lab_no'] ?? '') !== ''
            ? 'Lab ' . $entry['lab_no']
            : (($entry['room_no'] ?? '') !== '' ? 'Room ' . $entry['room_no'] : 'Unassigned');

        sendJson(200, [
            'success' => true,
            'message' => "### ⚠️ Confirm Timetable Deletion\n\n" .
                "**Subject:** {$subjectLabel}\n" .
                "**Day:** {$entry['day']}\n" .
                "**Slot:** {$entry['lecture_slot']}\n" .
                "**Faculty:** {$facultyLabel}\n" .
                "**Division:** " . ($entry['division_name'] ?? 'N/A') . "\n" .
                "**Room/Lab:** {$resourceLabel}\n\n" .
                "**This entry has NOT been deleted yet.**\n\n" .
                "Reply **Yes** to permanently delete this timetable entry."
        ]);
    } else {
        $preview = callTimetableModifyAI([
            'action' => 'preview_move',
            'department_ids' => $aiDepartmentIds,
            'semester_number' => $detectedSemester,
            'subject_name' => $modification['subject_name'],
            'from_day' => $modification['from_day'],
            'from_slot' => $modification['from_slot'],
            'to_day' => $modification['to_day'],
            'to_slot' => $modification['to_slot'],
            'resource_type' => $modification['resource_type'],
            'resource_name' => $modification['resource_name']
        ]);

        if (!($preview['success'] ?? false)) {
            sendJson(200, [
                'success' => false,
                'message' => '❌ ' . ($preview['message'] ?? 'Could not find the timetable entry.')
            ]);
        }

        if (!empty($preview['ambiguous'])) {
            $items = [];
            foreach (($preview['matches'] ?? []) as $m) {
                $items[] = '- ' . ($m['subject_name'] ?? 'Subject') .
                    ' — ' . ($m['day'] ?? '') .
                    ' Slot ' . ($m['lecture_slot'] ?? '') .
                    ' — ' . ($m['division_name'] ?? 'Division');
            }
            sendJson(200, [
                'success' => true,
                'message' => "### More than one matching entry found\n\nPlease specify the **division**:\n\n" . implode("\n", $items)
            ]);
        }

        $entry = $preview['entry'] ?? null;
        $proposed = $preview['proposed'] ?? null;
        if (!$entry || !$proposed) sendJson(200, ['success'=>false,'message'=>'The requested change could not be prepared.']);

        if (!($preview['can_apply'] ?? false)) {
            sendJson(200, [
                'success' => true,
                'message' => "### ⚠️ Change Cannot Be Applied\n\n" .
                    ($preview['conflict'] ?? 'Unknown conflict.')
            ]);
        }

        $_SESSION['ai_timetable_pending'] = [
            'action' => 'update',
            'timetable_id' => (int)$entry['timetable_id'],
            'day' => (string)$proposed['day'],
            'lecture_slot' => (int)$proposed['lecture_slot'],
            'resource_type' => (string)$proposed['resource_type'],
            'resource_id' => (int)(($proposed['resource_type'] ?? '') === 'laboratory'
                ? ($proposed['lab_id'] ?? 0)
                : ($proposed['classroom_id'] ?? 0))
        ];

        $currentResource = ($entry['lab_no'] ?? '') !== ''
            ? 'Lab ' . $entry['lab_no']
            : (($entry['room_no'] ?? '') !== '' ? 'Room ' . $entry['room_no'] : 'Unassigned');

        $proposedResource = $currentResource;
        if (($proposed['resource_type'] ?? '') === 'laboratory' && !empty($proposed['lab_id'])) {
            $resourceRow = one(
                $conn,
                "SELECT lab_no, lab_name FROM laboratories WHERE lab_id=? LIMIT 1",
                [(int)$proposed['lab_id']],
                'i'
            );
            if ($resourceRow) $proposedResource = 'Lab ' . ($resourceRow['lab_no'] ?: $resourceRow['lab_name']);
        } elseif (($proposed['resource_type'] ?? '') === 'classroom' && !empty($proposed['classroom_id'])) {
            $resourceRow = one(
                $conn,
                "SELECT room_no, room_name FROM classrooms WHERE room_id=? LIMIT 1",
                [(int)$proposed['classroom_id']],
                'i'
            );
            if ($resourceRow) $proposedResource = 'Room ' . ($resourceRow['room_no'] ?: $resourceRow['room_name']);
        }

        $targetDay = $proposed['day'];
        $targetSlot = (int)$proposed['lecture_slot'];
        $subjectLabel = $entry['subject_name'] ?? 'Subject';
        $facultyLabel = $entry['faculty_name'] ?? 'Unassigned';

        sendJson(200, [
            'success' => true,
            'message' => "### ⚠️ Confirm Timetable Change\n\n" .
                "**Subject:** {$subjectLabel}\n" .
                "**Faculty:** {$facultyLabel}\n" .
                "**Division:** " . ($entry['division_name'] ?? 'N/A') . "\n\n" .
                "**Current:** {$entry['day']} — Slot {$entry['lecture_slot']} — {$currentResource}\n" .
                "**Proposed:** {$targetDay} — Slot {$targetSlot} — {$proposedResource}\n\n" .
                "The application checked the requested slot and found no conflict.\n\n" .
                "**The database has NOT been changed yet.**\n\n" .
                "Reply **Yes** to apply this change."
        ]);
    }
}


/*
 * VIEW TIMETABLE
 */

$isViewTimetable =
    preg_match(
        '/\b(show|display|view|see|get|give|tell)\b.*\b(timetable|schedule)\b/i',
        $message
    );


/*
 * CHECK CONFLICTS
 */

$isConflictCheck =
    preg_match(
        '/\b(check|find|detect|show)\b.*\b(conflict|conflicts|clash|clashes)\b/i',
        $message
    )
    ||
    preg_match(
        '/\b(conflict|conflicts|clash|clashes)\b.*\b(timetable|schedule)\b/i',
        $message
    );


/*
 * STATS
 */

$isTimetableStats =
    preg_match(
        '/\b(how many|count|statistics|stats)\b.*\b(timetable|lecture|lectures|practical|practicals)\b/i',
        $message
    );


/*
 * GENERATE
 */

$isGenerateTimetable =
    preg_match(
        '/\b(generate|create|make|regenerate)\b.*\b(timetable|schedule)\b/i',
        $message
    );

/*
 * ============================================================
 * TIMETABLE REQUEST STATE
 * ============================================================
 */
$isTimetableRequest =
    $isViewTimetable ||
    $isConflictCheck ||
    $isTimetableStats ||
    $isGenerateTimetable;

/*
 * Base Gemini instruction is created BEFORE timetable handling,
 * because timetable handlers append their real-data rules to it.
 */
$systemInstruction = <<<PROMPT
You are the University AI Assistant for an AI University Timetable System.

Answer clearly and directly for a college student/administrator.
Use clean Markdown formatting:
- Use ## or ### headings only when useful.
- Use short paragraphs.
- Use bullet or numbered lists when appropriate.
- Use **bold** for important terms.
- Use tables only when they genuinely improve clarity.
- Do not output raw HTML.
- Do not add unnecessary introductions or conclusions.
- Keep normal answers concise, usually under 500 words unless the user asks for detail.

You can:
- answer general academic and technical questions;
- use the application's timetable and request functions available to the logged-in role;
- for Teachers, access their own timetable and submit availability/scheduling requests to Admin directly from chat;
- for Admins, review teacher requests and use the existing validated timetable generation/modification tools;
- for Principals, view timetable information and scheduling status without changing the live timetable;
- for Students, provide the timetable information exposed by the application without revealing restricted administrative data;
- explain syllabus topics in simple language;
- create exam questions and MCQs;
- explain timetable, faculty, classroom, laboratory, proxy and Genetic Algorithm concepts;
- help administrators understand scheduling conflicts.

When syllabus context is provided:
- Treat it as the selected subject's imported syllabus.
- Use the supplied modules and topics exactly as the source of truth.
- Keep using this syllabus context for follow-up questions in the same chat.
- Prefer the supplied topics and their order.
- Do not claim that an unrelated topic belongs to the selected syllabus.
- If the supplied syllabus does not contain enough information for a specific claim, say that clearly.
- You may explain a supplied topic using general educational knowledge, but do not invent additional syllabus topics.

For timetable questions:
- The PHP application may supply REAL database records to you.
- Use only records supplied by the application when describing current schedules, rooms, faculty or requests.
- For operational timetable viewing, prefer the application's direct timetable result; do not ask the user to provide a department when the application has already supplied all matching records.
- Do not invent timetable rows, rooms, faculty or request statuses.
- When the application performs an action successfully, report the actual result.
- Do not claim an action succeeded unless the application returned success.

Never reveal API keys, passwords, database credentials, or server secrets.
PROMPT;

/*
 * ============================================================
 * HANDLE TIMETABLE REQUESTS
 * ============================================================
 */

$timetableInput = null;

if ($isTimetableRequest && empty($timetableInput)) {

    /*
     * If the user didn't provide a department ID,
     * try to identify the department from the database.
     */

    if (!$aiDepartmentIds) {

        $departmentSearch = '';

        if (
            preg_match(
                '/\b(computer science|computer science department|cs)\b/i',
                $message
            )
        ) {
            $departmentSearch =
                'computer science';
        }

        elseif (
            preg_match(
                '/\b(information technology|information technology department|it)\b/i',
                $message
            )
        ) {
            $departmentSearch =
                'information technology';
        }


        if ($departmentSearch !== '') {

            $safe =
                mysqli_real_escape_string(
                    $conn,
                    $departmentSearch
                );

            $r =
                mysqli_query(
                    $conn,
                    "
                    SELECT department_id
                    FROM departments
                    WHERE LOWER(department_name)
                    LIKE '%$safe%'
                    LIMIT 1
                    "
                );

            if (
                $r
                &&
                ($row = mysqli_fetch_assoc($r))
            ) {
                $aiDepartmentIds[] =
                    (int)$row['department_id'];
            }
        }
    }


    /*
     * VIEW
     */

    if ($isViewTimetable) {

        $payload = [
            'action' =>
                'view',

            'department_ids' =>
                $aiDepartmentIds,

            'semester_number' =>
                $detectedSemester,

            'day' =>
                $detectedDay,

            'limit' =>
                300
        ];


        $result =
            callTimetableAI(
                $payload
            );


        if (
            !($result['success'] ?? false)
        ) {
            sendJson(
                200,
                [
                    'success' => false,
                    'message' =>
                        $result['message']
                        ??
                        'Could not load timetable.'
                ]
            );
        }


        /*
         * Give Gemini the REAL database result.
         */

        $timetableInput =
            "REAL TIMETABLE DATA FROM DATABASE:\n\n" .
            json_encode(
                $result['entries'] ?? [],
                JSON_PRETTY_PRINT |
                JSON_UNESCAPED_UNICODE |
                JSON_UNESCAPED_SLASHES
            ) .
            "\n\nUSER REQUEST:\n" .
            $message;


        $systemInstruction .= <<<PROMPT


IMPORTANT TIMETABLE DATA RULES:

The user request is about the REAL university timetable.

The application has supplied REAL database records below.

Use ONLY those supplied records when describing actual timetable entries.

Do not invent:
- subjects
- faculty
- rooms
- laboratories
- divisions
- days
- lecture slots

Format timetable results clearly using Markdown tables.

For timetable entries use columns such as:

| Day | Slot | Subject | Type | Faculty | Room/Lab |

If there are no entries, say that no matching timetable entries were found.

Do not mention database IDs unless useful.
PROMPT;

    }


    /*
     * CONFLICT CHECK
     */

    elseif ($isConflictCheck) {

        if (!$aiDepartmentIds) {

            sendJson(
                200,
                [
                    'success' => true,
                    'message' =>
                        "Please specify the department for the conflict check.\n\n" .
                        "Example: **Check Computer Science Semester 1 timetable conflicts.**"
                ]
            );
        }


        $result =
            callTimetableAI(
                [
                    'action' =>
                        'conflicts',

                    'department_ids' =>
                        $aiDepartmentIds,

                    'semester_number' =>
                        $detectedSemester
                ]
            );


        if (
            !($result['success'] ?? false)
        ) {
            sendJson(
                200,
                [
                    'success' => false,
                    'message' =>
                        $result['message']
                        ??
                        'Could not check timetable conflicts.'
                ]
            );
        }


        $timetableInput =
            "REAL TIMETABLE CONFLICT CHECK RESULT:\n\n" .
            json_encode(
                $result['conflicts'] ?? [],
                JSON_PRETTY_PRINT |
                JSON_UNESCAPED_UNICODE |
                JSON_UNESCAPED_SLASHES
            ) .
            "\n\nTotal conflict groups: " .
            (int)(
                $result['total_conflicts']
                ??
                0
            ) .
            "\n\nUSER REQUEST:\n" .
            $message;


        $systemInstruction .= <<<PROMPT


IMPORTANT:

The application has checked the REAL timetable.

Explain only the supplied conflict results.

If total conflicts is 0, clearly state that no duplicate faculty, division, classroom or laboratory conflicts were found.

If conflicts exist, list:
- Day
- Slot
- Resource
- Conflict count

Do not invent additional conflicts.
PROMPT;

    }


    /*
     * STATISTICS
     */

    elseif ($isTimetableStats) {

        $result =
            callTimetableAI(
                [
                    'action' =>
                        'stats',

                    'department_ids' =>
                        $aiDepartmentIds,

                    'semester_number' =>
                        $detectedSemester
                ]
            );


        if (
            !($result['success'] ?? false)
        ) {
            sendJson(
                200,
                [
                    'success' => false,
                    'message' =>
                        $result['message']
                        ??
                        'Could not load timetable statistics.'
                ]
            );
        }


        $timetableInput =
            "REAL TIMETABLE STATISTICS:\n\n" .
            json_encode(
                $result['stats'] ?? [],
                JSON_PRETTY_PRINT |
                JSON_UNESCAPED_UNICODE |
                JSON_UNESCAPED_SLASHES
            ) .
            "\n\nUSER REQUEST:\n" .
            $message;


        $systemInstruction .= <<<PROMPT


Use the supplied REAL timetable statistics.

Do not invent numbers.

Present the result clearly.
PROMPT;

    }


    /*
     * GENERATE
     */

    elseif ($isGenerateTimetable) {

        if (!chatRoleAllows('timetable_generate')) {
            sendJson(200, [
                'success' => false,
                'message' =>
                    "Timetable generation is restricted to **Admin/Principal** accounts. " .
                    "Please use the timetable controls available for your role."
            ]);
        }

        if (!$aiDepartmentIds) {

            sendJson(
                200,
                [
                    'success' => true,
                    'message' =>
                        "Which department should I generate the timetable for?\n\n" .
                        "Example:\n" .
                        "**Generate Computer Science Semester 1 timetable for the whole week.**"
                ]
            );
        }


        if ($detectedSemester === '') {

            sendJson(
                200,
                [
                    'success' => true,
                    'message' =>
                        "Which semester should I generate?\n\n" .
                        "Example: **Generate Semester 1 timetable.**"
                ]
            );
        }


        $generationPeriod =
            preg_match(
                '/\b(day|today|monday|tuesday|wednesday|thursday|friday|saturday)\b/i',
                $message
            )
            &&
            $detectedDay !== ''
            ?
            'day'
            :
            'week';


        $result =
            callTimetableAI(
                [
                    'action' =>
                        'generate',

                    'department_ids' =>
                        $aiDepartmentIds,

                    'semester_number' =>
                        $detectedSemester,

                    'academic_year' =>
                        trim((string)($data['academic_year'] ?? '2026-2027')),

                    'generation_period' =>
                        $generationPeriod,

                    'selected_day' =>
                        $detectedDay !== ''
                        ? $detectedDay
                        : 'Monday',

                    /*
                     * Fast AI generation defaults.
                     */
                    'population_size' =>
                        30,

                    'generations' =>
                        40,

                    'mutation_rate' =>
                        0.12,

                    'crossover_rate' =>
                        0.85
                ]
            );


        if (
            !($result['success'] ?? false)
        ) {

            sendJson(
                200,
                [
                    'success' => false,
                    'message' =>
                        "❌ Timetable generation failed.\n\n" .
                        (
                            $result['message']
                            ??
                            'Unknown GA error.'
                        )
                ]
            );
        }


        /*
         * REAL generated result.
         */

        $timetableInput =
            "REAL GENERATED TIMETABLE RESULT:\n\n" .
            json_encode(
                [
                    'entry_count' =>
                        $result['entry_count']
                        ??
                        0,

                    'entries' =>
                        $result['entries']
                        ??
                        []
                ],
                JSON_PRETTY_PRINT |
                JSON_UNESCAPED_UNICODE |
                JSON_UNESCAPED_SLASHES
            ) .
            "\n\nUSER REQUEST:\n" .
            $message;


        $systemInstruction .= <<<PROMPT


The application has successfully run the real Genetic Algorithm.

The generated timetable has been verified from the database.

Report:
- generation success
- number of saved entries
- timetable entries supplied by the application

Use a clean Markdown table.

Never invent missing timetable rows.

Say that the timetable was generated by the application's Genetic Algorithm.
PROMPT;

    }
}

if ($message === '') sendJson(422, ['success' => false, 'message' => 'Please enter a question.']);

/*
 * Only attach the syllabus when a subject is selected. The context is capped
 * to keep ordinary chat requests fast. Conversation history is handled by
 * previous_interaction_id on Gemini's side.
 */
$syllabusContext = loadSyllabusContext($conn, $subjectId);

/*
 * Preserve the real timetable data returned by timetable_ai_api.php.
 * Do NOT overwrite it with only the user's message.
 */
$input = $timetableInput ?? $message;

$input =
    "LOGGED-IN USER ROLE: " .
    ($chatUserRole !== '' ? $chatUserRole : 'guest') .
    "\n\n" .
    $input;

if ($syllabusContext !== '') {
    if ($timetableInput !== null) {
        $input .= "\n\nSELECTED SUBJECT SYLLABUS CONTEXT:\n" . $syllabusContext;
    } else {
        $input = "SELECTED SUBJECT SYLLABUS CONTEXT:\n" . $syllabusContext . "\n\nUSER QUESTION:\n" . $message;
    }
}

$models = array_values(array_unique(array_merge(
    ['gemini-3.5-flash-lite', 'gemini-3.6-flash', 'gemini-3.7-flash', 'gemini-3.8-flash'],
    [GEMINI_MODEL],
    GEMINI_FALLBACK_MODELS
)));
$result = null;
$usedModel = null;
$lastError = null;
$lastHttpCode = 502;

/*
 * Streaming gives the user text as Gemini generates it instead of waiting for
 * the complete answer. We keep the existing fallback models for non-streaming
 * errors; for streaming, a failed primary request is retried before any text
 * is emitted.
 */
foreach ($models as $model) {
    $payload = [
        'model' => $model,
        'input' => $input,
        'system_instruction' => $systemInstruction,
        'generation_config' => [
            'thinking_level' => 'low',
            'max_output_tokens' => 1200
        ]
    ];

    if ($previousInteractionId !== '') $payload['previous_interaction_id'] = $previousInteractionId;

    if ($stream) {
        /*
         * Stable browser-SSE bridge:
         *
         * The browser still receives SSE, but PHP calls Gemini in normal
         * (non-streaming) mode and then sends the completed text as one
         * delta. This avoids fragile upstream SSE parsing while keeping the
         * existing fast assistant UI and fallback-model logic.
         *
         * Once the basic integration is confirmed working, upstream Gemini
         * streaming can be re-enabled separately.
         */
        while (ob_get_level() > 0) @ob_end_clean();

        http_response_code(200);
        header('Content-Type: text/event-stream; charset=utf-8');
        header('Cache-Control: no-cache, no-transform');
        header('X-Accel-Buffering: no');
        header('Connection: keep-alive');

        echo ": connected\n\n";
        sendSse('status', ['message' => 'Gemini is generating...']);
        @flush();

        $streamResult = null;
        $streamUsedModel = null;
        $streamLastError = null;
        $streamLastHttpCode = 502;

        foreach ($models as $model) {
            $payload = [
                'model' => $model,
                'input' => $input,
                'system_instruction' => $systemInstruction,
                'generation_config' => [
                    'thinking_level' => 'low',
                    'max_output_tokens' => 1200
                ]
            ];

            if ($previousInteractionId !== '') {
                $payload['previous_interaction_id'] = $previousInteractionId;
            }

            $ch = curl_init(GEMINI_API_URL);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'x-goog-api-key: ' . GEMINI_API_KEY,
                    'Accept: application/json'
                ],
                CURLOPT_POSTFIELDS => json_encode(
                    $payload,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                ),
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_TIMEOUT => 24
            ]);

            $response = curl_exec($ch);
            $curlError = curl_error($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($response === false || $curlError !== '') {
                $streamLastError = $curlError ?: 'Gemini connection failed.';
                $streamLastHttpCode = $httpCode ?: 502;
                continue;
            }

            $candidate = json_decode($response, true);

            if (!is_array($candidate)) {
                $streamLastError = 'Gemini returned invalid JSON.';
                $streamLastHttpCode = $httpCode ?: 502;
                continue;
            }

            if ($httpCode >= 200 && $httpCode < 300) {
                $candidateText = extractOutputText($candidate);

                if ($candidateText !== '') {
                    $streamResult = $candidate;
                    $streamUsedModel = $model;
                    break;
                }

                $apiError = (string)(
                    $candidate['error']['message']
                    ?? $candidate['errors'][0]['message']
                    ?? $candidate['message']
                    ?? ''
                );

                $interactionStatus = (string)(
                    $candidate['status']
                    ?? $candidate['interaction']['status']
                    ?? ''
                );

                $streamLastError =
                    $apiError !== ''
                    ? $apiError
                    : (
                        $interactionStatus !== ''
                        ? 'Gemini completed with status: ' . $interactionStatus
                        : 'Gemini returned no text output.'
                    );

                $streamLastHttpCode = $httpCode;
                continue;
            }

            $streamLastError = (string)(
                $candidate['error']['message']
                ?? $candidate['errors'][0]['message']
                ?? 'Gemini API request failed.'
            );
            $streamLastHttpCode = $httpCode ?: 502;

            $lower = strtolower($streamLastError);
            $temporary =
                $streamLastHttpCode === 429
                || str_contains($lower, 'high demand')
                || str_contains($lower, 'temporarily')
                || str_contains($lower, 'overloaded')
                || str_contains($lower, 'try again later');

            if (!$temporary) {
                break;
            }
        }

        if ($streamResult === null) {
            sendSse('error', [
                'message' => $streamLastError ?: 'Gemini API request failed.',
                'http_code' => $streamLastHttpCode
            ]);
            echo "event: done\ndata: [DONE]\n\n";
            @flush();
            exit;
        }

        $outputText = extractOutputText($streamResult);

        sendSse('delta', ['text' => $outputText]);

        sendSse('complete', [
            'interaction_id' => $streamResult['id'] ?? null,
            'model' => $streamUsedModel,
            'syllabus_used' => $syllabusContext !== ''
        ]);

        echo "event: done\ndata: [DONE]\n\n";
        @flush();
        exit;
    }

    /* Non-streaming fallback kept for compatibility if stream=false. */
    $ch = curl_init(GEMINI_API_URL);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'x-goog-api-key: ' . GEMINI_API_KEY,
        ],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 24,
    ]);

    $response = curl_exec($ch);
    $curlError = curl_error($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false || $curlError !== '') {
        $lastError = $curlError ?: 'Connection failed.';
        $lastHttpCode = $httpCode ?: 502;
        continue;
    }

    $candidate = json_decode($response, true);
    if (!is_array($candidate)) {
        $lastError = 'Gemini returned invalid JSON.';
        $lastHttpCode = $httpCode ?: 502;
        continue;
    }

    if ($httpCode >= 200 && $httpCode < 300) {
        $result = $candidate;
        $usedModel = $model;
        break;
    }

    $lastError = (string)($candidate['error']['message'] ?? 'Gemini API request failed.');
    $lastHttpCode = $httpCode ?: 502;
    $lower = strtolower($lastError);
    $temporary = $lastHttpCode === 429 || str_contains($lower, 'high demand') || str_contains($lower, 'temporarily') || str_contains($lower, 'overloaded') || str_contains($lower, 'try again later');
    if (!$temporary) break;
}

if ($result === null) sendJson($lastHttpCode, ['success' => false, 'message' => $lastError ?: 'Gemini API request failed.']);

$outputText = extractOutputText($result);
if ($outputText === '') sendJson(502, ['success' => false, 'message' => 'Gemini returned no text response.']);

sendJson(200, [
    'success' => true,
    'message' => $outputText,
    'interaction_id' => $result['id'] ?? null,
    'model' => $usedModel,
    'syllabus_used' => $syllabusContext !== ''
]);
