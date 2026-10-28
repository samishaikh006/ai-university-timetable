<?php

include '../../config/database.php';

$setting_id = $_POST['setting_id'];

$college_start = $_POST['college_start'];
$college_end = $_POST['college_end'];
$lecture_duration = $_POST['lecture_duration'];
$lectures_per_day = $_POST['lectures_per_day'];
$working_days = $_POST['working_days'];
$lunch_start = $_POST['lunch_start'];
$lunch_end = $_POST['lunch_end'];

if($setting_id=="")
{

mysqli_query($conn,"
INSERT INTO timetable_settings
(
college_start,
college_end,
lecture_duration,
lectures_per_day,
working_days,
lunch_start,
lunch_end
)

VALUES
(
'$college_start',
'$college_end',
'$lecture_duration',
'$lectures_per_day',
'$working_days',
'$lunch_start',
'$lunch_end'
)
");

}
else
{

mysqli_query($conn,"
UPDATE timetable_settings SET

college_start='$college_start',
college_end='$college_end',
lecture_duration='$lecture_duration',
lectures_per_day='$lectures_per_day',
working_days='$working_days',
lunch_start='$lunch_start',
lunch_end='$lunch_end'

WHERE setting_id='$setting_id'
");

}

header("Location: ../../dashboard.php?page=timetable_settings");

exit();

?>