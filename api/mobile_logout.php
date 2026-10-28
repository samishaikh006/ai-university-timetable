<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Allow-Methods: POST, OPTIONS');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../config/database.php';

$header = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
$token = '';

if (preg_match('/^Bearer\s+(.+)$/i', trim($header), $matches)) {
    $token = trim($matches[1]);
}

if ($token !== '') {
    $tokenHash = hash('sha256', $token);
    $stmt = mysqli_prepare($conn, 'DELETE FROM mobile_sessions WHERE token_hash = ?');
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 's', $tokenHash);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }
}

echo json_encode([
    'success' => true,
    'message' => 'Logged out successfully.'
]);
?>
