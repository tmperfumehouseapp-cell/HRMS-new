<?php
// The target bonus is off from cm_target_bonus_off_from (default 2026-12-01); days before keep it. Run: php tests/target_bonus_off_test.php
$src = file_get_contents(dirname(__DIR__) . '/empmanagment/budget_cm.php');
foreach (['cm_bonus', 'cm_boost_for', 'cm_tb_for', 'cm_tb_bonus', 'cm_bonus_pick'] as $fn) { if (!preg_match('/\nfunction ' . $fn . '\(.*?\n\}\n/s', $src, $m)) { echo "FAIL: $fn not found\n"; exit(1); } eval($m[0]); }
$SET = []; function setting_get($p, $k, $d = '') { global $SET; return $SET[$k] ?? $d; }
function cm_tb_rules($p) { return [['label' => 'Target bonus', 'all' => true, 'who' => [], 'from' => '2026-11-01', 'to' => '', 'tiers' => [[0, 20], [30, 30]]]]; }
$pdo = new PDO('sqlite::memory:'); $ch = ['tiers' => [[30, 30]], 'bonus_max' => 50]; $bad = 0;
$chk = function ($l, $got, $want) use (&$bad) { if ($got !== $want) { echo "FAIL: $l = " . var_export($got, true) . ", want " . var_export($want, true) . "\n"; $bad++; } };
$chk('30 Nov still pays', cm_bonus_pick($pdo, $ch, [], 1, '2026-11-30', 26000, 25000)[0] == 20, true);
$chk('1 Dec pays nothing', cm_bonus_pick($pdo, $ch, [], 1, '2026-12-01', 26000, 25000)[0], 0.0);
$chk('2 Dec pays nothing', cm_bonus_pick($pdo, $ch, [], 1, '2026-12-02', 40000, 25000)[0], 0.0);
$boost = [['id' => 1, 'name' => 'B', 'active' => 1, 'from_date' => '2026-12-01', 'to_date' => '2026-12-31', 'scope' => 'all', 'emp_ids' => [], 'tiers' => [[0, 50]]]];
$chk('a boost on 2 Dec pays nothing', cm_bonus_pick($pdo, $ch, $boost, 1, '2026-12-02', 40000, 25000)[0], 0.0);
$SET['cm_target_bonus_off_from'] = ''; $chk('switch cleared: 2 Dec pays again', cm_bonus_pick($pdo, $ch, [], 1, '2026-12-02', 26000, 25000)[0] == 20, true);
echo $bad ? "target bonus off test: $bad problem(s)\n" : "target bonus off test: ok\n"; exit($bad ? 1 : 0);
