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

session_start();

try {

    /*
    |--------------------------------------------------------------------------
    | DATABASE CONNECTION
    |--------------------------------------------------------------------------
    */

    if (isset($conn) && $conn instanceof mysqli) {
        $db = $conn;
    } elseif (isset($mysqli) && $mysqli instanceof mysqli) {
        $db = $mysqli;
    } else {
        throw new Exception('Database connection variable not found.');
    }

    /*
    |--------------------------------------------------------------------------
    | GET STUDENT ID
    |--------------------------------------------------------------------------
    */

    $studentId = 0;

    // Student session
    if (!empty($_SESSION['student_id'])) {

        $studentId = (int) $_SESSION['student_id'];

    }

    // User session
    elseif (!empty($_SESSION['user_id'])) {

        $userId = (int) $_SESSION['user_id'];

        $stmt = $db->prepare("
            SELECT student_id
            FROM users
            WHERE user_id = ?
            LIMIT 1
        ");

        if ($stmt) {

            $stmt->bind_param('i', $userId);
            $stmt->execute();

            $result = $stmt->get_result();
            $row = $result->fetch_assoc();

            if ($row && !empty($row['student_id'])) {
                $studentId = (int) $row['student_id'];
            }

            $stmt->close();
        }
    }

    /*
    |--------------------------------------------------------------------------
    | TESTING
    |--------------------------------------------------------------------------
    |
    | Example:
    | student_timetable.php?student_id=1
    |
    */

    if ($studentId <= 0 && isset($_GET['student_id'])) {
        $studentId = (int) $_GET['student_id'];
    }

    if ($studentId <= 0) {

        http_response_code(401);

        echo json_encode([
            'success' => false,
            'message' => 'Student ID is required.'
        ], JSON_PRETTY_PRINT);

        exit;
    }

    /*
    |--------------------------------------------------------------------------
    | GET STUDENT INFORMATION
    |--------------------------------------------------------------------------
    |
    | NEW STRUCTURE:
    |
    | department_id -> Department
    | program_id    -> FYCS / SYCS / TYCS / FYIT etc.
    | semester_id   -> Semester
    | section       -> A / B / C / NULL
    |
    */

    $stmt = $db->prepare("
        SELECT

            s.student_id,
            s.roll_no,
            s.name,
            s.email,

            s.department_id,
            s.program_id,
            s.semester_id,
            s.section,

            d.department_name,

            sem.semester_number,

            dv.division_id AS program_id_from_divisions,
            dv.division_name AS program_name,
            dv.year_level,
            dv.course_type

        FROM students s

        LEFT JOIN departments d
            ON d.department_id = s.department_id

        LEFT JOIN semesters sem
            ON sem.semester_id = s.semester_id

        LEFT JOIN divisions dv
            ON dv.division_id = s.program_id

        WHERE s.student_id = ?

        LIMIT 1
    ");

    if (!$stmt) {

        throw new Exception(
            'Student query preparation failed: ' .
            mysqli_error($db)
        );
    }

    $stmt->bind_param('i', $studentId);
    $stmt->execute();

    $studentResult = $stmt->get_result();
    $student = $studentResult->fetch_assoc();

    $stmt->close();

    /*
    |--------------------------------------------------------------------------
    | STUDENT NOT FOUND
    |--------------------------------------------------------------------------
    */

    if (!$student) {

        http_response_code(404);

        echo json_encode([
            'success' => false,
            'message' => 'Student record not found.',
            'student_id' => $studentId
        ], JSON_PRETTY_PRINT);

        exit;
    }

    /*
    |--------------------------------------------------------------------------
    | STUDENT ACADEMIC DATA
    |--------------------------------------------------------------------------
    */

    $departmentId = (int) ($student['department_id'] ?? 0);

    $programId = (int) ($student['program_id'] ?? 0);

    $semesterId = (int) ($student['semester_id'] ?? 0);

    $studentSection = trim(
        (string) ($student['section'] ?? '')
    );

    /*
    |--------------------------------------------------------------------------
    | NULL SECTION HANDLING
    |--------------------------------------------------------------------------
    |
    | Empty section means:
    |
    | NO DIVISION / NO SECTION
    |
    */

    if ($studentSection === '') {
        $studentSection = null;
    }

    /*
    |--------------------------------------------------------------------------
    | VALIDATE ACADEMIC MAPPING
    |--------------------------------------------------------------------------
    */

    if ($departmentId <= 0) {

        throw new Exception(
            'Student is not assigned to a department.'
        );
    }

    if ($programId <= 0) {

        throw new Exception(
            'Student is not assigned to a program/class.'
        );
    }

    if ($semesterId <= 0) {

        throw new Exception(
            'Student is not assigned to a semester.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | GET TIMETABLE
    |--------------------------------------------------------------------------
    |
    | IMPORTANT:
    |
    | timetable.division_id stores the PROGRAM/CLASS ID.
    |
    | Example:
    |
    | division_id = 1 -> FYCS
    | division_id = 3 -> SYCS
    | division_id = 5 -> TYCS
    |
    | timetable.section stores optional A/B/C/etc.
    |
    | NULL section means the timetable is common to the
    | entire program.
    |
    */

    $stmt = $db->prepare("
        SELECT

            t.timetable_id,

            t.day,
            t.lecture_slot,
            t.type,

            t.department_id,
            t.semester_id,
            t.division_id,
            t.section,

            s.subject_id,
            s.subject_name,

            f.faculty_id,
            f.name AS faculty_name,

            c.room_id,
            c.room_no,
            c.room_name,

            l.lab_id,
            l.lab_name,

            dv.division_name AS program_name,
            dv.year_level,
            dv.course_type

        FROM timetable t

        LEFT JOIN subjects s
            ON s.subject_id = t.subject_id

        LEFT JOIN faculty f
            ON f.faculty_id = t.faculty_id

        LEFT JOIN classrooms c
            ON c.room_id = t.classroom_id

        LEFT JOIN laboratories l
            ON l.lab_id = t.lab_id

        LEFT JOIN divisions dv
            ON dv.division_id = t.division_id

        WHERE t.department_id = ?

          AND t.semester_id = ?

          AND t.division_id = ?

          /*
          | MySQL NULL-safe comparison.
          |
          | If student section = NULL:
          |     timetable section must also be NULL.
          |
          | If student section = A:
          |     timetable section must be A.
          |
          */

          AND t.section <=> ?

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

            t.lecture_slot,

            t.timetable_id
    ");

    if (!$stmt) {

        throw new Exception(
            'Timetable query preparation failed: ' .
            mysqli_error($db)
        );
    }

    /*
    |--------------------------------------------------------------------------
    | BIND PARAMETERS
    |--------------------------------------------------------------------------
    */

    $stmt->bind_param(
        'iiis',
        $departmentId,
        $semesterId,
        $programId,
        $studentSection
    );

    $stmt->execute();

    $result = $stmt->get_result();

    /*
    |--------------------------------------------------------------------------
    | ORGANIZE TIMETABLE BY DAY
    |--------------------------------------------------------------------------
    */

    $timetable = [
        'Monday'    => [],
        'Tuesday'   => [],
        'Wednesday' => [],
        'Thursday'  => [],
        'Friday'    => [],
        'Saturday'  => [],
        'Sunday'    => []
    ];

    while ($row = $result->fetch_assoc()) {

        $day = $row['day'] ?? 'Other';

        if (!isset($timetable[$day])) {
            $timetable[$day] = [];
        }

        /*
        |--------------------------------------------------------------------------
        | ROOM / LAB
        |--------------------------------------------------------------------------
        */

        $room = '';

        $type = strtolower(
            trim((string) ($row['type'] ?? ''))
        );

        if ($type === 'practical') {

            if (!empty($row['lab_name'])) {

                $room = $row['lab_name'];

            } elseif (!empty($row['room_no'])) {

                $room = $row['room_no'];

            } elseif (!empty($row['room_name'])) {

                $room = $row['room_name'];
            }

        } else {

            if (!empty($row['room_no'])) {

                $room = $row['room_no'];

            } elseif (!empty($row['room_name'])) {

                $room = $row['room_name'];
            }
        }

        /*
        |--------------------------------------------------------------------------
        | ADD TIMETABLE ENTRY
        |--------------------------------------------------------------------------
        */

        $timetable[$day][] = [

            'timetable_id' =>
                (int) $row['timetable_id'],

            'lecture_slot' =>
                $row['lecture_slot'],

            'subject_id' =>
                !empty($row['subject_id'])
                    ? (int) $row['subject_id']
                    : null,

            'subject' =>
                $row['subject_name'] ?? 'Unknown Subject',

            'faculty_id' =>
                !empty($row['faculty_id'])
                    ? (int) $row['faculty_id']
                    : null,

            'faculty' =>
                $row['faculty_name'] ?? 'Not Assigned',

            'room' =>
                $room !== ''
                    ? $room
                    : 'Not Assigned',

            'type' =>
                $row['type'] ?? 'Theory',

            'program' =>
                $row['program_name'] ?? null,

            'section' =>
                $row['section'] ?? null
        ];
    }

    $stmt->close();

    /*
    |--------------------------------------------------------------------------
    | COUNT CLASSES
    |--------------------------------------------------------------------------
    */

    $totalClasses = 0;

    foreach ($timetable as $dayClasses) {
        $totalClasses += count($dayClasses);
    }

    /*
    |--------------------------------------------------------------------------
    | RESPONSE
    |--------------------------------------------------------------------------
    */

    echo json_encode([

        'success' => true,

        'student' => [

            'student_id' =>
                (int) $student['student_id'],

            'roll_no' =>
                $student['roll_no'] ?? '',

            'name' =>
                $student['name'] ?? '',

            'email' =>
                $student['email'] ?? '',

            'department_id' =>
                $departmentId,

            'department' =>
                $student['department_name'] ?? '',

            'program_id' =>
                $programId,

            'program' =>
                $student['program_name'] ?? '',

            'year_level' =>
                $student['year_level'] ?? '',

            'course_type' =>
                $student['course_type'] ?? '',

            'semester_id' =>
                $semesterId,

            'semester' =>
                !empty($student['semester_number'])
                    ? 'Semester ' . $student['semester_number']
                    : '',

            'section' =>
                $studentSection,

            /*
            | Backward-compatible field.
            |
            | This will now represent the optional section,
            | not FYCS/SYCS/TYCS.
            */

            'division' =>
                $studentSection

        ],

        'timetable' =>
            $timetable,

        'total_classes' =>
            $totalClasses,

        'message' =>
            $totalClasses > 0
                ? 'Timetable loaded successfully.'
                : 'No timetable classes found for this student.'

    ], JSON_PRETTY_PRINT);

} catch (Throwable $e) {

    http_response_code(500);

    echo json_encode([

        'success' => false,

        'message' =>
            'Unable to load timetable.',

        'error' =>
            $e->getMessage()

    ], JSON_PRETTY_PRINT);
}