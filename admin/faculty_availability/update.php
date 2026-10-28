<?php

include '../../config/database.php';

$id=$_POST['availability_id'];
$faculty_id=$_POST['faculty_id'];
$day=$_POST['day'];
$lecture_slot=$_POST['lecture_slot'];
$available=$_POST['available'];

$sql="UPDATE faculty_availability SET

faculty_id='$faculty_id',
day='$day',
lecture_slot='$lecture_slot',
available='$available'

WHERE availability_id='$id'";

mysqli_query($conn,$sql);

header("Location: ../../dashboard.php?page=faculty_availability");
exit();

?>