<?php
session_start();
require_once 'db.php';

$username = $_SESSION['officer_username'] ?? $_SESSION['username'] ?? '';
$staffId  = (int)($_SESSION['staff_ids']['officer'] ?? 0) ?: null;

if ($username !== '') {
  try {
    $username = substr((string)$username, 0, 100);
    $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $q = $conn->prepare("INSERT INTO auth_logs (staff_id, username_snapshot, action, status, ip_address) VALUES (?, ?, 'LOGOUT', 'SUCCESS', ?)");
    $q->bind_param("iss", $staffId, $username, $ip);
    $q->execute();
    $q->close();
  } catch (Throwable $e) {
    error_log("officer logout log error: " . $e->getMessage());
  }
}

sess_end($conn, 'officer');

unset($_SESSION['officer_logged_in'], $_SESSION['officer_username'], $_SESSION['staff_ids']['officer']);

if (empty($_SESSION['security_logged_in'])) {
  unset($_SESSION['username']);
}

header("Location: login.php");
exit;