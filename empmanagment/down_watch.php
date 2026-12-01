<?php
/**
 * 🚦 DOWN WATCH — Sales → Live → Queries: one small chip per salesperson, TODAY against his OWN average (owner, 1 Dec).
 * Loaded by api.php only for  dw.*  actions (keep this file in the SAME folder as api.php).
 *
 *   dw.board  GET  ?date=YYYY-MM-DD   (whoever may open the Queries page)
 *     → { day, today, exp, window: [from, to], days, people: { id: { days, sales, orders, conv, ticket, watch } }, watch_n }
 *       exp     = how much of a day's sales is normally done by this time of the day, in % (100 for a closed day)
 *       people  = each person's AVERAGE worked day over the 30 closed sales days before that day:
 *                 (sales executives only; a worked day = not off, and at least one order or one query) sales ₹ / day, orders / day, query orders ÷ queries %, ₹ per order; watch = his place in the lowest 20 (1 = lowest), 0 = not in it
 *
 * The average is read from Live's own saved day rows (setting cp_d_<day>: the same rows as Team performance and Follow-up) — no second calculation.
 * Today's numbers are NOT here: the page already has them (ct.tower). Read-only, nothing is written except those saved day rows. PHP 7.4 safe.
 */
if (!function_exists('dw_avg')) {

/** One closed sales day of everybody: the saved row when there is one, else worked out once and saved (at most $budget days in one call — the rest come on the next call). */
function dw_day_rows(PDO $pdo, string $day, string $today, int &$budget): array
{
    $c = json_decode((string)setting_get($pdo, 'cp_d_' . $day, ''), true); $have = is_array($c) && !empty($c['rows']);
    $recent = $day >= date('Y-m-d', strtotime($today . ' -3 day'));      // late allocations still move the last 3 days: those are kept 15 minutes, like Team performance does
    if ($have && (!$recent || time() - (int)($c['at'] ?? 0) < 900)) return (array)$c['rows'];
    if ($budget <= 0) return $have ? (array)$c['rows'] : [];
    if (!function_exists('cp_day_rows') && is_file(__DIR__ . '/ct_people.php')) { $GLOBALS['cp_funcs_only'] = true; try { require_once __DIR__ . '/ct_people.php'; } catch (Throwable $e) { } unset($GLOBALS['cp_funcs_only']); }
    if (!function_exists('cp_day_rows')) return $have ? (array)$c['rows'] : [];
    $budget--;
    try { $r = (array)cp_day_rows($pdo, $day); if ($r) { setting_set($pdo, 'cp_d_' . $day, json_encode(['at' => time(), 'rows' => $r])); return $r; } } catch (Throwable $e) { error_log('dw_day_rows: ' . $e->getMessage()); }
    return $have ? (array)$c['rows'] : [];
}

/** Everybody's average worked day over the $span closed days before $day. Returns [people, from, to, days read]. */
function dw_avg(PDO $pdo, string $day, string $today, int $span = 30): array
{
    $per = []; $read = 0; $budget = 3; $to = date('Y-m-d', strtotime($day . ' -1 day')); $from = date('Y-m-d', strtotime($day . ' -' . $span . ' day'));
    for ($i = 1; $i <= $span; $i++) {
        $d = date('Y-m-d', strtotime($day . ' -' . $i . ' day')); if ($d >= $today) continue;      // only closed days
        $rows = dw_day_rows($pdo, $d, $today, $budget); if (!$rows) continue; $read++;
        foreach ($rows as $e => $x) {
            if (!empty($x['off']) || ((int)($x['n'] ?? 0) <= 0 && (int)($x['q'] ?? 0) <= 0)) continue; $e = (int)$e;      // a day off, or a day with no order and no query (not selling that day), is not a worked day
            if (!isset($per[$e])) $per[$e] = ['days' => 0, 'n' => 0, 's' => 0, 'q' => 0, 'qo' => 0];
            $per[$e]['days']++; $per[$e]['n'] += (int)($x['n'] ?? 0); $per[$e]['s'] += (int)($x['s'] ?? 0); $per[$e]['q'] += (int)($x['q'] ?? 0); $per[$e]['qo'] += (int)($x['qo'] ?? 0);
        }
    }
    $out = [];
    foreach ($per as $e => $x) {
        if ($x['days'] <= 0) continue;
        $out[$e] = ['days' => $x['days'], 'sales' => (int)round($x['s'] / $x['days']), 'orders' => round($x['n'] / $x['days'], 1),
            'conv' => $x['q'] >= 30 ? round($x['qo'] / $x['q'] * 100, 1) : null, 'ticket' => $x['n'] > 0 ? (int)round($x['s'] / $x['n']) : null, 'watch' => 0];
    }
    return [$out, $from, $to, $read];
}

/**
 * The lowest $n people of the period, 1 = lowest. Only people who worked at least $minDays days and sell at least one order a day on average are ranked
 * (a new joiner, a helper or a head is not put on the list). Score = how far from the team average: sales a day 45%, query conversion 35%, ₹ per order 20%.
 */
function dw_watch(array $people, int $n = 20, int $minDays = 10): array
{
    $pool = []; foreach ($people as $e => $p) if ($p['days'] >= $minDays && $p['orders'] >= 1) $pool[$e] = $p;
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
        [$people, $from, $to, $read] = dw_avg($pdo, $day, $today);
        $team = []; try { if (function_exists('rating_emps')) $team = rating_emps($pdo); } catch (Throwable $e) { $team = []; }      // people who left are not shown and not ranked
        if ($team && function_exists('sales_role_kind')) $team = array_filter($team, function ($x) { return !is_array($x) || sales_role_kind((string)($x['department_name'] ?? ''), (string)($x['designation'] ?? '')) === 'executive'; });   // sales executives only: a head or a helper has no selling average
        if ($team) $people = array_intersect_key($people, $team);
        $people = dw_watch($people); $wn = 0; foreach ($people as $p) if ($p['watch'] > 0) $wn++;
        return ['window' => [$from, $to], 'days' => $read, 'people' => $people, 'watch_n' => $wn];
    };
    $a = function_exists('hrms_memo') ? hrms_memo('dw_avg_' . $day, 1800, $build) : $build();
    $exp = 100.0;
    if ($day === $today) { try { $exp = function_exists('coach_expected') ? round(coach_expected($pdo, $day, time()) * 100, 1) : 100.0; } catch (Throwable $e) { $exp = 100.0; } }
    json_response(['day' => $day, 'today' => $today, 'exp' => $exp, 'window' => $a['window'], 'days' => $a['days'], 'people' => (object)$a['people'], 'watch_n' => $a['watch_n']]);
}
json_response(['error' => 'Unknown action.'], 404);
