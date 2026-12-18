<?php
session_start();
include 'db.php';
include_once 'auth.php';
require_once 'activity_log.php';

require_auth($conn, ['admin', 'officer']);
header('Content-Type: application/json');

$data = json_decode(file_get_contents('php://input'), true);
if (!$data || !hash_equals($_SESSION['import_csrf'] ?? '', (string)($data['csrf'] ?? ''))) {
  http_response_code(403);
  echo json_encode(['error' => 'Invalid request. Reload the page.']);
  exit;
}

$rows = $data['rows'] ?? [];
if (!is_array($rows) || count($rows) > 20) {
  http_response_code(400);
  echo json_encode(['error' => 'Too many photos in one request.']);
  exit;
}

$find = $conn->prepare("SELECT id FROM people WHERE id_number = ? LIMIT 1");
$save = $conn->prepare("
  INSERT INTO reference_faces (person_id, descriptor, image, created_at)
  VALUES (?, ?, ?, NOW())
  ON DUPLICATE KEY UPDATE descriptor = VALUES(descriptor), image = VALUES(image), created_at = NOW()
");

$results = [];
foreach ($rows as $r) {
  $id   = trim((string)($r['id_number'] ?? ''));
  $desc = $r['descriptor'] ?? null;
  $img  = (string)($r['image'] ?? '');
  $res  = ['id_number' => $id, 'status' => 'SKIPPED', 'note' => ''];

  if (!preg_match('/^[0-9]{1,8}$/', $id)) {
    $res['note'] = 'file name is not a valid ID';
    $results[] = $res; continue;
  }

  $ok = is_array($desc) && count($desc) === 128;
  if ($ok) {
    foreach ($desc as $v) {
      if (!is_numeric($v)) { $ok = false; break; }
    }
  }
  if (!$ok) {
    $res['note'] = 'bad face data';
    $results[] = $res; continue;
  }

  if (!preg_match('#^data:image/jpeg;base64,([A-Za-z0-9+/=]+)$#', $img, $m)) {
    $res['note'] = 'bad image format';
    $results[] = $res; continue;
  }
  $raw = base64_decode($m[1], true);
  if ($raw === false || strlen($raw) > 1024 * 1024 || !@getimagesizefromstring($raw)) {
    $res['note'] = 'image invalid or too large';
    $results[] = $res; continue;
  }

  $find->bind_param("s", $id);
  $find->execute();
  $p = $find->get_result()->fetch_assoc();
  if (!$p) {
    $res['note'] = 'ID not in system (import the CSV first)';
    $results[] = $res; continue;
  }

  $pid  = (int)$p['id'];
  $json = json_encode(array_map('floatval', $desc));
  try {
    $save->bind_param("iss", $pid, $json, $img);
    $save->execute();
    $res['status'] = 'SAVED';
  } catch (Throwable $e) {
    error_log("import_photos $id: " . $e->getMessage());
    $res['note'] = 'could not be saved';
  }
  $results[] = $res;
}

$find->close();
$save->close();

try {
  log_activity($conn, 'IMPORT PHOTOS', 'reference_faces', count($results) . ' processed', 'admin');
} catch (Throwable $e) {
  error_log("import photos log error: " . $e->getMessage());
}

echo json_encode(['results' => $results]);