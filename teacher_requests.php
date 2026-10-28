<?php
declare(strict_types=1);

session_start();

require_once __DIR__ . '/auth.php';
requireRole(['teacher']);

require_once __DIR__ . '/config/database.php';

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function redirectSelf(string $message = '', string $type = 'success'): never
{
    $query = [];

    if ($message !== '') {
        $query['message'] = $message;
        $query['type'] = $type;
    }

    $url = '/university_timetable/teacher_requests.php';

    if ($query) {
        $url .= '?' . http_build_query($query);
    }

    header('Location: ' . $url);
    exit;
}

$facultyId = currentFacultyId();

if (!$facultyId) {
    http_response_code(403);
    exit('Your teacher account is not linked to a faculty record. Please contact the administrator.');
}

/* ------------------------------------------------------------
 * CURRENT FACULTY
 * ------------------------------------------------------------ */
$faculty = null;

$stmt = mysqli_prepare(
    $conn,
    "SELECT faculty_id, name
     FROM faculty
     WHERE faculty_id = ?
     LIMIT 1"
);

if ($stmt) {
    mysqli_stmt_bind_param($stmt, 'i', $facultyId);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $faculty = $result ? mysqli_fetch_assoc($result) : null;
    mysqli_stmt_close($stmt);
}

if (!$faculty) {
    http_response_code(403);
    exit('Linked faculty member was not found.');
}

/* ------------------------------------------------------------
 * LOAD DEPARTMENTS
 * ------------------------------------------------------------ */
$departments = [];

$result = mysqli_query(
    $conn,
    "SELECT department_id, department_name
     FROM departments
     ORDER BY department_name"
);

if ($result) {
    while ($row = mysqli_fetch_assoc($result)) {
        $departments[] = $row;
    }
}

/* ------------------------------------------------------------
 * LOAD SEMESTERS
 * ------------------------------------------------------------ */
$semesters = [];

$result = mysqli_query(
    $conn,
    "SELECT semester_id, semester_number, academic_year
     FROM semesters
     ORDER BY semester_number, semester_id"
);

if ($result) {
    while ($row = mysqli_fetch_assoc($result)) {
        $semesters[] = $row;
    }
}

/* ------------------------------------------------------------
 * LOAD DIVISIONS
 * ------------------------------------------------------------ */
$divisions = [];

$result = mysqli_query(
    $conn,
    "SELECT
        division_id,
        division_name,
        department_id,
        semester_id
     FROM divisions
     ORDER BY division_name"
);

if ($result) {
    while ($row = mysqli_fetch_assoc($result)) {
        $divisions[] = $row;
    }
}

/* ------------------------------------------------------------
 * HANDLE NEW REQUEST
 * ------------------------------------------------------------ */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $requestType = strtolower(trim((string)($_POST['request_type'] ?? 'general')));
    $requestDate = trim((string)($_POST['request_date'] ?? ''));
    $preferredSlot = trim((string)($_POST['preferred_slot'] ?? ''));
    $requestedCount = (int)($_POST['requested_count'] ?? 0);
    $departmentId = (int)($_POST['department_id'] ?? 0);
    $semesterId = (int)($_POST['semester_id'] ?? 0);
    $divisionId = (int)($_POST['division_id'] ?? 0);
    $message = trim((string)($_POST['message'] ?? ''));

    $allowedTypes = [
        'unavailable',
        'practical_request',
        'lecture_request',
        'schedule_change',
        'proxy_request',
        'general'
    ];

    if (!in_array($requestType, $allowedTypes, true)) {
        redirectSelf('Invalid request type.', 'danger');
    }

    if ($message === '') {
        redirectSelf('Please enter your request or note.', 'danger');
    }

    if ($requestDate !== '') {
        $dateCheck = DateTime::createFromFormat('Y-m-d', $requestDate);

        if (!$dateCheck || $dateCheck->format('Y-m-d') !== $requestDate) {
            redirectSelf('Please select a valid date.', 'danger');
        }
    } else {
        $requestDate = null;
    }

    if ($requestedCount < 0) {
        $requestedCount = 0;
    }

    /* Optional fields are stored as NULL when not selected. */
    $departmentIdValue = $departmentId > 0 ? $departmentId : null;
    $semesterIdValue = $semesterId > 0 ? $semesterId : null;
    $divisionIdValue = $divisionId > 0 ? $divisionId : null;
    $preferredSlotValue = $preferredSlot !== '' ? $preferredSlot : null;
    $requestedCountValue = $requestedCount > 0 ? $requestedCount : null;

    $userId = currentUserId();

    $stmt = mysqli_prepare(
        $conn,
        "INSERT INTO faculty_requests
        (
            user_id,
            faculty_id,
            department_id,
            semester_id,
            division_id,
            request_type,
            request_date,
            preferred_slot,
            requested_count,
            message,
            status
        )
        VALUES
        (
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            'pending'
        )"
    );

    if (!$stmt) {
        redirectSelf('Unable to create the request. Please try again.', 'danger');
    }

    mysqli_stmt_bind_param(
        $stmt,
        'iiiiisssis',
        $userId,
        $facultyId,
        $departmentIdValue,
        $semesterIdValue,
        $divisionIdValue,
        $requestType,
        $requestDate,
        $preferredSlotValue,
        $requestedCountValue,
        $message
    );

    if (mysqli_stmt_execute($stmt)) {
        mysqli_stmt_close($stmt);
        redirectSelf('Your request was sent to the administrator.', 'success');
    }

    $error = mysqli_stmt_error($stmt);
    mysqli_stmt_close($stmt);

    redirectSelf('Request could not be sent: ' . $error, 'danger');
}

/* ------------------------------------------------------------
 * LOAD THIS TEACHER'S REQUESTS
 * ------------------------------------------------------------ */
$requests = [];

$stmt = mysqli_prepare(
    $conn,
    "SELECT
        fr.request_id,
        fr.request_type,
        fr.request_date,
        fr.preferred_slot,
        fr.requested_count,
        fr.message,
        fr.status,
        fr.admin_response,
        fr.created_at,
        fr.reviewed_at,
        dep.department_name,
        sem.semester_number,
        d.division_name
     FROM faculty_requests fr
     LEFT JOIN departments dep
        ON dep.department_id = fr.department_id
     LEFT JOIN semesters sem
        ON sem.semester_id = fr.semester_id
     LEFT JOIN divisions d
        ON d.division_id = fr.division_id
     WHERE fr.faculty_id = ?
     ORDER BY fr.created_at DESC
     LIMIT 50"
);

if ($stmt) {
    mysqli_stmt_bind_param($stmt, 'i', $facultyId);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);

    if ($result) {
        while ($row = mysqli_fetch_assoc($result)) {
            $requests[] = $row;
        }
    }

    mysqli_stmt_close($stmt);
}

$messageAlert = trim((string)($_GET['message'] ?? ''));
$messageType = (string)($_GET['type'] ?? 'success');

if (!in_array($messageType, ['success', 'danger', 'warning', 'info'], true)) {
    $messageType = 'success';
}

$typeLabels = [
    'unavailable' => 'Unavailable',
    'practical_request' => 'Practical Request',
    'lecture_request' => 'Lecture Request',
    'schedule_change' => 'Schedule Change',
    'proxy_request' => 'Proxy Request',
    'general' => 'General'
];
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Requests to Admin | AI University Timetable</title>

<link
    href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
    rel="stylesheet"
>

<style>
:root{
    --navy:#0f172a;
    --navy2:#172033;
    --blue:#2563eb;
    --blue2:#3b82f6;
    --page:#f5f7fb;
    --border:#e5e7eb;
}
body{
    margin:0;
    background:var(--page);
    color:#172033;
    font-family:Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif;
}
.page{
    max-width:1200px;
    margin:34px auto;
    padding:0 18px 40px;
}
.hero{
    color:#fff;
    border-radius:18px;
    padding:26px 28px;
    background:linear-gradient(135deg,#1769ff,#6d3df5);
    box-shadow:0 12px 35px rgba(37,99,235,.18);
}
.hero h1{
    margin:0;
    font-size:26px;
    font-weight:750;
}
.hero p{
    margin:7px 0 0;
    opacity:.88;
}
.card{
    border:0;
    border-radius:16px;
    box-shadow:0 8px 28px rgba(15,23,42,.06);
}
.card-header{
    background:#fff;
    border-bottom:1px solid #eef2f7;
    padding:18px 20px;
}
.card-body{padding:20px}
.form-label{
    font-size:13px;
    font-weight:650;
}
.form-control,.form-select{
    min-height:46px;
    border-radius:10px;
}
.form-control:focus,.form-select:focus{
    border-color:#2563eb;
    box-shadow:0 0 0 3px rgba(37,99,235,.12);
}
textarea.form-control{
    min-height:120px;
    resize:vertical;
}
.btn-primary{
    background:linear-gradient(135deg,var(--blue),var(--blue2));
    border:0;
}
.badge-status{
    font-size:11px;
    padding:6px 9px;
    border-radius:999px;
}
.status-pending{background:#fff7ed;color:#c2410c}
.status-approved{background:#ecfdf5;color:#047857}
.status-rejected{background:#fef2f2;color:#b91c1c}
.status-completed{background:#eff6ff;color:#1d4ed8}
.request-item{
    border:1px solid #edf0f5;
    border-radius:13px;
    padding:17px;
    background:#fff;
}
.request-meta{
    color:#64748b;
    font-size:12px;
}
.request-message{
    margin:12px 0 0;
    white-space:pre-wrap;
    line-height:1.55;
}
.admin-reply{
    margin-top:13px;
    padding:12px 14px;
    border-radius:10px;
    background:#f8fafc;
    border:1px solid #e2e8f0;
}
.empty{
    text-align:center;
    padding:38px 20px;
    color:#64748b;
}
.hidden{display:none!important}
.teacher-chip{
    display:inline-flex;
    align-items:center;
    gap:8px;
    padding:7px 11px;
    border-radius:999px;
    background:#eff6ff;
    color:#1d4ed8;
    font-size:12px;
    font-weight:650;
}
</style>
</head>

<body>

<div class="page">

    <div class="hero mb-4">
        <div class="d-flex justify-content-between align-items-center gap-3 flex-wrap">
            <div>
                <h1>📝 Requests to Admin</h1>
                <p>Send timetable-related notes, availability updates and scheduling requests.</p>
            </div>

            <span class="teacher-chip">
                👨‍🏫 <?= h((string)$faculty['name']) ?>
            </span>
        </div>
    </div>

    <?php if ($messageAlert !== ''): ?>
        <div class="alert alert-<?= h($messageType) ?> alert-dismissible fade show">
            <?= h($messageAlert) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <div class="row g-4">

        <!-- NEW REQUEST -->
        <div class="col-lg-5">

            <div class="card">
                <div class="card-header">
                    <h5 class="mb-1">New Request</h5>
                    <div class="text-muted small">
                        Your request will be sent to the administrator for review.
                    </div>
                </div>

                <div class="card-body">

                    <form method="POST">

                        <div class="mb-3">
                            <label class="form-label" for="request_type">
                                Request Type
                            </label>

                            <select
                                class="form-select"
                                id="request_type"
                                name="request_type"
                                required
                            >
                                <option value="">Select request type</option>
                                <option value="unavailable">I am unavailable</option>
                                <option value="practical_request">Practical request</option>
                                <option value="lecture_request">Lecture request</option>
                                <option value="schedule_change">Schedule change</option>
                                <option value="proxy_request">Proxy request</option>
                                <option value="general">General note</option>
                            </select>
                        </div>

                        <div class="mb-3">
                            <label class="form-label" for="request_date">
                                Date
                            </label>

                            <input
                                type="date"
                                class="form-control"
                                id="request_date"
                                name="request_date"
                            >
                        </div>

                        <div class="row g-3 mb-3">

                            <div class="col-md-6">
                                <label class="form-label" for="requested_count">
                                    Number of Sessions
                                </label>

                                <input
                                    type="number"
                                    min="0"
                                    max="10"
                                    class="form-control"
                                    id="requested_count"
                                    name="requested_count"
                                    placeholder="e.g. 2"
                                >
                            </div>

                            <div class="col-md-6">
                                <label class="form-label" for="preferred_slot">
                                    Preferred Slot
                                </label>

                                <input
                                    type="text"
                                    class="form-control"
                                    id="preferred_slot"
                                    name="preferred_slot"
                                    placeholder="e.g. Slot 3 or 3-4"
                                >
                            </div>

                        </div>

                        <div class="mb-3">
                            <label class="form-label" for="department_id">
                                Department
                            </label>

                            <select
                                class="form-select"
                                id="department_id"
                                name="department_id"
                            >
                                <option value="0">Not specified</option>

                                <?php foreach ($departments as $department): ?>
                                    <option
                                        value="<?= (int)$department['department_id'] ?>"
                                    >
                                        <?= h((string)$department['department_name']) ?>
                                    </option>
                                <?php endforeach; ?>

                            </select>
                        </div>

                        <div class="row g-3 mb-3">

                            <div class="col-md-6">
                                <label class="form-label" for="semester_id">
                                    Semester
                                </label>

                                <select
                                    class="form-select"
                                    id="semester_id"
                                    name="semester_id"
                                >
                                    <option value="0">Not specified</option>

                                    <?php foreach ($semesters as $semester): ?>
                                        <option
                                            value="<?= (int)$semester['semester_id'] ?>"
                                        >
                                            Semester <?= (int)$semester['semester_number'] ?>
                                            <?php if (!empty($semester['academic_year'])): ?>
                                                — <?= h((string)$semester['academic_year']) ?>
                                            <?php endif; ?>
                                        </option>
                                    <?php endforeach; ?>

                                </select>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label" for="division_id">
                                    Division
                                </label>

                                <select
                                    class="form-select"
                                    id="division_id"
                                    name="division_id"
                                >
                                    <option value="0">Not specified</option>

                                    <?php foreach ($divisions as $division): ?>
                                        <option
                                            value="<?= (int)$division['division_id'] ?>"
                                            data-department="<?= (int)$division['department_id'] ?>"
                                            data-semester="<?= (int)$division['semester_id'] ?>"
                                        >
                                            <?= h((string)$division['division_name']) ?>
                                        </option>
                                    <?php endforeach; ?>

                                </select>
                            </div>

                        </div>

                        <div class="mb-3">
                            <label class="form-label" for="message">
                                Message / Note
                            </label>

                            <textarea
                                class="form-control"
                                id="message"
                                name="message"
                                placeholder="Example: I am not available tomorrow. Please don't assign my lectures."
                                required
                            ></textarea>
                        </div>

                        <button
                            type="submit"
                            class="btn btn-primary w-100"
                        >
                            Send Request to Admin
                        </button>

                    </form>

                </div>
            </div>

        </div>

        <!-- REQUEST HISTORY -->
        <div class="col-lg-7">

            <div class="card">

                <div class="card-header d-flex justify-content-between align-items-center">
                    <div>
                        <h5 class="mb-1">My Requests</h5>
                        <div class="text-muted small">
                            Track requests sent to the administrator.
                        </div>
                    </div>

                    <span class="badge text-bg-light">
                        <?= count($requests) ?> request(s)
                    </span>
                </div>

                <div class="card-body">

                    <?php if (!$requests): ?>

                        <div class="empty">
                            <div style="font-size:38px;margin-bottom:10px;">📭</div>
                            <strong>No requests yet</strong>
                            <div class="small mt-1">
                                Your submitted requests will appear here.
                            </div>
                        </div>

                    <?php else: ?>

                        <div class="d-grid gap-3">

                            <?php foreach ($requests as $request): ?>

                                <?php
                                $status = strtolower((string)$request['status']);
                                $statusClass = match ($status) {
                                    'approved' => 'status-approved',
                                    'rejected' => 'status-rejected',
                                    'completed' => 'status-completed',
                                    default => 'status-pending'
                                };

                                $requestLabel = $typeLabels[$request['request_type']] ?? ucfirst((string)$request['request_type']);
                                ?>

                                <div class="request-item">

                                    <div class="d-flex justify-content-between align-items-start gap-3">

                                        <div>
                                            <strong><?= h($requestLabel) ?></strong>

                                            <div class="request-meta mt-1">
                                                Submitted
                                                <?= h((string)$request['created_at']) ?>
                                            </div>
                                        </div>

                                        <span class="badge-status <?= $statusClass ?>">
                                            <?= h(ucfirst($status)) ?>
                                        </span>

                                    </div>

                                    <div class="request-meta mt-2">

                                        <?php if (!empty($request['request_date'])): ?>
                                            📅 <?= h((string)$request['request_date']) ?>
                                        <?php endif; ?>

                                        <?php if (!empty($request['requested_count'])): ?>
                                            &nbsp; • &nbsp;
                                            Sessions: <?= (int)$request['requested_count'] ?>
                                        <?php endif; ?>

                                        <?php if (!empty($request['preferred_slot'])): ?>
                                            &nbsp; • &nbsp;
                                            Slot: <?= h((string)$request['preferred_slot']) ?>
                                        <?php endif; ?>

                                        <?php if (!empty($request['department_name'])): ?>
                                            &nbsp; • &nbsp;
                                            <?= h((string)$request['department_name']) ?>
                                        <?php endif; ?>

                                        <?php if (!empty($request['semester_number'])): ?>
                                            &nbsp; • &nbsp;
                                            Sem <?= (int)$request['semester_number'] ?>
                                        <?php endif; ?>

                                        <?php if (!empty($request['division_name'])): ?>
                                            &nbsp; • &nbsp;
                                            <?= h((string)$request['division_name']) ?>
                                        <?php endif; ?>

                                    </div>

                                    <div class="request-message">
                                        <?= h((string)$request['message']) ?>
                                    </div>

                                    <?php if (!empty($request['admin_response'])): ?>

                                        <div class="admin-reply">
                                            <div class="small fw-semibold mb-1">
                                                Admin Response
                                            </div>

                                            <div class="small">
                                                <?= nl2br(h((string)$request['admin_response'])) ?>
                                            </div>
                                        </div>

                                    <?php endif; ?>

                                </div>

                            <?php endforeach; ?>

                        </div>

                    <?php endif; ?>

                </div>
            </div>

        </div>

    </div>

</div>

<script>
const departmentSelect = document.getElementById('department_id');
const semesterSelect = document.getElementById('semester_id');
const divisionSelect = document.getElementById('division_id');

function filterDivisions() {

    const department = departmentSelect.value;
    const semester = semesterSelect.value;

    let firstVisible = false;

    Array.from(divisionSelect.options).forEach((option, index) => {

        if (index === 0) {
            option.hidden = false;
            return;
        }

        const departmentMatch =
            !department ||
            department === '0' ||
            option.dataset.department === department;

        const semesterMatch =
            !semester ||
            semester === '0' ||
            option.dataset.semester === semester;

        const visible = departmentMatch && semesterMatch;

        option.hidden = !visible;

        if (visible && !firstVisible) {
            firstVisible = option;
        }
    });

    if (
        divisionSelect.value !== '0' &&
        divisionSelect.selectedOptions[0] &&
        divisionSelect.selectedOptions[0].hidden
    ) {
        divisionSelect.value = '0';
    }
}

departmentSelect.addEventListener('change', filterDivisions);
semesterSelect.addEventListener('change', filterDivisions);

filterDivisions();
</script>

</body>
</html>
