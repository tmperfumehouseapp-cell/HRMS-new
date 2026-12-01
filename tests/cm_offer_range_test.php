<?php
// Offline check of the offers over a date range (cm_offer_range): the engine (cm_day) and the price chart are stubbed. Run: php tests/cm_offer_range_test.php
$src = file_get_contents(dirname(__DIR__) . '/empmanagment/budget_cm.php');
if (!preg_match('/\nfunction cm_offer_range\(.*?\n\}\n/s', $src, $m)) { echo "FAIL: cm_offer_range not found\n"; exit(1); } eval($m[0]);
function cm_chart($p) { return ['cols' => [7, 6, 3]]; } function cm_boosts($p) { return []; }
function cm_offers($p) { return [['id' => 5, 'ml' => 250, 'price' => 2499, 'pct' => 6]]; }
function cm_row_prices($ch, $ml) { return [2940.0, 2750.0, 2570.0]; }                                   // 250 ml: 2,940 = 7%, 2,750 = 6%, 2,570 = 3%
function cm_pct($ch, $ml, $gross) { return $gross >= 2940 ? 7.0 : ($gross >= 2750 ? 6.0 : ($gross >= 2570 ? 3.0 : 2.8)); }   // below the lowest price: the floor 2.8%
function cm_day($pdo, $day, $a = null, $b = null, $c = null) {
    $ln = function ($rule, $ml, $price, $pct, $com) { return ['rule' => $rule, 'ml' => $ml, 'price' => $price, 'pct' => $pct, 'com' => $com, 'paid' => $com, 'code' => true]; };
    // each day: two offer orders at 2,500 (6% = 150; one of them without a code at half = 75), one chart order at 3,000 (7% = 210) and one marketplace order (left out)
    return ['error' => '', 'rows' => [['id' => 1, 'name' => 'Asha', 'lines' => [$ln('offer #5', 250, 2500, 6, 150), $ln('offer #5', 250, 2500, 6, 75), $ln('chart', 250, 3000, 7, 210), $ln('offer marketplace Myntra', 0, 700, 6, 42)]]]];
}
$r = cm_offer_range(new PDO('sqlite::memory:'), '2026-11-27', '2026-11-28'); $t = $r['text']; $bad = 0;
// the chart would pay the two offer orders 2.8%: 70 with a code, 35 without = 105 a day; the offer pays 225 -> costs 120 a day, 240 in the two days
foreach (['offer_orders' => 4, 'offer_paid' => 450, 'chart_would' => 210, 'cost' => 240] as $k => $v) if ((float)$r[$k] !== (float)$v) { echo "FAIL: $k = {$r[$k]}, want $v\n"; $bad++; }
foreach (['ALL ORDERS: 6 | sales 16,000 | commission 870', 'PAID BY AN OFFER: 4 orders (67% of the orders) | sales 10,000 | average order 2,500 | the offers paid 450 = 4.50%', 'THE OFFERS COST: +240', 'PAID BY THE PRICE CHART: 2 orders | sales 6,000 | average order 3,000 | commission 420 = 7.00%',
    'offer #5 | 250 ml at 2,499 = 6% | 2,750 | 251 | 2 | 4 | 2,500 | 10,000 | 450 | 210 | +240 | 4 at 2.8%', '2,500 - 2,999 | 4 | 67% | 10,000 | 450 | 4.50% | 4 (100%) | +240', '3,000 - 3,999 | 2 | 33% | 6,000 | 420 | 7.00% | 0 (0%) | +0', '2026-11-28 Sat | 3 | 2 (67%) | 225 | 105 | +120'] as $w)
    if (strpos($t, $w) === false) { echo "FAIL: text lacks: $w\n"; $bad++; }
if ($bad) echo $t . "\n"; echo $bad ? "cm offer range test: $bad problem(s)\n" : "cm offer range test: ok\n"; exit($bad ? 1 : 0);
