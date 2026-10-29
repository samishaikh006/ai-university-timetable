<?php
declare(strict_types=1);
$isEmbedded = defined('AI_ASSISTANT_EMBEDDED') && AI_ASSISTANT_EMBEDDED;
if (!$isEmbedded):
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>AI Assistant - Gemini</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
<?php endif; ?>
    <!-- Markdown rendering + XSS-safe sanitization -->
    <script src="https://cdn.jsdelivr.net/npm/marked@15.0.7/marked.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/dompurify@3.2.6/dist/purify.min.js"></script>
    <style>
        <?php if (!$isEmbedded): ?>
        body { background:#f5f7fb; }
        <?php endif; ?>
        .ai-shell { max-width:1100px; margin:30px auto; }
        .ai-assistant-page { width:100%; }
        <?php if ($isEmbedded): ?>
        /* Embedded dashboard layout: all styles are scoped to the assistant. */
        .ai-assistant-page {
            max-width:none !important;
            width:100% !important;
            margin:0 !important;
            padding:18px !important;
            box-sizing:border-box;
            color:#172033;
            font-family:Inter, "Segoe UI", Arial, sans-serif;
            font-size:14px;
            line-height:1.5;
        }
        .ai-assistant-page * { box-sizing:border-box; }
        .ai-assistant-page > .shadow-sm {
            min-height:calc(100vh - 235px);
            display:flex;
            flex-direction:column;
            background:#fff;
            border:1px solid #dfe7f2;
            border-radius:16px !important;
            box-shadow:0 12px 34px rgba(15,23,42,.09) !important;
        }
        .ai-assistant-page .ai-header {
            flex:0 0 auto;
            background:linear-gradient(120deg,#111827 0%,#26364f 100%) !important;
            color:#fff !important;
            border-radius:15px 15px 0 0 !important;
            padding:20px 24px !important;
        }
        .ai-assistant-page .ai-header h1,
        .ai-assistant-page .ai-header h2,
        .ai-assistant-page .ai-header h3,
        .ai-assistant-page .ai-header .mb-1 {
            color:#fff !important;
            font-weight:750 !important;
            letter-spacing:-.025em;
            line-height:1.25;
        }
        .ai-assistant-page .ai-header .opacity-75 { color:#e2e8f0 !important; opacity:1 !important; }
        .ai-assistant-page .chat-box {
            height:calc(100vh - 535px);
            min-height:245px;
            max-height:48vh;
            flex:1 1 auto;
            overflow-y:auto;
            background:#f7f9fc !important;
            padding:22px !important;
            overscroll-behavior:contain;
        }
        .ai-assistant-page .composer {
            flex:0 0 auto;
            background:#fff !important;
            border-top:1px solid #e5eaf2 !important;
            border-radius:0 0 15px 15px !important;
            padding:16px !important;
        }
        .ai-assistant-page .form-label { color:#263449 !important; font-size:13px; font-weight:650 !important; }
        .ai-assistant-page .form-control,
        .ai-assistant-page .form-select {
            color:#243247 !important;
            background-color:#fff !important;
            border:1px solid #d5deeb !important;
            border-radius:9px !important;
            font:inherit;
            min-height:42px;
            box-shadow:none;
        }
        .ai-assistant-page textarea.form-control { min-height:52px; resize:vertical; }
        .ai-assistant-page .form-control:focus,
        .ai-assistant-page .form-select:focus {
            border-color:#7c9cff !important;
            box-shadow:0 0 0 3px rgba(59,130,246,.13) !important;
        }
        .ai-assistant-page .btn {
            display:inline-flex !important;
            align-items:center;
            justify-content:center;
            gap:6px;
            min-height:36px;
            border-radius:8px !important;
            font-family:inherit;
            font-size:13px !important;
            font-weight:600 !important;
            line-height:1.3 !important;
            text-decoration:none !important;
            padding:8px 12px !important;
            box-shadow:none;
            transition:background-color .15s ease, border-color .15s ease, transform .15s ease;
        }
        .ai-assistant-page .btn-outline-secondary {
            color:#334155 !important;
            background:#fff !important;
            border:1px solid #cbd5e1 !important;
        }
        .ai-assistant-page .btn-outline-secondary:hover {
            color:#1d4ed8 !important;
            background:#eff6ff !important;
            border-color:#93b4ff !important;
        }
        .ai-assistant-page .btn-primary {
            color:#fff !important;
            background:#2563eb !important;
            border:1px solid #2563eb !important;
        }
        .ai-assistant-page .btn-primary:hover { background:#1d4ed8 !important; }
        .ai-assistant-page .btn:disabled { opacity:.65; cursor:not-allowed; }
        .ai-assistant-page .suggestion { min-height:34px; padding:7px 11px !important; }
        .ai-assistant-page .bubble { font-size:14px; }
        .ai-assistant-page .ai-bubble { background:#eaf0f8 !important; color:#1e293b !important; }
        .ai-assistant-page .user-bubble { background:#1769ff !important; color:#fff !important; }
        .ai-assistant-page #status { color:#64748b !important; font-size:12px; }
        @media (max-width: 900px) {
            .ai-assistant-page { padding:12px !important; }
            .ai-assistant-page > .shadow-sm { min-height:calc(100vh - 215px); }
            .ai-assistant-page .chat-box { height:calc(100vh - 550px); min-height:230px; max-height:42vh; padding:16px !important; }
        }
        @media (max-width: 700px) {
            .ai-assistant-page .chat-box { height:42vh; min-height:220px; max-height:none; padding:13px !important; }
            .ai-assistant-page .ai-header { padding:16px !important; }
            .ai-assistant-page .ai-header h2 { font-size:1.25rem !important; }
            .ai-assistant-page .composer { padding:12px !important; }
            .ai-assistant-page .bubble { max-width:96%; }
            .ai-assistant-page .input-group { align-items:stretch; }
            .ai-assistant-page #sendBtn { padding:8px 12px !important; }
        }
        <?php endif; ?>
        .ai-header {
            background:linear-gradient(135deg,#111827,#374151);
            color:#fff; border-radius:18px 18px 0 0; padding:24px;
        }
        .chat-box {
            height:58vh; min-height:420px; overflow-y:auto; background:#fff;
            padding:24px;
        }
        .bubble {
            max-width:86%; padding:13px 17px; border-radius:16px;
            margin-bottom:14px; line-height:1.65;
            overflow-wrap:anywhere;
        }
        .user-bubble { margin-left:auto; background:#0d6efd; color:#fff; border-bottom-right-radius:5px; white-space:pre-wrap; }
        .ai-bubble { margin-right:auto; background:#eef2f7; color:#1f2937; border-bottom-left-radius:5px; }

        /* Rendered Gemini Markdown */
        .ai-bubble p { margin:0 0 12px; }
        .ai-bubble p:last-child { margin-bottom:0; }
        .ai-bubble h1, .ai-bubble h2, .ai-bubble h3,
        .ai-bubble h4, .ai-bubble h5, .ai-bubble h6 {
            margin:18px 0 9px; line-height:1.3; font-weight:700;
        }
        .ai-bubble h1 { font-size:1.45rem; }
        .ai-bubble h2 { font-size:1.28rem; }
        .ai-bubble h3 { font-size:1.12rem; }
        .ai-bubble ul, .ai-bubble ol { margin:7px 0 14px; padding-left:25px; }
        .ai-bubble li { margin:4px 0; }
        .ai-bubble strong { font-weight:700; }
        .ai-bubble blockquote {
            margin:12px 0; padding:9px 14px; border-left:4px solid #0d6efd;
            background:#f8fafc; border-radius:6px;
        }
        .ai-bubble code {
            background:#e2e8f0; padding:2px 5px; border-radius:4px;
            font-family:Consolas,Monaco,monospace; font-size:.92em;
        }
        .ai-bubble pre {
            margin:12px 0; padding:13px; overflow:auto; border-radius:8px;
            background:#1e293b; color:#f8fafc;
        }
        .ai-bubble pre code { background:transparent; padding:0; color:inherit; }
        .ai-bubble table { width:100%; border-collapse:collapse; margin:12px 0; }
        .ai-bubble th, .ai-bubble td { border:1px solid #cbd5e1; padding:7px 9px; text-align:left; }
        .ai-bubble th { font-weight:700; background:#e2e8f0; }
        .ai-bubble a { color:#0d6efd; }

        .typing-bubble { display:flex; align-items:center; gap:8px; color:#64748b; }
        .typing-dots { display:inline-flex; gap:4px; }
        .typing-dots span {
            width:6px; height:6px; border-radius:50%; background:#64748b;
            animation:typing 1.2s infinite ease-in-out;
        }
        .typing-dots span:nth-child(2) { animation-delay:.15s; }
        .typing-dots span:nth-child(3) { animation-delay:.3s; }
        @keyframes typing { 0%,60%,100% { transform:translateY(0); opacity:.45; } 30% { transform:translateY(-3px); opacity:1; } }

        .composer { background:#fff; border-top:1px solid #e5e7eb; padding:16px; border-radius:0 0 18px 18px; }
        .suggestion { cursor:pointer; }
        .send-loading { display:none; }
        .is-loading .send-normal { display:none; }
        .is-loading .send-loading { display:inline-block; }
    </style>
<?php if (!$isEmbedded): ?>
</head>
<body>
<?php endif; ?>
<div class="container-fluid ai-shell ai-assistant-page">
    <div class="shadow-sm rounded-4 overflow-hidden">
        <div class="ai-header">
            <div class="d-flex align-items-center gap-3">
                <div class="fs-2"><i class="bi bi-stars"></i></div>
                <div>
                    <h2 class="mb-1">University AI Assistant</h2>
                    <div class="opacity-75">Powered by Gemini</div>
                </div>
            </div>
        </div>

        <div id="chatBox" class="chat-box">
            <div class="bubble ai-bubble">
                <p>Hello! I am your <strong>University AI Assistant</strong>.</p>
                <p>You can ask me about your syllabus, programming, timetable concepts,
                faculty scheduling, laboratories, classrooms, proxy lectures, or general questions.</p>
            </div>
        </div>

        <div class="composer">
            <div class="row g-2 mb-3">
                <div class="col-md-8">
                    <label for="subjectSelect" class="form-label mb-1 fw-semibold">Use syllabus context</label>
                    <select id="subjectSelect" class="form-select">
                        <option value="0">General Assistant — no subject selected</option>
                        <?php
                        require_once __DIR__ . '/../../config/database.php';
                        $subjectResult = mysqli_query($conn, "SELECT subject_id, subject_name FROM subjects ORDER BY subject_name");
                        if ($subjectResult) {
                            while ($subject = mysqli_fetch_assoc($subjectResult)) {
                                echo '<option value="' . (int)$subject['subject_id'] . '">' .
                                     htmlspecialchars((string)$subject['subject_name']) . '</option>';
                            }
                        }
                        ?>
                    </select>
                </div>
                <div class="col-md-4 d-flex align-items-end">
                    <button id="newChatBtn" type="button" class="btn btn-outline-secondary w-100">
                        <i class="bi bi-arrow-counterclockwise"></i> New Chat
                    </button>
                </div>
            </div>
            <div class="d-flex flex-wrap gap-2 mb-3">
                <button class="btn btn-sm btn-outline-secondary suggestion" data-question="Explain how our university timetable system should avoid faculty and classroom conflicts.">Timetable conflicts</button>
                <button class="btn btn-sm btn-outline-secondary suggestion" data-question="List the selected syllabus topics first, then ask me which topic I want explained.">Explain topic</button>
                <button class="btn btn-sm btn-outline-secondary suggestion" data-question="Give me 5 important exam questions from the selected syllabus topics.">Exam questions</button>
                <button class="btn btn-sm btn-outline-secondary suggestion" data-question="Explain Genetic Algorithm based timetable generation in simple language.">GA timetable</button>
            </div>

            <div class="input-group">
                <textarea id="message" class="form-control" rows="2" placeholder="Ask Gemini anything..."></textarea>
                <button id="sendBtn" class="btn btn-primary px-4">
                    <span class="send-normal"><i class="bi bi-send"></i> Send</span>
                    <span class="send-loading"><span class="spinner-border spinner-border-sm me-1"></span> Generating...</span>
                </button>
            </div>
            <div id="status" class="small text-muted mt-2"></div>
        </div>
    </div>
</div>

<script>
let previousInteractionId = '';

const chatBox = document.getElementById('chatBox');
const messageBox = document.getElementById('message');
const sendBtn = document.getElementById('sendBtn');
const statusBox = document.getElementById('status');

function addBubble(text, type) {
    const bubble = document.createElement('div');
    bubble.className = 'bubble ' + (type === 'user' ? 'user-bubble' : 'ai-bubble');

    if (type === 'ai') {
        const html = (window.marked && window.DOMPurify)
            ? marked.parse(text || '', { gfm: true, breaks: true })
            : String(text || '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[c]));
        bubble.innerHTML = window.DOMPurify ? DOMPurify.sanitize(html) : html;
    } else {
        bubble.textContent = text;
    }

    chatBox.appendChild(bubble);
    chatBox.scrollTop = chatBox.scrollHeight;
    return bubble;
}

function addTypingBubble() {
    const bubble = document.createElement('div');
    bubble.className = 'bubble ai-bubble typing-bubble';
    bubble.innerHTML = '<span>Gemini is generating</span><span class="typing-dots"><span></span><span></span><span></span></span>';
    chatBox.appendChild(bubble);
    chatBox.scrollTop = chatBox.scrollHeight;
    return bubble;
}

function setLoading(loading) {
    sendBtn.disabled = loading;
    messageBox.disabled = loading;
    document.querySelectorAll('.suggestion').forEach(btn => btn.disabled = loading);
    sendBtn.classList.toggle('is-loading', loading);
}

async function sendMessage() {
    const message = messageBox.value.trim();
    if (!message || sendBtn.disabled) return;

    addBubble(message, 'user');
    messageBox.value = '';
    setLoading(true);
    statusBox.textContent = 'Connecting to Gemini...';

    const typingBubble = addTypingBubble();

    try {
        const response = await fetch('/admin/ai_assistant/chat.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            },
            body: JSON.stringify({
                message: message,
                previous_interaction_id: previousInteractionId,
                subject_id: Number(document.getElementById('subjectSelect').value || 0),
                stream: false
            })
        });

        const contentType = response.headers.get('content-type') || '';
        let data;

        if (contentType.includes('application/json')) {
            data = await response.json();
        } else {
            const text = await response.text();
            throw new Error(
                text.trim() || ('Unexpected server response (HTTP ' + response.status + ').')
            );
        }

        if (!response.ok || data.success === false) {
            throw new Error(data.message || ('Request failed (HTTP ' + response.status + ').'));
        }

        typingBubble.remove();

        const answer = String(data.message || '').trim();
        if (!answer) {
            throw new Error('The assistant returned an empty response.');
        }

        addBubble(answer, 'ai');

        if (data.interaction_id) {
            previousInteractionId = data.interaction_id;
        }

        if (Number(document.getElementById('subjectSelect').value || 0) > 0) {
            statusBox.textContent = data.syllabus_used
                ? 'Connected. Selected syllabus context loaded (' + (data.syllabus_context_chars || 0) + ' characters).'
                : 'Connected, but no syllabus topics were found for this subject. Check syllabus_units and syllabus_topics in the database.';
        } else {
            statusBox.textContent = 'Connected to Gemini. General Assistant mode.';
        }
    } catch (error) {
        if (typingBubble && typingBubble.isConnected) typingBubble.remove();
        addBubble('Error: ' + (error.message || 'Request failed.'), 'ai');
        statusBox.textContent = 'Connection error.';
    } finally {
        setLoading(false);
        messageBox.focus();
    }
}

sendBtn.addEventListener('click', sendMessage);

// Start a fresh Gemini interaction when the selected subject changes.
document.getElementById('subjectSelect').addEventListener('change', function() {
    previousInteractionId = '';
    statusBox.textContent = this.value === '0'
        ? 'General Assistant selected. No syllabus context will be used.'
        : 'Subject changed. New questions will use this subject syllabus if available.';
});

document.getElementById('newChatBtn').addEventListener('click', function() {
    previousInteractionId = '';
    chatBox.innerHTML = '<div class="bubble ai-bubble"><p><strong>New chat started.</strong></p><p>Select a subject if you want me to use its imported syllabus.</p></div>';
    statusBox.textContent = 'New chat.';
    messageBox.focus();
});

messageBox.addEventListener('keydown', function(event) {
    if (event.key === 'Enter' && !event.shiftKey) {
        event.preventDefault();
        sendMessage();
    }
});

document.querySelectorAll('.suggestion').forEach(button => {
    button.addEventListener('click', function() {
        messageBox.value = this.dataset.question;
        messageBox.focus();
    });
});
</script>
<?php if (!$isEmbedded): ?>
</body>
</html>
<?php endif; ?>
