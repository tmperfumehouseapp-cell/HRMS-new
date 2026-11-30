<?php
// Feedback mode (feedback.php → fb_active): a customer is "in feedback" for 7 days after our feedback message while the order is sent / replied / proof,
// or for 30 days while a small issue is open. Finished, skipped, old or never-messaged orders do not count. fb_open_case finds an open Dispatch case.
require __DIR__ . '/../empmanagment/feedback.php';
$pdo = new PDO('sqlite::memory:'); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec("CREATE TABLE fb_orders (id INTEGER PRIMARY KEY AUTOINCREMENT, order_name TEXT, phone TEXT, status TEXT, msg_at TEXT NULL, issue_state TEXT NOT NULL DEFAULT '', issue_at TEXT NULL)");
$pdo->exec("CREATE TABLE wa_ord_cases (id INTEGER PRIMARY KEY AUTOINCREMENT, phone TEXT, status TEXT)");
$fail = 0; $chk = function ($n, $c) use (&$fail) { if (!$c) { echo "FAIL $n\n"; $fail++; } };
$d = function ($days) { return date('Y-m-d H:i:s', time() - (int)round($days * 86400)); };
$add = function ($ph, $st, $msg, $iss = '', $issAt = null) use ($pdo) { static $n = 0; $n++; $pdo->prepare("INSERT INTO fb_orders (order_name, phone, status, msg_at, issue_state, issue_at) VALUES (?, ?, ?, ?, ?, ?)")->execute(['#' . (1000 + $n), $ph, $st, $msg, $iss, $issAt]); };

$add('9000000001', 'sent', $d(1));                      $chk('message sent yesterday -> in feedback', fb_active($pdo, '9000000001'));
$chk('the same number written as +91 90000 00001 -> in feedback', fb_active($pdo, '+91 90000 00001'));
$add('9000000002', 'replied', $d(3));                   $chk('replied 3 days after the message -> in feedback', fb_active($pdo, '9000000002'));
$add('9000000003', 'proof', $d(6.5));                   $chk('screenshot came, message 6.5 days ago -> in feedback', fb_active($pdo, '9000000003'));
$add('9000000004', 'sent', $d(8));                      $chk('message 8 days ago -> feedback mode is over', !fb_active($pdo, '9000000004'));
$add('9000000005', 'rew', $d(1));                       $chk('reward given -> finished', !fb_active($pdo, '9000000005'));
$add('9000000006', 'skip', $d(1));                      $chk('left out -> not in feedback', !fb_active($pdo, '9000000006'));
$add('9000000007', 'cmp', $d(1));                       $chk('complaint opened from feedback -> the Complaints desk has him', !fb_active($pdo, '9000000007'));
$add('9000000008', 'wait', null);                       $chk('no message sent yet -> not in feedback', !fb_active($pdo, '9000000008'));
$add('9000000009', 'replied', $d(20), 'open', $d(10));  $chk('small issue open 10 days -> still in feedback', fb_active($pdo, '9000000009'));
$add('9000000010', 'replied', $d(40), 'open', $d(35));  $chk('small issue open 35 days -> over', !fb_active($pdo, '9000000010'));
$add('9000000011', 'replied', $d(20), 'solved', $d(10)); $chk('small issue solved, message 20 days ago -> over', !fb_active($pdo, '9000000011'));
$chk('unknown number -> not in feedback', !fb_active($pdo, '9999999999'));
$chk('short / empty number -> not in feedback', !fb_active($pdo, '12345') && !fb_active($pdo, ''));

$p2 = new PDO('sqlite::memory:'); $chk('no feedback table on this install -> not in feedback, no error', !fb_active($p2, '9000000030'));

$pdo->exec("INSERT INTO wa_ord_cases (phone, status) VALUES ('9000000020', 'open'), ('9000000021', 'closed')");
$chk('open Dispatch case -> feedback paused', fb_open_case($pdo, '9000000020', '#5001') === 'a Dispatch case');
$chk('closed Dispatch case -> not paused', fb_open_case($pdo, '9000000021', '#5002') === '');
$chk('no case at all -> not paused', fb_open_case($pdo, '9000000022', '#5003') === '');

echo $fail ? "$fail FAILED\n" : "fb_mode_test: all passed\n"; exit($fail ? 1 : 0);
