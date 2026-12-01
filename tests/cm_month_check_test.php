<?php
// Offline check of the month's orders check (cm_month_check): an order paid twice and an order paid far above the chart must be found. Run: php tests/cm_month_check_test.php
$src = file_get_contents(dirname(__DIR__) . '/empmanagment/budget_cm.php');
if (!preg_match('/\nfunction cm_month_check\(.*?\n\}\n/s', $src, $m)) { echo "FAIL: cm_month_check not found\n"; exit(1); } eval($m[0]);
function cm_chart($p) { return ['cols' => [7, 6.5, 6]]; } function cm_offers($p) { return [['id' => 1, 'pct' => 6]]; } function cm_boosts($p) { return []; }
function cm_day($pdo, $day, $a = null, $b = null, $c = null) {
    $ln = function ($key, $order, $rule, $price, $com, $fixed = 0) { return ['key' => $key, 'order' => $order, 'rule' => $rule, 'pct' => 7, 'price' => $price, 'com' => $com, 'paid' => $com] + ($fixed ? ['fixed' => 1] : []); };
    if ($day === '2026-11-27') return ['error' => '', 'rows' => [['id' => 1, 'name' => 'Asha', 'total' => 350, 'lines' => [$ln('manual:1', 'TM1', 'chart', 2000, 140), $ln('manual:2', 'TM2', 'chart', 3000, 210)]]]];
    // the next day TM2 is paid AGAIN to Ravi (140), TM3 is paid 20% of its price, TM4 has no ML, TM5 was typed by hand
    return ['error' => '', 'rows' => [['id' => 2, 'name' => 'Ravi', 'total' => 640, 'lines' => [$ln('manual:2', 'TM2', 'chart', 2000, 140), $ln('manual:3', 'TM3', 'chart', 1000, 200), $ln('manual:4', 'TM4', 'no ML', 500, 0), $ln('manual:5', 'TM5', 'chart', 1000, 300, 1)]]]];
}
$r = cm_month_check(new PDO('sqlite::memory:'), '2026-11-27', '2026-11-28'); $t = implode("\n", $r['lines']); $bad = 0;
foreach (['orders' => 6, 'total' => 990.0, 'dups' => 1, 'dup_amount' => 140.0, 'high' => 1] as $k => $v) if ((float)$r[$k] !== (float)$v) { echo "FAIL: $k = {$r[$k]}, want $v\n"; $bad++; }
if ((float)$r['days']['2026-11-28']['total'] !== 640.0) { echo "FAIL: the day total of the 28th\n"; $bad++; }
foreach (['Orders counted MORE THAN ONCE: 1 | paid again: 140', '! TM2 | counted 2 times | Asha 2026-11-27 210 ; Ravi 2026-11-28 140', 'Orders paid above 8% of their price (the chart and the offers stop at 7%): 1', '! Ravi | 2026-11-28 | TM3 | price 1,000 | paid 200 = 20.0% | chart',
    'no ML 1 (sales 500)', 'Orders with a commission typed by hand: 1 | 300'] as $w) if (strpos($t, $w) === false) { echo "FAIL: text lacks: $w\n"; $bad++; }
if ($bad) echo $t . "\n"; echo $bad ? "cm month check test: $bad problem(s)\n" : "cm month check test: ok\n"; exit($bad ? 1 : 0);
