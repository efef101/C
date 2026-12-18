<?php
const SUSPICIOUS_DENIALS    = 3;
const SUSPICIOUS_WINDOW_MIN = 10;
const FLAGGED_ID_COL = 'id_number';

function record_denial($conn, $idNumber, $name, $role, $reason, $personId = null, $visitorId = null) {
  $result = ['suspicious' => false, 'count' => 1];
  try {
    $idNumber = mb_substr((string)$idNumber, 0, 50);
    $name     = mb_substr((string)$name, 0, 100);

    if ($visitorId) {
      $personType = 'visitor';
    } elseif ($personId) {
      $personType = strtolower((string)$role);
    } else {
      $personType = null;
    }

    $staffId = $_SESSION['staff_ids']['personnel'] ?? null;
    $guard   = mb_substr((string)($_SESSION['security_username'] ?? ''), 0, 50);

    $d = $conn->prepare("SELECT id FROM access_logs WHERE id_number = ? AND event = 'DENIED' AND logged_at >= NOW() - INTERVAL 3 SECOND LIMIT 1");
    $d->bind_param('s', $idNumber);
    $d->execute();
    $isDup = $d->get_result()->num_rows > 0;

    $logId = 0;
    if (!$isDup) {
      $ins = $conn->prepare("INSERT INTO access_logs (event, person_type, person_id, visitor_id, id_number, name_snapshot, reason, staff_id, guard_snapshot) VALUES ('DENIED', ?, ?, ?, ?, ?, ?, ?, ?)");
      $ins->bind_param('siisssis', $personType, $personId, $visitorId, $idNumber, $name, $reason, $staffId, $guard);
      $ins->execute();
      $logId = $conn->insert_id;
    }

    $c = $conn->prepare("SELECT COUNT(*) AS c FROM access_logs WHERE id_number = ? AND event = 'DENIED' AND logged_at >= NOW() - INTERVAL " . SUSPICIOUS_WINDOW_MIN . " MINUTE");
    $c->bind_param('s', $idNumber);
    $c->execute();
    $count = (int)$c->get_result()->fetch_assoc()['c'];
    $result['count'] = $count;

    if ($count >= SUSPICIOUS_DENIALS) {
      $result['suspicious'] = true;
      if ($logId) {
        $f = $conn->prepare("UPDATE access_logs SET flagged = 1 WHERE id = ?");
        $f->bind_param('i', $logId);
        $f->execute();
      }
      $col = FLAGGED_ID_COL;
      $e = $conn->prepare("SELECT id FROM flagged_events WHERE $col = ? AND created_at >= NOW() - INTERVAL " . SUSPICIOUS_WINDOW_MIN . " MINUTE LIMIT 1");
      $e->bind_param('s', $idNumber);
      $e->execute();
      $existing = $e->get_result()->fetch_assoc();
      if ($existing) {
        $u = $conn->prepare("UPDATE flagged_events SET denial_count = ? WHERE id = ?");
        $u->bind_param('ii', $count, $existing['id']);
        $u->execute();
      } else {
        $n = $conn->prepare("INSERT INTO flagged_events ($col, name_snapshot, reason, denial_count) VALUES (?, ?, ?, ?)");
        $n->bind_param('sssi', $idNumber, $name, $reason, $count);
        $n->execute();
      }
    }
  } catch (Throwable $ex) {
    error_log('record_denial failed: ' . $ex->getMessage());
  }
  return $result;
}