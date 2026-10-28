/* ============================================================
   RANDOM MANUAL GENERATOR (independent of Genetic Algorithm)
   Generates the currently displayed day across all selected divisions.
   ============================================================ */
function shuffleManual(list) {
    const copy = list.slice();
    for (let i = copy.length - 1; i > 0; i--) {
        const j = Math.floor(Math.random() * (i + 1));
        [copy[i], copy[j]] = [copy[j], copy[i]];
    }
    return copy;
}

function manualFacultyOptions(subject) {
    const options = Array.isArray(subject.faculty_options) ? subject.faculty_options : [];
    return options.filter(f => Number(f.faculty_id) > 0);
}

// Resolve the theory workload for the manual generator.
// Fixed mode must use its explicit count. In Automatic / AI mode, use the
// configured base count when present; if it is blank/zero, fall back to credits
// so optional base lecture fields do not silently make a subject unschedulable.
function manualTheoryWeeklyTarget(subject) {
    const mode = String(subject.theory_mode || 'automatic').toLowerCase();
    if (mode === 'fixed') {
        return Math.max(0, Number.parseInt(subject.theory_lectures_per_week || 0, 10) || 0);
    }
    const configured = Math.max(0, Number.parseInt(subject.lectures_per_week || 0, 10) || 0);
    if (configured > 0) return configured;
    const credits = Math.max(0, Number.parseFloat(subject.credits || 0) || 0);
    return credits > 0 ? Math.max(1, Math.round(credits)) : 0;
}

function manualCanPlace(slot, facultyId, resourceType, resourceId, ignoreKey) {
    const slotNo = Number(slot.dataset.lectureSlot || 0);
    const day = document.getElementById('manualDay').value;
    for (const [key, entry] of Object.entries(timetableEntries)) {
        if (key === ignoreKey || (entry.day || day) !== day || Number(entry.lecture_slot || 0) !== slotNo) continue;
        if (String(entry.division_id) === String(slot.dataset.divisionId)) return false;
        if (facultyId && String(entry.faculty_id) === String(facultyId)) return false;
        if (resourceId && entry.resource_type === resourceType && String(entry.resource_id) === String(resourceId)) return false;
    }
    return true;
}

function forceBuildManualGrid() {
    const divisionData = Array.isArray(window.manualDivisionData) ? window.manualDivisionData : [];
    if (!divisionData.length) throw new Error('Division data is not available yet.');
    const body = document.getElementById('timetableBody');
    const startInput = document.getElementById('collegeStart');
    const endInput = document.getElementById('collegeEnd');
    const durationInput = document.getElementById('lectureDuration');
    if (!body || !startInput || !endInput || !durationInput || !Array.isArray(divisionData)) return [];

    const toMinutes = value => {
        if (!value) return NaN;
        const match = String(value).match(/^(\d{1,2}):(\d{2})/);
        return match ? Number(match[1]) * 60 + Number(match[2]) : NaN;
    };
    const toTime = minutes => String(Math.floor(minutes / 60)).padStart(2, '0') + ':' + String(minutes % 60).padStart(2, '0');
    const pretty = value => {
        const [h, m] = value.split(':').map(Number);
        const suffix = h >= 12 ? 'PM' : 'AM';
        const hour = h % 12 || 12;
        return String(hour).padStart(2, '0') + ':' + String(m).padStart(2, '0') + ' ' + suffix;
    };
    const start = toMinutes(startInput.value);
    const end = toMinutes(endInput.value);
    const duration = Number.parseInt(durationInput.value, 10);
    const breakAfter = Number.parseInt((document.getElementById('breakAfter') || {}).value || '0', 10) || 0;
    if (!Number.isFinite(start) || !Number.isFinite(end) || end <= start || !Number.isFinite(duration) || duration <= 0) return [];

    body.innerHTML = '';
    let current = start;
    let lectureNo = 0;
    while (current + duration <= end) {
        lectureNo++;
        const next = current + duration;
        const row = document.createElement('tr');
        const timeCell = document.createElement('td');
        timeCell.textContent = pretty(toTime(current)) + ' - ' + pretty(toTime(next));
        row.appendChild(timeCell);
        divisionData.forEach(division => {
            const cell = document.createElement('td');
            cell.className = 'timetable-slot';
            cell.dataset.divisionId = division.id;
            cell.dataset.divisionName = division.name;
            cell.dataset.startTime = toTime(current);
            cell.dataset.endTime = toTime(next);
            cell.dataset.slotKey = String(division.id) + '_' + toTime(current);
            cell.dataset.lectureSlot = String(lectureNo);
            cell.innerHTML = '<div class="slot-placeholder">Drop Subject Here</div>';
            if (typeof addSlotEvents === 'function') addSlotEvents(cell);
            row.appendChild(cell);
        });
        body.appendChild(row);
        current = next;
        if (breakAfter > 0 && lectureNo === breakAfter && current < end) {
            const breakEnd = Math.min(current + 30, end);
            const breakRow = document.createElement('tr');
            breakRow.className = 'break-row';
            const breakTime = document.createElement('td');
            breakTime.textContent = pretty(toTime(current)) + ' - ' + pretty(toTime(breakEnd));
            breakRow.appendChild(breakTime);
            divisionData.forEach(() => {
                const cell = document.createElement('td');
                cell.textContent = 'BREAK';
                breakRow.appendChild(cell);
            });
            body.appendChild(breakRow);
            current = breakEnd;
        }
    }
    return document.querySelectorAll('#manualTimetable .timetable-slot');
}

function ensureManualTimetableGrid() {
    let slots = document.querySelectorAll('#manualTimetable .timetable-slot');
    if (!slots.length && typeof generateTimetableGrid === 'function') {
        try { generateTimetableGrid(); } catch (error) { console.error('Existing grid builder failed:', error); }
        slots = document.querySelectorAll('#manualTimetable .timetable-slot');
    }
    if (!slots.length) {
        try { slots = forceBuildManualGrid(); } catch (error) { console.error('Fallback grid builder failed:', error); }
    }
    return slots;
}

// Initialise after the page has finished parsing, then retry once in case the PHP page is still rendering.
function initialiseManualGridSafely() {
    const slots = ensureManualTimetableGrid();
    if (!slots.length) {
        window.setTimeout(() => {
            const retrySlots = ensureManualTimetableGrid();
            if (!retrySlots.length) console.error('Manual timetable grid could not be initialized. Check the Console for the grid builder error.');
        }, 250);
    }
}
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initialiseManualGridSafely, { once: true });
} else {
    initialiseManualGridSafely();
}

function generateRandomManualTimetable() {
    const gridSlots = ensureManualTimetableGrid();
    const slots = Array.from(gridSlots).sort((a, b) =>
        Number(a.dataset.lectureSlot) - Number(b.dataset.lectureSlot) ||
        String(a.dataset.divisionId).localeCompare(String(b.dataset.divisionId))
    );
    if (!slots.length) {
        alert('The timetable grid could not be created. Check College Start, College End, Lecture Duration, then click Update Grid.');
        return;
    }

    // Semester selection is mandatory for every course/division before random generation.
    const divisionData = Array.isArray(window.manualDivisionData) ? window.manualDivisionData : [];
    const semesterErrors = [];
    const semesterSubjectErrors = [];
    const selectedSemesterByDivision = {};
    const selectedSemesterNumberByDivision = {};
    divisionData.forEach(division => {
        const divisionId = String(division.id);
        const select = document.getElementById('semesterFilter_' + divisionId);
        const semesterId = select ? Number(select.value || 0) : 0;
        const semesterRecord = (Array.isArray(semesterData) ? semesterData : []).find(item => Number(item.id) === semesterId);
        const semesterNumber = semesterRecord ? Number.parseInt((String(semesterRecord.number).match(/\d+/) || ['0'])[0], 10) : 0;
        const courseName = String(division.name || '').toUpperCase().replace(/[^A-Z]/g, '');
        const yearPrefix = courseName.startsWith('FY') ? 'FY' : (courseName.startsWith('SY') ? 'SY' : (courseName.startsWith('TY') ? 'TY' : ''));
        const allowed = yearPrefix === 'FY' ? [1, 2] : (yearPrefix === 'SY' ? [3, 4] : (yearPrefix === 'TY' ? [5, 6] : []));
        if (!select || !semesterId || !semesterNumber) {
            semesterErrors.push(division.name + ': select a semester first.');
            return;
        }
        if (allowed.length && !allowed.includes(semesterNumber)) {
            semesterErrors.push(division.name + ': choose Semester ' + allowed.join(' or Semester ') + '.');
            return;
        }
        selectedSemesterByDivision[divisionId] = semesterId;
        selectedSemesterNumberByDivision[divisionId] = semesterNumber;
        const matching = (subjectMap[divisionId] || []).filter(s =>
            Number(s.is_active ?? 1) === 1 && Number(s.semester_id || 0) === semesterId
        );
        if (!matching.length) semesterSubjectErrors.push(division.name + ' — Semester ' + semesterNumber + ': no subjects are mapped to this exact semester. Check Subject Management / division mappings.');
    });
    if (semesterErrors.length) {
        alert('Before generating a random timetable, select a semester for every course/division:\n\n' + semesterErrors.join('\n'));
        return;
    }
    if (semesterSubjectErrors.length) {
        alert('Timetable generation stopped to prevent subjects from the wrong semester being assigned:\n\n' + semesterSubjectErrors.join('\n'));
        return;
    }

    const semesterSummary = divisionData.map(division => division.name + ': Semester ' + selectedSemesterNumberByDivision[String(division.id)]).join('\n');
    if (!confirm('Generate the random timetable using these semester selections?\n\n' + semesterSummary)) return;
    if (Object.keys(timetableEntries).length && !confirm('Replace the current unsaved timetable entries with a new random timetable?')) return;
    const persisted = Object.values(timetableEntries).map(e => e.timetable_id).filter(Boolean);
    if (persisted.length && !confirm('Some current entries are already saved in the database. The generator will create a new draft and will not delete saved records. Continue?')) return;

    timetableEntries = {};
    slots.forEach(slot => { slot.innerHTML = '<div class="slot-placeholder">Drop Subject Here</div>'; });

    const unscheduled = [];
    let placed = 0;
    const divisions = Array.isArray(divisionData) ? divisionData : [];
    const slotMinutes = Math.max(1, Number((document.getElementById('lectureDuration') || {}).value) || 60);
    const labs = Array.isArray(laboratoryData) ? laboratoryData : [];

    // Prepare all divisions first. Then schedule practicals globally before any theory,
    // so early divisions cannot consume shared faculty/lab periods before TY divisions.
    const divisionContexts = [];
    divisions.forEach(division => {
        const divisionId = String(division.id);
        const semesterSelect = document.getElementById('semesterFilter_' + divisionId);
        const semesterId = selectedSemesterByDivision[divisionId];
        const subjects = (subjectMap[divisionId] || []).filter(s =>
            Number(s.is_active ?? 1) === 1 && Number(s.semester_id || 0) === semesterId
        );
        const divisionSlots = slots
            .filter(slot => String(slot.dataset.divisionId) === divisionId && !slot.classList.contains('break-slot'))
            .sort((a, b) => Number(a.dataset.lectureSlot) - Number(b.dataset.lectureSlot));

        const roomId = defaultRoomMap[divisionId] || '';
        const room = classroomData.find(r => String(r.id) === String(roomId));
        const roomName = room ? room.label : 'No classroom selected';

        // Use the configured lecture count as a hard limit for this generated day.
        // A zero count means the subject is not scheduled as a theory lecture.
        const theoryLimitBySubject = new Map();
        const eligibleTheory = shuffleManual(subjects.filter(s => {
            const weeklyCount = manualTheoryWeeklyTarget(s);
            const valid = weeklyCount > 0 && Number(s.is_active ?? 1) === 1 && manualFacultyOptions(s).length > 0;
            // This generator creates ONE DAY at a time. lectures_per_week is a
            // weekly target, not permission to repeat the subject several times
            // in the same day. Keep each theory subject to one slot per day.
            if (valid) theoryLimitBySubject.set(String(s.subject_id), 1);
            return valid;
        }));

        // Fixed practicals with an explicit duration are mandatory.
        // The per-division selector represents the TOTAL practical blocks to try
        // for this generated day (not just additional automatic blocks). Fixed
        // practicals count toward that target; Automatic/AI subjects fill the
        // remaining target. Blank means a random target.
        const fixedPracticalSubjects = shuffleManual(subjects.filter(s =>
            Number(s.is_active ?? 1) === 1 &&
            String(s.practical_mode || 'none').toLowerCase().trim() === 'fixed' &&
            Number(s.configured_practical_hours || 0) > 0 &&
            manualFacultyOptions(s).length > 0
        ));
        const automaticPracticalPool = shuffleManual(subjects.filter(s => {
            const mode = String(s.practical_mode || 'none').toLowerCase().trim();
            const automatic = mode === 'automatic' || mode === 'automatic / ai' ||
                mode === 'auto' || mode === 'ai' || mode.includes('automatic');
            return Number(s.is_active ?? 1) === 1 &&
                automatic &&
                manualFacultyOptions(s).length > 0;
        }));

        const practicalCountInput = document.getElementById('manualPracticalCount_' + divisionId);
        const requestedPracticalCount = practicalCountInput && String(practicalCountInput.value).trim() !== ''
            ? Math.max(0, Math.min(6, Number.parseInt(practicalCountInput.value, 10) || 0))
            : null;
        // Explicit per-division count is authoritative, including zero.
        // When a count is selected, choose no more than that many practical
        // subjects in total. Fixed-mode subjects are prioritised, then Automatic/AI
        // subjects fill any remaining target. Blank means a random target, while
        // still attempting all configured Fixed practical subjects.
        const randomTarget = automaticPracticalPool.length + fixedPracticalSubjects.length
            ? Math.max(
                fixedPracticalSubjects.length,
                1 + Math.floor(Math.random() * Math.min(2, automaticPracticalPool.length + fixedPracticalSubjects.length))
              )
            : 0;
        const totalPracticalTarget = requestedPracticalCount === null
            ? randomTarget
            : requestedPracticalCount;
        const selectedFixedPracticalSubjects = requestedPracticalCount === null
            ? fixedPracticalSubjects
            : fixedPracticalSubjects.slice(0, totalPracticalTarget);
        const remainingPracticalTarget = Math.max(0, totalPracticalTarget - selectedFixedPracticalSubjects.length);
        const automaticPracticalCount = Math.min(automaticPracticalPool.length, remainingPracticalTarget);
        const practicalSubjects = [
            ...selectedFixedPracticalSubjects,
            ...automaticPracticalPool.slice(0, automaticPracticalCount)
        ];
        if (requestedPracticalCount !== null && practicalSubjects.length < requestedPracticalCount) {
            unscheduled.push(division.name + ': selected practical target is ' + requestedPracticalCount +
                ', but only ' + (fixedPracticalSubjects.length + automaticPracticalPool.length) +
                ' eligible practical subject(s) have Automatic/AI or Fixed mode and mapped faculty. Check Subject Practical Settings and Faculty Mapping.');
        }
        divisionContexts.push({
            division, divisionId, subjects, divisionSlots, roomId, roomName,
            theoryLimitBySubject, eligibleTheory, practicalSubjects,
            practicalPlacedSubjectIds: new Set()
        });
    });

    // PASS 1: practicals across all selected divisions.
    divisionContexts.forEach(({
        division, divisionId, subjects, divisionSlots, roomId, roomName,
        theoryLimitBySubject, eligibleTheory, practicalSubjects, practicalPlacedSubjectIds
    }) => {
        // Pass 1: reserve practical blocks across every division before theory placement.
        practicalSubjects.forEach(subject => {
            const configuredHours = Number(subject.configured_practical_hours || 0);
            // Automatic mode can choose a practical even when the optional hours
            // field is blank/zero; default to a two-period block for that case.
            const practicalMinutes = (configuredHours > 0 ? configuredHours : 2) * 60;
            const needed = Math.max(1, Math.min(2, Math.ceil(practicalMinutes / slotMinutes)));
            const labCandidates = subject.practical_lab_mode === 'fixed' && Number(subject.fixed_lab_id) > 0
                ? labs.filter(l => String(l.id) === String(subject.fixed_lab_id))
                : shuffleManual(labs);
            let success = false;

            for (let i = 0; i <= divisionSlots.length - needed && !success; i++) {
                const block = divisionSlots.slice(i, i + needed);
                if (block.length !== needed) continue;

                const consecutive = block.every((slot, j) => {
                    if (j === 0) return true;
                    const previous = block[j - 1];
                    return Number(slot.dataset.lectureSlot) === Number(previous.dataset.lectureSlot) + 1 &&
                        previous.dataset.endTime === slot.dataset.startTime;
                });
                if (!consecutive || block.some(slot => timetableEntries[slot.dataset.slotKey])) continue;

                for (const lab of labCandidates) {
                    for (const teacher of shuffleManual(manualFacultyOptions(subject))) {
                        if (block.some(slot => !manualCanPlace(
                            slot, teacher.faculty_id, 'laboratory', lab.id, slot.dataset.slotKey
                        ))) continue;

                        let blockPlaced = true;
                        for (const slot of block) {
                            const ok = placeSubjectInSlot(slot, {
                                subject_id: Number(subject.subject_id),
                                subject_name: subject.subject_name + ' (Practical)',
                                faculty_id: Number(teacher.faculty_id),
                                faculty_name: teacher.faculty_name,
                                resource_type: 'laboratory',
                                resource_id: lab.id,
                                resource_name: lab.label
                            });
                            if (!ok) { blockPlaced = false; break; }
                            placed++;
                        }
                        if (blockPlaced) {
                            practicalPlacedSubjectIds.add(String(subject.subject_id));
                            success = true;
                            break;
                        }
                    }
                    if (success) break;
                }
            }
            if (!success) {
                unscheduled.push(division.name + ': ' + subject.subject_name + ' (practical; no consecutive free lab slots or mapped faculty)');
            }
        });

    });

    // PASS 2: theory fills remaining periods only after all practical attempts finish.
    divisionContexts.forEach(({
        division, divisionId, subjects, divisionSlots, roomId, roomName,
        theoryLimitBySubject, eligibleTheory, practicalSubjects, practicalPlacedSubjectIds
    }) => {
        // Fill every remaining period with eligible theory subjects, rotating subjects
        // before repeating them. Stop only when no eligible subject/resource can be placed.
        // Process periods in chronological order so the no-consecutive-repeat rule works.
        const remainingSlots = divisionSlots
            .filter(slot => !timetableEntries[slot.dataset.slotKey])
            .sort((a, b) => Number(a.dataset.lectureSlot) - Number(b.dataset.lectureSlot));
        // Once a subject has a practical block today, do not schedule its theory lecture
        // or another practical block again in this same day's timetable.
        let rotation = shuffleManual(eligibleTheory.filter(s =>
            !practicalPlacedSubjectIds.has(String(s.subject_id))
        ));
        const theoryPlacedCount = new Map();
        let attemptsWithoutPlacement = 0;

        while (remainingSlots.length && rotation.length && attemptsWithoutPlacement < remainingSlots.length * Math.max(1, rotation.length)) {
            const slot = remainingSlots.shift();
            if (!slot || timetableEntries[slot.dataset.slotKey]) continue;

            // Do not assign a subject more times than its configured lecture count.
            rotation = rotation.filter(s =>
                !practicalPlacedSubjectIds.has(String(s.subject_id)) &&
                (theoryPlacedCount.get(String(s.subject_id)) || 0) <
                (theoryLimitBySubject.get(String(s.subject_id)) || 0)
            );
            if (!rotation.length) break;

            let candidates = shuffleManual(rotation);
            const previousSlot = divisionSlots.find(previous =>
                Number(previous.dataset.lectureSlot) === Number(slot.dataset.lectureSlot) - 1
            );
            const previousEntry = previousSlot ? timetableEntries[previousSlot.dataset.slotKey] : null;
            const previousTheorySubjectId = previousEntry && previousEntry.resource_type === 'classroom'
                ? String(previousEntry.subject_id)
                : '';
            if (candidates.length > 1 && previousTheorySubjectId) {
                const differentSubject = candidates.filter(s => String(s.subject_id) !== previousTheorySubjectId);
                if (differentSubject.length) candidates = differentSubject;
            }

            let didPlace = false;
            for (const subject of candidates) {
                const facultyOptions = shuffleManual(manualFacultyOptions(subject));
                for (const teacher of facultyOptions) {
                    if (!manualCanPlace(slot, teacher.faculty_id, 'classroom', roomId, slot.dataset.slotKey)) continue;
                    const ok = placeSubjectInSlot(slot, {
                        subject_id: Number(subject.subject_id),
                        subject_name: subject.subject_name,
                        faculty_id: Number(teacher.faculty_id),
                        faculty_name: teacher.faculty_name,
                        resource_type: 'classroom',
                        resource_id: roomId || '',
                        resource_name: roomName
                    });
                    if (ok) {
                        placed++;
                        didPlace = true;
                        const subjectKey = String(subject.subject_id);
                        theoryPlacedCount.set(subjectKey, (theoryPlacedCount.get(subjectKey) || 0) + 1);
                        // Rotate only while this subject still has configured lectures remaining.
                        rotation = rotation.filter(s => String(s.subject_id) !== subjectKey);
                        if (theoryPlacedCount.get(subjectKey) < (theoryLimitBySubject.get(subjectKey) || 0)) {
                            rotation.push(subject);
                        }
                        break;
                    }
                }
                if (didPlace) break;
            }

            if (!didPlace) {
                attemptsWithoutPlacement++;
                // Keep the slot empty if every mapped faculty member is in a conflicting slot.
                if (attemptsWithoutPlacement >= remainingSlots.length * Math.max(1, rotation.length)) break;
            } else {
                attemptsWithoutPlacement = 0;
            }
        }

        const emptyCount = divisionSlots.filter(slot => !timetableEntries[slot.dataset.slotKey]).length;
        if (emptyCount) {
            const missingFaculty = subjects.filter(s => Number(s.is_active ?? 1) === 1 && manualFacultyOptions(s).length === 0).map(s => s.subject_name);
            const zeroTheory = subjects.filter(s => Number(s.is_active ?? 1) === 1 &&
                Number(s.configured_practical_hours || 0) <= 0 &&
                String(s.practical_mode || 'none').toLowerCase() !== 'automatic' &&
                manualTheoryWeeklyTarget(s) <= 0
            ).map(s => s.subject_name);
            unscheduled.push(division.name + ': ' + emptyCount + ' period(s) remain empty because no eligible mapped faculty/classroom could be assigned.');
            if (missingFaculty.length) unscheduled.push(division.name + ': active subjects skipped because no faculty is mapped to this exact division: ' + [...new Set(missingFaculty)].join(', '));
            if (zeroTheory.length) unscheduled.push(division.name + ': subjects have no theory target (Automatic mode uses credits when base lectures are 0) and no configured practical: ' + [...new Set(zeroTheory)].join(', '));
        }
    });

    if (typeof updateManualReport === 'function') updateManualReport();
    let message = 'Random manual timetable draft created. ' + placed + ' slot(s) assigned.';
    if (unscheduled.length) {
        message += '\n\nNeeds attention (' + unscheduled.length + '):\n- ' +
            unscheduled.slice(0, 20).join('\n- ') +
            (unscheduled.length > 20 ? '\n- …and more.' : '');
    }
    alert(message + '\n\nReview assignments and conflicts, then click Save Timetable to Database.');
}

const randomManualButton = document.getElementById('generateRandomManualButton');
if (randomManualButton) randomManualButton.addEventListener('click', function () {
    if (!ensureManualTimetableGrid().length) {
        alert('No timetable slots were created. Check College Start/End and Lecture Duration, then click Update Grid.');
        return;
    }
    generateRandomManualTimetable();
});

