<?php
/* ============================================================
   MANUAL TIMETABLE BUILDER
   File: admin/timetable/manual.php
   ============================================================ */

/*
|--------------------------------------------------------------------------
| DATABASE CONNECTION
|--------------------------------------------------------------------------
|
| dashboard.php may already load $conn.
| This fallback keeps this file usable directly as well.
|
*/

if (!isset($conn) || !($conn instanceof mysqli)) {

    require_once __DIR__ . '/../../config/database.php';

}


/* ============================================================
   HELPER FUNCTIONS
   ============================================================ */

function tableExists(mysqli $conn, string $table): bool
{
    $table = mysqli_real_escape_string($conn, $table);

    $result = mysqli_query(
        $conn,
        "SHOW TABLES LIKE '$table'"
    );

    return $result && mysqli_num_rows($result) > 0;
}


function getTableColumns(mysqli $conn, string $table): array
{
    $columns = [];

    if (!tableExists($conn, $table)) {
        return $columns;
    }

    $result = mysqli_query(
        $conn,
        "SHOW COLUMNS FROM `$table`"
    );

    if (!$result) {
        return $columns;
    }

    while ($row = mysqli_fetch_assoc($result)) {
        $columns[] = $row['Field'];
    }

    return $columns;
}


function firstExistingColumn(
    mysqli $conn,
    string $table,
    array $possibleColumns
): ?string {

    $columns = getTableColumns($conn, $table);

    foreach ($possibleColumns as $column) {

        if (in_array($column, $columns, true)) {
            return $column;
        }

    }

    return null;
}


function esc($value): string
{
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        'UTF-8'
    );
}


/* ============================================================
   TEACHER REQUEST / NOTE HELPERS
   ============================================================ */

function requestDateLabel(?string $date): string
{
    if (!$date) {
        return 'No date specified';
    }

    try {
        $requestDate = new DateTime($date);
        $today = new DateTime('today');
        $tomorrow = (clone $today)->modify('+1 day');

        if ($requestDate->format('Y-m-d') === $today->format('Y-m-d')) {
            return 'Today • ' . $requestDate->format('d M Y');
        }

        if ($requestDate->format('Y-m-d') === $tomorrow->format('Y-m-d')) {
            return 'Tomorrow • ' . $requestDate->format('d M Y');
        }

        return $requestDate->format('D • d M Y');

    } catch (Throwable $e) {
        return (string)$date;
    }
}

function requestTypeLabel(string $type): string
{
    $labels = [
        'unavailable' => 'Unavailable',
        'practical_request' => 'Practical Request',
        'lecture_request' => 'Lecture Request',
        'schedule_change' => 'Schedule Change',
        'proxy_request' => 'Proxy Request',
        'general' => 'General Note'
    ];

    return $labels[$type] ?? ucfirst(str_replace('_', ' ', $type));
}


/* ============================================================
   TEACHER REQUESTS / NOTES FOR MANUAL TIMETABLE
   ============================================================ */

$manualTeacherRequests = [];

if (tableExists($conn, 'faculty_requests')) {

    $requestSql = "
        SELECT
            fr.request_id,
            fr.request_type,
            fr.request_date,
            fr.preferred_slot,
            fr.requested_count,
            fr.message,
            fr.status,
            fr.created_at,
            f.name AS faculty_name,
            dep.department_name,
            sem.semester_number,
            d.division_name
        FROM faculty_requests fr
        LEFT JOIN faculty f
            ON f.faculty_id = fr.faculty_id
        LEFT JOIN departments dep
            ON dep.department_id = fr.department_id
        LEFT JOIN semesters sem
            ON sem.semester_id = fr.semester_id
        LEFT JOIN divisions d
            ON d.division_id = fr.division_id
        WHERE fr.status IN ('pending', 'approved')
        ORDER BY
            CASE
                WHEN fr.request_date IS NULL THEN 1
                ELSE 0
            END,
            fr.request_date ASC,
            fr.created_at DESC
        LIMIT 25
    ";

    $requestResult = mysqli_query($conn, $requestSql);

    if ($requestResult) {
        while ($row = mysqli_fetch_assoc($requestResult)) {
            $manualTeacherRequests[] = $row;
        }
    }
}


/* ============================================================
   DEPARTMENT DATA
   ============================================================ */

$departments = [];

if (tableExists($conn, 'departments')) {

    $departmentIdColumn =
        firstExistingColumn(
            $conn,
            'departments',
            [
                'department_id',
                'id'
            ]
        );

    $departmentNameColumn =
        firstExistingColumn(
            $conn,
            'departments',
            [
                'department_name',
                'name'
            ]
        );

    $departmentStatusColumn =
        firstExistingColumn(
            $conn,
            'departments',
            [
                'status'
            ]
        );

    if (
        $departmentIdColumn &&
        $departmentNameColumn
    ) {

        $sql = "
            SELECT *
            FROM departments
        ";

        if ($departmentStatusColumn) {

            $sql .= "
                WHERE
                    `$departmentStatusColumn` = 'Active'
                    OR `$departmentStatusColumn` IS NULL
            ";

        }

        $sql .= "
            ORDER BY `$departmentNameColumn`
        ";

        $result = mysqli_query($conn, $sql);

        if ($result) {

            while ($row = mysqli_fetch_assoc($result)) {

                $departments[] = [
                    'id'   => (int)$row[$departmentIdColumn],
                    'name' => $row[$departmentNameColumn]
                ];

            }

        }

    }

}


/* ============================================================
   IDENTIFY CS AND IT DEPARTMENTS
   ============================================================ */

$csDepartmentId = 0;
$itDepartmentId = 0;

foreach ($departments as $department) {

    $name = strtolower(
        trim($department['name'])
    );

    if (
        strpos($name, 'computer science') !== false
        || $name === 'cs'
    ) {

        $csDepartmentId = $department['id'];

    }

    if (
        strpos($name, 'information technology') !== false
        || $name === 'it'
    ) {

        $itDepartmentId = $department['id'];

    }

}


/* ============================================================
   SELECTED DEPARTMENTS
   ============================================================ */

$selectedDepartments = [];

if (
    isset($_POST['selected_departments'])
    && is_array($_POST['selected_departments'])
) {

    foreach ($_POST['selected_departments'] as $departmentId) {

        $departmentId = (int)$departmentId;

        if ($departmentId > 0) {

            $selectedDepartments[] = $departmentId;

        }

    }

}


/*
|--------------------------------------------------------------------------
| Default = CS + IT when available
|--------------------------------------------------------------------------
*/

if (empty($selectedDepartments)) {

    if ($csDepartmentId > 0) {
        $selectedDepartments[] = $csDepartmentId;
    }

    if ($itDepartmentId > 0) {
        $selectedDepartments[] = $itDepartmentId;
    }

}


/* ============================================================
   DIVISION DATA
   ============================================================ */

$allDivisions = [];

if (tableExists($conn, 'divisions')) {

    $divisionIdColumn =
        firstExistingColumn(
            $conn,
            'divisions',
            [
                'division_id',
                'id'
            ]
        );

    $divisionNameColumn =
        firstExistingColumn(
            $conn,
            'divisions',
            [
                'division_name',
                'name'
            ]
        );

    $divisionDepartmentColumn =
        firstExistingColumn(
            $conn,
            'divisions',
            [
                'department_id'
            ]
        );

    $divisionSemesterColumn =
        firstExistingColumn(
            $conn,
            'divisions',
            [
                'semester_id'
            ]
        );

    $divisionYearColumn =
        firstExistingColumn(
            $conn,
            'divisions',
            [
                'year_level',
                'year'
            ]
        );

    $divisionCourseColumn =
        firstExistingColumn(
            $conn,
            'divisions',
            [
                'course_type',
                'course'
            ]
        );

    $divisionStatusColumn =
        firstExistingColumn(
            $conn,
            'divisions',
            [
                'status'
            ]
        );


    if (
        $divisionIdColumn
        && $divisionNameColumn
        && $divisionDepartmentColumn
    ) {

        $sql = "
            SELECT *
            FROM divisions
        ";

        if ($divisionStatusColumn) {

            $sql .= "
                WHERE
                    `$divisionStatusColumn` = 'Active'
                    OR `$divisionStatusColumn` IS NULL
            ";

        }

        $sql .= "
            ORDER BY `$divisionNameColumn`
        ";

        $result = mysqli_query($conn, $sql);

        if ($result) {

            while ($row = mysqli_fetch_assoc($result)) {

                $divisionDepartmentId =
                    (int)$row[$divisionDepartmentColumn];

                if (
                    !in_array(
                        $divisionDepartmentId,
                        $selectedDepartments
                    )
                ) {
                    continue;
                }


                $semesterId = 0;

                if (
                    $divisionSemesterColumn
                    && isset(
                        $row[$divisionSemesterColumn]
                    )
                ) {

                    $semesterId =
                        (int)$row[
                            $divisionSemesterColumn
                        ];

                }


                $yearLevel = '';

                if (
                    $divisionYearColumn
                    && isset(
                        $row[$divisionYearColumn]
                    )
                ) {

                    $yearLevel =
                        $row[$divisionYearColumn];

                }


                $courseType = '';

                if (
                    $divisionCourseColumn
                    && isset(
                        $row[$divisionCourseColumn]
                    )
                ) {

                    $courseType =
                        $row[$divisionCourseColumn];

                }


                $allDivisions[] = [

                    'id' =>
                        (int)$row[$divisionIdColumn],

                    'name' =>
                        $row[$divisionNameColumn],

                    'department_id' =>
                        $divisionDepartmentId,

                    'semester_id' =>
                        $semesterId,

                    'year_level' =>
                        $yearLevel,

                    'course_type' =>
                        $courseType

                ];

            }

        }

    }

}


/* ============================================================
   SELECTED DIVISIONS + DUPLICATE PROTECTION
   ============================================================ */

$selectedDivisionIds = [];

if (
    isset($_POST['selected_divisions'])
    && is_array($_POST['selected_divisions'])
) {
    foreach ($_POST['selected_divisions'] as $divisionId) {
        $divisionId = (int)$divisionId;
        if ($divisionId > 0) {
            $selectedDivisionIds[] = $divisionId;
        }
    }
}

/*
 * The divisions table can contain duplicate records with the same
 * display name. For example FYCS may appear twice. The timetable
 * should contain ONE column per division name.
 *
 * We keep the first record as the primary record and map duplicate
 * IDs to that primary ID. Subjects belonging to duplicate records
 * are merged into the same visible column.
 */
$uniqueDivisions = [];
$divisionAliasMap = [];
$seenDivisionNames = [];

foreach ($allDivisions as $division) {

    $normalizedName = strtoupper(
        preg_replace('/\s+/', '', trim((string)$division['name']))
    );

    if ($normalizedName === '') {
        continue;
    }

    $divisionId = (int)$division['id'];

    if (!isset($seenDivisionNames[$normalizedName])) {

        $seenDivisionNames[$normalizedName] = $divisionId;
        $divisionAliasMap[$divisionId] = $divisionId;
        $uniqueDivisions[] = $division;

    } else {

        $divisionAliasMap[$divisionId] =
            $seenDivisionNames[$normalizedName];
    }
}

/* Default: all unique divisions. */
if (empty($selectedDivisionIds)) {

    foreach ($uniqueDivisions as $division) {
        $selectedDivisionIds[] = (int)$division['id'];
    }
}

/* Convert duplicate IDs to their primary ID and remove duplicates. */
$selectedDivisionIds = array_values(
    array_unique(
        array_map(
            function ($id) use ($divisionAliasMap) {
                $id = (int)$id;
                return $divisionAliasMap[$id] ?? $id;
            },
            $selectedDivisionIds
        )
    )
);

/* ============================================================
   FINAL SELECTED DIVISIONS
   ============================================================ */

$selectedDivisions = [];

foreach ($uniqueDivisions as $division) {

    if (in_array((int)$division['id'], $selectedDivisionIds, true)) {
        $selectedDivisions[] = $division;
    }
}

/* ============================================================
   SORT LIKE THE REFERENCE TIMETABLE
   ------------------------------------------------------------
   FYIT, FYCS, SYIT, SYCS, TYIT, TYCS
   ============================================================ */

function divisionSortOrder($division): int
{
    $name = strtoupper(trim((string)$division['name']));

    if (strpos($name, 'FYIT') !== false) return 10;
    if (strpos($name, 'FYCS') !== false) return 20;
    if (strpos($name, 'SYIT') !== false) return 30;
    if (strpos($name, 'SYCS') !== false) return 40;
    if (strpos($name, 'TYIT') !== false) return 50;
    if (strpos($name, 'TYCS') !== false) return 60;

    return 999;
}

usort(
    $selectedDivisions,
    function ($a, $b) {
        $orderA = divisionSortOrder($a);
        $orderB = divisionSortOrder($b);

        if ($orderA === $orderB) {
            return strcasecmp($a['name'], $b['name']);
        }

        return $orderA <=> $orderB;
    }
);


/* ============================================================
   SEMESTER OPTIONS
   ------------------------------------------------------------
   The semester selector is shown inside every division header.
   By default it uses the semester belonging to that division.
   ============================================================ */

$semesterOptions = [];

if (tableExists($conn, 'semesters')) {

    $semesterIdColumn =
        firstExistingColumn(
            $conn,
            'semesters',
            [
                'semester_id',
                'id'
            ]
        );

    $semesterNumberColumn =
        firstExistingColumn(
            $conn,
            'semesters',
            [
                'semester_number',
                'semester_num',
                'semester'
            ]
        );

    $semesterAcademicYearColumn =
        firstExistingColumn(
            $conn,
            'semesters',
            [
                'academic_year',
                'academicYear'
            ]
        );

    if ($semesterIdColumn) {

        $result = mysqli_query(
            $conn,
            "SELECT * FROM semesters ORDER BY " .
            ($semesterNumberColumn
                ? "`$semesterNumberColumn` ASC"
                : "`$semesterIdColumn` ASC")
        );

        if ($result) {

            while ($row = mysqli_fetch_assoc($result)) {

                $semesterId = (int)$row[$semesterIdColumn];

                if ($semesterId <= 0) {
                    continue;
                }

                $semesterNumber = '';

                if (
                    $semesterNumberColumn
                    && isset($row[$semesterNumberColumn])
                ) {
                    $semesterNumber =
                        trim((string)$row[$semesterNumberColumn]);
                }

                $academicYear = '';

                if (
                    $semesterAcademicYearColumn
                    && isset($row[$semesterAcademicYearColumn])
                ) {
                    $academicYear =
                        trim((string)$row[$semesterAcademicYearColumn]);
                }

                $label = $semesterNumber !== ''
                    ? 'Semester ' . $semesterNumber
                    : 'Semester ' . $semesterId;

                if ($academicYear !== '') {
                    $label .= ' (' . $academicYear . ')';
                }

                $semesterOptions[] = [
                    'id' => $semesterId,
                    'number' => $semesterNumber !== ''
                        ? $semesterNumber
                        : (string)$semesterId,
                    'label' => $label
                ];
            }
        }
    }
}

/* Fallback when the semesters table is unavailable. */
if (empty($semesterOptions)) {

    $semesterIdsSeen = [];

    foreach ($selectedDivisions as $division) {

        $semesterId = (int)($division['semester_id'] ?? 0);

        if (
            $semesterId > 0
            && !isset($semesterIdsSeen[$semesterId])
        ) {
            $semesterIdsSeen[$semesterId] = true;

            $semesterOptions[] = [
                'id' => $semesterId,
                'number' => (string)$semesterId,
                'label' => 'Semester ' . $semesterId
            ];
        }
    }
}


/* ============================================================
   SUBJECT DATA BY DIVISION
   ============================================================ */

$subjectMap = [];


/*
|--------------------------------------------------------------------------
| Initialise
|--------------------------------------------------------------------------
*/

foreach ($selectedDivisions as $division) {

    $subjectMap[
        $division['id']
    ] = [];

}


/*
|--------------------------------------------------------------------------
| SUBJECT TABLE COLUMNS
|--------------------------------------------------------------------------
*/

if (tableExists($conn, 'subjects')) {

    $subjectIdColumn =
        firstExistingColumn(
            $conn,
            'subjects',
            [
                'subject_id',
                'id'
            ]
        );

    $subjectNameColumn =
        firstExistingColumn(
            $conn,
            'subjects',
            [
                'subject_name',
                'name'
            ]
        );

    $subjectFacultyColumn =
        firstExistingColumn(
            $conn,
            'subjects',
            [
                'faculty_id',
                'teacher_id'
            ]
        );

    $subjectSemesterColumn =
        firstExistingColumn(
            $conn,
            'subjects',
            [
                'semester_id'
            ]
        );

    $subjectDivisionColumn =
        firstExistingColumn(
            $conn,
            'subjects',
            [
                'division_id'
            ]
        );


    /*
    |--------------------------------------------------------------------------
    | Preferred: subject_divisions mapping
    |--------------------------------------------------------------------------
    */

    if (
        tableExists(
            $conn,
            'subject_divisions'
        )
        && $subjectIdColumn
        && $subjectNameColumn
    ) {

        $mappingSubjectColumn =
            firstExistingColumn(
                $conn,
                'subject_divisions',
                [
                    'subject_id'
                ]
            );

        $mappingDivisionColumn =
            firstExistingColumn(
                $conn,
                'subject_divisions',
                [
                    'division_id'
                ]
            );


        if (
            $mappingSubjectColumn
            && $mappingDivisionColumn
        ) {

            $sql = "

                SELECT
                    s.*,
                    sd.`$mappingDivisionColumn`
                        AS mapped_division_id,
                    d.`$divisionSemesterColumn`
                        AS mapped_semester_id

                FROM subjects s

                INNER JOIN subject_divisions sd
                    ON
                    s.`$subjectIdColumn`
                    =
                    sd.`$mappingSubjectColumn`

                INNER JOIN divisions d
                    ON
                    d.`$divisionIdColumn`
                    =
                    sd.`$mappingDivisionColumn`

                ORDER BY
                    s.`$subjectNameColumn`

            ";

            $result = mysqli_query(
                $conn,
                $sql
            );


            if ($result) {

                while (
                    $row =
                    mysqli_fetch_assoc($result)
                ) {

                    $divisionId =
                        (int)$row[
                            'mapped_division_id'
                        ];

                    $divisionId =
                        $divisionAliasMap[$divisionId]
                        ?? $divisionId;

                    if (
                        !isset(
                            $subjectMap[
                                $divisionId
                            ]
                        )
                    ) {
                        continue;
                    }


                    $facultyId = 0;

                    if (
                        $subjectFacultyColumn
                        &&
                        isset(
                            $row[
                                $subjectFacultyColumn
                            ]
                        )
                    ) {

                        $facultyId =
                            (int)$row[
                                $subjectFacultyColumn
                            ];

                    }


                    $subjectMap[
                        $divisionId
                    ][] = [

                        'subject_id' =>
                            (int)$row[
                                $subjectIdColumn
                            ],

                        'subject_name' =>
                            $row[
                                $subjectNameColumn
                            ],

                        // Required by Automatic / AI theory scheduling when base lectures are blank or zero.
                        'credits' => (float)($row['credits'] ?? 0),

                        'faculty_id' =>
                            $facultyId,

                        'lectures_per_week' => (int)($row['lectures_per_week'] ?? 0),
                        'practical_hours' => (int)($row['practical_hours'] ?? 0),

                        /*
                         * IMPORTANT: use the subject's own semester.
                         * The division's default semester is only the
                         * initial UI selection; it must not overwrite
                         * the semester attached to each mapped subject.
                         */
                        'semester_id' =>
                            ($subjectSemesterColumn && isset($row[$subjectSemesterColumn]))
                                ? (int)$row[$subjectSemesterColumn]
                                : 0

                    ];

                }

            }

        }

    }


    /*
    |--------------------------------------------------------------------------
    | Fallback:
    | subjects.division_id
    |--------------------------------------------------------------------------
    */

    if (
        $subjectDivisionColumn
        && $subjectIdColumn
        && $subjectNameColumn
    ) {

        $result = mysqli_query(
            $conn,
            "

                SELECT *
                FROM subjects

                ORDER BY
                    `$subjectNameColumn`

            "
        );


        if ($result) {

            while (
                $row =
                mysqli_fetch_assoc($result)
            ) {

                $divisionId =
                    (int)$row[
                        $subjectDivisionColumn
                    ];

                $divisionId =
                    $divisionAliasMap[$divisionId]
                    ?? $divisionId;


                if (
                    !isset(
                        $subjectMap[
                            $divisionId
                        ]
                    )
                ) {
                    continue;
                }


                /*
                | Avoid duplicates
                */

                $exists = false;

                foreach (
                    $subjectMap[
                        $divisionId
                    ]
                    as
                    $existingSubject
                ) {

                    if (
                        $existingSubject[
                            'subject_id'
                        ]
                        ==
                        (int)$row[
                            $subjectIdColumn
                        ]
                    ) {

                        $exists = true;
                        break;

                    }

                }


                if ($exists) {
                    continue;
                }


                $facultyId = 0;

                if (
                    $subjectFacultyColumn
                    &&
                    isset(
                        $row[
                            $subjectFacultyColumn
                        ]
                    )
                ) {

                    $facultyId =
                        (int)$row[
                            $subjectFacultyColumn
                        ];

                }


                $subjectMap[
                    $divisionId
                ][] = [

                    'subject_id' =>
                        (int)$row[
                            $subjectIdColumn
                        ],

                    'subject_name' =>
                        $row[
                            $subjectNameColumn
                        ],

                    // Required by Automatic / AI theory scheduling when base lectures are blank or zero.
                    'credits' => (float)($row['credits'] ?? 0),

                    'faculty_id' =>
                        $facultyId,

                    'lectures_per_week' => (int)($row['lectures_per_week'] ?? 0),
                    'practical_hours' => (int)($row['practical_hours'] ?? 0),

                    'semester_id' =>
                        (
                            $subjectSemesterColumn
                            && isset($row[$subjectSemesterColumn])
                        )
                        ? (int)$row[$subjectSemesterColumn]
                        : 0

                ];

            }

        }

    }

}


/* ============================================================
   CLASSROOMS
   ============================================================ */

$classrooms = [];

if (tableExists($conn, 'classrooms')) {

    $roomIdColumn =
        firstExistingColumn(
            $conn,
            'classrooms',
            [
                'room_id',
                'classroom_id',
                'id'
            ]
        );

    $roomNumberColumn =
        firstExistingColumn(
            $conn,
            'classrooms',
            [
                'room_no',
                'classroom_no',
                'room_number'
            ]
        );

    $roomNameColumn =
        firstExistingColumn(
            $conn,
            'classrooms',
            [
                'room_name',
                'classroom_name',
                'name'
            ]
        );

    if ($roomIdColumn) {

        $result = mysqli_query(
            $conn,
            "SELECT * FROM classrooms"
        );

        if ($result) {

            while (
                $row =
                mysqli_fetch_assoc($result)
            ) {

                $label = '';

                if (
                    $roomNumberColumn
                    &&
                    !empty(
                        $row[
                            $roomNumberColumn
                        ]
                    )
                ) {

                    $label =
                        $row[
                            $roomNumberColumn
                        ];

                }


                if (
                    $roomNameColumn
                    &&
                    !empty(
                        $row[
                            $roomNameColumn
                        ]
                    )
                ) {

                    if ($label !== '') {
                        $label .= ' - ';
                    }

                    $label .=
                        $row[
                            $roomNameColumn
                        ];

                }


                if ($label === '') {

                    $label =
                        'Room '
                        .
                        $row[
                            $roomIdColumn
                        ];

                }


                $classrooms[] = [

                    'id' =>
                        (int)$row[
                            $roomIdColumn
                        ],

                    'label' =>
                        $label

                ];

            }

        }

    }

}


/* ============================================================
   LABORATORIES
   ============================================================ */

$laboratories = [];

if (tableExists($conn, 'laboratories')) {

    $labIdColumn =
        firstExistingColumn(
            $conn,
            'laboratories',
            [
                'lab_id',
                'laboratory_id',
                'id'
            ]
        );

    $labNumberColumn =
        firstExistingColumn(
            $conn,
            'laboratories',
            [
                'lab_no',
                'laboratory_no',
                'lab_number'
            ]
        );

    $labNameColumn =
        firstExistingColumn(
            $conn,
            'laboratories',
            [
                'lab_name',
                'laboratory_name',
                'name'
            ]
        );


    if ($labIdColumn) {

        $result = mysqli_query(
            $conn,
            "SELECT * FROM laboratories"
        );

        if ($result) {

            while (
                $row =
                mysqli_fetch_assoc($result)
            ) {

                $label = '';


                if (
                    $labNumberColumn
                    &&
                    !empty(
                        $row[
                            $labNumberColumn
                        ]
                    )
                ) {

                    $label =
                        $row[
                            $labNumberColumn
                        ];

                }


                if (
                    $labNameColumn
                    &&
                    !empty(
                        $row[
                            $labNameColumn
                        ]
                    )
                ) {

                    if ($label !== '') {
                        $label .= ' - ';
                    }

                    $label .=
                        $row[
                            $labNameColumn
                        ];

                }


                if ($label === '') {

                    $label =
                        'Laboratory '
                        .
                        $row[
                            $labIdColumn
                        ];

                }


                $laboratories[] = [

                    'id' =>
                        (int)$row[
                            $labIdColumn
                        ],

                    'label' =>
                        $label

                ];

            }

        }

    }

}


/* ============================================================
   DAYS
   ============================================================ */

$days = [

    'Monday',
    'Tuesday',
    'Wednesday',
    'Thursday',
    'Friday',
    'Saturday'

];

?>



<style>

/* ============================================================
   MANUAL TIMETABLE
   ============================================================ */

.manual-builder-wrapper {
    padding: 28px 12px 50px;
}


.manual-hero {
    position: relative;
    overflow: hidden;

    padding: 28px 30px;

    border-radius: 22px;

    background:
        linear-gradient(
            135deg,
            #1544a7,
            #2f65d9,
            #5a46cf
        );

    color: #ffffff;

    margin-bottom: 22px;

    box-shadow:
        0 18px 40px
        rgba(32, 65, 145, 0.22);
}


.manual-hero::before {
    content: "";

    position: absolute;

    width: 220px;
    height: 220px;

    border-radius: 50%;

    top: -120px;
    right: -60px;

    background:
        rgba(255,255,255,0.10);
}


.manual-hero::after {
    content: "";

    position: absolute;

    width: 150px;
    height: 150px;

    border-radius: 50%;

    bottom: -100px;
    left: 35%;

    background:
        rgba(255,255,255,0.07);
}


.manual-hero-content {
    position: relative;
    z-index: 2;
}


.manual-hero h2 {
    margin: 0 0 5px;
    font-weight: 700;
}


.manual-hero p {
    margin: 0;
    opacity: 0.88;
}


.manual-card {
    border: 0;

    border-radius: 20px;

    background: #ffffff;

    box-shadow:
        0 10px 30px
        rgba(31, 41, 55, 0.08);

    margin-bottom: 20px;

    overflow: hidden;
}


.manual-card-header {
    padding: 18px 20px 8px;

    font-size: 17px;
    font-weight: 700;

    color: #26354a;
}


.manual-card-body {
    padding: 18px 20px 22px;
}


.scope-department {
    display: flex;

    align-items: center;
    gap: 10px;

    padding: 14px 16px;

    border:
        1px solid #e2e8f0;

    border-radius: 14px;

    cursor: pointer;

    transition: 0.2s;
}


.scope-department:hover {
    border-color: #3b82f6;

    background: #f8fbff;
}


.scope-department input {
    width: 18px;
    height: 18px;
}


.division-option {
    position: relative;

    display: block;

    padding: 13px 15px;

    border:
        1px solid #e5e7eb;

    border-radius: 12px;

    cursor: pointer;

    transition: 0.2s;

    margin-bottom: 10px;
}


.division-option:hover {
    background: #f8fbff;

    border-color: #60a5fa;
}


.division-option input {
    margin-right: 9px;
}


.subject-panel {
    min-height: 500px;

    border-right:
        1px solid #e5e7eb;
}


.subject-list {
    display: flex;

    flex-direction: column;

    gap: 8px;

    max-height: 520px;

    overflow-y: auto;
}


.subject-item {
    padding: 13px 14px;

    border-radius: 10px;

    background: #f4f7fb;

    border-left:
        3px solid #2563eb;

    cursor: grab;

    font-size: 15px;
    line-height: 1.4;

    transition: 0.2s;

    user-select: none;
    touch-action: none;
}

.subject-item.pointer-dragging {
    opacity: .55;
    transform: scale(.98);
    cursor: grabbing !important;
}

body.manual-dragging,
body.manual-dragging * {
    user-select: none !important;
}

.subject-item:hover {
    transform:
        translateX(3px);

    background: #eaf2ff;
}


.subject-empty {
    padding: 25px 15px;

    text-align: center;

    color: #94a3b8;

    font-size: 13px;
}


.manual-grid-wrapper {
    overflow-x: auto;
}


.manual-grid {
    width: 100%;

    min-width: 950px;

    border-collapse: separate;

    border-spacing: 0;
}


.manual-grid th {
    padding: 15px 12px;

    background: #243041;

    color: #ffffff;

    text-align: center;

    font-size: 13px;

    border-right:
        1px solid #334155;
}


.manual-grid th:first-child {
    min-width: 120px;
}


.manual-grid th:not(:first-child) {
    min-width: 170px;
}


.manual-grid td {
    height: 82px;

    padding: 8px;

    border-right:
        1px solid #e2e8f0;

    border-bottom:
        1px solid #e2e8f0;

    background: #ffffff;
}


.manual-grid td:first-child {
    text-align: center;

    font-weight: 700;

    font-size: 13px;

    background: #f8fafc;
}


.timetable-slot {
    position: relative;

    cursor: pointer;

    transition: 0.15s;
}


.timetable-slot:hover {
    background: #f8fbff !important;
}


.timetable-slot.drag-over {
    background: #e8f1ff !important;

    outline:
        2px dashed #2563eb;

    outline-offset: -5px;
}


.slot-placeholder {
    display: flex;

    height: 100%;

    align-items: center;
    justify-content: center;

    color: #a0aec0;

    font-size: 12px;
}


.timetable-entry {
    position: relative;
    touch-action: none;

    height: 100%;

    padding: 10px 28px 10px 10px;

    border-radius: 9px;

    background:
        linear-gradient(
            135deg,
            #e9f1ff,
            #dce9ff
        );

    border-left:
        3px solid #2563eb;
}


.entry-dragging {
    opacity: 0.45;
    cursor: grabbing !important;
}

.entry-subject {
    font-size: 14px;

    font-weight: 700;

    color: #1e293b;

    margin-bottom: 5px;
}


.entry-resource {
    font-size: 12px;

    color: #475569;
}


.entry-remove {
    position: absolute;

    top: 5px;
    right: 7px;

    border: 0;

    background: transparent;

    color: #dc2626;

    font-size: 16px;

    cursor: pointer;
}


.break-row td {
    height: 42px !important;

    background: #fff7ed !important;

    color: #b45309;

    font-weight: 700;

    text-align: center;
}


.context-menu {
    position: fixed;

    z-index: 9999;

    display: none;

    width: 190px;

    padding: 7px;

    border-radius: 12px;

    background: #ffffff;

    box-shadow:
        0 12px 35px
        rgba(15,23,42,0.22);

    border:
        1px solid #e5e7eb;
}


.context-menu button {
    width: 100%;

    padding: 10px 12px;

    border: 0;

    border-radius: 8px;

    background: transparent;

    text-align: left;

    font-size: 13px;

    cursor: pointer;
}


.context-menu button:hover {
    background: #f1f5f9;
}


.context-menu .danger:hover {
    background: #fef2f2;

    color: #dc2626;
}


.resource-select {
    display: none;
}


.resource-select.active {
    display: block;
}


.selected-slot-info {
    padding: 12px 15px;

    border-radius: 10px;

    background: #eff6ff;

    color: #1e40af;

    font-size: 13px;

    margin-bottom: 16px;
}


@media (max-width: 992px) {

    .subject-panel {
        border-right: 0;

        border-bottom:
            1px solid #e5e7eb;

        min-height: auto;

        margin-bottom: 20px;

        padding-bottom: 20px;
    }

}


/* ============================================================
   POLISHED TIMETABLE / BACKGROUND
   ============================================================ */
.manual-builder-wrapper {
    background: linear-gradient(135deg, #f4f8ff 0%, #eef4ff 45%, #f8fbff 100%);
    min-height: calc(100vh - 90px);
    padding-bottom: 30px;
}

.manual-card {
    background: rgba(255,255,255,.96);
    border: 1px solid #dbe5f1;
    border-radius: 18px;
    box-shadow: 0 10px 30px rgba(15, 35, 65, .08);
    overflow: hidden;
}

.manual-grid-wrapper {
    overflow-x: auto;
    background: linear-gradient(180deg, #f8fbff 0%, #eef4fb 100%);
    min-height: 520px;
}

.manual-grid {
    width: 100%;
    min-width: 980px;
    border-collapse: separate;
    border-spacing: 0;
    background: #ffffff;
    border: 1px solid #cbd7e6;
    border-radius: 12px;
    overflow: hidden;
    box-shadow: 0 8px 22px rgba(15, 23, 42, .08);
}

.manual-grid thead th {
    background: linear-gradient(135deg, #16243a, #24364f);
    color: #fff;
    border-right: 1px solid rgba(255,255,255,.12);
    border-bottom: 2px solid #0f1b2d;
    text-align: center;
    vertical-align: middle;
    padding: 10px 8px;
}

.manual-grid thead th:first-child {
    width: 120px;
    min-width: 120px;
    position: sticky;
    left: 0;
    z-index: 5;
}

.manual-grid tbody td {
    height: 78px;
    min-width: 145px;
    padding: 7px;
    border-right: 1px solid #d7e0eb;
    border-bottom: 1px solid #d7e0eb;
    background: #ffffff;
    vertical-align: middle;
    text-align: center;
}

.manual-grid tbody td:first-child {
    min-width: 120px;
    width: 120px;
    background: #f5f8fc;
    color: #17263c;
    font-weight: 800;
    position: sticky;
    left: 0;
    z-index: 3;
}

.manual-grid tbody tr:nth-child(even) td:not(:first-child) {
    background: #fbfdff;
}

.manual-grid .timetable-slot {
    transition: background .15s ease, box-shadow .15s ease, transform .15s ease;
}

.manual-grid .timetable-slot:hover {
    background: #f0f6ff !important;
    box-shadow: inset 0 0 0 2px #bfdbfe;
}

.manual-grid .timetable-slot.drag-over {
    background: #dbeafe !important;
    box-shadow: inset 0 0 0 3px #2563eb;
}

.slot-placeholder {
    color: #94a3b8;
    font-size: 12px;
    font-weight: 500;
}

.timetable-entry {
    position: relative;
    min-height: 62px;
    padding: 10px 20px 8px 9px;
    border-left: 4px solid #2563eb;
    border-radius: 10px;
    background: linear-gradient(135deg, #eaf2ff, #dbeafe);
    text-align: left;
    cursor: grab;
    box-shadow: 0 4px 10px rgba(37,99,235,.10);
}

.timetable-entry:active { cursor: grabbing; }
.timetable-entry.entry-dragging { opacity: .45; transform: scale(.98); }

.entry-subject {
    color: #10213b;
    font-size: 12px;
    line-height: 1.35;
    font-weight: 800;
    padding-right: 8px;
}

.entry-faculty {
    font-weight: 700;
    color: #1d4ed8 !important;
}

.entry-resource {
    margin-top: 5px;
    color: #334155;
    font-size: 12px;
    line-height: 1.25;
}

.break-row td {
    height: 48px !important;
    background: linear-gradient(90deg, #fff7ed, #fffbeb) !important;
    color: #c2410c !important;
    border-top: 1px solid #fed7aa;
    border-bottom: 1px solid #fed7aa;
    font-weight: 800;
    text-align: center;
    letter-spacing: .3px;
}

.division-header-cell {
    min-width: 125px;
    vertical-align: middle;
}
.division-header-name {
    font-weight: 700;
    margin-bottom: 6px;
}
.division-semester-setting {
    margin-top: 4px;
}

.division-semester-label {
    display: block;
    font-size: 10px;
    font-weight: 600;
    margin-bottom: 3px;
}

.division-semester-select {
    min-width: 105px;
    font-size: 11px;
    padding: 3px 22px 3px 6px;
    height: 30px;
}

.division-room-setting {
    margin-top: 4px;
}
.division-room-label {
    display: block;
    font-size: 10px;
    font-weight: 600;
    margin-bottom: 3px;
}
.division-room-select {
    min-width: 105px;
    font-size: 11px;
    padding: 3px 22px 3px 6px;
    height: 30px;
}

/* ============================================================
   TEACHER NOTES PANEL
   ============================================================ */

.teacher-notes-card {
    border: 1px solid #dbe7f6;
    background: linear-gradient(180deg, #fbfdff 0%, #f8fbff 100%);
}

.teacher-notes-toggle {
    width: 100%;
    border: 0;
    background: transparent;
    color: inherit;
    text-align: left;
    padding: 0;
}

.teacher-notes-summary {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 14px;
    width: 100%;
}

.teacher-notes-title {
    display: flex;
    align-items: center;
    gap: 9px;
    font-weight: 750;
}

.teacher-notes-icon {
    width: 34px;
    height: 34px;
    border-radius: 10px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    background: #eff6ff;
    color: #2563eb;
}

.teacher-notes-count {
    min-width: 28px;
    height: 24px;
    padding: 0 8px;
    border-radius: 999px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    background: #2563eb;
    color: #fff;
    font-size: 11px;
    font-weight: 800;
}

.teacher-notes-panel {
    display: none;
    margin-top: 16px;
}

.teacher-notes-panel.show {
    display: block;
}

.teacher-note-item {
    border: 1px solid #e5edf7;
    background: #fff;
    border-radius: 13px;
    padding: 14px;
    margin-bottom: 10px;
}

.teacher-note-item:last-child {
    margin-bottom: 0;
}

.teacher-note-top {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 12px;
}

.teacher-note-teacher {
    font-size: 13px;
    font-weight: 800;
    color: #10213b;
}

.teacher-note-type {
    display: inline-flex;
    align-items: center;
    padding: 5px 8px;
    border-radius: 999px;
    background: #eff6ff;
    color: #1d4ed8;
    font-size: 10px;
    font-weight: 750;
    white-space: nowrap;
}

.teacher-note-meta {
    margin-top: 4px;
    color: #64748b;
    font-size: 11px;
    line-height: 1.5;
}

.teacher-note-message {
    margin-top: 10px;
    padding: 11px 12px;
    border-radius: 10px;
    background: #f8fafc;
    border: 1px solid #edf1f6;
    color: #334155;
    font-size: 12px;
    line-height: 1.55;
    white-space: pre-wrap;
}

.teacher-note-actions {
    margin-top: 10px;
    display: flex;
    flex-wrap: wrap;
    gap: 7px;
}

.teacher-note-hint {
    font-size: 11px;
    color: #64748b;
}

.teacher-note-status {
    font-size: 10px;
    font-weight: 750;
    padding: 5px 8px;
    border-radius: 999px;
}

.teacher-note-status.pending {
    color: #c2410c;
    background: #fff7ed;
}

.teacher-note-status.approved {
    color: #047857;
    background: #ecfdf5;
}

.teacher-note-empty {
    color: #64748b;
    text-align: center;
    padding: 18px 10px;
    font-size: 12px;
}


/* ============================================================
   FINAL UI OVERRIDES — Manual Timetable Builder
   Scoped to this page to avoid changing the rest of the dashboard.
   ============================================================ */
.manual-builder-wrapper {
    box-sizing: border-box;
    padding: 28px 24px 40px;
    background: linear-gradient(135deg, #f4f7fc 0%, #eef4ff 52%, #f8faff 100%);
    min-height: calc(100vh - 90px);
    color: #17243b;
}
.manual-builder-wrapper *,
.manual-builder-wrapper *::before,
.manual-builder-wrapper *::after { box-sizing: border-box; }

.manual-builder-wrapper .manual-hero {
    display: flex;
    align-items: center;
    min-height: 118px;
    padding: 26px 30px;
    margin: 0 0 22px;
    border: 1px solid rgba(255,255,255,.22);
    border-radius: 20px;
    background: linear-gradient(115deg, #1765f5 0%, #3157f5 52%, #7138ef 100%);
    box-shadow: 0 14px 32px rgba(37, 83, 190, .18);
}
.manual-builder-wrapper .manual-hero-content { position: relative; z-index: 2; width: 100%; }
.manual-builder-wrapper .manual-hero h2,
.manual-builder-wrapper .manual-hero h2 i,
.manual-builder-wrapper .manual-hero-content h2 {
    color: #fff !important;
    font-size: clamp(24px, 2.2vw, 32px);
    line-height: 1.25;
    font-weight: 800;
    letter-spacing: -.35px;
    text-shadow: 0 1px 2px rgba(0,0,0,.12);
}
.manual-builder-wrapper .manual-hero p,
.manual-builder-wrapper .manual-hero-content p {
    color: rgba(255,255,255,.96) !important;
    font-size: 14px;
    line-height: 1.65;
    margin: 5px 0 0;
    opacity: 1;
}

.manual-builder-wrapper .manual-card {
    margin-bottom: 20px;
    border: 1px solid #dce6f4;
    border-radius: 18px;
    background: #fff;
    box-shadow: 0 8px 24px rgba(24, 45, 80, .06);
    overflow: hidden;
}
.manual-builder-wrapper .manual-card-header {
    padding: 20px 22px 8px;
    color: #172b4d;
    font-size: 17px;
    line-height: 1.4;
    font-weight: 800;
}
.manual-builder-wrapper .manual-card-body { padding: 18px 22px 22px; }
.manual-builder-wrapper .form-label {
    display: block;
    margin-bottom: 8px;
    color: #263a59;
    font-size: 13px;
    font-weight: 700;
}
.manual-builder-wrapper .form-control,
.manual-builder-wrapper .form-select {
    width: 100%;
    min-height: 43px;
    border: 1px solid #d5dfed;
    border-radius: 10px;
    background-color: #fff;
    color: #253858;
    font-size: 13px;
    box-shadow: none;
    transition: border-color .18s ease, box-shadow .18s ease;
}
.manual-builder-wrapper .form-control:focus,
.manual-builder-wrapper .form-select:focus {
    border-color: #4f7ff5;
    box-shadow: 0 0 0 3px rgba(59, 130, 246, .13);
    outline: none;
}
.manual-builder-wrapper #updateGridButton {
    min-height: 44px;
    border: 1px solid #1d5ce8;
    border-radius: 10px;
    background: linear-gradient(100deg, #2164ed, #3b5eea);
    color: #fff;
    font-weight: 750;
    box-shadow: 0 5px 12px rgba(37, 99, 235, .16);
    transition: transform .18s ease, box-shadow .18s ease, filter .18s ease;
}
.manual-builder-wrapper #updateGridButton:hover {
    filter: brightness(1.04);
    transform: translateY(-1px);
    box-shadow: 0 8px 16px rgba(37, 99, 235, .22);
}
.manual-builder-wrapper .teacher-notes-card { background: #fff; }
.manual-builder-wrapper .teacher-notes-card .manual-card-header { padding: 18px 20px; }
.manual-builder-wrapper .teacher-notes-toggle { color: #172b4d; text-decoration: none; }
.manual-builder-wrapper .teacher-notes-toggle:focus-visible {
    outline: 3px solid rgba(59,130,246,.3);
    outline-offset: 4px;
    border-radius: 8px;
}
.manual-builder-wrapper .teacher-notes-title { color: #172b4d; }
.manual-builder-wrapper .teacher-notes-title small { color: #64748b !important; line-height: 1.5; }
.manual-builder-wrapper .teacher-notes-panel { padding: 0 20px 20px; }
.manual-builder-wrapper .scope-department,
.manual-builder-wrapper .division-option {
    border-color: #dce5f1;
    background: #fff;
    color: #30435f;
}
.manual-builder-wrapper .scope-department:focus-within,
.manual-builder-wrapper .division-option:focus-within {
    border-color: #4f7ff5;
    box-shadow: 0 0 0 3px rgba(59,130,246,.1);
}
.manual-builder-wrapper .subject-panel { color: #263a59; }
.manual-builder-wrapper .subject-item { color: #203653; }
.manual-builder-wrapper .manual-grid-wrapper { border-radius: 12px; }
.manual-builder-wrapper .manual-grid { color: #23344d; }
.manual-builder-wrapper .manual-grid th { color: #fff; }
.manual-builder-wrapper .manual-grid td { overflow-wrap: anywhere; }

@media (max-width: 768px) {
    .manual-builder-wrapper { padding: 18px 12px 28px; }
    .manual-builder-wrapper .manual-hero { min-height: 0; padding: 22px 18px; border-radius: 16px; }
    .manual-builder-wrapper .manual-hero h2,
    .manual-builder-wrapper .manual-hero-content h2 { font-size: 23px; }
    .manual-builder-wrapper .manual-hero p,
    .manual-builder-wrapper .manual-hero-content p { font-size: 13px; }
    .manual-builder-wrapper .manual-card { border-radius: 15px; }
    .manual-builder-wrapper .manual-card-header { padding: 16px 16px 6px; }
    .manual-builder-wrapper .manual-card-body { padding: 15px 16px 18px; }
    .manual-builder-wrapper .teacher-notes-card .manual-card-header { padding: 16px; }
    .manual-builder-wrapper .teacher-notes-panel { padding: 0 16px 16px; }
}

</style>



<div class="container-fluid manual-builder-wrapper">


    <!-- =====================================================
         HERO
         ===================================================== -->

    <div class="manual-hero">

        <div class="manual-hero-content">

            <h2>
                <i class="bi bi-calendar2-week me-2"></i>
                Manual Timetable Builder
            </h2>

            <p>
                Create a combined timetable for FY, SY and TY
                using drag & drop or right-click quick assignment.
            </p>

        </div>

    </div>



    <!-- =====================================================
         TIMETABLE SETTINGS
         ===================================================== -->

    <div class="manual-card">

        <div class="manual-card-header">

            <i class="bi bi-gear me-2"></i>
            Timetable Settings

        </div>


        <div class="manual-card-body">

            <div class="row g-3">

                <div class="col-lg-3">
                    <label class="form-label">Timetable Day</label>
                    <select class="form-select" id="manualDay">
                        <option value="Monday">Monday</option>
                        <option value="Tuesday">Tuesday</option>
                        <option value="Wednesday">Wednesday</option>
                        <option value="Thursday">Thursday</option>
                        <option value="Friday">Friday</option>
                        <option value="Saturday">Saturday</option>
                    </select>
                    <small class="text-muted">The grid shown below is saved for this day.</small>
                </div>

                <div class="col-lg-3">

                    <label class="form-label">
                        College Start
                    </label>

                    <input
                        type="time"
                        class="form-control"
                        id="collegeStart"
                        value="07:30"
                    >

                </div>


                <div class="col-lg-3">

                    <label class="form-label">
                        College End
                    </label>

                    <input
                        type="time"
                        class="form-control"
                        id="collegeEnd"
                        value="13:00"
                    >

                </div>


                <div class="col-lg-3">

                    <label class="form-label">
                        Lecture Duration
                    </label>

                    <select
                        class="form-select"
                        id="lectureDuration"
                    >

                        <option value="45">
                            45 Minutes
                        </option>

                        <option
                            value="60"
                            selected
                        >
                            60 Minutes
                        </option>

                        <option value="90">
                            90 Minutes
                        </option>

                        <option value="120">
                            120 Minutes
                        </option>

                    </select>

                </div>


                <div class="col-lg-3">

                    <label class="form-label">
                        Break
                    </label>

                    <select
                        class="form-select"
                        id="breakAfter"
                    >

                        <option value="0">
                            No Break
                        </option>

                        <option value="3" selected>
                            After 3 Lectures
                        </option>

                        <option value="4">
                            After 4 Lectures
                        </option>

                    </select>

                </div>


                <div class="col-lg-12">

                    <button
                        type="button"
                        class="btn btn-primary w-100"
                        id="updateGridButton"
                    >

                        <i class="bi bi-arrow-repeat me-1"></i>

                        Update Timetable Grid

                    </button>

                </div>

            </div>

        </div>

    </div>



    <!-- =====================================================
         TEACHER NOTES / REQUESTS
         ===================================================== -->

    <div class="manual-card teacher-notes-card">

        <div class="manual-card-header">

            <button
                type="button"
                class="teacher-notes-toggle"
                id="teacherNotesToggle"
                aria-expanded="false"
                aria-controls="teacherNotesPanel"
            >

                <div class="teacher-notes-summary">

                    <div class="teacher-notes-title">

                        <span class="teacher-notes-icon">
                            <i class="bi bi-chat-left-text"></i>
                        </span>

                        <span>
                            Teacher Notes & Requests

                            <small
                                class="d-block text-muted fw-normal mt-1"
                            >
                                Check teacher availability and timetable requests before assigning classes.
                            </small>
                        </span>

                    </div>

                    <span class="teacher-notes-count">
                        <?php echo count($manualTeacherRequests); ?>
                    </span>

                </div>

            </button>

        </div>


        <div
            id="teacherNotesPanel"
            class="teacher-notes-panel"
        >

            <?php if (empty($manualTeacherRequests)): ?>

                <div class="teacher-note-empty">
                    <i class="bi bi-check-circle me-1"></i>
                    No pending or approved teacher notes are available.
                </div>

            <?php else: ?>

                <?php foreach ($manualTeacherRequests as $request): ?>

                    <?php
                    $requestType = (string)($request['request_type'] ?? 'general');
                    $requestStatus = strtolower((string)($request['status'] ?? 'pending'));
                    $teacherName = trim((string)($request['faculty_name'] ?? '')) ?: 'Teacher';

                    $target = [];

                    if (!empty($request['department_name'])) {
                        $target[] = (string)$request['department_name'];
                    }

                    if (!empty($request['semester_number'])) {
                        $target[] = 'Sem ' . (int)$request['semester_number'];
                    }

                    if (!empty($request['division_name'])) {
                        $target[] = (string)$request['division_name'];
                    }

                    $targetText = implode(' • ', $target);

                    $requestCountText = '';

                    if (!empty($request['requested_count'])) {
                        $requestCountText =
                            ' • ' .
                            (int)$request['requested_count'] .
                            ' session(s)';
                    }

                    $slotText = '';

                    if (!empty($request['preferred_slot'])) {
                        $slotText =
                            ' • Slot ' .
                            (string)$request['preferred_slot'];
                    }
                    ?>

                    <div
                        class="teacher-note-item"
                        data-request-status="<?php echo esc($requestStatus); ?>"
                    >

                        <div class="teacher-note-top">

                            <div>

                                <div class="teacher-note-teacher">
                                    <i class="bi bi-person-circle me-1"></i>
                                    <?php echo esc($teacherName); ?>
                                </div>

                                <div class="teacher-note-meta">

                                    <?php echo esc(requestDateLabel(
                                        $request['request_date'] ?? null
                                    )); ?>

                                    <?php if ($targetText !== ''): ?>
                                        • <?php echo esc($targetText); ?>
                                    <?php endif; ?>

                                    <?php echo esc($requestCountText); ?>
                                    <?php echo esc($slotText); ?>

                                </div>

                            </div>

                            <div class="text-end">

                                <span class="teacher-note-type">
                                    <?php echo esc(requestTypeLabel($requestType)); ?>
                                </span>

                                <div class="mt-1">

                                    <span class="teacher-note-status <?php echo $requestStatus === 'approved' ? 'approved' : 'pending'; ?>">
                                        <?php echo esc(ucfirst($requestStatus)); ?>
                                    </span>

                                </div>

                            </div>

                        </div>


                        <div class="teacher-note-message">
                            <?php echo nl2br(esc((string)($request['message'] ?? ''))); ?>
                        </div>


                        <div class="teacher-note-actions">

                            <a
                                href="/university_timetable/admin_requests.php"
                                class="btn btn-sm btn-outline-primary"
                                target="_blank"
                                rel="noopener"
                            >
                                <i class="bi bi-eye me-1"></i>
                                View Request
                            </a>

                            <span class="teacher-note-hint align-self-center">
                                Review this note before assigning the timetable slot.
                            </span>

                        </div>

                    </div>

                <?php endforeach; ?>

            <?php endif; ?>

        </div>

    </div>



    <!-- =====================================================
         DEPARTMENT + DIVISION SELECTION
         ===================================================== -->

    <form
        method="POST"
        action="/university_timetable/dashboard.php?page=manual_timetable"
    >

        <div class="manual-card">

            <div class="manual-card-header">

                <i class="bi bi-diagram-3 me-2"></i>
                Select Timetable Scope

            </div>


            <div class="manual-card-body">

                <div class="row g-3">


                    <!-- Departments -->

                    <div class="col-lg-5">

                        <label class="form-label fw-bold">

                            Departments

                        </label>


                        <div class="row g-2">

                            <?php foreach ($departments as $department): ?>

                                <div class="col-md-6">

                                    <label
                                        class="scope-department"
                                    >

                                        <input
                                            type="checkbox"
                                            name="selected_departments[]"
                                            value="<?php
                                                echo $department['id'];
                                            ?>"
                                            <?php

                                            echo in_array(
                                                $department['id'],
                                                $selectedDepartments
                                            )
                                            ? 'checked'
                                            : '';

                                            ?>
                                        >

                                        <span>

                                            <?php
                                            echo esc(
                                                $department['name']
                                            );
                                            ?>

                                        </span>

                                    </label>

                                </div>

                            <?php endforeach; ?>

                        </div>


                        <small class="text-muted d-block mt-2">

                            Select CS only, IT only,
                            or both departments.

                        </small>

                    </div>



                    <!-- Divisions -->

                    <div class="col-lg-7">

                        <label class="form-label fw-bold">

                            Divisions

                        </label>


                        <div class="row">

                            <?php foreach ($uniqueDivisions as $division): ?>

                                <div class="col-md-4">

                                    <label
                                        class="division-option"
                                    >

                                        <input
                                            type="checkbox"
                                            name="selected_divisions[]"
                                            value="<?php
                                                echo $division['id'];
                                            ?>"
                                            <?php

                                            echo in_array(
                                                $division['id'],
                                                $selectedDivisionIds
                                            )
                                            ? 'checked'
                                            : '';

                                            ?>
                                        >

                                        <strong>

                                            <?php
                                            echo esc(
                                                $division['name']
                                            );
                                            ?>

                                        </strong>

                                    </label>

                                </div>

                            <?php endforeach; ?>

                        </div>


                        <small class="text-muted">

                            Example:
                            FYCS, SYCS, TYCS,
                            FYIT, SYIT and TYIT.

                        </small>

                    </div>


                    <div class="col-12">

                        <button
                            type="submit"
                            class="btn btn-primary"
                        >

                            <i class="bi bi-check2-circle me-1"></i>

                            Load Selected Divisions

                        </button>

                    </div>

                </div>

            </div>

        </div>

    </form>



    <!-- =====================================================
         MANUAL TIMETABLE
         ===================================================== -->

    <div class="manual-card">

        <div class="manual-card-header d-flex
                    justify-content-between
                    align-items-center">

            <div>

                <i class="bi bi-table me-2"></i>

                Manual Timetable

            </div>


            <button
                type="button"
                class="btn btn-sm btn-outline-danger"
                id="clearTimetable"
            >

                <i class="bi bi-trash me-1"></i>

                Clear Timetable

            </button>

        </div>


        <div class="manual-card-body p-0">

            <div class="row g-0">


                <!-- =========================================
                     SUBJECT PANEL
                     ========================================= -->

                <div class="col-lg-3">

                    <div
                        class="subject-panel p-3"
                    >

                        <div class="d-flex align-items-center justify-content-between gap-2 mb-2">
                            <h6 class="fw-bold mb-0">
                                <i class="bi bi-book me-1"></i>
                                Subjects
                            </h6>
                            <button type="button" class="btn btn-sm btn-outline-primary" id="refreshSubjectsButton" title="Refresh subjects without clearing the manual timetable">
                                <i class="bi bi-arrow-clockwise me-1"></i>Refresh
                            </button>
                        </div>


                        <p
                            class="text-muted small"
                        >

                            Select a semester above a division, then click a cell.
                            Only subjects mapped to that division and semester are shown.

                        </p>


                        <div
                            class="selected-slot-info"
                            id="selectedColumnInfo"
                        >

                            Select a timetable column.

                        </div>


                        <div
                            class="subject-list"
                            id="subjectList"
                        >

                            <div
                                class="subject-empty"
                            >

                                Select a timetable cell
                                to view subjects.

                            </div>

                        </div>

                    </div>

                </div>



                <!-- =========================================
                     TIMETABLE GRID
                     ========================================= -->

                <div class="col-lg-9">

                    <div
                        class="manual-grid-wrapper p-3"
                    >

                        <table
                            class="manual-grid"
                            id="manualTimetable"
                        >

                            <thead>

                                <tr>

                                    <th>
                                        TIME
                                    </th>


                                    <?php foreach (
                                        $selectedDivisions
                                        as
                                        $division
                                    ): ?>

                                        <th
                                            data-division-id="<?php
                                                echo $division['id'];
                                            ?>"
                                            class="division-header-cell"
                                        >
                                            <div class="division-header-name">
                                                <?php
                                                echo esc(
                                                    $division['name']
                                                );
                                                ?>
                                            </div>

                                            <div class="division-semester-setting">
                                                <label
                                                    for="semesterFilter_<?php echo $division['id']; ?>"
                                                    class="division-semester-label"
                                                >
                                                    Semester
                                                </label>

                                                <select
                                                    id="semesterFilter_<?php echo $division['id']; ?>"
                                                    class="form-select form-select-sm division-semester-select"
                                                    data-division-id="<?php echo $division['id']; ?>"
                                                    title="Show subjects from this semester in the left panel"
                                                >
                                                    <option value="" selected disabled>
                                                        Select semester (required)
                                                    </option>

                                                    <?php
                                                    $divisionNameForSemester = strtoupper(trim((string)$division['name']));
                                                    $allowedSemesterNumbers = (strpos($divisionNameForSemester, 'FY') === 0)
                                                        ? [1, 2]
                                                        : ((strpos($divisionNameForSemester, 'SY') === 0)
                                                            ? [3, 4]
                                                            : ((strpos($divisionNameForSemester, 'TY') === 0) ? [5, 6] : []));
                                                    foreach ($semesterOptions as $semester):
                                                        $semesterNumberForOption = (int)preg_replace('/\D+/', '', (string)($semester['number'] ?? $semester['id']));
                                                        if ($allowedSemesterNumbers && !in_array($semesterNumberForOption, $allowedSemesterNumbers, true)) {
                                                            continue;
                                                        }
                                                    ?>
                                                        <option value="<?php echo (int)$semester['id']; ?>">
                                                            <?php echo esc($semester['label']); ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>

                                            <div class="division-room-setting">
                                                <label
                                                    for="defaultRoom_<?php echo $division['id']; ?>"
                                                    class="division-room-label"
                                                >
                                                    Room No.
                                                </label>

                                                <select
                                                    id="defaultRoom_<?php echo $division['id']; ?>"
                                                    class="form-select form-select-sm division-room-select"
                                                    data-division-id="<?php echo $division['id']; ?>"
                                                    title="Optional default classroom for this division"
                                                >
                                                    <option value="">
                                                        No default room
                                                    </option>

                                                    <?php foreach (
                                                        $classrooms
                                                        as
                                                        $classroom
                                                    ): ?>
                                                        <option
                                                            value="<?php echo $classroom['id']; ?>"
                                                        >
                                                            <?php echo esc($classroom['label']); ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>
                                        </th>

                                    <?php endforeach; ?>


                                </tr>

                            </thead>


                            <tbody
                                id="timetableBody"
                            >

                            </tbody>

                        </table>

                    </div>

                </div>


            </div>

        </div>

    </div>



    <!-- =====================================================
         ACTION BUTTONS
         ===================================================== -->

    <div class="manual-card">

        <div class="manual-card-body d-flex flex-column gap-3">
            <div class="border rounded-3 p-3 bg-light">
                <div class="fw-semibold mb-1"><i class="bi bi-flask me-1"></i>Optional Practical Allocation</div>
                <div class="text-muted small mb-3">Choose the total number of practical blocks to try for the currently generated day. Fixed practicals count toward this target; remaining blocks are selected from Automatic/AI subjects. Leave blank for a random target. Each practical usually occupies two consecutive periods.</div>
                <div class="row g-2">
                    <?php foreach ($selectedDivisions as $practicalDivision): ?>
                        <div class="col-6 col-md-4 col-xl-2">
                            <label class="form-label small fw-semibold" for="manualPracticalCount_<?php echo (int)$practicalDivision['id']; ?>">
                                <?php echo esc($practicalDivision['name']); ?>
                            </label>
                            <select class="form-select form-select-sm manual-practical-count" id="manualPracticalCount_<?php echo (int)$practicalDivision['id']; ?>" data-division-id="<?php echo (int)$practicalDivision['id']; ?>">
                                <option value="">Automatic / Random</option>
                                <?php for ($practicalCount = 0; $practicalCount <= 4; $practicalCount++): ?>
                                    <option value="<?php echo $practicalCount; ?>"><?php echo $practicalCount; ?> practical<?php echo $practicalCount === 1 ? '' : 's'; ?></option>
                                <?php endfor; ?>
                            </select>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="d-flex flex-wrap gap-2 align-items-center">
                <button type="button" class="btn btn-warning" id="generateRandomManualButton"><i class="bi bi-shuffle me-1"></i>Generate Random Timetable</button>
                <button type="button" class="btn btn-outline-info" id="openMergeLecturesButton"><i class="bi bi-people-fill me-1"></i>Merge Lectures</button>
                <button type="button" class="btn btn-success" id="saveTimetableButton"><i class="bi bi-cloud-check me-1"></i>Save Timetable to Database</button>
                <button type="button" class="btn btn-outline-primary" id="exportExcelButton"><i class="bi bi-file-earmark-excel me-1"></i>Export Excel</button>
                <button type="button" class="btn btn-outline-primary" id="exportWordButton"><i class="bi bi-file-earmark-word me-1"></i>Export Word</button>
                <button type="button" class="btn btn-outline-primary" id="exportPngButton"><i class="bi bi-image me-1"></i>Export PNG</button>
            </div>
            <div class="row g-2 align-items-end border rounded-3 p-3 bg-light">
                <div class="col-md-5"><label class="form-label fw-semibold" for="manualTimetableName">Timetable name / version</label><input class="form-control" id="manualTimetableName" maxlength="100" placeholder="e.g. FYCS Sem 1 - Draft 2"></div>
                <div class="col-md-auto"><button type="button" class="btn btn-primary" id="saveManualVersionButton"><i class="bi bi-bookmark-plus me-1"></i>Save Version</button></div>
                <div class="col-md-5"><label class="form-label fw-semibold" for="savedManualVersions">Saved versions</label><select class="form-select" id="savedManualVersions"><option value="">Choose a saved version</option></select></div>
                <div class="col-md-auto d-flex gap-2"><button type="button" class="btn btn-outline-success" id="loadManualVersionButton">Load</button><button type="button" class="btn btn-outline-danger" id="deleteManualVersionButton">Delete</button></div>
                <div class="col-12"><small class="text-muted">Named versions are saved in this browser. Use “Save Timetable to Database” to save individual timetable entries to MySQL.</small></div>
            </div>
            <div id="manualTimetableReport" class="border rounded-3 p-3" aria-live="polite"></div>
        </div>

    </div>


</div>



<!-- =========================================================
     MERGE LECTURES MODAL (MANUAL TIMETABLE ONLY)
     ========================================================= -->
<div class="modal fade" id="mergeLecturesModal" tabindex="-1" aria-labelledby="mergeLecturesTitle" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="mergeLecturesTitle"><i class="bi bi-people-fill me-2"></i>Merge Lectures</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <p class="text-muted small">Create one shared theory lecture for two or more course/divisions at the same day and time. The subject and teacher must be mapped to every selected course. This does not change the Genetic Algorithm generator.</p>
        <div class="mb-3">
          <label class="form-label fw-semibold">Courses / Divisions (select at least two)</label>
          <div id="mergeDivisionChoices" class="row g-2"></div>
        </div>
        <div class="row g-3">
          <div class="col-md-6"><label class="form-label fw-semibold" for="mergeSubject">Common subject</label><select id="mergeSubject" class="form-select"><option value="">Select courses first</option></select></div>
          <div class="col-md-6"><label class="form-label fw-semibold" for="mergeFaculty">Common faculty</label><select id="mergeFaculty" class="form-select" disabled><option value="">Select a subject first</option></select></div>
          <div class="col-md-6"><label class="form-label fw-semibold" for="mergeSlot">Time slot</label><select id="mergeSlot" class="form-select"><option value="">Select time slot</option></select></div>
          <div class="col-md-6"><label class="form-label fw-semibold" for="mergeClassroom">Shared classroom</label><select id="mergeClassroom" class="form-select"><option value="">Select classroom</option></select></div>
        </div>
        <div class="alert alert-info mt-3 mb-0 small">All selected courses will receive the same subject, teacher, time and classroom. Choose an empty slot in every selected course. Existing entries will not be overwritten.</div>
        <div id="mergeLecturesError" class="alert alert-danger mt-3 mb-0 d-none" role="alert"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
        <button type="button" class="btn btn-primary" id="confirmMergeLecturesButton"><i class="bi bi-link-45deg me-1"></i>Create Shared Lecture</button>
      </div>
    </div>
  </div>
</div>

<!-- =========================================================
     RIGHT CLICK MENU
     ========================================================= -->

<div
    class="context-menu"
    id="slotContextMenu"
>

    <button
        type="button"
        id="contextAddSubject"
    >

        <i class="bi bi-plus-circle me-2"></i>

        Add Subject

    </button>


    <button
        type="button"
        class="danger"
        id="contextClearSlot"
    >

        <i class="bi bi-trash me-2"></i>

        Clear This Slot

    </button>

</div>



<!-- =========================================================
     ADD SUBJECT MODAL
     ========================================================= -->

<div
    class="modal fade"
    id="addSubjectModal"
    tabindex="-1"
>

    <div
        class="modal-dialog modal-dialog-centered"
    >

        <div
            class="modal-content"
        >

            <div
                class="modal-header"
            >

                <h5
                    class="modal-title"
                >

                    <i class="bi bi-plus-circle me-2"></i>

                    Add Lecture

                </h5>


                <button
                    type="button"
                    class="btn-close"
                    data-bs-dismiss="modal"
                ></button>

            </div>



            <div
                class="modal-body"
            >

                <div
                    class="selected-slot-info"
                    id="modalSlotInfo"
                ></div>



                <!-- Subject -->

                <div
                    class="mb-3"
                >

                    <label
                        class="form-label fw-bold"
                    >

                        Select Subject

                    </label>


                    <select
                        class="form-select"
                        id="modalSubject"
                    >

                        <option value="">
                            Select Subject
                        </option>

                    </select>

                </div>



                <!-- Faculty -->
                <div class="mb-3">
                    <label class="form-label fw-bold" for="modalFaculty">Assigned Teacher</label>
                    <select class="form-select" id="modalFaculty" required>
                        <option value="">Select subject first</option>
                    </select>
                    <small class="text-muted">Only faculty mapped to the selected subject are listed.</small>
                </div>

                <!-- Resource -->

                <div
                    class="mb-3"
                >

                    <label
                        class="form-label fw-bold"
                    >

                        Resource Type

                    </label>


                    <div
                        class="d-flex gap-4"
                    >

                        <label>

                            <input
                                type="radio"
                                name="resourceType"
                                value="classroom"
                                checked
                            >

                            Classroom

                        </label>


                        <label>

                            <input
                                type="radio"
                                name="resourceType"
                                value="laboratory"
                            >

                            Laboratory

                        </label>

                    </div>

                </div>



                <!-- Classroom -->

                <div
                    class="resource-select active"
                    id="classroomSelectBox"
                >

                    <label
                        class="form-label"
                    >

                        Select Classroom

                    </label>


                    <select
                        class="form-select"
                        id="modalClassroom"
                    >

                        <option value="">
                            Select Classroom
                        </option>


                        <?php foreach (
                            $classrooms
                            as
                            $classroom
                        ): ?>

                            <option
                                value="<?php
                                    echo $classroom['id'];
                                ?>"
                            >

                                <?php
                                echo esc(
                                    $classroom['label']
                                );
                                ?>

                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>



                <!-- Laboratory -->

                <div
                    class="resource-select"
                    id="laboratorySelectBox"
                >

                    <label
                        class="form-label"
                    >

                        Select Laboratory

                    </label>


                    <select
                        class="form-select"
                        id="modalLaboratory"
                    >

                        <option value="">
                            Select Laboratory
                        </option>


                        <?php foreach (
                            $laboratories
                            as
                            $laboratory
                        ): ?>

                            <option
                                value="<?php
                                    echo $laboratory['id'];
                                ?>"
                            >

                                <?php
                                echo esc(
                                    $laboratory['label']
                                );
                                ?>

                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>


            </div>



            <div
                class="modal-footer"
            >

                <button
                    type="button"
                    class="btn btn-secondary"
                    data-bs-dismiss="modal"
                >

                    Cancel

                </button>


                <button
                    type="button"
                    class="btn btn-primary"
                    id="confirmAddSubject"
                >

                    <i class="bi bi-plus-lg me-1"></i>

                    Add to Timetable

                </button>

            </div>

        </div>

    </div>

</div>



<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script src="https://cdnjs.cloudflare.com/ajax/libs/html2canvas/1.4.1/html2canvas.min.js"></script>
<script>

/* ============================================================
   DATA FROM PHP
   ============================================================ */

const divisionData =
<?php
echo json_encode(
    $selectedDivisions,
    JSON_HEX_TAG
    | JSON_HEX_APOS
    | JSON_HEX_AMP
    | JSON_HEX_QUOT
);
?>;
window.manualDivisionData = divisionData;

<?php
/* Per-course activation status: a missing row defaults to Active. */
if (!tableExists($conn, 'subject_division_status')) {
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS subject_division_status (
        subject_id INT NOT NULL, division_id INT NOT NULL, is_active TINYINT(1) NOT NULL DEFAULT 1,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (subject_id, division_id), INDEX idx_sds_division (division_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
$activeStatusByKey = [];
$statusResult = mysqli_query($conn, "SELECT subject_id, division_id, is_active FROM subject_division_status");
if ($statusResult) {
    while ($statusRow = mysqli_fetch_assoc($statusResult)) {
        $statusDivisionId = (int)$statusRow['division_id'];
        $statusDivisionId = $divisionAliasMap[$statusDivisionId] ?? $statusDivisionId;
        $activeStatusByKey[$statusDivisionId . ':' . (int)$statusRow['subject_id']] = (int)$statusRow['is_active'];
    }
}

/* Enrich the mapped subjects with division-specific requirements and faculty mappings. */
if (tableExists($conn, 'subject_division_settings')) {
    $settingsResult = mysqli_query($conn, "SELECT subject_id, division_id, theory_mode, theory_lectures_per_week, practical_mode, practical_hours, practical_lab_mode, fixed_lab_id FROM subject_division_settings");
    $settingsByKey = [];
    if ($settingsResult) {
        while ($setting = mysqli_fetch_assoc($settingsResult)) {
            $settingDivisionId = (int)$setting['division_id'];
            $settingDivisionId = $divisionAliasMap[$settingDivisionId] ?? $settingDivisionId;
            $settingsByKey[$settingDivisionId . ':' . (int)$setting['subject_id']] = $setting;
        }
    }
} else { $settingsByKey = []; }
$facultyByKey = [];
if (tableExists($conn, 'faculty_subjects') && tableExists($conn, 'faculty')) {
    $facultyResult = mysqli_query($conn, "SELECT fs.subject_id, fs.division_id, f.faculty_id, f.name AS faculty_name FROM faculty_subjects fs INNER JOIN faculty f ON f.faculty_id = fs.faculty_id WHERE f.status = 'Active' ORDER BY f.name");
    if ($facultyResult) {
        while ($facultyRow = mysqli_fetch_assoc($facultyResult)) {
            $facultyDivisionId = (int)$facultyRow['division_id'];
            $facultyDivisionId = $divisionAliasMap[$facultyDivisionId] ?? $facultyDivisionId;
            $facultyByKey[$facultyDivisionId . ':' . (int)$facultyRow['subject_id']][] = [
                'faculty_id' => (int)$facultyRow['faculty_id'],
                'faculty_name' => $facultyRow['faculty_name']
            ];
        }
    }
}
$facultyNameById = [];
if (tableExists($conn, 'faculty')) {
    $facultyResult = mysqli_query($conn, "SELECT faculty_id, name FROM faculty WHERE status = 'Active'");
    if ($facultyResult) while ($facultyRow = mysqli_fetch_assoc($facultyResult)) $facultyNameById[(int)$facultyRow['faculty_id']] = $facultyRow['name'];
}
foreach ($subjectMap as $mappedDivisionId => &$mappedSubjects) {
    foreach ($mappedSubjects as &$mappedSubject) {
        $sid = (int)$mappedSubject['subject_id'];
        $key = (int)$mappedDivisionId . ':' . $sid;
        $settings = $settingsByKey[$key] ?? [];
        $mappedSubject['is_active'] = $activeStatusByKey[$key] ?? 1;
        $mappedSubject['lectures_per_week'] = (int)($mappedSubject['lectures_per_week'] ?? 0);
        $mappedSubject['practical_hours'] = (int)($mappedSubject['practical_hours'] ?? 0);
        $mappedSubject['theory_mode'] = $settings['theory_mode'] ?? 'automatic';
        $mappedSubject['theory_lectures_per_week'] = isset($settings['theory_lectures_per_week']) ? (int)$settings['theory_lectures_per_week'] : null;
        $mappedSubject['practical_mode'] = $settings['practical_mode'] ?? 'none';
        $mappedSubject['configured_practical_hours'] = isset($settings['practical_hours']) && $settings['practical_hours'] !== null ? (int)$settings['practical_hours'] : (int)($mappedSubject['practical_hours'] ?? 0);
        $mappedSubject['practical_lab_mode'] = $settings['practical_lab_mode'] ?? 'automatic';
        $mappedSubject['fixed_lab_id'] = isset($settings['fixed_lab_id']) ? (int)$settings['fixed_lab_id'] : 0;
        /*
         * STRICT COURSE/DIVISION FACULTY MAPPING:
         * Never fall back to subjects.faculty_id here. That column may refer
         * to a teacher assigned to another course/division and caused wrong
         * teachers to appear in generated timetables.
         */
        $mappedSubject['faculty_options'] = $facultyByKey[$key] ?? [];
        if (!empty($mappedSubject['faculty_options'])) {
            $mappedSubject['faculty_id'] = (int)$mappedSubject['faculty_options'][0]['faculty_id'];
            $mappedSubject['faculty_name'] = $mappedSubject['faculty_options'][0]['faculty_name'];
        } else {
            $mappedSubject['faculty_id'] = 0;
            $mappedSubject['faculty_name'] = '';
        }
    }
    unset($mappedSubject);
}
unset($mappedSubjects);
?>

const subjectMap =
<?php
echo json_encode(
    $subjectMap,
    JSON_HEX_TAG
    | JSON_HEX_APOS
    | JSON_HEX_AMP
    | JSON_HEX_QUOT
);
?>;


const semesterData =
<?php
echo json_encode(
    $semesterOptions,
    JSON_HEX_TAG
    | JSON_HEX_APOS
    | JSON_HEX_AMP
    | JSON_HEX_QUOT
);
?>;


const classroomData =
<?php
echo json_encode(
    $classrooms,
    JSON_HEX_TAG
    | JSON_HEX_APOS
    | JSON_HEX_AMP
    | JSON_HEX_QUOT
);
?>;


const laboratoryData =
<?php
echo json_encode(
    $laboratories,
    JSON_HEX_TAG
    | JSON_HEX_APOS
    | JSON_HEX_AMP
    | JSON_HEX_QUOT
);
?>;


/* ============================================================
   GLOBAL STATE
   ============================================================ */

let selectedSlot = null;

let draggedSubject = null;

/* Existing timetable lecture being moved like an Excel cell. */
let draggedEntryKey = null;

/* Pointer-based drag state. This makes dragging work reliably like Excel. */
let pointerDrag = null;
let pointerDragSlot = null;

let timetableEntries = {};

/* Selected semester filter for each division column. */
let selectedSemesterMap = {};

/* Optional default classroom for each division. */
let defaultRoomMap = {};


const contextMenu =
document.getElementById(
    'slotContextMenu'
);

const addSubjectModalElement =
document.getElementById(
    'addSubjectModal'
);

const addSubjectModal =
new bootstrap.Modal(
    addSubjectModalElement
);


/* ============================================================
   DEFAULT ROOM PER DIVISION
   ============================================================ */

function refreshDefaultRoomMap()
{
    defaultRoomMap = {};

    document
        .querySelectorAll('.division-room-select')
        .forEach(
            select =>
            {
                defaultRoomMap[
                    select.dataset.divisionId
                ] = select.value || '';
            }
        );
}

document
    .querySelectorAll('.division-room-select')
    .forEach(
        select =>
        {
            select.addEventListener(
                'change',
                function(event)
                {
                    event.stopPropagation();

                    const divisionId = String(this.dataset.divisionId);
                    defaultRoomMap[divisionId] = this.value || '';
                    const selectedOption = this.options[this.selectedIndex];
                    const roomLabel = selectedOption && this.value ? selectedOption.textContent.trim() : 'No classroom selected';
                    Object.entries(timetableEntries).forEach(([entryKey, entry]) => {
                        if (String(entry.division_id) !== divisionId) return;
                        if (entry.resource_type === 'laboratory') return;
                        entry.resource_id = this.value || '';
                        entry.resource_name = roomLabel;
                        const slot = document.querySelector('.timetable-slot[data-slot-key="' + CSS.escape(entryKey) + '"]');
                        if (slot) renderTimetableSlot(slot, entry);
                    });

                    if (
                        selectedSlot
                        &&
                        String(selectedSlot.dataset.divisionId)
                        ===
                        String(this.dataset.divisionId)
                    ) {
                        loadSubjectsForDivision(
                            this.dataset.divisionId
                        );
                    }
                }
            );

            select.addEventListener(
                'click',
                function(event)
                {
                    event.stopPropagation();
                }
            );
        }
    );

refreshDefaultRoomMap();


/* ============================================================
   SEMESTER FILTER PER DIVISION
   ============================================================ */

function refreshSemesterFilterMap()
{
    selectedSemesterMap = {};

    divisionData.forEach(function(division)
    {
        const select =
            document.getElementById(
                'semesterFilter_' + division.id
            );

        /* A semester must be explicitly selected for every course column. */
        selectedSemesterMap[
            String(division.id)
        ] = select
            ? String(select.value || '0')
            : '0';
    });
}

document
    .querySelectorAll('.division-semester-select')
    .forEach(function(select)
    {
        select.addEventListener('change', function(event)
        {
            event.stopPropagation();

            selectedSemesterMap[
                String(this.dataset.divisionId)
            ] = String(this.value || '0');

            /* Always refresh the left subject panel for this column. */
            selectedSlot = null;
            loadSubjectsForDivision(
                this.dataset.divisionId
            );
        });

        select.addEventListener('click', function(event)
        {
            event.stopPropagation();
        });
    });

refreshSemesterFilterMap();


/* ============================================================
   TIME FUNCTIONS
   ============================================================ */

function timeToMinutes(time)
{
    const parts =
        time.split(':');

    return (
        parseInt(parts[0]) * 60
        +
        parseInt(parts[1])
    );
}


function minutesToTime(minutes)
{
    const hours =
        Math.floor(
            minutes / 60
        )
        .toString()
        .padStart(
            2,
            '0'
        );

    const mins =
        (
            minutes % 60
        )
        .toString()
        .padStart(
            2,
            '0'
        );

    return hours + ':' + mins;
}


function formatTime(time)
{
    let [
        hour,
        minute
    ] =
    time.split(':');

    hour =
        parseInt(hour);

    const suffix =
        hour >= 12
        ?
        'PM'
        :
        'AM';

    let displayHour =
        hour % 12;

    if (displayHour === 0) {
        displayHour = 12;
    }

    return displayHour.toString().padStart(2, '0') + ':' + minute + ' ' + suffix;
}


/* ============================================================
   GENERATE GRID
   ============================================================ */

function generateTimetableGrid()
{
    const start =
        document.getElementById(
            'collegeStart'
        ).value;

    const end =
        document.getElementById(
            'collegeEnd'
        ).value;

    const duration =
        parseInt(
            document.getElementById(
                'lectureDuration'
            ).value
        );

    const breakAfter =
        parseInt(
            document.getElementById(
                'breakAfter'
            ).value
        );


    if (
        !start
        ||
        !end
        ||
        start >= end
    ) {

        alert(
            'Please select valid college timings.'
        );

        return;
    }


    const body =
        document.getElementById(
            'timetableBody'
        );

    body.innerHTML = '';


    let current =
        timeToMinutes(start);

    const endMinutes =
        timeToMinutes(end);

    let lectureCount = 0;


    while (
        current + duration
        <=
        endMinutes
    ) {

        lectureCount++;


        const next =
            current + duration;


        const row =
            document.createElement(
                'tr'
            );


        const timeCell =
            document.createElement(
                'td'
            );


        timeCell.textContent =
            formatTime(
                minutesToTime(current)
            )
            +
            ' - '
            +
            formatTime(
                minutesToTime(next)
            );


        row.appendChild(
            timeCell
        );


        divisionData.forEach(
            division =>
            {

                const cell =
                    document.createElement(
                        'td'
                    );


                cell.className =
                    'timetable-slot';


                cell.dataset.divisionId =
                    division.id;


                cell.dataset.divisionName =
                    division.name;


                cell.dataset.startTime =
                    minutesToTime(current);


                cell.dataset.endTime =
                    minutesToTime(next);


                cell.dataset.slotKey =
                    division.id
                    +
                    '_'
                    +
                    minutesToTime(current);

                cell.dataset.lectureSlot = String(lectureCount);


                cell.innerHTML =
                    `
                    <div class="slot-placeholder">
                        Drop Subject Here
                    </div>
                    `;


                addSlotEvents(
                    cell
                );


                row.appendChild(
                    cell
                );

            }
        );


        body.appendChild(
            row
        );


        current = next;


        /*
        | Break after selected number
        | Default break = 30 minutes
        */

        if (
            breakAfter > 0
            &&
            lectureCount === breakAfter
            &&
            current < endMinutes
        ) {

            const breakEnd =
                Math.min(
                    current + 30,
                    endMinutes
                );


            const breakRow =
                document.createElement(
                    'tr'
                );


            breakRow.className =
                'break-row';


            const breakTimeCell =
                document.createElement(
                    'td'
                );


            breakTimeCell.textContent =
                formatTime(
                    minutesToTime(current)
                )
                +
                ' - '
                +
                formatTime(
                    minutesToTime(
                        breakEnd
                    )
                );


            breakRow.appendChild(
                breakTimeCell
            );


            divisionData.forEach(
                () =>
                {

                    const cell =
                        document.createElement(
                            'td'
                        );


                    cell.textContent =
                        'BREAK';


                    breakRow.appendChild(
                        cell
                    );

                }
            );


            body.appendChild(
                breakRow
            );


            current =
                breakEnd;

        }

    }

}


/* ============================================================
   SLOT EVENTS
   ============================================================ */

function addSlotEvents(slot)
{
    slot.addEventListener('click', function(event)
    {
        if (event.target.closest('.entry-remove')) return;
        selectedSlot = slot;
        loadSubjectsForDivision(slot.dataset.divisionId);
    });

    slot.addEventListener('contextmenu', function(event)
    {
        event.preventDefault();
        event.stopPropagation();
        selectedSlot = slot;
        loadSubjectsForDivision(slot.dataset.divisionId);

        const existingEntry = timetableEntries[slot.dataset.slotKey] || null;
        const button = document.getElementById('contextAddSubject');

        if (existingEntry) {
            button.textContent = 'Edit Lecture';
        } else {
            button.textContent = 'Add Subject';
        }

        contextMenu.style.display = 'block';

        const menuWidth = 190;
        const menuHeight = 90;
        let left = event.clientX;
        let top = event.clientY;

        if (left + menuWidth > window.innerWidth) left = window.innerWidth - menuWidth - 10;
        if (top + menuHeight > window.innerHeight) top = window.innerHeight - menuHeight - 10;

        contextMenu.style.left = Math.max(5, left) + 'px';
        contextMenu.style.top = Math.max(5, top) + 'px';
    });

    slot.addEventListener('dragover', function(event)
    {
        event.preventDefault();
        slot.classList.add('drag-over');
    });

    slot.addEventListener('dragleave', function()
    {
        slot.classList.remove('drag-over');
    });

    /*
     * Drag/drop behavior:
     * 1. Existing lecture -> move it like an Excel cell.
     * 2. Subject from left panel -> immediately add as Lecture/Theory.
     */
    slot.addEventListener('drop', function(event)
    {
        event.preventDefault();
        event.stopPropagation();
        slot.classList.remove('drag-over');
        selectedSlot = slot;

        const targetKey = slot.dataset.slotKey;

        /* --------------------------------------------------------
           MOVE EXISTING LECTURE
           -------------------------------------------------------- */
        if (draggedEntryKey) {

            const sourceKey = draggedEntryKey;

            if (sourceKey === targetKey) {
                draggedEntryKey = null;
                return;
            }

            if (timetableEntries[targetKey]) {
                alert(
                    'This slot already contains a lecture. ' +
                    'Move it to an empty slot or edit it with right-click.'
                );

                draggedEntryKey = null;
                return;
            }

            const movedEntry =
                timetableEntries[sourceKey];

            if (!movedEntry) {
                draggedEntryKey = null;
                return;
            }

            const moveConflict = findDraftConflict(slot, movedEntry, sourceKey);
            if (moveConflict) { alert(moveConflict); draggedEntryKey = null; return; }

            /*
             * Remove the source entry first.
             */
            delete timetableEntries[sourceKey];

            /*
             * Update all slot-specific information.
             */
            movedEntry.division_id =
                slot.dataset.divisionId;

            movedEntry.division_name =
                slot.dataset.divisionName;

            movedEntry.start_time =
                slot.dataset.startTime;

            movedEntry.end_time =
                slot.dataset.endTime;
            movedEntry.lecture_slot = parseInt(slot.dataset.lectureSlot || '0', 10);

            timetableEntries[targetKey] =
                movedEntry;

            renderTimetableSlot(
                slot,
                movedEntry
            );

            const sourceSlot =
                document.querySelector(
                    '.timetable-slot[data-slot-key="' +
                    CSS.escape(sourceKey) +
                    '"]'
                );

            if (sourceSlot) {
                sourceSlot.innerHTML =
                    '<div class="slot-placeholder">' +
                    'Drop Subject Here' +
                    '</div>';
            }

            draggedEntryKey = null;
            return;
        }

        /* --------------------------------------------------------
           DROP SUBJECT FROM LEFT PANEL
           -------------------------------------------------------- */
        if (!draggedSubject) return;

        if (timetableEntries[targetKey]) {
            alert(
                'This slot already contains a lecture. ' +
                'Right-click it to edit the classroom or laboratory.'
            );

            draggedSubject = null;
            return;
        }

        // Add directly on drop using the mapped teacher and default room.
        const subjectToAdd = draggedSubject;
        draggedSubject = null;
        quickAddSubjectToSlot(slot, subjectToAdd);
    });
}


/* ============================================================
   EXCEL-STYLE POINTER DRAG
   ============================================================
   Native HTML5 drag/drop can be unreliable in some browsers when
   the timetable is inside a scrolling panel. Use Pointer Events as
   the primary drag mechanism so subjects and existing lectures can
   be dragged exactly like spreadsheet cells.
   ============================================================ */

function clearPointerDragHighlight()
{
    if (pointerDragSlot) {
        pointerDragSlot.classList.remove('drag-over');
    }

    document.querySelectorAll('.timetable-slot.drag-over')
        .forEach(function(slot)
        {
            slot.classList.remove('drag-over');
        });

    pointerDragSlot = null;
}

function getSlotAtPointer(clientX, clientY)
{
    const element = document.elementFromPoint(clientX, clientY);

    if (!element) return null;

    return element.closest('.timetable-slot');
}

function finishPointerDrag(clientX, clientY)
{
    if (!pointerDrag) return;

    const drag = pointerDrag;
    const targetSlot = getSlotAtPointer(clientX, clientY);

    clearPointerDragHighlight();

    pointerDrag = null;
    draggedSubject = null;
    draggedEntryKey = null;

    if (!targetSlot) return;

    selectedSlot = targetSlot;

    const targetKey = targetSlot.dataset.slotKey;

    /* ------------------------------------------------------------
       MOVE EXISTING LECTURE
       ------------------------------------------------------------ */
    if (drag.type === 'entry') {
        const sourceKey = drag.sourceKey;

        if (!timetableEntries[sourceKey]) return;

        if (sourceKey === targetKey) return;

        if (timetableEntries[targetKey]) {
            alert(
                'This slot already contains a lecture. Move it to an empty slot or right-click it to edit.'
            );
            return;
        }

        const movedEntry = timetableEntries[sourceKey];
        const moveConflict = findDraftConflict(targetSlot, movedEntry, sourceKey);
        if (moveConflict) { alert(moveConflict); return; }

        delete timetableEntries[sourceKey];

        movedEntry.division_id = targetSlot.dataset.divisionId;
        movedEntry.division_name = targetSlot.dataset.divisionName;
        movedEntry.start_time = targetSlot.dataset.startTime;
        movedEntry.end_time = targetSlot.dataset.endTime;
        movedEntry.lecture_slot = parseInt(targetSlot.dataset.lectureSlot || '0', 10);

        timetableEntries[targetKey] = movedEntry;

        renderTimetableSlot(targetSlot, movedEntry);

        const sourceSlot = document.querySelector(
            '.timetable-slot[data-slot-key="' + CSS.escape(sourceKey) + '"]'
        );

        if (sourceSlot) {
            sourceSlot.innerHTML =
                '<div class="slot-placeholder">Drop Subject Here</div>';
        }

        return;
    }

    /* ------------------------------------------------------------
       ADD SUBJECT FROM LEFT PANEL
       ------------------------------------------------------------ */
    if (drag.type === 'subject') {
        if (timetableEntries[targetKey]) {
            alert(
                'This slot already contains a lecture. Right-click it to edit the classroom or laboratory.'
            );
            return;
        }

        // Drag-and-drop adds directly; use right-click > Edit Lecture to change details.
        quickAddSubjectToSlot(targetSlot, {subject_id: drag.subject_id, subject_name: drag.subject_name});
    }
}

document.addEventListener('pointermove', function(event)
{
    if (!pointerDrag) return;

    const targetSlot = getSlotAtPointer(event.clientX, event.clientY);

    if (targetSlot !== pointerDragSlot) {
        clearPointerDragHighlight();

        if (targetSlot) {
            targetSlot.classList.add('drag-over');
            pointerDragSlot = targetSlot;
        }
    }

    event.preventDefault();
}, { passive: false });

document.addEventListener('pointerup', function(event)
{
    if (!pointerDrag) return;

    finishPointerDrag(event.clientX, event.clientY);
});

document.addEventListener('pointercancel', function()
{
    clearPointerDragHighlight();
    pointerDrag = null;
    draggedSubject = null;
    draggedEntryKey = null;
});

function enableSubjectPointerDrag(item, subject)
{
    item.addEventListener('pointerdown', function(event)
    {
        if (event.button !== 0) return;

        pointerDrag = {
            type: 'subject',
            subject_id: subject.subject_id,
            subject_name: subject.subject_name
        };

        draggedSubject = {
            subject_id: subject.subject_id,
            subject_name: subject.subject_name
        };

        draggedEntryKey = null;

        item.classList.add('pointer-dragging');
        document.body.classList.add('manual-dragging');

        event.preventDefault();
    });

    item.addEventListener('pointerup', function()
    {
        item.classList.remove('pointer-dragging');
        document.body.classList.remove('manual-dragging');
    });
}

function enableEntryPointerDrag(slot, entryElement)
{
    entryElement.addEventListener('pointerdown', function(event)
    {
        if (event.button !== 0) return;

        /* A shared lecture is one session across multiple columns; do not move one card independently. */
        const sourceEntry = timetableEntries[slot.dataset.slotKey];
        if (sourceEntry && sourceEntry.merge_group) {
            if (!event.target.closest('.entry-remove')) alert('This is a shared lecture. Remove the shared session and recreate it at the new time rather than moving only one course.');
            return;
        }

        /* Do not start a drag from the remove button. */
        if (event.target.closest('.entry-remove')) return;

        pointerDrag = {
            type: 'entry',
            sourceKey: slot.dataset.slotKey
        };

        draggedEntryKey = slot.dataset.slotKey;
        draggedSubject = null;

        entryElement.classList.add('entry-dragging');
        document.body.classList.add('manual-dragging');

        event.preventDefault();
    });

    entryElement.addEventListener('pointerup', function()
    {
        entryElement.classList.remove('entry-dragging');
        document.body.classList.remove('manual-dragging');
    });
}


/* ============================================================
   HIDE CONTEXT MENU
   ============================================================ */

document.addEventListener('click', function()
{
    contextMenu.style.display = 'none';
});


/* ============================================================
   LOAD SUBJECTS FOR DIVISION
   ============================================================ */

function loadSubjectsForDivision(divisionId)
{
    window.manualSubjectsDivisionId = String(divisionId);
    const subjectList = document.getElementById('subjectList');
    const info = document.getElementById('selectedColumnInfo');
    const division = divisionData.find(function(item) {
        return String(item.id) === String(divisionId);
    });

    if (!division) {
        subjectList.innerHTML = '<div class="subject-empty">Division not found.</div>';
        return;
    }

    const defaultRoomId = defaultRoomMap[divisionId] || '';
    let defaultRoomName = '';
    if (defaultRoomId) {
        const defaultRoom = classroomData.find(function(item) {
            return String(item.id) === String(defaultRoomId);
        });
        if (defaultRoom) defaultRoomName = defaultRoom.label;
    }

    const allSubjects =
        subjectMap[divisionId] || [];

    const selectedSemester =
        String(
            selectedSemesterMap[
                String(divisionId)
            ] || '0'
        );

    let subjects = selectedSemester === '0'
        ? []
        : allSubjects.filter(function(subject) {
            return String(subject.semester_id || '0') === selectedSemester;
        });
    // Never fall back to another semester: that can display subjects from the wrong course semester.

    subjectList.innerHTML = '';

    const semesterLabel =
        selectedSemester === '0'
            ? 'All Semesters'
            : getSemesterLabel(selectedSemester);

    info.innerHTML =
        '<strong>' +
        escapeHtml(division.name) +
        '</strong><br>' +
        '<span class="badge bg-primary-subtle text-primary-emphasis">' +
        escapeHtml(semesterLabel) +
        '</span><br>' +
        (defaultRoomName
            ? 'Default Room: <strong>' +
                escapeHtml(defaultRoomName) +
                '</strong><br>'
            : 'No default room selected.<br>') +
        'Drag a subject to an empty cell to add it. ' +
        'Drag a lecture to move it, or right-click a lecture to edit.';

    if (subjects.length === 0) {
        subjectList.innerHTML =
            '<div class="subject-empty">' +
            'No subjects found for ' +
            escapeHtml(division.name) +
            ' in ' +
            escapeHtml(semesterLabel) +
            '.' +
            '</div>';
        return;
    }

    subjects.forEach(function(subject)
    {
        const item = document.createElement('div');
        item.className = 'subject-item';
        item.draggable = true;
        item.dataset.subjectId = subject.subject_id;
        item.dataset.subjectName = subject.subject_name;
        item.textContent = subject.subject_name;

        item.addEventListener('dragstart', function(event)
        {
            draggedSubject = {
                subject_id: subject.subject_id,
                subject_name: subject.subject_name
            };
            event.dataTransfer.effectAllowed = 'copy';
            event.dataTransfer.setData('text/plain', String(subject.subject_id));
        });

        item.addEventListener('dragend', function()
        {
            draggedSubject = null;
            document.querySelectorAll('.timetable-slot.drag-over').forEach(function(slot) {
                slot.classList.remove('drag-over');
            });
        });

        enableSubjectPointerDrag(item, subject);

        /* Optional double-click manual assignment. */
        item.addEventListener('dblclick', function()
        {
            if (!selectedSlot) {
                alert('Please select a timetable slot first.');
                return;
            }
            const existing = timetableEntries[selectedSlot.dataset.slotKey];
            openSubjectModal(existing || {
                subject_id: subject.subject_id,
                subject_name: subject.subject_name
            });
        });

        subjectList.appendChild(item);
    });
}


/* ============================================================
   REFRESH SUBJECTS WITHOUT RELOADING THE TIMETABLE PAGE
   ============================================================ */
const refreshSubjectsButton = document.getElementById('refreshSubjectsButton');
if (refreshSubjectsButton) {
    refreshSubjectsButton.addEventListener('click', async function() {
        const button = this;
        const originalHtml = button.innerHTML;
        const divisionId = window.manualSubjectsDivisionId || (selectedSlot ? String(selectedSlot.dataset.divisionId) : '');
        if (!divisionId) {
            alert('Select a timetable cell first, then refresh the subject list.');
            return;
        }

        button.disabled = true;
        button.innerHTML = '<span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>Refreshing';
        try {
            const response = await fetch(window.location.href, { cache: 'no-store', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            if (!response.ok) throw new Error('Could not load the latest subjects.');
            const html = await response.text();
            const match = html.match(/const\s+subjectMap\s*=\s*(\{[\s\S]*?\});\s*const\s+semesterData/);
            if (!match) throw new Error('Could not read the refreshed subject list.');
            const latestSubjectMap = JSON.parse(match[1]);

            Object.keys(subjectMap).forEach(key => delete subjectMap[key]);
            Object.keys(latestSubjectMap).forEach(key => { subjectMap[key] = latestSubjectMap[key]; });

            loadSubjectsForDivision(divisionId);
            button.innerHTML = '<i class="bi bi-check2 me-1"></i>Updated';
            setTimeout(() => { button.innerHTML = originalHtml; }, 1200);
        } catch (error) {
            alert('Subject refresh failed: ' + error.message);
            button.innerHTML = originalHtml;
        } finally {
            button.disabled = false;
        }
    });
}


/* ============================================================
   SUBJECT / SEMESTER HELPERS
   ============================================================ */

function getSemesterLabel(semesterId)
{
    const select =
        document.getElementById(
            'semesterFilter_' + semesterId
        );

    /*
     * The selector is per division, so use the PHP semester data
     * exported below when the exact option label is required.
     */
    const semester =
        semesterData.find(function(item)
        {
            return String(item.id)
                ===
                String(semesterId);
        });

    return semester
        ? semester.label
        : 'Semester ' + semesterId;
}

function getSubjectsForDivision(divisionId)
{
    const division =
        divisionData.find(function(item)
        {
            return String(item.id)
                ===
                String(divisionId);
        });

    if (!division) {
        return [];
    }

    const selectedSemester =
        String(
            selectedSemesterMap[
                String(divisionId)
            ] || '0'
        );

    const subjects =
        subjectMap[divisionId] || [];

    if (selectedSemester === '0') {
        return subjects;
    }

    // Strict semester match. Do not silently return all subjects when mappings are missing.
    return subjects.filter(function(subject) {
        return String(subject.semester_id || '0') === selectedSemester;
    });
}


/* ============================================================
   FACULTY OPTIONS FROM THE DATABASE ENDPOINT
   ============================================================ */
async function loadFacultyForSubject(subjectId, selectedFacultyId = '', divisionId = '') {
    const select = document.getElementById('modalFaculty');
    // Use the active timetable column when a caller does not supply a division.
    if (!divisionId && selectedSlot && selectedSlot.dataset) {
        divisionId = selectedSlot.dataset.divisionId || '';
    }
    select.innerHTML = '<option value="">Loading faculty...</option>';
    select.disabled = true;
    if (!subjectId) {
        select.innerHTML = '<option value="">Select subject first</option>';
        select.disabled = false;
        return;
    }
    try {
        const response = await fetch('admin/timetable/save_timetable_edit.php', {
            method: 'POST', headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({action: 'faculty', subject_id: Number(subjectId), division_id: Number(divisionId || 0)})
        });
        const result = await response.json();
        select.innerHTML = '<option value="">Select Teacher</option>';
        if (!result.success) {
            select.innerHTML = '<option value="">No mapped faculty</option>';
            alert(result.message || 'Could not load faculty for this subject.');
            return;
        }
        (result.faculty || []).forEach(function(faculty) {
            const option = document.createElement('option');
            option.value = faculty.id; option.textContent = faculty.label;
            select.appendChild(option);
        });
        if (selectedFacultyId) select.value = String(selectedFacultyId);
    } catch (error) {
        select.innerHTML = '<option value="">Faculty could not be loaded</option>';
        alert('Could not load faculty. Check that save_timetable_edit.php is reachable.');
    } finally { select.disabled = false; }
}

document.getElementById('modalSubject').addEventListener('change', function() {
    loadFacultyForSubject(this.value, '', selectedSlot && selectedSlot.dataset ? selectedSlot.dataset.divisionId : '');
});

/* ============================================================
   QUICK ADD ON DRAG/DROP
   Uses mapped faculty and the division's default classroom. If a
   teacher cannot be resolved, opens Edit once so the user can choose.
   ============================================================ */
async function quickAddSubjectToSlot(slot, subject) {
    if (!slot || !subject) return;
    const key = slot.dataset.slotKey;
    if (timetableEntries[key]) {
        alert('This slot already contains a lecture. Right-click it and choose Edit Lecture.');
        return;
    }
    const divisionId = slot.dataset.divisionId;
    const divisionSubjects = getSubjectsForDivision(divisionId);
    const fullSubject = divisionSubjects.find(x => String(x.subject_id) === String(subject.subject_id)) || subject;
    let facultyId = fullSubject.faculty_id || '';
    let facultyName = '';

    try {
        const response = await fetch('admin/timetable/save_timetable_edit.php', {
            method: 'POST', headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({action: 'faculty', subject_id: Number(subject.subject_id), division_id: Number(divisionId)})
        });
        const result = await response.json();
        if (result.success && Array.isArray(result.faculty) && result.faculty.length) {
            let selectedFaculty = result.faculty.find(f => String(f.id) === String(facultyId));
            if (!selectedFaculty) selectedFaculty = result.faculty[0];
            facultyId = selectedFaculty.id;
            facultyName = selectedFaculty.label;
        }
    } catch (e) {
        // If lookup fails, the editor below provides a manual recovery path.
    }

    if (!facultyId || !facultyName) {
        selectedSlot = slot;
        openSubjectModal(fullSubject);
        return;
    }

    let resourceId = defaultRoomMap[divisionId] || '';
    let resource = classroomData.find(r => String(r.id) === String(resourceId));
    if (!resource && classroomData.length) {
        resource = classroomData[0];
        resourceId = resource.id;
    }
    if (!resourceId || !resource) {
        selectedSlot = slot;
        openSubjectModal(fullSubject);
        return;
    }

    const data = {
        subject_id: subject.subject_id,
        subject_name: fullSubject.subject_name || subject.subject_name,
        faculty_id: facultyId,
        faculty_name: facultyName,
        resource_type: 'classroom',
        resource_id: resourceId,
        resource_name: resource.label
    };
    const conflict = findDraftConflict(slot, data);
    if (conflict) {
        alert(conflict);
        return;
    }
    placeSubjectInSlot(slot, data);
}

/* ============================================================
   OPEN MODAL
   ============================================================ */

function openSubjectModal(subject = null)
{
    if (!selectedSlot) {
        alert('Please select a timetable slot.');
        return;
    }

    const divisionId = selectedSlot.dataset.divisionId;
    const division = divisionData.find(function(item) {
        return String(item.id) === String(divisionId);
    });
    if (!division) return;

    const existingEntry = timetableEntries[selectedSlot.dataset.slotKey] || null;
    const editing = !!existingEntry;
    const modalTitle = document.querySelector('#addSubjectModal .modal-title');
    const confirmButton = document.getElementById('confirmAddSubject');

    modalTitle.textContent = editing ? 'Edit Lecture' : 'Add Lecture';

    confirmButton.textContent = editing ? 'Save Changes' : 'Add to Timetable';

    document.getElementById('modalSlotInfo').innerHTML =
        '<strong>' + escapeHtml(division.name) + '</strong><br>' +
        escapeHtml(selectedSlot.dataset.startTime) + ' - ' +
        escapeHtml(selectedSlot.dataset.endTime) +
        (editing
            ? '<br><span class="text-muted">Editing existing lecture</span>'
            : '<br><span class="text-muted">New lecture assignment</span>');

    const subjectSelect = document.getElementById('modalSubject');
    subjectSelect.innerHTML = '<option value="">Select Subject</option>';

    getSubjectsForDivision(
        divisionId
    ).forEach(function(item)
    {
        const option = document.createElement('option');
        option.value = item.subject_id;
        option.textContent = item.subject_name;
        subjectSelect.appendChild(option);
    });

    if (subject) subjectSelect.value = subject.subject_id || '';
    loadFacultyForSubject(subjectSelect.value, existingEntry ? existingEntry.faculty_id : (subject ? subject.faculty_id : ''), divisionId);

    const modalClassroom = document.getElementById('modalClassroom');
    const modalLaboratory = document.getElementById('modalLaboratory');
    modalClassroom.value = '';
    modalLaboratory.value = '';

    let resourceType = 'classroom';

    if (editing && existingEntry) {
        resourceType = existingEntry.resource_type || 'classroom';
        if (resourceType === 'laboratory') {
            modalLaboratory.value = existingEntry.resource_id || '';
        } else {
            modalClassroom.value = existingEntry.resource_id || '';
        }
    } else {
        modalClassroom.value = defaultRoomMap[divisionId] || '';
    }

    document.querySelectorAll('input[name="resourceType"]').forEach(function(radio)
    {
        radio.checked = radio.value === resourceType;
    });

    showResourceSelect(resourceType);
    addSubjectModal.show();
}


/* ============================================================
   RESOURCE TYPE
   ============================================================ */

document.querySelectorAll('input[name="resourceType"]').forEach(function(radio)
{
    radio.addEventListener('change', function() {
        showResourceSelect(this.value);
    });
});

function showResourceSelect(type)
{
    document.getElementById('classroomSelectBox').classList.remove('active');
    document.getElementById('laboratorySelectBox').classList.remove('active');

    if (type === 'classroom') {
        document.getElementById('classroomSelectBox').classList.add('active');
    } else {
        document.getElementById('laboratorySelectBox').classList.add('active');
    }
}


/* ============================================================
   CONTEXT MENU ADD / EDIT
   ============================================================ */

document.getElementById('contextAddSubject').addEventListener('click', function(event)
{
    event.stopPropagation();
    contextMenu.style.display = 'none';

    if (!selectedSlot) return;

    const existingEntry = timetableEntries[selectedSlot.dataset.slotKey] || null;
    openSubjectModal(existingEntry || null);
});


/* ============================================================
   CONTEXT MENU CLEAR
   ============================================================ */

document.getElementById('contextClearSlot').addEventListener('click', function(event)
{
    event.stopPropagation();
    contextMenu.style.display = 'none';
    if (selectedSlot) clearSlot(selectedSlot);
});


/* ============================================================
   CONFIRM ADD / EDIT SUBJECT
   ============================================================ */

document.getElementById('confirmAddSubject').addEventListener('click', function()
{
    if (!selectedSlot) return;

    const subjectSelect = document.getElementById('modalSubject');
    const subjectId = subjectSelect.value;
    const subjectName = subjectSelect.options[subjectSelect.selectedIndex]?.textContent || '';

    if (!subjectId) {
        alert('Please select a subject.');
        return;
    }

    const facultySelect = document.getElementById('modalFaculty');
    const facultyId = facultySelect.value;
    const facultyName = facultySelect.options[facultySelect.selectedIndex]?.textContent || '';
    if (!facultyId) { alert('Please select a teacher mapped to this subject.'); return; }

    const resourceType = document.querySelector('input[name="resourceType"]:checked').value;
    let resourceId = '';
    let resourceName = '';

    if (resourceType === 'classroom') {
        const select = document.getElementById('modalClassroom');
        resourceId = select.value;
        resourceName = select.options[select.selectedIndex]?.textContent || '';
        if (!resourceId) {
            alert('Please select a classroom.');
            return;
        }
    } else {
        const select = document.getElementById('modalLaboratory');
        resourceId = select.value;
        resourceName = select.options[select.selectedIndex]?.textContent || '';
        if (!resourceId) {
            alert('Please select a laboratory.');
            return;
        }
    }

    const key = selectedSlot.dataset.slotKey;
    const existingEntry = timetableEntries[key] || null;

    if (existingEntry && String(existingEntry.subject_id) !== String(subjectId)) {
        if (!confirm('Replace "' + existingEntry.subject_name + '" with "' + subjectName + '"?')) return;
    }

    placeSubjectInSlot(selectedSlot, {
        subject_id: subjectId,
        subject_name: subjectName,
        faculty_id: facultyId,
        faculty_name: facultyName,
        resource_type: resourceType,
        resource_id: resourceId,
        resource_name: resourceName.trim()
    });

    addSubjectModal.hide();
});


/* ============================================================
   PLACE SUBJECT
   ============================================================ */

function findDraftConflict(slot, data, ignoreKey = null) {
    const day = document.getElementById('manualDay').value;
    const slotNo = Number(slot.dataset.lectureSlot || 0);
    for (const [key, entry] of Object.entries(timetableEntries)) {
        if (key === ignoreKey) continue;
        if ((entry.day || day) !== day || Number(entry.lecture_slot || 0) !== slotNo) continue;
        if (String(entry.division_id) === String(slot.dataset.divisionId)) {
            return 'Division conflict: ' + slot.dataset.divisionName + ' already has ' + entry.subject_name + ' in this time slot.';
        }
        const sameMergeSession = !!(data.merge_group && entry.merge_group && data.merge_group === entry.merge_group && String(data.subject_id) === String(entry.subject_id) && String(data.faculty_id) === String(entry.faculty_id) && String(data.resource_type) === String(entry.resource_type) && String(data.resource_id) === String(entry.resource_id));
        if (!sameMergeSession && data.faculty_id && entry.faculty_id && String(entry.faculty_id) === String(data.faculty_id)) {
            return 'Faculty conflict: ' + (data.faculty_name || 'Selected teacher') + ' is already assigned to ' + entry.subject_name + ' in this time slot.';
        }
        if (!sameMergeSession && data.resource_type && entry.resource_type === data.resource_type && data.resource_id && String(entry.resource_id) === String(data.resource_id)) {
            return 'Resource conflict: ' + (data.resource_name || 'Selected room/lab') + ' is already assigned to ' + entry.subject_name + ' in this time slot.';
        }
    }
    return '';
}

function placeSubjectInSlot(slot, data)
{
    const key = slot.dataset.slotKey;
    const conflict = findDraftConflict(slot, data, key);
    if (conflict) { alert(conflict); return false; }

    timetableEntries[key] = {
        division_id: slot.dataset.divisionId,
        division_name: slot.dataset.divisionName,
        start_time: slot.dataset.startTime,
        end_time: slot.dataset.endTime,
        lecture_slot: parseInt(slot.dataset.lectureSlot || '0', 10),
        day: document.getElementById('manualDay').value,
        timetable_id: data.timetable_id || (timetableEntries[key] ? timetableEntries[key].timetable_id : null),
        subject_id: data.subject_id,
        subject_name: data.subject_name,
        faculty_id: data.faculty_id || (timetableEntries[key] ? timetableEntries[key].faculty_id : ''),
        faculty_name: data.faculty_name || (timetableEntries[key] ? timetableEntries[key].faculty_name : ''),
        resource_type: data.resource_type || 'classroom',
        resource_id: data.resource_id || '',
        resource_name: data.resource_name || 'No classroom selected',
        merge_group: data.merge_group || (timetableEntries[key] ? timetableEntries[key].merge_group : '') || ''
    };

    renderTimetableSlot(
        slot,
        timetableEntries[key]
    );
    return true;
}

/* Load active proxy assignments from MySQL so saved entries show the proxy
   faculty without overwriting the original faculty stored in the manual draft. */
let manualProxyOverrides = {};
let manualProxyOverridesLoaded = false;
async function refreshManualProxyOverrides() {
    try {
        const response = await fetch('dashboard.php?page=proxy&ajax=manual_proxy_overrides', {cache: 'no-store'});
        const result = await response.json();
        if (!response.ok || !result.success) return;
        manualProxyOverrides = result.overrides || {};
        manualProxyOverridesLoaded = true;
        Object.entries(timetableEntries || {}).forEach(([key, item]) => {
            if (!item || !item.timetable_id) return;
            const cell = document.querySelector('.timetable-slot[data-slot-key="' + CSS.escape(key) + '"]');
            if (cell) renderTimetableSlot(cell, item);
        });
    } catch (error) {
        console.warn('Could not refresh Manual Timetable proxy overrides.', error);
    }
}
refreshManualProxyOverrides();

function renderTimetableSlot(slot, entry)
{
    const proxyOverride = entry && entry.timetable_id
        ? manualProxyOverrides[String(entry.timetable_id)]
        : null;
    const shownFacultyName = proxyOverride && proxyOverride.faculty_name
        ? proxyOverride.faculty_name + ' (Proxy)'
        : (entry.faculty_name || 'Teacher not selected');

    slot.innerHTML =
        '<div class="timetable-entry" ' +
            'draggable="true" ' +
            'title="Drag to move • Right-click to edit lecture">' +
            '<button type="button" class="entry-remove" title="Remove">×</button>' +
            '<div class="entry-subject">' +
                escapeHtml(entry.subject_name) + (entry.merge_group ? ' <span class="badge text-bg-info ms-1">Shared</span>' : '') +
            '</div>' +
            '<div class="entry-resource entry-faculty">' +
                escapeHtml(shownFacultyName) +
            '</div>' +
            '<div class="entry-resource">' +
                escapeHtml(
                    entry.resource_name ||
                    'No classroom selected'
                ) +
            '</div>' +
        '</div>';

    const entryElement =
        slot.querySelector('.timetable-entry');

    entryElement.addEventListener(
        'dragstart',
        function(event)
        {
            const sourceEntry = timetableEntries[slot.dataset.slotKey];
            if (sourceEntry && sourceEntry.merge_group) {
                event.preventDefault();
                alert('This is a shared lecture. Remove the shared session and recreate it at the new time rather than moving only one course.');
                return;
            }

            draggedEntryKey =
                slot.dataset.slotKey;

            draggedSubject = null;

            event.dataTransfer.effectAllowed =
                'move';

            event.dataTransfer.setData(
                'text/plain',
                'entry:' + slot.dataset.slotKey
            );

            setTimeout(function()
            {
                entryElement.classList.add(
                    'entry-dragging'
                );
            }, 0);
        }
    );

    entryElement.addEventListener(
        'dragend',
        function()
        {
            draggedEntryKey = null;

            entryElement.classList.remove(
                'entry-dragging'
            );

            document
                .querySelectorAll(
                    '.timetable-slot.drag-over'
                )
                .forEach(function(item)
                {
                    item.classList.remove(
                        'drag-over'
                    );
                });
        }
    );

    enableEntryPointerDrag(slot, entryElement);

    slot.querySelector('.entry-remove')
        .addEventListener(
            'click',
            function(event)
            {
                event.stopPropagation();
                clearSlot(slot);
            }
        );
    if (typeof updateManualReport === 'function') updateManualReport();
}


/* ============================================================
   CLEAR SLOT
   ============================================================ */

function clearSlot(slot)
{
    const clickedKey = slot.dataset.slotKey;
    const clickedEntry = timetableEntries[clickedKey];
    const keysToRemove = clickedEntry && clickedEntry.merge_group
        ? Object.keys(timetableEntries).filter(key => timetableEntries[key] && timetableEntries[key].merge_group === clickedEntry.merge_group)
        : [clickedKey];

    keysToRemove.forEach(key => {
        const entry = timetableEntries[key];
        if (entry && entry.timetable_id) {
            fetch('admin/timetable/save_timetable_edit.php', {
                method: 'POST', headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({action: 'delete', timetable_id: Number(entry.timetable_id)})
            }).then(response => response.json()).then(result => {
                if (!result.success) alert('Could not delete saved database entry: ' + (result.message || 'Unknown error'));
            }).catch(() => alert('Could not reach the server to delete the saved database entry.'));
        }
        if (draggedEntryKey === key) draggedEntryKey = null;
        delete timetableEntries[key];
        const cell = Array.from(document.querySelectorAll('#timetableBody td.timetable-slot')).find(item => item.dataset.slotKey === key);
        if (cell) cell.innerHTML = '<div class="slot-placeholder">Drop Subject Here</div>';
    });

    localStorage.setItem('manualTimetableDraft', JSON.stringify(timetableEntries));
    if (typeof updateManualReport === 'function') updateManualReport();
}



/* ============================================================
   CLEAR COMPLETE TIMETABLE
   ============================================================ */

document
.getElementById(
    'clearTimetable'
)
.addEventListener(
    'click',
    function()
    {

        if (
            !confirm(
                'Clear the complete timetable?'
            )
        ) {
            return;
        }


        const persistedIds = Object.values(timetableEntries).map(entry => entry.timetable_id).filter(Boolean);
        timetableEntries = {};
        Promise.all(persistedIds.map(function(id) {
            return fetch('admin/timetable/save_timetable_edit.php', {
                method: 'POST', headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({action: 'delete', timetable_id: Number(id)})
            }).then(response => response.json());
        })).then(results => {
            const failed = results.find(result => !result.success);
            if (failed) alert('Some saved entries could not be deleted: ' + (failed.message || 'Unknown error'));
        }).catch(() => alert('Could not reach the server to delete all saved entries.'));

        document
        .querySelectorAll(
            '.timetable-slot'
        )
        .forEach(
            slot =>
            {

                slot.innerHTML =
                    `
                    <div class="slot-placeholder">
                        Drop Subject Here
                    </div>
                    `;

            }
        );

    }
);


/* ============================================================
   UPDATE GRID
   ============================================================ */

document
.getElementById(
    'updateGridButton'
)
.addEventListener(
    'click',
    function()
    {

        if (
            Object.keys(
                timetableEntries
            ).length > 0
        ) {

            const confirmUpdate =
                confirm(
                    'Updating the grid will clear the current timetable. Continue?'
                );


            if (!confirmUpdate) {
                return;
            }

        }


        timetableEntries = {};


        generateTimetableGrid();

    }
);


/* ============================================================
   MERGE LECTURES — MANUAL TIMETABLE ONLY
   ============================================================ */
const mergeLecturesModal = new bootstrap.Modal(document.getElementById('mergeLecturesModal'));
const mergeDivisionChoices = document.getElementById('mergeDivisionChoices');
const mergeSubjectSelect = document.getElementById('mergeSubject');
const mergeFacultySelect = document.getElementById('mergeFaculty');
const mergeSlotSelect = document.getElementById('mergeSlot');
const mergeClassroomSelect = document.getElementById('mergeClassroom');
const mergeError = document.getElementById('mergeLecturesError');

function showMergeError(message) {
    mergeError.textContent = message;
    mergeError.classList.remove('d-none');
}
function clearMergeError() {
    mergeError.textContent = '';
    mergeError.classList.add('d-none');
}
function selectedMergeDivisions() {
    return Array.from(mergeDivisionChoices.querySelectorAll('.merge-division-checkbox:checked')).map(x => String(x.value));
}
function findMappedSubject(divisionId, subjectId) {
    return (subjectMap[String(divisionId)] || []).find(s => String(s.subject_id) === String(subjectId));
}
function populateMergeSubjects() {
    clearMergeError();
    const divisions = selectedMergeDivisions();
    mergeSubjectSelect.innerHTML = '<option value="">Select common subject</option>';
    mergeFacultySelect.innerHTML = '<option value="">Select a subject first</option>';
    mergeFacultySelect.disabled = true;
    if (divisions.length < 2) {
        mergeSubjectSelect.innerHTML = '<option value="">Select at least two courses</option>';
        return;
    }
    const firstSubjects = getSubjectsForDivision(divisions[0]);
    const common = firstSubjects.filter(subject => divisions.every(id => !!findMappedSubject(id, subject.subject_id) && getSubjectsForDivision(id).some(s => String(s.subject_id) === String(subject.subject_id))));
    if (!common.length) {
        mergeSubjectSelect.innerHTML = '<option value="">No common mapped subjects</option>';
        return;
    }
    common.forEach(subject => {
        const option = document.createElement('option');
        option.value = subject.subject_id;
        option.textContent = subject.subject_name;
        mergeSubjectSelect.appendChild(option);
    });
}
function populateMergeSlotsAndRooms() {
    mergeSlotSelect.innerHTML = '<option value="">Select time slot</option>';
    const firstDivision = divisionData.length ? String(divisionData[0].id) : '';
    const seenSlots = new Set();
    document.querySelectorAll('#timetableBody td.timetable-slot').forEach(slot => {
        if (firstDivision && String(slot.dataset.divisionId) !== firstDivision) return;
        const slotNo = String(slot.dataset.lectureSlot || '');
        if (!slotNo || seenSlots.has(slotNo)) return;
        seenSlots.add(slotNo);
        const option = document.createElement('option');
        option.value = slotNo;
        option.textContent = (slot.dataset.startTime || '') + ' – ' + (slot.dataset.endTime || '');
        mergeSlotSelect.appendChild(option);
    });
    mergeClassroomSelect.innerHTML = '<option value="">Select classroom</option>';
    classroomData.forEach(room => {
        const option = document.createElement('option');
        option.value = room.id;
        option.textContent = room.label;
        mergeClassroomSelect.appendChild(option);
    });
}
function populateMergeFaculty() {
    clearMergeError();
    const divisions = selectedMergeDivisions();
    const subjectId = mergeSubjectSelect.value;
    mergeFacultySelect.innerHTML = '<option value="">Select common faculty</option>';
    mergeFacultySelect.disabled = true;
    if (!subjectId || divisions.length < 2) return;
    const facultySets = divisions.map(id => {
        const subject = findMappedSubject(id, subjectId);
        return (subject && Array.isArray(subject.faculty_options) ? subject.faculty_options : []).map(f => ({id: String(f.faculty_id), name: f.faculty_name}));
    });
    if (facultySets.some(set => !set.length)) {
        showMergeError('The selected subject does not have faculty mapped in every selected course. Update the course-specific faculty mapping first.');
        return;
    }
    const common = facultySets[0].filter(f => facultySets.every(set => set.some(other => other.id === f.id)));
    if (!common.length) {
        showMergeError('No single faculty member is mapped to this subject in every selected course. Choose different courses or update the mappings.');
        return;
    }
    common.forEach(f => {
        const option = document.createElement('option'); option.value = f.id; option.textContent = f.name; mergeFacultySelect.appendChild(option);
    });
    mergeFacultySelect.disabled = false;
}
function openMergeLectures() {
    clearMergeError();
    mergeDivisionChoices.innerHTML = '';
    divisionData.forEach((division, index) => {
        const col = document.createElement('div'); col.className = 'col-sm-6 col-md-4';
        const label = document.createElement('label'); label.className = 'border rounded-3 p-2 d-flex gap-2 align-items-center h-100';
        const checkbox = document.createElement('input'); checkbox.type = 'checkbox'; checkbox.className = 'form-check-input merge-division-checkbox m-0'; checkbox.value = division.id;
        const span = document.createElement('span'); span.textContent = division.name;
        label.append(checkbox, span); col.appendChild(label); mergeDivisionChoices.appendChild(col);
    });
    populateMergeSlotsAndRooms();
    populateMergeSubjects();
    mergeLecturesModal.show();
}
document.getElementById('openMergeLecturesButton').addEventListener('click', openMergeLectures);
mergeDivisionChoices.addEventListener('change', populateMergeSubjects);
mergeSubjectSelect.addEventListener('change', populateMergeFaculty);
document.getElementById('confirmMergeLecturesButton').addEventListener('click', function() {
    clearMergeError();
    const divisions = selectedMergeDivisions();
    const subjectId = mergeSubjectSelect.value;
    const facultyId = mergeFacultySelect.value;
    const slotNo = mergeSlotSelect.value;
    const classroomId = mergeClassroomSelect.value;
    if (divisions.length < 2) return showMergeError('Select at least two courses/divisions.');
    if (!subjectId || !facultyId || !slotNo || !classroomId) return showMergeError('Choose a common subject, faculty, time slot and classroom.');
    const firstSubject = findMappedSubject(divisions[0], subjectId);
    if (!firstSubject) return showMergeError('The selected subject is not mapped to the selected courses.');
    const groupId = 'merge_' + Date.now() + '_' + Math.random().toString(36).slice(2, 8);
    const targetSlots = [];
    for (const divisionId of divisions) {
        const subject = findMappedSubject(divisionId, subjectId);
        if (!subject || !getSubjectsForDivision(divisionId).some(s => String(s.subject_id) === String(subjectId))) return showMergeError('The subject is not available for every selected course in its current semester.');
        const slot = document.querySelector('#timetableBody td.timetable-slot[data-division-id="' + CSS.escape(divisionId) + '"][data-lecture-slot="' + CSS.escape(slotNo) + '"]');
        if (!slot) return showMergeError('Could not find the selected time slot for ' + (divisionData.find(d => String(d.id) === divisionId)?.name || divisionId) + '.');
        if (timetableEntries[slot.dataset.slotKey]) return showMergeError('The selected time slot is already occupied for ' + slot.dataset.divisionName + '. Choose another time or clear that slot first.');
        const mappedFaculty = (subject.faculty_options || []).some(f => String(f.faculty_id) === String(facultyId));
        if (!mappedFaculty) return showMergeError('The selected faculty is not mapped to ' + slot.dataset.divisionName + ' for this subject.');
        targetSlots.push({slot, subject});
    }
    const facultyName = mergeFacultySelect.options[mergeFacultySelect.selectedIndex].textContent;
    const room = classroomData.find(r => String(r.id) === String(classroomId));
    if (!room) return showMergeError('Select a valid active classroom.');
    const dataFor = (subject) => ({
        subject_id: Number(subjectId), subject_name: subject.subject_name || firstSubject.subject_name,
        faculty_id: Number(facultyId), faculty_name: facultyName,
        resource_type: 'classroom', resource_id: Number(classroomId), resource_name: room.label,
        merge_group: groupId
    });
    for (const target of targetSlots) {
        const conflict = findDraftConflict(target.slot, dataFor(target.subject));
        if (conflict) return showMergeError(conflict + ' Resolve the conflict before creating the shared lecture.');
    }
    for (const target of targetSlots) {
        if (!placeSubjectInSlot(target.slot, dataFor(target.subject))) {
            targetSlots.forEach(item => { const key = item.slot.dataset.slotKey; if (timetableEntries[key] && timetableEntries[key].merge_group === groupId) { delete timetableEntries[key]; item.slot.innerHTML = '<div class="slot-placeholder">Drop Subject Here</div>'; } });
            return showMergeError('Could not place the shared lecture. No partial merge was kept.');
        }
    }
    localStorage.setItem('manualTimetableDraft', JSON.stringify(timetableEntries));
    mergeLecturesModal.hide();
    updateManualReport();
    alert('Shared lecture created for ' + divisions.length + ' courses. Save the timetable to MySQL to persist it.');
});

/* ============================================================
   SAVE
   ============================================================ */

document.getElementById('saveTimetableButton').addEventListener('click', async function() {
    const entries = Object.entries(timetableEntries);
    if (!entries.length) { alert('Add at least one lecture before saving.'); return; }
    const day = document.getElementById('manualDay').value;
    const seen = new Map();
    for (const [key, entry] of entries) {
        if (!entry.faculty_id) { alert('Select a teacher for ' + entry.subject_name + ' before saving.'); return; }
        if (!entry.resource_id) { alert('Select a classroom/lab for ' + entry.subject_name + ' before saving.'); return; }
        const slot = Number(entry.lecture_slot || 0);
        const checks = [
            ['division', entry.division_id, 'This division already has a class in this slot.'],
            ['faculty', entry.faculty_id, 'This teacher is already assigned in this slot.'],
            [entry.resource_type, entry.resource_id, 'This room/lab is already assigned in this slot.']
        ];
        for (const [kind, id, message] of checks) {
            const conflictKey = [day, slot, kind, id].join(':');
            if (seen.has(conflictKey)) {
                const previous = seen.get(conflictKey);
                const sameMergedSession = !!(entry.merge_group && previous.merge_group === entry.merge_group && String(entry.subject_id) === String(previous.subject_id) && String(entry.faculty_id) === String(previous.faculty_id) && String(entry.resource_type) === String(previous.resource_type) && String(entry.resource_id) === String(previous.resource_id));
                if (!sameMergedSession) { alert('Conflict detected: ' + message + '\n' + entry.subject_name + ' conflicts with ' + previous.subject_name + '.'); return; }
            } else {
                seen.set(conflictKey, entry);
            }
        }
    }
    const button = this;
    button.disabled = true; button.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Saving...';
    try {
        for (const [key, entry] of entries) {
            const payload = {
                action: entry.timetable_id ? 'update' : 'add',
                timetable_id: entry.timetable_id || undefined,
                day: day, lecture_slot: Number(entry.lecture_slot || 0),
                division_id: Number(entry.division_id), subject_id: Number(entry.subject_id),
                faculty_id: Number(entry.faculty_id), type: entry.resource_type === 'laboratory' ? 'Practical' : 'Theory',
                resource_type: entry.resource_type, resource_id: Number(entry.resource_id),
                merged_session: !!entry.merge_group, merge_group: entry.merge_group || ''
            };
            const response = await fetch('admin/timetable/save_timetable_edit.php', {
                method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify(payload)
            });
            const result = await response.json();
            if (!response.ok || !result.success) {
                throw new Error((entry.subject_name || 'Lecture') + ': ' + (result.message || 'Save failed.'));
            }
            if (result.timetable_id) entry.timetable_id = result.timetable_id;
            entry.day = day;
        }
        localStorage.setItem('manualTimetableDraft', JSON.stringify(timetableEntries));
        alert('Manual timetable saved to MySQL for ' + day + '.');
    } catch (error) {
        alert('Timetable was not fully saved. ' + error.message + '\nPlease resolve the conflict or server error and save again.');
    } finally {
        button.disabled = false; button.innerHTML = '<i class="bi bi-save me-1"></i>Save Timetable';
    }
});


/* ============================================================
   REPORT, NAMED VERSIONS, AND EXPORTS
   ============================================================ */
function manualEntriesArray() { return Object.values(timetableEntries || {}); }
function updateManualReport() {
    const entries = manualEntriesArray();
    const theory = entries.filter(e => String(e.resource_type || 'classroom') !== 'laboratory').length;
    const practical = entries.length - theory;
    const facultySet = new Set(entries.map(e => e.faculty_name).filter(Boolean));
    const divisionCounts = {};
    entries.forEach(e => {
        const name = e.division_name || (divisionData.find(d => String(d.id) === String(e.division_id)) || {}).name || ('Division ' + e.division_id);
        if (!divisionCounts[name]) divisionCounts[name] = { total: 0, theory: 0, practical: 0 };
        divisionCounts[name].total++;
        if (String(e.resource_type || 'classroom') === 'laboratory') divisionCounts[name].practical++; else divisionCounts[name].theory++;
    });
    let rows = Object.entries(divisionCounts).sort((a,b) => a[0].localeCompare(b[0])).map(([name,c]) => `<tr><td>${escapeHtml(name)}</td><td>${c.total}</td><td>${c.theory}</td><td>${c.practical}</td></tr>`).join('');
    document.getElementById('manualTimetableReport').innerHTML = `<h5 class="mb-3"><i class="bi bi-clipboard-data me-2"></i>Manual Timetable Report</h5><div class="row g-2 mb-3"><div class="col-6 col-lg-3"><div class="p-3 rounded bg-primary-subtle"><small>Total sessions</small><div class="fs-4 fw-bold">${entries.length}</div></div></div><div class="col-6 col-lg-3"><div class="p-3 rounded bg-success-subtle"><small>Lectures / theory</small><div class="fs-4 fw-bold">${theory}</div></div></div><div class="col-6 col-lg-3"><div class="p-3 rounded bg-warning-subtle"><small>Practicals</small><div class="fs-4 fw-bold">${practical}</div></div></div><div class="col-6 col-lg-3"><div class="p-3 rounded bg-info-subtle"><small>Faculty assigned</small><div class="fs-4 fw-bold">${facultySet.size}</div></div></div></div><div class="table-responsive"><table class="table table-sm table-bordered align-middle mb-0"><thead class="table-light"><tr><th>Course / Division</th><th>Total sessions</th><th>Lectures</th><th>Practicals</th></tr></thead><tbody>${rows || '<tr><td colspan="4" class="text-center text-muted">Add timetable entries to generate the report.</td></tr>'}</tbody><tfoot class="table-light fw-bold"><tr><td>Total</td><td>${entries.length}</td><td>${theory}</td><td>${practical}</td></tr></tfoot></table></div>`;
}
const MANUAL_VERSIONS_KEY = 'manualTimetableNamedVersions_v1';
function getManualVersions() { try { const v = JSON.parse(localStorage.getItem(MANUAL_VERSIONS_KEY) || '[]'); return Array.isArray(v) ? v : []; } catch (_) { return []; } }
function refreshManualVersions(selectedId = '') {
    const select = document.getElementById('savedManualVersions');
    const versions = getManualVersions();
    select.innerHTML = '<option value="">Choose a saved version</option>' + versions.map(v => `<option value="${escapeHtml(v.id)}">${escapeHtml(v.name)} — ${escapeHtml(v.savedAt)}</option>`).join('');
    if (selectedId) select.value = selectedId;
}
document.getElementById('saveManualVersionButton').addEventListener('click', function() {
    const name = document.getElementById('manualTimetableName').value.trim();
    if (!name) { alert('Enter a name for this timetable version.'); return; }
    const entries = manualEntriesArray();
    if (!entries.length) { alert('Add at least one lecture or practical before saving a version.'); return; }
    const versions = getManualVersions();
    const id = 'manual_' + Date.now();
    versions.unshift({ id, name, savedAt: new Date().toLocaleString(), day: document.getElementById('manualDay').value, entries: JSON.parse(JSON.stringify(timetableEntries)), settings: { start: document.getElementById('collegeStart').value, end: document.getElementById('collegeEnd').value, duration: document.getElementById('lectureDuration').value, breakAfter: document.getElementById('breakAfter').value } });
    try { localStorage.setItem(MANUAL_VERSIONS_KEY, JSON.stringify(versions)); }
    catch (_) { alert('Could not save this version. Browser storage may be full. Export the timetable before deleting older versions.'); return; }
    refreshManualVersions(id); alert('Timetable version saved in this browser.');
});
document.getElementById('loadManualVersionButton').addEventListener('click', function() {
    const id = document.getElementById('savedManualVersions').value;
    const version = getManualVersions().find(v => v.id === id);
    if (!version) { alert('Choose a saved version first.'); return; }
    if (!confirm('Load "' + version.name + '"? The current unsaved layout will be replaced.')) return;
    const settings = version.settings || {};
    if (settings.start) document.getElementById('collegeStart').value = settings.start;
    if (settings.end) document.getElementById('collegeEnd').value = settings.end;
    if (settings.duration) document.getElementById('lectureDuration').value = settings.duration;
    if (settings.breakAfter) document.getElementById('breakAfter').value = settings.breakAfter;
    document.getElementById('manualDay').value = version.day || 'Monday';
    timetableEntries = JSON.parse(JSON.stringify(version.entries || {}));
    generateTimetableGrid();
    Object.entries(timetableEntries).forEach(([key, entry]) => {
        const slot = document.querySelector(`.timetable-slot[data-slot-key="${CSS.escape(key)}"]`);
        if (slot) renderTimetableSlot(slot, entry);
    });
    updateManualReport();
    alert('Loaded version: ' + version.name + '. Remember to save to MySQL if you want these entries in the database.');
});
document.getElementById('deleteManualVersionButton').addEventListener('click', function() {
    const id = document.getElementById('savedManualVersions').value;
    if (!id) { alert('Choose a saved version first.'); return; }
    const versions = getManualVersions();
    const version = versions.find(v => v.id === id);
    if (!version || !confirm('Delete saved version "' + version.name + '"?')) return;
    localStorage.setItem(MANUAL_VERSIONS_KEY, JSON.stringify(versions.filter(v => v.id !== id)));
    refreshManualVersions();
});
function buildManualExportTable() {
    const source = document.querySelector('#manualTimetable');
    if (!source) return '<p>Timetable grid is not available.</p>';

    // Export the actual timetable grid (same rows and columns as PNG), not a flat lecture list.
    const table = source.cloneNode(true);
    table.removeAttribute('id');
    table.querySelectorAll('[id]').forEach(el => el.removeAttribute('id'));

    // Export headers should show only the division/course code (FYIT, FYCS, SYIT, SYCS, TYIT, TYCS).
    // Semester and default-room selectors are useful on-screen, but clutter the exported grid.
    table.querySelectorAll('.division-semester-setting, .division-room-setting').forEach(el => el.remove());
    table.querySelectorAll('.division-header-cell').forEach(cell => {
        cell.style.textAlign = 'center';
        cell.style.verticalAlign = 'middle';
    });

    // Replace any remaining controls with their visible selected values for Word/Excel compatibility.
    table.querySelectorAll('select').forEach(el => {
        const replacement = document.createElement('span');
        const option = el.options && el.selectedIndex >= 0 ? el.options[el.selectedIndex] : null;
        replacement.textContent = option ? option.textContent.trim() : '';
        el.replaceWith(replacement);
    });
    table.querySelectorAll('input, textarea').forEach(el => {
        const replacement = document.createElement('span');
        replacement.textContent = el.value || '';
        el.replaceWith(replacement);
    });
    table.querySelectorAll('.entry-remove, .remove-entry, button, .drag-handle').forEach(el => el.remove());

    const title = document.createElement('tr');
    const titleCell = document.createElement('th');
    titleCell.colSpan = Math.max(1, table.querySelectorAll('thead tr:first-child th').length);
    titleCell.textContent = 'AI University Timetable — ' + (document.getElementById('manualTimetableName').value.trim() || 'Manual Timetable');
    title.appendChild(titleCell);
    table.querySelector('thead').insertBefore(title, table.querySelector('thead').firstChild);

    // Inline styling survives when the HTML table is opened in Word/Excel.
    table.style.cssText = 'border-collapse:collapse;table-layout:fixed;width:100%;font-family:Arial,sans-serif;font-size:10pt;background:#ffffff;border:1.5px solid #64748b;';
    table.querySelectorAll('th,td').forEach((cell, index) => {
        cell.style.border = '1px solid #9aaec5';
        cell.style.padding = '9px 7px';
        cell.style.verticalAlign = 'middle';
        cell.style.whiteSpace = 'normal';
        cell.style.wordWrap = 'break-word';
        cell.style.width = index === 0 ? '9%' : (index === 1 ? '15.5%' : '15.1%');
        cell.style.minHeight = '34px';
        cell.style.lineHeight = '1.35';
    });
    table.querySelectorAll('thead th').forEach(cell => {
        cell.style.backgroundColor = '#1e3049';
        cell.style.color = '#ffffff';
        cell.style.fontWeight = 'bold';
        cell.style.textAlign = 'center';
        cell.style.padding = '11px 8px';
        cell.style.border = '1px solid #334155';
        cell.style.fontSize = '10pt';
    });
    const titleCellExport = table.querySelector('thead tr:first-child th');
    if (titleCellExport) {
        titleCellExport.style.backgroundColor = '#dbeafe';
        titleCellExport.style.color = '#111827';
        titleCellExport.style.fontSize = '16pt';
        titleCellExport.style.padding = '12px 8px';
        titleCellExport.style.textAlign = 'center';
        titleCellExport.style.border = '1.5px solid #64748b';
    }
    table.querySelectorAll('tbody tr').forEach(row => {
        const first = row.querySelector('td:first-child');
        if (first) {
            first.style.backgroundColor = '#f1f5f9';
            first.style.fontWeight = 'bold';
            first.style.textAlign = 'center';
            first.style.fontSize = '8.5pt';
        }
        row.querySelectorAll('td').forEach(cell => {
            if (cell.classList.contains('break-cell') || /BREAK/i.test(cell.textContent.trim())) {
                cell.style.backgroundColor = '#fff2cc';
                cell.style.color = '#c2410c';
                cell.style.fontWeight = 'bold';
                cell.style.textAlign = 'center';
            }
        });
    });
    table.querySelectorAll('.timetable-entry').forEach(entry => {
        entry.style.cssText = 'display:block;border:1px solid #bfd2ee;border-left:4px solid #2563eb;background:#eaf2ff;padding:8px 7px;text-align:left;font-family:Arial,sans-serif;line-height:1.25;page-break-inside:avoid;';
        entry.querySelectorAll('.entry-subject').forEach(el => { el.style.cssText = 'font-weight:bold;color:#172b4d;margin-bottom:5px;font-size:9pt;'; });
        entry.querySelectorAll('.entry-resource').forEach(el => { el.style.cssText = 'font-size:8.5pt;color:#334155;margin-top:4px;'; });
    });

    return '<div style="font-family:Arial,sans-serif">' + table.outerHTML + '</div>';
}
function downloadManualFile(blob, filename) { const url = URL.createObjectURL(blob); const a = document.createElement('a'); a.href = url; a.download = filename; document.body.appendChild(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(url), 1500); }
document.getElementById('exportExcelButton').addEventListener('click', function() {
    const tableHtml = buildManualExportTable();
    const html = '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns="http://www.w3.org/TR/REC-html40"><head><meta charset="utf-8"><meta name="ProgId" content="Excel.Sheet"><style>@page{size:A3 landscape;margin:0.3in}body{font-family:Arial,sans-serif;color:#172033}table{border-collapse:collapse;table-layout:fixed;width:100%;mso-displayed-decimal-separator:\".\";mso-displayed-thousand-separator:\",\"}th,td{border:1px solid #9aaec5;padding:7px 6px;word-wrap:break-word;vertical-align:middle;mso-wrap-text:yes}thead{display:table-header-group}tr{page-break-inside:avoid} .timetable-entry{mso-wrap-text:yes}</style></head><body>' + tableHtml + '</body></html>';
    downloadManualFile(new Blob(['\ufeff', html], {type:'application/vnd.ms-excel;charset=utf-8;'}), 'manual_timetable.xls');
});
document.getElementById('exportWordButton').addEventListener('click', function() {
    const tableHtml = buildManualExportTable();
    const html = '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:w="urn:schemas-microsoft-com:office:word" xmlns="http://www.w3.org/TR/REC-html40"><head><meta charset="utf-8"><meta name="ProgId" content="Word.Document"><style>@page Section1{size:16.5in 11.7in;mso-page-orientation:landscape;margin:0.3in}div.Section1{page:Section1}body{font-family:Arial,sans-serif;color:#172033;font-size:9pt}table{border-collapse:collapse;table-layout:fixed;width:100%;border:1.5pt solid #64748b}th,td{border:1px solid #9aaec5;padding:7px 6px;word-wrap:break-word;vertical-align:middle}thead{display:table-header-group}tr{page-break-inside:avoid;mso-row-margin-right:0} .timetable-entry{page-break-inside:avoid}</style></head><body><div class="Section1">' + tableHtml + '</div></body></html>';
    downloadManualFile(new Blob(['\ufeff', html], {type:'application/msword;charset=utf-8;'}), 'manual_timetable.doc');
});
document.getElementById('exportPngButton').addEventListener('click', async function() {
    const table = document.querySelector('.manual-grid');
    if (!table) { alert('Timetable grid is not available.'); return; }
    if (typeof window.html2canvas !== 'function') { alert('PNG export library could not load. Check your internet connection and try again.'); return; }
    const button = this; button.disabled = true;
    try {
        const canvas = await window.html2canvas(table, {backgroundColor:'#ffffff', scale:2, useCORS:true, logging:false});
        canvas.toBlob(blob => { if (blob) downloadManualFile(blob, 'manual_timetable.png'); else alert('Could not create PNG image.'); }, 'image/png');
    } catch (e) { alert('PNG export failed: ' + e.message); }
    finally { button.disabled = false; }
});
updateManualReport();
refreshManualVersions();


/* ============================================================
   ESCAPE HTML
   ============================================================ */

function escapeHtml(
    text
)
{

    const div =
        document.createElement(
            'div'
        );


    div.textContent =
        text
        ||
        '';


    return div.innerHTML;

}


/* ============================================================
   TEACHER NOTES PANEL
   ============================================================ */

const teacherNotesToggle =
    document.getElementById('teacherNotesToggle');

const teacherNotesPanel =
    document.getElementById('teacherNotesPanel');

if (teacherNotesToggle && teacherNotesPanel) {

    teacherNotesToggle.addEventListener(
        'click',
        function () {

            const isOpen =
                teacherNotesPanel.classList.contains('show');

            teacherNotesPanel.classList.toggle(
                'show'
            );

            this.setAttribute(
                'aria-expanded',
                isOpen ? 'false' : 'true'
            );

        }
    );

}


/* ============================================================
   INITIALISE
   ============================================================ */

generateTimetableGrid();

</script>
<script src="admin/timetable/manual_random_generator.js"></script>
