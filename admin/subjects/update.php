    <?php

    // ============================================================
    // UPDATE SUBJECT
    // ============================================================

    require_once '../../config/database.php';

    error_reporting(E_ALL);
    ini_set('display_errors', 1);


    // ============================================================
    // ONLY POST REQUEST
    // ============================================================

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {

        header(
            "Location: /university_timetable/dashboard.php?page=subjects"
        );

        exit;
    }


    // ============================================================
    // GET FORM DATA
    // ============================================================

    $subject_id = isset($_POST['subject_id'])
        ? (int) $_POST['subject_id']
        : 0;

    $subject_code = trim(
        $_POST['subject_code'] ?? ''
    );

    $subject_name = trim(
        $_POST['subject_name'] ?? ''
    );

    $credits = isset($_POST['credits'])
        ? (int) $_POST['credits']
        : 0;

    $lectures_per_week = isset($_POST['lectures_per_week'])
        ? (int) $_POST['lectures_per_week']
        : 0;

    $practical_hours = isset($_POST['practical_hours'])
        ? (int) $_POST['practical_hours']
        : 0;


    // ============================================================
    // DEPARTMENTS
    // ============================================================

    $department_ids = [];

    if (
        isset($_POST['department_ids'])
        && is_array($_POST['department_ids'])
    ) {

        foreach ($_POST['department_ids'] as $department_id) {

            $department_id = (int) $department_id;

            if ($department_id > 0) {

                $department_ids[] = $department_id;
            }
        }
    }

    $department_ids = array_values(
        array_unique($department_ids)
    );


    // ============================================================
    // DIVISIONS
    // ============================================================

    $division_ids = [];

    if (
        isset($_POST['division_ids'])
        && is_array($_POST['division_ids'])
    ) {

        foreach ($_POST['division_ids'] as $division_id) {

            $division_id = (int) $division_id;

            if ($division_id > 0) {

                $division_ids[] = $division_id;
            }
        }
    }

    $division_ids = array_values(
        array_unique($division_ids)
    );


    // ============================================================
    // DIVISION-LEVEL SCHEDULING SETTINGS
    // ============================================================

    $schedule_division_ids =
        isset($_POST['schedule_division_ids']) &&
        is_array($_POST['schedule_division_ids'])
            ? array_values(
                array_unique(
                    array_map(
                        'intval',
                        $_POST['schedule_division_ids']
                    )
                )
            )
            : [];

    $theory_modes =
        isset($_POST['theory_mode']) &&
        is_array($_POST['theory_mode'])
            ? $_POST['theory_mode']
            : [];

    $theory_lectures =
        isset($_POST['theory_lectures']) &&
        is_array($_POST['theory_lectures'])
            ? $_POST['theory_lectures']
            : [];

    $practical_modes =
        isset($_POST['practical_mode']) &&
        is_array($_POST['practical_mode'])
            ? $_POST['practical_mode']
            : [];

    $practical_hours_division =
        isset($_POST['practical_hours_division']) &&
        is_array($_POST['practical_hours_division'])
            ? $_POST['practical_hours_division']
            : [];


    // ============================================================
    // BASIC VALIDATION
    // ============================================================

    if ($subject_id <= 0) {

        die("
            <div style='font-family:Arial;padding:30px'>
                <h2>❌ Invalid Subject</h2>

                <p>Subject ID is missing.</p>

                <a href='/university_timetable/dashboard.php?page=subjects'>
                    ← Back to Subjects
                </a>
            </div>
        ");
    }


    if ($subject_code === '') {

        die("
            <div style='font-family:Arial;padding:30px'>
                <h2>❌ Subject Code Required</h2>

                <p>Please enter a subject code.</p>

                <a href='javascript:history.back()'>
                    ← Go Back
                </a>
            </div>
        ");
    }


    if ($subject_name === '') {

        die("
            <div style='font-family:Arial;padding:30px'>
                <h2>❌ Subject Name Required</h2>

                <p>Please enter a subject name.</p>

                <a href='javascript:history.back()'>
                    ← Go Back
                </a>
            </div>
        ");
    }


    if (empty($department_ids)) {

        die("
            <div style='font-family:Arial;padding:30px'>
                <h2>❌ Department Required</h2>

                <p>Please select at least one department.</p>

                <a href='javascript:history.back()'>
                    ← Go Back
                </a>
            </div>
        ");
    }


    if (empty($division_ids)) {

        die("
            <div style='font-family:Arial;padding:30px'>
                <h2>❌ Division Required</h2>

                <p>Please select at least one division.</p>

                <a href='javascript:history.back()'>
                    ← Go Back
                </a>
            </div>
        ");
    }


    // ============================================================
    // CHECK SUBJECT EXISTS
    // ============================================================

    $stmt = mysqli_prepare(
        $conn,
        "
        SELECT subject_id
        FROM subjects
        WHERE subject_id = ?
        LIMIT 1
        "
    );

    mysqli_stmt_bind_param(
        $stmt,
        "i",
        $subject_id
    );

    mysqli_stmt_execute($stmt);

    $result = mysqli_stmt_get_result($stmt);

    if (
        !$result ||
        mysqli_num_rows($result) === 0
    ) {

        mysqli_stmt_close($stmt);

        die("
            <div style='font-family:Arial;padding:30px'>
                <h2>❌ Subject Not Found</h2>

                <p>The selected subject does not exist.</p>

                <a href='/university_timetable/dashboard.php?page=subjects'>
                    ← Back to Subjects
                </a>
            </div>
        ");
    }

    mysqli_stmt_close($stmt);


    // ============================================================
    // GET SELECTED DIVISION INFORMATION
    // ============================================================

    $placeholders = implode(
        ',',
        array_fill(
            0,
            count($division_ids),
            '?'
        )
    );

    $types = str_repeat(
        'i',
        count($division_ids)
    );

    $sql = "
        SELECT
            division_id,
            division_name,
            department_id,
            semester_id,
            year_level,
            course_type

        FROM divisions

        WHERE division_id IN ($placeholders)

        AND status = 'Active'

        ORDER BY
            semester_id,
            year_level,
            course_type,
            division_name
    ";


    $stmt = mysqli_prepare(
        $conn,
        $sql
    );

    mysqli_stmt_bind_param(
        $stmt,
        $types,
        ...$division_ids
    );

    mysqli_stmt_execute($stmt);

    $result = mysqli_stmt_get_result($stmt);

    $selected_divisions = [];

    while ($row = mysqli_fetch_assoc($result)) {

        $selected_divisions[] = $row;
    }

    mysqli_stmt_close($stmt);


    // ============================================================
    // VERIFY ALL DIVISIONS EXIST
    // ============================================================

    if (
        count($selected_divisions)
        !== count($division_ids)
    ) {

        die("
            <div style='font-family:Arial;padding:30px'>
                <h2>❌ Invalid Division</h2>

                <p>
                    One or more selected divisions are invalid
                    or inactive.
                </p>

                <a href='javascript:history.back()'>
                    ← Go Back
                </a>
            </div>
        ");
    }


    // ============================================================
    // GET SELECTED SEMESTER IDS
    // ============================================================
    // Build this from the selected divisions before using $semester_ids.
    // This fixes the undefined-variable warning during subject update.

    $semester_ids = [];

    foreach ($selected_divisions as $division) {
        $semester_ids[] = (int) $division['semester_id'];
    }

    $semester_ids = array_values(
        array_unique($semester_ids)
    );


    // ============================================================
    // GET COMMON SEMESTER
    // ============================================================

    $semester_id = $semester_ids[0];


    // ============================================================
    // VERIFY DEPARTMENTS
    // ============================================================

    $valid_department_ids = [];

    $department_result = mysqli_query(
        $conn,
        "
        SELECT department_id
        FROM departments
        WHERE status = 'Active'
        "
    );

    while (
        $row = mysqli_fetch_assoc(
            $department_result
        )
    ) {

        $valid_department_ids[] =
            (int) $row['department_id'];
    }


    foreach ($department_ids as $department_id) {

        if (
            !in_array(
                $department_id,
                $valid_department_ids,
                true
            )
        ) {

            die("
                <div style='font-family:Arial;padding:30px'>
                    <h2>❌ Invalid Department</h2>

                    <p>
                        One of the selected departments
                        is invalid or inactive.
                    </p>

                    <a href='javascript:history.back()'>
                        ← Go Back
                    </a>
                </div>
            ");
        }
    }


    // ============================================================
    // IMPORTANT:
    // Department selection and division selection
    // must agree.
    //
    // Example:
    //
    // CS selected
    // → FYCS / SYCS / TYCS allowed
    //
    // IT selected
    // → FYIT / SYIT / TYIT allowed
    //
    // CS + IT selected
    // → CS + IT divisions allowed
    // ============================================================

    foreach ($selected_divisions as $division) {

        $division_department =
            (int) $division['department_id'];

        if (
            !in_array(
                $division_department,
                $department_ids,
                true
            )
        ) {

            die("
                <div style='font-family:Arial;padding:30px'>

                    <h2 style='color:#dc3545'>
                        ❌ Department / Division Mismatch
                    </h2>

                    <p>
                        The selected division
                        <strong>"
                        . htmlspecialchars(
                            $division['division_name']
                        )
                        . "</strong>
                        does not belong to one of
                        the selected departments.
                    </p>

                    <br>

                    <a href='javascript:history.back()'>
                        ← Go Back
                    </a>

                </div>
            ");
        }
    }


    $practical_lab_modes = isset($_POST['practical_lab_mode']) && is_array($_POST['practical_lab_mode']) ? $_POST['practical_lab_mode'] : [];
$fixed_lab_ids = isset($_POST['fixed_lab_id']) && is_array($_POST['fixed_lab_id']) ? $_POST['fixed_lab_id'] : [];

// ============================================================
    // VALIDATE DIVISION-LEVEL SCHEDULING SETTINGS
    // ============================================================

    if (count($schedule_division_ids) !== count($division_ids)) {

        die("
            <div style='font-family:Arial;padding:30px'>
                <h2 style='color:#dc3545'>❌ Scheduling Settings Missing</h2>
                <p>Please configure scheduling requirements for every selected division.</p>
                <a href='javascript:history.back()'>← Go Back</a>
            </div>
        ");

    }


    foreach ($division_ids as $divisionId) {

        if (!in_array($divisionId, $schedule_division_ids, true)) {

            die("
                <div style='font-family:Arial;padding:30px'>
                    <h2 style='color:#dc3545'>❌ Scheduling Settings Missing</h2>
                    <p>A selected division does not have scheduling settings.</p>
                    <a href='javascript:history.back()'>← Go Back</a>
                </div>
            ");

        }


        $theoryMode =
            $theory_modes[$divisionId] ?? 'automatic';

        if (!in_array($theoryMode, ['automatic', 'fixed'], true)) {

            die("
                <div style='font-family:Arial;padding:30px'>
                    <h2 style='color:#dc3545'>❌ Invalid Theory Mode</h2>
                    <p>Invalid theory mode for division ID $divisionId.</p>
                    <a href='javascript:history.back()'>← Go Back</a>
                </div>
            ");

        }


        if ($theoryMode === 'fixed') {

            $value =
                isset($theory_lectures[$divisionId])
                    ? (int)$theory_lectures[$divisionId]
                    : 0;

            if ($value < 1) {

                die("
                    <div style='font-family:Arial;padding:30px'>
                        <h2 style='color:#dc3545'>❌ Invalid Theory Lectures</h2>
                        <p>Fixed theory requires at least 1 lecture per week.</p>
                        <a href='javascript:history.back()'>← Go Back</a>
                    </div>
                ");

            }

        }


        $practicalMode =
            $practical_modes[$divisionId] ?? 'none';

        if (!in_array($practicalMode, ['none', 'automatic', 'fixed'], true)) {

            die("
                <div style='font-family:Arial;padding:30px'>
                    <h2 style='color:#dc3545'>❌ Invalid Practical Mode</h2>
                    <p>Invalid practical mode for division ID $divisionId.</p>
                    <a href='javascript:history.back()'>← Go Back</a>
                </div>
            ");

        }


        if ($practicalMode === 'fixed') {

            $value =
                isset($practical_hours_division[$divisionId])
                    ? (int)$practical_hours_division[$divisionId]
                    : 0;

            if ($value < 1) {

                die("
                    <div style='font-family:Arial;padding:30px'>
                        <h2 style='color:#dc3545'>❌ Invalid Practical Hours</h2>
                        <p>Fixed practical requires at least 1 hour.</p>
                        <a href='javascript:history.back()'>← Go Back</a>
                    </div>
                ");

            }

        }

    }


    // ============================================================
    // BEGIN TRANSACTION
    // ============================================================

    mysqli_begin_transaction($conn);

    try {


        // ========================================================
        // UPDATE MAIN SUBJECT
        // ========================================================

        $stmt = mysqli_prepare(
            $conn,
            "
            UPDATE subjects

            SET
                subject_code = ?,
                subject_name = ?,
                department_id = ?,
                semester_id = ?,
                credits = ?,
                lectures_per_week = ?,
                practical_hours = ?

            WHERE subject_id = ?
            "
        );


        /*
        * subjects.department_id
        *
        * If the subject is taught by both CS and IT,
        * the mapping tables contain both departments.
        *
        * We keep the first selected department here
        * for backward compatibility.
        */

        $main_department_id =
            $department_ids[0];


        mysqli_stmt_bind_param(
            $stmt,
            "ssiiiiii",
            $subject_code,
            $subject_name,
            $main_department_id,
            $semester_id,
            $credits,
            $lectures_per_week,
            $practical_hours,
            $subject_id
        );


        if (
            !mysqli_stmt_execute($stmt)
        ) {

            throw new Exception(
                mysqli_stmt_error($stmt)
            );
        }


        mysqli_stmt_close($stmt);


        // ========================================================
        // DELETE OLD DEPARTMENT MAPPINGS
        // ========================================================

        $stmt = mysqli_prepare(
            $conn,
            "
            DELETE FROM subject_departments
            WHERE subject_id = ?
            "
        );


        mysqli_stmt_bind_param(
            $stmt,
            "i",
            $subject_id
        );


        if (
            !mysqli_stmt_execute($stmt)
        ) {

            throw new Exception(
                mysqli_stmt_error($stmt)
            );
        }


        mysqli_stmt_close($stmt);


        // ========================================================
        // INSERT NEW DEPARTMENT MAPPINGS
        // ========================================================

        $stmt = mysqli_prepare(
            $conn,
            "
            INSERT INTO subject_departments
            (
                subject_id,
                department_id
            )

            VALUES
            (
                ?,
                ?
            )
            "
        );


        foreach (
            $department_ids
            as $department_id
        ) {

            mysqli_stmt_bind_param(
                $stmt,
                "ii",
                $subject_id,
                $department_id
            );


            if (
                !mysqli_stmt_execute($stmt)
            ) {

                throw new Exception(
                    mysqli_stmt_error($stmt)
                );
            }
        }


        mysqli_stmt_close($stmt);


        // ========================================================
        // DELETE OLD DIVISION MAPPINGS
        // ========================================================

        $stmt = mysqli_prepare(
            $conn,
            "
            DELETE FROM subject_divisions
            WHERE subject_id = ?
            "
        );


        mysqli_stmt_bind_param(
            $stmt,
            "i",
            $subject_id
        );


        if (
            !mysqli_stmt_execute($stmt)
        ) {

            throw new Exception(
                mysqli_stmt_error($stmt)
            );
        }


        mysqli_stmt_close($stmt);


        // ========================================================
        // INSERT NEW DIVISION MAPPINGS
        // ========================================================

        $stmt = mysqli_prepare(
            $conn,
            "
            INSERT INTO subject_divisions
            (
                subject_id,
                division_id
            )

            VALUES
            (
                ?,
                ?
            )
            "
        );


        foreach (
            $division_ids
            as $division_id
        ) {

            mysqli_stmt_bind_param(
                $stmt,
                "ii",
                $subject_id,
                $division_id
            );


            if (
                !mysqli_stmt_execute($stmt)
            ) {

                throw new Exception(
                    mysqli_stmt_error($stmt)
                );
            }
        }


        mysqli_stmt_close($stmt);


        // ========================================================
        // UPDATE BACKWARD-COMPATIBILITY division_id
        // ========================================================

        /*
        * Keep the first division in subjects.division_id
        * because older parts of the project may still use it.
        */

        $first_division_id =
            $division_ids[0];


        $stmt = mysqli_prepare(
            $conn,
            "
            UPDATE subjects

            SET division_id = ?

            WHERE subject_id = ?
            "
        );


        mysqli_stmt_bind_param(
            $stmt,
            "ii",
            $first_division_id,
            $subject_id
        );


        if (
            !mysqli_stmt_execute($stmt)
        ) {

            throw new Exception(
                mysqli_stmt_error($stmt)
            );
        }


        mysqli_stmt_close($stmt);




        // ========================================================
        // DELETE OLD DIVISION-LEVEL SCHEDULING SETTINGS
        // ========================================================

        $stmt = mysqli_prepare(
            $conn,
            "
            DELETE FROM subject_division_settings
            WHERE subject_id = ?
            "
        );

        if (!$stmt) {
            throw new Exception(mysqli_error($conn));
        }

        mysqli_stmt_bind_param(
            $stmt,
            "i",
            $subject_id
        );

        if (!mysqli_stmt_execute($stmt)) {
            throw new Exception(mysqli_stmt_error($stmt));
        }

        mysqli_stmt_close($stmt);

        // ========================================================
        // INSERT NEW DIVISION-LEVEL SCHEDULING SETTINGS
        // ========================================================

        $stmt = mysqli_prepare(
            $conn,
            "
            INSERT INTO subject_division_settings
            (subject_id, division_id, theory_mode, theory_lectures_per_week, practical_mode, practical_hours, practical_lab_mode, fixed_lab_id)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            "
        );
        if (!$stmt) throw new Exception(mysqli_error($conn));

        foreach ($division_ids as $divisionId) {
            $theoryMode = $theory_modes[$divisionId] ?? 'automatic';
            if (!in_array($theoryMode, ['automatic','fixed'], true)) $theoryMode = 'automatic';
            $theoryValue = $theoryMode === 'fixed' ? (int)($theory_lectures[$divisionId] ?? 0) : null;
            if ($theoryMode === 'fixed' && $theoryValue <= 0) throw new Exception('Theory lectures per week must be greater than zero.');

            $practicalMode = $practical_modes[$divisionId] ?? 'none';
            if (!in_array($practicalMode, ['none','automatic','fixed'], true)) $practicalMode = 'none';
            $practicalValue = $practicalMode === 'fixed' ? (int)($practical_hours_division[$divisionId] ?? 0) : null;
            if ($practicalMode === 'fixed' && $practicalValue <= 0) throw new Exception('Practical hours must be greater than zero.');

            $labMode = $practical_lab_modes[$divisionId] ?? 'automatic';
            if (!in_array($labMode, ['automatic','fixed'], true)) $labMode = 'automatic';
            $fixedLabId = null;
            if ($practicalMode !== 'fixed') $labMode = 'automatic';
            if ($labMode === 'fixed') {
                $fixedLabId = (int)($fixed_lab_ids[$divisionId] ?? 0);
                if ($fixedLabId <= 0) throw new Exception('Please select a fixed laboratory.');
                $labCheck = mysqli_prepare($conn, "SELECT lab_id FROM laboratories WHERE lab_id = ? AND status = 'Active' LIMIT 1");
                if (!$labCheck) throw new Exception(mysqli_error($conn));
                mysqli_stmt_bind_param($labCheck, 'i', $fixedLabId);
                mysqli_stmt_execute($labCheck);
                $labResult = mysqli_stmt_get_result($labCheck);
                $exists = $labResult && mysqli_num_rows($labResult) > 0;
                mysqli_stmt_close($labCheck);
                if (!$exists) throw new Exception('Selected fixed laboratory is not active or does not exist.');
            }

            mysqli_stmt_bind_param($stmt, 'iisisisi', $subject_id, $divisionId, $theoryMode, $theoryValue, $practicalMode, $practicalValue, $labMode, $fixedLabId);
            if (!mysqli_stmt_execute($stmt)) throw new Exception(mysqli_stmt_error($stmt));
        }

        mysqli_stmt_close($stmt);

        // ========================================================
        // COMMIT
        // ========================================================

        mysqli_commit($conn);


        // ========================================================
        // SUCCESS
        // ========================================================

        header(
            "Location: /university_timetable/dashboard.php?page=subjects&updated=1"
        );

        exit;


    } catch (Exception $e) {


        // ========================================================
        // ROLLBACK
        // ========================================================

        mysqli_rollback($conn);


        die("
            <div style='font-family:Arial;padding:30px'>

                <h2 style='color:#dc3545'>
                    ❌ Subject Update Failed
                </h2>

                <p>
                    "
                    . htmlspecialchars(
                        $e->getMessage()
                    )
                    . "
                </p>

                <br>

                <a href='javascript:history.back()'>
                    ← Go Back
                </a>

            </div>
        ");
    }

    ?>