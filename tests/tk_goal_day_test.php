<?php
// The ticket bonus goal is ₹2,700 from the business day 3 Dec 2026; earlier days keep their own goal. Run: php tests/tk_goal_day_test.php
$SET = []; function setting_get($p, $k, $d = '') { global $SET; return $SET[$k] ?? $d; }
$src = file_get_contents(dirname(__DIR__) . '/empmanagment/tk_lib.php');
if (!preg_match('/\nfunction tk_goal_for\(.*?\n\}\n/s', $src, $m)) { echo "FAIL: tk_goal_for not found\n"; exit(1); } eval($m[0]);
$pdo = new PDO('sqlite::memory:'); $bad = 0; $chk = function ($l, $g, $w) use (&$bad) { if ($g != $w) { echo "FAIL: $l = $g, want $w\n"; $bad++; } };
$chk('2 Dec keeps 2,500', tk_goal_for($pdo, '2026-12-02', 2500), 2500);
$chk('3 Dec is 2,700', tk_goal_for($pdo, '2026-12-03', 2500), 2700);
$chk('30 Nov keeps 2,500', tk_goal_for($pdo, '2026-11-30', 2500), 2500);
$SET['tk_goal_new'] = '3000'; $chk('setting changes it', tk_goal_for($pdo, '2026-12-05', 2500), 3000);
$SET['tk_goal_new_from'] = ''; $chk('no date = old goal', tk_goal_for($pdo, '2026-12-05', 2500), 2500);
echo $bad ? "tk goal day test: $bad problem(s)\n" : "tk goal day test: ok\n"; exit($bad ? 1 : 0);
