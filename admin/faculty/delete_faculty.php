<?php

include '../../config/database.php';

$id = $_GET['id'];

// Get photo name
$result = mysqli_query($conn, "SELECT profile_photo FROM faculty WHERE faculty_id='$id'");
$row = mysqli_fetch_assoc($result);

// Delete photo from folder
if (!empty($row['profile_photo'])) {
    $photoPath = "../../assets/images/" . $row['profile_photo'];

    if (file_exists($photoPath)) {
        unlink($photoPath);
    }
}

// Delete faculty availability first
mysqli_query($conn, "DELETE FROM faculty_availability WHERE faculty_id='$id'");

// Delete faculty subjects
mysqli_query($conn, "DELETE FROM faculty_subjects WHERE faculty_id='$id'");

// Finally delete faculty
mysqli_query($conn, "DELETE FROM faculty WHERE faculty_id='$id'");
header("Location: ../../dashboard.php?page=faculty");


exit();

?>