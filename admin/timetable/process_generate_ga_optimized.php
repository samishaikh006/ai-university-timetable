<?php
/**
 * AI University Timetable - Genetic Algorithm Processor
 *
 * Supports:
 *  1. One division generation (e.g. FYCS)
 *  2. Selected multiple divisions in the same semester (e.g. FYCS + FYIT)
 *  3. All divisions in the selected department + semester
 *
 * Uses subject_divisions as the authoritative subject/division mapping.
 */

session_start();

// Resolve the application root dynamically (works both at localhost/ and in a subfolder).
$appBaseUrl = rtrim(dirname(dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
if ($appBaseUrl === '.') $appBaseUrl = '';

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/genetic_algorithm.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . $appBaseUrl . '/dashboard.php?page=generate_timetable');
    exit;
}


function stopGeneration(string $message): void
{
    http_response_code(400);
    header('Content-Type: text/html; charset=UTF-8');

    echo '<!DOCTYPE html>
    <html>
    <head>
        <title>Timetable Generation Error</title>
        <style>
            body {
                font-family: Arial, sans-serif;
                padding: 40px;
                background: #f5f5f5;
            }
            .error {
                background: white;
                border-left: 5px solid red;
                padding: 25px;
                border-radius: 8px;
            }
        </style>
    </head>
    <body>
        <div class="error">
            <h2>Timetable Generation Failed</h2>
            <p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>
        </div>
    </body>
    </html>';

    exit;
}


function cleanInt($value): int
{
    return (int)$value;
}

function firstExistingColumn(mysqli $conn, string $table, array $candidates): ?string
{
    $table = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
    $result = mysqli_query($conn, "SHOW COLUMNS FROM `$table`");
    if (!$result) return null;

    $existing = [];
    while ($row = mysqli_fetch_assoc($result)) {
        $existing[] = $row['Field'];
    }

    foreach ($candidates as $candidate) {
        if (in_array($candidate, $existing, true)) return $candidate;
    }
    return null;
}

function tableColumns(mysqli $conn, string $table): array
{
    $table = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
    $result = mysqli_query($conn, "SHOW COLUMNS FROM `$table`");
    if (!$result) return [];

    $columns = [];
    while ($row = mysqli_fetch_assoc($result)) {
        $columns[] = $row['Field'];
    }
    return $columns;
}

function normalizeDays($value): array
{
    $allDays = ['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'];

    if (is_numeric($value)) {
        $count = max(1, min((int)$value, 7));
        return array_slice($allDays, 0, $count);
    }

    if (is_array($value)) {
        $days = array_values(array_filter(array_map('trim', $value)));
        return $days ?: ['Monday','Tuesday','Wednesday','Thursday','Friday'];
    }

    $decoded = json_decode((string)$value, true);
    if (is_array($decoded)) {
        $days = array_values(array_filter(array_map('trim', $decoded)));
        return $days ?: ['Monday','Tuesday','Wednesday','Thursday','Friday'];
    }

    $days = array_values(array_filter(array_map('trim', preg_split('/[,|]+/', (string)$value))));
    return $days ?: ['Monday','Tuesday','Wednesday','Thursday','Friday'];
}

function bindDynamic(mysqli_stmt $stmt, string $types, array &$values): void
{
    $params = [$types];
    foreach ($values as $key => &$value) {
        $params[] = &$value;
    }
    call_user_func_array([$stmt, 'bind_param'], $params);
}

$postedDepartmentIds = $_POST['department_ids'] ?? [];
if (!is_array($postedDepartmentIds)) $postedDepartmentIds = [$postedDepartmentIds];
$departmentIds = [];
foreach ($postedDepartmentIds as $id) {
    $id = (int)$id;
    if ($id > 0) $departmentIds[] = $id;
}
$singleDepartmentId = cleanInt($_POST['department_id'] ?? 0);
if ($singleDepartmentId > 0) $departmentIds[] = $singleDepartmentId;
$departmentIds = array_values(array_unique($departmentIds));

$semesterId   = cleanInt($_POST['semester_id'] ?? 0); // legacy single-semester support
$academicYear = trim((string)($_POST['academic_year'] ?? ''));
$semesterGroup = strtolower(trim((string)($_POST['semester_group'] ?? '')));
$mode         = trim((string)($_POST['generation_mode'] ?? 'single'));
$generationPeriod = trim((string)($_POST['generation_period'] ?? 'week'));
$selectedDay = trim((string)($_POST['selected_day'] ?? ''));

if (!in_array($generationPeriod, ['week', 'day'], true)) {
    stopGeneration('Invalid generation period.');
}
if (!$departmentIds) stopGeneration('Please select at least one department.');
if ($academicYear === '') stopGeneration('Please enter the academic year.');

/* Resolve Odd / Even / All semester groups into actual semester IDs. */
$semesterIds = [];
if (in_array($semesterGroup, ['odd', 'even', 'all'], true)) {
    $semesterNumbers = ($semesterGroup === 'odd') ? [1,3,5]
        : (($semesterGroup === 'even') ? [2,4,6] : [1,2,3,4,5,6]);
    $deptMarks = implode(',', array_fill(0, count($departmentIds), '?'));
    $semMarks = implode(',', array_fill(0, count($semesterNumbers), '?'));
    $sql = "SELECT semester_id FROM semesters
            WHERE department_id IN ($deptMarks)
              AND semester_number IN ($semMarks)
              AND academic_year = ?
            ORDER BY semester_number, department_id, semester_id";
    $stmtSem = mysqli_prepare($conn, $sql);
    if (!$stmtSem) stopGeneration('Unable to resolve semester group: ' . mysqli_error($conn));
    $semValues = array_merge($departmentIds, $semesterNumbers, [$academicYear]);
    $semTypes = str_repeat('i', count($departmentIds) + count($semesterNumbers)) . 's';
    bindDynamic($stmtSem, $semTypes, $semValues);
    if (!mysqli_stmt_execute($stmtSem)) stopGeneration('Unable to load selected semesters: ' . mysqli_stmt_error($stmtSem));
    $semRes = mysqli_stmt_get_result($stmtSem);
    while ($semRow = mysqli_fetch_assoc($semRes)) $semesterIds[] = (int)$semRow['semester_id'];
    mysqli_stmt_close($stmtSem);
} elseif ($semesterId > 0) {
    $semesterIds = [$semesterId];
} else {
    stopGeneration('Please select Odd, Even, or All Semesters.');
}
$semesterIds = array_values(array_unique(array_filter($semesterIds)));
if (!$semesterIds) stopGeneration('No semester records found for the selected department(s), semester group and academic year. Check the Academic Year in the Semesters section.');
$semesterId = $semesterIds[0]; // default semester used by the timetable-view redirect

/* The generator form automatically schedules all active divisions. */
if ($mode === 'combined') $mode = 'all';
if (!in_array($mode, ['single', 'multiple', 'all'], true)) {
    stopGeneration('Invalid generation mode.');
}

/* ------------------------------------------------------------
 * Resolve selected divisions
 * ------------------------------------------------------------ */
$divisionIds = [];
$postedDivisionIds = $_POST['division_ids'] ?? [];
if (!is_array($postedDivisionIds)) $postedDivisionIds = [$postedDivisionIds];
foreach ($postedDivisionIds as $id) {
    $id = (int)$id;
    if ($id > 0) $divisionIds[] = $id;
}

$singleDivisionId = cleanInt($_POST['division_id'] ?? 0);
if ($singleDivisionId > 0) $divisionIds[] = $singleDivisionId;
$divisionIds = array_values(array_unique($divisionIds));

if ($mode === 'single') {
    if (!$singleDivisionId && count($divisionIds) === 1) $singleDivisionId = $divisionIds[0];
    if (!$singleDivisionId) stopGeneration('Please select one division.');
    $divisionIds = [$singleDivisionId];
} elseif ($mode === 'multiple') {
    if (count($divisionIds) < 2) stopGeneration('Please select at least two divisions for combined generation.');
} elseif ($mode === 'all') {
    $deptPlaceholders = implode(',', array_fill(0, count($departmentIds), '?'));
    $deptValues = $departmentIds;
    $stmt = mysqli_prepare($conn, "
        SELECT division_id
        FROM divisions
        WHERE department_id IN ($deptPlaceholders)
          AND semester_id IN (" . implode(',', array_fill(0, count($semesterIds), '?')) . ")
          AND status = 'Active'
        ORDER BY semester_id, department_id, division_name
    ");
    if (!$stmt) stopGeneration('Unable to load divisions: ' . mysqli_error($conn));
    $bindTypes = str_repeat('i', count($departmentIds) + count($semesterIds));
    $deptValues = array_merge($departmentIds, $semesterIds);
    bindDynamic($stmt, $bindTypes, $deptValues);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $divisionIds = [];
    while ($row = mysqli_fetch_assoc($res)) $divisionIds[] = (int)$row['division_id'];
    mysqli_stmt_close($stmt);
    if (!$divisionIds) stopGeneration('No active divisions found for the selected departments and semester.');
} else {
    stopGeneration('Invalid generation mode.');
}

if (!$divisionIds) stopGeneration('No divisions selected.');

/* Validate every selected division. Departments may be different in combined mode,
   which allows examples such as FYCS + FYIT. Semester remains the selected semester. */
$placeholders = implode(',', array_fill(0, count($divisionIds), '?'));
$values = $divisionIds;
$stmt = mysqli_prepare($conn, "
    SELECT division_id, division_name, department_id, semester_id, year_level, course_type
    FROM divisions
    WHERE division_id IN ($placeholders)
      AND status = 'Active'
    ORDER BY department_id, division_name
");
if (!$stmt) stopGeneration('Unable to validate divisions: ' . mysqli_error($conn));
bindDynamic($stmt, str_repeat('i', count($values)), $values);
mysqli_stmt_execute($stmt);
$res = mysqli_stmt_get_result($stmt);
$divisions = [];
while ($row = mysqli_fetch_assoc($res)) {
    $did = (int)$row['division_id'];
    $rowDept = (int)$row['department_id'];
    $rowSem = (int)$row['semester_id'];
    if (!in_array($rowDept, $departmentIds, true)) {
        mysqli_stmt_close($stmt);
        stopGeneration('A selected division belongs to a department that was not selected.');
    }
    if (!in_array($rowSem, $semesterIds, true)) {
        mysqli_stmt_close($stmt);
        stopGeneration('A selected division belongs to a semester outside the selected semester group.');
    }
    $divisions[$did] = $row;
}
mysqli_stmt_close($stmt);
if (count($divisions) !== count($divisionIds)) stopGeneration('One or more selected divisions could not be found or are inactive.');

/* ------------------------------------------------------------
 * Timetable settings
 * ------------------------------------------------------------ */
$settingsResult = mysqli_query($conn, "SELECT * FROM timetable_settings ORDER BY setting_id DESC LIMIT 1");
if (!$settingsResult || mysqli_num_rows($settingsResult) === 0) {
    stopGeneration('Please configure Timetable Settings before generating.');
}
$settings = mysqli_fetch_assoc($settingsResult);

$collegeStart = trim((string)($settings['college_start'] ?? '07:30'));
$collegeEnd = trim((string)($settings['college_end'] ?? '13:00'));
$lectureDuration = max(1, (int)($settings['lecture_duration'] ?? 60));
$lecturesPerDay = max(1, (int)($settings['lectures_per_day'] ?? 6));
$lunchStart = trim((string)($settings['lunch_start'] ?? ''));
$lunchEnd = trim((string)($settings['lunch_end'] ?? ''));
$workingDays = normalizeDays($settings['working_days'] ?? 6);

if ($generationPeriod === 'day') {
    if ($selectedDay === '' || !in_array($selectedDay, $workingDays, true)) {
        stopGeneration('Please select a valid working day for one-day generation.');
    }
    $generationDays = [$selectedDay];
} else {
    $generationDays = $workingDays;
}

$startTs = strtotime($collegeStart);
$endTs = strtotime($collegeEnd);
if ($startTs === false || $endTs === false || $endTs <= $startTs) {
    stopGeneration('Invalid college start/end time in Timetable Settings.');
}

$lunchStartTs = null;
$lunchEndTs = null;
if ($lunchStart !== '' && $lunchEnd !== '') {
    $lunchStartTs = strtotime($lunchStart);
    $lunchEndTs = strtotime($lunchEnd);
    if ($lunchStartTs === false || $lunchEndTs === false || $lunchEndTs <= $lunchStartTs) {
        stopGeneration('Invalid lunch/break time in Timetable Settings.');
    }
}

/* Build real usable slots. */
$slots = [];
$slotStartTimes = [];
$slotEndTimes = [];
$timeLabels = [];
$current = $startTs;
$slotNo = 1;

while ($current < $endTs && $slotNo <= $lecturesPerDay) {
    if ($lunchStartTs !== null && $lunchEndTs !== null && $current >= $lunchStartTs && $current < $lunchEndTs) {
        $current = $lunchEndTs;
        continue;
    }

    $next = $current + ($lectureDuration * 60);

    if ($lunchStartTs !== null && $lunchEndTs !== null && $current < $lunchStartTs && $next > $lunchStartTs) {
        $current = $lunchEndTs;
        continue;
    }

    if ($next > $endTs) break;

    $slots[] = $slotNo;
    $slotStartTimes[$slotNo] = date('H:i:s', $current);
    $slotEndTimes[$slotNo] = date('H:i:s', $next);
    $timeLabels[$slotNo] = date('h:i A', $current) . ' - ' . date('h:i A', $next);

    $current = $next;
    $slotNo++;
}

if (!$slots) stopGeneration('No valid lecture slots can be created from the current timetable settings.');

/* Practical cannot cross a break between two numeric slots. */
$blockedTransitions = [];
for ($i = 0; $i < count($slots) - 1; $i++) {
    $a = $slots[$i];
    $b = $slots[$i + 1];
    $aEnd = strtotime(date('Y-m-d', $startTs) . ' ' . $slotEndTimes[$a]);
    $bStart = strtotime(date('Y-m-d', $startTs) . ' ' . $slotStartTimes[$b]);
    if (($bStart - $aEnd) > 60) $blockedTransitions[$a . '|' . $b] = true;
}

/* ------------------------------------------------------------
 * Load classrooms and labs
 * ------------------------------------------------------------ */
$classrooms = [];
$classroomIdColumn = firstExistingColumn($conn, 'classrooms', ['room_id','classroom_id','id']);
if (!$classroomIdColumn) stopGeneration('Classroom ID column was not found.');

$classroomResult = mysqli_query($conn, "SELECT * FROM classrooms WHERE status = 'Active'");
if ($classroomResult) {
    while ($row = mysqli_fetch_assoc($classroomResult)) {
        $classrooms[] = [
            'id' => (int)$row[$classroomIdColumn],
            'type' => 'classroom',
            'name' => (string)($row['room_no'] ?? $row['room_name'] ?? ('Room ' . $row[$classroomIdColumn])),
            'capacity' => (int)($row['capacity'] ?? 0),
            'room_type' => (string)($row['room_type'] ?? '')
        ];
    }
}

$laboratories = [];
$labIdColumn = firstExistingColumn($conn, 'laboratories', ['lab_id','laboratory_id','id']);
if ($labIdColumn) {
    $labResult = mysqli_query($conn, "SELECT * FROM laboratories WHERE status = 'Active'");
    if ($labResult) {
        while ($row = mysqli_fetch_assoc($labResult)) {
            $laboratories[] = [
                'id' => (int)$row[$labIdColumn],
                'type' => 'laboratory',
                'name' => (string)($row['lab_no'] ?? $row['lab_name'] ?? ('Lab ' . $row[$labIdColumn])),
                'capacity' => (int)($row['capacity'] ?? 0),
                'computers' => (int)($row['computers'] ?? 0)
            ];
        }
    }
}

/* ------------------------------------------------------------
 * Detect subject columns
 * ------------------------------------------------------------ */
$subjectIdColumn = firstExistingColumn($conn, 'subjects', ['subject_id','id']);
$subjectNameColumn = firstExistingColumn($conn, 'subjects', ['subject_name','name']);
$lecturesColumn = firstExistingColumn($conn, 'subjects', ['lectures_per_week','lecture_per_week','weekly_lectures']);
$practicalColumn = firstExistingColumn($conn, 'subjects', ['practical_hours','practical','lab_hours']);
$subjectTypeColumn = firstExistingColumn($conn, 'subjects', ['type','subject_type']);

if (!$subjectIdColumn || !$subjectNameColumn || !$lecturesColumn) {
    stopGeneration('Required subject columns were not found.');
}

/* ------------------------------------------------------------
 * Faculty -> subject/division mapping
 * ------------------------------------------------------------ */
$mappingFacultyColumn = firstExistingColumn($conn, 'faculty_subjects', ['faculty_id']);
$mappingSubjectColumn = firstExistingColumn($conn, 'faculty_subjects', ['subject_id']);
$mappingDivisionColumn = firstExistingColumn($conn, 'faculty_subjects', ['division_id']);

if (!$mappingFacultyColumn || !$mappingSubjectColumn) {
    stopGeneration('Faculty-subject mapping columns were not found.');
}

$facultyBySubject = [];
$facultyBySubjectDivision = [];

$mappingSelect = "SELECT `$mappingSubjectColumn`, `$mappingFacultyColumn`";
if ($mappingDivisionColumn) $mappingSelect .= ", `$mappingDivisionColumn`";
$mappingSelect .= " FROM faculty_subjects";

$mappingResult = mysqli_query($conn, $mappingSelect);
if (!$mappingResult) stopGeneration('Unable to load faculty-subject mappings: ' . mysqli_error($conn));

while ($row = mysqli_fetch_assoc($mappingResult)) {
    $sid = (int)$row[$mappingSubjectColumn];
    $fid = (int)$row[$mappingFacultyColumn];
    $did = $mappingDivisionColumn ? (int)($row[$mappingDivisionColumn] ?? 0) : 0;
    if ($sid <= 0 || $fid <= 0) continue;
    $facultyBySubject[$sid][] = $fid;
    if ($did > 0) $facultyBySubjectDivision[$sid][$did][] = $fid;
}

/* ------------------------------------------------------------
 * Faculty availability
 * ------------------------------------------------------------ */
$facultyAvailability = [];
$availabilityTable = 'faculty_availability';
$availabilityColumns = tableColumns($conn, $availabilityTable);
if ($availabilityColumns) {
    $af = firstExistingColumn($conn, $availabilityTable, ['faculty_id']);
    $ad = firstExistingColumn($conn, $availabilityTable, ['day']);
    $as = firstExistingColumn($conn, $availabilityTable, ['lecture_slot','slot','period','slot_number']);
    $aa = firstExistingColumn($conn, $availabilityTable, ['available','is_available','status']);

    if ($af && $ad && $as && $aa) {
        $sql = "SELECT `$af`, `$ad`, `$as`, `$aa` FROM `$availabilityTable`";
        $r = mysqli_query($conn, $sql);
        if ($r) {
            while ($row = mysqli_fetch_assoc($r)) {
                $fid = (int)$row[$af];
                $day = trim((string)$row[$ad]);
                $slot = (int)$row[$as];
                $status = strtolower(trim((string)$row[$aa]));
                $available = in_array($status, ['1','true','yes','available','active'], true);
                $facultyAvailability[$fid][$day][$slot] = $available;
            }
        }
    }
}

/* Faculty availability is loaded exclusively from the existing slot-based faculty_availability table above. */

/* ------------------------------------------------------------
 * Subjects per selected division
 * ------------------------------------------------------------ */
$subjectDivisionsAvailable = !empty(tableColumns($conn, 'subject_divisions'));
if (!$subjectDivisionsAvailable) {
    stopGeneration('The subject_divisions table is required for division-specific AI generation.');
}

$divPlaceholders = implode(',', array_fill(0, count($divisionIds), '?'));
$divTypes = str_repeat('i', count($divisionIds));
$divValues = $divisionIds;

$subjectSql = "
    SELECT s.*, sd.division_id AS mapped_division_id
    FROM subjects s
    INNER JOIN subject_divisions sd ON sd.subject_id = s.subject_id
    WHERE sd.division_id IN ($divPlaceholders)
    GROUP BY s.subject_id, sd.division_id
    ORDER BY sd.division_id, s.subject_name
";

$stmt = mysqli_prepare($conn, $subjectSql);
if (!$stmt) stopGeneration('Unable to prepare subject query: ' . mysqli_error($conn));
bindDynamic($stmt, $divTypes, $divValues);
mysqli_stmt_execute($stmt);
$subjectResult = mysqli_stmt_get_result($stmt);

$subjectsByDivision = [];
while ($row = mysqli_fetch_assoc($subjectResult)) {
    $did = (int)$row['mapped_division_id'];
    $subjectsByDivision[$did][] = $row;
}
mysqli_stmt_close($stmt);

/* ------------------------------------------------------------
 * Build lecture pool
 * ------------------------------------------------------------ */
$lectures = [];
$lectureId = 1;

foreach ($divisionIds as $did) {
    $division = $divisions[$did];
    $divisionStudentCount = 0;

    if (tableColumns($conn, 'students')) {
        $studentDivisionColumn = firstExistingColumn($conn, 'students', ['division_id']);
        if ($studentDivisionColumn) {
            $countResult = mysqli_query($conn, "SELECT COUNT(*) AS total FROM students WHERE `$studentDivisionColumn` = " . $did);
            if ($countResult) {
                $countRow = mysqli_fetch_assoc($countResult);
                $divisionStudentCount = (int)($countRow['total'] ?? 0);
            }
        }
    }

    $divisionSubjects = $subjectsByDivision[$did] ?? [];
    if (!$divisionSubjects) {
        stopGeneration('No subjects are mapped to division: ' . $division['division_name']);
    }

    foreach ($divisionSubjects as $subject) {
        $sid = (int)$subject[$subjectIdColumn];
        $facultyOptions = [];

        if (!empty($facultyBySubjectDivision[$sid][$did])) {
            $facultyOptions = array_values(array_unique(array_map('intval', $facultyBySubjectDivision[$sid][$did])));
        } elseif (!empty($facultyBySubject[$sid])) {
            $facultyOptions = array_values(array_unique(array_map('intval', $facultyBySubject[$sid])));
        }

        if (!$facultyOptions) {
            stopGeneration('No faculty is mapped to "' . $subject[$subjectNameColumn] . '" for ' . $division['division_name'] . '.');
        }

        $type = 'Theory';
        if ($subjectTypeColumn && !empty($subject[$subjectTypeColumn])) {
            $typeValue = strtolower(trim((string)$subject[$subjectTypeColumn]));
            if (str_contains($typeValue, 'practical') || str_contains($typeValue, 'lab')) $type = 'Practical';
        }

        $theoryCount = max(0, (int)$subject[$lecturesColumn]);
        $practicalHours = $practicalColumn ? max(0, (int)$subject[$practicalColumn]) : 0;

        /* One-day mode creates at most one theory occurrence per subject
           and at most one practical block. Whole-week mode keeps the
           configured weekly lecture/practical requirements. */
        $theoryOccurrences = ($generationPeriod === 'day') ? min(1, $theoryCount) : $theoryCount;

        for ($i = 0; $i < $theoryOccurrences; $i++) {
            $lectures[] = [
                'lecture_id' => $lectureId++,
                'subject_id' => $sid,
                'subject_name' => (string)$subject[$subjectNameColumn],
                'faculty_id' => $facultyOptions[0],
                'faculty_options' => $facultyOptions,
                'department_id' => (int)$division['department_id'],
                'semester_id' => (int)$division['semester_id'],
                'division_id' => $did,
                'division' => (string)$division['division_name'],
                'division_key' => 'division:' . $did,
                'type' => $type,
                'duration' => $type === 'Practical' ? 2 : 1,
                'capacity_required' => $divisionStudentCount
            ];
        }

        /* practical_hours=2 => one 2-slot practical; 4 => two blocks. */
        if ($practicalHours > 0) {
            $practicalBlocks = (int)ceil($practicalHours / 2);
            if ($generationPeriod === 'day') $practicalBlocks = min(1, $practicalBlocks);
            for ($i = 0; $i < $practicalBlocks; $i++) {
                $lectures[] = [
                    'lecture_id' => $lectureId++,
                    'subject_id' => $sid,
                    'subject_name' => (string)$subject[$subjectNameColumn],
                    'faculty_id' => $facultyOptions[0],
                    'faculty_options' => $facultyOptions,
                    'department_id' => (int)$division['department_id'],
                    'semester_id' => (int)$division['semester_id'],
                    'division_id' => $did,
                    'division' => (string)$division['division_name'],
                    'division_key' => 'division:' . $did,
                    'type' => 'Practical',
                    'duration' => 2,
                    'capacity_required' => $divisionStudentCount
                ];
            }
        }
    }
}

if (!$lectures) stopGeneration('No lecture sessions could be created.');

/* Per-division capacity check. */
$requiredByDivision = [];
foreach ($lectures as $lecture) {
    $did = (int)$lecture['division_id'];
    $requiredByDivision[$did] = ($requiredByDivision[$did] ?? 0) + max(1, (int)$lecture['duration']);
}
$availablePerDivision = count($generationDays) * count($slots);
foreach ($requiredByDivision as $did => $required) {
    if ($required > $availablePerDivision) {
        stopGeneration(
            'Not enough timetable capacity for ' . $divisions[$did]['division_name'] .
            '. Required: ' . $required . ' slot-hours, Available: ' . $availablePerDivision .
            ' (' . count($generationDays) . ' day(s) × ' . count($slots) . ' periods/day).'
        );
    }
}

if (count($lectures) > 0 && !$classrooms) {
    $hasTheory = false;
    foreach ($lectures as $lecture) if ($lecture['type'] === 'Theory') $hasTheory = true;
    if ($hasTheory) stopGeneration('No active classrooms are available for theory lectures.');
}

$hasPractical = false;
foreach ($lectures as $lecture) if ($lecture['type'] === 'Practical') $hasPractical = true;
if ($hasPractical && !$laboratories) stopGeneration('No active laboratories are available for practical sessions.');

/* ------------------------------------------------------------
 * Run Genetic Algorithm
 * ------------------------------------------------------------ */
$options = [
    'population_size' => max(20, cleanInt($_POST['population_size'] ?? 60)),
    'generations' => max(20, cleanInt($_POST['generations'] ?? 120)),
    'mutation_rate' => min(1, max(0, (float)($_POST['mutation_rate'] ?? 0.12))),
    'crossover_rate' => min(1, max(0, (float)($_POST['crossover_rate'] ?? 0.85))),
    'elite_count' => 5,
    'tournament_size' => 3,
    'convergence_threshold' => max(10, cleanInt($_POST['convergence_threshold'] ?? 25)),
    'repair_candidates' => 40,
    'blocked_transitions' => $blockedTransitions,
    'time_labels' => $timeLabels
];

$ga = new TimetableGA(
    $lectures,
    $generationDays,
    $slots,
    $classrooms,
    $laboratories,
    $facultyAvailability,
    $options
);

$result = $ga->generate();
if (empty($result['timetable'])) {
    stopGeneration($result['message'] ?? 'Genetic Algorithm could not generate a timetable.');
}

/* ------------------------------------------------------------
 * Save result
 * ------------------------------------------------------------ */
$ttColumns = tableColumns($conn, 'timetable');
if (!$ttColumns) stopGeneration('The timetable table could not be read.');

$ttDepartment = firstExistingColumn($conn, 'timetable', ['department_id']);
$ttSemester = firstExistingColumn($conn, 'timetable', ['semester_id']);
$ttDivisionId = firstExistingColumn($conn, 'timetable', ['division_id']);
$ttDivisionName = firstExistingColumn($conn, 'timetable', ['division','division_name','class_division']);
$ttSubject = firstExistingColumn($conn, 'timetable', ['subject_id']);
$ttFaculty = firstExistingColumn($conn, 'timetable', ['faculty_id']);
$ttClassroom = firstExistingColumn($conn, 'timetable', ['classroom_id','room_id']);
$ttLab = firstExistingColumn($conn, 'timetable', ['lab_id','laboratory_id']);
$ttDay = firstExistingColumn($conn, 'timetable', ['day']);
$ttSlot = firstExistingColumn($conn, 'timetable', ['lecture_slot','slot']);
$ttType = firstExistingColumn($conn, 'timetable', ['type','lecture_type']);
$ttYear = firstExistingColumn($conn, 'timetable', ['academic_year','year']);
$ttStart = firstExistingColumn($conn, 'timetable', ['start_time','time_start','lecture_start']);
$ttEnd = firstExistingColumn($conn, 'timetable', ['end_time','time_end','lecture_end']);

if (!$ttDepartment || !$ttSemester || !$ttSubject || !$ttFaculty || !$ttDay || !$ttSlot || !$ttType) {
    stopGeneration('Required timetable columns were not found.');
}

mysqli_begin_transaction($conn);

try {
    /* Replace only the generated scope. In one-day mode, preserve every other day. */
    if ($ttDivisionId) {
        $ph = implode(',', array_fill(0, count($divisionIds), '?'));
        $deleteSql = "DELETE FROM timetable WHERE `$ttDivisionId` IN ($ph)";
        $deleteValues = $divisionIds;
        $deleteTypes = str_repeat('i', count($deleteValues));

        if ($generationPeriod === 'day' && $ttDay) {
            $deleteSql .= " AND `$ttDay` = ?";
            $deleteValues[] = $selectedDay;
            $deleteTypes .= 's';
        }

        $stmt = mysqli_prepare($conn, $deleteSql);
        if (!$stmt) throw new Exception(mysqli_error($conn));
        bindDynamic($stmt, $deleteTypes, $deleteValues);
        if (!mysqli_stmt_execute($stmt)) throw new Exception(mysqli_stmt_error($stmt));
        mysqli_stmt_close($stmt);
    } else {
        /* Without division_id, do not risk deleting another division's timetable. */
    }

    foreach ($result['timetable'] as $gene) {
        $duration = max(1, (int)($gene['duration'] ?? 1));
        $startSlot = (int)$gene['slot'];

        for ($offset = 0; $offset < $duration; $offset++) {
            $slotValue = $startSlot + $offset;
            if (!isset($timeLabels[$slotValue])) throw new Exception('Generated timetable contains an invalid slot.');

            $data = [];
            $data[$ttDepartment] = (int)$gene['department_id'];
            $data[$ttSemester] = (int)$gene['semester_id'];
            if ($ttDivisionId) $data[$ttDivisionId] = (int)$gene['division_id'];
            if ($ttDivisionName) $data[$ttDivisionName] = (string)$gene['division'];
            $data[$ttSubject] = (int)$gene['subject_id'];
            $data[$ttFaculty] = (int)$gene['faculty_id'];
            $data[$ttDay] = (string)$gene['day'];
            $data[$ttSlot] = $slotValue;
            $data[$ttType] = (string)$gene['type'];
            if ($ttYear) $data[$ttYear] = $academicYear;
            if ($ttClassroom) $data[$ttClassroom] = (($gene['resource_type'] ?? '') === 'classroom') ? (int)$gene['resource_id'] : null;
            if ($ttLab) $data[$ttLab] = (($gene['resource_type'] ?? '') === 'laboratory') ? (int)$gene['resource_id'] : null;
            if ($ttStart) $data[$ttStart] = $slotStartTimes[$slotValue];
            if ($ttEnd) $data[$ttEnd] = $slotEndTimes[$slotValue];

            $columns = array_keys($data);
            $safeColumns = array_map(fn($c) => '`' . $c . '`', $columns);
            $placeholders = implode(',', array_fill(0, count($columns), '?'));
            $sql = 'INSERT INTO timetable (' . implode(',', $safeColumns) . ') VALUES (' . $placeholders . ')';
            $stmt = mysqli_prepare($conn, $sql);
            if (!$stmt) throw new Exception(mysqli_error($conn));

            $bindTypes = '';
            $bindValues = [];
            foreach ($data as $value) {
                if (is_int($value)) $bindTypes .= 'i';
                elseif ($value === null) $bindTypes .= 's';
                else $bindTypes .= 's';
                $bindValues[] = $value;
            }
            bindDynamic($stmt, $bindTypes, $bindValues);
            if (!mysqli_stmt_execute($stmt)) throw new Exception(mysqli_stmt_error($stmt));
            mysqli_stmt_close($stmt);
        }
    }

    mysqli_commit($conn);
} catch (Throwable $e) {
    mysqli_rollback($conn);
    stopGeneration('Timetable was not saved: ' . $e->getMessage());
}

$_SESSION['ga_success'] = 'Timetable generated and saved successfully for ' . count($divisionIds)
    . ' division(s) across ' . count($semesterIds) . ' semester(s).';

$_SESSION['ga_result'] = [
    'fitness' => $result['fitness'],
    'hard_conflicts' => $result['hard_conflicts'],
    'soft_penalty' => $result['soft_penalty'],
    'generation' => $result['generation'],
    'message' => $result['message'],
    'slot_labels' => $timeLabels,
    'details' => $result['details'] ?? [],
    'metrics' => $result['metrics'] ?? [],
    'generated_divisions' => array_values(array_map(fn($d) => $d['division_name'], $divisions)),
    'semester_ids' => $semesterIds,
    'semester_group' => $semesterGroup,
    'generation_mode' => $mode,
    'semester_ids' => $semesterIds,
    'semester_group' => $semesterGroup,
    'generation_period' => $generationPeriod,
    'selected_day' => $selectedDay
];

$redirectDepartment = (int)$departmentIds[0];
$redirectDivision = ($mode === 'single' && count($divisionIds) === 1) ? (int)$divisionIds[0] : 0;
$redirectUrl = $appBaseUrl . '/dashboard.php?page=view_timetable'
    . '&department_id=' . $redirectDepartment
    . '&semester_id=' . (int)$semesterId;
if ($redirectDivision > 0) $redirectUrl .= '&division_id=' . $redirectDivision;
if ($generationPeriod === 'day') {
    $redirectUrl .= '&generation_period=day&selected_day=' . rawurlencode($selectedDay);
}
header('Location: ' . $redirectUrl);
exit;
?>
