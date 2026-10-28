<?php

$result = mysqli_query($conn,"SELECT * FROM laboratories ORDER BY lab_no ASC");

?>

<div class="container-fluid">

    <div class="d-flex justify-content-between mb-3">

        <h2>💻 Laboratory Management</h2>

        <a href="/university_timetable/dashboard.php?page=add_laboratory"
           class="btn btn-primary">
            <i class="bi bi-plus-circle"></i> Add Laboratory
        </a>

    </div>

    <div class="card shadow">

        <div class="card-body">

            <table class="table table-bordered table-hover">

                <thead class="table-dark">

                    <tr>

                        <th>ID</th>
                        <th>Lab No</th>
                        <th>Lab Name</th>
                        <th>Capacity</th>
                        <th>Computers</th>
                        <th>Floor</th>
                        <th>Status</th>
                        <th>Action</th>

                    </tr>

                </thead>

                <tbody>

                <?php while($row=mysqli_fetch_assoc($result)){ ?>

                    <tr>

                        <td><?php echo $row['lab_id']; ?></td>
                        <td><?php echo $row['lab_no']; ?></td>
                        <td><?php echo $row['lab_name']; ?></td>
                        <td><?php echo $row['capacity']; ?></td>
                        <td><?php echo $row['computers']; ?></td>
                        <td><?php echo $row['floor']; ?></td>
                        <td><?php echo $row['status']; ?></td>

                        <td>

                            <a href="/university_timetable/dashboard.php?page=edit_laboratory&id=<?php echo $row['lab_id']; ?>"
                               class="btn btn-warning btn-sm">
                                Edit
                            </a>

                            <a href="/university_timetable/admin/laboratories/delete.php?id=<?php echo $row['lab_id']; ?>"
                               class="btn btn-danger btn-sm"
                               onclick="return confirm('Delete this laboratory?')">
                                Delete
                            </a>

                        </td>

                    </tr>

                <?php } ?>

                </tbody>

            </table>

        </div>

    </div>

</div>