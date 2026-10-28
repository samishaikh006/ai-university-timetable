<?php

$id = $_GET['id'];

$result = mysqli_query($conn,"SELECT * FROM laboratories WHERE lab_id='$id'");
$row = mysqli_fetch_assoc($result);

?>

<div class="container-fluid">

<div class="card shadow">

<div class="card-header bg-warning">

<h3>✏ Edit Laboratory</h3>

</div>

<div class="card-body">

<form action="admin/laboratories/update.php" method="POST">

<input type="hidden"
name="lab_id"
value="<?php echo $row['lab_id']; ?>">

<div class="row">

<div class="col-md-6 mb-3">

<label>Lab Number</label>

<input type="text"
name="lab_no"
class="form-control"
value="<?php echo $row['lab_no']; ?>"
required>

</div>

<div class="col-md-6 mb-3">

<label>Lab Name</label>

<input type="text"
name="lab_name"
class="form-control"
value="<?php echo $row['lab_name']; ?>"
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

<label>Computers</label>

<input type="number"
name="computers"
class="form-control"
value="<?php echo $row['computers']; ?>"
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

</div>

<div class="row">

<div class="col-md-4 mb-3">

<label>Status</label>

<select name="status" class="form-control">

<option value="Active" <?php if($row['status']=="Active") echo "selected"; ?>>Active</option>

<option value="Inactive" <?php if($row['status']=="Inactive") echo "selected"; ?>>Inactive</option>

</select>

</div>

</div>

<button class="btn btn-success">
Update Laboratory
</button>

<a href="/university_timetable/dashboard.php?page=laboratories"
class="btn btn-secondary">
Cancel
</a>

</form>

</div>

</div>

</div>