<?php

require_once __DIR__ . '/../../config/database.php';

?>

<div class="container-fluid">

    <div class="card shadow">

        <div class="card-header bg-primary text-white">

            <h3>➕ Add Department</h3>

        </div>

        <div class="card-body">

            <form
                action="/university_timetable/admin/department/save_department.php"
                method="POST"
            >

                <div class="mb-3">

                    <label>Department Name</label>

                    <input
                        type="text"
                        name="department_name"
                        class="form-control"
                        placeholder="Enter department name"
                        required
                    >

                </div>


                <div class="mb-3">

                    <label>Department Code</label>

                    <input
                        type="text"
                        name="department_code"
                        class="form-control"
                        placeholder="Enter department code"
                        required
                    >

                </div>


                <button
                    type="submit"
                    class="btn btn-success"
                >

                    💾 Save Department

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