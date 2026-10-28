<?php

$result = mysqli_query($conn,"
SELECT faculty_availability.*, faculty.name
FROM faculty_availability
LEFT JOIN faculty
ON faculty_availability.faculty_id = faculty.faculty_id
ORDER BY faculty.name
");

?>

<div class="container-fluid">

    <div class="d-flex justify-content-between mb-3">

        <h2>📅 Faculty Availability</h2>

        <a href="/university_timetable/dashboard.php?page=add_faculty_availability"
           class="btn btn-primary">
            <i class="bi bi-plus-circle"></i> Add Availability
        </a>

    </div>

    <div class="card shadow">

        <div class="card-body">

            <table class="table table-bordered table-hover">

                <thead class="table-dark">

                    <tr>

                        <th>ID</th>
                        <th>Faculty</th>
                        <th>Day</th>
                        <th>Lecture Slot</th>
                        <th>Available</th>
                        <th>Action</th>

                    </tr>

                </thead>

                <tbody>

                <?php while($row=mysqli_fetch_assoc($result)){ ?>

                <tr>

                    <td><?php echo $row['availability_id']; ?></td>

                    <td><?php echo $row['name']; ?></td>

                    <td><?php echo $row['day']; ?></td>

                    <td><?php echo $row['lecture_slot']; ?></td>

                    <td><?php echo $row['available']; ?></td>

                    <td>

                        <a href="/university_timetable/dashboard.php?page=edit_faculty_availability&id=<?php echo $row['availability_id']; ?>"
                           class="btn btn-warning btn-sm">
                            Edit
                        </a>

                        <a href="/university_timetable/admin/faculty_availability/delete.php?id=<?php echo $row['availability_id']; ?>"
                           class="btn btn-danger btn-sm"
                           onclick="return confirm('Delete this availability?')">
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