<?php
/**
 * Manage Generated Timetables
 *
 * Shows a list of currently stored/generated timetable sets, grouped by
 * Department + Semester + Division + Academic Year.
 * Allows deleting one division's complete timetable without touching
 * subjects, faculty, rooms, labs, or other divisions.
 */

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
require_once __DIR__ . '/../../config/database.php';

error_reporting(E_ALL);
ini_set('display_errors', '1');

function h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}


function redirectSelf(string $message = '', string $type = 'success'): void
{
    $embedded = defined('MANAGE_GENERATED_TIMETABLES_EMBEDDED')
        && MANAGE_GENERATED_TIMETABLES_EMBEDDED;

    if ($embedded) {
        $url = '/dashboard.php?page=manage_generated_timetables';
    } else {
        $url = strtok($_SERVER['REQUEST_URI'] ?? '', '?');

        if (!$url) {
            $url = '/admin/timetable/manage_generated_timetables.php';
        }
    }

    if ($message !== '') {
        $separator = (strpos($url, '?') !== false) ? '&' : '?';

        $url .= $separator . 'message=' . rawurlencode($message)
              . '&type=' . rawurlencode($type);
    }

    if (headers_sent()) {
        // The dashboard has already sent HTML; redirect in the browser.
        echo '<script>window.location.replace('
            . json_encode($url, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)
            . ');</script>';
        exit;
    }

    header('Location: ' . $url, true, 303);
    exit;
}


// ------------------------------------------------------------
// DELETE ACTIONS
// ------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = trim((string)($_POST['action'] ?? ''));

    if ($action === 'delete_division') {
        $divisionId = (int)($_POST['division_id'] ?? 0);

        if ($divisionId <= 0) {
            redirectSelf('Invalid division selected.', 'danger');
        }

        $stmt = mysqli_prepare($conn, 'DELETE FROM timetable WHERE division_id = ?');
        if (!$stmt) {
            redirectSelf('Unable to prepare delete: ' . mysqli_error($conn), 'danger');
        }

        mysqli_stmt_bind_param($stmt, 'i', $divisionId);
        if (!mysqli_stmt_execute($stmt)) {
            $error = mysqli_stmt_error($stmt);
            mysqli_stmt_close($stmt);
            redirectSelf('Delete failed: ' . $error, 'danger');
        }

        $deleted = mysqli_stmt_affected_rows($stmt);
        mysqli_stmt_close($stmt);

        redirectSelf($deleted . ' timetable row(s) deleted for the selected division.', 'success');
    }

    if ($action === 'delete_all') {
        $confirm = trim((string)($_POST['confirm_text'] ?? ''));
        if ($confirm !== 'DELETE ALL') {
            redirectSelf('Please type DELETE ALL to confirm.', 'danger');
        }

        if (!mysqli_query($conn, 'DELETE FROM timetable')) {
            redirectSelf('Unable to delete all timetable rows: ' . mysqli_error($conn), 'danger');
        }

        $deleted = mysqli_affected_rows($conn);
        redirectSelf($deleted . ' timetable row(s) deleted.', 'success');
    }
}

$message = trim((string)($_GET['message'] ?? ''));
$requestedMessageType = (string)($_GET['type'] ?? 'success');
$messageType = in_array($requestedMessageType, ['success','danger','warning','info'], true)
    ? $requestedMessageType
    : 'success';

// ------------------------------------------------------------
// LOAD STORED TIMETABLES
// ------------------------------------------------------------
$academicYearColumn = null;
$createdAtColumn = null;

$columnsResult = mysqli_query($conn, 'SHOW COLUMNS FROM timetable');
if ($columnsResult) {
    while ($column = mysqli_fetch_assoc($columnsResult)) {
        $name = $column['Field'];
        if ($name === 'academic_year') $academicYearColumn = $name;
        if ($name === 'year' && !$academicYearColumn) $academicYearColumn = $name;
        if ($name === 'created_at') $createdAtColumn = $name;
    }
}

$academicYearSelect = $academicYearColumn
    ? ', t.`' . $academicYearColumn . '` AS academic_year'
    : ', NULL AS academic_year';

$createdAtSelect = $createdAtColumn
    ? ', MAX(t.`' . $createdAtColumn . '`) AS last_generated'
    : ', NULL AS last_generated';

$sql = "
    SELECT
        t.department_id,
        dep.department_name,
        t.semester_id,
        sem.semester_number,
        t.division_id,
        d.division_name,
        COUNT(*) AS entry_count
        $academicYearSelect
        $createdAtSelect
    FROM timetable t
    LEFT JOIN departments dep
        ON dep.department_id = t.department_id
    LEFT JOIN divisions d
        ON d.division_id = t.division_id
    LEFT JOIN semesters sem
        ON sem.semester_id = t.semester_id
    GROUP BY
        t.department_id,
        dep.department_name,
        t.semester_id,
        sem.semester_number,
        t.division_id,
        d.division_name";

if ($academicYearColumn) {
    $sql .= ', t.`' . $academicYearColumn . '`';
}

$sql .= "
    ORDER BY
        dep.department_name,
        t.semester_id,
        d.division_name,
        last_generated DESC";

$result = mysqli_query($conn, $sql);
$rows = [];

if ($result) {
    while ($row = mysqli_fetch_assoc($result)) {
        $rows[] = $row;
    }
}

$totalRows = 0;
foreach ($rows as $row) {
    $totalRows += (int)$row['entry_count'];
}
?>
<?php
$isEmbedded = defined('MANAGE_GENERATED_TIMETABLES_EMBEDDED')
    && MANAGE_GENERATED_TIMETABLES_EMBEDDED;
if (!$isEmbedded):
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Manage Generated Timetables</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<?php endif; ?>
<style>
/* Scoped styling: only affects the Manage Generated Timetables page */
.manage-timetables-page {
    --mt-ink: #17233b;
    --mt-muted: #64748b;
    --mt-border: #e2e8f0;
    --mt-primary: #2563eb;
    color: var(--mt-ink) !important;
    font-family: Inter, "Segoe UI", Arial, sans-serif;
    font-size: 15px;
    line-height: 1.55;
}
.manage-timetables-page * { box-sizing: border-box; }
.manage-timetables-page .page-wrap {
    width: min(100% - 32px, 1250px);
    max-width: 1250px;
    margin: 28px auto;
    padding: 0;
}
.manage-timetables-page .hero {
    position: relative;
    overflow: hidden;
    display: flex;
    align-items: center;
    min-height: 124px;
    background: linear-gradient(120deg, #1769ff 0%, #3f4cf5 58%, #7138f4 100%) !important;
    color: #fff !important;
    border: 1px solid rgba(255,255,255,.22);
    border-radius: 20px;
    padding: 26px 30px;
    box-shadow: 0 14px 34px rgba(37,99,235,.16);
}
.manage-timetables-page .hero::after {
    content: "";
    position: absolute;
    width: 210px;
    height: 210px;
    right: -70px;
    top: -115px;
    border: 1px solid rgba(255,255,255,.18);
    border-radius: 50%;
    box-shadow: 0 0 0 18px rgba(255,255,255,.045), 0 0 0 38px rgba(255,255,255,.035);
    pointer-events: none;
}
.manage-timetables-page .hero > * { position: relative; z-index: 1; }
.manage-timetables-page .hero h2,
.manage-timetables-page .hero h1,
.manage-timetables-page .hero p {
    color: #fff !important;
}
.manage-timetables-page .hero h2 {
    margin: 0 0 5px;
    font-size: clamp(1.45rem, 2.2vw, 2rem);
    line-height: 1.25;
    font-weight: 750;
    letter-spacing: -.025em;
}
.manage-timetables-page .hero p { font-size: .98rem; opacity: .96; }
.manage-timetables-page .card {
    background: #fff !important;
    color: var(--mt-ink) !important;
    border: 1px solid #e8edf5 !important;
    border-radius: 17px;
    box-shadow: 0 8px 24px rgba(15,23,42,.055);
    overflow: hidden;
}
.manage-timetables-page .card-body { padding: 22px; }
.manage-timetables-page h4,
.manage-timetables-page h5 {
    color: var(--mt-ink);
    font-weight: 700;
    letter-spacing: -.015em;
}
.manage-timetables-page .text-muted { color: var(--mt-muted) !important; }
.manage-timetables-page .btn {
    border-radius: 9px;
    font-weight: 600;
    padding: 9px 14px;
    transition: transform .15s ease, box-shadow .15s ease, background-color .15s ease;
}
.manage-timetables-page .btn:hover {
    transform: translateY(-1px);
    box-shadow: 0 5px 12px rgba(15,23,42,.12);
}
.manage-timetables-page .btn-primary {
    background: #2563eb !important;
    border-color: #2563eb !important;
    color: #fff !important;
}
.manage-timetables-page .btn-light {
    background: #fff !important;
    border-color: rgba(255,255,255,.8) !important;
    color: #172033 !important;
}
.manage-timetables-page .btn-danger {
    background: #ef4444 !important;
    border-color: #ef4444 !important;
    color: #fff !important;
}
.manage-timetables-page .btn-outline-danger {
    color: #dc2626 !important;
    border-color: #fca5a5 !important;
    background: #fff !important;
}
.manage-timetables-page .table-responsive { border-radius: 0 0 16px 16px; }
.manage-timetables-page .table {
    width: 100%;
    margin: 0;
    color: var(--mt-ink) !important;
    font-size: .94rem;
    border-collapse: separate;
    border-spacing: 0;
}
.manage-timetables-page .table thead th {
    background: #1e293b !important;
    color: #fff !important;
    font-weight: 700;
    border: 0 !important;
    padding: 15px 13px;
    white-space: nowrap;
}
.manage-timetables-page .table tbody td {
    background: #fff !important;
    color: #263449 !important;
    padding: 16px 13px;
    vertical-align: middle;
    border-bottom: 1px solid #e8edf4 !important;
}
.manage-timetables-page .table tbody tr:last-child td { border-bottom: 0 !important; }
.manage-timetables-page .table-hover tbody tr:hover td { background: #f7faff !important; }
.manage-timetables-page .table td strong { color: #17233b; font-weight: 700; }
.manage-timetables-page .badge {
    display: inline-block;
    border-radius: 999px;
    padding: .42em .72em;
    font-weight: 700;
    letter-spacing: .01em;
}
.manage-timetables-page .text-bg-primary {
    background: #2563eb !important;
    color: #fff !important;
}
.manage-timetables-page .text-bg-secondary {
    background: #64748b !important;
    color: #fff !important;
}
.manage-timetables-page .danger-zone {
    background: #fff7f7 !important;
    border: 1px solid #fecaca !important;
}
.manage-timetables-page .danger-zone h5 { color: #b91c1c !important; }
.manage-timetables-page .danger-zone p { color: #334155; }
.manage-timetables-page .alert {
    border-radius: 12px;
    padding: 14px 18px;
}
.manage-timetables-page .modal-content {
    border: 0;
    border-radius: 16px;
    box-shadow: 0 20px 60px rgba(15,23,42,.2);
}
.manage-timetables-page .modal-header,
.manage-timetables-page .modal-footer { border-color: #e8edf4; }
@media (max-width: 768px) {
    .manage-timetables-page .page-wrap {
        width: calc(100% - 24px);
        margin: 16px auto;
    }
    .manage-timetables-page .hero { padding: 20px; border-radius: 16px; }
    .manage-timetables-page .hero .d-flex { align-items: flex-start !important; }
    .manage-timetables-page .card-body { padding: 16px; }
    .manage-timetables-page .table { min-width: 850px; }
    .manage-timetables-page .btn { white-space: nowrap; }
}
</style>
<?php if (!$isEmbedded): ?>
</head>
<body>
<?php endif; ?>
<div class="manage-timetables-page">
<div class="page-wrap">

    <div class="hero mb-4">
        <div class="d-flex justify-content-between align-items-center gap-3 flex-wrap">
            <div>
                <h2 class="mb-1">🗑️ Manage Generated Timetables</h2>
                <p class="mb-0">View previously generated timetable data and delete a division's timetable before generating again.</p>
            </div>
        </div>
    </div>

    <?php if ($message !== ''): ?>
        <div class="alert alert-<?= h($messageType) ?> alert-dismissible fade show">
            <?= h($message) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <div class="card mb-4">
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                <div>
                    <h4 class="mb-1">📋 Existing Timetable Sets</h4>
                    <div class="text-muted">
                        <?= count($rows) ?> division timetable set(s) • <?= $totalRows ?> database row(s)
                    </div>
                </div>
                <a href="/dashboard.php?page=view_timetable" class="btn btn-primary">
                    📅 View Timetable
                </a>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-body p-0">
            <?php if (!$rows): ?>
                <div class="p-5 text-center">
                    <div style="font-size:48px">📭</div>
                    <h4>No generated timetable found</h4>
                    <p class="text-muted mb-3">Generate a timetable from the AI Generator first.</p>
                    <a href="/dashboard.php?page=generate_timetable" class="btn btn-primary">Generate Timetable</a>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-dark">
                        <tr>
                            <th>#</th>
                            <th>Department</th>
                            <th>Semester</th>
                            <th>Division</th>
                            <th>Academic Year</th>
                            <th>Entries</th>
                            <th>Last Generated</th>
                            <th class="text-end">Action</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($rows as $index => $row): ?>
                            <tr>
                                <td><?= $index + 1 ?></td>
                                <td><strong><?= h($row['department_name'] ?: ('Department ' . $row['department_id'])) ?></strong></td>
                                <td>
                                    <?= $row['semester_number'] !== null
                                        ? 'Semester ' . h($row['semester_number'])
                                        : 'Semester ' . h($row['semester_id']) ?>
                                </td>
                                <td><span class="badge text-bg-primary"><?= h($row['division_name'] ?: ('Division ' . $row['division_id'])) ?></span></td>
                                <td><?= h($row['academic_year'] ?? '') ?: '<span class="text-muted">—</span>' ?></td>
                                <td><span class="badge text-bg-secondary"><?= (int)$row['entry_count'] ?></span></td>
                                <td>
                                    <?php if (!empty($row['last_generated'])): ?>
                                        <?= h($row['last_generated']) ?>
                                    <?php else: ?>
                                        <span class="text-muted">Not available</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end">
                                    <form method="POST" class="d-inline" onsubmit="return confirm('Delete the complete timetable for <?= h($row['division_name'] ?: ('Division ' . $row['division_id'])) ?>? This cannot be undone.');">
                                        <input type="hidden" name="action" value="delete_division">
                                        <input type="hidden" name="division_id" value="<?= (int)$row['division_id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-danger">
                                            🗑️ Delete Timetable
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($rows): ?>
        <div class="card danger-zone mt-4">
            <div class="card-body">
                <h5 class="text-danger">⚠️ Delete All Generated Timetables</h5>
                <p class="mb-3">
                    This removes every row from the <code>timetable</code> table. It does not delete subjects, faculty, classrooms, laboratories, divisions, or scheduling settings.
                </p>
                <button class="btn btn-outline-danger" data-bs-toggle="modal" data-bs-target="#deleteAllModal">
                    🗑️ Delete All Timetables
                </button>
            </div>
        </div>
    <?php endif; ?>
</div>

<div class="modal fade" id="deleteAllModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST">
                <div class="modal-header">
                    <h5 class="modal-title text-danger">Delete All Timetables?</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p>This will permanently delete <strong>all generated timetable rows</strong>.</p>
                    <label class="form-label">Type <strong>DELETE ALL</strong> to confirm.</label>
                    <input type="text" name="confirm_text" class="form-control" autocomplete="off" required>
                    <input type="hidden" name="action" value="delete_all">
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-danger">Delete Everything</button>
                </div>
            </form>
        </div>
    </div>
</div>
</div>

<?php if (!$isEmbedded): ?>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
<?php endif; ?>
