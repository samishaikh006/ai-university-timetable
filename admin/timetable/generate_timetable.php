<?php
// Start the session before any HTML or other output.
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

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

$appBaseUrl = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/dashboard.php'), '/');
if ($appBaseUrl === '.') $appBaseUrl = '';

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

<div class="container-fluid py-4">

    <?php if (!empty($_SESSION['ga_error'])): ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <strong>Timetable generation failed:</strong>
            <?= h($_SESSION['ga_error']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
        <?php unset($_SESSION['ga_error']); ?>
    <?php endif; ?>
    <?php if (!empty($_SESSION['ga_success'])): ?>
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <?= h($_SESSION['ga_success']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
        <?php unset($_SESSION['ga_success']); ?>
    <?php endif; ?>

    <!-- HEADER -->
    <div class="card border-0 shadow-sm mb-4"
         style="border-radius:18px; overflow:hidden;">

        <div class="p-4 text-white"
             style="background:linear-gradient(135deg,#1769ff,#6d3df5);">

            <h2 class="mb-1">
                🤖 AI Timetable Generator
            </h2>

            <p class="mb-0">
                Generate an optimized university timetable using Genetic Algorithm.
            </p>

        </div>

    </div>


    <!-- FORM -->
    <form method="POST"
          action="<?= htmlspecialchars($appBaseUrl, ENT_QUOTES, 'UTF-8') ?>/admin/timetable/process_generate_ga_optimized.php"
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
             2. SEMESTER GROUP
        ====================================================== -->

        <div class="card border-0 shadow-sm mb-4">

            <div class="card-header bg-white">
                <h4 class="mb-0">2. Semester Selection</h4>
            </div>

            <div class="card-body">
                <label class="form-label fw-bold">Choose semester group</label>

                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="border rounded-3 p-3 w-100 h-100" style="cursor:pointer;">
                            <input type="radio" name="semester_group" value="odd"
                                   class="form-check-input" checked>
                            <span class="ms-2 fw-bold">Odd Semesters — 1, 3, 5</span>
                            <div class="small text-muted ms-4 mt-2">
                                FY Sem 1, SY Sem 3, TY Sem 5
                            </div>
                        </label>
                    </div>

                    <div class="col-md-4">
                        <label class="border rounded-3 p-3 w-100 h-100" style="cursor:pointer;">
                            <input type="radio" name="semester_group" value="even"
                                   class="form-check-input">
                            <span class="ms-2 fw-bold">Even Semesters — 2, 4, 6</span>
                            <div class="small text-muted ms-4 mt-2">
                                FY Sem 2, SY Sem 4, TY Sem 6
                            </div>
                        </label>
                    </div>

                    <div class="col-md-4">
                        <label class="border rounded-3 p-3 w-100 h-100" style="cursor:pointer;">
                            <input type="radio" name="semester_group" value="all"
                                   class="form-check-input">
                            <span class="ms-2 fw-bold">All Semesters — 1 to 6</span>
                            <div class="small text-muted ms-4 mt-2">
                                Generate all semester groups together
                            </div>
                        </label>
                    </div>
                </div>

                <div class="row g-3 mt-1">
                    <div class="col-md-6">
                        <label class="form-label fw-bold">Academic Year</label>
                        <input type="text" name="academic_year" class="form-control"
                               value="2026-2027" required>
                    </div>
                </div>

                <div class="alert alert-info mt-3 mb-0">
                    <strong>Note:</strong> Select Odd or Even to generate only that semester group
                    for the selected department(s). The generator will use the existing active
                    divisions and configured subject workloads.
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

                    <div class="row g-3">

                        <div class="col-md-6">

                            <label class="form-label fw-bold">
                                Schedule Date
                            </label>

                            <input
                                type="date"
                                name="target_date"
                                id="target_date"
                                class="form-control"
                                value="<?= date('Y-m-d') ?>"
                            >

                            <div class="small text-muted mt-1">
                                Select the actual date for one-day planning.
                                Approved teacher unavailability for this date
                                will be enforced.
                            </div>

                        </div>

                        <div class="col-md-6">

                            <label class="form-label fw-bold">
                                Selected Day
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
                    belonging to the selected department(s) and selected semester group.

                    <br><br>

                    Example:

                    <b>Computer Science + Information Technology</b>

                    will generate the timetable for all available divisions
                    across the selected Odd, Even, or All semester group.

                </div>


                <input
                    type="hidden"
                    name="generation_mode"
                    value="all"
                >

            </div>

        </div>


        <!-- =====================================================
             5. SCHEDULING STRATEGY
        ====================================================== -->

        <div class="card border-0 shadow-sm mb-4">

            <div class="card-header bg-white">
                <h4 class="mb-0">
                    5. Scheduling Strategy
                </h4>
            </div>

            <div class="card-body">

                <div class="row g-3">

                    <div class="col-md-6">
                        <label class="border rounded-3 p-4 w-100 h-100" style="cursor:pointer;">
                            <input
                                type="radio"
                                name="scheduling_strategy"
                                value="fixed_ai"
                                checked
                                class="form-check-input scheduling-strategy-radio"
                            >
                            <span class="ms-2 fw-bold">
                                🔒 Fixed Settings + AI
                            </span>

                            <div class="small text-muted ms-4 mt-2">
                                Use the fixed theory, practical, fixed classroom and fixed laboratory settings
                                configured for each subject/division. AI chooses the best days and time slots while
                                checking faculty, division, classroom and laboratory conflicts.
                            </div>

                            <div class="small mt-2 ms-4">
                                <b>Recommended workflow:</b> Your fixed settings are treated as hard constraints;
                                AI handles the distribution.
                            </div>
                        </label>
                    </div>

                    <div class="col-md-6">
                        <label class="border rounded-3 p-4 w-100 h-100" style="cursor:pointer;">
                            <input
                                type="radio"
                                name="scheduling_strategy"
                                value="ai_only"
                                class="form-check-input scheduling-strategy-radio"
                            >
                            <span class="ms-2 fw-bold">
                                🤖 AI Only
                            </span>

                            <div class="small text-muted ms-4 mt-2">
                                Let AI freely determine the subject workload distribution and resource allocation
                                from the available timetable configuration, while still preventing faculty,
                                division, classroom and laboratory conflicts.
                            </div>

                            <div class="small mt-2 ms-4">
                                <b>AI freedom:</b> day, slot, faculty candidate, classroom and laboratory selection.
                            </div>
                        </label>
                    </div>

                </div>

                <div class="alert alert-info mt-3 mb-0">
                    <b>How it works:</b>
                    <span id="strategyHelpText">
                        Fixed Settings + AI is selected. Fixed requirements remain mandatory; AI decides where
                        to place the sessions across the available timetable slots.
                    </span>
                </div>

                <input type="hidden" name="use_fixed_settings" id="use_fixed_settings" value="1">

            </div>

        </div>


        <!-- =====================================================
             6. TIMETABLE LAYOUT
        ====================================================== -->

        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header bg-white">
                <h4 class="mb-0">6. Timetable Layout</h4>
            </div>
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="border rounded-3 p-3 w-100 h-100" style="cursor:pointer;">
                            <input type="radio" name="compactness_mode" value="compact" checked class="form-check-input">
                            <span class="ms-2 fw-bold">📚 Compact Timetable (Recommended)</span>
                            <div class="small text-muted ms-4 mt-2">
                                Prefer consecutive lectures and minimize avoidable blank periods between classes.
                                All faculty, classroom, laboratory, practical-continuity and lunch-break rules remain enforced.
                            </div>
                        </label>
                    </div>
                    <div class="col-md-6">
                        <label class="border rounded-3 p-3 w-100 h-100" style="cursor:pointer;">
                            <input type="radio" name="compactness_mode" value="balanced" class="form-check-input">
                            <span class="ms-2 fw-bold">⚖️ Balanced Timetable</span>
                            <div class="small text-muted ms-4 mt-2">
                                Use the existing balanced placement behavior with fewer compactness-repair passes.
                                Some gaps may remain when resource constraints require them.
                            </div>
                        </label>
                    </div>
                </div>
                <div class="alert alert-info mt-3 mb-0">
                    <strong>Note:</strong> Compact mode minimizes internal gaps where a conflict-free arrangement exists.
                    It cannot guarantee a completely filled timetable if faculty, room, lab or workload constraints prevent it.
                </div>
            </div>
        </div>

        <!-- =====================================================
             7. GA SETTINGS
        ====================================================== -->

        <div class="card border-0 shadow-sm mb-4">

            <div class="card-header bg-white">

                <h4 class="mb-0">
                    7. Genetic Algorithm Settings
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

            <div>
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

                For one-day generation, approved teacher
                <strong>unavailability requests for the selected date</strong>
                are enforced automatically.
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


    /* ---------------------------------------------------------
       SHOW / HIDE DAY SELECT
    --------------------------------------------------------- */

    const targetDateInput =
        document.getElementById("target_date");

    const selectedDayInput =
        document.getElementById("selected_day");

    function syncSelectedDayFromDate() {

        if (!targetDateInput || !selectedDayInput) {
            return;
        }

        if (!targetDateInput.value) {
            return;
        }

        const date =
            new Date(
                targetDateInput.value + "T00:00:00"
            );

        if (Number.isNaN(date.getTime())) {
            return;
        }

        const dayNames = [
            "Sunday",
            "Monday",
            "Tuesday",
            "Wednesday",
            "Thursday",
            "Friday",
            "Saturday"
        ];

        const dayName =
            dayNames[date.getDay()];

        if (
            Array.from(
                selectedDayInput.options
            ).some(
                option => option.value === dayName
            )
        ) {
            selectedDayInput.value =
                dayName;
        }
    }

    function updateDayVisibility() {

        const selected =
            document.querySelector(
                'input[name="generation_period"]:checked'
            );

        if (selected && selected.value === "day") {

            daySelection.style.display = "block";

            if (targetDateInput) {
                targetDateInput.required = true;
            }

            syncSelectedDayFromDate();

        } else {

            daySelection.style.display = "none";

            if (targetDateInput) {
                targetDateInput.required = false;
            }

        }

    }


    periodRadios.forEach(function (radio) {

        radio.addEventListener(
            "change",
            updateDayVisibility
        );

    });

    if (targetDateInput) {

        targetDateInput.addEventListener(
            "change",
            syncSelectedDayFromDate
        );

    }


    updateDayVisibility();


    /* ---------------------------------------------------------
       SCHEDULING STRATEGY
    --------------------------------------------------------- */

    const strategyRadios =
        document.querySelectorAll(
            'input[name="scheduling_strategy"]'
        );

    const strategyHelpText =
        document.getElementById("strategyHelpText");

    const useFixedSettings =
        document.getElementById("use_fixed_settings");

    function updateSchedulingStrategy() {

        const selected = document.querySelector(
            'input[name="scheduling_strategy"]:checked'
        );

        if (!selected) return;

        if (selected.value === "ai_only") {
            useFixedSettings.value = "0";
            strategyHelpText.textContent =
                "AI Only is selected. AI can distribute sessions and choose resources freely, but hard conflict rules still apply.";
        } else {
            useFixedSettings.value = "1";
            strategyHelpText.textContent =
                "Fixed Settings + AI is selected. Fixed requirements remain mandatory; AI decides where to place the sessions across the available timetable slots.";
        }
    }

    strategyRadios.forEach(function (radio) {
        radio.addEventListener(
            "change",
            updateSchedulingStrategy
        );
    });

    updateSchedulingStrategy();


    /* ---------------------------------------------------------
       FORM VALIDATION
    --------------------------------------------------------- */

    form.addEventListener("submit", function (event) {

        const departments =
            document.querySelectorAll(
                'input[name="department_ids[]"]:checked'
            );

        const semesterGroup =
            document.querySelector('input[name="semester_group"]:checked');


        if (departments.length === 0) {

            event.preventDefault();

            alert(
                "Please select at least one department."
            );

            return;

        }


        if (!semesterGroup) {

            event.preventDefault();

            alert("Please select Odd, Even, or All Semesters.");

            return;

        }


        generateButton.disabled = true;

        generateButton.innerHTML =
            "⏳ Generating Timetable...";

    });

});

</script>