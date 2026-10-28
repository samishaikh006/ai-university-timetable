<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use Minishlink\WebPush\VAPID;

header('Content-Type: application/json');

try {

    $config = require __DIR__ . '/config/push.php';

    $validated = VAPID::validate($config['VAPID']);

    echo json_encode([
        'success' => true,
        'publicKey' => rtrim(
            strtr(
                base64_encode($validated['publicKey']),
                '+/',
                '-_'
            ),
            '='
        )
    ]);

} catch (Throwable $e) {

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}