
<?php

$host = getenv('DB_HOST') ?: 'localhost';
$user = getenv('DB_USER') ?: 'root';
$password = getenv('DB_PASSWORD') ?: 'ltAkX64aB9wq5cj0';
$database = getenv('DB_NAME') ?: 'university_timetable';
$port = (int) (getenv('DB_PORT') ?: 3306);

$conn = mysqli_init();

if (!$conn) {
    error_log("Database initialization failed.");
    http_response_code(500);
    die("Database connection failed.");
}

mysqli_options($conn, MYSQLI_OPT_CONNECT_TIMEOUT, 10);

$isCloud = !in_array($host, ['localhost', '127.0.0.1'], true);

if ($isCloud) {
    mysqli_ssl_set(
        $conn,
        null,
        null,
        '/etc/ssl/certs/ca-certificates.crt',
        null,
        null
    );

    $flags = MYSQLI_CLIENT_SSL;
} else {
    $flags = 0;
}

if (!mysqli_real_connect(
    $conn,
    $host,
    $user,
    $password,
    $database,
    $port,
    null,
    $flags
)) {
    error_log("Database connection failed: " . mysqli_connect_error());
    http_response_code(500);
    die("Database connection failed. Please check the server configuration.");
}

mysqli_set_charset($conn, 'utf8mb4');

?>
