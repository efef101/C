<?php
// Printable ID card (front and back), real size 54 x 85.6 mm (CR80).
//   id_card.php?id=1350061            one card
//   id_card.php?id=1350061,1350062    several cards, one per row
// Opened from the "Print ID" button in the person details popup.
session_start();
require_once __DIR__ . '/db.php';
include_once __DIR__ . '/auth.php';
require_auth($conn, ['admin', 'officer', 'edp']);

// Admins and officers may VIEW the card (the details popup shows it), but only the EDP office can PRINT it.
$canPrint = !empty($_SESSION['edp_username']);   // set when someone signs in through the EDP account

// ---- Card text. Change these here (or define them in config.php). ----
$SCHOOL   = defined('ID_SCHOOL_NAME') ? ID_SCHOOL_NAME : 'CEBU TECHNOLOGICAL UNIVERSITY';
$COUNTRY  = defined('ID_COUNTRY')     ? ID_COUNTRY     : 'Republic of the Philippines';
$CAMPUS   = defined('ID_CAMPUS_LINE') ? ID_CAMPUS_LINE : '<b>Main Campus:</b> M.J. Cuenco Avenue corner R. Palma St., Cebu City';
$VALID_YEARS = defined('ID_VALID_YEARS') ? (int)ID_VALID_YEARS : 4;
$LOGO  = is_file(__DIR__ . '/ctu_logo.png') ? 'ctu_logo.png' : 'logo.png';
$LOGO2 = is_file(__DIR__ . '/id_logo2.png') ? 'id_logo2.png' : null;   // optional second logo

function h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function row1($conn, $sql, $types = '', ...$args) {
  try {
    $s = $conn->prepare($sql);
    if (!$s) return null;
    if ($types !== '') $s->bind_param($types, ...$args);
    $s->execute();
    $r = $s->get_result()->fetch_assoc();
    $s->close();
    return $r ?: null;
  } catch (Throwable $e) { return null; }
}
function imgsrc($v) {
  $v = trim((string)$v);
  if ($v === '') return null;
  return str_starts_with($v, 'data:image') ? $v : 'data:image/jpeg;base64,' . $v;
}

$ids = array_slice(array_values(array_filter(array_map('trim', explode(',', (string)($_GET['id'] ?? ''))),
              fn($x) => preg_match('/^[0-9A-Za-z\-]{1,8}$/', $x))), 0, 50);

$cards = [];
foreach ($ids as $idn) {
  $p = row1($conn, "SELECT * FROM people WHERE id_number = ?", "s", $idn);
  if (!$p) continue;
  $pid = (int)$p['id'];
  $role = strtolower((string)$p['role']);

  $line = ''; $lineLabel = '';
  if ($role === 'student' || $role === 'alumni') {
    $r = row1($conn, "SELECT c.code FROM " . ($role === 'student' ? 'students' : 'alumni') . " t
                      LEFT JOIN courses c ON c.id = t.course_id WHERE t.person_id = ?", "i", $pid);
    $line = $r['code'] ?? ''; $lineLabel = 'COURSE';
  } elseif ($role === 'faculty') {
    $r = row1($conn, "SELECT f.position, d.name AS dept FROM faculty f LEFT JOIN departments d ON d.id = f.department_id WHERE f.person_id = ?", "i", $pid);
    $line = $r['position'] ?? ''; $lineLabel = $r['dept'] ?? 'FACULTY';
  } else {
    $r = row1($conn, "SELECT s.position, d.name AS dept FROM staff s LEFT JOIN departments d ON d.id = s.department_id WHERE s.person_id = ?", "i", $pid);
    $line = ($r['position'] ?? '') !== '' ? $r['position'] : ($r['dept'] ?? '');
    $lineLabel = ($r['position'] ?? '') !== '' ? ($r['dept'] ?? 'STAFF') : 'OFFICE';
  }

  $ph  = row1($conn, "SELECT image FROM id_photos WHERE person_id = ?", "i", $pid);
  $fd  = row1($conn, "SELECT image FROM face_data WHERE person_id = ?", "i", $pid);
  $sig = row1($conn, "SELECT image FROM signatures WHERE person_id = ?", "i", $pid);
  $ec  = row1($conn, "SELECT full_name, phone, address FROM emergency_contacts WHERE person_id = ?", "i", $pid);

  // "ANGELO S. GALING-GALING": first name, middle initial, last name
  $mid = trim((string)($p['middle_name'] ?? ''));
  $name = trim($p['first_name'] . ' ' . ($mid !== '' ? mb_substr($mid, 0, 1) . '. ' : '') . $p['last_name']);

  $bonafide = ['student' => 'a bonafide student', 'alumni' => 'a graduate', 'faculty' => 'a faculty member',
               'staff' => 'an employee'][$role] ?? 'a member';

  $cards[] = [
    'idn' => $p['id_number'], 'name' => mb_strtoupper($name), 'role' => $role,
    'line' => $line, 'lineLabel' => mb_strtoupper($lineLabel),
    'photo' => imgsrc($ph['image'] ?? '') ?: imgsrc($fd['image'] ?? ''),
    'sig' => $sig['image'] ?? null,
    'blood' => ($p['blood_type'] ?? '') !== '' ? $p['blood_type'] : 'N/A',
    'birth' => !empty($p['birthdate']) ? date('m/d/Y', strtotime($p['birthdate'])) : '',
    'ecName' => $ec['full_name'] ?? '', 'ecAddr' => $ec['address'] ?? '', 'ecPhone' => $ec['phone'] ?? '',
    'bonafide' => $bonafide,
  ];
}
$today = date('Y-m-d');
$until = date('Y-m-d', strtotime("+$VALID_YEARS years"));
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Print ID<?= count($cards) === 1 ? ' – ' . h($cards[0]['name']) : 's' ?></title>
<link rel="icon" type="image/png" href="logo.png">
<style>
@page { size: A4 portrait; margin: 12mm; }
* { box-sizing: border-box; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
body { margin: 0; background: #e9edf3; font-family: Arial, Helvetica, sans-serif; color: #111; }

.bar { position: sticky; top: 0; z-index: 5; display: flex; flex-wrap: wrap; gap: 14px; align-items: flex-end;
  padding: 12px 18px; background: #1c3a5e; color: #fff; font-size: 13px; }
.bar label { display: flex; flex-direction: column; gap: 4px; }
.bar input { padding: 7px 8px; border: none; border-radius: 6px; font-size: 14px; }
.bar button { padding: 9px 18px; border: none; border-radius: 8px; font-size: 14px; font-weight: 700; cursor: pointer; }
.bar .print { background: #22c55e; color: #fff; }
.bar .close { background: rgba(255,255,255,.15); color: #fff; }
.bar p { margin: 0; flex-basis: 100%; opacity: .85; font-size: 12px; }
.empty { padding: 60px 20px; text-align: center; font-size: 16px; }

.sheet { padding: 20px; display: flex; flex-direction: column; align-items: center; gap: 10mm; }
.pair { display: flex; gap: 8mm; break-inside: avoid; page-break-inside: avoid; }

/* ===== card: CR80 portrait ===== */
.card { position: relative; width: 54mm; height: 85.6mm; overflow: hidden; border-radius: 3mm; background: #fff;
  outline: 0.2mm dashed #9aa4b2; outline-offset: 1.2mm; /* cut guide */ }

/* front */
.front { background:
    radial-gradient(120% 60% at 100% 0%, rgba(255,255,255,.45), rgba(255,255,255,0) 60%),
    repeating-linear-gradient(135deg, rgba(255,255,255,.07) 0 2mm, rgba(255,255,255,0) 2mm 6mm),
    linear-gradient(160deg, #a8e063 0%, #6cc04a 45%, #3f9b3a 100%); }
.f-head { display: flex; gap: 1.6mm; align-items: center; padding: 3mm 3mm 0; }
.f-logos { display: flex; flex-direction: column; gap: 0.8mm; flex-shrink: 0; }
.f-logos img { width: 8.5mm; height: 8.5mm; object-fit: contain; }
.f-school { line-height: 1.1; }
.f-school .c { font-size: 1.9mm; }
.f-school .n { font-family: Georgia, "Times New Roman", serif; font-weight: 700; font-size: 2.85mm; margin: .4mm 0; }
.f-school .a { font-size: 1.45mm; }
.f-photo { display: block; width: 25mm; height: 25mm; margin: 2.6mm auto 0; object-fit: cover; background: #fff; border: 0.5mm solid #111; }
.f-photo.none { display: flex; align-items: center; justify-content: center; font-size: 2mm; color: #888; }
.f-sig { mix-blend-mode: multiply; display: block; height: 6mm; margin: 0.6mm auto -1.2mm; max-width: 24mm; object-fit: contain; }
.f-sig.none { visibility: hidden; }
.f-name { text-align: center; font-weight: 900; font-size: 3.5mm; letter-spacing: .1mm; line-height: 1.1; padding: 0 2mm; }
.f-name.long { font-size: 2.8mm; }
.f-line { width: 36mm; margin: 1.2mm auto 0; text-align: center; font-size: 2.9mm; padding-bottom: .6mm; border-bottom: 0.35mm solid #111; }
.f-line.long { font-size: 2.2mm; }
.f-label { text-align: center; font-size: 1.7mm; margin-top: .5mm; }
.f-id { display: flex; justify-content: center; align-items: baseline; gap: 1.5mm; margin-top: 1.6mm; font-size: 2mm; }
.f-id b { font-size: 3mm; letter-spacing: .2mm; }
.f-bar { position: absolute; left: 50%; transform: translateX(-50%); bottom: 3.2mm; width: 40mm; height: 11mm; background: #fff; padding: 0.8mm 1.5mm; }
.f-bar svg { width: 100%; height: 100%; display: block; }

/* back */
.back { padding: 2.6mm; font-size: 2mm; line-height: 1.25; background: #fbfbf8; }
.b-box { border: 0.3mm solid #111; }
.b-row { display: flex; border-bottom: 0.3mm solid #111; }
.b-row > div { flex: 1; text-align: center; padding: .6mm .5mm; }
.b-row > div + div { border-left: 0.3mm solid #111; }
.b-row small { display: block; font-weight: 700; font-size: 1.8mm; }
.b-row span { font-size: 2.3mm; }
.b-ec { padding: .8mm 1.2mm; }
.b-ec small { display: block; font-size: 1.6mm; }
.b-ec b { display: block; font-size: 2.15mm; text-transform: uppercase; margin-top: .3mm; overflow-wrap: anywhere; }
.b-ec .ph { margin-top: .8mm; }
.b-dates { margin: 1.6mm 0 0 2mm; font-size: 2.4mm; }
.b-dates div { display: flex; align-items: baseline; gap: 1mm; margin-bottom: .5mm; }
.b-dates u { text-decoration: none; border-bottom: 0.25mm solid #111; padding: 0 1mm; min-width: 17mm; display: inline-block; }
.b-note { text-align: center; font-weight: 700; font-size: 1.9mm; margin: .6mm 0 .8mm; }
.b-rules { margin: 0; padding-left: 2.6mm; font-size: 1.62mm; line-height: 1.3; }
.b-dir { position: absolute; left: 4mm; right: 4mm; bottom: 3mm; text-align: center; }
.b-dir .ln { height: 6mm; border-bottom: 0.3mm solid #111; }
.b-dir div:last-child { font-size: 2.1mm; margin-top: .4mm; }

@media print {
  body { background: #fff; }
  .bar { display: none; }
  .sheet { padding: 0; gap: 8mm; }
}
.noprint-msg { display: none; }
</style>
<?php if (!$canPrint): ?>
<style>
/* Not the EDP account: the card is hidden when printing (Ctrl+P included) */
@media print { .sheet, .empty { display: none !important; } .noprint-msg { display: block; padding: 30mm 10mm; text-align: center; font-size: 14pt; } }
</style>
<?php endif; ?>
</head>
<body>

<div class="bar">
  <label>Date issued <input type="date" id="dIssued" value="<?= h($today) ?>"></label>
  <label>Valid until <input type="date" id="dUntil" value="<?= h($until) ?>"></label>
  <?php if ($canPrint): ?><button type="button" class="print" onclick="window.print()">Print</button><?php endif; ?>
  <button type="button" class="close" onclick="window.close()">Close</button>
  <?php if ($canPrint): ?>
  <p>Print at 100% scale ("Actual size"), not "Fit to page", so the card comes out at real ID size. Cut along the dashed lines.</p>
  <?php else: ?>
  <p>View only. Only the EDP office can print IDs.</p>
  <?php endif; ?>
</div>
<div class="noprint-msg">Only the EDP office can print IDs.</div>

<?php if (!$cards): ?>
  <div class="empty">No person found for this ID number.</div>
<?php else: ?>
<div class="sheet">
<?php foreach ($cards as $c): ?>
  <div class="pair">
    <!-- FRONT -->
    <div class="card front">
      <div class="f-head">
        <div class="f-logos">
          <img src="<?= h($LOGO) ?>" alt="">
          <?php if ($LOGO2): ?><img src="<?= h($LOGO2) ?>" alt=""><?php endif; ?>
        </div>
        <div class="f-school">
          <div class="c"><?= h($COUNTRY) ?></div>
          <div class="n"><?= h($SCHOOL) ?></div>
          <div class="a"><?= $CAMPUS /* trusted text from this file / config.php */ ?></div>
        </div>
      </div>
      <?php if ($c['photo']): ?>
        <img class="f-photo" src="<?= h($c['photo']) ?>" alt="">
      <?php else: ?>
        <div class="f-photo none">No picture</div>
      <?php endif; ?>
      <img class="f-sig<?= $c['sig'] ? '' : ' none' ?>" src="<?= h($c['sig'] ?: 'data:,') ?>" alt="">
      <div class="f-name<?= mb_strlen($c['name']) > 22 ? ' long' : '' ?>"><?= h($c['name']) ?></div>
      <div class="f-line<?= mb_strlen($c['line']) > 18 ? ' long' : '' ?>"><?= h($c['line'] !== '' ? $c['line'] : ' ') ?></div>
      <div class="f-label"><?= h($c['lineLabel']) ?></div>
      <div class="f-id">ID NO.: <b><?= h($c['idn']) ?></b></div>
      <div class="f-bar"><svg class="bc" data-code="<?= h($c['idn']) ?>"></svg></div>
    </div>

    <!-- BACK -->
    <div class="card back">
      <div class="b-box">
        <div class="b-row">
          <div><small>BLOOD TYPE</small><span><?= h($c['blood']) ?></span></div>
          <div><small>BIRTHDATE</small><span><?= h($c['birth']) ?></span></div>
        </div>
        <div class="b-ec">
          <small>In Case of Emergency, Please Notify:</small>
          <b><?= h($c['ecName']) ?></b>
          <b><?= h($c['ecAddr']) ?></b>
          <b class="ph"><?= h($c['ecPhone']) ?></b>
        </div>
      </div>
      <div class="b-dates">
        <div>Date Issued: <u class="issued"></u></div>
        <div>VALID UNTIL: <u class="until"></u></div>
      </div>
      <div class="b-note">UNLESS EARLIER REVOKED OR SURRENDERED</div>
      <ul class="b-rules">
        <li>The person whose picture and signature appear hereon is <?= h($c['bonafide']) ?> of <?= h(ucwords(strtolower($SCHOOL))) ?>.</li>
        <li>This card is non-transferable property of CTU and must be surrendered upon graduation or transfer.</li>
        <li>Card must be presented upon entry and must be worn when inside the university premises.</li>
        <li>Tampering invalidates this card and is subject to disciplinary action.</li>
        <li>In case of loss, please report to the SAO office.</li>
      </ul>
      <div class="b-dir">
        <div class="ln"></div>
        <div>CAMPUS DIRECTOR</div>
      </div>
    </div>
  </div>
<?php endforeach; ?>
</div>
<?php endif; ?>

<script>
// ===== CODE128 barcode (same format as the Users page), drawn here so it also works offline =====
// Bar/space widths for code values 0-106 (106 = stop, which has 7 parts).
const C128 = ("212222 222122 222221 121223 121322 131222 122213 122312 132212 221213 221312 231212 112232 122132 122231 " +
  "113222 123122 123221 223211 221132 221231 213212 223112 312131 311222 321122 321221 312212 322112 322211 212123 " +
  "212321 232121 111323 131123 131321 112313 132113 132311 211313 231113 231311 112133 112331 132131 113123 113321 " +
  "133121 313121 211331 231131 213113 213311 213131 311123 311321 331121 312113 312311 332111 314111 221411 431111 " +
  "111224 111422 121124 121421 141122 141221 112214 112412 122114 122411 142112 142211 241211 221114 413111 241112 " +
  "134111 111242 121142 121241 114212 124112 124211 411212 421112 421211 212141 214121 412121 111143 111341 131141 " +
  "114113 114311 411113 411311 113141 114131 311141 411131 211412 211214 211232 2331112").split(" ");
function code128svg(svg, text) {
  let codes;
  if (/^[0-9]+$/.test(text) && text.length % 2 === 0) {          // Code C: two digits per symbol (shorter barcode)
    codes = [105];
    for (let i = 0; i < text.length; i += 2) codes.push(Number(text.substr(i, 2)));
  } else {                                                       // Code B: letters and digits
    codes = [104];
    for (const ch of text) {
      const c = ch.charCodeAt(0) - 32;
      if (c < 0 || c > 94) throw new Error("Unsupported character in barcode: " + ch);
      codes.push(c);
    }
  }
  let sum = codes[0];
  for (let i = 1; i < codes.length; i++) sum += codes[i] * i;
  codes.push(sum % 103, 106);

  const quiet = 10, ns = "http://www.w3.org/2000/svg";
  let x = quiet, rects = "";
  codes.forEach(c => {
    const w = C128[c];
    for (let i = 0; i < w.length; i++) {
      const n = Number(w[i]);
      if (i % 2 === 0) rects += '<rect x="' + x + '" y="0" width="' + n + '" height="60"/>';
      x += n;
    }
  });
  svg.setAttribute("viewBox", "0 0 " + (x + quiet) + " 60");
  svg.setAttribute("preserveAspectRatio", "none");
  svg.setAttribute("shape-rendering", "crispEdges");
  svg.innerHTML = '<rect width="100%" height="100%" fill="#fff"/><g fill="#000">' + rects + '</g>';
}
document.querySelectorAll("svg.bc").forEach(svg => {
  try { code128svg(svg, svg.dataset.code); } catch (e) { console.error(e); }
});

// ===== Signature: remove the white background so only the ink is printed =====
function clearSignatureBg(img) {
  if (img.classList.contains('none') || !img.naturalWidth || img.dataset.clean) return;
  img.dataset.clean = '1';
  const c = document.createElement('canvas');
  c.width = img.naturalWidth; c.height = img.naturalHeight;
  const x = c.getContext('2d');
  x.drawImage(img, 0, 0);
  let d;
  try { d = x.getImageData(0, 0, c.width, c.height); } catch (e) { return; }
  const p = d.data;
  for (let i = 0; i < p.length; i += 4) {
    const a = p[i + 3] / 255;
    if (a === 0) continue;
    const al = (255 - Math.min(p[i], p[i + 1], p[i + 2])) / 255;   // how much ink this pixel holds
    if (al < 0.12) { p[i + 3] = 0; continue; }   // white and near-white (also JPEG noise)
    for (let k = 0; k < 3; k++) p[i + k] = Math.max(0, Math.min(255, Math.round((p[i + k] - 255 * (1 - al)) / al)));
    p[i + 3] = Math.round(al * a * 255);
  }
  x.putImageData(d, 0, 0);
  img.src = c.toDataURL('image/png');
}
document.querySelectorAll('img.f-sig').forEach(img => {
  if (img.complete) clearSignatureBg(img);
  else img.addEventListener('load', () => clearSignatureBg(img), { once: true });
});
window.addEventListener('load', () => document.querySelectorAll('img.f-sig').forEach(clearSignatureBg));

function fmt(v) {
  if (!v) return '';
  const [y, m, d] = v.split('-');
  return m + '/' + d + '/' + y;
}
function updateDates() {
  const i = fmt(document.getElementById('dIssued').value), u = fmt(document.getElementById('dUntil').value);
  document.querySelectorAll('.issued').forEach(e => e.textContent = i);
  document.querySelectorAll('.until').forEach(e => e.textContent = u);
}
document.getElementById('dIssued').addEventListener('change', updateDates);
document.getElementById('dUntil').addEventListener('change', updateDates);
updateDates();
</script>
</body>
</html>