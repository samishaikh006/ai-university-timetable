<?php
declare(strict_types=1);

/* Base path: supports both XAMPP subfolder and root-domain deployment. */
$baseUrl = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
if ($baseUrl === '.' || $baseUrl === '/') {
    $baseUrl = '';
}


if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$current_page = $_GET['page'] ?? 'dashboard';

/*
 * ============================================================
 * LOGGED-IN ADMIN PROFILE + TEACHER REQUEST NOTIFICATIONS
 * ============================================================
 */

$sidebarUserName = trim((string)($_SESSION['full_name'] ?? 'Administrator'));
$sidebarUserRole = strtolower(trim((string)($_SESSION['role'] ?? 'admin')));

if ($sidebarUserName === '') {
    $sidebarUserName = 'Administrator';
}

$sidebarDisplayRole = match ($sidebarUserRole) {
    'admin' => 'Administrator',
    'principal' => 'Principal',
    'teacher' => 'Teacher',
    'student' => 'Student',
    default => 'Administrator'
};

$sidebarAvatar = strtoupper(substr($sidebarUserName, 0, 1));

/*
 * Load pending teacher requests when the database connection is
 * available. This file is normally included after database.php.
 */
$pendingTeacherRequests = 0;
$recentTeacherRequests = [];

if (
    isset($conn)
    && $conn instanceof mysqli
    && $sidebarUserRole === 'admin'
) {
    $countResult = mysqli_query(
        $conn,
        "SELECT COUNT(*) AS total
         FROM faculty_requests
         WHERE status = 'pending'"
    );

    if ($countResult) {
        $countRow = mysqli_fetch_assoc($countResult);

        if ($countRow) {
            $pendingTeacherRequests = (int)$countRow['total'];
        }
    }

    $recentResult = mysqli_query(
        $conn,
        "SELECT
            fr.request_id,
            fr.request_type,
            fr.request_date,
            fr.message,
            fr.created_at,
            f.name AS faculty_name
         FROM faculty_requests fr
         LEFT JOIN faculty f
            ON f.faculty_id = fr.faculty_id
         WHERE fr.status = 'pending'
         ORDER BY fr.created_at DESC
         LIMIT 5"
    );

    if ($recentResult) {
        while ($row = mysqli_fetch_assoc($recentResult)) {
            $recentTeacherRequests[] = $row;
        }
    }
}

function sidebarEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

?>

<style>
/* ============================================================
   SIDEBAR / TOP NAV - ACCOUNT + REQUEST NOTIFICATIONS
   ============================================================ */

.top-notification-wrap{
    position:relative;
}

.top-notification-button{
    position:relative;
}

.top-notification-badge{
    position:absolute;
    top:2px;
    right:2px;
    min-width:16px;
    height:16px;
    padding:0 4px;
    border-radius:999px;
    display:flex;
    align-items:center;
    justify-content:center;
    background:#ef4444;
    color:#fff;
    font-size:9px;
    line-height:1;
    font-weight:800;
    border:2px solid #fff;
    box-sizing:content-box;
}

.top-notification-menu{
    position:absolute;
    top:calc(100% + 10px);
    right:0;
    width:360px;
    max-width:calc(100vw - 24px);
    background:#fff;
    border:1px solid #e7ebf1;
    border-radius:14px;
    box-shadow:0 18px 45px rgba(15,23,42,.16);
    overflow:hidden;
    display:none;
    z-index:9999;
}

.top-notification-menu.show{
    display:block;
}

.top-notification-head{
    padding:14px 16px;
    border-bottom:1px solid #eef2f7;
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:10px;
}

.top-notification-head strong{
    color:#172033;
    font-size:14px;
}

.top-notification-head span{
    color:#64748b;
    font-size:11px;
}

.top-notification-item{
    display:block;
    padding:13px 16px;
    text-decoration:none;
    color:#172033;
    border-bottom:1px solid #f1f5f9;
    transition:.16s ease;
}

.top-notification-item:hover{
    background:#f8fbff;
    color:#172033;
}

.top-notification-title{
    display:flex;
    justify-content:space-between;
    gap:10px;
    align-items:flex-start;
}

.top-notification-teacher{
    font-size:12px;
    font-weight:750;
}

.top-notification-type{
    color:#1d4ed8;
    background:#eff6ff;
    border-radius:999px;
    padding:4px 7px;
    font-size:9px;
    font-weight:750;
    white-space:nowrap;
}

.top-notification-message{
    margin-top:5px;
    color:#475569;
    font-size:11px;
    line-height:1.45;
}

.top-notification-date{
    margin-top:5px;
    color:#94a3b8;
    font-size:10px;
}

.top-notification-footer{
    padding:11px 16px;
    text-align:center;
    background:#f8fafc;
}

.top-notification-footer a{
    color:#2563eb;
    font-size:12px;
    font-weight:700;
    text-decoration:none;
}

.top-notification-empty{
    padding:26px 18px;
    text-align:center;
    color:#64748b;
    font-size:12px;
}

.top-admin-profile{
    cursor:default;
}

.top-admin-avatar{
    text-transform:uppercase;
}
</style>


<!-- =========================================================
     TOP NAVIGATION BAR
     ========================================================= -->

<nav class="top-navbar">

    <!-- =====================================================
         BRAND
         ===================================================== -->

    <a
        href="<?= htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8') ?>/dashboard.php"
        class="top-brand"
    >

        <div class="top-brand-icon">

            <i class="bi bi-calendar2-check"></i>

        </div>


        <div class="top-brand-text">

            <div class="top-brand-title">
                AI Timetable
            </div>

            <div class="top-brand-subtitle">
                University System
            </div>

        </div>

    </a>


    <!-- =====================================================
         MAIN NAVIGATION
         ===================================================== -->

    <div class="top-nav-links">


        <!-- =================================================
             DASHBOARD
             ================================================= -->

        <a
            href="<?= htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8') ?>/dashboard.php"
            class="top-nav-link
            <?php echo ($current_page == 'dashboard') ? 'active' : ''; ?>"
        >

            <i class="bi bi-grid-1x2"></i>

            <span>
                Dashboard
            </span>

        </a>



        <!-- =================================================
             DEPARTMENTS
             ================================================= -->

        <a
            href="<?= htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8') ?>/dashboard.php?page=departments"
            class="top-nav-link
            <?php echo ($current_page == 'departments') ? 'active' : ''; ?>"
        >

            <i class="bi bi-building"></i>

            <span>
                Departments
            </span>

        </a>



        <!-- =================================================
             FACULTY DROPDOWN
             ================================================= -->

        <div class="top-nav-dropdown">

            <button
                type="button"
                id="facultyTopToggle"
                class="top-nav-link top-dropdown-toggle
                <?php

                if (
                    in_array(
                        $current_page,
                        [
                            'faculty',
                            'faculty_availability',
                            'faculty_subjects',
                            'add_faculty',
                            'edit_faculty',
                            'add_faculty_availability',
                            'edit_faculty_availability',
                            'add_faculty_subject',
                            'edit_faculty_subject'
                        ]
                    )
                ) {
                    echo 'active';
                }

                ?>"
            >

                <i class="bi bi-person-workspace"></i>

                <span>
                    Faculty
                </span>

                <i class="bi bi-chevron-down dropdown-arrow"></i>

            </button>


            <div
                class="top-dropdown-menu"
                id="facultyTopMenu"
            >

                <a
                    href="<?= htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8') ?>/dashboard.php?page=faculty"
                    class="top-dropdown-item"
                >

                    <i class="bi bi-people"></i>

                    <span>
                        Faculty List
                    </span>

                </a>


                <a
                    href="<?= htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8') ?>/dashboard.php?page=faculty_availability"
                    class="top-dropdown-item"
                >

                    <i class="bi bi-clock"></i>

                    <span>
                        Faculty Availability
                    </span>

                </a>


                <a
                    href="<?= htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8') ?>/dashboard.php?page=faculty_subjects"
                    class="top-dropdown-item"
                >

                    <i class="bi bi-link-45deg"></i>

                    <span>
                        Faculty Subject Mapping
                    </span>

                </a>

            </div>

        </div>



        <!-- =================================================
             SUBJECTS
             ================================================= -->

        <a
            href="<?= htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8') ?>/dashboard.php?page=subjects"
            class="top-nav-link
            <?php echo ($current_page == 'subjects') ? 'active' : ''; ?>"
        >

            <i class="bi bi-book"></i>

            <span>
                Subjects
            </span>

        </a>



        <!-- =================================================
             CLASSROOMS
             ================================================= -->

        <a
            href="<?= htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8') ?>/dashboard.php?page=classrooms"
            class="top-nav-link
            <?php echo ($current_page == 'classrooms') ? 'active' : ''; ?>"
        >

            <i class="bi bi-door-open"></i>

            <span>
                Classrooms
            </span>

        </a>



        <!-- =================================================
             LABORATORIES
             ================================================= -->

        <a
            href="<?= htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8') ?>/dashboard.php?page=laboratories"
            class="top-nav-link
            <?php echo ($current_page == 'laboratories') ? 'active' : ''; ?>"
        >

            <i class="bi bi-pc-display"></i>

            <span>
                Laboratories
            </span>

        </a>



        <!-- =================================================
             TIMETABLE DROPDOWN
             ================================================= -->

        <div class="top-nav-dropdown">

            <button
                type="button"
                id="timetableTopToggle"
                class="top-nav-link top-dropdown-toggle
                <?php

                if (
                    in_array(
                        $current_page,
                        [
                            'timetable_settings',
                            'view_timetable',
                            'generate_timetable',
                            'manual_timetable',
                            'manage_timetables',
                            'manage_generated_timetables'
                        ]
                    )
                ) {
                    echo 'active';
                }

                ?>"
            >

                <i class="bi bi-calendar3"></i>

                <span>
                    Timetable
                </span>

                <i class="bi bi-chevron-down dropdown-arrow"></i>

            </button>


            <div
                class="top-dropdown-menu timetable-dropdown"
                id="timetableTopMenu"
            >

                <a
                    href="<?= htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8') ?>/dashboard.php?page=timetable_settings"
                    class="top-dropdown-item"
                >

                    <i class="bi bi-sliders"></i>

                    <span>
                        Timetable Settings
                    </span>

                </a>


                <a
                    href="<?= htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8') ?>/dashboard.php?page=view_timetable"
                    class="top-dropdown-item"
                >

                    <i class="bi bi-calendar-week"></i>

                    <span>
                        View Timetable
                    </span>

                </a>


                <a
                    href="<?= htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8') ?>/dashboard.php?page=generate_timetable"
                    class="top-dropdown-item"
                >

                    <i class="bi bi-magic"></i>

                    <span>
                        Generate Timetable
                    </span>

                </a>


                <a
                    href="<?= htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8') ?>/dashboard.php?page=manual_timetable"
                    class="top-dropdown-item"
                >

                    <i class="bi bi-calendar2-plus"></i>

                    <span>
                        Manual Timetable
                    </span>

                </a>


                <a
                    href="<?= htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8') ?>/dashboard.php?page=manage_generated_timetables"
                    class="top-dropdown-item"
                >

                    <i class="bi bi-trash3"></i>

                    <span>
                        Manage / Delete Timetable
                    </span>

                </a>


            </div>

        </div>



        <!-- =================================================
             AI GENERATOR
             ================================================= -->

        <a
            href="<?= htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8') ?>/dashboard.php?page=generate_timetable"
            class="top-ai-link
            <?php echo ($current_page == 'generate_timetable') ? 'active' : ''; ?>"
        >

            <i class="bi bi-cpu"></i>

            <span>
                AI Generator
            </span>

            <span class="top-ai-badge">
                AI
            </span>

        </a>


        <!-- =================================================
             AI ASSISTANT
             ================================================= -->

        <a
            href="<?= htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8') ?>/dashboard.php?page=ai_assistant"
            class="top-ai-link
            <?php echo ($current_page == 'ai_assistant') ? 'active' : ''; ?>"
        >

            <i class="bi bi-stars"></i>

            <span>
                AI Assistant
            </span>

            <span class="top-ai-badge">
                AI
            </span>

        </a>



        <!-- =================================================
             PROXY
             ================================================= -->

        <a
            href="<?= htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8') ?>/dashboard.php?page=proxy"
            class="top-nav-link
            <?php echo ($current_page == 'proxy') ? 'active' : ''; ?>"
        >

            <i class="bi bi-arrow-repeat"></i>

            <span>
                Proxy
            </span>

        </a>



        <!-- =================================================
             REPORTS
             ================================================= -->

        <a
            href="<?= htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8') ?>/dashboard.php?page=reports"
            class="top-nav-link
            <?php echo ($current_page == 'reports') ? 'active' : ''; ?>"
        >

            <i class="bi bi-bar-chart"></i>

            <span>
                Reports
            </span>

        </a>


        <a
            href="<?= htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8') ?>/dashboard.php?page=syllabus_tracker"
            class="top-nav-link
            <?php echo ($current_page == 'syllabus_tracker') ? 'active' : ''; ?>"
        >

            <i class="bi bi-journal-check"></i>

            <span>
                Syllabus
            </span>

        </a>


    </div>


    <!-- =====================================================
         RIGHT SIDE
         ===================================================== -->

    <div class="top-navbar-right">


        <!-- =================================================
             NOTIFICATIONS
             ================================================= -->

        <div class="top-notification-wrap">

            <button
                type="button"
                class="top-icon-button top-notification-button"
                id="notificationTopToggle"
                title="Teacher Requests"
                aria-label="Teacher Requests"
            >

                <i class="bi bi-bell"></i>

                <?php if ($pendingTeacherRequests > 0): ?>
                    <span class="top-notification-badge">
                        <?php echo $pendingTeacherRequests > 99 ? '99+' : $pendingTeacherRequests; ?>
                    </span>
                <?php endif; ?>

            </button>


            <div
                class="top-notification-menu"
                id="notificationTopMenu"
            >

                <div class="top-notification-head">

                    <strong>
                        Teacher Requests
                    </strong>

                    <span>
                        <?php echo $pendingTeacherRequests; ?> pending
                    </span>

                </div>


                <?php if (!$recentTeacherRequests): ?>

                    <div class="top-notification-empty">
                        <div style="font-size:26px;margin-bottom:7px;">✓</div>
                        No pending teacher requests.
                    </div>

                <?php else: ?>

                    <?php foreach ($recentTeacherRequests as $request): ?>

                        <?php
                        $requestType = ucfirst(
                            str_replace(
                                '_',
                                ' ',
                                (string)$request['request_type']
                            )
                        );

                        $teacherName =
                            trim((string)($request['faculty_name'] ?? ''))
                            ?: 'Teacher';

                        $requestMessage =
                            trim((string)($request['message'] ?? ''));

                        if (mb_strlen($requestMessage) > 90) {
                            $requestMessage =
                                mb_substr($requestMessage, 0, 90) . '…';
                        }
                        ?>

                        <a
                            href="<?= htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8') ?>/admin_requests.php"
                            class="top-notification-item"
                        >

                            <div class="top-notification-title">

                                <span class="top-notification-teacher">
                                    <?php echo sidebarEscape($teacherName); ?>
                                </span>

                                <span class="top-notification-type">
                                    <?php echo sidebarEscape($requestType); ?>
                                </span>

                            </div>

                            <div class="top-notification-message">
                                <?php echo sidebarEscape($requestMessage); ?>
                            </div>

                            <div class="top-notification-date">
                                <?php echo sidebarEscape((string)$request['created_at']); ?>
                            </div>

                        </a>

                    <?php endforeach; ?>

                <?php endif; ?>


                <div class="top-notification-footer">

                    <a href="<?= htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8') ?>/admin_requests.php">
                        View all teacher requests
                    </a>

                </div>

            </div>

        </div>



        <!-- =================================================
             LOGGED-IN USER
             ================================================= -->

        <div class="top-admin-profile">

            <div class="top-admin-avatar">
                <?php echo sidebarEscape($sidebarAvatar); ?>
            </div>


            <div class="top-admin-info">

                <strong>
                    <?php echo sidebarEscape($sidebarUserName); ?>
                </strong>

                <span>
                    <?php echo sidebarEscape($sidebarDisplayRole); ?>
                </span>

            </div>


            <i class="bi bi-chevron-down top-profile-arrow"></i>

        </div>



        <!-- =================================================
             LOGOUT
             ================================================= -->

        <a
            href="<?= htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8') ?>/logout.php"
            class="top-logout"
            title="Logout"
        >

            <i class="bi bi-box-arrow-right"></i>

        </a>

    </div>

</nav>



<!-- =========================================================
     MOBILE MENU BUTTON
     ========================================================= -->

<button
    type="button"
    class="mobile-menu-button"
    id="mobileMenuButton"
    aria-label="Open navigation menu"
>

    <i class="bi bi-list"></i>

</button>



<!-- =========================================================
     NAVIGATION JAVASCRIPT
     ========================================================= -->

<script>

document.addEventListener("DOMContentLoaded", function () {

    /* =====================================================
       FACULTY DROPDOWN
       ===================================================== */

    const facultyToggle =
        document.getElementById("facultyTopToggle");

    const facultyMenu =
        document.getElementById("facultyTopMenu");

    if (facultyToggle && facultyMenu) {

        facultyToggle.addEventListener(
            "click",
            function (event) {

                event.stopPropagation();

                const isOpen =
                    facultyMenu.classList.contains("show");

                document
                    .querySelectorAll(".top-dropdown-menu")
                    .forEach(function (menu) {
                        menu.classList.remove("show");
                    });

                document
                    .querySelectorAll(".dropdown-arrow")
                    .forEach(function (arrow) {
                        arrow.classList.remove("rotate");
                    });

                document
                    .querySelectorAll(".top-notification-menu")
                    .forEach(function (menu) {
                        menu.classList.remove("show");
                    });

                if (!isOpen) {

                    facultyMenu.classList.add("show");

                    const arrow =
                        facultyToggle.querySelector(".dropdown-arrow");

                    if (arrow) {
                        arrow.classList.add("rotate");
                    }

                }

            }
        );

    }



    /* =====================================================
       TIMETABLE DROPDOWN
       ===================================================== */

    const timetableToggle =
        document.getElementById("timetableTopToggle");

    const timetableMenu =
        document.getElementById("timetableTopMenu");

    if (timetableToggle && timetableMenu) {

        timetableToggle.addEventListener(
            "click",
            function (event) {

                event.stopPropagation();

                const isOpen =
                    timetableMenu.classList.contains("show");

                document
                    .querySelectorAll(".top-dropdown-menu")
                    .forEach(function (menu) {
                        menu.classList.remove("show");
                    });

                document
                    .querySelectorAll(".dropdown-arrow")
                    .forEach(function (arrow) {
                        arrow.classList.remove("rotate");
                    });

                document
                    .querySelectorAll(".top-notification-menu")
                    .forEach(function (menu) {
                        menu.classList.remove("show");
                    });

                if (!isOpen) {

                    timetableMenu.classList.add("show");

                    const arrow =
                        timetableToggle.querySelector(".dropdown-arrow");

                    if (arrow) {
                        arrow.classList.add("rotate");
                    }

                }

            }
        );

    }



    /* =====================================================
       NOTIFICATION DROPDOWN
       ===================================================== */

    const notificationToggle =
        document.getElementById("notificationTopToggle");

    const notificationMenu =
        document.getElementById("notificationTopMenu");

    if (notificationToggle && notificationMenu) {

        notificationToggle.addEventListener(
            "click",
            function (event) {

                event.stopPropagation();

                const isOpen =
                    notificationMenu.classList.contains("show");

                document
                    .querySelectorAll(".top-dropdown-menu")
                    .forEach(function (menu) {
                        menu.classList.remove("show");
                    });

                document
                    .querySelectorAll(".dropdown-arrow")
                    .forEach(function (arrow) {
                        arrow.classList.remove("rotate");
                    });

                document
                    .querySelectorAll(".top-notification-menu")
                    .forEach(function (menu) {
                        menu.classList.remove("show");
                    });

                if (!isOpen) {
                    notificationMenu.classList.add("show");
                }

            }
        );

    }



    /* =====================================================
       CLOSE ALL MENUS WHEN CLICKING OUTSIDE
       ===================================================== */

    document.addEventListener(
        "click",
        function () {

            document
                .querySelectorAll(".top-dropdown-menu")
                .forEach(function (menu) {
                    menu.classList.remove("show");
                });

            document
                .querySelectorAll(".dropdown-arrow")
                .forEach(function (arrow) {
                    arrow.classList.remove("rotate");
                });

            document
                .querySelectorAll(".top-notification-menu")
                .forEach(function (menu) {
                    menu.classList.remove("show");
                });

        }
    );



    /* =====================================================
       STOP MENU CLICK PROPAGATION
       ===================================================== */

    document
        .querySelectorAll(".top-dropdown-menu, .top-notification-menu")
        .forEach(function (menu) {

            menu.addEventListener(
                "click",
                function (event) {
                    event.stopPropagation();
                }
            );

        });



    /* =====================================================
       MOBILE MENU
       ===================================================== */

    const mobileButton =
        document.getElementById("mobileMenuButton");

    const navLinks =
        document.querySelector(".top-nav-links");

    if (mobileButton && navLinks) {

        mobileButton.addEventListener(
            "click",
            function () {

                navLinks.classList.toggle(
                    "mobile-open"
                );

            }
        );

    }

});

</script>
