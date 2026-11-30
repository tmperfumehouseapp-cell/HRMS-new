<?php
// Offline check of the "Why is this day's commission high?" report (cm_compare): the engine (cm_day) is stubbed with known days. Run: php tests/cm_compare_test.php
$src = file_get_contents(dirname(__DIR__) . '/empmanagment/budget_cm.php');
if (!preg_match('/\nfunction cm_compare\(.*?\n\}\n/s', $src, $m)) { echo "FAIL: cm_compare not found\n"; exit(1); } eval($m[0]);
function cm_chart($p) { return []; } function cm_offers($p) { return []; } function cm_boosts($p) { return []; }
function cm_day($pdo, $day, $a = null, $b = null, $c = null) {
    $row = function ($id, $name, $sales, $chart, $extra, $bonus, $rule) { return ['id' => $id, 'name' => $name, 'sales' => $sales, 'orders' => $sales ? 2 : 0, 'target' => 10000, 'chart_com' => $chart, 'offer_com' => 0, 'x_com' => 0, 'extra' => $extra, 'tk_extra' => 0, 'tk_pct' => 0, 'fix_com' => 0, 'bonus' => $bonus, 'bonus_rule' => $rule, 'boost' => '', 'code_ok' => true, 'total' => $chart + $extra,
        'lines' => $sales ? [['rule' => 'chart', 'pct' => 5, 'price' => $sales, 'com' => $chart, 'paid' => $chart, 'code' => true]] : []]; };
    if ($day === '2026-11-28') return ['error' => '', 'rows' => [$row(1, 'Asha', 20000, 1000, 500, 50, 'Saturday rule'), $row(2, 'Ravi', 10000, 500, 0, 0, '')]];   // 30,000 sales, 2,000 commission (6.67%)
    if ($day === '2026-11-25') return ['error' => '', 'rows' => [$row(1, 'Asha', 0, 0, 0, 0, '')]];                                                              // a day with no sales is not in the average
    return ['error' => '', 'rows' => [$row(1, 'Asha', 10000, 500, 0, 0, ''), $row(2, 'Ravi', 10000, 500, 0, 0, '')]];                                          // usual: 5% of sales
}
$r = cm_compare(new PDO('sqlite::memory:'), '2026-11-28', 5); $t = $r['text']; $bad = 0;
$want = ['ideal' => 1500, 'extra' => 500, 'usual_pct' => 5.0, 'commission' => 2000.0];
foreach ($want as $k => $v) if ((float)$r[$k] !== (float)$v) { echo "FAIL: $k = {$r[$k]}, want $v\n"; $bad++; }
foreach (['beside the 4 selling days', 'EXTRA paid on this day: +500', 'Target bonus / boost / over-target extra | 500', 'Asha | 20,000 | 10,000 | 1,500 | 7.50% | 5.00% | +500 | +50% target bonus "Saturday rule" = 500', 'Ravi | 10,000 | 10,000 | 500 | 5.00% | 5.00% | +0 | chart only', 'chart 5% | 2 | 30,000 | 1,500 | 5.00%', '<- this day'] as $w)
    if (strpos($t, $w) === false) { echo "FAIL: text lacks: $w\n"; $bad++; }
if ($bad) echo $t . "\n"; echo $bad ? "cm compare test: $bad problem(s)\n" : "cm compare test: ok\n"; exit($bad ? 1 : 0);
