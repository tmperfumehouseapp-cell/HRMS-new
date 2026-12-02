<?php
/**
 * 🪜 RANK LADDER (owner, 1 Dec) — Open market only. A NEW query waiting in Requests is first open to the people with the best ratio TODAY:
 *     its first 2 minutes: ranks 1–10 · the next 2 minutes: also ranks 11–20 · the next 2 minutes: also ranks 21–30 · after 6 minutes: everybody.
 *   • The rank is the one of Sales → Live → 🚦 Today vs own line: all orders ÷ the queries that count (fresh + the real campaign ones), best = 1, the same ratio shares a number.
 *   • It starts by itself only when the day has "formed": at least 8 of 10 working sales executives have 10 queries, and the team's ratio is 8% or more. Before that nothing changes.
 *   • A person who has under 10 queries today has no rank yet: he takes as before (no wait), so he can reach 10.
 *   • Admins, heads and helpers are never held back. Chats given by hand, taken over or grabbed after a late reply are not touched.
 *   • While the ladder runs, the Fair-share first-chance wait is not applied (the ladder decides who goes first).
 * Always on (owner, 1 Dec: no on / off button). The setting wq_ladder = 0 stops it in an emergency. Loaded only where it is used (Requests list, taking a chat, dw.board). PHP 7.4 safe.
 */
if (!function_exists('wql_build')) {

/** How long each step of the ladder lasts, in seconds (owner, 1 Dec evening: 2 minutes — it was 1). */
function wql_step(): int { return 120; }
/** Pure: today's rows → the ladder. $rows: [emp => ['n' => orders, 'q' => queries that count, 'off' => 0/1]]. */
function wql_build(array $rows, int $minQ = 10, float $minTeam = 8.0, float $share = 0.8): array
{
    $work = 0; $rk = []; $tn = 0; $tq = 0;
    foreach ($rows as $e => $x) { if (!empty($x['off'])) continue; $work++; $n = (int)($x['n'] ?? 0); $q = (int)($x['q'] ?? 0); $tn += $n; $tq += $q; if ($q >= $minQ) $rk[(int)$e] = round($n / $q * 100, 1); }
    $team = $tq > 0 ? round($tn / $tq * 100, 1) : 0.0;
    $o = ['active' => false, 'why' => '', 'working' => $work, 'ranked' => count($rk), 'team' => $team, 'rank' => [], 'wait' => []];
    $need = max(10, (int)ceil($share * $work));
    if (count($rk) < $need) { $o['why'] = count($rk) . ' of ' . $work . ' working people have ' . $minQ . ' queries so far (starts at ' . $need . ')'; return $o; }
    if ($team < $minTeam) { $o['why'] = 'the team ratio is ' . $team . '% (starts at ' . $minTeam . '%)'; return $o; }
    $ids = array_keys($rk); usort($ids, function ($a, $b) use ($rk) { return ($rk[$b] <=> $rk[$a]) ?: ($a <=> $b); });
    $r = 0; $last = null;
    foreach ($ids as $e) { $v = (string)$rk[$e]; if ($v !== $last) { $r++; $last = $v; } $o['rank'][$e] = $r; $o['wait'][$e] = ($r <= 10 ? 0 : ($r <= 20 ? 1 : ($r <= 30 ? 2 : 3))) * wql_step(); }
    $o['active'] = true; return $o;
}
function wql_setting_on(PDO $pdo): bool { try { return (string)setting_get($pdo, 'wq_ladder', '1') !== '0'; } catch (Throwable $e) { return false; } }      // on unless the setting says 0
/** The ladder of this moment (kept 60 seconds for everybody). */
function wql_state(PDO $pdo, bool $fresh = false): array
{
    static $mem = null, $at = 0; if (!$fresh && $mem !== null && time() - $at < 20) return $mem;
    $off = ['active' => false, 'why' => 'switched off', 'working' => 0, 'ranked' => 0, 'team' => 0, 'rank' => [], 'wait' => []];
    try {
        if (!wql_setting_on($pdo)) { $at = time(); return $mem = $off; }
        if (function_exists('wa_query_mode') && wa_query_mode($pdo) !== 'om') { $off['why'] = 'the Query mode is not Open market'; $at = time(); return $mem = $off; }
        $fn = function () use ($pdo) {
            $day = function_exists('biz_today') ? (string)biz_today($pdo) : date('Y-m-d'); $rows = [];
            if (function_exists('waa_cp')) $rows = (array)waa_cp($pdo);
            else { $j = json_decode((string)setting_get($pdo, 'waa_cp', ''), true); if (is_array($j) && (string)($j['day'] ?? '') === $day) $rows = (array)($j['rows'] ?? []); }      // the same rows, as Auto assign keeps them
            $ex = null;      // sales executives only
            try { if (function_exists('waa_sales')) $ex = array_flip(array_map('intval', (array)waa_sales($pdo)));
                elseif (function_exists('rating_emps')) { $ex = []; foreach ((array)rating_emps($pdo) as $id => $x) if (!function_exists('sales_role_kind') || sales_role_kind((string)($x['department_name'] ?? ''), (string)($x['designation'] ?? '')) === 'executive') $ex[(int)$id] = 1; } } catch (Throwable $e) { $ex = null; }
            $real = null;      // 🧹 today's campaign queries that count (the same count as the strip)
            try { if (!function_exists('dw_real_counts') && is_file(__DIR__ . '/down_watch.php')) { $GLOBALS['dw_funcs_only'] = true; require_once __DIR__ . '/down_watch.php'; unset($GLOBALS['dw_funcs_only']); }
                if (function_exists('dw_real_counts') && function_exists('dw_day_window')) { [$a, $b] = dw_day_window($pdo, $day); $real = dw_real_counts($pdo, $a, $b); } } catch (Throwable $e) { $real = null; }
            $in = [];
            foreach ($rows as $e => $x) { $e = (int)$e; if (is_array($ex) && $ex && !isset($ex[$e])) continue;
                $in[$e] = ['n' => (int)($x['n'] ?? 0), 'q' => (int)($x['q'] ?? 0) + ($real !== null ? (int)($real[$e][1] ?? 0) : (int)($x['cq'] ?? 0)), 'off' => !empty($x['off']) ? 1 : 0]; }
            return wql_build($in);
        };
        $st = function_exists('hrms_memo') ? hrms_memo('wql_state', 60, $fn) : $fn();
        if (!is_array($st) || !isset($st['wait'])) $st = $off;
        $at = time(); return $mem = $st;
    } catch (Throwable $e) { error_log('wql_state: ' . $e->getMessage()); $at = time(); return $mem = $off; }
}
function wql_active(PDO $pdo): bool { $s = wql_state($pdo); return !empty($s['active']); }
/** Seconds a NEW chat must have waited before this person may see / take it (0 = at once). */
function wql_wait(PDO $pdo, int $emp): int { $s = wql_state($pdo); if (empty($s['active']) || $emp <= 0) return 0; return (int)($s['wait'][$emp] ?? $s['wait'][(string)$emp] ?? 0); }
/** '' = this person may take a chat that has waited $age seconds; else the words he reads. */
function wql_block_msg(PDO $pdo, int $emp, int $age): string
{
    $w = wql_wait($pdo, $emp); if ($w <= 0 || $age >= $w) return '';
    $s = wql_state($pdo); $r = (int)($s['rank'][$emp] ?? $s['rank'][(string)$emp] ?? 0);
    return '🪜 Rank ladder: a new query is first open to the best ratios of today (1–10, then 11–20, then 21–30). You are number ' . $r . ' today: this chat opens for you in ' . max(1, $w - $age) . ' s. A better ratio moves you up.';
}

}
