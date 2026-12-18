<?php
// Gate rules, shared by the gate scanners and the officer page that edits the schedule.
//   * Holidays: nobody can enter (everyone is denied).
//   * Semesters: a STUDENT can enter only on dates inside a semester AND only if EDP marked
//     them enrolled (COR received) in that semester. This check is OFF until the officer turns it on.
//   * Enrollment period (optional, set per semester by the officer):
//       - "Enrollment opens": from this date until the semester starts, ALL students can enter,
//         so they can reach the EDP office to enroll.
//       - "Enrollment closes": after the semester starts, ALL students can still enter until this date,
//         so late enrollees can reach EDP. After it, only enrolled students can enter.
//
// In a scanner, after you know who was scanned (person id and role), add:
//   require_once __DIR__ . '/gate_rules.php';
//   $deny = gate_check($conn, $personId, $role);
//   if ($deny) { /* show a denied screen with $deny['title'] and $deny['message'], and do not log an entry */ }

function gate_today() {
  return (new DateTime('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d');
}

function gate_rules_install($conn) {
  static $done = false;
  if ($done) return;
  $done = true;
  try {
    $conn->query("CREATE TABLE IF NOT EXISTS semesters (
      id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL,
      start_date DATE NOT NULL, end_date DATE NOT NULL,
      enroll_open DATE NULL DEFAULT NULL, enroll_close DATE NULL DEFAULT NULL,
      UNIQUE KEY uq_semesters_name (name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Older installs: add the enrollment period columns
    $c = $conn->query("SHOW COLUMNS FROM semesters LIKE 'enroll_open'");
    if ($c && $c->num_rows === 0) {
      $conn->query("ALTER TABLE semesters ADD COLUMN enroll_open DATE NULL DEFAULT NULL, ADD COLUMN enroll_close DATE NULL DEFAULT NULL");
    }
    $conn->query("CREATE TABLE IF NOT EXISTS holidays (
      hdate DATE NOT NULL PRIMARY KEY, name VARCHAR(150) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $conn->query("CREATE TABLE IF NOT EXISTS semester_enrollments (
      person_id INT NOT NULL, semester_id INT NOT NULL, verified_at DATETIME NOT NULL, verified_by INT NULL,
      PRIMARY KEY (person_id, semester_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $conn->query("CREATE TABLE IF NOT EXISTS gate_settings (
      k VARCHAR(50) NOT NULL PRIMARY KEY, v VARCHAR(255) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // First time only: the AY 2026-2027 schedule (the officer can change all of it)
    if (gate_get($conn, 'seeded', '') === '') {
      $sem = [
        ['First Semester AY 2026-2027',  '2026-08-13', '2026-12-15'],
        ['Second Semester AY 2026-2027', '2027-01-19', '2027-05-24'],
        ['Summer 2027',                  '2027-05-07', '2027-06-11'],
      ];
      $hol = [
        ['2026-08-06','Independence Day'], ['2026-08-11','Ninoy Aquino Day / National Heroes Day'], ['2026-08-21','Cebu Provincial Charter Day'],
        ['2026-09-09','Osmeña Day'], ['2026-11-01',"All Saints' Day"], ['2026-11-02',"All Souls' Day"],
        ['2026-11-10','CTU Founding Anniversary'], ['2026-11-30','Bonifacio Day'],
        ['2026-12-08','Feast of the Immaculate Conception'], ['2026-12-24','Christmas Eve'], ['2026-12-25','Christmas Day'],
        ['2026-12-30','Rizal Day'], ['2026-12-31','Last Day of the Year'], ['2027-01-01',"New Year's Day"],
        ['2027-01-18','Cebu City Charter Rest Day'], ['2027-02-06','Chinese New Year'], ['2027-02-14','Cebu City Charter Day'],
        ['2027-02-25','EDSA People Power'], ['2027-03-25','Maundy Thursday'], ['2027-03-26','Good Friday'],
        ['2027-03-27','Black Saturday'], ['2027-05-01','Labor Day'],
      ];
      $s = $conn->prepare("INSERT IGNORE INTO semesters (name, start_date, end_date) VALUES (?, ?, ?)");
      foreach ($sem as $r) { $s->bind_param('sss', $r[0], $r[1], $r[2]); $s->execute(); }
      $s->close();
      $h = $conn->prepare("INSERT IGNORE INTO holidays (hdate, name) VALUES (?, ?)");
      foreach ($hol as $r) { $h->bind_param('ss', $r[0], $r[1]); $h->execute(); }
      $h->close();
      gate_set($conn, 'enforce_enrollment', '0');   // safe default: turned on by the officer

      // Students EDP already verified count as enrolled in the current semester
      $cur = gate_target_semester($conn);
      $col = $conn->query("SHOW COLUMNS FROM people LIKE 'cor_received_at'");
      if ($cur && $col && $col->num_rows > 0) {
        $sid = (int)$cur['id'];
        $conn->query("INSERT IGNORE INTO semester_enrollments (person_id, semester_id, verified_at)
                      SELECT id, $sid, cor_received_at FROM people WHERE role = 'student' AND cor_received_at IS NOT NULL");
      }
      gate_set($conn, 'seeded', '1');
    }
  } catch (Throwable $e) {
    error_log('gate_rules_install: ' . $e->getMessage());
  }
}

function gate_get($conn, $key, $default = '') {
  $s = $conn->prepare("SELECT v FROM gate_settings WHERE k = ?");
  $s->bind_param('s', $key);
  $s->execute();
  $r = $s->get_result()->fetch_assoc();
  $s->close();
  return $r ? (string)$r['v'] : $default;
}
function gate_set($conn, $key, $value) {
  $s = $conn->prepare("INSERT INTO gate_settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)");
  $s->bind_param('ss', $key, $value);
  $s->execute();
  $s->close();
}
function gate_semesters($conn) {
  $r = $conn->query("SELECT id, name, start_date, end_date, enroll_open, enroll_close FROM semesters ORDER BY start_date, id");
  return $r ? $r->fetch_all(MYSQLI_ASSOC) : [];
}
function gate_holidays($conn) {
  $r = $conn->query("SELECT hdate, name FROM holidays ORDER BY hdate");
  return $r ? $r->fetch_all(MYSQLI_ASSOC) : [];
}

// Where today falls for each semester (summer can overlap the second semester, so there can be several):
//   active = today is between the start and end dates
//   open   = the enrollment period before the semester starts (enroll_open <= today < start)
//   late   = a semester that already started but whose "enrollment closes" date has not passed yet
function gate_windows($sems, $today) {
  $w = ['active' => [], 'open' => [], 'late' => []];
  foreach ($sems as $s) {
    $eo = $s['enroll_open'] ?? null;
    $ec = $s['enroll_close'] ?? null;
    if ($s['start_date'] <= $today && $today <= $s['end_date']) {
      $w['active'][] = $s;
      if (!empty($ec) && $today <= $ec) $w['late'][] = $s;
    } elseif (!empty($eo) && $eo <= $today && $today < $s['start_date']) {
      $w['open'][] = $s;
    }
  }
  return $w;
}

// Semesters whose dates include $today
function gate_active_semesters($sems, $today) {
  return gate_windows($sems, $today)['active'];
}

// The semester EDP is enrolling students into:
// one in its enrollment period, else the current one, else the next one, else the last one
function gate_pick_semester($sems, $today) {
  $w = gate_windows($sems, $today);
  if ($w['open']) { usort($w['open'], fn($a, $b) => strcmp($a['start_date'], $b['start_date'])); return $w['open'][0]; }
  if ($w['active']) { usort($w['active'], fn($a, $b) => strcmp($b['start_date'], $a['start_date'])); return $w['active'][0]; }
  $future = array_values(array_filter($sems, fn($s) => $s['start_date'] > $today));
  if ($future) { usort($future, fn($a, $b) => strcmp($a['start_date'], $b['start_date'])); return $future[0]; }
  if ($sems) { usort($sems, fn($a, $b) => strcmp($b['end_date'], $a['end_date'])); return $sems[0]; }
  return null;
}
function gate_target_semester($conn) {
  return gate_pick_semester(gate_semesters($conn), gate_today());
}
function gate_is_enrolled($conn, $personId, $semesterId) {
  if ((int)$semesterId <= 0) return false;
  $s = $conn->prepare("SELECT 1 FROM semester_enrollments WHERE person_id = ? AND semester_id = ?");
  $s->bind_param('ii', $personId, $semesterId);
  $s->execute();
  $ok = (bool)$s->get_result()->fetch_assoc();
  $s->close();
  return $ok;
}

// The decision itself (no database): returns null to let the person in, or the reason to deny.
// $sems = all semester rows, $enrolledSemIds = semester ids this person was verified in.
function gate_decide($today, $role, $holidayName, $sems, $enrolledSemIds, $enforce) {
  if ($holidayName !== null) {
    return ['code' => 'HOLIDAY', 'title' => 'HOLIDAY', 'message' => 'No entry today: ' . $holidayName . '.'];
  }
  if ($enforce && strtolower((string)$role) === 'student') {
    $w = gate_windows($sems, $today);
    if ($w['open'] || $w['late']) return null;   // enrollment period: every student can reach the EDP office
    if (!$w['active']) {
      return ['code' => 'NO_SEMESTER', 'title' => 'NO CLASSES', 'message' => 'There is no semester right now.'];
    }
    $activeIds = array_map(fn($s) => (int)$s['id'], $w['active']);
    if (!array_intersect($activeIds, array_map('intval', $enrolledSemIds))) {
      return ['code' => 'NOT_ENROLLED', 'title' => 'NOT ENROLLED', 'message' => 'Not enrolled this semester. Go to the EDP office.'];
    }
  }
  return null;
}

// Used by the scanners. If anything fails it lets the person in (and logs the error), so a database problem never locks the gate.
function gate_check($conn, $personId, $role) {
  try {
    gate_rules_install($conn);
    $today = gate_today();
    $h = $conn->prepare("SELECT name FROM holidays WHERE hdate = ?");
    $h->bind_param('s', $today);
    $h->execute();
    $hr = $h->get_result()->fetch_assoc();
    $h->close();

    $sems = []; $enrolled = [];
    $enforce = gate_get($conn, 'enforce_enrollment', '0') === '1';
    if ($hr === null && $enforce && strtolower((string)$role) === 'student') {
      $sems = gate_semesters($conn);
      $e = $conn->prepare("SELECT semester_id FROM semester_enrollments WHERE person_id = ?");
      $e->bind_param('i', $personId);
      $e->execute();
      foreach ($e->get_result()->fetch_all(MYSQLI_ASSOC) as $row) $enrolled[] = (int)$row['semester_id'];
      $e->close();
    }
    return gate_decide($today, $role, $hr ? $hr['name'] : null, $sems, $enrolled, $enforce);
  } catch (Throwable $e) {
    error_log('gate_check: ' . $e->getMessage());
    return null;
  }
}