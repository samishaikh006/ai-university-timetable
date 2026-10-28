<?php
/**
 * AJAX endpoint for manual timetable editing.
 * Returns JSON ONLY. Never include dashboard HTML in this response.
 */
ob_start();
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../../config/database.php';

function json_out(bool $success, string $message = '', array $extra = [], int $status = 200): void {
    while (ob_get_level() > 0) { ob_end_clean(); }
    http_response_code($status);
    echo json_encode(array_merge(['success'=>$success, 'message'=>$message], $extra));
    exit;
}
function fail(string $message, int $status=400): void { json_out(false, $message, [], $status); }
function input(): array {
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '', true);
    if (!is_array($data)) $data = $_POST;
    return is_array($data) ? $data : [];
}
function q(mysqli $c, string $sql, array $vals=[], string $types='') {
    $st = mysqli_prepare($c,$sql);
    if (!$st) fail('Database error: '.mysqli_error($c),500);
    if ($vals) {
        $refs=[$types]; foreach($vals as $k=>&$v) $refs[]=&$v;
        call_user_func_array([$st,'bind_param'],$refs);
    }
    if (!mysqli_stmt_execute($st)) { $e=mysqli_stmt_error($st); mysqli_stmt_close($st); fail('Database error: '.$e,500); }
    $r=mysqli_stmt_get_result($st);
    $rows=[];
    if ($r) while($row=mysqli_fetch_assoc($r)) $rows[]=$row;
    mysqli_stmt_close($st);
    return $rows;
}
function one(mysqli $c,string $sql,array $vals=[],string $types=''): ?array { $r=q($c,$sql,$vals,$types); return $r[0]??null; }
function escid(string $id): string { return preg_replace('/[^a-zA-Z0-9_]/','',$id); }

try {
    $d=input();
    $action=strtolower(trim((string)($d['action']??'')));
    if (!$action) fail('Missing action.');

    // Accept the action names used by different versions of the timetable UI.
    // The manual timetable modal may send add/save/create or update/edit/modify.
    $actionAliases = [
        'add' => 'add',
        'save' => 'add',
        'create' => 'add',
        'insert' => 'add',
        'add_lecture' => 'add',
        'addlecture' => 'add',
        'update' => 'update',
        'edit' => 'update',
        'modify' => 'update',
        'update_lecture' => 'update',
        'updatelecture' => 'update',
        'edit_lecture' => 'update',
        'editlecure' => 'update',
        'delete' => 'delete',
        'remove' => 'delete',
        'delete_lecture' => 'delete',
        'deletelecture' => 'delete',
        'get' => 'get',
        'options' => 'options',
        'faculty' => 'faculty',
        'resources' => 'resources'
    ];
    if (isset($actionAliases[$action])) {
        $action = $actionAliases[$action];
    }

    if ($action==='get') {
        $id=(int)($d['timetable_id']??0); if($id<=0) fail('Invalid timetable entry.');
        $x=one($conn,"SELECT t.timetable_id,t.department_id,t.semester_id,t.division_id,t.day,t.lecture_slot,t.subject_id,t.faculty_id,t.classroom_id,t.lab_id,t.type, d.division_name, dep.department_name, sem.semester_number, s.subject_name, s.subject_code, f.name faculty_name FROM timetable t LEFT JOIN divisions d ON d.division_id=t.division_id LEFT JOIN departments dep ON dep.department_id=t.department_id LEFT JOIN semesters sem ON sem.semester_id=t.semester_id LEFT JOIN subjects s ON s.subject_id=t.subject_id LEFT JOIN faculty f ON f.faculty_id=t.faculty_id WHERE t.timetable_id=? LIMIT 1",[$id],'i');
        if(!$x) fail('Timetable entry not found.',404);
        json_out(true,'', ['entry'=>$x]);
    }

    if ($action==='options') {
        $divisionId=(int)($d['division_id']??0);
        $tid=(int)($d['timetable_id']??0);
        if($divisionId<=0 && $tid>0){$x=one($conn,"SELECT division_id FROM timetable WHERE timetable_id=?",[$tid],'i');$divisionId=(int)($x['division_id']??0);}
        if($divisionId<=0) fail('Invalid division.');
        $div=one($conn,"SELECT d.division_id,d.division_name,d.department_id,d.semester_id FROM divisions d WHERE d.division_id=? LIMIT 1",[$divisionId],'i');
        if(!$div) fail('Division not found.',404);
        $subjects=[];
        // Current architecture: subject_divisions is authoritative.
        $has=one($conn,"SELECT 1 x FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='subject_divisions' LIMIT 1");
        if($has){
            $subjects=q($conn,"SELECT DISTINCT s.subject_id,s.subject_code,s.subject_name FROM subjects s INNER JOIN subject_divisions sd ON sd.subject_id=s.subject_id WHERE sd.division_id=? ORDER BY s.subject_name",[$divisionId],'i');
        }
        if(!$subjects){
            $subjects=q($conn,"SELECT subject_id,subject_code,subject_name FROM subjects WHERE division_id=? ORDER BY subject_name",[$divisionId],'i');
        }
        $out=[]; foreach($subjects as $s){$out[]=['id'=>(int)$s['subject_id'],'label'=>trim((string)($s['subject_code']??''))!==''?((string)$s['subject_code'].' — '.$s['subject_name']):$s['subject_name']];}
        json_out(true,'',['division_name'=>$div['division_name'],'division_id'=>$divisionId,'subjects'=>$out]);
    }

    if ($action==='faculty') {
        $sid=(int)($d['subject_id']??0); $did=(int)($d['division_id']??0);
        if($sid<=0) fail('Invalid subject.');
        if($did<=0) fail('Select a course/division before choosing faculty.');
        $rows=[];
        $mappingTable=one($conn,"SELECT 1 x FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='faculty_subjects' LIMIT 1");
        if($mappingTable){
            // The manual timetable merges duplicate division records with the same
            // displayed course name (for example, duplicate FYIT rows). Include
            // mappings attached to any equivalent division record, not just the
            // primary ID used by the visible timetable column.
            $rows=q($conn,"SELECT DISTINCT f.faculty_id,f.name
                FROM faculty_subjects fs
                INNER JOIN faculty f ON f.faculty_id=fs.faculty_id
                INNER JOIN divisions mapped_div ON mapped_div.division_id=fs.division_id
                INNER JOIN divisions selected_div ON selected_div.division_id=?
                WHERE fs.subject_id=?
                  AND (
                    fs.division_id=?
                    OR UPPER(REPLACE(REPLACE(TRIM(mapped_div.division_name),' ',''),'-',''))
                       = UPPER(REPLACE(REPLACE(TRIM(selected_div.division_name),' ',''),'-',''))
                  )
                ORDER BY f.name",[$did,$sid,$did],'iii');
        } else {
            // Legacy fallback only when the division-level mapping table does not exist.
            $subjectFaculty=one($conn,"SELECT faculty_id FROM subjects WHERE subject_id=? LIMIT 1",[$sid],'i');
            $directFacultyId=(int)($subjectFaculty['faculty_id']??0);
            if($directFacultyId>0){
                $direct=one($conn,"SELECT faculty_id,name FROM faculty WHERE faculty_id=? LIMIT 1",[$directFacultyId],'i');
                if($direct)$rows=[$direct];
            }
        }
        $out=[]; foreach($rows as $r)$out[]=['id'=>(int)$r['faculty_id'],'label'=>$r['name']];
        if(!$out) fail('No faculty is mapped to this subject for the selected course/division. Map a teacher for this specific division first.');
        json_out(true,'',['faculty'=>$out]);
    }

    if ($action==='resources') {
        $rt=strtolower(trim((string)($d['resource_type']??'classroom')));
        if($rt==='laboratory'){
            $rows=q($conn,"SELECT lab_id,lab_no,lab_name FROM laboratories WHERE status='Active' ORDER BY lab_no,lab_name");
            $out=[];foreach($rows as $r)$out[]=['id'=>(int)$r['lab_id'],'label'=>trim((string)$r['lab_no'])!==''?('Lab '.$r['lab_no'].' — '.($r['lab_name']??'')):($r['lab_name']??'Laboratory')];
        }else{
            $rows=q($conn,"SELECT room_id,room_no,room_name FROM classrooms WHERE status='Active' ORDER BY room_no,room_name");
            $out=[];foreach($rows as $r)$out[]=['id'=>(int)$r['room_id'],'label'=>trim((string)$r['room_no'])!==''?('Room '.$r['room_no'].' — '.($r['room_name']??'')):($r['room_name']??'Classroom')];
        }
        json_out(true,'',['resources'=>$out]);
    }

    if ($action === 'add_timetable_entry') $action = 'add';
    if ($action === 'save_timetable_edit') $action = 'update';
    if (!in_array($action,['add','update','delete'],true)) fail('Unknown action.');

    if($action==='delete'){
        $id=(int)($d['timetable_id']??0);if($id<=0)fail('Invalid timetable entry.');
        $mergeTableExists = one($conn, "SELECT 1 x FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='manual_timetable_merge_groups' LIMIT 1");
        if ($mergeTableExists) q($conn, 'DELETE FROM manual_timetable_merge_groups WHERE timetable_id=?', [$id], 'i');
        $st=mysqli_prepare($conn,"DELETE FROM timetable WHERE timetable_id=?"); if(!$st)fail(mysqli_error($conn),500); mysqli_stmt_bind_param($st,'i',$id); if(!mysqli_stmt_execute($st))fail(mysqli_stmt_error($st),500); mysqli_stmt_close($st);
        json_out(true,'Timetable entry deleted successfully.');
    }

    $id=(int)($d['timetable_id']??0); $day=trim((string)($d['day']??'')); $slot=(int)($d['lecture_slot']??0); $divisionId=(int)($d['division_id']??0); $subjectId=(int)($d['subject_id']??0); $facultyId=(int)($d['faculty_id']??0); $type=ucfirst(strtolower(trim((string)($d['type']??'Theory'))));
    // Accept both the new resource_id/resource_type format and the older classroom_id/lab_id format.
    $resourceType=strtolower(trim((string)($d['resource_type']??'')));
    if ($resourceType !== 'classroom' && $resourceType !== 'laboratory') {
        $resourceType = $type === 'Practical' ? 'laboratory' : 'classroom';
    }
    $resourceId=(int)($d['resource_id']??0);
    if ($resourceId <= 0) {
        $resourceId = $type === 'Practical' ? (int)($d['lab_id']??0) : (int)($d['classroom_id']??0);
    }
    if($action==='update' && $id<=0)fail('Invalid timetable entry.');
    if($divisionId<=0||$subjectId<=0||$facultyId<=0||$slot<=0||$day==='')fail('Missing timetable information.');
    if(!in_array($type,['Theory','Practical'],true))fail('Invalid class type.');
    if(!in_array($resourceType,['classroom','laboratory'],true)||$resourceId<=0)fail('Please select a valid resource.');
    if(($type==='Practical')!==($resourceType==='laboratory'))fail('Practical classes require a laboratory; lectures require a classroom.');

    $div=one($conn,"SELECT division_id,division_name,department_id,semester_id FROM divisions WHERE division_id=?",[$divisionId],'i');if(!$div)fail('Division not found.',404);
    $subject=one($conn,"SELECT subject_id,subject_name,subject_code FROM subjects WHERE subject_id=?",[$subjectId],'i');if(!$subject)fail('Subject not found.',404);
    $mapped=one($conn,"SELECT 1 x FROM subject_divisions sd INNER JOIN divisions mapped_div ON mapped_div.division_id=sd.division_id WHERE sd.subject_id=? AND (sd.division_id=? OR UPPER(REPLACE(REPLACE(TRIM(mapped_div.division_name),' ',''),'-',''))=UPPER(REPLACE(REPLACE(TRIM(?),' ',''),'-',''))) LIMIT 1",[$subjectId,$divisionId,$div['division_name']],'iis');
    if(!$mapped){$mapped=one($conn,"SELECT 1 x FROM subjects s WHERE s.subject_id=? AND (s.division_id=? OR s.division_id IN (SELECT d2.division_id FROM divisions d2 WHERE UPPER(REPLACE(REPLACE(TRIM(d2.division_name),' ',''),'-',''))=UPPER(REPLACE(REPLACE(TRIM(?),' ',''),'-','')))) LIMIT 1",[$subjectId,$divisionId,$div['division_name']],'iis');}
    if(!$mapped)fail('The selected subject is not mapped to '.$div['division_name'].'.');
    $fm=one($conn,"SELECT DISTINCT f.faculty_id,f.name FROM faculty_subjects fs INNER JOIN faculty f ON f.faculty_id=fs.faculty_id INNER JOIN divisions mapped_div ON mapped_div.division_id=fs.division_id WHERE fs.subject_id=? AND fs.faculty_id=? AND (fs.division_id=? OR UPPER(REPLACE(REPLACE(TRIM(mapped_div.division_name),' ',''),'-',''))=UPPER(REPLACE(REPLACE(TRIM(?),' ',''),'-',''))) LIMIT 1",[$subjectId,$facultyId,$divisionId,$div['division_name']],'iiis');if(!$fm)fail('Selected faculty is not mapped to this subject for '.$div['division_name'].'.');
    if($resourceType==='classroom'){
        $res=one($conn,"SELECT room_id,room_no,room_name FROM classrooms WHERE room_id=? AND status='Active'",[$resourceId],'i');if(!$res)fail('Selected classroom is not active or does not exist.');
        $resourceLabel='Room '.($res['room_no']??$resourceId);
    }else{
        $res=one($conn,"SELECT lab_id,lab_no,lab_name FROM laboratories WHERE lab_id=? AND status='Active'",[$resourceId],'i');if(!$res)fail('Selected laboratory is not active or does not exist.');
        $resourceLabel='Lab '.($res['lab_no']??$resourceId);
    }

    /*
     * IMPORTANT: the manual builder may submit an entry as "add" when its
     * browser draft has no timetable_id, even though this division/day/slot
     * already exists in MySQL from an earlier save. Reuse that row as the
     * update target instead of treating the old entry as a conflict with
     * itself. Resource/faculty conflicts with OTHER divisions are still
     * checked below, and the practical continuation check remains in force.
     */
    if ($action === 'add') {
        $existingDivisionSlot = one(
            $conn,
            "SELECT timetable_id
             FROM timetable
             WHERE division_id=? AND day=? AND lecture_slot=?
             ORDER BY timetable_id DESC
             LIMIT 1",
            [$divisionId, $day, $slot],
            'isi'
        );
        if ($existingDivisionSlot) {
            $id = (int)$existingDivisionSlot['timetable_id'];
            $action = 'update';
        }
    }

    // Exact-slot conflict report. Shared-resource exceptions apply only to rows
    // explicitly registered in the same merge group; normal conflicts remain blocked.
    $mergeGroup = trim((string)($d['merge_group'] ?? ''));
    $mergedSession = !empty($d['merged_session']) && $mergeGroup !== '';
    if ($mergedSession) {
        $createMergeTable = "CREATE TABLE IF NOT EXISTS manual_timetable_merge_groups (
            timetable_id INT NOT NULL PRIMARY KEY,
            merge_group VARCHAR(100) NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_manual_merge_group (merge_group)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        if (!mysqli_query($conn, $createMergeTable)) fail('Could not initialize shared-lecture support: '.mysqli_error($conn), 500);
    }
    $excludeSql=$id>0?' AND t.timetable_id<>?':'';
    $mergeJoinSql = $mergedSession ? ' LEFT JOIN manual_timetable_merge_groups mg ON mg.timetable_id=t.timetable_id' : '';
    $mergeExemptionSql = $mergedSession
        ? ' AND NOT (COALESCE(mg.merge_group, \'\')=? AND t.division_id<>? AND t.subject_id=? AND t.faculty_id=? AND t.type=? AND ((?=1 AND t.classroom_id=?) OR (?=1 AND t.lab_id=?)))'
        : '';
    $confVals=[$day,$slot,$divisionId,$facultyId,$resourceType==='classroom'?1:0,$resourceId,$resourceType==='laboratory'?1:0,$resourceId];
    $confTypes='siiiiiii';
    if ($mergedSession) {
        array_push($confVals,$mergeGroup,$divisionId,$subjectId,$facultyId,$type,$resourceType==='classroom'?1:0,$resourceId,$resourceType==='laboratory'?1:0,$resourceId);
        $confTypes.='siiisiiii';
    }
    if($id>0){$confVals[]=$id;$confTypes.='i';}
    $conf=one($conn,"SELECT t.timetable_id,t.department_id,t.semester_id,t.division_id,t.day,t.lecture_slot,t.subject_id,t.faculty_id,t.classroom_id,t.lab_id,t.type,d.division_name,s.subject_name,f.name faculty_name,c.room_no,l.lab_no FROM timetable t LEFT JOIN divisions d ON d.division_id=t.division_id LEFT JOIN subjects s ON s.subject_id=t.subject_id LEFT JOIN faculty f ON f.faculty_id=t.faculty_id LEFT JOIN classrooms c ON c.room_id=t.classroom_id LEFT JOIN laboratories l ON l.lab_id=t.lab_id $mergeJoinSql WHERE t.day=? AND t.lecture_slot=? AND (t.division_id=? OR t.faculty_id=? OR (?=1 AND t.classroom_id=?) OR (?=1 AND t.lab_id=?)) $mergeExemptionSql $excludeSql ORDER BY t.timetable_id LIMIT 1",$confVals,$confTypes);
    if($conf){
        $confResourceId = $resourceType === 'classroom'
            ? (int)($conf['classroom_id'] ?? 0)
            : (int)($conf['lab_id'] ?? 0);
        $sameExistingEntry =
            (int)$conf['division_id'] === $divisionId &&
            (int)$conf['subject_id'] === $subjectId &&
            (int)$conf['faculty_id'] === $facultyId &&
            strcasecmp(trim((string)($conf['type'] ?? '')), trim($type)) === 0 &&
            $confResourceId === $resourceId;
        if ($sameExistingEntry) {
            json_out(true, 'Timetable entry already saved.', [
                'timetable_id' => (int)$conf['timetable_id'],
                'already_saved' => true
            ]);
        }
        $reason=[];
        if((int)$conf['division_id']===$divisionId)$reason[]='division '.$div['division_name'].' is already occupied';
        if((int)$conf['faculty_id']===$facultyId)$reason[]='faculty '.$fm['name'].' is already assigned';
        if($resourceType==='classroom' && (int)($conf['classroom_id']??0)===$resourceId)$reason[]=$resourceLabel.' is already occupied';
        if($resourceType==='laboratory' && (int)($conf['lab_id']??0)===$resourceId)$reason[]=$resourceLabel.' is already occupied';
        $where=implode(' and ',$reason);
        $existing=$conf['subject_name']??'another class';
        $existingDiv=$conf['division_name']??'another division';
        fail('Cannot save this class. '.$where.'. Existing entry: '.$existing.' ('.$existingDiv.') at '.$day.', Slot '.$slot.'.',409);
    }

    // Practical occupies two consecutive slots. The next-slot record may be
    // the continuation of this very same practical block; permit that exact
    // continuation, but reject any different division/subject/faculty/lab use.
    if($type==='Practical'){
        $next=$slot+1;
        $conf2=one($conn,"SELECT t.timetable_id,t.division_id,t.subject_id,t.faculty_id,t.classroom_id,t.lab_id,t.type,d.division_name,s.subject_name,f.name faculty_name,c.room_no,l.lab_no
            FROM timetable t
            LEFT JOIN divisions d ON d.division_id=t.division_id
            LEFT JOIN subjects s ON s.subject_id=t.subject_id
            LEFT JOIN faculty f ON f.faculty_id=t.faculty_id
            LEFT JOIN classrooms c ON c.room_id=t.classroom_id
            LEFT JOIN laboratories l ON l.lab_id=t.lab_id
            WHERE t.day=? AND t.lecture_slot=? AND (t.division_id=? OR t.faculty_id=? OR t.lab_id=?)
            $excludeSql LIMIT 1",
            [$day,$next,$divisionId,$facultyId,$resourceId,...($id>0?[$id]:[])],
            'siiii'.($id>0?'i':''));
        if($conf2){
            $samePracticalContinuation =
                (int)$conf2['division_id'] === $divisionId &&
                (int)$conf2['subject_id'] === $subjectId &&
                (int)$conf2['faculty_id'] === $facultyId &&
                strcasecmp(trim((string)$conf2['type']), 'Practical') === 0 &&
                (int)($conf2['lab_id'] ?? 0) === $resourceId;
            if(!$samePracticalContinuation){
                fail('Cannot save this practical. Slot '.$next.' is already occupied by '.$conf2['subject_name'].' ('.$conf2['division_name'].') or its faculty/laboratory is busy.',409);
            }
        }
    }

    if($action==='update'){
        $st=mysqli_prepare($conn,"UPDATE timetable SET department_id=?, semester_id=?, division_id=?, subject_id=?, faculty_id=?, classroom_id=?, lab_id=?, day=?, lecture_slot=?, type=? WHERE timetable_id=?");
        if(!$st)fail(mysqli_error($conn),500);
        $classroom=$resourceType==='classroom'?$resourceId:null;$lab=$resourceType==='laboratory'?$resourceId:null;
        mysqli_stmt_bind_param($st,'iiiiiiisisi',$div['department_id'],$div['semester_id'],$divisionId,$subjectId,$facultyId,$classroom,$lab,$day,$slot,$type,$id);
        if(!mysqli_stmt_execute($st))fail(mysqli_stmt_error($st),500);mysqli_stmt_close($st);
        if ($mergedSession) {
            $mergeStmt = mysqli_prepare($conn, 'INSERT INTO manual_timetable_merge_groups (timetable_id, merge_group) VALUES (?, ?) ON DUPLICATE KEY UPDATE merge_group=VALUES(merge_group)');
            if (!$mergeStmt) fail(mysqli_error($conn), 500);
            mysqli_stmt_bind_param($mergeStmt, 'is', $id, $mergeGroup);
            if (!mysqli_stmt_execute($mergeStmt)) fail(mysqli_stmt_error($mergeStmt), 500);
            mysqli_stmt_close($mergeStmt);
        } else {
            $mergeTableExists = one($conn, "SELECT 1 x FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='manual_timetable_merge_groups' LIMIT 1");
            if ($mergeTableExists) q($conn, 'DELETE FROM manual_timetable_merge_groups WHERE timetable_id=?', [$id], 'i');
        }
        json_out(true,'Timetable entry updated successfully.',['timetable_id'=>$id]);
    }

    $st=mysqli_prepare($conn,"INSERT INTO timetable (department_id,semester_id,division_id,subject_id,faculty_id,classroom_id,lab_id,day,lecture_slot,type) VALUES (?,?,?,?,?,?,?,?,?,?)");
    if(!$st)fail(mysqli_error($conn),500);
    $classroom=$resourceType==='classroom'?$resourceId:null;$lab=$resourceType==='laboratory'?$resourceId:null;
    mysqli_stmt_bind_param($st,'iiiiiiisis',$div['department_id'],$div['semester_id'],$divisionId,$subjectId,$facultyId,$classroom,$lab,$day,$slot,$type);
    if(!mysqli_stmt_execute($st))fail(mysqli_stmt_error($st),500);mysqli_stmt_close($st);
    $newTimetableId = (int)mysqli_insert_id($conn);
    if ($mergedSession) {
        $mergeStmt = mysqli_prepare($conn, 'INSERT INTO manual_timetable_merge_groups (timetable_id, merge_group) VALUES (?, ?) ON DUPLICATE KEY UPDATE merge_group=VALUES(merge_group)');
        if (!$mergeStmt) fail(mysqli_error($conn), 500);
        mysqli_stmt_bind_param($mergeStmt, 'is', $newTimetableId, $mergeGroup);
        if (!mysqli_stmt_execute($mergeStmt)) fail(mysqli_stmt_error($mergeStmt), 500);
        mysqli_stmt_close($mergeStmt);
    }
    json_out(true,'Lecture added successfully.',['timetable_id'=>$newTimetableId]);
} catch(Throwable $e){ fail('Server error: '.$e->getMessage(),500); }
