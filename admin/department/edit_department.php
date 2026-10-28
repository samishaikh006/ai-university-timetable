<?php

require_once __DIR__ . '/../../config/database.php';

$id = intval($_GET['id'] ?? 0);

if ($id <= 0) {
    die("❌ Invalid department ID.");
}

$result = mysqli_query(
    $conn,
    "SELECT * FROM departments WHERE department_id='$id'"
);

if (!$result || mysqli_num_rows($result) == 0) {
    die("❌ Department not found.");
}

$row = mysqli_fetch_assoc($result);

?>

<div class="container-fluid">

    <div class="card shadow">

        <div class="card-header bg-warning text-dark">

            <h3>✏️ Edit Department</h3>

        </div>

        <div class="card-body">

            <form
                action="/university_timetable/admin/department/update_department.php"
                method="POST"
            >

                <input
                    type="hidden"
                    name="department_id"
                    value="<?php echo $row['department_id']; ?>"
                >

                <div class="mb-3">

                    <label>Department Name</label>

                    <input
                        type="text"
                        name="department_name"
                        class="form-control"
                        value="<?php echo htmlspecialchars($row['department_name']); ?>"
                        required
                    >

                </div>

                <div class="mb-3">

                    <label>Department Code</label>

                    <input
                        type="text"
                        name="department_code"
                        class="form-control"
                        value="<?php echo htmlspecialchars($row['department_code']); ?>"
                        required
                    >

                </div>

                <div class="mb-3">

                    <label>Status</label>

                    <select
                        name="status"
                        class="form-control"
                        required
                    >

                        <option
                            value="Active"
                            <?php
                            if ($row['status'] == 'Active') {
                                echo 'selected';
                            }
                            ?>
                        >
                            Active
                        </option>

                        <option
                            value="Inactive"
                            <?php
                            if ($row['status'] == 'Inactive') {
                                echo 'selected';
                            }
                            ?>
                        >
                            Inactive
                        </option>

                    </select>

                </div>

                <button
                    type="submit"
                    class="btn btn-success"
                >
                    💾 Update Department
                </button>

                <a
                    href="/university_timetable/dashboard.php?page=departments"
                    class="btn btn-secondary"
                >
                    Cancel
                </a>

            </form>

        </div>

    </div>

</div>