<?php
// Details popup for users.php and officer_users.php.
// Include it once near the end of the page:  include 'person_modal.php';
// Any element with  class="pname" data-idn="<id_number>"  opens the popup when clicked.
?>
<style>
.pname { background: none; border: none; padding: 0; margin: 0; font: inherit; color: #1d4ed8; cursor: pointer;
  text-align: left; text-decoration: underline; text-underline-offset: 3px; text-decoration-color: rgba(29,78,216,.35); }
.pname:hover { text-decoration-color: currentColor; }
.pname:focus-visible { outline: 3px solid #2f6fd6; outline-offset: 2px; border-radius: 3px; }

.pm-back { position: fixed; inset: 0; z-index: 2000; display: none; align-items: flex-start; justify-content: center;
  padding: 24px 12px; overflow-y: auto; background: rgba(15,23,42,.55); -webkit-backdrop-filter: blur(4px); backdrop-filter: blur(4px); }
.pm-back.show { display: flex; }
.pm { width: 100%; max-width: 720px; background: #fff; border-radius: 16px; box-shadow: 0 30px 80px rgba(0,0,0,.3);
  color: #16233d; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; overflow: hidden; }
.pm-head { position: relative; display: flex; gap: 16px; align-items: center; padding: 20px 56px 20px 20px; background: #1c3a5e; color: #fff; }
.pm-photo { flex-shrink: 0; width: 96px; height: 96px; border-radius: 12px; object-fit: cover; background: #2c4c74; border: 2px solid rgba(255,255,255,.35); }
.pm-head h2 { margin: 0 0 6px; font-size: 21px; line-height: 1.25; color: #fff; }
.pm-tags { display: flex; flex-wrap: wrap; gap: 6px; }
.pm-tag { padding: 3px 10px; border-radius: 20px; font-size: 12px; font-weight: 600; background: rgba(255,255,255,.16); color: #fff; }
.pm-tag.in { background: #16a34a; } .pm-tag.out { background: #64748b; }
.pm-print { display: inline-flex; align-items: center; gap: 6px; margin-top: 10px; padding: 7px 14px; border-radius: 8px;
  background: #fff; color: #1c3a5e; font-size: 13px; font-weight: 700; text-decoration: none; border: none; font-family: inherit; cursor: pointer; }
.pm-print:hover { background: #e8eef7; }
.pm-print svg { width: 16px; height: 16px; fill: none; stroke: currentColor; stroke-width: 2; stroke-linejoin: round; }
.pm-x { position: absolute; top: 12px; right: 12px; width: 36px; height: 36px; border: none; border-radius: 50%;
  background: rgba(255,255,255,.15); color: #fff; font-size: 22px; line-height: 1; cursor: pointer; }
.pm-x:hover { background: rgba(255,255,255,.28); }
.pm-body { padding: 8px 20px 20px; }
.pm-sec { margin-top: 16px; }
.pm-sec h3 { margin: 0 0 8px; font-size: 12px; font-weight: 700; letter-spacing: .7px; text-transform: uppercase; color: #566580; }
.pm-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); gap: 1px; background: #fff;
  border: 1px solid #e3e9f2; border-radius: 10px; overflow: hidden; }
.pm-f { background: #fff; padding: 9px 12px; min-width: 0; box-shadow: 0 0 0 1px #e3e9f2; }
.pm-f span { display: block; font-size: 11.5px; color: #6b7a94; margin-bottom: 2px; }
.pm-f b { display: block; font-size: 14px; font-weight: 600; overflow-wrap: anywhere; }
.pm-f b.none { color: #a3afc2; font-weight: 400; font-style: italic; }
.pm-imgs { display: grid; grid-template-columns: repeat(auto-fill, minmax(190px, 1fr)); gap: 12px; }
.pm-img { border: 1px solid #e3e9f2; border-radius: 10px; padding: 10px; text-align: center; }
.pm-img span { display: block; font-size: 12px; font-weight: 600; color: #566580; margin-bottom: 6px; }
.pm-img img { max-width: 100%; height: 150px; object-fit: contain; border-radius: 6px; background: #f6f8fb; }
.pm-img .sig { background: #fff; }
.pm-img small { display: block; margin-top: 6px; font-size: 11.5px; color: #8a9bb5; }
.pm-img .empty { height: 150px; display: flex; align-items: center; justify-content: center; border-radius: 6px; background: #f6f8fb; color: #a3afc2; font-size: 13px; font-style: italic; }
.pm-img.bar { grid-column: 1 / -1; }
.pm-img .barwrap { display: flex; align-items: center; justify-content: center; padding: 8px 0; background: #fff; }
.pm-img .barsvg { display: block; flex-shrink: 0; max-width: 100%; height: 90px; }
/* stop the page's own SVG styles from outlining the bars (that merges them together) */
.pm-img .barsvg, .pm-img .barsvg * { stroke: none !important; }
.pm-img .barsvg > rect { fill: #fff !important; }
.pm-img .barsvg g rect { fill: #000 !important; }
.pm-tag.blocked { background: #dc2626; }
.pm-block { margin-top: 16px; padding: 12px; border: 1px solid #e3e9f2; border-radius: 10px; font-size: 13px; }
.pm-block.on { background: #fdeaea; border-color: #f3b4b4; }
.pm-block p { margin: 0 0 8px; overflow-wrap: anywhere; }
.pm-block input { box-sizing: border-box; width: 100%; margin-bottom: 8px; padding: 9px 10px; border: 1px solid #c7d7ec; border-radius: 8px; font: inherit; }
.pm-block button { padding: 9px 16px; border: none; border-radius: 8px; background: #dc2626; color: #fff; font-weight: 700; cursor: pointer; }
.pm-block button.undo { background: #16a34a; }
.pm-block button:disabled { opacity: .6; }
.pm-view-bar { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; justify-content: space-between; padding: 14px 20px; background: #1c3a5e; color: #fff; font-weight: 700; }
.pm-view-bar button { padding: 7px 14px; border: none; border-radius: 8px; background: #fff; color: #1c3a5e; font: 700 13px inherit; cursor: pointer; }
.pm-view-area { overflow-x: auto; background: #f6f8fb; }
.pm-view-area iframe { display: block; width: 100%; height: 520px; border: 0; pointer-events: none; }
.pm-msg { padding: 40px 20px; text-align: center; color: #566580; }
.pm-msg.err { color: #b42318; }
@media (max-width: 480px) { .pm-head { flex-direction: column; align-items: flex-start; } .pm-photo { width: 80px; height: 80px; } }
@media print { body > *:not(.pm-back) { display: none !important; } .pm-back { position: static; background: none; padding: 0; } .pm-x, .pm-view { display: none !important; } }
</style>

<div class="pm-back" id="pmBack" aria-hidden="true">
  <div class="pm" role="dialog" aria-modal="true" aria-labelledby="pmTitle" id="pmBox">
    <div id="pmContent"></div>
  </div>
</div>

<script>
(function () {
  const back = document.getElementById('pmBack');
  const box = document.getElementById('pmContent');
  let lastFocus = null;

  const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const cap = s => s ? s.charAt(0).toUpperCase() + s.slice(1) : '';
  function fmtDate(v, withTime) {
    if (!v) return '';
    const d = new Date(String(v).replace(' ', 'T'));
    if (isNaN(d)) return v;
    const o = { year: 'numeric', month: 'long', day: 'numeric' };
    if (withTime) { o.hour = 'numeric'; o.minute = '2-digit'; }
    return d.toLocaleString('en-PH', o);
  }
  function field(label, value) {
    const empty = value === null || value === undefined || value === '';
    return '<div class="pm-f"><span>' + esc(label) + '</span><b' + (empty ? ' class="none">Not given' : '>' + esc(value)) + '</b></div>';
  }
  function image(label, src, note, cls) {
    return '<div class="pm-img"><span>' + esc(label) + '</span>' +
      (src ? '<img src="' + esc(src) + '" alt="' + esc(label) + '"' + (cls ? ' class="' + cls + '"' : '') + '>' : '<div class="empty">None</div>') +
      (note ? '<small>' + esc(note) + '</small>' : '') + '</div>';
  }

  // ---------- Code 128 barcode (SVG, no libraries) ----------
  const C128 = ['11011001100','11001101100','11001100110','10010011000','10010001100','10001001100','10011001000','10011000100','10001100100','11001001000','11001000100','11000100100','10110011100','10011011100','10011001110','10111001100','10011101100','10011100110','11001110010','11001011100','11001001110','11011100100','11001110100','11101101110','11101001100','11100101100','11100100110','11101100100','11100110100','11100110010','11011011000','11011000110','11000110110','10100011000','10001011000','10001000110','10110001000','10001101000','10001100010','11010001000','11000101000','11000100010','10110111000','10110001110','10001101110','10111011000','10111000110','10001110110','11101110110','11010001110','11000101110','11011101000','11011100010','11011101110','11101011000','11101000110','11100010110','11101101000','11101100010','11100011010','11101111010','11001000010','11110001010','10100110000','10100001100','10010110000','10010000110','10000101100','10000100110','10110010000','10110000100','10011010000','10011000010','10000110100','10000110010','11000010010','11001010000','11110111010','11000010100','10001111010','10100111100','10010111100','10010011110','10111100100','10011110100','10011110010','11110100100','11110010100','11110010010','11011011110','11011110110','11110110110','10101111000','10100011110','10001011110','10111101000','10111100010','11110101000','11110100010','10111011110','10111101110','11101011110','11110101110','11010000100','11010010000','11010011100'];
  function code128Svg(text) {
    text = String(text == null ? '' : text);
    if (!text || text.length > 40 || !/^[\x20-\x7E]+$/.test(text)) return '';

    // same rule as id_card.php, so the bars are identical to the printed card
    const vals = [];
    if (/^[0-9]+$/.test(text) && text.length % 2 === 0) {   // Code C: two digits per symbol
      vals.push(105);
      for (let i = 0; i < text.length; i += 2) vals.push(Number(text.slice(i, i + 2)));
    } else {                                                // Code B: letters and digits
      vals.push(104);
      for (const ch of text) vals.push(ch.charCodeAt(0) - 32);
    }

    let sum = vals[0];
    for (let i = 1; i < vals.length; i++) sum += vals[i] * i;
    vals.push(sum % 103);                        // check symbol
    const bits = vals.map(v => C128[v]).join('') + '1100011101011';   // + stop pattern

    const q = 10, w = bits.length + 2 * q, hgt = 60;
    let rects = '';
    for (const m of bits.matchAll(/1+/g)) {
      rects += '<rect x="' + (m.index + q) + '" y="0" width="' + m[0].length + '" height="' + hgt + '"/>';
    }
    // exactly 2px per bar unit, never stretched, so scanners see clean, even bars
    return '<svg class="barsvg" xmlns="http://www.w3.org/2000/svg" width="' + (w * 2) + '" height="90" viewBox="0 0 ' + w + ' ' + hgt + '" preserveAspectRatio="none" shape-rendering="crispEdges" role="img" aria-label="Barcode of ID ' + esc(text) + '">' +
      '<rect width="' + w + '" height="' + hgt + '" fill="#fff"/><g fill="#000">' + rects + '</g></svg>';
  }
  function barcodeBox(idn) {
    const svg = idn ? code128Svg(idn) : '';
    return '<div class="pm-img bar"><span>ID barcode</span>' +
      (svg ? '<div class="barwrap">' + svg + '</div>' : '<div class="empty">None</div>') + '</div>';
  }

  const PLACEHOLDER = 'data:image/svg+xml;utf8,' + encodeURIComponent(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><rect width="24" height="24" fill="#2c4c74"/><circle cx="12" cy="9" r="4" fill="#5f7ea6"/><path d="M4 22c1.2-4.5 4.2-6.5 8-6.5s6.8 2 8 6.5" fill="#5f7ea6"/></svg>');

  function blockBox(d) {
    const b = d.block;
    // A page can turn the block / unblock controls off with  window.GATE_BLOCK_UI = false  (edp.php does)
    const can = d.can_block && window.GATE_BLOCK_UI !== false;
    if (!b && !can) return '';
    let h = '<div class="pm-block' + (b ? ' on' : '') + '">';
    if (b) h += '<p><strong>Gate access is blocked.</strong> ' + esc(b.reason) + '<br>By ' + esc(b.blocked_by) + ', ' + esc(fmtDate(b.blocked_at, true)) + '</p>';
    if (can) {
      h += b ? '<button type="button" class="undo" id="pmBlockBtn">Unblock gate access</button>'
             : '<input type="text" id="pmReason" maxlength="255" placeholder="Reason for blocking" aria-label="Reason for blocking">' +
               '<button type="button" id="pmBlockBtn">Block gate access</button>';
    }
    return h + '</div>';
  }

  // View only: the card opens inside the popup. The sandbox has no "allow-modals",
  // so the browser ignores any print() call made by id_card.php.
  function viewIdCard(idn) {
    const parts = [...box.children];
    parts.forEach(el => { el.style.display = 'none'; });

    const view = document.createElement('div');
    view.className = 'pm-view';
    view.innerHTML = '<div class="pm-view-bar"><span>ID card (view only)</span><button type="button">Back to details</button></div>' +
      '<div class="pm-view-area"><iframe title="ID card preview" tabindex="-1" sandbox="allow-same-origin allow-scripts"></iframe></div>';

    const frame = view.querySelector('iframe');
    frame.addEventListener('load', () => {
      const doc = frame.contentDocument;
      if (!doc || !doc.body) return;
      doc.querySelectorAll('button, a, input').forEach(el => {
        if (/print/i.test(el.textContent + ' ' + (el.value || ''))) el.style.display = 'none';
      });
      const st = doc.createElement('style');
      st.textContent = '@media print { body { display: none !important; } }';
      doc.head.appendChild(st);
      frame.style.height = doc.documentElement.scrollHeight + 'px';
      frame.style.minWidth = doc.documentElement.scrollWidth + 'px';
    });
    frame.src = 'id_card.php?id=' + encodeURIComponent(idn);

    const backBtn = view.querySelector('button');
    backBtn.addEventListener('click', () => {
      view.remove();
      parts.forEach(el => { el.style.display = ''; });
      document.getElementById('pmViewId').focus();
    });
    box.appendChild(view);
    backBtn.focus();
  }

  async function toggleBlock(d, idn, pid) {
    const btn = document.getElementById('pmBlockBtn');
    const input = document.getElementById('pmReason');
    const reason = input ? input.value.trim() : '';
    if (input && !reason) { input.focus(); return; }
    if (!window.confirm((d.block ? 'Unblock ' : 'Block ') + d.full_name + '?')) return;
    btn.disabled = true;
    try {
      const res = await fetch(window.GATE_BLOCK_URL || 'gate_block.php', {
        method: 'POST', credentials: 'same-origin',
        body: new URLSearchParams({ pid: d.pid, do: d.block ? 'unblock' : 'block', reason: reason, csrf: d.csrf })
      });
      const r = await res.json().catch(() => ({}));
      if (!res.ok || !r.ok) throw new Error(r.error || 'Could not save. Reload the page and try again.');
      open(idn, pid);                                    // reload the popup
    } catch (e) {
      btn.disabled = false;
      window.alert(e.message);
    }
  }

  function render(d, idn, pid) {
    const role = d.role;
    const work = role === 'faculty' || role === 'staff';
    let h = '<div class="pm-head">' +
      '<img class="pm-photo" src="' + esc(d.id_photo || d.face_image || PLACEHOLDER) + '" alt="">' +
      '<div><h2 id="pmTitle">' + esc(d.full_name) + '</h2><div class="pm-tags">' +
        '<span class="pm-tag">' + esc(cap(role)) + '</span>' +
        '<span class="pm-tag">' + (d.id_number ? 'ID ' + esc(d.id_number) : 'ID not released yet') + '</span>' +
        (d.block ? '<span class="pm-tag blocked">Blocked</span>' : '') +
        (d.status ? '<span class="pm-tag ' + (d.status === 'IN' ? 'in' : 'out') + '">' + (d.status === 'IN' ? 'Inside campus' : 'Outside campus') + '</span>' : '') +
      '</div>' + (d.id_number ? '<button type="button" class="pm-print" id="pmViewId">' +
        '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>' +
        'View ID card</button>' : '') + '</div>' +
      '<button type="button" class="pm-x" id="pmClose" aria-label="Close">&times;</button></div>';

    h += '<div class="pm-body">';
    h += blockBox(d);
    h += '<div class="pm-sec"><h3>Personal information</h3><div class="pm-grid">' +
      field('First name', d.first_name) + field('Middle name', d.middle_name) + field('Last name', d.last_name) +
      field('Birthdate', fmtDate(d.birthdate)) + field('Age', d.age !== null ? d.age + ' years old' : '') +
      (d.blood_type !== null ? field('Blood type', d.blood_type) : '') +
      field('CTU email', d.email) + '</div></div>';

    h += '<div class="pm-sec"><h3>' + (work ? 'Work information' : 'School information') + '</h3><div class="pm-grid">' +
      field('Role', cap(role)) + field('ID number', d.id_number) +
      field(role === 'staff' ? 'Office' : 'College / Department', d.department);
    if (role === 'student' || role === 'alumni') h += field('Course', d.course_code ? d.course_code + (d.course_name ? ' – ' + d.course_name : '') : '');
    if (role === 'alumni') h += field('Year graduated', d.year_graduated);
    if (role === 'faculty') h += field('Academic rank', d.position);
    if (role === 'staff') h += field('Position', d.position);
    h += '</div></div>';

    if (role === 'faculty') {
      h += '<div class="pm-sec"><h3>Government ID numbers</h3><div class="pm-grid">' +
        field('TIN', d.tin) + field('GSIS number', d.gsis_no) + '</div></div>';
    }

    const ec = d.emergency || {};
    h += '<div class="pm-sec"><h3>In case of emergency</h3><div class="pm-grid">' +
      field('Contact person', ec.full_name) + field('Relationship', ec.relationship) +
      field('Contact number', ec.phone) + field('Address', ec.address) + '</div></div>';

    h += '<div class="pm-sec"><h3>Registration</h3><div class="pm-grid">' +
      field('Face registered', d.face_registered ? 'Yes' : 'No') +
      field('Registered on', fmtDate(d.face_at, true)) +
      field('Consent given', d.consent_at ? fmtDate(d.consent_at, true) + (d.consent_version ? ' (notice ' + d.consent_version + ')' : '') : '') +
      field('Added to system', fmtDate(d.created_at, true)) +
      (d.id_number ? field('ID card', d.id_released_at ? 'Released ' + fmtDate(d.id_released_at, true) : 'No ID released yet') : '') +
      field('Last gate scan', d.last_scan ? (d.last_event === 'ENTRY' ? 'Entry · ' : d.last_event === 'EXIT' ? 'Exit · ' : '') + fmtDate(d.last_scan, true) : '') +
      '</div></div>';

    h += '<div class="pm-sec"><h3>Pictures and signature</h3><div class="pm-imgs">' +
      image('ID picture', d.id_photo, d.id_photo_at ? 'Uploaded ' + fmtDate(d.id_photo_at) : '') +
      image('Face capture', d.face_image, d.face_at ? 'Captured ' + fmtDate(d.face_at) : '') +
      image('E-signature', d.signature, d.signed_at ? 'Signed ' + fmtDate(d.signed_at) : '', 'sig') +
      (d.id_number ? barcodeBox(d.id_number) : '') +
      (d.cor_url ? (d.cor_mime === 'application/pdf'
        ? '<div class="pm-img"><span>COR</span><div class="empty"><a href="' + esc(d.cor_url) + '" target="_blank" rel="noopener">Open COR (PDF)</a></div><small>Uploaded ' + esc(fmtDate(d.cor_at)) + '</small></div>'
        : '<div class="pm-img"><span>COR</span><a href="' + esc(d.cor_url) + '" target="_blank" rel="noopener"><img src="' + esc(d.cor_url) + '" alt="COR"></a><small>Uploaded ' + esc(fmtDate(d.cor_at)) + '</small></div>') : '') +
      '</div></div>';
    h += '</div>';
    box.innerHTML = h;
    box.querySelector('.pm-photo').onerror = function () { this.onerror = null; this.src = PLACEHOLDER; };
    document.getElementById('pmClose').addEventListener('click', close);
    const vb = document.getElementById('pmViewId');
    if (vb) vb.addEventListener('click', () => viewIdCard(d.id_number));
    const bb = document.getElementById('pmBlockBtn');
    if (bb) bb.addEventListener('click', () => toggleBlock(d, idn, pid));
    document.getElementById('pmClose').focus();
  }

  function message(text, isErr) {
    box.innerHTML = '<div class="pm-head" style="min-height:60px"><h2 id="pmTitle" style="font-size:17px">Person details</h2>' +
      '<button type="button" class="pm-x" id="pmClose" aria-label="Close">&times;</button></div>' +
      '<div class="pm-msg' + (isErr ? ' err' : '') + '">' + esc(text) + '</div>';
    document.getElementById('pmClose').addEventListener('click', close);
    document.getElementById('pmClose').focus();
  }

  async function open(idn, pid) {
    lastFocus = document.activeElement;
    back.classList.add('show');
    back.setAttribute('aria-hidden', 'false');
    document.body.style.overflow = 'hidden';
    message('Loading…');
    try {
      const url = (window.PERSON_DETAILS_URL || 'person_details.php') + (pid ? '?pid=' + encodeURIComponent(pid) : '?id=' + encodeURIComponent(idn));
      const res = await fetch(url, { credentials: 'same-origin' });
      let d;
      try { d = await res.json(); } catch (e) { throw new Error('Your session may have expired. Reload the page and log in again.'); }
      if (!res.ok) throw new Error(d.error || 'Could not load the details.');
      render(d, idn, pid);
    } catch (e) {
      message(e.message || 'Could not load the details.', true);
    }
  }

  function close() {
    back.classList.remove('show');
    back.setAttribute('aria-hidden', 'true');
    document.body.style.overflow = '';
    box.innerHTML = '';
    if (lastFocus && lastFocus.focus) lastFocus.focus();
  }

  document.addEventListener('click', e => {
    const b = e.target.closest('.pname');
    if (b) { e.preventDefault(); open(b.dataset.idn, b.dataset.pid); return; }
    if (e.target === back) close();
  });
  document.addEventListener('keydown', e => {
    if (!back.classList.contains('show')) return;
    if (e.key === 'Escape') { close(); return; }
    if (e.key === 'Tab') {   // keep Tab inside the popup
      const f = [...back.querySelectorAll('button, [href], input')].filter(el => el.offsetParent !== null);
      if (!f.length) return;
      const first = f[0], last = f[f.length - 1];
      if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
      else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    }
  });
  window.openPersonDetails = open;
})();
</script>