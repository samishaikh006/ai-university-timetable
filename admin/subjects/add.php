<?php

include __DIR__ . '/../../config/database.php';


// =====================================
// Get Departments
// =====================================

$departments = mysqli_query($conn, "
    SELECT
        department_id,
        department_name
    FROM departments
    WHERE status='Active'
    ORDER BY department_name
");


// =====================================
// Get Divisions
// =====================================

$divisions = mysqli_query($conn, "
    SELECT
        division_id,
        division_name,
        department_id,
        year_level,
        course_type,
        semester_id
    FROM divisions
    WHERE status='Active'
    ORDER BY
        semester_id,
        year_level,
        course_type,
        division_name
");


// =====================================
// Active Laboratories for Fixed Lab
// =====================================
$laboratories = [];
$labResult = mysqli_query($conn, "
    SELECT lab_id, lab_no, lab_name, capacity, computers
    FROM laboratories
    WHERE status='Active'
    ORDER BY lab_no, lab_name
");
if ($labResult) {
    while ($lab = mysqli_fetch_assoc($labResult)) {
        $laboratories[] = $lab;
    }
}

?>

<div class="container-fluid">

    <div class="card shadow">

        <!-- ================================= -->
        <!-- Header -->
        <!-- ================================= -->

        <div class="card-header bg-primary text-white">

            <h3>📚 Add Subject</h3>

        </div>


        <div class="card-body">

            <form
                action="/university_timetable/admin/subjects/save.php"
                method="POST"
            >


                <!-- ================================= -->
                <!-- Subject Code + Name -->
                <!-- ================================= -->

                <div class="row">

                    <div class="col-md-6 mb-3">

                        <label class="form-label">
                            Subject Code
                        </label>

                        <input
                            type="text"
                            name="subject_code"
                            class="form-control"
                            placeholder="Example: CS101"
                            required
                        >

                    </div>


                    <div class="col-md-6 mb-3">

                        <label class="form-label">
                            Subject Name
                        </label>

                        <input
                            type="text"
                            name="subject_name"
                            class="form-control"
                            placeholder="Example: DBMS"
                            required
                        >

                    </div>

                </div>


                <!-- ================================= -->
                <!-- Departments -->
                <!-- ================================= -->

                <div class="mb-4">

                    <label class="form-label fw-bold">
                        Departments
                    </label>

                    <div
                        class="border rounded p-3 bg-light"
                        style="max-height:180px; overflow-y:auto;"
                    >

                        <?php while (
                            $d = mysqli_fetch_assoc($departments)
                        ) { ?>

                            <div class="form-check mb-2">

                                <input
                                    class="form-check-input department-check"
                                    type="checkbox"
                                    name="department_ids[]"
                                    value="<?php
                                        echo $d['department_id'];
                                    ?>"
                                    id="department_<?php
                                        echo $d['department_id'];
                                    ?>"
                                >

                                <label
                                    class="form-check-label"
                                    for="department_<?php
                                        echo $d['department_id'];
                                    ?>"
                                >

                                    <?php
                                    echo htmlspecialchars(
                                        $d['department_name']
                                    );
                                    ?>

                                </label>

                            </div>

                        <?php } ?>

                    </div>

                    <small class="text-muted">

                        Select all departments where this subject is taught.

                        <br>

                        Example:
                        <b>Computer Science + Information Technology</b>

                    </small>

                </div>


                <!-- ================================= -->
                <!-- Divisions -->
                <!-- ================================= -->

                <div class="mb-4">

                    <label class="form-label fw-bold">
                        Divisions
                    </label>


                    <div
                        id="divisionContainer"
                        class="border rounded p-3 bg-light"
                        style="max-height:260px; overflow-y:auto;"
                    >

                        <?php while (
                            $div = mysqli_fetch_assoc($divisions)
                        ) { ?>

                            <div
                                class="form-check mb-2 division-item"
                                data-department="<?php
                                    echo $div['department_id'];
                                ?>"
                                data-semester="<?php
                                    echo $div['semester_id'];
                                ?>"
                            >

                                <input
                                    class="form-check-input division-check"
                                    type="checkbox"
                                    name="division_ids[]"
                                    value="<?php
                                        echo $div['division_id'];
                                    ?>"
                                    id="division_<?php
                                        echo $div['division_id'];
                                    ?>"
                                    data-department="<?php
                                        echo $div['department_id'];
                                    ?>"
                                    data-semester="<?php
                                        echo $div['semester_id'];
                                    ?>"
                                >


                                <label
                                    class="form-check-label"
                                    for="division_<?php
                                        echo $div['division_id'];
                                    ?>"
                                >

                                    <strong>
                                        <?php
                                        echo htmlspecialchars(
                                            $div['division_name']
                                        );
                                        ?>
                                    </strong>

                                    -

                                    <?php
                                    echo htmlspecialchars(
                                        $div['course_type']
                                    );
                                    ?>

                                    <span class="text-muted">

                                        (Semester
                                        <?php
                                        echo htmlspecialchars(
                                            $div['semester_id']
                                        );
                                        ?>)

                                    </span>

                                </label>

                            </div>

                        <?php } ?>

                    </div>


                    <small class="text-muted">

                        Select all divisions where this subject is taught.

                        <br>

                        Examples:

                        <b>FYCS + FYIT</b>
                        or <b>SYCS + SYIT</b>
                        or <b>TYCS + TYIT</b>
                        <br>
                        Cross-semester mapping is also allowed, e.g.
                        <b>SYCS + TYIT</b>.

                    </small>

                </div>


                <!-- ================================= -->
                <!-- Selected Semester -->
                <!-- ================================= -->

                <div class="mb-4">

                    <label class="form-label fw-bold">
                        Subject Semester
                    </label>

                    <input
                        type="text"
                        id="subject_semester_display"
                        class="form-control"
                        readonly
                        placeholder="Select divisions"
                    >

                    <small class="text-muted">

                        Semesters are automatically determined from
                        the selected divisions. A subject can be assigned
                        to divisions from different semesters.

                    </small>

                </div>


                <!-- ================================= -->
                <!-- Scheduling Requirements -->
                <!-- ================================= -->

                <div class="card border-0 shadow-sm mb-4">

                    <div class="card-header bg-light">
                        <h5 class="mb-0">⚙️ Scheduling Requirements</h5>
                    </div>

                    <div class="card-body">

                        <div class="row">

                            <div class="col-md-4 mb-3">

                                <label class="form-label fw-bold">
                                    Credits
                                </label>

                                <input
                                    type="number"
                                    name="credits"
                                    class="form-control"
                                    min="1"
                                    value="2"
                                    required
                                >

                            </div>

                        </div>

                        <!-- Legacy values. Division-level settings are authoritative. -->
                        <input type="hidden" name="lectures_per_week" value="0">
                        <input type="hidden" name="practical_hours" value="0">

                        <h6 class="fw-bold mt-2">
                            📅 Scheduling for Selected Divisions
                        </h6>

                        <p class="text-muted small">
                            Configure theory and practical requirements separately
                            for every selected division.
                        </p>

                        <div id="divisionSchedulingContainer">

                            <div class="alert alert-info mb-0">
                                Select one or more divisions above to configure
                                their scheduling requirements.
                            </div>

                        </div>

                    </div>

                </div>

                <!-- ================================= -->
                <!-- Information -->
                <!-- ================================= -->

                <div class="alert alert-info">

                    <b>💡 Subject Assignment</b>

                    <br><br>

                    You can assign the same subject to multiple
                    departments and divisions.

                    <br><br>

                    <b>Example 1:</b>

                    DBMS → Computer Science + Information Technology

                    <br>

                    Divisions → FYCS + FYIT

                    <br><br>

                    <b>Example 2:</b>

                    DBMS → Computer Science + Information Technology

                    <br>

                    Divisions → SYCS + SYIT

                    <br><br>

                    <b>Example 3:</b>

                    DBMS → Computer Science + Information Technology

                    <br>

                    Divisions → TYCS + TYIT

                </div>


                <!-- ================================= -->
                <!-- Buttons -->
                <!-- ================================= -->

                <button
                    type="submit"
                    class="btn btn-success"
                >

                    💾 Save Subject

                </button>


                <a
                    href="/university_timetable/dashboard.php?page=subjects"
                    class="btn btn-secondary"
                >

                    Cancel

                </a>

            </form>

        </div>

    </div>

</div>


<!-- ===================================== -->
<!-- JavaScript -->
<!-- ===================================== -->

<script>

document.addEventListener(
    "DOMContentLoaded",
    function()
    {

        const departmentChecks =
            document.querySelectorAll(
                ".department-check"
            );

        const divisionItems =
            document.querySelectorAll(
                ".division-item"
            );

        const divisionChecks =
            document.querySelectorAll(
                ".division-check"
            );

        const semesterDisplay =
            document.getElementById(
                "subject_semester_display"
            );


        // =====================================
        // Get Selected Departments
        // =====================================

        function getSelectedDepartments()
        {

            const selected = [];

            departmentChecks.forEach(
                function(check)
                {

                    if (check.checked)
                    {

                        selected.push(
                            check.value
                        );

                    }

                }
            );

            return selected;

        }


        // =====================================
        // Filter Divisions
        // =====================================

        function filterDivisions()
        {

            const selectedDepartments =
                getSelectedDepartments();


            divisionItems.forEach(
                function(item)
                {

                    const departmentId =
                        item.getAttribute(
                            "data-department"
                        );


                    if (
                        selectedDepartments.includes(
                            departmentId
                        )
                    )
                    {

                        item.style.display = "";

                    }
                    else
                    {

                        item.style.display = "none";


                        // Uncheck hidden division

                        const checkbox =
                            item.querySelector(
                                ".division-check"
                            );

                        checkbox.checked = false;

                    }

                }
            );


            updateSemester();

        }


        // =====================================
        // Update Semester
        // =====================================

        function updateSemester()
        {

            const selectedSemesters = [];


            divisionChecks.forEach(
                function(check)
                {

                    if (check.checked)
                    {

                        const semester =
                            check.getAttribute(
                                "data-semester"
                            );

                        if (
                            !selectedSemesters.includes(
                                semester
                            )
                        )
                        {

                            selectedSemesters.push(
                                semester
                            );

                        }

                    }

                }
            );


            if (selectedSemesters.length === 0)
            {

                semesterDisplay.value =
                    "";

                semesterDisplay.placeholder =
                    "Select divisions";

                return;

            }


            // Subject must be in one semester

            if (selectedSemesters.length > 1)
            {

                semesterDisplay.value =
                    "⚠️ Multiple semesters selected";

                semesterDisplay.classList.add(
                    "is-invalid"
                );

            }
            else
            {

                semesterDisplay.value =
                    "Semester " +
                    selectedSemesters[0];

                semesterDisplay.classList.remove(
                    "is-invalid"
                );

            }

        }


        // =====================================
        // Department Change
        // =====================================

        departmentChecks.forEach(
            function(check)
            {

                check.addEventListener(
                    "change",
                    function()
                    {

                        filterDivisions();

                    }
                );

            }
        );


        // =====================================
        // Division Change
        // =====================================

        divisionChecks.forEach(
            function(check)
            {

                check.addEventListener(
                    "change",
                    function()
                    {

                        updateSemester();

                    }
                );

            }
        );


        // =====================================
        // Initial State
        // =====================================

        filterDivisions();

    }
);

// ============================================================
// DIVISION SCHEDULING SETTINGS
// ============================================================

function buildDivisionScheduling() {

    const container =
        document.getElementById(
            "divisionSchedulingContainer"
        );

    const selected =
        document.querySelectorAll(
            ".division-check:checked"
        );

    if (!selected.length) {

        container.innerHTML = `
            <div class="alert alert-info">
                Select one or more divisions above to configure
                their scheduling requirements.
            </div>
        `;

        return;
    }


    let html = `

        <table class="table table-bordered align-middle">

            <thead class="table-dark">

                <tr>

                    <th>
                        Division
                    </th>

                    <th>
                        Theory Mode
                    </th>

                    <th>
                        Lectures / Week
                    </th>

                    <th>
                        Practical
                    </th>

                    <th>
                        Practical Hours
                    </th>

                    <th>
                        Practical Lab
                    </th>

                    <th>
                        Fixed Lab
                    </th>

                </tr>

            </thead>

            <tbody>
    `;


    selected.forEach(function(check) {

        const divisionId =
            check.value;

        const label =
            document.querySelector(
                'label[for="' +
                check.id +
                '"]'
            );


        const divisionName =
            label
                ? label.innerText.trim()
                : "Division " + divisionId;


        html += `

            <tr>

                <td>
                    <strong>
                        ${divisionName}
                    </strong>

                    <input
                        type="hidden"
                        name="schedule_division_ids[]"
                        value="${divisionId}"
                    >
                </td>


                <td>

                    <select
                        class="form-select theory-mode"
                        name="theory_mode[${divisionId}]"
                        data-division="${divisionId}"
                    >

                        <option value="automatic">
                            🤖 Automatic
                        </option>

                        <option value="fixed">
                            🔢 Fixed
                        </option>

                    </select>

                </td>


                <td>

                    <input
                        type="number"
                        class="form-control theory-hours"
                        name="theory_lectures[${divisionId}]"
                        data-division="${divisionId}"
                        min="1"
                        placeholder="AI decides"
                        disabled
                    >

                </td>


                <td>

                    <select
                        class="form-select practical-mode"
                        name="practical_mode[${divisionId}]"
                        data-division="${divisionId}"
                    >

                        <option value="none">
                            ❌ None
                        </option>

                        <option value="automatic">
                            🤖 Automatic
                        </option>

                        <option value="fixed">
                            🔢 Fixed
                        </option>

                    </select>

                </td>


                <td>

                    <input
                        type="number"
                        class="form-control practical-hours"
                        name="practical_hours_division[${divisionId}]"
                        data-division="${divisionId}"
                        min="1"
                        placeholder="Not required"
                        disabled
                    >

                </td>

                <td>
                    <select
                        class="form-select practical-lab-mode"
                        name="practical_lab_mode[${divisionId}]"
                        data-division="${divisionId}"
                        disabled
                    >
                        <option value="automatic">🤖 Automatic</option>
                        <option value="fixed">🔒 Fixed Lab</option>
                    </select>
                </td>

                <td>
                    <select
                        class="form-select fixed-lab-id"
                        name="fixed_lab_id[${divisionId}]"
                        data-division="${divisionId}"
                        disabled
                    >
                        <option value="">Select Lab</option>
                        <?php foreach ($laboratories as $lab) { ?>
                            <option value="<?php echo (int)$lab['lab_id']; ?>">
                                <?php echo htmlspecialchars((string)$lab['lab_no'] . ' - ' . (string)($lab['lab_name'] ?? '')); ?>
                            </option>
                        <?php } ?>
                    </select>
                </td>

            </tr>

        `;

    });


    html += `

            </tbody>

        </table>

        <div class="alert alert-warning small mb-0">

            <strong>💡 How it works:</strong>

            <br>

            <b>Automatic Theory:</b>
            AI decides how to distribute theory sessions.

            <br>

            <b>Fixed Theory:</b>
            You specify the exact lectures per week.

            <br>

            <b>None:</b>
            No practical is generated.

            <br>

            <b>Automatic Practical:</b>
            AI decides suitable practical sessions.

            <br>

            <b>Fixed Practical:</b>
            You specify practical hours.

        </div>

    `;


    container.innerHTML = html;


    // Theory mode controls

    container
        .querySelectorAll(".theory-mode")
        .forEach(function(select) {

            select.addEventListener(
                "change",
                function() {

                    const id =
                        this.dataset.division;

                    const input =
                        container.querySelector(
                            `.theory-hours[data-division="${id}"]`
                        );

                    if (this.value === "fixed") {

                        input.disabled = false;
                        input.required = true;
                        input.placeholder =
                            "Example: 4";

                    } else {

                        input.disabled = true;
                        input.required = false;
                        input.value = "";
                        input.placeholder =
                            "AI decides";

                    }

                }
            );

        });


    // Practical mode + Fixed Lab controls
    container
        .querySelectorAll(".practical-mode")
        .forEach(function(select) {
            select.addEventListener("change", function() {
                const id = this.dataset.division;
                const input = container.querySelector(`.practical-hours[data-division="${id}"]`);
                const labMode = container.querySelector(`.practical-lab-mode[data-division="${id}"]`);
                const fixedLab = container.querySelector(`.fixed-lab-id[data-division="${id}"]`);
                const hasPractical = this.value !== "none";

                input.disabled = !hasPractical;
                input.required = this.value === "fixed";
                input.placeholder = this.value === "fixed" ? "Example: 2" : (this.value === "automatic" ? "AI decides" : "Not required");

                if (!hasPractical) {
                    input.value = "";
                    labMode.value = "automatic";
                    fixedLab.value = "";
                }

                labMode.disabled = !hasPractical;
                fixedLab.disabled = !hasPractical || labMode.value !== "fixed";
                fixedLab.required = hasPractical && labMode.value === "fixed";
            });
        });

    container
        .querySelectorAll(".practical-lab-mode")
        .forEach(function(select) {
            select.addEventListener("change", function() {
                const id = this.dataset.division;
                const fixedLab = container.querySelector(`.fixed-lab-id[data-division="${id}"]`);
                fixedLab.disabled = this.value !== "fixed";
                fixedLab.required = this.value === "fixed";
                if (this.value !== "fixed") fixedLab.value = "";
            });
        });

}


// Rebuild when division selection changes

document
    .querySelectorAll(".division-check")
    .forEach(function(check) {

        check.addEventListener(
            "change",
            buildDivisionScheduling
        );

    });


// Initial state

buildDivisionScheduling();

</script>