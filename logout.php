<?php
declare(strict_types=1);

/*
 * ============================================================
 * LOGOUT
 * ============================================================
 * Destroys the current PHP session and returns the user to the
 * professional login screen.
 */

session_start();

/* Remove all session data. */
$_SESSION = [];

/* Remove the session cookie if sessions use cookies. */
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

/* Destroy the server-side session. */
session_destroy();

/* Prevent the browser from using a cached authenticated page. */
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

header('Location: /university_timetable/login.php');
exit;
?>
