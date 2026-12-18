<?php
// =====================================================================
//  CACS settings for THIS computer.
//  On XAMPP keep these values. When you move to Azure, change only this
//  file (database login and email settings), not the other PHP files.
//  Never share this file: it holds the email App Password.
// =====================================================================

// ---- Database ----
// If cacs_user does not exist in phpMyAdmin > User accounts,
// use XAMPP's default login: DB_USER 'root' and DB_PASS ''.
define('DB_HOST', 'localhost');
define('DB_USER', 'cacs_user');
define('DB_PASS', 'Mycacs2026@');
define('DB_NAME', 'campus_system');

// ---- Email (Gmail with an App Password) ----
define('SMTP_HOST', 'smtp.gmail.com');
define('SMTP_PORT', 587);
define('SMTP_USER', 'cacs.ctu.system@gmail.com');   // <-- CHANGE THIS: the Gmail you made
define('SMTP_PASS', 'hyir pqxf irpi uvrw');        // <-- CHANGE THIS: the 16-character App Password
define('SMTP_FROM_NAME', 'CTU Campus Access (CACS)');

// ---- Email PIN ----
define('PIN_TTL_MIN', 10);          // a PIN expires after this many minutes
define('PIN_MAX_ATTEMPTS', 5);      // wrong tries allowed per PIN
define('SCHOOL_EMAIL_DOMAIN', 'ctu.edu.ph');

// ---- Demo backup ----
// true  = PINs are also saved readable so an admin can see them on admin_pins.php
//         (use only for testing / the capstone demo, in case an email is slow)
// false = PINs are stored hashed only (safer, use this normally)
define('DEMO_SHOW_PINS', false);

// ---- New student ID numbers ----
define('STUDENT_ID_START', 1400001);