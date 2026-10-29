<?php

require_once __DIR__ . '/../config/database.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

/*
|--------------------------------------------------------------------------
| JSON response helper
|--------------------------------------------------------------------------
*/
function jsonResponse(
    bool $success,
    string $message = '',
    array $data = [],
    int $statusCode = 200
): void {
    http_response_code($statusCode);

    echo json_encode(
        array_merge(
            [
                'success' => $success,
                'message' => $message,
            ],
            $data
        ),
        JSON_UNESCAPED_UNICODE
    );

    exit;
}

/*
|--------------------------------------------------------------------------
| Get Bearer token
|--------------------------------------------------------------------------
*/
function getBearerToken(): ?string
{
    $headers = function_exists('getallheaders')
        ? getallheaders()
        : [];

    $authorization = '';

    foreach ($headers as $key => $value) {
        if (strtolower($key) === 'authorization') {
            $authorization = trim($value);
            break;
        }
    }

    if ($authorization === '' && isset($_SERVER['HTTP_AUTHORIZATION'])) {
        $authorization = trim($_SERVER['HTTP_AUTHORIZATION']);
    }

    if (
        $authorization !== '' &&
        preg_match('/Bearer\s+(.+)/i', $authorization, $matches)
    ) {
        return trim($matches[1]);
    }

    return null;
}

/*
|--------------------------------------------------------------------------
| Authenticate admin
|--------------------------------------------------------------------------
*/
$token = getBearerToken();

if (!$token) {
    jsonResponse(
        false,
        'Authorization token is required.',
        [],
        401
    );
}

/*
|--------------------------------------------------------------------------
| Check mobile session
|--------------------------------------------------------------------------
*/
$stmt = $conn->prepare("
    SELECT
        ms.user_id,
        ms.expires_at,
        u.username,
        u.email,
        u.full_name,
        u.role,
        u.status
    FROM mobile_sessions ms
    INNER JOIN users u
        ON u.user_id = ms.user_id
    WHERE ms.token_hash = ?
    LIMIT 1
");

if (!$stmt) {
    jsonResponse(
        false,
        'Failed to prepare authentication query.',
        [],
        500
    );
}

$tokenHash = hash('sha256', $token);
$stmt->bind_param('s', $tokenHash);
$stmt->execute();

$result = $stmt->get_result();
$user = $result->fetch_assoc();

$stmt->close();

if (!$user) {
    jsonResponse(
        false,
        'Invalid or expired session.',
        [],
        401
    );
}

if (
    isset($user['expires_at']) &&
    !empty($user['expires_at']) &&
    strtotime($user['expires_at']) < time()
) {
    jsonResponse(
        false,
        'Session has expired.',
        [],
        401
    );
}

if (strtolower((string)$user['status']) !== 'active') {
    jsonResponse(
        false,
        'User account is inactive.',
        [],
        403
    );
}

if (strtolower((string)$user['role']) !== 'admin') {
    jsonResponse(
        false,
        'Administrator access required.',
        [],
        403
    );
}

/*
|--------------------------------------------------------------------------
| Request method
|--------------------------------------------------------------------------
*/
$method = strtoupper($_SERVER['REQUEST_METHOD']);

/*
|--------------------------------------------------------------------------
| GET - List departments
|--------------------------------------------------------------------------
*/
if ($method === 'GET') {

    $search = trim($_GET['search'] ?? '');

    if ($search !== '') {

        $like = '%' . $search . '%';

        $stmt = $conn->prepare("
            SELECT
                department_id,
                department_name,
                status
            FROM departments
            WHERE department_name LIKE ?
            ORDER BY department_name ASC
        ");

        if (!$stmt) {
            jsonResponse(
                false,
                'Failed to prepare department search.',
                [],
                500
            );
        }

        $stmt->bind_param('s', $like);

    } else {

        $stmt = $conn->prepare("
            SELECT
                department_id,
                department_name,
                status
            FROM departments
            ORDER BY department_name ASC
        ");

        if (!$stmt) {
            jsonResponse(
                false,
                'Failed to prepare department query.',
                [],
                500
            );
        }
    }

    $stmt->execute();

    $result = $stmt->get_result();

    $departments = [];

    while ($row = $result->fetch_assoc()) {
        $departments[] = [
            'department_id' => (int)$row['department_id'],
            'department_name' => (string)$row['department_name'],
            'status' => (string)$row['status'],
        ];
    }

    $stmt->close();

    jsonResponse(
        true,
        'Departments loaded successfully.',
        [
            'departments' => $departments,
        ]
    );
}

/*
|--------------------------------------------------------------------------
| Read JSON body
|--------------------------------------------------------------------------
*/
$rawBody = file_get_contents('php://input');

$body = [];

if ($rawBody !== false && trim($rawBody) !== '') {

    $decoded = json_decode($rawBody, true);

    if (json_last_error() !== JSON_ERROR_NONE) {
        jsonResponse(
            false,
            'Invalid JSON request body.',
            [],
            400
        );
    }

    if (is_array($decoded)) {
        $body = $decoded;
    }
}

/*
|--------------------------------------------------------------------------
| POST - Add department
|--------------------------------------------------------------------------
*/
if ($method === 'POST') {

    $departmentName = trim(
        (string)($body['department_name'] ?? '')
    );

    if ($departmentName === '') {
        jsonResponse(
            false,
            'Department name is required.',
            [],
            422
        );
    }

    if (strlen($departmentName) > 255) {
        jsonResponse(
            false,
            'Department name is too long.',
            [],
            422
        );
    }

    /*
    | Check duplicate
    */
    $stmt = $conn->prepare("
        SELECT department_id
        FROM departments
        WHERE LOWER(TRIM(department_name)) = LOWER(TRIM(?))
        LIMIT 1
    ");

    if (!$stmt) {
        jsonResponse(
            false,
            'Failed to check duplicate department.',
            [],
            500
        );
    }

    $stmt->bind_param('s', $departmentName);
    $stmt->execute();

    $result = $stmt->get_result();
    $existing = $result->fetch_assoc();

    $stmt->close();

    if ($existing) {
        jsonResponse(
            false,
            'A department with this name already exists.',
            [],
            409
        );
    }

    /*
    | Insert
    */
    $status = 'Active';

    $stmt = $conn->prepare("
        INSERT INTO departments
        (
            department_name,
            status
        )
        VALUES
        (
            ?,
            ?
        )
    ");

    if (!$stmt) {
        jsonResponse(
            false,
            'Failed to prepare department insert.',
            [],
            500
        );
    }

    $stmt->bind_param(
        'ss',
        $departmentName,
        $status
    );

    if (!$stmt->execute()) {

        $error = $stmt->error;

        $stmt->close();

        jsonResponse(
            false,
            'Failed to add department: ' . $error,
            [],
            500
        );
    }

    $departmentId = $stmt->insert_id;

    $stmt->close();

    jsonResponse(
        true,
        'Department added successfully.',
        [
            'department' => [
                'department_id' => (int)$departmentId,
                'department_name' => $departmentName,
                'status' => $status,
            ],
        ],
        201
    );
}

/*
|--------------------------------------------------------------------------
| PUT - Update department
|--------------------------------------------------------------------------
*/
if ($method === 'PUT') {

    $departmentId = (int)($body['department_id'] ?? 0);

    $departmentName = trim(
        (string)($body['department_name'] ?? '')
    );

    $status = trim(
        (string)($body['status'] ?? 'Active')
    );

    if ($departmentId <= 0) {
        jsonResponse(
            false,
            'Valid department_id is required.',
            [],
            422
        );
    }

    if ($departmentName === '') {
        jsonResponse(
            false,
            'Department name is required.',
            [],
            422
        );
    }

    if (!in_array($status, ['Active', 'Inactive'], true)) {
        jsonResponse(
            false,
            'Status must be Active or Inactive.',
            [],
            422
        );
    }

    /*
    | Check department exists
    */
    $stmt = $conn->prepare("
        SELECT department_id
        FROM departments
        WHERE department_id = ?
        LIMIT 1
    ");

    if (!$stmt) {
        jsonResponse(
            false,
            'Failed to check department.',
            [],
            500
        );
    }

    $stmt->bind_param('i', $departmentId);
    $stmt->execute();

    $result = $stmt->get_result();
    $existingDepartment = $result->fetch_assoc();

    $stmt->close();

    if (!$existingDepartment) {
        jsonResponse(
            false,
            'Department not found.',
            [],
            404
        );
    }

    /*
    | Check duplicate name excluding current department
    */
    $stmt = $conn->prepare("
        SELECT department_id
        FROM departments
        WHERE LOWER(TRIM(department_name)) = LOWER(TRIM(?))
          AND department_id != ?
        LIMIT 1
    ");

    if (!$stmt) {
        jsonResponse(
            false,
            'Failed to check duplicate department.',
            [],
            500
        );
    }

    $stmt->bind_param(
        'si',
        $departmentName,
        $departmentId
    );

    $stmt->execute();

    $result = $stmt->get_result();
    $duplicate = $result->fetch_assoc();

    $stmt->close();

    if ($duplicate) {
        jsonResponse(
            false,
            'Another department already uses this name.',
            [],
            409
        );
    }

    /*
    | Update
    */
    $stmt = $conn->prepare("
        UPDATE departments
        SET
            department_name = ?,
            status = ?
        WHERE department_id = ?
    ");

    if (!$stmt) {
        jsonResponse(
            false,
            'Failed to prepare department update.',
            [],
            500
        );
    }

    $stmt->bind_param(
        'ssi',
        $departmentName,
        $status,
        $departmentId
    );

    if (!$stmt->execute()) {

        $error = $stmt->error;

        $stmt->close();

        jsonResponse(
            false,
            'Failed to update department: ' . $error,
            [],
            500
        );
    }

    $stmt->close();

    jsonResponse(
        true,
        'Department updated successfully.',
        [
            'department' => [
                'department_id' => $departmentId,
                'department_name' => $departmentName,
                'status' => $status,
            ],
        ]
    );
}

/*
|--------------------------------------------------------------------------
| DELETE - Delete department
|--------------------------------------------------------------------------
*/
if ($method === 'DELETE') {

    $departmentId = (int)(
        $body['department_id']
        ?? $_GET['department_id']
        ?? 0
    );

    if ($departmentId <= 0) {
        jsonResponse(
            false,
            'Valid department_id is required.',
            [],
            422
        );
    }

    /*
    | Check department exists
    */
    $stmt = $conn->prepare("
        SELECT
            department_id,
            department_name
        FROM departments
        WHERE department_id = ?
        LIMIT 1
    ");

    if (!$stmt) {
        jsonResponse(
            false,
            'Failed to check department.',
            [],
            500
        );
    }

    $stmt->bind_param('i', $departmentId);
    $stmt->execute();

    $result = $stmt->get_result();
    $department = $result->fetch_assoc();

    $stmt->close();

    if (!$department) {
        jsonResponse(
            false,
            'Department not found.',
            [],
            404
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Check semesters
    |--------------------------------------------------------------------------
    */
    $dependencies = [];

    $stmt = $conn->prepare("
        SELECT COUNT(*) AS total
        FROM semesters
        WHERE department_id = ?
    ");

    if ($stmt) {
        $stmt->bind_param('i', $departmentId);
        $stmt->execute();

        $row = $stmt->get_result()->fetch_assoc();

        if ((int)$row['total'] > 0) {
            $dependencies['semesters'] = (int)$row['total'];
        }

        $stmt->close();
    }

    /*
    |--------------------------------------------------------------------------
    | Check students
    |--------------------------------------------------------------------------
    */
    $stmt = $conn->prepare("
        SELECT COUNT(*) AS total
        FROM students
        WHERE department_id = ?
    ");

    if ($stmt) {
        $stmt->bind_param('i', $departmentId);
        $stmt->execute();

        $row = $stmt->get_result()->fetch_assoc();

        if ((int)$row['total'] > 0) {
            $dependencies['students'] = (int)$row['total'];
        }

        $stmt->close();
    }

    /*
    |--------------------------------------------------------------------------
    | Stop deletion if related records exist
    |--------------------------------------------------------------------------
    */
    if (!empty($dependencies)) {

        $parts = [];

        foreach ($dependencies as $table => $count) {
            $parts[] = ucfirst($table) . ': ' . $count;
        }

        jsonResponse(
            false,
            'This department cannot be deleted because it is being used by existing records.',
            [
                'dependencies' => $dependencies,
                'details' => implode(', ', $parts),
            ],
            409
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Delete
    |--------------------------------------------------------------------------
    */
    $stmt = $conn->prepare("
        DELETE FROM departments
        WHERE department_id = ?
    ");

    if (!$stmt) {
        jsonResponse(
            false,
            'Failed to prepare department deletion.',
            [],
            500
        );
    }

    $stmt->bind_param('i', $departmentId);

    if (!$stmt->execute()) {

        $error = $stmt->error;

        $stmt->close();

        jsonResponse(
            false,
            'Failed to delete department: ' . $error,
            [],
            500
        );
    }

    $stmt->close();

    jsonResponse(
        true,
        'Department deleted successfully.'
    );
}

/*
|--------------------------------------------------------------------------
| Unsupported method
|--------------------------------------------------------------------------
*/
jsonResponse(
    false,
    'Unsupported request method.',
    [],
    405
);