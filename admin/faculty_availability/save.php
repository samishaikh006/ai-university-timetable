<?php
// Legacy endpoint retained for old links. Saving is handled transactionally
// by admin/faculty_availability/index.php using the existing faculty_availability table.
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
$base = rtrim(dirname(dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
if ($base === '.') $base = '';
header('Location: ' . $base . '/dashboard.php?page=faculty_availability');
exit;
