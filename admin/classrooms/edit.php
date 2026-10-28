<?php

$id = $_GET['id'];

$result = mysqli_query($conn, "SELECT * FROM classrooms WHERE room_id='$id'");
$row = mysqli_fetch_assoc($result);

?>

<div class="container-fluid">

    <div class="card shadow">

        <div class="card-header bg-warning text-dark">

            <h3>✏ Edit Classroom</h3>

        </div>

        <div class="card-body">

            <form action="admin/classrooms/update.php" method="POST">

                <input type="hidden"
                       name="room_id"
                       value="<?php echo $row['room_id']; ?>">

                <div class="row">

                    <div class="col-md-6 mb-3">

                        <label>Room Number</label>

                        <input type="text"
                               name="room_no"
                               class="form-control"
                               value="<?php echo $row['room_no']; ?>"
                               required>

                    </div>

                    <div class="col-md-6 mb-3">

                        <label>Room Name</label>

                        <input type="text"
                               name="room_name"
                               class="form-control"
                               value="<?php echo $row['room_name']; ?>"
                               required>

                    </div>

                </div>

                <div class="row">

                    <div class="col-md-4 mb-3">

                        <label>Capacity</label>

                        <input type="number"
                               name="capacity"
                               class="form-control"
                               value="<?php echo $row['capacity']; ?>"
                               required>

                    </div>

                    <div class="col-md-4 mb-3">

                        <label>Floor</label>

                        <input type="number"
                               name="floor"
                               class="form-control"
                               value="<?php echo $row['floor']; ?>"
                               required>

                    </div>

                    <div class="col-md-4 mb-3">

                        <label>Room Type</label>

                        <select name="room_type" class="form-control">

                            <option value="Theory"
                            <?php if($row['room_type']=="Theory") echo "selected"; ?>>
                            Theory
                            </option>

                            <option value="Smart Classroom"
                            <?php if($row['room_type']=="Smart Classroom") echo "selected"; ?>>
                            Smart Classroom
                            </option>

                        </select>

                    </div>

                </div>

                <div class="row">

                    <div class="col-md-4 mb-3">

                        <label>Status</label>

                        <select name="status" class="form-control">

                            <option value="Active"
                            <?php if($row['status']=="Active") echo "selected"; ?>>
                            Active
                            </option>

                            <option value="Inactive"
                            <?php if($row['status']=="Inactive") echo "selected"; ?>>
                            Inactive
                            </option>

                        </select>

                    </div>

                </div>

                <button class="btn btn-success">
                    Update Classroom
                </button>

                <a href="/university_timetable/dashboard.php?page=classrooms"
                   class="btn btn-secondary">
                    Cancel
                </a>

            </form>

        </div>

    </div>

</div>