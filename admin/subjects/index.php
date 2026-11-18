<?php
// Subject Management with course, semester, department and faculty-mapping filters.
// This page is included by dashboard.php; $conn is provided by the dashboard.
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/* =====================================================
   DIVISION-WISE SUBJECT ACTIVE / INACTIVE STATUS
   Missing rows default to Active. This matches the GA engine.
===================================================== */
mysqli_query($conn, "CREATE TABLE IF NOT EXISTS subject_division_status (
    subject_id INT NOT NULL,
    division_id INT NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (subject_id, division_id),
    INDEX idx_sds_division (division_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$subjectStatusMessage = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['subject_status_action'] ?? '') === 'toggle') {

    $statusSubjectId = (int)($_POST['subject_id'] ?? 0);
    $statusDivisionId = (int)($_POST['division_id'] ?? 0);
    $newActiveStatus = (int)($_POST['new_status'] ?? -1);

    if ($statusSubjectId > 0 && $statusDivisionId > 0
        && in_array($newActiveStatus, [0, 1], true)) {

        $statusStmt = mysqli_prepare(
            $conn,
            "INSERT INTO subject_division_status (subject_id, division_id, is_active)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE is_active = VALUES(is_active)"
        );
        mysqli_stmt_bind_param(
            $statusStmt,
            'iii',
            $statusSubjectId,
            $statusDivisionId,
            $newActiveStatus
        );
        mysqli_stmt_execute($statusStmt);
        mysqli_stmt_close($statusStmt);

        $subjectStatusMessage = $newActiveStatus === 1
            ? 'Subject activated for this division.'
            : 'Subject deactivated for this division.';
    } else {
        $subjectStatusMessage = 'Invalid subject status request.';
    }
}

$sql = "
    SELECT
        s.subject_id,
        s.subject_code,
        s.subject_name,
        s.credits,
        s.lectures_per_week,
        s.practical_hours,
        sds.theory_mode,
        sds.theory_lectures_per_week,
        sds.practical_mode,
        sds.practical_hours AS division_practical_hours,
        sds.practical_lab_mode,
        sds.fixed_lab_id,
        COALESCE(sdst.is_active, 1) AS division_subject_active,
        dv.division_id AS mapped_division_id,
        dv.division_name,
        dv.year_level,
        dv.course_type,
        dv.semester_id,
        GROUP_CONCAT(DISTINCT dpt.department_name ORDER BY dpt.department_name SEPARATOR ', ') AS department_names,
        GROUP_CONCAT(DISTINCT f.name ORDER BY f.name SEPARATOR ', ') AS mapped_faculty_names,
        COUNT(DISTINCT fs.faculty_id) AS mapped_faculty_count
    FROM subjects s
    INNER JOIN (
        SELECT subject_id, division_id
        FROM subject_divisions
        WHERE division_id IS NOT NULL
        UNION
        SELECT subject_id, division_id
        FROM subjects
        WHERE division_id IS NOT NULL
    ) subject_division_map ON subject_division_map.subject_id = s.subject_id
    INNER JOIN divisions dv ON dv.division_id = subject_division_map.division_id
    LEFT JOIN departments dpt ON dpt.department_id = dv.department_id
    LEFT JOIN faculty_subjects fs
        ON fs.subject_id = s.subject_id
       AND fs.division_id = dv.division_id
    LEFT JOIN faculty f ON f.faculty_id = fs.faculty_id
    LEFT JOIN subject_division_settings sds
        ON sds.subject_id = s.subject_id
       AND sds.division_id = dv.division_id
    LEFT JOIN subject_division_status sdst
        ON sdst.subject_id = s.subject_id
       AND sdst.division_id = dv.division_id
    GROUP BY s.subject_id, dv.division_id, dv.division_name, dv.year_level,
             dv.course_type, dv.semester_id, s.subject_code, s.subject_name,
             s.credits, s.lectures_per_week, s.practical_hours,
             sds.theory_mode, sds.theory_lectures_per_week,
             sds.practical_mode, sds.practical_hours,
             sds.practical_lab_mode, sds.fixed_lab_id
    ORDER BY s.subject_name, dv.semester_id, dv.course_type, dv.division_name
";

$result = mysqli_query($conn, $sql);
if (!$result) {
    echo '<div class="alert alert-danger">Unable to load subjects: ' .
         htmlspecialchars(mysqli_error($conn), ENT_QUOTES, 'UTF-8') . '</div>';
    return;
}

$subjects = [];
$courseOptions = [];
$semesterOptions = [];
$departmentOptions = [];
while ($row = mysqli_fetch_assoc($result)) {
    $subjects[] = $row;
    $course = trim((string)($row['division_name'] ?? ''));
    if ($course === '') {
        $course = trim((string)($row['course_type'] ?? ''));
    }
    if ($course !== '') $courseOptions[$course] = $course;
    if (isset($row['semester_id']) && $row['semester_id'] !== '') {
        $semesterOptions[(string)$row['semester_id']] = (string)$row['semester_id'];
    }
    foreach (explode(', ', (string)($row['department_names'] ?? '')) as $department) {
        if ($department !== '') $departmentOptions[$department] = $department;
    }
}
natcasesort($courseOptions);
ksort($semesterOptions, SORT_NATURAL);
natcasesort($departmentOptions);
?>

<div class="container-fluid">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div>
            <h2 class="mb-1">Subject Management</h2>
            <p class="text-muted mb-0">Each course/division is listed separately, with its own faculty mapping.</p>
        </div>
        <a href="/dashboard.php?page=add_subject" class="btn btn-primary">Add Subject</a>
    </div>

    <?php if ($subjectStatusMessage !== ''): ?>
        <div class="alert alert-info alert-dismissible fade show" role="alert">
            <?= htmlspecialchars($subjectStatusMessage, ENT_QUOTES, 'UTF-8') ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <div class="card shadow-sm mb-3">
        <div class="card-body">
            <div class="row g-3 align-items-end">
                <div class="col-lg-3 col-md-6">
                    <label for="subjectSearch" class="form-label">Search subject</label>
                    <input type="search" id="subjectSearch" class="form-control" placeholder="Name or subject code">
                </div>
                <div class="col-lg-2 col-md-6">
                    <label for="courseFilter" class="form-label">Course / Division</label>
                    <select id="courseFilter" class="form-select">
                        <option value="">All courses</option>
                        <?php foreach ($courseOptions as $option): ?>
                            <option value="<?= htmlspecialchars(mb_strtolower($option), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($option, ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-lg-2 col-md-6">
                    <label for="semesterFilter" class="form-label">Semester</label>
                    <select id="semesterFilter" class="form-select">
                        <option value="">All semesters</option>
                        <?php foreach ($semesterOptions as $option): ?>
                            <option value="<?= htmlspecialchars($option, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($option, ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-lg-3 col-md-6">
                    <label for="departmentFilter" class="form-label">Department</label>
                    <select id="departmentFilter" class="form-select">
                        <option value="">All departments</option>
                        <?php foreach ($departmentOptions as $option): ?>
                            <option value="<?= htmlspecialchars(mb_strtolower($option), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($option, ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-lg-2 col-md-6">
                    <label for="mappingFilter" class="form-label">Faculty mapping</label>
                    <select id="mappingFilter" class="form-select">
                        <option value="">All course mappings</option>
                        <option value="mapped">Mapped</option>
                        <option value="missing">Missing mapping</option>
                    </select>
                </div>
                <div class="col-12 d-flex flex-wrap gap-2 align-items-center">
                    <button type="button" id="clearSubjectFilters" class="btn btn-outline-secondary">Clear filters</button>
                    <span class="text-muted" id="subjectFilterCount" aria-live="polite"></span>
                    <span class="ms-auto small">Mapped course combinations: <strong><?= count(array_filter($subjects, fn($r) => (int)$r['mapped_faculty_count'] > 0)) ?></strong>
                    &nbsp;|&nbsp; Missing: <strong><?= count(array_filter($subjects, fn($r) => (int)$r['mapped_faculty_count'] === 0)) ?></strong></span>
                </div>
            </div>
        </div>
    </div>

    <div class="card shadow-sm">
        <div class="table-responsive">
            <table class="table table-bordered table-hover align-middle mb-0" id="subjectsTable">
                <thead class="table-dark">
                    <tr>
                        <th>ID</th><th>Code</th><th>Subject</th><th>Course / Division</th>
                        <th>Department</th><th>Semester</th><th>Mapped Faculty</th>
                        <th>Mapping Status</th><th>Subject Status</th><th>Credits</th>
                        <th>Theory Mode</th><th>Lectures / Week</th>
                        <th>Practical Mode</th><th>Practical Hours</th>
                        <th>Lab Allocation</th><th>Action</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($subjects as $row):
                    $division = trim((string)($row['division_name'] ?? ''));
                    if ($division === '') $division = trim((string)($row['course_type'] ?? ''));
                    $departmentText = (string)($row['department_names'] ?? '');
                    $facultyText = trim((string)($row['mapped_faculty_names'] ?? ''));
                    $mapped = (int)$row['mapped_faculty_count'] > 0;
                    $subjectIsActive = (int)($row['division_subject_active'] ?? 1) === 1;
                    $theoryMode = strtolower(trim((string)($row['theory_mode'] ?? 'automatic')));
                    if (!in_array($theoryMode, ['fixed', 'automatic'], true)) $theoryMode = 'automatic';
                    $theoryCount = $row['theory_lectures_per_week'];
                    if ($theoryMode === 'fixed') {
                        $theoryDisplay = ($theoryCount !== null && $theoryCount !== '') ? (string)(int)$theoryCount : 'Fixed (count not set)';
                    } else {
                        $legacyLectures = (int)($row['lectures_per_week'] ?? 0);
                        $theoryDisplay = $legacyLectures > 0 ? 'Automatic (base ' . $legacyLectures . ')' : 'Automatic (AI decides)';
                    }
                    $practicalMode = strtolower(trim((string)($row['practical_mode'] ?? '')));
                    if (!in_array($practicalMode, ['none', 'automatic', 'fixed'], true)) {
                        $practicalMode = (int)($row['practical_hours'] ?? 0) > 0 ? 'fixed' : 'none';
                    }
                    $divisionPractical = $row['division_practical_hours'];
                    if ($practicalMode === 'none') {
                        $practicalDisplay = '—';
                    } elseif ($practicalMode === 'fixed') {
                        $practicalDisplay = ($divisionPractical !== null && $divisionPractical !== '')
                            ? (string)(int)$divisionPractical . ' hour(s)'
                            : 'Fixed (hours not set)';
                    } else {
                        $legacyPractical = (int)($row['practical_hours'] ?? 0);
                        $practicalDisplay = $legacyPractical > 0
                            ? 'Automatic (base ' . $legacyPractical . ' hour(s))'
                            : 'Automatic (AI decides)';
                    }
                    $labMode = strtolower(trim((string)($row['practical_lab_mode'] ?? 'automatic')));
                    $labDisplay = $practicalMode === 'none' ? 'Not required' : ($labMode === 'fixed' && !empty($row['fixed_lab_id'])
                        ? 'Fixed lab #' . (int)$row['fixed_lab_id'] : ($labMode === 'fixed' ? 'Fixed lab (not selected)' : 'Automatic lab'));
                    $searchText = implode(' ', [
                        $row['subject_name'] ?? '', $row['subject_code'] ?? '',
                        $division, $departmentText, $facultyText, $row['semester_id'] ?? '',
                        $theoryMode, $theoryDisplay, $practicalMode, $practicalDisplay, $labDisplay
                    ]);
                ?>
                    <tr data-search="<?= htmlspecialchars(mb_strtolower($searchText), ENT_QUOTES, 'UTF-8') ?>"
                        data-course="<?= htmlspecialchars(mb_strtolower($division), ENT_QUOTES, 'UTF-8') ?>"
                        data-semester="<?= htmlspecialchars((string)($row['semester_id'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                        data-department="<?= htmlspecialchars(mb_strtolower($departmentText), ENT_QUOTES, 'UTF-8') ?>"
                        data-mapping="<?= $mapped ? 'mapped' : 'missing' ?>">
                        <td><?= (int)$row['subject_id'] ?></td>
                        <td><?= htmlspecialchars((string)($row['subject_code'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars((string)($row['subject_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= $division !== '' ? htmlspecialchars($division, ENT_QUOTES, 'UTF-8') : '<span class="text-muted">Not assigned</span>' ?></td>
                        <td><?= $departmentText !== '' ? htmlspecialchars($departmentText, ENT_QUOTES, 'UTF-8') : '<span class="text-muted">Not assigned</span>' ?></td>
                        <td><?= htmlspecialchars((string)($row['semester_id'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= $facultyText !== '' ? htmlspecialchars($facultyText, ENT_QUOTES, 'UTF-8') : '<span class="text-muted">No faculty mapped</span>' ?></td>
                        <td><?= $mapped ? '<span class="badge bg-success">Mapped</span>' : '<span class="badge bg-danger">Missing mapping</span>' ?></td>
                        <td class="text-nowrap">
                            <span class="badge <?= $subjectIsActive ? 'bg-success' : 'bg-secondary' ?>">
                                <?= $subjectIsActive ? 'Active' : 'Inactive' ?>
                            </span>
                            <form method="post" class="d-inline">
                                <input type="hidden" name="subject_status_action" value="toggle">
                                <input type="hidden" name="subject_id" value="<?= (int)$row['subject_id'] ?>">
                                <input type="hidden" name="division_id" value="<?= (int)$row['mapped_division_id'] ?>">
                                <input type="hidden" name="new_status" value="<?= $subjectIsActive ? 0 : 1 ?>">
                                <button type="submit"
                                    class="btn btn-sm <?= $subjectIsActive ? 'btn-outline-danger' : 'btn-outline-success' ?> ms-1"
                                    onclick="return confirm('<?= $subjectIsActive ? 'Deactivate' : 'Activate' ?> this subject for this division?')">
                                    <?= $subjectIsActive ? 'Set Inactive' : 'Set Active' ?>
                                </button>
                            </form>
                        </td>
                        <td><?= htmlspecialchars((string)($row['credits'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></td>
                        <td><span class="badge <?= $theoryMode === 'fixed' ? 'bg-primary' : 'bg-info text-dark' ?>"><?= $theoryMode === 'fixed' ? 'Fixed' : 'Automatic / AI' ?></span></td>
                        <td><?= htmlspecialchars($theoryDisplay, ENT_QUOTES, 'UTF-8') ?></td>
                        <td><span class="badge <?= $practicalMode === 'none' ? 'bg-secondary' : ($practicalMode === 'fixed' ? 'bg-primary' : 'bg-info text-dark') ?>"><?= $practicalMode === 'none' ? 'None' : ($practicalMode === 'fixed' ? 'Fixed' : 'Automatic / AI') ?></span></td>
                        <td><?= htmlspecialchars($practicalDisplay, ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars($labDisplay, ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="text-nowrap">
                            <a class="btn btn-sm btn-warning mb-1" href="/dashboard.php?page=edit_subject&id=<?= (int)$row['subject_id'] ?>">Edit</a>
                            <?php if (!$mapped): ?>
                                <a class="btn btn-sm btn-primary mb-1" href="/dashboard.php?page=add_faculty_subject">Map faculty</a>
                            <?php endif; ?>
                            <a class="btn btn-sm btn-danger mb-1" href="/admin/subjects/delete.php?id=<?= (int)$row['subject_id'] ?>" onclick="return confirm('Delete this subject?')">Delete</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$subjects): ?>
                    <tr><td colspan="16" class="text-center text-muted py-4">No subject/course mappings found.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
(() => {
    const ids = ['subjectSearch', 'courseFilter', 'semesterFilter', 'departmentFilter', 'mappingFilter'];
    const controls = Object.fromEntries(ids.map(id => [id, document.getElementById(id)]));
    const rows = Array.from(document.querySelectorAll('#subjectsTable tbody tr[data-search]'));
    const count = document.getElementById('subjectFilterCount');
    function applyFilters() {
        const search = controls.subjectSearch.value.trim().toLowerCase();
        const course = controls.courseFilter.value;
        const semester = controls.semesterFilter.value;
        const department = controls.departmentFilter.value;
        const mapping = controls.mappingFilter.value;
        let visible = 0;
        rows.forEach(row => {
            const show = (!search || row.dataset.search.includes(search))
                && (!course || row.dataset.course === course)
                && (!semester || row.dataset.semester === semester)
                && (!department || row.dataset.department.includes(department))
                && (!mapping || row.dataset.mapping === mapping);
            row.hidden = !show;
            if (show) visible++;
        });
        count.textContent = `Showing ${visible} of ${rows.length} course mappings`;
    }
    Object.values(controls).forEach(control => control.addEventListener('input', applyFilters));
    document.getElementById('clearSubjectFilters').addEventListener('click', () => {
        Object.values(controls).forEach(control => control.value = '');
        applyFilters();
    });
    applyFilters();
})();
</script>
