<?php
/**
 * wa_simple.php — 🤖 SIMPLE ORDERS, the bot pilot (owner, 29 Nov: "make a section for the very simple chats and let the bot close 2-3 such orders by itself,
 * keeping the ticket size"). Loaded by wa_more.php. Called from the 24/7 bot (wag_bot_scan in wa_growth.php) before its AI answer.
 *
 * WHEN   a chat the BOT is answering (no salesperson has written in it) is SIMPLE — the same rule as the study of 29 Nov (T1):
 *        text / buttons only (no voice note, photo, video, document, location), at most 8 customer messages, no bargaining, advice, complaint / tracking,
 *        call, wholesale or other-product words, not spread over more than 2 days — and the customer typed the perfume(s) WITH the size (ml) and wants to order.
 * WHAT   1. the bot shows the exact cart from the website catalogue at the PRICE CHART price (the column this chat already reached — never lower, no extra
 *           discount) and asks "✅ Haan, link bhejo / ✏️ Kuch badlna hai". A cart under the ticket floor (wsimp_floor, Rs 2,400) gets ONE line
 *           "only Rs X more for one more bottle" and a "➕ Ek aur add karo" button (ticket size).
 *        2. on ✅ it makes the website CHECKOUT link (the same /checkout-links call as the salesperson's "Send checkout link", wso.php) and sends it.
 *           The address, prepaid / COD and the gift are on the website checkout. The order then comes to HRMS like every website order.
 *        Anything unclear (a question, another product, a change it cannot read) → the normal bot / a person, exactly as before.
 * LIMITS the pilot stops by itself after wsimp_target ORDERS (default 3) or wsimp_max_links links (default 6); only between wsimp_h_from and wsimp_h_to (10-21 h).
 * SWITCH wsimp_on (1 = on). Admin page: WhatsApp → Autobot → 🤖 Simple orders (wa_simple.html).  Actions (Admin): wa.simple_get · wa.simple_cfg.
 * PHP 7.4 safe. Own table: wa_simple_log (one row per pilot conversation).
 */
if (!function_exists('wsimp_kw')) {

/* ---------------------------------------------------------------- pure part (tests/wsimp_test.php) */
/** The words that make a chat NOT simple (the customer's own typed text). Same lists as the 29 Nov study + other products. */
function wsimp_kw(): array
{
    return [
        'complaint' => '/complain|damage|broken|tut ?ga|toot|leak|refund|return|exchange|replace|wrong|galat|ghalat|bekar|bakwas|fake|nakli|duplicate|not received|nahi mila|nhi mila|nai mila|nahin mila|kab aa?ye?ga|kab milega|kab tak aa|tracking|track|courier|delivery nahi|delay|cancel|parcel|शिकायत|पार्सल|ખરાબ|પાર્સલ|ટ્રેક/iu',
        'call' => '/\bcall\b|\bcal karo|call kar|call me|phone kar|phone pe|fon kar|फोन|कॉल|કોલ|ફોન|baat kar|bat kar|baat karni|vaat kar|વાત કર/iu',
        'wholesale' => '/wholesale|whole sale|dealer|bulk|reseller|resell|distribut|franchise|my shop|meri shop|dukan|દુકાન|दुकान|business|b2b/iu',
        'bargaining' => '/discount|kam kar|km kar|kam ho|thoda kam|kuch kam|kam me|\bless\b|final price|best price|last price|sasta|mehnga|mahenga|mehenga|mahnga|costly|expensive|jyada hai|zyada hai|કમ|ઓછ|ઓછું|कम कर|महंगा/iu',
        'advice' => '/suggest|recommend|kaun ?sa|kon ?sa|konsa|kaunsa|which one|which is|best (one|perfume|kaun|konsa)|long ?last|kitna (chalta|time|der)|kitne (ghante|hours)|projection|sillage|similar|jaisa|jesa|inspired|clone|difference|fark|farak|फर्क|कौनसा|કયુ|કયો|કયું/iu',
        'other product' => '/shower|gel\b|attar|ittar|\bwax\b|candle|deo|deodorant|roll ?on|\bsolid\b|tester|sample|gift ?box|\bmini\b|\b10 ?ml\b|body ?mist|chain|bracelet/iu',
    ];
}
/** The role of one message: C = customer, S = a salesperson, B = the bot / an automatic answer inside the chat, M = our campaign / follow-up templates. */
function wsimp_role(array $m): string
{
    if ((string)$m['dir'] === 'in') return 'C';
    $w = (string)($m['who'] ?? '');
    if (in_array($w, ['emp', 'person', 'phone', 'sales'], true) || ((int)($m['emp_id'] ?? 0) > 0 && !in_array($w, ['bot', 'auto', 'flow', 'offer'], true))) return 'S';
    return in_array($w, ['bot', 'auto', 'flow', 'offer'], true) ? 'B' : 'M';
}
/** This conversation only: the messages after the last 24-hour silence between the customer and us (our templates do not count as talking). Rows in time order. */
function wsimp_conv(array $rows): array
{
    $rows = array_values(array_filter($rows, function ($m) { return in_array((string)$m['dir'], ['in', 'out'], true) && !in_array((string)($m['mtype'] ?? ''), ['reaction', 'system', 'unsupported', 'request_welcome', 'ephemeral', 'revoked', 'errors'], true); }));
    $start = 0; $prev = null;
    foreach ($rows as $i => $m) { if (wsimp_role($m) === 'M') continue; $t = strtotime((string)$m['ts']); if ($prev !== null && $t - $prev > 24 * 3600) $start = $i; $prev = $t; }
    return array_slice($rows, $start);
}
/** Is this conversation SIMPLE? [true, ''] or [false, why]. $slack = customer messages allowed on top of 8 (his answers after our summary). */
function wsimp_simple(array $conv, int $slack = 0): array
{
    $nC = 0; $txt = ''; $days = [];
    foreach ($conv as $m) { $r = wsimp_role($m); $mt = (string)($m['mtype'] ?? 'text');
        if ($r === 'S') return [false, 'a salesperson is in this chat'];
        if ($r !== 'C') continue; $nC++; $days[substr((string)$m['ts'], 0, 10)] = 1;
        if (in_array($mt, ['audio', 'voice'], true)) return [false, 'voice note'];
        if (in_array($mt, ['image', 'video', 'document'], true)) return [false, 'photo / video / document'];
        if (in_array($mt, ['location', 'contacts'], true)) return [false, 'location / contact card'];
        if ($mt === 'text') $txt .= ' ' . (string)$m['body']; }
    if ($nC === 0) return [false, 'no customer message'];
    if ($nC > 8 + $slack) return [false, 'more than 8 customer messages'];
    if (count($days) > 2) return [false, 'chat spread over 3+ days'];
    foreach (wsimp_kw() as $k => $re) if (preg_match($re, $txt)) return [false, $k . ' words'];
    return [true, ''];
}
/** What the customer answered to our summary: yes | add | change | other. */
function wsimp_answer(string $body): string
{
    $t = mb_strtolower(trim($body)); if ($t === '') return 'other';
    if (preg_match('/➕|ek aur|aur ek|one more|another|add kar|add karo|\badd\b/u', $t)) return 'add';
    if (preg_match('/✏|badal|badl|change|\bnahi\b|\bnhi\b|\bnahin\b|\bno\b|cancel|galat|wrong|ruko|\bwait\b|baad me|later|mat /u', $t)) return 'change';
    if (preg_match('/✅|link bhej|\bhaan\b|\bhan\b|\bha\b|\bhn\b|\bhaa\b|\byes\b|\byess\b|\bok\b|\bokay\b|\bokk\b|\bbhejo\b|bhej do|bhejiye|\bsend\b|\bdone\b|confirm|theek|thik|\bji\b|\bsure\b|chalega|kar do|\bkaro\b|हाँ|हां|ठीक|હા|બરાબર/u', $t)) return 'yes';
    return 'other';
}
/** Does the customer's message say he wants to buy now? (the cart must still be complete before anything is shown) */
function wsimp_wants(string $body): bool
{
    return (bool)preg_match('/order|chahiye|chaiye|chahie|chiye|\blena\b|\bleni\b|lelo|le lu|le lunga|lunga|lungi|bhej|\bsend\b|final|confirm|\bbook\b|kar do|\bkaro\b|\bpack\b|\bok\b|\bokay\b|\bdone\b|\bhaan\b|\byes\b|joie|જોઈએ|मंगव|मँगा|चाहिए|ऑर्डर|ઓર્ડર/iu', $body);
}
/** Size (ml) and quantity for one perfume named in one message. $f = the folded message, $pos = where the name starts, $len = its length, $next = where the next named perfume starts (or the end).
 *  Size: the first "NN ml" after the name (before the next perfume), else the last one before it, else the only size in the message. Quantity: "2x", "x2", "2 bottle", "2 pcs", or a number just before the name; else 1. */
function wsimp_size_qty(string $f, int $pos, int $len, int $next, int $prevEnd = 0): array
{
    $ml = null; $qty = 1;
    preg_match_all('/(?<![0-9])([1-9][0-9]{1,2}) ?ml\b/u', $f, $mm, PREG_OFFSET_CAPTURE); $all = [];
    foreach ($mm[1] as $x) $all[] = [(int)$x[0], (int)$x[1]];
    foreach ($all as $x) if ($x[1] >= $pos + $len && $x[1] < $next) { $ml = $x[0]; break; }
    if ($ml === null) { foreach ($all as $x) if ($x[1] < $pos && $x[1] >= $prevEnd) $ml = $x[0]; }
    if ($ml === null) { $u = array_values(array_unique(array_map(function ($x) { return $x[0]; }, $all))); if (count($u) === 1) $ml = $u[0]; }
    $seg = substr($f, $prevEnd, max(0, $next - $prevEnd));
    if (preg_match('/(?<![0-9])([1-9]) ?(x|pc|pcs|piece|pieces|bottle|bottles|bottal|nos|qty|quantity)\b/u', $seg, $q)) $qty = (int)$q[1];
    elseif (preg_match('/\bx ?([1-9])(?![0-9])/u', $seg, $q)) $qty = (int)$q[1];
    elseif (preg_match('/[0-9] ?ml ([1-9])(?![0-9])(?! ?ml)/u', $seg, $q)) $qty = (int)$q[1];   // "aventus 50 ml × 2" (the × is folded away)
    elseif (preg_match('/(?<![0-9])([1-9]) $/u', substr($f, $prevEnd, max(0, $pos - $prevEnd + 1)), $q)) $qty = (int)$q[1];   // "3 aventus" ($pos is the space before the name)
    return [$ml, $qty];
}
/** The cart line text the customer sees. */
function wsimp_rs(float $v): string { return '₹' . number_format(round($v)); }

/* ---------------------------------------------------------------- settings, table */
function wsimp_cfg(PDO $pdo): array
{
    $g = function ($k, $d) use ($pdo) { return function_exists('setting_get') ? (string)setting_get($pdo, $k, $d) : $d; };
    return ['on' => $g('wsimp_on', '1') === '1', 'target' => max(1, (int)$g('wsimp_target', '3')), 'max_links' => max(1, (int)$g('wsimp_max_links', '6')),
        'floor' => max(0, (int)$g('wsimp_floor', '2400')), 'h_from' => max(0, min(23, (int)$g('wsimp_h_from', '10'))), 'h_to' => max(1, min(24, (int)$g('wsimp_h_to', '21'))),
        // 🔒 the KEEP trial (owner, 29 Nov evening): a very simple NEW chat is kept for the bot (not given to a salesperson, not in Requests) — at most res_max chats, it stops after res_orders orders
        'res_on' => $g('wsimp_res_on', '1') === '1', 'res_max' => max(0, (int)$g('wsimp_res_max', '4')), 'res_orders' => max(1, (int)$g('wsimp_res_orders', '2'))];
}
function wsimp_table(PDO $pdo): bool
{
    static $ok = null; if ($ok !== null) return $ok;
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS wa_simple_log (id INT AUTO_INCREMENT PRIMARY KEY, phone VARCHAR(12) NOT NULL, started_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
            stage VARCHAR(10) NOT NULL DEFAULT 'asked', cart_json TEXT NULL, ml INT NOT NULL DEFAULT 0, subtotal INT NOT NULL DEFAULT 0, total INT NOT NULL DEFAULT 0, upsell INT NOT NULL DEFAULT 0,
            msg_id BIGINT NOT NULL DEFAULT 0, token VARCHAR(20) NOT NULL DEFAULT '', link VARCHAR(255) NOT NULL DEFAULT '', order_no VARCHAR(30) NOT NULL DEFAULT '', order_total INT NOT NULL DEFAULT 0,
            why VARCHAR(200) NOT NULL DEFAULT '', reserved TINYINT NOT NULL DEFAULT 0, released_at DATETIME NULL, KEY k_ph (phone, id), KEY k_st (stage, updated_at), KEY k_res (reserved)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        try { $pdo->query("SELECT reserved, released_at FROM wa_simple_log LIMIT 0"); } catch (Throwable $e) { $pdo->exec("ALTER TABLE wa_simple_log ADD COLUMN reserved TINYINT NOT NULL DEFAULT 0, ADD COLUMN released_at DATETIME NULL, ADD KEY k_res (reserved)"); }   // the table of the first deploy had no keep columns
        return $ok = true; }
    catch (Throwable $e) { error_log('wsimp_table: ' . $e->getMessage()); return $ok = false; }
}
function wsimp_upd(PDO $pdo, int $id, array $set): void
{
    if ($id <= 0 || !$set) return; $set['updated_at'] = date('Y-m-d H:i:s'); $c = []; $v = [];
    foreach ($set as $k => $x) { if (!preg_match('/^[a-z_]+$/', (string)$k)) continue; $c[] = "$k = ?"; $v[] = $x; } $v[] = $id;
    try { $pdo->prepare("UPDATE wa_simple_log SET " . implode(', ', $c) . " WHERE id = ?")->execute($v); } catch (Throwable $e) { error_log('wsimp_upd: ' . $e->getMessage()); }
}
/** Pilot counts: links made, orders placed. */
function wsimp_counts(PDO $pdo): array
{
    $o = ['links' => 0, 'orders' => 0, 'asked' => 0, 'handoff' => 0, 'revenue' => 0, 'kept' => 0, 'kept_now' => 0, 'kept_orders' => 0];
    try { $r = $pdo->query("SELECT SUM(token <> ''), SUM(stage = 'ordered'), SUM(stage <> 'reserved'), SUM(stage = 'handoff'), SUM(CASE WHEN stage = 'ordered' THEN order_total ELSE 0 END), SUM(reserved > 0), SUM(reserved = 1), SUM(reserved > 0 AND stage = 'ordered') FROM wa_simple_log")->fetch(PDO::FETCH_NUM);
        $o = ['links' => (int)$r[0], 'orders' => (int)$r[1], 'asked' => (int)$r[2], 'handoff' => (int)$r[3], 'revenue' => (int)$r[4], 'kept' => (int)$r[5], 'kept_now' => (int)$r[6], 'kept_orders' => (int)$r[7]]; } catch (Throwable $e) { }
    return $o;
}
/** May the pilot START a new conversation now? '' = yes, else why not. */
function wsimp_gate(PDO $pdo, array $cfg): string
{
    if (!$cfg['on']) return 'switched off'; wsimp_refresh($pdo); $h = (int)date('G'); if ($h < $cfg['h_from'] || $h >= $cfg['h_to']) return 'outside the pilot hours';
    $n = wsimp_counts($pdo); if ($n['orders'] >= $cfg['target']) return 'target reached'; if ($n['links'] >= $cfg['max_links']) return 'link limit reached';
    return '';
}

/* ---------------------------------------------------------------- the website (read through the HRMS key, like wso.php) */
function wsimp_web_ready(PDO $pdo): bool
{
    if (!function_exists('tms_cfg') && is_file(__DIR__ . '/store_orders.php')) { try { require_once __DIR__ . '/store_orders.php'; } catch (Throwable $e) { } }
    return function_exists('tms_cfg') && function_exists('tms_get') && function_exists('wso_post') && function_exists('wso_body') && tms_cfg($pdo)['key'] !== '';
}
/** The website variant of one of our perfumes in one size: ['variant_id', 'title', 'size', 'price'] or null (not found, more than one product fits, or out of stock). */
function wsimp_variant(PDO $pdo, array $p, int $ml): ?array
{
    $fold = function ($s) { return function_exists('wa_prod_fold') ? wa_prod_fold((string)$s, false) : trim(preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower((string)$s))); };
    $nm = $fold($p['name'] ?? ''); $ti = $fold($p['title'] ?? ''); if ($nm === '' && $ti === '') return null; $q = (string)(($p['name'] ?? '') !== '' ? $p['name'] : $p['title']);
    $run = function () use ($pdo, $q) { [$d, $e] = tms_get($pdo, '/products', ['q' => mb_substr($q, 0, 60), 'status' => 'active', 'limit' => 10]); return $e !== '' ? ['error' => $e] : (array)$d; };
    $d = function_exists('hrms_memo') ? hrms_memo('wsimp_p:' . strtolower($q), 600, $run) : $run(); if (!empty($d['error'])) return null;
    $exact = []; $part = [];
    foreach ((array)($d['items'] ?? []) as $it) { $t = $fold($it['title'] ?? ''); if ($t === '') continue;
        if (($ti !== '' && $t === $ti) || ($nm !== '' && $t === $nm)) $exact[] = $it; elseif ($nm !== '' && strpos(' ' . $t . ' ', ' ' . $nm . ' ') !== false) $part[] = $it; }
    $pick = count($exact) === 1 ? $exact[0] : (!$exact && count($part) === 1 ? $part[0] : null); if (!$pick) return null;
    foreach ((array)($pick['variants'] ?? []) as $v) {
        $vt = $fold((string)($v['option1'] ?? '') . ' ' . (string)($v['title'] ?? '')); if (!preg_match('/(?<![0-9])' . $ml . ' ?ml\b/', $vt)) continue;
        if ((float)($v['price'] ?? 0) <= 0) continue; if (!empty($v['track_inventory']) && ($v['inventory_policy'] ?? '') === 'deny' && (int)($v['inventory_qty'] ?? 0) < 1) return null;
        return ['variant_id' => (int)$v['id'], 'title' => (string)$pick['title'], 'size' => $ml . ' ml', 'price' => (float)$v['price']];
    }
    return null;
}
/** The chart price for a TOTAL ml at the price level this chat already reached (never a lower column, never a higher one than already quoted). null = the chart has no price. */
function wsimp_chart(PDO $pdo, string $key, int $ml): ?int
{
    if (!function_exists('pc_prices') && is_file(__DIR__ . '/price_charts.php')) { try { require_once __DIR__ . '/price_charts.php'; } catch (Throwable $e) { } }
    if (!function_exists('pc_prices') || !function_exists('pc_get') || $ml <= 0) return null;
    $C = pc_get($pdo, 'perfume'); $pct = function_exists('pc_chat_level') ? (float)pc_chat_level($pdo, $key)['pct'] : (function_exists('pc_photo_pct') ? pc_photo_pct() : 7.0);
    $col = 0; foreach ((array)$C['cols'] as $i => $c) if (abs((float)$c - $pct) < 0.001) { $col = (int)$i; break; }
    $x = pc_prices($pdo, 'perfume', (float)$ml); if (!$x) return null;
    for ($i = $col; $i >= 0; $i--) { $v = (float)($x['p'][$i] ?? 0); if ($v > 0) return (int)round($v); }   // an empty cell: the next higher price (never lower)
    return null;
}
/** The cart the customer typed in this conversation: [items, why]. items = [[variant_id, title, size, ml, qty, name]]. */
/** The perfumes, sizes and quantities the customer TYPED (no website call): [[['p' => product, 'ml' => int, 'qty' => int], ...], why]. */
function wsimp_cart_local(PDO $pdo, array $conv): array
{
    if (!function_exists('wa_prod_find_named') || !function_exists('wa_prod_fold')) return [[], 'the product list is not loaded'];
    $want = [];   // product id => [p, ml, qty] — a later message about the same perfume wins
    foreach ($conv as $m) { if (wsimp_role($m) !== 'C' || !in_array((string)($m['mtype'] ?? ''), ['text', 'button', 'interactive'], true)) continue;
        $f = ' ' . wa_prod_fold((string)$m['body'], false) . ' '; $ps = wa_prod_find_named($pdo, (string)$m['body'], 6); if (!$ps) continue;
        $at = []; foreach ($ps as $p) { $best = null; foreach ([(string)$p['name'], (string)($p['original_site'] ?? ''), (string)($p['original_real'] ?? '')] as $raw) { $n = wa_prod_fold($raw, false); if (strlen($n) < 5) continue; $q = strpos($f, ' ' . $n . ' '); if ($q !== false && ($best === null || $q < $best[0])) $best = [$q, strlen($n) + 1]; } if ($best) $at[] = [$best[0], $best[1], $p]; }
        usort($at, function ($a, $b) { return $a[0] <=> $b[0]; });
        foreach ($at as $i => $x) { $next = isset($at[$i + 1]) ? $at[$i + 1][0] : strlen($f); $prevEnd = $i > 0 ? $at[$i - 1][0] + $at[$i - 1][1] : 0;
            [$ml, $qty] = wsimp_size_qty($f, $x[0], $x[1], $next, $prevEnd); $id = (int)$x[2]['id'];
            $want[$id] = ['p' => $x[2], 'ml' => $ml ?? ($want[$id]['ml'] ?? null), 'qty' => $qty]; } }
    if (!$want) return [[], 'no perfume name typed'];
    if (count($want) > 6) return [[], 'more than 6 perfumes'];
    $sizes = []; foreach ($conv as $m) if (wsimp_role($m) === 'C' && preg_match_all('/(?<![0-9])([1-9][0-9]{1,2}) ?ml\b/iu', (string)$m['body'], $mm)) foreach ($mm[1] as $s) $sizes[(int)$s] = 1;
    $out = [];
    foreach ($want as $w) { $ml = $w['ml']; if ($ml === null && count($sizes) === 1) $ml = (int)array_keys($sizes)[0]; if ($ml === null) return [[], 'size (ml) not clear for ' . $w['p']['name']];
        if ($w['qty'] < 1 || $w['qty'] > 6) return [[], 'quantity not clear']; $out[] = ['p' => $w['p'], 'ml' => (int)$ml, 'qty' => (int)$w['qty']]; }
    return [$out, ''];
}
/** The cart in this conversation, matched to the website: [items, why]. items = [[variant_id, title, size, price, ml, qty, name]]. */
function wsimp_cart(PDO $pdo, array $conv): array
{
    [$want, $why] = wsimp_cart_local($pdo, $conv); if (!$want) return [[], $why]; $items = [];
    foreach ($want as $w) { $ml = $w['ml'];
        $v = wsimp_variant($pdo, $w['p'], (int)$ml); if (!$v) return [[], $w['p']['name'] . ' ' . $ml . ' ml not found on the website (or out of stock)'];
        $items[] = $v + ['ml' => (int)$ml, 'qty' => (int)$w['qty'], 'name' => (string)$w['p']['name']]; }
    return [$items, ''];
}
/** Price the cart: [subtotal, discount, total, ml, lines] from the website preview with the chart price as the agreed price, or [null, why]. */
function wsimp_price(PDO $pdo, string $key, array $c, array $items): array
{
    $ml = 0; $lines = []; foreach ($items as $it) { $ml += $it['ml'] * $it['qty']; $lines[] = ['variant_id' => $it['variant_id'], 'qty' => $it['qty']]; }
    $chart = wsimp_chart($pdo, $key, $ml); if ($chart === null) return [null, 'no chart price for ' . $ml . ' ml'];
    $phone = substr(preg_replace('/\D+/', '', (string)$c['phone']), -10); $name = mb_substr(trim((string)($c['name'] ?? '')) ?: 'Customer', 0, 80);
    [$d, $e] = wso_post($pdo, '/checkout-links/preview', wso_body(['lines' => $lines], $phone, $name, '')); if ($e !== '') return [null, 'website: ' . mb_substr($e, 0, 120)];
    $sub = (int)round((float)($d['subtotal'] ?? 0)); if ($sub <= 0) return [null, 'the website gave no price'];
    $disc = max(0, $sub - $chart); $tot = $sub - $disc;
    return [['subtotal' => $sub, 'discount' => $disc, 'total' => $tot, 'ml' => $ml, 'lines' => $lines, 'rows' => (array)($d['lines'] ?? [])], ''];
}
/** The summary message (Hinglish, the shop's style). $up = [extra, newTotal, size] or null. */
function wsimp_summary_text(array $items, array $pr, ?array $up): string
{
    $l = []; foreach ($items as $it) $l[] = '• ' . $it['title'] . ' (' . $it['size'] . ') × ' . $it['qty'];
    $t = "Aapka order taiyar hai ✅\n\n" . implode("\n", $l) . "\n\n" . ($pr['discount'] > 0 ? 'Total: ~' . wsimp_rs($pr['subtotal']) . '~ *' . wsimp_rs($pr['total']) . "* 🎉\n" : '*Total: ' . wsimp_rs($pr['total']) . "*\n");
    if ($up) $t .= "\n💡 Sirf *" . wsimp_rs($up[0]) . '* aur dekar ek aur ' . $up[2] . ' ml perfume add ho jayega (total ' . wsimp_rs($up[1]) . ")\n";
    return $t . "\nIsi ka checkout link bhej du? Link par address bharke online pay ya COD chun sakte hain 👇";
}

/* ---------------------------------------------------------------- 🔒 the KEEP trial: a very simple new chat stays with the bot */
/** The chat's held row (the bot keeps it now), or null. */
function wsimp_held(PDO $pdo, string $phone): ?array
{
    try { if (!wsimp_table($pdo)) return null; $q = $pdo->prepare("SELECT * FROM wa_simple_log WHERE phone = ? AND reserved = 1 ORDER BY id DESC LIMIT 1"); $q->execute([$phone]); $r = $q->fetch(PDO::FETCH_ASSOC); return $r ?: null; }
    catch (Throwable $e) { return null; }
}
function wsimp_is_reserved(PDO $pdo, string $phone): bool { return wsimp_held($pdo, $phone) !== null; }
/** Every chat the bot keeps now (phone => 1), for the salespeople's Requests list. Read at most every 5 s per request. */
function wsimp_hidden_set(PDO $pdo): array
{
    static $c = null, $t = 0; if ($c !== null && time() - $t < 5) return $c; $t = time(); $c = [];
    try { if (wsimp_table($pdo)) { wsimp_sweep($pdo); foreach ($pdo->query("SELECT phone FROM wa_simple_log WHERE reserved = 1")->fetchAll(PDO::FETCH_COLUMN) as $ph) $c[(string)$ph] = 1; } } catch (Throwable $e) { }
    return $c;
}
/** The bot lets the chat go: normal flow again. $give = hand it to a salesperson right now (auto assign). */
function wsimp_release(PDO $pdo, string $phone, string $why, bool $give): void
{
    try { $u = $pdo->prepare("UPDATE wa_simple_log SET reserved = 2, released_at = ?, why = IF(why = '', ?, why) WHERE phone = ? AND reserved = 1"); $u->execute([date('Y-m-d H:i:s'), mb_substr($why, 0, 200), $phone]); if ($u->rowCount() < 1) return; } catch (Throwable $e) { return; }
    if (function_exists('wa_event')) wa_event($pdo, $phone, '🔓 Bot trial: the bot let this chat go (' . $why . ')' . ($give ? ' — it goes to a salesperson now.' : '.'));
    if ($give && function_exists('waa_give_now')) { try { waa_give_now($pdo, $phone); } catch (Throwable $e) { } }
}
/** Held chats that waited too long go back to the normal flow (every 30 s at most): no cart in 3 min · no answer to the cart in 30 min · no order 2 h after the link · a person took it · ordered 24 h ago. */
function wsimp_sweep(PDO $pdo, bool $force = false): void
{
    static $last = 0; if (!$force && time() - $last < 30) return; $last = time();
    try { if (!wsimp_table($pdo)) return; $now = time();
        foreach ($pdo->query("SELECT l.id, l.phone, l.stage, l.started_at, l.updated_at, c.assigned_emp FROM wa_simple_log l LEFT JOIN wa_contacts c ON c.phone = l.phone WHERE l.reserved = 1 LIMIT 50")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ph = (string)$r['phone']; $age = $now - strtotime((string)$r['updated_at']); $st = (string)$r['stage'];
            if ((int)$r['assigned_emp'] > 0) wsimp_release($pdo, $ph, 'a person took the chat', false);
            elseif (in_array($st, ['handoff', 'expired'], true)) wsimp_release($pdo, $ph, 'handed over', true);
            elseif ($st === 'reserved' && $age > 180) wsimp_release($pdo, $ph, 'the bot could not make the cart in 3 minutes', true);
            elseif (in_array($st, ['asked', 'addon', 'change'], true) && $age > 1800) wsimp_release($pdo, $ph, 'no answer to the cart for 30 minutes', true);
            elseif ($st === 'link' && $age > 7200) wsimp_release($pdo, $ph, 'no order 2 hours after the link', true);
            elseif ($st === 'ordered' && $age > 86400) wsimp_release($pdo, $ph, 'ordered', false); }
    } catch (Throwable $e) { error_log('wsimp_sweep: ' . $e->getMessage()); }
}
/** Called by Auto assign before it gives an unassigned chat to a salesperson. true = the bot keeps this chat (do not give it).
 *  A NEW chat is kept when the trial is on and under its limits, the customer wrote in the last 10 minutes, nobody of ours wrote in this conversation,
 *  it is SIMPLE and he typed the perfume(s) with the size. No website call here (this runs inside the webhook). */
function wsimp_reserve_check(PDO $pdo, string $phone, string $lastIn = ''): bool
{
    try {
        if (!wsimp_table($pdo)) return false;
        $held = wsimp_held($pdo, $phone); if ($held) return true;
        $cfg = wsimp_cfg($pdo); if (!$cfg['on'] || !$cfg['res_on'] || $cfg['res_max'] < 1) return false;
        if ($lastIn !== '' && strtotime($lastIn) < time() - 600) return false;
        $h = (int)date('G'); if ($h < $cfg['h_from'] || $h >= $cfg['h_to']) return false;
        $n = wsimp_counts($pdo); if ($n['kept'] >= $cfg['res_max'] || $n['kept_orders'] >= $cfg['res_orders'] || $n['orders'] >= $cfg['target'] || $n['links'] >= $cfg['max_links']) return false;
        $q = $pdo->prepare("SELECT COUNT(*) FROM wa_simple_log WHERE phone = ? AND started_at >= ?"); $q->execute([$phone, date('Y-m-d H:i:s', time() - 86400)]); if ((int)$q->fetchColumn() > 0) return false;   // once a day per customer
        $conv = wsimp_conv(wsimp_rows($pdo, $phone)); if (!$conv) return false;
        foreach ($conv as $x) { if (wsimp_role($x) === 'S') return false; if ((string)$x['dir'] === 'out' && preg_match('#/o/[a-z0-9]{6,}|checkout|payment link|razorpay|rzp\.io#i', (string)$x['body'])) return false; }   // a salesperson / a link already in this conversation
        [$simple] = wsimp_simple($conv); if (!$simple) return false;
        if (!function_exists('wa_prod_find_named') && is_file(__DIR__ . '/wa_prod.php')) { try { require_once __DIR__ . '/wa_prod.php'; } catch (Throwable $e) { } }
        [$want] = wsimp_cart_local($pdo, $conv); if (!$want) return false;
        $mid = 0; foreach ($conv as $x) if ((string)$x['dir'] === 'in') $mid = max($mid, (int)$x['id']); $now = date('Y-m-d H:i:s');
        $pdo->prepare("INSERT INTO wa_simple_log (phone, started_at, updated_at, stage, reserved, msg_id) VALUES (?, ?, ?, 'reserved', 1, ?)")->execute([$phone, $now, $now, $mid]);
        if (function_exists('wa_event')) wa_event($pdo, $phone, '🔒 Bot trial: a very simple new chat (the perfume and the size are typed) — the bot keeps it and closes it itself. It is not given to a salesperson; if anything is unclear it comes back at once.');
        return true;
    } catch (Throwable $e) { error_log('wsimp_reserve_check: ' . $e->getMessage()); return false; }
}

/* ---------------------------------------------------------------- the steps */
function wsimp_rows(PDO $pdo, string $key): array
{
    try { $q = $pdo->prepare("SELECT id, dir, mtype, who, emp_id, body, ts FROM wa_messages WHERE phone = ? AND ts >= ? AND dir IN ('in', 'out') ORDER BY id DESC LIMIT 80"); $q->execute([$key, date('Y-m-d H:i:s', time() - 3 * 86400)]); return array_reverse($q->fetchAll(PDO::FETCH_ASSOC)); }
    catch (Throwable $e) { return []; }
}
/** Hand the chat to the normal flow: a person (HOT flag + push, like any bot hand-over). Returns 2. */
function wsimp_handoff(PDO $pdo, array $c, string $key, int $id, string $why): int
{
    wsimp_upd($pdo, $id, ['stage' => 'handoff', 'why' => mb_substr($why, 0, 200)]);
    if (function_exists('wag_meta_put')) wag_meta_put($pdo, 'bothand:' . $key, date('Y-m-d H:i:s'));
    $kept = false; try { $u = $pdo->prepare("UPDATE wa_simple_log SET reserved = 2, released_at = ? WHERE phone = ? AND reserved = 1"); $u->execute([date('Y-m-d H:i:s'), $key]); $kept = $u->rowCount() > 0; } catch (Throwable $e) { }   // a kept chat is free again first
    if (function_exists('wa_hot_flag')) { try { wa_hot_flag($pdo, $c, 'Simple orders pilot: ' . $why); } catch (Throwable $e) { } }
    if ($kept && function_exists('waa_give_now')) { try { waa_give_now($pdo, $key); } catch (Throwable $e) { } }   // still nobody holds it: Auto assign gives it now
    if (function_exists('wa_event')) wa_event($pdo, $key, '🤖 Simple orders pilot: a person takes over (' . $why . ').');
    return 2;
}
/** Make the summary for the cart in this conversation and send it. 1 = sent, 0 = nothing done (the normal bot answers). */
function wsimp_offer(PDO $pdo, array $c, string $key, array $m, array $conv, int $rowId, bool $noUpsell, array $cfg, array $base = [], int $afterId = 0): int
{
    if ($afterId > 0) $conv = array_values(array_filter($conv, function ($x) use ($afterId) { return (int)$x['id'] > $afterId; }));   // add / change: only what he wrote after our question
    [$items, $why] = wsimp_cart($pdo, $conv); if (!$items) { if ($rowId > 0) return wsimp_handoff($pdo, $c, $key, $rowId, $why); return 0; }
    if ($base) { foreach ($items as $it) { $hit = false; foreach ($base as $i => $b) if ((int)$b['variant_id'] === (int)$it['variant_id']) { $base[$i]['qty'] = min(6, (int)$b['qty'] + (int)$it['qty']); $hit = true; } if (!$hit) $base[] = $it; } $items = $base; }
    if (count($items) > 6) { if ($rowId > 0) return wsimp_handoff($pdo, $c, $key, $rowId, 'more than 6 perfumes'); return 0; }
    [$pr, $why] = wsimp_price($pdo, $key, $c, $items); if (!$pr) { if ($rowId > 0) return wsimp_handoff($pdo, $c, $key, $rowId, $why); return 0; }
    $up = null;
    if (!$noUpsell && $pr['total'] < $cfg['floor']) { $s = min(array_map(function ($it) { return (int)$it['ml']; }, $items)); $p2 = wsimp_chart($pdo, $key, $pr['ml'] + $s); if ($p2 !== null && $p2 > $pr['total'] && $p2 - $pr['total'] < $pr['total']) $up = [$p2 - $pr['total'], $p2, $s]; }
    if (function_exists('wq_guard') && !wq_guard($pdo, $key, (int)$m['id'], 'reply', 'bot')) return 0;   // one answer per customer message
    $btn = $up ? ['✅ Haan, link bhejo', '➕ Ek aur add karo', '✏️ Kuch badlna hai'] : ['✅ Haan, link bhejo', '✏️ Kuch badlna hai'];
    [$ok, $res] = function_exists('wa_send_buttons') ? wa_send_buttons($pdo, $c, wsimp_summary_text($items, $pr, $up), $btn, 'bot', 0) : [false, 'no button sender'];
    if (!$ok) { if (function_exists('wq_guard_release')) wq_guard_release($pdo, $key, (int)$m['id'], 'reply'); if (function_exists('wag_log')) wag_log($pdo, 'bot', false, $key . ' · simple orders summary · ' . $res); return 0; }
    $cart = json_encode(['items' => $items, 'lines' => $pr['lines']], JSON_UNESCAPED_UNICODE); $now = date('Y-m-d H:i:s');
    if ($rowId > 0) wsimp_upd($pdo, $rowId, ['stage' => 'asked', 'cart_json' => $cart, 'ml' => $pr['ml'], 'subtotal' => $pr['subtotal'], 'total' => $pr['total'], 'upsell' => $up ? $up[0] : 0, 'msg_id' => (int)$m['id']]);
    else { try { $pdo->prepare("INSERT INTO wa_simple_log (phone, started_at, updated_at, stage, cart_json, ml, subtotal, total, upsell, msg_id) VALUES (?, ?, ?, 'asked', ?, ?, ?, ?, ?, ?)")->execute([$key, $now, $now, $cart, $pr['ml'], $pr['subtotal'], $pr['total'], $up ? $up[0] : 0, (int)$m['id']]); } catch (Throwable $e) { error_log('wsimp insert: ' . $e->getMessage()); } }
    if (function_exists('wa_event')) wa_event($pdo, $key, '🤖 Simple orders pilot: the bot showed the cart (' . $pr['ml'] . ' ml, ' . wsimp_rs($pr['total']) . ' — the price-chart price of this chat' . ($up ? ', with one add-on line' : '') . ') and asked to send the checkout link.');
    return 1;
}
/** The customer said yes: make the checkout link and send it. 1 = sent, 2 = handed over. */
function wsimp_link(PDO $pdo, array $c, string $key, array $m, array $row): int
{
    $cart = json_decode((string)$row['cart_json'], true); $lines = (array)($cart['lines'] ?? []); if (!$lines) return wsimp_handoff($pdo, $c, $key, (int)$row['id'], 'the cart was lost');
    if (function_exists('wq_guard') && !wq_guard($pdo, $key, (int)$m['id'], 'reply', 'bot')) return 0;
    $phone = substr(preg_replace('/\D+/', '', (string)$c['phone']), -10); $name = mb_substr(trim((string)($c['name'] ?? '')) ?: 'Customer', 0, 80);
    $body = wso_body(['lines' => $lines, 'discount' => (int)$row['subtotal'] > (int)$row['total'] ? ['amount' => (int)$row['subtotal'] - (int)$row['total']] : []], $phone, $name, '');
    $ref = 'hrms-bot:' . $phone . ':' . (int)$row['id']; $body['reference'] = $ref;   // the same reference twice gives the same link (never two)
    [$d, $e] = wso_post($pdo, '/checkout-links', $body);
    if ($e !== '') { if (function_exists('wq_guard_release')) wq_guard_release($pdo, $key, (int)$m['id'], 'reply'); return wsimp_handoff($pdo, $c, $key, (int)$row['id'], 'the website did not make the link: ' . mb_substr($e, 0, 100)); }
    $url = (string)($d['url'] ?? ''); $tok = (string)($d['token'] ?? ''); $total = (int)round((float)($d['total'] ?? 0));
    if ($url === '' || abs($total - (int)$row['total']) > 1) { if (function_exists('wq_guard_release')) wq_guard_release($pdo, $key, (int)$m['id'], 'reply'); return wsimp_handoff($pdo, $c, $key, (int)$row['id'], 'the link total ' . $total . ' is not the shown total ' . (int)$row['total']); }
    if (function_exists('wso_table') && wso_table($pdo)) { try { $pdo->prepare("INSERT INTO wso_order (phone, emp_id, ref, number, total, link, created_at) VALUES (?, 0, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE number = VALUES(number), link = VALUES(link)")->execute([$phone, $ref, $tok, $total, mb_substr($url, 0, 255), date('Y-m-d H:i:s')]); } catch (Throwable $ex) { } }
    $text = (string)($d['whatsapp']['text'] ?? ''); if ($text === '') $text = 'Hello ' . $name . ", aapka order TM Perfume House par taiyar hai 🛍️\n\nCheckout ke liye yahan tap kijiye:\n" . $url;
    [$ok, $res] = wa_send_text($pdo, $c, $text, 'bot', 0);
    if (!$ok) { if (function_exists('wq_guard_release')) wq_guard_release($pdo, $key, (int)$m['id'], 'reply'); return wsimp_handoff($pdo, $c, $key, (int)$row['id'], 'the link could not be sent: ' . mb_substr((string)$res, 0, 100)); }
    if (function_exists('wso_table')) { try { $pdo->prepare("UPDATE wso_order SET sent = 1 WHERE ref = ?")->execute([$ref]); } catch (Throwable $ex) { } }
    wsimp_upd($pdo, (int)$row['id'], ['stage' => 'link', 'token' => $tok, 'link' => mb_substr($url, 0, 255), 'msg_id' => (int)$m['id']]);
    if (function_exists('wag_meta_put')) wag_meta_put($pdo, 'bgf:' . $key, (string)$c['last_in_at'] . '|99|' . time());   // the bot's own follow-up ladder ("any confusion?") does not start after the link; it starts again when he writes
    if (function_exists('wa_event')) wa_event($pdo, $key, '🤖 Simple orders pilot: the bot sent the checkout link (' . wsimp_rs($total) . ', works 72 hours). The order comes in when the customer places it.');
    return 1;
}
/** 🤖 Called by the 24/7 bot for the customer's newest message ($m: id, mtype, body). 0 = not handled (the normal bot answers) · 1 = the pilot sent a message · 2 = handed to a person. */
function wsimp_try(PDO $pdo, array $c, string $key, array $m, bool $orderMode = false): int
{
    try {
        if (!in_array((string)($m['mtype'] ?? ''), ['text', 'button', 'interactive'], true) || !wsimp_table($pdo)) return 0;
        $cfg = wsimp_cfg($pdo); if (!$cfg['on']) return 0;
        $q = $pdo->prepare("SELECT * FROM wa_simple_log WHERE phone = ? ORDER BY id DESC LIMIT 1"); $q->execute([$key]); $row = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($row && (string)$row['stage'] === 'reserved' && (int)($row['reserved'] ?? 0) === 1) {   // 🔒 a chat the bot keeps (Auto assign did not give it): the cart now, or a person at once
            if ((int)($c['assigned_emp'] ?? 0) > 0) { wsimp_release($pdo, $key, 'a person took the chat', false); return 0; }
            if (!wsimp_web_ready($pdo)) return wsimp_handoff($pdo, $c, $key, (int)$row['id'], 'the website connection is not ready');
            $conv = wsimp_conv(wsimp_rows($pdo, $key)); [$simple, $why] = wsimp_simple($conv); if (!$simple) return wsimp_handoff($pdo, $c, $key, (int)$row['id'], $why);
            return wsimp_offer($pdo, $c, $key, $m, $conv, (int)$row['id'], false, $cfg);
        }
        $live = $row && in_array((string)$row['stage'], ['asked', 'addon', 'change'], true) && strtotime((string)$row['updated_at']) > time() - 6 * 3600 && (int)$m['id'] > (int)$row['msg_id'];
        if ($live) {
            if (!wsimp_web_ready($pdo)) return wsimp_handoff($pdo, $c, $key, (int)$row['id'], 'the website connection is not ready');
            $conv = wsimp_conv(wsimp_rows($pdo, $key)); [$simple, $why] = wsimp_simple($conv, 4); if (!$simple) return wsimp_handoff($pdo, $c, $key, (int)$row['id'], $why);
            $ans = wsimp_answer((string)$m['body']);
            if ((string)$row['stage'] === 'asked') {
                if ($ans === 'yes') return wsimp_link($pdo, $c, $key, $m, $row);
                if ($ans === 'add' || $ans === 'change') {
                    if (function_exists('wq_guard') && !wq_guard($pdo, $key, (int)$m['id'], 'reply', 'bot')) return 0;
                    $txt = $ans === 'add' ? "Zaroor 😊 Kaunsa perfume add karein? Bas naam aur size likh dijiye (jaise: Aventus 50 ml)." : "Ji bilkul 😊 Kya badlna hai? Perfume ka naam, size (ml) aur kitni bottle — sab ek message me likh dijiye.";
                    [$ok] = wa_send_text($pdo, $c, $txt, 'bot', 0); if (!$ok) { if (function_exists('wq_guard_release')) wq_guard_release($pdo, $key, (int)$m['id'], 'reply'); return 0; }
                    wsimp_upd($pdo, (int)$row['id'], ['stage' => $ans === 'add' ? 'addon' : 'change', 'msg_id' => (int)$m['id']]); return 1; }
                return 0;   // a question: the normal bot answers it; a later ✅ still sends the link
            }
            // stage addon: the old cart + what he names now · stage change: only what he writes now (a complete cart again), else a person
            $old = json_decode((string)$row['cart_json'], true);
            return wsimp_offer($pdo, $c, $key, $m, $conv, (int)$row['id'], true, $cfg, (string)$row['stage'] === 'addon' ? array_values((array)($old['items'] ?? [])) : [], (int)$row['msg_id']);
        }
        // start a new pilot conversation?
        if ($row && strtotime((string)$row['started_at']) > time() - 86400) return 0;   // one pilot conversation per customer per day
        if (!$orderMode && !wsimp_wants((string)$m['body'])) return 0;
        if (wsimp_gate($pdo, $cfg) !== '') return 0;
        $conv = wsimp_conv(wsimp_rows($pdo, $key)); [$simple] = wsimp_simple($conv); if (!$simple) return 0;
        foreach ($conv as $x) if ((string)$x['dir'] === 'out' && preg_match('#/o/[a-z0-9]{6,}|checkout|payment link|razorpay|rzp\.io#i', (string)$x['body'])) return 0;   // a link is already in the chat
        if (!wsimp_web_ready($pdo)) return 0;
        return wsimp_offer($pdo, $c, $key, $m, $conv, 0, false, $cfg);
    } catch (Throwable $e) { error_log('wsimp_try: ' . $e->getMessage()); return 0; }
}
/** Links sent by the pilot: ordered / expired? Asked from the website at most every 2 minutes. When the target is reached the pilot switches itself off. */
function wsimp_refresh(PDO $pdo, bool $force = false): void
{
    try { if (!wsimp_table($pdo) || !wsimp_web_ready($pdo)) return;
        if (!$force && (int)setting_get($pdo, 'wsimp_chk_at', '0') > time() - 120) return; setting_set($pdo, 'wsimp_chk_at', (string)time());
        $q = $pdo->query("SELECT id, phone, token FROM wa_simple_log WHERE stage = 'link' AND token <> '' AND started_at >= '" . date('Y-m-d H:i:s', time() - 5 * 86400) . "' ORDER BY id DESC LIMIT 30");
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) { if (!preg_match('/^[a-z0-9]{6,20}$/', (string)$r['token'])) continue; [$d, $e] = tms_get($pdo, '/checkout-links/' . $r['token']); if ($e !== '') continue;
            $st = (string)($d['state'] ?? ''); if ($st === 'used') { wsimp_upd($pdo, (int)$r['id'], ['stage' => 'ordered', 'order_no' => mb_substr((string)($d['order_number'] ?? ''), 0, 30), 'order_total' => (int)round((float)($d['total'] ?? 0))]);
                if (function_exists('wa_event')) wa_event($pdo, (string)$r['phone'], '🤖 Simple orders pilot: the customer placed the order from the bot\'s link (' . (string)($d['order_number'] ?? '') . ').'); }
            elseif ($st === 'expired') wsimp_upd($pdo, (int)$r['id'], ['stage' => 'expired']); }
        $cfg = wsimp_cfg($pdo); $n = wsimp_counts($pdo);
        if ($cfg['on'] && $n['orders'] >= $cfg['target']) { setting_set($pdo, 'wsimp_on', '0'); setting_set($pdo, 'wsimp_done_at', date('Y-m-d H:i:s')); if (function_exists('wa_log')) wa_log($pdo, 'bot', true, 'Simple orders pilot: ' . $n['orders'] . ' orders reached — the pilot switched itself off.'); }
    } catch (Throwable $e) { error_log('wsimp_refresh: ' . $e->getMessage()); }
}

}   // function_exists guard

/* ---------------------------------------------------------------- the admin page */
if (!isset($pdo) || !function_exists('json_response')) { return; }
$__wsimp = (string)($action ?? ($_GET['action'] ?? ''));
if ($__wsimp !== 'wa.simple_get' && $__wsimp !== 'wa.simple_cfg') { return; }
$auth = require_auth();
if (function_exists('wa_guard_admin')) wa_guard_admin($pdo, $auth); elseif (!in_array((string)($auth['role'] ?? ''), ['Admin', 'HR'], true)) json_response(['error' => 'Admin only.'], 403);
if (!wsimp_table($pdo)) json_response(['error' => 'Storage is not available.'], 500);
if ($__wsimp === 'wa.simple_cfg') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_response(['error' => 'Method not allowed.'], 405);
    $in = json_input();
    $set = ['wsimp_on' => !empty($in['on']) ? '1' : '0', 'wsimp_target' => (string)max(1, min(50, (int)($in['target'] ?? 3))), 'wsimp_max_links' => (string)max(1, min(100, (int)($in['max_links'] ?? 6))),
        'wsimp_floor' => (string)max(0, min(20000, (int)($in['floor'] ?? 2400))), 'wsimp_h_from' => (string)max(0, min(23, (int)($in['h_from'] ?? 10))), 'wsimp_h_to' => (string)max(1, min(24, (int)($in['h_to'] ?? 21))),
        'wsimp_res_on' => !empty($in['res_on']) ? '1' : '0', 'wsimp_res_max' => (string)max(0, min(200, (int)($in['res_max'] ?? 4))), 'wsimp_res_orders' => (string)max(1, min(100, (int)($in['res_orders'] ?? 2)))];
    if ((int)$set['wsimp_h_to'] <= (int)$set['wsimp_h_from']) json_response(['error' => 'The end hour must be after the start hour.'], 422);
    foreach ($set as $k => $v) setting_set($pdo, $k, $v);
    if (function_exists('wa_log')) wa_log($pdo, 'bot', true, 'Simple orders pilot settings changed by ' . (string)($auth['username'] ?? $auth['name'] ?? 'admin') . ': ' . json_encode($set));
    json_response(['ok' => true]);
}
wsimp_refresh($pdo, !empty($_GET['fresh'])); wsimp_sweep($pdo);
$cfg = wsimp_cfg($pdo); $n = wsimp_counts($pdo); $rows = [];
try { $q = $pdo->query("SELECT l.*, c.name FROM wa_simple_log l LEFT JOIN wa_contacts c ON c.phone = l.phone ORDER BY l.id DESC LIMIT 60");
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) { $cart = json_decode((string)$r['cart_json'], true); $it = [];
        foreach ((array)($cart['items'] ?? []) as $x) $it[] = (string)($x['title'] ?? '') . ' ' . (string)($x['size'] ?? '') . ' × ' . (int)($x['qty'] ?? 1);
        $rows[] = ['id' => (int)$r['id'], 'phone' => (string)$r['phone'], 'name' => (string)($r['name'] ?? ''), 'started' => (string)$r['started_at'], 'updated' => (string)$r['updated_at'], 'stage' => (string)$r['stage'],
            'items' => $it, 'ml' => (int)$r['ml'], 'total' => (int)$r['total'], 'upsell' => (int)$r['upsell'], 'link' => (string)$r['link'], 'order_no' => (string)$r['order_no'], 'order_total' => (int)$r['order_total'], 'why' => (string)$r['why'],
            'kept' => (int)($r['reserved'] ?? 0), 'released_at' => (string)($r['released_at'] ?? '')]; } }
catch (Throwable $e) { }
json_response(['ok' => true, 'cfg' => $cfg, 'counts' => $n + ['avg' => $n['orders'] ? (int)round($n['revenue'] / $n['orders']) : 0], 'gate' => wsimp_gate($pdo, $cfg), 'done_at' => (string)setting_get($pdo, 'wsimp_done_at', ''),
    'web' => wsimp_web_ready($pdo), 'rows' => $rows]);
