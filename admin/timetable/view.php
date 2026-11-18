<?php
/**
 * ============================================================
 * VIEW GENERATED TIMETABLE
 * ============================================================
 * File:
 * /admin/timetable/view.php
 *
 * Supports:
 * - One department + one semester
 * - One department + ALL semesters
 * - Multiple departments + ALL semesters
 * - All divisions in the same timetable grid
 * - Monday to Saturday
 * - Theory / Practical
 * - Faculty + Room / Lab
 * ============================================================
 */

require_once __DIR__ . '/../../config/database.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (empty($_SESSION['timetable_rearrange_csrf'])) {
    $_SESSION['timetable_rearrange_csrf'] = bin2hex(random_bytes(32));
}

// Show the latest GA generation warning once when the user opens View Timetable.
$gaGenerationNotice = $_SESSION['ga_generation_notice'] ?? null;
if (isset($_SESSION['ga_generation_notice'])) {
    unset($_SESSION['ga_generation_notice']);
}

error_reporting(E_ALL);
ini_set('display_errors', '1');

/* ------------------------------------------------------------
 * HELPERS
 * ------------------------------------------------------------ */

function e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function timeToMinutes(string $time): int
{
    $p = explode(':', $time);
    return ((int)($p[0] ?? 0) * 60) + (int)($p[1] ?? 0);
}

function minutesToTime(int $minutes): string
{
    $minutes %= 1440;
    return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
}

function displayTime(string $time): string
{
    $time = substr($time, 0, 5);
    $p = explode(':', $time);
    $h = (int)($p[0] ?? 0);
    $m = (int)($p[1] ?? 0);

    $suffix = $h >= 12 ? 'PM' : 'AM';
    $dh = $h % 12;
    if ($dh === 0) $dh = 12;

    return sprintf('%d:%02d %s', $dh, $m, $suffix);
}

function normalizeDivisionName(string $name): string
{
    return strtoupper(preg_replace('/\s+/', '', trim($name)));
}

function bindDynamic(mysqli_stmt $stmt, string $types, array &$values): void
{
    $params = [$types];
    foreach ($values as $k => $v) {
        $params[] = &$values[$k];
    }
    call_user_func_array([$stmt, 'bind_param'], $params);
}

/* ------------------------------------------------------------
 * FILTERS
 * ------------------------------------------------------------ */

$departmentIds = [];

if (!empty($_GET['department_ids']) && is_array($_GET['department_ids'])) {
    foreach ($_GET['department_ids'] as $id) {
        $id = (int)$id;
        if ($id > 0) $departmentIds[] = $id;
    }
}

if (empty($departmentIds) && isset($_GET['department_id'])) {
    $id = (int)$_GET['department_id'];
    if ($id > 0) $departmentIds[] = $id;
}

$departmentIds = array_values(array_unique($departmentIds));

/*
 * SEMESTER FILTER
 * ------------------------------------------------------------
 * Supports both old URLs:
 *   ?semester=all
 *   ?semester_id=5
 *
 * And the new form:
 *   ?semester_id=all
 *   ?semester_id=5
 */
$rawSemesterId = trim((string)($_GET['semester_id'] ?? ''));
$semesterMode  = strtolower(trim((string)($_GET['semester'] ?? '')));

$isAllSemesters = ($rawSemesterId === 'all' || $semesterMode === 'all');

$semesterId = $isAllSemesters ? 0 : (int)$rawSemesterId;

$divisionId = (int)($_GET['division_id'] ?? 0);

/* ------------------------------------------------------------
 * GENERATION VIEW CONTEXT
 * ------------------------------------------------------------
 * If the timetable was generated for ONE DAY, the view must show
 * only that selected day. Whole-week generation continues to show
 * all configured working days.
 */
$generationPeriod = strtolower(trim((string)($_GET['generation_period'] ?? 'week')));
$selectedDay = trim((string)($_GET['selected_day'] ?? ''));

if (!in_array($generationPeriod, ['day', 'week'], true)) {
    $generationPeriod = 'week';
}

/* ------------------------------------------------------------
 * LOAD ACTIVE DEPARTMENTS
 * ------------------------------------------------------------ */

$departments = [];

$result = mysqli_query(
    $conn,
    "SELECT department_id, department_name
     FROM departments
     WHERE status = 'Active'
     ORDER BY department_name"
);

if ($result) {
    while ($row = mysqli_fetch_assoc($result)) {
        $departments[] = $row;
    }
}

/* ------------------------------------------------------------
 * SELECTED DEPARTMENT NAMES
 * ------------------------------------------------------------ */

$selectedDepartmentNames = [];

foreach ($departments as $d) {
    if (in_array((int)$d['department_id'], $departmentIds, true)) {
        $selectedDepartmentNames[] = $d['department_name'];
    }
}

/* ------------------------------------------------------------
 * LOAD SEMESTERS
 * ------------------------------------------------------------ */

$semesters = [];

if (!empty($departmentIds)) {
    $deptList = implode(',', array_map('intval', $departmentIds));

    /*
     * IMPORTANT:
     * Do NOT depend on semesters.department_id here.
     *
     * In many installations the semester master rows are global
     * (semester 1..6) or their department_id is not mapped exactly
     * to the department selected on this page.
     *
     * We therefore discover semester IDs through:
     *   1. semesters table
     *   2. divisions table
     *   3. generated timetable table
     *
     * The semester_number is taken from the semesters table whenever
     * available. This makes the dropdown work even when the department
     * mapping in the semesters table is inconsistent.
     */

    $semesterSql = "
        SELECT
            sem.semester_id,
            sem.semester_number,
            sem.academic_year
        FROM semesters sem

        WHERE sem.semester_id IN (
            SELECT DISTINCT d.semester_id
            FROM divisions d
            WHERE d.department_id IN ($deptList)
              AND d.semester_id IS NOT NULL
              AND d.semester_id > 0

            UNION

            SELECT DISTINCT t.semester_id
            FROM timetable t
            WHERE t.department_id IN ($deptList)
              AND t.semester_id IS NOT NULL
              AND t.semester_id > 0
        )

        UNION

        /*
         * Fallback for generated timetable semesters whose master
         * semester row is missing. The ID is still shown so that the
         * generated timetable can be opened.
         */
        SELECT DISTINCT
            t.semester_id,
            NULL AS semester_number,
            NULL AS academic_year
        FROM timetable t
        WHERE t.department_id IN ($deptList)
          AND t.semester_id IS NOT NULL
          AND t.semester_id > 0

        ORDER BY
            CASE
                WHEN semester_number IS NULL THEN 999
                ELSE semester_number
            END,
            semester_id
    ";

    $result = mysqli_query($conn, $semesterSql);

    if ($result) {
        while ($row = mysqli_fetch_assoc($result)) {
            $semesters[] = $row;
        }
    }

    /*
     * Remove duplicate semester IDs.
     */
    $uniqueSemesters = [];

    foreach ($semesters as $sem) {
        $sid = (int)($sem['semester_id'] ?? 0);

        if ($sid <= 0) {
            continue;
        }

        if (!isset($uniqueSemesters[$sid])) {
            $uniqueSemesters[$sid] = $sem;
        } else {
            /*
             * Prefer the row that has the real semester number.
             */
            if (
                empty($uniqueSemesters[$sid]['semester_number']) &&
                !empty($sem['semester_number'])
            ) {
                $uniqueSemesters[$sid] = $sem;
            }
        }
    }

    $semesters = array_values($uniqueSemesters);

    usort($semesters, function ($a, $b) {
        $an = (int)($a['semester_number'] ?? 999);
        $bn = (int)($b['semester_number'] ?? 999);

        if ($an !== $bn) {
            return $an <=> $bn;
        }

        return ((int)$a['semester_id']) <=> ((int)$b['semester_id']);
    });
}

/* ------------------------------------------------------------
 * SEMESTER IDS TO DISPLAY
 * ------------------------------------------------------------ */

$selectedSemesterIds = [];

if ($isAllSemesters) {
    foreach ($semesters as $sem) {
        $selectedSemesterIds[] = (int)$sem['semester_id'];
    }
} elseif ($semesterId > 0) {
    $selectedSemesterIds[] = $semesterId;
}

/* ------------------------------------------------------------
 * LOAD DIVISIONS
 * ------------------------------------------------------------ */

$divisions = [];

if (!empty($departmentIds)) {
    $deptList = implode(',', array_map('intval', $departmentIds));

    $divisionSql = "
        SELECT
            d.division_id,
            d.division_name,
            d.department_id,
            d.semester_id,
            d.year_level,
            d.course_type
        FROM divisions d
        WHERE d.department_id IN ($deptList)
          AND d.status = 'Active'
    ";

    if (!empty($selectedSemesterIds)) {
        $divisionSql .= " AND d.semester_id IN (" .
            implode(',', array_map('intval', $selectedSemesterIds)) . ")";
    } elseif (!$isAllSemesters) {
        $divisionSql .= " AND 1 = 0";
    }

    $divisionSql .= "
        ORDER BY
            d.year_level,
            d.course_type,
            d.division_name,
            d.division_id
    ";

    $result = mysqli_query($conn, $divisionSql);

    if ($result) {
        while ($row = mysqli_fetch_assoc($result)) {
            $divisions[] = $row;
        }
    }
}

/* ------------------------------------------------------------
 * TIMETABLE SETTINGS
 * ------------------------------------------------------------ */

$settings = [
    'college_start'    => '07:30',
    'college_end'      => '13:00',
    'lecture_duration' => 60,
    'lectures_per_day' => 6,
    'working_days'     => 6,
    'lunch_start'      => '10:30',
    'lunch_end'        => '11:00'
];

$result = mysqli_query(
    $conn,
    "SELECT college_start, college_end, lecture_duration,
            lectures_per_day, working_days, lunch_start, lunch_end
     FROM timetable_settings
     ORDER BY setting_id DESC
     LIMIT 1"
);

if ($result && mysqli_num_rows($result) > 0) {
    $db = mysqli_fetch_assoc($result);

    foreach ($settings as $key => $default) {
        if (isset($db[$key]) && $db[$key] !== '') {
            $settings[$key] = $db[$key];
        }
    }
}

/* ------------------------------------------------------------
 * BUILD TIME SLOTS
 * ------------------------------------------------------------ */

$collegeStart = substr((string)$settings['college_start'], 0, 5);
$collegeEnd   = substr((string)$settings['college_end'], 0, 5);
$lunchStart   = substr((string)$settings['lunch_start'], 0, 5);
$lunchEnd     = substr((string)$settings['lunch_end'], 0, 5);

$lectureDuration = max(1, (int)$settings['lecture_duration']);
$lecturesPerDay  = max(1, (int)$settings['lectures_per_day']);

$startMin = timeToMinutes($collegeStart);
$endMin   = timeToMinutes($collegeEnd);
$lunchStartMin = timeToMinutes($lunchStart);
$lunchEndMin   = timeToMinutes($lunchEnd);

$slotTimes = [];
$current = $startMin;

for ($slot = 1; $slot <= $lecturesPerDay; $slot++) {

    if ($current >= $lunchStartMin && $current < $lunchEndMin) {
        $current = $lunchEndMin;
    }

    $slotStart = $current;
    $slotEnd = $slotStart + $lectureDuration;

    if ($slotStart >= $endMin) break;

    if (
        $slotStart < $lunchStartMin &&
        $slotEnd > $lunchStartMin &&
        $slotStart < $lunchEndMin
    ) {
        $slotStart = $lunchEndMin;
        $slotEnd = $slotStart + $lectureDuration;
    }

    if ($slotEnd > $endMin) break;

    $slotTimes[$slot] = [
        'start' => minutesToTime($slotStart),
        'end'   => minutesToTime($slotEnd)
    ];

    $current = $slotEnd;
}

/* ------------------------------------------------------------
 * WORKING DAYS
 * ------------------------------------------------------------ */

$allDays = [
    'Monday',
    'Tuesday',
    'Wednesday',
    'Thursday',
    'Friday',
    'Saturday',
    'Sunday'
];

$workingDaysCount = max(1, min(7, (int)$settings['working_days']));
$configuredDays = array_slice($allDays, 0, $workingDaysCount);

if ($generationPeriod === 'day') {
    // One-day view: always render only the requested day.
    // If the day is missing/invalid, use the first configured working day
    // instead of silently switching back to whole-week mode.
    if (!in_array($selectedDay, $configuredDays, true)) {
        $selectedDay = $configuredDays[0] ?? 'Monday';
    }
    $days = [$selectedDay];
} else {
    $generationPeriod = 'week';
    $selectedDay = '';
    $days = $configuredDays;
}

/* ------------------------------------------------------------
 * EDIT / EXPORT SUPPORT DATA
 * ------------------------------------------------------------ */
$editSubjects = [];
$editFaculty = [];
$editClassrooms = [];
$editLabs = [];

/*
 * EDIT SUBJECTS MUST MATCH THE CURRENT TIMETABLE CONTEXT.
 * Never show subjects from other departments/semesters/divisions.
 * The subject_divisions mapping is the source for valid subjects.
 */
if (!empty($departmentIds)) {
    $editDeptList = implode(',', array_map('intval', $departmentIds));
    $editSubjectSql = "
        SELECT DISTINCT
            s.subject_id,
            s.subject_code,
            s.subject_name,
            ed.division_id
        FROM subjects s
        INNER JOIN subject_divisions sd
            ON sd.subject_id = s.subject_id
        INNER JOIN divisions ed
            ON ed.division_id = sd.division_id
        WHERE ed.department_id IN ($editDeptList)
    ";

    if (!$isAllSemesters && !empty($selectedSemesterIds)) {
        $editSubjectSql .= " AND ed.semester_id IN (" . implode(',', array_map('intval', $selectedSemesterIds)) . ")";
    }

    if ($divisionId > 0) {
        $editSubjectSql .= " AND ed.division_id = " . (int)$divisionId;
    }

    $editSubjectSql .= " ORDER BY s.subject_name";

    if ($result = mysqli_query($conn, $editSubjectSql)) {
        while ($r = mysqli_fetch_assoc($result)) $editSubjects[] = $r;
    }
}

/* Faculty list is also limited to the selected department where possible. */
if (!empty($departmentIds)) {
    $editDeptList = implode(',', array_map('intval', $departmentIds));
    $editFacultySql = "
        SELECT DISTINCT f.faculty_id, f.name, edf.division_id
        FROM faculty f
        INNER JOIN faculty_subjects fs ON fs.faculty_id = f.faculty_id
        INNER JOIN subjects es ON es.subject_id = fs.subject_id
        INNER JOIN subject_divisions esd ON esd.subject_id = es.subject_id
        INNER JOIN divisions edf ON edf.division_id = esd.division_id
        WHERE edf.department_id IN ($editDeptList)
    ";
    if (!$isAllSemesters && !empty($selectedSemesterIds)) {
        $editFacultySql .= " AND edf.semester_id IN (" . implode(',', array_map('intval', $selectedSemesterIds)) . ")";
    }
    if ($divisionId > 0) {
        $editFacultySql .= " AND edf.division_id = " . (int)$divisionId;
    }
    $editFacultySql .= " ORDER BY f.name";

    if ($result = mysqli_query($conn, $editFacultySql)) {
        while ($r = mysqli_fetch_assoc($result)) $editFaculty[] = $r;
    }
}

/* Exact subject -> mapped faculty options. Used by the manual editor so
 * selecting a subject automatically selects a faculty mapped to it. */
$editSubjectFacultyMap = [];
if (!empty($editSubjects)) {
    $subjectIdsForMap = array_values(array_unique(array_map('intval', array_column($editSubjects, 'subject_id'))));
    if (!empty($subjectIdsForMap)) {
        $subjectIdListForMap = implode(',', $subjectIdsForMap);
        $mapSql = "SELECT fs.subject_id, f.faculty_id, f.name
                    FROM faculty_subjects fs
                    INNER JOIN faculty f ON f.faculty_id = fs.faculty_id
                    WHERE fs.subject_id IN ($subjectIdListForMap)
                    ORDER BY fs.subject_id, f.name";
        if ($mapResult = mysqli_query($conn, $mapSql)) {
            while ($mr = mysqli_fetch_assoc($mapResult)) {
                $sidMap = (int)$mr['subject_id'];
                $editSubjectFacultyMap[$sidMap][] = [
                    'faculty_id' => (int)$mr['faculty_id'],
                    'name' => (string)$mr['name']
                ];
            }
        }
    }
}

if ($result = mysqli_query($conn, "SELECT room_id, room_no, room_name FROM classrooms WHERE status = 'Active' ORDER BY room_no")) {
    while ($r = mysqli_fetch_assoc($result)) $editClassrooms[] = $r;
}
if ($result = mysqli_query($conn, "SELECT lab_id, lab_no, lab_name FROM laboratories WHERE status = 'Active' ORDER BY lab_no")) {
    while ($r = mysqli_fetch_assoc($result)) $editLabs[] = $r;
}

/* ------------------------------------------------------------
 * SAVE A MANUAL TIMETABLE EDIT
 * ------------------------------------------------------------ */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array(($_POST['action'] ?? ''), ['save_timetable_edit','add_timetable_entry'], true)) {
    header('Content-Type: application/json; charset=utf-8');

    $action = (string)($_POST['action'] ?? '');
    $tid = (int)($_POST['timetable_id'] ?? 0);
    $subjectId = (int)($_POST['subject_id'] ?? 0);
    $facultyId = (int)($_POST['faculty_id'] ?? 0);
    $type = trim((string)($_POST['type'] ?? 'Theory'));
    $classroomId = (int)($_POST['classroom_id'] ?? 0);
    $labId = (int)($_POST['lab_id'] ?? 0);
    $postedDivisionId = (int)($_POST['division_id'] ?? 0);
    $postedDepartmentId = (int)($_POST['department_id'] ?? 0);
    $postedSemesterId = (int)($_POST['semester_id'] ?? 0);
    $postedDay = trim((string)($_POST['day'] ?? ''));
    $postedSlot = (int)($_POST['lecture_slot'] ?? 0);

    if ($subjectId <= 0 || $facultyId <= 0 || !in_array($type, ['Theory','Practical'], true)) {
        echo json_encode(['success'=>false,'message'=>'Please select a valid subject, faculty and class type.']); exit;
    }

    /* Resolve the target timetable context. */
    if ($action === 'save_timetable_edit') {
        if ($tid <= 0) { echo json_encode(['success'=>false,'message'=>'Invalid timetable entry.']); exit; }
        $stmt = mysqli_prepare($conn, "SELECT timetable_id, department_id, semester_id, division_id, day, lecture_slot FROM timetable WHERE timetable_id = ? LIMIT 1");
        mysqli_stmt_bind_param($stmt, 'i', $tid);
        mysqli_stmt_execute($stmt);
        $entryResult = mysqli_stmt_get_result($stmt);
        $entry = mysqli_fetch_assoc($entryResult);
        mysqli_stmt_close($stmt);
        if (!$entry) { echo json_encode(['success'=>false,'message'=>'Timetable entry not found.']); exit; }
        $departmentIdEntry = (int)$entry['department_id'];
        $semesterIdEntry = (int)$entry['semester_id'];
        $divisionIdEntry = (int)$entry['division_id'];
        $day = (string)$entry['day'];
        $slot = (int)$entry['lecture_slot'];
    } else {
        if ($postedDepartmentId <= 0 || $postedSemesterId <= 0 || $postedDivisionId <= 0 || $postedDay === '' || $postedSlot <= 0) {
            echo json_encode(['success'=>false,'message'=>'The selected empty period is missing its timetable context.']); exit;
        }
        $departmentIdEntry = $postedDepartmentId;
        $semesterIdEntry = $postedSemesterId;
        $divisionIdEntry = $postedDivisionId;
        $day = $postedDay;
        $slot = $postedSlot;
    }

    $resourceId = $type === 'Practical' ? $labId : $classroomId;
    if ($resourceId <= 0) {
        echo json_encode(['success'=>false,'message'=>$type === 'Practical' ? 'Please select a laboratory.' : 'Please select a classroom.']); exit;
    }

    /* Subject must belong to this exact division. */
    $stmt = mysqli_prepare($conn, "SELECT 1 FROM subject_divisions WHERE subject_id = ? AND division_id = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, 'ii', $subjectId, $divisionIdEntry);
    mysqli_stmt_execute($stmt);
    $subjectOk = (bool)mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    if (!$subjectOk) { echo json_encode(['success'=>false,'message'=>'That subject is not assigned to this division.']); exit; }

    /* Faculty must be mapped to the selected subject and division context. */
    $facultyOk = false;
    $stmt = mysqli_prepare($conn, "SELECT 1 FROM faculty_subjects fs INNER JOIN subject_divisions sd ON sd.subject_id = fs.subject_id WHERE fs.faculty_id = ? AND fs.subject_id = ? AND sd.division_id = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, 'iii', $facultyId, $subjectId, $divisionIdEntry);
    mysqli_stmt_execute($stmt);
    $facultyOk = (bool)mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    if (!$facultyOk) { echo json_encode(['success'=>false,'message'=>'Selected faculty is not mapped to this subject/division.']); exit; }

    /* For a practical, ensure the next slot exists and is not a break. */
    if ($type === 'Practical') {
        $nextSlot = $slot + 1;
        $nextExists = false;
        $settingsRow = null;
        $r = mysqli_query($conn, "SELECT college_start, college_end, lecture_duration, lectures_per_day, working_days, lunch_start, lunch_end FROM timetable_settings ORDER BY setting_id DESC LIMIT 1");
        if ($r) $settingsRow = mysqli_fetch_assoc($r);
        $maxSlots = (int)($settingsRow['lectures_per_day'] ?? 6);
        $nextExists = $nextSlot <= $maxSlots;
        if (!$nextExists) { echo json_encode(['success'=>false,'message'=>'A practical requires the next consecutive period, but no next period is available.']); exit; }
    }

    /* Check faculty/division/resource conflicts. For practical, check both slots. */
    $slotsToCheck = [$slot];
    if ($type === 'Practical') $slotsToCheck[] = $slot + 1;
    foreach ($slotsToCheck as $checkSlot) {
        $sqlConflict = "SELECT timetable_id FROM timetable
                        WHERE timetable_id <> ? AND day = ? AND lecture_slot = ?
                          AND (faculty_id = ? OR division_id = ?
                               OR (? = 'Practical' AND lab_id = ?)
                               OR (? = 'Theory' AND classroom_id = ?))
                        LIMIT 1";
        $stmt = mysqli_prepare($conn, $sqlConflict);
        mysqli_stmt_bind_param($stmt, 'isiiisisi', $tid, $day, $checkSlot, $facultyId, $divisionIdEntry, $type, $labId, $type, $classroomId);
        mysqli_stmt_execute($stmt);
        $conflict = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        if ($conflict) {
            echo json_encode(['success'=>false,'message'=>'This change creates a faculty, division or room/lab conflict in the selected period.']); exit;
        }
    }

    if ($action === 'save_timetable_edit') {
        if ($type === 'Practical') {
            $stmt = mysqli_prepare($conn, "UPDATE timetable SET subject_id=?, faculty_id=?, classroom_id=NULL, lab_id=?, type='Practical' WHERE timetable_id=?");
            mysqli_stmt_bind_param($stmt, 'iiii', $subjectId, $facultyId, $labId, $tid);
        } else {
            $stmt = mysqli_prepare($conn, "UPDATE timetable SET subject_id=?, faculty_id=?, classroom_id=?, lab_id=NULL, type='Theory' WHERE timetable_id=?");
            mysqli_stmt_bind_param($stmt, 'iiii', $subjectId, $facultyId, $classroomId, $tid);
        }
        if (!mysqli_stmt_execute($stmt)) {
            $msg = mysqli_stmt_error($stmt); mysqli_stmt_close($stmt);
            echo json_encode(['success'=>false,'message'=>'Could not save timetable change: '.$msg]); exit;
        }
        mysqli_stmt_close($stmt);
        echo json_encode(['success'=>true,'message'=>'Timetable updated successfully.']); exit;
    }

    /* ADD a new entry into an empty slot. */
    mysqli_begin_transaction($conn);
    try {
        $stmt = mysqli_prepare($conn, "INSERT INTO timetable (department_id, semester_id, division_id, day, lecture_slot, subject_id, faculty_id, classroom_id, lab_id, type) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $classroomValue = $type === 'Theory' ? $classroomId : null;
        $labValue = $type === 'Practical' ? $labId : null;
        mysqli_stmt_bind_param($stmt, 'iiisiiiiss', $departmentIdEntry, $semesterIdEntry, $divisionIdEntry, $day, $slot, $subjectId, $facultyId, $classroomValue, $labValue, $type);
        if (!mysqli_stmt_execute($stmt)) throw new Exception(mysqli_stmt_error($stmt));
        mysqli_stmt_close($stmt);

        if ($type === 'Practical') {
            $secondSlot = $slot + 1;
            $stmt = mysqli_prepare($conn, "INSERT INTO timetable (department_id, semester_id, division_id, day, lecture_slot, subject_id, faculty_id, classroom_id, lab_id, type) VALUES (?, ?, ?, ?, ?, ?, ?, NULL, ?, 'Practical')");
            mysqli_stmt_bind_param($stmt, 'iiisiiii', $departmentIdEntry, $semesterIdEntry, $divisionIdEntry, $day, $secondSlot, $subjectId, $facultyId, $labId);
            if (!mysqli_stmt_execute($stmt)) throw new Exception(mysqli_stmt_error($stmt));
            mysqli_stmt_close($stmt);
        }
        mysqli_commit($conn);
        echo json_encode(['success'=>true,'message'=>'Lecture added to the timetable.']); exit;
    } catch (Throwable $e) {
        mysqli_rollback($conn);
        echo json_encode(['success'=>false,'message'=>'Could not add timetable entry: '.$e->getMessage()]); exit;
    }
}
/* ------------------------------------------------------------
 * LOAD TIMETABLE DATA
 *
 * IMPORTANT:
 * In ALL SEMESTERS mode there is NO semester filter.
 * This is what makes Semester 1,2,3,4,5,6 appear together.
 * ------------------------------------------------------------ */

$timetable = [];
$visibleDivisionNames = [];
$timetableFound = false;

if (!empty($departmentIds) && (!empty($selectedSemesterIds) || $isAllSemesters)) {

    $deptList = implode(',', array_map('intval', $departmentIds));

    $sql = "
        SELECT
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

            s.subject_code,
            s.subject_name,

            f.name AS faculty_name,

            c.room_no,
            c.room_name,

            l.lab_no,
            l.lab_name,

            d.division_name,
            d.year_level,
            d.course_type,

            sem.semester_number,
            sem.academic_year,

            dep.department_name

        FROM timetable t

        LEFT JOIN subjects s
            ON s.subject_id = t.subject_id

        LEFT JOIN faculty f
            ON f.faculty_id = t.faculty_id

        LEFT JOIN classrooms c
            ON c.room_id = t.classroom_id

        LEFT JOIN laboratories l
            ON l.lab_id = t.lab_id

        LEFT JOIN divisions d
            ON d.division_id = t.division_id

        LEFT JOIN semesters sem
            ON sem.semester_id = t.semester_id

        LEFT JOIN departments dep
            ON dep.department_id = t.department_id

        WHERE t.department_id IN ($deptList)
    ";

    $params = [];
    $types = '';

    if (!$isAllSemesters) {
        if (!empty($selectedSemesterIds)) {
            $sql .= " AND t.semester_id IN (" .
                implode(',', array_map('intval', $selectedSemesterIds)) . ")";
        }
    }

    if ($generationPeriod === 'day') {
        $sql .= " AND t.day = ?";
        $params[] = $selectedDay;
        $types .= 's';
    }

    if ($divisionId > 0) {
        $sql .= " AND t.division_id = ?";
        $params[] = $divisionId;
        $types .= 'i';
    }

    $sql .= "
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
    ";

    $stmt = mysqli_prepare($conn, $sql);

    if ($stmt) {

        if (!empty($params)) {
            bindDynamic($stmt, $types, $params);
        }

        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);

        while ($row = mysqli_fetch_assoc($result)) {

            $timetableFound = true;

            $divisionName = trim((string)($row['division_name'] ?? ''));

            if ($divisionName === '') {
                $divisionName = 'Division ' . (int)$row['division_id'];
            }

            $normalized = normalizeDivisionName($divisionName);

            /*
             * One column per division.
             * This gives the desired layout:
             *
             * TIME | FYIT | FYCS | SYIT | SYCS | TYIT | TYCS
             */
            if (!isset($visibleDivisionNames[$normalized])) {
                $visibleDivisionNames[$normalized] = [
                    'name' => $divisionName,
                    'division_ids' => [],
                    'semester_ids' => [],
                    'department_ids' => [],
                    'semester_numbers' => [],
                    'department_names' => []
                ];
            }

            $divisionIdsForColumn =
                &$visibleDivisionNames[$normalized]['division_ids'];

            if (!in_array((int)$row['division_id'], $divisionIdsForColumn, true)) {
                $divisionIdsForColumn[] = (int)$row['division_id'];
            }

            unset($divisionIdsForColumn);

            if (!in_array((int)$row['semester_id'], $visibleDivisionNames[$normalized]['semester_ids'], true)) {
                $visibleDivisionNames[$normalized]['semester_ids'][] = (int)$row['semester_id'];
            }
            if (!in_array((int)$row['department_id'], $visibleDivisionNames[$normalized]['department_ids'], true)) {
                $visibleDivisionNames[$normalized]['department_ids'][] = (int)$row['department_id'];
            }

            if (!in_array((string)$row['semester_number'], $visibleDivisionNames[$normalized]['semester_numbers'], true)) {
                $visibleDivisionNames[$normalized]['semester_numbers'][] =
                    (string)$row['semester_number'];
            }

            if (!in_array((string)$row['department_name'], $visibleDivisionNames[$normalized]['department_names'], true)) {
                $visibleDivisionNames[$normalized]['department_names'][] =
                    (string)$row['department_name'];
            }

            $day = trim((string)$row['day']);
            $slot = (int)$row['lecture_slot'];

            $timetable[$day][$slot][$normalized][] = $row;
        }

        mysqli_stmt_close($stmt);
    }
}

/* ------------------------------------------------------------
 * ADD ACTIVE DIVISION COLUMNS THAT HAVE NO ENTRIES
 * ------------------------------------------------------------ */

foreach ($divisions as $division) {

    if ($divisionId > 0 &&
        (int)$division['division_id'] !== $divisionId) {
        continue;
    }

    $divisionName = trim((string)$division['division_name']);

    if ($divisionName === '') {
        $divisionName = 'Division ' . (int)$division['division_id'];
    }

    $normalized = normalizeDivisionName($divisionName);

    if (!isset($visibleDivisionNames[$normalized])) {
        $visibleDivisionNames[$normalized] = [
            'name' => $divisionName,
            'division_ids' => [(int)$division['division_id']],
            'semester_ids' => [(int)($division['semester_id'] ?? 0)],
            'department_ids' => [(int)($division['department_id'] ?? 0)],
            'semester_numbers' => [],
            'department_names' => []
        ];
    }
}

/* ------------------------------------------------------------
 * SORT COLUMNS
 * ------------------------------------------------------------ */

$preferredOrder = [
    'FYIT' => 1,
    'FYCS' => 2,
    'SYIT' => 3,
    'SYCS' => 4,
    'TYIT' => 5,
    'TYCS' => 6
];

uasort(
    $visibleDivisionNames,
    function ($a, $b) use ($preferredOrder) {

        $ak = normalizeDivisionName($a['name']);
        $bk = normalizeDivisionName($b['name']);

        $ao = $preferredOrder[$ak] ?? 999;
        $bo = $preferredOrder[$bk] ?? 999;

        if ($ao === $bo) {
            return strnatcasecmp($a['name'], $b['name']);
        }

        return $ao <=> $bo;
    }
);

/* ------------------------------------------------------------
 * SUMMARY
 * ------------------------------------------------------------ */

if ($isAllSemesters) {
    $selectedSemesterLabel = 'ALL SEMESTERS (1–6)';
} else {
    $selectedSemesterLabel = 'Select Semester';

    foreach ($semesters as $sem) {
        if ((int)$sem['semester_id'] === $semesterId) {
            $selectedSemesterLabel =
                'Semester ' . (int)$sem['semester_number'];

            if (!empty($sem['academic_year'])) {
                $selectedSemesterLabel .=
                    ' — ' . $sem['academic_year'];
            }

            break;
        }
    }
}

$selectedDepartmentLabel = !empty($selectedDepartmentNames)
    ? implode(' + ', $selectedDepartmentNames)
    : 'Select Department';

$totalEntries = 0;

foreach ($timetable as $dayData) {
    foreach ($dayData as $slotData) {
        foreach ($slotData as $entries) {
            $totalEntries += count($entries);
        }
    }
}

?>
<style>
.view-timetable-page {
    padding: 28px 22px 50px;
    background: linear-gradient(135deg,#f5f8fc 0%,#eef3f8 100%);
    min-height: calc(100vh - 80px);
}

.view-timetable-card {
    max-width: 1550px;
    margin: 0 auto;
    background:#fff;
    border-radius:18px;
    box-shadow:0 12px 35px rgba(20,40,70,.12);
    overflow:hidden;
    border:1px solid #e4eaf2;
}

.view-timetable-title {
    background:linear-gradient(135deg,#2166ff,#6d35ee);
    color:#fff;
    padding:20px 26px;
    font-size:28px;
    font-weight:900;
}

.view-timetable-subtitle {
    margin-top:4px;
    font-size:13px;
    font-weight:500;
    opacity:.95;
}

.view-timetable-filter {
    padding:22px 24px 18px;
}

.view-timetable-filter label {
    display:block;
    font-weight:800;
    margin-bottom:7px;
    color:#1e293b;
}

.view-timetable-filter .form-select {
    min-height:44px;
    border-radius:9px;
}

.view-period-box {
    margin: 4px 0 20px;
    padding: 14px;
    border: 1px solid #dbe4ef;
    border-radius: 12px;
    background: #f8fbff;
}

.view-period-box > label {
    margin-bottom: 10px;
}

.view-period-options {
    display: grid;
    grid-template-columns: repeat(2, minmax(220px, 1fr));
    gap: 10px;
}

.period-option {
    display: grid !important;
    grid-template-columns: auto 1fr;
    grid-template-rows: auto auto;
    column-gap: 9px;
    align-items: center;
    margin: 0 !important;
    padding: 12px 14px;
    border: 1px solid #d5dfec;
    border-radius: 10px;
    background: #fff;
    cursor: pointer;
}

.period-option input {
    grid-row: 1 / span 2;
}

.period-option span {
    font-size: 14px;
}

.period-option small {
    color: #64748b;
    font-weight: 600;
}

.period-option:has(input:checked) {
    border-color: #2166ff;
    background: #eef4ff;
}

.view-day-selector {
    max-width: 320px;
    margin-top: 12px;
}

.view-day-selector label {
    margin-bottom: 6px !important;
}

.dept-buttons {
    display:flex;
    flex-wrap:wrap;
    gap:8px;
    margin-bottom:18px;
}

.dept-button {
    border:1px solid #d5dfec;
    background:#fff;
    padding:9px 13px;
    border-radius:9px;
    cursor:pointer;
    font-weight:700;
}

.dept-button.selected {
    border-color:#2166ff;
    background:#eef4ff;
    color:#1252d4;
}

.view-button {
    width:100%;
    min-height:44px;
    border:0;
    border-radius:9px;
    background:#2166ff;
    color:#fff;
    font-weight:800;
}

.print-button {
    width:100%;
    min-height:44px;
    border:0;
    border-radius:9px;
    background:#198754;
    color:#fff;
    font-weight:800;
}

.timetable-summary {
    margin:4px 24px 20px;
    padding:13px 15px;
    border-radius:10px;
    background:#eef5ff;
    border:1px solid #d3e3ff;
    color:#17385f;
    font-weight:700;
}

.semester-block {
    margin:0 24px 34px;
}

.semester-heading {
    background:linear-gradient(135deg,#2166ff,#6d35ee);
    color:#fff;
    padding:14px 18px;
    border-radius:12px 12px 0 0;
    font-size:18px;
    font-weight:900;
}

.day-title {
    font-size:21px;
    font-weight:900;
    color:#17283c;
    margin:18px 0 10px;
}

.timetable-wrapper {
    overflow-x:auto;
}


/* ==========================================================
   WHOLE WEEK MATRIX — MODERN WEBSITE TABLE
   ========================================================== */
.week-wrapper{border:1px solid #d9e2ef;border-radius:14px;overflow:auto;background:#fff;box-shadow:0 8px 24px rgba(27,46,80,.06)}
.week-timetable-table{width:100%;min-width:1120px;border-collapse:separate;border-spacing:0;table-layout:fixed;background:#fff}
.week-timetable-table th,.week-timetable-table td{border-right:1px solid #dce4ef;border-bottom:1px solid #dce4ef}
.week-timetable-table th:last-child,.week-timetable-table td:last-child{border-right:0}
.week-timetable-table tbody tr:last-child td{border-bottom:0}
.week-timetable-table thead th{height:48px;padding:11px 10px;background:#172a46;color:#fff;text-align:center;font-size:12px;font-weight:800;letter-spacing:.2px}
.week-timetable-table thead th:first-child{width:155px;text-align:left;padding-left:16px}
.week-timetable-table tbody td{height:118px;padding:8px;background:#fff;vertical-align:top}
.week-timetable-table tbody tr:hover td{background:#fbfdff}
.week-timetable-table .week-time-cell{width:155px;background:#f6f8fc!important;color:#253650;font-size:11px;font-weight:800;text-align:center;vertical-align:middle;white-space:nowrap;padding:10px 7px}
.week-time-cell span{display:block;color:#8a96a8;font-size:9px;font-weight:700;margin:2px 0}
.week-class-cell{vertical-align:top!important}
.week-class-card{min-height:99px;padding:10px 11px;border:1px solid #d8e4f4;border-left:4px solid #4f72d8;border-radius:10px;background:linear-gradient(180deg,#f9fbff,#f4f8ff);box-shadow:0 2px 7px rgba(30,48,78,.04)}
.week-class-card.practical{border-color:#f6d6a8;border-left-color:#f59e0b;background:linear-gradient(180deg,#fffaf2,#fff6e9)}
.week-subject-code{font-size:9px;font-weight:900;color:#3157d5;letter-spacing:.5px;margin-bottom:3px}
.week-class-card.practical .week-subject-code{color:#c26b08}
.week-subject-name{font-size:12px;font-weight:800;color:#24344d;line-height:1.35;margin-bottom:7px}
.week-detail{font-size:9.5px;color:#5e6d82;font-weight:650;line-height:1.45}
.week-type-badge{display:inline-block;margin-top:7px;padding:4px 7px;border-radius:999px;background:#e8efff;color:#3157d5;font-size:8px;font-weight:900;letter-spacing:.35px}
.week-class-card.practical .week-type-badge{background:#ffedd5;color:#c2410c}
.week-free-cell{height:99px;display:flex;align-items:center;justify-content:center;border:1px dashed #d8e0eb;border-radius:9px;background:#fafbfd;color:#a5b0bf;font-size:10px;font-weight:800;letter-spacing:.4px}
.week-break-row td{height:48px!important;padding:0!important;background:#fff4f5!important;border-bottom:1px solid #f2cdd1!important;vertical-align:middle!important}
.week-break-time{width:155px;background:#fff0f1!important;color:#b33d48;text-align:center;font-size:10px;font-weight:900;white-space:nowrap}
.week-break-merged{background:linear-gradient(90deg,#fff4f5,#ffecef,#fff4f5)!important;color:#c74752;text-align:center!important;font-size:11px;font-weight:900;letter-spacing:1.2px!important}.week-break-row td:first-child{background:#fff0f1!important;color:#b33d48}
.division-week-card{margin-bottom:28px;border:1px solid #e0e7f1;border-radius:15px;background:#fff;overflow:hidden;box-shadow:0 5px 18px rgba(28,47,79,.05)}
.division-week-title{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:12px 16px;background:#f8faff;border-bottom:1px solid #e0e7f1}
.division-week-title>div{display:flex;align-items:center;gap:8px;color:#263a58;font-size:14px}
.division-week-icon{width:29px;height:29px;display:inline-flex;align-items:center;justify-content:center;border-radius:8px;background:#e9efff;font-size:15px}
.division-week-meta{font-size:10px;font-weight:700;color:#7a8799;padding:5px 9px;border-radius:999px;background:#fff;border:1px solid #dfe6f0}
@media(max-width:900px){.week-timetable-table{min-width:1000px}.week-timetable-table thead th:first-child,.week-timetable-table .week-time-cell{width:135px}.week-timetable-table tbody td{height:108px}.week-class-card{min-height:91px}.week-free-cell{height:91px}}
@media print{.week-wrapper{overflow:visible;border:1px solid #999;box-shadow:none}.week-timetable-table{min-width:0}.division-week-card{box-shadow:none;break-inside:avoid}.division-week-title{background:#f5f5f5}.week-class-card{box-shadow:none}}

.timetable-table {
    width:100%;
    min-width:1100px;
    border-collapse:collapse;
    table-layout:fixed;
    border:1px solid #aebdce;
}

.timetable-table th,
.timetable-table td {
    border:1px solid #aebdce;
    vertical-align:middle;
}

.timetable-table thead th {
    background:#17283c;
    color:#fff;
    text-align:center;
    padding:11px 7px;
    font-size:13px;
    font-weight:900;
}

.timetable-table th.time-column {
    width:145px;
}

.timetable-table tbody td {
    height:108px;
    padding:7px;
    background:#fff;
}

.timetable-table td.time-cell {
    width:145px;
    text-align:center;
    background:#f5f8fc;
    color:#17283c;
    font-weight:900;
    white-space:nowrap;
    font-size:12px;
}

.lecture-card {
    background:#f8fbff;
    border:1px solid #d7e4f2;
    border-radius:9px;
    padding:8px;
    min-height:88px;
}

.lecture-card.practical {
    background:#fff7ed;
    border-color:#fed7aa;
}

.lecture-code {
    font-size:11px;
    font-weight:900;
    color:#0d5ca6;
    margin-bottom:3px;
}

.lecture-card.practical .lecture-code {
    color:#b45309;
}

.lecture-name {
    font-size:12px;
    font-weight:900;
    color:#1e293b;
    line-height:1.25;
}

.lecture-faculty,
.lecture-resource {
    font-size:10px;
    margin-top:4px;
    color:#526274;
    font-weight:700;
}

.type-badge {
    display:inline-block;
    margin-top:5px;
    padding:3px 6px;
    border-radius:999px;
    background:#e0ecff;
    color:#1d4ed8;
    font-size:8px;
    font-weight:900;
}

.practical .type-badge {
    background:#ffedd5;
    color:#c2410c;
}

.break-row td {
    height:42px !important;
    background:#fff0f0 !important;
    color:#c62828;
    text-align:center;
    font-weight:900;
}

.empty-cell {
    text-align:center;
    color:#94a3b8;
    font-size:13px;
}

.no-timetable-box {
    margin:20px 24px 30px;
    padding:30px;
    text-align:center;
    border:1px dashed #cbd5e1;
    border-radius:12px;
    background:#f8fafc;
    color:#475569;
}

@media (max-width: 700px) {
    .view-period-options {
        grid-template-columns: 1fr;
    }
}

@media print {
    .view-timetable-filter,
    .view-timetable-title,
    .timetable-summary {
        display:none !important;
    }

    .view-timetable-page,
    .view-timetable-card {
        background:#fff !important;
        box-shadow:none !important;
        border:0 !important;
        max-width:none !important;
    }

    .semester-block {
        margin:0 0 20px;
    }
}

.timetable-action-bar{margin:0 28px 18px;padding:14px 16px;border:1px solid #dfe6f2;border-radius:14px;background:#fff;display:flex;align-items:center;justify-content:space-between;gap:16px;box-shadow:0 4px 14px rgba(24,39,75,.04)}
.timetable-action-bar>div:first-child{display:flex;flex-direction:column;gap:3px;color:#253650;font-size:13px}.timetable-action-bar>div:first-child span{font-size:11px;color:#77849a}
.timetable-export-buttons{display:flex;gap:8px;flex-wrap:wrap}.export-btn{border:1px solid #d8e1ee;background:#fff;border-radius:9px;padding:8px 12px;font-size:11px;font-weight:800;cursor:pointer;transition:.18s}.export-btn:hover{transform:translateY(-1px);box-shadow:0 4px 10px rgba(24,39,75,.08)}.export-png{color:#3157d5}.export-word{color:#2563eb}.export-excel{color:#168a6a}
.edit-entry-btn{display:none;display:inline-flex;align-items:center;justify-content:center;margin-top:7px;border:1px solid #cbd7ea;background:#fff;color:#3157d5;border-radius:7px;padding:3px 7px;font-size:8px;font-weight:900;cursor:pointer}.edit-entry-btn:hover{background:#eef3ff}
.timetable-edit-modal{display:none;position:fixed;inset:0;background:rgba(15,23,42,.55);z-index:9999;align-items:center;justify-content:center;padding:18px}.timetable-edit-modal.show{display:flex}.edit-modal-card{width:min(560px,100%);background:#fff;border-radius:18px;box-shadow:0 25px 70px rgba(15,23,42,.25);overflow:hidden}.edit-modal-head{padding:18px 20px;background:linear-gradient(135deg,#3157d5,#6b45e5);color:#fff;display:flex;justify-content:space-between;align-items:center}.edit-modal-head strong{font-size:17px}.edit-close{border:0;background:rgba(255,255,255,.14);color:#fff;width:32px;height:32px;border-radius:8px;font-size:18px;cursor:pointer}.edit-modal-body{padding:20px}.edit-modal-body label{font-size:12px;font-weight:800;color:#33435d;margin-bottom:6px}.edit-meta{display:flex;gap:7px;flex-wrap:wrap;margin-bottom:16px}.edit-meta span{font-size:10px;font-weight:800;color:#607089;background:#f2f5fa;border:1px solid #e1e7f0;border-radius:999px;padding:5px 8px}.edit-modal-footer{padding:14px 20px;border-top:1px solid #e7ebf2;display:flex;justify-content:flex-end;gap:8px}.edit-cancel,.edit-save{border:0;border-radius:9px;padding:9px 15px;font-size:12px;font-weight:800;cursor:pointer}.edit-cancel{background:#eef2f7;color:#506078}.edit-save{background:#3157d5;color:#fff}.edit-save:disabled{opacity:.6;cursor:not-allowed}
@media(max-width:700px){.timetable-action-bar{margin-left:14px;margin-right:14px;align-items:stretch;flex-direction:column}.timetable-export-buttons{width:100%}.export-btn{flex:1}}
.edit-entry-btn{display:inline-flex!important;align-items:center;margin-top:6px;border:1px solid #cbd7ef;background:#fff;color:#3157d5;border-radius:7px;padding:3px 7px;font-size:9px;font-weight:800;cursor:pointer}.timetable-free-click{cursor:pointer!important}.timetable-free-click small{display:block;margin-top:6px;color:#3157d5;font-size:9px;font-weight:800}.timetable-free-click:hover{background:#eef3ff!important;color:#3157d5!important}
.timetable-context-menu{position:fixed;display:none;z-index:10050;min-width:210px;padding:6px;background:#fff;border:1px solid #dce4ef;border-radius:12px;box-shadow:0 16px 45px rgba(15,23,42,.18)}.timetable-context-menu.show{display:block}.context-menu-item{display:flex;align-items:center;gap:10px;width:100%;border:0;background:transparent;border-radius:8px;padding:10px 12px;text-align:left;font-size:12px;font-weight:800;color:#26364f;cursor:pointer}.context-menu-item:hover{background:#eef3ff;color:#3157d5}.context-menu-hint{padding:5px 12px 7px;font-size:9px;color:#8490a3;font-weight:700;border-bottom:1px solid #edf0f5;margin-bottom:4px}
@media print{.timetable-action-bar,.edit-entry-btn,.timetable-context-menu{display:none!important}}
</style>

<div class="view-timetable-page">

<div class="view-timetable-card">

    <div class="view-timetable-title">
         Timetable Management
        <div class="view-timetable-subtitle">
            View, manage and print academic schedules in a clean weekly format.
        </div>
    </div>

    <!-- FILTER -->
    <form method="GET"
          action="/dashboard.php"
          class="view-timetable-filter"
          id="viewTimetableForm">

        <input type="hidden" name="page" value="view_timetable">

        <label>Department(s)</label>

        <div class="dept-buttons">
            <?php foreach ($departments as $department): ?>
                <label class="dept-button <?= in_array((int)$department['department_id'], $departmentIds, true) ? 'selected' : '' ?>">
                    <input
                        type="checkbox"
                        name="department_ids[]"
                        value="<?= (int)$department['department_id'] ?>"
                        <?= in_array((int)$department['department_id'], $departmentIds, true) ? 'checked' : '' ?>
                        style="margin-right:6px;"
                    >
                    <?= e($department['department_name']) ?>
                </label>
            <?php endforeach; ?>
        </div>

        <!-- =====================================================
             VIEW PERIOD
             ===================================================== -->
        <div class="view-period-box">
            <label>View Period</label>

            <div class="view-period-options">
                <label class="period-option" id="weekPeriodOption">
                    <input
                        type="radio"
                        name="generation_period"
                        value="week"
                        <?= $generationPeriod === 'week' ? 'checked' : '' ?>
                    >
                    <span> <strong>Whole Week</strong></span>
                    <small>Monday to Saturday</small>
                </label>

                <label class="period-option" id="dayPeriodOption">
                    <input
                        type="radio"
                        name="generation_period"
                        value="day"
                        <?= $generationPeriod === 'day' ? 'checked' : '' ?>
                    >
                    <span> <strong>One Day</strong></span>
                    <small>View only one selected day</small>
                </label>
            </div>

            <div id="viewDaySelector" class="view-day-selector" style="<?= $generationPeriod === 'day' ? '' : 'display:none;' ?>">
                <label for="selected_day">Select Day</label>
                <select class="form-select" name="selected_day" id="selected_day">
                    <?php foreach ($configuredDays as $workingDay): ?>
                        <option
                            value="<?= e($workingDay) ?>"
                            <?= $selectedDay === $workingDay ? 'selected' : '' ?>
                        >
                            <?= e($workingDay) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div class="row g-3 align-items-end">

            <div class="col-lg-5 col-md-6">
                <label for="semester">Semester</label>

                <select
                    class="form-select"
                    name="semester_id"
                    id="semester_id"
                >
                    <option value="">Select Semester</option>

                    <option value="all"
                        <?= $isAllSemesters ? 'selected' : '' ?>>
                         ALL SEMESTERS (1–6)
                    </option>

                    <?php foreach ($semesters as $semester): ?>
                        <?php
                            $semNumber = (int)($semester['semester_number'] ?? 0);
                            $semId     = (int)($semester['semester_id'] ?? 0);

                            if ($semId <= 0) {
                                continue;
                            }

                            /*
                             * If semester_number exists, show it.
                             * Otherwise use the ID as a safe fallback.
                             */
                            $semLabel = $semNumber > 0
                                ? 'Semester ' . $semNumber
                                : 'Semester ID ' . $semId;

                            if (!empty($semester['academic_year'])) {
                                $semLabel .= ' — ' . $semester['academic_year'];
                            }
                        ?>
                        <option
                            value="<?= $semId ?>"
                            <?= (!$isAllSemesters && $semesterId === $semId) ? 'selected' : '' ?>
                        >
                            <?= e($semLabel) ?>
                        </option>
                    <?php endforeach; ?>

                </select>

                <?php if (empty($semesters)): ?>
                    <small style="display:block;margin-top:6px;color:#dc3545;font-weight:700;">
                        No semester records were found for this department.
                        Check the generated timetable's semester_id and the divisions/semesters tables.
                    </small>
                <?php endif; ?>
            </div>

            <div class="col-lg-3 col-md-3">
                <label for="division_id">Division</label>

                <select class="form-select"
                        name="division_id"
                        id="division_id">

                    <option value="0">All Divisions</option>

                    <?php foreach ($divisions as $division): ?>
                        <option
                            value="<?= (int)$division['division_id'] ?>"
                            <?= $divisionId === (int)$division['division_id'] ? 'selected' : '' ?>
                        >
                            <?= e($division['division_name']) ?>
                        </option>
                    <?php endforeach; ?>

                </select>
            </div>

            <div class="col-lg-2 col-md-3">
                <button class="view-button" type="submit">
                     View Timetable
                </button>
            </div>

            <div class="col-lg-2 col-md-3">
                <button class="print-button"
                        type="button"
                        onclick="window.print()">
                     Print
                </button>
            </div>

        </div>
    </form>

    <?php if (is_array($gaGenerationNotice) && !empty($gaGenerationNotice['unmapped_faculty_subjects'])): ?>
        <div class="ga-generation-warning" role="alert" style="margin:0 28px 18px;padding:16px 18px;border:1px solid #f0d28a;border-radius:14px;background:#fff8e8;color:#744b00;">
            <strong>⚠️ Timetable generated with subject warnings</strong>
            <p style="margin:7px 0 8px;">
                <?= (int)count($gaGenerationNotice['unmapped_faculty_subjects']) ?> subject(s) were skipped because no eligible faculty was mapped.
                Other eligible subjects were generated and saved. No random faculty was assigned.
            </p>
            <ul style="margin:0;padding-left:22px;">
                <?php foreach ($gaGenerationNotice['unmapped_faculty_subjects'] as $missingFacultySubject): ?>
                    <li><?= e($missingFacultySubject['subject_name'] ?? 'Unknown subject') ?> (<?= e($missingFacultySubject['division_name'] ?? 'Unknown division') ?>)</li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if (empty($departmentIds)): ?>

        <div class="timetable-summary">
             Select at least one department. After selecting a department,
            the Semester 1–6 options will be loaded automatically.
        </div>

    <?php elseif (!$isAllSemesters && $semesterId <= 0): ?>

        <div class="timetable-summary">
             Please select a semester or choose
            <strong>ALL SEMESTERS (1–6)</strong>.
        </div>

    <?php elseif (!empty($visibleDivisionNames)): ?>

        <?php if (!empty($_GET['rearranged']) && $_GET['rearranged'] === '1'): ?>
            <div class="alert alert-success mx-3 mb-3">
                Timetable rearrangement saved. In week view, classes may have moved across working days to reduce blank periods.
            </div>
        <?php endif; ?>

        <div class="timetable-action-bar">
            <div>
                <strong>Manage timetable</strong>
                <span>Click <b>Edit</b> on any class to make a manual change.</span>
            </div>
            <div class="timetable-export-buttons">
                <button type="button" class="export-btn" style="background:#eaf2ff;color:#174ea6;border:1px solid #c7dcff;" id="autoRearrangeBtn" onclick="autoRearrangeTimetable()">✨ Auto Rearrange</button>
                <?php if (!empty($_GET['backup_id']) && ctype_digit((string)$_GET['backup_id'])): ?>
                    <button type="button" class="export-btn" style="background:#fff4e5;color:#9a4d00;border:1px solid #ffd59b;" onclick="undoAutoRearrange(<?= (int)$_GET['backup_id'] ?>)">↶ Undo Rearrange</button>
                <?php endif; ?>
                <button type="button" class="export-btn export-png" onclick="exportTimetablePNG()"> PNG</button>
                <button type="button" class="export-btn export-word" onclick="exportTimetableWord()"> Word</button>
                <button type="button" class="export-btn export-excel" onclick="exportTimetableExcel()"> Excel</button>
            </div>
        </div>
        <div id="autoRearrangeStatus" class="mx-3 mb-3" style="display:none;"></div>

        <div class="timetable-summary">
            <strong><?= e($selectedDepartmentLabel) ?></strong>
            &nbsp; • &nbsp;
            <strong><?= e($selectedSemesterLabel) ?></strong>
            <?php if ($generationPeriod === 'day' && $selectedDay !== ''): ?>
                &nbsp; • &nbsp;
                <strong>One Day: <?= e($selectedDay) ?></strong>
            <?php endif; ?>
            &nbsp; • &nbsp;
            <strong><?= count($visibleDivisionNames) ?> Division Columns</strong>
            &nbsp; • &nbsp;
            <strong><?= $totalEntries ?> Entries</strong>
        </div>

        <!-- =====================================================
             WEEK VIEW — CLASSNAME TIMETABLE STYLE
             ===================================================== -->
        <div class="semester-block">

            <?php if ($isAllSemesters): ?>
                <div class="semester-heading">
                     ALL SEMESTERS — 1, 2, 3, 4, 5, 6
                </div>
            <?php else: ?>
                <div class="semester-heading">
                     <?= e($selectedSemesterLabel) ?>
                </div>
            <?php endif; ?>

            <?php if ($generationPeriod === 'week'): ?>

                <?php foreach ($visibleDivisionNames as $normalized => $divisionInfo): ?>

                    <div class="division-week-card">

                        <div class="division-week-title">
                            <div>
                                <span class="division-week-icon"></span>
                                <strong><?= e($divisionInfo['name']) ?></strong>
                            </div>
                            <span class="division-week-meta">Monday – Saturday</span>
                        </div>

                        <div class="timetable-wrapper week-wrapper">
                            <table class="week-timetable-table">

                                <thead>
                                    <tr>
                                        <th class="week-time-column">DAYS / TIMINGS</th>

                                        <?php foreach ($days as $day): ?>
                                            <th><?= e($day) ?></th>
                                        <?php endforeach; ?>

                                    </tr>
                                </thead>

                                <tbody>

                                    <?php foreach ($slotTimes as $slotNumber => $slotInfo): ?>

                                        <?php
                                        $slotStartMin = timeToMinutes($slotInfo['start']);

                                        $showBreak =
                                            $slotStartMin >= $lunchEndMin &&
                                            (
                                                $slotNumber === 1 ||
                                                (
                                                    !empty($slotTimes[$slotNumber - 1]) &&
                                                    timeToMinutes($slotTimes[$slotNumber - 1]['end']) <= $lunchStartMin
                                                )
                                            );
                                        ?>

                                        <?php if ($showBreak): ?>

                                            <tr class="week-break-row">
                                                <td class="week-break-time">
                                                    <?= e(displayTime($lunchStart)) ?>
                                                    -
                                                    <?= e(displayTime($lunchEnd)) ?>
                                                </td>
                                                <td colspan="<?= count($days) ?>" class="week-break-merged">
                                                    BREAK
                                                </td>
                                            </tr>

                                        <?php endif; ?>

                                        <tr>

                                            <td class="week-time-cell">
                                                <?= e(displayTime($slotInfo['start'])) ?>
                                                <span>to</span>
                                                <?= e(displayTime($slotInfo['end'])) ?>
                                            </td>

                                            <?php foreach ($days as $day): ?>

                                                <td class="week-class-cell">

                                                    <?php
                                                    $entries = $timetable[$day][$slotNumber][$normalized] ?? [];
                                                    ?>

                                                    <?php if (!empty($entries)): ?>

                                                        <?php foreach ($entries as $entry): ?>

                                                            <?php
                                                            $type = strtolower(trim((string)($entry['type'] ?? '')));
                                                            $isPractical =
                                                                strpos($type, 'practical') !== false ||
                                                                strpos($type, 'lab') !== false;

                                                            $subjectCode = trim((string)($entry['subject_code'] ?? ''));
                                                            $subjectName = trim((string)($entry['subject_name'] ?? ''));
                                                            $facultyName = trim((string)($entry['faculty_name'] ?? ''));

                                                            $roomNo = trim((string)($entry['room_no'] ?? ''));
                                                            $roomName = trim((string)($entry['room_name'] ?? ''));
                                                            $labNo = trim((string)($entry['lab_no'] ?? ''));
                                                            $labName = trim((string)($entry['lab_name'] ?? ''));

                                                            if ($isPractical) {
                                                                $resource = $labNo !== ''
                                                                    ? 'Lab ' . $labNo
                                                                    : ($labName !== '' ? $labName : 'Laboratory');
                                                            } else {
                                                                $resource = $roomNo !== ''
                                                                    ? 'Room ' . $roomNo
                                                                    : ($roomName !== '' ? $roomName : 'Classroom');
                                                            }
                                                            ?>

                                                            <div class="week-class-card <?= $isPractical ? 'practical' : '' ?>" oncontextmenu='openTimetableContextMenu(event, <?= json_encode($entry, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT) ?>); return false;'>

                                                                <div class="week-subject-code">
                                                                    <?= e($subjectCode ?: 'SUBJECT') ?>
                                                                </div>

                                                                <div class="week-subject-name">
                                                                    <?= e($subjectName ?: 'Subject') ?>
                                                                </div>

                                                                <?php if ($facultyName !== ''): ?>
                                                                    <div class="week-detail">
                                                                         <?= e($facultyName) ?>
                                                                    </div>
                                                                <?php endif; ?>

                                                                <div class="week-detail">
                                                                     <?= e($resource) ?>
                                                                </div>

                                                                <span class="week-type-badge">
                                                                    <?= $isPractical ? 'PRACTICAL' : 'LECTURE' ?>
                                                                </span>
                                                                <button type="button" class="edit-entry-btn"
                                                                    onclick='openTimetableEditor(<?= json_encode($entry, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT) ?>)'>
                                                                     Edit
                                                                </button>

                                                            </div>

                                                        <?php endforeach; ?>

                                                    <?php else: ?>

                                                        <div class="week-free-cell timetable-free-click" onclick='openFreeTimetableEditor(<?= json_encode(["department_id"=>(int)($divisionInfo["department_ids"][0] ?? 0), "semester_id"=>(int)($semesterId ?: 0), "division_id"=>(int)($divisionInfo["division_ids"][0] ?? 0), "division_name"=>$divisionInfo["name"], "day"=>$day, "lecture_slot"=>(int)$slotNumber], JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT) ?>)'>
                                                            <span>FREE</span><small>＋ Add lecture</small>
                                                        </div>

                                                    <?php endif; ?>

                                                </td>

                                            <?php endforeach; ?>

                                        </tr>

                                    <?php endforeach; ?>

                                </tbody>

                            </table>
                        </div>

                    </div>

                <?php endforeach; ?>

            <?php else: ?>

                <?php foreach ($days as $day): ?>

                    <div class="day-title"><?= e($day) ?></div>

                    <div class="timetable-wrapper">
                        <table class="timetable-table">

                            <thead>
                                <tr>
                                    <th class="time-column">TIME</th>

                                    <?php foreach ($visibleDivisionNames as $divisionInfo): ?>
                                        <th><?= e($divisionInfo['name']) ?></th>
                                    <?php endforeach; ?>

                                </tr>
                            </thead>

                            <tbody>

                            <?php foreach ($slotTimes as $slotNumber => $slotInfo): ?>

                                <?php
                                $slotStartMin = timeToMinutes($slotInfo['start']);

                                $showBreak =
                                    $slotStartMin >= $lunchEndMin &&
                                    (
                                        $slotNumber === 1 ||
                                        (
                                            !empty($slotTimes[$slotNumber - 1]) &&
                                            timeToMinutes($slotTimes[$slotNumber - 1]['end']) <= $lunchStartMin
                                        )
                                    );
                                ?>

                                <?php if ($showBreak): ?>
                                    <tr class="break-row">
                                        <td>
                                            <?= e(displayTime($lunchStart)) ?> -
                                            <?= e(displayTime($lunchEnd)) ?>
                                        </td>
                                        <?php foreach ($visibleDivisionNames as $divisionInfo): ?>
                                            <td>BREAK</td>
                                        <?php endforeach; ?>
                                    </tr>
                                <?php endif; ?>

                                <tr>
                                    <td class="time-cell">
                                        <?= e(displayTime($slotInfo['start'])) ?> -
                                        <?= e(displayTime($slotInfo['end'])) ?>
                                    </td>

                                    <?php foreach ($visibleDivisionNames as $normalized => $divisionInfo): ?>

                                        <td>
                                            <?php $entries = $timetable[$day][$slotNumber][$normalized] ?? []; ?>

                                            <?php if (!empty($entries)): ?>

                                                <?php foreach ($entries as $entry): ?>

                                                    <?php
                                                    $type = strtolower(trim((string)($entry['type'] ?? '')));
                                                    $isPractical =
                                                        strpos($type, 'practical') !== false ||
                                                        strpos($type, 'lab') !== false;

                                                    $subjectCode = trim((string)($entry['subject_code'] ?? ''));
                                                    $subjectName = trim((string)($entry['subject_name'] ?? ''));
                                                    $facultyName = trim((string)($entry['faculty_name'] ?? ''));

                                                    $roomNo = trim((string)($entry['room_no'] ?? ''));
                                                    $roomName = trim((string)($entry['room_name'] ?? ''));
                                                    $labNo = trim((string)($entry['lab_no'] ?? ''));
                                                    $labName = trim((string)($entry['lab_name'] ?? ''));

                                                    $resource = $isPractical
                                                        ? ($labNo !== '' ? 'Lab ' . $labNo : ($labName !== '' ? $labName : 'Laboratory'))
                                                        : ($roomNo !== '' ? 'Room ' . $roomNo : ($roomName !== '' ? $roomName : 'Classroom'));
                                                    ?>

                                                    <div class="lecture-card <?= $isPractical ? 'practical' : '' ?>" oncontextmenu='openTimetableContextMenu(event, <?= json_encode($entry, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT) ?>); return false;'>
                                                        <div class="lecture-code"><?= e($subjectCode ?: 'SUBJECT') ?></div>
                                                        <div class="lecture-name"><?= e($subjectName ?: 'Subject') ?></div>

                                                        <?php if ($facultyName !== ''): ?>
                                                            <div class="lecture-faculty"> <?= e($facultyName) ?></div>
                                                        <?php endif; ?>

                                                        <div class="lecture-resource"> <?= e($resource) ?></div>

                                                        <span class="type-badge">
                                                            <?= $isPractical ? 'PRACTICAL' : 'LECTURE' ?>
                                                        </span>
                                                        <button type="button" class="edit-entry-btn"
                                                            onclick='openTimetableEditor(<?= json_encode($entry, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT) ?>)'>
                                                             Edit
                                                        </button>
                                                    </div>

                                                <?php endforeach; ?>

                                            <?php else: ?>
                                                <div class="empty-cell timetable-free-click" onclick='openFreeTimetableEditor(<?= json_encode(["department_id"=>(int)($divisionInfo["division_ids"][0] ?? 0), "semester_id"=>(int)($divisionInfo["semester_numbers"][0] ?? 0), "division_id"=>(int)($divisionInfo["division_ids"][0] ?? 0), "division_name"=>$divisionInfo["name"], "day"=>$day, "lecture_slot"=>(int)$slotNumber], JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT) ?>)'>＋ Add lecture</div>
                                            <?php endif; ?>

                                        </td>

                                    <?php endforeach; ?>

                                </tr>

                            <?php endforeach; ?>

                            </tbody>
                        </table>
                    </div>

                <?php endforeach; ?>

            <?php endif; ?>

        </div>

    <?php else: ?>

        <div class="no-timetable-box">
            <div style="font-size:38px;"></div>

            <h4>No timetable found</h4>

            <p>
                No timetable entries were found for the selected
                department(s) and semester selection.
            </p>

            <p>
                Generate the timetable first from
                <strong>Timetable → AI Generator</strong>.
            </p>
        </div>

    <?php endif; ?>


</div>

</div>


<div class="timetable-context-menu" id="timetableContextMenu" role="menu" aria-hidden="true">
  <div class="context-menu-hint">TIMETABLE ACTIONS</div>
  <button type="button" class="context-menu-item" onclick="contextEditTimetable()"> Edit timetable entry</button>
</div>

<div class="timetable-edit-modal" id="timetableEditModal" aria-hidden="true">
  <div class="edit-modal-card">
    <div class="edit-modal-head"><strong id="editModalTitle"> Edit Timetable Entry</strong><button class="edit-close" type="button" onclick="closeTimetableEditor()">×</button></div>
    <div class="edit-modal-body">
      <div class="edit-meta"><span id="editDay"></span><span id="editSlot"></span><span id="editDivision"></span></div>
      <input type="hidden" id="editTimetableId"><input type="hidden" id="editDepartmentId"><input type="hidden" id="editSemesterId"><input type="hidden" id="editDivisionId"><input type="hidden" id="editEntryDay"><input type="hidden" id="editEntrySlot">
      <div class="mb-3"><label for="editType">Class Type</label><select class="form-select" id="editType"><option value="Theory">Lecture / Theory</option><option value="Practical">Practical / Laboratory</option></select></div>
      <div class="mb-3"><label for="editSubject">Subject</label><select class="form-select" id="editSubject"></select></div>
      <div class="mb-3"><label for="editFaculty">Faculty</label><select class="form-select" id="editFaculty"></select></div>
      <div class="mb-3" id="editRoomWrap"><label for="editClassroom">Classroom</label><select class="form-select" id="editClassroom"></select></div>
      <div class="mb-3" id="editLabWrap" style="display:none"><label for="editLab">Laboratory</label><select class="form-select" id="editLab"></select></div>
      <div id="editMessage" style="display:none;padding:9px 11px;border-radius:9px;font-size:11px;font-weight:700"></div>
    </div>
    <div class="edit-modal-footer"><button type="button" class="edit-cancel" onclick="closeTimetableEditor()">Cancel</button><button type="button" class="edit-save" id="editSaveBtn" onclick="saveTimetableEdit()">Save Changes</button></div>
  </div>
</div>

<script>
const autoRearrangeContext = {
    department_ids: <?= json_encode(array_values(array_map('intval', $departmentIds))) ?>,
    semester_id: <?= json_encode($isAllSemesters ? 'all' : (string)$semesterId) ?>,
    division_id: <?= (int)$divisionId ?>,
    generation_period: <?= json_encode($generationPeriod) ?>,
    selected_day: <?= json_encode($selectedDay) ?>,
    csrf_token: <?= json_encode($_SESSION['timetable_rearrange_csrf']) ?>
};

async function autoRearrangeRequest(action, backupId = 0) {
    const fd = new FormData();
    fd.append('action', action);
    fd.append('csrf_token', autoRearrangeContext.csrf_token);
    fd.append('semester_id', autoRearrangeContext.semester_id);
    fd.append('division_id', String(autoRearrangeContext.division_id));
    fd.append('generation_period', autoRearrangeContext.generation_period);
    fd.append('selected_day', autoRearrangeContext.selected_day);
    autoRearrangeContext.department_ids.forEach(id => fd.append('department_ids[]', String(id)));
    if (backupId > 0) fd.append('backup_id', String(backupId));

    const response = await fetch('/admin/timetable/auto_rearrange_timetable.php', {
        method: 'POST',
        body: fd,
        headers: {'X-Requested-With': 'XMLHttpRequest'}
    });
    const raw = await response.text();
    let data;
    try { data = JSON.parse(raw); }
    catch (_) { throw new Error('Server returned an invalid response: ' + raw.slice(0, 180)); }
    if (!response.ok || !data.success) throw new Error(data.message || 'Auto rearrange failed.');
    return data;
}

function showAutoRearrangeStatus(message, success = true) {
    const el = document.getElementById('autoRearrangeStatus');
    if (!el) return;
    el.style.display = 'block';
    el.className = 'mx-3 mb-3 alert ' + (success ? 'alert-info' : 'alert-danger');
    el.textContent = message;
}

async function autoRearrangeTimetable() {
    const btn = document.getElementById('autoRearrangeBtn');
    if (!btn) return;
    const original = btn.textContent;
    btn.disabled = true;
    btn.textContent = 'Checking timetable...';
    try {
        const preview = await autoRearrangeRequest('preview');
        if (!preview.moves) {
            showAutoRearrangeStatus(preview.message || 'No safe rearrangement is needed. The timetable is already as compact as possible under the current constraints.');
            return;
        }
        const details = `Auto Rearrange preview:\n\n${preview.moves} timetable row(s) will move.\n${preview.gaps_before} blank slot(s) before → ${preview.gaps_after} after.\n\nIn week view, classes may move between Monday-Saturday to reduce gaps. Practical blocks remain consecutive. Faculty, division, classroom and lab conflicts are checked. Day view stays within the selected day.\n\nContinue and save this rearrangement?`;
        if (!window.confirm(details)) return;

        btn.textContent = 'Saving rearrangement...';
        const applied = await autoRearrangeRequest('apply');
        const url = new URL(window.location.href);
        url.searchParams.set('rearranged', '1');
        url.searchParams.set('backup_id', String(applied.backup_id));
        window.location.href = url.toString();
    } catch (error) {
        showAutoRearrangeStatus(error.message || 'Could not rearrange the timetable.', false);
    } finally {
        btn.disabled = false;
        btn.textContent = original;
    }
}

async function undoAutoRearrange(backupId) {
    if (!window.confirm('Restore the timetable to the exact state before the last Auto Rearrange?')) return;
    try {
        const result = await autoRearrangeRequest('undo', backupId);
        alert(result.message || 'Previous timetable restored.');
        const url = new URL(window.location.href);
        url.searchParams.delete('backup_id');
        url.searchParams.delete('rearranged');
        window.location.href = url.toString();
    } catch (error) {
        alert(error.message || 'Could not restore the previous timetable.');
    }
}

const timetableEditOptions = {
 subjects: <?= json_encode($editSubjects, JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT) ?>,
 faculty: <?= json_encode($editFaculty, JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT) ?>,
 subjectFacultyMap: <?= json_encode($editSubjectFacultyMap, JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT) ?>,
 classrooms: <?= json_encode($editClassrooms, JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT) ?>,
 labs: <?= json_encode($editLabs, JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT) ?>
};
function fillEditSelect(id, items, value, labelFn){
 const el=document.getElementById(id); el.innerHTML='<option value="">Select</option>';
 items.forEach(x=>{const o=document.createElement('option');o.value=x[Object.keys(x)[0]];o.textContent=labelFn(x);if(String(o.value)===String(value))o.selected=true;el.appendChild(o);});
}
let timetableContextEntry=null;
function openTimetableContextMenu(ev,entry){ev.preventDefault();timetableContextEntry=entry;const menu=document.getElementById('timetableContextMenu');if(!menu)return;menu.classList.add('show');menu.setAttribute('aria-hidden','false');const pad=8,w=210,h=70;let x=ev.clientX,y=ev.clientY;if(x+w>window.innerWidth-pad)x=window.innerWidth-w-pad;if(y+h>window.innerHeight-pad)y=window.innerHeight-h-pad;menu.style.left=Math.max(pad,x)+'px';menu.style.top=Math.max(pad,y)+'px';}
function closeTimetableContextMenu(){const menu=document.getElementById('timetableContextMenu');if(menu){menu.classList.remove('show');menu.setAttribute('aria-hidden','true');}timetableContextEntry=null;}
function contextEditTimetable(){if(timetableContextEntry)openTimetableEditor(timetableContextEntry);closeTimetableContextMenu();}
document.addEventListener('click',function(e){if(!e.target.closest('.timetable-context-menu'))closeTimetableContextMenu();});
document.addEventListener('scroll',function(){closeTimetableContextMenu();},true);
document.addEventListener('keydown',function(e){if(e.key==='Escape'){closeTimetableContextMenu();closeTimetableEditor();}});
function subjectItemsForDivision(divisionId){return timetableEditOptions.subjects.filter(x=>!x.division_id||String(x.division_id)===String(divisionId));}
function facultyItemsForDivision(divisionId){return timetableEditOptions.faculty.filter(x=>!x.division_id||String(x.division_id)===String(divisionId));}
function mappedFacultyForSubject(subjectId,divisionId){
 const mapped=(timetableEditOptions.subjectFacultyMap[String(subjectId)]||timetableEditOptions.subjectFacultyMap[subjectId]||[]);
 const allowed=facultyItemsForDivision(divisionId);
 return mapped.filter(m=>allowed.some(f=>String(f.faculty_id)===String(m.faculty_id)));
}
function autoSelectFacultyForSubject(subjectId,divisionId,keepCurrent=true){
 const facultyEl=document.getElementById('editFaculty');
 const current=facultyEl.value;
 const mapped=mappedFacultyForSubject(subjectId,divisionId);
 if(!mapped.length)return;
 const preferred=keepCurrent && mapped.some(m=>String(m.faculty_id)===String(current)) ? current : String(mapped[0].faculty_id);
 facultyEl.value=preferred;
}
function refreshFacultyForSubject(subjectId,divisionId,currentFacultyId=''){
 const mapped=mappedFacultyForSubject(subjectId,divisionId);
 if(mapped.length){
   fillEditSelect('editFaculty',mapped,currentFacultyId||mapped[0].faculty_id,x=>x.name);
 }else{
   fillEditSelect('editFaculty',facultyItemsForDivision(divisionId),currentFacultyId,x=>x.name);
 }
}
function openTimetableEditor(entry,isNew=false){
 document.getElementById('editTimetableId').value=entry.timetable_id||'';
 document.getElementById('editDepartmentId').value=entry.department_id||'';
 document.getElementById('editSemesterId').value=entry.semester_id||'';
 document.getElementById('editDivisionId').value=entry.division_id||'';
 document.getElementById('editEntryDay').value=entry.day||'';
 document.getElementById('editEntrySlot').value=entry.lecture_slot||'';
 document.getElementById('editDay').textContent=' '+(entry.day||'');document.getElementById('editSlot').textContent=' Slot '+(entry.lecture_slot||'');document.getElementById('editDivision').textContent=' '+(entry.division_name||'Division');
 const divisionId=entry.division_id||'';
 fillEditSelect('editSubject',subjectItemsForDivision(divisionId),entry.subject_id,x=>(x.subject_code?x.subject_code+' — ':'')+x.subject_name);
 refreshFacultyForSubject(entry.subject_id||'',divisionId,entry.faculty_id||'');
 if(!entry.faculty_id && entry.subject_id) autoSelectFacultyForSubject(entry.subject_id,divisionId,false);
 fillEditSelect('editClassroom',timetableEditOptions.classrooms,entry.classroom_id,x=>'Room '+x.room_no+(x.room_name?' — '+x.room_name:''));
 fillEditSelect('editLab',timetableEditOptions.labs,entry.lab_id,x=>'Lab '+x.lab_no+(x.lab_name?' — '+x.lab_name:''));
 const type=(String(entry.type||'Theory').toLowerCase().includes('practical'))?'Practical':'Theory';document.getElementById('editType').value=type;toggleEditResource();
 document.getElementById('editModalTitle').textContent=isNew?'＋ Add Lecture':' Edit Timetable Entry';document.getElementById('editSaveBtn').textContent=isNew?'Add Lecture':'Save Changes';showEditMessage('',false);
 const modal=document.getElementById('timetableEditModal');modal.dataset.newEntry=isNew?'1':'0';modal.classList.add('show');modal.setAttribute('aria-hidden','false');
}
function openFreeTimetableEditor(entry){openTimetableEditor(entry,true);}
function toggleEditResource(){const practical=document.getElementById('editType').value==='Practical';document.getElementById('editRoomWrap').style.display=practical?'none':'';document.getElementById('editLabWrap').style.display=practical?'':'none';}
document.getElementById('editType')?.addEventListener('change',toggleEditResource);
document.getElementById('editSubject')?.addEventListener('change',function(){
 const divisionId=document.getElementById('editDivisionId').value;
 refreshFacultyForSubject(this.value,divisionId,'');
});
function closeTimetableEditor(){const m=document.getElementById('timetableEditModal');m.classList.remove('show');m.setAttribute('aria-hidden','true');}
function showEditMessage(msg,ok){const e=document.getElementById('editMessage');if(!msg){e.style.display='none';return}e.style.display='block';e.textContent=msg;e.style.background=ok?'#eaf8f2':'#fff1f2';e.style.color=ok?'#137a5c':'#b42318';}
async function saveTimetableEdit(){
 const btn=document.getElementById('editSaveBtn');btn.disabled=true;showEditMessage('Saving...',true);
 const isNew=document.getElementById('timetableEditModal').dataset.newEntry==='1';const fd=new FormData();fd.append('action',isNew?'add':'update');
 ['timetableId','departmentId','semesterId','divisionId','entryDay','entrySlot'].forEach(k=>{});
 fd.append('timetable_id',document.getElementById('editTimetableId').value);fd.append('department_id',document.getElementById('editDepartmentId').value);fd.append('semester_id',document.getElementById('editSemesterId').value);fd.append('division_id',document.getElementById('editDivisionId').value);fd.append('day',document.getElementById('editEntryDay').value);fd.append('lecture_slot',document.getElementById('editEntrySlot').value);fd.append('subject_id',document.getElementById('editSubject').value);fd.append('faculty_id',document.getElementById('editFaculty').value);const selectedType=document.getElementById('editType').value;fd.append('type',selectedType);const resourceType=selectedType==='Practical'?'laboratory':'classroom';const resourceId=selectedType==='Practical'?document.getElementById('editLab').value:document.getElementById('editClassroom').value;fd.append('resource_type',resourceType);fd.append('resource_id',resourceId);fd.append('classroom_id',document.getElementById('editClassroom').value);fd.append('lab_id',document.getElementById('editLab').value);
 try{const r=await fetch('/admin/timetable/save_timetable_edit.php',{method:'POST',body:fd,headers:{'X-Requested-With':'XMLHttpRequest'}});const text=await r.text();let j;try{j=JSON.parse(text)}catch(_){throw new Error('Server returned an invalid response. '+text.slice(0,180));}if(!j.success){showEditMessage(j.message||'Unable to save.',false);btn.disabled=false;return}showEditMessage(j.message||'Saved.',true);setTimeout(()=>window.location.reload(),450);}catch(e){showEditMessage(e.message||'Could not save the change. Please try again.',false);btn.disabled=false;}
}
function getTimetableExportRoot(){
    return document.querySelector('.semester-block');
}

function prepareTimetableClone(root){
    const clone = root.cloneNode(true);

    clone.querySelectorAll(
        '.edit-entry-btn, .timetable-free-click small, .timetable-context-menu'
    ).forEach(el => el.remove());

    // Remove interactive/website-only effects.
    clone.querySelectorAll('*').forEach(el => {
        el.removeAttribute('onclick');
        el.removeAttribute('oncontextmenu');
        el.style.boxShadow = 'none';
        el.style.transform = 'none';
    });

    return clone;
}

function exportTimetablePNG(){
    const root = getTimetableExportRoot();
    if(!root){
        alert('No timetable found.');
        return;
    }

    loadHtml2Canvas()
        .then(() => {
            const clone = prepareTimetableClone(root);

            // Put the clone in a clean, fixed-width export canvas.
            const holder = document.createElement('div');
            holder.style.position = 'fixed';
            holder.style.left = '-100000px';
            holder.style.top = '0';
            holder.style.background = '#fff';
            holder.style.padding = '24px';
            holder.style.width = Math.max(root.scrollWidth || root.offsetWidth, 1200) + 'px';
            holder.style.boxSizing = 'border-box';

            clone.style.margin = '0';
            clone.style.maxWidth = 'none';
            clone.style.width = '100%';
            clone.style.background = '#fff';

            // Larger, print-friendly typography for the exported timetable.
            const exportStyle = document.createElement('style');
            exportStyle.textContent = `
                .semester-heading{
                    font-size:22px !important;
                    line-height:1.2 !important;
                    padding:12px 14px !important;
                    margin-bottom:10px !important;
                }
                .division-week-title{
                    font-size:17px !important;
                    padding:10px 12px !important;
                }
                .week-timetable-table,
                .timetable-table{
                    font-size:14px !important;
                    border-collapse:collapse !important;
                }
                .week-timetable-table th,
                .week-timetable-table td,
                .timetable-table th,
                .timetable-table td{
                    font-size:14px !important;
                    line-height:1.25 !important;
                    padding:10px 8px !important;
                    vertical-align:middle !important;
                }
                .week-timetable-table th,
                .timetable-table th{
                    font-size:15px !important;
                    font-weight:800 !important;
                }
                .week-subject-code,
                .week-subject-name,
                .lecture-code,
                .lecture-name{
                    font-size:14px !important;
                    line-height:1.2 !important;
                }
                .week-detail,
                .lecture-faculty,
                .lecture-resource,
                .week-type-badge,
                .type-badge{
                    font-size:12px !important;
                    line-height:1.2 !important;
                }
            `;
            clone.prepend(exportStyle);

            holder.appendChild(clone);
            document.body.appendChild(holder);

            return html2canvas(holder, {
                backgroundColor: '#ffffff',
                scale: 3,
                useCORS: true,
                allowTaint: false,
                logging: false,
                windowWidth: holder.scrollWidth
            }).then(canvas => {
                holder.remove();

                const a = document.createElement('a');
                a.download = 'timetable.png';
                a.href = canvas.toDataURL('image/png', 1.0);
                a.click();
            });
        })
        .catch(() => alert('PNG export could not be completed.'));
}

function loadHtml2Canvas(){
    if(window.html2canvas) return Promise.resolve();

    return new Promise((res,rej)=>{
        const s=document.createElement('script');
        s.src='https://cdn.jsdelivr.net/npm/html2canvas@1.4.1/dist/html2canvas.min.js';
        s.onload=res;
        s.onerror=rej;
        document.head.appendChild(s);
    });
}

function buildCleanExportTables(){
    const root = getTimetableExportRoot();
    if(!root) return null;

    const tables = root.querySelectorAll(
        '.week-timetable-table, .timetable-table'
    );

    if(!tables.length) return null;

    const wrapper = document.createElement('div');

    tables.forEach((sourceTable, index) => {
        const divisionCard = sourceTable.closest('.division-week-card');
        const divisionTitle =
            divisionCard?.querySelector('.division-week-title strong')?.innerText?.trim()
            || ('Division ' + (index + 1));

        const heading = document.createElement('h3');
        heading.textContent = divisionTitle;
        heading.style.cssText =
            'font-family:Arial,sans-serif;font-size:18pt;font-weight:bold;' +
            'margin:16px 0 8px;padding:7px 10px;' +
            'background:#eaf1ff;color:#172a46;border:1px solid #b8c9e8;';
        wrapper.appendChild(heading);

        const table = document.createElement('table');
        table.style.cssText =
            'width:100%;border-collapse:collapse;table-layout:fixed;' +
            'font-family:Arial,sans-serif;font-size:12pt;margin-bottom:18px;';

        Array.from(sourceTable.rows).forEach(sourceRow => {
            const row = document.createElement('tr');

            Array.from(sourceRow.cells).forEach(sourceCell => {
                const cell = document.createElement(
                    sourceCell.tagName.toLowerCase() === 'th' ? 'th' : 'td'
                );

                // Remove website controls before reading the timetable details.
                const clean = sourceCell.cloneNode(true);
                clean.querySelectorAll(
                    '.edit-entry-btn, .timetable-free-click small'
                ).forEach(el => el.remove());

                // Convert the timetable card into clean export text.
                const cards = clean.querySelectorAll('.week-class-card, .lecture-card');

                if(cards.length){
                    cards.forEach((card, cardIndex) => {
                        if(cardIndex > 0) cell.appendChild(document.createElement('br'));

                        const code = card.querySelector(
                            '.week-subject-code, .lecture-code'
                        )?.innerText?.trim();

                        const name = card.querySelector(
                            '.week-subject-name, .lecture-name'
                        )?.innerText?.trim();

                        const details = Array.from(card.querySelectorAll('.week-detail, .lecture-faculty, .lecture-resource'))
                            .map(x => x.innerText.trim())
                            .filter(Boolean);

                        const badge = card.querySelector('.week-type-badge, .type-badge')
                            ?.innerText?.trim();

                        const titleLine = document.createElement('strong');
                        titleLine.textContent =
                            (code ? code + ' — ' : '') + (name || '');
                        cell.appendChild(titleLine);

                        details.forEach(detail => {
                            const d = document.createElement('div');
                            d.textContent = detail;
                            cell.appendChild(d);
                        });

                        if(badge){
                            const b = document.createElement('div');
                            b.textContent = badge;
                            cell.appendChild(b);
                        }
                    });
                } else {
                    cell.textContent = clean.innerText.trim();
                }

                const isHeader = cell.tagName === 'TH';
                const isTime = sourceCell.classList.contains('week-time-cell')
                    || sourceCell.classList.contains('time-cell');
                const isBreak = sourceRow.classList.contains('week-break-row')
                    || sourceRow.classList.contains('break-row');

                cell.style.cssText =
                    'border:1px solid #333;padding:10px 8px;vertical-align:middle;' +
                    'word-wrap:break-word;white-space:normal;' +
                    'line-height:1.25;text-align:center;font-size:12pt;' +
                    (isHeader
                        ? 'background:#172a46;color:#fff;font-weight:bold;font-size:13pt;'
                        : 'background:#fff;color:#17283c;font-size:12pt;') +
                    (isTime
                        ? 'width:15%;font-weight:bold;background:#f2f5f9;'
                        : '');

                if(isBreak){
                    cell.style.background = '#fff0f0';
                    cell.style.color = '#a8323b';
                    cell.style.fontWeight = 'bold';
                }

                if(sourceCell.colSpan > 1) cell.colSpan = sourceCell.colSpan;
                if(sourceCell.rowSpan > 1) cell.rowSpan = sourceCell.rowSpan;

                row.appendChild(cell);
            });

            table.appendChild(row);
        });

        // Set useful fixed widths for the time + day columns.
        const firstRow = table.rows[0];
        if(firstRow){
            const total = firstRow.cells.length;
            if(total >= 2){
                firstRow.cells[0].style.width = '15%';
                for(let i=1;i<total;i++){
                    firstRow.cells[i].style.width = (85/(total-1)) + '%';
                }
            }
        }

        wrapper.appendChild(table);
    });

    return wrapper;
}

function createExportDocument(title, bodyHtml, pageType){
    const orientation = pageType === 'excel' ? 'landscape' : 'landscape';

    return '<!DOCTYPE html>' +
        '<html><head><meta charset="UTF-8">' +
        '<style>' +
        '@page{size:A4 '+orientation+';margin:10mm;}' +
        'body{font-family:Arial,sans-serif;color:#17283c;margin:0;}' +
        'h1{text-align:center;font-size:20pt;margin:0 0 6px;font-weight:800;}' +
        '.subtitle{text-align:center;font-size:12pt;margin:0 0 16px;color:#526274;}' +
        'table{font-size:12pt!important;}' +
        'th{font-size:13pt!important;font-weight:800!important;}' +
        'td{font-size:12pt!important;line-height:1.25!important;padding:10px 8px!important;}' +
        'table{page-break-inside:auto;}' +
        'tr{page-break-inside:avoid;page-break-after:auto;}' +
        'th,td{mso-number-format:"\\@";}' +
        '</style></head><body>' +
        '<h1>' + title.replace(/</g,'&lt;').replace(/>/g,'&gt;') + '</h1>' +
        '<div class="subtitle">University Timetable</div>' +
        bodyHtml +
        '</body></html>';
}

function downloadExportFile(filename, mime, html){
    const blob = new Blob(['\ufeff', html], {type:mime});
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1500);
}

function exportTimetableExcel(){
    const tables = buildCleanExportTables();
    if(!tables){
        alert('No timetable table found.');
        return;
    }

    const title =
        document.querySelector('.semester-heading')?.innerText?.trim()
        || 'Timetable';

    const html = createExportDocument(title, tables.innerHTML, 'excel');

    // Excel opens this as a real formatted worksheet-style table.
    downloadExportFile(
        'timetable.xls',
        'application/vnd.ms-excel;charset=utf-8',
        html
    );
}

function exportTimetableWord(){
    const tables = buildCleanExportTables();
    if(!tables){
        alert('No timetable table found.');
        return;
    }

    const title =
        document.querySelector('.semester-heading')?.innerText?.trim()
        || 'Timetable';

    const html = createExportDocument(title, tables.innerHTML, 'word');

    downloadExportFile(
        'timetable.doc',
        'application/msword;charset=utf-8',
        html
    );
}
</script>

<script>
(function () {
    const form = document.getElementById('viewTimetableForm');
    if (!form) return;

    const semester = document.getElementById('semester_id');
    const division = document.getElementById('division_id');
    const daySelector = document.getElementById('viewDaySelector');
    const daySelect = document.getElementById('selected_day');
    const periodRadios = form.querySelectorAll('input[name="generation_period"]');
    const departmentCheckboxes = form.querySelectorAll('input[name="department_ids[]"]');

    function updateDaySelector() {
        const checked = form.querySelector('input[name="generation_period"]:checked');
        const isDay = checked && checked.value === 'day';

        if (daySelector) {
            daySelector.style.display = isDay ? '' : 'none';
        }

        if (daySelect) {
            daySelect.disabled = !isDay;
        }
    }

    periodRadios.forEach(function (radio) {
        radio.addEventListener('change', updateDaySelector);
    });

    updateDaySelector();

    // Selecting a different department reloads the page so its
    // available semesters/divisions are rebuilt from MySQL.
    departmentCheckboxes.forEach(function (checkbox) {
        checkbox.addEventListener('change', function () {
            if (semester) semester.value = '';
            if (division) division.value = '0';
            form.submit();
        });
    });
})();
</script>
