<?php
// Printable ID card. ONLY the EDP account can open this page.
// Opened from the "Print ID" button in edp.php.

require_once __DIR__ . '/auth.php';     // starts the session and loads db.php
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
header('Cache-Control: no-store');
require_auth($conn, ['edp']);           // anyone who is not signed in as EDP is stopped here

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function one($conn, $sql, $types = '', ...$p) {
  $st = $conn->prepare($sql);
  if ($types !== '') $st->bind_param($types, ...$p);
  $st->execute();
  $r = $st->get_result();
  $row = $r ? $r->fetch_assoc() : null;
  $st->close();
  return $row;
}

$pid = (int)($_GET['pid'] ?? 0);
$p = one($conn, "SELECT p.id, p.id_number, p.first_name, p.middle_name, p.last_name, p.role, p.blood_type,
                        c.code AS course_code, c.name AS course_name,
                        COALESCE(d.name, cd.name) AS college, COALESCE(fa.position, sf.position) AS position
                 FROM people p
                 LEFT JOIN students st ON st.person_id = p.id
                 LEFT JOIN alumni   al ON al.person_id = p.id
                 LEFT JOIN faculty  fa ON fa.person_id = p.id
                 LEFT JOIN staff    sf ON sf.person_id = p.id
                 LEFT JOIN courses  c  ON c.id = COALESCE(st.course_id, al.course_id)
                 LEFT JOIN departments d  ON d.id = COALESCE(fa.department_id, sf.department_id)
                 LEFT JOIN departments cd ON cd.id = c.department_id
                 WHERE p.id = ?", 'i', $pid);

if (!$p) { http_response_code(404); exit('Person not found.'); }
if ($p['id_number'] === null || $p['id_number'] === '') { http_response_code(400); exit('Give this person an ID number first.'); }

$photo = one($conn, "SELECT image FROM id_photos WHERE person_id = ?", 'i', $pid);
$ec    = one($conn, "SELECT full_name, relationship, phone, address FROM emergency_contacts WHERE person_id = ?", 'i', $pid);

// The signature: take whichever column of the signatures row holds the picture
$sig = '';
$sg = one($conn, "SELECT * FROM signatures WHERE person_id = ?", 'i', $pid);
if ($sg) {
  foreach ($sg as $v) {
    $v = (string)$v;
    if (strncmp($v, 'data:image/', 11) === 0) { $sig = $v; break; }
  }
}
if ($sig === '') { http_response_code(400); exit('This person has not added a signature yet. They sign in My Logs first.'); }

audit_log($conn, 'ID PRINTED ' . $p['id_number']);

$name  = trim(implode(' ', array_filter([$p['first_name'], $p['middle_name'] ?? '', $p['last_name']], fn($x) => trim((string)$x) !== '')));
$unit  = in_array($p['role'], ['student', 'alumni'], true)
         ? trim(($p['course_code'] ?? '') . ($p['course_name'] ? ' – ' . $p['course_name'] : ''))
         : (string)($p['position'] ?? '');
$roleLabel = ['student' => 'Student', 'faculty' => 'Faculty', 'staff' => 'Staff', 'alumni' => 'Alumni'][$p['role']] ?? ucfirst((string)$p['role']);
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Print ID - <?= h($p['id_number']) ?></title>
<style>
* { box-sizing: border-box; }
body { margin: 0; padding: 20px; background: #eef2f8; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; color: #16233d; }
.bar { max-width: 360px; margin: 0 auto 16px; display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
.bar button { padding: 10px 18px; border: 0; border-radius: 10px; background: #1c3a5e; color: #fff; font: 600 14px inherit; font-family: inherit; cursor: pointer; }
.bar span { font-size: 12px; color: #566580; }
.card { width: 85.6mm; height: 54mm; margin: 0 auto 16px; background: #fff; border: 1px solid #c7d7ec; border-radius: 3mm; overflow: hidden; position: relative; }
.head { display: flex; align-items: center; gap: 2mm; padding: 2mm 3mm; background: #1c3a5e; color: #fff; }
.head img { width: 8mm; height: 8mm; border-radius: 50%; object-fit: cover; }
.head b { display: block; font-size: 8pt; line-height: 1.15; }
.head small { font-size: 6pt; opacity: .75; }
.body { display: flex; gap: 3mm; padding: 3mm; }
.pic { width: 24mm; height: 28mm; object-fit: cover; border: .3mm solid #c7d7ec; border-radius: 1mm; flex-shrink: 0; }
.info { min-width: 0; flex: 1; }
.nm { font-size: 10pt; font-weight: 700; line-height: 1.15; overflow-wrap: anywhere; }
.rl { margin-top: 1mm; font-size: 7pt; font-weight: 700; color: #1c3a5e; text-transform: uppercase; letter-spacing: .05em; }
.un { margin-top: 1mm; font-size: 7pt; color: #3c4a63; line-height: 1.25; }
.idn { margin-top: 1.5mm; font-size: 12pt; font-weight: 800; letter-spacing: .04em; }
.sigbox { position: absolute; right: 3mm; bottom: 2mm; width: 34mm; text-align: center; }
.sigbox img { display: block; width: 100%; height: 9mm; object-fit: contain; }
.sigbox div { border-top: .3mm solid #16233d; font-size: 5.5pt; padding-top: .5mm; }
.back { padding: 4mm; font-size: 7pt; line-height: 1.5; }
.back h4 { margin: 0 0 1mm; font-size: 6.5pt; text-transform: uppercase; letter-spacing: .06em; color: #566580; }
.back p { margin: 0 0 3mm; }
.back .big { font-size: 11pt; font-weight: 800; }
@page { size: 85.6mm 54mm; margin: 0; }
@media print {
  body { margin: 0; padding: 0; background: #fff; }
  .bar { display: none; }
  .card { margin: 0; border: 0; border-radius: 0; break-after: page; page-break-after: always; }
  .card:last-of-type { break-after: auto; page-break-after: auto; }
  * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
}
</style>
</head>
<body>
<div class="bar">
  <button type="button" onclick="window.print()">Print</button>
  <span>Only the EDP office can print IDs. Prints the front and the back.</span>
</div>

<div class="card">
  <div class="head"><img src="lego.png" alt=""><div><b>Cebu Technological University</b><small>Main Campus</small></div></div>
  <div class="body">
    <?php if ($photo && $photo['image']): ?><img class="pic" src="<?= h($photo['image']) ?>" alt=""><?php else: ?><div class="pic"></div><?php endif; ?>
    <div class="info">
      <div class="nm"><?= h($name) ?></div>
      <div class="rl"><?= h($roleLabel) ?></div>
      <?php if ($unit !== ''): ?><div class="un"><?= h($unit) ?></div><?php endif; ?>
      <?php if (!empty($p['college'])): ?><div class="un"><?= h($p['college']) ?></div><?php endif; ?>
      <div class="idn"><?= h($p['id_number']) ?></div>
    </div>
  </div>
  <div class="sigbox"><img id="sig" src="<?= h($sig) ?>" alt="Signature"><div>Signature</div></div>
</div>

<div class="card">
  <div class="back">
    <h4>Blood type</h4>
    <p class="big"><?= h($p['blood_type'] ?: 'N/A') ?></p>
    <h4>In case of emergency</h4>
    <?php if ($ec): ?>
      <p><b><?= h($ec['full_name']) ?></b> (<?= h($ec['relationship']) ?>)<br><?= h($ec['phone']) ?><?php if (!empty($ec['address'])): ?><br><?= h($ec['address']) ?><?php endif; ?></p>
    <?php else: ?><p>-</p><?php endif; ?>
  </div>
</div>

<script>
// Remove the white background of the signature so only the ink is printed
(function () {
  var img = document.getElementById('sig');
  function clean() {
    var c = document.createElement('canvas');
    c.width = img.naturalWidth; c.height = img.naturalHeight;
    if (!c.width || !c.height) return;
    var x = c.getContext('2d');
    x.drawImage(img, 0, 0);
    var d = x.getImageData(0, 0, c.width, c.height), p = d.data;
    for (var i = 0; i < p.length; i += 4) {
      var a = p[i + 3] / 255;
      if (a === 0) continue;
      var m = Math.min(p[i], p[i + 1], p[i + 2]);
      var al = (255 - m) / 255;              // how much ink this pixel holds
      if (al < 0.06) { p[i + 3] = 0; continue; }
      for (var k = 0; k < 3; k++) p[i + k] = Math.max(0, Math.min(255, Math.round((p[i + k] - 255 * (1 - al)) / al)));
      p[i + 3] = Math.round(al * a * 255);
    }
    x.putImageData(d, 0, 0);
    img.src = c.toDataURL('image/png');
  }
  if (img.complete) clean(); else img.addEventListener('load', clean, { once: true });
})();
</script>
</body>
</html>