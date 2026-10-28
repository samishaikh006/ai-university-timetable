<?php

include '../../config/database.php';

if(isset($_GET['id']))
{
    $id = $_GET['id'];

    $sql = "DELETE FROM classrooms WHERE room_id='$id'";

    if(mysqli_query($conn,$sql))
    {
        header("Location: ../../dashboard.php?page=classrooms");
        exit();
    }
    else
    {
        echo "Error : ".mysqli_error($conn);
    }
}
else
{
    header("Location: ../../dashboard.php?page=classrooms");
    exit();
}

?>