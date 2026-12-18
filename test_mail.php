<?php
require 'mailer.php';

$to = 'yourname@ctu.edu.ph';   // <-- CHANGE THIS: your real CTU email

$ok = cacs_send_pin_email($to, '123456', $err);
echo $ok ? 'Sent! Check Outlook (Inbox and Junk).' : 'Failed: ' . htmlspecialchars($err);