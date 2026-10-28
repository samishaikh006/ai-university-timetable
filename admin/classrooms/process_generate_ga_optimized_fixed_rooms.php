<?php

/**
 * AI UNIVERSITY TIMETABLE SYSTEM
 *
 * Genetic Algorithm Engine
 *
 * Supports:
 * - Computer Science
 * - Information Technology
 * - CS + IT combined
 * - Semester 1 - 6
 * - Whole week
 * - One day
 * - All divisions
 * - Faculty conflicts
 * - Room conflicts
 * - Lab conflicts
 * - Faculty availability
 * - Practical 2-slot continuity
 */


/* =====================================================
   DATABASE
===================================================== */

require_once __DIR__ . '/../../config/database.php';


if (session_status() === PHP_SESSION_NONE) {
    session_start();
}


error_reporting(E_ALL);
ini_set('display_errors', '1');


/* =====================================================
   FUNCTIONS
===================================================== */

function h($value)
{
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        'UTF-8'
    );
}


function failMessage($message)
{
    echo '
    <div class="container-fluid py-4">

        <div class="alert alert-danger">

            <h5 class="fw-bold">
                ❌ Timetable Generation Error
            </h5>

            ' . $message . '

        </div>

    </div>';

    exit;
}


function sqlIntList($values)
{
    return implode(
        ',',
        array_map('intval', $values)
    );
}


function timeToMinutes($time)
{
    $parts =
        array_map(
            'intval',
            explode(':', (string)$time)
        );

    return
        ($parts[0] * 60)
        +
        ($parts[1] ?? 0);
}


function facultyAvailable(
    $availability,
    $facultyId,
    $day,
    $slot
) {

    $key =
        (int)$facultyId
        . '|'
        . strtolower($day)
        . '|'
        . (int)$slot;

    return
        !isset($availability[$key])
        ||
        $availability[$key] == 1;
}


function conflictWithFixed(
    $fixedSchedule,
    $gene,
    $slotOffset = 0
) {

    $slot =
        $gene['slot']
        +
        $slotOffset;

    foreach ($fixedSchedule as $entry) {

        if (
            $entry['day'] !== $gene['day']
            ||
            (int)$entry['lecture_slot'] !== $slot
        ) {
            continue;
        }


        if (
            (int)$entry['faculty_id']
            ===
            (int)$gene['faculty_id']
        ) {
            return true;
        }


        if (
            !empty($gene['classroom_id'])
            &&
            (int)$entry['classroom_id']
            ===
            (int)$gene['classroom_id']
        ) {
            return true;
        }


        if (
            !empty($gene['lab_id'])
            &&
            (int)$entry['lab_id']
            ===
            (int)$gene['lab_id']
        ) {
            return true;
        }

    }


    return false;
}


/* =====================================================
   INPUT
===================================================== */

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {

    failMessage(
        'Invalid generation request.'
    );

}


$departmentIds = array_values(
    array_unique(
        array_filter(
            array_map(
                'intval',
                $_POST['department_ids'] ?? []
            ),
            fn($v) => $v > 0
        )
    )
);

/* Backward compatibility */
if (
    !$departmentIds &&
    !empty($_POST['department_id'])
) {
    $departmentIds = [
        (int)$_POST['department_id']
    ];
}


/* ------------------------------------------------------------
   SEMESTER
------------------------------------------------------------ */

$semesterId = (int)(
    $_POST['semester_id'] ?? 0
);

$semesterNumber = trim(
    (string)(
        $_POST['semester_number'] ?? ''
    )
);

$academicYear = trim(
    (string)(
        $_POST['academic_year'] ?? ''
    )
);


/* ------------------------------------------------------------
   GENERATION OPTIONS
------------------------------------------------------------ */

$generationMode =
    $_POST['generation_mode'] ?? 'all';

$generationPeriod =
    $_POST['generation_period'] ?? 'week';

$selectedDay =
    trim(
        (string)(
            $_POST['selected_day'] ?? 'Monday'
        )
    );


/* ------------------------------------------------------------
   GA SETTINGS
------------------------------------------------------------ */

$populationSize = max(
    20,
    min(
        80,
        (int)(
            $_POST['population_size'] ?? 30
        )
    )
);

$generations = max(
    20,
    min(
        150,
        (int)(
            $_POST['generations'] ?? 60
        )
    )
);

$mutationRate = max(
    0,
    min(
        1,
        (float)(
            $_POST['mutation_rate'] ?? 0.12
        )
    )
);

$crossoverRate = max(
    0,
    min(
        1,
        (float)(
            $_POST['crossover_rate'] ?? 0.85
        )
    )
);


$generationPeriod =
    $_POST['generation_period']
    ??
    'week';


$selectedDay =
    trim(
        (string)(
            $_POST['selected_day']
            ?? 'Monday'
        )
    );


/* =====================================================
   VALIDATION
===================================================== */

if (!$departmentIds) {

    failMessage(
        'Please select at least one department.'
    );

}


if (
    $semesterNumber === ''
    &&
    $semesterId <= 0
) {

    failMessage(
        'Please select a semester.'
    );

}


if ($academicYear === '') {

    failMessage(
        'Academic year is required.'
    );

}


if (
    !in_array(
        $generationPeriod,
        ['day', 'week'],
        true
    )
) {

    $generationPeriod = 'week';

}


$allowedDays = [
    'Monday',
    'Tuesday',
    'Wednesday',
    'Thursday',
    'Friday',
    'Saturday'
];


if (
    !in_array(
        $selectedDay,
        $allowedDays,
        true
    )
) {

    $selectedDay = 'Monday';

}


/* =====================================================
   DEPARTMENTS
===================================================== */

$deptList =
    sqlIntList($departmentIds);


$deptResult =
    mysqli_query(
        $conn,
        "SELECT department_id, department_name
         FROM departments
         WHERE department_id IN ($deptList)"
    );


if (!$deptResult) {

    failMessage(
        'Unable to load departments: '
        .
        h(mysqli_error($conn))
    );

}


$deptNames = [];


while (
    $row =
        mysqli_fetch_assoc($deptResult)
) {

    $deptNames[
        (int)$row['department_id']
    ] =
        $row['department_name'];

}


if (
    count($deptNames)
    !==
    count($departmentIds)
) {

    failMessage(
        'One or more selected departments were not found.'
    );

}


/* =====================================================
   SEMESTER
===================================================== */

$semester = null;


if ($semesterNumber !== '') {

    $semesterNumberEsc =
        mysqli_real_escape_string(
            $conn,
            $semesterNumber
        );


    $sql = "
        SELECT
            semester_id,
            semester_number,
            academic_year
        FROM semesters
        WHERE semester_number =
              '$semesterNumberEsc'
        ORDER BY semester_id
        LIMIT 1
    ";


    $result =
        mysqli_query(
            $conn,
            $sql
        );


    if ($result) {

        $semester =
            mysqli_fetch_assoc($result);

    }


    if (!$semester) {

        failMessage(
            'Semester '
            .
            h($semesterNumber)
            .
            ' was not found.'
        );

    }


    $semesterId =
        (int)$semester['semester_id'];

} else {

    $stmt =
        mysqli_prepare(
            $conn,
            "SELECT
                semester_id,
                semester_number,
                academic_year
             FROM semesters
             WHERE semester_id = ?
             LIMIT 1"
        );


    mysqli_stmt_bind_param(
        $stmt,
        'i',
        $semesterId
    );


    mysqli_stmt_execute($stmt);


    $result =
        mysqli_stmt_get_result($stmt);


    $semester =
        mysqli_fetch_assoc($result);


    mysqli_stmt_close($stmt);


    if (!$semester) {

        failMessage(
            'Selected semester was not found.'
        );

    }


    $semesterNumber =
        (string)$semester['semester_number'];

}


/* =====================================================
   DIVISIONS
===================================================== */

$semesterNumberEsc =
    mysqli_real_escape_string(
        $conn,
        $semesterNumber
    );


$divisionSql = "

    SELECT
        d.division_id,
        d.division_name,
        d.department_id,
        d.semester_id,
        d.year_level,
        d.course_type,
        s.semester_number

    FROM divisions d

    INNER JOIN semesters s
        ON s.semester_id = d.semester_id

    WHERE
        d.department_id IN ($deptList)

        AND CAST(
            s.semester_number
            AS CHAR
        ) = '$semesterNumberEsc'

        AND d.status = 'Active'

    ORDER BY
        d.department_id,
        d.division_name,
        d.division_id

";


$divisionResult =
    mysqli_query(
        $conn,
        $divisionSql
    );


if (!$divisionResult) {

    failMessage(
        'Unable to load divisions: '
        .
        h(mysqli_error($conn))
    );

}


$divisions = [];


while (
    $row =
        mysqli_fetch_assoc($divisionResult)
) {

    $divisions[] = $row;

}


if (!$divisions) {

    failMessage(
        'No active divisions found for Semester '
        .
        h($semesterNumber)
        .
        ' in the selected department(s).'
    );

}


$selectedDivisionIds =
    array_map(
        fn($r) => (int)$r['division_id'],
        $divisions
    );


/* =====================================================
   TIMETABLE SETTINGS
===================================================== */

$settingsResult =
    mysqli_query(
        $conn,
        "SELECT *
         FROM timetable_settings
         LIMIT 1"
    );


if (
    !$settingsResult
    ||
    mysqli_num_rows($settingsResult) === 0
) {

    failMessage(
        'Timetable settings were not found.'
    );

}


$settings =
    mysqli_fetch_assoc(
        $settingsResult
    );


$workingDays =
    max(
        1,
        min(
            6,
            (int)(
                $settings['working_days']
                ??
                6
            )
        )
    );


$lecturesPerDay =
    max(
        1,
        min(
            6,
            (int)(
                $settings['lectures_per_day']
                ??
                6
            )
        )
    );


$collegeStart =
    $settings['college_start']
    ??
    '07:30:00';


$lunchStart =
    $settings['lunch_start']
    ??
    null;


$lunchEnd =
    $settings['lunch_end']
    ??
    null;


$lectureDuration =
    max(
        1,
        (int)(
            $settings['lecture_duration']
            ??
            60
        )
    );


$days =
    array_slice(
        $allowedDays,
        0,
        $workingDays
    );


if ($generationPeriod === 'day') {

    if (
        !in_array(
            $selectedDay,
            $days,
            true
        )
    ) {

        failMessage(
            h($selectedDay)
            .
            ' is not configured as a working day.'
        );

    }


    $activeDays = [
        $selectedDay
    ];

} else {

    $activeDays = $days;

}


$startMinutes =
    timeToMinutes(
        $collegeStart
    );


$lunchStartMinutes =
    $lunchStart
    ?
    timeToMinutes($lunchStart)
    :
    null;


$lunchEndMinutes =
    $lunchEnd
    ?
    timeToMinutes($lunchEnd)
    :
    null;


/* =====================================================
   ROOMS
===================================================== */

$classrooms = [];


$roomResult =
    mysqli_query(
        $conn,
        "SELECT
            room_id,
            room_no,
            room_name,
            capacity,
            floor,
            room_type
         FROM classrooms
         WHERE status='Active'
         ORDER BY room_id"
    );


while (
    $roomResult
    &&
    ($r = mysqli_fetch_assoc($roomResult))
) {

    $classrooms[
        (int)$r['room_id']
    ] = $r;

}


if (!$classrooms) {

    failMessage(
        'No active classrooms are available.'
    );

}


/* =====================================================
   FIXED CLASSROOM PER DIVISION
===================================================== */

/*
 * Optional permanent classroom assignment per division.
 * Theory sessions for a division use this classroom.
 * Practical sessions continue to use laboratories.
 */
$fixedRoomMap = [];

$fixedRoomTableCheck = mysqli_query(
    $conn,
    "SHOW TABLES LIKE 'division_classroom_assignments'"
);

if (
    $fixedRoomTableCheck
    &&
    mysqli_num_rows($fixedRoomTableCheck) > 0
) {

    $fixedRoomResult = mysqli_query(
        $conn,
        "SELECT
            a.division_id,
            a.classroom_id
         FROM division_classroom_assignments a
         INNER JOIN classrooms c
             ON c.room_id = a.classroom_id
         WHERE c.status = 'Active'"
    );

    while (
        $fixedRoomResult
        &&
        ($fixedRoom = mysqli_fetch_assoc($fixedRoomResult))
    ) {

        $fixedRoomMap[(int)$fixedRoom['division_id']] =
            (int)$fixedRoom['classroom_id'];

    }

}


/* =====================================================
   LABS
===================================================== */

$laboratories = [];


$labResult =
    mysqli_query(
        $conn,
        "SELECT
            lab_id,
            lab_no,
            lab_name,
            capacity,
            computers,
            floor
         FROM laboratories
         WHERE status='Active'
         ORDER BY lab_id"
    );


while (
    $labResult
    &&
    ($r = mysqli_fetch_assoc($labResult))
) {

    $laboratories[
        (int)$r['lab_id']
    ] = $r;

}


/* =====================================================
   FACULTY AVAILABILITY
===================================================== */

$availability = [];


$avResult =
    mysqli_query(
        $conn,
        "SELECT
            faculty_id,
            day,
            lecture_slot,
            available
         FROM faculty_availability"
    );


while (
    $avResult
    &&
    ($r = mysqli_fetch_assoc($avResult))
) {

    $key =
        (int)$r['faculty_id']
        .
        '|'
        .
        strtolower(
            trim($r['day'])
        )
        .
        '|'
        .
        (int)$r['lecture_slot'];


    $availability[$key] =
        (int)$r['available'];

}


/* =====================================================
   FACULTY CANDIDATES
===================================================== */

function facultyCandidates(
    $conn,
    $subjectId,
    $divisionId,
    $fallbackFacultyId = 0
) {

    $ids = [];


    $stmt =
        mysqli_prepare(
            $conn,
            "SELECT faculty_id
             FROM faculty_subjects
             WHERE subject_id = ?
             AND
             (
                division_id = ?
                OR division_id IS NULL
             )
             ORDER BY faculty_id"
        );


    if ($stmt) {

        mysqli_stmt_bind_param(
            $stmt,
            'ii',
            $subjectId,
            $divisionId
        );


        mysqli_stmt_execute(
            $stmt
        );


        $result =
            mysqli_stmt_get_result(
                $stmt
            );


        while (
            $result
            &&
            ($r = mysqli_fetch_assoc($result))
        ) {

            $ids[] =
                (int)$r['faculty_id'];

        }


        mysqli_stmt_close($stmt);

    }


    if (
        !$ids
        &&
        $fallbackFacultyId > 0
    ) {

        $ids[] =
            $fallbackFacultyId;

    }


    return array_values(
        array_unique($ids)
    );

}


/* =====================================================
   BUILD SESSIONS
===================================================== */

$sessions = [];

$warnings = [];


foreach ($divisions as $division) {

    $divisionId =
        (int)$division['division_id'];


    $semesterForDivision =
        (int)$division['semester_id'];


    /* Subjects mapped through subject_divisions */

    $subjectSql = "

        SELECT DISTINCT s.*

        FROM subjects s

        INNER JOIN subject_divisions sd
            ON sd.subject_id = s.subject_id

        WHERE sd.division_id =
              $divisionId

        ORDER BY
            s.subject_name,
            s.subject_id

    ";


    $subjectResult =
        mysqli_query(
            $conn,
            $subjectSql
        );


    if (!$subjectResult) {

        failMessage(
            'Unable to load subjects for '
            .
            h($division['division_name'])
            .
            ': '
            .
            h(mysqli_error($conn))
        );

    }


    $subjects = [];


    while (
        $s =
            mysqli_fetch_assoc(
                $subjectResult
            )
    ) {

        $subjects[] = $s;

    }


    /* Legacy fallback */

    if (!$subjects) {

        $legacy =
            mysqli_query(
                $conn,
                "SELECT *
                 FROM subjects
                 WHERE division_id =
                       $divisionId
                 ORDER BY
                    subject_name,
                    subject_id"
            );


        while (
            $legacy
            &&
            ($s = mysqli_fetch_assoc($legacy))
        ) {

            $subjects[] = $s;

        }

    }


    if (!$subjects) {

        $warnings[] =
            'No subjects mapped to '
            .
            $division['division_name'];

        continue;

    }


    foreach ($subjects as $subject) {

        $subjectId =
            (int)$subject['subject_id'];


        $fallbackFaculty =
            isset($subject['faculty_id'])
            ?
            (int)$subject['faculty_id']
            :
            0;


        $facultyIds =
            facultyCandidates(
                $conn,
                $subjectId,
                $divisionId,
                $fallbackFaculty
            );


        if (!$facultyIds) {

            $warnings[] =
                'No faculty mapped for '
                .
                $subject['subject_name']
                .
                ' ('
                .
                $division['division_name']
                .
                ')';

            continue;

        }


        $theoryCount =
            max(
                0,
                (int)(
                    $subject['lectures_per_week']
                    ??
                    0
                )
            );


        $practicalHours =
            max(
                0,
                (int)(
                    $subject['practical_hours']
                    ??
                    0
                )
            );


        if ($generationPeriod === 'day') {

            $theorySessions =
                min(
                    1,
                    $theoryCount
                );


            $practicalBlocks =
                min(
                    1,
                    (int)ceil(
                        $practicalHours / 2
                    )
                );

        } else {

            $theorySessions =
                $theoryCount;


            $practicalBlocks =
                (int)ceil(
                    $practicalHours / 2
                );

        }


        /* Theory */

        for (
            $i = 0;
            $i < $theorySessions;
            $i++
        ) {

            $sessions[] = [

                'uid' =>
                    count($sessions) + 1,

                'division_id' =>
                    $divisionId,

                'semester_id' =>
                    $semesterForDivision,

                'subject_id' =>
                    $subjectId,

                'subject_name' =>
                    $subject['subject_name'],

                'faculty_ids' =>
                    $facultyIds,

                'type' =>
                    'Theory',

                'duration' =>
                    1

            ];

        }


        /* Practical */

        for (
            $i = 0;
            $i < $practicalBlocks;
            $i++
        ) {

            $sessions[] = [

                'uid' =>
                    count($sessions) + 1,

                'division_id' =>
                    $divisionId,

                'semester_id' =>
                    $semesterForDivision,

                'subject_id' =>
                    $subjectId,

                'subject_name' =>
                    $subject['subject_name'],

                'faculty_ids' =>
                    $facultyIds,

                'type' =>
                    'Practical',

                'duration' =>
                    2

            ];

        }

    }

}


if (!$sessions) {

    failMessage(
        'No schedulable lectures or practicals were found.'
    );

}


if (
    !$laboratories
    &&
    array_filter(
        $sessions,
        fn($s) =>
            $s['type'] === 'Practical'
    )
) {

    failMessage(
        'Practical sessions exist but no active laboratories are available.'
    );

}


/* =====================================================
   FIXED TIMETABLE
===================================================== */

$fixedSchedule = [];


$dayListSql =
    "'"
    .
    implode(
        "','",
        array_map(
            fn($d) =>
                mysqli_real_escape_string(
                    $conn,
                    $d
                ),
            $activeDays
        )
    )
    .
    "'";


$fixedResult =
    mysqli_query(
        $conn,
        "SELECT
            department_id,
            semester_id,
            division_id,
            day,
            lecture_slot,
            subject_id,
            faculty_id,
            classroom_id,
            lab_id,
            type
         FROM timetable
         WHERE day IN ($dayListSql)"
    );


while (
    $fixedResult
    &&
    ($r = mysqli_fetch_assoc($fixedResult))
) {

    if (
        in_array(
            (int)$r['division_id'],
            $selectedDivisionIds,
            true
        )
    ) {

        continue;

    }


    $fixedSchedule[] =
        $r;

}


/* =====================================================
   RANDOM GENE
===================================================== */

function randomGeneForSession(
    $session,
    $activeDays,
    $slotRange,
    $classrooms,
    $laboratories,
    $fixedRoomMap = []
) {

    $day =
        $activeDays[
            array_rand($activeDays)
        ];


    $slot =
        $slotRange[
            array_rand($slotRange)
        ];


    $faculty =
        $session['faculty_ids'][
            array_rand(
                $session['faculty_ids']
            )
        ];


    $room = null;
    $lab = null;


    if (
        $session['type']
        ===
        'Theory'
    ) {

        $fixedRoomId =
            $fixedRoomMap[(int)$session['division_id']]
            ?? null;

        if (
            $fixedRoomId !== null
            &&
            isset($classrooms[(int)$fixedRoomId])
        ) {

            $room = (int)$fixedRoomId;

        } else {

            $keys =
                array_keys($classrooms);


            if ($keys) {

                $room =
                    $keys[
                        array_rand($keys)
                    ];

            }

        }

    } else {

        $keys =
            array_keys($laboratories);


        if ($keys) {

            $lab =
                $keys[
                    array_rand($keys)
                ];

        }

    }


    return [

        'day' =>
            $day,

        'slot' =>
            $slot,

        'faculty_id' =>
            $faculty,

        'classroom_id' =>
            $room,

        'lab_id' =>
            $lab

    ];

}


/* =====================================================
   PRACTICAL BREAK CHECK
===================================================== */

function practicalCrossesBreak(
    $slot,
    $durationSlots,
    $startMinutes,
    $lectureDuration,
    $lunchStartMinutes,
    $lunchEndMinutes
) {

    if (
        $durationSlots <= 1
        ||
        $lunchStartMinutes === null
        ||
        $lunchEndMinutes === null
    ) {

        return false;

    }


    $start =
        $startMinutes
        +
        (($slot - 1) * $lectureDuration);


    $end =
        $start
        +
        (
            $durationSlots
            *
            $lectureDuration
        );


    return
        (
            $start < $lunchStartMinutes
            &&
            $end > $lunchStartMinutes
        )
        ||
        (
            $start < $lunchEndMinutes
            &&
            $end > $lunchEndMinutes
        );

}


/* =====================================================
   HARD CONFLICT
===================================================== */

function geneHasConflict(
    $gene,
    $session,
    $chromosome,
    $fixedSchedule,
    $availability,
    $lecturesPerDay,
    $startMinutes,
    $lectureDuration,
    $lunchStartMinutes,
    $lunchEndMinutes
) {

    if (
        $gene['slot'] < 1
        ||
        $gene['slot'] > $lecturesPerDay
    ) {

        return true;

    }


    /* Faculty availability */

    if (
        !facultyAvailable(
            $availability,
            $gene['faculty_id'],
            $gene['day'],
            $gene['slot']
        )
    ) {

        return true;

    }


    /* Practical */

    if (
        $session['duration'] === 2
    ) {

        if (
            $gene['slot']
            >=
            $lecturesPerDay
        ) {

            return true;

        }


        if (
            !facultyAvailable(
                $availability,
                $gene['faculty_id'],
                $gene['day'],
                $gene['slot'] + 1
            )
        ) {

            return true;

        }


        if (
            practicalCrossesBreak(
                $gene['slot'],
                2,
                $startMinutes,
                $lectureDuration,
                $lunchStartMinutes,
                $lunchEndMinutes
            )
        ) {

            return true;

        }

    }


    /* Existing timetable */

    if (
        conflictWithFixed(
            $fixedSchedule,
            $gene,
            0
        )
    ) {

        return true;

    }


    if (
        $session['duration'] === 2
        &&
        conflictWithFixed(
            $fixedSchedule,
            $gene,
            1
        )
    ) {

        return true;

    }


    /* Current chromosome */

    foreach (
        $chromosome as $other
    ) {

        if (
            $other['day']
            !==
            $gene['day']
        ) {

            continue;

        }


        $otherSession =
            $other['_session'];


        $slotsA =
            range(
                $gene['slot'],
                $gene['slot']
                +
                $session['duration']
                -
                1
            );


        $slotsB =
            range(
                $other['slot'],
                $other['slot']
                +
                $otherSession['duration']
                -
                1
            );


        if (
            !array_intersect(
                $slotsA,
                $slotsB
            )
        ) {

            continue;

        }


        /* Same division */

        if (
            (int)$session['division_id']
            ===
            (int)$otherSession['division_id']
        ) {

            return true;

        }


        /* Same faculty */

        if (
            (int)$gene['faculty_id']
            ===
            (int)$other['faculty_id']
        ) {

            return true;

        }


        /* Same classroom */

        if (
            $session['type'] === 'Theory'
            &&
            !empty(
                $gene['classroom_id']
            )
            &&
            (int)$gene['classroom_id']
            ===
            (int)$other['classroom_id']
        ) {

            return true;

        }


        /* Same lab */

        if (
            $session['type'] === 'Practical'
            &&
            !empty($gene['lab_id'])
            &&
            (int)$gene['lab_id']
            ===
            (int)$other['lab_id']
        ) {

            return true;

        }

    }


    return false;

}


/* =====================================================
   INITIALIZE POPULATION
===================================================== */

function initializeChromosome(
    $sessions,
    $activeDays,
    $slotRange,
    $classrooms,
    $laboratories,
    $availability,
    $fixedSchedule,
    $fixedRoomMap,
    $lecturesPerDay,
    $startMinutes,
    $lectureDuration,
    $lunchStartMinutes,
    $lunchEndMinutes
) {

    $chromosome = [];


    foreach (
        $sessions as $index => $session
    ) {

        $placed = false;


        for (
            $try = 0;
            $try < 20;
            $try++
        ) {

            $gene =
                randomGeneForSession(
                        $session,
                        $activeDays,
                        $slotRange,
                        $classrooms,
                        $laboratories,
                        $fixedRoomMap
                    );


            $gene['_session'] =
                $session;


            if (
                !geneHasConflict(
                    $gene,
                    $session,
                    $chromosome,
                    $fixedSchedule,
                    $availability,
                    $lecturesPerDay,
                    $startMinutes,
                    $lectureDuration,
                    $lunchStartMinutes,
                    $lunchEndMinutes
                )
            ) {

                $chromosome[] =
                    $gene;

                $placed = true;

                break;

            }

        }


        if (!$placed) {

            $gene =
                randomGeneForSession(
                        $session,
                        $activeDays,
                        $slotRange,
                        $classrooms,
                        $laboratories,
                        $fixedRoomMap
                    );


            $gene['_session'] =
                $session;


            $chromosome[] =
                $gene;

        }

    }


    return $chromosome;

}


/* =====================================================
   FITNESS
===================================================== */

function fitness(
    $chromosome,
    $fixedSchedule,
    $availability,
    $lecturesPerDay,
    $startMinutes,
    $lectureDuration,
    $lunchStartMinutes,
    $lunchEndMinutes
) {

    $hard = 0;
    $soft = 0;


    $count =
        count($chromosome);


    for (
        $i = 0;
        $i < $count;
        $i++
    ) {

        $gene =
            $chromosome[$i];


        $session =
            $gene['_session'];


        /* Slot */

        if (
            $gene['slot'] < 1
            ||
            $gene['slot'] > $lecturesPerDay
        ) {

            $hard += 1000;

        }


        /* Faculty availability */

        if (
            !facultyAvailable(
                $availability,
                $gene['faculty_id'],
                $gene['day'],
                $gene['slot']
            )
        ) {

            $hard += 500;

        }


        /* Practical */

        if (
            $session['duration'] === 2
        ) {

            if (
                $gene['slot']
                >=
                $lecturesPerDay
            ) {

                $hard += 1000;

            }


            if (
                !facultyAvailable(
                    $availability,
                    $gene['faculty_id'],
                    $gene['day'],
                    $gene['slot'] + 1
                )
            ) {

                $hard += 500;

            }


            if (
                practicalCrossesBreak(
                    $gene['slot'],
                    2,
                    $startMinutes,
                    $lectureDuration,
                    $lunchStartMinutes,
                    $lunchEndMinutes
                )
            ) {

                $hard += 800;

            }

        }


        /* Existing timetable */

        if (
            conflictWithFixed(
                $fixedSchedule,
                $gene,
                0
            )
        ) {

            $hard += 900;

        }


        if (
            $session['duration'] === 2
            &&
            conflictWithFixed(
                $fixedSchedule,
                $gene,
                1
            )
        ) {

            $hard += 900;

        }


        /* Compare chromosome */

        for (
            $j = $i + 1;
            $j < $count;
            $j++
        ) {

            $other =
                $chromosome[$j];


            if (
                $other['day']
                !==
                $gene['day']
            ) {

                continue;

            }


            $otherSession =
                $other['_session'];


            $slotsA =
                range(
                    $gene['slot'],
                    $gene['slot']
                    +
                    $session['duration']
                    -
                    1
                );


            $slotsB =
                range(
                    $other['slot'],
                    $other['slot']
                    +
                    $otherSession['duration']
                    -
                    1
                );


            if (
                !array_intersect(
                    $slotsA,
                    $slotsB
                )
            ) {

                continue;

            }


            if (
                (int)$session['division_id']
                ===
                (int)$otherSession['division_id']
            ) {

                $hard += 1200;

            }


            if (
                (int)$gene['faculty_id']
                ===
                (int)$other['faculty_id']
            ) {

                $hard += 1200;

            }


            if (
                $session['type'] === 'Theory'
                &&
                !empty($gene['classroom_id'])
                &&
                (int)$gene['classroom_id']
                ===
                (int)$other['classroom_id']
            ) {

                $hard += 1000;

            }


            if (
                $session['type'] === 'Practical'
                &&
                !empty($gene['lab_id'])
                &&
                (int)$gene['lab_id']
                ===
                (int)$other['lab_id']
            ) {

                $hard += 1000;

            }

        }

    }


    /* Soft constraint:
       Don't repeat same subject on same day */

    $seen = [];


    foreach (
        $chromosome as $gene
    ) {

        $key =
            $gene['_session']['division_id']
            .
            '|'
            .
            $gene['_session']['subject_id']
            .
            '|'
            .
            $gene['day'];


        if (
            isset($seen[$key])
        ) {

            $soft += 8;

        }


        $seen[$key] = true;

    }


    return -(
        $hard
        +
        $soft
    );

}


/* =====================================================
   TOURNAMENT
===================================================== */

function tournamentSelect(
    $population,
    $fitnesses
) {

    $n =
        count($population);


    $bestIndex =
        random_int(
            0,
            $n - 1
        );


    for (
        $i = 0;
        $i < 2;
        $i++
    ) {

        $index =
            random_int(
                0,
                $n - 1
            );


        if (
            $fitnesses[$index]
            >
            $fitnesses[$bestIndex]
        ) {

            $bestIndex =
                $index;

        }

    }


    return $population[
        $bestIndex
    ];

}


/* =====================================================
   CROSSOVER
===================================================== */

function crossover(
    $parentA,
    $parentB,
    $rate
) {

    if (
        count($parentA) < 2
        ||
        (mt_rand() / mt_getrandmax())
        >
        $rate
    ) {

        return [
            $parentA,
            $parentB
        ];

    }


    $point =
        random_int(
            1,
            count($parentA) - 1
        );


    $childA =
        array_merge(
            array_slice(
                $parentA,
                0,
                $point
            ),
            array_slice(
                $parentB,
                $point
            )
        );


    $childB =
        array_merge(
            array_slice(
                $parentB,
                0,
                $point
            ),
            array_slice(
                $parentA,
                $point
            )
        );


    return [
        $childA,
        $childB
    ];

}


/* =====================================================
   MUTATION
===================================================== */

function mutate(
    $chromosome,
    $sessions,
    $activeDays,
    $slotRange,
    $classrooms,
    $laboratories,
    $mutationRate,
    $fixedRoomMap = []
) {

    foreach (
        $chromosome as $i => &$gene
    ) {

        if (
            mt_rand() / mt_getrandmax()
            >
            $mutationRate
        ) {

            continue;

        }


        $session =
            $sessions[$i];


        $gene['day'] =
            $activeDays[
                array_rand(
                    $activeDays
                )
            ];


        $gene['slot'] =
            $slotRange[
                array_rand(
                    $slotRange
                )
            ];


        $gene['faculty_id'] =
            $session['faculty_ids'][
                array_rand(
                    $session['faculty_ids']
                )
            ];


        if (
            $session['type']
            ===
            'Theory'
        ) {

            $fixedRoomId =
                $fixedRoomMap[(int)$session['division_id']]
                ?? null;

            if (
                $fixedRoomId !== null
                &&
                isset($classrooms[(int)$fixedRoomId])
            ) {

                $gene['classroom_id'] =
                    (int)$fixedRoomId;

            } else {

                $keys =
                    array_keys(
                        $classrooms
                    );


                $gene['classroom_id'] =
                    $keys[
                        array_rand($keys)
                    ];

            }


            $gene['lab_id'] =
                null;

        } else {

            $keys =
                array_keys(
                    $laboratories
                );


            if ($keys) {

                $gene['lab_id'] =
                    $keys[
                        array_rand($keys)
                    ];

            }


            $gene['classroom_id'] =
                null;

        }

    }


    unset($gene);


    return $chromosome;

}


/* =====================================================
   REPAIR
===================================================== */

function repairChromosome(
    $chromosome,
    $sessions,
    $activeDays,
    $slotRange,
    $classrooms,
    $laboratories,
    $availability,
    $fixedSchedule,
    $fixedRoomMap,
    $lecturesPerDay,
    $startMinutes,
    $lectureDuration,
    $lunchStartMinutes,
    $lunchEndMinutes
) {

    $repaired = [];


    foreach (
        $chromosome as $i => $gene
    ) {

        $session =
            $sessions[$i];


        $gene['_session'] =
            $session;


        $placed = false;


        for (
            $try = 0;
            $try < 20;
            $try++
        ) {

            if ($try > 0) {

                $gene =
                    randomGeneForSession(
                        $session,
                        $activeDays,
                        $slotRange,
                        $classrooms,
                        $laboratories,
                        $fixedRoomMap
                    );


                $gene['_session'] =
                    $session;

            }


            if (
                !geneHasConflict(
                    $gene,
                    $session,
                    $repaired,
                    $fixedSchedule,
                    $availability,
                    $lecturesPerDay,
                    $startMinutes,
                    $lectureDuration,
                    $lunchStartMinutes,
                    $lunchEndMinutes
                )
            ) {

                $repaired[] =
                    $gene;


                $placed = true;


                break;

            }

        }


        if (!$placed) {

            $repaired[] =
                $gene;

        }

    }


    return $repaired;

}


/* =====================================================
   GA SETTINGS
===================================================== */

/*
 * Lower values prevent the 120-second timeout.
 *
 * The previous version allowed up to:
 * population 80
 * generations 150
 *
 * For a university timetable this can become expensive.
 */

$populationSize = 20;

$generations = 25;

$mutationRate = 0.15;

$crossoverRate = 0.80;


/* =====================================================
   SLOT RANGE
===================================================== */

$slotRange =
    range(
        1,
        $lecturesPerDay
    );


/* =====================================================
   CREATE POPULATION
===================================================== */

$population = [];


for (
    $i = 0;
    $i < $populationSize;
    $i++
) {

    $population[] =
        initializeChromosome(
            $sessions,
            $activeDays,
            $slotRange,
            $classrooms,
            $laboratories,
            $availability,
            $fixedSchedule,
            $fixedRoomMap,
            $lecturesPerDay,
            $startMinutes,
            $lectureDuration,
            $lunchStartMinutes,
            $lunchEndMinutes
        );

}


/* =====================================================
   RUN GA
===================================================== */

$best = null;

$bestFitness =
    -PHP_INT_MAX;


$fitnesses = [];


for (
    $generation = 0;
    $generation < $generations;
    $generation++
) {

    $fitnesses = [];


    foreach (
        $population as $index => $chromosome
    ) {

        $fitnesses[$index] =
            fitness(
                $chromosome,
                $fixedSchedule,
                $availability,
                $lecturesPerDay,
                $startMinutes,
                $lectureDuration,
                $lunchStartMinutes,
                $lunchEndMinutes
            );


        if (
            $fitnesses[$index]
            >
            $bestFitness
        ) {

            $bestFitness =
                $fitnesses[$index];


            $best =
                $chromosome;

        }

    }


    /* Elitism */

    $order =
        array_keys(
            $fitnesses
        );


    usort(
        $order,
        fn($a, $b) =>
            $fitnesses[$b]
            <=>
            $fitnesses[$a]
    );


    $eliteCount =
        2;


    $newPopulation = [];


    for (
        $i = 0;
        $i < $eliteCount;
        $i++
    ) {

        $newPopulation[] =
            $population[
                $order[$i]
            ];

    }


    /* New children */

    while (
        count($newPopulation)
        <
        $populationSize
    ) {

        $parentA =
            tournamentSelect(
                $population,
                $fitnesses
            );


        $parentB =
            tournamentSelect(
                $population,
                $fitnesses
            );


        [
            $childA,
            $childB
        ] =
            crossover(
                $parentA,
                $parentB,
                $crossoverRate
            );


        $childA =
            mutate(
                $childA,
                $sessions,
                $activeDays,
                $slotRange,
                $classrooms,
                $laboratories,
                $mutationRate,
                $fixedRoomMap
            );


        $childB =
            mutate(
                $childB,
                $sessions,
                $activeDays,
                $slotRange,
                $classrooms,
                $laboratories,
                $mutationRate,
                $fixedRoomMap
            );


        $newPopulation[] =
            repairChromosome(
                $childA,
                $sessions,
                $activeDays,
                $slotRange,
                $classrooms,
                $laboratories,
                $availability,
                $fixedSchedule,
                $fixedRoomMap,
                $lecturesPerDay,
                $startMinutes,
                $lectureDuration,
                $lunchStartMinutes,
                $lunchEndMinutes
            );


        if (
            count($newPopulation)
            <
            $populationSize
        ) {

            $newPopulation[] =
                repairChromosome(
                    $childB,
                    $sessions,
                    $activeDays,
                    $slotRange,
                    $classrooms,
                    $laboratories,
                    $availability,
                    $fixedSchedule,
                    $fixedRoomMap,
                    $lecturesPerDay,
                    $startMinutes,
                    $lectureDuration,
                    $lunchStartMinutes,
                    $lunchEndMinutes
                );

        }

    }


    $population =
        $newPopulation;


    /*
     * Perfect timetable
     */

    if (
        $bestFitness >= 0
    ) {

        break;

    }

}


/* =====================================================
   FINAL REPAIR
===================================================== */

if (!$best) {

    failMessage(
        'Genetic Algorithm could not create a timetable.'
    );

}


$best =
    repairChromosome(
        $best,
        $sessions,
        $activeDays,
        $slotRange,
        $classrooms,
        $laboratories,
        $availability,
        $fixedSchedule,
        $fixedRoomMap,
        $lecturesPerDay,
        $startMinutes,
        $lectureDuration,
        $lunchStartMinutes,
        $lunchEndMinutes
    );


/* =====================================================
   SAVE TO DATABASE
===================================================== */

mysqli_begin_transaction(
    $conn
);


try {

    $divisionList =
        sqlIntList(
            $selectedDivisionIds
        );


    /* Delete old timetable */

    if (
        $generationPeriod
        ===
        'day'
    ) {

        $dayEsc =
            mysqli_real_escape_string(
                $conn,
                $selectedDay
            );


        $deleteSql = "

            DELETE FROM timetable

            WHERE division_id
                  IN ($divisionList)

            AND day = '$dayEsc'

        ";

    } else {

        $dayList =
            "'"
            .
            implode(
                "','",
                array_map(
                    fn($d) =>
                        mysqli_real_escape_string(
                            $conn,
                            $d
                        ),
                    $activeDays
                )
            )
            .
            "'";


        $deleteSql = "

            DELETE FROM timetable

            WHERE division_id
                  IN ($divisionList)

            AND day IN ($dayList)

        ";

    }


    if (
        !mysqli_query(
            $conn,
            $deleteSql
        )
    ) {

        throw new Exception(
            mysqli_error($conn)
        );

    }


    /* Prepare insert */

    $insertStmt =
        mysqli_prepare(
            $conn,

            "INSERT INTO timetable
            (
                department_id,
                semester_id,
                division_id,
                day,
                lecture_slot,
                subject_id,
                faculty_id,
                classroom_id,
                lab_id,
                type
            )

            VALUES
            (
                ?,
                ?,
                ?,
                ?,
                ?,
                ?,
                ?,
                ?,
                ?,
                ?
            )"
        );


    if (!$insertStmt) {

        throw new Exception(
            mysqli_error($conn)
        );

    }


    $saved = 0;

    $unscheduled = [];


    $usedFinal = [];


    foreach (
        $best as $index => $gene
    ) {

        $session =
            $sessions[$index];


        /*
         * Final conflict check
         */

        if (
            geneHasConflict(
                $gene,
                $session,
                $usedFinal,
                $fixedSchedule,
                $availability,
                $lecturesPerDay,
                $startMinutes,
                $lectureDuration,
                $lunchStartMinutes,
                $lunchEndMinutes
            )
        ) {

            $unscheduled[] =
                $session;

            continue;

        }


        /* Department */

        $departmentId = 0;


        foreach (
            $divisions as $division
        ) {

            if (
                (int)$division['division_id']
                ===
                (int)$session['division_id']
            ) {

                $departmentId =
                    (int)$division['department_id'];

                break;

            }

        }


        if (!$departmentId) {

            $unscheduled[] =
                $session;

            continue;

        }


        /* Slots */

        $slots =
            range(
                (int)$gene['slot'],
                (int)$gene['slot']
                +
                $session['duration']
                -
                1
            );


        foreach (
            $slots as $slot
        ) {

            $classroomId =
                $session['type']
                ===
                'Theory'
                ?
                $gene['classroom_id']
                :
                null;


            $labId =
                $session['type']
                ===
                'Practical'
                ?
                $gene['lab_id']
                :
                null;


            $day =
                $gene['day'];


            $type =
                $session['type'];


            $divisionId =
                (int)$session['division_id'];


            $semesterForDivision =
                (int)$session['semester_id'];


            $subjectId =
                (int)$session['subject_id'];


            $facultyId =
                (int)$gene['faculty_id'];


            mysqli_stmt_bind_param(
                $insertStmt,
                'iiisiiiiis',

                $departmentId,

                $semesterForDivision,

                $divisionId,

                $day,

                $slot,

                $subjectId,

                $facultyId,

                $classroomId,

                $labId,

                $type
            );


            if (
                !mysqli_stmt_execute(
                    $insertStmt
                )
            ) {

                throw new Exception(
                    mysqli_stmt_error(
                        $insertStmt
                    )
                );

            }


            $saved++;

        }


        $gene['_session'] =
            $session;


        $usedFinal[] =
            $gene;

    }


    mysqli_stmt_close(
        $insertStmt
    );


    mysqli_commit(
        $conn
    );

} catch (
    Exception $e
) {

    mysqli_rollback(
        $conn
    );


    failMessage(
        h($e->getMessage())
    );

}


/* =====================================================
   RESULT INFORMATION
===================================================== */

$modeLabel =
    'All Divisions';


$periodLabel =
    $generationPeriod === 'day'
    ?
    'One Day — ' . $selectedDay
    :
    'Whole Week';


$departmentLabels = [];


foreach (
    $departmentIds as $id
) {

    $departmentLabels[] =
        $deptNames[$id]
        ??
        'Department ' . $id;

}


$departmentLabel =
    implode(
        ' + ',
        $departmentLabels
    );


/* =====================================================
   DISPLAY RESULT
===================================================== */

?>

<div class="container-fluid py-4">

    <div class="card shadow-sm border-0"
         style="border-radius:18px;overflow:hidden;">

        <div
            class="text-white"
            style="
            background:linear-gradient(
                135deg,
                #1769ff,
                #6d3df5
            );
            padding:25px;
            "
        >

            <h2 class="fw-bold mb-2">

                🧬 Genetic Algorithm Result

            </h2>

            <p class="mb-0">

                Timetable generated successfully.

            </p>

        </div>


        <div class="card-body p-4">


            <!-- =================================================
                 SUMMARY
            ================================================== -->

            <div class="row g-3">

                <div class="col-md-3">

                    <div class="border rounded-3 p-3">

                        <small class="text-muted">
                            Department(s)
                        </small>

                        <br>

                        <b>
                            <?= h($departmentLabel) ?>
                        </b>

                    </div>

                </div>


                <div class="col-md-2">

                    <div class="border rounded-3 p-3">

                        <small class="text-muted">
                            Semester
                        </small>

                        <br>

                        <b>
                            <?= h($semesterNumber) ?>
                        </b>

                    </div>

                </div>


                <div class="col-md-3">

                    <div class="border rounded-3 p-3">

                        <small class="text-muted">
                            Generation
                        </small>

                        <br>

                        <b>
                            <?= h($modeLabel) ?>
                        </b>

                    </div>

                </div>


                <div class="col-md-4">

                    <div class="border rounded-3 p-3">

                        <small class="text-muted">
                            Period
                        </small>

                        <br>

                        <b>
                            <?= h($periodLabel) ?>
                        </b>

                    </div>

                </div>

            </div>


            <!-- =================================================
                 SUCCESS
            ================================================== -->

            <?php if ($fixedRoomMap): ?>
                <div class="alert alert-info mt-4 mb-3">
                    <b>🏫 Fixed classrooms applied:</b>
                    <?= count($fixedRoomMap) ?> division(s) will keep their assigned classroom for Theory lectures.
                </div>
            <?php endif; ?>

            <div class="alert alert-success mt-4">

                <b>
                    ✅ Timetable saved successfully.
                </b>

                <br>

                <?= $saved ?>
                database rows saved.

            </div>


            <!-- =================================================
                 PREVIEW
            ================================================== -->

            <?php

            $previewIds =
                array_map(
                    fn($d) =>
                        (int)$d['division_id'],
                    $divisions
                );


            $previewRows = [];


            if ($previewIds) {

                $previewList =
                    sqlIntList(
                        $previewIds
                    );


                $previewDaySql = '';

                if ($generationPeriod === 'day') {
                    $previewDayEsc = mysqli_real_escape_string(
                        $conn,
                        $selectedDay
                    );

                    $previewDaySql =
                        " AND t.day = '"
                        . $previewDayEsc
                        . "'";
                }


                $previewSql = "

                    SELECT

                        t.day,

                        t.lecture_slot,

                        t.division_id,

                        t.subject_id,

                        t.faculty_id,

                        t.classroom_id,

                        t.lab_id,

                        t.type,

                        s.subject_code,

                        s.subject_name,

                        f.name AS faculty_name,

                        c.room_no,

                        l.lab_no,

                        d.division_name

                    FROM timetable t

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

                    LEFT JOIN divisions d
                        ON d.division_id =
                           t.division_id

                    WHERE t.division_id
                          IN ($previewList)
                          $previewDaySql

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

                        t.lecture_slot,

                        d.division_name

                    LIMIT 200

                ";


                $previewResult =
                    mysqli_query(
                        $conn,
                        $previewSql
                    );


                while (
                    $previewResult
                    &&
                    ($row =
                        mysqli_fetch_assoc(
                            $previewResult
                        ))
                ) {

                    $previewRows[] =
                        $row;

                }

            }

            ?>


            <?php if ($previewRows): ?>

                <h4 class="fw-bold mt-4 mb-3">

                    📋 Generated Timetable Preview

                </h4>


                <div class="table-responsive">

                    <table
                        class="table table-bordered table-hover align-middle"
                    >

                        <thead class="table-dark">

                            <tr>

                                <th>Day</th>

                                <th>Slot</th>

                                <th>Division</th>

                                <th>Subject</th>

                                <th>Faculty</th>

                                <th>Room / Lab</th>

                                <th>Type</th>

                            </tr>

                        </thead>


                        <tbody>

                        <?php foreach (
                            $previewRows
                            as $row
                        ): ?>

                            <tr>

                                <td>
                                    <?= h($row['day']) ?>
                                </td>


                                <td>
                                    <?= h($row['lecture_slot']) ?>
                                </td>


                                <td>
                                    <?= h($row['division_name']) ?>
                                </td>


                                <td>

                                    <b>
                                        <?= h(
                                            $row['subject_code']
                                        ) ?>
                                    </b>

                                    <?= h(
                                        $row['subject_name']
                                    ) ?>

                                </td>


                                <td>
                                    <?= h(
                                        $row['faculty_name']
                                    ) ?>
                                </td>


                                <td>

                                    <?php if (
                                        $row['type']
                                        ===
                                        'Practical'
                                    ): ?>

                                        🧪 Lab
                                        <?= h(
                                            $row['lab_no']
                                        ) ?>

                                    <?php else: ?>

                                        🏫 Room
                                        <?= h(
                                            $row['room_no']
                                        ) ?>

                                    <?php endif; ?>

                                </td>


                                <td>

                                    <?php if (
                                        $row['type']
                                        ===
                                        'Practical'
                                    ): ?>

                                        <span class="badge bg-warning text-dark">
                                            Practical
                                        </span>

                                    <?php else: ?>

                                        <span class="badge bg-primary">
                                            Theory
                                        </span>

                                    <?php endif; ?>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                        </tbody>

                    </table>

                </div>

            <?php endif; ?>


            <!-- =================================================
                 STATISTICS
            ================================================== -->

            <div class="table-responsive mt-4">

                <table
                    class="table table-bordered"
                >

                    <thead class="table-dark">

                        <tr>

                            <th>
                                GA Fitness
                            </th>

                            <th>
                                Sessions
                            </th>

                            <th>
                                Unscheduled
                            </th>

                            <th>
                                Population
                            </th>

                            <th>
                                Generations
                            </th>

                            <th>
                                Mutation
                            </th>

                            <th>
                                Crossover
                            </th>

                        </tr>

                    </thead>


                    <tbody>

                        <tr>

                            <td>
                                <?= h($bestFitness) ?>
                            </td>

                            <td>
                                <?= count($sessions) ?>
                            </td>

                            <td>
                                <?= count($unscheduled) ?>
                            </td>

                            <td>
                                <?= $populationSize ?>
                            </td>

                            <td>
                                <?= $generations ?>
                            </td>

                            <td>
                                <?= $mutationRate ?>
                            </td>

                            <td>
                                <?= $crossoverRate ?>
                            </td>

                        </tr>

                    </tbody>

                </table>

            </div>


            <!-- =================================================
                 WARNINGS
            ================================================== -->

            <?php if ($warnings): ?>

                <div class="alert alert-warning">

                    <b>
                        ⚠️ Warnings
                    </b>

                    <ul class="mb-0 mt-2">

                    <?php foreach (
                        array_unique($warnings)
                        as $warning
                    ): ?>

                        <li>
                            <?= h($warning) ?>
                        </li>

                    <?php endforeach; ?>

                    </ul>

                </div>

            <?php endif; ?>


            <?php if ($unscheduled): ?>

                <div class="alert alert-warning">

                    ⚠️ Some sessions could not be placed.

                    <br>

                    This usually means that the selected
                    workload is greater than the available
                    slots/resources or faculty availability
                    is restrictive.

                </div>

            <?php endif; ?>


            <!-- =================================================
                 BUTTONS
            ================================================== -->

            <div class="d-flex flex-wrap gap-2 mt-4">

                <a
                    href="/university_timetable/dashboard.php?page=view_timetable<?php
                        foreach ($departmentIds as $deptId) {
                            echo '&department_ids[]=' . (int)$deptId;
                        }
                        echo $generationPeriod === 'day'
                            ? '&generation_period=day&selected_day=' . urlencode($selectedDay)
                            : '&generation_period=week';
                    ?>"
                    class="btn btn-primary"
                >

                    📅 View Timetable

                </a>


                <?php

                /*
                 * If the multi-semester controller is active,
                 * continue with the next semester.
                 */

                $multiActive =
                    !empty(
                        $_SESSION['ga_multi']
                    );


                $nextSemesterExists = false;


                if ($multiActive) {

                    $nextIndex =
                        (int)(
                            $_SESSION['ga_multi']
                            ['current_index']
                        );


                    $queue =
                        $_SESSION['ga_multi']
                        ['semester_queue']
                        ??
                        [];


                    $nextSemesterExists =
                        $nextIndex
                        <
                        count($queue);

                }

                ?>


                <?php if (
                    $multiActive
                    &&
                    $nextSemesterExists
                ): ?>

                    <a
                        href="/university_timetable/admin/timetable/process_generate_ga_all.php"
                        class="btn btn-success"
                    >

                        ▶️ Generate Next Semester

                    </a>


                    <script>

                    setTimeout(function () {

                        window.location.href =
                            "/university_timetable/admin/timetable/process_generate_ga_all.php";

                    }, 1200);

                    </script>

                <?php else: ?>

                    <a
                        href="/university_timetable/dashboard.php?page=generate_timetable"
                        class="btn btn-success"
                    >

                        🤖 Generate Again

                    </a>

                <?php endif; ?>

            </div>


        </div>

    </div>

</div>