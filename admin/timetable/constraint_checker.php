<?php
/**
 * constraint_checker.php
 * Constraint validation helpers for the AI University Timetable Generator.
 * Works with the chromosome format used by genetic_algorithm.php.
 */

function timetable_occupied_slots(array $gene, array $lecture): array
{
    $start = (int)($gene['slot'] ?? 0);
    $duration = max(1, (int)($lecture['duration'] ?? 1));
    $slots = [];
    for ($i = 0; $i < $duration; $i++) {
        $slots[] = $start + $i;
    }
    return $slots;
}

function check_timetable_constraints(
    array $chromosome,
    array $lecturePool,
    int $workingDays,
    int $lecturesPerDay,
    array $resources = [],
    array $breakSlots = [],
    array $breakAfterSlots = []
): array {
    $errors = [];
    $warnings = [];
    $facultySlots = [];
    $resourceSlots = [];
    $subjectDays = [];
    $dayLoads = array_fill(0, max(1, $workingDays), 0);

    foreach ($chromosome as $i => $gene) {
        if (!isset($lecturePool[$i])) {
            continue;
        }

        $lecture = $lecturePool[$i];
        $subject = $lecture['subject_name'] ?? ('Subject #' . ($lecture['subject_id'] ?? ''));
        $type = $lecture['type'] ?? 'Theory';
        $day = (int)($gene['day_index'] ?? -1);
        $start = (int)($gene['slot'] ?? 0);
        $resourceId = $gene['resource_id'] ?? null;
        $duration = max(1, (int)($lecture['duration'] ?? 1));
        $occupied = timetable_occupied_slots($gene, $lecture);

        if ($day < 0 || $day >= $workingDays) {
            $errors[] = "$subject: invalid day selected.";
            continue;
        }

        foreach ($occupied as $slot) {
            if ($slot < 1 || $slot > $lecturesPerDay) {
                $errors[] = "$subject: invalid slot $slot.";
            }
            if (in_array($slot, $breakSlots, true)) {
                $errors[] = "$subject: slot $slot is a break.";
            }
        }

        // A practical must occupy two continuous slots and must not cross a break.
        if ($type === 'Practical') {
            if ($duration !== 2) {
                $errors[] = "$subject: practical duration must be 2 slots.";
            }
            if ($start + 1 > $lecturesPerDay) {
                $errors[] = "$subject: practical does not have two available slots.";
            }
            if (in_array($start, $breakAfterSlots, true)) {
                $errors[] = "$subject: practical crosses the break after slot $start.";
            }
        }

        foreach ($occupied as $slot) {
            $facultyKey = $day . ':' . $slot . ':' . (int)$lecture['faculty_id'];
            if (isset($facultySlots[$facultyKey])) {
                $errors[] = "$subject: faculty conflict on day $day, slot $slot.";
            }
            $facultySlots[$facultyKey] = true;

            if ($resourceId !== null) {
                $resourceKey = $day . ':' . $slot . ':' . $type . ':' . (int)$resourceId;
                if (isset($resourceSlots[$resourceKey])) {
                    $errors[] = "$subject: $type resource conflict on day $day, slot $slot.";
                }
                $resourceSlots[$resourceKey] = true;
            }
        }

        $subjectDayKey = $day . ':' . (int)$lecture['subject_id'];
        if (isset($subjectDays[$subjectDayKey])) {
            $warnings[] = "$subject: repeated on the same day.";
        }
        $subjectDays[$subjectDayKey] = true;

        $dayLoads[$day] += $duration;
    }

    // Check that every resource referenced by the chromosome exists in the supplied pool.
    foreach ($chromosome as $i => $gene) {
        if (!isset($lecturePool[$i]) || ($gene['resource_id'] ?? null) === null) {
            continue;
        }
        $lecture = $lecturePool[$i];
        $type = $lecture['type'] ?? 'Theory';
        $validIds = $resources[$type] ?? [];
        if (!in_array((int)$gene['resource_id'], array_map('intval', $validIds), true)) {
            $errors[] = ($lecture['subject_name'] ?? 'Subject') . ": invalid $type resource.";
        }
    }

    return [
        'valid' => empty($errors),
        'errors' => array_values(array_unique($errors)),
        'warnings' => array_values(array_unique($warnings)),
        'day_loads' => $dayLoads,
        'faculty_conflicts' => count(array_filter($errors, static fn($e) => stripos($e, 'faculty conflict') !== false)),
        'resource_conflicts' => count(array_filter($errors, static fn($e) => stripos($e, 'resource conflict') !== false)),
    ];
}
