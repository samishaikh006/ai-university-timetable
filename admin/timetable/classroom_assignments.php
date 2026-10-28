<?php
require_once __DIR__ . '/../../config/database.php';
if (session_status() === PHP_SESSION_NONE) session_start();
error_reporting(E_ALL);
ini_set('display_errors', '1');

if (empty($_SESSION['room_assignment_csrf'])) {
    $_SESSION['room_assignment_csrf'] = bin2hex(random_bytes(32));
}
$message = '';
$messageType = 'success';

function h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function tableExists(mysqli $conn, string $table): bool {
    $safe = mysqli_real_escape_string($conn, $table);
    $r = mysqli_query($conn, "SHOW TABLES LIKE '{$safe}'");
    return $r && mysqli_num_rows($r) > 0;
}
function columnExists(mysqli $conn, string $table, string $column): bool {
    $table = str_replace('`', '', $table);
    $column = mysqli_real_escape_string($conn, $column);
    $r = mysqli_query($conn, "SHOW COLUMNS FROM `{$table}` LIKE '{$column}'");
    return $r && mysqli_num_rows($r) > 0;
}

if (!tableExists($conn, 'division_classroom_assignments')) {
    $create = "CREATE TABLE division_classroom_assignments (
        assignment_id INT AUTO_INCREMENT PRIMARY KEY,
        division_id INT NOT NULL,
        classroom_id INT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_division_fixed_room (division_id),
        INDEX idx_assignment_classroom (classroom_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    if (!mysqli_query($conn, $create)) {
        die('Could not create room assignment table: ' . h(mysqli_error($conn)));
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals((string)$_SESSION['room_assignment_csrf'], $postedToken)) {
        $message = 'Security token expired. Refresh and try again.';
        $messageType = 'danger';
    } else {
        $divisionId = (int)($_POST['division_id'] ?? 0);
        $classroomId = (int)($_POST['classroom_id'] ?? 0);
        $remove = isset($_POST['remove_assignment']);

        $divisionStmt = mysqli_prepare($conn, "SELECT division_id, department_id FROM divisions WHERE division_id = ? AND status = 'Active' LIMIT 1");
        mysqli_stmt_bind_param($divisionStmt, 'i', $divisionId);
        mysqli_stmt_execute($divisionStmt);
        $divisionRes = mysqli_stmt_get_result($divisionStmt);
        $division = $divisionRes ? mysqli_fetch_assoc($divisionRes) : null;
        mysqli_stmt_close($divisionStmt);

        if (!$division) {
            $message = 'Please select a valid active division.';
            $messageType = 'danger';
        } elseif ($remove) {
            $stmt = mysqli_prepare($conn, "DELETE FROM division_classroom_assignments WHERE division_id = ?");
            mysqli_stmt_bind_param($stmt, 'i', $divisionId);
            $ok = mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
            $message = $ok ? 'Fixed room removed. This division will use automatic room selection again.' : 'Could not remove room assignment.';
            $messageType = $ok ? 'success' : 'danger';
        } else {
            $roomStmt = mysqli_prepare($conn, "SELECT room_id FROM classrooms WHERE room_id = ? AND status = 'Active' LIMIT 1");
            mysqli_stmt_bind_param($roomStmt, 'i', $classroomId);
            mysqli_stmt_execute($roomStmt);
            $roomRes = mysqli_stmt_get_result($roomStmt);
            $room = $roomRes ? mysqli_fetch_assoc($roomRes) : null;
            mysqli_stmt_close($roomStmt);

            if (!$room) {
                $message = 'Please select a valid active classroom.';
                $messageType = 'danger';
            } else {
                $existingStmt = mysqli_prepare($conn, "SELECT assignment_id FROM division_classroom_assignments WHERE division_id = ? LIMIT 1");
                mysqli_stmt_bind_param($existingStmt, 'i', $divisionId);
                mysqli_stmt_execute($existingStmt);
                $existingRes = mysqli_stmt_get_result($existingStmt);
                $existing = $existingRes ? mysqli_fetch_assoc($existingRes) : null;
                mysqli_stmt_close($existingStmt);

                $hasDepartment = columnExists($conn, 'division_classroom_assignments', 'department_id');
                $hasStatus = columnExists($conn, 'division_classroom_assignments', 'status');
                if ($existing) {
                    $sets = ['classroom_id = ?'];
                    $types = 'i';
                    $params = [$classroomId];
                    if ($hasDepartment) { $sets[] = 'department_id = ?'; $types .= 'i'; $params[] = (int)$division['department_id']; }
                    if ($hasStatus) { $sets[] = "status = 'Active'"; }
                    $types .= 'i'; $params[] = $divisionId;
                    $sql = 'UPDATE division_classroom_assignments SET ' . implode(', ', $sets) . ' WHERE division_id = ?';
                    $stmt = mysqli_prepare($conn, $sql);
                    mysqli_stmt_bind_param($stmt, $types, ...$params);
                    $ok = mysqli_stmt_execute($stmt);
                    $error = mysqli_stmt_error($stmt);
                    mysqli_stmt_close($stmt);
                } else {
                    $cols = ['division_id', 'classroom_id'];
                    $marks = ['?', '?'];
                    $types = 'ii';
                    $params = [$divisionId, $classroomId];
                    if ($hasDepartment) { $cols[] = 'department_id'; $marks[] = '?'; $types .= 'i'; $params[] = (int)$division['department_id']; }
                    if ($hasStatus) { $cols[] = 'status'; $marks[] = "'Active'"; }
                    $sql = 'INSERT INTO division_classroom_assignments (' . implode(',', $cols) . ') VALUES (' . implode(',', $marks) . ')';
                    $stmt = mysqli_prepare($conn, $sql);
                    mysqli_stmt_bind_param($stmt, $types, ...$params);
                    $ok = mysqli_stmt_execute($stmt);
                    $error = mysqli_stmt_error($stmt);
                    mysqli_stmt_close($stmt);
                }
                $message = $ok ? 'Fixed classroom saved. Theory sessions for this division will use the selected room after the timetable is generated again.' : ('Could not save room assignment: ' . $error);
                $messageType = $ok ? 'success' : 'danger';
            }
        }
    }
}

$divisions = [];
$divRes = mysqli_query($conn, "SELECT d.division_id, d.division_name, d.year_level, d.course_type, d.semester_id, d.department_id, dep.department_name FROM divisions d JOIN departments dep ON dep.department_id = d.department_id WHERE d.status = 'Active' ORDER BY d.semester_id, d.department_id, d.division_id");
while ($divRes && ($r = mysqli_fetch_assoc($divRes))) $divisions[] = $r;

$classrooms = [];
$roomRes = mysqli_query($conn, "SELECT room_id, room_no, room_name, capacity, room_type FROM classrooms WHERE status = 'Active' ORDER BY room_no");
while ($roomRes && ($r = mysqli_fetch_assoc($roomRes))) $classrooms[] = $r;

$assignments = [];
$hasStatus = columnExists($conn, 'division_classroom_assignments', 'status');
$assignSql = "SELECT dca.division_id, dca.classroom_id, c.room_no, c.room_name FROM division_classroom_assignments dca JOIN classrooms c ON c.room_id = dca.classroom_id";
if ($hasStatus) $assignSql .= " WHERE dca.status = 'Active'";
$assignRes = mysqli_query($conn, $assignSql);
while ($assignRes && ($r = mysqli_fetch_assoc($assignRes))) $assignments[(int)$r['division_id']] = $r;
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Fixed Classroom Assignment | AI Timetable</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<style>
body{background:#f4f7fb;color:#172b4d}.page{max-width:1150px;margin:28px auto;padding:0 16px}.hero{background:linear-gradient(110deg,#2563eb,#7138ee);color:#fff;border-radius:16px;padding:24px 28px;margin-bottom:22px}.card{border:0;border-radius:14px;box-shadow:0 6px 24px #17335a0c}.table thead th{background:#172b4d;color:white;white-space:nowrap}.small-muted{color:#64748b;font-size:.9rem}.badge-fixed{background:#dcfce7;color:#166534}.badge-auto{background:#e2e8f0;color:#475569}
</style></head>
<body><main class="page">
<div class="hero"><h2 class="fw-bold mb-2">Fixed Classroom Assignment</h2><div>Set a separate default theory room for each division (FYCS, FYIT, SYCS, SYIT, TYCS, TYIT, etc.). Practical sessions will continue to use their configured labs.</div></div>
<?php if ($message): ?><div class="alert alert-<?= h($messageType) ?>"><?= h($message) ?></div><?php endif; ?>
<div class="card mb-4"><div class="card-body p-4"><h5 class="fw-bold mb-1">Assign a room to a division</h5><p class="small-muted mb-4">The fixed room applies to theory lectures only. If two divisions are assigned the same room at overlapping times, the generator will still prevent the room conflict.</p>
<form method="post" class="row g-3 align-items-end"><input type="hidden" name="csrf_token" value="<?= h($_SESSION['room_assignment_csrf']) ?>">
<div class="col-md-5"><label class="form-label fw-semibold">Department / Division</label><select class="form-select" name="division_id" required><option value="">Select division</option><?php foreach ($divisions as $d): ?><option value="<?= (int)$d['division_id'] ?>"><?= h($d['department_name']) ?> — <?= h($d['division_name']) ?> (Sem <?= (int)$d['semester_id'] ?>)</option><?php endforeach; ?></select></div>
<div class="col-md-5"><label class="form-label fw-semibold">Fixed Classroom / Room No.</label><select class="form-select" name="classroom_id" required><option value="">Select room</option><?php foreach ($classrooms as $c): ?><option value="<?= (int)$c['room_id'] ?>"><?= h($c['room_no']) ?><?= $c['room_name'] ? ' — '.h($c['room_name']) : '' ?><?= $c['capacity'] !== null ? ' (Capacity '.(int)$c['capacity'].')' : '' ?></option><?php endforeach; ?></select></div>
<div class="col-md-2 d-grid"><button class="btn btn-primary" type="submit">Save Room</button></div></form>
<?php if (!$classrooms): ?><div class="alert alert-warning mt-3 mb-0">No active classrooms found. Add/activate classrooms first.</div><?php endif; ?></div></div>
<div class="card"><div class="card-body p-0"><div class="p-4 pb-2"><h5 class="fw-bold mb-1">Current room assignments</h5><p class="small-muted">Choose a different room above and save to replace an assignment.</p></div><div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead><tr><th>Department</th><th>Division</th><th>Semester</th><th>Assigned Room</th><th>Status</th><th>Action</th></tr></thead><tbody>
<?php foreach ($divisions as $d): $id=(int)$d['division_id']; $a=$assignments[$id]??null; ?><tr><td><?= h($d['department_name']) ?></td><td class="fw-semibold"><?= h($d['division_name']) ?></td><td><?= (int)$d['semester_id'] ?></td><td><?= $a ? '<strong>'.h($a['room_no']).'</strong>'.($a['room_name'] ? ' — '.h($a['room_name']) : '') : '<span class="text-muted">Automatic (generator chooses)</span>' ?></td><td><span class="badge <?= $a?'badge-fixed':'badge-auto' ?>"><?= $a?'Fixed':'Automatic' ?></span></td><td><?php if ($a): ?><form method="post" class="m-0" onsubmit="return confirm('Remove fixed room for <?= h($d['division_name']) ?>?')"><input type="hidden" name="csrf_token" value="<?= h($_SESSION['room_assignment_csrf']) ?>"><input type="hidden" name="division_id" value="<?= $id ?>"><input type="hidden" name="remove_assignment" value="1"><button class="btn btn-sm btn-outline-danger">Remove</button></form><?php else: ?><span class="text-muted">—</span><?php endif; ?></td></tr><?php endforeach; ?>
<?php if (!$divisions): ?><tr><td colspan="6" class="text-center p-4">No active divisions found.</td></tr><?php endif; ?></tbody></table></div></div></div>
<div class="small-muted mt-3">After changing room assignments, generate the timetable again for the changes to appear. This page does not alter already-saved timetable rows.</div>
</main></body></html>
