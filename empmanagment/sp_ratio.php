<?php
/**
 * 🎯 MY RATIO TODAY — the strip at the top of My chats (owner, 1 Dec 2026: "show the salesperson how many more queries he can take,
 * and how many orders take his ratio above the average, where he sees it every time"). Loaded by api.php only for the action sp.ratio.
 *
 *  sp.ratio  GET  (any logged-in salesperson; only his OWN numbers and the team's average come back — no other person's name or figures)
 *    → { day, me: {n, q, pct, s}, team: {n, q, pct}, minq, line: {pct, n, q, days} | null, need_team, can_take, after_take, need_line, ticket }
 *
 * The same count as Sales → Live → 🚦 Today vs own line and the 🪜 Rank ladder: all orders ÷ the queries that count (fresh + the real campaign / community
 * ones). Team = the working sales executives together. Today's rows are Auto assign's cached day rows (waa_cp); the own 5-day line comes from the
 * Today vs own line engine (dw_avg). Both are worked out once and shared by everybody (1 minute / 30 minutes). Read-only. PHP 7.4 safe.
 *
 *  need_team  = orders still needed today, with the queries held now, to stand at or above the team (ceil(team% × queries) − orders)
 *  can_take   = queries that can still be taken without a new order and stay at or above the team (floor(orders ÷ team%) − queries)
 *  after_take = the same, once need_team orders came
 */
/**
 * 🆕📣 owner (1 Dec 2026): the campaign queries a person must take for his fresh ones — 5 fresh → 10 campaign · 10 → 18 · 20 → 32 (30-35) · 50 → 65 (60-70),
 * straight lines in between; above 50 the 20 → 50 line goes on (about 1.1 campaign a fresh query). Setting sp_mix_pts = JSON [[fresh, campaign], …] changes the points.
 */
if (!function_exists('sp_mix_need')) {
    function sp_mix_pts(PDO $pdo): array
    {
        static $p = null; if ($p !== null) return $p; $p = [[0, 0], [5, 10], [10, 18], [20, 32], [50, 65]];
        try { $j = json_decode((string)setting_get($pdo, 'sp_mix_pts', ''), true); if (is_array($j) && count($j) >= 2) { $x = []; foreach ($j as $r) if (is_array($r) && count($r) >= 2) $x[] = [(float)$r[0], (float)$r[1]]; usort($x, function ($a, $b) { return $a[0] <=> $b[0]; }); if (count($x) >= 2) $p = $x; } } catch (Throwable $e) { }
        return $p;
    }
    function sp_mix_need(array $pts, float $f): float
    {
        if ($f <= 0) return 0.0; $n = count($pts);
        for ($i = 1; $i < $n; $i++) { [$a, $na] = $pts[$i - 1]; [$b, $nb] = $pts[$i]; if ($f <= $b) return $na + ($f - $a) * ($nb - $na) / max(1e-9, $b - $a); }
        [$a, $na] = $pts[$n - 2]; [$b, $nb] = $pts[$n - 1]; $slope = ($nb - $na) / max(1e-9, $b - $a); return $nb + ($f - $b) * max(1.0, min(2.0, $slope));
    }
    /** of $k more queries: the most fresh ones that keep the rule (campaign taken ≥ needed for the fresh ones) → [fresh, campaign] */
    function sp_mix_split(array $pts, int $f, int $c, int $k): array
    {
        $best = 0; for ($x = 0; $x <= $k; $x++) if ($c + ($k - $x) >= sp_mix_need($pts, $f + $x) - 1e-9) $best = $x;
        return [$best, $k - $best];
    }
}
if ((string)($action ?? '') === 'sp.ratio') {
    $auth = require_auth(); $me = (int)($auth['employee_id'] ?? 0);
    if ($me <= 0) json_response(['ok' => true, 'me' => null]);
    $day = function_exists('biz_today') ? (string)biz_today($pdo) : date('Y-m-d'); $minQ = 10;
    // today's rows of everybody: orders, fresh queries, the campaign queries that count, sales
    $today = function () use ($pdo, $day) {
        if (!function_exists('waa_cp') && is_file(__DIR__ . '/wq_auto.php')) { try { require_once __DIR__ . '/wq_auto.php'; } catch (Throwable $e) { } }
        if (!function_exists('dw_real_counts') && is_file(__DIR__ . '/down_watch.php')) { $GLOBALS['dw_funcs_only'] = true; try { require_once __DIR__ . '/down_watch.php'; } catch (Throwable $e) { } unset($GLOBALS['dw_funcs_only']); }
        $rows = [];
        try { if (function_exists('waa_cp')) $rows = (array)waa_cp($pdo, false, 90); } catch (Throwable $e) { $rows = []; }
        if (!$rows) { $j = json_decode((string)setting_get($pdo, 'waa_cp', ''), true); if (is_array($j) && (string)($j['day'] ?? '') === $day) $rows = (array)($j['rows'] ?? []); }
        $real = null; try { if (function_exists('dw_real_counts') && function_exists('dw_day_window')) { [$a, $b] = dw_day_window($pdo, $day); $real = dw_real_counts($pdo, $a, $b); } } catch (Throwable $e) { $real = null; }
        $ex = null; try { if (function_exists('waa_sales')) $ex = array_flip(array_map('intval', (array)waa_sales($pdo)));
            elseif (function_exists('rating_emps')) { $ex = []; foreach ((array)rating_emps($pdo) as $id => $x) if (!function_exists('sales_role_kind') || sales_role_kind((string)($x['department_name'] ?? ''), (string)($x['designation'] ?? '')) === 'executive') $ex[(int)$id] = 1; } } catch (Throwable $e) { $ex = null; }
        $P = []; $tn = 0; $tq = 0;
        foreach ($rows as $e => $x) {
            $e = (int)$e; if (is_array($ex) && $ex && !isset($ex[$e])) continue;
            $n = (int)($x['n'] ?? 0); $q = (int)($x['q'] ?? 0) + ($real !== null ? (int)($real[$e][1] ?? 0) : (int)($x['cq'] ?? 0)); $off = !empty($x['off']);
            $fq = (int)($x['q'] ?? 0); $P[$e] = [$n, $q, (int)($x['s'] ?? 0), $off ? 1 : 0, $fq, $q - $fq];   // … , fresh, campaign (the ones that count)
            if (!$off) { $tn += $n; $tq += $q; }
        }
        return ['p' => $P, 'tn' => $tn, 'tq' => $tq, 'at' => time()];
    };
    $T = function_exists('hrms_memo') ? hrms_memo('sp_ratio_t_' . $day, 60, $today) : $today();
    $mine = $T['p'][$me] ?? $T['p'][(string)$me] ?? null;
    if (!$mine) json_response(['ok' => true, 'day' => $day, 'me' => null]);      // not a sales executive / nothing today: no strip
    // the own line: his last 5 worked days, as Today vs own line shows it (worked out for everybody once in 30 minutes)
    $lines = function () use ($pdo, $day) {
        $o = [];
        try {
            if (!function_exists('dw_avg') && is_file(__DIR__ . '/down_watch.php')) { $GLOBALS['dw_funcs_only'] = true; try { require_once __DIR__ . '/down_watch.php'; } catch (Throwable $e) { } unset($GLOBALS['dw_funcs_only']); }
            if (!function_exists('dw_avg')) return $o;
            $cut = ''; try { if (function_exists('qa_cut')) $cut = (string)qa_cut($pdo); } catch (Throwable $e) { $cut = ''; }
            [$people] = dw_avg($pdo, $day, $day, $cut);
            foreach ((array)$people as $e => $p) { $c = $p['c5'] ?? null; if ($c === null) continue; $q5 = (int)($p['q5'] ?? 0); $o[(int)$e] = [(float)$c, (int)round($c * $q5 / 100), $q5, (int)($p['d5'] ?? 0), (int)($p['ticket'] ?? 0)]; }
        } catch (Throwable $e) { error_log('sp.ratio lines: ' . $e->getMessage()); }
        return $o;
    };
    $L = function_exists('hrms_memo') ? hrms_memo('sp_ratio_l_' . $day, 1800, $lines) : $lines();
    [$n, $q, $s] = [(int)$mine[0], (int)$mine[1], (int)$mine[2]];
    $tp = (int)$T['tq'] > 0 ? (int)$T['tn'] / (int)$T['tq'] : 0.0;      // the team's ratio as a fraction
    $ln = $L[$me] ?? $L[(string)$me] ?? null;
    $ticket = $n > 0 && $s > 0 ? (int)round($s / $n) : (($ln && (int)$ln[4] > 0) ? (int)$ln[4] : 2400);
    $needTeam = $tp > 0 ? max(0, (int)ceil($tp * $q - 1e-9) - $n) : 0;
    $canTake = $tp > 0 ? max(0, (int)floor($n / $tp + 1e-9) - $q) : null;
    $after = $tp > 0 ? max(0, (int)floor(($n + $needTeam) / $tp + 1e-9) - $q) : null;
    $needLine = $ln ? max(0, (int)ceil($ln[0] / 100 * $q - 1e-9) - $n) : null;
    // 🆕📣 fresh / campaign mix (owner, 1 Dec 2026)
    $fq = (int)($mine[4] ?? 0); $cq = (int)($mine[5] ?? max(0, $q - $fq)); $pts = sp_mix_pts($pdo); $mNeed = (int)ceil(sp_mix_need($pts, (float)$fq) - 1e-9);
    $mix = ['fresh' => $fq, 'camp' => $cq, 'need' => $mNeed, 'due' => max(0, $mNeed - $cq), 'take_f' => 0, 'take_c' => 0];
    if ($canTake !== null && $canTake > 0) { [$mix['take_f'], $mix['take_c']] = sp_mix_split($pts, $fq, $cq, (int)$canTake); }
    json_response(['ok' => true, 'day' => $day, 'minq' => $minQ,
        'me' => ['n' => $n, 'q' => $q, 'pct' => $q > 0 ? round($n / $q * 100, 1) : null, 's' => $s],
        'team' => ['n' => (int)$T['tn'], 'q' => (int)$T['tq'], 'pct' => $tp > 0 ? round($tp * 100, 1) : null],
        'line' => $ln ? ['pct' => round($ln[0], 1), 'n' => $ln[1], 'q' => $ln[2], 'days' => $ln[3]] : null,
        'need_team' => $needTeam, 'can_take' => $canTake, 'after_take' => $after, 'need_line' => $needLine, 'ticket' => $ticket, 'mix' => $mix, 'at' => (int)($T['at'] ?? time())]);
}
