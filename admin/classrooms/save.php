<?php

include '../../config/database.php';

$room_no = $_POST['room_no'];
$room_name = $_POST['room_name'];
$capacity = $_POST['capacity'];
$floor = $_POST['floor'];
$room_type = $_POST['room_type'];
$status = $_POST['status'];

$sql = "INSERT INTO classrooms
(room_no, room_name, capacity, floor, room_type, status)

VALUES

('$room_no',
'$room_name',
'$capacity',
'$floor',
'$room_type',
'$status')";

if(mysqli_query($conn,$sql))
{
    header("Location: ../../dashboard.php?page=classrooms");
}
else
{
    echo mysqli_error($conn);
}

exit();

?>