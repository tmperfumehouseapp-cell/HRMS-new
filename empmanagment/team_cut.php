<?php
declare(strict_types=1);
/**
 * 📉 TEAM-AVERAGE CUT (owner, 2 Dec 2026). After every other commission rule (chart, offers, code rule, ticket bonus, typed by hand), a salesperson's DAY commission is cut by:
 *   A. ORDERS: orders needed at today's TEAM conversion (team orders ÷ team queries, the "Team today" of Sales → Live → Blocks) minus the orders he made.
 *      A fraction of .4 or more counts as the next order (1.4 → 2). Steps: 2 behind = 10%, 3 = 20% … 10 = 90%, 11 or more = 100%. Under 10 queries: not judged.
 *   B. TICKET: his ticket (sales ÷ orders, orders above ₹6,000 and Myntra / Amazon / Flipkart left out) against the team's ticket counted the same way.
 *      Up to ₹100 below = nothing, 100–200 = 5%, 200–300 = 10%, 300–400 = 20%, 400–500 = 30%, more = 40%. Under 3 orders: not judged.
 *   A + B add up, never above 100%. The WHOLE business day counts (10 AM to 10 AM); the cut is worked out again while codes / orders change, and stops changing with the month close.
 * Everything is a setting (cm_team_cut, edited on the Commission rules page). OFF until the owner switches it on and sets the start date.
 * The percentages are stored per day and person (cm_team_cut) and read by the engine (cm_day): they do not depend on the commission, so there is no loop.
 */

function tc_default(): array
{
    $st = []; for ($k = 2; $k <= 10; $k++) $st[] = [$k, ($k - 1) * 10]; $st[] = [11, 100];
    return ['on' => 0, 'from' => '', 'minq' => 10, 'round' => 0.4, 'steps' => $st,
        'tk_on' => 0, 'tk_min' => 3, 'tk_big' => 6000, 'tk_steps' => [[100, 5], [200, 10], [300, 20], [400, 30], [500, 40]]];
}
function tc_clean(array $in): array
{
    $d = tc_default(); $n = function ($v, $lo, $hi, $def) { return is_numeric($v) ? max($lo, min($hi, round((float)$v, 2))) : $def; };
    $o = ['on' => !empty($in['on']) ? 1 : 0, 'from' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($in['from'] ?? '')) ? (string)$in['from'] : '',
        'minq' => (int)$n($in['minq'] ?? null, 0, 1000, $d['minq']), 'round' => $n($in['round'] ?? null, 0.01, 1, $d['round']),
        'tk_on' => !empty($in['tk_on']) ? 1 : 0, 'tk_min' => (int)$n($in['tk_min'] ?? null, 1, 100, $d['tk_min']), 'tk_big' => $n($in['tk_big'] ?? null, 0, 1000000, $d['tk_big'])];
    foreach (['steps' => [1, 1000], 'tk_steps' => [0, 100000]] as $k => [$lo, $hi]) {
        $s = []; foreach ((array)($in[$k] ?? $d[$k]) as $r) { if (!is_array($r) || count($r) < 2 || !is_numeric($r[0]) || !is_numeric($r[1])) continue; $s[] = [$n($r[0], $lo, $hi, 0), $n($r[1], 0, 100, 0)]; }
        usort($s, function ($a, $b) { return $a[0] <=> $b[0]; }); $o[$k] = array_slice($s, 0, 30);
    }
    return $o;
}
function tc_cfg(PDO $pdo, bool $reload = false): array
{
    static $c = null; if ($c !== null && !$reload) return $c;
    $j = json_decode((string)setting_get($pdo, 'cm_team_cut', ''), true);
    return $c = is_array($j) ? tc_clean($j + tc_default()) : tc_default();
}
/** the % for "behind" orders (already counted with the .4 rule) and for "below" rupees of ticket: the highest step reached */
function tc_step(array $steps, float $v): float { $p = 0.0; foreach ($steps as $s) if ($v + 1e-9 >= (float)$s[0]) $p = (float)$s[1]; return $p; }
function tc_tk_step(array $steps, float $gap): float { $p = 0.0; foreach ($steps as $s) if ($gap > (float)$s[0] + 1e-9) $p = (float)$s[1]; return $p; }
function tc_count(float $behind, float $round): int { if ($behind <= 0) return 0; $f = floor($behind); return (int)(($behind - $f >= $round - 1e-9) ? $f + 1 : $f); }

/** One day's cut, person by person, from the figures the Blocks board uses. $people = [id => [name, q, n, tsales, tn]] (tsales / tn = ticket orders only). */
function tc_work(array $cfg, array $people): array
{
    $tq = 0.0; $tn = 0.0; $ts = 0.0; $tt = 0.0;
    foreach ($people as $p) { $tq += $p['q']; $tn += $p['n']; $ts += $p['tsales']; $tt += $p['tn']; }
    $rate = $tq > 0 ? $tn / $tq : 0.0; $team = $tt > 0 ? $ts / $tt : 0.0; $out = [];
    foreach ($people as $id => $p) {
        $need = $p['q'] * $rate; $beh = max(0.0, $need - $p['n']); $cnt = 0; $c1 = 0.0;
        if ($p['q'] >= $cfg['minq'] && $rate > 0) { $cnt = tc_count($beh, (float)$cfg['round']); $c1 = tc_step($cfg['steps'], (float)$cnt); }
        $tk = $p['tn'] > 0 ? $p['tsales'] / $p['tn'] : 0.0; $gap = ($p['tn'] > 0 && $team > 0) ? $team - $tk : 0.0; $c2 = 0.0;
        if ($cfg['tk_on'] && $p['tn'] >= $cfg['tk_min'] && $gap > 0) $c2 = tc_tk_step($cfg['tk_steps'], $gap);
        $out[(int)$id] = ['name' => $p['name'], 'q' => round($p['q'], 1), 'n' => $p['n'], 'need' => round($need, 2), 'behind' => round($beh, 2), 'cnt' => $cnt, 'c1' => $c1,
            'ticket' => round($tk), 'gap' => round($gap), 'c2' => $c2, 'pct' => min(100.0, $c1 + $c2)];
    }
    return ['rate' => round($rate * 100, 2), 'team_ticket' => round($team), 'people' => $out];
}

function tc_table(PDO $pdo): bool
{
    static $ok = null; if ($ok !== null) return $ok;
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS cm_team_cut (day DATE NOT NULL, emp_id INT NOT NULL, pct DECIMAL(6,2) NOT NULL DEFAULT 0, data TEXT NULL, at INT NOT NULL DEFAULT 0, PRIMARY KEY (day, emp_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); $ok = true; }
    catch (Throwable $e) { error_log('tc_table: ' . $e->getMessage()); $ok = false; }
    return $ok;
}
/** the stored day: [emp_id => ['pct' => %, ...detail]] plus '_team' => [rate, team_ticket] */
function tc_map(PDO $pdo, string $day): array
{
    if (isset($GLOBALS['tc_memo'][$day])) return $GLOBALS['tc_memo'][$day];
    $o = []; if (!tc_table($pdo)) return $o;
    try { $q = $pdo->prepare("SELECT emp_id, pct, data FROM cm_team_cut WHERE day = ?"); $q->execute([$day]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) { $d = json_decode((string)$r['data'], true); $o[(int)$r['emp_id']] = (is_array($d) ? $d : []) + ['pct' => (float)$r['pct']]; } }
    catch (Throwable $e) { }
    return $GLOBALS['tc_memo'][$day] = $o;
}
/** Is the rule live on this day? */
function tc_on(PDO $pdo, string $day): bool { $c = tc_cfg($pdo); return $c['on'] && $c['from'] !== '' && $day >= $c['from']; }

/** Work a day out again from the live figures (the Control Tower snapshot = the Blocks board) and store it. Read-only for orders and queries. */
function tc_compute(PDO $pdo, string $day): ?array
{
    if (!empty($GLOBALS['tc_busy']) || !function_exists('ct_snapshot') || !function_exists('cm_day')) return null;
    $GLOBALS['tc_busy'] = true;
    try {
        $snap = ct_snapshot($pdo, $day); $emps = (array)($snap['emps_all'] ?? $snap['emps'] ?? []);
        $real = null;      // campaign / community replies: only the real ones count (the same as the board)
        if (!function_exists('dw_real_counts') && is_file(__DIR__ . '/down_watch.php')) { $GLOBALS['dw_funcs_only'] = true; require_once __DIR__ . '/down_watch.php'; unset($GLOBALS['dw_funcs_only']); }
        try { $cut0 = function_exists('qa_cut') ? (string)qa_cut($pdo) : ''; if ($cut0 !== '' && $day >= $cut0 && function_exists('dw_day_window')) { [$a, $b] = dw_day_window($pdo, $day); $real = dw_real_counts($pdo, $a, $b); } } catch (Throwable $e) { $real = null; }
        $cfg = tc_cfg($pdo); $big = (float)$cfg['tk_big'];
        $lines = []; $cr = cm_day($pdo, $day); foreach ((array)($cr['rows'] ?? []) as $x) $lines[(int)$x['id']] = (array)$x['lines'];
        $P = [];
        foreach ($emps as $e) {
            if (!empty($e['role_kind']) && $e['role_kind'] !== 'executive') continue; if (isset($e['working']) && $e['working'] === false) continue;
            $id = (int)$e['id']; $q = (float)($e['queries'] ?? 0) + (is_array($real) ? (float)($real[$id][1] ?? 0) : (float)($e['cq'] ?? 0)); $n = (float)($e['orders'] ?? 0);
            if ($q <= 0 && $n <= 0) continue;
            $s = 0.0; $c = 0;
            foreach ($lines[$id] ?? [] as $l) { if (strpos((string)$l['rule'], 'offer marketplace') === 0) continue; $pr = (float)$l['price']; if ($big > 0 && $pr > $big) continue; $s += $pr; $c++; }
            $P[$id] = ['name' => (string)$e['name'], 'q' => $q, 'n' => $n, 'tsales' => $s, 'tn' => $c];
        }
        $w = tc_work($cfg, $P);
        if (tc_table($pdo)) {
            $pdo->beginTransaction();
            $pdo->prepare("DELETE FROM cm_team_cut WHERE day = ?")->execute([$day]); $ins = $pdo->prepare("INSERT INTO cm_team_cut (day, emp_id, pct, data, at) VALUES (?,?,?,?,?)"); $t = time();
            $ins->execute([$day, 0, 0, json_encode(['rate' => $w['rate'], 'team_ticket' => $w['team_ticket']]), $t]);
            foreach ($w['people'] as $id => $r) $ins->execute([$day, $id, $r['pct'], json_encode($r + ['rate' => $w['rate'], 'team_ticket' => $w['team_ticket']]), $t]);
            $pdo->commit();
        }
        unset($GLOBALS['tc_memo'][$day]);
        return $w;
    } catch (Throwable $e) { try { if ($pdo->inTransaction()) $pdo->rollBack(); } catch (Throwable $x) { } error_log('tc_compute ' . $day . ': ' . $e->getMessage()); return null; }
    finally { $GLOBALS['tc_busy'] = false; }
}
/** Keep a live day up to date: today and the 3 days before are worked out again every 10 minutes (codes are added a day or two late); older days once. */
function tc_refresh(PDO $pdo, string $day): void
{
    static $done = []; if (isset($done[$day]) || !empty($GLOBALS['tc_busy']) || !tc_on($pdo, $day)) return; $done[$day] = 1;
    $today = function_exists('biz_today') ? biz_today($pdo) : date('Y-m-d'); if ($day > $today) return;
    $at = 0; try { if (tc_table($pdo)) { $q = $pdo->prepare("SELECT at FROM cm_team_cut WHERE day = ? AND emp_id = 0"); $q->execute([$day]); $at = (int)$q->fetchColumn(); } } catch (Throwable $e) { }
    $recent = $day >= date('Y-m-d', strtotime($today . ' -3 day'));
    if ($at > 0 && (!$recent || $at > time() - 600)) return;
    tc_compute($pdo, $day);
}
