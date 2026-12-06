<?php
/**
 * budget_cm.php — TOTAL BUDGETING's commission engine. Moved here, unchanged, from the Boss Engine file (boss2.php): the calculation is the same, line for line.
 * It needs nothing from the Boss Engine any more: api.php, budget.php and the Commission pages load THIS file.
 * Keep it in the SAME folder as api.php. PHP 7.4 safe.
 *
 *   Part 1  the calculation (cm_chart, cm_pct, cm_offers, cm_day, cm_paid_day, cm_recount … 34 functions)
 *   Part 2  the actions of the Commission screens:  budget.cm_view · cm_recount · cm_fix · cm_chart_save · cm_offer_add · cm_offer_stop · cm_offer_addons ·
 *           cm_addons_set · cm_bday_save · cm_boost_add · cm_boost_stop       (Admin, HR, or a role with the Commission / Commission rules tick)
 *           The old names (bd.b2_cm_*) still answer through the same code, so a page kept open in a browser does not break.
 */
if (!function_exists('cm_day')) {

function cm_now() { return date('Y-m-d H:i:s'); }
/** the change is written in the same history as before (bd_log), when that table is there */
function cm_log($kind, $ref, $detail, $actor = 'Total Budgeting') {
    global $pdo;
    try { $pdo->prepare("INSERT INTO bd_log (at, actor, kind, ref, detail) VALUES (?,?,?,?,?)")->execute([cm_now(), mb_substr((string)$actor, 0, 80), $kind, mb_substr((string)$ref, 0, 40), mb_substr((string)$detail, 0, 400)]); } catch (Throwable $e) {}
}

/* ============================== Commission 2: pricing ML by ML, offers, results, 10-day recount ==============================
 * A separate, PREVIEW-ONLY engine. It reads the orders through the HRMS functions (coach_sales_load, sales_target_fn) and works out
 * what each salesperson would earn with the new rules. It never pays, charges or changes anything the old engine shows.
 *   - Price → % : the order's price (before the prepaid 2% discount: that discount is the company's cost) goes to the NEAREST price column
 *     of its ML row. At or above the midpoint of two column prices = the higher %. Below the last column = the floor %.
 *   - An OFFER (ML + price + %, set by hand, with dates) wins over the chart: an order of that ML within +-window rupees of the offer
 *     price pays the offer's flat %.  No offer matches = the chart.
 *   - Code rule: when the day's code share reaches codepct, every order pays full; otherwise an order without a code pays nocode% of its commission.
 *   - Over target: +30% sales -> +30% extra on the chart commission, +40% -> +40%, +60% -> +50%; never above bonus_max. Offer orders are flat (no extra).
 *   - The commission base of a prepaid order is its price before the prepaid discount.
 */
/* Seeding from the old chart: old columns 7/6.5/6/4/3.5/3 -> new 7/6.5/6/5/4/3. The 5% price is NOT invented (left blank); the old 3.5% column is dropped. */
function cm_default_chart(PDO $pdo) {
    $rows = [];
    if (function_exists('ml_slab_get')) { try { $o = ml_slab_get($pdo); foreach ((array)($o['rows'] ?? []) as $r) { $p = array_pad(array_map('floatval', (array)$r['p']), 6, 0); $rows[] = ['ml' => (int)$r['ml'], 'p' => [$p[0], $p[1], $p[2], 0, $p[3], $p[5]]]; } } catch (Throwable $e) {} }
    return ['v' => 1, 'cols' => [7, 6.5, 6, 5, 4, 3], 'rows' => $rows, 'floor' => 2.8, 'codepct' => 70, 'nocode' => 50, 'prepaid' => 2, 'window' => 110,
        'tiers' => [[30, 30], [40, 40], [60, 50]], 'bonus_max' => 50, 'reviewed' => 0, 'seeded' => count($rows) ? 1 : 0, 'updated_at' => '', 'updated_by' => ''];
}
function cm_chart(PDO $pdo) {
    $d = cm_default_chart($pdo);
    $s = function_exists('setting_get') ? json_decode((string)setting_get($pdo, 'cm_chart', ''), true) : null;
    $c = (!is_array($s) || empty($s['rows'])) ? $d : array_merge($d, $s);      // the commission RULES (code limit, no-code share, prepaid, over-target steps, floor) live here
    $c['window'] = 110;      // an offer applies to orders within +-110 rupees of its price (a chart saved earlier still carried window = 20 and overrode the default)
    // the PRICES live only in the Price Chart (Learn & Setup → Pricing): once it is unified, the engine reads its columns and rows from there, there is no second price table
    if (function_exists('pc_perfume') && function_exists('setting_get') && (string)setting_get($pdo, 'price_unify_v1', '') === '1') { $pc = pc_perfume($pdo); if (!empty($pc['rows'])) { $c['cols'] = array_map('floatval', $pc['cols']); $c['rows'] = $pc['rows']; } }
    return $c;
}
/** the chart sent from the Pricing tab -> [clean chart | null, error] */
function cm_chart_clean(array $in, array $cur) {
    $rows = []; $seen = [];
    foreach ((array)($in['rows'] ?? []) as $r) {
        $ml = (int)($r['ml'] ?? 0); if ($ml <= 0 && !array_sum(array_map('floatval', (array)($r['p'] ?? [])))) continue;   // an empty new row is ignored
        if ($ml <= 0 || $ml > 5000) return [null, 'Every row needs an ML between 1 and 5000.'];
        if (isset($seen[$ml])) return [null, $ml . ' ml is in the chart twice.']; $seen[$ml] = 1;
        $p = array_map(function ($v) { return round((float)$v, 2); }, array_slice(array_values((array)($r['p'] ?? [])), 0, 6)); $p = array_pad($p, 6, 0);
        $rows[] = ['ml' => $ml, 'p' => $p];
    }
    if (!$rows) return [null, 'The chart has no ML rows.'];
    usort($rows, function ($a, $b) { return $a['ml'] <=> $b['ml']; });
    $n = function ($k, $lo, $hi, $def) use ($in, $cur) { $v = $in[$k] ?? ($cur[$k] ?? $def); return max($lo, min($hi, round((float)$v, 2))); };
    $tiers = [];
    foreach ((array)($in['tiers'] ?? $cur['tiers'] ?? []) as $t) { $o = (float)($t[0] ?? 0); $x = (float)($t[1] ?? 0); if ($o > 0 && $x > 0) $tiers[] = [$o, $x]; }
    usort($tiers, function ($a, $b) { return $a[0] <=> $b[0]; });
    $c = $cur; $c['rows'] = $rows; $c['floor'] = $n('floor', 0, 10, 2.8); $c['codepct'] = $n('codepct', 0, 100, 70); $c['nocode'] = $n('nocode', 0, 100, 50); $c['prepaid'] = $n('prepaid', 0, 20, 2);
    $c['bonus_max'] = $n('bonus_max', 1, 100, 50); $c['tiers'] = $tiers ?: [[30, 30], [40, 40], [60, 50]]; $c['window'] = 110; $c['cols'] = [7, 6.5, 6, 5, 4, 3];
    return [$c, ''];
}
/** the six prices of one ML (a size between two rows is worked out between them) or null when the size is outside the chart */
function cm_row_prices(array $ch, $ml) {
    $rows = $ch['rows'] ?? []; $ml = (float)$ml; if (!$rows || $ml <= 0 || $ml < $rows[0]['ml'] || $ml > $rows[count($rows) - 1]['ml']) return null;
    foreach ($rows as $i => $a) {
        if ((float)$a['ml'] === $ml) return array_map('floatval', $a['p']);
        $b = $rows[$i + 1] ?? null;
        if ($b && $ml > $a['ml'] && $ml < $b['ml']) { $f = ($ml - $a['ml']) / ($b['ml'] - $a['ml']); $p = []; foreach ($a['p'] as $j => $v) $p[] = ((float)$v > 0 && (float)$b['p'][$j] > 0) ? (float)$v + ((float)$b['p'][$j] - (float)$v) * $f : 0.0; return $p; }   // never invent a price next to a blank one
    }
    return null;
}
/** the chart % for one order: the price goes to the NEAREST column. $gross = the price before the prepaid discount. null = ML not in the chart. */
function cm_pct(array $ch, $ml, $gross) {
    $p = cm_row_prices($ch, $ml); if ($p === null) return null;
    $cols = array_map('floatval', $ch['cols']); $gross = (float)$gross;
    $pairs = []; foreach ($p as $j => $v) if ($v > 0) $pairs[] = [(float)$v, $cols[$j]];       // blank columns are skipped
    if (!$pairs) return null;                                                                   // a row with no prices is not priced yet
    if ($gross >= $pairs[0][0]) return $pairs[0][1];
    for ($k = 0; $k < count($pairs) - 1; $k++)
        if ($gross >= $pairs[$k + 1][0]) return $gross >= ($pairs[$k][0] + $pairs[$k + 1][0]) / 2 ? $pairs[$k][1] : $pairs[$k + 1][1];
    return (float)($ch['floor'] ?? 0);
}
/** 💳 owner, 1 Dec 2026: "we give NO prepaid discount any more - stop adding the 2% back and stop the ±₹110 offer window; a salesperson who sells ₹50-100 ABOVE the offer
 *  keeps the offer %". From this business day (setting cm_offer_min_from, default 24 Nov 2026 (owner: the new website, no prepaid discount), first seen on TM12110) a prepaid order is priced at its amount,
 *  and an order is in an offer when it has the offer's ML and is sold at the offer price OR MORE (the highest offer price it reached); below it = the chart. Earlier days keep the old rules. */
function cm_offer_min_from(PDO $pdo): string { $d = (string)setting_get($pdo, 'cm_offer_min_from', '2026-11-24'); return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : '2026-11-24'; }
function cm_offer_match_min(array $offers, $ml, $gross, $day) {
    $ml = (int)round((float)$ml); if ($ml <= 0) return null; $best = null; $bp = -1.0;
    foreach ($offers as $o) {
        if (empty($o['active'])) { $sa = substr((string)($o['stopped_at'] ?? ''), 0, 10); if ($sa === '' || $day > $sa) continue; }
        if ($o['from_date'] && $day < $o['from_date']) continue; if ($o['to_date'] && $day > $o['to_date']) continue;
        $fp = (float)$o['price'];
        if ((int)$o['ml'] === $ml && (float)$gross >= $fp - 1e-9 && $fp > $bp) { $best = $o; $bp = $fp; }
        foreach (cm_offer_addons_all($o) as $a) { $tp = $fp + (float)$a['amount']; if ((int)$o['ml'] + (int)$a['ml'] === $ml && (float)$gross >= $tp - 1e-9 && $tp > $bp) { $best = $o; $best['addon'] = (float)$a['amount']; $best['addon_ml'] = (int)$a['ml']; $bp = $tp; } }
    }
    return $best;
}
/** the offer an order falls in: same ML, price within +-window of the offer price, on a day the offer runs (a stopped offer: up to the day it was stopped). null = none. */
function cm_offer_match(array $offers, $ml, $gross, $day, $window = 20) {
    $ml = (int)round((float)$ml); if ($ml <= 0) return null;
    foreach ($offers as $o) {
        $ads = cm_offer_addons_all($o);   // ADD-ONS (owner, 20 Nov 2026): offer ml + add-on ml at offer price + add-on amount (3299 + 750 = 4049 for 480 ml) earns the same flat %; the offer's own list, then the global list for every order
        if ((int)$o['ml'] !== $ml) { $hit = false; foreach ($ads as $a) if ((int)$o['ml'] + (int)$a['ml'] === $ml) { $hit = true; break; } if (!$hit) continue; }
        if (empty($o['active'])) { $sa = substr((string)($o['stopped_at'] ?? ''), 0, 10); if ($sa === '' || $day > $sa) continue; }      // a STOPPED offer still counts for the days it was running (up to the day it was stopped)
        if ($o['from_date'] && $day < $o['from_date']) continue; if ($o['to_date'] && $day > $o['to_date']) continue;
        if ((int)$o['ml'] === $ml && abs((float)$gross - (float)$o['price']) <= $window + 1e-9) return $o;
        foreach ($ads as $a) if ((int)$o['ml'] + (int)$a['ml'] === $ml && abs((float)$gross - ((float)$o['price'] + (float)$a['amount'])) <= $window + 1e-9) { $o['addon'] = (float)$a['amount']; $o['addon_ml'] = (int)$a['ml']; return $o; }
    }
    return null;
}
/** The add-ons that apply to every order (Commission → Offers: "Add-ons for every order"), setting cm_addons. Loaded once per request; cm_global_addons($pdo, true) after a save. */
function cm_global_addons($pdo = null, bool $reload = false): array {
    static $m = null; if ($reload) $m = null; if ($m !== null) return $m;
    if (!$pdo instanceof PDO) { $pdo = $GLOBALS['pdo'] ?? null; } if (!$pdo instanceof PDO) return [];
    try { $m = cm_offer_addon_list((string)setting_get($pdo, 'cm_addons', '')); } catch (Throwable $e) { $m = []; } return $m;
}
/** One offer's add-ons: its own list first, then the global list (a global ml the offer already has is skipped). */
function cm_offer_addons_all(array $o): array {
    $own = cm_offer_addon_list($o['addons'] ?? null); $have = []; foreach ($own as $a) $have[(int)$a['ml']] = 1;
    foreach (cm_global_addons() as $a) if (!isset($have[(int)$a['ml']])) $own[] = $a;
    return $own;
}
/** CHART path of an add-on order: an order that looks UNDERPRICED as it is (below the lowest price of its ML row by more than the window, or an ML not in the chart) but is a normal chart price once a global add-on's ml and amount are taken out
 *  is paid the chart % of the base size, on the WHOLE amount. Returns [pct, base_ml, add-on] or null. */
function cm_addon_chart(array $ch, $ml, $gross, $window) {
    $gAdd = cm_global_addons(); if (!$gAdd) return null; $ml = (int)round((float)$ml); $gross = (float)$gross; if ($ml <= 0) return null;
    $low = function ($m) use ($ch) { $p = cm_row_prices($ch, $m); if ($p === null) return null; $p = array_filter($p, function ($v) { return $v > 0; }); return $p ? min($p) : null; };
    $lo = $low($ml); if ($lo !== null && $gross >= $lo - $window - 1e-9) return null;   // priced like a chart size already: no add-on story
    foreach ($gAdd as $a) {
        $bm = $ml - (int)$a['ml']; $bg = $gross - (float)$a['amount']; if ($bm <= 0 || $bg <= 0) continue;
        $lb = $low($bm); if ($lb === null || $bg < $lb - $window - 1e-9) continue;
        $pc = cm_pct($ch, $bm, $bg); if ($pc === null) continue;
        return [$pc, $bm, $a];
    }
    return null;
}
/** Add-ons of an offer: [{ml, amount}] from the stored JSON / an array / the typed text "80:750, 60:450". Clean: ml 1-5000, amount above 0, no repeated ml, at most 12. */
function cm_offer_addon_list($v): array {
    if (is_string($v)) { $t = trim($v); if ($t === '') return []; $j = json_decode($t, true); if (is_array($j)) $v = $j; else { $v = []; foreach (preg_split('/[,;\n]+/', $t) as $part) { if (preg_match('/^\s*(\d{1,4})\s*(?:ml)?\s*[:=@xX-]\s*(?:rs\.?|₹)?\s*(\d+(?:\.\d+)?)\s*$/iu', $part, $m)) $v[] = ['ml' => (int)$m[1], 'amount' => (float)$m[2]]; } } }
    if (!is_array($v)) return []; $out = []; $seen = [];
    foreach ($v as $a) { if (!is_array($a)) continue; $ml = (int)($a['ml'] ?? 0); $am = round((float)($a['amount'] ?? 0), 2); if ($ml <= 0 || $ml > 5000 || $am <= 0 || isset($seen[$ml])) continue; $seen[$ml] = 1; $out[] = ['ml' => $ml, 'amount' => $am]; if (count($out) >= 12) break; }
    return $out;
}
function cm_bonus(array $ch, $sales, $target, array $boost = null) {
    $sales = (float)$sales; $target = (float)$target; if (!($target > 0) || $sales + 1e-9 < $target) return 0.0;
    $over = ($sales / $target - 1) * 100; $b = 0.0;
    $tiers = $boost ? $boost['tiers'] : (array)($ch['tiers'] ?? []);
    foreach ($tiers as $t) if ($over + 1e-6 >= (float)$t[0]) $b = max($b, (float)$t[1]);
    return $boost ? min($b, 200.0) : min($b, (float)($ch['bonus_max'] ?? 50));      // a boost has no 50% cap: its last slab is the cap
}
/** BOOST = a temporary over-target rule: its own steps (e.g. +10% over -> 30% extra ... last slab 70%), for everyone or chosen people,
 *  from a date until 10:00 the next morning after its end date. While it runs it replaces the normal over-target steps for those people. */
function cm_boosts(PDO $pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS cm_boosts (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(80) NOT NULL, tiers TEXT NOT NULL, scope VARCHAR(10) NOT NULL DEFAULT 'all', emp_ids TEXT NULL,
        from_date DATE NOT NULL, to_date DATE NOT NULL, active TINYINT NOT NULL DEFAULT 1, created_by VARCHAR(80) NULL, created_at DATETIME NOT NULL, stopped_at DATETIME NULL)");
    $rows = $pdo->query("SELECT * FROM cm_boosts ORDER BY id DESC LIMIT 100")->fetchAll();
    foreach ($rows as &$r) { $r['tiers'] = json_decode((string)$r['tiers'], true) ?: []; $r['emp_ids'] = array_map('intval', json_decode((string)$r['emp_ids'], true) ?: []); $r['ends_at'] = date('Y-m-d', strtotime($r['to_date'] . ' +1 day')) . ' 10:00'; } unset($r);
    return $rows;
}
function cm_boost_for(array $boosts, $empId, $day) {
    foreach ($boosts as $b) {
        if (empty($b['active']) || $day < $b['from_date'] || $day > $b['to_date']) continue;
        if ($b['scope'] === 'people' && !in_array((int)$empId, $b['emp_ids'], true)) continue;
        return $b;
    }
    return null;
}
function cm_boost_save(PDO $pdo, array $in, $by) {
    $name = mb_substr(trim((string)($in['name'] ?? '')), 0, 80); $from = (string)($in['from_date'] ?? ''); $to = (string)($in['to_date'] ?? '');
    $scope = ($in['scope'] ?? 'all') === 'people' ? 'people' : 'all'; $ids = array_values(array_unique(array_map('intval', (array)($in['emp_ids'] ?? []))));
    $tiers = [];
    foreach ((array)($in['tiers'] ?? []) as $t) { $o = (float)($t[0] ?? 0); $x = (float)($t[1] ?? 0); if ($o > 0 && $x > 0) $tiers[] = [$o, $x]; }
    usort($tiers, function ($a, $b) { return $a[0] <=> $b[0]; });
    if ($name === '') $name = 'Boost';
    if (!$tiers) return [false, 'Add at least one step: sales over target by % → extra commission %.', 422];
    foreach ($tiers as $t) if ($t[1] > 200) return [false, 'Extra commission cannot be above 200%.', 422];
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $to < $from) return [false, 'Enter the start date and an end date that is not before it.', 422];
    if ($scope === 'people' && !$ids) return [false, 'Choose at least one person, or pick “Everyone”.', 422];
    cm_boosts($pdo);
    $pdo->prepare("INSERT INTO cm_boosts (name, tiers, scope, emp_ids, from_date, to_date, created_by, created_at) VALUES (?,?,?,?,?,?,?,?)")
        ->execute([$name, json_encode($tiers), $scope, json_encode($ids), $from, $to, $by, cm_now()]);
    return [true, 'Boost “' . $name . '” added. It runs ' . $from . ' to ' . $to . ' and closes at 10:00 on ' . date('j M', strtotime($to . ' +1 day')) . '.', 200];
}
function cm_boost_stop(PDO $pdo, $id) { cm_boosts($pdo); $pdo->prepare("UPDATE cm_boosts SET active = 0, stopped_at = ? WHERE id = ?")->execute([cm_now(), (int)$id]); return [true, 'Boost stopped. The normal over-target steps apply again.', 200]; }
/** TARGET BONUS rules (Commission rules → Target bonus): the switched-on ones, oldest first. For the chosen people and dates, a day whose sales reach that day's target
 *  (or target + X% more) pays the step's extra % on the chart commission. It is compared with the normal over-target steps / a boost: the HIGHEST one counts, never both. */
function cm_tb_rules(PDO $pdo) {
    static $r = null; if ($r !== null) return $r; $r = [];
    try {
        if (function_exists('ensure_commission_bonus_table') && !ensure_commission_bonus_table($pdo)) return $r;
        foreach ($pdo->query("SELECT rule_id, label, who, tiers, date_from, date_to, all_sales FROM commission_bonus_rules WHERE enabled = 1 ORDER BY rule_id ASC")->fetchAll() as $x) {
            $t = []; foreach ((array)(json_decode((string)$x['tiers'], true) ?: []) as $s) if (is_array($s) && !empty($s['on'])) $t[] = [(float)($s['over'] ?? 0), (float)($s['bonus'] ?? 0)];
            if (!$t) continue; usort($t, function ($a, $b) { return $a[0] <=> $b[0]; });
            $d = function ($v) { $v = substr((string)$v, 0, 10); return preg_match('/^[1-9]\d{3}-\d{2}-\d{2}$/', $v) ? $v : ''; };
            $r[] = ['id' => (int)$x['rule_id'], 'label' => trim((string)$x['label']) !== '' ? trim((string)$x['label']) : 'Target bonus', 'all' => (int)($x['all_sales'] ?? 0) === 1,
                'who' => array_values(array_filter(array_map('intval', explode(',', (string)$x['who'])))), 'from' => $d($x['date_from']), 'to' => $d($x['date_to']), 'tiers' => $t];
        }
    } catch (Throwable $e) { $r = []; }
    return $r;
}
function cm_tb_for(array $rules, $empId, $day) {
    foreach ($rules as $r) {
        if (($r['from'] !== '' && $day < $r['from']) || ($r['to'] !== '' && $day > $r['to'])) continue;
        if (!$r['all'] && !in_array((int)$empId, $r['who'], true)) continue;
        return $r;
    }
    return null;
}
/** the rule's extra % for one day: the highest step reached; 0 below the target or with no target */
function cm_tb_bonus(array $rule, $sales, $target) {
    $sales = (float)$sales; $target = (float)$target; if (!($target > 0) || $sales + 1e-9 < $target) return 0.0;
    $over = ($sales / $target - 1) * 100; $b = 0.0;
    foreach ($rule['tiers'] as $t) if ($over + 1e-6 >= $t[0]) $b = max($b, $t[1]);
    return $b;
}
/** the extra % that counts for one person / day: [%, name of the Target bonus rule when it is the one that won ('' = normal steps or boost), boost row or null] */
function cm_bonus_pick(PDO $pdo, array $ch, array $boosts, $empId, $day, $sales, $target) {
    // Owner's rule (14 Nov): an over-target bonus is paid ONLY on the dates of a rule that has dates (a Target bonus rule or a Boost). The built-in "over-target extra" steps had no dates,
    // so they paid on every day (e.g. +50% on 1 Nov while the Target bonus rule ran 8–15 Nov). They are off unless the setting cm_builtin_extra is '1'.
    $__off = trim((string)setting_get($pdo, 'cm_target_bonus_off_from', '2026-12-01')); if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $__off) && (string)$day >= $__off) return [0.0, '', null];   // 🎯 owner, 2 Dec 2026: no target bonus from 1 Dec (days before stay as paid)
    $bo = cm_boost_for($boosts, $empId, $day); $name = '';
    $bonus = ($bo || (string)setting_get($pdo, 'cm_builtin_extra', '0') === '1') ? cm_bonus($ch, $sales, $target, $bo) : 0.0;
    $tb = cm_tb_for(cm_tb_rules($pdo), $empId, $day);
    if ($tb) { $v = cm_tb_bonus($tb, $sales, $target); if ($v > $bonus + 1e-9) { $bonus = $v; $name = $tb['label']; } }
    return [$bonus, $name, $bo];
}
function cm_code_need($n, $pct) { return ($n <= 0 || $pct <= 0) ? 0 : (int)max(1, round($n * $pct / 100)); }

function cm_offers(PDO $pdo, $all = true) {
    static $made = false;   // the CREATE TABLE is DDL: in MySQL it silently COMMITS an open transaction, so it runs once per request (and before a bill's transaction starts, see st_engine_warm)
    if (!$made) { $made = true; $pdo->exec("CREATE TABLE IF NOT EXISTS cm_offers (id INT AUTO_INCREMENT PRIMARY KEY, ml INT NOT NULL, price DECIMAL(10,2) NOT NULL, pct DECIMAL(5,2) NOT NULL, from_date DATE NOT NULL, to_date DATE NULL,
        active TINYINT NOT NULL DEFAULT 1, note VARCHAR(120) NULL, created_by VARCHAR(80) NULL, created_at DATETIME NOT NULL, stopped_at DATETIME NULL, INDEX (ml, active))");
        try { $pdo->query("SELECT addons FROM cm_offers LIMIT 0"); } catch (Throwable $e) { try { $pdo->exec("ALTER TABLE cm_offers ADD COLUMN addons TEXT NULL"); } catch (Throwable $e2) { } }
        try { $pdo->query("SELECT hidden FROM cm_offers LIMIT 0"); } catch (Throwable $e) { try { $pdo->exec("ALTER TABLE cm_offers ADD COLUMN hidden TINYINT NOT NULL DEFAULT 0"); } catch (Throwable $e2) { } } }   // 🗑 removed from the Offers list (still counts for the days it ran)
    $rows = $pdo->query("SELECT * FROM cm_offers ORDER BY id DESC LIMIT 300")->fetchAll();
    foreach ($rows as &$__r) $__r['addons'] = cm_offer_addon_list($__r['addons'] ?? null); unset($__r);
    cm_global_addons($pdo);   // primes the global add-ons for cm_offer_match / cm_addon_chart
    return $rows;
}
function cm_offer_save(PDO $pdo, array $in, $by) {
    $ml = (int)($in['ml'] ?? 0); $price = round((float)($in['price'] ?? 0), 2); $pct = round((float)($in['pct'] ?? 0), 2);
    $from = (string)($in['from_date'] ?? ''); $to = (string)($in['to_date'] ?? '');
    if ($ml <= 0 || $ml > 5000) return [false, 'Enter the ML size.', 422];
    if ($price <= 0) return [false, 'Enter the offer price.', 422];
    if ($pct <= 0 || $pct > 15) return [false, 'Enter the commission % (0.1 to 15).', 422];
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) return [false, 'Enter the start date.', 422];
    if ($to !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $to < $from)) return [false, 'The end date cannot be before the start date.', 422];
    cm_offers($pdo);
    $ads = cm_offer_addon_list($in['addons'] ?? null);
    $pdo->prepare("INSERT INTO cm_offers (ml, price, pct, from_date, to_date, note, created_by, created_at, addons) VALUES (?,?,?,?,?,?,?,?,?)")
        ->execute([$ml, $price, $pct, $from, $to !== '' ? $to : null, mb_substr(trim((string)($in['note'] ?? '')), 0, 120) ?: null, $by, cm_now(), $ads ? json_encode($ads) : null]);
    return [true, 'Offer added: ' . $ml . ' ml at ₹' . number_format($price) . ' pays ' . $pct . '% (orders at this price or more)' . ($ads ? ' · ' . count($ads) . ' add-on(s)' : '') . '.', 200];
}
/** Replaces the add-ons of one offer (ML + amount each): an order with that offer + one add-on earns the offer's % on the whole amount. */
function cm_offer_addons_set(PDO $pdo, $id, $v) {
    cm_offers($pdo); $ads = cm_offer_addon_list($v);
    $pdo->prepare("UPDATE cm_offers SET addons = ? WHERE id = ?")->execute([$ads ? json_encode($ads) : null, (int)$id]);
    return [true, $ads ? 'Add-ons saved (' . count($ads) . ').' : 'Add-ons cleared.', 200];
}
function cm_offer_stop(PDO $pdo, $id, $by) {
    cm_offers($pdo); $pdo->prepare("UPDATE cm_offers SET active = 0, stopped_at = ? WHERE id = ?")->execute([cm_now(), (int)$id]);
    return [true, 'Offer stopped.', 200];
}
/**
 * 🗑 Delete an offer (owner, 1 Dec 2026), two ways:
 *  'hide'   = take it off the Offers list: a running offer is stopped now; the days it already ran keep paying it (their commission does not change);
 *  'delete' = an offer made by mistake: the row is removed, so the days it ran are paid by the chart again (the commission of those days is counted again).
 */
function cm_offer_delete(PDO $pdo, $id, string $mode, $by) {
    cm_offers($pdo); $id = (int)$id; $q = $pdo->prepare("SELECT * FROM cm_offers WHERE id = ?"); $q->execute([$id]); $o = $q->fetch();
    if (!$o) return [false, 'This offer is not there any more.', 404];
    $lab = (int)$o['ml'] . ' ml ₹' . number_format((float)$o['price']) . ' ' . (float)$o['pct'] . '% (' . $o['from_date'] . ' → ' . ($o['to_date'] ?: 'open') . ')';
    if ($mode === 'delete') {
        $pdo->prepare("DELETE FROM cm_offers WHERE id = ?")->execute([$id]); cm_log('commission', 'offer#' . $id, 'offer deleted completely: ' . $lab, $by);
        return [true, 'Offer deleted completely. The days it ran are paid by the chart again.', 200];
    }
    $pdo->prepare("UPDATE cm_offers SET hidden = 1, stopped_at = IF(active = 1, ?, stopped_at), active = 0 WHERE id = ?")->execute([cm_now(), $id]); cm_log('commission', 'offer#' . $id, 'offer removed from the list: ' . $lab, $by);
    return [true, 'Offer removed from the list' . ((int)$o['active'] === 1 ? ' and stopped' : '') . '. The days it ran keep their commission.', 200];
}
/** people assigned to Retail wholesale or Store in Total Budgeting: they are paid by that rule (salary + collections % / store chart), so the online commission engine skips them */
function cm_offline_ids(PDO $pdo) {
    if (function_exists('pay_offline_ids')) return pay_offline_ids($pdo);
    $o = [];
    try { $j = json_decode((string)setting_get($pdo, 'budget_cfg', ''), true); foreach ((array)($j['people'] ?? []) as $id => $v) if (is_array($v) && in_array((string)($v['grp'] ?? ''), ['retail', 'store'], true)) $o[(int)$id] = 1; } catch (Throwable $e) {}
    return $o;
}
/** 🎂 Birthday rule (owner, 21 Nov): on a Sales person's birthday every order of that business day pays ONE flat commission % (instead of the chart / offers). setting cm_bday = {on, pct}. */
function cm_bday_cfg(PDO $pdo): array
{
    $j = json_decode((string)setting_get($pdo, 'cm_bday', ''), true); $j = is_array($j) ? $j : [];
    return ['on' => !empty($j['on']) ? 1 : 0, 'pct' => max(0.0, min(20.0, round((float)($j['pct'] ?? 0), 2)))];
}
function cm_is_bday($dob, $day): bool { $dob = substr((string)$dob, 0, 10); return preg_match('/^\d{4}-(\d{2}-\d{2})$/', $dob, $m) && substr((string)$day, 5, 5) === $m[1]; }
function cm_emps(PDO $pdo, $day = null) {
    $emps = []; $off = cm_offline_ids($pdo); $dayOff = ($day && function_exists('pay_day_assign')) ? (pay_day_assign($pdo)[$day] ?? []) : [];   // on a day moved to the store, no online commission
    foreach ($pdo->query("SELECT e.employee_id, e.full_name, e.sales_tag, e.basic_salary, e.joining_date, e.designation, e.date_of_birth, d.department_name
        FROM employees e LEFT JOIN departments d ON d.department_id = e.department_id WHERE e.status != 'ex'")->fetchAll() as $e) {
        if (stripos((string)$e['department_name'], 'sales') === false || ($day && function_exists('pay_off_at') ? pay_off_at($pdo, (int)$e['employee_id'], (string)$day) : isset($off[(int)$e['employee_id']])) || isset($dayOff[(int)$e['employee_id']])) continue; $emps[(int)$e['employee_id']] = $e;
    }
    return $emps;
}
/** WHY a person's target is ₹0 on a day (shown next to "Target ₹0" on the Commission page): with no target there is no target bonus and no over-target extra, so the reason must be visible. */
function cm_target_why(PDO $pdo, $id, $day, array $marks, array $emp) {
    try {
        $q = $pdo->prepare("SELECT COUNT(*) FROM daily_targets WHERE target_date = ? AND employee_id = ?"); $q->execute([$day, (int)$id]);
        if ((int)$q->fetchColumn() > 0) return 'a target of ₹0 was typed by hand for this day';
    } catch (Throwable $e) {}
    if (($marks[$day . '|' . $id] ?? '') === 'leave') return 'the day is marked Leave and no target was typed for it';
    try { if (function_exists('ct_day_targets') && isset(ct_day_targets($pdo, (string)$day)[(int)$id])) return 'the Orders page has no target for this day (not punched in, on leave, or switched to not working)'; } catch (Throwable $e) {}
    try {
        $q = $pdo->prepare("SELECT COUNT(*) FROM targets WHERE month = ? AND employee_id = ? AND manual_target IS NOT NULL"); $q->execute([substr((string)$day, 0, 7), (int)$id]);
        if ((int)$q->fetchColumn() > 0) return 'the month target typed by hand is ₹0';
    } catch (Throwable $e) {}
    return 'no target is set for this person (no day target, no month target, and no salary / ladder target)';
}
/** ✏️ Commission typed by hand for ONE order (Commission page → a day → Edit). order key "store:id" => ['amt' => ₹, 'note', 'by', 'at']. A typed amount is final: no code rule, no bonus on it. */
function cm_fixes(PDO $pdo): array {
    static $m = null; if ($m !== null) return $m; $m = [];
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS cm_order_fix (order_key VARCHAR(80) NOT NULL PRIMARY KEY, amount DECIMAL(12,2) NOT NULL, calc DECIMAL(12,2) NULL, day DATE NULL, emp_id INT NOT NULL DEFAULT 0, note VARCHAR(200) NOT NULL DEFAULT '', by_user VARCHAR(80) NOT NULL DEFAULT '', at DATETIME NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        foreach ($pdo->query("SELECT order_key, amount, note, by_user, at FROM cm_order_fix")->fetchAll() as $r) $m[(string)$r['order_key']] = ['amt' => (float)$r['amount'], 'note' => (string)$r['note'], 'by' => (string)$r['by_user'], 'at' => (string)$r['at']];
    } catch (Throwable $e) { }
    return $m;
}
/** one business day: per person target, sales, and the commission by the new rules. Returns ['rows' => [...], 'error' => ''] */
function cm_day(PDO $pdo, $day, array $ch = null, array $offers = null, array $boosts = null) {
    if (!function_exists('tk_cfg') && is_file(__DIR__ . '/tk_lib.php')) { try { require_once __DIR__ . '/tk_lib.php'; } catch (Throwable $e) { } }   // 🎯 ticket bonus settings
    if (!function_exists('tc_cfg') && is_file(__DIR__ . '/team_cut.php')) { try { require_once __DIR__ . '/team_cut.php'; } catch (Throwable $e) { } }   // 📉 team-average cut
    $__tcOn = function_exists('tc_on') && tc_on($pdo, (string)$day); if ($__tcOn) tc_refresh($pdo, (string)$day); $__tcMap = $__tcOn ? tc_map($pdo, (string)$day) : [];
    $ch = $ch ?: cm_chart($pdo); if ($offers === null) $offers = cm_offers($pdo); if ($boosts === null) $boosts = cm_boosts($pdo);
    foreach (['coach_sales_load', 'sales_target_fn', 'day_marks_between'] as $f) if (!function_exists($f)) return ['rows' => [], 'error' => 'The HRMS order functions were not found (' . $f . ').'];
    try {
        $emps = cm_emps($pdo, $day); if (!$emps) return ['rows' => [], 'error' => ''];
        $marks = day_marks_between($pdo, $day, $day); $targetOf = sales_target_fn($pdo, $emps, $day, $day, $marks);
        $sale = coach_sales_load($pdo, $emps, $day, $day);
    } catch (Throwable $e) { return ['rows' => [], 'error' => 'Could not read the orders: ' . $e->getMessage()]; }
    // ONE target everywhere: the day's target is the one the Orders / Targets page shows (ct_day_targets: typed by hand, month target, the automatic rule, the ladder,
    // the profile target; Absent / Leave / not working = 0). It used to come from a simpler rule that does not know the automatic target, so a person with an automatic
    // ₹25,000 on the Orders page had ₹0 here and got no target bonus. A person the Orders page has no row for keeps the simpler rule.
    $ordT = []; if (function_exists('ct_day_targets')) { try { $ordT = ct_day_targets($pdo, (string)$day); } catch (Throwable $e) { $ordT = []; } }
    $pre = (float)$ch['prepaid']; $rows = []; $bdc = cm_bday_cfg($pdo); $__nrDay = (string)$day >= cm_offer_min_from($pdo);
    foreach ($emps as $id => $e) {
        $isB = $bdc['on'] && $bdc['pct'] > 0 && cm_is_bday($e['date_of_birth'] ?? '', $day);      // 🎂 this person's birthday: one flat % on every order of the day
        $list = $sale[$day . '|' . $id] ?? []; $target = isset($ordT[(int)$id]) ? (float)$ordT[(int)$id] : (float)$targetOf($id, $day);
        $n = count($list); $sales = 0.0; $nCode = 0; $noMl = 0; $noPrice = 0; $chartCom = 0.0; $offerCom = 0.0; $xcomTotal = 0.0; $lines = [];
        foreach ($list as $o) { if ($o['code'] !== '') $nCode++; }
        // manual orders / quick entries cannot carry a code: they count in the sales, but not in "how many orders need a code" (else adding them would push a person below the code limit)
        // 🔢 from the start day (cm_web_code_on, owner 30 Nov 2026) a WEBSITE order needs a code like every other order: it counts for the limit and, without a code and below the limit, pays the no-code rate
        $webRule = function_exists('cm_web_code_on') && cm_web_code_on($pdo, $day);
        $nMan = 0; foreach ($list as $o) { if (strpos((string)($o['key'] ?? ''), 'manual|') === 0 && !($webRule && !empty($o['web']))) $nMan++; }
        $need = cm_code_need($n - $nMan, function_exists('cm_code_limit') ? cm_code_limit($pdo, $day, (float)$ch['codepct']) : (float)$ch['codepct']); $codeOk = $need > 0 && $nCode >= $need; $nocodeF = (float)$ch['nocode'] / 100;
        foreach ($list as $o) {
            $ok = preg_replace('/\|/', ':', (string)($o['key'] ?? ''), 1);      // the same order key the pages use: store:id
            $amt = (float)$o['amt']; $sales += $amt;
            $gross = (!empty($o['pre']) && $pre > 0 && !$__nrDay) ? $amt / (1 - $pre / 100) : $amt;           // the prepaid discount is the company's cost (💳 not from cm_offer_min_from: no prepaid discount any more)
            $f = ($o['code'] !== '' || $codeOk || (!empty($o['web']) && !$webRule)) ? 1.0 : $nocodeF; $ml = $o['ml'] ?? null;   // 🛍 before the start day a website order was exempt from the no-code half
            // shower gel / attar / others / combos are priced on their own price charts (Learn & Setup → Pricing, shared): a combo prices the WHOLE order (its price already includes the perfume),
            // otherwise that part is paid on top of the perfume commission. The code rule applies to it like to every order.
            if ($isB) { $v = $gross * (float)$bdc['pct'] / 100; $chartCom += $v; $lines[] = ['order' => $o['name'], 'ml' => (int)($ml ?: 0), 'price' => round($gross), 'rule' => 'birthday', 'pct' => (float)$bdc['pct'], 'code' => $o['code'] !== '', 'com' => round($v, 2), 'key' => $ok, 'x' => 0]; continue; }      // 🎂 flat birthday % (no code rule, no chart, no offers, the whole order amount)
            $xc = (float)($o['xcom'] ?? 0) * $f; $xcomTotal += $xc;
            if (!empty($o['xall'])) { $lines[] = ['order' => $o['name'], 'ml' => (int)($ml ?: 0), 'price' => round($gross), 'rule' => 'combo', 'pct' => 0, 'code' => $o['code'] !== '', 'com' => round($xc, 2), 'key' => $ok, 'note' => (string)($o['xnote'] ?? '')]; continue; }
            if (!empty($o['mp'])) {   // 🛍 Myntra / Amazon / Flipkart order of a sales person: a flat % (mp_flat_pct, 6) on the whole amount, no code needed — the code rule does not apply to it
                $v = (float)$o['amt'] * mp_flat_pct($pdo) / 100; $offerCom += $v; $lines[] = ['order' => $o['name'], 'ml' => 0, 'price' => round((float)$o['amt']), 'rule' => 'offer marketplace ' . (string)$o['mp'], 'pct' => mp_flat_pct($pdo), 'code' => true, 'com' => round($v, 2), 'key' => $ok, 'x' => round($xc, 2)]; continue; }
            $of = $ml ? ($__nrDay ? cm_offer_match_min($offers, $ml, $gross, $day) : cm_offer_match($offers, $ml, $gross, $day, (float)$ch['window'])) : null;
            // an order with the free 10 ml add-on bottle(s) counts ml_total = perfume + 10 x ml10 (120 ml offer + 10 ml = 130): if the whole size has no offer, try the size without the 10 ml bottles
            if (!$of && $ml && (int)($o['ml10'] ?? 0) > 0 && $ml - 10 * (int)$o['ml10'] > 0) $of = $__nrDay ? cm_offer_match_min($offers, $ml - 10 * (int)$o['ml10'], $gross, $day) : cm_offer_match($offers, $ml - 10 * (int)$o['ml10'], $gross, $day, (float)$ch['window']);
            if ($of && $__nrDay) { $__pcC = cm_pct($ch, $ml, $gross); if ($__pcC !== null && $__pcC > (float)$of['pct']) $of = null; }   // 💳 the chart pays more at this price: the chart (the higher one)
            if ($of) { $v = $gross * (float)$of['pct'] / 100 * $f; $offerCom += $v; $lines[] = ['order' => $o['name'], 'ml' => (int)$ml, 'price' => round($gross), 'rule' => 'offer #' . $of['id'], 'pct' => (float)$of['pct'], 'code' => $o['code'] !== '', 'com' => round($v, 2), 'key' => $ok, 'x' => round($xc, 2)]; continue; }
            if (!$ml) { if ($xc <= 0) $noMl++; $lines[] = ['order' => $o['name'], 'ml' => 0, 'price' => round($gross), 'rule' => $xc > 0 ? 'gel / attar / others' : 'no ML', 'pct' => 0, 'code' => $o['code'] !== '', 'com' => round($xc, 2), 'key' => $ok, 'note' => (string)($o['xnote'] ?? '') !== '' ? (string)$o['xnote'] : ($xc > 0 ? '' : 'No perfume ML and no shower gel / attar / other product was read from this order (its products could not be read from Shopify, or it has none).')]; continue; }
            $adc = cm_addon_chart($ch, $ml, $gross, (float)$ch['window']);   // 🧴 underpriced as it is, a normal chart price without the add-on: the base size's % on the whole amount
            if ($adc) { $v = $gross * $adc[0] / 100 * $f; $chartCom += $v; $lines[] = ['order' => $o['name'], 'ml' => (int)$ml, 'price' => round($gross), 'rule' => 'chart + add-on ' . (int)$adc[2]['ml'] . ' ml', 'pct' => $adc[0], 'code' => $o['code'] !== '', 'com' => round($v, 2), 'key' => $ok, 'x' => round($xc, 2), 'note' => 'priced as ' . $adc[1] . ' ml + add-on ₹' . round($adc[2]['amount'])]; continue; }
            $pc = cm_pct($ch, $ml, $gross);
            if ($pc === null) { $noPrice++; $lines[] = ['order' => $o['name'], 'ml' => (int)$ml, 'price' => round($gross), 'rule' => 'ML not priced', 'pct' => 0, 'code' => $o['code'] !== '', 'com' => 0, 'key' => $ok, 'x' => round($xc, 2)]; continue; }
            $v = $gross * $pc / 100 * $f; $chartCom += $v; $lines[] = ['order' => $o['name'], 'ml' => (int)$ml, 'price' => round($gross), 'rule' => 'chart', 'pct' => $pc, 'code' => $o['code'] !== '', 'com' => round($v, 2), 'key' => $ok, 'x' => round($xc, 2), 'note' => (string)($o['xnote'] ?? '')];
        }
        [$bonus, $tbName, $bo] = cm_bonus_pick($pdo, $ch, $boosts, $id, $day, $sales, $target);
        // A Target bonus rule raises the day's WHOLE commission (chart + offers + gel / attar / others): final = commission + commission × bonus %, one amount for the day,
        // not order by order. The normal over-target steps and a boost stay on the chart commission as before.
        $bonusOn = $tbName !== '' ? 'all' : 'chart';
        // ✏️ orders whose commission was typed by hand: the worked-out amount leaves its bucket (so no bonus is counted on it) and the typed amount is added as it is
        $fixTotal = 0.0; $nFix = 0; $__fx = cm_fixes($pdo);
        if ($__fx) { foreach ($lines as &$ln) { $fk = (string)($ln['key'] ?? ''); if ($fk === '' || !isset($__fx[$fk])) continue;
            $calc = (float)$ln['com']; $xx = (float)($ln['x'] ?? 0); $rl = (string)$ln['rule'];
            if ($rl === 'chart' || $rl === 'birthday') $chartCom -= $calc; elseif (strpos($rl, 'offer') === 0) $offerCom -= $calc; else $xcomTotal -= $calc;
            $xcomTotal -= $xx; $ln['calc'] = round($calc + $xx, 2); $ln['com'] = round($__fx[$fk]['amt'], 2); $ln['x'] = 0; $ln['fixed'] = 1; $ln['fix_note'] = $__fx[$fk]['note']; $ln['fix_by'] = $__fx[$fk]['by']; $fixTotal += $__fx[$fk]['amt']; $nFix++; } unset($ln);
            $chartCom = max(0.0, $chartCom); $offerCom = max(0.0, $offerCom); $xcomTotal = max(0.0, $xcomTotal); }
        $extra = ($bonusOn === 'all' ? $chartCom + $offerCom + $xcomTotal : $chartCom) * $bonus / 100;
        // 🎯 TICKET BONUS (owner, 17 Nov): a day whose CLEAN ticket (the Control Tower's: orders above the big-order limit left out) reaches the ticket goal pays +tk_bonus_pct % of the day's whole commission,
        // on top of (separate from) the target bonus. Needs tk_min_orders orders; switch tk_pay. Flat extra on the total, like the Target bonus rule.
        $tkPct = 0.0; $tkVal = 0.0; $tkc = function_exists('tk_cfg') ? tk_cfg($pdo) : null;
        $tkG = ($tkc && function_exists('tk_goal_for')) ? tk_goal_for($pdo, (string)$day, (float)setting_get($pdo, 'tk_goal', '2700')) : (float)($tkc['goal'] ?? 0);   // 🎫 the goal of THIS day (₹2,700 from 3 Dec 2026)
        if ($tkc && $tkc['on'] && $tkc['pay'] && $tkG > 0 && $n >= $tkc['min']) {
            $big = function_exists('ct_cfg') ? (float)(ct_cfg($pdo)['big_order'] ?? 0) : 0.0; $cs = 0.0; $cn = 0;
            foreach ($list as $o2) { $a = (float)$o2['amt']; if ($big > 0 && $a > $big) continue; $cs += $a; $cn++; }
            $tkVal = $cn ? $cs / $cn : 0.0; if ($tkVal >= $tkG) $tkPct = (float)$tkc['pct'];
        }
        $tkExtra = $tkPct > 0 ? ($chartCom + $offerCom + $xcomTotal) * $tkPct / 100 : 0.0;
        // each order's own commission, WITHOUT the day's extra: the extra is one line on the day's total
        $__ad = []; foreach ($list as $__o) if (!empty($__o['addon'])) $__ad[preg_replace('/\|/', ':', (string)($__o['key'] ?? ''), 1)] = (float)$__o['addon'];
        foreach ($lines as &$ln) { $ln['paid'] = round((float)$ln['com'] + (float)($ln['x'] ?? 0), 2); if (isset($__ad[(string)($ln['key'] ?? '')])) $ln['addon'] = round($__ad[(string)$ln['key']]); } unset($ln);
        $old = null;
        if (function_exists('coach_day')) { try { $cd = coach_day($pdo, $day, false, true); $old = isset($cd[$id]) ? (float)$cd[$id]['com_today'] : null; } catch (Throwable $e) {} }
        $total = round($chartCom + $offerCom + $extra + $tkExtra + $xcomTotal + $fixTotal, 2);
        // 📉 TEAM-AVERAGE CUT (owner, 2 Dec 2026): after every other rule, the day's total is cut by the stored % (orders behind the team + ticket below the team). See team_cut.php.
        $tcRow = $__tcMap[(int)$id] ?? null; $tcPct = $tcRow ? min(100.0, max(0.0, (float)$tcRow['pct'])) : 0.0; $tcBefore = $total; $tcCut = round($total * $tcPct / 100, 2); $total = round($total - $tcCut, 2);
        $rows[] = ['id' => $id, 'name' => trim((string)$e['full_name']), 'target' => round($target), 'target_why' => (!($target > 0) && $n > 0) ? cm_target_why($pdo, $id, $day, $marks, $e) : '', 'sales' => round($sales), 'pct' => $target > 0 ? round($sales / $target * 100, 1) : null, 'orders' => $n,
            'codes' => $nCode, 'code_orders' => $n - $nMan, 'manual_orders' => $nMan, 'code_pct' => ($n - $nMan) > 0 ? round($nCode / ($n - $nMan) * 100) : null, 'code_ok' => $codeOk, 'code_need' => $need, 'chart_com' => round($chartCom, 2), 'offer_com' => round($offerCom, 2), 'x_com' => round($xcomTotal, 2),
            'tk_pct' => $tkPct, 'tk_extra' => round($tkExtra, 2), 'tk_ticket' => round($tkVal), 'bonus' => $bonus, 'bonus_rule' => $tbName, 'bonus_on' => $bonusOn, 'boost' => $bo ? $bo['name'] : '', 'extra' => round($extra, 2), 'total' => $total, 'old' => $old, 'diff' => $old === null ? null : round($total - $old, 2), 'tc_pct' => $tcPct, 'tc_cut' => $tcCut, 'tc_before' => $tcBefore, 'tc' => $tcRow, 'no_ml' => $noMl, 'not_priced' => $noPrice, 'fix_com' => round($fixTotal, 2), 'fix_n' => $nFix, 'lines' => $lines];
    }
    usort($rows, function ($a, $b) { return $b['sales'] <=> $a['sales']; });
    return ['rows' => $rows, 'error' => ''];
}
/** ONE figure for every page. What a day PAYS, per person and per order, by the live engine: the same number the Commission page shows. A day with an order the engine
 *  could not price (no ML, size not in the chart) shows ₹0 for that order, exactly as on the Commission page.
 *  Kept for a short while (today / yesterday 2 minutes, older days 30 minutes; a change of the rules is seen at once) so a month does not count 30 days on every page load.
 *  Returns ['emps' => [id => ['total' => ₹ with the day's extra, 'extra' => ₹, 'bonus' => %, 'bonus_name' => '', 'live' => bool]], 'ord' => [order key => [₹ of the order itself, how it was counted]]] */
function cm_paid_day(PDO $pdo, $day) {
    static $mem = [], $ver = null; if (isset($mem[$day])) return $mem[$day];      // 'v2' below: the day's extra is one amount on the total (not inside each order)
    $today = function_exists('biz_today') ? biz_today($pdo) : date('Y-m-d');
    if ($ver === null) {
        $p = [(string)setting_get($pdo, 'cm_chart', ''), (string)setting_get($pdo, 'price_unify_v1', ''), 'ad:' . md5((string)setting_get($pdo, 'cm_addons', '')) . 'mp:' . (string)setting_get($pdo, 'mp_flat_pct', '6') . 'web2:' . (string)setting_get($pdo, 'tms_commission', '1') . 'wc:' . (string)setting_get($pdo, 'cm_web_code_from', '2026-11-01') . '|' . (string)setting_get($pdo, 'cm_web_code_days', 'd3') . '|' . (string)setting_get($pdo, 'cm_web_code_pct', '65') . '|' . (string)setting_get($pdo, 'cm_code_pct_from', 'n1') . 'tboff:' . (string)setting_get($pdo, 'cm_target_bonus_off_from', '2026-12-01') . 'tkg:' . (string)setting_get($pdo, 'tk_goal_new_from', '2026-12-03') . (string)setting_get($pdo, 'tk_goal_new', '2700') . (string)setting_get($pdo, 'tk_goal', '') . 'tc:' . md5((string)setting_get($pdo, 'cm_team_cut', '')) . 'tk:' . (string)setting_get($pdo, 'tk_pay', '') . (string)setting_get($pdo, 'tk_goal', '') . (string)setting_get($pdo, 'tk_bonus_pct', '') . (string)setting_get($pdo, 'tk_min_orders', '')];   // a change of the ticket-bonus settings is seen at once
        foreach (["SELECT COUNT(*), COALESCE(MAX(updated_at), ''), COALESCE(SUM(enabled), 0) FROM commission_bonus_rules", "SELECT COUNT(*), COALESCE(MAX(id), 0), COALESCE(SUM(active), 0) FROM cm_boosts", "SELECT COUNT(*), COALESCE(MAX(id), 0), COALESCE(SUM(active), 0), COALESCE(SUM(CRC32(COALESCE(addons, ''))), 0) FROM cm_offers", "SELECT COUNT(*), COALESCE(MAX(at), 0), COALESCE(SUM(pct), 0) FROM cm_team_cut", "SELECT COUNT(*), COALESCE(SUM(amount), 0) FROM daily_targets WHERE target_date >= '" . date('Y-m-d', strtotime('-62 days')) . "'"] as $q) {
            try { $p[] = implode(',', (array)$pdo->query($q)->fetch(PDO::FETCH_NUM)); } catch (Throwable $e) { $p[] = '-'; }
        }
        $ver = substr(md5('v3w63|omf:' . cm_offer_min_from($pdo) . '|' . implode('|', $p)), 0, 12);   // v3w63: no prepaid add-back / offer price or more from cm_offer_min_from
    }
    $ttl = $day >= date('Y-m-d', strtotime($today . ' -1 day')) ? 120 : 1800;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS cm_paid_cache (day DATE NOT NULL PRIMARY KEY, ver VARCHAR(16) NOT NULL, at INT NOT NULL, data MEDIUMTEXT NOT NULL)");
        $q = $pdo->prepare("SELECT ver, at, data FROM cm_paid_cache WHERE day = ?"); $q->execute([$day]); $c = $q->fetch();
        if ($c && (string)$c['ver'] === $ver && (int)$c['at'] > time() - $ttl) { $d = json_decode((string)$c['data'], true); if (is_array($d)) return $mem[$day] = $d; }
    } catch (Throwable $e) {}
    $r = cm_day($pdo, $day); if (!empty($r['error'])) return ['emps' => [], 'ord' => [], 'error' => $r['error']];
    $out = ['emps' => [], 'ord' => []];
    foreach ((array)$r['rows'] as $x) {
        $gap = (int)$x['no_ml'] + (int)$x['not_priced'] > 0;      // an order the chart cannot price pays ₹0 (it is listed under Needs fixing on the Commission page)
        $bn = (float)$x['bonus'] > 0 ? ($x['bonus_rule'] !== '' ? $x['bonus_rule'] : ($x['boost'] !== '' ? $x['boost'] : 'Over-target extra')) : '';
        $tkp = (float)($x['tk_pct'] ?? 0); if ($tkp > 0) $bn = ($bn !== '' ? $bn . ' + ' : '') . 'Ticket bonus';
        $out['emps'][(int)$x['id']] = ['total' => round((float)$x['total'], 2), 'live' => !$gap, 'extra' => round((float)$x['extra'] + (float)($x['tk_extra'] ?? 0), 2), 'bonus' => (float)$x['bonus'] + $tkp, 'bonus_name' => $bn];
        foreach ((array)$x['lines'] as $l) {
            if ((string)($l['key'] ?? '') === '') continue;
            $why = $l['rule'] === 'chart' ? 'Chart ' . $l['pct'] . '%'
                : (strpos((string)$l['rule'], 'offer') === 0 ? 'Offer ' . $l['pct'] . '%' : ucfirst((string)$l['rule']));
            if ((float)($l['x'] ?? 0) > 0) $why .= ' + gel / attar / others';
            if (!$l['code'] && !$x['code_ok'] && (float)$l['com'] > 0) $why .= ' · no code: half';
            $out['ord'][(string)$l['key']] = [(float)$l['paid'], $why, (int)$x['id']];   // 3rd = whose order it is (the salesperson's own month sheet shows only his own orders)
        }
    }
    try { $pdo->prepare("REPLACE INTO cm_paid_cache (day, ver, at, data) VALUES (?, ?, ?, ?)")->execute([$day, $ver, time(), json_encode($out)]); } catch (Throwable $e) {}
    return $mem[$day] = $out;
}
/** the last N days with the new rules next to the old figures. Preview only. */
/** 🩺 Why is one day's commission high? (owner, 30 Nov 2026) Read-only: the day beside the average of the $n days before it, by the same live engine (cm_day).
 *  "Usual rate" = commission ÷ sales over the other days. What the day would pay at that rate, the extra, which part of the commission it came from,
 *  who was paid above their own usual rate and why (bonus / boost / ticket bonus / offers), and which rules the day's orders were paid by. Plain text to copy. */
function cm_compare(PDO $pdo, string $day, int $n = 10): array {
    @set_time_limit(180);
    $ch = cm_chart($pdo); $offers = cm_offers($pdo); $boosts = cm_boosts($pdo);
    $parts = ['chart_com' => 'Chart commission', 'offer_com' => 'Offers', 'x_com' => 'Gel / attar / others / combos', 'extra' => 'Target bonus / boost / over-target extra', 'tk_extra' => 'Ticket bonus', 'fix_com' => 'Typed by hand'];
    $m = function ($v) { return number_format((float)$v, 0, '.', ','); }; $pc = function ($a, $b) { return $b > 0 ? number_format($a / $b * 100, 2) . '%' : '-'; };
    $sum = function (array $rows) use ($parts) { $t = ['sales' => 0.0, 'orders' => 0, 'total' => 0.0]; foreach ($parts as $k => $_) $t[$k] = 0.0;
        foreach ($rows as $x) { $t['sales'] += (float)$x['sales']; $t['orders'] += (int)$x['orders']; $t['total'] += (float)$x['total']; foreach ($parts as $k => $_) $t[$k] += (float)($x[$k] ?? 0); } return $t; };
    $r = cm_day($pdo, $day, $ch, $offers, $boosts); if (!empty($r['error'])) return ['ok' => false, 'error' => $r['error'], 'text' => 'Could not count ' . $day . ': ' . $r['error']];
    $D = $sum($r['rows']); $base = ['sales' => 0.0, 'orders' => 0, 'total' => 0.0]; foreach ($parts as $k => $_) $base[$k] = 0.0; $own = []; $days = []; $used = 0;
    for ($i = 1; $i <= $n; $i++) {
        $d = date('Y-m-d', strtotime($day . ' -' . $i . ' day')); $o = cm_day($pdo, $d, $ch, $offers, $boosts); if (!empty($o['error'])) continue;
        $t = $sum($o['rows']); $days[] = [$d, $t]; if ($t['sales'] <= 0) continue; $used++;
        foreach ($base as $k => $_) $base[$k] += $t[$k];
        foreach ($o['rows'] as $x) { if ((float)$x['sales'] <= 0) continue; $id = (int)$x['id']; if (!isset($own[$id])) $own[$id] = [0.0, 0.0]; $own[$id][0] += (float)$x['sales']; $own[$id][1] += (float)$x['total']; }
    }
    $rate = $base['sales'] > 0 ? $base['total'] / $base['sales'] : 0.0; $ideal = $D['sales'] * $rate; $T = [];
    $T[] = 'HRMS COMMISSION COMPARE'; $T[] = 'day ' . $day . ' (' . date('D', strtotime($day)) . ') beside the ' . $used . ' selling days before it | business days (Day timing) | made ' . date('Y-m-d H:i');
    $T[] = ''; $T[] = '1. THE DAY BESIDE THE USUAL RATE';
    $T[] = 'This day: sales ' . $m($D['sales']) . ' | orders ' . $D['orders'] . ' | commission ' . $m($D['total']) . ' = ' . $pc($D['total'], $D['sales']) . ' of sales';
    $T[] = 'Usual (the other days together): sales ' . $m($base['sales']) . ' | commission ' . $m($base['total']) . ' = ' . $pc($base['total'], $base['sales']) . ' of sales';
    $T[] = 'At the usual rate this day would pay: ' . $m($ideal); $T[] = 'EXTRA paid on this day: ' . ($D['total'] - $ideal >= 0 ? '+' : '') . $m($D['total'] - $ideal);
    // 🧮 the same day with NO offers at all: every order paid by the price chart only (the same engine, the offers list left empty). Marketplace orders keep their flat %.
    $noR = cm_day($pdo, $day, $ch, [], $boosts); $noOk = empty($noR['error']); $N = $noOk ? $sum($noR['rows']) : null; $sg = function ($v) use ($m) { return ($v >= 0 ? '+' : '') . $m($v); };
    if ($noOk) $T[] = 'With NO offers (price chart only) this day would pay: ' . $m($N['total']) . ' | the offers cost: ' . $sg($D['total'] - $N['total']) . '   (details in part 6)';
    $T[] = ''; $T[] = '2. WHICH PART OF THE COMMISSION THE EXTRA IS IN   (part | this day | % of sales | usual % | extra)';
    foreach ($parts as $k => $lab) { $u = $base['sales'] > 0 ? $base[$k] / $base['sales'] : 0.0; $ex = $D[$k] - $D['sales'] * $u; if (abs($D[$k]) < 0.5 && abs($base[$k]) < 0.5) continue;
        $T[] = $lab . ' | ' . $m($D[$k]) . ' | ' . $pc($D[$k], $D['sales']) . ' | ' . number_format($u * 100, 2) . '% | ' . ($ex >= 0 ? '+' : '') . $m($ex); }
    $T[] = ''; $T[] = '3. WHO WAS PAID ABOVE THEIR OWN USUAL RATE   (name | sales | target | commission | % | own usual % | extra | why)';
    $ppl = []; foreach ($r['rows'] as $x) { if ((float)$x['sales'] <= 0 && (float)$x['total'] <= 0) continue; $id = (int)$x['id']; $has = isset($own[$id]) && $own[$id][0] > 0; $ur = $has ? $own[$id][1] / $own[$id][0] : $rate;
        $why = []; if ((float)$x['bonus'] > 0) $why[] = '+' . (float)$x['bonus'] . '% ' . ($x['bonus_rule'] !== '' ? 'target bonus "' . $x['bonus_rule'] . '"' : ($x['boost'] !== '' ? 'boost "' . $x['boost'] . '"' : 'over-target extra')) . ' = ' . $m($x['extra']);
        if ((float)($x['tk_pct'] ?? 0) > 0) $why[] = '+' . (float)$x['tk_pct'] . '% ticket bonus = ' . $m($x['tk_extra']); if ((float)$x['offer_com'] > 0) $why[] = 'offers ' . $m($x['offer_com']); if ((float)$x['x_com'] > 0) $why[] = 'gel/attar/others ' . $m($x['x_com']);
        if ((float)($x['fix_com'] ?? 0) > 0) $why[] = 'typed by hand ' . $m($x['fix_com']); if ((int)$x['orders'] > 0 && empty($x['code_ok'])) $why[] = 'below the code limit';
        $ppl[] = [(float)$x['total'] - (float)$x['sales'] * $ur, $x['name'] . ' | ' . $m($x['sales']) . ' | ' . $m($x['target']) . ' | ' . $m($x['total']) . ' | ' . $pc($x['total'], $x['sales']) . ' | ' . number_format($ur * 100, 2) . '%' . ($has ? '' : ' (team rate: no sales on the other days)') . ' | %EX% | ' . ($why ? implode('; ', $why) : 'chart only')]; }
    usort($ppl, function ($a, $b) { return $b[0] <=> $a[0]; });
    foreach ($ppl as $p) $T[] = str_replace('%EX%', ($p[0] >= 0 ? '+' : '') . $m($p[0]), $p[1]);
    $T[] = ''; $T[] = '4. THE RULES THIS DAY\'S ORDERS WERE PAID BY   (rule | orders | sales | commission | %)';
    $g = []; foreach ($r['rows'] as $x) foreach ((array)$x['lines'] as $l) { $k = (string)$l['rule']; if ($k === 'chart') $k = 'chart ' . (float)$l['pct'] . '%'; elseif ((float)$l['pct'] > 0) $k .= ' (' . (float)$l['pct'] . '%)'; if (empty($l['code']) && empty($x['code_ok']) && $l['rule'] === 'chart') $k .= ' · no code';
        if (!isset($g[$k])) $g[$k] = [0, 0.0, 0.0]; $g[$k][0]++; $g[$k][1] += (float)$l['price']; $g[$k][2] += (float)($l['paid'] ?? $l['com']); }
    uasort($g, function ($a, $b) { return $b[2] <=> $a[2]; }); foreach ($g as $k => $v) $T[] = $k . ' | ' . $v[0] . ' | ' . $m($v[1]) . ' | ' . $m($v[2]) . ' | ' . $pc($v[2], $v[1]);
    $T[] = ''; $T[] = '5. DAY BY DAY   (day | sales | orders | commission | % | of it bonus + ticket bonus)';
    $T[] = $day . ' ' . date('D', strtotime($day)) . ' | ' . $m($D['sales']) . ' | ' . $D['orders'] . ' | ' . $m($D['total']) . ' | ' . $pc($D['total'], $D['sales']) . ' | ' . $m($D['extra'] + $D['tk_extra']) . '   <- this day';
    foreach ($days as $x) $T[] = $x[0] . ' ' . date('D', strtotime($x[0])) . ' | ' . $m($x[1]['sales']) . ' | ' . $x[1]['orders'] . ' | ' . $m($x[1]['total']) . ' | ' . $pc($x[1]['total'], $x[1]['sales']) . ' | ' . $m($x[1]['extra'] + $x[1]['tk_extra']);
    if ($noOk) {
        $alt = []; foreach ($noR['rows'] as $x) foreach ((array)$x['lines'] as $l) if ((string)($l['key'] ?? '') !== '') $alt[(string)$l['key']] = $l;
        $byId = []; foreach ((array)$offers as $o) $byId[(int)$o['id']] = $o; $G = []; $c = ['n' => 0, 'less' => 0, 'lessA' => 0.0, 'more' => 0, 'moreA' => 0.0, 'same' => 0, 'np' => 0, 'npA' => 0.0];
        foreach ($r['rows'] as $x) foreach ((array)$x['lines'] as $l) { if (!preg_match('/^offer #(\d+)/', (string)$l['rule'], $mm)) continue; $id = (int)$mm[1]; $a = $alt[(string)($l['key'] ?? '')] ?? null;
            $paid = (float)($l['paid'] ?? $l['com']); $ap = $a ? (float)($a['paid'] ?? $a['com']) : 0.0; $np = !$a || (string)$a['rule'] === 'ML not priced'; $d = $paid - $ap; $ar = $np ? 'chart cannot price' : ((float)$a['pct'] > 0 ? (float)$a['pct'] . '%' : (string)$a['rule']);
            if (!isset($G[$id])) $G[$id] = ['n' => 0, 's' => 0.0, 'p' => 0.0, 'a' => 0.0, 'r' => []]; $G[$id]['n']++; $G[$id]['s'] += (float)$l['price']; $G[$id]['p'] += $paid; $G[$id]['a'] += $ap; $G[$id]['r'][$ar] = ($G[$id]['r'][$ar] ?? 0) + 1;
            $c['n']++; if ($np) { $c['np']++; $c['npA'] += $paid; } elseif ($d > 0.5) { $c['less']++; $c['lessA'] += $d; } elseif ($d < -0.5) { $c['more']++; $c['moreA'] -= $d; } else $c['same']++; }
        uasort($G, function ($a, $b) { return ($b['p'] - $b['a']) <=> ($a['p'] - $a['a']); });
        $T[] = ''; $T[] = '6. IF THERE WERE NO OFFERS   (every order paid by the price chart only; bonuses counted again on the new amounts)';
        $T[] = 'Commission as it is: ' . $m($D['total']) . ' | with no offers: ' . $m($N['total']) . ' | the offers cost: ' . $sg($D['total'] - $N['total']);
        $T[] = 'Orders paid by an offer: ' . $c['n'] . ' | the chart would pay LESS on ' . $c['less'] . ' (the offer gives ' . $m($c['lessA']) . ' more) | the chart would pay MORE on ' . $c['more'] . ' (the offer gives ' . $m($c['moreA']) . ' less) | the same on ' . $c['same']
            . ' | the chart has no price for ' . $c['np'] . ' (they would pay 0 without the offer; the offer pays ' . $m($c['npA']) . ')';
        $T[] = '(offer | its pack | orders | sales | the offer paid | the chart would pay | the offer costs | what the chart gives these orders | chart prices for this ML)';
        foreach ($G as $id => $v) { $o = $byId[$id] ?? null; $pk = $o ? (int)$o['ml'] . ' ml at ' . $m($o['price']) . ' = ' . (float)$o['pct'] . '%' : '?'; $lad = '';
            if ($o && function_exists('cm_row_prices')) { $pr = cm_row_prices($ch, (int)$o['ml']); if ($pr) { $z = []; foreach ($pr as $j => $pv) if ($pv > 0) $z[] = $m($pv) . '=' . (float)($ch['cols'][$j] ?? 0) . '%'; $lad = implode(' ', $z); } }
            arsort($v['r']); $rs = []; foreach ($v['r'] as $k => $n2) $rs[] = $n2 . ' at ' . $k;
            $T[] = 'offer #' . $id . ' | ' . $pk . ' | ' . $v['n'] . ' | ' . $m($v['s']) . ' | ' . $m($v['p']) . ' | ' . $m($v['a']) . ' | ' . $sg($v['p'] - $v['a']) . ' | ' . implode(', ', $rs) . ' | ' . ($lad !== '' ? $lad : 'no chart row for this ML'); }
    }
    // 🔢 THE CODE RULE (owner, 30 Nov 2026): who reached the code limit, what was really cut, and what would be cut if every order (website orders too) counted.
    // Today the engine leaves website / manual orders out of the limit and never halves them, so nearly nothing is cut. Worked out from the day's own order lines; nothing is changed.
    $lim = function_exists('cm_code_limit') ? cm_code_limit($pdo, $day, (float)($ch['codepct'] ?? 0)) : (float)($ch['codepct'] ?? 0); $nf = (float)($ch['nocode'] ?? 50) / 100; $P = []; $cutNow = 0.0; $cutNowN = 0; $engOk = 0; $engNo = 0;
    foreach ($r['rows'] as $x) { if ((int)$x['orders'] <= 0) continue; if (!empty($x['code_ok'])) $engOk++; else $engNo++;
        $p = ['name' => $x['name'], 'n' => 0, 'c' => 0, 'nc' => 0, 'paid' => 0.0, 'cut' => 0.0];
        foreach ((array)$x['lines'] as $l) { $rl = (string)$l['rule']; if (strpos($rl, 'offer marketplace') === 0 || $rl === 'birthday') continue;      // these never need a code
            $p['n']++; if (!empty($l['code'])) { $p['c']++; continue; } $p['nc']++;
            $full = (float)$l['price'] * (float)$l['pct'] / 100; $com = (float)$l['com']; if (!empty($l['fixed']) || $full <= 0) continue;               // typed by hand / not priced: no rule to apply
            if ($com < $full * (1 + $nf) / 2 - 0.01 && $nf < 1) { $cutNow += $full - $com; $cutNowN++; continue; }                                        // this order was already paid at the no-code rate
            $p['paid'] += $com; $p['cut'] += $com * (1 - $nf); }
        if ($p['n'] > 0) $P[] = $p; }
    $okN = 0; $noN = 0; $ncN = 0; $ncPaid = 0.0; $would = 0.0; $rowsT = [];
    foreach ($P as $p) { $pct = $p['c'] / $p['n'] * 100; $nd = function_exists('cm_code_need') ? cm_code_need($p['n'], $lim) : (int)ceil($p['n'] * $lim / 100); $ok = $nd > 0 && $p['c'] >= $nd;   /* the engine's own rounding of the limit */ if ($ok) $okN++; else { $noN++; $ncN += $p['nc']; $ncPaid += $p['paid']; $would += $p['cut']; }
        $rowsT[] = [$ok ? 0 : $p['cut'], $p['name'] . ' | ' . $p['n'] . ' | ' . $p['c'] . ' | ' . round($pct) . '% | ' . ($ok ? 'YES' : 'no') . ' | ' . $p['nc'] . ' | ' . $m($p['paid']) . ' | ' . ($ok ? '0 (reached the limit)' : $m($p['cut']))]; }
    usort($rowsT, function ($a, $b) { return $b[0] <=> $a[0]; });
    $T[] = ''; $T[] = '7. THE CODE RULE   (limit: ' . (float)$lim . '% of a person\'s orders must carry a code; below it an order without a code pays ' . (float)($nf * 100) . '%)';
    $wOn = function_exists('cm_web_code_on') && cm_web_code_on($pdo, $day);
    $T[] = ($wOn ? 'As the engine counts this day (website orders count for the limit and are cut like every order): reached ' : 'As the engine counts this day (website orders are exempt on this day: left out of the limit, never cut): reached ') . $engOk . ' people | did not ' . $engNo . ' people | really cut on this day: ' . $cutNowN . ' orders, ' . $m($cutNow);
    $T[] = 'If EVERY order counted (website orders too): reached ' . $okN . ' people | did not ' . $noN . ' people';
    $T[] = '  those ' . $noN . ' people have ' . $ncN . ' orders without a code, paid ' . $m($ncPaid) . ' in full | by the rule they would pay ' . $m($ncPaid - $would) . ' | NOT CUT today: ' . $m($would) . '   (before bonuses)';
    $T[] = '(name | orders | with a code | code % | reached ' . (float)$lim . '%? | orders without a code | paid on them | would be cut)';
    foreach ($rowsT as $x) $T[] = $x[1];
    // ✏️ every order whose commission was typed by hand, 🎯 the ticket bonus, 💳 the prepaid rule, ⚙️ the settings in force — then the SHORT ANSWER, put on top
    $hand = []; $handUp = 0.0; $handT = 0.0; $sumPrice = 0.0; $sumCom = 0.0;
    foreach ($r['rows'] as $x) foreach ((array)$x['lines'] as $l) { if (strpos((string)$l['rule'], 'offer marketplace') !== 0) { $sumPrice += (float)$l['price']; $sumCom += (float)($l['paid'] ?? $l['com']); }
        if (empty($l['fixed'])) continue; $calc = (float)($l['calc'] ?? 0); $ty = (float)$l['com']; $handUp += $ty - $calc; $handT += $ty;
        $hand[] = [$ty - $calc, $x['name'] . ' | ' . (string)($l['order'] ?? '') . ' | ' . (int)$l['ml'] . ' ml | ' . $m($l['price']) . ' | ' . (string)$l['rule'] . ' | ' . $m($calc) . ' | ' . $m($ty) . ' | ' . $sg($ty - $calc) . ' | ' . (string)($l['fix_by'] ?? '') . ' | ' . mb_substr((string)($l['fix_note'] ?? ''), 0, 80)]; }
    usort($hand, function ($a, $b) { return $b[0] <=> $a[0]; });
    $T[] = ''; $T[] = '8. COMMISSION TYPED BY HAND   (' . count($hand) . ' orders, ' . $m($handT) . ' typed; the rules alone would give ' . $m($handT - $handUp) . ')';
    if ($hand) { $T[] = '(name | order | ML | price | rule | the rules worked out | typed | difference | typed by | note)'; foreach ($hand as $h) $T[] = $h[1]; }
    $tkc = function_exists('tk_cfg') ? tk_cfg($pdo) : null; $tkN = 0; $tkNear = 0; $bnN = 0; $bn = [];
    foreach ($r['rows'] as $x) { if ((float)($x['tk_pct'] ?? 0) > 0) $tkN++; elseif ($tkc && (int)$x['orders'] >= (int)$tkc['min'] && (float)($x['tk_ticket'] ?? 0) > 0) $tkNear++;
        if ((float)$x['bonus'] > 0) { $bnN++; $k = $x['bonus_rule'] !== '' ? 'target bonus "' . $x['bonus_rule'] . '"' : ($x['boost'] !== '' ? 'boost "' . $x['boost'] . '"' : 'over-target extra'); if (!isset($bn[$k])) $bn[$k] = [0, 0.0]; $bn[$k][0]++; $bn[$k][1] += (float)$x['extra']; } }
    $T[] = ''; $T[] = '9. BONUSES ON TOP OF THE ORDERS';
    $T[] = 'Ticket bonus: ' . ($tkc ? (($tkc['on'] && $tkc['pay']) ? 'ON' : 'off') . ' | a day whose average order reaches ' . $m($tkc['goal']) . ' (at least ' . (int)$tkc['min'] . ' orders) pays +' . (float)$tkc['pct'] . '% on the whole day' : 'settings not readable') . ' | got it: ' . $tkN . ' people, ' . $m($D['tk_extra']) . ' | had enough orders but missed the goal: ' . $tkNear;
    $T[] = 'Target bonus / boost / over-target extra: ' . $bnN . ' people, ' . $m($D['extra']); foreach ($bn as $k => $v) $T[] = '  ' . $k . ': ' . $v[0] . ' people, ' . $m($v[1]);
    $preP = (float)($ch['prepaid'] ?? 0); $upl = max(0.0, $sumPrice - ($D['sales'])); $preCost = $sumPrice > 0 ? $upl * $sumCom / $sumPrice : 0.0;      // prepaid orders are counted at the price before the prepaid discount
    $actOff = 0; foreach ((array)$offers as $o) if (!empty($o['active'])) $actOff++; $actBo = []; foreach ((array)$boosts as $b) if (!empty($b['active']) && $b['from_date'] <= $day && $b['to_date'] >= $day) $actBo[] = (string)$b['name'];
    $T[] = ''; $T[] = '10. THE SETTINGS IN FORCE';
    $T[] = 'Price chart columns: ' . implode('% ', array_map('floatval', (array)($ch['cols'] ?? []))) . '% | below the lowest chart price: ' . (float)($ch['floor'] ?? 0) . '% | an offer matches within ' . (float)($ch['window'] ?? 0) . ' rupees of its price';
    $T[] = 'Code rule: limit ' . (float)$lim . '%, an order without a code pays ' . (float)($nf * 100) . '% ' . ($wOn ? '(website orders too)' : '(website orders exempt on this day)') . ' | prepaid orders are counted at the price before the ' . $preP . '% discount | marketplace orders: flat ' . (function_exists('mp_flat_pct') ? (float)mp_flat_pct($pdo) : 6) . '%';
    $T[] = 'Offers switched on: ' . $actOff . ' | offers that paid on this day: ' . (isset($G) ? count($G) : 0) . ' | boosts running this day: ' . ($actBo ? implode(', ', $actBo) : 'none');
    $offCost = $noOk ? $D['total'] - $N['total'] : 0.0; $adds = $offCost + $would + $D['tk_extra'] + $D['extra'] + max(0.0, $handUp) + $preCost;
    $S = ['', '0. SHORT ANSWER   (what this day pays above the plain price chart, biggest first; details in the parts below)', 'Commission paid: ' . $m($D['total']) . ' on sales ' . $m($D['sales']) . ' = ' . $pc($D['total'], $D['sales'])];
    $items = [[$offCost, 'Offers: packs sold below the chart price but paid a flat % (' . (isset($c) ? $c['n'] : 0) . ' orders) - part 6'], [$would, 'Code rule not applied: ' . $ncN . ' orders without a code paid in full - part 7'], [$D['tk_extra'], 'Ticket bonus (' . $tkN . ' people) - part 9'],
        [$D['extra'], 'Target bonus / boost / over-target extra (' . $bnN . ' people) - part 9'], [max(0.0, $handUp), 'Typed by hand above what the rules worked out (' . count($hand) . ' orders) - part 8'], [$preCost, 'Prepaid orders counted at the price before the ' . $preP . '% discount (about)']];
    usort($items, function ($a, $b) { return $b[0] <=> $a[0]; }); foreach ($items as $it) $S[] = '  ' . $sg($it[0]) . ' | ' . $it[1];
    $S[] = 'All of these together: ' . $sg($adds) . ' | with none of them the day would pay about ' . $m($D['total'] - $adds) . ' = ' . $pc($D['total'] - $adds, $D['sales']) . ' of sales   (about: the items overlap a little)';
    array_splice($T, 2, 0, $S);
    $T[] = 'END';
    return ['ok' => true, 'code_cut_missed' => round($would), 'no_offers' => $noOk ? round($N['total']) : null, 'day' => $day, 'sales' => round($D['sales']), 'commission' => round($D['total'], 2), 'usual_pct' => round($rate * 100, 2), 'ideal' => round($ideal), 'extra' => round($D['total'] - $ideal), 'text' => implode("\n", $T)];
}
/** 🔢 The code rule over a DATE RANGE (owner, 30 Nov 2026: "not one date at a time"). Read-only, by the live engine (cm_day): every day of the range one under the other
 *  (is the website rule on, the limit, the commission, who reached the limit, what was cut), then every person over the whole range, then person by day where something was cut.
 *  "Cut" = what the no-code rate took off the orders without a code (before bonuses). Plain text to copy; at most 31 days. */
function cm_code_range(PDO $pdo, string $from, string $to): array {
    @set_time_limit(240); if ($to < $from) { $x = $from; $from = $to; $to = $x; } if ((strtotime($to) - strtotime($from)) / 86400 > 30) $from = date('Y-m-d', strtotime($to . ' -30 day'));
    $ch = cm_chart($pdo); $offers = cm_offers($pdo); $boosts = cm_boosts($pdo); $nf = (float)($ch['nocode'] ?? 50) / 100; $m = function ($v) { return number_format((float)$v, 0, '.', ','); };
    $dayL = []; $P = []; $PD = []; $tot = ['sales' => 0.0, 'com' => 0.0, 'cutN' => 0, 'cut' => 0.0];
    for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
        $r = cm_day($pdo, $d, $ch, $offers, $boosts); if (!empty($r['error'])) { $dayL[] = $d . ' | could not be counted: ' . $r['error']; continue; }
        $on = function_exists('cm_web_code_on') && cm_web_code_on($pdo, $d); $lim = function_exists('cm_code_limit') ? cm_code_limit($pdo, $d, (float)($ch['codepct'] ?? 0)) : (float)($ch['codepct'] ?? 0);
        $ds = 0.0; $dc = 0.0; $okN = 0; $noN = 0; $cutN = 0; $cut = 0.0;
        foreach ($r['rows'] as $x) { if ((int)$x['orders'] <= 0) continue; $id = (int)$x['id']; $ds += (float)$x['sales']; $dc += (float)$x['total']; if (!empty($x['code_ok'])) $okN++; else $noN++;
            $n = 0; $c = 0; $nc = 0; $pn = 0; $pc = 0.0;
            foreach ((array)$x['lines'] as $l) { $rl = (string)$l['rule']; if (strpos($rl, 'offer marketplace') === 0 || $rl === 'birthday') continue; $n++; if (!empty($l['code'])) { $c++; continue; } $nc++;
                $full = (float)$l['price'] * (float)$l['pct'] / 100; $com = (float)$l['com']; if (!empty($l['fixed']) || $full <= 0 || $nf >= 1) continue;
                if ($com < $full * (1 + $nf) / 2 - 0.01) { $pn++; $pc += $full - $com; } }
            if (!isset($P[$id])) $P[$id] = ['name' => $x['name'], 'n' => 0, 'c' => 0, 'nc' => 0, 'pn' => 0, 'pc' => 0.0, 'com' => 0.0, 'days' => 0];
            $P[$id]['n'] += $n; $P[$id]['c'] += $c; $P[$id]['nc'] += $nc; $P[$id]['pn'] += $pn; $P[$id]['pc'] += $pc; $P[$id]['com'] += (float)$x['total']; $P[$id]['days']++;
            if ($pn > 0) $PD[] = [$x['name'], $d, $x['name'] . ' | ' . $d . ' | ' . $n . ' | ' . $c . ' | ' . ($n ? round($c / $n * 100) : 0) . '% | ' . (int)($x['code_need'] ?? 0) . ' | ' . $pn . ' | ' . $m($pc) . ' | ' . $m($x['total'])];
            $cutN += $pn; $cut += $pc; }
        $dayL[] = $d . ' ' . date('D', strtotime($d)) . ' | ' . ($on ? 'ON' : 'off (website orders exempt)') . ' | ' . (float)$lim . '% | ' . $m($ds) . ' | ' . $m($dc) . ' | ' . $okN . ' / ' . $noN . ' | ' . $cutN . ' | ' . $m($cut);
        $tot['sales'] += $ds; $tot['com'] += $dc; $tot['cutN'] += $cutN; $tot['cut'] += $cut;
    }
    uasort($P, function ($a, $b) { return $b['pc'] <=> $a['pc']; }); usort($PD, function ($a, $b) { return [$a[0], $a[1]] <=> [$b[0], $b[1]]; });
    $T = ['HRMS CODE RULE - DATE RANGE', 'from ' . $from . ' to ' . $to . ' | business days (Day timing) | an order without a code pays ' . (float)($nf * 100) . '% when the person is below the limit | made ' . date('Y-m-d H:i'), '',
        'TOTAL: sales ' . $m($tot['sales']) . ' | commission paid ' . $m($tot['com']) . ' | cut by the code rule: ' . $tot['cutN'] . ' orders, ' . $m($tot['cut']) . '   (before bonuses; without the cut the commission would be about ' . $m($tot['com'] + $tot['cut']) . ')', '',
        '1. DAY BY DAY   (day | code rule on website orders | limit | sales | commission paid | people who reached the limit / did not | orders cut | cut)'];
    foreach ($dayL as $l) $T[] = $l;
    $T[] = ''; $T[] = '2. PERSON BY PERSON, the whole range   (name | days | orders | with a code | code % | orders without a code | orders cut | cut | commission paid)';
    foreach ($P as $p) $T[] = $p['name'] . ' | ' . $p['days'] . ' | ' . $p['n'] . ' | ' . $p['c'] . ' | ' . ($p['n'] ? round($p['c'] / $p['n'] * 100) : 0) . '% | ' . $p['nc'] . ' | ' . $p['pn'] . ' | ' . $m($p['pc']) . ' | ' . $m($p['com']);
    $T[] = ''; $T[] = '3. PERSON BY DAY, only the days with a cut   (name | day | orders | with a code | code % | codes needed | orders cut | cut | commission paid that day)';
    foreach ($PD as $l) $T[] = $l[2]; if (!$PD) $T[] = '(nothing was cut in this range)';
    $T[] = 'END';
    return ['ok' => true, 'from' => $from, 'to' => $to, 'cut' => round($tot['cut']), 'cut_orders' => $tot['cutN'], 'commission' => round($tot['com']), 'text' => implode("\n", $T)];
}

/** 🏷 The OFFERS over a date range (owner, 30 Nov 2026: "the whole month: which offers ran the most, sold below the price chart and still paid 6%, and by ticket size").
 *  Read-only, by the live engine (one cm_day a day). For every order an offer paid, what the price chart would pay for the same size and price (same code rule) is worked out,
 *  so each offer shows: its pack, the chart's price for the same %, how much cheaper the pack is, orders, average order, what it paid, what the chart would pay, the cost.
 *  Then the orders by size of the order (ticket) and day by day. Amounts are the orders' own commission, before bonuses. Text to copy; at most 31 days. */
function cm_offer_range(PDO $pdo, string $from, string $to): array {
    @set_time_limit(240); if ($to < $from) { $x = $from; $from = $to; $to = $x; } if ((strtotime($to) - strtotime($from)) / 86400 > 30) $from = date('Y-m-d', strtotime($to . ' -30 day'));
    $ch = cm_chart($pdo); $offers = cm_offers($pdo); $boosts = cm_boosts($pdo); $m = function ($v) { return number_format((float)$v, 0, '.', ','); }; $sg = function ($v) use ($m) { return ($v >= 0 ? '+' : '') . $m($v); };
    $pc = function ($a, $b) { return $b > 0 ? number_format($a / $b * 100, 2) . '%' : '-'; };
    $bands = [[0, 'under 1,000'], [1000, '1,000 - 1,999'], [2000, '2,000 - 2,499'], [2500, '2,500 - 2,999'], [3000, '3,000 - 3,999'], [4000, '4,000 - 5,999'], [6000, '6,000 and more']];
    $B = []; foreach ($bands as $i => $b) $B[$i] = ['n' => 0, 's' => 0.0, 'c' => 0.0, 'on' => 0, 'cost' => 0.0];
    $G = []; $dayL = []; $A = ['n' => 0, 's' => 0.0, 'c' => 0.0]; $O = ['n' => 0, 's' => 0.0, 'p' => 0.0, 'a' => 0.0, 'np' => 0]; $C = ['n' => 0, 's' => 0.0, 'c' => 0.0];
    for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
        $r = cm_day($pdo, $d, $ch, $offers, $boosts); if (!empty($r['error'])) { $dayL[] = $d . ' | could not be counted: ' . $r['error']; continue; }
        $dn = 0; $don = 0; $dp = 0.0; $da = 0.0;
        foreach ($r['rows'] as $x) foreach ((array)$x['lines'] as $l) { $rl = (string)$l['rule']; if (strpos($rl, 'offer marketplace') === 0) continue;      // Myntra / Amazon / Flipkart: a flat %, not a price offer
            $price = (float)$l['price']; $com = (float)$l['com']; $paid = (float)($l['paid'] ?? $com); $dn++; $A['n']++; $A['s'] += $price; $A['c'] += $paid;
            $bi = 0; foreach ($bands as $i => $b) if ($price >= $b[0]) $bi = $i; $B[$bi]['n']++; $B[$bi]['s'] += $price; $B[$bi]['c'] += $paid;
            if (!preg_match('/^offer #(\d+)/', $rl, $mm)) { $C['n']++; $C['s'] += $price; $C['c'] += $paid; continue; }
            $id = (int)$mm[1]; $full = $price * (float)$l['pct'] / 100; $f = ($full > 0 && empty($l['fixed'])) ? min(1.0, $com / $full) : 1.0;      // the code rule this order was paid by (1 = full, 0.5 = no code)
            $cp = cm_pct($ch, (int)$l['ml'], $price); $alt = $cp === null ? 0.0 : $price * (float)$cp / 100 * $f; if (!empty($l['fixed'])) $alt = $com;      // typed by hand: no offer cost counted
            if (!isset($G[$id])) $G[$id] = ['n' => 0, 's' => 0.0, 'p' => 0.0, 'a' => 0.0, 'days' => [], 'r' => []];
            $G[$id]['n']++; $G[$id]['s'] += $price; $G[$id]['p'] += $com; $G[$id]['a'] += $alt; $G[$id]['days'][$d] = 1; $k = $cp === null ? 'no chart price' : (float)$cp . '%'; $G[$id]['r'][$k] = ($G[$id]['r'][$k] ?? 0) + 1;
            $O['n']++; $O['s'] += $price; $O['p'] += $com; $O['a'] += $alt; if ($cp === null) $O['np']++; $B[$bi]['on']++; $B[$bi]['cost'] += $com - $alt; $don++; $dp += $com; $da += $alt; }
        $dayL[] = $d . ' ' . date('D', strtotime($d)) . ' | ' . $dn . ' | ' . $don . ' (' . ($dn ? round($don / $dn * 100) : 0) . '%) | ' . $m($dp) . ' | ' . $m($da) . ' | ' . $sg($dp - $da);
    }
    uasort($G, function ($a, $b) { return ($b['p'] - $b['a']) <=> ($a['p'] - $a['a']); }); $byId = []; foreach ((array)$offers as $o) $byId[(int)$o['id']] = $o;
    $T = ['HRMS OFFERS - DATE RANGE', 'from ' . $from . ' to ' . $to . ' | business days (Day timing) | order values are the price before the prepaid discount | amounts are the orders\' own commission, before bonuses | made ' . date('Y-m-d H:i'), '',
        'ALL ORDERS: ' . $A['n'] . ' | sales ' . $m($A['s']) . ' | commission ' . $m($A['c']) . ' = ' . $pc($A['c'], $A['s']) . ' | average order ' . $m($A['n'] ? $A['s'] / $A['n'] : 0),
        'PAID BY AN OFFER: ' . $O['n'] . ' orders (' . ($A['n'] ? round($O['n'] / $A['n'] * 100) : 0) . '% of the orders) | sales ' . $m($O['s']) . ' | average order ' . $m($O['n'] ? $O['s'] / $O['n'] : 0) . ' | the offers paid ' . $m($O['p']) . ' = ' . $pc($O['p'], $O['s']),
        '  the price chart would pay these orders ' . $m($O['a']) . ' = ' . $pc($O['a'], $O['s']) . ' | THE OFFERS COST: ' . $sg($O['p'] - $O['a']) . ($O['np'] ? ' | ' . $O['np'] . ' of them have no chart price (counted 0 by the chart)' : ''),
        'PAID BY THE PRICE CHART: ' . $C['n'] . ' orders | sales ' . $m($C['s']) . ' | average order ' . $m($C['n'] ? $C['s'] / $C['n'] : 0) . ' | commission ' . $m($C['c']) . ' = ' . $pc($C['c'], $C['s']), '',
        '1. OFFER BY OFFER, the most expensive first   (offer | its pack | chart price for the same % | the pack is cheaper by | days it paid | orders | average order | sales | the offer paid | the chart would pay | the offer costs | what the chart gives these orders)'];
    foreach ($G as $id => $v) { $o = $byId[$id] ?? null; $pk = $o ? (int)$o['ml'] . ' ml at ' . $m($o['price']) . ' = ' . (float)$o['pct'] . '%' : '?'; $same = '-'; $gap = '-';
        if ($o) { $pr = cm_row_prices($ch, (int)$o['ml']); if ($pr) foreach ($pr as $j => $pv) if ($pv > 0 && abs((float)($ch['cols'][$j] ?? -1) - (float)$o['pct']) < 0.001) { $same = $m($pv); $gap = $m($pv - (float)$o['price']); } }
        arsort($v['r']); $rs = []; foreach ($v['r'] as $k => $n2) $rs[] = $n2 . ' at ' . $k;
        $T[] = 'offer #' . $id . ' | ' . $pk . ' | ' . $same . ' | ' . $gap . ' | ' . count($v['days']) . ' | ' . $v['n'] . ' | ' . $m($v['s'] / $v['n']) . ' | ' . $m($v['s']) . ' | ' . $m($v['p']) . ' | ' . $m($v['a']) . ' | ' . $sg($v['p'] - $v['a']) . ' | ' . implode(', ', $rs); }
    if (!$G) $T[] = '(no order was paid by an offer in this range)';
    $T[] = ''; $T[] = '2. BY THE SIZE OF THE ORDER (ticket)   (order value | orders | share of the orders | sales | commission | % of sales | of them paid by an offer | the offers cost here)';
    foreach ($bands as $i => $b) { $v = $B[$i]; if (!$v['n']) continue; $T[] = $b[1] . ' | ' . $v['n'] . ' | ' . round($v['n'] / max(1, $A['n']) * 100) . '% | ' . $m($v['s']) . ' | ' . $m($v['c']) . ' | ' . $pc($v['c'], $v['s']) . ' | ' . $v['on'] . ' (' . round($v['on'] / $v['n'] * 100) . '%) | ' . $sg($v['cost']); }
    $T[] = ''; $T[] = '3. DAY BY DAY   (day | orders | paid by an offer | the offers paid | the chart would pay | the offers cost)'; foreach ($dayL as $l) $T[] = $l;
    $T[] = 'END';
    return ['ok' => true, 'from' => $from, 'to' => $to, 'offer_orders' => $O['n'], 'offer_paid' => round($O['p']), 'chart_would' => round($O['a']), 'cost' => round($O['p'] - $O['a']), 'text' => implode("\n", $T)];
}

/** 🩺 The ORDERS of a date range checked for double counting (owner, 30 Nov 2026: "was anything counted extra or twice?"). Read-only, by the live engine (one cm_day a day):
 *  an order that is paid more than once (to two people, on two days, or twice to one person), an order paid far above the top of the price chart, orders the chart could not price,
 *  orders typed by hand, and the engine's own total per day (the page compares it with what it shows). Plain text lines; at most 31 days. */
function cm_month_check(PDO $pdo, string $from, string $to): array {
    @set_time_limit(240); if ($to < $from) { $x = $from; $from = $to; $to = $x; } if ((strtotime($to) - strtotime($from)) / 86400 > 30) $from = date('Y-m-d', strtotime($to . ' -30 day'));
    $ch = cm_chart($pdo); $offers = cm_offers($pdo); $boosts = cm_boosts($pdo); $m = function ($v) { return number_format((float)$v, 0, '.', ','); };
    $top = 0.0; foreach ((array)($ch['cols'] ?? []) as $c) $top = max($top, (float)$c); foreach ((array)$offers as $o) $top = max($top, (float)$o['pct']); if ($top <= 0) $top = 7.0;
    $seen = []; $days = []; $high = []; $noMl = 0; $noMlS = 0.0; $np = 0; $npS = 0.0; $hand = 0; $handA = 0.0; $orders = 0; $tot = 0.0; $err = [];
    for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
        $r = cm_day($pdo, $d, $ch, $offers, $boosts); if (!empty($r['error'])) { $err[] = $d . ': ' . $r['error']; continue; } $dt = 0.0; $dn = 0;
        foreach ($r['rows'] as $x) { $dt += (float)$x['total'];
            foreach ((array)$x['lines'] as $l) { $dn++; $orders++; $k = (string)($l['key'] ?? ''); $paid = (float)($l['paid'] ?? $l['com']); $price = (float)$l['price'];
                if ($k !== '') $seen[$k][] = [$x['name'], $d, $paid, (string)($l['order'] ?? '')];
                if ((string)$l['rule'] === 'no ML') { $noMl++; $noMlS += $price; } if ((string)$l['rule'] === 'ML not priced') { $np++; $npS += $price; }
                if (!empty($l['fixed'])) { $hand++; $handA += (float)$l['com']; }
                elseif ($price > 0 && $paid > $price * ($top + 1.0) / 100 + 1) $high[] = [$paid / $price, $x['name'] . ' | ' . $d . ' | ' . (string)($l['order'] ?? '') . ' | price ' . $m($price) . ' | paid ' . $m($paid) . ' = ' . number_format($paid / $price * 100, 1) . '% | ' . (string)$l['rule']]; } }
        $days[$d] = ['orders' => $dn, 'total' => round($dt, 2)]; $tot += $dt;
    }
    $dup = []; $dupA = 0.0; foreach ($seen as $k => $v) { if (count($v) < 2) continue; $parts = []; $extra = 0.0; foreach ($v as $i => $w) { $parts[] = $w[0] . ' ' . $w[1] . ' ' . $m($w[2]); if ($i > 0) $extra += $w[2]; } $dupA += $extra; $dup[] = [$extra, ($v[0][3] !== '' ? $v[0][3] : $k) . ' | counted ' . count($v) . ' times | ' . implode(' ; ', $parts)]; }
    usort($dup, function ($a, $b) { return $b[0] <=> $a[0]; }); usort($high, function ($a, $b) { return $b[0] <=> $a[0]; });
    $T = ['ORDERS CHECK (the commission engine, ' . $from . ' to ' . $to . '): ' . $orders . ' orders | commission ' . $m($tot)];
    $T[] = 'Orders counted MORE THAN ONCE: ' . count($dup) . ($dup ? ' | paid again: ' . $m($dupA) : '   -> none: no order is paid twice'); foreach (array_slice($dup, 0, 60) as $x) $T[] = '  ! ' . $x[1];
    $T[] = 'Orders paid above ' . (float)($top + 1) . '% of their price (the chart and the offers stop at ' . (float)$top . '%): ' . count($high) . ($high ? '' : '   -> none'); foreach (array_slice($high, 0, 40) as $x) $T[] = '  ! ' . $x[1];
    $T[] = 'Orders the chart could not pay: no ML ' . $noMl . ' (sales ' . $m($noMlS) . ') | ML not in the chart ' . $np . ' (sales ' . $m($npS) . ')   -> they pay 0 until they are fixed';
    $T[] = 'Orders with a commission typed by hand: ' . $hand . ' | ' . $m($handA);
    foreach ($err as $e) $T[] = '  ! could not be counted: ' . $e;
    return ['ok' => true, 'from' => $from, 'to' => $to, 'orders' => $orders, 'total' => round($tot, 2), 'dups' => count($dup), 'dup_amount' => round($dupA, 2), 'high' => count($high), 'days' => $days, 'lines' => $T];
}

function cm_recount(PDO $pdo, $days = 10, $end = '') {
    $ch = cm_chart($pdo); $offers = cm_offers($pdo); $boosts = cm_boosts($pdo); $by = []; $err = ''; $today = function_exists('biz_today') ? biz_today($pdo) : date('Y-m-d');
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$end) && $end <= $today) $today = $end;   // the window ends on this day (a past month for Total Budgeting) instead of today
    for ($i = 0; $i < $days; $i++) {
        $d = date('Y-m-d', strtotime($today . ' -' . $i . ' day')); $r = cm_day($pdo, $d, $ch, $offers, $boosts); if ($r['error']) { $err = $r['error']; break; }
        foreach ($r['rows'] as $x) {
            $k = $x['id']; if (!isset($by[$k])) $by[$k] = ['id' => $k, 'name' => $x['name'], 'days' => 0, 'met' => 0, 'best_pct' => null, 'best_day' => '', 'new' => 0.0, 'old' => 0.0, 'old_known' => true, 'perday' => []];
            if (!$x['orders'] && !$x['target']) continue;
            $by[$k]['days']++; if ($x['target'] > 0 && $x['sales'] >= $x['target']) $by[$k]['met']++;
            if ($x['pct'] !== null && ($by[$k]['best_pct'] === null || $x['pct'] > $by[$k]['best_pct'])) { $by[$k]['best_pct'] = $x['pct']; $by[$k]['best_day'] = $d; }
            $by[$k]['new'] += $x['total']; if ($x['old'] === null) $by[$k]['old_known'] = false; else $by[$k]['old'] += $x['old'];
            $by[$k]['perday'][] = ['day' => $d, 'target' => $x['target'], 'sales' => $x['sales'], 'pct' => $x['pct'], 'new' => $x['total'], 'old' => $x['old']];
        }
    }
    $o = array_values(array_filter($by, function ($x) { return $x['days'] > 0; }));
    foreach ($o as &$x) { $x['new'] = round($x['new'], 2); $x['old'] = $x['old_known'] ? round($x['old'], 2) : null; $x['diff'] = $x['old'] === null ? null : round($x['new'] - $x['old'], 2); } unset($x);
    // 💰 each person's monthly salary (the people table is listed highest salary first, owner 18 Nov); basic salary when no monthly salary is set
    $sal = []; try { foreach ($pdo->query("SELECT employee_id, monthly_salary, basic_salary FROM employees")->fetchAll() as $e) $sal[(int)$e['employee_id']] = (float)$e['monthly_salary'] > 0 ? (float)$e['monthly_salary'] : (float)$e['basic_salary']; } catch (Throwable $e) { }
    foreach ($o as &$x) $x['salary'] = round($sal[(int)$x['id']] ?? 0, 2); unset($x);
    usort($o, function ($a, $b) { return $b['new'] <=> $a['new']; });
    return ['people' => $o, 'error' => $err, 'days' => $days, 'from' => date('Y-m-d', strtotime($today . ' -' . ($days - 1) . ' day')), 'to' => $today];
}
/** what is missing or odd, for the "Needs fixing" box at the top of Result */
function cm_needs(PDO $pdo, array $ch, array $offers, array $dayRes) {
    $n = [];
    if (empty($ch['rows'])) $n[] = ['sev' => 'bad', 'tab' => 'pricing', 'text' => 'The Pricing chart has no ML rows. Add them first.'];
    else {
        $empty = []; $bad = []; $gaps = [];
        foreach ($ch['rows'] as $r) {
            $p = array_map('floatval', $r['p']); if ($p[0] <= 0) { $empty[] = $r['ml']; continue; }
            if (in_array(0.0, $p, true)) $gaps[] = $r['ml'];
            $last = 1e9; foreach ($p as $v) { if ($v <= 0) continue; if ($v > $last) { $bad[] = $r['ml']; break; } $last = $v; }
        }
        if ($empty) $n[] = ['sev' => 'bad', 'tab' => 'pricing', 'text' => count($empty) . ' ML size' . (count($empty) === 1 ? ' has' : 's have') . ' no prices: ' . implode(', ', array_slice($empty, 0, 8)) . (count($empty) > 8 ? '…' : '') . ' ml. Orders of these sizes earn nothing until priced.'];
        if ($gaps) $n[] = ['sev' => 'bad', 'tab' => 'pricing', 'text' => count($gaps) . ' ML size' . (count($gaps) === 1 ? ' has' : 's have') . ' a blank price column (usually the new 5% column): ' . implode(', ', array_slice($gaps, 0, 8)) . (count($gaps) > 8 ? '…' : '') . ' ml. Orders are priced from the columns that are filled, so type the missing prices.'];
        if ($bad) $n[] = ['sev' => 'warn', 'tab' => 'pricing', 'text' => 'Prices must fall from the 7% column to the 3% column. Check: ' . implode(', ', array_slice($bad, 0, 8)) . ' ml.'];
        if (empty($ch['reviewed'])) $n[] = ['sev' => 'warn', 'tab' => 'pricing', 'text' => 'Check the prices once, especially the 5% and 4% columns (the 5% column is new and starts blank; the 4% column starts from your old 4% price), then press “I checked these prices”.'];
    }
    if ($dayRes['error']) $n[] = ['sev' => 'bad', 'tab' => 'result', 'text' => $dayRes['error']];
    $noT = []; $noMl = 0; $noPr = 0;
    foreach ($dayRes['rows'] as $r) { if ($r['target'] <= 0) $noT[] = $r['name']; $noMl += $r['no_ml']; $noPr += $r['not_priced']; }
    if ($noT) $n[] = ['sev' => 'warn', 'tab' => 'result', 'text' => count($noT) . ' ' . (count($noT) === 1 ? 'person has' : 'people have') . ' no target today: ' . implode(', ', array_slice($noT, 0, 6)) . (count($noT) > 6 ? '…' : '') . '.'];
    if ($noMl) $n[] = ['sev' => 'warn', 'tab' => 'result', 'text' => $noMl . ' order' . ($noMl === 1 ? ' has' : 's have') . ' no ML, so no commission is worked out for ' . ($noMl === 1 ? 'it' : 'them') . '.'];
    if ($noPr) $n[] = ['sev' => 'warn', 'tab' => 'pricing', 'text' => $noPr . ' order' . ($noPr === 1 ? ' is' : 's are') . ' of an ML size outside the chart.'];
    $today = function_exists('biz_today') ? biz_today($pdo) : date('Y-m-d');
    foreach ($offers as $o) if ((int)$o['active'] === 1 && $o['to_date'] && $o['to_date'] < $today && $o['to_date'] >= date('Y-m-d', strtotime($today . ' -3 day'))) $n[] = ['sev' => 'info', 'tab' => 'offers', 'text' => 'The ' . $o['ml'] . ' ml offer at ₹' . number_format((float)$o['price']) . ' ended on ' . date('j M', strtotime($o['to_date'])) . '. Main pricing applies again.'];
    foreach (cm_boosts($pdo) as $b) if ((int)$b['active'] === 1 && $b['to_date'] < $today && $b['to_date'] >= date('Y-m-d', strtotime($today . ' -3 day'))) $n[] = ['sev' => 'info', 'tab' => 'offers', 'text' => 'The boost “' . $b['name'] . '” ended (closed ' . date('j M', strtotime($b['to_date'] . ' +1 day')) . ' 10:00). Normal over-target steps apply again.'];
    return $n;
}

/* ============================== Part 2: the actions of the Commission screens ============================== */
/** $name = the action without its prefix ('cm_view', 'cm_recount' …). Always answers (json_response exits). */
function cm_action(PDO $pdo, string $name, array $auth, array $in, bool $isPost) {
    $by = (string)($auth['username'] ?? 'user');
    $post = function () use ($isPost) { if (!$isPost) json_response(['error' => 'Method not allowed.'], 405); };
    $adm = function () use ($auth) {
        if (in_array((string)($auth['role'] ?? ''), ['Admin', 'HR'], true)) return;
        foreach (['commission', 'commission_rules'] as $perm) if (function_exists('user_can') && user_can($auth, $perm)) return;
        json_response(['error' => 'Only Admin or HR can do this.'], 403);
    };
    $gid = function () use ($in) { return (int)($in['id'] ?? $_GET['id'] ?? 0); };
    $out = function ($r) { $ok = $r[0]; $msg = $r[1]; $code = $r[2] ?? 200; $extra = $r[3] ?? []; if (!$ok) json_response(['error' => $msg], $code); json_response(array_merge(['ok' => true, 'message' => $msg], $extra), $code); };
    switch ($name) {
    case 'cm_fix': {   // ✏️ type the commission of ONE order by hand (amount = '' or remove = 1 takes the typed amount away: the rules count it again)
        $adm(); $post(); cm_fixes($pdo);
        $key = mb_substr(trim((string)($in['key'] ?? '')), 0, 80); if ($key === '' || !preg_match('/^[A-Za-z0-9_\-]+:[A-Za-z0-9_\-]+$/', $key)) json_response(['error' => 'This order cannot be edited (no order key).'], 422);
        if (!empty($in['remove']) || trim((string)($in['amount'] ?? '')) === '') { $pdo->prepare("DELETE FROM cm_order_fix WHERE order_key = ?")->execute([$key]); json_response(['ok' => true, 'removed' => true]); }
        if (!is_numeric($in['amount'])) json_response(['error' => 'Type the commission as a number.'], 422);
        $amt = round((float)$in['amount'], 2); if ($amt < 0 || $amt > 500000) json_response(['error' => 'The commission must be between ₹0 and ₹5,00,000.'], 422);
        $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($in['day'] ?? '')) ? (string)$in['day'] : null;
        $pdo->prepare("INSERT INTO cm_order_fix (order_key, amount, calc, day, emp_id, note, by_user, at) VALUES (?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE amount = VALUES(amount), calc = VALUES(calc), day = VALUES(day), emp_id = VALUES(emp_id), note = VALUES(note), by_user = VALUES(by_user), at = VALUES(at)")
            ->execute([$key, $amt, is_numeric($in['calc'] ?? null) ? round((float)$in['calc'], 2) : null, $day, (int)($in['emp_id'] ?? 0), mb_substr(trim((string)($in['note'] ?? '')), 0, 200), (string)($auth['username'] ?? ''), date('Y-m-d H:i:s')]);
        json_response(['ok' => true, 'key' => $key, 'amount' => $amt]);
    }
    case 'cm_view': { $adm(); if (function_exists('price_unify_once')) price_unify_once($pdo); $ch = cm_chart($pdo); $off = cm_offers($pdo); $bo = cm_boosts($pdo); $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['day'] ?? '')) ? (string)$_GET['day'] : (function_exists('biz_today') ? biz_today($pdo) : date('Y-m-d'));
        $dr = cm_day($pdo, $day, $ch, $off, $bo); $ppl = []; foreach (cm_emps($pdo) as $id => $e) $ppl[] = ['id' => $id, 'name' => trim((string)$e['full_name'])];
        json_response(['bday' => cm_bday_cfg($pdo), 'addons' => cm_global_addons($pdo, true), 'unified' => (string)setting_get($pdo, 'price_unify_v1', '') === '1', 'day' => $day, 'chart' => $ch, 'offers' => array_values(array_filter($off, function ($o) { return empty($o['hidden']); })), 'boosts' => $bo, 'people' => $ppl, 'result' => $dr, 'needs' => cm_needs($pdo, $ch, $off, $dr)]); }
    case 'cm_code_range': { $adm(); $ok = function ($d) { return is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d); }; $f = $ok($_GET['from'] ?? null) ? (string)$_GET['from'] : date('Y-m-d'); $t = $ok($_GET['to'] ?? null) ? (string)$_GET['to'] : $f; json_response(cm_code_range($pdo, $f, $t)); }
    case 'cm_offer_range': { $adm(); $ok = function ($d) { return is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d); }; $f = $ok($_GET['from'] ?? null) ? (string)$_GET['from'] : date('Y-m-d'); $t = $ok($_GET['to'] ?? null) ? (string)$_GET['to'] : $f; json_response(cm_offer_range($pdo, $f, $t)); }
    case 'cm_month_check': { $adm(); $ok = function ($d) { return is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d); }; $f = $ok($_GET['from'] ?? null) ? (string)$_GET['from'] : date('Y-m-01'); $t = $ok($_GET['to'] ?? null) ? (string)$_GET['to'] : date('Y-m-d'); json_response(cm_month_check($pdo, $f, $t)); }
    case 'cm_tc_get': { $adm(); require_once __DIR__ . '/team_cut.php'; json_response(['cfg' => tc_cfg($pdo, true), 'default' => tc_default()]); }
    case 'cm_tc_save': {   // 📉 the team-average cut settings (Commission rules page card)
        $adm(); $post(); require_once __DIR__ . '/team_cut.php'; $old = tc_cfg($pdo, true); $c = tc_clean((array)($in['cfg'] ?? []) + tc_default());
        if ($c['on'] && $c['from'] === '') json_response(['error' => 'Choose the date the cut starts from.'], 422);
        setting_set($pdo, 'cm_team_cut', json_encode($c)); tc_cfg($pdo, true);
        cm_log('commission', 'team_cut', 'team-average cut ' . ($c['on'] ? 'ON from ' . $c['from'] : 'OFF') . ' · orders steps ' . json_encode($c['steps']) . ' · ticket steps ' . json_encode($c['tk_steps']) . ' (was ' . ($old['on'] ? 'ON from ' . $old['from'] : 'OFF') . ')', $by);
        json_response(['ok' => true, 'cfg' => $c, 'message' => $c['on'] ? 'Saved. The cut is ON from ' . $c['from'] . '.' : 'Saved. The cut is OFF.']);
    }
    case 'cm_tc_day': {   // 📉 one day, person by person: who is behind, by how much, the cut (worked out now from the live figures, also while the rule is off = a preview)
        $adm(); require_once __DIR__ . '/team_cut.php'; @set_time_limit(180);
        $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['day'] ?? '')) ? (string)$_GET['day'] : (function_exists('biz_today') ? biz_today($pdo) : date('Y-m-d'));
        $w = tc_compute($pdo, $day); if ($w === null) json_response(['error' => 'Could not work the day out (the Control Tower figures were not found).'], 500);
        $r = cm_day($pdo, $day); $com = []; foreach ((array)$r['rows'] as $x) $com[(int)$x['id']] = [(float)$x['tc_before'], (float)$x['total']];
        $live = tc_on($pdo, $day); $ppl = [];
        foreach ($w['people'] as $id => $p) { $before = $com[$id][0] ?? 0.0; $p['id'] = $id; $p['commission'] = round($before, 2); $p['cut'] = round($before * $p['pct'] / 100, 2); $p['pays'] = round($before - $p['cut'], 2); $ppl[] = $p; }
        usort($ppl, function ($a, $b) { return $b['cut'] <=> $a['cut'] ?: $b['commission'] <=> $a['commission']; });
        $T = ['commission' => 0.0, 'cut' => 0.0, 'pays' => 0.0, 'n_cut' => 0, 'n_zero' => 0]; foreach ($ppl as $p) { $T['commission'] += $p['commission']; $T['cut'] += $p['cut']; $T['pays'] += $p['pays']; if ($p['cut'] > 0) $T['n_cut']++; if ($p['pct'] >= 100) $T['n_zero']++; }
        json_response(['ok' => true, 'day' => $day, 'live' => $live, 'cfg' => tc_cfg($pdo), 'rate' => $w['rate'], 'team_ticket' => $w['team_ticket'], 'people' => $ppl, 'total' => array_map(function ($v) { return is_float($v) ? round($v, 2) : $v; }, $T)]);
    }
    case 'cm_compare': { $adm(); $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['day'] ?? '')) ? (string)$_GET['day'] : (function_exists('biz_today') ? biz_today($pdo) : date('Y-m-d')); json_response(cm_compare($pdo, $day, max(3, min(21, (int)($_GET['days'] ?? 10))))); }
    case 'cm_recount': { $adm(); json_response(cm_recount($pdo, max(1, min(31, (int)($_GET['days'] ?? $in['days'] ?? 10))), (string)($_GET['end'] ?? $in['end'] ?? ''))); }
    case 'cm_chart_save': {   // ONE price chart: prices are edited only in Learn & Setup → Pricing; this saves the commission RULES (and the "I checked" tick)
        $adm(); $post(); $cur = cm_chart($pdo);
        if ((string)setting_get($pdo, 'price_unify_v1', '') === '1') {
            $raw = json_decode((string)setting_get($pdo, 'cm_chart', ''), true); if (!is_array($raw)) $raw = [];
            $n = function ($k, $lo, $hi, $def) use ($in, $cur) { $v = $in[$k] ?? ($cur[$k] ?? $def); return max($lo, min($hi, round((float)$v, 2))); };
            $tiers = []; foreach ((array)($in['tiers'] ?? $cur['tiers'] ?? []) as $t) { $o = (float)($t[0] ?? 0); $x = (float)($t[1] ?? 0); if ($o > 0 && $x > 0) $tiers[] = [$o, $x]; } usort($tiers, function ($a2, $b2) { return $a2[0] <=> $b2[0]; });
            $c = $raw; $c['floor'] = $n('floor', 0, 10, 2.8); $c['codepct'] = $n('codepct', 0, 100, 70); $c['nocode'] = $n('nocode', 0, 100, 50); $c['prepaid'] = $n('prepaid', 0, 20, 2); $c['bonus_max'] = $n('bonus_max', 1, 100, 50); $c['tiers'] = $tiers ?: [[30, 30], [40, 40], [60, 50]];
            $c['reviewed'] = !empty($in['reviewed']) ? 1 : (int)($cur['reviewed'] ?? 0); $c['updated_at'] = cm_now(); $c['updated_by'] = $by; setting_set($pdo, 'cm_chart', json_encode($c));
            cm_log('commission', 'chart', 'commission rules saved', $by); if (function_exists('kb_touch')) kb_touch($pdo, 'Commission rules');
            json_response(['ok' => true, 'message' => 'Commission rules saved. The prices come from the Price Chart (Learn & Setup → Pricing).', 'chart' => cm_chart($pdo)]);
        }
        $r = cm_chart_clean((array)($in['chart'] ?? $in), $cur); if (!$r[0]) json_response(['error' => $r[1]], 422);
        $c = $r[0]; $c['reviewed'] = !empty($in['reviewed']) ? 1 : (int)($cur['reviewed'] ?? 0); $c['updated_at'] = cm_now(); $c['updated_by'] = $by; setting_set($pdo, 'cm_chart', json_encode($c)); cm_log('commission', 'chart', 'pricing chart saved', $by);
        json_response(['ok' => true, 'message' => 'Pricing saved.', 'chart' => $c]); }
    case 'cm_offer_add': { $adm(); $post(); $out(cm_offer_save($pdo, $in, $by)); }
    case 'cm_offer_stop': { $adm(); $post(); $out(cm_offer_stop($pdo, $gid(), $by)); }
    case 'cm_offer_delete': { $adm(); $post(); $out(cm_offer_delete($pdo, $gid(), (string)($in['mode'] ?? 'hide') === 'delete' ? 'delete' : 'hide', $by)); }
    case 'cm_addons_set': { $adm(); $post(); $ads = cm_offer_addon_list($in['addons'] ?? ''); setting_set($pdo, 'cm_addons', json_encode($ads)); cm_global_addons($pdo, true); $out([true, $ads ? 'Add-ons for every order saved (' . count($ads) . ').' : 'Add-ons for every order cleared.', 200]); }
    case 'cm_offer_addons': { $adm(); $post(); $out(cm_offer_addons_set($pdo, $gid(), $in['addons'] ?? '')); }
    case 'cm_bday_save': { $adm(); $post(); $on = !empty($in['on']); $pc = max(0, min(20, round((float)($in['pct'] ?? 0), 2))); if ($on && $pc <= 0) json_response(['error' => 'Type the birthday commission % (for example 7).'], 422);
        setting_set($pdo, 'cm_bday', json_encode(['on' => $on ? 1 : 0, 'pct' => $pc])); cm_log('commission', 'birthday', 'birthday commission ' . ($on ? $pc . '%' : 'off'), $by); json_response(['ok' => true, 'message' => $on ? 'Birthday rule saved: ' . $pc . '% on every order of a Sales person\'s birthday.' : 'Birthday rule is off.', 'bday' => cm_bday_cfg($pdo)]); }
    case 'cm_boost_add': { $adm(); $post(); $out(cm_boost_save($pdo, $in, $by)); }
    case 'cm_boost_stop': { $adm(); $post(); $out(cm_boost_stop($pdo, $gid())); }
    }
    json_response(['error' => 'Unknown commission action.'], 404);
}

}   // function_exists

/* budget.cm_* — routed here by api.php */
if (isset($action, $pdo) && is_string($action) && strpos($action, 'budget.cm_') === 0 && empty($GLOBALS['cm_funcs_only'])) {
    $cmAuth = require_auth(); $cmPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    cm_action($pdo, substr($action, 7), $cmAuth, $cmPost ? json_input() : [], $cmPost);
}
