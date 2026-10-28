<?php

/*
|--------------------------------------------------------------------------
| Faculty Management
|--------------------------------------------------------------------------
|
| This page is included inside dashboard.php.
| Do not include header.php or sidebar.php here.
|
*/


/*
|--------------------------------------------------------------------------
| Load Faculty
|--------------------------------------------------------------------------
*/

$sql = "
    SELECT
        f.faculty_id,
        f.name,
        f.email,
        f.role,
        f.status,

        GROUP_CONCAT(
            DISTINCT d.department_name
            ORDER BY d.department_name
            SEPARATOR ', '
        ) AS departments

    FROM faculty f

    LEFT JOIN faculty_departments fd
        ON f.faculty_id = fd.faculty_id

    LEFT JOIN departments d
        ON fd.department_id = d.department_id

    GROUP BY
        f.faculty_id,
        f.name,
        f.email,
        f.role,
        f.status

    ORDER BY
        f.name ASC
";


$result = mysqli_query(
    $conn,
    $sql
);


/*
|--------------------------------------------------------------------------
| Handle Query Error
|--------------------------------------------------------------------------
*/

if (!$result) {

    echo '
        <div class="alert alert-danger">
            <strong>Unable to load faculty.</strong><br>
            Please check the faculty database configuration.
        </div>
    ';

    return;
}

?>


<!-- ================================================================ -->
<!-- PAGE HEADER -->
<!-- ================================================================ -->

<div class="d-flex justify-content-between align-items-center mb-4">

    <div>

        <h2 class="mb-1">
            👨‍🏫 Faculty Management
        </h2>

        <p class="text-muted mb-0">
            Manage faculty members, departments, roles and account status.
        </p>

    </div>


    <a
        href="/university_timetable/dashboard.php?page=add_faculty"
        class="btn btn-primary"
    >

        <i class="bi bi-plus-circle"></i>

        Add Faculty

    </a>

</div>


<!-- ================================================================ -->
<!-- FACULTY TABLE -->
<!-- ================================================================ -->

<div class="card border-0 shadow-sm">

    <div class="card-header bg-white py-3">

        <div class="d-flex justify-content-between align-items-center">

            <div>

                <h5 class="mb-0 fw-bold">
                    Faculty List
                </h5>

            </div>

            <span class="text-muted small">

                <?php
                $facultyCount = mysqli_num_rows($result);
                ?>

                <?= $facultyCount ?> Faculty

            </span>

        </div>

    </div>


    <div class="card-body p-0">

        <div class="table-responsive">

            <table class="table table-bordered table-hover mb-0 align-middle">

                <thead class="table-dark">

                    <tr>

                        <th style="width:80px;">
                            ID
                        </th>

                        <th>
                            Name
                        </th>

                        <th>
                            Email
                        </th>

                        <th>
                            Department(s)
                        </th>

                        <th>
                            Role
                        </th>

                        <th>
                            Status
                        </th>

                        <th style="width:190px;">
                            Action
                        </th>

                    </tr>

                </thead>


                <tbody>

                    <?php if ($facultyCount === 0): ?>

                        <tr>

                            <td
                                colspan="7"
                                class="text-center py-5"
                            >

                                <div class="mb-2">
                                    <i
                                        class="bi bi-people"
                                        style="font-size:42px;"
                                    ></i>
                                </div>

                                <h5 class="mb-1">
                                    No Faculty Found
                                </h5>

                                <p class="text-muted mb-3">
                                    No faculty members have been added yet.
                                </p>

                                <a
                                    href="/university_timetable/dashboard.php?page=add_faculty"
                                    class="btn btn-primary"
                                >
                                    <i class="bi bi-plus-circle"></i>
                                    Add Faculty
                                </a>

                            </td>

                        </tr>

                    <?php else: ?>


                        <?php while (
                            $row = mysqli_fetch_assoc($result)
                        ): ?>

                            <tr>


                                <!-- ================================================= -->
                                <!-- ID -->
                                <!-- ================================================= -->

                                <td>

                                    <span class="fw-semibold">

                                        <?= htmlspecialchars(
                                            $row['faculty_id'],
                                            ENT_QUOTES,
                                            'UTF-8'
                                        ) ?>

                                    </span>

                                </td>


                                <!-- ================================================= -->
                                <!-- NAME -->
                                <!-- ================================================= -->

                                <td>

                                    <div class="fw-semibold">

                                        <?= htmlspecialchars(
                                            $row['name'],
                                            ENT_QUOTES,
                                            'UTF-8'
                                        ) ?>

                                    </div>

                                </td>


                                <!-- ================================================= -->
                                <!-- EMAIL -->
                                <!-- ================================================= -->

                                <td>

                                    <?php if (
                                        !empty($row['email'])
                                    ): ?>

                                        <a
                                            href="mailto:<?= htmlspecialchars(
                                                $row['email'],
                                                ENT_QUOTES,
                                                'UTF-8'
                                            ) ?>"
                                            class="text-decoration-none"
                                        >

                                            <?= htmlspecialchars(
                                                $row['email'],
                                                ENT_QUOTES,
                                                'UTF-8'
                                            ) ?>

                                        </a>

                                    <?php else: ?>

                                        <span class="text-muted">
                                            No Email
                                        </span>

                                    <?php endif; ?>

                                </td>


                                <!-- ================================================= -->
                                <!-- DEPARTMENTS -->
                                <!-- ================================================= -->

                                <td>

                                    <?php

                                    if (
                                        !empty(
                                            $row['departments']
                                        )
                                    ) {

                                        $departmentList =
                                            explode(
                                                ', ',
                                                $row['departments']
                                            );

                                        foreach (
                                            $departmentList
                                            as $department
                                        ) {

                                            echo
                                                '<span class="badge bg-primary me-1 mb-1">'
                                                .
                                                htmlspecialchars(
                                                    $department,
                                                    ENT_QUOTES,
                                                    'UTF-8'
                                                )
                                                .
                                                '</span>';
                                        }

                                    } else {

                                        echo
                                            '<span class="text-muted">'
                                            .
                                            'No Department Assigned'
                                            .
                                            '</span>';
                                    }

                                    ?>

                                </td>


                                <!-- ================================================= -->
                                <!-- ROLE -->
                                <!-- ================================================= -->

                                <td>

                                    <?php if (
                                        !empty($row['role'])
                                    ): ?>

                                        <span
                                            class="badge bg-info text-dark"
                                        >

                                            <?= htmlspecialchars(
                                                $row['role'],
                                                ENT_QUOTES,
                                                'UTF-8'
                                            ) ?>

                                        </span>

                                    <?php else: ?>

                                        <span class="text-muted">
                                            Not Specified
                                        </span>

                                    <?php endif; ?>

                                </td>


                                <!-- ================================================= -->
                                <!-- STATUS -->
                                <!-- ================================================= -->

                                <td>

                                    <?php if (
                                        $row['status'] === 'Active'
                                    ): ?>

                                        <span
                                            class="badge bg-success"
                                        >

                                            <i
                                                class="bi bi-check-circle"
                                            ></i>

                                            Active

                                        </span>

                                    <?php else: ?>

                                        <span
                                            class="badge bg-secondary"
                                        >

                                            <i
                                                class="bi bi-dash-circle"
                                            ></i>

                                            <?= htmlspecialchars(
                                                $row['status']
                                                    ?: 'Inactive',
                                                ENT_QUOTES,
                                                'UTF-8'
                                            ) ?>

                                        </span>

                                    <?php endif; ?>

                                </td>


                                <!-- ================================================= -->
                                <!-- ACTIONS -->
                                <!-- ================================================= -->

                                <td>

                                    <div class="d-flex gap-2 flex-wrap">


                                        <!-- EDIT -->

                                        <a
                                            href="/university_timetable/dashboard.php?page=edit_faculty&id=<?= urlencode(
                                                $row['faculty_id']
                                            ) ?>"
                                            class="btn btn-warning btn-sm"
                                        >

                                            <i class="bi bi-pencil"></i>

                                            Edit

                                        </a>


                                        <!-- DELETE -->

                                        <a
                                            href="/university_timetable/admin/faculty/delete_faculty.php?id=<?= urlencode(
                                                $row['faculty_id']
                                            ) ?>"
                                            class="btn btn-danger btn-sm"
                                            onclick="
                                                return confirm(
                                                    'Are you sure you want to delete this faculty? This action cannot be undone.'
                                                );
                                            "
                                        >

                                            <i class="bi bi-trash"></i>

                                            Delete

                                        </a>

                                    </div>

                                </td>


                            </tr>

                        <?php endwhile; ?>


                    <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>

</div>