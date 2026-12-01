<?php
// 🏷 Live tiles (Sales → Live): each order sits in the commission band the engine PAYS it in. An order sold at an offer price counts at the offer's % (6%), not at the chart's 2.8%.
// ct_slab_engine() reads the engine's own words for the order ("Offer 6%", "Chart 2.8%" …, cm_paid_day). Run: php tests/ct_slab_engine_test.php
$src = file_get_contents(__DIR__ . '/../empmanagment/api.php');
if (!preg_match('/function ct_slab_engine\(.*?\n}/s', $src, $m)) { echo "ct_slab_engine not found in api.php\n"; exit(1); }
eval($m[0]);
$n = 0; $bad = 0; function ok($c, $t) { global $n, $bad; $n++; if (!$c) { $bad++; echo "FAIL: $t\n"; } }
$ord = [
    'main:1' => [126.0, 'Offer 6%', 7], 'main:2' => [58.8, 'Chart 2.8%', 7], 'main:3' => [245.0, 'Chart 7%', 7], 'main:4' => [90.0, 'Chart 6%', 7], 'main:5' => [70.0, 'Chart 3.5%', 7],
    'main:6' => [63.0, 'Offer 6% + gel / attar / others · no code: half', 7], 'main:7' => [350.0, 'Offer 7%', 7], 'main:8' => [0.0, 'No ML', 7], 'main:9' => [80.0, 'Chart + add-on 30 ml', 7],
    'main:10' => [60.0, 'Offer 6%', 7], 'store:11' => [120.0, 'Offer 6%', 7], 'main:12' => [50.0, 'Birthday', 7], 'main:13' => [10.0, 'Chart 0%', 7],
];
ok(ct_slab_engine($ord, ['key' => 'main|1']) === [1, true, 6.0], 'an order sold at the offer price: the 6% band, marked as an offer order');
ok(ct_slab_engine($ord, ['key' => 'main|2']) === [2, false, 2.8], 'a chart order at the floor stays 2.8%');
ok(ct_slab_engine($ord, ['key' => 'main|3']) === [0, false, 7.0], 'chart 7% = the 7% band');
ok(ct_slab_engine($ord, ['key' => 'main|4']) === [1, false, 6.0], 'chart 6% = the 6% band, but not an offer order');
ok(ct_slab_engine($ord, ['key' => 'main|5']) === [3, false, 3.5], 'chart 3.5% = another band');
ok(ct_slab_engine($ord, ['key' => 'main|6']) === [1, true, 6.0], 'the notes after the % (gel on top, no code) do not change the band');
ok(ct_slab_engine($ord, ['key' => 'main|7']) === [0, true, 7.0], 'a 7% offer = the 7% band, and an offer order');
ok(ct_slab_engine($ord, ['key' => 'main|8']) === null && ct_slab_engine($ord, ['key' => 'main|9']) === null && ct_slab_engine($ord, ['key' => 'main|12']) === null, 'no plain % from the engine (no ML, add-on chart, birthday): the old chart reading is used');
ok(ct_slab_engine($ord, ['key' => 'main|10', 'mp' => 'myntra']) === [1, false, 6.0], 'a marketplace order paid a flat 6% is not an "offer price" order');
ok(ct_slab_engine($ord, ['key' => 'store|11']) === [1, true, 6.0], 'a website (store) order is found by its own key');
ok(ct_slab_engine($ord, ['key' => 'main|99']) === null && ct_slab_engine($ord, []) === null && ct_slab_engine([], ['key' => 'main|1']) === null, 'an order the engine does not know: the old reading');
ok(ct_slab_engine($ord, ['key' => 'main|13']) === [3, false, 0.0], '0% is not the 2.8% band');
// the wiring: only the Live page asks for the engine's bands; the snapshot falls back to the chart reading; the tiles get the offer orders and the day's flow
ok(substr_count($src, "\$GLOBALS['ct_slab_engine'] = true;") === 1 && strpos($src, "\$GLOBALS['ct_slab_engine'] = true;") < strpos($src, "if (\$day === \$today) ct_run(\$pdo, isset(\$_GET['refresh']));"), 'ct.tower switches the engine bands on before the snapshot is first built');
ok(strpos($src, '$__se !== null ? $__se[0] : ct_slab_bucket($slabFlash, $chartE, $x)') !== false, 'the snapshot falls back to the chart reading when the engine has no % for an order');
ok(strpos($src, "\$team['offer'] = ['q' => \$ofQ, 'c' => \$ofC") !== false && strpos($src, "\$S['team']['flow'] = hrms_memo('dw_flow1_'") !== false, 'the Live answer carries the offer-price orders and the day\'s flow');
$html = file_get_contents(__DIR__ . '/../sales.html');
ok(strpos($html, 'slabChips(t.slab_q, ofr ? ofr.q : null) + flowQ()') !== false && strpos($html, 'slabChips(t.slab_c, ofr ? ofr.c : null) + flowC()') !== false && strpos($html, '${flowBox()}<div data-dwbox>') !== false, 'the Query and Campaign tiles and the box under them draw the new numbers');
echo ($bad ? "$bad of $n FAILED\n" : "all $n passed\n"); exit($bad ? 1 : 0);
