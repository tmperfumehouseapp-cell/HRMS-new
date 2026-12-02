<?php
/**
 * wa_round.php — 🔄 7-Day Round (owner, 3 Dec 2026).
 *
 * "Split ALL my customers over 7 days, in parts (ordered in 7 / 15 / 30 / 60 days, older, asked but did not buy …). I put my own campaign and a time on each
 *  part, and it runs. Within 7 days every customer has had his turn once."
 *
 * How it works
 *  - Every customer belongs to exactly ONE part (wr7_segs: buyers by their last order and how often they ordered; people who never ordered by what they did -
 *    about to buy, interested, thinking, asked questions, only hello, not interested, never answered - and when) and to exactly ONE day of the
 *    week (1 = Monday … 7 = Sunday, from his phone number; it never changes).
 *  - On each part the owner puts one or more of HIS OWN campaigns (made on the Campaigns page, any status) and a time. Every day, a little before that time, this
 *    module makes a normal campaign: a copy of the owner's campaign (same message, variables, photo, speed, utility share, "who to leave out" rules) for
 *    "this part x today's day". The normal campaign engine sends it, so every rule of a campaign holds: opted-out customers, quiet hours, room per number,
 *    failed marketing going out again as utility.
 *  - Several campaigns on one part take turns week by week.
 *  - It makes NOTHING while it is switched off (default), and nothing while the server-load pause holds campaigns (settings wa_load_pause / wa_load_pause_sched,
 *    only read here).
 *
 *   wa.r7_get    GET  (admin)   the parts, how many customers each has (per day), the campaigns to choose from, today's state, the report of the last days
 *   wa.r7_save   POST (admin)   {on, skip_lineup, segs: {key: {on, camps: [ids], at: 'HH:MM'}}}
 *   wa.r7_count  POST (admin)   count the parts again (at most every 30 minutes; done by the minute job)
 *
 * Other code: wr7_seg_sql($key, $dayStart) is used by wa_aud_where() (filters r7seg + r7day), wr7_tick($pdo) runs from the minute job (wa_more.php),
 *             wr7_camp_ids($pdo, $since) gives the campaigns this module made (Sales Live cost panel).
 * Settings: wa_r7_cfg · wa_r7_counts · wa_r7_made · wa_r7_log · wa_r7_tick_at · wa_r7_count_ask · wa_r7_err · wa_r7_load_max
 */
if (!isset($pdo) || !function_exists('json_response')) { return; }

if (!function_exists('wr7_segs')) {

/** The groups the parts are shown in: key => title. */
function wr7_groups(): array
{
    return ['b1' => 'Customers who ordered ONCE', 'b2' => 'Customers who ordered 2 times or more', 'bx' => 'Ordered before (date not known)',
        'hot' => 'Was about to buy, did not order (hot)', 'int' => 'Interested, did not order', 'con' => 'Thinking about it, did not order', 'talk' => 'Asked questions, did not order',
        'hello' => 'Only wrote hello / yes / ok (1-2 messages)', 'not' => 'Said "not interested"', 'never' => 'Never wrote to us'];
}
/** The parts: key => [label, group, kind (buy | bx | ask | never), from days ago, to days ago (0 = no end), sub]. Every customer is in exactly ONE part. */
function wr7_segs(): array
{
    static $S = null; if ($S !== null) return $S; $S = [];
    $rb = [['7', 'in the last 7 days', 0, 7], ['15', '8-15 days ago', 7, 15], ['30', '16-30 days ago', 15, 30], ['60', '31-60 days ago', 30, 60], ['90', '61-90 days ago', 60, 90], ['180', '3-6 months ago', 90, 180], ['365', '6-12 months ago', 180, 365], ['old', 'over a year ago', 365, 0]];
    foreach ([['b1', 'Ordered once', 'one'], ['b2', 'Ordered 2+ times', 'rep']] as $v) foreach ($rb as $r) $S[$v[0] . '_' . $r[0]] = [$v[1] . ' · last order ' . $r[1], $v[0], 'buy', $r[2], $r[3], $v[2]];
    $S['bx'] = ['Ordered before (no order date in the records)', 'bx', 'bx', 0, 0, ''];
    $ra = [['7', 'in the last 7 days', 0, 7], ['30', '8-30 days ago', 7, 30], ['60', '31-60 days ago', 30, 60], ['old', 'over 60 days ago', 60, 0]];
    foreach ([['hot', 'About to buy'], ['int', 'Interested'], ['con', 'Thinking'], ['talk', 'Asked questions'], ['hello', 'Only hello / yes / ok'], ['not', 'Not interested']] as $v) foreach ($ra as $r) $S[$v[0] . '_' . $r[0]] = [$v[1] . ' · last wrote ' . $r[1], $v[0], 'ask', $r[2], $r[3], $v[0]];
    $S['n_silent'] = ['Got our message, never answered', 'never', 'never', 0, 0, 'silent'];
    $S['n_notdel'] = ['We sent, it was never delivered', 'never', 'never', 0, 0, 'notdel'];
    $S['n_untried'] = ['Never messaged yet', 'never', 'never', 0, 0, 'untried'];
    return $S;
}
/** The start of today (the parts are cut at midnight, so a customer does not change part in the middle of a day). */
function wr7_day0(?int $now = null): int
{
    return (int)strtotime(date('Y-m-d 00:00:00', $now ?? time()));
}
/** The day of the week of a moment: 1 = Monday … 7 = Sunday. */
function wr7_part(int $ts): int
{
    return (int)date('N', $ts);
}
/** The day of the week a phone number belongs to (the same sum MySQL does: MOD(CRC32(phone), 7) + 1). */
function wr7_phone_part(string $phone): int
{
    return (int)(crc32($phone) % 7) + 1;
}
/** The SQL condition of one part (aliases: s = wa_cust, c = wa_contacts, x7 = wa_cfun). null = unknown part. The dates are made here, nothing comes from outside.
 *  A buyer = has an order date (wa_cust) · "ordered before" = no date there, but an order in the funnel table · everybody else never ordered and is cut by
 *  what he did: his interest tag (hot / interested / considering / not_interested), how much he wrote (3+ messages = asked, 1-2 = only hello), or - when he
 *  never wrote - whether our messages reached him. */
function wr7_seg_sql(string $key, int $day0): ?string
{
    $S = wr7_segs(); if (!isset($S[$key])) return null;
    $kind = $S[$key][2]; $a = (int)$S[$key][3]; $b = (int)$S[$key][4]; $sub = (string)$S[$key][5];
    $d = function (int $n) use ($day0) { return "'" . date('Y-m-d H:i:s', $day0 - $n * 86400) . "'"; };
    $rng = function (string $col) use ($a, $b, $d) { $w = []; if ($a > 0) $w[] = $col . ' < ' . $d($a - 1); if ($b > 0) $w[] = $col . ' >= ' . $d($b - 1); return $w; };
    $tags = "('hot', 'interested', 'considering', 'not_interested')"; $w = [];
    if ($kind === 'buy') { $w[] = 's.last_order IS NOT NULL'; $w = array_merge($w, $rng('s.last_order')); $w[] = $sub === 'rep' ? 'COALESCE(s.n, 0) >= 2' : 'COALESCE(s.n, 0) < 2'; }
    elseif ($kind === 'bx') { $w[] = 's.last_order IS NULL'; $w[] = 'COALESCE(x7.orders_n, 0) > 0'; }
    else {
        $w[] = 's.last_order IS NULL'; $w[] = 'COALESCE(x7.orders_n, 0) = 0';
        if ($kind === 'ask') {
            $w[] = 'c.last_in_at IS NOT NULL'; $w = array_merge($w, $rng('c.last_in_at'));
            if ($sub === 'talk') { $w[] = "COALESCE(x7.intent, '') NOT IN $tags"; $w[] = 'COALESCE(x7.in_n, 0) >= 3'; }
            elseif ($sub === 'hello') { $w[] = "COALESCE(x7.intent, '') NOT IN $tags"; $w[] = 'COALESCE(x7.in_n, 0) < 3'; }
            else $w[] = "x7.intent = '" . ['hot' => 'hot', 'int' => 'interested', 'con' => 'considering', 'not' => 'not_interested'][$sub] . "'";
        } else {
            $w[] = 'c.last_in_at IS NULL';
            if ($sub === 'silent') $w[] = 'COALESCE(x7.deliv_n, 0) > 0';
            elseif ($sub === 'notdel') { $w[] = 'COALESCE(x7.deliv_n, 0) = 0'; $w[] = 'COALESCE(x7.out_n, 0) > 0'; }
            else { $w[] = 'COALESCE(x7.deliv_n, 0) = 0'; $w[] = 'COALESCE(x7.out_n, 0) = 0'; }
        }
    }
    return '(' . implode(' AND ', $w) . ')';
}
function wr7_cfg(PDO $pdo): array
{
    $c = json_decode((string)setting_get($pdo, 'wa_r7_cfg', ''), true); if (!is_array($c)) $c = [];
    $o = ['on' => !empty($c['on']) ? 1 : 0, 'skip_lineup' => array_key_exists('skip_lineup', $c) ? (empty($c['skip_lineup']) ? 0 : 1) : 1, 'src' => in_array((string)($c['src'] ?? ''), ['contacts', 'all'], true) ? (string)$c['src'] : 'contacts', 'segs' => []];
    foreach (wr7_segs() as $k => $x) {
        $s = is_array($c['segs'][$k] ?? null) ? $c['segs'][$k] : [];
        $camps = array_slice(array_values(array_unique(array_filter(array_map('intval', (array)($s['camps'] ?? [])), function ($v) { return $v > 0; }))), 0, 8);
        $at = preg_match('/^(\d{2}):(\d{2})$/', (string)($s['at'] ?? ''), $m) && (int)$m[1] >= 9 && (int)$m[1] <= 21 && (int)$m[2] <= 59 ? (string)$s['at'] : '11:00';
        $o['segs'][$k] = ['on' => !empty($s['on']) && $camps ? 1 : 0, 'camps' => $camps, 'at' => $at];
    }
    return $o;
}
/** Why no campaign may be made now ('' = it may): the server-load pause of the other chat holds campaigns. Only reads. */
function wr7_held(PDO $pdo): string
{
    $st = json_decode((string)setting_get($pdo, 'wa_load_pause', ''), true); $sch = json_decode((string)setting_get($pdo, 'wa_load_pause_sched', ''), true);
    if (is_array($st) && !empty($st['on']) && !empty($st['ids'])) return 'Campaigns are paused for the server load (' . count((array)$st['ids']) . ' held). The Round waits until they are put back.';
    if (is_array($sch) && $sch) return 'Scheduled campaigns are held for the server load. The Round waits until they are put back.';
    return '';
}
/** How many customers each part has, per day of the week: ONE pass over the customers. */
function wr7_count(PDO $pdo, string $src, ?int $now = null): array
{
    $now = $now ?? time(); $d0 = wr7_day0($now); $case = 'CASE';
    foreach (wr7_segs() as $k => $x) $case .= ' WHEN ' . wr7_seg_sql($k, $d0) . " THEN '" . $k . "'";
    $case .= " ELSE 'x' END";
    if (function_exists('wa_cust_ready')) wa_cust_ready($pdo);
    if (function_exists('cfun_tables')) { try { cfun_tables($pdo); } catch (Throwable $e) { } }
    if ($src === 'all') { $from = "wa_cust s LEFT JOIN wa_contacts c ON c.phone = s.phone LEFT JOIN wa_cfun x7 ON x7.phone = s.phone WHERE s.phone REGEXP '^[6-9][0-9]{9}$'"; $P = 's.phone'; }
    else { $from = "wa_contacts c LEFT JOIN wa_cust s ON s.phone = c.phone LEFT JOIN wa_cfun x7 ON x7.phone = c.phone"; $P = 'c.phone'; }
    $o = ['at' => $now, 'src' => $src, 'total' => 0, 'ok' => 0, 'segs' => []];
    foreach (wr7_segs() as $k => $x) $o['segs'][$k] = ['n' => 0, 'ok' => 0, 'parts' => [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0, 6 => 0, 7 => 0]];
    $q = $pdo->query("SELECT $case AS seg, MOD(CRC32($P), 7) AS part, COUNT(*) AS n, SUM(CASE WHEN COALESCE(c.optout, 0) = 0 AND COALESCE(c.camp_optout, 0) = 0 THEN 1 ELSE 0 END) AS ok FROM $from GROUP BY 1, 2");
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $k = (string)$r['seg']; $n = (int)$r['n']; $ok = (int)$r['ok']; $o['total'] += $n; $o['ok'] += $ok;
        if (!isset($o['segs'][$k])) continue;
        $o['segs'][$k]['n'] += $n; $o['segs'][$k]['ok'] += $ok; $o['segs'][$k]['parts'][(int)$r['part'] + 1] += $ok;
    }
    return $o;
}
function wr7_log_add(PDO $pdo, array $row): void
{
    $l = json_decode((string)setting_get($pdo, 'wa_r7_log', ''), true); if (!is_array($l)) $l = [];
    array_unshift($l, $row); setting_set($pdo, 'wa_r7_log', json_encode(array_slice($l, 0, 120), JSON_UNESCAPED_UNICODE));
}
/** Makes today's campaign of one part: a copy of the owner's campaign for "this part x today's day". Returns ['st' => done | empty | error, 'cid', 'n', 'note']. */
function wr7_make(PDO $pdo, string $k, array $s, array $cfg, int $now, int $startTs): array
{
    $S = wr7_segs(); $part = wr7_part($now); $week = (int)date('W', $now); $camps = array_values($s['camps']); if (!$camps) return ['st' => 'error', 'note' => 'no campaign chosen'];
    $from = (int)$camps[$week % count($camps)];
    $q = $pdo->prepare("SELECT * FROM wa_campaigns WHERE id = ?"); $q->execute([$from]); $p = $q->fetch(PDO::FETCH_ASSOC);
    if (!$p) return ['st' => 'error', 'from' => $from, 'note' => 'campaign #' . $from . ' was not found'];
    $t = wa_camp_tpl($pdo, (int)$p['tpl_id'], true, (int)$p['media_lib_id']);
    if (!$t) return ['st' => 'error', 'from' => $from, 'note' => 'the message of campaign #' . $from . ' cannot be sent now (not approved, or its photo is missing)'];
    $aud = json_decode((string)$p['audience'], true); if (!is_array($aud)) $aud = [];
    foreach (['f', 'cf', 'paste', 'plus_paste', 'paste_n', 'smart', 'got_tpl', 'got_cid'] as $x) unset($aud[$x]);
    $aud['src'] = $cfg['src']; $aud['f'] = ['r7seg' => $k, 'r7day' => $part]; if (!empty($cfg['skip_lineup'])) $aud['f']['exclude_lineup'] = 1;
    $aud['r7'] = ['seg' => $k, 'part' => $part, 'from' => $from];
    $name = mb_substr('🔄 ' . $S[$k][0] . ' · ' . date('D j M', $now), 0, 80); $nowS = date('Y-m-d H:i:s', $now);
    $pdo->prepare("INSERT INTO wa_campaigns (name, tpl_id, audience, vars, rate, win_end, start_at, freq_days, switch_after, media_lib_id, media_folder, push, retry, own_hour, def_hour, extra, status, created_by, created_at) VALUES (?, ?, ?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'draft', ?, ?)")
        ->execute([$name, (int)$p['tpl_id'], json_encode($aud, JSON_UNESCAPED_UNICODE), (string)$p['vars'], (int)$p['rate'], date('Y-m-d H:i:s', $startTs), (int)$p['freq_days'], (int)$p['switch_after'], (int)$p['media_lib_id'], (string)$p['media_folder'], (string)$p['push'], (int)$p['retry'], (int)$p['own_hour'], (int)$p['def_hour'], (string)$p['extra'], (int)$p['created_by'], $nowS]);
    $cid = (int)$pdo->lastInsertId();
    $a2 = $aud; $a2['got_tpl'] = (int)$p['tpl_id']; $a2['got_cid'] = $cid;
    [$send, $st] = wa_camp_audience($pdo, $a2, (int)$p['freq_days']);
    if (!$send) {
        $pdo->prepare("UPDATE wa_campaigns SET status = 'cancelled', finished_at = ?, note = ? WHERE id = ?")->execute([$nowS, '7-Day Round: nobody left to message today', $cid]);
        return ['st' => 'empty', 'from' => $from, 'cid' => $cid, 'n' => 0, 'matched' => (int)($st['matched'] ?? 0), 'note' => (int)($st['matched'] ?? 0) > 0 ? 'everybody of this part already got this message (or is left out by the campaign\'s own rules): put a new campaign on this part' : 'nobody in this part today'];
    }
    $own = (int)$p['own_hour'] === 1; $base = max($now, $startTs);
    $ins = $pdo->prepare("INSERT INTO wa_camp_items (camp_id, phone, name, send_at) VALUES (?, ?, ?, ?)");
    foreach (array_chunk($send, 300) as $ch) {
        $hrs = $own ? wa_camp_user_hours($pdo, array_column($ch, 'phone')) : []; $pdo->beginTransaction();
        try { foreach ($ch as $r) $ins->execute([$cid, $r['phone'], mb_substr((string)$r['name'], 0, 120), $own ? date('Y-m-d H:i:s', wa_camp_send_at($pdo, $base, (int)($hrs[$r['phone']] ?? $p['def_hour']), (string)$r['phone'])) : null]); $pdo->commit(); }
        catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }
    $future = $startTs > $now;
    $pdo->prepare("UPDATE wa_campaigns SET status = ?, started_at = ?, note = '' WHERE id = ?")->execute([$future ? 'scheduled' : 'running', $future ? null : $nowS, $cid]);
    if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, '#' . $cid . ' ' . $name . ' made by the 7-Day Round for ' . count($send) . ' customers (copy of #' . $from . ').');
    return ['st' => 'done', 'from' => $from, 'cid' => $cid, 'n' => count($send), 'matched' => (int)($st['matched'] ?? 0)];
}
/** A half-made campaign (the job was cut while it filled the list): stopped, its unsent rows removed. */
function wr7_undo(PDO $pdo, int $cid): void
{
    if ($cid <= 0) return;
    $q = $pdo->prepare("SELECT status FROM wa_campaigns WHERE id = ?"); $q->execute([$cid]); if ((string)$q->fetchColumn() !== 'draft') return;
    $pdo->prepare("DELETE FROM wa_camp_items WHERE camp_id = ? AND status = 'queued'")->execute([$cid]);
    $pdo->prepare("UPDATE wa_campaigns SET status = 'cancelled', finished_at = ?, note = ? WHERE id = ? AND status = 'draft'")->execute([date('Y-m-d H:i:s'), '7-Day Round: not finished, made again', $cid]);
}
/** The minute job: the daily count (03:00, or when asked) and, when the Round is on, today's campaign of ONE part per run. Never throws. */
function wr7_tick(PDO $pdo, ?int $nowTs = null): ?array
{
    $now = $nowTs ?? time(); $o = [];
    try {
        if ((int)setting_get($pdo, 'wa_r7_tick_at', '0') > $now - 55) return null;
        setting_set($pdo, 'wa_r7_tick_at', (string)$now);
        $cfg = wr7_cfg($pdo);
        // ---- the count: once a day after 03:00, the first time, or when the owner asks (never twice within 30 minutes)
        $cn = json_decode((string)setting_get($pdo, 'wa_r7_counts', ''), true); $cAt = is_array($cn) ? (int)($cn['at'] ?? 0) : 0; $ask = (string)setting_get($pdo, 'wa_r7_count_ask', '') === '1';
        $due = $cAt === 0 || $ask || (date('Y-m-d', $cAt) !== date('Y-m-d', $now) && (int)date('G', $now) >= 3);
        if ($due && $cAt < $now - 1800) {
            $la = function_exists('sys_getloadavg') ? @sys_getloadavg() : null; $busy = is_array($la) && (float)$la[0] > (float)setting_get($pdo, 'wa_r7_load_max', '14');
            if (!$busy && (!function_exists('wa_lock') || wa_lock($pdo, 'r7count', 600))) {
                $t0 = microtime(true); setting_set($pdo, 'wa_r7_count_ask', '0');
                try { $c = wr7_count($pdo, $cfg['src'], $now); $c['sec'] = round(microtime(true) - $t0, 1); setting_set($pdo, 'wa_r7_counts', json_encode($c)); setting_set($pdo, 'wa_r7_err', ''); $o['counted'] = $c['total']; }
                catch (Throwable $e) { setting_set($pdo, 'wa_r7_err', date('Y-m-d H:i') . ' count: ' . mb_substr($e->getMessage(), 0, 200)); $o['count'] = 'error'; }
            } elseif ($busy) $o['count'] = 'server busy';
        }
        // ---- the maker
        if (!$cfg['on']) { $o['off'] = 1; return $o; }
        $held = wr7_held($pdo); if ($held !== '') { $o['held'] = 1; return $o; }
        $h = (int)date('G', $now); if ($h < 8 || $h >= 22) return $o;
        $day = date('Y-m-d', $now); $made = json_decode((string)setting_get($pdo, 'wa_r7_made', ''), true); if (!is_array($made)) $made = [];
        foreach ($cfg['segs'] as $k => $s) {
            if (!$s['on'] || !$s['camps']) continue;
            $m = is_array($made[$k] ?? null) ? $made[$k] : []; $same = (string)($m['d'] ?? '') === $day; $try = $same ? (int)($m['try'] ?? 0) : 0;
            if ($same && in_array((string)($m['st'] ?? ''), ['done', 'empty'], true)) continue;
            if ($same && (string)($m['st'] ?? '') === 'error' && ((int)($m['t'] ?? 0) > $now - 1800 || $try >= 3)) continue;   // an error is tried again after 30 minutes, 3 times a day
            if ($same && (string)($m['st'] ?? '') === 'building' && (int)($m['t'] ?? 0) > $now - 900) continue;                // being made right now by another run
            $startTs = (int)strtotime($day . ' ' . $s['at'] . ':00'); if ($now < $startTs - 900) continue;                      // made 15 minutes before its time
            if (function_exists('wa_lock') && !wa_lock($pdo, 'r7make', 900)) return $o;
            if ($same && (string)($m['st'] ?? '') === 'building') wr7_undo($pdo, (int)($m['cid'] ?? 0));
            if ($same && (string)($m['st'] ?? '') === 'building' && $try >= 2) { $made[$k] = ['d' => $day, 'st' => 'error', 't' => $now, 'try' => 3, 'note' => 'could not be finished twice (the list is too big for one run?)']; setting_set($pdo, 'wa_r7_made', json_encode($made)); continue; }
            $made[$k] = ['d' => $day, 'st' => 'building', 't' => $now, 'try' => $try + 1]; setting_set($pdo, 'wa_r7_made', json_encode($made));
            @ignore_user_abort(true); @set_time_limit(300);
            try { $r = wr7_make($pdo, (string)$k, $s, $cfg, $now, $startTs); }
            catch (Throwable $e) { $r = ['st' => 'error', 'note' => mb_substr($e->getMessage(), 0, 160)]; }
            $made = json_decode((string)setting_get($pdo, 'wa_r7_made', ''), true); if (!is_array($made)) $made = [];
            $made[$k] = ['d' => $day, 't' => time(), 'try' => $try + 1] + $r; setting_set($pdo, 'wa_r7_made', json_encode($made, JSON_UNESCAPED_UNICODE));
            wr7_log_add($pdo, ['d' => $day, 'seg' => (string)$k, 'part' => wr7_part($now), 'at' => date('H:i', time())] + $r);
            if ($r['st'] === 'error' && function_exists('wa_log')) wa_log($pdo, 'campaign', false, '7-Day Round, ' . $k . ': ' . (string)($r['note'] ?? ''));
            setting_set($pdo, 'wa_lock_r7make', '0');   // free the lock: the next part may be made by the next run
            $o['made'] = [$k => $r['st']]; break;   // one part per run
        }
    } catch (Throwable $e) { $o['error'] = mb_substr($e->getMessage(), 0, 160); try { setting_set($pdo, 'wa_r7_err', date('Y-m-d H:i') . ' ' . $o['error']); } catch (Throwable $e2) { } }
    return $o;
}
/** The campaigns this module made since a moment: [id, …] (Sales Live shows their cost apart). */
function wr7_camp_ids(PDO $pdo, string $since): array
{
    try { $q = $pdo->prepare("SELECT id FROM wa_campaigns WHERE created_at >= ? AND name LIKE ?"); $q->execute([$since, '🔄 %']); return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)); }
    catch (Throwable $e) { return []; }
}
/** The report of the campaigns the Round made: one row per campaign with what happened to its messages. */
function wr7_report(PDO $pdo, array $log): array
{
    $ids = array_values(array_unique(array_filter(array_map(function ($x) { return (int)($x['cid'] ?? 0); }, $log)))); $st = []; $cs = [];
    if ($ids) {
        $in = implode(',', $ids);
        try { foreach ($pdo->query("SELECT id, status, name FROM wa_campaigns WHERE id IN ($in)")->fetchAll(PDO::FETCH_ASSOC) as $r) $cs[(int)$r['id']] = $r; } catch (Throwable $e) { }
        try { foreach ($pdo->query("SELECT camp_id, status, COALESCE(last_status, '') AS ls, COUNT(*) AS n FROM wa_camp_items WHERE camp_id IN ($in) GROUP BY camp_id, status, ls")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $c = (int)$r['camp_id']; $n = (int)$r['n']; if (!isset($st[$c])) $st[$c] = ['queued' => 0, 'sent' => 0, 'delivered' => 0, 'read' => 0, 'failed' => 0, 'skipped' => 0];
            $s = (string)$r['status']; $ls = (string)$r['ls'];
            if ($s === 'queued') $st[$c]['queued'] += $n;
            elseif ($s === 'sent') { if ($ls === 'failed') $st[$c]['failed'] += $n; else { $st[$c]['sent'] += $n; if ($ls === 'delivered' || $ls === 'read') $st[$c]['delivered'] += $n; if ($ls === 'read') $st[$c]['read'] += $n; } }
            elseif ($s === 'failed') $st[$c]['failed'] += $n; else $st[$c]['skipped'] += $n;
        } } catch (Throwable $e) { }
    }
    $S = wr7_segs(); $out = [];
    foreach ($log as $x) {
        $c = (int)($x['cid'] ?? 0); $k = (string)($x['seg'] ?? '');
        $out[] = ['d' => (string)($x['d'] ?? ''), 'at' => (string)($x['at'] ?? ''), 'seg' => $k, 'label' => $S[$k][0] ?? $k, 'part' => (int)($x['part'] ?? 0), 'st' => (string)($x['st'] ?? ''), 'note' => (string)($x['note'] ?? ''), 'cid' => $c, 'from' => (int)($x['from'] ?? 0), 'n' => (int)($x['n'] ?? 0),
            'camp' => isset($cs[$c]) ? (string)$cs[$c]['status'] : '', 'nums' => $st[$c] ?? null];
    }
    return $out;
}
function wr7_overview(PDO $pdo): array
{
    $now = time(); $cfg = wr7_cfg($pdo); $cn = json_decode((string)setting_get($pdo, 'wa_r7_counts', ''), true); if (!is_array($cn)) $cn = null;
    $made = json_decode((string)setting_get($pdo, 'wa_r7_made', ''), true); if (!is_array($made)) $made = []; $day = date('Y-m-d', $now);
    $log = json_decode((string)setting_get($pdo, 'wa_r7_log', ''), true); if (!is_array($log)) $log = [];
    $segs = []; foreach (wr7_segs() as $k => $x) { $m = is_array($made[$k] ?? null) && (string)($made[$k]['d'] ?? '') === $day ? $made[$k] : null; $segs[] = ['key' => $k, 'label' => $x[0], 'group' => $x[1], 'kind' => $x[2], 'cfg' => $cfg['segs'][$k], 'count' => $cn['segs'][$k] ?? null, 'today' => $m]; }
    $camps = [];
    try { foreach ($pdo->query("SELECT c.id, c.name, c.status, c.created_at, COALESCE(t.name, '') AS tpl FROM wa_campaigns c LEFT JOIN wa_templates t ON t.id = c.tpl_id WHERE c.name NOT LIKE '🔄 %' AND c.status <> 'cancelled' ORDER BY c.id DESC LIMIT 150")->fetchAll(PDO::FETCH_ASSOC) as $r) $camps[] = ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'status' => (string)$r['status'], 'tpl' => (string)$r['tpl'], 'on' => substr((string)$r['created_at'], 0, 10)]; } catch (Throwable $e) { }
    return ['groups' => wr7_groups(), 'on' => $cfg['on'], 'skip_lineup' => $cfg['skip_lineup'], 'src' => $cfg['src'], 'part' => wr7_part($now), 'day' => date('l', $now), 'held' => wr7_held($pdo), 'segs' => $segs,
        'total' => $cn['total'] ?? null, 'can' => $cn['ok'] ?? null, 'counted_at' => $cn ? date('Y-m-d H:i', (int)$cn['at']) : '', 'count_wait' => (string)setting_get($pdo, 'wa_r7_count_ask', '') === '1',
        'camps' => $camps, 'report' => wr7_report($pdo, array_slice($log, 0, 100)), 'err' => (string)setting_get($pdo, 'wa_r7_err', ''), 'tick_at' => (int)setting_get($pdo, 'wa_r7_tick_at', '0'), 'now' => date('Y-m-d H:i', $now)];
}

}   // function_exists guard

// ------------------------------------------------------------------------------------------------------------------ router
$__wr7 = (string)($action ?? ($_GET['action'] ?? ''));
if (in_array($__wr7, ['wa.r7_get', 'wa.r7_save', 'wa.r7_count'], true)) {
    $isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'; $auth = require_auth();
    if (!function_exists('wa_tables') || !wa_tables($pdo)) json_response(['error' => 'Storage is not available.'], 500);
    if (function_exists('wa_more_tables')) { try { wa_more_tables($pdo); } catch (Throwable $e) { } }
    wa_guard_admin($pdo, $auth);
    if ($__wr7 === 'wa.r7_get') json_response(['ok' => true] + wr7_overview($pdo));
    if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
    $in = json_input();
    if ($__wr7 === 'wa.r7_count') { setting_set($pdo, 'wa_r7_count_ask', '1'); json_response(['ok' => true]); }
    $old = json_decode((string)setting_get($pdo, 'wa_r7_cfg', ''), true); if (!is_array($old)) $old = [];
    $new = ['on' => !empty($in['on']) ? 1 : 0, 'skip_lineup' => array_key_exists('skip_lineup', $in) ? (empty($in['skip_lineup']) ? 0 : 1) : 1, 'src' => (string)($old['src'] ?? 'contacts'), 'segs' => []];
    foreach (wr7_segs() as $k => $x) { $s = is_array($in['segs'][$k] ?? null) ? $in['segs'][$k] : []; $new['segs'][$k] = ['on' => !empty($s['on']) ? 1 : 0, 'camps' => array_values(array_filter(array_map('intval', (array)($s['camps'] ?? [])))), 'at' => (string)($s['at'] ?? '')]; }
    setting_set($pdo, 'wa_r7_cfg', json_encode($new));
    if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, '7-Day Round ' . ($new['on'] ? 'ON' : 'off') . ' - saved by #' . (int)($auth['employee_id'] ?? 0) . '.');
    json_response(['ok' => true] + wr7_overview($pdo));
}
