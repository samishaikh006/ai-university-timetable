<?php

// =====================================
// Get Departments
// =====================================

$departments = mysqli_query($conn, "
    SELECT *
    FROM departments
    ORDER BY department_name
");


// =====================================
// Get Divisions
// =====================================

$divisions = mysqli_query($conn, "

    SELECT
        divisions.division_id,
        divisions.division_name,
        divisions.department_id,
        divisions.year_level,
        divisions.course_type,
        divisions.semester_id,
        semesters.semester_number

    FROM divisions

    LEFT JOIN semesters
        ON divisions.semester_id =
           semesters.semester_id

    WHERE divisions.status='Active'

    ORDER BY
        divisions.department_id,
        divisions.year_level,
        divisions.course_type,
        divisions.division_name

");

?>

<div class="container-fluid">

    <div class="card shadow">

        <!-- ================================= -->
        <!-- Header -->
        <!-- ================================= -->

        <div class="card-header bg-primary text-white">

            <h3>
                🤖 AI Timetable Generator
            </h3>

        </div>


        <div class="card-body">

            <form
                action="admin/timetable/process_generate.php"
                method="POST"
            >


                <!-- ================================= -->
                <!-- Department -->
                <!-- ================================= -->

                <div class="row">

                    <div class="col-md-6 mb-3">

                        <label class="form-label">
                            Department
                        </label>

                        <select
                            name="department_id"
                            id="department_id"
                            class="form-control"
                            required
                        >

                            <option value="">
                                Select Department
                            </option>

                            <?php

                            while (
                                $dept =
                                mysqli_fetch_assoc(
                                    $departments
                                )
                            ) {

                            ?>

                                <option
                                    value="<?php
                                        echo $dept[
                                            'department_id'
                                        ];
                                    ?>"
                                >

                                    <?php
                                    echo htmlspecialchars(
                                        $dept[
                                            'department_name'
                                        ]
                                    );
                                    ?>

                                </option>

                            <?php

                            }

                            ?>

                        </select>

                    </div>


                    <!-- ================================= -->
                    <!-- Academic Year -->
                    <!-- ================================= -->

                    <div class="col-md-6 mb-3">

                        <label class="form-label">
                            Academic Year
                        </label>

                        <input
                            type="text"
                            name="academic_year"
                            class="form-control"
                            value="2026-2027"
                            required
                        >

                    </div>

                </div>


                <!-- ================================= -->
                <!-- Generation Mode -->
                <!-- ================================= -->

                <div class="mb-4">

                    <label class="form-label">

                        <b>
                            Timetable Generation Mode
                        </b>

                    </label>


                    <div class="row">


                        <!-- Whole Course -->

                        <div class="col-md-6">

                            <div
                                class="card border-primary h-100"
                            >

                                <div class="card-body">

                                    <div
                                        class="form-check"
                                    >

                                        <input
                                            class="form-check-input"
                                            type="radio"
                                            name="generation_mode"
                                            id="whole_course"
                                            value="whole"
                                            checked
                                        >

                                        <label
                                            class="form-check-label"
                                            for="whole_course"
                                        >

                                            <b>
                                                🌐 Generate Whole Course
                                            </b>

                                        </label>

                                    </div>


                                    <small
                                        class="text-muted"
                                    >

                                        Generate the timetable
                                        for all active divisions
                                        of this department.

                                        <br>

                                        Example:
                                        FYCS, FYIT, SYCS, SYIT,
                                        TYCS, TYIT.

                                    </small>

                                </div>

                            </div>

                        </div>


                        <!-- Separate Division -->

                        <div class="col-md-6">

                            <div
                                class="card border-success h-100"
                            >

                                <div class="card-body">

                                    <div
                                        class="form-check"
                                    >

                                        <input
                                            class="form-check-input"
                                            type="radio"
                                            name="generation_mode"
                                            id="separate"
                                            value="separate"
                                        >

                                        <label
                                            class="form-check-label"
                                            for="separate"
                                        >

                                            <b>
                                                🎯 Generate Separately
                                            </b>

                                        </label>

                                    </div>


                                    <small
                                        class="text-muted"
                                    >

                                        Generate the timetable
                                        for one selected division.

                                    </small>

                                </div>

                            </div>

                        </div>

                    </div>

                </div>


                <!-- ================================= -->
                <!-- Division Selection -->
                <!-- ================================= -->

                <div
                    class="mb-4"
                    id="division_section"
                    style="display:none;"
                >

                    <label class="form-label">

                        <b>
                            Select Division
                        </b>

                    </label>


                    <select
                        name="division_id"
                        id="division_id"
                        class="form-control"
                    >

                        <option value="">
                            Select Division
                        </option>


                        <?php

                        while (
                            $div =
                            mysqli_fetch_assoc(
                                $divisions
                            )
                        ) {

                        ?>

                            <option

                                value="<?php
                                    echo $div[
                                        'division_id'
                                    ];
                                ?>"

                                data-department="<?php
                                    echo $div[
                                        'department_id'
                                    ];
                                ?>"
                            >

                                <?php
                                echo htmlspecialchars(
                                    $div[
                                        'division_name'
                                    ]
                                );
                                ?>

                                -

                                <?php
                                echo htmlspecialchars(
                                    $div[
                                        'course_type'
                                    ]
                                );
                                ?>

                                -
                                Semester

                                <?php
                                echo htmlspecialchars(
                                    $div[
                                        'semester_number'
                                    ]
                                );
                                ?>

                            </option>

                        <?php

                        }

                        ?>

                    </select>

                </div>


                <!-- ================================= -->
                <!-- Important Information -->
                <!-- ================================= -->

                <div class="alert alert-info">

                    <b>💡 Important</b>

                    <ul class="mb-0 mt-2">

                        <li>
                            Whole Course and Separate generation
                            will use the same timetable data.
                        </li>

                        <li>
                            Generating a separate division will
                            not change an already generated
                            timetable for that division.
                        </li>

                        <li>
                            Faculty, classroom and laboratory
                            conflicts will be checked.
                        </li>

                        <li>
                            Practical sessions will use
                            consecutive slots.
                        </li>

                    </ul>

                </div>


                <!-- ================================= -->
                <!-- Generate Button -->
                <!-- ================================= -->

                <button
                    type="submit"
                    class="btn btn-success btn-lg"
                >

                    🚀 Generate Timetable

                </button>


                <a
                    href="/university_timetable/dashboard.php"
                    class="btn btn-secondary btn-lg"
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

        const wholeCourse =
            document.getElementById(
                "whole_course"
            );

        const separate =
            document.getElementById(
                "separate"
            );

        const divisionSection =
            document.getElementById(
                "division_section"
            );

        const division =
            document.getElementById(
                "division_id"
            );

        const department =
            document.getElementById(
                "department_id"
            );


        // =================================
        // Show / Hide Division
        // =================================

        function updateMode()
        {

            if (separate.checked)
            {

                divisionSection.style.display =
                    "block";

                division.required = true;

                filterDivisions();

            }
            else
            {

                divisionSection.style.display =
                    "none";

                division.required = false;

                division.value = "";

            }

        }


        // =================================
        // Filter Division By Department
        // =================================

        function filterDivisions()
        {

            const departmentId =
                department.value;


            for (
                let i = 0;
                i < division.options.length;
                i++
            )
            {

                const option =
                    division.options[i];


                if (option.value === "")
                {

                    option.style.display =
                        "";

                    continue;

                }


                const optionDepartment =
                    option.getAttribute(
                        "data-department"
                    );


                if (
                    optionDepartment ===
                    departmentId
                )
                {

                    option.style.display =
                        "";

                }
                else
                {

                    option.style.display =
                        "none";

                }

            }


            division.value = "";

        }


        // =================================
        // Events
        // =================================

        wholeCourse.addEventListener(
            "change",
            updateMode
        );


        separate.addEventListener(
            "change",
            updateMode
        );


        department.addEventListener(
            "change",
            function()
            {

                if (separate.checked)
                {
                    filterDivisions();
                }

            }
        );


        // Initial State

        updateMode();

    }
);

</script>