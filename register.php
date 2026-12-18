<?php
session_start();
include 'db.php';

error_log("DB in use: " . $conn->query("SELECT DATABASE()")->fetch_row()[0]
  . " | face_data rows: " . $conn->query("SELECT COUNT(*) FROM face_data")->fetch_row()[0]);


define('CONSENT_VERSION', '2026-10-v1');
define('FACE_MATCH_THRESHOLD', 0.4);       

$data = json_decode(file_get_contents("php://input"), true);
if (!$data) {
  die("Invalid data received.");
}

if (($data['consent'] ?? false) !== true) {
  die("Consent is required to register your face. Please read the privacy notice and tick the consent box.");
}
if (!hash_equals(CONSENT_VERSION, (string)($data['consent_version'] ?? ''))) {
  die("The privacy notice was updated. Please reload the page and read it again.");
}

// "barcode" is the ID number, or "P<person id>" for a new student who has no ID number yet
$barcode        = trim($data['barcode']         ?? '');
$descriptorJson = $data['face_descriptor']      ?? '';
$face_image     = $data['face_image']           ?? '';
$livenessToken  = $data['liveness_token']       ?? '';

$lv = $_SESSION['liveness'] ?? null;

if (!$lv || $livenessToken === '' || !hash_equals($lv['token'], (string)$livenessToken)) {
  die("Liveness check required. Please capture your face again.");
}

$age = time() - $lv['issued_at'];
if ($age > 300) {
  unset($_SESSION['liveness']);
  die("Liveness check expired. Please capture your face again.");
}
if ($age < 2) {
  die("Submission too fast. Please try again.");
}

$byPid = null;
if (preg_match('/^P([0-9]{1,10})$/', $barcode, $pm)) {
  $byPid = (int)$pm[1];
} elseif (!preg_match('/^[0-9]{1,8}$/', $barcode)) {
  die("Invalid ID.");
}
if (!isset($_SESSION['scan_barcode']) || !hash_equals($_SESSION['scan_barcode'], $barcode)) {
  die("Please fill in your details again.");
}
if (empty($_SESSION['verified_at']) || time() - $_SESSION['verified_at'] > 900) {
  die("Your session expired after 15 minutes. Please fill in your details again.");
}

$descriptor = json_decode($descriptorJson, true);

function isValidFaceDescriptor($descriptor) {
  if (!is_array($descriptor) || count($descriptor) !== 128) return false;
  foreach ($descriptor as $value) {
    if (!is_numeric($value)) return false;
  }
  return true;
}

if (!isValidFaceDescriptor($descriptor)) {
  die("Face not captured properly. Please capture again.");
}

if ($face_image === '') {
  die("Face image missing.");
}
if (!preg_match('#^data:image/jpeg;base64,([A-Za-z0-9+/=]+)$#', $face_image, $m)) {
  die("Invalid face image format.");
}
$raw = base64_decode($m[1], true);
if ($raw === false || strlen($raw) > 2 * 1024 * 1024) {
  die("Face image is invalid or too large (max 2MB).");
}
$info = @getimagesizefromstring($raw);
if (!$info || $info['mime'] !== 'image/jpeg') {
  die("Face image is not a valid JPEG.");
}


$where = $byPid !== null ? "p.id = ?" : "p.id_number = ?";
$check = $conn->prepare("
  SELECT p.id, p.role, fd.descriptor AS face_descriptor, fd.enrolled_role
  FROM people p LEFT JOIN face_data fd ON fd.person_id = p.id
  WHERE $where LIMIT 1
");
if ($byPid !== null) $check->bind_param("i", $byPid);
else                 $check->bind_param("s", $barcode);
$check->execute();
$found = $check->get_result()->fetch_assoc();
$check->close();

if (!$found) {
  die("ID not found.");
}
$personId = (int)$found['id'];
$role = strtolower((string)$found['role']);
$enrolledRole = strtolower((string)($found['enrolled_role'] ?? ''));
$hasFace = $found['face_descriptor'] !== null && $found['face_descriptor'] !== '';
$isAlumniReenroll = false;

if ($hasFace) {
  if ($role === 'alumni') {
    if ($enrolledRole === 'alumni') {
      die("You are already registered as an alumni.");
    }
    $isAlumniReenroll = true;
  } elseif ($role === 'student') {
    die("Your graduation status is not yet updated. Please contact the registrar.");
  } else {
    die("A face is already registered for this ID.");
  }
}


// (No comparison with an uploaded photo any more: the admin no longer imports photos.
//  Liveness above and the duplicate-face check below still protect registration.)

// Compared by person id (not ID number), because a new student has no ID number yet.
$q = $conn->prepare("
  SELECT p.id, fd.descriptor
  FROM face_data fd JOIN people p ON p.id = fd.person_id
  WHERE p.id <> ? AND fd.descriptor IS NOT NULL AND fd.descriptor <> ''
");
$q->bind_param("i", $personId);
$q->execute();
$q->bind_result($otherId, $storedJson);
while ($q->fetch()) {
  $stored = json_decode($storedJson, true);
  if (!is_array($stored) || count($stored) !== 128) continue;

  $sum = 0.0;
  for ($i = 0; $i < 128; $i++) {
    $diff = (float)$descriptor[$i] - (float)$stored[$i];
    $sum += $diff * $diff;
  }
  if (sqrt($sum) < FACE_MATCH_THRESHOLD) {
    $q->close();
    error_log("register: face matches person $otherId (dist " . round(sqrt($sum), 3) . ") while registering person $personId");
    die("This face is already registered under another ID. If this is a mistake, please contact the administrator.");
  }
}
$q->close();

$consentVersion = CONSENT_VERSION;

$conn->begin_transaction();
try {
  $del = $conn->prepare("DELETE FROM face_data WHERE person_id = ?");
  $del->bind_param("i", $personId);
  $del->execute();
  $del->close();

  $ins = $conn->prepare("
    INSERT INTO face_data (person_id, descriptor, image, consent_at, consent_version, enrolled_role)
    VALUES (?, ?, ?, NOW(), ?, ?)
  ");
  $ins->bind_param("issss", $personId, $descriptorJson, $face_image, $consentVersion, $role);
  $ins->execute();
  $ins->close();

  $conn->commit();
  unset($_SESSION['liveness'], $_SESSION['scan_barcode'], $_SESSION['verified_at']);
  echo json_encode([
    'ok'      => true,
    'message' => ($isAlumniReenroll || $role === 'alumni')
      ? "Alumni face registered successfully."
      : "Face registered successfully.",
  ]);
} catch (Throwable $e) {
  $conn->rollback();
  echo json_encode(['ok' => false, 'message' => 'Error: nothing was saved.']);
}
?>