<?php

date_default_timezone_set('Asia/Manila');

// Database login and other settings are in config.php
require_once __DIR__ . '/config.php';

$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
if ($conn->connect_error) {
  die("Connection failed: " . $conn->connect_error);
}
$conn->set_charset("utf8mb4");

$conn->query("SET time_zone = '+08:00'");

require_once __DIR__ . '/session_track.php';