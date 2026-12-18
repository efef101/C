<?php
// Returns the block record for a person, or null if they are not blocked.
// A database error is NOT hidden, so the gate never lets someone in because the check failed.
function gate_block_info(mysqli $conn, int $personId): ?array {
  $q = $conn->prepare("SELECT reason, blocked_by, blocked_at FROM gate_blocks WHERE person_id = ?");
  $q->bind_param("i", $personId);
  $q->execute();
  $row = $q->get_result()->fetch_assoc();
  $q->close();
  return $row ?: null;
}