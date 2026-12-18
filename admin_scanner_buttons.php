<?php
// Change this if your mobile "Patrol Check" file has another name
$patrolPage = 'patrol_check.php';
?>
<div class="section-full">
  <h3>Security Personnel Tools <span class="badge badge-admin">For Security Personnel</span></h3>
  <p style="font-size:13px;color:#8a9bb5;margin-bottom:14px">Mainly used by Security Personnel. Administrators can also use them to check and maintain the system.</p>
  <div class="actions" style="margin-bottom:0">
    <a class="btn btn-primary" href="scanner_hw.php">
      <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8V4h4M16 4h4v4M20 16v4h-4M8 20H4v-4M7 12h10"/></svg>
      Start Scanning
    </a>
    <a class="btn" href="scanner_hw.php?camera=1">
      <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8h3l2-3h6l2 3h3v11H4z"/><circle cx="12" cy="13" r="3.5"/></svg>
      Camera Backup
    </a>
    <a class="btn" href="<?= htmlspecialchars($patrolPage) ?>">
      <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z"/><path d="M9 12l2 2 4-4"/></svg>
      Patrol ID Check
    </a>
  </div>
</div>