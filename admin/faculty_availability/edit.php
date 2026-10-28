<?php

$id = $_GET['id'];

$faculty = mysqli_query($conn,"SELECT * FROM faculty ORDER BY name");

$result = mysqli_query($conn,"SELECT * FROM faculty_availability WHERE availability_id='$id'");
$row = mysqli_fetch_assoc($result);

?>

<div class="container-fluid">

<div class="card shadow">

<div class="card-header bg-warning">

<h3>✏ Edit Faculty Availability</h3>

</div>

<div class="card-body">

<form action="admin/faculty_availability/update.php" method="POST">

<input type="hidden"
name="availability_id"
value="<?php echo $row['availability_id']; ?>">

<div class="row">

<div class="col-md-6 mb-3">

<label>Faculty</label>

<select name="faculty_id" class="form-control">

<?php while($f=mysqli_fetch_assoc($faculty)){ ?>

<option value="<?php echo $f['faculty_id']; ?>"
<?php if($row['faculty_id']==$f['faculty_id']) echo "selected"; ?>>

<?php echo $f['name']; ?>

</option>

<?php } ?>

</select>

</div>

<div class="col-md-6 mb-3">

<label>Day</label>

<select name="day" class="form-control">

<?php
$days=["Monday","Tuesday","Wednesday","Thursday","Friday","Saturday"];

foreach($days as $d){
?>

<option value="<?php echo $d;?>"
<?php if($row['day']==$d) echo "selected"; ?>>

<?php echo $d;?>

</option>

<?php } ?>

</select>

</div>

</div>

<div class="row">

<div class="col-md-6 mb-3">

<label>Lecture Slot</label>

<input type="number"
name="lecture_slot"
class="form-control"
value="<?php echo $row['lecture_slot'];?>">

</div>

<div class="col-md-6 mb-3">

<label>Available</label>

<select name="available" class="form-control">

<option value="Yes"
<?php if($row['available']=="Yes") echo "selected"; ?>>
Yes
</option>

<option value="No"
<?php if($row['available']=="No") echo "selected"; ?>>
No
</option>

</select>

</div>

</div>

<button class="btn btn-success">
Update
</button>

<a href="/university_timetable/dashboard.php?page=faculty_availability"
class="btn btn-secondary">
Cancel
</a>

</form>

</div>

</div>

</div>