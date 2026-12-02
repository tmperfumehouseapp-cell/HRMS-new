<?php
// 🪜 Rank ladder (empmanagment/wq_ladder.php): who may take a NEW query in its first, second and third minute; when the ladder starts; who is never held back.
function setting_get($pdo, $k, $d = null) { return $GLOBALS['SET'][$k] ?? $d; }
function setting_set($pdo, $k, $v): void { $GLOBALS['SET'][$k] = $v; }
function biz_today($pdo): string { return '2026-12-01'; }
function wa_query_mode($pdo): string { return $GLOBALS['MODE']; }
function waa_cp($pdo): array { return $GLOBALS['ROWS']; }
function waa_sales($pdo): array { return $GLOBALS['EXEC']; }
function day_start_for($pdo, string $d): string { return '10:00'; }
ini_set('error_log', '/dev/null');
$pdo = new PDO('sqlite::memory:'); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
require __DIR__ . '/../empmanagment/wq_ladder.php';
$n = 0; $bad = 0; function ok($c, $m) { global $n, $bad; $n++; if (!$c) { $bad++; echo "FAIL: $m\n"; } }

// 40 people at work. Person e has 100 queries and (41 - e) orders: 1 is the best (40%), 40 the lowest (1%).
$rows = []; for ($e = 1; $e <= 40; $e++) $rows[$e] = ['n' => 41 - $e, 'q' => 100, 'off' => 0];
$L = wql_build($rows);
ok($L['active'] && $L['ranked'] === 40 && $L['working'] === 40, 'everybody has 10 queries and the team ratio is formed: the ladder runs');
ok($L['rank'][1] === 1 && $L['rank'][10] === 10 && $L['rank'][11] === 11 && $L['rank'][40] === 40, 'the best ratio is number 1');
ok(wql_step() === 120 && $L['wait'][1] === 0 && $L['wait'][10] === 0 && $L['wait'][11] === 120 && $L['wait'][20] === 120 && $L['wait'][21] === 240 && $L['wait'][30] === 240 && $L['wait'][31] === 360 && $L['wait'][40] === 360, 'first 2 minutes 1–10, the next 2 also 11–20, the next 2 also 21–30, after 6 minutes everybody');
// the same ratio shares a number
$t = $rows; $t[2]['n'] = 40; $L2 = wql_build($t); ok($L2['rank'][1] === 1 && $L2['rank'][2] === 1 && $L2['rank'][3] === 2 && $L2['wait'][11] === 0 && $L2['wait'][12] === 120, 'two people with the same ratio share number 1; the people behind them move up one place');
// the day has not formed yet
$t = $rows; for ($e = 21; $e <= 40; $e++) $t[$e]['q'] = 6; $L3 = wql_build($t);
ok(!$L3['active'] && $L3['ranked'] === 20 && strpos($L3['why'], '20 of 40') === 0, 'only 20 of 40 have 10 queries: the ladder does not run yet');
$t = $rows; for ($e = 33; $e <= 40; $e++) $t[$e]['q'] = 6; $L4 = wql_build($t);
ok($L4['active'] && !isset($L4['wait'][35]) && !isset($L4['rank'][35]), '32 of 40 is enough (8 of 10); a person under 10 queries has no number and no wait');
$t = []; for ($e = 1; $e <= 40; $e++) $t[$e] = ['n' => 5, 'q' => 100, 'off' => 0]; $L5 = wql_build($t);
ok(!$L5['active'] && strpos($L5['why'], 'team ratio') !== false, 'team ratio 5%: the day has not formed, no ladder');
$t = $rows; for ($e = 31; $e <= 40; $e++) $t[$e]['off'] = 1; $L6 = wql_build($t);
ok($L6['active'] && $L6['working'] === 30 && !isset($L6['rank'][35]), 'people who are off are not counted and not ranked');
ok(!wql_build([1 => ['n' => 5, 'q' => 20, 'off' => 0], 2 => ['n' => 2, 'q' => 20, 'off' => 0]])['active'], 'a team under 10 ranked people never starts the ladder');

// the live state: switch, query mode, sales executives only, campaign queries counted
$GLOBALS['ROWS'] = []; for ($e = 1; $e <= 40; $e++) $GLOBALS['ROWS'][$e] = ['n' => 41 - $e, 'q' => 60, 'cq' => 40, 'off' => 0];
$GLOBALS['ROWS'][99] = ['n' => 90, 'q' => 60, 'cq' => 40, 'off' => 0];      // a Sales Head with many orders: not in the ladder
$GLOBALS['EXEC'] = range(1, 40); $GLOBALS['MODE'] = 'om'; $GLOBALS['SET'] = ['wq_ladder' => '0'];
ok(!wql_state($pdo, true)['active'] && wql_wait($pdo, 25) === 0 && wql_block_msg($pdo, 25, 5) === '', 'the emergency setting 0 stops it: nobody waits');
$GLOBALS['SET'] = []; $S = wql_state($pdo, true);
ok($S['active'] && $S['ranked'] === 40 && !isset($S['rank'][99]), 'no setting at all (the normal case): it runs in Open market, for sales executives only'); ok(wql_setting_on($pdo), 'it is on by itself: there is no on / off button');
ok($S['rank'][1] === 1 && wql_wait($pdo, 1) === 0 && wql_wait($pdo, 15) === 120 && wql_wait($pdo, 25) === 240 && wql_wait($pdo, 35) === 360 && wql_wait($pdo, 99) === 0 && wql_wait($pdo, 0) === 0, 'each person\'s wait by his number; a head or an admin never waits');
ok(wql_block_msg($pdo, 5, 2) === '' && wql_block_msg($pdo, 15, 119) !== '' && wql_block_msg($pdo, 15, 120) === '' && wql_block_msg($pdo, 25, 200) !== '' && wql_block_msg($pdo, 25, 240) === '' && wql_block_msg($pdo, 35, 359) !== '' && wql_block_msg($pdo, 35, 360) === '', 'a chat opens for 11–20 after 2 minutes, for 21–30 after 4, for the rest after 6');
$m = wql_block_msg($pdo, 15, 20); ok(strpos($m, 'number 15') !== false && strpos($m, 'in 100 s') !== false, 'the words say his number and the seconds left');
$GLOBALS['MODE'] = 'aa'; ok(!wql_state($pdo, true)['active'] && wql_wait($pdo, 35) === 0, 'in Auto assign (not Open market) the ladder does nothing');
$GLOBALS['MODE'] = 'om'; $GLOBALS['SET']['wq_ladder'] = '0'; ok(!wql_state($pdo, true)['active'], 'switched off again: nothing');
echo ($bad ? "$bad of $n FAILED\n" : "all $n passed\n"); exit($bad ? 1 : 0);
