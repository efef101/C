<?php
// Shared helpers for saving people and their role row
// (students / alumni -> course_id, faculty / staff -> department_id + position).

if (!defined('PL_ROLE_TABLES')) {
  define('PL_ROLE_TABLES', ['student' => 'students', 'alumni' => 'alumni', 'faculty' => 'faculty', 'staff' => 'staff']);
}

if (!function_exists('pl_row')) {

  // First row of a query as an array (or null)
  function pl_row($conn, $sql, $types = '', ...$args) {
    $s = $conn->prepare($sql);
    if (!$s) throw new RuntimeException('Database: ' . $conn->error);
    if ($types !== '') $s->bind_param($types, ...$args);
    $s->execute();
    $row = $s->get_result()->fetch_assoc();
    $s->close();
    return $row ?: null;
  }

  // First column of the first row (or null)
  function pl_value($conn, $sql, $types = '', ...$args) {
    $row = pl_row($conn, $sql, $types, ...$args);
    return $row ? reset($row) : null;
  }

  // Puts the person in the table for $role and removes them from the other three
  function pl_save_role_row($conn, $pid, $role, $courseId, $deptId, $pos) {
    foreach (PL_ROLE_TABLES as $r => $t) {
      if ($r === $role) continue;
      $d = $conn->prepare("DELETE FROM `$t` WHERE person_id = ?");
      $d->bind_param("i", $pid);
      $d->execute();
      $d->close();
    }
    $t = PL_ROLE_TABLES[$role];
    if ($role === 'student' || $role === 'alumni') {
      $s = $conn->prepare("INSERT INTO `$t` (person_id, course_id) VALUES (?, ?) ON DUPLICATE KEY UPDATE course_id = VALUES(course_id)");
      $s->bind_param("ii", $pid, $courseId);
    } else {
      $s = $conn->prepare("INSERT INTO `$t` (person_id, department_id, position) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE department_id = VALUES(department_id), position = VALUES(position)");
      $s->bind_param("iis", $pid, $deptId, $pos);
    }
    $s->execute();
    $s->close();
  }

  // "Juan Perez Dela Cruz" (middle name skipped when empty)
  function pl_full_name($first, $middle, $last) {
    return implode(' ', array_filter([$first, $middle, $last], fn($x) => trim((string)$x) !== ''));
  }
}