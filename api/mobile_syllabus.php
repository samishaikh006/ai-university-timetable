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

function sendJson(int $status, array $data): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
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

    return preg_match(
        '/^Bearer\s+(.+)$/i',
        trim($header),
        $m
    ) ? trim($m[1]) : '';
}

function authenticate(mysqli $conn): array
{
    $token = bearerToken();

    if ($token === '') {
        sendJson(401, [
            'success' => false,
            'message' => 'Missing mobile authentication token.'
        ]);
    }

    if (!tableExistsMobile($conn, 'mobile_sessions')) {
        sendJson(500, [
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

    $expiry = new DateTimeImmutable(
        (string)$expiresAt,
        new DateTimeZone('Asia/Kolkata')
    );

    if (
        $expiry <= $now
        ||
        strtolower(trim((string)$status)) !== 'active'
    ) {
        sendJson(401, [
            'success' => false,
            'message' =>
                'Mobile session expired or account is inactive.'
        ]);
    }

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

    return [
        'user_id' => (int)$userId,
        'role' => strtolower(trim((string)$role)),
        'faculty_id' =>
            $facultyId !== null
                ? (int)$facultyId
                : 0
    ];
}

function tableExistsMobile(
    mysqli $conn,
    string $table
): bool {
    $safe = mysqli_real_escape_string(
        $conn,
        $table
    );

    $result = mysqli_query(
        $conn,
        "SHOW TABLES LIKE '$safe'"
    );

    return $result
        && mysqli_num_rows($result) > 0;
}

function normalizeTopicText(string $text): string
{
    $text = str_replace(
        ["\r\n", "\r"],
        "\n",
        $text
    );

    $text = trim(
        preg_replace(
            '/[ \t]+/u',
            ' ',
            $text
        )
    );

    return $text;
}

function cleanTopics(array $topics): array
{
    $out = [];
    $seen = [];

    foreach ($topics as $topic) {
        $topic = normalizeTopicText(
            (string)$topic
        );

        if (
            $topic === ''
            || mb_strlen($topic) < 2
        ) {
            continue;
        }

        $key = mb_strtolower($topic);

        if (isset($seen[$key])) {
            continue;
        }

        $seen[$key] = true;
        $out[] = $topic;
    }

    return $out;
}

function createProgressTable(mysqli $conn): void
{
    $sql = "
        CREATE TABLE IF NOT EXISTS user_syllabus_progress (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id INT NOT NULL,
            topic_id INT NOT NULL,
            status ENUM('Pending','In Progress','Completed')
                NOT NULL DEFAULT 'Pending',
            personal_notes TEXT NULL,
            updated_at TIMESTAMP
                NOT NULL DEFAULT CURRENT_TIMESTAMP
                ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_user_topic (user_id, topic_id),
            KEY idx_user_id (user_id),
            KEY idx_topic_id (topic_id)
        ) ENGINE=InnoDB
          DEFAULT CHARSET=utf8mb4
          COLLATE=utf8mb4_unicode_ci
    ";

    if (!mysqli_query($conn, $sql)) {
        sendJson(500, [
            'success' => false,
            'message' =>
                'Unable to create the personal syllabus progress table.',
            'error' => mysqli_error($conn)
        ]);
    }
}

function parseTopicLines(string $text): array
{
    $text = normalizeTopicText($text);

    if ($text === '') {
        return [];
    }

    $lines = preg_split(
        '/\n/u',
        $text
    );

    $topics = [];
    $current = '';

    foreach ($lines as $line) {
        $line = trim((string)$line);

        if ($line === '') {
            continue;
        }

        $explicit = preg_match(
            '/^(?:[•●▪◦*\-]\s+|\d+(?:\.\d+)*[.)]\s+)/u',
            $line
        );

        $clean = preg_replace(
            '/^(?:[•●▪◦*\-]\s+|\d+(?:\.\d+)*[.)]\s+)/u',
            '',
            $line
        );

        $clean = trim(
            (string)$clean
        );

        if ($explicit) {
            if ($current !== '') {
                $topics[] = $current;
            }

            $current = $clean;
        } else {
            $current =
                $current === ''
                    ? $clean
                    : $current . ' ' . $clean;
        }
    }

    if ($current !== '') {
        $topics[] = $current;
    }

    return cleanTopics($topics);
}

/*
 * Ensure the user's private progress/notes table exists.
 * This is separate from syllabus_topics so one teacher/student's
 * progress does not overwrite another user's progress.
 */
$auth = authenticate($conn);
createProgressTable($conn);

$role = $auth['role'];
$userId = $auth['user_id'];

$method =
    strtoupper(
        (string)($_SERVER['REQUEST_METHOD'] ?? 'GET')
    );

if (
    $method === 'GET'
    && ($_GET['action'] ?? '') === 'subjects'
) {
    $subjects = [];

    /*
     * TEACHER:
     * Show ONLY subjects that are explicitly mapped to the logged-in
     * teacher in faculty_subjects. This matches the website's "My Subjects"
     * behavior instead of exposing the complete subjects table.
     *
     * OTHER ROLES:
     * Keep the broader subject list for now; their role-specific syllabus
     * scope can be tightened separately when those mobile dashboards are built.
     */
    if ($role === 'teacher') {
        $facultyId = (int)(
            $auth['faculty_id'] ?? 0
        );

        if ($facultyId <= 0) {
            sendJson(403, [
                'success' => false,
                'message' =>
                    'Your Teacher account is not linked to a faculty record.'
            ]);
        }

        $stmt = mysqli_prepare(
            $conn,
            "
            SELECT DISTINCT
                s.subject_id,
                s.subject_code,
                s.subject_name
            FROM faculty_subjects fs
            INNER JOIN subjects s
                ON s.subject_id = fs.subject_id
            WHERE fs.faculty_id = ?
            ORDER BY s.subject_name
            "
        );

        if (!$stmt) {
            sendJson(500, [
                'success' => false,
                'message' =>
                    'Unable to load your mapped subjects.'
            ]);
        }

        mysqli_stmt_bind_param(
            $stmt,
            'i',
            $facultyId
        );

        mysqli_stmt_execute($stmt);

        mysqli_stmt_bind_result(
            $stmt,
            $subjectId,
            $subjectCode,
            $subjectName
        );

        while (mysqli_stmt_fetch($stmt)) {
            $subjects[] = [
                'subject_id' => (int)$subjectId,
                'subject_code' =>
                    (string)($subjectCode ?? ''),
                'subject_name' =>
                    (string)$subjectName,
                'mapped_to_faculty' => true
            ];
        }

        mysqli_stmt_close($stmt);
    } else {
        $result = mysqli_query(
            $conn,
            "
            SELECT
                subject_id,
                subject_code,
                subject_name
            FROM subjects
            ORDER BY subject_name
            "
        );

        if ($result) {
            while ($row = mysqli_fetch_assoc($result)) {
                $subjects[] = [
                    'subject_id' =>
                        (int)$row['subject_id'],
                    'subject_code' =>
                        (string)($row['subject_code'] ?? ''),
                    'subject_name' =>
                        (string)$row['subject_name']
                ];
            }
        }
    }

    sendJson(200, [
        'success' => true,
        'role' => $role,
        'subjects' => $subjects
    ]);
}

/*
 * VIEW SYLLABUS
 */
if (
    $method === 'GET'
    && ($_GET['action'] ?? '') === 'view'
) {
    $subjectId = (int)(
        $_GET['subject_id'] ?? 0
    );

    if ($subjectId <= 0) {
        sendJson(400, [
            'success' => false,
            'message' => 'Please select a subject.'
        ]);
    }

    $stmt = mysqli_prepare(
        $conn,
        "
        SELECT
            subject_id,
            subject_code,
            subject_name
        FROM subjects
        WHERE subject_id = ?
        LIMIT 1
        "
    );

    if (!$stmt) {
        sendJson(500, [
            'success' => false,
            'message' => 'Unable to load subject.'
        ]);
    }

    mysqli_stmt_bind_param(
        $stmt,
        'i',
        $subjectId
    );

    mysqli_stmt_execute($stmt);

    mysqli_stmt_bind_result(
        $stmt,
        $dbSubjectId,
        $subjectCode,
        $subjectName
    );

    $found = mysqli_stmt_fetch($stmt);

    mysqli_stmt_close($stmt);

    if (!$found) {
        sendJson(404, [
            'success' => false,
            'message' => 'Subject not found.'
        ]);
    }

    $stmt = mysqli_prepare(
        $conn,
        "
        SELECT
            su.unit_id,
            su.unit_number,
            su.unit_title,
            st.topic_id,
            st.topic_name,
            st.description,
            st.status AS base_status,
            COALESCE(
                usp.status,
                st.status,
                'Pending'
            ) AS personal_status,
            COALESCE(
                usp.personal_notes,
                ''
            ) AS personal_notes
        FROM syllabus_units su
        INNER JOIN syllabus_topics st
            ON st.unit_id = su.unit_id
        LEFT JOIN user_syllabus_progress usp
            ON usp.topic_id = st.topic_id
           AND usp.user_id = ?
        WHERE su.subject_id = ?
          AND su.unit_number IN (1,2)
        ORDER BY
            su.unit_number,
            st.topic_id
        "
    );

    if (!$stmt) {
        sendJson(500, [
            'success' => false,
            'message' =>
                'Unable to load syllabus topics.'
        ]);
    }

    mysqli_stmt_bind_param(
        $stmt,
        'ii',
        $userId,
        $subjectId
    );

    mysqli_stmt_execute($stmt);

    mysqli_stmt_bind_result(
        $stmt,
        $unitId,
        $unitNumber,
        $unitTitle,
        $topicId,
        $topicName,
        $description,
        $baseStatus,
        $personalStatus,
        $personalNotes
    );

    $units = [];
    $totalTopics = 0;
    $completedTopics = 0;

    while (mysqli_stmt_fetch($stmt)) {
        $unitKey =
            (string)$unitId;

        if (!isset($units[$unitKey])) {
            $units[$unitKey] = [
                'unit_id' =>
                    (int)$unitId,
                'unit_number' =>
                    (int)$unitNumber,
                'unit_title' =>
                    (string)$unitTitle,
                'topics' => []
            ];
        }

        $statusValue =
            in_array(
                (string)$personalStatus,
                [
                    'Pending',
                    'In Progress',
                    'Completed'
                ],
                true
            )
                ? (string)$personalStatus
                : 'Pending';

        if ($statusValue === 'Completed') {
            $completedTopics++;
        }

        $totalTopics++;

        $units[$unitKey]['topics'][] = [
            'topic_id' =>
                (int)$topicId,
            'topic_name' =>
                (string)$topicName,
            'description' =>
                (string)($description ?? ''),
            'status' =>
                (string)($baseStatus ?? 'Pending'),
            'personal_status' =>
                $statusValue,
            'personal_notes' =>
                (string)$personalNotes
        ];
    }

    mysqli_stmt_close($stmt);

    $unitList = array_values($units);

    $progress =
        $totalTopics > 0
            ? (int)round(
                ($completedTopics /
                    $totalTopics) * 100
            )
            : 0;

    sendJson(200, [
        'success' => true,
        'role' => $role,
        'subject' => [
            'subject_id' =>
                (int)$dbSubjectId,
            'subject_code' =>
                (string)$subjectCode,
            'subject_name' =>
                (string)$subjectName
        ],
        'units' => $unitList,
        'totals' => [
            'topics' =>
                $totalTopics,
            'completed' =>
                $completedTopics,
            'progress' =>
                $progress
        ]
    ]);
}

/*
 * UPDATE PERSONAL TOPIC PROGRESS / NOTES
 */
if (
    $method === 'POST'
) {
    $data = json_decode(
        file_get_contents('php://input') ?: '',
        true
    );

    if (!is_array($data)) {
        $data = $_POST;
    }

    $action =
        strtolower(
            trim(
                (string)($data['action'] ?? '')
            )
        );

    if ($action === 'update_topic') {
        $topicId = (int)(
            $data['topic_id'] ?? 0
        );

        $statusValue = trim(
            (string)(
                $data['status'] ??
                'Pending'
            )
        );

        $personalNotes = trim(
            (string)(
                $data['personal_notes'] ?? ''
            )
        );

        if ($topicId <= 0) {
            sendJson(400, [
                'success' => false,
                'message' =>
                    'Invalid topic.'
            ]);
        }

        if (!in_array(
            $statusValue,
            [
                'Pending',
                'In Progress',
                'Completed'
            ],
            true
        )) {
            sendJson(400, [
                'success' => false,
                'message' =>
                    'Invalid progress status.'
            ]);
        }

        $check = mysqli_prepare(
            $conn,
            "SELECT topic_id
             FROM syllabus_topics
             WHERE topic_id = ?
             LIMIT 1"
        );

        if (!$check) {
            sendJson(500, [
                'success' => false,
                'message' =>
                    'Unable to validate topic.'
            ]);
        }

        mysqli_stmt_bind_param(
            $check,
            'i',
            $topicId
        );

        mysqli_stmt_execute($check);

        mysqli_stmt_bind_result(
            $check,
            $validTopicId
        );

        $valid =
            mysqli_stmt_fetch($check);

        mysqli_stmt_close($check);

        if (!$valid) {
            sendJson(404, [
                'success' => false,
                'message' => 'Topic not found.'
            ]);
        }

        $stmt = mysqli_prepare(
            $conn,
            "
            INSERT INTO user_syllabus_progress
            (
                user_id,
                topic_id,
                status,
                personal_notes
            )
            VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                status = VALUES(status),
                personal_notes = VALUES(personal_notes)
            "
        );

        if (!$stmt) {
            sendJson(500, [
                'success' => false,
                'message' =>
                    'Unable to prepare progress update.'
            ]);
        }

        mysqli_stmt_bind_param(
            $stmt,
            'iiss',
            $userId,
            $topicId,
            $statusValue,
            $personalNotes
        );

        if (!mysqli_stmt_execute($stmt)) {
            $error =
                mysqli_stmt_error($stmt);

            mysqli_stmt_close($stmt);

            sendJson(500, [
                'success' => false,
                'message' =>
                    'Unable to save topic progress.',
                'error' => $error
            ]);
        }

        mysqli_stmt_close($stmt);

        sendJson(200, [
            'success' => true,
            'message' =>
                'Topic progress and personal notes saved.',
            'topic_id' =>
                $topicId,
            'status' =>
                $statusValue
        ]);
    }

    /*
     * IMPORT MODULE 1 + MODULE 2.
     * Aligns with website's import structure.
     * Admin and Teacher can import.
     */
    if ($action === 'import') {
        if (!in_array(
            $role,
            ['admin', 'teacher'],
            true
        )) {
            sendJson(403, [
                'success' => false,
                'message' =>
                    'Only Admin or Teacher can import syllabus topics.'
            ]);
        }

        $subjectId = (int)(
            $data['subject_id'] ?? 0
        );

        if ($role === 'teacher') {
            $facultyId = (int)(
                $auth['faculty_id'] ?? 0
            );

            $map = mysqli_prepare(
                $conn,
                "
                SELECT 1
                FROM faculty_subjects
                WHERE faculty_id = ?
                  AND subject_id = ?
                LIMIT 1
                "
            );

            if (!$map) {
                sendJson(500, [
                    'success' => false,
                    'message' =>
                        'Unable to validate Teacher subject mapping.'
                ]);
            }

            mysqli_stmt_bind_param(
                $map,
                'ii',
                $facultyId,
                $subjectId
            );

            mysqli_stmt_execute($map);

            mysqli_stmt_bind_result(
                $map,
                $mapped
            );

            $isMapped =
                mysqli_stmt_fetch($map);

            mysqli_stmt_close($map);

            if (!$isMapped) {
                sendJson(403, [
                    'success' => false,
                    'message' =>
                        'You can import syllabus only for subjects mapped to your faculty account.'
                ]);
            }
        }

        $module1 =
            is_array(
                $data['module1_topics'] ?? null
            )
                ? $data['module1_topics']
                : parseTopicLines(
                    (string)(
                        $data['module1_text'] ?? ''
                    )
                );

        $module2 =
            is_array(
                $data['module2_topics'] ?? null
            )
                ? $data['module2_topics']
                : parseTopicLines(
                    (string)(
                        $data['module2_text'] ?? ''
                    )
                );

        $module1 =
            cleanTopics($module1);
        $module2 =
            cleanTopics($module2);

        if (
            $subjectId <= 0
            || !$module1
            || !$module2
        ) {
            sendJson(400, [
                'success' => false,
                'message' =>
                    'Select a subject and provide at least one topic in both Module 1 and Module 2.'
            ]);
        }

        $check = mysqli_prepare(
            $conn,
            "SELECT subject_id
             FROM subjects
             WHERE subject_id = ?
             LIMIT 1"
        );

        if (!$check) {
            sendJson(500, [
                'success' => false,
                'message' =>
                    'Unable to validate subject.'
            ]);
        }

        mysqli_stmt_bind_param(
            $check,
            'i',
            $subjectId
        );

        mysqli_stmt_execute($check);

        mysqli_stmt_bind_result(
            $check,
            $validSubject
        );

        $subjectExists =
            mysqli_stmt_fetch($check);

        mysqli_stmt_close($check);

        if (!$subjectExists) {
            sendJson(404, [
                'success' => false,
                'message' =>
                    'Subject not found.'
            ]);
        }

        mysqli_begin_transaction($conn);

        try {
            foreach (
                [
                    1 => $module1,
                    2 => $module2
                ] as $number => $topics
            ) {
                $unitTitle =
                    'Module ' . $number;

                $description =
                    'Topics selected from the syllabus PDF.';

                $st = mysqli_prepare(
                    $conn,
                    "
                    INSERT INTO syllabus_units
                    (
                        subject_id,
                        unit_number,
                        unit_title,
                        description
                    )
                    VALUES (?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE
                        unit_title = VALUES(unit_title),
                        description = VALUES(description)
                    "
                );

                if (!$st) {
                    throw new RuntimeException(
                        mysqli_error($conn)
                    );
                }

                mysqli_stmt_bind_param(
                    $st,
                    'iiss',
                    $subjectId,
                    $number,
                    $unitTitle,
                    $description
                );

                if (!mysqli_stmt_execute($st)) {
                    throw new RuntimeException(
                        mysqli_stmt_error($st)
                    );
                }

                mysqli_stmt_close($st);

                $q = mysqli_prepare(
                    $conn,
                    "
                    SELECT unit_id
                    FROM syllabus_units
                    WHERE subject_id = ?
                      AND unit_number = ?
                    LIMIT 1
                    "
                );

                if (!$q) {
                    throw new RuntimeException(
                        mysqli_error($conn)
                    );
                }

                mysqli_stmt_bind_param(
                    $q,
                    'ii',
                    $subjectId,
                    $number
                );

                mysqli_stmt_execute($q);

                mysqli_stmt_bind_result(
                    $q,
                    $unitId
                );

                $unitFound =
                    mysqli_stmt_fetch($q);

                mysqli_stmt_close($q);

                if (!$unitFound) {
                    throw new RuntimeException(
                        'Could not find Module ' .
                        $number . '.'
                    );
                }

                foreach ($topics as $topic) {
                    $st2 = mysqli_prepare(
                        $conn,
                        "
                        INSERT INTO syllabus_topics
                        (
                            unit_id,
                            topic_name,
                            description,
                            status
                        )
                        SELECT
                            ?,
                            ?,
                            'Selected from syllabus PDF',
                            'Pending'
                        FROM DUAL
                        WHERE NOT EXISTS
                        (
                            SELECT 1
                            FROM syllabus_topics
                            WHERE unit_id = ?
                              AND topic_name = ?
                        )
                        "
                    );

                    if (!$st2) {
                        throw new RuntimeException(
                            mysqli_error($conn)
                        );
                    }

                    mysqli_stmt_bind_param(
                        $st2,
                        'isis',
                        $unitId,
                        $topic,
                        $unitId,
                        $topic
                    );

                    if (!mysqli_stmt_execute($st2)) {
                        throw new RuntimeException(
                            mysqli_stmt_error($st2)
                        );
                    }

                    mysqli_stmt_close($st2);
                }
            }

            mysqli_commit($conn);

            sendJson(200, [
                'success' => true,
                'message' =>
                    'Module 1 and Module 2 imported successfully.',
                'module1_count' =>
                    count($module1),
                'module2_count' =>
                    count($module2)
            ]);
        } catch (Throwable $e) {
            mysqli_rollback($conn);

            sendJson(500, [
                'success' => false,
                'message' =>
                    'Syllabus import failed.',
                'error' =>
                    $e->getMessage()
            ]);
        }
    }

    sendJson(400, [
        'success' => false,
        'message' =>
            'Unknown syllabus action.'
    ]);
}

sendJson(400, [
    'success' => false,
    'message' => 'Invalid request.'
]);
