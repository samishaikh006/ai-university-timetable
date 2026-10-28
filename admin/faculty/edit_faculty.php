<?php

// =====================================================
// GET FACULTY ID
// =====================================================

$id = intval($_GET['id'] ?? 0);

if ($id <= 0) {
    die("❌ Invalid Faculty ID.");
}


// =====================================================
// GET FACULTY
// =====================================================

$faculty = mysqli_query(
    $conn,
    "
    SELECT *
    FROM faculty
    WHERE faculty_id='$id'
    LIMIT 1
    "
);

if (!$faculty || mysqli_num_rows($faculty) == 0) {
    die("❌ Faculty not found.");
}

$row = mysqli_fetch_assoc($faculty);


// =====================================================
// GET ALL ACTIVE DEPARTMENTS
// =====================================================

$departments = mysqli_query(
    $conn,
    "
    SELECT department_id, department_name
    FROM departments
    WHERE status='Active'
    ORDER BY department_name
    "
);


// =====================================================
// GET ASSIGNED DEPARTMENTS
// =====================================================

$assigned_departments = [];

$assigned_result = mysqli_query(
    $conn,
    "
    SELECT department_id
    FROM faculty_departments
    WHERE faculty_id='$id'
    "
);

if ($assigned_result) {

    while ($assigned = mysqli_fetch_assoc($assigned_result)) {

        $assigned_departments[] =
            intval($assigned['department_id']);
    }
}


// =====================================================
// BACKWARD COMPATIBILITY
// =====================================================

// If the faculty was created before the
// multiple-department system was added,
// use the old department_id.

if (
    empty($assigned_departments)
    &&
    !empty($row['department_id'])
) {

    $assigned_departments[] =
        intval($row['department_id']);
}

?>


<div class="container-fluid">

    <div class="card shadow">

        <!-- =================================================
             HEADER
        ================================================== -->

        <div class="card-header bg-warning text-dark">

            <h3>
                ✏️ Edit Faculty
            </h3>

        </div>


        <div class="card-body">

            <form
                action="/university_timetable/admin/faculty/update_faculty.php"
                method="POST"
            >

                <!-- FACULTY ID -->

                <input
                    type="hidden"
                    name="faculty_id"
                    value="<?php echo $row['faculty_id']; ?>"
                >


                <div class="row">


                    <!-- =================================================
                         NAME
                    ================================================== -->

                    <div class="col-md-6 mb-3">

                        <label class="form-label">
                            Name
                        </label>

                        <input
                            type="text"
                            name="name"
                            class="form-control"
                            value="<?php
                                echo htmlspecialchars(
                                    $row['name']
                                );
                            ?>"
                            required
                        >

                    </div>


                    <!-- =================================================
                         EMAIL
                    ================================================== -->

                    <div class="col-md-6 mb-3">

                        <label class="form-label">
                            Email
                        </label>

                        <input
                            type="email"
                            name="email"
                            class="form-control"
                            value="<?php
                                echo htmlspecialchars(
                                    $row['email']
                                );
                            ?>"
                            required
                        >

                    </div>


                    <!-- =================================================
                         PHONE
                    ================================================== -->

                    <div class="col-md-6 mb-3">

                        <label class="form-label">
                            Phone
                        </label>

                        <input
                            type="text"
                            name="phone"
                            class="form-control"
                            value="<?php
                                echo htmlspecialchars(
                                    $row['phone'] ?? ''
                                );
                            ?>"
                        >

                    </div>


                    <!-- =================================================
                         DEPARTMENTS
                    ================================================== -->

                    <div class="col-md-6 mb-3">

                        <label class="form-label">
                            Departments
                        </label>

                        <div
                            class="border rounded p-3 bg-light"
                            style="max-height: 180px; overflow-y: auto;"
                        >

                            <?php

                            if (
                                $departments &&
                                mysqli_num_rows($departments) > 0
                            ) {

                                while (
                                    $dept =
                                    mysqli_fetch_assoc($departments)
                                ) {

                                    $dept_id =
                                        intval(
                                            $dept['department_id']
                                        );

                                    $checked =
                                        in_array(
                                            $dept_id,
                                            $assigned_departments
                                        )
                                        ? 'checked'
                                        : '';

                            ?>

                                    <div class="form-check mb-2">

                                        <input
                                            class="form-check-input"
                                            type="checkbox"
                                            name="department_ids[]"
                                            value="<?php echo $dept_id; ?>"
                                            id="dept_<?php echo $dept_id; ?>"
                                            <?php echo $checked; ?>
                                        >

                                        <label
                                            class="form-check-label"
                                            for="dept_<?php echo $dept_id; ?>"
                                        >

                                            <?php
                                            echo htmlspecialchars(
                                                $dept['department_name']
                                            );
                                            ?>

                                        </label>

                                    </div>

                            <?php

                                }

                            } else {

                                echo '<span class="text-muted">
                                    No active departments found.
                                </span>';

                            }

                            ?>

                        </div>

                        <small class="text-muted">
                            Select all departments where this faculty teaches.
                        </small>

                    </div>


                    <!-- =================================================
                         QUALIFICATION
                    ================================================== -->

                    <div class="col-md-6 mb-3">

                        <label class="form-label">
                            Qualification
                        </label>

                        <input
                            type="text"
                            name="qualification"
                            class="form-control"
                            value="<?php
                                echo htmlspecialchars(
                                    $row['qualification'] ?? ''
                                );
                            ?>"
                        >

                    </div>


                    <!-- =================================================
                         MAXIMUM LECTURES PER DAY
                    ================================================== -->

                    <div class="col-md-6 mb-3">

                        <label class="form-label">
                            Maximum Lectures Per Day
                        </label>

                        <input
                            type="number"
                            name="max_lectures_per_day"
                            class="form-control"
                            min="1"
                            value="<?php
                                echo htmlspecialchars(
                                    $row['max_lectures_per_day'] ?? ''
                                );
                            ?>"
                        >

                    </div>


                    <!-- =================================================
                         STATUS
                    ================================================== -->

                    <div class="col-md-6 mb-3">

                        <label class="form-label">
                            Status
                        </label>

                        <select
                            name="status"
                            class="form-control"
                        >

                            <option
                                value="Active"
                                <?php
                                if (
                                    $row['status'] == 'Active'
                                ) {
                                    echo 'selected';
                                }
                                ?>
                            >
                                Active
                            </option>

                            <option
                                value="Inactive"
                                <?php
                                if (
                                    $row['status'] == 'Inactive'
                                ) {
                                    echo 'selected';
                                }
                                ?>
                            >
                                Inactive
                            </option>

                        </select>

                    </div>


                    <!-- =================================================
                         ROLE
                    ================================================== -->

                    <div class="col-md-6 mb-3">

                        <label class="form-label">
                            Role
                        </label>

                        <input
                            type="text"
                            name="role"
                            class="form-control"
                            placeholder="Enter faculty role"
                            value="<?php
                                echo htmlspecialchars(
                                    $row['role'] ?? ''
                                );
                            ?>"
                        >

                    </div>


                </div>


                <!-- =================================================
                     BUTTONS
                ================================================== -->

                <button
                    type="submit"
                    class="btn btn-success"
                >

                    💾 Update Faculty

                </button>


                <a
                    href="/university_timetable/dashboard.php?page=faculty"
                    class="btn btn-secondary"
                >

                    Cancel

                </a>


            </form>

        </div>

    </div>

</div>