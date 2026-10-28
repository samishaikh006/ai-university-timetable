<?php
/**
 * Fixed Classroom Assignment
 * Assign one permanent/default classroom to each active division.
 */
require_once __DIR__ . '/../../config/database.php';

mysqli_query($conn, "
    CREATE TABLE IF NOT EXISTS division_classroom_assignments (
        assignment_id INT AUTO_INCREMENT PRIMARY KEY,
        division_id INT NOT NULL,
        classroom_id INT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_division_fixed_room (division_id),
        KEY idx_assignment_classroom (classroom_id),
        CONSTRAINT fk_dca_division FOREIGN KEY (division_id) REFERENCES divisions(division_id) ON DELETE CASCADE ON UPDATE CASCADE,
        CONSTRAINT fk_dca_classroom FOREIGN KEY (classroom_id) REFERENCES classrooms(room_id) ON DELETE CASCADE ON UPDATE CASCADE
    )");

function ca_h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

$selectedDepartment = (int)($_POST['department_id'] ?? $_GET['department_id'] ?? 0);
$message = '';
$messageType = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_assignments'])) {
    $assignments = $_POST['room_for_division'] ?? [];
    $saved = 0;

    mysqli_begin_transaction($conn);
    try {
        $upsert = mysqli_prepare($conn, "
            INSERT INTO division_classroom_assignments (division_id, classroom_id)
            VALUES (?, ?)
            ON DUPLICATE KEY UPDATE classroom_id = VALUES(classroom_id)
        ");
        $delete = mysqli_prepare($conn, "DELETE FROM division_classroom_assignments WHERE division_id = ?");

        if (!$upsert || !$delete) throw new Exception(mysqli_error($conn));

        foreach ($assignments as $divisionId => $classroomId) {
            $divisionId = (int)$divisionId;
            $classroomId = (int)$classroomId;
            if ($divisionId <= 0) continue;

            if ($classroomId > 0) {
                mysqli_stmt_bind_param($upsert, 'ii', $divisionId, $classroomId);
                if (!mysqli_stmt_execute($upsert)) throw new Exception(mysqli_stmt_error($upsert));
                $saved++;
            } else {
                mysqli_stmt_bind_param($delete, 'i', $divisionId);
                if (!mysqli_stmt_execute($delete)) throw new Exception(mysqli_stmt_error($delete));
            }
        }

        mysqli_stmt_close($upsert);
        mysqli_stmt_close($delete);
        mysqli_commit($conn);
        $message = $saved . ' fixed classroom assignment(s) saved successfully.';
    } catch (Throwable $e) {
        mysqli_rollback($conn);
        $message = 'Could not save classroom assignments: ' . $e->getMessage();
        $messageType = 'danger';
    }
}

$departments = [];
$res = mysqli_query($conn, "SELECT department_id, department_name FROM departments ORDER BY department_name");
while ($res && ($row = mysqli_fetch_assoc($res))) $departments[] = $row;

$classrooms = [];
$res = mysqli_query($conn, "SELECT room_id, room_no, room_name, capacity FROM classrooms WHERE status='Active' ORDER BY room_no");
while ($res && ($row = mysqli_fetch_assoc($res))) $classrooms[] = $row;

$divisions = [];
$sql = "
    SELECT d.division_id, d.division_name, d.department_id, d.semester_id,
           d.year_level, s.semester_number,
           c.room_id AS fixed_room_id, c.room_no AS fixed_room_no, c.room_name AS fixed_room_name
    FROM divisions d
    INNER JOIN semesters s ON s.semester_id = d.semester_id
    LEFT JOIN division_classroom_assignments a ON a.division_id = d.division_id
    LEFT JOIN classrooms c ON c.room_id = a.classroom_id AND c.status='Active'
    WHERE d.status='Active'
";
if ($selectedDepartment > 0) $sql .= " AND d.department_id=" . $selectedDepartment;
$sql .= " ORDER BY d.department_id, s.semester_number, d.division_name";
$res = mysqli_query($conn, $sql);
while ($res && ($row = mysqli_fetch_assoc($res))) $divisions[] = $row;
?>

<style>
.ca-wrap{max-width:1400px;margin:0 auto;padding:24px 8px 40px}
.ca-hero{background:linear-gradient(135deg,#1769ff,#6d3df5);color:#fff;border-radius:18px;padding:24px 28px;margin-bottom:20px}
.ca-card{background:#fff;border:1px solid #e4e9f2;border-radius:16px;box-shadow:0 8px 25px rgba(20,35,70,.06);overflow:hidden}
.ca-card-header{padding:18px 22px;border-bottom:1px solid #e8ecf3;font-weight:700}
.ca-card-body{padding:22px}
.ca-table th{background:#1f2937;color:#fff;white-space:nowrap}
.ca-table td,.ca-table th{vertical-align:middle}
.ca-fixed{font-weight:700;color:#1769ff}
.ca-help{background:#eef7ff;border:1px solid #cfe6ff;border-radius:12px;padding:14px 16px;margin-bottom:18px}
</style>

<div class="ca-wrap">
    <div class="ca-hero">
        <div class="small opacity-75">CLASSROOM MANAGEMENT</div>
        <h2 class="fw-bold mb-1">🏫 Fixed Classroom Assignment</h2>
        <p class="mb-0">Assign a permanent classroom to each department division. The AI generator will use this room for every Theory lecture of that division.</p>
    </div>

    <?php if ($message): ?>
        <div class="alert alert-<?= ca_h($messageType) ?>"><?= ca_h($message) ?></div>
    <?php endif; ?>

    <div class="ca-card mb-4">
        <div class="ca-card-header">Select Department</div>
        <div class="ca-card-body">
            <form method="GET" action="/university_timetable/dashboard.php" class="row g-3 align-items-end">
                <input type="hidden" name="page" value="classroom_assignments">
                <div class="col-md-5">
                    <label class="form-label fw-semibold">Department</label>
                    <select name="department_id" class="form-select" onchange="this.form.submit()">
                        <option value="0">All Departments</option>
                        <?php foreach ($departments as $d): ?>
                            <option value="<?= (int)$d['department_id'] ?>" <?= $selectedDepartment === (int)$d['department_id'] ? 'selected' : '' ?>>
                                <?= ca_h($d['department_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-7">
                    <div class="ca-help mb-0">
                        <strong>How it works:</strong> choose one room for FYCS, FYIT, SYCS, SYIT, TYCS, TYIT, etc. The room stays fixed when the AI timetable is regenerated.
                    </div>
                </div>
            </form>
        </div>
    </div>

    <form method="POST" action="/university_timetable/dashboard.php?page=classroom_assignments">
        <input type="hidden" name="department_id" value="<?= (int)$selectedDepartment ?>">
        <div class="ca-card">
            <div class="ca-card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                <span>Division → Fixed Room</span>
                <span class="badge bg-primary"><?= count($divisions) ?> active divisions</span>
            </div>
            <div class="ca-card-body p-0">
                <?php if ($divisions): ?>
                    <div class="table-responsive">
                        <table class="table table-hover ca-table mb-0">
                            <thead>
                                <tr>
                                    <th>Department</th>
                                    <th>Year</th>
                                    <th>Semester</th>
                                    <th>Division</th>
                                    <th>Fixed Classroom</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($divisions as $v): ?>
                                <tr>
                                    <td><?= ca_h($departments[array_search((int)$v['department_id'], array_column($departments,'department_id'))]['department_name'] ?? 'Department') ?></td>
                                    <td><?= ca_h($v['year_level'] ?? '') ?></td>
                                    <td>Semester <?= ca_h($v['semester_number']) ?></td>
                                    <td><strong><?= ca_h($v['division_name']) ?></strong></td>
                                    <td>
                                        <select name="room_for_division[<?= (int)$v['division_id'] ?>]" class="form-select">
                                            <option value="0">No fixed room — AI may choose</option>
                                            <?php foreach ($classrooms as $room): ?>
                                                <option value="<?= (int)$room['room_id'] ?>" <?= ((int)$v['fixed_room_id'] === (int)$room['room_id']) ? 'selected' : '' ?>>
                                                    Room <?= ca_h($room['room_no']) ?><?= !empty($room['room_name']) ? ' — ' . ca_h($room['room_name']) : '' ?> (Cap. <?= (int)$room['capacity'] ?>)
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <?php if (!empty($v['fixed_room_no'])): ?>
                                            <small class="ca-fixed d-block mt-1">✓ Currently fixed: Room <?= ca_h($v['fixed_room_no']) ?></small>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="p-4 text-muted">No active divisions found for the selected department.</div>
                <?php endif; ?>
            </div>
            <?php if ($divisions): ?>
                <div class="ca-card-body border-top d-flex flex-wrap gap-2">
                    <button type="submit" name="save_assignments" class="btn btn-primary">
                        <i class="bi bi-save me-1"></i> Save Fixed Room Assignments
                    </button>
                    <a href="/university_timetable/dashboard.php?page=classrooms" class="btn btn-outline-secondary">← Back to Classrooms</a>
                </div>
            <?php endif; ?>
        </div>
    </form>
</div>
