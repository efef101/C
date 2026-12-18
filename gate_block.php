<?php
// Block or unblock a person at the gate. EDP only.
//   POST pid, do=block|unblock, reason, csrf
session_start();
require_once __DIR__ . '/db.php';
include_once __DIR__ . '/auth.php';
require_auth($conn, ['edp']);

header('Content-Type: application/json; charset=utf-8');

function out($code, $arr) { http_response_code($code); echo json_encode($arr); exit; }

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(405, ['error' => 'Use POST.']);
csrf_check();

$pid    = (int)($_POST['pid'] ?? 0);
$do     = $_POST['do'] ?? '';
$reason = mb_substr(trim((string)($_POST['reason'] ?? '')), 0, 255);

$q = $conn->prepare("SELECT id FROM people WHERE id = ?");
$q->bind_param("i", $pid);
$q->execute();
if (!$q->get_result()->fetch_assoc()) out(404, ['error' => 'Person not found.']);

if ($do === 'block') {
  if ($reason === '') out(400, ['error' => 'Enter a reason for blocking.']);
  $by = mb_substr((string)($_SESSION['edp_username'] ?? 'edp'), 0, 100);
  $s = $conn->prepare("INSERT INTO gate_blocks (person_id, reason, blocked_by) VALUES (?, ?, ?)
                       ON DUPLICATE KEY UPDATE reason = VALUES(reason), blocked_by = VALUES(blocked_by), blocked_at = NOW()");
  $s->bind_param("iss", $pid, $reason, $by);
  $s->execute();
  audit_log($conn, "GATE_BLOCK person $pid");
} elseif ($do === 'unblock') {
  $s = $conn->prepare("DELETE FROM gate_blocks WHERE person_id = ?");
  $s->bind_param("i", $pid);
  $s->execute();
  audit_log($conn, "GATE_UNBLOCK person $pid");
} else {
  out(400, ['error' => 'Unknown action.']);
}
out(200, ['ok' => true]);