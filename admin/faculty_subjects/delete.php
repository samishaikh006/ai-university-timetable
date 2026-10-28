<?php

require_once __DIR__ . '/../../config/database.php';

$subject_id = intval($_GET['id'] ?? 0);

if ($subject_id <= 0) {
    die("❌ Invalid subject ID.");
}


// =====================================
// Check Subject Exists
// =====================================

$subject_check = mysqli_query(
    $conn,
    "
    SELECT subject_name
    FROM subjects
    WHERE subject_id='$subject_id'
    LIMIT 1
    "
);

if (!$subject_check || mysqli_num_rows($subject_check) == 0) {
    die("❌ Subject not found.");
}

$subject = mysqli_fetch_assoc($subject_check);

$subject_name = $subject['subject_name'];


// =====================================
// Check Timetable Usage
// =====================================

$timetable_check = mysqli_query(
    $conn,
    "
    SELECT COUNT(*) AS total
    FROM timetable
    WHERE subject_id='$subject_id'
    "
);

if (!$timetable_check) {
    die(
        "❌ Error checking timetable:<br><br>" .
        htmlspecialchars(mysqli_error($conn))
    );
}

$timetable_row = mysqli_fetch_assoc($timetable_check);

$timetable_count = intval($timetable_row['total']);


// =====================================
// Do Not Delete If Used In Timetable
// =====================================

if ($timetable_count > 0) {

    die("
        <div style='
            font-family: Arial;
            max-width: 700px;
            margin: 60px auto;
            padding: 25px;
            border: 1px solid #f5c2c7;
            background: #f8d7da;
            color: #842029;
            border-radius: 8px;
        '>

            <h2>❌ Cannot Delete Subject</h2>

            <p>
                <strong>" . htmlspecialchars($subject_name) . "</strong>
                is already being used in the timetable.
            </p>

            <p>
                Timetable entries found:
                <strong>" . $timetable_count . "</strong>
            </p>

            <p>
                Please remove the subject from the timetable first,
                or keep the subject in the system.
            </p>

            <a href='../../dashboard.php?page=subjects'
               style='
                   display:inline-block;
                   padding:10px 16px;
                   background:#6c757d;
                   color:white;
                   text-decoration:none;
                   border-radius:5px;
               '>
                ← Back to Subjects
            </a>

        </div>
    ");

    exit();
}


// =====================================
// Delete Related Mappings First
// =====================================

mysqli_begin_transaction($conn);

try {

    // Faculty assignments
    $delete_faculty = mysqli_query(
        $conn,
        "
        DELETE FROM faculty_subjects
        WHERE subject_id='$subject_id'
        "
    );

    if (!$delete_faculty) {
        throw new Exception(
            "Error deleting faculty assignments: " .
            mysqli_error($conn)
        );
    }


    // Subject divisions
    $delete_divisions = mysqli_query(
        $conn,
        "
        DELETE FROM subject_divisions
        WHERE subject_id='$subject_id'
        "
    );

    if (!$delete_divisions) {
        throw new Exception(
            "Error deleting subject divisions: " .
            mysqli_error($conn)
        );
    }


    // Subject departments
    $delete_departments = mysqli_query(
        $conn,
        "
        DELETE FROM subject_departments
        WHERE subject_id='$subject_id'
        "
    );

    if (!$delete_departments) {
        throw new Exception(
            "Error deleting subject departments: " .
            mysqli_error($conn)
        );
    }


    // Finally delete subject
    $delete_subject = mysqli_query(
        $conn,
        "
        DELETE FROM subjects
        WHERE subject_id='$subject_id'
        "
    );

    if (!$delete_subject) {
        throw new Exception(
            "Error deleting subject: " .
            mysqli_error($conn)
        );
    }


    mysqli_commit($conn);


    header(
        "Location: ../../dashboard.php?page=subjects"
    );

    exit();


} catch (Exception $e) {

    mysqli_rollback($conn);

    die(
        "❌ Failed to delete subject:<br><br>" .
        htmlspecialchars($e->getMessage())
    );
}

?>