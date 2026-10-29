<?php
/**
 * AI Timetable API
 *
 * Used by the University AI Assistant.
 *
 * Actions:
 *   view       - Read actual timetable from database
 *   conflicts  - Check actual timetable conflicts
 *   stats      - Get timetable statistics
 *   generate   - Run the existing GA generator
 */

declare(strict_types=1);

ob_start();
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../config/database.php';

function jsonOut(bool $success, string $message = '', array $extra = [], int $status = 200): never
{
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }

    http_response_code($status);

    echo json_encode(
        array_merge(
            [
                'success' => $success,
                'message' => $message
            ],
            $extra
        ),
        JSON_UNESCAPED_UNICODE |
        JSON_UNESCAPED_SLASHES
    );

    exit;
}

function input(): array
{
    $raw = file_get_contents('php://input');

    $data = json_decode(
        $raw ?: '',
        true
    );

    if (!is_array($data)) {
        $data = $_POST;
    }

    return is_array($data) ? $data : [];
}

function intList($value): array
{
    if (!is_array($value)) {
        $value = [$value];
    }

    $out = [];

    foreach ($value as $v) {
        $v = (int)$v;

        if ($v > 0) {
            $out[] = $v;
        }
    }

    return array_values(
        array_unique($out)
    );
}

function placeholders(int $count): string
{
    return implode(',', array_fill(0, $count, '?'));
}

function bindParams(mysqli_stmt $stmt, string $types, array &$values): void
{
    $params = [$types];

    foreach ($values as $key => &$value) {
        $params[] = &$value;
    }

    call_user_func_array(
        [$stmt, 'bind_param'],
        $params
    );
}

function queryRows(
    mysqli $conn,
    string $sql,
    string $types = '',
    array $values = []
): array {

    $stmt = mysqli_prepare(
        $conn,
        $sql
    );

    if (!$stmt) {
        jsonOut(
            false,
            'Database error: ' . mysqli_error($conn),
            [],
            500
        );
    }

    if ($types !== '' && $values) {
        bindParams(
            $stmt,
            $types,
            $values
        );
    }

    if (!mysqli_stmt_execute($stmt)) {
        $error = mysqli_stmt_error($stmt);

        mysqli_stmt_close($stmt);

        jsonOut(
            false,
            'Database error: ' . $error,
            [],
            500
        );
    }

    $result = mysqli_stmt_get_result($stmt);

    $rows = [];

    if ($result) {
        while ($row = mysqli_fetch_assoc($result)) {
            $rows[] = $row;
        }
    }

    mysqli_stmt_close($stmt);

    return $rows;
}


/* ============================================================
   INPUT
============================================================ */

$data = input();

$action = strtolower(
    trim(
        (string)($data['action'] ?? '')
    )
);

if ($action === '') {
    jsonOut(
        false,
        'Missing timetable AI action.',
        [],
        400
    );
}


/* ============================================================
   VIEW TIMETABLE
============================================================ */

if ($action === 'view') {

    $departmentIds =
        intList(
            $data['department_ids']
            ??
            $data['department_id']
            ??
            []
        );

    $semesterNumber =
        trim(
            (string)(
                $data['semester_number']
                ??
                ''
            )
        );

    $semesterId =
        (int)(
            $data['semester_id']
            ??
            0
        );

    $divisionId =
        (int)(
            $data['division_id']
            ??
            0
        );

    $day =
        trim(
            (string)(
                $data['day']
                ??
                ''
            )
        );

    $limit =
        max(
            1,
            min(
                500,
                (int)(
                    $data['limit']
                    ??
                    300
                )
            )
        );


    $where = [];
    $types = '';
    $values = [];


    if ($departmentIds) {

        $where[] =
            't.department_id IN (' .
            placeholders(
                count($departmentIds)
            ) .
            ')';

        $types .= str_repeat(
            'i',
            count($departmentIds)
        );

        foreach ($departmentIds as $id) {
            $values[] = $id;
        }
    }


    if ($semesterId > 0) {

        $where[] =
            't.semester_id = ?';

        $types .= 'i';

        $values[] =
            $semesterId;

    } elseif ($semesterNumber !== '') {

        $where[] =
            'sem.semester_number = ?';

        $types .= 's';

        $values[] =
            $semesterNumber;
    }


    if ($divisionId > 0) {

        $where[] =
            't.division_id = ?';

        $types .= 'i';

        $values[] =
            $divisionId;
    }


    if ($day !== '') {

        $allowedDays = [
            'Monday',
            'Tuesday',
            'Wednesday',
            'Thursday',
            'Friday',
            'Saturday'
        ];

        $matchedDay = null;

        foreach ($allowedDays as $allowedDay) {

            if (
                strtolower($allowedDay)
                ===
                strtolower($day)
            ) {
                $matchedDay = $allowedDay;
                break;
            }
        }

        if ($matchedDay === null) {

            jsonOut(
                false,
                'Invalid day.',
                [],
                400
            );
        }

        $where[] =
            't.day = ?';

        $types .= 's';

        $values[] =
            $matchedDay;
    }


    $sql = "
        SELECT
            t.timetable_id,
            t.department_id,
            dep.department_name,

            t.semester_id,
            sem.semester_number,

            t.division_id,
            d.division_name,

            t.day,
            t.lecture_slot,

            t.subject_id,
            s.subject_code,
            s.subject_name,

            t.faculty_id,
            f.name AS faculty_name,

            t.classroom_id,
            c.room_no,
            c.room_name,

            t.lab_id,
            l.lab_no,
            l.lab_name,

            t.type

        FROM timetable t

        LEFT JOIN departments dep
            ON dep.department_id =
               t.department_id

        LEFT JOIN semesters sem
            ON sem.semester_id =
               t.semester_id

        LEFT JOIN divisions d
            ON d.division_id =
               t.division_id

        LEFT JOIN subjects s
            ON s.subject_id =
               t.subject_id

        LEFT JOIN faculty f
            ON f.faculty_id =
               t.faculty_id

        LEFT JOIN classrooms c
            ON c.room_id =
               t.classroom_id

        LEFT JOIN laboratories l
            ON l.lab_id =
               t.lab_id
    ";


    if ($where) {

        $sql .=
            ' WHERE ' .
            implode(
                ' AND ',
                $where
            );
    }


    $sql .= "
        ORDER BY
            t.semester_id,
            d.division_name,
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

        LIMIT $limit
    ";


    $rows =
        queryRows(
            $conn,
            $sql,
            $types,
            $values
        );


    /* Make the response easier for Gemini to understand. */

    foreach ($rows as &$row) {

        $row['lecture_slot'] =
            (int)$row['lecture_slot'];

        $row['timetable_id'] =
            (int)$row['timetable_id'];

        if (
            $row['type'] === 'Practical'
        ) {

            $row['resource'] =
                !empty($row['lab_no'])
                ? 'Lab ' . $row['lab_no']
                : ($row['lab_name'] ?? 'Laboratory');

        } else {

            $row['resource'] =
                !empty($row['room_no'])
                ? 'Room ' . $row['room_no']
                : ($row['room_name'] ?? 'Classroom');
        }
    }

    unset($row);


    jsonOut(
        true,
        count($rows) .
        ' timetable entries found.',
        [
            'count' => count($rows),
            'entries' => $rows
        ]
    );
}


/* ============================================================
   TIMETABLE STATISTICS
============================================================ */

if ($action === 'stats') {

    $departmentIds =
        intList(
            $data['department_ids']
            ??
            []
        );

    $semesterNumber =
        trim(
            (string)(
                $data['semester_number']
                ??
                ''
            )
        );


    $where = [];
    $types = '';
    $values = [];


    if ($departmentIds) {

        $where[] =
            't.department_id IN (' .
            placeholders(
                count($departmentIds)
            ) .
            ')';

        $types .= str_repeat(
            'i',
            count($departmentIds)
        );

        foreach ($departmentIds as $id) {
            $values[] = $id;
        }
    }


    if ($semesterNumber !== '') {

        $where[] =
            'sem.semester_number = ?';

        $types .= 's';

        $values[] =
            $semesterNumber;
    }


    $sql = "
        SELECT

            COUNT(*) AS total_entries,

            COUNT(
                DISTINCT t.division_id
            ) AS divisions,

            COUNT(
                DISTINCT t.subject_id
            ) AS subjects,

            COUNT(
                DISTINCT t.faculty_id
            ) AS faculty,

            COUNT(
                DISTINCT
                CASE
                    WHEN t.classroom_id IS NOT NULL
                    THEN t.classroom_id
                END
            ) AS classrooms,

            COUNT(
                DISTINCT
                CASE
                    WHEN t.lab_id IS NOT NULL
                    THEN t.lab_id
                END
            ) AS laboratories,

            SUM(
                CASE
                    WHEN t.type = 'Practical'
                    THEN 1
                    ELSE 0
                END
            ) AS practical_entries,

            SUM(
                CASE
                    WHEN t.type = 'Theory'
                    THEN 1
                    ELSE 0
                END
            ) AS theory_entries

        FROM timetable t

        LEFT JOIN semesters sem
            ON sem.semester_id =
               t.semester_id
    ";


    if ($where) {

        $sql .=
            ' WHERE ' .
            implode(
                ' AND ',
                $where
            );
    }


    $rows =
        queryRows(
            $conn,
            $sql,
            $types,
            $values
        );


    jsonOut(
        true,
        'Timetable statistics loaded.',
        [
            'stats' =>
                $rows[0]
                ??
                []
        ]
    );
}


/* ============================================================
   CONFLICT CHECK
============================================================ */

if ($action === 'conflicts') {

    $departmentIds =
        intList(
            $data['department_ids']
            ??
            []
        );

    $semesterNumber =
        trim(
            (string)(
                $data['semester_number']
                ??
                ''
            )
        );


    $where = [];
    $types = '';
    $values = [];


    if ($departmentIds) {

        $where[] =
            't.department_id IN (' .
            placeholders(
                count($departmentIds)
            ) .
            ')';

        $types .= str_repeat(
            'i',
            count($departmentIds)
        );

        foreach ($departmentIds as $id) {
            $values[] = $id;
        }
    }


    if ($semesterNumber !== '') {

        $where[] =
            'sem.semester_number = ?';

        $types .= 's';

        $values[] =
            $semesterNumber;
    }


    $whereSql =
        $where
        ?
        ' WHERE ' .
        implode(
            ' AND ',
            $where
        )
        :
        '';


    /*
     * Faculty conflicts
     */

    $facultySql = "
        SELECT
            t.day,
            t.lecture_slot,
            t.faculty_id,
            f.name AS faculty_name,
            COUNT(*) AS conflict_count

        FROM timetable t

        LEFT JOIN semesters sem
            ON sem.semester_id =
               t.semester_id

        LEFT JOIN faculty f
            ON f.faculty_id =
               t.faculty_id

        $whereSql

        GROUP BY
            t.day,
            t.lecture_slot,
            t.faculty_id,
            f.name

        HAVING COUNT(*) > 1

        ORDER BY
            t.day,
            t.lecture_slot
    ";


    $facultyConflicts =
        queryRows(
            $conn,
            $facultySql,
            $types,
            $values
        );


    /*
     * Division conflicts
     */

    $divisionSql = "
        SELECT
            t.day,
            t.lecture_slot,
            t.division_id,
            d.division_name,
            COUNT(*) AS conflict_count

        FROM timetable t

        LEFT JOIN semesters sem
            ON sem.semester_id =
               t.semester_id

        LEFT JOIN divisions d
            ON d.division_id =
               t.division_id

        $whereSql

        GROUP BY
            t.day,
            t.lecture_slot,
            t.division_id,
            d.division_name

        HAVING COUNT(*) > 1

        ORDER BY
            t.day,
            t.lecture_slot
    ";


    $divisionConflicts =
        queryRows(
            $conn,
            $divisionSql,
            $types,
            $values
        );


    /*
     * Classroom conflicts
     */

    $roomSql = "
        SELECT
            t.day,
            t.lecture_slot,
            t.classroom_id,
            c.room_no,
            COUNT(*) AS conflict_count

        FROM timetable t

        LEFT JOIN semesters sem
            ON sem.semester_id =
               t.semester_id

        LEFT JOIN classrooms c
            ON c.room_id =
               t.classroom_id

        $whereSql

        AND t.classroom_id IS NOT NULL

        GROUP BY
            t.day,
            t.lecture_slot,
            t.classroom_id,
            c.room_no

        HAVING COUNT(*) > 1

        ORDER BY
            t.day,
            t.lecture_slot
    ";


    /*
     * If there was no WHERE clause, the previous query would
     * start with AND. Build it safely.
     */

    if (!$where) {

        $roomSql = "
            SELECT
                t.day,
                t.lecture_slot,
                t.classroom_id,
                c.room_no,
                COUNT(*) AS conflict_count

            FROM timetable t

            LEFT JOIN semesters sem
                ON sem.semester_id =
                   t.semester_id

            LEFT JOIN classrooms c
                ON c.room_id =
                   t.classroom_id

            WHERE
                t.classroom_id IS NOT NULL

            GROUP BY
                t.day,
                t.lecture_slot,
                t.classroom_id,
                c.room_no

            HAVING COUNT(*) > 1

            ORDER BY
                t.day,
                t.lecture_slot
        ";

    }


    $roomConflicts =
        queryRows(
            $conn,
            $roomSql,
            $types,
            $values
        );


    /*
     * Laboratory conflicts
     */

    $labSql = "
        SELECT
            t.day,
            t.lecture_slot,
            t.lab_id,
            l.lab_no,
            COUNT(*) AS conflict_count

        FROM timetable t

        LEFT JOIN semesters sem
            ON sem.semester_id =
               t.semester_id

        LEFT JOIN laboratories l
            ON l.lab_id =
               t.lab_id

        $whereSql

        " . (
            $where
            ? ' AND '
            : ' WHERE '
        ) . "

        t.lab_id IS NOT NULL

        GROUP BY
            t.day,
            t.lecture_slot,
            t.lab_id,
            l.lab_no

        HAVING COUNT(*) > 1

        ORDER BY
            t.day,
            t.lecture_slot
    ";


    $labConflicts =
        queryRows(
            $conn,
            $labSql,
            $types,
            $values
        );


    $totalConflicts =
        count($facultyConflicts)
        +
        count($divisionConflicts)
        +
        count($roomConflicts)
        +
        count($labConflicts);


    jsonOut(
        true,
        $totalConflicts === 0
            ? 'No duplicate faculty, division, classroom or laboratory conflicts were found.'
            : $totalConflicts . ' conflict group(s) found.',
        [
            'conflicts' => [
                'faculty' =>
                    $facultyConflicts,

                'division' =>
                    $divisionConflicts,

                'classroom' =>
                    $roomConflicts,

                'laboratory' =>
                    $labConflicts
            ],

            'total_conflicts' =>
                $totalConflicts
        ]
    );
}


/* ============================================================
   GENERATE USING EXISTING GA
============================================================ */

if ($action === 'generate') {

    $departmentIds =
        intList(
            $data['department_ids']
            ??
            []
        );

    $semesterNumber =
        trim(
            (string)(
                $data['semester_number']
                ??
                ''
            )
        );

    $academicYear =
        trim(
            (string)(
                $data['academic_year']
                ??
                '2026-2027'
            )
        );

    $generationPeriod =
        strtolower(
            trim(
                (string)(
                    $data['generation_period']
                    ??
                    'week'
                )
            )
        );

    $selectedDay =
        trim(
            (string)(
                $data['selected_day']
                ??
                'Monday'
            )
        );


    if (!$departmentIds) {

        jsonOut(
            false,
            'Please select at least one department.',
            [],
            400
        );
    }


    if (
        $semesterNumber === ''
    ) {

        jsonOut(
            false,
            'Please provide a semester number.',
            [],
            400
        );
    }


    if (
        !in_array(
            $generationPeriod,
            ['week', 'day'],
            true
        )
    ) {

        $generationPeriod =
            'week';
    }


    /*
     * Validate departments before executing GA.
     */

    $deptSql = "
        SELECT
            department_id,
            department_name
        FROM departments
        WHERE department_id IN (
            " .
            placeholders(
                count($departmentIds)
            )
            .
            "
        )
    ";


    $departments =
        queryRows(
            $conn,
            $deptSql,
            str_repeat(
                'i',
                count($departmentIds)
            ),
            $departmentIds
        );


    if (
        count($departments)
        !==
        count($departmentIds)
    ) {

        jsonOut(
            false,
            'One or more selected departments were not found.',
            [],
            400
        );
    }


    /*
     * IMPORTANT:
     *
     * We call YOUR EXISTING GA processor.
     * We do not duplicate or replace the algorithm.
     *
     * The generator already expects:
     * department_ids[]
     * semester_number
     * academic_year
     * generation_period
     * selected_day
     * GA settings
     */


    $postFields = [];


    foreach (
        $departmentIds
        as $departmentId
    ) {

        $postFields[
            'department_ids[]'
        ][] =
            $departmentId;
    }


    $postFields['semester_number'] =
        $semesterNumber;

    $postFields['academic_year'] =
        $academicYear;

    $postFields['generation_mode'] =
        'all';

    $postFields['generation_period'] =
        $generationPeriod;

    $postFields['selected_day'] =
        $selectedDay;

    /*
     * Use moderate defaults so AI generation
     * doesn't become unnecessarily slow.
     */

    $postFields['population_size'] =
        (int)(
            $data['population_size']
            ??
            30
        );

    $postFields['generations'] =
        (int)(
            $data['generations']
            ??
            40
        );

    $postFields['mutation_rate'] =
        (float)(
            $data['mutation_rate']
            ??
            0.12
        );

    $postFields['crossover_rate'] =
        (float)(
            $data['crossover_rate']
            ??
            0.85
        );


    /*
     * Convert department_ids[] correctly
     * for cURL.
     */

    $encodedFields = [];

    foreach (
        $departmentIds
        as $departmentId
    ) {

        $encodedFields[] =
            'department_ids%5B%5D=' .
            urlencode(
                (string)$departmentId
            );
    }


    $encodedFields[] =
        'semester_number=' .
        urlencode(
            $semesterNumber
        );

    $encodedFields[] =
        'academic_year=' .
        urlencode(
            $academicYear
        );

    $encodedFields[] =
        'generation_mode=all';

    $encodedFields[] =
        'generation_period=' .
        urlencode(
            $generationPeriod
        );

    $encodedFields[] =
        'selected_day=' .
        urlencode(
            $selectedDay
        );

    $encodedFields[] =
        'population_size=' .
        urlencode(
            (string)$postFields['population_size']
        );

    $encodedFields[] =
        'generations=' .
        urlencode(
            (string)$postFields['generations']
        );

    $encodedFields[] =
        'mutation_rate=' .
        urlencode(
            (string)$postFields['mutation_rate']
        );

    $encodedFields[] =
        'crossover_rate=' .
        urlencode(
            (string)$postFields['crossover_rate']
        );


    /*
     * Build the live/local application URL instead of hardcoding
     * localhost. On Render, APP_BASE_URL can be set to the public
     * service URL; otherwise use the current request host/proxy scheme.
     */
    $baseUrl = rtrim(
        (string)(getenv('APP_BASE_URL') ?: ''),
        '/'
    );

    if ($baseUrl === '') {
        $forwardedProto = strtolower(
            trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0])
        );

        $isHttps = (
            $forwardedProto === 'https' ||
            (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        );

        $scheme = $isHttps ? 'https' : 'http';
        $host = trim((string)($_SERVER['HTTP_HOST'] ?? 'localhost'));

        if ($host === '') {
            jsonOut(false, 'Unable to determine application host for GA generation.', [], 500);
        }

        $basePath = (
            $host === 'localhost' ||
            str_starts_with($host, 'localhost:')
        ) ? '/university_timetable' : '';

        $baseUrl = $scheme . '://' . $host . $basePath;
    }

    $url = $baseUrl .
        '/admin/timetable/process_generate_ga_optimized.php';


    $ch =
        curl_init($url);


    curl_setopt_array(
        $ch,
        [
            CURLOPT_POST =>
                true,

            CURLOPT_POSTFIELDS =>
                implode(
                    '&',
                    $encodedFields
                ),

            CURLOPT_RETURNTRANSFER =>
                true,

            CURLOPT_FOLLOWLOCATION =>
                true,

            CURLOPT_CONNECTTIMEOUT =>
                5,

            CURLOPT_TIMEOUT =>
                120,

            CURLOPT_HTTPHEADER =>
                [
                    'Content-Type: application/x-www-form-urlencoded',
                    // Preserve the signed-in user's session for the internal processor.
                    'Cookie: ' . (string)($_SERVER['HTTP_COOKIE'] ?? '')
                ]
        ]
    );


    $processorResponse =
        curl_exec($ch);

    $curlError =
        curl_error($ch);

    $httpCode =
        (int)curl_getinfo(
            $ch,
            CURLINFO_HTTP_CODE
        );


    curl_close($ch);


    if (
        $processorResponse === false
        ||
        $curlError !== ''
    ) {

        jsonOut(
            false,
            'Could not run the GA generator: ' .
            ($curlError ?: 'Unknown connection error'),
            [],
            502
        );
    }


    if (
        $httpCode >= 400
    ) {

        jsonOut(
            false,
            'GA generator returned HTTP ' .
            $httpCode,
            [
                'generator_response' =>
                    strip_tags(
                        substr(
                            $processorResponse,
                            0,
                            1000
                        )
                    )
            ],
            502
        );
    }


    /*
     * The existing processor returns HTML.
     *
     * We don't trust Gemini to decide whether generation
     * succeeded. Instead, we query the actual database
     * after the processor finishes.
     */

    $verifyWhere = [
        't.department_id IN (' .
        placeholders(
            count($departmentIds)
        ) .
        ')',

        'sem.semester_number = ?'
    ];


    $verifyTypes =
        str_repeat(
            'i',
            count($departmentIds)
        ) . 's';


    $verifyValues =
        array_merge(
            $departmentIds,
            [$semesterNumber]
        );


    $verifySql = "
        SELECT
            t.timetable_id,
            t.department_id,
            dep.department_name,
            t.semester_id,
            sem.semester_number,
            t.division_id,
            d.division_name,
            t.day,
            t.lecture_slot,
            t.subject_id,
            s.subject_name,
            s.subject_code,
            t.faculty_id,
            f.name AS faculty_name,
            t.classroom_id,
            c.room_no,
            t.lab_id,
            l.lab_no,
            t.type

        FROM timetable t

        LEFT JOIN departments dep
            ON dep.department_id =
               t.department_id

        LEFT JOIN semesters sem
            ON sem.semester_id =
               t.semester_id

        LEFT JOIN divisions d
            ON d.division_id =
               t.division_id

        LEFT JOIN subjects s
            ON s.subject_id =
               t.subject_id

        LEFT JOIN faculty f
            ON f.faculty_id =
               t.faculty_id

        LEFT JOIN classrooms c
            ON c.room_id =
               t.classroom_id

        LEFT JOIN laboratories l
            ON l.lab_id =
               t.lab_id

        WHERE
            " .
            implode(
                ' AND ',
                $verifyWhere
            ) .
            "

        ORDER BY
            d.division_name,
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
    ";


    $entries =
        queryRows(
            $conn,
            $verifySql,
            $verifyTypes,
            $verifyValues
        );


    jsonOut(
        true,
        'Timetable generated successfully.',
        [
            'generated' =>
                true,

            'entry_count' =>
                count($entries),

            'entries' =>
                $entries
        ]
    );
}


/* ============================================================
   UNKNOWN ACTION
============================================================ */

jsonOut(
    false,
    'Unknown timetable AI action: ' .
    $action,
    [],
    400
);