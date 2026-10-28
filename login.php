<?php
session_start();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Login | AI University Timetable</title>
<style>
:root{
    --navy:#0f172a;
    --navy-2:#172033;
    --blue:#2563eb;
    --blue-dark:#1d4ed8;
    --text:#f8fafc;
    --muted:#cbd5e1;
    --glass:rgba(15,23,42,.58);
    --glass-border:rgba(255,255,255,.14);
    --field:rgba(255,255,255,.075);
    --field-border:rgba(255,255,255,.16);
}
*{box-sizing:border-box}
body{
    margin:0;
    min-height:100vh;
    font-family:Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif;
    color:var(--text);
    display:flex;
    align-items:center;
    justify-content:center;
    padding:24px;
    overflow:hidden;
    background:
        radial-gradient(circle at 15% 20%,rgba(37,99,235,.30),transparent 34%),
        radial-gradient(circle at 85% 78%,rgba(99,102,241,.22),transparent 32%),
        radial-gradient(circle at 50% 120%,rgba(30,64,175,.24),transparent 42%),
        linear-gradient(135deg,#07111f 0%,#0f172a 48%,#14213d 100%);
}
body::before{
    content:"";
    position:fixed;
    inset:0;
    pointer-events:none;
    background:
        linear-gradient(rgba(255,255,255,.025) 1px,transparent 1px),
        linear-gradient(90deg,rgba(255,255,255,.025) 1px,transparent 1px);
    background-size:42px 42px;
    mask-image:linear-gradient(to bottom,rgba(0,0,0,.55),transparent);
}
.login-shell{
    width:100%;
    max-width:430px;
}
.login-card{
    position:relative;
    background:var(--glass);
    border:1px solid var(--glass-border);
    border-radius:24px;
    padding:34px;
    box-shadow:
        0 28px 80px rgba(0,0,0,.34),
        inset 0 1px 0 rgba(255,255,255,.10);
    backdrop-filter:blur(22px) saturate(125%);
    -webkit-backdrop-filter:blur(22px) saturate(125%);
}
.login-card::before{
    content:"";
    position:absolute;
    inset:1px;
    border-radius:23px;
    pointer-events:none;
    background:linear-gradient(
        135deg,
        rgba(255,255,255,.08),
        transparent 30%,
        transparent 70%,
        rgba(37,99,235,.07)
    );
}
.brand{
    position:relative;
    text-align:center;
    margin-bottom:28px;
}
.brand-logo{
    display:block;
    width:78px;
    height:78px;
    margin:0 auto 18px;
    object-fit:cover;
    border-radius:19px;
    border:1px solid rgba(147,197,253,.42);
    box-shadow:
        0 12px 28px rgba(37,99,235,.30),
        0 0 0 5px rgba(59,130,246,.08);
    background:#071a46;
}
.brand h1{
    margin:0;
    font-size:24px;
    line-height:1.2;
    font-weight:750;
    letter-spacing:-.4px;
    text-wrap:balance;
}
.brand p{
    margin:8px 0 0;
    color:var(--muted);
    font-size:14px;
}
.field{
    position:relative;
    margin-bottom:17px;
}
.field label{
    display:block;
    margin-bottom:7px;
    font-size:13px;
    font-weight:650;
    color:#e2e8f0;
}
.input,.select{
    width:100%;
    height:48px;
    padding:0 14px;
    border:1px solid var(--field-border);
    border-radius:11px;
    background:var(--field);
    color:#f8fafc;
    font-size:14px;
    outline:none;
    transition:border-color .18s,box-shadow .18s,background .18s;
}
.input::placeholder{color:#94a3b8}
.input:hover,.select:hover{
    background:rgba(255,255,255,.09);
}
.input:focus,.select:focus{
    border-color:rgba(96,165,250,.85);
    background:rgba(255,255,255,.10);
    box-shadow:0 0 0 4px rgba(37,99,235,.18);
}
.select option{
    background:#172033;
    color:#f8fafc;
}
.password-wrap{position:relative}
.password-wrap .input{padding-right:48px}
.toggle-password{
    position:absolute;
    right:10px;
    top:50%;
    transform:translateY(-50%);
    width:34px;
    height:34px;
    border:0;
    background:transparent;
    color:#cbd5e1;
    border-radius:8px;
    cursor:pointer;
}
.toggle-password:hover{
    background:rgba(255,255,255,.08);
    color:#fff;
}
.role-info{
    min-height:17px;
    margin-top:7px;
    color:#94a3b8;
    font-size:12px;
}
.login-button{
    position:relative;
    width:100%;
    height:48px;
    margin-top:6px;
    border:0;
    border-radius:11px;
    background:linear-gradient(135deg,var(--blue),#3b82f6);
    color:#fff;
    font-size:14px;
    font-weight:650;
    cursor:pointer;
    box-shadow:0 10px 24px rgba(37,99,235,.26);
    transition:transform .18s,box-shadow .18s,background .18s;
}
.login-button:hover{
    background:linear-gradient(135deg,var(--blue-dark),var(--blue));
    box-shadow:0 13px 28px rgba(37,99,235,.34);
    transform:translateY(-1px);
}
.login-button:active{
    transform:translateY(0);
}
.footer{
    text-align:center;
    margin-top:24px;
    color:#94a3b8;
    font-size:12px;
}
@media(max-width:520px){
    body{padding:16px}
    .login-card{
        padding:27px 22px;
        border-radius:19px;
    }
    .login-card::before{border-radius:18px}
    .brand h1{font-size:22px}
}
</style>
</head>
<body>
<main class="login-shell">
<section class="login-card">
<?php
$loginError = trim((string)($_SESSION['login_error'] ?? ''));
unset($_SESSION['login_error']);
?>

<div class="brand">
<img
    class="brand-logo"
    src="/university_timetable/assets/images/aitg-logo.png"
    alt="AITG — AI Timetable Generator logo"
    width="78"
    height="78"
>
<h1>AI University Timetable</h1>
<p>Secure access to your timetable system</p>
</div>

<?php if ($loginError !== ''): ?>
<div style="
    margin:0 0 18px;
    padding:12px 14px;
    border-radius:10px;
    background:rgba(239,68,68,.12);
    border:1px solid rgba(248,113,113,.28);
    color:#fecaca;
    font-size:13px;
    line-height:1.45;
">
    <?= htmlspecialchars($loginError, ENT_QUOTES, 'UTF-8') ?>
</div>
<?php endif; ?>

<form action="authenticate.php" method="POST" autocomplete="on">
<div class="field">
<label for="username">Email Address</label>
<input type="email" id="username" name="username" class="input" placeholder="Enter your email address" autocomplete="username" required>
</div>

<div class="field">
<label for="password">Password</label>
<div class="password-wrap">
<input type="password" id="password" name="password" class="input" placeholder="Enter your password" autocomplete="current-password" required>
<button type="button" class="toggle-password" id="togglePassword" aria-label="Show password">◉</button>
</div>
</div>

<div class="field">
<label for="role">Login As</label>
<select id="role" name="role" class="select" required>
<option value="">Select login type</option>
<option value="student">Student</option>
<option value="teacher">Teacher</option>
<option value="admin">Admin</option>
<option value="principal">Principal</option>
</select>
<div class="role-info" id="roleInfo">Select your account type.</div>
</div>

<button type="submit" class="login-button">Login</button>

<div style="
    text-align:center;
    margin-top:18px;
    font-size:13px;
    color:#94a3b8;
">
    Don't have an account?
    <a
        href="/university_timetable/create_user.php"
        style="
            color:#93c5fd;
            font-weight:650;
            text-decoration:none;
            margin-left:4px;
        "
    >Create an account</a>
</div>
</form>

<div class="footer">AI University Timetable System</div>
</section>
</main>

<script>
const role=document.getElementById("role"),info=document.getElementById("roleInfo");
const descriptions={
student:"Access your academic timetable and related information.",
teacher:"Access your teaching schedule and assigned classes.",
tr:"Access your division timetable and TR features.",
admin:"Manage the timetable system and administrative features.",
principal:"View university-wide schedules, reports and statistics."
};
role.addEventListener("change",function(){info.textContent=descriptions[this.value]||"Select your account type."});
document.getElementById("togglePassword").addEventListener("click",function(){
const p=document.getElementById("password");
if(p.type==="password"){p.type="text";this.textContent="●";this.setAttribute("aria-label","Hide password")}
else{p.type="password";this.textContent="◉";this.setAttribute("aria-label","Show password")}
});
</script>
</body>
</html>
