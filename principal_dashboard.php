<?php
declare(strict_types=1);

session_start();

require_once __DIR__ . '/auth.php';
requireRole(['principal']);

require_once __DIR__ . '/config/database.php';

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

/* ------------------------------------------------------------
 * REPORT PERIOD
 * ------------------------------------------------------------ */
$month = trim((string)($_GET['month'] ?? date('Y-m')));

$monthObj = DateTime::createFromFormat('!Y-m', $month);

if (!$monthObj || $monthObj->format('Y-m') !== $month) {
    $month = date('Y-m');
    $monthObj = DateTime::createFromFormat('!Y-m', $month);
}

$monthStart = $monthObj->format('Y-m-01');
$monthEnd = $monthObj
    ->modify('last day of this month')
    ->format('Y-m-d');

$principalName = trim(
    (string)(
        $_SESSION['full_name']
        ?? 'Principal'
    )
);

if ($principalName === '') {
    $principalName = 'Principal';
}

/* ------------------------------------------------------------
 * SYSTEM COUNTS
 * ------------------------------------------------------------ */
$facultyCount = 0;
$departmentCount = 0;
$subjectCount = 0;
$pendingRequests = 0;

$result = mysqli_query(
    $conn,
    "SELECT COUNT(*) AS total FROM faculty"
);

if ($result && ($row = mysqli_fetch_assoc($result))) {
    $facultyCount = (int)$row['total'];
}

$result = mysqli_query(
    $conn,
    "SELECT COUNT(*) AS total FROM departments"
);

if ($result && ($row = mysqli_fetch_assoc($result))) {
    $departmentCount = (int)$row['total'];
}

$result = mysqli_query(
    $conn,
    "SELECT COUNT(*) AS total FROM subjects"
);

if ($result && ($row = mysqli_fetch_assoc($result))) {
    $subjectCount = (int)$row['total'];
}

$result = mysqli_query(
    $conn,
    "SELECT COUNT(*) AS total
     FROM faculty_requests
     WHERE status = 'pending'"
);

if ($result && ($row = mysqli_fetch_assoc($result))) {
    $pendingRequests = (int)$row['total'];
}

/* ------------------------------------------------------------
 * PERIOD ATTENDANCE SUMMARY
 * ------------------------------------------------------------ */
$summary = [
    'Present' => 0,
    'Late' => 0,
    'Absent' => 0,
    'Leave' => 0
];

$stmt = mysqli_prepare(
    $conn,
    "SELECT
        attendance_status,
        COUNT(*) AS total
     FROM faculty_attendance
     WHERE attendance_date BETWEEN ? AND ?
     GROUP BY attendance_status"
);

if ($stmt) {

    mysqli_stmt_bind_param(
        $stmt,
        'ss',
        $monthStart,
        $monthEnd
    );

    mysqli_stmt_execute($stmt);

    mysqli_stmt_bind_result(
        $stmt,
        $status,
        $total
    );

    while (mysqli_stmt_fetch($stmt)) {

        if (isset($summary[$status])) {
            $summary[$status] = (int)$total;
        }
    }

    mysqli_stmt_close($stmt);
}

$totalMarked = array_sum($summary);

/*
 * Attendance rate:
 * Present + Late are counted as attended.
 */
$attendanceRate = $totalMarked > 0
    ? round(
        (
            ($summary['Present'] + $summary['Late'])
            / $totalMarked
        ) * 100,
        1
    )
    : null;

/* ------------------------------------------------------------
 * TODAY
 * ------------------------------------------------------------ */
$today = date('Y-m-d');

$todaySummary = [
    'Present' => 0,
    'Late' => 0,
    'Absent' => 0,
    'Leave' => 0
];

$stmt = mysqli_prepare(
    $conn,
    "SELECT
        attendance_status,
        COUNT(*) AS total
     FROM faculty_attendance
     WHERE attendance_date = ?
     GROUP BY attendance_status"
);

if ($stmt) {

    mysqli_stmt_bind_param(
        $stmt,
        's',
        $today
    );

    mysqli_stmt_execute($stmt);

    mysqli_stmt_bind_result(
        $stmt,
        $status,
        $total
    );

    while (mysqli_stmt_fetch($stmt)) {

        if (isset($todaySummary[$status])) {
            $todaySummary[$status] = (int)$total;
        }
    }

    mysqli_stmt_close($stmt);
}

/* ------------------------------------------------------------
 * FACULTY REPORT
 * ------------------------------------------------------------ */
$facultyReport = [];

$sql = "
    SELECT
        f.faculty_id,
        f.name AS faculty_name,

        COALESCE(
            SUM(
                CASE
                    WHEN fa.attendance_status = 'Present'
                    THEN 1 ELSE 0
                END
            ),
            0
        ) AS present_days,

        COALESCE(
            SUM(
                CASE
                    WHEN fa.attendance_status = 'Late'
                    THEN 1 ELSE 0
                END
            ),
            0
        ) AS late_days,

        COALESCE(
            SUM(
                CASE
                    WHEN fa.attendance_status = 'Absent'
                    THEN 1 ELSE 0
                END
            ),
            0
        ) AS absent_days,

        COALESCE(
            SUM(
                CASE
                    WHEN fa.attendance_status = 'Leave'
                    THEN 1 ELSE 0
                END
            ),
            0
        ) AS leave_days,

        COUNT(fa.attendance_id) AS marked_days,

        (
            SELECT COUNT(*)
            FROM timetable tw
            WHERE tw.faculty_id = f.faculty_id
        ) AS weekly_timetable_entries

    FROM faculty f

    LEFT JOIN faculty_attendance fa
        ON fa.faculty_id = f.faculty_id
       AND fa.attendance_date BETWEEN ? AND ?

    GROUP BY
        f.faculty_id,
        f.name

    ORDER BY
        f.name
";

$stmt = mysqli_prepare($conn, $sql);

if ($stmt) {

    mysqli_stmt_bind_param(
        $stmt,
        'ss',
        $monthStart,
        $monthEnd
    );

    mysqli_stmt_execute($stmt);

    mysqli_stmt_bind_result(
        $stmt,
        $facultyId,
        $facultyName,
        $presentDays,
        $lateDays,
        $absentDays,
        $leaveDays,
        $markedDays,
        $weeklyEntries
    );

    while (mysqli_stmt_fetch($stmt)) {

        $markedDays = (int)$markedDays;
        $attendedDays =
            (int)$presentDays +
            (int)$lateDays;

        $rate = $markedDays > 0
            ? round(
                ($attendedDays / $markedDays) * 100,
                1
            )
            : null;

        $facultyReport[] = [
            'faculty_id' => (int)$facultyId,
            'faculty_name' => (string)$facultyName,
            'present_days' => (int)$presentDays,
            'late_days' => (int)$lateDays,
            'absent_days' => (int)$absentDays,
            'leave_days' => (int)$leaveDays,
            'marked_days' => $markedDays,
            'rate' => $rate,
            'weekly_entries' => (int)$weeklyEntries
        ];
    }

    mysqli_stmt_close($stmt);
}

/* ------------------------------------------------------------
 * LAST 7 DAYS TREND
 * ------------------------------------------------------------ */
$trend = [];

$trendStart =
    (new DateTimeImmutable('today'))
    ->modify('-6 days')
    ->format('Y-m-d');

$stmt = mysqli_prepare(
    $conn,
    "SELECT
        attendance_date,

        SUM(
            attendance_status = 'Present'
        ) AS present_count,

        SUM(
            attendance_status = 'Late'
        ) AS late_count,

        SUM(
            attendance_status = 'Absent'
        ) AS absent_count,

        SUM(
            attendance_status = 'Leave'
        ) AS leave_count

     FROM faculty_attendance

     WHERE attendance_date BETWEEN ? AND ?

     GROUP BY attendance_date

     ORDER BY attendance_date"
);

if ($stmt) {

    mysqli_stmt_bind_param(
        $stmt,
        'ss',
        $trendStart,
        $today
    );

    mysqli_stmt_execute($stmt);

    mysqli_stmt_bind_result(
        $stmt,
        $trendDate,
        $presentCount,
        $lateCount,
        $absentCount,
        $leaveCount
    );

    while (mysqli_stmt_fetch($stmt)) {

        $trend[$trendDate] = [
            'Present' => (int)$presentCount,
            'Late' => (int)$lateCount,
            'Absent' => (int)$absentCount,
            'Leave' => (int)$leaveCount
        ];
    }

    mysqli_stmt_close($stmt);
}

/* Ensure every day is represented. */
$trendRows = [];

$trendCursor = new DateTimeImmutable($trendStart);
$trendEndObj = new DateTimeImmutable($today);

while ($trendCursor <= $trendEndObj) {

    $key = $trendCursor->format('Y-m-d');

    $trendRows[] = [
        'date' => $key,
        'label' => $trendCursor->format('D, d M'),
        'Present' => $trend[$key]['Present'] ?? 0,
        'Late' => $trend[$key]['Late'] ?? 0,
        'Absent' => $trend[$key]['Absent'] ?? 0,
        'Leave' => $trend[$key]['Leave'] ?? 0
    ];

    $trendCursor =
        $trendCursor->modify('+1 day');
}

/* ------------------------------------------------------------
 * PRINCIPAL DISPLAY
 * ------------------------------------------------------------ */
$monthLabel = $monthObj->format('F Y');

?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">

<title>Principal Dashboard | AI University Timetable</title>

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
    --blue2:#3b82f6;
    --violet:#6d3df5;
    --page:#f5f7fb;
    --text:#172033;
    --muted:#64748b;
    --border:#e7ebf1;
}
body{
    margin:0;
    background:var(--page);
    color:var(--text);
    font-family:Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif;
}
.page{
    max-width:1450px;
    margin:0 auto;
    padding:26px 20px 45px;
}
.topbar{
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:15px;
    margin-bottom:20px;
    flex-wrap:wrap;
}
.brand h1{
    margin:0;
    font-size:26px;
    font-weight:760;
}
.brand p{
    margin:5px 0 0;
    color:var(--muted);
    font-size:13px;
}
.user{
    display:flex;
    align-items:center;
    gap:10px;
}
.avatar{
    width:43px;
    height:43px;
    border-radius:13px;
    display:flex;
    align-items:center;
    justify-content:center;
    color:#fff;
    background:linear-gradient(135deg,var(--blue),var(--violet));
}
.user strong{
    display:block;
    font-size:13px;
}
.user span{
    color:var(--muted);
    font-size:11px;
}
.logout{
    text-decoration:none;
    color:#475569;
    background:#fff;
    border:1px solid var(--border);
    padding:9px 12px;
    border-radius:10px;
    font-size:12px;
    font-weight:650;
}
.hero{
    padding:26px;
    color:#fff;
    border-radius:19px;
    background:
        radial-gradient(
            circle at 92% 15%,
            rgba(255,255,255,.13),
            transparent 25%
        ),
        linear-gradient(135deg,#1769ff,#6d3df5);
    box-shadow:0 15px 38px rgba(37,99,235,.15);
}
.hero h2{
    margin:0;
    font-size:24px;
    font-weight:760;
}
.hero p{
    margin:7px 0 0;
    max-width:850px;
    opacity:.88;
    line-height:1.55;
    font-size:13px;
}
.card-shell{
    border:0;
    border-radius:16px;
    background:#fff;
    box-shadow:0 8px 26px rgba(15,23,42,.055);
}
.stat-card{
    padding:18px;
}
.stat-icon{
    width:42px;
    height:42px;
    border-radius:12px;
    display:flex;
    align-items:center;
    justify-content:center;
    font-size:19px;
}
.icon-blue{
    color:#2563eb;
    background:#eff6ff;
}
.icon-green{
    color:#059669;
    background:#ecfdf5;
}
.icon-red{
    color:#dc2626;
    background:#fef2f2;
}
.icon-violet{
    color:#6d28d9;
    background:#f5f3ff;
}
.stat-label{
    margin-top:10px;
    color:var(--muted);
    font-size:11px;
    font-weight:650;
}
.stat-number{
    margin-top:1px;
    font-size:25px;
    font-weight:760;
}
.stat-sub{
    color:#94a3b8;
    font-size:10px;
}
.section-head{
    padding:18px 20px;
    border-bottom:1px solid #eef2f7;
}
.section-head h3{
    margin:0;
    font-size:16px;
    font-weight:730;
}
.section-head p{
    margin:4px 0 0;
    color:var(--muted);
    font-size:11px;
}
.section-body{
    padding:20px;
}
.month-form{
    display:flex;
    align-items:end;
    gap:8px;
}
.table thead th{
    background:#f8fafc;
    font-size:10px;
    font-weight:750;
    color:#475569;
    white-space:nowrap;
}
.table tbody td{
    font-size:11px;
    vertical-align:middle;
}
.rate{
    font-weight:760;
}
.rate-good{
    color:#047857;
}
.rate-mid{
    color:#b45309;
}
.rate-none{
    color:#94a3b8;
}
.progress{
    height:7px;
    background:#eef2f7;
}
.trend-row{
    padding:12px 0;
    border-bottom:1px solid #f1f5f9;
}
.trend-row:last-child{
    border-bottom:0;
}
.trend-day{
    width:95px;
    color:#475569;
    font-size:11px;
    font-weight:650;
}
.trend-bar{
    height:8px;
    background:#eef2f7;
    border-radius:999px;
    overflow:hidden;
}
.trend-fill{
    height:100%;
    float:left;
}
.trend-present{background:#16a34a;}
.trend-late{background:#f59e0b;}
.trend-absent{background:#ef4444;}
.trend-leave{background:#8b5cf6;}
.legend{
    display:flex;
    gap:14px;
    flex-wrap:wrap;
    margin-top:14px;
}
.legend span{
    font-size:10px;
    color:#64748b;
}
.dot{
    display:inline-block;
    width:7px;
    height:7px;
    border-radius:50%;
    margin-right:5px;
}
.dot-present{background:#16a34a;}
.dot-late{background:#f59e0b;}
.dot-absent{background:#ef4444;}
.dot-leave{background:#8b5cf6;}
.definition{
    padding:12px 13px;
    background:#f8fafc;
    border-radius:10px;
    color:#64748b;
    font-size:10px;
    line-height:1.5;
}
</style>
</head>

<body>

<div class="page">

    <!-- TOP BAR -->
    <div class="topbar">

        <div class="brand">
            <h1>Principal Dashboard</h1>
            <p>AI University Timetable System • Institutional Overview</p>
        </div>

        <div class="user">

            <div class="avatar">
                <i class="bi bi-mortarboard-fill"></i>
            </div>

            <div>
                <strong><?= h($principalName) ?></strong>
                <span>Principal</span>
            </div>

            <a
                class="btn btn-primary btn-sm px-3"
                href="/university_timetable/admin/ai_assistant/"
            >
                <i class="bi bi-stars me-1"></i>
                AI Assistant
            </a>

            <a
                class="logout"
                href="/university_timetable/logout.php"
            >
                <i class="bi bi-box-arrow-right me-1"></i>
                Logout
            </a>

        </div>

    </div>

    <!-- HERO -->
    <section class="hero mb-4">

        <h2>
            Institutional Overview & Faculty Attendance
        </h2>

        <p>
            Review current faculty attendance, daily attendance status,
            timetable workload and teacher request activity. Attendance
            figures below are calculated only from records actually marked
            in the faculty attendance system.
        </p>

    </section>

    <!-- PRINCIPAL AI ASSISTANT -->
    <section class="card-shell mb-4 p-3">
        <div class="d-flex align-items-center justify-content-between gap-3 flex-wrap">
            <div class="d-flex align-items-center gap-3">
                <div
                    style="
                        width:42px;
                        height:42px;
                        border-radius:12px;
                        display:flex;
                        align-items:center;
                        justify-content:center;
                        color:#6d28d9;
                        background:#f5f3ff;
                        font-size:20px;
                    "
                >
                    <i class="bi bi-stars"></i>
                </div>

                <div>
                    <div style="font-size:15px;font-weight:730;">
                        Principal AI Assistant
                    </div>
                    <div class="text-muted small">
                        Ask for attendance reports, faculty status, timetable summaries and institutional information.
                    </div>
                </div>
            </div>

            <a
                href="/university_timetable/admin/ai_assistant/"
                class="btn btn-primary px-3"
            >
                <i class="bi bi-stars me-1"></i>
                Open AI Assistant
            </a>
        </div>
    </section>

    <!-- PERIOD FILTER -->
    <div class="card-shell p-3 mb-4">

        <form method="GET" class="month-form">

            <div>
                <label class="form-label small fw-semibold mb-1">
                    Attendance Report Month
                </label>

                <input
                    type="month"
                    class="form-control"
                    name="month"
                    value="<?= h($month) ?>"
                >
            </div>

            <button
                class="btn btn-primary"
                type="submit"
            >
                <i class="bi bi-bar-chart-line me-1"></i>
                View Report
            </button>

        </form>

    </div>

    <!-- OVERVIEW STATS -->
    <div class="row g-3 mb-4">

        <div class="col-6 col-xl-3">
            <div class="card-shell stat-card h-100">

                <div class="stat-icon icon-blue">
                    <i class="bi bi-person-workspace"></i>
                </div>

                <div class="stat-label">
                    Faculty
                </div>

                <div class="stat-number">
                    <?= $facultyCount ?>
                </div>

                <div class="stat-sub">
                    Faculty members
                </div>

            </div>
        </div>

        <div class="col-6 col-xl-3">
            <div class="card-shell stat-card h-100">

                <div class="stat-icon icon-green">
                    <i class="bi bi-person-check"></i>
                </div>

                <div class="stat-label">
                    <?= h($monthLabel) ?> Attendance
                </div>

                <div class="stat-number">
                    <?= $attendanceRate === null
                        ? '—'
                        : $attendanceRate . '%'
                    ?>
                </div>

                <div class="stat-sub">
                    Present + Late / marked records
                </div>

            </div>
        </div>

        <div class="col-6 col-xl-3">
            <div class="card-shell stat-card h-100">

                <div class="stat-icon icon-red">
                    <i class="bi bi-person-x"></i>
                </div>

                <div class="stat-label">
                    Absent
                </div>

                <div class="stat-number">
                    <?= $summary['Absent'] ?>
                </div>

                <div class="stat-sub">
                    Marked absent records
                </div>

            </div>
        </div>

        <div class="col-6 col-xl-3">
            <div class="card-shell stat-card h-100">

                <div class="stat-icon icon-violet">
                    <i class="bi bi-chat-square-text"></i>
                </div>

                <div class="stat-label">
                    Pending Requests
                </div>

                <div class="stat-number">
                    <?= $pendingRequests ?>
                </div>

                <div class="stat-sub">
                    Teacher requests
                </div>

            </div>
        </div>

    </div>

    <!-- TODAY -->
    <div class="row g-4 mb-4">

        <div class="col-xl-5">

            <section class="card-shell h-100">

                <div class="section-head">
                    <h3>Today's Attendance</h3>
                    <p><?= h(date('d M Y', strtotime($today))) ?></p>
                </div>

                <div class="section-body">

                    <div class="row g-3">

                        <div class="col-6">
                            <div class="p-3 rounded-3 bg-success-subtle">
                                <div class="small text-muted">Present</div>
                                <strong class="fs-4">
                                    <?= $todaySummary['Present'] ?>
                                </strong>
                            </div>
                        </div>

                        <div class="col-6">
                            <div class="p-3 rounded-3 bg-warning-subtle">
                                <div class="small text-muted">Late</div>
                                <strong class="fs-4">
                                    <?= $todaySummary['Late'] ?>
                                </strong>
                            </div>
                        </div>

                        <div class="col-6">
                            <div class="p-3 rounded-3 bg-danger-subtle">
                                <div class="small text-muted">Absent</div>
                                <strong class="fs-4">
                                    <?= $todaySummary['Absent'] ?>
                                </strong>
                            </div>
                        </div>

                        <div class="col-6">
                            <div class="p-3 rounded-3 bg-primary-subtle">
                                <div class="small text-muted">Leave</div>
                                <strong class="fs-4">
                                    <?= $todaySummary['Leave'] ?>
                                </strong>
                            </div>
                        </div>

                    </div>

                    <div class="definition mt-3">
                        Today's figures are based on faculty attendance records
                        marked for the current date. Unmarked faculty are not
                        counted as present or absent.
                    </div>

                </div>

            </section>

        </div>

        <div class="col-xl-7">

            <section class="card-shell h-100">

                <div class="section-head">

                    <h3>Attendance Trend — Last 7 Days</h3>

                    <p>
                        Present, Late, Absent and Leave records
                    </p>

                </div>

                <div class="section-body">

                    <?php foreach ($trendRows as $row): ?>

                        <?php
                        $totalDay =
                            $row['Present'] +
                            $row['Late'] +
                            $row['Absent'] +
                            $row['Leave'];

                        if ($totalDay <= 0) {
                            $totalDay = 1;
                        }

                        $presentWidth =
                            ($row['Present'] / $totalDay) * 100;

                        $lateWidth =
                            ($row['Late'] / $totalDay) * 100;

                        $absentWidth =
                            ($row['Absent'] / $totalDay) * 100;

                        $leaveWidth =
                            ($row['Leave'] / $totalDay) * 100;
                        ?>

                        <div class="trend-row d-flex align-items-center gap-3">

                            <div class="trend-day">
                                <?= h($row['label']) ?>
                            </div>

                            <div class="flex-grow-1">

                                <div class="trend-bar">

                                    <div
                                        class="trend-fill trend-present"
                                        style="width:<?= $presentWidth ?>%"
                                    ></div>

                                    <div
                                        class="trend-fill trend-late"
                                        style="width:<?= $lateWidth ?>%"
                                    ></div>

                                    <div
                                        class="trend-fill trend-absent"
                                        style="width:<?= $absentWidth ?>%"
                                    ></div>

                                    <div
                                        class="trend-fill trend-leave"
                                        style="width:<?= $leaveWidth ?>%"
                                    ></div>

                                </div>

                            </div>

                            <div
                                class="text-muted"
                                style="font-size:10px;min-width:90px;text-align:right;"
                            >
                                <?= $row['Present'] ?> P
                                • <?= $row['Late'] ?> L
                                • <?= $row['Absent'] ?> A
                                • <?= $row['Leave'] ?> LV
                            </div>

                        </div>

                    <?php endforeach; ?>

                    <div class="legend">
                        <span><i class="dot dot-present"></i>Present</span>
                        <span><i class="dot dot-late"></i>Late</span>
                        <span><i class="dot dot-absent"></i>Absent</span>
                        <span><i class="dot dot-leave"></i>Leave</span>
                    </div>

                </div>

            </section>

        </div>

    </div>

    <!-- FACULTY REPORT -->
    <section class="card-shell mb-4">

        <div class="section-head d-flex justify-content-between align-items-center gap-3 flex-wrap">

            <div>
                <h3>Faculty Attendance & Workload Report</h3>
                <p>
                    <?= h($monthLabel) ?> • Individual faculty records
                </p>
            </div>

            <a
                href="/university_timetable/admin_faculty_attendance.php"
                class="btn btn-sm btn-outline-primary"
            >
                <i class="bi bi-pencil-square me-1"></i>
                Mark Attendance
            </a>

        </div>

        <div class="table-responsive">

            <table class="table table-hover mb-0">

                <thead>

                    <tr>
                        <th>Faculty</th>
                        <th>Attendance Rate</th>
                        <th>Present</th>
                        <th>Late</th>
                        <th>Absent</th>
                        <th>Leave</th>
                        <th>Marked</th>
                        <th>Weekly Timetable Entries</th>
                    </tr>

                </thead>

                <tbody>

                <?php if (!$facultyReport): ?>

                    <tr>
                        <td
                            colspan="8"
                            class="text-center text-muted py-5"
                        >
                            No faculty records found.
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($facultyReport as $faculty): ?>

                        <?php
                        $rate = $faculty['rate'];

                        $rateClass =
                            $rate === null
                            ? 'rate-none'
                            : (
                                $rate >= 80
                                ? 'rate-good'
                                : (
                                    $rate >= 60
                                    ? 'rate-mid'
                                    : 'text-danger'
                                )
                            );

                        $progressValue =
                            $rate === null
                            ? 0
                            : max(0, min(100, $rate));
                        ?>

                        <tr>

                            <td>
                                <strong>
                                    <?= h($faculty['faculty_name']) ?>
                                </strong>
                            </td>

                            <td style="min-width:150px;">

                                <div
                                    class="rate <?= $rateClass ?> mb-1"
                                >
                                    <?= $rate === null
                                        ? 'Not marked'
                                        : $rate . '%'
                                    ?>
                                </div>

                                <div class="progress">
                                    <div
                                        class="progress-bar <?= $rate === null ? 'bg-secondary' : '' ?>"
                                        style="width:<?= $progressValue ?>%"
                                    ></div>
                                </div>

                            </td>

                            <td class="text-success fw-semibold">
                                <?= $faculty['present_days'] ?>
                            </td>

                            <td class="text-warning fw-semibold">
                                <?= $faculty['late_days'] ?>
                            </td>

                            <td class="text-danger fw-semibold">
                                <?= $faculty['absent_days'] ?>
                            </td>

                            <td class="text-primary fw-semibold">
                                <?= $faculty['leave_days'] ?>
                            </td>

                            <td>
                                <?= $faculty['marked_days'] ?>
                            </td>

                            <td>
                                <?= $faculty['weekly_entries'] ?>
                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

        <div class="p-3 border-top">

            <div class="definition">
                <strong>Attendance rate definition:</strong>
                (Present + Late) ÷ Total Marked Attendance × 100.
                “Weekly Timetable Entries” is a workload indicator from the
                current timetable; it is not an assessment score.
            </div>

        </div>

    </section>

    <!-- ACADEMIC OVERVIEW -->
    <div class="row g-3">

        <div class="col-md-4">
            <div class="card-shell stat-card">

                <div class="stat-label">Departments</div>
                <div class="stat-number">
                    <?= $departmentCount ?>
                </div>
                <div class="stat-sub">
                    Departments in the system
                </div>

            </div>
        </div>

        <div class="col-md-4">
            <div class="card-shell stat-card">

                <div class="stat-label">Subjects</div>
                <div class="stat-number">
                    <?= $subjectCount ?>
                </div>
                <div class="stat-sub">
                    Academic subjects
                </div>

            </div>
        </div>

        <div class="col-md-4">
            <div class="card-shell stat-card">

                <div class="stat-label">Marked Attendance Records</div>
                <div class="stat-number">
                    <?= $totalMarked ?>
                </div>
                <div class="stat-sub">
                    <?= h($monthLabel) ?>
                </div>

            </div>
        </div>

    </div>

</div>

</body>
</html>
