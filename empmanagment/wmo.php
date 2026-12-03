<?php
/**
 * wmo.php — 🧾 MANUAL ORDER from a WhatsApp chat (the customer paid by QR / UPI, or pays on delivery; no website checkout).   (actions "wmo.*", loaded by wa_more.php)
 *
 * The flow
 *   1. In the chat the salesperson presses "🧾 Manual order": chooses Full prepaid / Part prepaid + COD / Full COD, uploads the payment screenshot (Claude reads the amount + UTR),
 *      chooses the ML and a combo (6 × 20 ml …), picks the perfumes (and a chain) from the Shopify catalogue the cart already syncs (wch_prod / wch_var), and sends the customer a link.
 *   2. The customer opens the link (no login: wmo_form.php?t=TOKEN), fills name, mobile (checked against the chat's number), second mobile, address, landmark, pincode (city + state fill
 *      themselves) and presses Done.
 *   3. Done = the order is FINAL: a row in shop_orders (so Orders, Sales, Commission, Finance and Dispatch see it exactly like a Shopify order), the allocation to the chat's salesperson
 *      (Query / Campaign from the chat's source), the secondary mobile, the "address received" tick, the parcel in Dispatch, one confirmation message, "order completed" on the chat.
 *
 * Money rules (same as the chain cart): every chain is billed at its FULL price, all of the discount lands on the perfumes: perfumes get = total - chains.
 *   Full prepaid: total = what the screenshot shows.  Part prepaid: total = agreed total, paid = screenshot, COD balance = total - paid.  Full COD: nothing paid, the whole total on delivery.
 *   The order carries total_outstanding the way Shopify does (COD balance), and the UPI reference (UTR) as pay_ref, so a bank statement row with that UTR matches the order in Finance.
 *
 * Nothing here touches wch.php. Own tables: wmo_order. Setting wmo_on (default 1) switches the whole thing off.
 *   wmo.shot_read POST {image(base64), mime}            → what Claude reads on a payment screenshot {amount, utr, date, status, payer, dup}
 *   wmo.create    POST {phone, pay, total, paid, utr, ml, lines[{vid,qty}], chains[{vid,qty}], shot?, note?}  → {order}
 *   wmo.send      POST {id}                             → sends the link into the chat
 *   wmo.list      GET  {phone}                          → this chat's manual orders
 *   wmo.cancel    POST {id}
 *   wmo.form      GET/POST {t}   PUBLIC: the customer's address page (HTML)        wmo.pin  GET {pin}  PUBLIC: city + state of a pincode
 * PHP 7.4 safe.
 */
if (!isset($pdo) || !function_exists('json_response')) { return; }

if (!function_exists('wmo_tables')) {

function wmo_on(PDO $pdo): bool { return (string)setting_get($pdo, 'wmo_on', '1') !== '0'; }
function wmo_tables(PDO $pdo): bool
{
    static $ok = null; if ($ok !== null) return $ok;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS wmo_order (id INT AUTO_INCREMENT PRIMARY KEY, order_no VARCHAR(16) NOT NULL DEFAULT '', token CHAR(32) NOT NULL, phone VARCHAR(12) NOT NULL, emp_id INT NOT NULL DEFAULT 0,
            assign_emp INT NOT NULL DEFAULT 0, status VARCHAR(10) NOT NULL DEFAULT 'draft', pay VARCHAR(8) NOT NULL DEFAULT 'prepaid', total_p BIGINT NOT NULL DEFAULT 0, paid_p BIGINT NOT NULL DEFAULT 0, cod_p BIGINT NOT NULL DEFAULT 0,
            utr VARCHAR(40) NOT NULL DEFAULT '', ml INT NOT NULL DEFAULT 0, lines_json MEDIUMTEXT NULL, shot_mime VARCHAR(20) NOT NULL DEFAULT '', shot_b64 MEDIUMTEXT NULL, shot_json TEXT NULL, src VARCHAR(12) NOT NULL DEFAULT '',
            cust_json TEXT NULL, phone_match TINYINT NOT NULL DEFAULT 1, shop_id BIGINT NULL, note VARCHAR(255) NOT NULL DEFAULT '', created_at DATETIME NOT NULL, sent_at DATETIME NULL, opened_at DATETIME NULL, confirmed_at DATETIME NULL,
            cancelled_at DATETIME NULL, UNIQUE KEY uq_wmo_tok (token), KEY k_wmo_phone (phone, status), KEY k_wmo_utr (utr)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        foreach (['channel' => "VARCHAR(12) NOT NULL DEFAULT ''", 'sr_order_id' => "VARCHAR(24) NOT NULL DEFAULT ''", 'sr_note' => "VARCHAR(255) NOT NULL DEFAULT ''", 'otype' => "VARCHAR(10) NOT NULL DEFAULT ''", 'addr_json' => 'TEXT NULL', 'gateway' => "VARCHAR(24) NOT NULL DEFAULT ''", 'shot2_mime' => "VARCHAR(20) NOT NULL DEFAULT ''", 'shot2_b64' => 'MEDIUMTEXT NULL', 'proof_json' => 'TEXT NULL', 'trk_no' => "VARCHAR(40) NOT NULL DEFAULT ''", 'trk_courier' => "VARCHAR(30) NOT NULL DEFAULT ''", 'trk_adm' => 'TINYINT NOT NULL DEFAULT 0', 'edits_json' => 'TEXT NULL', 'old_order' => "VARCHAR(40) NOT NULL DEFAULT ''", 'rx_reason' => "VARCHAR(200) NOT NULL DEFAULT ''", 'handler_emp' => 'INT NOT NULL DEFAULT 0', 'cx_case' => 'INT NOT NULL DEFAULT 0', 'handler_at' => 'DATETIME NULL', 'handler_done' => 'DATETIME NULL'] as $c => $def) { try { if (!$pdo->query("SHOW COLUMNS FROM wmo_order LIKE '$c'")->fetch()) $pdo->exec("ALTER TABLE wmo_order ADD COLUMN $c $def"); } catch (PDOException $e) { } }      // the Shiprocket order id and the last note
        try { $pdo->exec("CREATE TABLE IF NOT EXISTS wmo_rx_hand (id INT AUTO_INCREMENT PRIMARY KEY, order_id INT NOT NULL, emp_id INT NOT NULL, given_at DATETIME NULL, done_at DATETIME NULL, UNIQUE KEY uq_rxh (order_id, emp_id), KEY k_rxh_emp (emp_id, done_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $pdo->exec("INSERT IGNORE INTO wmo_rx_hand (order_id, emp_id, given_at, done_at) SELECT id, handler_emp, COALESCE(handler_at, NOW()), handler_done FROM wmo_order WHERE handler_emp > 0"); } catch (Throwable $e) { error_log('wmo_rx_hand: ' . $e->getMessage()); }      // several people can have one order; an order given to one person before this table is carried over (new gives clear the old column)
        try { $rc = $pdo->query("SHOW COLUMNS FROM wmo_order LIKE 'rx_reason'")->fetch(); if ($rc && stripos((string)$rc['Type'], 'varchar(200)') === false) $pdo->exec("ALTER TABLE wmo_order MODIFY rx_reason VARCHAR(200) NOT NULL DEFAULT ''"); } catch (Throwable $e) { }      // the reason can hold several choices and typed words
        return $ok = true;
    } catch (PDOException $e) { error_log('wmo_tables: ' . $e->getMessage()); return $ok = false; }
}

/** ⚖ grams per bottle size, DATED: setting wmo_weight = {hist: [{from, sizes, chain, other, pack, by, at}]}. An order is weighed with the version in force on its date, so a change made today never rewrites old orders.
 *  Edited on Admin → Rates & weights. A size not typed in a version is worked out from its ml. */
function wmo_weight_hist(PDO $pdo): array
{
    static $memo = null; if ($memo !== null) return $memo;
    $j = json_decode((string)setting_get($pdo, 'wmo_weight', ''), true); if (!is_array($j)) $j = [];
    $h = isset($j['hist']) && is_array($j['hist']) ? $j['hist'] : ((isset($j['sizes']) || isset($j['pack'])) ? [['from' => '1970-01-01'] + $j] : []);   // the first version (one set, no dates) keeps working
    $out = []; foreach ($h as $e) { if (!is_array($e) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($e['from'] ?? ''))) continue;
        $sz = []; foreach ((array)($e['sizes'] ?? []) as $k => $v) if (is_numeric($k) && is_numeric($v) && (float)$v >= 0) $sz[(string)(0 + $k)] = (int)round((float)$v);
        $f = function ($v, $d) { return (is_numeric($v) && (float)$v >= 0) ? (int)round((float)$v) : $d; };
        $out[] = ['from' => (string)$e['from'], 'sizes' => $sz, 'chain' => $f($e['chain'] ?? null, 40), 'other' => $f($e['other'] ?? null, 100), 'pack' => $f($e['pack'] ?? null, 60), 'by' => (string)($e['by'] ?? ''), 'at' => (string)($e['at'] ?? '')]; }
    usort($out, function ($x, $y) { return strcmp($x['from'], $y['from']); }); return $memo = $out;
}
function wmo_weights(PDO $pdo, string $date = ''): array
{
    $date = preg_match('/^\d{4}-\d{2}-\d{2}/', $date) ? substr($date, 0, 10) : date('Y-m-d'); $pick = null;
    foreach (wmo_weight_hist($pdo) as $e) if ($e['from'] <= $date) $pick = $e;
    return $pick ?: ['from' => '', 'sizes' => [], 'chain' => 40, 'other' => 100, 'pack' => 60];
}
/** ✅ the rules of the payment proof, changeable on Admin → Rates & weights (setting wmo_proof) */
function wmo_proof_cfg(PDO $pdo): array
{
    $j = json_decode((string)setting_get($pdo, 'wmo_proof', ''), true); if (!is_array($j)) $j = [];
    return ['days' => max(1, min(60, (int)($j['days'] ?? 3))), 'tol' => max(0, min(100, (float)($j['tol'] ?? 1)))];
}
function wmo_line_weight(array $W, array $l): int
{
    $q = max(1, (int)($l['qty'] ?? 1)); if (!empty($l['chain'])) return $q * (int)$W['chain'];
    $ml = (int)($l['ml'] ?? 0); if ($ml <= 0 && preg_match('/(\d+)\s*ml/i', (string)($l['label'] ?? ''), $m)) $ml = (int)$m[1];
    if ($ml <= 0) return $q * (int)$W['other'];
    return $q * (isset($W['sizes'][(string)$ml]) ? (int)$W['sizes'][(string)$ml] : (int)round($ml * 1.6 + 55));      // glass + liquid + cap when the size has no typed weight
}
// ------------------------------------------------------------------------------------------------------------------ small helpers
/** ↩ RTO resend / 🔁 Exchange: a parcel that goes out AGAIN. It is a real parcel (Dispatch, Shiprocket, the perfume list) but NOT a sale: it is written to the Orders
 *  table with total 0, without the salesperson's tag and without an allocation, so no sales total, collection, commission or target counts it. The real amounts stay in wmo_order. */
function wmo_is_rx($otype): bool { return in_array((string)$otype, ['rto', 'exchange'], true); }
function wmo_rx_emps(PDO $pdo): array { $j = json_decode((string)setting_get($pdo, 'wmo_rto_emps', '[]'), true); return is_array($j) ? array_values(array_unique(array_filter(array_map('intval', $j)))) : []; }
/** who may make an RTO resend / Exchange order: Admin, HR and the employees Admin ticked */
/** Does this person sit on the Exchange or the Resend desk of Complaints? He makes RTO resend / Exchange orders from the complaint itself. */
function wmo_is_cx_desk(PDO $pdo, int $emp): bool
{
    if ($emp <= 0) return false;
    try { $q = $pdo->prepare("SELECT 1 FROM bd_holders h JOIN bd_seats s ON s.id = h.seat_id WHERE s.code IN ('complaints.exchange', 'complaints.resend') AND h.emp_id = ? LIMIT 1"); $q->execute([$emp]); return (bool)$q->fetchColumn(); } catch (Throwable $e) { return false; }
}
function wmo_rx_ok(PDO $pdo, array $auth): bool { if (in_array((string)($auth['role'] ?? ''), ['Admin', 'HR'], true)) return true; $e = (int)($auth['employee_id'] ?? 0); return $e > 0 && (in_array($e, wmo_rx_emps($pdo), true) || wmo_is_cx_desk($pdo, $e)); }
function wmo_p($rupees): int { return (int)round(((float)$rupees) * 100); }
function wmo_rs(int $p): string { return '₹' . ($p % 100 === 0 ? number_format($p / 100, 0, '.', ',') : number_format($p / 100, 2, '.', ',')); }
function wmo_phone10($s): string { return substr(preg_replace('/\D+/', '', (string)$s), -10); }
function wmo_clip($s, int $n): string { return mb_substr(trim(preg_replace('/\s+/u', ' ', (string)$s)), 0, $n); }
/** The synthetic shopify_id of a manual order: far above every real Shopify id (those are below 1e14), still exact in JavaScript. */
function wmo_sid(int $id): int { return 7000000000000000 + $id; }
function wmo_store_key(): string { $s = function_exists('shopify_stores') ? array_keys(shopify_stores()) : []; return in_array('tmperfumehouse', $s, true) ? 'tmperfumehouse' : ($s[0] ?? 'tmperfumehouse'); }
function wmo_link(string $token): string
{
    $base = defined('APP_URL') && APP_URL ? rtrim((string)APP_URL, '/') : ((!empty($_SERVER['HTTPS']) || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $dir = isset($_SERVER['SCRIPT_NAME']) ? rtrim(dirname((string)$_SERVER['SCRIPT_NAME']), '/\\') : '/empmanagment';
    return $base . ($dir === '' || $dir === '.' ? '' : $dir) . '/wmo_form.php?t=' . $token;
}
/** Split $totalP over $weights so that the parts add up EXACTLY (whole rupees when possible, else paise); every part at least 1 paise. */
function wmo_split(int $totalP, array $weights): array
{
    $n = count($weights); if ($n === 0) return []; if ($n === 1) return [$totalP];
    $sum = array_sum($weights); if ($sum <= 0) { $weights = array_fill(0, $n, 1); $sum = $n; }
    $out = [];
    foreach ([100, 1] as $unit) {
        $out = []; $acc = 0; for ($i = 0; $i < $n - 1; $i++) { $a = (int)(round($totalP * $weights[$i] / $sum / $unit) * $unit); $out[] = $a; $acc += $a; }
        $out[] = $totalP - $acc; $ok = true; foreach ($out as $a) if ($a <= 0) $ok = false; if ($ok) return $out;
    }
    return $out;
}
/** Query / Campaign for the allocation: the same rule as every automatic allocation (order_chat_type: campaign number, Campaign / Community chat,
 *  or our campaign sent in the 7 days before). Falls back to the chat's source saved on the order. */
function wmo_alloc_type(PDO $pdo, array $r): string
{
    if (in_array((string)($r['otype'] ?? ''), ['query', 'campaign'], true)) return (string)$r['otype'];   // the salesperson said where this order came from (the Manual order page)
    if (function_exists('order_chat_type')) {
        try {
            try { $q = $pdo->prepare("SELECT c.phone, c.source, COALESCE(n.camp_tag, 0) AS camp_tag FROM wa_contacts c LEFT JOIN wa_numbers n ON n.id = c.last_number_id WHERE c.phone = ?"); $q->execute([(string)$r['phone']]); }
            catch (Throwable $e) { $q = $pdo->prepare("SELECT phone, source, 0 AS camp_tag FROM wa_contacts WHERE phone = ?"); $q->execute([(string)$r['phone']]); }
            $c = $q->fetch(PDO::FETCH_ASSOC) ?: ['phone' => (string)$r['phone'], 'source' => (string)$r['src']];
            return order_chat_type($pdo, $c, time());
        } catch (Throwable $e) { }
    }
    return in_array((string)$r['src'], ['campaign', 'community'], true) ? 'campaign' : 'query';
}
function wmo_emp(PDO $pdo, int $id): array
{
    if ($id <= 0) return ['name' => '', 'tag' => ''];
    try { $q = $pdo->prepare("SELECT full_name, sales_tag FROM employees WHERE employee_id = ?"); $q->execute([$id]); $r = $q->fetch(); return $r ? ['name' => (string)$r['full_name'], 'tag' => trim((string)$r['sales_tag'])] : ['name' => '', 'tag' => '']; }
    catch (Throwable $e) { return ['name' => '', 'tag' => '']; }
}
/** 5 attempts per minute per visitor and key: the customer page and the pincode lookup are public. */
function wmo_throttle(string $key, int $max): bool
{
    $f = sys_get_temp_dir() . '/hrms_wmo_' . md5($key . '|' . ($_SERVER['REMOTE_ADDR'] ?? '') . '|' . date('Hi')); $n = is_file($f) ? (int)@file_get_contents($f) : 0; if ($n >= $max) return false; @file_put_contents($f, (string)($n + 1)); return true;
}

// ------------------------------------------------------------------------------------------------------------------ the lines and the money
/** Looks the chosen variants up in the Shopify catalogue copy (wch_var / wch_prod) and splits the money. Returns [lines, perfumeMl, error]. */
function wmo_lines(PDO $pdo, int $totalP, array $perf, array $chains, array $singles = [], array $keep = [], bool $free = false): array   // $keep: product ids already in the order (Update order): they stay even when they went out of stock since
{
    $want = []; $sPrice = [];
    foreach ([['perfume', $perf, 20], ['chain', $chains, 5], ['single', $singles, 50]] as [$kind, $arr, $max]) foreach ($arr as $x) {
        if (!is_array($x)) continue; $vid = (int)($x['vid'] ?? 0); $q = (int)($x['qty'] ?? 0); if ($vid <= 0 || $q < 1) continue; $want[$vid] = ['kind' => $kind, 'qty' => min($max, $q)] + ($want[$vid] ?? []);
        if ($kind === 'single') $sPrice[$vid] = wmo_p($x['price'] ?? 0);
    }
    if (!$want) return [[], 0, 'Pick at least one product.'];
    try {
        $in = implode(',', array_fill(0, count($want), '?'));
        $st = $pdo->prepare("SELECT v.vid, v.pid, v.sku, v.title vtitle, v.ml, v.price_p, v.avail, p.title, p.short, p.kind FROM wch_var v JOIN wch_prod p ON p.pid = v.pid WHERE v.vid IN ($in)"); $st->execute(array_keys($want)); $rows = $st->fetchAll();
    } catch (Throwable $e) { return [[], 0, 'The product catalogue is not ready. Refresh it once (Sales → WhatsApp → Chain cart) and try again.']; }
    $by = []; foreach ($rows as $r) { if ($r['ml'] === null && function_exists('wch_title_ml10') && ($m10 = wch_title_ml10((string)$r['title'])) !== null) $r['ml'] = $m10; $by[(int)$r['vid']] = $r; }
    $L = []; $chainP = 0; $ml = 0; $singleP = 0;
    foreach ($want as $vid => $w) {
        $r = $by[$vid] ?? null; if (!$r) return [[], 0, 'A product is not in the catalogue any more. Search it again.'];
        if ((int)$r['avail'] !== 1 && !in_array((int)$vid, $keep, true)) return [[], 0, trim((string)($r['short'] ?: $r['title'])) . ' is out of stock.'];
        if ($w['kind'] === 'single') {   // 🧴 shower gel, beard balm, attar … : one product, its OWN price (the shop price unless the salesperson changed it), never shared with the perfumes
            if ((string)$r['kind'] !== 'other') return [[], 0, trim((string)($r['short'] ?: $r['title'])) . ' is a perfume or chain: add it in the perfume / chain box.'];
            $up = $sPrice[$vid] ?? 0; if ($free && $up < 100) $up = max(100, (int)$r['price_p']); if ($up < 100 || $up > 50000000) return [[], 0, 'Type the price of ' . trim((string)($r['short'] ?: $r['title'])) . ' (₹1 to ₹500000).'];
            $L[] = ['vid' => (int)$vid, 'sku' => (string)$r['sku'], 'pid' => (int)$r['pid'], 'title' => (string)$r['title'], 'short' => (string)($r['short'] ?: $r['title']), 'label' => trim((string)$r['vtitle']) === 'Default Title' ? '' : trim((string)$r['vtitle']), 'ml' => null, 'qty' => (int)$w['qty'], 'mrp_p' => (int)$r['price_p'], 'chain' => false, 'single' => true, 'unit_p' => $up, 'total_p' => $up * (int)$w['qty']]; $singleP += $up * (int)$w['qty']; continue;
        }
        $isChain = (string)$r['kind'] === 'chain'; if ($isChain !== ($w['kind'] === 'chain')) return [[], 0, 'A chain was picked as a perfume (or the other way round). Search it again.'];
        $mrp = (int)$r['price_p']; $label = $r['ml'] !== null ? (int)$r['ml'] . ' ml' : trim((string)$r['vtitle']);
        $L[] = ['vid' => (int)$vid, 'sku' => (string)$r['sku'], 'pid' => (int)$r['pid'], 'title' => (string)$r['title'], 'short' => (string)($r['short'] ?: $r['title']), 'label' => $label, 'ml' => $r['ml'] === null ? null : (int)$r['ml'], 'qty' => (int)$w['qty'], 'mrp_p' => $mrp, 'chain' => $isChain, 'total_p' => 0];
        if ($isChain) $chainP += $mrp * (int)$w['qty']; elseif ($r['ml'] !== null) $ml += (int)$r['ml'] * (int)$w['qty'];
    }
    if ($free) {   // ↩ RTO resend / Exchange: the amount is whatever is collected again (it may be ₹0 or ₹1), shared over the lines by their shop price
        $parts = $totalP > 0 ? wmo_split($totalP, array_map(fn($l) => max(1, (int)$l['mrp_p'] * (int)$l['qty']), $L)) : array_fill(0, count($L), 0);
        foreach ($L as $i => $l) { $L[$i]['total_p'] = max(0, (int)($parts[$i] ?? 0)); if (!empty($l['single'])) $L[$i]['unit_p'] = (int)round($L[$i]['total_p'] / max(1, (int)$l['qty'])); }
        return [$L, $ml, ''];
    }
    $pi = []; foreach ($L as $i => $l) if (!$l['chain'] && empty($l['single'])) $pi[] = $i;
    $perfP = $totalP - $chainP - $singleP; $pieces = 0; foreach ($pi as $i) $pieces += $L[$i]['qty'];
    if (!$pi) { if (!$singleP) return [[], 0, 'Pick at least one perfume or product.']; if ($perfP !== 0) return [[], 0, 'With no perfume, the order total must equal the products' . ($chainP ? ' + chain' : '') . ' (' . wmo_rs($chainP + $singleP) . ').']; }
    elseif ($perfP < $pieces * 1000) return [[], 0, 'After the chain / other products (' . wmo_rs($chainP + $singleP) . ' at their own prices) too little is left for the perfumes. Raise the total or remove something.'];
    foreach ($L as $i => $l) if ($l['chain']) $L[$i]['total_p'] = $l['mrp_p'] * $l['qty'];
    if ($pi) { $parts = wmo_split($perfP, array_map(fn($i) => max(1, $L[$i]['mrp_p'] * $L[$i]['qty']), $pi)); foreach ($pi as $k => $i) $L[$i]['total_p'] = $parts[$k]; }
    return [$L, $ml, ''];
}
/** 🏷 No Name order (owner, 17 Nov): no catalogue product is picked. "No name 20 / 50 / 100 ml" lines (a price and a quantity each: they count in the order's ML, so the ML commission chart pays them) and an optional 🚗 Car kit line
 *  (a price and a quantity: paid a flat % of its price, default 6, setting carkit_pct). Returns [lines, ml, error, total in paise]. */
function wmo_noname_lines(array $nn, array $ck): array
{
    $L = []; $ml = 0; $sum = 0;
    foreach ($nn as $x) {
        if (!is_array($x)) continue; $m = (int)($x['ml'] ?? 0); $q = (int)($x['qty'] ?? 0); if ($q < 1) continue; $q = min(500, $q);
        if (!in_array($m, [10, 20, 50, 100], true)) return [[], 0, 'No Name comes in 10, 20, 50 or 100 ml.', 0];
        $pr = wmo_p($x['price'] ?? 0); if ($pr < 5000 || $pr > 5000000) return [[], 0, 'Type the price of one No name ' . $m . ' ml (₹50 to ₹50000).', 0];
        $L[] = ['vid' => -$m, 'sku' => 'NONAME-' . $m, 'pid' => 0, 'title' => 'No name ' . $m . ' ml', 'short' => 'No name', 'label' => $m . ' ml', 'ml' => $m, 'qty' => $q, 'mrp_p' => $pr, 'chain' => false, 'noname' => true, 'unit_p' => $pr, 'total_p' => $pr * $q];
        $ml += $m * $q; $sum += $pr * $q;
    }
    $cq = (int)($ck['qty'] ?? 0);
    if ($cq > 0) {
        $cq = min(500, $cq); $pr = wmo_p($ck['price'] ?? 0); if ($pr < 5000 || $pr > 5000000) return [[], 0, 'Type the price of one Car kit (₹50 to ₹50000).', 0];
        $L[] = ['vid' => -1, 'sku' => 'CARKIT', 'pid' => 0, 'title' => 'Car kit', 'short' => 'Car kit', 'label' => '', 'ml' => null, 'qty' => $cq, 'mrp_p' => $pr, 'chain' => false, 'single' => true, 'carkit' => true, 'unit_p' => $pr, 'total_p' => $pr * $cq]; $sum += $pr * $cq;
    }
    if (!$L) return [[], 0, 'Add at least one No Name or Car kit piece.', 0];
    return [$L, $ml, '', $sum];
}
/** Shopify-shaped line items of the order lines (for the ML / colour / chain helpers of the Orders pages). */
function wmo_line_items(array $L): array
{
    $o = []; foreach ($L as $l) $o[] = ['title' => $l['title'], 'name' => $l['title'] . ($l['label'] !== '' ? ' - ' . $l['label'] : ''), 'variant_title' => $l['label'], 'quantity' => (int)$l['qty'], 'price' => round($l['total_p'] / 100 / max(1, (int)$l['qty']), 2), 'total_discount' => 0, 'sku' => '']; return $o;
}

// ------------------------------------------------------------------------------------------------------------------ the payment screenshot
/** The order number that still HOLDS this payment reference (UTR / payment ID), or ''. An order cancelled on the Orders / Allocation page or removed from the manual orders no longer holds it, so the same payment can pay a new order. */
function wmo_ref_used(PDO $pdo, string $ref): string
{
    if ($ref === '') return '';
    try {
        $q = $pdo->prepare("SELECT id, order_no FROM wmo_order WHERE utr = ? AND status <> 'cancelled' ORDER BY id DESC LIMIT 20"); $q->execute([$ref]); $store = wmo_store_key();
        foreach ($q->fetchAll() as $r) {
            $gone = false; try { $c = $pdo->prepare("SELECT 1 FROM order_cancels WHERE source = ? AND order_id = ? LIMIT 1"); $c->execute([$store, (string)wmo_sid((int)$r['id'])]); $gone = (bool)$c->fetchColumn(); } catch (Throwable $e) { }
            if (!$gone) return (string)$r['order_no'];
        }
    } catch (Throwable $e) { }
    return '';
}
/** 👤 Other receivers whose payments are accepted like TM Perfume House's (owner 18 Nov: Neel Nayankumar Gandhi). More can be added in the setting wmo_receivers (one name per line); matched on the words of the name, any case / order. */
function wmo_receivers(PDO $pdo): array
{
    $l = ['Neel Nayankumar Gandhi']; try { foreach (preg_split('/[\r\n,]+/', (string)setting_get($pdo, 'wmo_receivers', '')) as $x) { $x = trim($x); if ($x !== '') $l[] = $x; } } catch (Throwable $e) { }
    return array_values(array_unique($l));
}
function wmo_receiver_match(PDO $pdo, string $name): bool
{
    $w = function ($t) { $t = preg_replace('/[^a-z0-9 ]+/', ' ', mb_strtolower($t)); return array_values(array_filter(explode(' ', $t))); };
    $n = $w($name); if (count($n) < 2) return false;
    foreach (wmo_receivers($pdo) as $r) { $rw = $w($r); if (!$rw) continue; $hit = 0; foreach ($rw as $x) foreach ($n as $y) if ($x === $y || (strlen($y) >= 4 && (strpos($x, $y) === 0 || strpos($y, $x) === 0))) { $hit++; break; } if ($hit >= min(count($rw), 2)) return true; }   // the name on the screen may be cut ("NEEL NAYANKUMAR GAN…")
    return false;
}
function wmo_read_shot(PDO $pdo, string $b64, string $mime, string $side = 'customer'): array
{
    $ck = 'wmo_rd5_' . $side . '_' . sha1($b64); if (function_exists('wa_cpc_get') && ($hit = wa_cpc_get($pdo, $ck)) && !empty($hit['v']) && $hit['age'] < 7200) { $o = $hit['v']; $o['dup'] = ''; if (!empty($o['utr']) && wmo_tables($pdo)) $o['dup'] = wmo_ref_used($pdo, (string)$o['utr']); return $o; }
    $sys = "You read a screenshot of a UPI / QR payment (PhonePe, Google Pay, Paytm, a bank app …) that a customer sent to TM Perfume House. The business also receives money under its parent company name \"Fourpirates Ventures LLP\" (also written Fourpirates / Four Pirates), including Razorpay receipts and payment-link receipts that may carry a PAID stamp: these are VALID, never mention them as a wrong receiver. Payments made to these named people are ALSO VALID and count as paid to us (the name may be cut with …): " . implode(', ', wmo_receivers($pdo)) . ". "
        . " Return JSON: ok = true only if it really is a payment confirmation; amount = the amount paid in rupees as a number (0 if unclear); "
        . "utr = the UPI reference / UTR / transaction id exactly as printed (digits and letters only, empty if none); date = the payment date and time as printed; status = success | failed | pending | unknown; payer = the payer's name if shown; paid_to = the name of the receiver / 'Paid to' / merchant exactly as printed (empty if none); app = the app; note = one short sentence of anything odd "
        . "(edited look, a different date, a receiver that is neither TM Perfume House nor Fourpirates Ventures LLP, amount unclear). Never invent a number. "
        . "to_us = true when the receiver / merchant shown is TM Perfume House or Fourpirates Ventures LLP (or the screen is our Razorpay / Quick / bank / PhonePe-business receipt), false when it is someone else, false when no receiver is shown. "
        . "gateway = where the money came through, judged from the logo, the wording and the layout: Razorpay (Razorpay logo or a pay_… payment id), Quick (the Quick logo), UPI QR (a UPI collection seen in a UPI app or a business app: PhonePe, Paytm, BHIM, Google Pay), Bank transfer (IMPS / NEFT / RTGS / an account credit), or Other."
                . " PAYMENT-LINK / CARD payments: when the payment went through a Razorpay or Quick (GoKwik) link or a card, there is no UTR; then utr = the gateway's PAYMENT ID (for example KWIKWH…, pay_…) exactly as printed, kind = link (or card), and phone / cname = the customer's phone and name shown on that screen (digits only for the phone). On a UPI app kind = upi, on a bank screen kind = bank. "
        . "BANK / CARD SMS: a bank SMS such as \"Spent Rs.1740 On HDFC Bank Card 3311 At FOURPIRATES VENTURE On 2026-11-21:22:35:14\" (or \"Rs … debited / paid to FOURPIRATES VENTURE\") is a valid confirmation of a card payment to the business: ok = true, status = success, kind = card, amount = the rupees, utr = EMPTY (an SMS has no payment id — never put the card number there), date = the date and time as printed, paid_to = the merchant as printed, to_us = true when the merchant is FOURPIRATES / Four Pirates / Fourpirates Ventures. "
        . "BANK ACCOUNT STATEMENT (owner, 22 Nov): a statement / account-statement screen or PDF page of OUR account (Account name FOURPIRATES VENTURES LLP, ICICI Bank) with a transaction row is a valid receiving-side proof. When the row has a DEPOSIT (Cr) amount, the money came IN: ok = true, status = success, kind = bank, gateway = Bank transfer, amount = that Deposit (Cr) amount (a Withdrawal (Dr) row is NOT a payment to us: ok = false), date = the Transaction date as printed, to_us = true, paid_to = FOURPIRATES VENTURES LLP, payer = the sender's name inside the Description (for example RITHVIKENT), utr = the bank reference number inside the Description such as the 12-digit IMPS / UPI / NEFT number (for example \"MMT/IMPS/6326170401 59/IMPS/RITHVIKENT/Axis Bank\" gives 632617040159 — the number may be broken by a line wrap: join the digits and ignore spaces); if the statement has several rows read only the first credit row and say so in note. Never use the Transaction ID (S809267) or the account number as the utr. "
        . "GENERIC SUCCESS PAGE: a page that only says the payment was successful (for example \"Congratulations! Your payment has been successfully processed\" on pay.gokwik.co or a Razorpay page) with no amount, no reference and no date is NOT a failure: return ok = true, status = success, amount = 0, generic = true, gateway from its logo / domain. "
        . ($side === 'receiver' ? " THIS screenshot is from the RECEIVING side (our business app, bank app / SMS, or the Razorpay / Quick dashboard or receipt), not the customer's paid screen: read the credited amount, the UTR / RRN / bank reference and the status of the credit." : '');
    $sch = ['type' => 'OBJECT', 'properties' => ['ok' => ['type' => 'BOOLEAN'], 'amount' => ['type' => 'NUMBER'], 'utr' => ['type' => 'STRING'], 'date' => ['type' => 'STRING'], 'status' => ['type' => 'STRING'], 'payer' => ['type' => 'STRING'], 'paid_to' => ['type' => 'STRING'], 'app' => ['type' => 'STRING'], 'note' => ['type' => 'STRING'], 'to_us' => ['type' => 'BOOLEAN'], 'gateway' => ['type' => 'STRING'], 'phone' => ['type' => 'STRING'], 'cname' => ['type' => 'STRING'], 'kind' => ['type' => 'STRING'], 'generic' => ['type' => 'BOOLEAN']], 'required' => ['ok', 'amount', 'utr', 'date', 'status', 'payer', 'paid_to', 'app', 'note', 'to_us', 'gateway', 'phone', 'cname', 'kind', 'generic']];
    [$ok, $v, $why] = convo_ai($sys, [['text' => 'Read this payment screenshot.'], ['inlineData' => ['mimeType' => $mime, 'data' => $b64]]], $sch, false, 700, 'claude');
    if (!$ok) return ['error' => 'Claude could not read it: ' . mb_substr((string)$why, 0, 160) . ' You can type the amount yourself.'];
    $utr = preg_replace('/[^A-Za-z0-9]/', '', (string)($v['utr'] ?? ''));
    if (empty($v['to_us']) && wmo_receiver_match($pdo, (string)($v['paid_to'] ?? ''))) $v['to_us'] = true;   // paid to an accepted person (Neel Nayankumar Gandhi)
    if (empty($v['ok']) && (float)($v['amount'] ?? 0) > 0 && (string)($v['status'] ?? '') === 'success' && wmo_receiver_match($pdo, (string)($v['paid_to'] ?? ''))) { $v['ok'] = true; $v['note'] = ''; }
    if (empty($v['ok']) && (float)($v['amount'] ?? 0) > 0 && (string)($v['status'] ?? '') === 'success' && preg_match('/four\s*pirates?/i', (string)($v['note'] ?? '') . ' ' . (string)($v['app'] ?? ''))) { $v['ok'] = true; $v['note'] = ''; }   // paid to our parent company (Fourpirates Ventures LLP): valid
    $out = ['ok' => !empty($v['ok']), 'amount' => round(max(0, (float)($v['amount'] ?? 0)), 2), 'utr' => mb_substr($utr, 0, 40), 'date' => wmo_clip($v['date'] ?? '', 40), 'status' => in_array(($v['status'] ?? ''), ['success', 'failed', 'pending'], true) ? $v['status'] : 'unknown', 'payer' => wmo_clip($v['payer'] ?? '', 60), 'app' => wmo_clip($v['app'] ?? '', 30), 'note' => wmo_clip($v['note'] ?? '', 200), 'to_us' => !empty($v['to_us']), 'gateway' => wmo_gateway_name((string)($v['gateway'] ?? '')), 'phone' => substr(preg_replace('/\D+/', '', (string)($v['phone'] ?? '')), -10), 'cname' => wmo_clip($v['cname'] ?? '', 60), 'kind' => in_array(($v['kind'] ?? ''), ['upi', 'link', 'card', 'bank'], true) ? $v['kind'] : 'other', 'generic' => !empty($v['generic']) && (string)($v['status'] ?? '') === 'success', 'pers' => wmo_receiver_match($pdo, (string)($v['paid_to'] ?? '')), 'paid_to' => wmo_clip($v['paid_to'] ?? '', 60), 'dup' => '', 'sms' => false];   // pers = paid to an accepted PERSON (Neel Nayankumar Gandhi): no UTR is asked
    if ($out['pers'] && $out['utr'] === '' && $out['amount'] > 0) $out['utr'] = 'P' . mb_substr(preg_replace('/\D+/', '', (string)$out['date']), 0, 14) . 'R' . (int)round($out['amount']);   // a payment to a person has no UTR asked: a reference made from the screen's date and amount, so the same screenshot cannot pay two orders
    // 💳 a bank / card SMS ("Spent Rs.1740 On HDFC Bank Card 3311 At FOURPIRATES VENTURE On 2026-11-21:22:35:14"): paid to our company by card — valid proof; it has no UTR / payment id, so a reference is made from its date and amount (the same SMS cannot pay two orders)
    if ($out['kind'] === 'card' && $out['utr'] === '' && $out['amount'] > 0 && $out['status'] === 'success' && ($out['to_us'] || preg_match('/four\s*pirates?/i', $out['paid_to']))) {
        $out['date'] = preg_replace('/(\d{4}-\d{2}-\d{2}):(\d{2}:\d{2}(?::\d{2})?)/', '$1 $2', $out['date']); $dd = preg_replace('/\D+/', '', $out['date']);
        $out['to_us'] = true; $out['ok'] = true; $out['sms'] = true; $out['utr'] = 'K' . mb_substr($dd, 0, 14) . 'R' . (int)round($out['amount']);
    }
    if ($out['generic']) { $out['ok'] = true; $out['status'] = 'success'; }   // a generic "payment successful" page of the gateway: not a failure, it only carries no amount
    if (function_exists('wa_cpc_put')) { try { wa_cpc_put($pdo, $ck, $out); } catch (Throwable $e) { } }
    if ($out['utr'] !== '' && wmo_tables($pdo)) $out['dup'] = wmo_ref_used($pdo, $out['utr']);
    return $out;
}

/** the five gateways the owner uses (13 Nov): Razorpay, Quick, UPI QR, Bank transfer, Cash / COD */
function wmo_gateway_name(string $g): string
{
    $g = strtolower(trim($g)); if ($g === '') return '';
    if (strpos($g, 'razor') !== false) return 'Razorpay'; if (strpos($g, 'quick') !== false) return 'Quick'; if (strpos($g, 'upi') !== false || strpos($g, 'qr') !== false || strpos($g, 'phonepe') !== false || strpos($g, 'paytm') !== false || strpos($g, 'bhim') !== false || strpos($g, 'google') !== false) return 'UPI QR';
    if (strpos($g, 'bank') !== false || strpos($g, 'imps') !== false || strpos($g, 'neft') !== false || strpos($g, 'rtgs') !== false) return 'Bank transfer'; if (strpos($g, 'cash') !== false || strpos($g, 'cod') !== false) return 'Cash / COD'; return 'Other';
}
/** ✅ / ❌ The two screenshots (what the customer paid, what we received) must agree. There is no "maybe": the order goes on, or it does not. */
function wmo_proof_verdict(array $c, array $r, array $cfg = ['days' => 3, 'tol' => 1], string $chatPhone = ''): array
{
    $note = ''; $no = function ($why) { return ['ok' => false, 'reason' => $why, 'amount' => 0, 'utr' => '', 'gateway' => '']; };
    if (!empty($c['error'])) return $no("The customer's screenshot could not be read: " . $c['error']); if (!empty($r['error'])) return $no("The receiver's screenshot could not be read: " . $r['error']);
    $link = in_array($r['gateway'], ['Razorpay', 'Quick'], true) || in_array($r['kind'], ['link', 'card'], true);   // paid through a Razorpay / Quick link or a card: no UTR; the gateway's own screen (payment ID, status, amount, customer) is the proof
    if (!empty($c['sms']) || !empty($r['sms'])) {   // 💳 a bank / card SMS to Fourpirates (amount, date, merchant) is proof on its own: the other screenshot only has to agree when it is readable
        $S = !empty($r['sms']) ? $r : $c; $O = !empty($r['sms']) ? $c : $r;
        if (!empty($O['ok']) && $O['amount'] > 0 && abs($O['amount'] - $S['amount']) > $cfg['tol']) return $no('The amounts differ: the bank SMS shows ' . wmo_rs((int)round($S['amount'] * 100)) . ', the other screenshot ' . wmo_rs((int)round($O['amount'] * 100)) . '.');
        $t = strtotime((string)$S['date']); if ($t && ($t < time() - $cfg['days'] * 86400 || $t > time() + 86400)) return $no('The payment date (' . $S['date'] . ') is not within the last ' . $cfg['days'] . ' days.');
        if ($S['dup'] !== '') return $no('This card payment SMS is already used on order ' . $S['dup'] . '. One payment cannot pay two orders.');
        return ['ok' => true, 'reason' => 'The bank SMS confirms the card payment to Fourpirates (amount, date and merchant).', 'amount' => $S['amount'], 'utr' => $S['utr'], 'gateway' => 'Other', 'note' => 'Card payment verified from the bank SMS.'];
    }
    if (empty($r['ok'])) return $no("The receiver's screenshot is not a payment confirmation. Upload the screen where the money arrived (business app, bank, Razorpay or Quick dashboard).");
    if (in_array($r['status'], ['failed', 'pending'], true)) return $no("The receiver's screen shows the payment as " . $r['status'] . '.');
    if (in_array($c['status'], ['failed', 'pending'], true)) return $no("The customer's screen shows the payment as " . $c['status'] . '.');
    if ($r['amount'] <= 0) return $no("The amount could not be read on the receiver's screenshot.");
    if ($link) {
        if ($r['status'] !== 'success') return $no("The gateway screen does not clearly show the payment as successful (Paid / Success).");
        if ($r['utr'] === '') return $no("The payment ID is not readable on the gateway screenshot. Upload a clearer one.");
        if (empty($r['to_us'])) return $no('The gateway screen is not of TM Perfume House / Fourpirates Ventures LLP.');
        if (empty($c['ok'])) return $no("The customer's screenshot is not a payment confirmation. Upload the paid screen the customer got.");
        if (!$c['generic'] && $c['amount'] > 0 && abs($c['amount'] - $r['amount']) > $cfg['tol']) return $no('The amounts differ: the customer paid ' . wmo_rs((int)round($c['amount'] * 100)) . ', the gateway shows ' . wmo_rs((int)round($r['amount'] * 100)) . '.');
        $cp = substr(preg_replace('/\D+/', '', $chatPhone), -10); if ($cp !== '' && strlen($r['phone']) >= 10 && $cp !== $r['phone']) $note = 'Paid by another number (' . $r['phone'] . ($r['cname'] !== '' && $r['cname'] !== '<UNKNOWN>' ? ', ' . $r['cname'] : '') . ') than this chat (' . $cp . ') — accepted: the payment itself is verified.';   // a customer often pays from his primary / another number: this is a note, never a refusal
        $utr = $r['utr']; $amt = $r['amount']; $dt = [$r];
    } else {
        if (empty($c['ok'])) return $no("The customer's screenshot is not a payment confirmation. Upload the paid screen of the customer.");
        if ($c['status'] !== 'success') return $no("The customer's payment is " . ($c['status'] === 'unknown' ? 'not clearly successful' : $c['status']) . '.');
        if ($c['amount'] <= 0 || $r['amount'] <= 0) return $no('The amount could not be read on both screenshots.'); if (abs($c['amount'] - $r['amount']) > $cfg['tol']) return $no('The amounts differ: the customer paid ' . wmo_rs((int)round($c['amount'] * 100)) . ', the receiver shows ' . wmo_rs((int)round($r['amount'] * 100)) . '.');
        $pers = !empty($c['pers']) || !empty($r['pers']);   // 👤 paid to Neel Nayankumar Gandhi: the UTR is NOT asked (owner, 18 Nov)
        if (!$pers) {
            if ($c['utr'] === '' || $r['utr'] === '') return $no('The UTR is not readable on the ' . ($c['utr'] === '' ? "customer's" : "receiver's") . ' screenshot. Upload a clearer one.');
            $a = strtoupper($c['utr']); $b = strtoupper($r['utr']); if ($a !== $b && !(strlen(min($a, $b)) >= 8 && (strpos($a, $b) !== false || strpos($b, $a) !== false))) return $no('The UTRs do not match: customer ' . $c['utr'] . ', receiver ' . $r['utr'] . '.');
        }
        if (empty($r['to_us']) && !$pers) return $no('The money did not go to TM Perfume House or Fourpirates Ventures LLP.');
        $utr = $c['utr'] !== '' ? $c['utr'] : $r['utr']; $amt = round(($c['amount'] + $r['amount']) / 2, 2); $dt = [$c, $r];
    }
    foreach ($dt as $x) { $t = strtotime(preg_replace(['#(\d{1,2})/(\d{1,2})/(\d{4})#', '/\b(IST|UTC|GMT)\b/i'], ['$1-$2-$3', ''], (string)$x['date'])); if ($t && ($t < time() - $cfg['days'] * 86400 || $t > time() + 86400)) return $no('The payment date (' . $x['date'] . ') is not within the last ' . $cfg['days'] . ' days.'); }
    $dup = $r['dup'] !== '' ? $r['dup'] : $c['dup']; if ($dup !== '') return $no('This ' . ($link ? 'payment ID' : 'UTR') . ' is already used on order ' . $dup . '. One payment cannot pay two orders.');
    $g = $r['gateway'] !== '' && $r['gateway'] !== 'Other' ? $r['gateway'] : ($c['gateway'] !== '' ? $c['gateway'] : ($r['gateway'] ?: 'UPI QR'));
    return ['ok' => true, 'reason' => $link ? 'The gateway screen confirms the payment (payment ID, amount, status, customer).' : 'Both screenshots agree.', 'amount' => $amt, 'utr' => $utr, 'gateway' => $g, 'note' => $note];
}
// ------------------------------------------------------------------------------------------------------------------ Dispatch ▸ Manual orders (every manual order, export, invoice / Shiprocket status)
/** Who may open the Dispatch "Manual orders" list: Admin / HR, the Dispatch and Admin departments, a Sales Head, a Dispatch seat holder, the bosses. */
/** 💰 Our purchase cost per piece (owner, 13 Nov: the same cost for every perfume of one size): {sizes: {"50": 120, …}, chain: ₹, other: ₹}. Used by the FP export (Buying Price). */
function wmo_costs(PDO $pdo): array
{
    $j = json_decode((string)setting_get($pdo, 'fp_cost', ''), true); if (!is_array($j)) $j = [];
    $sz = []; foreach ((array)($j['sizes'] ?? []) as $k => $v) if (is_numeric($k) && is_numeric($v) && (float)$v >= 0) $sz[(string)(0 + $k)] = round((float)$v, 2);
    $f = function ($v) { return (is_numeric($v) && (float)$v >= 0) ? round((float)$v, 2) : null; };
    return ['sizes' => (object)$sz, 'chain' => $f($j['chain'] ?? null), 'other' => $f($j['other'] ?? null)];
}
function wmo_dsp_ok(PDO $pdo, array $auth): bool
{
    if (in_array((string)($auth['role'] ?? ''), ['Admin', 'HR'], true)) return true;
    if (function_exists('user_can') && user_can($auth, 'manual_orders')) return true;      // the 'Manual orders' tick on the Roles page
    $e = (int)($auth['employee_id'] ?? 0); if ($e <= 0) return false;
    try {
        $q = $pdo->prepare("SELECT d.department_name, e.designation FROM employees e LEFT JOIN departments d ON d.department_id = e.department_id WHERE e.employee_id = ?"); $q->execute([$e]); $r = $q->fetch();
        if ($r && (preg_match('/dispatch|admin/i', (string)$r['department_name']) || preg_match('/sales\s*head|dispatch/i', (string)$r['designation']))) return true;
    } catch (Throwable $ex) { }
    try { if (function_exists('bd_who') && !empty(bd_who($pdo, $auth)['manager'])) return true; } catch (Throwable $ex) { }
    try { if (function_exists('dp_can_seat') && (dp_can_seat($pdo, $auth, 'dispatch.tracking') || dp_can_seat($pdo, $auth, 'dispatch.lead'))) return true; } catch (Throwable $ex) { }
    return false;
}
/** The manual orders (WM-xxxxx) of a business-day range with everything the Dispatch people and the export need. */
function wmo_dsp_rows(PDO $pdo, string $from, string $to, string $status, string $pay, string $q, int $limit, int $offset, ?int &$total = null, ?array &$sum = null): array
{
    [$ws, $we] = biz_window($pdo, $from, $to); $w = ["created_at >= ?", "created_at <= ?"]; $a = [$ws, $we];
    $base = $w; $baseA = $a;
    if ($status === 'confirmed' || $status === 'cancelled') { $w[] = "status = ?"; $a[] = $status; } elseif ($status === 'waiting') $w[] = "status IN ('draft', 'sent')";
    if (in_array($pay, ['prepaid', 'partial', 'cod'], true)) { $w[] = "pay = ?"; $a[] = $pay; }
    $q = trim($q); if ($q !== '') { $l = '%' . str_replace(['%', '_'], ['\\%', '\\_'], ltrim($q, '#')) . '%'; $w[] = "(order_no LIKE ? OR phone LIKE ? OR utr LIKE ? OR cust_json LIKE ?)"; array_push($a, $l, $l, $l, $l); }
    $nrx = "COALESCE(otype, '') NOT IN ('rto','exchange')";   // ↩ RTO resend / Exchange rows are listed, but their money is not added to the totals (it is not a sale)
    $c = $pdo->prepare("SELECT COUNT(*), COALESCE(SUM(IF($nrx, total_p, 0)), 0), COALESCE(SUM(IF($nrx, paid_p, 0)), 0), COALESCE(SUM(IF($nrx, cod_p, 0)), 0) FROM wmo_order WHERE " . implode(' AND ', $w)); $c->execute($a); $cr = $c->fetch(PDO::FETCH_NUM); $total = (int)$cr[0];
    $sum = ['total' => $cr[1] / 100, 'prepaid' => $cr[2] / 100, 'cod' => $cr[3] / 100, 'count' => (int)$cr[0]];
    $cs = $pdo->prepare("SELECT status, COUNT(*) n FROM wmo_order WHERE " . implode(' AND ', $base) . " GROUP BY status"); $cs->execute($baseA); $by = ['confirmed' => 0, 'waiting' => 0, 'cancelled' => 0]; foreach ($cs->fetchAll() as $r0) { $k = $r0['status'] === 'confirmed' ? 'confirmed' : ($r0['status'] === 'cancelled' ? 'cancelled' : 'waiting'); $by[$k] += (int)$r0['n']; } $sum['by'] = $by;
    $st = $pdo->prepare("SELECT * FROM wmo_order WHERE " . implode(' AND ', $w) . " ORDER BY id DESC" . ($limit > 0 ? " LIMIT " . (int)$limit . " OFFSET " . (int)$offset : "")); $st->execute($a); $rows = $st->fetchAll(); if (!$rows) return [];
    $names = function_exists('employee_names_by_id') ? employee_names_by_id($pdo) : []; $nos = array_map(fn($r) => (string)$r['order_no'], $rows); $in = implode(',', array_fill(0, count($nos), '?'));
    $inv = []; try { $iq = $pdo->prepare("SELECT id, inv_no, token, sent_at, order_name FROM wch_inv WHERE order_name IN ($in) ORDER BY id"); $iq->execute($nos); foreach ($iq->fetchAll() as $r1) $inv[(string)$r1['order_name']] = $r1; } catch (Throwable $e) { }
    $par = []; try { $nos2 = array_merge($nos, array_map(fn($x) => '#' . $x, $nos)); $in2 = implode(',', array_fill(0, count($nos2), '?')); $pq = $pdo->prepare("SELECT order_name, tracking_no, courier, status FROM dp_dsp_parcels WHERE order_name IN ($in2)"); $pq->execute($nos2); foreach ($pq->fetchAll() as $r2) $par[ltrim((string)$r2['order_name'], '#')] = $r2; } catch (Throwable $e) { }
    $out = [];
    foreach ($rows as $r) {
        $L = json_decode((string)$r['lines_json'], true) ?: []; $cu = json_decode((string)($r['cust_json'] ?? ''), true) ?: []; $ad = json_decode((string)($r['addr_json'] ?? ''), true) ?: []; $no = (string)$r['order_no'];
        $conf = $r['status'] === 'confirmed'; $iv = $inv[$no] ?? null; $pa = $par[$no] ?? null;
        $out[] = ['id' => (int)$r['id'], 'order_no' => $no, 'created_at' => (string)$r['created_at'], 'confirmed_at' => (string)($r['confirmed_at'] ?? ''), 'status' => $conf ? 'confirmed' : ($r['status'] === 'cancelled' ? 'cancelled' : 'waiting'), 'raw_status' => (string)$r['status'],
            'pay' => (string)$r['pay'], 'total' => $r['total_p'] / 100, 'paid' => $r['paid_p'] / 100, 'cod' => $r['cod_p'] / 100, 'utr' => (string)$r['utr'], 'ml' => (int)$r['ml'], 'type' => (string)($r['otype'] ?? ''), 'old_order' => (string)($r['old_order'] ?? ''), 'src' => (string)($r['src'] ?? ''), 'note' => (string)($r['note'] ?? ''),
            'emp' => (string)($names[(int)$r['assign_emp']] ?? ''), 'phone' => (string)$r['phone'], 'has_shot' => (string)($r['shot_mime'] ?? '') !== '',
            'cust' => ['name' => (string)($cu['name'] ?? ($ad['name'] ?? '')), 'phone' => (string)($cu['phone'] ?? $r['phone']), 'phone2' => (string)($cu['phone2'] ?? ''), 'addr1' => (string)($cu['addr1'] ?? ($ad['addr1'] ?? '')), 'addr2' => (string)($cu['addr2'] ?? ''), 'landmark' => (string)($cu['landmark'] ?? ($ad['landmark'] ?? '')), 'pin' => (string)($cu['pin'] ?? ($ad['pin'] ?? '')), 'city' => (string)($cu['city'] ?? ($ad['city'] ?? '')), 'state' => (string)($cu['state'] ?? ($ad['state'] ?? '')), 'email' => (string)($cu['email'] ?? '')],
            'lines' => array_map(fn($l) => ['short' => (string)$l['short'], 'title' => (string)($l['title'] ?? $l['short']), 'label' => (string)($l['label'] ?? ''), 'sku' => (string)($l['sku'] ?? ''), 'qty' => (int)$l['qty'], 'total' => $l['total_p'] / 100, 'unit' => round($l['total_p'] / 100 / max(1, (int)$l['qty']), 2), 'chain' => !empty($l['chain']), 'single' => !empty($l['single'])], $L),
            'invoice' => $iv ? ['id' => (int)$iv['id'], 'no' => (string)$iv['inv_no'], 'sent_at' => (string)($iv['sent_at'] ?? ''), 'pdf' => function_exists('wch_pdf_url') ? wch_pdf_url((string)$iv['token']) : '', 'view' => function_exists('wch_view_url') ? wch_view_url((string)$iv['token']) : ''] : null,
            'channel' => (string)($r['channel'] ?? ''), 'sr' => ['id' => (string)($r['sr_order_id'] ?? ''), 'note' => (string)($r['sr_note'] ?? '')], 'parcel' => (trim((string)($r['trk_no'] ?? '')) !== '')   // a tracking ID typed by hand wins; otherwise the AWB Dispatch / Shiprocket already has for this order
                ? ['awb' => (string)$r['trk_no'], 'courier' => (string)($r['trk_courier'] ?? '') !== '' ? (string)$r['trk_courier'] : ($pa && (string)$pa['tracking_no'] === (string)$r['trk_no'] ? (string)$pa['courier'] : ''), 'status' => ($pa && (string)$pa['tracking_no'] === (string)$r['trk_no']) ? (string)$pa['status'] : '', 'manual' => true]
                : ($pa && trim((string)$pa['tracking_no']) !== '' ? ['awb' => (string)$pa['tracking_no'], 'courier' => (string)$pa['courier'], 'status' => (string)$pa['status'], 'manual' => false] : null),
            'link' => in_array($r['status'], ['draft', 'sent'], true) ? wmo_link((string)$r['token']) : ''];
    }
    if (function_exists('addons_attach')) addons_attach($pdo, $out, 'order_no');   // add-ons sold onto the order: shown to Dispatch and put in the exports
    // 🧮 weight, tax, payment gateway, commission (the day's figures are cached by the commission engine; at most 8 days are looked up per call so a long export stays light)
    $bset = null; try { if (function_exists('wch_b_get')) $bset = wch_b_get($pdo); } catch (Throwable $e) { $bset = null; }
    $store = wmo_store_key(); $paidBy = []; $nDays = 0;
    foreach ($out as $i => &$o) {
        $L2 = json_decode((string)$rows[$i]['lines_json'], true) ?: []; $wt = 0; $W = wmo_weights($pdo, substr((string)$rows[$i]['created_at'], 0, 10)); $sumP = ['perfume' => 0, 'chain' => 0];
        foreach ($L2 as $l) { $wt += wmo_line_weight($W, $l); $sumP[!empty($l['chain']) ? 'chain' : 'perfume'] += (int)$l['total_p']; }
        $o['weight_g'] = $L2 ? $wt + (int)$W['pack'] : 0; $tx = null;
        if ($bset && function_exists('wch_tax_section')) { $tx = 0; foreach (['perfume' => 'rate_perfume', 'chain' => 'rate_chain'] as $k => $rk) if ($sumP[$k] > 0) { $t = wch_tax_section([$sumP[$k]], (float)$bset[$rk], true); $tx += (int)$t['tax_p']; } $tx = $tx / 100; }
        $o['tax'] = $tx;
        $sj = json_decode((string)($rows[$i]['shot_json'] ?? ''), true) ?: [];
        $o['gateway'] = (string)($rows[$i]['gateway'] ?? ''); $o['pay_app'] = (string)($sj['app'] ?? ''); $o['has_shot'] = (string)($rows[$i]['shot_mime'] ?? '') !== ''; $o['has_shot2'] = (string)($rows[$i]['shot2_mime'] ?? '') !== ''; $pj = json_decode((string)($rows[$i]['proof_json'] ?? ''), true); $o['proof'] = is_array($pj) ? ['ok' => !empty($pj['ok']), 'reason' => (string)($pj['reason'] ?? ''), 'amount' => (float)($pj['amount'] ?? 0)] : null;
        $o['commission'] = null; $o['com_why'] = '';
        if ($rows[$i]['status'] === 'confirmed' && function_exists('cm_paid_day')) {
            try {
                $d = function_exists('wq_day_of') ? wq_day_of($pdo, (int)strtotime((string)$rows[$i]['created_at'])) : substr((string)$rows[$i]['created_at'], 0, 10);
                if (!isset($paidBy[$d])) { if ($nDays < 8) { $paidBy[$d] = cm_paid_day($pdo, $d); $nDays++; } else $paidBy[$d] = null; }
                $k = $store . ':' . wmo_sid((int)$rows[$i]['id']); $pd = $paidBy[$d]['ord'][$k] ?? null; if ($pd) { $o['commission'] = round((float)$pd[0], 2); $o['com_why'] = (string)$pd[1]; }
            } catch (Throwable $e) { }
        }
    } unset($o);
    return $out;
}
// ------------------------------------------------------------------------------------------------------------------ view of one order
function wmo_out(PDO $pdo, array $r, bool $full = false): array
{
    $L = json_decode((string)$r['lines_json'], true) ?: []; $cust = json_decode((string)($r['cust_json'] ?? ''), true) ?: [];
    $o = ['id' => (int)$r['id'], 'order_no' => (string)$r['order_no'], 'status' => (string)$r['status'], 'pay' => (string)$r['pay'], 'total' => $r['total_p'] / 100, 'paid' => $r['paid_p'] / 100, 'cod' => $r['cod_p'] / 100, 'utr' => (string)$r['utr'], 'ml' => (int)$r['ml'],
        'lines' => array_map(fn($l) => ['short' => $l['short'], 'label' => $l['label'], 'qty' => (int)$l['qty'], 'chain' => !empty($l['chain']), 'single' => !empty($l['single']), 'total' => $l['total_p'] / 100], $L), 'created_at' => (string)$r['created_at'], 'sent_at' => (string)($r['sent_at'] ?? ''), 'opened_at' => (string)($r['opened_at'] ?? ''), 'confirmed_at' => (string)($r['confirmed_at'] ?? ''),
        'link' => $r['status'] === 'cancelled' ? '' : wmo_link((string)$r['token']), 'phone_match' => (int)$r['phone_match'], 'name' => (string)($cust['name'] ?? '')];
    if ($full && $r['status'] === 'confirmed') { $o['ship'] = wmo_ship_text($r['order_no'], $cust, $r); try { $q = $pdo->prepare("SELECT inv_no, sent_at FROM wch_inv WHERE order_name = ? ORDER BY id DESC LIMIT 1"); $q->execute([(string)$r['order_no']]); $iv = $q->fetch(); $o['inv'] = $iv ? ['no' => (string)$iv['inv_no'], 'sent' => !empty($iv['sent_at'])] : null; } catch (Throwable $e) { $o['inv'] = null; } $o['sr'] = ['id' => (string)($r['sr_order_id'] ?? ''), 'note' => (string)($r['sr_note'] ?? '')]; }
    return $o;
}
function wmo_ship_text(string $no, array $c, array $r): string
{
    return $no . "\n" . ($c['name'] ?? '') . "\nMobile: " . ($c['phone'] ?? '') . (!empty($c['phone2']) ? ' / ' . $c['phone2'] : '') . "\n" . ($c['addr1'] ?? '') . (!empty($c['addr2']) ? ', ' . $c['addr2'] : '') . (!empty($c['landmark']) ? "\nLandmark: " . $c['landmark'] : '') . "\n" . ($c['city'] ?? '') . ', ' . ($c['state'] ?? '') . ' - ' . ($c['pin'] ?? '')
        . "\n" . ((int)$r['cod_p'] > 0 ? 'COLLECT ON DELIVERY: ' . wmo_rs((int)$r['cod_p']) : 'PREPAID');
}

// ------------------------------------------------------------------------------------------------------------------ the customer finishes the order
function wmo_pin_lookup(string $pin): array
{
    if (!preg_match('/^[1-9]\d{5}$/', $pin)) return [];
    $c = sys_get_temp_dir() . '/hrms_pin_' . $pin; if (is_file($c) && filemtime($c) > time() - 30 * 86400) { $j = json_decode((string)@file_get_contents($c), true); if (is_array($j) && !empty($j['city'])) return $j; }
    $ch = curl_init('https://api.postalpincode.in/pincode/' . $pin); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3]); $raw = curl_exec($ch); curl_close($ch);
    $j = json_decode((string)$raw, true); $po = $j[0]['PostOffice'][0] ?? null; if (!is_array($po)) return [];
    $out = ['city' => wmo_clip($po['District'] ?? ($po['Block'] ?? ''), 60), 'state' => wmo_clip($po['State'] ?? '', 60)]; if ($out['city'] === '') return [];
    @file_put_contents($c, json_encode($out)); return $out;
}
/** Checks what the customer typed. Returns [clean, error]. */
/** ↩ the RTO resend / Exchange report: every such order made in the days asked, with who made it, the customer, the amounts and where the parcel is now */
/** Gives an RTO resend / Exchange order to these people (replaces the earlier list; whoever stays keeps his done mark). Returns [[id, name, done], ...]. */
function wmo_rx_set_handlers(PDO $pdo, int $orderId, array $emps, array $names): array
{
    $want = []; foreach ($emps as $e) { $e = (int)$e; if ($e > 0 && isset($names[$e])) $want[$e] = $e; } $want = array_slice(array_values($want), 0, 12);
    $cur = []; foreach ($pdo->query("SELECT emp_id FROM wmo_rx_hand WHERE order_id = " . (int)$orderId)->fetchAll(PDO::FETCH_COLUMN) as $e) $cur[(int)$e] = 1;
    foreach (array_keys($cur) as $e) if (!in_array($e, $want, true)) $pdo->prepare("DELETE FROM wmo_rx_hand WHERE order_id = ? AND emp_id = ?")->execute([$orderId, $e]);
    foreach ($want as $e) if (!isset($cur[$e])) $pdo->prepare("INSERT IGNORE INTO wmo_rx_hand (order_id, emp_id, given_at) VALUES (?,?,?)")->execute([$orderId, $e, date('Y-m-d H:i:s')]);
    $pdo->prepare("UPDATE wmo_order SET handler_emp = 0 WHERE id = ?")->execute([$orderId]);      // the old single-person column is not used any more for this order
    return wmo_rx_handlers($pdo, [$orderId], $names)[$orderId] ?? [];
}
/** The people an RTO resend / an Exchange goes to by itself when it is made (Admin sets them once): ['rto' => [ids], 'exchange' => [ids]]. */
function wmo_rx_defaults(PDO $pdo): array
{
    $j = null; try { $j = json_decode((string)setting_get($pdo, 'wmo_rx_hand_def', ''), true); } catch (Throwable $e) { }
    $o = ['rto' => [], 'exchange' => []]; foreach (['rto', 'exchange'] as $k) if (is_array($j[$k] ?? null)) $o[$k] = array_values(array_unique(array_filter(array_map('intval', $j[$k]), fn($x) => $x > 0)));
    return $o;
}
/** The people an order can be given to: id, name, and whether he has a login (without a login he can never see My Day). */
function wmo_rx_staff(PDO $pdo): array
{
    $nm = employee_names_by_id($pdo); asort($nm); $lg = []; try { foreach ($pdo->query("SELECT DISTINCT employee_id FROM users WHERE employee_id IS NOT NULL AND employee_id > 0")->fetchAll(PDO::FETCH_COLUMN) as $e) $lg[(int)$e] = 1; } catch (Throwable $e) { }
    $out = []; foreach ($nm as $i => $n) $out[] = ['id' => (int)$i, 'name' => (string)$n, 'login' => isset($lg[(int)$i])]; return $out;
}
/** order id => [[id, name, done], ...] for the given orders. */
function wmo_rx_handlers(PDO $pdo, array $ids, array $names): array
{
    $out = []; if (!$ids) return $out; $in = implode(',', array_map('intval', $ids));
    foreach ($pdo->query("SELECT order_id, emp_id, done_at FROM wmo_rx_hand WHERE order_id IN ($in) ORDER BY id")->fetchAll() as $r) $out[(int)$r['order_id']][] = ['id' => (int)$r['emp_id'], 'name' => (string)($names[(int)$r['emp_id']] ?? ('#' . (int)$r['emp_id'])), 'done' => !empty($r['done_at'])];
    return $out;
}
/** The RTO resend / Exchange orders given to one person (open ones, and the ones he finished since yesterday): customer, address, perfumes, reason, parcel state. */
function wmo_rx_mine(PDO $pdo, int $emp): array
{
    if ($emp <= 0) return [];
    $st = $pdo->prepare("SELECT o.id, o.order_no, o.otype, o.old_order, o.rx_reason, o.phone, o.lines_json, o.cust_json, o.addr_json, h.given_at AS handler_at, h.done_at AS handler_done FROM wmo_order o JOIN wmo_rx_hand h ON h.order_id = o.id AND h.emp_id = ? WHERE o.otype IN ('rto','exchange') AND o.status <> 'cancelled' AND (h.done_at IS NULL OR h.done_at >= ?) ORDER BY (h.done_at IS NULL) DESC, o.id DESC LIMIT 100");
    $st->execute([$emp, date('Y-m-d 00:00:00', strtotime('-1 day'))]); $rows = $st->fetchAll(); $par = [];
    if ($rows) { try { $nos = []; foreach ($rows as $r) { $nos[] = (string)$r['order_no']; $nos[] = '#' . $r['order_no']; } $q = $pdo->prepare("SELECT order_name, tracking_no, courier, status, sr_status FROM dp_dsp_parcels WHERE order_name IN (" . implode(',', array_fill(0, count($nos), '?')) . ")"); $q->execute($nos); foreach ($q->fetchAll() as $p) $par[ltrim((string)$p['order_name'], '#')] = $p; } catch (Throwable $e) { } }
    $lab = ['placed' => 'No tracking ID yet', 'tracked' => 'Tracking ID given', 'transit' => 'In transit', 'delivered' => 'Delivered', 'rto' => 'Returned again', 'cancelled' => 'Cancelled'];
    $out = [];
    foreach ($rows as $r) {
        $cu = json_decode((string)($r['cust_json'] ?? ''), true) ?: []; $ad = json_decode((string)($r['addr_json'] ?? ''), true) ?: []; $L = json_decode((string)$r['lines_json'], true) ?: []; $p = $par[(string)$r['order_no']] ?? null;
        $addr = trim(implode(', ', array_filter([(string)($ad['addr1'] ?? ''), (string)($ad['landmark'] ?? ''), (string)($ad['city'] ?? ''), (string)($ad['state'] ?? ''), (string)($ad['pin'] ?? '')])));
        $out[] = ['id' => (int)$r['id'], 'order_no' => (string)$r['order_no'], 'kind' => (string)$r['otype'], 'old_order' => (string)$r['old_order'], 'reason' => (string)($r['rx_reason'] ?? ''), 'customer' => (string)($cu['name'] ?? ($ad['name'] ?? '')), 'phone' => (string)$r['phone'], 'address' => $addr,
            'items' => wmo_lines_text($L), 'tracking_no' => $p ? (string)$p['tracking_no'] : '', 'courier' => $p ? (string)$p['courier'] : '', 'parcel' => $p ? ($lab[(string)$p['status']] ?? (string)$p['status']) : 'Not in Dispatch yet', 'given_at' => (string)($r['handler_at'] ?? ''), 'done' => !empty($r['handler_done'])];
    }
    return $out;
}
function wmo_rx_report(PDO $pdo, string $from, string $to): array
{
    [$ws, $we] = biz_window($pdo, $from, $to);
    $st = $pdo->prepare("SELECT id, order_no, otype, old_order, rx_reason, phone, emp_id, status, pay, total_p, paid_p, cod_p, lines_json, cust_json, addr_json, edits_json, trk_no, created_at, confirmed_at, cancelled_at FROM wmo_order WHERE otype IN ('rto','exchange') AND (status <> 'cancelled' OR edits_json LIKE '%deleted%') AND created_at >= ? AND created_at <= ? ORDER BY id DESC LIMIT 2000"); $st->execute([$ws, $we]); $rows = $st->fetchAll();
    $names = function_exists('employee_names_by_id') ? employee_names_by_id($pdo) : []; $par = [];
    if ($rows) { try { $nos = []; foreach ($rows as $r) { $nos[] = (string)$r['order_no']; $nos[] = '#' . $r['order_no']; } $q = $pdo->prepare("SELECT order_name, tracking_no, courier, status, sr_status, pend_track FROM dp_dsp_parcels WHERE order_name IN (" . implode(',', array_fill(0, count($nos), '?')) . ")"); $q->execute($nos); foreach ($q->fetchAll() as $p) if (!isset($par[ltrim((string)$p['order_name'], '#')]) || (string)$p['status'] !== 'cancelled') $par[ltrim((string)$p['order_name'], '#')] = $p; } catch (Throwable $e) { } }
    $lab = ['placed' => 'No tracking ID yet', 'tracked' => 'Tracking ID given', 'transit' => 'In transit', 'delivered' => 'Delivered', 'rto' => 'Returned again', 'cancelled' => 'Cancelled'];
    $hmap = []; try { $hmap = wmo_rx_handlers($pdo, array_map(fn($x) => (int)$x['id'], $rows), $names); } catch (Throwable $e) { }
    $out = []; $sum = ['rto' => 0, 'exchange' => 0, 'cod' => 0.0, 'prepaid' => 0.0, 'tracked' => 0, 'waiting' => 0, 'count' => 0]; $by = []; $days = [];
    foreach ($rows as $r) {
        $cu = json_decode((string)($r['cust_json'] ?? ''), true) ?: []; $ad = json_decode((string)($r['addr_json'] ?? ''), true) ?: []; $L = json_decode((string)$r['lines_json'], true) ?: [];
        $ed = json_decode((string)($r['edits_json'] ?? ''), true) ?: []; $del = (string)$r['status'] === 'cancelled';
        if ($del) { $dl = []; foreach ($ed as $x) if (($x['what'] ?? '') === 'deleted') $dl = $x; $cu = json_decode((string)($r['cust_json'] ?? ''), true) ?: []; $L = json_decode((string)$r['lines_json'], true) ?: [];
            $out[] = ['id' => (int)$r['id'], 'order_no' => (string)$r['order_no'], 'kind' => (string)$r['otype'], 'old_order' => (string)$r['old_order'], 'reason' => (string)($r['rx_reason'] ?? ''), 'handlers' => [], 'handler' => '', 'handler_done' => false, 'created_at' => (string)$r['created_at'], 'customer' => (string)($cu['name'] ?? ''), 'phone' => (string)$r['phone'], 'city' => (string)($cu['city'] ?? ''), 'items' => wmo_lines_text($L), 'pay' => (string)$r['pay'], 'prepaid' => $r['paid_p'] / 100, 'cod' => $r['cod_p'] / 100, 'by' => (string)($names[(int)$r['emp_id']] ?? ''), 'tracking_no' => '', 'courier' => '', 'status' => 'Deleted', 'sr_status' => '', 'deleted' => true, 'del_by' => (string)($dl['by'] ?? ''), 'del_why' => (string)($dl['why'] ?? ''), 'del_at' => (string)($r['cancelled_at'] ?? ''), 'edits' => array_slice($ed, -5), 'lock' => 'Deleted'];
            continue; }
        $conf = $r['status'] === 'confirmed'; $p = $par[(string)$r['order_no']] ?? null; $e = (int)$r['emp_id']; $who = $e > 0 ? (string)($names[$e] ?? ('#' . $e)) : ''; $k = (string)$r['otype']; $d = substr((string)$r['created_at'], 0, 10);
        $sum['count']++; $sum[$k]++; $sum['cod'] += $r['cod_p'] / 100; $sum['prepaid'] += $r['paid_p'] / 100; if ($p && (string)$p['tracking_no'] !== '') $sum['tracked']++; if (!$conf) $sum['waiting']++;
        if (!isset($by[$who])) $by[$who] = ['name' => $who, 'rto' => 0, 'exchange' => 0]; $by[$who][$k]++;
        if (!isset($days[$d])) $days[$d] = ['date' => $d, 'rto' => 0, 'exchange' => 0]; $days[$d][$k]++;
        $out[] = ['id' => (int)$r['id'], 'order_no' => (string)$r['order_no'], 'kind' => $k, 'old_order' => (string)$r['old_order'], 'reason' => (string)($r['rx_reason'] ?? ''), 'handlers' => $hmap[(int)$r['id']] ?? [], 'handler' => implode(', ', array_column($hmap[(int)$r['id']] ?? [], 'name')), 'handler_done' => !empty($hmap[(int)$r['id']]) && !array_filter($hmap[(int)$r['id']], fn($x) => !$x['done']), 'created_at' => (string)$r['created_at'], 'customer' => (string)($cu['name'] ?? ($ad['name'] ?? '')), 'phone' => (string)$r['phone'],
            'city' => (string)($cu['city'] ?? ($ad['city'] ?? '')), 'items' => wmo_lines_text($L), 'pay' => (string)$r['pay'], 'prepaid' => $r['paid_p'] / 100, 'cod' => $r['cod_p'] / 100, 'by' => $who,
            'tracking_no' => $p ? (string)$p['tracking_no'] : '', 'courier' => $p ? (string)$p['courier'] : '', 'status' => !$conf ? 'Address not saved yet' : ($p ? ($lab[(string)$p['status']] ?? (string)$p['status']) : 'Not in Dispatch yet'), 'sr_status' => $p ? (string)($p['sr_status'] ?? '') : '',
            'lines' => array_map(fn($l) => ['vid' => (int)$l['vid'], 'title' => (string)$l['short'], 'label' => (string)$l['label'], 'qty' => (int)$l['qty'], 'kind' => !empty($l['single']) ? 'single' : (!empty($l['chain']) ? 'chain' : 'perfume')], $L),
            'cust' => ['name' => (string)($cu['name'] ?? ($ad['name'] ?? '')), 'phone' => (string)($cu['phone'] ?? ($ad['phone'] ?? $r['phone'])), 'addr1' => (string)($cu['addr1'] ?? ($ad['addr1'] ?? '')), 'landmark' => (string)($cu['landmark'] ?? ($ad['landmark'] ?? '')), 'pin' => (string)($cu['pin'] ?? ($ad['pin'] ?? '')), 'city' => (string)($cu['city'] ?? ($ad['city'] ?? '')), 'state' => (string)($cu['state'] ?? ($ad['state'] ?? ''))],
            'edits' => array_slice($ed, -5),
            'lock' => trim((string)($r['trk_no'] ?? '')) !== '' ? 'Tracking ID ' . $r['trk_no'] . ' is given: the parcel is packed.' : ($p && (trim((string)$p['tracking_no']) !== '' || trim((string)($p['pend_track'] ?? '')) !== '' || (string)$p['status'] !== 'placed') ? 'Dispatch has given this parcel a tracking ID' . (trim((string)$p['tracking_no']) !== '' ? ' (' . $p['tracking_no'] . ')' : '') . ': the parcel is packed.' : '')];
    }
    krsort($days);
    return ['rows' => $out, 'sum' => $sum, 'by' => array_values($by), 'days' => array_values($days), 'from' => $from, 'to' => $to];
}
function wmo_check_form(array $in, string $chatPhone): array
{
    $name = wmo_clip($in['name'] ?? '', 80); $ph = wmo_phone10($in['phone'] ?? ''); $ph2 = wmo_phone10($in['phone2'] ?? ''); $a1 = wmo_clip($in['addr1'] ?? '', 140); $a2 = wmo_clip($in['addr2'] ?? '', 140);
    $lm = wmo_clip($in['landmark'] ?? '', 100); $pin = preg_replace('/\D+/', '', (string)($in['pin'] ?? '')); $city = wmo_clip($in['city'] ?? '', 60); $state = wmo_clip($in['state'] ?? '', 60); $email = wmo_clip($in['email'] ?? '', 120);
    if (mb_strlen($name) < 2) return [[], 'Please write your full name.'];
    if (!preg_match('/^[6-9]\d{9}$/', $ph)) return [[], 'Please write your 10-digit mobile number.'];
    if ($ph2 !== '' && !preg_match('/^[6-9]\d{9}$/', $ph2)) return [[], 'The second mobile number must have 10 digits (or leave it empty).'];
    if (mb_strlen($a1) < 5) return [[], 'Please write your house / flat and street.'];
    if (!preg_match('/^[1-9]\d{5}$/', $pin)) return [[], 'Please write a 6-digit pincode.'];
    if ($city === '' || $state === '') { $g = wmo_pin_lookup($pin); if ($g) { $city = $city ?: $g['city']; $state = $state ?: $g['state']; } }
    if ($city === '' || $state === '') return [[], 'Please write your city and state.'];
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) return [[], 'The e-mail looks wrong (or leave it empty).'];
    $bday = ''; $bd = (int)($in['bd'] ?? 0); $bm = (int)($in['bm'] ?? 0); if ($bd > 0 || $bm > 0) { if (!function_exists('cbd_md') && is_file(__DIR__ . '/cust_bday.php')) require_once __DIR__ . '/cust_bday.php'; $bday = function_exists('cbd_md') ? (string)cbd_md($bd, $bm) : ''; if ($bday === '') return [[], 'Please choose both the day and the month of your birthday (or leave both empty).']; }   // 🎂 optional: a free 50 ml gift on the birthday
    return [['bday' => $bday, 'name' => $name, 'phone' => $ph, 'phone2' => $ph2, 'addr1' => $a1, 'addr2' => $a2, 'landmark' => $lm, 'pin' => $pin, 'city' => $city, 'state' => $state, 'email' => $email, 'match' => $ph === $chatPhone ? 1 : 0], ''];
}
/** Makes the order final in the database: shop_orders row, allocation, extra phone, address tick. Returns the order number. (wmo_notify does the messages after the commit.) */
function wmo_finalize(PDO $pdo, array $r, array $cust): string
{
    $id = (int)$r['id']; $L = json_decode((string)$r['lines_json'], true) ?: []; $sid = wmo_sid($id); $store = wmo_store_key(); $key = (string)$r['phone']; $emp = wmo_emp($pdo, (int)$r['assign_emp']);
    $li = wmo_line_items($L); $mlt = order_ml_total($li); $now = date('Y-m-d H:i:s'); $paid = (int)$r['paid_p'] > 0;
    $rx = wmo_is_rx($r['otype'] ?? '');
    $fs = (int)$r['cod_p'] <= 0 ? 'paid' : ($paid ? 'partially_paid' : 'pending'); $tags = array_values(array_filter([$rx ? '' : $emp['tag'], 'wa-manual', $rx ? 'wa-rx' : '', $rx ? ($r['otype'] === 'rto' ? 'wa-rto' : 'wa-exchange') : '', $r['pay'] === 'cod' ? 'cod' : 'prepaid']));
    $row = ['id' => $sid, 'order_name' => (string)$r['order_no'], 'created_at' => date('c'), 'customer' => $cust['name'], 'phone' => $key, 'items' => count($li), 'colors' => order_product_colors($li), 'ml' => $mlt['ml'], 'ml10' => $mlt['ml10'], 'xparts' => $mlt['parts'] ?: (object)[]]
        + order_x_com(null, $mlt['parts'], (int)$mlt['ml'], $rx ? 0 : $r['total_p'] / 100)
        + ['dti' => order_dti($li) ?: 0, 'total' => $rx ? 0 : round($r['total_p'] / 100, 2), 'currency' => 'INR', 'financial_status' => $fs, 'outstanding' => round($r['cod_p'] / 100, 2), 'paid' => !$rx && $paid && (int)$r['cod_p'] > 0 ? round($r['paid_p'] / 100, 2) : null,
           'fulfillment_status' => 'unfulfilled', 'tags' => implode(', ', $tags), 'pay_ref' => $rx ? '' : (string)$r['utr']];
    foreach (['ensure_shop_orders_table', 'ensure_order_allocations_table', 'ensure_order_address_table', 'ensure_order_phones_table'] as $__f) if (function_exists($__f)) { try { $__f($pdo); } catch (Throwable $e) { } }      // the tables the order lands in exist
    orders_upsert($pdo, $store, [$row]);
    if (!$rx) try { $pdo->prepare("INSERT INTO order_allocations (source, order_id, house, order_type, employee_id, is_direct, allocated_by) VALUES (?, ?, 'tmph', ?, ?, 0, 'WhatsApp manual order') ON DUPLICATE KEY UPDATE order_type = VALUES(order_type), employee_id = VALUES(employee_id)")->execute([$store, (string)$sid, wmo_alloc_type($pdo, $r), (int)$r['assign_emp']]); } catch (Throwable $e) { error_log('wmo alloc: ' . $e->getMessage()); }
    try {
        $extra = array_values(array_unique(array_filter([$cust['phone2'], $cust['phone'] !== $key ? $cust['phone'] : ''])));
        if ($extra) $pdo->prepare("INSERT INTO order_extra_phones (source, order_id, order_name, phone, updated_by) VALUES (?, ?, ?, ?, 'Customer link') ON DUPLICATE KEY UPDATE phone = VALUES(phone)")->execute([$store, (string)$sid, (string)$r['order_no'], implode(', ', $extra)]);
        $pdo->prepare("INSERT INTO order_address (source, order_id, order_name, updated_by) VALUES (?, ?, ?, 'Customer link') ON DUPLICATE KEY UPDATE updated_by = VALUES(updated_by)")->execute([$store, (string)$sid, (string)$r['order_no']]);
    } catch (Throwable $e) { error_log('wmo extra: ' . $e->getMessage()); }
    if (!empty($cust['bday'])) { try { if (!function_exists('cbd_set') && is_file(__DIR__ . '/cust_bday.php')) require_once __DIR__ . '/cust_bday.php'; if (function_exists('cbd_set')) cbd_set($pdo, (string)$cust['phone'], (string)$cust['name'], (string)$cust['bday'], 'order link'); } catch (Throwable $e) { error_log('wmo bday: ' . $e->getMessage()); } }   // 🎂 saved for the birthday gift
    $pdo->prepare("UPDATE wmo_order SET status = 'confirmed', confirmed_at = ?, cust_json = ?, phone_match = ?, shop_id = ? WHERE id = ?")->execute([$now, json_encode($cust, JSON_UNESCAPED_UNICODE), (int)$cust['match'], $sid, $id]);
    return (string)$r['order_no'];
}
/** After the order is saved (outside the database lock): the Dispatch parcel now, one confirmation, "order completed" on the chat. */
function wmo_notify(PDO $pdo, array $r, array $cust): void
{
    $L = json_decode((string)$r['lines_json'], true) ?: []; $key = (string)$r['phone']; $now = date('Y-m-d H:i:s');
    if (function_exists('dp_dsp_sync')) { try { dp_dsp_sync($pdo, time(), true); } catch (Throwable $e) { } }       // the parcel appears in Dispatch now, not in three minutes
    $c = function_exists('wa_contact') ? wa_contact($pdo, $key) : null;
    if ($c) {
        // the customer gets the ready-made "Order received" message of WhatsApp -> Autobot -> Order updates (wa_done_mark sends it); shipped / out for delivery / delivered follow from Dispatch by themselves
        if (function_exists('wa_done_mark')) { try { wa_done_mark($pdo, $key, (int)$r['assign_emp'], 'manual', (string)$r['order_no']); } catch (Throwable $e) { error_log('wmo done: ' . $e->getMessage()); } }
        if (function_exists('wa_event')) { try { wa_event($pdo, $key, '🧾 Manual order ' . $r['order_no'] . ' confirmed by the customer — ' . wmo_rs((int)$r['total_p']) . ((int)$r['cod_p'] > 0 ? ' (COD ' . wmo_rs((int)$r['cod_p']) . ')' : ' (prepaid)') . ((int)$cust['match'] === 1 ? '' : ' · ⚠ the mobile number written is different from this chat')); } catch (Throwable $e) { } }
        if (!wmo_is_rx($r['otype'] ?? '')) { $note = wmo_invoice($pdo, $r, $cust, 0); if (function_exists('wa_event')) { try { wa_event($pdo, $key, '🧾 ' . $note); } catch (Throwable $e) { } } }   // a parcel sent again is not a new sale: no second GST invoice
        $note = wmo_shiprocket($pdo, $r, $cust); if (function_exists('wa_event')) { try { wa_event($pdo, $key, '🚚 ' . $note); } catch (Throwable $e) { } }
    }
}

/** "Office Pickup" instead of a tracking ID: the customer collects the parcel at the office */
function wmo_is_office_pickup(string $t): bool { return (bool)preg_match('/^office[\s_-]*pick[\s_-]*up$/i', trim($t)); }
/**
 * 🔁 Puts the tracking IDs of the manual orders onto their Dispatch parcels (Dispatch → Parcels and tracking), so the order leaves "No tracking ID".
 * Plain SQL, safe to run again and again (it also runs on every Dispatch sync). An Admin-made ID becomes "Tracking ID given" (not In transit: the courier has not scanned it yet); any other person's waits for Admin (the same rule as "+ Add tracking ID").
 * Returns ['updated' => n, 'no_parcel' => [order numbers that have no parcel in Dispatch yet]].
 */
function wmo_dsp_heal(PDO $pdo, string $only = ''): array
{
    $res = ['updated' => 0, 'no_parcel' => []];
    // 🩹 parcels this function wrongly put In transit earlier (before any courier scan): back to "Tracking ID given". Parcels Shiprocket has news about are left alone.
    try { $pdo->exec("UPDATE dp_dsp_parcels SET status = 'tracked', transit_at = NULL WHERE tracked_by = 'Manual orders' AND status = 'transit' AND tracking_no <> 'Office Pickup' AND (sr_status IS NULL OR sr_status = '') AND live_at IS NULL"); } catch (Throwable $e) { error_log('wmo_dsp_heal repair: ' . $e->getMessage()); }
    try {
        wmo_tables($pdo);
        $q = $pdo->prepare("SELECT order_no, trk_no, trk_courier, trk_adm FROM wmo_order WHERE status = 'confirmed' AND trk_no <> ''" . ($only !== '' ? " AND order_no = ?" : "") . " ORDER BY id DESC LIMIT 600"); $q->execute($only !== '' ? [$only] : []);
        $find = $pdo->prepare("SELECT id, status, pend_track FROM dp_dsp_parcels WHERE order_name IN (?, ?) ORDER BY id DESC LIMIT 1");
        $nowS = date('Y-m-d H:i:s');
        foreach ($q->fetchAll() as $o) {
            $no = (string)$o['order_no']; $awb = (string)$o['trk_no']; $co = mb_strlen((string)$o['trk_courier']) >= 2 ? (string)$o['trk_courier'] : 'Other'; $op = wmo_is_office_pickup($awb);
            $find->execute([$no, '#' . $no]); $p = $find->fetch(); if (!$p) { $res['no_parcel'][] = $no; continue; }
            if ($p['status'] !== 'placed') continue;                                   // already tracked / in transit / delivered: leave it alone
            if (!$op) { $uq = $pdo->prepare("SELECT order_name FROM dp_dsp_parcels WHERE (tracking_no = ? OR pend_track = ?) AND id != ? LIMIT 1"); $uq->execute([$awb, $awb, (int)$p['id']]); if ((string)$uq->fetchColumn() !== '') continue; }
            if ($op) { $pdo->prepare("UPDATE dp_dsp_parcels SET tracking_no = ?, courier = ?, status = 'transit', tracked_at = ?, tracked_by = 'Manual orders', transit_at = ?, pend_track = NULL, manual = 1 WHERE id = ? AND status = 'placed'")->execute([$awb, $co, $nowS, $nowS, (int)$p['id']]); $res['updated']++; }   // office pickup: nothing for a courier to scan
            elseif ((int)$o['trk_adm'] === 1) { $pdo->prepare("UPDATE dp_dsp_parcels SET tracking_no = ?, courier = ?, status = 'tracked', tracked_at = ?, tracked_by = 'Manual orders', transit_at = NULL, pend_track = NULL, manual = 1 WHERE id = ? AND status = 'placed'")->execute([$awb, $co, $nowS, (int)$p['id']]); $res['updated']++; }   // a tracking ID only: "Tracking ID given" until the courier really scans it (Shiprocket live news moves it on)
            elseif ($p['pend_track'] === null || $p['pend_track'] === '') { $pdo->prepare("UPDATE dp_dsp_parcels SET pend_track = ?, pend_courier = ?, pend_by = 'Manual orders', pend_at = ?, manual = 1 WHERE id = ? AND status = 'placed'")->execute([$awb, $co, $nowS, (int)$p['id']]); $res['updated']++; }
            if (function_exists('bd_log')) { try { bd_log('dispatch', $no, 'tracking ID ' . $awb . ' (' . $co . ') from Manual orders', 'Manual orders'); } catch (Throwable $e) { } }
        }
    } catch (Throwable $e) { error_log('wmo_dsp_heal: ' . $e->getMessage()); $res['error'] = $e->getMessage(); }
    return $res;
}
/** Saves a tracking ID typed (or imported) for one confirmed manual order and pushes it to the Dispatch parcel. Returns [error text or '', note]. */
function wmo_apply_tracking(PDO $pdo, array $auth, int $id, string $awb, string $cr): array
{
    $awb = trim($awb); $cr = mb_substr(trim($cr), 0, 30); $op = wmo_is_office_pickup($awb) || ($awb === '' && wmo_is_office_pickup($cr));
    if ($op) { $awb = 'Office Pickup'; $cr = 'Office Pickup'; }
    elseif ($awb !== '' && !preg_match('/^[A-Za-z0-9\-]{5,40}$/', $awb)) return ['The tracking ID must be 5 to 40 letters or numbers.', ''];
    if ($awb === '') $cr = '';
    $c = $pdo->prepare("SELECT order_no FROM wmo_order WHERE id = ? AND status = 'confirmed'"); $c->execute([$id]); $no = (string)$c->fetchColumn();
    if ($no === '') return ['Only a confirmed order can get a tracking ID.', ''];
    $adm = in_array((string)($auth['role'] ?? ''), ['Admin', 'HR'], true) || (function_exists('bd_who') && !empty(bd_who($pdo, $auth)['admin']));
    $pdo->prepare("UPDATE wmo_order SET trk_no = ?, trk_courier = ?, trk_adm = ? WHERE id = ?")->execute([$awb, $cr, $adm ? 1 : 0, $id]);
    $note = '';
    if ($awb !== '') { $h = wmo_dsp_heal($pdo, $no); $note = $h['updated'] > 0 ? ($op ? 'Also added on Dispatch: Office Pickup.' : ($adm ? 'Also added on Dispatch: Tracking ID given.' : 'Also sent to Admin on Dispatch for approval.')) : (in_array($no, $h['no_parcel'], true) ? 'This order is not in the Dispatch parcel list yet (it is added by the next Dispatch sync, then this tracking ID follows).' : ''); }
    return ['', $note];
}
// ------------------------------------------------------------------------------------------------------------------ Shiprocket
/** Shiprocket must know the order, because it pulls Shopify orders by itself but not these. The order is created there with the order id WM-xxxxx, so Dispatch (which matches Shiprocket orders to parcels by that id)
 *  gets the courier, the AWB and the status by itself. Same login as the Dispatch page (config SHIPROCKET_EMAIL / PASSWORD, or the ones saved on the Parcels page). */
function wmo_sr_kv(PDO $pdo, string $k, ?string $set = null): string
{
    try {
        if ($set !== null) { $pdo->prepare("INSERT INTO dp_state (skey, svalue) VALUES (?,?) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)")->execute([$k, $set]); return $set; }
        $q = $pdo->prepare("SELECT svalue FROM dp_state WHERE skey = ?"); $q->execute([$k]); $v = $q->fetchColumn(); return $v === false ? '' : (string)$v;
    } catch (Throwable $e) { return ''; }
}
function wmo_sr_http(string $method, string $url, array $headers, $body = null): array
{
    if (!function_exists('curl_init')) return [0, null, 'PHP curl is not switched on on this server.'];
    $ch = curl_init($url); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json', 'Accept: application/json'], $headers)]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
    $__t0 = microtime(true);
    $out = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = $out === false ? curl_error($ch) : ''; curl_close($ch);
    if (is_file(__DIR__ . '/sr_log.php')) { try { require_once __DIR__ . '/sr_log.php'; sr_log_add($method, $url, $body, $code, (string)$err, $out, (int)round((microtime(true) - $__t0) * 1000), 'manual'); } catch (Throwable $e) { } }   // 🧾 the Shiprocket log (no passwords / tokens)
    $j = ($out !== false && $out !== '') ? json_decode($out, true) : null; return [$code, is_array($j) ? $j : null, $err];
}
/** [token, error] */
function wmo_sr_token(PDO $pdo, bool $force = false): array
{
    $e = function_exists('tmph_cfg') ? trim((string)tmph_cfg('SHIPROCKET_EMAIL', '')) : ''; $p = function_exists('tmph_cfg') ? (string)tmph_cfg('SHIPROCKET_PASSWORD', '') : '';
    if ($e === '' || $p === '') { $e = trim(wmo_sr_kv($pdo, 'sr_email')); $p = trim(wmo_sr_kv($pdo, 'sr_pass')); }
    if ($e === '' || $p === '') return ['', 'Shiprocket email and password are not saved (Dispatch → Parcels and tracking → Shiprocket).'];
    if (preg_match('/^eyJ[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+$/', $p)) return [$p, ''];   // 🔑 the saved "API key" is itself an access token: used as it is (same rule as the Dispatch page)
    $base = rtrim(function_exists('tmph_cfg') ? (string)tmph_cfg('SHIPROCKET_BASE', 'https://apiv2.shiprocket.in') : 'https://apiv2.shiprocket.in', '/');
    $tok = wmo_sr_kv($pdo, 'sr_token'); $exp = (int)wmo_sr_kv($pdo, 'sr_token_exp'); $sig = wmo_sr_kv($pdo, 'sr_token_for');
    if (!$force && $tok !== '' && $exp > time() + 300 && $sig === md5($e . '|' . $p)) return [$tok, ''];
    // 🛑 the same 30-minute hold as the Dispatch page after a refused login (shared: dp_state sr_login_hold), so a wrong password is never sent again and again (that blocks the Shiprocket account)
    $__sig = md5($e . '|' . $p); $__bl = explode('|', wmo_sr_kv($pdo, 'sr_login_hold'), 3);
    if (count($__bl) === 3 && $__bl[0] === $__sig && (int)$__bl[1] > time()) return ['', $__bl[2] . ' The HRMS tries again in ' . max(1, (int)ceil(((int)$__bl[1] - time()) / 60)) . ' min, or at once when the correct API login is saved on the Dispatch page.'];
    [$code, $j, $err] = wmo_sr_http('POST', $base . '/v1/external/auth/login', [], ['email' => $e, 'password' => $p]);
    if ($err !== '') return ['', 'Could not reach Shiprocket: ' . $err];
    if (in_array($code, [401, 403, 422], true)) wmo_sr_kv($pdo, 'sr_login_hold', $__sig . '|' . (time() + 1800) . '|' . str_replace('|', '/', 'Shiprocket refused the email / password' . (is_array($j) && !empty($j['message']) ? ' (' . mb_substr((string)$j['message'], 0, 120) . ')' : '') . '.'));
    if ($code === 200 && is_array($j) && !empty($j['token'])) { wmo_sr_kv($pdo, 'sr_token', (string)$j['token']); wmo_sr_kv($pdo, 'sr_token_exp', (string)(time() + 8 * 86400)); wmo_sr_kv($pdo, 'sr_token_for', md5($e . '|' . $p)); return [(string)$j['token'], '']; }
    return ['', 'Shiprocket login failed (HTTP ' . $code . ')' . (is_array($j) && !empty($j['message']) ? ': ' . mb_substr((string)$j['message'], 0, 100) : '') . '.'];
}
/** the pickup address name Shiprocket knows: the setting wmo_sr_pickup, else the primary one of the account (saved after the first lookup) */
function wmo_sr_pickup(PDO $pdo, string $tok, string $base): string
{
    $set = trim((string)setting_get($pdo, 'wmo_sr_pickup', '')); if ($set !== '') return $set;
    [$code, $j] = wmo_sr_http('GET', $base . '/v1/external/settings/company/pickup', ['Authorization: Bearer ' . $tok]); $list = (array)($j['data']['shipping_address'] ?? []); if (!$list) return '';
    $pick = $list[0]; foreach ($list as $x) if (!empty($x['is_primary_location'])) { $pick = $x; break; }
    $name = trim((string)($pick['pickup_location'] ?? '')); if ($name !== '') setting_set($pdo, 'wmo_sr_pickup', $name); return $name;
}
/** Creates the order in Shiprocket (once). Returns a short note; never throws. */
/** the order as Shiprocket wants it (products, address, COD / prepaid, weight) — used when the order is made and when its perfumes are changed */
function wmo_sr_body(PDO $pdo, array $r, array $cust, string $pick): array
{
    $L = json_decode((string)$r['lines_json'], true) ?: []; $items = []; $pieces = 0;
    foreach ($L as $l) { $q = max(1, (int)$l['qty']); $pieces += $q; $items[] = ['name' => mb_substr(trim($l['short'] . (!empty($l['chain']) ? '' : ' ' . $l['label'])), 0, 100), 'sku' => (string)(($l['sku'] ?? '') !== '' ? $l['sku'] : 'WM' . (int)$l['vid']), 'units' => $q, 'selling_price' => round($l['total_p'] / 100 / $q, 2), 'discount' => '', 'tax' => '', 'hsn' => '']; }
    $parts = preg_split('/\s+/', trim((string)$cust['name']), 2); $cod = (int)$r['cod_p'] > 0;
    if (wmo_is_rx($r['otype'] ?? '')) {   // a resend may carry ₹0 / ₹1: the courier still needs a declared value of at least ₹1, shared over the pieces
        $val = max(100, $cod ? (int)$r['cod_p'] : (int)$r['total_p']); $each = max(0.01, round($val / 100 / max(1, $pieces), 2));
        foreach ($items as $k => $it) $items[$k]['selling_price'] = $each;
        $r['total_p'] = max(100, (int)$r['total_p']);
    }
    $w = (float)setting_get($pdo, 'wmo_sr_weight', '0.5'); $w = max($w, round(0.12 * $pieces, 2));      // kg: at least the setting, about 120 g a bottle
    $body = ['order_id' => (string)$r['order_no'], 'order_date' => date('Y-m-d H:i'), 'pickup_location' => $pick, 'comment' => wmo_is_rx($r['otype'] ?? '') ? (($r['otype'] === 'rto' ? 'RTO resend' : 'Exchange') . ' of ' . (string)($r['old_order'] ?? '')) : 'Manual order from WhatsApp', 'billing_customer_name' => (string)$parts[0], 'billing_last_name' => (string)($parts[1] ?? ''),
        'billing_address' => (string)$cust['addr1'], 'billing_address_2' => trim((string)$cust['addr2'] . ($cust['landmark'] !== '' ? ', ' . $cust['landmark'] : ''), ', '), 'billing_city' => (string)$cust['city'], 'billing_pincode' => (string)$cust['pin'], 'billing_state' => (string)$cust['state'], 'billing_country' => 'India',
        'billing_email' => (string)($cust['email'] !== '' ? $cust['email'] : 'noemail@tmperfumehouse.com'), 'billing_phone' => (string)$cust['phone'], 'shipping_is_billing' => true, 'order_items' => $items, 'payment_method' => $cod ? 'COD' : 'Prepaid',
        'sub_total' => round(($cod ? $r['cod_p'] : $r['total_p']) / 100, 2), 'length' => (float)setting_get($pdo, 'wmo_sr_length', '15'), 'breadth' => (float)setting_get($pdo, 'wmo_sr_breadth', '12'), 'height' => (float)setting_get($pdo, 'wmo_sr_height', '8'), 'weight' => $w];
    return $body;
}
function wmo_shiprocket(PDO $pdo, array $r, array $cust): string
{
    try {
        if (trim((string)$r['sr_order_id']) !== '') return 'Shiprocket order ' . $r['sr_order_id'] . ' already exists.';
        [$tok, $er] = wmo_sr_token($pdo); if ($tok === '') return 'Shiprocket order not made: ' . $er;
        $base = rtrim(function_exists('tmph_cfg') ? (string)tmph_cfg('SHIPROCKET_BASE', 'https://apiv2.shiprocket.in') : 'https://apiv2.shiprocket.in', '/');
        $pick = wmo_sr_pickup($pdo, $tok, $base); if ($pick === '') return 'Shiprocket order not made: no pickup address found (add one in Shiprocket, or set wmo_sr_pickup).';
        $body = wmo_sr_body($pdo, $r, $cust, $pick);
        $res = null; for ($try = 0; $try < 2; $try++) { [$code, $j, $err] = wmo_sr_http('POST', $base . '/v1/external/orders/create/adhoc', ['Authorization: Bearer ' . $tok], $body); if ($code === 401 && $try === 0) { [$tok, $er] = wmo_sr_token($pdo, true); if ($tok === '') return 'Shiprocket order not made: ' . $er; continue; } $res = [$code, $j, $err]; break; }
        [$code, $j, $err] = $res ?: [0, null, 'no answer']; if ($err !== '') return 'Shiprocket order not made: ' . $err;
        $sid = is_array($j) ? (string)($j['order_id'] ?? '') : ''; if (($code === 200 || $code === 201) && $sid !== '') {
            $pdo->prepare("UPDATE wmo_order SET sr_order_id = ?, sr_note = ? WHERE id = ?")->execute([mb_substr($sid, 0, 24), 'Created in Shiprocket as ' . $r['order_no'], (int)$r['id']]); return 'Shiprocket order created (id ' . $sid . ') as ' . $r['order_no'] . ': the tracking number comes to Dispatch by itself once you ship it.'; }
        $msg = is_array($j) ? (string)($j['message'] ?? '') : ''; if (is_array($j) && !empty($j['errors'])) $msg .= ' ' . mb_substr(json_encode($j['errors'], JSON_UNESCAPED_UNICODE), 0, 160);
        $note = 'Shiprocket refused it (HTTP ' . $code . ')' . ($msg !== '' ? ': ' . mb_substr(trim($msg), 0, 200) : '') . '.'; $pdo->prepare("UPDATE wmo_order SET sr_note = ? WHERE id = ?")->execute([mb_substr($note, 0, 250), (int)$r['id']]); return 'Shiprocket order not made: ' . $note;
    } catch (Throwable $e) { error_log('wmo_shiprocket: ' . $e->getMessage()); return 'Shiprocket order not made: ' . mb_substr($e->getMessage(), 0, 120); }
}
/* ───────────── ✏️ UPDATE ORDER: the salesperson removes / adds perfumes in a manual order (same total, same payment) ─────────────
 * Allowed until a tracking ID is given: after that the box is packed. Who: every salesperson (any employee login), Admin, HR. */
/** '' when the order may still be changed, else the reason in plain words */
function wmo_edit_lock(PDO $pdo, array $r): string
{
    if ((string)$r['status'] === 'cancelled') return 'This order is cancelled.';
    if (trim((string)($r['trk_no'] ?? '')) !== '') return 'A tracking ID is already given (' . $r['trk_no'] . '): the parcel is packed, so the perfumes cannot be changed here. Ask Dispatch.';
    try { $q = $pdo->prepare("SELECT status, tracking_no, pend_track FROM dp_dsp_parcels WHERE order_name IN (?, ?) ORDER BY id DESC LIMIT 1"); $q->execute([(string)$r['order_no'], '#' . $r['order_no']]); $p = $q->fetch();
        if ($p && (trim((string)$p['tracking_no']) !== '' || trim((string)($p['pend_track'] ?? '')) !== '' || (string)$p['status'] !== 'placed')) return 'Dispatch has already given this parcel a tracking ID' . (trim((string)$p['tracking_no']) !== '' ? ' (' . $p['tracking_no'] . ')' : '') . ': the perfumes cannot be changed here. Ask Dispatch.';
    } catch (Throwable $e) { }
    return '';
}
function wmo_edit_can(PDO $pdo, array $auth, array $r): bool
{
    // 17 Nov, the owner's rule: EVERY salesperson may update any manual order (not only the one who made it, not only the Sales Head). Who changed what is kept in the order's history.
    return in_array((string)($auth['role'] ?? ''), ['Admin', 'HR'], true) || (int)($auth['employee_id'] ?? 0) > 0;
}
/** "2 × Azz Most Desired 50 ml, 1 × Lunelle Chain" */
function wmo_lines_text(array $L): string { return implode(', ', array_map(fn($l) => (int)$l['qty'] . ' × ' . trim($l['short'] . (!empty($l['chain']) ? '' : ' ' . $l['label'])), $L)); }
/** Tell Shiprocket the new products of an order it already has. Returns a short note; never throws. */
function wmo_sr_update(PDO $pdo, array $r, array $cust): string
{
    try {
        [$tok, $er] = wmo_sr_token($pdo); if ($tok === '') return 'Shiprocket was NOT updated (' . $er . '): change the products of ' . $r['order_no'] . ' in the Shiprocket panel.';
        $base = rtrim(function_exists('tmph_cfg') ? (string)tmph_cfg('SHIPROCKET_BASE', 'https://apiv2.shiprocket.in') : 'https://apiv2.shiprocket.in', '/');
        $pick = wmo_sr_pickup($pdo, $tok, $base); if ($pick === '') return 'Shiprocket was NOT updated (no pickup address): change the products of ' . $r['order_no'] . ' in the Shiprocket panel.';
        [$code, $j, $err] = wmo_sr_http('POST', $base . '/v1/external/orders/update/adhoc', ['Authorization: Bearer ' . $tok], wmo_sr_body($pdo, $r, $cust, $pick));
        if (($code === 200 || $code === 201) && $err === '' && !(is_array($j) && !empty($j['errors']))) { $pdo->prepare("UPDATE wmo_order SET sr_note = ? WHERE id = ?")->execute(['Products updated in Shiprocket ' . date('j M, g:i A'), (int)$r['id']]); return 'Shiprocket order updated with the new products.'; }
        $msg = $err !== '' ? $err : (is_array($j) ? trim((string)($j['message'] ?? '') . ' ' . (!empty($j['errors']) ? mb_substr(json_encode($j['errors'], JSON_UNESCAPED_UNICODE), 0, 140) : '')) : '');
        $note = 'Shiprocket still has the OLD products (HTTP ' . $code . ($msg !== '' ? ': ' . mb_substr($msg, 0, 160) : '') . '): change ' . $r['order_no'] . ' in the Shiprocket panel.'; $pdo->prepare("UPDATE wmo_order SET sr_note = ? WHERE id = ?")->execute([mb_substr($note, 0, 250), (int)$r['id']]); return $note;
    } catch (Throwable $e) { error_log('wmo_sr_update: ' . $e->getMessage()); return 'Shiprocket was NOT updated: change the products of ' . $r['order_no'] . ' in the Shiprocket panel.'; }
}
/** 🗑 Cancel the order in Shiprocket too (RTO resend / Exchange deleted from the Report). Returns a short note; never throws. */
function wmo_sr_cancel(PDO $pdo, array $r): string
{
    $sid = trim((string)($r['sr_order_id'] ?? '')); if ($sid === '') return '';
    try {
        [$tok, $er] = wmo_sr_token($pdo); if ($tok === '') return 'Shiprocket was NOT cancelled (' . $er . '): cancel ' . $r['order_no'] . ' in the Shiprocket panel.';
        $base = rtrim(function_exists('tmph_cfg') ? (string)tmph_cfg('SHIPROCKET_BASE', 'https://apiv2.shiprocket.in') : 'https://apiv2.shiprocket.in', '/');
        [$code, $j, $err] = wmo_sr_http('POST', $base . '/v1/external/orders/cancel', ['Authorization: Bearer ' . $tok], ['ids' => [is_numeric($sid) ? (int)$sid : $sid]]);
        if (($code === 200 || $code === 201 || $code === 204) && $err === '') { $pdo->prepare("UPDATE wmo_order SET sr_note = ? WHERE id = ?")->execute(['Cancelled in Shiprocket ' . date('j M, g:i A'), (int)$r['id']]); return 'Shiprocket order cancelled.'; }
        $msg = $err !== '' ? $err : (is_array($j) ? trim((string)($j['message'] ?? '')) : '');
        return 'Shiprocket did NOT cancel it (HTTP ' . $code . ($msg !== '' ? ': ' . mb_substr($msg, 0, 140) : '') . '): cancel ' . $r['order_no'] . ' in the Shiprocket panel.';
    } catch (Throwable $e) { error_log('wmo_sr_cancel: ' . $e->getMessage()); return 'Shiprocket was NOT cancelled: cancel ' . $r['order_no'] . ' in the Shiprocket panel.'; }
}
/** the person's name for the order history */
function wmo_who(PDO $pdo, array $auth): string
{
    $me = (int)($auth['employee_id'] ?? 0); $who = '';
    try { $who = $me > 0 && function_exists('employee_names_by_id') ? (string)(employee_names_by_id($pdo)[$me] ?? '') : ''; } catch (Throwable $e) { }
    return $who !== '' ? $who : (string)($auth['username'] ?? 'Someone');
}
/** The GST invoice of a confirmed manual order: made by the billing module of the chain cart (wch.php, with the GST details of Learn & Setup -> Cart setup -> Billing) and sent to the customer on WhatsApp.
 *  The module makes invoices from a cart, so a finished cart row is written for the order. Returns a short note; never throws. */
function wmo_invoice(PDO $pdo, array $r, array $cust, int $emp = 0): string
{
    foreach (['wch_billing_gate', 'wch_bill_make', 'wch_bill_send', 'wch_arr'] as $f) if (!function_exists($f)) return 'GST invoice is not available on this server.';
    try {
        $g = wch_billing_gate($pdo); if (empty($g['ok'])) return 'GST invoice not made: the billing details are incomplete (Learn & Setup → Cart setup → Billing: ' . implode(', ', array_slice((array)($g['missing'] ?? []), 0, 4)) . '). Then press "GST invoice" on the order.';
        $L = json_decode((string)$r['lines_json'], true) ?: []; $lines = [];
        foreach ($L as $l) { $parts = wmo_split((int)$l['total_p'], array_fill(0, max(1, (int)$l['qty']), 1)); for ($i = 0; $i < max(1, (int)$l['qty']); $i++) $lines[] = ['kind' => !empty($l['chain']) ? 'chain' : 'perfume', 'vid' => (int)$l['vid'], 'sku' => (string)($l['sku'] ?? ''), 'short' => (string)$l['short'], 'title' => (string)$l['title'], 'ml' => $l['ml'] === null ? null : (int)$l['ml'], 'amount_p' => (int)$parts[$i]]; }
        $plan = ['lines' => $lines, 'sum_p' => (int)$r['total_p']];
        $ship = ['name' => $cust['name'], 'address1' => $cust['addr1'], 'address2' => trim($cust['addr2'] . ($cust['landmark'] !== '' ? ', ' . $cust['landmark'] : ''), ', '), 'city' => $cust['city'], 'zip' => $cust['pin'], 'province' => $cust['state'], 'province_code' => ''];
        $q = $pdo->prepare("SELECT * FROM wch_cart WHERE order_name = ? ORDER BY id DESC LIMIT 1"); $q->execute([(string)$r['order_no']]); $cart = $q->fetch();
        if (!$cart) {
            $now = date('Y-m-d H:i:s');
            $pdo->prepare("INSERT INTO wch_cart (phone, emp_id, status, total_p, ml, lines_json, plan_json, order_sid, order_name, order_mode, order_paid, order_at, order_total_p, ship_json, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
                ->execute([(string)$r['phone'], (int)$r['assign_emp'], 'ordered', (int)$r['total_p'], (int)$r['ml'], json_encode(array_map(fn($l) => ['vid' => (int)$l['vid'], 'qty' => (int)$l['qty']], $L)), json_encode($plan, JSON_UNESCAPED_UNICODE), (string)wmo_sid((int)$r['id']), (string)$r['order_no'], (int)$r['cod_p'] > 0 ? 'cod' : 'prepaid', 1, $now, (int)$r['total_p'], json_encode($ship, JSON_UNESCAPED_UNICODE), $now, $now]);
            $q = $pdo->prepare("SELECT * FROM wch_cart WHERE id = ?"); $q->execute([(int)$pdo->lastInsertId()]); $cart = $q->fetch();
        }
        [$ok, $err, , $inv] = wch_bill_make($pdo, $cart, ''); if (!$ok || !$inv) return 'GST invoice not made: ' . $err;
        [$ok2, $err2] = wch_bill_send($pdo, $inv, $emp); return $ok2 ? 'GST invoice ' . $inv['inv_no'] . ' sent to the customer.' : 'GST invoice ' . $inv['inv_no'] . ' made but not sent: ' . $err2;
    } catch (Throwable $e) { error_log('wmo_invoice: ' . $e->getMessage()); return 'GST invoice not made: ' . mb_substr($e->getMessage(), 0, 120); }
}


// ------------------------------------------------------------------------------------------------------------------ the customer's page
function wmo_page(string $title, string $body, int $status = 200, ?callable $after = null): void
{
    http_response_code($status); header('Content-Type: text/html; charset=UTF-8'); header('Cache-Control: no-store'); header('X-Robots-Tag: noindex');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . htmlspecialchars($title) . '</title><style>'
        . ':root{--g:#128c5a;--ink:#17202a;--mut:#667781;--line:#e3e8ee;--bad:#c0392b}*{box-sizing:border-box}body{margin:0;background:#f3f6f4;color:var(--ink);font:16px/1.45 system-ui,-apple-system,Segoe UI,Roboto,sans-serif}'
        . '.w{max-width:520px;margin:0 auto;padding:16px 14px 40px}h1{font-size:21px;margin:6px 0 2px}.sub{color:var(--mut);font-size:14px;margin-bottom:12px}.card{background:#fff;border-radius:16px;padding:14px;margin:12px 0;box-shadow:0 1px 6px #0001}'
        . '.ln{display:flex;justify-content:space-between;gap:10px;padding:5px 0;border-bottom:1px dashed var(--line);font-size:14.5px}.ln:last-child{border:0}.tot{font-weight:800}label{display:block;font-weight:700;font-size:14px;margin:12px 0 4px}label small{font-weight:400;color:var(--mut)}'
        . 'input{width:100%;font:inherit;padding:12px;border:1.5px solid #cfd8dc;border-radius:12px;background:#fff}input:focus{outline:0;border-color:var(--g)}.r2{display:grid;grid-template-columns:1fr 1fr;gap:10px}'
        . 'button{width:100%;margin-top:16px;padding:15px;border:0;border-radius:14px;background:var(--g);color:#fff;font-weight:800;font-size:17px;font-family:inherit;cursor:pointer}.err{background:#fdecea;color:var(--bad);border-radius:12px;padding:10px 12px;margin:10px 0;font-weight:700}.ok{font-size:44px;text-align:center}'
        . '</style></head><body><div class="w">' . $body . '</div></body></html>';
    if ($after) {      // the customer already has his page: the messages, the invoice and Shiprocket are done now, without making him wait
        ignore_user_abort(true); @set_time_limit(90);
        if (function_exists('fastcgi_finish_request')) { fastcgi_finish_request(); } else { header('Connection: close'); @ob_end_flush(); @flush(); }
        try { $after(); } catch (Throwable $e) { error_log('wmo after: ' . $e->getMessage()); }
    }
    exit;
}
/** GET = the form; POST = the customer pressed Done. */
function wmo_form(PDO $pdo): void
{
    if (!wmo_tables($pdo)) wmo_page('Order', '<div class="card">Please try again in a moment.</div>', 503);
    $t = preg_replace('/[^a-f0-9]/', '', (string)($_GET['t'] ?? '')); $e = static function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
    if (strlen($t) !== 32 || !wmo_throttle('form' . $t, 30)) wmo_page('Order', '<div class="card"><b>This link is not valid.</b><br>Please ask us on WhatsApp for a new one.</div>', 404);
    $q = $pdo->prepare("SELECT * FROM wmo_order WHERE token = ?"); $q->execute([$t]); $r = $q->fetch();
    if (!$r) wmo_page('Order', '<div class="card"><b>This link is not valid.</b><br>Please ask us on WhatsApp for a new one.</div>', 404);
    $L = json_decode((string)$r['lines_json'], true) ?: [];
    if ($r['status'] === 'confirmed') wmo_page('Order confirmed', '<div class="card"><div class="ok">✅</div><h1 style="text-align:center">Your order ' . $e($r['order_no']) . ' is confirmed</h1><p style="text-align:center" class="sub">Thank you! We will message you the tracking details on WhatsApp.</p></div>');
    if ($r['status'] === 'cancelled' || strtotime((string)$r['created_at']) < time() - 7 * 86400) wmo_page('Order', '<div class="card"><b>This link has expired.</b><br>Please ask us on WhatsApp for a new one.</div>', 410);
    $err = ''; $v = ['name' => '', 'phone' => '', 'phone2' => '', 'addr1' => '', 'addr2' => '', 'landmark' => '', 'pin' => '', 'city' => '', 'state' => '', 'email' => ''];
    $c0 = function_exists('wa_contact') ? wa_contact($pdo, (string)$r['phone']) : null; $v['phone'] = (string)$r['phone']; $v['name'] = $c0 ? trim((string)($c0['name'] ?? '')) : '';      // the chat's number and name are filled in; the customer can change them
    $ad0 = json_decode((string)($r['addr_json'] ?? ''), true); if (is_array($ad0)) { if (!empty($ad0['name'])) $v['name'] = (string)$ad0['name']; foreach (['addr1', 'landmark', 'pin', 'city', 'state'] as $k0) if (!empty($ad0[$k0])) $v[$k0] = (string)$ad0[$k0]; }   // typed by the salesperson on the Manual order page: the customer only checks it
    if (empty($r['opened_at'])) $pdo->prepare("UPDATE wmo_order SET opened_at = ? WHERE id = ?")->execute([date('Y-m-d H:i:s'), (int)$r['id']]);
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        foreach ($v as $k => $_) $v[$k] = (string)($_POST[$k] ?? '');
        [$cl, $er] = wmo_check_form($_POST, (string)$r['phone']);
        if ($er === '' && wmo_throttle('submit' . $t, 6)) {
            $pdo->beginTransaction();
            try {
                $lk = $pdo->prepare("SELECT status FROM wmo_order WHERE id = ? FOR UPDATE"); $lk->execute([(int)$r['id']]);
                if ($lk->fetchColumn() === 'confirmed') { $pdo->commit(); wmo_page('Order confirmed', '<div class="card"><div class="ok">✅</div><h1 style="text-align:center">Your order ' . $e($r['order_no']) . ' is confirmed</h1></div>'); }
                $no = wmo_finalize($pdo, $r, $cl); $pdo->commit();
                wmo_page('Order confirmed', '<div class="card"><div class="ok">✅</div><h1 style="text-align:center">Thank you, ' . $e(explode(' ', $cl['name'])[0]) . '!</h1><p style="text-align:center">Your order <b>' . $e($no) . '</b> is confirmed.<br>We will message you the tracking details on WhatsApp.</p></div>', 200, function () use ($pdo, $r, $cl) { wmo_notify($pdo, $r, $cl); });
            } catch (Throwable $ex) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('wmo_form: ' . $ex->getMessage()); if (function_exists('wa_log')) { try { wa_log($pdo, 'wmo', false, 'Done on ' . $r['order_no'] . ': ' . mb_substr($ex->getMessage(), 0, 300)); } catch (Throwable $e2) { } } $err = 'Something went wrong (' . mb_substr(preg_replace('/\s+/', ' ', $ex->getMessage()), 0, 110) . '). Please press Done once more, or tell us on WhatsApp.'; }
        } else $err = $er !== '' ? $er : 'Please wait a minute and try again.';
    }
    $rows = ''; foreach ($L as $l) $rows .= '<div class="ln"><span>' . (int)$l['qty'] . ' × ' . $e($l['short']) . (!empty($l['chain']) ? '' : ($l['label'] !== '' ? ' · ' . $e($l['label']) : '')) . '</span>' . (!empty($l['single']) ? '<span>' . $e(wmo_rs((int)$l['total_p'])) . '</span>' : '') . '</div>';
    $money = '<div class="ln tot"><span>Order total</span><span>' . $e(wmo_rs((int)$r['total_p'])) . '</span></div>' . ((int)$r['paid_p'] > 0 ? '<div class="ln"><span>Already paid</span><span>' . $e(wmo_rs((int)$r['paid_p'])) . '</span></div>' : '')
        . ((int)$r['cod_p'] > 0 ? '<div class="ln tot"><span>Pay on delivery</span><span>' . $e(wmo_rs((int)$r['cod_p'])) . '</span></div>' : '<div class="ln"><span>Payment</span><span>Fully paid ✅</span></div>');
    $f = function ($n, $lab, $ph = '', $attr = '') use ($v, $e) { return '<label>' . $lab . '</label><input name="' . $n . '" value="' . $e($v[$n]) . '" ' . $attr . ($ph !== '' ? ' placeholder="' . $e($ph) . '"' : '') . '>'; };
    $stf = function ($n) use ($v, $e) {      // a list of the states: the GST on the invoice needs a real state
        $sts = function_exists('wch_states') ? array_values(wch_states()) : [];
        if (!$sts) return '<label>State</label><input name="state" value="' . $e($v['state']) . '" required id="state">';
        $o = '<option value="">— choose —</option>'; foreach ($sts as $x) $o .= '<option value="' . $e($x) . '"' . (strcasecmp($v['state'], $x) === 0 ? ' selected' : '') . '>' . $e($x) . '</option>';
        return '<label>State</label><select name="state" id="state" required style="width:100%;font:inherit;padding:12px;border:1.5px solid #cfd8dc;border-radius:12px;background:#fff">' . $o . '</select>';
    };
    $body = '<h1>🧾 Your order ' . $e($r['order_no']) . '</h1><div class="sub">TM Perfume House · please check and add your delivery details</div><div class="card">' . $rows . '</div><div class="card">' . $money . '</div>'
        . ($err !== '' ? '<div class="err">' . $e($err) . '</div>' : '') . '<form method="post" class="card" autocomplete="on">'
        . $f('name', 'Full name', '', 'required autocomplete="name"') . $f('phone', 'Mobile number <small>(the one you use on WhatsApp)</small>', '10-digit mobile', 'required inputmode="numeric" maxlength="14" autocomplete="tel"') . $f('phone2', 'Second mobile number <small>(optional)</small>', '', 'inputmode="numeric" maxlength="14"')
        . $f('addr1', 'House / flat no., building, street', '', 'required autocomplete="address-line1"') . $f('addr2', 'Area / locality <small>(optional)</small>', '', 'autocomplete="address-line2"') . $f('landmark', 'Landmark <small>(optional)</small>')
        . '<div class="r2"><div>' . $f('pin', 'Pincode <small>(exactly 6 digits)</small>', '6 digits', 'required inputmode="numeric" pattern="[1-9][0-9]{5}" minlength="6" maxlength="6" title="Exactly 6 digits" id="pin" autocomplete="postal-code"') . '</div><div>' . $f('city', 'City', '', 'required id="city"') . '</div></div>' . $stf('state') . $f('email', 'E-mail <small>(optional)</small>', '', 'type="email"')
        . '<button type="submit">Done — confirm my order</button></form>'
        . '<script>(function(){var p=document.getElementById("pin"),c=document.getElementById("city"),s=document.getElementById("state");if(!p)return;p.addEventListener("input",function(){var v=p.value.replace(/\D/g,"").slice(0,6);if(v!==p.value)p.value=v;if(v.length===6){fetch(location.pathname.replace(/[^\/]*$/,"")+"api.php?action=wmo.pin&pin="+v).then(function(r){return r.json()}).then(function(d){if(d&&d.city){if(!c.value)c.value=d.city;if(!s.value)s.value=d.state}}).catch(function(){})}})})();</script>';
    wmo_page('Your order ' . $r['order_no'], $body);
}

}   // function_exists guard

// ---------------------------------------------------------------------------------------------------------------- actions
$__wmo = (string)($action ?? ($_GET['action'] ?? ''));
if (strpos($__wmo, 'wmo.') === 0) {
    if ($__wmo === 'wmo.form') wmo_form($pdo);
    if ($__wmo === 'wmo.pin') { if (!wmo_throttle('pin', 40)) json_response(['error' => 'Too many tries.'], 429); json_response(wmo_pin_lookup(preg_replace('/\D+/', '', (string)($_GET['pin'] ?? ''))) ?: ['city' => '', 'state' => '']); }
    $auth = require_auth();
    if (!wmo_tables($pdo)) json_response(['error' => 'Storage is not available.'], 500);
    if (!wmo_on($pdo)) json_response(['error' => 'Manual orders are switched off (setting wmo_on).'], 403);
    $isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'; $in = $isPost ? json_input() : $_GET; $me = (int)($auth['employee_id'] ?? 0);
    $chat = function () use ($pdo, $auth, $in) { $k = wmo_phone10($in['phone'] ?? ''); $c = strlen($k) === 10 && function_exists('wa_contact') ? wa_contact($pdo, $k) : null; if (!$c) json_response(['error' => 'Chat not found.'], 404); if (function_exists('wa_can_chat') && !wa_can_chat($pdo, $auth, $c) && !(wmo_is_rx($in['otype'] ?? '') && wmo_rx_ok($pdo, $auth))) json_response(['error' => 'This chat is assigned to someone else.'], 403); return $c; };
    $mine = function () use ($pdo, $auth, $in, $__wmo) { $q = $pdo->prepare("SELECT * FROM wmo_order WHERE id = ?"); $q->execute([(int)($in['id'] ?? 0)]); $r = $q->fetch(); if (!$r) json_response(['error' => 'Order not found.'], 404); $c = wa_contact($pdo, (string)$r['phone']); if ($c && function_exists('wa_can_chat') && !wa_can_chat($pdo, $auth, $c) && !(in_array($__wmo, ['wmo.invoice', 'wmo.shiprocket'], true) && wmo_dsp_ok($pdo, $auth)) && !(wmo_is_rx($r['otype'] ?? '') && wmo_rx_ok($pdo, $auth))) json_response(['error' => 'This chat is assigned to someone else.'], 403); return $r; };
    switch ($__wmo) {
        case 'wmo.dsp_access': { json_response(['ok' => wmo_dsp_ok($pdo, $auth)]); }
        case 'wmo.rx_access': {   // ↩ may this person make RTO resend / Exchange orders? (Admin also gets the list of people who may)
            $adm = in_array((string)($auth['role'] ?? ''), ['Admin', 'HR'], true); $o = ['ok' => wmo_rx_ok($pdo, $auth), 'admin' => $adm, 'report' => $adm || wmo_rx_ok($pdo, $auth) || wmo_dsp_ok($pdo, $auth)];
            if ($adm) { $ids = wmo_rx_emps($pdo); $names = employee_names_by_id($pdo); asort($names); $o['emps'] = $ids; $o['people'] = []; foreach ($names as $i => $n) $o['people'][] = ['id' => (int)$i, 'name' => (string)$n, 'on' => in_array((int)$i, $ids, true)]; }
            if ($adm || $o['ok']) $o['staff'] = wmo_rx_staff($pdo);      // the list for "give it to" on the new-order form
            if ($adm || $o['ok']) $o['defaults'] = wmo_rx_defaults($pdo);
            json_response($o);
        }
        case 'wmo.rx_handlers_save': {   // 👥 who gets every new RTO resend / every new Exchange by itself (Admin / HR)
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            if (!in_array((string)($auth['role'] ?? ''), ['Admin', 'HR'], true)) json_response(['error' => 'Only Admin or HR can choose this.'], 403);
            $names = employee_names_by_id($pdo); $d = [];
            foreach (['rto', 'exchange'] as $k) { $ids = []; foreach ((array)($in[$k] ?? []) as $e) { $e = (int)$e; if ($e > 0 && isset($names[$e])) $ids[$e] = $e; } $d[$k] = array_slice(array_values($ids), 0, 12); }
            setting_set($pdo, 'wmo_rx_hand_def', json_encode($d)); $moved = 0; $mk = (string)($in['kind'] ?? '');
            if (!empty($in['apply_open'])) {   // also give the orders that are still open (nobody yet, or somebody has not finished) to the new people: of the chosen kind, or of both kinds when none is named
                foreach (in_array($mk, ['rto', 'exchange'], true) ? [$mk] : ['rto', 'exchange'] as $kk) {
                    $oq = $pdo->prepare("SELECT o.id FROM wmo_order o WHERE o.otype = ? AND o.status <> 'cancelled' AND o.created_at >= ? AND (NOT EXISTS (SELECT 1 FROM wmo_rx_hand h WHERE h.order_id = o.id) OR EXISTS (SELECT 1 FROM wmo_rx_hand h2 WHERE h2.order_id = o.id AND h2.done_at IS NULL)) ORDER BY o.id DESC LIMIT 500");
                    $oq->execute([$kk, date('Y-m-d H:i:s', time() - 30 * 86400)]);
                    foreach ($oq->fetchAll(PDO::FETCH_COLUMN) as $oid) { try { wmo_rx_set_handlers($pdo, (int)$oid, $d[$kk], $names); $moved++; } catch (Throwable $e) { } }
                }
            }
            json_response(['ok' => true, 'defaults' => $d, 'moved' => $moved, 'message' => ($moved ? $moved . ' open order' . ($moved === 1 ? ' is' : 's are') . ' given to the new people now. ' : '') . 'Saved. Every new RTO resend goes to ' . ($d['rto'] ? count($d['rto']) . ' person(s)' : 'nobody') . ' and every new Exchange to ' . ($d['exchange'] ? count($d['exchange']) . ' person(s)' : 'nobody') . ' by itself.']);
        }
        case 'wmo.rx_access_save': {
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            if (!in_array((string)($auth['role'] ?? ''), ['Admin', 'HR'], true)) json_response(['error' => 'Only Admin or HR can choose who makes RTO / Exchange orders.'], 403);
            $names = employee_names_by_id($pdo); $ids = []; foreach ((array)($in['emps'] ?? []) as $i) { $i = (int)$i; if ($i > 0 && isset($names[$i])) $ids[$i] = $i; } $ids = array_slice(array_values($ids), 0, 30);
            setting_set($pdo, 'wmo_rto_emps', json_encode($ids));
            json_response(['ok' => true, 'emps' => $ids, 'message' => $ids ? count($ids) . ' ' . (count($ids) === 1 ? 'person' : 'people') . ' can make RTO / Exchange orders now.' : 'Only Admin and HR can make RTO / Exchange orders now.']);
        }
        case 'wmo.rx_assign': {   // 👤 give an RTO resend / Exchange order to one or MORE people (Admin / HR): it comes to each one's My Day. Nothing about sales, collection or commission changes.
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            if (!in_array((string)($auth['role'] ?? ''), ['Admin', 'HR'], true)) json_response(['error' => 'Only Admin or HR can give these orders to people.'], 403);
            $id = (int)($in['id'] ?? 0); $q = $pdo->prepare("SELECT id, otype, status FROM wmo_order WHERE id = ?"); $q->execute([$id]); $o = $q->fetch();
            if (!$o || !wmo_is_rx($o['otype'] ?? '')) json_response(['error' => 'This is not an RTO resend / Exchange order.'], 404); if ($o['status'] === 'cancelled') json_response(['error' => 'This order is cancelled.'], 422);
            $names = employee_names_by_id($pdo); $emps = isset($in['emps']) ? (array)$in['emps'] : ((int)($in['emp_id'] ?? 0) > 0 ? [(int)$in['emp_id']] : []);
            $list = wmo_rx_set_handlers($pdo, $id, $emps, $names);
            json_response(['ok' => true, 'handlers' => $list, 'handler' => implode(', ', array_column($list, 'name')), 'message' => $list ? 'Given to ' . implode(', ', array_column($list, 'name')) . '. It is in their My Day now.' : 'Taken back: nobody has this order now.']);
        }
        case 'wmo.rx_done': {   // ✓ a person marks HIS part of an RTO resend / Exchange order done, or undoes it (Admin / HR may do it for a person: emp_id)
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $id = (int)($in['id'] ?? 0); $me2 = (int)($auth['employee_id'] ?? 0); $adm = in_array((string)($auth['role'] ?? ''), ['Admin', 'HR'], true); $who = $adm && (int)($in['emp_id'] ?? 0) > 0 ? (int)$in['emp_id'] : $me2;
            $u = $pdo->prepare("UPDATE wmo_rx_hand SET done_at = ? WHERE order_id = ? AND emp_id = ?"); $u->execute([!empty($in['done']) ? date('Y-m-d H:i:s') : null, $id, $who]);
            if (!$u->rowCount()) { $c = $pdo->prepare("SELECT 1 FROM wmo_rx_hand WHERE order_id = ? AND emp_id = ?"); $c->execute([$id, $who]); if (!$c->fetchColumn()) json_response(['error' => 'This order is not given to you.'], 403); }
            json_response(['ok' => true]);
        }
        case 'wmo.rx_mine': {   // 🧰 what was given to me (shown in My Day)
            json_response(['ok' => true, 'orders' => wmo_rx_mine($pdo, (int)($auth['employee_id'] ?? 0))]);
        }
        case 'wmo.rx_report': {
            if (!(in_array((string)($auth['role'] ?? ''), ['Admin', 'HR'], true) || wmo_rx_ok($pdo, $auth) || wmo_dsp_ok($pdo, $auth))) json_response(['error' => 'This report is for Admin, Dispatch and the people who make RTO / Exchange orders.'], 403);
            $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($in['from'] ?? '')) ? (string)$in['from'] : biz_today($pdo); $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($in['to'] ?? '')) ? (string)$in['to'] : $from; if ($to < $from) $to = $from;
            if ((strtotime($to) - strtotime($from)) > 120 * 86400) $from = date('Y-m-d', strtotime($to) - 120 * 86400);
            $rep = wmo_rx_report($pdo, $from, $to); if (in_array((string)($auth['role'] ?? ''), ['Admin', 'HR'], true)) { $nm = employee_names_by_id($pdo); asort($nm); $rep['staff'] = wmo_rx_staff($pdo); }
            json_response(['ok' => true] + $rep);
        }
        case 'wmo.dsp_list': case 'wmo.dsp_export': {
            if (!wmo_dsp_ok($pdo, $auth)) json_response(['error' => 'The manual orders list is for Admin, Dispatch, the Admin department and Sales Heads.'], 403);
            $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($in['from'] ?? '')) ? (string)$in['from'] : biz_today($pdo); $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($in['to'] ?? '')) ? (string)$in['to'] : $from; if ($to < $from) $to = $from;
            if ((strtotime($to) - strtotime($from)) > 400 * 86400) json_response(['error' => 'Choose at most 400 days.'], 422);
            $status = (string)($in['status'] ?? ''); $pay = (string)($in['pay'] ?? ''); $qq = (string)($in['q'] ?? ''); $tot = 0; $sum = [];
            if ($__wmo === 'wmo.dsp_export') { @set_time_limit(120); $rows = wmo_dsp_rows($pdo, $from, $to, $status, $pay, $qq, 5000, 0, $tot, $sum); json_response(['ok' => true, 'rows' => $rows, 'total' => $tot, 'from' => $from, 'to' => $to, 'costs' => wmo_costs($pdo)]); }
            $page = max(1, (int)($in['page'] ?? 1)); $per = 30; $rows = wmo_dsp_rows($pdo, $from, $to, $status, $pay, $qq, $per, ($page - 1) * $per, $tot, $sum);
            $bill = ['ok' => true, 'missing' => []]; try { if (function_exists('wch_billing_gate')) { $g = wch_billing_gate($pdo); $bill = ['ok' => !empty($g['ok']), 'missing' => array_values(array_slice((array)($g['missing'] ?? []), 0, 8))]; } else $bill = ['ok' => false, 'missing' => ['GST invoice module is not installed']]; } catch (Throwable $e) { }   // why invoices are not made: the GST billing details
            json_response(['ok' => true, 'rows' => $rows, 'total' => $tot, 'page' => $page, 'pages' => max(1, (int)ceil($tot / $per)), 'sum' => $sum, 'from' => $from, 'to' => $to, 'billing' => $bill]);
        }
        case 'wmo.weight_get': {   // ⚖ Admin → Rates & weights: the dated weights + the payment-proof rules
            if (!wmo_dsp_ok($pdo, $auth)) json_response(['error' => 'Not allowed.'], 403);
            $sizes = []; try { $sizes = array_map('intval', $pdo->query("SELECT DISTINCT v.ml FROM wch_var v JOIN wch_prod p ON p.pid = v.pid WHERE v.ml IS NOT NULL AND v.ml > 0 AND p.kind NOT IN ('chain','other') ORDER BY v.ml")->fetchAll(PDO::FETCH_COLUMN)); } catch (Throwable $e) { }
            $gst = null; try { if (function_exists('wch_b_get')) { $bb = wch_b_get($pdo); $gst = ['perfume' => (float)$bb['rate_perfume'], 'chain' => (float)$bb['rate_chain']]; } } catch (Throwable $e) { }
            json_response(['ok' => true, 'weights' => wmo_weights($pdo), 'history' => array_reverse(wmo_weight_hist($pdo)), 'sizes' => $sizes, 'proof' => wmo_proof_cfg($pdo), 'gst' => $gst, 'today' => date('Y-m-d'), 'can_edit' => in_array((string)($auth['role'] ?? ''), ['Admin', 'HR'], true)]);
        }
        case 'wmo.weight_save': {   // a new version from a date (the same date replaces that version)
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            if (!in_array((string)($auth['role'] ?? ''), ['Admin', 'HR'], true)) json_response(['error' => 'Only Admin or HR can change the weights.'], 403);
            $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($in['from'] ?? '')) ? (string)$in['from'] : date('Y-m-d'); if ($from < '2020-01-01' || $from > date('Y-m-d', strtotime('+370 days'))) json_response(['error' => 'Choose a valid date (from 2020, at most a year ahead).'], 422);
            $sz = []; foreach ((array)($in['sizes'] ?? []) as $k => $v) { if (!is_numeric($k) || $v === '' || $v === null) continue; if (!is_numeric($v) || (float)$v < 0 || (float)$v > 20000) json_response(['error' => 'Weights are grams from 0 to 20000.'], 422); $sz[(string)(0 + $k)] = (int)round((float)$v); }
            $one = function ($v, $d) { return ($v === '' || $v === null || !is_numeric($v)) ? $d : max(0, min(20000, (int)round((float)$v))); };
            $hist = array_values(array_filter(wmo_weight_hist($pdo), function ($e) use ($from) { return $e['from'] !== $from; }));
            $hist[] = ['from' => $from, 'sizes' => (object)$sz, 'chain' => $one($in['chain'] ?? null, 40), 'other' => $one($in['other'] ?? null, 100), 'pack' => $one($in['pack'] ?? null, 60), 'by' => (string)($auth['username'] ?? ''), 'at' => date('Y-m-d H:i:s')];
            usort($hist, function ($x, $y) { return strcmp($x['from'], $y['from']); }); $hist = array_slice($hist, -60);
            setting_set($pdo, 'wmo_weight', json_encode(['hist' => $hist], JSON_UNESCAPED_UNICODE));
            json_response(['ok' => true]);
        }
        case 'wmo.proof_cfg_save': {
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            if (!in_array((string)($auth['role'] ?? ''), ['Admin', 'HR'], true)) json_response(['error' => 'Only Admin or HR can change the payment proof rules.'], 403);
            setting_set($pdo, 'wmo_proof', json_encode(['days' => max(1, min(60, (int)($in['days'] ?? 3))), 'tol' => max(0, min(100, (float)($in['tol'] ?? 1)))]));
            json_response(['ok' => true, 'proof' => wmo_proof_cfg($pdo)]);
        }
        case 'wmo.dsp_gateway': {   // which gateway / QR the money came through (set by Dispatch / Admin)
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            if (!wmo_dsp_ok($pdo, $auth)) json_response(['error' => 'Not allowed.'], 403);
            $g = trim((string)($in['gateway'] ?? '')); if (!in_array($g, ['', 'Razorpay', 'Quick', 'UPI QR', 'Bank transfer', 'Cash / COD', 'Other'], true)) json_response(['error' => 'Choose one of the listed gateways.'], 422);
            $pdo->prepare("UPDATE wmo_order SET gateway = ? WHERE id = ?")->execute([$g, (int)($in['id'] ?? 0)]); json_response(['ok' => true, 'gateway' => $g]);
        }
        case 'wmo.cost_get': {   // 💰 purchase cost per size (+ chain, other product) and the perfume sizes in the catalogue
            if (!wmo_dsp_ok($pdo, $auth)) json_response(['error' => 'Not allowed.'], 403);
            $sizes = []; try { $sizes = array_map('intval', $pdo->query("SELECT DISTINCT v.ml FROM wch_var v JOIN wch_prod p ON p.pid = v.pid WHERE v.ml IS NOT NULL AND v.ml > 0 AND p.kind NOT IN ('chain','other') ORDER BY v.ml")->fetchAll(PDO::FETCH_COLUMN)); } catch (Throwable $e) { }
            json_response(['ok' => true, 'costs' => wmo_costs($pdo), 'sizes' => $sizes, 'can_edit' => in_array((string)($auth['role'] ?? ''), ['Admin', 'HR'], true)]);
        }
        case 'wmo.cost_save': {
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            if (!in_array((string)($auth['role'] ?? ''), ['Admin', 'HR'], true)) json_response(['error' => 'Only Admin or HR can change purchase costs.'], 403);
            $sz = []; foreach ((array)($in['sizes'] ?? []) as $k => $v) { if (!is_numeric($k) || $v === '' || $v === null) continue; if (!is_numeric($v) || (float)$v < 0 || (float)$v > 100000) json_response(['error' => 'Costs must be numbers from 0 to 100000.'], 422); $sz[(string)(0 + $k)] = round((float)$v, 2); }
            $one = function ($v) { return ($v === '' || $v === null || !is_numeric($v)) ? null : max(0, min(100000, round((float)$v, 2))); };
            setting_set($pdo, 'fp_cost', json_encode(['sizes' => (object)$sz, 'chain' => $one($in['chain'] ?? null), 'other' => $one($in['other'] ?? null)]));
            json_response(['ok' => true, 'costs' => wmo_costs($pdo)]);
        }
        case 'wmo.dsp_shot': {   // the payment screenshot of one manual order (Dispatch people / Admin)
            if (!wmo_dsp_ok($pdo, $auth)) json_response(['error' => 'Not allowed.'], 403);
            $w2 = (int)($in['which'] ?? 1) === 2; $q = $pdo->prepare($w2 ? "SELECT shot2_mime AS shot_mime, shot2_b64 AS shot_b64 FROM wmo_order WHERE id = ?" : "SELECT shot_mime, shot_b64 FROM wmo_order WHERE id = ?"); $q->execute([(int)($in['id'] ?? 0)]); $r = $q->fetch(); if (!$r || (string)$r['shot_b64'] === '') json_response(['error' => 'No payment screenshot was saved for this order.'], 404);
            while (ob_get_level() > 0) @ob_end_clean(); header('Content-Type: ' . $r['shot_mime']); header('Cache-Control: private, max-age=600'); echo base64_decode((string)$r['shot_b64']); exit;
        }
        case 'wmo.start': {   // sidebar "Manual order": a customer who is not in HRMS yet → make the chat record (held by the salesperson), then the normal manual-order sheet opens on it
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405); $k = wmo_phone10($in['phone'] ?? '');
            if (strlen($k) !== 10) json_response(['error' => 'Enter the 10-digit customer mobile number.'], 422);
            $c = wa_contact($pdo, $k);
            if (!$c) {
                $pdo->prepare("INSERT INTO wa_contacts (phone, wa_id, name, first_seen, state, status, source) VALUES (?, ?, ?, ?, 'unassigned', 'open', '')")->execute([$k, '91' . $k, mb_substr(trim((string)($in['name'] ?? '')), 0, 120), date('Y-m-d H:i:s')]);
                $e = !empty($in['rx']) && wmo_rx_ok($pdo, $auth) ? 0 : (int)($auth['employee_id'] ?? 0);   // ↩ an RTO resend / Exchange never takes the customer's chat
                if ($e > 0) { try { $pdo->prepare("UPDATE wa_contacts SET assigned_emp = ?, state = 'human' WHERE phone = ?")->execute([$e, $k]); } catch (Throwable $ex) { } }
                $c = wa_contact($pdo, $k);
            } elseif (!empty($in['rx']) && wmo_rx_ok($pdo, $auth)) {
                /* the chat stays with whoever has it */
            } elseif (function_exists('wa_can_chat') && !wa_can_chat($pdo, $auth, $c)) {
                $e = (int)($auth['employee_id'] ?? 0);
                if ((int)($c['assigned_emp'] ?? 0) <= 0 && $e > 0) { try { $pdo->prepare("UPDATE wa_contacts SET assigned_emp = ?, state = 'human' WHERE phone = ?")->execute([$e, $k]); } catch (Throwable $ex) { } }
                else json_response(['error' => 'This customer is already with another salesperson.'], 403);
            }
            json_response(['ok' => true, 'phone' => $k, 'name' => (string)($c['name'] ?? '')]);
        }
        case 'wmo.proof_check': {   // the customer's screenshot + the receiver's screenshot: do they agree?
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405); $im = []; foreach ([['image', 'mime'], ['image2', 'mime2']] as [$ik, $mk]) { $mime = strtolower((string)($in[$mk] ?? 'image/jpeg')); $b64 = preg_replace('/^data:[^,]*,/', '', (string)($in[$ik] ?? ''));
                if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) || $b64 === '' || strlen($b64) > 6000000 || base64_decode($b64, true) === false) json_response(['error' => 'Send both screenshots as JPG, PNG or WebP under 4 MB.'], 422); $im[] = [$b64, $mime]; }
            @set_time_limit(90); $c1 = wmo_read_shot($pdo, $im[0][0], $im[0][1], 'customer'); $r1 = wmo_read_shot($pdo, $im[1][0], $im[1][1], 'receiver');
            json_response(['ok' => true, 'verdict' => wmo_proof_verdict($c1, $r1, wmo_proof_cfg($pdo), (string)($in['phone'] ?? '')), 'customer' => $c1, 'receiver' => $r1]);
        }
        case 'wmo.shot_read': {
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405); $mime = strtolower((string)($in['mime'] ?? 'image/jpeg')); $b64 = preg_replace('/^data:[^,]*,/', '', (string)($in['image'] ?? ''));
            if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) || $b64 === '' || strlen($b64) > 6000000 || base64_decode($b64, true) === false) json_response(['error' => 'Send a JPG, PNG or WebP screenshot under 4 MB.'], 422);
            json_response(wmo_read_shot($pdo, $b64, $mime));
        }
        case 'wmo.create': {
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405); $isRx = wmo_is_rx($in['otype'] ?? ''); $oldOrd = '';
            if ($isRx && !wmo_rx_ok($pdo, $auth)) json_response(['error' => 'RTO resend and Exchange orders can be made only by the people Admin allowed.'], 403);
            $c = $chat(); $pay = (string)($in['pay'] ?? ''); if (!in_array($pay, ['prepaid', 'partial', 'cod'], true)) json_response(['error' => 'Choose Full prepaid, Part prepaid or Full COD.'], 422);
            $total = wmo_p($in['total'] ?? 0); $paid = $pay === 'cod' ? 0 : wmo_p($in['paid'] ?? 0); $utr = preg_replace('/[^A-Za-z0-9]/', '', (string)($in['utr'] ?? ''));
            if ($isRx) {   // ↩ RTO resend / 🔁 Exchange: the parcel goes again. No payment screenshot; prepaid may be ₹0 or ₹1; the COD is typed; the old order is a must.
                $oldOrd = mb_substr(trim(preg_replace('/\s+/', ' ', (string)($in['old_order'] ?? ''))), 0, 40); if (mb_strlen(ltrim($oldOrd, '#')) < 3) json_response(['error' => 'Type the old order number (the parcel that came back).'], 422);
                if ((string)($in['kind'] ?? '') === 'noname') json_response(['error' => 'Pick the perfumes from the list for an RTO resend / Exchange.'], 422);
                $paid = $pay === 'cod' ? 0 : max(0, wmo_p($in['paid'] ?? 0)); $codA = $pay === 'prepaid' ? 0 : max(0, wmo_p($in['cod'] ?? 0));
                if ($paid > 50000000 || $codA > 50000000) json_response(['error' => 'The amount is too large.'], 422);
                if ($pay !== 'prepaid' && $codA < 100) json_response(['error' => 'Type the COD amount the courier must collect (or choose Full prepaid).'], 422);
                if ($paid + $codA < 100) $paid = 100;   // a free order is priced ₹1 (the courier needs a value); the COD stays 0
                $total = $paid + $codA; $utr = '';
            } else {
            if ($total < 10000 || $total > 50000000) json_response(['error' => 'The order total must be between ₹100 and ₹500000.'], 422);
            if ($pay === 'prepaid') $paid = $total; if ($pay === 'partial' && ($paid < 100 || $paid >= $total)) json_response(['error' => 'For a part payment the paid amount must be more than ₹1 and less than the total.'], 422);
            if ($pay !== 'cod' && (empty($in['shot']) || empty($in['shot2']))) json_response(['error' => "Upload both screenshots first: the customer's paid screen and the receiver's screen."], 422);
            }
            $proof = null; $gate = '';
            if ($isRx) $gate = 'RTO / Exchange';
            elseif ($pay !== 'cod') {   // the server reads and compares the two screenshots itself — nothing the browser says is trusted
                @set_time_limit(90); $m1 = strtolower((string)($in['shot_mime'] ?? 'image/jpeg')); $m2 = strtolower((string)($in['shot2_mime'] ?? 'image/jpeg')); $b1 = preg_replace('/^data:[^,]*,/', '', (string)$in['shot']); $b2 = preg_replace('/^data:[^,]*,/', '', (string)$in['shot2']);
                foreach ([$m1, $m2] as $mm) if (!in_array($mm, ['image/jpeg', 'image/png', 'image/webp'], true)) json_response(['error' => 'Screenshots must be JPG, PNG or WebP.'], 422);
                if (strlen($b1) > 6000000 || strlen($b2) > 6000000 || base64_decode($b1, true) === false || base64_decode($b2, true) === false) json_response(['error' => 'Send both screenshots under 4 MB.'], 422);
                $c1 = wmo_read_shot($pdo, $b1, $m1, 'customer'); $r1 = wmo_read_shot($pdo, $b2, $m2, 'receiver'); $proof = wmo_proof_verdict($c1, $r1, wmo_proof_cfg($pdo), (string)$c['phone']);
                if (empty($proof['ok']) && !(!empty($in['dup_ok']) && in_array((string)($auth['role'] ?? ''), ['Admin', 'HR'], true) && $c1['dup'] !== '' && strpos((string)$proof['reason'], 'already used') !== false)) json_response(['error' => 'The order cannot be made: ' . $proof['reason'], 'code' => 'proof', 'proof' => $proof], 422);
                if (abs($proof['amount'] - $paid / 100) > max(1, wmo_proof_cfg($pdo)['tol'])) json_response(['error' => 'The screenshots show ' . wmo_rs((int)round($proof['amount'] * 100)) . ' but the paid amount is ' . wmo_rs($paid) . '. Make them equal.', 'code' => 'amount'], 422);
                $utr = (string)$proof['utr']; $gate = (string)$proof['gateway'];
            } else $gate = 'Cash / COD';
            if ($utr !== '') { $dn = wmo_ref_used($pdo, $utr); if ($dn && empty($in['dup_ok'])) json_response(['error' => 'This payment reference (UTR) is already used on order ' . $dn . '. The same payment cannot pay two orders.', 'code' => 'dup', 'order' => $dn], 409); }
            if ((string)($in['kind'] ?? '') === 'noname') {   // 🏷 No Name / 🚗 Car kit: the lines come from the sizes and prices typed, the total must be exactly their sum
                [$L, $ml, $er, $sumP] = wmo_noname_lines((array)($in['nn'] ?? []), (array)($in['ck'] ?? [])); if ($er !== '') json_response(['error' => $er], 422);
                if ($sumP !== $total) json_response(['error' => 'The total ' . wmo_rs($total) . ' must be the sum of the lines (' . wmo_rs($sumP) . ').'], 422);
            } else { [$L, $ml, $er] = wmo_lines($pdo, $total, (array)($in['lines'] ?? []), (array)($in['chains'] ?? []), (array)($in['singles'] ?? []), [], $isRx); if ($er !== '') json_response(['error' => $er], 422); }
            $shot = (string)($in['shot'] ?? ''); $smime = strtolower((string)($in['shot_mime'] ?? 'image/jpeg')); $sb = preg_replace('/^data:[^,]*,/', '', $shot); if ($sb !== '' && (strlen($sb) > 3000000 || !in_array($smime, ['image/jpeg', 'image/png', 'image/webp'], true))) $sb = '';
            $otype = in_array((string)($in['otype'] ?? ''), ['query', 'campaign'], true) || $isRx ? (string)$in['otype'] : ''; $assign = $otype !== '' ? $me : (int)($c['assigned_emp'] ?: $me); /* from the Manual order page: it belongs to the person who makes it */ $token = bin2hex(random_bytes(16)); $now = date('Y-m-d H:i:s');
            $pdo->prepare("INSERT INTO wmo_order (token, phone, emp_id, assign_emp, status, pay, total_p, paid_p, cod_p, utr, ml, lines_json, shot_mime, shot_b64, shot_json, src, note, created_at) VALUES (?,?,?,?, 'draft', ?,?,?,?,?,?,?,?,?,?,?,?,?)")
                ->execute([$token, (string)$c['phone'], $me, $assign, $pay, $total, $paid, $total - $paid, $utr, $ml, json_encode($L, JSON_UNESCAPED_UNICODE), $sb !== '' ? $smime : '', $sb !== '' ? $sb : null, wmo_clip(json_encode($proof ? ($proof + ['customer' => $c1 ?? null, 'receiver' => $r1 ?? null]) : ($in['shot_read'] ?? new stdClass()), JSON_UNESCAPED_UNICODE), 1500), (string)($c['source'] ?? ''), wmo_clip($in['note'] ?? '', 250), $now]);
            $id = (int)$pdo->lastInsertId(); $no = 'WM-' . str_pad((string)$id, 5, '0', STR_PAD_LEFT); $pdo->prepare("UPDATE wmo_order SET order_no = ? WHERE id = ?")->execute([$no, $id]);
            if ($isRx) $pdo->prepare("UPDATE wmo_order SET otype = ?, old_order = ?, rx_reason = ? WHERE id = ?")->execute([$otype, $oldOrd, mb_substr(trim(preg_replace('/\s+/', ' ', (string)($in['reason'] ?? ''))), 0, 190), $id]);
            if ($isRx) { $df = wmo_rx_defaults($pdo); $hs = array_key_exists('handlers', $in) ? (array)$in['handlers'] : ((int)($in['handler'] ?? 0) > 0 ? [(int)$in['handler']] : ($df[$otype] ?? [])); if ($hs) { try { wmo_rx_set_handlers($pdo, $id, $hs, employee_names_by_id($pdo)); } catch (Throwable $e) { error_log('wmo_rx_set_handlers: ' . $e->getMessage()); } } }      // given to people while it is made (the ones picked on the form, else the ones Admin set for this kind): it is in their My Day at once
            if (strtolower(trim((string)($in['channel'] ?? ''))) === 'aisensy') { try { $pdo->prepare("UPDATE wmo_order SET channel = 'AiSensy' WHERE id = ?")->execute([$id]); } catch (Throwable $e) { } }   // 🏷 the order came through AiSensy (another WhatsApp platform): the same order in every way, only tagged
            $cu = is_array($in['cust'] ?? null) ? $in['cust'] : []; $ad = []; foreach (['name' => 60, 'addr1' => 160, 'landmark' => 80, 'pin' => 6, 'city' => 60, 'state' => 60] as $k0 => $n0) $ad[$k0] = wmo_clip($cu[$k0] ?? '', $n0);
            try { $pdo->prepare("UPDATE wmo_order SET otype = ?, addr_json = ?, gateway = ?, proof_json = ? WHERE id = ?")->execute([$otype, array_filter($ad) ? json_encode($ad, JSON_UNESCAPED_UNICODE) : null, $gate, $proof ? json_encode($proof + ['customer' => $c1 ?? null, 'receiver' => $r1 ?? null], JSON_UNESCAPED_UNICODE) : null, $id]); if ($pay !== 'cod' && !empty($b2)) { $pdo->prepare("UPDATE wmo_order SET shot2_mime = ?, shot2_b64 = ? WHERE id = ?")->execute([$m2, $b2, $id]); } } catch (Throwable $ex) { }
            $q = $pdo->prepare("SELECT * FROM wmo_order WHERE id = ?"); $q->execute([$id]); json_response(['ok' => true, 'order' => wmo_out($pdo, $q->fetch())]);
        }
        case 'wmo.confirm': {   // the salesperson typed the customer's address on the Manual order page: the order is FINAL at once (no link) — Orders, Allocation, Dispatch, invoice, confirmation message
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405); $r = $mine(); if ($r['status'] === 'confirmed') json_response(['ok' => true, 'order_no' => $r['order_no']]); if (!in_array($r['status'], ['draft', 'sent'], true)) json_response(['error' => 'This order is already ' . $r['status'] . '.'], 422);
            $cu = is_array($in['cust'] ?? null) ? $in['cust'] : []; $f = ['name' => $cu['name'] ?? '', 'phone' => $cu['phone'] ?? $r['phone'], 'phone2' => '', 'addr1' => $cu['addr1'] ?? '', 'addr2' => '', 'landmark' => $cu['landmark'] ?? '', 'pin' => $cu['pin'] ?? '', 'city' => $cu['city'] ?? '', 'state' => $cu['state'] ?? '', 'email' => ''];
            [$cl, $er] = wmo_check_form($f, (string)$r['phone']); if ($er !== '') json_response(['error' => $er], 422);
            try { $pdo->beginTransaction(); $lk = $pdo->prepare("SELECT status FROM wmo_order WHERE id = ? FOR UPDATE"); $lk->execute([(int)$r['id']]); if ($lk->fetchColumn() === 'confirmed') { $pdo->commit(); json_response(['ok' => true, 'order_no' => $r['order_no']]); }
                $no = wmo_finalize($pdo, $r, $cl); if ($pdo->inTransaction()) $pdo->commit(); }
            catch (Throwable $ex) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('wmo.confirm: ' . $ex->getMessage()); if (function_exists('wa_log')) { try { wa_log($pdo, 'wmo', false, 'Final order ' . $r['order_no'] . ': ' . mb_substr($ex->getMessage(), 0, 300)); } catch (Throwable $e2) { } } json_response(['error' => 'Could not save the order: ' . mb_substr(preg_replace('/\s+/', ' ', $ex->getMessage()), 0, 160)], 500); }
            register_shutdown_function(function () use ($pdo, $r, $cl) { if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request(); @ignore_user_abort(true); @set_time_limit(90); try { wmo_notify($pdo, $r, $cl); } catch (Throwable $e) { } });
            json_response(['ok' => true, 'order_no' => $no]);
        }
        case 'wmo.send': {
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405); $r = $mine(); if (!in_array($r['status'], ['draft', 'sent'], true)) json_response(['error' => 'This order is already ' . $r['status'] . '.'], 422);
            if (wmo_is_rx($r['otype'] ?? '')) json_response(['error' => 'An RTO resend / Exchange order gets no customer link: type the address and save it.'], 422);
            $c = wa_contact($pdo, (string)$r['phone']); $nm = function_exists('wo_first_name') ? wo_first_name((string)($c['name'] ?? '')) : 'ji';
            $text = "Hello " . $nm . "! 🙏 Thank you for your payment" . ((int)$r['paid_p'] > 0 ? " of " . wmo_rs((int)$r['paid_p']) : '') . ".\n\nYour order " . $r['order_no'] . " is ready. Please open this link, check your order and add your delivery address — the order is confirmed as soon as you press Done:\n" . wmo_link((string)$r['token']);
            [$ok, $res] = wa_send_text($pdo, $c, $text, 'emp', $me);
            if (!$ok) json_response(['error' => (string)$res, 'link' => wmo_link((string)$r['token']), 'code' => 'send'], 422);
            $pdo->prepare("UPDATE wmo_order SET status = 'sent', sent_at = ? WHERE id = ?")->execute([date('Y-m-d H:i:s'), (int)$r['id']]);
            if (function_exists('wa_event')) { try { wa_event($pdo, (string)$r['phone'], '🧾 Manual order ' . $r['order_no'] . ' — address link sent (' . wmo_rs((int)$r['total_p']) . ')'); } catch (Throwable $e) { } }
            json_response(['ok' => true, 'link' => wmo_link((string)$r['token'])]);
        }
        case 'wmo.list': {
            $c = $chat(); $q = $pdo->prepare("SELECT * FROM wmo_order WHERE phone = ? ORDER BY id DESC LIMIT 20"); $q->execute([(string)$c['phone']]); json_response(['ok' => true, 'orders' => array_map(fn($r) => wmo_out($pdo, $r, true), $q->fetchAll())]);
        }
        case 'wmo.invoice': {
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405); $r = $mine(); if ($r['status'] !== 'confirmed') json_response(['error' => 'The invoice is made after the customer confirms the order.'], 422);
            $cust = json_decode((string)$r['cust_json'], true) ?: []; $note = wmo_invoice($pdo, $r, $cust, $me); json_response(['ok' => strpos($note, 'sent to the customer') !== false, 'note' => $note]);
        }
        case 'wmo.shiprocket': {
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405); $r = $mine(); if ($r['status'] !== 'confirmed') json_response(['error' => 'The Shiprocket order is made after the customer confirms.'], 422);
            $cust = json_decode((string)$r['cust_json'], true) ?: []; $note = wmo_shiprocket($pdo, $r, $cust); json_response(['ok' => strpos($note, 'created') !== false || strpos($note, 'already') !== false, 'note' => $note]);
        }
        case 'wmo.set_tracking': {   // the tracking ID typed by hand on the Manual orders page (empty = remove it, the Dispatch / Shiprocket AWB shows again)
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            if (!wmo_dsp_ok($pdo, $auth)) json_response(['error' => 'Not allowed.'], 403);
            [$er, $note] = wmo_apply_tracking($pdo, $auth, (int)($in['id'] ?? 0), (string)($in['awb'] ?? ''), (string)($in['courier'] ?? ''));
            if ($er !== '') json_response(['error' => $er], 422);
            json_response(['ok' => true, 'awb' => trim((string)($in['awb'] ?? '')), 'courier' => trim((string)($in['courier'] ?? '')), 'note' => $note]);
        }
        case 'wmo.import_tracking': {   // the AWB sheet: rows of {order_no, awb, courier}. An order that already has a tracking ID is left alone unless overwrite=1.
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            if (!wmo_dsp_ok($pdo, $auth)) json_response(['error' => 'Not allowed.'], 403);
            $rows = is_array($in['rows'] ?? null) ? array_slice($in['rows'], 0, 1000) : []; $ow = !empty($in['overwrite']); $res = ['added' => 0, 'skipped' => [], 'dsp' => 0, 'nodsp' => []];
            foreach ($rows as $x) {
                $no = strtoupper(trim((string)($x['order_no'] ?? ''))); $awb = trim((string)($x['awb'] ?? '')); $co = trim((string)($x['courier'] ?? ''));
                if ($no === '') continue;
                $op = wmo_is_office_pickup($awb) || ($awb === '' && wmo_is_office_pickup($co)); if ($op) $awb = 'Office Pickup';
                if (!$op && ($awb === '' || !preg_match('/^[A-Za-z0-9\-]{5,40}$/', $awb))) { $res['skipped'][] = $no . ': no valid AWB' . ($awb !== '' ? ' (' . $awb . ')' : ''); continue; }
                $q = $pdo->prepare("SELECT id, trk_no FROM wmo_order WHERE order_no = ? AND status = 'confirmed' LIMIT 1"); $q->execute([$no]); $o = $q->fetch();
                if (!$o) { $res['skipped'][] = $no . ': order not found or not confirmed'; continue; }
                if (!$ow && trim((string)$o['trk_no']) !== '' && trim((string)$o['trk_no']) !== $awb) { $res['skipped'][] = $no . ': already has ' . $o['trk_no']; continue; }
                $d = $pdo->prepare("SELECT order_no FROM wmo_order WHERE trk_no = ? AND id <> ? LIMIT 1"); $d->execute([$awb, (int)$o['id']]); if (!$op && $d->fetchColumn()) { $res['skipped'][] = $no . ': AWB ' . $awb . ' is already on another order'; continue; }
                [$er, $note] = wmo_apply_tracking($pdo, $auth, (int)$o['id'], $awb, $co);
                if ($er !== '') $res['skipped'][] = $no . ': ' . $er; else { $res['added']++; if (strpos($note, 'Also') === 0) $res['dsp']++; elseif (strpos($note, 'not in the Dispatch') !== false) $res['nodsp'][] = $no; }
            }
            json_response(['ok' => true, 'added' => $res['added'], 'skipped' => $res['skipped'], 'dispatch' => (int)($res['dsp'] ?? 0), 'not_in_dispatch' => $res['nodsp'] ?? []]);
        }
        case 'wmo.edit_get': {   // ✏️ the order as the Update sheet needs it: its perfumes / chains / other products with their catalogue ids, and whether it may still be changed
            $q = $pdo->prepare("SELECT * FROM wmo_order WHERE " . (!empty($in['id']) ? "id = ?" : "order_no = ?") . " LIMIT 1"); $q->execute([!empty($in['id']) ? (int)$in['id'] : strtoupper(ltrim(trim((string)($in['order_no'] ?? '')), '#'))]); $r = $q->fetch();
            if (!$r) json_response(['error' => 'Manual order not found.'], 404); if (!wmo_edit_can($pdo, $auth, $r)) json_response(['error' => 'Log in with your own employee login to change an order.'], 403);
            $L = json_decode((string)$r['lines_json'], true) ?: []; $cu = json_decode((string)($r['cust_json'] ?? ''), true) ?: [];
            $ed = json_decode((string)($r['edits_json'] ?? ''), true) ?: [];
            json_response(['ok' => true, 'id' => (int)$r['id'], 'order_no' => (string)$r['order_no'], 'status' => (string)$r['status'], 'name' => (string)($cu['name'] ?? ''), 'phone' => (string)$r['phone'], 'pay' => (string)$r['pay'], 'total' => $r['total_p'] / 100, 'paid' => $r['paid_p'] / 100, 'cod' => $r['cod_p'] / 100, 'lock' => wmo_edit_lock($pdo, $r),
                'lines' => array_map(fn($l) => ['vid' => (int)$l['vid'], 'title' => (string)$l['short'], 'label' => (string)$l['label'], 'ml' => $l['ml'] === null ? null : (int)$l['ml'], 'qty' => (int)$l['qty'], 'price' => !empty($l['single']) ? (int)($l['unit_p'] ?? 0) / 100 : (int)$l['mrp_p'] / 100, 'kind' => !empty($l['single']) ? 'single' : (!empty($l['chain']) ? 'chain' : 'perfume')], $L),
                'edits' => array_map(fn($e) => ['at' => (string)($e['at'] ?? ''), 'by' => (string)($e['by'] ?? ''), 'from' => (string)($e['from'] ?? ''), 'to' => (string)($e['to'] ?? ''), 'why' => (string)($e['why'] ?? '')], array_slice($ed, -5))]);
        }
        case 'wmo.update': {   // ✏️ save the changed perfumes. The total, the payment and the address stay exactly as they are; Orders, ML, commission, the SKU sheet and Dispatch follow the new perfumes.
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $q = $pdo->prepare("SELECT * FROM wmo_order WHERE id = ?"); $q->execute([(int)($in['id'] ?? 0)]); $r = $q->fetch(); if (!$r) json_response(['error' => 'Manual order not found.'], 404);
            if (!wmo_edit_can($pdo, $auth, $r)) json_response(['error' => 'Log in with your own employee login to change an order.'], 403);
            $lk = wmo_edit_lock($pdo, $r); if ($lk !== '') json_response(['error' => $lk, 'code' => 'locked'], 422);
            $old = json_decode((string)$r['lines_json'], true) ?: [];
            [$L, $ml, $er] = wmo_lines($pdo, (int)$r['total_p'], (array)($in['lines'] ?? []), (array)($in['chains'] ?? []), (array)($in['singles'] ?? []), array_map(fn($l) => (int)$l['vid'], $old), wmo_is_rx($r['otype'] ?? '')); if ($er !== '') json_response(['error' => $er], 422);
            $from = wmo_lines_text($old); $to = wmo_lines_text($L);
            if ($from === $to) json_response(['ok' => true, 'same' => true, 'message' => 'Nothing was changed.']);
            $who = ''; try { $who = $me > 0 && function_exists('employee_names_by_id') ? (string)(employee_names_by_id($pdo)[$me] ?? '') : ''; } catch (Throwable $e) { } if ($who === '') $who = (string)($auth['username'] ?? 'Someone'); $now = date('Y-m-d H:i:s'); $why = wmo_clip($in['why'] ?? '', 160);
            $ed = json_decode((string)($r['edits_json'] ?? ''), true) ?: []; $ed[] = ['at' => $now, 'by' => $who, 'emp' => $me, 'from' => mb_substr($from, 0, 400), 'to' => mb_substr($to, 0, 400), 'why' => $why]; $ed = array_slice($ed, -15);
            $pdo->prepare("UPDATE wmo_order SET lines_json = ?, ml = ?, edits_json = ? WHERE id = ?")->execute([json_encode($L, JSON_UNESCAPED_UNICODE), $ml, json_encode($ed, JSON_UNESCAPED_UNICODE), (int)$r['id']]);
            $r['lines_json'] = json_encode($L, JSON_UNESCAPED_UNICODE); $r['ml'] = $ml; $notes = [];
            if ((string)$r['status'] === 'confirmed') {
                try {   // the order's row on the Orders pages: pieces, ML, colours, chain / other parts (commission is worked out from these). Payment, tags, status and the date are NOT touched.
                    $li = wmo_line_items($L); $mlt = order_ml_total($li); $dti = order_dti($li) ?: 0; $col = order_product_colors($li);
                    $pdo->prepare("UPDATE shop_orders SET items = ?, ml_total = ?, ml10 = ?, dti = ?, colors = ?, xparts = ?, synced_at = NOW() WHERE shopify_id = ? AND store_key = ?")
                        ->execute([count($li), (int)$mlt['ml'], (int)$mlt['ml10'], $dti ? json_encode($dti, JSON_UNESCAPED_UNICODE) : '', json_encode(['dg' => (int)$col['dg'], 'lg' => (int)$col['lg'], 'wh' => (int)$col['wh'], 'other' => (int)$col['other']]), json_encode($mlt['parts'] ?: (object)[], JSON_UNESCAPED_UNICODE), wmo_sid((int)$r['id']), wmo_store_key()]);
                } catch (Throwable $e) { error_log('wmo.update orders row: ' . $e->getMessage()); $notes[] = 'The Orders page could not be refreshed: ' . mb_substr($e->getMessage(), 0, 100); }
                try { $pdo->prepare("UPDATE wch_cart SET lines_json = ?, ml = ?, updated_at = ? WHERE order_name = ? AND (inv_id IS NULL OR inv_id = 0)")->execute([json_encode(array_map(fn($l) => ['vid' => (int)$l['vid'], 'qty' => (int)$l['qty']], $L)), $ml, $now, (string)$r['order_no']]); } catch (Throwable $e) { }
                try { $iq = $pdo->prepare("SELECT inv_no FROM wch_inv WHERE order_name = ? ORDER BY id DESC LIMIT 1"); $iq->execute([(string)$r['order_no']]); $ino = (string)$iq->fetchColumn(); if ($ino !== '') $notes[] = 'GST invoice ' . $ino . ' was made BEFORE this change and still lists the old perfumes (the total is the same). Tell Accounts if a corrected invoice is needed.'; } catch (Throwable $e) { }
                if (trim((string)($r['sr_order_id'] ?? '')) !== '') { $cu = json_decode((string)($r['cust_json'] ?? ''), true) ?: []; foreach (['name', 'addr1', 'addr2', 'landmark', 'city', 'pin', 'state', 'email', 'phone'] as $k0) if (!isset($cu[$k0])) $cu[$k0] = ''; $notes[] = wmo_sr_update($pdo, $r, $cu); }
            }
            if (function_exists('wa_event')) { try { wa_event($pdo, (string)$r['phone'], '✏️ Manual order ' . $r['order_no'] . ' changed by ' . $who . ' — was: ' . mb_substr($from, 0, 110) . ' → now: ' . mb_substr($to, 0, 110)); } catch (Throwable $e) { } }
            if (function_exists('bd_log')) { try { bd_log('order', (string)$r['order_no'], 'perfumes changed: ' . mb_substr($from, 0, 170) . ' -> ' . mb_substr($to, 0, 170), $who); } catch (Throwable $e) { } }
            json_response(['ok' => true, 'order_no' => (string)$r['order_no'], 'ml' => $ml, 'from' => $from, 'to' => $to, 'notes' => array_values(array_filter($notes)), 'message' => $r['order_no'] . ' updated.']);
        }
        case 'wmo.rx_edit': {   // ✏️ / 🧴 RTO resend & Exchange → Report: change the customer, the address, the reason and the perfumes of one order (until the parcel gets a tracking ID). Payment stays as it is.
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $q = $pdo->prepare("SELECT * FROM wmo_order WHERE id = ?"); $q->execute([(int)($in['id'] ?? 0)]); $r = $q->fetch(); if (!$r || !wmo_is_rx($r['otype'] ?? '')) json_response(['error' => 'RTO resend / Exchange order not found.'], 404);
            if (!wmo_rx_ok($pdo, $auth)) json_response(['error' => 'Only the people Admin allowed can change RTO resend and Exchange orders.'], 403);
            $lk = wmo_edit_lock($pdo, $r); if ($lk !== '') json_response(['error' => $lk, 'code' => 'locked'], 422);
            $old = json_decode((string)$r['lines_json'], true) ?: []; $cu0 = json_decode((string)($r['cust_json'] ?? ''), true) ?: []; $ad0 = json_decode((string)($r['addr_json'] ?? ''), true) ?: [];
            $cust = $cu0 ?: $ad0; foreach (['name', 'phone', 'phone2', 'addr1', 'addr2', 'landmark', 'pin', 'city', 'state', 'email'] as $k0) if (!isset($cust[$k0])) $cust[$k0] = '';
            $what = [];
            if (isset($in['cust']) && is_array($in['cust'])) {
                $c = $in['cust']; $n = [
                    'name' => wmo_clip($c['name'] ?? '', 80), 'phone' => wmo_phone10($c['phone'] ?? ''), 'addr1' => wmo_clip($c['addr1'] ?? '', 140), 'landmark' => wmo_clip($c['landmark'] ?? '', 100),
                    'pin' => preg_replace('/\D+/', '', (string)($c['pin'] ?? '')), 'city' => wmo_clip($c['city'] ?? '', 60), 'state' => wmo_clip($c['state'] ?? '', 60)];
                if (mb_strlen($n['name']) < 2) json_response(['error' => "Type the customer's full name."], 422);
                if (!preg_match('/^[6-9]\d{9}$/', $n['phone'])) json_response(['error' => "Type the customer's 10-digit mobile number."], 422);
                if (mb_strlen($n['addr1']) < 5) json_response(['error' => 'Type the house / flat and street.'], 422);
                if (!preg_match('/^[1-9]\d{5}$/', $n['pin'])) json_response(['error' => 'Type the 6-digit pincode.'], 422);
                if ($n['city'] === '' || $n['state'] === '') json_response(['error' => 'Type the city and the state.'], 422);
                foreach ($n as $k0 => $v0) if ((string)$cust[$k0] !== $v0) { $what[] = $k0 === 'addr1' ? 'address' : $k0; $cust[$k0] = $v0; }
            }
            $reason = (string)($r['rx_reason'] ?? '');
            if (isset($in['reason'])) { $nr = wmo_clip($in['reason'], 190); if ($nr === '') json_response(['error' => 'Choose or type why (the reason).'], 422); if ($nr !== $reason) { $what[] = 'reason'; $reason = $nr; } }
            $L = $old; $ml = (int)$r['ml'];
            if (isset($in['lines']) || isset($in['chains']) || isset($in['singles'])) {
                $keepS = []; foreach ($old as $l) if (!empty($l['single'])) $keepS[(int)$l['vid']] = (int)($l['unit_p'] ?? 0) / 100;
                $sg = array_map(fn($x) => is_array($x) ? $x + ['price' => $keepS[(int)($x['vid'] ?? 0)] ?? 0] : $x, (array)($in['singles'] ?? []));
                [$L, $ml, $er] = wmo_lines($pdo, (int)$r['total_p'], (array)($in['lines'] ?? []), (array)($in['chains'] ?? []), $sg, array_map(fn($l) => (int)$l['vid'], $old), true);
                if ($er !== '') json_response(['error' => $er === 'Pick at least one product.' ? 'Keep at least one perfume. To cancel the whole order, use 🗑 Delete.' : $er], 422);
            }
            $from = wmo_lines_text($old); $to = wmo_lines_text($L); if ($from !== $to) $what[] = 'perfumes';
            if (!$what) json_response(['ok' => true, 'same' => true, 'message' => 'Nothing was changed.']);
            $who = wmo_who($pdo, $auth); $now = date('Y-m-d H:i:s'); $why = wmo_clip($in['why'] ?? '', 160);
            $ed = json_decode((string)($r['edits_json'] ?? ''), true) ?: []; $ed[] = ['at' => $now, 'by' => $who, 'emp' => $me, 'what' => implode(', ', array_unique($what)), 'from' => $from !== $to ? mb_substr($from, 0, 400) : '', 'to' => $from !== $to ? mb_substr($to, 0, 400) : '', 'why' => $why]; $ed = array_slice($ed, -15);
            $adNew = $ad0 ? json_encode(array_merge($ad0, array_intersect_key($cust, $ad0 + ['name' => 1])), JSON_UNESCAPED_UNICODE) : ($r['addr_json'] ?? null);
            $pdo->prepare("UPDATE wmo_order SET lines_json = ?, ml = ?, rx_reason = ?, cust_json = ?, addr_json = ?, edits_json = ? WHERE id = ?")->execute([json_encode($L, JSON_UNESCAPED_UNICODE), $ml, $reason, $cu0 || (string)$r['status'] === 'confirmed' ? json_encode($cust, JSON_UNESCAPED_UNICODE) : ($r['cust_json'] ?? null), $adNew, json_encode($ed, JSON_UNESCAPED_UNICODE), (int)$r['id']]);
            $r['lines_json'] = json_encode($L, JSON_UNESCAPED_UNICODE); $r['ml'] = $ml; $notes = [];
            if ((string)$r['status'] === 'confirmed') {
                try { $li = wmo_line_items($L); $mlt = order_ml_total($li); $dti = order_dti($li) ?: 0; $col = order_product_colors($li);
                    $pdo->prepare("UPDATE shop_orders SET customer = ?, items = ?, ml_total = ?, ml10 = ?, dti = ?, colors = ?, xparts = ?, synced_at = NOW() WHERE shopify_id = ? AND store_key = ?")
                        ->execute([mb_substr($cust['name'], 0, 120), count($li), (int)$mlt['ml'], (int)$mlt['ml10'], $dti ? json_encode($dti, JSON_UNESCAPED_UNICODE) : '', json_encode(['dg' => (int)$col['dg'], 'lg' => (int)$col['lg'], 'wh' => (int)$col['wh'], 'other' => (int)$col['other']]), json_encode($mlt['parts'] ?: (object)[], JSON_UNESCAPED_UNICODE), wmo_sid((int)$r['id']), wmo_store_key()]);
                } catch (Throwable $e) { error_log('wmo.rx_edit orders row: ' . $e->getMessage()); }
                try { $pdo->prepare("UPDATE dp_dsp_parcels SET customer = ?, phone = ? WHERE order_name IN (?, ?) AND status = 'placed'")->execute([mb_substr($cust['name'], 0, 120), $cust['phone'], (string)$r['order_no'], '#' . $r['order_no']]); } catch (Throwable $e) { }
                if (trim((string)($r['sr_order_id'] ?? '')) !== '') $notes[] = wmo_sr_update($pdo, $r, $cust);
            }
            $txt = '✏️ ' . ($r['otype'] === 'rto' ? 'RTO resend ' : 'Exchange ') . $r['order_no'] . ' changed by ' . $who . ' (' . implode(', ', array_unique($what)) . ')' . ($from !== $to ? ' — was: ' . mb_substr($from, 0, 110) . ' → now: ' . mb_substr($to, 0, 110) : '');
            if (function_exists('wa_event')) { try { wa_event($pdo, (string)$r['phone'], $txt); } catch (Throwable $e) { } }
            if (function_exists('bd_log')) { try { bd_log('order', (string)$r['order_no'], 'RTO/Exchange changed: ' . implode(', ', array_unique($what)) . ($from !== $to ? ' — ' . mb_substr($from, 0, 150) . ' -> ' . mb_substr($to, 0, 150) : ''), $who); } catch (Throwable $e) { } }
            json_response(['ok' => true, 'order_no' => (string)$r['order_no'], 'changed' => array_values(array_unique($what)), 'notes' => array_values(array_filter($notes)), 'message' => $r['order_no'] . ' updated.']);
        }
        case 'wmo.rx_delete': {   // 🗑 RTO resend & Exchange → Report: cancel the whole order (until the parcel gets a tracking ID). It leaves Dispatch, Shiprocket, the SKU sheet and My Day; the Report keeps it as "Deleted".
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $q = $pdo->prepare("SELECT * FROM wmo_order WHERE id = ?"); $q->execute([(int)($in['id'] ?? 0)]); $r = $q->fetch(); if (!$r || !wmo_is_rx($r['otype'] ?? '')) json_response(['error' => 'RTO resend / Exchange order not found.'], 404);
            if (!wmo_rx_ok($pdo, $auth)) json_response(['error' => 'Only the people Admin allowed can delete RTO resend and Exchange orders.'], 403);
            if ((string)$r['status'] === 'cancelled') json_response(['error' => 'This order is already deleted.'], 422);
            $lk = wmo_edit_lock($pdo, $r); if ($lk !== '') json_response(['error' => str_replace('the perfumes cannot be changed here', 'it cannot be deleted here', $lk), 'code' => 'locked'], 422);
            $why = wmo_clip($in['why'] ?? '', 160); if ($why === '') json_response(['error' => 'Choose why the order is deleted.'], 422);
            $who = wmo_who($pdo, $auth); $now = date('Y-m-d H:i:s'); $sid = (string)wmo_sid((int)$r['id']);
            $ed = json_decode((string)($r['edits_json'] ?? ''), true) ?: []; $ed[] = ['at' => $now, 'by' => $who, 'emp' => $me, 'what' => 'deleted', 'from' => '', 'to' => '', 'why' => $why]; $ed = array_slice($ed, -15);
            $pdo->prepare("UPDATE wmo_order SET status = 'cancelled', cancelled_at = ?, edits_json = ? WHERE id = ?")->execute([$now, json_encode($ed, JSON_UNESCAPED_UNICODE), (int)$r['id']]);
            try { if (function_exists('ensure_order_cancels_table') && ensure_order_cancels_table($pdo)) { $sq = $pdo->prepare("SELECT store_key FROM shop_orders WHERE shopify_id = ?"); $sq->execute([$sid]); $sk = (string)$sq->fetchColumn(); if ($sk === '') $sk = wmo_store_key();
                $pdo->prepare("INSERT INTO order_cancels (source, order_id, order_name, cancelled_by) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE order_name = VALUES(order_name), cancelled_by = VALUES(cancelled_by), cancelled_at = CURRENT_TIMESTAMP")->execute([$sk, $sid, (string)$r['order_no'], $who]); } } catch (Throwable $e) { error_log('wmo.rx_delete cancels: ' . $e->getMessage()); }
            try { $pdo->prepare("UPDATE dp_dsp_parcels SET status = 'cancelled' WHERE order_name IN (?, ?) AND status = 'placed' AND (tracking_no IS NULL OR tracking_no = '')")->execute([(string)$r['order_no'], '#' . $r['order_no']]); } catch (Throwable $e) { }
            $notes = array_values(array_filter([wmo_sr_cancel($pdo, $r)]));
            if (function_exists('wa_event')) { try { wa_event($pdo, (string)$r['phone'], '🗑 ' . ($r['otype'] === 'rto' ? 'RTO resend ' : 'Exchange ') . $r['order_no'] . ' deleted by ' . $who . ' — ' . $why); } catch (Throwable $e) { } }
            if (function_exists('bd_log')) { try { bd_log('order', (string)$r['order_no'], 'RTO/Exchange deleted: ' . $why, $who); } catch (Throwable $e) { } }
            json_response(['ok' => true, 'order_no' => (string)$r['order_no'], 'notes' => $notes, 'message' => $r['order_no'] . ' deleted.']);
        }
        case 'wmo.cancel': {
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405); $r = $mine(); if ($r['status'] === 'confirmed') json_response(['error' => 'The customer already confirmed this order. Cancel it like any other order.'], 422);
            $pdo->prepare("UPDATE wmo_order SET status = 'cancelled', cancelled_at = ? WHERE id = ?")->execute([date('Y-m-d H:i:s'), (int)$r['id']]); json_response(['ok' => true]);
        }
        default: json_response(['error' => 'Unknown manual-order action.'], 404);
    }
}
