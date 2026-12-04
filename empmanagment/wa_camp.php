<?php
if (!defined('WA_TIER_MARGIN')) define('WA_TIER_MARGIN', 100.0);   // owner 18 Nov 2026: no 24-hour new-people gate of our own (it was 0.9 of Meta's limit); only the hourly plan number (15,000) holds campaigns back, Meta's own refusals are handled by the spam stop
/**
 * wa_camp.php — follow-ups, campaigns (smart multi-number sender) and reports of the WhatsApp console. Loaded by wa_more.php.
 *
 *   wa.fu_list / wa.fu_save / wa.fu_del / wa.fu_preset     follow-up steps (after 2 h, 24 h, 48 h, 30 d, 60 d … of silence), each sends one approved pre-made message
 *   wa.camp_list / wa.camp_get / wa.camp_preview / wa.camp_save / wa.camp_start / wa.camp_pause / wa.camp_resume / wa.camp_cancel / wa.camp_del / wa.camp_tick
 *   wa.camp_suggest        GET  "Claude suggests" audiences (rule based: tags, orders, when they last wrote) with a customer count each
 *   wa.camp_best_time      GET  at which hours customers write to us (last 30 days) + the best hours
 *   wa.camp_people         GET  {id, f, q, page, per}  who got what: one row per customer with status, reason, tries, exact wording  (+ counts per filter tab)
 *   wa.camp_people_csv     GET  {id, f}  the same list as a CSV file
 *   wa.piece_*             the message pieces library (wa_pieces.php)
 *   wa.reports                                             replies, reply speed per person, numbers, campaigns, cost
 * All of these are Admin / HR only. The engine itself runs from wa.cron (Hostinger cron, every minute).
 *
 * How the smart sender picks a number for each customer:
 *   1. a number that is switched off, not connected, Low quality or without room today is never used;
 *   2. if the customer wrote to number X recently and has not ignored what X sent since, keep X;
 *   3. a number whose last N messages (default 2) the customer ignored is left out for that customer; another number is used;
 *   4. among the rest, the one with the most room left today;   5. a customer who ignored every number is skipped.
 * Room today = our slow ramp-up (250 → 500 → 1,000 … per number, by days since its first template) and Meta's daily limit, which is shared by all numbers.
 *
 * When it sends:  any hour of the day or night — the owner decides (no quiet hours; settings key wa_camp_window = "8-21" can bring them back);  each customer gets the message at their own usual hour
 * (needs 5+ messages from them, else the campaign's default hour, 7 pm) unless the campaign says "everyone at the same time".
 * Retries: a message Meta could not deliver is sent again (same words) 3 hours later, then the next day at the customer's hour — 3 tries in all, 2 for "not on WhatsApp";
 * never for opted-out customers, spam blocks (the campaign pauses) or Meta's marketing limit (skipped). Meta charges only for delivered messages.
 * What goes into the variables: see wa_camp_vars_norm() (sources: name, asked_perfume, last_ordered, city, days_since, next_price = 🤖 his next price from his chat (wa_nprice.php), fixed, piece, coupon) and wa_pieces.php.
 */
if (!function_exists('wa_camp_tick')) {

require_once __DIR__ . '/wa_pieces.php';
require_once __DIR__ . '/wa_dq.php';   // 📅 one queue for all campaigns: shared hourly / daily cap
require_once __DIR__ . '/wa_rec.php';   // 🔁 recover failed messages from another number / an alternative wording   // the message pieces library (also answers wa.piece_* actions)
require_once __DIR__ . '/wa_rec_util.php';   // 💸 Module B: failed marketing → utility follow-up
require_once __DIR__ . '/wa_mix.php';      // marketing + utility mix, one panel for all numbers, families, auto-submit

if (!function_exists('wa_http_multi')) {
    /** Several message sends at once. Each request: ['path' => '/PHONEID/messages', 'json' => [...]]. Returns [[code, json], …] in the same order. Replaceable in tests. */
    function wa_http_multi(array $reqs): array
    {
        $tok = wa_cfg_val('WA_TOKEN'); $mh = curl_multi_init(); $hs = [];
        foreach ($reqs as $i => $r) {
            $ch = curl_init('https://graph.facebook.com/' . wa_graph() . $r['path']);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($r['json'], JSON_UNESCAPED_UNICODE), CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $tok, 'Content-Type: application/json']]);
            curl_multi_add_handle($mh, $ch); $hs[$i] = $ch;
        }
        do { $st = curl_multi_exec($mh, $act); } while ($st === CURLM_CALL_MULTI_PERFORM);
        while ($act && $st === CURLM_OK) { if (curl_multi_select($mh, 1.0) === -1) usleep(100000); do { $st = curl_multi_exec($mh, $act); } while ($st === CURLM_CALL_MULTI_PERFORM); }
        $out = [];
        foreach ($hs as $i => $ch) {
            $raw = curl_multi_getcontent($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $out[$i] = ($raw === null || $raw === '') ? [0, ['error' => ['message' => 'No answer from Meta: ' . curl_error($ch)]]] : [$code, json_decode((string)$raw, true)];
            curl_multi_remove_handle($mh, $ch); curl_close($ch);
        }
        curl_multi_close($mh); return $out;
    }
}

// ---------------------------------------------------------------------------------------------------------------- templates & numbers
/** The template as it can be sent: a row with its approvals. Returns null when it cannot be sent (missing, not approved anywhere, or — unless $media — a photo / video / PDF / location on top).
 *  $media = true: a campaign may use such a template; $libId = the campaign's chosen photo / video / PDF from the media library (it replaces the template's own header file). */
function wa_camp_tpl(PDO $pdo, int $id, bool $media = false, int $libId = 0): ?array
{
    if (!function_exists('wa_tpl_tables') || !wa_tpl_tables($pdo)) return null;
    $t = wa_tpl_row($pdo, $id); if (!$t) return null;
    $hf = strtoupper((string)$t['header_format']);
    if (!in_array($hf, ['', 'TEXT'], true)) {
        if (!$media || !function_exists('wa_tpl_send_components') || !function_exists('wa_tpl_sendable')) return null;   // until the template module can build such a message: as before
        if (in_array($hf, ['IMAGE', 'VIDEO', 'DOCUMENT'], true) && $libId > 0) $t['header_lib_id'] = $libId;
        if (!wa_tpl_sendable($t)) return null;
    }
    $q = $pdo->prepare("SELECT waba_id FROM wa_tpl_waba WHERE tpl_id = ? AND status = 'APPROVED'"); $q->execute([$id]); $t['ok_wabas'] = array_column($q->fetchAll(), 'waba_id');
    $t['nvars'] = count(wa_tpl_vars((string)$t['body'])); return $t['ok_wabas'] ? $t : null;
}
/** Number health WITHOUT asking Meta: the Campaign panel must open fast. The background engine (wa_camp_tick) keeps the answer fresh. Asks Meta only if nothing was ever saved. */
function wa_camp_health(PDO $pdo): array
{
    try { $cache = json_decode((string)setting_get($pdo, 'wa_health', ''), true); } catch (Throwable $e) { $cache = null; }
    $nums = $pdo->query("SELECT * FROM wa_numbers ORDER BY id")->fetchAll(); $out = [];
    if (is_array($cache)) {
        foreach ($nums as $n) {
            $id = (int)$n['id']; $h = $cache[$id] ?? null; if (!is_array($h)) { $out = []; break; }
            $h['label'] = (string)$n['label'] !== '' ? (string)$n['label'] : (($h['verified_name'] ?? '') ?: (($h['display'] ?? '') ?: 'Number ' . $id)); $h['id'] = $id; $out[] = $h;
        }
        if ($out || !$nums) return $out;
    }
    if (!function_exists('wa_health_all') && is_file(__DIR__ . '/wa_console.php')) require_once __DIR__ . '/wa_console.php';   // number health lives in wa_console.php (not loaded on every route)
    return wa_health_all($pdo, false);
}
/** Numbers whose campaign messages of the last hour FAIL too often (40%+ of at least 100 — Meta's per-customer refusals like "not on WhatsApp" or the marketing limit are not counted: they say nothing about the number).
 *  Campaigns leave such a number out while the failures last. Remembered for 60 s. Returns [numberId => failure ratio]. */
function wa_num_fail_flags(PDO $pdo): array
{
    try { $hit = json_decode((string)setting_get($pdo, 'wa_num_fail', ''), true); if (is_array($hit) && (int)($hit['t'] ?? 0) > time() - 60 && is_array($hit['f'] ?? null)) { $o = []; foreach ($hit['f'] as $k => $v) $o[(int)$k] = (float)$v; return $o; } } catch (Throwable $e) { }
    $f = [];
    try {
        $q = $pdo->prepare("SELECT number_id, COUNT(*) AS n, SUM(status = 'failed') AS f FROM wa_messages WHERE dir = 'out' AND who = 'campaign' AND mtype = 'template' AND ts >= ? AND (status <> 'failed' OR err_code NOT IN (131049, 131026, 130472, 131042, 131031)) GROUP BY number_id");
        $q->execute([date('Y-m-d H:i:s', time() - 3600)]);
        foreach ($q->fetchAll() as $r) if ((int)$r['n'] >= 100 && (int)$r['f'] / max(1, (int)$r['n']) >= 0.4) $f[(int)$r['number_id']] = round((int)$r['f'] / (int)$r['n'], 3);
    } catch (Throwable $e) { }
    try { setting_set($pdo, 'wa_num_fail', json_encode(['t' => time(), 'f' => $f])); } catch (Throwable $e) { }
    return $f;
}
/** The numbers that may send this template right now, with the room each has today. */
function wa_camp_ctx(PDO $pdo, array $t, int $switch, array $only = [], int $burst = 0, bool $campaign = false): array
{   // $burst > 0 (⚡ Send fast): our own limits (the hourly speed, the 90% margin, the slow start) are skipped for up to that many people — a number that is off / Low quality / not connected still is not used, and Meta's own limit still decides
    if (!function_exists('wa_health_all') && is_file(__DIR__ . '/wa_console.php')) require_once __DIR__ . '/wa_console.php';   // number health lives in wa_console.php (not loaded on every route)
    $health = wa_health_all($pdo, false); $caps = wa_number_caps($pdo, $health); $nums = []; $only = array_map('intval', $only);
    $skip = []; $st = []; $qm = []; foreach ($health as $h) { $st[(int)$h['id']] = (string)($h['status'] ?? ''); $qm[(int)$h['id']] = (string)($h['quality'] ?? ''); }
    foreach ($pdo->query("SELECT * FROM wa_numbers ORDER BY id")->fetchAll() as $n) {
        $id = (int)$n['id']; $c = $caps[$id] ?? null; $lb = trim((string)($n['label'] ?? '')) !== '' ? trim((string)$n['label']) : (trim((string)($n['display'] ?? '')) !== '' ? trim((string)$n['display']) : '#' . $id);
        if (!empty($n['retired'])) { $skip[] = $lb . ': retired (being closed)'; continue; }   // owner 20 Nov 2026: nothing is sent from a retired number (campaigns, utility follow-ups, recovery)
        if (!empty($n['hold'])) { $skip[] = $lb . ': 🔒 locked (replies only)'; continue; }   // owner 20 Nov 2026
        if (!$c) { $skip[] = $lb . ': no limit information'; continue; }
        $slowN = strpos((string)($c['why'] ?? ''), 'slow start') === 0;   // owner 20 Nov 2026: a NEW number on its slow start (250 / 500 / 1,000 … a day) is limited by it also for ⚡ Send fast / Module B — the burst never lifts it (a new number got 525 messages in its first hours from the fast campaigns)
        if (($burst > 0 && !$slowN) ? (int)$c['cap'] <= 0 : $c['left'] <= 0) { $skip[] = $lb . ': ' . (trim((string)($c['why'] ?? '')) !== '' ? $c['why'] : 'no room (' . number_format((int)$c['used']) . ' of ' . number_format((int)$c['cap']) . ' used in 24h)'); continue; }
        if (!in_array(wa_waba_of($n), $t['ok_wabas'], true)) { $skip[] = $lb . ': message not approved on its WhatsApp account (paused by Meta?)'; continue; }
        if ($burst > 0 && !$slowN) $c['left'] = max((int)$c['left'], $burst);
        if ($only && !in_array($id, $only, true)) { $skip[] = $lb . ': not chosen in this campaign\'s "Send from"'; continue; }                     // the campaign chose its numbers ("Send from")
        if (($st[$id] ?? '') !== '' && $st[$id] !== 'CONNECTED') { $skip[] = $lb . ': not connected at Meta (' . $st[$id] . ')'; continue; }      // pending / not connected at Meta: never used
        $nums[$id] = ['id' => $id, 'q' => (string)($qm[$id] ?? ''), 'phone_id' => (string)$n['phone_id'], 'cap' => $c['cap'], 'used' => $c['used'], 'left' => $c['left']];
        if (!empty($t['by_waba'][wa_waba_of($n)])) $nums[$id]['tm'] = $t['by_waba'][wa_waba_of($n)];   // the version of the message approved on this number's WhatsApp account (the first one, or an alternative)
    }
    if ($campaign && count($nums) > 1) { foreach (wa_num_fail_flags($pdo) as $fid => $ratio) if (isset($nums[$fid]) && count($nums) > 1) unset($nums[$fid]); }   // a number whose messages mostly FAIL is left out for now (campaigns only) — the others take its people; it comes back by itself when its failures drop
    $p = $caps['_port'] ?? ['left' => 0]; $st = 0.05; try { $sv = setting_get($pdo, 'wa_camp_sticky', ''); if ($sv !== '' && is_numeric($sv)) $st = max(0.0, min(1.0, (float)$sv)); } catch (Throwable $e) { }
    $out = ['nums' => $nums, 'skip' => $skip, 'port_left' => $burst > 0 ? max((int)$p['left'], $burst) : (int)$p['left'], 'port' => $p, 'switch' => max(1, $switch), 'sticky' => $st];
    // 🛟 the numbers the campaign chose ("Send from") cannot send at all, but another connected number can (message approved there, quality not Low, room left): use it instead of stalling (setting wa_camp_fallback = 0 turns this off)
    if ($only && !$nums && empty($GLOBALS['__wa_ctx_fb']) && (string)setting_get($pdo, 'wa_camp_fallback', '1') !== '0') {
        $GLOBALS['__wa_ctx_fb'] = 1; try { $o2 = wa_camp_ctx($pdo, $t, $switch, [], $burst, $campaign); } finally { unset($GLOBALS['__wa_ctx_fb']); }
        if (!empty($o2['nums'])) { $o2['fallback'] = array_map('intval', array_keys($o2['nums'])); return $o2; }
    }
    return $out;
}
/** 📈 Campaigns only: each number's room this hour (its own speed minus the campaign people it messaged in the last 60 minutes). Returns [numberId => left] or null (no hourly speed). */
function wa_camp_hour_room(array $port): ?array
{
    if (empty($port['auto']['nums'])) return null; $o = []; foreach ($port['auto']['nums'] as $nid => $n) $o[(int)$nid] = (int)$n['left_hour']; return $o;
}
/** Why there is no room, in plain words with the numbers, and that it carries on by itself. */
function wa_room_why(array $p): string
{
    $max = (int)floor((int)($p['tier'] ?? 0) * WA_TIER_MARGIN); $au = $p['auto'] ?? null;
    if (!empty($p['hour_full']) && $au && $max - (int)($p['used'] ?? 0) > 0)
        return 'Waiting for the next hour: every number used its hourly speed (' . implode(' · ', array_map(fn($n) => $n['label'] . ' ' . number_format($n['used_hour']) . ' of ' . number_format($n['cap']), $au['nums'])) . '). It carries on by itself.';
    $scope = ($p['mode'] ?? 'shared') === 'per_number' ? 'all the numbers together' : 'one pool for all numbers';
    return 'Waiting for room: our safety limit is ' . number_format($max) . ' new people in 24 hours (90% of your Meta limit' . (!empty($p['assumed']) ? ', which Meta did not tell us — 250 assumed' : '') . ', ' . $scope . ') and ' . number_format((int)($p['used'] ?? 0)) . ' got a message already. This is our own safety rule, not a refusal from Meta. It carries on by itself as the 24 hours pass.';
}
/** Which number sends to this customer. Returns [numberId, whyNot]. */
function wa_pick_number(PDO $pdo, array $c, array &$ctx): array
{
    if ($ctx['port_left'] <= 0) return [0, wa_room_why($ctx['port'] ?? [])];
    $el = array_filter($ctx['nums'], fn($n) => $n['left'] > 0);
    $good = array_filter($el, fn($n) => in_array(($n['q'] ?? ''), ['GREEN', 'YELLOW'], true)); if ($good && count($good) < count($el)) $el = $good;   // owner (11 Nov): High AND Medium quality numbers all send together; only a Low / unknown one is left out when a better one has room
    if (!$el) {   // say WHICH limit is used up: this hour's speed per number (the usual case — today's room is much bigger) or today's room
        $hr = array_filter($ctx['nums'], fn($n) => isset($n['hcap']));
        if ($hr) return [0, 'This hour’s speed is used up on all ' . count($hr) . ' numbers (' . number_format(array_sum(array_column($hr, 'hcap'))) . ' an hour in all) — it carries on by itself next hour. Today’s room is not the limit.'];
        if (empty($ctx['nums']) && !empty($ctx['skip'])) return [0, 'No number can send: ' . implode(' · ', $ctx['skip']) . '.'];   // the reason of EACH number, first (the card keeps only the first 200 letters)
        return [0, 'No number has room today' . (!empty($ctx['nums']) ? ' (' . implode(' · ', array_map(fn($n) => 'used ' . number_format($n['used']) . ' of ' . number_format($n['cap']), $ctx['nums'])) . ')' : ' — none of the numbers can send this message: ' . (!empty($ctx['skip']) ? implode(' · ', $ctx['skip']) : '(not connected, switched off for campaigns, or the message is not approved on its WhatsApp account)')) . '. It carries on by itself as room frees up.'];
    }
    $ign = []; $q = $pdo->prepare("SELECT number_id, COUNT(*) AS n FROM wa_messages WHERE phone = ? AND dir = 'out' AND mtype = 'template' AND status <> 'failed' AND ts > ? GROUP BY number_id");   // a message that never arrived cannot have been "ignored"
    $q->execute([$c['phone'], $c['last_in_at'] ?: '1970-01-01 00:00:00']); foreach ($q->fetchAll() as $r) $ign[(int)$r['number_id']] = (int)$r['n'];
    if (!empty($ctx['w'])) {   // the owner's share per number: the number furthest below its share sends next
        $cand = array_filter($el, fn($n) => isset($ctx['w'][$n['id']]) && ($ign[$n['id']] ?? 0) < $ctx['switch']); if (!$cand) $cand = array_filter($el, fn($n) => isset($ctx['w'][$n['id']]));
        if ($cand) { $tw = array_sum(array_intersect_key($ctx['w'], $cand)); $tot = array_sum(array_intersect_key($ctx['wsent'] ?? [], $cand)) + 1; $best = 0; $bd = -INF;
            foreach ($cand as $n) { $d = $ctx['w'][$n['id']] / max(0.0001, $tw) * $tot - ($ctx['wsent'][$n['id']] ?? 0); if ($d > $bd) { $bd = $d; $best = (int)$n['id']; } }
            return [$best, '']; }
    }
    $last = (int)$c['last_number_id'];
    $rt = fn(array $n) => $n['used'] / max(1, $n['cap']); $minR = min(array_map($rt, $el)); $tol = (float)($ctx['sticky'] ?? 0.05);   // "stay on the number they wrote to" is soft: that number may be at most 5% of its day ahead of the freest one, so no number sits idle while another fills up
    if ($last && isset($el[$last]) && $c['last_in_at'] && strtotime((string)$c['last_in_at']) > time() - 30 * 86400 && ($ign[$last] ?? 0) < $ctx['switch']) return [$last, ''];   // they wrote to this one: ALWAYS stay on it while it has room today (owner's rule) — the other number only after they ignored it, or when it is full / Low quality
    $cand = array_filter($el, fn($n) => ($ign[$n['id']] ?? 0) < $ctx['switch']); if (!$cand) return [0, 'ignored every number'];
    // owner 23 Nov 2026: a number with a SMALL daily limit (a new number on its slow start, cap under 10,000) that still has room is filled FIRST - by the used/cap ratio it always looked 'fuller' than the big numbers, so number 11 got almost nothing (341 in a day) while it was GREEN
    uasort($cand, fn($a, $b) => ((int)$a['cap'] < 10000 && (int)$a['left'] > 0 ? 0 : 1) <=> ((int)$b['cap'] < 10000 && (int)$b['left'] > 0 ? 0 : 1) ?: ($a['used'] / max(1, $a['cap'])) <=> ($b['used'] / max(1, $b['cap'])));
    return [(int)reset($cand)['id'], ''];
}
function wa_first_name(string $name): string
{
    $w = preg_split('/\s+/u', trim($name))[0] ?? ''; $w = trim(preg_replace('/[^\p{L}\p{N}\'.\-]/u', '', $w) ?? ''); if (mb_strlen($w) < 2) return 'ji';
    return mb_convert_case(mb_substr($w, 0, 30), MB_CASE_TITLE, 'UTF-8');
}
function wa_tpl_vars_for(array $t, string $name, array $consts): array
{
    $v = [wa_first_name($name)]; foreach (array_values($consts) as $x) $v[] = mb_substr(trim(str_replace(["\n", "\t"], ' ', (string)$x)), 0, 300); return array_slice($v, 0, max(1, $t['nvars']));
}
function wa_tpl_request(array $t, array $num, string $to, array $vars): array
{
    $comp = []; if ($t['nvars']) $comp[] = ['type' => 'body', 'parameters' => array_map(fn($x) => ['type' => 'text', 'text' => $x !== '' ? $x : 'ji'], array_slice($vars, 0, $t['nvars']))];
    if (wa_tpl_vars((string)$t['header_text'])) array_unshift($comp, ['type' => 'header', 'parameters' => [['type' => 'text', 'text' => $vars[0] ?? 'ji']]]);
    $p = ['messaging_product' => 'whatsapp', 'to' => $to, 'type' => 'template', 'template' => ['name' => $t['name'], 'language' => ['code' => $t['language']]]]; if ($comp) $p['template']['components'] = $comp;
    return ['path' => '/' . $num['phone_id'] . '/messages', 'json' => $p];
}
function wa_tpl_shown(array $t, array $vars): string
{
    return trim(($t['header_text'] !== '' ? wa_tpl_render((string)$t['header_text'], [$vars[0] ?? '']) . "\n" : '') . wa_tpl_render((string)$t['body'], $vars) . ($t['footer'] !== '' ? "\n" . $t['footer'] : ''));
}
/** The Meta request for one customer of a campaign. Uses the template module's wa_tpl_send_components() when it exists (photo / video / PDF / location on top, buttons with a value, offer timer);
 *  otherwise — or for a plain text message if that function refuses — the classic wa_tpl_request(). Returns [ok, request|errorText]. */
function wa_camp_request(PDO $pdo, array $t, array $num, string $to, array $vars, array $extra): array
{
    $plain = in_array(strtoupper((string)$t['header_format']), ['', 'TEXT'], true) && empty($t['buttons']);
    if (function_exists('wa_tpl_send_components')) {
        try { $r = wa_tpl_send_components($pdo, $t, $vars, (string)$num['phone_id'], $extra); } catch (Throwable $e) { $r = ['ok' => false, 'error' => $e->getMessage()]; }
        // ok with components = null is VALID: a message with no photo, no variables and a plain quick-reply button needs no extra parts at all.
        // (Before, null was treated as a failure with an empty reason — every person of such a campaign was marked "failed, no reason" without anything reaching Meta.)
        if (is_array($r) && !empty($r['ok'])) {
            $p = ['messaging_product' => 'whatsapp', 'to' => $to, 'type' => 'template', 'template' => ['name' => $t['name'], 'language' => ['code' => $t['language']]]]; if (!empty($r['components']) && is_array($r['components'])) $p['template']['components'] = $r['components'];
            return [true, ['path' => '/' . $num['phone_id'] . '/messages', 'json' => $p]];
        }
        if (!$plain) { $e = trim((string)($r['error'] ?? '')); return [false, 'HRMS could not build the message (not sent to Meta): ' . ($e !== '' ? $e : 'unknown reason — report it')]; }
    }
    return [true, wa_tpl_request($t, $num, $to, $vars)];
}
function wa_diag_row_tpl(PDO $pdo, int $id): ?array { try { $q = $pdo->prepare("SELECT * FROM wa_templates WHERE id = ?"); $q->execute([$id]); $r = $q->fetch(); return $r ?: null; } catch (Throwable $e) { return null; } }
/** Makes sure a customer row exists (a campaign can reach people who never wrote to us). */
function wa_ensure_contact(PDO $pdo, string $key, string $name): array
{
    $c = wa_contact($pdo, $key); if ($c) return $c;
    $pdo->prepare("INSERT INTO wa_contacts (phone, wa_id, name, first_seen, state, status, source) VALUES (?, ?, ?, ?, 'unassigned', 'open', '')")->execute([$key, '91' . $key, mb_substr($name, 0, 120), date('Y-m-d H:i:s')]);
    return wa_contact($pdo, $key);
}
function wa_log_template_msg(PDO $pdo, string $wamid, string $key, int $numId, string $shown, string $who): void
{
    try { $pdo->prepare("INSERT INTO wa_messages (wamid, phone, number_id, dir, mtype, body, status, who, emp_id, ts) VALUES (?, ?, ?, 'out', 'template', ?, 'sent', ?, 0, ?)")->execute([$wamid, $key, $numId, $shown, $who, date('Y-m-d H:i:s')]); } catch (PDOException $e) { }
}
/** 📦 A parcel / order-tracking message (the tmph_cx_* / tmph_cxp_* family, or a utility message about the parcel, courier, tracking or AWB). */
function wa_tpl_is_parcel(array $t): bool
{
    $nm = (string)($t['name'] ?? ''); if (preg_match('/^tmph_cxp?_/i', $nm)) return true;
    return strtoupper((string)($t['category'] ?? '')) === 'UTILITY' && (bool)preg_match('/parcel|track|courier|shipment|awb|dispatch|पार्सल/iu', (string)($t['body'] ?? ''));
}
/** True when the customer has ever ordered: Shopify / WhatsApp-manual orders (wa_cust), website and manual orders (manual_orders), WhatsApp manual orders (wmo_order). Remembered per run. */
function wa_cust_has_order(PDO $pdo, string $phone): bool
{
    static $m = []; $k = substr(preg_replace('/\D+/', '', $phone), -10); if ($k === '') return false; if (isset($m[$k])) return $m[$k]; if (count($m) > 5000) $m = [];
    $one = function (string $sql) use ($pdo, $k) { try { $q = $pdo->prepare($sql); $q->execute([$k]); return (bool)$q->fetchColumn(); } catch (Throwable $e) { return false; } };
    return $m[$k] = $one("SELECT 1 FROM wa_cust WHERE phone = ? AND n > 0 LIMIT 1") || $one("SELECT 1 FROM manual_orders WHERE phone = ? LIMIT 1") || $one("SELECT 1 FROM wmo_order WHERE phone = ? AND status = 'confirmed' LIMIT 1");
}
/** The ML-wise offer message to send on this number: the first of tmph_style_mlwise, ml_wise_v3, ml_wise_v2, ml_wise that Meta approved for the number's account. null = none. */
function wa_mlwise_for(PDO $pdo, array $num): ?array
{
    static $c = []; $w = function_exists('wa_waba_of') ? wa_waba_of($num) : ''; if (array_key_exists($w, $c)) return $c[$w];
    $c[$w] = null; try {
        $q = $pdo->query("SELECT id, name FROM wa_templates WHERE name IN ('tmph_style_mlwise', 'ml_wise_v3', 'ml_wise_v2', 'ml_wise')"); $ids = []; foreach ($q->fetchAll() as $r) $ids[(string)$r['name']] = (int)$r['id'];
        foreach (['tmph_style_mlwise', 'ml_wise_v3', 'ml_wise_v2', 'ml_wise'] as $nm) { if (empty($ids[$nm])) continue; $t = wa_camp_tpl($pdo, $ids[$nm]); if ($t && ($w === '' || in_array($w, (array)($t['ok_wabas'] ?? []), true))) { $c[$w] = $t; break; } }
    } catch (Throwable $e) { }
    return $c[$w];
}
/** One template to one customer (used by follow-ups). Returns [ok, wamid|error, errorCode]. */
function wa_send_tpl_one(PDO $pdo, array $c, array $t, array $num, array $vars, string $who): array
{
    if (!in_array(strtolower((string)($t['category'] ?? 'marketing')), ['utility', 'authentication'], true)) {   // 🚫 the customer said Stop to promotions: no marketing template ever goes (they may still chat)
        $co = (int)($c['camp_optout'] ?? -1); if ($co < 0) { try { $qq = $pdo->prepare("SELECT camp_optout FROM wa_contacts WHERE phone = ?"); $qq->execute([(string)$c['phone']]); $co = (int)$qq->fetchColumn(); } catch (Throwable $e0) { $co = 0; } }
        if ($co === 1) return [false, 'This customer asked to stop promotional messages.', 0];
    }
    if (!in_array($who, ['order', 'test'], true) && wa_quiet_hours(null, $who) && empty($GLOBALS['wa_ru_noquiet'])) return [false, 'No number has room now (quiet hours 03:00-09:00: no automatic message goes).', 0];   // 🌙 universal rule (owner, 21 Nov) - except Module B's utility follow-up (owner 23 Nov: Module B never rests; $GLOBALS['wa_ru_noquiet'] is set only while its own tick runs)
    /* owner 25 Nov 2026: "not a single dull message may go": automatic follow-ups (Cold, Lineup, After-Order, Module B / C, rescue) are refused when the wording is basic customer care / has no hook; campaign messages (Module A, chosen by the owner) only when they use the customer-care phrases. Order messages (who = order: thank-you, tracking) and the staff's own messages are never touched. Switch off: wa_block_dull = 0. */
    if (in_array($who, ['followup', 'recover', 'campaign'], true) && (string)setting_get($pdo, 'wa_block_dull', '1') !== '0') {
        try { if (!function_exists('wa_rs_dull') && is_file(__DIR__ . '/wa_restyle.php')) require_once __DIR__ . '/wa_restyle.php'; if (function_exists('wa_rs_dull')) { $__b = (string)($t['body'] ?? ''); $__dl = $who === 'campaign' ? (function_exists('wa_style_dull') && wa_style_dull($__b) !== '') : wa_rs_dull($__b); if ($__dl) return [false, 'Dull message blocked (owner, 25 Nov 2026): it is not sent.', 0]; } } catch (Throwable $e1) { }
    }
    if (in_array($who, ['bot', 'auto', 'flow', 'followup', 'recover', 'campaign'], true) && function_exists('wa_bot_paused') && ($__bp = wa_bot_paused($pdo, (string)$c['phone']))) return [false, 'Bot messages are paused for this customer until ' . date('g:i a', strtotime($__bp)) . '.', 0];   // ⏸ stopped by the salesperson
    if (in_array($who, ['flow', 'followup'], true) && function_exists('wa_auto_muted') && wa_auto_muted($pdo, (string)$c['phone'])) return [false, 'Order completed — automatic messages are off until tomorrow night.', 0];
    // 📦 owner (27 Nov 2026): a PARCEL / TRACKING message ("Aapka parcel kahan pahonch gaya?") goes only to a customer who has ORDERED. To anybody else an automatic module (Lineup, Cold, After-Order,
    //    Module B / C, the rescue) sends the ML-WISE OFFER instead (tmph_style_mlwise, else ml_wise_v3 / v2 / ml_wise: marketing, approved on this number); none approved here = nothing goes. Switch off: wa_noorder_mlwise = 0.
    if (in_array($who, ['followup', 'recover'], true) && wa_tpl_is_parcel($t) && (string)setting_get($pdo, 'wa_noorder_mlwise', '1') !== '0' && !wa_cust_has_order($pdo, (string)$c['phone'])) {
        $alt = wa_mlwise_for($pdo, $num); if (!$alt) return [false, 'Parcel / tracking message not sent: this customer has no order, and no ML-wise offer message is approved on this number.', 0];
        $co = (int)($c['camp_optout'] ?? -1); if ($co < 0) { try { $qq = $pdo->prepare("SELECT camp_optout FROM wa_contacts WHERE phone = ?"); $qq->execute([(string)$c['phone']]); $co = (int)$qq->fetchColumn(); } catch (Throwable $e0) { $co = 0; } }
        if ($co === 1) return [false, 'Parcel / tracking message not sent: no order, and the customer asked to stop promotional messages (the ML-wise offer is promotional).', 0];
        $fn = trim((string)preg_split('/\s+/u', trim((string)($c['name'] ?? '')))[0]); $fn = mb_strlen($fn) > 1 ? mb_convert_case($fn, MB_CASE_TITLE) : 'ji';
        $t = $alt; $vars = (int)($alt['nvars'] ?? 0) > 0 ? [$fn] : [];
    }
    $to = (string)($c['wa_id'] ?: '91' . $c['phone']);
    if (!in_array(strtoupper((string)($t['header_format'] ?? '')), ['', 'TEXT'], true)) {   // a photo / video / PDF on top needs its own parts
        [$okR, $rq] = wa_camp_request($pdo, $t, $num, $to, $vars, []); if (!$okR) return [false, (string)$rq, 0]; $req = $rq;
    } else $req = wa_tpl_request($t, $num, $to, $vars);
    [$code, $d] = wa_api('POST', $req['path'], $req['json']); $wamid = (string)($d['messages'][0]['id'] ?? '');
    if ($code < 200 || $code >= 300 || $wamid === '') {
        $ec = (int)($d['error']['code'] ?? 0);
        if ($ec === 131042 && empty($GLOBALS['wa_tpl_one_retry'])) {   // this number's WhatsApp account has a payment problem: mark it (every sender then skips it for 3 hours) and answer THIS customer from another number that can send the same message
            try { setting_set($pdo, 'wa_payblock_' . (int)$num['id'], date('Y-m-d H:i:s')); } catch (Throwable $e9) { }
            $GLOBALS['wa_tpl_one_retry'] = 1;
            try { $ctx9 = wa_camp_ctx($pdo, $t, 99); $ctx9['port_left'] = max(1, (int)$ctx9['port_left']); unset($ctx9['nums'][(int)$num['id']]); if ($ctx9['nums']) { [$nid9] = wa_pick_number($pdo, $c, $ctx9); if ($nid9 && isset($ctx9['nums'][$nid9])) { $r9 = wa_send_tpl_one($pdo, $c, $t, $ctx9['nums'][$nid9], $vars, $who); $GLOBALS['wa_tpl_one_retry'] = 0; if ($r9[0]) return $r9; } } } catch (Throwable $e9) { }
            $GLOBALS['wa_tpl_one_retry'] = 0;
        }
        return [false, wa_err($d), $ec];
    }
    $hfm = strtoupper((string)($t['header_format'] ?? '')); $mk = ['IMAGE' => '🖼 Photo on top', 'VIDEO' => '🎥 Video on top', 'DOCUMENT' => '📄 PDF on top'][$hfm] ?? '';   // the chat shows text only: say that the photo / video / PDF went with it
    wa_log_template_msg($pdo, $wamid, (string)$c['phone'], (int)$num['id'], ($mk !== '' ? '[' . $mk . ']' . "\n" : '') . wa_tpl_shown($t, $vars), $who); return [true, $wamid, 0];
}

// ---------------------------------------------------------------------------------------------------------------- follow-ups
/** Customers whose last message is older than a step's time, who got an answer from us, did not write again and did not order since: one template each. */
function wa_fu_scan(PDO $pdo): array
{
    if (function_exists('fu_mode') && fu_mode($pdo) !== 'off') return ['sent' => 0, 'skipped' => 0, 'note' => 'the new follow-up plans are on'];   // one follow-up engine at a time
    $rules = $pdo->query("SELECT * FROM wa_fu_rules WHERE active = 1 AND tpl_id > 0 ORDER BY after_min DESC")->fetchAll(); if (!$rules) return ['sent' => 0, 'skipped' => 0];
    $use = []; foreach ($rules as $r) { $t = wa_camp_tpl($pdo, (int)$r['tpl_id']); if ($t && $t['nvars'] <= 1) $use[] = ['r' => $r, 't' => $t]; } if (!$use) return ['sent' => 0, 'skipped' => 0];
    $minMin = min(array_map(fn($u) => (int)$u['r']['after_min'], $use)); $now = time(); $sent = 0; $skipped = 0; $om = wa_order_map($pdo);
    $st = $pdo->prepare("SELECT * FROM wa_contacts WHERE status = 'open' AND optout = 0 AND last_in_at IS NOT NULL AND last_out_at IS NOT NULL AND last_out_at >= last_in_at AND last_in_at <= ? AND last_in_at >= ? ORDER BY last_in_at DESC LIMIT 500");
    $st->execute([date('Y-m-d H:i:s', $now - $minMin * 60), date('Y-m-d H:i:s', $now - 130 * 86400)]);
    $done = $pdo->prepare("SELECT rule_id FROM wa_fu_log WHERE phone = ? AND in_at = ?"); $log = $pdo->prepare("INSERT INTO wa_fu_log (phone, rule_id, in_at, sent_at, status) VALUES (?, ?, ?, ?, ?)");
    $cfg = wa_team_cfg($pdo); $ctxs = [];
    foreach ($st->fetchAll() as $c) {
        if ($sent >= 40) break;
        $sil = ($now - strtotime((string)$c['last_in_at'])) / 60; $dn = []; $done->execute([$c['phone'], $c['last_in_at']]); foreach ($done->fetchAll() as $x) $dn[(int)$x['rule_id']] = true;
        $due = array_values(array_filter($use, fn($u) => $sil >= (int)$u['r']['after_min'] && empty($dn[(int)$u['r']['id']]) && ($u['r']['tag'] === '' || $u['r']['tag'] === $c['tag'])));
        if (!$due) continue;
        $o = $om[(string)$c['phone']] ?? null;
        if ($o && $o['last'] && strtotime($o['last']) > strtotime((string)$c['last_in_at'])) { foreach ($due as $u) $log->execute([$c['phone'], $u['r']['id'], $c['last_in_at'], date('Y-m-d H:i:s'), 'skipped']); $skipped++; continue; }   // already ordered
        $pick = $due[0]; foreach (array_slice($due, 1) as $u) $log->execute([$c['phone'], $u['r']['id'], $c['last_in_at'], date('Y-m-d H:i:s'), 'skipped']);   // a later step is due: the earlier ones are not sent late
        $tid = (int)$pick['t']['id']; if (!isset($ctxs[$tid])) $ctxs[$tid] = wa_camp_ctx($pdo, $pick['t'], 2);
        [$nid, $why] = wa_pick_number($pdo, $c, $ctxs[$tid]);
        if ($nid === 0) { if ($why === 'ignored every number') { $log->execute([$c['phone'], $pick['r']['id'], $c['last_in_at'], date('Y-m-d H:i:s'), 'skipped']); $skipped++; } continue; }   // no room now → try again at the next scan
        $num = $ctxs[$tid]['nums'][$nid]; $vars = wa_tpl_vars_for($pick['t'], (string)$c['name'], []);
        [$ok, $res, $ec] = wa_send_tpl_one($pdo, $c, $pick['t'], $num, $vars, 'followup');
        if ($ok) { $ctxs[$tid]['nums'][$nid]['left']--; $ctxs[$tid]['nums'][$nid]['used']++; $ctxs[$tid]['port_left']--; $log->execute([$c['phone'], $pick['r']['id'], $c['last_in_at'], date('Y-m-d H:i:s'), 'sent']); $sent++; }
        else { $log->execute([$c['phone'], $pick['r']['id'], $c['last_in_at'], date('Y-m-d H:i:s'), 'failed']); wa_log($pdo, 'followup', false, $c['phone'] . ' · ' . $res); if (in_array($ec, [131042, 131048, 132000, 132001, 132005, 132007, 132012, 132015, 132016], true)) break; }
    }
    return ['sent' => $sent, 'skipped' => $skipped];
}

// ---------------------------------------------------------------------------------------------------------------- campaigns: time rules
/** 🌙 UNIVERSAL QUIET HOURS (owner, 21 Nov): NO automatic message (campaign, marketing, follow-up, Lineup, recovery, drip) goes between 03:00 and 09:00 IST; follow-ups may run until 03:00. Replies to a customer who wrote, and order messages, are not touched. */
if (!function_exists('wa_quiet_hours')) { function wa_quiet_hours($ts = null, $who = ''): bool { $h = (int)date('G', $ts === null ? time() : (int)$ts); $end = 9;   /* owner 3 Dec 2026: "so that the load does not come at 9": the automatic follow-ups (60-Day Follow-up, After-Order, their rescue) start at 08:00; Cold, the campaigns (Module A) and their rescue stay at 09:00 - the morning pile of the night no longer starts together with them. Back to 9: setting wa_quiet_end_h = 9. */
    if (!in_array($who, ['campaign', 'recover'], true)) { static $e = null; if ($e === null) { $e = 8; try { global $pdo; if ($pdo instanceof PDO && function_exists('setting_get')) $e = max(6, min(9, (int)setting_get($pdo, 'wa_quiet_end_h', '8'))); } catch (Throwable $x) { $e = 8; } } $end = $e; }
    return $h >= 3 && $h < $end; } }
/** "Now" for the campaign engine (the real clock; a test may define WA_CAMP_NOW). */
function wa_camp_now(): int { return defined('WA_CAMP_NOW') ? (int)WA_CAMP_NOW : time(); }
/** The hours in which campaigns may send: [first hour, hour when it stops] — default 0 → 24: any hour, the owner sends whenever they want. Setting wa_camp_window = "8-21" would bring quiet hours back. */
function wa_camp_window(PDO $pdo): array
{
    // no time-slot restriction at all (owner, 12 Nov): campaigns may send at any hour of the day or night, so a scheduled 7 am campaign is never held back. The old wa_camp_window setting is ignored.
    return [0, 24];
}
function wa_camp_in_window(PDO $pdo, int $ts): bool { [$o, $c] = wa_camp_window($pdo); $h = (int)date('G', $ts); return $h >= $o && $h < $c && !wa_quiet_hours($ts, 'campaign'); }   // + the universal quiet hours 03:00-09:00
/**
 * 🔁 Owner 22 Nov 2026: "when Meta pauses a message for low quality (132015) do not wait for me: switch to another approved version and carry on, no permission needed".
 * A campaign that Meta stopped with 132015 (note holds the code) gets the next approved sibling of its message family (marketing versions first, newest first, then the
 * approved utility versions of that family) and runs again with the people still waiting. The old message is remembered as bad for 3 days (wa_camp_tpl_bad) so
 * no campaign swaps back to it. At most every 2 minutes; switch off: wa_camp_auto_swap = 0. Returns how many campaigns were switched.
 */
function wa_camp_swap_paused(PDO $pdo): int
{
    if ((string)setting_get($pdo, 'wa_camp_auto_swap', '1') === '0') return 0;
    if ((int)setting_get($pdo, 'wa_camp_swap_at', '0') > time() - 120) return 0; setting_set($pdo, 'wa_camp_swap_at', (string)time());
    $n = 0; $now = time();
    try {
        $rows = $pdo->query("SELECT id, tpl_id, media_lib_id, note FROM wa_campaigns WHERE status = 'paused' AND (note LIKE '%132015%' OR note LIKE '%paused due to low quality%' OR note LIKE 'Fill the text for%') ORDER BY id LIMIT 20")->fetchAll(); if (!$rows) return 0;   /* 'Fill the text for {{2}}': the message has a second blank nobody filled - the campaign cannot send; it carries on with another approved one-blank message too (owner 22 Nov: maximum delivery, no permission needed) */
        $bad = json_decode((string)setting_get($pdo, 'wa_camp_tpl_bad', ''), true); $bad = is_array($bad) ? array_filter($bad, fn($u) => (int)$u > $now) : [];
        foreach ($rows as $c) {
            $cur = (int)$c['tpl_id']; $bad[$cur] = $now + 3 * 86400;
            $tr = $pdo->prepare("SELECT id, family_id FROM wa_templates WHERE id = ?"); $tr->execute([$cur]); $t0 = $tr->fetch(); $root = $t0 ? (int)($t0['family_id'] ?: $t0['id']) : 0;
            $q = $pdo->prepare("SELECT id, name, category FROM wa_templates WHERE ((id = ? OR family_id = ?) AND ? > 0) AND id <> ? ORDER BY (category = 'MARKETING') DESC, version DESC, id DESC LIMIT 60"); $q->execute([$root, $root, $root, $cur]); $cands = $q->fetchAll();
            if (stripos((string)$c['note'], 'Fill the text for') === 0) { $fb = (int)setting_get($pdo, 'wa_camp_fallback_tpl', '396'); if ($fb > 0 && $fb !== $cur) { $fq = $pdo->prepare("SELECT id, name, category FROM wa_templates WHERE id = ?"); $fq->execute([$fb]); if ($fr = $fq->fetch()) $cands[] = $fr; } }   /* nobody to take the words of: the family's approved message, else the owner's approved fallback (perfume_sirf_400_v2) */
            foreach ($cands as $cand) {
                $cid = (int)$cand['id']; if (isset($bad[$cid])) continue;
                $t = wa_camp_tpl($pdo, $cid, true, (int)$c['media_lib_id']); if (!$t || (int)($t['nvars'] ?? 0) > 1) continue;
                $pdo->prepare("UPDATE wa_campaigns SET tpl_id = ?, status = 'running', note = '' WHERE id = ? AND status = 'paused'")->execute([$cid, (int)$c['id']]); $n++;
                wa_log($pdo, 'campaign', true, 'Campaign #' . (int)$c['id'] . ': Meta paused its message (132015); it now carries on with ' . (string)$cand['name'] . ' (' . (string)$cand['category'] . ', approved)');
                break;
            }
        }
        setting_set($pdo, 'wa_camp_tpl_bad', json_encode((object)$bad));
    } catch (Throwable $e) { }
    return $n;
}
/** The next moment inside the sending window (the same time when it is already inside). */
function wa_camp_clamp(PDO $pdo, int $ts): int
{
    if (wa_quiet_hours($ts, 'campaign')) return mktime(9, 0, 0, (int)date('n', $ts), (int)date('j', $ts), (int)date('Y', $ts));   // 03:00-09:00: the same morning at 09:00
    [$o, $c] = wa_camp_window($pdo); $h = (int)date('G', $ts); if ($h >= $o && $h < $c) return $ts;
    return $h < $o ? mktime($o, 0, 0, (int)date('n', $ts), (int)date('j', $ts), (int)date('Y', $ts)) : mktime($o, 0, 0, (int)date('n', $ts), (int)date('j', $ts) + 1, (int)date('Y', $ts));
}
/** The next time $hour o'clock comes at or after $base — a few minutes past the hour (spread by phone number so thousands of people do not all go out in one second), inside the window. */
function wa_camp_send_at(PDO $pdo, int $base, int $hour, string $phone): int
{
    [$o, $c] = wa_camp_window($pdo); $hour = max($o, min($c - 1, $hour)); $min = abs((int)crc32($phone)) % 50;
    $t = mktime($hour, $min, 0, (int)date('n', $base), (int)date('j', $base), (int)date('Y', $base));
    return $t < $base ? mktime($hour, $min, 0, (int)date('n', $base), (int)date('j', $base) + 1, (int)date('Y', $base)) : $t;
}
/** The usual hour at which each customer writes to us: phone → 0..23. Only customers with 5 or more messages in the last 180 days. */
function wa_camp_user_hours(PDO $pdo, array $phones): array
{
    $per = []; $from = date('Y-m-d H:i:s', wa_camp_now() - 180 * 86400);
    foreach (array_chunk(array_values(array_unique($phones)), 400) as $ch) {
        $q = $pdo->prepare("SELECT phone, HOUR(ts) AS h, COUNT(*) AS n FROM wa_messages WHERE dir = 'in' AND ts >= ? AND phone IN (" . wa_in($ch) . ") GROUP BY phone, HOUR(ts)"); $q->execute(array_merge([$from], $ch));
        foreach ($q->fetchAll() as $r) $per[(string)$r['phone']][(int)$r['h']] = (int)$r['n'];
    }
    $out = []; foreach ($per as $ph => $hs) { if (array_sum($hs) < 5) continue; arsort($hs); $max = max($hs); $best = array_keys(array_filter($hs, fn($n) => $n === $max)); sort($best); $out[$ph] = (int)$best[0]; }
    return $out;
}
/** How pushy a campaign is: days before the same customer may get another campaign message, and the speed multiplier. */
function wa_camp_push(string $p): array
{
    return ['careful' => ['freq' => 5, 'mult' => 1], 'normal' => ['freq' => 3, 'mult' => 1], 'aggressive' => ['freq' => 2, 'mult' => 2], 'very' => ['freq' => 1, 'mult' => 3]][$p] ?? ['freq' => 3, 'mult' => 1];
}

// ---------------------------------------------------------------------------------------------------------------- campaigns: what goes into the variables
function wa_camp_srcs(): array { return ['name', 'asked_perfume', 'last_ordered', 'city', 'days_since', 'next_price', 'fixed', 'piece', 'coupon']; }
function wa_camp_spec($x): array
{
    $x = is_array($x) ? $x : ['src' => 'fixed', 'val' => (string)$x]; $src = in_array((string)($x['src'] ?? ''), wa_camp_srcs(), true) ? (string)$x['src'] : 'fixed';
    $val = (string)($x['val'] ?? ''); $val = $src === 'coupon' ? trim(mb_substr(str_replace("\r", '', $val), 0, 1500)) : wa_camp_clean_var($val, 300);
    $slot = (string)($x['slot'] ?? ''); if ($src === 'piece' && !isset(wa_piece_slots()[$slot])) $slot = ''; if ($src !== 'piece') $slot = '';
    return ['src' => $src, 'val' => $val, 'slot' => $slot];
}
/** The variable settings of a campaign as exactly one setting per variable {{1}} … {{n}}. New format: a list of {src, val, slot}. Old campaigns stored only plain texts for {{2}}, {{3}} … ({{1}} was always the first name). */
function wa_camp_vars_norm($vars, int $n): array
{
    $vars = is_array($vars) ? array_values($vars) : []; $new = false; foreach ($vars as $x) if (is_array($x)) $new = true; $out = [];
    if (!$new) { $out[] = ['src' => 'name', 'val' => '', 'slot' => '']; foreach ($vars as $x) $out[] = wa_camp_spec((string)$x); }
    else foreach ($vars as $x) $out[] = wa_camp_spec($x);
    while (count($out) < $n) $out[] = ['src' => count($out) === 0 ? 'name' : 'fixed', 'val' => '', 'slot' => ''];
    return array_slice($out, 0, max(0, $n));
}
/** '' when every variable is filled properly, else a plain sentence for the owner. */
function wa_camp_vars_check(PDO $pdo, array $specs): string
{
    foreach ($specs as $i => $s) {
        $k = '{{' . ($i + 1) . '}}';
        if ($s['src'] === 'fixed' && $s['val'] === '') return 'Fill the text for ' . $k . '.';
        if ($s['src'] === 'coupon' && $s['val'] === '') return 'Type the coupon code for ' . $k . '.';
        if ($s['src'] === 'piece') {
            if ($s['slot'] === '') return 'Choose which kind of line ' . $k . ' takes from your message pieces.';
            if (empty(wa_piece_all($pdo)[$s['slot']])) return 'You chose a line from “' . wa_piece_slots()[$s['slot']] . '” for ' . $k . ', but no line of that kind is switched on. Open “Message pieces”, add lines and switch them on.';
        }
    }
    return '';
}
/** What the customer is, for choosing a fitting piece: buyer · new · lapsed (a customer can be two). */
function wa_camp_classes(PDO $pdo, array $ct): array
{
    $c = []; $now = wa_camp_now(); $om = null; try { $om = wa_order_map($pdo)[(string)$ct['phone']] ?? null; } catch (Throwable $e) { }
    $buyer = $om && (int)$om['n'] > 0; if ($buyer) $c[] = 'buyer'; $in = !empty($ct['last_in_at']) ? (int)strtotime((string)$ct['last_in_at']) : 0;
    if (!$buyer && ($in === 0 || empty($ct['first_seen']) || strtotime((string)$ct['first_seen']) > $now - 14 * 86400)) $c[] = 'new';
    if ($in === 0 || $in < $now - 30 * 86400) $c[] = 'lapsed';
    return $c;
}
/** The variables for ONE customer. $used collects which pieces were picked (for the use counter). Returns a list of n clean texts (never empty, no new lines, ≤ 300 letters). */
function wa_camp_resolve_vars(PDO $pdo, int $n, array $specs, array $ct, string $itemName, int $itemId, array &$used): array
{
    $out = []; $classes = null; $phone = (string)$ct['phone'];
    for ($i = 0; $i < $n; $i++) {
        $s = $specs[$i] ?? ['src' => $i === 0 ? 'name' : 'fixed', 'val' => '', 'slot' => '']; $fb = (string)$s['val']; $v = '';
        switch ($s['src']) {
            case 'name': $v = wa_first_name($itemName !== '' ? $itemName : (string)$ct['name']); break;
            case 'asked_perfume': try { $v = wa_camp_lazy('wa_prod_last_asked', 'wa_prod.php') ? (string)wa_prod_last_asked($pdo, $phone) : ''; } catch (Throwable $e) { $v = ''; } $v = wa_camp_clean_var($v) !== '' ? $v : ($fb !== '' ? $fb : 'Best Sellers'); break;
            case 'last_ordered': try { $v = wa_camp_lazy('wa_prod_last_ordered', 'wa_prod.php') ? (string)wa_prod_last_ordered($pdo, $phone) : ''; } catch (Throwable $e) { $v = ''; } $v = wa_camp_clean_var($v) !== '' ? $v : ($fb !== '' ? $fb : 'your favourite perfume'); break;
            case 'city': $v = isset($ct['city']) ? (string)$ct['city'] : ''; $v = wa_camp_clean_var($v) !== '' ? $v : ($fb !== '' ? $fb : 'your city'); break;
            case 'days_since': $in = !empty($ct['last_in_at']) ? (int)strtotime((string)$ct['last_in_at']) : 0; $v = $in > 0 ? (string)max(1, (int)floor((wa_camp_now() - $in) / 86400)) : ($fb !== '' ? $fb : 'a few'); break;
            case 'next_price': try { $v = wa_camp_lazy('wnp_text', 'wa_nprice.php') ? (string)wnp_text($pdo, $phone) : ''; } catch (Throwable $e) { $v = ''; } $v = wa_camp_clean_var($v) !== '' ? $v : ($fb !== '' ? $fb : 'special combo price'); break;   // 🤖 his next price from his chat (wa_nprice.php)
            case 'coupon': $list = array_values(array_filter(array_map('trim', preg_split('/[\r\n,;]+/', $fb) ?: []), fn($x) => $x !== '')); $v = $list ? $list[$itemId > 0 ? $itemId % count($list) : random_int(0, count($list) - 1)] : ''; break;
            case 'piece': if ($classes === null) $classes = wa_camp_classes($pdo, $ct); $p = wa_piece_pick($pdo, (string)$s['slot'], $classes); if ($p) { $v = $p['text']; $used[$p['id']] = ($used[$p['id']] ?? 0) + 1; } break;
            default: $v = $fb;
        }
        $v = wa_camp_clean_var($v, 300); $out[] = $v !== '' ? $v : ($s['src'] === 'name' ? 'ji' : '-');
    }
    return $out;
}

// ---------------------------------------------------------------------------------------------------------------- campaigns
/** 🏷 The customer list a campaign was made for: a pattern name (Shopify customer, bot customer, …) + the dates they come from. The campaign names itself from them; every pattern ever used is remembered for the dropdown. */
function wa_aud_name(string $type, ?string $from, ?string $to): string
{
    $f = fn($d) => $d ? date('j M', strtotime($d)) : ''; $y = $to ?: $from; $r = $from && $to && $from !== $to ? $f($from) . '–' . $f($to) : $f($from ?: $to);
    return trim(($type !== '' ? $type : 'Customers') . ($r !== '' ? ' · ' . $r : '') . ($y ? ' ' . date('Y', strtotime($y)) : ''));
}
function wa_aud_key(string $t): string { $t = mb_strtolower(trim($t)); $t = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $t); $w = array_filter(explode(' ', $t), 'strlen'); $w = array_map(fn($x) => strlen($x) > 3 ? rtrim($x, 's') : $x, $w); sort($w); return implode(' ', $w); }   // capitals, spacing, plural and word order do not make a new type
function wa_aud_slug(string $t): string { $s = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $t) ?: $t)), '_'); return 'seg_' . mb_substr($s !== '' ? $s : substr(md5($t), 0, 8), 0, 34); }
/** Every customer type: the ones typed in campaigns + the tags already on your chats. Each: ['name', 'n' (people), 'kind' => 'type' | 'tag']. */
function wa_aud_list(PDO $pdo): array
{
    $l = json_decode((string)setting_get($pdo, 'wa_aud_patterns', '[]'), true); $l = is_array($l) ? $l : []; $out = []; $seen = [];
    $add = function (string $n, string $kind, int $cnt) use (&$out, &$seen) { $k = wa_aud_key($n); if ($k === '' || isset($seen[$k])) return; $seen[$k] = 1; $out[] = ['name' => $n, 'n' => $cnt, 'kind' => $kind]; };
    try { foreach ($pdo->query("SELECT aud_type, COUNT(*) c FROM wa_campaigns WHERE aud_type <> '' GROUP BY aud_type")->fetchAll() as $r) $cnt[mb_strtolower($r['aud_type'])] = (int)$r['c']; } catch (Throwable $e) { }
    foreach ($l as $n) $add((string)$n, 'type', 0);
    try { foreach ($pdo->query("SELECT aud_type FROM wa_campaigns WHERE aud_type <> '' ORDER BY id DESC LIMIT 200")->fetchAll(PDO::FETCH_COLUMN) as $n) $add((string)$n, 'type', 0); } catch (Throwable $e) { }
    try { foreach ($pdo->query("SELECT name, n FROM wa_csegs WHERE kind IN ('live', 'fixed') ORDER BY n DESC LIMIT 40")->fetchAll() as $r) $add((string)$r['name'], 'segment', (int)$r['n']); } catch (Throwable $e) { }   // saved customer lists (live ones refill every hour)
    $tg = wa_cpc_get($pdo, 'aud_tags1');   // counting every tag over all chats is heavy: remembered for an hour
    if (!$tg || $tg['age'] > 3600) { $rows = []; try { foreach ($pdo->query("SELECT /*+ MAX_EXECUTION_TIME(8000) */ tag, COUNT(*) c FROM wa_tagidx WHERE tag NOT LIKE 'camp\\_%' GROUP BY tag ORDER BY c DESC LIMIT 60")->fetchAll() as $r) $rows[] = [(string)$r['tag'], (int)$r['c']]; wa_cpc_put($pdo, 'aud_tags1', $rows); } catch (Throwable $e) { $rows = $tg ? $tg['v'] : []; } } else $rows = $tg['v'];
    foreach ($rows as [$tn0, $tc0]) $add(str_replace('_', ' ', $tn0), 'tag', $tc0);
    return array_slice($out, 0, 120);
}
function wa_aud_remember(PDO $pdo, string $t): void
{
    $l = json_decode((string)setting_get($pdo, 'wa_aud_patterns', '[]'), true); $l = is_array($l) ? $l : []; $k = wa_aud_key($t);
    $l = array_values(array_filter($l, fn($x) => wa_aud_key((string)$x) !== $k)); array_unshift($l, $t); setting_set($pdo, 'wa_aud_patterns', json_encode(array_slice($l, 0, 80), JSON_UNESCAPED_UNICODE));
}
/** The same type already exists under another spelling? → its saved name (so the list never gets duplicates). */
function wa_aud_canon(PDO $pdo, string $t): string { $k = wa_aud_key($t); foreach (wa_aud_list($pdo) as $x) if (wa_aud_key($x['name']) === $k) return $x['name']; return $t; }
function wa_camp_row(PDO $pdo, int $id): ?array
{
    $q = $pdo->prepare("SELECT * FROM wa_campaigns WHERE id = ?"); $q->execute([$id]); $r = $q->fetch(); if (!$r) return null;
    $r['audience'] = json_decode((string)$r['audience'], true) ?: []; $r['vars'] = json_decode((string)$r['vars'], true) ?: []; $r['extra'] = json_decode((string)($r['extra'] ?? ''), true) ?: []; return $r;
}
function wa_paste_phones(string $text): array
{
    $o = []; foreach (preg_split('/\r?\n/', $text) as $line) { if (preg_match_all('/\+?\d[\d\s\-()]{8,}\d/', $line, $m)) foreach ($m[0] as $ph) { $k = function_exists('wa_imp_phone') ? wa_imp_phone($ph) : wa_key($ph); if ($k !== '' && wa_valid_phone($k)) $o[$k] = true; } }
    return array_keys($o);
}
/** Some modules are loaded after this file (wa_more.php loads them in order): fetch one when its function is needed and not there yet. */
function wa_camp_lazy(string $fn, string $file): bool
{
    if (function_exists($fn)) return true; $p = __DIR__ . '/' . $file;
    if (is_file($p)) { try { require_once $p; } catch (Throwable $e) { } }
    return function_exists($fn);
}
/** The filters that wa_aud_apply (a typed list) does not know: several tags (any of), last wrote X–Y days ago, ordered since they wrote. */
function wa_camp_extra_filter(array $rows, array $f): array
{
    $gts = array_values(array_filter(array_map('strval', is_array($f['gtags'] ?? null) ? $f['gtags'] : []), fn($x) => $x !== '')); $wf = $f['wrote_from'] ?? ''; $wt = $f['wrote_to'] ?? ''; $os = (string)($f['ords'] ?? ''); $now = time(); $out = [];
    foreach ($rows as $r) {
        $in = !empty($r['last_in_at']) ? (int)strtotime((string)$r['last_in_at']) : 0;
        if ($gts && wa_camp_lazy('wag_row_tags', 'wa_growth.php') && !array_intersect($gts, wag_row_tags($r))) continue;
        if (is_numeric($wf) && !($in > 0 && $in <= $now - (int)$wf * 86400)) continue;
        if (is_numeric($wt) && !($in > 0 && $in > $now - ((int)$wt + 1) * 86400)) continue;
        if ($os === 'no' && !($in > 0 && (empty($r['last_order']) || strtotime((string)$r['last_order']) < strtotime(date('Y-m-d', $in))))) continue;
        if ($os === 'yes' && !($in > 0 && !empty($r['last_order']) && strtotime((string)$r['last_order']) >= strtotime(date('Y-m-d', $in)))) continue;
        $out[] = $r;
    }
    return $out;
}
/** The people a campaign would message: [rowsToSend, stats]. Opted-out customers and anyone messaged by a campaign in the last N days are left out. */
/** How many campaign (template) messages each customer got in the last $days days: [phone => n]. */
function wa_camp_msg_counts(PDO $pdo, array $phones, int $days): array
{
    $o = []; $since = date('Y-m-d H:i:s', time() - max(1, $days) * 86400);
    foreach (array_chunk(array_values(array_unique(array_map('strval', $phones))), 800) as $ch) {
        try { $q = $pdo->prepare("SELECT phone, COUNT(*) AS n FROM wa_messages WHERE dir = 'out' AND mtype = 'template' AND who = 'campaign' AND status <> 'failed' AND ts >= ? AND phone IN (" . implode(',', array_fill(0, count($ch), '?')) . ") GROUP BY phone"); $q->execute(array_merge([$since], $ch)); foreach ($q->fetchAll() as $r) $o[(string)$r['phone']] = (int)$r['n']; } catch (Throwable $e) { }
    }
    return $o;
}
/** 🛟 The mark of a campaign row that is not sent as marketing but handed to the utility rescue (wa_arescue.php), which sends the person a utility message instead. */
function wa_held_util_err(int $code): string
{
    return 'To utility: ' . ($code === 131050 ? 'he stopped marketing messages (131050)' : ($code === 130472 ? 'in Meta\'s marketing test (130472)' : ($code === 131049 ? 'held by Meta for marketing (131049)' : 'this message is not approved on the sending numbers'))) . ' - a utility message goes instead';
}
function wa_camp_audience(PDO $pdo, array $aud, int $freq, bool $fast = false): array
{
    $freq = isset($aud['gap_days']) && $aud['gap_days'] !== '' ? max(0, (int)$aud['gap_days']) : max(0, (int)setting_get($pdo, 'wa_camp_gap_days', '3'));   // the campaign's own "days between campaigns" (the Planner sends 0 = everybody in the file) wins over the setting   // no "already got a campaign lately" rule: the owner sends to whoever they pick (setting wa_camp_gap_days > 0 would bring it back)
    $src = in_array($aud['src'] ?? '', ['contacts', 'all', 'paste'], true) ? $aud['src'] : 'contacts';
    $f = (array)($aud['f'] ?? []); if (!empty($f['gtag']) && empty($f['gtags'])) { $f['gtags'] = [(string)$f['gtag']]; unset($f['gtag']); }   // old campaigns had one tag
    $cfBad = false;
    if (is_array($aud['cf'] ?? null) && $aud['cf'] && !function_exists('wcs_clean') && is_file(__DIR__ . '/wa_cust.php')) { $action = ''; try { require_once __DIR__ . '/wa_cust.php'; } catch (Throwable $e) { } }   // needs $pdo in scope; $action '' = its router stays quiet
    if (is_array($aud['cf'] ?? null) && $aud['cf'] && !function_exists('wcs_clean')) $cfBad = true;   // never fall back to "everyone" when the filters cannot be read
    if (is_array($aud['cf'] ?? null) && function_exists('wcs_clean')) {   // wa_cust.php is loaded AFTER this file (wa_more.php) — loaded above when needed; before this fix the panel's date / tags were ignored = everybody   // the Customers-style filter panel of the "Who" step (date range, tags in / out, ranges) — on top of a Claude group or an older campaign's filters
        $cf = wcs_clean($aud['cf']); if (!empty($cf['gtags']) && !empty($f['gtags'])) { $cf['gtags_b'] = $cf['gtags']; unset($cf['gtags']); } $f = array_merge($f, $cf);
    }
    if (($f['st'] ?? '') === 'optout') unset($f['st']);   // "Opted out" is not a campaign audience (they are always left out below); an old saved choice means everyone
    if ($src === 'paste') { $ph = wa_paste_phones((string)($aud['paste'] ?? '')); $matchedIt = $ph ? wa_camp_extra_filter(wa_aud_apply(array_values(wa_aud_rows($pdo, 'paste', $ph)), $f), $f) : []; }   // an empty list is an empty audience (never "everybody")
    elseif ($cfBad) $matchedIt = [];
    else $matchedIt = wa_aud_each($pdo, $src, $f);   // one SQL query, streamed 2,000 at a time
    // ➕ "also add my pasted / Excel numbers": the contacts that match the filters PLUS the pasted numbers, every phone once (the contact's own row wins); the overlap is counted for the screen
    $plusN = 0; $plusOver = 0; $plusNew = 0;
    if ($src !== 'paste' && !empty($aud['plus_paste']) && trim((string)($aud['paste'] ?? '')) !== '' && !$cfBad) {
        $pp = wa_paste_phones((string)$aud['paste']); $plusN = count($pp);
        if ($pp) { $prow = array_values(wa_aud_rows($pdo, 'paste', $pp)); $base = $matchedIt; $matchedIt = (function () use ($base, $prow, &$plusOver, &$plusNew) { $seen = []; foreach ($base as $r) { $seen[(string)$r['phone']] = 1; yield $r; } foreach ($prow as $r) { if (isset($seen[(string)$r['phone']])) { $plusOver++; continue; } $seen[(string)$r['phone']] = 1; $plusNew++; yield $r; } })(); }
    }
    $st = ['matched' => 0, 'optout' => 0, 'recent' => 0, 'invalid' => 0, 'send' => 0];
    // ⚡ $fast = the screen's preview of "how many people": the list of people who already got a campaign message lately is remembered 45 s (the same for every preview while the owner changes the filters). Starting a campaign never uses it: it counts fresh.
    $__rd = function () use ($pdo, $freq) { $q = $pdo->prepare("SELECT DISTINCT phone FROM wa_messages WHERE dir = 'out' AND mtype = 'template' AND who = 'campaign' AND status <> 'failed' AND ts >= ?"); $q->execute([date('Y-m-d H:i:s', wa_camp_now() - max(0, $freq) * 86400)]); return array_map('strval', $q->fetchAll(PDO::FETCH_COLUMN)); };
    $recent = []; foreach (($fast && $freq > 0 ? hrms_memo('camp_recent_' . $freq, 45, $__rd) : $__rd()) as $ph9) $recent[(string)$ph9] = true;
    // 🚫 "never send the same message twice": people who already got this SAME message in an earlier campaign (it left our side and Meta did not fail it) are left out. On unless the owner switches it off (audience.skip_got = 0).
    $talkDays = array_key_exists('skip_talking', $aud) ? (int)$aud['skip_talking'] : 3; $talkSince = $talkDays > 0 ? date('Y-m-d H:i:s', wa_camp_now() - min(30, $talkDays) * 86400) : '';   // 💬 on by default: 3 days; skip_talking = 0 switches it off
    $got = []; $gotTpl = (int)($aud['got_tpl'] ?? 0);
    if ($gotTpl > 0 && (!array_key_exists('skip_got', $aud) || !empty($aud['skip_got']))) {
        try {
            $ids = $pdo->prepare("SELECT id FROM wa_campaigns WHERE tpl_id = ? AND id <> ? AND status IN ('running', 'done', 'paused', 'scheduled') AND created_at >= ?"); $ids->execute([$gotTpl, (int)($aud['got_cid'] ?? 0), date('Y-m-d H:i:s', time() - 200 * 86400)]); $ids = array_map('intval', $ids->fetchAll(PDO::FETCH_COLUMN));
            if ($ids) { $gq = $pdo->query("SELECT DISTINCT phone FROM wa_camp_items WHERE camp_id IN (" . implode(',', $ids) . ") AND status = 'sent'"); foreach ($gq->fetchAll(PDO::FETCH_COLUMN) as $ph) $got[(string)$ph] = true; }
        } catch (Throwable $e) { $got = []; }
    }
    [$unCond, $unPar] = (array_key_exists('skip_unreach', $aud) && empty($aud['skip_unreach'])) ? ['', []] : wa_unreach_cond($pdo); $unreach = [];
    if ($unCond !== '') { try { $uq = $pdo->prepare("SELECT phone, code FROM wa_unreach WHERE $unCond"); $uq->execute($unPar); foreach ($uq->fetchAll(PDO::FETCH_NUM) as $u0) $unreach[(string)$u0[0]] = (int)$u0[1]; } catch (Throwable $e) { $unreach = []; } }
    // 🛟 owner 4 Dec 2026 ("marketing fails -> utility, that is our rule"): who is left out ONLY because Meta holds marketing to him (131049 / 131050 / 130472) is listed for the caller ($aud['held_list']), who gives him a utility message instead
    $wantHeld = !empty($aud['held_list']); $held = []; $mktOnly = [131049 => 1, 131050 => 1, 130472 => 1];
    $send = [];
    foreach ($matchedIt as $r) {
        $st['matched']++;
        if ($got && isset($got[(string)$r['phone']])) { $st['got'] = ($st['got'] ?? 0) + 1; continue; }
        if ($unreach && isset($unreach[(string)$r['phone']])) { $st['unreach'] = ($st['unreach'] ?? 0) + 1; if ($wantHeld && isset($mktOnly[$unreach[(string)$r['phone']]]) && wa_valid_phone($r['phone']) && empty($r['optout']) && empty($r['camp_optout'])) $held[] = ['phone' => (string)$r['phone'], 'name' => (string)($r['name'] ?? ''), 'code' => (int)$unreach[(string)$r['phone']]]; continue; }
        if ($talkSince !== '' && !empty($r['last_in_at']) && (string)$r['last_in_at'] >= $talkSince) { $st['talking'] = ($st['talking'] ?? 0) + 1; continue; }   // they are talking to us right now (wrote in the last days): the team answers them, no campaign on top
        if (!wa_valid_phone($r['phone'])) { $st['invalid']++; continue; } if ($r['optout'] || !empty($r['camp_optout'])) { $st['optout']++; continue; } if ($freq > 0 && isset($recent[$r['phone']])) { $st['recent']++; continue; } $send[] = ['phone' => $r['phone'], 'name' => $r['name']];   // only what sending needs — keeps memory small for big audiences
    }
    // 📬 "leave out customers who already got N+ campaign messages in the last D days" (the owner's switch in the campaign screen): Meta holds back people who get many marketing messages
    $xf = is_array($aud['xf'] ?? null) ? $aud['xf'] : null;
    if ($xf && (int)($xf['min'] ?? 0) > 0 && $send) {
        $xd = max(1, min(60, (int)($xf['days'] ?? 7))); $xm = max(1, min(50, (int)$xf['min'])); $cnt = wa_camp_msg_counts($pdo, array_column($send, 'phone'), $xd); $keep = []; $st['freq'] = 0;
        foreach ($send as $r) { if (($cnt[(string)$r['phone']] ?? 0) >= $xm) { $st['freq']++; continue; } $keep[] = $r; } $send = $keep;
    }
    if ($plusN) { $st['paste_n'] = $plusN; $st['paste_overlap'] = $plusOver; $st['paste_new'] = $plusNew; }
    if ($wantHeld) $st['held_list'] = $held;
    $st['send'] = count($send); return [$send, $st];
}
function wa_camp_counts(PDO $pdo, int $id): array
{
    $o = ['queued' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0, 'sending' => 0, 'retry' => 0];
    $q = $pdo->prepare("SELECT status, COUNT(*) AS n FROM wa_camp_items WHERE camp_id = ? GROUP BY status"); $q->execute([$id]); foreach ($q->fetchAll() as $r) $o[(string)$r['status']] = (int)$r['n'];
    // Meta accepted the message and told us LATER that it failed ("accepted then failed", e.g. the payment problem 131042 on the number): it is a FAILED message, not a sent one — it must not count in Sent
    try { $afN = (int)hrms_memo('camp_af:' . $id, 60, function () use ($pdo, $id) { $fq = $pdo->prepare("SELECT COUNT(*) FROM wa_camp_items i LEFT JOIN wa_messages m ON m.wamid = i.wamid AND i.wamid <> '' WHERE i.camp_id = ? AND i.status = 'sent' AND (i.last_status = 'failed' OR m.status = 'failed')"); $fq->execute([$id]); return (int)$fq->fetchColumn(); });   // ⚡ joins every sent message of the campaign; the Campaigns list asked for it for 24 campaigns every few seconds: kept for 60 s
        $af = min($afN, (int)$o['sent']); $o['sent'] -= $af; $o['failed'] += $af; $o['accepted_failed'] = $af; } catch (Throwable $e) { }
    $o['total'] = array_sum(array_filter($o, fn($k) => $k !== 'accepted_failed', ARRAY_FILTER_USE_KEY));
    $o['skip_top'] = []; if ((int)$o['skipped'] > 0) { try { $sq2 = $pdo->prepare("SELECT err_code, SUBSTRING(err, 1, 110) AS e, COUNT(*) AS n FROM wa_camp_items WHERE camp_id = ? AND status = 'skipped' GROUP BY err_code, SUBSTRING(err, 1, 110) ORDER BY n DESC LIMIT 6"); $sq2->execute([$id]); foreach ($sq2->fetchAll() as $r2) { $tx = trim((string)$r2['e']); $o['skip_top'][] = ['code' => (int)$r2['err_code'], 'text' => $tx, 'n' => (int)$r2['n'], 'rel' => $tx !== '' && !in_array((int)$r2['err_code'], [131049, 131048, 131026], true) && $tx !== 'Opted out' && strpos($tx, 'Ignored the messages of every number') !== 0 && strpos($tx, 'Just completed an order') !== 0 && strpos($tx, 'Not on WhatsApp') !== 0 && strpos($tx, 'Held by Meta') !== 0 && strpos($tx, 'Campaign stopped') !== 0]; } } catch (Throwable $e2) { } }   // ⏭ why people were skipped (the commonest reasons)
    $o['fail_top'] = []; if ((int)$o['failed'] > 0) { try { $fq2 = $pdo->prepare("SELECT err_code, SUBSTRING(err, 1, 90) AS e, COUNT(*) AS n FROM wa_camp_items WHERE camp_id = ? AND status = 'failed' GROUP BY err_code, SUBSTRING(err, 1, 90) ORDER BY n DESC LIMIT 2"); $fq2->execute([$id]); foreach ($fq2->fetchAll() as $r2) $o['fail_top'][] = ['code' => (int)$r2['err_code'], 'text' => (string)$r2['e'], 'n' => (int)$r2['n']]; } catch (Throwable $e2) { } }   // the two commonest reasons a message failed, so the card says WHY at a glance
    // 🛑 held by Meta (131049: the customer got too many marketing messages from businesses — Meta's decision, not charged): part of "skipped", shown on its own
    $o['held'] = 0; $o['held_r'] = 0; try { $q = $pdo->prepare("SELECT status, COUNT(*) AS n FROM wa_camp_items WHERE camp_id = ? AND status IN ('skipped', 'retry') AND err_code = 131049 GROUP BY status"); $q->execute([$id]); foreach ($q->fetchAll() as $r) { $o['held'] += (int)$r['n']; if ($r['status'] === 'retry') $o['held_r'] = (int)$r['n']; } } catch (Throwable $e) { }
    return $o;
}
function wa_camp_delivery(PDO $pdo, int $id): array
{
    // ⚡ Database query 1 of the Server load list (5.4% of database work): delivered / read came from a JOIN of every item of the campaign with wa_messages. Every receipt also writes the campaign item's own last_status
    // (wa_webhook_status / wa_status_apply update both in the same step), so the same counts come from the campaign's own rows with no join: on the live data 6 of 8 newest campaigns gave identical numbers, the other two
    // differed by 4 and 1 receipts still in flight, and it took 37 ms instead of 148 ms. A campaign whose items carry no last_status at all (very old ones) is still counted the old way.
    $o = ['delivered' => 0, 'read' => 0]; $q = $pdo->prepare("SELECT last_status AS s, COUNT(*) AS n FROM wa_camp_items WHERE camp_id = ? AND wamid != '' GROUP BY last_status"); $q->execute([$id]); $__rows = $q->fetchAll(); $__tot = 0; foreach ($__rows as $r) $__tot += (int)$r['n'];
    $__known = 0; foreach ($__rows as $r) if (in_array((string)$r['s'], ['sent', 'delivered', 'read', 'failed'], true)) $__known += (int)$r['n'];
    if ($__tot > 0 && $__known * 2 < $__tot) { $q = $pdo->prepare("SELECT m.status AS s, COUNT(*) AS n FROM wa_camp_items i JOIN wa_messages m ON m.wamid = i.wamid WHERE i.camp_id = ? AND i.wamid != '' GROUP BY m.status"); $q->execute([$id]); $__rows = $q->fetchAll(); }   // old campaign: last_status was not kept then
    foreach ($__rows as $r) { if ($r['s'] === 'delivered') $o['delivered'] += (int)$r['n']; if ($r['s'] === 'read') { $o['delivered'] += (int)$r['n']; $o['read'] += (int)$r['n']; } }
    // 💬 replied: customers who wrote back within 2 days of their campaign message (the same rule as the report card)
    $o['replied'] = 0; try { $q = $pdo->prepare("SELECT COUNT(DISTINCT i.phone) FROM wa_camp_items i JOIN wa_messages m ON m.phone = i.phone AND m.dir = 'in' AND m.ts > i.sent_at AND m.ts <= DATE_ADD(i.sent_at, INTERVAL 2 DAY) WHERE i.camp_id = ? AND i.status = 'sent' AND NOT EXISTS (SELECT 1 FROM wa_ctags gba WHERE gba.phone = i.phone AND gba.tag = 'business_autoreply')"); $q->execute([$id]); $o['replied'] = (int)$q->fetchColumn(); } catch (Throwable $e) { }
    return $o;
}
function wa_camp_public(PDO $pdo, array $c, bool $deep = false, ?array $cfg = null): array
{
    // ⚡ The list of 40 campaigns used to run ~5 heavy queries per campaign (counts, delivery, the "replied" join on wa_messages) on every open and every 20 s: the Campaigns page sat on "Loading…".
    // The numbers are now remembered per campaign for a short time (15 s while it is sending, 10 min once it is finished/draft); the 🔄 Refresh button and wa.camp_get (deep) always read them fresh.
    // ⚡ 19 Nov, 20:37: the live sample of the database showed these per-campaign numbers running in about a quarter of all samples, and MySQL at 200% CPU: for a campaign that is sending, the DELIVERED / READ
    // count joins every item of the campaign with wa_messages and the REPLIED count joins them with every incoming message, again for each running campaign and each open Campaigns page, every 15 s,
    // and each remembered copy was a write to the settings table (which makes the whole server re-read it). Now: the cheap counts (queued / sent / failed ...) are kept 15 s as before, the heavy delivery numbers 90 s
    // while it is sending, and the copy lives in a small file instead of the settings table. 🔄 Refresh and the single-campaign view (deep) still read everything fresh.
    $cid = (int)$c['id']; $cn = null; $d = null; $live = in_array((string)$c['status'], ['running', 'scheduled', 'paused'], true); $now = time(); $cnT = 0; $dT = 0;
    $cf = rtrim(sys_get_temp_dir(), '/') . '/hrms_cpc_' . substr(md5(__DIR__), 0, 6) . '_' . $cid . '.json';
    if (!$deep && empty($GLOBALS['__wa_camp_fresh'])) {
        try {
            $hit = json_decode((string)@file_get_contents($cf), true);
            if (is_array($hit) && ($hit['st'] ?? '') === (string)$c['status'] && is_array($hit['cn'] ?? null) && is_array($hit['d'] ?? null)) {
                $ttl = $live ? 15 : (!empty($c['finished_at']) && strtotime((string)$c['finished_at']) < $now - 172800 ? 7200 : 600); $ttlD = $live ? 90 : $ttl;
                $t0 = (int)($hit['t'] ?? 0); $d0 = (int)($hit['dt'] ?? $t0);
                if ($t0 > $now - $ttl) { $cn = $hit['cn']; $cnT = $t0; }
                if ($d0 > $now - $ttlD) { $d = $hit['d']; $dT = $d0; }
            }
        } catch (Throwable $e) { }
    }
    if ($cn === null || $d === null) {
        if ($cn === null) { $cn = wa_camp_counts($pdo, $cid); $cnT = $now; }
        if ($d === null) { $d = wa_camp_delivery($pdo, $cid); $dT = $now; }
        if (!$deep) { try { $tmp = $cf . '.' . getmypid(); if (@file_put_contents($tmp, json_encode(['t' => $cnT, 'dt' => $dT, 'st' => (string)$c['status'], 'cn' => $cn, 'd' => $d])) !== false) { @chmod($tmp, 0600); @rename($tmp, $cf); } } catch (Throwable $e) { } }
    }
    $t = null; $lib = null;
    if ((int)$c['tpl_id']) { try { $t = wa_tpl_row($pdo, (int)$c['tpl_id']); } catch (Throwable $e) { } }
    if ((int)($c['media_lib_id'] ?? 0) && function_exists('wa_lib_row')) { try { $lib = wa_lib_row($pdo, (int)$c['media_lib_id']); } catch (Throwable $e) { } }
    $o = ['id' => (int)$c['id'], 'name' => $c['name'], 'status' => $c['status'], 'tpl_id' => (int)$c['tpl_id'], 'tpl_name' => $t ? $t['name'] : '', 'tpl_body' => $t ? $t['body'] : '', 'tpl_category' => $t ? $t['category'] : '', 'counts' => $cn + $d, 'rate' => (int)$c['rate'],
        'win_end' => $c['win_end'], 'start_at' => $c['start_at'], 'created_at' => $c['created_at'], 'started_at' => $c['started_at'], 'finished_at' => $c['finished_at'], 'note' => $c['note'], 'freq_days' => (int)$c['freq_days'], 'switch_after' => (int)$c['switch_after'],
        'audience' => $c['audience'], 'vars' => $c['vars'], 'media_lib_id' => (int)($c['media_lib_id'] ?? 0), 'media_folder' => (string)($c['media_folder'] ?? ''), 'aud_type' => (string)($c['aud_type'] ?? ''), 'aud_from' => (string)($c['aud_from'] ?? ''), 'aud_to' => (string)($c['aud_to'] ?? ''), 'media_title' => $lib ? (string)$lib['title'] : '', 'media_kind' => $lib ? (string)$lib['kind'] : '',
        'push' => (string)($c['push'] ?? 'normal'), 'retry' => (int)($c['retry'] ?? 1) === 1, 'own_hour' => (int)($c['own_hour'] ?? 0) === 1, 'def_hour' => (int)($c['def_hour'] ?? 19), 'extra' => $c['extra'] ?? []];
    // ⚡ the list does not carry a pasted list of phone numbers for a campaign that can no longer be edited (only a draft or a paused campaign can): it was up to hundreds of KB per campaign in every answer
    if (!$deep && !in_array((string)$c['status'], ['draft', 'paused'], true) && is_array($o['audience'] ?? null) && !empty($o['audience']['paste'])) { $o['audience']['paste_n'] = substr_count((string)$o['audience']['paste'], "\n") + 1; $o['audience']['paste'] = ''; }
    try { $o['mix'] = wa_mix_report($pdo, $c, $cfg ?? ['rate_marketing' => 0, 'rate_utility' => 0], false); } catch (Throwable $e) { $o['mix'] = ['on' => false, 'u_status' => 'none']; }   // light: the twin and its state; the numbers and variant counts come with wa.camp_get
    if ($deep) {
        $q = $pdo->prepare("SELECT err, COUNT(*) AS n FROM wa_camp_items WHERE camp_id = ? AND err != '' AND status IN ('failed', 'skipped', 'retry') GROUP BY err ORDER BY n DESC LIMIT 6"); $q->execute([(int)$c['id']]); $o['errors'] = $q->fetchAll();
        $q = $pdo->prepare("SELECT i.number_id, COUNT(*) AS n FROM wa_camp_items i LEFT JOIN wa_messages m ON m.wamid = i.wamid AND i.wamid <> '' WHERE i.camp_id = ? AND i.status = 'sent' AND COALESCE(i.last_status, '') <> 'failed' AND COALESCE(m.status, '') <> 'failed' GROUP BY i.number_id"); $q->execute([(int)$c['id']]); $nm = [];
        foreach ($pdo->query("SELECT id, label, display FROM wa_numbers")->fetchAll() as $n) $nm[(int)$n['id']] = $n['label'] !== '' ? $n['label'] : $n['display'];
        $o['by_number'] = array_map(fn($r) => ['number' => $nm[(int)$r['number_id']] ?? ('Number ' . $r['number_id']), 'sent' => (int)$r['n']], $q->fetchAll());
    }
    return $o;
}
function wa_camp_pause(PDO $pdo, int $id, string $why): void { $pdo->prepare("UPDATE wa_campaigns SET status = 'paused', note = ? WHERE id = ?")->execute([mb_substr($why, 0, 200), $id]); wa_log($pdo, 'campaign', false, '#' . $id . ' paused: ' . $why); }

/** 🧮 Campaigns whose CURRENT message is a UTILITY template have their own limit (owner, 19 Nov 2026, 15:20): at most 700 messages in any rolling hour (wa_ucat_hour), spread evenly (at most 130% of a sixth of that in any 10 minutes), counted over all campaigns together;
 *  campaigns on MARKETING templates keep the marketing speed (wa_dq_*). Module B (utility follow-ups) has its own limit. The sends are kept as a small list [[unix, n], ...] in setting wa_ucat_log. Returns how many may still be sent now. */
function wa_cat_util_room(PDO $pdo, int $now): int
{
    try { if ((int)setting_get($pdo, 'wa_dq_hold_until', '0') > $now) return 0;   /* marketing hold (131048) running: utility-template campaigns stop too (owner, 19 Nov 2026, 16:15) */
        if ((int)setting_get($pdo, 'wa_ucat_pause_until', '0') > $now) return 0;   /* owner 20 Nov 2026: too many failures at 700 -> utility campaigns rest for 3 hours */
        wa_ucat_auto_step($pdo, $now);
        $cap = max(10, min(100000, (int)setting_get($pdo, 'wa_ucat_hour', '700'))); $L = json_decode((string)setting_get($pdo, 'wa_ucat_log', ''), true); $L = is_array($L) ? $L : []; $u60 = 0; $u10 = 0;
        foreach ($L as $r) { $t = (int)($r[0] ?? 0); $n = (int)($r[1] ?? 0); if ($t >= $now - 3600) $u60 += $n; if ($t >= $now - 600) $u10 += $n; }
        return max(0, min($cap - $u60, (int)ceil($cap / 6 * 1.3) - $u10)); } catch (Throwable $e) { return 0; }
}
/** 📶 owner 20 Nov 2026 (06:30): the campaign utility limit moves by itself, one look an hour: 700 -> 800 -> 900 an hour while the failures stay at 5% or less; more than 5% failed at 800 / 900 -> back to 700; more than 5% failed at 700 -> utility campaigns rest 3 hours
 *  (wa_ucat_pause_until), then start again at 700. The look judges utility-template campaign messages sent 15 to 75 minutes ago (their receipts are in), at least 100 of them. */
function wa_ucat_auto_step(PDO $pdo, int $now): void
{
    try { if ((string)setting_get($pdo, 'wa_ucat_auto', '1') !== '1') return;
        $at = (int)setting_get($pdo, 'wa_ucat_step_at', '0'); if ($at === 0) { setting_set($pdo, 'wa_ucat_step_at', (string)$now); return; }
        if ($now - $at < 1800 || (int)setting_get($pdo, 'wa_ucat_chk', '0') > $now - 300) return; setting_set($pdo, 'wa_ucat_chk', (string)$now);
        $q = $pdo->prepare("SELECT COUNT(*) AS n, SUM(i.status = 'failed' OR m.status = 'failed') AS f FROM wa_camp_items i JOIN wa_templates t ON t.id = i.tpl_used AND t.category = 'UTILITY' LEFT JOIN wa_messages m ON m.wamid = i.wamid AND i.wamid <> '' WHERE i.tpl_used > 0 AND i.sent_at >= ? AND i.sent_at <= ?");
        $q->execute([date('Y-m-d H:i:s', $now - 4500), date('Y-m-d H:i:s', $now - 900)]); $r = $q->fetch(); $n = (int)($r['n'] ?? 0); $f = (int)($r['f'] ?? 0); if ($n < 100) return;
        $cur = (int)setting_get($pdo, 'wa_ucat_hour', '700'); $bad = $f / $n > 0.05;
        if ($bad && $cur > 700) { setting_set($pdo, 'wa_ucat_hour', '700'); setting_set($pdo, 'wa_ucat_step_at', (string)$now); if (function_exists('wa_log')) wa_log($pdo, 'campaign', false, 'Utility campaigns: ' . $f . ' of ' . $n . ' failed -> the limit goes back from ' . $cur . ' to 700 an hour'); }
        elseif ($bad) { $u = $now + 3 * 3600; setting_set($pdo, 'wa_ucat_pause_until', (string)$u); setting_set($pdo, 'wa_ucat_step_at', (string)$u); if (function_exists('wa_log')) wa_log($pdo, 'campaign', false, 'Utility campaigns: ' . $f . ' of ' . $n . ' failed at 700 an hour -> they rest for 3 hours, then start again at 700'); }
        else { $mx = max(700, min(5000, (int)setting_get($pdo, 'wa_ucat_max', '1500'))); /* owner 21 Nov 2026 (18:10 IST): from 700 the limit goes up one step of 100 every HALF hour while delivery is good, up to the 1,500 roof (setting wa_ucat_max) */ if ($cur < $mx) { setting_set($pdo, 'wa_ucat_hour', (string)min($mx, $cur + 100)); if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, 'Utility campaigns run well (' . $f . ' of ' . $n . ' failed): the limit ' . $cur . ' -> ' . min($mx, $cur + 100) . ' an hour'); } setting_set($pdo, 'wa_ucat_step_at', (string)$now); }
    } catch (Throwable $e) { }
}
function wa_cat_util_note(PDO $pdo, int $now, int $n): void
{
    if ($n <= 0) return;
    try { $L = json_decode((string)setting_get($pdo, 'wa_ucat_log', ''), true); $L = is_array($L) ? $L : []; $L = array_values(array_filter($L, fn($r) => (int)($r[0] ?? 0) >= $now - 3600)); $L[] = [$now, $n]; setting_set($pdo, 'wa_ucat_log', json_encode($L)); } catch (Throwable $e) { }
}
/** 🔀 Campaigns that run on a plain pool message (the utility "open" reminders and their Meta-relabelled marketing twins) do not stay on ONE message (owner, 19 Nov 2026, 15:00): every 20 minutes each such running campaign moves to the next message of ALL the suitable ones
 *  (name-only, no claims, approved on every number that can send), campaigns start at different places of the list, so no single message carries everything and one that Meta pauses or moves is left out by itself. Only campaigns whose CURRENT message is a pool message are touched, never an owner's own marketing message.
 *  Checked every 5 minutes. Returns how many campaigns were moved. Switch off: wa_widen_tpl = 0. */
function wa_camp_widen_tpl(PDO $pdo): int
{
    try {
        if ((string)setting_get($pdo, 'wa_widen_tpl', '1') === '0') return 0;
        if (!function_exists('wa_util_pool_usable') && is_file(__DIR__ . '/wa_util.php')) { try { require_once __DIR__ . '/wa_util.php'; } catch (Throwable $e) { } }
        if (!function_exists('wa_util_pool_usable')) return 0;
        $now = time(); if ((int)setting_get($pdo, 'wa_widen_at', '0') > $now - 300) return 0; setting_set($pdo, 'wa_widen_at', (string)$now);
        $all = []; foreach (wa_util_pool_usable($pdo) as $t) { if (($t['pool_kind'] ?? '') === 'open' && (int)($t['nvars'] ?? 0) <= 1 && empty($t['claims'])) $all[(int)$t['id']] = $t; }
        if (function_exists('wa_util_pool_fallback')) { foreach (wa_util_pool_fallback($pdo) as $t) { if ((int)($t['nvars'] ?? 0) <= 1 && empty($t['claims']) && !isset($all[(int)$t['id']])) $all[(int)$t['id']] = $t; } }
        if (!$all) return 0; $bn = 0; foreach ($all as $t) $bn = max($bn, count((array)($t['ok_wabas'] ?? []))); if ($bn <= 0) return 0;
        $cand = []; foreach ($all as $id => $t) { if (count((array)($t['ok_wabas'] ?? [])) >= $bn) $cand[] = $t; } usort($cand, fn($x, $y) => (int)$x['id'] <=> (int)$y['id']); $n = count($cand); if ($n < 1) return 0;
        $poolIds = []; foreach (function_exists('wa_util_pool_rows') ? wa_util_pool_rows($pdo) : [] as $r) $poolIds[(int)$r['id']] = 1; foreach ($all as $id => $t) $poolIds[(int)$id] = 1;
        $slot = intdiv($now, 1200); $done = 0; $k = 0;
        foreach ($pdo->query("SELECT id, tpl_id FROM wa_campaigns WHERE status = 'running' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $c) {
            if (empty($poolIds[(int)$c['tpl_id']])) continue;   // the campaign's own message: never touched
            $pick = $cand[($slot + $k++) % $n]; if ((int)$pick['id'] === (int)$c['tpl_id']) continue;
            $pdo->prepare("UPDATE wa_campaigns SET tpl_id = ?, note = ? WHERE id = ? AND status = 'running'")->execute([(int)$pick['id'], 'Message rotates every 20 minutes between ' . $n . ' approved messages (now "' . str_replace('_', ' ', (string)$pick['name']) . '")', (int)$c['id']]); $done++;
            if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, '#' . (int)$c['id'] . ' message rotated to "' . (string)$pick['name'] . '" (' . $n . ' suitable messages, each approved on ' . $bn . ' numbers)');
        }
        return $done;
    } catch (Throwable $e) { error_log('wa_camp_widen_tpl: ' . $e->getMessage()); return 0; }
}
/** 🔔 A campaign Meta flagged as spam (131048) is carried on by itself with an approved plain UTILITY "perfume reminder" message (owner, 19 Nov 2026). Only name-only pool messages (no offer, no price);
 *  a campaign is switched at most 2 times, 3 hours apart. Switch off: setting wa_spam_rescue = 0. Returns how many campaigns were switched. */
function wa_camp_spam_rescue(PDO $pdo): int
{
    try {
        if ((string)setting_get($pdo, 'wa_spam_rescue', '1') === '0') return 0;
        if (!function_exists('wa_util_pool_usable') && is_file(__DIR__ . '/wa_util.php')) { try { require_once __DIR__ . '/wa_util.php'; } catch (Throwable $e) { } }   // $pdo is in scope here, which the file needs
        if (!function_exists('wa_util_pool_usable')) return 0;
        $now = time(); if ((int)setting_get($pdo, 'wa_rescue_at', '0') > $now - 120) return 0; setting_set($pdo, 'wa_rescue_at', (string)$now);
        $rows = $pdo->query("SELECT id, tpl_id, note FROM wa_campaigns WHERE status = 'paused' AND note LIKE '%131048%' ORDER BY id DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC); if (!$rows) return 0;
        $pool = []; foreach (wa_util_pool_usable($pdo) as $t) { if (($t['pool_kind'] ?? '') === 'open' && (int)($t['nvars'] ?? 0) <= 1 && empty($t['claims'])) $pool[] = $t; }
        if (!$pool) return 0; usort($pool, function ($a, $b) { return [-count((array)($a['ok_wabas'] ?? [])), (strpos((string)$a['name'], '_rem_') !== false ? 0 : 1)] <=> [-count((array)($b['ok_wabas'] ?? [])), (strpos((string)$b['name'], '_rem_') !== false ? 0 : 1)]; });   // owner 19 Nov 2026 (14:50): the message approved on the MOST numbers first (one that is paused on 3 of 4 numbers lets only one number send: 10 messages in 10 minutes)
        $done = 0;
        foreach ($rows as $c) {
            $id = (int)$c['id']; $st = json_decode((string)setting_get($pdo, 'wa_rescue_' . $id, ''), true); $st = is_array($st) ? $st : ['n' => 0, 'at' => 0, 'used' => []];
            if ((int)$st['n'] >= 2 || (int)$st['at'] > $now - 3 * 3600) continue;
            $pick = null; foreach ($pool as $t) { if ((int)$t['id'] === (int)$c['tpl_id'] || in_array((int)$t['id'], (array)$st['used'], true)) continue; $pick = $t; break; } if (!$pick) continue;
            $pdo->prepare("UPDATE wa_campaigns SET tpl_id = ?, status = 'running', note = ? WHERE id = ? AND status = 'paused'")->execute([(int)$pick['id'], 'Switched by itself to the utility reminder "' . str_replace('_', ' ', (string)$pick['name']) . '" after Meta\'s spam flag', $id]);
            $st['n'] = (int)$st['n'] + 1; $st['at'] = $now; $st['used'][] = (int)$pick['id']; setting_set($pdo, 'wa_rescue_' . $id, json_encode($st)); $done++;
            if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, '#' . $id . ' carried on with the utility reminder "' . (string)$pick['name'] . '" after Meta\'s spam flag (switch ' . $st['n'] . ' of 2)');
        }
        return $done;
    } catch (Throwable $e) { error_log('wa_camp_spam_rescue: ' . $e->getMessage()); return 0; }
}

// ---------------------------------------------------------------------------------------------------------------- campaigns: failures and retries
/** What to do with a failed message: ['final'|'retry'|'skip'|'pause', why]. $attempt = how many tries were made so far (the one that just failed included). */
function wa_camp_fail_plan(int $ec, int $attempt, bool $retryOn, int $maxTries = 3): array
{
    if ($ec === 131049) return $attempt < 2 ? ['held', ''] : ['skip', 'Held by Meta again on the extra try — stopped'];   // Meta's marketing limit for this customer: ONE more try 1 day later (owner's rule, 7 Nov), then stop
    if ($ec === 131048) return ['pause', 'Meta flagged these messages as spam (code 131048) — pause and check the message and the audience.'];
    if (in_array($ec, [131050, 131047, 131021, 130472, 131051, 100, 131008, 131009], true)) return ['final', 'Meta will not deliver this one — not retried'];   // the customer stopped marketing / 24-hour rule / own number / test group / type not supported / the request itself is wrong (retrying cannot help)
    if (!$retryOn) return ['final', 'Retry is off for this campaign'];
    if ($ec === 131026 && $attempt >= 2) return ['final', 'Not on WhatsApp / cannot receive'];   // "undeliverable": a second try only, then stop
    if ($attempt >= max(1, min(3, $maxTries))) return ['final', 'Failed after ' . max(1, min(3, $maxTries)) . ' ' . (max(1, min(3, $maxTries)) === 1 ? 'try' : 'tries')];   // the owner may lower it (extra.retries)
    return ['retry', ''];
}
/** 🛑 Held by Meta (131049): the one extra try goes 1 day later at the customer's own hour (Meta's marketing limit for a person has reset by then). */
function wa_camp_held_try(PDO $pdo, string $phone, int $defHour, int $nowTs): int
{
    $h = wa_camp_user_hours($pdo, [$phone])[$phone] ?? ($defHour ?: 19);
    return wa_camp_send_at($pdo, mktime(0, 0, 0, (int)date('n', $nowTs), (int)date('j', $nowTs) + 1, (int)date('Y', $nowTs)), $h, $phone);   // owner (7 Nov): 1 day, was 3
}
/** Once: people skipped by the two rules the owner removed (Meta held them lately · business number) in campaigns of the last 3 days go back in the queue. */
function wa_camp_rules_backfill(PDO $pdo, int $nowTs): void
{
    if ((string)setting_get($pdo, 'wa_skip_rules_v2', '') === '1') return; setting_set($pdo, 'wa_skip_rules_v2', '1');
    try {
        $q = $pdo->prepare("SELECT i.id, i.camp_id FROM wa_camp_items i JOIN wa_campaigns c ON c.id = i.camp_id WHERE i.status = 'skipped' AND (i.err = 'Meta limited marketing to this customer in the last 3 days' OR i.err LIKE 'A business (answered an earlier campaign%') AND c.status IN ('running', 'paused', 'done') AND COALESCE(c.started_at, c.created_at) >= ?");
        $q->execute([date('Y-m-d H:i:s', $nowTs - 3 * 86400)]); $re = [];
        foreach ($q->fetchAll() as $r) { $pdo->prepare("UPDATE wa_camp_items SET status = 'queued', err = '', send_at = NULL WHERE id = ?")->execute([$r['id']]); $re[(int)$r['camp_id']] = 1; }
        foreach (array_keys($re) as $cid) $pdo->prepare("UPDATE wa_campaigns SET status = 'running', finished_at = NULL, note = '' WHERE id = ? AND status = 'done'")->execute([$cid]);
    } catch (Throwable $e) { }
}
/** Once: people held by Meta in the last 3 days (before the extra try existed) get their one extra try too. */
function wa_camp_held_backfill(PDO $pdo, int $nowTs): void
{
    if ((string)setting_get($pdo, 'wa_held_retry_v1', '') === '1') return; setting_set($pdo, 'wa_held_retry_v1', '1');
    try {
        $q = $pdo->prepare("SELECT i.id, i.camp_id, i.phone, i.sent_at, c.def_hour FROM wa_camp_items i JOIN wa_campaigns c ON c.id = i.camp_id WHERE i.status = 'skipped' AND i.err_code = 131049 AND i.tries <= 1 AND i.sent_at >= ? AND c.status IN ('running', 'paused', 'done')");
        $q->execute([date('Y-m-d H:i:s', $nowTs - 3 * 86400)]); $re = [];
        foreach ($q->fetchAll() as $r) { $nt = wa_camp_held_try($pdo, (string)$r['phone'], (int)$r['def_hour'], (int)strtotime((string)$r['sent_at'])); $pdo->prepare("UPDATE wa_camp_items SET status = 'retry', next_try = ? WHERE id = ?")->execute([date('Y-m-d H:i:s', max($nt, $nowTs)), $r['id']]); $re[(int)$r['camp_id']] = 1; }
        foreach (array_keys($re) as $cid) $pdo->prepare("UPDATE wa_campaigns SET status = 'running', finished_at = NULL, note = '' WHERE id = ? AND status = 'done'")->execute([$cid]);
    } catch (Throwable $e) { }
}
/** When the next try happens (a unix time): after the 1st try 3 hours later, after the 2nd the next day at the customer's own hour — always inside the sending window. */
function wa_camp_next_try(PDO $pdo, array $c, string $phone, int $attempt, int $nowTs): int
{
    if ($attempt <= 1) { $t = $nowTs + 3 * 3600; $c2 = wa_camp_clamp($pdo, $t); return $c2 === $t ? $t : $c2 + (abs((int)crc32($phone)) % 40) * 60; }
    $h = wa_camp_user_hours($pdo, [$phone])[$phone] ?? (int)($c['def_hour'] ?: 19);
    return wa_camp_send_at($pdo, mktime(0, 0, 0, (int)date('n', $nowTs), (int)date('j', $nowTs) + 1, (int)date('Y', $nowTs)), $h, $phone);
}
/** Messages that Meta accepted but could not deliver (the status webhook marked them failed): decide for each — try again later, give up, skip or pause the campaign. Returns how many were handled. */
function wa_camp_retry_scan(PDO $pdo, int $nowTs): int
{
    $rows = $pdo->query("SELECT i.id, i.camp_id, i.phone, i.tries, i.err, i.err_code, c.retry, c.def_hour, c.extra AS cx, c.status AS cs FROM wa_camp_items i JOIN wa_campaigns c ON c.id = i.camp_id WHERE i.status = 'sent' AND i.last_status = 'failed' AND c.status IN ('running', 'paused', 'done', 'scheduled') ORDER BY i.id LIMIT 500")->fetchAll();
    $n = 0; $reopen = []; $pause = [];
    foreach ($rows as $r) {
        $n++; $ec = (int)$r['err_code']; $attempt = max(1, (int)$r['tries']); $opt = $pdo->prepare("SELECT optout FROM wa_contacts WHERE phone = ?"); $opt->execute([$r['phone']]);
        if ((int)$opt->fetchColumn() === 1) { $pdo->prepare("UPDATE wa_camp_items SET status = 'skipped', err = 'Opted out' WHERE id = ?")->execute([$r['id']]); continue; }
        $cxr = json_decode((string)($r['cx'] ?? ''), true); [$plan, $why] = wa_camp_fail_plan($ec, $attempt, (int)$r['retry'] === 1, (int)(is_array($cxr) ? ($cxr['retries'] ?? 3) : 3));
        if ($plan === 'held') { $nt = wa_camp_held_try($pdo, (string)$r['phone'], (int)$r['def_hour'], $nowTs); $pdo->prepare("UPDATE wa_camp_items SET status = 'retry', next_try = ? WHERE id = ?")->execute([date('Y-m-d H:i:s', $nt), $r['id']]); $reopen[(int)$r['camp_id']] = true; }
        elseif ($plan === 'skip') $pdo->prepare("UPDATE wa_camp_items SET status = 'skipped', err = ? WHERE id = ?")->execute([$why, $r['id']]);
        elseif ($plan === 'pause') { $pdo->prepare("UPDATE wa_camp_items SET status = 'failed' WHERE id = ?")->execute([$r['id']]); $pause[(int)$r['camp_id']] = $why; }
        elseif ($plan === 'final') $pdo->prepare("UPDATE wa_camp_items SET status = 'failed', err = ? WHERE id = ?")->execute([mb_substr($ec === 131026 ? $why : ($r['err'] !== '' ? $r['err'] : $why), 0, 190), $r['id']]);
        else { $nt = wa_camp_next_try($pdo, ['def_hour' => $r['def_hour']], (string)$r['phone'], $attempt, $nowTs); $pdo->prepare("UPDATE wa_camp_items SET status = 'retry', next_try = ? WHERE id = ?")->execute([date('Y-m-d H:i:s', $nt), $r['id']]); $reopen[(int)$r['camp_id']] = true; }
    }
    foreach ($pause as $cid => $why) { $st = $pdo->prepare("SELECT status FROM wa_campaigns WHERE id = ?"); $st->execute([$cid]); if (in_array((string)$st->fetchColumn(), ['running', 'scheduled'], true)) wa_camp_pause($pdo, $cid, $why); }
    foreach ($reopen as $cid => $_) $pdo->prepare("UPDATE wa_campaigns SET status = 'running', finished_at = NULL, note = '' WHERE id = ? AND status = 'done'")->execute([$cid]);   // late failures reopen a finished campaign for its retries
    return $n;
}

/** The sender. Called by wa.cron every minute (and by the Campaigns page while it is open).
 *  Marketing + utility mix: when the campaign has extra.mix, wa_mix_plan() decides per number how much of the Utility twin may go to customers who asked or ordered in the last 30 days (wa_mix_take); everyone else gets the marketing message.
 *  Every number that has room and the message approved on its WhatsApp account sends (wa_pick_number spreads by room). */
/** Why a campaign's due people are not going out right now, in plain words (and when it continues) — '' when nothing holds it. */
function wa_camp_wait_reason(PDO $pdo, array $c): string
{
    if ($c['status'] === 'paused') return 'Paused' . (trim((string)($c['note'] ?? '')) !== '' ? ' — ' . $c['note'] : '') . '. Press Resume to send.';
    if ($c['status'] === 'scheduled') return 'Scheduled — it starts at ' . date('j M, g:i a', (int)strtotime((string)$c['start_at'])) . '.';
    if (!in_array($c['status'], ['running'], true)) return '';
    if (isset(wa_camp_fast_all($pdo)[(int)$c['id']])) return '';   // ⚡ on Send fast: the hourly speed / room messages do not apply to it
    $nowTs = wa_camp_now();
    if (!wa_camp_in_window($pdo, $nowTs)) return 'Quiet hours — nothing is sent at night. It continues at ' . wa_camp_window($pdo)[0] . ' am by itself.';
    $dqx = wa_dq_left($pdo); if (!empty($dqx['on']) && (int)$dqx['left'] <= 0) return wa_dq_why_text($dqx);
    try {
        static $capsMemo = null; if ($capsMemo === null) $capsMemo = wa_number_caps($pdo, wa_camp_health($pdo));   // once per request: it used to be rebuilt for every running campaign in the list
        $caps = $capsMemo; $port = $caps['_port']; $left = 0; $why = [];
        foreach ($caps as $k => $x) if ($k !== '_port') { $left += $x['left']; if ($x['left'] <= 0) $why[] = $x['why'] !== '' ? $x['why'] : 'used ' . $x['used'] . ' of ' . $x['cap'] . ' today'; }
        if (!empty($port['auto']['nums']) && max(array_column($port['auto']['nums'], 'left_hour')) <= 0 && ($port['tier'] * WA_TIER_MARGIN - $port['used']) > 0) {
            return 'This hour’s speed is used on every number (' . implode(' · ', array_map(fn($n) => $n['label'] . ' ' . number_format($n['used_hour']) . ' of ' . number_format($n['cap']), $port['auto']['nums'])) . '). It continues by itself as the hour rolls on — and each number’s speed doubles after an hour that goes well, up to ' . number_format($port['auto']['max']) . '.';
        }
        if ($port['left'] <= 0 || $left <= 0) {
            $q = $pdo->query("SELECT MIN(ts) FROM wa_messages WHERE dir = 'out' AND mtype = 'template' AND ts >= '" . date('Y-m-d H:i:s', $nowTs - 86400) . "'"); $first = (string)$q->fetchColumn();
            $free = $first !== '' ? strtotime($first) + 86400 : 0;
            return 'Waiting for room: our safety limit allows only a limited number of new people in 24 hours (90% of your Meta limit — our own rule, not a refusal from Meta)' . ($port['left'] <= 0 ? ' (' . number_format($port['used']) . ' of about ' . number_format((int)floor($port['tier'] * WA_TIER_MARGIN)) . ' used)' : '') . ($why ? ' — ' . implode('; ', array_unique($why)) : '') . '. It sends by itself as room frees' . ($free > $nowTs ? ', starting about ' . date('j M, g:i a', $free) : '') . '.';
        }
    } catch (Throwable $e) { }
    $n = trim((string)($c['note'] ?? '')); if ($n !== '') return $n;
    $lt = !empty($c['last_tick']) ? (int)strtotime((string)$c['last_tick']) : 0;
    if ($lt > 0 && $lt < $nowTs - 600) return 'The sending engine has not run since ' . date('j M, g:i a', $lt) . ' — keep the Campaigns page open, or check the cron job (Team & routing → sending engine).';
    return '';
}
/** 🛡 The owner's safety rule for the utility share of ONE campaign: '' = fine, else why it must go 100% marketing now.
 *  4%+ of the utility sends failed (at least 25 sends that are 20+ minutes old), Meta blocked 2+ of them (131049 / 131048), Meta moved a used version to marketing,
 *  or a number that sends them dropped to Medium / Low quality. */
function wa_camp_util_guard(PDO $pdo, array $c): string
{
    $id = (int)$c['id']; $old = date('Y-m-d H:i:s', wa_camp_now() - 1200);
    try {
        $q = $pdo->prepare("SELECT i.status, i.last_status, i.err_code, i.tries, i.number_id, t.relabelled_at, t.category_now, t.name FROM wa_camp_items i LEFT JOIN wa_templates t ON t.id = i.tpl_used WHERE i.camp_id = ? AND i.variant = 'U' AND i.status IN ('sent', 'failed', 'retry', 'skipped') AND i.sent_at <= ?"); $q->execute([$id, $old]); $rows = $q->fetchAll();
    } catch (Throwable $e) { return ''; }
    $n = 0; $fail = 0; $block = 0; $nums = [];
    foreach ($rows as $r) {
        if (!empty($r['relabelled_at']) || strtoupper((string)$r['category_now']) === 'MARKETING') return 'Meta moved the utility message "' . str_replace('_', ' ', (string)$r['name']) . '" to marketing';
        if (in_array((int)$r['err_code'], [131049, 131048], true)) $block++;
        if ($r['status'] === 'skipped' && !in_array((int)$r['err_code'], [131049, 131048], true)) continue;
        $n++; if (in_array($r['status'], ['failed', 'retry', 'skipped'], true) || $r['last_status'] === 'failed') $fail++; $nums[(int)$r['number_id']] = true;
    }
    if ($block >= 2) return 'Meta blocked ' . $block . ' utility messages (spam limit)';
    if ($n >= 25 && $fail * 100 / $n >= 4) return round($fail * 100 / $n, 1) . '% of the utility messages failed (' . $fail . ' of ' . $n . ') — the limit is 4%';
    if ($nums) { foreach (wa_camp_health($pdo) as $h) if (isset($nums[(int)$h['id']]) && in_array(strtoupper((string)($h['quality'] ?? '')), ['YELLOW', 'RED'], true)) return 'the number ' . ((string)($h['label'] ?? '') ?: '#' . $h['id']) . ' dropped to ' . (strtoupper((string)$h['quality']) === 'RED' ? 'Low' : 'Medium') . ' quality'; }
    return '';
}
/** ⚡ The campaigns on Send fast: [campaignId => ['until', 'beat', 'burst_left']]. One setting per campaign (their workers run side by side and must not overwrite each other); 'wa_cfast_ids' lists them. */
function wa_camp_fast_all(PDO $pdo): array
{
    if ((string)setting_get($pdo, 'wa_fast_ok', '0') !== '1') return [];   /* owner 19 Nov 2026, 19:30: no campaign sends outside the marketing limits; Send fast is OFF unless wa_fast_ok = 1 (old retry campaigns pushed 2,300 per 5 minutes through it) */
    $ids = json_decode((string)setting_get($pdo, 'wa_cfast_ids', ''), true); if (!is_array($ids)) return []; $o = [];
    foreach ($ids as $id) { $e = json_decode((string)setting_get($pdo, 'wa_cfast_' . (int)$id, ''), true); if (is_array($e) && (int)($e['until'] ?? 0) > time() && (int)($e['burst_left'] ?? 0) > 0) $o[(int)$id] = $e; }
    return $o;
}
function wa_camp_fast_put(PDO $pdo, int $id, array $e): void
{
    try { setting_set($pdo, 'wa_cfast_' . $id, json_encode($e)); $ids = json_decode((string)setting_get($pdo, 'wa_cfast_ids', ''), true); $ids = is_array($ids) ? $ids : [];
        if (!in_array($id, $ids, true)) { $ids[] = $id; setting_set($pdo, 'wa_cfast_ids', json_encode(array_slice(array_values($ids), -60))); } } catch (Throwable $e2) { }
}
/** ▶ Start a SCHEDULED campaign now instead of at its scheduled time: it becomes "running" at once and the people whose own send time is later are made due now.
 *  (A Smart plan picks its audience at its own time, so it is left alone.) Returns whether it was started. */
function wa_camp_start_early(PDO $pdo, int $id): bool
{
    $c = wa_camp_row($pdo, $id); if (!$c || $c['status'] !== 'scheduled' || !empty($c['smart_plan'])) return false;
    $now = date('Y-m-d H:i:s', wa_camp_now());
    $pdo->prepare("UPDATE wa_campaigns SET status = 'running', start_at = ?, started_at = COALESCE(started_at, ?), note = '' WHERE id = ? AND status = 'scheduled'")->execute([$now, $now, $id]);
    $pdo->prepare("UPDATE wa_camp_items SET send_at = NULL WHERE camp_id = ? AND status = 'queued' AND send_at IS NOT NULL AND send_at > ?")->execute([$id, $now]);
    return true;
}
/** Scheduled campaigns whose start time has come are started here too (throttled to once every 20 s), so they no longer wait for the server cron: any open Campaigns / Planner screen does it. */
function wa_camp_start_due(PDO $pdo): void
{
    try {
        $nowTs = wa_camp_now(); if ((int)setting_get($pdo, 'wa_due_at', '0') > $nowTs - 20) return; setting_set($pdo, 'wa_due_at', (string)$nowTs); $now = date('Y-m-d H:i:s', $nowTs);
        if (function_exists('wsm_tick') || wa_camp_lazy('wsm_tick', 'wa_smart.php')) { try { wsm_tick($pdo, $nowTs); } catch (Throwable $e) { } }
        try { wa_camp_spam_rescue($pdo); } catch (Throwable $e) { }
        try { wa_camp_widen_tpl($pdo); } catch (Throwable $e) { }
        $sp = ''; try { $pdo->query("SELECT smart_plan FROM wa_campaigns LIMIT 0"); $sp = ' AND smart_plan = 0'; } catch (PDOException $e) { }
        $pdo->prepare("UPDATE wa_campaigns SET status = 'running', started_at = COALESCE(started_at, ?) WHERE status = 'scheduled' AND start_at IS NOT NULL AND start_at <= ?" . $sp)->execute([$now, $now]);
    } catch (Throwable $e) { }
}
/** One sending round. The lock is freed the moment the round ends, so the next round (cron, an open page or ⚡ Send fast) starts at once instead of waiting out the lock. */
/** 🚨 FINAL STOCK CLEARANCE in Module A (owner 30 Nov 2026: "today ONLY the stock clearance, in every module, Module A too"). On the clearance day (wa_clr_max) every RUNNING or SCHEDULED campaign
 *  whose first blank is the customer's name is switched to the clearance message approved on the most accounts (the people still waiting get it; the sent ones are not touched).
 *  The campaign's own message is kept in wa_clr_camp_orig; when the owner stops the clearance (wa_clr_on = 0) those campaigns get their own message back. Every 2 minutes at most. */
function wa_clr_camps(PDO $pdo): void
{
    try {
        if (!function_exists('wa_clr_on') && is_file(__DIR__ . '/wa_style.php')) require_once __DIR__ . '/wa_style.php'; if (!function_exists('wa_clr_on')) return;
        if ((int)setting_get($pdo, 'wa_clr_camp_at', '0') > time() - 120) return; setting_set($pdo, 'wa_clr_camp_at', (string)time());
        $orig = json_decode((string)setting_get($pdo, 'wa_clr_camp_orig', '{}'), true); if (!is_array($orig)) $orig = [];
        $clr = []; foreach ($pdo->query("SELECT id FROM wa_templates WHERE name LIKE 'tmph\\_clr\\_%' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN) as $i) $clr[(int)$i] = 1;
        if (!wa_clr_on($pdo)) {   // stopped: the campaigns get their own message back
            if (!$orig) return; $n = 0;
            foreach ($orig as $cid => $old) { $c = wa_camp_row($pdo, (int)$cid); if ($c && in_array((string)$c['status'], ['running', 'scheduled', 'paused'], true) && isset($clr[(int)$c['tpl_id']])) { $pdo->prepare("UPDATE wa_campaigns SET tpl_id = ? WHERE id = ?")->execute([(int)$old, (int)$cid]); $n++; } }
            setting_set($pdo, 'wa_clr_camp_orig', '{}'); if ($n && function_exists('wa_log')) wa_log($pdo, 'campaign', true, 'Stock clearance stopped: ' . $n . ' campaigns got their own message back'); return;
        }
        if (!function_exists('wa_clr_max') || !wa_clr_max($pdo) || !$clr) return;
        $best = 0; $bn = 0; foreach (array_keys($clr) as $id) { $t = wa_camp_tpl($pdo, $id, true, 0); if ($t && (int)$t['nvars'] === 1 && count($t['ok_wabas']) > $bn) { $bn = count($t['ok_wabas']); $best = $id; } }
        if (!$best) return;
        $n = 0; $names = [];
        foreach ($pdo->query("SELECT id FROM wa_campaigns WHERE status IN ('running', 'scheduled')")->fetchAll(PDO::FETCH_COLUMN) as $cid) {
            $c = wa_camp_row($pdo, (int)$cid); if (!$c || isset($clr[(int)$c['tpl_id']])) continue;
            $ot = wa_camp_tpl($pdo, (int)$c['tpl_id'], true, (int)($c['media_lib_id'] ?? 0)); $on = $ot ? count($ot['ok_wabas']) : 0;
            if ($bn < min(3, max(1, $on))) continue;   // the clearance is approved on too few accounts yet to carry this campaign: it waits for the next check
            $sp = wa_camp_vars_norm($c['vars'] ?? [], 1); if ((string)($sp[0]['src'] ?? 'name') !== 'name') continue;   // its first blank is not the name: "Hello {{1}}" would read wrong
            if (!isset($orig[(string)$cid])) $orig[(string)$cid] = (int)$c['tpl_id'];
            $pdo->prepare("UPDATE wa_campaigns SET tpl_id = ? WHERE id = ?")->execute([$best, (int)$cid]); $n++; $names[] = (string)($c['name'] ?? ('#' . $cid));
        }
        setting_set($pdo, 'wa_clr_camp_orig', json_encode($orig));
        if ($n && function_exists('wa_log')) wa_log($pdo, 'campaign', true, 'Stock clearance day: ' . $n . ' running / scheduled campaigns now send the clearance message (' . implode(', ', array_slice($names, 0, 8)) . ')');
    } catch (Throwable $e) { error_log('wa_clr_camps: ' . $e->getMessage()); }
}
function wa_camp_tick(PDO $pdo, int $only = 0): array   // $only > 0: the ⚡ Send fast worker — it sends THAT campaign only, under its own lock, beside the normal running pool
{
    if ($only === 0) wa_clr_camps($pdo);   // 🚨 the stock clearance day (owner 30 Nov 2026)
    $r = wa_camp_tick_run($pdo, $only);
    if (empty($r['skipped'])) { try { setting_set($pdo, $only ? 'wa_lock_campfast' . $only : 'wa_lock_camp', '0'); } catch (Throwable $e) { } }
    return $r;
}
/** The condition (on table wa_unreach) for "do not message this person now": held by Meta in the last N days (default 5), not on WhatsApp / stopped marketing in the last 90 days, in a Meta experiment in the last 7 days. Setting wa_unreach_on = 0 switches it all off. */
function wa_unreach_cond(PDO $pdo): array
{
    if ((string)setting_get($pdo, 'wa_unreach_on', '1') === '0' || !function_exists('wa_unreach_tables') || !wa_unreach_tables($pdo)) return ['', []];
    try { if ((string)setting_get($pdo, 'wa_unreach_10d_2111', '') !== '1') { setting_set($pdo, 'wa_unreach_10d_2111', '1'); setting_set($pdo, 'wa_unreach_days', '10'); if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, 'Marketing: people Meta held (131049) are left out for 10 days instead of 5 (owner, 21 Nov 2026: 98% of the failures were this code)'); } } catch (Throwable $e0) { }
    $hd = max(1, min(30, (int)setting_get($pdo, 'wa_unreach_days', '5')));
    return ["((code IN (131049, 131048) AND at >= ?) OR (code IN (131026, 131050) AND at >= ?) OR (code = 130472 AND at >= ?))", [date('Y-m-d H:i:s', time() - $hd * 86400), date('Y-m-d H:i:s', time() - 90 * 86400), date('Y-m-d H:i:s', time() - 7 * 86400)]];
}
/** One-time fill of wa_unreach from the campaigns of the last 10 days (6 campaigns per round, one cheap range read each), so the list is useful at once. */
function wa_unreach_seed(PDO $pdo): void
{
    if ((string)setting_get($pdo, 'wa_unreach_seeded', '') === '1' || !function_exists('wa_unreach_tables') || !wa_unreach_tables($pdo)) return;
    $cur = (int)setting_get($pdo, 'wa_unreach_seed_cur', '0');
    $q = $pdo->prepare("SELECT id FROM wa_campaigns WHERE created_at >= ? AND id > ? ORDER BY id LIMIT 6"); $q->execute([date('Y-m-d H:i:s', time() - 10 * 86400), $cur]); $ids = $q->fetchAll(PDO::FETCH_COLUMN);
    if (!$ids) { setting_set($pdo, 'wa_unreach_seeded', '1'); return; }
    foreach ($ids as $cid) {
        try { $pdo->prepare("INSERT INTO wa_unreach (phone, code, at) SELECT phone, MAX(err_code), COALESCE(MAX(sent_at), NOW()) FROM wa_camp_items WHERE camp_id = ? AND err_code IN (131049, 131048, 131026, 131050, 130472) GROUP BY phone ON DUPLICATE KEY UPDATE at = GREATEST(at, VALUES(at))")->execute([(int)$cid]); } catch (Throwable $e) { }
        $cur = max($cur, (int)$cid);
    }
    setting_set($pdo, 'wa_unreach_seed_cur', (string)$cur);
}
/** Queued people of running and scheduled campaigns whom Meta would not deliver to are skipped now (held ones go to the usual one-more-try later), so no push is wasted on them. At most 5,000 per campaign per round, every 5 minutes. */
function wa_unreach_skip_queued(PDO $pdo, int $nowTs): int
{
    [$cond, $par] = wa_unreach_cond($pdo); if ($cond === '') return 0;
    if ((int)setting_get($pdo, 'wa_unreach_skip_at', '0') > $nowTs - 300) return 0; setting_set($pdo, 'wa_unreach_skip_at', (string)$nowTs);
    $n = 0;
    foreach ($pdo->query("SELECT id, name, extra FROM wa_campaigns WHERE status IN ('running', 'scheduled') ORDER BY id DESC LIMIT 30")->fetchAll() as $cr) {
        $cid = (int)$cr['id']; $ex0 = json_decode((string)($cr['extra'] ?? ''), true); if (is_array($ex0) && !empty($ex0['keep_unreach'])) continue;   // the owner chose "send to them too" for this campaign: nobody is skipped for being held / blocked by Meta
        if (strpos((string)$cr['name'], '🔄 Lineup') === 0 && (string)setting_get($pdo, 'wr7_held_util', '1') !== '0') {   // 🛟 owner 4 Dec 2026: in a 7-Day Lineup campaign the queued people Meta now holds for marketing (131049) or who stopped marketing (131050) get a utility message instead (the utility rescue sends it); not on WhatsApp (131026) is skipped as before
            try {
                $q = $pdo->prepare("UPDATE wa_camp_items SET status = 'skipped', err = ?, err_code = 131049 WHERE camp_id = ? AND status = 'queued' AND phone IN (SELECT phone FROM wa_unreach WHERE code = 131049 AND at >= ?) LIMIT 5000"); $q->execute([wa_held_util_err(131049), (int)$cid, $par[0]]); $n += $q->rowCount();
                $q = $pdo->prepare("UPDATE wa_camp_items SET status = 'skipped', err = ?, err_code = 131050 WHERE camp_id = ? AND status = 'queued' AND phone IN (SELECT phone FROM wa_unreach WHERE code = 131050 AND at >= ?) LIMIT 5000"); $q->execute([wa_held_util_err(131050), (int)$cid, $par[1]]); $n += $q->rowCount();
            } catch (Throwable $e) { }
        }
        try {
            $q = $pdo->prepare("UPDATE wa_camp_items SET status = 'skipped', err = 'Held by Meta recently - it gets one more try later', err_code = 131049 WHERE camp_id = ? AND status = 'queued' AND phone IN (SELECT phone FROM wa_unreach WHERE code IN (131049, 131048) AND at >= ?) LIMIT 5000"); $q->execute([(int)$cid, $par[0]]); $n += $q->rowCount();
            $q = $pdo->prepare("UPDATE wa_camp_items SET status = 'skipped', err = 'Not on WhatsApp or stopped marketing messages', err_code = 131026 WHERE camp_id = ? AND status = 'queued' AND phone IN (SELECT phone FROM wa_unreach WHERE code IN (131026, 131050) AND at >= ?) LIMIT 5000"); $q->execute([(int)$cid, $par[1]]); $n += $q->rowCount();
        } catch (Throwable $e) { }
    }
    return $n;
}
function wa_camp_tick_run(PDO $pdo, int $only = 0): array
{
    if (!wa_lock($pdo, $only ? 'campfast' . $only : 'camp', 65)) return ['skipped' => true];   // ⚡ a round now works up to 55 s (was 42 s), so the next one can start 65 s after it began
    $t0 = microtime(true); $nowTs = wa_camp_now(); $now = date('Y-m-d H:i:s', $nowTs); $res = [];
    try { wa_more_tables($pdo); } catch (Throwable $e) { }
    if (!$only) try { wa_health_all($pdo, false); } catch (Throwable $e) { }   // keeps the saved number health fresh in the background, so the Campaign panel never waits for Meta
    // a run that died while sending: its items go back to the queue. ⚡ One campaign at a time through the (camp_id, status) index — the old single UPDATE had no index to use, read all ~700,000 items,
    // and every per-campaign worker ran it at the same moment (9 at once seen): they locked each other out ("Lock wait timeout") and burned CPU. The whole-list pass now runs once a minute at most.
    try {
        $__ids = $only ? [$only] : (wa_lock($pdo, 'campstuck', 60) ? array_map('intval', $pdo->query("SELECT id FROM wa_campaigns WHERE status IN ('running', 'paused') ORDER BY id DESC LIMIT 200")->fetchAll(PDO::FETCH_COLUMN)) : []);
        if ($__ids) { $__u = $pdo->prepare("UPDATE wa_camp_items SET status = 'queued' WHERE camp_id = ? AND status = 'sending' AND sent_at < ?"); foreach ($__ids as $__id) { try { $__u->execute([$__id, date('Y-m-d H:i:s', $nowTs - 600)]); } catch (Throwable $e) { } } }
    } catch (Throwable $e) { }
    $sp = ''; if (!$only && (function_exists('wsm_tick') || wa_camp_lazy('wsm_tick', 'wa_smart.php'))) { try { $res['smart'] = wsm_tick($pdo, $nowTs); if (function_exists('wsm_has_col') && wsm_has_col($pdo)) $sp = ' AND smart_plan = 0'; } catch (Throwable $e) { } }   // Smart plans: their audience is picked on the start day (wa_smart.php), so the generic start below skips them
    if (!$only) $pdo->prepare("UPDATE wa_campaigns SET status = 'running', started_at = COALESCE(started_at, ?) WHERE status = 'scheduled' AND start_at IS NOT NULL AND start_at <= ?" . $sp)->execute([$now, $now]);
    if (!$only) try { wa_unreach_seed($pdo); } catch (Throwable $e) { }
    if (!$only) try { wa_unreach_skip_queued($pdo, $nowTs); } catch (Throwable $e) { }
    if (!$only) try { wa_camp_held_backfill($pdo, $nowTs); } catch (Throwable $e) { }
    if (!$only) try { wa_camp_rules_backfill($pdo, $nowTs); } catch (Throwable $e) { }
    if (!$only) try { wa_camp_retry_scan($pdo, $nowTs); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'campaign retries: ' . $e->getMessage()); }
    if (!$only && function_exists('wr7_held_fill')) try { wr7_held_fill($pdo, $nowTs, 15); } catch (Throwable $e) { }   // 🛟 the Lineup campaigns made before the utility rule: their Meta-held people are handed to the utility rescue too (once each)
    $inWin = wa_camp_in_window($pdo, $nowTs); $due = "((status = 'queued' AND (send_at IS NULL OR send_at <= '$now')) OR (status = 'retry' AND next_try <= '$now'))";
    $dueI = "((i.status = 'queued' AND (i.send_at IS NULL OR i.send_at <= '$now')) OR (i.status = 'retry' AND i.next_try <= '$now'))";
    $dqWorker = $only && !empty($GLOBALS['__dq_worker']);   // ⚙ a daily-plan helper: one more campaign sending at the same time while delivery is good (the plan's cap still applies)
    $dq = ($only && !$dqWorker) ? ['on' => false] : wa_dq_left($pdo); $poolOn = !empty($dq['on']); $poolLeft = (int)($dq['left'] ?? 0);   // 📅 one queue: every campaign shares this hour's / today's cap (⚡ Send fast campaigns are not held by it)
    // a campaign is FINISHED as soon as everyone has had their first try (owner, 7 Nov: not "Sending" for 3 days while Meta-held people wait for their one extra try).
    // The waiting retries stay in the queue: the moment one is due, the campaign is reopened for it and finishes again.
    if (!$only) try { $pdo->exec("UPDATE wa_campaigns SET status = 'running', finished_at = NULL WHERE status = 'done' AND id IN (SELECT camp_id FROM wa_camp_items WHERE status = 'retry' AND next_try <= '$now')"); } catch (Throwable $e) { }
    $fastMap = wa_camp_fast_all($pdo);   // ⚡ campaigns on Send fast: no cooldown, no people limit, our own limits skipped — each has its OWN sender (wa.camp_fast_tick), beside the running pool
    if ($only && !isset($fastMap[$only]) && !$dqWorker) return ['skipped' => true, 'why' => 'not on Send fast'];
    if ($only && isset($fastMap[$only])) { $fastMap[$only]['beat'] = time(); wa_camp_fast_put($pdo, $only, $fastMap[$only]); }   // heartbeat: while a campaign's Send fast sender is alive the normal pool leaves it alone
    $aliveIds = []; if (!$only) foreach ($fastMap as $fid => $fe) if (time() - (int)($fe['beat'] ?? 0) < 120) $aliveIds[] = (int)$fid;
    $whereRun = $only ? ' AND id = ' . (int)$only : ($aliveIds ? ' AND id NOT IN (' . implode(',', $aliveIds) . ')' : '');
    $runRows = $pdo->query("SELECT id FROM wa_campaigns WHERE status = 'running'" . $whereRun . " ORDER BY COALESCE(last_tick, '1970-01-01 00:00:00'), id")->fetchAll();   // the campaign that waited longest goes first: an older big campaign can never starve a new one
    $loopEnd = microtime(true) + 55.0; $nLeft = count($runRows);   // ⚡ this round's 42 s are shared by the campaigns still to go: seconds a campaign did not need (waiting for room, hourly speed used, nothing due) pass to the next ones — before, every campaign got a fixed 42 / N
    if ($fastMap && !$only) usort($runRows, fn($x, $y) => isset($fastMap[(int)$y['id']]) <=> isset($fastMap[(int)$x['id']]));   // ⚡ Send fast: that campaign goes first
    foreach ($runRows as $row) {
        $slice = max(5.0, ($loopEnd - microtime(true)) / max(1, $nLeft)); $nLeft--;
        if (isset($fastMap[(int)$row['id']])) $slice = max($slice, ($loopEnd - microtime(true)) * 0.85);
        $burstLeft = isset($fastMap[(int)$row['id']]) ? max(0, (int)($fastMap[(int)$row['id']]['burst_left'] ?? 0)) : 0;   // ⚡ people this campaign may still send ignoring our own limits   // ⚡ most of the round (the others share the rest)
        $c = wa_camp_row($pdo, (int)$row['id']); if (!$c) continue; $id = (int)$c['id']; $cDead = microtime(true) + $slice;
        $rem = (int)$pdo->query("SELECT COUNT(*) FROM wa_camp_items WHERE camp_id = $id AND (status = 'queued' OR (status = 'retry' AND next_try <= '$now'))")->fetchColumn();
        if ($rem === 0) { if ((int)$pdo->query("SELECT COUNT(*) FROM wa_camp_items WHERE camp_id = $id AND status = 'sending'")->fetchColumn() === 0) $pdo->prepare("UPDATE wa_campaigns SET status = 'done', finished_at = ?, note = '' WHERE id = ?")->execute([$now, $id]); continue; }
        $t = wa_camp_tpl($pdo, (int)$c['tpl_id'], true, (int)$c['media_lib_id']);
        if (!$t) { foreach (wa_fam_members($pdo, wa_fam_root(wa_mix_trow($pdo, (int)$c['tpl_id']))) as $fm) if ($fm['line'] === 'M' && (int)$fm['id'] !== (int)$c['tpl_id'] && !$fm['relabelled_at'] && ($t = wa_camp_tpl($pdo, (int)$fm['id'], true, (int)$c['media_lib_id']))) break; }   // the first version is not available anywhere: an alternative version of the same message takes over
        if (!$t && !empty($c['extra']['smart_plan_id'])) { $pdo->prepare("UPDATE wa_campaigns SET note = ?, last_tick = ? WHERE id = ?")->execute(['Waiting for Meta approval — it starts sending by itself when the message is approved.', $now, $id]); $res[$id] = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'stop' => 'waiting for Meta approval']; continue; }   // a Smart plan waits, it is not paused
        if (!$t) { wa_camp_pause($pdo, $id, 'The pre-made message is not approved (or was deleted, or its photo / video is missing).'); continue; }
        $specs = wa_camp_vars_norm($c['vars'], (int)$t['nvars']); $bad = wa_camp_vars_check($pdo, $specs); if ($bad !== '') { wa_camp_pause($pdo, $id, $bad); continue; }
        if (!$inWin) { $pdo->prepare("UPDATE wa_campaigns SET note = ? WHERE id = ?")->execute(['Quiet hours — sending continues at ' . wa_camp_window($pdo)[0] . ' am.', $id]); $res[$id] = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'stop' => 'quiet hours']; continue; }
        $dueN = (int)$pdo->query("SELECT COUNT(*) FROM wa_camp_items WHERE camp_id = $id AND $due")->fetchColumn();
        if ($dueN === 0) { $pdo->prepare("UPDATE wa_campaigns SET last_tick = ?, note = '' WHERE id = ?")->execute([$now, $id]); $res[$id] = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'stop' => '']; continue; }
        $push = wa_camp_push((string)$c['push']); $rate = (int)$c['rate'] * $push['mult']; if ($c['win_end']) { $left = max(1, (strtotime((string)$c['win_end']) - $nowTs) / 60); $rate = (int)ceil($rem / $left); }
        if (!$c['win_end'] && (int)$c['own_hour'] !== 1 && !empty($c['started_at'])) { $tm = (int)setting_get($pdo, 'wa_camp_target_min', '6'); if ($tm > 0) { $leftMin = max(1.0, $tm - ($nowTs - strtotime((string)$c['started_at'])) / 60); $rate = max($rate, (int)ceil($rem / $leftMin)); } }   // "everyone together" campaigns aim to be finished about 6 minutes after the start (setting wa_camp_target_min; 0 = use the slow speed)
        $el = $c['last_tick'] ? min(5, max(0.5, ($nowTs - strtotime((string)$c['last_tick'])) / 60)) : 1; $quota = min($burstLeft > 0 ? 6000 : 3000, max(1, (int)ceil($rate * $el))); if ($burstLeft > 0) $quota = min($quota, $burstLeft);
        $catUtil = strtoupper((string)($t['category'] ?? 'MARKETING')) === 'UTILITY';   // owner 19 Nov 2026: a campaign on a UTILITY template has the utility limit (700 an hour), not the marketing speed
        if ($catUtil && $burstLeft <= 0) { $uR = wa_cat_util_room($pdo, $nowTs); if ($uR <= 0) { $res[$id] = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'stop' => 'utility limit']; continue; } $quota = min(3000, $uR); }
        elseif ($poolOn && $burstLeft <= 0) {
            if ($poolLeft <= 0) {
                $hasRs = !empty($c['extra']['u_restart']) && (int)$pdo->query("SELECT COUNT(*) FROM wa_camp_items WHERE camp_id = $id AND status = 'queued' AND variant = 'R'")->fetchColumn() > 0;   // 💸 people put back by "Start as utility" are outside the daily plan: this campaign still gets its round (utility only, at its own per-minute limit)
                if (!$hasRs) { $pdo->prepare("UPDATE wa_campaigns SET note = ? WHERE id = ? AND status = 'running'")->execute([wa_dq_why_text($dq), $id]); $res[$id] = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'stop' => 'daily plan']; continue; }
                $quota = 100;
            } else $quota = min(3000, $poolLeft); }   // the daily plan paces the sending (hour number, 10-minute slice, re-checked every 90 people): a campaign's own per-minute rate no longer holds it back, which cut a round to about 900 when the engine ran every 10 minutes
        // one panel for all numbers: the message (or an approved alternative version of it) must be approved on a number's WhatsApp account for that number to send
        $by = []; foreach ((array)$t['ok_wabas'] as $wb) $by[(string)$wb] = $t;
        foreach (wa_fam_m_alts($pdo, $t) as $alt) foreach ((array)$alt['ok_wabas'] as $wb) if (!isset($by[(string)$wb])) $by[(string)$wb] = $alt;
        $t['by_waba'] = $by; $t['ok_wabas'] = array_map('strval', array_keys($by));   // numeric ids become int keys: back to text
        $ctx = wa_camp_ctx($pdo, $t, (int)$c['switch_after'], array_map('intval', (array)($c['extra']['numbers'] ?? [])), $burstLeft, true);
        // 🛟 owner 4 Dec 2026 ("if it does not reach him, a similar one, then utility"): a 7-Day Lineup campaign whose message is not approved on ANY sending number (Meta paused / moved it; #953 waited all morning with 826 people)
        //    does not wait: its queued people are handed to the utility rescue, which sends each of them a similar utility message (never this one). Only when at least one number refuses it as "not approved", and either no number
        //    waits for its room / slow start, or the campaign has waited 30 minutes already. The numbers' reasons of the last such look are kept in wr7_na_last (for the read-only check). Off: wr7_held_util = 0.
        if (!$ctx['nums'] && $burstLeft <= 0 && !empty($ctx['skip']) && !empty($c['audience']['r7']['ln']) && (string)setting_get($pdo, 'wr7_held_util', '1') !== '0') {
            $__na = 0; $__ot = 0; foreach ((array)$ctx['skip'] as $__s) { $__s = (string)$__s; if (stripos($__s, 'not approved') !== false) $__na++; elseif (preg_match('/no room|slow start|used in 24h|hourly/i', $__s)) $__ot++; }
            $__age = $nowTs - (int)strtotime((string)($c['started_at'] ?: $c['created_at']));   // 4 Dec 2026, #953: the only number that has the message approved was at 21,601 of its 5,000 in 24 hours - that room does not come back today: after 30 minutes the people go to utility too
            $__go = $__na > 0 && ($__ot === 0 || $__age >= 1800);
            try { setting_set($pdo, 'wr7_na_last', json_encode(['at' => $now, 'cid' => $id, 'go' => $__go, 'age_min' => (int)floor($__age / 60), 'skip' => array_slice(array_map(fn($x) => mb_substr((string)$x, 0, 140), (array)$ctx['skip']), 0, 12)], JSON_UNESCAPED_UNICODE)); } catch (Throwable $e) { }
            if ($__go) {
                $__hu = $pdo->prepare("UPDATE wa_camp_items SET status = 'skipped', err = ?, err_code = 0 WHERE camp_id = ? AND status = 'queued'"); $__hu->execute([wa_held_util_err(0), $id]); $__nh = $__hu->rowCount();
                $pdo->prepare("UPDATE wa_campaigns SET note = ?, last_tick = ? WHERE id = ?")->execute([mb_substr('This message is not approved on the sending numbers: its ' . $__nh . ' waiting people get a similar utility message instead (the utility rescue sends it).', 0, 200), $now, $id]);
                if ($__nh > 0) wa_log($pdo, 'campaign', true, '#' . $id . ' Lineup: the message is not approved on the sending numbers - ' . $__nh . ' people handed to the utility rescue (a similar utility message)');
                $res[$id] = ['sent' => 0, 'failed' => 0, 'skipped' => $__nh, 'stop' => 'not approved - handed to utility']; continue;
            }
        }
        $chr = $burstLeft > 0 ? null : wa_camp_hour_room($ctx['port'] ?? []); if ($chr !== null) { $__had = count($ctx['nums']); foreach ($ctx['nums'] as $nid0 => $n0) { $ctx['nums'][$nid0]['hcap'] = (int)($ctx['port']['auto']['nums'][$nid0]['cap'] ?? 0); $ctx['nums'][$nid0]['label'] = (string)($ctx['port']['auto']['nums'][$nid0]['label'] ?? ''); $ctx['nums'][$nid0]['left'] = min((int)$n0['left'], $chr[(int)$nid0] ?? 0); if ($ctx['nums'][$nid0]['left'] <= 0) unset($ctx['nums'][$nid0]); } if ($__had > 0 && !$ctx['nums']) { $ctx['port']['hour_full'] = 1; $ctx['port_left'] = 0; } }   // 📈 each number's own hourly speed · owner (26 Nov 2026): only when a number COULD send and its hour is used. A campaign whose message no number can send (not approved on any sending number's account) said "Waiting for the next hour … 702 of 15,000" and "it carries on by itself" — wrong on both counts; it now says why each number cannot send
        $sent = 0; $failed = 0; $skipped = 0; $stop = ''; $hard = false; $retryOn = (int)$c['retry'] === 1; $usedPieces = [];
        $fe0 = $fastMap[$id] ?? []; $fastPause = max(0.25, (float)($fe0['pause'] ?? 0.25)); $fastBatch = max(20, min(90, (int)($fe0['batch'] ?? 90)));   // ⚡ Send fast runs ~20% gentler than flat out: a pause of 25% of each batch's time; it slows itself further when Meta starts refusing and speeds back up when it is calm
        $mixOn = !empty($c['extra']['mix']) && function_exists('wa_util_mix_on') && wa_util_mix_on($pdo); $plan = null; $env = null;   // offers = marketing only (see wa_util_mix_on)
        if ($mixOn) { $env = wa_mix_env($pdo); $plan = wa_mix_plan($pdo, $c, $ctx['nums'], $rem, null, true, $env); }
        // the owner's own split for THIS campaign: a utility version + its share (only to people who asked or ordered in the last 30 days), and a share per number
        $uT = null; $uPct = max(0, min(100, (int)($c['extra']['u_pct'] ?? 0))); $uCnt = 0; $allCnt = 0; $wabaOf = [];
        $uTs = []; $isUtil = ($c['extra']['kind'] ?? '') === 'util'; $ordDays = max(0, min(365, (int)($c['extra']['ord_days'] ?? 60)));
        // 💸 UTILITY FIRST (owner, 17 Nov 2026): every marketing campaign starts with a utility message for everybody it can (the campaign message's own utility version, the standard follow-ups, the welcome message for the rest);
        // if Meta moves it to marketing, utility fails (the 4% rule) or it cannot be sent, the person / the whole campaign goes on as marketing. Setting wa_u_first = 0 switches it off; the owner's own "utility off" wins.
        $uPool = []; $uFirst = !$mixOn && !$isUtil && (string)setting_get($pdo, 'wa_u_first', '1') !== '0' && empty($c['extra']['u_off']) && empty($c['extra']['u_off_owner']) && strtoupper((string)($t['category'] ?? 'MARKETING')) === 'MARKETING';
        $uAsk = function_exists('wa_ru_cfg') ? (int)wa_ru_cfg($pdo)['ask_days'] : 30; $uShift = max(0, $uAsk - (function_exists('wa_mix_cfg') ? (int)wa_mix_cfg($pdo, 'wa_mix_days', 30) : 30)) * 86400;
        $uOnly = 0; $uSetIds = array_values(array_filter(array_map('intval', (array)($c['extra']['u_set'] ?? ((int)($c['extra']['u_only'] ?? 0) ? [(int)$c['extra']['u_only']] : [])))));
        if ($uFirst) { $uPct = 100; $c['extra']['u_auto'] = 1; }
        $uMixOn = (string)setting_get($pdo, 'wa_u_mix_first', '0') === '1';   // owner 17 Nov 2026: marketing goes FIRST to everybody; utility is only for the people it failed for, after marketing is finished (Module B) and for 'Start as utility' (variant R). wa_u_mix_first = 1 brings the old utility-first back
        if ($isUtil) {   // 💸 utility follow-up campaign: only people who qualify get a message, the 6 standard follow-ups take turns
            $gw = wa_camp_util_guard($pdo, $c);
            if ($gw !== '') { wa_camp_pause($pdo, $id, 'Utility safety rule — ' . $gw); $res[$id] = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'stop' => 'utility safety rule']; continue; }
            $uTs = function_exists('wa_util_pool_usable') ? wa_util_pool_usable($pdo) : []; $uT = $uTs[0] ?? null;
            if (!$uT) { $pdo->prepare("UPDATE wa_campaigns SET note = ?, last_tick = ? WHERE id = ?")->execute(['Waiting for Meta to approve the utility follow-up messages — it starts by itself.', $now, $id]); $res[$id] = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'stop' => 'waiting for approval']; continue; }
            foreach ($pdo->query("SELECT id, waba_id FROM wa_numbers")->fetchAll() as $nr) $wabaOf[(int)$nr['id']] = wa_waba_of($nr);
        }
        elseif (!$mixOn && $uPct > 0 && ((int)($c['extra']['u_tpl'] ?? 0) > 0 || !empty($c['extra']['u_auto']))) {
            $gw = wa_camp_util_guard($pdo, $c);   // 🛡 the owner's safety rule: 4%+ utility failures, Meta blocks, a re-labelled version or a number's quality drop → this campaign goes 100% marketing
            if ($gw !== '') { $c['extra']['u_pct'] = 0; $c['extra']['u_off'] = ['at' => date('Y-m-d H:i:s', $nowTs), 'why' => $gw]; $pdo->prepare("UPDATE wa_campaigns SET extra = ?, note = ? WHERE id = ?")->execute([json_encode($c['extra'], JSON_UNESCAPED_UNICODE), 'Utility switched off automatically — ' . $gw . '. Sending marketing to everyone.', $id]); wa_log($pdo, 'campaign', false, '#' . $id . ' utility switched off: ' . $gw); $uPct = 0; }
            if ($uPct > 0 && (int)($c['extra']['u_tpl'] ?? 0) > 0) { $uRow = wa_diag_row_tpl($pdo, (int)$c['extra']['u_tpl']);
                if ($uRow && strtoupper((string)$uRow['category']) === 'UTILITY' && strtoupper((string)($uRow['category_now'] ?? '')) !== 'MARKETING' && empty($uRow['relabelled_at'])) { $u1 = wa_camp_tpl($pdo, (int)$uRow['id'], true, 0); if ($u1) { if (!is_array($u1['examples'] ?? null)) $u1['examples'] = json_decode((string)($uRow['examples'] ?? ''), true) ?: []; $uTs[(int)$u1['id']] = $u1; } } }
            if ($uPct > 0 && !empty($c['extra']['u_auto']) && function_exists('wa_util_usable')) foreach (wa_util_usable($pdo, (int)$c['tpl_id']) as $u1) $uTs[(int)$u1['id']] = $u1;
            if ($uFirst && !$uTs && !$uSetIds && (string)setting_get($pdo, 'wa_u_reuse', '1') !== '0' && function_exists('wa_ru_global_usable')) { try { foreach (wa_ru_global_usable($pdo, 12) as $g1) $uTs[(int)$g1['id']] = $g1; } catch (Throwable $e) { } }   // ♻ the versions made for OTHER marketing messages are usable here too (no offers in them)
            $uTs = array_values($uTs); $uT = $uTs[0] ?? null; if ($uFirst && function_exists('wa_util_pool_usable')) { try { $uPool = wa_util_pool_usable($pdo); } catch (Throwable $e) { $uPool = []; } }
            if ($uFirst && $uSetIds) {   // the owner chose one or more utility messages for this campaign: only these; every person gets the one that fits their data (order → order message, enquiry → perfume / date message, otherwise a name-only one)
                $uTs = []; $uPool = [];
                if (!empty($c['extra']['u_set_fam']) && function_exists('wa_util_usable')) { try { foreach (wa_util_usable($pdo, (int)$c['tpl_id']) as $fu) if (!in_array((int)$fu['id'], $uSetIds, true)) $uSetIds[] = (int)$fu['id']; } catch (Throwable $e) { } }   // this message's own versions join by themselves as soon as Meta approves them
                foreach ($uSetIds as $sid) { $tt = wa_camp_tpl($pdo, $sid, true, 0); $rw = function_exists('wa_tpl_row') ? wa_tpl_row($pdo, $sid) : null; if (!$tt || !$rw || !empty($rw['relabelled_at']) || strtoupper((string)($rw['category_now'] ?? '')) === 'MARKETING') continue;
                    $exs = is_array($rw['examples'] ?? null) ? $rw['examples'] : (json_decode((string)($rw['examples'] ?? ''), true) ?: []); $lab = array_map(fn($z) => strtolower((string)$z), (array)($exs['labels'] ?? [])); if (!$lab && (int)$tt['nvars'] === 1) $lab = ['name'];
                    $tt['labels'] = $lab; $tt['pool_kind'] = in_array('order', array_map('strtolower', $lab), true) ? 'order' : ((count($lab) <= 1) ? 'open' : 'ask'); $uPool[] = $tt; }
                $uT = $uPool[0] ?? null;
            }
            if ($uPct > 0 && !$uT && !$uPool) $pdo->prepare("UPDATE wa_campaigns SET note = ? WHERE id = ? AND status = 'running'")->execute(['No utility version is approved yet (or Meta moved them to marketing) — sending the marketing message to everyone until one is approved.', $id]);
            else { foreach ($pdo->query("SELECT variant, COUNT(*) AS n FROM wa_camp_items WHERE camp_id = $id AND status = 'sent' GROUP BY variant")->fetchAll() as $vr) { $allCnt += (int)$vr['n']; if ($vr['variant'] === 'U') $uCnt += (int)$vr['n']; }
                foreach ($pdo->query("SELECT id, waba_id FROM wa_numbers")->fetchAll() as $nr) $wabaOf[(int)$nr['id']] = wa_waba_of($nr); }
        }
        $wts = array_filter(array_map('floatval', (array)($c['extra']['num_w'] ?? [])), fn($x) => $x > 0);
        if ($wts) { $ctx['w'] = []; foreach ($wts as $nid0 => $w0) if (isset($ctx['nums'][(int)$nid0])) $ctx['w'][(int)$nid0] = $w0; $ctx['wsent'] = [];
            foreach ($pdo->query("SELECT number_id, COUNT(*) AS n FROM wa_camp_items WHERE camp_id = $id AND status = 'sent' GROUP BY number_id")->fetchAll() as $nr) $ctx['wsent'][(int)$nr['number_id']] = (int)$nr['n']; }
        $resolveM = function (array $tm, array $ct, array $it, int $iid) use ($pdo, $specs, &$usedPieces) { return wa_camp_resolve_vars($pdo, (int)$tm['nvars'], $specs, $ct, (string)($it['name'] ?: $ct['name']), $iid, $usedPieces); };
        $cuLast = 0;
        while ($sent + $failed + $skipped < $quota && microtime(true) < $cDead && !$stop) {
            $ucond = '';
            if ($catUtil && $burstLeft <= 0) { if ($sent > $cuLast) { wa_cat_util_note($pdo, time(), $sent - $cuLast); $cuLast = $sent; } $poolLeft = wa_cat_util_room($pdo, time()); if ($poolLeft <= 0) { $stop = 'Utility limit: 700 an hour is reached — it continues by itself.'; break; } }
            elseif ($poolOn && $burstLeft <= 0) { $dqF = wa_dq_left($pdo, true); $poolLeft = min((int)$dqF['left'], wa_dq_items_room($pdo));
                if ($poolLeft <= 0) {   // 💸 the marketing allowance is used: the people put back by "Start as utility" still go (utility only — utility is outside the daily plan); everybody else waits
                    $rq = $uFirst ? (int)$pdo->query("SELECT COUNT(*) FROM wa_camp_items WHERE camp_id = $id AND status = 'queued' AND variant = 'R'")->fetchColumn() : 0;
                    if ($rq > 0) {   // utility has its OWN limit: wa_u_per_min messages a minute (default 60), counted over all campaigns; the marketing allowance is not touched
                        $perMin = max(5, min(1000000, (int)setting_get($pdo, 'wa_u_per_min', '100000'))); $usedMin = (int)$pdo->query("SELECT COUNT(*) FROM wa_camp_items WHERE variant = 'U' AND status = 'sent' AND sent_at >= '" . date('Y-m-d H:i:s', $nowTs - 60) . "'")->fetchColumn(); $room = $perMin - $usedMin;
                        $room = min($room, wa_cat_util_room($pdo, time()));   /* owner 19 Nov 2026, 21:05: utility never above 700 an hour, on EVERY path (these people went out with no hourly limit) */
                        if ($room > 0) { $ucond = " AND i.variant = 'R'"; $poolLeft = min(100, $room, $rq); wa_cat_util_note($pdo, time(), $poolLeft); } else { $stop = 'Utility: the limit of ' . $perMin . ' a minute is reached — it continues in a moment.'; break; } }
                    else { $stop = wa_dq_why_text($dqF); break; } } }   // the cap is counted again before every batch: several senders at once never go over it
            $take = min($burstLeft > 0 ? $fastBatch : 90, $quota - ($sent + $failed + $skipped)); if ($poolOn && $burstLeft <= 0) $take = max(1, min($take, $poolLeft));   // ⚡ 90 people per round trip to Meta (was 40)
            $pick = ($poolOn ? $pdo->query("SELECT i.id, i.status FROM wa_camp_items i LEFT JOIN wa_contacts ct ON ct.phone = i.phone LEFT JOIN wa_cust cu ON cu.phone = i.phone WHERE i.camp_id = $id AND $dueI$ucond ORDER BY CASE WHEN ct.last_in_at IS NULL THEN 3 WHEN ct.last_in_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) THEN 0 WHEN ct.last_in_at >= DATE_SUB(NOW(), INTERVAL 90 DAY) THEN 1 ELSE 2 END, (COALESCE(cu.n, 0) = 0), ct.last_in_at DESC, i.id LIMIT $take") : $pdo->query("SELECT id, status FROM wa_camp_items WHERE camp_id = $id AND $due ORDER BY id LIMIT $take"))->fetchAll();   // 📅 the best people go first: wrote in the last 30 days, then 90 days, then the rest; buyers before non-buyers inside each group, newest chat first
            if (!$pick) break;
            if ($mixOn) {   // per batch (not per person): who can carry the utility version right now - a number whose utility version was just approved joins at once, a re-labelled one drops out at once
                $plan = wa_mix_plan($pdo, $c, $ctx['nums'], $rem, $plan, false, $env); $ctx['u_nums'] = array_keys(array_filter($plan['per_number'], fn($p) => !empty($p['u']) && (int)$p['share'] > 0));
            }
            $was = []; foreach ($pick as $p) $was[(int)$p['id']] = (string)$p['status']; $in = implode(',', array_map('intval', array_keys($was)));
            $tok = 'c' . bin2hex(random_bytes(4));
            $pdo->prepare("UPDATE wa_camp_items SET status = 'sending', err = ?, sent_at = ? WHERE id IN ($in) AND status IN ('queued', 'retry')")->execute([$tok, $now]);
            $items = $pdo->prepare("SELECT * FROM wa_camp_items WHERE id IN ($in) AND status = 'sending' AND err = ?"); $items->execute([$tok]); $batch = []; $reqs = []; $rows = $items->fetchAll();
            try { wa_order_map($pdo)->prefetch(array_column($rows, 'phone')); } catch (Throwable $e) { }
            foreach ($rows as $it) {
                $iid = (int)$it['id']; $back = $was[$iid] ?? 'queued'; $isRetry = $back === 'retry'; $isRestart = (string)($it['variant'] ?? '') === 'R'; $attempt = $isRetry ? (int)$it['tries'] + 1 : max(1, (int)$it['tries']);
                $ct = wa_ensure_contact($pdo, (string)$it['phone'], (string)$it['name']);
                if ($isRestart) { $rq = $pdo->prepare("SELECT 1 FROM wa_messages WHERE phone = ? AND dir = 'out' AND mtype IN ('template', 'text') AND status IN ('delivered', 'read') AND ts >= ? LIMIT 1"); $rq->execute([(string)$it['phone'], date('Y-m-d H:i:s', $nowTs - 3 * 86400)]);
                    if ($rq->fetchColumn()) { $pdo->prepare("UPDATE wa_camp_items SET status = 'skipped', err = 'Already delivered a message of ours' WHERE id = ?")->execute([$iid]); $skipped++; continue; } }   // started again as utility: anybody delivered a message meanwhile is left alone
                if (function_exists('wa_auto_muted') && wa_auto_muted($pdo, (string)$it['phone'])) { $pdo->prepare("UPDATE wa_camp_items SET status = 'skipped', err = ? WHERE id = ?")->execute(['Just completed an order — no messages today and tomorrow', $iid]); $skipped++; continue; }   // ✅ order completed
                if (!$isRetry && (int)($c['extra']['leave_fu'] ?? 1) !== 0) {   // 🔁 leave out customers a follow-up (Autopilot / Journey) messaged in the last day (default on)
                    $fuHit = false; $fuFrom = date('Y-m-d H:i:s', $nowTs - 86400);
                    foreach (['wa_fu_ev', 'wa_wj_ev'] as $fuT) { try { $fq = $pdo->prepare("SELECT 1 FROM $fuT WHERE phone = ? AND status = 'sent' AND sent_at >= ? LIMIT 1"); $fq->execute([(string)$it['phone'], $fuFrom]); if ($fq->fetchColumn()) { $fuHit = true; break; } } catch (Throwable $e) { } }
                    if ($fuHit) { $pdo->prepare("UPDATE wa_camp_items SET status = 'skipped', err = ? WHERE id = ?")->execute(['Got a follow-up in the last day', $iid]); $skipped++; continue; }
                }
                $gapDays = max(0, isset($c['extra']['gap_days']) && $c['extra']['gap_days'] !== '' ? (int)$c['extra']['gap_days'] : (isset($c['audience']['gap_days']) && $c['audience']['gap_days'] !== '' ? (int)$c['audience']['gap_days'] : (int)setting_get($pdo, 'wa_camp_gap_days', '3')));   // this campaign's own number of days between campaigns, else the setting   // off by default (owner's choice): a customer can get campaigns any day; setting wa_camp_gap_days = 7 brings back "one per 7 days"
                $q = $pdo->prepare("SELECT COUNT(*) FROM wa_messages WHERE phone = ? AND dir = 'out' AND mtype IN ('template', 'text') AND who = 'campaign' AND " . ($isRestart ? "status IN ('delivered', 'read')" : "status <> 'failed'") . " AND ts >= ?"); $q->execute([$it['phone'], date('Y-m-d H:i:s', $nowTs - max(0, $gapDays) * 86400)]);   // started again as utility: a message that was only SENT (never delivered) does not count as "already got a campaign message"
                if ((int)$ct['optout'] === 1 || (int)($ct['camp_optout'] ?? 0) === 1) { $pdo->prepare("UPDATE wa_camp_items SET status = 'skipped', err = 'Opted out' WHERE id = ?")->execute([$iid]); $skipped++; continue; }
                if (!$isRetry && $gapDays > 0 && (int)$q->fetchColumn() > 0) { $pdo->prepare("UPDATE wa_camp_items SET status = 'skipped', err = ? WHERE id = ?")->execute(['Already got a campaign message in the last ' . $gapDays . ' days', $iid]); $skipped++; continue; }
                // 3. no paid message where it is wasted (setting wa_camp_waste_filters, default on): just bought, ignored the last 2 campaigns, Meta capped them lately
                $bDays = isset($c['extra']['bought_days']) && $c['extra']['bought_days'] !== '' ? max(0, (int)$c['extra']['bought_days']) : 10; $skIgn = isset($c['extra']['skip_ignored']) ? (int)$c['extra']['skip_ignored'] !== 0 : true; $ownRules = isset($c['extra']['bought_days']) || isset($c['extra']['skip_ignored']);   // 🎛 the campaign's own choices (wizard → Who to leave out) win over the global setting
                if (!$isRetry && ($ownRules || (string)setting_get($pdo, 'wa_camp_waste_filters', '1') === '1')) { $waste = '';
                    if ($bDays > 0) { try { $ob = wa_order_map($pdo)[(string)$it['phone']] ?? null; if ($ob && !empty($ob['last']) && strtotime((string)$ob['last']) > $nowTs - $bDays * 86400) $waste = 'Bought in the last ' . $bDays . ' days'; } catch (Throwable $e) { } }
                    if ($waste === '' && $skIgn) { $lq = $pdo->prepare("SELECT ts FROM wa_messages WHERE phone = ? AND dir = 'out' AND who = 'campaign' AND status IN ('sent', 'delivered', 'read') ORDER BY id DESC LIMIT 2"); $lq->execute([$it['phone']]); $l2 = $lq->fetchAll(PDO::FETCH_COLUMN);
                        if (count($l2) === 2) { $rq = $pdo->prepare("SELECT COUNT(*) FROM wa_messages WHERE phone = ? AND dir = 'in' AND ts > ?"); $rq->execute([$it['phone'], (string)end($l2)]); if ((int)$rq->fetchColumn() === 0) $waste = 'Ignored the last 2 campaigns'; } }
                    // (owner's rule, 5 Nov 2026) no skip for "Meta held them lately": Meta decides that itself, and a held person gets one more try 3 days later
                    // (owner's rule, 5 Nov 2026) business numbers (auto-reply) are NOT skipped any more — they get the campaign like everyone
                    if ($waste !== '') { $pdo->prepare("UPDATE wa_camp_items SET status = 'skipped', err = ? WHERE id = ?")->execute([$waste, $iid]); $skipped++; continue; }
                }
                $om = null; if ($mixOn) { try { $om = wa_order_map($pdo)[(string)$it['phone']] ?? null; } catch (Throwable $e) { } $ct['_u'] = !empty($ctx['u_nums']) && wa_mix_cheap_ok($pdo, $ct, $om, $nowTs); }
                [$nid, $why] = wa_pick_number($pdo, $ct, $ctx);
                if ($nid === 0) { $ig = $why === 'ignored every number'; $pdo->prepare("UPDATE wa_camp_items SET status = ?, err = ? WHERE id = ?")->execute([$ig ? 'skipped' : $back, $ig ? 'Ignored the messages of every number' : '', $iid]); if ($ig) $skipped++; else $stop = $why; continue; }
                $tUse = $ctx['nums'][$nid]['tm'] ?? $t; $tSent = $tUse; $variant = 'M'; $vars = null; $prevVar = (string)($it['variant'] ?? 'M') === 'U' ? 'U' : 'M';
                if ($mixOn && $prevVar === 'U' && $isRetry) {   // a retry keeps the utility version while it is still good on this number; if Meta re-labelled it meanwhile, the customer gets the marketing one
                    $pn = $plan['per_number'][$nid] ?? null;
                    if ($pn && !empty($pn['u'])) { $sv = $it['vars_json'] !== null && $it['vars_json'] !== '' ? json_decode((string)$it['vars_json'], true) : null; $uv = (is_array($sv) && (int)$it['tpl_used'] === (int)$pn['u_id']) ? $sv : wa_mix_u_vars($pdo, $pn['u'], $ct, $om, $nowTs); if (is_array($uv) && count($uv) >= count(wa_tpl_vars((string)$pn['u']['body']))) { $variant = 'U'; $tSent = $pn['u']; $vars = $uv; } }
                } elseif ($mixOn && !$isRetry) {
                    $tk = wa_mix_take($pdo, $plan, $nid, $ct, $om, $nowTs); if ($tk) { $variant = 'U'; $tSent = $tk['t']; $vars = $tk['vars']; }
                } elseif ($isUtil) {   // 💸 utility follow-up: a retry repeats the same words if that message is still usable; a new send picks the message that fits this person, or skips them
                    $sv = $it['vars_json'] !== null && $it['vars_json'] !== '' ? json_decode((string)$it['vars_json'], true) : null; $pk = null;
                    if ($isRetry && $prevVar === 'U' && is_array($sv)) foreach ($uTs as $u0) if ((int)$u0['id'] === (int)$it['tpl_used']) $pk = ['t' => $u0, 'vars' => $sv];
                    if (!$pk && !$isRetry) { $uRot = ($uRot ?? 0) + 1; $okU = array_values(array_filter($uTs, fn($u0) => in_array((string)($wabaOf[$nid] ?? ''), array_map('strval', (array)$u0['ok_wabas']), true))); $pk = $okU ? wa_util_pick($pdo, $okU, $ct, $ordDays, $nowTs, $uRot) : null; }
                    if (!$pk) { $pdo->prepare("UPDATE wa_camp_items SET status = 'skipped', err = ? WHERE id = ?")->execute([$isRetry ? 'The utility message is no longer usable' : 'Not for utility: no enquiry in the last 30 days and no order in the last ' . $ordDays . ' days', $iid]); $skipped++; continue; }
                    $variant = 'U'; $tSent = $pk['t']; $vars = $pk['vars'];
                } elseif ($uFirst && ($isRestart || (!$isRetry && $uMixOn)) && ($uTs || $uPool)) {   // 💸 utility first: this person's FIRST message is a utility one if any can be built for them; otherwise (and on every retry) they get the marketing message
                    if ($om === null) { try { $om = wa_order_map($pdo)[(string)$it['phone']] ?? null; } catch (Throwable $e) { } }
                    $uRot = ($uRot ?? 0) + 1; $wb = (string)($wabaOf[$nid] ?? ''); $ctU = ['phone' => (string)$it['phone'], 'name' => (string)($ct['name'] ?? $it['name'] ?? ''), 'optout' => 0, 'last_in_at' => $ct['last_in_at'] ?? null];
                    $okF = array_values(array_filter($uTs, fn($u0) => in_array($wb, array_map('strval', (array)$u0['ok_wabas']), true)));
                    if ($uOnly > 0 && $okF && (int)$okF[0]['nvars'] === 1) { $variant = 'U'; $tSent = $okF[0]; $vars = [function_exists('wa_first_name') ? wa_first_name((string)($ct['name'] ?? $it['name'] ?? '')) : 'ji']; }   // a chosen welcome-type message (only the name) goes to everybody
                    elseif ($okF && function_exists('wa_mix_cheap_ok') && wa_mix_cheap_ok($pdo, $ct, $om, $nowTs - $uShift)) { $uv = wa_mix_u_vars($pdo, $okF[$uRot % count($okF)], $ct, $om, $nowTs - $uShift); if (is_array($uv)) { $variant = 'U'; $tSent = $okF[$uRot % count($okF)]; $vars = $uv; } }
                    if ($variant !== 'U' && $uPool) { $okP = array_values(array_filter($uPool, fn($u0) => in_array($wb, array_map('strval', (array)$u0['ok_wabas']), true))); $pk0 = $okP ? wa_util_pick($pdo, $okP, $ctU, $ordDays, $nowTs, $uRot, $uAsk, true) : null; if ($pk0) { $variant = 'U'; $tSent = $pk0['t']; $vars = $pk0['vars']; } }
                } elseif ($uT && !$isRetry && $uMixOn && $uCnt < ($allCnt + 1) * $uPct / 100 && ($uOk = array_values(array_filter($uTs, fn($u0) => in_array((string)($wabaOf[$nid] ?? ''), array_map('strval', (array)$u0['ok_wabas']), true))))) {   // below the utility share: this person gets a utility version (they take turns) if it is allowed for them
                    if ($om === null) { try { $om = wa_order_map($pdo)[(string)$it['phone']] ?? null; } catch (Throwable $e) { } }
                    $uRot = ($uRot ?? 0) + 1; $uPick = $uOk[$uRot % count($uOk)];
                    if (function_exists('wa_mix_cheap_ok') && wa_mix_cheap_ok($pdo, $ct, $om, $nowTs)) { $uv = wa_mix_u_vars($pdo, $uPick, $ct, $om, $nowTs); if (is_array($uv)) { $variant = 'U'; $tSent = $uPick; $vars = $uv; } }
                }
                if ($isRestart && $variant !== 'U') { $pdo->prepare("UPDATE wa_camp_items SET status = 'skipped', err = 'No chosen utility message fits this person' WHERE id = ?")->execute([$iid]); $skipped++; continue; }   // started again AS utility: nobody gets marketing again here
                if ($variant === 'M') {
                    $vars = $it['vars_json'] !== null && $it['vars_json'] !== '' ? json_decode((string)$it['vars_json'], true) : null;   // a retry (or a recovered item) sends exactly the same words
                    if ($prevVar === 'U' || ((int)$it['tpl_used'] > 0 && (int)$it['tpl_used'] !== (int)$tSent['id'] && $prevVar !== 'M')) $vars = null;
                    if (!is_array($vars) || count($vars) < $tSent['nvars']) $vars = $resolveM($tSent, $ct, $it, $iid);
                }
                if ((string)setting_get($pdo, 'wa_camp_free_window', '1') === '1' && !empty($ct['last_in_at']) && strtotime((string)$ct['last_in_at']) > $nowTs - 23 * 3600 && (int)$ct['last_number_id'] > 0
                    && in_array(strtoupper((string)($tSent['header_format'] ?? '')), ['', 'TEXT'], true) && empty($tSent['buttons']) && function_exists('wa_send_text')) {
                    $vjF = json_encode($vars, JSON_UNESCAPED_UNICODE); [$okF, $resF] = wa_send_text($pdo, $ct, wa_tpl_shown($tSent, (array)$vars), 'campaign', 0);   // inside the 24-hour window a chat message costs nothing
                    if ($okF) { $pdo->prepare("UPDATE wa_camp_items SET status = 'sent', number_id = ?, wamid = ?, err = '', err_code = 0, last_status = 'sent', tries = ?, vars_json = ?, next_try = NULL, sent_at = ?, variant = 'F', tpl_used = 0 WHERE id = ?")->execute([(int)$ct['last_number_id'], (string)$resF, $attempt, $vjF, date('Y-m-d H:i:s', wa_camp_now()), $iid]); $sent++; continue; }
                }
                $extra = (array)$c['extra']; if (!isset($extra['coupon']) || $extra['coupon'] === '') foreach ($specs as $k => $sp) if ($sp['src'] === 'coupon') { $extra['coupon'] = $vars[$k] ?? ''; break; }
                if ($variant === 'U') unset($extra['coupon']);
                if (!empty($extra['expires_hours'])) $extra['expires_ms'] = ($nowTs + (int)$extra['expires_hours'] * 3600) * 1000;
                [$okReq, $req] = wa_camp_request($pdo, $tSent, $ctx['nums'][$nid], (string)($ct['wa_id'] ?: '91' . $ct['phone']), $vars, $extra);
                if (!$okReq && $variant === 'U') {   // the utility message cannot be put together for this person: marketing instead
                    $variant = 'M'; $tSent = $tUse; $vars = $resolveM($tSent, $ct, $it, $iid); $extra = (array)$c['extra']; [$okReq, $req] = wa_camp_request($pdo, $tSent, $ctx['nums'][$nid], (string)($ct['wa_id'] ?: '91' . $ct['phone']), $vars, $extra);
                }
                $vj = json_encode($vars, JSON_UNESCAPED_UNICODE); $tuId = (int)$tSent['id'] === (int)$c['tpl_id'] ? 0 : (int)$tSent['id']; if ($variant !== 'U' && strtoupper((string)($tSent['category'] ?? '')) === 'UTILITY') $tuId = (int)$tSent['id'];   /* owner 19 Nov 2026, 21:20: a message sent with a UTILITY template is marked (tpl_used) so the campaign colour line can show it in blue */
                if (!$okReq) { $pdo->prepare("UPDATE wa_camp_items SET status = 'failed', number_id = ?, err = ?, vars_json = ?, tries = ?, variant = ?, tpl_used = ? WHERE id = ?")->execute([$nid, mb_substr(trim((string)$req) !== '' ? (string)$req : 'HRMS could not build the message (not sent to Meta)', 0, 190), $vj, $attempt, $variant, $tuId, $iid]); $failed++; continue; }
                $ctx['nums'][$nid]['left']--; $ctx['nums'][$nid]['used']++; $ctx['port_left']--; $reqs[] = $req; $batch[] = [$it, $nid, $vars, $attempt, $vj, $variant, $tSent, $tuId];
            }
            if ($reqs) {
                $bt0 = microtime(true); $out = wa_http_multi($reqs); $bdur = microtime(true) - $bt0;
                if ($burstLeft > 0) {   // ⚡ steady speed: look at how this batch went (Meta refused / failed to take it), then pause before the next one
                    $badN = 0; foreach ($batch as $bi => $_b) { [$bc, $bd] = $out[$bi] ?? [0, null]; if (!($bc >= 200 && $bc < 300 && (string)($bd['messages'][0]['id'] ?? '') !== '')) $badN++; }
                    $ratio = $badN / max(1, count($batch));
                    if ($ratio >= 0.10) { $fastPause = min(3.0, max(0.5, $fastPause * 2)); $fastBatch = max(20, (int)floor($fastBatch * 0.6)); }
                    elseif ($ratio <= 0.02) { $fastPause = max(0.25, $fastPause * 0.8); $fastBatch = min(90, $fastBatch + 10); }
                    usleep((int)(min(6.0, $bdur * $fastPause) * 1000000));
                }
                foreach ($batch as $i => [$it, $nid, $vars, $attempt, $vj, $variant, $tSent, $tuId]) {
                    [$code, $d] = $out[$i] ?? [0, null]; $wamid = (string)($d['messages'][0]['id'] ?? ''); $ec = (int)($d['error']['code'] ?? 0);
                    if ($code >= 200 && $code < 300 && $wamid !== '') {
                        $pdo->prepare("UPDATE wa_camp_items SET status = 'sent', number_id = ?, wamid = ?, err = '', err_code = 0, last_status = 'sent', tries = ?, vars_json = ?, next_try = NULL, sent_at = ?, variant = ?, tpl_used = ? WHERE id = ?")->execute([$nid, $wamid, $attempt, $vj, date('Y-m-d H:i:s', wa_camp_now()), $variant, $tuId, $it['id']]);
                        wa_log_template_msg($pdo, $wamid, (string)$it['phone'], $nid, wa_tpl_shown($tSent, $vars), 'campaign'); $sent++; $allCnt++; if ($variant === 'U') $uCnt++; if (isset($ctx['wsent'])) $ctx['wsent'][$nid] = ($ctx['wsent'][$nid] ?? 0) + 1; continue;
                    }
                    $msg = mb_substr(wa_err(is_array($d) ? $d : null), 0, 190); $back = ($was[(int)$it['id']] ?? 'queued');
                    if (function_exists('wa_fail_raw')) wa_fail_raw($pdo, 'send', (string)$it['phone'], '', $ec, ['http' => $code, 'answer' => $d]);
                    if ($ec === 131048) {   // Meta's spam limit is on the NUMBER (too many of its messages were blocked / reported), not on this customer: the item goes back in the queue, the number rests for a few hours, the OTHER numbers carry on — the campaign is not paused and the customer is not marked as unreachable
                        try { setting_set($pdo, 'wa_spamblock_' . (int)$nid, date('Y-m-d H:i:s')); } catch (Throwable $e9) { }
                        $pdo->prepare("UPDATE wa_camp_items SET status = ?, err = '' WHERE id = ?")->execute([$back, $it['id']]); continue;
                    }
                    if (in_array($ec, [130429, 131056], true)) { $pdo->prepare("UPDATE wa_camp_items SET status = ?, err = '' WHERE id = ?")->execute([$back, $it['id']]); $stop = 'Meta asked us to slow down'; continue; }
                    if (in_array($ec, [131042, 132000, 132001, 132005, 132007, 132012, 132015, 132016, 190, 131031], true) || $code === 401) {
                        $pdo->prepare("UPDATE wa_camp_items SET status = ?, err = '' WHERE id = ?")->execute([$back, $it['id']]);
if ($ec === 131042) { try { setting_set($pdo, 'wa_payblock_' . (int)$nid, date('Y-m-d H:i:s')); } catch (Throwable $e9) { } }   // this number: no campaign sends for 3 hours — the other number takes everything
                                                $stop = $ec === 131042 ? 'Meta says the WhatsApp account has no payment method — add one in Meta Business settings (code 131042).' : 'Meta stopped the sending: ' . $msg; $hard = true; continue;
                    }
                    wa_unreach_note($pdo, (string)$it['phone'], (int)$ec);
                    [$plan_, $why] = wa_camp_fail_plan($ec, $attempt, $retryOn, (int)($c['extra']['retries'] ?? 3));
                    if ($plan_ === 'pause') { $pdo->prepare("UPDATE wa_camp_items SET status = ?, err = '' WHERE id = ?")->execute([$back, $it['id']]); $stop = $why; $hard = true; continue; }
                    if ($plan_ === 'skip') { $pdo->prepare("UPDATE wa_camp_items SET status = 'skipped', number_id = ?, err = ?, err_code = ?, vars_json = ?, tries = ?, variant = ?, tpl_used = ? WHERE id = ?")->execute([$nid, $why, $ec, $vj, $attempt, $variant, $tuId, $it['id']]); $skipped++; continue; }
                    if ($plan_ === 'retry') { $nt = wa_camp_next_try($pdo, $c, (string)$it['phone'], $attempt, wa_camp_now()); $pdo->prepare("UPDATE wa_camp_items SET status = 'retry', number_id = ?, err = ?, err_code = ?, vars_json = ?, tries = ?, next_try = ?, variant = ?, tpl_used = ? WHERE id = ?")->execute([$nid, $msg, $ec, $vj, $attempt, date('Y-m-d H:i:s', $nt), $variant, $tuId, $it['id']]); continue; }
                    $pdo->prepare("UPDATE wa_camp_items SET status = 'failed', number_id = ?, err = ?, err_code = ?, vars_json = ?, tries = ?, variant = ?, tpl_used = ? WHERE id = ?")->execute([$nid, $ec === 131026 ? 'Not on WhatsApp / cannot receive' : $msg, $ec, $vj, $attempt, $variant, $tuId, $it['id']]); $failed++;
                }
            }
        }
        if ($usedPieces) wa_piece_used($pdo, $usedPieces);
        if ($burstLeft > 0) { $fe = $fastMap[$id]; $fe['burst_left'] = max(0, $burstLeft - $sent); $fe['pause'] = round($fastPause, 2); $fe['batch'] = $fastBatch; wa_camp_fast_put($pdo, $id, $fe); }   // ⚡ no limit in practice (100 million); it only counts down
        if ($plan) wa_mix_save($pdo, $plan);
        $pdo->prepare("UPDATE wa_campaigns SET last_tick = ? WHERE id = ?")->execute([date('Y-m-d H:i:s', $nowTs), $id]);
        if ($stop !== '' && !empty($hard)) wa_camp_pause($pdo, $id, $stop);
        elseif ($stop !== '') $pdo->prepare("UPDATE wa_campaigns SET note = ? WHERE id = ?")->execute([mb_substr($stop, 0, 200), $id]);
        else $pdo->prepare("UPDATE wa_campaigns SET note = '' WHERE id = ? AND status = 'running'")->execute([$id]);
        if ($stop === '' && (int)$pdo->query("SELECT COUNT(*) FROM wa_camp_items WHERE camp_id = $id AND (status IN ('queued', 'sending') OR (status = 'retry' AND next_try <= '" . date('Y-m-d H:i:s', $nowTs) . "'))")->fetchColumn() === 0) $pdo->prepare("UPDATE wa_campaigns SET status = 'done', finished_at = ?, note = '' WHERE id = ? AND status = 'running'")->execute([date('Y-m-d H:i:s', $nowTs), $id]);
        if ($catUtil && $sent > $cuLast) { wa_cat_util_note($pdo, time(), $sent - $cuLast); $cuLast = $sent; }
        $hard = false; $res[$id] = ['sent' => $sent, 'failed' => $failed, 'skipped' => $skipped, 'stop' => $stop];
        if ($plan) $res[$id]['mix'] = ['u_status' => $plan['u_status'], 'target' => $plan['target'], 'achieved' => $plan['achieved'], 'per_number' => array_map(fn($p) => ['share' => $p['share'], 'state' => $p['u_state'], 'u_given' => $p['u_given'], 'elig' => $p['elig']], $plan['per_number'])];
    }
    if (!$only && microtime(true) - $t0 < 30) { try { $res['auto_submit'] = wa_tpl_autosubmit_tick($pdo); } catch (Throwable $e) { wa_log($pdo, 'template', false, 'auto-submit: ' . $e->getMessage()); } }   // keeps every message submitted to every WhatsApp account, makes alternatives when there is trouble
    return $res;
}

/** 📱 For the preview: how many of these customers go to each number (same rules as wa_pick_number): wrote to a number in the last 30 days → that number, unless they
 *  ignored $switch+ messages from it since (→ the other number); never wrote → shared by room. */
function wa_camp_num_plan(PDO $pdo, array $phones, int $switch = 2): array
{
    $lab = []; foreach ($pdo->query("SELECT id, label, display FROM wa_numbers WHERE camp_ok = 1")->fetchAll() as $n) $lab[(int)$n['id']] = (string)($n['label'] ?: $n['display'] ?: 'Number ' . $n['id']);
    $o = ['numbers' => [], 'new' => 0, 'switched' => 0]; foreach ($lab as $id => $l) $o['numbers'][$id] = ['label' => $l, 'n' => 0];
    $cut = date('Y-m-d H:i:s', time() - 30 * 86400); $switch = max(1, $switch);
    foreach (array_chunk($phones, 500) as $ch) {
        if (!$ch) continue; $in = implode(',', array_fill(0, count($ch), '?'));
        $q = $pdo->prepare("SELECT phone, last_number_id, last_in_at FROM wa_contacts WHERE phone IN ($in)"); $q->execute($ch); $ct = []; foreach ($q->fetchAll() as $r) $ct[(string)$r['phone']] = $r;
        $ig = []; $q = $pdo->prepare("SELECT m.phone, m.number_id, COUNT(*) AS n FROM wa_messages m JOIN wa_contacts c ON c.phone = m.phone WHERE m.phone IN ($in) AND m.dir = 'out' AND m.mtype = 'template' AND m.status <> 'failed' AND m.ts > COALESCE(c.last_in_at, '1970-01-01') GROUP BY m.phone, m.number_id"); $q->execute($ch);
        foreach ($q->fetchAll() as $r) $ig[(string)$r['phone']][(int)$r['number_id']] = (int)$r['n'];
        foreach ($ch as $ph) {
            $c = $ct[(string)$ph] ?? null; $last = $c ? (int)$c['last_number_id'] : 0;
            if ($last && isset($lab[$last]) && $c['last_in_at'] && (string)$c['last_in_at'] >= $cut) { if (($ig[(string)$ph][$last] ?? 0) < $switch) { $o['numbers'][$last]['n']++; continue; } $o['switched']++; continue; }
            $o['new']++;
        }
    }
    $o['numbers'] = array_values($o['numbers']); return $o;
}
/** Sends per number of one campaign, split marketing / utility / free: [['label','m','u','f']]. */
function wa_camp_by_number(PDO $pdo, int $id): array
{
    $o = []; try { $lab = []; foreach ($pdo->query("SELECT id, label, display FROM wa_numbers")->fetchAll() as $n) $lab[(int)$n['id']] = (string)($n['label'] ?: $n['display'] ?: 'Number ' . $n['id']);
        $q = $pdo->prepare("SELECT number_id, COALESCE(NULLIF(variant, ''), 'M') AS v, COUNT(*) AS n FROM wa_camp_items WHERE camp_id = ? AND status = 'sent' GROUP BY number_id, v"); $q->execute([$id]);
        foreach ($q->fetchAll() as $r) { $k = (int)$r['number_id']; if (!isset($o[$k])) $o[$k] = ['label' => $lab[$k] ?? ('Number ' . $k), 'm' => 0, 'u' => 0, 'f' => 0]; $o[$k][$r['v'] === 'U' ? 'u' : ($r['v'] === 'F' ? 'f' : 'm')] += (int)$r['n']; } } catch (Throwable $e) { }
    return array_values($o);
}
/** What one campaign achieved: delivery, replies within 2 days of each message, orders within 7 days of the send, cost. */
function wa_camp_result(PDO $pdo, array $c, array $cfg, bool $withMix = false): array
{
    $id = (int)$c['id']; $cn = wa_camp_counts($pdo, $id); $d = wa_camp_delivery($pdo, $id); $t = null; if ((int)$c['tpl_id']) { try { $t = wa_tpl_row($pdo, (int)$c['tpl_id']); } catch (Throwable $e) { } }
    $end = $c['finished_at'] ?: date('Y-m-d H:i:s', wa_camp_now()); $ordTo = strtotime((string)$end) + 7 * 86400;
    $q = $pdo->prepare("SELECT COUNT(DISTINCT i.phone) FROM wa_camp_items i JOIN wa_messages m ON m.phone = i.phone AND m.dir = 'in' AND m.ts > i.sent_at AND m.ts <= DATE_ADD(i.sent_at, INTERVAL 2 DAY) WHERE i.camp_id = ? AND i.status = 'sent' AND NOT EXISTS (SELECT 1 FROM wa_ctags gba WHERE gba.phone = i.phone AND gba.tag = 'business_autoreply')"); $q->execute([$id]); $replied = (int)$q->fetchColumn();
    $sentAt = []; $q = $pdo->prepare("SELECT phone, sent_at FROM wa_camp_items WHERE camp_id = ? AND status = 'sent'"); $q->execute([$id]); foreach ($q->fetchAll() as $r) $sentAt[(string)$r['phone']] = strtotime((string)$r['sent_at']);
    $orders = 0; $rev = 0; $cust = [];
    if ($sentAt && $c['started_at']) {
        try {
            $q = $pdo->prepare("SELECT phone, created_at, total FROM shop_orders WHERE COALESCE(tags, '') NOT LIKE '%wa-rx%' AND created_at >= ? AND phone IS NOT NULL AND phone != '' LIMIT 200000"); $q->execute([$c['started_at']]);
            foreach ($q->fetchAll() as $o) { $k = wa_key($o['phone']); $ts = strtotime((string)$o['created_at']); if (isset($sentAt[$k]) && $ts > $sentAt[$k] && $ts <= $ordTo) { $orders++; $rev += (int)round((float)$o['total']); $cust[$k] = true; } }
        } catch (PDOException $e) { }
    }
    $rate = $t && $t['category'] === 'UTILITY' && empty($t['relabelled_at']) ? (float)$cfg['rate_utility'] : (float)$cfg['rate_marketing'];
    $fq = $pdo->prepare("SELECT COUNT(*) FROM wa_camp_items WHERE camp_id = ? AND status = 'sent' AND variant = 'F'"); $fq->execute([$id]); $fSent = (int)$fq->fetchColumn();   // free chat sends (open 24-hour window)
    [$uSent, $uAsM] = wa_mix_u_counts($pdo, $id); $cost = round(($cn['sent'] - $uSent - $fSent) * $rate + ($uSent - $uAsM) * (float)$cfg['rate_utility'] + $uAsM * (float)$cfg['rate_marketing'], 2);   // a utility send counts as marketing when Meta re-labelled the message at or before the send
    $mix = null; if ($withMix) { try { $mix = wa_mix_report($pdo, $c, $cfg, true); } catch (Throwable $e) { $mix = null; } }
    return ['id' => $id, 'name' => $c['name'], 'status' => $c['status'], 'started_at' => $c['started_at'], 'total' => $cn['total'], 'sent' => $cn['sent'], 'failed' => $cn['failed'], 'skipped' => $cn['skipped'], 'queued' => $cn['queued'], 'retry' => $cn['retry'], 'delivered' => $d['delivered'], 'read' => $d['read'],
        'replied' => $replied, 'orders' => $orders, 'buyers' => count($cust), 'revenue' => $rev, 'cost' => $cost, 'cost_u' => round(($uSent - $uAsM) * (float)$cfg['rate_utility'], 2), 'cost_m' => round($cost - ($uSent - $uAsM) * (float)$cfg['rate_utility'], 2), 'u_as_m' => $uAsM, 'rate_u' => (float)$cfg['rate_utility'], 'rate_m' => (float)$cfg['rate_marketing'], 'u_off' => $c['extra']['u_off'] ?? null, 'u_pct' => (int)($c['extra']['u_pct'] ?? 0), 'by_number' => wa_camp_by_number($pdo, $id), 'sent_u' => $uSent, 'sent_m' => $cn['sent'] - $uSent - $fSent, 'sent_free' => $fSent, 'sent_paid' => $cn['sent'] - $fSent] + ($withMix ? ['mix' => $mix] : []);
}

// ---------------------------------------------------------------------------------------------------------------- campaigns: best time, suggestions
/** 💸 The campaigns' day in one card: the CURRENT BUSINESS DAY (the same day the sales side uses: it starts at the day-start time, 10:00 by default, and runs to the next one — not the
 *  last 24 hours): campaigns that sent, messages sent / delivered / read / failed, people who wrote back after a campaign message, and the money. Meta charges when a message is
 *  delivered, so money = delivered / read campaign messages × the billing rate (marketing, utility…) — an estimate (the Billing report has Meta's own figure). Remembered for 60 s. */
/** 📈 Campaign days: for each business day — what was pushed and delivered, what it cost, and what came back (queries typed "campaign" on the live board: replied, orders, revenue).
 *  Remembered for 30 minutes (a day of campaign sends is about 100,000 messages); one request recounts at a time (the others get the last copy); the page never forces a recount. */
function wa_camp_days(PDO $pdo, int $days): array
{
    $days = max(3, min(60, $days)); $ck = 'camp_days_' . $days; $hit = wa_cpc_get($pdo, $ck);
    if ($hit && $hit['age'] < 1800) return $hit['v'];
    $lk = 'wa_camp_days_lock'; try { if ($hit && (int)setting_get($pdo, $lk, '0') > time() - 90) return $hit['v']; setting_set($pdo, $lk, (string)time()); } catch (Throwable $e) { }
    // the day boundaries are the LIVE board's: each business day starts when that day's timing says (10 am, or the date's own override), so a campaign day and a live-board day are the same day
    $bound = []; try { if (function_exists('wq_day_of') && function_exists('wq_day_start') && function_exists('wq_day_add') && function_exists('wq_now')) { $t0 = wq_day_of($pdo, wq_now()); for ($i = 0; $i <= $days; $i++) { $dd = wq_day_add($t0, -$i); $bound[] = [$dd, date('Y-m-d H:i:s', (int)wq_day_start($pdo, $dd))]; } } } catch (Throwable $e) { $bound = []; }
    $dayX = function (string $col) use ($bound) { if (!$bound) return "DATE(DATE_SUB($col, INTERVAL 10 HOUR))"; $c = 'CASE'; foreach ($bound as [$dd, $st]) $c .= " WHEN $col >= '$st' THEN '$dd'"; return $c . ' END'; };   // dates and times come from our own functions, never from the request
    $R = function_exists('wab_rates') ? wab_rates($pdo) : ['marketing' => 1.09, 'utility' => 0.15];
    $from = date('Y-m-d 00:00:00', time() - ($days + 1) * 86400); $D = [];
    $blank = fn() => ['pushed' => 0, 'delivered' => 0, 'read' => 0, 'spend' => 0.0, 'queries' => 0, 'replied' => 0, 'orders' => 0, 'revenue' => 0.0];
    try {
        $q = $pdo->prepare("SELECT /*+ MAX_EXECUTION_TIME(12000) */ " . $dayX('ts') . " d, COUNT(*) n, SUM(status IN ('delivered','read')) dl, SUM(status = 'read') rd, SUM(status IN ('delivered','read') AND bill_cat IN ('utility','authentication')) u, SUM(status IN ('delivered','read') AND bill_cat = 'service') sv
            FROM wa_messages WHERE dir = 'out' AND mtype = 'template' AND who = 'campaign' AND status <> 'failed' AND ts >= ? GROUP BY d");
        $q->execute([$bound ? $bound[count($bound) - 1][1] : $from]);
        foreach ($q->fetchAll() as $r) { if ((string)$r['d'] === '') continue; $x = $D[(string)$r['d']] ?? $blank(); $dl = (int)$r['dl']; $u = (int)$r['u']; $mk = max(0, $dl - $u - (int)$r['sv']); $x['pushed'] = (int)$r['n']; $x['delivered'] = $dl; $x['read'] = (int)$r['rd']; $x['spend'] = round($mk * (float)$R['marketing'] + $u * (float)$R['utility'], 2); $D[(string)$r['d']] = $x; }
    } catch (Throwable $e) { error_log('camp_days msgs: ' . $e->getMessage()); }
    try {
        $q = $pdo->prepare("SELECT /*+ MAX_EXECUTION_TIME(12000) */ " . $dayX('q.opened_at') . " d, COUNT(*) n, SUM(COALESCE(s.answered, 0)) rp, SUM(COALESCE(s.orders, 0)) o, SUM(COALESCE(s.revenue, 0)) rv
            FROM wa_queries q JOIN wq_qtype t ON t.query_id = q.id AND t.type = 'campaign' LEFT JOIN wq_qstat s ON s.query_id = q.id WHERE q.opened_at >= ? GROUP BY d");
        $q->execute([$from]);
        foreach ($q->fetchAll() as $r) { if ((string)$r['d'] === '') continue; $x = $D[(string)$r['d']] ?? $blank(); $x['queries'] = (int)$r['n']; $x['replied'] = (int)$r['rp']; $x['orders'] = (int)$r['o']; $x['revenue'] = round((float)$r['rv'], 2); $D[(string)$r['d']] = $x; }
    } catch (Throwable $e) { error_log('camp_days queries: ' . $e->getMessage()); }
    krsort($D); $rows = []; $T = $blank();
    foreach (array_slice($D, 0, $days, true) as $d => $x) {
        foreach ($T as $k => $_) $T[$k] += $x[$k];
        $rows[] = ['day' => $d, 'pushed' => $x['pushed'], 'delivered' => $x['delivered'], 'read' => $x['read'], 'spend' => round($x['spend'], 2), 'queries' => $x['queries'], 'replied' => $x['replied'], 'orders' => $x['orders'], 'revenue' => round($x['revenue']),
            'cpq' => $x['queries'] > 0 ? round($x['spend'] / $x['queries'], 1) : null, 'cpo' => $x['orders'] > 0 ? round($x['spend'] / $x['orders'], 1) : null, 'roas' => $x['spend'] > 0 && $x['revenue'] > 0 ? round($x['revenue'] / $x['spend'], 1) : null];
    }
    $best = null; foreach ($rows as $r) if ($r['queries'] >= 3 && ($best === null || $r['revenue'] > $best['revenue'] || ($r['revenue'] === $best['revenue'] && $r['queries'] > $best['queries']))) $best = $r;
    $lean = null; foreach ($rows as $r) if ($r['queries'] >= 3 && $r['cpq'] !== null && ($lean === null || $r['cpq'] < $lean['cpq'])) $lean = $r;
    $o = ['days' => $days, 'rows' => $rows, 'total' => ['pushed' => $T['pushed'], 'delivered' => $T['delivered'], 'read' => $T['read'], 'spend' => round($T['spend']), 'queries' => $T['queries'], 'replied' => $T['replied'], 'orders' => $T['orders'], 'revenue' => round($T['revenue']),
        'cpq' => $T['queries'] > 0 ? round($T['spend'] / $T['queries'], 1) : null, 'cpo' => $T['orders'] > 0 ? round($T['spend'] / $T['orders'], 1) : null, 'roas' => $T['spend'] > 0 && $T['revenue'] > 0 ? round($T['revenue'] / $T['spend'], 1) : null,
        'delivery' => $T['pushed'] > 0 ? round(100 * $T['delivered'] / $T['pushed']) : null, 'query_rate' => $T['delivered'] > 0 ? round(100 * $T['queries'] / $T['delivered'], 2) : null],
        'best_day' => $best, 'lean_day' => $lean, 'rate' => round((float)$R['marketing'], 2), 'at' => date('Y-m-d H:i:s')];
    wa_cpc_put($pdo, $ck, $o); try { setting_set($pdo, $lk, '0'); } catch (Throwable $e) { }
    return $o;
}
/** ⏱ One business day, hour by hour: campaign messages sent / delivered, the estimated spend, and the queries generated = customers who wrote back (within 24 h) to a campaign message sent in that hour. Remembered 5 minutes. */
function wa_camp_hourly(PDO $pdo, string $day): array
{
    $ck = 'camp_hourly3_' . $day; $hit = wa_cpc_get($pdo, $ck); if ($hit && $hit['age'] < 300) return $hit['v'];
    $t0 = null; $t1 = null;
    try { if (function_exists('wq_day_start') && function_exists('wq_day_add')) { $t0 = (int)wq_day_start($pdo, $day); $t1 = (int)wq_day_start($pdo, wq_day_add($day, 1)); } } catch (Throwable $e) { }
    if (!$t0 || $t1 <= $t0) { $t0 = strtotime($day . ' 10:00:00'); $t1 = $t0 + 86400; }
    $a = date('Y-m-d H:i:s', $t0); $b = date('Y-m-d H:i:s', $t1); $R = function_exists('wab_rates') ? wab_rates($pdo) : ['marketing' => 1.09, 'utility' => 0.15];
    $H = []; for ($t = $t0; $t < $t1; $t += 3600) { $h = (int)date('G', $t); $H[$h] = ['h' => $h, 'camps' => [], 'sent' => 0, 'delivered' => 0, 'read' => 0, 'spend' => 0.0, 'queries' => 0, 'newq' => 0, 'newq_camp' => 0, 'wrote' => 0]; }
    try {
        $q = $pdo->prepare("SELECT /*+ MAX_EXECUTION_TIME(12000) */ HOUR(ts) h, COUNT(*) n, SUM(status IN ('delivered','read')) dl, SUM(status = 'read') rd, SUM(status IN ('delivered','read') AND bill_cat IN ('utility','authentication')) u, SUM(status IN ('delivered','read') AND bill_cat = 'service') sv
            FROM wa_messages WHERE dir = 'out' AND mtype = 'template' AND who = 'campaign' AND status <> 'failed' AND ts >= ? AND ts < ? GROUP BY h"); $q->execute([$a, $b]);
        foreach ($q->fetchAll() as $r) { $h = (int)$r['h']; if (!isset($H[$h])) continue; $dl = (int)$r['dl']; $u = (int)$r['u']; $mk = max(0, $dl - $u - (int)$r['sv']); $H[$h]['sent'] = (int)$r['n']; $H[$h]['dl'] = $dl; $H[$h]['delivered'] = $dl; $H[$h]['read'] = (int)$r['rd']; $H[$h]['spend'] = round($mk * (float)$R['marketing'] + $u * (float)$R['utility'], 2); }
    } catch (Throwable $e) { error_log('camp_hourly msgs: ' . $e->getMessage()); }
    $cn = []; try { foreach ($pdo->query("SELECT id, name FROM wa_campaigns ORDER BY id DESC LIMIT 400")->fetchAll() as $r) $cn[(int)$r['id']] = (string)$r['name']; } catch (Throwable $e) { }
    try {
        $q = $pdo->prepare("SELECT /*+ MAX_EXECUTION_TIME(15000) */ HOUR(i.sent_at) h, i.camp_id c, COUNT(DISTINCT i.phone) sent, COUNT(DISTINCT CASE WHEN EXISTS (SELECT 1 FROM wa_messages m WHERE m.phone = i.phone AND m.dir = 'in' AND m.ts > i.sent_at AND m.ts <= DATE_ADD(i.sent_at, INTERVAL 24 HOUR)) THEN i.phone END) rp
            FROM wa_camp_items i WHERE i.status = 'sent' AND i.sent_at >= ? AND i.sent_at < ? GROUP BY h, c"); $q->execute([$a, $b]);
        foreach ($q->fetchAll() as $r) { $h = (int)$r['h']; if (!isset($H[$h])) continue; $H[$h]['camps'][] = ['id' => (int)$r['c'], 'name' => $cn[(int)$r['c']] ?? ('#' . (int)$r['c']), 'sent' => (int)$r['sent'], 'queries' => (int)$r['rp']]; $H[$h]['queries'] += (int)$r['rp']; }
    } catch (Throwable $e) { error_log('camp_hourly queries: ' . $e->getMessage()); }
    try {   // 🔁 replies to campaign messages that were NOT sent through the campaign list (drip / recover / Lineup also write who = 'campaign'): the first message a customer wrote is credited to the hour of the last campaign message he got in the 24 h before it (owner, 21 Nov: several hours showed no queries)
        $until = date('Y-m-d H:i:s', min($t1 + 86400, time()));
        $q = $pdo->prepare("SELECT /*+ MAX_EXECUTION_TIME(14000) */ HOUR(x.ls) h, COUNT(DISTINCT x.phone) n FROM (SELECT i.phone, (SELECT MAX(o.ts) FROM wa_messages o WHERE o.phone = i.phone AND o.dir = 'out' AND o.who = 'campaign' AND o.ts < i.ts AND o.ts >= DATE_SUB(i.ts, INTERVAL 24 HOUR)) ls FROM (SELECT phone, MIN(ts) ts FROM wa_messages WHERE dir = 'in' AND ts >= ? AND ts < ? GROUP BY phone) i) x WHERE x.ls >= ? AND x.ls < ? GROUP BY h"); $q->execute([$a, $until, $a, $b]);
        foreach ($q->fetchAll() as $r) { $h = (int)$r['h']; if (isset($H[$h]) && (int)$r['n'] > $H[$h]['queries']) $H[$h]['queries'] = (int)$r['n']; }
    } catch (Throwable $e) { error_log('camp_hourly replies: ' . $e->getMessage()); }
    try {   // 🔎 the NEW queries that opened in each hour (any type; complaints and order-status chats are not in the ledger) and the customers who wrote in that hour
        $q = $pdo->prepare("SELECT /*+ MAX_EXECUTION_TIME(12000) */ HOUR(opened_at) h, COUNT(*) n, SUM(src = 'campaign') c FROM wa_queries WHERE opened_at >= ? AND opened_at < ? GROUP BY h"); $q->execute([$a, $b]);
        foreach ($q->fetchAll() as $r) { $h = (int)$r['h']; if (isset($H[$h])) { $H[$h]['newq'] = (int)$r['n']; $H[$h]['newq_camp'] = (int)$r['c']; } }
        $q = $pdo->prepare("SELECT /*+ MAX_EXECUTION_TIME(12000) */ HOUR(ts) h, COUNT(DISTINCT phone) n FROM wa_messages WHERE dir = 'in' AND ts >= ? AND ts < ? GROUP BY h"); $q->execute([$a, $b]);
        foreach ($q->fetchAll() as $r) { $h = (int)$r['h']; if (isset($H[$h])) $H[$h]['wrote'] = (int)$r['n']; }
    } catch (Throwable $e) { error_log('camp_hourly newq: ' . $e->getMessage()); }
    $rows = []; $T = ['sent' => 0, 'delivered' => 0, 'spend' => 0.0, 'queries' => 0, 'newq' => 0, 'newq_camp' => 0, 'wrote' => 0]; $best = null;
    foreach ($H as $r) { usort($r['camps'], fn($x, $y) => $y['sent'] <=> $x['sent']); $r['cpq'] = $r['queries'] > 0 && $r['spend'] > 0 ? round($r['spend'] / $r['queries'], 1) : null; foreach ($T as $k => $_) $T[$k] += $r[$k]; if ($r['queries'] >= 3 && $r['cpq'] !== null && ($best === null || $r['cpq'] < $best)) $best = $r['cpq']; $rows[] = $r; }
    $o = ['day' => $day, 'rows' => $rows, 'total' => ['sent' => $T['sent'], 'delivered' => $T['delivered'], 'spend' => round($T['spend']), 'queries' => $T['queries'], 'newq' => $T['newq'], 'newq_camp' => $T['newq_camp'], 'wrote' => $T['wrote'], 'cpq' => $T['queries'] > 0 && $T['spend'] > 0 ? round($T['spend'] / $T['queries'], 1) : null], 'best_cpq' => $best, 'rate' => round((float)$R['marketing'], 2), 'from' => $a, 'to' => $b, 'at' => date('Y-m-d H:i:s')];
    wa_cpc_put($pdo, $ck, $o); return $o;
}
/** 🧭 IDEAL DAY — QUERY: Shout queries (the +1 / − the team enters on Assign Queries, stored as "scout") and Query orders, hour by hour against an ideal built from the last 30 days.
 *  Ideal at an hour = the day target × the share of the day that was usually done by that hour (learned from history). Setting query_ideal = {shout, orders, sunday %}. */
function wa_query_ideal_cfg(PDO $pdo): array
{
    $d = ['shout' => 900, 'orders' => 200, 'sunday' => 75]; $j = json_decode((string)setting_get($pdo, 'query_ideal', ''), true);
    if (is_array($j)) { foreach (['shout', 'orders'] as $k) if (isset($j[$k]) && (int)$j[$k] > 0) $d[$k] = (int)$j[$k]; if (isset($j['sunday']) && (int)$j['sunday'] >= 10 && (int)$j['sunday'] <= 200) $d['sunday'] = (int)$j['sunday']; $d['at'] = (string)($j['at'] ?? ''); $d['by'] = (string)($j['by'] ?? ''); }
    return $d;
}
/** The learned shape: cumulative % of the day done by the END of each of the 24 hours (hour 0 = the day start), for Shout queries and for Query orders. Kept 6 hours. Falls back to the shape found in Nov 2026. */
function wa_query_shape(PDO $pdo): array
{
    $hit = wa_cpc_get($pdo, 'qshape2'); if ($hit && $hit['age'] < 21600) return $hit['v'];
    $out = ['shout' => [10.6, 21.1, 31.5, 41.8, 50.9, 56.8, 60.9, 64.7, 68.6, 72.6, 77, 81.6, 88.1, 91.6, 95.3, 95.3, 95.3, 96, 96, 96.3, 96.5, 98.7, 99.3, 100], 'orders' => [5.6, 12.6, 20.7, 29.6, 38, 45.3, 51.7, 58.2, 64.4, 70.8, 76.2, 81.9, 86.9, 91.2, 94.2, 95.1, 95.5, 95.7, 95.9, 96, 96.5, 97.3, 98.3, 100], 'days' => 0, 'avg_orders' => 181, 'avg_shout' => 810, 'learned' => false];
    try {
        $today = date('Y-m-d'); $from = date('Y-m-d', strtotime('-30 days')); $D = [];
        $S = function ($day) use ($pdo) { return (int)substr(function_exists('day_start_for') ? day_start_for($pdo, $day) : '10:00', 0, 2); };
        for ($t = strtotime($from); $t < strtotime($today); $t += 86400) { $k = date('Y-m-d', $t); $D[$k] = ['sc' => array_fill(0, 24, 0), 'qo' => array_fill(0, 24, 0), 'S' => $S($k), 'scT' => 0]; }
        $q = $pdo->prepare("SELECT query_date, HOUR(created_at) h, SUM(delta) n FROM employee_query_log WHERE kind = 'scout' AND query_date >= ? AND query_date < ? GROUP BY query_date, HOUR(created_at)"); $q->execute([$from, $today]);
        foreach ($q->fetchAll() as $r) { $k = (string)$r['query_date']; if (isset($D[$k])) $D[$k]['sc'][((int)$r['h'] - $D[$k]['S'] + 24) % 24] += (int)$r['n']; }
        $q = $pdo->prepare("SELECT query_date, SUM(scout_count) n FROM employee_queries WHERE query_date >= ? AND query_date < ? GROUP BY query_date"); $q->execute([$from, $today]); foreach ($q->fetchAll() as $r) if (isset($D[(string)$r['query_date']])) $D[(string)$r['query_date']]['scT'] = (int)$r['n'];
        $biz = function ($ts) use ($S) { $k = date('Y-m-d', $ts); if ((int)date('G', $ts) < $S($k)) $k = date('Y-m-d', strtotime($k . ' -1 day')); return $k; };
        // 📞 owner (25 Nov 2026): the queries are LIVE now (nobody types +1 any more), so those days are learned from the fresh queries the team got (the Query-card count), not from the typed ones
        try { $cut = function_exists('wq_cutover_date') ? (string)wq_cutover_date($pdo) : ''; $LV = [];
            $q = $pdo->prepare("SELECT q.opened_at FROM wa_queries q LEFT JOIN wq_qtype t ON t.query_id = q.id WHERE q.opened_at >= ? AND q.emp_id > 0 AND COALESCE(t.type, 'unclear') NOT IN ('campaign', 'community')"); $q->execute([$from . ' 00:00:00']);
            foreach ($q->fetchAll(PDO::FETCH_NUM) as $r) { $ts = strtotime((string)$r[0]); $k = $biz($ts); if (!isset($D[$k])) continue; if (!isset($LV[$k])) $LV[$k] = array_fill(0, 24, 0); $LV[$k][((int)date('G', $ts) - $D[$k]['S'] + 24) % 24]++; }
            foreach ($LV as $k => $lv) if (($cut !== '' && $k >= $cut) || array_sum($lv) > array_sum($D[$k]['sc'])) { $D[$k]['sc'] = $lv; $D[$k]['scT'] = array_sum($lv); }
        } catch (Throwable $e) { error_log('query shape live: ' . $e->getMessage()); }
        $q = $pdo->prepare("SELECT o.created_at FROM shop_orders o LEFT JOIN order_allocations al ON al.source = o.store_key AND al.order_id = CAST(o.shopify_id AS CHAR) COLLATE utf8mb4_unicode_ci WHERE o.created_at >= ? AND o.total > 0 AND (o.tags IS NULL OR o.tags NOT LIKE '%cancel%') AND COALESCE(NULLIF(al.order_type, ''), CASE WHEN o.tags LIKE '%campaign%' THEN 'campaign' WHEN o.tags LIKE '%query%' THEN 'query' ELSE '' END) = 'query'"); $q->execute([$from . ' 00:00:00']);
        foreach ($q->fetchAll() as $r) { $ts = strtotime((string)$r['created_at']); $k = $biz($ts); if (isset($D[$k])) $D[$k]['qo'][((int)date('G', $ts) - $D[$k]['S'] + 24) % 24]++; }
        try { $q = $pdo->prepare("SELECT order_date FROM manual_orders WHERE order_date >= ? AND order_type = 'query'"); $q->execute([$from . ' 00:00:00']); foreach ($q->fetchAll() as $r) { $ts = strtotime((string)$r['order_date']); $k = $biz($ts); if (isset($D[$k])) $D[$k]['qo'][((int)date('G', $ts) - $D[$k]['S'] + 24) % 24]++; } } catch (Throwable $e) { }
        $avg = function (string $f, callable $ok) use ($D) { $acc = array_fill(0, 24, 0.0); $n = 0; $tot = 0; foreach ($D as $x) { $a = $x[$f]; $sm = array_sum($a); if ($sm <= 0 || !$ok($x)) continue; $c = 0; for ($i = 0; $i < 24; $i++) { $c += $a[$i]; $acc[$i] += $c / $sm; } $n++; $tot += $sm; } return $n >= 5 ? ['cum' => array_map(function ($v) use ($n) { return round(100 * $v / $n, 1); }, $acc), 'n' => $n, 'avg' => (int)round($tot / $n)] : null; };
        $o = $avg('qo', function ($x) { return true; }); $sh = $avg('sc', function ($x) { return array_sum($x['sc']) > 0 && array_sum($x['sc']) >= 0.7 * max(1, $x['scT']); });
        if ($o) { $out['orders'] = $o['cum']; $out['avg_orders'] = $o['avg']; $out['days'] = $o['n']; $out['learned'] = true; } if ($sh) { $out['shout'] = $sh['cum']; $out['avg_shout'] = $sh['avg']; $out['learned'] = true; }
    } catch (Throwable $e) { error_log('query shape: ' . $e->getMessage()); }
    wa_cpc_put($pdo, 'qshape2', $out); return $out;
}
function wa_query_ideal(PDO $pdo, string $day): array
{
    $ck = 'qideal2_' . $day; $hit = wa_cpc_get($pdo, $ck); if ($hit && $hit['age'] < 25) return $hit['v'];
    $cfg = wa_query_ideal_cfg($pdo); $shape = wa_query_shape($pdo); $st = function_exists('day_start_for') ? day_start_for($pdo, $day) : '10:00'; if (!preg_match('/^\d{2}:\d{2}$/', $st)) $st = '10:00';
    $t0 = strtotime($day . ' ' . $st . ':00'); $t1 = $t0 + 86400; $now = time(); $S = (int)substr($st, 0, 2); $sun = (int)date('w', strtotime($day)) === 0; $f = $sun ? $cfg['sunday'] / 100 : 1.0;
    $tgt = ['shout' => (int)round($cfg['shout'] * $f), 'orders' => (int)round($cfg['orders'] * $f)];
    $sc = array_fill(0, 24, 0); $logged = 0;
    try { $q = $pdo->prepare("SELECT HOUR(created_at) h, SUM(delta) n FROM employee_query_log WHERE kind = 'scout' AND query_date = ? GROUP BY HOUR(created_at)"); $q->execute([$day]); foreach ($q->fetchAll() as $r) { $sc[((int)$r['h'] - $S + 24) % 24] += (int)$r['n']; $logged += (int)$r['n']; } } catch (Throwable $e) { }
    $earlier = 0; try { $q = $pdo->prepare("SELECT COALESCE(SUM(scout_count), 0) FROM employee_queries WHERE query_date = ?"); $q->execute([$day]); $earlier = max(0, (int)$q->fetchColumn() - $logged); } catch (Throwable $e) { } $sc[0] += $earlier;   // counts entered without a time count from the start of the day
    $qo = array_fill(0, 24, 0); $a = date('Y-m-d H:i:s', $t0); $b = date('Y-m-d H:i:s', $t1);
    try { $q = $pdo->prepare("SELECT o.created_at FROM shop_orders o LEFT JOIN order_allocations al ON al.source = o.store_key AND al.order_id = CAST(o.shopify_id AS CHAR) COLLATE utf8mb4_unicode_ci WHERE o.created_at >= ? AND o.created_at < ? AND o.total > 0 AND (o.tags IS NULL OR o.tags NOT LIKE '%cancel%') AND COALESCE(NULLIF(al.order_type, ''), CASE WHEN o.tags LIKE '%campaign%' THEN 'campaign' WHEN o.tags LIKE '%query%' THEN 'query' ELSE '' END) = 'query'"); $q->execute([$a, $b]); foreach ($q->fetchAll() as $r) { $i = (int)floor((strtotime((string)$r['created_at']) - $t0) / 3600); if ($i >= 0 && $i < 24) $qo[$i]++; } } catch (Throwable $e) { error_log('query ideal orders: ' . $e->getMessage()); }
    try { $q = $pdo->prepare("SELECT order_date FROM manual_orders WHERE order_date >= ? AND order_date < ? AND order_type = 'query'"); $q->execute([$a, $b]); foreach ($q->fetchAll() as $r) { $i = (int)floor((strtotime((string)$r['order_date']) - $t0) / 3600); if ($i >= 0 && $i < 24) $qo[$i]++; } } catch (Throwable $e) { }
    // 📞 owner (25 Nov 2026): the card stood at 0 all day, because it read only the +1 the team used to type. Queries are live now: the fresh queries the team got in each hour
    // (the same count as the Query card and the "Fresh queries through the day" chart: campaign / community left out). Days before the switch keep the typed counts.
    $src = 'typed'; try { $lv = array_fill(0, 24, 0);
        $q = $pdo->prepare("SELECT FLOOR(TIMESTAMPDIFF(MINUTE, ?, q.opened_at) / 60) h, COUNT(*) n FROM wa_queries q LEFT JOIN wq_qtype t ON t.query_id = q.id WHERE q.opened_at >= ? AND q.opened_at < ? AND q.emp_id > 0 AND COALESCE(t.type, 'unclear') NOT IN ('campaign', 'community') GROUP BY h"); $q->execute([$a, $a, $b]);
        foreach ($q->fetchAll() as $r) { $i = (int)$r['h']; if ($i >= 0 && $i < 24) $lv[$i] = (int)$r['n']; }
        $cut = function_exists('wq_cutover_date') ? (string)wq_cutover_date($pdo) : '';
        if (($cut !== '' && $day >= $cut) || array_sum($lv) > array_sum($sc)) { $sc = $lv; $src = 'live'; }
    } catch (Throwable $e) { error_log('query ideal live: ' . $e->getMessage()); }
    $idl = function (string $k, float $hrs) use ($shape, $tgt) { $c = $shape[$k]; $i = (int)floor($hrs); $prev = $i > 0 ? (float)$c[$i - 1] : 0.0; $cur = (float)$c[min(23, $i)]; $pct = $hrs >= 24 ? 100.0 : $prev + ($cur - $prev) * ($hrs - $i); return (int)round($tgt[$k] * $pct / 100); };
    $cs = 0; $co = 0; $hourly = []; $cumS = []; $cumO = [];
    for ($i = 0; $i < 24; $i++) { $cs += $sc[$i]; $co += $qo[$i]; $cumS[$i] = $cs; $cumO[$i] = $co; }
    $nowH = max(0, min(24, ($now - $t0) / 3600));
    for ($i = 0; $i < 24; $i++) { $ts = $t0 + $i * 3600; $past = $ts <= $now; $cur = $past && $now < $ts + 3600; $ref = $cur ? $nowH : $i + 1;
        $hourly[] = ['t' => date('H:i', $ts), 'upto' => date('Y-m-d H:i:s', min($ts + 3600, $now)), 'past' => $past, 'cur' => $cur, 'ideal' => ['shout' => $idl('shout', $ref), 'orders' => $idl('orders', $ref)], 'actual' => $past ? ['shout' => $cumS[$i], 'orders' => $cumO[$i]] : null]; }
    $pct = fn($x, $y) => $y > 0 ? (int)round(100 * ($x - $y) / $y) : null; $ci = (int)max(0, min(23, floor($nowH - 1e-9))); $isRun = $now >= $t0 && $now < $t1;
    $actS = $isRun ? $cumS[$ci] : ($now >= $t1 ? $cumS[23] : 0); $actO = $isRun ? $cumO[$ci] : ($now >= $t1 ? $cumO[23] : 0); $iS = $idl('shout', $isRun ? $nowH : 24); $iO = $idl('orders', $isRun ? $nowH : 24);
    $o = ['day' => $day, 'src' => $src, 'from' => $a, 'to' => $b, 'now' => date('Y-m-d H:i:s', $now), 'cfg' => $cfg, 'targets' => $tgt, 'sunday' => $sun, 'hourly' => $hourly,
        'so_far' => ['actual' => ['shout' => $actS, 'orders' => $actO, 'ratio' => $actS > 0 ? round(100 * $actO / $actS, 1) : null], 'ideal' => ['shout' => $iS, 'orders' => $iO, 'ratio' => $iS > 0 ? round(100 * $iO / $iS, 1) : null], 'dev' => ['shout' => $pct($actS, $iS), 'orders' => $pct($actO, $iO)]],
        'history' => ['days' => $shape['days'], 'avg_orders' => $shape['avg_orders'], 'avg_shout' => $shape['avg_shout'], 'learned' => $shape['learned']], 'at' => date('Y-m-d H:i:s')];
    $hrsLeft = max(0.1, ($t1 - min($now, $t1)) / 3600); if ($isRun) { $fS = $iS > 0 ? $actS / $iS : 1; $fO = $iO > 0 ? $actO / $iO : 1; $o['projection'] = ['shout' => (int)round($actS + max(0, $tgt['shout'] - $iS) * $fS), 'orders' => (int)round($actO + max(0, $tgt['orders'] - $iO) * $fO)]; $o['need_per_hour'] = ['shout' => (int)ceil(max(0, $tgt['shout'] - $actS) / $hrsLeft), 'orders' => (int)ceil(max(0, $tgt['orders'] - $actO) / $hrsLeft)]; }
    wa_cpc_put($pdo, $ck, $o); return $o;
}
/** 🎯 Orders plan from ONE number: the owner writes the day's total orders (e.g. 230); the night (12 AM → 10 AM) takes about 30 (setting camp_ideal_night_orders, 0 = off: keep the saved rows)
 *  and the rest is spread over 10 AM → 12 AM in the owner's own daily shape (slow morning, heavy 3–9 PM, easing after 10 PM). Replies follow the orders (same replies per order as the day total);
 *  spend keeps the owner's rows. Gives a checkpoint for every hour. */
function wa_camp_ideal_night(array $cfg, int $night): array
{
    $T = (int)($cfg['orders'] ?? 0); if ($night <= 0 || $T <= $night || empty($cfg['rows'])) return $cfg;
    $hrs = function (string $t): float { [$h, $m] = array_map('intval', explode(':', $t)); return (((($h * 60 + $m) - 600) % 1440 + 1440) % 1440) / 60.0; };   // hours after the 10 AM day start
    $pts = [[0.0, 0.0]]; foreach ($cfg['rows'] as $r) { $h = $hrs($r['t']); if ($h <= 0) $h = 24.0; $pts[] = [$h, (float)$r['spend']]; } $pts[] = [24.0, (float)$cfg['spend']]; usort($pts, fn($x, $y) => $x[0] <=> $y[0]);
    $sp = function (float $h) use ($pts): int { $pv = $pts[0]; foreach ($pts as $q) { if ($h <= $q[0]) { $f = ($q[0] - $pv[0]) > 0 ? ($h - $pv[0]) / ($q[0] - $pv[0]) : 1; return (int)round($pv[1] + ($q[1] - $pv[1]) * $f); } $pv = $q; } return (int)round($pv[1]); };
    $w = [8, 7, 8, 7, 8, 14, 13, 15, 15, 15, 15, 13, 12, 7];   // 10–11 AM … 11 PM–12 AM
    $nw = [6, 4, 3, 2, 2, 2, 2, 2, 2, 3];                      // 12–1 AM … 9–10 AM
    $day = $T - $night; $ws = array_sum($w); $ns = array_sum($nw); $R = (float)$cfg['replies']; $rows = [];
    for ($i = 0; $i < 24; $i++) {   // checkpoint i = the end of hour i+1 after 10 AM (11:00 … 09:00, then 10:00)
        $o = $i < 14 ? (int)round($day * array_sum(array_slice($w, 0, $i + 1)) / $ws) : $day + (int)round($night * array_sum(array_slice($nw, 0, $i - 13)) / $ns);
        $rows[] = ['t' => sprintf('%02d:00', (11 + $i) % 24), 'spend' => $sp((float)($i + 1)), 'replies' => (int)round($R * $o / $T), 'orders' => $o];
    }
    array_pop($rows);   // the last checkpoint (10 AM) is the day total
    $cfg['rows'] = $rows; $cfg['night_orders'] = $night; $cfg['auto'] = true;
    return $cfg;
}
/** 🎯 The owner's ideal day (cumulative spend / replies / orders at fixed times) — setting camp_ideal. Defaults: day ₹79,018 · 3,400 replies · 170 orders, 5 PM = ₹25,000 / 65 orders. */
function wa_camp_ideal_cfg(PDO $pdo): array
{
    $d = ['spend' => 79018, 'replies' => 3400, 'orders' => 170, 'rows' => [['t' => '15:00', 'spend' => 17000, 'replies' => 800, 'orders' => 38], ['t' => '17:00', 'spend' => 25000, 'replies' => 1200, 'orders' => 65], ['t' => '19:00', 'spend' => 38000, 'replies' => 1850, 'orders' => 95], ['t' => '21:00', 'spend' => 52000, 'replies' => 2450, 'orders' => 125], ['t' => '23:00', 'spend' => 64000, 'replies' => 2950, 'orders' => 150], ['t' => '01:00', 'spend' => 73000, 'replies' => 3250, 'orders' => 164]], 'at' => '', 'by' => ''];
    $nt = (int)setting_get($pdo, 'camp_ideal_night_orders', '30');
    $j = json_decode((string)setting_get($pdo, 'camp_ideal', ''), true); if (!is_array($j) || empty($j['rows'])) return wa_camp_ideal_night($d, $nt);
    $rows = []; foreach ((array)$j['rows'] as $r) { if (!is_array($r) || !preg_match('/^\d{2}:\d{2}$/', (string)($r['t'] ?? ''))) continue; $rows[] = ['t' => (string)$r['t'], 'spend' => max(0, (int)($r['spend'] ?? 0)), 'replies' => max(0, (int)($r['replies'] ?? 0)), 'orders' => max(0, (int)($r['orders'] ?? 0))]; }
    return wa_camp_ideal_night(['spend' => max(0, (int)($j['spend'] ?? $d['spend'])), 'replies' => max(0, (int)($j['replies'] ?? $d['replies'])), 'orders' => max(0, (int)($j['orders'] ?? $d['orders'])), 'rows' => $rows ?: $d['rows'], 'at' => (string)($j['at'] ?? ''), 'by' => (string)($j['by'] ?? '')], $nt);
}
/** 🎯 Ideal vs actual for one business day: the cumulative spend / replies (queries typed Campaign) / Campaign orders at each checkpoint, a status, a plain-words analysis and the day-end projection. Remembered 3 minutes. */
function wa_camp_ideal(PDO $pdo, string $day): array
{
    $ck = 'camp_ideal14_' . $day; $hit = wa_cpc_get($pdo, $ck); if ($hit && $hit['age'] < 25) return $hit['v'];
    $cfg = wa_camp_ideal_cfg($pdo); $t0 = null; $t1 = null;
    try { if (function_exists('wq_day_start') && function_exists('wq_day_add')) { $t0 = (int)wq_day_start($pdo, $day); $t1 = (int)wq_day_start($pdo, wq_day_add($day, 1)); } } catch (Throwable $e) { }
    // the ideal day runs 12 noon → 12 noon (setting camp_ideal_start, default 12:00) — not the 10 AM business day of the other boxes
    // owner (16 Nov): the ideal day follows the business day again — it starts at 10 AM (the same day start as every other box), so the Campaign orders here match the count on top
    $st = function_exists('day_start_for') ? (string)day_start_for($pdo, $day) : '10:00'; if (!preg_match('/^\d{2}:\d{2}$/', $st)) $st = '10:00';
    $t0 = strtotime($day . ' ' . $st . ':00'); $t1 = $t0 + 86400; if (time() < $t0 && $day >= date('Y-m-d')) { $t0 -= 86400; $t1 -= 86400; }   // before noon: the day that is still running
    $a = date('Y-m-d H:i:s', $t0); $b = date('Y-m-d H:i:s', $t1); $now = time(); $R = function_exists('wab_rates') ? wab_rates($pdo) : ['marketing' => 1.09, 'utility' => 0.15];
    // 🕐 the rows follow the CLOCK hours: the first row runs from the day's start to the next full hour (12:25 → 1:00 PM), then 1–2, 2–3 … (so at 7:13 PM the row 7–8 PM is the running one); keyed by 'Y-m-d H' so two different days' same hour never mix
    $H = []; { $ws = $t0; while ($ws < $t1) { $we = min($t1, strtotime(date('Y-m-d H:00:00', $ws) . ' +1 hour')); $H[date('Y-m-d H', $ws)] = ['t' => $ws, 'e' => $we, 'spend' => 0.0, 'sent' => 0, 'dl' => 0, 'replies' => 0, 'orders' => 0]; $ws = $we; } }
    try {   // spend (estimate: delivered × rate) and messages, by hour
        $q = $pdo->prepare("SELECT /*+ MAX_EXECUTION_TIME(12000) */ DATE_FORMAT(ts, '%Y-%m-%d %H') h, COUNT(*) n, SUM(status IN ('delivered','read')) dl, SUM(status IN ('delivered','read') AND bill_cat IN ('utility','authentication')) u, SUM(status IN ('delivered','read') AND bill_cat = 'service') sv FROM wa_messages WHERE dir = 'out' AND mtype = 'template' AND who = 'campaign' AND status <> 'failed' AND ts >= ? AND ts < ? GROUP BY h"); $q->execute([$a, $b]);
        foreach ($q->fetchAll() as $r) { $h = (string)$r['h']; if (!isset($H[$h])) continue; $dl = (int)$r['dl']; $u = (int)$r['u']; $H[$h]['spend'] = max(0, $dl - $u - (int)$r['sv']) * (float)$R['marketing'] + $u * (float)$R['utility']; $H[$h]['dl'] = $dl; $H[$h]['sent'] = (int)$r['n']; }
    } catch (Throwable $e) { error_log('camp_ideal spend: ' . $e->getMessage()); }
    $dripDl = 0;
    try {   // 🔁 the 7-Day Drip messages delivered in the same hour (they are sent as follow-ups, not as a campaign): added to Delivered and Spend so it is the exact total of campaigns + drip
        $q = $pdo->prepare("SELECT wamid FROM wa_drip_ev WHERE status = 'sent' AND wamid <> '' AND at >= ? AND at < ?"); $q->execute([date('Y-m-d H:i:s', $t0 - 7200), date('Y-m-d H:i:s', $t1 + 7200)]); $ids = $q->fetchAll(PDO::FETCH_COLUMN);
        foreach (array_chunk($ids, 800) as $ch) {
            $q = $pdo->prepare("SELECT DATE_FORMAT(ts, '%Y-%m-%d %H') h, COUNT(*) dl, SUM(bill_cat IN ('utility','authentication')) u, SUM(bill_cat = 'service') sv FROM wa_messages WHERE wamid IN (" . implode(',', array_fill(0, count($ch), '?')) . ") AND status IN ('delivered', 'read') AND ts >= ? AND ts < ? GROUP BY h"); $q->execute(array_merge($ch, [$a, $b]));
            foreach ($q->fetchAll() as $r) { $h = (string)$r['h']; if (!isset($H[$h])) continue; $H[$h]['dl'] += (int)$r['dl']; $dripDl += (int)$r['dl']; $u = (int)$r['u']; $H[$h]['spend'] += max(0, (int)$r['dl'] - $u - (int)$r['sv']) * (float)$R['marketing'] + $u * (float)$R['utility']; }
        }
    } catch (Throwable $e) { error_log('camp_ideal drip: ' . $e->getMessage()); }
    $bulkDl = 0;
    try {   // 📨 owner (28 Nov 2026): the bulk sends from Chats → Select chats (wa_bulk_log) delivered in the same hour: added to Delivered and Spend too (they are paid messages like a campaign)
        $q = $pdo->prepare("SELECT wamid FROM wa_bulk_log WHERE at >= ? AND at < ?"); $q->execute([date('Y-m-d H:i:s', $t0 - 7200), date('Y-m-d H:i:s', $t1 + 7200)]); $ids = $q->fetchAll(PDO::FETCH_COLUMN);
        foreach (array_chunk($ids, 800) as $ch) {
            $q = $pdo->prepare("SELECT DATE_FORMAT(ts, '%Y-%m-%d %H') h, COUNT(*) dl, SUM(bill_cat IN ('utility','authentication')) u, SUM(bill_cat = 'service') sv FROM wa_messages WHERE wamid IN (" . implode(',', array_fill(0, count($ch), '?')) . ") AND status IN ('delivered', 'read') AND ts >= ? AND ts < ? GROUP BY h"); $q->execute(array_merge($ch, [$a, $b]));
            foreach ($q->fetchAll() as $r) { $h = (string)$r['h']; if (!isset($H[$h])) continue; $H[$h]['dl'] += (int)$r['dl']; $bulkDl += (int)$r['dl']; $u = (int)$r['u']; $H[$h]['spend'] += max(0, (int)$r['dl'] - $u - (int)$r['sv']) * (float)$R['marketing'] + $u * (float)$R['utility']; }
        }
    } catch (Throwable $e) { /* no bulk send yet: the table is made by the first one */ }
    try {   // replies = queries typed Campaign on the live board, by the hour they opened
        $q = $pdo->prepare("SELECT /*+ MAX_EXECUTION_TIME(12000) */ DATE_FORMAT(q.opened_at, '%Y-%m-%d %H') h, COUNT(*) n FROM wa_queries q JOIN wq_qtype t ON t.query_id = q.id AND t.type = 'campaign' WHERE q.opened_at >= ? AND q.opened_at < ? GROUP BY h"); $q->execute([$a, $b]);
        foreach ($q->fetchAll() as $r) { $h = (string)$r['h']; if (isset($H[$h])) $H[$h]['replies'] = (int)$r['n']; }
    } catch (Throwable $e) { error_log('camp_ideal replies: ' . $e->getMessage()); }
    try {   // Campaign orders: Shopify / WhatsApp manual orders typed Campaign + the quick entries typed Campaign
        $q = $pdo->prepare("SELECT /*+ MAX_EXECUTION_TIME(12000) */ DATE_FORMAT(o.created_at, '%Y-%m-%d %H') h, COUNT(*) n FROM shop_orders o LEFT JOIN order_allocations al ON al.source = o.store_key AND al.order_id = CAST(o.shopify_id AS CHAR) WHERE o.created_at >= ? AND o.created_at < ? AND o.total > 0 AND (o.tags IS NULL OR o.tags NOT LIKE '%cancel%') AND COALESCE(NULLIF(al.order_type, ''), CASE WHEN o.tags LIKE '%campaign%' THEN 'campaign' ELSE '' END) = 'campaign' GROUP BY h"); $q->execute([$a, $b]);   // Campaign orders only (the page overlays its own Campaign-orders count)
        foreach ($q->fetchAll() as $r) { $h = (string)$r['h']; if (isset($H[$h])) $H[$h]['orders'] += (int)$r['n']; }
    } catch (Throwable $e) { error_log('camp_ideal orders: ' . $e->getMessage()); }
    try { $q = $pdo->prepare("SELECT DATE_FORMAT(order_date, '%Y-%m-%d %H') h, COUNT(*) n FROM manual_orders WHERE order_date >= ? AND order_date < ? AND order_type = 'campaign' GROUP BY h"); $q->execute([$a, $b]); foreach ($q->fetchAll() as $r) { $h = (string)$r['h']; if (isset($H[$h])) $H[$h]['orders'] += (int)$r['n']; } } catch (Throwable $e) { }
    $cum = function (int $T) use ($H): array { $s = 0.0; $rp = 0; $od = 0; $dv = 0.0; foreach ($H as $x) { if ($x['e'] <= $T) { $dv += $x['dl']; $s += $x['spend']; $rp += $x['replies']; $od += $x['orders']; } elseif ($x['t'] < $T) { $f = ($T >= $now - 120) ? 1.0 : ($T - $x['t']) / max(1, $x['e'] - $x['t']); $dv += $x['dl'] * $f; $s += $x['spend'] * $f; $rp += $x['replies'] * $f; $od += $x['orders'] * $f; } } return ['spend' => round($s), 'delivered' => (int)round($dv), 'replies' => (int)round($rp), 'orders' => (int)round($od)]; };
    // checkpoints (absolute times) with the ideal and the actual
    $pts = []; foreach ($cfg['rows'] as $r) { [$hh, $mm] = array_map('intval', explode(':', $r['t'])); $T = strtotime(date('Y-m-d', $t0) . sprintf(' %02d:%02d:00', $hh, $mm)); while ($T <= $t0) $T += 86400; if ($T >= $t1) continue; $pts[] = ['T' => $T, 't' => $r['t'], 'ideal' => ['spend' => $r['spend'], 'delivered' => (int)round($r['spend'] / max(0.01, (float)$R['marketing'])), 'replies' => $r['replies'], 'orders' => $r['orders']]]; }
    usort($pts, fn($x, $y) => $x['T'] <=> $y['T']); $pts[] = ['T' => $t1, 't' => date('H:i', $t1), 'ideal' => ['spend' => $cfg['spend'], 'delivered' => (int)round($cfg['spend'] / max(0.01, (float)$R['marketing'])), 'replies' => $cfg['replies'], 'orders' => $cfg['orders']], 'end' => true];
    $pct = fn($act, $ide) => $ide > 0 ? round(100 * ($act - $ide) / $ide) : null; $stat = function ($p) { return $p === null ? '' : ($p >= 5 ? 'ahead' : ($p >= -5 ? 'on' : ($p >= -20 ? 'slight' : 'behind'))); };
    foreach ($pts as &$p) { $p['past'] = $p['T'] <= $now; $p['actual'] = ($p['past'] || $p['T'] <= $now + 60) ? $cum(min($p['T'], $now)) : null;
        if ($p['actual']) { $p['actual']['ratio'] = $p['actual']['replies'] > 0 ? round(100 * $p['actual']['orders'] / $p['actual']['replies'], 1) : null; $p['pct'] = ['spend' => $pct($p['actual']['spend'], $p['ideal']['spend']), 'replies' => $pct($p['actual']['replies'], $p['ideal']['replies']), 'orders' => $pct($p['actual']['orders'], $p['ideal']['orders'])]; $p['status'] = $stat($p['pct']['orders'] ?? null) ?: $stat($p['pct']['replies'] ?? null); }
        $p['ideal']['ratio'] = $p['ideal']['replies'] > 0 ? round(100 * $p['ideal']['orders'] / $p['ideal']['replies'], 1) : null; } unset($p);
    // ⏱ hour by hour: the ideal of that hour (straight line between the checkpoints) against what really happened in it
    $idAt = function (int $T) use ($pts, $t0): array { $pt = $t0; $pv = ['spend' => 0, 'delivered' => 0, 'replies' => 0, 'orders' => 0]; foreach ($pts as $q) { if ($T <= $q['T']) { $f = ($q['T'] - $pt) > 0 ? ($T - $pt) / ($q['T'] - $pt) : 1; $r = []; foreach (['spend', 'delivered', 'replies', 'orders'] as $k) $r[$k] = $pv[$k] + ($q['ideal'][$k] - $pv[$k]) * $f; return $r; } $pt = $q['T']; $pv = $q['ideal']; } return $pv; };
    $hourly = [];
    foreach ($H as $x) { $t = $x['t']; $e = $x['e']; $i0 = $idAt($t); $i1 = $idAt($e); $started = $t <= $now; $cur = $started && $now < $e; $fr = $cur ? max(0.05, ($now - $t) / max(1, $e - $t)) : 1;
        $ide = ['spend' => (int)round($i1['spend'] - $i0['spend']), 'delivered' => (int)round($i1['delivered'] - $i0['delivered']), 'replies' => (int)round($i1['replies'] - $i0['replies']), 'orders' => (int)round($i1['orders'] - $i0['orders'])];
        $ac = $started ? ['spend' => (int)round($x['spend']), 'delivered' => (int)$x['dl'], 'replies' => (int)$x['replies'], 'orders' => (int)$x['orders']] : null;
        $hp = null; if ($ac) { $hp = []; foreach (['spend', 'delivered', 'replies', 'orders'] as $k) $hp[$k] = $pct($ac[$k], $ide[$k] * $fr); }
        $ci = $idAt($e); $cc = $started ? $cum(min($e, $now)) : null; $cu = ['ideal' => ['delivered' => (int)round($ci['delivered']), 'orders' => (int)round($ci['orders']), 'replies' => (int)round($ci['replies']), 'spend' => (int)round($ci['spend'])], 'actual' => $cc, 'pct' => null]; if ($cc) { $cmp = $cur ? $idAt($now) : $ci; $cu['pct'] = ['spend' => $pct($cc['spend'], $cmp['spend']), 'delivered' => $pct($cc['delivered'], $cmp['delivered']), 'replies' => $pct($cc['replies'], $cmp['replies']), 'orders' => $pct($cc['orders'], $cmp['orders'])]; if ($cur) $cu['ideal_now'] = ['spend' => (int)round($cmp['spend']), 'delivered' => (int)round($cmp['delivered']), 'replies' => (int)round($cmp['replies']), 'orders' => (int)round($cmp['orders'])]; }
        $hourly[] = ['t' => date('H:i', $t), 'end' => date('Y-m-d H:i:s', $e), 'upto' => date('Y-m-d H:i:s', min($e, $now)), 'cur' => $cur, 'past' => $started, 'ideal' => $ide, 'actual' => $ac, 'pct' => $hp, 'cum' => $cu]; }
    // "so far": the actual now against the ideal at this minute (straight line between the checkpoints)
    $nowT = min($now, $t1); $prevT = $t0; $prev = ['spend' => 0, 'delivered' => 0, 'replies' => 0, 'orders' => 0]; $so = null;
    foreach ($pts as $p) { if ($nowT <= $p['T']) { $f = ($p['T'] - $prevT) > 0 ? ($nowT - $prevT) / ($p['T'] - $prevT) : 1; $so = []; foreach (['spend', 'delivered', 'replies', 'orders'] as $k) $so[$k] = (int)round($prev[$k] + ($p['ideal'][$k] - $prev[$k]) * $f); break; } $prevT = $p['T']; $prev = $p['ideal']; }
    if ($so === null) $so = $prev; $act = $cum($nowT); $act['ratio'] = $act['replies'] > 0 ? round(100 * $act['orders'] / $act['replies'], 1) : null; $so['ratio'] = $so['replies'] > 0 ? round(100 * $so['orders'] / $so['replies'], 1) : null;
    $dev = ['spend' => $pct($act['spend'], $so['spend']), 'delivered' => $pct($act['delivered'], $so['delivered']), 'replies' => $pct($act['replies'], $so['replies']), 'orders' => $pct($act['orders'], $so['orders'])];
    // 🔮 the day end at the current pace: what is done + what is still to come at the ideal pace × (done / ideal so far)
    $proj = []; foreach (['spend', 'delivered', 'replies', 'orders'] as $k) { $f = $so[$k] > 0 ? $act[$k] / $so[$k] : 1; $left = max(0, $cfg[$k] - $so[$k]); $proj[$k] = (int)round($act[$k] + $left * $f); }
    $hrsLeft = max(0.1, ($t1 - $nowT) / 3600); $need = ['replies' => (int)ceil(max(0, $cfg['replies'] - $act['replies']) / $hrsLeft), 'orders' => (int)ceil(max(0, $cfg['orders'] - $act['orders']) / $hrsLeft)];
    // 🔎 plain words
    $hb = null; $hw = null; foreach ($H as $h => $x) { if ($x['spend'] >= 1000 && $x['replies'] >= 3) { $c = $x['spend'] / $x['replies']; if ($hb === null || $c < $hb['c']) $hb = ['h' => $h, 'c' => round($c, 1), 'spend' => round($x['spend']), 'replies' => $x['replies']]; if ($hw === null || $c > $hw['c']) $hw = ['h' => $h, 'c' => round($c, 1), 'spend' => round($x['spend']), 'replies' => $x['replies']]; } }
    $hl = function ($h) { $h = (int)$h; $f = function ($x) { $z = $x % 12; return ($z ?: 12) . ($x < 12 ? ' AM' : ' PM'); }; return $f($h) . '–' . $f(($h + 1) % 24); };
    $an = []; $d = $dev;
    if ($now >= $t0 + 1800) {
        if ($d['spend'] !== null && $d['replies'] !== null && $d['spend'] >= -10 && $d['replies'] < -10) $an[] = ['k' => 'warn', 'text' => 'Spend is ' . ($d['spend'] >= 5 ? 'ahead' : 'on plan') . ' (₹' . number_format($act['spend']) . ' of ₹' . number_format($so['spend']) . ') but replies are ' . abs($d['replies']) . '% short (' . number_format($act['replies']) . ' of ' . number_format($so['replies']) . '). The money goes out, but fewer customers answer — the message or the audience is weak. Try the message / hour that brought the cheapest replies.'];
        elseif ($d['replies'] !== null && $d['replies'] < -10) $an[] = ['k' => 'warn', 'text' => 'Replies are ' . abs($d['replies']) . '% short of the plan' . ($d['spend'] !== null && $d['spend'] < -10 ? ' and spend is also ' . abs($d['spend']) . '% short: send more campaigns now.' : '.')];
        elseif ($d['replies'] !== null && $d['replies'] >= -10) $an[] = ['k' => 'ok', 'text' => 'Replies are ' . ($d['replies'] >= 5 ? $d['replies'] . '% ahead of' : 'on') . ' plan (' . number_format($act['replies']) . ' of ' . number_format($so['replies']) . ').'];
        if ($d['orders'] !== null && $d['replies'] !== null && $d['orders'] < -10 && $d['orders'] < $d['replies'] - 5) $an[] = ['k' => 'warn', 'text' => 'Orders are ' . abs($d['orders']) . '% short — more than replies (' . $d['replies'] . '%). The loss is AFTER the reply: customers write but do not buy. Check chats waiting for an answer, the price / offer message and the follow-ups.'];
        elseif ($d['orders'] !== null && $d['orders'] >= -10) $an[] = ['k' => 'ok', 'text' => 'Orders are ' . ($d['orders'] >= 5 ? $d['orders'] . '% ahead of' : 'on') . ' plan (' . $act['orders'] . ' of ' . $so['orders'] . ').'];
        if ($act['ratio'] !== null && $so['ratio'] !== null) $an[] = ['k' => $act['ratio'] >= $so['ratio'] - 0.3 ? 'ok' : 'warn', 'text' => 'Orders ÷ replies is ' . $act['ratio'] . '% (ideal ' . $so['ratio'] . '%).'];
        if ($hb) $an[] = ['k' => 'ok', 'text' => 'Cheapest hour so far: ' . $hl($hb['h']) . ' — ₹' . $hb['c'] . ' per reply (₹' . number_format($hb['spend']) . ' for ' . $hb['replies'] . ' replies). Send more in that slot.'];
        if ($hw && $hb && $hw['h'] !== $hb['h']) $an[] = ['k' => 'warn', 'text' => 'Most expensive hour: ' . $hl($hw['h']) . ' — ₹' . $hw['c'] . ' per reply (₹' . number_format($hw['spend']) . ' for ' . $hw['replies'] . ' replies). Cut or change the message in that slot.'];
        try { $wc = (int)$pdo->query("SELECT COUNT(*) FROM wa_contacts WHERE status = 'open' AND optout = 0 AND assigned_emp > 0 AND last_in_at >= '" . date('Y-m-d H:i:s', $now - 6 * 3600) . "' AND last_in_at <= '" . date('Y-m-d H:i:s', $now - 600) . "' AND (last_out_at IS NULL OR last_out_at < last_in_at)")->fetchColumn(); if ($wc > 0) $an[] = ['k' => 'warn', 'text' => $wc . ' chat' . ($wc === 1 ? ' is' : 's are') . ' waiting for a reply for more than 10 minutes — each one is a possible order lost.']; } catch (Throwable $e) { }
    }
    $o = ['day' => $day, 'cfg' => $cfg, 'points' => $pts, 'hourly' => $hourly, 'so_far' => ['ideal' => $so, 'actual' => $act, 'dev' => $dev], 'drip_delivered' => $dripDl, 'bulk_delivered' => $bulkDl, 'projection' => $proj, 'need_per_hour' => $need, 'analysis' => $an, 'hours' => array_map(fn($h, $x) => ['h' => $h, 'spend' => round($x['spend']), 'sent' => $x['sent'], 'replies' => $x['replies'], 'orders' => $x['orders']], array_keys($H), array_values($H)), 'from' => $a, 'to' => $b, 'now' => date('Y-m-d H:i:s', $now), 'at' => date('Y-m-d H:i:s')];
    wa_cpc_put($pdo, $ck, $o); return $o;
}
/** 👥 The customer numbers in one small card: how many we have, how many got our campaign messages, how many failed, how many ordered, how many are new, how many replied.
 *  Remembered for 6 hours; one request recounts at a time; the one wide count (campaign messages) is time-limited, and shows as "…" when it does not finish. */
/** ONE figure for the customers numbers card (wa.cust_summary). */
function wa_cust_summary(PDO $pdo): array
{
    $hit = wa_cpc_get($pdo, 'cust_sum2'); if ($hit && $hit['age'] < 1800) return $hit['v'];
    $lk = 'wa_cust_sum_lock'; try { if ($hit && (int)setting_get($pdo, $lk, '0') > time() - 120) return $hit['v']; setting_set($pdo, $lk, (string)time()); } catch (Throwable $e) { }
    $d = fn(int $n) => date('Y-m-d H:i:s', time() - $n * 86400); $o = ['at' => date('Y-m-d H:i:s')];
    $one = function (string $sql, array $p = []) use ($pdo) { try { $q = $pdo->prepare($sql); $q->execute($p); return $q->fetch(PDO::FETCH_NUM); } catch (Throwable $e) { return null; } };
    $r = $one("SELECT /*+ MAX_EXECUTION_TIME(10000) */ COUNT(*), SUM(optout = 0), SUM(optout = 1), SUM(first_seen >= ?), SUM(first_seen >= ?), SUM(last_in_at >= ?) FROM wa_contacts", [$d(7), $d(30), $d(30)]);
    if ($r) { $o += ['total' => (int)$r[0], 'reach' => (int)$r[1], 'optout' => (int)$r[2], 'new7' => (int)$r[3], 'new30' => (int)$r[4], 'wrote30' => (int)$r[5]]; }
    $r = $one("SELECT /*+ MAX_EXECUTION_TIME(10000) */ SUM(n > 0), SUM(n >= 2), SUM(n >= 3) FROM wa_cust");
    if ($r) { $o += ['ordered' => (int)$r[0], 'twice' => (int)$r[1], 'thrice' => (int)$r[2]]; }
    $r = $one("SELECT /*+ MAX_EXECUTION_TIME(15000) */ COUNT(DISTINCT CASE WHEN status = 'sent' THEN phone END), COUNT(DISTINCT CASE WHEN status = 'failed' THEN phone END) FROM wa_camp_items");
    $o['got'] = $r ? (int)$r[0] : null; $o['failed'] = $r ? (int)$r[1] : null;
    $r = $one("SELECT /*+ MAX_EXECUTION_TIME(8000) */ COUNT(DISTINCT phone) FROM wq_qtype WHERE type = 'campaign'"); $o['replied'] = $r ? (int)$r[0] : null;
    $r = $one("SELECT /*+ MAX_EXECUTION_TIME(8000) */ COUNT(*) FROM wa_tagidx WHERE tag = 'order_campaign'"); $o['camp_orders'] = $r ? (int)$r[0] : null;
    // 📊 ONE source of truth: when the customer funnel (wa_cfun) has counted everybody, its numbers replace the ones above, so this card, the funnel and the filters always agree
    // (the old numbers came from the Shopify order copy only — about 50,000 buyers — while the funnel also counts store and old POS bills: about 61,000)
    try { $j = json_decode((string)setting_get($pdo, 'wa_cfun_stats', ''), true); $f = is_array($j) ? ($j['by']['all'] ?? null) : null;
        if ($f && empty($j['walking']) && (int)($f['total'] ?? 0) > 0) {
            $o3 = $one("SELECT /*+ MAX_EXECUTION_TIME(10000) */ SUM(orders_n >= 3) FROM wa_cfun"); $oc = (int)($o['optout'] ?? 0);
            $o['total'] = (int)$f['total']; $o['optout'] = (int)$f['optout']; $o['reach'] = max(0, (int)$f['total'] - (int)$f['optout']); $o['got'] = (int)$f['reached']; $o['failed'] = (int)$f['failed']; $o['replied'] = (int)$f['replied'];
            $o['ordered'] = (int)$f['ordered']; $o['twice'] = (int)$f['repeat_n']; if ($o3) $o['thrice'] = (int)$o3[0]; $o['src'] = 'funnel'; $o['funnel_at'] = (string)($j['at'] ?? '');
        } } catch (Throwable $e) { }
    wa_cpc_put($pdo, 'cust_sum2', $o); try { setting_set($pdo, $lk, '0'); } catch (Throwable $e) { }
    return $o;
}
/** A tag's readable name (saved list, system label, catalog, auto-tag definition, learned label, or the key tidied up). */
function wa_tag_label(PDO $pdo, string $k): string
{
    static $segs = null, $lab = null, $cat = null, $defs = null; if ($segs === null) { $segs = function_exists('wcs_seg_names') ? wcs_seg_names($pdo) : []; $lab = function_exists('wq_tag_labels') ? wq_tag_labels() : []; $cat = function_exists('wag_tag_catalog') ? wag_tag_catalog() : []; $defs = function_exists('jt_auto_defs') ? jt_auto_defs() : []; }
    if (isset($segs[$k])) return (string)$segs[$k]; if (isset($lab[$k])) return (string)$lab[$k]; if (isset($cat[$k])) return (string)$cat[$k]; if (isset($defs[$k])) return (string)$defs[$k][0];
    $j = function_exists('jt_label') ? jt_label($pdo, $k) : ''; return $j !== '' ? $j : ucfirst(str_replace('_', ' ', preg_replace('/^(seg_|import_|list_)/', '', $k)));
}
/** Which group a tag belongs to on screens: behaviour / from / buying / time / lists / other. */
function wa_tag_group_of(string $k): string
{
    if (preg_match('/^(no_haggle|price_sensitive|quick_decider|slow_decider|replies_to_followups|second_order|third_order_plus|one_time_buyer|lapsed_buyer|premium_buyer|budget_buyer|ignored_fu|returning_enquiry|considering|interested|hot)$/', $k)) return 'Behaviour';
    if (preg_match('/^(meta_ad|from_ad|community|campaign|instagram|friend|facebook|query)$|_query$/', $k)) return 'Came from';
    if (preg_match('/^(bought|repeat|vip|not_ordered|cod_pending|came_back|order_query|order_campaign|premium_)/', $k)) return 'Buying';
    if (preg_match('/^(value_|reach_|score_)/', $k)) return 'Value & quality';
    if (strpos($k, 'arrive_') === 0) return 'Time'; if (preg_match('/^(seg_|list_|import_)/', $k)) return 'Lists'; return 'Other';
}
/** 🪪 One customer's card: who they are, every tag with the reason, orders in short, and every campaign message they got (delivered / read / replied / failed). Indexed lookups by phone only. */
function wa_cust_card(PDO $pdo, string $phone): array
{
    $ph = function_exists('wa_key') ? wa_key($phone) : preg_replace('/\D+/', '', $phone); if ($ph === '') return ['error' => 'Give a phone number.'];
    $o = ['phone' => $ph, 'known' => false, 'tags' => [], 'campaigns' => [], 'orders' => null];
    try { $q = $pdo->prepare("SELECT name, first_seen, last_in_at, last_out_at, optout, source, assigned_emp FROM wa_contacts WHERE phone = ?"); $q->execute([$ph]); $c = $q->fetch(PDO::FETCH_ASSOC);
        if ($c) { $o['known'] = true; $o += ['name' => (string)$c['name'], 'first_seen' => $c['first_seen'], 'last_in_at' => $c['last_in_at'], 'last_out_at' => $c['last_out_at'], 'optout' => (int)$c['optout'] === 1, 'source' => (string)$c['source']];
            if ((int)$c['assigned_emp'] > 0) { $nm = employee_names_by_id($pdo); $o['assigned'] = $nm[(int)$c['assigned_emp']] ?? ''; } } } catch (Throwable $e) { }
    try { $q = $pdo->prepare("SELECT n, spent, last_order, ign FROM wa_cust WHERE phone = ?"); $q->execute([$ph]); $u = $q->fetch(PDO::FETCH_ASSOC);
        if ($u && (int)$u['n'] > 0) { $cu = ['hi' => 3000, 'lo' => 800]; try { if (function_exists('jn_cuts')) { $c0 = jn_cuts($pdo); $cu = ['hi' => (float)$c0['hi'], 'lo' => (float)$c0['lo']]; } } catch (Throwable $e) { }
            $av = (float)$u['spent'] / max(1, (int)$u['n']); $o['orders'] = ['n' => (int)$u['n'], 'spent' => round((float)$u['spent']), 'avg' => round($av), 'last_order' => $u['last_order'], 'tier' => $av >= $cu['hi'] ? 'Premium' : ($av <= $cu['lo'] ? 'Budget' : 'Standard')]; } } catch (Throwable $e) { }
    // 🏷 every tag, with the reason where we have one
    $lab = function_exists('wq_tag_labels') ? wq_tag_labels() : []; $cat = function_exists('wag_tag_catalog') ? wag_tag_catalog() : []; $segs = function_exists('wcs_seg_names') ? wcs_seg_names($pdo) : []; $defs = function_exists('jt_auto_defs') ? jt_auto_defs() : [];
    $label = fn(string $k) => $segs[$k] ?? ($lab[$k] ?? ($cat[$k] ?? ($defs[$k][0] ?? (function_exists('jt_label') && jt_label($pdo, $k) !== '' ? jt_label($pdo, $k) : ucfirst(str_replace('_', ' ', preg_replace('/^(seg_|import_|list_)/', '', $k)))))));
    $T = [];
    try { $q = $pdo->prepare("SELECT tag, why, until, src FROM wa_auto_tags WHERE phone = ? AND (until IS NULL OR until > NOW())"); $q->execute([$ph]); foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $T[(string)$r['tag']] = ['k' => (string)$r['tag'], 't' => $label((string)$r['tag']), 'why' => (string)$r['why'], 'src' => 'auto', 'until' => $r['until']]; } catch (Throwable $e) { }
    try { $q = $pdo->prepare("SELECT tag, src, at FROM wa_ctags WHERE phone = ?"); $q->execute([$ph]); foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) { $k = (string)$r['tag']; if (!isset($T[$k])) $T[$k] = ['k' => $k, 't' => $label($k), 'why' => ['person' => 'Added by a person', 'claude' => 'Added by Claude', 'import' => 'Came with an Excel upload', 'camp' => 'Was on a campaign list', 'seg' => 'In a saved list', 'list' => 'In a list', 'flow' => 'Set by a flow', 'wq' => 'Set by the query rules', 'auto' => 'Set by the system', 'journey' => 'Set by the follow-up journey', 'bulk' => 'Added from the Customers screen'][(string)$r['src']] ?? '', 'src' => (string)$r['src'], 'until' => null]; } } catch (Throwable $e) { }
    $o['tags'] = array_values($T);
    // 📣 campaign messages they got, newest first, with what happened after
    try {
        $q = $pdo->prepare("SELECT wamid, status, ts FROM wa_messages WHERE phone = ? AND dir = 'out' AND who = 'campaign' AND mtype = 'template' ORDER BY id DESC LIMIT 60"); $q->execute([$ph]); $M = $q->fetchAll(PDO::FETCH_ASSOC);
        $in = []; try { $q = $pdo->prepare("SELECT ts FROM wa_messages WHERE phone = ? AND dir = 'in' ORDER BY id DESC LIMIT 400"); $q->execute([$ph]); foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $t) $in[] = (int)strtotime((string)$t); } catch (Throwable $e) { }
        $ids = array_values(array_filter(array_map(fn($m) => (string)$m['wamid'], $M), fn($x) => $x !== '')); $by = [];
        if ($ids) { $q = $pdo->prepare("SELECT i.wamid, c.id cid, c.name, c.aud_type, c.tpl_id FROM wa_camp_items i JOIN wa_campaigns c ON c.id = i.camp_id WHERE i.wamid IN (" . implode(',', array_fill(0, count($ids), '?')) . ")"); $q->execute($ids); foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $by[(string)$r['wamid']] = $r; }
        foreach ($M as $m) { $t = (int)strtotime((string)$m['ts']); $rep = false; foreach ($in as $x) if ($x > $t && $x - $t <= 3 * 86400) { $rep = true; break; } $b = $by[(string)$m['wamid']] ?? null;
            $o['campaigns'][] = ['at' => (string)$m['ts'], 'name' => $b ? (string)$b['name'] : 'Campaign message', 'type' => $b ? (string)$b['aud_type'] : '', 'status' => in_array((string)$m['status'], ['read', 'delivered', 'failed'], true) ? (string)$m['status'] : 'sent', 'replied' => $rep]; }
    } catch (Throwable $e) { }
    // 💬 their queries (every time they started asking), typed the way the live board types them: meta ad / campaign / community / new ..., with what came of each
    $o['queries'] = [];
    try { $q = $pdo->prepare("SELECT q.opened_at, COALESCE(t.type, '') type, COALESCE(s.answered, 0) answered, COALESCE(s.orders, 0) orders, COALESCE(s.revenue, 0) revenue FROM wa_queries q LEFT JOIN wq_qtype t ON t.query_id = q.id LEFT JOIN wq_qstat s ON s.query_id = q.id WHERE q.phone = ? ORDER BY q.id DESC LIMIT 12"); $q->execute([$ph]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $o['queries'][] = ['at' => (string)$r['opened_at'], 'type' => (string)$r['type'], 'answered' => (int)$r['answered'] === 1, 'orders' => (int)$r['orders'], 'revenue' => round((float)$r['revenue'])]; } catch (Throwable $e) { }
    $o['camp_n'] = count($o['campaigns']); $o['ok'] = true;
    return $o;
}
function wa_camp_spend_today(PDO $pdo, bool $fresh = false): array
{
    $from = function_exists('wa_bizday_start') ? wa_bizday_start($pdo) : date('Y-m-d 10:00:00', date('H') < 10 ? time() - 86400 : time());
    $to = date('Y-m-d H:i:s', strtotime($from) + 86400); $now = date('Y-m-d H:i:s');
    if (!$fresh) { try { $hit = json_decode((string)setting_get($pdo, 'wa_camp_spend4', ''), true); if (is_array($hit) && ($hit['from'] ?? '') === $from && (int)($hit['t'] ?? 0) > time() - 60) return $hit; } catch (Throwable $e) { } }
    $R = function_exists('wab_rates') ? wab_rates($pdo) : ['marketing' => 1.09, 'utility' => 0.15, 'authentication' => 0.15, 'service' => 0.0];
    $o = ['from' => $from, 'to' => $to, 'campaigns' => 0, 'sent' => 0, 'delivered' => 0, 'read' => 0, 'failed' => 0, 'replied' => 0, 'retried' => 0, 'recovered' => 0, 'marketing' => 0, 'utility' => 0, 'amount' => 0.0, 'm_amount' => 0.0, 'u_amount' => 0.0, 'rate' => round((float)$R['marketing'], 2), 'u_rate' => round((float)$R['utility'], 2), 't' => time()];
    try {
        $q = $pdo->prepare("SELECT COUNT(*) AS n, SUM(status IN ('delivered','read')) AS d, SUM(status = 'read') AS rd, SUM(status IN ('delivered','read') AND bill_cat IN ('utility','authentication')) AS u, SUM(status IN ('delivered','read') AND bill_cat = 'service') AS sv
            FROM wa_messages WHERE dir = 'out' AND mtype = 'template' AND who = 'campaign' AND status <> 'failed' AND ts >= ? AND ts < ?");
        $q->execute([$from, $to]); $r = $q->fetch();
        $o['sent'] = (int)$r['n']; $o['delivered'] = (int)$r['d']; $o['read'] = (int)$r['rd']; $o['utility'] = (int)$r['u']; $o['marketing'] = max(0, (int)$r['d'] - (int)$r['u'] - (int)$r['sv']);
        $o['m_amount'] = round($o['marketing'] * (float)$R['marketing'], 2); $o['u_amount'] = round($o['utility'] * (float)$R['utility'], 2); $o['amount'] = round($o['m_amount'] + $o['u_amount'], 2);
    } catch (Throwable $e) { $o['error'] = 'The billing columns are not ready yet.'; }
    try { $q = $pdo->prepare("SELECT COUNT(*) FROM wa_messages WHERE dir = 'out' AND mtype = 'template' AND who = 'campaign' AND status = 'failed' AND ts >= ? AND ts < ?"); $q->execute([$from, $to]); $o['failed'] = (int)$q->fetchColumn(); } catch (Throwable $e) { }
    try { $q = $pdo->prepare("SELECT COUNT(DISTINCT camp_id) FROM wa_camp_items WHERE status = 'sent' AND sent_at >= ? AND sent_at < ?"); $q->execute([$from, $to]); $o['campaigns'] = (int)$q->fetchColumn(); } catch (Throwable $e) { }
    // 🔧 owner 20 Nov 2026: the utility follow-ups (Module B) are shown SEPARATELY (own boxes); the Sent / Delivered / Failed / Spent boxes above stay campaign-only
    $o['ru'] = ['sent' => 0, 'delivered' => 0, 'failed' => 0, 'amount' => 0.0];
    try { if (function_exists('wa_ru_tables') && wa_ru_tables($pdo)) { $q = $pdo->prepare("SELECT COUNT(*) AS n, SUM(m.status IN ('delivered', 'read')) AS d, SUM(r.ok = 0 OR m.status = 'failed') AS f FROM wa_ru_log r LEFT JOIN wa_messages m ON m.wamid = r.wamid AND r.wamid <> '' WHERE r.at >= ? AND r.at < ?"); $q->execute([$from, $to]); $r = $q->fetch();
        $o['ru'] = ['sent' => (int)$r['n'], 'delivered' => (int)$r['d'], 'failed' => (int)$r['f'], 'amount' => round((int)$r['d'] * (float)$R['utility'], 2)]; } } catch (Throwable $e) { }
    // 🔁 the 7-Day Drip messages of the same day are added to Sent / Delivered / Read / Failed / Replied / Spent (the drip goes out as follow-ups, so it is not in the campaign rows above); o['drip'] keeps its own share
    try {
        $dq = $pdo->prepare("SELECT wamid FROM wa_drip_ev WHERE status = 'sent' AND wamid <> '' AND at >= ? AND at < ?"); $dq->execute([date('Y-m-d H:i:s', strtotime($from) - 7200), date('Y-m-d H:i:s', strtotime($to) + 7200)]); $dids = $dq->fetchAll(PDO::FETCH_COLUMN);
        $dr = ['sent' => 0, 'delivered' => 0, 'read' => 0, 'failed' => 0, 'replied' => 0, 'utility' => 0, 'service' => 0]; $dph = [];
        foreach (array_chunk($dids, 800) as $ch) {
            $mq = $pdo->prepare("SELECT status, bill_cat, phone, ts FROM wa_messages WHERE wamid IN (" . implode(',', array_fill(0, count($ch), '?')) . ") AND ts >= ? AND ts < ?"); $mq->execute(array_merge($ch, [$from, $to]));
            foreach ($mq->fetchAll() as $m) {
                if ($m['status'] === 'failed') { $dr['failed']++; continue; } $dr['sent']++;
                if ($m['status'] === 'delivered' || $m['status'] === 'read') { $dr['delivered']++; if (in_array($m['bill_cat'], ['utility', 'authentication'], true)) $dr['utility']++; elseif ($m['bill_cat'] === 'service') $dr['service']++; $ph = (string)$m['phone']; if (!isset($dph[$ph]) || $m['ts'] < $dph[$ph]) $dph[$ph] = (string)$m['ts']; }
                if ($m['status'] === 'read') $dr['read']++;
            }
        }
        foreach (array_chunk(array_keys($dph), 800) as $ch) {
            $iq = $pdo->prepare("SELECT phone, MAX(ts) t FROM wa_messages WHERE dir = 'in' AND ts >= ? AND ts <= ? AND phone IN (" . implode(',', array_fill(0, count($ch), '?')) . ") GROUP BY phone"); $iq->execute(array_merge([$from, $now], $ch));
            $__ar = wa_autoreply_phones($pdo, $ch); foreach ($iq->fetchAll() as $r) if ((string)$r['t'] > $dph[(string)$r['phone']] && empty($__ar[(string)$r['phone']])) $dr['replied']++;   // another business's auto-reply is not a reply
        }
        $o['sent'] += $dr['sent']; $o['delivered'] += $dr['delivered']; $o['read'] += $dr['read']; $o['failed'] += $dr['failed']; $o['replied'] += $dr['replied']; $o['utility'] += $dr['utility']; $o['marketing'] += max(0, $dr['delivered'] - $dr['utility'] - $dr['service']);
        $o['m_amount'] = round($o['marketing'] * (float)$R['marketing'], 2); $o['u_amount'] = round($o['utility'] * (float)$R['utility'], 2); $o['amount'] = round($o['m_amount'] + $o['u_amount'], 2); $o['drip'] = $dr;
    } catch (Throwable $e) { error_log('camp_spend drip: ' . $e->getMessage()); }
    try { $q = $pdo->prepare("SELECT COUNT(DISTINCT m.phone) FROM wa_messages m WHERE m.dir = 'out' AND m.mtype = 'template' AND m.who = 'campaign' AND m.status IN ('delivered','read') AND m.ts >= ? AND m.ts < ?
            AND EXISTS (SELECT 1 FROM wa_messages i WHERE i.phone = m.phone AND i.dir = 'in' AND i.ts > m.ts AND i.ts <= ?)"); $q->execute([$from, $to, $now]); $o['replied'] = (int)$q->fetchColumn(); } catch (Throwable $e) { }
    try { $rr = wa_rec_range($pdo, $from, $to); $o['retried'] = $rr['tried']; $o['recovered'] = $rr['recovered']; } catch (Throwable $e) { }
    try { if (function_exists('wl_summary')) { $ls = wl_summary($pdo, (int)strtotime($from)); $o['lineup'] = ['sent' => (int)$ls['sent'], 'delivered' => (int)$ls['delivered'], 'read' => (int)$ls['read'], 'failed' => (int)$ls['failed'], 'replied' => (int)$ls['replied'], 'utility' => (int)$ls['utility'], 'plain' => (int)$ls['plain'], 'cost' => (float)$ls['cost'], 'cost_utility' => (float)$ls['cost_utility'], 'cost_plain' => (float)$ls['cost_plain'], 'orders' => (int)$ls['orders'], 'revenue' => (int)$ls['revenue']]; } } catch (Throwable $e) { }   // 🧵 the 60-Day Follow-up is its own module: its numbers are added to the "all three together" line on the screen
    try { $o['meta'] = wa_meta_spend_cached($pdo); } catch (Throwable $e) { }   // 🏦 Meta's own spend (prepared in the background)
    try { setting_set($pdo, 'wa_camp_spend4', json_encode($o)); } catch (Throwable $e) { }
    return $o;
}
/** Messages customers wrote to us per hour of the day (last 30 days), kept for an hour. Returns ['hist' => [24 numbers], 'total', 'best' => [hours inside the window, best first]]. */
function wa_camp_hours(PDO $pdo, bool $fresh = false): array
{
    $c = null; try { $c = json_decode((string)setting_get($pdo, 'wa_camp_hours', ''), true); } catch (Throwable $e) { }
    if (!$fresh && is_array($c) && (int)($c['at'] ?? 0) > wa_camp_now() - 3600 && isset($c['hist'])) return $c;
    $hist = array_fill(0, 24, 0); $q = $pdo->prepare("SELECT HOUR(ts) AS h, COUNT(*) AS n FROM wa_messages WHERE dir = 'in' AND ts >= ? GROUP BY HOUR(ts)"); $q->execute([date('Y-m-d H:i:s', wa_camp_now() - 30 * 86400)]);
    foreach ($q->fetchAll() as $r) $hist[(int)$r['h']] = (int)$r['n'];
    [$o, $cl] = wa_camp_window($pdo); $in = []; for ($h = $o; $h < $cl; $h++) $in[$h] = $hist[$h]; arsort($in); $best = []; foreach ($in as $h => $n) { if ($n > 0 && count($best) < 3) $best[] = (int)$h; }
    $r = ['at' => wa_camp_now(), 'hist' => $hist, 'total' => array_sum($hist), 'best' => $best, 'window' => [$o, $cl], 'default_hour' => 19];
    try { setting_set($pdo, 'wa_camp_hours', json_encode($r)); } catch (Throwable $e) { }
    return $r;
}
/** "Claude suggests": audiences made from tags, orders and when they last wrote — plain rules (no AI call), each with the number of customers who could be messaged now. */
function wa_camp_suggest(PDO $pdo): array
{
    $c = null; try { $c = json_decode((string)setting_get($pdo, 'wa_camp_sugg', ''), true); } catch (Throwable $e) { }
    if (is_array($c) && (int)($c['at'] ?? 0) > wa_camp_now() - 600 && isset($c['items'])) return $c;
    $cnt = fn(array $f) => wa_aud_count($pdo, 'contacts', $f, true, 2); $items = [];
    $want = ['wants_buy', 'price_issue'];
    foreach ([[6, 8, '6 to 8 days ago'], [3, 10, '3 to 10 days ago'], [0, 29, 'in the last 30 days']] as [$a, $b, $lab]) {
        $f = ['gtags' => $want, 'wrote_from' => $a, 'wrote_to' => $b, 'ords' => 'no']; $n = $cnt($f);
        if ($n > 0) { $items[] = ['id' => 'wanted', 'kind' => 'best', 'title' => 'Wanted to buy, not ordered yet', 'count' => $n, 'text' => 'said they want to buy or asked the price, last wrote ' . $lab . ', and have not ordered. This group answers best.', 'audience' => ['src' => 'contacts', 'f' => $f]]; break; }
    }
    $f = ['dsl' => '60']; $n = $cnt($f); if ($n > 0) $items[] = ['id' => 'reorder', 'kind' => 'also', 'title' => 'Bought 30–60 days ago', 'count' => $n, 'text' => 'bought 30–60 days ago — time to reorder.', 'audience' => ['src' => 'contacts', 'f' => $f]];
    $f = ['gtags' => $want, 'wrote_from' => 30, 'wrote_to' => 120, 'ords' => 'no']; $n = $cnt($f); if ($n > 0) $items[] = ['id' => 'winback', 'kind' => 'also', 'title' => 'Wanted to buy 1–4 months ago', 'count' => $n, 'text' => 'wanted to buy 1–4 months ago and never ordered — win them back.', 'audience' => ['src' => 'contacts', 'f' => $f]];
    $f = ['gtags' => ['vip']]; $n = $cnt($f); if ($n > 0) $items[] = ['id' => 'vip', 'kind' => 'also', 'title' => 'Very frequent buyers', 'count' => $n, 'text' => 'are very frequent buyers — a thank-you or early access works well.', 'audience' => ['src' => 'contacts', 'f' => $f]];
    $f = ['gtags' => ['never_replied']]; $n = $cnt($f); if ($n > 0) $items[] = ['id' => 'silent', 'kind' => 'skip', 'title' => 'Never replied', 'count' => $n, 'text' => 'never replied (low chance — skip for now).', 'audience' => ['src' => 'contacts', 'f' => $f]];
    $r = ['at' => wa_camp_now(), 'items' => $items]; try { setting_set($pdo, 'wa_camp_sugg', json_encode($r)); } catch (Throwable $e) { }
    return $r;
}

// ---------------------------------------------------------------------------------------------------------------- campaigns: who got what
/** Short, plain-English reason for a Meta error code. */
function wa_camp_err_label(int $code, string $err = ''): string
{
    $m = [131026 => 'not on WhatsApp', 131049 => 'Meta limit for this customer', 131048 => 'spam block', 131050 => 'customer stopped marketing messages', 131047 => 'customer has not written in 24 hours', 131021 => 'same number as ours', 130472 => 'Meta test group',
          131000 => 'Meta had a problem', 131016 => 'Meta was busy', 131051 => 'message type not supported', 131052 => 'photo / video could not be downloaded', 131053 => 'photo / video could not be uploaded', 130429 => 'sent too fast', 131056 => 'too many messages to this customer',
          131042 => 'payment problem', 131031 => 'account locked', 132000 => 'wrong number of variables', 132001 => 'message not found', 132005 => 'text too long', 132007 => 'broke Meta’s message rules', 132012 => 'variable format wrong', 132015 => 'message paused by Meta', 132016 => 'message disabled by Meta'];
    if (isset($m[$code])) return $m[$code]; $e = trim($err); return $e !== '' ? mb_substr($e, 0, 90) : 'Meta gave no reason (see WhatsApp → Logs)';
}
/** The people of a campaign with their derived status (replied > read > delivered > sent; failed / retry / skipped / queued come from the item). */
function wa_camp_ds_sql(): string
{
    // an answer of another business's automatic reply ("Thanks for contacting us…", chat tagged business_autoreply) is not a customer reply (owner, 23 Nov)
    $rep = "EXISTS (SELECT 1 FROM wa_messages r WHERE r.phone = i.phone AND r.dir = 'in' AND r.ts > i.sent_at AND r.ts <= DATE_ADD(i.sent_at, INTERVAL 2 DAY)) AND NOT EXISTS (SELECT 1 FROM wa_ctags gba WHERE gba.phone = i.phone AND gba.tag = 'business_autoreply')";
    return "SELECT i.*, m.status AS ms, COALESCE(m.err, '') AS merr, COALESCE(m.err_code, 0) AS mcode, CASE WHEN i.err_code = 131049 AND i.status IN ('skipped', 'retry') THEN 'held' WHEN i.status = 'skipped' THEN 'skipped' WHEN i.status = 'retry' THEN 'retry' WHEN i.status = 'failed' OR (i.status = 'sent' AND (i.last_status = 'failed' OR m.status = 'failed')) THEN 'failed' WHEN i.status IN ('queued', 'sending') THEN 'queued'
        WHEN $rep THEN 'replied' WHEN m.status = 'read' OR i.last_status = 'read' THEN 'read' WHEN m.status = 'delivered' OR i.last_status = 'delivered' THEN 'delivered' ELSE 'sent' END AS ds
        FROM wa_camp_items i LEFT JOIN wa_messages m ON m.wamid = i.wamid AND i.wamid <> '' WHERE i.camp_id = ?";
}
function wa_camp_ds_filter(string $f): string
{
    switch ($f) {
        case 'delivered': return "t.ds IN ('delivered', 'read', 'replied')";
        case 'read': return "t.ds IN ('read', 'replied')";
        case 'replied': case 'failed': case 'retry': case 'skipped': case 'queued': case 'sent': case 'held': return "t.ds = '" . $f . "'";
    }
    return '1 = 1';
}
function wa_camp_people_counts(PDO $pdo, int $id): array
{
    $q = $pdo->prepare("SELECT t.ds, COUNT(*) AS n FROM (" . wa_camp_ds_sql() . ") t GROUP BY t.ds"); $q->execute([$id]); $d = ['sent' => 0, 'delivered' => 0, 'read' => 0, 'replied' => 0, 'failed' => 0, 'retry' => 0, 'skipped' => 0, 'queued' => 0, 'held' => 0];
    foreach ($q->fetchAll() as $r) $d[(string)$r['ds']] = (int)$r['n']; $all = array_sum($d);
    return ['all' => $all, 'delivered' => $d['delivered'] + $d['read'] + $d['replied'], 'read' => $d['read'] + $d['replied'], 'replied' => $d['replied'], 'failed' => $d['failed'], 'retry' => $d['retry'], 'skipped' => $d['skipped'], 'queued' => $d['queued'], 'held' => $d['held']];
}
/** why people of this campaign were skipped: the reason texts the sender wrote, most common first */
function wa_camp_skip_reasons(PDO $pdo, int $id): array
{
    try { $q = $pdo->prepare("SELECT COALESCE(NULLIF(err, ''), 'No reason saved') AS e, COUNT(*) AS n FROM wa_camp_items WHERE camp_id = ? AND status = 'skipped' GROUP BY e ORDER BY n DESC LIMIT 12"); $q->execute([$id]); $o = []; foreach ($q->fetchAll() as $r) $o[] = ['text' => mb_substr((string)$r['e'], 0, 90), 'n' => (int)$r['n']]; return $o; } catch (Throwable $e) { return []; }
}
function wa_camp_people_reasons(PDO $pdo, int $id): array
{
    $q = $pdo->prepare("SELECT CASE WHEN t.err_code > 0 THEN t.err_code ELSE t.mcode END AS ec, COALESCE(NULLIF(t.err, ''), t.merr) AS et, COUNT(*) AS n FROM (" . wa_camp_ds_sql() . ") t WHERE t.ds IN ('failed', 'retry') GROUP BY ec, et ORDER BY n DESC LIMIT 60"); $q->execute([$id]); $by = [];
    foreach ($q->fetchAll() as $r) { $l = wa_camp_err_label((int)$r['ec'], (string)$r['et']); $by[$l] = ($by[$l] ?? 0) + (int)$r['n']; }
    arsort($by); $o = []; foreach (array_slice($by, 0, 8, true) as $l => $n) $o[] = ['text' => $l, 'n' => $n]; return $o;
}
/** One page of people (or every one when $per = 0 — for the CSV). Rows: phone, name, status, why, tries, next_try, send_at, sent_at, text. */
function wa_camp_people_rows(PDO $pdo, array $camp, ?array $tpl, string $f, string $qs, int $page, int $per, int $afterId = 0, int $limit = 0): array
{
    $id = (int)$camp['id']; $w = wa_camp_ds_filter($f); $p = [$id];
    if ($qs !== '') { $l = '%' . addcslashes($qs, '%_\\') . '%'; $w .= " AND (t.phone LIKE ? OR COALESCE(NULLIF(t.name, ''), c.name) LIKE ?)"; $p[] = $l; $p[] = $l; }
    if ($afterId > 0) { $w .= " AND t.id > ?"; $p[] = $afterId; }
    $lim = $limit > 0 ? "LIMIT " . (int)$limit : "LIMIT " . ((int)$per + 1) . " OFFSET " . (int)max(0, ($page - 1) * $per);   // one more than a page: tells whether there is a next page
    $s = $pdo->prepare("SELECT t.*, c.name AS cname FROM (" . wa_camp_ds_sql() . ") t LEFT JOIN wa_contacts c ON c.phone = t.phone WHERE $w ORDER BY t.id $lim"); $s->execute($p); $rows = $s->fetchAll(); $out = []; $tplBy = [];
    foreach ($rows as $r) {
        $tp = $tpl; $tu = (int)($r['tpl_used'] ?? 0); if ($tu > 0) { if (!isset($tplBy[$tu])) { try { $tplBy[$tu] = wa_tpl_row($pdo, $tu); } catch (Throwable $e) { $tplBy[$tu] = null; } } $tp = $tplBy[$tu] ?: $tpl; }
        $ds = (string)$r['ds']; $code = (int)$r['err_code'] ?: (int)($r['mcode'] ?? 0); if (trim((string)$r['err']) === '') $r['err'] = (string)($r['merr'] ?? '');   // Meta's own reason (saved on the message by the status webhook)
        $vars = $r['vars_json'] !== null && $r['vars_json'] !== '' ? json_decode((string)$r['vars_json'], true) : null; $why = '';   // fresh for every person (this sat inside the comment above, so a delivered row showed the reason of the row before it)
        if (($ds === 'failed' || $ds === 'retry') && $code === 0 && trim((string)$r['err']) === '') {   // no reason on the row: Meta's exact answer, kept by wa_fail_raw
            try { $fq = $pdo->prepare("SELECT code, payload FROM wa_fail_raw WHERE " . ((string)$r['wamid'] !== '' ? "wamid = ?" : "phone = ? AND at >= ?") . " ORDER BY id DESC LIMIT 1"); $fq->execute((string)$r['wamid'] !== '' ? [(string)$r['wamid']] : [(string)$r['phone'], (string)($r['sent_at'] ?: '2000-01-01')]);
                if ($fr = $fq->fetch()) { $code = (int)$fr['code']; $pj = json_decode((string)$fr['payload'], true); $e0 = (array)($pj['errors'][0] ?? ($pj['answer']['error'] ?? []));
                    $r['err'] = trim(implode(' — ', array_filter([(string)($e0['title'] ?? ''), (string)($e0['message'] ?? ''), (string)($e0['error_data']['details'] ?? '')]))); if (!$code) $code = (int)($e0['code'] ?? 0); $r['raw'] = mb_substr((string)$fr['payload'], 0, 1500); } } catch (Throwable $e) { }
            if ($code === 0 && trim((string)$r['err']) === '') {   // still nothing: what the webhook log says for this customer around that time
                try { $lq = $pdo->prepare("SELECT info FROM wa_log WHERE kind = 'status' AND ok = 0 AND info LIKE ? AND at >= ? ORDER BY id LIMIT 1"); $lq->execute([(string)$r['phone'] . '%', (string)($r['sent_at'] ?: '2000-01-01')]); $li = (string)$lq->fetchColumn();
                    if ($li !== '') { $r['err'] = mb_substr(preg_replace('/^\d+\s*·\s*/', '', $li), 0, 160); if (preg_match('/code (\d+)/', $li, $mm)) $code = (int)$mm[1]; } } catch (Throwable $e) { }
            }
        }
        if ($ds === 'failed') { $why = wa_camp_err_label($code, (string)$r['err']) . ($code ? ' (code ' . $code . ')' : ''); if (in_array($code, [131048, 131050, 131047, 131021, 130472, 131051, 100, 131008, 131009], true)) $why .= ' · not retried'; elseif ((int)$r['tries'] >= 3) $why .= ' · gave up after 3 tries'; }
        elseif ($ds === 'retry') $why = 'Failed: ' . wa_camp_err_label($code, (string)$r['err']) . ' · will try again';
        elseif ($ds === 'held') $why = (string)$r['status'] === 'retry' && $r['next_try'] ? 'Held by Meta (this customer got many marketing messages today, not charged) — one more try ' . date('j M, g:i a', strtotime((string)$r['next_try'])) : 'Held by Meta again on the extra try — stopped (not charged)';
        elseif ($ds === 'skipped') $why = (string)$r['err'];
        elseif ($ds === 'queued') { $sa = $r['send_at'] ? strtotime((string)$r['send_at']) : 0;
            $why = $sa && $sa < wa_camp_now() - 1800 ? 'Overdue — was due ' . date('j M, g:i a', $sa) . ' (the campaign is stopped or the background sender is not running)' : ($sa ? 'Waiting — goes out ' . date('j M, g:i a', $sa) : 'Waiting to be sent'); }
        elseif ($ds === 'replied') { $q = $pdo->prepare("SELECT body, mtype FROM wa_messages WHERE phone = ? AND dir = 'in' AND ts > ? AND ts <= DATE_ADD(?, INTERVAL 2 DAY) ORDER BY id LIMIT 1"); $q->execute([$r['phone'], $r['sent_at'], $r['sent_at']]); $m = $q->fetch(); $b = $m ? trim((string)$m['body']) : ''; $why = $b !== '' ? 'Wrote back: “' . mb_substr($b, 0, 90) . '”' : 'Replied'; }
        $out[] = ['id' => (int)$r['id'], 'phone' => (string)$r['phone'], 'name' => trim((string)($r['name'] !== '' ? $r['name'] : $r['cname'])), 'status' => $ds, 'why' => $why, 'code' => $code, 'raw' => (string)($r['raw'] ?? ''), 'tries' => max(1, (int)$r['tries']), 'max_tries' => 3, 'next_try' => $r['next_try'], 'send_at' => $r['send_at'],
            'sent_at' => $ds === 'queued' ? null : $r['sent_at'], 'delivered_at' => null, 'text' => ($tp && is_array($vars)) ? wa_tpl_shown($tp, $vars) : '', 'chat' => true,
            'variant' => (string)($r['variant'] ?? 'M') === 'U' ? 'U' : 'M', 'version' => (string)($r['variant'] ?? 'M') === 'U' ? 'Utility' : 'Marketing', 'tpl_used' => (int)($r['tpl_used'] ?? 0)];
    }
    return $out;
}
}

// ---------------------------------------------------------------------------------------------------------------- router
$__wk = (string)($action ?? ($_GET['action'] ?? ''));
if (in_array($__wk, ['wa.camp_tick', 'wa.camp_fast_tick', 'wa.dq_worker', 'wa.rec_run', 'wa.ru_run'], true) && function_exists('wa_overloaded') && wa_overloaded()) json_response(['ok' => true, 'result' => ['skipped' => true, 'busy' => true]]);   // the server is overloaded: this sending round waits a turn (it comes again in seconds), so the HRMS stays reachable
if (isset($pdo) && $pdo instanceof PDO && strpos($__wk, 'wa.') === 0 && function_exists('wa_kill_stale_counts')) wa_kill_stale_counts($pdo);   // stuck heavy counts are cancelled first, so a jammed database frees itself
// 🎯 Ideal day vs actual — on the Orders page: Admin / HR, the Sales Head who watches the quick entries, and every login with the Orders module (editing: Admin / HR and that Sales Head)
if (isset($pdo) && $pdo instanceof PDO && ($__wk === 'wa.camp_ideal' || $__wk === 'wa.camp_ideal_save' || $__wk === 'wa.query_ideal' || $__wk === 'wa.query_ideal_save')) {
    $isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'; $auth = require_auth();
    $okSee = (function_exists('wa_is_admin') && wa_is_admin($pdo, $auth)) || (function_exists('qe_viewer_ok') && qe_viewer_ok($pdo, $auth)) || (function_exists('user_can') && user_can($auth, 'orders'));
    if (!$okSee) json_response(['error' => 'Not allowed.'], 403);
    if (!wa_tables($pdo) || !wa_more_tables($pdo)) json_response(['error' => 'WhatsApp storage is not available — check database permissions.'], 500);
    switch ($__wk) {
        case 'wa.query_ideal': {   // 🧭 Query ideal day vs actual (?day=YYYY-MM-DD, default today)
            $dy = (string)($_GET['day'] ?? ''); if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dy)) { try { $dy = function_exists('wq_day_of') && function_exists('wq_now') ? (string)wq_day_of($pdo, wq_now()) : date('Y-m-d'); } catch (Throwable $e) { $dy = date('Y-m-d'); } }
            json_response(['ok' => true, 'can_edit' => (function_exists('wa_is_admin') && wa_is_admin($pdo, $auth)) || (function_exists('qe_viewer_ok') && qe_viewer_ok($pdo, $auth))] + wa_query_ideal($pdo, $dy));
        }
        case 'wa.query_ideal_save': {   // ✎ the day targets (Shout queries, Query orders, Sunday %)
            if (!((function_exists('wa_is_admin') && wa_is_admin($pdo, $auth)) || (function_exists('qe_viewer_ok') && qe_viewer_ok($pdo, $auth)))) json_response(['error' => 'Only Admin, HR and the Sales Head can change the targets.'], 403);
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405); $in = json_input(); $sh = (int)($in['shout'] ?? 0); $od = (int)($in['orders'] ?? 0); $sn = (int)($in['sunday'] ?? 75);
            if ($sh <= 0 || $od <= 0) json_response(['error' => 'The day targets (Shout queries and Query orders) must be more than 0.'], 422); if ($sn < 10 || $sn > 200) json_response(['error' => 'Sunday % must be between 10 and 200.'], 422);
            setting_set($pdo, 'query_ideal', json_encode(['shout' => $sh, 'orders' => $od, 'sunday' => $sn, 'at' => date('Y-m-d H:i:s'), 'by' => (string)($auth['username'] ?? '')])); try { $pdo->exec("DELETE FROM wa_cp_cache WHERE k LIKE 'qideal1_%'"); } catch (Throwable $e) { }
            json_response(['ok' => true, 'cfg' => wa_query_ideal_cfg($pdo)]);
        }
        case 'wa.camp_ideal': {   // 🎯 ideal day vs actual (?day=YYYY-MM-DD, default today)
            $dy = (string)($_GET['day'] ?? ''); if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dy)) { try { $dy = function_exists('wq_day_of') && function_exists('wq_now') ? (string)wq_day_of($pdo, wq_now()) : date('Y-m-d'); } catch (Throwable $e) { $dy = date('Y-m-d'); } }
            json_response(['ok' => true, 'can_edit' => (function_exists('wa_is_admin') && wa_is_admin($pdo, $auth)) || (function_exists('qe_viewer_ok') && qe_viewer_ok($pdo, $auth))] + wa_camp_ideal($pdo, $dy));
        }
        case 'wa.camp_ideal_save': {   // ✎ the owner's ideal numbers
            if (!((function_exists('wa_is_admin') && wa_is_admin($pdo, $auth)) || (function_exists('qe_viewer_ok') && qe_viewer_ok($pdo, $auth)))) json_response(['error' => 'Only Admin, HR and the Sales Head can change the ideal numbers.'], 403);
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405); $in = json_input(); $rows = [];
            foreach ((array)($in['rows'] ?? []) as $r) { if (!is_array($r) || !preg_match('/^\d{2}:\d{2}$/', (string)($r['t'] ?? ''))) continue; $rows[] = ['t' => (string)$r['t'], 'spend' => max(0, (int)($r['spend'] ?? 0)), 'replies' => max(0, (int)($r['replies'] ?? 0)), 'orders' => max(0, (int)($r['orders'] ?? 0))]; }
            if (!$rows) json_response(['error' => 'Add at least one time.'], 422); $cfg = ['spend' => max(0, (int)($in['spend'] ?? 0)), 'replies' => max(0, (int)($in['replies'] ?? 0)), 'orders' => max(0, (int)($in['orders'] ?? 0)), 'rows' => $rows, 'at' => date('Y-m-d H:i:s'), 'by' => (string)($auth['username'] ?? '')];
            if ($cfg['spend'] <= 0 || $cfg['replies'] <= 0 || $cfg['orders'] <= 0) json_response(['error' => 'The day totals (spend, replies, orders) must be more than 0.'], 422);
            setting_set($pdo, 'camp_ideal', json_encode($cfg)); try { $pdo->exec("DELETE FROM wa_cp_cache WHERE k LIKE 'camp_ideal%'"); } catch (Throwable $e) { } json_response(['ok' => true, 'cfg' => wa_camp_ideal_cfg($pdo)]);
        }
    }
}
if (in_array($__wk, ['wa.msg_rank', 'wa.aud_types', 'wa.aud_check', 'wa.aud_suggest', 'wa.camp_start_now', 'wa.camp_send_skipped', 'wa.camp_snap', 'wa.camp_days', 'wa.camp_hourly', 'wa.cust_summary', 'wa.cust_newdays', 'wa.cust_card', 'wa.camp_hours', 'wa.dq_worker', 'wa.rec_run', 'wa.dq_set', 'wa.rec_report', 'wa.rec_set', 'wa.ru_status', 'wa.ru_run', 'wa.ru_set', 'wa.ru_make', 'wa.ru_restart', 'wa.ru_msg', 'wa.ru_learn', 'wa.camp_fast', 'wa.camp_fast_tick', 'wa.fu_list', 'wa.fu_save', 'wa.fu_del', 'wa.fu_preset', 'wa.camp_list', 'wa.camp_templates', 'wa.camp_get', 'wa.camp_preview', 'wa.camp_freq', 'wa.camp_typed_phones', 'wa.camp_save', 'wa.camp_start', 'wa.camp_send_now', 'wa.camp_resume_all', 'wa.camp_stop_all', 'wa.camp_query_counts', 'wa.camp_pause', 'wa.camp_resume', 'wa.camp_set_tpl', 'wa.camp_cancel', 'wa.camp_del', 'wa.camp_tick', 'wa.camp_suggest', 'wa.camp_best_time', 'wa.camp_people', 'wa.camp_people_csv', 'wa.camp_people_phones', 'wa.camp_text_batch', 'wa.camp_thread', 'wa.reports', 'wa.mix_state', 'wa.camp_mix_set'], true) && !($__wk === 'wa.camp_suggest' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST')) {
    $isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    $auth = require_auth(); wa_guard_admin($pdo, $auth);
    if (!wa_tables($pdo) || !wa_more_tables($pdo) || !function_exists('wa_tpl_tables') || !wa_tpl_tables($pdo)) json_response(['error' => 'WhatsApp storage is not available — check database permissions.'], 500);
    $me = (int)($auth['employee_id'] ?? 0); $cfg = wa_team_cfg($pdo);
    $engine = function () use ($pdo) { $c = (string)setting_get($pdo, 'wa_cron_at', ''); $sd = (string)setting_get($pdo, 'wa_send_at', ''); $last = max((int)strtotime($c), (int)strtotime($sd)); return ['cron_at' => $c, 'cron_ok' => $last > time() - 900]; };
    $tplList = function (bool $forCamp = false) use ($pdo, $isPost) {   // the approved messages; a campaign may also use messages with a photo / video / PDF on top once the template module can send them
        $wabas = wa_wabas($pdo); $o = []; $media = $forCamp && function_exists('wa_tpl_send_components') && function_exists('wa_tpl_sendable');
        foreach ($pdo->query("SELECT * FROM wa_templates ORDER BY star DESC, used DESC, id DESC")->fetchAll() as $r) { $r['buttons'] = json_decode((string)$r['buttons'], true) ?: []; $r['examples'] = json_decode((string)$r['examples'], true) ?: []; $p = wa_tpl_public($pdo, $r, $wabas);
            $hf = strtoupper((string)$r['header_format']); $special = !in_array($hf, ['', 'TEXT'], true);
            if (in_array($p['status'], ['approved', 'partial'], true) && (!$special || $media)) {
                $row = ['id' => $p['id'], 'name' => $p['name'], 'body' => $p['body'], 'vars' => $p['vars'], 'category' => $p['category'], 'status' => $p['status']];
                if ($forCamp) $row += ['header_format' => $hf === 'TEXT' ? '' : $hf, 'footer' => (string)$r['footer'], 'buttons' => $r['buttons'], 'folder' => (string)($r['folder'] ?? ''), 'examples' => array_values((array)($r['examples']['body'] ?? [])), 'language' => (string)$r['language'], 'purpose' => (string)$r['purpose'], 'own_media' => in_array($hf, ['IMAGE', 'VIDEO', 'DOCUMENT'], true) && (int)($r['header_lib_id'] ?? 0) > 0 && !empty($p['sendable'])];   // 🖼 the message has its own photo chosen (Pre-made messages): it can go out without picking a file
                $o[] = $row;
            }
        }
        if ($forCamp && $o) { try { $o = wa_mix_decorate($pdo, $o); } catch (Throwable $e) { } }   // + matrix (a chip per number), twins, utility_state, learned
        return $o;
    };
    switch ($__wk) {
        case 'wa.fu_list': {
            $rows = $pdo->query("SELECT * FROM wa_fu_rules ORDER BY after_min, id")->fetchAll(); $tp = $tplList(); $tn = []; foreach ($tp as $t) $tn[$t['id']] = $t;
            $out = []; foreach ($rows as $r) { $q = $pdo->prepare("SELECT status, COUNT(*) AS n FROM wa_fu_log WHERE rule_id = ? GROUP BY status"); $q->execute([$r['id']]); $c = ['sent' => 0, 'skipped' => 0, 'failed' => 0]; foreach ($q->fetchAll() as $x) $c[$x['status']] = (int)$x['n'];
                $out[] = ['id' => (int)$r['id'], 'name' => $r['name'], 'after_min' => (int)$r['after_min'], 'tpl_id' => (int)$r['tpl_id'], 'active' => (int)$r['active'] === 1, 'tag' => $r['tag'], 'counts' => $c, 'tpl_ok' => isset($tn[(int)$r['tpl_id']]), 'tpl_name' => $tn[(int)$r['tpl_id']]['name'] ?? '']; }
            $names = employee_names_by_id($pdo); $recent = $pdo->query("SELECT l.phone, l.rule_id, l.sent_at, l.status, c.name FROM wa_fu_log l LEFT JOIN wa_contacts c ON c.phone = l.phone ORDER BY l.id DESC LIMIT 15")->fetchAll();
            json_response(['rules' => $out, 'templates' => array_values(array_filter($tp, fn($t) => $t['vars'] <= 1)), 'recent' => $recent, 'engine' => $engine(), 'tags' => WA_TAGS]);
        }
        case 'wa.fu_preset': {
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            if ((int)$pdo->query("SELECT COUNT(*) FROM wa_fu_rules")->fetchColumn() === 0) foreach ([['After 2 hours', 120], ['After 24 hours', 1440], ['After 48 hours', 2880], ['After 30 days', 43200], ['After 60 days', 86400]] as [$n, $m])
                $pdo->prepare("INSERT INTO wa_fu_rules (name, after_min, tpl_id, active, tag, created_at) VALUES (?, ?, 0, 0, '', ?)")->execute([$n, $m, date('Y-m-d H:i:s')]);
            json_response(['ok' => true]);
        }
        case 'wa.fu_save': {
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $in = json_input(); $id = (int)($in['id'] ?? 0); $name = trim(mb_substr((string)($in['name'] ?? ''), 0, 60)); $min = (int)($in['after_min'] ?? 0); $tpl = (int)($in['tpl_id'] ?? 0); $act = !empty($in['active']) ? 1 : 0; $tag = isset(WA_TAGS[(string)($in['tag'] ?? '')]) ? (string)$in['tag'] : '';
            if ($min < 30 || $min > 130 * 1440) json_response(['error' => 'Choose a time between 30 minutes and 130 days.'], 422);
            if ($name === '') $name = 'After ' . ($min >= 1440 ? round($min / 1440, 1) . ' days' : round($min / 60, 1) . ' hours');
            if ($act) { $t = $tpl > 0 ? wa_camp_tpl($pdo, $tpl) : null; if (!$t) json_response(['error' => 'Pick an approved pre-made message first (without a photo on top).'], 422); if ($t['nvars'] > 1) json_response(['error' => 'A follow-up message can have only one variable — the customer’s name.'], 422); }
            if ($id > 0) $pdo->prepare("UPDATE wa_fu_rules SET name = ?, after_min = ?, tpl_id = ?, active = ?, tag = ? WHERE id = ?")->execute([$name, $min, $tpl, $act, $tag, $id]);
            else { $pdo->prepare("INSERT INTO wa_fu_rules (name, after_min, tpl_id, active, tag, created_at) VALUES (?, ?, ?, ?, ?, ?)")->execute([$name, $min, $tpl, $act, $tag, date('Y-m-d H:i:s')]); $id = (int)$pdo->lastInsertId(); }
            json_response(['ok' => true, 'id' => $id]);
        }
        case 'wa.fu_del': {
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $id = (int)(json_input()['id'] ?? 0); $pdo->prepare("DELETE FROM wa_fu_rules WHERE id = ?")->execute([$id]); json_response(['ok' => true]);
        }
        case 'wa.camp_list': {
            wa_camp_start_due($pdo);
            $GLOBALS['__wa_lim_cache_ok'] = empty($_GET['fresh']);   // 30 s memory of the 24-hour room count (not on 🔄 Refresh)
            if (!empty($_GET['fresh'])) $GLOBALS['__wa_camp_fresh'] = true;   // 🔄 Refresh: read every number again
            $hide = ''; try { $pdo->query("SELECT smart_plan FROM wa_campaigns LIMIT 0"); $hide = 'WHERE smart_plan = 0 '; } catch (PDOException $e) { }   // the campaigns of a Smart plan are shown on the Smart screens
            $lim = isset($_GET['limit']) ? max(1, min(100, (int)$_GET['limit'])) : 40; $off = max(0, (int)($_GET['offset'] ?? 0));   // ⚡ the screen asks for a few campaigns at a time ("Load more" asks for the next ones)
            $rows = $pdo->query("SELECT * FROM wa_campaigns " . $hide . "ORDER BY id DESC LIMIT " . $lim . " OFFSET " . $off)->fetchAll(); $out = []; $totalCamps = (int)$pdo->query("SELECT COUNT(*) FROM wa_campaigns " . $hide)->fetchColumn();
            foreach ($rows as $r) { $r['audience'] = json_decode((string)$r['audience'], true) ?: []; $r['vars'] = json_decode((string)$r['vars'], true) ?: []; $r['extra'] = json_decode((string)($r['extra'] ?? ''), true) ?: []; $out[] = wa_camp_public($pdo, $r, false, $cfg); try { $__o = &$out[count($out) - 1]; if (in_array((string)$r['status'], ['running', 'paused'], true) && (int)($__o['counts']['sent'] ?? 0) + (int)($__o['counts']['held'] ?? 0) === 0) $__o['why'] = wa_camp_wait_reason($pdo, $r); unset($__o); } catch (Throwable $e) { } }
            { $recBy = wa_rec_counts($pdo, array_column($out, 'id')); foreach ($out as $k0 => $o0) $out[$k0]['rec'] = $recBy[(int)$o0['id']] ?? ['tried' => 0, 'recovered' => 0]; }
            { $ruBy = function_exists('wa_ru_counts') ? wa_ru_counts($pdo, array_column($out, 'id')) : []; foreach ($out as $k0 => $o0) $out[$k0]['ru'] = $ruBy[(int)$o0['id']] ?? ['ru_sent' => 0, 'ru_del' => 0, 'ru_fail' => 0, 'mix_sent' => 0, 'mix_del' => 0]; $fam = function_exists('wa_ru_fam_states') ? wa_ru_fam_states($pdo, array_column($out, 'tpl_id')) : []; foreach ($out as $k0 => $o0) $out[$k0]['ru']['fam'] = $fam[(int)($o0['tpl_id'] ?? 0)] ?? null; } { $rst = function_exists('wa_ru_restart_stats') ? wa_ru_restart_stats($pdo, array_column($out, 'id')) : []; foreach ($out as $k0 => $o0) $out[$k0]['ru']['restart'] = $rst[(int)$o0['id']] ?? null; }   // 💸 utility sent / delivered per campaign, for the colour line   // 🔁 retried / delivered again, per campaign
            if ($off > 0) json_response(['campaigns' => $out, 'total' => $totalCamps, 'offset' => $off]);   // "Load more": only the next campaigns — numbers, limits and the engine are already on the screen
            $health = wa_camp_health($pdo); $caps = wa_number_caps($pdo, $health); $nums = [];
            $campOk = []; foreach ($pdo->query("SELECT * FROM wa_numbers")->fetchAll() as $r0) $campOk[(int)$r0['id']] = [(int)($r0['camp_ok'] ?? 1) === 1, (string)($r0['display'] ?? ''), !empty($r0['retired'])];
            foreach ($health as $h) { $c = $caps[(int)$h['id']] ?? null; if ($c) $nums[] = ['id' => (int)$h['id'], 'label' => $h['label'], 'display' => (string)($h['display'] ?? ($campOk[(int)$h['id']][1] ?? '')), 'quality' => $h['quality'], 'status' => (string)($h['status'] ?? ''), 'camp_ok' => $campOk[(int)$h['id']][0] ?? false, 'retired' => $campOk[(int)$h['id']][2] ?? false, 'cap' => $c['cap'], 'used' => $c['used'], 'left' => $c['left'], 'why' => $c['why']]; }
            $pc = []; foreach ((function_exists('wa_piece_all') ? wa_piece_all($pdo, true) : []) as $slot => $l) $pc[$slot] = count($l);
            $lite = !empty($_GET['lite']);   // ⚡ the list screen does not need the message library (it is the slowest part: one row per message with its per-number matrix); the New-campaign wizard asks for it by itself (wa.camp_templates)
            $fastNow = ['ids' => array_keys(wa_camp_fast_all($pdo)), 'now' => time()];
            $schedN = 0; try { $schedN = (int)$pdo->query("SELECT COUNT(*) FROM wa_campaigns WHERE status = 'scheduled'" . ($hide !== '' ? ' AND smart_plan = 0' : ''))->fetchColumn(); } catch (Throwable $e) { }
            $respCp = ['campaigns' => $out, 'total' => $totalCamps, 'offset' => 0, 'sched' => $schedN, 'fast' => $fastNow, 'rec_status' => wa_rec_status($pdo), 'ru_status' => (function () use ($pdo) { try { return wa_ru_status($pdo); } catch (Throwable $e) { return null; } })(), 'dq' => wa_dq_status($pdo), 'spend' => wa_camp_spend_today($pdo, !empty($_GET['fresh'])), 'lite' => $lite, 'templates' => $lite ? [] : $tplList(true), 'numbers' => $nums, 'portfolio' => $caps['_port'] ?? null, 'engine' => $engine(), 'tags' => WA_TAGS, 'pieces' => $pc, 'window' => wa_camp_window($pdo), 'can_media' => function_exists('wa_tpl_send_components') && function_exists('wa_tpl_sendable')]; if ($lite) wa_cpc_put($pdo, 'camp_list', $respCp); json_response($respCp);
        }
        case 'wa.camp_templates': {
            // ⚡ the message library is the slowest answer (about 50 s): remembered 2 minutes, so the New-campaign form opens at once. When the copy is older, or the library was changed, the OLD copy is sent at once and ONE
            // process rebuilds it after the answer (a database lock); before, every call after the 2 minutes rebuilt it at the same time (14 calls in 5 minutes, 23% of all request time). 🔄 (fresh) and a copy older than 6 h build now.
            $hit = wa_cpc_get($pdo, 'camp_tpls1'); $__fresh = !empty($_GET['fresh']); $__dirty = (int)setting_get($pdo, 'wa_tpl_dirty', '0');
            if ($hit && !$__fresh && $hit['age'] < 120 && (time() - (int)$hit['age']) > $__dirty) json_response($hit['v']);
            $__build = function () use ($pdo, $tplList) {
                $pc = []; foreach ((function_exists('wa_piece_all') ? wa_piece_all($pdo, true) : []) as $slot => $l) $pc[$slot] = count($l);
                $resp = ['templates' => $tplList(true), 'pieces' => $pc, 'can_media' => function_exists('wa_tpl_send_components') && function_exists('wa_tpl_sendable')]; try { wa_cpc_put($pdo, 'camp_tpls1', $resp); } catch (Throwable $e) { }
                return $resp;
            };
            $__got = 0; try { $__got = (int)$pdo->query("SELECT GET_LOCK('wa_camp_tpls', 0)")->fetchColumn(); } catch (Throwable $e) { }
            if ($hit && !$__fresh && $hit['age'] < 21600) {
                if ($__got === 1) register_shutdown_function(function () use ($pdo, $__build) { if (function_exists('hrms_release')) hrms_release(); ignore_user_abort(true); @set_time_limit(300); try { $__build(); } catch (Throwable $e) { } try { $pdo->query("SELECT RELEASE_LOCK('wa_camp_tpls')"); } catch (Throwable $e) { } });
                json_response($hit['v']);
            }
            try { $resp = $__build(); } finally { if ($__got === 1) { try { $pdo->query("SELECT RELEASE_LOCK('wa_camp_tpls')"); } catch (Throwable $e) { } } }
            json_response($resp);
        }
        case 'wa.camp_get': {
            $c = wa_camp_row($pdo, (int)($_GET['id'] ?? 0)); if (!$c) json_response(['error' => 'Campaign not found.'], 404);
            $o = wa_camp_public($pdo, $c, true, $cfg); $o['result'] = wa_camp_result($pdo, $c, $cfg, true); $o['mix'] = $o['result']['mix'] ?? $o['mix'] ?? null; json_response(['campaign' => $o, 'engine' => $engine()]);
        }
        case 'wa.camp_typed_phones': {   // the wizard's "typed message" choice: who is picked, and who of them wrote in the last 24 h (only they can get typed text)
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $in = json_input(); [$send, $st] = wa_camp_audience($pdo, (array)($in['audience'] ?? []), 0); $out = []; $win = date('Y-m-d H:i:s', time() - 86000);
            $ph = array_column($send, 'phone'); $inw = [];
            foreach (array_chunk($ph, 1000) as $ch) { $q = $pdo->prepare("SELECT phone FROM wa_contacts WHERE last_in_at >= ? AND phone IN (" . implode(',', array_fill(0, count($ch), '?')) . ")"); $q->execute(array_merge([$win], $ch)); foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $p0) $inw[(string)$p0] = 1; }
            foreach ($send as $r) { if (count($out) >= 20000) break; $out[] = ['phone' => (string)$r['phone'], 'name' => (string)$r['name'], 'win' => isset($inw[(string)$r['phone']]) ? 1 : 0]; }
            json_response(['ok' => true, 'people' => $out, 'total' => count($send), 'stats' => $st]);
        }
        case 'wa.camp_freq': {   // how many campaign messages the picked customers already got in the last N days (so the owner can leave the heavily messaged ones out)
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405); $in = json_input(); $aud = (array)($in['audience'] ?? []); unset($aud['xf']); $days = max(1, min(60, (int)($in['days'] ?? 7)));
            @set_time_limit(120); [$send, $st] = wa_camp_audience($pdo, $aud, 0); $cnt = wa_camp_msg_counts($pdo, array_column($send, 'phone'), $days); $ge = [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0]; $dist = [0 => 0, 1 => 0, 2 => 0, 3 => 0, 4 => 0];
            foreach ($send as $r) { $n = (int)($cnt[(string)$r['phone']] ?? 0); $dist[min(4, $n)]++; for ($k = 1; $k <= 5; $k++) if ($n >= $k) $ge[$k]++; }
            json_response(['ok' => true, 'total' => count($send), 'days' => $days, 'dist' => $dist, 'ge' => $ge]);
        }
        case 'wa.camp_preview': {
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $in = json_input(); $aud = (array)($in['audience'] ?? []); $freq = max(0, min(60, (int)($in['freq_days'] ?? 3))); if (isset($in['push']) && in_array((string)$in['push'], ['careful', 'normal', 'aggressive', 'very'], true)) $freq = wa_camp_push((string)$in['push'])['freq'];
            $aud['got_tpl'] = (int)($in['tpl_id'] ?? 0); [$send, $st] = wa_camp_audience($pdo, $aud, $freq, true); $t = (int)($in['tpl_id'] ?? 0) ? wa_camp_tpl($pdo, (int)$in['tpl_id'], true, (int)($in['media_lib_id'] ?? 0)) : null;
            $health = wa_camp_health($pdo); $caps = wa_number_caps($pdo, $health); $room = 0; foreach ($caps as $k => $c) if ($k !== '_port') $room += $c['left']; $port = $caps['_port']; $roomNow = min($room, $port['left']);
            $rate = $t && $t['category'] === 'UTILITY' ? $cfg['rate_utility'] : $cfg['rate_marketing']; $warn = [];
            if ($st['send'] > $roomNow) $warn[] = 'Room today is ' . number_format($roomNow) . ' messages (slow start + Meta’s daily limit' . ($port['assumed'] ? ' — Meta did not tell the limit, 250 assumed' : ' of ' . number_format($port['tier'])) . '). The rest continues automatically as room frees up — about ' . max(1, (int)ceil($st['send'] / max(1, $roomNow))) . ' day(s).';
            if (($aud['src'] ?? 'contacts') !== 'contacts') $warn[] = 'These people did not write to you first. Send only to customers who agreed to receive WhatsApp messages from you — Meta can block a number that gets reports.';
            $sample = array_map(fn($r) => ['name' => $r['name'], 'phone' => $r['phone']], array_slice($send, 0, 5));
            if (!wa_camp_in_window($pdo, wa_camp_now()) && empty($in['own_hour'])) $warn[] = 'Nothing is sent between ' . ((wa_camp_window($pdo)[1] - 12)) . ' pm and ' . wa_camp_window($pdo)[0] . ' am. If you start now, sending begins at ' . wa_camp_window($pdo)[0] . ' am.';
            $push = wa_camp_push((string)($in['push'] ?? 'normal')); $perMin = max(1, (int)($in['rate'] ?? 60) * $push['mult']);
            $mix = null; if ($t) { try { $want = !array_key_exists('mix', $in) || !empty($in['mix']); $mix = wa_mix_estimate($pdo, $send, (int)$t['id'], $cfg) + ['on' => $want]; } catch (Throwable $e) { $mix = null; } }
            // "each person at their best hour": when would they get it? (counted on up to 3,000 of them) — so the owner can choose "send now" instead
            $plan = null;
            if (!empty($in['own_hour']) && $send) {
                $base = max(wa_camp_now(), !empty($in['start_at']) ? (int)strtotime((string)$in['start_at']) : 0); $smp = array_slice($send, 0, 3000); $hrs = wa_camp_user_hours($pdo, array_column($smp, 'phone'));
                $b = ['soon' => 0, 'today' => 0, 'tomorrow' => 0, 'later' => 0]; $first = 0; $last = 0; $endToday = strtotime('tomorrow', $base);
                foreach ($smp as $r) { $ts = wa_camp_send_at($pdo, $base, (int)($hrs[$r['phone']] ?? 19), $r['phone']); $first = $first ? min($first, $ts) : $ts; $last = max($last, $ts);
                    if ($ts <= $base + 3600) $b['soon']++; elseif ($ts < $endToday) $b['today']++; elseif ($ts < $endToday + 86400) $b['tomorrow']++; else $b['later']++; }
                $k = count($send) / max(1, count($smp)); foreach ($b as $x => $n) $b[$x] = (int)round($n * $k);
                $plan = $b + ['first' => $first ? date('Y-m-d H:i:s', $first) : '', 'last' => $last ? date('Y-m-d H:i:s', $last) : ''];
            }
            $uSplit = null; if ((string)($in['kind'] ?? '') === 'util' && function_exists('wa_util_split')) { try { $uSplit = wa_util_split($pdo, array_column($send, 'phone'), (int)($in['ord_days'] ?? 60)); } catch (Throwable $e) { } }
            $uOk = null; if ((string)($in['kind'] ?? '') !== 'util' && function_exists('wa_util_split')) { try { $uOk = wa_util_split($pdo, array_slice(array_column($send, 'phone'), 0, 20000), 30); } catch (Throwable $e) { } }   // 💸 how many may get the utility version (wrote or ordered in the last 30 days)
            $byNum = []; try { $byNum = wa_camp_num_plan($pdo, array_slice(array_column($send, 'phone'), 0, 5000), (int)($in['switch_after'] ?? 2)); } catch (Throwable $e) { }   // 📱 which number would send to whom
            json_response(['util_split' => $uSplit, 'util_ok' => $uOk, 'rate_u' => (float)$cfg['rate_utility'], 'by_num' => $byNum, 'own_plan' => $plan, 'mix' => $mix, 'cost_with_mix' => $mix && !empty($mix['on']) ? round($st['send'] * $rate - $mix['est_saving'], 2) : null, 'stats' => $st, 'cost' => round($st['send'] * $rate, 2), 'rate' => $rate, 'room_today' => $roomNow, 'warnings' => $warn, 'sample' => $sample, 'per_minute' => min(1500, $perMin), 'minutes' => (int)ceil($st['send'] / min(1500, $perMin))]);
        }
        case 'wa.camp_save': {
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $in = json_input(); $id = (int)($in['id'] ?? 0); $name = trim(mb_substr((string)($in['name'] ?? ''), 0, 80));
            $audType = trim(mb_substr(preg_replace('/\s+/u', ' ', (string)($in['aud_type'] ?? '')), 0, 60)); if ($audType !== '') $audType = wa_aud_canon($pdo, $audType);
            $dOk = fn($v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v) && strtotime((string)$v) ? (string)$v : null; $audFrom = $dOk($in['aud_from'] ?? ''); $audTo = $dOk($in['aud_to'] ?? '');
            if ($audFrom && $audTo && $audFrom > $audTo) [$audFrom, $audTo] = [$audTo, $audFrom];
            if ($name === '' && ($audType !== '' || $audFrom)) $name = mb_substr(wa_aud_name($audType, $audFrom, $audTo), 0, 80);   // the campaign names itself: type + dates
            if ($name === '') json_response(['error' => 'Give the campaign a name.'], 422);
            $libId = max(0, (int)($in['media_lib_id'] ?? 0)); $isUtilC = (string)($in['kind'] ?? '') === 'util';
            if ($isUtilC) {   // 💸 utility follow-up campaign: the standard follow-up messages; at least one must be approved
                $pool = function_exists('wa_util_pool_usable') ? wa_util_pool_usable($pdo) : []; if (!$pool) json_response(['error' => 'None of the utility follow-up messages is approved by Meta yet. Press “Create the 6 messages” and wait for approval (minutes to a few hours).'], 422);
                usort($pool, fn($a, $b) => $b['nvars'] <=> $a['nvars']); $in['tpl_id'] = (int)$pool[0]['id']; $libId = 0; $in['vars'] = array_fill(0, (int)$pool[0]['nvars'], ['src' => 'name', 'val' => '', 'slot' => '']);
            }
            $t = wa_camp_tpl($pdo, (int)($in['tpl_id'] ?? 0), true, $libId);
            if (!$t) { $t0 = (int)($in['tpl_id'] ?? 0) ? wa_tpl_row($pdo, (int)$in['tpl_id']) : null; $hf0 = $t0 ? strtoupper((string)$t0['header_format']) : ''; json_response(['error' => $t0 && in_array($hf0, ['IMAGE', 'VIDEO', 'DOCUMENT'], true) && !$libId && empty($t0['header_lib_id']) ? 'This message has a photo, video or PDF on top. Choose the file to send in step 2 first.' : 'Pick an approved pre-made message that can be sent.'], 422); }
            $hf = strtoupper((string)$t['header_format']);
            if ($libId > 0) {   // the chosen file must exist and fit the header of the message
                $lib = function_exists('wa_lib_row') ? wa_lib_row($pdo, $libId) : null; if (!$lib) json_response(['error' => 'The chosen photo or video was not found in the library.'], 422);
                $want = ['IMAGE' => 'image', 'VIDEO' => 'video', 'DOCUMENT' => 'document'][$hf] ?? ''; if ($want !== '' && (string)$lib['kind'] !== $want) json_response(['error' => 'This message needs a ' . ['image' => 'photo', 'video' => 'video', 'document' => 'PDF'][$want] . ' on top, but you chose a ' . $lib['kind'] . '.'], 422);
                if ($want === '') $libId = 0;   // a message without a media header ignores a chosen file
            }
            $specs = wa_camp_vars_norm((array)($in['vars'] ?? []), (int)$t['nvars']); $bad = wa_camp_vars_check($pdo, $specs); if ($bad !== '') json_response(['error' => $bad], 422);
            $legacy = true; foreach ((array)($in['vars'] ?? []) as $x) if (is_array($x)) $legacy = false;
            $vars = $legacy ? array_slice(array_map(fn($x) => $x['val'], array_slice($specs, 1)), 0, 8) : $specs;   // an old-style request (plain texts) is stored the old way
            $ex = (array)($in['extra'] ?? []); $extra = []; foreach (['coupon', 'url_suffix', 'name', 'address'] as $k) if (!empty($ex[$k])) $extra[$k] = wa_camp_clean_var((string)$ex[$k], 200);
            foreach (['lat', 'lng'] as $k) if (isset($ex[$k]) && is_numeric($ex[$k])) $extra[$k] = (float)$ex[$k]; if (!empty($ex['expires_hours'])) $extra['expires_hours'] = max(1, min(720, (int)$ex['expires_hours'])); if (isset($ex['retries']) && (int)$ex['retries'] >= 1 && (int)$ex['retries'] < 3) $extra['retries'] = (int)$ex['retries'];
            if (!empty($ex['numbers']) && is_array($ex['numbers'])) {   // "Send from": only numbers that are CONNECTED at Meta and switched on for campaigns can be chosen
                $okN = []; foreach (wa_camp_health($pdo) as $h) if ((string)($h['status'] ?? '') === 'CONNECTED') $okN[(int)$h['id']] = true;
                foreach ($pdo->query("SELECT id, camp_ok FROM wa_numbers")->fetchAll() as $r0) if ((int)$r0['camp_ok'] !== 1) unset($okN[(int)$r0['id']]);
                $pick = array_values(array_filter(array_map('intval', $ex['numbers']), fn($x) => isset($okN[$x])));
                if (!$pick) json_response(['error' => 'None of the chosen numbers can send right now (pending / not connected / switched off for campaigns). Choose a connected number.'], 422);
                $extra['numbers'] = $pick;
                $w = []; foreach ((array)($ex['num_w'] ?? []) as $k => $v) if (in_array((int)$k, $pick, true) && (float)$v > 0) $w[(int)$k] = min(100, round((float)$v, 1)); if (count($w) >= 2) $extra['num_w'] = $w;
            }
            foreach (['gap_days' => 60, 'bought_days' => 365] as $k0 => $mx0) if (isset($ex[$k0]) && $ex[$k0] !== '') $extra[$k0] = max(0, min($mx0, (int)$ex[$k0]));   // the "Who to leave out" choices of the campaign (0 = send to them too) — the sender reads them
            foreach (['leave_fu', 'skip_ignored', 'keep_unreach'] as $k0) if (isset($ex[$k0])) $extra[$k0] = (int)$ex[$k0] !== 0 ? 1 : 0;
            if ((int)($ex['u_pct'] ?? 0) > 0 && (!empty($ex['u_tpl']) || !empty($ex['u_auto']))) {   // the owner's utility share for this campaign, 5–80 %: all approved utility versions of the message (u_auto) or one chosen (u_tpl)
                if (!empty($ex['u_tpl'])) { $ur = wa_diag_row_tpl($pdo, (int)$ex['u_tpl']); if (!$ur || strtoupper((string)$ur['category']) !== 'UTILITY') json_response(['error' => 'The utility version must be a Utility message.'], 422); $extra['u_tpl'] = (int)$ur['id']; }
                if (!empty($ex['u_auto'])) $extra['u_auto'] = 1; $extra['u_pct'] = max(5, min(100, (int)$ex['u_pct']));   // the owner chooses 5–100 %
            }
            if (strtoupper((string)($t['category'] ?? '')) === 'MARKETING' && empty($extra['u_pct']) && empty($ex['u_off'])) { $extra['u_auto'] = 1; $extra['u_pct'] = 20; }
            if (!empty($ex['u_off'])) { unset($extra['u_auto'], $extra['u_tpl']); $extra['u_pct'] = 0; $extra['u_off_owner'] = 1; }   // 🔕 the owner turned utility OFF: the whole campaign goes as marketing
            if ($isUtilC) { unset($extra['u_auto'], $extra['u_tpl']); $extra['kind'] = 'util'; $extra['u_pct'] = 100; $extra['ord_days'] = in_array((int)($ex['ord_days'] ?? 60), [30, 60, 90, 120, 180], true) ? (int)$ex['ord_days'] : 60; $extra['offer'] = mb_substr(trim((string)($ex['offer'] ?? '')), 0, 900); }   // always on (owner's rule): every marketing campaign mixes in utility, 20 % unless chosen   // how many tries a failed message gets (1-3; 3 = the normal way)
            if ((string)setting_get($pdo, 'wa_camp_aud_mt', '') !== '1') { try { $pdo->exec("ALTER TABLE wa_campaigns MODIFY audience MEDIUMTEXT NULL"); setting_set($pdo, 'wa_camp_aud_mt', '1'); } catch (Throwable $e) { error_log('wa_campaigns audience widen: ' . $e->getMessage()); } }   // a pasted list of 10,000 numbers is far bigger than TEXT (64 KB): "Data too long for column 'audience'"
            $aud = (array)($in['audience'] ?? []); $aud['src'] = in_array($aud['src'] ?? '', ['contacts', 'all', 'paste'], true) ? $aud['src'] : 'contacts'; $aud['paste'] = mb_substr((string)($aud['paste'] ?? ''), 0, 3000000);
            $rate = max(1, min(1500, (int)($in['rate'] ?? 60))); $win = trim((string)($in['win_end'] ?? '')); $win = $win !== '' && strtotime($win) ? date('Y-m-d H:i:s', strtotime($win)) : null; $start = trim((string)($in['start_at'] ?? '')); $start = $start !== '' && strtotime($start) ? date('Y-m-d H:i:s', strtotime($start)) : null;
            $push = in_array((string)($in['push'] ?? ''), ['careful', 'normal', 'aggressive', 'very'], true) ? (string)$in['push'] : 'normal';
            $freq = isset($in['push']) ? wa_camp_push($push)['freq'] : max(0, min(60, (int)($in['freq_days'] ?? 3))); $sw = max(1, min(5, (int)($in['switch_after'] ?? 2)));
            $retry = !empty($in['retry']) ? 1 : 0; $own = !empty($in['own_hour']) ? 1 : 0; $defH = max(0, min(23, (int)($in['def_hour'] ?? 19))); $folder = preg_replace('/[^a-z0-9_]/', '', strtolower((string)($in['media_folder'] ?? ''))) ?: '';
            $prevEx = []; if ($id > 0) { $c = wa_camp_row($pdo, $id); if (!$c) json_response(['error' => 'Campaign not found.'], 404); if (!in_array($c['status'], ['draft', 'paused'], true)) json_response(['error' => 'Only a draft or a paused campaign can be changed.'], 422); $prevEx = is_array($c['extra'] ?? null) ? $c['extra'] : []; }
            $twinsNow = wa_mix_twins($pdo, (int)$t['id']);   // mix: on unless switched off (an old campaign that never had it stays as it was); tpl_u: the utility twin it is linked to (0 = Claude picks the best approved one)
            $extra['mix'] = array_key_exists('mix', $in) ? !empty($in['mix']) : (array_key_exists('mix', $prevEx) ? !empty($prevEx['mix']) : true); $tu = (int)($in['tpl_u'] ?? ($prevEx['tpl_u'] ?? 0)); $okTu = false; foreach ($twinsNow as $tw) if ((int)$tw['id'] === $tu) $okTu = true; $bt = wa_mix_best_twin($pdo, $twinsNow); $extra['tpl_u'] = $okTu ? $tu : ($bt ? (int)$bt['id'] : 0);
            $vals = [$name, (int)$t['id'], json_encode($aud, JSON_UNESCAPED_UNICODE), json_encode($vars, JSON_UNESCAPED_UNICODE), $rate, $win, $start, $freq, $sw, $libId, mb_substr($folder, 0, 40), $push, $retry, $own, $defH, json_encode($extra, JSON_UNESCAPED_UNICODE)];
            if ($id > 0) { $pdo->prepare("UPDATE wa_campaigns SET name = ?, tpl_id = ?, audience = ?, vars = ?, rate = ?, win_end = ?, start_at = ?, freq_days = ?, switch_after = ?, media_lib_id = ?, media_folder = ?, push = ?, retry = ?, own_hour = ?, def_hour = ?, extra = ? WHERE id = ?")->execute(array_merge($vals, [$id])); }
            else { $pdo->prepare("INSERT INTO wa_campaigns (name, tpl_id, audience, vars, rate, win_end, start_at, freq_days, switch_after, media_lib_id, media_folder, push, retry, own_hour, def_hour, extra, status, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'draft', ?, ?)")->execute(array_merge($vals, [$me, date('Y-m-d H:i:s')])); $id = (int)$pdo->lastInsertId(); }
            try { $pdo->prepare("UPDATE wa_campaigns SET aud_type = ?, aud_from = ?, aud_to = ? WHERE id = ?")->execute([$audType, $audFrom, $audTo, $id]); if ($audType !== '') wa_aud_remember($pdo, $audType); } catch (Throwable $e) { error_log('aud tag: ' . $e->getMessage()); }
            json_response(['ok' => true, 'id' => $id, 'name' => $name]);
        }
        case 'wa.aud_types': { json_response(['types' => wa_aud_list($pdo)]); }
        case 'wa.aud_check': {   // the owner typed a new customer type: does it already exist (any spelling)? if not, Claude tidies the name and says what it understood
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $txt = trim(mb_substr((string)(json_input()['text'] ?? ''), 0, 200)); if ($txt === '') json_response(['error' => 'Type the customer type first.'], 422);
            $list = wa_aud_list($pdo); $k = wa_aud_key($txt); foreach ($list as $x) if (wa_aud_key($x['name']) === $k) json_response(['exists' => true, 'name' => $x['name'], 'understood' => 'This type already exists, so no new one is made.']);
            $names = array_column($list, 'name'); $name = mb_substr($txt, 0, 60); $under = ''; $match = '';
            if (function_exists('wa_tpl_model')) {
                $sch = ['type' => 'OBJECT', 'properties' => ['understood' => ['type' => 'STRING'], 'name' => ['type' => 'STRING'], 'same_as' => ['type' => 'STRING']], 'required' => ['understood', 'name', 'same_as']];
                [$ok, $v] = wa_tpl_model('You help a perfume shop owner group customers. He typed a new customer type (English, Hindi or Gujarati). Say in ONE plain-English sentence how you understood it (understood). Give a short clean name of at most 4 words (name). If it clearly means the SAME group as one of the existing types listed, put that existing name exactly in same_as, otherwise an empty string.', "TYPED: " . $txt . "\nEXISTING TYPES: " . json_encode($names, JSON_UNESCAPED_UNICODE), $sch, 400);
                if ($ok && is_array($v)) { $under = mb_substr((string)($v['understood'] ?? ''), 0, 300); $nm = trim(mb_substr((string)($v['name'] ?? ''), 0, 60)); if ($nm !== '') $name = $nm; $sa = trim((string)($v['same_as'] ?? '')); foreach ($names as $n0) if ($sa !== '' && wa_aud_key($n0) === wa_aud_key($sa)) $match = $n0; }
            }
            if ($match !== '') json_response(['exists' => true, 'name' => $match, 'understood' => ($under !== '' ? $under . ' ' : '') . 'This is the same as the existing type “' . $match . '”.']);
            foreach ($list as $x) if (wa_aud_key($x['name']) === wa_aud_key($name)) json_response(['exists' => true, 'name' => $x['name'], 'understood' => 'This type already exists, so no new one is made.']);
            json_response(['exists' => false, 'name' => $name, 'understood' => $under !== '' ? $under : 'A new customer type.']);
        }
        case 'wa.aud_suggest': {   // what to do for a customer type, from the last 5 days of own data: best message, best hours, today's room, expected cost and replies
            $type = trim((string)($_GET['type'] ?? '')); $o = ['type' => $type, 'enough' => false];
            $rk = wa_msg_rank($pdo, 5, 3600, false, $type); $rows = array_values(array_filter($rk['rows'] ?? [], fn($x) => !$x['low'])); usort($rows, fn($a, $b) => $b['rep'] <=> $a['rep'] ?: $b['d'] <=> $a['d']);
            if ($type !== '' && !$rows) { $rk = wa_msg_rank($pdo, 5, 3600, false, ''); $rows = array_values(array_filter($rk['rows'] ?? [], fn($x) => !$x['low'])); usort($rows, fn($a, $b) => $b['rep'] <=> $a['rep'] ?: $b['d'] <=> $a['d']); $o['fallback'] = true; } else $o['enough'] = $type === '' ? true : count($rows) > 0;
            $o['best'] = array_map(fn($x) => ['id' => $x['id'], 'name' => $x['name'], 'n' => $x['n'], 'd' => $x['d'], 'rep' => $x['rep'], 'cost' => $x['cost']], array_slice($rows, 0, 3));
            $hs = wa_dq_hour_scores($pdo); $hh = []; foreach (($hs['hours'] ?? []) as $h => $x) if (($x['n'] ?? 0) >= 300) $hh[(int)$h] = (float)($x['m'] ?? $x['mult'] ?? 1); arsort($hh); $o['hours'] = array_slice(array_keys($hh), 0, 3); $o['learning'] = !empty($hs['learning']);
            $st = wa_dq_status($pdo); $o['room'] = ['used' => (int)($st['used'] ?? 0), 'daily' => (int)(wa_dq_cfg($pdo)['daily'] ?? 0), 'hourly' => (int)($st['cap'] ?? 0)]; $o['room']['left'] = max(0, $o['room']['daily'] - $o['room']['used']);
            $R = function_exists('wab_rates') ? wab_rates($pdo) : ['marketing' => 1.09]; $o['rate'] = (float)$R['marketing']; $d = $rows ? $rows[0]['d'] : 0; $rp = $rows ? $rows[0]['rep'] : 0; $o['rate_d'] = $d; $o['rate_rep'] = $rp;
            json_response($o);
        } {   // admin: why is a number at 40%? every state row + latest changes + settings + the plan of one campaign
            $o = wa_mix_dump($pdo, (int)($_GET['tpl_id'] ?? 0), (int)($_GET['number_id'] ?? 0));
            if ((int)($_GET['camp_id'] ?? 0) > 0) { $c = wa_camp_row($pdo, (int)$_GET['camp_id']); if ($c) $o['campaign'] = wa_mix_report($pdo, $c, $cfg, true); }
            $o['auto'] = function_exists('wa_tpl_auto_status') ? wa_tpl_auto_status($pdo) : null; json_response($o);
        }
        case 'wa.camp_mix_set': {   // the switch on a running / paused / draft campaign: {id, on}; takes effect on the next batch, nothing restarts
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $in = json_input(); $c = wa_camp_row($pdo, (int)($in['id'] ?? 0)); if (!$c) json_response(['error' => 'Campaign not found.'], 404);
            if (in_array($c['status'], ['done', 'cancelled'], true)) json_response(['error' => 'This campaign has finished.'], 422);
            $ex2 = is_array($c['extra'] ?? null) ? $c['extra'] : []; $ex2['mix'] = !empty($in['on']); $pdo->prepare("UPDATE wa_campaigns SET extra = ? WHERE id = ?")->execute([json_encode($ex2, JSON_UNESCAPED_UNICODE), $c['id']]); $c = wa_camp_row($pdo, (int)$c['id']); json_response(['ok' => true, 'mix' => wa_mix_report($pdo, $c, $cfg, true)]);
        }
        case 'wa.camp_start': {
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $c = wa_camp_row($pdo, (int)(json_input()['id'] ?? 0)); if (!$c) json_response(['error' => 'Campaign not found.'], 404);
            if ($c['status'] === 'paused') { $pdo->prepare("UPDATE wa_campaigns SET status = 'running', note = '' WHERE id = ?")->execute([$c['id']]); json_response(['ok' => true, 'queued' => 0]); }
            if ($c['status'] !== 'draft') json_response(['error' => 'This campaign was already started.'], 422);
            $t = wa_camp_tpl($pdo, (int)$c['tpl_id'], true, (int)$c['media_lib_id']); if (!$t) json_response(['error' => 'The pre-made message is not approved, or its photo / video is missing.'], 422);
            $bad = wa_camp_vars_check($pdo, wa_camp_vars_norm($c['vars'], (int)$t['nvars'])); if ($bad !== '') json_response(['error' => $bad], 422);
            $aud = $c['audience']; if (($aud['src'] ?? 'contacts') !== 'contacts' && empty(json_input()['consent'])) json_response(['error' => 'Tick the box to confirm these customers agreed to receive WhatsApp messages from you.'], 422);
            $aud['got_tpl'] = (int)$c['tpl_id']; $aud['got_cid'] = (int)$c['id']; [$send, $st] = wa_camp_audience($pdo, $aud, (int)$c['freq_days']); if (!$send) json_response(['error' => 'Nobody is left to message with these filters.'], 422);
            ignore_user_abort(true); @set_time_limit(300); $future = $c['start_at'] && strtotime((string)$c['start_at']) > wa_camp_now(); $now = date('Y-m-d H:i:s', wa_camp_now());
            $own = (int)$c['own_hour'] === 1; $base = max(wa_camp_now(), $c['start_at'] ? (int)strtotime((string)$c['start_at']) : 0);   // each person's send time is the next time their usual hour comes round after the start
            $ins = $pdo->prepare("INSERT INTO wa_camp_items (camp_id, phone, name, send_at) VALUES (?, ?, ?, ?)");
            foreach (array_chunk($send, 300) as $ch) {
                $hrs = $own ? wa_camp_user_hours($pdo, array_column($ch, 'phone')) : []; $pdo->beginTransaction();
                try { foreach ($ch as $r) $ins->execute([(int)$c['id'], $r['phone'], mb_substr((string)$r['name'], 0, 120), $own ? date('Y-m-d H:i:s', wa_camp_send_at($pdo, $base, (int)($hrs[$r['phone']] ?? $c['def_hour']), $r['phone'])) : null]); $pdo->commit(); }
                catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
            }
            if ((string)($c['aud_type'] ?? '') !== '') { try { $tg = wa_aud_slug((string)$c['aud_type']); $own = $pdo->prepare("SELECT kind FROM wa_csegs WHERE tag = ? LIMIT 1"); $own->execute([$tg]); if ((string)$own->fetchColumn() === 'live') throw new RuntimeException('live-segment-owns-tag'); $pdo->prepare("INSERT IGNORE INTO wa_ctags (phone, tag, src, at) SELECT phone, ?, 'camp', ? FROM wa_camp_items WHERE camp_id = ?")->execute([$tg, $now, (int)$c['id']]); $pdo->prepare("INSERT IGNORE INTO wa_tagidx (phone, tag) SELECT phone, ? FROM wa_camp_items WHERE camp_id = ?")->execute([$tg, (int)$c['id']]); } catch (Throwable $e) { if ($e->getMessage() !== 'live-segment-owns-tag') error_log('aud customers tag: ' . $e->getMessage()); } }   // a live saved list owns its tag (it refills every hour), so a campaign never writes into it; everyone else on the list is stored with the customer type
            $pdo->prepare("UPDATE wa_campaigns SET status = ?, started_at = ?, note = '' WHERE id = ?")->execute([$future ? 'scheduled' : 'running', $future ? null : $now, $c['id']]);
            wa_log($pdo, 'campaign', true, '#' . $c['id'] . ' ' . $c['name'] . ' started for ' . count($send) . ' customers.');
            $out = ['ok' => true, 'queued' => count($send), 'status' => $future ? 'scheduled' : 'running'];
            if (!$future) { wa_reply_early($out); try { ignore_user_abort(true); wa_camp_tick($pdo); } catch (Throwable $e) { wa_log($pdo, 'campaign', false, 'first round: ' . $e->getMessage()); } exit; }   // START = the first round goes out NOW, in this same request (it no longer waits for the cron or for the next 30-second tick of an open page)
            json_response($out);
        }
        case 'wa.camp_send_now': {   // ⚡ the waiting people go out now instead of at their best hour — everyone waiting, or one person
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $in = json_input(); $c = wa_camp_row($pdo, (int)($in['id'] ?? 0)); if (!$c) json_response(['error' => 'Campaign not found.'], 404);
            if (!in_array($c['status'], ['running', 'scheduled', 'paused'], true)) json_response(['error' => 'This campaign is not sending any more.'], 422);
            $now = date('Y-m-d H:i:s', wa_camp_now()); $ph = preg_replace('/\D+/', '', (string)($in['phone'] ?? '')); $ph = strlen($ph) >= 10 ? substr($ph, -10) : '';
            $u = $pdo->prepare("UPDATE wa_camp_items SET send_at = ? WHERE camp_id = ? AND status = 'queued' AND (send_at IS NULL OR send_at > ?)" . ($ph !== '' ? ' AND phone = ?' : ''));
            $u->execute(array_merge([$now, (int)$c['id'], $now], $ph !== '' ? [$ph] : [])); $n = $u->rowCount();
            if ($c['status'] === 'scheduled') $pdo->prepare("UPDATE wa_campaigns SET status = 'running', start_at = NULL, started_at = ?, note = '' WHERE id = ?")->execute([$now, $c['id']]);
            $night = !wa_camp_in_window($pdo, wa_camp_now());
            wa_log($pdo, 'campaign', true, '#' . $c['id'] . ' ' . $c['name'] . ': ' . $n . ' moved to send now');
            $dq = $pdo->prepare("SELECT COUNT(*) FROM wa_camp_items WHERE camp_id = ? AND status = 'queued' AND (send_at IS NULL OR send_at <= ?)"); $dq->execute([(int)$c['id'], $now]); $dueN = (int)$dq->fetchColumn();
            $c2 = wa_camp_row($pdo, (int)$c['id']) ?: $c; $wait = wa_camp_wait_reason($pdo, $c2);
            $out = ['ok' => true, 'moved' => $n, 'due' => $dueN, 'paused' => $c['status'] === 'paused', 'night' => $night, 'wait' => $wait,
                'note' => $wait !== '' ? $wait : ($dueN . ' are due now — the first round goes out right now, the rest at the campaign speed.')];
            if ($c['status'] !== 'paused' && $dueN > 0 && $wait === '') { wa_reply_early($out); try { ignore_user_abort(true); wa_camp_tick($pdo); } catch (Throwable $e) { wa_log($pdo, 'campaign', false, 'send now round: ' . $e->getMessage()); } exit; }   // SEND NOW = the round starts at once, not at the next cron / page tick
            json_response($out);
        }
        case 'wa.camp_stop_all': {   // ⏹ the owner stops EVERY campaign that is still running, scheduled or paused; their waiting people are dropped (nothing more is sent)
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405); $now = date('Y-m-d H:i:s', wa_camp_now());
            $ids = array_map('intval', $pdo->query("SELECT id FROM wa_campaigns WHERE status IN ('running', 'scheduled', 'paused')")->fetchAll(PDO::FETCH_COLUMN)); $drop = 0;
            if ($ids) { $in0 = implode(',', $ids);
                $pdo->exec("UPDATE wa_campaigns SET status = 'cancelled', finished_at = '$now', note = 'Stopped by you (stop all)' WHERE id IN ($in0)");
                $drop = (int)$pdo->exec("UPDATE wa_camp_items SET status = 'skipped', err = 'Stopped by you' WHERE camp_id IN ($in0) AND status IN ('queued', 'retry')"); }
            wa_log($pdo, 'campaign', true, 'Stop all: ' . count($ids) . ' campaigns stopped, ' . $drop . ' waiting messages dropped');
            json_response(['ok' => true, 'stopped' => count($ids), 'dropped' => $drop]);
        }
        case 'wa.camp_resume_all': {   // ▶ the owner starts EVERY paused campaign again (their waiting people are still queued)
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $n = (int)$pdo->exec("UPDATE wa_campaigns SET status = 'running', note = '' WHERE status = 'paused'");
            wa_log($pdo, 'campaign', true, 'Resume all: ' . $n . ' paused campaigns started again'); json_response(['ok' => true, 'resumed' => $n]);
        }
        case 'wa.camp_pause': case 'wa.camp_resume': case 'wa.camp_cancel': {
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $c = wa_camp_row($pdo, (int)(json_input()['id'] ?? 0)); if (!$c) json_response(['error' => 'Campaign not found.'], 404);
            if ($__wk === 'wa.camp_pause') { if (!in_array($c['status'], ['running', 'scheduled'], true)) json_response(['error' => 'It is not running.'], 422); $pdo->prepare("UPDATE wa_campaigns SET status = 'paused', note = 'Paused by you' WHERE id = ?")->execute([$c['id']]); }
            elseif ($__wk === 'wa.camp_resume') { if ($c['status'] !== 'paused') json_response(['error' => 'It is not paused.'], 422); $pdo->prepare("UPDATE wa_campaigns SET status = 'running', note = '' WHERE id = ?")->execute([$c['id']]); }
            else { if (!in_array($c['status'], ['running', 'scheduled', 'paused'], true)) json_response(['error' => 'It cannot be stopped now.'], 422); $pdo->prepare("UPDATE wa_campaigns SET status = 'cancelled', finished_at = ?, note = 'Stopped by you' WHERE id = ?")->execute([date('Y-m-d H:i:s'), $c['id']]); $pdo->prepare("UPDATE wa_camp_items SET status = 'skipped', err = 'Campaign stopped' WHERE camp_id = ? AND status IN ('queued', 'retry')")->execute([$c['id']]); }
            json_response(['ok' => true]);
        }
        case 'wa.camp_query_counts': {   // 🎯 the New campaign "Queries" filter: for a date range, how many customers sent a query of each type (Meta ad / Campaign / Community / New …), and the same per business day
            $ok = fn($v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v) && strtotime((string)$v);
            $from = $ok($_GET['from'] ?? '') ? (string)$_GET['from'] : date('Y-m-d', strtotime('-6 day')); $to = $ok($_GET['to'] ?? '') ? (string)$_GET['to'] : date('Y-m-d'); if ($to < $from) [$from, $to] = [$to, $from];
            if ((strtotime($to) - strtotime($from)) / 86400 > 61) $from = date('Y-m-d', strtotime($to . ' -61 day'));
            $win = function (string $d) use ($pdo) { $a = null; $b = null; try { if (function_exists('wq_day_start') && function_exists('wq_day_add')) { $a = (int)wq_day_start($pdo, $d); $b = (int)wq_day_start($pdo, wq_day_add($d, 1)); } } catch (Throwable $e) { } if (!$a || $b <= $a) { $a = strtotime($d . ' 10:00:00'); $b = $a + 86400; } return [date('Y-m-d H:i:s', $a), date('Y-m-d H:i:s', $b)]; };
            $names = ['meta' => 'Meta ads', 'campaign' => 'Campaign', 'community' => 'Community', 'new' => 'New', 'regenerated' => 'Came back', 'other' => 'Other']; $types = []; foreach ($names as $k => $l) $types[$k] = ['k' => $k, 'label' => $l, 'n' => 0];
            $days = []; $res = ['from' => $from, 'to' => $to];
            try {
                [$a0, $b0] = [$win($from)[0], $win($to)[1]];
                $q = $pdo->prepare("SELECT qy.type t, COUNT(DISTINCT qq.phone) n FROM wa_queries qq JOIN wq_qtype qy ON qy.query_id = qq.id WHERE qq.opened_at >= ? AND qq.opened_at < ? GROUP BY qy.type"); $q->execute([$a0, $b0]);
                foreach ($q->fetchAll() as $r) { $k = (string)$r['t']; if (isset($types[$k])) $types[$k]['n'] = (int)$r['n']; }
                for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
                    [$a, $b] = $win($d); $q = $pdo->prepare("SELECT qy.type t, COUNT(DISTINCT qq.phone) n FROM wa_queries qq JOIN wq_qtype qy ON qy.query_id = qq.id WHERE qq.opened_at >= ? AND qq.opened_at < ? GROUP BY qy.type"); $q->execute([$a, $b]);
                    $by = []; foreach ($q->fetchAll() as $r) $by[(string)$r['t']] = (int)$r['n']; $days[] = ['d' => $d, 'by' => $by];
                }
            } catch (Throwable $e) { $res['error'] = 'The queries are not ready yet.'; }
            $res['types'] = array_values($types); $res['days'] = $days; json_response($res);
        }
        case 'wa.camp_set_tpl': {   // 🔁 a paused campaign (e.g. Meta paused its message for low quality): pick another approved message and carry on with the people still waiting
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $in = json_input(); $c = wa_camp_row($pdo, (int)($in['id'] ?? 0)); if (!$c) json_response(['error' => 'Campaign not found.'], 404);
            if (!in_array($c['status'], ['paused', 'running'], true)) json_response(['error' => 'Only a running or paused campaign can change its message.'], 422);
            $nt = (int)($in['tpl_id'] ?? 0); if ($nt <= 0 || $nt === (int)$c['tpl_id']) json_response(['error' => 'Pick a different message.'], 422);
            $t = wa_camp_tpl($pdo, $nt, true, (int)$c['media_lib_id']); if (!$t) json_response(['error' => 'That message is not approved by Meta (or needs a photo / video this campaign does not have). Pick another.'], 422);
            if ((int)($t['nvars'] ?? 0) > 1) json_response(['error' => 'That message has more than one blank — pick one with only a name blank.'], 422);
            $pdo->prepare("UPDATE wa_campaigns SET tpl_id = ?, status = 'running', note = '' WHERE id = ?")->execute([$nt, $c['id']]);
            json_response(['ok' => true, 'tpl_name' => (string)($t['name'] ?? '')]);
        }
        case 'wa.camp_del': {
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $c = wa_camp_row($pdo, (int)(json_input()['id'] ?? 0)); if (!$c) json_response(['error' => 'Campaign not found.'], 404);
            if (in_array($c['status'], ['running', 'scheduled'], true)) json_response(['error' => 'Stop it first.'], 422);
            $pdo->prepare("DELETE FROM wa_camp_items WHERE camp_id = ?")->execute([$c['id']]); $pdo->prepare("DELETE FROM wa_campaigns WHERE id = ?")->execute([$c['id']]); json_response(['ok' => true]);
        }
        case 'wa.camp_fast': {   // ⚡ "Send fast" on ANY sending campaign: no cooldown, no people limit, our own limits (hourly speed, 90% margin, slow start) skipped. Meta's own limit still decides.
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $c = wa_camp_row($pdo, (int)(json_input()['id'] ?? 0)); if (!$c) json_response(['error' => 'Campaign not found.'], 404);
            if ($c['status'] !== 'running') json_response(['error' => 'Only a sending campaign can be sent fast.'], 422);
            wa_camp_fast_put($pdo, (int)$c['id'], ['until' => time() + 6 * 3600, 'burst_left' => 100000000, 'at' => time(), 'beat' => 0]); json_response(['ok' => true]);
        }
        case 'wa.dq_set': {   // 📅 daily plan: on / off, campaigns per hour, campaigns per business day
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405); $in = json_input();
            if (isset($in['on'])) setting_set($pdo, 'wa_dq_on', !empty($in['on']) ? '1' : '0');
            if (isset($in['hourly'])) setting_set($pdo, 'wa_dq_hourly', (string)max(500, min(60000, (int)$in['hourly'])));
            if (isset($in['smart'])) setting_set($pdo, 'wa_dq_smart', !empty($in['smart']) ? '1' : '0');
            if (isset($in['daily'])) { $nd = (string)max(1000, min(1000000, (int)$in['daily'])); setting_set($pdo, 'wa_dq_daily', $nd); setting_set($pdo, 'wa_dq_daily_auto', $nd); if ((int)$nd > wa_dq_cfg($pdo)['dmax']) setting_set($pdo, 'wa_dq_daily_max', $nd); }   // a number typed above the auto ceiling raises the ceiling (Meta's own limit and our 90% margin still stop sending at their own level)   // the number typed is the start / manual value; the auto cap continues from it
            if (isset($in['limit_mode'])) { setting_set($pdo, 'wa_limit_mode', (string)$in['limit_mode'] === 'per_number' ? 'per_number' : 'shared'); setting_set($pdo, 'wa_limit_guard_at', '0'); }
            if (isset($in['budget'])) setting_set($pdo, 'wa_dq_budget', (string)max(0, min(10000000, (int)$in['budget'])));
            if (isset($in['pace'])) setting_set($pdo, 'wa_dq_pace', !empty($in['pace']) ? '1' : '0');
            if (isset($in['early'])) setting_set($pdo, 'wa_dq_early', !empty($in['early']) ? '1' : '0');
            if (isset($in['auto'])) setting_set($pdo, 'wa_dq_auto', !empty($in['auto']) ? '1' : '0');
            setting_set($pdo, 'wa_dq_stat', ''); json_response(['ok' => true, 'dq' => wa_dq_status($pdo)]);
        }
        case 'wa.msg_rank': {   // 🏆 which messages deliver best (and what they have in common)
            json_response(wa_msg_rank($pdo, (int)($_GET['days'] ?? 14), 86400, false, trim((string)($_GET['seg'] ?? ''))));   // any prepared copy is fine: the engine keeps all three windows fresh
        }
        case 'wa.camp_send_skipped': {   // ▶ send NOW to the people the campaign skipped (our own safety rules): bought lately, ignored 2 campaigns, a campaign / follow-up lately …  Opt-outs, a completed order and "ignored every number" stay out.
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405); $in = json_input(); $cid = (int)($in['id'] ?? 0); $c = $cid ? wa_camp_row($pdo, $cid) : null; if (!$c) json_response(['error' => 'Campaign not found.'], 404);
            if ($c['status'] === 'cancelled') json_response(['error' => 'This campaign was stopped. Make a new one.'], 422);
            $only = trim((string)($in['reason'] ?? '')); $w = "camp_id = ? AND status = 'skipped'" . ($only !== '' ? " AND err = " . $pdo->quote(mb_substr($only, 0, 190)) : ''); $keep = "COALESCE(err, '') NOT IN ('Opted out', 'Ignored the messages of every number') AND COALESCE(err, '') NOT LIKE 'Just completed an order%'";
            $q = $pdo->prepare("SELECT COALESCE(NULLIF(err, ''), 'No reason saved') AS e, COUNT(*) AS n FROM wa_camp_items WHERE $w AND $keep GROUP BY e ORDER BY n DESC LIMIT 15"); $q->execute([$cid]); $rs = []; $n = 0; foreach ($q->fetchAll() as $r) { $rs[] = ['text' => mb_substr((string)$r['e'], 0, 90), 'n' => (int)$r['n']]; $n += (int)$r['n']; }
            $t = $pdo->prepare("SELECT COUNT(*) FROM wa_camp_items WHERE $w"); $t->execute([$cid]); $all = (int)$t->fetchColumn(); $R = function_exists('wab_rates') ? wab_rates($pdo) : ['marketing' => 1.09];
            if (!empty($in['preview'])) json_response(['ok' => true, 'n' => $n, 'left_out' => max(0, $all - $n), 'reasons' => $rs, 'cost' => (int)round($n * (float)$R['marketing'])]);
            if ($n <= 0) json_response(['error' => 'Nobody can be sent to: the skipped ones are opt-outs or have a completed order.'], 422);
            $pdo->prepare("UPDATE wa_camp_items SET status = 'queued', err = '', send_at = NULL WHERE $w AND $keep")->execute([$cid]);
            $x = (array)($c['extra'] ?? []);
            if ($only === '') { $x['gap_days'] = 0; $x['bought_days'] = 0; $x['skip_ignored'] = 0; $x['leave_fu'] = 0; }   // everything that was skipped by our rules
            else { if (stripos($only, 'Already got a campaign') === 0) $x['gap_days'] = 0; elseif (stripos($only, 'Bought in the last') === 0) $x['bought_days'] = 0; elseif (stripos($only, 'Ignored') === 0) $x['skip_ignored'] = 0; else { $x['gap_days'] = 0; $x['bought_days'] = 0; $x['skip_ignored'] = 0; $x['leave_fu'] = 0; } }   // only the rule that skipped THESE people is switched off
            $x['resent_skipped_at'] = date('Y-m-d H:i:s'); $now = date('Y-m-d H:i:s');
            $pdo->prepare("UPDATE wa_campaigns SET extra = ?, status = 'running', finished_at = NULL, started_at = COALESCE(started_at, ?), note = '' WHERE id = ?")->execute([json_encode($x, JSON_UNESCAPED_UNICODE), $now, $cid]);
            if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, '#' . $cid . ' sent to the skipped: ' . $n . ' people queued (' . implode(', ', array_map(fn($r) => $r['text'] . ' ' . $r['n'], array_slice($rs, 0, 4))) . ')');
            try { wa_camp_tick($pdo); } catch (Throwable $e) { }
            json_response(['ok' => true, 'queued' => $n, 'left_out' => max(0, $all - $n)]);
        }
        case 'wa.camp_start_now': {   // ▶ start one scheduled campaign (or all of them) now instead of at the scheduled time
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405); $in = json_input(); $ids = [];
            if (!empty($in['all'])) { $sp2 = ''; try { $pdo->query("SELECT smart_plan FROM wa_campaigns LIMIT 0"); $sp2 = ' AND smart_plan = 0'; } catch (PDOException $e) { } $ids = array_map('intval', $pdo->query("SELECT id FROM wa_campaigns WHERE status = 'scheduled'" . $sp2 . " ORDER BY start_at, id")->fetchAll(PDO::FETCH_COLUMN)); }
            else $ids = [(int)($in['id'] ?? 0)];
            $n = 0; foreach ($ids as $cid) {
                if (!$cid) continue; if (wa_camp_start_early($pdo, $cid)) { $n++; continue; }
                // a Smart-plan campaign starts at its own time — the ▶ Now button picks its people right now instead (the same step the engine does at the start time)
                try { $c0 = wa_camp_row($pdo, $cid); if ($c0 && $c0['status'] === 'scheduled' && !empty($c0['smart_plan']) && (function_exists('wsm_resolve_campaign') || wa_camp_lazy('wsm_resolve_campaign', 'wa_smart.php'))) {
                    $has = (int)$pdo->query("SELECT COUNT(*) FROM wa_camp_items WHERE camp_id = " . (int)$cid)->fetchColumn(); $nowS = date('Y-m-d H:i:s', wa_camp_now());
                    $pdo->prepare("UPDATE wa_campaigns SET start_at = ? WHERE id = ? AND status = 'scheduled'")->execute([$nowS, $cid]);
                    if ($has > 0) $pdo->prepare("UPDATE wa_campaigns SET status = 'running', started_at = COALESCE(started_at, ?), note = '' WHERE id = ? AND status = 'scheduled'")->execute([$nowS, $cid]);
                    else { $c0['start_at'] = $nowS; wsm_resolve_campaign($pdo, $c0); }
                    $n++; } } catch (Throwable $e) { json_response(['error' => 'Could not start it now: ' . mb_substr($e->getMessage(), 0, 160)], 500); }
            }
            if (!$n && empty($in['all'])) {
                $c1 = null; try { $c1 = wa_camp_row($pdo, (int)($in['id'] ?? 0)); } catch (Throwable $e) { }
                if ($c1 && in_array($c1['status'], ['running', 'done'], true)) { try { wa_camp_tick($pdo); } catch (Throwable $e) { } json_response(['ok' => true, 'started' => 0, 'already' => true, 'status' => $c1['status']]); }   // it had already started by itself
                if ($c1 && $c1['status'] === 'paused') { $pdo->prepare("UPDATE wa_campaigns SET status = 'running', note = '' WHERE id = ? AND status = 'paused'")->execute([(int)$c1['id']]); try { wa_camp_tick($pdo); } catch (Throwable $e) { } json_response(['ok' => true, 'started' => 1]); }
                json_response(['error' => 'This campaign is ' . ($c1 ? '"' . $c1['status'] . '"' : 'not found') . ', so it cannot be started from here. Open it with Edit & start.'], 422);
            }
            try { wa_camp_tick($pdo); } catch (Throwable $e) { } json_response(['ok' => true, 'started' => $n]);
        }
        case 'wa.cust_card': { json_response(wa_cust_card($pdo, (string)($_GET['phone'] ?? ''))); }   // 🪪 one customer: tags with reasons, orders in short, campaigns received
        case 'wa.cust_summary': {
            if (!empty($_GET['fresh'])) {   // ↻ "count again now": newly added customers are recounted first (funnel), the saved summary is dropped
                try { @set_time_limit(60); if (function_exists('cfun_fast')) cfun_fast($pdo, 3000, 15, 0); if (function_exists('cfun_tick')) { setting_set($pdo, 'wa_cfun_at', '1970-01-01 00:00:00'); cfun_tick($pdo, true, 20); } if (function_exists('wa_cpc_table') && wa_cpc_table($pdo)) $pdo->prepare("DELETE FROM wa_cp_cache WHERE k = 'cust_sum2'")->execute(); } catch (Throwable $e) { }
            }
            json_response(['ok' => true] + wa_cust_summary($pdo)); }   // 👥 the customer numbers card (Customers screen + Campaigns)
        case 'wa.cust_newdays': {   // 📅 new customers day by day (?from=&to= YYYY-MM-DD, calendar days, at most 92): all new · Query (Meta ad) · Community · CSV / Excel · Other
            $to = (string)($_GET['to'] ?? ''); if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || strtotime($to) === false) $to = date('Y-m-d');
            $from = (string)($_GET['from'] ?? ''); if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || strtotime($from) === false) $from = date('Y-m-d', strtotime($to . ' -6 day'));
            if ($from > $to) [$from, $to] = [$to, $from];
            if ((strtotime($to) - strtotime($from)) / 86400 > 91) $from = date('Y-m-d', strtotime($to . ' -91 day'));   // one query over at most ~3 months
            $ck = 'newd2:' . $from . ':' . $to; $hit = wa_cpc_get($pdo, $ck);
            if ($hit && empty($_GET['fresh']) && $hit['age'] < ($to >= date('Y-m-d') ? 300 : 3600)) json_response($hit['v']);   // today in the range: counted again after 5 min, older days after an hour
            // one customer = one row of wa_contacts, counted on the day of first_seen, under ONE place:
            //   source 'query' = came from a Meta ad · 'community' = community link · 'campaign' = first wrote by replying to a campaign (an imported number) or no source but the number came in a CSV / Excel file = CSV / Excel · anything else = Other (wrote to us directly, added by hand)
            $days = []; for ($t = strtotime($from); $t <= strtotime($to); $t += 86400) { $k = date('Y-m-d', $t); $days[$k] = ['day' => $k, 'all' => 0, 'query' => 0, 'community' => 0, 'csv' => 0, 'other' => 0]; }
            try {
                $q = $pdo->prepare("SELECT /*+ MAX_EXECUTION_TIME(25000) */ DATE(c.first_seen) d, COUNT(*) n, SUM(c.source = 'query') q, SUM(c.source = 'community') cm,
                        SUM(c.source = 'campaign' OR (c.source NOT IN ('query', 'community', 'campaign') AND EXISTS (SELECT 1 FROM wa_ctags t WHERE t.phone = c.phone AND t.src = 'import'))) cs
                    FROM wa_contacts c WHERE c.first_seen >= ? AND c.first_seen < ? GROUP BY d");
                $q->execute([$from . ' 00:00:00', date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00']);
                foreach ($q->fetchAll() as $r) { $k = (string)$r['d']; if (!isset($days[$k])) continue; $n = (int)$r['n']; $qq = (int)$r['q']; $cm = (int)$r['cm']; $cs = (int)$r['cs'];
                    $days[$k] = ['day' => $k, 'all' => $n, 'query' => $qq, 'community' => $cm, 'csv' => $cs, 'other' => max(0, $n - $qq - $cm - $cs)]; }
            } catch (Throwable $e) { json_response(['error' => 'The count took too long. Try a shorter date range.'], 503); }
            // 📁 owner (28 Nov 2026): numbers that came from a Campaign Planner / campaign FILE (the customer row is made when the campaign message goes, with no import mark) are CSV / Excel too, not Other
            try {
                $q = $pdo->prepare("SELECT /*+ MAX_EXECUTION_TIME(25000) */ c.phone, DATE(c.first_seen) d FROM wa_contacts c WHERE c.first_seen >= ? AND c.first_seen < ? AND c.source NOT IN ('query', 'community', 'campaign')
                        AND NOT EXISTS (SELECT 1 FROM wa_ctags t WHERE t.phone = c.phone AND t.src = 'import')");
                $q->execute([$from . ' 00:00:00', date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00']); $oth = [];
                foreach ($q->fetchAll(PDO::FETCH_NUM) as $r) $oth[(string)$r[0]] = (string)$r[1];
                foreach (array_chunk(array_keys($oth), 1000) as $ch) {
                    $iq = $pdo->prepare("SELECT DISTINCT phone FROM wa_camp_items WHERE phone IN (" . implode(',', array_fill(0, count($ch), '?')) . ")"); $iq->execute($ch);
                    foreach ($iq->fetchAll(PDO::FETCH_COLUMN) as $ph) { $k = $oth[(string)$ph] ?? ''; if ($k !== '' && isset($days[$k]) && $days[$k]['other'] > 0) { $days[$k]['csv']++; $days[$k]['other']--; } }
                }
            } catch (Throwable $e) { error_log('newdays planner: ' . $e->getMessage()); }
            $o = ['ok' => true, 'from' => $from, 'to' => $to, 'today' => date('Y-m-d'), 'days' => array_values(array_reverse($days)), 'at' => date('Y-m-d H:i:s')];
            wa_cpc_put($pdo, $ck, $o); json_response($o);
        }
        case 'wa.camp_hourly': {   // ⏱ spend and queries hour by hour for one business day (?day=YYYY-MM-DD, default today)
            $dy = (string)($_GET['day'] ?? ''); if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dy)) { try { $dy = function_exists('wq_day_of') && function_exists('wq_now') ? (string)wq_day_of($pdo, wq_now()) : date('Y-m-d'); } catch (Throwable $e) { $dy = date('Y-m-d'); } }
            json_response(['ok' => true] + wa_camp_hourly($pdo, $dy));
        }
        case 'wa.camp_days': { json_response(['ok' => true] + wa_camp_days($pdo, (int)($_GET['days'] ?? 14))); }   // 📈 day by day: pushed, delivered, spend, queries, replied, orders, revenue (the live board's "campaign" queries)
        case 'wa.camp_snap': {   // 🗄 the last answer of wa.camp_list, straight from the database cache: the page draws it at once and refreshes behind it
            $c0 = wa_cpc_get($pdo, 'camp_list'); json_response(['snap' => $c0 ? $c0['v'] : null, 'age' => $c0 ? $c0['age'] : null]);
        }
        case 'wa.camp_hours': {   // 🕒 the hour grid, only when the card is opened
            json_response(['hours' => wa_dq_hours($pdo, 900)]);
        }
        case 'wa.dq_worker': {   // ⚙ one more campaign sends at the same time, only while delivery is good (the page asks again and again while it is open)
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $fid = (int)(json_input()['id'] ?? 0); $c = $fid ? wa_camp_row($pdo, $fid) : null; $dqw = wa_dq_left($pdo);
            if (!$c || $c['status'] !== 'running' || empty($dqw['on']) || ($dqw['state'] ?? '') !== 'good' || (int)$dqw['left'] <= 0) json_response(['ok' => true, 'result' => ['skipped' => true, 'why' => 'not now']]);
            ignore_user_abort(true); @set_time_limit(120); $GLOBALS['__dq_worker'] = 1; $r = wa_camp_tick($pdo, $fid); json_response(['ok' => true, 'result' => $r]);
        }
        case 'wa.rec_run': {   // 🔁 "Run now": one recovery round right away, with what it did
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405); ignore_user_abort(true); @set_time_limit(90);
            setting_set($pdo, 'wa_lock_rec', '0'); $r = wa_rec_tick($pdo); json_response(['ok' => true, 'result' => $r, 'status' => wa_rec_status($pdo)]);
        }
        case 'wa.rec_report': {   // 🔁 the Recovery window of one campaign
            $r = wa_rec_report($pdo, (int)($_GET['id'] ?? 0)); if (isset($r['error'])) json_response($r, 404); json_response($r);
        }
        case 'wa.rec_set': {   // 🔁 auto-recover on / off
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405); $in = json_input();
            if (isset($in['on'])) setting_set($pdo, 'wa_rec_on', !empty($in['on']) ? '1' : '0'); if (!empty($in['on'])) setting_set($pdo, 'wa_rec_pause_until', '0');
            json_response(['ok' => true, 'on' => wa_rec_cfg($pdo)['on']]);
        }
        case 'wa.ru_learn': {   // 🧠 what Meta did with the utility messages (today and the last 30 days) and what the writer learned from it
            wa_ru_load_util($pdo); $L = function_exists('wa_util_learn') ? wa_util_learn($pdo) : null; $from = function_exists('wa_bizday_start') ? wa_bizday_start($pdo) : date('Y-m-d 10:00:00');
            $t = ['made' => 0, 'approved' => 0, 'waiting' => 0, 'queued' => 0, 'error' => 0, 'rejected' => 0, 'from' => $from];
            try { $q = $pdo->prepare("SELECT t.id, t.relabelled_at, GROUP_CONCAT(w.status) AS st FROM wa_templates t LEFT JOIN wa_tpl_waba w ON w.tpl_id = t.id WHERE t.category = 'UTILITY' AND t.created_at >= ? GROUP BY t.id, t.relabelled_at"); $q->execute([$from]);
                foreach ($q->fetchAll() as $r) { $st = array_filter(explode(',', strtoupper((string)$r['st']))); $t['made']++;
                    if (!empty($r['relabelled_at'])) $k = 'rejected'; elseif (!$st) $k = 'queued'; elseif (in_array('APPROVED', $st, true)) $k = 'approved'; elseif (array_intersect(['PENDING', 'IN_APPEAL'], $st)) $k = 'waiting'; elseif (in_array('ERROR', $st, true)) $k = 'error'; else $k = 'rejected'; $t[$k]++; } } catch (Throwable $e) { }
            json_response(['ok' => true, 'eta' => wa_ru_eta($pdo), 'learn' => $L, 'today' => $t, 'backfill' => function_exists('wa_ru_backfill_counts') ? wa_ru_backfill_counts($pdo) : null, 'make_n' => wa_ru_want($pdo)]);
        }
        case 'wa.ru_msg': {   // 💸 how many utility versions one marketing message has, and where each is at Meta (shown when a message is opened)
            wa_ru_load_util($pdo); $tid = (int)($_GET['tpl_id'] ?? 0); $f = $tid ? (wa_ru_fam_states($pdo, [$tid])[$tid] ?? null) : null;
            json_response(['ok' => true, 'eta' => wa_ru_eta($pdo), 'fam' => $f, 'want' => wa_ru_want($pdo)]);
        }
        case 'wa.ru_make': {   // ✨ no utility message for this campaign yet: make it now (2 versions of its own message) and send it to Meta for approval
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405); $in = json_input(); $c = wa_camp_row($pdo, (int)($in['id'] ?? 0)); if (!$c) json_response(['error' => 'Campaign not found.'], 404);
            wa_ru_load_util($pdo); if (!function_exists('wa_util_make')) json_response(['error' => 'The utility module is not loaded.'], 500); @set_time_limit(120);
            $r = wa_util_make($pdo, (int)$c['tpl_id'], min(6, wa_ru_want($pdo)), (int)($auth['employee_id'] ?? 0), true);
            if (isset($r['error'])) json_response($r, 502);
            try { setting_set($pdo, 'wa_ru_made_' . (int)$c['tpl_id'], (string)time()); setting_set($pdo, 'wa_ru_fam', ''); if (function_exists('hrms_memo_drop')) hrms_memo_drop('wa_ru_fam'); } catch (Throwable $e) { }
            if (function_exists('wa_log')) wa_log($pdo, 'template', true, 'Utility versions for campaign #' . (int)$c['id'] . ' made by hand: ' . count($r['made'] ?? []) . ' sent to Meta');
            json_response(['ok' => true, 'made' => count($r['made'] ?? []), 'skipped' => $r['skipped'] ?? []]);
        }
        case 'wa.ru_restart': {   // 🔁 start again WITH utility: the people whose message failed (or Meta held) go back in the queue; utility goes first because an approved utility message exists
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405); $in = json_input(); $cid = (int)($in['id'] ?? 0); $c = $cid ? wa_camp_row($pdo, $cid) : null; if (!$c) json_response(['error' => 'Campaign not found.'], 404);
            if ($c['status'] === 'cancelled') json_response(['error' => 'This campaign was stopped. Make a new one.'], 422);
            wa_ru_load_util($pdo); $okU = 0; try { if (function_exists('wa_util_usable')) $okU += count(wa_util_usable($pdo, (int)$c['tpl_id'])); if (function_exists('wa_util_pool_usable')) $okU += count(wa_util_pool_usable($pdo)); } catch (Throwable $e) { }
            $never = implode(',', array_diff(defined('WA_REC_NEVER') ? WA_REC_NEVER : [0], defined('WA_RU_MARKETING_ONLY') ? WA_RU_MARKETING_ONLY : []));
            $w = "camp_id = ? AND ((status = 'failed' AND err_code NOT IN ($never)) OR (status = 'skipped' AND err_code = 131049) OR (status IN ('retry') AND err_code IN (131049, 131050)))";
            $q = $pdo->prepare("SELECT id, phone FROM wa_camp_items WHERE $w LIMIT 30000"); $q->execute([$cid]); $cand = $q->fetchAll(); $got = [];
            try { foreach (array_chunk(array_values(array_unique(array_map(fn($r) => (string)$r['phone'], $cand))), 800) as $ch) { if (!$ch) continue;   // 🛑 nobody who was DELIVERED a message of ours in the last 3 days (this campaign or another) is started again
                $dq = $pdo->prepare("SELECT DISTINCT phone FROM wa_messages WHERE phone IN (" . implode(',', array_fill(0, count($ch), '?')) . ") AND dir = 'out' AND mtype IN ('template', 'text') AND status IN ('delivered', 'read') AND ts >= ?"); $dq->execute(array_merge($ch, [date('Y-m-d H:i:s', time() - 3 * 86400)])); foreach ($dq->fetchAll(PDO::FETCH_COLUMN) as $gp) $got[(string)$gp] = 1; } } catch (Throwable $e) { }
            $restartIds = []; foreach ($cand as $r) if (!isset($got[(string)$r['phone']])) $restartIds[] = (int)$r['id']; $n = count($restartIds);
            if (!empty($in['preview'])) {
                $items = []; try { if (function_exists('wa_tpl_tables')) wa_tpl_tables($pdo); $items = function_exists('wa_util_list') ? wa_util_list($pdo, (int)$c['tpl_id']) : []; } catch (Throwable $e) { $items = []; }
                try {   // 🎯 how many of THESE people each message fits (an order message needs an order …): the owner sees "suitable / not suitable" before choosing
                    $cq = $pdo->prepare("SELECT DISTINCT phone FROM wa_camp_items WHERE $w LIMIT 6000"); $cq->execute([$cid]); $phs = array_map('strval', $cq->fetchAll(PDO::FETCH_COLUMN)); $tot = count($phs); $rc = wa_ru_cfg($pdo);
                    $sp = ($phs && function_exists('wa_util_split')) ? wa_util_split($pdo, $phs, (int)$rc['ord_days'], (int)$rc['ask_days']) : ['ask' => 0, 'order' => 0, 'none' => 0]; $best = -1;
                    foreach ($items as $k => $x) { $lab = (array)($x['labels'] ?? []);
                        $fit = wa_ru_fit($lab, count(array_unique($x['vars'] ?? [])), $sp, $tot, !empty($x['mine'])); $items[$k]['fit'] = $fit; $labl = array_map('strtolower', array_map('strval', $lab)); $items[$k]['kind'] = in_array('order', $labl, true) ? 'order' : (in_array('perfume', $labl, true) ? 'perfume' : (in_array('date', $labl, true) ? 'date' : 'open')); $items[$k]['fit_of'] = $tot; $items[$k]['fit_pct'] = $tot ? (int)round($fit * 100 / $tot) : 0;
                        if (in_array((string)$x['status'], ['approved', 'partial'], true) && empty($x['relabelled']) && $fit > $best) $best = $fit; }
                    $bestBy = [];   // the suggestion: the best approved message of each kind (order · perfume · date · name only) — together every person gets the one that fits their data
                    foreach ($items as $k => $x) { if (!in_array((string)$x['status'], ['approved', 'partial'], true) || !empty($x['relabelled'])) continue; $kind = (int)$items[$k]['fit'] >= $tot ? 'open' : ($items[$k]['kind'] ?? 'ask'); if (!isset($bestBy[$kind]) || (int)$items[$k]['fit'] > (int)$items[$bestBy[$kind]]['fit']) $bestBy[$kind] = $k; }
                    $sugIds = []; foreach ($bestBy as $kd => $k) if ((int)$items[$k]['fit'] > 0) $sugIds[] = (int)$items[$k]['id'];
                    $covers = isset($bestBy['open']) ? $tot : min($tot, (int)($sp['ask'] ?? 0) + (int)($sp['order'] ?? 0)); $suggest = count($sugIds) >= 2 ? ['ids' => $sugIds, 'covers' => $tot ? (int)round($covers * 100 / $tot) : 0] : null;
                    foreach ($items as $k => $x) $items[$k]['best'] = $best > 0 && (int)$items[$k]['fit'] === $best && in_array((string)$x['status'], ['approved', 'partial'], true) && empty($x['relabelled']);
                } catch (Throwable $e) { }
                json_response(['ok' => true, 'n' => $n, 'approved' => $okU, 'items' => $items, 'suggest' => $suggest ?? null, 'eta' => wa_ru_eta($pdo)]);
            }
            if ($okU === 0) json_response(['error' => 'No utility message is approved by Meta yet — make one first (✨ Make utility now) and wait for approval.'], 422);
            $picks = array_values(array_unique(array_filter(array_map('intval', array_merge((array)($in['tpls'] ?? []), [(int)($in['tpl'] ?? 0)]))))); $pick = $picks ? $picks[0] : 0;
            foreach ($picks as $pid) { $tp0 = function_exists('wa_camp_tpl') ? wa_camp_tpl($pdo, $pid, true, 0) : null; $pickRow = function_exists('wa_tpl_row') ? wa_tpl_row($pdo, $pid) : null;
                if (!$tp0 || !$pickRow || strtoupper((string)$pickRow['category']) !== 'UTILITY' || !empty($pickRow['relabelled_at']) || strtoupper((string)($pickRow['category_now'] ?? '')) === 'MARKETING') json_response(['error' => 'One of the chosen utility messages is not approved by Meta (or Meta moved it to marketing). Pick approved ones.'], 422); }
            if ($n <= 0) json_response(['error' => 'Nobody to start again: no failed or Meta-held people that utility could still reach.'], 422);
            $ex = is_array($c['extra'] ?? null) ? $c['extra'] : []; unset($ex['u_off'], $ex['u_off_owner'], $ex['u_only'], $ex['u_set'], $ex['u_set_fam']); $ex['u_restart'] = ['at' => date('Y-m-d H:i:s'), 'n' => $n, 'ids' => array_slice($picks, 0, 6)]; if ($picks) { $ex['u_tpl'] = $pick; $ex['u_set'] = array_slice($picks, 0, 6); $ex['u_set_fam'] = 1; $ex['u_pct'] = 100; $ex['u_auto'] = 1; }   // the chosen message(s) are the ONLY utility messages this campaign sends: each person gets the one that fits their data
            $pdo->prepare("UPDATE wa_campaigns SET extra = ? WHERE id = ?")->execute([json_encode($ex, JSON_UNESCAPED_UNICODE), $cid]);
            foreach (array_chunk($restartIds, 1000) as $ch) $pdo->prepare("UPDATE wa_camp_items SET status = 'queued', variant = 'R', err = '', err_code = 0, send_at = NULL, next_try = NULL WHERE camp_id = ? AND id IN (" . implode(',', array_map('intval', $ch)) . ")")->execute([$cid]);   // marked: these people get ONLY a utility message; every normal campaign rule still applies to them   // marked: these people skip the "already got a campaign message" / waste rules and get ONLY a utility message
            $pdo->prepare("UPDATE wa_campaigns SET status = 'running', finished_at = NULL, note = 'Started again with utility for the people whose message failed.' WHERE id = ? AND status IN ('done', 'paused', 'running')")->execute([$cid]);
            if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, '#' . $cid . ' started again with utility: ' . $n . ' people');
            try { setting_set($pdo, 'wa_lock_ru', '0'); wa_camp_tick($pdo); } catch (Throwable $e) { }   // starts sending now
            json_response(['ok' => true, 'n' => $n]);
        }
        case 'wa.ru_status': {   // 💸 Module B: failed marketing → utility follow-up
            json_response(['ok' => true, 'status' => wa_ru_status($pdo)]);
        }
        case 'wa.ru_run': {   // 💸 "Run now"
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405); ignore_user_abort(true); @set_time_limit(90);
            setting_set($pdo, 'wa_lock_ru', '0'); $r = wa_ru_tick($pdo); json_response(['ok' => true, 'result' => $r, 'status' => wa_ru_status($pdo)]);
        }
        case 'wa.ru_set': {   // 💸 on / off and the knobs
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405); $in = json_input();
            if (isset($in['on'])) { setting_set($pdo, 'wa_ru_on', !empty($in['on']) ? '1' : '0'); if (!empty($in['on'])) setting_set($pdo, 'wa_ru_pause_until', '0'); }
            if (isset($in['hourly'])) setting_set($pdo, 'wa_ru_hourly', (string)max(10, min(20000, (int)$in['hourly'])));
            if (isset($in['wait_min'])) setting_set($pdo, 'wa_ru_wait_min', (string)max(5, min(1440, (int)$in['wait_min'])));
            if (isset($in['ord_days']) && in_array((int)$in['ord_days'], [30, 60, 90, 120, 180], true)) setting_set($pdo, 'wa_ru_ord_days', (string)(int)$in['ord_days']);
            if (isset($in['ask_days']) && in_array((int)$in['ask_days'], [30, 60, 90, 120, 180], true)) setting_set($pdo, 'wa_ru_ask_days', (string)(int)$in['ask_days']);
            if (isset($in['make_on'])) setting_set($pdo, 'wa_ru_make_on', !empty($in['make_on']) ? '1' : '0');
            if (isset($in['make_n'])) setting_set($pdo, 'wa_ru_make_n', (string)max(2, min(12, (int)$in['make_n'])));
            if (isset($in['u_per_min'])) setting_set($pdo, 'wa_u_per_min', (string)max(5, min(1000000, (int)$in['u_per_min'])));
            json_response(['ok' => true, 'status' => wa_ru_status($pdo)]);
        }
        case 'wa.camp_fast_tick': {   // ⚡ one campaign's Send fast sender: that campaign only, its own lock, beside the running pool (the page calls it again and again while it is open)
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $fid = (int)(json_input()['id'] ?? 0); if (!$fid || !isset(wa_camp_fast_all($pdo)[$fid])) json_response(['ok' => true, 'result' => ['skipped' => true, 'why' => 'not on Send fast']]);
            ignore_user_abort(true); @set_time_limit(120); $r = wa_camp_tick($pdo, $fid); json_response(['ok' => true, 'result' => $r]);
        }
        case 'wa.camp_tick': {   // the Campaigns page calls this every 30 seconds while it is open — a fallback when the cron is not set up yet
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            ignore_user_abort(true); $r = wa_camp_tick($pdo); try { $r['recover'] = wa_rec_tick($pdo); } catch (Throwable $e) { } if (wa_lock($pdo, 'fu', 240)) { try { wa_fu_scan($pdo); } catch (Throwable $e) { } } json_response(['ok' => true, 'result' => $r]);
        }
        case 'wa.camp_suggest': {
            json_response(wa_camp_suggest($pdo) + ['freq_days' => 2]);
        }
        case 'wa.camp_best_time': {
            $h = wa_camp_hours($pdo, !empty($_GET['fresh'])); json_response(['hist' => $h['hist'], 'total' => $h['total'], 'best' => $h['best'], 'window' => $h['window'], 'default_hour' => $h['default_hour'], 'days' => 30]);
        }
        case 'wa.camp_people': {
            $c = wa_camp_row($pdo, (int)($_GET['id'] ?? 0)); if (!$c) json_response(['error' => 'Campaign not found.'], 404);
            $f = in_array((string)($_GET['f'] ?? 'all'), ['all', 'delivered', 'read', 'replied', 'failed', 'retry', 'skipped', 'queued', 'sent', 'held'], true) ? (string)($_GET['f'] ?? 'all') : 'all'; $page = max(1, (int)($_GET['page'] ?? 1)); $per = max(10, min(200, (int)($_GET['per'] ?? 50)));
            $tpl = null; try { $tpl = wa_tpl_row($pdo, (int)$c['tpl_id']); } catch (Throwable $e) { }
            $rows = wa_camp_people_rows($pdo, $c, $tpl, $f, trim((string)($_GET['q'] ?? '')), $page, $per); $more = count($rows) > $per; if ($more) array_pop($rows);
            if ($rows) { try { $wk = array_values(array_unique(array_column($rows, 'phone'))); $wq = $pdo->prepare("SELECT phone, last_in_at, optout FROM wa_contacts WHERE phone IN (" . implode(',', array_fill(0, count($wk), '?')) . ")"); $wq->execute($wk); $wm = []; foreach ($wq->fetchAll() as $w0) $wm[(string)$w0['phone']] = $w0;
                foreach ($rows as &$r0) { $w0 = $wm[wa_key($r0['phone'])] ?? ($wm[(string)$r0['phone']] ?? null); $r0['win'] = $w0 && !empty($w0['last_in_at']) && strtotime((string)$w0['last_in_at']) >= time() - 86400; $r0['optout'] = $w0 ? (int)$w0['optout'] === 1 : false; } unset($r0); } catch (Throwable $e) { } }   // 🟢 24-hour chat window open (a free text can go) · 🟠 closed (only a Marketing message) — for the tick-box send bar
            $o = ['rows' => $rows, 'more' => $more, 'page' => $page, 'f' => $f];
            if ($page <= 1) { $o['counts'] = wa_camp_people_counts($pdo, (int)$c['id']); $o['reasons'] = wa_camp_people_reasons($pdo, (int)$c['id']); $o['skip_reasons'] = wa_camp_skip_reasons($pdo, (int)$c['id']); $o['wait'] = $o['counts']['queued'] > 0 ? wa_camp_wait_reason($pdo, $c) : ''; }
            json_response($o);
        }
        case 'wa.camp_thread': {   // the chat of ONE customer of this campaign: our campaign message, then what happened after it (their reply and ours)
            $c = wa_camp_row($pdo, (int)($_GET['id'] ?? 0)); if (!$c) json_response(['error' => 'Campaign not found.'], 404);
            $ph = preg_replace('/\D+/', '', (string)($_GET['phone'] ?? '')); if ($ph === '') json_response(['error' => 'Choose a customer.'], 422);
            $it = $pdo->prepare("SELECT sent_at FROM wa_camp_items WHERE camp_id = ? AND phone = ? ORDER BY id DESC LIMIT 1"); $it->execute([(int)$c['id'], $ph]); $sa = (string)$it->fetchColumn();
            if ($sa === '') json_response(['error' => 'This customer is not in this campaign.'], 404);
            $st = $pdo->prepare("SELECT id, ts, dir, who, mtype, body FROM wa_messages WHERE phone = ? AND ts >= DATE_SUB(?, INTERVAL 5 MINUTE) ORDER BY id LIMIT 80"); $st->execute([$ph, $sa]);
            $nm = ['image' => '📷 Photo', 'audio' => '🎤 Voice note', 'voice' => '🎤 Voice note', 'video' => '🎥 Video', 'document' => '📄 Document', 'sticker' => '🙂 Sticker', 'location' => '📍 Location', 'contacts' => '👤 Contact', 'template' => ''];
            $out = []; foreach ($st->fetchAll() as $m) { $ty = strtolower((string)$m['mtype']); $b = trim((string)$m['body']); $pre = $nm[$ty] ?? ''; $out[] = ['id' => (int)$m['id'], 'ts' => (string)$m['ts'], 'dir' => (string)$m['dir'], 'who' => (string)$m['who'], 'text' => $pre !== '' ? ($b !== '' && !preg_match('/^\[.*\]$/', $b) ? $pre . ' · ' . $b : $pre) : ($b !== '' ? $b : '[' . $ty . ']')]; }
            $nr = $pdo->prepare("SELECT name FROM wa_contacts WHERE phone = ?"); $nr->execute([$ph]);
            json_response(['ok' => true, 'phone' => $ph, 'name' => (string)$nr->fetchColumn(), 'sent_at' => $sa, 'messages' => $out]);
        }
        case 'wa.camp_people_phones': {   // 📋 every phone of one list of a campaign (Replied / Read / Failed …) for "Select all": how many have a free 24-hour chat window, how many opted out (those are never included)
            $c = wa_camp_row($pdo, (int)($_GET['id'] ?? 0)); if (!$c) json_response(['error' => 'Campaign not found.'], 404);
            $f = in_array((string)($_GET['f'] ?? 'all'), ['all', 'delivered', 'read', 'replied', 'failed', 'retry', 'skipped', 'queued', 'sent', 'held'], true) ? (string)($_GET['f'] ?? 'all') : 'all';
            @set_time_limit(120); $tpl = null; try { $tpl = wa_tpl_row($pdo, (int)$c['tpl_id']); } catch (Throwable $e) { }
            $after = 0; $all = []; $q0 = trim((string)($_GET['q'] ?? ''));
            while (count($all) < 30000) { $rows = wa_camp_people_rows($pdo, $c, $tpl, $f, $q0, 1, 0, $after, 2000); if (!$rows) break; foreach ($rows as $r) { $after = max($after, (int)$r['id']); $all[(string)$r['phone']] = 1; } if (count($rows) < 2000) break; }
            $ph = array_keys($all); $out = []; $openP = []; $win = 0; $opt = 0; $since = time() - 86400;
            foreach (array_chunk($ph, 900) as $ch) { $wq = $pdo->prepare("SELECT phone, last_in_at, optout, camp_optout FROM wa_contacts WHERE phone IN (" . implode(',', array_fill(0, count($ch), '?')) . ")"); $wq->execute($ch); $m0 = []; foreach ($wq->fetchAll() as $w0) $m0[(string)$w0['phone']] = $w0;
                foreach ($ch as $p0) { $w0 = $m0[wa_key($p0)] ?? ($m0[$p0] ?? null); if ($w0 && ((int)$w0['optout'] === 1 || (int)($w0['camp_optout'] ?? 0) === 1)) { $opt++; continue; } $out[] = $p0; if ($w0 && !empty($w0['last_in_at']) && strtotime((string)$w0['last_in_at']) >= $since) { $win++; $openP[] = $p0; } } }
            json_response(['ok' => true, 'phones' => $out, 'open_phones' => $openP, 'total' => count($out), 'win_open' => $win, 'win_closed' => count($out) - $win, 'optout' => $opt]);
        }
        case 'wa.camp_text_batch': {   // ✉️ a plain text message to a small batch (the screen sends 25 at a time and shows progress). Only customers whose 24-hour chat window is open get it — the others are counted, nothing is sent, nothing is charged.
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405); $in = json_input(); $text = trim((string)($in['text'] ?? ''));
            if ($text === '') json_response(['error' => 'Write the message first.'], 422); if (mb_strlen($text) > 4000) json_response(['error' => 'The message is too long (max 4000 characters).'], 422);
            $phones = array_slice(array_values(array_unique(array_filter(array_map('wa_key', (array)($in['phones'] ?? []))))), 0, 30); @set_time_limit(120); $emp = (int)($auth['employee_id'] ?? 0);
            $o = ['sent' => 0, 'closed' => 0, 'optout' => 0, 'failed' => 0, 'err' => ''];
            foreach ($phones as $ph) {
                $c = wa_contact($pdo, $ph); if (!$c) { $o['failed']++; continue; }
                if ((int)$c['optout'] === 1 || (int)($c['camp_optout'] ?? 0) === 1) { $o['optout']++; continue; }
                if (empty($c['last_in_at']) || strtotime((string)$c['last_in_at']) < time() - 86400) { $o['closed']++; continue; }
                $nm = trim((string)$c['name']); $first = $nm !== '' ? preg_split('/\s+/u', $nm)[0] : ''; $t = str_replace(['{name}', '{first_name}'], $first !== '' ? $first : 'there', $text);
                [$ok, $r] = wa_send_text($pdo, $c, $t, 'campaign', $emp);
                if ($ok) $o['sent']++; else { if (stripos((string)$r, '24-hour') !== false) $o['closed']++; else { $o['failed']++; if ($o['err'] === '') $o['err'] = mb_substr((string)$r, 0, 160); } }
                usleep(60000);
            }
            if (function_exists('wa_log') && $o['sent']) wa_log($pdo, 'campaign', true, 'text to the list: ' . $o['sent'] . ' sent, ' . $o['closed'] . ' window closed');
            json_response(array_merge(['ok' => true], $o));
        }
        case 'wa.camp_people_csv': {
            $c = wa_camp_row($pdo, (int)($_GET['id'] ?? 0)); if (!$c) json_response(['error' => 'Campaign not found.'], 404);
            $f = in_array((string)($_GET['f'] ?? 'all'), ['all', 'delivered', 'read', 'replied', 'failed', 'retry', 'skipped', 'queued', 'sent', 'held'], true) ? (string)($_GET['f'] ?? 'all') : 'all';
            $tpl = null; try { $tpl = wa_tpl_row($pdo, (int)$c['tpl_id']); } catch (Throwable $e) { }
            $fn = 'campaign_' . $c['id'] . '_' . ($f === 'all' ? 'everyone' : $f) . '_' . date('Y-m-d') . '.csv';
            header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="' . $fn . '"'); header('Cache-Control: no-store');
            $cell = function ($v) { $v = str_replace(["\r", "\n", "\t"], ' ', (string)$v); if ($v !== '' && strpos('=+-@', $v[0]) !== false) $v = "'" . $v; return '"' . str_replace('"', '""', $v) . '"'; };
            echo "\xEF\xBB\xBF" . implode(',', array_map($cell, ['Name', 'Phone', 'Status', 'Version', 'Why', 'Tries', 'Sent at', 'Next try', 'Message'])) . "\r\n"; $after = 0;
            $lab = ['sent' => 'Sent', 'delivered' => 'Delivered', 'read' => 'Read', 'replied' => 'Replied', 'failed' => 'Failed', 'retry' => 'Trying again', 'skipped' => 'Skipped', 'queued' => 'Waiting'];
            while (true) {
                $rows = wa_camp_people_rows($pdo, $c, $tpl, $f, '', 1, 0, $after, 2000); if (!$rows) break;
                foreach ($rows as $r) { $after = max($after, (int)$r['id']); echo implode(',', array_map($cell, [$r['name'], $r['phone'], $lab[$r['status']] ?? $r['status'], $r['version'], $r['why'], $r['tries'] . ' of 3', $r['sent_at'] ?? '', $r['next_try'] ?? '', $r['text']])) . "\r\n"; }
                if (count($rows) < 2000) break;
            }
            exit;
        }
        case 'wa.reports': {
            $days = in_array((int)($_GET['days'] ?? 30), [7, 30, 90], true) ? (int)$_GET['days'] : 30; $from = date('Y-m-d 00:00:00', strtotime('-' . ($days - 1) . ' days'));
            $daily = []; for ($i = $days - 1; $i >= 0; $i--) $daily[date('Y-m-d', strtotime("-$i days"))] = ['in' => 0, 'out' => 0, 'tpl' => 0];
            $q = $pdo->prepare("SELECT SUBSTR(ts, 1, 10) AS d, dir, mtype, COUNT(*) AS n FROM wa_messages WHERE ts >= ? AND dir IN ('in', 'out') GROUP BY SUBSTR(ts, 1, 10), dir, mtype"); $q->execute([$from]);
            foreach ($q->fetchAll() as $r) { if (!isset($daily[$r['d']])) continue; if ($r['dir'] === 'in') $daily[$r['d']]['in'] += (int)$r['n']; elseif ($r['mtype'] === 'template') $daily[$r['d']]['tpl'] += (int)$r['n']; else $daily[$r['d']]['out'] += (int)$r['n']; }
            $dl = []; foreach ($daily as $d => $v) $dl[] = ['d' => $d] + $v;
            $nm = []; foreach ($pdo->query("SELECT id, label, display FROM wa_numbers")->fetchAll() as $n) $nm[(int)$n['id']] = ['number' => $n['label'] !== '' ? $n['label'] : $n['display'], 'in' => 0, 'out' => 0, 'tpl' => 0, 'delivered' => 0, 'read' => 0, 'failed' => 0];
            $q = $pdo->prepare("SELECT number_id, dir, mtype, status, COUNT(*) AS n FROM wa_messages WHERE ts >= ? AND dir IN ('in', 'out') GROUP BY number_id, dir, mtype, status"); $q->execute([$from]);
            foreach ($q->fetchAll() as $r) { $k = (int)$r['number_id']; if (!isset($nm[$k])) continue; $n = (int)$r['n']; if ($r['dir'] === 'in') { $nm[$k]['in'] += $n; continue; } if ($r['mtype'] === 'template') $nm[$k]['tpl'] += $n; else $nm[$k]['out'] += $n; if ($r['status'] === 'delivered' || $r['status'] === 'read') $nm[$k]['delivered'] += $n; if ($r['status'] === 'read') $nm[$k]['read'] += $n; if ($r['status'] === 'failed') $nm[$k]['failed'] += $n; }
            $names = employee_names_by_id($pdo); $stats = wa_person_stats($pdo, $days); $ppl = [];
            foreach (wa_people($pdo) as $p) { $s = $stats[$p['emp_id']] ?? null; $ppl[] = ['emp_id' => $p['emp_id'], 'name' => $p['name'], 'open' => $p['open'], 'replies' => $s['replies'] ?? 0, 'answered' => $s['answered'] ?? 0, 'median' => $s['median'] ?? null, 'avg' => $s['avg'] ?? null, 'fast' => $s['fast'] ?? null]; }
            $src = ['query' => 0, 'campaign' => 0, 'community' => 0]; $q = $pdo->prepare("SELECT source, COUNT(*) AS n FROM wa_contacts WHERE first_seen >= ? AND last_in_at IS NOT NULL GROUP BY source"); $q->execute([$from]); foreach ($q->fetchAll() as $r) if (isset($src[$r['source']])) $src[$r['source']] = (int)$r['n'];
            $w = $pdo->query("SELECT last_in_at FROM wa_contacts WHERE last_in_at IS NOT NULL AND (last_out_at IS NULL OR last_out_at < last_in_at) AND optout = 0 AND status = 'open'")->fetchAll(); $waitMin = array_map(fn($r) => (time() - strtotime((string)$r['last_in_at'])) / 60, $w);
            $camps = []; foreach ($pdo->query("SELECT * FROM wa_campaigns WHERE created_at >= '" . $from . "' ORDER BY id DESC LIMIT 12")->fetchAll() as $c) { $c['audience'] = []; $c['vars'] = []; $camps[] = wa_camp_result($pdo, $c, $cfg); }
            $tplN = array_sum(array_column($dl, 'tpl')); $fu = (int)$pdo->query("SELECT COUNT(*) FROM wa_fu_log WHERE status = 'sent' AND sent_at >= '" . $from . "'")->fetchColumn();
            json_response(['days' => $days, 'daily' => $dl, 'numbers' => array_values($nm), 'people' => $ppl, 'sources' => $src, 'waiting' => ['n' => count($w), 'avg_min' => $waitMin ? round(array_sum($waitMin) / count($waitMin)) : 0, 'max_min' => $waitMin ? (int)round(max($waitMin)) : 0],
                'campaigns' => $camps, 'cost' => ['templates' => $tplN, 'followups' => $fu, 'estimate' => round($tplN * (float)$cfg['rate_marketing'], 2), 'rate' => (float)$cfg['rate_marketing']], 'totals' => ['in' => array_sum(array_column($dl, 'in')), 'out' => array_sum(array_column($dl, 'out')), 'tpl' => $tplN]]);
        }
    }
}
