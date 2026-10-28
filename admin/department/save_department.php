<?php

require_once __DIR__ . '/../../config/database.php';

// Get form values
$department_name = trim($_POST['department_name'] ?? '');
$department_code = trim($_POST['department_code'] ?? '');

// Validate
if ($department_name == '' || $department_code == '') {
    die("❌ Please fill all required fields.");
}

// Escape values
$department_name = mysqli_real_escape_string($conn, $department_name);
$department_code = mysqli_real_escape_string($conn, $department_code);

// Check duplicate department name
$check_name = mysqli_query($conn, "
    SELECT department_id
    FROM departments
    WHERE department_name='$department_name'
    LIMIT 1
");

if (!$check_name) {
    die("❌ Database Error: " . mysqli_error($conn));
}

if (mysqli_num_rows($check_name) > 0) {
    die("❌ Department already exists.");
}

// Check duplicate department code
$check_code = mysqli_query($conn, "
    SELECT department_id
    FROM departments
    WHERE department_code='$department_code'
    LIMIT 1
");

if (!$check_code) {
    die("❌ Database Error: " . mysqli_error($conn));
}

if (mysqli_num_rows($check_code) > 0) {
    die("❌ Department code already exists.");
}

// Insert department
$sql = "
INSERT INTO departments
(
    department_name,
    department_code,
    status
)
VALUES
(
    '$department_name',
    '$department_code',
    'Active'
)
";

if (mysqli_query($conn, $sql)) {

    header("Location: ../../dashboard.php?page=departments");
    exit();

} else {

    die(
        "❌ Error saving department:<br><br>"
        . mysqli_error($conn)
    );
}

?>