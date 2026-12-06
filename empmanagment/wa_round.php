<?php
/**
 * wa_round.php — 🔄 7-Day Round (owner, 3 Dec 2026).
 *
 * "Split ALL my customers over 7 days, in many parts (ordered, wanted to buy, asked, only said hello, never answered …). I see the audience of each part for
 *  the day, I add my own campaign on the parts I choose and it starts. Within 7 days every customer has had his turn once."
 *
 * How it works
 *  - Every customer belongs to exactly ONE part (wr7_segs: buyers by their last order and how often they ordered; people who never ordered by what they did -
 *    about to buy, interested, thinking, asked questions, only hello, not interested, never answered - and when) and to exactly ONE day of the week
 *    (1 = Monday … 7 = Sunday, from his phone number; it never changes).
 *  - The day follows the SALES DAY (10 AM to 10 AM, the Day timing of the HRMS), not midnight.
 *  - NOTHING runs by itself (owner: "no auto run, we send by hand"). On the page the owner ticks the parts, chooses one of HIS OWN campaigns (made on the
 *    Campaigns page, any status) and presses Start: a normal campaign is made - a copy of his campaign (same message, variables, photo, speed, utility share,
 *    "who to leave out" rules) for "these parts x that day" - and the normal campaign engine sends it. So every rule of a campaign holds: opted-out customers,
 *    quiet hours, room per number, and the re-send of failed marketing as utility (Module A's rescue, Modules B and C).
 *  - A customer whose campaign message FAILED and who then writes to us (he answers the utility message) gets the campaign's OWN message as the answer -
 *    the words the owner chose - instead of the general price offer (wr7_reply_body, called by the offer run in wa_offer.php). Free: inside his 24 hours.
 *  - The only thing the minute job does here is the daily count (one read of the customers, about 7 seconds).
 *
 *   wa.r7_get    GET  (admin)   the parts, how many customers each has per day, the campaigns to choose from, what was sent, the report
 *   wa.r7_start  POST (admin)   {segs: [keys], camp: id, day: 1-7, again?: 1, force?: 1}   make + start one campaign for these parts x that day
 *                               camp < 0 = a PRE-MADE MESSAGE (template #-camp) instead of a campaign (owner, 3 Dec 2026: the pickers list the templates, Marketing and Utility)
 *                               {kind: 'new', files: ['import_3dec26_1520'], camp: id}   the same for the new customers of these inserted files
 *                               {kind: 'ln', types: [keys], days: [0-6] | [], camp: id}   the same for these types of the 7-Day Lineup (days ago of the last message; [] = all)
 *                               p: 'line' = the text for {{2}} of a pre-made message with 2 fill-ins ({{1}} = his first name), e.g. the price line of an ln_px_ message
 *                               p: '@price' = 🤖 HIS NEXT PRICE in {{2}}, worked out for every customer from his own chat when it is sent (wa_nprice.php: Rs 100 less than the
 *                                  lowest price our side told him, never below the chart's floor; nothing told = the chart's 6% price) - campaign variable source next_price
 *   wa.r7_ln_plan POST (admin)  {day, type, camp, p} one cell of the Lineup plan (camp 0 = nothing) · {reset: 1, day: 1-6 | -1 = all} back to the suggestion   (see wr7_ln_plan)
 *                               {np_step: 10-1000} 🤖 rupees less each time for the automatic price (setting wa_np_step, default 100)
 *   wa.oldmods GET / wa.oldmods_set POST {key | all, on} (admin)   ⏻ the old modules' switches (Module B, C, Cold funnel, second try)
 *   wa.r7_np_preview POST (admin) {type, day}   🤖 the automatic price of up to 8 people of that type and day, with why (nothing is sent)
 *   wa.r7_msg    POST (admin)   {camp, p, type?}   👁 the message a picker value sends, as the customer sees it, with its fill-ins (wr7_msg_view)
 *   wa.r7_save   POST (admin)   {skip_lineup}
 *   wa.r7_plan_del POST (admin) {id}   take a timed start back · wa.r7_start with at: 'Y-m-d H:i' = a timed start (setting wa_r7_plan, made by the minute job at that time)
 *   wa.r7_count  POST (admin)   count the parts again (at most every 30 minutes; done by the minute job)
 *
 * Other code: wr7_segs_sql() is used by wa_aud_where() (filters r7seg + r7day + r7date), wr7_tick($pdo) runs from the minute job (wa_more.php),
 *             wr7_camp_ids($pdo, $since) gives the campaigns this module made (Sales Live cost panel), wr7_reply_body() / wr7_reply_send() by wa_offer.php.
 * Settings: wa_r7_ln_plan (🗓 the Lineup plan, type x day) · wa_r7_new_from (New customers: only files inserted from this moment) · wa_r7_ord_at (order book wa_r7_ord) · wa_r7_cfg · wa_r7_counts · wa_r7_log · wa_r7_tick_at · wa_r7_count_ask · wa_r7_err · wa_r7_load_max · wa_r7_reply (0 = the usual offer answers) · wa_np_step (🤖 automatic price: rupees less each time)
 */
if (!isset($pdo) || !function_exists('json_response')) { return; }

if (!function_exists('wr7_segs')) {

/** The groups the parts are shown in: key => title. */
function wr7_groups(): array
{
    return ['b1' => 'Customers who ordered ONCE', 'b2' => 'Customers who ordered 2 times or more', 'bx' => 'Ordered before (date not known)',
        'hot' => 'Was about to buy, did not order (hot)', 'int' => 'Interested, did not order', 'con' => 'Thinking about it, did not order', 'talk' => 'Asked questions, did not order',
        'hello' => 'Only wrote hello / yes / ok (1-2 messages)', 'not' => 'Said "not interested"', 'fail' => 'Message FAILED - nothing of ours ever reached him', 'never' => 'Never wrote to us'];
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
    $S['n_s1'] = ['Got 1 message of ours, never answered', 'never', 'never', 0, 0, 's1'];
    $S['n_s3'] = ['Got 2-3 messages of ours, never answered', 'never', 'never', 0, 0, 's3'];
    $S['n_s4'] = ['Got 4 or more messages of ours, never answered', 'never', 'never', 0, 0, 's4'];
    // owner (3 Dec 2026): "show me the failed ones too" - a group of its own, by how many times we tried
    $S['n_f1'] = ['Failed · we sent 1 message, it was not delivered', 'fail', 'never', 0, 0, 'f1'];
    $S['n_f3'] = ['Failed · we sent 2-3 messages, none was delivered', 'fail', 'never', 0, 0, 'f3'];
    $S['n_f4'] = ['Failed · we sent 4 or more messages, none was delivered', 'fail', 'never', 0, 0, 'f4'];
    $S['n_untried'] = ['Never messaged yet', 'never', 'never', 0, 0, 'untried'];
    return $S;
}
/** The sales day of a moment ('Y-m-d'): the day runs from the day-start time (10 AM) to the next one, as everywhere in the HRMS. */
function wr7_bizdate(?PDO $pdo = null, ?int $now = null): string
{
    $now = $now ?? time();
    if ($pdo instanceof PDO && function_exists('biz_day_of')) { try { $d = (string)biz_day_of($pdo, $now); if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return $d; } catch (Throwable $e) { } }
    return date('Y-m-d', $now - 10 * 3600);
}
/** The moment the parts of a sales day are cut at (the start of that date), so a customer does not change part in the middle of a sales day. */
function wr7_day0(string $bizdate): int
{
    return (int)strtotime($bizdate . ' 00:00:00');
}
/** The day of the week of a sales day: 1 = Monday … 7 = Sunday. */
function wr7_part(string $bizdate): int
{
    return (int)date('N', (int)strtotime($bizdate . ' 12:00:00'));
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
            if ($sub === 's1') $w[] = 'COALESCE(x7.deliv_n, 0) = 1';
            elseif ($sub === 's3') { $w[] = 'COALESCE(x7.deliv_n, 0) >= 2'; $w[] = 'COALESCE(x7.deliv_n, 0) <= 3'; }
            elseif ($sub === 's4') $w[] = 'COALESCE(x7.deliv_n, 0) >= 4';
            elseif ($sub === 'f1') { $w[] = 'COALESCE(x7.deliv_n, 0) = 0'; $w[] = 'COALESCE(x7.out_n, 0) = 1'; }
            elseif ($sub === 'f3') { $w[] = 'COALESCE(x7.deliv_n, 0) = 0'; $w[] = 'COALESCE(x7.out_n, 0) >= 2'; $w[] = 'COALESCE(x7.out_n, 0) <= 3'; }
            elseif ($sub === 'f4') { $w[] = 'COALESCE(x7.deliv_n, 0) = 0'; $w[] = 'COALESCE(x7.out_n, 0) >= 4'; }
            else { $w[] = 'COALESCE(x7.deliv_n, 0) = 0'; $w[] = 'COALESCE(x7.out_n, 0) = 0'; }
        }
    }
    return '(' . implode(' AND ', $w) . ')';
}
/** Several parts at once ("b1_7,b1_15"): one of them. null = empty or an unknown part in the list (the campaign filter then matches nobody). */
function wr7_segs_sql(string $list, int $day0): ?string
{
    $ks = array_values(array_unique(array_filter(array_map('trim', explode(',', $list)), function ($x) { return $x !== ''; }))); if (!$ks || count($ks) > 80) return null;
    $w = []; foreach ($ks as $k) { $x = wr7_seg_sql($k, $day0); if ($x === null) return null; $w[] = $x; }
    return count($w) === 1 ? $w[0] : '(' . implode(' OR ', $w) . ')';
}
function wr7_cfg(PDO $pdo): array
{
    $c = json_decode((string)setting_get($pdo, 'wa_r7_cfg', ''), true); if (!is_array($c)) $c = [];
    return ['skip_lineup' => array_key_exists('skip_lineup', $c) ? (empty($c['skip_lineup']) ? 0 : 1) : 1, 'src' => in_array((string)($c['src'] ?? ''), ['contacts', 'all'], true) ? (string)$c['src'] : 'contacts'];
}
/** The server-load pause of the other chat holds campaigns ('' = it does not). Only reads; the page shows it and asks before a start. */
function wr7_held(PDO $pdo): string
{
    $st = json_decode((string)setting_get($pdo, 'wa_load_pause', ''), true); $sch = json_decode((string)setting_get($pdo, 'wa_load_pause_sched', ''), true);
    if (is_array($st) && !empty($st['on']) && !empty($st['ids'])) return 'Campaigns are paused for the server load right now (' . count((array)$st['ids']) . ' held).';
    if (is_array($sch) && $sch) return 'Scheduled campaigns are held for the server load right now.';
    return '';
}
/** How many customers each part has, per day of the week: ONE pass over the customers. */
/** 🛍 Days of rest after an order (owner, 3 Dec 2026: "who ordered gets no campaign for 15 days"). 0 = no such rule. Setting wa_r7_rest_days. */
function wr7_rest_days(PDO $pdo): int
{
    try { return max(0, min(60, (int)setting_get($pdo, 'wa_r7_rest_days', '15'))); } catch (Throwable $e) { return 15; }
}
/** 🧵 Days of the 7-Day Lineup: whoever wrote to us in these days is the Lineup's, not the Round's. 0 = no such rule. Setting wa_r7_ln_days. */
function wr7_ln_days(PDO $pdo): int
{
    try { return max(0, min(30, (int)setting_get($pdo, 'wa_r7_ln_days', '7'))); } catch (Throwable $e) { return 7; }
}
/** 🧵 The TYPES of the 7-Day Lineup (owner, 3 Dec 2026: "cut the lineup into as many kinds as there are"): key => label. Every writer is in exactly one, the first that fits. */
function wr7_ln_types(): array
{
    return ['pend' => 'Was ordering · address / payment not finished', 'rply' => 'Got our Lineup message, replied, did not order', 're' => 'Bought before, wrote again', 'ml100' => 'Asked for 100 ml', 'ml50' => 'Asked for 50 ml', 'ml20' => 'Asked for 20 ml',
        'season' => 'Asked for a season / occasion / gift', 'price' => 'Asked the price, did not order', 'trust' => 'Asked: original? COD? reviews?', 'size' => 'Asked about size / sample (no ml named)',
        'talk' => 'Chatted (3+ messages), no clear topic', 'hello' => 'Only hello / yes / one tap', 'notpx' => 'Asked the price, then said no', 'not' => 'Said no / not interested', 'fresh' => 'Wrote after the last sorting (sorted tonight at 3)'];
}
/** The type of ONE writer from what he wrote in these days ($texts oldest first) and whether he bought before. Latin words match as whole words, Gujarati / Hindi script as parts.
 *  $replied = a Lineup message of ours reached him and he wrote AFTER it (owner, 3 Dec 2026: "he replied but did not order - the next day he must be a different type"): 'rply',
 *  unless he said no ('not' / 'notpx') or is giving his address / payment ('pend'). Who did not reply stays in his type and moves on day by day; who ordered is left out. */
function wr7_ln_type(array $texts, bool $bought, bool $replied = false): string
{
    $norm = function (string $t): string { $t = mb_strtolower(trim($t)); $t = (string)preg_replace('/(?<=\d)(?=\p{L})|(?<=\p{L})(?=\d)/u', ' ', $t); return ' ' . trim((string)preg_replace('/[^\p{L}\p{N}\p{M}]+/u', ' ', $t)) . ' '; };
    $has = function (string $n, array $ws): bool { foreach ($ws as $w) { if (preg_match('/^[a-z0-9 ]+$/', $w)) { if (strpos($n, ' ' . $w . ' ') !== false) return true; } elseif (mb_strpos($n, $w) !== false) return true; } return false; };
    $T = []; foreach ($texts as $t) { $t = (string)$t; if (trim($t) !== '') $T[] = $norm($t); }
    if (!$T) return $bought ? 're' : 'hello';
    $all = implode(' ', $T); $last = $T[count($T) - 1];
    $pw = ['price', 'rate', 'kimat', 'kitna', 'kitne', 'kitni', 'discount', 'costly', 'expensive', 'mehnga', 'mahenga', 'mahnga', 'sasta', 'cheap', 'budget', 'offer', 'ભાવ', 'કિંમત', 'કેટલા', 'સસ્તું', 'મોંઘું', 'कीमत', 'कितना', 'कितने', 'सस्ता', 'महंगा'];
    if ($has($last, ['not interested', 'no thanks', 'nahi chahiye', 'nahi chaiye', 'nhi chahiye', 'nathi joitu', 'nathi joitu', 'dont want', 'don t want', 'not now', 'stop', 'નથી જોઈતું', 'નથી જોઇતું', 'ના જોઈએ', 'नहीं चाहिए', 'नही चाहिए'])) return (!$has($last, ['stop', 'block', 'unsubscribe']) && ($has($all, $pw) || preg_match('/ (100|50|20) ?ml /', $all))) ? 'notpx' : 'not';   // owner 3 Dec: who said no AFTER talking about the price gets a lower price later; a plain no (or stop) gets nothing
    if ($has($all, ['address', 'pincode', 'pin code', 'payment', 'paid', 'upi', 'qr', 'order karna', 'order karo', 'order kar', 'order confirm', 'place order', 'એડ્રેસ', 'પેમેન્ટ', 'ઓર્ડર', 'पता', 'पेमेंट', 'ऑर्डर'])) return 'pend';
    if ($replied) return 'rply';
    if ($bought) return 're';
    for ($i = count($T) - 1; $i >= 0; $i--) if (preg_match('/ (100|50|20) ?ml /', $T[$i], $m)) return 'ml' . $m[1];   // the size he named last
    if ($has($all, ['winter', 'summer', 'monsoon', 'season', 'wedding', 'marriage', 'shaadi', 'shadi', 'party', 'gift', 'gifting', 'festival', 'diwali', 'office', 'daily use', 'occasion', 'birthday', 'anniversary', 'શિયાળ', 'ઉનાળ', 'લગ્ન', 'ગિફ્ટ', 'ભેટ', 'सर्दी', 'गर्मी', 'शादी', 'गिफ्ट'])) return 'season';
    if ($has($all, $pw)) return 'price';
    if ($has($all, ['original', 'asli', 'real', 'fake', 'genuine', 'review', 'reviews', 'cod', 'cash on delivery', 'trust', 'bharosa', 'vishwas', 'proof', 'guarantee', 'nakli', 'duplicate', 'અસલી', 'ઓરિજિનલ', 'નકલી', 'વિશ્વાસ', 'असली', 'ओरिजिनल', 'नकली', 'भरोसा'])) return 'trust';
    if ($has($all, ['ml', 'size', 'quantity', 'sample', 'tester', 'bottle', 'ટેસ્ટર', 'સાઇઝ', 'साइज'])) return 'size';
    return count($T) >= 3 ? 'talk' : 'hello';
}
/** 🌙 The nightly sorting (with the count, after 03:00 and on "Count again"): everybody who wrote in the lineup's days gets his type from his messages of those days.
 *  Reads the messages of these people only (by their number), 1,000 people at a time; stops after $maxSec and goes on the next time. Table wa_r7_ln. */
function wr7_ln_sort(PDO $pdo, int $d0, int $maxSec = 90): array
{
    $t0 = microtime(true); $o = ['n' => 0, 'left' => 0, 'by' => []];
    $my = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $pdo->exec("CREATE TABLE IF NOT EXISTS wa_r7_ln (phone VARCHAR(12) NOT NULL PRIMARY KEY, typ VARCHAR(10) NOT NULL DEFAULT '', at DATETIME NULL" . ($my ? ', KEY k_typ (typ)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : ')'));
    $sc = wr7_ln_cols($pdo);   // 🪜 since = the start of his stay in the Lineup (the ladder counts from there), li = his last message at this sorting
    $ld = max(1, wr7_ln_days($pdo)); $since = date('Y-m-d H:i:s', $d0 - $ld * 86400); $nowS = date('Y-m-d H:i:s');
    $q = $pdo->prepare("SELECT c.phone, COALESCE(s.n, 0) AS n FROM wa_contacts c LEFT JOIN wa_cust s ON s.phone = c.phone WHERE c.last_in_at >= ? LIMIT 200000"); $q->execute([$since]);
    $bought = []; foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $bought[(string)$r['phone']] = (int)$r['n'] > 0;
    // 🔁 when a Lineup message of ours last reached him in these days (its campaigns are named '🔄 Lineup · …'): who wrote AFTER it replied to it = type 'rply'
    $lnAt = [];
    try { $iq = $pdo->prepare("SELECT id FROM wa_campaigns WHERE created_at >= ? AND name LIKE ?"); $iq->execute([$since, '🔄 Lineup%']); $ids = array_map('intval', $iq->fetchAll(PDO::FETCH_COLUMN));
        if ($ids) foreach ($pdo->query("SELECT phone, MAX(sent_at) AS at FROM wa_camp_items WHERE camp_id IN (" . implode(',', $ids) . ") AND status = 'sent' AND sent_at IS NOT NULL GROUP BY phone")->fetchAll(PDO::FETCH_ASSOC) as $r) $lnAt[(string)$r['phone']] = (string)$r['at']; }
    catch (Throwable $e) { $lnAt = []; }
    $o['lnsent'] = count($lnAt);
    $chunks = array_chunk(array_keys($bought), 1000);
    foreach ($chunks as $i => $ch) {
        if (microtime(true) - $t0 > $maxSec) { $o['left'] = (count($chunks) - $i) * 1000; break; }
        $ch = array_map('strval', $ch); $in = implode(',', array_fill(0, count($ch), '?'));
        $m = $pdo->prepare("SELECT phone, body, ts FROM wa_messages WHERE dir = 'in' AND ts >= ? AND phone IN ($in) ORDER BY id"); $m->execute(array_merge([$since], $ch));
        $tx = []; $li = []; $fi = []; foreach ($m->fetchAll(PDO::FETCH_ASSOC) as $r) { $p1 = (string)$r['phone']; if (!isset($tx[$p1])) $tx[$p1] = []; if (count($tx[$p1]) < 40) $tx[$p1][] = mb_substr((string)$r['body'], 0, 300); if ((string)$r['ts'] > ($li[$p1] ?? '')) $li[$p1] = (string)$r['ts']; if (!isset($fi[$p1]) || (string)$r['ts'] < $fi[$p1]) $fi[$p1] = (string)$r['ts']; }
        // 🪜 his stay goes on when his last message at the previous sorting is less than the lineup's days before his first message now; else a new stay starts with that message
        $old = []; if ($sc) { try { $oq = $pdo->prepare("SELECT phone, since, li FROM wa_r7_ln WHERE phone IN ($in)"); $oq->execute($ch); foreach ($oq->fetchAll(PDO::FETCH_ASSOC) as $r) $old[(string)$r['phone']] = $r; } catch (Throwable $e) { $old = []; } }
        $vals = []; $args = [];
        foreach ($ch as $p1) { $ty = wr7_ln_type($tx[$p1] ?? [], !empty($bought[$p1]), isset($lnAt[$p1]) && ($li[$p1] ?? '') > $lnAt[$p1]); $o['by'][$ty] = ($o['by'][$ty] ?? 0) + 1; $o['n']++;
            if (!$sc) { $vals[] = '(?, ?, ?)'; array_push($args, $p1, $ty, $nowS); continue; }
            $f1 = $fi[$p1] ?? ($li[$p1] ?? $nowS); $o1 = $old[$p1] ?? null;
            $sn = ($o1 && !empty($o1['since']) && !empty($o1['li']) && (int)strtotime((string)$o1['li']) >= (int)strtotime($f1) - $ld * 86400) ? (string)$o1['since'] : $f1;
            $vals[] = '(?, ?, ?, ?, ?)'; array_push($args, $p1, $ty, $nowS, $sn, $li[$p1] ?? $f1); }
        if ($vals) $pdo->prepare("REPLACE INTO wa_r7_ln (phone, typ, at" . ($sc ? ', since, li' : '') . ") VALUES " . implode(', ', $vals))->execute($args);
    }
    try { $pdo->prepare("DELETE FROM wa_r7_ln WHERE at < ?")->execute([date('Y-m-d H:i:s', time() - ($ld + 3) * 86400)]); } catch (Throwable $e) { }
    $o['sec'] = round(microtime(true) - $t0, 1); $o['at'] = date('Y-m-d H:i');
    return $o;
}
/** 🛍 WHO ORDERED LATELY, from EVERY order book: the website's orders (shop_orders) AND the orders typed in the panel (manual_orders — since 24 Nov 2026 nearly all orders, about 300 a day;
 *  the customer summary wa_cust knows only the website's, so the rest box showed 3-7 people for a day with 300 orders). Table wa_r7_ord: one row per customer (10 digits) with his LAST order of
 *  the last 62 days. Two small date-range reads, so it is brought up to date before every count and before every campaign of this page. */
function wr7_ord_tables(PDO $pdo): bool
{
    static $ok = null; if ($ok !== null) return $ok;
    try {
        $my = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'; $coll = '';
        if ($my) { try { $cn = (string)$pdo->query("SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wa_contacts' AND COLUMN_NAME = 'phone'")->fetchColumn(); if (preg_match('/^utf8mb4_[a-z0-9_]+$/', $cn)) $coll = ' COLLATE ' . $cn; } catch (Throwable $e) { } }   // the collation of wa_contacts, so the joins need no conversion
        $pdo->exec("CREATE TABLE IF NOT EXISTS wa_r7_ord (phone VARCHAR(12) NOT NULL PRIMARY KEY, last_at DATETIME NOT NULL" . ($my ? ", KEY k_last (last_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4" . $coll : ")"));
        return $ok = true;
    } catch (Throwable $e) { return $ok = false; }
}
function wr7_ord_sync(PDO $pdo, int $maxAge = 60): array
{
    if (!wr7_ord_tables($pdo)) return ['err' => 'no table'];
    $now = time(); if ($maxAge > 0 && (int)setting_get($pdo, 'wa_r7_ord_at', '0') > $now - $maxAge) return ['skip' => 1];
    $from = date('Y-m-d 00:00:00', $now - 62 * 86400); $L = []; $o = ['web' => 0, 'panel' => 0];
    $key = "SUBSTR(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '+', ''), '(', ''), ')', ''), -10)";
    $Q = ['web' => "SELECT $key AS k, MAX(created_at) AS d FROM shop_orders WHERE created_at >= ? AND phone IS NOT NULL AND phone <> '' GROUP BY 1",
        'panel' => "SELECT $key AS k, MAX(order_date) AS d FROM manual_orders WHERE order_date >= ? AND phone IS NOT NULL AND phone <> '' GROUP BY 1"];
    foreach ($Q as $src => $sql) {
        try { $q = $pdo->prepare($sql); $q->execute([$from]);
            foreach ($q->fetchAll(PDO::FETCH_NUM) as $r) { $k = (string)$r[0]; $d = substr((string)$r[1], 0, 19); if (!preg_match('/^[6-9]\d{9}$/', $k) || $d === '') continue; $o[$src]++; if (!isset($L[$k]) || $d > $L[$k]) $L[$k] = $d; }
        } catch (Throwable $e) { $o[$src . '_err'] = mb_substr($e->getMessage(), 0, 100); }
    }
    foreach (array_chunk(array_keys($L), 500) as $ch) { $v = []; foreach ($ch as $k) { $v[] = (string)$k; $v[] = $L[$k]; } $pdo->prepare("REPLACE INTO wa_r7_ord (phone, last_at) VALUES " . implode(',', array_fill(0, count($ch), '(?, ?)')))->execute($v); }
    try { $pdo->prepare("DELETE FROM wa_r7_ord WHERE last_at < ?")->execute([$from]); } catch (Throwable $e) { }
    setting_set($pdo, 'wa_r7_ord_at', (string)$now); $o['n'] = count($L); $o['at'] = date('Y-m-d H:i', $now); return $o;
}
/** The count (about 8 s on a million customers; made once a night and when asked). Every customer is in ONE box, in this order:
 *  cannot be messaged -> ordered in the last 15 days (rest) -> wrote in the last 7 days (7-Day Lineup) -> in the automatic lineup (only when the tick is on) -> the 7-Day Round.
 *  'ok' of a part = the Round's people of it. sum = the boxes (they add up to total); rest / ln / new = the day lists of the other boxes. */
function wr7_count(PDO $pdo, string $src, string $bizdate): array
{
    $d0 = wr7_day0($bizdate); $case = 'CASE';
    foreach (wr7_segs() as $k => $x) $case .= ' WHEN ' . wr7_seg_sql($k, $d0) . " THEN '" . $k . "'";
    $case .= " ELSE 'x' END";
    if (function_exists('wa_cust_ready')) wa_cust_ready($pdo);
    if (function_exists('cfun_tables')) { try { cfun_tables($pdo); } catch (Throwable $e) { } }
    $o7 = []; try { $o7 = wr7_ord_sync($pdo, 0); } catch (Throwable $e) { $o7 = ['err' => mb_substr($e->getMessage(), 0, 100)]; wr7_ord_tables($pdo); }   // the orders of every book (website + panel), fresh for this count
    if ($src === 'all') { $from = "wa_cust s LEFT JOIN wa_contacts c ON c.phone = s.phone LEFT JOIN wa_cfun x7 ON x7.phone = s.phone LEFT JOIN wa_r7_ord o7 ON o7.phone = s.phone WHERE s.phone REGEXP '^[6-9][0-9]{9}$'"; $P = 's.phone'; }
    else { $from = "wa_contacts c LEFT JOIN wa_cust s ON s.phone = c.phone LEFT JOIN wa_cfun x7 ON x7.phone = c.phone LEFT JOIN wa_r7_ord o7 ON o7.phone = c.phone"; $P = 'c.phone'; }
    $o = ['at' => time(), 'for' => $bizdate, 'src' => $src, 'total' => 0, 'ok' => 0, 'days' => [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0, 6 => 0, 7 => 0], 'segs' => []];
    foreach (wr7_segs() as $k => $x) $o['segs'][$k] = ['n' => 0, 'ok' => 0, 'parts' => [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0, 6 => 0, 7 => 0]];
    $md = wr7_short_days($pdo); $cfg = wr7_cfg($pdo); $rd = wr7_rest_days($pdo); $ld = wr7_ln_days($pdo);
    $dt = function (int $n) use ($d0) { return "'" . date('Y-m-d H:i:s', $d0 - $n * 86400) . "'"; };
    $able = '(COALESCE(c.optout, 0) = 0 AND COALESCE(c.camp_optout, 0) = 0)';
    $rest = $rd > 0 ? '((s.last_order IS NOT NULL AND s.last_order >= ' . $dt($rd - 1) . ') OR (o7.last_at IS NOT NULL AND o7.last_at >= ' . $dt($rd - 1) . '))' : '(1 = 0)';   // an order in ANY book: website (wa_cust) or panel (wa_r7_ord)
    $J7 = ' LEFT JOIN wa_r7_ord o7 ON o7.phone = c.phone';
    $lw = []; if ($ld > 0) $lw[] = 'c.last_in_at >= ' . $dt($ld - 1);
    $o['quiet_days'] = ($md > 0 && !empty($cfg['skip_lineup'])) ? $md : 0; if ($o['quiet_days'] > 0) $lw[] = "c.last_in_at >= '" . date('Y-m-d H:i:s', time() - $md * 86400) . "'";   // 2-module mode: whoever wrote in the last N days is in the short lineup
    $ln = $lw ? '(c.last_in_at IS NOT NULL AND (' . implode(' OR ', $lw) . '))' : '(1 = 0)';
    $o['rest_days'] = $rd; $o['ln_days'] = $ld; $o['ord'] = $o7; $sum = ['total' => 0, 'cant' => 0, 'rest' => 0, 'ln' => 0, 'old' => 0, 'round' => 0];
    $q = $pdo->query("SELECT $case AS seg, MOD(CRC32($P), 7) AS part, COUNT(*) AS n, SUM(CASE WHEN $able AND NOT $rest AND NOT $ln THEN 1 ELSE 0 END) AS ok, SUM(CASE WHEN $able AND $rest THEN 1 ELSE 0 END) AS rs, SUM(CASE WHEN $able AND NOT $rest AND $ln THEN 1 ELSE 0 END) AS ln, SUM(CASE WHEN $able THEN 0 ELSE 1 END) AS cant FROM $from GROUP BY 1, 2");
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $k = (string)$r['seg']; $n = (int)$r['n']; $ok = (int)$r['ok']; $o['total'] += $n; $o['ok'] += $ok; $o['days'][(int)$r['part'] + 1] += $ok;
        $sum['total'] += $n; $sum['cant'] += (int)$r['cant']; $sum['rest'] += (int)$r['rs']; $sum['ln'] += (int)$r['ln'];
        if (!isset($o['segs'][$k])) continue;
        $o['segs'][$k]['n'] += $n; $o['segs'][$k]['ok'] += $ok; $o['segs'][$k]['parts'][(int)$r['part'] + 1] += $ok;
    }
    // the people of the automatic lineup who are in none of the boxes above: taken out of the Round's parts while the tick "leave out the lineup people" is on.
    // Driven from the lineup's rows (a few ten thousand) to the customer by his number, never the other way round.
    if (!empty($cfg['skip_lineup'])) {
        try {
            $sj = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'STRAIGHT_JOIN' : 'JOIN';
            $q = $pdo->query("SELECT $case AS seg, MOD(CRC32(c.phone), 7) AS part, COUNT(*) AS n FROM wa_line_cust lc $sj wa_contacts c ON (c.phone COLLATE utf8mb4_unicode_ci) = (lc.phone COLLATE utf8mb4_unicode_ci) LEFT JOIN wa_cust s ON s.phone = c.phone LEFT JOIN wa_cfun x7 ON x7.phone = c.phone$J7 WHERE lc.status IN ('active', 'replied') AND $able AND NOT $rest AND NOT $ln GROUP BY 1, 2");
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $k = (string)$r['seg']; $n = (int)$r['n']; $d = (int)$r['part'] + 1; $sum['old'] += $n; $o['ok'] -= $n; $o['days'][$d] -= $n;
                if (isset($o['segs'][$k])) { $o['segs'][$k]['ok'] -= $n; $o['segs'][$k]['parts'][$d] -= $n; }
            }
        } catch (Throwable $e) { $o['old_err'] = mb_substr($e->getMessage(), 0, 120); }
    }
    $sum['round'] = $o['ok']; $o['sum'] = $sum;
    // 🛍 the rest box by order day (who ordered on day D comes out on D + rest days)
    $o['rest'] = [];
    if ($rd > 0) { try {
        $L7 = 'CASE WHEN o7.last_at IS NOT NULL AND (s.last_order IS NULL OR o7.last_at >= s.last_order) THEN o7.last_at ELSE s.last_order END';   // his last order of both books
        foreach ($pdo->query("SELECT SUBSTR($L7, 1, 10) AS d, COUNT(*) AS n FROM (SELECT phone FROM wa_cust WHERE last_order >= " . $dt($rd - 1) . " UNION SELECT phone FROM wa_r7_ord WHERE last_at >= " . $dt($rd - 1) . ") u " . ($src === 'all' ? 'LEFT JOIN' : 'JOIN') . " wa_contacts c ON c.phone = u.phone LEFT JOIN wa_cust s ON s.phone = u.phone LEFT JOIN wa_r7_ord o7 ON o7.phone = u.phone WHERE $able GROUP BY 1 ORDER BY 1")->fetchAll(PDO::FETCH_ASSOC) as $r) $o['rest'][] = [(string)$r['d'], (int)$r['n']];
    } catch (Throwable $e) { $o['rest_err'] = mb_substr($e->getMessage(), 0, 120); } }
    // 🧵 the 7-Day Lineup by the day of his last message
    $o['ln'] = [];
    if ($ld > 0) { try { foreach ($pdo->query("SELECT SUBSTR(c.last_in_at, 1, 10) AS d, COUNT(*) AS n FROM wa_contacts c LEFT JOIN wa_cust s ON s.phone = c.phone$J7 WHERE c.last_in_at >= " . $dt($ld - 1) . " AND $able AND NOT $rest GROUP BY 1 ORDER BY 1 DESC")->fetchAll(PDO::FETCH_ASSOC) as $r) $o['ln'][] = [(string)$r['d'], (int)$r['n']]; } catch (Throwable $e) { } }
    // 🧵 the same people by TYPE x day (the type is the night's sorting, table wa_r7_ln; nobody sorted yet = 'fresh')
    $o['lnt'] = [];
    if ($ld > 0) { try { foreach ($pdo->query("SELECT COALESCE(t.typ, 'fresh') AS typ, SUBSTR(c.last_in_at, 1, 10) AS d, COUNT(*) AS n FROM wa_contacts c LEFT JOIN wa_cust s ON s.phone = c.phone$J7 LEFT JOIN wa_r7_ln t ON (t.phone COLLATE utf8mb4_unicode_ci) = (c.phone COLLATE utf8mb4_unicode_ci) WHERE c.last_in_at >= " . $dt($ld - 1) . " AND $able AND NOT $rest GROUP BY 1, 2")->fetchAll(PDO::FETCH_ASSOC) as $r) $o['lnt'][] = [(string)$r['typ'], (string)$r['d'], (int)$r['n']]; } catch (Throwable $e) { $o['lnt_err'] = mb_substr($e->getMessage(), 0, 120); } }
    // 🆕 NEW CUSTOMERS = the files the team inserted (owner, 3 Dec: "new customers are the ones WE insert, the ones we run ads for"), not everybody we saw for the first time.
    //    One row per inserted file of the last 7 days (tag import_<day>_<time> of wa.contact_import): numbers · free for a campaign · of them never messaged · wrote to us (Lineup) · ordered (rest).
    //    Only files inserted FROM the start moment on (setting wa_r7_new_from, set by itself at the first count = 3 Dec 2026; owner: "now it must show 0, what we import from now on comes here and then
    //    goes to the overall customers"): the files of before are the Round's already. 7 days after its insert a file is only in the Round.
    $o['imp'] = []; $nf = (string)setting_get($pdo, 'wa_r7_new_from', '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $nf)) { $nf = date('Y-m-d H:i:s'); try { setting_set($pdo, 'wa_r7_new_from', $nf); } catch (Throwable $e) { } }
    $o['imp_from'] = $nf;
    try {
        $rg = []; for ($i = -1; $i <= 6; $i++) { $b = 'import_' . strtolower(date('jMy', $d0 - $i * 86400)); $rg[] = "(t.tag >= '{$b}_0000' AND t.tag <= '{$b}_2359')"; }
        foreach ($pdo->query("SELECT t.tag AS b, MIN(t.at) AS at, COUNT(*) AS n, SUM(CASE WHEN $able AND NOT $rest AND NOT $ln THEN 1 ELSE 0 END) AS fr, SUM(CASE WHEN $able AND NOT $rest AND NOT $ln AND COALESCE(x7.out_n, 0) = 0 THEN 1 ELSE 0 END) AS nv, SUM(CASE WHEN $able AND NOT $rest AND $ln THEN 1 ELSE 0 END) AS ln, SUM(CASE WHEN $able AND $rest THEN 1 ELSE 0 END) AS rs FROM wa_ctags t JOIN wa_contacts c ON c.phone = t.phone LEFT JOIN wa_cust s ON s.phone = c.phone LEFT JOIN wa_cfun x7 ON x7.phone = c.phone$J7 WHERE t.src = 'import' AND t.at >= '$nf' AND (" . implode(' OR ', $rg) . ") GROUP BY t.tag ORDER BY 2 DESC, 1 DESC")->fetchAll(PDO::FETCH_ASSOC) as $r)
            $o['imp'][] = ['b' => (string)$r['b'], 'at' => substr((string)$r['at'], 0, 16), 'n' => (int)$r['n'], 'free' => (int)$r['fr'], 'nv' => (int)$r['nv'], 'ln' => (int)$r['ln'], 'rest' => (int)$r['rs']];
    } catch (Throwable $e) { $o['imp_err'] = mb_substr($e->getMessage(), 0, 120); }
    return $o;
}
/** 🖐 2-MODULE MODE (owner, 3 Dec 2026: "only the 7-Day Round and a 5-day utility lineup"): the days of the short lineup (setting wl_max_days of wa_line.php; 0 = off, the long lineup). */
function wr7_short_days(PDO $pdo): int { try { return max(0, min(30, (int)setting_get($pdo, 'wl_max_days', '0'))); } catch (Throwable $e) { return 0; } }
/** What the switch shows: the lineup in numbers now (and what the short lineup already did). Cheap (one grouped query on the status index). */
function wr7_short_info(PDO $pdo): array
{
    $o = ['days' => wr7_short_days($pdo), 'active' => 0, 'replied' => 0, 'keep' => null, 'tot' => null, 'since' => (string)setting_get($pdo, 'wl_max_days_at', '')];
    try { foreach ($pdo->query("SELECT status, COUNT(*) n FROM wa_line_cust WHERE status IN ('active', 'replied') GROUP BY status")->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(string)$r['status']] = (int)$r['n']; } catch (Throwable $e) { }
    try { $q = $pdo->prepare("SELECT COUNT(*) FROM wa_contacts WHERE last_in_at >= ?"); $q->execute([date('Y-m-d H:i:s', time() - 5 * 86400)]); $o['keep'] = (int)$q->fetchColumn(); } catch (Throwable $e) { }   // who wrote in the last 5 days = who the short lineup is for
    $t = json_decode((string)setting_get($pdo, 'wl_short_tot', ''), true); if (is_array($t)) $o['tot'] = $t;
    return $o;
}
/** 🧵 The lineup in a few numbers, for the box beside the Round (owner 3 Dec 2026: "the lineup with it, on the side"). Kept 5 minutes; reads only. */
function wr7_line_info(PDO $pdo, string $biz, int $now): array
{
    $c = json_decode((string)setting_get($pdo, 'wa_r7_line_c', ''), true);
    if (is_array($c) && (int)($c['at'] ?? 0) > $now - 300 && (string)($c['biz'] ?? '') === $biz) return $c;
    $o = ['at' => $now, 'biz' => $biz, 'mode' => '', 'days' => [], 'entered' => null, 'sent' => ['free' => 0, 'utility' => 0, 'marketing' => 0]];
    try { $m = json_decode((string)setting_get($pdo, 'wl_cfg', ''), true); $o['mode'] = is_array($m) ? (string)($m['mode'] ?? '') : ''; } catch (Throwable $e) { }
    $from = date('Y-m-d H:i:s', wr7_day0($biz) + 10 * 3600);   // the sales day starts at 10:00
    try { foreach ($pdo->query("SELECT LEAST(6, GREATEST(1, DATEDIFF(NOW(), anchor_at) + 1)) d, COUNT(*) n FROM wa_line_cust WHERE status = 'active' GROUP BY d")->fetchAll(PDO::FETCH_ASSOC) as $r) $o['days'][(int)$r['d']] = (int)$r['n']; } catch (Throwable $e) { }
    try { $q = $pdo->prepare("SELECT COUNT(*) FROM wa_line_cust WHERE created_at >= ?"); $q->execute([$from]); $o['entered'] = (int)$q->fetchColumn(); } catch (Throwable $e) { }
    try {
        $q = $pdo->prepare("SELECT CASE WHEN p.why LIKE 'free text%' THEN 'free' WHEN p.why LIKE 'utility%' OR UPPER(COALESCE(NULLIF(t.category_now, ''), t.category, '')) = 'UTILITY' THEN 'utility' ELSE 'marketing' END k, COUNT(*) n
            FROM wa_line_plan p LEFT JOIN wa_templates t ON t.id = p.tpl_id WHERE p.status = 'sent' AND p.due_at >= ? AND p.sent_at >= ? GROUP BY k");
        $q->execute([date('Y-m-d H:i:s', wr7_day0($biz) - 70 * 86400), $from]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $o['sent'][(string)$r['k']] = (int)$r['n'];
    } catch (Throwable $e) { }
    try { setting_set($pdo, 'wa_r7_line_c', json_encode($o)); } catch (Throwable $e) { }
    return $o;
}
function wr7_log_add(PDO $pdo, array $row): void
{
    $l = json_decode((string)setting_get($pdo, 'wa_r7_log', ''), true); if (!is_array($l)) $l = [];
    array_unshift($l, $row); setting_set($pdo, 'wa_r7_log', json_encode(array_slice($l, 0, 100), JSON_UNESCAPED_UNICODE));
}
/** One start as the owner chose it -> the campaign. $job: kind (round | new | ln), camp, and segs + part / files / types + days. Used by the Start button and by the timed starts. */
function wr7_job_make(PDO $pdo, array $job, string $biz, int $now): array
{
    $cfg = wr7_cfg($pdo); $cfg['by'] = (int)($job['by'] ?? 0); $cfg['p'] = (string)($job['p'] ?? ''); $cfg['roff'] = (int)($job['roff'] ?? 0); $from = (int)($job['camp'] ?? 0); $kind = (string)($job['kind'] ?? 'round');
    if ($kind === 'new') return wr7_make_new($pdo, (array)($job['files'] ?? []), $from, $cfg, $biz, $now);
    if ($kind === 'ln') return wr7_make_ln($pdo, (array)($job['types'] ?? []), (array)($job['days'] ?? []), $from, $cfg, $biz, $now, (string)($job['step'] ?? ''));
    return wr7_make($pdo, (array)($job['segs'] ?? []), $from, $cfg, $biz, (int)($job['part'] ?? 0), $now);
}
/** ⏰ TIMED STARTS (owner, 3 Dec 2026: "put a timing in every section: which section starts at what time"). The owner picks a start time beside a part / type / file; the start is
 *  kept in the setting wa_r7_plan and the minute job makes the campaign WHEN THE TIME COMES - so the people are the ones of that moment (who ordered or wrote meanwhile is left out,
 *  the Lineup's types are the night's fresh sorting). Never started twice: an entry is marked 'making' before the campaign is made and is removed after; one that was cut off
 *  is reported and NOT tried again. Not started: more than 6 hours late, already sent in that sales day (unless he said "again"), or campaigns are held for the server load and he
 *  was not asked about it when he planned. */
function wr7_plan(PDO $pdo): array
{
    $p = json_decode((string)setting_get($pdo, 'wa_r7_plan', ''), true); return is_array($p) ? array_values(array_filter($p, 'is_array')) : [];
}
function wr7_plan_save(PDO $pdo, array $plan): void
{
    $plan = array_values($plan); usort($plan, function ($a, $b) { return (int)($a['at'] ?? 0) <=> (int)($b['at'] ?? 0); });
    $next = 0; foreach ($plan as $e) { $t = (string)($e['st'] ?? '') === 'wait' ? (int)$e['at'] : ((string)($e['st'] ?? '') === 'making' ? (int)($e['t'] ?? $e['at']) + 900 : 0); if ($t > 0 && ($next === 0 || $t < $next)) $next = $t; }   // a cut-off one is looked at again after 15 minutes (reported, not made again)
    setting_set($pdo, 'wa_r7_plan', json_encode($plan, JSON_UNESCAPED_UNICODE)); setting_set($pdo, 'wa_r7_plan_next', (string)$next);
}
function wr7_plan_drop(PDO $pdo, string $id): void
{
    wr7_plan_save($pdo, array_filter(wr7_plan($pdo), function ($e) use ($id) { return (string)($e['id'] ?? '') !== $id; }));
}
function wr7_plan_run(PDO $pdo, int $now, int $maxSec = 40): array
{
    $o = []; $t0 = microtime(true);
    foreach (wr7_plan($pdo) as $e) {
        $id = (string)($e['id'] ?? ''); $st = (string)($e['st'] ?? ''); $at = (int)($e['at'] ?? 0); $r = null; if ($id === '') continue;
        $biz = wr7_bizdate($pdo, $now); $keys = array_values(array_map('strval', (array)($e['keys'] ?? []))); $part = (int)($e['part'] ?? 0);
        if ($st === 'making') { if ((int)($e['t'] ?? 0) > $now - 900) continue; $r = ['st' => 'error', 'note' => 'it was cut off while the campaign was being made - look at Campaigns before you start it again']; }
        elseif ($st !== 'wait' || $at > $now) continue;
        elseif (microtime(true) - $t0 > $maxSec) break;
        elseif ($at < $now - 6 * 3600) $r = ['st' => 'missed', 'note' => 'its time passed more than 6 hours ago - not started'];
        elseif (($held = wr7_held($pdo)) !== '' && empty($e['force'])) $r = ['st' => 'held', 'note' => $held . ' Not started by itself - start it with the button.'];
        else {
            if (empty($e['again'])) { $log = json_decode((string)setting_get($pdo, 'wa_r7_log', ''), true); foreach (is_array($log) ? $log : [] as $x) if ((string)($x['d'] ?? '') === $biz && (int)($x['part'] ?? 0) === $part && (string)($x['st'] ?? '') === 'done' && array_intersect(array_map('strval', (array)($x['segs'] ?? [])), $keys)) { $r = ['st' => 'skipped', 'note' => 'already sent in this sales day - not sent twice']; break; } }
            if ($r === null) {
                if (function_exists('wa_lock') && !wa_lock($pdo, 'r7make', 300)) break;   // another campaign of the page is being made: the next minute
                $plan = wr7_plan($pdo); foreach ($plan as $i => $x) if ((string)($x['id'] ?? '') === $id) { $plan[$i]['st'] = 'making'; $plan[$i]['t'] = $now; } wr7_plan_save($pdo, $plan);
                try { $r = wr7_job_make($pdo, $e, $biz, $now); } catch (Throwable $ex) { $r = ['st' => 'error', 'note' => mb_substr($ex->getMessage(), 0, 160)]; }
                setting_set($pdo, 'wa_lock_r7make', '0');
            }
        }
        wr7_log_add($pdo, ['d' => $biz, 'segs' => $keys, 'part' => $part, 'at' => date('H:i', $now), 'by' => (int)($e['by'] ?? 0), 'timed' => date('j M H:i', $at)] + $r);
        wr7_plan_drop($pdo, $id); $o[] = [$id, (string)$r['st']];
    }
    return $o;
}
/** Makes and starts ONE campaign: a copy of the owner's campaign #$from for "these parts x this day of the week". Returns ['st' => done | empty | error, 'cid', 'n', 'note']. */
function wr7_make(PDO $pdo, array $keys, int $from, array $cfg, string $bizdate, int $part, int $now): array
{
    $S = wr7_segs(); $keys = array_values(array_unique(array_map('strval', $keys))); if (!$keys) return ['st' => 'error', 'note' => 'no part chosen'];
    foreach ($keys as $k) if (!isset($S[$k])) return ['st' => 'error', 'note' => 'unknown part ' . $k];
    if ($part < 1 || $part > 7) return ['st' => 'error', 'note' => 'unknown day'];
    $dn = ['', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'][$part];
    $name = mb_substr('🔄 ' . (count($keys) === 1 ? $S[$keys[0]][0] : count($keys) . ' parts (' . $S[$keys[0]][0] . ' …)'), 0, 62) . ' · ' . $dn . ' ' . date('j M', (int)strtotime($bizdate));
    return wr7_make_f($pdo, ['r7seg' => implode(',', $keys), 'r7day' => $part, 'r7date' => $bizdate], ['segs' => $keys, 'part' => $part], $name, $from, $cfg, $now);
}
/** 🆕 The same for NEW customers: the people we first saw on these days ('Y-m-d', at most the last 7). */
function wr7_make_new(PDO $pdo, array $files, int $from, array $cfg, string $bizdate, int $now): array
{
    $files = array_values(array_unique(array_filter(array_map('strval', $files), function ($b) { return preg_match('/^import_[a-z0-9]{4,10}_[0-9]{4}$/', $b) === 1; }))); sort($files);
    if (!$files) return ['st' => 'error', 'note' => 'no file chosen']; if (count($files) > 30) return ['st' => 'error', 'note' => 'at most 30 files in one campaign'];
    $name = '🔄 New customers · ' . (count($files) === 1 ? 'file ' . substr($files[0], 7) : count($files) . ' files (' . substr($files[0], 7) . ' …)');
    return wr7_make_f($pdo, ['gtags' => $files, 'r7date' => $bizdate], ['imp' => $files, 'part' => 0], $name, $from, $cfg, $now);
}
/** 🧵 The same for the 7-Day LINEUP: the writers of these types ($types, keys of wr7_ln_types) whose last message was $days days ago ([] = all the lineup's days). */
function wr7_make_ln(PDO $pdo, array $types, array $days, int $from, array $cfg, string $bizdate, int $now, string $step = ''): array
{
    $T = wr7_ln_types(); $ld = max(1, wr7_ln_days($pdo)); $types = array_values(array_unique(array_map('strval', $types))); if (!$types) return ['st' => 'error', 'note' => 'no type chosen'];
    if ($step !== '' && (count($types) !== 1 || !preg_match('/^(0|-?[0-9]{1,9}(>-?[0-9]{1,9}){0,8})$/', $step))) return ['st' => 'error', 'note' => 'unknown step of the ladder'];   // 🪜 one step = one type
    foreach ($types as $k) if (!isset($T[$k])) return ['st' => 'error', 'note' => 'unknown type ' . $k];
    $days = array_values(array_unique(array_map('intval', $days))); sort($days); foreach ($days as $d) if ($d < 0 || $d >= $ld) return ['st' => 'error', 'note' => 'unknown day'];
    $dt = !$days ? 'all ' . $ld . ' days' : (count($days) === 1 ? ($days[0] === 0 ? 'today' : ($days[0] === 1 ? 'yesterday' : $days[0] . ' days ago')) : count($days) . ' days');
    $name = mb_substr('🔄 Lineup · ' . (count($types) === 1 ? $T[$types[0]] : count($types) . ' types (' . $T[$types[0]] . ' …)'), 0, 56) . ' · ' . $dt . ($step !== '' ? ' · 🪜 step ' . ($step === '0' ? 1 : substr_count($step, '>') + 2) : '');
    $f = ['r7ln' => implode(',', $types), 'r7lndays' => $ld, 'r7date' => $bizdate]; if ($days) $f['r7lnd'] = implode(',', $days);
    return wr7_make_f($pdo, $f, ['ln' => 1, 'types' => $types, 'days' => $days, 'part' => 0] + ($step !== '' ? ['lstep' => $step] : []), $name, $from, $cfg, $now);
}
/** The making itself: a copy of the owner's campaign #$from for the people of filter $f, with the rules of the page on top (nobody who ordered in the last 15 days;
 *  nobody who wrote in the last 7 days - he is the Lineup's - unless the campaign is FOR the Lineup; nobody of the automatic lineup while the tick is on). */
function wr7_make_f(PDO $pdo, array $f, array $meta, string $name, int $from, array $cfg, int $now): array
{
    if ($from < 0) { $p = wr7_tpl_proto($pdo, -$from, (int)($cfg['by'] ?? 0)); if (!$p) return ['st' => 'error', 'from' => $from, 'note' => 'pre-made message #' . -$from . ' was not found']; $meta['tpl'] = -$from; }
    else { $q = $pdo->prepare("SELECT * FROM wa_campaigns WHERE id = ?"); $q->execute([$from]); $p = $q->fetch(PDO::FETCH_ASSOC); }
    if (!$p) return ['st' => 'error', 'from' => $from, 'note' => 'campaign #' . $from . ' was not found'];
    $t = wa_camp_tpl($pdo, (int)$p['tpl_id'], true, (int)$p['media_lib_id']);
    if (!$t) return ['st' => 'error', 'from' => $from, 'note' => ($from < 0 ? 'the pre-made message “' . (string)($p['tpl_name'] ?? '') . '”' : 'the message of campaign #' . $from) . ' cannot be sent now (not approved, or its photo is missing)'];
    /* 🎁 owner 4 Dec 2026: "when I send a UTILITY message, let me choose an offer message with it: whoever answers the utility gets that offer on the spot" - kept on the campaign (audience r7.roff), read by wr7_reply_body */
    if ((int)($cfg['roff'] ?? 0) !== 0 && strtoupper((string)($t['category'] ?? '')) === 'UTILITY') $meta['roff'] = (int)$cfg['roff'];
    $pl = trim((string)($cfg['p'] ?? ''));   // the owner's line for {{2}} (the price line of an ln_px_ message): {{1}} stays his first name
    if ($from < 0 && $pl !== '' && (int)$t['nvars'] >= 2) { $vs = wa_camp_vars_norm(json_decode((string)$p['vars'], true) ?: [], (int)$t['nvars']); $vs[1] = $pl === '@price' ? ['src' => 'next_price', 'val' => '', 'slot' => ''] : ['src' => 'fixed', 'val' => $pl, 'slot' => '']; $p['vars'] = json_encode($vs, JSON_UNESCAPED_UNICODE); $meta['p'] = $pl; }
    if ($from < 0 && wa_camp_vars_check($pdo, wa_camp_vars_norm(json_decode((string)$p['vars'], true) ?: [], (int)$t['nvars'])) !== '') return ['st' => 'error', 'from' => $from, 'note' => 'the pre-made message “' . (string)($p['tpl_name'] ?? '') . '” has ' . (int)$t['nvars'] . ' fill-ins: make one campaign with it on the Campaigns page first (its fill-ins are used from then on)'];
    $aud = json_decode((string)$p['audience'], true); if (!is_array($aud)) $aud = [];
    foreach (['f', 'cf', 'paste', 'plus_paste', 'paste_n', 'smart', 'got_tpl', 'got_cid'] as $x) unset($aud[$x]);
    try { wr7_ord_sync($pdo, 60); } catch (Throwable $e) { wr7_ord_tables($pdo); }   // the orders of the last minutes too: who ordered an hour ago must not get this campaign
    $rd = wr7_rest_days($pdo); if ($rd > 0) $f['r7rest'] = $rd;
    if (empty($meta['ln'])) {
        $ld = wr7_ln_days($pdo); if ($ld > 0) $f['r7lnout'] = $ld;
        if (!empty($cfg['skip_lineup'])) { $f['exclude_lineup'] = 1; $md7 = wr7_short_days($pdo); if ($md7 > 0) $f['r7quiet'] = $md7; }   // 2-module mode: also nobody who wrote to us in the last N days (he is in the short lineup)
    }
    $aud['src'] = $cfg['src']; $aud['f'] = $f; $aud['r7'] = $meta + ['from' => $from];
    // 🧵 the Lineup IS for the people who wrote lately, one message a day by its plan: the campaign rules "chatting with us in the last 3 days" and "got a campaign message in the
    //    last 3 days" left out everybody of yesterday / 2 days ago and let a customer get a message only every third day. Instead: one campaign message per sales day (below).
    if (!empty($meta['ln'])) { $aud['skip_talking'] = 0; $aud['gap_days'] = 0; }
    $nowS = date('Y-m-d H:i:s', $now);
    $pdo->prepare("INSERT INTO wa_campaigns (name, tpl_id, audience, vars, rate, win_end, start_at, freq_days, switch_after, media_lib_id, media_folder, push, retry, own_hour, def_hour, extra, status, created_by, created_at) VALUES (?, ?, ?, ?, ?, NULL, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'draft', ?, ?)")
        ->execute([mb_substr($name, 0, 80), (int)$p['tpl_id'], json_encode($aud, JSON_UNESCAPED_UNICODE), (string)$p['vars'], (int)$p['rate'], (int)$p['freq_days'], (int)$p['switch_after'], (int)$p['media_lib_id'], (string)$p['media_folder'], (string)$p['push'], (int)$p['retry'], (int)$p['own_hour'], (int)$p['def_hour'], (string)$p['extra'], (int)$p['created_by'], $nowS]);
    $cid = (int)$pdo->lastInsertId();
    try {
        $a2 = $aud; $a2['got_tpl'] = (int)$p['tpl_id']; $a2['got_cid'] = $cid; $a2['held_list'] = (string)setting_get($pdo, 'wr7_held_util', '1') !== '0';   // 🛟 owner 4 Dec 2026: the Round too - who Meta holds for marketing gets a utility message instead (61,556 of Friday's 1,26,801 got nothing)
        [$send, $st] = wa_camp_audience($pdo, $a2, (int)$p['freq_days']); $held = (array)($st['held_list'] ?? []); unset($st['held_list']);   // 🛟 who Meta holds for marketing: a utility message instead (below)
        if (empty($meta['ln']) && $held) $held = wr7_held_keep($held, wr7_got_today($pdo, (string)($f['r7date'] ?? ''), $now), null, '');   // a Round part: not who already got a campaign message in this sales day
        if (!empty($meta['ln']) && ($send || $held)) { $g0 = wr7_got_today($pdo, (string)($f['r7date'] ?? ''), $now); if ($g0) { $k0 = []; foreach ($send as $r0) { if (isset($g0[(string)$r0['phone']])) { $st['today'] = ($st['today'] ?? 0) + 1; continue; } $k0[] = $r0; } $send = $k0; $held = wr7_held_keep($held, $g0, null, ''); } }
        // 🪜 a step of the ladder: only who is on exactly that step now (what this page's Lineup campaigns of his type sent him in his stay) and got nothing in this sales day
        if (!empty($meta['ln']) && isset($meta['lstep']) && ($send || $held)) { $lm = wr7_lad_map($pdo, (string)($f['r7date'] ?? ''), $now, (array)($meta['types'] ?? []))['ph']; $k0 = [];
            foreach ($send as $r0) { $x0 = $lm[(string)$r0['phone']] ?? null; if ($x0 && !$x0['today'] && $x0['k'] === (string)$meta['lstep']) $k0[] = $r0; else $st['step'] = ($st['step'] ?? 0) + 1; } $send = $k0; $held = wr7_held_keep($held, [], $lm, (string)$meta['lstep']); }
        if (!$send && $held) {   // 🛟 everybody of them is held by Meta for marketing: nothing goes as marketing, each of them gets a utility message instead
            $nh = wr7_held_put($pdo, $cid, $held); wr7_held_mark($pdo, $cid);
            $pdo->prepare("UPDATE wa_campaigns SET status = 'done', started_at = ?, finished_at = ?, note = ? WHERE id = ?")->execute([$nowS, $nowS, '7-Day Round: all ' . $nh . ' are held by Meta for marketing - each gets a utility message instead', $cid]);
            if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, '#' . $cid . ' ' . $name . ': all ' . $nh . ' held by Meta for marketing - handed to the utility rescue');
            return ['st' => 'done', 'from' => $from, 'cid' => $cid, 'n' => 0, 'held' => $nh, 'matched' => (int)($st['matched'] ?? 0), 'note' => $nh . ' held by Meta for marketing get a utility message instead'];
        }
        if (!$send) {
            $pdo->prepare("UPDATE wa_campaigns SET status = 'cancelled', finished_at = ?, note = ? WHERE id = ?")->execute([$nowS, '7-Day Round: nobody left to message', $cid]);
            return ['st' => 'empty', 'from' => $from, 'cid' => $cid, 'n' => 0, 'matched' => (int)($st['matched'] ?? 0), 'note' => (int)($st['matched'] ?? 0) > 0 ? 'everybody of them already got this message, or is left out by the campaign\'s own rules - choose another campaign' : 'nobody is in it on this day'];
        }
        $own = (int)$p['own_hour'] === 1;
        $ins = $pdo->prepare("INSERT INTO wa_camp_items (camp_id, phone, name, send_at) VALUES (?, ?, ?, ?)");
        foreach (array_chunk($send, 300) as $ch) {
            $hrs = $own ? wa_camp_user_hours($pdo, array_column($ch, 'phone')) : []; $pdo->beginTransaction();
            try { foreach ($ch as $r) $ins->execute([$cid, $r['phone'], mb_substr((string)$r['name'], 0, 120), $own ? date('Y-m-d H:i:s', wa_camp_send_at($pdo, $now, (int)($hrs[$r['phone']] ?? $p['def_hour']), (string)$r['phone'])) : null]); $pdo->commit(); }
            catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        }
        $pdo->prepare("UPDATE wa_campaigns SET status = 'running', started_at = ?, note = '' WHERE id = ?")->execute([$nowS, $cid]);
        $nh = 0; try { $nh = $held ? wr7_held_put($pdo, $cid, $held) : 0; wr7_held_mark($pdo, $cid); } catch (Throwable $e) { }   // 🛟 the Meta-held ones: a utility message instead (the rescue sends it)
        if (!empty($meta['ln'])) { try { setting_set($pdo, 'wa_r7_lad_c', ''); } catch (Throwable $e) { } }   // 🪜 the ladder shows the new step at once
    } catch (Throwable $e) {   // half made: stopped, nothing of it is sent
        try { $pdo->prepare("DELETE FROM wa_camp_items WHERE camp_id = ? AND status = 'queued'")->execute([$cid]); $pdo->prepare("UPDATE wa_campaigns SET status = 'cancelled', finished_at = ?, note = ? WHERE id = ? AND status = 'draft'")->execute([$nowS, '7-Day Round: could not be made', $cid]); } catch (Throwable $e2) { }
        return ['st' => 'error', 'from' => $from, 'cid' => $cid, 'note' => mb_substr($e->getMessage(), 0, 160)];
    }
    if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, '#' . $cid . ' ' . $name . ' started from the 7-Day Round for ' . count($send) . ' customers (' . ($from < 0 ? 'pre-made message “' . (string)($p['tpl_name'] ?? '') . '”' . (!empty($p['base']) ? ', settings of campaign #' . (int)$p['base'] : '') : 'copy of #' . $from) . ')' . ($nh > 0 ? '; ' . $nh . ' held by Meta for marketing get a utility message instead' : '') . '.');
    return ['st' => 'done', 'from' => $from, 'cid' => $cid, 'n' => count($send), 'matched' => (int)($st['matched'] ?? 0)] + ($nh > 0 ? ['held' => $nh] : []) + (isset($meta['p']) ? ['p' => (string)$meta['p']] : []);
}
/** 🛟 owner 4 Dec 2026 ("whoever does not get the marketing message gets a similar one, then utility - that is our rule"): the people a Lineup campaign leaves out ONLY because Meta holds marketing
 *  to them (131049 held, 131050 stopped marketing, 130472 Meta's test) go into the campaign as 'skipped' rows marked "To utility:" (wa_held_util_err). The utility rescue (wa_arescue.php) sends each of them
 *  a utility message instead, at its own hourly speed, once a customer a day, never to who opted out or wrote since. Setting wr7_held_util = 0 switches it off. Returns how many rows were added. */
function wr7_held_put(PDO $pdo, int $cid, array $held): int
{
    if (!$held || $cid <= 0) return 0; $n = 0; $have = [];
    $q = $pdo->prepare("SELECT phone FROM wa_camp_items WHERE camp_id = ?"); $q->execute([$cid]); foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $ph) $have[(string)$ph] = 1;
    $ins = $pdo->prepare("INSERT INTO wa_camp_items (camp_id, phone, name, status, err, err_code) VALUES (?, ?, ?, 'skipped', ?, ?)");
    foreach (array_chunk(array_values($held), 300) as $ch) {
        $pdo->beginTransaction();
        try { foreach ($ch as $r) { $ph = (string)($r['phone'] ?? ''); if ($ph === '' || isset($have[$ph])) continue; $have[$ph] = 1; $ins->execute([$cid, $ph, mb_substr((string)($r['name'] ?? ''), 0, 120), wa_held_util_err((int)($r['code'] ?? 0)), (int)($r['code'] ?? 0)]); $n++; } $pdo->commit(); }
        catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }
    return $n;
}
/** 🛟 The held people who still qualify: not in $got (a campaign message in this sales day), and on exactly the ladder step $step when a ladder map $lm is given. */
function wr7_held_keep(array $held, array $got, ?array $lm, string $step): array
{
    $o = []; foreach ($held as $r) { $ph = (string)($r['phone'] ?? ''); if (isset($got[$ph])) continue; if ($lm !== null) { $x0 = $lm[$ph] ?? null; if (!$x0 || !empty($x0['today']) || (string)$x0['k'] !== $step) continue; } $o[] = $r; }
    return $o;
}
/** 🛟 A Lineup campaign whose Meta-held people were handed over (so the catch-up below leaves it alone). */
function wr7_held_mark(PDO $pdo, int $cid): void
{
    $d = json_decode((string)setting_get($pdo, 'wr7_held_done', ''), true); $d = is_array($d) ? array_map('intval', $d) : [];
    if (!in_array($cid, $d, true)) { $d[] = $cid; setting_set($pdo, 'wr7_held_done', json_encode(array_slice($d, -400))); }
}
/** 🛟 Catch-up (from the campaign tick, once in 3 minutes): the Lineup campaigns of the last 12 hours that were made before the utility rule hand their Meta-held people over now,
 *  with the same rules as at the making (the same message before, opted out, a campaign message in this sales day, the ladder step). At most $maxSec seconds a time; each campaign once. */
function wr7_held_fill(PDO $pdo, int $now, int $maxSec = 15): array
{
    $o = ['c' => 0, 'n' => 0];
    try {
        if ((string)setting_get($pdo, 'wr7_held_util', '1') === '0' || (int)setting_get($pdo, 'wr7_held_fill_at', '0') > $now - 180) return $o;
        if (function_exists('wa_lock') && !wa_lock($pdo, 'r7heldfill', 300)) return $o;
        setting_set($pdo, 'wr7_held_fill_at', (string)$now);
        $done = json_decode((string)setting_get($pdo, 'wr7_held_done', ''), true); $dn = is_array($done) ? array_flip(array_map('intval', $done)) : [];
        $q = $pdo->prepare("SELECT id, tpl_id, audience FROM wa_campaigns WHERE name LIKE ? AND created_at >= ? AND status IN ('running', 'done', 'paused') ORDER BY id"); $q->execute(['🔄 %', date('Y-m-d H:i:s', $now - 12 * 3600)]);   // the Lineup's and the Round's campaigns (owner 4 Dec 2026: the Round's Meta-held people get a utility message too)
        $t0 = microtime(true); $gotBy = []; $ladBy = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $cid = (int)$c['id']; if (isset($dn[$cid])) continue; if (microtime(true) - $t0 > $maxSec) break;
            $aud = json_decode((string)$c['audience'], true); $m = is_array($aud) && is_array($aud['r7'] ?? null) ? $aud['r7'] : [];
            if (!$m || empty($aud['f'])) { wr7_held_mark($pdo, $cid); $dn[$cid] = 1; continue; }
            $a2 = $aud; $a2['got_tpl'] = (int)$c['tpl_id']; $a2['got_cid'] = $cid; $a2['held_list'] = true;
            [, $st] = wa_camp_audience($pdo, $a2, 0); $held = (array)($st['held_list'] ?? []);
            $biz = (string)($aud['f']['r7date'] ?? '');
            if ($held) { if (!isset($gotBy[$biz])) $gotBy[$biz] = wr7_got_today($pdo, $biz, $now); $held = wr7_held_keep($held, $gotBy[$biz], null, ''); }
            if ($held && isset($m['lstep'])) { $lk = $biz . '|' . implode(',', (array)($m['types'] ?? [])); if (!isset($ladBy[$lk])) $ladBy[$lk] = wr7_lad_map($pdo, $biz, $now, (array)($m['types'] ?? []))['ph']; $held = wr7_held_keep($held, [], $ladBy[$lk], (string)$m['lstep']); }
            $nh = $held ? wr7_held_put($pdo, $cid, $held) : 0; wr7_held_mark($pdo, $cid); $dn[$cid] = 1; $o['c']++; $o['n'] += $nh;
            if ($nh > 0 && function_exists('wa_log')) wa_log($pdo, 'campaign', true, '#' . $cid . ' Lineup: ' . $nh . ' people held by Meta for marketing get a utility message instead (catch-up)');
        }
        if (function_exists('wa_lock')) setting_set($pdo, 'wa_lock_r7heldfill', '0');
    } catch (Throwable $e) { $o['err'] = mb_substr($e->getMessage(), 0, 160); }
    return $o;
}
/** 🧵 Who already got a campaign message in THIS sales day (from its start, 10 AM), or waits in a campaign made since then: phone => 1. A Lineup campaign leaves them out,
 *  so nobody gets two of our campaign messages in one day (two cells, the Round and the Lineup, a campaign of the Campaigns page). */
function wr7_got_today(PDO $pdo, string $biz, int $now): array
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $biz)) $biz = wr7_bizdate($pdo, $now);
    $hm = '10:00'; if (function_exists('day_start_for')) { try { $x = (string)day_start_for($pdo, $biz); if (preg_match('/^\d{2}:\d{2}$/', $x)) $hm = $x; } catch (Throwable $e) { } }
    $since = date('Y-m-d H:i:s', min($now, (int)strtotime($biz . ' ' . $hm . ':00'))); $o = [];
    try { $q = $pdo->prepare("SELECT DISTINCT phone FROM wa_messages WHERE dir = 'out' AND mtype = 'template' AND who = 'campaign' AND status <> 'failed' AND ts >= ?"); $q->execute([$since]); foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $ph) $o[(string)$ph] = 1; } catch (Throwable $e) { }
    try { $q = $pdo->prepare("SELECT DISTINCT i.phone FROM wa_camp_items i JOIN wa_campaigns c ON c.id = i.camp_id WHERE c.created_at >= ? AND i.status = 'queued' AND c.status IN ('running', 'scheduled', 'paused')"); $q->execute([$since]); foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $ph) $o[(string)$ph] = 1; } catch (Throwable $e) { }
    return $o;
}
/** 🪜 wa_r7_ln keeps since (the start of his current stay in the 7-Day Lineup) and li (his last message at the sorting). true = the columns are there (added once). */
function wr7_ln_cols(PDO $pdo): bool
{
    static $ok = false; if ($ok) return true;
    try {
        $my = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $cols = $my ? $pdo->query("SHOW COLUMNS FROM wa_r7_ln")->fetchAll(PDO::FETCH_COLUMN) : array_column($pdo->query("PRAGMA table_info(wa_r7_ln)")->fetchAll(PDO::FETCH_ASSOC), 'name');
        if (!in_array('since', $cols, true)) $pdo->exec("ALTER TABLE wa_r7_ln ADD COLUMN since DATETIME NULL");
        if (!in_array('li', $cols, true)) $pdo->exec("ALTER TABLE wa_r7_ln ADD COLUMN li DATETIME NULL");
        return $ok = true;
    } catch (Throwable $e) { return false; }
}
/** 🪜 THE LADDER of the 7-Day Lineup (owner, 3 Dec 2026: "who asked for 20 ml got the 20 ml offer; the next day show me apart who already got it and who did not, so I send
 *  him something else - excitement - and on the third day a heavy offer; steps inside every type, so I can justify to everybody what went to whom").
 *  Per writer of the Lineup: what this page's Lineup campaigns sent him, in order - only campaigns made for his CURRENT type (owner: his type changes = a new ladder), only in his
 *  current stay in the Lineup (wa_r7_ln.since; owner: he writes again inside the 7 days = the ladder goes on). A message counts when it reached him: sent and not failed, or
 *  failed and re-sent as utility by the rescue (wa_arsc ok = 1, owner: "a failed one - rescue it as utility"); else he stays on his step. Who got a message of ours in this sales
 *  day, or waits in a campaign, is "today" (he moves up tomorrow). k = the picker values of what he got, in order, joined by '>' ('0' = nothing from this page yet), u = how many
 *  of them went as the utility rescue, d = the day of his last message (0 = today). $types = only these types (null = all). Reads only. */
function wr7_lad_map(PDO $pdo, string $biz, int $now, ?array $types = null): array
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $biz)) $biz = wr7_bizdate($pdo, $now);
    $ld = max(1, wr7_ln_days($pdo)); $z = wr7_day0($biz); $lo = date('Y-m-d H:i:s', $z - ($ld - 1) * 86400); $rd = wr7_rest_days($pdo); $rc = date('Y-m-d H:i:s', $z - max(0, $rd - 1) * 86400);
    $hm = '10:00'; if (function_exists('day_start_for')) { try { $x = (string)day_start_for($pdo, $biz); if (preg_match('/^\d{2}:\d{2}$/', $x)) $hm = $x; } catch (Throwable $e) { } }
    $bs = date('Y-m-d H:i:s', min($now, (int)strtotime($biz . ' ' . $hm . ':00')));
    $sc = wr7_ln_cols($pdo); $args = [$lo]; $w = '';
    if ($types !== null) { $types = array_values(array_filter(array_map('strval', $types), function ($t) { return preg_match('/^[a-z0-9]{2,10}$/', $t) === 1; })); if (!$types) return ['ph' => [], 'names' => []]; $w = ' AND l.typ IN (' . implode(',', array_fill(0, count($types), '?')) . ')'; $args = array_merge($args, $types); }
    $rest = ''; if ($rd > 0) { wr7_ord_tables($pdo); $rest = " AND (s.last_order IS NULL OR s.last_order < '$rc') AND NOT EXISTS (SELECT 1 FROM wa_r7_ord o7 WHERE o7.phone = c.phone AND o7.last_at >= '$rc')"; }
    $q = $pdo->prepare("SELECT l.phone, l.typ, c.last_in_at, " . ($sc ? 'l.since' : 'NULL') . " AS since FROM wa_r7_ln l JOIN wa_contacts c ON (c.phone COLLATE utf8mb4_unicode_ci) = (l.phone COLLATE utf8mb4_unicode_ci) LEFT JOIN wa_cust s ON s.phone = c.phone WHERE c.last_in_at >= ? AND COALESCE(c.optout, 0) = 0 AND COALESCE(c.camp_optout, 0) = 0" . $w . $rest);
    $q->execute($args); $P = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) { $li = (int)strtotime((string)$r['last_in_at']); $P[(string)$r['phone']] = ['t' => (string)$r['typ'], 'd' => $li >= $z ? 0 : (int)floor(($z - $li - 1) / 86400) + 1, 's' => (string)($r['since'] ?? ''), 'g' => [], 'today' => false]; }
    $C = [];
    $cq = $pdo->prepare("SELECT id, audience FROM wa_campaigns WHERE name LIKE ? AND created_at >= ? AND status <> 'cancelled'"); $cq->execute(['🔄 Lineup%', date('Y-m-d H:i:s', $now - 21 * 86400)]);
    foreach ($cq->fetchAll(PDO::FETCH_ASSOC) as $r) { $a = json_decode((string)$r['audience'], true); $m = is_array($a) && is_array($a['r7'] ?? null) ? $a['r7'] : []; $ts = array_map('strval', (array)($m['types'] ?? [])); if (!$ts || !isset($m['from'])) continue; $C[(int)$r['id']] = ['t' => array_flip($ts), 'f' => (int)$m['from']]; }
    $used = [];
    foreach (array_chunk(array_keys($C), 200) as $ids) {
        $in = implode(',', array_map('intval', $ids)); $res = [];
        try { foreach ($pdo->query("SELECT x.item_id, x.at FROM wa_arsc x JOIN wa_camp_items i ON i.id = x.item_id WHERE i.camp_id IN ($in) AND x.ok = 1")->fetchAll(PDO::FETCH_NUM) as $x9) $res[(int)$x9[0]] = (string)$x9[1]; } catch (Throwable $e) { }
        foreach ($pdo->query("SELECT id, phone, camp_id, status, COALESCE(last_status, '') AS ls, sent_at FROM wa_camp_items WHERE camp_id IN ($in)")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ph = (string)$r['phone']; if (!isset($P[$ph])) continue; $c = $C[(int)$r['camp_id']]; if (!isset($c['t'][$P[$ph]['t']])) continue;   // a campaign for another type of his: not his ladder now
            $st = (string)$r['status']; $at = (string)($r['sent_at'] ?? ''); if ($at === '' && isset($res[(int)$r['id']])) $at = $res[(int)$r['id']];   // 🛟 a Meta-held person reached by the utility rescue: his step counts at the rescue's time
            if (in_array($st, ['queued', 'sending', 'retry'], true)) { $P[$ph]['today'] = true; continue; }   // waits in a campaign: he gets it soon
            $u = isset($res[(int)$r['id']]); if (!(($st === 'sent' && (string)$r['ls'] !== 'failed') || $u) || $at === '') continue;   // it did not reach him: he stays on his step
            if ($at >= $bs) $P[$ph]['today'] = true;
            if ($P[$ph]['s'] !== '' && $at < $P[$ph]['s']) continue;   // before his current stay in the Lineup
            $P[$ph]['g'][] = [$at, $c['f'], $u ? 1 : 0]; $used[$c['f']] = 1;
        }
    }
    $o = [];
    foreach ($P as $ph => $x) { usort($x['g'], function ($a, $b) { return strcmp($a[0], $b[0]); }); $g = array_slice($x['g'], 0, 9);
        $o[$ph] = ['t' => $x['t'], 'd' => $x['d'], 'k' => $g ? implode('>', array_column($g, 1)) : '0', 'u' => array_sum(array_column($g, 2)), 'today' => $x['today']]; }
    $nm = []; foreach (array_keys($used) as $f) $nm[$f] = (string)(wr7_src_name($pdo, (int)$f) ?? ($f < 0 ? 'message #' . -$f : 'campaign #' . $f));
    return ['ph' => $o, 'names' => $nm];
}
/** 🪜 A step in words: "nothing from this page yet" / "2 got: 📢 20ml offer → 📢 excitement". */
function wr7_lad_label(PDO $pdo, string $k): string
{
    if ($k === '0') return 'nothing from this page yet';
    $n = []; foreach (explode('>', $k) as $f) $n[] = (string)(wr7_src_name($pdo, (int)$f) ?? '#' . $f);
    return count($n) . ' got: ' . implode(' → ', $n);
}
/** 🪜 The ladder for the page: per type its steps [k, n, d = per day of his last message, u = of them reached by the utility rescue, names] and "today" (got / waits for a
 *  message in this sales day). Kept 10 minutes (wa_r7_lad_c); a start from the page drops it. */
function wr7_lad_info(PDO $pdo, string $biz, int $now): array
{
    $c = json_decode((string)setting_get($pdo, 'wa_r7_lad_c', ''), true);
    if (is_array($c) && (string)($c['biz'] ?? '') === $biz && (int)($c['at'] ?? 0) > $now - 600) return $c;
    $o = ['at' => $now, 'biz' => $biz, 'types' => []];
    try {
        $m = wr7_lad_map($pdo, $biz, $now); $T = [];
        foreach ($m['ph'] as $x) {
            $t = $x['t']; if (!isset($T[$t])) $T[$t] = ['steps' => [], 'today' => ['n' => 0, 'd' => []]];
            if ($x['today']) { $T[$t]['today']['n']++; $T[$t]['today']['d'][$x['d']] = ($T[$t]['today']['d'][$x['d']] ?? 0) + 1; continue; }
            $k = $x['k']; if (!isset($T[$t]['steps'][$k])) $T[$t]['steps'][$k] = ['k' => $k, 'n' => 0, 'u' => 0, 'd' => []];
            $T[$t]['steps'][$k]['n']++; $T[$t]['steps'][$k]['d'][$x['d']] = ($T[$t]['steps'][$k]['d'][$x['d']] ?? 0) + 1; if ($x['u'] > 0) $T[$t]['steps'][$k]['u']++;
        }
        foreach ($T as $t => $y) {
            $st = array_values($y['steps']); foreach ($st as $i => $s1) { $st[$i]['names'] = $s1['k'] === '0' ? [] : array_map(function ($f) use ($m) { return (string)($m['names'][(int)$f] ?? '#' . $f); }, explode('>', $s1['k'])); $st[$i]['d'] = (object)$s1['d']; }
            usort($st, function ($a, $b) { return [count($a['names']), $b['n']] <=> [count($b['names']), $a['n']]; });
            $o['types'][$t] = ['steps' => $st, 'today' => ['n' => $y['today']['n'], 'd' => (object)$y['today']['d']]];
        }
    } catch (Throwable $e) { $o['err'] = mb_substr($e->getMessage(), 0, 160); }
    $o['types'] = (object)$o['types'];
    try { setting_set($pdo, 'wa_r7_lad_c', json_encode($o, JSON_UNESCAPED_UNICODE)); } catch (Throwable $e) { }
    return json_decode(json_encode($o, JSON_UNESCAPED_UNICODE), true);
}
/** The minute job: ONLY the daily count (after 03:00, the first time, or when the owner asks; never twice within 30 minutes). It sends and makes nothing. Never throws. */
function wr7_tick(PDO $pdo, ?int $nowTs = null): ?array
{
    $now = $nowTs ?? time(); $o = [];
    try {
        if ((int)setting_get($pdo, 'wa_r7_tick_at', '0') > $now - 55) return null;
        setting_set($pdo, 'wa_r7_tick_at', (string)$now);
        try { $pn = (int)setting_get($pdo, 'wa_r7_plan_next', '0'); if ($pn > 0 && $pn <= $now) { $dl = (int)($GLOBALS['__wa_dl'] ?? 0); $o['plan'] = wr7_plan_run($pdo, $now, max(5, min(40, $dl > 0 ? $dl - $now - 10 : 40))); } } catch (Throwable $e) { $o['plan_err'] = mb_substr($e->getMessage(), 0, 120); }   // ⏰ the timed starts that are due
        $cfg = wr7_cfg($pdo); $cn = json_decode((string)setting_get($pdo, 'wa_r7_counts', ''), true); $cAt = is_array($cn) ? (int)($cn['at'] ?? 0) : 0; $ask = (string)setting_get($pdo, 'wa_r7_count_ask', '') === '1';
        $due = $cAt === 0 || $ask || !isset($cn['days']) || !isset($cn['sum']) || !isset($cn['imp']) || (date('Y-m-d', $cAt) !== date('Y-m-d', $now) && (int)date('G', $now) >= 3);
        if (!$due || $cAt >= $now - ($ask ? 600 : 1800)) return $o;   // asked by a person (Count again, a new file inserted): at most every 10 minutes
        $la = function_exists('sys_getloadavg') ? @sys_getloadavg() : null;
        if (is_array($la) && (float)$la[0] > (float)setting_get($pdo, 'wa_r7_load_max', '14')) { $o['count'] = 'server busy'; return $o; }
        if (function_exists('wa_lock') && !wa_lock($pdo, 'r7count', 600)) return $o;
        $t0 = microtime(true); setting_set($pdo, 'wa_r7_count_ask', '0');
        // the count is for the sales day that is running at 10 AM of this calendar day (at 03:00 that is the coming one), so it is ready when the day starts
        try { if (wr7_ln_days($pdo) > 0) { $so = wr7_ln_sort($pdo, wr7_day0(date('Y-m-d', $now))); setting_set($pdo, 'wa_r7_ln_sort', json_encode($so)); $o['sorted'] = $so['n']; } } catch (Throwable $e) { setting_set($pdo, 'wa_r7_ln_sort', json_encode(['err' => mb_substr($e->getMessage(), 0, 160), 'at' => date('Y-m-d H:i')])); }
        try { $c = wr7_count($pdo, $cfg['src'], date('Y-m-d', $now)); $c['at'] = $now; $c['sec'] = round(microtime(true) - $t0, 1); setting_set($pdo, 'wa_r7_counts', json_encode($c)); setting_set($pdo, 'wa_r7_err', ''); $o['counted'] = $c['total']; }
        catch (Throwable $e) { setting_set($pdo, 'wa_r7_err', date('Y-m-d H:i') . ' count: ' . mb_substr($e->getMessage(), 0, 200)); $o['count'] = 'error'; }
    } catch (Throwable $e) { $o['error'] = mb_substr($e->getMessage(), 0, 160); }
    return $o;
}
/** The campaigns this module made since a moment: [id, …] (Sales Live shows their cost apart). */
function wr7_camp_ids(PDO $pdo, string $since): array
{
    try { $q = $pdo->prepare("SELECT id FROM wa_campaigns WHERE created_at >= ? AND name LIKE ?"); $q->execute([$since, '🔄 %']); return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)); }
    catch (Throwable $e) { return []; }
}
/** ⚡ OFFERS in numbers (owner, 3 Dec 2026: "does the offer go within 10 minutes of a reply and within 24 hours - show me how many got it"): this sales day (from 10:00).
 *  inst = the offer right after a reply [within 5 min, 5-10 min, later, all] · last2h the same for the last 2 hours · rem = the light reminder 2 hours after an unanswered offer ·
 *  day1 = the 24-hour offer of the lineup (free text inside his 24 hours; a paid price message when the window was missed; a utility when Meta held it) and who still waits. Cached 10 minutes. */
function wr7_offer_info(PDO $pdo, string $biz, int $now): array
{
    $c = json_decode((string)setting_get($pdo, 'wa_r7_offer_c', ''), true);
    if (is_array($c) && (int)($c['at'] ?? 0) > $now - 600 && (string)($c['biz'] ?? '') === $biz && isset($c['list'])) return $c;
    $from = date('Y-m-d H:i:s', wr7_day0($biz) + 10 * 3600); $o = ['at' => $now, 'biz' => $biz, 'from' => substr($from, 0, 16), 'inst' => null, 'last2h' => null, 'rem' => null, 'no' => [], 'day1' => []];
    $w = "SUM(CASE WHEN TIMESTAMPDIFF(SECOND, reply_at, at) <= 300 THEN 1 ELSE 0 END), SUM(CASE WHEN TIMESTAMPDIFF(SECOND, reply_at, at) > 300 AND TIMESTAMPDIFF(SECOND, reply_at, at) <= 600 THEN 1 ELSE 0 END), SUM(CASE WHEN TIMESTAMPDIFF(SECOND, reply_at, at) > 600 THEN 1 ELSE 0 END), COUNT(*)";
    try { $q = $pdo->prepare("SELECT $w FROM wa_offer WHERE ok = 1 AND kind <> 'follow' AND at >= ?"); $q->execute([$from]); $o['inst'] = array_map('intval', (array)$q->fetch(PDO::FETCH_NUM));
        $q->execute([date('Y-m-d H:i:s', $now - 7200)]); $o['last2h'] = array_map('intval', (array)$q->fetch(PDO::FETCH_NUM)); } catch (Throwable $e) { }
    try { $q = $pdo->prepare("SELECT COUNT(*) FROM wa_offer WHERE kind = 'follow' AND ok = 2 AND at >= ?"); $q->execute([$from]); $o['rem'] = (int)$q->fetchColumn(); } catch (Throwable $e) { }
    try { $q = $pdo->prepare("SELECT why, COUNT(*) FROM wa_offer WHERE ok = 0 AND kind <> 'follow' AND at >= ? GROUP BY why ORDER BY 2 DESC LIMIT 5"); $q->execute([$from]); foreach ($q->fetchAll(PDO::FETCH_NUM) as $r) $o['no'][] = [mb_substr((string)$r[0], 0, 70), (int)$r[1]]; } catch (Throwable $e) { }
    try {
        $d1 = ['wait' => 0, 'open' => 0, 'soon' => 0, 'free' => 0, 'paid' => 0, 'util' => 0, 'other' => 0];
        $d1['wait'] = (int)$pdo->query("SELECT COUNT(*) FROM wa_line_plan p JOIN wa_line_cust c ON c.phone = p.phone WHERE p.step = 1 AND p.status = 'planned' AND c.status = 'active'")->fetchColumn();
        $r = $pdo->query("SELECT SUM(CASE WHEN k.last_in_at >= '" . date('Y-m-d H:i:s', $now - 86400) . "' THEN 1 ELSE 0 END), SUM(CASE WHEN k.last_in_at >= '" . date('Y-m-d H:i:s', $now - 86400) . "' AND k.last_in_at <= '" . date('Y-m-d H:i:s', $now - 21 * 3600) . "' THEN 1 ELSE 0 END) FROM wa_line_plan p JOIN wa_line_cust c ON c.phone = p.phone JOIN wa_contacts k ON (k.phone COLLATE utf8mb4_unicode_ci) = (p.phone COLLATE utf8mb4_unicode_ci) WHERE p.step = 1 AND p.status = 'planned' AND c.status = 'active'")->fetch(PDO::FETCH_NUM);
        $d1['open'] = (int)($r[0] ?? 0); $d1['soon'] = (int)($r[1] ?? 0);
        $q = $pdo->prepare("SELECT CASE WHEN why LIKE 'free text%' THEN 'free' WHEN why LIKE 'utility%' THEN 'util' WHEN tpl_key LIKE 'ln_px_%' THEN 'paid' ELSE 'other' END k, COUNT(*) FROM wa_line_plan WHERE step = 1 AND status = 'sent' AND due_at >= ? AND sent_at >= ? GROUP BY k");
        $q->execute([date('Y-m-d H:i:s', wr7_day0($biz) - 10 * 86400), $from]); foreach ($q->fetchAll(PDO::FETCH_NUM) as $x) $d1[(string)$x[0]] = (int)$x[1];
        $o['day1'] = $d1;
    } catch (Throwable $e) { $o['day1_err'] = mb_substr($e->getMessage(), 0, 100); }
    // 🎁 the reply-offer list (wa_offer.php): its offers, who each one fits, and how many got each one in this sales day
    try { if (!function_exists('wof_list_info') && is_file(__DIR__ . '/wa_offer.php')) require_once __DIR__ . '/wa_offer.php'; $o['list'] = function_exists('wof_list_info') ? wof_list_info($pdo, $from) : ['on' => false, 'items' => []]; } catch (Throwable $e) { $o['list'] = ['on' => false, 'items' => [], 'err' => mb_substr($e->getMessage(), 0, 100)]; }
    try { setting_set($pdo, 'wa_r7_offer_c', json_encode($o, JSON_UNESCAPED_UNICODE)); } catch (Throwable $e) { }
    return $o;
}
/** The report of the campaigns started from the Round: one row per campaign with what happened to its messages. */
/** 📋 The pre-made messages (templates) the Round's pickers offer, in two parts: Marketing and Utility (owner, 3 Dec 2026: "put the templates there, Marketing and Utility").
 *  Only messages approved by Meta on a sales account. A template is started as a campaign of its own, with the settings of the NEWEST campaign that used it (its fill-ins,
 *  photo, numbers, utility share - not a utility follow-up campaign) or, never used yet, the usual ones of a new campaign ({{1}} = the first name, speed 60, normal push).
 *  'ok' = false: it cannot be started from here and 'why' says it. Remembered 2 minutes. */
function wr7_tpls(PDO $pdo, bool $fresh = false): array
{
    if (!$fresh) { $c = json_decode((string)setting_get($pdo, 'wa_r7_tpls', ''), true); if (is_array($c) && (int)($c['t'] ?? 0) > time() - 120 && is_array($c['v'] ?? null)) return $c['v']; }
    if (!function_exists('wa_tpl_tables') || !wa_tpl_tables($pdo) || !function_exists('wa_wabas')) return [];
    $wabas = wa_wabas($pdo); if (!$wabas) return [];
    $base = wr7_tpl_bases($pdo); $out = []; $in = implode(',', array_map(function ($w) use ($pdo) { return $pdo->quote((string)$w); }, $wabas));
    foreach ($pdo->query("SELECT t.id, t.name, t.category, t.header_format, t.header_text, t.header_lib_id, t.body, t.buttons, t.lto, t.extra FROM wa_templates t WHERE EXISTS (SELECT 1 FROM wa_tpl_waba w WHERE w.tpl_id = t.id AND w.status = 'APPROVED' AND w.waba_id IN ($in)) ORDER BY t.star DESC, t.used DESC, t.id DESC")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $cat = strtoupper((string)$r['category']); if (!in_array($cat, ['MARKETING', 'UTILITY'], true)) continue;
        $hf = strtoupper((string)$r['header_format']); if ($hf === 'TEXT') $hf = ''; $r['header_format'] = $hf; $b = $base[(int)$r['id']] ?? null;
        $needs = wa_tpl_needs($r); $nv = (int)$needs['body_vars']; $why = ''; $p2 = 0;
        $more = $needs['coupon'] || $needs['url_suffix'] || ($needs['location'] && !wa_tpl_chat_ready($r));
        if ($b) { $r['header_lib_id'] = (int)$b['media'] > 0 ? (int)$b['media'] : (int)$r['header_lib_id']; if (!wa_tpl_sendable($r)) $why = $needs['media'] && (int)$r['header_lib_id'] <= 0 ? 'no photo chosen' : 'cannot be sent'; }
        elseif (!wa_tpl_sendable($r)) $why = $needs['media'] && (int)$r['header_lib_id'] <= 0 ? 'no photo chosen - make one campaign with it first' : 'cannot be sent';
        elseif ($nv > 1) { $why = $nv . ' fill-ins - make one campaign with it first'; if ($nv === 2 && !$more) { $p2 = 1; $why = 'type the line for {{2}} (the price line)'; } }   // 2 fill-ins: {{1}} = the first name, {{2}} = the line the owner types beside the picker
        elseif ($needs['coupon'] || $needs['url_suffix']) $why = 'needs a ' . ($needs['coupon'] ? 'coupon code' : 'link ending') . ' - make one campaign with it first';
        elseif ($needs['location'] && !wa_tpl_chat_ready($r)) $why = 'needs a location - make one campaign with it first';
        // px = its {{2}} is a PRICE line (an ln_px_ message, a price word just before it, or {{2}} alone on its line - not an order number, a perfume, a link): choosing it in the Lineup fills in 🤖 his next price by itself
        $px = 0; $bd = (string)$r['body']; $i2 = strpos($bd, '{{2}}');
        if ($nv >= 2 && $i2 !== false) $px = (strpos((string)$r['name'], 'ln_px') === 0 || preg_match('/rate|price|offer|final call|bhav|deal|combo|sirf|\xF0\x9F\x91\x87/', strtolower(substr($bd, max(0, $i2 - 40), min(40, $i2)))) || preg_match('/(^|\n)[ \t]*\{\{2\}\}[ \t]*(\r?\n|$)/', $bd)) ? 1 : 0;
        $out[] = ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'cat' => $cat, 'media' => in_array($hf, ['IMAGE', 'VIDEO', 'DOCUMENT'], true) ? strtolower($hf) : '', 'nvars' => $nv, 'base' => $b ? (int)$b['id'] : 0, 'ok' => $why === '', 'p2' => $p2, 'px' => $px, 'why' => $why];
    }
    try { setting_set($pdo, 'wa_r7_tpls', json_encode(['t' => time(), 'v' => $out], JSON_UNESCAPED_UNICODE)); } catch (Throwable $e) { }
    return $out;
}
/** Per template: the newest campaign that used it, to take its settings from (one of the owner's own before a Round copy; never a utility follow-up campaign). [tplId => [id, media]] */
function wr7_tpl_bases(PDO $pdo, int $only = 0): array
{
    $o = []; $w = $only > 0 ? ' AND tpl_id = ' . $only : '';
    try {
        $ids = [];
        foreach ($pdo->query("SELECT tpl_id, MAX(CASE WHEN status <> 'cancelled' AND name NOT LIKE '🔄 %' THEN id END) AS a, MAX(CASE WHEN status <> 'cancelled' THEN id END) AS b, MAX(id) AS c FROM wa_campaigns WHERE COALESCE(extra, '') NOT LIKE '%\"kind\":\"util\"%'$w GROUP BY tpl_id")->fetchAll(PDO::FETCH_ASSOC) as $r) { $id = (int)($r['a'] ?: ($r['b'] ?: $r['c'])); if ($id > 0) $ids[(int)$r['tpl_id']] = $id; }
        if ($ids) { $m = []; foreach ($pdo->query("SELECT id, media_lib_id FROM wa_campaigns WHERE id IN (" . implode(',', array_values($ids)) . ")")->fetchAll(PDO::FETCH_ASSOC) as $r) $m[(int)$r['id']] = (int)$r['media_lib_id'];
            foreach ($ids as $t => $id) $o[$t] = ['id' => $id, 'media' => $m[$id] ?? 0]; }
    } catch (Throwable $e) { }
    return $o;
}
/** The campaign row a template is started with: the newest campaign that used it (its settings) or the usual settings of a new campaign. null = no such template. */
function wr7_tpl_proto(PDO $pdo, int $tplId, int $by): ?array
{
    if ($tplId <= 0 || !function_exists('wa_tpl_row')) return null; $t = wa_tpl_row($pdo, $tplId); if (!$t) return null;
    $b = wr7_tpl_bases($pdo, $tplId)[$tplId] ?? null;
    if ($b) { $q = $pdo->prepare("SELECT * FROM wa_campaigns WHERE id = ?"); $q->execute([(int)$b['id']]); $p = $q->fetch(PDO::FETCH_ASSOC); if ($p) { $p['tpl_id'] = $tplId; $p['tpl_name'] = (string)$t['name']; $p['base'] = (int)$p['id']; if ($by > 0) $p['created_by'] = $by; return $p; } }
    $ex = ['mix' => true, 'tpl_u' => 0];
    if (function_exists('wa_mix_twins') && function_exists('wa_mix_best_twin')) { try { $bt = wa_mix_best_twin($pdo, wa_mix_twins($pdo, $tplId)); $ex['tpl_u'] = $bt ? (int)$bt['id'] : 0; } catch (Throwable $e) { } }
    if (strtoupper((string)$t['category']) === 'MARKETING') { $ex['u_auto'] = 1; $ex['u_pct'] = 20; }   // as every new marketing campaign: 20 % goes as utility
    $nv = count(wa_tpl_vars((string)$t['body']));
    return ['tpl_id' => $tplId, 'tpl_name' => (string)$t['name'], 'base' => 0, 'audience' => '{}', 'vars' => json_encode($nv > 0 ? [['src' => 'name', 'val' => '', 'slot' => '']] : []), 'rate' => 60, 'freq_days' => wa_camp_push('normal')['freq'], 'switch_after' => 2,
        'media_lib_id' => 0, 'media_folder' => '', 'push' => 'normal', 'retry' => 0, 'own_hour' => 0, 'def_hour' => 19, 'extra' => json_encode($ex, JSON_UNESCAPED_UNICODE), 'created_by' => $by];
}
/** What a picker value is called: a campaign (#id name) or a pre-made message (📢 / 🔧 name). null = not found. */
function wr7_src_name(PDO $pdo, int $from): ?string
{
    if ($from > 0) { $q = $pdo->prepare("SELECT name FROM wa_campaigns WHERE id = ?"); $q->execute([$from]); $n = $q->fetchColumn(); return $n === false ? null : (string)$n; }
    if ($from < 0) { $q = $pdo->prepare("SELECT name, category FROM wa_templates WHERE id = ?"); $q->execute([-$from]); $r = $q->fetch(PDO::FETCH_ASSOC); return $r ? (strtoupper((string)$r['category']) === 'UTILITY' ? '🔧 ' : '📢 ') . (string)$r['name'] : null; }
    return null;
}
/** 🗓 THE LINEUP PLAN (owner, 3 Dec 2026: "fill in by itself which message goes to every type on every day; I look at it, change what I want, and start it").
 *  For every day of the Lineup (days since his LAST message: 1 = yesterday … 6) and every type: the pre-made message (or campaign) and, for a message with 2 fill-ins,
 *  the line for {{2}} (the price line). The suggestion below was chosen from the last 30 days of campaigns: utility and marketing take turns (marketing reaches 38%,
 *  utility 97%), a price on day 2, the best follow-up (last_10days_followup_v2, 14.8 orders per 1,000 delivered) on day 3, a lower price on day 4, a utility reminder on
 *  day 5, a last call on day 6; nothing on "today" (his chat window is open) and nothing to who said no. The owner's changes are kept in the setting wa_r7_ln_plan
 *  (the whole plan, once he changed one cell). Nothing starts by itself: the page fills the pickers from it and the owner presses Start.
 *  The price days (owner, 3 Dec 2026: "a fixed price means nothing when he was already told a lower one - make it a variable, decide every customer's price from his chat")
 *  use an ln_px_ message with {{2}} = '@price' = 🤖 HIS NEXT PRICE (wa_nprice.php): the chart's 6% price when nothing was told, else Rs 100 less than the lowest he was told
 *  (the salesman, the bot, the price offer, an earlier Lineup price message), never below the chart's floor - so the price days go down for everyone, from where HE is.
 *  Who asked a price or a size (ml100 / ml50 / ml20 / price) gets it from DAY 1 (owner, 3 Dec 2026: "he asked the price - why a utility message again? we decided to send
 *  it lower"): day 1 price, day 2 the utility reminder, day 3 the best follow-up, day 4 price, day 5 utility, day 6 FINAL CALL price.
 *  Who got a Lineup message and REPLIED but did not order is type 'rply' from the next sorting (owner, 3 Dec 2026: "sent - not replied, replied - not ordered, ordered: what goes
 *  then?"): his days count again from his reply, "what happened, any confusion?" + his price (Rs 100 below the lowest he was told, the team's answer included), a utility, the
 *  best follow-up, a price, a utility, FINAL CALL. Who did not reply goes on in his own type day by day; who ordered is left out (no order in the last 15 days).
 *  [type => [day => [template name, line for {{2}}, why]]] */
function wr7_ln_plan_def(): array
{
    $F = ['last_10days_followup_v2', '', '⭐ best follow-up · 14.8 orders per 1,000 delivered'];
    $RQ = ['requested_combo_details', '', 'combo details ready · 98% delivered · 6.8% reply'];
    $RS = ['ln_rescue_1', '', 'your request is still with us'];
    $LD = ['last_day_offer', '', 'last day of the offer · 8% reply'];
    $TR = ['ln_trust_4', '', 'start with 20 ml · send the options?'];
    $GN = ['ln_general_1', '', 'which perfume were you looking at? · 13% reply'];
    $A = '@price';   // 🤖 his next price, worked out per customer when it is sent
    $P1 = ['ln_px_5j', $A, '🤖 "your rate is ready" + his own price (6% when nobody told him one, else Rs 100 below the lowest he was told)'];
    $P2 = ['ln_px_5l', $A, '🤖 "today\'s offer, only today" + his price, Rs 100 lower again'];
    $P3 = ['ln_px_12', $A, '🤖 FINAL CALL + his price, Rs 100 lower again (never below the chart\'s floor)'];
    $PD = ['ln_px_5m', $A, '🤖 "the biggest price drop of the season" + his own price'];
    $PR = ['ln_px_10', $A, '🤖 "your rate is still ready" + his own price'];
    $RQ2 = ['requested_combo_details', '', 'utility reminder the day after his price (98% delivered - a marketing message reaches fewer) · combo details ready · 6.8% reply'];
    return [
        'pend' => [1 => ['ln_pending_1', '', 'order not confirmed · help with address / payment?'], 2 => ['ln_pending_2', '', 'perfume ready in his name · COD?'], 3 => ['followup', '', 'no confirmation yet? · 7.6% reply'], 4 => $F, 5 => ['personal_followup', '', 'last day + gift'], 6 => ['ln_pending_4', '', 'any problem, tell us']],
        're' => [1 => ['tmph_fu_open_w_care', '', 'care message to an old customer · 1.84 orders per 1,000'], 2 => ['loyalty', '', 'loyalty offer · 5.4% reply'], 4 => ['rs5324_rs5283_rs5239_rs5211_r', '', 'is your perfume running out?'], 5 => ['perfume_sirf_400_v2', '', 'photo of the old bottle → 5 × 50 ml ₹2,000'], 6 => $F],
        'ml100' => [1 => $P1, 2 => $RQ2, 3 => $F, 4 => $P2, 5 => $RS, 6 => $P3],
        'ml50' => [1 => $P1, 2 => $RQ2, 3 => $F, 4 => $P2, 5 => $RS, 6 => $P3],
        'ml20' => [1 => $P1, 2 => $TR, 3 => $F, 4 => $P2, 5 => $RS, 6 => $P3],
        'season' => [1 => ['ln_reorder_3_a1', '', 'for yourself or a gift?'], 2 => $PD, 3 => $F, 5 => $PR, 6 => $LD],
        'price' => [1 => $P1, 2 => $RQ2, 3 => $F, 4 => $PD, 5 => $RS, 6 => $P3],
        'trust' => [1 => ['rs5351_rs5306_rs5265_rs5189_r', '', '100% original · open the parcel, then pay (COD)'], 2 => $TR, 3 => $F, 5 => $PR, 6 => $LD],
        'size' => [1 => ['ln_size_1p', '', '📷 photo of the bottles · 20 / 50 / 100 ml?'], 2 => ['pradeep_diwali_1104867', '', 'deal by ml, 20 / 50 / 100 buttons · 2.61 orders per 1,000'], 3 => $F, 4 => ['tmph_hm_3916', '', 'first time? 20 ml / 50 ml combo'], 5 => $RS, 6 => $LD],
        'talk' => [1 => $GN, 2 => $F, 3 => $RQ, 4 => $P2, 5 => $RS, 6 => $LD],
        'hello' => [1 => $GN, 3 => ['hii', '', 'short personal message · 8.8% reply'], 5 => $PR],
        'rply' => [1 => ['ln_px_5k', $A, '🤖 he replied, no order: "what happened, the order is not confirmed yet? any confusion?" + his price, Rs 100 below the lowest he was told (also what the team told him in that chat)'],
            2 => ['ln_all_5', '', 'utility: "did you get the answer to your question? more details - write here"'], 3 => $F,
            4 => ['ln_px_4', $A, '🤖 "why no order yet? any confusion?" + his price, Rs 100 lower again'], 5 => ['ln_rescue_5', '', 'utility: size and details for his request'], 6 => $P3],
        'notpx' => [4 => ['ln_px_5m', $A, '🤖 he said no to the price he was told: after 3 quiet days "the biggest price drop" + his price, Rs 100 below it'], 6 => ['ln_px_12', $A, '🤖 FINAL CALL, Rs 100 lower again (never below the chart\'s floor) - nothing more after this']],
        'not' => [6 => ['tmph_fu_open_w_care', '', 'only care, no offer (you may leave it empty too)']],
    ];
}
/** The plan as the page uses it: d = [day => [type => [c = picker value (minus the template id / the campaign id), p = line for {{2}}]]], def = the suggestion the same way
 *  (+ w = why it was chosen), own = the owner changed it (else d is the suggestion), miss = suggested messages that are not approved on a sales number now. */
function wr7_ln_plan(PDO $pdo, ?array $tpls = null): array
{
    $tpls = $tpls ?? wr7_tpls($pdo); $by = [];
    foreach ($tpls as $t) { $n = (string)$t['name']; if (!isset($by[$n]) || (empty($by[$n]['ok']) && !empty($t['ok']))) $by[$n] = $t; }
    $def = []; $miss = [];
    foreach (wr7_ln_plan_def() as $ty => $days) foreach ($days as $d => $x) { if (!isset($by[$x[0]])) { $miss[$x[0]] = 1; continue; } $def[(int)$d][$ty] = ['c' => -(int)$by[$x[0]]['id'], 'p' => (string)$x[1], 'w' => (string)$x[2]]; }
    $s = json_decode((string)setting_get($pdo, 'wa_r7_ln_plan', ''), true); $own = is_array($s) && is_array($s['d'] ?? null);
    $d = [];
    if ($own) { foreach ($s['d'] as $k => $row) if (is_array($row)) foreach ($row as $ty => $c) if (is_array($c) && (int)($c['c'] ?? 0) !== 0) $d[(int)$k][(string)$ty] = ['c' => (int)$c['c'], 'p' => (string)($c['p'] ?? '')]; }
    else foreach ($def as $k => $row) foreach ($row as $ty => $c) $d[$k][$ty] = ['c' => $c['c'], 'p' => $c['p']];
    // a cell the owner left as it was suggested follows today's suggestion (base = the suggestion when the plan was saved); a cell he changed stays his
    if ($own && is_array($s['base'] ?? null)) {
        $B = $s['base']; $cell = function ($a, $k, $ty) { $x = $a[$k][$ty] ?? null; return is_array($x) && (int)($x['c'] ?? 0) !== 0 ? ((int)$x['c']) . '|' . (string)($x['p'] ?? '') : ''; };
        $ks = []; foreach ([$B, $def] as $a) foreach ($a as $k => $row) if (is_array($row)) foreach ($row as $ty => $x) $ks[(int)$k . ':' . $ty] = [(int)$k, (string)$ty];
        foreach ($ks as [$k, $ty]) { $b = $cell($B, $k, $ty); $nw = $cell($def, $k, $ty); if ($b === $nw || $cell($d, $k, $ty) !== $b) continue;
            if ($nw === '') unset($d[$k][$ty]); else $d[$k][$ty] = ['c' => (int)$def[$k][$ty]['c'], 'p' => (string)$def[$k][$ty]['p']]; }
        foreach ($d as $k => $row) if (!$row) unset($d[$k]);
    } elseif ($own) {   // a plan saved before it kept its suggestion: the types that came later (notpx, rply) take the suggestion while the plan has no cell of them
        foreach (['notpx', 'rply'] as $ty) { $has = false; foreach ($d as $row) if (isset($row[$ty])) $has = true; if ($has) continue;
            foreach ($def as $k => $row) if (isset($row[$ty])) $d[$k][$ty] = ['c' => (int)$row[$ty]['c'], 'p' => (string)$row[$ty]['p']]; }
        ksort($d);
    }
    return ['d' => $d, 'def' => $def, 'own' => $own, 'at' => $own ? (string)($s['at'] ?? '') : '', 'miss' => array_keys($miss)];
}
/** One change of the plan from the page. null = saved, else the reason in a plain sentence. */
function wr7_ln_plan_set(PDO $pdo, array $in, int $by): ?string
{
    // the template list of 2 minutes ago is enough here: a start checks the message again, fresh
    $tp = wr7_tpls($pdo); $P = wr7_ln_plan($pdo, $tp); $d = $P['d']; $ld = max(1, wr7_ln_days($pdo)); $T = wr7_ln_types(); $day = (int)($in['day'] ?? -1);
    if (!empty($in['reset'])) {   // back to the suggestion: one day, or every day
        if ($day < 0) $d = array_map(function ($row) { return array_map(function ($c) { return ['c' => $c['c'], 'p' => $c['p']]; }, $row); }, $P['def']);
        elseif ($day < $ld) { unset($d[$day]); foreach ($P['def'][$day] ?? [] as $ty => $c) $d[$day][$ty] = ['c' => $c['c'], 'p' => $c['p']]; }
        else return 'Unknown day.';
    } else {
        $ty = (string)($in['type'] ?? ''); $c = (int)($in['camp'] ?? 0);
        $pl = trim((string)($in['p'] ?? '')); $pl = function_exists('wa_camp_clean_var') ? wa_camp_clean_var($pl, 300) : mb_substr((string)preg_replace('/\s+/u', ' ', $pl), 0, 300);
        if ($day < 0 || $day >= $ld) return 'Unknown day.'; if (!isset($T[$ty])) return 'Unknown type.';
        if ($c < 0) { $x = null; foreach ($tp as $t) if ((int)$t['id'] === -$c) $x = $t; if (!$x) return 'This pre-made message is not approved by Meta on a sales number (or was deleted).'; if (!$x['ok'] && empty($x['p2'])) return '“' . $x['name'] . '”: ' . $x['why'] . '.'; if ((int)$x['nvars'] < 2) $pl = ''; }
        elseif ($c > 0) { $q = $pdo->prepare("SELECT COUNT(*) FROM wa_campaigns WHERE id = ?"); $q->execute([$c]); if (!(int)$q->fetchColumn()) return 'Campaign #' . $c . ' was not found.'; $pl = ''; }
        if ($c === 0) unset($d[$day][$ty]); else $d[$day][$ty] = ['c' => $c, 'p' => $pl];
    }
    foreach ($d as $k => $row) if (!$row) unset($d[$k]);
    $base = array_map(function ($row) { return array_map(function ($c) { return ['c' => $c['c'], 'p' => $c['p']]; }, $row); }, $P['def']);
    setting_set($pdo, 'wa_r7_ln_plan', json_encode(['d' => $d, 'base' => $base, 'at' => date('Y-m-d H:i'), 'by' => $by], JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT));
    return null;
}
/** 🤖 The automatic price of up to 8 people of a Lineup type on a day (-1 = all the days), newest writers first - to see it before starting. Sends nothing.
 *  ['rows' => [[name, phone end, line, told, why]], 'n' => people looked at, 'step', 'err'?]. */
function wr7_np_preview(PDO $pdo, string $ty, int $day): array
{
    if (!function_exists('wa_camp_lazy') || !wa_camp_lazy('wnp_next', 'wa_nprice.php')) return ['rows' => [], 'n' => 0, 'err' => 'The price module is missing on the server.'];
    $T = wr7_ln_types(); if (!isset($T[$ty])) return ['rows' => [], 'n' => 0, 'err' => 'Unknown type.'];
    $ld = max(1, wr7_ln_days($pdo)); $d0 = wr7_day0(wr7_bizdate($pdo)); $c = function (int $n) use ($d0) { return date('Y-m-d H:i:s', $d0 - $n * 86400); };
    if ($day < 0 || $day >= $ld) { $w = 'c.last_in_at >= ?'; $a = [$c($ld - 1)]; } elseif ($day === 0) { $w = 'c.last_in_at >= ?'; $a = [$c(0)]; } else { $w = 'c.last_in_at >= ? AND c.last_in_at < ?'; $a = [$c($day), $c($day - 1)]; }
    $j = 'wa_r7_ln t ON (t.phone COLLATE utf8mb4_unicode_ci) = (c.phone COLLATE utf8mb4_unicode_ci)';
    $sql = 'SELECT c.phone, c.name FROM wa_contacts c ' . ($ty === 'fresh' ? 'LEFT JOIN ' . $j . ' WHERE t.phone IS NULL AND ' : 'JOIN ' . $j . ' WHERE t.typ = ? AND ') . $w . ' AND COALESCE(c.optout, 0) = 0 ORDER BY c.last_in_at DESC LIMIT 8';
    if ($ty !== 'fresh') array_unshift($a, $ty);
    $rows = []; try { $q = $pdo->prepare($sql); $q->execute($a); $rows = $q->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { return ['rows' => [], 'n' => 0, 'err' => mb_substr($e->getMessage(), 0, 120)]; }
    $out = []; foreach ($rows as $r) { $x = wnp_next($pdo, (string)$r['phone']); if (!$x) return ['rows' => [], 'n' => 0, 'err' => 'The price chart (Settings → price chart, ml_slab_chart) is empty.'];
        $nm = trim((string)$r['name']); $out[] = [$nm !== '' ? mb_substr(function_exists('wa_first_name') ? wa_first_name($nm) : $nm, 0, 20) : '-', '…' . substr((string)$r['phone'], -4), (string)$x['text'], $x['told'], (string)$x['why']]; }
    return ['rows' => $out, 'n' => count($out), 'step' => wnp_step($pdo)];
}
/** 👁 What a picker value sends (owner, 3 Dec 2026: "I chose a message - I must see what goes in it"): the message as the customer gets it, its fill-ins with an example.
 *  $c < 0 = pre-made message #-$c (with $pl for {{2}}: a typed line or '@price'), $c > 0 = campaign #$c. Sends nothing.
 *  ['name', 'cat', 'head' => IMAGE|VIDEO|DOCUMENT|TEXT|'', 'head_text', 'lib' => photo id, 'body' (with {{n}}), 'footer', 'buttons' => [text], 'vars' => [[sample, what it is, auto 0/1]], 'camp' => name] or ['err']. */
function wr7_msg_view(PDO $pdo, int $c, string $pl = '', string $ty = ''): array
{
    if (!function_exists('wa_tpl_row')) return ['err' => 'The pre-made messages module is missing.'];
    $camp = ''; $p = null;
    if ($c < 0) $p = wr7_tpl_proto($pdo, -$c, 0);
    elseif ($c > 0) { $q = $pdo->prepare("SELECT * FROM wa_campaigns WHERE id = ?"); $q->execute([$c]); $p = $q->fetch(PDO::FETCH_ASSOC) ?: null; if ($p) $camp = '#' . $c . ' ' . (string)$p['name']; }
    if (!$p) return ['err' => 'Not found (deleted?).'];
    $t = wa_tpl_row($pdo, (int)$p['tpl_id']); if (!$t) return ['err' => 'The message of this campaign was deleted.'];
    $body = (string)$t['body']; $nv = count(wa_tpl_vars($body)); $specs = wa_camp_vars_norm(json_decode((string)($p['vars'] ?? '[]'), true) ?: [], $nv);
    $pl = trim($pl); if ($c < 0 && $pl !== '' && $nv >= 2) $specs[1] = $pl === '@price' ? ['src' => 'next_price', 'val' => '', 'slot' => ''] : ['src' => 'fixed', 'val' => $pl, 'slot' => ''];
    $ex = is_array($t['examples'] ?? null) ? array_values($t['examples']) : []; $vars = [];
    foreach ($specs as $i => $sp) { $v = (string)$sp['val']; $e = (string)($ex[$i] ?? '');
        switch ($sp['src']) {
            case 'name': $vars[] = ['Rakesh', 'his first name', 1]; break;
            case 'next_price': $vars[] = [(['ml100' => '2 x 100 ml (200 ml)', 'ml20' => '10 x 20 ml (200 ml)'][$ty] ?? '4 x 50 ml (200 ml)') . ' combo sirf Rs 2,100', '🤖 his next price - every customer gets his own, from his chat (this is an example)', 1]; break;
            case 'asked_perfume': $vars[] = [$v !== '' ? $v : 'Royal Oud', 'the perfume he asked about', 1]; break;
            case 'last_ordered': $vars[] = [$v !== '' ? $v : 'Royal Oud', 'the perfume he ordered last', 1]; break;
            case 'city': $vars[] = [$v !== '' ? $v : 'Surat', 'his city', 1]; break;
            case 'days_since': $vars[] = ['3', 'days since he wrote', 1]; break;
            case 'coupon': $l = array_values(array_filter(array_map('trim', preg_split('/[\r\n,;]+/', $v) ?: []), 'strlen')); $vars[] = [$l ? $l[0] : 'CODE', 'a coupon code' . (count($l) > 1 ? ' (one of ' . count($l) . ')' : ''), 1]; break;
            case 'piece': $vars[] = [$e !== '' ? $e : '…', 'a line from your message pieces (changes per customer)', 1]; break;
            default: $vars[] = [$v !== '' ? $v : ($e !== '' ? $e : '(empty - type the line)'), $i === 1 && $c < 0 && $pl !== '' ? 'the line you typed' : 'the same text for everybody' . ($c < 0 && (int)($p['base'] ?? 0) > 0 ? ' (from your campaign #' . (int)$p['base'] . ')' : ''), 0];
        } }
    $hf = strtoupper((string)$t['header_format']); $lib = (int)($p['media_lib_id'] ?? 0) > 0 ? (int)$p['media_lib_id'] : (int)$t['header_lib_id'];
    $btn = []; foreach ((array)$t['buttons'] as $b) if (is_array($b) && trim((string)($b['text'] ?? '')) !== '') $btn[] = (string)$b['text'];
    return ['name' => (string)$t['name'], 'cat' => strtoupper((string)$t['category']), 'head' => $hf, 'head_text' => (string)($t['header_text'] ?? ''), 'lib' => in_array($hf, ['IMAGE', 'VIDEO', 'DOCUMENT'], true) ? $lib : 0,
        'body' => $body, 'footer' => (string)($t['footer'] ?? ''), 'buttons' => $btn, 'vars' => $vars, 'camp' => $camp];
}
/** ₹ per delivered message: Meta's own price of today's sales day when the Live page counted it lately (its kept answer), else the HRMS rates. ['m', 'u', 'meta' => bool] */
function wr7_rates(PDO $pdo): array
{
    static $v = null; if ($v !== null) return $v;
    try { $day = wr7_bizdate($pdo, time()); $f = rtrim(sys_get_temp_dir(), '/') . '/hrms_memo_' . substr(md5(__DIR__), 0, 6) . '_' . md5('wab_live4_' . $day) . '.json'; $j = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
        $r = is_array($j) ? ($j['v']['rate'] ?? null) : null; if (is_array($r) && (float)($r['m'] ?? 0) > 0 && (float)($r['u'] ?? 0) > 0) return $v = ['m' => (float)$r['m'], 'u' => (float)$r['u'], 'meta' => !empty($r['meta'])]; } catch (Throwable $e) { }
    $t = json_decode((string)setting_get($pdo, 'wa_team', ''), true); return $v = ['m' => (float)($t['rate_marketing'] ?? 1.09), 'u' => (float)($t['rate_utility'] ?? 0.15), 'meta' => false];
}
/** ⏱ owner 4 Dec 2026: "hour by hour: how many of our campaign messages went in every hour" - the 7-Day page's campaigns (🔄) in this sales day, per clock hour: sent, delivered
 *  (marketing / utility), on the way, failed, rescued by the utility re-send, and ₹ (as wr7_report). Kept for 2 minutes. [['h' => 'HH', 'sent', 'md', 'ud', 'w', 'f', 'rs', 'rd', 'rs_m', 'rs_u', 'rs_t'] ...] */
function wr7_hours(PDO $pdo, string $biz): array
{
    $fn = function () use ($pdo, $biz) { $t0 = wr7_hours_t0($pdo, $biz); return wr7_hours_of($pdo, $t0, wr7_camp_ids($pdo, date('Y-m-d H:i:s', $t0 - 4 * 86400))); };
    try { return function_exists('hrms_memo') ? (array)hrms_memo('wr7_hours_' . $biz, 120, $fn) : $fn(); } catch (Throwable $e) { return []; }
}
/** The start of the sales day: its day-start time (10 AM). */
function wr7_hours_t0(PDO $pdo, string $biz): int
{
    $hm = '10:00'; if (function_exists('day_start_for')) { try { $x = (string)day_start_for($pdo, $biz); if (preg_match('/^\d{2}:\d{2}$/', $x)) $hm = $x; } catch (Throwable $e) { } }
    return (int)strtotime($biz . ' ' . $hm . ':00');
}
/** ⏱ owner 4 Dec 2026: "on Yesterday / 2 days ago … show me that day's hour by hour - how many customers of 2 days ago got it". The same rows as wr7_hours, but per DAY TAB of the
 *  7-Day Lineup: only the Lineup campaigns made for that day (audience r7.days). A campaign for several days counts in each of them; one for all 7 days only in "All 7 days".
 *  [day => rows] for the days that have one. Kept for 2 minutes. */
function wr7_hours_ln(PDO $pdo, string $biz): array
{
    $fn = function () use ($pdo, $biz) {
        $t0 = wr7_hours_t0($pdo, $biz); $by = [];
        $q = $pdo->prepare("SELECT id, audience FROM wa_campaigns WHERE created_at >= ? AND name LIKE ?"); $q->execute([date('Y-m-d H:i:s', $t0 - 4 * 86400), '🔄 Lineup%']);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) { $a = json_decode((string)$r['audience'], true); foreach ((array)($a['r7']['days'] ?? []) as $d) { $d = (int)$d; if ($d >= 0 && $d < 31) $by[$d][] = (int)$r['id']; } }
        ksort($by); $o = []; foreach ($by as $d => $ids) { $rows = wr7_hours_of($pdo, $t0, $ids); if ($rows) $o[(string)$d] = $rows; }
        return $o;
    };
    try { return function_exists('hrms_memo') ? (array)hrms_memo('wr7_hours_ln_' . $biz, 120, $fn) : $fn(); } catch (Throwable $e) { return []; }
}
/** The hour-by-hour rows of these campaigns from $t0 on (see wr7_hours). */
function wr7_hours_of(PDO $pdo, int $t0, array $ids): array
{
    $d0 = date('Y-m-d H:i:s', $t0); if (!$ids) return [];
    $in = implode(',', array_map('intval', $ids)); $H = []; $mk = function ($h) use (&$H) { if (!isset($H[$h])) $H[$h] = ['h' => $h, 'sent' => 0, 'md' => 0, 'ud' => 0, 'w' => 0, 'f' => 0, 'rs' => 0, 'rd' => 0]; };
    foreach ($pdo->query("SELECT DATE_FORMAT(sent_at, '%Y-%m-%d %H') AS h, status, COALESCE(last_status, '') AS ls, (variant = 'U') AS u, COUNT(*) AS n FROM wa_camp_items WHERE camp_id IN ($in) AND sent_at >= '$d0' GROUP BY h, status, ls, u")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $h = (string)$r['h']; $n = (int)$r['n']; $s = (string)$r['status']; $ls = (string)$r['ls']; $u = (int)$r['u'] === 1; if ($s !== 'sent' && $s !== 'failed' && $ls !== 'failed') continue; $mk($h); $H[$h]['sent'] += $n;
        if ($s === 'failed' || $ls === 'failed') $H[$h]['f'] += $n; elseif ($ls === 'delivered' || $ls === 'read') $H[$h][$u ? 'ud' : 'md'] += $n; else $H[$h]['w'] += $n; }
    $wm = []; foreach ($pdo->query("SELECT DATE_FORMAT(x.at, '%Y-%m-%d %H') AS h, x.wamid FROM wa_arsc x JOIN wa_camp_items i ON i.id = x.item_id WHERE i.camp_id IN ($in) AND x.ok = 1 AND x.at >= '$d0'")->fetchAll(PDO::FETCH_NUM) as $r) { $mk((string)$r[0]); $H[(string)$r[0]]['rs']++; if ((string)$r[1] !== '') $wm[(string)$r[1]] = (string)$r[0]; }
    foreach (array_chunk(array_keys($wm), 500) as $ch) { $q = $pdo->prepare("SELECT wamid FROM wa_messages WHERE wamid IN (" . implode(',', array_fill(0, count($ch), '?')) . ") AND status IN ('delivered', 'read')"); $q->execute($ch); foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $w) if (isset($wm[(string)$w])) $H[$wm[(string)$w]]['rd']++; }
    $rt = wr7_rates($pdo); ksort($H); $o = [];
    foreach ($H as $x) { $x['rs_m'] = round($x['md'] * $rt['m'], 2); $x['rs_u'] = round(($x['ud'] + $x['rd']) * $rt['u'], 2); $x['rs_t'] = round($x['rs_m'] + $x['rs_u'], 2); $o[] = $x; }
    return $o;
}
/** 💸 owner 4 Dec 2026: the box on top of the page - this sales day's 7-Day spend exactly as the Live page counts it (its 🔄 7-Day Lineup row), and what still waits to go */
function wr7_today(PDO $pdo, string $biz): array
{
    $o = ['live' => null, 'togo' => 0];
    try { $f = rtrim(sys_get_temp_dir(), '/') . '/hrms_memo_' . substr(md5(__DIR__), 0, 6) . '_' . md5('wab_live4_' . $biz) . '.json'; $j = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
        foreach ((array)($j['v']['mods'] ?? []) as $x) if (($x['k'] ?? '') === 'D') $o['live'] = ['m' => (int)$x['m'], 'u' => (int)$x['u'], 'rs' => (float)$x['rs'], 'fail' => (int)$x['fail'], 'at' => (string)($j['v']['at'] ?? '')]; } catch (Throwable $e) { }
    $fn = function () use ($pdo, $biz) { $ids = wr7_camp_ids($pdo, date('Y-m-d H:i:s', (int)strtotime($biz . ' 10:00:00') - 4 * 86400)); if (!$ids) return 0;
        return (int)$pdo->query("SELECT COUNT(*) FROM wa_camp_items WHERE camp_id IN (" . implode(',', array_map('intval', $ids)) . ") AND (status IN ('queued', 'sending') OR (status = 'retry' AND COALESCE(last_status, '') <> 'failed'))")->fetchColumn(); };
    try { $o['togo'] = (int)(function_exists('hrms_memo') ? hrms_memo('wr7_togo_' . $biz, 120, $fn) : $fn()); } catch (Throwable $e) { }
    // 🛟 owner 4 Dec 2026: "how many utility are still to go, and did the failed ones get the utility?" + what happened after they answered (the chain), counted every 5 minutes
    try { $o += (array)(function_exists('hrms_memo') ? hrms_memo('wr7_util_' . $biz, 300, function () use ($pdo, $biz) { return wr7_util_state($pdo, $biz); }) : wr7_util_state($pdo, $biz)); } catch (Throwable $e) { }
    return $o;
}
/** 🛟 The utility side of the 7-Day campaigns in this sales day: hw = handed-over people (Meta holds marketing to them) still waiting for their utility, ho = they got it;
 *  ff = failed marketing messages, fr = of them got the utility re-send, fw = still waiting for it (Meta's marketing codes), fx = cannot get one (number not on WhatsApp / other errors);
 *  ch = the chain since the start of the day: us (utility sent), ud (delivered), ua (answered in 24 h), ur (got the campaign message / the chosen offer), uo (got the price offer),
 *  un (got nothing: thanks / complaint / a salesperson has him / one offer a day), uw (not looked at yet), ord (ordered in 48 h). */
function wr7_util_state(PDO $pdo, string $biz): array
{
    $t0 = (int)strtotime($biz . ' 10:00:00'); $sa = date('Y-m-d H:i:s', $t0); $ids = wr7_camp_ids($pdo, date('Y-m-d H:i:s', $t0 - 4 * 86400)); if (!$ids) return [];
    $in = implode(',', array_map('intval', $ids)); $o = ['hw' => 0, 'ho' => 0, 'ff' => 0, 'fr' => 0, 'fw' => 0, 'fx' => 0];
    $x = $pdo->query("SELECT SUM(a.item_id IS NOT NULL AND a.ok = 1), SUM(a.item_id IS NULL) FROM wa_camp_items i LEFT JOIN wa_arsc a ON a.item_id = i.id WHERE i.camp_id IN ($in) AND i.status = 'skipped' AND i.err LIKE 'To utility:%'")->fetch(PDO::FETCH_NUM) ?: [0, 0];
    $o['ho'] = (int)$x[0]; $o['hw'] = (int)$x[1];
    $mo = function_exists('wln_mkt_codes') ? implode(',', wln_mkt_codes()) : '131049,131050,130472';
    $x = $pdo->query("SELECT COUNT(*), SUM(a.item_id IS NOT NULL AND a.ok = 1), SUM(a.item_id IS NULL AND i.err_code IN ($mo)) FROM wa_camp_items i LEFT JOIN wa_arsc a ON a.item_id = i.id WHERE i.camp_id IN ($in) AND i.sent_at >= '$sa' AND (i.status = 'failed' OR i.last_status = 'failed')")->fetch(PDO::FETCH_NUM) ?: [0, 0, 0];
    $o['ff'] = (int)$x[0]; $o['fr'] = (int)$x[1]; $o['fw'] = (int)$x[2]; $o['fx'] = max(0, $o['ff'] - $o['fr'] - $o['fw']);
    // the chain: every utility re-send of these campaigns since the start of the day
    $rows = $pdo->query("SELECT a.phone, a.at, a.wamid FROM wa_arsc a JOIN wa_camp_items i ON i.id = a.item_id WHERE a.ok = 1 AND a.at >= '$sa' AND i.camp_id IN ($in)")->fetchAll(PDO::FETCH_ASSOC);
    $c = ['us' => count($rows), 'ud' => 0, 'ua' => 0, 'ur' => 0, 'uo' => 0, 'un' => 0, 'uw' => 0, 'ord' => 0]; if (!$rows) return $o + ['ch' => $c];
    $wm = []; $ph = []; foreach ($rows as $r) { if ((string)$r['wamid'] !== '') $wm[(string)$r['wamid']] = ''; $ph[(string)$r['phone']] = 1; }
    foreach (array_chunk(array_keys($wm), 800) as $ch) { $q = $pdo->prepare("SELECT wamid, status FROM wa_messages WHERE wamid IN (" . implode(',', array_fill(0, count($ch), '?')) . ")"); $q->execute($ch); foreach ($q->fetchAll(PDO::FETCH_NUM) as $x) $wm[(string)$x[0]] = (string)$x[1]; }
    $ans = []; foreach (array_chunk(array_keys($ph), 800) as $ch) { $q = $pdo->prepare("SELECT phone, ts FROM wa_messages WHERE dir = 'in' AND ts >= ? AND phone IN (" . implode(',', array_fill(0, count($ch), '?')) . ")"); $q->execute(array_merge([$sa], $ch)); foreach ($q->fetchAll(PDO::FETCH_NUM) as $x) $ans[(string)$x[0]][] = (string)$x[1]; }
    $of = []; foreach (array_chunk(array_keys($ph), 800) as $ch) { $q = $pdo->prepare("SELECT phone, at, ok, kind FROM wa_offer WHERE at >= ? AND mode = 'live' AND phone IN (" . implode(',', array_fill(0, count($ch), '?')) . ")"); $q->execute(array_merge([$sa], $ch)); foreach ($q->fetchAll(PDO::FETCH_NUM) as $x) $of[(string)$x[0]][] = $x; }
    $k10 = function ($p) { return substr(preg_replace('/\D+/', '', (string)$p), -10); }; $ord = [];
    try { $q = $pdo->prepare("SELECT phone, order_date FROM manual_orders WHERE order_date >= ? AND phone IS NOT NULL AND phone <> ''"); $q->execute([$sa]); foreach ($q->fetchAll(PDO::FETCH_NUM) as $x) $ord[$k10($x[0])][] = (string)$x[1]; } catch (Throwable $e) { }
    try { $q = $pdo->prepare("SELECT phone, created_at FROM shop_orders WHERE created_at >= ? AND phone IS NOT NULL AND phone <> ''"); $q->execute([$sa]); foreach ($q->fetchAll(PDO::FETCH_NUM) as $x) $ord[$k10($x[0])][] = (string)$x[1]; } catch (Throwable $e) { }
    $seen = [];
    foreach ($rows as $r) { $p = (string)$r['phone']; if (isset($seen[$p])) continue; $seen[$p] = 1; $at = (string)$r['at']; if (in_array($wm[(string)$r['wamid']] ?? '', ['delivered', 'read'], true)) $c['ud']++;
        foreach ($ord[$k10($p)] ?? [] as $x) if ($x > $at) { $c['ord']++; break; }
        $rep = null; foreach ($ans[$p] ?? [] as $x) if ($x > $at && $x <= date('Y-m-d H:i:s', strtotime($at) + 86400)) { $rep = $x; break; } if ($rep === null) continue; $c['ua']++;
        $k = 'uw'; foreach ($of[$p] ?? [] as $x) if ((string)$x[1] >= $rep) { if ((int)$x[2] === 1) { $k = (string)$x[3] === 'round' ? 'ur' : 'uo'; break; } $k = 'un'; } $c[$k]++; }
    return $o + ['ch' => $c];
}
function wr7_report(PDO $pdo, array $log): array
{
    $ids = array_values(array_unique(array_filter(array_map(function ($x) { return (int)($x['cid'] ?? 0); }, $log)))); $st = []; $cs = [];
    if ($ids) {
        $in = implode(',', $ids);
        try { foreach ($pdo->query("SELECT id, status, name FROM wa_campaigns WHERE id IN ($in)")->fetchAll(PDO::FETCH_ASSOC) as $r) $cs[(int)$r['id']] = $r; } catch (Throwable $e) { }
        // 📊 owner 4 Dec 2026: one coloured bar per campaign (marketing delivered / utility delivered / on its way / failed / rescued) and what it cost: md / ud = delivered marketing / utility, mw / uw = sent, not confirmed yet
        try { foreach ($pdo->query("SELECT camp_id, status, COALESCE(last_status, '') AS ls, (variant = 'U') AS u, COUNT(*) AS n FROM wa_camp_items WHERE camp_id IN ($in) GROUP BY camp_id, status, ls, u")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $c = (int)$r['camp_id']; $n = (int)$r['n']; if (!isset($st[$c])) $st[$c] = ['queued' => 0, 'sent' => 0, 'util' => 0, 'delivered' => 0, 'read' => 0, 'failed' => 0, 'skipped' => 0, 'rescued' => 0, 'md' => 0, 'ud' => 0, 'mw' => 0, 'uw' => 0, 'rd' => 0];
            $s = (string)$r['status']; $ls = (string)$r['ls']; $u = (int)$r['u'] === 1;
            if (($s === 'retry' || $s === 'skipped') && $ls === 'failed') { $st[$c]['failed'] += $n; if ($s === 'retry') $st[$c]['later'] = ($st[$c]['later'] ?? 0) + $n; }   // failed; the engine tries it again later
            elseif ($s === 'queued' || $s === 'retry' || $s === 'sending') $st[$c]['queued'] += $n;
            elseif ($s === 'sent') { if ($ls === 'failed') $st[$c]['failed'] += $n; else { $st[$c]['sent'] += $n; if ($ls === 'delivered' || $ls === 'read') { $st[$c]['delivered'] += $n; $st[$c][$u ? 'ud' : 'md'] += $n; } else $st[$c][$u ? 'uw' : 'mw'] += $n; if ($ls === 'read') $st[$c]['read'] += $n; } }
            elseif ($s === 'failed') $st[$c]['failed'] += $n; else $st[$c]['skipped'] += $n;
        } } catch (Throwable $e) { }
        try { foreach ($pdo->query("SELECT camp_id, COUNT(*) AS n FROM wa_camp_items WHERE camp_id IN ($in) AND variant = 'U' AND status = 'sent' GROUP BY camp_id")->fetchAll(PDO::FETCH_ASSOC) as $r) if (isset($st[(int)$r['camp_id']])) $st[(int)$r['camp_id']]['util'] = (int)$r['n']; } catch (Throwable $e) { }   // the campaign's own utility share (variant U)
        try { foreach ($pdo->query("SELECT camp_id, MAX(sent_at) FROM wa_camp_items WHERE camp_id IN ($in) AND status = 'sent' GROUP BY camp_id")->fetchAll(PDO::FETCH_NUM) as $r) if (isset($st[(int)$r[0]]) && (string)$r[1] !== '') $st[(int)$r[0]]['last'] = (string)$r[1]; } catch (Throwable $e) { }   // owner 6 Dec 2026: when the LAST message of the campaign went (next to the price)
        try { $wm = []; foreach ($pdo->query("SELECT i.camp_id, x.wamid, x.at FROM wa_arsc x JOIN wa_camp_items i ON i.id = x.item_id WHERE i.camp_id IN ($in) AND x.ok = 1")->fetchAll(PDO::FETCH_NUM) as $r) { if (!isset($st[(int)$r[0]])) continue; $st[(int)$r[0]]['rescued']++; if ((string)$r[2] > (string)($st[(int)$r[0]]['last_r'] ?? '')) $st[(int)$r[0]]['last_r'] = (string)$r[2]; if ((string)$r[1] !== '') $wm[(string)$r[1]] = (int)$r[0]; }
            foreach (array_chunk(array_keys($wm), 500) as $ch) { $q = $pdo->prepare("SELECT wamid FROM wa_messages WHERE wamid IN (" . implode(',', array_fill(0, count($ch), '?')) . ") AND status IN ('delivered', 'read')"); $q->execute($ch); foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $w) if (isset($wm[(string)$w])) $st[$wm[(string)$w]]['rd']++; }   // the rescue messages that were delivered (paid, utility)
        } catch (Throwable $e) { }
        // 💸 what it cost: delivered marketing x the marketing price + (delivered utility + delivered rescue) x the utility price (Meta's own price of today when the Live page has it, else the HRMS rates)
        $rt = wr7_rates($pdo); foreach ($st as $c => $x) { $st[$c]['rs_m'] = round($x['md'] * $rt['m'], 2); $st[$c]['rs_u'] = round(($x['ud'] + $x['rd']) * $rt['u'], 2); $st[$c]['rs'] = round($st[$c]['rs_m'] + $st[$c]['rs_u'], 2); }
    }
    $S = wr7_segs(); $out = []; $tn = [];
    $tids = array_values(array_unique(array_filter(array_map(function ($x) { return -(int)($x['from'] ?? 0); }, $log), function ($v) { return $v > 0; })));
    if ($tids) { try { foreach ($pdo->query("SELECT id, name, category FROM wa_templates WHERE id IN (" . implode(',', $tids) . ")")->fetchAll(PDO::FETCH_ASSOC) as $r) $tn[(int)$r['id']] = (strtoupper((string)$r['category']) === 'UTILITY' ? '🔧 ' : '📢 ') . (string)$r['name']; } catch (Throwable $e) { } }
    foreach ($log as $x) {
        $c = (int)($x['cid'] ?? 0); $ks = array_values(array_map('strval', (array)($x['segs'] ?? [])));
        $lab = $ks ? (strpos($ks[0], 'imp:') === 0 ? 'New customers · file ' . substr($ks[0], 11) : (strpos($ks[0], 'new:') === 0 ? 'New customers · ' . substr($ks[0], 4) : (strpos($ks[0], 'ln:') === 0 ? 'Lineup · ' . (wr7_ln_types()[explode(':', $ks[0])[1] ?? ''] ?? $ks[0]) . ((explode(':', $ks[0])[2] ?? 'all') === 'all' ? '' : ' · days ago: ' . explode(':', $ks[0])[2]) . (isset(explode(':', $ks[0])[3]) ? ' · 🪜 ' . wr7_lad_label($pdo, explode(':', $ks[0])[3]) : '') : ($S[$ks[0]][0] ?? $ks[0])))) . (count($ks) > 1 ? ' + ' . (count($ks) - 1) . ' more' : '') : '';
        $out[] = ['d' => (string)($x['d'] ?? ''), 'at' => (string)($x['at'] ?? ''), 'segs' => $ks, 'label' => $lab, 'part' => (int)($x['part'] ?? 0), 'st' => (string)($x['st'] ?? ''), 'note' => (string)($x['note'] ?? ''), 'timed' => (string)($x['timed'] ?? ''), 'cid' => $c, 'from' => (int)($x['from'] ?? 0), 'n' => (int)($x['n'] ?? 0),
            'src' => ((int)($x['from'] ?? 0) < 0 ? ($tn[-(int)$x['from']] ?? 'pre-made message #' . -(int)$x['from']) : '') . (!empty($x['p']) ? ' · {{2}} = ' . ((string)$x['p'] === '@price' ? '🤖 his next price' : (string)$x['p']) : ''), 'camp' => isset($cs[$c]) ? (string)$cs[$c]['status'] : '', 'nums' => $st[$c] ?? null];
    }
    return $out;
}
/** owner 6 Dec 2026: the page took 10+ seconds to open ("Loading…"): today 4.4 s + hours 2 s + report 3.9 s of database work on every open and every minute. Each of the three is now remembered for 90 seconds (setting wa_r7_memo_<key>); the page refreshes every minute, so it is at most 1.5 minutes behind. */
if (!function_exists('wr7_memo')) {
function wr7_memo(PDO $pdo, string $key, int $ttl, callable $fn)
{
    $k = 'wa_r7_memo_' . preg_replace('/[^a-z0-9_]/i', '', $key); $now = time();
    try { $m = json_decode((string)setting_get($pdo, $k, ''), true); if (is_array($m) && array_key_exists('v', $m) && (int)($m['at'] ?? 0) > $now - $ttl) return $m['v']; } catch (Throwable $e) { }
    $v = $fn();
    try { setting_set($pdo, $k, json_encode(['at' => $now, 'v' => $v], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR)); } catch (Throwable $e) { }
    return $v;
}
}
function wr7_overview(PDO $pdo): array
{
    $now = time(); $cfg = wr7_cfg($pdo); $biz = wr7_bizdate($pdo, $now); $cn = json_decode((string)setting_get($pdo, 'wa_r7_counts', ''), true); if (!is_array($cn) || !isset($cn['days'])) $cn = null;
    if ($cn && (!isset($cn['sum']) || !isset($cn['imp'])) && (string)setting_get($pdo, 'wa_r7_count_ask', '') !== '1') setting_set($pdo, 'wa_r7_count_ask', '1');   // an old count (before the boxes): counted again by the minute job
    $log = json_decode((string)setting_get($pdo, 'wa_r7_log', ''), true); if (!is_array($log)) $log = [];
    // what was started in the last 7 sales days, per part and per day of the week (so the page shows "done" on a part / a day)
    $since = date('Y-m-d', wr7_day0($biz) - 6 * 86400); $sent = [];
    foreach ($log as $x) { if ((string)($x['d'] ?? '') < $since || (string)($x['st'] ?? '') !== 'done') continue; foreach ((array)($x['segs'] ?? []) as $k) $sent[(string)$k][(int)($x['part'] ?? 0)][] = ['d' => (string)$x['d'], 'cid' => (int)($x['cid'] ?? 0), 'n' => (int)($x['n'] ?? 0), 'from' => (int)($x['from'] ?? 0)]; }
    $lnSent = []; foreach ($log as $x) if ((string)($x['d'] ?? '') === $biz && (string)($x['st'] ?? '') === 'done') foreach ((array)($x['segs'] ?? []) as $k) if (strpos((string)$k, 'ln:') === 0) $lnSent[(string)$k] = (int)($x['cid'] ?? 0);   // 🧵 what the Lineup got in this sales day (ln:type:days)
    $tp = wr7_tpls($pdo);
    $segs = []; foreach (wr7_segs() as $k => $x) $segs[] = ['key' => $k, 'label' => $x[0], 'group' => $x[1], 'kind' => $x[2], 'count' => $cn['segs'][$k] ?? null, 'sent' => $sent[$k] ?? null];
    $camps = [];
    try { foreach ($pdo->query("SELECT c.id, c.name, c.status, c.created_at, COALESCE(t.name, '') AS tpl, UPPER(COALESCE(t.header_format, '')) AS hf, UPPER(COALESCE(t.category, '')) AS cat FROM wa_campaigns c LEFT JOIN wa_templates t ON t.id = c.tpl_id WHERE c.name NOT LIKE '🔄 %' AND c.status <> 'cancelled' ORDER BY c.id DESC LIMIT 150")->fetchAll(PDO::FETCH_ASSOC) as $r) $camps[] = ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'status' => (string)$r['status'], 'tpl' => (string)$r['tpl'], 'cat' => (string)$r['cat'], 'media' => in_array((string)$r['hf'], ['IMAGE', 'VIDEO'], true) ? strtolower((string)$r['hf']) : '', 'on' => substr((string)$r['created_at'], 0, 10)]; } catch (Throwable $e) { }
    $fu = []; foreach (['wa_arsc' => 'Utility re-send on the spot (Module A rescue)', 'wa_ru_on' => 'Module B', 'wa_rc_on' => 'Module C', 'wa_rec_on' => 'Second try from another number'] as $k => $nm) $fu[] = ['name' => $nm, 'on' => (string)setting_get($pdo, $k, '1') !== '0'];
    $fu[] = ['name' => 'Meta-held people (Round + Lineup) → utility (' . number_format(max(0, (int)setting_get($pdo, 'wa_arsc_held_hr', '8000'))) . ' an hour)', 'on' => (string)setting_get($pdo, 'wa_arsc', '1') !== '0' && (string)setting_get($pdo, 'wr7_held_util', '1') !== '0'];   // owner 4 Dec 2026: medium pace
    return ['groups' => wr7_groups(), 'short' => wr7_short_info($pdo), 'line' => wr7_line_info($pdo, $biz, $now), 'quiet_days' => (int)($cn['quiet_days'] ?? 0), 'skip_lineup' => $cfg['skip_lineup'], 'src' => $cfg['src'], 'bizdate' => $biz, 'part' => wr7_part($biz), 'day' => date('l', (int)strtotime($biz . ' 12:00:00')), 'held' => wr7_held($pdo), 'rescue' => $fu, 'segs' => $segs,
        'total' => $cn['total'] ?? null, 'can' => $cn['ok'] ?? null, 'days' => $cn['days'] ?? null, 'sum' => $cn['sum'] ?? null, 'rest' => ['days' => (int)($cn['rest_days'] ?? wr7_rest_days($pdo)), 'by' => $cn['rest'] ?? []], 'ln' => ['days' => (int)($cn['ln_days'] ?? wr7_ln_days($pdo)), 'by' => $cn['ln'] ?? []], 'imp' => $cn['imp'] ?? null, 'imp_from' => (string)($cn['imp_from'] ?? ''), 'lnt' => ['types' => wr7_ln_types(), 'm' => $cn['lnt'] ?? [], 'sort' => json_decode((string)setting_get($pdo, 'wa_r7_ln_sort', ''), true)], 'for' => (string)($cn['for'] ?? ''), 'counted_at' => $cn ? date('Y-m-d H:i', (int)$cn['at']) : '', 'count_wait' => (string)setting_get($pdo, 'wa_r7_count_ask', '') === '1',
        'plan' => array_map(function ($e) { return ['id' => (string)($e['id'] ?? ''), 'at' => date('Y-m-d H:i', (int)($e['at'] ?? 0)), 'st' => (string)($e['st'] ?? ''), 'what' => (string)($e['what'] ?? ''), 'camp' => (int)($e['camp'] ?? 0), 'cname' => (string)($e['cname'] ?? ''), 'kind' => (string)($e['kind'] ?? ''), 'part' => (int)($e['part'] ?? 0), 'keys' => array_values(array_map('strval', (array)($e['keys'] ?? [])))]; }, wr7_plan($pdo)), 'offers' => wr7_offer_info($pdo, $biz, $now),
        'camps' => $camps, 'tpls' => $tp, 'lnplan' => wr7_ln_plan($pdo, $tp), 'lnsent' => (object)$lnSent, 'lad' => wr7_ln_days($pdo) > 0 ? wr7_lad_info($pdo, $biz, $now) : null, 'np_step' => max(10, min(1000, (int)setting_get($pdo, 'wa_np_step', '100'))), 'roff' => (int)setting_get($pdo, 'wa_r7_roff', '0'), 'rates' => wr7_rates($pdo), 'today' => wr7_memo($pdo, 'today' . $biz, 90, function () use ($pdo, $biz) { return wr7_today($pdo, $biz); }), 'hours' => wr7_memo($pdo, 'hours' . $biz, 90, function () use ($pdo, $biz) { return wr7_hours($pdo, $biz); }), 'hours_ln' => (object)wr7_hours_ln($pdo, $biz), 'report' => wr7_memo($pdo, 'report', 90, function () use ($pdo, $log) { return wr7_report($pdo, array_slice($log, 0, 80)); }), 'err' => (string)setting_get($pdo, 'wa_r7_err', ''), 'tick_at' => (int)setting_get($pdo, 'wa_r7_tick_at', '0'), 'now' => date('Y-m-d H:i', $now)];
}
/** 🔁 His campaign message of the Round FAILED (Meta held it, …) and now he writes to us: the answer is the campaign's OWN message - the words, photo and buttons the owner
 *  chose - not the general price offer. null = not such a customer (the usual offer goes). Only campaigns started from the Round, in the last 4 days. */
function wr7_reply_body(PDO $pdo, string $phone, array $c, int $now): ?array
{
    if ((string)setting_get($pdo, 'wa_r7_reply', '1') === '0') return null;
    $q = $pdo->prepare("SELECT i.id, i.camp_id, i.name, i.status, COALESCE(i.last_status, '') AS ls, COALESCE(i.err, '') AS err, c.tpl_id, c.vars, c.media_lib_id, c.audience, c.name AS cname, (SELECT UPPER(t.category) FROM wa_templates t WHERE t.id = c.tpl_id) AS tcat FROM wa_camp_items i JOIN wa_campaigns c ON c.id = i.camp_id WHERE i.phone = ? AND c.created_at >= ? AND c.name LIKE ? ORDER BY i.id DESC LIMIT 1");
    $q->execute([$phone, date('Y-m-d H:i:s', $now - 4 * 86400), '🔄 %']); $r = $q->fetch(PDO::FETCH_ASSOC); if (!$r) return null;
    // owner 4 Dec 2026: the marketing message did not reach him = failed, put back for a later try ('retry'), or never sent because Meta holds marketing to him and a utility message went instead ('skipped', "To utility: …")
    $failed = (string)$r['status'] === 'failed' || (string)$r['ls'] === 'failed' || ((string)$r['status'] === 'skipped' && strpos((string)$r['err'], 'To utility:') === 0);
    // 🎁 the campaign was a UTILITY message with an offer chosen beside it: whoever answers it (it reached him, or its utility re-send did) gets THAT offer on the spot
    $au = json_decode((string)$r['audience'], true); $ro = (int)($au['r7']['roff'] ?? 0);
    if ($ro !== 0 && ((string)$r['status'] === 'sent' || $failed)) {
        $src = $ro < 0 ? wr7_tpl_proto($pdo, -$ro, 0) : null; if ($ro > 0) { $q2 = $pdo->prepare("SELECT tpl_id, vars, media_lib_id FROM wa_campaigns WHERE id = ?"); $q2->execute([$ro]); $src = $q2->fetch(PDO::FETCH_ASSOC) ?: null; }
        if ($src) { $rb = wr7_reply_render($pdo, (int)$src['tpl_id'], (string)$src['vars'], (int)$src['media_lib_id'], $c, (string)$r['name'], (int)$r['id'], $ro < 0); if ($rb) return $rb + ['cid' => (int)$r['camp_id'], 'item' => (int)$r['id'], 'roff' => $ro]; }
    }
    if (!$failed) return null;   // he has the campaign message, or it is still on its way
    /* owner 4 Dec 2026 ("every customer gets the same offer - each one must get a different one, by what he wants"): with the reply-offer list on (wa_offer.php wof_list), a failed
     *  ROUND campaign (one message for thousands of people) and a failed UTILITY message (a question, no offer) are answered by the list instead; a Lineup campaign's own
     *  marketing message - chosen by the owner for that type of customer - still goes */
    if ((string)setting_get($pdo, 'wo_list_on', '1') !== '0' && (strpos((string)($r['cname'] ?? ''), '🔄 Lineup') !== 0 || (string)($r['tcat'] ?? '') === 'UTILITY')) return null;
    $rb = wr7_reply_render($pdo, (int)$r['tpl_id'], (string)$r['vars'], (int)$r['media_lib_id'], $c, (string)$r['name'], (int)$r['id']);
    return $rb ? $rb + ['cid' => (int)$r['camp_id'], 'item' => (int)$r['id']] : null;
}
/** 🛟 owner 4 Dec 2026: the answer to a UTILITY re-send of ANY campaign (not only the 7-Day Round): the campaign's own marketing message (the one that failed / was held), written out
 *  in his open 24 hours; when it cannot be made, a SIMILAR marketing message - the campaign messages that answered the most utility customers today, newest first. null = none. */
function wr7_util_reply_body(PDO $pdo, string $phone, array $c, int $now): ?array
{
    if ((string)setting_get($pdo, 'wa_util_reply', '1') === '0') return null;
    $q = $pdo->prepare("SELECT a.item_id, i.camp_id, i.name, c.tpl_id, c.vars, c.media_lib_id FROM wa_arsc a JOIN wa_camp_items i ON i.id = a.item_id JOIN wa_campaigns c ON c.id = i.camp_id WHERE a.phone = ? AND a.ok = 1 AND a.at >= ? ORDER BY a.at DESC LIMIT 3");
    $q->execute([$phone, date('Y-m-d H:i:s', $now - 86400)]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) { $rb = wr7_reply_render($pdo, (int)$r['tpl_id'], (string)$r['vars'], (int)$r['media_lib_id'], $c, (string)$r['name'], (int)$r['item_id']); if ($rb) return $rb + ['cid' => (int)$r['camp_id'], 'item' => (int)$r['item_id'], 'src' => 'own']; }
    $cnt = []; try { $w = $pdo->prepare("SELECT why FROM wa_offer WHERE kind = 'round' AND ok = 1 AND mode = 'live' AND at >= ? ORDER BY at DESC LIMIT 400"); $w->execute([date('Y-m-d H:i:s', $now - 86400)]); foreach ($w->fetchAll(PDO::FETCH_COLUMN) as $y) if (preg_match('/^sent round #(\d+)/', (string)$y, $mm)) $cnt[(int)$mm[1]] = ($cnt[(int)$mm[1]] ?? 0) + 1; } catch (Throwable $e) { }
    arsort($cnt); $nm = trim((string)($c['name'] ?? ''));
    foreach (array_slice(array_keys($cnt), 0, 5) as $cid) { $q2 = $pdo->prepare("SELECT tpl_id, vars, media_lib_id FROM wa_campaigns WHERE id = ?"); $q2->execute([$cid]); $s = $q2->fetch(PDO::FETCH_ASSOC); if (!$s) continue;
        $rb = wr7_reply_render($pdo, (int)$s['tpl_id'], (string)$s['vars'], (int)$s['media_lib_id'], $c, $nm, 0); if ($rb) return $rb + ['cid' => $cid, 'item' => 0, 'src' => 'similar']; }
    return null;
}
/** A campaign message written out as a plain chat message (his 24 hours are open: free), with its quick-reply buttons and its photo. null = it cannot be made. */
function wr7_reply_render(PDO $pdo, int $tplId, string $varsJson, int $mediaLib, array $c, string $name, int $itemId, bool $price = false): ?array
{
    $t = wa_camp_tpl($pdo, $tplId, true, $mediaLib); if (!$t) return null;
    if ($price && (int)($t['nvars'] ?? 0) >= 2) { $vs = wa_camp_vars_norm(json_decode($varsJson, true) ?: [], (int)$t['nvars']); $vs[0] = $vs[0] ?? ['src' => 'name', 'val' => '', 'slot' => '']; $vs[1] = ['src' => 'next_price', 'val' => '', 'slot' => '']; $varsJson = json_encode($vs); }   // a "1 point down" price message: {{2}} = 🤖 his next price
    $r = ['vars' => $varsJson, 'name' => $name, 'id' => $itemId, 'media_lib_id' => $mediaLib];
    $n = (int)($t['nvars'] ?? 0); $specs = wa_camp_vars_norm(json_decode((string)$r['vars'], true) ?: [], $n); $used = [];
    $vals = $n > 0 ? wa_camp_resolve_vars($pdo, $n, $specs, $c, (string)$r['name'], (int)$r['id'], $used) : [];
    $body = trim(wa_tpl_shown($t, $vals)); if ($body === '') return null;
    $btn = []; foreach ((array)($t['buttons'] ?? []) as $b) if (is_array($b) && strtoupper((string)($b['type'] ?? '')) === 'QUICK_REPLY' && trim((string)($b['text'] ?? '')) !== '') $btn[] = mb_substr(trim((string)$b['text']), 0, 20);
    if (!$btn) $btn = ['I want to order', 'Show perfume list'];
    $img = (int)$r['media_lib_id'] > 0 ? (int)$r['media_lib_id'] : (strtoupper((string)($t['header_format'] ?? '')) === 'IMAGE' ? (int)($t['header_lib_id'] ?? 0) : 0);
    return ['body' => $body, 'btn' => array_slice($btn, 0, 3), 'img' => $img];
}
function wr7_reply_send(PDO $pdo, array $c, array $rb): array
{
    if (function_exists('wa_send_buttons')) { try { $r = wa_send_buttons($pdo, $c, (string)$rb['body'], (array)$rb['btn'], 'offer', 0, (int)$rb['img']); if (!empty($r[0])) return $r; } catch (Throwable $e) { } }
    return wa_send_text($pdo, $c, (string)$rb['body'], 'offer', 0);
}

}   // function_exists guard

/** ⏻ The OLD follow-up modules (owner, 4 Dec 2026: "the 7-Day Lineup is on, so the utility modules A B C D should be switched off - give a button"). One switch each and one for all, on the Campaigns page.
 *  Module A (the campaigns, with its utility re-send) is NOT one of them: the 7-Day Round and the Lineup send through it, and its re-send is the rule "marketing fails -> utility".
 *  key => [label, what it does, setting, value when off, value when on]. */
if (!function_exists('wr7_oldmods')) {
function wr7_oldmods(): array
{
    return [
        'modb' => ['Module B', 'Utility follow-up to people whose marketing failed (asked in 90 days or ordered in 180).', 'wa_ru_on', '0', '1'],
        'modc' => ['Module C', 'One utility message to people whose marketing failed and who never wrote.', 'wa_rc_on', '0', '1'],
        'cold' => ['Cold funnel', 'Utility messages to people who got our message but never wrote.', 'wcd_mode', 'off', 'live'],
        'rec' => ['Second try from another number', 'A failed campaign message sent again from a different number.', 'wa_rec_on', '0', '1'],
    ];
}
function wr7_oldmods_state(PDO $pdo): array
{
    $o = []; foreach (wr7_oldmods() as $k => $m) { $v = (string)setting_get($pdo, $m[2], $m[4]); if ($v === '') $v = $m[4]; $o[] = ['key' => $k, 'label' => $m[0], 'what' => $m[1], 'on' => $v !== $m[3]]; }
    $by = json_decode((string)setting_get($pdo, 'wa_oldmods_by', ''), true); return ['mods' => $o, 'by' => is_array($by) ? $by : null];
}
/** Switch some old modules OFF or back ON. OFF remembers the value it had (the Cold funnel's 'dry' comes back as 'dry'); ON lifts the module's own pause like its own switch does. */
function wr7_oldmods_set(PDO $pdo, array $keys, bool $on, string $who): array
{
    $M = wr7_oldmods(); $prev = json_decode((string)setting_get($pdo, 'wa_oldmods_prev', ''), true); if (!is_array($prev)) $prev = []; $done = [];
    foreach ($keys as $k) {
        if (!isset($M[$k])) continue; $m = $M[$k]; $cur = (string)setting_get($pdo, $m[2], $m[4]); if ($cur === '') $cur = $m[4];
        if (!$on) { if ($cur !== $m[3]) $prev[$k] = $cur; setting_set($pdo, $m[2], $m[3]); }
        else { $back = (string)($prev[$k] ?? $m[4]); if ($back === '' || $back === $m[3]) $back = $m[4]; setting_set($pdo, $m[2], $back); unset($prev[$k]);
            if ($k === 'modb') setting_set($pdo, 'wa_ru_pause_until', '0'); if ($k === 'rec') setting_set($pdo, 'wa_rec_pause_until', '0'); }   // the same as the module's own ON switch
        $done[] = $m[0];
    }
    setting_set($pdo, 'wa_oldmods_prev', json_encode($prev));
    if ($done) { setting_set($pdo, 'wa_oldmods_by', json_encode(['by' => $who, 'at' => date('Y-m-d H:i:s'), 'what' => ($on ? 'ON: ' : 'OFF: ') . implode(', ', $done)])); if (function_exists('wa_log')) wa_log($pdo, 'engine', true, 'old modules ' . ($on ? 'ON' : 'OFF') . ': ' . implode(', ', $done) . ' (by ' . $who . ')'); }
    return wr7_oldmods_state($pdo);
}
}

// ------------------------------------------------------------------------------------------------------------------ router
$__wr7 = (string)($action ?? ($_GET['action'] ?? ''));
if (in_array($__wr7, ['wa.r7_get', 'wa.r7_save', 'wa.r7_count', 'wa.r7_start', 'wa.r7_mode', 'wa.r7_plan_del', 'wa.r7_plan_now', 'wa.r7_plan_at', 'wa.r7_ln_plan', 'wa.r7_np_preview', 'wa.r7_msg', 'wa.oldmods', 'wa.oldmods_set', 'wa.r7_roff'], true)) {
    $isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'; $auth = require_auth();
    if (!function_exists('wa_tables') || !wa_tables($pdo)) json_response(['error' => 'Storage is not available.'], 500);
    if (function_exists('wa_more_tables')) { try { wa_more_tables($pdo); } catch (Throwable $e) { } }
    wa_guard_admin($pdo, $auth);
    if ($__wr7 === 'wa.r7_get') json_response(['ok' => true] + wr7_overview($pdo));
    if ($__wr7 === 'wa.oldmods') json_response(['ok' => true] + wr7_oldmods_state($pdo));   // ⏻ the old modules' switches (Campaigns page)
    if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
    $in = json_input();
    if ($__wr7 === 'wa.oldmods_set') {   // POST {key, on} or {all: 1, on}
        $nm = function_exists('employee_names_by_id') ? employee_names_by_id($pdo) : []; $me0 = (int)($auth['employee_id'] ?? 0);
        $keys = !empty($in['all']) ? array_keys(wr7_oldmods()) : [(string)($in['key'] ?? '')]; if (!array_filter($keys, function ($k) { return isset(wr7_oldmods()[$k]); })) json_response(['error' => 'Unknown module.'], 422);
        json_response(['ok' => true] + wr7_oldmods_set($pdo, $keys, !empty($in['on']), (string)($nm[$me0] ?? ('#' . $me0))));
    }
    if ($__wr7 === 'wa.r7_mode') {   // 🖐 the ONE switch of the 2-module mode: on = the lineup is the short one (5 days, utility), off = the long lineup as before (what was cancelled meanwhile stays cancelled)
        $on = !empty($in['on']); $was = wr7_short_days($pdo);
        if ($on && empty($in['sure'])) json_response(['error' => 'Confirm the switch first.', 'need' => 'sure'], 409);
        setting_set($pdo, 'wl_max_days', $on ? '5' : '0'); setting_set($pdo, 'wl_max_days_at', date('Y-m-d H:i') . ($on ? ' on' : ' off')); if ($on && $was <= 0) setting_set($pdo, 'wl_short_tot', '');
        setting_set($pdo, 'wa_r7_count_ask', '1');   // the audience numbers change with it
        if (function_exists('wa_log')) wa_log($pdo, 'engine', true, '2-module mode ' . ($on ? 'ON: the lineup is 5 days of utility messages; everybody else is in the 7-Day Round' : 'OFF: the long lineup again') . ' (by #' . (int)($auth['employee_id'] ?? 0) . ')');
        json_response(['ok' => true] + wr7_overview($pdo));
    }
    if ($__wr7 === 'wa.r7_roff') {   // 🎁 the offer message that goes on the spot to whoever answers a UTILITY message started from this page (0 = none: the usual price offer)
        $v = (int)($in['camp'] ?? 0);
        if ($v < 0) { $ok = false; foreach (wr7_tpls($pdo, true) as $x) if ((int)$x['id'] === -$v && !empty($x['ok'])) $ok = true; if (!$ok) json_response(['error' => 'This message cannot be sent by itself (not approved, or it needs fill-ins) - choose another.'], 422); }
        elseif ($v > 0) { $q = $pdo->prepare("SELECT COUNT(*) FROM wa_campaigns WHERE id = ?"); $q->execute([$v]); if (!(int)$q->fetchColumn()) json_response(['error' => 'Campaign not found.'], 404); }
        setting_set($pdo, 'wa_r7_roff', (string)$v); json_response(['ok' => true] + wr7_overview($pdo));
    }
    if ($__wr7 === 'wa.r7_count') { setting_set($pdo, 'wa_r7_count_ask', '1'); json_response(['ok' => true]); }
    if ($__wr7 === 'wa.r7_ln_plan') {   // 🗓 one cell of the Lineup plan, or a day back to the suggestion; answers with the plan only (light)
        if (isset($in['np_step'])) { $st = (int)$in['np_step']; if ($st < 10 || $st > 1000) json_response(['error' => 'The step must be between Rs 10 and Rs 1,000.'], 422); setting_set($pdo, 'wa_np_step', (string)$st); json_response(['ok' => true, 'np_step' => $st]); }
        $er = wr7_ln_plan_set($pdo, $in, (int)($auth['employee_id'] ?? 0)); if ($er !== null) json_response(['error' => $er], 422);
        json_response(['ok' => true, 'lnplan' => wr7_ln_plan($pdo, wr7_tpls($pdo))]);
    }
    if ($__wr7 === 'wa.r7_msg') { $mv = wr7_msg_view($pdo, (int)($in['camp'] ?? 0), (string)($in['p'] ?? ''), (string)($in['type'] ?? '')); if (isset($mv['err'])) json_response(['error' => $mv['err']], 404); json_response(['ok' => true, 'm' => $mv]); }
    if ($__wr7 === 'wa.r7_np_preview') json_response(['ok' => true] + wr7_np_preview($pdo, (string)($in['type'] ?? ''), (int)($in['day'] ?? -1)));
    if ($__wr7 === 'wa.r7_plan_del') {   // ⏰ take a timed start back (only one that still waits)
        $id = (string)($in['id'] ?? ''); $ok = false; foreach (wr7_plan($pdo) as $e) if ((string)($e['id'] ?? '') === $id && (string)($e['st'] ?? '') === 'wait') $ok = true;
        if (!$ok) json_response(['error' => 'This timed start is not waiting any more (it started, or was taken back).'], 409);
        wr7_plan_drop($pdo, $id); json_response(['ok' => true] + wr7_overview($pdo));
    }
    if ($__wr7 === 'wa.r7_plan_now') {   // ▶ start a waiting timed start AT ONCE (the people of this moment), whatever its time was
        $id = (string)($in['id'] ?? ''); $now = time(); $plan = wr7_plan($pdo); $hit = -1;
        foreach ($plan as $i => $e) if ((string)($e['id'] ?? '') === $id && (string)($e['st'] ?? '') === 'wait') $hit = $i;
        if ($hit < 0) json_response(['error' => 'This timed start is not waiting any more (it started, or was taken back).'], 409);
        $held = wr7_held($pdo); if ($held !== '' && empty($in['force'])) json_response(['error' => $held, 'need' => 'force'], 409);
        $plan[$hit]['at'] = $now; if ($held !== '') $plan[$hit]['force'] = 1; wr7_plan_save($pdo, $plan);
        $ran = []; try { $ran = wr7_plan_run($pdo, $now, 40); } catch (Throwable $e) { }
        $st = ''; foreach ($ran as $r) if ((string)$r[0] === $id) $st = (string)$r[1];
        json_response(['ok' => true, 'ran' => $st] + wr7_overview($pdo));
    }
    if ($__wr7 === 'wa.r7_plan_at') {   // 🕒 change the time of a waiting timed start
        $id = (string)($in['id'] ?? ''); $atS = trim((string)($in['at'] ?? '')); $now = time();
        if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $atS) || !($atTs = (int)strtotime($atS . ':00'))) json_response(['error' => 'The start time is not readable.'], 422);
        if ($atTs <= $now + 90 || $atTs > $now + 4 * 86400) json_response(['error' => 'Choose a time between a few minutes and 4 days ahead.'], 422);
        $plan = wr7_plan($pdo); $hit = -1; foreach ($plan as $i => $e) if ((string)($e['id'] ?? '') === $id && (string)($e['st'] ?? '') === 'wait') $hit = $i;
        if ($hit < 0) json_response(['error' => 'This timed start is not waiting any more (it started, or was taken back).'], 409);
        $plan[$hit]['at'] = $atTs; wr7_plan_save($pdo, $plan); json_response(['ok' => true] + wr7_overview($pdo));
    }
    if ($__wr7 === 'wa.r7_save') {
        $old = json_decode((string)setting_get($pdo, 'wa_r7_cfg', ''), true); if (!is_array($old)) $old = [];
        setting_set($pdo, 'wa_r7_cfg', json_encode(['skip_lineup' => empty($in['skip_lineup']) ? 0 : 1, 'src' => (string)($old['src'] ?? 'contacts')]));
        json_response(['ok' => true] + wr7_overview($pdo));
    }
    // wa.r7_start: the owner starts ONE campaign - for the parts he chose x the day he looks at, or (kind 'new') for the new customers of the days he ticked
    $S = wr7_segs(); $from = (int)($in['camp'] ?? 0); $now = time(); $biz = wr7_bizdate($pdo, $now); $kind = in_array((string)($in['kind'] ?? ''), ['new', 'ln'], true) ? (string)$in['kind'] : 'round'; $lab = []; $types = []; $lnDays = [];
    if ($kind === 'new') {
        $part = 0; $dates = array_values(array_unique(array_filter(array_map('strval', (array)($in['files'] ?? [])), function ($b) { return preg_match('/^import_[a-z0-9]{4,10}_[0-9]{4}$/', $b) === 1; })));
        if (!$dates) json_response(['error' => 'Tick at least one inserted file.'], 422); if (count($dates) > 30) json_response(['error' => 'At most 30 files in one campaign - start a second one for the others.'], 422);
        $keys = array_map(function ($b) { return 'imp:' . $b; }, $dates); foreach ($dates as $b) $lab['imp:' . $b] = 'Inserted file ' . substr($b, 7);
    } elseif ($kind === 'ln') {
        $T7 = wr7_ln_types(); $part = 0; $types = array_values(array_unique(array_filter(array_map('strval', (array)($in['types'] ?? [])), function ($k) use ($T7) { return isset($T7[$k]); })));
        $lnDays = array_values(array_unique(array_filter(array_map('intval', (array)($in['days'] ?? [])), function ($d) { return $d >= 0 && $d < 30; }))); sort($lnDays);
        if (!$types) json_response(['error' => 'Choose a campaign for at least one type.'], 422);
        $step = (string)($in['step'] ?? '');   // 🪜 one step of the ladder of ONE type
        if ($step !== '' && (count($types) !== 1 || !preg_match('/^(0|-?[0-9]{1,9}(>-?[0-9]{1,9}){0,8})$/', $step))) json_response(['error' => 'A step of the ladder is started for one type at a time.'], 422);
        $sc = ($lnDays ? implode('.', $lnDays) : 'all') . ($step !== '' ? ':' . $step : ''); $keys = array_map(function ($k) use ($sc) { return 'ln:' . $k . ':' . $sc; }, $types); foreach ($types as $k) $lab['ln:' . $k . ':' . $sc] = 'Lineup · ' . $T7[$k] . ($step !== '' ? ' · 🪜 ' . wr7_lad_label($pdo, $step) : '');
    } else {
        $keys = array_values(array_unique(array_filter(array_map('strval', (array)($in['segs'] ?? [])), function ($k) use ($S) { return isset($S[$k]); })));
        $part = (int)($in['day'] ?? 0); if ($part < 1 || $part > 7) $part = wr7_part($biz);
        if (!$keys) json_response(['error' => 'Choose a campaign for at least one part.'], 422);
        foreach ($keys as $k) $lab[$k] = $S[$k][0];
    }
    if ($from === 0) json_response(['error' => 'Choose the campaign or the pre-made message to send.'], 422);
    $pl = trim((string)($in['p'] ?? '')); $pl = $pl === '' ? '' : (function_exists('wa_camp_clean_var') ? wa_camp_clean_var($pl, 300) : mb_substr((string)preg_replace('/\s+/u', ' ', $pl), 0, 300));   // the line for {{2}}
    if ($from < 0) { $tp = null; foreach (wr7_tpls($pdo, true) as $x) if ((int)$x['id'] === -$from) $tp = $x; if (!$tp) json_response(['error' => 'This pre-made message is not approved by Meta (or was deleted) - choose another.'], 422);
        if ((int)$tp['nvars'] < 2) $pl = ''; if (!$tp['ok'] && !(!empty($tp['p2']) && $pl !== '')) json_response(['error' => '“' . $tp['name'] . '”: ' . $tp['why'] . '.'], 422); }
    else $pl = '';
    // 🎁 the offer message chosen beside a UTILITY message (goes on the spot to whoever answers it); a 2-fill-in price message gets 🤖 his next price in {{2}}
    $roff = (int)($in['roff'] ?? 0);
    if ($roff < 0) { $ok = false; foreach (wr7_tpls($pdo) as $x) if ((int)$x['id'] === -$roff && (!empty($x['ok']) || (!empty($x['p2']) && !empty($x['px'])))) $ok = true; if (!$ok) json_response(['error' => 'The offer message cannot be sent by itself (not approved, or it needs fill-ins) - choose another.'], 422); }
    elseif ($roff > 0) { $q = $pdo->prepare("SELECT COUNT(*) FROM wa_campaigns WHERE id = ?"); $q->execute([$roff]); if (!(int)$q->fetchColumn()) $roff = 0; }
    $held = wr7_held($pdo); if ($held !== '' && empty($in['force'])) json_response(['error' => $held, 'need' => 'force'], 409);
    $log = json_decode((string)setting_get($pdo, 'wa_r7_log', ''), true); if (!is_array($log)) $log = [];
    if (empty($in['again'])) { $dup = []; foreach ($log as $x) if ((string)($x['d'] ?? '') === $biz && (int)($x['part'] ?? 0) === $part && (string)($x['st'] ?? '') === 'done') foreach ((array)($x['segs'] ?? []) as $k) if (in_array((string)$k, $keys, true)) $dup[(string)$k] = $lab[(string)$k];
        if ($dup) json_response(['error' => 'Already sent in this sales day: ' . implode(' · ', array_slice(array_values($dup), 0, 4)) . (count($dup) > 4 ? ' …' : ''), 'need' => 'again'], 409); }
    $job = ['kind' => $kind, 'camp' => $from, 'by' => (int)($auth['employee_id'] ?? 0), 'keys' => $keys, 'segs' => $kind === 'round' ? $keys : [], 'part' => $part, 'files' => $kind === 'new' ? $dates : [], 'types' => $types, 'days' => $lnDays, 'p' => $pl, 'step' => $kind === 'ln' ? $step : '', 'roff' => $roff];   // 🎁 the offer on reply chosen beside the utility message
    // ⏰ a start time was chosen: nothing is made now - the minute job makes the campaign at that time, with the people of that moment
    $atS = trim((string)($in['at'] ?? ''));
    if ($atS !== '') {
        if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $atS) || !($atTs = (int)strtotime($atS . ':00'))) json_response(['error' => 'The start time is not readable.'], 422);
        if ($atTs > $now + 4 * 86400) json_response(['error' => 'A start time can be at most 4 days ahead.'], 422);
        if ($atTs > $now + 90) {
            $plan = wr7_plan($pdo); if (count($plan) >= 300) json_response(['error' => 'Too many timed starts are waiting - take some back first.'], 422);
            if (empty($in['again'])) foreach ($plan as $e) if ((string)($e['st'] ?? '') === 'wait' && (int)($e['part'] ?? 0) === $part && date('Y-m-d', (int)$e['at'] - 36000) === date('Y-m-d', $atTs - 36000) && array_intersect(array_map('strval', (array)($e['keys'] ?? [])), $keys))
                json_response(['error' => 'A timed start for ' . implode(' · ', array_slice(array_values(array_intersect_key($lab, array_flip(array_intersect(array_map('strval', (array)$e['keys']), $keys)))), 0, 3)) . ' already waits in that sales day (' . date('j M H:i', (int)$e['at']) . ').', 'need' => 'again'], 409);
            $cnm = wr7_src_name($pdo, $from); if ($cnm === null) json_response(['error' => ($from < 0 ? 'Pre-made message #' . -$from : 'Campaign #' . $from) . ' was not found.'], 422);
            $what = implode(' · ', array_slice(array_values($lab), 0, 3)) . (count($lab) > 3 ? ' + ' . (count($lab) - 3) . ' more' : '') . ($kind === 'round' ? ' · day ' . $part : '') . ($kind === 'ln' && $lnDays ? ' · last message ' . implode(',', $lnDays) . ' day(s) ago' : '');
            $e = $job + ['id' => substr(md5(uniqid((string)mt_rand(), true)), 0, 10), 'at' => $atTs, 'st' => 'wait', 'what' => mb_substr($what, 0, 200), 'cname' => mb_substr((string)$cnm . ($pl !== '' ? ' · ' . ($pl === '@price' ? '🤖 his next price' : $pl) : ''), 0, 120), 'by' => (int)($auth['employee_id'] ?? 0), 'made' => date('Y-m-d H:i', $now), 'force' => $held !== '' ? 1 : 0, 'again' => empty($in['again']) ? 0 : 1];
            $plan[] = $e; wr7_plan_save($pdo, $plan);
            json_response(['ok' => true, 'planned' => ['at' => date('Y-m-d H:i', $atTs), 'what' => $e['what']]] + wr7_overview($pdo));
        }
    }
    if (function_exists('wa_lock') && !wa_lock($pdo, 'r7make', 300)) json_response(['error' => 'Another campaign of the Round is being made right now. Try again in a minute.'], 409);
    @ignore_user_abort(true); @set_time_limit(300);
    try { $r = wr7_job_make($pdo, $job, $biz, $now); } catch (Throwable $e) { $r = ['st' => 'error', 'note' => mb_substr($e->getMessage(), 0, 160)]; }
    setting_set($pdo, 'wa_lock_r7make', '0');
    wr7_log_add($pdo, ['d' => $biz, 'segs' => $keys, 'part' => $part, 'at' => date('H:i'), 'by' => (int)($auth['employee_id'] ?? 0)] + $r);
    if ($r['st'] === 'error') json_response(['error' => 'Not started: ' . (string)($r['note'] ?? '')], 422);
    json_response(['ok' => true, 'made' => $r] + wr7_overview($pdo));
}
