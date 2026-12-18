<?php
// Backend for register.html (self-registration).
//   GET  ?action=options      departments and courses for the dropdowns
//   POST ?action=send_pin     emails a 6-digit PIN to a @ctu.edu.ph address (old students)
//   POST ?action=verify_pin   checks the PIN
//   POST ?action=save_details saves the person + role row, then allows the face step
// After save_details, register.php (face) uses $_SESSION['scan_barcode'] and ['verified_at'].
//
// New students get NO ID number here. They are saved with id_number = NULL and are
// identified during the face step by a reference "P<person id>". EDP gives the ID number later.
// Old students no longer upload a COR (they bring it to the EDP office).

session_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/people_lib.php';

// Make every database error throw, so nothing fails silently (older PHP does not do this by default)
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function out($code, $arr) {
  http_response_code($code);
  echo json_encode($arr, JSON_UNESCAPED_UNICODE);
  exit;
}

// Any unexpected error (for example a missing database column) comes back as JSON.
// On your own computer (localhost) the real error is shown, to help testing.
set_exception_handler(function ($e) {
  error_log('register_api: ' . $e->getMessage());
  $local = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
  if (!headers_sent()) { http_response_code(500); header('Content-Type: application/json; charset=utf-8'); }
  echo json_encode(['error' => $local ? 'Server error: ' . $e->getMessage() : 'Server error. Please try again later.'], JSON_UNESCAPED_UNICODE);
  exit;
});

$action = $_GET['action'] ?? '';
$ip     = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);

// Light rate limit per browser session (all actions)
$now = time();
$_SESSION['reg_requests'] = array_values(array_filter($_SESSION['reg_requests'] ?? [], fn($t) => $t > $now - 60));
if (count($_SESSION['reg_requests']) >= 40) out(429, ['error' => 'Too many requests. Wait a minute and try again.']);
$_SESSION['reg_requests'][] = $now;


// ---------------------------------------------------------------------
// Dropdown options
// ---------------------------------------------------------------------
if ($action === 'options') {
  $deps = [];
  $r = $conn->query("SELECT id, name, type FROM departments ORDER BY name");
  while ($r && $row = $r->fetch_assoc()) {
    $deps[] = ['id' => (int)$row['id'], 'name' => $row['name'], 'type' => $row['type']];
  }
  $courses = [];
  $r = $conn->query("SELECT id, code, name, department_id FROM courses ORDER BY code");
  while ($r && $row = $r->fetch_assoc()) {
    $courses[] = [
      'id'            => (int)$row['id'],
      'code'          => $row['code'],
      'name'          => $row['name'],
      'department_id' => $row['department_id'] === null ? null : (int)$row['department_id'],
    ];
  }
  out(200, ['departments' => $deps, 'courses' => $courses]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(405, ['error' => 'Method not allowed']);
$data = json_decode(file_get_contents('php://input'), true);
if (!is_array($data)) out(400, ['error' => 'Invalid request.']);

function clean_email($e) {
  return strtolower(trim((string)$e));
}
function valid_school_email($e) {
  $dom = preg_quote(SCHOOL_EMAIL_DOMAIN, '/');
  return strlen($e) <= 100 && preg_match('/^[a-z0-9._%+\-]+@' . $dom . '$/', $e);
}


// ---------------------------------------------------------------------
// Send a PIN to a school email
// ---------------------------------------------------------------------
if ($action === 'send_pin') {
  require_once __DIR__ . '/mailer.php';

  $email = clean_email($data['email'] ?? '');
  $idn   = trim((string)($data['id_number'] ?? ''));

  if (!valid_school_email($email)) {
    out(400, ['error' => 'Use your CTU school email (ending in @' . SCHOOL_EMAIL_DOMAIN . ').']);
  }

  // The email may only belong to this ID number
  $owner = pl_value($conn, "SELECT id_number FROM people WHERE email = ?", "s", $email);
  if ($owner !== null && (string)$owner !== $idn) {
    out(409, ['error' => 'This email is already registered to another ID number.']);
  }

  if (!preg_match('/^[0-9]{1,8}$/', $idn)) {
    out(400, ['error' => 'Enter your ID number first.']);
  }

  // Limits are per person: counted by ID number OR email, whichever is higher.
  // (No limit per network: many students share the school Wi-Fi.)
  $perDay = defined('PIN_MAX_PER_DAY') ? (int)PIN_MAX_PER_DAY : 10;
  $last = pl_value($conn, "SELECT TIMESTAMPDIFF(SECOND, MAX(created_at), NOW()) FROM email_verifications WHERE id_number = ? OR email = ?", "ss", $idn, $email);
  if ($last !== null && (int)$last < 60) out(429, ['error' => 'Please wait a minute before asking for a new code.']);
  $recent = (int)pl_value($conn, "SELECT COUNT(*) FROM email_verifications WHERE (id_number = ? OR email = ?) AND created_at >= NOW() - INTERVAL 15 MINUTE", "ss", $idn, $email);
  if ($recent >= 3) out(429, ['error' => 'You asked for 3 codes in 15 minutes. Wait 15 minutes, then try again.']);
  $today = (int)pl_value($conn, "SELECT COUNT(*) FROM email_verifications WHERE (id_number = ? OR email = ?) AND created_at >= NOW() - INTERVAL 1 DAY", "ss", $idn, $email);
  if ($today >= $perDay) out(429, ['error' => "You reached the limit of $perDay codes in 24 hours. Try again tomorrow or ask the administrator."]);

  $pin  = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
  $hash = password_hash($pin, PASSWORD_DEFAULT);
  $demo = DEMO_SHOW_PINS ? $pin : null;
  $ttl  = (int)PIN_TTL_MIN;

  // Older unused codes for this email stop working
  $x = $conn->prepare("UPDATE email_verifications SET expires_at = NOW() WHERE email = ? AND verified_at IS NULL AND expires_at > NOW()");
  $x->bind_param("s", $email);
  $x->execute();
  $x->close();

  $ins = $conn->prepare("INSERT INTO email_verifications (id_number, email, pin_hash, pin_demo, expires_at, ip_address)
                         VALUES (?, ?, ?, ?, NOW() + INTERVAL $ttl MINUTE, ?)");
  $ins->bind_param("sssss", $idn, $email, $hash, $demo, $ip);
  $ins->execute();
  $rowId = (int)$ins->insert_id;
  $ins->close();

  $err = null;
  if (!cacs_send_pin_email($email, $pin, $err)) {
    error_log('send_pin failed for ' . $email . ': ' . $err);
    if (DEMO_SHOW_PINS) {
      out(200, ['ok' => true, 'message' => 'The email could not be sent right now. Ask the administrator for your code.']);
    }
    $d = $conn->prepare("DELETE FROM email_verifications WHERE id = ?");
    $d->bind_param("i", $rowId);
    $d->execute();
    $d->close();
    $local = in_array($ip, ['127.0.0.1', '::1'], true);
    out(500, ['error' => 'Could not send the email. Please try again in a few minutes.' . ($local ? ' (' . $err . ')' : '')]);
  }

  out(200, ['ok' => true, 'message' => "A 6-digit code was sent to $email. It expires in $ttl minutes. Check your spam folder if you don't see it."]);
}


// ---------------------------------------------------------------------
// Check a PIN
// ---------------------------------------------------------------------
if ($action === 'verify_pin') {
  $email = clean_email($data['email'] ?? '');
  $pin   = trim((string)($data['pin'] ?? ''));
  if (!valid_school_email($email)) out(400, ['error' => 'Enter your school email first.']);
  if (!preg_match('/^[0-9]{6}$/', $pin)) out(400, ['error' => 'Enter the 6-digit code from the email.']);

  $row = pl_row($conn, "SELECT id, pin_hash, attempts, (expires_at > NOW()) AS live
                        FROM email_verifications
                        WHERE email = ? AND verified_at IS NULL
                        ORDER BY id DESC LIMIT 1", "s", $email);

  if (!$row || !(int)$row['live']) out(400, ['error' => 'This code has expired. Ask for a new one.']);
  if ((int)$row['attempts'] >= PIN_MAX_ATTEMPTS) out(429, ['error' => 'Too many wrong codes. Ask for a new one.']);

  $id = (int)$row['id'];
  if (!password_verify($pin, $row['pin_hash'])) {
    $u = $conn->prepare("UPDATE email_verifications SET attempts = attempts + 1 WHERE id = ?");
    $u->bind_param("i", $id);
    $u->execute();
    $u->close();
    $left = PIN_MAX_ATTEMPTS - (int)$row['attempts'] - 1;
    out(401, ['error' => $left > 0 ? "Wrong code. $left " . ($left === 1 ? 'try' : 'tries') . " left." : 'Wrong code. Ask for a new one.']);
  }

  $u = $conn->prepare("UPDATE email_verifications SET verified_at = NOW() WHERE id = ?");
  $u->bind_param("i", $id);
  $u->execute();
  $u->close();

  $_SESSION['verified_email']    = $email;
  $_SESSION['verified_email_at'] = time();
  out(200, ['ok' => true, 'message' => 'Email verified.']);
}


// ---------------------------------------------------------------------
// Save the registration details
// ---------------------------------------------------------------------
if ($action === 'save_details') {
  $role  = strtolower(trim((string)($data['role'] ?? '')));
  $roles = ['student', 'staff', 'alumni', 'faculty'];
  if (!in_array($role, $roles, true)) out(400, ['error' => 'Choose your role.']);

  $isNewStudent = ($role === 'student' && ($data['student_type'] ?? '') !== 'old');
  $isOldStudent = ($role === 'student' && !$isNewStudent);
  $needsEmail   = ($isOldStudent || $role === 'faculty');   // these verify a school email with a PIN
  $hasCourse    = ($role === 'student' || $role === 'alumni');

  $idn  = trim((string)($data['id_number'] ?? ''));
  $fn   = trim((string)($data['first_name'] ?? ''));
  $mn   = trim((string)($data['middle_name'] ?? ''));
  $ln   = trim((string)($data['last_name'] ?? ''));
  $bd   = trim((string)($data['birthdate'] ?? ''));
  $dept = (int)($data['department_id'] ?? 0);
  $crs  = (int)($data['course_id'] ?? 0);
  $pos  = trim((string)($data['position'] ?? ''));
  $idPhoto = (string)($data['id_photo'] ?? '');
  $blood = trim((string)($data['blood_type'] ?? ''));
  $ecName = trim((string)($data['ec_name'] ?? ''));
  $ecRel  = trim((string)($data['ec_relationship'] ?? ''));
  $ecPhone = preg_replace('/[\s\-().]/', '', (string)($data['ec_phone'] ?? ''));
  $ecAddr = trim((string)($data['ec_address'] ?? ''));
  $tin    = preg_replace('/[^0-9]/', '', (string)($data['tin'] ?? ''));
  $gsis   = preg_replace('/[^0-9]/', '', (string)($data['gsis_no'] ?? ''));
  $yearGrad = (int)($data['year_graduated'] ?? 0);

  // ---- Field checks ----
  $namePat = '/^[\p{L}\p{M} .\'\-]{1,100}$/u';
  if ($fn === '' || !preg_match($namePat, $fn)) out(400, ['error' => 'Enter your first name (letters only).']);
  // Middle name is required: people with none type N/A (saved as empty)
  if ($mn === '') out(400, ['error' => 'Enter your middle name, or type N/A if you have none.']);
  $noMiddle = (bool)preg_match('~^(n\s*/\s*a|n\.?\s*a\.?|none)$~i', $mn);
  if (!$noMiddle && !preg_match($namePat, $mn)) out(400, ['error' => 'Middle name can only contain letters (or type N/A).']);
  if ($ln === '' || !preg_match($namePat, $ln)) out(400, ['error' => 'Enter your last name (letters only).']);

  $d = DateTime::createFromFormat('Y-m-d', $bd);
  if (!$d || $d->format('Y-m-d') !== $bd || $bd < '1920-01-01' || $bd > date('Y-m-d')) {
    out(400, ['error' => 'Enter a valid birthdate.']);
  }

  // New students have no ID number yet (EDP gives it later). Everyone else types theirs.
  if (!$isNewStudent && !preg_match('/^[0-9]{1,8}$/', $idn)) {
    out(400, ['error' => 'Enter your ID number (digits only, up to 8).']);
  }

  if (mb_strlen($pos) > 100) out(400, ['error' => 'Position is too long.']);

  // Faculty: academic rank (saved as the position), TIN and GSIS number
  if ($role === 'faculty') {
    $ranks = ['Instructor I', 'Instructor II', 'Instructor III',
              'Assistant Professor I', 'Assistant Professor II', 'Assistant Professor III', 'Assistant Professor IV',
              'Associate Professor I', 'Associate Professor II', 'Associate Professor III', 'Associate Professor IV', 'Associate Professor V',
              'Professor I', 'Professor II', 'Professor III', 'Professor IV', 'Professor V', 'Professor VI',
              'College Professor', 'University Professor', 'Lecturer'];
    if (!in_array($pos, $ranks, true)) out(400, ['error' => 'Choose your academic rank.']);
    if (!preg_match('/^([0-9]{9}|[0-9]{12})$/', $tin)) out(400, ['error' => 'Enter your TIN: 9 digits, or 12 with the branch code (e.g. 123-456-789-000).']);
    if (!preg_match('/^[0-9]{8,15}$/', $gsis)) out(400, ['error' => 'Enter your GSIS number (digits only).']);
  }

  // Alumni: year graduated
  if ($role === 'alumni') {
    $birthYear = (int)substr($bd, 0, 4);
    if ($yearGrad < 1950 || $yearGrad > (int)date('Y') || ($birthYear && $yearGrad < $birthYear + 14)) {
      out(400, ['error' => 'Choose the year you graduated.']);
    }
  }
  $pos = ($pos === '' || $hasCourse) ? null : $pos;
  $mn  = $noMiddle ? null : $mn;

  // Blood type: one of the 8 types, or N/A (saved as empty) if the person does not know
  $bloodTypes = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];
  if ($blood === '') out(400, ['error' => "Choose your blood type, or N/A if you don't know it."]);
  if ($blood === 'N/A') $blood = null;
  elseif (!in_array($blood, $bloodTypes, true)) out(400, ['error' => 'Choose a valid blood type.']);

  // Emergency contact
  $relations = ['Parent', 'Guardian', 'Spouse', 'Sibling', 'Child', 'Relative', 'Other'];
  if ($ecName === '' || !preg_match($namePat, $ecName)) out(400, ['error' => 'Enter the full name of your emergency contact (letters only).']);
  if (!in_array($ecRel, $relations, true)) out(400, ['error' => 'Choose how your emergency contact is related to you.']);
  // Philippine mobile numbers are saved as 09XXXXXXXXX; other numbers as typed (7 to 15 digits)
  if (preg_match('/^(?:\+?63|0)(9[0-9]{9})$/', $ecPhone, $pm)) $ecPhone = '0' . $pm[1];
  elseif (!preg_match('/^\+?[0-9]{7,15}$/', $ecPhone)) out(400, ['error' => "Enter a valid contact number for your emergency contact (e.g. 09171234567)."]);
  if (mb_strlen($ecAddr) > 255) out(400, ['error' => "The emergency contact's address is too long."]);
  $ecAddr = $ecAddr === '' ? null : $ecAddr;

  // ID picture: a JPEG made smaller by the browser (max 600 px). Shown on the gate display.
  if (!preg_match('#^data:image/jpeg;base64,([A-Za-z0-9+/=]+)$#', $idPhoto, $pm2)) {
    out(400, ['error' => 'Please upload your ID picture.']);
  }
  $photoRaw = base64_decode($pm2[1], true);
  if ($photoRaw === false || strlen($photoRaw) < 2000 || strlen($photoRaw) > 600 * 1024) {
    out(400, ['error' => 'The ID picture is empty or too large. Choose another picture.']);
  }
  $photoInfo = @getimagesizefromstring($photoRaw);
  if (!$photoInfo || $photoInfo['mime'] !== 'image/jpeg' || $photoInfo[0] < 100 || $photoInfo[1] < 100
      || $photoInfo[0] > 1200 || $photoInfo[1] > 1200) {
    out(400, ['error' => 'The ID picture could not be read. Choose another picture.']);
  }

  // Department must exist and fit the role: staff -> offices, everyone else -> colleges
  $dRow = pl_row($conn, "SELECT id, name, type FROM departments WHERE id = ?", "i", $dept);
  $needType = ($role === 'staff') ? 'office' : 'college';
  if (!$dRow || $dRow['type'] !== $needType) {
    out(400, ['error' => $role === 'staff' ? 'Choose your office.' : 'Choose your college.']);
  }

  // Course must belong to the chosen department (students and alumni)
  $cRow = null;
  if ($hasCourse) {
    $cRow = pl_row($conn, "SELECT id, code, department_id FROM courses WHERE id = ?", "i", $crs);
    if (!$cRow || (int)$cRow['department_id'] !== $dept) out(400, ['error' => 'Choose your program.']);
  }

  // Old students and faculty must have verified their school email in this session (within 30 minutes)
  $email = null;
  if ($needsEmail) {
    $email = clean_email($data['email'] ?? '');
    if (!valid_school_email($email)
        || ($_SESSION['verified_email'] ?? '') !== $email
        || time() - (int)($_SESSION['verified_email_at'] ?? 0) > 1800) {
      out(403, ['error' => 'Verify your school email with the 6-digit code first.']);
    }
  }

  $canReenroll = false;

  $conn->begin_transaction();
  try {
    $pid = null;

    if ($isNewStudent) {
      // Same browser came back (e.g. pressed "Back to details"): update that record, don't make a new one
      $mine = (int)($_SESSION['reg_new_pid'] ?? 0);
      if ($mine > 0) {
        $r = pl_row($conn, "SELECT p.id, (fd.person_id IS NOT NULL) AS has_face
                            FROM people p LEFT JOIN face_data fd ON fd.person_id = p.id
                            WHERE p.id = ? FOR UPDATE", "i", $mine);
        if ($r && !(int)$r['has_face']) $pid = (int)$r['id'];
      }

      if ($pid === null) {
        // Someone with the same name and birthdate already exists
        $dup = pl_value($conn, "SELECT id FROM people WHERE first_name = ? AND last_name = ? AND birthdate = ? LIMIT 1",
                        "sss", $fn, $ln, $bd);
        if ($dup !== null) {
          $conn->rollback();
          out(409, ['error' => 'A person with the same name and birthdate is already registered. If you already have an ID number, choose "Old student". Otherwise, ask the EDP office.']);
        }

        // No ID number is made here. EDP releases it later.
        $ins = $conn->prepare("INSERT INTO people (id_number, first_name, middle_name, last_name, birthdate, role) VALUES (NULL, ?, ?, ?, ?, 'student')");
        $ins->bind_param("ssss", $fn, $mn, $ln, $bd);
        $ins->execute();
        $pid = (int)$ins->insert_id;
        $ins->close();
      } else {
        $u = $conn->prepare("UPDATE people SET first_name = ?, middle_name = ?, last_name = ?, birthdate = ? WHERE id = ?");
        $u->bind_param("ssssi", $fn, $mn, $ln, $bd, $pid);
        $u->execute();
        $u->close();
      }
      $_SESSION['reg_new_pid'] = $pid;
      $idn = null;

    } else {
      // Typed an ID number: use the existing record if there is one
      $r = pl_row($conn, "SELECT p.id, p.role, p.birthdate, (fd.person_id IS NOT NULL AND fd.descriptor <> '') AS has_face, fd.enrolled_role
                          FROM people p LEFT JOIN face_data fd ON fd.person_id = p.id
                          WHERE p.id_number = ? FOR UPDATE", "s", $idn);

      // Alumni must use the student ID they already have, and the birthdate must match the record
      if ($role === 'alumni') {
        if (!$r || !in_array(strtolower((string)$r['role']), ['student', 'alumni'], true)) {
          $conn->rollback();
          out(404, ['error' => 'This student ID number was not found. Use the ID number you had as a student, or ask the administrator.']);
        }
        if (!empty($r['birthdate']) && $r['birthdate'] !== $bd) {
          $conn->rollback();
          out(403, ['error' => 'The birthdate does not match our records for this ID number.']);
        }
      }

      if ($r && (int)$r['has_face']) {
        // Only exception: someone who registered their face as a student and is now registering as alumni
        $canReenroll = ($role === 'alumni' && strtolower((string)$r['enrolled_role']) !== 'alumni');
        if (!$canReenroll) {
          $conn->rollback();
          out(409, ['error' => 'This ID number is already registered.', 'already' => true]);
        }
      }

      if ($r) {
        $pid = (int)$r['id'];
        if ($needsEmail) {
          $u = $conn->prepare("UPDATE people SET first_name = ?, middle_name = ?, last_name = ?, email = ?, birthdate = ?, role = ? WHERE id = ?");
          $u->bind_param("ssssssi", $fn, $mn, $ln, $email, $bd, $role, $pid);
        } else {
          $u = $conn->prepare("UPDATE people SET first_name = ?, middle_name = ?, last_name = ?, birthdate = ?, role = ? WHERE id = ?");
          $u->bind_param("sssssi", $fn, $mn, $ln, $bd, $role, $pid);
        }
        $u->execute();
        $u->close();
      } else {
        $ins = $conn->prepare("INSERT INTO people (id_number, first_name, middle_name, last_name, email, birthdate, role) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $ins->bind_param("sssssss", $idn, $fn, $mn, $ln, $email, $bd, $role);
        $ins->execute();
        $pid = (int)$ins->insert_id;
        $ins->close();
      }
    }

    pl_save_role_row($conn, $pid, $role,
      $hasCourse ? (int)$cRow['id'] : null,
      $hasCourse ? null : $dept,
      $pos);

    // Faculty: TIN and GSIS number.  Alumni: year graduated.
    if ($role === 'faculty') {
      $fq = $conn->prepare("UPDATE faculty SET tin = ?, gsis_no = ? WHERE person_id = ?");
      $fq->bind_param("ssi", $tin, $gsis, $pid);
      $fq->execute();
      $fq->close();
    } elseif ($role === 'alumni') {
      $aq = $conn->prepare("UPDATE alumni SET year_graduated = ? WHERE person_id = ?");
      $aq->bind_param("ii", $yearGrad, $pid);
      $aq->execute();
      $aq->close();
    }

    // Blood type
    $bq = $conn->prepare("UPDATE people SET blood_type = ? WHERE id = ?");
    $bq->bind_param("si", $blood, $pid);
    $bq->execute();
    $bq->close();

    // Save (or replace) the emergency contact
    $eq = $conn->prepare("REPLACE INTO emergency_contacts (person_id, full_name, relationship, phone, address) VALUES (?, ?, ?, ?, ?)");
    $eq->bind_param("issss", $pid, $ecName, $ecRel, $ecPhone, $ecAddr);
    $eq->execute();
    $eq->close();

    // Save (or replace) the ID picture
    $pq = $conn->prepare("REPLACE INTO id_photos (person_id, image) VALUES (?, ?)");
    $pq->bind_param("is", $pid, $idPhoto);
    $pq->execute();
    $pq->close();

    $conn->commit();
  } catch (mysqli_sql_exception $e) {
    $conn->rollback();
    if ((int)$e->getCode() === 1062) {
      $m = $e->getMessage();
      $what = strpos($m, 'tin') !== false ? 'This TIN' : (strpos($m, 'gsis') !== false ? 'This GSIS number'
            : (strpos($m, 'email') !== false ? 'This email' : 'This ID number'));
      out(409, ['error' => "$what is already used by someone else."]);
    }
    error_log('save_details: ' . $e->getMessage());
    out(500, ['error' => 'Could not save your details. Please try again.']);
  } catch (Throwable $e) {
    $conn->rollback();
    error_log('save_details: ' . $e->getMessage());
    out(500, ['error' => 'Could not save your details. Please try again.']);
  }

  // The face step identifies the person by this reference:
  // the ID number, or "P<person id>" for a new student who has no ID number yet.
  $ref = ($idn !== null && $idn !== '') ? $idn : 'P' . $pid;

  // Allow the face step (register.php) for this person for the next 15 minutes
  session_regenerate_id(true);
  $_SESSION['scan_barcode'] = $ref;
  $_SESSION['verified_at']  = time();
  unset($_SESSION['verified_email'], $_SESSION['verified_email_at']);

  out(200, [
    'ok'           => true,
    'barcode'      => $ref,
    'can_reenroll' => $canReenroll,
    'name'         => pl_full_name($fn, $mn, $ln),
    'role'         => $role,
    'course'       => $cRow ? $cRow['code'] : null,
    'year'         => $role === 'alumni' ? $yearGrad : null,
    'department'   => $dRow['name'],
  ]);
}

out(400, ['error' => 'Unknown action.']);