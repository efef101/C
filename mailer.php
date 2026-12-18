<?php
// Sends email through Gmail (or any SMTP service) using PHPMailer.
// Needs the PHPMailer folder in the project:  PHPMailer/src/PHPMailer.php, SMTP.php, Exception.php
// Settings come from config.php (SMTP_*).

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as MailException;

require_once __DIR__ . '/config.php';

function cacs_send_mail($to, $subject, $html, $text, &$error = null) {
  $base = __DIR__ . '/PHPMailer/src/';
  if (!is_file($base . 'PHPMailer.php')) {
    $error = 'PHPMailer is missing. Copy the PHPMailer folder (with src/) into the project.';
    return false;
  }
  require_once $base . 'Exception.php';
  require_once $base . 'PHPMailer.php';
  require_once $base . 'SMTP.php';

  $m = new PHPMailer(true);
  try {
    $m->isSMTP();
    $m->Host       = SMTP_HOST;
    $m->SMTPAuth   = true;
    $m->Username   = SMTP_USER;
    $m->Password   = SMTP_PASS;
    $m->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    $m->Port       = SMTP_PORT;
    $m->Timeout    = 20;
    $m->CharSet    = 'UTF-8';

    $m->setFrom(SMTP_USER, SMTP_FROM_NAME);
    $m->addAddress($to);
    $m->isHTML(true);
    $m->Subject = $subject;
    $m->Body    = $html;
    $m->AltBody = $text;

    $m->send();
    return true;
  } catch (MailException $e) {
    $error = $m->ErrorInfo;
    return false;
  }
}

function cacs_send_pin_email($to, $pin, &$error = null) {
  $mins = (int)PIN_TTL_MIN;
  $pinH = htmlspecialchars($pin, ENT_QUOTES, 'UTF-8');
  $html = <<<HTML
<div style="font-family:Arial,sans-serif;max-width:460px;margin:0 auto;color:#16233d">
  <h2 style="margin:0 0 8px;color:#1c3a5e">CTU Campus Access registration</h2>
  <p style="margin:0 0 16px">Use this code to verify your school email:</p>
  <p style="font-size:32px;font-weight:bold;letter-spacing:8px;margin:0 0 16px;color:#1c3a5e">{$pinH}</p>
  <p style="margin:0 0 8px">The code expires in {$mins} minutes.</p>
  <p style="margin:0;color:#6b7a94;font-size:13px">If you did not try to register, you can ignore this email.</p>
</div>
HTML;
  $text = "CTU Campus Access registration\n\nYour verification code is: {$pin}\nIt expires in {$mins} minutes.\n\nIf you did not try to register, you can ignore this email.";
  return cacs_send_mail($to, 'Your CACS verification code', $html, $text, $error);
}