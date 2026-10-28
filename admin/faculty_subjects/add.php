<?php

/**

 * Faculty → Subject Assignment

 *

 * Behaviour:

 * - A subject can be mapped to multiple divisions.

 * - A faculty member only sees divisions that are NOT already assigned

 *   to that faculty member.

 * - If every division of a subject is already assigned, the subject

 *   disappears from the available list.

 * - The same subject/division can still be assigned to another faculty.

 */



require_once __DIR__ . '/../../config/database.php';



error_reporting(E_ALL);

ini_set('display_errors', '1');



$selectedFacultyId = isset($_GET['faculty_id']) ? (int)$_GET['faculty_id'] : 0;



/* ============================================================

   LOAD ACTIVE FACULTY

   ============================================================ */

$faculty_result = mysqli_query($conn, "

    SELECT faculty_id, name

    FROM faculty

    WHERE status = 'Active'

    ORDER BY name

");



if (!$faculty_result) {

    die('Could not load faculty: ' . htmlspecialchars(mysqli_error($conn)));

}



/* ============================================================

   LOAD AVAILABLE SUBJECTS + DIVISIONS

   ============================================================

   If a faculty is selected, exclude only the subject/division

   combinations already assigned to that faculty.



   This is intentionally division-specific.

   ============================================================ */



$subjects = [];



if ($selectedFacultyId > 0) {



    $sql = "

        SELECT

            s.subject_id,

            s.subject_code,

            s.subject_name,

            d.division_id,

            d.division_name,

            d.year_level,

            d.course_type,

            d.semester_id,

            sem.semester_number

        FROM subjects s

        INNER JOIN (

            /* Include division links from the mapping table and the

               subject's own division_id for older/incomplete records. */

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

        LEFT JOIN semesters sem

            ON sem.semester_id = d.semester_id

        WHERE LOWER(TRIM(COALESCE(d.status, ''))) = 'active'

          AND NOT EXISTS (

              SELECT 1

              FROM faculty_subjects fs

              WHERE fs.faculty_id = ?

                AND fs.subject_id = s.subject_id

                AND fs.division_id = d.division_id

          )

        ORDER BY

            s.subject_name,

            d.semester_id,

            d.year_level,

            d.course_type,

            d.division_name

    ";



    $stmt = mysqli_prepare($conn, $sql);



    if (!$stmt) {

        die('Could not prepare subject query: ' . htmlspecialchars(mysqli_error($conn)));

    }



    mysqli_stmt_bind_param($stmt, 'i', $selectedFacultyId);



    if (!mysqli_stmt_execute($stmt)) {

        die('Could not load available subject divisions: ' . htmlspecialchars(mysqli_stmt_error($stmt)));

    }



    $subject_result = mysqli_stmt_get_result($stmt);



    if (!$subject_result) {

        die('Could not read available subject divisions: ' . htmlspecialchars(mysqli_stmt_error($stmt)));

    }



} else {



    $subject_result = mysqli_query($conn, "

        SELECT

            s.subject_id,

            s.subject_code,

            s.subject_name,

            d.division_id,

            d.division_name,

            d.year_level,

            d.course_type,

            d.semester_id,

            sem.semester_number

        FROM subjects s

        INNER JOIN (

            /* Include division links from the mapping table and the

               subject's own division_id for older/incomplete records. */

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

        LEFT JOIN semesters sem

            ON sem.semester_id = d.semester_id

        WHERE LOWER(TRIM(COALESCE(d.status, ''))) = 'active'

        ORDER BY

            s.subject_name,

            d.semester_id,

            d.year_level,

            d.course_type,

            d.division_name

    ");



    if (!$subject_result) {

        die('Could not load subjects: ' . htmlspecialchars(mysqli_error($conn)));

    }

}



/* ============================================================

   ORGANIZE SUBJECTS

   ============================================================ */



while ($row = mysqli_fetch_assoc($subject_result)) {



    $subjectId = (int)$row['subject_id'];



    if (!isset($subjects[$subjectId])) {

        $subjects[$subjectId] = [

            'subject_id'   => $subjectId,

            'subject_code' => $row['subject_code'],

            'subject_name' => $row['subject_name'],

            'divisions'    => []

        ];

    }



    $subjects[$subjectId]['divisions'][] = [

        'division_id'     => (int)$row['division_id'],

        'division_name'   => $row['division_name'],

        'year_level'      => $row['year_level'],

        'course_type'     => $row['course_type'],

        'semester_id'     => (int)$row['semester_id'],

        'semester_number' => $row['semester_number']

    ];

}



if (isset($stmt)) {

    mysqli_stmt_close($stmt);

}



/* ============================================================

   SELECTED FACULTY NAME

   ============================================================ */



$selectedFacultyName = '';



if ($selectedFacultyId > 0) {



    $nameStmt = mysqli_prepare(

        $conn,

        "SELECT name FROM faculty WHERE faculty_id = ? AND status = 'Active' LIMIT 1"

    );



    if ($nameStmt) {

        mysqli_stmt_bind_param($nameStmt, 'i', $selectedFacultyId);

        mysqli_stmt_execute($nameStmt);

        $nameResult = mysqli_stmt_get_result($nameStmt);



        if ($nameRow = mysqli_fetch_assoc($nameResult)) {

            $selectedFacultyName = $nameRow['name'];

        }



        mysqli_stmt_close($nameStmt);

    }

}





/* Save confirmation values passed back by save.php. */
$showSaveMessage = isset($_GET['saved']) && (string)$_GET['saved'] === '1';
$insertedCount = max(0, (int)($_GET['inserted'] ?? 0));
$existingCount = max(0, (int)($_GET['existing'] ?? 0));
$invalidCount = max(0, (int)($_GET['invalid'] ?? 0));

?>



<div class="container-fluid">



    <!-- =====================================================

         HEADER

         ===================================================== -->



    <div class="d-flex justify-content-between align-items-center mb-4">



        <div>

            <h2 class="mb-1">

                👨‍🏫 Faculty Subject Assignment

            </h2>



            <p class="text-muted mb-0">

                Assign subjects to a faculty member division-by-division.

            </p>

        </div>



        <a

            href="/university_timetable/dashboard.php?page=faculty_subjects"

            class="btn btn-secondary"

        >

            ← Back

        </a>



    </div>





    <!-- =====================================================

         MAIN CARD

         ===================================================== -->



    <div class="card shadow-sm border-0">



        <div class="card-header bg-primary text-white py-3">



            <h4 class="mb-0">

                Assign Subjects to Faculty

            </h4>



        </div>





        <div class="card-body">

            <?php if ($showSaveMessage) { ?>
                <div class="alert alert-success alert-dismissible fade show" role="alert">
                    <strong>Subject mapping saved successfully!</strong>
                    <?php if ($insertedCount > 0) { ?>
                        <?php echo $insertedCount; ?> new subject mapping<?php echo $insertedCount === 1 ? '' : 's'; ?> saved.
                    <?php } else { ?>
                        No new mappings were added.
                        <?php if ($existingCount > 0) { ?>
                            <?php echo $existingCount; ?> selected mapping<?php echo $existingCount === 1 ? ' was' : 's were'; ?> already assigned.
                        <?php } ?>
                    <?php } ?>
                    <?php if ($invalidCount > 0) { ?>
                        <?php echo $invalidCount; ?> invalid selection<?php echo $invalidCount === 1 ? ' was' : 's were'; ?> skipped.
                    <?php } ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            <?php } ?>




            <!-- =================================================

                 FACULTY SELECTOR

                 ================================================= -->



            <div class="mb-4">



                <label class="form-label fw-bold">

                    Faculty

                </label>



                <select

                    id="facultySelector"

                    class="form-select"

                >



                    <option value="">

                        Select Faculty

                    </option>



                    <?php

                    while ($faculty = mysqli_fetch_assoc($faculty_result)) {

                    ?>



                        <option

                            value="<?php echo (int)$faculty['faculty_id']; ?>"

                            <?php

                            echo (

                                $selectedFacultyId === (int)$faculty['faculty_id']

                            )

                                ? 'selected'

                                : '';

                            ?>

                        >

                            <?php echo htmlspecialchars($faculty['name']); ?>

                        </option>



                    <?php } ?>



                </select>



                <?php if ($selectedFacultyId > 0 && $selectedFacultyName !== '') { ?>



                    <div class="alert alert-primary mt-3 mb-0">

                        <strong>

                            Selected Faculty:

                        </strong>



                        <?php echo htmlspecialchars($selectedFacultyName); ?>



                        <br>



                        <small>

                            Already assigned subject/division combinations

                            are automatically removed from this list.

                        </small>

                    </div>



                <?php } else { ?>



                    <small class="text-muted">

                        Select a faculty member to see only the assignments

                        that are still available for that faculty.

                    </small>



                <?php } ?>



            </div>





            <?php if ($selectedFacultyId <= 0) { ?>



                <div class="alert alert-info">

                    <strong>📌 Select Faculty First</strong>

                    <br>

                    Choose a faculty member above. The available

                    subjects and divisions will then be filtered

                    automatically.

                </div>



            <?php } else { ?>





                <!-- =================================================

                     SUBJECT HEADER

                     ================================================= -->



                <div class="d-flex justify-content-end align-items-center mb-3">



                    <?php if (count($subjects) > 0) { ?>



                        <button

                            type="button"

                            class="btn btn-sm btn-outline-primary"

                            id="selectAllSubjects"

                        >

                            Select All Available

                        </button>



                    <?php } ?>



                </div>





                <!-- =================================================

                     ASSIGNMENT FORM

                     ================================================= -->



                <?php if (count($subjects) === 0) { ?>



                    <div class="alert alert-success">



                        <h5 class="mb-2">

                            ✅ All Assignments Completed

                        </h5>



                        <p class="mb-0">

                            This faculty member has already been assigned

                            every available subject/division combination.

                        </p>



                    </div>



                <?php } else { ?>



                    <form

                        action="/university_timetable/admin/faculty_subjects/save.php"

                        method="POST"

                        id="facultySubjectForm"

                    >



                        <input

                            type="hidden"

                            name="faculty_id"

                            value="<?php echo $selectedFacultyId; ?>"

                        >





                        <div

                            class="subject-mapping-list"

                            style="max-height:650px; overflow-y:auto;"

                        >



                            <?php

                            foreach ($subjects as $subject) {



                                $subjectId = (int)$subject['subject_id'];

                                $divisionCount = count($subject['divisions']);

                            ?>



                                <div

                                    class="subject-card border-bottom p-3"

                                    data-subject-card="<?php echo $subjectId; ?>"

                                >



                                    <!-- =================================

                                         SUBJECT HEADER

                                         ================================= -->



                                    <div

                                        class="d-flex justify-content-between align-items-center"

                                    >



                                        <div>



                                            <div class="form-check">



                                                <input

                                                    class="form-check-input subject-check"

                                                    type="checkbox"

                                                    id="subject_<?php echo $subjectId; ?>"

                                                    data-subject="<?php echo $subjectId; ?>"

                                                >



                                                <label

                                                    class="form-check-label fw-bold"

                                                    for="subject_<?php echo $subjectId; ?>"

                                                >



                                                    <?php

                                                    echo htmlspecialchars(

                                                        $subject['subject_code']

                                                    );

                                                    ?>



                                                    -



                                                    <?php

                                                    echo htmlspecialchars(

                                                        $subject['subject_name']

                                                    );

                                                    ?>



                                                </label>



                                            </div>



                                        </div>





                                        <span

                                            class="badge bg-secondary available-count"

                                            data-count-for="<?php echo $subjectId; ?>"

                                        >

                                            <?php echo $divisionCount; ?>

                                            Available

                                        </span>



                                    </div>





                                    <!-- =================================

                                         DIVISIONS

                                         ================================= -->



                                    <div class="row mt-3 ms-1">



                                        <?php

                                        foreach ($subject['divisions'] as $division) {



                                            $divisionId = (int)$division['division_id'];

                                        ?>



                                            <div class="col-md-4 col-lg-3 mb-2">



                                                <div class="form-check">



                                                    <input

                                                        class="form-check-input division-check"

                                                        type="checkbox"

                                                        name="assignments[<?php echo $subjectId; ?>][]"

                                                        value="<?php echo $divisionId; ?>"

                                                        data-subject="<?php echo $subjectId; ?>"

                                                        id="assignment_<?php echo $subjectId; ?>_<?php echo $divisionId; ?>"

                                                    >



                                                    <label

                                                        class="form-check-label"

                                                        for="assignment_<?php echo $subjectId; ?>_<?php echo $divisionId; ?>"

                                                    >



                                                        <strong>

                                                            <?php

                                                            echo htmlspecialchars(

                                                                $division['division_name']

                                                            );

                                                            ?>

                                                        </strong>



                                                        -

                                                        <?php

                                                        echo htmlspecialchars(

                                                            $division['course_type']

                                                        );

                                                        ?>



                                                        <br>



                                                        <small class="text-muted">



                                                            Semester

                                                            <?php

                                                            echo htmlspecialchars(

                                                                $division['semester_number']

                                                            );

                                                            ?>



                                                        </small>



                                                    </label>



                                                </div>



                                            </div>



                                        <?php } ?>



                                    </div>



                                </div>



                            <?php } ?>



                        </div>





                        <!-- =================================================

                             INFORMATION

                             ================================================= -->



                        <div class="alert alert-info mt-3">



                            <strong>💡 How this works</strong>



                            <br><br>



                            Assignments are stored as:



                            <strong>

                                Faculty + Subject + Division

                            </strong>



                            <br><br>



                            Example:



                            <br>



                            DBMS → FYCS



                            <br>



                            After saving, DBMS → FYCS will disappear

                            from this faculty's available list.



                            <br><br>



                            DBMS → FYIT can still remain available

                            until it is assigned separately.



                            <br><br>



                            The same subject/division can still be

                            assigned to another faculty member.



                        </div>





                        <!-- =================================================

                             BUTTONS

                             ================================================= -->



                        <div class="mt-4">



                            <button

                                type="submit"

                                class="btn btn-success"

                                id="saveAssignmentsBtn"

                            >

                                💾 Save Assignments

                            </button>



                            <a

                                href="/university_timetable/dashboard.php?page=faculty_subjects"

                                class="btn btn-secondary"

                            >

                                Cancel

                            </a>



                        </div>



                    </form>



                <?php } ?>



            <?php } ?>



        </div>



    </div>



</div>





<script>

document.addEventListener("DOMContentLoaded", function () {



    /* =========================================================

       FACULTY CHANGE

       ========================================================= */



    const facultySelector =

        document.getElementById("facultySelector");



    if (facultySelector) {



        facultySelector.addEventListener("change", function () {



            const facultyId = this.value;



            if (facultyId === "") {



                window.location.href =

                    "/university_timetable/dashboard.php?page=add_faculty_subject";



                return;

            }



            window.location.href =

                "/university_timetable/dashboard.php?page=add_faculty_subject&faculty_id="

                + encodeURIComponent(facultyId);



        });



    }





    /* =========================================================

       SUBJECT CHECKBOX → ALL ITS DIVISIONS

       ========================================================= */



    const subjectChecks =

        document.querySelectorAll(".subject-check");



    subjectChecks.forEach(function (subjectCheck) {



        subjectCheck.addEventListener("change", function () {



            const subjectId =

                this.getAttribute("data-subject");



            const divisions =

                document.querySelectorAll(

                    '.division-check[data-subject="' +

                    subjectId +

                    '"]'

                );



            divisions.forEach(function (division) {



                division.checked =

                    subjectCheck.checked;



            });



        });



    });





    /* =========================================================

       DIVISION CHECKBOX → UPDATE SUBJECT CHECKBOX

       ========================================================= */



    const divisionChecks =

        document.querySelectorAll(".division-check");



    divisionChecks.forEach(function (divisionCheck) {



        divisionCheck.addEventListener("change", function () {



            const subjectId =

                this.getAttribute("data-subject");



            const subjectCheck =

                document.getElementById(

                    "subject_" + subjectId

                );



            const subjectDivisions =

                document.querySelectorAll(

                    '.division-check[data-subject="' +

                    subjectId +

                    '"]'

                );



            const checkedDivisions =

                document.querySelectorAll(

                    '.division-check[data-subject="' +

                    subjectId +

                    '"]:checked'

                );



            subjectCheck.checked =

                checkedDivisions.length ===

                subjectDivisions.length;



            subjectCheck.indeterminate =

                checkedDivisions.length > 0 &&

                checkedDivisions.length <

                subjectDivisions.length;



        });



    });





    /* =========================================================

       SELECT ALL AVAILABLE

       ========================================================= */



    const selectAll =

        document.getElementById("selectAllSubjects");



    if (selectAll) {



        selectAll.addEventListener("click", function () {



            const allDivisions =

                document.querySelectorAll(

                    ".division-check"

                );



            let allSelected = true;



            allDivisions.forEach(function (checkbox) {



                if (!checkbox.checked) {

                    allSelected = false;

                }



            });



            const newState =

                !allSelected;



            allDivisions.forEach(function (checkbox) {



                checkbox.checked =

                    newState;



            });





            subjectChecks.forEach(function (subjectCheck) {



                subjectCheck.checked =

                    newState;



                subjectCheck.indeterminate =

                    false;



            });





            if (newState) {



                selectAll.innerText =

                    "Unselect All Available";



            } else {



                selectAll.innerText =

                    "Select All Available";



            }



        });



    }





    /* =========================================================

       PREVENT EMPTY SAVE

       ========================================================= */



    const form =

        document.getElementById("facultySubjectForm");



    if (form) {



        form.addEventListener("submit", function (event) {



            const selected =

                document.querySelectorAll(

                    ".division-check:checked"

                );



            if (selected.length === 0) {



                event.preventDefault();



                alert(

                    "Please select at least one subject division."

                );



                return false;

            }



        });



    }



});

</script>
