<?php

include '../../config/database.php';

// =====================================
// GET FORM VALUES
// =====================================

$faculty_id = intval($_POST['faculty_id'] ?? 0);

$name = trim($_POST['name'] ?? '');
$email = trim($_POST['email'] ?? '');
$phone = trim($_POST['phone'] ?? '');
$qualification = trim($_POST['qualification'] ?? '');
$max_lectures_per_day = intval($_POST['max_lectures_per_day'] ?? 0);
$status = $_POST['status'] ?? 'Active';
$role = trim($_POST['role'] ?? '');


// =====================================
// MULTIPLE DEPARTMENTS
// =====================================

$department_ids = $_POST['department_ids'] ?? [];


// =====================================
// BASIC VALIDATION
// =====================================

if ($faculty_id <= 0) {
    die("❌ Invalid Faculty ID.");
}

if ($name == '' || $email == '') {
    die("❌ Name and Email are required.");
}

if (empty($department_ids)) {
    die("❌ Please select at least one department.");
}


// Convert department IDs to integers
$department_ids = array_map('intval', $department_ids);

// Remove invalid/duplicate values
$department_ids = array_unique(
    array_filter($department_ids, function($id) {
        return $id > 0;
    })
);

if (empty($department_ids)) {
    die("❌ Invalid department selected.");
}


// =====================================
// CHECK FACULTY EXISTS
// =====================================

$faculty_check = mysqli_query(
    $conn,
    "SELECT faculty_id
     FROM faculty
     WHERE faculty_id='$faculty_id'
     LIMIT 1"
);

if (!$faculty_check || mysqli_num_rows($faculty_check) == 0) {
    die("❌ Faculty not found.");
}


// =====================================
// CHECK EMAIL DUPLICATE
// =====================================

$email_safe = mysqli_real_escape_string($conn, $email);

$email_check = mysqli_query(
    $conn,
    "SELECT faculty_id
     FROM faculty
     WHERE email='$email_safe'
     AND faculty_id!='$faculty_id'
     LIMIT 1"
);

if ($email_check && mysqli_num_rows($email_check) > 0) {
    die("❌ Email already exists. Please use another email.");
}


// =====================================
// CHECK ALL DEPARTMENTS EXIST
// =====================================

foreach ($department_ids as $dept_id) {

    $dept_check = mysqli_query(
        $conn,
        "SELECT department_id
         FROM departments
         WHERE department_id='$dept_id'
         AND status='Active'
         LIMIT 1"
    );

    if (!$dept_check || mysqli_num_rows($dept_check) == 0) {
        die("❌ Invalid department selected.");
    }
}


// =====================================
// PRIMARY DEPARTMENT
// =====================================

// The first selected department becomes
// the primary department in faculty.department_id

$primary_department_id = $department_ids[0];


// =====================================
// ESCAPE TEXT VALUES
// =====================================

$name_safe = mysqli_real_escape_string($conn, $name);
$phone_safe = mysqli_real_escape_string($conn, $phone);
$qualification_safe = mysqli_real_escape_string($conn, $qualification);
$role_safe = mysqli_real_escape_string($conn, $role);
$status_safe = mysqli_real_escape_string($conn, $status);


// =====================================
// UPDATE FACULTY
// =====================================

$sql = "
UPDATE faculty
SET
    name='$name_safe',
    email='$email_safe',
    phone='$phone_safe',
    department_id='$primary_department_id',
    qualification='$qualification_safe',
    max_lectures_per_day='$max_lectures_per_day',
    status='$status_safe',
    role='$role_safe'
WHERE faculty_id='$faculty_id'
";


if (!mysqli_query($conn, $sql)) {

    die(
        "❌ Error updating faculty:<br><br>"
        . mysqli_error($conn)
    );
}


// =====================================
// UPDATE MULTIPLE DEPARTMENTS
// =====================================

// Remove old department assignments

$delete_old = mysqli_query(
    $conn,
    "DELETE FROM faculty_departments
     WHERE faculty_id='$faculty_id'"
);

if (!$delete_old) {

    die(
        "❌ Error removing old department assignments:<br><br>"
        . mysqli_error($conn)
    );
}


// Add new department assignments

foreach ($department_ids as $dept_id) {

    $insert_department = mysqli_query(
        $conn,
        "INSERT INTO faculty_departments
        (faculty_id, department_id)
        VALUES
        ('$faculty_id', '$dept_id')"
    );

    if (!$insert_department) {

        die(
            "❌ Error saving department assignment:<br><br>"
            . mysqli_error($conn)
        );
    }
}


// =====================================
// SUCCESS
// =====================================

header(
    "Location: ../../dashboard.php?page=faculty"
);

exit();

?>