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

$from = trim((string)($_GET['from'] ?? date('Y-m-01')));
$to = trim((string)($_GET['to'] ?? date('Y-m-d')));

$fromObj = DateTime::createFromFormat('Y-m-d', $from);
$toObj = DateTime::createFromFormat('Y-m-d', $to);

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

/* Faculty summary from actual recorded lecture statuses. */
$report = [];

$stmt = mysqli_prepare(
    $conn,
    "SELECT
        f.faculty_id,
        f.name AS faculty_name,

        COALESCE(
            SUM(
                CASE WHEN ls.status = 'conducted'
                THEN 1 ELSE 0 END
            ),
            0
        ) AS conducted_count,

        COALESCE(
            SUM(
                CASE WHEN ls.status = 'not_conducted'
                THEN 1 ELSE 0 END
            ),
            0
        ) AS not_conducted_count,

        COUNT(ls.lecture_status_id) AS marked_count

     FROM faculty f

     LEFT JOIN timetable t
        ON t.faculty_id = f.faculty_id

     LEFT JOIN lecture_status ls
        ON ls.timetable_id = t.timetable_id
       AND ls.lecture_date BETWEEN ? AND ?

     GROUP BY
        f.faculty_id,
        f.name

     ORDER BY
        f.name"
);

if ($stmt) {

    mysqli_stmt_bind_param(
        $stmt,
        'ss',
        $from,
        $to
    );

    mysqli_stmt_execute($stmt);

    mysqli_stmt_bind_result(
        $stmt,
        $facultyId,
        $facultyName,
        $conductedCount,
        $notConductedCount,
        $markedCount
    );

    while (mysqli_stmt_fetch($stmt)) {

        $report[] = [
            'faculty_id' => (int)$facultyId,
            'faculty_name' => (string)$facultyName,
            'conducted' => (int)$conductedCount,
            'not_conducted' => (int)$notConductedCount,
            'marked' => (int)$markedCount
        ];
    }

    mysqli_stmt_close($stmt);
}

/*
 * Calculate total scheduled lectures in the date range for each faculty.
 * A timetable row repeats on every matching weekday, excluding Sunday.
 */
function countScheduledForRange(
    string $from,
    string $to,
    array $facultyDays
): int {
    $days = [];

    $cursor = new DateTimeImmutable($from);
    $end = new DateTimeImmutable($to);

    while ($cursor <= $end) {
        $day = $cursor->format('l');

        if (
            $day !== 'Sunday'
            &&
            isset($facultyDays[$day])
        ) {
            $days[$day] = true;
        }

        $cursor = $cursor->modify('+1 day');
    }

    return array_sum(
        array_map(
            static fn(int $count, string $day): int =>
                $count,
            array_values($facultyDays),
            array_keys($facultyDays)
        )
    );
}

/*
 * Load timetable day counts per faculty.
 */
$dayCounts = [];

$stmt = mysqli_prepare(
    $conn,
    "SELECT
        faculty_id,
        day,
        COUNT(*) AS total
     FROM timetable
     GROUP BY
        faculty_id,
        day"
);

if ($stmt) {

    mysqli_stmt_execute($stmt);

    mysqli_stmt_bind_result(
        $stmt,
        $facultyId,
        $day,
        $total
    );

    while (mysqli_stmt_fetch($stmt)) {

        if (!isset($dayCounts[(int)$facultyId])) {
            $dayCounts[(int)$facultyId] = [];
        }

        $dayCounts[(int)$facultyId][(string)$day] =
            (int)$total;
    }

    mysqli_stmt_close($stmt);
}

$totalScheduledAll = 0;
$totalConducted = 0;
$totalNotConducted = 0;
$totalPending = 0;

foreach ($report as &$row) {

    $facultyDays =
        $dayCounts[$row['faculty_id']] ?? [];

    $scheduled = 0;

    $cursor = new DateTimeImmutable($from);
    $endObj = new DateTimeImmutable($to);

    while ($cursor <= $endObj) {

        $day = $cursor->format('l');

        if (isset($facultyDays[$day])) {
            $scheduled += $facultyDays[$day];
        }

        $cursor = $cursor->modify('+1 day');
    }

    $pending = max(
        0,
        $scheduled
        - $row['conducted']
        - $row['not_conducted']
    );

    $row['scheduled'] = $scheduled;
    $row['pending'] = $pending;

    $row['conducted_rate'] =
        $scheduled > 0
        ? round(
            ($row['conducted'] / $scheduled) * 100,
            1
        )
        : null;

    $totalScheduledAll += $scheduled;
    $totalConducted += $row['conducted'];
    $totalNotConducted += $row['not_conducted'];
    $totalPending += $pending;
}
unset($row);

$overallConductedRate =
    $totalScheduledAll > 0
    ? round(
        ($totalConducted / $totalScheduledAll) * 100,
        1
    )
    : null;
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">

<title>Lecture Conducted Report | AI University Timetable</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">

<style>
:root{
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
    padding:25px;
    background:linear-gradient(135deg,#1769ff,#6d3df5);
}
.stat{
    padding:18px;
}
.label{
    color:var(--muted);
    font-size:11px;
    font-weight:700;
}
.num{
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
.rate{
    font-weight:760;
}
.bar{
    height:7px;
    background:#eef2f7;
    border-radius:999px;
    overflow:hidden;
}
.bar > span{
    display:block;
    height:100%;
    background:linear-gradient(90deg,#2563eb,#6d3df5);
}
</style>
</head>

<body>

<div class="page">

    <div class="d-flex justify-content-between align-items-center gap-3 flex-wrap mb-3">

        <div>
            <h1 class="h3 mb-1">
                Lecture Conducted Report
            </h1>

            <div class="text-muted small">
                Admin • Faculty lecture status
            </div>
        </div>

        <div class="d-flex gap-2">

            <a
                href="/university_timetable/dashboard.php"
                class="btn btn-outline-primary btn-sm"
            >
                <i class="bi bi-speedometer2 me-1"></i>
                Dashboard
            </a>

            <a
                href="/university_timetable/admin_faculty_attendance.php"
                class="btn btn-primary btn-sm"
            >
                <i class="bi bi-person-check me-1"></i>
                Faculty Attendance
            </a>

        </div>

    </div>

    <section class="hero mb-4">

        <h2 class="h5 mb-1">
            Faculty Lecture Status
        </h2>

        <p class="mb-0 small">
            Review scheduled, conducted, not-conducted and pending
            lecture records for the selected date range.
        </p>

    </section>

    <div class="card-shell p-3 mb-4">

        <form method="GET" class="row g-2 align-items-end">

            <div class="col-sm-5 col-md-3">
                <label class="form-label small fw-semibold">
                    From
                </label>

                <input
                    type="date"
                    class="form-control"
                    name="from"
                    value="<?= h($from) ?>"
                >
            </div>

            <div class="col-sm-5 col-md-3">
                <label class="form-label small fw-semibold">
                    To
                </label>

                <input
                    type="date"
                    class="form-control"
                    name="to"
                    value="<?= h($to) ?>"
                >
            </div>

            <div class="col-sm-2 col-md-auto">

                <button
                    class="btn btn-primary"
                    type="submit"
                >
                    <i class="bi bi-bar-chart-line me-1"></i>
                    View Report
                </button>

            </div>

        </form>

    </div>

    <div class="row g-3 mb-4">

        <div class="col-6 col-xl-3">
            <div class="card-shell stat">
                <div class="label">Scheduled</div>
                <div class="num"><?= $totalScheduledAll ?></div>
            </div>
        </div>

        <div class="col-6 col-xl-3">
            <div class="card-shell stat">
                <div class="label">Conducted</div>
                <div class="num text-success"><?= $totalConducted ?></div>
            </div>
        </div>

        <div class="col-6 col-xl-3">
            <div class="card-shell stat">
                <div class="label">Not Conducted</div>
                <div class="num text-danger"><?= $totalNotConducted ?></div>
            </div>
        </div>

        <div class="col-6 col-xl-3">
            <div class="card-shell stat">
                <div class="label">Conducted Rate</div>
                <div class="num">
                    <?= $overallConductedRate === null
                        ? '—'
                        : $overallConductedRate . '%'
                    ?>
                </div>
            </div>
        </div>

    </div>

    <section class="card-shell">

        <div class="p-3 border-bottom">

            <h3 class="h6 mb-1">
                Faculty Summary
            </h3>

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
                        <th>Faculty</th>
                        <th>Scheduled</th>
                        <th>Conducted</th>
                        <th>Not Conducted</th>
                        <th>Pending</th>
                        <th>Conducted Rate</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (!$report): ?>

                    <tr>
                        <td colspan="6" class="text-center text-muted py-5">
                            No faculty data found.
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($report as $row): ?>

                        <?php
                        $rate = $row['conducted_rate'];
                        $rateValue =
                            $rate === null
                            ? 0
                            : max(
                                0,
                                min(100, $rate)
                            );
                        ?>

                        <tr>

                            <td>
                                <strong>
                                    <?= h($row['faculty_name']) ?>
                                </strong>
                            </td>

                            <td>
                                <?= $row['scheduled'] ?>
                            </td>

                            <td class="text-success fw-semibold">
                                <?= $row['conducted'] ?>
                            </td>

                            <td class="text-danger fw-semibold">
                                <?= $row['not_conducted'] ?>
                            </td>

                            <td class="text-warning fw-semibold">
                                <?= $row['pending'] ?>
                            </td>

                            <td style="min-width:160px;">

                                <div class="rate mb-1">
                                    <?= $rate === null
                                        ? 'Not enough data'
                                        : $rate . '%'
                                    ?>
                                </div>

                                <div class="bar">
                                    <span
                                        style="width:<?= $rateValue ?>%"
                                    ></span>
                                </div>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

        <div class="p-3 border-top text-muted small">
            <strong>Pending</strong> means the lecture was scheduled but no
            Conducted/Not Conducted status has been recorded. It is not
            automatically treated as Not Conducted.
        </div>

    </section>

</div>

</body>
</html>
