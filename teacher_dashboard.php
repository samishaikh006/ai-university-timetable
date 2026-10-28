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

/*
 * ------------------------------------------------------------
 * LOGGED-IN TEACHER
 * ------------------------------------------------------------
 */
$facultyId = currentFacultyId();
$teacherName = currentUserName();

if (!$facultyId) {
    http_response_code(403);
    exit('Your teacher account is not linked to a faculty record. Please contact the administrator.');
}

/*
 * ------------------------------------------------------------
 * LECTURE STATUS ACTION
 * ------------------------------------------------------------
 * Teacher can mark only their own scheduled timetable entries.
 * "not_conducted" may include an optional reason.
 */
$statusMessage = '';
$statusMessageType = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $action = trim((string)($_POST['action'] ?? ''));

    if ($action === 'mark_lecture_status') {

        $timetableId = (int)($_POST['timetable_id'] ?? 0);
        $lectureDate = trim((string)($_POST['lecture_date'] ?? date('Y-m-d')));
        $newStatus = trim((string)($_POST['status'] ?? ''));
        $reason = trim((string)($_POST['reason'] ?? ''));

        $dateObject = DateTime::createFromFormat(
            'Y-m-d',
            $lectureDate
        );

        $allowedStatuses = [
            'conducted',
            'not_conducted'
        ];

        if (
            $timetableId <= 0
            ||
            !$dateObject
            ||
            $dateObject->format('Y-m-d') !== $lectureDate
            ||
            !in_array($newStatus, $allowedStatuses, true)
        ) {
            $statusMessage = 'Invalid lecture status request.';
            $statusMessageType = 'danger';

        } else {

            $weekday = $dateObject->format('l');

            /*
             * Verify the timetable entry belongs to this teacher and
             * the requested calendar date matches the timetable day.
             */
            $verifyStmt = mysqli_prepare(
                $conn,
                "SELECT
                    timetable_id,
                    day
                 FROM timetable
                 WHERE timetable_id = ?
                   AND faculty_id = ?
                 LIMIT 1"
            );

            $validEntry = false;
            $entryDay = '';

            if ($verifyStmt) {

                mysqli_stmt_bind_param(
                    $verifyStmt,
                    'ii',
                    $timetableId,
                    $facultyId
                );

                mysqli_stmt_execute($verifyStmt);

                mysqli_stmt_bind_result(
                    $verifyStmt,
                    $verifiedTimetableId,
                    $entryDay
                );

                $validEntry = mysqli_stmt_fetch($verifyStmt);

                mysqli_stmt_close($verifyStmt);
            }

            if (
                !$validEntry
                ||
                strcasecmp(
                    (string)$entryDay,
                    $weekday
                ) !== 0
            ) {
                $statusMessage =
                    'This lecture does not belong to your timetable on the selected date.';
                $statusMessageType = 'danger';

            } elseif (
                $newStatus === 'not_conducted'
                &&
                mb_strlen($reason) > 500
            ) {
                $statusMessage =
                    'The reason must be 500 characters or fewer.';
                $statusMessageType = 'danger';

            } else {

                $userId =
                    (int)($_SESSION['user_id'] ?? 0);

                $upsertStmt = mysqli_prepare(
                    $conn,
                    "INSERT INTO lecture_status
                    (
                        timetable_id,
                        lecture_date,
                        status,
                        reason,
                        marked_by_user_id,
                        marked_at
                    )
                    VALUES
                    (
                        ?,
                        ?,
                        ?,
                        NULLIF(?, ''),
                        ?,
                        NOW()
                    )
                    ON DUPLICATE KEY UPDATE
                        status = VALUES(status),
                        reason = VALUES(reason),
                        marked_by_user_id = VALUES(marked_by_user_id),
                        marked_at = NOW()"
                );

                if (!$upsertStmt) {

                    $statusMessage =
                        'Could not prepare the lecture status update.';
                    $statusMessageType = 'danger';

                } else {

                    mysqli_stmt_bind_param(
                        $upsertStmt,
                        'isssi',
                        $timetableId,
                        $lectureDate,
                        $newStatus,
                        $reason,
                        $userId
                    );

                    if (mysqli_stmt_execute($upsertStmt)) {

                        $statusMessage =
                            $newStatus === 'conducted'
                            ? 'Lecture marked as conducted.'
                            : 'Lecture marked as not conducted.';

                    } else {

                        $statusMessage =
                            'Could not save the lecture status.';
                        $statusMessageType = 'danger';
                    }

                    mysqli_stmt_close($upsertStmt);
                }
            }
        }
    }
}

/*
 * Calendar values used by today's timetable/status lookup.
 */
$todayDate = date('Y-m-d');
$todayName = date('l');

/*
 * Get the actual faculty record.
 */
$faculty = null;

$stmt = mysqli_prepare(
    $conn,
    "SELECT faculty_id, name
     FROM faculty
     WHERE faculty_id = ?
     LIMIT 1"
);

if ($stmt) {
    mysqli_stmt_bind_param(
        $stmt,
        'i',
        $facultyId
    );
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $faculty = $result ? mysqli_fetch_assoc($result) : null;
    mysqli_stmt_close($stmt);
}

if ($faculty) {
    $teacherName = (string)$faculty['name'];
}

/*
 * ------------------------------------------------------------
 * TIMETABLE DATA
 * ------------------------------------------------------------
 */
$weeklyTimetable = [];

$stmt = mysqli_prepare(
    $conn,
    "SELECT
        t.timetable_id,
        t.day,
        t.lecture_slot,
        t.type,
        t.subject_id,
        ls.status AS lecture_status,
        ls.reason AS lecture_status_reason,
        ls.marked_at AS lecture_status_marked_at,
        s.subject_code,
        s.subject_name,
        d.division_name,
        dep.department_name,
        sem.semester_number,
        c.room_no,
        c.room_name,
        l.lab_no,
        l.lab_name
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
     LEFT JOIN lecture_status ls
        ON ls.timetable_id = t.timetable_id
       AND ls.lecture_date = ?
     WHERE t.faculty_id = ?
     ORDER BY
        FIELD(
            t.day,
            'Monday',
            'Tuesday',
            'Wednesday',
            'Thursday',
            'Friday',
            'Saturday',
            'Sunday'
        ),
        t.lecture_slot"
);

if ($stmt) {
    mysqli_stmt_bind_param(
        $stmt,
        'si',
        $todayDate,
        $facultyId
    );
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);

    if ($result) {
        while ($row = mysqli_fetch_assoc($result)) {
            $weeklyTimetable[] = $row;
        }
    }

    mysqli_stmt_close($stmt);
}

/*
 * ------------------------------------------------------------
 * SUBJECTS TAUGHT
 * ------------------------------------------------------------
 */
$subjects = [];

$stmt = mysqli_prepare(
    $conn,
    "SELECT DISTINCT
        s.subject_id,
        s.subject_code,
        s.subject_name
     FROM faculty_subjects fs
     INNER JOIN subjects s
        ON s.subject_id = fs.subject_id
     WHERE fs.faculty_id = ?
     ORDER BY s.subject_name"
);

if ($stmt) {
    mysqli_stmt_bind_param($stmt, 'i', $facultyId);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);

    if ($result) {
        while ($row = mysqli_fetch_assoc($result)) {
            $subjects[] = $row;
        }
    }

    mysqli_stmt_close($stmt);
}

/*
 * ------------------------------------------------------------
 * REQUEST COUNTS
 * ------------------------------------------------------------
 */
$pendingRequests = 0;
$approvedRequests = 0;
$completedRequests = 0;

$stmt = mysqli_prepare(
    $conn,
    "SELECT
        status,
        COUNT(*) AS total
     FROM faculty_requests
     WHERE faculty_id = ?
     GROUP BY status"
);

if ($stmt) {
    mysqli_stmt_bind_param($stmt, 'i', $facultyId);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);

    if ($result) {
        while ($row = mysqli_fetch_assoc($result)) {
            $status = strtolower((string)$row['status']);
            $total = (int)$row['total'];

            if ($status === 'pending') {
                $pendingRequests = $total;
            } elseif ($status === 'approved') {
                $approvedRequests = $total;
            } elseif ($status === 'completed') {
                $completedRequests = $total;
            }
        }
    }

    mysqli_stmt_close($stmt);
}

/*
 * ------------------------------------------------------------
 * TODAY'S CLASSES
 * ------------------------------------------------------------
 */
$todayClasses = array_values(
    array_filter(
        $weeklyTimetable,
        static fn(array $row): bool =>
            strcasecmp((string)($row['day'] ?? ''), $todayName) === 0
    )
);

$classCount = count($weeklyTimetable);
$practicalCount = 0;
$theoryCount = 0;

foreach ($weeklyTimetable as $row) {
    if (strcasecmp((string)($row['type'] ?? ''), 'Practical') === 0) {
        $practicalCount++;
    } else {
        $theoryCount++;
    }
}

/*
 * ------------------------------------------------------------
 * DAY GROUPS FOR WEEK TABLE
 * ------------------------------------------------------------
 */
$days = [
    'Monday',
    'Tuesday',
    'Wednesday',
    'Thursday',
    'Friday',
    'Saturday'
];

$byDay = [];

foreach ($days as $day) {
    $byDay[$day] = [];
}

foreach ($weeklyTimetable as $row) {
    $day = (string)($row['day'] ?? '');

    if (isset($byDay[$day])) {
        $byDay[$day][] = $row;
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Teacher Dashboard | AI University Timetable</title>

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
    --navy:#0f172a;
    --navy2:#172033;
    --blue:#2563eb;
    --blue2:#3b82f6;
    --violet:#6d3df5;
    --page:#f5f7fb;
    --text:#172033;
    --muted:#64748b;
    --border:#e8ecf2;
}
*{
    box-sizing:border-box;
}
body{
    margin:0;
    background:var(--page);
    color:var(--text);
    font-family:Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif;
}
.sidebar-space{
    min-height:100vh;
}
.page{
    max-width:1450px;
    margin:0 auto;
    padding:28px 22px 42px;
}
.topbar{
    display:flex;
    justify-content:space-between;
    align-items:center;
    gap:18px;
    flex-wrap:wrap;
    margin-bottom:22px;
}
.brand-title h1{
    margin:0;
    font-size:28px;
    font-weight:760;
    letter-spacing:-.5px;
}
.brand-title p{
    margin:6px 0 0;
    color:var(--muted);
    font-size:14px;
}
.user-box{
    display:flex;
    align-items:center;
    gap:12px;
}
.avatar{
    width:44px;
    height:44px;
    border-radius:14px;
    display:flex;
    align-items:center;
    justify-content:center;
    color:#fff;
    background:linear-gradient(135deg,var(--blue),var(--violet));
    box-shadow:0 8px 20px rgba(37,99,235,.18);
}
.user-name{
    font-size:14px;
    font-weight:700;
}
.user-role{
    font-size:12px;
    color:var(--muted);
}
.logout{
    text-decoration:none;
    color:#475569;
    border:1px solid var(--border);
    background:#fff;
    padding:9px 12px;
    border-radius:10px;
    font-size:13px;
    font-weight:650;
}
.logout:hover{
    color:#b91c1c;
    border-color:#fecaca;
    background:#fffafa;
}
.hero{
    color:#fff;
    border-radius:20px;
    padding:28px;
    background:
        radial-gradient(circle at 90% 20%,rgba(255,255,255,.13),transparent 26%),
        linear-gradient(135deg,#1769ff,#6d3df5);
    box-shadow:0 16px 38px rgba(37,99,235,.17);
    margin-bottom:22px;
}
.hero h2{
    margin:0;
    font-size:25px;
    font-weight:750;
}
.hero p{
    margin:8px 0 0;
    max-width:730px;
    color:rgba(255,255,255,.88);
    font-size:14px;
    line-height:1.55;
}
.hero-actions{
    display:flex;
    flex-wrap:wrap;
    gap:10px;
    margin-top:20px;
}
.hero-btn{
    display:inline-flex;
    align-items:center;
    gap:8px;
    padding:10px 14px;
    border-radius:10px;
    text-decoration:none;
    font-size:13px;
    font-weight:700;
    background:rgba(255,255,255,.12);
    color:#fff;
    border:1px solid rgba(255,255,255,.18);
}
.hero-btn:hover{
    background:rgba(255,255,255,.19);
    color:#fff;
}
.stat-card{
    border:0;
    border-radius:16px;
    background:#fff;
    box-shadow:0 8px 26px rgba(15,23,42,.055);
}
.stat-icon{
    width:45px;
    height:45px;
    border-radius:13px;
    display:flex;
    align-items:center;
    justify-content:center;
    font-size:20px;
}
.icon-blue{background:#eff6ff;color:#2563eb}
.icon-violet{background:#f5f3ff;color:#6d28d9}
.icon-green{background:#ecfdf5;color:#059669}
.icon-orange{background:#fff7ed;color:#ea580c}
.stat-label{
    color:var(--muted);
    font-size:12px;
    font-weight:650;
}
.stat-number{
    display:block;
    margin-top:2px;
    font-size:25px;
    font-weight:760;
}
.stat-description{
    display:block;
    color:#94a3b8;
    font-size:11px;
    margin-top:1px;
}
.section-card{
    border:0;
    border-radius:16px;
    background:#fff;
    box-shadow:0 8px 26px rgba(15,23,42,.055);
    overflow:hidden;
}
.section-head{
    padding:19px 20px;
    border-bottom:1px solid #eef2f7;
    display:flex;
    justify-content:space-between;
    align-items:center;
    gap:12px;
}
.section-head h3{
    margin:0;
    font-size:17px;
    font-weight:730;
}
.section-head p{
    margin:4px 0 0;
    color:var(--muted);
    font-size:12px;
}
.section-body{
    padding:20px;
}
.class-item{
    border:1px solid #edf0f5;
    border-radius:13px;
    padding:14px;
    background:#fff;
    transition:.18s ease;
}
.class-item:hover{
    border-color:#dbe5f5;
    box-shadow:0 8px 18px rgba(15,23,42,.045);
}
.class-slot{
    font-size:12px;
    font-weight:750;
    color:#1d4ed8;
}
.class-subject{
    margin-top:5px;
    font-size:14px;
    font-weight:700;
}
.class-meta{
    margin-top:5px;
    color:var(--muted);
    font-size:12px;
}
.type-badge{
    display:inline-block;
    margin-top:9px;
    padding:5px 8px;
    border-radius:999px;
    font-size:10px;
    font-weight:750;
}
.type-theory{
    background:#eff6ff;
    color:#1d4ed8;
}
.type-practical{
    background:#f5f3ff;
    color:#6d28d9;
}
.lecture-status-badge{
    display:inline-flex;
    align-items:center;
    gap:5px;
    margin-top:10px;
    padding:5px 8px;
    border-radius:999px;
    font-size:10px;
    font-weight:750;
}
.status-pending{
    background:#f8fafc;
    color:#64748b;
    border:1px solid #e2e8f0;
}
.status-conducted{
    background:#ecfdf5;
    color:#047857;
    border:1px solid #bbf7d0;
}
.status-not-conducted{
    background:#fef2f2;
    color:#b91c1c;
    border:1px solid #fecaca;
}
.lecture-actions{
    display:flex;
    gap:7px;
    flex-wrap:wrap;
    margin-top:10px;
}
.lecture-status-btn{
    border:1px solid #dbe3ef;
    background:#fff;
    color:#334155;
    border-radius:9px;
    padding:6px 9px;
    font-size:10px;
    font-weight:700;
    cursor:pointer;
}
.lecture-status-btn:hover{
    background:#f8fbff;
    border-color:#cbdaf0;
}
.lecture-status-btn.conducted-btn{
    color:#047857;
    border-color:#bbf7d0;
    background:#f0fdf4;
}
.lecture-status-btn.not-conducted-btn{
    color:#b91c1c;
    border-color:#fecaca;
    background:#fffafa;
}
.status-alert{
    border-radius:12px;
    border:1px solid #dbe5f5;
    padding:11px 13px;
    font-size:12px;
    margin-bottom:18px;
}
.subject-card{
    border:1px solid #edf0f5;
    border-radius:13px;
    padding:13px 14px;
    background:#fff;
}
.subject-code{
    color:#64748b;
    font-size:11px;
    font-weight:650;
}
.subject-name{
    margin-top:3px;
    font-size:13px;
    font-weight:700;
}
.table-wrap{
    overflow:auto;
}
.week-table{
    width:100%;
    min-width:1050px;
    border-collapse:collapse;
}
.week-table th,
.week-table td{
    border:1px solid #e8edf3;
    padding:10px 9px;
    vertical-align:top;
}
.week-table th{
    background:#f8fafc;
    color:#334155;
    font-size:12px;
    font-weight:750;
}
.week-table td{
    background:#fff;
    min-width:145px;
}
.day-cell{
    width:105px;
    background:#f8fafc!important;
    font-size:12px;
    font-weight:750;
    color:#334155;
}
.mini-class{
    padding:9px;
    border-radius:9px;
    background:#f8fbff;
    border:1px solid #e5edf8;
    margin-bottom:8px;
}
.mini-class:last-child{
    margin-bottom:0;
}
.mini-slot{
    color:#1d4ed8;
    font-size:10px;
    font-weight:750;
}
.mini-name{
    margin-top:3px;
    font-size:11px;
    font-weight:700;
}
.mini-meta{
    margin-top:4px;
    color:#64748b;
    font-size:11px;
    line-height:1.4;
    overflow-wrap:anywhere;
}
.mini-class-type{
    display:inline-flex;
    align-items:center;
    gap:5px;
    margin-top:7px;
    padding:4px 7px;
    border-radius:7px;
    font-size:10px;
    line-height:1.2;
    font-weight:800;
    letter-spacing:.15px;
}
.mini-class-type.theory{
    color:#1d4ed8;
    background:#eff6ff;
    border:1px solid #bfdbfe;
}
.mini-class-type.practical{
    color:#6d28d9;
    background:#f5f3ff;
    border:1px solid #ddd6fe;
}
.mini-cohort{
    margin-top:6px;
    padding-top:6px;
    border-top:1px dashed #dbe4f0;
    color:#334155;
    font-size:10px;
    font-weight:700;
    line-height:1.45;
}
.week-table th:first-child,
.week-table td:first-child{
    position:sticky;
    left:0;
    z-index:1;
}
.week-table th:first-child{z-index:2;}
.request-card{
    border:1px solid #edf0f5;
    border-radius:13px;
    padding:15px;
    background:#fff;
}
.request-number{
    font-size:23px;
    font-weight:760;
}
.request-label{
    color:var(--muted);
    font-size:11px;
}
.quick-link{
    display:flex;
    align-items:center;
    gap:12px;
    padding:13px 14px;
    text-decoration:none;
    color:inherit;
    border:1px solid #edf0f5;
    border-radius:12px;
    background:#fff;
}
.quick-link:hover{
    color:inherit;
    border-color:#dbe5f5;
    background:#f8fbff;
}
.quick-icon{
    width:39px;
    height:39px;
    display:flex;
    align-items:center;
    justify-content:center;
    border-radius:11px;
    background:#eff6ff;
    color:#2563eb;
}
.quick-text strong{
    display:block;
    font-size:13px;
}
.quick-text span{
    color:var(--muted);
    font-size:11px;
}
.empty{
    padding:26px 10px;
    text-align:center;
    color:var(--muted);
}
@media(max-width:767px){
    .page{
        padding:22px 14px 36px;
    }
    .brand-title h1{
        font-size:23px;
    }
    .hero{
        padding:22px;
    }
}

.notification-enable-btn{
    border:1px solid rgba(255,255,255,.35);
    background:rgba(255,255,255,.10);
    color:#fff;
    border-radius:9px;
    padding:7px 10px;
    font-size:11px;
    font-weight:700;
    cursor:pointer;
}
.notification-enable-btn:hover{
    background:rgba(255,255,255,.16);
}
.notification-panel{
    display:none;
    margin:16px 0 20px;
    padding:12px 14px;
    border:1px solid #dbe5f5;
    background:#f8fbff;
    border-radius:12px;
}
.notification-panel.show{
    display:block;
}
.notification-head{
    display:flex;
    justify-content:space-between;
    align-items:center;
    gap:10px;
}
.notification-title{
    font-size:12px;
    font-weight:750;
}
.notification-count{
    min-width:21px;
    height:21px;
    border-radius:999px;
    display:inline-flex;
    align-items:center;
    justify-content:center;
    padding:0 6px;
    background:#2563eb;
    color:#fff;
    font-size:9px;
    font-weight:750;
}
.notification-item{
    border-top:1px solid #e7edf6;
    margin-top:9px;
    padding-top:9px;
}
.notification-item-title{
    font-size:10px;
    font-weight:750;
}
.notification-item-message{
    margin-top:2px;
    color:#64748b;
    font-size:10px;
    line-height:1.45;
}


/* Day-wise sequential timetable */
.weekly-sequence .section-body{padding:22px}.week-sequence-list{display:flex;flex-direction:column;gap:22px}.week-day-block{min-width:0}.week-day-heading{display:flex;align-items:center;gap:14px;margin:0 0 10px}.week-day-heading>div{display:flex;align-items:center;gap:10px;flex-wrap:wrap}.week-day-name{font-size:15px;font-weight:800;color:#172033}.week-day-count{font-size:11px;font-weight:700;color:#64748b;background:#f1f5f9;padding:4px 8px;border-radius:999px}.week-day-line{height:1px;background:#e7edf5;flex:1}.week-class-list{display:flex;flex-direction:column;gap:9px}.week-class-row{display:grid;grid-template-columns:62px minmax(0,1fr) auto;gap:15px;align-items:center;border:1px solid #e6ebf3;border-left:4px solid #2563eb;border-radius:13px;padding:13px 15px;background:#fff;box-shadow:0 3px 10px rgba(15,23,42,.025)}.week-practical-row{border-left-color:#7c3aed;background:linear-gradient(90deg,#faf7ff 0,#fff 28%)}.week-theory-row{border-left-color:#2563eb}.week-slot-number{display:flex;flex-direction:column;align-items:center;justify-content:center;min-height:48px;border-radius:10px;background:#eff6ff;color:#1d4ed8}.week-practical-row .week-slot-number{background:#f3e8ff;color:#6d28d9}.week-slot-number span{font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.04em}.week-slot-number strong{font-size:21px;line-height:1.15}.week-class-main{min-width:0}.week-class-title-row{display:flex;align-items:flex-start;justify-content:space-between;gap:10px;flex-wrap:wrap}.week-class-title-row h4{margin:0;color:#172033;font-size:14px;font-weight:800;line-height:1.45;overflow-wrap:anywhere}.week-type-pill{display:inline-flex;align-items:center;border-radius:7px;padding:5px 8px;font-size:10px;line-height:1.2;font-weight:800;letter-spacing:.025em;white-space:nowrap}.week-type-theory{color:#1d4ed8;background:#eff6ff;border:1px solid #bfdbfe}.week-type-practical{color:#6d28d9;background:#f5f3ff;border:1px solid #ddd6fe}.week-class-details{display:flex;flex-wrap:wrap;gap:7px 15px;margin-top:9px;color:#64748b;font-size:11px}.week-class-details span{overflow-wrap:anywhere}.week-class-status{align-self:center;justify-self:end;border-radius:999px;padding:6px 9px;font-size:10px;font-weight:800;white-space:nowrap}.week-status-done{color:#047857;background:#ecfdf5;border:1px solid #a7f3d0}.week-status-missed{color:#b91c1c;background:#fef2f2;border:1px solid #fecaca}.week-status-pending{color:#64748b;background:#f8fafc;border:1px solid #e2e8f0}.week-day-empty{border:1px dashed #dbe3ef;border-radius:10px;padding:13px 15px;color:#94a3b8;font-size:12px;background:#fbfcfe}.week-status-note{margin:18px 0 0;color:#64748b;font-size:11px;line-height:1.5}
@media(max-width:700px){.weekly-sequence .section-body{padding:14px}.week-class-row{grid-template-columns:48px minmax(0,1fr);gap:10px;padding:11px}.week-slot-number{grid-row:1/span 2}.week-class-status{grid-column:2;justify-self:start}.week-class-title-row{flex-direction:column;align-items:flex-start}.week-class-details{flex-direction:column;gap:5px}}



/* Embedded teacher workspace panels */
.teacher-workspace { margin: 22px 0 28px; display: none; }
.teacher-workspace.is-open { display: block; }
.teacher-workspace-nav { display:flex; flex-wrap:wrap; align-items:center; gap:10px; padding:14px 18px; background:#fff; border:1px solid #dbe5f3; border-bottom:0; border-radius:18px 18px 0 0; }
.teacher-workspace-nav button { border:1px solid #d7e2f2; background:#f7faff; color:#183153; border-radius:10px; padding:9px 14px; font-weight:650; cursor:pointer; }
.teacher-workspace-nav button:hover, .teacher-workspace-nav button.active { background:#245df5; border-color:#245df5; color:#fff; }
.teacher-workspace-close { margin-left:auto; }
.teacher-workspace-frame-wrap { overflow:hidden; border:1px solid #dbe5f3; border-radius:0 0 18px 18px; background:#fff; box-shadow:0 12px 30px rgba(25,55,100,.08); }
.teacher-workspace-frame { display:block; width:100%; height:900px; border:0; background:#f5f7fb; }
.hero-actions [data-open-panel] { cursor:pointer; }
@media(max-width:700px) { .teacher-workspace-frame { height:780px; } .teacher-workspace-nav button { flex:1 1 auto; } }

</style>
</head>

<body>

<div class="page">

    <!-- TOP BAR -->
    <div class="topbar">

        <div class="brand-title">
            <h1>Teacher Dashboard</h1>
            <p>AI Timetable Generator</p>
        </div>

        <div class="user-box">

            <div class="avatar">
                <i class="bi bi-person-fill"></i>
            </div>

            <div>
                <div class="user-name"><?= h($teacherName) ?></div>
                <div class="user-role">Teacher</div>
            </div>

            <a href="/university_timetable/logout.php" class="logout">
                <i class="bi bi-box-arrow-right me-1"></i>
                Logout
            </a>

        </div>

    </div>

    <!-- HERO -->
    <section class="hero">

        <h2>Welcome, <?= h($teacherName) ?></h2>

        <p>
            View your teaching schedule, assigned subjects and timetable requests
            from one place. Your timetable below is loaded directly from the
            current system records.
        </p>

        <div class="hero-actions">

            
            <button
                type="button"
                class="notification-enable-btn"
                id="enableTeacherNotifications"
            >
                <i class="bi bi-bell me-1"></i>
                Enable Notifications
            </button>
<button type="button" class="hero-btn" data-open-panel="history" data-panel-url="/university_timetable/teacher_lecture_history.php">
                <i class="bi bi-check2-square"></i> Lecture History
            </button>

            <button type="button" class="hero-btn" data-open-panel="requests" data-panel-url="/university_timetable/teacher_requests.php">
                <i class="bi bi-send"></i> Requests to Admin
            </button>

            <button type="button" class="hero-btn" data-open-panel="assistant" data-panel-url="/university_timetable/admin/ai_assistant/">
                <i class="bi bi-stars"></i> AI Assistant
            </button>

        </div>

    </section>

    <?php if ($statusMessage !== ''): ?>
        <div class="status-alert <?= $statusMessageType === 'success' ? 'alert alert-success' : 'alert alert-danger' ?>">
            <?= h($statusMessage) ?>
        </div>
    <?php endif; ?>

    <section class="teacher-workspace" id="teacherWorkspace" aria-label="Teacher workspace">
        <div class="teacher-workspace-nav">
            <button type="button" data-workspace-tab="dashboard"> <i class="bi bi-house me-1"></i> Dashboard </button>
            <button type="button" data-workspace-tab="history" data-panel-url="/university_timetable/teacher_lecture_history.php"><i class="bi bi-check2-square me-1"></i> Lecture History</button>
            <button type="button" data-workspace-tab="requests" data-panel-url="/university_timetable/teacher_requests.php"><i class="bi bi-send me-1"></i> Requests to Admin</button>
            <button type="button" data-workspace-tab="assistant" data-panel-url="/university_timetable/admin/ai_assistant/"><i class="bi bi-stars me-1"></i> AI Assistant</button>
            <button type="button" class="teacher-workspace-close" id="closeTeacherWorkspace"><i class="bi bi-x-lg me-1"></i> Close panel</button>
        </div>
        <div class="teacher-workspace-frame-wrap">
            <iframe class="teacher-workspace-frame" id="teacherWorkspaceFrame" title="Teacher workspace panel" loading="lazy" src="about:blank"></iframe>
        </div>
    </section>


    <div
        class="notification-panel"
        id="teacherNotificationPanel"
    >
        <div class="notification-head">
            <div class="notification-title">
                <i class="bi bi-bell-fill me-1"></i>
                Notifications
            </div>

            <div class="d-flex align-items-center gap-2">
                <span
                    class="notification-count"
                    id="teacherNotificationCount"
                >0</span>

                <button
                    type="button"
                    class="btn btn-sm btn-outline-secondary"
                    id="markAllNotificationsRead"
                    style="font-size:10px;padding:4px 8px;"
                >
                    Mark all read
                </button>
            </div>
        </div>

        <div id="teacherNotificationList">
            <div class="notification-item-message">
                No new notifications.
            </div>
        </div>
    </div>

    <!-- STATS -->
    <div class="row g-3 mb-4">

        <div class="col-6 col-xl-3">
            <div class="stat-card p-3 h-100">

                <div class="d-flex align-items-center gap-3">
                    <div class="stat-icon icon-blue">
                        <i class="bi bi-calendar3"></i>
                    </div>

                    <div>
                        <span class="stat-label">Weekly Classes</span>
                        <strong class="stat-number"><?= $classCount ?></strong>
                        <span class="stat-description">Timetable entries</span>
                    </div>
                </div>

            </div>
        </div>

        <div class="col-6 col-xl-3">
            <div class="stat-card p-3 h-100">

                <div class="d-flex align-items-center gap-3">
                    <div class="stat-icon icon-violet">
                        <i class="bi bi-pc-display"></i>
                    </div>

                    <div>
                        <span class="stat-label">Practicals</span>
                        <strong class="stat-number"><?= $practicalCount ?></strong>
                        <span class="stat-description">Practical sessions</span>
                    </div>
                </div>

            </div>
        </div>

        <div class="col-6 col-xl-3">
            <div class="stat-card p-3 h-100">

                <div class="d-flex align-items-center gap-3">
                    <div class="stat-icon icon-green">
                        <i class="bi bi-book"></i>
                    </div>

                    <div>
                        <span class="stat-label">Subjects</span>
                        <strong class="stat-number"><?= count($subjects) ?></strong>
                        <span class="stat-description">Mapped to you</span>
                    </div>
                </div>

            </div>
        </div>

        <div class="col-6 col-xl-3">
            <div class="stat-card p-3 h-100">

                <div class="d-flex align-items-center gap-3">
                    <div class="stat-icon icon-orange">
                        <i class="bi bi-chat-square-text"></i>
                    </div>

                    <div>
                        <span class="stat-label">Pending Requests</span>
                        <strong class="stat-number"><?= $pendingRequests ?></strong>
                        <span class="stat-description">Waiting for Admin</span>
                    </div>
                </div>

            </div>
        </div>

    </div>

    <!-- TODAY + SUBJECTS + QUICK ACTIONS -->
    <div class="row g-4 mb-4">

        <!-- TODAY -->
        <div class="col-xl-7">

            <section class="section-card h-100">

                <div class="section-head">

                    <div>
                        <h3>Today's Schedule</h3>
                        <p><?= h($todayName) ?> • Your classes</p>
                    </div>

                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <span class="badge text-bg-light">
                            <?= count($todayClasses) ?> class(es)
                        </span>

                        <?php if ($todayClasses): ?>
                            <span class="text-muted small">
                                Mark each lecture after it is conducted.
                            </span>
                        <?php endif; ?>
                    </div>

                </div>

                <div class="section-body">

                    <?php if (!$todayClasses): ?>

                        <div class="empty">
                            <div style="font-size:36px;">📅</div>
                            <strong>No classes scheduled today.</strong>
                            <div class="small mt-1">
                                Check your weekly timetable below.
                            </div>
                        </div>

                    <?php else: ?>

                        <div class="row g-3">

                            <?php foreach ($todayClasses as $row): ?>

                                <?php
                                $isPractical = strcasecmp((string)$row['type'], 'Practical') === 0;
                                $resource = !empty($row['lab_no'])
                                    ? 'Lab ' . $row['lab_no']
                                    : (!empty($row['room_no'])
                                        ? 'Room ' . $row['room_no']
                                        : 'Resource not assigned');
                                ?>

                                <div class="col-md-6">

                                    <div class="class-item">

                                        <div class="class-slot">
                                            SLOT <?= (int)$row['lecture_slot'] ?>
                                        </div>

                                        <div class="class-subject">
                                            <?= h((string)($row['subject_name'] ?? 'Unassigned')) ?>
                                        </div>

                                        <div class="class-meta">
                                            <i class="bi bi-mortarboard me-1"></i>
                                            <?= h((string)($row['department_name'] ?? 'Department not set')) ?>
                                            <?php if (!empty($row['semester_number'])): ?>
                                                • Semester <?= (int)$row['semester_number'] ?>
                                            <?php endif; ?>
                                            <?php if (!empty($row['division_name'])): ?>
                                                • Division <?= h((string)$row['division_name']) ?>
                                            <?php endif; ?>
                                        </div>

                                        <div class="class-meta">
                                            <i class="bi bi-geo-alt me-1"></i>
                                            <?= h($resource) ?>
                                        </div>

                                        <span class="type-badge <?= $isPractical ? 'type-practical' : 'type-theory' ?>">
                                            <?= h((string)$row['type']) ?>
                                        </span>

                                        <?php
                                        $lectureStatus =
                                            trim((string)($row['lecture_status'] ?? ''));

                                        $lectureStatusReason =
                                            trim((string)($row['lecture_status_reason'] ?? ''));

                                        $statusClass =
                                            $lectureStatus === 'conducted'
                                            ? 'status-conducted'
                                            : (
                                                $lectureStatus === 'not_conducted'
                                                ? 'status-not-conducted'
                                                : 'status-pending'
                                            );

                                        $statusIcon =
                                            $lectureStatus === 'conducted'
                                            ? 'bi-check-circle'
                                            : (
                                                $lectureStatus === 'not_conducted'
                                                ? 'bi-x-circle'
                                                : 'bi-clock'
                                            );

                                        $statusLabel =
                                            $lectureStatus === 'conducted'
                                            ? 'Conducted'
                                            : (
                                                $lectureStatus === 'not_conducted'
                                                ? 'Not Conducted'
                                                : 'Pending'
                                            );
                                        ?>

                                        <div class="lecture-status-badge <?= $statusClass ?>">
                                            <i class="bi <?= $statusIcon ?>"></i>
                                            <?= $statusLabel ?>
                                        </div>

                                        <?php if ($lectureStatus === 'not_conducted' && $lectureStatusReason !== ''): ?>
                                            <div
                                                class="small text-danger mt-2"
                                                style="line-height:1.45;"
                                            >
                                                <strong>Reason:</strong>
                                                <?= h($lectureStatusReason) ?>
                                            </div>
                                        <?php endif; ?>

                                        <form
                                            method="POST"
                                            class="lecture-actions"
                                            onsubmit="return prepareLectureStatus(this);"
                                        >

                                            <input
                                                type="hidden"
                                                name="action"
                                                value="mark_lecture_status"
                                            >

                                            <input
                                                type="hidden"
                                                name="timetable_id"
                                                value="<?= (int)$row['timetable_id'] ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="lecture_date"
                                                value="<?= h($todayDate) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="status"
                                                value=""
                                            >

                                            <input
                                                type="hidden"
                                                name="reason"
                                                value=""
                                            >

                                            <button
                                                type="button"
                                                class="lecture-status-btn conducted-btn"
                                                onclick="submitLectureStatus(this.form, 'conducted')"
                                            >
                                                <i class="bi bi-check2"></i>
                                                <?= $lectureStatus === 'conducted' ? 'Conducted' : 'Mark Conducted' ?>
                                            </button>

                                            <button
                                                type="button"
                                                class="lecture-status-btn not-conducted-btn"
                                                onclick="submitLectureStatus(this.form, 'not_conducted')"
                                            >
                                                <i class="bi bi-x-lg"></i>
                                                Not Conducted
                                            </button>

                                        </form>

                                    </div>

                                </div>

                            <?php endforeach; ?>

                        </div>

                    <?php endif; ?>

                </div>

            </section>

        </div>

        <!-- SUBJECTS -->
        <div class="col-xl-5">

            <section class="section-card h-100">

                <div class="section-head">

                    <div>
                        <h3>My Subjects</h3>
                        <p>Faculty subject mapping</p>
                    </div>

                    <span class="badge text-bg-light">
                        <?= count($subjects) ?>
                    </span>

                </div>

                <div class="section-body">

                    <?php if (!$subjects): ?>

                        <div class="empty">
                            No subjects are currently mapped to your faculty account.
                        </div>

                    <?php else: ?>

                        <div class="d-grid gap-2">

                            <?php foreach ($subjects as $subject): ?>

                                <div class="subject-card">

                                    <?php if (!empty($subject['subject_code'])): ?>
                                        <div class="subject-code">
                                            <?= h((string)$subject['subject_code']) ?>
                                        </div>
                                    <?php endif; ?>

                                    <div class="subject-name">
                                        <?= h((string)$subject['subject_name']) ?>
                                    </div>

                                </div>

                            <?php endforeach; ?>

                        </div>

                    <?php endif; ?>

                </div>

            </section>

        </div>

    </div>

    <!-- WEEKLY TIMETABLE: DAY-WISE SEQUENTIAL VIEW -->
    <section class="section-card mb-4 weekly-sequence">
        <div class="section-head">
            <div><h3>My Weekly Timetable</h3><p>Day-wise and slot-wise schedule • Theory and practicals clearly labelled</p></div>
            <span class="badge text-bg-light">Monday – Saturday</span>
        </div>
        <div class="section-body">
        <?php if (!$weeklyTimetable): ?>
            <div class="empty"><div style="font-size:40px;">📭</div><strong>No timetable entries were found for your faculty account.</strong></div>
        <?php else: ?>
            <div class="week-sequence-list">
            <?php foreach ($days as $day): ?>
                <?php $dayRows = $byDay[$day] ?? []; usort($dayRows, static fn(array $a, array $b): int => (int)($a['lecture_slot'] ?? 0) <=> (int)($b['lecture_slot'] ?? 0)); ?>
                <section class="week-day-block">
                    <header class="week-day-heading"><div><span class="week-day-name"><?= h($day) ?></span><span class="week-day-count"><?= count($dayRows) ?> class<?= count($dayRows) === 1 ? '' : 'es' ?></span></div><span class="week-day-line"></span></header>
                    <?php if (!$dayRows): ?>
                        <div class="week-day-empty"><i class="bi bi-calendar-check me-2"></i>No classes scheduled</div>
                    <?php else: ?>
                        <div class="week-class-list">
                        <?php foreach ($dayRows as $row): ?>
                            <?php
                                $isPractical = strcasecmp((string)($row['type'] ?? ''), 'Practical') === 0;
                                $resource = !empty($row['lab_no']) ? 'Lab ' . $row['lab_no'] : (!empty($row['room_no']) ? 'Room ' . $row['room_no'] : 'Room/Lab not assigned');
                                $lectureStatus = trim((string)($row['lecture_status'] ?? ''));
                                $weeklyStatusClass = $lectureStatus === 'conducted' ? 'week-status-done' : ($lectureStatus === 'not_conducted' ? 'week-status-missed' : 'week-status-pending');
                                $weeklyStatusText = $lectureStatus === 'conducted' ? 'Conducted' : ($lectureStatus === 'not_conducted' ? 'Not conducted' : ($day === $todayName ? 'Pending status' : 'Scheduled'));
                            ?>
                            <article class="week-class-row <?= $isPractical ? 'week-practical-row' : 'week-theory-row' ?>">
                                <div class="week-slot-number"><span>Slot</span><strong><?= (int)$row['lecture_slot'] ?></strong></div>
                                <div class="week-class-main">
                                    <div class="week-class-title-row">
                                        <h4><?= h((string)($row['subject_name'] ?? 'Unassigned subject')) ?></h4>
                                        <span class="week-type-pill <?= $isPractical ? 'week-type-practical' : 'week-type-theory' ?>"><i class="bi <?= $isPractical ? 'bi-pc-display' : 'bi-book' ?> me-1"></i><?= $isPractical ? 'PRACTICAL / LAB' : 'THEORY / LECTURE' ?></span>
                                    </div>
                                    <div class="week-class-details">
                                        <span><i class="bi bi-building me-1"></i><?= h((string)($row['department_name'] ?? 'Department not set')) ?></span>
                                        <span><i class="bi bi-mortarboard me-1"></i><?= !empty($row['semester_number']) ? 'Semester ' . (int)$row['semester_number'] : 'Semester not set' ?></span>
                                        <span><i class="bi bi-people me-1"></i>Division <?= h((string)($row['division_name'] ?? 'Not set')) ?></span>
                                        <span><i class="bi bi-geo-alt me-1"></i><?= h($resource) ?></span>
                                    </div>
                                </div>
                                <div class="week-class-status <?= $weeklyStatusClass ?>"><i class="bi <?= $lectureStatus === 'conducted' ? 'bi-check-circle-fill' : ($lectureStatus === 'not_conducted' ? 'bi-x-circle-fill' : 'bi-clock') ?> me-1"></i><?= h($weeklyStatusText) ?></div>
                            </article>
                        <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </section>
            <?php endforeach; ?>
            </div>
            <p class="week-status-note"><i class="bi bi-info-circle me-1"></i>Lecture status is date-specific. Status shown here reflects today; other days remain scheduled until their date.</p>
        <?php endif; ?>
        </div>
    </section>

    <!-- REQUESTS + QUICK ACTIONS -->
    <div class="row g-4">

        <div class="col-lg-7">

            <section class="section-card h-100">

                <div class="section-head">

                    <div>
                        <h3>Requests to Admin</h3>
                        <p>Submit availability notes and timetable-related requests.</p>
                    </div>

                    <button type="button" data-open-panel="requests" data-panel-url="/university_timetable/teacher_requests.php" class="btn btn-sm btn-primary">
                        <i class="bi bi-plus-lg me-1"></i>
                        New Request
                    </button>

                </div>

                <div class="section-body">

                    <div class="row g-3">

                        <div class="col-4">
                            <div class="request-card text-center h-100">
                                <div class="request-number"><?= $pendingRequests ?></div>
                                <div class="request-label">Pending</div>
                            </div>
                        </div>

                        <div class="col-4">
                            <div class="request-card text-center h-100">
                                <div class="request-number"><?= $approvedRequests ?></div>
                                <div class="request-label">Approved</div>
                            </div>
                        </div>

                        <div class="col-4">
                            <div class="request-card text-center h-100">
                                <div class="request-number"><?= $completedRequests ?></div>
                                <div class="request-label">Completed</div>
                            </div>
                        </div>

                    </div>

                </div>

            </section>

        </div>

        <div class="col-lg-5">

            <section class="section-card h-100">

                <div class="section-head">

                    <div>
                        <h3>Quick Actions</h3>
                        <p>Common teacher functions</p>
                    </div>

                </div>

                <div class="section-body">

                    <div class="d-grid gap-2">

                        <button type="button" class="quick-link" data-open-panel="history" data-panel-url="/university_timetable/teacher_lecture_history.php">
                            <div class="quick-icon">
                                <i class="bi bi-check2-square"></i>
                            </div>

                            <div class="quick-text">
                                <strong>Lecture History</strong>
                                <span>View conducted and pending lectures</span>
                            </div>

                            <i class="bi bi-chevron-right ms-auto text-muted"></i>
                        </button>

                        <button type="button" class="quick-link" data-open-panel="requests" data-panel-url="/university_timetable/teacher_requests.php">
                            <div class="quick-icon">
                                <i class="bi bi-envelope-paper"></i>
                            </div>

                            <div class="quick-text">
                                <strong>Message Admin</strong>
                                <span>Send a request or availability note</span>
                            </div>

                            <i class="bi bi-chevron-right ms-auto text-muted"></i>
                        </button>

                        <button type="button" class="quick-link" data-open-panel="assistant" data-panel-url="/university_timetable/admin/ai_assistant/">
                            <div class="quick-icon">
                                <i class="bi bi-stars"></i>
                            </div>

                            <div class="quick-text">
                                <strong>AI Assistant</strong>
                                <span>Ask about your timetable</span>
                            </div>

                            <i class="bi bi-chevron-right ms-auto text-muted"></i>
                        </button>

                    </div>

                </div>

            </section>

        </div>

    </div>

</div>


<script>
(function () {

    const enableButton =
        document.getElementById('enableTeacherNotifications');

    const panel =
        document.getElementById('teacherNotificationPanel');

    const countBox =
        document.getElementById('teacherNotificationCount');

    const listBox =
        document.getElementById('teacherNotificationList');

    const markAllButton =
        document.getElementById('markAllNotificationsRead');

    const feedUrl =
        '/university_timetable/teacher_notification_api.php?action=feed';

    const pushKeyUrl =
        '/university_timetable/vapid_public_key.php';

    const pushSubscribeUrl =
        '/university_timetable/teacher_push_subscribe.php';

    let serviceWorkerRegistration = null;
    let pushEnabled = false;

    function updateButton() {

        if (!enableButton) return;

        if (!('Notification' in window)) {

            enableButton.innerHTML =
                '<i class="bi bi-bell-slash me-1"></i>' +
                'Notifications Unsupported';

            enableButton.disabled = true;
            return;
        }

        if (pushEnabled && Notification.permission === 'granted') {

            enableButton.innerHTML =
                '<i class="bi bi-bell-fill me-1"></i>' +
                'Push Notifications Enabled';

            enableButton.disabled = false;

        } else if (Notification.permission === 'granted') {

            enableButton.innerHTML =
                '<i class="bi bi-bell-fill me-1"></i>' +
                'Enable Push Notifications';

            enableButton.disabled = false;

        } else if (Notification.permission === 'denied') {

            enableButton.innerHTML =
                '<i class="bi bi-bell-slash me-1"></i>' +
                'Notifications Blocked';

            enableButton.disabled = false;

        } else {

            enableButton.innerHTML =
                '<i class="bi bi-bell me-1"></i>' +
                'Enable Notifications';

            enableButton.disabled = false;
        }
    }

    function isPushSupported() {

        return (
            'serviceWorker' in navigator &&
            'PushManager' in window &&
            'Notification' in window
        );
    }

    function isSecurePushContext() {

        const hostname =
            window.location.hostname;

        const localHost =
            hostname === 'localhost' ||
            hostname === '127.0.0.1' ||
            hostname === '::1';

        return window.isSecureContext || localHost;
    }

    async function registerWorker() {

        if (!('serviceWorker' in navigator)) {
            return null;
        }

        try {

            serviceWorkerRegistration =
                await navigator.serviceWorker.register(
                    '/university_timetable/sw.js',
                    {
                        scope:
                            '/university_timetable/'
                    }
                );

            await navigator.serviceWorker.ready;

            return serviceWorkerRegistration;

        } catch (error) {

            console.warn(
                'Service worker error:',
                error
            );

            return null;
        }
    }

    function urlBase64ToUint8Array(base64String) {

        const padding =
            '='.repeat(
                (4 - base64String.length % 4) % 4
            );

        const base64 =
            (base64String + padding)
                .replace(/-/g, '+')
                .replace(/_/g, '/');

        const rawData =
            window.atob(base64);

        const outputArray =
            new Uint8Array(rawData.length);

        for (let i = 0; i < rawData.length; i++) {

            outputArray[i] =
                rawData.charCodeAt(i);
        }

        return outputArray;
    }

    function arrayBufferToBase64Url(buffer) {

        const bytes =
            new Uint8Array(buffer);

        let binary = '';

        for (let i = 0; i < bytes.byteLength; i++) {
            binary += String.fromCharCode(bytes[i]);
        }

        return btoa(binary)
            .replace(/\+/g, '-')
            .replace(/\//g, '_')
            .replace(/=+$/g, '');
    }

    function getSubscriptionPayload(subscription) {

        const json =
            subscription.toJSON();

        let p256dh =
            json && json.keys
                ? json.keys.p256dh
                : '';

        let auth =
            json && json.keys
                ? json.keys.auth
                : '';

        if (!p256dh && subscription.getKey) {

            const p256dhKey =
                subscription.getKey('p256dh');

            if (p256dhKey) {
                p256dh =
                    arrayBufferToBase64Url(p256dhKey);
            }
        }

        if (!auth && subscription.getKey) {

            const authKey =
                subscription.getKey('auth');

            if (authKey) {
                auth =
                    arrayBufferToBase64Url(authKey);
            }
        }

        return {
            endpoint:
                json.endpoint || subscription.endpoint,

            keys: {
                p256dh: p256dh,
                auth: auth
            }
        };
    }

    async function enablePushSubscription(registration) {

        if (!isPushSupported()) {
            throw new Error(
                'Web Push is not supported by this browser.'
            );
        }

        if (!isSecurePushContext()) {
            throw new Error(
                'Web Push requires HTTPS on phones. ' +
                'Use HTTPS for phone testing.'
            );
        }

        if (!registration) {
            throw new Error(
                'Service Worker registration failed.'
            );
        }

        const keyResponse =
            await fetch(
                pushKeyUrl,
                {
                    credentials: 'same-origin',
                    cache: 'no-store'
                }
            );

        if (!keyResponse.ok) {
            throw new Error(
                'Could not load the VAPID public key.'
            );
        }

        const keyRaw = await keyResponse.text();
        let keyData;

        try {
            keyData = JSON.parse(keyRaw);
        } catch (parseError) {
            throw new Error(
                'VAPID public key endpoint returned non-JSON data. ' +
                'Check vapid_public_key.php. Server response starts with: ' +
                keyRaw.substring(0, 120)
            );
        }

        if (
            !keyData.success ||
            !keyData.publicKey
        ) {
            throw new Error(
                keyData.error ||
                'VAPID public key is unavailable.'
            );
        }

        const applicationServerKey =
            urlBase64ToUint8Array(
                keyData.publicKey
            );

        let subscription =
            await registration.pushManager.getSubscription();

        if (!subscription) {

            subscription =
                await registration.pushManager.subscribe(
                    {
                        userVisibleOnly: true,
                        applicationServerKey:
                            applicationServerKey
                    }
                );
        }

        const subscriptionPayload =
            getSubscriptionPayload(subscription);

        if (
            !subscriptionPayload.endpoint ||
            !subscriptionPayload.keys.p256dh ||
            !subscriptionPayload.keys.auth
        ) {
            throw new Error(
                'Browser returned an incomplete push subscription.'
            );
        }

        const saveResponse =
            await fetch(
                pushSubscribeUrl,
                {
                    method: 'POST',
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: {
                        'Content-Type':
                            'application/json'
                    },
                    body: JSON.stringify({
                        endpoint:
                            subscriptionPayload.endpoint,

                        keys:
                            subscriptionPayload.keys,

                        contentEncoding:
                            'aes128gcm',

                        deviceName:
                            navigator.userAgent
                    })
                }
            );

        if (!saveResponse.ok) {
            throw new Error(
                'Server rejected the push subscription.'
            );
        }

        const saveRaw = await saveResponse.text();
        let saveData;

        try {
            saveData = JSON.parse(saveRaw);
        } catch (parseError) {
            throw new Error(
                'teacher_push_subscribe.php returned non-JSON data. ' +
                'Make sure that file exists in the project root and has no PHP warnings. ' +
                'Server response starts with: ' +
                saveRaw.substring(0, 160)
            );
        }

        if (!saveData.success) {
            throw new Error(
                saveData.error ||
                'Could not save push subscription.'
            );
        }

        pushEnabled = true;
        updateButton();

        return true;
    }

    async function requestNotificationPermission() {

        if (!('Notification' in window)) {

            alert(
                'This browser does not support notifications.'
            );

            return;
        }

        try {

            const permission =
                Notification.permission === 'granted'
                    ? 'granted'
                    : await Notification.requestPermission();

            updateButton();

            if (permission !== 'granted') {

                if (permission === 'denied') {

                    alert(
                        'Notifications are blocked for this site. ' +
                        'Allow them in the browser/site settings.'
                    );
                }

                return;
            }

            const registration =
                await registerWorker();

            if (!registration) {

                alert(
                    'Service Worker could not be registered.'
                );

                return;
            }

            try {

                await enablePushSubscription(
                    registration
                );

                await loadNotifications();

                await showNotification(
                    'Notifications Enabled',
                    'Push lecture reminders are now enabled on this device.'
                );

            } catch (pushError) {

                console.error(
                    'Web Push setup error:',
                    pushError
                );

                await loadNotifications();

                alert(
                    'Browser notifications are enabled, but real push setup failed:\n\n' +
                    pushError.message
                );
            }

        } catch (error) {

            console.error(
                'Notification setup error:',
                error
            );

            alert(
                'Notification setup failed:\n\n' +
                error.message
            );
        }
    }

    function renderNotifications(items) {

        if (!countBox || !listBox) return;

        countBox.textContent =
            String(items.length);

        if (panel) {

            if (items.length > 0) {
                panel.classList.add('show');
            } else {
                panel.classList.remove('show');
            }
        }

        listBox.innerHTML = '';

        if (!items.length) {

            listBox.innerHTML =
                '<div class="notification-item-message">' +
                'No new notifications.' +
                '</div>';

            return;
        }

        items.forEach(function(item) {

            const row =
                document.createElement('div');

            row.className =
                'notification-item';

            const title =
                document.createElement('div');

            title.className =
                'notification-item-title';

            title.textContent =
                item.title || 'Notification';

            const message =
                document.createElement('div');

            message.className =
                'notification-item-message';

            message.textContent =
                item.message || '';

            row.appendChild(title);
            row.appendChild(message);

            row.addEventListener(
                'click',
                function() {

                    const data =
                        new URLSearchParams();

                    data.set(
                        'notification_id',
                        String(
                            item.notification_id
                        )
                    );

                    fetch(
                        '/university_timetable/teacher_notification_api.php?action=mark_read',
                        {
                            method: 'POST',
                            credentials: 'same-origin',
                            headers: {
                                'Content-Type':
                                    'application/x-www-form-urlencoded'
                            },
                            body:
                                data.toString()
                        }
                    ).then(
                        loadNotifications
                    );
                }
            );

            listBox.appendChild(row);
        });
    }

    async function loadNotifications() {

        try {

            const response =
                await fetch(
                    feedUrl,
                    {
                        credentials: 'same-origin',
                        cache: 'no-store'
                    }
                );

            if (!response.ok) return;

            const data =
                await response.json();

            if (!data.success) return;

            renderNotifications(
                data.notifications || []
            );

            handleUpcoming(
                data.upcoming || []
            );

        } catch (error) {

            console.warn(
                'Notification feed failed:',
                error
            );
        }
    }

    function reminderKey(lecture) {

        return (
            'lecture_reminder_' +
            lecture.lecture_date +
            '_' +
            lecture.timetable_id
        );
    }

    function handleUpcoming(lectures) {

        lectures.forEach(function(lecture) {

            const minutes =
                Number(
                    lecture.minutes_until
                );

            if (
                minutes < 0 ||
                minutes > 11
            ) {
                return;
            }

            const key =
                reminderKey(lecture);

            if (
                localStorage.getItem(key) === '1'
            ) {
                return;
            }

            localStorage.setItem(
                key,
                '1'
            );

            showNotification(
                'Upcoming Lecture',
                (
                    lecture.subject ||
                    'Lecture'
                ) +
                ' starts at ' +
                formatTime(
                    lecture.start_time
                ) +
                ' • ' +
                (
                    lecture.resource ||
                    'Room/Lab'
                ),
                key
            );
        });
    }

    function formatTime(value) {

        const parts =
            String(value || '')
                .split(':');

        if (parts.length < 2) {
            return String(value || '');
        }

        let hour =
            Number(parts[0]);

        const minute =
            parts[1];

        const suffix =
            hour >= 12
                ? 'PM'
                : 'AM';

        hour =
            hour % 12;

        if (hour === 0) {
            hour = 12;
        }

        return (
            String(hour).padStart(2, '0') +
            ':' +
            minute +
            ' ' +
            suffix
        );
    }

    async function showNotification(
        title,
        body,
        tag
    ) {

        if (
            !('Notification' in window) ||
            Notification.permission !== 'granted'
        ) {
            return;
        }

        const options = {
            body: body || '',

            icon:
                '/university_timetable/assets/img/icon-192.png',

            badge:
                '/university_timetable/assets/img/icon-192.png',

            tag:
                tag || 'teacher-notification',

            renotify: true,
            silent: false,

            vibrate: [200, 100, 200],

            data: {
                url:
                    '/university_timetable/teacher_dashboard.php'
            }
        };

        try {

            if (
                serviceWorkerRegistration &&
                serviceWorkerRegistration.showNotification
            ) {

                await serviceWorkerRegistration.showNotification(
                    title,
                    options
                );

            } else {

                new Notification(
                    title,
                    options
                );
            }

        } catch (error) {

            console.warn(
                'showNotification failed:',
                error
            );

            try {

                new Notification(
                    title,
                    options
                );

            } catch (_) {}
        }
    }

    if (enableButton) {

        enableButton.addEventListener(
            'click',
            requestNotificationPermission
        );
    }

    if (markAllButton) {

        markAllButton.addEventListener(
            'click',
            async function() {

                try {

                    await fetch(
                        '/university_timetable/teacher_notification_api.php?action=mark_all_read',
                        {
                            method: 'POST',
                            credentials: 'same-origin'
                        }
                    );

                    await loadNotifications();

                } catch (error) {}
            }
        );
    }

    registerWorker();
    updateButton();

    if (
        'Notification' in window &&
        Notification.permission === 'granted'
    ) {

        loadNotifications();

        window.setInterval(
            loadNotifications,
            30000
        );
    }

    window.teacherPushStatus = function () {

        return {
            supported:
                isPushSupported(),

            secure:
                isSecurePushContext(),

            permission:
                'Notification' in window
                    ? Notification.permission
                    : 'unsupported',

            pushEnabled:
                pushEnabled
        };
    };

})();



/* Keep teacher tools inside this dashboard instead of navigating away. */
(function () {
    const workspace = document.getElementById('teacherWorkspace');
    const frame = document.getElementById('teacherWorkspaceFrame');
    if (!workspace || !frame) return;

    const tabButtons = Array.from(workspace.querySelectorAll('[data-workspace-tab]'));
    let loadedUrl = '';

    function openPanel(name, url) {
        if (name === 'dashboard') {
            workspace.classList.remove('is-open');
            tabButtons.forEach(btn => btn.classList.remove('active'));
            window.scrollTo({ top: 0, behavior: 'smooth' });
            return;
        }
        if (!url) return;
        workspace.classList.add('is-open');
        tabButtons.forEach(btn => btn.classList.toggle('active', btn.dataset.workspaceTab === name));
        if (loadedUrl !== url) {
            frame.src = url;
            loadedUrl = url;
        }
        workspace.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    document.querySelectorAll('[data-open-panel]').forEach(btn => {
        btn.addEventListener('click', function () {
            openPanel(this.dataset.openPanel, this.dataset.panelUrl);
        });
    });

    tabButtons.forEach(btn => {
        btn.addEventListener('click', function () {
            openPanel(this.dataset.workspaceTab, this.dataset.panelUrl);
        });
    });

    const closeButton = document.getElementById('closeTeacherWorkspace');
    if (closeButton) closeButton.addEventListener('click', function () {
        workspace.classList.remove('is-open');
        tabButtons.forEach(btn => btn.classList.remove('active'));
    });
})();

function submitLectureStatus(form, status)
{
    if (!form) { window.alert('Lecture form not found. Please refresh the page.'); return; }
    const statusInput = form.querySelector('input[name="status"]');
    const reasonInput = form.querySelector('input[name="reason"]');
    if (!statusInput || !reasonInput) { window.alert('Lecture status form is incomplete. Please refresh the page.'); return; }
    if (status === 'not_conducted') {
        const reason = window.prompt('Why was this lecture not conducted? (Optional)');
        if (reason === null) return;
        reasonInput.value = reason.trim();
    } else {
        reasonInput.value = '';
    }
    statusInput.value = status;
    form.querySelectorAll('button').forEach(function(button) { button.disabled = true; });
    HTMLFormElement.prototype.submit.call(form);
}

function prepareLectureStatus(form)
{
    return Boolean(form);
}
</script>
</body>
</html>
