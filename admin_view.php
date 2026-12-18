<?php
/* View-only mode for administrators on the Security Personnel scanner pages.
   Include AFTER auth.php. Open a page with ?view=admin to use it. */

$adminView = ($_GET['view'] ?? '') === 'admin';

if ($adminView) {
  require_auth($conn, ['admin']);

  // Server-side lock: admins may only read the recent logs, never scan, check or compare.
  if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') !== 'logs') {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(403);
    echo json_encode(['result' => 'DENIED', 'message' => 'View only. Scanning is for Security Personnel.']);
    exit;
  }
}

/* Call right after <body>. Prints the notice and switches off the controls. */
function admin_view_lock() {
  global $adminView;
  if (!$adminView) return;
  ?>
  <div style="position:fixed;top:0;left:0;right:0;z-index:1000;padding:10px 16px;background:#fffdf5;border-bottom:2px solid #f0b429;color:#16233d;font:600 13px -apple-system,'Segoe UI',sans-serif;text-align:center">
    FOR SECURITY PERSONNEL ONLY &middot; Administrator view for checking and maintenance. Scanning and camera are off.
  </div>
  <style>
    body { padding-top: 60px !important; }
    button:disabled { opacity: .5; cursor: not-allowed !important; }
  </style>
  <script>
  (function () {
    // Camera never starts in this view
    if (navigator.mediaDevices) navigator.mediaDevices.getUserMedia = function () { return new Promise(function () {}); };

    // Only the recent-logs request is allowed out
    var realFetch = window.fetch.bind(window);
    window.fetch = function (url, opts) {
      if (opts && opts.body === 'action=logs') return realFetch(location.pathname + '?view=admin', opts);
      return Promise.reject(new Error('View only'));
    };

    document.addEventListener('DOMContentLoaded', function () {
      document.querySelectorAll('button, input').forEach(function (el) { el.disabled = true; });
      document.querySelectorAll('a[href="dashboard.php"]').forEach(function (a) { a.href = 'admin_dashboard.php'; });
      var msg = document.getElementById('statusText') || document.getElementById('msg');
      if (msg) msg.textContent = 'View only: scanning is off';
    });
  })();
  </script>
  <?php
}