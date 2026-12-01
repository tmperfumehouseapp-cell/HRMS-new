<?php
// Offline check of the "Why is this day's commission high?" report (cm_compare): the engine (cm_day) is stubbed with known days. Run: php tests/cm_compare_test.php
$src = file_get_contents(dirname(__DIR__) . '/empmanagment/budget_cm.php');
if (!preg_match('/\nfunction cm_compare\(.*?\n\}\n/s', $src, $m)) { echo "FAIL: cm_compare not found\n"; exit(1); } eval($m[0]);
function cm_chart($p) { return ['cols' => [7, 6.5], 'codepct' => 65, 'nocode' => 50]; } function cm_boosts($p) { return []; }
function cm_offers($p) { return [['id' => 3, 'ml' => 100, 'price' => 20000, 'pct' => 6]]; }
function cm_row_prices($ch, $ml) { return [25000.0, 22000.0]; }
function cm_day($pdo, $day, $a = null, $offers = null, $c = null) {
    // one person-day: sales, the commission by chart, by offer, the bonus extra, and the order's line
    $row = function ($id, $name, $sales, $chart, $offer, $extra, $bonus, $rule, $line) { return ['id' => $id, 'name' => $name, 'sales' => $sales, 'orders' => $sales ? 1 : 0, 'target' => 10000, 'chart_com' => $chart, 'offer_com' => $offer, 'x_com' => 0, 'extra' => $extra, 'tk_extra' => 0, 'tk_pct' => 0, 'fix_com' => 0,
        'bonus' => $bonus, 'bonus_rule' => $rule, 'boost' => '', 'code_ok' => true, 'total' => $chart + $offer + $extra, 'lines' => $sales ? [$line + ['key' => 'manual:' . $id, 'price' => $sales, 'code' => $id !== 2]] : []]; };   // Ravi (2) never has a code
    $ch = function ($pct, $sales) { return ['rule' => 'chart', 'pct' => $pct, 'com' => $sales * $pct / 100, 'paid' => $sales * $pct / 100]; };
    if ($day === '2026-11-28') {
        if ($offers === []) return ['error' => '', 'rows' => [$row(1, 'Asha', 20000, 600, 0, 60, 10, 'Saturday rule', $ch(3, 20000)), $row(2, 'Ravi', 10000, 500, 0, 0, 0, '', $ch(5, 10000))]];   // no offers: Asha's order falls to the chart's 3% -> 1,160 in all
        return ['error' => '', 'rows' => [$row(1, 'Asha', 20000, 0, 1200, 120, 10, 'Saturday rule', ['rule' => 'offer #3', 'pct' => 6, 'com' => 1200, 'paid' => 1200]), $row(2, 'Ravi', 10000, 500, 0, 0, 0, '', $ch(5, 10000))]];   // as it is: 1,820 (6.07%)
    }
    if ($day === '2026-11-25') return ['error' => '', 'rows' => [$row(1, 'Asha', 0, 0, 0, 0, 0, '', [])]];                                                    // a day with no sales is not in the average
    return ['error' => '', 'rows' => [$row(1, 'Asha', 10000, 500, 0, 0, 0, '', $ch(5, 10000)), $row(2, 'Ravi', 10000, 500, 0, 0, 0, '', $ch(5, 10000))]];   // usual: 5% of sales
}
$r = cm_compare(new PDO('sqlite::memory:'), '2026-11-28', 5); $t = $r['text']; $bad = 0;
$want = ['ideal' => 1500, 'extra' => 320, 'usual_pct' => 5.0, 'commission' => 1820.0, 'no_offers' => 1160, 'code_cut_missed' => 250];
foreach ($want as $k => $v) if ((float)$r[$k] !== (float)$v) { echo "FAIL: $k = {$r[$k]}, want $v\n"; $bad++; }
foreach (['beside the 4 selling days', 'EXTRA paid on this day: +320', 'With NO offers (price chart only) this day would pay: 1,160 | the offers cost: +660', 'Offers | 1,200 | 4.00% | 0.00% | +1,200',
    'Asha | 20,000 | 10,000 | 1,320 | 6.60% | 5.00% | +320 | +10% target bonus "Saturday rule" = 120; offers 1,200', 'Ravi | 10,000 | 10,000 | 500 | 5.00% | 5.00% | +0 | chart only', 'offer #3 (6%) | 1 | 20,000 | 1,200 | 6.00%',
    'Orders paid by an offer: 1 | the chart would pay LESS on 1 (the offer gives 600 more) | the chart would pay MORE on 0', 'offer #3 | 100 ml at 20,000 = 6% | 1 | 20,000 | 1,200 | 600 | +600 | 1 at 3% | 25,000=7% 22,000=6.5%', '<- this day',
    '7. THE CODE RULE   (limit: 65% of a person\'s orders must carry a code; below it an order without a code pays 50%)', 'If EVERY order counted (website orders too): reached 1 people | did not 1 people',
    'those 1 people have 1 orders without a code, paid 500 in full | by the rule they would pay 250 | NOT CUT today: 250', 'Ravi | 1 | 0 | 0% | no | 1 | 500 | 250', 'Asha | 1 | 1 | 100% | YES | 0 | 0 | 0 (reached the limit)',
    '0. SHORT ANSWER', '  +660 | Offers: packs sold below the chart price but paid a flat % (1 orders) - part 6', '  +250 | Code rule not applied: 1 orders without a code paid in full - part 7', '  +120 | Target bonus / boost / over-target extra (1 people) - part 9',
    'All of these together: +1,030 | with none of them the day would pay about 790', '8. COMMISSION TYPED BY HAND   (0 orders', 'target bonus "Saturday rule": 1 people, 120', 'Offers switched on: 0 | offers that paid on this day: 1'] as $w)
    if (strpos($t, $w) === false) { echo "FAIL: text lacks: $w\n"; $bad++; }
if ($bad || getenv("SHOW")) echo $t . "\n"; echo $bad ? "cm compare test: $bad problem(s)\n" : "cm compare test: ok\n"; exit($bad ? 1 : 0);
