<?php

declare(strict_types=1);

/*
 * ============================================================
 * VAPID KEY GENERATOR FOR XAMPP / PHP 8.2
 * ============================================================
 */

$opensslConfig = 'C:\\xampp\\php\\extras\\ssl\\openssl.cnf';

if (!file_exists($opensslConfig)) {

    http_response_code(500);

    echo '<pre>';
    echo "ERROR: OpenSSL configuration file was not found.\n\n";
    echo "Expected:\n";
    echo $opensslConfig . "\n";
    echo '</pre>';

    exit;
}

/*
 * Tell OpenSSL exactly which configuration file to use.
 */
putenv('OPENSSL_CONF=' . $opensslConfig);

$_ENV['OPENSSL_CONF'] = $opensslConfig;

require_once __DIR__ . '/vendor/autoload.php';

use Minishlink\WebPush\VAPID;

echo '<pre>';

echo "========================================\n";
echo "AI UNIVERSITY TIMETABLE\n";
echo "VAPID KEY GENERATOR\n";
echo "========================================\n\n";

echo "OpenSSL config:\n";
echo $opensslConfig . "\n\n";

echo "OpenSSL version:\n";
echo OPENSSL_VERSION_TEXT . "\n\n";

try {

    $keys = VAPID::createVapidKeys();

    echo "========================================\n";
    echo "PUBLIC KEY\n";
    echo "========================================\n\n";

    echo $keys['publicKey'] . "\n\n";

    echo "========================================\n";
    echo "PRIVATE KEY\n";
    echo "========================================\n\n";

    echo $keys['privateKey'] . "\n\n";

    echo "========================================\n";
    echo "SUCCESS\n";
    echo "========================================\n";

    echo "\nSave these keys securely.\n";
    echo "Do NOT generate new keys every time.\n";

} catch (Throwable $e) {

    echo "========================================\n";
    echo "VAPID GENERATION FAILED\n";
    echo "========================================\n\n";

    echo "Message:\n";
    echo $e->getMessage() . "\n\n";

    echo "OpenSSL errors:\n";

    while ($error = openssl_error_string()) {
        echo $error . "\n";
    }

    echo "\nPHP OpenSSL extension:\n";

    echo extension_loaded('openssl')
        ? "Loaded\n"
        : "NOT LOADED\n";
}

echo '</pre>';