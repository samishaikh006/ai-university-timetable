<?php

include "../../config/database.php";

if (isset($_GET['id']))
{
    $id = intval($_GET['id']);

    mysqli_query($conn,
    "DELETE FROM departments
    WHERE department_id='$id'");

    header("Location: ../../dashboard.php?page=departments");
    exit();
}
else
{
    header("Location: ../../dashboard.php?page=departments");
    exit();
}

?>  