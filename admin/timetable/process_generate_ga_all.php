<?php
/**
 * process_generate_ga_all.php
 *
 * Front controller for timetable generation.
 *
 * - Normal semester: forwards the request to process_generate_ga_optimized.php
 * - ALL semesters: runs semesters 1..6 one at a time
 *
 * Uses HTTP POST to the existing optimized generator so the existing,
 * tested GA engine remains unchanged.
 */

set_time_limit(0);
ini_set('max_execution_time', '0');
error_reporting(E_ALL);
ini_set('display_errors', '1');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    die('<div class="container-fluid py-4">
            <div class="alert alert-danger">
                ❌ Invalid request.
            </div>
         </div>');
}

$semesterNumber = trim((string)($_POST['semester_number'] ?? ''));

$scriptUrl =
    'http://localhost/university_timetable/admin/timetable/process_generate_ga_optimized.php';


function h($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}


/*
 * Send one generation request to the existing GA processor.
 */
function runGenerator($url, $postData) {

    $ch = curl_init($url);

    curl_setopt_array($ch, [
        CURLOPT_POST            => true,
        CURLOPT_POSTFIELDS      => http_build_query($postData),
        CURLOPT_RETURNTRANSFER  => true,
        CURLOPT_FOLLOWLOCATION  => true,
        CURLOPT_CONNECTTIMEOUT  => 10,
        CURLOPT_TIMEOUT         => 0,
        CURLOPT_HTTPHEADER      => [
            'Content-Type: application/x-www-form-urlencoded'
        ]
    ]);

    $response = curl_exec($ch);

    if ($response === false) {
        $error = curl_error($ch);
        curl_close($ch);

        return '<div class="alert alert-danger">
                    ❌ Generator connection error:
                    ' . h($error) . '
                </div>';
    }

    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    curl_close($ch);

    if ($httpCode >= 400) {
        return '<div class="alert alert-danger">
                    ❌ Generator returned HTTP ' . h($httpCode) . '
                </div>';
    }

    return $response;
}


/*
 * Common POST values.
 */
$basePost = $_POST;

unset(
    $basePost['semester_id'],
    $basePost['semester_number']
);


/* ============================================================
   ALL SEMESTERS
============================================================ */

if ($semesterNumber === 'all') {

    $output = '';

    $output .= '
        <div class="container-fluid py-4">

            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header text-white"
                     style="background:linear-gradient(135deg,#1769ff,#6d3df5);">

                    <h3 class="mb-1">
                        🤖 Generating All Semesters
                    </h3>

                    <small>
                        Semester 1 → Semester 6
                    </small>

                </div>
            </div>
    ';


    for ($semester = 1; $semester <= 6; $semester++) {

        $postData = $basePost;

        $postData['semester_number'] =
            (string)$semester;

        $postData['generation_mode'] =
            'all';


        $output .= '
            <div class="card border-0 shadow-sm mb-4">

                <div class="card-header bg-primary text-white">
                    <b>
                        Semester ' . $semester . '
                    </b>
                </div>

                <div class="card-body">
        ';


        $result = runGenerator(
            $scriptUrl,
            $postData
        );


        /*
         * The optimized processor returns a complete HTML
         * result page. We only need its result section here.
         */
        $output .= $result;


        $output .= '
                </div>
            </div>
        ';
    }


    $output .= '
            <div class="d-flex gap-2 mb-5">

                <a
                    href="/university_timetable/dashboard.php?page=generate_timetable"
                    class="btn btn-primary"
                >
                    🤖 Generate Again
                </a>

                <a
                    href="/university_timetable/dashboard.php?page=view_timetable"
                    class="btn btn-success"
                >
                    📅 View Timetable
                </a>

            </div>

        </div>
    ';


    echo $output;

    exit;
}


/* ============================================================
   NORMAL SEMESTER
============================================================ */

if ($semesterNumber === '') {

    die('
        <div class="container-fluid py-4">

            <div class="alert alert-danger">

                <h5>❌ Timetable Generation Error</h5>

                Please select a semester.

            </div>

        </div>
    ');
}


$basePost['semester_number'] =
    $semesterNumber;

$basePost['generation_mode'] =
    'all';


echo runGenerator(
    $scriptUrl,
    $basePost
);
?>
