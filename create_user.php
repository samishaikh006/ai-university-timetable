<?php
declare(strict_types=1);

session_start();

require_once __DIR__ . '/config/database.php';

/*
 * ============================================================
 * CREATE USER
 * ============================================================
 * Setup page for creating the first users.
 *
 * Role rules:
 *   Student  -> may be linked to a student record
 *   Teacher  -> linked to an existing faculty record
 *   Admin    -> linked to an existing faculty record
 *   Principal-> no faculty/student link required
 *
 * Passwords are stored using password_hash().
 */

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function getTableColumns(mysqli $conn, string $table): array
{
    $safeTable = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
    if ($safeTable === '') {
        return [];
    }

    $result = mysqli_query($conn, "SHOW COLUMNS FROM `{$safeTable}`");
    if (!$result) {
        return [];
    }

    $columns = [];
    while ($row = mysqli_fetch_assoc($result)) {
        $columns[] = (string)$row['Field'];
    }

    return $columns;
}

function firstExistingColumn(array $columns, array $candidates): ?string
{
    foreach ($candidates as $candidate) {
        if (in_array($candidate, $columns, true)) {
            return $candidate;
        }
    }

    return null;
}

/* ------------------------------------------------------------
 * LOAD FACULTY
 * ------------------------------------------------------------ */
$faculty = [];

$facultyResult = mysqli_query(
    $conn,
    "SELECT faculty_id, name
     FROM faculty
     ORDER BY name"
);

if ($facultyResult) {
    while ($row = mysqli_fetch_assoc($facultyResult)) {
        $faculty[] = [
            'id' => (int)$row['faculty_id'],
            'name' => (string)$row['name']
        ];
    }
}

/* ------------------------------------------------------------
 * LOAD STUDENTS DYNAMICALLY
 *
 * The project has changed student schemas during development,
 * so we detect common column names instead of assuming one fixed
 * structure.
 * ------------------------------------------------------------ */
$students = [];

$studentTableExists = false;
$studentColumns = getTableColumns($conn, 'students');

if ($studentColumns) {
    $studentTableExists = true;

    $studentIdColumn = firstExistingColumn(
        $studentColumns,
        ['student_id', 'id']
    );

    $studentNameColumn = firstExistingColumn(
        $studentColumns,
        ['name', 'student_name', 'full_name', 'student_full_name']
    );

    $studentEmailColumn = firstExistingColumn(
        $studentColumns,
        ['email', 'student_email']
    );

    if ($studentIdColumn && $studentNameColumn) {
        $select = "`{$studentIdColumn}` AS student_id, `{$studentNameColumn}` AS student_name";

        if ($studentEmailColumn) {
            $select .= ", `{$studentEmailColumn}` AS student_email";
        } else {
            $select .= ", NULL AS student_email";
        }

        $studentSql = "
            SELECT {$select}
            FROM students
            ORDER BY `{$studentNameColumn}`
        ";

        $studentResult = mysqli_query($conn, $studentSql);

        if ($studentResult) {
            while ($row = mysqli_fetch_assoc($studentResult)) {
                $students[] = [
                    'id' => (int)$row['student_id'],
                    'name' => (string)$row['student_name'],
                    'email' => (string)($row['student_email'] ?? '')
                ];
            }
        }
    }
}

/* ------------------------------------------------------------
 * FORM PROCESSING
 * ------------------------------------------------------------ */
$successMessage = '';
$errorMessage = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $fullName = trim((string)($_POST['full_name'] ?? ''));
    $username = trim((string)($_POST['username'] ?? ''));
    $email = trim((string)($_POST['email'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $confirmPassword = (string)($_POST['confirm_password'] ?? '');
    $role = strtolower(trim((string)($_POST['role'] ?? '')));

    $facultyId = (int)($_POST['faculty_id'] ?? 0);
    $studentId = (int)($_POST['student_id'] ?? 0);

    $allowedRoles = [
        'student',
        'teacher',
        'admin',
        'principal'
    ];

    if ($fullName === '') {
        $errorMessage = 'Full name is required.';
    } elseif ($username === '') {
        $errorMessage = 'Username is required.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errorMessage = 'Please enter a valid email address.';
    } elseif (!in_array($role, $allowedRoles, true)) {
        $errorMessage = 'Please select a valid login type.';
    } elseif (strlen($password) < 8) {
        $errorMessage = 'Password must be at least 8 characters.';
    } elseif ($password !== $confirmPassword) {
        $errorMessage = 'Passwords do not match.';
    } elseif (in_array($role, ['teacher', 'admin'], true) && $facultyId <= 0) {
        $errorMessage = 'Please select the teacher/faculty member.';
    } elseif ($role === 'student' && $studentId <= 0) {
        $errorMessage = 'Please select the student.';
    }

    if ($errorMessage === '') {

        /* Verify linked faculty when required. */
        if (in_array($role, ['teacher', 'admin'], true)) {
            $stmt = mysqli_prepare(
                $conn,
                "SELECT faculty_id, name
                 FROM faculty
                 WHERE faculty_id = ?
                 LIMIT 1"
            );

            if (!$stmt) {
                $errorMessage = 'Unable to verify the selected teacher.';
            } else {
                mysqli_stmt_bind_param($stmt, 'i', $facultyId);
                mysqli_stmt_execute($stmt);
                $result = mysqli_stmt_get_result($stmt);
                $teacherRow = $result ? mysqli_fetch_assoc($result) : null;
                mysqli_stmt_close($stmt);

                if (!$teacherRow) {
                    $errorMessage = 'The selected teacher was not found.';
                } else {
                    $fullName = (string)$teacherRow['name'];
                }
            }
        }

        /* Verify linked student when required. */
        if ($errorMessage === '' && $role === 'student') {
            $studentMatch = null;

            foreach ($students as $student) {
                if ((int)$student['id'] === $studentId) {
                    $studentMatch = $student;
                    break;
                }
            }

            if (!$studentMatch) {
                $errorMessage = 'The selected student was not found.';
            } else {
                $fullName = $studentMatch['name'];

                if ($email === '' && $studentMatch['email'] !== '') {
                    $email = $studentMatch['email'];
                }
            }
        }
    }

    if ($errorMessage === '') {

        /* Check duplicate username/email. */
        $stmt = mysqli_prepare(
            $conn,
            "SELECT user_id
             FROM users
             WHERE username = ?
                OR LOWER(email) = LOWER(?)
             LIMIT 1"
        );

        if (!$stmt) {
            $errorMessage = 'Unable to validate the account.';
        } else {
            mysqli_stmt_bind_param($stmt, 'ss', $username, $email);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);
            $duplicate = $result ? mysqli_fetch_assoc($result) : null;
            mysqli_stmt_close($stmt);

            if ($duplicate) {
                $errorMessage = 'An account with this username or email already exists.';
            }
        }
    }

    if ($errorMessage === '') {

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);

        $stmt = mysqli_prepare(
            $conn,
            "INSERT INTO users
                (username, email, password_hash, full_name, role, faculty_id, student_id, status)
             VALUES
                (?, ?, ?, ?, ?, NULLIF(?, 0), NULLIF(?, 0), 'Active')"
        );

        if (!$stmt) {
            $errorMessage = 'Unable to create the account.';
        } else {
            /*
             * 5 string values:
             * username, email, password_hash, full_name, role
             *
             * 2 integer values:
             * faculty_id, student_id
             */
            mysqli_stmt_bind_param(
                $stmt,
                'sssssii',
                $username,
                $email,
                $passwordHash,
                $fullName,
                $role,
                $facultyId,
                $studentId
            );

            if (mysqli_stmt_execute($stmt)) {
                $successMessage = 'User account created successfully.';
                $_POST = [];
            } else {
                $errorMessage = 'Account creation failed: ' . mysqli_stmt_error($stmt);
            }

            mysqli_stmt_close($stmt);
        }
    }
}

$selectedRole = strtolower(trim((string)($_POST['role'] ?? '')));
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Create User | AI University Timetable</title>

<style>
:root{
    --blue:#2563eb;
    --blue-dark:#1d4ed8;
    --text:#f8fafc;
    --muted:#cbd5e1;
    --glass:rgba(15,23,42,.62);
    --border:rgba(255,255,255,.14);
    --field:rgba(255,255,255,.075);
    --field-border:rgba(255,255,255,.16);
}
*{box-sizing:border-box}
body{
    margin:0;
    min-height:100vh;
    font-family:Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif;
    color:var(--text);
    background:
        radial-gradient(circle at 12% 18%,rgba(37,99,235,.30),transparent 34%),
        radial-gradient(circle at 88% 82%,rgba(99,102,241,.22),transparent 32%),
        linear-gradient(135deg,#07111f 0%,#0f172a 48%,#14213d 100%);
    display:flex;
    align-items:center;
    justify-content:center;
    padding:30px 18px;
}
body::before{
    content:"";
    position:fixed;
    inset:0;
    pointer-events:none;
    background:
        linear-gradient(rgba(255,255,255,.022) 1px,transparent 1px),
        linear-gradient(90deg,rgba(255,255,255,.022) 1px,transparent 1px);
    background-size:42px 42px;
    mask-image:linear-gradient(to bottom,rgba(0,0,0,.6),transparent);
}
.shell{width:100%;max-width:640px}
.card{
    position:relative;
    background:var(--glass);
    border:1px solid var(--border);
    border-radius:24px;
    padding:34px;
    box-shadow:0 28px 80px rgba(0,0,0,.34),inset 0 1px 0 rgba(255,255,255,.08);
    backdrop-filter:blur(22px) saturate(125%);
    -webkit-backdrop-filter:blur(22px) saturate(125%);
}
.card:before{
    content:"";
    position:absolute;
    inset:1px;
    border-radius:23px;
    pointer-events:none;
    background:linear-gradient(135deg,rgba(255,255,255,.07),transparent 30%,transparent 70%,rgba(37,99,235,.08));
}
.brand{position:relative;text-align:center;margin-bottom:26px}
.icon{
    width:52px;height:52px;margin:0 auto 14px;border-radius:15px;
    display:flex;align-items:center;justify-content:center;
    background:rgba(255,255,255,.09);
    border:1px solid rgba(255,255,255,.14);
    font-size:24px;
}
h1{margin:0;font-size:24px;letter-spacing:-.35px}
.subtitle{margin-top:7px;color:var(--muted);font-size:13px}
.grid{position:relative;display:grid;grid-template-columns:1fr 1fr;gap:16px}
.field{margin-bottom:0}
.field.full{grid-column:1/-1}
label{display:block;margin-bottom:7px;font-size:13px;font-weight:650;color:#e2e8f0}
.input,.select{
    width:100%;height:46px;padding:0 13px;border:1px solid var(--field-border);
    border-radius:10px;background:var(--field);color:#f8fafc;font-size:14px;outline:none;
}
.input::placeholder{color:#94a3b8}
.input:focus,.select:focus{
    border-color:rgba(96,165,250,.9);
    background:rgba(255,255,255,.09);
    box-shadow:0 0 0 4px rgba(37,99,235,.17);
}
.select option{background:#172033;color:#fff}
.help{margin-top:6px;color:#94a3b8;font-size:12px;line-height:1.4}
.alert{position:relative;margin-bottom:18px;padding:11px 13px;border-radius:10px;font-size:13px}
.alert-success{background:rgba(34,197,94,.13);border:1px solid rgba(74,222,128,.22);color:#bbf7d0}
.alert-error{background:rgba(239,68,68,.13);border:1px solid rgba(248,113,113,.22);color:#fecaca}
.actions{position:relative;margin-top:22px;display:flex;gap:10px}
.btn{
    height:46px;padding:0 18px;border:0;border-radius:10px;font-size:14px;
    font-weight:650;cursor:pointer;text-decoration:none;display:inline-flex;
    align-items:center;justify-content:center;
}
.btn-primary{flex:1;color:#fff;background:linear-gradient(135deg,var(--blue),#3b82f6);box-shadow:0 10px 24px rgba(37,99,235,.23)}
.btn-primary:hover{background:linear-gradient(135deg,var(--blue-dark),var(--blue))}
.btn-secondary{color:#e2e8f0;background:rgba(255,255,255,.07);border:1px solid rgba(255,255,255,.12)}
.footer{position:relative;text-align:center;margin-top:20px;color:#94a3b8;font-size:12px}
@media(max-width:650px){.grid{grid-template-columns:1fr}.field.full{grid-column:auto}.card{padding:26px 22px}}
</style>
</head>

<body>
<main class="shell">
<section class="card">

    <div class="brand">
        <div class="icon">👤</div>
        <h1>Create User Account</h1>
        <div class="subtitle">AI University Timetable System</div>
    </div>

    <?php if ($successMessage !== ''): ?>
        <div class="alert alert-success"><?= h($successMessage) ?></div>
    <?php endif; ?>

    <?php if ($errorMessage !== ''): ?>
        <div class="alert alert-error"><?= h($errorMessage) ?></div>
    <?php endif; ?>

    <form method="POST" autocomplete="off">
        <div class="grid">

            <div class="field">
                <label for="role">Login Type</label>

                <select name="role" id="role" class="select" required>
                    <option value="">Select login type</option>
                    <option value="student" <?= $selectedRole === 'student' ? 'selected' : '' ?>>Student</option>
                    <option value="teacher" <?= $selectedRole === 'teacher' ? 'selected' : '' ?>>Teacher</option>
                    <option value="admin" <?= $selectedRole === 'admin' ? 'selected' : '' ?>>Admin</option>
                    <option value="principal" <?= $selectedRole === 'principal' ? 'selected' : '' ?>>Principal</option>
                </select>
            </div>

            <div class="field">
                <label for="full_name">Full Name</label>

                <input
                    type="text"
                    id="full_name"
                    name="full_name"
                    class="input"
                    value="<?= h((string)($_POST['full_name'] ?? '')) ?>"
                    placeholder="Enter full name"
                    required
                >
            </div>

            <div class="field">
                <label for="username">Username</label>

                <input
                    type="text"
                    id="username"
                    name="username"
                    class="input"
                    value="<?= h((string)($_POST['username'] ?? '')) ?>"
                    placeholder="Enter username"
                    required
                >
            </div>

            <div class="field">
                <label for="email">Email Address</label>

                <input
                    type="email"
                    id="email"
                    name="email"
                    class="input"
                    value="<?= h((string)($_POST['email'] ?? '')) ?>"
                    placeholder="name@example.com"
                    required
                >
            </div>

            <div class="field full" id="facultyField">
                <label for="faculty_id">Select Teacher / Faculty</label>

                <select name="faculty_id" id="faculty_id" class="select">
                    <option value="0">Select teacher</option>

                    <?php foreach ($faculty as $member): ?>
                        <option
                            value="<?= (int)$member['id'] ?>"
                            <?= (int)($_POST['faculty_id'] ?? 0) === (int)$member['id'] ? 'selected' : '' ?>
                        >
                            <?= h($member['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <div class="help">
                    Required for <strong>Teacher</strong> and <strong>Admin</strong>.
                    Admin accounts can be linked to an existing teacher.
                </div>
            </div>

            <div class="field full" id="studentField">
                <label for="student_id">Select Student</label>

                <select name="student_id" id="student_id" class="select">
                    <option value="0">Select student</option>

                    <?php if ($students): ?>
                        <?php foreach ($students as $student): ?>
                            <option
                                value="<?= (int)$student['id'] ?>"
                                data-email="<?= h($student['email']) ?>"
                                <?= (int)($_POST['student_id'] ?? 0) === (int)$student['id'] ? 'selected' : '' ?>
                            >
                                <?= h($student['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </select>

                <div class="help">
                    <?php if ($students): ?>
                        Required for Student accounts.
                    <?php elseif ($studentTableExists): ?>
                        Student table found, but its name/ID columns could not be detected automatically.
                    <?php else: ?>
                        The <strong>students</strong> table is not available yet.
                    <?php endif; ?>
                </div>
            </div>

            <div class="field">
                <label for="password">Password</label>

                <input
                    type="password"
                    id="password"
                    name="password"
                    class="input"
                    placeholder="Minimum 8 characters"
                    required
                >
            </div>

            <div class="field">
                <label for="confirm_password">Confirm Password</label>

                <input
                    type="password"
                    id="confirm_password"
                    name="confirm_password"
                    class="input"
                    placeholder="Re-enter password"
                    required
                >
            </div>

        </div>

        <div class="actions">
            <a class="btn btn-secondary" href="login.php">Back to Login</a>
            <button class="btn btn-primary" type="submit">Create Account</button>
        </div>
    </form>

    <div class="footer">
        Create the first Admin account by selecting an existing teacher.
    </div>

</section>
</main>

<script>
const role = document.getElementById('role');
const facultyField = document.getElementById('facultyField');
const studentField = document.getElementById('studentField');
const facultySelect = document.getElementById('faculty_id');
const studentSelect = document.getElementById('student_id');
const fullName = document.getElementById('full_name');
const email = document.getElementById('email');

function updateRoleFields() {
    const value = role.value;

    const needsFaculty = value === 'teacher' || value === 'admin';
    const needsStudent = value === 'student';

    facultyField.style.display = needsFaculty ? '' : 'none';
    studentField.style.display = needsStudent ? '' : 'none';

    facultySelect.required = needsFaculty;
    studentSelect.required = needsStudent;

    if (value === 'teacher' || value === 'admin') {
        const option = facultySelect.options[facultySelect.selectedIndex];

        if (option && option.value !== '0') {
            fullName.value = option.textContent.trim();
        }
    }

    if (value === 'student') {
        const option = studentSelect.options[studentSelect.selectedIndex];

        if (option && option.value !== '0') {
            fullName.value = option.textContent.trim();

            if (!email.value.trim() && option.dataset.email) {
                email.value = option.dataset.email;
            }
        }
    }
}

role.addEventListener('change', updateRoleFields);

facultySelect.addEventListener('change', function () {
    if (role.value === 'teacher' || role.value === 'admin') {
        const option = facultySelect.options[facultySelect.selectedIndex];
        if (option && option.value !== '0') {
            fullName.value = option.textContent.trim();
        }
    }
});

studentSelect.addEventListener('change', function () {
    if (role.value === 'student') {
        const option = studentSelect.options[studentSelect.selectedIndex];

        if (option && option.value !== '0') {
            fullName.value = option.textContent.trim();

            if (option.dataset.email) {
                email.value = option.dataset.email;
            }
        }
    }
});

updateRoleFields();
</script>
</body>
</html>
