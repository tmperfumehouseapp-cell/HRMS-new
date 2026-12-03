<?php
// Team-average cut (team_cut.php): the owner's steps, the .4 rule, the ₹100 free band, the minimums, A + B never above 100%. Run: php tests/team_cut_test.php
function setting_get($p, $k, $d = '') { return $d; }
require dirname(__DIR__) . '/empmanagment/team_cut.php';
$bad = 0; $chk = function ($l, $got, $want) use (&$bad) { if ($got != $want) { echo "FAIL: $l = " . var_export($got, true) . ", want " . var_export($want, true) . "\n"; $bad++; } };
$c = tc_default(); $c["tk_on"] = 1;   // the ticket part is off by default (owner, 3 Dec 2026); tested switched on
foreach ([[0, 0], [1.3, 1], [1.4, 2], [1.9, 2], [2.3, 2], [2.4, 3], [10.4, 11]] as [$b, $w]) $chk("count $b", tc_count((float)$b, 0.4), $w);
foreach ([[1, 0], [2, 10], [3, 20], [4, 30], [10, 90], [11, 100], [15, 100]] as [$n, $w]) $chk("orders step $n", tc_step($c['steps'], (float)$n), $w);
foreach ([[50, 0], [100, 0], [150, 5], [250, 10], [350, 20], [450, 30], [542, 40], [1096, 40]] as [$g, $w]) $chk("ticket step $g", tc_tk_step($c['tk_steps'], (float)$g), $w);
// a team of 100 queries and 20 orders (20%), team ticket 2,500 over the ticket orders
$P = [1 => ['name' => 'A', 'q' => 50.0, 'n' => 7.0, 'tsales' => 14000.0, 'tn' => 7], 2 => ['name' => 'B', 'q' => 40.0, 'n' => 12.0, 'tsales' => 31000.0, 'tn' => 12], 3 => ['name' => 'C', 'q' => 9.0, 'n' => 0.0, 'tsales' => 0.0, 'tn' => 0], 4 => ['name' => 'D', 'q' => 1.0, 'n' => 1.0, 'tsales' => 2000.0, 'tn' => 1]];
$w = tc_work($c, $P); $p = $w['people'];
$chk('team rate', $w['rate'], 20.0); $chk('team ticket', $w['team_ticket'], 2350);
$chk('A behind 3 → 20%', [$p[1]['cnt'], $p[1]['c1']], [3, 20.0]); $chk('A ticket 2,000 is 350 below → 20%', $p[1]['c2'], 20.0); $chk('A total', $p[1]['pct'], 40.0);
$chk('B ahead, ticket above', $p[2]['pct'], 0.0);
$chk('C under 10 queries: not judged', $p[3]['pct'], 0.0); $chk('D 1 order: no ticket cut', $p[4]['c2'], 0.0);
$c2 = $c; $c2['tk_steps'] = [[100, 100]]; $w2 = tc_work($c2, $P); $chk('never above 100%', $w2['people'][1]['pct'], 100.0);
$cl = tc_clean(['on' => 1, 'from' => 'x', 'steps' => [[3, 20], [2, 10], ['a', 5]]]); $chk('clean: bad date dropped, steps sorted, junk out', [$cl['from'], $cl['steps']], ['', [[2.0, 10.0], [3.0, 20.0]]]);
echo $bad ? "team cut test: $bad problem(s)\n" : "team cut test: ok\n"; exit($bad ? 1 : 0);
