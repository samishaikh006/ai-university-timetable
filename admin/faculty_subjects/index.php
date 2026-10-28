<?php
// Faculty Subject Mapping overview: one row per subject, including subjects
// that do not yet have a faculty mapping.
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$sql = "
    SELECT
        s.subject_id,
        s.subject_code,
        s.subject_name,
        COALESCE(d.semester_id, s.semester_id) AS semester_id,
        d.division_id,
        d.division_name,
        d.year_level,
        d.course_type,
        COUNT(DISTINCT fs.faculty_id) AS mapped_count,
        GROUP_CONCAT(DISTINCT f.name ORDER BY f.name SEPARATOR ', ') AS faculty_names
    FROM subjects s
    INNER JOIN (
        SELECT subject_id, division_id
        FROM subject_divisions
        WHERE division_id IS NOT NULL
        UNION
        SELECT subject_id, division_id
        FROM subjects
        WHERE division_id IS NOT NULL
    ) sd ON sd.subject_id = s.subject_id
    INNER JOIN divisions d ON d.division_id = sd.division_id
    LEFT JOIN faculty_subjects fs
        ON fs.subject_id = s.subject_id
       AND fs.division_id = d.division_id
    LEFT JOIN faculty f ON f.faculty_id = fs.faculty_id
    GROUP BY s.subject_id, s.subject_code, s.subject_name,
             COALESCE(d.semester_id, s.semester_id), d.division_id,
             d.division_name, d.year_level, d.course_type
    ORDER BY d.year_level, d.course_type,
             COALESCE(d.semester_id, s.semester_id), s.subject_name
";
$result = mysqli_query($conn, $sql);
if (!$result) {
    echo '<div class="alert alert-danger">Unable to load faculty mappings: ' .
        htmlspecialchars(mysqli_error($conn), ENT_QUOTES, 'UTF-8') . '</div>';
    return;
}

$rows = [];
$courses = [];
$semesters = [];
while ($row = mysqli_fetch_assoc($result)) {
    $rows[] = $row;
    $label = trim((string)($row['division_name'] ?? ''));
    if ($label === '') $label = trim((string)($row['course_type'] ?? ''));
    if ($label === '' && !empty($row['year_level']) && !empty($row['course_type'])) $label = trim($row['year_level'] . ' ' . $row['course_type']);
    if ($label !== '') $courses[$label] = $label;
    if (isset($row['semester_id']) && $row['semester_id'] !== '') $semesters[(string)$row['semester_id']] = (string)$row['semester_id'];
}
natcasesort($courses);
ksort($semesters, SORT_NATURAL);
$mappedTotal = count(array_filter($rows, fn($r) => (int)$r['mapped_count'] > 0));
$missingTotal = count($rows) - $mappedTotal;
?>

<div class="container-fluid">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div>
            <h2 class="mb-1">Faculty Subject Mapping</h2>
            <p class="text-muted mb-0">Find mapped subjects and identify subjects without any faculty assignment.</p>
        </div>
        <a href="/university_timetable/dashboard.php?page=add_faculty_subject" class="btn btn-primary">Add Mapping</a>
    </div>

    <div class="row g-3 mb-3">
        <div class="col-md-4"><div class="card shadow-sm"><div class="card-body"><div class="text-muted">Total subjects</div><div class="fs-3 fw-bold"><?= count($rows) ?></div></div></div></div>
        <div class="col-md-4"><div class="card shadow-sm"><div class="card-body"><div class="text-muted">Mapped subjects</div><div class="fs-3 fw-bold text-success"><?= $mappedTotal ?></div></div></div></div>
        <div class="col-md-4"><div class="card shadow-sm"><div class="card-body"><div class="text-muted">Missing mapping</div><div class="fs-3 fw-bold text-danger"><?= $missingTotal ?></div></div></div></div>
    </div>

    <div class="card shadow-sm mb-3">
        <div class="card-body">
            <div class="row g-3 align-items-end">
                <div class="col-lg-4 col-md-6">
                    <label for="mappingSearch" class="form-label">Search subject or faculty</label>
                    <input type="search" id="mappingSearch" class="form-control" placeholder="Enter subject, code, or faculty name">
                </div>
                <div class="col-lg-3 col-md-6">
                    <label for="mappingCourse" class="form-label">Course / Division</label>
                    <select id="mappingCourse" class="form-select"><option value="">All courses</option>
                    <?php foreach ($courses as $course): ?>
                        <option value="<?= htmlspecialchars(mb_strtolower($course), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($course, ENT_QUOTES, 'UTF-8') ?></option>
                    <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-lg-2 col-md-6">
                    <label for="mappingSemester" class="form-label">Semester</label>
                    <select id="mappingSemester" class="form-select"><option value="">All semesters</option>
                    <?php foreach ($semesters as $semester): ?>
                        <option value="<?= htmlspecialchars($semester, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($semester, ENT_QUOTES, 'UTF-8') ?></option>
                    <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-lg-3 col-md-6">
                    <label for="mappingStatus" class="form-label">Mapping status</label>
                    <select id="mappingStatus" class="form-select">
                        <option value="">All subjects</option><option value="mapped">Mapped</option><option value="missing">Missing mapping</option>
                    </select>
                </div>
                <div class="col-12 d-flex gap-2 align-items-center">
                    <button type="button" id="clearMappingFilters" class="btn btn-outline-secondary">Clear filters</button>
                    <span id="mappingCount" class="text-muted" aria-live="polite"></span>
                </div>
            </div>
        </div>
    </div>

    <div class="card shadow-sm">
        <div class="table-responsive">
            <table class="table table-bordered table-hover align-middle mb-0" id="mappingTable">
                <thead class="table-dark"><tr><th>Subject ID</th><th>Course / Division</th><th>Semester</th><th>Subject</th><th>Mapped Faculty</th><th>Status</th><th>Action</th></tr></thead>
                <tbody>
                <?php foreach ($rows as $row):
                    $course = trim((string)($row['division_name'] ?? ''));
                    if ($course === '') $course = trim((string)($row['course_type'] ?? ''));
                    if ($course === '' && !empty($row['year_level']) && !empty($row['course_type'])) $course = trim($row['year_level'] . ' ' . $row['course_type']);
                    $facultyNames = trim((string)($row['faculty_names'] ?? ''));
                    $isMapped = (int)$row['mapped_count'] > 0;
                    $search = implode(' ', [$row['subject_name'] ?? '', $row['subject_code'] ?? '', $course, $facultyNames]);
                ?>
                    <tr data-search="<?= htmlspecialchars(mb_strtolower($search), ENT_QUOTES, 'UTF-8') ?>"
                        data-course="<?= htmlspecialchars(mb_strtolower($course), ENT_QUOTES, 'UTF-8') ?>"
                        data-semester="<?= htmlspecialchars((string)($row['semester_id'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                        data-status="<?= $isMapped ? 'mapped' : 'missing' ?>">
                        <td><?= (int)$row['subject_id'] ?></td>
                        <td><?= $course !== '' ? htmlspecialchars($course, ENT_QUOTES, 'UTF-8') : '<span class="text-muted">Not assigned</span>' ?></td>
                        <td><?= htmlspecialchars((string)($row['semester_id'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars((string)($row['subject_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= $facultyNames !== '' ? htmlspecialchars($facultyNames, ENT_QUOTES, 'UTF-8') : '<span class="text-danger">No faculty mapped</span>' ?></td>
                        <td><?= $isMapped ? '<span class="badge bg-success">Mapped</span>' : '<span class="badge bg-danger">Missing mapping</span>' ?></td>
                        <td class="text-nowrap">
                            <a class="btn btn-sm <?= $isMapped ? 'btn-warning' : 'btn-primary' ?>" href="/university_timetable/dashboard.php?page=edit_subject_mapping&amp;subject_id=<?= (int)$row['subject_id'] ?>&amp;division_id=<?= (int)$row['division_id'] ?>"><?= $isMapped ? 'Edit faculty mapping' : 'Assign faculty' ?></a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$rows): ?><tr><td colspan="7" class="text-center text-muted py-4">No subjects found.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
(() => {
    const search = document.getElementById('mappingSearch');
    const course = document.getElementById('mappingCourse');
    const semester = document.getElementById('mappingSemester');
    const status = document.getElementById('mappingStatus');
    const count = document.getElementById('mappingCount');
    const rows = Array.from(document.querySelectorAll('#mappingTable tbody tr[data-search]'));
    function apply() {
        let visible = 0;
        rows.forEach(row => {
            const show = (!search.value.trim() || row.dataset.search.includes(search.value.trim().toLowerCase()))
                && (!course.value || row.dataset.course === course.value)
                && (!semester.value || row.dataset.semester === semester.value)
                && (!status.value || row.dataset.status === status.value);
            row.hidden = !show;
            if (show) visible++;
        });
        count.textContent = `Showing ${visible} of ${rows.length} subjects`;
    }
    [search, course, semester, status].forEach(el => el.addEventListener('input', apply));
    document.getElementById('clearMappingFilters').addEventListener('click', () => {
        search.value = course.value = semester.value = status.value = '';
        apply();
    });
    apply();
})();
</script>
