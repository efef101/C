<?php
ini_set('display_errors', 1);
error_reporting(E_ALL);
mysqli_report(MYSQLI_REPORT_OFF);
include 'db.php';


$mode     = 'create';             
$username = 'admin2';             
$password = 'Mycacs2026@';   
$first    = 'Admin';              
$last     = 'Account';             

$hash = password_hash($password, PASSWORD_DEFAULT);

if ($mode === 'reset') {
  $stmt = $conn->prepare("UPDATE security SET password_hash = ?, must_change_password = 0 WHERE username = ?");
  $stmt->bind_param("ss", $hash, $username);
  $stmt->execute();
  echo $stmt->affected_rows > 0
    ? "Password reset for $username."
    : "No change. Check that the username exists. " . $conn->error;
} else {
  $stmt = $conn->prepare("INSERT INTO security
    (username, password_hash, first_name, last_name, role, status, must_change_password, gate)
    VALUES (?, ?, ?, ?, 'admin', 'ACTIVE', 0, 'NONE')");
  $stmt->bind_param("ssss", $username, $hash, $first, $last);
  echo $stmt->execute() ? "Admin $username created." : "Error: " . $stmt->error;
}

echo "<br><b>Delete this file now.</b>";