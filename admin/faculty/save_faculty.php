<?php

include '../../config/database.php';


// =====================================================
// GET FORM VALUES
// =====================================================

$name = trim($_POST['name'] ?? '');
$email = trim($_POST['email'] ?? '');
$phone = trim($_POST['phone'] ?? '');
$qualification = trim($_POST['qualification'] ?? '');
$max_lectures_per_day = intval(
    $_POST['max_lectures_per_day'] ?? 0
);
$status = $_POST['status'] ?? 'Active';


// =====================================================
// GET MULTIPLE DEPARTMENTS
// =====================================================

$department_ids = $_POST['department_ids'] ?? [];


// Make sure it is an array

if (!is_array($department_ids)) {

    $department_ids = [];

}


// Remove empty / duplicate values

$department_ids = array_unique(
    array_filter(
        array_map('intval', $department_ids)
    )
);


// =====================================================
// VALIDATION
// =====================================================

if (
    $name == '' ||
    $email == '' ||
    empty($department_ids)
) {

    die("
        <h3>❌ Please fill all required fields.</h3>

        <a href='../../dashboard.php?page=add_faculty'>
            ← Back
        </a>
    ");

}


// =====================================================
// CHECK EMAIL
// =====================================================

$email_safe = mysqli_real_escape_string(
    $conn,
    $email
);

$check = mysqli_query(
    $conn,
    "
    SELECT faculty_id
    FROM faculty
    WHERE email='$email_safe'
    LIMIT 1
    "
);


if (
    $check &&
    mysqli_num_rows($check) > 0
) {

    die("
        <h3>❌ Email already exists.</h3>

        <p>
            Please use another email address.
        </p>

        <a href='../../dashboard.php?page=add_faculty'>
            ← Back
        </a>
    ");

}


// =====================================================
// ESCAPE TEXT
// =====================================================

$name_safe = mysqli_real_escape_string(
    $conn,
    $name
);

$phone_safe = mysqli_real_escape_string(
    $conn,
    $phone
);

$qualification_safe = mysqli_real_escape_string(
    $conn,
    $qualification
);

$status_safe = mysqli_real_escape_string(
    $conn,
    $status
);


// =====================================================
// PROFILE PHOTO
// =====================================================

$photo = "";


if (
    isset($_FILES['profile_photo'])
    &&
    $_FILES['profile_photo']['name'] != ""
) {

    $original_name =
        basename(
            $_FILES['profile_photo']['name']
        );


    $extension =
        pathinfo(
            $original_name,
            PATHINFO_EXTENSION
        );


    $photo =
        time()
        . "_"
        . uniqid()
        . "."
        . $extension;


    move_uploaded_file(

        $_FILES['profile_photo']['tmp_name'],

        "../../assets/images/" . $photo

    );

}


// =====================================================
// PRIMARY DEPARTMENT
// =====================================================
//
// Keep the existing faculty.department_id column
// for compatibility with your current system.
//
// The first selected department becomes the
// primary department.
//
// All selected departments are stored in
// faculty_departments.
//

$primary_department_id =
    intval($department_ids[0]);


// =====================================================
// INSERT FACULTY
// =====================================================

$sql = "

INSERT INTO faculty

(
    name,
    email,
    phone,
    profile_photo,
    department_id,
    qualification,
    max_lectures_per_day,
    status
)

VALUES

(
    '$name_safe',
    '$email_safe',
    '$phone_safe',
    '$photo',
    '$primary_department_id',
    '$qualification_safe',
    '$max_lectures_per_day',
    '$status_safe'
)

";


if (!mysqli_query($conn, $sql)) {

    die(
        "❌ Error saving faculty:<br><br>"
        . mysqli_error($conn)
    );

}


// =====================================================
// GET NEW FACULTY ID
// =====================================================

$faculty_id =
    mysqli_insert_id($conn);


// =====================================================
// SAVE FACULTY → DEPARTMENT MAPPINGS
// =====================================================

foreach ($department_ids as $department_id) {

    $department_id =
        intval($department_id);


    if ($department_id <= 0) {
        continue;
    }


    mysqli_query(
        $conn,

        "
        INSERT INTO faculty_departments
        (
            faculty_id,
            department_id
        )

        VALUES
        (
            '$faculty_id',
            '$department_id'
        )
        "
    );

}


// =====================================================
// SUCCESS
// =====================================================

header(
    "Location: ../../dashboard.php?page=faculty"
);

exit();

?>