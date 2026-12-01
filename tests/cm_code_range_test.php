<?php
// Offline check of the code rule over a date range (cm_code_range): the engine (cm_day) is stubbed with known days. Run: php tests/cm_code_range_test.php
$src = file_get_contents(dirname(__DIR__) . '/empmanagment/budget_cm.php');
if (!preg_match('/\nfunction cm_code_range\(.*?\n\}\n/s', $src, $m)) { echo "FAIL: cm_code_range not found\n"; exit(1); } eval($m[0]);
function cm_chart($p) { return ['codepct' => 70, 'nocode' => 50]; } function cm_offers($p) { return []; } function cm_boosts($p) { return []; }
function cm_web_code_on($p, $d) { return $d === '2026-11-28'; } function cm_code_limit($p, $d, $def) { return cm_web_code_on($p, $d) ? 65.0 : (float)$def; }
function cm_day($pdo, $day, $a = null, $b = null, $c = null) {
    $ln = function ($code, $price, $pct, $com) { return ['rule' => 'chart', 'pct' => $pct, 'price' => $price, 'com' => $com, 'code' => $code]; };
    if ($day === '2026-11-28')      // the rule is on: Ravi has 1 code in 3 orders, his 2 orders without a code are paid half (60 instead of 120 each); Asha reached the limit
        return ['error' => '', 'rows' => [['id' => 1, 'name' => 'Asha', 'orders' => 2, 'sales' => 4000, 'total' => 240, 'code_ok' => true, 'code_need' => 1, 'lines' => [$ln(true, 2000, 6, 120), $ln(false, 2000, 6, 120)]],
            ['id' => 2, 'name' => 'Ravi', 'orders' => 3, 'sales' => 6000, 'total' => 240, 'code_ok' => false, 'code_need' => 2, 'lines' => [$ln(true, 2000, 6, 120), $ln(false, 2000, 6, 60), $ln(false, 2000, 6, 60)]]]];
    return ['error' => '', 'rows' => [['id' => 2, 'name' => 'Ravi', 'orders' => 2, 'sales' => 4000, 'total' => 240, 'code_ok' => false, 'code_need' => 0, 'lines' => [$ln(false, 2000, 6, 120), $ln(false, 2000, 6, 120)]]]];   // the rule is off: nothing cut
}
$r = cm_code_range(new PDO('sqlite::memory:'), '2026-11-27', '2026-11-28'); $t = $r['text']; $bad = 0;
foreach (['cut' => 120, 'cut_orders' => 2, 'commission' => 720] as $k => $v) if ((float)$r[$k] !== (float)$v) { echo "FAIL: $k = {$r[$k]}, want $v\n"; $bad++; }
foreach (['TOTAL: sales 14,000 | commission paid 720 | cut by the code rule: 2 orders, 120', '2026-11-27 Fri | off (website orders exempt) | 70% | 4,000 | 240 | 0 / 1 | 0 | 0', '2026-11-28 Sat | ON | 65% | 10,000 | 480 | 1 / 1 | 2 | 120',
    'Ravi | 2 | 5 | 1 | 20% | 4 | 2 | 120 | 480', 'Asha | 1 | 2 | 1 | 50% | 1 | 0 | 0 | 240', 'Ravi | 2026-11-28 | 3 | 1 | 33% | 2 | 2 | 120 | 240'] as $w) if (strpos($t, $w) === false) { echo "FAIL: text lacks: $w\n"; $bad++; }
if ($bad) echo $t . "\n"; echo $bad ? "cm code range test: $bad problem(s)\n" : "cm code range test: ok\n"; exit($bad ? 1 : 0);
