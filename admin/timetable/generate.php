<?php
/**
 * AI University Timetable System
 * Genetic Algorithm Generator
 *
 * Supports:
 * - One department
 * - Multiple departments
 * - Semester 1 to 6
 * - All semesters
 * - Whole week
 * - One day
 * - All divisions
 */

require_once __DIR__ . '/../../config/database.php';

function h($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/* ------------------------------------------------------------
   LOAD DEPARTMENTS
------------------------------------------------------------ */

$departments = [];

$result = mysqli_query(
    $conn,
    "SELECT department_id, department_name
     FROM departments
     WHERE status = 'Active' OR status IS NULL
     ORDER BY department_name"
);

while ($result && ($row = mysqli_fetch_assoc($result))) {
    $departments[] = $row;
}

/* ------------------------------------------------------------
   LOAD SEMESTERS
------------------------------------------------------------ */

$semesters = [];

$result = mysqli_query(
    $conn,
    "SELECT semester_id,
            department_id,
            semester_number,
            academic_year
     FROM semesters
     ORDER BY semester_number, department_id, semester_id"
);

while ($result && ($row = mysqli_fetch_assoc($result))) {
    $semesters[] = $row;
}

?>


<style>
/* Scoped visual design: affects only the AI Timetable Generator page */
.ga-generator-page {
    --ga-ink: #18243a;
    --ga-muted: #65748b;
    --ga-border: #e2e8f2;
    --ga-blue: #2563eb;
    --ga-violet: #6d3df5;
    color: var(--ga-ink);
    font-family: "Segoe UI", Inter, system-ui, -apple-system, Arial, sans-serif;
    font-size: 14px;
    line-height: 1.6;
    letter-spacing: normal;
    -webkit-font-smoothing: antialiased;
    text-rendering: optimizeLegibility;
}
.ga-generator-page,
.ga-generator-page * { box-sizing: border-box; }
.ga-generator-page .card {
    border: 1px solid rgba(221, 229, 241, .88) !important;
    border-radius: 15px !important;
    overflow: hidden;
    background: #fff;
    box-shadow: 0 3px 12px rgba(23, 43, 77, .045) !important;
}
.ga-generator-page .card-header {
    padding: 16px 20px !important;
    background: linear-gradient(180deg, #fff, #fbfcff) !important;
    border-bottom: 1px solid var(--ga-border) !important;
}
.ga-generator-page .card-header h4 {
    color: var(--ga-ink) !important;
    font-size: 18px !important;
    font-weight: 700 !important;
    line-height: 1.4 !important;
    letter-spacing: -.2px !important;
    margin: 0 !important;
}
.ga-generator-page .card-body { padding: 20px !important; }
.ga-generator-page > .card:first-child {
    border: 0 !important;
    border-radius: 18px !important;
    box-shadow: 0 8px 22px rgba(47, 77, 160, .13) !important;
}
.ga-generator-page .ga-hero {
    position: relative;
    overflow: hidden;
    padding: 25px 28px !important;
    background: linear-gradient(115deg, #1769ff 0%, #4d49f4 58%, #713cf6 100%) !important;
}
.ga-generator-page .ga-hero:after {
    content: "";
    position: absolute;
    width: 220px;
    height: 220px;
    right: -65px;
    top: -110px;
    border: 1px solid rgba(255,255,255,.18);
    border-radius: 50%;
    box-shadow: 0 0 0 24px rgba(255,255,255,.045), 0 0 0 48px rgba(255,255,255,.035);
    pointer-events: none;
}
.ga-generator-page .ga-page-title {
    position: relative;
    z-index: 1;
    font-size: 27px !important;
    font-weight: 750 !important;
    line-height: 1.3 !important;
    letter-spacing: -.45px !important;
    color: #fff !important;
}
.ga-generator-page .ga-page-subtitle {
    position: relative;
    z-index: 1;
    max-width: 760px;
    font-size: 14px !important;
    line-height: 1.65 !important;
    color: rgba(255,255,255,.94) !important;
}
.ga-generator-page .ga-hero-tag {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    margin-bottom: 10px;
    padding: 4px 9px;
    border: 1px solid rgba(255,255,255,.28);
    border-radius: 999px;
    background: rgba(255,255,255,.13);
    color: #fff;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: .7px;
    text-transform: uppercase;
}
.ga-generator-page .form-label {
    display: block;
    margin-bottom: 7px !important;
    color: #34435b !important;
    font-size: 13px !important;
    font-weight: 700 !important;
    line-height: 1.5 !important;
    letter-spacing: 0 !important;
}
.ga-generator-page .form-control,
.ga-generator-page .form-select {
    min-height: 43px;
    padding: 9px 12px !important;
    color: #26354d !important;
    background-color: #fff;
    border: 1px solid #d7e0ee !important;
    border-radius: 9px !important;
    font-family: inherit !important;
    font-size: 14px !important;
    font-weight: 400 !important;
    line-height: 1.45 !important;
    letter-spacing: 0 !important;
    box-shadow: none;
}
.ga-generator-page .form-control:focus,
.ga-generator-page .form-select:focus {
    border-color: #7796ff !important;
    box-shadow: 0 0 0 3px rgba(59, 109, 246, .12) !important;
}
.ga-generator-page .form-check-input {
    width: 16px;
    height: 16px;
    margin-top: .2em;
    flex: 0 0 auto;
    cursor: pointer;
    accent-color: var(--ga-blue);
}
.ga-generator-page .form-check-label,
.ga-generator-page label,
.ga-generator-page .border.rounded-3 span {
    color: #2f3e55;
    font-size: 13px !important;
    line-height: 1.55 !important;
    letter-spacing: 0 !important;
}
.ga-generator-page .small,
.ga-generator-page small,
.ga-generator-page .text-muted {
    color: var(--ga-muted) !important;
    font-size: 12px !important;
    line-height: 1.65 !important;
    letter-spacing: 0 !important;
}
.ga-generator-page .alert {
    padding: 15px 17px !important;
    border: 1px solid #d9e7fb !important;
    border-radius: 11px !important;
    font-size: 13px !important;
    line-height: 1.7 !important;
}
.ga-generator-page .alert-info { background: #f1f7ff !important; color: #28466f !important; }
.ga-generator-page .alert-light { background: #f8faff !important; }
.ga-generator-page .alert strong,
.ga-generator-page .alert b { font-size: 14px !important; }
.ga-generator-page .border.rounded-3 {
    border-color: #dce4ef !important;
    border-radius: 10px !important;
    transition: border-color .18s ease, background-color .18s ease, box-shadow .18s ease;
}
.ga-generator-page label.border.rounded-3 {
    display: block;
    cursor: pointer;
    background: #fff;
}
.ga-generator-page label.border.rounded-3:hover {
    border-color: #a7baff !important;
    background: #f8faff;
    box-shadow: 0 3px 10px rgba(59, 109, 246, .06);
}
.ga-generator-page label.border.rounded-3:has(input:checked) {
    border-color: #8ba5ff !important;
    background: #f5f7ff;
}
.ga-generator-page .btn {
    font-family: inherit !important;
    font-size: 14px !important;
    font-weight: 650 !important;
    letter-spacing: 0 !important;
    line-height: 1.45 !important;
    border-radius: 9px !important;
    padding: 10px 16px;
    transition: transform .15s ease, box-shadow .15s ease;
}
.ga-generator-page .btn-primary {
    border-color: #315ff4 !important;
    background: linear-gradient(110deg, #2563eb, #5b4af4) !important;
    box-shadow: 0 5px 12px rgba(49, 95, 244, .18);
}
.ga-generator-page .btn-primary:hover { transform: translateY(-1px); box-shadow: 0 7px 15px rgba(49, 95, 244, .23); }
.ga-generator-page .btn-lg { padding: 12px 20px !important; font-size: 14px !important; }
.ga-generator-page code { color: #5a32c7; font-size: .92em; }
.ga-generator-page .ga-process-steps {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    font-size: 13px !important;
    font-weight: 650;
    line-height: 1.8 !important;
    overflow-wrap: anywhere;
}
.ga-generator-page .ga-process-steps span {
    display: inline-block;
    padding: 5px 9px;
    border: 1px solid #e0e7f3;
    border-radius: 7px;
    background: #fff;
    color: #34435b;
}
.ga-generator-page .ga-workflow {
    margin: 0 0 20px;
    padding: 17px 19px;
    border: 1px solid #e1e8f4;
    border-radius: 14px;
    background: linear-gradient(135deg, #fff 0%, #f7f9ff 100%);
    box-shadow: 0 3px 12px rgba(23, 43, 77, .035);
}
.ga-generator-page .ga-workflow-heading {
    margin: 0 0 12px;
    color: #253550;
    font-size: 13px;
    font-weight: 750;
    letter-spacing: .3px;
    text-transform: uppercase;
}
.ga-generator-page .ga-workflow-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 10px;
}
.ga-generator-page .ga-workflow-step {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    min-width: 0;
    padding: 11px 12px;
    border: 1px solid #e5eaf4;
    border-radius: 10px;
    background: rgba(255,255,255,.9);
}
.ga-generator-page .ga-step-number {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex: 0 0 27px;
    width: 27px;
    height: 27px;
    border-radius: 8px;
    background: #eaf0ff;
    color: #315fe8;
    font-size: 12px;
    font-weight: 800;
}
.ga-generator-page .ga-step-title { display:block; color:#263650; font-size:13px; font-weight:700; line-height:1.4; }
.ga-generator-page .ga-step-copy { display:block; margin-top:3px; color:#697890; font-size:11px; line-height:1.45; }
@media (max-width: 991.98px) {
    .ga-generator-page .ga-workflow-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (max-width: 767.98px) {
    .ga-generator-page { font-size: 14px; }
    .ga-generator-page .card-header { padding: 13px 15px !important; }
    .ga-generator-page .card-header h4 { font-size: 17px !important; }
    .ga-generator-page .card-body { padding: 15px !important; }
    .ga-generator-page .ga-hero { padding: 21px 18px !important; }
    .ga-generator-page .ga-page-title { font-size: 23px !important; }
    .ga-generator-page .ga-page-subtitle { font-size: 13px !important; }
    .ga-generator-page .ga-workflow { padding: 14px; }
    .ga-generator-page .ga-workflow-grid { grid-template-columns: 1fr; }
    .ga-generator-page .btn-lg { padding: 10px 14px !important; font-size: 14px !important; }
}
</style>

<div class="container-fluid py-4 ga-generator-page">

    <!-- HEADER -->
    <div class="card border-0 shadow-sm mb-4"
         style="border-radius:18px; overflow:hidden;">

        <div class="p-4 text-white ga-hero"
             style="background:linear-gradient(135deg,#1769ff,#6d3df5);">

            <div class="ga-hero-tag">AI-powered scheduling · Genetic Algorithm</div>
            <h2 class="mb-1 ga-page-title">
                🤖 AI Timetable Generator
            </h2>

            <p class="mb-0 ga-page-subtitle">
                Generate an optimized university timetable using Genetic Algorithm.
            </p>

        </div>

    </div>

    <!-- QUICK WORKFLOW GUIDE FOR EXAMINER / USERS -->
    <section class="ga-workflow" aria-label="How timetable generation works">
        <h3 class="ga-workflow-heading">How the generator works</h3>
        <div class="ga-workflow-grid">
            <div class="ga-workflow-step">
                <span class="ga-step-number">01</span>
                <div><span class="ga-step-title">Configure inputs</span><span class="ga-step-copy">Choose departments, semester and academic year.</span></div>
            </div>
            <div class="ga-workflow-step">
                <span class="ga-step-number">02</span>
                <div><span class="ga-step-title">Set constraints</span><span class="ga-step-copy">Select days, scheduling mode and GA settings.</span></div>
            </div>
            <div class="ga-workflow-step">
                <span class="ga-step-number">03</span>
                <div><span class="ga-step-title">Optimize timetable</span><span class="ga-step-copy">GA evaluates fitness and improves candidate schedules.</span></div>
            </div>
            <div class="ga-workflow-step">
                <span class="ga-step-number">04</span>
                <div><span class="ga-step-title">Review result</span><span class="ga-step-copy">Check generated timetable and resource conflicts.</span></div>
            </div>
        </div>
    </section>

    <!-- FORM -->
    <form method="POST"
          action="/university_timetable/admin/timetable/process_generate_ga_optimized.php"
          id="gaGeneratorForm">


        <!-- =====================================================
             1. DEPARTMENT SELECTION
        ====================================================== -->

        <div class="card border-0 shadow-sm mb-4">

            <div class="card-header bg-white">
                <h4 class="mb-0">
                    1. Department Selection
                </h4>
            </div>

            <div class="card-body">

                <label class="form-label fw-bold">
                    Department(s)
                </label>

                <div class="row g-2">

                    <?php foreach ($departments as $department): ?>

                        <div class="col-md-3">

                            <label class="border rounded-3 p-3 w-100"
                                   style="cursor:pointer;">

                                <input
                                    type="checkbox"
                                    name="department_ids[]"
                                    value="<?= (int)$department['department_id'] ?>"
                                    class="form-check-input department-checkbox"
                                >

                                <span class="ms-2">
                                    <?= h($department['department_name']) ?>
                                </span>

                            </label>

                        </div>

                    <?php endforeach; ?>

                </div>

                <div class="small text-muted mt-2">
                    Select one department or multiple departments.
                    You can select Computer Science + Information Technology together.
                </div>

            </div>

        </div>


        <!-- =====================================================
             2. SEMESTER
        ====================================================== -->

        <div class="card border-0 shadow-sm mb-4">

            <div class="card-header bg-white">
                <h4 class="mb-0">
                    2. Semester
                </h4>
            </div>

            <div class="card-body">

                <div class="row g-3">

                    <div class="col-md-6">
                        <label class="form-label fw-bold">Generation Mode</label>
                        <div class="d-flex flex-wrap gap-3 border rounded-3 p-3">
                            <label class="form-check-label">
                                <input type="radio" name="generation_mode" value="combined"
                                       id="modeCombined" class="form-check-input" checked>
                                <span class="ms-1 fw-semibold">Combined (Odd / Even / All)</span>
                            </label>
                            <label class="form-check-label">
                                <input type="radio" name="generation_mode" value="separate"
                                       id="modeSeparate" class="form-check-input">
                                <span class="ms-1 fw-semibold">Separate (One Semester)</span>
                            </label>
                        </div>
                        <div class="small text-muted mt-2">
                            Combined mode generates semesters together: Odd 1, 3, 5 or Even 2, 4, 6.
                        </div>
                    </div>

                    <div class="col-md-6" id="semesterGroupWrap">
                        <label class="form-label fw-bold">Semester Group</label>
                        <select name="semester_group" id="semester_group" class="form-select">
                            <option value="odd" selected>Odd — Semesters 1, 3, 5 (FY + SY + TY)</option>
                            <option value="even">Even — Semesters 2, 4, 6 (FY + SY + TY)</option>
                            <option value="all">All Semesters — 1 to 6</option>
                        </select>
                    </div>

                    <div class="col-md-6" id="singleSemesterWrap" style="display:none;">
                        <label class="form-label fw-bold">Select One Semester</label>
                        <select name="semester_number" id="semester_number" class="form-select" disabled>
                            <option value="">-- Select Semester --</option>
                            <option value="1">Semester 1 — FY</option>
                            <option value="2">Semester 2 — FY</option>
                            <option value="3">Semester 3 — SY</option>
                            <option value="4">Semester 4 — SY</option>
                            <option value="5">Semester 5 — TY</option>
                            <option value="6">Semester 6 — TY</option>
                        </select>
                    </div>

                    <div class="col-md-6">

                        <label class="form-label fw-bold">
                            Academic Year
                        </label>

                        <input
                            type="text"
                            name="academic_year"
                            class="form-control"
                            value="2026-2027"
                            required
                        >

                    </div>

                </div>

            </div>

        </div>


        <!-- =====================================================
             3. GENERATION PERIOD
        ====================================================== -->

        <div class="card border-0 shadow-sm mb-4">

            <div class="card-header bg-white">
                <h4 class="mb-0">
                    3. Generation Period
                </h4>
            </div>

            <div class="card-body">

                <div class="row g-3">

                    <!-- WHOLE WEEK -->

                    <div class="col-md-6">

                        <label
                            class="border rounded-3 p-4 w-100"
                            style="cursor:pointer;"
                        >

                            <input
                                type="radio"
                                name="generation_period"
                                value="week"
                                checked
                                class="form-check-input"
                            >

                            <span class="ms-2 fw-bold">
                                📅 Whole Week
                            </span>

                            <div class="small text-muted ms-4 mt-1">
                                Generate timetable from Monday to Saturday.
                            </div>

                        </label>

                    </div>


                    <!-- ONE DAY -->

                    <div class="col-md-6">

                        <label
                            class="border rounded-3 p-4 w-100"
                            style="cursor:pointer;"
                        >

                            <input
                                type="radio"
                                name="generation_period"
                                value="day"
                                class="form-check-input"
                            >

                            <span class="ms-2 fw-bold">
                                📆 One Day
                            </span>

                            <div class="small text-muted ms-4 mt-1">
                                Generate or regenerate only one selected day.
                            </div>

                        </label>

                    </div>

                </div>


                <!-- DAY SELECT -->

                <div
                    id="daySelection"
                    class="mt-3"
                    style="display:none;"
                >

                    <label class="form-label fw-bold">
                        Select Day
                    </label>

                    <select
                        name="selected_day"
                        id="selected_day"
                        class="form-select"
                    >

                        <option value="Monday">
                            Monday
                        </option>

                        <option value="Tuesday">
                            Tuesday
                        </option>

                        <option value="Wednesday">
                            Wednesday
                        </option>

                        <option value="Thursday">
                            Thursday
                        </option>

                        <option value="Friday">
                            Friday
                        </option>

                        <option value="Saturday">
                            Saturday
                        </option>

                    </select>

                </div>

            </div>

        </div>


        <!-- =====================================================
             4. GENERATION SCOPE
        ====================================================== -->

        <div class="card border-0 shadow-sm mb-4">

            <div class="card-header bg-white">

                <h4 class="mb-0">
                    4. Generation Scope
                </h4>

            </div>

            <div class="card-body">

                <div class="alert alert-info">

                    <b>Automatic Division Selection</b>

                    <br>

                    The system will automatically find all active divisions
                    belonging to the selected department(s) and semester.

                    <br><br>

                    Example:

                    <b>Computer Science + Information Technology</b>

                    will generate the timetable for all available divisions
                    in the selected semester.

                </div>


                <div class="small text-muted">
                    Select the semester group above. Combined mode uses <code>semester_group</code>;
                    Separate mode uses <code>semester_number</code>.
                </div>

            </div>

        </div>


        <!-- =====================================================
             5. SCHEDULING STRATEGY
        ====================================================== -->
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header bg-white">
                <h4 class="mb-0">5. Scheduling Strategy</h4>
            </div>
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="border rounded-3 p-4 w-100 h-100" style="cursor:pointer;">
                            <input type="radio" name="scheduling_strategy"
                                   value="fixed_ai" checked class="form-check-input">
                            <span class="ms-2 fw-bold">🔒 Fixed Settings + AI</span>
                            <div class="small text-muted ms-4 mt-2">
                                Respect subject/division fixed theory, practical and fixed-lab
                                settings. AI chooses suitable days, slots and resources.
                            </div>
                        </label>
                    </div>

                    <div class="col-md-6">
                        <label class="border rounded-3 p-4 w-100 h-100" style="cursor:pointer;">
                            <input type="radio" name="scheduling_strategy"
                                   value="ai_only" class="form-check-input">
                            <span class="ms-2 fw-bold">🤖 AI Only</span>
                            <div class="small text-muted ms-4 mt-2">
                                Let AI determine the scheduling workload and resource allocation
                                instead of using fixed subject/division overrides.
                            </div>
                        </label>
                    </div>
                </div>

                <div class="alert alert-info mt-3 mb-0">
                    <strong>How it works:</strong>
                    Fixed Settings + AI respects your configured subject/division rules.
                    AI Only gives the generator more freedom while conflict checking remains active.
                </div>
            </div>
        </div>

        <!-- =====================================================
             6. GA SETTINGS
        ====================================================== -->

        <div class="card border-0 shadow-sm mb-4">

            <div class="card-header bg-white">

                <h4 class="mb-0">
                    6. Genetic Algorithm Settings
                </h4>

            </div>

            <div class="card-body">

                <div class="row g-3">

                    <div class="col-md-3">

                        <label class="form-label">
                            Population Size
                        </label>

                        <input
                            type="number"
                            name="population_size"
                            class="form-control"
                            value="30"
                            min="20"
                            max="80"
                        >

                    </div>


                    <div class="col-md-3">

                        <label class="form-label">
                            Generations
                        </label>

                        <input
                            type="number"
                            name="generations"
                            class="form-control"
                            value="60"
                            min="20"
                            max="150"
                        >

                    </div>


                    <div class="col-md-3">

                        <label class="form-label">
                            Mutation Rate
                        </label>

                        <input
                            type="number"
                            name="mutation_rate"
                            class="form-control"
                            value="0.12"
                            min="0"
                            max="1"
                            step="0.01"
                        >

                    </div>


                    <div class="col-md-3">

                        <label class="form-label">
                            Crossover Rate
                        </label>

                        <input
                            type="number"
                            name="crossover_rate"
                            class="form-control"
                            value="0.85"
                            min="0"
                            max="1"
                            step="0.01"
                        >

                    </div>

                </div>

            </div>

        </div>


        <!-- =====================================================
             INFORMATION
        ====================================================== -->

        <div class="alert alert-light border">

            <h5 class="fw-bold">
                🧬 Genetic Algorithm Process
            </h5>

            <div class="ga-process-steps">
                Population →
                Fitness Evaluation →
                Selection →
                Crossover →
                Mutation →
                Repair →
                Elitism →
                Best Timetable
            </div>

            <hr>

            <small>
                The generator considers faculty conflicts,
                classroom conflicts, laboratory conflicts,
                faculty availability and practical continuity.
            </small>

        </div>


        <!-- =====================================================
             BUTTON
        ====================================================== -->

        <div class="d-flex gap-2 mb-5">

            <button
                type="submit"
                class="btn btn-primary btn-lg px-4"
                id="generateButton"
            >
                🧬 Generate Timetable
            </button>

            <button
                type="reset"
                class="btn btn-outline-secondary btn-lg"
            >
                Reset
            </button>

        </div>

    </form>

</div>


<script>

document.addEventListener("DOMContentLoaded", function () {

    const daySelection =
        document.getElementById("daySelection");

    const periodRadios =
        document.querySelectorAll(
            'input[name="generation_period"]'
        );

    const form =
        document.getElementById("gaGeneratorForm");

    const generateButton =
        document.getElementById("generateButton");

    const semesterGroupWrap = document.getElementById("semesterGroupWrap");
    const singleSemesterWrap = document.getElementById("singleSemesterWrap");
    const semesterGroup = document.getElementById("semester_group");
    const semesterNumberSelect = document.getElementById("semester_number");
    const modeRadios = document.querySelectorAll('input[name="generation_mode"]');

    function updateSemesterMode() {
        const selectedMode = document.querySelector('input[name="generation_mode"]:checked');
        const combined = !selectedMode || selectedMode.value === "combined";
        semesterGroupWrap.style.display = combined ? "block" : "none";
        singleSemesterWrap.style.display = combined ? "none" : "block";
        semesterGroup.disabled = !combined;
        semesterNumberSelect.disabled = combined;
        semesterNumberSelect.required = !combined;
        if (combined) {
            semesterNumberSelect.value = "";
        }
    }

    modeRadios.forEach(function (radio) {
        radio.addEventListener("change", updateSemesterMode);
    });
    updateSemesterMode();


    /* ---------------------------------------------------------
       SHOW / HIDE DAY SELECT
    --------------------------------------------------------- */

    function updateDayVisibility() {

        const selected =
            document.querySelector(
                'input[name="generation_period"]:checked'
            );

        if (selected && selected.value === "day") {

            daySelection.style.display = "block";

        } else {

            daySelection.style.display = "none";

        }

    }


    periodRadios.forEach(function (radio) {

        radio.addEventListener(
            "change",
            updateDayVisibility
        );

    });


    updateDayVisibility();


    /* ---------------------------------------------------------
       FORM VALIDATION
    --------------------------------------------------------- */

    form.addEventListener("submit", function (event) {

        const departments =
            document.querySelectorAll(
                'input[name="department_ids[]"]:checked'
            );

        const selectedMode = document.querySelector('input[name="generation_mode"]:checked');
        const combinedMode = !selectedMode || selectedMode.value === "combined";
        const semester = combinedMode
            ? document.getElementById("semester_group").value
            : document.getElementById("semester_number").value;


        if (departments.length === 0) {

            event.preventDefault();

            alert(
                "Please select at least one department."
            );

            return;

        }


        if (semester === "") {

            event.preventDefault();

            alert(
                combinedMode
                    ? "Please select Odd, Even, or All Semesters."
                    : "Please select one semester."
            );

            return;

        }


        generateButton.disabled = true;

        generateButton.innerHTML =
            "⏳ Generating Timetable...";

    });

});

</script>