<?php
// Offline check of the salary deductions (PT for everybody, PF per person, advances by hand). Run: php tests/salary_deduct_test.php
require dirname(__DIR__) . '/empmanagment/salary_deduct.php';
$bad = 0; $ck = function ($what, $got, $want) use (&$bad) { if ($got !== $want) { echo "FAIL: $what = " . json_encode($got) . ', want ' . json_encode($want) . "\n"; $bad++; } };
$cfg = ['pt' => 200.0, 'from' => '2026-11']; $sum = fn($a) => array_sum(array_column($a, 'amount')); $kinds = fn($a) => implode(',', array_column($a, 'kind'));
$ck('everybody pays PT', $kinds(sd_calc($cfg, [], [], '2026-12', 15000)), 'pt');
$ck('PT amount', $sum(sd_calc($cfg, [], [], '2026-12', 15000)), 200.0);
$ck('PT switched off for one person', sd_calc($cfg, ['pt_off' => 1], [], '2026-12', 15000), []);
$ck('PF only for those who have it', $kinds(sd_calc($cfg, ['pf' => 1800], [], '2026-12', 15000)), 'pt,pf');
$ck('PT + PF', $sum(sd_calc($cfg, ['pf' => 1800], [], '2026-12', 15000)), 2000.0);
$ck('nothing earned: no PT, no PF', sd_calc($cfg, ['pf' => 1800], [], '2026-12', 0), []);
$ck('a month before the start: no PT', sd_calc($cfg, ['pf' => 1800], [], '2026-10', 15000), []);
$ck('the first month counts', $kinds(sd_calc($cfg, [], [], '2026-11', 100)), 'pt');
$ck('PT set to 0: off for everybody', sd_calc(['pt' => 0.0, 'from' => '2026-11'], [], [], '2026-12', 15000), []);
// the owner's case (3 Dec): PF 2,400 + ESIC 150 + PT 200 = 2,750 cut; salary 22,000 + 1,500 extra pay - 2,750 = 20,750
$h = sd_calc($cfg, ['pf' => 2400, 'esic' => 150], [], '2026-11', 22000);
$ck('PT + PF + ESIC kinds', $kinds($h), 'pt,pf,esic'); $ck('PT + PF + ESIC', $sum($h), 2750.0); $ck('the pay', 22000 + 1500 - $sum($h), 20750.0);
$ck('ESIC only for those who have it', $kinds(sd_calc($cfg, ['esic' => 0], [], '2026-11', 22000)), 'pt');
$ck('nothing earned: no ESIC', sd_calc($cfg, ['esic' => 150], [], '2026-11', 0), []);
// PF as a % of the monthly salary: it follows the salary by itself, and wins over a typed amount
$p12 = sd_calc($cfg, ['pf_pct' => 12, 'pf' => 999], [], '2026-12', 22000, 22000); $ck('12% of 22,000', $sum($p12), 200.0 + 2640.0); $ck('the label says the %', $p12[1]['label'], 'Provident Fund (PF) 12% of ₹22,000');
$ck('salary raised: the PF follows', $sum(sd_calc($cfg, ['pf_pct' => 12], [], '2026-12', 25000, 25000)), 200.0 + 3000.0);
$ck('a short month still cuts 12% of the monthly salary', $sum(sd_calc($cfg, ['pf_pct' => 12], [], '2026-12', 11000, 22000)), 200.0 + 2640.0);
$ck('% with no salary on the profile: no PF', $kinds(sd_calc($cfg, ['pf_pct' => 12], [], '2026-12', 5000, 0)), 'pt');
$ck('no %: the typed amount stands', $sum(sd_calc($cfg, ['pf' => 2400], [], '2026-12', 22000, 22000)), 2600.0);
$adv = [['id' => 7, 'kind' => 'advance', 'on_date' => '2026-12-05', 'amount' => '5000.00', 'reason' => 'festival'], ['id' => 8, 'kind' => 'other', 'on_date' => '2026-12-09', 'amount' => '300', 'reason' => 'Uniform']];
$o = sd_calc($cfg, [], $adv, '2026-12', 15000);
$ck('advance + other + PT', $sum($o), 5500.0); $ck('labels', implode(' | ', array_column($o, 'label')), 'Professional Tax (PT) | Advance — festival | Uniform');
$ck('the advance keeps its id and day', [$o[1]['id'], $o[1]['date']], [7, '2026-12-05']);
$ck('an advance is cut even with nothing earned', $sum(sd_calc($cfg, [], $adv, '2026-12', 0)), 5300.0);
// 💵 the advance ledger (owner 4 Dec): given waits as a balance, a cut lowers it and is cut from that month's salary
$ck('advance balance', sd_adv_balance([['kind' => 'given', 'amount' => '10000'], ['kind' => 'cut', 'amount' => '3000'], ['kind' => 'given', 'amount' => '500']]), 7500.0);
$ck('nothing given: no balance', sd_adv_balance([]), 0.0);
$ac = sd_calc($cfg, [], [['id' => 3, 'kind' => 'adv_cut', 'on_date' => '2026-12-31', 'amount' => '3000', 'reason' => 'Dec salary']], '2026-12', 15000);
$ck('an advance cut comes out of the salary', $sum($ac), 3200.0); $ck('its label', $ac[1]['label'], 'Advance cut — Dec salary');
$sd = file_get_contents(dirname(__DIR__) . '/empmanagment/salary_deduct.php'); if (strpos($sd, "FROM salary_advances WHERE kind = 'cut'") === false) { echo "FAIL: the salary does not read the advance cuts\n"; $bad++; }
// the salary engine cuts them last and never goes below zero
$api = file_get_contents(dirname(__DIR__) . '/empmanagment/api.php');
foreach (["sd_items(\$pdo, (int)\$empId, (string)\$month, (float)\$earned, (float)\$monthly)", "\$netPay = max(0, round(\$netPay - \$dedTotal, 2));", "'deductions' => \$dedItems", "case 'salary_deduct.list':"] as $w) if (strpos($api, $w) === false) { echo "FAIL: api.php lacks: $w\n"; $bad++; }
// owner 2 Dec: PT / PF are counted from November 2026 (the month being settled), not from December
$src = file_get_contents(dirname(__DIR__) . '/empmanagment/salary_deduct.php'); if (strpos($src, "setting_get(\$pdo, 'salary_deduct_from', '2026-11')") === false) { echo "FAIL: the first month is not November 2026\n"; $bad++; }
echo $bad ? "salary deduct test: $bad problem(s)\n" : "salary deduct test: ok\n"; exit($bad ? 1 : 0);
