<div class="container-fluid">

<div class="card shadow">

<div class="card-header bg-primary text-white">

<h3>🏫 Add Classroom</h3>

</div>

<div class="card-body">

<form action="admin/classrooms/save.php" method="POST">

<div class="row">

<div class="col-md-6 mb-3">

<label>Room Number</label>

<input type="text"
name="room_no"
class="form-control"
required>

</div>

<div class="col-md-6 mb-3">

<label>Room Name</label>

<input type="text"
name="room_name"
class="form-control"
required>

</div>

</div>

<div class="row">

<div class="col-md-4 mb-3">

<label>Capacity</label>

<input type="number"
name="capacity"
class="form-control"
required>

</div>

<div class="col-md-4 mb-3">

<label>Floor</label>

<input type="number"
name="floor"
class="form-control"
required>

</div>

<div class="col-md-4 mb-3">

<label>Room Type</label>

<select name="room_type" class="form-control">

<option value="Theory">Theory</option>

<option value="Smart Classroom">Smart Classroom</option>

</select>

</div>

</div>

<div class="row">

<div class="col-md-4 mb-3">

<label>Status</label>

<select name="status" class="form-control">

<option value="Active">Active</option>

<option value="Inactive">Inactive</option>

</select>

</div>

</div>

<button class="btn btn-success">
Save Classroom
</button>

<a href="/university_timetable/dashboard.php?page=classrooms"
class="btn btn-secondary">
Cancel
</a>

</form>

</div>

</div>

</div>