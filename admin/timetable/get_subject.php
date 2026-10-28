<?php

include("../../includes/database.php");

header("Content-Type: text/html; charset=UTF-8");

$division_id = isset($_GET['division_id'])
    ? intval($_GET['division_id'])
    : 0;

if ($division_id <= 0) {

    echo '
        <div class="no-subject-message">
            Select a timetable column first.
        </div>
    ';

    exit;
}


/* =====================================================
   GET SUBJECTS FOR SELECTED DIVISION
   ===================================================== */

$sql = "
    SELECT
        subject_id,
        subject_code,
        subject_name,
        division_id,
        semester_id,
        lectures_per_week,
        practical_hours

    FROM subjects

    WHERE division_id = $division_id

    ORDER BY subject_name ASC
";

$result = mysqli_query($conn, $sql);


/* =====================================================
   NO SUBJECT FOUND
   ===================================================== */

if (!$result || mysqli_num_rows($result) == 0) {

    echo '
        <div class="no-subject-message">
            No subjects found for this division.
        </div>
    ';

    exit;
}


/* =====================================================
   DISPLAY SUBJECTS
   ===================================================== */

while ($row = mysqli_fetch_assoc($result)) {

    $subject_id   = $row['subject_id'];
    $subject_code = htmlspecialchars($row['subject_code']);
    $subject_name = htmlspecialchars($row['subject_name']);

    $lecture_hours = $row['lectures_per_week'];
    $practical_hours = $row['practical_hours'];

    ?>

    <div class="subject-item"
         draggable="true"

         data-subject-id="<?php echo $subject_id; ?>"

         data-subject-code="<?php echo $subject_code; ?>"

         data-subject-name="<?php echo $subject_name; ?>"

         data-lecture-hours="<?php echo $lecture_hours; ?>"

         data-practical-hours="<?php echo $practical_hours; ?>">

        <div class="subject-code">
            <?php echo $subject_code; ?>
        </div>

        <div class="subject-name">
            <?php echo $subject_name; ?>
        </div>

    </div>

    <?php
}

?>