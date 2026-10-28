<?php
// Edit subject details and per-division scheduling settings.
// Included by dashboard.php; $conn is provided by the dashboard.
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function subjectEditEsc($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$subjectId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: 0;
if ($subjectId < 1) {
    echo '<div class="container-fluid py-3"><div class="alert alert-danger">Invalid subject ID. Open Edit from Subject Management.</div><a class="btn btn-secondary" href="dashboard.php?page=subjects">Back to Subjects</a></div>';
    return;
}

$message = '';
$messageType = 'success';

// Load subject and every course/division mapping associated with it.
$subjectStmt = mysqli_prepare($conn, "
    SELECT subject_id, subject_code, subject_name, credits, lectures_per_week, practical_hours
    FROM subjects
    WHERE subject_id = ?
    LIMIT 1
");
mysqli_stmt_bind_param($subjectStmt, 'i', $subjectId);
mysqli_stmt_execute($subjectStmt);
$subjectResult = mysqli_stmt_get_result($subjectStmt);
$subject = mysqli_fetch_assoc($subjectResult);
mysqli_stmt_close($subjectStmt);

if (!$subject) {
    echo '<div class="container-fluid py-3"><div class="alert alert-danger">Subject not found.</div><a class="btn btn-secondary" href="dashboard.php?page=subjects">Back to Subjects</a></div>';
    return;
}

$mappingStmt = mysqli_prepare($conn, "
    SELECT DISTINCT d.division_id, d.division_name, d.course_type, d.year_level,
           d.semester_id, d.department_id,
           sds.theory_mode, sds.theory_lectures_per_week,
           sds.practical_mode, sds.practical_hours AS setting_practical_hours,
           sds.practical_lab_mode, sds.fixed_lab_id
    FROM divisions d
    LEFT JOIN subject_division_settings sds
      ON sds.division_id = d.division_id AND sds.subject_id = ?
    WHERE EXISTS (
        SELECT 1 FROM subject_divisions sd
        WHERE sd.subject_id = ? AND sd.division_id = d.division_id
    )
    OR EXISTS (
        SELECT 1 FROM subjects s
        WHERE s.subject_id = ? AND s.division_id = d.division_id
    )
    ORDER BY d.semester_id, d.course_type, d.division_name
");
mysqli_stmt_bind_param($mappingStmt, 'iii', $subjectId, $subjectId, $subjectId);
mysqli_stmt_execute($mappingStmt);
$mappingResult = mysqli_stmt_get_result($mappingStmt);
$mappings = [];
while ($mapping = mysqli_fetch_assoc($mappingResult)) $mappings[] = $mapping;
mysqli_stmt_close($mappingStmt);

$requestedDivisionId = filter_input(INPUT_GET, 'division_id', FILTER_VALIDATE_INT) ?: 0;
$selectedDivisionId = $requestedDivisionId;
$mappingIds = array_map(static fn($r) => (int)$r['division_id'], $mappings);
if (!$selectedDivisionId || !in_array($selectedDivisionId, $mappingIds, true)) {
    $selectedDivisionId = $mappingIds[0] ?? 0;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_subject') {
    $postedDivisionId = filter_input(INPUT_POST, 'division_id', FILTER_VALIDATE_INT) ?: 0;
    if (!in_array($postedDivisionId, $mappingIds, true)) {
        $message = 'The selected course/division is not mapped to this subject.';
        $messageType = 'danger';
    } else {
        $code = trim((string)($_POST['subject_code'] ?? ''));
        $name = trim((string)($_POST['subject_name'] ?? ''));
        $credits = filter_var($_POST['credits'] ?? null, FILTER_VALIDATE_FLOAT);
        $lecturesRaw = trim((string)($_POST['lectures_per_week'] ?? ''));
        $practicalRaw = trim((string)($_POST['practical_hours'] ?? ''));
        // Base counts are optional. Blank means "not specified" (stored as 0
        // for compatibility); per-division Fixed/Automatic modes control scheduling.
        $lectures = ($lecturesRaw === '') ? 0 : filter_var($lecturesRaw, FILTER_VALIDATE_INT);
        $practical = ($practicalRaw === '') ? 0 : filter_var($practicalRaw, FILTER_VALIDATE_INT);
        $theoryMode = strtolower(trim((string)($_POST['theory_mode'] ?? 'automatic')));
        $theoryCountRaw = trim((string)($_POST['theory_lectures_per_week'] ?? ''));
        $practicalMode = strtolower(trim((string)($_POST['practical_mode'] ?? 'none')));
        $settingPracticalRaw = trim((string)($_POST['setting_practical_hours'] ?? ''));
        $labMode = strtolower(trim((string)($_POST['practical_lab_mode'] ?? 'automatic')));
        $fixedLabRaw = trim((string)($_POST['fixed_lab_id'] ?? ''));

        if ($code === '' || $name === '' || $credits === false || $credits < 0 ||
            $lectures === false || $lectures < 0 || $practical === false || $practical < 0) {
            $message = 'Enter a subject code/name and valid non-negative credits. Base lecture/practical counts may be left blank.';
            $messageType = 'danger';
        } elseif (!in_array($theoryMode, ['fixed', 'automatic'], true) ||
                  !in_array($practicalMode, ['none', 'fixed', 'automatic'], true) ||
                  !in_array($labMode, ['fixed', 'automatic'], true)) {
            $message = 'Please select valid lecture, practical and lab modes.';
            $messageType = 'danger';
        } elseif (($theoryMode === 'fixed' && ($theoryCountRaw === '' || filter_var($theoryCountRaw, FILTER_VALIDATE_INT) === false || (int)$theoryCountRaw < 0)) ||
                  ($practicalMode === 'fixed' && ($settingPracticalRaw === '' || filter_var($settingPracticalRaw, FILTER_VALIDATE_INT) === false || (int)$settingPracticalRaw < 0))) {
            $message = 'Fixed mode requires a valid count/hours value.';
            $messageType = 'danger';
        } else {
            $theoryCount = ($theoryMode === 'fixed') ? (int)$theoryCountRaw : null;
            $settingPractical = ($practicalMode === 'fixed') ? (int)$settingPracticalRaw : null;
            $fixedLabId = ($labMode === 'fixed' && $fixedLabRaw !== '' && ctype_digit($fixedLabRaw)) ? (int)$fixedLabRaw : null;

            try {
                mysqli_begin_transaction($conn);
                $update = mysqli_prepare($conn, "
                    UPDATE subjects
                    SET subject_code = ?, subject_name = ?, credits = ?,
                        lectures_per_week = ?, practical_hours = ?
                    WHERE subject_id = ?
                ");
                mysqli_stmt_bind_param($update, 'ssdiii', $code, $name, $credits, $lectures, $practical, $subjectId);
                mysqli_stmt_execute($update);
                mysqli_stmt_close($update);

                // Save settings only for the selected division; other course mappings are untouched.
                $existsStmt = mysqli_prepare($conn, "SELECT 1 FROM subject_division_settings WHERE subject_id = ? AND division_id = ? LIMIT 1");
                mysqli_stmt_bind_param($existsStmt, 'ii', $subjectId, $postedDivisionId);
                mysqli_stmt_execute($existsStmt);
                $existsResult = mysqli_stmt_get_result($existsStmt);
                $settingsExist = (bool)mysqli_fetch_row($existsResult);
                mysqli_stmt_close($existsStmt);

                if ($settingsExist) {
                    $settings = mysqli_prepare($conn, "
                        UPDATE subject_division_settings
                        SET theory_mode = ?, theory_lectures_per_week = ?,
                            practical_mode = ?, practical_hours = ?,
                            practical_lab_mode = ?, fixed_lab_id = ?
                        WHERE subject_id = ? AND division_id = ?
                    ");
                    mysqli_stmt_bind_param($settings, 'sisissii', $theoryMode, $theoryCount, $practicalMode, $settingPractical, $labMode, $fixedLabId, $subjectId, $postedDivisionId);
                } else {
                    $settings = mysqli_prepare($conn, "
                        INSERT INTO subject_division_settings
                            (subject_id, division_id, theory_mode, theory_lectures_per_week,
                             practical_mode, practical_hours, practical_lab_mode, fixed_lab_id)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                    ");
                    mysqli_stmt_bind_param($settings, 'iisisssi', $subjectId, $postedDivisionId, $theoryMode, $theoryCount, $practicalMode, $settingPractical, $labMode, $fixedLabId);
                }
                mysqli_stmt_execute($settings);
                mysqli_stmt_close($settings);
                mysqli_commit($conn);

                $message = 'Subject details and scheduling settings saved successfully.';
                $selectedDivisionId = $postedDivisionId;
                // Refresh base subject values for the form.
                $subject['subject_code'] = $code;
                $subject['subject_name'] = $name;
                $subject['credits'] = $credits;
                $subject['lectures_per_week'] = $lectures;
                $subject['practical_hours'] = $practical;
                foreach ($mappings as &$map) {
                    if ((int)$map['division_id'] === $postedDivisionId) {
                        $map['theory_mode'] = $theoryMode;
                        $map['theory_lectures_per_week'] = $theoryCount;
                        $map['practical_mode'] = $practicalMode;
                        $map['setting_practical_hours'] = $settingPractical;
                        $map['practical_lab_mode'] = $labMode;
                        $map['fixed_lab_id'] = $fixedLabId;
                    }
                }
                unset($map);
            } catch (Throwable $e) {
                mysqli_rollback($conn);
                $message = 'Could not save subject settings. Verify the subject_division_settings columns and database error log.';
                $messageType = 'danger';
            }
        }
    }
}

// Current division settings for initial display / failed POST fallback.
$currentMapping = null;
foreach ($mappings as $mapping) {
    if ((int)$mapping['division_id'] === $selectedDivisionId) {
        $currentMapping = $mapping;
        break;
    }
}
$currentMapping = $currentMapping ?? [];
$theoryModeValue = strtolower((string)($currentMapping['theory_mode'] ?? 'automatic'));
if (!in_array($theoryModeValue, ['fixed', 'automatic'], true)) $theoryModeValue = 'automatic';
$practicalModeValue = strtolower((string)($currentMapping['practical_mode'] ?? ''));
if (!in_array($practicalModeValue, ['none', 'fixed', 'automatic'], true)) {
    $practicalModeValue = (int)($subject['practical_hours'] ?? 0) > 0 ? 'automatic' : 'none';
}
$labModeValue = strtolower((string)($currentMapping['practical_lab_mode'] ?? 'automatic'));
if (!in_array($labModeValue, ['fixed', 'automatic'], true)) $labModeValue = 'automatic';
$fixedLabValue = $currentMapping['fixed_lab_id'] ?? '';
$labOptions = [];
// Detect the actual laboratory table columns instead of assuming their names.
try {
    $labColumns = [];
    $columnsResult = mysqli_query($conn, "SHOW COLUMNS FROM laboratories");
    while ($columnRow = mysqli_fetch_assoc($columnsResult)) {
        $labColumns[] = (string)$columnRow['Field'];
    }

    $labIdColumn = null;
    foreach (['laboratory_id', 'lab_id', 'id', 'laboratoryId'] as $candidate) {
        if (in_array($candidate, $labColumns, true)) { $labIdColumn = $candidate; break; }
    }
    $labNameColumn = null;
    foreach (['laboratory_name', 'lab_name', 'name', 'laboratory'] as $candidate) {
        if (in_array($candidate, $labColumns, true)) { $labNameColumn = $candidate; break; }
    }

    if ($labIdColumn !== null && $labNameColumn !== null) {
        $idSql = '`' . str_replace('`', '``', $labIdColumn) . '`';
        $nameSql = '`' . str_replace('`', '``', $labNameColumn) . '`';
        $whereSql = '';
        if (in_array('status', $labColumns, true)) {
            $whereSql = " WHERE `status` = 'Active'";
        } elseif (in_array('is_active', $labColumns, true)) {
            $whereSql = " WHERE `is_active` = 1";
        }
        $labResult = mysqli_query($conn, "SELECT $idSql AS lab_option_id, $nameSql AS lab_option_name FROM laboratories$whereSql ORDER BY $nameSql");
        while ($labRow = mysqli_fetch_assoc($labResult)) {
            $labOptions[] = [
                'laboratory_id' => $labRow['lab_option_id'],
                'laboratory_name' => $labRow['lab_option_name']
            ];
        }
    }
} catch (Throwable $e) {
    // Laboratory selection is optional; subject editing should still load if its schema differs.
    $labOptions = [];
}
?>
<div class="container-fluid py-3">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <h2 class="mb-1">Edit Subject</h2>
            <p class="text-muted mb-0">Edit subject details and scheduling settings for a selected course/division. Faculty mapping remains separate.</p>
        </div>
        <a class="btn btn-outline-secondary" href="dashboard.php?page=subjects">Back to Subjects</a>
    </div>

    <?php if ($message !== ''): ?>
        <div class="alert alert-<?= subjectEditEsc($messageType) ?>" role="alert"><?= subjectEditEsc($message) ?></div>
    <?php endif; ?>

    <?php if (!$mappings): ?>
        <div class="alert alert-warning">This subject is not mapped to a course/division yet. You can edit its basic details below, but division-specific scheduling settings are unavailable until it is mapped.</div>
    <?php endif; ?>

    <?php if ($mappings): ?>
    <div class="card shadow-sm mb-3">
        <div class="card-body">
            <label for="divisionPicker" class="form-label fw-semibold">Course / Division settings</label>
            <select id="divisionPicker" class="form-select" onchange="window.location.href='dashboard.php?page=edit_subject&id=<?= $subjectId ?>&division_id='+encodeURIComponent(this.value)">
                <?php foreach ($mappings as $mapping): ?>
                    <option value="<?= (int)$mapping['division_id'] ?>" <?= (int)$mapping['division_id'] === $selectedDivisionId ? 'selected' : '' ?>>
                        <?= subjectEditEsc(($mapping['division_name'] ?: $mapping['course_type']) . ' — Semester ' . $mapping['semester_id'] . ' (' . $mapping['course_type'] . ')') ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <div class="form-text">Settings saved here affect only the selected course/division. Semester is determined by the division's academic setup.</div>
        </div>
    </div>
    <?php endif; ?>

    <form method="post" action="dashboard.php?page=edit_subject&amp;id=<?= $subjectId ?>&amp;division_id=<?= $selectedDivisionId ?>">
        <input type="hidden" name="action" value="save_subject">
        <input type="hidden" name="division_id" value="<?= (int)$selectedDivisionId ?>">
        <div class="card shadow-sm mb-3">
            <div class="card-header fw-semibold">Subject details</div>
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-md-3">
                        <label class="form-label" for="subject_code">Subject code</label>
                        <input class="form-control" id="subject_code" name="subject_code" required value="<?= subjectEditEsc($subject['subject_code'] ?? '') ?>">
                    </div>
                    <div class="col-md-5">
                        <label class="form-label" for="subject_name">Subject name</label>
                        <input class="form-control" id="subject_name" name="subject_name" required value="<?= subjectEditEsc($subject['subject_name'] ?? '') ?>">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label" for="credits">Credits</label>
                        <input class="form-control" type="number" min="0" step="0.1" id="credits" name="credits" required value="<?= subjectEditEsc($subject['credits'] ?? 0) ?>">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label" for="lectures_per_week">Base lectures/week <span class="text-muted">(optional)</span></label>
                        <input class="form-control" type="number" min="0" step="1" id="lectures_per_week" name="lectures_per_week" value="<?= subjectEditEsc($subject['lectures_per_week'] ?? '') ?>">
                        <div class="form-text">Leave blank if not specified.</div>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="practical_hours">Base practical hours <span class="text-muted">(optional)</span></label>
                        <input class="form-control" type="number" min="0" step="1" id="practical_hours" name="practical_hours" value="<?= subjectEditEsc($subject['practical_hours'] ?? '') ?>">
                        <div class="form-text">Leave blank if not specified.</div>
                    </div>
                </div>
            </div>
        </div>

        <?php if ($selectedDivisionId > 0): ?>
        <div class="card shadow-sm mb-3">
            <div class="card-header fw-semibold">Theory / Lecture scheduling</div>
            <div class="card-body">
                <div class="row g-3 align-items-end">
                    <div class="col-md-4">
                        <label for="theory_mode" class="form-label">Theory mode</label>
                        <select class="form-select" id="theory_mode" name="theory_mode">
                            <option value="automatic" <?= $theoryModeValue === 'automatic' ? 'selected' : '' ?>>Automatic / AI</option>
                            <option value="fixed" <?= $theoryModeValue === 'fixed' ? 'selected' : '' ?>>Fixed</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label for="theory_lectures_per_week" class="form-label">Fixed lectures per week</label>
                        <input class="form-control" type="number" min="0" step="1" id="theory_lectures_per_week" name="theory_lectures_per_week" value="<?= subjectEditEsc($currentMapping['theory_lectures_per_week'] ?? '') ?>">
                        <div class="form-text">Required when Theory mode is Fixed.</div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card shadow-sm mb-3">
            <div class="card-header fw-semibold">Practical / Laboratory scheduling</div>
            <div class="card-body">
                <div class="row g-3 align-items-end">
                    <div class="col-md-4">
                        <label for="practical_mode" class="form-label">Practical mode</label>
                        <select class="form-select" id="practical_mode" name="practical_mode">
                            <option value="none" <?= $practicalModeValue === 'none' ? 'selected' : '' ?>>No practical</option>
                            <option value="automatic" <?= $practicalModeValue === 'automatic' ? 'selected' : '' ?>>Automatic / AI</option>
                            <option value="fixed" <?= $practicalModeValue === 'fixed' ? 'selected' : '' ?>>Fixed hours</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label for="setting_practical_hours" class="form-label">Fixed practical hours</label>
                        <input class="form-control" type="number" min="0" step="1" id="setting_practical_hours" name="setting_practical_hours" value="<?= subjectEditEsc($currentMapping['setting_practical_hours'] ?? '') ?>">
                        <div class="form-text">Required when Practical mode is Fixed.</div>
                    </div>
                    <div class="col-md-4">
                        <label for="practical_lab_mode" class="form-label">Lab allocation</label>
                        <select class="form-select" id="practical_lab_mode" name="practical_lab_mode">
                            <option value="automatic" <?= $labModeValue === 'automatic' ? 'selected' : '' ?>>Automatic lab</option>
                            <option value="fixed" <?= $labModeValue === 'fixed' ? 'selected' : '' ?>>Fixed lab</option>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label for="fixed_lab_id" class="form-label">Fixed laboratory</label>
                        <select class="form-select" id="fixed_lab_id" name="fixed_lab_id">
                            <option value="">Select laboratory</option>
                            <?php foreach ($labOptions as $lab): ?>
                                <option value="<?= (int)$lab['laboratory_id'] ?>" <?= (string)$fixedLabValue === (string)$lab['laboratory_id'] ? 'selected' : '' ?>>
                                    <?= subjectEditEsc($lab['laboratory_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text">Used when Lab allocation is Fixed.</div>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <div class="d-flex flex-wrap gap-2">
            <button type="submit" class="btn btn-primary">Save Subject Details</button>
            <a class="btn btn-outline-secondary" href="dashboard.php?page=subjects">Cancel</a>
        </div>
    </form>
</div>
