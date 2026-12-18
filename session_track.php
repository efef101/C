<?php


if (!function_exists('sess_roles')) {

  function sess_roles() {
    return [
      'admin'    => ['admin_logged_in',    'admin_username',    'admin'],
      'officer'  => ['officer_logged_in',  'officer_username',  'officer'],
      'security' => ['security_logged_in', 'security_username', 'personnel'],
    ];
  }

  function sess_key($role) { return session_id() . '|' . $role; }

  function sess_start($conn, $role, $username) {
    $roles = sess_roles();
    if (!isset($roles[$role]) || session_status() !== PHP_SESSION_ACTIVE) return;
    try {
      $key     = sess_key($role);
      $dbRole  = $roles[$role][2];
      $staffId = (int)($_SESSION['staff_ids'][$dbRole] ?? 0) ?: null;
      $ip      = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
      $un      = substr((string)$username, 0, 100);

      $d = $conn->prepare("DELETE FROM security_sessions WHERE session_id = ?");
      $d->bind_param('s', $key);
      $d->execute();
      $d->close();

      $i = $conn->prepare("INSERT INTO security_sessions (session_id, staff_id, username_snapshot, role, ip_address, login_time, last_activity, status) VALUES (?, ?, ?, ?, ?, NOW(), NOW(), 'active')");
      $i->bind_param('sisss', $key, $staffId, $un, $dbRole, $ip);
      $i->execute();
      $i->close();
      $_SESSION['sess_touch'][$role] = time();
    } catch (Throwable $e) {
      error_log('sess_start: ' . $e->getMessage());   
    }
  }

  function sess_end($conn, $role, $status = 'logged_out') {
    if (session_status() !== PHP_SESSION_ACTIVE) return;
    try {
      $key = sess_key($role);
      $u = $conn->prepare("UPDATE security_sessions SET status = ?, logout_time = NOW() WHERE session_id = ? AND status = 'active'");
      $u->bind_param('ss', $status, $key);
      $u->execute();
      $u->close();
    } catch (Throwable $e) {
      error_log('sess_end: ' . $e->getMessage());
    }
  }

  function sess_check($conn) {
    if (PHP_SAPI === 'cli' || session_status() !== PHP_SESSION_ACTIVE) return;
    foreach (sess_roles() as $role => $info) {
      list($flag, $ukey) = $info;
      if (empty($_SESSION[$flag])) continue;
      try {
        $key = sess_key($role);
        $st = null;
        $q = $conn->prepare("SELECT status FROM security_sessions WHERE session_id = ?");
        $q->bind_param('s', $key);
        $q->execute();
        $q->bind_result($st);
        $found = $q->fetch();
        $q->close();

        if (!$found) {                       
          sess_start($conn, $role, $_SESSION[$ukey] ?? '');
          continue;
        }
        if ($st === 'forced') {              
          unset($_SESSION[$flag], $_SESSION[$ukey], $_SESSION['staff_ids'][$info[2]]);
          if ($role !== 'admin' && empty($_SESSION['officer_logged_in']) && empty($_SESSION['security_logged_in'])) unset($_SESSION['username']);
          continue;                          
        }
        $last = (int)($_SESSION['sess_touch'][$role] ?? 0);
        if ($st !== 'active' || time() - $last >= 30) {
          $u = $conn->prepare("UPDATE security_sessions SET last_activity = NOW(), status = 'active', logout_time = NULL WHERE session_id = ?");
          $u->bind_param('s', $key);
          $u->execute();
          $u->close();
          $_SESSION['sess_touch'][$role] = time();
        }
      } catch (Throwable $e) {
        error_log('sess_check: ' . $e->getMessage());
      }
    }
  }
}

sess_check($conn);