<?php

include '../../config/database.php';

if (!isset($_GET['id']) || !ctype_digit((string) $_GET['id'])) {
    header('Location: ../../dashboard.php?page=subjects');
    exit();
}

$id = (int) $_GET['id'];

try {
    mysqli_begin_transaction($conn);

    // Remove faculty mappings that reference this subject first.
    $mappingStmt = mysqli_prepare(
        $conn,
        'DELETE FROM faculty_subjects WHERE subject_id = ?'
    );
    if (!$mappingStmt) {
        throw new RuntimeException('Could not prepare faculty mapping deletion.');
    }
    mysqli_stmt_bind_param($mappingStmt, 'i', $id);
    if (!mysqli_stmt_execute($mappingStmt)) {
        throw new RuntimeException('Could not delete faculty mappings.');
    }
    mysqli_stmt_close($mappingStmt);

    // Delete the subject only after its faculty mappings are removed.
    $subjectStmt = mysqli_prepare(
        $conn,
        'DELETE FROM subjects WHERE subject_id = ?'
    );
    if (!$subjectStmt) {
        throw new RuntimeException('Could not prepare subject deletion.');
    }
    mysqli_stmt_bind_param($subjectStmt, 'i', $id);
    if (!mysqli_stmt_execute($subjectStmt)) {
        throw new RuntimeException('Could not delete the subject.');
    }

    $deleted = mysqli_stmt_affected_rows($subjectStmt);
    mysqli_stmt_close($subjectStmt);

    if ($deleted < 1) {
        throw new RuntimeException('Subject not found.');
    }

    mysqli_commit($conn);
    header('Location: ../../dashboard.php?page=subjects&deleted=1');
    exit();

} catch (Throwable $e) {
    mysqli_rollback($conn);
    error_log('Subject deletion failed for subject_id ' . $id . ': ' . $e->getMessage());

    http_response_code(500);
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<title>Subject could not be deleted</title></head><body style="font-family:Arial,sans-serif;padding:24px;">';
    echo '<h2>Subject could not be deleted</h2>';
    echo '<p>The database rejected the deletion because this subject may still be used by other records, such as saved timetable entries.</p>';
    echo '<p>No partial changes were saved. Check the PHP error log for details, or return to Subject Management.</p>';
    echo '<p><a href="../../dashboard.php?page=subjects">Back to Subject Management</a></p>';
    echo '</body></html>';
}

?>
