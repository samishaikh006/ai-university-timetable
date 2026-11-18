<?php
/**
 * Safe same-day timetable compaction.
 * - Keeps each class on its existing day.
 * - Keeps practical blocks as two consecutive rows.
 * - Does not change faculty, room, lab, subject or workload.
 * - Checks division/faculty/classroom/lab occupancy and explicit faculty unavailability.
 * - Supports preview, apply and exact undo.
 */
require_once __DIR__ . '/../../config/database.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
header('Content-Type: application/json; charset=utf-8');

function rr_json(bool $success, string $message, array $extra = []): void {
    echo json_encode(array_merge(['success' => $success, 'message' => $message], $extra));
    exit;
}
function rr_minutes(string $time): int {
    $p = explode(':', $time);
    return ((int)($p[0] ?? 0) * 60) + (int)($p[1] ?? 0);
}
function rr_table_exists(mysqli $db, string $table): bool {
    $safe = mysqli_real_escape_string($db, $table);
    $r = mysqli_query($db, "SHOW TABLES LIKE '$safe'");
    return $r && mysqli_num_rows($r) > 0;
}
function rr_availability(mysqli $db): array {
    $map = [];
    if (!rr_table_exists($db, 'faculty_availability')) return $map;
    $cols = [];
    $r = mysqli_query($db, "SHOW COLUMNS FROM faculty_availability");
    while ($r && ($c = mysqli_fetch_assoc($r))) $cols[] = $c['Field'];
    $pick = static function(array $names) use ($cols): ?string {
        foreach ($names as $n) if (in_array($n, $cols, true)) return $n;
        return null;
    };
    $fc = $pick(['faculty_id']);
    $dc = $pick(['day', 'day_name', 'weekday']);
    $sc = $pick(['lecture_slot', 'slot', 'period', 'slot_number', 'lecture_number']);
    $ac = $pick(['available', 'is_available', 'availability_status', 'status']);
    if (!$fc || !$dc || !$sc || !$ac) return $map;
    $sql = "SELECT `$fc` AS faculty_id, `$dc` AS day_name, `$sc` AS slot_no, `$ac` AS available_value FROM faculty_availability";
    $r = mysqli_query($db, $sql);
    while ($r && ($row = mysqli_fetch_assoc($r))) {
        $v = strtolower(trim((string)$row['available_value']));
        if (in_array($v, ['0','false','no','unavailable','busy','inactive'], true)) {
            $key = (int)$row['faculty_id'] . '|' . strtolower(trim((string)$row['day_name'])) . '|' . (int)$row['slot_no'];
            $map[$key] = false;
        }
    }
    return $map;
}
function rr_compute_plan(mysqli $db, array $post): array {
    $departmentIds = array_values(array_unique(array_filter(array_map('intval', $post['department_ids'] ?? []), static fn($v) => $v > 0)));
    if (!$departmentIds) throw new RuntimeException('Select at least one department before rearranging.');
    $semesterRaw = trim((string)($post['semester_id'] ?? ''));
    $divisionFilter = (int)($post['division_id'] ?? 0);
    $period = strtolower(trim((string)($post['generation_period'] ?? 'week')));
    $selectedDay = trim((string)($post['selected_day'] ?? ''));
    if (!in_array($period, ['week','day'], true)) $period = 'week';

    $deptList = implode(',', $departmentIds);
    $divisionSql = "SELECT d.division_id FROM divisions d WHERE d.department_id IN ($deptList) AND d.status='Active'";
    if ($semesterRaw !== 'all') {
        $semId = (int)$semesterRaw;
        if ($semId <= 0) throw new RuntimeException('Choose a valid semester or All Semesters.');
        $divisionSql .= " AND d.semester_id=$semId";
    }
    if ($divisionFilter > 0) $divisionSql .= " AND d.division_id=$divisionFilter";
    $divisionResult = mysqli_query($db, $divisionSql);
    if (!$divisionResult) throw new RuntimeException('Could not load divisions: ' . mysqli_error($db));
    $divisionIds = [];
    while ($r = mysqli_fetch_assoc($divisionResult)) $divisionIds[] = (int)$r['division_id'];
    if (!$divisionIds) throw new RuntimeException('No active divisions found in the selected timetable view.');
    $divisionList = implode(',', $divisionIds);

    $settingsResult = mysqli_query($db, "SELECT college_start, college_end, lecture_duration, lectures_per_day, lunch_start, lunch_end FROM timetable_settings ORDER BY setting_id DESC LIMIT 1");
    $settings = $settingsResult ? mysqli_fetch_assoc($settingsResult) : null;
    if (!$settings) throw new RuntimeException('Timetable settings could not be loaded.');
    $duration = max(1, (int)$settings['lecture_duration']);
    $start = rr_minutes((string)$settings['college_start']);
    $end = rr_minutes((string)$settings['college_end']);
    $lunchStart = !empty($settings['lunch_start']) ? rr_minutes((string)$settings['lunch_start']) : null;
    $lunchEnd = !empty($settings['lunch_end']) ? rr_minutes((string)$settings['lunch_end']) : null;
    if ($lunchStart !== null && $lunchEnd !== null && $lunchStart > $start && $lunchEnd < $end) {
        $maxSlots = (int)floor(($lunchStart - $start) / $duration) + (int)floor(($end - $lunchEnd) / $duration);
    } else {
        $maxSlots = (int)floor(($end - $start) / $duration);
    }
    $maxSlots = min(max(1, (int)$settings['lectures_per_day']), max(1, $maxSlots));

    $days = ['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'];
    $workingResult = mysqli_query($db, "SELECT working_days FROM timetable_settings ORDER BY setting_id DESC LIMIT 1");
    $workingDays = 6;
    if ($workingResult && ($wr = mysqli_fetch_assoc($workingResult))) $workingDays = max(1, min(7, (int)$wr['working_days']));
    $days = array_slice($days, 0, $workingDays);
    if ($period === 'day') {
        if (!in_array($selectedDay, $days, true)) throw new RuntimeException('Selected day is not configured as a working day.');
        $days = [$selectedDay];
    }
    $dayList = "'" . implode("','", array_map(static fn($d) => mysqli_real_escape_string($db, $d), $days)) . "'";

    $allSql = "SELECT timetable_id, department_id, semester_id, division_id, day, lecture_slot, subject_id, faculty_id, classroom_id, lab_id, type
               FROM timetable WHERE day IN ($dayList) ORDER BY day, lecture_slot, division_id, timetable_id";
    $allResult = mysqli_query($db, $allSql);
    if (!$allResult) throw new RuntimeException('Could not load timetable entries: ' . mysqli_error($db));
    $allRows = [];
    $selectedRows = [];
    $selectedSet = array_fill_keys($divisionIds, true);
    while ($row = mysqli_fetch_assoc($allResult)) {
        $row['timetable_id'] = (int)$row['timetable_id'];
        $row['division_id'] = (int)$row['division_id'];
        $row['lecture_slot'] = (int)$row['lecture_slot'];
        $row['faculty_id'] = (int)$row['faculty_id'];
        $row['subject_id'] = (int)$row['subject_id'];
        $row['classroom_id'] = (int)($row['classroom_id'] ?? 0);
        $row['lab_id'] = (int)($row['lab_id'] ?? 0);
        $allRows[] = $row;
        if (isset($selectedSet[$row['division_id']])) $selectedRows[] = $row;
    }
    if (!$selectedRows) throw new RuntimeException('No timetable entries found in the selected view.');

    $selectedIds = array_fill_keys(array_column($selectedRows, 'timetable_id'), true);
    $occupancy = [];
    $reserve = static function(array &$occ, array $row, int $slot): void {
        $day = (string)$row['day'];
        $occ[$day][$slot]['division'][(int)$row['division_id']] = true;
        if ((int)$row['faculty_id'] > 0) $occ[$day][$slot]['faculty'][(int)$row['faculty_id']] = true;
        if (stripos((string)$row['type'], 'practical') !== false || stripos((string)$row['type'], 'lab') !== false) {
            if ((int)$row['lab_id'] > 0) $occ[$day][$slot]['lab'][(int)$row['lab_id']] = true;
        } elseif ((int)$row['classroom_id'] > 0) {
            $occ[$day][$slot]['room'][(int)$row['classroom_id']] = true;
        }
    };
    foreach ($allRows as $row) {
        if (!isset($selectedIds[$row['timetable_id']])) $reserve($occupancy, $row, (int)$row['lecture_slot']);
    }

    // Build one scheduling unit per theory row or per two-row practical block.
    $byDivisionDay = [];
    foreach ($selectedRows as $row) $byDivisionDay[$row['division_id'] . '|' . $row['day']][] = $row;
    $units = [];
    $lockedIds = [];
    foreach ($byDivisionDay as $key => $rows) {
        usort($rows, static fn($a,$b) => $a['lecture_slot'] <=> $b['lecture_slot']);
        $used = [];
        $n = count($rows);
        for ($i = 0; $i < $n; $i++) {
            if (isset($used[$i])) continue;
            $row = $rows[$i];
            $isPractical = stripos((string)$row['type'], 'practical') !== false || stripos((string)$row['type'], 'lab') !== false;
            if (!$isPractical) {
                $units[] = ['rows'=>[$row], 'day'=>$row['day'], 'division_id'=>$row['division_id'], 'old_slot'=>$row['lecture_slot'], 'duration'=>1, 'locked'=>false];
                continue;
            }
            $pairIndex = null;
            for ($j = $i + 1; $j < $n; $j++) {
                if (isset($used[$j])) continue;
                $candidate = $rows[$j];
                if ($candidate['lecture_slot'] > $row['lecture_slot'] + 1) break;
                if ($candidate['lecture_slot'] === $row['lecture_slot'] + 1
                    && $candidate['subject_id'] === $row['subject_id']
                    && $candidate['faculty_id'] === $row['faculty_id']
                    && $candidate['lab_id'] === $row['lab_id']
                    && $candidate['type'] === $row['type']) {
                    $pairIndex = $j; break;
                }
            }
            if ($pairIndex === null) {
                // Never move a malformed/incomplete practical block.
                $lockedIds[$row['timetable_id']] = true;
                $reserve($occupancy, $row, $row['lecture_slot']);
                continue;
            }
            $used[$pairIndex] = true;
            $pair = $rows[$pairIndex];
            $units[] = ['rows'=>[$row,$pair], 'day'=>$row['day'], 'division_id'=>$row['division_id'], 'old_slot'=>$row['lecture_slot'], 'duration'=>2, 'locked'=>false];
        }
    }

    // Keep incomplete practical rows fixed and reserve their slot. All complete units are moved only within their original day.
    $availability = rr_availability($db);
    usort($units, static function($a,$b) {
        $dayOrder = ['Monday'=>1,'Tuesday'=>2,'Wednesday'=>3,'Thursday'=>4,'Friday'=>5,'Saturday'=>6,'Sunday'=>7];
        return (($dayOrder[$a['day']] ?? 99) <=> ($dayOrder[$b['day']] ?? 99))
            ?: ($a['old_slot'] <=> $b['old_slot'])
            ?: ($a['division_id'] <=> $b['division_id']);
    });
    $previousEnd = [];
    $plan = [];
    foreach ($units as $unit) {
        $day = $unit['day'];
        $division = (int)$unit['division_id'];
        $prevKey = $division . '|' . $day;
        $earliest = ($previousEnd[$prevKey] ?? 0) + 1;
        $maxStart = $maxSlots - (int)$unit['duration'] + 1;
        $row = $unit['rows'][0];
        $chosen = null;
        // First prefer a compact position at or before its old position; then allow later slots if necessary.
        $candidateSlots = [];
        for ($s = $earliest; $s <= min($maxStart, (int)$unit['old_slot']); $s++) $candidateSlots[] = $s;
        for ($s = max($earliest, (int)$unit['old_slot'] + 1); $s <= $maxStart; $s++) $candidateSlots[] = $s;
        foreach ($candidateSlots as $candidateStart) {
            $legal = true;
            for ($offset = 0; $offset < (int)$unit['duration']; $offset++) {
                $slot = $candidateStart + $offset;
                $cell = $occupancy[$day][$slot] ?? [];
                if (!empty($cell['division'][$division])
                    || (!empty($cell['faculty'][(int)$row['faculty_id']]))
                    || ((int)$row['classroom_id'] > 0 && !empty($cell['room'][(int)$row['classroom_id']]))
                    || ((int)$row['lab_id'] > 0 && !empty($cell['lab'][(int)$row['lab_id']]))) {
                    $legal = false; break;
                }
                $availabilityKey = (int)$row['faculty_id'] . '|' . strtolower($day) . '|' . $slot;
                if (isset($availability[$availabilityKey]) && $availability[$availabilityKey] === false) {
                    $legal = false; break;
                }
            }
            if ($legal) { $chosen = $candidateStart; break; }
        }
        if ($chosen === null) {
            throw new RuntimeException('Could not find a conflict-free arrangement for ' . count($selectedRows) . ' selected timetable row(s). No changes were saved. Try rearranging one division at a time or check resource availability.');
        }
        foreach ($unit['rows'] as $offset => $unitRow) {
            $targetSlot = $chosen + $offset;
            $plan[$unitRow['timetable_id']] = ['day'=>$day, 'lecture_slot'=>$targetSlot];
            $reserve($occupancy, $unitRow, $targetSlot);
        }
        $previousEnd[$prevKey] = $chosen + (int)$unit['duration'] - 1;
    }

    // Any incomplete practical row remains exactly where it was.
    foreach ($selectedRows as $row) {
        if (isset($lockedIds[$row['timetable_id']])) {
            $plan[$row['timetable_id']] = ['day'=>$row['day'], 'lecture_slot'=>$row['lecture_slot']];
        }
    }
    if (count($plan) !== count($selectedRows)) {
        throw new RuntimeException('Some timetable rows could not be included safely in the rearrangement. No changes were saved.');
    }

    $beforeOcc = [];
    foreach ($selectedRows as $row) $beforeOcc[$row['division_id'] . '|' . $row['day']][$row['lecture_slot']] = true;
    $afterOcc = [];
    foreach ($selectedRows as $row) {
        $target = $plan[$row['timetable_id']];
        $afterOcc[$row['division_id'] . '|' . $target['day']][$target['lecture_slot']] = true;
    }
    $countGaps = static function(array $groups): int {
        $gaps = 0;
        foreach ($groups as $slots) {
            if (!$slots) continue;
            $numbers = array_keys($slots);
            $min = min($numbers); $max = max($numbers);
            for ($s = $min; $s <= $max; $s++) if (!isset($slots[$s])) $gaps++;
        }
        return $gaps;
    };
    $moves = 0;
    foreach ($selectedRows as $row) {
        $target = $plan[$row['timetable_id']];
        if ($target['day'] !== $row['day'] || (int)$target['lecture_slot'] !== (int)$row['lecture_slot']) $moves++;
    }
    return [
        'plan'=>$plan, 'selected_rows'=>$selectedRows, 'moves'=>$moves,
        'gaps_before'=>$countGaps($beforeOcc), 'gaps_after'=>$countGaps($afterOcc),
        'division_ids'=>$divisionIds
    ];
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') rr_json(false, 'Invalid request method.');
$csrf = (string)($_POST['csrf_token'] ?? '');
if (empty($_SESSION['timetable_rearrange_csrf']) || !hash_equals($_SESSION['timetable_rearrange_csrf'], $csrf)) {
    rr_json(false, 'Security check failed. Refresh the timetable page and try again.');
}
$action = strtolower(trim((string)($_POST['action'] ?? 'preview')));

if ($action === 'undo') {
    $backupId = (int)($_POST['backup_id'] ?? 0);
    if ($backupId <= 0) rr_json(false, 'Invalid rearrangement backup.');
    if (!rr_table_exists($conn, 'timetable_rearrange_backups')) rr_json(false, 'No rearrangement backup table was found.');
    $stmt = mysqli_prepare($conn, "SELECT snapshot_json, is_restored FROM timetable_rearrange_backups WHERE backup_id=? LIMIT 1");
    mysqli_stmt_bind_param($stmt, 'i', $backupId);
    mysqli_stmt_execute($stmt);
    $backup = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    if (!$backup || (int)$backup['is_restored'] === 1) rr_json(false, 'This backup is missing or has already been restored.');
    $snapshot = json_decode((string)$backup['snapshot_json'], true);
    if (!is_array($snapshot) || !$snapshot) rr_json(false, 'The backup data is invalid.');

    // Do not overwrite manual edits made after the rearrangement.
    $checkStmt = mysqli_prepare($conn, "SELECT day, lecture_slot FROM timetable WHERE timetable_id=? LIMIT 1");
    foreach ($snapshot as $item) {
        $checkId = (int)$item['timetable_id'];
        mysqli_stmt_bind_param($checkStmt, 'i', $checkId);
        mysqli_stmt_execute($checkStmt);
        $current = mysqli_fetch_assoc(mysqli_stmt_get_result($checkStmt));
        if (!$current
            || (string)$current['day'] !== (string)$item['new_day']
            || (int)$current['lecture_slot'] !== (int)$item['new_slot']) {
            mysqli_stmt_close($checkStmt);
            rr_json(false, 'Undo was stopped because one or more timetable entries changed after rearrangement. This protects your newer edits.');
        }
    }
    mysqli_stmt_close($checkStmt);

    mysqli_begin_transaction($conn);
    try {
        $ids = array_map(static fn($x) => (int)$x['timetable_id'], $snapshot);
        $idList = implode(',', $ids);
        $temp = mysqli_query($conn, "UPDATE timetable SET lecture_slot = lecture_slot + 20000 WHERE timetable_id IN ($idList)");
        if (!$temp) throw new RuntimeException(mysqli_error($conn));
        $restore = mysqli_prepare($conn, "UPDATE timetable SET day=?, lecture_slot=? WHERE timetable_id=?");
        foreach ($snapshot as $item) {
            $day = (string)$item['old_day']; $slot = (int)$item['old_slot']; $id = (int)$item['timetable_id'];
            mysqli_stmt_bind_param($restore, 'sii', $day, $slot, $id);
            if (!mysqli_stmt_execute($restore)) throw new RuntimeException(mysqli_stmt_error($restore));
        }
        mysqli_stmt_close($restore);
        $mark = mysqli_prepare($conn, "UPDATE timetable_rearrange_backups SET is_restored=1 WHERE backup_id=?");
        mysqli_stmt_bind_param($mark, 'i', $backupId);
        mysqli_stmt_execute($mark);
        mysqli_stmt_close($mark);
        mysqli_commit($conn);
        rr_json(true, 'Previous timetable restored successfully.');
    } catch (Throwable $e) {
        mysqli_rollback($conn);
        rr_json(false, 'Undo failed: ' . $e->getMessage());
    }
}

try {
    $result = rr_compute_plan($conn, $_POST);
    if ($action === 'preview') {
        rr_json(true, $result['moves'] ? 'A safe compact arrangement is available.' : 'No safe rearrangement is needed.', [
            'moves'=>$result['moves'], 'gaps_before'=>$result['gaps_before'], 'gaps_after'=>$result['gaps_after']
        ]);
    }
    if ($action !== 'apply') rr_json(false, 'Unknown rearrangement action.');
    if ($result['moves'] <= 0) rr_json(true, 'The timetable is already compact under the current constraints.', ['backup_id'=>0, 'moves'=>0]);

    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS timetable_rearrange_backups (
        backup_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        snapshot_json LONGTEXT NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        is_restored TINYINT(1) NOT NULL DEFAULT 0
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $snapshot = [];
    foreach ($result['selected_rows'] as $row) {
        $id = (int)$row['timetable_id'];
        $snapshot[] = [
            'timetable_id'=>$id,
            'old_day'=>(string)$row['day'],
            'old_slot'=>(int)$row['lecture_slot'],
            'new_day'=>(string)$result['plan'][$id]['day'],
            'new_slot'=>(int)$result['plan'][$id]['lecture_slot']
        ];
    }
    $snapshotJson = json_encode($snapshot, JSON_UNESCAPED_UNICODE);
    mysqli_begin_transaction($conn);
    try {
        $backupStmt = mysqli_prepare($conn, "INSERT INTO timetable_rearrange_backups (snapshot_json) VALUES (?)");
        mysqli_stmt_bind_param($backupStmt, 's', $snapshotJson);
        if (!mysqli_stmt_execute($backupStmt)) throw new RuntimeException(mysqli_stmt_error($backupStmt));
        $backupId = (int)mysqli_insert_id($conn);
        mysqli_stmt_close($backupStmt);

        $ids = array_map(static fn($x) => (int)$x['timetable_id'], $snapshot);
        $idList = implode(',', $ids);
        if (!mysqli_query($conn, "UPDATE timetable SET lecture_slot = lecture_slot + 10000 WHERE timetable_id IN ($idList)")) {
            throw new RuntimeException(mysqli_error($conn));
        }
        $update = mysqli_prepare($conn, "UPDATE timetable SET day=?, lecture_slot=? WHERE timetable_id=?");
        foreach ($snapshot as $item) {
            $day = (string)$item['new_day']; $slot = (int)$item['new_slot']; $id = (int)$item['timetable_id'];
            mysqli_stmt_bind_param($update, 'sii', $day, $slot, $id);
            if (!mysqli_stmt_execute($update)) throw new RuntimeException(mysqli_stmt_error($update));
        }
        mysqli_stmt_close($update);
        mysqli_commit($conn);
        rr_json(true, 'Timetable rearranged successfully. You can use Undo to restore the previous arrangement.', [
            'backup_id'=>$backupId, 'moves'=>$result['moves'],
            'gaps_before'=>$result['gaps_before'], 'gaps_after'=>$result['gaps_after']
        ]);
    } catch (Throwable $e) {
        mysqli_rollback($conn);
        rr_json(false, 'Rearrangement was not saved: ' . $e->getMessage());
    }
} catch (Throwable $e) {
    rr_json(false, $e->getMessage());
}
