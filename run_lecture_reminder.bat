@echo off
setlocal

cd /d C:\xampp\htdocs\university_timetable

if not exist "logs" mkdir "logs"

"C:\xampp\php\php.exe" "C:\xampp\htdocs\university_timetable\send_teacher_lecture_reminders.php" >> "C:\xampp\htdocs\university_timetable\logs\lecture_reminders.log" 2>&1

endlocal
