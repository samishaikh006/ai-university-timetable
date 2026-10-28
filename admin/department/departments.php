<?php

$sql = "SELECT * FROM departments ORDER BY department_id ASC";
$result = mysqli_query($conn, $sql);

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">

<title>Department Management</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

</head>

<body class="bg-light">

<div class="container mt-5">

<div class="d-flex justify-content-between align-items-center mb-4">

<h2>🏢 Department Management</h2>

<a href="dashboard.php?page=add_department" class="btn btn-primary">
    <i class="bi bi-plus-circle"></i> Add Department
</a>

</div>

<table class="table table-bordered table-hover shadow">

<thead class="table-dark">

<tr>

<th>ID</th>

<th>Department Name</th>

<th>Department Code</th>

<th>Status</th>

<th width="180">Action</th>

</tr>

</thead>

<tbody>

<?php while($row=mysqli_fetch_assoc($result)){ ?>

<tr>

<td><?php echo $row['department_id']; ?></td>

<td><?php echo $row['department_name']; ?></td>

<td><?php echo $row['department_code']; ?></td>

<td><?php echo $row['status']; ?></td>

<td>

<a href="dashboard.php?page=edit_department&id=<?php echo $row['department_id']; ?>" class="btn btn-warning btn-sm">
Edit
</a>

<a href="admin/department/delete_department.php?id=<?php echo $row['department_id']; ?>"
class="btn btn-danger btn-sm"
onclick="return confirm('Are you sure you want to delete this department?');">
Delete
</a>

</td>

</tr>

<?php } ?>

</tbody>

</table>

</div>

</body>

</html>