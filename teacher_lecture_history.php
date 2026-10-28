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

$facultyId = currentFacultyId();
$teacherName = currentUserName();

if (!$facultyId) {
    http_response_code(403);
    exit('Your teacher account is not linked to a faculty record.');
}

$from = trim((string)($_GET['from'] ?? date('Y-m-01')));
$to   = trim((string)($_GET['to'] ?? date('Y-m-d')));

$fromObj = DateTime::createFromFormat('Y-m-d', $from);
$toObj   = DateTime::createFromFormat('Y-m-d', $to);

if (!$fromObj || $fromObj->format('Y-m-d') !== $from) {
    $from = date('Y-m-01');
    $fromObj = DateTime::createFromFormat('Y-m-d', $from);
}

if (!$toObj || $toObj->format('Y-m-d') !== $to) {
    $to = date('Y-m-d');
    $toObj = DateTime::createFromFormat('Y-m-d', $to);
}

if ($from > $to) {
    [$from, $to] = [$to, $from];
}

$rows = [];
$summary = [
    'pending' => 0,
    'conducted' => 0,
    'not_conducted' => 0
];

/*
 * Build actual calendar dates in the requested range, then map them
 * to the timetable's Monday-Saturday day names.
 */
$dates = [];
$cursor = new DateTimeImmutable($from);
$endObj = new DateTimeImmutable($to);

while ($cursor <= $endObj) {
    $dayName = $cursor->format('l');

    if ($dayName !== 'Sunday') {
        $dates[] = [
            'date' => $cursor->format('Y-m-d'),
            'day' => $dayName
        ];
    }

    $cursor = $cursor->modify('+1 day');
}

$stmt = mysqli_prepare(
    $conn,
    "SELECT
        t.timetable_id,
        t.day,
        t.lecture_slot,
        t.type,
        s.subject_name,
        d.division_name,
        dep.department_name,
        sem.semester_number,
        c.room_no,
        l.lab_no
     FROM timetable t
     LEFT JOIN subjects s
        ON s.subject_id = t.subject_id
     LEFT JOIN divisions d
        ON d.division_id = t.division_id
     LEFT JOIN departments dep
        ON dep.department_id = t.department_id
     LEFT JOIN semesters sem
        ON sem.semester_id = t.semester_id
     LEFT JOIN classrooms c
        ON c.room_id = t.classroom_id
     LEFT JOIN laboratories l
        ON l.lab_id = t.lab_id
     WHERE t.faculty_id = ?
     ORDER BY
        FIELD(
            t.day,
            'Monday',
            'Tuesday',
            'Wednesday',
            'Thursday',
            'Friday',
            'Saturday'
        ),
        t.lecture_slot"
);

$weeklyRows = [];

if ($stmt) {
    mysqli_stmt_bind_param($stmt, 'i', $facultyId);
    mysqli_stmt_execute($stmt);

    mysqli_stmt_bind_result(
        $stmt,
        $timetableId,
        $day,
        $lectureSlot,
        $type,
        $subjectName,
        $divisionName,
        $departmentName,
        $semesterNumber,
        $roomNo,
        $labNo
    );

    while (mysqli_stmt_fetch($stmt)) {
        $weeklyRows[] = [
            'timetable_id' => (int)$timetableId,
            'day' => (string)$day,
            'lecture_slot' => (int)$lectureSlot,
            'type' => (string)$type,
            'subject_name' => (string)($subjectName ?? 'Unassigned'),
            'division_name' => (string)($divisionName ?? ''),
            'department_name' => (string)($departmentName ?? ''),
            'semester_number' => $semesterNumber !== null ? (int)$semesterNumber : null,
            'room_no' => (string)($roomNo ?? ''),
            'lab_no' => (string)($labNo ?? '')
        ];
    }

    mysqli_stmt_close($stmt);
}

$statusMap = [];

if ($weeklyRows && $dates) {

    $statusStmt = mysqli_prepare(
        $conn,
        "SELECT
            timetable_id,
            lecture_date,
            status,
            reason,
            marked_at
         FROM lecture_status
         WHERE lecture_date BETWEEN ? AND ?
           AND timetable_id IN (
               SELECT timetable_id
               FROM timetable
               WHERE faculty_id = ?
           )"
    );

    if ($statusStmt) {

        mysqli_stmt_bind_param(
            $statusStmt,
            'ssi',
            $from,
            $to,
            $facultyId
        );

        mysqli_stmt_execute($statusStmt);

        mysqli_stmt_bind_result(
            $statusStmt,
            $statusTimetableId,
            $statusDate,
            $status,
            $reason,
            $markedAt
        );

        while (mysqli_stmt_fetch($statusStmt)) {
            $statusMap[
                $statusTimetableId . '|' . $statusDate
            ] = [
                'status' => (string)$status,
                'reason' => (string)($reason ?? ''),
                'marked_at' => (string)($markedAt ?? '')
            ];
        }

        mysqli_stmt_close($statusStmt);
    }
}

foreach ($dates as $dateRow) {

    foreach ($weeklyRows as $item) {

        if (strcasecmp(
            $item['day'],
            $dateRow['day']
        ) !== 0) {
            continue;
        }

        $key =
            $item['timetable_id'] .
            '|' .
            $dateRow['date'];

        $statusRecord =
            $statusMap[$key] ?? null;

        $status =
            $statusRecord['status'] ?? 'pending';

        if (!isset($summary[$status])) {
            $status = 'pending';
        }

        $summary[$status]++;

        $rows[] = [
            'date' => $dateRow['date'],
            'day' => $dateRow['day'],
            'slot' => $item['lecture_slot'],
            'subject' => $item['subject_name'],
            'type' => $item['type'],
            'division' => $item['division_name'],
            'department' => $item['department_name'],
            'semester' => $item['semester_number'],
            'resource' =>
                $item['lab_no'] !== ''
                ? 'Lab ' . $item['lab_no']
                : (
                    $item['room_no'] !== ''
                    ? 'Room ' . $item['room_no']
                    : '—'
                ),
            'status' => $status,
            'reason' => $statusRecord['reason'] ?? '',
            'marked_at' => $statusRecord['marked_at'] ?? ''
        ];
    }
}

usort(
    $rows,
    static function (array $a, array $b): int {
        $dateCompare = strcmp($a['date'], $b['date']);

        if ($dateCompare !== 0) {
            return $dateCompare;
        }

        return $a['slot'] <=> $b['slot'];
    }
);

$totalScheduled = count($rows);
$completedRate = $totalScheduled > 0
    ? round(
        ($summary['conducted'] / $totalScheduled) * 100,
        1
    )
    : null;
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Lecture History | AI University Timetable</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">

<style>
:root{
    --blue:#2563eb;
    --violet:#6d3df5;
    --page:#f5f7fb;
    --text:#172033;
    --muted:#64748b;
    --border:#e8ecf2;
}
body{
    margin:0;
    background:var(--page);
    color:var(--text);
    font-family:Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif;
}
.page{
    max-width:1400px;
    margin:0 auto;
    padding:28px 20px 45px;
}
.card-shell{
    background:#fff;
    border:0;
    border-radius:16px;
    box-shadow:0 8px 26px rgba(15,23,42,.055);
}
.hero{
    color:#fff;
    border-radius:18px;
    padding:24px;
    background:linear-gradient(135deg,#1769ff,#6d3df5);
}
.stat-card{
    padding:18px;
}
.label{
    color:var(--muted);
    font-size:11px;
    font-weight:700;
}
.number{
    margin-top:2px;
    font-size:24px;
    font-weight:760;
}
.table thead th{
    background:#f8fafc;
    font-size:11px;
    white-space:nowrap;
}
.table tbody td{
    font-size:11px;
    vertical-align:middle;
}
.status{
    display:inline-flex;
    align-items:center;
    gap:5px;
    padding:5px 8px;
    border-radius:999px;
    font-size:10px;
    font-weight:750;
}
.pending{
    background:#f8fafc;
    color:#64748b;
    border:1px solid #e2e8f0;
}
.conducted{
    background:#ecfdf5;
    color:#047857;
    border:1px solid #bbf7d0;
}
.not-conducted{
    background:#fef2f2;
    color:#b91c1c;
    border:1px solid #fecaca;
}
</style>
</head>

<body>
<div class="page">

    <div class="d-flex justify-content-between align-items-center gap-3 flex-wrap mb-3">
        <div>
            <h1 class="h3 mb-1">My Lecture History</h1>
            <div class="text-muted small">
                <?= h($teacherName) ?> • Scheduled lecture status
            </div>
        </div>

        <a href="/university_timetable/teacher_dashboard.php"
           class="btn btn-outline-primary btn-sm">
            <i class="bi bi-arrow-left me-1"></i>
            Teacher Dashboard
        </a>
    </div>

    <section class="hero mb-4">
        <h2 class="h5 mb-1">Lecture Conducted Report</h2>
        <p class="mb-0 small">
            Review scheduled lectures and the status you recorded for each date.
        </p>
    </section>

    <div class="card-shell p-3 mb-4">
        <form method="GET" class="row g-2 align-items-end">

            <div class="col-sm-5 col-md-3">
                <label class="form-label small fw-semibold">From</label>
                <input type="date" class="form-control" name="from" value="<?= h($from) ?>">
            </div>

            <div class="col-sm-5 col-md-3">
                <label class="form-label small fw-semibold">To</label>
                <input type="date" class="form-control" name="to" value="<?= h($to) ?>">
            </div>

            <div class="col-sm-2 col-md-auto">
                <button class="btn btn-primary" type="submit">
                    <i class="bi bi-search me-1"></i>
                    View
                </button>
            </div>
        </form>
    </div>

    <div class="row g-3 mb-4">

        <div class="col-6 col-lg-3">
            <div class="card-shell stat-card">
                <div class="label">Scheduled</div>
                <div class="number"><?= $totalScheduled ?></div>
            </div>
        </div>

        <div class="col-6 col-lg-3">
            <div class="card-shell stat-card">
                <div class="label">Conducted</div>
                <div class="number text-success"><?= $summary['conducted'] ?></div>
            </div>
        </div>

        <div class="col-6 col-lg-3">
            <div class="card-shell stat-card">
                <div class="label">Not Conducted</div>
                <div class="number text-danger"><?= $summary['not_conducted'] ?></div>
            </div>
        </div>

        <div class="col-6 col-lg-3">
            <div class="card-shell stat-card">
                <div class="label">Conducted Rate</div>
                <div class="number">
                    <?= $completedRate === null ? '—' : $completedRate . '%' ?>
                </div>
            </div>
        </div>

    </div>

    <section class="card-shell">

        <div class="p-3 border-bottom">
            <h3 class="h6 mb-1">Lecture Details</h3>
            <div class="text-muted small">
                <?= h(date('d M Y', strtotime($from))) ?>
                to
                <?= h(date('d M Y', strtotime($to))) ?>
            </div>
        </div>

        <div class="table-responsive">

            <table class="table table-hover mb-0">

                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Slot</th>
                        <th>Subject</th>
                        <th>Type</th>
                        <th>Division</th>
                        <th>Room/Lab</th>
                        <th>Status</th>
                        <th>Reason</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (!$rows): ?>

                    <tr>
                        <td colspan="8" class="text-center text-muted py-5">
                            No scheduled lectures found for this period.
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($rows as $row): ?>

                        <?php
                        $status = $row['status'];

                        $statusClass =
                            $status === 'conducted'
                            ? 'conducted'
                            : (
                                $status === 'not_conducted'
                                ? 'not-conducted'
                                : 'pending'
                            );

                        $statusLabel =
                            $status === 'conducted'
                            ? 'Conducted'
                            : (
                                $status === 'not_conducted'
                                ? 'Not Conducted'
                                : 'Pending'
                            );

                        $icon =
                            $status === 'conducted'
                            ? 'bi-check-circle'
                            : (
                                $status === 'not_conducted'
                                ? 'bi-x-circle'
                                : 'bi-clock'
                            );
                        ?>

                        <tr>

                            <td>
                                <?= h(date('d M Y', strtotime($row['date']))) ?>
                                <div class="text-muted">
                                    <?= h($row['day']) ?>
                                </div>
                            </td>

                            <td>
                                <?= (int)$row['slot'] ?>
                            </td>

                            <td>
                                <strong><?= h($row['subject']) ?></strong>
                            </td>

                            <td><?= h($row['type']) ?></td>
                            <td><?= h($row['division']) ?></td>
                            <td><?= h($row['resource']) ?></td>

                            <td>
                                <span class="status <?= $statusClass ?>">
                                    <i class="bi <?= $icon ?>"></i>
                                    <?= $statusLabel ?>
                                </span>
                            </td>

                            <td>
                                <?= $row['reason'] !== ''
                                    ? h($row['reason'])
                                    : '—'
                                ?>
                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

        <div class="p-3 border-top text-muted small">
            <strong>Pending</strong> means no status was recorded yet. It is
            not treated as “Not Conducted”.
        </div>

    </section>

</div>
</body>
</html>
