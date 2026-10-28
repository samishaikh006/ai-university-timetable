<?php
// Edit faculty mapping for ONE subject + ONE course/division only.
// Included by dashboard.php; the dashboard provides $conn.
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$subjectId = filter_input(INPUT_GET, 'subject_id', FILTER_VALIDATE_INT) ?: 0;
$divisionId = filter_input(INPUT_GET, 'division_id', FILTER_VALIDATE_INT) ?: 0;
if ($subjectId < 1 || $divisionId < 1) {
    echo '<div class="container mt-4"><div class="alert alert-danger">Invalid subject or division. Please open Edit faculty from the Subject Management table.</div><a class="btn btn-secondary" href="dashboard.php?page=faculty_subjects">Back to Subjects</a></div>';
    return;
}

$message = '';
$messageType = 'success';

// Confirm that this subject is actually linked to this division.
$validStmt = mysqli_prepare($conn, "
    SELECT s.subject_id, s.subject_code, s.subject_name, d.division_id,
           d.division_name, d.course_type, d.semester_id, d.department_id
    FROM subjects s
    INNER JOIN divisions d ON d.division_id = ?
    WHERE s.subject_id = ?
      AND (
        EXISTS (SELECT 1 FROM subject_divisions sd WHERE sd.subject_id = s.subject_id AND sd.division_id = d.division_id)
        OR s.division_id = d.division_id
      )
    LIMIT 1
");
mysqli_stmt_bind_param($validStmt, 'ii', $divisionId, $subjectId);
mysqli_stmt_execute($validStmt);
$subjectResult = mysqli_stmt_get_result($validStmt);
$subject = mysqli_fetch_assoc($subjectResult);
mysqli_stmt_close($validStmt);
if (!$subject) {
    echo '<div class="container mt-4"><div class="alert alert-danger">This subject is not mapped to the selected division.</div><a class="btn btn-secondary" href="dashboard.php?page=faculty_subjects">Back to Subjects</a></div>';
    return;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_faculty_mapping') {
    $selectedFacultyIds = $_POST['faculty_ids'] ?? [];
    if (!is_array($selectedFacultyIds)) $selectedFacultyIds = [];
    $selectedFacultyIds = array_values(array_unique(array_filter(array_map('intval', $selectedFacultyIds), static fn($id) => $id > 0)));

    // Validate all selected faculty IDs before changing the current mapping.
    $validFacultyIds = [];
    if ($selectedFacultyIds) {
        $placeholders = implode(',', array_fill(0, count($selectedFacultyIds), '?'));
        $types = str_repeat('i', count($selectedFacultyIds));
        $facultySql = "SELECT faculty_id FROM faculty WHERE faculty_id IN ($placeholders)";
        $facultyStmt = mysqli_prepare($conn, $facultySql);
        mysqli_stmt_bind_param($facultyStmt, $types, ...$selectedFacultyIds);
        mysqli_stmt_execute($facultyStmt);
        $facultyResult = mysqli_stmt_get_result($facultyStmt);
        while ($facultyRow = mysqli_fetch_assoc($facultyResult)) $validFacultyIds[] = (int)$facultyRow['faculty_id'];
        mysqli_stmt_close($facultyStmt);
        sort($validFacultyIds);
        $checkIds = $selectedFacultyIds;
        sort($checkIds);
        if ($validFacultyIds !== $checkIds) {
            $message = 'One or more selected faculty members are invalid. No changes were saved.';
            $messageType = 'danger';
        }
    }

    if ($message === '') {
        mysqli_begin_transaction($conn);
        try {
            // Only replace this exact subject/division mapping. Other semesters and divisions are untouched.
            $deleteStmt = mysqli_prepare($conn, "DELETE FROM faculty_subjects WHERE subject_id = ? AND division_id = ?");
            mysqli_stmt_bind_param($deleteStmt, 'ii', $subjectId, $divisionId);
            mysqli_stmt_execute($deleteStmt);
            mysqli_stmt_close($deleteStmt);

            if ($validFacultyIds) {
                $insertStmt = mysqli_prepare($conn, "INSERT INTO faculty_subjects (faculty_id, subject_id, division_id) VALUES (?, ?, ?)");
                foreach ($validFacultyIds as $facultyId) {
                    mysqli_stmt_bind_param($insertStmt, 'iii', $facultyId, $subjectId, $divisionId);
                    mysqli_stmt_execute($insertStmt);
                }
                mysqli_stmt_close($insertStmt);
            }
            mysqli_commit($conn);
            $message = $validFacultyIds
                ? 'Faculty mapping saved successfully.'
                : 'Faculty mapping cleared for this subject and division.';
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            $message = 'Could not save the faculty mapping. Check the database error log and verify the faculty_subjects table columns.';
            $messageType = 'danger';
        }
    }
}

// Load faculty list and mark the current selections.
$currentIds = [];
$currentStmt = mysqli_prepare($conn, "SELECT faculty_id FROM faculty_subjects WHERE subject_id = ? AND division_id = ?");
mysqli_stmt_bind_param($currentStmt, 'ii', $subjectId, $divisionId);
mysqli_stmt_execute($currentStmt);
$currentResult = mysqli_stmt_get_result($currentStmt);
while ($currentRow = mysqli_fetch_assoc($currentResult)) $currentIds[] = (int)$currentRow['faculty_id'];
mysqli_stmt_close($currentStmt);

$facultyResult = mysqli_query($conn, "SELECT faculty_id, name FROM faculty ORDER BY name");
$facultyList = [];
while ($facultyRow = mysqli_fetch_assoc($facultyResult)) $facultyList[] = $facultyRow;
$courseLabel = trim((string)($subject['division_name'] ?? ''));
if ($courseLabel === '') $courseLabel = trim((string)($subject['course_type'] ?? ''));
function escFacultyMapping($value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
?>
<div class="container-fluid py-3">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <h2 class="mb-1">Edit Faculty Mapping</h2>
            <p class="text-muted mb-0">Change faculty for this subject and course/division only.</p>
        </div>
        <a class="btn btn-outline-secondary" href="dashboard.php?page=faculty_subjects">Back to Subjects</a>
    </div>

    <?php if ($message !== ''): ?>
        <div class="alert alert-<?= escFacultyMapping($messageType) ?>" role="alert"><?= escFacultyMapping($message) ?></div>
    <?php endif; ?>

    <div class="card shadow-sm mb-3">
        <div class="card-body">
            <div class="row g-3">
                <div class="col-md-4"><div class="text-muted small">Subject</div><strong><?= escFacultyMapping($subject['subject_code']) ?> — <?= escFacultyMapping($subject['subject_name']) ?></strong></div>
                <div class="col-md-4"><div class="text-muted small">Course / Division</div><strong><?= escFacultyMapping($courseLabel) ?></strong></div>
                <div class="col-md-4"><div class="text-muted small">Semester</div><strong><?= escFacultyMapping($subject['semester_id']) ?></strong></div>
            </div>
        </div>
    </div>

    <form method="post" action="dashboard.php?page=edit_subject_mapping&amp;subject_id=<?= $subjectId ?>&amp;division_id=<?= $divisionId ?>">
        <input type="hidden" name="action" value="save_faculty_mapping">
        <div class="card shadow-sm">
            <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                <strong>Select assigned faculty</strong>
                <span class="text-muted small">Select one or more teachers. Only this course/division will be updated.</span>
            </div>
            <div class="card-body">
                <?php if (!$facultyList): ?>
                    <div class="alert alert-warning mb-0">No faculty records were found.</div>
                <?php else: ?>
                    <div class="row g-3">
                    <?php foreach ($facultyList as $faculty): $fid = (int)$faculty['faculty_id']; ?>
                        <div class="col-md-6 col-lg-4">
                            <label class="border rounded p-3 d-flex align-items-center gap-2 h-100 w-100">
                                <input class="form-check-input mt-0" type="checkbox" name="faculty_ids[]" value="<?= $fid ?>" <?= in_array($fid, $currentIds, true) ? 'checked' : '' ?>>
                                <span><?= escFacultyMapping($faculty['name']) ?></span>
                                <?php if (in_array($fid, $currentIds, true)): ?><span class="badge bg-success ms-auto">Assigned</span><?php endif; ?>
                            </label>
                        </div>
                    <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
            <div class="card-footer d-flex flex-wrap gap-2">
                <button type="submit" class="btn btn-primary" onclick="return confirm('Save faculty mapping for this subject and division?')">Save Faculty Mapping</button>
                <a href="dashboard.php?page=faculty_subjects" class="btn btn-outline-secondary">Cancel</a>
            </div>
        </div>
    </form>
</div>
