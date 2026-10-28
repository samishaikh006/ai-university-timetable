<?php
declare(strict_types=1);

session_start();

require_once __DIR__ . '/auth.php';
requireRole(['admin']);

require_once __DIR__ . '/config/database.php';

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function redirectSelf(string $message, string $type = 'success'): never
{
    header(
        'Location: /university_timetable/admin_requests.php?' .
        http_build_query([
            'message' => $message,
            'type' => $type
        ]),
        true,
        303
    );
    exit;
}

$adminId = currentUserId();

/* ------------------------------------------------------------
 * HANDLE APPROVE / REJECT / COMPLETE / REPLY
 * ------------------------------------------------------------ */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $action = strtolower(trim((string)($_POST['action'] ?? '')));
    $requestId = (int)($_POST['request_id'] ?? 0);
    $adminResponse = trim((string)($_POST['admin_response'] ?? ''));

    if ($requestId <= 0) {
        redirectSelf('Invalid request.', 'danger');
    }

    $allowedActions = [
        'approve' => 'approved',
        'reject' => 'rejected',
        'complete' => 'completed'
    ];

    if (!isset($allowedActions[$action]) && $action !== 'reply') {
        redirectSelf('Invalid request action.', 'danger');
    }

    $status = $allowedActions[$action] ?? null;

    if ($action === 'reply' && $adminResponse === '') {
        redirectSelf('Please enter a reply before saving.', 'danger');
    }

    if ($action === 'reply') {

        $stmt = mysqli_prepare(
            $conn,
            "UPDATE faculty_requests
             SET admin_response = ?,
                 reviewed_by = ?,
                 reviewed_at = NOW()
             WHERE request_id = ?
             LIMIT 1"
        );

        if (!$stmt) {
            redirectSelf('Unable to prepare the reply.', 'danger');
        }

        mysqli_stmt_bind_param(
            $stmt,
            'sii',
            $adminResponse,
            $adminId,
            $requestId
        );

        if (!mysqli_stmt_execute($stmt)) {
            $error = mysqli_stmt_error($stmt);
            mysqli_stmt_close($stmt);
            error_log('Admin request reply error: ' . $error);
            redirectSelf('Unable to save the reply.', 'danger');
        }

        mysqli_stmt_close($stmt);

        redirectSelf('Admin reply saved.', 'success');
    }

    $stmt = mysqli_prepare(
        $conn,
        "UPDATE faculty_requests
         SET status = ?,
             reviewed_by = ?,
             reviewed_at = NOW()
         WHERE request_id = ?
         LIMIT 1"
    );

    if (!$stmt) {
        redirectSelf('Unable to prepare the request update.', 'danger');
    }

    mysqli_stmt_bind_param(
        $stmt,
        'sii',
        $status,
        $adminId,
        $requestId
    );

    if (!mysqli_stmt_execute($stmt)) {
        $error = mysqli_stmt_error($stmt);
        mysqli_stmt_close($stmt);
        error_log('Admin request status error: ' . $error);
        redirectSelf('Unable to update the request.', 'danger');
    }

    mysqli_stmt_close($stmt);

    redirectSelf(
        'Request marked as ' . ucfirst($status) . '.',
        'success'
    );
}

/* ------------------------------------------------------------
 * FILTER
 * ------------------------------------------------------------ */
$filter = strtolower(trim((string)($_GET['status'] ?? 'all')));

$validFilters = [
    'all',
    'pending',
    'approved',
    'rejected',
    'completed'
];

if (!in_array($filter, $validFilters, true)) {
    $filter = 'all';
}

/* ------------------------------------------------------------
 * LOAD REQUEST COUNTS
 * ------------------------------------------------------------ */
$counts = [
    'all' => 0,
    'pending' => 0,
    'approved' => 0,
    'rejected' => 0,
    'completed' => 0
];

$countResult = mysqli_query(
    $conn,
    "SELECT status, COUNT(*) AS total
     FROM faculty_requests
     GROUP BY status"
);

if ($countResult) {
    while ($row = mysqli_fetch_assoc($countResult)) {
        $status = strtolower((string)$row['status']);

        if (isset($counts[$status])) {
            $counts[$status] = (int)$row['total'];
        }
    }
}

$counts['all'] = array_sum(
    array_intersect_key(
        $counts,
        array_flip(['pending', 'approved', 'rejected', 'completed'])
    )
);

/* ------------------------------------------------------------
 * LOAD REQUESTS
 * ------------------------------------------------------------ */
$requests = [];

$sql = "
    SELECT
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

        u.full_name AS requester_name,
        u.email AS requester_email,

        f.name AS faculty_name,

        dep.department_name,
        sem.semester_number,
        d.division_name,

        reviewer.full_name AS reviewer_name

    FROM faculty_requests fr

    LEFT JOIN users u
        ON u.user_id = fr.user_id

    LEFT JOIN faculty f
        ON f.faculty_id = fr.faculty_id

    LEFT JOIN departments dep
        ON dep.department_id = fr.department_id

    LEFT JOIN semesters sem
        ON sem.semester_id = fr.semester_id

    LEFT JOIN divisions d
        ON d.division_id = fr.division_id

    LEFT JOIN users reviewer
        ON reviewer.user_id = fr.reviewed_by
";

$params = [];
$types = '';

if ($filter !== 'all') {
    $sql .= " WHERE fr.status = ?";
    $params[] = $filter;
    $types .= 's';
}

$sql .= "
    ORDER BY
        CASE WHEN fr.status = 'pending' THEN 0 ELSE 1 END,
        fr.created_at DESC
    LIMIT 100
";

$stmt = mysqli_prepare($conn, $sql);

if ($stmt) {

    if ($params) {
        mysqli_stmt_bind_param($stmt, $types, ...$params);
    }

    mysqli_stmt_execute($stmt);

    /*
     * Use get_result when available. The Admin page is only a
     * display layer, so a normal result set is sufficient here.
     */
    $result = mysqli_stmt_get_result($stmt);

    if ($result) {
        while ($row = mysqli_fetch_assoc($result)) {
            $requests[] = $row;
        }
    }

    mysqli_stmt_close($stmt);
}

$typeLabels = [
    'unavailable' => 'Unavailable',
    'practical_request' => 'Practical Request',
    'lecture_request' => 'Lecture Request',
    'schedule_change' => 'Schedule Change',
    'proxy_request' => 'Proxy Request',
    'general' => 'General'
];

/* ------------------------------------------------------------
 * APPROVED SCHEDULING INSTRUCTIONS
 *
 * These are approved teacher requests that are still relevant
 * for timetable planning. They are shown separately so the
 * Admin can use them while building or reviewing a timetable.
 * ------------------------------------------------------------ */
$approvedInstructions = [];

$instructionResult = mysqli_query(
    $conn,
    "SELECT
        fr.request_id,
        fr.request_type,
        fr.request_date,
        fr.preferred_slot,
        fr.requested_count,
        fr.message,
        fr.created_at,
        f.name AS faculty_name,
        dep.department_name,
        sem.semester_number,
        d.division_name,
        reviewer.full_name AS reviewer_name
     FROM faculty_requests fr
     LEFT JOIN faculty f
        ON f.faculty_id = fr.faculty_id
     LEFT JOIN departments dep
        ON dep.department_id = fr.department_id
     LEFT JOIN semesters sem
        ON sem.semester_id = fr.semester_id
     LEFT JOIN divisions d
        ON d.division_id = fr.division_id
     LEFT JOIN users reviewer
        ON reviewer.user_id = fr.reviewed_by
     WHERE fr.status = 'approved'
     ORDER BY
        CASE
            WHEN fr.request_date IS NULL THEN 1
            ELSE 0
        END,
        fr.request_date ASC,
        fr.created_at DESC
     LIMIT 50"
);

if ($instructionResult) {
    while ($row = mysqli_fetch_assoc($instructionResult)) {
        $approvedInstructions[] = $row;
    }
}


$alertMessage = trim((string)($_GET['message'] ?? ''));
$alertType = (string)($_GET['type'] ?? 'success');

if (!in_array($alertType, ['success', 'danger', 'warning', 'info'], true)) {
    $alertType = 'success';
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Teacher Requests | AI University Timetable</title>

<link
    href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
    rel="stylesheet"
>

<link
    href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"
    rel="stylesheet"
>

<style>
:root{
    --blue:#2563eb;
    --violet:#6d3df5;
    --page:#f5f7fb;
    --border:#e7ebf1;
    --text:#172033;
    --muted:#64748b;
}
body{
    margin:0;
    background:var(--page);
    color:var(--text);
    font-family:Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif;
}
.page{
    max-width:1350px;
    margin:0 auto;
    padding:28px 20px 45px;
}
.hero{
    color:#fff;
    padding:25px 28px;
    border-radius:18px;
    background:linear-gradient(135deg,#1769ff,#6d3df5);
    box-shadow:0 14px 35px rgba(37,99,235,.16);
}
.hero h1{
    margin:0;
    font-size:25px;
    font-weight:760;
}
.hero p{
    margin:7px 0 0;
    opacity:.88;
}
.summary-card,
.request-card{
    border:0;
    border-radius:16px;
    background:#fff;
    box-shadow:0 8px 26px rgba(15,23,42,.055);
}
.summary-card{
    padding:18px;
}
.summary-label{
    color:var(--muted);
    font-size:12px;
}
.summary-value{
    margin-top:2px;
    font-size:25px;
    font-weight:760;
}
.filter-bar{
    padding:12px;
    background:#fff;
    border-radius:14px;
    box-shadow:0 8px 22px rgba(15,23,42,.045);
}
.filter-btn{
    text-decoration:none;
    border:1px solid var(--border);
    color:#475569;
    background:#fff;
    padding:8px 12px;
    border-radius:9px;
    font-size:12px;
    font-weight:650;
}
.filter-btn.active{
    background:#eff6ff;
    color:#1d4ed8;
    border-color:#bfdbfe;
}
.request-card{
    padding:19px;
}
.request-head{
    display:flex;
    justify-content:space-between;
    align-items:flex-start;
    gap:12px;
}
.request-title{
    font-size:15px;
    font-weight:730;
}
.request-meta{
    margin-top:3px;
    color:var(--muted);
    font-size:12px;
    line-height:1.5;
}
.request-message{
    margin-top:15px;
    padding:13px 14px;
    border-radius:11px;
    background:#f8fafc;
    border:1px solid #edf0f4;
    white-space:pre-wrap;
    line-height:1.55;
    font-size:13px;
}
.status{
    padding:6px 9px;
    border-radius:999px;
    font-size:10px;
    font-weight:760;
}
.status-pending{background:#fff7ed;color:#c2410c}
.status-approved{background:#ecfdf5;color:#047857}
.status-rejected{background:#fef2f2;color:#b91c1c}
.status-completed{background:#eff6ff;color:#1d4ed8}
.action-row{
    display:flex;
    flex-wrap:wrap;
    gap:8px;
    margin-top:14px;
}
.reply{
    margin-top:13px;
    padding:13px 14px;
    border-radius:10px;
    background:#eff6ff;
    border:1px solid #dbeafe;
}
 .empty{
    padding:45px 20px;
    text-align:center;
    color:var(--muted);
}
.instruction-panel{
    border:1px solid #dbeafe;
    border-radius:16px;
    background:linear-gradient(180deg,#f8fbff,#fff);
    box-shadow:0 8px 26px rgba(37,99,235,.055);
    overflow:hidden;
}
.instruction-head{
    padding:17px 19px;
    border-bottom:1px solid #e2e8f0;
    display:flex;
    justify-content:space-between;
    align-items:center;
    gap:12px;
}
.instruction-title{
    font-size:15px;
    font-weight:750;
    color:#172033;
}
.instruction-subtitle{
    margin-top:3px;
    color:#64748b;
    font-size:11px;
}
.instruction-item{
    padding:15px 19px;
    border-bottom:1px solid #edf2f7;
}
.instruction-item:last-child{
    border-bottom:0;
}
.instruction-label{
    color:#1d4ed8;
    font-size:10px;
    font-weight:800;
    letter-spacing:.25px;
    text-transform:uppercase;
}
.instruction-teacher{
    margin-top:4px;
    font-size:13px;
    font-weight:750;
}
.instruction-meta{
    margin-top:4px;
    color:#64748b;
    font-size:11px;
    line-height:1.5;
}
.instruction-message{
    margin-top:9px;
    color:#334155;
    font-size:12px;
    line-height:1.55;
}
.instruction-action{
    margin-top:10px;
}
.modal textarea{
    min-height:120px;
}
</style>
</head>

<body>

<div class="page">

    <section class="hero mb-4">
        <h1>🔔 Teacher Requests</h1>
        <p>Review timetable-related requests, availability notes and messages from teachers.</p>
    </section>

    <?php if ($alertMessage !== ''): ?>
        <div class="alert alert-<?= h($alertType) ?> alert-dismissible fade show">
            <?= h($alertMessage) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <!-- SUMMARY -->
    <div class="row g-3 mb-4">

        <div class="col-6 col-lg-3">
            <div class="summary-card">
                <div class="summary-label">Pending</div>
                <div class="summary-value"><?= $counts['pending'] ?></div>
            </div>
        </div>

        <div class="col-6 col-lg-3">
            <div class="summary-card">
                <div class="summary-label">Approved</div>
                <div class="summary-value"><?= $counts['approved'] ?></div>
            </div>
        </div>

        <div class="col-6 col-lg-3">
            <div class="summary-card">
                <div class="summary-label">Rejected</div>
                <div class="summary-value"><?= $counts['rejected'] ?></div>
            </div>
        </div>

        <div class="col-6 col-lg-3">
            <div class="summary-card">
                <div class="summary-label">Completed</div>
                <div class="summary-value"><?= $counts['completed'] ?></div>
            </div>
        </div>

    </div>

    <!-- FILTERS -->
    <div class="filter-bar mb-4 d-flex flex-wrap gap-2">

        <?php foreach ($validFilters as $filterOption): ?>

            <a
                href="?status=<?= urlencode($filterOption) ?>"
                class="filter-btn <?= $filter === $filterOption ? 'active' : '' ?>"
            >
                <?= h(ucfirst($filterOption)) ?>

                <span class="ms-1">
                    <?= $counts[$filterOption] ?>
                </span>
            </a>

        <?php endforeach; ?>

    </div>

    <!-- =======================================================
         APPROVED SCHEDULING INSTRUCTIONS
         ======================================================= -->

    <section class="instruction-panel mb-4">

        <div class="instruction-head">

            <div>
                <div class="instruction-title">
                    <i class="bi bi-pin-angle me-1"></i>
                    Approved Scheduling Instructions
                </div>

                <div class="instruction-subtitle">
                    Approved teacher requests available while planning the timetable.
                </div>
            </div>

            <span class="badge text-bg-light">
                <?= count($approvedInstructions) ?> active
            </span>

        </div>

        <?php if (!$approvedInstructions): ?>

            <div class="empty">
                <div style="font-size:32px;margin-bottom:8px;">📌</div>
                <strong>No approved scheduling instructions.</strong>
                <div class="small mt-1">
                    Approve a teacher request and it will appear here.
                </div>
            </div>

        <?php else: ?>

            <?php foreach ($approvedInstructions as $instruction): ?>

                <?php
                $instructionType =
                    $typeLabels[$instruction['request_type']]
                    ?? ucfirst((string)$instruction['request_type']);

                $instructionTeacher =
                    trim((string)($instruction['faculty_name'] ?? ''))
                    ?: 'Teacher';
                ?>

                <div class="instruction-item">

                    <div class="instruction-label">
                        <?= h($instructionType) ?>
                    </div>

                    <div class="instruction-teacher">
                        <?= h($instructionTeacher) ?>
                    </div>

                    <div class="instruction-meta">

                        <?php if (!empty($instruction['request_date'])): ?>
                            📅 <?= h((string)$instruction['request_date']) ?>
                        <?php endif; ?>

                        <?php if (!empty($instruction['department_name'])): ?>
                            &nbsp; • &nbsp;
                            <?= h((string)$instruction['department_name']) ?>
                        <?php endif; ?>

                        <?php if (!empty($instruction['semester_number'])): ?>
                            &nbsp; • &nbsp;
                            Semester <?= (int)$instruction['semester_number'] ?>
                        <?php endif; ?>

                        <?php if (!empty($instruction['division_name'])): ?>
                            &nbsp; • &nbsp;
                            <?= h((string)$instruction['division_name']) ?>
                        <?php endif; ?>

                        <?php if (!empty($instruction['preferred_slot'])): ?>
                            &nbsp; • &nbsp;
                            Preferred: <?= h((string)$instruction['preferred_slot']) ?>
                        <?php endif; ?>

                        <?php if (!empty($instruction['requested_count'])): ?>
                            &nbsp; • &nbsp;
                            Sessions: <?= (int)$instruction['requested_count'] ?>
                        <?php endif; ?>

                    </div>

                    <div class="instruction-message">
                        <?= h((string)$instruction['message']) ?>
                    </div>

                    <div class="instruction-action">
                        <a
                            class="btn btn-sm btn-outline-primary"
                            href="/university_timetable/admin_requests.php?status=approved"
                        >
                            <i class="bi bi-eye me-1"></i>
                            View Approved Request
                        </a>
                    </div>

                </div>

            <?php endforeach; ?>

        <?php endif; ?>

    </section>

    <!-- REQUESTS -->
    <div class="d-grid gap-3">

        <?php if (!$requests): ?>

            <div class="request-card empty">
                <div style="font-size:42px;">📭</div>
                <strong>No requests found.</strong>
                <div class="small mt-1">
                    Teacher requests will appear here automatically.
                </div>
            </div>

        <?php else: ?>

            <?php foreach ($requests as $request): ?>

                <?php
                $status = strtolower((string)$request['status']);

                $statusClass = match ($status) {
                    'approved' => 'status-approved',
                    'rejected' => 'status-rejected',
                    'completed' => 'status-completed',
                    default => 'status-pending'
                };

                $requestLabel =
                    $typeLabels[$request['request_type']]
                    ?? ucfirst((string)$request['request_type']);
                ?>

                <article class="request-card">

                    <div class="request-head">

                        <div>
                            <div class="request-title">
                                <?= h($requestLabel) ?>
                                <span class="text-muted">
                                    #<?= (int)$request['request_id'] ?>
                                </span>
                            </div>

                            <div class="request-meta">

                                <strong>
                                    <?= h((string)($request['faculty_name'] ?: $request['requester_name'])) ?>
                                </strong>

                                <?php if (!empty($request['requester_email'])): ?>
                                    • <?= h((string)$request['requester_email']) ?>
                                <?php endif; ?>

                                <br>

                                Submitted:
                                <?= h((string)$request['created_at']) ?>

                            </div>
                        </div>

                        <span class="status <?= $statusClass ?>">
                            <?= h(ucfirst($status)) ?>
                        </span>

                    </div>

                    <div class="request-meta mt-3">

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

                        <div class="reply">
                            <div class="small fw-semibold mb-1">
                                <i class="bi bi-reply me-1"></i>
                                Admin Response
                            </div>

                            <div class="small">
                                <?= nl2br(h((string)$request['admin_response'])) ?>
                            </div>

                            <?php if (!empty($request['reviewer_name'])): ?>
                                <div class="request-meta mt-2">
                                    Replied by <?= h((string)$request['reviewer_name']) ?>
                                    <?php if (!empty($request['reviewed_at'])): ?>
                                        • <?= h((string)$request['reviewed_at']) ?>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </div>

                    <?php endif; ?>

                    <div class="action-row">

                        <?php if ($status === 'pending'): ?>

                            <form method="POST">
                                <input type="hidden" name="action" value="approve">
                                <input type="hidden" name="request_id" value="<?= (int)$request['request_id'] ?>">

                                <button
                                    class="btn btn-sm btn-success"
                                    type="submit"
                                >
                                    <i class="bi bi-check-lg me-1"></i>
                                    Approve
                                </button>
                            </form>

                            <form method="POST">
                                <input type="hidden" name="action" value="reject">
                                <input type="hidden" name="request_id" value="<?= (int)$request['request_id'] ?>">

                                <button
                                    class="btn btn-sm btn-outline-danger"
                                    type="submit"
                                >
                                    <i class="bi bi-x-lg me-1"></i>
                                    Reject
                                </button>
                            </form>

                        <?php elseif ($status === 'approved'): ?>

                            <form method="POST">
                                <input type="hidden" name="action" value="complete">
                                <input type="hidden" name="request_id" value="<?= (int)$request['request_id'] ?>">

                                <button
                                    class="btn btn-sm btn-primary"
                                    type="submit"
                                >
                                    <i class="bi bi-check2-circle me-1"></i>
                                    Mark Completed
                                </button>
                            </form>

                        <?php endif; ?>

                        <button
                            type="button"
                            class="btn btn-sm btn-outline-primary"
                            data-bs-toggle="modal"
                            data-bs-target="#replyModal"
                            data-request-id="<?= (int)$request['request_id'] ?>"
                            data-teacher="<?= h((string)($request['faculty_name'] ?: $request['requester_name'])) ?>"
                            data-message="<?= h((string)$request['admin_response']) ?>"
                        >
                            <i class="bi bi-reply me-1"></i>
                            <?= !empty($request['admin_response']) ? 'Edit Reply' : 'Reply' ?>
                        </button>

                    </div>

                </article>

            <?php endforeach; ?>

        <?php endif; ?>

    </div>

</div>

<!-- REPLY MODAL -->
<div
    class="modal fade"
    id="replyModal"
    tabindex="-1"
    aria-hidden="true"
>
    <div class="modal-dialog modal-dialog-centered">

        <div class="modal-content border-0 shadow">

            <form method="POST">

                <div class="modal-header">

                    <div>
                        <h5 class="modal-title">Reply to Teacher</h5>

                        <div
                            class="text-muted small"
                            id="replyTeacher"
                        ></div>
                    </div>

                    <button
                        type="button"
                        class="btn-close"
                        data-bs-dismiss="modal"
                    ></button>

                </div>

                <div class="modal-body">

                    <input
                        type="hidden"
                        name="action"
                        value="reply"
                    >

                    <input
                        type="hidden"
                        name="request_id"
                        id="replyRequestId"
                    >

                    <label class="form-label">
                        Admin Response
                    </label>

                    <textarea
                        name="admin_response"
                        id="replyText"
                        class="form-control"
                        placeholder="Write a response for the teacher..."
                        required
                    ></textarea>

                </div>

                <div class="modal-footer">

                    <button
                        type="button"
                        class="btn btn-light"
                        data-bs-dismiss="modal"
                    >
                        Cancel
                    </button>

                    <button
                        type="submit"
                        class="btn btn-primary"
                    >
                        Save Reply
                    </button>

                </div>

            </form>

        </div>

    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
const replyModal = document.getElementById('replyModal');

replyModal.addEventListener('show.bs.modal', function (event) {

    const button = event.relatedTarget;

    document.getElementById('replyRequestId').value =
        button.dataset.requestId || '';

    document.getElementById('replyTeacher').textContent =
        'Teacher: ' + (button.dataset.teacher || '');

    document.getElementById('replyText').value =
        button.dataset.message || '';
});
</script>

</body>
</html>
