<?php

$result = mysqli_query($conn, "
    SELECT *
    FROM departments
    WHERE status='Active'
    ORDER BY department_name
");

?>

<div class="container-fluid">

    <div class="card shadow">

        <div class="card-header bg-primary text-white">

            <h3>👨‍🏫 Add Faculty</h3>

        </div>

        <div class="card-body">

            <form
                action="/university_timetable/admin/faculty/save_faculty.php"
                method="POST"
                enctype="multipart/form-data"
            >

                <div class="row">

                    <!-- Name -->

                    <div class="col-md-6 mb-3">

                        <label>Name</label>

                        <input
                            type="text"
                            name="name"
                            class="form-control"
                            required
                        >

                    </div>


                    <!-- Email -->

                    <div class="col-md-6 mb-3">

                        <label>Email</label>

                        <input
                            type="email"
                            name="email"
                            class="form-control"
                            required
                        >

                    </div>


                    <!-- Phone -->

                    <div class="col-md-6 mb-3">

                        <label>Phone</label>

                        <input
                            type="text"
                            name="phone"
                            class="form-control"
                        >

                    </div>


                    <!-- Departments -->

                    <div class="col-md-6 mb-3">

                        <label>
                            Departments
                        </label>

                        <select
                            name="department_ids[]"
                            class="form-control"
                            multiple
                            size="5"
                            required
                        >

                            <?php while (
                                $dept = mysqli_fetch_assoc($result)
                            ) { ?>

                                <option
                                    value="<?php
                                        echo $dept['department_id'];
                                    ?>"
                                >

                                    <?php
                                        echo htmlspecialchars(
                                            $dept['department_name']
                                        );
                                    ?>

                                </option>

                            <?php } ?>

                        </select>

                        <small class="text-muted">

                            Hold <b>CTRL</b> on Windows
                            or <b>CMD</b> on Mac to select
                            multiple departments.

                        </small>

                    </div>


                    <!-- Qualification -->

                    <div class="col-md-6 mb-3">

                        <label>Qualification</label>

                        <input
                            type="text"
                            name="qualification"
                            class="form-control"
                        >

                    </div>


                    <!-- Maximum Lectures -->

                    <div class="col-md-6 mb-3">

                        <label>
                            Maximum Lectures Per Day
                        </label>

                        <input
                            type="number"
                            name="max_lectures_per_day"
                            class="form-control"
                            min="1"
                        >

                    </div>


                    <!-- Profile Photo -->

                    <div class="col-md-6 mb-3">

                        <label>Profile Photo</label>

                        <input
                            type="file"
                            name="profile_photo"
                            class="form-control"
                        >

                    </div>


                    <!-- Status -->

                    <div class="col-md-6 mb-3">

                        <label>Status</label>

                        <select
                            name="status"
                            class="form-control"
                        >

                            <option value="Active">
                                Active
                            </option>

                            <option value="Inactive">
                                Inactive
                            </option>

                        </select>

                    </div>

                </div>
                <div class="col-md-6 mb-3">

    <label>Role</label>

    <input type="text"
           name="role"
           class="form-control"
           placeholder="Enter faculty role">

</div>


                <!-- Buttons -->

                <button
                    type="submit"
                    class="btn btn-success"
                >

                    💾 Save Faculty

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