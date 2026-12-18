<?php
// Adds a "Gate" column with Block / Unblock buttons to the table in edp.php.
// Include it just before </body>. Needs gate_block.php in the same folder.
$conn->query("CREATE TABLE IF NOT EXISTS gate_blocks (
  person_id INT NOT NULL PRIMARY KEY, reason VARCHAR(255) NOT NULL,
  blocked_by VARCHAR(100) NOT NULL, blocked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP)");
$blocked = [];
$res = $conn->query("SELECT person_id, reason FROM gate_blocks");
while ($row = $res->fetch_assoc()) $blocked[(int)$row['person_id']] = $row['reason'];
?>
<script>
(function () {
  const blocked = <?= json_encode((object)$blocked, JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
  const csrf = <?= json_encode(csrf_token()) ?>;
  const table = document.querySelector('.container table');
  if (!table) return;

  const th = document.createElement('th');
  th.textContent = 'Gate';
  table.rows[0].appendChild(th);

  table.querySelectorAll('tr.data-row').forEach(tr => {
    const name = tr.querySelector('.pname');
    const pid = name.dataset.pid;
    const isBlocked = pid in blocked;
    const td = tr.insertCell();
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'btn btn-sm';
    btn.textContent = isBlocked ? 'Unblock' : 'Block';
    btn.style.color = isBlocked ? '#16a34a' : '#dc2626';
    td.appendChild(btn);
    if (isBlocked) {
      const tag = document.createElement('div');
      tag.textContent = 'BLOCKED: ' + blocked[pid];
      tag.style.cssText = 'color:#dc2626;font-size:11px;font-weight:700;margin-top:4px';
      td.appendChild(tag);
    }

    btn.addEventListener('click', async () => {
      let reason = '';
      if (isBlocked) {
        if (!confirm('Unblock ' + name.textContent + '?')) return;
      } else {
        reason = (prompt('Block ' + name.textContent + '?\nType the reason:') || '').trim();
        if (!reason) return;
      }
      btn.disabled = true;
      try {
        const res = await fetch('gate_block.php', {
          method: 'POST', credentials: 'same-origin',
          body: new URLSearchParams({ pid: pid, do: isBlocked ? 'unblock' : 'block', reason: reason, csrf: csrf })
        });
        const r = await res.json();
        if (!r.ok) throw new Error(r.error);
        location.reload();
      } catch (e) {
        btn.disabled = false;
        alert('Could not save. Check that gate_block.php is uploaded, then reload the page.');
      }
    });
  });
})();
</script>