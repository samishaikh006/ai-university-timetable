<?php

include '../../config/database.php';

$faculty_id = $_POST['faculty_id'];
$day = $_POST['day'];
$lecture_slot = $_POST['lecture_slot'];
$available = $_POST['available'];

$sql = "INSERT INTO faculty_availability
(faculty_id,day,lecture_slot,available)

VALUES

('$faculty_id',
'$day',
'$lecture_slot',
'$available')";

mysqli_query($conn,$sql);

header("Location: ../../dashboard.php?page=faculty_availability");
exit();

?>