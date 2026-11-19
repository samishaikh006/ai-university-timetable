<?php
/**
 * Faculty availability manager.
 * Uses the EXISTING faculty_availability table consumed by the GA processor.
 * Included through dashboard.php?page=faculty_availability.
 */
if (!isset($conn) || !($conn instanceof mysqli)) {
    require_once __DIR__ . '/../../config/database.php';
}

$faDays = ['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'];
$faMessage = '';
$faError = '';

function faColumnExists(mysqli $conn, string $table, string $column): bool {
    $table = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
    $column = preg_replace('/[^a-zA-Z0-9_]/', '', $column);
    $q = mysqli_query($conn, "SHOW COLUMNS FROM `$table` LIKE '" . mysqli_real_escape_string($conn, $column) . "'");
    return $q && mysqli_num_rows($q) > 0;
}
function faFindColumn(mysqli $conn, string $table, array $candidates): ?string {
    foreach ($candidates as $candidate) if (faColumnExists($conn, $table, $candidate)) return $candidate;
    return null;
}
function faTimeToMinutes(string $time): int {
    [$h, $m] = array_map('intval', explode(':', substr($time, 0, 5)));
    return ($h * 60) + $m;
}

$facultyIdCol = faFindColumn($conn, 'faculty', ['faculty_id','id']);
$facultyNameCol = faFindColumn($conn, 'faculty', ['faculty_name','name','full_name','teacher_name']);
$avFacultyCol = faFindColumn($conn, 'faculty_availability', ['faculty_id']);
$avDayCol = faFindColumn($conn, 'faculty_availability', ['day']);
$avSlotCol = faFindColumn($conn, 'faculty_availability', ['lecture_slot','slot','period','slot_number']);
$avValueCol = faFindColumn($conn, 'faculty_availability', ['available','is_available','status']);

if (!$facultyIdCol || !$facultyNameCol) {
    $faError = 'Could not detect the faculty ID/name columns.';
} elseif (!$avFacultyCol || !$avDayCol || !$avSlotCol || !$avValueCol) {
    $faError = 'The existing faculty_availability table is missing required columns.';
}

$settings = null;
if (!$faError) {
    $settingsResult = mysqli_query($conn, "SELECT * FROM timetable_settings ORDER BY setting_id DESC LIMIT 1");
    if (!$settingsResult || mysqli_num_rows($settingsResult) === 0) {
        $faError = 'Please configure Timetable Settings first.';
    } else {
        $settings = mysqli_fetch_assoc($settingsResult);
    }
}

/* Build slot numbers exactly like the AI generator: college hours, duration and lunch. */
$faSlots = [];
if (!$faError && $settings) {
    $start = strtotime((string)($settings['college_start'] ?? '07:30:00'));
    $end = strtotime((string)($settings['college_end'] ?? '13:00:00'));
    $duration = max(1, (int)($settings['lecture_duration'] ?? 60));
    $maxSlots = max(1, min(12, (int)($settings['lectures_per_day'] ?? 6)));
    $lunchStart = !empty($settings['lunch_start']) ? strtotime((string)$settings['lunch_start']) : false;
    $lunchEnd = !empty($settings['lunch_end']) ? strtotime((string)$settings['lunch_end']) : false;

    if ($start === false || $end === false || $end <= $start) {
        $faError = 'Invalid college start/end time in Timetable Settings.';
    } else {
        $current = $start;
        $slotNo = 1;
        while ($current < $end && $slotNo <= $maxSlots) {
            if ($lunchStart !== false && $lunchEnd !== false && $current >= $lunchStart && $current < $lunchEnd) {
                $current = $lunchEnd;
                continue;
            }
            $next = $current + ($duration * 60);
            if ($lunchStart !== false && $lunchEnd !== false && $current < $lunchStart && $next > $lunchStart) {
                $current = $lunchEnd;
                continue;
            }
            if ($next > $end) break;
            $faSlots[$slotNo] = [
                'start' => date('H:i', $current),
                'end' => date('H:i', $next),
                'label' => date('h:i A', $current) . ' – ' . date('h:i A', $next)
            ];
            $current = $next;
            $slotNo++;
        }
        if (!$faSlots) $faError = 'No complete lecture slots could be generated from Timetable Settings.';
    }
}

$faculty = [];
if (!$faError) {
    $res = mysqli_query($conn, "SELECT `$facultyIdCol` AS faculty_id, `$facultyNameCol` AS faculty_name FROM faculty ORDER BY `$facultyNameCol`");
    if (!$res) $faError = 'Unable to load faculty: ' . mysqli_error($conn);
    else while ($row = mysqli_fetch_assoc($res)) $faculty[] = $row;
}
$selectedFacultyId = (int)($_POST['faculty_id'] ?? $_GET['faculty_id'] ?? ($faculty[0]['faculty_id'] ?? 0));

/* Save all day/slot combinations for this faculty. Unchecked days and out-of-window slots
   are explicitly stored as No, so the GA never interprets them as unrestricted. */
if (!$faError && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_faculty_timing'])) {
    if ($selectedFacultyId <= 0) {
        $faError = 'Please select a faculty member.';
    } else {
        $fromInput = $_POST['from'] ?? [];
        $toInput = $_POST['to'] ?? [];
        $enabledInput = $_POST['enabled'] ?? [];
        $prepared = [];
        foreach ($faDays as $day) {
            $enabled = isset($enabledInput[$day]);
            $from = trim((string)($fromInput[$day] ?? ''));
            $to = trim((string)($toInput[$day] ?? ''));
            if ($enabled) {
                if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $from) ||
                    !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $to) ||
                    faTimeToMinutes($to) <= faTimeToMinutes($from)) {
                    $faError = "Invalid time range for $day. End time must be later than start time.";
                    break;
                }
            }
            foreach ($faSlots as $slotNo => $slot) {
                $fits = $enabled
                    && faTimeToMinutes($slot['start']) >= faTimeToMinutes($from)
                    && faTimeToMinutes($slot['end']) <= faTimeToMinutes($to);
                $prepared[] = [$day, (int)$slotNo, $fits ? 'Yes' : 'No'];
            }
        }

        if (!$faError) {
            mysqli_begin_transaction($conn);
            try {
                $del = mysqli_prepare($conn, "DELETE FROM faculty_availability WHERE `$avFacultyCol` = ?");
                if (!$del) throw new Exception(mysqli_error($conn));
                mysqli_stmt_bind_param($del, 'i', $selectedFacultyId);
                if (!mysqli_stmt_execute($del)) throw new Exception(mysqli_stmt_error($del));
                mysqli_stmt_close($del);

                $insert = mysqli_prepare($conn, "INSERT INTO faculty_availability (`$avFacultyCol`, `$avDayCol`, `$avSlotCol`, `$avValueCol`) VALUES (?, ?, ?, ?)");
                if (!$insert) throw new Exception(mysqli_error($conn));
                foreach ($prepared as $item) {
                    [$day, $slotNo, $availableValue] = $item;
                    mysqli_stmt_bind_param($insert, 'isis', $selectedFacultyId, $day, $slotNo, $availableValue);
                    if (!mysqli_stmt_execute($insert)) throw new Exception(mysqli_stmt_error($insert));
                }
                mysqli_stmt_close($insert);
                mysqli_commit($conn);
                $faMessage = 'Faculty availability saved and verified in the existing faculty_availability table.';
            } catch (Throwable $e) {
                mysqli_rollback($conn);
                $faError = 'Save failed: ' . $e->getMessage();
            }
        }
    }
}

/* Reload stored rows after save/load to confirm persistence. */
$stored = [];
if (!$faError && $selectedFacultyId > 0) {
    $stmt = mysqli_prepare($conn, "SELECT `$avDayCol` AS day_name, `$avSlotCol` AS slot_no, `$avValueCol` AS available_value FROM faculty_availability WHERE `$avFacultyCol` = ?");
    if (!$stmt) $faError = 'Unable to reload saved availability: ' . mysqli_error($conn);
    else {
        mysqli_stmt_bind_param($stmt, 'i', $selectedFacultyId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        while ($res && ($row = mysqli_fetch_assoc($res))) {
            $stored[$row['day_name']][(int)$row['slot_no']] = in_array(strtolower(trim((string)$row['available_value'])), ['1','yes','true','available','active'], true);
        }
        mysqli_stmt_close($stmt);
    }
}
?>
<div class="container-fluid py-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
        <div>
            <h2 class="mb-1">Faculty Availability & Timing</h2>
            <p class="text-muted mb-0">Set a faculty member's available hours. Timings are converted into the AI generator's lecture slots.</p>
        </div>
        <span class="badge bg-primary p-2">AI Scheduling Constraint</span>
    </div>

    <?php if ($faMessage): ?><div class="alert alert-success"><?= htmlspecialchars($faMessage, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
    <?php if ($faError): ?><div class="alert alert-danger"><?= htmlspecialchars($faError, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>

    <?php if (!$faError): ?>
    <div class="card border-0 shadow-sm">
        <div class="card-body p-3 p-md-4">
            <form method="get" action="dashboard.php" class="row g-2 align-items-end mb-3">
                <input type="hidden" name="page" value="faculty_availability">
                <div class="col-md-8">
                    <label class="form-label fw-semibold" for="faFaculty">Select Faculty</label>
                    <select class="form-select" id="faFaculty" name="faculty_id" required>
                        <?php foreach ($faculty as $person): ?>
                            <option value="<?= (int)$person['faculty_id'] ?>" <?= $selectedFacultyId === (int)$person['faculty_id'] ? 'selected' : '' ?>><?= htmlspecialchars($person['faculty_name'], ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4"><button class="btn btn-outline-primary w-100" type="submit">Load Faculty</button></div>
            </form>

            <?php if (!$faculty): ?>
                <div class="alert alert-warning mb-0">No faculty members found. Add faculty first.</div>
            <?php else: ?>
            <form method="post" action="dashboard.php?page=faculty_availability">
                <input type="hidden" name="faculty_id" value="<?= $selectedFacultyId ?>">
                <div class="rounded border p-3 mb-3 bg-light">
                    <div class="fw-semibold mb-2">Quick Apply</div>
                    <div class="row g-2 align-items-end">
                        <div class="col-sm-4">
                            <label class="form-label" for="faDefaultFrom">Default From</label>
                            <input class="form-control" type="time" id="faDefaultFrom" value="07:30">
                        </div>
                        <div class="col-sm-4">
                            <label class="form-label" for="faDefaultTo">Default To</label>
                            <input class="form-control" type="time" id="faDefaultTo" value="12:00">
                        </div>
                        <div class="col-sm-4">
                            <button class="btn btn-secondary w-100" type="button" id="faApply">Apply to checked days</button>
                        </div>
                    </div>
                    <small class="text-muted">Select working days below, set the default timing once, then apply it to all selected days.</small>
                </div>

                <div class="table-responsive">
                    <table class="table table-bordered align-middle">
                        <thead class="table-dark"><tr><th>Day</th><th>Available</th><th>From</th><th>To</th><th>Generated slots</th></tr></thead>
                        <tbody>
                        <?php foreach ($faDays as $day):
                            $hasRows = isset($stored[$day]);
                            $isEnabled = $hasRows && count(array_filter($stored[$day])) > 0;
                            $fromValue = '07:30';
                            $toValue = '12:00';
                            if ($hasRows) {
                                $yesSlots = array_keys(array_filter($stored[$day]));
                                if ($yesSlots) {
                                    $first = min($yesSlots); $last = max($yesSlots);
                                    $fromValue = $faSlots[$first]['start'] ?? $fromValue;
                                    $toValue = $faSlots[$last]['end'] ?? $toValue;
                                }
                            }
                        ?>
                            <tr>
                                <td class="fw-semibold"><?= htmlspecialchars($day) ?></td>
                                <td><input class="form-check-input fa-enabled" type="checkbox" name="enabled[<?= $day ?>]" value="1" <?= $isEnabled ? 'checked' : '' ?> aria-label="Available on <?= $day ?>"></td>
                                <td><input class="form-control fa-from" type="time" name="from[<?= $day ?>]" value="<?= htmlspecialchars($fromValue) ?>"></td>
                                <td><input class="form-control fa-to" type="time" name="to[<?= $day ?>]" value="<?= htmlspecialchars($toValue) ?>"></td>
                                <td><small class="text-muted">
                                    <?php
                                    $labels = [];
                                    foreach (($stored[$day] ?? []) as $slotNo => $yes) if ($yes && isset($faSlots[$slotNo])) $labels[] = $faSlots[$slotNo]['label'];
                                    echo $labels ? htmlspecialchars(implode(', ', $labels)) : 'No saved slots';
                                    ?>
                                </small></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="alert alert-info py-2">
                    <strong>Current timetable slots:</strong>
                    <?= htmlspecialchars(implode(' | ', array_map(fn($s) => $s['label'], $faSlots)), ENT_QUOTES, 'UTF-8') ?>
                    <br><small>A slot is available only when the complete lecture fits inside the selected time range. Unchecked days are saved as unavailable.</small>
                </div>
                <button class="btn btn-primary" type="submit" name="save_faculty_timing" value="1">Save Faculty Availability</button>
            </form>
            <script>
            document.getElementById('faApply')?.addEventListener('click', function () {
                const from = document.getElementById('faDefaultFrom').value;
                const to = document.getElementById('faDefaultTo').value;
                document.querySelectorAll('tbody tr').forEach(row => {
                    const check = row.querySelector('.fa-enabled');
                    if (check && check.checked) {
                        row.querySelector('.fa-from').value = from;
                        row.querySelector('.fa-to').value = to;
                    }
                });
            });
            </script>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
</div>
