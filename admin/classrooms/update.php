<?php

include '../../config/database.php';

$room_id = $_POST['room_id'];
$room_no = $_POST['room_no'];
$room_name = $_POST['room_name'];
$capacity = $_POST['capacity'];
$floor = $_POST['floor'];
$room_type = $_POST['room_type'];
$status = $_POST['status'];

$sql = "UPDATE classrooms SET

room_no='$room_no',
room_name='$room_name',
capacity='$capacity',
floor='$floor',
room_type='$room_type',
status='$status'

WHERE room_id='$room_id'";

if(mysqli_query($conn, $sql))
{
    header("Location: ../../dashboard.php?page=classrooms");
}
else
{
    echo mysqli_error($conn);
}

exit();

?>