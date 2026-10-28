<?php

/**
 * AI University Timetable System
 * Admin - Student Management
 *
 * This file is included inside dashboard.php.
 * Therefore it DOES NOT include header.php or sidebar.php.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/database.php';


/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

function e($value): string
{
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        'UTF-8'
    );
}


/*
|--------------------------------------------------------------------------
| Page Message
|--------------------------------------------------------------------------
*/

$message = '';
$messageType = 'success';


/*
|--------------------------------------------------------------------------
| Set Message
|--------------------------------------------------------------------------
*/

function setStudentMessage(
    string $text,
    string $type = 'success'
): void {
    global $message, $messageType;

    $message = $text;
    $messageType = $type;
}


/*
|--------------------------------------------------------------------------
| Check Student Email
|--------------------------------------------------------------------------
*/

function studentEmailExists(
    mysqli $conn,
    string $email,
    int $excludeStudentId = 0
): bool {

    $stmt = $conn->prepare(
        "SELECT student_id
         FROM students
         WHERE LOWER(email) = LOWER(?)
         AND student_id <> ?
         LIMIT 1"
    );

    if (!$stmt) {
        throw new Exception(
            'Unable to check student email: ' . $conn->error
        );
    }

    $stmt->bind_param(
        'si',
        $email,
        $excludeStudentId
    );

    $stmt->execute();

    $result = $stmt->get_result();

    $exists = $result->num_rows > 0;

    $stmt->close();

    return $exists;
}


/*
|--------------------------------------------------------------------------
| Check User Email
|--------------------------------------------------------------------------
*/

function userEmailExists(
    mysqli $conn,
    string $email,
    int $excludeStudentId = 0
): bool {

    $stmt = $conn->prepare(
        "SELECT user_id
         FROM users
         WHERE LOWER(email) = LOWER(?)
         AND NOT (
             student_id = ?
             AND role = 'student'
         )
         LIMIT 1"
    );

    if (!$stmt) {
        throw new Exception(
            'Unable to check account email: ' . $conn->error
        );
    }

    $stmt->bind_param(
        'si',
        $email,
        $excludeStudentId
    );

    $stmt->execute();

    $result = $stmt->get_result();

    $exists = $result->num_rows > 0;

    $stmt->close();

    return $exists;
}


/*
|--------------------------------------------------------------------------
| Check Roll Number
|--------------------------------------------------------------------------
*/

function studentRollExists(
    mysqli $conn,
    string $rollNo,
    int $excludeStudentId = 0
): bool {

    $stmt = $conn->prepare(
        "SELECT student_id
         FROM students
         WHERE LOWER(roll_no) = LOWER(?)
         AND student_id <> ?
         LIMIT 1"
    );

    if (!$stmt) {
        throw new Exception(
            'Unable to check roll number: ' . $conn->error
        );
    }

    $stmt->bind_param(
        'si',
        $rollNo,
        $excludeStudentId
    );

    $stmt->execute();

    $result = $stmt->get_result();

    $exists = $result->num_rows > 0;

    $stmt->close();

    return $exists;
}


/*
|--------------------------------------------------------------------------
| Handle POST Actions
|--------------------------------------------------------------------------
*/

$action = $_POST['action'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    /*
    |--------------------------------------------------------------------------
    | ADD STUDENT
    |--------------------------------------------------------------------------
    */

    if ($action === 'add_student') {

        $rollNo = trim($_POST['roll_no'] ?? '');
        $name = trim($_POST['name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';

        $departmentId = (int)(
            $_POST['department_id'] ?? 0
        );

        $semesterId = (int)(
            $_POST['semester_id'] ?? 0
        );

        $division = trim(
            $_POST['division'] ?? ''
        );

        $section = trim(
            $_POST['section'] ?? ''
        );


        /*
        |--------------------------------------------------------------------------
        | Validation
        |--------------------------------------------------------------------------
        */

        if (
            $rollNo === '' ||
            $name === '' ||
            $email === '' ||
            $password === ''
        ) {

            setStudentMessage(
                'Please fill all required fields.',
                'danger'
            );

        } elseif (
            !filter_var(
                $email,
                FILTER_VALIDATE_EMAIL
            )
        ) {

            setStudentMessage(
                'Please enter a valid email address.',
                'danger'
            );

        } elseif (
            $departmentId <= 0 ||
            $semesterId <= 0
        ) {

            setStudentMessage(
                'Please select department and semester.',
                'danger'
            );

        } elseif (
            strlen($password) < 6
        ) {

            setStudentMessage(
                'Password must contain at least 6 characters.',
                'danger'
            );

        } else {

            try {

                /*
                |--------------------------------------------------------------------------
                | Duplicate Roll
                |--------------------------------------------------------------------------
                */

                if (
                    studentRollExists(
                        $conn,
                        $rollNo
                    )
                ) {

                    throw new Exception(
                        'This roll number already exists.'
                    );
                }


                /*
                |--------------------------------------------------------------------------
                | Duplicate Student Email
                |--------------------------------------------------------------------------
                */

                if (
                    studentEmailExists(
                        $conn,
                        $email
                    )
                ) {

                    throw new Exception(
                        'A student already uses this email address.'
                    );
                }


                /*
                |--------------------------------------------------------------------------
                | Duplicate User Email
                |--------------------------------------------------------------------------
                */

                if (
                    userEmailExists(
                        $conn,
                        $email
                    )
                ) {

                    throw new Exception(
                        'A user account already uses this email address.'
                    );
                }


                /*
                |--------------------------------------------------------------------------
                | Optional Values
                |--------------------------------------------------------------------------
                */

                $divisionValue =
                    $division !== ''
                        ? $division
                        : null;

                $sectionValue =
                    $section !== ''
                        ? $section
                        : null;


                /*
                |--------------------------------------------------------------------------
                | Start Transaction
                |--------------------------------------------------------------------------
                */

                $conn->begin_transaction();


                /*
                |--------------------------------------------------------------------------
                | Create Student
                |--------------------------------------------------------------------------
                */

                $stmt = $conn->prepare(
                    "INSERT INTO students
                    (
                        roll_no,
                        name,
                        email,
                        department_id,
                        program_id,
                        semester_id,
                        division,
                        section
                    )
                    VALUES
                    (?, ?, ?, ?, NULL, ?, ?, ?)"
                );

               if (!$stmt) {
    throw new Exception(
        'Unable to prepare student creation.'
    );
}

                $stmt->bind_param(
                    'sssisss',
                    $rollNo,
                    $name,
                    $email,
                    $departmentId,
                    $semesterId,
                    $divisionValue,
                    $sectionValue
                );

                if (!$stmt->execute()) {

                    $error = $stmt->error;

                    $stmt->close();

                    throw new Exception(
                        'Student could not be created: ' .
                        $error
                    );
                }

                $studentId = $stmt->insert_id;

                $stmt->close();


                /*
                |--------------------------------------------------------------------------
                | Create Login Account
                |--------------------------------------------------------------------------
                */

                $username = $rollNo;

                $passwordHash = password_hash(
                    $password,
                    PASSWORD_DEFAULT
                );

                $role = 'student';

                $status = 'Active';


                $stmt = $conn->prepare(
                    "INSERT INTO users
                    (
                        username,
                        email,
                        full_name,
                        password_hash,
                        role,
                        student_id,
                        status
                    )
                    VALUES
                    (?, ?, ?, ?, ?, ?, ?)"
                );

                if (!$stmt) {
                    throw new Exception(
                        'Unable to prepare login account: ' .
                        'Database operation failed'
                    );
                }

                $stmt->bind_param(
                    'sssssis',
                    $username,
                    $email,
                    $name,
                    $passwordHash,
                    $role,
                    $studentId,
                    $status
                );

                if (!$stmt->execute()) {

                    $error = $stmt->error;

                    $stmt->close();

                    throw new Exception(
                        'Login account could not be created: ' .
                        $error
                    );
                }

                $stmt->close();


                /*
                |--------------------------------------------------------------------------
                | Commit
                |--------------------------------------------------------------------------
                */

                $conn->commit();


                setStudentMessage(
                    'Student and login account created successfully.',
                    'success'
                );

            } catch (Throwable $e) {

                /*
                |--------------------------------------------------------------------------
                | Rollback
                |--------------------------------------------------------------------------
                */

                try {
    $conn->rollback();
} catch (Throwable $rollbackError) {
    // Ignore rollback error.
}


                setStudentMessage(
                    $e->getMessage(),
                    'danger'
                );
            }
        }
    }


    /*
    |--------------------------------------------------------------------------
    | EDIT STUDENT
    |--------------------------------------------------------------------------
    */

    elseif ($action === 'edit_student') {

        $studentId = (int)(
            $_POST['student_id'] ?? 0
        );

        $rollNo = trim(
            $_POST['roll_no'] ?? ''
        );

        $name = trim(
            $_POST['name'] ?? ''
        );

        $email = trim(
            $_POST['email'] ?? ''
        );

        $departmentId = (int)(
            $_POST['department_id'] ?? 0
        );

        $semesterId = (int)(
            $_POST['semester_id'] ?? 0
        );

        $division = trim(
            $_POST['division'] ?? ''
        );

        $section = trim(
            $_POST['section'] ?? ''
        );

        $newPassword = $_POST['password'] ?? '';


        /*
        |--------------------------------------------------------------------------
        | Validation
        |--------------------------------------------------------------------------
        */

        if (
            $studentId <= 0 ||
            $rollNo === '' ||
            $name === '' ||
            $email === ''
        ) {

            setStudentMessage(
                'Invalid student information.',
                'danger'
            );

        } elseif (
            !filter_var(
                $email,
                FILTER_VALIDATE_EMAIL
            )
        ) {

            setStudentMessage(
                'Please enter a valid email address.',
                'danger'
            );

        } elseif (
            $departmentId <= 0 ||
            $semesterId <= 0
        ) {

            setStudentMessage(
                'Please select department and semester.',
                'danger'
            );

        } elseif (
            $newPassword !== '' &&
            strlen($newPassword) < 6
        ) {

            setStudentMessage(
                'New password must contain at least 6 characters.',
                'danger'
            );

        } else {

            try {

                /*
                |--------------------------------------------------------------------------
                | Check Student Exists
                |--------------------------------------------------------------------------
                */

                $stmt = $conn->prepare(
                    "SELECT student_id
                     FROM students
                     WHERE student_id = ?
                     LIMIT 1"
                );

                if (!$stmt) {
                    throw new Exception(
                        'Unable to verify student.'
                    );
                }

                $stmt->bind_param(
                    'i',
                    $studentId
                );

                $stmt->execute();

                $result = $stmt->get_result();

                if ($result->num_rows === 0) {

                    $stmt->close();

                    throw new Exception(
                        'Student was not found.'
                    );
                }

                $stmt->close();


                /*
                |--------------------------------------------------------------------------
                | Duplicate Roll
                |--------------------------------------------------------------------------
                */

                if (
                    studentRollExists(
                        $conn,
                        $rollNo,
                        $studentId
                    )
                ) {

                    throw new Exception(
                        'Another student already uses this roll number.'
                    );
                }


                /*
                |--------------------------------------------------------------------------
                | Duplicate Student Email
                |--------------------------------------------------------------------------
                */

                if (
                    studentEmailExists(
                        $conn,
                        $email,
                        $studentId
                    )
                ) {

                    throw new Exception(
                        'Another student already uses this email address.'
                    );
                }


                /*
                |--------------------------------------------------------------------------
                | Duplicate User Email
                |--------------------------------------------------------------------------
                */

                if (
                    userEmailExists(
                        $conn,
                        $email,
                        $studentId
                    )
                ) {

                    throw new Exception(
                        'Another user account already uses this email address.'
                    );
                }


                /*
                |--------------------------------------------------------------------------
                | Optional Values
                |--------------------------------------------------------------------------
                */

                $divisionValue =
                    $division !== ''
                        ? $division
                        : null;

                $sectionValue =
                    $section !== ''
                        ? $section
                        : null;


                /*
                |--------------------------------------------------------------------------
                | Start Transaction
                |--------------------------------------------------------------------------
                */

                $conn->begin_transaction();


                /*
                |--------------------------------------------------------------------------
                | Update Student
                |--------------------------------------------------------------------------
                */

                $stmt = $conn->prepare(
                    "UPDATE students
                     SET
                        roll_no = ?,
                        name = ?,
                        email = ?,
                        department_id = ?,
                        semester_id = ?,
                        division = ?,
                        section = ?
                     WHERE student_id = ?"
                );

                if (!$stmt) {
    throw new Exception(
        'Unable to prepare student update.'
    );
}

                $stmt->bind_param(
                    'sssisssi',
                    $rollNo,
                    $name,
                    $email,
                    $departmentId,
                    $semesterId,
                    $divisionValue,
                    $sectionValue,
                    $studentId
                );

                if (!$stmt->execute()) {

                    $error = $stmt->error;

                    $stmt->close();

                    throw new Exception(
                        'Student update failed: ' .
                        $error
                    );
                }

                $stmt->close();


                /*
                |--------------------------------------------------------------------------
                | Find Linked Student User
                |--------------------------------------------------------------------------
                */

                $stmt = $conn->prepare(
                    "SELECT user_id
                     FROM users
                     WHERE student_id = ?
                     AND role = 'student'
                     LIMIT 1"
                );

                if (!$stmt) {
                    throw new Exception(
                        'Unable to find student login account.'
                    );
                }

                $stmt->bind_param(
                    'i',
                    $studentId
                );

                $stmt->execute();

                $userResult = $stmt->get_result();

                $user = $userResult->fetch_assoc();

                $stmt->close();


                /*
                |--------------------------------------------------------------------------
                | Update Existing User
                |--------------------------------------------------------------------------
                */

                if ($user) {

                    $userId = (int)$user['user_id'];


                    if ($newPassword !== '') {

                        /*
                        |--------------------------------------------------------------------------
                        | New Password Provided
                        |--------------------------------------------------------------------------
                        */

                        $passwordHash = password_hash(
                            $newPassword,
                            PASSWORD_DEFAULT
                        );

                        $stmt = $conn->prepare(
                            "UPDATE users
                             SET
                                username = ?,
                                email = ?,
                                full_name = ?,
                                password_hash = ?
                             WHERE user_id = ?
                             AND student_id = ?
                             AND role = 'student'"
                        );

                        if (!$stmt) {
                            throw new Exception(
                                'Unable to prepare login account update.'
                            );
                        }

                        $stmt->bind_param(
                            'ssssii',
                            $rollNo,
                            $email,
                            $name,
                            $passwordHash,
                            $userId,
                            $studentId
                        );

                    } else {

                        /*
                        |--------------------------------------------------------------------------
                        | No New Password
                        | Keep Existing Password
                        |--------------------------------------------------------------------------
                        */

                        $stmt = $conn->prepare(
                            "UPDATE users
                             SET
                                username = ?,
                                email = ?,
                                full_name = ?
                             WHERE user_id = ?
                             AND student_id = ?
                             AND role = 'student'"
                        );

                        if (!$stmt) {
                            throw new Exception(
                                'Unable to prepare login account update.'
                            );
                        }

                        $stmt->bind_param(
                            'sssii',
                            $rollNo,
                            $email,
                            $name,
                            $userId,
                            $studentId
                        );
                    }


                    if (!$stmt->execute()) {

                        $error = $stmt->error;

                        $stmt->close();

                        throw new Exception(
                            'Login account update failed: ' .
                            $error
                        );
                    }

                    $stmt->close();


                } else {

                    /*
                    |--------------------------------------------------------------------------
                    | No Login Account Exists
                    |--------------------------------------------------------------------------
                    */

                    if ($newPassword === '') {

                        throw new Exception(
                            'Student details were updated, but no login account exists. Enter a new password to create the login account.'
                        );
                    }


                    /*
                    |--------------------------------------------------------------------------
                    | Create Missing Login Account
                    |--------------------------------------------------------------------------
                    */

                    $username = $rollNo;

                    $passwordHash = password_hash(
                        $newPassword,
                        PASSWORD_DEFAULT
                    );

                    $role = 'student';

                    $status = 'Active';


                    $stmt = $conn->prepare(
                        "INSERT INTO users
                        (
                            username,
                            email,
                            full_name,
                            password_hash,
                            role,
                            student_id,
                            status
                        )
                        VALUES
                        (?, ?, ?, ?, ?, ?, ?)"
                    );

                    if (!$stmt) {
                        throw new Exception(
                            'Unable to create missing login account.'
                        );
                    }

                    $stmt->bind_param(
                        'sssssis',
                        $username,
                        $email,
                        $name,
                        $passwordHash,
                        $role,
                        $studentId,
                        $status
                    );

                    if (!$stmt->execute()) {

                        $error = $stmt->error;

                        $stmt->close();

                        throw new Exception(
                            'Login account could not be created: ' .
                            $error
                        );
                    }

                    $stmt->close();
                }


                /*
                |--------------------------------------------------------------------------
                | Commit
                |--------------------------------------------------------------------------
                */

                $conn->commit();


                if ($newPassword !== '') {

                    setStudentMessage(
                        'Student details and password updated successfully.',
                        'success'
                    );

                } else {

                    setStudentMessage(
                        'Student details updated successfully. Existing password was kept.',
                        'success'
                    );
                }

            } catch (Throwable $e) {

                try {
                    $conn->rollback();
                } catch (Throwable $rollbackError) {
                    // Ignore rollback error.
                }

                setStudentMessage(
                    $e->getMessage(),
                    'danger'
                );
            }
        }
    }


    /*
    |--------------------------------------------------------------------------
    | DELETE STUDENT
    |--------------------------------------------------------------------------
    */

    elseif ($action === 'delete_student') {

        $studentId = (int)(
            $_POST['student_id'] ?? 0
        );


        if ($studentId <= 0) {

            setStudentMessage(
                'Invalid student ID.',
                'danger'
            );

        } else {

            try {

                $conn->begin_transaction();


                /*
                |--------------------------------------------------------------------------
                | Delete Linked User
                |--------------------------------------------------------------------------
                */

                $stmt = $conn->prepare(
                    "DELETE FROM users
                     WHERE student_id = ?
                     AND role = 'student'"
                );

                if (!$stmt) {
                    throw new Exception(
                        'Unable to prepare login account deletion.'
                    );
                }

                $stmt->bind_param(
                    'i',
                    $studentId
                );

                if (!$stmt->execute()) {

                    $error = $stmt->error;

                    $stmt->close();

                    throw new Exception(
                        'Login account could not be deleted: ' .
                        $error
                    );
                }

                $stmt->close();


                /*
                |--------------------------------------------------------------------------
                | Delete Student
                |--------------------------------------------------------------------------
                */

                $stmt = $conn->prepare(
                    "DELETE FROM students
                     WHERE student_id = ?"
                );

                if (!$stmt) {
                    throw new Exception(
                        'Unable to prepare student deletion.'
                    );
                }

                $stmt->bind_param(
                    'i',
                    $studentId
                );

                if (!$stmt->execute()) {

                    $error = $stmt->error;

                    $stmt->close();

                    throw new Exception(
                        'Student could not be deleted: ' .
                        $error
                    );
                }

                if ($stmt->affected_rows === 0) {

                    $stmt->close();

                    throw new Exception(
                        'Student was not found.'
                    );
                }

                $stmt->close();


                /*
                |--------------------------------------------------------------------------
                | Commit
                |--------------------------------------------------------------------------
                */

                $conn->commit();


                setStudentMessage(
                    'Student and linked login account deleted successfully.',
                    'success'
                );

            } catch (Throwable $e) {

                try {
                    $conn->rollback();
                } catch (Throwable $rollbackError) {
                    // Ignore rollback error.
                }

                setStudentMessage(
                    $e->getMessage(),
                    'danger'
                );
            }
        }
    }
}


/*
|--------------------------------------------------------------------------
| Get Search / Filters
|--------------------------------------------------------------------------
*/

$search = trim(
    $_GET['search'] ?? ''
);

$filterDepartment = (int)(
    $_GET['department_id'] ?? 0
);

$filterSemester = (int)(
    $_GET['semester_id'] ?? 0
);


/*
|--------------------------------------------------------------------------
| Load Departments
|--------------------------------------------------------------------------
*/

$departments = [];

$result = $conn->query(
    "SELECT
        department_id,
        department_name,
        department_code
     FROM departments
     WHERE status = 'Active'
     ORDER BY department_name"
);

if ($result) {

    while ($row = $result->fetch_assoc()) {

        $departments[] = $row;
    }
}


/*
|--------------------------------------------------------------------------
| Load Semesters
|--------------------------------------------------------------------------
*/

$semesters = [];

$result = $conn->query(
    "SELECT
        semester_id,
        department_id,
        semester_number,
        academic_year
     FROM semesters
     ORDER BY department_id, semester_number"
);

if ($result) {

    while ($row = $result->fetch_assoc()) {

        $semesters[] = $row;
    }
}


/*
|--------------------------------------------------------------------------
| Load Students
|--------------------------------------------------------------------------
*/

$students = [];

$sql = "
    SELECT
        s.student_id,
        s.roll_no,
        s.name,
        s.email,
        s.department_id,
        s.program_id,
        s.semester_id,
        s.division,
        s.section,

        d.department_name,
        d.department_code,

        sem.semester_number,
        sem.academic_year,

        u.user_id,
        u.username,
        u.status AS account_status

    FROM students s

    LEFT JOIN departments d
        ON d.department_id = s.department_id

    LEFT JOIN semesters sem
        ON sem.semester_id = s.semester_id

    LEFT JOIN users u
        ON u.student_id = s.student_id
        AND u.role = 'student'

    WHERE 1 = 1
";


$params = [];
$types = '';


/*
|--------------------------------------------------------------------------
| Search
|--------------------------------------------------------------------------
*/

if ($search !== '') {

    $sql .= "
        AND (
            s.name LIKE ?
            OR s.roll_no LIKE ?
            OR s.email LIKE ?
        )
    ";

    $searchValue = '%' . $search . '%';

    $params[] = $searchValue;
    $params[] = $searchValue;
    $params[] = $searchValue;

    $types .= 'sss';
}


/*
|--------------------------------------------------------------------------
| Department Filter
|--------------------------------------------------------------------------
*/

if ($filterDepartment > 0) {

    $sql .= "
        AND s.department_id = ?
    ";

    $params[] = $filterDepartment;

    $types .= 'i';
}


/*
|--------------------------------------------------------------------------
| Semester Filter
|--------------------------------------------------------------------------
*/

if ($filterSemester > 0) {

    $sql .= "
        AND s.semester_id = ?
    ";

    $params[] = $filterSemester;

    $types .= 'i';
}


$sql .= "
    ORDER BY
        s.name ASC,
        s.roll_no ASC
";


$stmt = $conn->prepare($sql);

if ($stmt) {

    if (!empty($params)) {

        $stmt->bind_param(
            $types,
            ...$params
        );
    }

    $stmt->execute();

    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {

        $students[] = $row;
    }

    $stmt->close();
}


/*
|--------------------------------------------------------------------------
| Count
|--------------------------------------------------------------------------
*/

$studentCount = count($students);

?>

<style>

.students-page {
    padding: 24px;
}

.students-page .page-title {
    font-size: 28px;
    font-weight: 800;
    margin-bottom: 5px;
    color: #111827;
}

.students-page .page-subtitle {
    color: #64748b;
    margin-bottom: 24px;
}

.student-card {
    background: #ffffff;
    border: 1px solid #e5e7eb;
    border-radius: 16px;
    box-shadow: 0 4px 18px rgba(15, 23, 42, 0.05);
    margin-bottom: 22px;
}

.student-card-header {
    padding: 18px 22px;
    border-bottom: 1px solid #e5e7eb;
    font-weight: 800;
}

.student-card-body {
    padding: 22px;
}

.student-form-label {
    font-size: 13px;
    font-weight: 700;
    color: #334155;
    margin-bottom: 7px;
}

.student-form-control {
    width: 100%;
    border: 1px solid #dbe2ea;
    border-radius: 9px;
    padding: 11px 13px;
    background: #fff;
    color: #0f172a;
}

.student-form-control:focus {
    outline: none;
    border-color: #315ee7;
    box-shadow: 0 0 0 3px rgba(49, 94, 231, 0.12);
}

.student-btn-primary {
    background: #315ee7;
    color: #fff;
    border: 0;
    border-radius: 9px;
    padding: 11px 18px;
    font-weight: 700;
    cursor: pointer;
}

.student-btn-primary:hover {
    background: #244ed0;
}

.student-btn-secondary {
    background: #f1f5f9;
    color: #334155;
    border: 1px solid #e2e8f0;
    border-radius: 9px;
    padding: 9px 14px;
    font-weight: 700;
    cursor: pointer;
}

.student-btn-danger {
    background: #fee2e2;
    color: #b91c1c;
    border: 1px solid #fecaca;
    border-radius: 9px;
    padding: 9px 14px;
    font-weight: 700;
    cursor: pointer;
}

.student-table-wrap {
    overflow-x: auto;
}

.student-table {
    width: 100%;
    border-collapse: collapse;
}

.student-table th {
    background: #f8fafc;
    color: #475569;
    font-size: 12px;
    text-transform: uppercase;
    letter-spacing: .04em;
    padding: 14px;
    text-align: left;
    border-bottom: 1px solid #e5e7eb;
}

.student-table td {
    padding: 14px;
    border-bottom: 1px solid #eef2f7;
    vertical-align: middle;
}

.student-table tr:hover {
    background: #fafcff;
}

.student-name {
    font-weight: 800;
    color: #0f172a;
}

.student-muted {
    color: #64748b;
    font-size: 13px;
}

.student-badge {
    display: inline-flex;
    align-items: center;
    padding: 5px 9px;
    border-radius: 999px;
    font-size: 12px;
    font-weight: 700;
}

.student-badge-active {
    background: #dcfce7;
    color: #166534;
}

.student-badge-inactive {
    background: #fee2e2;
    color: #991b1b;
}

.student-empty {
    padding: 55px 20px;
    text-align: center;
    color: #64748b;
}

.student-empty-icon {
    font-size: 42px;
    margin-bottom: 10px;
}

.student-actions {
    display: flex;
    gap: 7px;
    flex-wrap: wrap;
}

.student-filter-grid {
    display: grid;
    grid-template-columns: 2fr 1fr 1fr auto;
    gap: 14px;
    align-items: end;
}

.student-add-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 16px;
}

.student-full {
    grid-column: 1 / -1;
}

.student-alert {
    border-radius: 10px;
    padding: 13px 16px;
    margin-bottom: 20px;
    font-weight: 600;
}

.student-alert-success {
    background: #dcfce7;
    color: #166534;
    border: 1px solid #bbf7d0;
}

.student-alert-danger {
    background: #fee2e2;
    color: #991b1b;
    border: 1px solid #fecaca;
}

.student-alert-warning {
    background: #fef3c7;
    color: #92400e;
    border: 1px solid #fde68a;
}

.student-modal {
    position: fixed;
    inset: 0;
    background: rgba(15, 23, 42, .55);
    display: none;
    align-items: center;
    justify-content: center;
    z-index: 9999;
    padding: 20px;
}

.student-modal.show {
    display: flex;
}

.student-modal-box {
    width: min(800px, 100%);
    max-height: 90vh;
    overflow-y: auto;
    background: white;
    border-radius: 18px;
    box-shadow: 0 25px 70px rgba(0, 0, 0, .25);
}

.student-modal-header {
    padding: 20px 22px;
    border-bottom: 1px solid #e5e7eb;
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.student-modal-title {
    font-size: 20px;
    font-weight: 800;
}

.student-modal-close {
    border: 0;
    background: transparent;
    font-size: 25px;
    cursor: pointer;
    color: #64748b;
}

.student-modal-body {
    padding: 22px;
}

.student-modal-footer {
    padding: 18px 22px;
    border-top: 1px solid #e5e7eb;
    display: flex;
    justify-content: flex-end;
    gap: 10px;
}

@media (max-width: 1000px) {

    .student-filter-grid {
        grid-template-columns: 1fr 1fr;
    }

    .student-add-grid {
        grid-template-columns: 1fr 1fr;
    }
}

@media (max-width: 650px) {

    .students-page {
        padding: 14px;
    }

    .student-filter-grid,
    .student-add-grid {
        grid-template-columns: 1fr;
    }

    .student-full {
        grid-column: auto;
    }
}

</style>


<div class="students-page">

    <div class="page-title">
        Student Management
    </div>

    <div class="page-subtitle">
        Create, update and manage student accounts and login credentials.
    </div>


    <?php if ($message !== ''): ?>

        <div class="student-alert student-alert-<?=
            e($messageType)
        ?>">
            <?= e($message) ?>
        </div>

    <?php endif; ?>


    <!-- ============================================================= -->
    <!-- ADD STUDENT -->
    <!-- ============================================================= -->

    <div class="student-card">

        <div class="student-card-header">
            Create Student Account
        </div>

        <div class="student-card-body">

            <form
                method="POST"
                action="dashboard.php?page=students"
            >

                <input
                    type="hidden"
                    name="action"
                    value="add_student"
                >


                <div class="student-add-grid">

                    <div>

                        <label class="student-form-label">
                            Roll Number *
                        </label>

                        <input
                            type="text"
                            name="roll_no"
                            class="student-form-control"
                            placeholder="e.g. FYCS001"
                            required
                        >

                    </div>


                    <div>

                        <label class="student-form-label">
                            Student Name *
                        </label>

                        <input
                            type="text"
                            name="name"
                            class="student-form-control"
                            placeholder="Student full name"
                            required
                        >

                    </div>


                    <div>

                        <label class="student-form-label">
                            Email *
                        </label>

                        <input
                            type="email"
                            name="email"
                            class="student-form-control"
                            placeholder="student@example.com"
                            required
                        >

                    </div>


                    <div>

                        <label class="student-form-label">
                            Password *
                        </label>

                        <input
                            type="password"
                            name="password"
                            class="student-form-control"
                            minlength="6"
                            placeholder="Minimum 6 characters"
                            required
                        >

                    </div>


                    <div>

                        <label class="student-form-label">
                            Department *
                        </label>

                        <select
                            name="department_id"
                            id="addDepartment"
                            class="student-form-control"
                            required
                        >

                            <option value="">
                                Select Department
                            </option>

                            <?php foreach ($departments as $department): ?>

                                <option
                                    value="<?= e($department['department_id']) ?>"
                                >
                                    <?= e($department['department_name']) ?>

                                    <?php if (!empty($department['department_code'])): ?>
                                        (<?= e($department['department_code']) ?>)
                                    <?php endif; ?>

                                </option>

                            <?php endforeach; ?>

                        </select>

                    </div>


                    <div>

                        <label class="student-form-label">
                            Semester *
                        </label>

                        <select
                            name="semester_id"
                            id="addSemester"
                            class="student-form-control"
                            required
                        >

                            <option value="">
                                Select Semester
                            </option>

                            <?php foreach ($semesters as $semester): ?>

                                <option
                                    value="<?= e($semester['semester_id']) ?>"
                                    data-department="<?= e($semester['department_id']) ?>"
                                >
                                    Semester
                                    <?= e($semester['semester_number']) ?>

                                    <?php if (!empty($semester['academic_year'])): ?>
                                        -
                                        <?= e($semester['academic_year']) ?>
                                    <?php endif; ?>

                                </option>

                            <?php endforeach; ?>

                        </select>

                    </div>


                    <div>

                        <label class="student-form-label">
                            Division
                        </label>

                        <input
                            type="text"
                            name="division"
                            class="student-form-control"
                            placeholder="e.g. A"
                        >

                    </div>


                    <div>

                        <label class="student-form-label">
                            Section
                        </label>

                        <input
                            type="text"
                            name="section"
                            class="student-form-control"
                            placeholder="Optional"
                        >

                    </div>


                </div>


                <div style="margin-top:20px;">

                    <button
                        type="submit"
                        class="student-btn-primary"
                    >
                        + Create Student Account
                    </button>

                </div>

            </form>

        </div>

    </div>


    <!-- ============================================================= -->
    <!-- FILTERS -->
    <!-- ============================================================= -->

    <div class="student-card">

        <div class="student-card-header">
            Student List
        </div>

        <div class="student-card-body">

            <form
                method="GET"
                action="dashboard.php"
            >

                <input
                    type="hidden"
                    name="page"
                    value="students"
                >


                <div class="student-filter-grid">

                    <div>

                        <label class="student-form-label">
                            Search
                        </label>

                        <input
                            type="text"
                            name="search"
                            value="<?= e($search) ?>"
                            class="student-form-control"
                            placeholder="Name, roll number or email"
                        >

                    </div>


                    <div>

                        <label class="student-form-label">
                            Department
                        </label>

                        <select
                            name="department_id"
                            id="filterDepartment"
                            class="student-form-control"
                        >

                            <option value="0">
                                All Departments
                            </option>

                            <?php foreach ($departments as $department): ?>

                                <option
                                    value="<?= e($department['department_id']) ?>"
                                    <?= $filterDepartment ==
                                        $department['department_id']
                                        ? 'selected'
                                        : '' ?>
                                >
                                    <?= e($department['department_name']) ?>
                                </option>

                            <?php endforeach; ?>

                        </select>

                    </div>


                    <div>

                        <label class="student-form-label">
                            Semester
                        </label>

                        <select
                            name="semester_id"
                            id="filterSemester"
                            class="student-form-control"
                        >

                            <option value="0">
                                All Semesters
                            </option>

                            <?php foreach ($semesters as $semester): ?>

                                <option
                                    value="<?= e($semester['semester_id']) ?>"
                                    data-department="<?= e($semester['department_id']) ?>"
                                    <?= $filterSemester ==
                                        $semester['semester_id']
                                        ? 'selected'
                                        : '' ?>
                                >
                                    Semester
                                    <?= e($semester['semester_number']) ?>
                                </option>

                            <?php endforeach; ?>

                        </select>

                    </div>


                    <div>

                        <button
                            type="submit"
                            class="student-btn-primary"
                        >
                            Search
                        </button>

                    </div>

                </div>

            </form>

        </div>

    </div>


    <!-- ============================================================= -->
    <!-- STUDENT TABLE -->
    <!-- ============================================================= -->

    <div class="student-card">

        <div class="student-card-header">

            Students

            <span
                style="
                    color:#64748b;
                    font-weight:600;
                    font-size:14px;
                "
            >
                (<?= $studentCount ?>)
            </span>

        </div>


        <div class="student-table-wrap">

            <?php if (empty($students)): ?>

                <div class="student-empty">

                    <div class="student-empty-icon">
                        🎓
                    </div>

                    <strong>
                        No students found
                    </strong>

                    <div style="margin-top:7px;">
                        Create a student account using the form above.
                    </div>

                </div>

            <?php else: ?>

                <table class="student-table">

                    <thead>

                        <tr>

                            <th>
                                Student
                            </th>

                            <th>
                                Roll No.
                            </th>

                            <th>
                                Department
                            </th>

                            <th>
                                Semester
                            </th>

                            <th>
                                Division
                            </th>

                            <th>
                                Email
                            </th>

                            <th>
                                Account
                            </th>

                            <th>
                                Actions
                            </th>

                        </tr>

                    </thead>


                    <tbody>

                        <?php foreach ($students as $student): ?>

                            <tr>

                                <td>

                                    <div class="student-name">
                                        <?= e($student['name']) ?>
                                    </div>

                                    <div class="student-muted">
                                        ID:
                                        <?= e($student['student_id']) ?>
                                    </div>

                                </td>


                                <td>
                                    <strong>
                                        <?= e($student['roll_no']) ?>
                                    </strong>
                                </td>


                                <td>

                                    <?= e(
                                        $student['department_name']
                                        ?? '—'
                                    ) ?>

                                    <?php if (!empty($student['department_code'])): ?>

                                        <div class="student-muted">
                                            <?= e(
                                                $student['department_code']
                                            ) ?>
                                        </div>

                                    <?php endif; ?>

                                </td>


                                <td>

                                    <?php if (
                                        $student['semester_number'] !== null
                                    ): ?>

                                        Semester
                                        <?= e(
                                            $student['semester_number']
                                        ) ?>

                                    <?php else: ?>

                                        —

                                    <?php endif; ?>

                                </td>


                                <td>

                                    <?= e(
                                        $student['division']
                                        ?: '—'
                                    ) ?>

                                    <?php if (!empty($student['section'])): ?>

                                        <div class="student-muted">
                                            Section:
                                            <?= e($student['section']) ?>
                                        </div>

                                    <?php endif; ?>

                                </td>


                                <td>
                                    <?= e($student['email']) ?>
                                </td>


                                <td>

                                    <?php
                                    $accountStatus =
                                        strtolower(
                                            (string)(
                                                $student['account_status']
                                                ?? ''
                                            )
                                        );
                                    ?>

                                    <?php if (
                                        $student['user_id']
                                        && $accountStatus !== 'inactive'
                                    ): ?>

                                        <span
                                            class="student-badge student-badge-active"
                                        >
                                            Active
                                        </span>

                                    <?php elseif (
                                        $student['user_id']
                                    ): ?>

                                        <span
                                            class="student-badge student-badge-inactive"
                                        >
                                            Inactive
                                        </span>

                                    <?php else: ?>

                                        <span
                                            class="student-badge student-badge-inactive"
                                        >
                                            No Account
                                        </span>

                                    <?php endif; ?>

                                </td>


                                <td>

                                    <div class="student-actions">

                                        <button
                                            type="button"
                                            class="student-btn-secondary"
                                            onclick="openStudentEdit(
                                                <?= (int)$student['student_id'] ?>
                                            )"
                                        >
                                            Edit
                                        </button>


                                        <form
                                            method="POST"
                                            action="dashboard.php?page=students"
                                            onsubmit="
                                                return confirm(
                                                    'Are you sure you want to delete this student and the linked login account?'
                                                );
                                            "
                                            style="display:inline;"
                                        >

                                            <input
                                                type="hidden"
                                                name="action"
                                                value="delete_student"
                                            >

                                            <input
                                                type="hidden"
                                                name="student_id"
                                                value="<?= e(
                                                    $student['student_id']
                                                ) ?>"
                                            >

                                            <button
                                                type="submit"
                                                class="student-btn-danger"
                                            >
                                                Delete
                                            </button>

                                        </form>

                                    </div>

                                </td>

                            </tr>


                            <!-- ================================================= -->
                            <!-- EDIT MODAL -->
                            <!-- ================================================= -->

                            <div
                                class="student-modal"
                                id="editModal<?= (int)$student['student_id'] ?>"
                            >

                                <div class="student-modal-box">

                                    <form
                                        method="POST"
                                        action="dashboard.php?page=students"
                                    >

                                        <input
                                            type="hidden"
                                            name="action"
                                            value="edit_student"
                                        >

                                        <input
                                            type="hidden"
                                            name="student_id"
                                            value="<?= e(
                                                $student['student_id']
                                            ) ?>"
                                        >


                                        <div class="student-modal-header">

                                            <div class="student-modal-title">
                                                Edit Student
                                            </div>

                                            <button
                                                type="button"
                                                class="student-modal-close"
                                                onclick="closeStudentEdit(
                                                    <?= (int)$student['student_id'] ?>
                                                )"
                                            >
                                                ×
                                            </button>

                                        </div>


                                        <div class="student-modal-body">

                                            <div
                                                class="student-add-grid"
                                            >

                                                <div>

                                                    <label
                                                        class="student-form-label"
                                                    >
                                                        Roll Number *
                                                    </label>

                                                    <input
                                                        type="text"
                                                        name="roll_no"
                                                        class="student-form-control"
                                                        value="<?= e(
                                                            $student['roll_no']
                                                        ) ?>"
                                                        required
                                                    >

                                                </div>


                                                <div>

                                                    <label
                                                        class="student-form-label"
                                                    >
                                                        Student Name *
                                                    </label>

                                                    <input
                                                        type="text"
                                                        name="name"
                                                        class="student-form-control"
                                                        value="<?= e(
                                                            $student['name']
                                                        ) ?>"
                                                        required
                                                    >

                                                </div>


                                                <div>

                                                    <label
                                                        class="student-form-label"
                                                    >
                                                        Email *
                                                    </label>

                                                    <input
                                                        type="email"
                                                        name="email"
                                                        class="student-form-control"
                                                        value="<?= e(
                                                            $student['email']
                                                        ) ?>"
                                                        required
                                                    >

                                                </div>


                                                <div>

                                                    <label
                                                        class="student-form-label"
                                                    >
                                                        Department *
                                                    </label>

                                                    <select
                                                        name="department_id"
                                                        class="student-form-control edit-department"
                                                        data-student="<?= e(
                                                            $student['student_id']
                                                        ) ?>"
                                                        required
                                                    >

                                                        <option value="">
                                                            Select Department
                                                        </option>

                                                        <?php foreach (
                                                            $departments
                                                            as $department
                                                        ): ?>

                                                            <option
                                                                value="<?= e(
                                                                    $department['department_id']
                                                                ) ?>"
                                                                <?= $student[
                                                                    'department_id'
                                                                ] ==
                                                                    $department[
                                                                        'department_id'
                                                                    ]
                                                                    ? 'selected'
                                                                    : '' ?>
                                                            >
                                                                <?= e(
                                                                    $department[
                                                                        'department_name'
                                                                    ]
                                                                ) ?>
                                                            </option>

                                                        <?php endforeach; ?>

                                                    </select>

                                                </div>


                                                <div>

                                                    <label
                                                        class="student-form-label"
                                                    >
                                                        Semester *
                                                    </label>

                                                    <select
                                                        name="semester_id"
                                                        class="student-form-control edit-semester"
                                                        data-student="<?= e(
                                                            $student['student_id']
                                                        ) ?>"
                                                        required
                                                    >

                                                        <option value="">
                                                            Select Semester
                                                        </option>

                                                        <?php foreach (
                                                            $semesters
                                                            as $semester
                                                        ): ?>

                                                            <option
                                                                value="<?= e(
                                                                    $semester['semester_id']
                                                                ) ?>"
                                                                data-department="<?= e(
                                                                    $semester['department_id']
                                                                ) ?>"
                                                                <?= $student[
                                                                    'semester_id'
                                                                ] ==
                                                                    $semester[
                                                                        'semester_id'
                                                                    ]
                                                                    ? 'selected'
                                                                    : '' ?>
                                                            >
                                                                Semester
                                                                <?= e(
                                                                    $semester[
                                                                        'semester_number'
                                                                    ]
                                                                ) ?>

                                                                <?php if (
                                                                    !empty(
                                                                        $semester[
                                                                            'academic_year'
                                                                        ]
                                                                    )
                                                                ): ?>

                                                                    -
                                                                    <?= e(
                                                                        $semester[
                                                                            'academic_year'
                                                                        ]
                                                                    ) ?>

                                                                <?php endif; ?>

                                                            </option>

                                                        <?php endforeach; ?>

                                                    </select>

                                                </div>


                                                <div>

                                                    <label
                                                        class="student-form-label"
                                                    >
                                                        Division
                                                    </label>

                                                    <input
                                                        type="text"
                                                        name="division"
                                                        class="student-form-control"
                                                        value="<?= e(
                                                            $student['division']
                                                        ) ?>"
                                                    >

                                                </div>


                                                <div>

                                                    <label
                                                        class="student-form-label"
                                                    >
                                                        Section
                                                    </label>

                                                    <input
                                                        type="text"
                                                        name="section"
                                                        class="student-form-control"
                                                        value="<?= e(
                                                            $student['section']
                                                        ) ?>"
                                                    >

                                                </div>


                                                <div class="student-full">

                                                    <label
                                                        class="student-form-label"
                                                    >
                                                        New Password
                                                    </label>

                                                    <input
                                                        type="password"
                                                        name="password"
                                                        class="student-form-control"
                                                        minlength="6"
                                                        placeholder="Leave blank to keep current password"
                                                    >

                                                    <div
                                                        class="student-muted"
                                                        style="margin-top:6px;"
                                                    >
                                                        Leave this blank if
                                                        you do not want to
                                                        change the student's
                                                        password.
                                                    </div>

                                                </div>

                                            </div>

                                        </div>


                                        <div class="student-modal-footer">

                                            <button
                                                type="button"
                                                class="student-btn-secondary"
                                                onclick="closeStudentEdit(
                                                    <?= (int)$student['student_id'] ?>
                                                )"
                                            >
                                                Cancel
                                            </button>


                                            <button
                                                type="submit"
                                                class="student-btn-primary"
                                            >
                                                Save Changes
                                            </button>

                                        </div>

                                    </form>

                                </div>

                            </div>

                        <?php endforeach; ?>

                    </tbody>

                </table>

            <?php endif; ?>

        </div>

    </div>

</div>


<script>

/*
|--------------------------------------------------------------------------
| Open Edit Modal
|--------------------------------------------------------------------------
*/

function openStudentEdit(studentId) {

    const modal = document.getElementById(
        'editModal' + studentId
    );

    if (!modal) {
        return;
    }

    modal.classList.add('show');

    document.body.style.overflow = 'hidden';

    filterEditSemester(modal);
}


/*
|--------------------------------------------------------------------------
| Close Edit Modal
|--------------------------------------------------------------------------
*/

function closeStudentEdit(studentId) {

    const modal = document.getElementById(
        'editModal' + studentId
    );

    if (!modal) {
        return;
    }

    modal.classList.remove('show');

    document.body.style.overflow = '';
}


/*
|--------------------------------------------------------------------------
| Close Modal When Clicking Outside
|--------------------------------------------------------------------------
*/

document.querySelectorAll(
    '.student-modal'
).forEach(function(modal) {

    modal.addEventListener(
        'click',
        function(event) {

            if (event.target === modal) {

                modal.classList.remove('show');

                document.body.style.overflow = '';
            }
        }
    );

});


/*
|--------------------------------------------------------------------------
| Escape Key
|--------------------------------------------------------------------------
*/

document.addEventListener(
    'keydown',
    function(event) {

        if (event.key !== 'Escape') {
            return;
        }

        document.querySelectorAll(
            '.student-modal.show'
        ).forEach(function(modal) {

            modal.classList.remove('show');

        });

        document.body.style.overflow = '';
    }
);


/*
|--------------------------------------------------------------------------
| Filter Semester Options
|--------------------------------------------------------------------------
*/

function filterSemesterOptions(
    departmentSelect,
    semesterSelect
) {

    const departmentId =
        departmentSelect.value;

    const options =
        semesterSelect.querySelectorAll(
            'option[data-department]'
        );

    options.forEach(function(option) {

        if (
            departmentId === '' ||
            departmentId === '0' ||
            option.dataset.department === departmentId
        ) {

            option.hidden = false;

        } else {

            option.hidden = true;

            if (
                semesterSelect.value === option.value
            ) {
                semesterSelect.value = '';
            }
        }
    });
}


/*
|--------------------------------------------------------------------------
| Add Form Department
|--------------------------------------------------------------------------
*/

const addDepartment =
    document.getElementById(
        'addDepartment'
    );

const addSemester =
    document.getElementById(
        'addSemester'
    );

if (
    addDepartment &&
    addSemester
) {

    addDepartment.addEventListener(
        'change',
        function() {

            filterSemesterOptions(
                addDepartment,
                addSemester
            );
        }
    );

    filterSemesterOptions(
        addDepartment,
        addSemester
    );
}


/*
|--------------------------------------------------------------------------
| Edit Modal Semester
|--------------------------------------------------------------------------
*/

function filterEditSemester(modal) {

    const department =
        modal.querySelector(
            '.edit-department'
        );

    const semester =
        modal.querySelector(
            '.edit-semester'
        );

    if (
        !department ||
        !semester
    ) {
        return;
    }

    const selectedValue =
        semester.value;

    const options =
        semester.querySelectorAll(
            'option[data-department]'
        );

    options.forEach(function(option) {

        if (
            option.dataset.department ===
            department.value
        ) {

            option.hidden = false;

        } else {

            option.hidden = true;
        }

    });

    const selectedOption =
        semester.querySelector(
            'option[value="' +
            CSS.escape(selectedValue) +
            '"]'
        );

    if (
        selectedOption &&
        !selectedOption.hidden
    ) {

        semester.value =
            selectedValue;

    } else {

        semester.value = '';
    }
}


/*
|--------------------------------------------------------------------------
| Edit Department Change
|--------------------------------------------------------------------------
*/

document.querySelectorAll(
    '.edit-department'
).forEach(function(department) {

    department.addEventListener(
        'change',
        function() {

            const studentId =
                department.dataset.student;

            const modal =
                document.getElementById(
                    'editModal' + studentId
                );

            if (modal) {

                filterEditSemester(
                    modal
                );
            }
        }
    );
});


/*
|--------------------------------------------------------------------------
| Filter Semester
|--------------------------------------------------------------------------
*/

const filterDepartment =
    document.getElementById(
        'filterDepartment'
    );

const filterSemester =
    document.getElementById(
        'filterSemester'
    );

if (
    filterDepartment &&
    filterSemester
) {

    filterDepartment.addEventListener(
        'change',
        function() {

            filterSemesterOptions(
                filterDepartment,
                filterSemester
            );
        }
    );
}

</script>