<?php

$result = mysqli_query($conn,"SELECT * FROM classrooms ORDER BY room_no ASC");

?>

<div class="container-fluid">

    <div class="d-flex justify-content-between mb-3">

        <h2>🏫 Classroom Management</h2>

        <a href="/university_timetable/dashboard.php?page=add_classroom"
           class="btn btn-primary">
            <i class="bi bi-plus-circle"></i> Add Classroom
        </a>

    </div>

    <div class="card shadow">

        <div class="card-body">

            <table class="table table-bordered table-hover">

                <thead class="table-dark">

                    <tr>

                        <th>ID</th>
                        <th>Room No</th>
                        <th>Room Name</th>
                        <th>Capacity</th>
                        <th>Floor</th>
                        <th>Room Type</th>
                        <th>Status</th>
                        <th>Action</th>

                    </tr>

                </thead>

                <tbody>

                <?php while($row=mysqli_fetch_assoc($result)){ ?>

                    <tr>

                        <td><?php echo $row['room_id']; ?></td>

                        <td><?php echo $row['room_no']; ?></td>

                        <td><?php echo $row['room_name']; ?></td>

                        <td><?php echo $row['capacity']; ?></td>

                        <td><?php echo $row['floor']; ?></td>

                        <td><?php echo $row['room_type']; ?></td>

                        <td><?php echo $row['status']; ?></td>

                        <td>

                            <a href="/university_timetable/dashboard.php?page=edit_classroom&id=<?php echo $row['room_id']; ?>"
                               class="btn btn-warning btn-sm">
                                Edit
                            </a>

                            <a href="/university_timetable/admin/classrooms/delete.php?id=<?php echo $row['room_id']; ?>"
                               class="btn btn-danger btn-sm"
                               onclick="return confirm('Are you sure you want to delete this classroom?');">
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