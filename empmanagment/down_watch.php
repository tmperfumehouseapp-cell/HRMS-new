<?php
/**
 * 🚦 DOWN WATCH — Sales → Live → Queries: one small chip per salesperson, TODAY's conversion against his OWN last 5 working days (owner, 1 Dec).
 * Loaded by api.php only for  dw.*  actions (keep this file in the SAME folder as api.php).
 *
 *   dw.board  GET  ?date=YYYY-MM-DD   (whoever may open the Queries page)
 *     → { day, today, window: [from, to], days, team: { c5, c20, c30, s5, s20 }, best: { c20, ids20, c5, ids5, s20, sids20, s5, sids5 }, people: { id: { … } }, watch_n }
 *       conversion here = ALL orders ÷ ALL queries (fresh + campaign + community), in %
 *       people (sales executives only), from the 30 closed sales days before that day:
 *         c5 / q5 / d5   his conversion, queries and day count over his LAST 5 WORKING DAYS  (c5 = null under 30 queries)  ← the line he has to beat today
 *         c20 / q20 / d20  the same over the last 20 closed days
 *         s5 / sd5, s20 / sd20   💰 his collection in ₹ a day over his last 5 worked days and over the last 20 closed days
 *         c30 / d30      the same over the whole window (only days from the WhatsApp Sales cut-over, where campaign queries are counted the same way)
 *         days, sales, orders, conv, ticket   his average worked day: ₹ / day, orders / day, query orders ÷ fresh queries %, ₹ per order
 *         watch          his place in the lowest 20 of the window (1 = lowest), 0 = not in it
 *       team: the same conversions for the whole team · best: the average of the best 3 people of the last 20 days and of the last 5 working days (among people with a real load of queries), with who they are
 *
 * Read from Live's own saved day rows (setting cp_d_<day>: the same rows as Team performance and Follow-up) — no second calculation.
 * Today's numbers are NOT here: the page already has them (ct.tower). Read-only, nothing is written except those saved day rows. PHP 7.4 safe.
 */
if (!function_exists('dw_avg')) {

/** true when the saved rows of a day already carry the Query ₹ / Campaign ₹ split (qs / cs, from 1 Dec 2026) */
function dw_rows_split(array $rows): bool { foreach ($rows as $x) return is_array($x) && array_key_exists('qs', $x); return true; }

/** One closed sales day of everybody: the saved row when there is one, else worked out once and saved (at most $budget days in one call — the rest come on the next call).
 *  🆕📣 A day saved before the Query ₹ / Campaign ₹ split is counted again, a few days per call (its own small budget); until all are done $GLOBALS['dw_partial'] is set. */
function dw_day_rows(PDO $pdo, string $day, string $today, int &$budget): array
{
    static $bf = 4;
    $c = json_decode((string)setting_get($pdo, 'cp_d_' . $day, ''), true); $have = is_array($c) && !empty($c['rows']);
    $old = $have && !dw_rows_split((array)$c['rows']);
    $recent = $day >= date('Y-m-d', strtotime($today . ' -3 day'));      // late allocations still move the last 3 days: those are kept 15 minutes, like Team performance does
    if ($have && !$old && (!$recent || time() - (int)($c['at'] ?? 0) < 900)) return (array)$c['rows'];
    $useBf = $have && $old && !$recent;
    if ($useBf) { if ($bf <= 0) { $GLOBALS['dw_partial'] = 1; return (array)$c['rows']; } }
    elseif ($budget <= 0) { if ($old) $GLOBALS['dw_partial'] = 1; return $have ? (array)$c['rows'] : []; }
    if (!function_exists('cp_day_rows') && is_file(__DIR__ . '/ct_people.php')) { $GLOBALS['cp_funcs_only'] = true; try { require_once __DIR__ . '/ct_people.php'; } catch (Throwable $e) { } unset($GLOBALS['cp_funcs_only']); }
    if (!function_exists('cp_day_rows')) return $have ? (array)$c['rows'] : [];
    if ($useBf) $bf--; else $budget--;
    try { $r = (array)cp_day_rows($pdo, $day); if ($r) { setting_set($pdo, 'cp_d_' . $day, json_encode(['at' => time(), 'rows' => $r])); return $r; } } catch (Throwable $e) { error_log('dw_day_rows: ' . $e->getMessage()); }
    return $have ? (array)$c['rows'] : [];
}

/**
 * Everybody over the $span closed days before $day. $cut = the first day campaign queries are counted like today ('' = every day).
 * A worked day = not off, and at least one order or one query. Returns [people, from, to, days read].
 * Each person: the ALL figures at the top (all orders ÷ all queries) and, in 'm', the same figures for 'q' = 🆕 Query (query orders ÷ fresh queries, Query ₹)
 * and 'c' = 📣 Campaign (campaign + community orders ÷ campaign + community queries, Campaign ₹) — owner, 1 Dec 2026.
 * 5 / 7 = his own last 5 / 7 worked days · 20 = the last 20 closed days · 30 = the whole window (from the cut-over).
 */
function dw_avg(PDO $pdo, string $day, string $today, string $cut = '', int $span = 30): array
{
    $per = []; $read = 0; $budget = 3; $to = date('Y-m-d', strtotime($day . ' -1 day')); $from = date('Y-m-d', strtotime($day . ' -' . $span . ' day'));
    $td5 = 0; $td7 = 0;      // the team's line uses the last 5 (7) closed days of the calendar
    $Z = ['N' => 0, 'S' => 0, 'SD' => 0, 'SN' => 0, 'n5' => 0, 'a5' => 0, 'd5' => 0, 'n7' => 0, 'a7' => 0, 'd7' => 0, 'n20' => 0, 'a20' => 0, 'd20' => 0, 'n30' => 0, 'a30' => 0, 'd30' => 0,
          'sv5' => 0, 'sd5' => 0, 'sv7' => 0, 'sd7' => 0, 'sv20' => 0, 'sd20' => 0, 'tn5' => 0, 'ta5' => 0, 'tn7' => 0, 'ta7' => 0, 'tsv5' => 0, 'tsd5' => 0, 'tsv7' => 0, 'tsd7' => 0];
    for ($i = 1; $i <= $span; $i++) {      // newest day first, so each person's first 5 worked days are his last 5
        $d = date('Y-m-d', strtotime($day . ' -' . $i . ' day')); if ($d >= $today) continue;      // only closed days
        $rows = dw_day_rows($pdo, $d, $today, $budget); if (!$rows) continue; $read++;
        $inCut = $cut === '' || $d >= $cut; $t5 = $td5 < 5 && $inCut; if ($t5) $td5++; $t7 = $td7 < 7 && $inCut; if ($t7) $td7++;
        foreach ($rows as $e => $x) {
            $n = (int)($x['n'] ?? 0); $q = (int)($x['q'] ?? 0); $cq = (int)($x['cq'] ?? 0); $a = $q + $cq;
            if (!empty($x['off']) || ($n <= 0 && $a <= 0)) continue; $e = (int)$e;
            $hasS = is_array($x) && array_key_exists('qs', $x);
            $M = ['a' => [$n, $a, (int)($x['s'] ?? 0)], 'q' => [(int)($x['qo'] ?? 0), $q, $hasS ? (int)$x['qs'] : null], 'c' => [(int)($x['co'] ?? 0), $cq, $hasS ? (int)$x['cs'] : null]];
            if (!isset($per[$e])) $per[$e] = ['days' => 0, 'qo' => 0, 'qq' => 0, 'co' => 0, 'cq' => 0, 'm' => ['a' => $Z, 'q' => $Z, 'c' => $Z]];
            $p = &$per[$e]; $p['days']++; $p['qo'] += (int)($x['qo'] ?? 0); $p['qq'] += $q; $p['co'] += (int)($x['co'] ?? 0); $p['cq'] += $cq;
            foreach ($M as $k => $v) {
                [$mn, $ma, $ms] = $v; $z = &$p['m'][$k]; $z['N'] += $mn;
                // 💰 collection: his last 5 / 7 worked days, the last 20 closed days, and (for the team) the first 5 / 7 closed days that have rows — rupees are counted the same way on every day, so no cut-over here
                if ($ms !== null) { $z['S'] += $ms; $z['SD']++; $z['SN'] += $mn;
                    if ($z['sd5'] < 5) { $z['sv5'] += $ms; $z['sd5']++; } if ($z['sd7'] < 7) { $z['sv7'] += $ms; $z['sd7']++; } if ($i <= 20) { $z['sv20'] += $ms; $z['sd20']++; }
                    if ($read <= 5) { $z['tsv5'] += $ms; $z['tsd5']++; } if ($read <= 7) { $z['tsv7'] += $ms; $z['tsd7']++; } }
                if ($inCut) { $z['n30'] += $mn; $z['a30'] += $ma; $z['d30']++; if ($i <= 20) { $z['n20'] += $mn; $z['a20'] += $ma; $z['d20']++; }
                    if ($z['d5'] < 5) { $z['n5'] += $mn; $z['a5'] += $ma; $z['d5']++; } if ($z['d7'] < 7) { $z['n7'] += $mn; $z['a7'] += $ma; $z['d7']++; }
                    if ($t5) { $z['tn5'] += $mn; $z['ta5'] += $ma; } if ($t7) { $z['tn7'] += $mn; $z['ta7'] += $ma; } }
                unset($z);
            }
            unset($p);
        }
    }
    $pc = function ($n, $a, $min = 30) { return $a >= $min ? round($n / $a * 100, 1) : null; };
    // a line needs 30 queries — 🆕 Query only 15 fresh queries (owner, 1 Dec 2026: a person gets ~8 fresh queries a day, 30 left most people with no line)
    $mk = function (array $z, int $days, $conv, int $min = 30) use ($pc) {
        return ['days' => $days, 'sales' => $z['SD'] > 0 ? (int)round($z['S'] / $z['SD']) : null, 'orders' => round($z['N'] / max(1, $days), 1), 'conv' => $conv, 'ticket' => $z['SN'] > 0 ? (int)round($z['S'] / $z['SN']) : null, 'watch' => 0,
            'c5' => $pc($z['n5'], $z['a5'], $min), 'q5' => $z['a5'], 'd5' => $z['d5'], 'c7' => $pc($z['n7'], $z['a7'], $min), 'q7' => $z['a7'], 'd7' => $z['d7'],
            'o5' => $z['n5'], 'o7' => $z['n7'], 'o20' => $z['n20'], 'o30' => $z['n30'], 'q30' => $z['a30'],      // 🧮 the orders and queries behind each % (owner, 1 Dec 2026: "show total orders ÷ total queries")
            'c30' => $pc($z['n30'], $z['a30'], $min), 'd30' => $z['d30'], 'c20' => $pc($z['n20'], $z['a20'], $min), 'q20' => $z['a20'], 'd20' => $z['d20'],
            's5' => $z['sd5'] > 0 ? (int)round($z['sv5'] / $z['sd5']) : null, 'sd5' => $z['sd5'], 's7' => $z['sd7'] > 0 ? (int)round($z['sv7'] / $z['sd7']) : null, 'sd7' => $z['sd7'],
            's20' => $z['sd20'] > 0 ? (int)round($z['sv20'] / $z['sd20']) : null, 'sd20' => $z['sd20'],
            'raw' => [$z['tn5'], $z['ta5'], $z['n30'], $z['a30'], $z['n20'], $z['a20'], $z['tsv5'], $z['tsd5'], $z['sv20'], $z['sd20'], $z['tn7'], $z['ta7'], $z['tsv7'], $z['tsd7']]];      // for the team line (dw_team), taken off before the answer goes out
    };
    $out = [];
    foreach ($per as $e => $x) {
        $qConv = $x['qq'] >= 30 ? round($x['qo'] / $x['qq'] * 100, 1) : null;      // the watch list's conversion: query orders ÷ fresh queries (ALL and Query), campaign orders ÷ campaign queries (Campaign)
        $out[$e] = $mk($x['m']['a'], $x['days'], $qConv) + ['m' => ['q' => $mk($x['m']['q'], $x['days'], $x['qq'] >= 15 ? round($x['qo'] / $x['qq'] * 100, 1) : null, 15), 'c' => $mk($x['m']['c'], $x['days'], $x['cq'] >= 30 ? round($x['co'] / $x['cq'] * 100, 1) : null)]];
    }
    return [$out, $from, $to, $read];
}

/** the team's figures from the summed 'raw' of the people shown */
function dw_team_calc(array $t): array
{
    return ['c5' => $t[1] > 0 ? round($t[0] / $t[1] * 100, 1) : null, 'c30' => $t[3] > 0 ? round($t[2] / $t[3] * 100, 1) : null, 'c20' => $t[5] > 0 ? round($t[4] / $t[5] * 100, 1) : null,
        'c7' => $t[11] > 0 ? round($t[10] / $t[11] * 100, 1) : null,
        'n5' => $t[0], 'q5' => $t[1], 'n7' => $t[10], 'q7' => $t[11], 'n20' => $t[4], 'q20' => $t[5],      // 🧮 the team's orders and queries behind each %
        's5' => $t[7] > 0 ? (int)round($t[6] / $t[7]) : null, 's20' => $t[9] > 0 ? (int)round($t[8] / $t[9]) : null, 's7' => $t[13] > 0 ? (int)round($t[12] / $t[13]) : null];      // 💰 the team's collection per person per worked day
}
/** The team's own conversions, from the people who are shown (so a helper holding thousands of campaign queries does not pull the team line down). Takes 'raw' off. */
function dw_team(array &$people): array
{
    $t = array_fill(0, 14, 0); foreach ($people as $e => $p) { foreach ((array)($p['raw'] ?? []) as $i => $v) $t[$i] += (int)$v; unset($people[$e]['raw']); }
    return dw_team_calc($t);
}
/** the same for 🆕 Query and 📣 Campaign: ['q' => team, 'c' => team]. Takes their 'raw' off. */
function dw_team_m(array &$people): array
{
    $o = [];
    foreach (['q', 'c'] as $k) { $t = array_fill(0, 14, 0); foreach ($people as $e => $p) { foreach ((array)($p['m'][$k]['raw'] ?? []) as $i => $v) $t[$i] += (int)$v; unset($people[$e]['m'][$k]['raw']); } $o[$k] = dw_team_calc($t); }
    return $o;
}

/**
 * The best 3 people of the last 20 days, of the last 7 and of the last 5 working days (owner, 1 Dec: the average of the best three, not one person): the highest conversions among people who carried a real load
 * (at least half of the average queries a person held in that time — two orders out of ten queries do not make a "best").
 * Returns ['c20' => the average % of the best 3, 'ids20' => [their employee ids, best first], 'id20' => the first of them, and the same with 7 and 5] (null / [] / 0 when nobody qualifies).
 */
function dw_best(array $people): array
{
    $o = ['c20' => null, 'ids20' => [], 'id20' => 0, 'c7' => null, 'ids7' => [], 'id7' => 0, 'c5' => null, 'ids5' => [], 'id5' => 0];
    foreach ([['c20', 'q20', 'ids20', 'id20', 'o20', '20'], ['c7', 'q7', 'ids7', 'id7', 'o7', '7'], ['c5', 'q5', 'ids5', 'id5', 'o5', '5']] as $k) {
        $sum = 0; $cnt = 0; foreach ($people as $p) if ((int)($p[$k[1]] ?? 0) > 0) { $sum += (int)$p[$k[1]]; $cnt++; }
        if (!$cnt) continue; $min = max(30, $sum / $cnt / 2); $ok = [];
        foreach ($people as $e => $p) if (($p[$k[0]] ?? null) !== null && (int)$p[$k[1]] >= $min) $ok[(int)$e] = (float)$p[$k[0]];
        if (!$ok) continue;
        uksort($ok, function ($a, $b) use ($ok) { return ($ok[$b] <=> $ok[$a]) ?: ($a <=> $b); });      // highest first; the same % keeps the lower id first
        $top = array_slice($ok, 0, 3, true);
        // 🧮 owner (1 Dec 2026): the three together — their orders ÷ their queries (bn / bq), not the average of three percentages
        $so = 0; $sq = 0; foreach (array_keys($top) as $id) { $so += (int)($people[$id][$k[4]] ?? 0); $sq += (int)($people[$id][$k[1]] ?? 0); }
        $o[$k[0]] = $sq > 0 && isset($people[array_key_first($top)][$k[4]]) ? round($so / $sq * 100, 1) : round(array_sum($top) / count($top), 1);
        $o['bn' . $k[5]] = $so; $o['bq' . $k[5]] = $sq; $o[$k[2]] = array_keys($top); $o[$k[3]] = (int)array_keys($top)[0];
    }
    return $o;
}

/**
 * 💰 The best 3 by collection a day: over the last 20 closed days (at least 5 worked days), the last 7 worked days (at least 4) and the last 5 worked days (at least 3).
 * Returns ['s20' => the average ₹ a day of the best 3, 'sids20' => [their ids, best first], and the same with 7 and 5].
 */
function dw_best_sales(array $people): array
{
    $o = ['s20' => null, 'sids20' => [], 's7' => null, 'sids7' => [], 's5' => null, 'sids5' => []];
    foreach ([['s20', 'sd20', 'sids20', 5], ['s7', 'sd7', 'sids7', 4], ['s5', 'sd5', 'sids5', 3]] as $k) {
        $ok = []; foreach ($people as $e => $p) if (($p[$k[0]] ?? null) !== null && (int)($p[$k[1]] ?? 0) >= $k[3]) $ok[(int)$e] = (float)$p[$k[0]];
        if (!$ok) continue;
        uksort($ok, function ($a, $b) use ($ok) { return ($ok[$b] <=> $ok[$a]) ?: ($a <=> $b); });
        $top = array_slice($ok, 0, 3, true); $o[$k[0]] = (int)round(array_sum($top) / count($top)); $o[$k[2]] = array_keys($top);
    }
    return $o;
}

/**
 * The lowest $n people of the period, 1 = lowest. Only people who worked at least $minDays days and sell at least $minOrders orders a day on average are ranked
 * (a new joiner is not put on the list). Score = how far from the team average: sales a day 45%, conversion 35%, ₹ per order 20%.
 */
function dw_watch(array $people, int $n = 20, int $minDays = 10, float $minOrders = 1.0): array
{
    $pool = []; foreach ($people as $e => $p) if ($p['days'] >= $minDays && $p['orders'] >= $minOrders) $pool[$e] = $p;
    if (count($pool) < 2) return $people;
    $w = ['sales' => 45, 'conv' => 35, 'ticket' => 20]; $st = [];
    foreach ($w as $k => $x) {
        $v = []; foreach ($pool as $p) if ($p[$k] !== null) $v[] = (float)$p[$k];
        if (count($v) < 2) { $st[$k] = null; continue; }
        $m = array_sum($v) / count($v); $sd = 0.0; foreach ($v as $y) $sd += ($y - $m) * ($y - $m); $sd = sqrt($sd / count($v));
        $st[$k] = $sd > 0 ? [$m, $sd] : null;
    }
    $score = [];
    foreach ($pool as $e => $p) {
        $sum = 0.0; $ws = 0.0;
        foreach ($w as $k => $x) { if ($st[$k] === null || $p[$k] === null) continue; $z = max(-2.5, min(2.5, ((float)$p[$k] - $st[$k][0]) / $st[$k][1])); $sum += $x * $z; $ws += $x; }
        $score[$e] = $ws > 0 ? $sum / $ws : 0.0;
    }
    asort($score); $i = 0;
    foreach ($score as $e => $s) { if (++$i > $n) break; $people[$e]['watch'] = $i; }
    return $people;
}
}

$__dw = (string)($action ?? '');
if ($__dw === 'dw.board') {
    $auth = require_auth();
    if (!(function_exists('qb_ok') ? qb_ok($pdo, $auth) : in_array(($auth['role'] ?? ''), ['Admin', 'HR'], true))) json_response(['error' => 'Not allowed.'], 403);
    $today = biz_today($pdo); $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['date'] ?? '')) ? (string)$_GET['date'] : $today; if ($day > $today) $day = $today;
    @set_time_limit(120);
    $build = function () use ($pdo, $day, $today) {
        $cut = ''; try { if (function_exists('qa_cut')) $cut = (string)qa_cut($pdo); } catch (Throwable $e) { $cut = ''; }
        [$people, $from, $to, $read] = dw_avg($pdo, $day, $today, $cut);
        $team = []; try { if (function_exists('rating_emps')) $team = rating_emps($pdo); } catch (Throwable $e) { $team = []; }      // people who left are not shown and not ranked
        if ($team && function_exists('sales_role_kind')) $team = array_filter($team, function ($x) { return !is_array($x) || sales_role_kind((string)($x['department_name'] ?? ''), (string)($x['designation'] ?? '')) === 'executive'; });   // sales executives only: a head or a helper has no selling average
        if ($team) $people = array_intersect_key($people, $team);
        $teamC = dw_team($people); $teamM = dw_team_m($people); $best = array_merge(dw_best($people), dw_best_sales($people));
        // 🆕 Query / 📣 Campaign (owner, 1 Dec 2026): their own best 3 and their own watch list (a person may be on one and not on the other)
        $bestM = [];
        foreach (['q', 'c'] as $k) {
            $sub = array_map(function ($p) use ($k) { return $p['m'][$k]; }, $people);
            $bestM[$k] = array_merge(dw_best($sub), dw_best_sales($sub));
            foreach (dw_watch($sub, 20, 10, 0.5) as $e => $x) $people[$e]['m'][$k]['watch'] = (int)$x['watch'];
        }
        $people = dw_watch($people); $wn = 0; foreach ($people as $p) if ($p['watch'] > 0) $wn++;
        return ['window' => [$from, $to], 'days' => $read, 'team' => $teamC, 'team_m' => $teamM, 'best' => $best, 'best_m' => $bestM, 'people' => $people, 'watch_n' => $wn, 'partial' => !empty($GLOBALS['dw_partial'])];
    };
    // the days saved before the Query ₹ / Campaign ₹ split are counted again a few at a time: until they are all done the answer is kept only 2½ minutes
    $mk = 'dw_avg9_' . $day; $full = (string)setting_get($pdo, 'dw_split_full', '') === $day;
    $a = function_exists('hrms_memo') ? hrms_memo($mk, $full ? 1800 : 150, $build) : $build();
    if (!$full && empty($a['partial']) && empty($GLOBALS['dw_partial'])) { try { setting_set($pdo, 'dw_split_full', $day); } catch (Throwable $e) { } }
    json_response(['day' => $day, 'today' => $today, 'window' => $a['window'], 'days' => $a['days'], 'team' => $a['team'], 'team_m' => $a['team_m'] ?? null, 'best' => $a['best'] ?? null, 'best_m' => $a['best_m'] ?? null, 'people' => (object)$a['people'], 'watch_n' => $a['watch_n'], 'partial' => !empty($a['partial'])]);
}
json_response(['error' => 'Unknown action.'], 404);
