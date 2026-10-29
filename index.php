
<?php
session_start();

// Agar user already login hai, dashboard par bhejo.
if (isset($_SESSION['user_id'])) {
    header('Location: dashboard.php');
    exit;
}

// Warna login page par bhejo.
header('Location: login.php');
exit;
?>
