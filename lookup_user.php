<?php
session_start();
include 'db.php';
header('Content-Type: application/json; charset=utf-8');

function out($code, $arr) { http_response_code($code); echo json_encode($arr); exit; }

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(405, ['error' => 'Method not allowed']);

$now = time();
$_SESSION['lookup_requests'] = array_values(array_filter(
  $_SESSION['lookup_requests'] ?? [],
  fn($t) => $t > $now - 60
));
if (count($_SESSION['lookup_requests']) >= 30) out(429, ['error' => 'Too many lookups. Wait a minute.']);
$_SESSION['lookup_requests'][] = $now;

$data      = json_decode(file_get_contents('php://input'), true);
$code      = trim($data['barcode']   ?? '');
$birthdate = trim($data['birthdate'] ?? '');
$type      = trim($data['type']      ?? '');   // "alumni" when sent from the alumni registration page

if (!preg_match('/^[0-9]{1,8}$/', $code)) {
  out(400, ['error' => 'Unreadable barcode. Try again or type the ID number.']);
}

if ($birthdate === '') {
  $stmt = $conn->prepare("
    SELECT (fd.descriptor IS NOT NULL AND fd.descriptor <> '') AS has_face
    FROM people p LEFT JOIN face_data fd ON fd.person_id = p.id
    WHERE p.id_number = ? LIMIT 1
  ");
  $stmt->bind_param("s", $code);
  $stmt->execute();
  $hasFace = 0;
  $stmt->bind_result($hasFace);
  $found = $stmt->fetch();
  $stmt->close();

  if (!$found) out(404, ['error' => 'ID not found. Ask the administrator to add you first.']);
  out(200, ['found' => true, 'has_face' => (bool)$hasFace]);
}

if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $birthdate, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
  out(400, ['error' => 'Enter a valid date of birth.']);
}

$ip = $_SERVER['REMOTE_ADDR'] ?? '';

function failCount($conn, $col, $val) {
  $col = ($col === 'ip') ? 'ip' : 'identifier';
  $n = 0;
  $s = $conn->prepare("SELECT COUNT(*) FROM login_attempts WHERE scope = 'lookup' AND $col = ? AND attempted_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)");
  if (!$s) { error_log("login_attempts query failed: " . $conn->error); return 0; }
  $s->bind_param("s", $val);
  $s->execute();
  $s->bind_result($n);
  $s->fetch();
  $s->close();
  return (int)$n;
}

if (failCount($conn, 'ip', $ip) >= 5 || failCount($conn, 'identifier', $code) >= 5) {
  out(429, ['error' => 'Too many failed attempts. Try again in 15 minutes or ask the administrator.']);
}

$stmt = $conn->prepare("
  SELECT p.id, p.first_name, p.last_name, p.birthdate, p.role, p.course, p.department,
         (fd.descriptor IS NOT NULL AND fd.descriptor <> '') AS has_face,
         fd.enrolled_role
  FROM people_details p LEFT JOIN face_data fd ON fd.person_id = p.id
  WHERE p.id_number = ? LIMIT 1
");
$stmt->bind_param("s", $code);
$stmt->execute();
$stmt->bind_result($pid, $fn, $ln, $dbBirth, $role, $course, $dept, $hasFace, $enrolledRole);
$found = $stmt->fetch();
$stmt->close();

$verified = $found && hash_equals(substr((string)$dbBirth, 0, 10), $birthdate);

if (!$verified) {
  unset($_SESSION['scan_barcode'], $_SESSION['verified_at']);
  $log = $conn->prepare("INSERT INTO login_attempts (scope, ip, identifier) VALUES ('lookup', ?, ?)");
  if ($log) {
    $log->bind_param("ss", $ip, $code);
    $log->execute();
    $log->close();
  }
  out(401, ['error' => 'Date of birth does not match our records.']);
}

$roleLc     = strtolower(trim((string)$role));
$enrolledLc = strtolower((string)$enrolledRole);

// Alumni registration is for students only: block anyone who is not a student/alumni
if ($type === 'alumni' && !in_array($roleLc, ['student', 'alumni'], true)) {
  unset($_SESSION['scan_barcode'], $_SESSION['verified_at']);
  out(403, ['error' => 'Alumni registration applies to students only.', 'role' => $role]);
}

if ($hasFace && $roleLc === 'alumni' && $enrolledLc === 'alumni') {
  unset($_SESSION['scan_barcode'], $_SESSION['verified_at']);
  out(200, [
    'found'          => true,
    'has_face'       => true,
    'can_reenroll'   => false,
    'already_alumni' => true,
    'name'           => "$fn $ln",
  ]);
}

if ($hasFace && $roleLc !== 'alumni') {
  unset($_SESSION['scan_barcode'], $_SESSION['verified_at']);
  $graduationPending = ($roleLc === 'student');
  out(200, [
    'found'              => true,
    'has_face'           => true,
    'graduation_pending' => $graduationPending,
    'name'               => "$fn $ln",
    'role'               => $role,
  ]);
}

session_regenerate_id(true);
$_SESSION['scan_barcode'] = $code;
$_SESSION['verified_at']  = time();

if ($hasFace) {
  out(200, [
    'found'        => true,
    'has_face'     => true,
    'can_reenroll' => true,
    'barcode'      => $code,
    'name'         => "$fn $ln",
    'role'         => $role,
    'course'       => $course,
    'department'   => $dept,
  ]);
}

out(200, [
  'found'      => true,
  'has_face'   => false,
  'barcode'    => $code,
  'name'       => "$fn $ln",
  'role'       => $role,
  'course'     => $course,
  'department' => $dept,
]);