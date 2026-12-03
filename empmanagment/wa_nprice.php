<?php
/**
 * wa_nprice.php — 🤖 HIS NEXT PRICE, a variable for any pre-made message (owner, 3 Dec 2026).
 *
 * "A customer was told Rs 1,810 today and the salesman came down to Rs 1,700. If tomorrow's Lineup message is a fixed message with Rs 100 off the
 *  usual price, it means nothing - he already has a lower one. Make it a variable: check his chat and decide the price for every customer -
 *  if he already got a lower price today or yesterday, the next day he gets Rs 100 less than THAT."
 *
 * How the price of ONE customer is worked out (wnp_next), each time a message is sent (so it is always the newest):
 *  1. WHAT he wants: his own "4 x 50 ml" in the chat, else the combo of the last price told to him personally, else his size word (20 ml ->
 *     10 x 20, 50 ml -> 4 x 50, 100 ml -> 2 x 100), else 4 x 50 ml. Never below 100 ml (our combo minimum).
 *  2. WHAT HE WAS TOLD (last 30 days, only what OUR side wrote; failed sends do not count):
 *     - personally (the salesman, the bot, the price offer after a reply - also recorded in wa_offer): "N x S ml ... Rs P", "200 ml ... Rs P",
 *       a chart price written alone, an amount written alone next to a price word ("1700 final", "Rs 1750") when it fits his combo.
 *       A price for another size counts at the same depth of the chart (ml_slab_chart: % columns, interpolated), at most down to the floor.
 *     - in a pre-made campaign message (template): only a price for HIS combo, and not one below the chart's floor (a special deal with a
 *       condition, e.g. "5 old bottles = 5 x 50 ml @ Rs 2,000") - broadcast menus of many sizes would otherwise push everyone to the floor.
 *     The LOWEST is what he was told.
 *  3. THE NEXT PRICE: nothing told yet -> the chart's 6% price ("campaign price"). Told -> Rs <step> less than the lowest he was told
 *     (setting wa_np_step, default 100), never above the 6% price, never below the chart's floor (2.8%). At the floor already -> the same
 *     price again (never higher).
 *  Text: "4 x 50 ml (200 ml) combo sirf Rs 2,100" (the same line as the Lineup's price steps).
 * Used by: wa_camp_resolve_vars (variable source 'next_price', any campaign), the 7-Day Lineup (line '@price'), its preview (wa.r7_np_preview).
 * Functions only; reads, never writes.
 */
if (!function_exists('wnp_next')) {

/** The chart in a form for working out: ['cols' => [7, 6.5, …], 'rows' => [ml => [prices]], 'floor' => 2.8] or null. */
function wnp_chart(PDO $pdo): ?array
{
    static $c = null; if ($c !== null) return $c ?: null;
    $j = json_decode((string)setting_get($pdo, 'ml_slab_chart', ''), true); if (!is_array($j) || empty($j['cols']) || empty($j['rows'])) { $c = []; return null; }
    $cols = array_values(array_map('floatval', (array)$j['cols'])); $rows = [];
    foreach ((array)$j['rows'] as $r) { $ml = (int)($r['ml'] ?? 0); $p = array_map('intval', array_values((array)($r['p'] ?? []))); if ($ml > 0 && count($p) === count($cols) && $p[0] > 0 && min($p) > 0) $rows[$ml] = $p; }
    if (count($cols) < 2 || !$rows) { $c = []; return null; }
    foreach ($cols as $i => $v) if ($i > 0 && $v >= $cols[$i - 1]) { $c = []; return null; }   // columns must go from high to low
    $fl = (float)($j['floor'] ?? 0); if ($fl <= 0 || $fl >= end($cols)) $fl = (float)end($cols);
    ksort($rows); return $c = ['cols' => $cols, 'rows' => $rows, 'floor' => $fl];
}
/** How deep (the % of the chart) the price $p is on the row of $ml ml: straight lines between the columns, the last slope goes on below the last column. */
function wnp_level(array $ch, int $ml, int $p): ?float
{
    $r = $ch['rows'][$ml] ?? null; if (!$r) return null; $c = $ch['cols']; $n = count($c);
    if ($p >= $r[0]) return $c[0];
    for ($i = 0; $i < $n - 1; $i++) if ($p <= $r[$i] && $p >= $r[$i + 1]) return $r[$i] === $r[$i + 1] ? $c[$i + 1] : $c[$i] - ($r[$i] - $p) / ($r[$i] - $r[$i + 1]) * ($c[$i] - $c[$i + 1]);
    $d = $r[$n - 2] - $r[$n - 1]; if ($d <= 0) return $c[$n - 1];
    return max(0.0, $c[$n - 1] - ($r[$n - 1] - $p) / $d * ($c[$n - 2] - $c[$n - 1]));
}
/** The price of the row of $ml ml at the depth $lvl (%), the same straight lines. */
function wnp_price(array $ch, int $ml, float $lvl): ?int
{
    $r = $ch['rows'][$ml] ?? null; if (!$r) return null; $c = $ch['cols']; $n = count($c);
    if ($lvl >= $c[0]) return $r[0];
    for ($i = 0; $i < $n - 1; $i++) if ($lvl <= $c[$i] && $lvl >= $c[$i + 1]) return (int)round($r[$i] - ($c[$i] - $lvl) / ($c[$i] - $c[$i + 1]) * ($r[$i] - $r[$i + 1]));
    return (int)round($r[$n - 1] - ($c[$n - 1] - $lvl) / ($c[$n - 2] - $c[$n - 1]) * ($r[$n - 2] - $r[$n - 1]));
}
/** Rupees less each time (setting wa_np_step, Rs 10 - 1,000, default 100). */
function wnp_step(PDO $pdo): int { return max(10, min(1000, (int)setting_get($pdo, 'wa_np_step', '100'))); }
/** An amount as a number: "2,200" / "2200" / "2.200" -> 2200. */
function wnp_num(string $s): int { return (int)preg_replace('/\D/', '', $s); }
/** Is ($ml ml, Rs $p) a believable price of the chart's row (60% - 115% of its top price)? Keeps a per-bottle price, an order number or a phone number out. */
function wnp_fits(array $ch, int $ml, int $p): bool { $r = $ch['rows'][$ml] ?? null; return $r && $p >= 0.6 * $r[0] && $p <= 1.15 * $r[0]; }
/** The prices OUR side wrote in ONE message: [[total ml, price, how, bottle size], …] for "4 x 50 ml … Rs P" / "200 ml … Rs P";
 *  else the amounts written alone: [[0, amount, 'bare', 0, has ₹ / a price word], …] (wnp_next decides their size; not for a template: $tpl). */
function wnp_parse(array $ch, string $body, bool $tpl = false): array
{
    $b = mb_strtolower(str_replace(['*', '_', '~'], '', $body)); $out = []; $amt = '(?:₹|rs\.?|inr|rupees?|=|@|sirf|only|just|me|mein|-)\s*:?\s*(\d{1,2}[,.]\d{3}|\d{3,5})(?![\d%])';
    // "4 x 50 ml … Rs 2,200" (the price may be on the next line, as in the price offer: "4 x 50 ml (200 ml)\n💥 Sirf ₹2,200 (ek bottle ₹550)")
    $cm = []; if (preg_match_all('/(?<![\d.])(\d{1,2})\s*[x×*]\s*(20|30|50|100)\s*ml/u', $b, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) foreach ($m as $x) $cm[] = [(int)$x[1][0] * (int)$x[2][0], $x[0][1] + strlen($x[0][0]), $x[0][1], (int)$x[2][0]];
    foreach ($cm as $k => $x) {
        $end = $x[1] + 90; foreach ($cm as $k2 => $y) if ($k2 > $k) { $end = min($end, $y[2]); break; }   // up to the next combo
        $seg = substr($b, $x[1], max(0, $end - $x[1])); $seg = (string)preg_replace('/\(\s*\d{2,4}\s*ml\s*\)/u', ' ', $seg);
        if (preg_match('/' . $amt . '/u', $seg, $a) && wnp_fits($ch, $x[0], wnp_num($a[1]))) $out[] = [$x[0], wnp_num($a[1]), 'combo', $x[3]];
    }
    // "200 ml perfume sirf Rs 1,999" (a total)
    if (!$cm && preg_match_all('/(?<![\d.])(\d{2,4})\s*ml\b(.{0,45})/u', $b, $m, PREG_SET_ORDER)) foreach ($m as $x) { $ml = (int)$x[1];
        if (preg_match('/' . $amt . '/u', $x[2], $a) && wnp_fits($ch, $ml, wnp_num($a[1]))) $out[] = [$ml, wnp_num($a[1]), 'total', 0]; }
    if ($out || $cm || $tpl) return $out;   // a pre-made (template) message: only its written combos
    // amounts written alone ("1700 final", "Rs 2,050 me kar denge"); a year (2026), a date (03-12-2026), an order / phone number are left out
    if (preg_match_all('/(₹|rs\.?\s?|inr\s?)?(?<![\d,.\/-])(\d{1,2},\d{3}|\d{3,5})(?![\d,%\/-])/u', $b, $m, PREG_SET_ORDER)) {
        $word = (bool)preg_match('/₹|\brs\b|price|rate|final|sirf|only|offer|discount|combo|kar dete|kar denge|de denge|de dete|rupay|rupees|ભાવ|કિંમત|किमत|कीमत/u', $b);
        foreach ($m as $x) { $v = wnp_num($x[2]); $cur = trim((string)$x[1]) !== ''; $plain = !$cur && strpos($x[2], ',') === false;
            if ($v < 900 || ($plain && $v >= 2020 && $v <= 2035)) continue;
            $out[] = [0, $v, 'bare', 0, $cur || $word];
        }
    }
    return $out;
}
/** 🤖 The next price of one customer. null = no chart. Else ['text', 'price', 'qty', 'size', 'ml', 'told' (null = nothing told), 'told_ml', 'told_at', 'start' (6%), 'floor', 'step', 'why']. */
function wnp_next(PDO $pdo, string $phone, ?int $now = null): ?array
{
    $ch = wnp_chart($pdo); if (!$ch) return null; $now = $now ?? time(); $since = date('Y-m-d H:i:s', $now - 30 * 86400); $rows = $ch['rows'];
    $msgs = []; try { $q = $pdo->prepare("SELECT dir, mtype, body, ts FROM wa_messages WHERE phone = ? AND dir IN ('in', 'out') AND status <> 'failed' AND ts >= ? AND body IS NOT NULL AND body <> '' ORDER BY id DESC LIMIT 150"); $q->execute([$phone, $since]); $msgs = array_reverse($q->fetchAll(PDO::FETCH_ASSOC)); } catch (Throwable $e) { }
    // 1. what he wants: "4 x 50 ml" in his own words, else his size word
    $cust = ''; foreach ($msgs as $m) if ((string)$m['dir'] === 'in') $cust .= ' ' . mb_strtolower((string)$m['body']);
    $hq = 0; $hs = 0; if (preg_match_all('/(?<![\d.])(\d{1,2})\s*[x×*]\s*(20|30|50|100)\s*ml/u', $cust, $mm, PREG_SET_ORDER)) { $l = end($mm); $hq = (int)$l[1]; $hs = (int)$l[2]; }
    elseif (preg_match_all('/(?<![\d.])(20|30|50|100)\s*ml\b/u', $cust, $mm)) $hs = (int)end($mm[1]);
    // 2. what our side told him: [ml, price, how, when, bottle size, message no.]. Personal = the salesman, the bot, the price offer;
    //    a pre-made (template) campaign message counts only for his own combo, and not when it is below the chart's floor (a special deal with a condition, like old bottles)
    $quotes = []; $camp = []; $bare = []; $mi = 0;
    try { $q = $pdo->prepare("SELECT qty, ml, price, at FROM wa_offer WHERE phone = ? AND ok >= 1 AND price > 0 AND qty > 0 AND at >= ? ORDER BY id"); $q->execute([$phone, $since]); foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) { $t = (int)$r['qty'] * (int)$r['ml']; if (isset($rows[$t])) $quotes[] = [$t, (int)$r['price'], 'offer', (string)$r['at'], (int)$r['ml'], --$mi]; } } catch (Throwable $e) { }
    foreach ($msgs as $i => $m) if ((string)$m['dir'] === 'out') { $tpl = (string)$m['mtype'] === 'template';
        foreach (wnp_parse($ch, (string)$m['body'], $tpl) as $x) { if ($x[2] === 'bare') $bare[] = [$x[1], $x[4], (string)$m['ts']]; elseif ($tpl) $camp[] = [$x[0], $x[1], 'camp', (string)$m['ts'], $x[3], $i]; else $quotes[] = [$x[0], $x[1], $x[2], (string)$m['ts'], $x[3], $i]; } }
    usort($quotes, fn($a, $b) => strcmp($a[3], $b[3]) ?: $a[5] <=> $b[5]);
    // his combo: his own "N x S ml", else the combo of the last price told to him personally (of several in one message: his size, else the first),
    // else his size word (20 ml -> 10 x 20 …), else 4 x 50 ml; never below 100 ml
    $T = 0; $size = 0;
    if ($hq > 0 && isset($rows[$hq * $hs])) { $T = $hq * $hs; $size = $hs; }
    if ($T <= 0 && $quotes) { $l = end($quotes); $grp = array_values(array_filter($quotes, fn($x) => $x[5] === $l[5])); $pick = $grp[0]; foreach ($grp as $x) if ($hs > 0 && $x[4] === $hs) { $pick = $x; break; } $T = $pick[0]; $size = $pick[4]; }
    if ($T <= 0 && $hs > 0) foreach ([20 => [10, 8, 5], 30 => [5, 4, 10], 50 => [4, 3, 5], 100 => [2, 3]][$hs] ?? [] as $n) if (isset($rows[$n * $hs])) { $T = $n * $hs; break; }
    if ($T <= 0 || !isset($rows[$T])) $T = isset($rows[200]) ? 200 : (int)array_keys($rows)[0];
    if ($T < 100) foreach (array_keys($rows) as $ml) if ($ml >= 100) { $T = $ml; break; }
    if ($hs > 0 && $T % $hs === 0 && $T / $hs <= 12) $size = $hs;
    if ($size <= 0 || $T % $size !== 0 || $T / $size > 12) $size = $T % 50 === 0 ? 50 : ($T % 20 === 0 ? 20 : 0);
    $qty = $size > 0 ? intdiv($T, $size) : 0;
    $floor = (int)(round(wnp_price($ch, $T, (float)$ch['floor']) / 10) * 10);
    // an amount written alone: his combo when it is a believable price of it (with Rs / a price word), else the chart price it is (the row nearest his combo)
    foreach ($bare as [$v, $priced, $ts]) {
        if ($priced && wnp_fits($ch, $T, $v)) { $quotes[] = [$T, $v, 'said', $ts, 0, 0]; continue; }
        $best = 0; foreach ($rows as $ml => $r) if ($ml >= 100 && in_array($v, $r, true) && ($best === 0 || abs($ml - $T) < abs($best - $T) || (abs($ml - $T) === abs($best - $T) && $ml > $best))) $best = $ml;
        if ($best > 0) $quotes[] = [$best, $v, 'chart', $ts, 0, 0];
    }
    foreach ($camp as $x) if ($x[0] === $T && $x[1] >= $floor) $quotes[] = $x;
    // the lowest he was told, at his combo (a price of another size counts at the same depth of the chart, at most down to the chart's floor)
    $told = null; $toldMl = 0; $toldAt = ''; $toldHow = ''; $toldRaw = 0;
    foreach ($quotes as $x) {
        if ($x[0] === $T) $p = $x[1]; else { $lv = wnp_level($ch, $x[0], $x[1]); if ($lv === null) continue; $p = wnp_price($ch, $T, max($lv, (float)$ch['floor'])); if ($p === null) continue; $p = max($p, $floor); }
        if ($told === null || $p < $told) { $told = $p; $toldMl = $x[0]; $toldAt = $x[3]; $toldHow = $x[2]; $toldRaw = $x[1]; }
    }
    // 3. the next price
    $start = (int)wnp_price($ch, $T, 6.0); $step = wnp_step($pdo);
    if ($told === null) { $price = $start; $why = 'no price told in the last 30 days: the chart\'s 6% price'; }
    else {
        $price = min($told - $step, $start); if ($price < $floor) $price = $floor < $told ? $floor : $told;
        $src = ['offer' => 'the price offer', 'combo' => 'a message', 'total' => 'a message', 'chart' => 'a chart price written in the chat', 'said' => 'a price written in the chat', 'camp' => 'a campaign message'][$toldHow] ?? 'the chat';
        $why = 'lowest told: Rs ' . number_format($told) . ($toldMl !== $T ? ' (Rs ' . number_format($toldRaw) . ' for ' . $toldMl . ' ml, the same depth of the chart)' : '') . ' in ' . $src . ($toldAt !== '' ? ', ' . date('j M H:i', (int)strtotime($toldAt)) : '')
            . ($price >= $told ? ' · already the chart\'s lowest: the same price again' : ($price === $floor && $told - $step < $floor ? ' · the chart\'s lowest price' : ($price < $told - $step ? ' · the chart\'s 6% price' : ' · Rs ' . number_format($step) . ' less')));
    }
    $combo = $qty > 1 ? $qty . ' x ' . $size . ' ml (' . $T . ' ml) combo' : $T . ' ml perfume';
    return ['text' => $combo . ' sirf Rs ' . number_format($price), 'price' => $price, 'qty' => $qty, 'size' => $size, 'ml' => $T, 'told' => $told, 'told_ml' => $toldMl, 'told_at' => $toldAt, 'start' => $start, 'floor' => $floor, 'step' => $step, 'why' => $why];
}
/** The line for the message ('' = no chart). */
function wnp_text(PDO $pdo, string $phone): string { $x = wnp_next($pdo, $phone); return $x ? (string)$x['text'] : ''; }

}
