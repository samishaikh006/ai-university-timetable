<?php

require_once __DIR__ . '/auth.php';
requireRole(['admin']);

include __DIR__ . '/config/database.php';


/* =========================================================
   DASHBOARD STATISTICS
   ========================================================= */

$student_count = mysqli_num_rows(
    mysqli_query($conn, "SELECT * FROM students")
);

$faculty_count = mysqli_num_rows(
    mysqli_query($conn, "SELECT * FROM faculty")
);

$subject_count = mysqli_num_rows(
    mysqli_query($conn, "SELECT * FROM subjects")
);

$department_count = mysqli_num_rows(
    mysqli_query($conn, "SELECT * FROM departments")
);

$classroom_count = mysqli_num_rows(
    mysqli_query($conn, "SELECT * FROM classrooms WHERE status='Active'")
);

$laboratory_count = mysqli_num_rows(
    mysqli_query($conn, "SELECT * FROM laboratories WHERE status='Active'")
);


/* =========================================================
   HEADER
   ========================================================= */

include 'includes/header.php';

?>


<!-- =========================================================
     TOP NAVIGATION
     ========================================================= -->

<?php include 'includes/sidebar.php'; ?>


<!-- =========================================================
     MAIN CONTENT
     ========================================================= -->

<div class="main-content">

    <?php

    $page = $_GET['page'] ?? 'dashboard';


    switch ($page) {


        /* =================================================
           DEPARTMENTS
           ================================================= */

        case 'departments':

            include 'admin/department/departments.php';

            break;


        case 'add_department':

            include 'admin/department/add_department.php';

            break;


        case 'edit_department':

            include 'admin/department/edit_department.php';

            break;



        /* =================================================
           FACULTY
           ================================================= */

        case 'faculty':

            include 'admin/faculty/faculty.php';

            break;


        case 'add_faculty':

            include 'admin/faculty/add_faculty.php';

            break;


        case 'edit_faculty':

            include 'admin/faculty/edit_faculty.php';

            break;


        case 'save_faculty':

            include 'admin/faculty/save_faculty.php';

            break;



        /* =================================================
           STUDENTS
           ================================================= */

        case 'students':

            include 'admin/students.php';

            break;



        /* =================================================
           SUBJECTS
           ================================================= */

        case 'subjects':

            include 'admin/subjects/index.php';

            break;


        case 'add_subject':

            include 'admin/subjects/add.php';

            break;


        case 'edit_subject':

            include 'admin/subjects/edit.php';

            break;

case 'edit_subject_mapping':
       $mappingEditor = __DIR__ . '/admin/faculty_subjects/edit.php';
       if (is_file($mappingEditor)) {
           include $mappingEditor;
       } else {
           echo '<div class="alert alert-danger m-3">Faculty mapping editor file is missing. Place edit_mapping.php inside admin/faculty_subjects/.</div>';
       }
       break;

        /* =================================================
           CLASSROOMS
           ================================================= */

        case 'classrooms':

            include 'admin/classrooms/index.php';

            break;


        case 'add_classroom':

            include 'admin/classrooms/add.php';

            break;


        case 'edit_classroom':

            include 'admin/classrooms/edit.php';

            break;



        /* =================================================
           LABORATORIES
           ================================================= */

        case 'laboratories':

            include 'admin/laboratories/index.php';

            break;


        case 'add_laboratory':

            include 'admin/laboratories/add.php';

            break;


        case 'edit_laboratory':

            include 'admin/laboratories/edit.php';

            break;



        /* =================================================
           FACULTY AVAILABILITY
           ================================================= */

        case 'faculty_availability':

            include 'admin/faculty_availability/index.php';

            break;


        case 'add_faculty_availability':

            include 'admin/faculty_availability/add.php';

            break;


        case 'edit_faculty_availability':

            include 'admin/faculty_availability/edit.php';

            break;



        /* =================================================
           FACULTY SUBJECT MAPPING
           ================================================= */

        case 'faculty_subjects':

            include 'admin/faculty_subjects/index.php';

            break;


        case 'add_faculty_subject':

            include 'admin/faculty_subjects/add.php';

            break;


        case 'edit_faculty_subject':

            include 'admin/faculty_subjects/edit.php';

            break;



        /* =================================================
           TIMETABLE
           ================================================= */

        case 'timetable_settings':

            include 'admin/timetable_settings/index.php';

            break;


        case 'generate_timetable':

            include 'admin/timetable/generate.php';

            break;


        case 'view_timetable':

            include 'admin/timetable/view.php';

            break;


        /* =================================================
           MANAGE / DELETE GENERATED TIMETABLES
           (inside the existing dashboard layout)
           ================================================= */

        case 'manage_generated_timetables':

            if (!defined('MANAGE_GENERATED_TIMETABLES_EMBEDDED')) {
                define('MANAGE_GENERATED_TIMETABLES_EMBEDDED', true);
            }

            include 'admin/timetable/manage_generated_timetables.php';

            break;



        /* =================================================
           AI ASSISTANT (inside the existing dashboard)
           ================================================= */

        case 'ai_assistant':

            if (!defined('AI_ASSISTANT_EMBEDDED')) {
                define('AI_ASSISTANT_EMBEDDED', true);
            }

            include 'admin/ai_assistant/index.php';

            break;


        /* =================================================
           PROXY
           ================================================= */

        case 'proxy':

            include 'admin/proxy/index.php';

            break;



        /* =================================================
           REPORTS
           ================================================= */

        case 'reports':

            include 'admin/reports/index.php';

            break;


        case 'manual_timetable':

            include 'admin/timetable/manual.php';

            break;


        case 'syllabus_tracker':

            include 'admin/syllabus_tracker/index.php';

            break;



        /* =================================================
           DEFAULT DASHBOARD
           ================================================= */

        default:

        ?>


        <!-- =================================================
             DASHBOARD HEADER
             ================================================= -->

        <div class="dashboard-header">

            <div class="dashboard-welcome">

                <span class="welcome-label">
                    UNIVERSITY TIMETABLE MANAGEMENT
                </span>

                <h1>
                    Dashboard
                </h1>

                <p>
                    Manage academic resources and generate
                    intelligent timetables from one place.
                </p>

            </div>


        </div>



        <!-- =================================================
             HERO / SYSTEM OVERVIEW
             ================================================= -->

        <div class="dashboard-hero">

            <div class="hero-content">

                <div class="hero-icon">

                    <i class="bi bi-calendar2-check"></i>

                </div>


                <div>

                    <span class="hero-label">
                        AI-POWERED SCHEDULING
                    </span>

                    <h2>
                        University Timetable Generator
                    </h2>

                    <p>
                        Create structured, conflict-aware timetables
                        for departments and semesters with automated
                        faculty, classroom and laboratory allocation.
                    </p>

                </div>

            </div>


            <a
                href="/dashboard.php?page=generate_timetable"
                class="hero-button"
            >

                <i class="bi bi-cpu"></i>

                Generate Timetable

                <i class="bi bi-arrow-right"></i>

            </a>

        </div>



        <!-- =================================================
             SYSTEM OVERVIEW
             ================================================= -->

        <div class="section-header dashboard-section-header">

            <div>

                <h2>
                    System Overview
                </h2>

                <p>
                    Current academic resources available in the system
                </p>

            </div>

        </div>



        <!-- =================================================
             STATISTICS
             ================================================= -->

        <div class="dashboard-stats">


            <!-- Faculty -->

            <div class="dashboard-stat-card">

                <div class="stat-icon faculty-icon">

                    <i class="bi bi-person-workspace"></i>

                </div>

                <div class="stat-content">

                    <span class="stat-label">
                        Faculty
                    </span>

                    <strong class="stat-number">
                        <?php echo $faculty_count; ?>
                    </strong>

                    <span class="stat-description">
                        Faculty members
                    </span>

                </div>


                <a
                    href="/dashboard.php?page=faculty"
                    class="stat-link"
                    title="Manage Faculty"
                >

                    <i class="bi bi-arrow-up-right"></i>

                </a>

            </div>



            <!-- Subjects -->

            <div class="dashboard-stat-card">

                <div class="stat-icon subject-icon">

                    <i class="bi bi-book"></i>

                </div>

                <div class="stat-content">

                    <span class="stat-label">
                        Subjects
                    </span>

                    <strong class="stat-number">
                        <?php echo $subject_count; ?>
                    </strong>

                    <span class="stat-description">
                        Academic subjects
                    </span>

                </div>


                <a
                    href="/dashboard.php?page=subjects"
                    class="stat-link"
                    title="Manage Subjects"
                >

                    <i class="bi bi-arrow-up-right"></i>

                </a>

            </div>



            <!-- Classrooms -->

            <div class="dashboard-stat-card">

                <div class="stat-icon classroom-icon">

                    <i class="bi bi-door-open"></i>

                </div>

                <div class="stat-content">

                    <span class="stat-label">
                        Classrooms
                    </span>

                    <strong class="stat-number">
                        <?php echo $classroom_count; ?>
                    </strong>

                    <span class="stat-description">
                        Active classrooms
                    </span>

                </div>


                <a
                    href="/dashboard.php?page=classrooms"
                    class="stat-link"
                    title="Manage Classrooms"
                >

                    <i class="bi bi-arrow-up-right"></i>

                </a>

            </div>



            <!-- Laboratories -->

            <div class="dashboard-stat-card">

                <div class="stat-icon laboratory-icon">

                    <i class="bi bi-pc-display"></i>

                </div>

                <div class="stat-content">

                    <span class="stat-label">
                        Laboratories
                    </span>

                    <strong class="stat-number">
                        <?php echo $laboratory_count; ?>
                    </strong>

                    <span class="stat-description">
                        Active laboratories
                    </span>

                </div>


                <a
                    href="/dashboard.php?page=laboratories"
                    class="stat-link"
                    title="Manage Laboratories"
                >

                    <i class="bi bi-arrow-up-right"></i>

                </a>

            </div>

        </div>



        <!-- =================================================
             MAIN DASHBOARD GRID
             ================================================= -->

        <div class="dashboard-main-grid">


            <!-- =================================================
                 QUICK ACTIONS
                 ================================================= -->

            <div class="dashboard-panel">

                <div class="panel-header">

                    <div>

                        <h2>
                            Quick Actions
                        </h2>

                        <p>
                            Frequently used system functions
                        </p>

                    </div>

                    <i class="bi bi-lightning-charge panel-header-icon"></i>

                </div>


                <div class="quick-actions-grid">


                    <!-- Faculty Availability & Timing -->
                    <a
                        href="dashboard.php?page=faculty_availability"
                        class="dashboard-action"
                    >
                        <div class="action-icon indigo">
                            <i class="bi bi-clock-history"></i>
                        </div>
                        <div class="action-content">
                            <strong>Faculty Availability & Timing</strong>
                            <span>Set each faculty member's daily working hours</span>
                        </div>
                        <i class="bi bi-chevron-right action-arrow"></i>
                    </a>

                    <!-- Faculty -->

                    <a
                        href="/dashboard.php?page=faculty"
                        class="dashboard-action"
                    >

                        <div class="action-icon green">

                            <i class="bi bi-person-plus"></i>

                        </div>

                        <div class="action-content">

                            <strong>
                                Manage Faculty
                            </strong>

                            <span>
                                Add or edit faculty members
                            </span>

                        </div>

                        <i class="bi bi-chevron-right action-arrow"></i>

                    </a>



                    <!-- Subjects -->

                    <a
                        href="/dashboard.php?page=subjects"
                        class="dashboard-action"
                    >

                        <div class="action-icon blue">

                            <i class="bi bi-book"></i>

                        </div>

                        <div class="action-content">

                            <strong>
                                Manage Subjects
                            </strong>

                            <span>
                                Manage academic subjects
                            </span>

                        </div>

                        <i class="bi bi-chevron-right action-arrow"></i>

                    </a>



                    <!-- Classrooms -->

                    <a
                        href="/dashboard.php?page=classrooms"
                        class="dashboard-action"
                    >

                        <div class="action-icon cyan">

                            <i class="bi bi-door-open"></i>

                        </div>

                        <div class="action-content">

                            <strong>
                                Classrooms
                            </strong>

                            <span>
                                Manage available rooms
                            </span>

                        </div>

                        <i class="bi bi-chevron-right action-arrow"></i>

                    </a>



                    <!-- Laboratories -->

                    <a
                        href="/dashboard.php?page=laboratories"
                        class="dashboard-action"
                    >

                        <div class="action-icon purple">

                            <i class="bi bi-pc-display"></i>

                        </div>

                        <div class="action-content">

                            <strong>
                                Laboratories
                            </strong>

                            <span>
                                Manage practical resources
                            </span>

                        </div>

                        <i class="bi bi-chevron-right action-arrow"></i>

                    </a>




                    <!-- Fixed Room Assignments -->
                    <a
                        href="/admin/fixed_classroom/division_classrooms.php"
                        class="dashboard-action"
                    >

                        <div class="action-icon cyan">

                            <i class="bi bi-pin-map"></i>

                        </div>

                        <div class="action-content">

                            <strong>
                                Fixed Room Assignments
                            </strong>

                            <span>
                                Assign a fixed classroom to each division
                            </span>

                        </div>

                        <i class="bi bi-chevron-right action-arrow"></i>

                    </a>


                    <!-- View Timetable -->

                    <a
                        href="/dashboard.php?page=view_timetable"
                        class="dashboard-action"
                    >

                        <div class="action-icon indigo">

                            <i class="bi bi-calendar3"></i>

                        </div>

                        <div class="action-content">

                            <strong>
                                View Timetable
                            </strong>

                            <span>
                                View generated schedules
                            </span>

                        </div>

                        <i class="bi bi-chevron-right action-arrow"></i>

                    </a>



                    <!-- Manual Timetable -->

                    <a
                        href="/dashboard.php?page=manual_timetable"
                        class="dashboard-action"
                    >

                        <div class="action-icon purple">

                            <i class="bi bi-calendar2-plus"></i>

                        </div>

                        <div class="action-content">

                            <strong>
                                Manual Timetable
                            </strong>

                            <span>
                                Create and edit timetable manually
                            </span>

                        </div>

                        <i class="bi bi-chevron-right action-arrow"></i>

                    </a>


                    <!-- AI Generator -->

                    <a
                        href="/dashboard.php?page=generate_timetable"
                        class="dashboard-action ai-action"
                    >

                        <div class="action-icon orange">

                            <i class="bi bi-cpu"></i>

                        </div>

                        <div class="action-content">

                            <strong>
                                AI Timetable Generator
                            </strong>

                            <span>
                                Generate a smart timetable
                            </span>

                        </div>

                        <i class="bi bi-chevron-right action-arrow"></i>

                    </a>


                </div>

            </div>



            <!-- =================================================
                 SYSTEM CAPABILITIES
                 ================================================= -->

            <div class="dashboard-panel capabilities-panel">

                <div class="panel-header">

                    <div>

                        <h2>
                            System Capabilities
                        </h2>

                        <p>
                            What the platform manages
                        </p>

                    </div>

                    <i class="bi bi-cpu panel-header-icon"></i>

                </div>


                <div class="capability-list">


                    <div class="capability-item">

                        <div class="capability-icon">
                            <i class="bi bi-check2"></i>
                        </div>

                        <div>

                            <strong>
                                Faculty Mapping
                            </strong>

                            <span>
                                Assign faculty to subjects
                            </span>

                        </div>

                    </div>



                    <div class="capability-item">

                        <div class="capability-icon">
                            <i class="bi bi-check2"></i>
                        </div>

                        <div>

                            <strong>
                                Conflict Checking
                            </strong>

                            <span>
                                Avoid faculty and room conflicts
                            </span>

                        </div>

                    </div>



                    <div class="capability-item">

                        <div class="capability-icon">
                            <i class="bi bi-check2"></i>
                        </div>

                        <div>

                            <strong>
                                Practical Scheduling
                            </strong>

                            <span>
                                Allocate laboratory sessions
                            </span>

                        </div>

                    </div>



                    <div class="capability-item">

                        <div class="capability-icon">
                            <i class="bi bi-check2"></i>
                        </div>

                        <div>

                            <strong>
                                Semester-wise Timetable
                            </strong>

                            <span>
                                Generate schedules independently
                            </span>

                        </div>

                    </div>



                    <div class="capability-item">

                        <div class="capability-icon">
                            <i class="bi bi-check2"></i>
                        </div>

                        <div>

                            <strong>
                                Timetable Reports
                            </strong>

                            <span>
                                Access timetable information
                            </span>

                        </div>

                    </div>


                    <a
                        href="/dashboard.php?page=manual_timetable"
                        class="capability-item"
                        style="text-decoration:none;color:inherit;"
                    >

                        <div class="capability-icon">
                            <i class="bi bi-calendar2-plus"></i>
                        </div>

                        <div>

                            <strong>
                                Manual Timetable
                            </strong>

                            <span>
                                Create or adjust timetable entries
                            </span>

                        </div>

                    </a>


                </div>

            </div>

        </div>



        <!-- =================================================
             FOOTER NOTE
             ================================================= -->

        <div class="dashboard-footer-note">

            <div>

                <i class="bi bi-shield-check"></i>

                <span>
                    Academic scheduling system
                </span>

            </div>

            <span>
                AI University Timetable Generator
            </span>

        </div>


        <?php

            break;

    }

    ?>

</div>


<?php

include 'includes/footer.php';

?>