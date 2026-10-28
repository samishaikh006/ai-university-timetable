<?php

$faculty = mysqli_query($conn,"SELECT * FROM faculty ORDER BY name");

?>

<div class="container-fluid">

<div class="card shadow">

<div class="card-header bg-primary text-white">

<h3>📅 Add Faculty Availability</h3>

</div>

<div class="card-body">

<form action="admin/faculty_availability/save.php" method="POST">

<div class="row">

<div class="col-md-6 mb-3">

<label>Faculty</label>

<select name="faculty_id" class="form-control" required>

<option value="">Select Faculty</option>

<?php while($f=mysqli_fetch_assoc($faculty)){ ?>

<option value="<?php echo $f['faculty_id']; ?>">
<?php echo $f['name']; ?>
</option>

<?php } ?>

</select>

</div>

<div class="col-md-6 mb-3">

<label>Day</label>

<select name="day" class="form-control">

<option>Monday</option>
<option>Tuesday</option>
<option>Wednesday</option>
<option>Thursday</option>
<option>Friday</option>
<option>Saturday</option>

</select>

</div>

</div>

<div class="row">

<div class="col-md-6 mb-3">

<label>Lecture Slot</label>

<input type="number"
name="lecture_slot"
class="form-control"
min="1"
max="8"
required>

</div>

<div class="col-md-6 mb-3">

<label>Available</label>

<select name="available" class="form-control">

<option value="Yes">Yes</option>
<option value="No">No</option>

</select>

</div>

</div>

<button class="btn btn-success">
Save
</button>

<a href="/university_timetable/dashboard.php?page=faculty_availability"
class="btn btn-secondary">
Cancel
</a>

</form>

</div>

</div>

</div>