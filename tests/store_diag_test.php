<?php
// Offline check of the store check's text (budget_store_diag_lines): held-back commission, a bill number twice, a bill paid far above the chart. Run: php tests/store_diag_test.php
$src = file_get_contents(dirname(__DIR__) . '/empmanagment/budget.php');
if (!preg_match('/\n    function budget_store_diag_lines\(.*?\n    \}\n/s', $src, $m)) { echo "FAIL: budget_store_diag_lines not found\n"; exit(1); } eval($m[0]);
function cm_pct($ch, $ml, $gross) { return 3.0; }      // the price chart alone would pay 3% for the offer bill
$b = function ($no, $day, $emp, $name, $total, $com, $wait = 0, $rule = 'chart', $pct = 6, $code = true, $real = true) { return ['bill_id' => (int)preg_replace('/\D/', '', $no), 'bill_no' => $no, 'day' => $day, 'ml' => 250, 'emp_id' => $emp, 'employee_id' => $real ? $emp : 0, 'name' => $name, 'code' => $code, 'total' => $total, 'pct' => $pct, 'rule' => $rule, 'com' => $com, 'com_wait' => $wait, 'pooled' => $emp === 1, 'src' => 'new_pos']; };
$r = ['no_ml' => 1, 'unpriced' => 0, 'bills' => [
    $b('B1', '2026-11-01', 1, 'Store One', 2000, 120), $b('B2', '2026-11-01', 1, 'Store One', 3000, 0, 180),            // B2: the follow-up is not done, 180 is held back
    $b('B3', '2026-11-02', 2, 'Store Two', 1000, 200, 0, 'chart', 20, false), $b('B3', '2026-11-02', 2, 'Store Two', 500, 0, 0, 'no ML', null, false),   // B3 twice; the first is paid 20%
    $b('B4', '2026-11-02', 9, 'Guest', 1000, 60, 0, 'chart', 6, true, false), $b('B5', '2026-11-02', 1, 'Store One', 2000, 120, 0, 'offer', 6)]];        // B5: an offer pays 6% (120), the chart alone would pay 3% (60)                                              // billed by somebody who is not an employee
$o = budget_store_diag_lines($r, ['cols' => [7, 6]], [], 1, '2026-11-01', '2026-11-02'); $t = implode("\n", $o['lines']); $bad = 0;
foreach (['total' => 500.0, 'held' => 180.0, 'bills' => 6] as $k => $v) if ((float)$o[$k] !== (float)$v) { echo "FAIL: $k = {$o[$k]}, want $v\n"; $bad++; }
if ((float)((array)$o['people'])['1'] !== 240.0 || (float)((array)$o['days'])['2026-11-02'] !== 380.0) { echo "FAIL: the per-person / per-day amounts\n"; $bad++; }
foreach (['6 bills | sales 9,500 | commission 500 = 5.26% of sales | bills with a code 4 (67%)', 'HELD BACK for a follow-up that is not done: 1 bills, 180', 'Store One | yes | 3 | 3 | 7,000 | 240 | 3.43% | 180',
    '-- Store One: HOW THE 420 IS MADE', '   chart 6% | 2 | 5,000 | 300 | 6.00% | 300 | +0', '   offer 6% | 1 | 2,000 | 120 | 6.00% | 60 | +60', '   TOTAL | 3 | 7,000 | 420 | 6.00% | 360 | +60   | at a flat 6% of the sales it would be 420', 'Guest (NOT in the employee list) | no | 1 | 1 | 1,000 | 60',
    'the same bill number twice: 1 | B3 (500, 2026-11-02)', 'Bills paid above 8% of their amount: 1', '! bill B3 | 2026-11-02 | Store Two | 1,000 | paid 200 = 20.0% | chart 20%', 'Bills that pay nothing at all: 1 (sales 500)', 'not in the employee list: 1', '2026-11-01 Sun | 2 | 5,000 | 120 | 2.40% | 180 | new billing'] as $w)
    if (strpos($t, $w) === false) { echo "FAIL: text lacks: $w\n"; $bad++; }
if ($bad) echo $t . "\n"; echo $bad ? "store diag test: $bad problem(s)\n" : "store diag test: ok\n"; exit($bad ? 1 : 0);
