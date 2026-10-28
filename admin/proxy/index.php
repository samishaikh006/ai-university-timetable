<?php

declare(strict_types=1);



/*

 * AI University Timetable System

 * Proxy Management

 *

 * Uses:

 *   timetable

 *   proxy_assignments

 *   divisions

 *   subjects

 *   faculty

 *

 * IMPORTANT:

 * timetable must have:

 *   generation_method

 *   timetable_group

 *

 * generation_method = Manual / Genetic Algorithm

 */



require_once __DIR__ . '/../../config/database.php';

/* Store the replacement room/lab with each proxy assignment. */
try {
    $proxyColumns = [];
    $colResult = mysqli_query($conn, "SHOW COLUMNS FROM proxy_assignments");
    if ($colResult) {
        while ($col = mysqli_fetch_assoc($colResult)) $proxyColumns[$col['Field']] = true;
    }
    if (!isset($proxyColumns['proxy_classroom_id'])) {
        mysqli_query($conn, "ALTER TABLE proxy_assignments ADD COLUMN proxy_classroom_id INT NULL DEFAULT NULL");
    }
    if (!isset($proxyColumns['proxy_lab_id'])) {
        mysqli_query($conn, "ALTER TABLE proxy_assignments ADD COLUMN proxy_lab_id INT NULL DEFAULT NULL");
    }
} catch (Throwable $e) {
    // The page remains viewable; assigning a selected resource will show a save error if migration is unavailable.
}



if (session_status() !== PHP_SESSION_ACTIVE) {

    session_start();

}



function proxy_e(string $value): string

{

    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

}



function proxy_redirect(string $message, string $type = 'success'): void

{

    $url = '/university_timetable/dashboard.php?page=proxy'

        . '&msg=' . rawurlencode($message)

        . '&msg_type=' . rawurlencode($type);



    echo '<script>';

    echo 'window.location.href = ' . json_encode($url) . ';';

    echo '</script>';



    echo '<noscript>';

    echo '<meta http-equiv="refresh" content="0;url='

        . htmlspecialchars($url, ENT_QUOTES, 'UTF-8')

        . '">';

    echo '</noscript>';



    exit;

}



$message = trim((string)($_GET['msg'] ?? ''));

$messageType = $_GET['msg_type'] ?? 'success';



if (!in_array($messageType, ['success','danger','warning','info'], true)) {

    $messageType = 'success';

}



/* -------------------------------------------------------------

   AJAX: Return timetable entries for selected source/division/day

\------------------------------------------------------------- */

if (isset($_GET['ajax']) && $_GET['ajax'] === 'timetables') {
    while (ob_get_level() > 0) { ob_end_clean(); }
    header('Content-Type: application/json; charset=utf-8');
    try {
        $source = trim((string)($_GET['source'] ?? ''));
        if (!in_array($source, ['Manual', 'Genetic Algorithm'], true)) {
            echo json_encode(['success' => false, 'error' => 'Select a valid timetable source.']);
            exit;
        }
        $sourceCondition = $source === 'Manual'
            ? "(generation_method = 'Manual' OR generation_method IS NULL OR generation_method = '')"
            : "generation_method = 'Genetic Algorithm'";
        $sql = "SELECT
                    COALESCE(NULLIF(TRIM(timetable_group), ''), '__LEGACY__') AS group_key,
                    COUNT(*) AS entry_count,
                    COUNT(DISTINCT division_id) AS division_count,
                    MIN(timetable_id) AS first_id,
                    MAX(timetable_id) AS last_id
                FROM timetable
                WHERE {$sourceCondition}
                GROUP BY COALESCE(NULLIF(TRIM(timetable_group), ''), '__LEGACY__')
                ORDER BY MAX(timetable_id) DESC";
        $result = mysqli_query($conn, $sql);
        if (!$result) {
            echo json_encode(['success' => false, 'error' => 'Could not load saved timetables: ' . mysqli_error($conn)]);
            exit;
        }
        $rows = [];
        while ($row = mysqli_fetch_assoc($result)) {
            $key = (string)$row['group_key'];
            $row['label'] = $key === '__LEGACY__'
                ? 'Older / unnamed saved timetable (IDs ' . $row['first_id'] . '–' . $row['last_id'] . ')'
                : $key;
            $rows[] = $row;
        }
        echo json_encode(['success' => true, 'rows' => $rows]);
        exit;
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        exit;
    }
}

if (isset($_GET['ajax']) && $_GET['ajax'] === 'entries') {
    /* This endpoint is also called directly by fetch(), so it must return JSON only. */
    while (ob_get_level() > 0) { ob_end_clean(); }
    header('Content-Type: application/json; charset=utf-8');

    try {
        $source = trim((string)($_GET['source'] ?? ''));
        $divisionId = (int)($_GET['division_id'] ?? 0);
        $day = trim((string)($_GET['day'] ?? ''));
        $timetableGroup = trim((string)($_GET['timetable_group'] ?? ''));

        if (!in_array($source, ['Manual', 'Genetic Algorithm'], true) || $divisionId < 0 || $day === '' || $timetableGroup === '') {
            echo json_encode(['success' => false, 'error' => 'Select a timetable, division option, and day.']);
            exit;
        }

        /* Older untagged entries are exposed under Manual so existing saved manual
           timetables remain usable. Explicitly tagged GA entries stay separate. */
        if ($source === 'Genetic Algorithm') {
            $sourceCondition = "t.generation_method = 'Genetic Algorithm'";
        } else {
            $sourceCondition = "(t.generation_method = 'Manual' OR t.generation_method IS NULL OR t.generation_method = '')";
        }

        $sql = "SELECT
                    t.timetable_id, t.section, t.day, t.lecture_slot,
                    t.subject_id, t.faculty_id, t.classroom_id, t.lab_id,
                    t.type, t.generation_method, t.timetable_group,
                    d.division_name, s.subject_code, s.subject_name,
                    f.name AS faculty_name
                FROM timetable t
                LEFT JOIN divisions d ON d.division_id = t.division_id
                LEFT JOIN subjects s ON s.subject_id = t.subject_id
                LEFT JOIN faculty f ON f.faculty_id = t.faculty_id
                WHERE (? = 0 OR t.division_id = ?)
                  AND LOWER(TRIM(t.day)) = LOWER(TRIM(?))
                  AND {$sourceCondition}
                  AND (
                    (? = '__LEGACY__' AND (t.timetable_group IS NULL OR TRIM(t.timetable_group) = ''))
                    OR (? <> '__LEGACY__' AND TRIM(t.timetable_group) = ?)
                  )
                ORDER BY CAST(t.lecture_slot AS UNSIGNED), t.timetable_id";

        $stmt = mysqli_prepare($conn, $sql);
        if (!$stmt) {
            echo json_encode(['success' => false, 'error' => 'Could not prepare timetable query: ' . mysqli_error($conn)]);
            exit;
        }

        mysqli_stmt_bind_param($stmt, 'iissss', $divisionId, $divisionId, $day, $timetableGroup, $timetableGroup, $timetableGroup);
        if (!mysqli_stmt_execute($stmt)) {
            $err = mysqli_stmt_error($stmt);
            mysqli_stmt_close($stmt);
            echo json_encode(['success' => false, 'error' => 'Timetable query failed: ' . $err]);
            exit;
        }

        $result = mysqli_stmt_get_result($stmt);
        $rows = [];
        if ($result) {
            while ($row = mysqli_fetch_assoc($result)) {
                $rows[] = $row;
            }
        }
        mysqli_stmt_close($stmt);

        echo json_encode(['success' => true, 'rows' => $rows]);
        exit;
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        exit;
    }
}


/* -------------------------------------------------------------
   AJAX: Active proxy faculty overrides for the Manual Timetable
------------------------------------------------------------- */
if (isset($_GET['ajax']) && $_GET['ajax'] === 'manual_proxy_overrides') {
    while (ob_get_level() > 0) { ob_end_clean(); }
    header('Content-Type: application/json; charset=utf-8');
    try {
        $sql = "
            SELECT p.timetable_id, p.proxy_date, p.time_slot,
                   p.proxy_classroom_id, p.proxy_lab_id,
                   f.name AS proxy_faculty_name,
                   p.proxy_faculty_id
            FROM proxy_assignments p
            LEFT JOIN faculty f ON f.faculty_id = p.proxy_faculty_id
            WHERE p.status = 'Assigned'
            ORDER BY p.proxy_id DESC
        ";
        $result = mysqli_query($conn, $sql);
        if (!$result) {
            echo json_encode(['success' => false, 'error' => mysqli_error($conn)]);
            exit;
        }
        $overrides = [];
        while ($row = mysqli_fetch_assoc($result)) {
            $id = (string)(int)$row['timetable_id'];
            if ((int)$id <= 0 || isset($overrides[$id])) continue;
            $overrides[$id] = [
                'faculty_id' => (int)$row['proxy_faculty_id'],
                'faculty_name' => (string)($row['proxy_faculty_name'] ?? ''),
                'proxy_date' => (string)$row['proxy_date'],
                'time_slot' => (string)$row['time_slot'],
                'classroom_id' => (int)($row['proxy_classroom_id'] ?? 0),
                'lab_id' => (int)($row['proxy_lab_id'] ?? 0)
            ];
        }
        echo json_encode(['success' => true, 'overrides' => $overrides]);
        exit;
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        exit;
    }
}

/* -------------------------------------------------------------
   AJAX: Faculty + classroom/lab availability
------------------------------------------------------------- */
if (isset($_GET['ajax']) && $_GET['ajax'] === 'availability') {

    header('Content-Type: application/json; charset=utf-8');

    try {
        $day = trim((string)($_GET['day'] ?? ''));
        $slot = trim((string)($_GET['slot'] ?? ''));
        $type = trim((string)($_GET['type'] ?? 'Theory'));
        $proxyDate = trim((string)($_GET['proxy_date'] ?? ''));
        $originalFacultyId = (int)($_GET['original_faculty_id'] ?? 0);

        if ($day === '' || $slot === '') {
            echo json_encode(['success' => false, 'error' => 'Day and lecture slot are required.']);
            exit;
        }

        /* Faculty occupied by the selected recurring timetable slot. */
        $busyFaculty = [];
        $stmt = mysqli_prepare($conn, "
            SELECT DISTINCT faculty_id
            FROM timetable
            WHERE day = ?
              AND lecture_slot = ?
              AND faculty_id IS NOT NULL
              AND faculty_id > 0
        ");
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, 'ss', $day, $slot);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);
            while ($r = mysqli_fetch_assoc($result)) {
                $busyFaculty[(int)$r['faculty_id']] = true;
            }
            mysqli_stmt_close($stmt);
        }

        /* Faculty already assigned as Proxy on the actual proxy date/time. */
        $busyProxyFaculty = [];
        if ($proxyDate !== '') {
            $stmt = mysqli_prepare($conn, "
                SELECT DISTINCT proxy_faculty_id
                FROM proxy_assignments
                WHERE proxy_date = ?
                  AND time_slot = ?
                  AND status = 'Assigned'
                  AND proxy_faculty_id IS NOT NULL
            ");
            if ($stmt) {
                mysqli_stmt_bind_param($stmt, 'ss', $proxyDate, $slot);
                mysqli_stmt_execute($stmt);
                $result = mysqli_stmt_get_result($stmt);
                while ($r = mysqli_fetch_assoc($result)) {
                    $busyProxyFaculty[(int)$r['proxy_faculty_id']] = true;
                }
                mysqli_stmt_close($stmt);
            }
        }

        $faculty = [];
        $result = mysqli_query($conn, "SELECT faculty_id, name FROM faculty ORDER BY name");
        if ($result) {
            while ($r = mysqli_fetch_assoc($result)) {
                $id = (int)$r['faculty_id'];
                $isOriginal = $id === $originalFacultyId;
                $isBusy = isset($busyFaculty[$id]) || isset($busyProxyFaculty[$id]);

                $status = $isOriginal ? 'Original' : ($isBusy ? 'Busy' : 'Available');
                $reason = $isOriginal
                    ? 'Original faculty'
                    : ($isBusy
                        ? 'Already occupied at this time'
                        : 'Free at this time');

                $faculty[] = [
                    'faculty_id' => $id,
                    'name' => (string)$r['name'],
                    'status' => $status,
                    'reason' => $reason,
                    'available' => !$isOriginal && !$isBusy
                ];
            }
        }

        /* Resource helper: discover ID/name columns without assuming a single schema. */
        $loadResources = static function ($conn, string $table, array $idCandidates, array $nameCandidates): array {
            $resources = [];
            try {
                $result = mysqli_query($conn, "SELECT * FROM `" . $table . "`");
                if (!$result) return $resources;

                while ($row = mysqli_fetch_assoc($result)) {
                    $id = null;
                    foreach ($idCandidates as $key) {
                        if (array_key_exists($key, $row) && $row[$key] !== null && $row[$key] !== '') {
                            $id = (int)$row[$key];
                            break;
                        }
                    }
                    if ($id === null || $id <= 0) continue;

                    $name = '';
                    foreach ($nameCandidates as $key) {
                        if (array_key_exists($key, $row) && trim((string)$row[$key]) !== '') {
                            $name = trim((string)$row[$key]);
                            break;
                        }
                    }

                    if (array_key_exists('status', $row) && strcasecmp((string)$row['status'], 'Active') !== 0) {
                        continue;
                    }

                    $resources[$id] = [
                        'id' => $id,
                        'name' => $name !== '' ? $name : 'ID: ' . $id
                    ];
                }
            } catch (Throwable $e) {
                return [];
            }
            return array_values($resources);
        };

        /* Always display both classrooms and laboratories for Theory and Practical. */
        $loadResourceStatus = static function (
            $conn,
            string $table,
            string $resourceColumn,
            array $idCandidates,
            array $nameCandidates,
            string $day,
            string $slot
        ) use ($loadResources): array {
            $resources = $loadResources($conn, $table, $idCandidates, $nameCandidates);
            $busy = [];
            $stmt = mysqli_prepare($conn, "
                SELECT DISTINCT {$resourceColumn} AS resource_id
                FROM timetable
                WHERE day = ? AND lecture_slot = ?
                  AND {$resourceColumn} IS NOT NULL AND {$resourceColumn} > 0
            ");
            if ($stmt) {
                mysqli_stmt_bind_param($stmt, 'ss', $day, $slot);
                mysqli_stmt_execute($stmt);
                $result = mysqli_stmt_get_result($stmt);
                while ($r = mysqli_fetch_assoc($result)) $busy[(int)$r['resource_id']] = true;
                mysqli_stmt_close($stmt);
            }

            /* Include timetable-referenced resources even if they are missing from the resource table. */
            $stmt = mysqli_prepare($conn, "
                SELECT DISTINCT {$resourceColumn} AS resource_id
                FROM timetable
                WHERE day = ? AND lecture_slot = ?
                  AND {$resourceColumn} IS NOT NULL AND {$resourceColumn} > 0
            ");
            if ($stmt) {
                mysqli_stmt_bind_param($stmt, 'ss', $day, $slot);
                mysqli_stmt_execute($stmt);
                $result = mysqli_stmt_get_result($stmt);
                $known = [];
                foreach ($resources as $item) $known[(int)$item['id']] = true;
                while ($r = mysqli_fetch_assoc($result)) {
                    $id = (int)$r['resource_id'];
                    if ($id > 0 && !isset($known[$id])) {
                        $resources[] = ['id' => $id, 'name' => 'ID: ' . $id];
                        $known[$id] = true;
                    }
                }
                mysqli_stmt_close($stmt);
            }

            foreach ($resources as &$resource) {
                $resource['status'] = isset($busy[(int)$resource['id']]) ? 'Occupied' : 'Available';
                $resource['available'] = $resource['status'] === 'Available';
            }
            unset($resource);
            return $resources;
        };

        $classrooms = $loadResourceStatus(
            $conn, 'classrooms', 'classroom_id',
            ['classroom_id', 'room_id', 'id'],
            ['room_number', 'room_name', 'classroom_name', 'name'],
            $day, $slot
        );
        $laboratories = $loadResourceStatus(
            $conn, 'laboratories', 'lab_id',
            ['lab_id', 'laboratory_id', 'id'],
            ['lab_name', 'laboratory_name', 'name', 'lab_number'],
            $day, $slot
        );

        echo json_encode([
            'success' => true,
            'day' => $day,
            'slot' => $slot,
            'type' => $type,
            'faculty' => $faculty,
            'classrooms' => $classrooms,
            'laboratories' => $laboratories
        ]);
        exit;

    } catch (Throwable $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        exit;
    }
}

/* -------------------------------------------------------------

   POST: Assign / Cancel / Delete

\------------------------------------------------------------- */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {



    $action = $_POST['action'] ?? '';



    /* ---------- ASSIGN ---------- */

    if ($action === 'assign_proxy') {



        $timetableId = (int)($_POST['timetable_id'] ?? 0);

        $proxyDate = trim((string)($_POST['proxy_date'] ?? ''));

        $timeSlot = trim((string)($_POST['time_slot'] ?? ''));

        $originalFacultyId = (int)($_POST['original_faculty_id'] ?? 0);

        $proxyFacultyId = (int)($_POST['proxy_faculty_id'] ?? 0);

        $proxyResourceType = strtolower(trim((string)($_POST['proxy_resource_type'] ?? '')));
        $proxyClassroomId = (int)($_POST['proxy_classroom_id'] ?? 0);
        $proxyLabId = (int)($_POST['proxy_lab_id'] ?? 0);

        $notes = trim((string)($_POST['notes'] ?? ''));



        if (

            $timetableId <= 0 ||

            $proxyDate === '' ||

            $timeSlot === '' ||

            $originalFacultyId <= 0 ||

            $proxyFacultyId <= 0

        ) {

            proxy_redirect('Please complete all required Proxy fields.', 'danger');

        }



        if ($originalFacultyId === $proxyFacultyId) {

            proxy_redirect(

                'Original faculty and Proxy faculty cannot be the same.',

                'danger'

            );

        }

        if ($proxyResourceType === 'classroom') {
            if ($proxyClassroomId <= 0) proxy_redirect('Please select a classroom for this proxy lecture.', 'danger');
            $proxyLabId = 0;
        } elseif ($proxyResourceType === 'lab') {
            if ($proxyLabId <= 0) proxy_redirect('Please select a laboratory for this proxy practical.', 'danger');
            $proxyClassroomId = 0;
        } else {
            proxy_redirect('Please select a classroom or laboratory for this proxy.', 'danger');
        }



        /* Confirm timetable entry exists. */

        $checkSql = "

            SELECT timetable_id

            FROM timetable

            WHERE timetable_id = ?

            LIMIT 1

        ";



        $stmt = mysqli_prepare($conn, $checkSql);



        if (!$stmt) {

            proxy_redirect(

                'Unable to validate timetable entry: ' . mysqli_error($conn),

                'danger'

            );

        }



        mysqli_stmt_bind_param($stmt, 'i', $timetableId);

        mysqli_stmt_execute($stmt);

        $result = mysqli_stmt_get_result($stmt);

        $exists = $result && mysqli_num_rows($result) > 0;

        mysqli_stmt_close($stmt);



        if (!$exists) {

            proxy_redirect('Selected timetable entry no longer exists.', 'danger');

        }



        /* Faculty conflict with another active proxy. */

        $conflictSql = "

            SELECT proxy_id

            FROM proxy_assignments

            WHERE proxy_faculty_id = ?

              AND proxy_date = ?

              AND time_slot = ?

              AND status = 'Assigned'

            LIMIT 1

        ";



        $stmt = mysqli_prepare($conn, $conflictSql);



        if (!$stmt) {

            proxy_redirect(

                'Unable to check faculty availability: ' . mysqli_error($conn),

                'danger'

            );

        }



        mysqli_stmt_bind_param(

            $stmt,

            'iss',

            $proxyFacultyId,

            $proxyDate,

            $timeSlot

        );



        mysqli_stmt_execute($stmt);

        $result = mysqli_stmt_get_result($stmt);

        $conflict = $result && mysqli_num_rows($result) > 0;

        mysqli_stmt_close($stmt);



        if ($conflict) {

            proxy_redirect(

                'Conflict: the selected Proxy faculty already has a Proxy at this date and time.',

                'danger'

            );

        }



        /* Avoid duplicate assignment for the same timetable entry/date. */

        $duplicateSql = "

            SELECT proxy_id

            FROM proxy_assignments

            WHERE timetable_id = ?

              AND proxy_date = ?

              AND status = 'Assigned'

            LIMIT 1

        ";



        $stmt = mysqli_prepare($conn, $duplicateSql);



        if ($stmt) {

            mysqli_stmt_bind_param($stmt, 'is', $timetableId, $proxyDate);

            mysqli_stmt_execute($stmt);

            $result = mysqli_stmt_get_result($stmt);

            $duplicate = $result && mysqli_num_rows($result) > 0;

            mysqli_stmt_close($stmt);



            if ($duplicate) {

                proxy_redirect(

                    'This timetable lecture/practical already has an active Proxy for this date.',

                    'warning'

                );

            }

        }



        $insertSql = "

            INSERT INTO proxy_assignments

            (

                timetable_id,

                proxy_date,

                time_slot,

                original_faculty_id,

                proxy_faculty_id,

                proxy_classroom_id,

                proxy_lab_id,

                status,

                notes

            )

            VALUES (?, ?, ?, ?, ?, ?, ?, 'Assigned', ?)

        ";



        $stmt = mysqli_prepare($conn, $insertSql);



        if (!$stmt) {

            proxy_redirect(

                'Unable to prepare Proxy assignment: ' . mysqli_error($conn),

                'danger'

            );

        }



        mysqli_stmt_bind_param(

            $stmt,

            'issiiiis',

            $timetableId,

            $proxyDate,

            $timeSlot,

            $originalFacultyId,

            $proxyFacultyId,

            $proxyClassroomId,

            $proxyLabId,

            $notes

        );



        if (!mysqli_stmt_execute($stmt)) {

            $error = mysqli_stmt_error($stmt);

            mysqli_stmt_close($stmt);



            proxy_redirect(

                'Unable to save Proxy assignment: ' . $error,

                'danger'

            );

        }



        mysqli_stmt_close($stmt);



        proxy_redirect('Proxy lecture/practical assigned successfully.');

    }



    /* ---------- CANCEL ---------- */

    if ($action === 'cancel_proxy') {



        $proxyId = (int)($_POST['proxy_id'] ?? 0);



        $stmt = mysqli_prepare(

            $conn,

            "UPDATE proxy_assignments

             SET status = 'Cancelled'

             WHERE proxy_id = ?"

        );



        if ($stmt) {

            mysqli_stmt_bind_param($stmt, 'i', $proxyId);

            mysqli_stmt_execute($stmt);

            mysqli_stmt_close($stmt);

        }



        proxy_redirect('Proxy assignment cancelled.');

    }



    /* ---------- DELETE ---------- */

    if ($action === 'delete_proxy') {



        $proxyId = (int)($_POST['proxy_id'] ?? 0);



        $stmt = mysqli_prepare(

            $conn,

            "DELETE FROM proxy_assignments WHERE proxy_id = ?"

        );



        if ($stmt) {

            mysqli_stmt_bind_param($stmt, 'i', $proxyId);

            mysqli_stmt_execute($stmt);

            mysqli_stmt_close($stmt);

        }



        proxy_redirect('Proxy assignment deleted.');

    }

}



/* -------------------------------------------------------------

   DIVISIONS

\------------------------------------------------------------- */

$divisions = [];



$result = mysqli_query(

    $conn,

    "SELECT division_id,

            department_id,

            division_name,

            year_level,

            course_type,

            semester_id

     FROM divisions

     WHERE status = 'Active'

     ORDER BY

        CASE year_level

            WHEN 'FY' THEN 1

            WHEN 'SY' THEN 2

            WHEN 'TY' THEN 3

            ELSE 4

        END,

        semester_id ASC,

        division_name ASC"

);



if ($result) {

    while ($row = mysqli_fetch_assoc($result)) {

        $divisions[] = $row;

    }

}



/* -------------------------------------------------------------

   FACULTY

\------------------------------------------------------------- */

$facultyRows = [];



$result = mysqli_query(

    $conn,

    "SELECT faculty_id, name

     FROM faculty

     ORDER BY name"

);



if ($result) {

    while ($row = mysqli_fetch_assoc($result)) {

        $facultyRows[] = $row;

    }

}



/* -------------------------------------------------------------

   EXISTING PROXIES

\------------------------------------------------------------- */

$proxyRows = [];



$sql = "

    SELECT

        p.proxy_id,

        p.timetable_id,

        p.proxy_date,

        p.time_slot,

        p.status,

        p.notes,



        of.name AS original_faculty_name,

        pf.name AS proxy_faculty_name,



        t.type,

        t.lecture_slot,



        s.subject_code,

        s.subject_name,



        d.division_name



    FROM proxy_assignments p



    LEFT JOIN timetable t

        ON t.timetable_id = p.timetable_id



    LEFT JOIN subjects s

        ON s.subject_id = t.subject_id



    LEFT JOIN divisions d

        ON d.division_id = t.division_id



    LEFT JOIN faculty of

        ON of.faculty_id = p.original_faculty_id



    LEFT JOIN faculty pf

        ON pf.faculty_id = p.proxy_faculty_id



    ORDER BY p.proxy_date DESC, p.time_slot ASC, p.proxy_id DESC

";



$result = mysqli_query($conn, $sql);



if ($result) {

    while ($row = mysqli_fetch_assoc($result)) {

        $proxyRows[] = $row;

    }

}



$totalProxy = count($proxyRows);

$assignedProxy = 0;

$cancelledProxy = 0;



foreach ($proxyRows as $row) {

    if ($row['status'] === 'Assigned') {

        $assignedProxy++;

    }



    if ($row['status'] === 'Cancelled') {

        $cancelledProxy++;

    }

}



$today = date('Y-m-d');

?>



<style>

.proxy-page{padding:8px 0 35px}

.proxy-hero{

    background:linear-gradient(135deg,#111827,#334155);

    color:#fff;border-radius:18px;padding:26px 28px;

    margin-bottom:22px;box-shadow:0 10px 30px rgba(15,23,42,.12)

}

.proxy-hero h1{font-size:28px;font-weight:800;margin:0 0 7px}

.proxy-hero p{margin:0;color:rgba(255,255,255,.75)}

.proxy-card{

    background:#fff;border:1px solid #e7ebf1;border-radius:16px;

    box-shadow:0 7px 22px rgba(15,23,42,.06);overflow:hidden

}

.proxy-card-header{padding:18px 20px;border-bottom:1px solid #eef2f7}

.proxy-card-header h2{font-size:17px;font-weight:800;margin:0;color:#172033}

.proxy-card-header p{margin:4px 0 0;color:#64748b;font-size:12px}

.proxy-card-body{padding:20px}

.proxy-stat{padding:18px;border-radius:14px;background:#f8fafc;border:1px solid #edf2f7}

.proxy-stat .number{display:block;font-size:25px;font-weight:800;color:#111827}

.proxy-stat .label{color:#64748b;font-size:12px;font-weight:600}

.proxy-table th{white-space:nowrap;font-size:11px;text-transform:uppercase;letter-spacing:.04em;color:#64748b;background:#f8fafc}

.proxy-table td{vertical-align:middle;font-size:13px}

.proxy-badge{display:inline-flex;padding:5px 9px;border-radius:999px;font-size:10px;font-weight:800}

.proxy-badge.assigned{background:#eff6ff;color:#1d4ed8}

.proxy-badge.cancelled{background:#fef2f2;color:#b91c1c}

.entry-card{

    border:1px solid #e5e7eb;border-radius:12px;padding:13px;

    margin-top:10px;cursor:pointer;transition:.15s;background:#fff

}

.entry-card:hover{border-color:#2563eb;background:#f8fbff}

.entry-card.selected{border:2px solid #2563eb;background:#eff6ff}

.entry-time{font-weight:800;color:#111827}

.entry-title{font-weight:700}

.entry-meta{font-size:12px;color:#64748b}


.availability-box{border:1px solid #e5e7eb;border-radius:12px;padding:14px;background:#f8fafc}
.availability-box-title{font-weight:800;font-size:13px;margin-bottom:10px;color:#172033}
.availability-row{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:9px 10px;border-bottom:1px solid #e5e7eb;background:#fff}
.availability-row:last-child{border-bottom:0}
.availability-name{font-weight:600;font-size:12px;color:#1f2937}
.availability-reason{font-size:10px;color:#64748b}
.availability-status{font-size:10px;font-weight:800;padding:4px 8px;border-radius:999px;white-space:nowrap}
.availability-status.available{background:#dcfce7;color:#166534}
.availability-status.busy{background:#fee2e2;color:#991b1b}
.availability-status.original{background:#e0e7ff;color:#3730a3}
.required-star{color:#dc2626}

</style>



<div class="proxy-page">



    <div class="proxy-hero d-flex flex-wrap justify-content-between align-items-center gap-3">



        <div>

            <div class="small text-uppercase fw-bold opacity-75 mb-2">

                Faculty Replacement

            </div>



            <h1>

                <i class="bi bi-arrow-repeat me-2"></i>

                Proxy Management

            </h1>



            <p>

                Choose a saved timetable under Manual Proxy or Genetic Algorithm Proxy, then assign a replacement faculty.

            </p>

        </div>



        <div class="text-end">

            <div class="small opacity-75">Today's Date</div>

            <strong><?php echo proxy_e(date('d M Y')); ?></strong>

        </div>



    </div>



    <?php if ($message !== ''): ?>

        <div class="alert alert-<?php echo proxy_e($messageType); ?> alert-dismissible fade show">

            <i class="bi bi-info-circle me-1"></i>

            <?php echo proxy_e($message); ?>

            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>

        </div>

    <?php endif; ?>



    <div class="row g-3 mb-4">



        <div class="col-md-4">

            <div class="proxy-stat">

                <span class="number"><?php echo $totalProxy; ?></span>

                <span class="label">Total Proxy Records</span>

            </div>

        </div>



        <div class="col-md-4">

            <div class="proxy-stat">

                <span class="number"><?php echo $assignedProxy; ?></span>

                <span class="label">Assigned</span>

            </div>

        </div>



        <div class="col-md-4">

            <div class="proxy-stat">

                <span class="number"><?php echo $cancelledProxy; ?></span>

                <span class="label">Cancelled</span>

            </div>

        </div>



    </div>



    <div class="proxy-card mb-4">



        <div class="proxy-card-header">



            <h2>

                <i class="bi bi-search me-2"></i>

                Select Timetable Entry

            </h2>



            <p>

                Choose the source, a saved timetable, division and day. Manual and Genetic Algorithm timetables are listed separately.

            </p>



        </div>



        <div class="proxy-card-body">



            <div class="row g-3">



                <div class="col-md-4">



                    <label class="form-label fw-semibold">

                        Timetable Source

                        <span class="required-star">*</span>

                    </label>



                    <select id="proxySource" class="form-select">

                        <option value="">Select source</option>

                        <option value="Manual">Manual Timetable</option>

                        <option value="Genetic Algorithm">Genetic Algorithm Timetable</option>

                    </select>



                </div>



                <div class="col-md-4">
                    <label class="form-label fw-semibold" for="proxyTimetable">Saved Timetable <span class="required-star">*</span></label>
                    <select id="proxyTimetable" class="form-select" disabled>
                        <option value="">Select source first</option>
                    </select>
                </div>

                <div class="col-md-4">



                    <label class="form-label fw-semibold">

                        Division

                        <span class="required-star">*</span>

                    </label>



                    <select id="proxyDivision" class="form-select">

                        <option value="">Select division</option>
                        <option value="0">All divisions (FYCS, FYIT, SYCS, SYIT, TYCS, TYIT)</option>



                        <?php foreach ($divisions as $division): ?>



    <?php

    $courseName = strtoupper(

        trim((string)$division['division_name'])

    );



    /*

     * If division_name is already FYCS, FYIT, SYCS,

     * SYIT, TYCS or TYIT, use it directly.

     */

    $validCourses = [

        'FYCS',

        'FYIT',

        'SYCS',

        'SYIT',

        'TYCS',

        'TYIT'

    ];



    if (!in_array($courseName, $validCourses, true)) {



        $year = strtoupper(

            trim((string)$division['year_level'])

        );



        $course = strtoupper(

            trim((string)$division['course_type'])

        );



        $course = str_replace(' ', '', $course);



        if ($year === 'FY') {

            $courseName = 'FY' . str_replace('FY', '', $course);

        } elseif ($year === 'SY') {

            $courseName = 'SY' . str_replace('SY', '', $course);

        } elseif ($year === 'TY') {

            $courseName = 'TY' . str_replace('TY', '', $course);

        }

    }



    /*

     * Semester IDs:

     * FY → 1, 2

     * SY → 3, 4

     * TY → 5, 6

     */

    $semesterId = (int)($division['semester_id'] ?? 0);



    if ($semesterId >= 1 && $semesterId <= 6) {

        $semesterLabel = 'SEM ' . $semesterId;

    } else {

        $semesterLabel = 'SEM';

    }



    $displayName = $courseName . ' - ' . $semesterLabel;

    ?>



    <option

        value="<?php echo (int)$division['division_id']; ?>">



        <?php echo proxy_e($displayName); ?>



    </option>



<?php endforeach; ?>



                    </select>



                </div>



                <div class="col-md-4">



                    <label class="form-label fw-semibold">

                        Day

                        <span class="required-star">*</span>

                    </label>



                    <select id="proxyDay" class="form-select">



                        <option value="">Select day</option>

                        <option value="Monday">Monday</option>

                        <option value="Tuesday">Tuesday</option>

                        <option value="Wednesday">Wednesday</option>

                        <option value="Thursday">Thursday</option>

                        <option value="Friday">Friday</option>

                        <option value="Saturday">Saturday</option>

                        <option value="Sunday">Sunday</option>



                    </select>



                </div>



            </div>



            <div id="entryStatus" class="text-muted small mt-3">

                Select source, division and day.

            </div>



            <div id="timetableEntries"></div>



        </div>



    </div>





    <!-- ASSIGN FORM -->

    <div class="proxy-card mb-4" id="assignCard" style="display:none">



        <div class="proxy-card-header">



            <h2>

                <i class="bi bi-person-check me-2"></i>

                <span id="assignTitle">Assign Proxy</span>

            </h2>



            <p>

                The original faculty, subject, type and time are taken from the selected timetable entry.

            </p>



        </div>



        <div class="proxy-card-body">



            <form

                method="post"

                action="/university_timetable/dashboard.php?page=proxy"

                id="proxyForm">



                <input type="hidden" name="action" value="assign_proxy">

                <input type="hidden" name="timetable_id" id="selectedTimetableId">

                <input type="hidden" name="time_slot" id="selectedTimeSlot">

                <input type="hidden" name="original_faculty_id" id="selectedOriginalFaculty">



                <div class="row g-3">



                    <div class="col-md-4">

                        <label class="form-label fw-semibold">Subject</label>

                        <input type="text" id="selectedSubject" class="form-control" readonly>

                    </div>



                    <div class="col-md-4">

                        <label class="form-label fw-semibold">Type</label>

                        <input type="text" id="selectedType" class="form-control" readonly>

                    </div>



                    <div class="col-md-4">

                        <label class="form-label fw-semibold">Time</label>

                        <input type="text" id="selectedTimeDisplay" class="form-control" readonly>

                    </div>



                    <div class="col-md-6">

                        <label class="form-label fw-semibold">Original Faculty</label>

                        <input type="text" id="selectedFaculty" class="form-control" readonly>

                    </div>



                    <div class="col-md-6">



                        <label class="form-label fw-semibold">

                            Proxy Faculty

                            <span class="required-star">*</span>

                        </label>



                        <select

                            name="proxy_faculty_id"

                            id="proxyFaculty"

                            class="form-select"

                            required>



                            <option value="">Select available faculty</option>



                            <?php foreach ($facultyRows as $faculty): ?>



                                <option

                                    value="<?php echo (int)$faculty['faculty_id']; ?>">



                                    <?php

                                    echo proxy_e((string)$faculty['name']);

                                    ?>



                                </option>



                            <?php endforeach; ?>



                        </select>



                    </div>



                    <div class="col-md-6" id="proxyResourceField">
                        <label class="form-label fw-semibold" id="proxyResourceLabel">Classroom / Laboratory <span class="required-star">*</span></label>
                        <select name="proxy_resource_type" id="proxyResourceType" class="form-select" required>
                            <option value="">Select resource type</option>
                            <option value="classroom">Classroom</option>
                            <option value="lab">Laboratory</option>
                        </select>
                        <div class="form-text" id="proxyResourceHelp">Choose the room or lab for the replacement session.</div>
                    </div>

                    <div class="col-md-6" id="proxyRoomSelectWrap" style="display:none">
                        <label class="form-label fw-semibold">Classroom <span class="required-star">*</span></label>
                        <select name="proxy_classroom_id" id="proxyClassroom" class="form-select">
                            <option value="">Select available classroom</option>
                        </select>
                    </div>

                    <div class="col-md-6" id="proxyLabSelectWrap" style="display:none">
                        <label class="form-label fw-semibold">Laboratory <span class="required-star">*</span></label>
                        <select name="proxy_lab_id" id="proxyLab" class="form-select">
                            <option value="">Select available laboratory</option>
                        </select>
                    </div>

                    <div class="col-md-4">



                        <label class="form-label fw-semibold">

                            Proxy Date

                            <span class="required-star">*</span>

                        </label>



                        <input

                            type="date"

                            name="proxy_date"

                            class="form-control"

                            value="<?php echo proxy_e($today); ?>"

                            required>



                    </div>



                    <div class="col-md-8">



                        <label class="form-label fw-semibold">

                            Notes

                        </label>



                        <input

                            type="text"

                            name="notes"

                            class="form-control"

                            maxlength="255"

                            placeholder="Example: Faculty unavailable">



                    </div>



                    <div class="col-12 text-end">



                        <button

                            type="button"

                            class="btn btn-light border me-2"

                            onclick="resetProxySelection()">



                            Cancel



                        </button>



                        <button

                            type="submit"

                            class="btn btn-primary px-4">



                            <i class="bi bi-check2-circle me-1"></i>

                            <span id="assignButtonText">Assign Replacement</span>



                        </button>



                    </div>



                </div>



            </form>



        </div>



    </div>





    
    <!-- AVAILABILITY -->
    <div class="proxy-card mb-4" id="availabilityCard" style="display:none">
        <div class="proxy-card-header">
            <h2><i class="bi bi-shield-check me-2"></i>Availability Check</h2>
            <p>Faculty and room/lab availability for the selected timetable slot.</p>
        </div>
        <div class="proxy-card-body">
            <div id="availabilitySummary" class="small text-muted mb-3"></div>
            <div class="row g-3">
                <div class="col-lg-7">
                    <div class="availability-box">
                        <div class="availability-box-title"><i class="bi bi-people me-1"></i> Faculty</div>
                        <div id="facultyAvailabilityList"></div>
                    </div>
                </div>
                <div class="col-lg-5">
                    <div class="availability-box mb-3">
                        <div class="availability-box-title"><i class="bi bi-door-open me-1"></i> Classrooms</div>
                        <div id="classroomAvailabilityList"></div>
                    </div>
                    <div class="availability-box">
                        <div class="availability-box-title"><i class="bi bi-pc-display me-1"></i> Laboratories</div>
                        <div id="laboratoryAvailabilityList"></div>
                    </div>
                </div>
            </div>
        </div>
    </div>

<!-- EXISTING PROXIES -->

    <div class="proxy-card">



        <div class="proxy-card-header">



            <h2>

                <i class="bi bi-list-check me-2"></i>

                Proxy Assignments

            </h2>



            <p>

                Existing lecture and practical Proxy assignments.

            </p>



        </div>



        <div class="table-responsive">



            <table class="table table-hover mb-0 proxy-table">



                <thead>

                    <tr>

                        <th class="ps-4">Date</th>

                        <th>Time</th>

                        <th>Division</th>

                        <th>Subject</th>

                        <th>Type</th>

                        <th>Original Faculty</th>

                        <th>Proxy Faculty</th>

                        <th>Status</th>

                        <th class="text-end pe-4">Action</th>

                    </tr>

                </thead>



                <tbody>



                <?php if (!$proxyRows): ?>



                    <tr>

                        <td colspan="9" class="text-center py-5 text-muted">

                            No Proxy assignments found.

                        </td>

                    </tr>



                <?php else: ?>



                    <?php foreach ($proxyRows as $proxy): ?>



                        <tr>



                            <td class="ps-4">

                                <?php

                                echo proxy_e(

                                    date(

                                        'd M Y',

                                        strtotime((string)$proxy['proxy_date'])

                                    )

                                );

                                ?>

                            </td>



                            <td>

                                <?php echo proxy_e((string)$proxy['time_slot']); ?>

                            </td>



                            <td>

                                <?php echo proxy_e((string)($proxy['division_name'] ?: '—')); ?>

                            </td>



                            <td>

                                <?php

                                echo proxy_e(

                                    trim(

                                        (string)$proxy['subject_code']

                                        . ' '

                                        . (string)$proxy['subject_name']

                                    )

                                );

                                ?>

                            </td>



                            <td>

                                <?php echo proxy_e((string)($proxy['type'] ?: '—')); ?>

                            </td>



                            <td>

                                <?php echo proxy_e((string)($proxy['original_faculty_name'] ?: '—')); ?>

                            </td>



                            <td>

                                <strong>

                                    <?php echo proxy_e((string)($proxy['proxy_faculty_name'] ?: '—')); ?>

                                </strong>

                            </td>



                            <td>

                                <span class="proxy-badge <?php echo strtolower(proxy_e((string)$proxy['status'])); ?>">

                                    <?php echo proxy_e((string)$proxy['status']); ?>

                                </span>

                            </td>



                            <td class="text-end pe-4">



                                <?php if ($proxy['status'] === 'Assigned'): ?>



                                    <form

                                        method="post"

                                        action="/university_timetable/dashboard.php?page=proxy"

                                        class="d-inline">



                                        <input type="hidden" name="action" value="cancel_proxy">

                                        <input type="hidden" name="proxy_id" value="<?php echo (int)$proxy['proxy_id']; ?>">



                                        <button

                                            type="submit"

                                            class="btn btn-sm btn-outline-warning"

                                            title="Cancel Proxy"

                                            onclick="return confirm('Cancel this Proxy assignment?');">



                                            <i class="bi bi-x-lg"></i>



                                        </button>



                                    </form>



                                <?php endif; ?>



                                <form

                                    method="post"

                                    action="/university_timetable/dashboard.php?page=proxy"

                                    class="d-inline">



                                    <input type="hidden" name="action" value="delete_proxy">

                                    <input type="hidden" name="proxy_id" value="<?php echo (int)$proxy['proxy_id']; ?>">



                                    <button

                                        type="submit"

                                        class="btn btn-sm btn-outline-danger"

                                        title="Delete"

                                        onclick="return confirm('Delete this Proxy assignment permanently?');">



                                        <i class="bi bi-trash"></i>



                                    </button>



                                </form>



                            </td>



                        </tr>



                    <?php endforeach; ?>



                <?php endif; ?>



                </tbody>



            </table>



        </div>



    </div>



</div>





<script>

(function () {



    const source = document.getElementById('proxySource');
    const timetable = document.getElementById('proxyTimetable');

    const division = document.getElementById('proxyDivision');

    const day = document.getElementById('proxyDay');

    const entries = document.getElementById('timetableEntries');

    const status = document.getElementById('entryStatus');

    const assignCard = document.getElementById('assignCard');



    async function loadTimetables() {
        timetable.disabled = true;
        timetable.innerHTML = '<option value="">Loading saved timetables...</option>';
        division.value = '';
        day.value = '';
        entries.innerHTML = '';
        assignCard.style.display = 'none';
        status.textContent = 'Loading saved timetables for the selected source...';
        if (!source.value) {
            timetable.innerHTML = '<option value="">Select source first</option>';
            status.textContent = 'Choose Manual Timetable or Genetic Algorithm Timetable.';
            return;
        }
        try {
            const response = await fetch('/university_timetable/admin/proxy/index.php?ajax=timetables&source=' + encodeURIComponent(source.value), {
                headers: {'Accept': 'application/json'}
            });
            const data = await response.json();
            timetable.innerHTML = '<option value="">Select saved timetable</option>';
            if (!data.success) throw new Error(data.error || 'Unable to load saved timetables.');
            (data.rows || []).forEach(item => {
                const option = document.createElement('option');
                option.value = item.group_key;
                option.textContent = item.label + ' (' + item.entry_count + ' entries, ' + item.division_count + ' divisions)';
                timetable.appendChild(option);
            });
            timetable.disabled = false;
            status.textContent = data.rows && data.rows.length
                ? 'Choose a saved timetable, then select division and day.'
                : 'No saved timetables found for this source. Save a timetable to the database first.';
        } catch (error) {
            timetable.innerHTML = '<option value="">Could not load timetables</option>';
            status.textContent = error.message || 'Could not load saved timetables.';
        }
    }

    function loadEntries() {
        assignCard.style.display = 'none';
        const availabilityCard = document.getElementById('availabilityCard');
        if (availabilityCard) availabilityCard.style.display = 'none';
        entries.innerHTML = '';

        if (!source.value || !timetable.value || !division.value || !day.value) {
            status.textContent = 'Select source, saved timetable, division (or All divisions), and day.';
            return;
        }

        status.textContent = 'Loading timetable entries...';

        const url = '/university_timetable/admin/proxy/index.php'
            + '?ajax=entries'
            + '&source=' + encodeURIComponent(source.value)
            + '&timetable_group=' + encodeURIComponent(timetable.value)
            + '&division_id=' + encodeURIComponent(division.value)
            + '&day=' + encodeURIComponent(day.value);

        fetch(url, { headers: { 'Accept': 'application/json' } })
            .then(async response => {
                const raw = await response.text();
                let data;
                try { data = JSON.parse(raw); }
                catch (e) {
                    console.error('Proxy entries returned non-JSON:', raw);
                    throw new Error('Server returned HTML/PHP output instead of JSON (HTTP ' + response.status + '). Check PHP error log and ensure the latest file was replaced.');
                }
                if (!response.ok && data.success !== false) {
                    throw new Error('HTTP ' + response.status);
                }
                return data;
            })
            .then(data => {
                if (!data.success) {
                    status.textContent = 'Unable to load timetable entries: ' + (data.error || 'Server returned success=false without an error.');
                    return;
                }

                const rows = data.rows || [];
                if (!Array.isArray(rows) || rows.length === 0) {
                    status.textContent = 'No timetable entries found for this selection.';
                    return;
                }

                status.textContent = rows.length + ' timetable entr' + (rows.length === 1 ? 'y' : 'ies') + ' found. Click one to replace the faculty.';

                rows.forEach(row => {
                    const card = document.createElement('div');
                    card.className = 'entry-card';
                    const subject = ((row.subject_code || '') + ' ' + (row.subject_name || '')).trim() || 'Subject';
                    const type = row.type || 'Theory';
                    const room = type === 'Practical'
                        ? (row.lab_id ? 'Lab ID: ' + row.lab_id : 'Lab not set')
                        : (row.classroom_id ? 'Room ID: ' + row.classroom_id : 'Room not set');
                    const actionText = type === 'Practical' ? 'Replace Practical' : 'Replace Lecture';

                    card.innerHTML = `
                        <div class="row align-items-center g-2">
                            <div class="col-md-2"><div class="entry-time">${escapeHtml(row.lecture_slot || '')}</div></div>
                            <div class="col-md-4"><div class="entry-title">${escapeHtml(subject)}</div><div class="entry-meta">${escapeHtml(row.division_name || 'Division not set')} · ${escapeHtml(type)}</div></div>
                            <div class="col-md-3"><div class="entry-meta">Faculty<br><strong>${escapeHtml(row.faculty_name || 'Not assigned')}</strong></div></div>
                            <div class="col-md-2"><div class="entry-meta">${escapeHtml(room)}</div></div>
                            <div class="col-md-1 text-end"><button type="button" class="btn btn-sm btn-primary">${actionText}</button></div>
                        </div>`;

                    card.addEventListener('click', function () {
                        document.querySelectorAll('.entry-card').forEach(item => item.classList.remove('selected'));
                        card.classList.add('selected');
                        selectEntry(row);
                    });
                    entries.appendChild(card);
                });
            })
            .catch(error => {
                console.error(error);
                status.textContent = 'Unable to load timetable entries: ' + (error.message || 'Network error.');
            });
    }

    function loadAvailability(row) {
        const availabilityCard = document.getElementById('availabilityCard');
        const facultyList = document.getElementById('facultyAvailabilityList');
        const classroomList = document.getElementById('classroomAvailabilityList');
        const laboratoryList = document.getElementById('laboratoryAvailabilityList');
        const summary = document.getElementById('availabilitySummary');
        const proxyDate = document.querySelector('input[name="proxy_date"]')?.value || '';

        if (!availabilityCard) return;
        availabilityCard.style.display = 'block';
        facultyList.innerHTML = '<div class="text-muted small">Checking faculty availability...</div>';
        classroomList.innerHTML = '<div class="text-muted small">Checking classrooms...</div>';
        laboratoryList.innerHTML = '<div class="text-muted small">Checking laboratories...</div>';

        const url = '/university_timetable/admin/proxy/index.php'
            + '?ajax=availability'
            + '&day=' + encodeURIComponent(day.value)
            + '&slot=' + encodeURIComponent(row.lecture_slot || '')
            + '&type=' + encodeURIComponent(row.type || 'Theory')
            + '&proxy_date=' + encodeURIComponent(proxyDate)
            + '&original_faculty_id=' + encodeURIComponent(row.faculty_id || 0);

        fetch(url)
            .then(response => response.json())
            .then(data => {
                if (!data.success) {
                    facultyList.innerHTML = '<div class="text-danger small">' + escapeHtml(data.error || 'Unable to check availability.') + '</div>';
                    classroomList.innerHTML = '';
                    laboratoryList.innerHTML = '';
                    return;
                }

                summary.textContent = 'Checking ' + data.day + ' • Lecture Slot ' + data.slot + (proxyDate ? ' • Proxy date ' + proxyDate : '');

                facultyList.innerHTML = (data.faculty || []).map(item => {
                    const cls = item.status === 'Available' ? 'available' : (item.status === 'Original' ? 'original' : 'busy');
                    return `<div class="availability-row">
                        <div><div class="availability-name">${escapeHtml(item.name)}</div><div class="availability-reason">${escapeHtml(item.reason)}</div></div>
                        <span class="availability-status ${cls}">${escapeHtml(item.status.toUpperCase())}</span>
                    </div>`;
                }).join('') || '<div class="text-muted small">No faculty records found.</div>';

                const renderResources = items => (items || []).map(item => {
                    const cls = item.status === 'Available' ? 'available' : 'busy';
                    return `<div class="availability-row">
                        <div><div class="availability-name">${escapeHtml(item.name)}</div></div>
                        <span class="availability-status ${cls}">${escapeHtml(item.status.toUpperCase())}</span>
                    </div>`;
                }).join('') || '<div class="text-muted small">No resources found.</div>';

                classroomList.innerHTML = renderResources(data.classrooms);
                laboratoryList.innerHTML = renderResources(data.laboratories);
                configureProxyResource(row, data);

                /* Rebuild faculty dropdown using only available faculty. */
                const facultySelect = document.getElementById('proxyFaculty');
                if (facultySelect) {
                    facultySelect.innerHTML = '<option value="">Select available faculty</option>';
                    (data.faculty || []).filter(item => item.available).forEach(item => {
                        const option = document.createElement('option');
                        option.value = item.faculty_id;
                        option.textContent = item.name + ' — AVAILABLE';
                        facultySelect.appendChild(option);
                    });
                    if (!facultySelect.options.length || facultySelect.options.length === 1) {
                        facultySelect.innerHTML = '<option value="">No faculty available for this slot</option>';
                    }
                }
            })
            .catch(error => {
                console.error(error);
                facultyList.innerHTML = '<div class="text-danger small">Unable to check availability.</div>';
                classroomList.innerHTML = '';
                laboratoryList.innerHTML = '';
            });
    }

    function fillResourceSelect(select, items, currentId, emptyLabel) {
        if (!select) return;
        select.innerHTML = '';
        const first = document.createElement('option');
        first.value = ''; first.textContent = emptyLabel; select.appendChild(first);
        (items || []).forEach(item => {
            const isCurrent = Number(item.id) === Number(currentId) && Number(currentId) > 0;
            if (!item.available && !isCurrent) return;
            const option = document.createElement('option');
            option.value = item.id;
            option.textContent = item.name + (isCurrent ? ' — CURRENT TIMETABLE RESOURCE' : ' — AVAILABLE');
            select.appendChild(option);
            if (isCurrent) select.value = String(item.id);
        });
        if (select.options.length === 1) {
            first.textContent = 'No available resource';
        }
    }

    function configureProxyResource(row, data) {
        const type = String(row.type || 'Theory').toLowerCase();
        const isPractical = type === 'practical';
        const typeSelect = document.getElementById('proxyResourceType');
        const roomWrap = document.getElementById('proxyRoomSelectWrap');
        const labWrap = document.getElementById('proxyLabSelectWrap');
        const roomSelect = document.getElementById('proxyClassroom');
        const labSelect = document.getElementById('proxyLab');
        if (typeSelect) {
            typeSelect.value = isPractical ? 'lab' : 'classroom';
            typeSelect.disabled = false;
        }
        fillResourceSelect(roomSelect, data.classrooms, row.classroom_id, 'Select available classroom');
        fillResourceSelect(labSelect, data.laboratories, row.lab_id, 'Select available laboratory');
        const updateResourceChoice = () => {
            const useLab = typeSelect && typeSelect.value === 'lab';
            if (roomWrap) roomWrap.style.display = useLab ? 'none' : 'block';
            if (labWrap) labWrap.style.display = useLab ? 'block' : 'none';
            if (roomSelect) { roomSelect.required = !useLab; roomSelect.disabled = useLab; }
            if (labSelect) { labSelect.required = useLab; labSelect.disabled = !useLab; }
        };
        if (typeSelect && !typeSelect.dataset.bound) {
            typeSelect.addEventListener('change', updateResourceChoice);
            typeSelect.dataset.bound = '1';
        }
        updateResourceChoice();
    }

    function selectEntry(row) {
        document.getElementById('selectedTimetableId').value = row.timetable_id || '';
        document.getElementById('selectedTimeSlot').value = row.lecture_slot || '';
        document.getElementById('selectedOriginalFaculty').value = row.faculty_id || '';
        document.getElementById('selectedSubject').value = ((row.subject_code || '') + ' ' + (row.subject_name || '')).trim();
        document.getElementById('selectedType').value = row.type || '';
        document.getElementById('selectedTimeDisplay').value = row.lecture_slot || '';
        document.getElementById('selectedFaculty').value = row.faculty_name || 'Not assigned';

        const assignTitle = document.getElementById('assignTitle');
        const assignButtonText = document.getElementById('assignButtonText');
        const isPractical = String(row.type || '').toLowerCase() === 'practical';
        if (assignTitle) assignTitle.textContent = isPractical ? 'Replace Practical' : 'Replace Lecture';
        if (assignButtonText) assignButtonText.textContent = isPractical ? 'Assign Practical Proxy' : 'Assign Lecture Proxy';

        assignCard.style.display = 'block';
        assignCard.scrollIntoView({behavior: 'smooth', block: 'start'});
        loadAvailability(row);
    }

    document.querySelector('input[name="proxy_date"]')?.addEventListener('change', function () {
        const selectedId = document.getElementById('selectedTimetableId')?.value;
        if (!selectedId) return;
        const selectedCard = document.querySelector('.entry-card.selected');
        if (selectedCard) {
            /* Reload selected row from the entries endpoint so availability uses the same timetable data. */
            loadEntries();
        }
    });

    window.resetProxySelection = function () {



        assignCard.style.display = 'none';



        document.querySelectorAll('.entry-card')

            .forEach(item => item.classList.remove('selected'));



        document.getElementById('proxyForm').reset();
        const resourceType = document.getElementById('proxyResourceType');
        if (resourceType) resourceType.disabled = false;
        const roomSelect = document.getElementById('proxyClassroom');
        const labSelect = document.getElementById('proxyLab');
        if (roomSelect) { roomSelect.disabled = false; roomSelect.required = false; }
        if (labSelect) { labSelect.disabled = false; labSelect.required = false; }



        Array.from(

            document.getElementById('proxyFaculty').options

        ).forEach(option => option.disabled = false);



    };



    window.escapeHtml = function (value) {



        const div = document.createElement('div');

        div.textContent = value == null ? '' : String(value);



        return div.innerHTML;

    };



    source.addEventListener('change', loadTimetables);
    timetable.addEventListener('change', loadEntries);

    division.addEventListener('change', loadEntries);

    day.addEventListener('change', loadEntries);



})();

</script>
