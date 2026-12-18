<?php
// Returns everything stored about one person, as JSON, for the details popup
// on users.php, officer_users.php and edp.php.
//   GET person_details.php?id=<id_number>   or   ?pid=<person id> (for people with no ID number yet)
//   GET person_details.php?pid=<person id>&cor=1   returns the COR file itself
session_start();
require_once __DIR__ . '/db.php';
include_once __DIR__ . '/auth.php';
require_once __DIR__ . '/gate_block_lib.php';
require_auth($conn, ['admin', 'officer', 'edp']);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function out($code, $arr) {
  http_response_code($code);
  echo json_encode($arr, JSON_UNESCAPED_UNICODE);
  exit;
}

// One row, or null. Returns null (instead of failing) if a table or column does not exist yet,
// so the popup still works before every SQL update was run.
function row1($conn, $sql, $types = '', ...$args) {
  try {
    $s = $conn->prepare($sql);
    if (!$s) return null;
    if ($types !== '') $s->bind_param($types, ...$args);
    $s->execute();
    $r = $s->get_result()->fetch_assoc();
    $s->close();
    return $r ?: null;
  } catch (Throwable $e) {
    return null;
  }
}

function img($v) {
  $v = trim((string)$v);
  if ($v === '') return null;
  return str_starts_with($v, 'data:image') ? $v : 'data:image/jpeg;base64,' . $v;
}

$byPid = (int)($_GET['pid'] ?? 0);

// The COR file of an old student (PDF or picture)
if ($byPid > 0 && ($_GET['cor'] ?? '') === '1') {
  header_remove('Content-Type');
  $c = row1($conn, "SELECT mime, file FROM cor_files WHERE person_id = ?", "i", $byPid);
  $comma = $c ? strpos($c['file'], ',') : false;
  $bin = $comma === false ? false : base64_decode(substr($c['file'], $comma + 1), true);
  if ($bin === false || !in_array($c['mime'], ['application/pdf', 'image/jpeg'], true)) { http_response_code(404); exit('No COR.'); }
  header('Content-Type: ' . $c['mime']);
  header('Content-Disposition: inline; filename="COR.' . ($c['mime'] === 'application/pdf' ? 'pdf' : 'jpg') . '"');
  header('X-Content-Type-Options: nosniff');
  echo $bin;
  exit;
}

if ($byPid > 0) {
  $p = row1($conn, "SELECT * FROM people WHERE id = ?", "i", $byPid);
} else {
  $idn = trim((string)($_GET['id'] ?? ''));
  if (!preg_match('/^[0-9A-Za-z\-]{1,8}$/', $idn)) out(400, ['error' => 'Invalid ID number.']);
  $p = row1($conn, "SELECT * FROM people WHERE id_number = ?", "s", $idn);
}
if (!$p) out(404, ['error' => 'Person not found.']);
$pid  = (int)$p['id'];
$role = strtolower((string)$p['role']);

// Age from birthdate
$age = null;
if (!empty($p['birthdate'])) {
  try { $age = (new DateTime($p['birthdate']))->diff(new DateTime('today'))->y; } catch (Throwable $e) {}
}

// Role details
$roleRow = null;
if ($role === 'student' || $role === 'alumni') {
  $t = $role === 'student' ? 'students' : 'alumni';
  $roleRow = row1($conn, "SELECT r.*, c.code AS course_code, c.name AS course_name, d.name AS department
                          FROM `$t` r LEFT JOIN courses c ON c.id = r.course_id
                          LEFT JOIN departments d ON d.id = c.department_id
                          WHERE r.person_id = ?", "i", $pid);
} elseif ($role === 'faculty' || $role === 'staff') {
  $roleRow = row1($conn, "SELECT r.*, d.name AS department FROM `$role` r
                          LEFT JOIN departments d ON d.id = r.department_id
                          WHERE r.person_id = ?", "i", $pid);
}

$ec   = row1($conn, "SELECT full_name, relationship, phone, address, updated_at FROM emergency_contacts WHERE person_id = ?", "i", $pid);
$face = row1($conn, "SELECT image, created_at, consent_at, consent_version, enrolled_role,
                            (descriptor IS NOT NULL AND descriptor <> '') AS has_face
                     FROM face_data WHERE person_id = ?", "i", $pid);
$photo = row1($conn, "SELECT image, uploaded_at FROM id_photos WHERE person_id = ?", "i", $pid);
$sig   = row1($conn, "SELECT image, signed_at FROM signatures WHERE person_id = ?", "i", $pid);
$cor   = row1($conn, "SELECT mime, uploaded_at FROM cor_files WHERE person_id = ?", "i", $pid);
$last  = row1($conn, "SELECT logged_at AS last_scan, event AS last_event FROM access_logs
                     WHERE person_id = ? AND event IN ('ENTRY','EXIT') ORDER BY logged_at DESC LIMIT 1", "i", $pid);
$block = row1($conn, "SELECT reason, blocked_by, blocked_at FROM gate_blocks WHERE person_id = ?", "i", $pid);

$full = implode(' ', array_filter([$p['first_name'] ?? '', $p['middle_name'] ?? '', $p['last_name'] ?? ''],
                                  fn($x) => trim((string)$x) !== ''));

out(200, [
  'pid'         => $pid,
  'block'       => $block,
  'can_block'   => auth_role() === 'edp',
  'csrf'        => csrf_token(),
  'id_number'   => ($p['id_number'] === null || $p['id_number'] === '') ? null : $p['id_number'],
  'full_name'   => $full,
  'first_name'  => $p['first_name'] ?? '',
  'middle_name' => $p['middle_name'] ?? null,
  'last_name'   => $p['last_name'] ?? '',
  'email'       => $p['email'] ?? null,
  'birthdate'   => $p['birthdate'] ?? null,
  'age'         => $age,
  'blood_type'  => array_key_exists('blood_type', $p) ? ($p['blood_type'] ?? 'N/A') : null,
  'role'        => $role,
  'status'      => $p['status'] ?? null,
  'created_at'  => $p['created_at'] ?? null,
  'id_released_at' => $p['id_released_at'] ?? null,
  'last_scan'   => $last['last_scan'] ?? null,
  'last_event'  => $last['last_event'] ?? null,

  'department'  => $roleRow['department'] ?? null,
  'course_code' => $roleRow['course_code'] ?? null,
  'course_name' => $roleRow['course_name'] ?? null,
  'year_graduated' => $roleRow['year_graduated'] ?? null,
  'position'    => $roleRow['position'] ?? null,     // faculty: academic rank
  'tin'         => $roleRow['tin'] ?? null,
  'gsis_no'     => $roleRow['gsis_no'] ?? null,

  'emergency'   => $ec,

  'face_registered' => $face ? (bool)$face['has_face'] : false,
  'face_image'      => $face ? img($face['image']) : null,
  'face_at'         => $face['created_at'] ?? null,
  'consent_at'      => $face['consent_at'] ?? null,
  'consent_version' => $face['consent_version'] ?? null,
  'enrolled_role'   => $face['enrolled_role'] ?? null,

  'id_photo'    => $photo ? img($photo['image']) : null,
  'id_photo_at' => $photo['uploaded_at'] ?? null,
  'signature'   => $sig['image'] ?? null,
  'signed_at'   => $sig['signed_at'] ?? null,

  'cor_url'     => $cor ? 'person_details.php?pid=' . $pid . '&cor=1' : null,
  'cor_mime'    => $cor['mime'] ?? null,
  'cor_at'      => $cor['uploaded_at'] ?? null,
]);