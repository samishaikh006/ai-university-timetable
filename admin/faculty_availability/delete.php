<?php

include '../../config/database.php';

$id=$_GET['id'];

mysqli_query($conn,"DELETE FROM faculty_availability WHERE availability_id='$id'");

header("Location: ../../dashboard.php?page=faculty_availability");
exit();

?>