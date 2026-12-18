<?php
// Demo backup: shows the latest email PINs so an admin can read a code aloud
// if an email is slow. Works only when DEMO_SHOW_PINS is true in config.php.
session_start();
include 'db.php';
include_once 'auth.php';

require_auth($conn, ['admin']);
header('Cache-Control: no-store');

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

$rows = [];
if (DEMO_SHOW_PINS) {
  $r = $conn->query("SELECT email, pin_demo, attempts, created_at, expires_at, verified_at,
                            (expires_at > NOW()) AS live
                     FROM email_verifications
                     WHERE created_at >= NOW() - INTERVAL 1 DAY
                     ORDER BY id DESC LIMIT 30");
  while ($r && $row = $r->fetch_assoc()) $rows[] = $row;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta http-equiv="refresh" content="10">
<title>Email Codes (Demo)</title>
<link rel="icon" type="image/png" href="logo.png">
<style>
* { box-sizing: border-box; margin: 0; padding: 0; }
body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif; background: #fafbfd; color: #16233d; padding: 32px; }
.wrap { max-width: 900px; margin: 0 auto; }
h1 { font-size: 22px; font-weight: 600; margin-bottom: 4px; }
p.sub { font-size: 13px; color: #8a9bb5; margin-bottom: 20px; }
.notice { background: #fff4db; border: 1px solid #f6d58a; color: #7a4b05; border-radius: 12px; padding: 14px 16px; font-size: 13px; line-height: 1.6; }
.notice code { background: rgba(0,0,0,0.06); padding: 1px 6px; border-radius: 6px; }
.card { background: #fff; border: 1px solid #dce4ef; border-radius: 14px; padding: 20px; overflow-x: auto; }
table { width: 100%; border-collapse: collapse; }
th { text-align: left; font-size: 11px; color: #96a6c0; text-transform: uppercase; letter-spacing: .06em; padding: 0 12px 10px 0; }
td { padding: 10px 12px 10px 0; border-top: 1px solid #eef2f8; font-size: 13px; color: #3c4a63; }
.pin { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 18px; font-weight: 700; letter-spacing: 3px; color: #1c3a5e; }
.badge { display: inline-block; padding: 2px 10px; border-radius: 20px; font-size: 11px; font-weight: 600; }
.ok { background: #e8f8ef; color: #16a34a; } .live { background: #eef3fa; color: #1c3a5e; } .dead { background: #eef2f8; color: #6b7a94; }
.empty { color: #b7c3d6; text-align: center; padding: 20px; }
a { color: #1c3a5e; font-size: 13px; }
</style>
</head>
<body>
<div class="wrap">
  <h1>Email Codes</h1>
  <p class="sub">Latest registration codes from the past 24 hours. Refreshes every 10 seconds. <a href="admin_dashboard.php">Back to dashboard</a></p>

  <?php if (!DEMO_SHOW_PINS): ?>
    <div class="notice">
      This page is turned off. Codes are stored hashed, so they can't be shown.<br>
      To use it for testing or the demo, set <code>define('DEMO_SHOW_PINS', true);</code> in <code>config.php</code>.
      Codes sent before you turn it on still won't appear. Turn it off again afterwards.
    </div>
  <?php else: ?>
    <div class="card">
      <table>
        <thead><tr><th>Email</th><th>Code</th><th>Status</th><th>Wrong tries</th><th>Sent</th></tr></thead>
        <tbody>
        <?php if (!$rows): ?>
          <tr><td colspan="5" class="empty">No codes sent in the past 24 hours.</td></tr>
        <?php else: foreach ($rows as $r):
          if ($r['verified_at'])   { $cls = 'ok';   $txt = 'Verified'; }
          elseif ((int)$r['live']) { $cls = 'live'; $txt = 'Waiting'; }
          else                     { $cls = 'dead'; $txt = 'Expired'; }
        ?>
          <tr>
            <td><?= h($r['email']) ?></td>
            <td><span class="pin"><?= h($r['pin_demo'] ?? '------') ?></span></td>
            <td><span class="badge <?= $cls ?>"><?= $txt ?></span></td>
            <td><?= (int)$r['attempts'] ?></td>
            <td><?= h(date('M j, g:i:s A', strtotime($r['created_at']))) ?></td>
          </tr>
        <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>
</body>
</html>