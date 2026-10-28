<?php
require_once __DIR__ . '/../../config/database.php';

$id = (int)($_GET['id'] ?? 0);

if ($id <= 0) {
    header('Location: /university_timetable/dashboard.php?page=division_classrooms&error=Invalid assignment.');
    exit;
}

$stmt = mysqli_prepare($conn, "
    UPDATE division_classroom_assignments
    SET status='Inactive'
    WHERE assignment_id=?
    LIMIT 1
");

if (!$stmt) {
    header('Location: /university_timetable/dashboard.php?page=division_classrooms&error=' . rawurlencode(mysqli_error($conn)));
    exit;
}

mysqli_stmt_bind_param($stmt, 'i', $id);
mysqli_stmt_execute($stmt);
mysqli_stmt_close($stmt);

header('Location: /university_timetable/dashboard.php?page=division_classrooms&deleted=1');
exit;
