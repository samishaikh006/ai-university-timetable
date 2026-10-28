<?php
require_once __DIR__ . '/../../config/database.php';

function failRedirect($message) {
    header('Location: /university_timetable/dashboard.php?page=division_classrooms&error=' . rawurlencode($message));
    exit;
}

$departmentId = (int)($_POST['department_id'] ?? 0);
$divisionId = (int)($_POST['division_id'] ?? 0);
$classroomId = (int)($_POST['classroom_id'] ?? 0);

if ($departmentId <= 0 || $divisionId <= 0 || $classroomId <= 0) {
    failRedirect('Please select department, division and classroom.');
}

$stmt = mysqli_prepare($conn, "
    SELECT division_id
    FROM divisions
    WHERE division_id = ?
      AND department_id = ?
      AND status = 'Active'
    LIMIT 1
");
if (!$stmt) failRedirect(mysqli_error($conn));

mysqli_stmt_bind_param($stmt, 'ii', $divisionId, $departmentId);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
$validDivision = $result && mysqli_num_rows($result) === 1;
mysqli_stmt_close($stmt);

if (!$validDivision) {
    failRedirect('The selected division does not belong to the selected department.');
}

$stmt = mysqli_prepare($conn, "
    SELECT room_id
    FROM classrooms
    WHERE room_id = ?
      AND status = 'Active'
    LIMIT 1
");
if (!$stmt) failRedirect(mysqli_error($conn));

mysqli_stmt_bind_param($stmt, 'i', $classroomId);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
$validRoom = $result && mysqli_num_rows($result) === 1;
mysqli_stmt_close($stmt);

if (!$validRoom) {
    failRedirect('The selected classroom is not active or does not exist.');
}

/* One fixed room per division: update the existing assignment if present. */
$stmt = mysqli_prepare($conn, "
    INSERT INTO division_classroom_assignments
        (department_id, division_id, classroom_id, status)
    VALUES (?, ?, ?, 'Active')
    ON DUPLICATE KEY UPDATE
        department_id = VALUES(department_id),
        classroom_id = VALUES(classroom_id),
        status = 'Active',
        updated_at = CURRENT_TIMESTAMP
");
if (!$stmt) failRedirect(mysqli_error($conn));

mysqli_stmt_bind_param($stmt, 'iii', $departmentId, $divisionId, $classroomId);

if (!mysqli_stmt_execute($stmt)) {
    $error = mysqli_stmt_error($stmt);
    mysqli_stmt_close($stmt);
    failRedirect($error);
}

mysqli_stmt_close($stmt);

header('Location: /university_timetable/dashboard.php?page=division_classrooms&saved=1');
exit;
