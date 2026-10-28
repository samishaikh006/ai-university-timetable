<?php
declare(strict_types=1);

session_start();

require_once __DIR__ . '/config/database.php';

function redirectWithError(string $message): never
{
    $_SESSION['login_error'] = $message;

    header(
        'Location: /university_timetable/login.php',
        true,
        303
    );
    exit;
}

function redirectByRole(string $role): never
{
    $routes = [
        'admin' => '/university_timetable/dashboard.php',
        'teacher' => '/university_timetable/teacher_dashboard.php',
        'student' => '/university_timetable/student_dashboard.php',
        'principal' => '/university_timetable/principal_dashboard.php'
    ];

    $target = $routes[$role] ?? '/university_timetable/login.php';

    header('Location: ' . $target, true, 303);
    exit;
}

/* Only POST is allowed. */
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    redirectWithError('Invalid login request.');
}

/* Make sure the database connection exists. */
if (!isset($conn) || !($conn instanceof mysqli)) {
    redirectWithError('Database connection is unavailable.');
}

$emailOrUsername = trim((string)($_POST['username'] ?? ''));
$password = (string)($_POST['password'] ?? '');
$selectedRole = strtolower(trim((string)($_POST['role'] ?? '')));

$allowedRoles = [
    'student',
    'teacher',
    'admin',
    'principal'
];

if ($emailOrUsername === '' || $password === '' || $selectedRole === '') {
    redirectWithError('Please enter your email, password and login type.');
}

if (!in_array($selectedRole, $allowedRoles, true)) {
    redirectWithError('Invalid login type.');
}

/*
 * Do not use mysqli_stmt_get_result() here. bind_result() works
 * even when the PHP MySQL Native Driver result API is unavailable.
 */
$sql = "
    SELECT
        user_id,
        username,
        email,
        password_hash,
        full_name,
        role,
        faculty_id,
        student_id,
        status
    FROM users
    WHERE LOWER(email) = LOWER(?)
       OR LOWER(username) = LOWER(?)
    LIMIT 1
";

$stmt = mysqli_prepare($conn, $sql);

if (!$stmt) {
    redirectWithError('Unable to prepare the login request.');
}

mysqli_stmt_bind_param(
    $stmt,
    'ss',
    $emailOrUsername,
    $emailOrUsername
);

if (!mysqli_stmt_execute($stmt)) {
    $error = mysqli_stmt_error($stmt);
    mysqli_stmt_close($stmt);

    // Do not expose raw SQL/database details to the user.
    error_log('Login execute error: ' . $error);
    redirectWithError('Unable to process login. Please try again.');
}

mysqli_stmt_bind_result(
    $stmt,
    $userId,
    $dbUsername,
    $dbEmail,
    $passwordHash,
    $fullName,
    $dbRole,
    $dbFacultyId,
    $dbStudentId,
    $dbStatus
);

$found = mysqli_stmt_fetch($stmt);

mysqli_stmt_close($stmt);

if (!$found) {
    redirectWithError('No account was found for this email address or username.');
}

/* Normalize DB values. */
$dbRole = strtolower(trim((string)$dbRole));
$dbStatus = strtolower(trim((string)$dbStatus));

if ($dbStatus !== 'active') {
    redirectWithError('This account is inactive. Please contact the administrator.');
}

if (!in_array($dbRole, $allowedRoles, true)) {
    redirectWithError('This account has an invalid role configuration.');
}

if ($dbRole !== $selectedRole) {
    redirectWithError(
        'The selected login type does not match this account.'
    );
}

if (!password_verify($password, (string)$passwordHash)) {
    redirectWithError('Incorrect email or password.');
}

/*
 * Successful authentication.
 */
session_regenerate_id(true);

$_SESSION['logged_in'] = true;
$_SESSION['user_id'] = (int)$userId;
$_SESSION['username'] = (string)$dbUsername;
$_SESSION['email'] = (string)$dbEmail;
$_SESSION['full_name'] = (string)$fullName;
$_SESSION['role'] = $dbRole;
$_SESSION['faculty_id'] = $dbFacultyId !== null
    ? (int)$dbFacultyId
    : null;
$_SESSION['student_id'] = $dbStudentId !== null
    ? (int)$dbStudentId
    : null;

/* Remove stale login error. */
unset($_SESSION['login_error']);

/*
 * Send user to the dashboard for the authenticated role.
 */
redirectByRole($dbRole);
?>
