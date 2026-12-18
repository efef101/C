<?php
session_start();
include 'db.php';
include_once 'auth.php';

require_auth($conn, ['personnel']);

$loggedName = auth_full_name($conn, 'personnel') ?: ($_SESSION['security_username'] ?? 'Security Personnel');

header("Cache-Control: no-cache, no-store, must-revalidate");

if (empty($_SESSION['csrf'])) {
  $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

$success = '';
$error = '';

$old = ['qr_code' => '', 'name' => '', 'purpose' => '', 'destination' => ''];

function qr_in_use($conn, $qr) {
  $s = $conn->prepare("SELECT status FROM visitors WHERE qr_code = ?");
  $s->bind_param("s", $qr);
  $s->execute();
  $row = $s->get_result()->fetch_assoc();
  $s->close();
  return $row && $row['status'] === 'IN';
}

if ($_SERVER["REQUEST_METHOD"] == "POST") {

  if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
    $error = "Invalid request. Please try again.";
  } else {

    $qr_code     = trim($_POST['qr_code'] ?? '');
    $name        = trim($_POST['name'] ?? '');
    $purpose     = trim($_POST['purpose'] ?? '');
    $destination = trim($_POST['destination'] ?? '');

    $old = ['qr_code' => $qr_code, 'name' => $name, 'purpose' => $purpose, 'destination' => $destination];

    if (!$qr_code || !$name || !$purpose || !$destination) {
      $error = "All fields are required.";

    } elseif (qr_in_use($conn, $qr_code)) {
      $error = "This QR code is still in use. The visitor is inside, so scan it to exit first.";

    } else {

      $visitor_type = 'INDIVIDUAL';
      $group_name   = null;
      $group_size   = 1;

      $conn->begin_transaction();

      try {
        $find = $conn->prepare("SELECT id FROM visitors WHERE qr_code = ?");
        $find->bind_param("s", $qr_code);
        $find->execute();
        $existing = $find->get_result()->fetch_assoc();
        $find->close();

        if ($existing) {
          $visitorId = (int)$existing['id'];
          $stmt = $conn->prepare("UPDATE visitors SET name = ?, purpose = ?, destination = ?, visitor_type = ?, group_name = ?, group_size = ?, expires_at = NULL, used_at = NULL WHERE id = ?");
          $stmt->bind_param("sssssii", $name, $purpose, $destination, $visitor_type, $group_name, $group_size, $visitorId);
          if (!$stmt->execute()) { throw new RuntimeException($stmt->error); }
          $stmt->close();
        } else {
          $stmt = $conn->prepare("INSERT INTO visitors (qr_code, name, purpose, destination, visitor_type, group_name, group_size) VALUES (?, ?, ?, ?, ?, ?, ?)");
          $stmt->bind_param("ssssssi", $qr_code, $name, $purpose, $destination, $visitor_type, $group_name, $group_size);
          if (!$stmt->execute()) { throw new RuntimeException($stmt->error); }
          $visitorId = (int)$stmt->insert_id;
          $stmt->close();
        }

        $conn->commit();

        $success = "Visitor registered successfully.";

        $old = ['qr_code' => '', 'name' => '', 'purpose' => '', 'destination' => ''];

      } catch (Throwable $e) {
        $conn->rollback();
        error_log("Visitor register failed: " . $e->getMessage());
        $error = "Could not register the visitor. Please try again.";
      }
    }
  }
}

$insideRows = [];
$vr = $conn->query("SELECT name, purpose, destination, visitor_type, group_name, group_size, used_at, created_at FROM visitors WHERE status = 'IN' ORDER BY COALESCE(used_at, created_at) DESC");
while ($vr && $row = $vr->fetch_assoc()) {
  $isGroup = ($row['visitor_type'] ?? '') === 'GROUP';
  $insideRows[] = [
    'name'        => ($isGroup && !empty($row['group_name'])) ? $row['group_name'] : $row['name'],
    'purpose'     => $row['purpose'] ?? '',
    'destination' => $row['destination'] ?? '',
    'group'       => $isGroup ? (int)$row['group_size'] : 0,
    'time'        => $row['used_at'] ?: $row['created_at'],
  ];
}

function initials($name) {
  $name = trim($name);
  return $name === '' ? '?' : mb_strtoupper(mb_substr($name, 0, 1));
}
function friendly_time($t) {
  if (!$t) return '—';
  $ts = strtotime($t);
  return date('Y-m-d', $ts) === date('Y-m-d') ? 'Today, ' . date('g:i A', $ts) : date('M j, g:i A', $ts);
}

function icon($name) {
  $paths = [
    'home'    => '<path d="M3 11l9-8 9 8"/><path d="M5 10v10h14V10"/>',
    'scan'    => '<path d="M4 8V5a1 1 0 011-1h3M16 4h3a1 1 0 011 1v3M20 16v3a1 1 0 01-1 1h-3M8 20H5a1 1 0 01-1-1v-3"/><path d="M4 12h16"/>',
    'list'    => '<path d="M8 6h12M8 12h12M8 18h12M4 6h.01M4 12h.01M4 18h.01"/>',
    'mega' => '<path d="M3 11v2a1 1 0 001 1h2l7 4V6L6 10H4a1 1 0 00-1 1z"/><path d="M16 9a4 4 0 010 6M19 7a7 7 0 010 10"/>',
    'visitor' => '<rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="9" cy="11" r="2"/><path d="M6 16c.5-1.5 1.7-2 3-2s2.5.5 3 2M15 10h3M15 13h3"/>',
    'add'     => '<circle cx="9" cy="8" r="4"/><path d="M2 21c0-4 3-6.5 7-6.5M18 14v6M15 17h6"/>',
    'logout'  => '<path d="M9 21H5V3h4"/><path d="M16 17l5-5-5-5M21 12H9"/>',
    'check'   => '<circle cx="12" cy="12" r="9"/><path d="M8 12.5l3 3 5-6"/>',
    'alert'   => '<circle cx="12" cy="12" r="9"/><path d="M12 7v6M12 16.5h.01"/>',
    'qr'      => '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><path d="M14 14h3v3M21 14v.01M14 21h.01M17 21h4v-3"/>',
    'note'    => '<path d="M6 3h9l4 4v14H6z"/><path d="M14 3v5h5M9 13h7M9 17h5"/>',
    'pin'     => '<path d="M12 21s7-6.2 7-11a7 7 0 10-14 0c0 4.8 7 11 7 11z"/><circle cx="12" cy="10" r="2.5"/>',
    'search'  => '<circle cx="11" cy="11" r="6"/><path d="M20 20l-4-4"/>',
    'person'  => '<circle cx="12" cy="8" r="4"/><path d="M4 21v-1a6 6 0 016-6h4a6 6 0 016 6v1"/>',
    'group'   => '<circle cx="9" cy="8" r="3.5"/><path d="M2 20v-1a5 5 0 015-5h4a5 5 0 015 5v1"/><path d="M16 4.6a3.5 3.5 0 010 6.8M18 14.2a5 5 0 014 4.8v1"/>',
  ];
  return '<svg viewBox="0 0 24 24" aria-hidden="true">' . $paths[$name] . '</svg>';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Register Visitor</title>
<link rel="icon" type="image/png" href="logo.png">

<style>
* { box-sizing: border-box; margin: 0; padding: 0; }

:root {
  --ink: #16233d;
  --navy: #1c3a5e;
  --line: #dce4ef;
  --muted: #8a9bb5;
  --gold: #f0b429;
  --gold-soft: #fffdf5;
  --gold-glow: 0 8px 24px rgba(240,180,41,0.25);
}

body {
  font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
  background: #fafbfd;
  min-height: 100vh;
  display: flex;
  color: var(--ink);
}

svg { fill: none; stroke: currentColor; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }

/* SIDEBAR */
.sidebar {
  width: 220px;
  flex-shrink: 0;
  background: linear-gradient(180deg, #1c3a5e, #0f2440);
  border-right: 1px solid #0f2440;
  height: 100vh;
  position: sticky;
  top: 0;
  display: flex;
  flex-direction: column;
  align-items: stretch;
  padding: 24px 18px;
  gap: 12px;
}

.sidebar .logo {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 10px;
  text-align: center;
}

.sidebar .logo-text { display: flex; flex-direction: column; gap: 2px; }
.sidebar .logo-univ { font-size: 12px; font-weight: 700; line-height: 1.3; color: #fff; }
.sidebar .logo-campus { font-size: 11px; font-weight: 500; color: rgba(255,255,255,0.6); }

.sidebar .logo img {
  width: 44px; height: 44px; border-radius: 12px; object-fit: cover;
}

.sidebar-divider { width: 100%; height: 1px; background: rgba(255,255,255,0.12); margin: 4px 0; }

.sidebar .nav-item {
  display: flex; align-items: center; gap: 14px;
  width: 100%;
  color: #fff; text-decoration: none;
  font-size: 14px; font-weight: 500; white-space: nowrap;
  position: relative;
}

.sidebar .nav-icon {
  width: 44px; height: 44px; border-radius: 12px; flex-shrink: 0;
  background: rgba(255,255,255,0.08);
  border: 1px solid rgba(255,255,255,0.12);
  display: flex; align-items: center; justify-content: center;
  transition: background .2s, border-color .2s, transform .2s;
}
.sidebar .nav-icon svg { width: 20px; height: 20px; }

.sidebar .nav-label { color: rgba(255,255,255,0.85); overflow: hidden; text-overflow: ellipsis; }

.sidebar .nav-item:hover .nav-icon {
  background: rgba(240,180,41,0.18);
  border-color: var(--gold);
  transform: translateY(-1px);
}
.sidebar .nav-item.active .nav-icon {
  background: rgba(240,180,41,0.25);
  border-color: var(--gold);
}
.sidebar .nav-item.active .nav-label { color: #fff; font-weight: 600; }
.sidebar .nav-item:focus-visible { outline: 2px solid var(--gold); outline-offset: 2px; border-radius: 12px; }
.sidebar .user-divider { margin-top: auto; }
.sidebar-user { display: flex; align-items: center; gap: 12px; width: 100%; padding: 4px 0; }
.su-avatar { width: 40px; height: 40px; border-radius: 50%; flex-shrink: 0; display: flex; align-items: center; justify-content: center; background: rgba(169,196,232,0.15); border: 1px solid rgba(169,196,232,0.35); color: #a9c4e8; font-size: 15px; font-weight: 700; }
.su-text { display: flex; flex-direction: column; min-width: 0; }
.su-name { font-size: 13px; font-weight: 600; color: #a9c4e8; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.su-label { font-size: 10px; font-style: italic; color: rgba(169,196,232,0.6); margin-top: 1px; }
.sidebar .logout-item { margin-top: 0; }

.main { flex: 1; min-width: 0; padding: 32px; }

.header { display: flex; justify-content: space-between; align-items: center; gap: 16px; flex-wrap: wrap; margin-bottom: 28px; }
.header-left h1 { font-size: 22px; font-weight: 600; }
.header-left p { font-size: 13px; color: var(--muted); margin-top: 4px; }

.btn {
  display: inline-block;
  text-decoration: none;
  border-radius: 12px;
  border: 1px solid var(--line);
  background: #fff;
  color: var(--ink);
  font-family: inherit;
  font-size: 13px; font-weight: 600;
  cursor: pointer;
  transition: transform .15s, background .15s, border-color .15s, box-shadow .15s;
}
.btn { padding: 11px 24px; }

.btn:hover {
  transform: translateY(-2px);
  background: var(--gold-soft);
  border-color: var(--gold);
  box-shadow: var(--gold-glow);
}
.btn:focus-visible { outline: 2px solid var(--gold); outline-offset: 2px; }

.btn-primary { background: var(--navy); border-color: var(--navy); color: #fff; }
.btn-primary:hover { background: var(--ink); border-color: var(--gold); }

.layout {
  display: grid;
  grid-template-columns: minmax(340px, 440px) minmax(0, 1fr);
  gap: 24px;
  align-items: start;
}

.form-card, .section-full {
  background: #fff;
  border-radius: 14px;
  border: 1px solid var(--line);
  box-shadow: 0 1px 3px rgba(22,58,94,0.05);
  padding: 24px;
  transition: border-color .2s, box-shadow .2s;
}
.form-card:hover, .section-full:hover { border-color: var(--gold); box-shadow: var(--gold-glow); }

.card-head { display: flex; align-items: center; gap: 12px; margin-bottom: 22px; }
.card-head .icon {
  width: 40px; height: 40px; flex-shrink: 0;
  border-radius: 12px; border: 2px dashed #c7d7ec; background: #f4f7fb;
  display: flex; align-items: center; justify-content: center; color: var(--navy);
}
.card-head .icon svg { width: 20px; height: 20px; }
.card-head h3 { font-size: 15px; font-weight: 600; }
.card-head p { font-size: 12px; color: var(--muted); margin-top: 2px; }

.form-group { margin-bottom: 18px; }

.form-group label {
  display: block;
  font-size: 11px; font-weight: 600; color: var(--muted);
  text-transform: uppercase; letter-spacing: 0.06em;
  margin-bottom: 6px;
}

.field { position: relative; }
.field > svg {
  position: absolute; left: 13px; top: 50%; transform: translateY(-50%);
  width: 16px; height: 16px; color: #a3b3cc; pointer-events: none;
  transition: color .2s;
}
.field:focus-within > svg { color: #d99a0b; }

.form-group input {
  width: 100%;
  padding: 11px 14px 11px 40px;
  background: #f8fafc;
  border: 1px solid var(--line);
  border-radius: 10px;
  color: var(--ink);
  font-size: 13px;
  font-family: inherit;
  outline: none;
  transition: border-color .2s, background .2s, box-shadow .2s;
}
.form-group input.mono { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; letter-spacing: 0.04em; }
.form-group input::placeholder { color: #a3b3cc; letter-spacing: 0; }
.form-group input:focus {
  border-color: var(--gold);
  background: #fff;
  box-shadow: 0 0 0 3px rgba(240,180,41,0.18);
}

.hint { font-size: 11px; color: var(--muted); margin-top: 6px; }

.chips { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; }
.chip {
  border: 1px solid var(--line); background: #fff; color: #6b7a94;
  border-radius: 20px; padding: 3px 11px;
  font-size: 11px; font-weight: 600; font-family: inherit; cursor: pointer;
  transition: border-color .15s, background .15s, color .15s;
}
.chip:hover, .chip:focus-visible { border-color: var(--gold); background: var(--gold-soft); color: var(--ink); outline: none; }

.form-actions { display: grid; grid-template-columns: 1fr auto; gap: 10px; margin-top: 24px; }
.btn-block { display: inline-flex; align-items: center; justify-content: center; gap: 8px; }
.btn-block svg { width: 16px; height: 16px; }
.btn[disabled] { opacity: .65; cursor: wait; transform: none; box-shadow: none; }

.alert {
  padding: 12px 16px;
  border-radius: 12px;
  font-size: 13px;
  margin: 0 0 20px;
  display: flex; align-items: center; gap: 10px;
  max-height: 100px;
  overflow: hidden;
  transition: opacity .4s ease, transform .4s ease, max-height .4s ease,
              padding .4s ease, margin .4s ease, border-width .4s ease;
}
.alert svg { width: 18px; height: 18px; flex-shrink: 0; }
.alert-success { background: #e8f8ef; border: 1px solid #bdeccf; color: #16a34a; }
.alert-error   { background: #fdeaea; border: 1px solid #f6c6c6; color: #dc2626; }

.alert.hide {
  opacity: 0;
  transform: translateY(-6px);
  max-height: 0;
  padding-top: 0;
  padding-bottom: 0;
  margin-bottom: 0;
  border-width: 0;
}

.panel-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin-bottom: 16px; }
.panel-head h3 { display: flex; align-items: center; gap: 10px; font-size: 15px; font-weight: 600; }
.count-pill { font-size: 11px; font-weight: 700; color: #16a34a; background: #e8f8ef; border-radius: 20px; padding: 2px 10px; }

.search { position: relative; width: 100%; max-width: 240px; }
.search svg { position: absolute; left: 11px; top: 50%; transform: translateY(-50%); width: 15px; height: 15px; color: #a3b3cc; pointer-events: none; }
.search input {
  width: 100%; padding: 8px 12px 8px 33px;
  background: #f8fafc; border: 1px solid var(--line); border-radius: 10px;
  font-size: 13px; font-family: inherit; color: var(--ink); outline: none;
  transition: border-color .2s, background .2s, box-shadow .2s;
}
.search input:focus { border-color: var(--gold); background: #fff; box-shadow: 0 0 0 3px rgba(240,180,41,0.18); }

.table-wrap { overflow: auto; max-height: 520px; }
table { width: 100%; border-collapse: collapse; }
th {
  position: sticky; top: 0; z-index: 1; background: #fff;
  text-align: left; font-size: 11px; color: #96a6c0; text-transform: uppercase; letter-spacing: 0.06em;
  padding: 0 12px 10px 0; white-space: nowrap;
}
td { padding: 11px 12px 11px 0; border-top: 1px solid #eef2f8; font-size: 13px; color: #3c4a63; vertical-align: middle; }
tr:hover td { color: var(--ink); }
td.time { white-space: nowrap; color: var(--muted); font-size: 12px; }

.who { display: flex; align-items: center; gap: 10px; min-width: 0; }
.avatar {
  width: 32px; height: 32px; border-radius: 50%; flex-shrink: 0;
  display: flex; align-items: center; justify-content: center;
  background: #eef3fa; border: 1px solid #c7d7ec; color: var(--navy);
  font-size: 12px; font-weight: 700;
}
.who-name { font-weight: 600; color: var(--ink); }

.badge { display: inline-block; padding: 2px 10px; border-radius: 20px; font-size: 11px; font-weight: 600; margin-left: 6px; }
.badge-security { background: #eef3fa; color: var(--navy); }

.empty-state { text-align: center; padding: 36px 12px; color: #b7c3d6; font-size: 13px; }
.empty-state svg { width: 32px; height: 32px; margin-bottom: 8px; }

@media (max-width: 1100px) {
  .layout { grid-template-columns: 1fr; }
}

@media (max-width: 860px) {
  .sidebar { width: 64px; padding: 24px 10px; }
  .sidebar .nav-label { display: none; }
  .sidebar .logo-text { display: none; }
  .sidebar .logo img { width: 40px; height: 40px; }
  .su-text { display: none; }
  .sidebar-user { justify-content: center; }

  .nav-item::after {
    content: attr(data-tip);
    position: absolute; left: 54px;
    background: var(--ink); color: #fff;
    font-size: 11px; padding: 4px 10px; border-radius: 6px; white-space: nowrap;
    border: 1px solid rgba(255,255,255,0.1);
    opacity: 0; pointer-events: none; transition: opacity .15s; z-index: 100;
  }
  .nav-item:hover::after, .nav-item:focus-visible::after { opacity: 1; }
  .main { padding: 20px; }
}

@media (prefers-reduced-motion: reduce) {
  .btn, .form-card, .section-full, .sidebar .nav-icon, .alert, .chip { transition: none; }
}
</style>

</head>
<body>

<nav class="sidebar" aria-label="Main">
  <div class="logo">
    <img src="lego.png" alt="Lego">
    <div class="logo-text">
      <span class="logo-univ">Cebu Technological University</span>
      <span class="logo-campus">Main Campus</span>
    </div>
  </div>
  <div class="sidebar-divider"></div>
  <a class="nav-item" href="dashboard.php" data-tip="Dashboard" aria-label="Dashboard"><span class="nav-icon"><?= icon('home') ?></span><span class="nav-label">Dashboard</span></a>
  <a class="nav-item" href="security_logs.php" data-tip="AccessLogs" aria-label="Access Logs"><span class="nav-icon"><?= icon('list') ?></span><span class="nav-label">Access Logs</span></a>
  <a class="nav-item active" href="visitor_register.php" data-tip="Register Visitor" aria-label="Register Visitor" aria-current="page"><span class="nav-icon"><?= icon('visitor') ?></span><span class="nav-label">Visitor</span></a>
  <a class="nav-item" href="announcements.php" data-tip="Announcements" aria-label="Announcements"><span class="nav-icon"><?= icon('mega') ?></span><span class="nav-label">Announcements</span></a>
  <div class="sidebar-divider user-divider"></div>
  <div class="sidebar-user" title="<?= htmlspecialchars($loggedName) ?>">
    <span class="su-avatar"><?= htmlspecialchars(strtoupper(substr($loggedName, 0, 1))) ?></span>
    <span class="su-text">
      <span class="su-name"><?= htmlspecialchars($loggedName) ?></span>
      <span class="su-label">Security Personnel</span>
    </span>
  </div>
  <a class="nav-item logout-item" href="security_logout.php" data-tip="Logout" aria-label="Logout"><span class="nav-icon"><?= icon('logout') ?></span><span class="nav-label">Logout</span></a>
</nav>

<main class="main">

  <div class="header">
    <div class="header-left">
      <h1>Register Visitor</h1>
      <p><?= date('l, F j, Y') ?></p>
    </div>
  </div>

  <?php if ($success): ?>
    <div class="alert alert-success" role="status"><?= icon('check') ?> <?= htmlspecialchars($success) ?></div>
  <?php endif; ?>
  <?php if ($error): ?>
    <div class="alert alert-error" role="alert"><?= icon('alert') ?> <?= htmlspecialchars($error) ?></div>
  <?php endif; ?>

  <div class="layout">

    <div class="form-card">
      <div class="card-head">
        <span class="icon"><?= icon('visitor') ?></span>
        <div>
          <h3>Visitor Details</h3>
          <p>Fill in the pass details, then register.</p>
        </div>
      </div>

      <form method="POST" id="visitorForm" autocomplete="off">

        <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">

        <div class="form-group">
          <label for="qr_code">QR Code</label>
          <div class="field">
            <?= icon('qr') ?>
            <input type="text" id="qr_code" name="qr_code" class="mono" placeholder="Type the visitor QR code" value="<?= htmlspecialchars($old['qr_code']) ?>" required autofocus>
          </div>
        </div>

        <div class="form-group">
          <label for="name">Visitor Name</label>
          <div class="field">
            <?= icon('person') ?>
            <input type="text" id="name" name="name" placeholder="Full name" value="<?= htmlspecialchars($old['name']) ?>" required>
          </div>
        </div>

        <div class="form-group">
          <label for="purpose">Purpose</label>
          <div class="field">
            <?= icon('note') ?>
            <input type="text" id="purpose" name="purpose" placeholder="Purpose of visit" value="<?= htmlspecialchars($old['purpose']) ?>" required>
          </div>
          <div class="chips" aria-label="Quick purposes">
            <button type="button" class="chip" data-fill="Inquiry">Inquiry</button>
            <button type="button" class="chip" data-fill="Meeting">Meeting</button>
            <button type="button" class="chip" data-fill="Delivery">Delivery</button>
            <button type="button" class="chip" data-fill="Enrollment">Enrollment</button>
            <button type="button" class="chip" data-fill="Document request">Document request</button>
          </div>
        </div>

        <div class="form-group">
          <label for="destination">Destination</label>
          <div class="field">
            <?= icon('pin') ?>
            <input type="text" id="destination" name="destination" placeholder="Where are they going?" value="<?= htmlspecialchars($old['destination']) ?>" required>
          </div>
        </div>

        <div class="form-actions">
          <button type="submit" class="btn btn-primary btn-block" id="submitBtn"><?= icon('add') ?> <span>Register Visitor</span></button>
          <button type="reset" class="btn" id="clearBtn">Clear</button>
        </div>

      </form>
    </div>

    <div class="section-full">
      <div class="panel-head">
        <h3>Visitors Inside <span class="count-pill" id="countPill"><?= count($insideRows) ?></span></h3>
        <?php if (count($insideRows) > 0): ?>
          <label class="search"><?= icon('search') ?><input type="search" id="visitorSearch" placeholder="Search visitors" aria-label="Search visitors"></label>
        <?php endif; ?>
      </div>

      <?php if (count($insideRows) > 0): ?>
      <div class="table-wrap">
        <table>
          <thead><tr><th>Visitor</th><th>Going to</th><th>Purpose</th><th>Time in</th></tr></thead>
          <tbody id="visitorBody">
            <?php foreach ($insideRows as $item): ?>
              <tr data-text="<?= htmlspecialchars(mb_strtolower($item['name'] . ' ' . $item['destination'] . ' ' . $item['purpose'])) ?>">
                <td>
                  <div class="who">
                    <span class="avatar"><?= htmlspecialchars(initials($item['name'])) ?></span>
                    <span>
                      <span class="who-name"><?= htmlspecialchars($item['name']) ?></span>
                      <?php if ($item['group'] > 0): ?><span class="badge badge-security">Group · <?= $item['group'] ?></span><?php endif; ?>
                    </span>
                  </div>
                </td>
                <td><?= htmlspecialchars($item['destination'] !== '' ? $item['destination'] : '—') ?></td>
                <td><?= htmlspecialchars($item['purpose']) ?></td>
                <td class="time"><?= htmlspecialchars(friendly_time($item['time'])) ?></td>
              </tr>
            <?php endforeach; ?>
            <tr id="noMatch" style="display:none"><td colspan="4" class="empty-state">No matching visitors</td></tr>
          </tbody>
        </table>
      </div>
      <?php else: ?>
        <div class="empty-state"><?= icon('visitor') ?><div>No visitors inside right now</div></div>
      <?php endif; ?>
    </div>

  </div>

</main>

<script>
  document.querySelectorAll('.alert').forEach(function (alertEl) {
    setTimeout(function () {
      alertEl.classList.add('hide');
      setTimeout(function () { alertEl.remove(); }, 400);
    }, 5000);
  });

  var purpose = document.getElementById('purpose');
  document.querySelectorAll('.chip').forEach(function (chip) {
    chip.addEventListener('click', function () {
      purpose.value = chip.dataset.fill;
      purpose.focus();
    });
  });

  var form = document.getElementById('visitorForm');
  var submitBtn = document.getElementById('submitBtn');
  form.addEventListener('submit', function () {
    submitBtn.disabled = true;
    submitBtn.querySelector('span').textContent = 'Registering…';
  });

  document.getElementById('clearBtn').addEventListener('click', function (e) {
    e.preventDefault();
    form.querySelectorAll('input[type=text]').forEach(function (i) { i.value = ''; });
    document.getElementById('qr_code').focus();
  });

  var search = document.getElementById('visitorSearch');
  if (search) {
    var rows = document.querySelectorAll('#visitorBody tr[data-text]');
    var noMatch = document.getElementById('noMatch');
    var pill = document.getElementById('countPill');
    search.addEventListener('input', function () {
      var q = search.value.trim().toLowerCase(), shown = 0;
      rows.forEach(function (tr) {
        var ok = !q || tr.dataset.text.indexOf(q) !== -1;
        tr.style.display = ok ? '' : 'none';
        if (ok) shown++;
      });
      noMatch.style.display = shown === 0 ? '' : 'none';
      pill.textContent = shown;
    });
  }

</script>

</body>
</html>