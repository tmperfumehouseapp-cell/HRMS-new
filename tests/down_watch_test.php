<?php
// 🚦 Down watch (empmanagment/down_watch.php): each person's average worked day from the saved Live day rows, the lowest-N watch list, who may open it. Small stand-ins for api.php.
class JrOut extends Exception { public $data; public $http; function __construct($d, $c) { parent::__construct('jr'); $this->data = $d; $this->http = $c; } }
function json_response($d, int $c = 200): void { throw new JrOut($d, $c); }
function require_auth(): array { return $GLOBALS['AUTH']; }
function setting_get($pdo, $k, $d = null) { return $GLOBALS['SET'][$k] ?? $d; }
function setting_set($pdo, $k, $v): void { $GLOBALS['SET'][$k] = $v; $GLOBALS['SAVED'][] = $k; }
function biz_today($pdo): string { return '2026-12-01'; }
function qb_ok($pdo, array $auth): bool { return ($auth['role'] ?? '') === 'Admin'; }
function qa_cut($pdo): string { return '2026-11-21'; }      // campaign queries are counted like today from the 21st
function rating_emps($pdo): array { $o = []; foreach ([1, 2, 3, 4, 5, 8] as $e) $o[$e] = ['department_name' => 'Sales Executive', 'designation' => '']; $o[7] = ['department_name' => 'Sales Head', 'designation' => '']; return $o; }      // 6 has left the team, 7 is a head
function sales_role_kind($d, $g = '') { return stripos((string)$d, 'head') !== false ? 'head' : 'executive'; }
function cp_day_rows($pdo, $day) { $GLOBALS['BUILT'][] = $day; return [9 => ['off' => 0, 'n' => 10, 's' => 30000, 'q' => 40, 'qo' => 10]]; }      // 9 is not in the sales team
$pdo = new PDO("sqlite::memory:"); $n = 0; $bad = 0; function ok($c, $m) { global $n, $bad; $n++; if (!$c) { $bad++; echo "FAIL: $m\n"; } }
function call($act, $auth, $get = []) { global $pdo; $GLOBALS['AUTH'] = $auth; $_GET = $get; $action = $act;
    try { require __DIR__ . '/../empmanagment/down_watch.php'; } catch (JrOut $o) { return [$o->http, json_decode(json_encode($o->data), true)]; } return [0, null]; }
$ADMIN = ['role' => 'Admin'];
// 12 saved closed days (19–30 Nov). 1 = strong, 2 = weak, 3 = middle, 4 = off on half the days, 5 = a new joiner (3 days), 6 = left, 7 = a head. Person 1 gets 100 campaign queries a day; on the 29th and 30th he sells half as much.
$SET = [];
for ($i = 19; $i <= 30; $i++) {
    $rows = [1 => ['off' => 0, 'n' => $i >= 29 ? 10 : 20, 's' => $i >= 29 ? 26000 : 52000, 'q' => 60, 'cq' => 100, 'qo' => $i >= 29 ? 9 : 18], 2 => ['off' => 0, 'n' => 4, 's' => 8000, 'q' => 40, 'qo' => 4], 3 => ['off' => 0, 'n' => 8, 's' => 19200, 'q' => 40, 'qo' => 8],
        4 => ['off' => $i % 2, 'n' => $i % 2 ? 0 : 6, 's' => $i % 2 ? 0 : 15000, 'q' => $i % 2 ? 0 : 30, 'qo' => $i % 2 ? 0 : 6], 6 => ['off' => 0, 'n' => 1, 's' => 2000, 'q' => 20, 'qo' => 1], 7 => ['off' => 0, 'n' => 3, 's' => 6000, 'q' => 2, 'qo' => 0],
        8 => $i <= 24 ? ['off' => 0, 'n' => 0, 's' => 0, 'q' => 0, 'qo' => 0] : ['off' => 0, 'n' => 6, 's' => 14400, 'q' => 30, 'qo' => 6]];      // 8 was at work but not selling until the 24th
    if ($i >= 28) $rows[5] = ['off' => 0, 'n' => 5, 's' => 12000, 'q' => 25, 'qo' => 5];
    $SET['cp_d_2026-11-' . $i] = json_encode(['at' => time() - 100, 'rows' => $rows]);
}
$GLOBALS['SET'] = $SET; $GLOBALS['BUILT'] = []; $GLOBALS['SAVED'] = [];

[$c] = call('dw.board', ['role' => 'Employee']); ok($c === 403, 'a salesperson cannot open it');
[$c, $b] = call('dw.board', $ADMIN);
ok($c === 200 && $b['day'] === '2026-12-01' && !isset($b['exp']), 'today is answered');
ok($b['window'] === ['2026-11-01', '2026-11-30'], 'the average looks at the 30 days before the day');
$P = $b['people'];
ok($P['1']['days'] === 12 && $P['1']['sales'] === 47667 && $P['1']['orders'] == 18.3 && $P['1']['conv'] == 27.5 && $P['1']['ticket'] === 2600, 'average worked day of the strong person');
ok($P['1']['d5'] === 5 && $P['1']['q5'] === 800 && $P['1']['c5'] == 10.0, 'his own line = all orders ÷ all queries of his LAST 5 working days (80 ÷ 800)');
ok($P['1']['d30'] === 10 && $P['1']['c30'] == 11.3, 'the 30-day figure uses only the days from the cut-over (180 ÷ 1600)');
ok($P['4']['d5'] === 5 && $P['4']['c5'] == 20.0, 'days off are skipped: the last 5 WORKING days (30 ÷ 150)');
ok($P['5']['d5'] === 3 && $P['5']['c5'] == 20.0, 'a new joiner with 3 days and 75 queries already has a line');
ok(!isset($P['1']['raw']), 'working fields are not sent');
// 💰 collection: 1 sells ₹52,000 a day and ₹26,000 on the last two days; 2 ₹8,000; 3 ₹19,200; 4 ₹15,000 on his 6 worked days; 8 ₹14,400 on 6 days; 5 ₹12,000 on 3 days
ok($P['1']['sd5'] === 5 && $P['1']['s5'] === 41600 && $P['1']['sd20'] === 12 && $P['1']['s20'] === 47667, 'collection a day: his last 5 worked days (208,000 ÷ 5) and the last 20 closed days (572,000 ÷ 12)');
ok($P['4']['s5'] === 15000 && $P['4']['sd20'] === 6, 'days off are not counted in the collection a day');
ok($b['team']['s20'] === 21780 && $b['team']['s5'] > 0, 'the team: rupees per person per worked day (1,110,800 ÷ 51 worked person-days)');
ok($b['best']['sids20'] === [1, 3, 4] && $b['best']['s20'] === 27289, 'best 3 by collection of 20 days: 1, 3, 4 (5 has only 3 worked days) → their average');
ok($b['best']['sids5'] === [1, 3, 4] && $b['best']['s5'] === 25267, 'best 3 by collection of the last 5 worked days');
ok($P['1']['d20'] === 10 && $P['1']['q20'] === 1600 && $P['1']['c20'] == 11.3, 'the 20-day figure: the last 20 closed days, from the cut-over (180 ÷ 1600)');
ok($b['team']['c20'] !== null, 'the team has a 20-day line too');
ok($b['best']['ids20'] === [3, 1, 2] && $b['best']['c20'] == 13.8 && $b['best']['id20'] === 3, 'best 3 of 20 days = the three highest among people with a real load: 3 (20%), 1 (11.3%), 2 (10%) → average 13.8; 4, 5 and 8 also have 20% but hold under half the average load (234)');
ok($b['best']['ids5'] === [3, 4, 8] && $b['best']['c5'] == 20.0, 'best 3 of the last 5 working days, same rule (5 has 20% on only 75 queries: not counted)');
$two = dw_best([1 => ['c20' => 10.0, 'q20' => 100, 'c5' => null, 'q5' => 0], 2 => ['c20' => 20.0, 'q20' => 100, 'c5' => null, 'q5' => 0]]); ok($two['ids20'] === [2, 1] && $two['c20'] == 15.0 && $two['ids5'] === [], 'only two people qualify: the average of those two');
$solo = dw_best([7 => ['c20' => null, 'q20' => 0, 'c5' => null, 'q5' => 0]]); ok($solo['id20'] === 0 && $solo['c20'] === null && $solo['ids20'] === [], 'nobody qualifies: no best');
ok($b['team']['c5'] !== null && $b['team']['c5'] < 20 && $b['team']['c30'] !== null, 'the team line is there');
ok($P['4']['days'] === 6 && $P['4']['sales'] === 15000, 'days off are not counted in the average');
ok(!isset($P['6']), 'a person who left is not shown');
ok($P['5']['days'] === 3 && $P['5']['watch'] === 0, 'a new joiner (under 10 worked days) is not on the watch list');
ok(!isset($P['7']), 'a head is not shown');
ok($P['8']['days'] === 6 && $P['8']['sales'] === 14400, 'a day with no order and no query is not a worked day');
ok($P['2']['watch'] === 1 && $P['3']['watch'] === 2 && $P['1']['watch'] === 3, 'the lowest person is number 1 on the watch list');
ok(count($GLOBALS['BUILT']) === 3 && $b['days'] === 15, 'at most 3 missing days are worked out in one call; the saved ones are simply read');
ok(count(array_filter($GLOBALS['SAVED'], function ($k) { return strpos($k, 'cp_d_') === 0; })) === 3, 'a worked-out day is saved like the Team board saves it');
ok(!in_array('2026-12-01', $GLOBALS['BUILT'], true), 'today is never part of the average');

// the list keeps only the lowest N
$pp = []; for ($e = 1; $e <= 30; $e++) $pp[$e] = ['days' => 20, 'sales' => 10000 + $e * 1000, 'orders' => 4 + $e / 10, 'conv' => 15 + $e / 2, 'ticket' => 2300 + $e, 'watch' => 0];
$w = dw_watch($pp); $on = array_filter($w, function ($p) { return $p['watch'] > 0; });
ok(count($on) === 20 && $w[1]['watch'] === 1 && $w[20]['watch'] === 20 && $w[21]['watch'] === 0, '20 people on the list, ordered from the lowest');

// a closed day: everything is compared with the whole day
$GLOBALS['SET'] = $SET;
[$c, $b] = call('dw.board', $ADMIN, ['date' => '2026-11-30']); ok($c === 200 && $b['window'][1] === '2026-11-29' && $b['people']['1']['days'] === 11, 'a past day looks at its own 30 days before');
[$c, $b] = call('dw.board', $ADMIN, ['date' => '2027-01-01']); ok($b['day'] === '2026-12-01', 'a future date falls back to today');
[$c] = call('dw.nothing', $ADMIN); ok($c === 404, 'unknown action');
echo ($bad ? "$bad of $n FAILED\n" : "all $n passed\n"); exit($bad ? 1 : 0);
