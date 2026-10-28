<?php

include '../../config/database.php';

$lab_id = $_POST['lab_id'];
$lab_no = $_POST['lab_no'];
$lab_name = $_POST['lab_name'];
$capacity = $_POST['capacity'];
$computers = $_POST['computers'];
$floor = $_POST['floor'];
$status = $_POST['status'];

$sql = "UPDATE laboratories SET

lab_no='$lab_no',
lab_name='$lab_name',
capacity='$capacity',
computers='$computers',
floor='$floor',
status='$status'

WHERE lab_id='$lab_id'";

mysqli_query($conn,$sql);

header("Location: ../../dashboard.php?page=laboratories");
exit();

?>