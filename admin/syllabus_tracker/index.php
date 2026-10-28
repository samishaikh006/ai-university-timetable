<?php
require_once __DIR__ . '/../../config/database.php';

function h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

$subjectId = (int)($_GET['subject_id'] ?? $_POST['subject_id'] ?? 0);
$message = '';
$error = '';

$subjects = [];
$res = mysqli_query($conn, "SELECT subject_id, subject_code, subject_name FROM subjects ORDER BY subject_name");
if ($res) while ($r = mysqli_fetch_assoc($res)) $subjects[] = $r;

function normalizeText($s) {
    $s = str_replace(["\r\n", "\r"], "\n", (string)$s);
    $s = preg_replace('/[ \t]+/u', ' ', $s);
    return trim($s);
}

function extractTopics($text) {
    $text = normalizeText($text);
    if ($text === '') return [];

    $lines = preg_split('/\n/u', $text);
    $lines = array_values(array_filter(array_map('trim', $lines), fn($x) => $x !== ''));

    $topics = [];
    $current = '';

    foreach ($lines as $line) {
        $explicit = preg_match('/^(?:[•●▪◦*-]\s+|\d+(?:\.\d+)*[.)]\s+)/u', $line);
        if ($explicit) {
            if ($current !== '') $topics[] = trim($current);
            $line = preg_replace('/^(?:[•●▪◦*-]\s+|\d+(?:\.\d+)*[.)]\s+)/u', '', $line);
            $current = trim($line);
        } else {
            $current = $current === '' ? $line : $current . ' ' . $line;
        }
    }
    if ($current !== '') $topics[] = trim($current);

    $final = [];
    $seen = [];
    foreach ($topics as $topic) {
        $topic = trim(preg_replace('/\s+/u', ' ', $topic));
        if ($topic === '' || mb_strlen($topic) < 2) continue;
        if (preg_match('/^(topics?|module\s*[12]|references?|course\s*outcomes?)\s*:?\s*$/iu', $topic)) continue;
        $key = mb_strtolower($topic);
        if (!isset($seen[$key])) {
            $seen[$key] = true;
            $final[] = $topic;
        }
    }
    return $final;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_imported_syllabus') {
    $subjectId = (int)($_POST['subject_id'] ?? 0);

    if ($subjectId <= 0) {
        $error = 'Invalid subject.';
    } else {
        mysqli_begin_transaction($conn);
        try {
            $q = mysqli_prepare($conn, "SELECT unit_id FROM syllabus_units
                WHERE subject_id=? AND unit_number IN (1,2)");
            mysqli_stmt_bind_param($q, 'i', $subjectId);
            mysqli_stmt_execute($q);
            $result = mysqli_stmt_get_result($q);

            $unitIds = [];
            while ($row = mysqli_fetch_assoc($result)) {
                $unitIds[] = (int)$row['unit_id'];
            }

            if ($unitIds) {
                $delTopics = mysqli_prepare($conn, "DELETE FROM syllabus_topics
                    WHERE unit_id=?");
                foreach ($unitIds as $unitId) {
                    mysqli_stmt_bind_param($delTopics, 'i', $unitId);
                    if (!mysqli_stmt_execute($delTopics)) {
                        throw new Exception(mysqli_error($conn));
                    }
                }

                $delUnits = mysqli_prepare($conn, "DELETE FROM syllabus_units
                    WHERE subject_id=? AND unit_number IN (1,2)");
                mysqli_stmt_bind_param($delUnits, 'i', $subjectId);
                if (!mysqli_stmt_execute($delUnits)) {
                    throw new Exception(mysqli_error($conn));
                }
            }

            mysqli_commit($conn);
            $message = 'Previous Module 1 and Module 2 syllabus topics were deleted. You can now import the PDF again.';
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            $error = 'Delete failed: ' . $e->getMessage();
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_topic_rows') {
    $subjectId = (int)($_POST['subject_id'] ?? 0);
    $m1Topics = is_array($_POST['module1_topics'] ?? null) ? $_POST['module1_topics'] : [];
    $m2Topics = is_array($_POST['module2_topics'] ?? null) ? $_POST['module2_topics'] : [];

    $clean = function($arr) {
        $out = [];
        $seen = [];
        foreach ($arr as $topic) {
            $topic = trim(preg_replace('/\s+/u', ' ', (string)$topic));
            if ($topic === '') continue;
            $key = mb_strtolower($topic);
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $out[] = $topic;
        }
        return $out;
    };

    $m1Topics = $clean($m1Topics);
    $m2Topics = $clean($m2Topics);

    if ($subjectId <= 0) {
        $error = 'Please select a subject.';
    } elseif (!$m1Topics || !$m2Topics) {
        $error = 'Please add at least one topic to both Module 1 and Module 2.';
    } else {
        mysqli_begin_transaction($conn);
        try {
            foreach ([1 => $m1Topics, 2 => $m2Topics] as $number => $topics) {
                $title = 'Module ' . $number;
                $desc = 'Topics selected from the syllabus PDF.';
                $st = mysqli_prepare($conn, "INSERT INTO syllabus_units
                    (subject_id, unit_number, unit_title, description)
                    VALUES (?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE unit_title=VALUES(unit_title), description=VALUES(description)");
                mysqli_stmt_bind_param($st, 'iiss', $subjectId, $number, $title, $desc);
                if (!mysqli_stmt_execute($st)) throw new Exception(mysqli_error($conn));

                $q = mysqli_prepare($conn, "SELECT unit_id FROM syllabus_units WHERE subject_id=? AND unit_number=?");
                mysqli_stmt_bind_param($q, 'ii', $subjectId, $number);
                mysqli_stmt_execute($q);
                $unit = mysqli_fetch_assoc(mysqli_stmt_get_result($q));
                if (!$unit) throw new Exception('Could not find Module ' . $number . '.');
                $unitId = (int)$unit['unit_id'];

                foreach ($topics as $topic) {
                    $st2 = mysqli_prepare($conn, "INSERT INTO syllabus_topics
                        (unit_id, topic_name, description)
                        SELECT ?, ?, 'Selected from syllabus PDF'
                        FROM DUAL
                        WHERE NOT EXISTS (
                            SELECT 1 FROM syllabus_topics WHERE unit_id=? AND topic_name=?
                        )");
                    mysqli_stmt_bind_param($st2, 'isis', $unitId, $topic, $unitId, $topic);
                    if (!mysqli_stmt_execute($st2)) throw new Exception(mysqli_error($conn));
                }
            }
            mysqli_commit($conn);
            $message = 'Module 1 and Module 2 imported in the exact order shown in the preview.';
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            $error = 'Import failed: ' . $e->getMessage();
        }
    }
}

$selectedSubject = null;
$units = [];
$totals = ['topics'=>0, 'completed'=>0, 'progress'=>0];

if ($subjectId > 0) {
    $st = mysqli_prepare($conn, "SELECT subject_id, subject_code, subject_name FROM subjects WHERE subject_id=?");
    mysqli_stmt_bind_param($st, 'i', $subjectId);
    mysqli_stmt_execute($st);
    $selectedSubject = mysqli_fetch_assoc(mysqli_stmt_get_result($st));

    $st = mysqli_prepare($conn, "SELECT unit_id, unit_number, unit_title FROM syllabus_units
        WHERE subject_id=? AND unit_number IN (1,2) ORDER BY unit_number");
    mysqli_stmt_bind_param($st, 'i', $subjectId);
    mysqli_stmt_execute($st);
    $ur = mysqli_stmt_get_result($st);

    while ($u = mysqli_fetch_assoc($ur)) {
        $u['topics'] = [];
        $qr = mysqli_query($conn, "SELECT topic_id, topic_name, status FROM syllabus_topics
            WHERE unit_id=" . (int)$u['unit_id'] . " ORDER BY topic_id");
        if ($qr) while ($t = mysqli_fetch_assoc($qr)) {
            $u['topics'][] = $t;
            $totals['topics']++;
            if (($t['status'] ?? '') === 'Completed') $totals['completed']++;
        }
        $units[] = $u;
    }
    $totals['progress'] = $totals['topics'] ? round(($totals['completed'] / $totals['topics']) * 100) : 0;
}
?>

<style>
.syl-card{background:#fff;border:1px solid #e5eaf2;border-radius:14px;box-shadow:0 3px 15px rgba(20,35,70,.05)}
.syl-head{padding:20px 24px;border-bottom:1px solid #edf0f5}
.syl-body{padding:24px}
.pdf-shell{height:650px;border:1px solid #dfe5ef;border-radius:10px;overflow:hidden;background:#eef2f7}
.pdf-shell iframe{width:100%;height:100%;border:0;background:#fff}
.topic-panel{border:1px solid #dfe5ef;border-radius:10px;background:#fff}
.topic-panel-head{padding:12px 14px;background:#f6f8fb;border-bottom:1px solid #e5eaf2;font-weight:700}
.topic-list{padding:10px}
.topic-row{display:flex;gap:8px;align-items:flex-start;margin-bottom:8px}
.topic-row textarea{min-height:62px;resize:vertical}
.topic-no{width:34px;flex:0 0 34px;text-align:center;padding-top:11px;font-weight:700;color:#64748b}
.topic-actions{display:flex;gap:6px;padding:0 10px 10px;flex-wrap:wrap}
.small-note{font-size:12px;color:#64748b}
</style>

<div class="container-fluid px-4 py-4">
    <div class="syl-card mb-4">
        <div class="syl-head">
            <h2 class="mb-1">Syllabus Tracker</h2>
            <p class="text-muted mb-0">Select Module 1 and Module 2 directly from the official PDF.</p>
        </div>
        <div class="syl-body">
            <?php if ($message): ?><div class="alert alert-success"><?php echo h($message); ?></div><?php endif; ?>
            <?php if ($error): ?><div class="alert alert-danger"><?php echo h($error); ?></div><?php endif; ?>
            <form method="get" class="row g-3 align-items-end">
                <input type="hidden" name="page" value="syllabus_tracker">
                <div class="col-md-8">
                    <label class="form-label fw-semibold">Subject</label>
                    <select name="subject_id" class="form-select" onchange="this.form.submit()">
                        <option value="">Select Subject</option>
                        <?php foreach ($subjects as $s): ?>
                            <option value="<?php echo (int)$s['subject_id']; ?>" <?php echo $subjectId === (int)$s['subject_id'] ? 'selected' : ''; ?>>
                                <?php echo h(($s['subject_code'] ?? '') . ' - ' . $s['subject_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </form>
        </div>
    </div>

    <?php if ($selectedSubject): ?>
    <div class="syl-card mb-4">
        <div class="syl-head d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h3 class="mb-1"><?php echo h($selectedSubject['subject_name']); ?></h3>
                <div class="text-muted"><?php echo h($selectedSubject['subject_code'] ?? ''); ?></div>
            </div>
            <div class="d-flex gap-2 flex-wrap">
                <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#pdfSelectModal">
                    <i class="bi bi-file-earmark-pdf"></i> Select From Syllabus PDF
                </button>
                <form method="post" class="d-inline" onsubmit="return confirm('Delete all imported Module 1 and Module 2 topics for this subject? This cannot be undone.');">
                    <input type="hidden" name="action" value="delete_imported_syllabus">
                    <input type="hidden" name="subject_id" value="<?php echo $subjectId; ?>">
                    <button type="submit" class="btn btn-outline-danger">
                        <i class="bi bi-trash"></i> Delete Previous
                    </button>
                </form>
            </div>
        </div>
        <div class="syl-body">
            <div class="row g-4 align-items-center">
                <div class="col-md-3">
                    <strong><?php echo $totals['completed']; ?> / <?php echo $totals['topics']; ?></strong>
                    <div class="small text-muted">Topics completed</div>
                </div>
                <div class="col-md-9">
                    <div class="d-flex justify-content-between small mb-1">
                        <span>Overall Progress</span><strong><?php echo $totals['progress']; ?>%</strong>
                    </div>
                    <div class="progress" style="height:12px">
                        <div class="progress-bar" style="width:<?php echo $totals['progress']; ?>%"></div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <?php if ($units): ?>
        <div class="alert alert-warning d-flex align-items-center gap-2 mb-3">
            <i class="bi bi-info-circle"></i>
            <span><strong>Previous import:</strong> Use <strong>Delete Previous</strong> if you want to remove the existing Module 1 and Module 2 topics and import them again from a different PDF selection.</span>
        </div>
    <?php endif; ?>

    <?php foreach ($units as $u): ?>
        <div class="syl-card mb-3">
            <div class="syl-head"><strong>Module <?php echo (int)$u['unit_number']; ?> — <?php echo h($u['unit_title']); ?></strong></div>
            <?php if (!$u['topics']): ?><div class="syl-body text-muted">No topics imported yet.</div><?php endif; ?>
            <?php foreach ($u['topics'] as $t): ?>
                <div class="px-4 py-3 border-top d-flex justify-content-between align-items-center">
                    <span><?php echo h($t['topic_name']); ?></span>
                    <span class="badge text-bg-<?php echo ($t['status']??'Pending')==='Completed'?'success':(($t['status']??'Pending')==='In Progress'?'primary':'secondary'); ?>">
                        <?php echo h($t['status'] ?? 'Pending'); ?>
                    </span>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endforeach; ?>

    <div class="modal fade" id="pdfSelectModal" tabindex="-1">
        <div class="modal-dialog modal-fullscreen-lg-down modal-xl modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <div>
                        <h5 class="modal-title">Select Module 1 &amp; Module 2 From PDF</h5>
                        <div class="small text-muted">View the original PDF, copy each module section, then review individual topic rows before saving.</div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>

                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-lg-7">
                            <div class="d-flex gap-2 mb-2 flex-wrap">
                                <label class="btn btn-outline-primary mb-0">
                                    <i class="bi bi-upload"></i> Open Syllabus PDF
                                    <input type="file" id="pdfFile" accept="application/pdf,.pdf" hidden>
                                </label>
                                <button type="button" class="btn btn-outline-secondary" id="openNewTabBtn" disabled>Open PDF in New Tab</button>
                            </div>
                            <div id="pdfName" class="small text-muted mb-2">No PDF selected.</div>
                            <div class="pdf-shell"><iframe id="pdfFrame" title="Official syllabus PDF"></iframe></div>
                        </div>

                        <div class="col-lg-5">
                            <div class="topic-panel mb-3">
                                <div class="topic-panel-head">Module 1 <span id="m1Count" class="float-end text-muted fw-normal">0 topics</span></div>
                                <div id="m1List" class="topic-list"></div>
                                <div class="topic-actions">
                                    <button type="button" class="btn btn-sm btn-outline-primary" id="addM1">+ Add Topic</button>
                                    <button type="button" class="btn btn-sm btn-outline-secondary" id="pasteM1">Paste Module 1 Text</button>
                                </div>
                            </div>

                            <div class="topic-panel">
                                <div class="topic-panel-head">Module 2 <span id="m2Count" class="float-end text-muted fw-normal">0 topics</span></div>
                                <div id="m2List" class="topic-list"></div>
                                <div class="topic-actions">
                                    <button type="button" class="btn btn-sm btn-outline-primary" id="addM2">+ Add Topic</button>
                                    <button type="button" class="btn btn-sm btn-outline-secondary" id="pasteM2">Paste Module 2 Text</button>
                                </div>
                            </div>

                            <div class="alert alert-info mt-3 mb-0 small">
                                <strong>Important:</strong> PDF visual line wrapping will not automatically create separate topics. Review every row before importing. You can edit, merge, delete, add, and reorder topics.
                            </div>
                        </div>
                    </div>
                </div>

                <form method="post" id="topicSaveForm">
                    <input type="hidden" name="action" value="save_topic_rows">
                    <input type="hidden" name="subject_id" value="<?php echo $subjectId; ?>">
                    <div id="hiddenTopics"></div>
                    <div class="modal-footer">
                        <span id="selectionStatus" class="me-auto small text-muted">Open the PDF and add the Module 1 and Module 2 topic rows.</span>
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary" id="saveModulesBtn" disabled>Import Selected Topics</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>

<script>
(function () {
    const fileInput = document.getElementById('pdfFile');
    const frame = document.getElementById('pdfFrame');
    const pdfName = document.getElementById('pdfName');
    const openNewTabBtn = document.getElementById('openNewTabBtn');
    const m1List = document.getElementById('m1List');
    const m2List = document.getElementById('m2List');
    const hiddenTopics = document.getElementById('hiddenTopics');
    const saveBtn = document.getElementById('saveModulesBtn');
    const status = document.getElementById('selectionStatus');
    const m1Count = document.getElementById('m1Count');
    const m2Count = document.getElementById('m2Count');

    let pdfUrl = '';

    function makeRow(text) {
        const row = document.createElement('div');
        row.className = 'topic-row';

        const no = document.createElement('div');
        no.className = 'topic-no';

        const ta = document.createElement('textarea');
        ta.className = 'form-control form-control-sm topic-text';
        ta.value = text || '';
        ta.placeholder = 'Enter one complete topic...';

        const up = document.createElement('button');
        up.type = 'button';
        up.className = 'btn btn-sm btn-outline-secondary';
        up.textContent = '↑';
        up.title = 'Move up';

        const down = document.createElement('button');
        down.type = 'button';
        down.className = 'btn btn-sm btn-outline-secondary';
        down.textContent = '↓';
        down.title = 'Move down';

        const del = document.createElement('button');
        del.type = 'button';
        del.className = 'btn btn-sm btn-outline-danger';
        del.textContent = 'Delete';

        up.addEventListener('click', () => {
            const prev = row.previousElementSibling;
            if (prev) row.parentNode.insertBefore(row, prev);
            refresh();
        });
        down.addEventListener('click', () => {
            const next = row.nextElementSibling;
            if (next) row.parentNode.insertBefore(next, row);
            refresh();
        });
        del.addEventListener('click', () => { row.remove(); refresh(); });
        ta.addEventListener('input', refresh);

        const actions = document.createElement('div');
        actions.className = 'd-flex gap-1';
        actions.append(up, down, del);

        row.append(no, ta, actions);
        return row;
    }

    function splitForPreview(text) {
        text = (text || '').replace(/\r/g, '');
        if (!text.trim()) return [];

        const lines = text.split('\n').map(x => x.trim()).filter(Boolean);
        const out = [];
        let current = '';

        for (const original of lines) {
            const explicit = /^(?:[•●▪◦*-]\s+|\d+(?:\.\d+)*[.)]\s+)/.test(original);
            const line = original.replace(/^(?:[•●▪◦*-]\s+|\d+(?:\.\d+)*[.)]\s+)/, '').trim();

            if (explicit) {
                if (current) out.push(current);
                current = line;
            } else {
                current = current ? current + ' ' + line : line;
            }
        }
        if (current) out.push(current);
        return out;
    }

    function addRows(list, texts) {
        texts.forEach(t => list.appendChild(makeRow(t)));
        refresh();
    }

    function refresh() {
        const rows1 = [...(m1List?.querySelectorAll('.topic-text') || [])];
        const rows2 = [...(m2List?.querySelectorAll('.topic-text') || [])];

        [rows1, rows2].forEach(rows => rows.forEach((x, i) => {
            x.closest('.topic-row').querySelector('.topic-no').textContent = (i + 1) + '.';
        }));

        if (m1Count) m1Count.textContent = rows1.filter(x => x.value.trim()).length + ' topics';
        if (m2Count) m2Count.textContent = rows2.filter(x => x.value.trim()).length + ' topics';

        hiddenTopics.innerHTML = '';
        rows1.forEach(x => {
            if (x.value.trim()) {
                const i = document.createElement('input');
                i.type = 'hidden'; i.name = 'module1_topics[]'; i.value = x.value.trim();
                hiddenTopics.appendChild(i);
            }
        });
        rows2.forEach(x => {
            if (x.value.trim()) {
                const i = document.createElement('input');
                i.type = 'hidden'; i.name = 'module2_topics[]'; i.value = x.value.trim();
                hiddenTopics.appendChild(i);
            }
        });

        const ok = rows1.some(x => x.value.trim()) && rows2.some(x => x.value.trim());
        saveBtn.disabled = !ok;
        status.textContent = ok ? 'Review the rows and import when the sequence is correct.' : 'Add at least one topic to both modules.';
    }

    fileInput?.addEventListener('change', function () {
        const file = this.files && this.files[0];
        if (!file) return;
        if (pdfUrl) URL.revokeObjectURL(pdfUrl);
        pdfUrl = URL.createObjectURL(file);
        frame.src = pdfUrl;
        pdfName.textContent = file.name;
        openNewTabBtn.disabled = false;
    });

    openNewTabBtn?.addEventListener('click', () => {
        if (pdfUrl) window.open(pdfUrl, '_blank', 'noopener');
    });

    document.getElementById('addM1')?.addEventListener('click', () => {
        m1List.appendChild(makeRow('')); refresh();
    });
    document.getElementById('addM2')?.addEventListener('click', () => {
        m2List.appendChild(makeRow('')); refresh();
    });

    document.getElementById('pasteM1')?.addEventListener('click', () => {
        const text = prompt('Paste Module 1 text copied from the PDF here:');
        if (text !== null) {
            m1List.innerHTML = '';
            addRows(m1List, splitForPreview(text));
        }
    });

    document.getElementById('pasteM2')?.addEventListener('click', () => {
        const text = prompt('Paste Module 2 text copied from the PDF here:');
        if (text !== null) {
            m2List.innerHTML = '';
            addRows(m2List, splitForPreview(text));
        }
    });

    refresh();
})();
</script>
