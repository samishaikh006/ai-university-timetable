<?php
/**
 * Reports & Analytics - AI University Timetable System
 * Self-contained module for dashboard.php?page=reports
 */

require_once __DIR__ . '/../../config/database.php';

if (!isset($conn) || !($conn instanceof mysqli)) {
    die('Database connection is not available.');
}

error_reporting(E_ALL);
ini_set('display_errors', '1');

function tableExists(mysqli $conn, string $table): bool {
    $safe = mysqli_real_escape_string($conn, $table);
    $r = mysqli_query($conn, "SHOW TABLES LIKE '{$safe}'");
    return $r && mysqli_num_rows($r) > 0;
}

function columns(mysqli $conn, string $table): array {
    if (!tableExists($conn, $table)) return [];
    $out = [];
    $r = mysqli_query($conn, "SHOW COLUMNS FROM `{$table}`");
    if ($r) while ($row = mysqli_fetch_assoc($r)) $out[] = $row['Field'];
    return $out;
}

function pickCol(array $cols, array $candidates): ?string {
    foreach ($candidates as $c) if (in_array($c, $cols, true)) return $c;
    return null;
}

function scalar(mysqli $conn, string $sql): int {
    $r = mysqli_query($conn, $sql);
    if (!$r) return 0;
    $row = mysqli_fetch_row($r);
    return (int)($row[0] ?? 0);
}

function rows(mysqli $conn, string $sql): array {
    $r = mysqli_query($conn, $sql);
    if (!$r) return [];
    $out = [];
    while ($row = mysqli_fetch_assoc($r)) $out[] = $row;
    return $out;
}

$ttCols = columns($conn, 'timetable');
$facCols = columns($conn, 'faculty');
$subCols = columns($conn, 'subjects');
$divCols = columns($conn, 'divisions');
$deptCols = columns($conn, 'departments');
$classCols = columns($conn, 'classrooms');
$labCols = columns($conn, 'laboratories');

$ttId = pickCol($ttCols, ['timetable_id','id']);
$ttFaculty = pickCol($ttCols, ['faculty_id']);
$ttSubject = pickCol($ttCols, ['subject_id']);
$ttDivision = pickCol($ttCols, ['division_id']);
$ttClass = pickCol($ttCols, ['classroom_id','room_id']);
$ttLab = pickCol($ttCols, ['laboratory_id','lab_id']);
$ttType = pickCol($ttCols, ['type','session_type']);
$ttDay = pickCol($ttCols, ['day','day_name','weekday']);
$ttSlot = pickCol($ttCols, ['slot','lecture_slot','slot_number']);
$ttDept = pickCol($ttCols, ['department_id']);
$ttSem = pickCol($ttCols, ['semester_id']);
$ttCreated = pickCol($ttCols, ['created_at','generated_at']);

$facId = pickCol($facCols, ['faculty_id','id']);
$facName = pickCol($facCols, ['name','faculty_name']);
$subId = pickCol($subCols, ['subject_id','id']);
$subName = pickCol($subCols, ['subject_name','name']);
$subCode = pickCol($subCols, ['subject_code','code']);
$divId = pickCol($divCols, ['division_id','id']);
$divName = pickCol($divCols, ['division_name','name']);
$deptId = pickCol($deptCols, ['department_id','id']);
$deptName = pickCol($deptCols, ['department_name','name']);
$classId = pickCol($classCols, ['classroom_id','id']);
$className = pickCol($classCols, ['room_no','classroom_no','classroom_name','name']);
$labId = pickCol($labCols, ['lab_id','laboratory_id','id']);
$labName = pickCol($labCols, ['lab_no','laboratory_no','lab_name','laboratory_name','name']);

$hasTT = tableExists($conn, 'timetable');
$hasFaculty = tableExists($conn, 'faculty');
$hasSubjects = tableExists($conn, 'subjects');
$hasDivisions = tableExists($conn, 'divisions');
$hasDepartments = tableExists($conn, 'departments');
$hasClassrooms = tableExists($conn, 'classrooms');
$hasLabs = tableExists($conn, 'laboratories');

$totalDepartments = $hasDepartments ? scalar($conn, "SELECT COUNT(*) FROM departments") : 0;
$totalFaculty = $hasFaculty ? scalar($conn, "SELECT COUNT(*) FROM faculty") : 0;
$totalSubjects = $hasSubjects ? scalar($conn, "SELECT COUNT(*) FROM subjects") : 0;
$totalDivisions = $hasDivisions ? scalar($conn, "SELECT COUNT(*) FROM divisions") : 0;
$totalClassrooms = $hasClassrooms ? scalar($conn, "SELECT COUNT(*) FROM classrooms") : 0;
$totalLabs = $hasLabs ? scalar($conn, "SELECT COUNT(*) FROM laboratories") : 0;
$totalEntries = $hasTT ? scalar($conn, "SELECT COUNT(*) FROM timetable") : 0;

$report = $_GET['report'] ?? 'overview';
$allowed = ['overview','faculty','subjects','rooms','labs','divisions','conflicts'];
if (!in_array($report, $allowed, true)) $report = 'overview';

$facultyRows = [];
$subjectRows = [];
$roomRows = [];
$labRows = [];
$divisionRows = [];
$conflictRows = [];

if ($hasTT && $ttFaculty && $hasFaculty && $facId && $facName) {
    $facultyRows = rows($conn, "
        SELECT f.`{$facName}` AS faculty_name,
               COUNT(*) AS total_classes,
               SUM(CASE WHEN " . ($ttType ? "LOWER(t.`{$ttType}`) LIKE '%practical%'" : "0") . " THEN 1 ELSE 0 END) AS practicals,
               SUM(CASE WHEN " . ($ttType ? "LOWER(t.`{$ttType}`) NOT LIKE '%practical%'" : "1") . " THEN 1 ELSE 0 END) AS theory
        FROM timetable t
        INNER JOIN faculty f ON f.`{$facId}` = t.`{$ttFaculty}`
        GROUP BY f.`{$facId}`, f.`{$facName}`
        ORDER BY total_classes DESC, faculty_name ASC
    ");
}

if ($hasTT && $ttSubject && $hasSubjects && $subId && $subName) {
    $subjectRows = rows($conn, "
        SELECT s.`{$subName}` AS subject_name,
               " . ($subCode ? "s.`{$subCode}` AS subject_code," : "'' AS subject_code,") . "
               COUNT(*) AS scheduled_classes,
               SUM(CASE WHEN " . ($ttType ? "LOWER(t.`{$ttType}`) LIKE '%practical%'" : "0") . " THEN 1 ELSE 0 END) AS practicals
        FROM timetable t
        INNER JOIN subjects s ON s.`{$subId}` = t.`{$ttSubject}`
        GROUP BY s.`{$subId}`, s.`{$subName}`" . ($subCode ? ", s.`{$subCode}`" : '') . "
        ORDER BY scheduled_classes DESC, subject_name ASC
    ");
}

if ($hasTT && $ttClass && $hasClassrooms && $classId && $className) {
    $roomRows = rows($conn, "
        SELECT c.`{$className}` AS room_name, COUNT(*) AS usage_count
        FROM timetable t
        INNER JOIN classrooms c ON c.`{$classId}` = t.`{$ttClass}`
        WHERE t.`{$ttClass}` IS NOT NULL AND t.`{$ttClass}` <> 0
        GROUP BY c.`{$classId}`, c.`{$className}`
        ORDER BY usage_count DESC, room_name ASC
    ");
}

if ($hasTT && $ttLab && $hasLabs && $labId && $labName) {
    $labRows = rows($conn, "
        SELECT l.`{$labName}` AS lab_name, COUNT(*) AS usage_count
        FROM timetable t
        INNER JOIN laboratories l ON l.`{$labId}` = t.`{$ttLab}`
        WHERE t.`{$ttLab}` IS NOT NULL AND t.`{$ttLab}` <> 0
        GROUP BY l.`{$labId}`, l.`{$labName}`
        ORDER BY usage_count DESC, lab_name ASC
    ");
}

if ($hasTT && $ttDivision && $hasDivisions && $divId && $divName) {
    $divisionRows = rows($conn, "
        SELECT d.`{$divName}` AS division_name,
               COUNT(*) AS total_classes,
               COUNT(DISTINCT " . ($ttFaculty ? "t.`{$ttFaculty}`" : "t.`{$ttId}`") . ") AS faculty_count,
               COUNT(DISTINCT " . ($ttSubject ? "t.`{$ttSubject}`" : "t.`{$ttId}`") . ") AS subject_count
        FROM timetable t
        INNER JOIN divisions d ON d.`{$divId}` = t.`{$ttDivision}`
        GROUP BY d.`{$divId}`, d.`{$divName}`
        ORDER BY division_name ASC
    ");
}

// Detect duplicate timetable occupancy by faculty, room or lab at the same day/slot.
if ($hasTT && $ttDay && $ttSlot) {
    if ($ttFaculty) {
        $conflictRows = array_merge($conflictRows, rows($conn, "
            SELECT 'Faculty' AS conflict_type, t.`{$ttDay}` AS day_name, t.`{$ttSlot}` AS slot_no,
                   t.`{$ttFaculty}` AS resource_id, COUNT(*) AS duplicate_count
            FROM timetable t
            WHERE t.`{$ttFaculty}` IS NOT NULL AND t.`{$ttFaculty}` <> 0
            GROUP BY t.`{$ttDay}`, t.`{$ttSlot}`, t.`{$ttFaculty}`
            HAVING COUNT(*) > 1
        "));
    }
    if ($ttClass) {
        $conflictRows = array_merge($conflictRows, rows($conn, "
            SELECT 'Classroom' AS conflict_type, t.`{$ttDay}` AS day_name, t.`{$ttSlot}` AS slot_no,
                   t.`{$ttClass}` AS resource_id, COUNT(*) AS duplicate_count
            FROM timetable t
            WHERE t.`{$ttClass}` IS NOT NULL AND t.`{$ttClass}` <> 0
            GROUP BY t.`{$ttDay}`, t.`{$ttSlot}`, t.`{$ttClass}`
            HAVING COUNT(*) > 1
        "));
    }
    if ($ttLab) {
        $conflictRows = array_merge($conflictRows, rows($conn, "
            SELECT 'Laboratory' AS conflict_type, t.`{$ttDay}` AS day_name, t.`{$ttSlot}` AS slot_no,
                   t.`{$ttLab}` AS resource_id, COUNT(*) AS duplicate_count
            FROM timetable t
            WHERE t.`{$ttLab}` IS NOT NULL AND t.`{$ttLab}` <> 0
            GROUP BY t.`{$ttDay}`, t.`{$ttSlot}`, t.`{$ttLab}`
            HAVING COUNT(*) > 1
        "));
    }
}

$maxRoom = 0;
foreach ($roomRows as $r) $maxRoom = max($maxRoom, (int)$r['usage_count']);
$maxLab = 0;
foreach ($labRows as $r) $maxLab = max($maxLab, (int)$r['usage_count']);
?>

<style>
.reports-wrap{padding:4px 4px 30px}
.reports-head{display:flex;justify-content:space-between;align-items:flex-end;gap:20px;margin-bottom:22px}
.reports-head h1{font-size:28px;font-weight:800;margin:0;color:#17233b}
.reports-head p{margin:5px 0 0;color:#71809b}
.report-nav{display:flex;gap:8px;flex-wrap:wrap;background:#fff;padding:10px;border:1px solid #e5eaf2;border-radius:12px;margin-bottom:18px;box-shadow:0 3px 12px rgba(20,35,65,.04)}
.report-nav a{padding:9px 14px;border-radius:8px;text-decoration:none;color:#53627c;font-weight:600;font-size:13px}
.report-nav a:hover{background:#f1f5fb}.report-nav a.active{background:#2563eb;color:#fff}
.report-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px;margin-bottom:20px}
.report-card{background:#fff;border:1px solid #e5eaf2;border-radius:13px;padding:18px;box-shadow:0 4px 16px rgba(20,35,65,.05)}
.stat-label{font-size:12px;color:#71809b;font-weight:700;text-transform:uppercase;letter-spacing:.4px}.stat-value{font-size:28px;font-weight:800;color:#17233b;margin-top:6px}.stat-note{font-size:12px;color:#8a96aa;margin-top:4px}
.panel{background:#fff;border:1px solid #e5eaf2;border-radius:13px;box-shadow:0 4px 16px rgba(20,35,65,.05);overflow:hidden;margin-bottom:18px}.panel-head{padding:16px 18px;border-bottom:1px solid #e9edf4;display:flex;justify-content:space-between;align-items:center}.panel-head h3{margin:0;font-size:17px;color:#17233b;font-weight:800}.panel-head span{font-size:12px;color:#8290a8}.panel-body{padding:0 18px 18px}
.table-responsive{overflow-x:auto}.reports-table{width:100%;border-collapse:collapse;font-size:13px}.reports-table th{background:#f7f9fc;color:#66748c;text-transform:uppercase;font-size:11px;letter-spacing:.35px;padding:11px 10px;text-align:left;border-bottom:1px solid #e6ebf2}.reports-table td{padding:11px 10px;border-bottom:1px solid #edf0f5;color:#26344d}.reports-table tr:last-child td{border-bottom:0}.badge-soft{display:inline-block;padding:4px 8px;border-radius:20px;background:#eef4ff;color:#2459b8;font-size:11px;font-weight:700}
.bar-row{display:grid;grid-template-columns:180px 1fr 55px;align-items:center;gap:12px;margin:12px 0}.bar-label{font-size:13px;color:#34435d;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.bar-bg{height:9px;background:#edf1f7;border-radius:20px;overflow:hidden}.bar-fill{height:100%;background:#2563eb;border-radius:20px}.bar-value{text-align:right;font-weight:700;color:#34435d;font-size:12px}
.empty{padding:28px;text-align:center;color:#7c899e}.warning{padding:13px 15px;background:#fff8e8;border:1px solid #f5dfaa;color:#7a5a13;border-radius:9px;font-size:13px}.success{padding:13px 15px;background:#eefaf3;border:1px solid #ccebd8;color:#1e7040;border-radius:9px;font-size:13px}
@media(max-width:1000px){.report-grid{grid-template-columns:repeat(2,1fr)}}@media(max-width:600px){.report-grid{grid-template-columns:1fr}.reports-head{display:block}.bar-row{grid-template-columns:110px 1fr 40px}}
</style>

<div class="reports-wrap">
    <div class="reports-head">
        <div>
            <h1>Reports &amp; Analytics</h1>
            <p>Monitor timetable usage, faculty workload, resources and scheduling conflicts.</p>
        </div>
    </div>

    <div class="report-nav">
        <?php foreach (['overview'=>'Overview','faculty'=>'Faculty Workload','subjects'=>'Subjects','rooms'=>'Classrooms','labs'=>'Laboratories','divisions'=>'Divisions','conflicts'=>'Conflict Report'] as $key=>$label): ?>
            <a class="<?php echo $report === $key ? 'active' : ''; ?>" href="/university_timetable/dashboard.php?page=reports&amp;report=<?php echo urlencode($key); ?>"><?php echo htmlspecialchars($label); ?></a>
        <?php endforeach; ?>
    </div>

    <div class="report-grid">
        <div class="report-card"><div class="stat-label">Departments</div><div class="stat-value"><?php echo $totalDepartments; ?></div><div class="stat-note">Academic departments</div></div>
        <div class="report-card"><div class="stat-label">Faculty</div><div class="stat-value"><?php echo $totalFaculty; ?></div><div class="stat-note">Faculty members</div></div>
        <div class="report-card"><div class="stat-label">Subjects</div><div class="stat-value"><?php echo $totalSubjects; ?></div><div class="stat-note">Registered subjects</div></div>
        <div class="report-card"><div class="stat-label">Timetable Entries</div><div class="stat-value"><?php echo $totalEntries; ?></div><div class="stat-note">Currently stored sessions</div></div>
    </div>

<?php if ($report === 'overview'): ?>
    <div class="report-grid">
        <div class="report-card"><div class="stat-label">Divisions</div><div class="stat-value"><?php echo $totalDivisions; ?></div><div class="stat-note">Active timetable groups</div></div>
        <div class="report-card"><div class="stat-label">Classrooms</div><div class="stat-value"><?php echo $totalClassrooms; ?></div><div class="stat-note">Registered rooms</div></div>
        <div class="report-card"><div class="stat-label">Laboratories</div><div class="stat-value"><?php echo $totalLabs; ?></div><div class="stat-note">Registered labs</div></div>
        <div class="report-card"><div class="stat-label">Detected Conflicts</div><div class="stat-value"><?php echo count($conflictRows); ?></div><div class="stat-note">Duplicate resource slots</div></div>
    </div>

    <div class="panel"><div class="panel-head"><h3>Faculty Workload</h3><span>Scheduled sessions</span></div><div class="panel-body">
        <?php if ($facultyRows): foreach (array_slice($facultyRows,0,8) as $r): ?>
            <div class="bar-row"><div class="bar-label" title="<?php echo htmlspecialchars($r['faculty_name']); ?>"><?php echo htmlspecialchars($r['faculty_name']); ?></div><div class="bar-bg"><div class="bar-fill" style="width:<?php echo $totalEntries ? min(100, round(((int)$r['total_classes']/$totalEntries)*100)) : 0; ?>%"></div></div><div class="bar-value"><?php echo (int)$r['total_classes']; ?></div></div>
        <?php endforeach; else: ?><div class="empty">No timetable/faculty workload data available.</div><?php endif; ?>
    </div></div>

    <div class="panel"><div class="panel-head"><h3>Resource Utilization</h3><span>Current timetable</span></div><div class="panel-body">
        <div class="report-grid" style="margin:0">
            <div><div class="stat-label">Most Used Classroom</div><div class="stat-value" style="font-size:20px"><?php echo htmlspecialchars($roomRows[0]['room_name'] ?? '—'); ?></div><div class="stat-note"><?php echo (int)($roomRows[0]['usage_count'] ?? 0); ?> sessions</div></div>
            <div><div class="stat-label">Most Used Lab</div><div class="stat-value" style="font-size:20px"><?php echo htmlspecialchars($labRows[0]['lab_name'] ?? '—'); ?></div><div class="stat-note"><?php echo (int)($labRows[0]['usage_count'] ?? 0); ?> sessions</div></div>
            <div><div class="stat-label">Total Classrooms</div><div class="stat-value"><?php echo $totalClassrooms; ?></div><div class="stat-note">Registered</div></div>
            <div><div class="stat-label">Total Laboratories</div><div class="stat-value"><?php echo $totalLabs; ?></div><div class="stat-note">Registered</div></div>
        </div>
    </div></div>

    <div class="panel"><div class="panel-head"><h3>Scheduling Health</h3><span>Automatic scan</span></div><div class="panel-body">
        <?php if (count($conflictRows) === 0): ?><div class="success">No duplicate faculty, classroom or laboratory occupancy was detected in the current timetable.</div>
        <?php else: ?><div class="warning">The system detected <?php echo count($conflictRows); ?> duplicate resource slot group(s). Open the Conflict Report for details.</div><?php endif; ?>
    </div></div>

<?php elseif ($report === 'faculty'): ?>
    <div class="panel"><div class="panel-head"><h3>Faculty Workload Report</h3><span><?php echo count($facultyRows); ?> faculty with timetable entries</span></div><div class="panel-body"><div class="table-responsive"><table class="reports-table"><thead><tr><th>Faculty</th><th>Total Classes</th><th>Theory</th><th>Practical</th></tr></thead><tbody>
    <?php foreach ($facultyRows as $r): ?><tr><td><strong><?php echo htmlspecialchars($r['faculty_name']); ?></strong></td><td><span class="badge-soft"><?php echo (int)$r['total_classes']; ?></span></td><td><?php echo (int)$r['theory']; ?></td><td><?php echo (int)$r['practicals']; ?></td></tr><?php endforeach; ?>
    <?php if (!$facultyRows): ?><tr><td colspan="4" class="empty">No faculty workload data found.</td></tr><?php endif; ?></tbody></table></div></div></div>

<?php elseif ($report === 'subjects'): ?>
    <div class="panel"><div class="panel-head"><h3>Subject Schedule Report</h3><span><?php echo count($subjectRows); ?> subjects scheduled</span></div><div class="panel-body"><div class="table-responsive"><table class="reports-table"><thead><tr><th>Code</th><th>Subject</th><th>Scheduled Classes</th><th>Practicals</th></tr></thead><tbody>
    <?php foreach ($subjectRows as $r): ?><tr><td><?php echo htmlspecialchars((string)$r['subject_code']); ?></td><td><strong><?php echo htmlspecialchars($r['subject_name']); ?></strong></td><td><?php echo (int)$r['scheduled_classes']; ?></td><td><?php echo (int)$r['practicals']; ?></td></tr><?php endforeach; ?>
    <?php if (!$subjectRows): ?><tr><td colspan="4" class="empty">No subject timetable data found.</td></tr><?php endif; ?></tbody></table></div></div></div>

<?php elseif ($report === 'rooms'): ?>
    <div class="panel"><div class="panel-head"><h3>Classroom Utilization</h3><span>Sessions per classroom</span></div><div class="panel-body">
    <?php if ($roomRows): foreach ($roomRows as $r): ?><div class="bar-row"><div class="bar-label"><?php echo htmlspecialchars($r['room_name']); ?></div><div class="bar-bg"><div class="bar-fill" style="width:<?php echo $maxRoom ? round(((int)$r['usage_count']/$maxRoom)*100) : 0; ?>%"></div></div><div class="bar-value"><?php echo (int)$r['usage_count']; ?></div></div><?php endforeach; else: ?><div class="empty">No classroom utilization data found.</div><?php endif; ?></div></div>

<?php elseif ($report === 'labs'): ?>
    <div class="panel"><div class="panel-head"><h3>Laboratory Utilization</h3><span>Practical sessions per laboratory</span></div><div class="panel-body">
    <?php if ($labRows): foreach ($labRows as $r): ?><div class="bar-row"><div class="bar-label"><?php echo htmlspecialchars($r['lab_name']); ?></div><div class="bar-bg"><div class="bar-fill" style="width:<?php echo $maxLab ? round(((int)$r['usage_count']/$maxLab)*100) : 0; ?>%"></div></div><div class="bar-value"><?php echo (int)$r['usage_count']; ?></div></div><?php endforeach; else: ?><div class="empty">No laboratory utilization data found.</div><?php endif; ?></div></div>

<?php elseif ($report === 'divisions'): ?>
    <div class="panel"><div class="panel-head"><h3>Division Timetable Report</h3><span><?php echo count($divisionRows); ?> divisions with entries</span></div><div class="panel-body"><div class="table-responsive"><table class="reports-table"><thead><tr><th>Division</th><th>Total Classes</th><th>Faculty Used</th><th>Subjects Used</th></tr></thead><tbody>
    <?php foreach ($divisionRows as $r): ?><tr><td><strong><?php echo htmlspecialchars($r['division_name']); ?></strong></td><td><?php echo (int)$r['total_classes']; ?></td><td><?php echo (int)$r['faculty_count']; ?></td><td><?php echo (int)$r['subject_count']; ?></td></tr><?php endforeach; ?>
    <?php if (!$divisionRows): ?><tr><td colspan="4" class="empty">No division timetable data found.</td></tr><?php endif; ?></tbody></table></div></div></div>

<?php elseif ($report === 'conflicts'): ?>
    <div class="panel"><div class="panel-head"><h3>Conflict Report</h3><span>Same resource used in the same day/slot</span></div><div class="panel-body">
        <?php if (!$conflictRows): ?><div class="success">No duplicate faculty, classroom or laboratory occupancy was detected.</div>
        <?php else: ?><div class="warning" style="margin:16px 0">Review these entries before final timetable approval.</div><div class="table-responsive"><table class="reports-table"><thead><tr><th>Resource</th><th>Day</th><th>Slot</th><th>Resource ID</th><th>Entries</th></tr></thead><tbody>
        <?php foreach ($conflictRows as $r): ?><tr><td><strong><?php echo htmlspecialchars($r['conflict_type']); ?></strong></td><td><?php echo htmlspecialchars((string)$r['day_name']); ?></td><td><?php echo htmlspecialchars((string)$r['slot_no']); ?></td><td><?php echo (int)$r['resource_id']; ?></td><td><span class="badge-soft"><?php echo (int)$r['duplicate_count']; ?></span></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
    </div></div>
<?php endif; ?>
</div>
