<?php
session_start();
include 'db.php';
include_once 'auth.php';
require_once 'activity_log.php';

require_auth($conn, ['admin', 'officer']);

$loggedName = '';
if (!empty($_SESSION['admin_username']))        { $loggedName = $_SESSION['admin_username']; }
elseif (!empty($_SESSION['officer_username']))  { $loggedName = $_SESSION['officer_username']; }
if ($loggedName === '') { $loggedName = !empty($_SESSION['admin_logged_in']) ? 'Admin' : (!empty($_SESSION['officer_logged_in']) ? 'Officer' : 'Staff'); }
$isAdmin = (auth_role() === 'admin');


if (isset($_GET['template'])) {
  $roleOnlyTpl = ($_GET['template'] === 'role');
  header('Content-Type: text/csv; charset=utf-8');
  header('Content-Disposition: attachment; filename="' . ($roleOnlyTpl ? 'role_update_template.csv' : 'people_import_template.csv') . '"');
  if ($roleOnlyTpl) {
    echo "id_number,role\n";
    echo "1349764,alumni\n";
  } else {
    echo "id_number,first_name,middle_name,last_name,birthdate,role,course,department,position\n";
    echo "1360001,Juan,Perez,Dela Cruz,1985/03/12,faculty,,College of CICT,Instructor I\n";
  }
  exit;
}


if (empty($_SESSION['import_csrf'])) {
  $_SESSION['import_csrf'] = bin2hex(random_bytes(32));
}

function import_norm_date($d) {
  foreach (['Y/m/d', 'Y-m-d'] as $fmt) {
    $x = DateTime::createFromFormat($fmt, $d);
    if ($x && $x->format($fmt) === $d) return $x->format('Y-m-d');
  }
  return false;
}

// ---- Role tables -------------------------------------------------------
// Every person is in `people` and in exactly ONE of these tables:
//   students / alumni  -> course_id
//   faculty / staff    -> department_id, position
const UR_ROLE_TABLES = ['student' => 'students', 'alumni' => 'alumni', 'faculty' => 'faculty', 'staff' => 'staff'];

function ur_lookup($conn, $sql, $types, ...$args) {
  $s = $conn->prepare($sql);
  $s->bind_param($types, ...$args);
  $s->execute();
  $row = $s->get_result()->fetch_row();
  $s->close();
  return $row ? $row[0] : null;
}

// Finds a department by name, adding it the first time it appears
function ur_department_id($conn, $name) {
  if ($name === null) return null;
  $type = (stripos($name, 'College') === 0) ? 'college' : 'office';
  $s = $conn->prepare("INSERT IGNORE INTO departments (name, type) VALUES (?, ?)");
  $s->bind_param("ss", $name, $type);
  $s->execute();
  $s->close();
  $id = ur_lookup($conn, "SELECT id FROM departments WHERE name = ?", "s", $name);
  return $id === null ? null : (int)$id;
}

// Finds a course by code, adding it (linked to its department) the first time it appears
function ur_course_id($conn, $code, $deptName) {
  if ($code === null) return null;
  $d = ur_department_id($conn, $deptName);
  $s = $conn->prepare("INSERT INTO courses (code, department_id) VALUES (?, ?)
    ON DUPLICATE KEY UPDATE department_id = COALESCE(department_id, VALUES(department_id))");
  $s->bind_param("si", $code, $d);
  $s->execute();
  $s->close();
  $id = ur_lookup($conn, "SELECT id FROM courses WHERE code = ?", "s", $code);
  return $id === null ? null : (int)$id;
}

// Puts the person in the table for $role and removes them from the other three
function ur_save_role_row($conn, $pid, $role, $courseId, $deptId, $pos) {
  foreach (UR_ROLE_TABLES as $r => $t) {
    if ($r === $role) continue;
    $d = $conn->prepare("DELETE FROM `$t` WHERE person_id = ?");
    $d->bind_param("i", $pid);
    $d->execute();
    $d->close();
  }
  $t = UR_ROLE_TABLES[$role];
  if ($role === 'student' || $role === 'alumni') {
    $s = $conn->prepare("INSERT INTO `$t` (person_id, course_id) VALUES (?, ?) ON DUPLICATE KEY UPDATE course_id = VALUES(course_id)");
    $s->bind_param("ii", $pid, $courseId);
  } else {
    $s = $conn->prepare("INSERT INTO `$t` (person_id, department_id, position) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE department_id = VALUES(department_id), position = VALUES(position)");
    $s->bind_param("iis", $pid, $deptId, $pos);
  }
  $s->execute();
  $s->close();
}

// Changes only the role and keeps what still applies:
//   student <-> alumni keep the course, faculty <-> staff keep department and position,
//   student/alumni -> faculty/staff take the course's department.
// Call inside a transaction.
function ur_change_role($conn, $pid, $newRole) {
  $s = $conn->prepare("SELECT
      COALESCE(st.course_id, al.course_id) AS course_id,
      COALESCE(fa.department_id, sf.department_id, c.department_id) AS department_id,
      COALESCE(fa.position, sf.position) AS position
    FROM people p
    LEFT JOIN students st ON st.person_id = p.id
    LEFT JOIN alumni   al ON al.person_id = p.id
    LEFT JOIN faculty  fa ON fa.person_id = p.id
    LEFT JOIN staff    sf ON sf.person_id = p.id
    LEFT JOIN courses  c  ON c.id = COALESCE(st.course_id, al.course_id)
    WHERE p.id = ?");
  $s->bind_param("i", $pid);
  $s->execute();
  $cur = $s->get_result()->fetch_assoc() ?: [];
  $s->close();

  $u = $conn->prepare("UPDATE people SET role = ? WHERE id = ?");
  $u->bind_param("si", $newRole, $pid);
  $u->execute();
  $u->close();

  $hasCourse = ($newRole === 'student' || $newRole === 'alumni');
  ur_save_role_row($conn, $pid, $newRole,
    $hasCourse ? (isset($cur['course_id']) ? (int)$cur['course_id'] : null) : null,
    $hasCourse ? null : (isset($cur['department_id']) ? (int)$cur['department_id'] : null),
    $hasCourse ? null : ($cur['position'] ?? null));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['import_people'])) {

  $flash = ['fatal' => '', 'summary' => null, 'errors' => []];

  if (!hash_equals($_SESSION['import_csrf'], $_POST['csrf'] ?? '')) {
    $flash['fatal'] = 'Invalid request. Please reload the page and try again.';

  } elseif (!isset($_FILES['csv']) || $_FILES['csv']['error'] !== UPLOAD_ERR_OK) {
    $flash['fatal'] = 'No file received, or the upload failed.';

  } elseif ($_FILES['csv']['size'] > 5 * 1024 * 1024) {
    $flash['fatal'] = 'File is too large (maximum 5 MB).';

  } elseif (strtolower(pathinfo($_FILES['csv']['name'], PATHINFO_EXTENSION)) !== 'csv') {
    $flash['fatal'] = 'Please upload a .csv file.';

  } else {

    $f = fopen($_FILES['csv']['tmp_name'], 'r');

    $firstLine = fgets($f);
    rewind($f);
    $delim = (substr_count($firstLine, ';') > substr_count($firstLine, ',')) ? ';' : ',';

    $header = fgetcsv($f, 0, $delim);
    if ($header) {
      $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
      $header    = array_map(fn($h) => strtolower(trim($h)), $header);
    }

    $mode     = (($_POST['import_mode'] ?? 'full') === 'role') ? 'role' : 'full';
    $cols     = ['id_number','first_name','middle_name','last_name','birthdate','role','course','department','position'];
    $required = ($mode === 'role') ? ['id_number','role'] : ['id_number','first_name','last_name','role'];
    $idx      = [];
    foreach ($cols as $c) {
      $pos = $header ? array_search($c, $header, true) : false;
      if ($pos !== false) $idx[$c] = $pos;
    }

    $missing = array_diff($required, array_keys($idx));
    if ($missing) {
      $flash['fatal'] = 'Missing required column(s): ' . implode(', ', $missing) . '.';
    } else {

      $roles = ['student','faculty','staff','alumni'];
      $added = $updated = $unchanged = $skipped = 0;
      $line  = 1;
      $flash['mode'] = $mode;

      if ($mode === 'role') {
        $find = $conn->prepare("SELECT id, role FROM people WHERE id_number = ? LIMIT 1");
      } else {
        // Current values, used to tell "updated" from "unchanged"
        $qCur = $conn->prepare("SELECT id, role, course, department, position FROM people_details WHERE id_number = ? LIMIT 1");
        // Shared fields go into people; course/department/position go into the role table
        // middle_name is optional: an older CSV without that column keeps the stored middle names
        $hasMiddle = isset($idx['middle_name']);
        $q = $conn->prepare("INSERT INTO people
            (id_number, first_name, middle_name, last_name, birthdate, role)
          VALUES (?,?,?,?,?,?)
          ON DUPLICATE KEY UPDATE
            first_name = VALUES(first_name),"
            . ($hasMiddle ? "\n            middle_name = VALUES(middle_name)," : "") . "
            last_name  = VALUES(last_name),
            birthdate  = VALUES(birthdate),
            role       = VALUES(role)");
      }

      while (($r = fgetcsv($f, 0, $delim)) !== false) {
        $line++;

        if (count($r) === 1 && trim((string)$r[0]) === '') continue;

        $get = function ($name) use ($r, $idx) {
          return isset($idx[$name]) && isset($r[$idx[$name]]) ? trim($r[$idx[$name]]) : '';
        };

        $id   = $get('id_number');
        $role = strtolower($get('role'));

        if ($mode === 'role') {
          if ($id === '' || strlen($id) > 8)      { $skipped++; $flash['errors'][] = "Line $line skipped: id_number is empty or longer than 8 characters."; continue; }
          if (!in_array($role, $roles, true))     { $skipped++; $flash['errors'][] = "Line $line skipped: role must be student, faculty, staff, or alumni."; continue; }

          try {
            $find->bind_param("s", $id);
            $find->execute();
            $cur = $find->get_result()->fetch_assoc();

            if (!$cur) {
              $skipped++;
              $flash['errors'][] = "Line $line skipped: ID $id was not found.";
            } elseif (strtolower($cur['role']) === $role) {
              $unchanged++;
            } else {
              // Moves the person to the new role table (e.g. students -> alumni, keeping the course)
              $conn->begin_transaction();
              ur_change_role($conn, (int)$cur['id'], $role);
              $conn->commit();
              $updated++;
            }
          } catch (Throwable $e) {
            $conn->rollback();
            $skipped++;
            $flash['errors'][] = "Line $line failed (ID $id): could not be saved.";
            error_log("users.php role import line $line: " . $e->getMessage());
          }
          continue;
        }

        $fn     = $get('first_name');
        $mn     = $get('middle_name');
        $ln     = $get('last_name');
        $bd     = $get('birthdate');
        $course = $get('course');
        $dept   = $get('department');
        $pos    = $get('position');

        $problem = '';
        if ($id === '' || strlen($id) > 8)               $problem = 'id_number is empty or longer than 8 characters';
        elseif ($fn === '' || $ln === '')                $problem = 'first_name or last_name is empty';
        elseif (!in_array($role, $roles, true))          $problem = 'role must be student, faculty, staff, or alumni';
        elseif ($bd !== '' && import_norm_date($bd) === false) $problem = 'birthdate must be YYYY/MM/DD';
        elseif (strlen($fn) > 100 || strlen($mn) > 100 || strlen($ln) > 100 ||
                strlen($course) > 30 || strlen($dept) > 100 || strlen($pos) > 100)
                                                         $problem = 'a value is too long (course: 30, others: 100 characters)';

        if ($problem !== '') {
          $skipped++;
          $flash['errors'][] = "Line $line skipped: $problem.";
          continue;
        }

        $bd     = $bd     !== '' ? import_norm_date($bd) : null;
        $mn     = $mn     !== '' ? $mn     : null;
        $course = $course !== '' ? $course : null;
        $dept   = $dept   !== '' ? $dept   : null;
        $pos    = ($pos === '' || in_array(strtoupper($pos), ['NA', 'N/A'], true)) ? null : $pos;
        $hasCourse = ($role === 'student' || $role === 'alumni');

        try {
          $conn->begin_transaction();

          $qCur->bind_param("s", $id);
          $qCur->execute();
          $cur = $qCur->get_result()->fetch_assoc();

          $q->bind_param("ssssss", $id, $fn, $mn, $ln, $bd, $role);
          $q->execute();
          $personChanged = ($q->affected_rows === 2);
          $pid = (int)ur_lookup($conn, "SELECT id FROM people WHERE id_number = ?", "s", $id);

          ur_save_role_row($conn, $pid, $role,
            $hasCourse ? ur_course_id($conn, $course, $dept) : null,
            $hasCourse ? null : ur_department_id($conn, $dept),
            $hasCourse ? null : $pos);

          $conn->commit();

          if (!$cur) {
            $added++;
          } else {
            $detailChanged = $hasCourse
              ? ((string)$cur['course'] !== (string)$course)
              : ((string)$cur['department'] !== (string)$dept || (string)$cur['position'] !== (string)$pos);
            if ($personChanged || strtolower($cur['role']) !== $role || $detailChanged) $updated++;
            else                                                                          $unchanged++;
          }
        } catch (Throwable $e) {
          $conn->rollback();
          $skipped++;
          $flash['errors'][] = "Line $line failed (ID $id): could not be saved.";
          error_log("users.php import line $line: " . $e->getMessage());
        }
      }

      if ($mode === 'role') { $find->close(); } else { $qCur->close(); $q->close(); }
      $flash['summary'] = compact('added', 'updated', 'unchanged', 'skipped');

      try {
        log_activity($conn, ($mode === 'role' ? 'IMPORT ROLE UPDATE' : 'IMPORT PEOPLE'), 'people.csv',
          "added=$added, updated=$updated, unchanged=$unchanged, skipped=$skipped",
          $isAdmin ? 'admin' : 'officer');
      } catch (Throwable $e) {
        error_log("import log error: " . $e->getMessage());
      }
    }
    fclose($f);
  }

  $_SESSION['import_flash'] = $flash;
  header("Location: users.php");
  exit;
}

$importFlash = $_SESSION['import_flash'] ?? null;
unset($_SESSION['import_flash']);

if (isset($_GET['undo_alumni'])) {
  $id = intval($_GET['undo_alumni']);
  $who = $conn->prepare("SELECT id_number, first_name, last_name, role FROM people WHERE id=?");
  $who->bind_param("i", $id);
  $who->execute();
  $wr = $who->get_result()->fetch_assoc();
  if ($wr && strtolower($wr['role']) === 'alumni' && can_undo_alumni($conn, $wr['id_number'])) {
    // Moves the person from the alumni table back to students, keeping the course
    $conn->begin_transaction();
    try {
      ur_change_role($conn, $id, 'student');
      $conn->commit();
      log_activity($conn, 'UNDO ALUMNI', trim($wr['first_name'] . ' ' . $wr['last_name']), 'ID ' . $wr['id_number'], $isAdmin ? 'admin' : 'officer');
    } catch (Throwable $e) {
      $conn->rollback();
      error_log("undo alumni failed: " . $e->getMessage());
    }
  }
  header("Location: users.php");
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

/* SIDEBAR */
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

.main { flex: 1; min-width: 0; padding: 32px; }
.header { display: flex; justify-content: space-between; align-items: center; gap: 16px; flex-wrap: wrap; margin-bottom: 28px; }
.header-left h1 { font-size: 22px; font-weight: 600; }
.header-left p { font-size: 13px; color: var(--muted); margin-top: 4px; }
.header-actions { display: flex; gap: 10px; flex-wrap: wrap; }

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

.import-panel {
  display: none;
  padding: 22px 24px;
  margin-bottom: 20px;
}
.import-panel.open { display: block; }
.import-panel h2 { font-size: 16px; font-weight: 600; margin-bottom: 6px; }
.mode-row { display: flex; flex-wrap: wrap; gap: 8px 22px; margin-bottom: 14px; }
.mode-opt { font-size: 13px; font-weight: 600; cursor: pointer; display: inline-flex; align-items: center; gap: 8px; }
.mode-opt input { accent-color: var(--navy); }
.import-help { font-size: 13px; line-height: 1.7; color: #3c4a63; margin-bottom: 16px; }
.import-help code { background: #eef3fa; padding: 2px 6px; border-radius: 6px; font-size: 12px; }
.import-help a { color: var(--navy); font-weight: 600; }
.import-form { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; }
.import-form input[type=file] {
  flex: 1; min-width: 220px;
  padding: 10px 12px; font-size: 13px; font-family: inherit;
  background: #f4f7fb; border: 1px dashed #9aabc2; border-radius: 10px;
}
.import-form .btn-primary { background: var(--navy); color: #fff; border-color: var(--navy); }
.import-form .btn-primary:hover { background: #274a7b; border-color: #274a7b; box-shadow: 0 8px 20px rgba(28,58,94,0.25); }
.import-form .btn-primary:disabled { opacity: .5; cursor: not-allowed; transform: none; box-shadow: none; }

.alert { margin-bottom: 18px; padding: 12px 16px; font-size: 13px; border-radius: 12px; }
.alert.err { color: #9b2c2c; background: #fdecec; border: 1px solid #f3c4c4; }
.alert.ok  { color: #1d5e36; background: #e8f6ee; border: 1px solid #bfe3cd; }
.alert .stats { display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; margin-top: 10px; text-align: center; }
.alert .stats div { background: #fff; border: 1px solid #bfe3cd; border-radius: 10px; padding: 10px 4px; }
.alert .stats b { display: block; font-size: 22px; }
.alert .stats span { font-size: 11px; text-transform: uppercase; letter-spacing: .06em; color: #5d7a69; }
.errlist { max-height: 200px; overflow-y: auto; margin-top: 8px; line-height: 1.7; }

@media (max-width: 600px) { .alert .stats { grid-template-columns: repeat(2, 1fr); } }
@media (max-width: 900px) { table { min-width: 950px; } }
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
    <a class="nav-item" href="admin_dashboard.php" data-tip="Dashboard" aria-label="Dashboard"><span class="nav-icon"><?= icon('home') ?></span><span class="nav-label">Dashboard</span></a>
  <a class="nav-item active" aria-current="page" href="users.php" data-tip="Users" aria-label="Users"><span class="nav-icon"><?= icon('user') ?></span><span class="nav-label">Users</span></a>
  <a class="nav-item" href="manage_security.php" data-tip="Security Accounts" aria-label="Security Accounts"><span class="nav-icon"><?= icon('lock') ?></span><span class="nav-label">Security Accounts</span></a>
  <a class="nav-item" href="admin_logs.php" data-tip="Access Logs" aria-label="Access Logs"><span class="nav-icon"><?= icon('list') ?></span><span class="nav-label">Access Logs</span></a>
  <a class="nav-item" href="security_summary.php?from=admin" data-tip="Security Overview" aria-label="Security Overview"><span class="nav-icon"><?= icon('chart') ?></span><span class="nav-label">Security Overview</span></a>
  <a class="nav-item" href="authentication_logs.php?from=admin" data-tip="Activity Logs" aria-label="Activity Logs"><span class="nav-icon"><?= icon('list') ?></span><span class="nav-label">Activity Logs</span></a>
  <div class="sidebar-divider user-divider"></div>
  <div class="sidebar-user" title="<?= htmlspecialchars($loggedName) ?>">
    <span class="su-avatar"><?= htmlspecialchars(strtoupper(substr($loggedName, 0, 1))) ?></span>
    <span class="su-text">
      <span class="su-name"><?= htmlspecialchars($loggedName) ?></span>
      <span class="su-label">Administrator</span>
    </span>
  </div>
  <a class="nav-item logout-item" href="admin_logout.php" data-tip="Logout" aria-label="Logout"><span class="nav-icon"><?= icon('logout') ?></span><span class="nav-label">Logout</span></a>
</nav>

<main class="main">

  <div class="header">
    <div class="header-left">
      <h1>Registered Users</h1>
      <p>Manage and view all registered campus members.</p>
    </div>
    <div class="header-actions">
      <button type="button" class="btn" id="importToggle" aria-expanded="<?= ($importFlash && $importFlash['fatal']) ? 'true' : 'false' ?>" aria-controls="importPanel" onclick="toggleImport()">Import User</button>
    </div>
  </div>

  <?php if ($importFlash): ?>
    <?php if ($importFlash['fatal']): ?>
      <div class="alert err" role="alert"><?= htmlspecialchars($importFlash['fatal']) ?></div>
    <?php endif; ?>

    <?php if ($importFlash['summary']): ?>
      <div class="alert ok" role="status">
        <?= (($importFlash['mode'] ?? 'full') === 'role') ? 'Role update finished.' : 'Import finished.' ?>
        <div class="stats">
          <div><b><?= (int)$importFlash['summary']['added'] ?></b><span>Added</span></div>
          <div><b><?= (int)$importFlash['summary']['updated'] ?></b><span>Updated</span></div>
          <div><b><?= (int)$importFlash['summary']['unchanged'] ?></b><span>Unchanged</span></div>
          <div><b><?= (int)$importFlash['summary']['skipped'] ?></b><span>Skipped</span></div>
        </div>
        <?php if ((($importFlash['mode'] ?? 'full') !== 'role') && $importFlash['summary']['added'] > 0): ?>
          <p style="margin-top:10px;">New people appear in the table below once their face has been enrolled.</p>
        <?php endif; ?>
      </div>
    <?php endif; ?>

    <?php if (!empty($importFlash['errors'])): ?>
      <div class="alert err">
        Some rows were not imported:
        <div class="errlist">
          <?php foreach (array_slice($importFlash['errors'], 0, 200) as $e): ?>
            <?= htmlspecialchars($e) ?><br>
          <?php endforeach; ?>
          <?php if (count($importFlash['errors']) > 200): ?>
            ...and <?= count($importFlash['errors']) - 200 ?> more.
          <?php endif; ?>
        </div>
      </div>
    <?php endif; ?>
  <?php endif; ?>

  <div class="container import-panel" id="importPanel">
    <h2>Import User from CSV</h2>

    <div class="mode-row" role="radiogroup" aria-label="Import mode">
      <label class="mode-opt"><input type="radio" name="mode_pick" value="full" checked onchange="setMode(this.value)"> Full import (add / update everything)</label>
      <label class="mode-opt"><input type="radio" name="mode_pick" value="role" onchange="setMode(this.value)"> Update role only (e.g. student &rarr; alumni)</label>
    </div>

    <div class="import-help" id="helpFull">
      Add or update students, faculty, staff, and alumni from an EDPO file. First row must be the header:<br>
      <code>id_number, first_name, middle_name, last_name, birthdate, role, course, department, position</code><br>
      &bull; <code>middle_name</code>: optional (leave the cell blank if none) &nbsp;
      &bull; <code>id_number</code>: up to 8 characters, unique &nbsp;
      &bull; <code>role</code>: <code>student</code>, <code>faculty</code>, <code>staff</code>, or <code>alumni</code> &nbsp;
      &bull; <code>birthdate</code>: <code>YYYY/MM/DD</code> (optional)<br>
      An existing <code>id_number</code> is updated and a new one is added. Blank cells clear the old value. IN/OUT status is never changed.<br>
      Faces are not imported here: each person registers their own face on the registration page.
      <a href="users.php?template=1">Download blank template</a>
    </div>

    <div class="import-help" id="helpRole" style="display:none;">
      Change only the role of people who already exist. The CSV needs just two columns:<br>
      <code>id_number, role</code><br>
      &bull; Nothing else is touched (name, course, department, face data, IN/OUT status).<br>
      &bull; An <code>id_number</code> that is not in the system is skipped and listed, never created.
      <a href="users.php?template=role">Download role-update template</a>
    </div>

    <form class="import-form" id="importForm" method="POST" enctype="multipart/form-data">
      <input type="hidden" name="import_people" value="1">
      <input type="hidden" name="import_mode" id="importMode" value="full">
      <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['import_csrf']) ?>">
      <input type="file" name="csv" id="csvInput" accept=".csv" required>
      <button type="submit" class="btn btn-primary" id="importBtn">Upload &amp; Import</button>
    </form>
  </div>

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

</main>

<script>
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

  <?php if ($importFlash && $importFlash['fatal']): ?>
  toggleImport();
  <?php endif; ?>

  applyFilters();
});

function toggleImport() {
  var panel = document.getElementById('importPanel');
  var btn = document.getElementById('importToggle');
  var open = panel.classList.toggle('open');
  btn.setAttribute('aria-expanded', open ? 'true' : 'false');
}

function setMode(m) {
  document.getElementById('importMode').value = (m === 'role') ? 'role' : 'full';
  document.getElementById('helpFull').style.display = (m === 'full') ? '' : 'none';
  document.getElementById('helpRole').style.display = (m === 'role') ? '' : 'none';
  document.getElementById('importBtn').textContent = (m === 'role') ? 'Upload & Update Roles' : 'Upload & Import';
}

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