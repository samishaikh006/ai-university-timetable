<?php

include '../../config/database.php';

$id = $_GET['id'];

mysqli_query($conn,"DELETE FROM laboratories WHERE lab_id='$id'");

header("Location: ../../dashboard.php?page=laboratories");
exit();

?>