<?php
/**
 * Save Faculty → Subject → Division assignments.
 *
 * Important:
 * - This file ADDS assignments; it does not delete existing assignments.
 * - Duplicate assignments are ignored safely.
 * - Only valid active faculty, subject and division combinations are saved.
 * - After saving, the user is returned to the same faculty's assignment
 *   page, where the newly assigned combinations disappear automatically.
 */

require_once __DIR__ . '/../../config/database.php';

error_reporting(E_ALL);
ini_set('display_errors', '1');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /university_timetable/dashboard.php?page=faculty_subjects');
    exit;
}


/* ============================================================
   HELPER
   ============================================================ */

function assignmentError(string $title, string $message): void
{
    echo '<!doctype html>
<html>
<head>
    <meta charset="utf-8">
    <title>Faculty Subject Assignment</title>
    <style>
        body {
            font-family: Arial, sans-serif;
            background: #f5f7fb;
            padding: 40px;
        }
        .box {
            max-width: 760px;
            margin: auto;
            background: #fff;
            border-radius: 14px;
            padding: 30px;
            box-shadow: 0 8px 30px rgba(0,0,0,.08);
        }
        h2 {
            color: #dc3545;
        }
        a {
            display: inline-block;
            margin-top: 15px;
            padding: 10px 18px;
            background: #0d6efd;
            color: #fff;
            text-decoration: none;
            border-radius: 7px;
        }
    </style>
</head>
<body>
    <div class="box">
        <h2>❌ ' . htmlspecialchars($title) . '</h2>
        <p>' . htmlspecialchars($message) . '</p>
        <a href="javascript:history.back()">← Go Back</a>
    </div>
</body>
</html>';

    exit;
}


/* ============================================================
   READ FORM DATA
   ============================================================ */

$faculty_id =
    isset($_POST['faculty_id'])
        ? (int)$_POST['faculty_id']
        : 0;

$assignments =
    isset($_POST['assignments']) &&
    is_array($_POST['assignments'])
        ? $_POST['assignments']
        : [];


if ($faculty_id <= 0) {
    assignmentError(
        'Faculty Required',
        'Please select a faculty member.'
    );
}


/* ============================================================
   VALIDATE FACULTY
   ============================================================ */

$stmt = mysqli_prepare(
    $conn,
    "
    SELECT faculty_id
    FROM faculty
    WHERE faculty_id = ?
      AND status = 'Active'
    LIMIT 1
    "
);

if (!$stmt) {
    assignmentError(
        'Database Error',
        mysqli_error($conn)
    );
}

mysqli_stmt_bind_param(
    $stmt,
    'i',
    $faculty_id
);

mysqli_stmt_execute($stmt);

$result =
    mysqli_stmt_get_result($stmt);

$facultyExists =
    $result &&
    mysqli_num_rows($result) > 0;

mysqli_stmt_close($stmt);

if (!$facultyExists) {
    assignmentError(
        'Invalid Faculty',
        'The selected faculty member does not exist or is inactive.'
    );
}


/* ============================================================
   CLEAN ASSIGNMENTS
   ============================================================ */

$cleanAssignments = [];

foreach ($assignments as $subjectId => $divisionList) {

    $subjectId = (int)$subjectId;

    if ($subjectId <= 0 || !is_array($divisionList)) {
        continue;
    }

    foreach ($divisionList as $divisionId) {

        $divisionId = (int)$divisionId;

        if ($divisionId <= 0) {
            continue;
        }

        $key =
            $subjectId . ':' . $divisionId;

        $cleanAssignments[$key] = [
            'subject_id'  => $subjectId,
            'division_id' => $divisionId
        ];
    }
}


if (empty($cleanAssignments)) {

    assignmentError(
        'No Assignment Selected',
        'Please select at least one subject division.'
    );
}


/* ============================================================
   PREPARE VALIDATION QUERY
   ============================================================ */

$validateStmt = mysqli_prepare(
    $conn,
    "
    SELECT
        s.subject_id,
        d.division_id
    FROM subjects s
    INNER JOIN (
        SELECT subject_id, division_id
        FROM subject_divisions
        WHERE division_id IS NOT NULL

        UNION

        SELECT subject_id, division_id
        FROM subjects
        WHERE division_id IS NOT NULL
    ) sd
        ON sd.subject_id = s.subject_id
    INNER JOIN divisions d
        ON d.division_id = sd.division_id
    WHERE s.subject_id = ?
      AND d.division_id = ?
      AND d.status = 'Active'
    LIMIT 1
    "
);

if (!$validateStmt) {

    assignmentError(
        'Database Error',
        mysqli_error($conn)
    );
}


/* ============================================================
   PREPARE EXISTENCE CHECK
   ============================================================ */

$existsStmt = mysqli_prepare(
    $conn,
    "
    SELECT 1
    FROM faculty_subjects
    WHERE faculty_id = ?
      AND subject_id = ?
      AND division_id = ?
    LIMIT 1
    "
);

if (!$existsStmt) {

    mysqli_stmt_close($validateStmt);

    assignmentError(
        'Database Error',
        mysqli_error($conn)
    );
}


/* ============================================================
   PREPARE INSERT
   ============================================================ */

$insertStmt = mysqli_prepare(
    $conn,
    "
    INSERT INTO faculty_subjects
    (
        faculty_id,
        subject_id,
        division_id
    )
    VALUES (?, ?, ?)
    "
);

if (!$insertStmt) {

    mysqli_stmt_close($validateStmt);
    mysqli_stmt_close($existsStmt);

    assignmentError(
        'Database Error',
        mysqli_error($conn)
    );
}


/* ============================================================
   TRANSACTION
   ============================================================ */

mysqli_begin_transaction($conn);

try {

    $inserted = 0;
    $alreadyAssigned = 0;
    $invalid = 0;

    foreach ($cleanAssignments as $assignment) {

        $subject_id =
            (int)$assignment['subject_id'];

        $division_id =
            (int)$assignment['division_id'];


        /* ----------------------------------------------------
           Validate that the subject is actually mapped to
           the selected division.
           ---------------------------------------------------- */

        mysqli_stmt_bind_param(
            $validateStmt,
            'ii',
            $subject_id,
            $division_id
        );

        if (!mysqli_stmt_execute($validateStmt)) {
            throw new Exception(
                mysqli_stmt_error($validateStmt)
            );
        }

        $validationResult =
            mysqli_stmt_get_result($validateStmt);

        if (
            !$validationResult ||
            mysqli_num_rows($validationResult) === 0
        ) {

            $invalid++;
            continue;
        }


        /* ----------------------------------------------------
           Check if this exact faculty + subject + division
           assignment already exists.
           ---------------------------------------------------- */

        mysqli_stmt_bind_param(
            $existsStmt,
            'iii',
            $faculty_id,
            $subject_id,
            $division_id
        );

        if (!mysqli_stmt_execute($existsStmt)) {
            throw new Exception(
                mysqli_stmt_error($existsStmt)
            );
        }

        $existsResult =
            mysqli_stmt_get_result($existsStmt);

        if (
            $existsResult &&
            mysqli_num_rows($existsResult) > 0
        ) {

            $alreadyAssigned++;
            continue;
        }


        /* ----------------------------------------------------
           Insert new assignment.
           ---------------------------------------------------- */

        mysqli_stmt_bind_param(
            $insertStmt,
            'iii',
            $faculty_id,
            $subject_id,
            $division_id
        );

        if (!mysqli_stmt_execute($insertStmt)) {

            throw new Exception(
                mysqli_stmt_error($insertStmt)
            );
        }

        $inserted++;
    }


    mysqli_stmt_close($validateStmt);
    mysqli_stmt_close($existsStmt);
    mysqli_stmt_close($insertStmt);

    mysqli_commit($conn);


    /* ========================================================
       REDIRECT BACK TO SAME FACULTY
       ======================================================== */

    header(
        'Location: /university_timetable/dashboard.php?page=add_faculty_subject'
        . '&faculty_id=' . $faculty_id
        . '&saved=1'
        . '&inserted=' . $inserted
        . '&existing=' . $alreadyAssigned
        . '&invalid=' . $invalid
    );

    exit;


} catch (Throwable $e) {

    mysqli_rollback($conn);

    if ($validateStmt) {
        mysqli_stmt_close($validateStmt);
    }

    if ($existsStmt) {
        mysqli_stmt_close($existsStmt);
    }

    if ($insertStmt) {
        mysqli_stmt_close($insertStmt);
    }

    assignmentError(
        'Assignment Save Failed',
        $e->getMessage()
    );
}
?>
