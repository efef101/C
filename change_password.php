<?php
session_start();
include 'db.php';

if (empty($_SESSION['pw_change_id'])) {
  header("Location: login.php");
  exit;
}

$id = (int)$_SESSION['pw_change_id'];
$error = '';

$q = $conn->prepare("SELECT id, username, role, password_hash, status FROM security WHERE id = ?");
$q->bind_param("i", $id);
$q->execute();
$user = $q->get_result()->fetch_assoc();
$q->close();

if (!$user || $user['status'] !== 'ACTIVE') {
  unset($_SESSION['pw_change_id']);
  header("Location: login.php");
  exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $new     = $_POST['new_password'] ?? '';
  $confirm = $_POST['confirm_password'] ?? '';

  if (strlen($new) < 8) {
    $error = "Password must be at least 8 characters.";
  } elseif (!preg_match('/[A-Z]/', $new)) {
    $error = "Password must contain at least one uppercase letter.";
  } elseif (!preg_match('/[0-9]/', $new)) {
    $error = "Password must contain at least one number.";
  } elseif (!preg_match('/[^A-Za-z0-9\s]/', $new)) {
    $error = "Password must contain at least one special character (for example ! @ # $ % &).";
  } elseif ($new !== $confirm) {
    $error = "Passwords do not match.";
  } elseif (password_verify($new, $user['password_hash'])) {
    $error = "Choose a different password from the temporary one.";
  } else {
    $hash = password_hash($new, PASSWORD_DEFAULT);
    $upd = $conn->prepare("UPDATE security SET password_hash = ?, must_change_password = 0 WHERE id = ?");
    $upd->bind_param("si", $hash, $id);
    $upd->execute();
    $upd->close();

    session_regenerate_id(true);
    unset($_SESSION['pw_change_id']);
    $username = $user['username'];
    $role     = $user['role'];                     
    $_SESSION['staff_ids'][$role] = (int)$user['id'];

    if ($role === 'admin') {
      $_SESSION['admin_logged_in'] = true;
      $_SESSION['admin_username']  = $username;
      $_SESSION['last_role']       = 'admin';
      sess_start($conn, 'admin', $username);
      $redirect = 'admin_dashboard.php';

    } elseif ($role === 'officer') {
      $_SESSION['officer_logged_in'] = true;
      $_SESSION['officer_username']  = $username;
      $_SESSION['username']          = $username;
      $_SESSION['last_role']         = 'officer';
      sess_start($conn, 'officer', $username);
      $redirect = 'officer_dashboard.php';

    } else {
      $_SESSION['security_logged_in'] = true;
      $_SESSION['security_username']  = $username;
      $_SESSION['username']           = $username;
      $_SESSION['last_role']          = 'security';
      sess_start($conn, 'security', $username);
      $redirect = 'dashboard.php';
    }

    header("Location: $redirect");
    exit;
  }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Change Password | CACS</title>
<link rel="icon" type="image/png" href="logo.png">

<style>
* { box-sizing: border-box; margin: 0; padding: 0; }

html, body {
  min-height: 100%;
  font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
  background: #fafbfd;
  color: #16233d;
}

body {
  position: relative;
  min-height: 100vh;
  display: flex;
  justify-content: center;
  align-items: center;
  padding: 24px 16px;
}

.background { position: fixed; inset: 0; z-index: 0; }
.background::before {
  content: '';
  position: absolute;
  inset: -30px;
  background:
    linear-gradient(rgba(15,36,64,0.58), rgba(15,36,64,0.84)),
    url('background (1).jpg') center/cover no-repeat;
  filter: blur(8px);
  transform: scale(1.08);
}

.card {
  position: relative;
  z-index: 1;
  width: 100%;
  max-width: 420px;
  background: rgba(255,255,255,0.97);
  border: 1px solid rgba(255,255,255,0.8);
  border-radius: 28px;
  padding: 38px 36px 34px;
  box-shadow: 0 15px 40px rgba(15,36,64,0.25), 0 0 35px rgba(88,130,190,0.10);
}

.top { text-align: center; margin-bottom: 24px; }
.top img { width: 64px; height: 64px; object-fit: contain; border-radius: 14px; margin-bottom: 18px; }
.top h1 { font-size: 24px; font-weight: 600; margin-bottom: 6px; }
.top p { font-size: 13.5px; line-height: 1.5; color: #8a9bb5; }

.error {
  margin-bottom: 18px;
  padding: 10px 14px;
  font-size: 13px;
  color: #9b2c2c;
  background: #fdecec;
  border: 1px solid #f3c4c4;
  border-radius: 12px;
}

.field { margin-bottom: 16px; }
.field label {
  display: block;
  margin-bottom: 8px;
  font-size: 12px;
  font-weight: 600;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  color: #8a9bb5;
}

.input-wrap { position: relative; }
.input-wrap .lead {
  position: absolute; left: 16px; top: 50%;
  width: 18px; height: 18px;
  transform: translateY(-50%);
  stroke: #9aabc2; fill: none; stroke-width: 1.8;
  stroke-linecap: round; stroke-linejoin: round;
  pointer-events: none;
}
.input-wrap input {
  width: 100%;
  height: 50px;
  padding: 0 48px 0 46px;
  font-size: 15px;
  font-family: inherit;
  color: #16233d;
  background: #f4f7fb;
  border: 1px solid #dce4ef;
  border-radius: 14px;
  outline: none;
  transition: border-color .2s, background .2s, box-shadow .2s;
}
.input-wrap input:focus {
  background: #fff;
  border-color: #1f3b63;
  box-shadow: 0 0 0 3px rgba(31,59,99,0.12);
}

.toggle {
  position: absolute; right: 8px; top: 50%;
  width: 36px; height: 36px;
  transform: translateY(-50%);
  display: flex; align-items: center; justify-content: center;
  background: none; border: none; border-radius: 10px;
  cursor: pointer; color: #9aabc2;
  transition: color .2s, background .2s;
}
.toggle:hover, .toggle:focus-visible { color: #315b96; background: #eef3fa; outline: none; }
.toggle svg { width: 20px; height: 20px; stroke: currentColor; fill: none; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }
.toggle .eye-open { display: none; }
.toggle.showing .eye-open { display: block; }
.toggle.showing .eye-closed { display: none; }

.meter { display: flex; gap: 6px; margin: 10px 0 0; }
.meter i { flex: 1; height: 5px; border-radius: 4px; background: #e3e9f2; transition: background .2s; }
.meter[data-level="1"] i:nth-child(-n+1) { background: #dc2626; }
.meter[data-level="2"] i:nth-child(-n+2) { background: #f59e0b; }
.meter[data-level="3"] i:nth-child(-n+3) { background: #84cc16; }
.meter[data-level="4"] i:nth-child(-n+4) { background: #16a34a; }
.meter-label { margin-top: 6px; font-size: 12px; color: #8a9bb5; min-height: 1.2em; }

.rules {
  list-style: none;
  margin: 4px 0 18px;
  padding: 12px 14px;
  background: #f4f7fb;
  border: 1px solid #dce4ef;
  border-radius: 12px;
  font-size: 12.5px;
  line-height: 1.5;
}
.rules li { display: flex; align-items: center; gap: 8px; padding: 3px 0; color: #6b7a94; transition: color .2s; }
.rules li .dot {
  width: 16px; height: 16px; flex-shrink: 0;
  border-radius: 50%;
  border: 1.5px solid #b7c3d6;
  display: flex; align-items: center; justify-content: center;
  transition: background .2s, border-color .2s;
}
.rules li .dot svg { width: 10px; height: 10px; stroke: #fff; fill: none; stroke-width: 3; stroke-linecap: round; stroke-linejoin: round; opacity: 0; }
.rules li.ok { color: #15803d; }
.rules li.ok .dot { background: #16a34a; border-color: #16a34a; }
.rules li.ok .dot svg { opacity: 1; }

.match { margin: -6px 0 16px; font-size: 12.5px; min-height: 1.2em; }
.match.ok  { color: #15803d; }
.match.bad { color: #b42318; }

.submit {
  width: 100%;
  height: 52px;
  font-size: 15px;
  font-weight: 700;
  font-family: inherit;
  color: #fff;
  background: #1f3b63;
  border: none;
  border-radius: 14px;
  cursor: pointer;
  transition: background .2s, transform .2s, box-shadow .2s, opacity .2s;
}
.submit:hover:not(:disabled) { background: #274a7b; transform: translateY(-1px); box-shadow: 0 8px 20px rgba(31,59,99,.3); }
.submit:focus-visible { outline: 3px solid rgba(31,59,99,.35); outline-offset: 2px; }
.submit:disabled { opacity: .45; cursor: not-allowed; }

@media (max-width: 480px) {
  .card { padding: 30px 22px 26px; border-radius: 24px; }
}
@media (prefers-reduced-motion: reduce) {
  * { transition: none !important; }
}
</style>
</head>
<body>

<div class="background"></div>

<div class="card">

  <div class="top">
    <img src="logo.png" alt="Cebu Technological University logo">
    <h1>Set a New Password</h1>
    <p>Your password was reset by the admin.<br>Choose your own to continue.</p>
  </div>

  <?php if ($error): ?>
    <div class="error" role="alert"><?= htmlspecialchars($error) ?></div>
  <?php endif; ?>

  <form method="POST" id="pwForm" autocomplete="off">

    <div class="field">
      <label for="new_password">New password</label>
      <div class="input-wrap">
        <svg class="lead" viewBox="0 0 24 24" aria-hidden="true">
          <rect x="4" y="10" width="16" height="10" rx="2"></rect>
          <path d="M8 10V7a4 4 0 0 1 8 0v3"></path>
        </svg>
        <input type="password" id="new_password" name="new_password" required minlength="8" autocomplete="new-password" placeholder="Enter new password" autofocus>
        <button type="button" class="toggle" data-target="new_password" aria-label="Show password">
          <svg class="eye-closed" viewBox="0 0 24 24" aria-hidden="true">
            <path d="M3 3l18 18"></path>
            <path d="M10.6 6.1A9.6 9.6 0 0 1 12 6c5 0 8.5 4 9.5 6a12.6 12.6 0 0 1-2.6 3.4"></path>
            <path d="M6.6 6.7A12.6 12.6 0 0 0 2.5 12c1 2 4.5 6 9.5 6a9.7 9.7 0 0 0 4-.9"></path>
            <path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"></path>
          </svg>
          <svg class="eye-open" viewBox="0 0 24 24" aria-hidden="true">
            <path d="M2.5 12c1-2 4.5-6 9.5-6s8.5 4 9.5 6c-1 2-4.5 6-9.5 6s-8.5-4-9.5-6z"></path>
            <circle cx="12" cy="12" r="3"></circle>
          </svg>
        </button>
      </div>
      <div class="meter" id="meter" data-level="0" aria-hidden="true"><i></i><i></i><i></i><i></i></div>
      <div class="meter-label" id="meterLabel" aria-live="polite"></div>
    </div>

    <ul class="rules" id="rules" aria-label="Password requirements">
      <li data-rule="len"><span class="dot"><svg viewBox="0 0 24 24"><path d="M5 12.5l4.5 4.5L19 7.5"></path></svg></span>At least 8 characters</li>
      <li data-rule="upper"><span class="dot"><svg viewBox="0 0 24 24"><path d="M5 12.5l4.5 4.5L19 7.5"></path></svg></span>At least one uppercase letter (A-Z)</li>
      <li data-rule="num"><span class="dot"><svg viewBox="0 0 24 24"><path d="M5 12.5l4.5 4.5L19 7.5"></path></svg></span>At least one number (0-9)</li>
      <li data-rule="special"><span class="dot"><svg viewBox="0 0 24 24"><path d="M5 12.5l4.5 4.5L19 7.5"></path></svg></span>At least one special character (! @ # $ % &amp; ...)</li>
    </ul>

    <div class="field">
      <label for="confirm_password">Confirm new password</label>
      <div class="input-wrap">
        <svg class="lead" viewBox="0 0 24 24" aria-hidden="true">
          <rect x="4" y="10" width="16" height="10" rx="2"></rect>
          <path d="M8 10V7a4 4 0 0 1 8 0v3"></path>
        </svg>
        <input type="password" id="confirm_password" name="confirm_password" required minlength="8" autocomplete="new-password" placeholder="Re-enter new password">
        <button type="button" class="toggle" data-target="confirm_password" aria-label="Show password">
          <svg class="eye-closed" viewBox="0 0 24 24" aria-hidden="true">
            <path d="M3 3l18 18"></path>
            <path d="M10.6 6.1A9.6 9.6 0 0 1 12 6c5 0 8.5 4 9.5 6a12.6 12.6 0 0 1-2.6 3.4"></path>
            <path d="M6.6 6.7A12.6 12.6 0 0 0 2.5 12c1 2 4.5 6 9.5 6a9.7 9.7 0 0 0 4-.9"></path>
            <path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"></path>
          </svg>
          <svg class="eye-open" viewBox="0 0 24 24" aria-hidden="true">
            <path d="M2.5 12c1-2 4.5-6 9.5-6s8.5 4 9.5 6c-1 2-4.5 6-9.5 6s-8.5-4-9.5-6z"></path>
            <circle cx="12" cy="12" r="3"></circle>
          </svg>
        </button>
      </div>
    </div>
    <div class="match" id="match" aria-live="polite"></div>

    <button type="submit" class="submit" id="submitBtn">Save and continue</button>
  </form>
</div>

<script>
(function () {
  var pw = document.getElementById('new_password');
  var cf = document.getElementById('confirm_password');
  var btn = document.getElementById('submitBtn');
  var meter = document.getElementById('meter');
  var meterLabel = document.getElementById('meterLabel');
  var matchEl = document.getElementById('match');
  var items = {};
  document.querySelectorAll('#rules li').forEach(function (li) { items[li.dataset.rule] = li; });

  document.querySelectorAll('.toggle').forEach(function (t) {
    t.addEventListener('click', function () {
      var input = document.getElementById(t.dataset.target);
      var show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      t.classList.toggle('showing', show);
      t.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
      input.focus();
    });
  });

  function check() {
    var v = pw.value;
    var r = {
      len:     v.length >= 8,
      upper:   /[A-Z]/.test(v),
      num:     /[0-9]/.test(v),
      special: /[^A-Za-z0-9\s]/.test(v)
    };
    var met = 0;
    Object.keys(r).forEach(function (k) {
      items[k].classList.toggle('ok', r[k]);
      if (r[k]) met++;
    });

    meter.dataset.level = v ? met : 0;
    meterLabel.textContent = !v ? '' : (['', 'Weak', 'Fair', 'Good', 'Strong'][met] || 'Weak');

    var allOk = met === 4;
    var same = cf.value !== '' && cf.value === v;

    if (cf.value === '') { matchEl.textContent = ''; matchEl.className = 'match'; }
    else if (same)       { matchEl.textContent = 'Passwords match.'; matchEl.className = 'match ok'; }
    else                 { matchEl.textContent = 'Passwords do not match yet.'; matchEl.className = 'match bad'; }

    btn.disabled = !(allOk && same);
  }

  pw.addEventListener('input', check);
  cf.addEventListener('input', check);
  btn.disabled = true;   
  check();
})();
</script>

</body>
</html>