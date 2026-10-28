<?php

declare(strict_types=1);

session_start();

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/auth.php';
requireRole(['teacher']);
require_once __DIR__ . '/config/database.php';

function push_json(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if (!isset($conn) || !($conn instanceof mysqli)) {
    push_json([
        'success' => false,
        'error' => 'Database connection not available.'
    ], 500);
}

$userId = (int)($_SESSION['user_id'] ?? 0);
$facultyId = function_exists('currentFacultyId') ? (int)currentFacultyId() : 0;

if ($facultyId <= 0 && isset($_SESSION['faculty_id'])) {
    $facultyId = (int)$_SESSION['faculty_id'];
}

if ($facultyId <= 0 && $userId > 0) {
    $stmt = mysqli_prepare(
        $conn,
        'SELECT faculty_id FROM users WHERE user_id = ? LIMIT 1'
    );

    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'i', $userId);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_bind_result($stmt, $dbFacultyId);
        if (mysqli_stmt_fetch($stmt)) {
            $facultyId = (int)$dbFacultyId;
        }
        mysqli_stmt_close($stmt);
    }
}

if ($userId <= 0 || $facultyId <= 0) {
    push_json([
        'success' => false,
        'error' => 'Logged-in teacher account is not linked to a faculty record.'
    ], 403);
}

$raw = file_get_contents('php://input');
$data = json_decode($raw ?: '', true);

if (!is_array($data)) {
    push_json([
        'success' => false,
        'error' => 'Invalid JSON request body.'
    ], 400);
}

$endpoint = trim((string)($data['endpoint'] ?? ''));
$keys = is_array($data['keys'] ?? null) ? $data['keys'] : [];
$p256dh = trim((string)($keys['p256dh'] ?? ''));
$auth = trim((string)($keys['auth'] ?? ''));
$contentEncoding = trim((string)($data['contentEncoding'] ?? 'aes128gcm'));
$deviceName = trim((string)($data['deviceName'] ?? ''));

if ($endpoint === '' || $p256dh === '' || $auth === '') {
    push_json([
        'success' => false,
        'error' => 'Incomplete push subscription. Endpoint, p256dh and auth are required.'
    ], 400);
}

if (strlen($endpoint) > 2000) {
    push_json([
        'success' => false,
        'error' => 'Push endpoint is too long.'
    ], 400);
}

if ($deviceName !== '') {
    $deviceName = substr($deviceName, 0, 255);
}

// Check whether this endpoint already exists.
$existingId = 0;

$stmt = mysqli_prepare(
    $conn,
    'SELECT id FROM teacher_push_subscriptions WHERE endpoint = ? LIMIT 1'
);

if ($stmt) {
    mysqli_stmt_bind_param($stmt, 's', $endpoint);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_bind_result($stmt, $existingIdValue);
    if (mysqli_stmt_fetch($stmt)) {
        $existingId = (int)$existingIdValue;
    }
    mysqli_stmt_close($stmt);
}

if ($existingId > 0) {
    $stmt = mysqli_prepare(
        $conn,
        'UPDATE teacher_push_subscriptions
         SET user_id = ?, faculty_id = ?, p256dh = ?, auth = ?,
             content_encoding = ?, device_name = ?, is_active = 1,
             updated_at = CURRENT_TIMESTAMP
         WHERE id = ?'
    );

    if (!$stmt) {
        push_json([
            'success' => false,
            'error' => 'Could not prepare subscription update: ' . mysqli_error($conn)
        ], 500);
    }

    mysqli_stmt_bind_param(
        $stmt,
        'iissssi',
        $userId,
        $facultyId,
        $p256dh,
        $auth,
        $contentEncoding,
        $deviceName,
        $existingId
    );

    if (!mysqli_stmt_execute($stmt)) {
        $error = mysqli_stmt_error($stmt);
        mysqli_stmt_close($stmt);
        push_json([
            'success' => false,
            'error' => 'Could not update push subscription: ' . $error
        ], 500);
    }

    mysqli_stmt_close($stmt);

} else {
    $stmt = mysqli_prepare(
        $conn,
        'INSERT INTO teacher_push_subscriptions
         (user_id, faculty_id, endpoint, p256dh, auth, content_encoding, device_name, is_active)
         VALUES (?, ?, ?, ?, ?, ?, ?, 1)'
    );

    if (!$stmt) {
        push_json([
            'success' => false,
            'error' => 'Could not prepare subscription insert: ' . mysqli_error($conn)
        ], 500);
    }

    mysqli_stmt_bind_param(
        $stmt,
        'iisssss',
        $userId,
        $facultyId,
        $endpoint,
        $p256dh,
        $auth,
        $contentEncoding,
        $deviceName
    );

    if (!mysqli_stmt_execute($stmt)) {
        $error = mysqli_stmt_error($stmt);
        mysqli_stmt_close($stmt);
        push_json([
            'success' => false,
            'error' => 'Could not save push subscription: ' . $error
        ], 500);
    }

    $existingId = (int)mysqli_insert_id($conn);
    mysqli_stmt_close($stmt);
}

push_json([
    'success' => true,
    'message' => 'Push subscription saved successfully.',
    'subscription_id' => $existingId,
    'faculty_id' => $facultyId
]);
