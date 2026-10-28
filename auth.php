<?php
declare(strict_types=1);

/*
 * ============================================================
 * AUTHENTICATION / AUTHORIZATION HELPER
 * ============================================================
 * Include this file at the top of protected pages.
 *
 * Examples:
 *
 *   require_once __DIR__ . '/auth.php';
 *   requireLogin();
 *
 *   requireRole(['admin']);
 *
 *   requireRole(['admin', 'principal']);
 */

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

/**
 * Check whether a user is currently logged in.
 */
function isLoggedIn(): bool
{
    return !empty($_SESSION['logged_in'])
        && $_SESSION['logged_in'] === true
        && !empty($_SESSION['user_id'])
        && !empty($_SESSION['role']);
}

/**
 * Return the current user's role.
 */
function currentUserRole(): string
{
    return strtolower(trim((string)($_SESSION['role'] ?? '')));
}

/**
 * Return the current user's ID.
 */
function currentUserId(): int
{
    return (int)($_SESSION['user_id'] ?? 0);
}

/**
 * Return the current user's name.
 */
function currentUserName(): string
{
    return trim((string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User'));
}

/**
 * Return the current linked faculty ID, if any.
 */
function currentFacultyId(): ?int
{
    if (!isset($_SESSION['faculty_id']) || $_SESSION['faculty_id'] === null) {
        return null;
    }

    $id = (int)$_SESSION['faculty_id'];

    return $id > 0 ? $id : null;
}

/**
 * Return the current linked student ID, if any.
 */
function currentStudentId(): ?int
{
    if (!isset($_SESSION['student_id']) || $_SESSION['student_id'] === null) {
        return null;
    }

    $id = (int)$_SESSION['student_id'];

    return $id > 0 ? $id : null;
}

/**
 * Require an authenticated session.
 */
function requireLogin(): void
{
    if (isLoggedIn()) {
        return;
    }

    $_SESSION['login_error'] = 'Please log in to continue.';
    header('Location: /university_timetable/login.php');
    exit;
}

/**
 * Require one of the specified roles.
 *
 * Example:
 *   requireRole(['admin']);
 *
 *   requireRole(['admin', 'principal']);
 */
function requireRole(array $allowedRoles): void
{
    requireLogin();

    $allowedRoles = array_values(array_unique(array_map(
        static fn($role): string => strtolower(trim((string)$role)),
        $allowedRoles
    )));

    $currentRole = currentUserRole();

    if (!in_array($currentRole, $allowedRoles, true)) {
        http_response_code(403);

        /*
         * Send the user to the correct dashboard instead of always linking
         * back to the Admin dashboard.
         */
        $roleDashboard = match ($currentRole) {
            'teacher' => '/university_timetable/teacher_dashboard.php',
            'student' => '/university_timetable/student_dashboard.php',
            'principal' => '/university_timetable/principal_dashboard.php',
            default => '/university_timetable/dashboard.php'
        };

        echo '<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Access Denied</title>
<style>
body{
    margin:0;
    min-height:100vh;
    display:flex;
    align-items:center;
    justify-content:center;
    font-family:Inter,Arial,sans-serif;
    background:#0f172a;
    color:#f8fafc;
    padding:20px;
}
.card{
    width:100%;
    max-width:460px;
    text-align:center;
    padding:36px;
    border:1px solid rgba(255,255,255,.12);
    border-radius:20px;
    background:rgba(15,23,42,.72);
    box-shadow:0 25px 70px rgba(0,0,0,.35);
}
.icon{
    font-size:42px;
    margin-bottom:14px;
}
h1{
    margin:0 0 10px;
    font-size:24px;
}
p{
    color:#cbd5e1;
    line-height:1.55;
}
a{
    display:inline-block;
    margin-top:12px;
    padding:11px 18px;
    border-radius:10px;
    background:#2563eb;
    color:#fff;
    text-decoration:none;
    font-weight:600;
}
a:hover{
    background:#1d4ed8;
}
</style>
</head>
<body>
<div class="card">
    <div class="icon">🔒</div>
    <h1>Access Denied</h1>
    <p>You do not have permission to access this page.</p>
    <a href="' . $roleDashboard . '">Back to Dashboard</a>
</div>
</body>
</html>';
        exit;
    }
}

/**
 * Log the current user out.
 */
function logoutUser(): never
{
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();

        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            (bool)$params['secure'],
            (bool)$params['httponly']
        );
    }

    session_destroy();

    header('Location: /university_timetable/login.php');
    exit;
}
?>
