<?php
declare(strict_types=1);

session_start();

require_once __DIR__ . '/auth.php';
requireRole(['teacher']);
require_once __DIR__ . '/config/database.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

function jsonResponse(bool $success, array $data = [], int $status = 200): never
{
    http_response_code($status);
    echo json_encode(
        array_merge(['success' => $success], $data),
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    exit;
}

function jsonError(string $message, int $status = 400): never
{
    jsonResponse(false, ['message' => $message], $status);
}

$facultyId = (int)currentFacultyId();
$userId = (int)($_SESSION['user_id'] ?? 0);

if ($facultyId <= 0 || $userId <= 0) {
    jsonError('Teacher account is not properly linked.', 403);
}

$action = trim((string)($_GET['action'] ?? 'feed'));

if ($action === 'mark_read') {
    $notificationId = (int)($_POST['notification_id'] ?? 0);

    if ($notificationId <= 0) {
        jsonError('Invalid notification.');
    }

    $stmt = mysqli_prepare(
        $conn,
        "UPDATE teacher_notifications
         SET is_read = 1
         WHERE notification_id = ?
           AND user_id = ?"
    );

    if (!$stmt) {
        jsonError('Could not update notification.', 500);
    }

    mysqli_stmt_bind_param($stmt, 'ii', $notificationId, $userId);
    $ok = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    jsonResponse($ok, [
        'message' => $ok ? 'Notification marked as read.' : 'Could not mark notification as read.'
    ]);
}

if ($action === 'mark_all_read') {
    $stmt = mysqli_prepare(
        $conn,
        "UPDATE teacher_notifications
         SET is_read = 1
         WHERE user_id = ? AND is_read = 0"
    );

    if (!$stmt) {
        jsonError('Could not update notifications.', 500);
    }

    mysqli_stmt_bind_param($stmt, 'i', $userId);
    $ok = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    jsonResponse($ok);
}

if ($action !== 'feed') {
    jsonError('Unknown notification action.');
}

/*
 * Current timetable UI slot start times.
 * Slot 4 is the 10:30–11:00 break.
 */
$slotStartTimes = [
    1 => '07:30',
    2 => '08:30',
    3 => '09:30',
    5 => '11:00',
    6 => '12:00'
];

$now = new DateTimeImmutable('now');
$today = $now->format('Y-m-d');
$dayName = $now->format('l');
$currentMinutes =
    ((int)$now->format('H') * 60) +
    (int)$now->format('i') +
    ((int)$now->format('s') / 60);

$upcoming = [];

$stmt = mysqli_prepare(
    $conn,
    "SELECT
        t.timetable_id,
        t.lecture_slot,
        t.type,
        s.subject_name,
        d.division_name,
        dep.department_name,
        sem.semester_number,
        c.room_no,
        l.lab_no
     FROM timetable t
     LEFT JOIN subjects s ON s.subject_id = t.subject_id
     LEFT JOIN divisions d ON d.division_id = t.division_id
     LEFT JOIN departments dep ON dep.department_id = t.department_id
     LEFT JOIN semesters sem ON sem.semester_id = t.semester_id
     LEFT JOIN classrooms c ON c.room_id = t.classroom_id
     LEFT JOIN laboratories l ON l.lab_id = t.lab_id
     WHERE t.faculty_id = ?
       AND LOWER(t.day) = LOWER(?)
     ORDER BY t.lecture_slot"
);

if ($stmt) {
    mysqli_stmt_bind_param($stmt, 'is', $facultyId, $dayName);
    mysqli_stmt_execute($stmt);

    mysqli_stmt_bind_result(
        $stmt,
        $timetableId,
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
        $slot = (int)$lectureSlot;

        if (!isset($slotStartTimes[$slot])) {
            continue;
        }

        [$hour, $minute] = array_map(
            'intval',
            explode(':', $slotStartTimes[$slot])
        );

        $startMinutes = ($hour * 60) + $minute;
        $minutesUntil = $startMinutes - $currentMinutes;

        if ($minutesUntil >= 0 && $minutesUntil <= 15) {
            $resource =
                !empty($labNo)
                    ? 'Lab ' . $labNo
                    : (
                        !empty($roomNo)
                            ? 'Room ' . $roomNo
                            : 'Room/Lab not assigned'
                    );

            $upcoming[] = [
                'timetable_id' => (int)$timetableId,
                'lecture_date' => $today,
                'slot' => $slot,
                'start_time' => $slotStartTimes[$slot],
                'minutes_until' => (int)floor($minutesUntil),
                'subject' => (string)($subjectName ?? 'Lecture'),
                'type' => (string)($type ?? 'Theory'),
                'division' => (string)($divisionName ?? ''),
                'department' => (string)($departmentName ?? ''),
                'semester' => $semesterNumber !== null ? (int)$semesterNumber : null,
                'resource' => $resource
            ];
        }
    }

    mysqli_stmt_close($stmt);
}

/* Create one notification record per teacher/lecture/date. */
foreach ($upcoming as $lecture) {
    $referenceId = (int)$lecture['timetable_id'];

    $title = 'Upcoming Lecture';

    $message =
        $lecture['subject'] .
        (
            $lecture['division'] !== ''
                ? ' • ' . $lecture['division']
                : ''
        ) .
        ' • ' . $lecture['resource'] .
        ' • starts at ' .
        date('h:i A', strtotime($lecture['start_time']));

    $check = mysqli_prepare(
        $conn,
        "SELECT notification_id
         FROM teacher_notifications
         WHERE user_id = ?
           AND faculty_id = ?
           AND notification_type = 'lecture_reminder'
           AND reference_type = 'timetable'
           AND reference_id = ?
           AND notification_date = ?
         LIMIT 1"
    );

    $exists = false;

    if ($check) {
        mysqli_stmt_bind_param(
            $check,
            'iiis',
            $userId,
            $facultyId,
            $referenceId,
            $today
        );
        mysqli_stmt_execute($check);
        mysqli_stmt_store_result($check);
        $exists = mysqli_stmt_num_rows($check) > 0;
        mysqli_stmt_close($check);
    }

    if (!$exists) {
        $insert = mysqli_prepare(
            $conn,
            "INSERT INTO teacher_notifications
            (
                user_id,
                faculty_id,
                notification_type,
                title,
                message,
                reference_type,
                reference_id,
                notification_date,
                notification_time
            )
            VALUES
            (
                ?,
                ?,
                'lecture_reminder',
                ?,
                ?,
                'timetable',
                ?,
                ?,
                ?
            )"
        );

        if ($insert) {
            mysqli_stmt_bind_param(
                $insert,
                'iississ',
                $userId,
                $facultyId,
                $title,
                $message,
                $referenceId,
                $today,
                $lecture['start_time']
            );
            mysqli_stmt_execute($insert);
            mysqli_stmt_close($insert);
        }
    }
}

$notifications = [];

$stmt = mysqli_prepare(
    $conn,
    "SELECT
        notification_id,
        title,
        message,
        notification_type,
        reference_type,
        reference_id,
        notification_date,
        notification_time,
        created_at
     FROM teacher_notifications
     WHERE user_id = ?
       AND is_read = 0
     ORDER BY created_at DESC
     LIMIT 15"
);

if ($stmt) {
    mysqli_stmt_bind_param($stmt, 'i', $userId);
    mysqli_stmt_execute($stmt);

    mysqli_stmt_bind_result(
        $stmt,
        $notificationId,
        $title,
        $message,
        $notificationType,
        $referenceType,
        $referenceId,
        $notificationDate,
        $notificationTime,
        $createdAt
    );

    while (mysqli_stmt_fetch($stmt)) {
        $notifications[] = [
            'notification_id' => (int)$notificationId,
            'title' => (string)$title,
            'message' => (string)$message,
            'notification_type' => (string)$notificationType,
            'reference_type' => (string)($referenceType ?? ''),
            'reference_id' => $referenceId !== null ? (int)$referenceId : null,
            'notification_date' => (string)($notificationDate ?? ''),
            'notification_time' => (string)($notificationTime ?? ''),
            'created_at' => (string)$createdAt
        ];
    }

    mysqli_stmt_close($stmt);
}

jsonResponse(true, [
    'server_time' => $now->format('c'),
    'upcoming' => $upcoming,
    'notifications' => $notifications,
    'unread_count' => count($notifications)
]);
