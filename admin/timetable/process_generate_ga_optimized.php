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
 * - Faculty double-booking prevention
 * - Mode-specific faculty availability (Fixed Settings + AI only)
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

/**
 * Conservative subject-name fallback used ONLY by AI Only when no practical
 * workload has been configured anywhere. Explicit practical_mode='none' always
 * overrides this inference. Subjects with configured practical hours do not
 * need to be in this list.
 */
function subjectLikelyHasPractical($subjectName)
{
    $name = strtolower(trim((string)$subjectName));
    $practicalKeywords = [
        'dbms', 'database', 'dsa', 'data structure', 'algorithm',
        'linux', 'operating system', 'python', 'programming', 'c++',
        'java', 'php', 'pl/sql', 'web development', 'web application',
        'html', 'javascript', 'computer network', 'networking',
        'cyber security', 'cybersecurity', 'software testing',
        'machine learning', 'data science', 'computer graphics'
    ];

    foreach ($practicalKeywords as $keyword) {
        if (strpos($name, $keyword) !== false) {
            return true;
        }
    }

    return false;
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

    $key = (int)$facultyId
        . '|'
        . strtolower(trim((string)$day))
        . '|'
        . (int)$slot;

    // A missing row remains unrestricted for backward compatibility.
    // An explicit unavailable row (0) is always a hard block.
    return !array_key_exists($key, $availability)
        || (int)$availability[$key] === 1;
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

$semesterId = (int)($_POST['semester_id'] ?? 0);
$semesterNumber = trim((string)($_POST['semester_number'] ?? ''));
$academicYear = trim((string)($_POST['academic_year'] ?? ''));
$generationMode = strtolower(trim((string)($_POST['generation_mode'] ?? 'combined')));
if (!in_array($generationMode, ['combined', 'separate'], true)) {
    $generationMode = 'combined';
}
$semesterGroup = strtolower(trim((string)($_POST['semester_group'] ?? 'odd')));
if (!in_array($semesterGroup, ['odd', 'even', 'all'], true)) {
    $semesterGroup = 'odd';
}


/* ------------------------------------------------------------
   GENERATION OPTIONS
------------------------------------------------------------ */

/* generationMode was validated above: combined or separate. */

/* Scheduling strategy: fixed_ai preserves configured theory workload; ai_only
 * infers a conservative default where theory workload is missing. */
$schedulingStrategy = strtolower(trim((string)($_POST['scheduling_strategy'] ?? 'fixed_ai')));
if (!in_array($schedulingStrategy, ['fixed_ai', 'ai_only'], true)) {
    $schedulingStrategy = 'fixed_ai';
}

/* Mode-specific hard constraint:
 * AI Only ignores saved faculty availability.
 * Fixed Settings + AI enforces explicit availability records.
 */
$respectFacultyAvailability = ($schedulingStrategy === 'fixed_ai');

$generationPeriod =
    $_POST['generation_period'] ?? 'week';

$selectedDay =
    trim(
        (string)(
            $_POST['selected_day'] ?? 'Monday'
        )
    );

/* Optional one-run workload relief: reduce theory by one only for subjects
 * that had unplaced theory sessions and have at least 3 theory sessions.
 * This never changes practical hours or writes workload changes to the database.
 */
$retryMode = strtolower(trim((string)($_POST['retry_mode'] ?? 'stronger_ga')));
$reduceTheoryForMissing = ($retryMode === 'reduce_theory');
$reduceTheoryPairs = [];
foreach (($_POST['reduce_theory_pairs'] ?? []) as $pairValue) {
    if (is_string($pairValue) && preg_match('/^(\d+)\|(\d+)$/', $pairValue, $pairMatch)) {
        $reduceTheoryPairs[(int)$pairMatch[1] . '|' . (int)$pairMatch[2]] = true;
    }
}
$theoryReductions = [];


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


/* Cross-course conflict checking:
 * Default ON for backward compatibility. The generator form should submit
 * hidden value 0 plus checkbox value 1, so unchecked is explicitly OFF.
 * Internal conflicts inside this generation are always enforced by the solver.
 */
$checkCrossCourseConflicts = true;
if (array_key_exists('check_cross_course_conflicts', $_POST)) {
    $checkCrossCourseConflicts = in_array(
        strtolower(trim((string)$_POST['check_cross_course_conflicts'])),
        ['1', 'true', 'on', 'yes'],
        true
    );
}

/* =====================================================
   VALIDATION
===================================================== */

if (!$departmentIds) {

    failMessage(
        'Please select at least one department.'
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
   SELECT SEMESTERS + DIVISIONS
   Combined mode: odd/even/all semester groups in one solver run.
   Separate mode: exactly one semester per run.
===================================================== */

if ($generationMode === 'separate') {
    if (!in_array($semesterNumber, ['1', '2', '3', '4', '5', '6'], true)) {
        failMessage('Please select one valid semester for Separate mode.');
    }
    $selectedSemesterNumbers = [$semesterNumber];
    $modeLabel = 'Separate — Semester ' . $semesterNumber;
} else {
    if ($semesterGroup === 'odd') {
        $selectedSemesterNumbers = ['1', '3', '5'];
        $modeLabel = 'Combined — Odd Semesters (1, 3, 5)';
    } elseif ($semesterGroup === 'even') {
        $selectedSemesterNumbers = ['2', '4', '6'];
        $modeLabel = 'Combined — Even Semesters (2, 4, 6)';
    } else {
        $selectedSemesterNumbers = ['1', '2', '3', '4', '5', '6'];
        $modeLabel = 'Combined — All Semesters (1–6)';
    }
}

$semesterSqlValues = "'" . implode("','", array_map(
    fn($number) => mysqli_real_escape_string($conn, $number),
    $selectedSemesterNumbers
)) . "'";

$semesterNumber = implode(', ', $selectedSemesterNumbers);

/* Get a representative semester ID for legacy display/reporting fields. */
$firstSemesterNumber = mysqli_real_escape_string($conn, $selectedSemesterNumbers[0]);
$semesterResult = mysqli_query(
    $conn,
    "SELECT semester_id, semester_number, academic_year
     FROM semesters
     WHERE department_id IN ($deptList)
       AND CAST(semester_number AS CHAR) = '$firstSemesterNumber'
     ORDER BY semester_id
     LIMIT 1"
);
$semester = $semesterResult ? mysqli_fetch_assoc($semesterResult) : null;
$semesterId = (int)($semester['semester_id'] ?? 0);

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
    INNER JOIN semesters s ON s.semester_id = d.semester_id
    WHERE d.department_id IN ($deptList)
      AND CAST(s.semester_number AS CHAR) IN ($semesterSqlValues)
      AND d.status = 'Active'
    ORDER BY
        CAST(s.semester_number AS UNSIGNED),
        d.department_id,
        d.division_name,
        d.division_id
";

$divisionResult = mysqli_query($conn, $divisionSql);
if (!$divisionResult) {
    failMessage('Unable to load divisions: ' . h(mysqli_error($conn)));
}

$divisions = [];
while ($row = mysqli_fetch_assoc($divisionResult)) {
    $divisions[] = $row;
}

if (!$divisions) {
    failMessage(
        'No active divisions found for ' . h($modeLabel) .
        ' in the selected department(s). Check that the selected semester divisions are Active.'
    );
}

$selectedDivisionIds = array_map(
    fn($row) => (int)$row['division_id'],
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


$collegeEnd = $settings['college_end'] ?? '13:00:00';
$collegeStartMinutesForCapacity = timeToMinutes($collegeStart);
$collegeEndMinutesForCapacity = timeToMinutes($collegeEnd);
$lunchStartMinutesForCapacity = $lunchStart ? timeToMinutes($lunchStart) : null;
$lunchEndMinutesForCapacity = $lunchEnd ? timeToMinutes($lunchEnd) : null;

if ($lunchStartMinutesForCapacity !== null && $lunchEndMinutesForCapacity !== null
    && $lunchStartMinutesForCapacity > $collegeStartMinutesForCapacity
    && $lunchEndMinutesForCapacity < $collegeEndMinutesForCapacity) {
    $morningSlots = max(0, (int)floor(($lunchStartMinutesForCapacity - $collegeStartMinutesForCapacity) / $lectureDuration));
    $afternoonSlots = max(0, (int)floor(($collegeEndMinutesForCapacity - $lunchEndMinutesForCapacity) / $lectureDuration));
    $clockCapacity = $morningSlots + $afternoonSlots;
} else {
    $clockCapacity = max(0, (int)floor(($collegeEndMinutesForCapacity - $collegeStartMinutesForCapacity) / $lectureDuration));
}

$configuredLecturesPerDay = $lecturesPerDay;
$lecturesPerDay = min($lecturesPerDay, max(1, $clockCapacity));
$warnings = [];
if ($lecturesPerDay < $configuredLecturesPerDay) {
    $warnings[] = 'Daily periods were capped from ' . $configuredLecturesPerDay . ' to ' . $lecturesPerDay
        . ' because lecture duration, lunch break and college end time (' . $collegeEnd . ') do not allow more complete periods.';
}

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
   Optional configuration: division_classroom_assignments.
   When a division has a saved fixed room, theory sessions must use it;
   practical sessions continue to use laboratories.
===================================================== */
$fixedClassroomByDivision = [];
$tableCheck = mysqli_query($conn, "SHOW TABLES LIKE 'division_classroom_assignments'");
if ($tableCheck && mysqli_num_rows($tableCheck) > 0) {
    $hasAssignmentStatus = false;
    $statusCheck = mysqli_query($conn, "SHOW COLUMNS FROM division_classroom_assignments LIKE 'status'");
    if ($statusCheck && mysqli_num_rows($statusCheck) > 0) {
        $hasAssignmentStatus = true;
    }

    $assignmentSql = "SELECT dca.division_id, dca.classroom_id
                       FROM division_classroom_assignments dca
                       INNER JOIN classrooms c ON c.room_id = dca.classroom_id
                       WHERE c.status = 'Active'";
    if ($hasAssignmentStatus) {
        $assignmentSql .= " AND dca.status = 'Active'";
    }

    $assignmentResult = mysqli_query($conn, $assignmentSql);
    if ($assignmentResult) {
        while ($assignment = mysqli_fetch_assoc($assignmentResult)) {
            $divisionKey = (int)$assignment['division_id'];
            $roomKey = (int)$assignment['classroom_id'];
            if (isset($classrooms[$roomKey])) {
                $fixedClassroomByDivision[$divisionKey] = $roomKey;
            }
        }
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
   FACULTY AVAILABILITY — MODE-SPECIFIC
   AI Only: ignore saved availability.
   Fixed Settings + AI: respect explicit unavailable records.
   Missing faculty/day/slot records default to available for compatibility.
===================================================== */

$availability = [];

if ($respectFacultyAvailability) {
    $availabilityTableResult = mysqli_query($conn, "SHOW TABLES LIKE 'faculty_availability'");

    if (!$availabilityTableResult || mysqli_num_rows($availabilityTableResult) === 0) {
        failMessage(
            'Fixed Settings + AI requires the faculty_availability table. '
            . 'Availability restrictions cannot be enforced until the table is configured. '
            . 'AI Only can still run without this table.'
        );
    }

    $availabilityColumns = [];
    $availabilityColumnResult = mysqli_query($conn, "SHOW COLUMNS FROM faculty_availability");
    if ($availabilityColumnResult) {
        while ($columnRow = mysqli_fetch_assoc($availabilityColumnResult)) {
            $availabilityColumns[] = $columnRow['Field'];
        }
    }

    $pickAvailabilityColumn = static function (array $candidates) use ($availabilityColumns): ?string {
        foreach ($candidates as $candidate) {
            if (in_array($candidate, $availabilityColumns, true)) {
                return $candidate;
            }
        }
        return null;
    };

    $availabilityFacultyColumn = $pickAvailabilityColumn(['faculty_id']);
    $availabilityDayColumn = $pickAvailabilityColumn(['day', 'day_name', 'weekday']);
    $availabilitySlotColumn = $pickAvailabilityColumn([
        'lecture_slot', 'slot', 'period', 'slot_number', 'lecture_number'
    ]);
    $availabilityStatusColumn = $pickAvailabilityColumn([
        'available', 'is_available', 'availability_status', 'status'
    ]);

    if (!$availabilityFacultyColumn || !$availabilityDayColumn
        || !$availabilitySlotColumn || !$availabilityStatusColumn) {
        failMessage(
            'Fixed Settings + AI cannot enforce faculty availability because the '
            . 'faculty_availability table is missing a recognized faculty, day, slot, '
            . 'or availability/status column. Please check the table structure. '
            . 'AI Only does not use these records.'
        );
    }

    $availabilitySql = 'SELECT '
        . '`' . $availabilityFacultyColumn . '`, '
        . '`' . $availabilityDayColumn . '`, '
        . '`' . $availabilitySlotColumn . '`, '
        . '`' . $availabilityStatusColumn . '` '
        . 'FROM faculty_availability';

    $availabilityResult = mysqli_query($conn, $availabilitySql);
    if (!$availabilityResult) {
        failMessage('Unable to load faculty availability: ' . h(mysqli_error($conn)));
    }

    while ($availabilityRow = mysqli_fetch_assoc($availabilityResult)) {
        $availabilityFacultyId = (int)$availabilityRow[$availabilityFacultyColumn];
        $availabilityDay = strtolower(trim((string)$availabilityRow[$availabilityDayColumn]));
        $availabilitySlot = (int)$availabilityRow[$availabilitySlotColumn];
        $rawAvailability = strtolower(trim((string)$availabilityRow[$availabilityStatusColumn]));

        if ($availabilityFacultyId <= 0 || $availabilityDay === '' || $availabilitySlot <= 0) {
            continue;
        }

        // Accept common database representations for both available and unavailable.
        if (in_array($rawAvailability, ['1', 'true', 'yes', 'available', 'active'], true)) {
            $isAvailable = 1;
        } elseif (in_array($rawAvailability, ['0', 'false', 'no', 'unavailable', 'busy', 'inactive'], true)) {
            $isAvailable = 0;
        } else {
            // Unknown status values should not silently block a faculty member.
            continue;
        }

        $availabilityKey = $availabilityFacultyId . '|' . $availabilityDay . '|' . $availabilitySlot;

        // If duplicate rows exist for the same faculty/day/slot, an explicit
        // unavailable record must win so a duplicate Yes cannot override No.
        if (!array_key_exists($availabilityKey, $availability)) {
            $availability[$availabilityKey] = $isAvailable;
        } else {
            $availability[$availabilityKey] = min(
                (int)$availability[$availabilityKey],
                (int)$isAvailable
            );
        }
    }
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


/* Per-course activation status; absent rows are Active by default. */
mysqli_query($conn, "CREATE TABLE IF NOT EXISTS subject_division_status (
    subject_id INT NOT NULL, division_id INT NOT NULL, is_active TINYINT(1) NOT NULL DEFAULT 1,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (subject_id, division_id), INDEX idx_sds_division (division_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

/* =====================================================
   BUILD SESSIONS
===================================================== */

$sessions = [];

$configurationErrors = [];
$unmappedFacultySubjects = []; // Active subjects intentionally skipped when no eligible faculty is mapped.


foreach ($divisions as $division) {

    $divisionId =
        (int)$division['division_id'];


    $semesterForDivision =
        (int)$division['semester_id'];

    $activeSubjectIds = [];
    $activeResult = mysqli_query($conn, "SELECT subject_id FROM subject_division_status WHERE division_id=" . $divisionId . " AND is_active=1");
    if ($activeResult) {
        while ($activeRow = mysqli_fetch_assoc($activeResult)) $activeSubjectIds[(int)$activeRow['subject_id']] = true;
    }
    $inactiveSubjectIds = [];
    $inactiveResult = mysqli_query($conn, "SELECT subject_id FROM subject_division_status WHERE division_id=" . $divisionId . " AND is_active=0");
    if ($inactiveResult) {
        while ($inactiveRow = mysqli_fetch_assoc($inactiveResult)) $inactiveSubjectIds[(int)$inactiveRow['subject_id']] = true;
    }

    /* Subjects mapped through subject_divisions */

    $subjectSql = "

        SELECT DISTINCT s.*

        FROM subjects s

        INNER JOIN subject_divisions sd
            ON sd.subject_id = s.subject_id

        WHERE sd.division_id =
              $divisionId
          AND (
                s.department_id = " . (int)$division['department_id'] . "
                OR EXISTS (
                    SELECT 1
                    FROM subject_departments sdep
                    WHERE sdep.subject_id = s.subject_id
                      AND sdep.department_id = " . (int)$division['department_id'] . "
                )
          )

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


    /* Load division-specific theory/practical overrides for this division. */
    $divisionSettings = [];
    $divisionSettingsResult = mysqli_query(
        $conn,
        "SELECT subject_id, theory_mode, theory_lectures_per_week,
                practical_mode, practical_hours, practical_lab_mode, fixed_lab_id
         FROM subject_division_settings
         WHERE division_id = " . (int)$divisionId
    );

    if ($divisionSettingsResult) {
        while ($settingRow = mysqli_fetch_assoc($divisionSettingsResult)) {
            $divisionSettings[(int)$settingRow['subject_id']] = $settingRow;
        }
    } else {
        $warnings[] = 'Could not load division-specific subject settings for '
            . $division['division_name'] . ': ' . mysqli_error($conn);
    }

    foreach ($subjects as $subject) {

        $subjectId = (int)$subject['subject_id'];
        $globalStatus = strtolower(trim((string)($subject['status'] ?? 'active')));

        // Globally inactive subjects (e.g. NSS marked Inactive in Subjects)
        // must not become required GA sessions merely because they remain mapped.
        if (in_array($globalStatus, ['inactive', 'disabled', '0', 'false'], true)) {
            continue;
        }

        if (isset($inactiveSubjectIds[$subjectId])) {
            continue;
        }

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

            // Missing faculty mapping is a non-fatal warning. Do not invent or
            // assign a random faculty member; skip only this subject/division
            // and continue building sessions for all other eligible subjects.
            $missingFacultyMessage =
                'Skipped ' . $subject['subject_name'] . ' (' . $division['division_name']
                . ') because no eligible faculty is mapped.';

            $warnings[] = $missingFacultyMessage;
            $unmappedFacultySubjects[] = [
                'subject_name' => (string)$subject['subject_name'],
                'division_name' => (string)$division['division_name'],
                'subject_id' => $subjectId,
                'division_id' => $divisionId,
            ];

            continue;

        }


        $subjectSetting = $divisionSettings[$subjectId] ?? [];

        /*
         * Workload rules:
         * - Fixed Settings + AI: use configured theory/practical settings strictly.
         * - AI Only: use a real subject theory count when present; otherwise infer
         *   a conservative 3 theory sessions per week. Explicit practical rules
         *   (none/fixed/automatic) are respected in BOTH modes.
         */
        $theoryMode = strtolower(trim((string)($subjectSetting['theory_mode'] ?? 'automatic')));
        $configuredTheoryCount = $subjectSetting['theory_lectures_per_week'] ?? null;
        $subjectTheoryCount = max(0, (int)($subject['lectures_per_week'] ?? 0));

        if ($schedulingStrategy === 'ai_only') {
            if ($subjectTheoryCount > 0) {
                $theoryCount = $subjectTheoryCount;
            } else {
                /*
                 * Capacity-safe AI Only fallback:
                 * Do not assign 3 lectures to every subject whose workload is
                 * blank/zero. Shared subjects (e.g. CC, ICS, MM) may be mapped
                 * to multiple courses, but their weekly workload is still
                 * division-specific. A default of 3 for every missing workload
                 * can exceed the 30 available weekly slots and causes avoidable
                 * partial timetables. Use one inferred theory lecture as a
                 * conservative placeholder; explicit positive subject-level
                 * workloads and fixed division settings still take precedence.
                 */
                $theoryCount = 1;
                $warnings[] = 'AI Only inferred 1 theory session/week for '
                    . $subject['subject_name'] . ' (' . $division['division_name']
                    . ') because no positive theory workload was configured. Set the correct weekly count in subject/division settings if this subject needs more.';
            }
        } elseif ($theoryMode === 'fixed') {
            if ($configuredTheoryCount === null || $configuredTheoryCount === '') {
                $theoryCount = 0;
                $configurationErrors[] = 'Fixed theory mode has no lecture count for '
                    . $subject['subject_name'] . ' (' . $division['division_name'] . ').';
            } else {
                $theoryCount = max(0, (int)$configuredTheoryCount);
            }
        } else {
            $theoryCount = $subjectTheoryCount;
        }

        $reductionKey = $divisionId . '|' . $subjectId;
        if (
            $reduceTheoryForMissing
            && isset($reduceTheoryPairs[$reductionKey])
            && $theoryCount >= 3
        ) {
            $theoryCount--;
            $theoryReductions[] = [
                'division_name' => $division['division_name'],
                'subject_name' => $subject['subject_name'],
                'from' => $theoryCount + 1,
                'to' => $theoryCount,
            ];
        }

        $practicalMode = strtolower(trim((string)($subjectSetting['practical_mode'] ?? 'automatic')));
        if ($practicalMode === 'none') {
            // Explicitly marked non-practical subject: never invent a practical.
            $practicalHours = 0;
        } elseif ($practicalMode === 'fixed') {
            $configuredPracticalHours = $subjectSetting['practical_hours'] ?? null;
            if ($configuredPracticalHours === null || $configuredPracticalHours === '') {
                $practicalHours = 0;
                $configurationErrors[] = 'Fixed practical mode has no practical hours for '
                    . $subject['subject_name'] . ' (' . $division['division_name'] . ').';
            } else {
                $practicalHours = max(0, (int)$configuredPracticalHours);
            }
        } else {
            /*
             * Automatic practical workload precedence:
             * 1) division-specific practical_hours when explicitly configured;
             * 2) subject-level practical_hours;
             * 3) AI Only safe default (2 hours/week) for a known practical-
             *    eligible subject only.
             * In Fixed Settings + AI, never invent a missing practical workload.
             */
            $divisionPracticalHours = $subjectSetting['practical_hours'] ?? null;
            $basePracticalHours = max(0, (int)($subject['practical_hours'] ?? 0));

            if ($divisionPracticalHours !== null && $divisionPracticalHours !== ''
                && (int)$divisionPracticalHours > 0) {
                $practicalHours = max(0, (int)$divisionPracticalHours);
            } elseif ($basePracticalHours > 0) {
                $practicalHours = $basePracticalHours;
            } elseif (
                $schedulingStrategy === 'ai_only'
                && subjectLikelyHasPractical($subject['subject_name'] ?? '')
            ) {
                // Two lecture slots make one continuous practical block.
                $practicalHours = 2;
                $warnings[] = 'AI Only inferred one 2-slot practical/week for '
                    . $subject['subject_name'] . ' (' . $division['division_name']
                    . ') because it is practical-eligible and no practical workload was configured.';
            } else {
                $practicalHours = 0;
            }
        }

        // Fixed mode must not silently omit a subject with no configured workload.
        // AI Only has already inferred a theory default for missing workloads.
        if ($schedulingStrategy !== 'ai_only' && $theoryCount <= 0 && $practicalHours <= 0) {
            $configurationErrors[] = 'No workload configured for active subject '
                . $subject['subject_name'] . ' (' . $division['division_name']
                . '). Set lectures_per_week / fixed theory lectures or configure practical hours, '
                . 'or deactivate/unmap this subject for this division.';
            continue;
        }

        $practicalLabMode = strtolower(trim((string)($subjectSetting['practical_lab_mode'] ?? 'automatic')));
        $fixedLabId = ($practicalLabMode === 'fixed')
            ? (int)($subjectSetting['fixed_lab_id'] ?? 0)
            : 0;

        if ($practicalHours > 0 && $fixedLabId > 0 && !isset($laboratories[$fixedLabId])) {
            $configurationErrors[] = 'Configured fixed lab ID ' . $fixedLabId . ' for '
                . $subject['subject_name'] . ' (' . $division['division_name']
                . ') is not an active/available laboratory. The practical cannot be scheduled.';
            continue;
        }

        // Practicals can occupy one or two consecutive lecture slots per block.
        $practicalBlocksTotal = (int)ceil($practicalHours / 2);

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
                    min(2, max(1, $practicalHours - ($i * 2))),

                'fixed_lab_id' =>
                    $fixedLabId > 0 ? $fixedLabId : null

            ];

        }

    }

}


/*
 * Schedule the most constrained workload first.
 * The final placement/repair stage is greedy: if common subjects consume the
 * available faculty slots first, a high-workload subject such as Statistical
 * Method can be left with no legal slots even when a different ordering may
 * fit. Keep each session attached to its subject, but order sessions by:
 * 1) fewer eligible faculty choices, 2) longer sessions, 3) higher total
 * workload for that division/subject. The GA and final-save stage both use
 * this same session order, so chromosome genes remain aligned with sessions.
 */
$sessionWorkloadCounts = [];
foreach ($sessions as $sessionForCount) {
    $workloadKey = (int)$sessionForCount['division_id'] . '|' . (int)$sessionForCount['subject_id'];
    $sessionWorkloadCounts[$workloadKey] = ($sessionWorkloadCounts[$workloadKey] ?? 0) + 1;
}

usort($sessions, function ($a, $b) use ($sessionWorkloadCounts) {
    $facultyChoicesA = count(array_unique(array_map('intval', $a['faculty_ids'] ?? [])));
    $facultyChoicesB = count(array_unique(array_map('intval', $b['faculty_ids'] ?? [])));
    if ($facultyChoicesA !== $facultyChoicesB) {
        return $facultyChoicesA <=> $facultyChoicesB;
    }

    $durationA = (int)($a['duration'] ?? 1);
    $durationB = (int)($b['duration'] ?? 1);
    if ($durationA !== $durationB) {
        return $durationB <=> $durationA;
    }

    $keyA = (int)$a['division_id'] . '|' . (int)$a['subject_id'];
    $keyB = (int)$b['division_id'] . '|' . (int)$b['subject_id'];
    $workloadA = $sessionWorkloadCounts[$keyA] ?? 0;
    $workloadB = $sessionWorkloadCounts[$keyB] ?? 0;
    if ($workloadA !== $workloadB) {
        return $workloadB <=> $workloadA;
    }

    return ((int)$a['division_id'] <=> (int)$b['division_id'])
        ?: ((int)$a['subject_id'] <=> (int)$b['subject_id']);
});

if ($configurationErrors) {
    $errorItems = '';
    foreach (array_unique($configurationErrors) as $configurationError) {
        $errorItems .= '<li>' . h($configurationError) . '</li>';
    }

    failMessage(
        '<p>Generation stopped before saving because some active subjects cannot be scheduled safely. '
        . 'Fix the items below and run the Genetic Algorithm again. Your previous timetable has not been changed.</p>'
        . '<ul>' . $errorItems . '</ul>'
    );
}

if (!$sessions) {

    failMessage(
        'No schedulable lectures or practicals were found. Check subject mappings and weekly workload settings.'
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


if ($checkCrossCourseConflicts) {
    $fixedResult = mysqli_query(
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

    if (!$fixedResult) {
        failMessage('Unable to load existing timetables for cross-course conflict checking: '
            . h(mysqli_error($conn)));
    }

    while ($r = mysqli_fetch_assoc($fixedResult)) {
        // Selected divisions are regenerated in this run, so their old entries
        // must not block the new plan. Other saved divisions remain fixed.
        if (in_array((int)$r['division_id'], $selectedDivisionIds, true)) {
            continue;
        }
        $fixedSchedule[] = $r;
    }
} else {
    // Explicitly disabled: do not compare against other saved divisions.
    // geneHasConflict() still enforces all conflicts inside the new plan.
    $warnings[] = 'Cross-course conflict checking is OFF. Existing timetables from other divisions will not block this generation; conflicts inside the newly generated timetable are still prevented.';
}


/* =====================================================
   RANDOM GENE
===================================================== */

function randomGeneForSession(
    $session,
    $activeDays,
    $slotRange,
    $classrooms,
    $laboratories
) {
    global $fixedClassroomByDivision;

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

        $divisionId = (int)($session['division_id'] ?? 0);
        if (!empty($fixedClassroomByDivision[$divisionId])
            && isset($classrooms[(int)$fixedClassroomByDivision[$divisionId]])) {
            $room = (int)$fixedClassroomByDivision[$divisionId];
        } else {
            $keys = array_keys($classrooms);
            if ($keys) {
                $room = $keys[array_rand($keys)];
            }
        }

    } else {

        $fixedLabId = (int)($session['fixed_lab_id'] ?? 0);

        if ($fixedLabId > 0 && isset($laboratories[$fixedLabId])) {
            $lab = $fixedLabId;
        } else {
            $keys = array_keys($laboratories);

            if ($keys) {
                $lab = $keys[array_rand($keys)];
            }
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

    // Slot numbers continue after lunch; shift afternoon periods by the break length.
    if ($lunchStartMinutes !== null && $lunchEndMinutes !== null
        && $start >= $lunchStartMinutes) {
        $start += max(0, $lunchEndMinutes - $lunchStartMinutes);
    }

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



    /* Practical */

    if (
        (int)($session['duration'] ?? 1) === 2
    ) {

        if (
            $gene['slot']
            >=
            $lecturesPerDay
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


    /* Faculty availability is enforced only in Fixed Settings + AI.
       Check every occupied slot, including both slots of a practical block. */
    global $respectFacultyAvailability;
    if ($respectFacultyAvailability) {
        $duration = max(1, (int)($session['duration'] ?? 1));
        for ($availabilityOffset = 0; $availabilityOffset < $duration; $availabilityOffset++) {
            $availabilitySlot = (int)$gene['slot'] + $availabilityOffset;
            if (!facultyAvailable(
                $availability,
                (int)$gene['faculty_id'],
                (string)$gene['day'],
                $availabilitySlot
            )) {
                return true;
            }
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
        (int)($session['duration'] ?? 1) === 2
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

        /* HARD RULES for the same subject within one division/day:
           - Theory sessions cannot repeat on the same day.
           - A practical block cannot share its day with another practical
             block or a theory lecture of that same subject. */
        if (
            (int)$session['division_id'] === (int)$otherSession['division_id']
            && (int)$session['subject_id'] === (int)$otherSession['subject_id']
        ) {
            $sessionType = (string)($session['type'] ?? '');
            $otherType = (string)($otherSession['type'] ?? '');
            if (
                ($sessionType === 'Theory' && $otherType === 'Theory')
                || $sessionType === 'Practical'
                || $otherType === 'Practical'
            ) {
                return true;
            }
        }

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
                    $laboratories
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
                    $laboratories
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



        /* Practical */

        if (
            (int)($session['duration'] ?? 1) === 2
        ) {

            if (
                $gene['slot']
                >=
                $lecturesPerDay
            ) {

                $hard += 1000;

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


        /* Availability is a hard constraint only for Fixed Settings + AI. */
        global $respectFacultyAvailability;
        if ($respectFacultyAvailability) {
            $duration = max(1, (int)($session['duration'] ?? 1));
            for ($availabilityOffset = 0; $availabilityOffset < $duration; $availabilityOffset++) {
                if (!facultyAvailable(
                    $availability,
                    (int)$gene['faculty_id'],
                    (string)$gene['day'],
                    (int)$gene['slot'] + $availabilityOffset
                )) {
                    $hard += 1000;
                }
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
            (int)($session['duration'] ?? 1) === 2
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
    $mutationRate
) {
    global $fixedClassroomByDivision;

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


        // Keep mutation aligned with the gene after crossover. A chromosome gene
        // carries its own session; indexing $sessions by the chromosome key can
        // fail when a child has a different length/order.
        $session = $gene['_session'] ?? ($sessions[$i] ?? null);
        if (!is_array($session)) {
            continue;
        }

        $facultyIds = array_values(array_filter(
            (array)($session['faculty_ids'] ?? []),
            static fn($id) => (int)$id > 0
        ));
        if (!$facultyIds) {
            // Do not call array_rand() on a missing/empty faculty list.
            continue;
        }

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


        $gene['faculty_id'] = $facultyIds[array_rand($facultyIds)];
        // Preserve the session metadata used by fitness/repair after mutation.
        $gene['_session'] = $session;


        if (
            $session['type']
            ===
            'Theory'
        ) {

            $divisionId = (int)($session['division_id'] ?? 0);
            if (!empty($fixedClassroomByDivision[$divisionId])
                && isset($classrooms[(int)$fixedClassroomByDivision[$divisionId]])) {
                $gene['classroom_id'] = (int)$fixedClassroomByDivision[$divisionId];
            } else {
                $keys = array_keys($classrooms);
                $gene['classroom_id'] = $keys ? $keys[array_rand($keys)] : null;
            }

            $gene['lab_id'] = null;

        } else {

            $fixedLabId = (int)($session['fixed_lab_id'] ?? 0);

            if ($fixedLabId > 0 && isset($laboratories[$fixedLabId])) {
                $gene['lab_id'] = $fixedLabId;
            } else {
                $keys = array_keys($laboratories);

                if ($keys) {
                    $gene['lab_id'] = $keys[array_rand($keys)];
                } else {
                    $gene['lab_id'] = null;
                }
            }

            $gene['classroom_id'] = null;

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
    $lecturesPerDay,
    $startMinutes,
    $lectureDuration,
    $lunchStartMinutes,
    $lunchEndMinutes
) {
    global $fixedClassroomByDivision;

    $repaired = [];


    foreach ($chromosome as $i => $gene) {
        // Defensive alignment: malformed/short chromosomes must never trigger
        // undefined session keys or array_rand(null). Prefer session metadata
        // carried by the gene, then fall back to the matching session index.
        $session = $gene['_session'] ?? ($sessions[$i] ?? null);
        if (!is_array($session)) {
            continue;
        }

        $facultyIds = array_values(array_filter(
            (array)($session['faculty_ids'] ?? []),
            static fn($id) => (int)$id > 0
        ));
        if (!$facultyIds) {
            // There is no safe faculty assignment for this gene; skip it here.
            // The final constraint-first placement will report the missing session.
            continue;
        }

        $gene['_session'] = $session;

        /* Normalize faculty/resource values before conflict checking. */
        if (!in_array((int)($gene['faculty_id'] ?? 0), array_map('intval', $facultyIds), true)) {
            $gene['faculty_id'] = $facultyIds[array_rand($facultyIds)];
        }

        if (($session['type'] ?? '') === 'Theory') {
            $divisionId = (int)($session['division_id'] ?? 0);
            $fixedRoomId = (int)($fixedClassroomByDivision[$divisionId] ?? 0);
            if ($fixedRoomId > 0 && isset($classrooms[$fixedRoomId])) {
                $gene['classroom_id'] = $fixedRoomId;
            } else {
                $roomId = (int)($gene['classroom_id'] ?? 0);
                if (!$roomId || !isset($classrooms[$roomId])) {
                    $roomIds = array_keys($classrooms);
                    $gene['classroom_id'] = $roomIds ? $roomIds[array_rand($roomIds)] : null;
                }
            }
            $gene['lab_id'] = null;
        } else {
            $gene['classroom_id'] = null;
            $fixedLabId = (int)($session['fixed_lab_id'] ?? 0);
            if ($fixedLabId > 0 && isset($laboratories[$fixedLabId])) {
                $gene['lab_id'] = $fixedLabId;
            } else {
                $labId = (int)($gene['lab_id'] ?? 0);
                if (!$labId || !isset($laboratories[$labId])) {
                    $labIds = array_keys($laboratories);
                    $gene['lab_id'] = $labIds ? $labIds[array_rand($labIds)] : null;
                }
            }
        }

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
                        $laboratories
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
                $mutationRate
            );


        $childB =
            mutate(
                $childB,
                $sessions,
                $activeDays,
                $slotRange,
                $classrooms,
                $laboratories,
                $mutationRate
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
        $lecturesPerDay,
        $startMinutes,
        $lectureDuration,
        $lunchStartMinutes,
        $lunchEndMinutes
    );

if (count($best) !== count($sessions)) {
    // The final constraint-first scheduler below makes an independent placement
    // attempt; do not abort early just because the GA chromosome is incomplete.
    $warnings[] = 'The Genetic Algorithm chromosome contained ' . count($best) . ' of '
        . count($sessions) . ' sessions. The final scheduler attempted a fresh constraint-checked placement.';
}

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
                type,
                generation_method,
                timetable_group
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
    $unscheduled = []; // A timetable is saved only when this remains empty.

    // Unique identifier for this complete GA generation.
    $timetableGroup = 'GA-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3));
    $generationMethod = 'Genetic Algorithm';

    /*
     * FINAL COMPLETE-PLACEMENT SEARCH
     * Constraint-first backtracking:
     * - Prebuild candidates once per session.
     * - At each depth choose the unplaced session with the fewest currently
     *   legal candidates (MRV heuristic), rather than a fixed session order.
     * - Stop early when a session has zero legal candidates.
     */
    $finalPlan = null;
    $lastFailedSession = null;
    $searchNodes = 0;
    $maxSearchNodes = 400000; // Increased after candidate pruning; bounded to protect PHP execution time.

    $departmentByDivision = [];
    foreach ($divisions as $divisionRow) {
        $departmentByDivision[(int)$divisionRow['division_id']] = (int)$divisionRow['department_id'];
    }

    $candidateLists = [];
    foreach ($sessions as $sessionIndex => $sessionForCandidates) {
        $daysForSession = $activeDays;
        $slotsForSession = $slotRange;
        shuffle($daysForSession);
        shuffle($slotsForSession);

        $facultyOptions = array_values(array_unique(array_map('intval', $sessionForCandidates['faculty_ids'] ?? [])));
        shuffle($facultyOptions);

        if ($sessionForCandidates['type'] === 'Theory') {
            $divisionIdForRoom = (int)($sessionForCandidates['division_id'] ?? 0);
            $fixedRoomForDivision = (int)($fixedClassroomByDivision[$divisionIdForRoom] ?? 0);
            if ($fixedRoomForDivision > 0 && isset($classrooms[$fixedRoomForDivision])) {
                $resourceOptions = [$fixedRoomForDivision];
            } else {
                $resourceOptions = array_map('intval', array_keys($classrooms));
            }
        } else {
            $fixedSessionLab = (int)($sessionForCandidates['fixed_lab_id'] ?? 0);
            $resourceOptions = ($fixedSessionLab > 0 && isset($laboratories[$fixedSessionLab]))
                ? [$fixedSessionLab]
                : array_map('intval', array_keys($laboratories));
        }
        shuffle($resourceOptions);

        $candidateLists[$sessionIndex] = [];
        foreach ($daysForSession as $candidateDay) {
            foreach ($slotsForSession as $candidateSlot) {
                // Do not create starts that cannot fit a two-slot practical.
                if ((int)$sessionForCandidates['duration'] === 2
                    && (int)$candidateSlot >= $lecturesPerDay) {
                    continue;
                }

                foreach ($facultyOptions as $candidateFaculty) {
                    foreach ($resourceOptions as $candidateResource) {
                        $candidateLists[$sessionIndex][] = [
                            'day' => $candidateDay,
                            'slot' => (int)$candidateSlot,
                            'faculty_id' => (int)$candidateFaculty,
                            'classroom_id' => $sessionForCandidates['type'] === 'Theory' ? (int)$candidateResource : null,
                            'lab_id' => $sessionForCandidates['type'] === 'Practical' ? (int)$candidateResource : null,
                            '_session' => $sessionForCandidates,
                            // GA is a preference only. The constraint solver still
                            // validates every placement and can reject this choice.
                            '_ga_preference' => (isset($best[$sessionIndex])
                                && (string)($best[$sessionIndex]['day'] ?? '') === (string)$candidateDay
                                && (int)($best[$sessionIndex]['slot'] ?? 0) === (int)$candidateSlot
                                && (int)($best[$sessionIndex]['faculty_id'] ?? 0) === (int)$candidateFaculty
                                && (int)($best[$sessionIndex]['classroom_id'] ?? 0) === (int)($sessionForCandidates['type'] === 'Theory' ? $candidateResource : 0)
                                && (int)($best[$sessionIndex]['lab_id'] ?? 0) === (int)($sessionForCandidates['type'] === 'Practical' ? $candidateResource : 0)) ? 1 : 0,
                            // Random tie-breaker prevents every practical from
                            // being pulled to the first available period.
                            '_random_rank' => random_int(0, 99),
                        ];
                    }
                }
            }
        }
    }

    $solvePlacement = function ($plan, $used, $unassigned) use (
        &$solvePlacement, &$searchNodes, $maxSearchNodes, &$lastFailedSession,
        $sessions, &$candidateLists, $fixedSchedule, $availability,
        $lecturesPerDay, $startMinutes, $lectureDuration,
        $lunchStartMinutes, $lunchEndMinutes
    ) {
        if (!$unassigned) {
            return $plan;
        }
        if ($searchNodes >= $maxSearchNodes) {
            return null;
        }

        // Minimum-remaining-values: select the next session with the fewest
        // legal choices under the placements already made.
        $chosenIndex = null;
        $chosenCandidates = null;
        $fewest = PHP_INT_MAX;

        foreach ($unassigned as $sessionIndex) {
            $session = $sessions[$sessionIndex];
            $legal = [];

            foreach ($candidateLists[$sessionIndex] as $candidateGene) {
                $searchNodes++;
                if ($searchNodes > $maxSearchNodes) {
                    return null;
                }

                if (!geneHasConflict(
                    $candidateGene, $session, $used, $fixedSchedule, $availability,
                    $lecturesPerDay, $startMinutes, $lectureDuration,
                    $lunchStartMinutes, $lunchEndMinutes
                )) {
                    $legal[] = $candidateGene;
                    // This session already has more choices than our current
                    // best; stop counting it and inspect the next variable.
                    if (count($legal) >= $fewest) {
                        break;
                    }
                }
            }

            if (!$legal) {
                $lastFailedSession = $session;
                return null;
            }

            if (count($legal) < $fewest) {
                $fewest = count($legal);
                $chosenIndex = $sessionIndex;
                $chosenCandidates = $legal;
                if ($fewest === 1) {
                    break;
                }
            }
        }

        if ($chosenIndex === null || !$chosenCandidates) {
            return null;
        }

        // Normalize the selected session key after the null/empty guard.
        // This also makes the array-key type explicit for PHP static analysis.
        $selectedIndex = (int)$chosenIndex;
        if (!array_key_exists($selectedIndex, $sessions)) {
            return null;
        }

        // Prefer balanced daily loads and compact, sequential periods before
        // trying alternate legal candidates. This makes the full solution less gappy.
        usort($chosenCandidates, function ($a, $b) use ($plan, $sessions, $selectedIndex) {
            $divisionId = (int)$sessions[$selectedIndex]['division_id'];
            $scoreCandidate = function ($candidate) use ($plan, $sessions, $divisionId, $selectedIndex) {
                $occupied = [];
                $sameSubjectSameDay = 0;
                $sameFacultyPracticalSameDay = 0;
                $chosenSession = $sessions[$selectedIndex];
                foreach ($plan as $placedIndex => $placedGene) {
                    $placedSession = $sessions[$placedIndex];
                    if ((int)$placedSession['division_id'] !== $divisionId
                        || (string)$placedGene['day'] !== (string)$candidate['day']) {
                        continue;
                    }
                    $placedDuration = (int)($placedSession['duration'] ?? 1);
                    for ($sl = (int)$placedGene['slot']; $sl < (int)$placedGene['slot'] + $placedDuration; $sl++) {
                        $occupied[$sl] = true;
                    }
                    if ((int)$placedSession['subject_id'] === (int)$chosenSession['subject_id']) {
                        $sameSubjectSameDay++;
                    }
                    if (($chosenSession['type'] ?? '') === 'Practical'
                        && ($placedSession['type'] ?? '') === 'Practical'
                        && (int)$placedGene['faculty_id'] === (int)$candidate['faculty_id']) {
                        $sameFacultyPracticalSameDay++;
                    }
                }
                $slot = (int)$candidate['slot'];
                $gapPenalty = 0;
                for ($prior = 1; $prior < $slot; $prior++) {
                    if (!isset($occupied[$prior])) $gapPenalty += 1000;
                }
                // Keep the timetable compact, but don't force all practicals
                // to the first slot; avoid same-subject repeats on one day.
                // Compactness is the primary soft objective: fill an earlier
                // hole before opening a later slot. Do not penalize a day merely
                // because it already has sessions; that spreads classes across
                // days and can create visible gaps.
                $occupiedCount = count($occupied);
                $maxOccupied = $occupied ? max(array_keys($occupied)) : 0;
                $startsAfterRun = ($occupiedCount > 0 && $slot > $maxOccupied + 1) ? 1 : 0;
                return (($candidate['_ga_preference'] ?? 0) ? -2500 : 0)
                    + ($gapPenalty * 10000)
                    + ($startsAfterRun * 5000)
                    + ($slot * 10)
                    + ($sameSubjectSameDay * 5000)
                    + ($sameFacultyPracticalSameDay * 250)
                    + (int)($candidate['_random_rank'] ?? 0);
            };
            return $scoreCandidate($a) <=> $scoreCandidate($b);
        });

        $nextUnassigned = array_values(array_diff($unassigned, [$chosenIndex]));
        foreach ($chosenCandidates as $candidateGene) {
            if ($searchNodes >= $maxSearchNodes) {
                return null;
            }

            $nextPlan = $plan;
            $nextPlan[$chosenIndex] = $candidateGene;
            $nextUsed = $used;
            $nextUsed[] = $candidateGene;

            // Forward checking: reject this branch immediately if any remaining
            // session has no legal candidate after the tentative placement.
            // This avoids descending into branches that are already impossible.
            $branchFeasible = true;
            foreach ($nextUnassigned as $remainingIndex) {
                $hasLegalChoice = false;
                foreach ($candidateLists[$remainingIndex] as $remainingCandidate) {
                    $searchNodes++;
                    if ($searchNodes > $maxSearchNodes) {
                        $branchFeasible = false;
                        break 2;
                    }
                    if (!geneHasConflict(
                        $remainingCandidate, $sessions[$remainingIndex], $nextUsed,
                        $fixedSchedule, $availability, $lecturesPerDay, $startMinutes,
                        $lectureDuration, $lunchStartMinutes, $lunchEndMinutes
                    )) {
                        $hasLegalChoice = true;
                        break;
                    }
                }
                if (!$hasLegalChoice) {
                    $lastFailedSession = $sessions[$remainingIndex];
                    $branchFeasible = false;
                    break;
                }
            }
            if (!$branchFeasible) {
                if ($searchNodes >= $maxSearchNodes) return null;
                continue;
            }

            $result = $solvePlacement($nextPlan, $nextUsed, $nextUnassigned);
            if ($result !== null) {
                return $result;
            }
        }

        $lastFailedSession = $sessions[$chosenIndex];
        return null;
    };

    $allSessionIndexes = array_keys($sessions);

    // Bounded randomized restarts: if a search attempt exhausts its node budget,
    // reshuffle candidate tie-breaks and try once more. If the search proves a
    // branch impossible before the budget is exhausted, do not waste time rerunning.
    $finalPlan = null;
    $maxSearchAttempts = 2;
    $searchAttempt = 0;
    $searchBudgetExhausted = false;
    do {
        $searchAttempt++;
        $searchNodes = 0;
        $lastFailedSession = null;

        if ($searchAttempt > 1) {
            foreach ($candidateLists as &$retryCandidates) {
                foreach ($retryCandidates as &$retryCandidate) {
                    $retryCandidate['_random_rank'] = random_int(0, 99);
                }
                unset($retryCandidate);
                shuffle($retryCandidates);
            }
            unset($retryCandidates);
        }

        $finalPlan = $solvePlacement([], [], $allSessionIndexes);
        $searchBudgetExhausted = ($searchNodes >= $maxSearchNodes);

        if (is_array($finalPlan) && count($finalPlan) === count($sessions)) {
            break;
        }
    } while ($searchBudgetExhausted && $searchAttempt < $maxSearchAttempts);

    $partialScheduleUsed = false;

    if ($finalPlan === null || count($finalPlan) !== count($sessions)) {
        /*
         * Best-effort fallback: preserve all constraints and schedule as many
         * sessions as possible after the complete search budget is exhausted.
         * This is deliberately not allowed to invent/drop workload silently:
         * every unplaced session is listed in the result report.
         */
        $partialScheduleUsed = true;
        $finalPlan = [];
        $partialUsed = [];
        $remainingIndexes = $allSessionIndexes;
        $placedSlotsByDivisionDay = [];
        $sessionDayCounts = [];

        // Practical blocks first, then sessions with fewer resource/faculty choices.
        usort($remainingIndexes, function ($ia, $ib) use ($sessions, $candidateLists) {
            $sa = $sessions[$ia];
            $sb = $sessions[$ib];
            $pa = (($sa['type'] ?? '') === 'Practical') ? 0 : 1;
            $pb = (($sb['type'] ?? '') === 'Practical') ? 0 : 1;
            if ($pa !== $pb) return $pa <=> $pb;
            $ca = count($candidateLists[$ia] ?? []);
            $cb = count($candidateLists[$ib] ?? []);
            if ($ca !== $cb) return $ca <=> $cb;
            return ((int)$sb['duration'] <=> (int)$sa['duration']);
        });

        foreach ($remainingIndexes as $sessionIndex) {
            $session = $sessions[$sessionIndex];
            $bestCandidate = null;
            $bestScore = PHP_INT_MAX;

            foreach ($candidateLists[$sessionIndex] ?? [] as $candidateGene) {
                if (geneHasConflict(
                    $candidateGene, $session, $partialUsed, $fixedSchedule, $availability,
                    $lecturesPerDay, $startMinutes, $lectureDuration,
                    $lunchStartMinutes, $lunchEndMinutes
                )) {
                    continue;
                }

                $divisionId = (int)$session['division_id'];
                $day = (string)$candidateGene['day'];
                $slot = (int)$candidateGene['slot'];
                $dayKey = $divisionId . '|' . $day;
                $existingSlots = $placedSlotsByDivisionDay[$dayKey] ?? [];
                $dayLoad = count($existingSlots);
                $gapPenalty = 0;

                // Prefer contiguous starts: penalize a later period if earlier
                // periods in that division/day are still empty.
                for ($priorSlot = 1; $priorSlot < $slot; $priorSlot++) {
                    if (!in_array($priorSlot, $existingSlots, true)) {
                        $gapPenalty += 1000;
                    }
                }

                // Spread sessions across the week. Randomize equally suitable
                // starts so practicals can land early, mid-day, or after lunch.
                // Avoid same-subject duplicates on the same day where possible.
                $sameSubjectSameDay = 0;
                $sameFacultyPracticalSameDay = 0;
                foreach ($partialUsed as $placedGene) {
                    $placedSession = $placedGene['_session'];
                    if ((int)$placedSession['division_id'] !== $divisionId
                        || (string)$placedGene['day'] !== $day) {
                        continue;
                    }
                    if ((int)$placedSession['subject_id'] === (int)$session['subject_id']) {
                        $sameSubjectSameDay++;
                    }
                    if (($session['type'] ?? '') === 'Practical'
                        && ($placedSession['type'] ?? '') === 'Practical'
                        && (int)$placedGene['faculty_id'] === (int)$candidateGene['faculty_id']) {
                        $sameFacultyPracticalSameDay++;
                    }
                }
                // Keep fallback placements compact too: fill an existing hole
                // or append directly after the current run before opening a
                // later period. Avoid spreading every session onto a new day.
                $maxOccupied = $existingSlots ? max($existingSlots) : 0;
                $startsAfterRun = ($dayLoad > 0 && $slot > $maxOccupied + 1) ? 1 : 0;
                $score = ($gapPenalty * 10000)
                    + ($startsAfterRun * 5000)
                    + ($slot * 10)
                    + ($sameSubjectSameDay * 5000)
                    + ($sameFacultyPracticalSameDay * 250)
                    + (int)($candidateGene['_random_rank'] ?? 0);
                if ($score < $bestScore) {
                    $bestScore = $score;
                    $bestCandidate = $candidateGene;
                }
            }

            if ($bestCandidate !== null) {
                $finalPlan[$sessionIndex] = $bestCandidate;
                $partialUsed[] = $bestCandidate;
                $divisionId = (int)$session['division_id'];
                $dayKey = $divisionId . '|' . (string)$bestCandidate['day'];
                $startSlot = (int)$bestCandidate['slot'];
                for ($occupiedSlot = $startSlot; $occupiedSlot < $startSlot + (int)$session['duration']; $occupiedSlot++) {
                    $placedSlotsByDivisionDay[$dayKey][] = $occupiedSlot;
                }
            }
        }
    }


    /*
     * COMPACTNESS REPAIR
     * The first valid complete plan can still contain avoidable holes because
     * MRV chooses the most constrained session, not the globally most compact
     * timetable. Try legal relocations and keep only moves that reduce the
     * division/day gap score. Workload and all hard conflict checks stay intact.
     */
    if (is_array($finalPlan) && count($finalPlan) > 1) {
        $compactnessScore = function ($plan) use ($sessions) {
            $occupiedByDivisionDay = [];
            $daysByDivision = [];
            $slotSum = 0;

            foreach ($plan as $idx => $gene) {
                if (!isset($sessions[$idx], $gene['slot'], $gene['day'])) {
                    continue;
                }
                $session = $sessions[$idx];
                $divisionId = (int)$session['division_id'];
                $day = (string)$gene['day'];
                $key = $divisionId . '|' . $day;
                $daysByDivision[$divisionId][$day] = true;
                $duration = max(1, (int)($session['duration'] ?? 1));

                for ($slot = (int)$gene['slot']; $slot < (int)$gene['slot'] + $duration; $slot++) {
                    $occupiedByDivisionDay[$key][$slot] = true;
                    $slotSum += $slot;
                }
            }

            $score = 0;
            foreach ($occupiedByDivisionDay as $occupied) {
                if (!$occupied) continue;
                $slots = array_keys($occupied);
                $minSlot = min($slots);
                $maxSlot = max($slots);
                // Penalize both leading holes and internal holes, not the normal
                // unused periods after the last scheduled class.
                $score += ($maxSlot - $minSlot + 1 - count($slots)) * 10000;
                $score += ($minSlot - 1) * 1000;
            }
            // A small preference for earlier slots breaks ties without forcing
            // sessions into days/slots that would create conflicts.
            $score += $slotSum * 2;
            return $score;
        };

        $currentScore = $compactnessScore($finalPlan);
        $repairPasses = 2;
        for ($pass = 0; $pass < $repairPasses; $pass++) {
            $improved = false;
            $indexesToRepair = array_keys($finalPlan);
            usort($indexesToRepair, function ($a, $b) use ($finalPlan) {
                return ((int)$finalPlan[$a]['slot'] <=> (int)$finalPlan[$b]['slot']);
            });

            foreach ($indexesToRepair as $sessionIndex) {
                if (!isset($finalPlan[$sessionIndex])) continue;
                $originalGene = $finalPlan[$sessionIndex];
                $otherGenes = $finalPlan;
                unset($otherGenes[$sessionIndex]);

                $candidateOrder = $candidateLists[$sessionIndex] ?? [];
                usort($candidateOrder, function ($a, $b) {
                    return ((int)$a['slot'] <=> (int)$b['slot'])
                        ?: (strcmp((string)$a['day'], (string)$b['day']));
                });

                $bestGene = $originalGene;
                $bestPlanScore = $currentScore;
                foreach ($candidateOrder as $candidateGene) {
                    if ((string)$candidateGene['day'] === (string)$originalGene['day']
                        && (int)$candidateGene['slot'] === (int)$originalGene['slot']
                        && (int)$candidateGene['faculty_id'] === (int)$originalGene['faculty_id']
                        && (int)($candidateGene['classroom_id'] ?? 0) === (int)($originalGene['classroom_id'] ?? 0)
                        && (int)($candidateGene['lab_id'] ?? 0) === (int)($originalGene['lab_id'] ?? 0)) {
                        continue;
                    }

                    if (geneHasConflict(
                        $candidateGene, $sessions[$sessionIndex], array_values($otherGenes),
                        $fixedSchedule, $availability, $lecturesPerDay, $startMinutes,
                        $lectureDuration, $lunchStartMinutes, $lunchEndMinutes
                    )) {
                        continue;
                    }

                    $trialPlan = $otherGenes;
                    $trialPlan[$sessionIndex] = $candidateGene;
                    $trialScore = $compactnessScore($trialPlan);
                    if ($trialScore < $bestPlanScore) {
                        $bestPlanScore = $trialScore;
                        $bestGene = $candidateGene;
                    }
                }

                if ($bestPlanScore < $currentScore) {
                    $finalPlan[$sessionIndex] = $bestGene;
                    $currentScore = $bestPlanScore;
                    $improved = true;
                }
            }
            if (!$improved) break;
        }
    }

    /*
     * UNPLACED-SESSION GAP FILL
     * The best-effort fallback can leave a session unplaced even when a later
     * legal slot is available, because it makes only one greedy pass. Revisit
     * every missing session after compaction and place it into the earliest
     * legal candidate slot. All existing hard conflict checks remain enforced;
     * no workload is dropped and no existing session is overwritten.
     */
    if (is_array($finalPlan) && $finalPlan) {
        $missingIndexes = array_values(array_diff($allSessionIndexes, array_keys($finalPlan)));
        usort($missingIndexes, function ($a, $b) use ($candidateLists, $sessions) {
            $choicesA = count($candidateLists[$a] ?? []);
            $choicesB = count($candidateLists[$b] ?? []);
            if ($choicesA !== $choicesB) return $choicesA <=> $choicesB;
            return ((int)($sessions[$b]['duration'] ?? 1) <=> (int)($sessions[$a]['duration'] ?? 1));
        });

        foreach ($missingIndexes as $missingIndex) {
            $missingSession = $sessions[$missingIndex];
            $candidateOrder = $candidateLists[$missingIndex] ?? [];
            usort($candidateOrder, function ($a, $b) {
                return ((int)$a['slot'] <=> (int)$b['slot'])
                    ?: (strcmp((string)$a['day'], (string)$b['day']))
                    ?: ((int)$a['faculty_id'] <=> (int)$b['faculty_id']);
            });

            foreach ($candidateOrder as $candidateGene) {
                if (!geneHasConflict(
                    $candidateGene, $missingSession, array_values($finalPlan),
                    $fixedSchedule, $availability, $lecturesPerDay, $startMinutes,
                    $lectureDuration, $lunchStartMinutes, $lunchEndMinutes
                )) {
                    $finalPlan[$missingIndex] = $candidateGene;
                    break;
                }
            }
        }
    }

    if (!$finalPlan) {
        throw new Exception(
            'No session could be safely placed. No timetable was saved and the previous timetable has been preserved.'
        );
    }

    // Explicitly collect every required session that could not be placed.
    $unscheduled = [];
    foreach ($sessions as $sessionIndex => $session) {
        if (!isset($finalPlan[$sessionIndex])) {
            $unscheduled[] = $session;
        }
    }

    ksort($finalPlan);
    $best = $finalPlan;

    // COMPLETE-FIRST SAVE POLICY:
    // Never replace an existing timetable with a partial generation. The DELETE
    // above is inside this transaction, so throwing here rolls it back and keeps
    // the previously saved timetable intact. Partial plans are shown as a report
    // only after a separate preview workflow is implemented.
    if (!empty($unscheduled)) {
        $missingLabels = [];
        foreach (array_slice($unscheduled, 0, 8) as $missing) {
            $missingLabels[] = (string)($missing['subject_name'] ?? 'Unknown subject')
                . ' (' . (string)($missing['type'] ?? 'Session') . ')';
        }
        $detail = $missingLabels ? ' Examples: ' . implode(', ', $missingLabels) . '.' : '';
        throw new Exception(
            'Complete-first policy: ' . count($unscheduled) . ' required session(s) remain unplaced. '
            . 'The previous timetable has been preserved; no partial timetable was saved.' . $detail
            . ' Check faculty mapping/availability, classroom and lab capacity, working days, practical blocks and workload.'
        );
    }

    // FINAL RESOURCE ASSIGNMENT GUARD:
    // Re-check fixed division classrooms and fixed practical labs immediately
    // before persistence. This protects against any solver/repair path that
    // might accidentally alter an assigned resource.
    foreach ($finalPlan as $sessionIndex => $gene) {
        if (!isset($sessions[$sessionIndex])) {
            throw new Exception('A generated placement references an unknown session. Previous timetable preserved.');
        }

        $guardSession = $sessions[$sessionIndex];
        $guardDivisionId = (int)($guardSession['division_id'] ?? 0);

        if (($guardSession['type'] ?? '') === 'Theory') {
            $actualRoomId = (int)($gene['classroom_id'] ?? 0);
            if ($actualRoomId <= 0 || !isset($classrooms[$actualRoomId])) {
                throw new Exception(
                    'Theory session ' . ($guardSession['subject_name'] ?? 'Unknown subject')
                    . ' has no valid active classroom. Previous timetable preserved.'
                );
            }

            $requiredRoomId = (int)($fixedClassroomByDivision[$guardDivisionId] ?? 0);
            if ($requiredRoomId > 0 && $actualRoomId !== $requiredRoomId) {
                throw new Exception(
                    'Classroom assignment violation for division ' . $guardDivisionId
                    . ': assigned room ID ' . $requiredRoomId . ' but generated room ID ' . $actualRoomId
                    . '. Previous timetable preserved.'
                );
            }
        } elseif (($guardSession['type'] ?? '') === 'Practical') {
            $actualLabId = (int)($gene['lab_id'] ?? 0);
            if ($actualLabId <= 0 || !isset($laboratories[$actualLabId])) {
                throw new Exception(
                    'Practical session ' . ($guardSession['subject_name'] ?? 'Unknown subject')
                    . ' has no valid active laboratory. Previous timetable preserved.'
                );
            }

            $requiredLabId = (int)($guardSession['fixed_lab_id'] ?? 0);
            if ($requiredLabId > 0 && $actualLabId !== $requiredLabId) {
                throw new Exception(
                    'Fixed laboratory assignment violation for ' . ($guardSession['subject_name'] ?? 'Unknown subject')
                    . ': assigned lab ID ' . $requiredLabId . ' but generated lab ID ' . $actualLabId
                    . '. Previous timetable preserved.'
                );
            }
        }
    }

    // Save only after every required session has a validated placement.
    foreach ($finalPlan as $sessionIndex => $gene) {
        $session = $sessions[$sessionIndex];
        $departmentId = $departmentByDivision[(int)$session['division_id']] ?? 0;

        if ($departmentId <= 0) {
            throw new Exception(
                'Could not identify the department for division ID '
                . (int)$session['division_id'] . '. The previous timetable has been preserved.'
            );
        }

        $slots = range(
            (int)$gene['slot'],
            (int)$gene['slot'] + (int)$session['duration'] - 1
        );

        foreach ($slots as $slot) {
            $classroomId = $session['type'] === 'Theory' ? $gene['classroom_id'] : null;
            $labId = $session['type'] === 'Practical' ? $gene['lab_id'] : null;
            $day = $gene['day'];
            $type = $session['type'];
            $divisionId = (int)$session['division_id'];
            $semesterForDivision = (int)$session['semester_id'];
            $subjectId = (int)$session['subject_id'];
            $facultyId = (int)$gene['faculty_id'];

            mysqli_stmt_bind_param(
                $insertStmt,
                'iiisiiiiisss',
                $departmentId,
                $semesterForDivision,
                $divisionId,
                $day,
                $slot,
                $subjectId,
                $facultyId,
                $classroomId,
                $labId,
                $type,
                $generationMethod,
                $timetableGroup
            );

            if (!mysqli_stmt_execute($insertStmt)) {
                throw new Exception(mysqli_stmt_error($insertStmt));
            }

            $saved++;
        }
    }

mysqli_stmt_close(
        $insertStmt
    );

    // Complete-first policy: partial plans are rejected before inserts; only a complete
    // validated timetable reaches this commit point.
    if ($saved <= 0) {
        throw new Exception('Generation produced no saved timetable rows. The previous timetable has been preserved.');
    }

    mysqli_commit(
        $conn
    );

    // Carry the skipped-subject warning to View Timetable as a one-time notice.
    $_SESSION['ga_generation_notice'] = [
        'generated_at' => date('Y-m-d H:i:s'),
        'saved_rows' => (int)$saved,
        'unmapped_faculty_subjects' => $unmappedFacultySubjects,
        'unscheduled_count' => count($unscheduled),
    ];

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

$scopeLabel = 'All Divisions';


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

<style>
/* Standalone, responsive styling for the GA result page. */
.ga-result-page{max-width:1500px;margin:0 auto;padding:clamp(14px,2.5vw,32px);font-family:Inter,system-ui,-apple-system,"Segoe UI",sans-serif;color:#18243a;background:#f4f7fc;min-height:100vh;line-height:1.55}
.ga-result-page *{box-sizing:border-box}
.ga-result-page .ga-hero{background:linear-gradient(120deg,#1769ff 0%,#6d3df5 100%);padding:clamp(22px,3vw,34px);color:#fff;border-radius:20px 20px 0 0}
.ga-result-page .ga-hero h2{font-size:clamp(1.45rem,2vw,2rem);letter-spacing:-.025em;color:#fff;margin:0 0 8px}
.ga-result-page .ga-hero p{color:rgba(255,255,255,.9);margin:0}
.ga-result-page .ga-main{background:#fff;border:1px solid #e3eaf5;border-radius:0 0 20px 20px;padding:clamp(16px,2.5vw,30px);box-shadow:0 12px 35px rgba(22,45,85,.08)}
.ga-result-page .ga-panel{border:1px solid #e1e8f3;border-radius:15px;padding:18px;background:#fff;margin:16px 0}
.ga-result-page .ga-panel h5,.ga-result-page .ga-panel h4{font-weight:800;color:#1b2c49;margin-top:0}
.ga-result-page .alert{border:1px solid transparent;border-radius:14px;padding:16px 18px;margin:14px 0;line-height:1.55}
.ga-result-page .alert-warning{background:#fff8e8;border-color:#f4d89a;color:#744b00}
.ga-result-page .alert-success{background:#eafaf1;border-color:#b8e7ca;color:#155b35}
.ga-result-page .alert-danger{background:#fff0f0;border-color:#f0c2c2;color:#842029}
.ga-result-page .alert-info{background:#eef6ff;border-color:#c9e0ff;color:#214f85}
.ga-result-page .text-muted{color:#687891!important}
.ga-result-page .border{border-color:#e0e8f3!important}
.ga-result-page .rounded-3{border-radius:12px!important}
.ga-result-page .p-3{padding:16px!important}
.ga-result-page .row{display:flex;flex-wrap:wrap;gap:12px 0;margin-left:-6px;margin-right:-6px}
.ga-result-page .row>[class*="col-"]{padding-left:6px;padding-right:6px;min-width:0}
.ga-result-page .col-md-2{width:16.6667%}.ga-result-page .col-md-3{width:25%}.ga-result-page .col-md-4{width:33.3333%}
.ga-result-page .table-responsive{width:100%;overflow-x:auto;border:1px solid #e0e8f3;border-radius:12px}
.ga-result-page table{border-collapse:collapse;width:100%;min-width:700px;background:#fff;font-size:.92rem}
.ga-result-page th,.ga-result-page td{padding:12px 14px;border:1px solid #e2e8f2;text-align:left;vertical-align:top}
.ga-result-page thead th,.ga-result-page .table-dark th{background:#192b49;color:#fff;font-weight:750;white-space:nowrap}
.ga-result-page tbody tr:nth-child(even){background:#f7f9fd}
.ga-result-page .badge{display:inline-block;padding:5px 9px;border-radius:999px;font-size:.78rem;font-weight:750}
.ga-result-page .bg-primary{background:#e8efff;color:#2454d8}.ga-result-page .bg-warning{background:#fff0ce;color:#875700}
.ga-result-page .btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;border:1px solid transparent;border-radius:10px;padding:10px 15px;font-weight:750;text-decoration:none;cursor:pointer;font:inherit}
.ga-result-page .btn-primary{background:#245cf4;color:#fff;border-color:#245cf4}.ga-result-page .btn-primary:hover{background:#1747cf}
.ga-result-page .btn-outline-secondary{background:#fff;color:#3d4c63;border-color:#cbd5e4}.ga-result-page .form-control,.ga-result-page .form-select{width:100%;border:1px solid #cbd6e5;border-radius:10px;padding:10px 12px;background:#fff;color:#18243a;font:inherit}
.ga-result-page label{font-weight:700;display:block;margin-bottom:6px}.ga-result-page .ga-fix-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px;margin:16px 0}
.ga-result-page .ga-fix-grid .form-control{margin-top:5px}.ga-result-page .ga-note{font-size:.9rem;color:#64748b;margin-top:8px}
.ga-result-page .ga-stat-table{margin-top:24px}.ga-result-page .ga-stat-table td{font-weight:700}
@media(max-width:900px){.ga-result-page .col-md-2,.ga-result-page .col-md-3,.ga-result-page .col-md-4{width:50%}.ga-result-page .ga-fix-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:560px){.ga-result-page{padding:10px}.ga-result-page .ga-main{padding:13px}.ga-result-page .col-md-2,.ga-result-page .col-md-3,.ga-result-page .col-md-4{width:100%}.ga-result-page .ga-fix-grid{grid-template-columns:1fr}.ga-result-page .alert{padding:13px}}
</style>

<div class="container-fluid py-4 ga-result-page">

    <div class="card shadow-sm border-0"
         style="border-radius:18px;overflow:hidden;">

        <div class="text-white ga-hero">

            <h2 class="fw-bold mb-2">

                🧬 Genetic Algorithm Result

            </h2>

            <p class="mb-0">

                Timetable generated successfully.

            </p>

        </div>


        <div class="card-body p-4 ga-main">

            <?php if (!empty($theoryReductions)): ?>
                <div class="alert alert-info">
                    <h5 class="fw-bold mb-2">⚖️ Theory workload adjusted for this generation</h5>
                    <p class="mb-2">Practical hours were left unchanged. These temporary reductions do not update the database settings:</p>
                    <ul class="mb-0">
                        <?php foreach ($theoryReductions as $reduction): ?>
                            <li><?= h($reduction['subject_name']) ?> (<?= h($reduction['division_name']) ?>): <?= (int)$reduction['from'] ?> → <?= (int)$reduction['to'] ?> theory lectures/week</li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if (!empty($unscheduled)): ?>
                <div class="alert alert-warning">
                    <h5 class="fw-bold mb-2">⚠️ Complete timetable not generated</h5>
                    <p class="mb-2">
                        No partial timetable was saved. The previous timetable was preserved because <?= count($unscheduled) ?> required session(s) could not be placed.
                    </p>
                    <ul class="mb-0">
                        <?php foreach (array_slice($unscheduled, 0, 30) as $missingSession): ?>
                            <li><?= h(($missingSession['subject_name'] ?? 'Unknown subject') . ' — ' . ($missingSession['type'] ?? 'Session') . ' (division ID ' . (int)($missingSession['division_id'] ?? 0) . ')') ?></li>
                        <?php endforeach; ?>
                    </ul>
                    <?php if (count($unscheduled) > 30): ?>
                        <p class="mt-2 mb-0">Plus <?= count($unscheduled) - 30 ?> more unplaced session(s).</p>
                    <?php endif; ?>
                </div>
            <?php elseif (!empty($partialScheduleUsed)): ?>
                <div class="alert alert-success">All required sessions were placed after the search fallback.</div>
            <?php else: ?>
                <div class="alert alert-success">All required sessions were placed without conflicts.</div>
            <?php endif; ?>

            <?php if (!empty($unscheduled)): ?>
                <section class="ga-panel" aria-labelledby="ga-fix-heading">
                    <h4 id="ga-fix-heading">🛠️ Try to place the missing sessions</h4>
                    <p>Choose a retry strategy. Stronger GA keeps all configured workloads. The workload-relief option reduces theory by one only for a subject/division with an unplaced theory session and at least 3 theory lectures; practical hours remain unchanged. The reduction applies to this generation only and does not edit saved subject settings.</p>
                    <form method="POST" action="/admin/timetable/process_generate_ga_optimized.php">
                        <?php
                        $reducePairValues = [];
                        foreach ($unscheduled as $missingForRetry) {
                            if (($missingForRetry['type'] ?? '') !== 'Theory') continue;
                            $pair = (int)($missingForRetry['division_id'] ?? 0) . '|' . (int)($missingForRetry['subject_id'] ?? 0);
                            if (!in_array($pair, $reducePairValues, true) && !str_ends_with($pair, '|0')) $reducePairValues[] = $pair;
                        }
                        foreach ($reducePairValues as $pairValue): ?>
                            <input type="hidden" name="reduce_theory_pairs[]" value="<?= h($pairValue) ?>">
                        <?php endforeach; ?>
                        <?php foreach ($_POST as $postKey => $postValue): ?>
                            <?php if (!in_array((string)$postKey, ['population_size', 'generations', 'mutation_rate', 'crossover_rate', 'retry_mode', 'reduce_theory_pairs'], true)): ?>
                                <?php if (is_array($postValue)): ?>
                                    <?php foreach ($postValue as $postItem): ?>
                                        <?php if (!is_array($postItem) && !is_object($postItem)): ?>
                                            <input type="hidden" name="<?= h($postKey) ?>[]" value="<?= h($postItem) ?>">
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                <?php elseif (!is_object($postValue)): ?>
                                    <input type="hidden" name="<?= h($postKey) ?>" value="<?= h($postValue) ?>">
                                <?php endif; ?>
                            <?php endif; ?>
                        <?php endforeach; ?>
                        <div class="ga-fix-grid">
                            <div>
                                <label for="ga_fix_population">Population size</label>
                                <input class="form-control" type="number" id="ga_fix_population" name="population_size" min="20" max="80" value="80" required>
                            </div>
                            <div>
                                <label for="ga_fix_generations">Generations</label>
                                <input class="form-control" type="number" id="ga_fix_generations" name="generations" min="20" max="150" value="150" required>
                            </div>
                            <div>
                                <label for="ga_fix_mutation">Mutation rate</label>
                                <input class="form-control" type="number" id="ga_fix_mutation" name="mutation_rate" min="0" max="1" step="0.01" value="0.18" required>
                            </div>
                            <div>
                                <label for="ga_fix_crossover">Crossover rate</label>
                                <input class="form-control" type="number" id="ga_fix_crossover" name="crossover_rate" min="0" max="1" step="0.01" value="0.85" required>
                            </div>
                        </div>
                        <div class="ga-note">Higher GA settings may take longer. If sessions still cannot be placed, the likely cause is a hard constraint, insufficient room/lab/faculty availability, or too much configured workload—not just low GA settings.</div>
                        <div class="d-flex flex-wrap gap-2 mt-3">
                            <button type="submit" name="retry_mode" value="stronger_ga" class="btn btn-primary">🔁 Retry with stronger GA</button>
                            <?php if ($generationPeriod === 'week'): ?>
                                <button type="submit" name="retry_mode" value="reduce_theory" class="btn btn-outline-secondary">⚖️ Retry: Reduce eligible theory by 1</button>
                            <?php endif; ?>
                        </div>
                        <div class="ga-note">Workload relief is available for whole-week generation. Only theory counts of 3 or more are eligible, and only when that subject/division has an unplaced theory session. Each eligible count is reduced by one for this generation only; practical workloads and lab settings are not modified. If the missing session is practical or theory workload is already 1–2, it is not reduced.</div>
                    </form>
                </section>
            <?php endif; ?>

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

                <table class="table table-bordered ga-stat-table">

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


            <?php if (!empty($unmappedFacultySubjects)): ?>
                <div class="alert alert-warning" role="alert">
                    <b>⚠️ Some subjects were skipped because faculty mapping is missing</b>
                    <p class="mb-2 mt-2">
                        The timetable was generated for the remaining eligible subjects.
                        No random faculty was assigned to these subjects.
                    </p>
                    <ul class="mb-0">
                        <?php foreach ($unmappedFacultySubjects as $missingFacultySubject): ?>
                            <li><?= h($missingFacultySubject['subject_name']) ?> (<?= h($missingFacultySubject['division_name']) ?>)</li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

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
                    slots/resources are insufficient, or faculty, division,
                    classroom, or laboratory conflicts prevent placement.

                </div>

            <?php endif; ?>


            <!-- =================================================
                 BUTTONS
            ================================================== -->

            <div class="d-flex flex-wrap gap-2 mt-4">

                <a
                    href="/dashboard.php?page=view_timetable<?php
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
                        href="/admin/timetable/process_generate_ga_all.php"
                        class="btn btn-success"
                    >

                        ▶️ Generate Next Semester

                    </a>


                    <script>

                    setTimeout(function () {

                        window.location.href =
                            "/admin/timetable/process_generate_ga_all.php";

                    }, 1200);

                    </script>

                <?php else: ?>

                    <a
                        href="/dashboard.php?page=generate_timetable"
                        class="btn btn-success"
                    >

                        🤖 Generate Again

                    </a>

                <?php endif; ?>

            </div>


        </div>

    </div>

</div>