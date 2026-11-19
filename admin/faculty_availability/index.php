<?php
/**
 * Faculty daily timing management.
 * Included from dashboard.php; expects $conn to be an active mysqli connection.
 */
if (!isset($conn) || !($conn instanceof mysqli)) {
    require_once __DIR__ . '/../../config/database.php';
}

$days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
$message = '';
$error = '';

$createSql = "CREATE TABLE IF NOT EXISTS faculty_timing_availability (
    faculty_id INT NOT NULL,
    day VARCHAR(15) NOT NULL,
    available_from TIME NOT NULL,
    available_to TIME NOT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (faculty_id, day),
    INDEX idx_faculty_timing_day (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
if (!mysqli_query($conn, $createSql)) {
    $error = 'Unable to prepare faculty timing table: ' . mysqli_error($conn);
}

function facultyTimingColumn(mysqli $conn, string $table, array $candidates): ?string {
    $table = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
    $result = mysqli_query($conn, "SHOW COLUMNS FROM `$table`");
    if (!$result) return null;
    $existing = [];
    while ($row = mysqli_fetch_assoc($result)) $existing[] = $row['Field'];
    foreach ($candidates as $candidate) if (in_array($candidate, $existing, true)) return $candidate;
    return null;
}

$facultyIdColumn = facultyTimingColumn($conn, 'faculty', ['faculty_id', 'id']);
$facultyNameColumn = facultyTimingColumn($conn, 'faculty', ['faculty_name', 'name', 'full_name', 'teacher_name']);
if (!$facultyIdColumn || !$facultyNameColumn) {
    $error = $error ?: 'Faculty ID/name columns could not be detected in the faculty table.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$error && isset($_POST['save_faculty_timing'])) {
    $facultyId = (int)($_POST['faculty_id'] ?? 0);
    if ($facultyId <= 0) {
        $error = 'Please select a valid faculty member.';
    } else {
        $check = mysqli_prepare($conn, "SELECT `$facultyIdColumn` FROM faculty WHERE `$facultyIdColumn` = ? LIMIT 1");
        mysqli_stmt_bind_param($check, 'i', $facultyId);
        mysqli_stmt_execute($check);
        $found = mysqli_stmt_get_result($check);
        $facultyExists = $found && mysqli_num_rows($found) > 0;
        mysqli_stmt_close($check);

        if (!$facultyExists) {
            $error = 'Selected faculty member was not found.';
        } else {
            mysqli_begin_transaction($conn);
            try {
                $upsert = mysqli_prepare($conn, "INSERT INTO faculty_timing_availability (faculty_id, day, available_from, available_to)
                    VALUES (?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE available_from = VALUES(available_from), available_to = VALUES(available_to)");
                $delete = mysqli_prepare($conn, "DELETE FROM faculty_timing_availability WHERE faculty_id = ? AND day = ?");
                foreach ($days as $day) {
                    $enabled = isset($_POST['enabled'][$day]);
                    if (!$enabled) {
                        mysqli_stmt_bind_param($delete, 'is', $facultyId, $day);
                        if (!mysqli_stmt_execute($delete)) throw new Exception(mysqli_stmt_error($delete));
                        continue;
                    }
                    $from = trim((string)($_POST['from'][$day] ?? ''));
                    $to = trim((string)($_POST['to'][$day] ?? ''));
                    if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $from) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $to) || $to <= $from) {
                        throw new Exception("Invalid timing for $day. End time must be later than start time.");
                    }
                    $fromDb = $from . ':00';
                    $toDb = $to . ':00';
                    mysqli_stmt_bind_param($upsert, 'isss', $facultyId, $day, $fromDb, $toDb);
                    if (!mysqli_stmt_execute($upsert)) throw new Exception(mysqli_stmt_error($upsert));
                }
                mysqli_stmt_close($upsert);
                mysqli_stmt_close($delete);
                mysqli_commit($conn);
                $message = 'Faculty timings saved successfully. The AI generator will use these timings.';
            } catch (Throwable $e) {
                mysqli_rollback($conn);
                $error = $e->getMessage();
            }
        }
    }
}

$faculty = [];
if (!$error) {
    $facultyResult = mysqli_query($conn, "SELECT `$facultyIdColumn` AS faculty_id, `$facultyNameColumn` AS faculty_name FROM faculty ORDER BY `$facultyNameColumn`");
    while ($facultyResult && ($row = mysqli_fetch_assoc($facultyResult))) $faculty[] = $row;
}
$selectedFacultyId = (int)($_POST['faculty_id'] ?? $_GET['faculty_id'] ?? ($faculty[0]['faculty_id'] ?? 0));
$timings = [];
if ($selectedFacultyId > 0 && !$error) {
    $stmt = mysqli_prepare($conn, "SELECT day, available_from, available_to FROM faculty_timing_availability WHERE faculty_id = ?");
    mysqli_stmt_bind_param($stmt, 'i', $selectedFacultyId);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    while ($result && ($row = mysqli_fetch_assoc($result))) $timings[$row['day']] = $row;
    mysqli_stmt_close($stmt);
}
?>
<div class="container-fluid py-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
        <div>
            <h2 class="mb-1">Faculty Availability & Timing</h2>
            <p class="text-muted mb-0">Set the hours during which each faculty member can take lectures.</p>
        </div>
        <span class="badge bg-primary p-2">AI Scheduling Constraint</span>
    </div>

    <?php if ($message): ?><div class="alert alert-success"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-danger"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>

    <?php if (!$error): ?>
    <div class="card border-0 shadow-sm">
        <div class="card-body p-4">
            <form method="get" action="dashboard.php" class="row g-3 align-items-end mb-4">
                <input type="hidden" name="page" value="faculty_availability">
                <div class="col-md-7">
                    <label class="form-label fw-semibold" for="facultyPicker">Select Faculty</label>
                    <select class="form-select" id="facultyPicker" name="faculty_id" required>
                        <?php foreach ($faculty as $person): ?>
                            <option value="<?= (int)$person['faculty_id'] ?>" <?= $selectedFacultyId === (int)$person['faculty_id'] ? 'selected' : '' ?>><?= htmlspecialchars($person['faculty_name'], ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3"><button class="btn btn-outline-primary w-100" type="submit">Load Faculty</button></div>
            </form>

            <?php if (!$faculty): ?>
                <div class="alert alert-warning mb-0">No faculty members found. Add faculty first.</div>
            <?php else: ?>
            <form method="post" action="dashboard.php?page=faculty_availability">
                <input type="hidden" name="faculty_id" value="<?= $selectedFacultyId ?>">
                <div class="table-responsive">
                    <table class="table table-bordered align-middle">
                        <thead class="table-light"><tr><th>Working Day</th><th>Available?</th><th>From</th><th>To</th></tr></thead>
                        <tbody>
                        <?php foreach ($days as $day): $row = $timings[$day] ?? null; ?>
                            <tr>
                                <td class="fw-semibold"><?= $day ?></td>
                                <td><input class="form-check-input" type="checkbox" name="enabled[<?= $day ?>]" value="1" <?= $row ? 'checked' : '' ?> aria-label="Available on <?= $day ?>"></td>
                                <td><input class="form-control" type="time" name="from[<?= $day ?>]" value="<?= $row ? htmlspecialchars(substr($row['available_from'], 0, 5), ENT_QUOTES, 'UTF-8') : '07:30' ?>"></td>
                                <td><input class="form-control" type="time" name="to[<?= $day ?>]" value="<?= $row ? htmlspecialchars(substr($row['available_to'], 0, 5), ENT_QUOTES, 'UTF-8') : '13:30' ?>"></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="alert alert-info">
                    <strong>Example:</strong> Set Alok Singh from <strong>07:30</strong> to <strong>12:00</strong>.
                    Unchecked days are treated as unavailable once this faculty member has timing records.
                    Slots are allowed only when the complete lecture period fits inside the selected time range.
                </div>
                <button class="btn btn-primary" type="submit" name="save_faculty_timing" value="1">Save Faculty Timings</button>
            </form>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
</div>
