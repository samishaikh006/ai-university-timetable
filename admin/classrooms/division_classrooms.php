<?php
require_once __DIR__ . '/../../config/database.php';

function h($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

$departments = mysqli_query($conn, "
    SELECT department_id, department_name
    FROM departments
    WHERE status='Active'
    ORDER BY department_name
");

$divisions = mysqli_query($conn, "
    SELECT
        d.division_id,
        d.division_name,
        d.department_id,
        d.semester_id,
        d.year_level,
        d.course_type,
        dept.department_name,
        s.semester_number
    FROM divisions d
    INNER JOIN departments dept
        ON dept.department_id = d.department_id
    LEFT JOIN semesters s
        ON s.semester_id = d.semester_id
    WHERE d.status='Active'
    ORDER BY d.department_id, d.year_level, d.course_type, d.division_name
");

$classrooms = mysqli_query($conn, "
    SELECT room_id, room_no, room_name, capacity, floor, room_type
    FROM classrooms
    WHERE status='Active'
    ORDER BY room_no, room_id
");

$assignments = mysqli_query($conn, "
    SELECT
        a.assignment_id,
        a.department_id,
        a.division_id,
        a.classroom_id,
        a.status,
        d.division_name,
        dept.department_name,
        s.semester_number,
        c.room_no,
        c.room_name
    FROM division_classroom_assignments a
    INNER JOIN divisions d ON d.division_id = a.division_id
    INNER JOIN departments dept ON dept.department_id = a.department_id
    LEFT JOIN semesters s ON s.semester_id = d.semester_id
    INNER JOIN classrooms c ON c.room_id = a.classroom_id
    WHERE a.status='Active'
    ORDER BY dept.department_name, d.year_level, d.course_type, d.division_name
");
?>

<div class="container-fluid">
    <div class="card shadow-sm">
        <div class="card-header bg-primary text-white">
            <h3 class="mb-0">🏫 Fixed Classroom by Division</h3>
        </div>

        <div class="card-body">
            <?php if (!empty($_GET['saved'])): ?>
                <div class="alert alert-success">✅ Fixed classroom assignment saved.</div>
            <?php elseif (!empty($_GET['deleted'])): ?>
                <div class="alert alert-success">✅ Fixed classroom assignment removed.</div>
            <?php elseif (!empty($_GET['error'])): ?>
                <div class="alert alert-danger">❌ <?= h($_GET['error']) ?></div>
            <?php endif; ?>

            <div class="alert alert-info">
                <b>How this works:</b>
                Assign one fixed classroom to each division. The timetable generator will use
                this room for that division's theory lectures instead of randomly choosing a room.
                The same classroom can still be assigned to another division; the generator will
                prevent simultaneous classroom conflicts.
            </div>

            <form method="POST" action="/university_timetable/admin/classrooms/save_division_classroom.php">
                <div class="row g-3 align-items-end">
                    <div class="col-md-4">
                        <label class="form-label fw-bold">Department</label>
                        <select id="department_id" name="department_id" class="form-select" required>
                            <option value="">Select Department</option>
                            <?php while ($d = mysqli_fetch_assoc($departments)): ?>
                                <option value="<?= (int)$d['department_id'] ?>">
                                    <?= h($d['department_name']) ?>
                                </option>
                            <?php endwhile; ?>
                        </select>
                    </div>

                    <div class="col-md-4">
                        <label class="form-label fw-bold">Division</label>
                        <select id="division_id" name="division_id" class="form-select" required>
                            <option value="">Select Division</option>
                            <?php while ($d = mysqli_fetch_assoc($divisions)): ?>
                                <option
                                    value="<?= (int)$d['division_id'] ?>"
                                    data-department="<?= (int)$d['department_id'] ?>"
                                >
                                    <?= h($d['division_name']) ?> -
                                    <?= h($d['course_type']) ?>
                                    (Semester <?= h($d['semester_number']) ?>)
                                </option>
                            <?php endwhile; ?>
                        </select>
                    </div>

                    <div class="col-md-4">
                        <label class="form-label fw-bold">Fixed Classroom</label>
                        <select name="classroom_id" class="form-select" required>
                            <option value="">Select Classroom</option>
                            <?php while ($c = mysqli_fetch_assoc($classrooms)): ?>
                                <option value="<?= (int)$c['room_id'] ?>">
                                    <?= h($c['room_no']) ?>
                                    <?php if (!empty($c['room_name'])): ?>
                                        - <?= h($c['room_name']) ?>
                                    <?php endif; ?>
                                    <?php if (!empty($c['capacity'])): ?>
                                        (Capacity <?= (int)$c['capacity'] ?>)
                                    <?php endif; ?>
                                </option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                </div>

                <button type="submit" class="btn btn-success mt-3">
                    💾 Save Fixed Classroom
                </button>
            </form>

            <hr class="my-4">

            <h5 class="fw-bold">Current Fixed Classroom Assignments</h5>

            <div class="table-responsive">
                <table class="table table-bordered table-hover align-middle">
                    <thead class="table-dark">
                        <tr>
                            <th>Department</th>
                            <th>Division</th>
                            <th>Semester</th>
                            <th>Fixed Classroom</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if ($assignments && mysqli_num_rows($assignments) > 0): ?>
                        <?php while ($a = mysqli_fetch_assoc($assignments)): ?>
                            <tr>
                                <td><?= h($a['department_name']) ?></td>
                                <td><strong><?= h($a['division_name']) ?></strong></td>
                                <td><?= h($a['semester_number']) ?></td>
                                <td>
                                    <strong>🏫 <?= h($a['room_no']) ?></strong>
                                    <?php if (!empty($a['room_name'])): ?>
                                        <small class="text-muted">- <?= h($a['room_name']) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td><span class="badge bg-success">Active</span></td>
                                <td>
                                    <a
                                        class="btn btn-sm btn-outline-danger"
                                        href="/university_timetable/admin/classrooms/delete_division_classroom.php?id=<?= (int)$a['assignment_id'] ?>"
                                        onclick="return confirm('Remove this fixed classroom assignment?');"
                                    >
                                        🗑 Remove
                                    </a>
                                </td>
                            </tr>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="6" class="text-center text-muted">
                                No fixed classroom assignments yet.
                            </td>
                        </tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const dept = document.getElementById('department_id');
    const division = document.getElementById('division_id');

    function filterDivisions() {
        const selected = dept.value;

        Array.from(division.options).forEach(function (option, index) {
            if (index === 0) {
                option.hidden = false;
                return;
            }

            const matches = option.dataset.department === selected;
            option.hidden = !matches;

            if (!matches && option.selected) {
                division.value = '';
            }
        });
    }

    dept.addEventListener('change', filterDivisions);
    filterDivisions();
});
</script>
