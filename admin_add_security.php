<?php
session_start();
require_once 'auth.php';
require_once 'activity_log.php';

require_auth($conn, ['admin']);

header('Cache-Control: no-store');

$message = '';

$loggedName = $_SESSION['admin_username'] ?? 'Admin';

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function icon($name) {
  $paths = [
    'home'   => '<path d="M3 11l9-8 9 8"/><path d="M5 10v10h14V10"/>',
    'user'   => '<circle cx="12" cy="8" r="4"/><path d="M4 21c0-4.4 3.6-7 8-7s8 2.6 8 7"/>',
    'lock'   => '<rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V8a4 4 0 018 0v3"/>',
    'list'   => '<path d="M8 6h12M8 12h12M8 18h12M4 6h.01M4 12h.01M4 18h.01"/>',
    'chart'  => '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
    'logout' => '<path d="M9 21H5V3h4"/><path d="M16 17l5-5-5-5M21 12H9"/>',
  ];
  return '<svg viewBox="0 0 24 24" aria-hidden="true">' . $paths[$name] . '</svg>';
}

$positions = ['Security Personnel', 'Security Officer'];

$old = [
  'first_name' => '',
  'last_name'  => '',
  'username'   => '',
  'contact'    => '',
  'position'   => '',
];

if ($_SERVER["REQUEST_METHOD"] === "POST") {

  csrf_check();

  $old['first_name'] = trim($_POST['first_name'] ?? '');
  $old['last_name']  = trim($_POST['last_name'] ?? '');
  $old['username']   = trim($_POST['username'] ?? '');
  $old['contact']    = preg_replace('/[\s-]+/', '', trim($_POST['contact_number'] ?? ''));
  $old['position']   = trim($_POST['position'] ?? '');

  $first_name = $old['first_name'];
  $last_name  = $old['last_name'];
  $username   = $old['username'];
  $contact    = $old['contact'];
  $position   = $old['position'];

  if ($first_name === '' || mb_strlen($first_name) > 50 ||
      $last_name === ''  || mb_strlen($last_name) > 50) {

    $message = "❌ Enter a first and last name (up to 50 characters each).";

  } elseif (!preg_match('/^[A-Za-z0-9._-]{4,30}$/', $username)) {

    $message = "❌ Username must be 4 to 30 characters: letters, numbers, dot, dash or underscore.";

  } elseif (!preg_match('/^(09|\+639)\d{9}$/', $contact)) {

    $message = "❌ Enter a valid mobile number, for example 09XXXXXXXXX.";

  } elseif (!in_array($position, $positions, true)) {

    $message = "❌ Please select a valid position.";

  } else {

    $check = $conn->prepare("SELECT id FROM security WHERE username = ?");
    $check->bind_param("s", $username);
    $check->execute();
    $check->store_result();

    if ($check->num_rows > 0) {

      $message = "❌ Username already exists.";

    } else {

      $temp = generate_temp_password();
      $hash = password_hash($temp, PASSWORD_DEFAULT);

      $ok    = false;
      $errno = 0;

      try {
        $stmt = $conn->prepare("
          INSERT INTO security
          (first_name, last_name, username, role, password_hash, contact_number, status, must_change_password)
          VALUES (?, ?, ?, ?, ?, ?, 'ACTIVE', 1)
        ");
        $role = ($position === 'Security Officer') ? 'officer' : 'personnel';
        $stmt->bind_param("ssssss", $first_name, $last_name, $username, $role, $hash, $contact);
        $ok    = $stmt->execute();
        $errno = $stmt->errno;
      } catch (mysqli_sql_exception $e) {
        $errno = (int)$e->getCode();
        error_log('Add security account failed: ' . $e->getMessage());
      }

      if ($ok) {
        log_activity($conn, 'CREATE ACCOUNT', $username, $position, 'admin');
        $_SESSION['flash_temp'] = [
          'username' => $username,
          'password' => $temp,
          'context'  => 'created',
        ];
        audit_log($conn, "Created security account: " . $username);

        header("Location: manage_security.php");
        exit;
      }

      $message = ($errno === 1062)
        ? "❌ Username already exists."
        : "❌ Could not create the account. Please try again.";
    }
  }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Add Security Account</title>
<link rel="icon" type="image/png" href="logo.png">
<style>
* { box-sizing: border-box; margin: 0; padding: 0; }

:root { --gold: #f0b429; }

svg { fill: none; stroke: currentColor; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }

body {
  font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
  background: #fafbfd;
  min-height: 100vh;
  display: flex;
  color: #16233d;
}

/* ---------- Sidebar ---------- */
.sidebar { width: 220px; flex-shrink: 0; background: linear-gradient(180deg, #1c3a5e, #0f2440); border-right: 1px solid #0f2440; height: 100vh; position: sticky; top: 0; display: flex; flex-direction: column; align-items: stretch; padding: 24px 18px; gap: 12px; overflow-y: auto; }
.sidebar .logo { display: flex; flex-direction: column; align-items: center; gap: 10px; text-align: center; }
.sidebar .logo-text { display: flex; flex-direction: column; gap: 2px; }
.sidebar .logo-univ { font-size: 12px; font-weight: 700; line-height: 1.3; color: #fff; }
.sidebar .logo-campus { font-size: 11px; font-weight: 500; color: rgba(255,255,255,0.6); }
.sidebar .logo img { width: 44px; height: 44px; border-radius: 50%; object-fit: cover; }
.sidebar-divider { width: 100%; height: 1px; background: rgba(255,255,255,0.12); margin: 4px 0; }
.sidebar .nav-item { display: flex; align-items: center; gap: 14px; width: 100%; color: #fff; text-decoration: none; font-size: 14px; font-weight: 500; white-space: nowrap; }
.sidebar .nav-icon { width: 44px; height: 44px; border-radius: 12px; flex-shrink: 0; background: rgba(255,255,255,0.08); border: 1px solid rgba(255,255,255,0.12); display: flex; align-items: center; justify-content: center; transition: background .2s, border-color .2s, transform .2s; }
.sidebar .nav-icon svg { width: 20px; height: 20px; }
.sidebar .nav-label { color: rgba(255,255,255,0.85); overflow: hidden; text-overflow: ellipsis; }
.sidebar .nav-item:hover .nav-icon { background: rgba(240,180,41,0.18); border-color: var(--gold); transform: translateY(-1px); }
.sidebar .nav-item.active .nav-icon { background: rgba(240,180,41,0.25); border-color: var(--gold); }
.sidebar .nav-item.active .nav-label { color: #fff; font-weight: 600; }
.sidebar .nav-item:focus-visible { outline: 2px solid var(--gold); outline-offset: 2px; border-radius: 12px; }
.sidebar .user-divider { margin-top: auto; }
.sidebar-user { display: flex; align-items: center; gap: 12px; width: 100%; padding: 4px 0; }
.su-avatar { width: 40px; height: 40px; border-radius: 50%; flex-shrink: 0; display: flex; align-items: center; justify-content: center; background: rgba(169,196,232,0.15); border: 1px solid rgba(169,196,232,0.35); color: #a9c4e8; font-size: 15px; font-weight: 700; }
.su-text { display: flex; flex-direction: column; min-width: 0; }
.su-name { font-size: 13px; font-weight: 600; color: #a9c4e8; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.su-label { font-size: 10px; font-style: italic; color: rgba(169,196,232,0.6); margin-top: 1px; }

@media (max-width: 860px) {
  .sidebar { width: 64px; padding: 24px 10px; }
  .sidebar .nav-label, .sidebar .logo-text, .su-text { display: none; }
  .sidebar-user { justify-content: center; }
}

/* ---------- Main content ---------- */
.main {
  flex: 1;
  min-width: 0;
  min-height: 100vh;
  position: relative;
  display: flex;
  justify-content: center;
  align-items: center;
  overflow: hidden;
  padding: 16px;
}

.bg-logo {
  position: absolute;
  width: 520px;
  max-width: 90%;
  opacity: 0.04;
  filter: blur(2px);
  z-index: 0;
  pointer-events: none;
}

.box {
  position: relative;
  z-index: 1;
  width: 430px;
  max-width: 100%;
  max-height: calc(100vh - 32px);
  overflow-y: auto;
  padding: 34px;
  border-radius: 22px;
  background: #ffffff;
  border: 1px solid #dce4ef;
  box-shadow: 0 10px 40px rgba(22,58,94,0.12);
}

h3 {
  font-size: 24px;
  font-weight: 600;
  margin-bottom: 6px;
  color: #16233d;
}

.subtitle {
  font-size: 13px;
  color: #8a9bb5;
  margin-bottom: 24px;
}

.message {
  margin-bottom: 18px;
  padding: 12px;
  border-radius: 10px;
  font-size: 13px;
  background: #f4f7fb;
  border: 1px solid #dce4ef;
  color: #3c4a63;
}

.note {
  font-size: 12px;
  color: #6b7a94;
  background: #f4f7fb;
  border: 1px solid #dce4ef;
  border-radius: 10px;
  padding: 10px 12px;
  margin-bottom: 15px;
  line-height: 1.5;
}

.form-group {
  margin-bottom: 15px;
}

label {
  display: block;
  font-size: 12px;
  margin-bottom: 6px;
  color: #6b7a94;
}

input,
select {
  width: 100%;
  padding: 13px 14px;
  outline: none;
  border-radius: 12px;
  background: #f8fafc;
  border: 1px solid #dce4ef;
  color: #16233d;
  font-size: 14px;
  transition: 0.2s;
}

input:focus,
select:focus {
  border-color: #1c3a5e;
  background: #ffffff;
}

input::placeholder {
  color: #a3b3cc;
}

select option {
  background: #ffffff;
  color: #16233d;
}

.row {
  display: flex;
  gap: 12px;
}

.row .form-group {
  flex: 1;
}

.box button {
  width: 100%;
  padding: 14px;
  margin-top: 12px;
  border: 1px solid #1c3a5e;
  border-radius: 12px;
  background: #1c3a5e;
  color: #fff;
  font-size: 14px;
  font-weight: 600;
  cursor: pointer;
  transition: 0.2s;
}

.box button:hover {
  opacity: 0.85;
}

.back {
  margin-top: 18px;
  text-align: center;
}

.back a {
  text-decoration: none;
  font-size: 13px;
  color: #8a9bb5;
  transition: 0.2s;
}

.back a:hover {
  color: #1c3a5e;
}
</style>
</head>

<body>

<nav class="sidebar" aria-label="Main">
  <div class="logo">
    <img src="lego.png" alt="Logo">
    <div class="logo-text">
      <span class="logo-univ">Cebu Technological University</span>
      <span class="logo-campus">Main Campus</span>
    </div>
  </div>
  <div class="sidebar-divider"></div>
  <a class="nav-item" href="admin_dashboard.php" aria-label="Dashboard"><span class="nav-icon"><?= icon('home') ?></span><span class="nav-label">Dashboard</span></a>
  <a class="nav-item" href="users.php" aria-label="Users"><span class="nav-icon"><?= icon('user') ?></span><span class="nav-label">Users</span></a>
  <a class="nav-item active" href="manage_security.php" aria-label="Security Accounts" aria-current="page"><span class="nav-icon"><?= icon('lock') ?></span><span class="nav-label">Security Accounts</span></a>
  <a class="nav-item" href="admin_logs.php" aria-label="Access Logs"><span class="nav-icon"><?= icon('list') ?></span><span class="nav-label">Access Logs</span></a>
  <a class="nav-item" href="security_summary.php?from=admin" aria-label="Security Overview"><span class="nav-icon"><?= icon('chart') ?></span><span class="nav-label">Security Overview</span></a>
  <a class="nav-item" href="authentication_logs.php?from=admin" aria-label="Activity Logs"><span class="nav-icon"><?= icon('list') ?></span><span class="nav-label">Activity Logs</span></a>
  <div class="sidebar-divider user-divider"></div>
  <div class="sidebar-user" title="<?= h($loggedName) ?>">
    <span class="su-avatar"><?= h(strtoupper(substr($loggedName, 0, 1))) ?></span>
    <span class="su-text">
      <span class="su-name"><?= h($loggedName) ?></span>
      <span class="su-label">Administrator</span>
    </span>
  </div>
  <a class="nav-item" href="admin_logout.php" aria-label="Logout"><span class="nav-icon"><?= icon('logout') ?></span><span class="nav-label">Logout</span></a>
</nav>

<main class="main">

<img src="logo.png" class="bg-logo" alt="">

<div class="box">

  <h3>Create Security Account</h3>

  <p class="subtitle">
    Register and manage security personnel accounts.
  </p>

  <?php if ($message): ?>
    <div class="message"><?= htmlspecialchars($message) ?></div>
  <?php endif; ?>

  <form method="POST" autocomplete="off">

    <input type="hidden" name="csrf" value="<?= htmlspecialchars(csrf_token()) ?>">

    <div class="row">

      <div class="form-group">
        <label for="first_name">First Name</label>
        <input
          type="text"
          id="first_name"
          name="first_name"
          placeholder="Juan"
          maxlength="50"
          value="<?= htmlspecialchars($old['first_name']) ?>"
          required
        >
      </div>

      <div class="form-group">
        <label for="last_name">Last Name</label>
        <input
          type="text"
          id="last_name"
          name="last_name"
          placeholder="Dela Cruz"
          maxlength="50"
          value="<?= htmlspecialchars($old['last_name']) ?>"
          required
        >
      </div>

    </div>

    <div class="form-group">
      <label for="position">Position</label>
      <select id="position" name="position" required>
        <option value="" disabled <?= $old['position'] === '' ? 'selected' : '' ?>>Select position</option>
        <?php foreach ($positions as $p): ?>
          <option value="<?= htmlspecialchars($p) ?>" <?= $old['position'] === $p ? 'selected' : '' ?>>
            <?= htmlspecialchars($p) ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>

    <div class="form-group">
      <label for="contact_number">Contact Number</label>
      <input
        type="text"
        id="contact_number"
        name="contact_number"
        placeholder="09XXXXXXXXX"
        maxlength="14"
        value="<?= htmlspecialchars($old['contact']) ?>"
        required
      >
    </div>

    <div class="form-group">
      <label for="username">Username</label>
      <input
        type="text"
        id="username"
        name="username"
        placeholder="Enter username"
        maxlength="30"
        pattern="[A-Za-z0-9._\-]{4,30}"
        title="4 to 30 characters: letters, numbers, dot, dash or underscore"
        value="<?= htmlspecialchars($old['username']) ?>"
        required
      >
    </div>

    <div class="note">
      A temporary password is generated automatically when you create the account.
      You will see it once on the Manage Security page. The user must change it the first time they sign in.
    </div>

    <button type="submit">
      Create Security Account
    </button>

  </form>

  <div class="back">
  </div>

</div>

</main>

</body>
</html>