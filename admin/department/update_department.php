<?php

require_once __DIR__ . '/../../config/database.php';

$department_id = intval($_POST['department_id'] ?? 0);

$department_name = trim(
    $_POST['department_name'] ?? ''
);

$department_code = trim(
    $_POST['department_code'] ?? ''
);

$status = $_POST['status'] ?? 'Active';


// Validate

if (
    $department_id <= 0 ||
    $department_name == '' ||
    $department_code == ''
) {
    die("❌ Please fill all required fields.");
}


// Escape

$department_name = mysqli_real_escape_string(
    $conn,
    $department_name
);

$department_code = mysqli_real_escape_string(
    $conn,
    $department_code
);

$status = mysqli_real_escape_string(
    $conn,
    $status
);


// Update

$sql = "
UPDATE departments
SET
    department_name='$department_name',
    department_code='$department_code',
    status='$status'
WHERE department_id='$department_id'
";


if (mysqli_query($conn, $sql)) {

    header(
        "Location: ../../dashboard.php?page=departments"
    );

    exit();

} else {

    die(
        "❌ Error updating department:<br><br>"
        . mysqli_error($conn)
    );

}

?>