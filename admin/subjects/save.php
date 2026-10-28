<?php
// ============================================================
// SAVE SUBJECT
// Supports mapping one subject to multiple departments and
// divisions, including divisions from different semesters.
// ============================================================

require_once __DIR__ . '/../../config/database.php';

error_reporting(E_ALL);
ini_set('display_errors', '1');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /university_timetable/dashboard.php?page=subjects');
    exit;
}

// ------------------------------------------------------------
// Helper
// ------------------------------------------------------------
function stopSubjectSave(string $title, string $message): void
{
    echo "<!doctype html><html><head><meta charset='utf-8'><title>Subject Save</title>
    <style>body{font-family:Arial,sans-serif;background:#f5f7fb;padding:40px}.box{max-width:760px;margin:auto;background:#fff;border-radius:12px;padding:30px;box-shadow:0 8px 30px rgba(0,0,0,.08)}h2{color:#dc3545}a{display:inline-block;margin-top:15px;padding:10px 18px;background:#0d6efd;color:#fff;text-decoration:none;border-radius:7px}</style>
    </head><body><div class='box'><h2>❌ " . htmlspecialchars($title) . "</h2><p>" . htmlspecialchars($message) . "</p><a href='javascript:history.back()'>← Go Back</a></div></body></html>";
    exit;
}

// ------------------------------------------------------------
// Read form data
// ------------------------------------------------------------
$subject_code = trim($_POST['subject_code'] ?? '');
$subject_name = trim($_POST['subject_name'] ?? '');
$credits = isset($_POST['credits']) ? (int)$_POST['credits'] : 0;
$lectures_per_week = isset($_POST['lectures_per_week']) ? (int)$_POST['lectures_per_week'] : 0;
$practical_hours = isset($_POST['practical_hours']) ? (int)$_POST['practical_hours'] : 0;

$department_ids = [];
if (isset($_POST['department_ids']) && is_array($_POST['department_ids'])) {
    foreach ($_POST['department_ids'] as $id) {
        $id = (int)$id;
        if ($id > 0) $department_ids[] = $id;
    }
}
$department_ids = array_values(array_unique($department_ids));

$division_ids = [];
if (isset($_POST['division_ids']) && is_array($_POST['division_ids'])) {
    foreach ($_POST['division_ids'] as $id) {
        $id = (int)$id;
        if ($id > 0) $division_ids[] = $id;
    }
}
$division_ids = array_values(array_unique($division_ids));

/* ============================================================
   DIVISION-LEVEL SCHEDULING SETTINGS
   ============================================================ */

$schedule_division_ids =
    isset($_POST['schedule_division_ids']) &&
    is_array($_POST['schedule_division_ids'])
        ? array_values(array_unique(array_map('intval', $_POST['schedule_division_ids'])))
        : [];

$theory_modes =
    isset($_POST['theory_mode']) && is_array($_POST['theory_mode'])
        ? $_POST['theory_mode'] : [];

$theory_lectures =
    isset($_POST['theory_lectures']) && is_array($_POST['theory_lectures'])
        ? $_POST['theory_lectures'] : [];

$practical_modes =
    isset($_POST['practical_mode']) && is_array($_POST['practical_mode'])
        ? $_POST['practical_mode'] : [];

$practical_hours_division =
    isset($_POST['practical_hours_division']) && is_array($_POST['practical_hours_division'])
        ? $_POST['practical_hours_division'] : [];

$practical_lab_modes = isset($_POST['practical_lab_mode']) && is_array($_POST['practical_lab_mode']) ? $_POST['practical_lab_mode'] : [];
$fixed_lab_ids = isset($_POST['fixed_lab_id']) && is_array($_POST['fixed_lab_id']) ? $_POST['fixed_lab_id'] : [];



// ------------------------------------------------------------
// Basic validation
// ------------------------------------------------------------
if ($subject_code === '') stopSubjectSave('Subject Code Required', 'Please enter a subject code.');
if ($subject_name === '') stopSubjectSave('Subject Name Required', 'Please enter a subject name.');
if (empty($department_ids)) stopSubjectSave('Department Required', 'Please select at least one department.');
if (empty($division_ids)) stopSubjectSave('Division Required', 'Please select at least one division.');
if ($credits < 1) stopSubjectSave('Invalid Credits', 'Credits must be at least 1.');


// ------------------------------------------------------------
// Verify subject code is not already used
// ------------------------------------------------------------
$stmt = mysqli_prepare($conn, 'SELECT subject_id FROM subjects WHERE subject_code = ? LIMIT 1');
if (!$stmt) stopSubjectSave('Database Error', mysqli_error($conn));
mysqli_stmt_bind_param($stmt, 's', $subject_code);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
if ($result && mysqli_num_rows($result) > 0) {
    mysqli_stmt_close($stmt);
    stopSubjectSave('Duplicate Subject Code', 'This subject code already exists. Please use a different code.');
}
mysqli_stmt_close($stmt);

// ------------------------------------------------------------
// Load selected divisions
// IMPORTANT: Do NOT check that all divisions have the same semester.
// A subject is allowed to map to any selected active divisions.
// ------------------------------------------------------------
$placeholders = implode(',', array_fill(0, count($division_ids), '?'));
$types = str_repeat('i', count($division_ids));
$sql = "SELECT division_id, division_name, department_id, semester_id
        FROM divisions
        WHERE division_id IN ($placeholders)
          AND status='Active'
        ORDER BY semester_id, year_level, course_type, division_name";

$stmt = mysqli_prepare($conn, $sql);
if (!$stmt) stopSubjectSave('Database Error', mysqli_error($conn));

$bind = [$types];
foreach ($division_ids as $k => $id) {
    $bind[] = &$division_ids[$k];
}
call_user_func_array([$stmt, 'bind_param'], $bind);

if (!mysqli_stmt_execute($stmt)) {
    $error = mysqli_stmt_error($stmt);
    mysqli_stmt_close($stmt);
    stopSubjectSave('Division Validation Failed', $error);
}

$result = mysqli_stmt_get_result($stmt);
$selected_divisions = [];
while ($row = mysqli_fetch_assoc($result)) {
    $selected_divisions[] = $row;
}
mysqli_stmt_close($stmt);

if (count($selected_divisions) !== count($division_ids)) {
    stopSubjectSave('Invalid Division', 'One or more selected divisions are invalid or inactive.');
}

// ------------------------------------------------------------
// Verify selected departments are active
// ------------------------------------------------------------
$deptPlaceholders = implode(',', array_fill(0, count($department_ids), '?'));
$deptTypes = str_repeat('i', count($department_ids));
$deptSql = "SELECT department_id FROM departments WHERE department_id IN ($deptPlaceholders) AND status='Active'";

$stmt = mysqli_prepare($conn, $deptSql);
if (!$stmt) stopSubjectSave('Database Error', mysqli_error($conn));

$bind = [$deptTypes];
foreach ($department_ids as $k => $id) {
    $bind[] = &$department_ids[$k];
}
call_user_func_array([$stmt, 'bind_param'], $bind);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
$valid_department_ids = [];
while ($row = mysqli_fetch_assoc($result)) {
    $valid_department_ids[] = (int)$row['department_id'];
}
mysqli_stmt_close($stmt);

if (count($valid_department_ids) !== count($department_ids)) {
    stopSubjectSave('Invalid Department', 'One or more selected departments are invalid or inactive.');
}

// ------------------------------------------------------------
// Verify every selected division belongs to a selected department
// ------------------------------------------------------------
foreach ($selected_divisions as $division) {
    if (!in_array((int)$division['department_id'], $department_ids, true)) {
        stopSubjectSave(
            'Department / Division Mismatch',
            'The selected division "' . $division['division_name'] . '" does not belong to one of the selected departments.'
        );
    }
}

// ------------------------------------------------------------
// Backward compatibility values
// subject_divisions is authoritative. subjects.semester_id and
// subjects.division_id keep the first selected mapping only.
// ------------------------------------------------------------
$main_department_id = $department_ids[0];
$first_division_id = $division_ids[0];
$first_semester_id = (int)$selected_divisions[0]['semester_id'];
$lectures_per_week = 0;
$practical_hours = 0;

// ------------------------------------------------------------
// Save everything atomically
// ------------------------------------------------------------
mysqli_begin_transaction($conn);

try {
    // Main subject record.
    // faculty_id is intentionally not written because faculty is assigned
    // separately through faculty_subjects.
    $stmt = mysqli_prepare($conn, "
        INSERT INTO subjects
        (
            subject_code,
            subject_name,
            department_id,
            semester_id,
            credits,
            lectures_per_week,
            practical_hours,
            division_id
        )
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ");

    if (!$stmt) throw new Exception(mysqli_error($conn));

    mysqli_stmt_bind_param(
        $stmt,
        'ssiiiiii',
        $subject_code,
        $subject_name,
        $main_department_id,
        $first_semester_id,
        $credits,
        $lectures_per_week,
        $practical_hours,
        $first_division_id
    );

    if (!mysqli_stmt_execute($stmt)) {
        throw new Exception(mysqli_stmt_error($stmt));
    }

    $subject_id = mysqli_insert_id($conn);
    mysqli_stmt_close($stmt);

    if ($subject_id <= 0) {
        throw new Exception('Could not determine the new subject ID.');
    }

    // Department mappings.
    $stmt = mysqli_prepare($conn, "
        INSERT INTO subject_departments (subject_id, department_id)
        VALUES (?, ?)
    ");
    if (!$stmt) throw new Exception(mysqli_error($conn));

    foreach ($department_ids as $department_id) {
        mysqli_stmt_bind_param($stmt, 'ii', $subject_id, $department_id);
        if (!mysqli_stmt_execute($stmt)) {
            throw new Exception(mysqli_stmt_error($stmt));
        }
    }
    mysqli_stmt_close($stmt);

    // Division mappings — NO SAME-SEMESTER RESTRICTION.
    $stmt = mysqli_prepare($conn, "
        INSERT INTO subject_divisions (subject_id, division_id)
        VALUES (?, ?)
    ");
    if (!$stmt) throw new Exception(mysqli_error($conn));

    foreach ($division_ids as $division_id) {
        mysqli_stmt_bind_param($stmt, 'ii', $subject_id, $division_id);
        if (!mysqli_stmt_execute($stmt)) {
            throw new Exception(mysqli_stmt_error($stmt));
        }
    }
    mysqli_stmt_close($stmt);


    // ------------------------------------------------------------
    // Division-level scheduling settings.
    // ------------------------------------------------------------
    $stmt = mysqli_prepare($conn, "
        INSERT INTO subject_division_settings
        (subject_id, division_id, theory_mode, theory_lectures_per_week, practical_mode, practical_hours, practical_lab_mode, fixed_lab_id)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ");
    if (!$stmt) throw new Exception(mysqli_error($conn));

    foreach ($division_ids as $divisionId) {
        $theoryMode = $theory_modes[$divisionId] ?? 'automatic';
        if (!in_array($theoryMode, ['automatic','fixed'], true)) $theoryMode = 'automatic';
        $theoryValue = $theoryMode === 'fixed' ? (int)($theory_lectures[$divisionId] ?? 0) : null;
        if ($theoryMode === 'fixed' && $theoryValue <= 0) throw new Exception('Theory lectures per week must be greater than zero.');

        $practicalMode = $practical_modes[$divisionId] ?? 'none';
        if (!in_array($practicalMode, ['none','automatic','fixed'], true)) $practicalMode = 'none';
        $practicalValue = $practicalMode === 'fixed' ? (int)($practical_hours_division[$divisionId] ?? 0) : null;
        if ($practicalMode === 'fixed' && $practicalValue <= 0) throw new Exception('Practical hours must be greater than zero.');

        $labMode = $practical_lab_modes[$divisionId] ?? 'automatic';
        if (!in_array($labMode, ['automatic','fixed'], true)) $labMode = 'automatic';
        $fixedLabId = null;
        if ($practicalMode !== 'fixed') $labMode = 'automatic';
        if ($labMode === 'fixed') {
            $fixedLabId = (int)($fixed_lab_ids[$divisionId] ?? 0);
            if ($fixedLabId <= 0) throw new Exception('Please select a fixed laboratory.');
            $labCheck = mysqli_prepare($conn, "SELECT lab_id FROM laboratories WHERE lab_id = ? AND status = 'Active' LIMIT 1");
            if (!$labCheck) throw new Exception(mysqli_error($conn));
            mysqli_stmt_bind_param($labCheck, 'i', $fixedLabId);
            mysqli_stmt_execute($labCheck);
            $labResult = mysqli_stmt_get_result($labCheck);
            $exists = $labResult && mysqli_num_rows($labResult) > 0;
            mysqli_stmt_close($labCheck);
            if (!$exists) throw new Exception('Selected fixed laboratory is not active or does not exist.');
        }

        mysqli_stmt_bind_param($stmt, 'iisisisi', $subject_id, $divisionId, $theoryMode, $theoryValue, $practicalMode, $practicalValue, $labMode, $fixedLabId);
        if (!mysqli_stmt_execute($stmt)) throw new Exception(mysqli_stmt_error($stmt));
    }

    mysqli_stmt_close($stmt);

    mysqli_commit($conn);

    header('Location: /university_timetable/dashboard.php?page=subjects&added=1');
    exit;

} catch (Throwable $e) {
    mysqli_rollback($conn);
    stopSubjectSave('Subject Save Failed', $e->getMessage());
}
?>
