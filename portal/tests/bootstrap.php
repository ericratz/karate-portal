<?php
// Provide superglobals expected by auth.php in a CLI context
if (!isset($_SERVER['REMOTE_ADDR']))    $_SERVER['REMOTE_ADDR']    = '127.0.0.1';
if (!isset($_SERVER['REQUEST_METHOD'])) $_SERVER['REQUEST_METHOD'] = 'GET';
if (!isset($_SERVER['REQUEST_URI']))    $_SERVER['REQUEST_URI']    = '/';

// Suppress all PHP errors while loading auth.php:
//   1. Prevents PHP warnings (e.g. session_regenerate_id in CLI) from appearing in
//      PHPUnit output or the system error log.
//   2. Prevents config.php's set_error_handler from logging to the DB error_log table,
//      since that handler checks error_reporting() before writing.
$_prev_reporting = error_reporting(0);
set_error_handler(function(): bool { return true; });

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/api.php';
require_once __DIR__ . '/../includes/family.php';
require_once __DIR__ . '/../includes/instructors.php';
require_once __DIR__ . '/../includes/belt_helpers.php';
require_once __DIR__ . '/../includes/kata.php';
require_once __DIR__ . '/../includes/registration_status.php';
require_once __DIR__ . '/../includes/registration.php';
require_once __DIR__ . '/../includes/paypal.php';
require_once __DIR__ . '/../includes/paypal_items.php';
require_once __DIR__ . '/../includes/paypal_events.php';
require_once __DIR__ . '/../includes/subscriptions.php';
require_once __DIR__ . '/../includes/tuition.php';
require_once __DIR__ . '/../includes/account_link.php';
require_once __DIR__ . '/../includes/attendance.php';
require_once __DIR__ . '/../includes/auto_inactive.php';
require_once __DIR__ . '/../includes/log_retention.php';
require_once __DIR__ . '/../includes/twofactor.php';   // also pulls in totp.php

// config.php pushed its own handler on top — restore it away first, then ours.
restore_error_handler(); // removes config.php's db-logging handler
restore_error_handler(); // removes the blanket suppressor above

// Restore caller's error_reporting level for the actual test run.
error_reporting($_prev_reporting);

require_once __DIR__ . '/Fixtures.php';
require_once __DIR__ . '/LocalServer.php';
