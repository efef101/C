<?php
// Refuses blocked people at the gate (scanning IN and patrol check). Scanning OUT still works.
// Include it in the scanner page right after require_auth(). It uses that page's out() and faceSrc().
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $gAction = $_POST['action'] ?? 'scan';
  $gCode   = trim($_POST['code'] ?? $_POST['barcode'] ?? '');
  $gIn     = $gAction === 'scan' && strtoupper(trim((string)($_POST['mode'] ?? ''))) === 'IN';

  if ($gCode !== '' && ($gIn || $gAction === 'check')) {
    $gq = $conn->prepare("SELECT p.id, p.id_number, p.first_name, p.last_name, p.role,
                                 ip.image AS id_photo, fd.image AS face_image, gb.reason AS block_reason
                          FROM people p JOIN gate_blocks gb ON gb.person_id = p.id
                          LEFT JOIN id_photos ip ON ip.person_id = p.id
                          LEFT JOIN face_data fd ON fd.person_id = p.id
                          WHERE p.id_number = ?");
    $gq->bind_param("s", $gCode);
    $gq->execute();
    $gp = $gq->get_result()->fetch_assoc();

    if ($gp) {
      header('Content-Type: application/json; charset=utf-8');
      $gName = trim($gp['first_name'] . ' ' . $gp['last_name']);
      $gSusp = false;
      if ($gIn) {
        $GLOBALS['scanDir'] = 'IN';   // so the gate display shows it too
        $gEvent = record_denial($conn, $gCode, $gName, (string)$gp['role'], 'BLOCKED', (int)$gp['id']);
        $gSusp = $gEvent['suspicious'];
      }
      out(['result' => 'DENIED', 'name' => $gName, 'role' => $gp['role'], 'id' => $gp['id_number'],
           'photo' => faceSrc($gp['id_photo'] ?: ($gp['face_image'] ?? '')),
           'message' => 'ACCESS DENIED - Blocked: ' . $gp['block_reason'], 'suspicious' => $gSusp]);
    }
  }
}