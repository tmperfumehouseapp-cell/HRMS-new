<?php
/**
 * 🚦 DOWN WATCH — Sales → Live → Queries: one small chip per salesperson, TODAY's conversion against his OWN last 5 working days (owner, 1 Dec).
 * Loaded by api.php only for  dw.*  actions (keep this file in the SAME folder as api.php).
 *
 *   dw.board  GET  ?date=YYYY-MM-DD   (whoever may open the Queries page)
 *     → { day, today, window: [from, to], days, team: { c5, c20, c30, s5, s20 }, best: { c20, ids20, c5, ids5, s20, sids20, s5, sids5 }, people: { id: { … } }, watch_n }
 *       conversion here = ALL orders ÷ the queries that count, in %: every fresh query + the campaign / community queries that are REAL
 *       (the customer shows a wish to buy, or an order came, or it was given by hand — see dw_msg_class; feedback taps, "not now", only "ok / yes" and order-status questions are left out)
 *       real: { today: { id: { cq: all campaign queries of the day, real: the ones that count } }, pending: older ones not read yet } — null before the WhatsApp Sales cut-over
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
 * Today's orders and fresh queries are NOT here: the page already has them (ct.tower). Nothing is written except those saved day rows and wq_real
 * (one small row per campaign query: what the customer said). No other count of the HRMS reads wq_real. PHP 7.4 safe.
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

// ------------------------------------------------------------------------------------------------------------------ 🧹 which campaign / community queries are REAL (owner, 1 Dec)
// A reply to a campaign or a community message counts as a query only when the customer shows a wish to buy. Not counted: a feedback / rating tap, "Not now" / "Stop" / "No",
// only "ok / hi / yes / thanks", an order-status question, and a customer who had written before and comes back by himself with no campaign of ours in the 24 hours before.
// It ALWAYS counts when an order came from it, or when somebody gave it to the person by hand. Fresh queries (Meta ad, new) all count, as before.
// Used ONLY by this strip: every other count of the HRMS stays as it is.

/** One customer message → 'buy' (shows a wish to buy) | 'after' (order status / return) | 'fb' (feedback or rating) | 'no' (not now / stop) | 'ack' (only ok / hi / yes) . */
function dw_msg_class(string $mtype, string $body): string
{
    if (in_array($mtype, ['image', 'video', 'audio', 'document', 'location', 'contacts', 'order'], true)) return 'buy';      // a photo, a voice note, a cart: he is asking for something
    $t = mb_strtolower(trim($body));
    $t = (string)preg_replace('/[^\p{L}\p{N}\s\']/u', ' ', $t); $t = trim((string)preg_replace('/\s+/u', ' ', $t));
    if ($t === '' || in_array($mtype, ['reaction', 'sticker', 'unsupported'], true)) return 'ack';
    if (preg_match('/(tracking|track my|track order|where is my order|order status|order id|order no|\bawb\b|kab aayega|kab tak aayega|kab milega|nahi mila|not received|refund|return|replace|damaged|leak|wrong (item|product)|cancel my order|order kaha|parcel|already ordered)/u', $t)) return 'after';
    if (preg_match('/(feedback|experience|review|\bstars?\b|could be better|theek thaak|thik thak|bahut badhiya|bahut achha|bahut acha|achha nahi|acha nahi|kharab|all good|sab badhiya|\d ya kam|ek dikkat|dikkat thi)/u', $t)) return 'fb';
    if (preg_match('/^(very good|good|nice|great|super|awesome|best|excellent|\d|\d (theek|thik|kharab|bahut achha|achha))$/u', $t)) return 'fb';
    if (preg_match('/(order|price|rate|kitna|kitne|kitni|chahiye|\bwant|\bneed|\bbuy|\bbook|send|bhej|dikha|dekhna|\bshow|detail|\blist|combo|offer|\bdeal|size|\bml\b|\d\s*ml|\bcod\b|\bpay|\bupi\b|available|stock|\bmen\b|women|ladies|gents|fragrance|perfume|attar|surprise|call me|help|batao|bataiye|reveal|select|popular|discount|free|gift)/u', $t)
        && !preg_match('/^(nahi chahiye|nahin chahiye|no need|not required|na joiye|nathi joitu)$/u', $t)) return 'buy';
    if (preg_match('/^(no+|nope|nahi+|nahin|nai|na+|not interested|no thanks?|no thank you|stop|unsubscribe|band karo|band kro|no more|not now|abhi nahi|abhi nahin|nahi chahiye|nahin chahiye|mat bhejo|don\'?t (send|message|msg)|block|later|baad me|baad mein|no need|not required|nathi joitu|nathi|na joiye)$/u', $t)) return 'no';
    if (preg_match('/^(ok+|okay+|okk+|k+|yes+|yess|ya+|yeah|yep|haa*n*|han|ha+|hmm+|hm+|ji+|jee|thanks?|thank ?you|thx|tq|ty|wow|hi+|hello+|hey+|hlo|hlw|namaste|jai shree krishna|jsk|gm|good morning|good evening|good night|welcome|sure|fine|done|theek hai|thik hai|accha|acha|achha|oh+|ohk|ok ?ji|ok ?sir|yes ?sir|ha ?ji|haan ?ji|ji ?ha+n?|sir|bhai|mam|madam)$/u', $t)) return 'ack';
    return mb_strlen($t) >= 3 ? 'buy' : 'ack';      // any other sentence is taken as a real question (never throw a real inquiry away)
}
/** All the customer's messages of one query → the class of the query: one buying message makes it 'buy'; else after > fb > no > ack; '' = no message found. */
function dw_query_class(array $msgs): string
{
    $rank = ['buy' => 5, 'after' => 4, 'fb' => 3, 'no' => 2, 'ack' => 1]; $best = '';
    foreach ($msgs as $m) { $c = dw_msg_class((string)($m['mtype'] ?? 'text'), (string)($m['body'] ?? '')); if ($best === '' || $rank[$c] > $rank[$best]) $best = $c; if ($best === 'buy') break; }
    return $best;
}
function dw_real_table(PDO $pdo): bool
{
    static $ok = null; if ($ok !== null) return $ok;
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS wq_real (query_id INT NOT NULL PRIMARY KEY, cls VARCHAR(8) NOT NULL DEFAULT '', hand TINYINT NOT NULL DEFAULT 0, at DATETIME NOT NULL)"); $ok = true; }
    catch (Throwable $e) { error_log('dw_real_table: ' . $e->getMessage()); $ok = false; }
    return $ok;
}
/**
 * Reads the campaign / community queries opened in [$from, $to) that were not read yet (or got a new customer message since), newest first, until $deadline or $max.
 * Writes one small row per query (wq_real: what the customer said; and in "hand": 1 = somebody gave it by hand, 2 = a returning customer who came back by himself, 4 = read with these rules). Returns how many it read.
 */
function dw_real_fill(PDO $pdo, string $from, string $to, float $deadline, int $max = 6000): int
{
    if (!dw_real_table($pdo)) return 0; $n = 0;
    try {
        $q = $pdo->prepare("SELECT q.id, q.phone, q.opened_at, q.emp_id FROM wa_queries q JOIN wq_qtype t ON t.query_id = q.id AND t.type IN ('campaign', 'community') LEFT JOIN wq_real r ON r.query_id = q.id
            WHERE q.opened_at >= ? AND q.opened_at < ? AND q.emp_id > 0 AND (r.query_id IS NULL OR r.hand < 4 OR (q.last_in_at IS NOT NULL AND q.last_in_at > r.at)) ORDER BY q.id DESC LIMIT " . (int)$max);      // hand < 4 = read before the "came back by himself" rule: read once more
        $q->execute([$from, $to]); $rows = $q->fetchAll(PDO::FETCH_ASSOC); if (!$rows) return 0;
        $m = $pdo->prepare("SELECT mtype, body FROM wa_messages WHERE phone = ? AND dir = 'in' AND ts >= ? AND ts < ? ORDER BY id LIMIT 40");
        $h = $pdo->prepare("SELECT 1 FROM wa_assign_log WHERE phone = ? AND to_emp = ? AND at >= ? AND at < ? AND how IN ('manual', 'transfer', 'added') AND by_emp <> to_emp LIMIT 1");      // given by somebody else, by hand (a person taking a chat himself is not "given")
        // 🔁 owner (1 Dec): a customer who had written before and comes back BY HIMSELF — no template of ours (campaign, follow-up, win-back, a person's template) reached him in the 24 hours before — is not a new query.
        //    An order-update template does not count as a campaign. A customer who never wrote before is not touched by this.
        $pv = $pdo->prepare("SELECT 1 FROM wa_messages WHERE phone = ? AND dir = 'in' AND ts < ? LIMIT 1");
        $tp = $pdo->prepare("SELECT 1 FROM wa_messages WHERE phone = ? AND dir = 'out' AND mtype = 'template' AND status <> 'failed' AND who <> 'order' AND ts >= ? AND ts < ? LIMIT 1");
        $w = $pdo->prepare("REPLACE INTO wq_real (query_id, cls, hand, at) VALUES (?, ?, ?, ?)");
        foreach ($rows as $r) {
            $o = (int)strtotime((string)$r['opened_at']); $a = date('Y-m-d H:i:s', $o - 120); $b = date('Y-m-d H:i:s', $o + 86400);
            $m->execute([$r['phone'], $a, $b]); $cls = dw_query_class($m->fetchAll(PDO::FETCH_ASSOC));
            $hand = 0; try { $h->execute([$r['phone'], (int)$r['emp_id'], $a, $b]); $hand = $h->fetchColumn() ? 1 : 0; } catch (Throwable $e) { }
            $own = 0; try { $pv->execute([$r['phone'], $a]); if ($pv->fetchColumn()) { $tp->execute([$r['phone'], date('Y-m-d H:i:s', $o - 86400), date('Y-m-d H:i:s', $o + 60)]); if (!$tp->fetchColumn()) $own = 1; } } catch (Throwable $e) { $own = 0; }
            $w->execute([(int)$r['id'], $cls, 4 + ($hand ? 1 : 0) + ($own ? 2 : 0), date('Y-m-d H:i:s')]); $n++;      // hand holds three marks: 1 = given by hand · 2 = came back by himself · 4 = read with these rules
            if (microtime(true) > $deadline) break;
        }
    } catch (Throwable $e) { error_log('dw_real_fill: ' . $e->getMessage()); }
    return $n;
}
/**
 * Campaign / community queries opened in [$from, $to), per holder: [emp => [all, real, not read yet]].
 * real = an order came from the query, OR it was given by hand, OR the customer showed a wish to buy and did not simply come back by himself (see dw_real_fill).
 * A query not read yet counts as real until it is read; "not read yet" also counts the rows read before the come-back rule. null = cannot be worked out here.
 */
function dw_real_counts(PDO $pdo, string $from, string $to): ?array
{
    if (!dw_real_table($pdo)) return null;
    try {
        $q = $pdo->prepare("SELECT q.emp_id e, COUNT(*) n, SUM(CASE WHEN r.query_id IS NULL OR r.hand < 4 THEN 1 ELSE 0 END) pend,
                SUM(CASE WHEN r.query_id IS NULL OR (r.hand & 1) = 1 OR COALESCE(s.orders, 0) > 0 OR (r.cls = 'buy' AND (r.hand & 2) = 0) THEN 1 ELSE 0 END) rl
            FROM wa_queries q JOIN wq_qtype t ON t.query_id = q.id AND t.type IN ('campaign', 'community') LEFT JOIN wq_real r ON r.query_id = q.id LEFT JOIN wq_qstat s ON s.query_id = q.id
            WHERE q.opened_at >= ? AND q.opened_at < ? AND q.emp_id > 0 GROUP BY q.emp_id");
        $q->execute([$from, $to]); $o = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(int)$r['e']] = [(int)$r['n'], (int)$r['rl'], (int)$r['pend']];
        return $o;
    } catch (Throwable $e) { error_log('dw_real_counts: ' . $e->getMessage()); return null; }
}
/**
 * 📥 The whole team's day in a few numbers (owner, 1 Dec): how many NEW queries came (Meta ad / new / other: not a campaign reply), and how many customers REPLIED
 * to a campaign or community message — how many of those replies count as a query, how many still wait for a person, and how many are left out and why
 * (fb = feedback or rating · no = "not now" / "stop" · ack = only "ok / hi / yes" · after = order status · self = came back by himself · auto = a feedback tap the
 * system closed by itself, so it never became a query). The same rule as dw_real_counts. Chats nobody holds yet are counted too. null = cannot be worked out here.
 */
function dw_day_flow(PDO $pdo, string $from, string $to): ?array
{
    if (!dw_real_table($pdo)) return null;
    $o = ['fresh' => 0, 'fresh_wait' => 0, 'replies' => 0, 'counted' => 0, 'wait' => 0, 'out' => 0, 'why' => ['fb' => 0, 'no' => 0, 'ack' => 0, 'after' => 0, 'self' => 0, 'auto' => 0]];
    try {
        $q = $pdo->prepare("SELECT COUNT(*) n, COALESCE(SUM(CASE WHEN q.emp_id > 0 THEN 0 ELSE 1 END), 0) w FROM wa_queries q LEFT JOIN wq_qtype t ON t.query_id = q.id
            WHERE q.opened_at >= ? AND q.opened_at < ? AND COALESCE(t.type, 'unclear') NOT IN ('campaign', 'community')");
        $q->execute([$from, $to]); $r = $q->fetch(PDO::FETCH_ASSOC); $o['fresh'] = (int)($r['n'] ?? 0); $o['fresh_wait'] = (int)($r['w'] ?? 0);
        /* owner 2 Dec 2026: "everything that is not a useless reply must count" - a reply nobody holds yet was put in 'waiting' whatever it said (278 of 600). Now the same rule as the given ones: a useless reply (feedback, not now, only ok, order status) is left out even when nobody holds it, every other reply counts as a query, and 'wait' only says how many of the counted ones are still waiting for a person. */
        $q = $pdo->prepare("SELECT CASE WHEN r.query_id IS NULL OR (r.hand & 1) = 1 OR COALESCE(s.orders, 0) > 0 OR (r.cls = 'buy' AND (r.hand & 2) = 0) THEN 'real'
                WHEN r.cls = 'buy' THEN 'self' ELSE r.cls END k, COUNT(*) n,
                COALESCE(SUM(CASE WHEN q.emp_id <= 0 AND (r.query_id IS NULL OR (r.hand & 1) = 1 OR COALESCE(s.orders, 0) > 0 OR (r.cls = 'buy' AND (r.hand & 2) = 0)) THEN 1 ELSE 0 END), 0) w
            FROM wa_queries q JOIN wq_qtype t ON t.query_id = q.id AND t.type IN ('campaign', 'community') LEFT JOIN wq_real r ON r.query_id = q.id LEFT JOIN wq_qstat s ON s.query_id = q.id
            WHERE q.opened_at >= ? AND q.opened_at < ? GROUP BY k");
        $q->execute([$from, $to]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $k = (string)$r['k']; $n = (int)$r['n']; $o['replies'] += $n;
            if ($k === 'real') { $o['counted'] += $n; $o['wait'] += (int)($r['w'] ?? 0); }
            else { $o['out'] += $n; $o['why'][isset($o['why'][$k]) && $k !== 'auto' ? $k : 'ack'] += $n; }      // a reply with no words at all sits with "only ok / hi"
        }
    } catch (Throwable $e) { error_log('dw_day_flow: ' . $e->getMessage()); return null; }
    try {      // a feedback / "not now" tap the system resolved by itself: the customer replied to us, but it never became (or no longer is) a query
        $q = $pdo->prepare("SELECT COUNT(DISTINCT m.phone) FROM wa_messages m WHERE m.dir = 'sys' AND m.mtype = 'event' AND m.ts >= ? AND m.ts < ? AND m.body LIKE '✅ Resolved automatically%'
            AND NOT EXISTS (SELECT 1 FROM wa_queries q WHERE q.phone = m.phone AND q.opened_at >= ? AND q.opened_at < ?)");
        $q->execute([$from, $to, $from, $to]); $a = (int)$q->fetchColumn(); $o['why']['auto'] = $a; $o['out'] += $a; $o['replies'] += $a;
    } catch (Throwable $e) { error_log('dw_day_flow auto: ' . $e->getMessage()); }
    return $o;
}
/** The clock window of one sales day: ['Y-m-d H:i:s' start, start of the next day]. */
function dw_day_window(PDO $pdo, string $day): array
{
    $st = function (string $d) use ($pdo) { $t = '10:00'; try { if (function_exists('day_start_for')) $t = (string)day_start_for($pdo, $d); } catch (Throwable $e) { } return $d . ' ' . (preg_match('/^\d{2}:\d{2}$/', $t) ? $t : '10:00') . ':00'; };
    return [$st($day), $st(date('Y-m-d', strtotime($day . ' +1 day')))];
}

/**
 * Everybody over the $span closed days before $day. $cut = the first day campaign queries are counted like today ('' = every day).
 * A worked day = not off, and at least one order or one query. Returns [people, from, to, days read].
 */
function dw_avg(PDO $pdo, string $day, string $today, string $cut = '', int $span = 30): array
{
    $per = []; $read = 0; $budget = 3; $to = date('Y-m-d', strtotime($day . ' -1 day')); $from = date('Y-m-d', strtotime($day . ' -' . $span . ' day'));
    $td5 = 0;      // the team's line uses the last 5 closed days of the calendar
    for ($i = 1; $i <= $span; $i++) {      // newest day first, so each person's first 5 worked days are his last 5
        $d = date('Y-m-d', strtotime($day . ' -' . $i . ' day')); if ($d >= $today) continue;      // only closed days
        $rows = dw_day_rows($pdo, $d, $today, $budget); if (!$rows) continue; $read++;
        $inCut = $cut === '' || $d >= $cut; $t5 = $td5 < 5 && $inCut; if ($t5) $td5++;
        $rc = null; if ($cut !== '' && $d >= $cut) { [$wa, $wb] = dw_day_window($pdo, $d); $rc = dw_real_counts($pdo, $wa, $wb); }      // 🧹 only the campaign queries that are real (null = keep the day's own count)
        foreach ($rows as $e => $x) {
            $n = (int)($x['n'] ?? 0); $q = (int)($x['q'] ?? 0); $a = $q + ($rc !== null ? (int)($rc[(int)$e][1] ?? 0) : (int)($x['cq'] ?? 0));
            if (!empty($x['off']) || ($n <= 0 && $a <= 0)) continue; $e = (int)$e;
            if (!isset($per[$e])) $per[$e] = ['days' => 0, 'n' => 0, 's' => 0, 'q' => 0, 'qo' => 0, 'n5' => 0, 'a5' => 0, 'd5' => 0, 'n30' => 0, 'a30' => 0, 'd30' => 0, 'tn5' => 0, 'ta5' => 0, 'n20' => 0, 'a20' => 0, 'd20' => 0, 'sv5' => 0, 'sd5' => 0, 'sv3' => 0, 'sd3' => 0, 'n3' => 0, 'sv20' => 0, 'sd20' => 0, 'tsv5' => 0, 'tsd5' => 0];
            $p = &$per[$e];
            $sv = (int)($x['s'] ?? 0);
            $p['days']++; $p['n'] += $n; $p['s'] += $sv; $p['q'] += $q; $p['qo'] += (int)($x['qo'] ?? 0);
            // 💰 collection: his last 5 worked days, the last 20 closed days, and (for the team) the last 5 closed days that have rows — rupees are counted the same way on every day, so no cut-over here
            if ($p['sd5'] < 5) { $p['sv5'] += $sv; $p['sd5']++; } if ($p['sd3'] < 3) { $p['sv3'] += $sv; $p['n3'] += $n; $p['sd3']++; }   /* owner 2 Dec 2026: the ticket of the last 3 worked days */ if ($i <= 20) { $p['sv20'] += $sv; $p['sd20']++; } if ($read <= 5) { $p['tsv5'] += $sv; $p['tsd5']++; }
            if ($inCut) { $p['n30'] += $n; $p['a30'] += $a; $p['d30']++; if ($i <= 20) { $p['n20'] += $n; $p['a20'] += $a; $p['d20']++; } if ($p['d5'] < 5) { $p['n5'] += $n; $p['a5'] += $a; $p['d5']++; } if ($t5) { $p['tn5'] += $n; $p['ta5'] += $a; } }
            unset($p);
        }
    }
    $out = [];
    foreach ($per as $e => $x) {
        $out[$e] = ['days' => $x['days'], 'sales' => (int)round($x['s'] / $x['days']), 'orders' => round($x['n'] / $x['days'], 1),
            'conv' => $x['q'] >= 30 ? round($x['qo'] / $x['q'] * 100, 1) : null, 'ticket' => $x['n'] > 0 ? (int)round($x['s'] / $x['n']) : null, 'tk3' => $x['n3'] > 0 ? (int)round($x['sv3'] / $x['n3']) : null, 'n3' => (int)$x['n3'], 's3' => (int)$x['sv3'], 'watch' => 0,
            'c5' => $x['a5'] >= 30 ? round($x['n5'] / $x['a5'] * 100, 1) : null, 'q5' => $x['a5'], 'd5' => $x['d5'],
            'c30' => $x['a30'] >= 30 ? round($x['n30'] / $x['a30'] * 100, 1) : null, 'd30' => $x['d30'],
            'c20' => $x['a20'] >= 30 ? round($x['n20'] / $x['a20'] * 100, 1) : null, 'q20' => $x['a20'], 'd20' => $x['d20'],
            's5' => $x['sd5'] > 0 ? (int)round($x['sv5'] / $x['sd5']) : null, 'sd5' => $x['sd5'], 's20' => $x['sd20'] > 0 ? (int)round($x['sv20'] / $x['sd20']) : null, 'sd20' => $x['sd20'],
            'raw' => [$x['tn5'], $x['ta5'], $x['n30'], $x['a30'], $x['n20'], $x['a20'], $x['tsv5'], $x['tsd5'], $x['sv20'], $x['sd20']]];      // for the team line (dw_team), taken off before the answer goes out
    }
    return [$out, $from, $to, $read];
}

/** 📅 owner 5 Dec 2026: the last closed days (3) of everybody — [collection, orders, queries that count] per person per day — for the "last 4 days" block under the board (today is added by the page itself). Same day rows and the same real-campaign-query rule as dw_avg. */
function dw_last_days(PDO $pdo, string $day, string $today, string $cut, int $n = 3): array
{
    $days = []; $rows = []; $budget = 3;
    for ($i = 1; count($days) < $n && $i <= 10; $i++) {
        $d = date('Y-m-d', strtotime($day . ' -' . $i . ' day')); if ($d >= $today) continue;
        $r = dw_day_rows($pdo, $d, $today, $budget); if (!$r) continue;
        $rc = null; if ($cut !== '' && $d >= $cut) { [$wa, $wb] = dw_day_window($pdo, $d); $rc = dw_real_counts($pdo, $wa, $wb); }
        $days[] = $d;
        foreach ($r as $e => $x) { $nn = (int)($x['n'] ?? 0); $q = (int)($x['q'] ?? 0); $s = (int)($x['s'] ?? 0); $a = $q + ($rc !== null ? (int)($rc[(int)$e][1] ?? 0) : (int)($x['cq'] ?? 0));
            if (!empty($x['off']) || ($nn <= 0 && $a <= 0 && $s <= 0)) continue; $rows[(int)$e][$d] = [$s, $nn, $a]; }
    }
    return ['days' => $days, 'rows' => (object)$rows];
}

/** The team's own two conversions, from the people who are shown (so a helper holding thousands of campaign queries does not pull the team line down). Takes 'raw' off. */
function dw_team(array &$people): array
{
    $t = [0, 0, 0, 0, 0, 0, 0, 0, 0, 0]; foreach ($people as $e => $p) { foreach ((array)($p['raw'] ?? []) as $i => $v) $t[$i] += (int)$v; unset($people[$e]['raw']); }
    return ['c5' => $t[1] > 0 ? round($t[0] / $t[1] * 100, 1) : null, 'c30' => $t[3] > 0 ? round($t[2] / $t[3] * 100, 1) : null, 'c20' => $t[5] > 0 ? round($t[4] / $t[5] * 100, 1) : null,
        's5' => $t[7] > 0 ? (int)round($t[6] / $t[7]) : null, 's20' => $t[9] > 0 ? (int)round($t[8] / $t[9]) : null];      // 💰 the team's collection per person per worked day
}

/**
 * The best 3 people of the last 20 days and of the last 5 working days (owner, 1 Dec: the average of the best three, not one person): the highest conversions among people who carried a real load
 * (at least half of the average queries a person held in that time — two orders out of ten queries do not make a "best").
 * Returns ['c20' => the average % of the best 3, 'ids20' => [their employee ids, best first], 'id20' => the first of them, and the same with 5] (null / [] / 0 when nobody qualifies).
 */
function dw_best(array $people): array
{
    $o = ['c20' => null, 'ids20' => [], 'id20' => 0, 'c5' => null, 'ids5' => [], 'id5' => 0];
    foreach ([['c20', 'q20', 'ids20', 'id20'], ['c5', 'q5', 'ids5', 'id5']] as $k) {
        $sum = 0; $cnt = 0; foreach ($people as $p) if ((int)($p[$k[1]] ?? 0) > 0) { $sum += (int)$p[$k[1]]; $cnt++; }
        if (!$cnt) continue; $min = max(30, $sum / $cnt / 2); $ok = [];
        foreach ($people as $e => $p) if (($p[$k[0]] ?? null) !== null && (int)$p[$k[1]] >= $min) $ok[(int)$e] = (float)$p[$k[0]];
        if (!$ok) continue;
        uksort($ok, function ($a, $b) use ($ok) { return ($ok[$b] <=> $ok[$a]) ?: ($a <=> $b); });      // highest first; the same % keeps the lower id first
        $top = array_slice($ok, 0, 3, true);
        $o[$k[0]] = round(array_sum($top) / count($top), 1); $o[$k[2]] = array_keys($top); $o[$k[3]] = (int)array_keys($top)[0];
    }
    return $o;
}

/**
 * 💰 The best 3 by collection a day: over the last 20 closed days (at least 5 worked days) and over the last 5 worked days (at least 3).
 * Returns ['s20' => the average ₹ a day of the best 3, 'sids20' => [their ids, best first], and the same with 5].
 */
function dw_best_sales(array $people): array
{
    $o = ['s20' => null, 'sids20' => [], 's5' => null, 'sids5' => []];
    foreach ([['s20', 'sd20', 'sids20', 5], ['s5', 'sd5', 'sids5', 3]] as $k) {
        $ok = []; foreach ($people as $e => $p) if (($p[$k[0]] ?? null) !== null && (int)($p[$k[1]] ?? 0) >= $k[3]) $ok[(int)$e] = (float)$p[$k[0]];
        if (!$ok) continue;
        uksort($ok, function ($a, $b) use ($ok) { return ($ok[$b] <=> $ok[$a]) ?: ($a <=> $b); });
        $top = array_slice($ok, 0, 3, true); $o[$k[0]] = (int)round(array_sum($top) / count($top)); $o[$k[2]] = array_keys($top);
    }
    return $o;
}

/**
 * The lowest $n people of the period, 1 = lowest. Only people who worked at least $minDays days and sell at least one order a day on average are ranked
 * (a new joiner is not put on the list). Score = how far from the team average: sales a day 45%, query conversion 35%, ₹ per order 20%.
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


/**
 * The whole board of one day (the answer of dw.board): averages, team, best 3, watch list, today's real campaign counts and the rank ladder.
 * Shared by dw.board (Admin / HR) and dw.team (the salesperson's own My Sales). PHP 7.4 safe.
 */
function dw_board_payload(PDO $pdo, string $day, string $today): array
{
    // 🧹 read the campaign replies that were not read yet: this day first, then back over the window; a few seconds a call, one caller at a time
    $cut0 = ''; try { if (function_exists('qa_cut')) $cut0 = (string)qa_cut($pdo); } catch (Throwable $e) { $cut0 = ''; }
    $todayReal = null; $pending = 0;
    if ($cut0 !== '' && $day >= $cut0) {
        [$dA, $dB] = dw_day_window($pdo, $day); $lo = max($cut0, date('Y-m-d', strtotime($day . ' -30 day'))); [$loA] = dw_day_window($pdo, $lo);
        $lock = true; try { $lk = $pdo->query("SELECT GET_LOCK('dw_real_fill', 0)"); $lock = (int)$lk->fetchColumn() === 1; } catch (Throwable $e) { $lock = true; }      // no lock function (tests): go on
        if ($lock) { $dl = microtime(true) + 6.0; $did = dw_real_fill($pdo, $dA, $dB, $dl, 3000); if (microtime(true) < $dl) $did += dw_real_fill($pdo, $loA, $dA, $dl, 6000);
            try { $pdo->query("SELECT RELEASE_LOCK('dw_real_fill')"); } catch (Throwable $e) { } }
        $todayReal = dw_real_counts($pdo, $dA, $dB);
        try { $pq = $pdo->prepare("SELECT COUNT(*) FROM wa_queries q JOIN wq_qtype t ON t.query_id = q.id AND t.type IN ('campaign', 'community') LEFT JOIN wq_real r ON r.query_id = q.id WHERE q.opened_at >= ? AND q.opened_at < ? AND q.emp_id > 0 AND (r.query_id IS NULL OR r.hand < 4)"); $pq->execute([$loA, $dB]); $pending = (int)$pq->fetchColumn(); } catch (Throwable $e) { $pending = 0; }
    }
    $build = function () use ($pdo, $day, $today) {
        $cut = ''; try { if (function_exists('qa_cut')) $cut = (string)qa_cut($pdo); } catch (Throwable $e) { $cut = ''; }
        [$people, $from, $to, $read] = dw_avg($pdo, $day, $today, $cut);
        $team = []; try { if (function_exists('rating_emps')) $team = rating_emps($pdo); } catch (Throwable $e) { $team = []; }      // people who left are not shown and not ranked
        if ($team && function_exists('sales_role_kind')) $team = array_filter($team, function ($x) { return !is_array($x) || sales_role_kind((string)($x['department_name'] ?? ''), (string)($x['designation'] ?? '')) === 'executive'; });   // sales executives only: a head or a helper has no selling average
        if ($team) $people = array_intersect_key($people, $team);
        $teamC = dw_team($people); $best = array_merge(dw_best($people), dw_best_sales($people)); $people = dw_watch($people); $wn = 0; foreach ($people as $p) if ($p['watch'] > 0) $wn++;
        $last = null; try { $last = dw_last_days($pdo, $day, $today, $cut); } catch (Throwable $e) { $last = null; }
        return ['window' => [$from, $to], 'days' => $read, 'team' => $teamC, 'best' => $best, 'people' => $people, 'watch_n' => $wn, 'last' => $last];
    };
    $a = function_exists('hrms_memo') ? hrms_memo('dw_avg7_' . $day, $pending > 0 ? 120 : 1800, $build) : $build();      // while older chats are still being read the lines are worked out again every 2 minutes
    $tr = null; if (is_array($todayReal)) { $tr = []; foreach ($todayReal as $e => $v) $tr[$e] = ['cq' => $v[0], 'real' => $v[1]]; }
    // 🪜 Rank ladder: is it switched on, is it running right now, and why not (shown in the strip's header)
    $lad = null; try { if (!function_exists('wql_state') && is_file(__DIR__ . '/wq_ladder.php')) require_once __DIR__ . '/wq_ladder.php';
        if (function_exists('wql_state')) { $ls = wql_state($pdo); $tiers = [0, 0, 0, 0]; foreach ((array)$ls['wait'] as $w) $tiers[min(3, (int)((int)$w / max(1, wql_step())))]++;
            $lad = ['on' => wql_setting_on($pdo), 'active' => !empty($ls['active']), 'why' => (string)$ls['why'], 'ranked' => (int)$ls['ranked'], 'working' => (int)$ls['working'], 'tiers' => $tiers, 'mode' => function_exists('wa_query_mode') ? wa_query_mode($pdo) : '']; } } catch (Throwable $e) { $lad = null; }
    return ['day' => $day, 'today' => $today, 'window' => $a['window'], 'days' => $a['days'], 'team' => $a['team'], 'best' => $a['best'] ?? null, 'people' => (object)$a['people'], 'watch_n' => $a['watch_n'], 'last' => $a['last'] ?? null,
        'real' => $tr === null ? null : ['today' => (object)$tr, 'pending' => $pending], 'ladder' => $lad];
}

}

if (!empty($GLOBALS['dw_funcs_only'])) return;   // loaded by wq_ladder.php only for the functions above: stop here (the actions below — and the closing "Unknown action" — are for dw.* calls only)
$__dw = (string)($action ?? '');
if ($__dw === 'dw.board') {
    $auth = require_auth();
    if (!(function_exists('qb_ok') ? qb_ok($pdo, $auth) : in_array(($auth['role'] ?? ''), ['Admin', 'HR'], true))) json_response(['error' => 'Not allowed.'], 403);
    $today = biz_today($pdo); $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['date'] ?? '')) ? (string)$_GET['date'] : $today; if ($day > $today) $day = $today;
    @set_time_limit(120);
    json_response(dw_board_payload($pdo, $day, $today));
}
// 🏅 dw.team (owner, 1 Dec 2026): the same board for the SALESPERSON's own My Sales — where he stands today, his colour, and everybody else's line, so he sees it clear-cut.
// Read-only, today only. Built once for everybody and kept 90 seconds (a phone asks every 2 minutes). Only the figures the board needs: no customer data, no targets, no punch times.
if ($__dw === 'dw.team') {
    $auth = require_auth(); $me = (int)($auth['employee_id'] ?? 0);
    $ok = function_exists('qb_ok') ? qb_ok($pdo, $auth) : in_array(($auth['role'] ?? ''), ['Admin', 'HR'], true);
    if (!$ok && $me > 0) { try { $q = $pdo->prepare("SELECT d.department_name FROM employees e LEFT JOIN departments d ON d.department_id = e.department_id WHERE e.employee_id = ? AND e.status != 'ex'"); $q->execute([$me]); $ok = stripos((string)$q->fetchColumn(), 'sales') !== false; } catch (Throwable $e) { $ok = false; } }
    if (!$ok) json_response(['error' => 'Not allowed.'], 403);
    $today = biz_today($pdo);
    $build = function () use ($pdo, $today) {
        @set_time_limit(120);
        $emps = [];
        try {
            if (function_exists('ensure_ct_tables')) ensure_ct_tables($pdo);
            $S = function_exists('ct_snapshot') ? ct_snapshot($pdo, $today) : ['emps' => []];
            foreach ((array)($S['emps'] ?? []) as $e) $emps[] = ['id' => (int)$e['id'], 'name' => (string)$e['name'], 'role_kind' => (string)($e['role_kind'] ?? ''), 'queries' => (int)($e['queries'] ?? 0), 'cq' => (int)($e['cq'] ?? 0),
                'orders' => (int)($e['orders'] ?? 0), 'sales' => (int)round((float)($e['sales'] ?? 0)), 'working' => array_key_exists('working', $e) ? (bool)$e['working'] : true];
        } catch (Throwable $e) { error_log('dw.team: ' . $e->getMessage()); }
        return ['day' => $today, 'emps' => $emps, 'board' => dw_board_payload($pdo, $today, $today)];
    };
    $o = function_exists('hrms_memo') ? hrms_memo('dw_team_' . $today, 90, $build) : $build();
    if (isset($o['board']['people'])) $o['board']['people'] = (object)$o['board']['people'];      // a saved answer comes back as arrays: keep the id → person map an object
    if (isset($o['board']['real']['today'])) $o['board']['real']['today'] = (object)$o['board']['real']['today'];
    $o['me'] = $me;
    json_response($o);
}
json_response(['error' => 'Unknown action.'], 404);
