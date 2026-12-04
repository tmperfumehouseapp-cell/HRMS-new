<?php
/* ↩ RTO RE-SHIP (owner, 3 Dec): the RTO team finds a returned order (WM-… made in the HRMS, or TM… of the website) by its number or the customer's mobile,
 * fixes the perfumes and the address, types the COD amount and presses Re-ship.
 *
 * ONE RULE: the new order is ALWAYS created by the WEBSITE (POST /api/v1/orders with "rto"). The website sends it to Shiprocket with "RTO RE-SHIP of …".
 * This file NEVER sends anything to n8n / Dispatch / Shiprocket itself, so two parcels can never go out. The website also refuses a second re-ship of the same order.
 *
 * Own table: rto_reship (which returned order became which TM order, who did it, when, what was sent). Nothing else in the HRMS is changed.
 * Who: Admin, HR and every role ticked "RTO re-ship" on the Roles page.
 * Actions: rto.list GET · rto.find GET {q} · rto.products GET {q} · rto.preview POST · rto.reship POST          PHP 7.4 safe. */
if (!isset($pdo) || !function_exists('json_response')) { return; }
$__rto = (string)($action ?? ($_GET['action'] ?? ''));
if (strpos($__rto, 'rto.') !== 0) { return; }
if (!function_exists('tms_cfg') && is_file(__DIR__ . '/store_orders.php')) { require_once __DIR__ . '/store_orders.php'; }
if (!function_exists('wso_post') && is_file(__DIR__ . '/wso.php')) { require_once __DIR__ . '/wso.php'; }
if (!function_exists('wmo_tables') && is_file(__DIR__ . '/wmo.php')) { require_once __DIR__ . '/wmo.php'; }

if (!function_exists('rto_table')) {
    function rto_table(PDO $pdo): bool
    {
        static $ok = null; if ($ok !== null) return $ok;
        try { $pdo->exec("CREATE TABLE IF NOT EXISTS rto_reship (id INT AUTO_INCREMENT PRIMARY KEY, old_order VARCHAR(40) NOT NULL, new_number VARCHAR(30) NOT NULL DEFAULT '', ref VARCHAR(60) NOT NULL, cod DECIMAL(12,2) NOT NULL DEFAULT 0,
            customer VARCHAR(80) NOT NULL DEFAULT '', phone VARCHAR(12) NOT NULL DEFAULT '', body_json MEDIUMTEXT NULL, by_emp INT NOT NULL DEFAULT 0, by_name VARCHAR(80) NOT NULL DEFAULT '', created_at DATETIME NOT NULL,
            UNIQUE KEY uq_rto_ref (ref), KEY k_rto_old (old_order), KEY k_rto_at (created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); return $ok = true; }
        catch (Throwable $e) { error_log('rto_table: ' . $e->getMessage()); return $ok = false; }
    }
    /** "wm/302", "#WM-00302", "tm10174" → ['wm', 'WM-00302'] / ['tm', 'TM10174'] / ['phone', '9876543210'] / ['', ''] */
    function rto_kind(string $q): array
    {
        $q = strtoupper(trim(ltrim(trim($q), '#')));
        if (preg_match('/^WM[\s\/\-_]*0*(\d{1,7})$/', $q, $m)) return ['wm', 'WM-' . str_pad($m[1], 5, '0', STR_PAD_LEFT)];
        if (preg_match('/^TM[\s\/\-_]*(\d{3,9})$/', $q, $m)) return ['tm', 'TM' . $m[1]];
        if (preg_match('/^(\d{3,9})$/', $q, $m)) return ['sh', $m[1]];      // an old Shopify order: 12345 or #12345
        $d = preg_replace('/\D+/', '', $q); if (strlen($d) >= 10 && strlen($d) <= 13 && !preg_match('/[A-Z]/', $q)) return ['phone', substr($d, -10)];
        return ['', ''];
    }
    /** one website order in the shape the page uses */
    function rto_from_tm(array $o): array
    {
        $cu = is_array($o['customer'] ?? null) ? $o['customer'] : []; $sh = is_array($o['shipping_address'] ?? null) ? $o['shipping_address'] : []; $items = [];
        foreach ((array)($o['items'] ?? []) as $i) { if (!empty($i['gift'])) continue; $items[] = ['title' => (string)($i['title'] ?? ''), 'size' => (string)($i['variant_title'] ?? ''), 'sku' => (string)($i['sku'] ?? ''), 'variant_id' => (int)($i['variant_id'] ?? 0), 'qty' => max(1, (int)($i['quantity'] ?? 1)), 'price' => round((float)($i['price'] ?? 0), 2)]; }
        return ['src' => 'tm', 'number' => (string)($o['number'] ?? ''), 'date' => substr((string)($o['placed_at'] ?? ''), 0, 10), 'customer' => (string)(($cu['name'] ?? '') ?: ($sh['name'] ?? '')), 'phone' => substr(preg_replace('/\D+/', '', (string)(($cu['phone'] ?? '') ?: ($sh['phone'] ?? ''))), -10),
            'addr' => ['name' => (string)($sh['name'] ?? ''), 'address1' => (string)($sh['address1'] ?? ''), 'address2' => (string)($sh['address2'] ?? ''), 'city' => (string)($sh['city'] ?? ''), 'state' => (string)($sh['state'] ?? ''), 'pincode' => (string)($sh['pincode'] ?? '')],
            'items' => $items, 'total' => round((float)($o['total'] ?? 0), 2), 'paid' => round((float)($o['amount_paid'] ?? 0), 2), 'pay' => (string)($o['payment_method'] ?? ''), 'status' => (string)($o['fulfillment_status'] ?? ''), 'awb' => (string)($o['awb'] ?? ''),
            'reshipped' => array_values(array_map('strval', (array)($o['reshipped_as'] ?? []))), 'reship_of' => (string)($o['rto_reship_of'] ?? ''), 'emp' => 0];
    }
    /** the website size of one SKU (kept 10 minutes): ['variant_id', 'title', 'size', 'price'] or null */
    function rto_sku(PDO $pdo, string $sku): ?array
    {
        $sku = trim($sku); if ($sku === '') return null;
        $run = function () use ($pdo, $sku) { [$d, $e] = tms_get($pdo, '/products', ['sku' => $sku, 'limit' => 5]); if ($e !== '') return ['error' => $e];
            foreach ((array)($d['items'] ?? []) as $p) foreach ((array)($p['variants'] ?? []) as $v) if (strcasecmp(trim((string)($v['sku'] ?? '')), $sku) === 0) return ['variant_id' => (int)$v['id'], 'title' => (string)($p['title'] ?? ''), 'size' => (string)(($v['option1'] ?? '') ?: ($v['title'] ?? '')), 'price' => round((float)($v['price'] ?? 0), 2)];
            return ['none' => 1]; };
        $r = function_exists('hrms_memo') ? hrms_memo('rto_sku:' . strtolower($sku), 600, $run) : $run();
        if (!empty($r['error']) && function_exists('hrms_memo_drop')) hrms_memo_drop('rto_sku:' . strtolower($sku));
        return !empty($r['variant_id']) ? $r : null;
    }
    /** catalogue search that forgives spelling: the words as typed, then without spaces ("Herring bone" = "Herringbone"), then the longest word. Products [{title, variants[]}] (kept 2 minutes) */
    function rto_search(PDO $pdo, string $q): array
    {
        $q = trim(preg_replace('/\s+/u', ' ', $q)); $try = [$q]; $nos = str_replace(' ', '', $q); if ($nos !== $q) $try[] = $nos;
        $w = preg_split('/\s+/u', $q) ?: []; usort($w, fn($x, $y) => mb_strlen($y) <=> mb_strlen($x)); if (!empty($w[0]) && mb_strlen($w[0]) >= 4 && $w[0] !== $q) $try[] = $w[0];
        foreach (array_unique($try) as $t) { if (mb_strlen($t) < 2) continue;
            $run = function () use ($pdo, $t) { [$d, $e] = tms_get($pdo, '/products', ['q' => $t, 'status' => 'active', 'limit' => 25]); return $e !== '' ? ['error' => $e] : (array)$d; };
            $d = function_exists('hrms_memo') ? hrms_memo('wso_p:' . strtolower($t), 120, $run) : $run();
            if (!empty($d['error'])) { if (function_exists('hrms_memo_drop')) hrms_memo_drop('wso_p:' . strtolower($t)); return ['error' => (string)$d['error'], 'items' => []]; }
            if (!empty($d['items'])) return ['items' => (array)$d['items']]; }
        return ['items' => []];
    }
    /** an old line without a matching SKU: find the catalogue product by its NAME and the variant by its size (50 ml …). null = no safe match */
    function rto_by_name(PDO $pdo, string $title, string $vt): ?array
    {
        $clean = trim(preg_replace('/\s*[|｜].*$/u', '', $title)); $clean = trim(preg_replace('/\s*[-–]\s*(DG|LG|WH)?\s*Inspired.*$/iu', '', $clean)); $clean = trim(preg_replace('/\s*\b(perfume|inspired)\b.*$/iu', '', $clean)); if (mb_strlen($clean) < 3) return null;
        $norm = fn($x) => preg_replace('/[^a-z0-9]/', '', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', (string)$x) ?: (string)$x)); $nc = $norm($clean); if ($nc === '') return null;
        $r = rto_search($pdo, $clean); $hit = null;
        foreach ((array)$r['items'] as $p) { $np = $norm(preg_replace('/\s*[|｜].*$/u', '', (string)($p['title'] ?? ''))); $np = $norm(preg_replace('/\s*[-–]\s*(DG|LG|WH)?\s*Inspired.*$/iu', '', preg_replace('/\s*[|｜].*$/u', '', (string)($p['title'] ?? '')))); if ($np === $nc || ($np !== '' && (strpos($np, $nc) === 0 || strpos($nc, $np) === 0))) { $hit = $p; break; } }
        if (!$hit) return null; $vs = array_values(array_filter((array)($hit['variants'] ?? []), fn($v) => (float)($v['price'] ?? 0) > 0)); if (!$vs) return null;
        $ml = preg_match('/(\d{1,4})\s*ml/i', $vt . ' ' . $title, $m) ? $m[1] : '';
        if ($ml !== '') { foreach ($vs as $v) if (preg_match('/^' . $ml . '\s*ml/i', trim((string)(($v['option1'] ?? '') ?: ($v['title'] ?? ''))))) return ['variant_id' => (int)$v['id'], 'title' => (string)$hit['title'], 'size' => (string)(($v['option1'] ?? '') ?: ($v['title'] ?? '')), 'price' => round((float)$v['price'], 2)]; return null; }
        if (count($vs) === 1) return ['variant_id' => (int)$vs[0]['id'], 'title' => (string)$hit['title'], 'size' => (string)(($vs[0]['option1'] ?? '') ?: ($vs[0]['title'] ?? '')), 'price' => round((float)$vs[0]['price'], 2)];
        return null;
    }
    /** one HRMS manual order (wmo_order row) in the shape the page uses; each line is matched to the website's size by its SKU (no match = the team picks the perfume again) */
    function rto_from_wm(PDO $pdo, array $r, bool $full): array
    {
        $L = json_decode((string)($r['lines_json'] ?? ''), true) ?: []; $cu = json_decode((string)($r['cust_json'] ?? ''), true) ?: []; $ad = json_decode((string)($r['addr_json'] ?? ''), true) ?: []; $items = [];
        foreach ($L as $l) { $sku = (string)($l['sku'] ?? ''); $qty = max(1, (int)($l['qty'] ?? 1)); $m = $full ? (rto_sku($pdo, $sku) ?: rto_by_name($pdo, (string)($l['title'] ?? ($l['short'] ?? '')), (string)($l['label'] ?? ''))) : null;
            $items[] = ['title' => (string)($l['title'] ?? ($l['short'] ?? '')), 'size' => (string)($l['label'] ?? ''), 'sku' => $sku, 'variant_id' => $m ? (int)$m['variant_id'] : 0, 'qty' => $qty, 'price' => $m ? (float)$m['price'] : round(((int)($l['total_p'] ?? 0)) / 100 / $qty, 2), 'web_title' => $m ? (string)$m['title'] : '', 'web_size' => $m ? (string)$m['size'] : '']; }
        $a1 = trim((string)($cu['addr1'] ?? ($ad['addr1'] ?? ''))); $a2 = trim(implode(', ', array_filter([trim((string)($cu['addr2'] ?? '')), trim((string)($cu['landmark'] ?? ($ad['landmark'] ?? '')))])));
        $st = (string)$r['status']; $ship = '';
        try { $q = $pdo->prepare("SELECT status FROM dp_dsp_parcels WHERE order_name IN (?, ?) ORDER BY id DESC LIMIT 1"); $q->execute([(string)$r['order_no'], '#' . $r['order_no']]); $ship = (string)($q->fetchColumn() ?: ''); } catch (Throwable $e) { }
        return ['src' => 'wm', 'number' => (string)$r['order_no'], 'date' => substr((string)($r['confirmed_at'] ?: $r['created_at']), 0, 10), 'customer' => (string)($cu['name'] ?? ($ad['name'] ?? '')), 'phone' => substr(preg_replace('/\D+/', '', (string)($cu['phone'] ?? $r['phone'])), -10),
            'addr' => ['name' => (string)($cu['name'] ?? ($ad['name'] ?? '')), 'address1' => $a1, 'address2' => $a2, 'city' => (string)($cu['city'] ?? ($ad['city'] ?? '')), 'state' => (string)($cu['state'] ?? ($ad['state'] ?? '')), 'pincode' => (string)($cu['pin'] ?? ($ad['pin'] ?? ''))],
            'items' => $items, 'total' => ((int)$r['total_p']) / 100, 'paid' => ((int)$r['paid_p']) / 100, 'pay' => (string)$r['pay'], 'status' => $ship !== '' ? $ship : $st, 'awb' => (string)($r['trk_no'] ?? ''), 'reshipped' => [], 'reship_of' => '', 'emp' => (int)($r['assign_emp'] ?: $r['emp_id'])];
    }
    /** one OLD Shopify order (before the website of 28 Nov), read live from Shopify by its number. [order shape, error] */
    function rto_from_shopify(PDO $pdo, string $digits): array
    {
        if (!function_exists('shopify_stores') || !function_exists('shopify_get_token')) return [null, 'Shopify is not connected in the HRMS.'];
        $stores = shopify_stores(); $key = isset($stores['tmperfumehouse']) ? 'tmperfumehouse' : (string)array_key_first($stores); if ($key === '') return [null, 'Shopify is not connected in the HRMS.'];
        $tok = shopify_get_token($key, $stores[$key]); if (is_array($tok)) return [null, (string)($tok['error'] ?? 'Shopify did not give access.')];
        $ch = curl_init('https://' . $stores[$key]['domain'] . '/admin/api/2024-10/orders.json?' . http_build_query(['name' => '#' . $digits, 'status' => 'any', 'limit' => 5, 'fields' => 'id,name,created_at,total_price,financial_status,fulfillment_status,customer,line_items,phone,shipping_address,billing_address,cancelled_at']));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_HTTPHEADER => ['X-Shopify-Access-Token: ' . $tok]]);
        $out = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        $j = json_decode((string)$out, true); if ($code !== 200 || !is_array($j)) return [null, 'Shopify did not answer (HTTP ' . $code . '). Try again in a moment.'];
        $o = null; foreach ((array)($j['orders'] ?? []) as $x) if (ltrim((string)($x['name'] ?? ''), '#') === $digits) { $o = $x; break; }
        if (!$o) return [null, 'Shopify has no order #' . $digits . '.'];
        $sh = (array)(($o['shipping_address'] ?? null) ?: ($o['billing_address'] ?? [])); $cu = (array)($o['customer'] ?? []); $items = [];
        foreach ((array)($o['line_items'] ?? []) as $l) { $q = max(1, (int)($l['quantity'] ?? 1)); if ((float)($l['price'] ?? 0) <= 0 && (int)($l['quantity'] ?? 0) < 1) continue; $sku = (string)($l['sku'] ?? ''); $m = rto_sku($pdo, $sku) ?: rto_by_name($pdo, (string)($l['title'] ?? ''), (string)($l['variant_title'] ?? ''));
            $items[] = ['title' => (string)($l['title'] ?? ''), 'size' => (string)($l['variant_title'] ?? ''), 'sku' => $sku, 'variant_id' => $m ? (int)$m['variant_id'] : 0, 'qty' => $q, 'price' => $m ? (float)$m['price'] : round((float)($l['price'] ?? 0), 2), 'web_title' => $m ? (string)$m['title'] : '', 'web_size' => $m ? (string)$m['size'] : '']; }
        $nm = trim((string)($sh['name'] ?? '')) !== '' ? (string)$sh['name'] : trim((string)($cu['first_name'] ?? '') . ' ' . (string)($cu['last_name'] ?? ''));
        $ph = substr(preg_replace('/\D+/', '', (string)(($sh['phone'] ?? '') ?: (($o['phone'] ?? '') ?: ($cu['phone'] ?? '')))), -10); $st = '';
        try { $q = $pdo->prepare("SELECT status FROM dp_dsp_parcels WHERE order_name IN (?, ?) ORDER BY id DESC LIMIT 1"); $q->execute(['#' . $digits, $digits]); $st = (string)($q->fetchColumn() ?: ''); } catch (Throwable $e) { }
        $tot = round((float)($o['total_price'] ?? 0), 2); $paidOk = strtolower((string)($o['financial_status'] ?? '')) === 'paid';
        return [['src' => 'sh', 'number' => '#' . $digits, 'date' => substr((string)($o['created_at'] ?? ''), 0, 10), 'customer' => $nm, 'phone' => $ph,
            'addr' => ['name' => $nm, 'address1' => (string)($sh['address1'] ?? ''), 'address2' => (string)($sh['address2'] ?? ''), 'city' => (string)($sh['city'] ?? ''), 'state' => (string)($sh['province'] ?? ''), 'pincode' => (string)($sh['zip'] ?? '')],
            'items' => $items, 'total' => $tot, 'paid' => $paidOk ? $tot : 0, 'pay' => (string)($o['financial_status'] ?? ''), 'status' => $st !== '' ? $st : (string)($o['fulfillment_status'] ?? ''), 'awb' => '', 'reshipped' => [], 'reship_of' => '', 'emp' => 0], ''];
    }
    /** the TM orders that already re-ship this order: our own table first, then the website (which also knows the re-ships made in its admin) */
    function rto_done(PDO $pdo, string $no, bool $askSite): array
    {
        $out = []; try { $q = $pdo->prepare("SELECT new_number FROM rto_reship WHERE old_order = ? AND new_number <> ''"); $q->execute([$no]); $out = array_map('strval', $q->fetchAll(PDO::FETCH_COLUMN)); } catch (Throwable $e) { }
        foreach ($out as $k => $n) { if (stripos($n, 'LINK-') !== 0) continue;      // an unpaid prepaid re-ship whose link expired or was cancelled does not block a new one (website rule)
            [$d, $e] = tms_get($pdo, '/orders/' . rawurlencode($n) . '/payment-link'); if ($e === '' && in_array((string)($d['state'] ?? ''), ['expired', 'cancelled'], true) && (string)($d['payment_status'] ?? '') !== 'paid') unset($out[$k]); }
        if (!$out && $askSite) { [$d, $e] = tms_get($pdo, '/orders', ['rto_of' => $no, 'limit' => 5]); if ($e === '') foreach ((array)($d['items'] ?? []) as $o) $out[] = (string)($o['number'] ?? ''); }
        return array_values(array_unique(array_filter($out)));
    }
    /** the salespeople the website knows (kept 10 minutes) */
    function rto_people(PDO $pdo): array
    {
        $run = function () use ($pdo) { [$d, $e] = tms_get($pdo, '/salespeople'); return $e !== '' ? [] : array_column((array)($d['items'] ?? []), 'name'); };
        $list = function_exists('hrms_memo') ? hrms_memo('wso_sp', 600, $run) : $run(); if (!$list && function_exists('hrms_memo_drop')) hrms_memo_drop('wso_sp');
        return array_values(array_filter(array_map('strval', (array)$list), fn($x) => trim($x) !== ''));
    }
    /** the salesperson's name as the website knows it ('' = none) */
    function rto_sp(PDO $pdo, int $emp): string
    {
        if ($emp < 1) return ''; $nm = ''; try { $q = $pdo->prepare("SELECT name FROM employees WHERE employee_id = ?"); $q->execute([$emp]); $nm = trim((string)$q->fetchColumn()); } catch (Throwable $e) { }
        if ($nm === '') return '';
        $run = function () use ($pdo) { [$d, $e] = tms_get($pdo, '/salespeople'); return $e !== '' ? [] : array_column((array)($d['items'] ?? []), 'name'); };
        $list = function_exists('hrms_memo') ? hrms_memo('wso_sp', 600, $run) : $run();
        foreach ((array)$list as $x) if (strcasecmp(trim((string)$x), $nm) === 0) return (string)$x;
        return '';
    }
    /** the website's refusal in plain words (a custom line it does not accept yet) */
    function rto_site_err(string $e): string
    {
        if (stripos($e, 'catalogue') !== false || stripos($e, 'catalog') !== false) return 'The website does not accept an old product that is not in its catalogue yet. Remove the amber line (or search the same perfume in the box) and try again. Nothing was created.';
        return $e;
    }
    /** what the page sent → the website's order body. [body, error] */
    function rto_body(PDO $pdo, array $in): array
    {
        [$kind, $no] = rto_kind((string)($in['order'] ?? '')); if ($kind !== 'wm' && $kind !== 'tm' && $kind !== 'sh') return [null, 'The returned order number is missing.']; if ($kind === 'sh') $no = '#' . $no;
        $items = []; foreach (array_slice((array)($in['items'] ?? []), 0, 50) as $l) { $v = (int)($l['variant_id'] ?? 0); $q = (int)($l['qty'] ?? 0); if ($q < 1 || $q > 99) return [null, 'A quantity must be 1 to 99.'];
            if ($v < 1) { $t = mb_substr(trim(preg_replace('/\s+/u', ' ', (string)($l['title'] ?? ''))), 0, 300); if ($t === '') return [null, 'A line has no name: remove it.']; $items[] = ['title' => $t, 'variant_title' => mb_substr(trim((string)($l['size'] ?? '')), 0, 100), 'quantity' => $q, 'price' => max(0, round((float)($l['price'] ?? 0), 2))]; continue; }      // an OLD product the catalogue does not have: it goes by its NAME and its old price (the website must accept custom lines with "rto")
            $items[] = ['variant_id' => $v, 'quantity' => $q]; }
        if (!$items) return [null, 'Add at least one perfume.'];
        $a = (array)($in['addr'] ?? []); $c = fn($k, $n) => mb_substr(trim(preg_replace('/\s+/u', ' ', (string)($a[$k] ?? ''))), 0, $n);
        $name = $c('name', 80); $a1 = $c('address1', 200); $a2 = $c('address2', 200); $city = $c('city', 60); $state = $c('state', 60); $pin = preg_replace('/\D+/', '', (string)($a['pincode'] ?? '')); $phone = substr(preg_replace('/\D+/', '', (string)($in['phone'] ?? '')), -10);
        if ($name === '') return [null, 'Write the customer name.']; if (strlen($phone) !== 10) return [null, 'The mobile number must have 10 digits.'];
        if (mb_strlen($a1) < 5) return [null, 'Write the address.']; if ($city === '' || $state === '') return [null, 'Write the city and the state.']; if (strlen($pin) !== 6) return [null, 'The pincode must have 6 digits.'];
        $link = (string)($in['pay'] ?? 'cod') === 'link'; $cod = round((float)($in['cod'] ?? 0), 2); if ($cod <= 0) return [null, $link ? 'Write the amount the customer pays online (more than 0).' : 'Write the COD amount (more than 0).']; $pb = max(0, round((float)($in['paid_before'] ?? 0), 2)); $hrs = (int)($in['hours'] ?? 48); if (!in_array($hrs, [24, 48, 72, 168], true)) $hrs = 48;
        $b = ['reference' => 'RTO-' . $no, 'items' => $items, 'customer' => ['phone' => $phone, 'name' => $name], 'shipping_address' => ['name' => $name, 'phone' => $phone, 'address1' => $a1, 'address2' => $a2, 'city' => $city, 'state' => $state, 'pincode' => $pin],
            'payment' => $link ? ['method' => 'link', 'link_type' => 'full', 'link_hours' => $hrs] : ['method' => 'cod'], 'rto' => $link ? ['order' => $no, 'pay_amount' => $cod, 'paid_before' => $pb] : ['order' => $no, 'cod_amount' => $cod, 'paid_before' => $pb]];      // PREPAID = a Cashfree link made by the website; the parcel goes to Shiprocket only after the customer pays
        // the website asks for a salesperson on every team order: the one chosen on the page (must be one of the website's own list)
        $want = trim((string)($in['sp'] ?? '')); $sp = ''; foreach (rto_people($pdo) as $x) if ($want !== '' && strcasecmp(trim($x), $want) === 0) { $sp = $x; break; }
        if ($sp === '') return [null, 'Choose the salesperson.']; $b['salesperson'] = $sp;
        return [$b, ''];
    }
}

$auth = require_auth(); $role = (string)($auth['role'] ?? '');
if (!(in_array($role, ['Admin', 'HR'], true) || (function_exists('user_can') && user_can($auth, 'rto_reship')))) json_response(['error' => 'This page is for Admin, HR and the roles ticked "RTO re-ship" on the Roles page.'], 403);
if (!function_exists('tms_cfg') || !function_exists('wso_post')) json_response(['error' => 'The website connection is not installed.'], 500);
if (tms_cfg($pdo)['key'] === '') json_response(['error' => 'The website key is not saved yet. Admin: Sales > Orders > Website orders > Connection.'], 422);
if (!rto_table($pdo)) json_response(['error' => 'Storage is not available.'], 500);
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'; $in = $isPost ? json_input() : $_GET; $me = (int)($auth['employee_id'] ?? 0);
$today = gmdate('Y-m-d', time() + 19800);

if ($__rto === 'rto.list' && (string)($in['src'] ?? '') === 'sh') {      // the OLD Shopify orders whose parcel came back (Dispatch knows the status), newest first
    $rows = []; $since = gmdate('Y-m-d', time() + 19800 - 150 * 86400); $mine = [];
    try { $q = $pdo->prepare("SELECT p.order_name, p.created_at, p.customer, p.phone, COALESCE(o.total, 0) AS total FROM dp_dsp_parcels p LEFT JOIN shop_orders o ON o.shopify_id = p.shopify_id AND o.store_key = p.store_key WHERE p.status = 'rto' AND p.order_name REGEXP '^#?[0-9]+$' AND p.created_at >= ? ORDER BY p.id DESC LIMIT 400"); $q->execute([$since . ' 00:00:00']);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $rows[] = ['src' => 'sh', 'number' => '#' . ltrim((string)$r['order_name'], '#'), 'date' => substr((string)$r['created_at'], 0, 10), 'customer' => (string)$r['customer'], 'phone' => substr(preg_replace('/\D+/', '', (string)$r['phone']), -10), 'total' => (float)$r['total'], 'status' => 'rto', 'reshipped' => []]; } catch (Throwable $e) { }
    try { $q = $pdo->query("SELECT old_order, new_number FROM rto_reship WHERE new_number <> '' AND old_order LIKE '#%'"); foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $h) $mine[(string)$h['old_order']][] = (string)$h['new_number']; } catch (Throwable $e) { }
    foreach ($rows as &$x) { if (!empty($mine[$x['number']])) $x['reshipped'] = $mine[$x['number']]; } unset($x);
    json_response(['ok' => true, 'rows' => $rows, 'history' => [], 'since' => $since, 'warn' => '']);
}
if ($__rto === 'rto.list') {      // the website's RTO orders of the last 60 days (newest first) + every re-ship made from the HRMS
    $since = gmdate('Y-m-d', time() + 19800 - 60 * 86400);
    $run = function () use ($pdo, $since) { $rows = []; for ($p = 1; $p <= 5; $p++) { [$d, $e] = tms_get($pdo, '/orders', ['fulfillment_status' => 'rto', 'placed_since' => $since, 'limit' => 100, 'page' => $p]); if ($e !== '') return ['error' => $e, 'rows' => $rows];
            foreach ((array)($d['items'] ?? []) as $o) { $x = rto_from_tm((array)$o); $rows[] = ['src' => 'tm', 'number' => $x['number'], 'date' => $x['date'], 'customer' => $x['customer'], 'phone' => $x['phone'], 'total' => $x['total'], 'status' => 'rto', 'reshipped' => $x['reshipped']]; }
            if (empty($d['has_more'])) break; }
        // + the HRMS manual orders (WM-) whose parcel came back: ONE read of the parcels marked RTO, then their orders (kept 2 minutes with the rest)
        try { if (function_exists('wmo_tables') && wmo_tables($pdo)) { $nos = []; foreach ($pdo->query("SELECT order_name FROM dp_dsp_parcels WHERE status = 'rto' AND order_name LIKE '%WM-%' ORDER BY id DESC LIMIT 400")->fetchAll(PDO::FETCH_COLUMN) as $n) $nos[ltrim((string)$n, '#')] = 1;
                if ($nos) { $nos = array_keys($nos); $q = $pdo->prepare("SELECT order_no, created_at, confirmed_at, phone, cust_json, total_p FROM wmo_order WHERE status = 'confirmed' AND created_at >= ? AND order_no IN (" . implode(',', array_fill(0, count($nos), '?')) . ") ORDER BY id DESC"); $q->execute(array_merge([$since . ' 00:00:00'], $nos));
                    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $w) { $cu = json_decode((string)($w['cust_json'] ?? ''), true) ?: []; $rows[] = ['src' => 'wm', 'number' => (string)$w['order_no'], 'date' => substr((string)($w['confirmed_at'] ?: $w['created_at']), 0, 10), 'customer' => (string)($cu['name'] ?? ''), 'phone' => (string)$w['phone'], 'total' => ((int)$w['total_p']) / 100, 'status' => 'rto', 'reshipped' => []]; } } } } catch (Throwable $e) { }
        return ['rows' => $rows]; };
    if (!empty($_GET['fresh']) && function_exists('hrms_memo_drop')) hrms_memo_drop('rto_list');
    $r = function_exists('hrms_memo') ? hrms_memo('rto_list', 120, $run) : $run(); if (!empty($r['error']) && function_exists('hrms_memo_drop')) hrms_memo_drop('rto_list');
    $rows = (array)($r['rows'] ?? []);
    $mine = []; $hist = [];
    try { $q = $pdo->prepare("SELECT old_order, new_number, cod, customer, phone, by_name, created_at, (body_json LIKE '%link_type%') AS is_link FROM rto_reship WHERE new_number <> '' AND created_at >= ? ORDER BY id DESC LIMIT 500"); $q->execute([gmdate('Y-m-d', time() + 19800 - 90 * 86400) . ' 00:00:00']);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $h) { $mine[(string)$h['old_order']][] = (string)$h['new_number']; $hist[] = ['old' => (string)$h['old_order'], 'new' => (string)$h['new_number'], 'cod' => (float)$h['cod'], 'link' => !empty($h['is_link']), 'customer' => (string)$h['customer'], 'phone' => (string)$h['phone'], 'by' => (string)$h['by_name'], 'at' => (string)$h['created_at']]; } } catch (Throwable $e) { }
    foreach ($rows as &$x) { if (!$x['reshipped'] && !empty($mine[$x['number']])) $x['reshipped'] = $mine[$x['number']]; } unset($x);
    usort($rows, fn($a, $b) => strcmp((string)$b['date'], (string)$a['date']));
    json_response(['ok' => true, 'rows' => $rows, 'history' => $hist, 'since' => $since, 'warn' => (string)($r['error'] ?? '')]);
}

if ($__rto === 'rto.find') {      // one order by its number, or every order of a mobile number
    [$kind, $key] = rto_kind((string)($in['q'] ?? '')); if ($kind === '') json_response(['error' => 'Type an order number (WM-00302 or TM10174) or a 10-digit mobile number.'], 422);
    $out = [];
    if ($kind === 'tm') { [$d, $e] = tms_get($pdo, '/orders/' . rawurlencode($key)); if ($e !== '') json_response(['error' => stripos($e, '404') !== false ? 'The website has no order ' . $key . '.' : $e], 422); $o = rto_from_tm((array)$d); if (!$o['reshipped']) $o['reshipped'] = rto_done($pdo, $o['number'], false); $out[] = $o; }
    if ($kind === 'sh') { [$o, $e] = rto_from_shopify($pdo, $key); if (!$o) json_response(['error' => $e], 422); $o['reshipped'] = rto_done($pdo, $o['number'], true); $out[] = $o; }
    if ($kind === 'wm') { if (!function_exists('wmo_tables') || !wmo_tables($pdo)) json_response(['error' => 'Manual orders are not installed.'], 500);
        $q = $pdo->prepare("SELECT * FROM wmo_order WHERE order_no = ? LIMIT 1"); $q->execute([$key]); $r = $q->fetch(PDO::FETCH_ASSOC); if (!$r) json_response(['error' => 'The HRMS has no order ' . $key . '.'], 404);
        $o = rto_from_wm($pdo, $r, true); $o['reshipped'] = rto_done($pdo, $o['number'], true); $out[] = $o; }
    if ($kind === 'phone') {
        [$d, $e] = tms_get($pdo, '/orders', ['phone' => $key, 'limit' => 20]); if ($e === '') foreach ((array)($d['items'] ?? []) as $o0) { $o = rto_from_tm((array)$o0); if (stripos($o['number'], 'LINK-') === 0) continue; if (!$o['reshipped']) $o['reshipped'] = rto_done($pdo, $o['number'], false); $out[] = $o; }
        try { if (function_exists('wmo_tables') && wmo_tables($pdo)) { $q = $pdo->prepare("SELECT * FROM wmo_order WHERE phone = ? AND status = 'confirmed' ORDER BY id DESC LIMIT 15"); $q->execute([$key]); $one = null; $rs = $q->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rs as $r) { $o = rto_from_wm($pdo, $r, count($rs) === 1 && !$out); $o['reshipped'] = rto_done($pdo, $o['number'], false); $out[] = $o; } } } catch (Throwable $e2) { }
        if (!$out) json_response(['error' => $e !== '' ? $e : 'No order found for ' . $key . '.'], 404);
        usort($out, fn($a, $b) => strcmp((string)$b['date'], (string)$a['date']));
    }
    if (count($out) === 1) { $o = &$out[0]; if ($o['src'] === 'tm' && !$o['emp']) { try { $q = $pdo->prepare("SELECT employee_id FROM manual_orders WHERE channel = 'TM Store' AND mp_no = ? LIMIT 1"); $q->execute([$o['number']]); $o['emp'] = (int)$q->fetchColumn(); } catch (Throwable $e3) { } }
        $o['sp'] = rto_sp($pdo, (int)$o['emp']); unset($o); }      // the salesperson of the returned order, when the website knows that name
    json_response(['ok' => true, 'orders' => $out, 'full' => count($out) === 1, 'people' => rto_people($pdo), 'me' => rto_sp($pdo, $me)]);
}

if ($__rto === 'rto.products') {      // the website catalogue: perfumes matching the search, each with its sizes and prices (the 10 ml of the sales team too)
    $q = mb_substr(trim((string)($in['q'] ?? '')), 0, 60); if (mb_strlen($q) < 2) json_response(['ok' => true, 'items' => []]);
    $d = rto_search($pdo, $q); if (!empty($d['error'])) json_response(['error' => (string)$d['error']], 422);
    $out = [];
    foreach ((array)($d['items'] ?? []) as $p) { $vs = []; foreach ((array)($p['variants'] ?? []) as $v) { if ((float)($v['price'] ?? 0) <= 0) continue; $vs[] = ['id' => (int)$v['id'], 'size' => (string)(($v['option1'] ?? '') ?: ($v['title'] ?? '')), 'sku' => (string)($v['sku'] ?? ''), 'price' => round((float)$v['price'], 2)]; }
        if ($vs) $out[] = ['title' => (string)($p['title'] ?? ''), 'variants' => $vs]; }
    json_response(['ok' => true, 'items' => $out]);
}

if ($__rto === 'rto.link' || $__rto === 'rto.send_link') {      // the payment link of a PREPAID re-ship made from here: its state, and sending its text into the customer's WhatsApp chat
    $n = strtoupper(trim((string)($in['number'] ?? ''))); if (!preg_match('/^(TM\d{3,9}|LINK-\d{1,9})$/', $n)) json_response(['error' => 'Order number missing.'], 422);
    $q = $pdo->prepare("SELECT phone, old_order FROM rto_reship WHERE new_number = ? LIMIT 1"); $q->execute([$n]); $row = $q->fetch(PDO::FETCH_ASSOC); if (!$row) json_response(['error' => $n . ' was not made from this page.'], 404);
    [$d, $e] = tms_get($pdo, '/orders/' . $n . '/payment-link');
    if ($e !== '') {      // the number changes from LINK-… to TM… when the customer pays: find the paid order by the returned order
        [$d2, $e2] = tms_get($pdo, '/orders', ['rto_of' => (string)$row['old_order'], 'limit' => 5]); $hit = null;
        if ($e2 === '') foreach ((array)($d2['items'] ?? []) as $o) if ((string)($o['payment_status'] ?? '') === 'paid') { $hit = $o; break; }
        if (!$hit) json_response(['error' => $e], 422); $tm = (string)($hit['number'] ?? '');
        if ($tm !== '') { try { $pdo->prepare("UPDATE rto_reship SET new_number = ? WHERE new_number = ?")->execute([$tm, $n]); } catch (Throwable $ex) { } if (function_exists('hrms_memo_drop')) hrms_memo_drop('rto_list'); }
        json_response(['ok' => true, 'link' => ['number' => $tm ?: $n, 'url' => '', 'amount' => (float)($hit['amount_paid'] ?? 0), 'state' => 'paid', 'paid' => true, 'expires_at' => '', 'text' => '']]);
    } $wa = (array)($d['whatsapp'] ?? []); $text = (string)($wa['text'] ?? '');
    $view = ['number' => $n, 'url' => (string)($d['url'] ?? ''), 'amount' => (float)($d['amount'] ?? 0), 'state' => (string)($d['state'] ?? ''), 'paid' => (string)($d['payment_status'] ?? '') === 'paid', 'expires_at' => (string)($d['expires_at'] ?? ''), 'text' => $text];
    if ($__rto === 'rto.link') json_response(['ok' => true, 'link' => $view]);
    if (!$isPost) json_response(['error' => 'Method not allowed.'], 405); if ($view['paid']) json_response(['error' => 'The customer has paid already.'], 422); if ($text === '') json_response(['error' => 'The website gave no message text. Copy the link and send it yourself.'], 422);
    if (!function_exists('wa_contact') || !function_exists('wa_send_text')) json_response(['error' => 'WhatsApp sending is not available here. Copy the message and send it yourself.'], 500);
    $c = wa_contact($pdo, (string)$row['phone']); if (!$c) json_response(['error' => 'There is no WhatsApp chat with this customer yet. Copy the message and send it yourself.'], 404);
    [$ok, $r] = wa_send_text($pdo, $c, $text, 'emp', $me); if (!$ok) json_response(['error' => (string)$r . ' Copy the message and send it yourself.'], 422);
    json_response(['ok' => true, 'sent' => true]);
}

if ($__rto === 'rto.preview' || $__rto === 'rto.reship') {
    if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
    [$body, $err] = rto_body($pdo, (array)$in); if ($err !== '') json_response(['error' => $err], 422);
    $no = (string)$body['rto']['order'];
    $done = rto_done($pdo, $no, false); if ($done) json_response(['error' => $no . ' was already re-shipped as ' . implode(', ', $done) . '.'], 409);
    // the website checks everything first and gives the total; nothing is created by a preview
    [$pv, $e] = wso_post($pdo, '/orders/preview', $body); if ($e !== '') json_response(['error' => rto_site_err($e)], 422);
    $probs = array_values(array_filter(array_map('strval', (array)($pv['problems'] ?? []))));
    $view = ['can' => !empty($pv['can_create']) && !$probs, 'problems' => $probs, 'items' => array_map(fn($i) => ['title' => (string)($i['title'] ?? ''), 'size' => (string)($i['variant_title'] ?? ''), 'qty' => (int)($i['quantity'] ?? 0), 'price' => (float)($i['price'] ?? 0), 'line' => (float)($i['line_total'] ?? 0)], (array)($pv['items'] ?? [])),
        'subtotal' => (float)($pv['subtotal'] ?? 0), 'discount' => (float)($pv['discount'] ?? 0), 'shipping' => (float)($pv['shipping'] ?? 0), 'cod_fee' => (float)($pv['cod_fee'] ?? 0), 'total' => (float)($pv['total'] ?? 0), 'mode' => $body['payment']['method'] === 'link' ? 'link' : 'cod', 'collect' => $body['payment']['method'] === 'link' ? (float)($pv['total'] ?? 0) : (float)($pv['balance'] ?? ($pv['total'] ?? 0))];
    if ($__rto === 'rto.preview') json_response(['ok' => true, 'preview' => $view, 'order' => $no]);
    if (!$view['can']) json_response(['error' => $probs ? implode(' ', $probs) : 'The website cannot create this order.'], 422);
    $typed = (float)($body['rto']['cod_amount'] ?? $body['rto']['pay_amount']); if (abs($view['collect'] - $typed) > 0.5) json_response(['error' => 'The website would ask ₹' . $view['collect'] . ', not the ₹' . $typed . ' typed. Nothing was sent.'], 422);
    // one row per returned order BEFORE the website is asked: a second press (or a second person) finds it and stops
    $ref = (string)$body['reference'];
    if ($body['payment']['method'] === 'link') { try { $q = $pdo->prepare("SELECT COUNT(*) FROM rto_reship WHERE old_order = ? AND new_number <> ''"); $q->execute([$no]); $ref .= '-P' . ((int)$q->fetchColumn() + 1); $body['reference'] = $ref; } catch (Throwable $ex) { } } $by = (string)($auth['name'] ?? ($auth['username'] ?? ''));
    try { $pdo->prepare("INSERT INTO rto_reship (old_order, ref, cod, customer, phone, body_json, by_emp, by_name, created_at) VALUES (?,?,?,?,?,?,?,?,NOW())")->execute([$no, $ref, $typed, (string)$body['customer']['name'], (string)$body['customer']['phone'], json_encode($body, JSON_UNESCAPED_UNICODE), $me, mb_substr($by, 0, 80)]); }
    catch (Throwable $ex) { /* the row is there from an earlier press that did not finish: the same reference is sent again, the website creates nothing twice */ }
    [$d, $e] = wso_post($pdo, '/orders', $body);
    if ($e !== '') { $e = rto_site_err($e); try { $pdo->prepare("DELETE FROM rto_reship WHERE ref = ? AND new_number = ''")->execute([$ref]); } catch (Throwable $ex) { } json_response(['error' => $e], 422); }
    $new = (string)($d['order']['number'] ?? '');
    if ($new === '') json_response(['error' => 'The website answered without an order number. Check Admin > Orders > RTO re-ship on the website before pressing again.'], 502);
    try { $pdo->prepare("UPDATE rto_reship SET new_number = ? WHERE ref = ?")->execute([$new, $ref]); } catch (Throwable $ex) { error_log('rto save: ' . $ex->getMessage()); }
    if (function_exists('hrms_memo_drop')) hrms_memo_drop('rto_list');
    $pl = (array)(($d['order']['payment_link'] ?? null) ?: ($d['payment_link'] ?? [])); $wa = (array)($pl['whatsapp'] ?? []);
    json_response(['ok' => true, 'number' => $new, 'old' => $no, 'again' => empty($d['created']), 'collect' => (float)($d['order']['total'] ?? $view['collect']), 'mode' => $view['mode'],
        'link' => $pl ? ['url' => (string)($pl['url'] ?? ''), 'amount' => (float)($pl['amount'] ?? $typed), 'expires_at' => (string)($pl['expires_at'] ?? ''), 'text' => (string)($wa['text'] ?? '')] : null]);
}
json_response(['error' => 'Unknown action.'], 404);
