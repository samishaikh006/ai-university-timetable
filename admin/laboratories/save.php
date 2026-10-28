<?php

include '../../config/database.php';

$lab_no = $_POST['lab_no'];
$lab_name = $_POST['lab_name'];
$capacity = $_POST['capacity'];
$computers = $_POST['computers'];
$floor = $_POST['floor'];
$status = $_POST['status'];

$sql = "INSERT INTO laboratories
(lab_no,lab_name,capacity,computers,floor,status)

VALUES

('$lab_no',
'$lab_name',
'$capacity',
'$computers',
'$floor',
'$status')";

if(mysqli_query($conn,$sql))
{
    header("Location: ../../dashboard.php?page=laboratories");
}
else
{
    echo mysqli_error($conn);
}

exit();

?>