<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/database.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../../dashboard.php?page=faculty_subjects');
    exit;
}

$facultyId = filter_input(INPUT_POST, 'faculty_id', FILTER_VALIDATE_INT) ?: 0;
$postedSubjects = $_POST['subject_id'] ?? [];

if ($facultyId <= 0) {
    http_response_code(400);
    exit('Invalid faculty ID.');
}

if (!is_array($postedSubjects)) {
    $postedSubjects = [];
}

$subjectIds = array_values(array_unique(array_filter(
    array_map('intval', $postedSubjects),
    static fn(int $id): bool => $id > 0
)));

try {
    // Verify the faculty exists.
    $facultyStmt = $conn->prepare(
        'SELECT faculty_id FROM faculty WHERE faculty_id = ? LIMIT 1'
    );
    if (!$facultyStmt) {
        throw new RuntimeException('Unable to prepare faculty validation.');
    }
    $facultyStmt->bind_param('i', $facultyId);
    $facultyStmt->execute();
    $facultyResult = $facultyStmt->get_result();
    if (!$facultyResult || $facultyResult->num_rows === 0) {
        throw new RuntimeException('Faculty not found.');
    }
    $facultyStmt->close();

    // Detect whether this installation stores a division on faculty_subjects.
    $hasMappingDivision = false;
    $columnResult = $conn->query("SHOW COLUMNS FROM faculty_subjects LIKE 'division_id'");
    if ($columnResult) {
        $hasMappingDivision = $columnResult->num_rows > 0;
        $columnResult->free();
    }

    // If subjects were selected, verify them and get their actual division IDs.
    $subjectRows = [];
    if ($subjectIds) {
        $placeholders = implode(',', array_fill(0, count($subjectIds), '?'));
        $types = str_repeat('i', count($subjectIds));

        $sql = "SELECT subject_id, division_id FROM subjects
                WHERE subject_id IN ($placeholders)";
        $subjectStmt = $conn->prepare($sql);
        if (!$subjectStmt) {
            throw new RuntimeException('Unable to prepare subject validation.');
        }
        $subjectStmt->bind_param($types, ...$subjectIds);
        $subjectStmt->execute();
        $result = $subjectStmt->get_result();

        while ($row = $result->fetch_assoc()) {
            $subjectRows[(int)$row['subject_id']] = [
                'subject_id' => (int)$row['subject_id'],
                'division_id' => isset($row['division_id']) ? (int)$row['division_id'] : 0,
            ];
        }
        $subjectStmt->close();

        if (count($subjectRows) !== count($subjectIds)) {
            throw new RuntimeException('One or more selected subjects do not exist. No mappings were changed.');
        }
    }

    $conn->begin_transaction();

    $deleteStmt = $conn->prepare(
        'DELETE FROM faculty_subjects WHERE faculty_id = ?'
    );
    if (!$deleteStmt) {
        throw new RuntimeException('Unable to prepare mapping update.');
    }
    $deleteStmt->bind_param('i', $facultyId);
    if (!$deleteStmt->execute()) {
        throw new RuntimeException('Unable to remove previous mappings.');
    }
    $deleteStmt->close();

    if ($hasMappingDivision) {
        $insertStmt = $conn->prepare(
            'INSERT INTO faculty_subjects (faculty_id, subject_id, division_id)
             VALUES (?, ?, ?)'
        );
    } else {
        $insertStmt = $conn->prepare(
            'INSERT INTO faculty_subjects (faculty_id, subject_id)
             VALUES (?, ?)'
        );
    }

    if (!$insertStmt) {
        throw new RuntimeException('Unable to prepare new subject mappings.');
    }

    foreach ($subjectRows as $subject) {
        $subjectId = $subject['subject_id'];
        $divisionId = $subject['division_id'];

        if ($hasMappingDivision) {
            // Store the subject's real division so timetable generators that
            // use division-specific mappings can find the faculty.
            $insertStmt->bind_param('iii', $facultyId, $subjectId, $divisionId);
        } else {
            $insertStmt->bind_param('ii', $facultyId, $subjectId);
        }

        if (!$insertStmt->execute()) {
            throw new RuntimeException('A subject mapping could not be saved.');
        }
    }

    $insertStmt->close();
    $conn->commit();

    header('Location: ../../dashboard.php?page=faculty_subjects&mapping_updated=1');
    exit;
} catch (Throwable $e) {
    if (isset($conn) && $conn instanceof mysqli) {
        try {
            $conn->rollback();
        } catch (Throwable $ignored) {
            // Nothing further to roll back.
        }
    }

    http_response_code(500);
    echo '<div style="font-family:Arial,sans-serif;margin:24px">';
    echo '<h3>Faculty subject mapping was not updated</h3>';
    echo '<p>' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</p>';
    echo '<p><a href="../../dashboard.php?page=faculty_subjects">Return to Faculty Subject Mapping</a></p>';
    echo '</div>';
}
?>
