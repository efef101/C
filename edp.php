<?php
// EDP office page: give ID numbers to new students. Sign in through index.php with the "edp" account.

require_once __DIR__ . '/auth.php';     // starts the session and loads db.php
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
header('Cache-Control: no-store');
require_auth($conn, ['edp']);
$loggedIn = true;

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function one($conn, $sql, $types = '', ...$p) {
  $st = $conn->prepare($sql);
  if ($types !== '') $st->bind_param($types, ...$p);
  $st->execute();
  $r = $st->get_result();
  $row = $r ? $r->fetch_assoc() : null;
  $st->close();
  return $row;
}
function all($conn, $sql, $types = '', ...$p) {
  $st = $conn->prepare($sql);
  if ($types !== '') $st->bind_param($types, ...$p);
  $st->execute();
  $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
  $st->close();
  return $rows;
}

csrf_token();

// The semester EDP is enrolling students into (set by the security officer)
require_once __DIR__ . '/gate_rules.php';
gate_rules_install($conn);
$tsem = gate_target_semester($conn);
$tsemId = $tsem ? (int)$tsem['id'] : 0;

// Pickup notification columns (added automatically the first time)
try {
  $c = $conn->query("SHOW COLUMNS FROM people LIKE 'id_ready_at'");
  if ($c && $c->num_rows === 0) {
    $conn->query("ALTER TABLE people ADD COLUMN id_ready_at DATETIME NULL DEFAULT NULL, ADD COLUMN id_ready_by INT NULL DEFAULT NULL");
  }
} catch (Throwable $e) { error_log('edp ready column: ' . $e->getMessage()); }

// COR received columns (the student hands the COR in personally; EDP marks it received)
try {
  $c = $conn->query("SHOW COLUMNS FROM people LIKE 'cor_received_at'");
  if ($c && $c->num_rows === 0) {
    $conn->query("ALTER TABLE people ADD COLUMN cor_received_at DATETIME NULL DEFAULT NULL, ADD COLUMN cor_received_by INT NULL DEFAULT NULL");
  }
} catch (Throwable $e) { error_log('edp cor column: ' . $e->getMessage()); }

$msg = $_SESSION['flash_msg'] ?? ''; $err = $_SESSION['flash_err'] ?? '';
unset($_SESSION['flash_msg'], $_SESSION['flash_err']);
$TABS = ['student' => 'Students', 'faculty' => 'Faculty', 'staff' => 'Staff', 'alumni' => 'Alumni'];
$tab = $_GET['tab'] ?? ($_POST['tab'] ?? 'student');
if (!isset($TABS[$tab])) $tab = 'student';

// ---------- Sign out ----------
if (($_GET['logout'] ?? '') === '1') {
  try {
    $sid = auth_staff_id();
    $q = $conn->prepare("UPDATE security_sessions SET status = 'logged_out', logout_time = NOW() WHERE staff_id = ? AND status = 'active'");
    $q->bind_param('i', $sid);
    $q->execute();
    $q->close();
  } catch (Throwable $e) { error_log('edp logout: ' . $e->getMessage()); }
  audit_log($conn, 'LOGOUT');
  auth_destroy();
  header('Location: index.php');
  exit;
}

// ---------- Actions that need a signed-in EDP user ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) {
    $err = 'Session expired. Reload the page.';
  } else {
    $do = $_POST['do'] ?? '';

    if ($do === 'assign') {
      $pid = (int)($_POST['pid'] ?? 0);
      $conn->begin_transaction();
      try {
        $p = one($conn, "SELECT p.id, p.id_number, p.role, (fd.person_id IS NOT NULL) AS has_face
                         FROM people p LEFT JOIN face_data fd ON fd.person_id = p.id
                         WHERE p.id = ? FOR UPDATE", 'i', $pid);
        if (!$p) throw new RuntimeException('Person not found.');
        if ($p['role'] !== 'student') throw new RuntimeException('Only students are given ID numbers here.');
        if ($p['id_number'] !== null && $p['id_number'] !== '') throw new RuntimeException('This person already has an ID number: ' . $p['id_number']);
        if (!(int)$p['has_face']) throw new RuntimeException('This student has not registered a face yet.');

        // Same counter as before: take the next number that nobody has
        $c = one($conn, "SELECT next_value FROM id_counter WHERE name = 'student' FOR UPDATE");
        if ($c) {
          $n = (int)$c['next_value'];
        } else {
          $m = one($conn, "SELECT MAX(CAST(id_number AS UNSIGNED)) AS m FROM people WHERE id_number REGEXP '^[0-9]+$'");
          $n = (int)($m['m'] ?? 0) + 1;
          $conn->query("INSERT INTO id_counter (name, next_value) VALUES ('student', $n)");
        }
        while (one($conn, "SELECT 1 AS x FROM people WHERE id_number = ?", 's', (string)$n)) $n++;
        if ($n > 99999999) throw new RuntimeException('ID numbers ran out.');

        $s = (string)$n;
        $u = $conn->prepare("UPDATE people SET id_number = ? WHERE id = ?");
        $u->bind_param('si', $s, $pid);
        $u->execute();
        $u->close();
        $next = $n + 1;
        $u = $conn->prepare("UPDATE id_counter SET next_value = ? WHERE name = 'student'");
        $u->bind_param('i', $next);
        $u->execute();
        $u->close();
        $conn->commit();
        $msg = "ID number $s assigned.";
      } catch (RuntimeException $e) {
        $conn->rollback();
        $err = $e->getMessage();
      } catch (Throwable $e) {
        $conn->rollback();
        error_log('edp assign: ' . $e->getMessage());
        $err = 'Could not assign the ID number.';
      }
    }

    elseif ($do === 'edit_id') {
      $pid = (int)($_POST['pid'] ?? 0);
      $new = trim((string)($_POST['id_number'] ?? ''));
      if (!preg_match('/^[0-9]{1,8}$/', $new)) {
        $err = 'ID number must be digits only, up to 8.';
      } else {
        try {
          $u = $conn->prepare("UPDATE people SET id_number = ? WHERE id = ?");
          $u->bind_param('si', $new, $pid);
          $u->execute();
          $u->close();
          $msg = "ID number changed to $new.";
        } catch (mysqli_sql_exception $e) {
          $err = ((int)$e->getCode() === 1062) ? "ID number $new is already used by someone else." : 'Could not change the ID number.';
        }
      }
    }

    // Release the ID. The student must already have added a signature in My Logs.
    elseif ($do === 'release') {
      $pid = (int)($_POST['pid'] ?? 0);
      try {
        $p = one($conn, "SELECT p.id, p.id_number, p.id_released_at, p.role, p.cor_received_at, sg.signed_at
                         FROM people p LEFT JOIN signatures sg ON sg.person_id = p.id
                         WHERE p.id = ?", 'i', $pid);
        if (!$p) throw new RuntimeException('Person not found.');
        if ($p['id_number'] === null || $p['id_number'] === '') throw new RuntimeException('Give this person an ID number first.');
        if ($p['signed_at'] === null) throw new RuntimeException('This person has not added a signature yet. They sign in My Logs first.');
        if ($p['role'] === 'student' && !gate_is_enrolled($conn, $pid, $tsemId)) throw new RuntimeException('The COR of this student is not received yet. Mark it as received first.');
        if ($p['id_released_at'] !== null) throw new RuntimeException('This ID was already released.');

        $staffId = auth_staff_id();
        // Releasing also marks the ID as ready, so a released ID never shows as "pending"
        $q = $conn->prepare("UPDATE people SET id_released_at = NOW(), id_released_by = ?, id_ready_at = COALESCE(id_ready_at, NOW()) WHERE id = ? AND id_released_at IS NULL");
        $q->bind_param('ii', $staffId, $pid);
        $q->execute();
        $q->close();
        audit_log($conn, 'ID RELEASED ' . $p['id_number']);
        $msg = 'ID ' . $p['id_number'] . ' marked as released.';
      } catch (RuntimeException $e) {
        $err = $e->getMessage();
      } catch (Throwable $e) {
        error_log('edp release: ' . $e->getMessage());
        $err = 'Could not mark the ID as released.';
      }
    }

    // Tell the student their ID can be picked up
    elseif ($do === 'ready' || $do === 'unready') {
      $pid = (int)($_POST['pid'] ?? 0);
      try {
        $p = one($conn, "SELECT id_number, id_ready_at, id_released_at, role, cor_received_at FROM people WHERE id = ?", 'i', $pid);
        if (!$p) throw new RuntimeException('Person not found.');
        if ($p['id_number'] === null || $p['id_number'] === '') throw new RuntimeException('Give this person an ID number first.');
        if ($p['id_released_at'] !== null) throw new RuntimeException('This ID was already released.');

        if ($do === 'ready') {
          if ($p['id_ready_at'] !== null) throw new RuntimeException('This person was already notified.');
          if ($p['role'] === 'student' && !gate_is_enrolled($conn, $pid, $tsemId)) throw new RuntimeException('The COR of this student is not received yet. Mark it as received first.');
          $staffId = auth_staff_id();
          $q = $conn->prepare("UPDATE people SET id_ready_at = NOW(), id_ready_by = ? WHERE id = ? AND id_ready_at IS NULL");
          $q->bind_param('ii', $staffId, $pid);
          $q->execute();
          $q->close();
          audit_log($conn, 'ID READY ' . $p['id_number']);
          $msg = 'ID ' . $p['id_number'] . ' marked as ready for release. The person can now see it in My Logs.';
        } else {
          $q = $conn->prepare("UPDATE people SET id_ready_at = NULL, id_ready_by = NULL WHERE id = ?");
          $q->bind_param('i', $pid);
          $q->execute();
          $q->close();
          audit_log($conn, 'ID READY UNDONE ' . $p['id_number']);
          $msg = 'ID ' . $p['id_number'] . ' is back to pending.';
        }
      } catch (RuntimeException $e) {
        $err = $e->getMessage();
      } catch (Throwable $e) {
        error_log('edp ready: ' . $e->getMessage());
        $err = 'Could not update the ID status.';
      }
    }

    // The student handed the COR in personally to the EDP office. This enrolls them for the current semester,
    // which is what lets them in at the gate. It works again every semester, even after the ID was released.
    elseif ($do === 'cor' || $do === 'uncor') {
      $pid = (int)($_POST['pid'] ?? 0);
      try {
        $p = one($conn, "SELECT id_number, role FROM people WHERE id = ?", 'i', $pid);
        if (!$p) throw new RuntimeException('Person not found.');
        if ($p['role'] !== 'student') throw new RuntimeException('Only students submit a COR.');
        if ($tsemId === 0) throw new RuntimeException('No semester is set up yet. Ask the security officer to add it.');
        $who = ($p['id_number'] !== null && $p['id_number'] !== '') ? $p['id_number'] : ('#' . $pid);

        if ($do === 'cor') {
          if (gate_is_enrolled($conn, $pid, $tsemId)) throw new RuntimeException('The COR was already marked as received.');
          $staffId = auth_staff_id();
          $q = $conn->prepare("INSERT INTO semester_enrollments (person_id, semester_id, verified_at, verified_by) VALUES (?, ?, NOW(), ?)
                               ON DUPLICATE KEY UPDATE verified_at = NOW(), verified_by = VALUES(verified_by)");
          $q->bind_param('iii', $pid, $tsemId, $staffId);
          $q->execute();
          $q->close();
          // Kept for the older one-time mark used elsewhere
          $q = $conn->prepare("UPDATE people SET cor_received_at = COALESCE(cor_received_at, NOW()), cor_received_by = COALESCE(cor_received_by, ?) WHERE id = ?");
          $q->bind_param('ii', $staffId, $pid);
          $q->execute();
          $q->close();
          audit_log($conn, 'COR RECEIVED ' . $who . ' ' . $tsem['name']);
          $msg = 'COR marked as received for ' . $tsem['name'] . '. The student can enter the gate this semester.';
        } else {
          $q = $conn->prepare("DELETE FROM semester_enrollments WHERE person_id = ? AND semester_id = ?");
          $q->bind_param('ii', $pid, $tsemId);
          $q->execute();
          $q->close();
          audit_log($conn, 'COR UNDONE ' . $who . ' ' . $tsem['name']);
          $msg = 'COR is back to not received for ' . $tsem['name'] . '.';
        }
      } catch (RuntimeException $e) {
        $err = $e->getMessage();
      } catch (Throwable $e) {
        error_log('edp cor: ' . $e->getMessage());
        $err = 'Could not update the COR status.';
      }
    }
  }
}

// After an action, reload the page so a refresh does not repeat it
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['do'] ?? '', ['assign', 'edit_id', 'release', 'ready', 'unready', 'cor', 'uncor'], true)) {
  $_SESSION['flash_msg'] = $msg;
  $_SESSION['flash_err'] = $err;
  header('Location: edp.php?tab=' . urlencode($tab));
  exit;
}

function icon($name) {
  $paths = [
    'user'   => '<circle cx="12" cy="8" r="4"/><path d="M4 21c0-4.4 3.6-7 8-7s8 2.6 8 7"/>',
    'student' => '<path d="M3 9l9-5 9 5-9 5-9-5z"/><path d="M7 11.5V16c0 1.5 2.5 3 5 3s5-1.5 5-3v-4.5"/>',
    'faculty' => '<rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/><path d="M7 9h6M7 12h4"/>',
    'staff'   => '<rect x="3" y="7" width="18" height="13" rx="2"/><path d="M9 7V5a2 2 0 012-2h2a2 2 0 012 2v2M3 13h18"/>',
    'alumni'  => '<circle cx="12" cy="9" r="5"/><path d="M9 13.5L7.5 21l4.5-2.5 4.5 2.5-1.5-7.5"/>',
    'logout' => '<path d="M9 21H5V3h4"/><path d="M16 17l5-5-5-5M21 12H9"/>',
  ];
  return '<svg viewBox="0 0 24 24" aria-hidden="true">' . $paths[$name] . '</svg>';
}
$page = 'main';

if ($page === 'main') {
  $rows = all($conn, "SELECT p.id, p.id_number, p.first_name, p.middle_name, p.last_name, p.birthdate, p.created_at, p.id_released_at, p.id_ready_at, sg.signed_at, (SELECT se.verified_at FROM semester_enrollments se WHERE se.person_id = p.id AND se.semester_id = $tsemId) AS cor_at, EXISTS(SELECT 1 FROM semester_enrollments se2 WHERE se2.person_id = p.id AND se2.semester_id = $tsemId) AS has_cor,
        COALESCE(c.code, d.name) AS unit, COALESCE(fa.position, sf.position) AS pos,
        (fd.person_id IS NOT NULL AND fd.descriptor <> '') AS has_face
      FROM people p
      LEFT JOIN students st ON st.person_id = p.id
      LEFT JOIN alumni   al ON al.person_id = p.id
      LEFT JOIN faculty  fa ON fa.person_id = p.id
      LEFT JOIN staff    sf ON sf.person_id = p.id
      LEFT JOIN courses  c  ON c.id = COALESCE(st.course_id, al.course_id)
      LEFT JOIN departments d ON d.id = COALESCE(fa.department_id, sf.department_id)
      LEFT JOIN face_data fd ON fd.person_id = p.id
      LEFT JOIN signatures sg ON sg.person_id = p.id
      WHERE p.role = ?
      ORDER BY (p.id_number IS NULL OR p.id_number = '') DESC, p.last_name, p.first_name", 's', $tab);
  $counts = [];
  foreach (all($conn, "SELECT role, COUNT(*) n FROM people GROUP BY role") as $r) $counts[$r['role']] = (int)$r['n'];
  $waitingN = (int)(one($conn, "SELECT COUNT(*) n FROM people WHERE role = 'student' AND (id_number IS NULL OR id_number = '')")['n'] ?? 0);
  $csrf = h(csrf_token());
  $fullName = fn($r) => trim(implode(' ', array_filter([$r['first_name'], $r['middle_name'] ?? '', $r['last_name']], fn($x) => trim((string)$x) !== '')));
  $showCor = ($tab === 'student');
  $unitHead = ($tab === 'student' || $tab === 'alumni') ? 'Course' : ($tab === 'staff' ? 'Office' : 'College');
}
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>EDP</title>
<link rel="icon" type="image/png" href="logo.png">
<style>
* { box-sizing: border-box; margin: 0; padding: 0; }
:root { --ink:#16233d; --navy:#1c3a5e; --line:#dce4ef; --muted:#8a9bb5; --gold:#f0b429; --gold-soft:#fffdf5; --gold-glow:0 8px 24px rgba(240,180,41,0.25); }
body { font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif; background:#fafbfd; min-height:100vh; display:flex; color:var(--ink); }
svg { fill:none; stroke:currentColor; stroke-width:1.8; stroke-linecap:round; stroke-linejoin:round; }

.sidebar { width:220px; flex-shrink:0; background:linear-gradient(180deg,#1c3a5e,#0f2440); border-right:1px solid #0f2440; height:100vh; position:sticky; top:0; display:flex; flex-direction:column; align-items:stretch; padding:24px 18px; gap:12px; }
.sidebar .logo { display:flex; flex-direction:column; align-items:center; gap:10px; text-align:center; }
.sidebar .logo-text { display:flex; flex-direction:column; gap:2px; }
.sidebar .logo-univ { font-size:12px; font-weight:700; line-height:1.3; color:#fff; }
.sidebar .logo-campus { font-size:11px; font-weight:500; color:rgba(255,255,255,0.6); }
.sidebar .logo img { width:44px; height:44px; border-radius:50%; object-fit:cover; }
.sidebar-divider { width:100%; height:1px; background:rgba(255,255,255,0.12); margin:4px 0; }
.sidebar .nav-item { display:flex; align-items:center; gap:14px; width:100%; color:#fff; text-decoration:none; font-size:14px; font-weight:500; white-space:nowrap; position:relative; }
.sidebar .nav-icon { width:44px; height:44px; border-radius:12px; flex-shrink:0; background:rgba(255,255,255,0.08); border:1px solid rgba(255,255,255,0.12); display:flex; align-items:center; justify-content:center; transition:background .2s,border-color .2s,transform .2s; }
.sidebar .nav-icon svg { width:20px; height:20px; }
.sidebar .nav-label { color:rgba(255,255,255,0.85); overflow:hidden; text-overflow:ellipsis; }
.sidebar .nav-item:hover .nav-icon { background:rgba(240,180,41,0.18); border-color:var(--gold); transform:translateY(-1px); }
.sidebar .nav-item.active .nav-icon { background:rgba(240,180,41,0.25); border-color:var(--gold); }
.sidebar .nav-item.active .nav-label { color:#fff; font-weight:600; }
.sidebar .user-divider { margin-top:auto; }
.sidebar-user { display:flex; align-items:center; gap:12px; width:100%; padding:4px 0; }
.su-avatar { width:40px; height:40px; border-radius:50%; flex-shrink:0; display:flex; align-items:center; justify-content:center; background:rgba(169,196,232,0.15); border:1px solid rgba(169,196,232,0.35); color:#a9c4e8; font-size:15px; font-weight:700; }
.su-text { display:flex; flex-direction:column; min-width:0; }
.su-name { font-size:13px; font-weight:600; color:#a9c4e8; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.su-label { font-size:10px; font-style:italic; color:rgba(169,196,232,0.6); margin-top:1px; }

.main { flex:1; min-width:0; padding:32px; }
.header { display:flex; justify-content:space-between; align-items:center; gap:16px; flex-wrap:wrap; margin-bottom:22px; }
.header-left h1 { font-size:22px; font-weight:600; }
.header-left p { font-size:13px; color:var(--muted); margin-top:4px; }

.btn { display:inline-block; text-decoration:none; padding:11px 20px; border-radius:12px; border:1px solid var(--line); background:#fff; color:var(--ink); font-size:13px; font-weight:600; font-family:inherit; cursor:pointer; transition:transform .15s,background .15s,border-color .15s,box-shadow .15s; }
.btn:hover:not(:disabled) { transform:translateY(-2px); background:var(--gold-soft); border-color:var(--gold); box-shadow:var(--gold-glow); }
.btn:focus-visible { outline:2px solid var(--gold); outline-offset:2px; }
.btn:disabled { opacity:.45; cursor:not-allowed; }
.btn-sm { padding:8px 14px; font-size:12px; }
.btn-primary { background:var(--navy); color:#fff; border-color:var(--navy); }
.btn-primary:hover:not(:disabled) { background:#274a7b; border-color:#274a7b; box-shadow:0 8px 20px rgba(28,58,94,0.25); }

.tabs { display:flex; flex-wrap:wrap; gap:8px; margin-bottom:18px; }
.tab { text-decoration:none; padding:9px 18px; border-radius:20px; border:1px solid var(--line); background:#fff; color:#6b7a94; font-size:13px; font-weight:600; }
.tab b { margin-left:6px; font-weight:600; color:var(--muted); }
.tab:hover { border-color:var(--gold); }
.tab.on { background:var(--navy); border-color:var(--navy); color:#fff; }
.tab.on b { color:rgba(255,255,255,.7); }

.container { background:#fff; border-radius:14px; border:1px solid var(--line); box-shadow:0 1px 3px rgba(22,58,94,0.05); overflow:hidden; }
.empty { text-align:center; padding:40px; color:#b7c3d6; font-size:13px; }
.table-scroll { overflow-x:auto; }
table { width:100%; border-collapse:collapse; }
th { text-align:left; padding:16px 18px; font-size:11px; color:#96a6c0; text-transform:uppercase; letter-spacing:.06em; border-bottom:1px solid #eef2f8; background:#f4f7fb; }
td { padding:14px 18px; border-bottom:1px solid #eef2f8; font-size:13px; color:#3c4a63; vertical-align:middle; }
tr:hover td { color:var(--ink); background:#f7fafd; }
.badge { display:inline-block; padding:3px 12px; border-radius:20px; font-size:11px; font-weight:600; text-transform:uppercase; }
.badge.yes { background:#e8f8ef; color:#16a34a; }
.badge.no  { background:#fdf1d8; color:#d97706; }
.badge.ready { background:#e6f0ff; color:#2563eb; }
.muted-text { color:var(--muted); font-size:12px; }

.filters { display:flex; flex-wrap:wrap; gap:10px; margin-bottom:16px; }
.filters input, .filters select { background:#fff; border:1px solid var(--line); border-radius:10px; color:var(--ink); font-family:inherit; font-size:13px; padding:9px 14px; outline:none; transition:border-color .2s,box-shadow .2s; }
.filters input { flex:1; min-width:200px; }
.filters input:focus, .filters select:focus { border-color:var(--gold); box-shadow:var(--gold-glow); }
.count-bar { margin-bottom:12px; font-size:13px; color:#6b7a94; }
.count-bar b { color:var(--ink); }

.alert { margin-bottom:18px; padding:12px 16px; font-size:13px; border-radius:12px; }
.alert.err { color:#9b2c2c; background:#fdecec; border:1px solid #f3c4c4; }
.alert.ok  { color:#1d5e36; background:#e8f6ee; border:1px solid #bfe3cd; }

form.inline { display:flex; gap:6px; align-items:center; margin:0; }
.idedit { width:110px; padding:7px 10px; border:1px solid var(--line); border-radius:10px; font-family:inherit; font-size:13px; }
.idedit:focus { outline:none; border-color:var(--gold); box-shadow:var(--gold-glow); }
.linkbtn { background:none; border:0; color:#2f6fd6; font-size:12px; font-weight:600; text-decoration:underline; cursor:pointer; font-family:inherit; padding:0 0 0 8px; }

.login { max-width:360px; margin:70px auto; width:100%; background:#fff; border:1px solid var(--line); border-radius:16px; padding:26px; box-shadow:0 4px 24px rgba(22,58,94,.06); }
.login h1 { font-size:20px; margin-bottom:4px; } .login p { color:var(--muted); font-size:13px; margin-bottom:16px; }
.login input { width:100%; margin-bottom:10px; padding:11px 12px; font-size:15px; border:1px solid #c7d7ec; border-radius:10px; font-family:inherit; }
.login .btn { width:100%; }

@media (max-width:860px) {
  .sidebar { width:64px; padding:24px 10px; }
  .sidebar .nav-label, .sidebar .logo-text, .su-text { display:none; }
  .sidebar-user { justify-content:center; }
  .sidebar .logo img { width:40px; height:40px; }
  .main { padding:20px; }
}
@media (max-width:900px) { table { min-width:760px; } }
@media (prefers-reduced-motion: reduce) { .btn, .sidebar .nav-icon { transition:none; } }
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
  <?php foreach ($TABS as $k => $label): ?>
  <a class="nav-item <?= $k === $tab ? 'active' : '' ?>" <?= $k === $tab ? 'aria-current="page"' : '' ?> href="edp.php?tab=<?= $k ?>" data-tip="<?= $label ?>" aria-label="<?= $label ?>">
    <span class="nav-icon"><?= icon($k) ?></span><span class="nav-label"><?= $label ?></span>
  </a>
  <?php endforeach; ?>
  <div class="sidebar-divider user-divider"></div>
  <div class="sidebar-user" title="<?= h($_SESSION['edp_username']) ?>">
    <span class="su-avatar"><?= h(strtoupper(substr($_SESSION['edp_username'], 0, 1))) ?></span>
    <span class="su-text"><span class="su-name"><?= h($_SESSION['edp_username']) ?></span><span class="su-label">EDP</span></span>
  </div>
  <a class="nav-item" href="edp.php?logout=1" data-tip="Logout" aria-label="Logout"><span class="nav-icon"><?= icon('logout') ?></span><span class="nav-label">Logout</span></a>
</nav>

<main class="main">
  <div class="header">
    <div class="header-left">
      <h1><?= h($TABS[$tab]) ?> <span class="muted-text" style="font-weight:400">(<?= (int)($counts[$tab] ?? 0) ?>)</span></h1>
      <p>Give ID numbers and check who has registered.<?php if ($waitingN): ?> <b><?= $waitingN ?></b> new student<?= $waitingN === 1 ? '' : 's' ?> waiting for an ID number.<?php endif; ?></p>
    </div>
  </div>

  <?php if ($msg): ?><div class="alert ok" role="status"><?= h($msg) ?></div><?php endif; ?>
  <?php if ($err): ?><div class="alert err" role="alert"><?= h($err) ?></div><?php endif; ?>

  <div class="filters">
    <input type="text" id="searchBox" placeholder="Search by name or ID..." oninput="applyFilters()">
    <select id="statusFilter" onchange="applyFilters()">
      <option value="">All</option>
      <option value="noid">No ID number yet</option>
      <option value="hasid">Has ID number</option>
      <option value="noface">Face not registered</option>
      <option value="processing">Processing (not notified)</option>
      <option value="waiting">Waiting for COR / signature</option>
      <option value="nocor">COR not received</option>
      <option value="ready">Ready for release</option>
      <option value="released">ID released</option>
      <option value="notreleased">No ID released yet</option>
      <option value="signed">Signed, not released</option>
      <option value="nosig">Not signed yet</option>
    </select>
    <button type="button" class="btn" onclick="clearFilters()">✕ Clear</button>
  </div>

  <div class="count-bar" aria-live="polite">Showing <b id="countShown">0</b> of <b id="countTotal">0</b> <?= h(strtolower($TABS[$tab])) ?></div>

  <div class="container"><div class="table-scroll"><table>
    <tr>
      <th>ID number</th><th>Name</th><th><?= $unitHead ?></th>
      <?php if ($tab === 'faculty' || $tab === 'staff'): ?><th>Position</th><?php endif; ?>
      <th>Birthdate</th><th>Face</th><th>Signature</th><?php if ($showCor): ?><th>COR<?php if ($tsem): ?><br><span style="text-transform:none;font-weight:400;letter-spacing:0"><?= h($tsem['name']) ?></span><?php endif; ?></th><?php endif; ?><th>ID status</th><th>Action</th>
    </tr>
    <?php if (!$rows): ?>
      <tr><td colspan="11" class="empty">No <?= h(strtolower($TABS[$tab])) ?> found.</td></tr>
    <?php endif; ?>
    <?php foreach ($rows as $r):
      $hasId = $r['id_number'] !== null && $r['id_number'] !== '';
      $released = $r['id_released_at'] !== null;
      $ready = $r['id_ready_at'] !== null;
      $cor = !empty($r['has_cor']);
      $needCor = ($tab === 'student');
      $signed = $r['signed_at'] !== null;
      $waiting = !$signed || ($needCor && !$cor);
      $nm = $fullName($r); ?>
    <tr class="data-row" data-name="<?= h(strtolower($nm)) ?>" data-id="<?= h(strtolower((string)$r['id_number'])) ?>"
        data-hasid="<?= $hasId ? '1' : '0' ?>" data-face="<?= (int)$r['has_face'] ?>" data-released="<?= $released ? '1' : '0' ?>" data-ready="<?= $ready ? '1' : '0' ?>" data-waiting="<?= $waiting ? '1' : '0' ?>" data-cor="<?= $cor ? '1' : '0' ?>" data-needcor="<?= $needCor ? '1' : '0' ?>" data-signed="<?= $signed ? '1' : '0' ?>">
      <td>
        <span class="idview"><?= $hasId ? h($r['id_number']) : '<span class="muted-text">Not assigned</span>' ?>
          <?php if ($hasId): ?><button type="button" class="linkbtn" onclick="editId(this)">Edit</button><?php endif; ?></span>
        <?php if ($hasId): ?>
        <form method="post" class="inline" style="display:none">
          <input type="hidden" name="do" value="edit_id"><input type="hidden" name="csrf" value="<?= $csrf ?>">
          <input type="hidden" name="tab" value="<?= h($tab) ?>"><input type="hidden" name="pid" value="<?= (int)$r['id'] ?>">
          <input class="idedit" name="id_number" value="<?= h($r['id_number']) ?>" inputmode="numeric" maxlength="8" aria-label="ID number">
          <button class="btn btn-sm">Save</button>
          <button type="button" class="linkbtn" onclick="cancelEdit(this)">Cancel</button>
        </form>
        <?php endif; ?>
      </td>
      <td><button type="button" class="pname" data-pid="<?= (int)$r['id'] ?>" data-idn="<?= h($r['id_number']) ?>" title="View all details"><?= h($nm) ?></button></td>
      <td><?= $r['unit'] !== null ? h($r['unit']) : '<span class="muted-text">-</span>' ?></td>
      <?php if ($tab === 'faculty' || $tab === 'staff'): ?><td><?= $r['pos'] !== null ? h($r['pos']) : '<span class="muted-text">-</span>' ?></td><?php endif; ?>
      <td><?= h($r['birthdate']) ?></td>
      <td><span class="badge <?= $r['has_face'] ? 'yes' : 'no' ?>"><?= $r['has_face'] ? 'Registered' : 'Not yet' ?></span></td>
      <td><span class="badge <?= $signed ? 'yes' : 'no' ?>" <?= $signed ? 'title="Signed ' . h(substr((string)$r['signed_at'], 0, 16)) . '"' : '' ?>><?= $signed ? 'Signed' : 'Not signed yet' ?></span></td>
      <?php if ($showCor): ?><td>
        <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
        <?php if ($cor): ?>
          <span class="badge yes" title="Received <?= h(substr((string)$r['cor_at'], 0, 16)) ?>">Verified</span>
          <?php if (true): ?>
          <form method="post" class="inline" onsubmit="return confirm('Set the COR back to not received?')">
            <input type="hidden" name="do" value="uncor"><input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="tab" value="<?= h($tab) ?>"><input type="hidden" name="pid" value="<?= (int)$r['id'] ?>">
            <button class="linkbtn" style="padding:0">Undo</button>
          </form>
          <?php endif; ?>
        <?php else: ?>
          <span class="badge no">Not yet</span>
          <?php if (true): ?>
          <form method="post" class="inline" onsubmit="return confirm('Did this student hand in the COR to the EDP office?')">
            <input type="hidden" name="do" value="cor"><input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="tab" value="<?= h($tab) ?>"><input type="hidden" name="pid" value="<?= (int)$r['id'] ?>">
            <button class="btn btn-sm">Mark Verified</button>
          </form>
          <?php endif; ?>
        <?php endif; ?>
        </div>
      </td><?php endif; ?>
      <td>
        <?php if ($released): ?>
          <span class="badge yes" title="Released <?= h(substr((string)$r['id_released_at'], 0, 16)) ?>">ID released</span>
        <?php elseif ($ready): ?>
          <span class="badge ready" title="Notified <?= h(substr((string)$r['id_ready_at'], 0, 16)) ?>">Ready for release</span>
        <?php elseif ($hasId && $waiting): ?>
          <span class="badge no" title="<?= h(trim((!$signed ? 'Needs signature. ' : '') . (($needCor && !$cor) ? 'Needs COR.' : ''))) ?>">Waiting for student</span>
        <?php elseif ($hasId): ?>
          <span class="badge no">Processing</span>
        <?php else: ?>
          <span class="badge no">No ID yet</span>
        <?php endif; ?>
      </td>
      <td>
        <?php if (!$hasId && $tab === 'student'): ?>
        <form method="post" class="inline" onsubmit="return confirm('Assign the next ID number to this student?')">
          <input type="hidden" name="do" value="assign"><input type="hidden" name="csrf" value="<?= $csrf ?>">
          <input type="hidden" name="tab" value="student"><input type="hidden" name="pid" value="<?= (int)$r['id'] ?>">
          <button class="btn btn-sm btn-primary" <?= $r['has_face'] ? '' : 'disabled title="Face not registered yet"' ?>>Assign ID number</button>
        </form>
        <?php elseif ($hasId && !$released): ?>
          <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
          <?php if (!$ready): ?>
            <form method="post" class="inline" onsubmit="return confirm('Tell this person their ID is ready for release?')">
              <input type="hidden" name="do" value="ready"><input type="hidden" name="csrf" value="<?= $csrf ?>">
              <input type="hidden" name="tab" value="<?= h($tab) ?>"><input type="hidden" name="pid" value="<?= (int)$r['id'] ?>">
              <button class="btn btn-sm" <?= ($needCor && !$cor) ? 'disabled title="Waiting for the COR. Mark it received in the COR column first."' : '' ?>>Notify: ready</button>
            </form>
          <?php else: ?>
            <form method="post" class="inline" onsubmit="return confirm('Set this ID back to pending?')">
              <input type="hidden" name="do" value="unready"><input type="hidden" name="csrf" value="<?= $csrf ?>">
              <input type="hidden" name="tab" value="<?= h($tab) ?>"><input type="hidden" name="pid" value="<?= (int)$r['id'] ?>">
              <button class="linkbtn" style="padding:0">Undo</button>
            </form>
          <?php endif; ?>
          <form method="post" class="inline" onsubmit="return confirm('Release the ID of ' + <?= h(json_encode($nm)) ?> + '?\n\nOnly continue if you have the COR of the student.')">
            <input type="hidden" name="do" value="release"><input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="tab" value="<?= h($tab) ?>"><input type="hidden" name="pid" value="<?= (int)$r['id'] ?>">
            <button class="btn btn-sm btn-primary" <?= !$signed ? 'disabled title="Waiting for the signature. The person adds it in My Logs."' : (($needCor && !$cor) ? 'disabled title="Waiting for the COR. Mark it received in the COR column first."' : '') ?>>Release ID</button>
          </form>
          </div>
        <?php elseif (!$hasId): ?><span class="muted-text">-</span><?php endif; ?>
        <?php if ($hasId): ?>
          <div style="margin-top:6px">
          <?php if ($signed): ?>
            <a class="btn btn-sm" href="id_card.php?id=<?= urlencode((string)$r['id_number']) ?>" target="_blank" rel="noopener">Print ID</a>
          <?php else: ?>
            <button type="button" class="btn btn-sm" disabled title="Waiting for the signature. The person adds it in My Logs.">Print ID</button>
          <?php endif; ?>
          </div>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
  </table></div></div>
  <p class="empty" id="noMatch" style="display:none;">No users match your search.</p>
</main>

<script>
function editId(b) {
  var td = b.closest('td');
  td.querySelector('.idview').style.display = 'none';
  var f = td.querySelector('form'); f.style.display = 'flex';
  f.querySelector('input.idedit').focus();
}
function cancelEdit(b) {
  var td = b.closest('td');
  td.querySelector('form').style.display = 'none';
  td.querySelector('.idview').style.display = '';
}
function applyFilters() {
  var q = document.getElementById('searchBox').value.toLowerCase().trim();
  var s = document.getElementById('statusFilter').value;
  var rows = document.querySelectorAll('tr.data-row'), visible = 0;
  rows.forEach(function (tr) {
    var okQ = !q || (tr.dataset.name || '').includes(q) || (tr.dataset.id || '').includes(q);
    var okS = !s || (s === 'noid' && tr.dataset.hasid === '0') || (s === 'hasid' && tr.dataset.hasid === '1') || (s === 'noface' && tr.dataset.face === '0') || (s === 'released' && tr.dataset.released === '1') || (s === 'notreleased' && tr.dataset.released === '0') || (s === 'signed' && tr.dataset.signed === '1' && tr.dataset.released === '0') || (s === 'nosig' && tr.dataset.signed === '0')
      || (s === 'processing' && tr.dataset.hasid === '1' && tr.dataset.ready === '0' && tr.dataset.released === '0' && tr.dataset.waiting === '0')
      || (s === 'waiting' && tr.dataset.hasid === '1' && tr.dataset.waiting === '1' && tr.dataset.released === '0')
      || (s === 'nocor' && tr.dataset.needcor === '1' && tr.dataset.cor === '0')
      || (s === 'ready' && tr.dataset.ready === '1' && tr.dataset.released === '0');
    var show = okQ && okS;
    tr.style.display = show ? '' : 'none';
    if (show) visible++;
  });
  document.getElementById('noMatch').style.display = (rows.length && visible === 0) ? 'block' : 'none';
  document.getElementById('countShown').textContent = visible;
  document.getElementById('countTotal').textContent = rows.length;
}
function clearFilters() {
  document.getElementById('searchBox').value = '';
  document.getElementById('statusFilter').value = '';
  applyFilters();
}
document.addEventListener('DOMContentLoaded', applyFilters);

</script>
<script>window.GATE_BLOCK_UI = false;  // only security officers can block gate access</script>
<?php include __DIR__ . '/person_modal.php'; ?>
</body>
</html>