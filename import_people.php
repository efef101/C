<?php
session_start();
include 'db.php';


if (empty($_SESSION['admin_logged_in'])) {
  http_response_code(403);
  exit('Admins only.');
}


if (isset($_GET['template'])) {
  header('Content-Type: text/csv; charset=utf-8');
  header('Content-Disposition: attachment; filename="people_import_template.csv"');
  echo "id_number,first_name,middle_name,last_name,birthdate,role,course,department,position\n";
  echo "1360001,Juan,Perez,Dela Cruz,1985-03-12,faculty,,College of CICT,Instructor I\n";
  exit;
}


if (empty($_SESSION['import_csrf'])) {
  $_SESSION['import_csrf'] = bin2hex(random_bytes(32));
}


function logImport($conn, $details) {
  try {
    $staffId = $_SESSION['staff_ids']['admin'] ?? null;
    $name    = (string)($_SESSION['admin_username'] ?? '');
    $role    = 'admin';
    $action  = 'IMPORT_PEOPLE';
    $target  = null;
    $label   = 'people.csv';
    $ip      = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);

    $q = $conn->prepare("INSERT INTO activity_logs
      (actor_staff_id, actor_name_snapshot, actor_role, action, target_person_id, target_label, details, ip_address)
      VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
    $q->bind_param("isssisss", $staffId, $name, $role, $action, $target, $label, $details, $ip);
    $q->execute();
    $q->close();
  } catch (Throwable $e) {
    error_log("logImport error: " . $e->getMessage());
  }
}

function validDate($d) {
  $x = DateTime::createFromFormat('Y-m-d', $d);
  return $x && $x->format('Y-m-d') === $d;
}


$summary = null;
$errors  = [];
$fatal   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

  if (!hash_equals($_SESSION['import_csrf'], $_POST['csrf'] ?? '')) {
    $fatal = 'Invalid request. Please reload the page and try again.';

  } elseif (!isset($_FILES['csv']) || $_FILES['csv']['error'] !== UPLOAD_ERR_OK) {
    $fatal = 'No file received, or the upload failed.';

  } elseif ($_FILES['csv']['size'] > 5 * 1024 * 1024) {
    $fatal = 'File is too large (maximum 5 MB).';

  } elseif (strtolower(pathinfo($_FILES['csv']['name'], PATHINFO_EXTENSION)) !== 'csv') {
    $fatal = 'Please upload a .csv file.';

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

    $cols     = ['id_number','first_name','middle_name','last_name','birthdate','role','course','department','position'];
    $required = ['id_number','first_name','last_name','role'];
    $idx      = [];
    foreach ($cols as $c) {
      $pos = $header ? array_search($c, $header, true) : false;
      if ($pos !== false) $idx[$c] = $pos;
    }

    $missing = array_diff($required, array_keys($idx));
    if ($missing) {
      $fatal = 'Missing required column(s): ' . implode(', ', $missing) . '.';
    } else {

      $roles      = ['student','faculty','staff','alumni'];
      $roleTables = ['student' => 'students', 'alumni' => 'alumni', 'faculty' => 'faculty', 'staff' => 'staff'];

      // Current values, used to tell "updated" from "unchanged"
      $qCur = $conn->prepare("SELECT id, role, course, department, position FROM people_details WHERE id_number = ? LIMIT 1");

      // Shared fields go into people
      // middle_name is optional: an older CSV without that column keeps the stored middle names
      $hasMiddle = isset($idx['middle_name']);
      $qPerson = $conn->prepare("INSERT INTO people
          (id_number, first_name, middle_name, last_name, birthdate, role)
        VALUES (?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE
          first_name = VALUES(first_name),"
          . ($hasMiddle ? "\n          middle_name = VALUES(middle_name)," : "") . "
          last_name  = VALUES(last_name),
          birthdate  = VALUES(birthdate),
          role       = VALUES(role)");
      $qPersonId = $conn->prepare("SELECT id FROM people WHERE id_number = ? LIMIT 1");

      // Lookup tables: add a department or course the first time it appears
      $qDeptAdd   = $conn->prepare("INSERT IGNORE INTO departments (name, type) VALUES (?, ?)");
      $qDeptId    = $conn->prepare("SELECT id FROM departments WHERE name = ? LIMIT 1");
      $qCourseAdd = $conn->prepare("INSERT INTO courses (code, department_id) VALUES (?, ?)
        ON DUPLICATE KEY UPDATE department_id = COALESCE(department_id, VALUES(department_id))");
      $qCourseId  = $conn->prepare("SELECT id FROM courses WHERE code = ? LIMIT 1");

      // Role tables: a person is in exactly one of them
      $qDel = [];
      foreach ($roleTables as $t) {
        $qDel[$t] = $conn->prepare("DELETE FROM `$t` WHERE person_id = ?");
      }
      $qRole = [
        'students' => $conn->prepare("REPLACE INTO students (person_id, course_id) VALUES (?, ?)"),
        'alumni'   => $conn->prepare("REPLACE INTO alumni (person_id, course_id) VALUES (?, ?)"),
        'faculty'  => $conn->prepare("REPLACE INTO faculty (person_id, department_id, position) VALUES (?, ?, ?)"),
        'staff'    => $conn->prepare("REPLACE INTO staff (person_id, department_id, position) VALUES (?, ?, ?)"),
      ];

      $fetchId = function ($stmt, $value) {
        $stmt->bind_param("s", $value);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        return $row ? (int)$row['id'] : null;
      };

      $deptId = function ($name) use ($qDeptAdd, $qDeptId, $fetchId) {
        if ($name === null) return null;
        $type = (stripos($name, 'College') === 0) ? 'college' : 'office';
        $qDeptAdd->bind_param("ss", $name, $type);
        $qDeptAdd->execute();
        return $fetchId($qDeptId, $name);
      };

      $courseId = function ($code, $deptName) use ($qCourseAdd, $qCourseId, $fetchId, $deptId) {
        if ($code === null) return null;
        $d = $deptId($deptName);
        $qCourseAdd->bind_param("si", $code, $d);
        $qCourseAdd->execute();
        return $fetchId($qCourseId, $code);
      };

      $added = $updated = $unchanged = $skipped = 0;
      $line  = 1;

      while (($r = fgetcsv($f, 0, $delim)) !== false) {
        $line++;

        if (count($r) === 1 && trim((string)$r[0]) === '') continue;

        $get = function ($name) use ($r, $idx) {
          return isset($idx[$name]) && isset($r[$idx[$name]]) ? trim($r[$idx[$name]]) : '';
        };

        $id     = $get('id_number');
        $fn     = $get('first_name');
        $mn     = $get('middle_name');
        $ln     = $get('last_name');
        $bd     = $get('birthdate');
        $role   = strtolower($get('role'));
        $course = $get('course');
        $dept   = $get('department');
        $pos    = $get('position');

        $problem = '';
        if ($id === '' || strlen($id) > 8)               $problem = 'id_number is empty or longer than 8 characters';
        elseif ($fn === '' || $ln === '')                $problem = 'first_name or last_name is empty';
        elseif (!in_array($role, $roles, true))          $problem = 'role must be student, faculty, staff, or alumni';
        elseif ($bd !== '' && !validDate($bd))           $problem = 'birthdate must be YYYY-MM-DD';
        elseif (strlen($fn) > 100 || strlen($mn) > 100 || strlen($ln) > 100 ||
                strlen($course) > 30 || strlen($dept) > 100 || strlen($pos) > 100)
                                                         $problem = 'a value is too long (course: 30, others: 100 characters)';

        if ($problem !== '') {
          $skipped++;
          $errors[] = "Line $line skipped: $problem.";
          continue;
        }

        $bd     = $bd     !== '' ? $bd     : null;
        $mn     = $mn     !== '' ? $mn     : null;
        $course = $course !== '' ? $course : null;
        $dept   = $dept   !== '' ? $dept   : null;
        $pos    = ($pos === '' || in_array(strtoupper($pos), ['NA', 'N/A'], true)) ? null : $pos;

        $hasCourse = in_array($role, ['student', 'alumni'], true);
        $table     = $roleTables[$role];

        try {
          $conn->begin_transaction();

          $qCur->bind_param("s", $id);
          $qCur->execute();
          $cur = $qCur->get_result()->fetch_assoc();

          $qPerson->bind_param("ssssss", $id, $fn, $mn, $ln, $bd, $role);
          $qPerson->execute();
          $personChanged = ($qPerson->affected_rows === 2);
          $pid = $fetchId($qPersonId, $id);

          // Remove the person from every other role table (handles role changes)
          foreach ($qDel as $t => $stmt) {
            if ($t === $table) continue;
            $stmt->bind_param("i", $pid);
            $stmt->execute();
          }

          if ($hasCourse) {
            $cid = $courseId($course, $dept);
            $qRole[$table]->bind_param("ii", $pid, $cid);
          } else {
            $did = $deptId($dept);
            $qRole[$table]->bind_param("iis", $pid, $did, $pos);
          }
          $qRole[$table]->execute();

          $conn->commit();

          if (!$cur) {
            $added++;
          } else {
            $detailChanged = $hasCourse
              ? ((string)$cur['course'] !== (string)$course)
              : ((string)$cur['department'] !== (string)$dept || (string)$cur['position'] !== (string)$pos);
            if ($personChanged || $cur['role'] !== $role || $detailChanged) $updated++;
            else                                                              $unchanged++;
          }
        } catch (Throwable $e) {
          $conn->rollback();
          $skipped++;
          $errors[] = "Line $line failed (ID $id): could not be saved.";
          error_log("import_people line $line: " . $e->getMessage());
        }
      }

      $summary = compact('added', 'updated', 'unchanged', 'skipped');
      logImport($conn, "added=$added, updated=$updated, unchanged=$unchanged, skipped=$skipped");
    }
    fclose($f);
  }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Import People | CACS</title>
  <link rel="icon" type="image/png" href="logo.png">

  <style>
    *{ margin:0; padding:0; box-sizing:border-box; }

    body{
      font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;
      background:#f4f7fb;
      color:#16233d;
      min-height:100vh;
      padding:30px 18px;
    }

    .card{
      max-width:720px;
      margin:0 auto;
      background:#ffffff;
      border:1px solid #dce4ef;
      border-radius:24px;
      padding:36px;
      box-shadow:0 10px 30px rgba(15,36,64,0.10);
    }

    h1{ font-size:26px; margin-bottom:6px; }
    .sub{ color:#8a9bb5; font-size:14px; margin-bottom:24px; }

    .box{
      background:#f4f7fb;
      border:1px solid #dce4ef;
      border-radius:14px;
      padding:16px 18px;
      font-size:13px;
      line-height:1.6;
      margin-bottom:22px;
    }
    .box code{
      background:#e7edf6;
      padding:2px 6px;
      border-radius:6px;
      font-size:12px;
    }
    .box a{ color:#1f3b63; font-weight:600; }

    input[type=file]{
      width:100%;
      padding:14px;
      font-size:14px;
      background:#f4f7fb;
      border:1px dashed #9aabc2;
      border-radius:14px;
      margin-bottom:18px;
    }

    button{
      width:100%;
      height:52px;
      font-size:16px;
      font-weight:700;
      font-family:inherit;
      color:#ffffff;
      background:#1f3b63;
      border:none;
      border-radius:14px;
      cursor:pointer;
      transition:background 0.2s ease;
    }
    button:hover{ background:#274a7b; }

    .alert{
      margin-bottom:20px;
      padding:12px 16px;
      font-size:14px;
      border-radius:12px;
    }
    .alert.err{ color:#9b2c2c; background:#fdecec; border:1px solid #f3c4c4; }
    .alert.ok { color:#1d5e36; background:#e8f6ee; border:1px solid #bfe3cd; }

    .stats{
      display:grid;
      grid-template-columns:repeat(4,1fr);
      gap:10px;
      margin-top:10px;
      text-align:center;
    }
    .stats div{ background:#ffffff; border:1px solid #bfe3cd; border-radius:10px; padding:10px 4px; }
    .stats b{ display:block; font-size:22px; }
    .stats span{ font-size:11px; text-transform:uppercase; letter-spacing:0.06em; color:#5d7a69; }

    .errlist{
      max-height:220px;
      overflow-y:auto;
      margin-top:12px;
      font-size:13px;
      line-height:1.7;
    }

    .back{
      display:inline-block;
      margin-top:22px;
      font-size:14px;
      color:#1f3b63;
      text-decoration:none;
    }
    .back:hover{ text-decoration:underline; }

    @media(max-width:500px){
      .card{ padding:24px 18px; }
      .stats{ grid-template-columns:repeat(2,1fr); }
    }
  </style>
</head>
<body>

<div class="card">

  <h1>Import People</h1>
  <p class="sub">Upload a CSV file from EDPO to add or update students, faculty, staff, and alumni.</p>

  <?php if ($fatal): ?>
    <div class="alert err" role="alert"><?= htmlspecialchars($fatal) ?></div>
  <?php endif; ?>

  <?php if ($summary): ?>
    <div class="alert ok" role="status">
      Import finished.
      <div class="stats">
        <div><b><?= $summary['added'] ?></b><span>Added</span></div>
        <div><b><?= $summary['updated'] ?></b><span>Updated</span></div>
        <div><b><?= $summary['unchanged'] ?></b><span>Unchanged</span></div>
        <div><b><?= $summary['skipped'] ?></b><span>Skipped</span></div>
      </div>
    </div>

    <?php if ($errors): ?>
      <div class="alert err">
        Some rows were not imported:
        <div class="errlist">
          <?php foreach (array_slice($errors, 0, 200) as $e): ?>
            <?= htmlspecialchars($e) ?><br>
          <?php endforeach; ?>
          <?php if (count($errors) > 200): ?>
            ...and <?= count($errors) - 200 ?> more.
          <?php endif; ?>
        </div>
      </div>
    <?php endif; ?>
  <?php endif; ?>

  <div class="box">
    <b>CSV format</b> (first row must be the header):<br>
    <code>id_number, first_name, middle_name, last_name, birthdate, role, course, department, position</code><br><br>
    &bull; <code>middle_name</code>: optional (leave the cell blank if none)<br>
    &bull; <code>id_number</code>: up to 8 characters, must be unique<br>
    &bull; <code>role</code>: <code>student</code>, <code>faculty</code>, <code>staff</code>, or <code>alumni</code><br>
    &bull; <code>birthdate</code>: <code>YYYY-MM-DD</code> (optional)<br>
    &bull; An existing <code>id_number</code> is updated; a new one is added.<br>
    &bull; IN/OUT status is never changed by an import.<br><br>
    <a href="import_people.php?template">Download blank template</a>
  </div>

  <form method="POST" enctype="multipart/form-data">
    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['import_csrf']) ?>">
    <input type="file" name="csv" accept=".csv" required>
    <button type="submit">Import</button>
  </form>

  <a class="back" href="admin_dashboard.php">&larr; Back to dashboard</a>

</div>

</body>
</html>