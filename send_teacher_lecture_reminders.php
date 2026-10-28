<?php

declare(strict_types=1);

/**
 * Automatic teacher lecture reminder sender.
 *
 * Purpose:
 *   - Checks today's timetable.
 *   - Detects lectures starting approximately 10 minutes from the
 *     check time.
 *   - Sends a real Web Push notification to every active subscription
 *     belonging to the scheduled teacher.
 *   - Records successful reminders in push_reminder_log so the same
 *     timetable entry is not notified twice.
 *
 * CLI examples:
 *
 * Normal scheduler run:
 *   php send_teacher_lecture_reminders.php
 *
 * Dry run:
 *   php send_teacher_lecture_reminders.php --dry-run
 *
 * Filter one teacher:
 *   php send_teacher_lecture_reminders.php --faculty=10
 *
 * Simulate another date/time:
 *   php send_teacher_lecture_reminders.php --date=2026-09-21 --clock=10:50 --faculty=10 --dry-run
 *
 * Optional:
 *   --minutes=10
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script is CLI-only.\n");
}

// The university timetable is operated in India time.
// Explicitly set the CLI timezone so Windows Task Scheduler and PHP
// use Asia/Kolkata instead of a different/default timezone.
date_default_timezone_set('Asia/Kolkata');

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/vendor/autoload.php';

use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

if (!isset($conn) || !($conn instanceof mysqli)) {
    fwrite(STDERR, "Database connection is not available.\n");
    exit(1);
}

/*
|--------------------------------------------------------------------------
| CLI options
|--------------------------------------------------------------------------
*/
$options = getopt('', [
    'faculty::',
    'date::',
    'clock::',
    'minutes::',
    'dry-run',
]);

$facultyFilter = isset($options['faculty']) && $options['faculty'] !== ''
    ? (int)$options['faculty']
    : 0;

$reminderMinutes = isset($options['minutes']) && $options['minutes'] !== ''
    ? (int)$options['minutes']
    : 10;

$dryRun = array_key_exists('dry-run', $options);

if ($reminderMinutes < 1 || $reminderMinutes > 120) {
    fwrite(STDERR, "Reminder minutes must be between 1 and 120.\n");
    exit(1);
}

/*
|--------------------------------------------------------------------------
| Use the same slot times as the existing teacher notification API.
| Slot 4 is the break and therefore has no start time.
|--------------------------------------------------------------------------
*/
$slotStartTimes = [
    1 => '07:30',
    2 => '08:30',
    3 => '09:30',
    4 => null,
    5 => '11:00',
    6 => '12:00',
];

/*
|--------------------------------------------------------------------------
| Resolve the date and clock time.
|--------------------------------------------------------------------------
*/
$dateInput = trim((string)($options['date'] ?? date('Y-m-d')));
$clockInput = trim((string)($options['clock'] ?? date('H:i')));

$checkDate = DateTime::createFromFormat('!Y-m-d', $dateInput);
$checkTime = DateTime::createFromFormat('!H:i', $clockInput);

if (
    !$checkDate ||
    $checkDate->format('Y-m-d') !== $dateInput
) {
    fwrite(STDERR, "Invalid --date. Use YYYY-MM-DD.\n");
    exit(1);
}

if (
    !$checkTime ||
    $checkTime->format('H:i') !== $clockInput
) {
    fwrite(STDERR, "Invalid --clock. Use HH:MM (24-hour format).\n");
    exit(1);
}

$checkDateString = $checkDate->format('Y-m-d');
$weekday = $checkDate->format('l');

$checkDateTime = DateTime::createFromFormat(
    'Y-m-d H:i',
    $checkDateString . ' ' . $checkTime->format('H:i')
);

if (!$checkDateTime) {
    fwrite(STDERR, "Could not build check datetime.\n");
    exit(1);
}

echo "AI University Timetable - Automatic Push Reminder\n";
echo "-------------------------------------------------\n";
echo "Date       : {$checkDateString}\n";
echo "Weekday    : {$weekday}\n";
echo "Check time : {$checkTime->format('H:i')}\n";
echo "Reminder   : {$reminderMinutes} minutes before lecture\n";
echo "Mode       : " . ($dryRun ? 'DRY RUN' : 'LIVE') . "\n";

if ($facultyFilter > 0) {
    echo "Faculty    : {$facultyFilter}\n";
}

echo "\n";

/*
|--------------------------------------------------------------------------
| Build timetable query.
|--------------------------------------------------------------------------
*/
$sql = "
    SELECT
        t.timetable_id,
        t.faculty_id,
        t.day,
        t.lecture_slot,
        t.type,
        t.subject_id,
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
    WHERE t.day = ?
      AND t.faculty_id IS NOT NULL
";

$types = 's';
$params = [$weekday];

if ($facultyFilter > 0) {
    $sql .= " AND t.faculty_id = ?";
    $types .= 'i';
    $params[] = $facultyFilter;
}

$sql .= "
    ORDER BY
        t.lecture_slot,
        t.timetable_id
";

$stmt = mysqli_prepare($conn, $sql);

if (!$stmt) {
    fwrite(STDERR, "Could not prepare timetable query: " . mysqli_error($conn) . "\n");
    exit(1);
}

mysqli_stmt_bind_param($stmt, $types, ...$params);

if (!mysqli_stmt_execute($stmt)) {
    fwrite(STDERR, "Could not execute timetable query: " . mysqli_stmt_error($stmt) . "\n");
    mysqli_stmt_close($stmt);
    exit(1);
}

$result = mysqli_stmt_get_result($stmt);
$rows = [];

if ($result) {
    while ($row = mysqli_fetch_assoc($result)) {
        $rows[] = $row;
    }
}

mysqli_stmt_close($stmt);

if (!$rows) {
    echo "No timetable entries found for {$weekday}.\n";
    exit(0);
}

/*
|--------------------------------------------------------------------------
| Load VAPID configuration.
|--------------------------------------------------------------------------
*/
$pushConfigFile = __DIR__ . '/config/push.php';

if (!is_file($pushConfigFile)) {
    fwrite(STDERR, "Missing config/push.php.\n");
    exit(1);
}

$pushConfig = require $pushConfigFile;

if (
    !is_array($pushConfig) ||
    !isset($pushConfig['VAPID']) ||
    !is_array($pushConfig['VAPID'])
) {
    fwrite(STDERR, "Invalid VAPID configuration in config/push.php.\n");
    exit(1);
}

$defaultOptions = [
    'TTL' => 300,
    'urgency' => 'high',
    'contentType' => 'application/json',
    'batchSize' => 100,
];

if (isset($pushConfig['default_options']) && is_array($pushConfig['default_options'])) {
    $defaultOptions = array_merge($defaultOptions, $pushConfig['default_options']);
}

/*
|--------------------------------------------------------------------------
| Helper: format a resource.
|--------------------------------------------------------------------------
*/
function resourceLabel(array $row): string
{
    if (!empty($row['lab_no'])) {
        return 'Lab ' . $row['lab_no'];
    }

    if (!empty($row['lab_name'])) {
        return 'Lab ' . $row['lab_name'];
    }

    if (!empty($row['room_no'])) {
        return 'Room ' . $row['room_no'];
    }

    if (!empty($row['room_name'])) {
        return 'Room ' . $row['room_name'];
    }

    return 'Room/Lab not assigned';
}

/*
|--------------------------------------------------------------------------
| Helper: check whether reminder was already sent.
|--------------------------------------------------------------------------
*/
function reminderAlreadySent(
    mysqli $conn,
    int $timetableId,
    string $date,
    int $reminderMinutes
): bool {
    $stmt = mysqli_prepare(
        $conn,
        'SELECT id
         FROM push_reminder_log
         WHERE timetable_id = ?
           AND lecture_date = ?
           AND reminder_minutes = ?
           AND status = "sent"
         LIMIT 1'
    );

    if (!$stmt) {
        throw new RuntimeException(
            'Could not prepare reminder log lookup: ' . mysqli_error($conn)
        );
    }

    mysqli_stmt_bind_param(
        $stmt,
        'isi',
        $timetableId,
        $date,
        $reminderMinutes
    );

    mysqli_stmt_execute($stmt);
    mysqli_stmt_bind_result($stmt, $existingId);

    $exists = mysqli_stmt_fetch($stmt);

    mysqli_stmt_close($stmt);

    return (bool)$exists;
}

/*
|--------------------------------------------------------------------------
| Helper: save successful reminder.
|--------------------------------------------------------------------------
*/
function saveReminderSuccess(
    mysqli $conn,
    int $timetableId,
    int $facultyId,
    string $date,
    int $reminderMinutes
): void {
    $stmt = mysqli_prepare(
        $conn,
        'INSERT INTO push_reminder_log
         (
             timetable_id,
             faculty_id,
             lecture_date,
             reminder_minutes,
             status,
             sent_at
         )
         VALUES (?, ?, ?, ?, "sent", NOW())
         ON DUPLICATE KEY UPDATE
             faculty_id = VALUES(faculty_id),
             status = "sent",
             sent_at = NOW(),
             last_error = NULL'
    );

    if (!$stmt) {
        throw new RuntimeException(
            'Could not prepare reminder log insert: ' . mysqli_error($conn)
        );
    }

    mysqli_stmt_bind_param(
        $stmt,
        'iisi',
        $timetableId,
        $facultyId,
        $date,
        $reminderMinutes
    );

    if (!mysqli_stmt_execute($stmt)) {
        $error = mysqli_stmt_error($stmt);
        mysqli_stmt_close($stmt);
        throw new RuntimeException(
            'Could not save reminder log: ' . $error
        );
    }

    mysqli_stmt_close($stmt);
}

/*
|--------------------------------------------------------------------------
| Helper: save failed reminder.
|--------------------------------------------------------------------------
*/
function saveReminderFailure(
    mysqli $conn,
    int $timetableId,
    int $facultyId,
    string $date,
    int $reminderMinutes,
    string $error
): void {
    $error = mb_substr($error, 0, 2000);

    $stmt = mysqli_prepare(
        $conn,
        'INSERT INTO push_reminder_log
         (
             timetable_id,
             faculty_id,
             lecture_date,
             reminder_minutes,
             status,
             last_error
         )
         VALUES (?, ?, ?, ?, "failed", ?)
         ON DUPLICATE KEY UPDATE
             faculty_id = VALUES(faculty_id),
             status = "failed",
             last_error = VALUES(last_error)'
    );

    if (!$stmt) {
        return;
    }

    mysqli_stmt_bind_param(
        $stmt,
        'iisis',
        $timetableId,
        $facultyId,
        $date,
        $reminderMinutes,
        $error
    );

    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
}

/*
|--------------------------------------------------------------------------
| Process only lectures that are close enough to the target reminder time.
|
| We use a tolerance of 3 minutes:
|   target = reminderMinutes
|   acceptable = target-3 through target
|
| With a task that runs every minute, a 10-minute reminder therefore
| sends at 10, 9, 8 or 7 minutes before start if one of those scheduler
| runs is the first successful opportunity.
|--------------------------------------------------------------------------
*/
$minWindow = max(0, $reminderMinutes - 3);
$maxWindow = $reminderMinutes;

$matched = 0;
$skipped = 0;
$sentNotifications = 0;
$failedNotifications = 0;

foreach ($rows as $row) {

    $slot = (int)($row['lecture_slot'] ?? 0);

    if ($slot <= 0 || !isset($slotStartTimes[$slot]) || !$slotStartTimes[$slot]) {
        continue;
    }

    $lectureStart = DateTime::createFromFormat(
        'Y-m-d H:i',
        $checkDateString . ' ' . $slotStartTimes[$slot]
    );

    if (!$lectureStart) {
        continue;
    }

    $secondsUntil = $lectureStart->getTimestamp() - $checkDateTime->getTimestamp();
    $minutesUntil = (int)floor($secondsUntil / 60);

    if (
        $minutesUntil < $minWindow ||
        $minutesUntil > $maxWindow
    ) {
        continue;
    }

    $matched++;

    $timetableId = (int)$row['timetable_id'];
    $facultyId = (int)$row['faculty_id'];

    $subjectName = trim((string)($row['subject_name'] ?? 'Lecture'));
    $subjectName = $subjectName !== '' ? $subjectName : 'Lecture';

    $type = trim((string)($row['type'] ?? 'Theory'));
    $resource = resourceLabel($row);

    $division = trim((string)($row['division_name'] ?? ''));
    $department = trim((string)($row['department_name'] ?? ''));
    $semester = (int)($row['semester_number'] ?? 0);

    $context = [];
    if ($department !== '') {
        $context[] = $department;
    }
    if ($semester > 0) {
        $context[] = 'Semester ' . $semester;
    }
    if ($division !== '') {
        $context[] = $division;
    }

    $contextText = $context
        ? ' • ' . implode(' • ', $context)
        : '';

    $title = 'Lecture Starting in ' . $reminderMinutes . ' Minutes';

    $body =
        $subjectName .
        ' (' . $type . ')' .
        $contextText .
        ' • ' .
        $resource .
        ' • Starts at ' .
        date('h:i A', $lectureStart->getTimestamp());

    echo "[MATCH] Timetable #{$timetableId} | Faculty #{$facultyId} | ";
    echo "{$subjectName} | {$resource} | {$minutesUntil} minute(s) left\n";

    if ($dryRun) {
        continue;
    }

    try {

        if (
            reminderAlreadySent(
                $conn,
                $timetableId,
                $checkDateString,
                $reminderMinutes
            )
        ) {
            echo "        Already sent. Skipping.\n";
            $skipped++;
            continue;
        }

        /*
        |--------------------------------------------------------------------------
        | Get active push subscriptions for this teacher.
        |--------------------------------------------------------------------------
        */
        $subStmt = mysqli_prepare(
            $conn,
            'SELECT
                 id,
                 endpoint,
                 p256dh,
                 auth,
                 content_encoding
             FROM teacher_push_subscriptions
             WHERE faculty_id = ?
               AND is_active = 1
             ORDER BY id ASC'
        );

        if (!$subStmt) {
            throw new RuntimeException(
                'Could not prepare subscription query: ' . mysqli_error($conn)
            );
        }

        mysqli_stmt_bind_param($subStmt, 'i', $facultyId);

        if (!mysqli_stmt_execute($subStmt)) {
            $error = mysqli_stmt_error($subStmt);
            mysqli_stmt_close($subStmt);
            throw new RuntimeException(
                'Could not execute subscription query: ' . $error
            );
        }

        $subResult = mysqli_stmt_get_result($subStmt);
        $subscriptions = [];

        if ($subResult) {
            while ($subRow = mysqli_fetch_assoc($subResult)) {
                $subscriptions[] = $subRow;
            }
        }

        mysqli_stmt_close($subStmt);

        if (!$subscriptions) {
            echo "        No active push subscription for faculty #{$facultyId}.\n";
            saveReminderFailure(
                $conn,
                $timetableId,
                $facultyId,
                $checkDateString,
                $reminderMinutes,
                'No active push subscription found.'
            );
            $failedNotifications++;
            continue;
        }

        $webPush = new WebPush(
            [
                'VAPID' => $pushConfig['VAPID']
            ],
            $defaultOptions
        );

        $webPush->setReuseVAPIDHeaders(true);

        $payload = json_encode(
            [
                'title' => $title,
                'body' => $body,
                'icon' => '/university_timetable/assets/img/icon-192.png',
                'badge' => '/university_timetable/assets/img/icon-192.png',
                'url' => '/university_timetable/teacher_dashboard.php',
                'tag' => 'lecture-reminder-' . $timetableId . '-' . $checkDateString,
                'timetable_id' => $timetableId,
                'lecture_date' => $checkDateString,
                'lecture_slot' => $slot,
                'starts_at' => $slotStartTimes[$slot],
                'timestamp' => date(DATE_ATOM),
            ],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );

        if ($payload === false) {
            throw new RuntimeException('Could not encode push payload.');
        }

        foreach ($subscriptions as $sub) {

            $endpoint = trim((string)($sub['endpoint'] ?? ''));
            $p256dh = trim((string)($sub['p256dh'] ?? ''));
            $authKey = trim((string)($sub['auth'] ?? ''));
            $contentEncoding = trim(
                (string)($sub['content_encoding'] ?? 'aes128gcm')
            ) ?: 'aes128gcm';

            if (
                $endpoint === '' ||
                $p256dh === '' ||
                $authKey === ''
            ) {
                echo "        [FAIL] Subscription #" .
                    (int)$sub['id'] .
                    " has incomplete key data.\n";
                continue;
            }

            try {
                $subscription = Subscription::create(
                    [
                        'endpoint' => $endpoint,
                        'keys' => [
                            'p256dh' => $p256dh,
                            'auth' => $authKey,
                        ],
                        'contentEncoding' => $contentEncoding,
                    ]
                );

                $webPush->queueNotification(
                    $subscription,
                    $payload,
                    [
                        'TTL' => 300,
                        'urgency' => 'high',
                    ]
                );

            } catch (Throwable $e) {
                echo "        [FAIL] Queue subscription #" .
                    (int)$sub['id'] .
                    ': ' .
                    $e->getMessage() .
                    "\n";
            }
        }

        $anySuccess = false;
        $anyFailure = false;

        foreach ($webPush->flush() as $report) {

            if ($report->isSuccess()) {
                $anySuccess = true;
                $sentNotifications++;

                echo "        [OK] Push accepted by push service.\n";

            } else {
                $anyFailure = true;
                $failedNotifications++;

                $reason = (string)$report->getReason();

                echo "        [FAIL] Push delivery failed: {$reason}\n";

                if (
                    method_exists($report, 'isSubscriptionExpired') &&
                    $report->isSubscriptionExpired()
                ) {
                    $failedEndpoint =
                        method_exists($report, 'getEndpoint')
                            ? (string)$report->getEndpoint()
                            : '';

                    if ($failedEndpoint !== '') {
                        $disableStmt = mysqli_prepare(
                            $conn,
                            'UPDATE teacher_push_subscriptions
                             SET is_active = 0,
                                 updated_at = CURRENT_TIMESTAMP
                             WHERE endpoint = ?'
                        );

                        if ($disableStmt) {
                            mysqli_stmt_bind_param(
                                $disableStmt,
                                's',
                                $failedEndpoint
                            );
                            mysqli_stmt_execute($disableStmt);
                            mysqli_stmt_close($disableStmt);
                        }
                    }
                }
            }
        }

        if ($anySuccess) {
            saveReminderSuccess(
                $conn,
                $timetableId,
                $facultyId,
                $checkDateString,
                $reminderMinutes
            );

            echo "        Reminder recorded as sent.\n";

        } elseif ($anyFailure) {
            saveReminderFailure(
                $conn,
                $timetableId,
                $facultyId,
                $checkDateString,
                $reminderMinutes,
                'Push delivery failed for all active subscriptions.'
            );
        }

    } catch (Throwable $e) {

        $failedNotifications++;

        echo "        [ERROR] {$e->getMessage()}\n";

        try {
            saveReminderFailure(
                $conn,
                $timetableId,
                $facultyId,
                $checkDateString,
                $reminderMinutes,
                $e->getMessage()
            );
        } catch (Throwable $ignored) {
            // Keep the scheduler alive even if logging the failure fails.
        }
    }
}

echo "\nSummary\n";
echo "-------\n";
echo "Timetable rows checked : " . count($rows) . "\n";
echo "Reminder matches       : {$matched}\n";
echo "Already sent / skipped : {$skipped}\n";
echo "Push successes         : {$sentNotifications}\n";
echo "Push failures          : {$failedNotifications}\n";

if ($dryRun) {
    echo "\nDRY RUN complete. No push notifications were sent.\n";
} else {
    echo "\nLive reminder check complete.\n";
}

exit(0);
?>
