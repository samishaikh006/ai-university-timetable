<?php
/**
 * AI University Timetable Generator
 * Genetic Algorithm Engine
 *
 * This file contains ONLY the scheduling algorithm.
 * It does not directly access MySQL.
 *
 * Chromosome:
 * [
 *   [
 *     'lecture_id' => int,
 *     'subject_id' => int,
 *     'faculty_id' => int,
 *     'type' => 'Theory'|'Practical',
 *     'duration' => 1|2,
 *     'day' => int,
 *     'slot' => int,
 *     'resource_id' => int|null,
 *     'resource_type' => 'classroom'|'laboratory'
 *   ],
 *   ...
 * ]
 */

class TimetableGA
{
    private array $lectures;
    private array $days;
    private array $slots;
    private array $classrooms;
    private array $laboratories;
    private array $availability;

    private int $populationSize;
    private int $generations;
    private float $mutationRate;
    private float $crossoverRate;
    private int $eliteCount;

    public function __construct(
        array $lectures,
        array $days,
        array $slots,
        array $classrooms,
        array $laboratories = [],
        array $availability = [],
        array $options = []
    ) {
        $this->lectures = array_values($lectures);
        $this->days = array_values($days);
        $this->slots = array_values($slots);
        $this->classrooms = array_values($classrooms);
        $this->laboratories = array_values($laboratories);
        $this->availability = $availability;

        $this->populationSize = max(10, (int)($options['population_size'] ?? 60));
        $this->generations = max(10, (int)($options['generations'] ?? 100));
        $this->mutationRate = min(1, max(0, (float)($options['mutation_rate'] ?? 0.08)));
        $this->crossoverRate = min(1, max(0, (float)($options['crossover_rate'] ?? 0.85)));
        $this->eliteCount = min(
            max(1, (int)($options['elite_count'] ?? 4)),
            $this->populationSize - 1
        );
    }

    public function generate(): array
    {
        if (empty($this->lectures)) {
            return [
                'success' => false,
                'message' => 'No lecture sessions were supplied to the Genetic Algorithm.',
                'timetable' => [],
                'fitness' => 0,
                'hard_conflicts' => 0,
                'soft_penalty' => 0,
                'generation' => 0
            ];
        }

        if (empty($this->days) || empty($this->slots)) {
            return [
                'success' => false,
                'message' => 'No working days or lecture slots are configured.',
                'timetable' => [],
                'fitness' => 0,
                'hard_conflicts' => 0,
                'soft_penalty' => 0,
                'generation' => 0
            ];
        }

        if (empty($this->classrooms) && empty($this->laboratories)) {
            return [
                'success' => false,
                'message' => 'No classrooms or laboratories are available.',
                'timetable' => [],
                'fitness' => 0,
                'hard_conflicts' => 0,
                'soft_penalty' => 0,
                'generation' => 0
            ];
        }

        $population = [];

        for ($i = 0; $i < $this->populationSize; $i++) {
            $chromosome = $this->randomChromosome();
            $chromosome = $this->repair($chromosome);
            $population[] = $chromosome;
        }

        $best = null;
        $bestScore = PHP_INT_MIN;
        $bestDetails = null;

        for ($generation = 1; $generation <= $this->generations; $generation++) {
            $scored = [];

            foreach ($population as $chromosome) {
                $details = $this->fitness($chromosome);

                $scored[] = [
                    'chromosome' => $chromosome,
                    'score' => $details['fitness'],
                    'details' => $details
                ];

                if ($details['fitness'] > $bestScore) {
                    $bestScore = $details['fitness'];
                    $best = $chromosome;
                    $bestDetails = $details;
                }
            }

            usort($scored, function ($a, $b) {
                return $b['score'] <=> $a['score'];
            });

            // A zero-hard-conflict solution is our preferred stopping point.
            if (
                $scored[0]['details']['hard_conflicts'] === 0 &&
                $generation >= 10
            ) {
                $best = $scored[0]['chromosome'];
                $bestDetails = $scored[0]['details'];
                break;
            }

            $nextPopulation = [];

            // Elitism
            for ($i = 0; $i < $this->eliteCount; $i++) {
                $nextPopulation[] = $scored[$i]['chromosome'];
            }

            while (count($nextPopulation) < $this->populationSize) {
                $parentA = $this->tournamentSelect($scored);
                $parentB = $this->tournamentSelect($scored);

                if ($this->randomFloat() <= $this->crossoverRate) {
                    [$childA, $childB] = $this->crossover($parentA, $parentB);
                } else {
                    $childA = $parentA;
                    $childB = $parentB;
                }

                $childA = $this->mutate($childA);
                $childB = $this->mutate($childB);

                // Repair is important for timetable constraints.
                $childA = $this->repair($childA);
                $childB = $this->repair($childB);

                $nextPopulation[] = $childA;

                if (count($nextPopulation) < $this->populationSize) {
                    $nextPopulation[] = $childB;
                }
            }

            $population = $nextPopulation;
        }

        if ($best === null || $bestDetails === null) {
            return [
                'success' => false,
                'message' => 'Genetic Algorithm could not create a timetable.',
                'timetable' => [],
                'fitness' => 0,
                'hard_conflicts' => 0,
                'soft_penalty' => 0,
                'generation' => $this->generations
            ];
        }

        return [
            'success' => ($bestDetails['hard_conflicts'] === 0),
            'message' => $bestDetails['hard_conflicts'] === 0
                ? 'Timetable generated successfully using Genetic Algorithm.'
                : 'A timetable was generated, but some hard conflicts remain. Review the result.',
            'timetable' => $best,
            'fitness' => $bestDetails['fitness'],
            'hard_conflicts' => $bestDetails['hard_conflicts'],
            'soft_penalty' => $bestDetails['soft_penalty'],
            'details' => $bestDetails,
            'generation' => $this->generations
        ];
    }

    private function randomChromosome(): array
    {
        $chromosome = [];

        foreach ($this->lectures as $lecture) {
            $duration = max(1, (int)($lecture['duration'] ?? 1));

            $possibleSlots = [];
            foreach ($this->slots as $slot) {
                $slotIndex = $this->slotIndex($slot);

                if ($duration === 1) {
                    $possibleSlots[] = $slot;
                    continue;
                }

                // Practical sessions need consecutive slots.
                $nextSlot = $this->findSlotByIndex($slotIndex + 1);

                if ($nextSlot !== null) {
                    $possibleSlots[] = $slot;
                }
            }

            if (empty($possibleSlots)) {
                $possibleSlots = [$this->slots[0]];
            }

            $day = $this->randomChoice($this->days);
            $slot = $this->randomChoice($possibleSlots);

            $resource = $this->randomResource(
                (($lecture['type'] ?? 'Theory') === 'Practical')
                    ? 'laboratory'
                    : 'classroom'
            );

            $chromosome[] = array_merge($lecture, [
                'day' => $day,
                'slot' => $slot,
                'resource_id' => $resource['id'] ?? null,
                'resource_type' => $resource['type'] ?? null
            ]);
        }

        return $chromosome;
    }

    private function fitness(array $chromosome): array
    {
        $hard = 0;
        $soft = 0;

        $occupied = [];
        $subjectDayCount = [];
        $facultyDayCount = [];

        foreach ($chromosome as $index => $gene) {
            $duration = max(1, (int)($gene['duration'] ?? 1));
            $day = $gene['day'];
            $slotIndex = $this->slotIndex($gene['slot']);

            $subjectId = (int)($gene['subject_id'] ?? 0);
            $facultyId = (int)($gene['faculty_id'] ?? 0);
            $resourceId = (int)($gene['resource_id'] ?? 0);
            $resourceType = $gene['resource_type'] ?? '';

            // Student/division/group conflict.
            $groupKey = $this->groupKey($gene);

            for ($offset = 0; $offset < $duration; $offset++) {
                $currentSlot = $this->findSlotByIndex($slotIndex + $offset);

                if ($currentSlot === null) {
                    $hard += 1;
                    continue;
                }

                $timeKey = $this->timeKey($day, $currentSlot);

                if ($facultyId > 0) {
                    $key = "faculty:$facultyId:$timeKey";
                    if (isset($occupied[$key])) {
                        $hard += 1;
                    }
                    $occupied[$key] = true;
                }

                if ($groupKey !== '') {
                    $key = "group:$groupKey:$timeKey";
                    if (isset($occupied[$key])) {
                        $hard += 1;
                    }
                    $occupied[$key] = true;
                }

                if ($resourceId > 0 && $resourceType !== '') {
                    $key = "$resourceType:$resourceId:$timeKey";
                    if (isset($occupied[$key])) {
                        $hard += 1;
                    }
                    $occupied[$key] = true;
                }

                // Faculty availability.
                if (
                    $facultyId > 0 &&
                    !$this->isFacultyAvailable($facultyId, $day, $currentSlot)
                ) {
                    $hard += 1;
                }
            }

            $dayKey = (string)$day;

            if ($subjectId > 0) {
                $subjectDayCount[$subjectId][$dayKey] =
                    ($subjectDayCount[$subjectId][$dayKey] ?? 0) + 1;
            }

            if ($facultyId > 0) {
                $facultyDayCount[$facultyId][$dayKey] =
                    ($facultyDayCount[$facultyId][$dayKey] ?? 0) + 1;
            }

            // Penalize very late concentration / repeated same-day scheduling.
            if ($subjectDayCount[$subjectId][$dayKey] > 2) {
                $soft += 4;
            }

            if ($facultyDayCount[$facultyId][$dayKey] > 3) {
                $soft += 3;
            }

            // Soft penalty for a session at the same slot/day as another
            // session of the same subject.
            for ($j = 0; $j < $index; $j++) {
                $other = $chromosome[$j];

                if (
                    (int)($other['subject_id'] ?? 0) === $subjectId &&
                    (string)$other['day'] === (string)$day &&
                    $this->slotIndex($other['slot']) === $slotIndex
                ) {
                    $soft += 8;
                }
            }
        }

        // Heavy hard-constraint penalty.
        $fitness = 100000 - ($hard * 1000) - $soft;

        return [
            'fitness' => $fitness,
            'hard_conflicts' => $hard,
            'soft_penalty' => $soft
        ];
    }

    private function repair(array $chromosome): array
    {
        /*
         * Repair pass:
         * Try to move conflicting genes to another day/slot/resource.
         * This is intentionally separate from mutation.
         */
        $repaired = [];

        foreach ($chromosome as $gene) {
            $bestGene = $gene;
            $bestLocalPenalty = PHP_INT_MAX;

            $candidateDays = $this->shuffled($this->days);
            $candidateSlots = $this->shuffled($this->slots);

            foreach ($candidateDays as $day) {
                foreach ($candidateSlots as $slot) {
                    $duration = max(1, (int)($gene['duration'] ?? 1));
                    $slotIndex = $this->slotIndex($slot);

                    if ($duration > 1 && $this->findSlotByIndex($slotIndex + 1) === null) {
                        continue;
                    }

                    $resources = $this->resourcesForType(
                        (($gene['type'] ?? 'Theory') === 'Practical')
                            ? 'laboratory'
                            : 'classroom'
                    );

                    if (empty($resources)) {
                        $resources = [[
                            'id' => null,
                            'type' => null
                        ]];
                    }

                    foreach ($resources as $resource) {
                        $candidate = array_merge($gene, [
                            'day' => $day,
                            'slot' => $slot,
                            'resource_id' => $resource['id'] ?? null,
                            'resource_type' => $resource['type'] ?? null
                        ]);

                        $test = $repaired;
                        $test[] = $candidate;

                        $details = $this->fitness($test);
                        $penalty = ($details['hard_conflicts'] * 10000)
                            + $details['soft_penalty'];

                        if ($penalty < $bestLocalPenalty) {
                            $bestLocalPenalty = $penalty;
                            $bestGene = $candidate;
                        }

                        if ($details['hard_conflicts'] === 0) {
                            break 3;
                        }
                    }
                }
            }

            $repaired[] = $bestGene;
        }

        return $repaired;
    }

    private function tournamentSelect(array $scored): array
    {
        $sampleSize = min(3, count($scored));
        $candidates = [];

        for ($i = 0; $i < $sampleSize; $i++) {
            $candidates[] = $scored[array_rand($scored)];
        }

        usort($candidates, function ($a, $b) {
            return $b['score'] <=> $a['score'];
        });

        return $candidates[0]['chromosome'];
    }

    private function crossover(array $a, array $b): array
    {
        $length = min(count($a), count($b));

        if ($length < 2) {
            return [$a, $b];
        }

        $point = random_int(1, $length - 1);

        $childA = array_merge(
            array_slice($a, 0, $point),
            array_slice($b, $point)
        );

        $childB = array_merge(
            array_slice($b, 0, $point),
            array_slice($a, $point)
        );

        return [$childA, $childB];
    }

    private function mutate(array $chromosome): array
    {
        foreach ($chromosome as $i => $gene) {
            if ($this->randomFloat() > $this->mutationRate) {
                continue;
            }

            $duration = max(1, (int)($gene['duration'] ?? 1));

            $day = $this->randomChoice($this->days);

            $validSlots = [];
            foreach ($this->slots as $slot) {
                $slotIndex = $this->slotIndex($slot);

                if (
                    $duration === 1 ||
                    $this->findSlotByIndex($slotIndex + 1) !== null
                ) {
                    $validSlots[] = $slot;
                }
            }

            if (empty($validSlots)) {
                $validSlots = [$this->slots[0]];
            }

            $slot = $this->randomChoice($validSlots);

            $resourceType =
                (($gene['type'] ?? 'Theory') === 'Practical')
                    ? 'laboratory'
                    : 'classroom';

            $resource = $this->randomResource($resourceType);

            $chromosome[$i]['day'] = $day;
            $chromosome[$i]['slot'] = $slot;
            $chromosome[$i]['resource_id'] = $resource['id'] ?? null;
            $chromosome[$i]['resource_type'] = $resource['type'] ?? null;
        }

        return $chromosome;
    }

    private function randomResource(string $type): array
    {
        $resources = $this->resourcesForType($type);

        if (empty($resources)) {
            return [
                'id' => null,
                'type' => null
            ];
        }

        return $this->randomChoice($resources);
    }

    private function resourcesForType(string $type): array
    {
        if ($type === 'laboratory') {
            return $this->laboratories;
        }

        return $this->classrooms;
    }

    private function groupKey(array $gene): string
    {
        if (!empty($gene['division_key'])) {
            return (string)$gene['division_key'];
        }

        if (!empty($gene['division'])) {
            return (string)$gene['division'];
        }

        // For a single generated division, semester is the group.
        if (!empty($gene['semester_id'])) {
            return 'semester:' . $gene['semester_id'];
        }

        return '';
    }

    private function isFacultyAvailable(int $facultyId, $day, $slot): bool
    {
        if (empty($this->availability[$facultyId])) {
            return true;
        }

        $dayKey = strtolower(trim((string)$day));

        // Supported forms:
        // availability[faculty_id][day] = [slot1, slot2, ...]
        // availability[faculty_id][day][slot] = true/false
        $facultyAvailability = $this->availability[$facultyId];

        foreach ($facultyAvailability as $availableDay => $slots) {
            if (strtolower((string)$availableDay) !== $dayKey) {
                continue;
            }

            if (is_array($slots)) {
                if (array_key_exists($slot, $slots)) {
                    return (bool)$slots[$slot];
                }

                return in_array($slot, $slots, true);
            }
        }

        return false;
    }

    private function slotIndex($slot): int
    {
        foreach ($this->slots as $index => $value) {
            if ((string)$value === (string)$slot) {
                return $index;
            }
        }

        return 0;
    }

    private function findSlotByIndex(int $index)
    {
        return $this->slots[$index] ?? null;
    }

    private function timeKey($day, $slot): string
    {
        return (string)$day . '|' . (string)$slot;
    }

    private function randomChoice(array $array)
    {
        return $array[array_rand($array)];
    }

    private function shuffled(array $array): array
    {
        shuffle($array);
        return $array;
    }

    private function randomFloat(): float
    {
        return mt_rand(0, 1000000) / 1000000;
    }
}
?>
