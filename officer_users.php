<?php
session_start();
include 'db.php';
include_once 'auth.php';
require_once 'activity_log.php';

require_auth($conn, ['officer']);

$loggedName = '';
if (!empty($_SESSION['admin_username']))        { $loggedName = $_SESSION['admin_username']; }
elseif (!empty($_SESSION['officer_username']))  { $loggedName = $_SESSION['officer_username']; }
if ($loggedName === '') { $loggedName = !empty($_SESSION['admin_logged_in']) ? 'Admin' : (!empty($_SESSION['officer_logged_in']) ? 'Officer' : 'Staff'); }
if (empty($_SESSION['admin_username']) && !empty($_SESSION['officer_username'])) { $loggedName = auth_full_name($conn, 'officer') ?: $loggedName; }

require_once __DIR__ . '/gate_rules.php';
gate_rules_install($conn);
$tab = (($_GET['tab'] ?? '') === 'schedule') ? 'schedule' : 'users';
$schedOk = $_SESSION['sched_ok'] ?? ''; $schedErr = $_SESSION['sched_err'] ?? '';
unset($_SESSION['sched_ok'], $_SESSION['sched_err']);

// ---- Semesters and holidays (only the officer edits these) ----
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['sched'])) {
  $ok = ''; $err = '';
  if (!hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) {
    $err = 'Session expired. Reload the page.';
  } else {
    $do = (string)$_POST['sched'];
    $validDate = function ($d) { $x = DateTime::createFromFormat('Y-m-d', (string)$d); return $x && $x->format('Y-m-d') === $d; };
    // Checks the fields of a semester; returns an error message or ''
    $checkSem = function ($nm, $sd, $ed, $eo, $ec) use ($validDate) {
      if ($nm === '' || mb_strlen($nm) > 100) return 'Enter the semester name.';
      if (!$validDate($sd) || !$validDate($ed)) return 'Enter a valid start date and end date.';
      if ($ed < $sd) return 'The end date must be on or after the start date.';
      if ($eo !== '') {
        if (!$validDate($eo)) return 'Enter a valid date for when enrollment opens, or leave it empty.';
        if ($eo >= $sd) return 'Enrollment must open before the semester starts.';
      }
      if ($ec !== '') {
        if (!$validDate($ec)) return 'Enter a valid date for when enrollment closes, or leave it empty.';
        if ($ec < $sd || $ec > $ed) return 'Enrollment must close between the start date and the end date.';
      }
      return '';
    };
    try {
      if ($do === 'add_semester' || $do === 'edit_semester') {
        $nm = trim((string)($_POST['name'] ?? '')); $sd = (string)($_POST['start_date'] ?? ''); $ed = (string)($_POST['end_date'] ?? '');
        $eo = trim((string)($_POST['enroll_open'] ?? '')); $ec = trim((string)($_POST['enroll_close'] ?? ''));
        $err = $checkSem($nm, $sd, $ed, $eo, $ec);
        if ($err === '' && $do === 'add_semester') {
          $q = $conn->prepare("INSERT INTO semesters (name, start_date, end_date, enroll_open, enroll_close) VALUES (?, ?, ?, NULLIF(?, ''), NULLIF(?, ''))");
          $q->bind_param('sssss', $nm, $sd, $ed, $eo, $ec); $q->execute(); $q->close();
          $ok = "Semester added: $nm.";
          log_activity($conn, 'ADD SEMESTER', $nm, "$sd to $ed" . ($eo !== '' ? ", enrollment opens $eo" : '') . ($ec !== '' ? ", closes $ec" : ''), 'officer');
        } elseif ($err === '') {
          $sid = (int)($_POST['id'] ?? 0);
          $q = $conn->prepare("UPDATE semesters SET name = ?, start_date = ?, end_date = ?, enroll_open = NULLIF(?, ''), enroll_close = NULLIF(?, '') WHERE id = ?");
          $q->bind_param('sssssi', $nm, $sd, $ed, $eo, $ec, $sid); $q->execute(); $q->close();
          $ok = "Semester updated: $nm.";
          log_activity($conn, 'EDIT SEMESTER', $nm, "$sd to $ed" . ($eo !== '' ? ", enrollment opens $eo" : '') . ($ec !== '' ? ", closes $ec" : ''), 'officer');
        }
      } elseif ($do === 'del_semester') {
        $sid = (int)($_POST['id'] ?? 0);
        $q = $conn->prepare("SELECT name FROM semesters WHERE id = ?"); $q->bind_param('i', $sid); $q->execute();
        $row = $q->get_result()->fetch_assoc(); $q->close();
        if (!$row) $err = 'Semester not found.';
        else {
          $q = $conn->prepare("DELETE FROM semester_enrollments WHERE semester_id = ?"); $q->bind_param('i', $sid); $q->execute(); $q->close();
          $q = $conn->prepare("DELETE FROM semesters WHERE id = ?"); $q->bind_param('i', $sid); $q->execute(); $q->close();
          $ok = 'Semester deleted: ' . $row['name'] . '.';
          log_activity($conn, 'DELETE SEMESTER', $row['name'], '', 'officer');
        }
      } elseif ($do === 'add_holiday') {
        $nm = trim((string)($_POST['name'] ?? '')); $d = (string)($_POST['hdate'] ?? '');
        if ($nm === '' || mb_strlen($nm) > 150) $err = 'Enter the holiday name.';
        elseif (!$validDate($d)) $err = 'Enter a valid date.';
        else {
          $q = $conn->prepare("INSERT INTO holidays (hdate, name) VALUES (?, ?)");
          $q->bind_param('ss', $d, $nm); $q->execute(); $q->close();
          $ok = "Holiday added: $nm ($d).";
          log_activity($conn, 'ADD HOLIDAY', $nm, $d, 'officer');
        }
      } elseif ($do === 'del_holiday') {
        $d = (string)($_POST['hdate'] ?? '');
        $q = $conn->prepare("DELETE FROM holidays WHERE hdate = ?"); $q->bind_param('s', $d); $q->execute(); $q->close();
        $ok = 'Holiday deleted.';
        log_activity($conn, 'DELETE HOLIDAY', $d, '', 'officer');
      } elseif ($do === 'set_enforce') {
        $on = isset($_POST['enforce']) ? '1' : '0';
        gate_set($conn, 'enforce_enrollment', $on);
        $ok = $on === '1' ? 'Students who are not enrolled this semester will now be denied at the gate.' : 'Enrollment check turned off. Only holidays are enforced.';
        log_activity($conn, 'GATE ENROLLMENT CHECK', $on === '1' ? 'ON' : 'OFF', '', 'officer');
      }
    } catch (mysqli_sql_exception $e) {
      $err = ((int)$e->getCode() === 1062) ? 'That semester name or holiday date already exists.' : 'Could not save. Try again.';
      if ((int)$e->getCode() !== 1062) error_log('officer schedule: ' . $e->getMessage());
    } catch (Throwable $e) {
      error_log('officer schedule: ' . $e->getMessage());
      $err = 'Could not save. Try again.';
    }
  }
  $_SESSION['sched_ok'] = $ok; $_SESSION['sched_err'] = $err;
  header('Location: officer_users.php?tab=schedule');
  exit;
}

if (isset($_GET['undo_alumni'])) {
  $id = intval($_GET['undo_alumni']);
  $who = $conn->prepare("SELECT id_number, first_name, last_name, role FROM people WHERE id=?");
  $who->bind_param("i", $id);
  $who->execute();
  $wr = $who->get_result()->fetch_assoc();
  if ($wr && strtolower($wr['role']) === 'alumni' && can_undo_alumni($conn, $wr['id_number'])) {
    // Move the person back from the alumni table to the students table
    $conn->begin_transaction();
    try {
      $stmt = $conn->prepare("UPDATE people SET role='student' WHERE id=?");
      $stmt->bind_param("i", $id);
      $stmt->execute();
      $mv = $conn->prepare("REPLACE INTO students (person_id, course_id) SELECT person_id, course_id FROM alumni WHERE person_id=?");
      $mv->bind_param("i", $id);
      $mv->execute();
      $add = $conn->prepare("INSERT IGNORE INTO students (person_id) VALUES (?)");
      $add->bind_param("i", $id);
      $add->execute();
      $del = $conn->prepare("DELETE FROM alumni WHERE person_id=?");
      $del->bind_param("i", $id);
      $del->execute();
      $conn->commit();
    } catch (Throwable $e) {
      $conn->rollback();
      error_log("undo alumni failed: " . $e->getMessage());
      header("Location: officer_users.php");
      exit;
    }
    log_activity($conn, 'UNDO ALUMNI', trim($wr['first_name'] . ' ' . $wr['last_name']), 'ID ' . $wr['id_number'], 'officer');
  }
  header("Location: officer_users.php");
  exit;
}

$result = $conn->query("SELECT p.* FROM people p WHERE EXISTS (SELECT 1 FROM face_data fd WHERE fd.person_id = p.id AND fd.descriptor IS NOT NULL AND fd.descriptor <> '') ORDER BY p.last_name, p.first_name");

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
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Registered Users</title>
<link rel="icon" type="image/png" href="logo.png">

<script src="https://cdnjs.cloudflare.com/ajax/libs/jsbarcode/3.11.5/JsBarcode.all.min.js"></script>

<style>
* { box-sizing: border-box; margin: 0; padding: 0; }

:root {
  --ink: #16233d;
  --navy: #1c3a5e;
  --line: #dce4ef;
  --muted: #8a9bb5;
  --gold: #f0b429;
  --gold-soft: #fffdf5;
  --gold-glow: 0 8px 24px rgba(240,180,41,0.25);
}

body {
  font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
  background: #fafbfd;
  min-height: 100vh;
  display: flex;
  color: var(--ink);
}

svg { fill: none; stroke: currentColor; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }

.sidebar {
  width: 220px;
  flex-shrink: 0;
  background: linear-gradient(180deg, #1c3a5e, #0f2440);
  border-right: 1px solid #0f2440;
  height: 100vh;
  position: sticky;
  top: 0;
  display: flex;
  flex-direction: column;
  align-items: stretch;
  padding: 24px 18px;
  gap: 12px;
}

.sidebar .logo { display: flex; flex-direction: column; align-items: center; gap: 10px; text-align: center; }
.sidebar .logo-text { display: flex; flex-direction: column; gap: 2px; }
.sidebar .logo-univ { font-size: 12px; font-weight: 700; line-height: 1.3; color: #fff; }
.sidebar .logo-campus { font-size: 11px; font-weight: 500; color: rgba(255,255,255,0.6); }

.sidebar .logo img { width: 44px; height: 44px; border-radius: 50%; object-fit: cover; }

.sidebar-divider { width: 100%; height: 1px; background: rgba(255,255,255,0.12); margin: 4px 0; }

.sidebar .nav-item {
  display: flex; align-items: center; gap: 14px;
  width: 100%;
  color: #fff; text-decoration: none;
  font-size: 14px; font-weight: 500; white-space: nowrap;
  position: relative;
}

.sidebar .nav-icon {
  width: 44px; height: 44px; border-radius: 12px; flex-shrink: 0;
  background: rgba(255,255,255,0.08);
  border: 1px solid rgba(255,255,255,0.12);
  display: flex; align-items: center; justify-content: center;
  transition: background .2s, border-color .2s, transform .2s;
}
.sidebar .nav-icon svg { width: 20px; height: 20px; }

.sidebar .nav-label { color: rgba(255,255,255,0.85); overflow: hidden; text-overflow: ellipsis; }

.sidebar .nav-item:hover .nav-icon {
  background: rgba(240,180,41,0.18);
  border-color: var(--gold);
  transform: translateY(-1px);
}
.sidebar .nav-item.active .nav-icon {
  background: rgba(240,180,41,0.25);
  border-color: var(--gold);
}
.sidebar .nav-item.active .nav-label { color: #fff; font-weight: 600; }
.sidebar .nav-item:focus-visible { outline: 2px solid var(--gold); outline-offset: 2px; border-radius: 12px; }
.sidebar .user-divider { margin-top: auto; }
.sidebar-user { display: flex; align-items: center; gap: 12px; width: 100%; padding: 4px 0; }
.su-avatar { width: 40px; height: 40px; border-radius: 50%; flex-shrink: 0; display: flex; align-items: center; justify-content: center; background: rgba(169,196,232,0.15); border: 1px solid rgba(169,196,232,0.35); color: #a9c4e8; font-size: 15px; font-weight: 700; }
.su-text { display: flex; flex-direction: column; min-width: 0; }
.su-name { font-size: 13px; font-weight: 600; color: #a9c4e8; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.su-label { font-size: 10px; font-style: italic; color: rgba(169,196,232,0.6); margin-top: 1px; }
.sidebar .logout-item { margin-top: 0; }
.sidebar-user { text-decoration: none; border-radius: 12px; transition: background .2s; }
.sidebar-user:hover .su-avatar { border-color: var(--gold); background: rgba(240,180,41,0.18); }
.sidebar-user:hover .su-name, .sidebar-user:focus-visible .su-name { color: #fff; }
.sidebar-user:focus-visible { outline: 2px solid var(--gold); outline-offset: 2px; }

.main { flex: 1; min-width: 0; padding: 32px; }
.header { display: flex; justify-content: space-between; align-items: center; gap: 16px; flex-wrap: wrap; margin-bottom: 28px; }
.header-left h1 { font-size: 22px; font-weight: 600; }
.header-left p { font-size: 13px; color: var(--muted); margin-top: 4px; }

.btn {
  display: inline-block;
  text-decoration: none;
  padding: 11px 20px;
  border-radius: 12px;
  border: 1px solid var(--line);
  background: #fff;
  color: var(--ink);
  font-size: 13px; font-weight: 600;
  font-family: inherit;
  cursor: pointer;
  transition: transform .15s, background .15s, border-color .15s, box-shadow .15s;
}
.btn:hover {
  transform: translateY(-2px);
  background: var(--gold-soft);
  border-color: var(--gold);
  box-shadow: var(--gold-glow);
}
.btn:focus-visible { outline: 2px solid var(--gold); outline-offset: 2px; }
.btn-sm { padding: 8px 14px; font-size: 12px; }

.container {
  background: #fff;
  border-radius: 14px;
  border: 1px solid var(--line);
  box-shadow: 0 1px 3px rgba(22,58,94,0.05);
  overflow: hidden;
}
.empty { text-align: center; padding: 40px; color: #b7c3d6; font-size: 13px; }

@media (max-width: 860px) {
  .sidebar { width: 64px; padding: 24px 10px; }
  .sidebar .nav-label { display: none; }
  .sidebar .logo-text { display: none; }
  .su-text { display: none; }
  .sidebar-user { justify-content: center; }
  .sidebar .logo img { width: 40px; height: 40px; }

  .nav-item::after {
    content: attr(data-tip);
    position: absolute; left: 54px;
    background: var(--ink); color: #fff;
    font-size: 11px; padding: 4px 10px; border-radius: 6px; white-space: nowrap;
    border: 1px solid rgba(255,255,255,0.1);
    opacity: 0; pointer-events: none; transition: opacity .15s; z-index: 100;
  }
  .nav-item:hover::after, .nav-item:focus-visible::after { opacity: 1; }
  .main { padding: 20px; }
}
@media (prefers-reduced-motion: reduce) {
  .btn, .sidebar .nav-icon { transition: none; }
}

.table-scroll { overflow-x: auto; }
table { width: 100%; border-collapse: collapse; }
th {
  text-align: left; padding: 16px 18px;
  font-size: 11px; color: #96a6c0;
  text-transform: uppercase; letter-spacing: 0.06em;
  border-bottom: 1px solid #eef2f8; background: #f4f7fb;
}
td {
  padding: 16px 18px; border-bottom: 1px solid #eef2f8;
  font-size: 13px; color: #3c4a63; vertical-align: middle;
}
tr:hover td { color: var(--ink); background: #f7fafd; }
.badge { display: inline-block; padding: 3px 12px; border-radius: 20px; font-size: 11px; font-weight: 600; text-transform: uppercase; }

.student { background: #eef3fa; color: #1c3a5e; }
.faculty { background: #f3ecfb; color: #7c3aed; }
.staff   { background: #e8f8ef; color: #16a34a; }
.alumni  { background: #fdf1d8; color: #d97706; }
.visitor { background: #eef2f8; color: #6b7a94; }

.barcode-box {
  background: #fff; border-radius: 10px; padding: 10px;
  display: inline-flex; justify-content: center; align-items: center;
  border: 1px solid #eef2f8;
}
.barcode { max-width: 180px; }

.action-btn { background: #fdf1d8; color: #b4650a; border-color: #f0d79a; }
.action-btn:hover { background: #fbe6b8; border-color: var(--gold); }
.muted-text { color: var(--muted); font-size: 12px; }

.filters { display: flex; flex-wrap: wrap; gap: 10px; margin-bottom: 16px; }
.filters input, .filters select {
  background: #fff; border: 1px solid var(--line); border-radius: 10px;
  color: var(--ink); font-family: inherit; font-size: 13px; padding: 9px 14px;
  outline: none; transition: border-color .2s, box-shadow .2s;
}
.filters input { flex: 1; min-width: 200px; }
.filters input::placeholder { color: #9aa9c2; }
.filters input:focus, .filters select:focus { border-color: var(--gold); box-shadow: var(--gold-glow); }
.filters .btn { padding: 9px 16px; font-weight: 500; color: #6b7a94; white-space: nowrap; }

.count-bar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px; margin-bottom: 12px; font-size: 13px; color: #6b7a94; }
.count-bar b { color: var(--ink); }
.count-pills { display: flex; flex-wrap: wrap; gap: 8px; }
.count-pills .badge { text-transform: none; }

@media (max-width: 900px) { table { min-width: 950px; } }

.tabs { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 18px; }
.tab { text-decoration: none; padding: 9px 18px; border-radius: 20px; border: 1px solid var(--line); background: #fff; color: #6b7a94; font-size: 13px; font-weight: 600; }
.tab:hover { border-color: var(--gold); }
.tab.on { background: var(--navy); border-color: var(--navy); color: #fff; }
.alert { margin-bottom: 18px; padding: 12px 16px; font-size: 13px; border-radius: 12px; }
.alert.err { color: #9b2c2c; background: #fdecec; border: 1px solid #f3c4c4; }
.alert.ok { color: #1d5e36; background: #e8f6ee; border: 1px solid #bfe3cd; }
.sec-title { font-size: 15px; font-weight: 700; margin: 0 0 4px; }
.sec-sub { font-size: 12.5px; color: var(--muted); margin: 0 0 12px; line-height: 1.5; }
.panel { background: #fff; border: 1px solid var(--line); border-radius: 14px; padding: 18px; margin-bottom: 20px; box-shadow: 0 1px 3px rgba(22,58,94,0.05); }
.panel .container { box-shadow: none; margin-bottom: 14px; }
.sform { display: flex; flex-wrap: wrap; gap: 10px; align-items: flex-end; }
.sform label { display: flex; flex-direction: column; gap: 4px; font-size: 12px; color: #6b7a94; font-weight: 600; }
.sform input[type=text], .sform input[type=date] { padding: 9px 12px; border: 1px solid var(--line); border-radius: 10px; font-family: inherit; font-size: 13px; color: var(--ink); }
.sform input[type=text] { min-width: 220px; }
.sform .check { flex-direction: row; align-items: center; gap: 10px; font-size: 14px; color: var(--ink); font-weight: 500; }
.sform .check input { width: 18px; height: 18px; accent-color: var(--navy); }
.sform .hint { font-weight: 400; color: #9aa9c2; }
.status-pill { display: inline-block; padding: 3px 12px; border-radius: 20px; font-size: 12px; font-weight: 600; }
.status-pill.go { background: #e8f8ef; color: #16a34a; } .status-pill.stop { background: #fdeaea; color: #b42318; } .status-pill.info { background: #eef3fa; color: #1c3a5e; }
.past td { opacity: .5; }
.linkbtn { background: none; border: 0; color: #b42318; font-size: 12px; font-weight: 600; text-decoration: underline; cursor: pointer; font-family: inherit; }
.linkbtn.blue { color: #2f6fd6; }
.editrow td { background: #f7fafd; padding: 14px 18px; }
.rowact { display: flex; gap: 12px; align-items: center; }
.rowact form { margin: 0; }
</style>
</head>
<body>

<nav class="sidebar" aria-label="Main">
  <div class="logo">
    <img src="lego.png" alt="Lego">
    <div class="logo-text">
      <span class="logo-univ">Cebu Technological University</span>
      <span class="logo-campus">Main Campus</span>
    </div>
  </div>
  <div class="sidebar-divider"></div>
    <a class="nav-item" href="officer_dashboard.php" data-tip="Dashboard" aria-label="Dashboard"><span class="nav-icon"><?= icon('home') ?></span><span class="nav-label">Dashboard</span></a>
  <a class="nav-item active" aria-current="page" href="officer_users.php" data-tip="Users" aria-label="Users"><span class="nav-icon"><?= icon('user') ?></span><span class="nav-label">Users</span></a>
  <a class="nav-item" href="officer_security.php" data-tip="Security Accounts" aria-label="Security Accounts"><span class="nav-icon"><?= icon('lock') ?></span><span class="nav-label">Security Accounts</span></a>
  <a class="nav-item" href="officer_logs.php" data-tip="Access Logs" aria-label="Access Logs"><span class="nav-icon"><?= icon('list') ?></span><span class="nav-label">Access Logs</span></a>
  <a class="nav-item" href="security_summary.php?from=officer" data-tip="Security Overview" aria-label="Security Overview"><span class="nav-icon"><?= icon('chart') ?></span><span class="nav-label">Security Overview</span></a>
  <div class="sidebar-divider user-divider"></div>
  <a class="sidebar-user" href="officer_profile.php" title="My profile" style="text-decoration:none;">
    <span class="su-avatar"><?= htmlspecialchars(strtoupper(substr($loggedName, 0, 1))) ?></span>
    <span class="su-text">
      <span class="su-name"><?= htmlspecialchars($loggedName) ?></span>
      <span class="su-label">Security Officer</span>
    </span>
  </a>
  <a class="nav-item logout-item" href="officer_logout.php" data-tip="Logout" aria-label="Logout"><span class="nav-icon"><?= icon('logout') ?></span><span class="nav-label">Logout</span></a>
</nav>

<!-- MAIN -->
<main class="main">

  <div class="header">
    <div class="header-left">
      <h1><?= $tab === 'schedule' ? 'Semesters and holidays' : 'Registered Users' ?></h1>
      <p><?= $tab === 'schedule' ? 'Set when students can enter and which days the gate is closed.' : 'Manage and view all registered campus members.' ?></p>
    </div>
  </div>

  <div class="tabs">
    <a class="tab <?= $tab === 'users' ? 'on' : '' ?>" href="officer_users.php"<?= $tab === 'users' ? ' aria-current="page"' : '' ?>>Users</a>
    <a class="tab <?= $tab === 'schedule' ? 'on' : '' ?>" href="officer_users.php?tab=schedule"<?= $tab === 'schedule' ? ' aria-current="page"' : '' ?>>Semesters &amp; holidays</a>
  </div>

<?php if ($tab === 'users'): ?>
  <div class="filters">
    <input type="text" id="searchBox" placeholder="Search by name or ID..." oninput="applyFilters()">
    <select id="roleFilter" onchange="applyFilters()">
      <option value="">All Roles</option>
      <option value="student">Student</option>
      <option value="faculty">Faculty</option>
      <option value="staff">Staff</option>
      <option value="alumni">Alumni</option>
    </select> 
    <button type="button" class="btn" onclick="clearFilters()">✕ Clear</button>
  </div>

  <div class="count-bar" aria-live="polite">
    <span>Showing <b id="countShown">0</b> of <b id="countTotal">0</b> users</span>
    <span class="count-pills">
      <span class="badge student">Students: <b id="cStudent">0</b></span>
      <span class="badge faculty">Faculty: <b id="cFaculty">0</b></span>
      <span class="badge staff">Staff: <b id="cStaff">0</b></span>
      <span class="badge alumni">Alumni: <b id="cAlumni">0</b></span>
    </span>
  </div>

    <div class="container">
      <div class="table-scroll">
        <table>
          <tr>
            <th>ID</th>
            <th>Name</th>
            <th>Role</th>
            <th>Barcode</th>
          </tr>

          <?php if ($result->num_rows > 0): ?>
            <?php while ($row = $result->fetch_assoc()): ?>
            <?php $roleLc = strtolower($row['role']);
                  $fullName = implode(' ', array_filter([$row['first_name'], $row['middle_name'] ?? '', $row['last_name']], fn($x) => trim((string)$x) !== '')); ?>
            <tr class="data-row" data-name="<?= htmlspecialchars(strtolower($fullName)) ?>" data-id="<?= htmlspecialchars(strtolower($row['id_number'])) ?>" data-role="<?= htmlspecialchars($roleLc) ?>">
              <td><?= htmlspecialchars($row['id_number']) ?></td>
              <td><button type="button" class="pname" data-idn="<?= htmlspecialchars($row['id_number']) ?>" title="View all details"><?= htmlspecialchars($fullName) ?></button></td>
              <td>
                <span class="badge <?= htmlspecialchars($roleLc) ?>">
                  <?= htmlspecialchars($row['role']) ?>
                </span>
              </td>
              <td>
                <div class="barcode-box">
                  <svg class="barcode" data-code="<?= htmlspecialchars($row['id_number']) ?>"></svg>
                </div>
              </td>
            </tr>
            <?php endwhile; ?>
          <?php else: ?>
            <tr><td colspan="4" class="empty">No registered users found.</td></tr>
          <?php endif; ?>
        </table>
      </div>
    </div>

  <p class="empty" id="noMatch" style="display:none;">No users match your search.</p>
<?php else:
  $sems = gate_semesters($conn);
  $hols = gate_holidays($conn);
  $today = gate_today();
  $enforce = gate_get($conn, 'enforce_enrollment', '0') === '1';
  $holToday = null; foreach ($hols as $hh) { if ($hh['hdate'] === $today) $holToday = $hh; }
  $win = gate_windows($sems, $today);
  $enrollCounts = [];
  $ec = $conn->query("SELECT semester_id, COUNT(*) AS n FROM semester_enrollments GROUP BY semester_id");
  while ($ec && $r = $ec->fetch_assoc()) $enrollCounts[(int)$r['semester_id']] = (int)$r['n'];
  $csrf = htmlspecialchars(csrf_token());
  $fmtD = fn($d) => date('M j, Y', strtotime($d));
  $names = fn($list) => htmlspecialchars(implode(', ', array_column($list, 'name')));
?>
  <?php if ($schedOk): ?><div class="alert ok" role="status"><?= htmlspecialchars($schedOk) ?></div><?php endif; ?>
  <?php if ($schedErr): ?><div class="alert err" role="alert"><?= htmlspecialchars($schedErr) ?></div><?php endif; ?>

  <div class="panel">
    <p class="sec-title">Gate today (<?= htmlspecialchars($fmtD($today)) ?>)</p>
    <p class="sec-sub">
      <?php if ($holToday): ?><span class="status-pill stop">Holiday: <?= htmlspecialchars($holToday['name']) ?>. Everyone is denied.</span>
      <?php elseif ($enforce && $win['open']): ?><span class="status-pill go">Enrollment period for <?= $names($win['open']) ?>. All students can enter so they can reach the EDP office.</span>
      <?php elseif ($enforce && $win['late']): ?><span class="status-pill go">Late enrollment for <?= $names($win['late']) ?> until <?= htmlspecialchars($fmtD($win['late'][0]['enroll_close'])) ?>. All students can enter.</span>
      <?php elseif ($enforce && !$win['active']): ?><span class="status-pill stop">No semester today. Students are denied.</span>
      <?php elseif ($win['active']): ?><span class="status-pill go">Open. Semester: <?= $names($win['active']) ?><?= $enforce ? '. Only enrolled students can enter.' : '' ?></span>
      <?php else: ?><span class="status-pill info">Open. The enrollment check is off.</span><?php endif; ?>
    </p>
    <form method="post" class="sform">
      <input type="hidden" name="sched" value="set_enforce"><input type="hidden" name="csrf" value="<?= $csrf ?>">
      <label class="check"><input type="checkbox" name="enforce" value="1"<?= $enforce ? ' checked' : '' ?>> Deny students who are not enrolled this semester</label>
      <button class="btn btn-sm">Save</button>
    </form>
    <p class="sec-sub" style="margin-top:10px">Holidays always deny everyone. The enrollment check applies to students only. Turn it on once EDP has marked this semester's students as enrolled, otherwise students not yet marked will be denied.</p>
  </div>

  <div class="panel">
    <p class="sec-title">Semesters</p>
    <p class="sec-sub">Students can enter only on dates inside a semester, and only if EDP marked them enrolled. To let students come in to enroll, set the two optional dates: <b>Enrollment opens</b> lets every student in from that date until the semester starts, and <b>Enrollment closes</b> lets every student in after the semester starts until that date, for late enrollees. Leave them empty for no early or late entry. EDP's <b>Mark Verified</b> goes to the semester that is in its enrollment period, else the current one, else the next one.</p>
    <div class="container"><div class="table-scroll"><table>
      <tr><th>Name</th><th>Enrollment opens</th><th>Start</th><th>Enrollment closes</th><th>End</th><th>Enrolled students</th><th></th></tr>
      <?php if (!$sems): ?><tr><td colspan="7" class="empty">No semesters yet.</td></tr><?php endif; ?>
      <?php foreach ($sems as $sm): $sid = (int)$sm['id']; ?>
      <tr class="<?= $sm['end_date'] < $today ? 'past' : '' ?>">
        <td><?= htmlspecialchars($sm['name']) ?></td>
        <td><?= $sm['enroll_open'] ? htmlspecialchars($fmtD($sm['enroll_open'])) : '<span class="muted-text">-</span>' ?></td>
        <td><?= htmlspecialchars($fmtD($sm['start_date'])) ?></td>
        <td><?= $sm['enroll_close'] ? htmlspecialchars($fmtD($sm['enroll_close'])) : '<span class="muted-text">-</span>' ?></td>
        <td><?= htmlspecialchars($fmtD($sm['end_date'])) ?></td>
        <td><?= (int)($enrollCounts[$sid] ?? 0) ?></td>
        <td><div class="rowact">
          <button type="button" class="linkbtn blue" onclick="toggleEdit(<?= $sid ?>)">Edit</button>
          <form method="post" onsubmit="return confirm('Delete this semester and its enrollment records?')">
            <input type="hidden" name="sched" value="del_semester"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="id" value="<?= $sid ?>">
            <button class="linkbtn">Delete</button></form>
        </div></td>
      </tr>
      <tr class="editrow" id="edit-<?= $sid ?>" style="display:none">
        <td colspan="7">
          <form method="post" class="sform">
            <input type="hidden" name="sched" value="edit_semester"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="id" value="<?= $sid ?>">
            <label>Name <input type="text" name="name" maxlength="100" value="<?= htmlspecialchars($sm['name']) ?>" required></label>
            <label>Enrollment opens <span class="hint">(optional)</span> <input type="date" name="enroll_open" value="<?= htmlspecialchars((string)$sm['enroll_open']) ?>"></label>
            <label>Classes start <input type="date" name="start_date" value="<?= htmlspecialchars($sm['start_date']) ?>" required></label>
            <label>Enrollment closes <span class="hint">(optional)</span> <input type="date" name="enroll_close" value="<?= htmlspecialchars((string)$sm['enroll_close']) ?>"></label>
            <label>End <input type="date" name="end_date" value="<?= htmlspecialchars($sm['end_date']) ?>" required></label>
            <button class="btn btn-sm">Save changes</button>
            <button type="button" class="btn btn-sm" onclick="toggleEdit(<?= $sid ?>)">Cancel</button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
    </table></div></div>
    <p class="sec-title" style="font-size:13px">Add a semester</p>
    <form method="post" class="sform">
      <input type="hidden" name="sched" value="add_semester"><input type="hidden" name="csrf" value="<?= $csrf ?>">
      <label>Name <input type="text" name="name" maxlength="100" placeholder="e.g. First Semester AY 2027-2028" required></label>
      <label>Enrollment opens <span class="hint">(optional)</span> <input type="date" name="enroll_open"></label>
      <label>Classes start <input type="date" name="start_date" required></label>
      <label>Enrollment closes <span class="hint">(optional)</span> <input type="date" name="enroll_close"></label>
      <label>End <input type="date" name="end_date" required></label>
      <button class="btn btn-sm">Add semester</button>
    </form>
  </div>

  <div class="panel">
    <p class="sec-title">Holidays</p>
    <p class="sec-sub">Nobody can enter on these dates. Please check them against the official calendar.</p>
    <div class="container"><div class="table-scroll"><table>
      <tr><th>Date</th><th>Name</th><th></th></tr>
      <?php if (!$hols): ?><tr><td colspan="3" class="empty">No holidays yet.</td></tr><?php endif; ?>
      <?php foreach ($hols as $hd): ?>
      <tr class="<?= $hd['hdate'] < $today ? 'past' : '' ?>">
        <td><?= htmlspecialchars($fmtD($hd['hdate'])) ?></td>
        <td><?= htmlspecialchars($hd['name']) ?></td>
        <td><form method="post" onsubmit="return confirm('Delete this holiday?')">
          <input type="hidden" name="sched" value="del_holiday"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="hdate" value="<?= htmlspecialchars($hd['hdate']) ?>">
          <button class="linkbtn">Delete</button></form></td>
      </tr>
      <?php endforeach; ?>
    </table></div></div>
    <form method="post" class="sform">
      <input type="hidden" name="sched" value="add_holiday"><input type="hidden" name="csrf" value="<?= $csrf ?>">
      <label>Date <input type="date" name="hdate" required></label>
      <label>Name <input type="text" name="name" maxlength="150" placeholder="e.g. Christmas Day" required></label>
      <button class="btn btn-sm">Add holiday</button>
    </form>
  </div>
<?php endif; ?>

</main>

<script>
function toggleEdit(id) {
  var r = document.getElementById('edit-' + id);
  if (r) r.style.display = (r.style.display === 'none') ? '' : 'none';
}

document.addEventListener("DOMContentLoaded", function () {
  document.querySelectorAll(".barcode").forEach(function (el) {
    var code = el.getAttribute("data-code");
    if (code && /^[0-9]{1,8}$/.test(code)) {
      JsBarcode(el, code, {
        format: "CODE128", width: 2, height: 50,
        displayValue: true, background: "#ffffff", lineColor: "#000000"
      });
    } else {
      el.outerHTML = '<span class="muted-text">Invalid ID</span>';
    }
  });

  if (document.getElementById('searchBox')) applyFilters();
});

/* ===== SEARCH / ROLE FILTER ===== */
function applyFilters() {
  const q = document.getElementById('searchBox').value.toLowerCase().trim();
  const role = document.getElementById('roleFilter').value.toLowerCase();
  const rows = document.querySelectorAll('tr.data-row');
  const counts = { student: 0, faculty: 0, staff: 0, alumni: 0 };
  let visible = 0;

  rows.forEach(function (tr) {
    const name = tr.dataset.name || '';
    const id = tr.dataset.id || '';
    const r = tr.dataset.role || '';
    const okQ = !q || name.includes(q) || id.includes(q);
    const okRole = !role || r === role;
    const show = okQ && okRole;
    tr.style.display = show ? '' : 'none';
    if (show) {
      visible++;
      if (counts.hasOwnProperty(r)) counts[r]++;
    }
  });

  document.getElementById('noMatch').style.display = visible === 0 ? 'block' : 'none';
  document.getElementById('countShown').textContent = visible;
  document.getElementById('countTotal').textContent = rows.length;
  document.getElementById('cStudent').textContent = counts.student;
  document.getElementById('cFaculty').textContent = counts.faculty;
  document.getElementById('cStaff').textContent = counts.staff;
  document.getElementById('cAlumni').textContent = counts.alumni;
}

function clearFilters() {
  document.getElementById('searchBox').value = '';
  document.getElementById('roleFilter').value = '';
  applyFilters();
}

</script>

<?php include __DIR__ . '/person_modal.php'; ?>
</body>
</html>