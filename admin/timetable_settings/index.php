<?php

$result = mysqli_query($conn,"SELECT * FROM timetable_settings LIMIT 1");
$row = mysqli_fetch_assoc($result);

?>

<div class="container-fluid">

<div class="card shadow">

<div class="card-header bg-primary text-white">

<h3>⚙️ Timetable Settings</h3>

</div>

<div class="card-body">

<form action="admin/timetable_settings/save.php" method="POST">

<input type="hidden"
name="setting_id"
value="<?php echo $row['setting_id'] ?? ''; ?>">

<div class="row">

<div class="col-md-3 mb-3">

<label>College Start</label>

<input type="time"
name="college_start"
class="form-control"
value="<?php echo $row['college_start'] ?? ''; ?>"
required>

</div>

<div class="col-md-3 mb-3">

<label>College End</label>

<input type="time"
name="college_end"
class="form-control"
value="<?php echo $row['college_end'] ?? ''; ?>"
required>

</div>

<div class="col-md-3 mb-3">

<label>Lecture Duration (Minutes)</label>

<input type="number"
name="lecture_duration"
class="form-control"
value="<?php echo $row['lecture_duration'] ?? 60; ?>"
required>

</div>

<div class="col-md-3 mb-3">

<label>Lectures Per Day</label>

<input type="number"
name="lectures_per_day"
class="form-control"
value="<?php echo $row['lectures_per_day'] ?? 6; ?>"
required>

</div>

</div>

<div class="row">

<div class="col-md-4 mb-3">

<label>Working Days</label>

<select name="working_days" class="form-control">

<option value="5"
<?php if(($row['working_days'] ?? '')==5) echo "selected"; ?>>
5 Days
</option>

<option value="6"
<?php if(($row['working_days'] ?? '')==6) echo "selected"; ?>>
6 Days
</option>

</select>

</div>

<div class="col-md-4 mb-3">

<label>Lunch Start</label>

<input type="time"
name="lunch_start"
class="form-control"
value="<?php echo $row['lunch_start'] ?? ''; ?>"
required>

</div>

<div class="col-md-4 mb-3">

<label>Lunch End</label>

<input type="time"
name="lunch_end"
class="form-control"
value="<?php echo $row['lunch_end'] ?? ''; ?>"
required>

</div>

</div>

<button class="btn btn-success">

Save Settings

</button>

</form>

</div>

</div>

</div>