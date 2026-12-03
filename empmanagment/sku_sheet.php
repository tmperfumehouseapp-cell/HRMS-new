<?php
/**
 * sku_sheet.php — the SKU sheet (Sales → Orders → SKU sheet, Dispatch → SKU sheet): how many of each perfume and size were ordered on ONE business day.
 *
 *   Reads the day's orders LIVE: every Shopify store's orders with their product lines, and the manual orders (WM-xxxxx). Cancelled orders are left out.
 *   Each product line is matched to a SKU of the SKU list (SKU · original name · the name used in the shop / HRMS) and its quantity goes into the column of its
 *   size or kind: 10ml · 20ml · 50/60ml · 100ml · Shower Gel · Solid Perfume · Beard Balm · Essential Oil (Attar) · Soap · Car Perfume.
 *   A COMBO line (one line that holds several perfumes) is opened: the perfumes written in the line's own details (Shopify "properties") or in its title are matched one by one.
 *   NOTHING is dropped silently: a line, or a perfume inside a combo, that matches no SKU (or has a size the sheet has no column for) is returned in `unmatched`, and the page
 *   shows that list on top.
 *
 *   The SKU list: sku_list.php next to this file (from the owner's Excel), replaced by the file the owner uploads on the page (kept in uploads/ under a name that cannot be guessed).
 *   Actions: sku.sheet (GET day) · sku.list (GET) · sku.list_save (POST rows — Admin / HR)
 */
if (!function_exists('sku_cols')) {

function sku_cols(): array { return ['10ml', '20ml', '50/60ml', '100ml', 'Shower Gel', 'Solid Perfume', 'Beard Balm', 'Essential Oil (Attar)', 'Soap', 'Car Perfume']; }

function sku_list(): array
{
    static $l = null; if ($l !== null) return $l;
    // an uploaded list is kept under a name nobody can guess (the name is in the settings), so the list cannot be downloaded by its address
    $up = sku_list_file(); if ($up !== '' && is_file($up)) { $j = json_decode((string)file_get_contents($up), true); if (is_array($j) && $j) return $l = $j; }
    if (is_file(__DIR__ . '/sku_list.php')) { $j = require __DIR__ . '/sku_list.php'; if (is_array($j) && $j) return $l = $j; }
    return $l = [];
}

function sku_list_file(): string
{
    try { $pdo = $GLOBALS['pdo'] ?? null; $n = ($pdo instanceof PDO && function_exists('setting_get')) ? (string)setting_get($pdo, 'sku_list_file', '') : ''; return preg_match('/^skul_[a-f0-9]{24}\.json$/', $n) ? __DIR__ . '/uploads/' . $n : ''; } catch (Throwable $e) { return ''; }
}

/** A name with everything that is not the perfume's own name taken out: shop suffix, size, bottle colour, filler words, punctuation. */
function sku_fold(string $t): string
{   // accents off, so "Café" = "Cafe", "Lumière" = "Lumiere", "Oudélia" = "Oudelia"
    if (class_exists('Normalizer')) { $d = Normalizer::normalize($t, Normalizer::FORM_D); if ($d !== false) $t = preg_replace('/\p{Mn}+/u', '', $d); }
    return strtr($t, ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'á' => 'a', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o', 'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c', 'ñ' => 'n']);
}
function sku_norm(string $t): string
{
    $t = sku_fold(mb_strtolower($t));
    $t = preg_replace('/[|｜].*$/u', ' ', $t);                                         // "… | TMPerfumehouse"
    $t = preg_replace('/\(.*?\)/u', ' ', $t);
    $t = preg_replace('/\d+(\.\d+)?\s*-?\s*(ml|gm|g|pcs|pc)\b/u', ' ', $t);
    $t = preg_replace('/\b(dg|lg|wh|edp|edt|perfume|perfumes|parfum|inspired by|inspired|for men|for women|unisex|tmph|tm perfume house|tmperfumehouse|pack of \d+|free|combo|bottle)\b/u', ' ', $t);
    $t = str_replace(['&', '’', "'", '`'], [' and ', '', '', ''], $t);
    $t = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $t);
    return trim(preg_replace('/\s+/u', ' ', $t));
}

/** [normalised name => sku] for the shop / HRMS names and the original names, and [sku => original name]. */
function sku_index(): array
{
    static $ix = null; if ($ix !== null) return $ix;
    $by = []; $name = []; $ids = [];
    foreach (sku_list() as $r) {
        $sku = (string)($r[0] ?? ''); if ($sku === '') continue; $name[$sku] = (string)($r[1] ?? ''); $ids[mb_strtolower($sku)] = $sku;
        $names = preg_split('/\s*[;\r\n]+\s*/u', (string)($r[2] ?? '')) ?: []; $names[] = (string)($r[1] ?? '');      // the third column may hold several shop names: "GUCH ESHA & FLORA ; Guchhi Esha & Flora"
        foreach ($names as $n) { $k = sku_norm((string)$n); if ($k !== '' && !isset($by[$k])) $by[$k] = $sku; }      // the shop / HRMS names win over the original name
    }
    if (is_file(__DIR__ . '/sku_alias.php')) {      // extra shop names (sku_alias.php): the SKU is found by its original name (or one of its shop names, or its code when its name still has the "must contain" word), so they work with any uploaded list
        $al = require __DIR__ . '/sku_alias.php';
        foreach ((is_array($al) ? $al : []) as $pair) {
            $anch = (array)($pair[0] ?? []); $to = '';
            foreach ($anch as $a0) { $ok = sku_norm((string)$a0); if ($ok === '') continue; foreach ($name as $sk => $nm) if (sku_norm((string)$nm) === $ok) { $to = (string)$sk; break 2; } if (isset($by[$ok])) { $to = (string)$by[$ok]; break; } }
            if ($to === '') foreach ($anch as $a0) { $ok = sku_norm((string)$a0); if ($ok === '') continue; $hits = []; foreach ($name as $sk => $nm) if (strpos(' ' . sku_norm((string)$nm) . ' ', ' ' . $ok . ' ') !== false) $hits[] = (string)$sk; if (count($hits) === 1) { $to = $hits[0]; break; } }
            if ($to === '' && !empty($pair[2]) && isset($name[(string)$pair[2]]) && ($pair[3] ?? '') !== '' && stripos((string)$name[(string)$pair[2]], (string)$pair[3]) !== false) $to = (string)$pair[2];      // last: the code, only when that SKU's name has the word that proves it is the same perfume
            $k = sku_norm((string)($pair[1] ?? '')); if ($to !== '' && $k !== '' && !isset($by[$k])) $by[$k] = $to;
        }
    }
    uksort($by, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));       // the longest name first: "afn 9 night elixir" before "afn 9 night"
    return $ix = ['by' => $by, 'name' => $name, 'ids' => $ids];
}

/** The SKU a text names, or ''. Exact name first; then the longest list name that is inside the text as whole words (at least 5 letters, so short names cannot hit by accident). */
function sku_match(string $text, string $shopSku = ''): string
{
    $ix = sku_index();
    $s = mb_strtolower(trim($shopSku)); if ($s !== '') { if (isset($ix['ids'][$s])) return $ix['ids'][$s]; if (preg_match('/^(og\d+|\d+)(?=[^0-9a-z]|$)/', $s, $m) && isset($ix['ids'][$m[1]]) && !preg_match('/^\d+\s*ml/', $s)) return $ix['ids'][$m[1]]; }
    $n = sku_norm($text); if ($n === '') return '';
    if (isset($ix['by'][$n])) return $ix['by'][$n];
    $pad = ' ' . $n . ' ';
    foreach ($ix['by'] as $k => $sku) { if (mb_strlen($k) >= 5 && mb_strpos($pad, ' ' . $k . ' ') !== false) return $sku; }
    // a short name with its kind behind it ("BDC - Solid Perfume", "BDC Shower Gel"): the kind word is taken off and the name is looked up again, exact only
    $n2 = trim(preg_replace('/\s+/', ' ', preg_replace('/\b(solid|wax|shower gel|showergel|body wash|beard balm|beard|soap|car perfume|attar|ittar|essential oil|roll on)\b/u', ' ', $n)));
    if ($n2 !== '' && $n2 !== $n && isset($ix['by'][$n2])) return $ix['by'][$n2];
    return '';
}

/** The sheet column of a line (0–9) from its words and size, or -1 when the sheet has no column for it. $why says what was found. */
function sku_col(string $text, ?string &$why = null): int
{
    $t = mb_strtolower($text);
    if (preg_match('/shower ?gel|body ?wash/u', $t)) return 4;
    if (preg_match('/solid ?perfume|\bsolid\b|\bwax\b/u', $t)) return 5;
    if (preg_match('/beard/u', $t)) return 6;
    if (preg_match('/\battar\b|\bittar\b|essential ?oil|roll[- ]?on|\boud oil\b/u', $t)) return 7;
    if (preg_match('/\bsoap\b/u', $t)) return 8;
    if (preg_match('/\bcar\b.*(perfume|freshener|fragrance)|car ?perfume/u', $t)) return 9;
    if (preg_match('/(?<![0-9.])(\d{1,4})\s*-?\s*ml(?![a-z])/u', $t, $m) || preg_match('/(?<![0-9.])(10|20|50|60|100)\s*m(?![a-z0-9])/u', $t, $m)) { $ml = (int)$m[1]; if ($ml === 10) return 0; if ($ml === 20) return 1; if ($ml === 50 || $ml === 60) return 2; if ($ml === 100) return 3; $why = $ml . ' ml has no column in the sheet'; return -1; }   // "50m" (the l forgotten) counts as 50 ml
    $why = 'no size found'; return -1;
}

/** The perfumes written in one text: the whole text when it names a SKU; else its pieces (new line , ; + /), and a piece that still names nothing is cut once more at & / "and". */
function sku_pieces(string $v): array
{
    $v = trim($v); if ($v === '') return [];
    $out = []; $named = 0;
    foreach (preg_split('/\s*(?:\r?\n|,|;|\+|\s\/\s|\s\|\s)\s*/u', $v) as $x) {
        $x = trim($x); if ($x === '') continue;
        if (sku_match($x) !== '') { $out[] = $x; $named++; continue; }
        $sub = array_values(array_filter(array_map('trim', preg_split('/\s*(?:&|\band\b)\s*/iu', $x)), fn($y) => $y !== ''));
        $hit = 0; foreach ($sub as $y) if (sku_match($y) !== '') $hit++;
        if ($hit > 0) { foreach ($sub as $y) $out[] = $y; $named += $hit; } else $out[] = $x;
    }
    if ($named < 2 && count($out) > 1 && sku_match($v) !== '') return [$v];      // ONE perfume whose own name has a comma / plus in it: keep it whole
    return $out;
}

/** One product line → adds to $grid / $bad. $parts = the texts of the line: title, variant, its own details (properties). */
function sku_take(array &$grid, array &$bad, string $order, string $title, string $variant, string $shopSku, int $qty, array $props): void
{
    if ($qty <= 0) return;
    $full = trim($title . ' ' . $variant);
    if (preg_match('/(?<![a-z0-9])chain+s?(?![a-z0-9])|necklace|bracelet|pendant|signet|earring|anklet|bangle|(?<![a-z0-9])(weave|solenne|veyra|lunelle|velora|lunara|elysian|seraphine|aurelia|herring ?bone|vanta ?crest|apex ?monolith)(?![a-z0-9])/i', $full)) { $bad[] = ['order' => $order, 'text' => $full, 'qty' => $qty, 'why' => 'jewellery: not in the SKU sheet', 'kind' => 'left']; return; }
    if (preg_match('/^\s*(tmperfumehouse|tm perfume house)\s*x\s*\d+\s*\(\s*inside:\s*build your own/i', $full)) { $bad[] = ['order' => $order, 'text' => $full, 'qty' => $qty, 'why' => 'build-your-own pack: the perfumes are not named on the order', 'kind' => 'left']; return; }
    $put = function (string $sku, int $col, int $q) use (&$grid, $order) { if (!isset($grid[$sku])) $grid[$sku] = array_fill(0, 10, 0); $grid[$sku][$col] += $q; $GLOBALS['__sku_ord'][$sku][$col][$order] = ($GLOBALS['__sku_ord'][$sku][$col][$order] ?? 0) + $q; };      // which orders make each number of the sheet
    if (preg_match('/^\s*no[ -]?name\b/i', $full) || preg_match('/^NONAME-\d+/i', $shopSku)) {      // 🏷 "No name 50 ml" (a perfume sold without a name, from the manual orders): counted on its own row "No Name", in its size column
        $w1 = ''; $c1 = sku_col($full, $w1); if ($c1 < 0 && preg_match('/^NONAME-(\d+)/i', $shopSku, $m1)) $c1 = sku_col($m1[1] . ' ml', $w1);
        if ($c1 >= 0) { $put('NONAME', $c1, $qty); return; }
        $bad[] = ['order' => $order, 'text' => $full, 'qty' => $qty, 'why' => 'No name perfume: size not known', 'kind' => 'size']; return;
    }
    if (preg_match('/^\s*complimentary\b/i', $full)) {      // "complimentary 10ml": a free sample — its perfume is not written on the order, so it is counted on its own row "Complimentary (free gift)" in its size column
        $w0 = ''; $c0 = sku_col($full, $w0); if ($c0 >= 0) { $put('FREE', $c0, $qty); return; }
        $bad[] = ['order' => $order, 'text' => $full, 'qty' => $qty, 'why' => 'free gift: size not known', 'kind' => 'size']; return;
    }
    // 1. a single product: the line itself names one SKU
    $props = array_values(array_filter($props, fn($p) => is_array($p) && (string)($p['name'] ?? '') !== '' && (string)$p['name'][0] !== '_'));      // hidden details (names starting with _) are the shop's own bookkeeping
    $sku = sku_match($title, $shopSku); $why = '';
    $inTitle = 0; foreach (sku_pieces($full) as $x) if (sku_match($x) !== '') $inTitle++;      // 2 or more perfumes written in the line = a combo, even when the whole line also happens to name one
    if ($sku !== '' && !$props && $inTitle < 2) {
        $col = sku_col($full, $why); if ($col >= 0) { $put($sku, $col, $qty); return; }
        if (preg_match('/^OG\d/', $sku) || preg_match('/compliment getter|dark side|caffeine club|dress to impress/i', $full)) { $put($sku, 2, $qty); return; }      // TM Originals (Dress to Impress: Compliment Getter / Dark Side / Caffeine Club) are written without a size on a "build your own original combo" line: they are the 50 ml bottles
        $bad[] = ['order' => $order, 'text' => $full, 'qty' => $qty, 'why' => $why ?: 'size not known', 'kind' => 'size']; return;
    }
    // 2. a combo: the perfumes are in the line's details, or written in the title / variant separated by + , / or a new line (and, only when that finds nothing, by & / "and":
    //    many perfume names have "&" inside, so a whole text that names a SKU is never cut)
    $cands = [];
    foreach ($props as $p) { $v = trim((string)(is_scalar($p['value'] ?? '') ? ($p['value'] ?? '') : '')); if ($v === '') continue; foreach (sku_pieces($v) as $x) $cands[] = [$x, (string)($p['name'] ?? '')]; }
    if (!$cands) foreach (sku_pieces($full) as $x) $cands[] = [$x, ''];
    $hit = 0; $miss = [];
    foreach ($cands as [$c, $nm]) {
        $s2 = sku_match($c); if ($s2 === '') {
            if (sku_norm($c) !== '' && !preg_match('/^(x\s*)?\d+$/', sku_norm($c))) {      // a box item whose name is not in the SKU list: counted on its own row "Not in SKU list" (its size and quantity are read like any other box item) and still listed in the red box
                $w3 = ''; $col3 = sku_col($c . ' ' . $nm, $w3); if ($col3 < 0) $col3 = sku_col($full, $w3); $n3 = 1; if (preg_match('/^\s*(\d{1,2})\s*[x×]\s+/iu', $c, $m3)) $n3 = max(1, (int)$m3[1]);
                $miss[] = [$c, $col3, $n3];
            }
            continue;
        }
        $w2 = ''; $col = sku_col($c . ' ' . $nm, $w2); if ($col < 0) $col = sku_col($full, $w2);
        if ($col < 0 && (preg_match('/^OG\d/', $s2) || preg_match('/compliment getter|dark side|caffeine club|dress to impress/i', $c))) $col = 2;      // a TM Original inside a "build your own original combo": they exist only as 50 ml bottles
        if ($col < 0) { $bad[] = ['order' => $order, 'text' => $c . ' (inside: ' . $full . ')', 'qty' => $qty, 'why' => $w2 ?: 'size not known', 'kind' => 'size']; $hit++; continue; }
        $n = 1; if (preg_match('/^\s*(\d{1,2})\s*[x×]\s+/iu', $c, $m)) $n = max(1, (int)$m[1]);
        $put($s2, $col, $qty * $n); $hit++;
    }
    if ($hit > 0) {
        foreach ($miss as [$c, $col3, $n3]) {
            if ($col3 >= 0) { $put('NOTFOUND', $col3, $qty * $n3); $bad[] = ['order' => $order, 'text' => $c . ' (inside: ' . $full . ')', 'qty' => $qty * $n3, 'why' => 'this part of a combo matches no SKU — counted on the row "Not in SKU list"', 'kind' => 'counted']; }
            else $bad[] = ['order' => $order, 'text' => $c . ' (inside: ' . $full . ')', 'qty' => $qty, 'why' => 'this part of a combo matches no SKU', 'kind' => 'name'];
        }
        return;
    }
    if ($sku !== '') { $col = sku_col($full, $why); if ($col >= 0) { $put($sku, $col, $qty); return; } if (preg_match('/^OG\d/', $sku) || preg_match('/compliment getter|dark side|caffeine club|dress to impress/i', $full)) { $put($sku, 2, $qty); return; } $bad[] = ['order' => $order, 'text' => $full, 'qty' => $qty, 'why' => $why ?: 'size not known', 'kind' => 'size']; return; }
    $det = []; foreach ($props as $p) $det[] = $p['name'] . ': ' . (is_scalar($p['value'] ?? '') ? $p['value'] : json_encode($p['value']));
    if ($sku === '' && !$props) {      // a single product whose name is not in the list but whose size is known: it is still COUNTED (row "Not in SKU list", in its size column) and listed in the red box, so no piece is ever lost
        $w4 = ''; $c4 = sku_col($full, $w4);
        if ($c4 >= 0) { $put('NOTFOUND', $c4, $qty); $bad[] = ['order' => $order, 'text' => $full, 'qty' => $qty, 'why' => 'this product matches no SKU — counted on the row "Not in SKU list"', 'kind' => 'counted']; return; }
    }
    $bad[] = ['order' => $order, 'text' => $full . ($det ? ' — details: ' . mb_substr(implode(' · ', $det), 0, 300) : ''), 'qty' => $qty, 'why' => 'this product matches no SKU' . ($shopSku !== '' ? ' (shop SKU "' . $shopSku . '")' : ''), 'kind' => 'name'];
}

/** Every order of one business day with its product lines, straight from Shopify (all pages). Returns [orders, errors]. */
function sku_shopify_day(PDO $pdo, string $day, string $to = '', ?array $winOverride = null): array
{
    $out = []; $errs = []; $win = $winOverride ?: biz_window($pdo, $day, $to !== '' ? $to : $day);
    foreach (shopify_stores() as $key => $store) {
        if (strpos((string)($store['client_id'] ?? ''), 'PASTE_') !== false) continue;
        $tok = shopify_get_token($key, $store); if (is_array($tok)) { $errs[] = ($store['label'] ?? $key) . ': ' . ($tok['error'] ?? 'no access'); continue; }
        $url = "https://{$store['domain']}/admin/api/2024-10/orders.json?" . http_build_query(['status' => 'any', 'limit' => 250, 'created_at_min' => str_replace(' ', 'T', $win[0]) . '+05:30', 'created_at_max' => str_replace(' ', 'T', $win[1]) . '+05:30', 'fields' => 'id,name,created_at,cancelled_at,line_items,note_attributes']);
        for ($page = 0; $page < 40 && $url; $page++) {
            $hdr = []; $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_HTTPHEADER => ['X-Shopify-Access-Token: ' . $tok, 'Content-Type: application/json'], CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$hdr) { $hdr[] = $h; return strlen($h); }]);
            $resp = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
            if ($code === 429) { usleep(1200000); $page--; static $retry = 0; if (++$retry > 8) { $errs[] = ($store['label'] ?? $key) . ': Shopify is busy (429)'; break; } continue; }
            if ($resp === false || $code !== 200) { $errs[] = ($store['label'] ?? $key) . ': Shopify answered HTTP ' . $code; break; }
            foreach ((array)(json_decode((string)$resp, true)['orders'] ?? []) as $o) { $o['_store'] = $key; $out[] = $o; }
            $url = ''; foreach ($hdr as $h) if (stripos($h, 'link:') === 0 && preg_match('/<([^>]+)>;\s*rel="next"/i', $h, $m)) $url = $m[1];
        }
    }
    return [$out, $errs];
}

/** ⛓ Every product line whose name has "chain" in it (any shop, any spelling), over a range of business days: which chain, how many pieces, in how many orders, how much money. Cancelled orders left out. */
function sku_chain(PDO $pdo, string $from, string $to, bool $noon = false): array
{
    // 🕛 $noon (kept as the name of the switch) = one calendar day of 24 hours: 12:00 AM on $from to 12:00 AM the next day (not the 10 AM business day)
    $nw = $noon ? [$from . ' 00:00:00', $from . ' 23:59:59'] : null;
    $by = []; $nOrd = 0; $nManC = 0; $cancel = function_exists('order_cancels_map') ? order_cancels_map($pdo) : [];
    $add = function (string $title, string $var, string $sku, int $q, float $amt, string $order, string $store = '', string $pid = '') use (&$by) {
        $name = trim($title . ($var !== '' && stripos($title, $var) === false && strcasecmp($var, 'Default Title') !== 0 ? ' - ' . $var : ''));
        if ($name === '' || !preg_match('/chain|necklace|bracelet|pendant|signet|earring|anklet|bangle|(?<![a-z0-9])(weave|solenne|veyra|lunelle|velora|lunara|elysian|seraphine|aurelia|herring ?bone|vanta ?crest|apex ?monolith)(?![a-z0-9])/i', $name)) return;      // every jewellery piece (the same words the SKU sheet leaves out as jewellery), not only names with "chain"
        $k = mb_strtolower($name); if (!isset($by[$k])) $by[$k] = ['name' => $name, 'title' => $title, 'sku' => $sku, 'qty' => 0, 'amount' => 0.0, 'orders' => [], 'store' => '', 'pid' => ''];
        if ($pid !== '' && $by[$k]['pid'] === '') { $by[$k]['pid'] = $pid; $by[$k]['store'] = $store; }      // the Shopify product of the chain: its photo and shop price are read from it
        $by[$k]['qty'] += $q; $by[$k]['amount'] += $amt; if ($sku !== '' && $by[$k]['sku'] === '') $by[$k]['sku'] = $sku; $by[$k]['orders'][$order] = 1;
    };
    [$orders, $errs] = sku_shopify_day($pdo, $from, $to, $nw);
    foreach ($orders as $o) {
        if (!empty($o['cancelled_at']) || isset($cancel[$o['_store'] . '|' . (string)$o['id']])) continue; $nOrd++;
        foreach ((array)($o['line_items'] ?? []) as $li) {
            $q = (int)($li['quantity'] ?? 0); if (isset($li['current_quantity'])) $q = min($q, max(0, (int)$li['current_quantity'])); if ($q <= 0) continue;
            $add((string)($li['title'] ?? ''), (string)($li['variant_title'] ?? ''), (string)($li['sku'] ?? ''), $q, (float)($li['price'] ?? 0) * $q, (string)($o['name'] ?? ''), (string)$o['_store'], (string)($li['product_id'] ?? ''));
        }
    }
    try {   // the manual orders (WM-xxxxx) confirmed in the range
        $win = $nw ?: biz_window($pdo, $from, $to);
        $q = $pdo->prepare("SELECT order_no, lines_json FROM wmo_order WHERE status = 'confirmed' AND COALESCE(confirmed_at, created_at) BETWEEN ? AND ?"); $q->execute([$win[0], $win[1]]);
        foreach ($q->fetchAll() as $r) { $nManC++; foreach ((array)(json_decode((string)$r['lines_json'], true) ?: []) as $l) {
            $qq = max(1, (int)($l['qty'] ?? 1)); $add((string)($l['title'] ?? ($l['short'] ?? '')), (string)($l['label'] ?? ''), (string)($l['sku'] ?? ''), $qq, (float)($l['price'] ?? 0) * $qq, (string)$r['order_no']);
        } }
    } catch (Throwable $e) { $errs[] = 'Manual orders: ' . $e->getMessage(); }
    try {   // 🛍 the website orders (store_orders.php): paid or COD, on the day paid; an unpaid payment link and a cancelled order are left out
        if (is_file(__DIR__ . '/store_orders.php')) { require_once __DIR__ . '/store_orders.php'; }
        if (function_exists('tms_orders') && tms_cfg($pdo)['key'] !== '') {
            $w2 = $nw ?: biz_window($pdo, $from, $to);
            [$wo, $we] = tms_orders($pdo, date('Y-m-d', strtotime($from) - 7 * 86400), date('Y-m-d', strtotime($to) + 86400)); if ($we !== '') $errs[] = 'Website orders: ' . $we;
            foreach ($wo as $w) {
                $at = (string)($w['pay_time'] ?: $w['placed_at']); if ($at < $w2[0] || $at > $w2[1] || !empty($w['cancelled']) || !empty($w['temp'])) continue;
                if ((string)$w['pay_status'] === 'pending' && (string)$w['pay_method'] !== 'cod') continue;
                $nManC++;
                foreach ((array)($w['lines'] ?? []) as $l) { $qq = max(1, (int)($l['qty'] ?? 1)); $add((string)(($l['raw'] ?? '') !== '' ? $l['raw'] : ($l['title'] ?? '')), (string)($l['size'] ?? ''), (string)($l['sku'] ?? ''), $qq, (float)($l['price'] ?? 0) * $qq, (string)$w['number']); }
            }
        }
    } catch (Throwable $e) { $errs[] = 'Website orders: ' . $e->getMessage(); }
    $rows = []; $pieces = 0; $money = 0.0; $withChain = [];
    $info = []; try { $info = sku_chain_info($pdo, $by); } catch (Throwable $e) { $errs[] = 'Chain photos: ' . $e->getMessage(); }      // 🖼 photo + shop price of each chain (kept for 12 hours)
    foreach ($by as $__k => $r) { foreach ($r['orders'] as $__on => $__v) $withChain[$__on] = 1; $rows[] = ['name' => $r['name'], 'sku' => $r['sku'], 'qty' => $r['qty'], 'orders' => count($r['orders']), 'amount' => round($r['amount'], 2), 'img' => (string)($info[$__k]['img'] ?? ''), 'price' => (float)(($info[$__k]['price'] ?? 0) ?: ($r['qty'] ? round($r['amount'] / $r['qty'], 2) : 0)), 'order_list' => array_slice(array_map('strval', array_keys($r['orders'])), 0, 400)]; $pieces += $r['qty']; $money += $r['amount']; }
    usort($rows, fn($a, $b) => $b['qty'] <=> $a['qty'] ?: strcmp($a['name'], $b['name']));
    return ['from' => $from, 'to' => $to, 'noon' => $noon, 'window' => $nw, 'rows' => $rows, 'pieces' => $pieces, 'amount' => round($money, 2), 'orders_read' => $nOrd + $nManC, 'orders_with' => count($withChain), 'errors' => $errs];
}

/** 🖼 The photo (a small Shopify picture) and the shop price of each chain of the report: [key => ['img', 'price']]. By the product of its order line; a chain sold only on the website / by hand
 *  that day is looked up by its name. One answer per product is kept for 12 hours, so the report does not ask Shopify again on every open. Never throws for one product. */
function sku_chain_info(PDO $pdo, array $by): array
{
    $out = []; $stores = shopify_stores(); $tok = [];
    $get = function (string $key, string $path) use (&$tok, $stores) {
        if (!isset($stores[$key])) return null; if (!array_key_exists($key, $tok)) { $t = shopify_get_token($key, $stores[$key]); $tok[$key] = is_array($t) ? '' : (string)$t; } if ($tok[$key] === '') return null;
        $ch = curl_init('https://' . $stores[$key]['domain'] . '/admin/api/2024-10/' . $path); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_HTTPHEADER => ['X-Shopify-Access-Token: ' . $tok[$key]]]);
        $r = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch); return ($r !== false && $code === 200) ? json_decode((string)$r, true) : null;
    };
    $pick = function ($p) { if (!is_array($p)) return ['img' => '', 'price' => 0];
        $src = (string)($p['image']['src'] ?? ''); if ($src !== '') $src .= (strpos($src, '?') === false ? '?' : '&') . 'width=240';      // a small copy of the photo
        $pr = 0.0; foreach ((array)($p['variants'] ?? []) as $v) { $x = (float)($v['price'] ?? 0); if ($x > 0 && ($pr === 0.0 || $x < $pr)) $pr = $x; } return ['img' => $src, 'price' => $pr]; };
    $n = 0; $firstStore = (string)(array_key_first($stores) ?? '');
    foreach ($by as $k => $r) {
        if ($n >= 60) break;      // a day has a few dozen chains at most
        $pid = (string)($r['pid'] ?? ''); $store = (string)($r['store'] ?? ''); $title = trim((string)($r['title'] ?? ''));
        $memoKey = 'sku_chain_info2:' . ($pid !== '' ? $store . ':' . $pid : 't:' . mb_strtolower($title)); if ($pid === '' && $title === '') continue; $n++;
        $calc = function () use ($get, $pick, $pid, $store, $title, $stores, $firstStore) {
            if ($pid !== '') { $d = $get($store, 'products/' . rawurlencode($pid) . '.json?fields=id,image,variants'); return $pick($d['product'] ?? null); }
            foreach (array_keys($stores) as $key) { $d = $get($key, 'products.json?limit=1&fields=id,image,variants,title&title=' . rawurlencode($title)); if (!empty($d['products'][0])) return $pick($d['products'][0]); }
            return ['img' => '', 'price' => 0];
        };
        try { $v = function_exists('hrms_memo') ? hrms_memo($memoKey, 43200, $calc) : $calc(); if (is_array($v)) $out[$k] = $v; } catch (Throwable $e) { }
    }
    return $out;
}

/** The whole sheet of one business day. */
function sku_sheet(PDO $pdo, string $day): array
{
    $grid = []; $bad = []; $nOrd = 0; $nCancel = 0; $nLines = 0; $nMan = 0; $GLOBALS['__sku_ord'] = []; $oid = [];
    // 🕛 the sheet is one calendar day of 24 hours: 12:00 AM to 12:00 AM (not the 10 AM business day)
    $cal = [$day . ' 00:00:00', $day . ' 23:59:59'];
    [$orders, $errs] = sku_shopify_day($pdo, $day, '', $cal);
    $cancel = function_exists('order_cancels_map') ? order_cancels_map($pdo) : [];
    foreach ($orders as $o) {
        if (!empty($o['cancelled_at']) || isset($cancel[$o['_store'] . '|' . (string)$o['id']])) { $nCancel++; continue; }
        $nOrd++; $oid[(string)($o['name'] ?? '')] = [(string)$o['_store'], (string)($o['id'] ?? '')];
        $__bp = order_box_attr_props($o);      // "Box contents" kept as order details (not on the line): used for the ONE build-your-own line
        foreach (array_values((array)($o['line_items'] ?? [])) as $__i => $li) {
            $q = (int)($li['quantity'] ?? 0); if (isset($li['current_quantity'])) $q = min($q, max(0, (int)$li['current_quantity'])); if ($q <= 0) continue;      // a line removed from the order after it was placed
            $nLines++; sku_take($grid, $bad, (string)($o['name'] ?? ''), (string)($li['title'] ?? ''), (string)($li['variant_title'] ?? ''), (string)($li['sku'] ?? ''), $q, ($__bp[$__i] ?? (array)($li['properties'] ?? [])));
        }
    }
    // the manual orders (WM-xxxxx) confirmed on that day (12 AM to 12 AM)
    try {
        $win = $cal;
        $q = $pdo->prepare("SELECT id, order_no, lines_json FROM wmo_order WHERE status = 'confirmed' AND COALESCE(confirmed_at, created_at) BETWEEN ? AND ?"); $q->execute([$win[0], $win[1]]);
        foreach ($q->fetchAll() as $r) {
            $nMan++; $oid[(string)$r['order_no']] = [(string)(array_key_first(shopify_stores()) ?? ''), (string)(7000000000000000 + (int)$r['id'])];      // the order popup opens a manual order with its id + 7,000,000,000,000,000
            foreach ((array)(json_decode((string)$r['lines_json'], true) ?: []) as $l) { $nLines++; sku_take($grid, $bad, (string)$r['order_no'], (string)($l['title'] ?? ($l['short'] ?? '')), (string)($l['label'] ?? ''), (string)($l['sku'] ?? ''), max(1, (int)($l['qty'] ?? 1)), []); }
        }
    } catch (Throwable $e) { }
    // 🛍 the WEBSITE orders (the new TM Perfume House shop, store_orders.php) of that day. Shopify is closed, so this is where the day's orders come from now. The product names are the Shopify names
    //    (the shop was copied from Shopify), so the same SKU list matches them. Counted on the day the customer PAID (a COD order: the day it was placed); a payment link nobody paid yet and a cancelled order are left out.
    $nWeb = 0;
    try {
        if (is_file(__DIR__ . '/store_orders.php')) { require_once __DIR__ . '/store_orders.php'; }
        if (function_exists('tms_orders') && tms_cfg($pdo)['key'] !== '') {
            [$wo, $we] = tms_orders($pdo, date('Y-m-d', strtotime($day) - 7 * 86400), $day);
            if ($we !== '') $errs[] = 'Website orders: ' . $we;
            foreach ($wo as $w) {
                $at = (string)($w['pay_time'] ?: $w['placed_at']); if ($at < $cal[0] || $at > $cal[1]) continue;
                if (!empty($w['temp'])) continue;      // 🔗 LINK-xxx: a temporary payment link, not an order yet
                if (!empty($w['cancelled'])) { $nCancel++; continue; }
                if ((string)$w['pay_status'] === 'pending' && (string)$w['pay_method'] !== 'cod') continue;      // a payment link not paid yet is not an order to pack
                $nWeb++;
                foreach ((array)($w['lines'] ?? []) as $l) { $nLines++; sku_take($grid, $bad, (string)$w['number'], (string)(($l['raw'] ?? '') !== '' ? $l['raw'] : ($l['title'] ?? '')), (string)($l['size'] ?? ''), (string)($l['sku'] ?? ''), max(1, (int)($l['qty'] ?? 1)), (array)($l['props'] ?? [])); }
            }
        }
    } catch (Throwable $e) { $errs[] = 'Website orders: ' . $e->getMessage(); }
    $ix = sku_index(); $rows = [];
    foreach ($grid as $sku => $q) $rows[] = ['sku' => (string)$sku, 'name' => $sku === 'FREE' ? 'Complimentary (free gift)' : ($sku === 'NONAME' ? 'No Name (perfume sold without a name)' : ($sku === 'NOTFOUND' ? 'Not in SKU list (names are in the box above)' : (string)($ix['name'][$sku] ?? 'Not Found'))), 'q' => $q, 'total' => array_sum($q), 'o' => (function ($sk) { $m = []; foreach (($GLOBALS['__sku_ord'][$sk] ?? []) as $c => $L) { $x = []; foreach ($L as $on => $n) $x[] = [(string)$on, (int)$n]; $m[$c] = $x; } return (object)$m; })($sku)];
    usort($rows, function ($a, $b) { $la = ['FREE' => 1, 'NONAME' => 1, 'NOTFOUND' => 2][$a['sku']] ?? 0; $lb = ['FREE' => 1, 'NONAME' => 1, 'NOTFOUND' => 2][$b['sku']] ?? 0; if ($la !== $lb) return $la <=> $lb; $x = ctype_digit($a['sku']) ? (int)$a['sku'] : PHP_INT_MAX; $y = ctype_digit($b['sku']) ? (int)$b['sku'] : PHP_INT_MAX; return $x <=> $y ?: strcmp($a['sku'], $b['sku']); });
    $tot = array_fill(0, 10, 0); foreach ($rows as $r) foreach ($r['q'] as $i => $v) $tot[$i] += $v;
    // the list on top of the page: the same product from many orders is ONE line with its pieces and its orders
    $grp = [];
    foreach ($bad as $b) { $k = $b['kind'] . '|' . mb_strtolower($b['text']) . '|' . $b['why']; if (!isset($grp[$k])) $grp[$k] = ['text' => $b['text'], 'why' => $b['why'], 'kind' => $b['kind'], 'qty' => 0, 'orders' => []]; $grp[$k]['qty'] += $b['qty']; if (count($grp[$k]['orders']) < 12 && !in_array($b['order'], $grp[$k]['orders'], true)) $grp[$k]['orders'][] = $b['order']; }
    $un = array_values($grp); usort($un, fn($a, $b) => ($a['kind'] === 'left') <=> ($b['kind'] === 'left') ?: $b['qty'] <=> $a['qty']);
    return ['day' => $day, 'cols' => sku_cols(), 'rows' => $rows, 'totals' => $tot, 'pieces' => array_sum($tot), 'orders' => $nOrd, 'manual' => $nMan, 'web' => $nWeb, 'cancelled' => $nCancel, 'lines' => $nLines,
        'oid' => (object)$oid, 'unmatched' => array_values(array_filter($un, fn($x) => !in_array($x['kind'], ['left', 'counted'], true))), 'left_out' => array_values(array_filter($un, fn($x) => $x['kind'] === 'left')), 'noted' => array_values(array_filter($un, fn($x) => $x['kind'] === 'counted')),
        'unmatched_pieces' => array_sum(array_map(fn($x) => !in_array($x['kind'], ['left', 'counted'], true) ? $x['qty'] : 0, $un)), 'errors' => $errs, 'sku_count' => count(sku_list())];
}

/** Who may open the SKU sheet: Admin, HR, a role ticked 'Orders', and the SAME people as the Dispatch "Manual orders" page — everyone whose department is Dispatch (or Admin),
 *  whose designation says Dispatch or Sales Head, the Boss-engine managers, and the holders of a Dispatch seat. So a Dispatch person needs no extra tick.
 *  Any other role gets it with the 'SKU sheet' tick on the Roles page. */
function sku_can(PDO $pdo, array $auth): bool
{
    if (in_array((string)($auth['role'] ?? ''), ['Admin', 'HR'], true) || user_can($auth, 'sku_sheet') || user_can($auth, 'orders')) return true;      // 'sku_sheet' = the tick on the Roles page
    $e = (int)($auth['employee_id'] ?? 0); if ($e <= 0) return false;
    try {
        $q = $pdo->prepare("SELECT d.department_name, e.designation FROM employees e LEFT JOIN departments d ON d.department_id = e.department_id WHERE e.employee_id = ?"); $q->execute([$e]); $r = $q->fetch();
        if ($r && (preg_match('/dispatch|admin/i', (string)$r['department_name']) || preg_match('/sales\s*head|dispatch/i', (string)$r['designation']))) return true;
    } catch (Throwable $ex) { }
    try { if (function_exists('bd_who') && !empty(bd_who($pdo, $auth)['manager'])) return true; } catch (Throwable $ex) { }
    try { if (function_exists('dp_can_seat') && (dp_can_seat($pdo, $auth, 'dispatch.tracking') || dp_can_seat($pdo, $auth, 'dispatch.lead'))) return true; } catch (Throwable $ex) { }
    return false;
}

/** 🏷 The barcodes of ONLINE order bottles and chains (owner, 25 Nov). Their own table and their own 8-digit numbers (bottles 5xxxxxxx, chains 6xxxxxxx): nothing here touches the Store stock
 *  (Store bottles have 6 digits, Store chains start at 2xxxxxxx), so a Store counter can never take one for a Store piece. */
function sku_bc_table(PDO $pdo): bool
{
    static $ok = null; if ($ok !== null) return $ok;
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS sku_bc (id INT AUTO_INCREMENT PRIMARY KEY, code INT UNSIGNED NOT NULL, kind VARCHAR(8) NOT NULL, day DATE NOT NULL, sku VARCHAR(20) NOT NULL DEFAULT '', name VARCHAR(120) NOT NULL, size VARCHAR(12) NOT NULL DEFAULT '',
        mrp INT NOT NULL DEFAULT 0, batch VARCHAR(12) NOT NULL DEFAULT '', mfg DATE NOT NULL, exp DATE NOT NULL, by_name VARCHAR(80) NOT NULL DEFAULT '', at DATETIME NOT NULL, UNIQUE KEY uq_code (code), KEY k_day (day, kind, sku, size)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        if ((string)setting_get($pdo, 'sku_bc_sz20', '') !== '1') { $pdo->exec("ALTER TABLE sku_bc MODIFY size VARCHAR(20) NOT NULL DEFAULT ''"); setting_set($pdo, 'sku_bc_sz20', '1'); }      // 'Solid Perfume' is 13 letters: the first table had room for 12 (once)
        $ok = true; }
    catch (Throwable $e) { error_log('sku_bc table: ' . $e->getMessage()); $ok = false; }
    return $ok;
}
/** The TM name of a SKU for the label (owner, 28 Nov: "Azz The Most Desired", not the original "Azzaro The Most Wanted"): the first shop name of the third column of the SKU list,
 *  without the " - LG Inspired perfume | TMPerfumehouse" tail and without a size. '' when the list has no shop name for it (the label then keeps the name it was given). */
function sku_bc_tm_name(string $sku): string
{
    static $m = null;
    if ($m === null) { $m = []; foreach (sku_list() as $r) { $k = mb_strtolower(trim((string)($r[0] ?? ''))); if ($k === '') continue;
        foreach (preg_split('/\s*[;\r\n]+\s*/u', (string)($r[2] ?? '')) ?: [] as $n) { $n = trim((string)$n); if ($n === '') continue;
            $n = trim(preg_replace('/\s*[|｜].*$/u', '', $n)); $n = trim(preg_replace('/\s*[-–—]\s*(DG|LG|WH)?\s*Inspired.*$/iu', '', $n)); $n = trim(preg_replace('/\s+inspired\s+(perfume|attar|fragrance)\s*$/iu', '', $n)); $n = trim(preg_replace('/\s*\b\d{1,4}\s*ml\b.*$/iu', '', $n));
            if ($n === '') continue; if (!isset($m[$k])) $m[$k] = mb_substr(preg_match('/\p{Ll}/u', $n) ? $n : mb_convert_case($n, MB_CASE_TITLE, 'UTF-8'), 0, 120);      // a name typed in capitals is kept only until a normally written one is found
            if (preg_match('/\p{Ll}/u', $n)) { $m[$k] = mb_substr($n, 0, 120); break; } } } }
    return $m[mb_strtolower(trim($sku))] ?? '';
}
/** MRP of a bottle by its size (the shop's prices; setting sku_bc_mrp = JSON {"10 ml":99,…} changes them without new code). */
function sku_bc_mrp(PDO $pdo): array
{
    $d = ['10 ml' => 99, '20 ml' => 499, '50 ml' => 1199, '100 ml' => 1810, 'Shower Gel' => 0, 'Solid Perfume' => 0, 'Attar' => 0];      // 0 = no MRP printed until it is typed on the page (Label design)
    try { $j = json_decode((string)setting_get($pdo, 'sku_bc_mrp', ''), true); if (is_array($j)) foreach ($d as $k => $v) if (isset($j[$k]) && (int)$j[$k] >= 0 && ((int)$j[$k] > 0 || $v === 0)) $d[$k] = (int)$j[$k]; } catch (Throwable $e) { }
    return $d;
}

/** 🏠 The address (and, for a "Guest", the name) of each 4P-panel order of the dates: [[order id => 'line'], how it was found ('' = nothing), what was looked at, [order id => name]].
 *  The panel's database is not ours and it keeps the address in more than one place, so EVERY likely place is asked, one after the other, each only for the orders still without an address:
 *    1. address columns on the order row itself (address / location / street …, with landmark, city, state, country, pincode);
 *    2. every table with an order-id column and address columns (by the order's id, also by its number without the "4P_");
 *    3. a table the order points to (customerId / addressId / locationId …);
 *    4. every table with a phone column and address columns, by the customer's number (its newest row) — first the number as written, then compared by its last 10 digits.
 *  Read-only. Which tables have what is remembered for a day. (3 Dec: the first version stopped at ONE place and most orders stayed blank.) */
function sku_rx4p_addr(PDO $db, string $tb, string $f, string $t, array $orders): array
{
    $bt = fn($c) => '`' . str_replace('`', '', (string)$c) . '`';
    $strong = fn($c) => (bool)preg_match('/addr|street|locat|house|flat|building/i', (string)$c) && !preg_match('/email|ip_?addr|mac|_?id$/i', (string)$c);
    $extra = fn($c) => (bool)preg_match('/landmark|locality|^area$|city|town|district|^state$|state_?name|province|country|pin_?code|pincode|zip|postal|^pin$/i', (string)$c) && !preg_match('/_?id$/i', (string)$c);
    $rank = fn($c) => $strong($c) ? 0 : (preg_match('/landmark|locality|area/i', $c) ? 1 : (preg_match('/city|town|district/i', $c) ? 2 : (preg_match('/state|province/i', $c) ? 3 : (preg_match('/country/i', $c) ? 4 : 5))));
    $pick = function (array $cols) use ($strong, $extra, $rank) { $a = array_values(array_filter($cols, fn($c) => $strong($c) || $extra($c))); $ns = count(array_filter($a, $strong)); if (!$ns && count($a) < 2) return []; usort($a, fn($x, $y) => $rank($x) <=> $rank($y)); return array_slice($a, 0, 10); };
    $line = function (array $row, array $cols) { $p = []; foreach ($cols as $c) { $v = trim((string)($row[$c] ?? '')); if ($v === '' || $v === '0' || $v === '..' || strcasecmp($v, 'null') === 0) continue; if (!in_array(mb_strtolower($v), array_map('mb_strtolower', $p), true)) $p[] = $v; } return implode(', ', $p); };
    $tail = fn($p) => substr(preg_replace('/\D+/', '', (string)$p), -10);
    $ids = []; $phOf = []; $guest = [];
    foreach ($orders as $o) { $id = (string)($o['id'] ?? ''); if ($id === '') continue; $ids[] = $id; $k = $tail($o['phone'] ?? ''); if (strlen($k) === 10) $phOf[$id] = $k; if (in_array(trim((string)($o['customer'] ?? '')), ['', 'Guest'], true)) $guest[$id] = 1; }
    $ids = array_values(array_unique($ids)); if (!$ids) return [[], '', [], []];
    // ---- which tables have what (kept a day)
    $flag = sys_get_temp_dir() . '/hrms_rx4p_meta_' . md5($tb) . '_v3.json'; $meta = null;
    if (is_file($flag) && filemtime($flag) > time() - 86400) { $j = json_decode((string)@file_get_contents($flag), true); if (is_array($j) && isset($j['cand'])) $meta = $j; }
    if (!$meta) {
        $oc = array_map('strval', $db->query("SHOW COLUMNS FROM " . $bt($tb))->fetchAll(PDO::FETCH_COLUMN)); $meta = ['order_cols' => $oc, 'own' => $pick($oc), 'cand' => [], 'fk' => []];
        $tables = array_values(array_filter(array_map('strval', $db->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN)), fn($x) => strcasecmp($x, $tb) !== 0)); $is4p = (bool)preg_match('/4p/i', $tb);
        usort($tables, fn($a, $b) => ((bool)preg_match('/4p/i', $b) === $is4p) <=> ((bool)preg_match('/4p/i', $a) === $is4p));      // the tables of the same panel first
        foreach (array_slice($tables, 0, 150) as $x) {
            try { $tc = array_map('strval', $db->query("SHOW COLUMNS FROM " . $bt($x))->fetchAll(PDO::FETCH_COLUMN)); } catch (Throwable $e) { continue; } $ac = $pick($tc); if (!$ac) continue;
            $ok = array_values(array_filter($tc, fn($c) => (bool)preg_match('/^order(4p)?_?(id|no|number)$/i', $c)));
            $pk = array_values(array_filter($tc, fn($c) => (bool)preg_match('/customer_?number|phone|mobile|contact_?(no|number)?$|whatsapp|alternate|^alt_?(no|number)$|^number$/i', $c) && !preg_match('/_?id$/i', $c)));
            $nc = array_values(array_filter($tc, fn($c) => function_exists('sales_col_is_name') ? sales_col_is_name($c) : (bool)preg_match('/^(customer_?)?name$/i', $c)));
            $meta['cand'][$x] = ['cols' => $ac, 'okey' => $ok[0] ?? '', 'pkey' => $pk[0] ?? '', 'pkeys' => array_slice($pk, 0, 4), 'has_id' => in_array('id', array_map('strtolower', $tc), true), 'names' => (function () use ($tc, $nc) { $fn = array_values(array_filter($tc, fn($c) => (bool)preg_match('/^first_?name$/i', $c))); $ln = array_values(array_filter($tc, fn($c) => (bool)preg_match('/^last_?name$/i', $c))); return $fn ? array_merge([$fn[0]], $ln ? [$ln[0]] : []) : ($nc ? [$nc[0]] : []); })(), 'all' => array_slice($tc, 0, 30)];
        }
        foreach ($oc as $c) if (preg_match('/^(customer|cust|client|buyer|address|shipping|billing|location|user)_?id$/i', $c)) { $base = strtolower(preg_replace('/_?id$/i', '', $c)); foreach ($meta['cand'] as $x => $m) if (stripos($x, $base) !== false && $m['has_id']) { $meta['fk'][] = ['fk' => $c, 'table' => $x]; break; } }
        // 🔗 two steps: the order points to a table (paymentFormId → paymentform …) and THAT row points to the person (userId / customerId) whose row has the address
        $norm = fn($x) => strtolower(preg_replace('/[^a-z0-9]/i', '', (string)$x)); $meta['hop'] = []; $meta['all_tables'] = array_slice($tables, 0, 150); $meta['linked'] = [];
        foreach ($oc as $c) { if (!preg_match('/^(.+?)_?id$/i', $c, $mm) || strcasecmp($c, 'id') === 0) continue; $base = $norm($mm[1]);
            foreach ($tables as $x) { $nx = $norm($x); if ($nx !== $base && $nx !== $base . 's' && $nx !== $base . '4p') continue;
                try { $tc = array_map('strval', $db->query("SHOW COLUMNS FROM " . $bt($x))->fetchAll(PDO::FETCH_COLUMN)); } catch (Throwable $e) { continue; } if (!in_array('id', array_map('strtolower', $tc), true)) continue;
                $meta['linked'][] = $x . ' (order.' . $c . ') ' . implode(', ', array_slice($tc, 0, 40));
                foreach ($tc as $c2) { if (!preg_match('/^(user|customer|cust|client|buyer|address|location)_?id$/i', $c2, $m2)) continue; $b2 = $norm($m2[1]);
                    foreach ($meta['cand'] as $y => $my) { $ny = $norm($y); if (($ny === $b2 || $ny === $b2 . 's') && $my['has_id']) { $meta['hop'][] = ['fk' => $c, 'mid' => $x, 'fk2' => $c2, 'table' => $y]; break; } } }
                $pk2 = array_values(array_filter($tc, fn($c2) => (bool)preg_match('/customer_?number|phone|mobile|contact_?(no|number)?$|whatsapp|alternate|^alt_?(no|number)$|^number$/i', $c2) && !preg_match('/_?id$/i', $c2)));
                if ($pk2) $meta['midphone'][] = ['fk' => $c, 'mid' => $x, 'pcol' => $pk2[0]];      // … or that row only has ANOTHER number of the person
                break; } }
        @file_put_contents($flag, json_encode($meta));
    }
    $out = []; $names = []; $used = []; $errs = []; $blank = []; $marks = fn(array $a) => implode(',', array_fill(0, count($a), '?'));
    $missing = function () use (&$out, $ids) { return array_values(array_filter($ids, fn($id) => !isset($out[$id]) || $out[$id] === '')); };
    $put = function (string $id, array $row, array $cols, $nameCols, string $src) use (&$out, &$names, &$used, &$blank, $line, $guest) { if (isset($out[$id]) && $out[$id] !== '') return;
        if ($nameCols && isset($guest[$id]) && !isset($names[$id])) { $n = trim(implode(' ', array_filter(array_map(fn($c) => trim((string)($row[$c] ?? '')), (array)$nameCols), fn($v) => $v !== '' && !preg_match('/^\.+$/', $v) && strcasecmp($v, 'null') !== 0))); if ($n !== '') $names[$id] = mb_substr($n, 0, 80); }      // the name is kept even when this row has no address
        $l = $line($row, $cols); if ($l === '') { $blank[$id] = 1; return; } $out[$id] = $l; $used[$src] = ($used[$src] ?? 0) + 1; };
    // 1. the order row
    if (!empty($meta['own'])) { try { $cols = $meta['own']; $q = $db->prepare("SELECT id, " . implode(', ', array_map($bt, $cols)) . " FROM " . $bt($tb) . " WHERE `date` BETWEEN ? AND ? LIMIT 10000"); $q->execute([$f, $t]); foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $put((string)$r['id'], $r, $cols, [], 'order row'); } catch (Throwable $e) { $errs[] = 'order row: ' . $e->getMessage(); } }
    // 2. tables that point to the order
    foreach ($meta['cand'] as $x => $m) { if ($m['okey'] === '' || !($miss = $missing())) continue;
        try { $num = []; foreach ($miss as $id) { $num[$id] = $id; if (preg_match('/(\d+)$/', $id, $mm) && $mm[1] !== $id) $num[$mm[1]] = $id; }      // "4P_175836" and "175836"
            $sel = implode(', ', array_map($bt, array_values(array_unique(array_merge($m['cols'], (array)($m['names'] ?? []))))));
            foreach (array_chunk(array_map('strval', array_keys($num)), 400) as $ch) { $q = $db->prepare("SELECT " . $bt($m['okey']) . " AS __k, $sel FROM " . $bt($x) . " WHERE " . $bt($m['okey']) . " IN (" . $marks($ch) . ")" . ($m['has_id'] ? ' ORDER BY id DESC' : '')); $q->execute($ch); foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) { $id = $num[(string)$r['__k']] ?? ''; if ($id !== '') $put($id, $r, $m['cols'], (array)($m['names'] ?? []), $x . ' by ' . $m['okey']); } }
        } catch (Throwable $e) { $errs[] = $x . ': ' . $e->getMessage(); } }
    // 3. a table the order points to
    foreach ($meta['fk'] as $k) { if (!$missing()) break; $m = $meta['cand'][$k['table']] ?? null; if (!$m) continue;
        try { $sel = implode(', ', array_map(fn($c) => 'x.' . $bt($c), array_values(array_unique(array_merge($m['cols'], (array)($m['names'] ?? [])))))); $q = $db->prepare("SELECT o.id AS __k, $sel FROM " . $bt($tb) . " o JOIN " . $bt($k['table']) . " x ON x.id = o." . $bt($k['fk']) . " WHERE o.`date` BETWEEN ? AND ? LIMIT 10000"); $q->execute([$f, $t]); foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $put((string)$r['__k'], $r, $m['cols'], (array)($m['names'] ?? []), 'order.' . $k['fk'] . ' → ' . $k['table']); }
        catch (Throwable $e) { $errs[] = $k['table'] . ': ' . $e->getMessage(); } }
    // 3b. two steps: order → a table (e.g. the payment form) → the person's row
    foreach ((array)($meta['hop'] ?? []) as $k) { if (!$missing()) break; $m = $meta['cand'][$k['table']] ?? null; if (!$m) continue;
        try { $sel = implode(', ', array_map(fn($c) => 'x.' . $bt($c), array_values(array_unique(array_merge($m['cols'], (array)($m['names'] ?? [])))))); $q = $db->prepare("SELECT o.id AS __k, $sel FROM " . $bt($tb) . " o JOIN " . $bt($k['mid']) . " md ON md.id = o." . $bt($k['fk']) . " JOIN " . $bt($k['table']) . " x ON x.id = md." . $bt($k['fk2']) . " WHERE o.`date` BETWEEN ? AND ? LIMIT 10000"); $q->execute([$f, $t]); foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $put((string)$r['__k'], $r, $m['cols'], (array)($m['names'] ?? []), 'order.' . $k['fk'] . ' → ' . $k['mid'] . '.' . $k['fk2'] . ' → ' . $k['table']); }
        catch (Throwable $e) { $errs[] = $k['mid'] . ' → ' . $k['table'] . ': ' . $e->getMessage(); } }
    // 3c. the linked row gives another number of the same person: it is tried in the phone look-up below as well
    $alt = [];      // order id => [other numbers]
    foreach ((array)($meta['midphone'] ?? []) as $k) { try { $q = $db->prepare("SELECT o.id AS __k, md." . $bt($k['pcol']) . " AS __p FROM " . $bt($tb) . " o JOIN " . $bt($k['mid']) . " md ON md.id = o." . $bt($k['fk']) . " WHERE o.`date` BETWEEN ? AND ? LIMIT 10000"); $q->execute([$f, $t]); foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) { $p2 = $tail($r['__p']); if (strlen($p2) === 10) $alt[(string)$r['__k']][] = $p2; } } catch (Throwable $e) { $errs[] = $k['mid'] . ' phone: ' . $e->getMessage(); } }
    // 4. by the customer's number: as written first, then by the last 10 digits
    foreach ([false, true] as $loose) foreach ($meta['cand'] as $x => $m) foreach ((array)($m['pkeys'] ?? [$m['pkey']]) as $pkc) { if ($pkc === '' || !($miss = $missing())) continue; $m['pkey'] = $pkc;      // every phone column of the table (mobileNumber, alternateNumber …)
        $by = []; foreach ($miss as $id) { if (isset($phOf[$id])) $by[$phOf[$id]][] = $id; foreach ($alt[$id] ?? [] as $p2) $by[$p2][] = $id; } if (!$by) break 3;
        try { $sel = implode(', ', array_map($bt, array_values(array_unique(array_merge($m['cols'], (array)($m['names'] ?? [])))))); $pc = $bt($m['pkey']); $ord = $m['has_id'] ? ' ORDER BY id DESC' : '';
            if ($loose) { if ((int)$db->query("SELECT COUNT(*) FROM " . $bt($x))->fetchColumn() > 3000000) continue; $expr = "RIGHT(REPLACE(REPLACE(REPLACE(REPLACE($pc, ' ', ''), '-', ''), '+', ''), '.', ''), 10)"; $lists = array_chunk(array_map('strval', array_keys($by)), 400); }
            else { $v = []; foreach (array_keys($by) as $k) { $k = (string)$k; array_push($v, $k, '91' . $k, '+91' . $k, '0' . $k, '+91 ' . $k, '91 ' . $k); } $expr = $pc; $lists = array_chunk($v, 480); }
            foreach ($lists as $ch) { $q = $db->prepare("SELECT $pc AS __k, $sel FROM " . $bt($x) . " WHERE $expr IN (" . $marks($ch) . ")$ord"); $q->execute($ch); foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) foreach ($by[$tail($r['__k'])] ?? [] as $id) $put($id, $r, $m['cols'], (array)($m['names'] ?? []), $x . ' by ' . $m['pkey'] . ($loose ? ' (last 10 digits)' : '')); }      // newest row first: the newest address of a number is the one kept
        } catch (Throwable $e) { $errs[] = $x . ': ' . $e->getMessage(); } }
    // 5. the number is in the person's row with OTHER signs around it (a number pasted from WhatsApp carries unseen marks; two numbers in one box; a line break):
    //    every sign that is not a digit is taken away before comparing. Only for the orders still without an address. (owner, 3 Dec: 24 of 38 orders stayed blank.)
    foreach ($meta['cand'] as $x => $m) foreach ((array)($m['pkeys'] ?? [$m['pkey']]) as $pkc) { if ($pkc === '' || !($miss = $missing())) continue;
        $by = []; foreach ($miss as $id) { if (isset($phOf[$id])) $by[$phOf[$id]][] = $id; foreach ($alt[$id] ?? [] as $p2) $by[$p2][] = $id; } if (!$by || count($by) > 600) break 2;
        try { if ((int)$db->query("SELECT COUNT(*) FROM " . $bt($x))->fetchColumn() > 3000000) continue;
            $sel = implode(', ', array_map($bt, array_values(array_unique(array_merge($m['cols'], (array)($m['names'] ?? [])))))); $pc = $bt($pkc); $ord = $m['has_id'] ? ' ORDER BY id DESC' : ''; $keys = array_map('strval', array_keys($by)); $rows = [];
            try { foreach (array_chunk($keys, 300) as $ch) { $q = $db->prepare("SELECT $pc AS __k, $sel FROM " . $bt($x) . " WHERE RIGHT(REGEXP_REPLACE($pc, '[^0-9]', ''), 10) IN (" . $marks($ch) . ")$ord"); $q->execute($ch); foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $rows[] = $r; } }
            catch (Throwable $e) { $rows = []; }      // an old database without REGEXP_REPLACE: the plain search below still runs
            foreach (array_chunk($keys, 40) as $ch) { $q = $db->prepare("SELECT $pc AS __k, $sel FROM " . $bt($x) . " WHERE " . implode(' OR ', array_fill(0, count($ch), "$pc LIKE ?")) . $ord); $q->execute(array_map(fn($k) => '%' . $k . '%', $ch)); foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $rows[] = $r; }      // the number anywhere in the box ("98… / 93…")
            foreach ($rows as $r) { $dg = preg_replace('/\D+/', '', (string)$r['__k']); if (strlen($dg) < 10) continue; foreach ($by as $key => $idl) if (strpos($dg, (string)$key) !== false) foreach ($idl as $id) $put($id, $r, $m['cols'], (array)($m['names'] ?? []), $x . ' by ' . $pkc . ' (digits only)'); }
        } catch (Throwable $e) { $errs[] = $x . ' digits: ' . $e->getMessage(); } }
    $left = count($missing()); $how = []; foreach ($used as $src => $n) $how[] = $src . ' (' . $n . ')';
    $diag = ($left > 0 || !$out) ? ['orders' => count($ids), 'without_address' => $left, 'person_found_but_address_empty' => count(array_intersect($missing(), array_map('strval', array_keys($blank)))), 'linked' => (array)($meta['linked'] ?? []), 'all_tables' => (array)($meta['all_tables'] ?? []), 'order_columns' => array_slice($meta['order_cols'], 0, 60), 'tables' => array_map(fn($x, $m) => $x . ' [order key: ' . ($m['okey'] ?: '-') . ', phone: ' . ($m['pkey'] ?: '-') . '] ' . implode(', ', $m['all']), array_keys($meta['cand']), array_values($meta['cand'])), 'errors' => $errs] : [];
    return [$out, implode(' · ', $how), $diag, $names];
}

function sku_route(PDO $pdo, string $action): void
{
    $auth = require_auth(); $role = (string)($auth['role'] ?? '');
    if ($action === 'sku.access') json_response(['ok' => sku_can($pdo, $auth)]);
    if (!sku_can($pdo, $auth)) json_response(['error' => 'The SKU sheet is for Admin, HR, Dispatch, the Admin department, Sales Heads and roles with the Orders page.'], 403);
    if ($action === 'sku.sheet') {
        $day = (string)($_GET['day'] ?? ''); if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) $day = gmdate('Y-m-d', time() + 19800);      // today, India time (12 AM to 12 AM)
        if (!sku_list()) json_response(['error' => 'The SKU list is empty. Upload the SKU file (SKU · original name · shop name) on this page.'], 422);
        @set_time_limit(180); json_response(sku_sheet($pdo, $day) + ['today' => gmdate('Y-m-d', time() + 19800)]);
    }
    if ($action === 'sku.chain') {
        $f = (string)($_GET['from'] ?? ''); $t = (string)($_GET['to'] ?? ''); if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $f)) $f = gmdate('Y-m-d', time() + 19800); if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $t) || $t < $f) $t = $f;
        if ((strtotime($t) - strtotime($f)) / 86400 > 62) json_response(['error' => 'Pick at most 62 days.'], 422);
        $noon = !empty($_GET['noon']); if ($noon) $t = $f;
        @set_time_limit(240); json_response(sku_chain($pdo, $f, $t, $noon));
    }
    // ---------------------------------------------------------------- 🏷 barcodes for the bottles / chains of ONLINE orders (not Store stock)
    if (strpos($action, 'sku.bc_') === 0) {
        if (!sku_bc_table($pdo)) json_response(['error' => 'The barcode table could not be made (database rights).'], 500);
        $today = gmdate('Y-m-d', time() + 19800); $by = (string)($auth['name'] ?? ($auth['username'] ?? '')); $in = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' ? json_input() : $_GET;
        $day = (string)($in['day'] ?? ''); if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) $day = $today;
        $out = function (array $r) { $tm = (string)$r['kind'] !== 'chain' && (string)($r['sku'] ?? '') !== '' ? sku_bc_tm_name((string)$r['sku']) : ''; return ['code' => (string)$r['code'], 'kind' => (string)$r['kind'], 'name' => $tm !== '' ? $tm : (string)$r['name'], 'size' => (string)$r['size'], 'mrp' => (int)$r['mrp'], 'batch' => (string)$r['batch'], 'mfg' => (string)$r['mfg'], 'exp' => (string)$r['exp']]; };
        if ($action === 'sku.bc_state') {      // how many labels of the day are made already, per perfume + size and per chain
            $m = []; $c = []; $q = $pdo->prepare("SELECT kind, sku, name, size, COUNT(*) n FROM sku_bc WHERE day = ? AND kind IN ('bottle', 'chain') GROUP BY kind, sku, name, size"); $q->execute([$day]);
            foreach ($q->fetchAll() as $r) { if ($r['kind'] === 'chain') $c[mb_strtolower((string)$r['name'])] = (int)$r['n']; else { $k0 = (string)$r['sku'] . '|' . (string)$r['size']; $m[$k0] = ($m[$k0] ?? 0) + (int)$r['n']; } }
            json_response(['day' => $day, 'made' => (object)$m, 'made_chain' => (object)$c, 'mrp' => sku_bc_mrp($pdo)]);
        }
        if ($action === 'sku.bc_labels') {     // every label of the day again (same numbers), for a reprint
            $k = (string)($in['kind'] ?? ''); $w = $k === 'chain' ? "kind = 'chain'" : ($k === 'manual' ? "kind = 'manual'" : "kind = 'bottle'");
            $q = $pdo->prepare("SELECT * FROM sku_bc WHERE day = ? AND $w ORDER BY code LIMIT 6000"); $q->execute([$day]); json_response(['labels' => array_map($out, $q->fetchAll())]);
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_response(['error' => 'Method not allowed.'], 405);
        if ($action === 'sku.bc_mrp_save') {      // MRP of Shower Gel / Solid Perfume, typed on the page
            if (!in_array($role, ['Admin', 'HR'], true)) json_response(['error' => 'Only Admin / HR can change the MRP.'], 403);
            $j = json_decode((string)setting_get($pdo, 'sku_bc_mrp', ''), true); if (!is_array($j)) $j = [];
            foreach (['Shower Gel', 'Solid Perfume'] as $k) if (isset($in[$k])) $j[$k] = max(0, min(99999, (int)$in[$k]));
            setting_set($pdo, 'sku_bc_mrp', json_encode($j)); json_response(['ok' => true, 'mrp' => sku_bc_mrp($pdo)]);
        }
        $mrp = sku_bc_mrp($pdo);
        if ($action === 'sku.bc_make' || $action === 'sku.bc_manual') {
            $kind = $action === 'sku.bc_manual' ? 'manual' : ((string)($in['kind'] ?? '') === 'chain' ? 'chain' : 'bottle'); if ($kind === 'manual') $day = $today;
            $items = []; foreach ((array)($in['items'] ?? []) as $it) { if (!is_array($it)) continue; $nm = mb_substr(trim((string)($it['name'] ?? '')), 0, 120); $n = (int)($it['n'] ?? 0); if ($nm === '' || $n < 1) continue;
                $sz = $kind === 'chain' ? 'Chain' : (string)($it['size'] ?? ''); if ($kind !== 'chain' && !isset($mrp[$sz])) json_response(['error' => 'Unknown size: ' . $sz], 422);
                $items[] = ['sku' => mb_substr(trim((string)($it['sku'] ?? '')), 0, 20), 'name' => $nm, 'size' => $sz, 'n' => min(3000, $n), 'mrp' => $kind === 'chain' ? max(0, (int)round((float)($it['mrp'] ?? 0))) : (int)$mrp[$sz]]; }
            if (!$items) json_response(['error' => 'Nothing to make.'], 422);
            if ($kind === 'manual' && array_sum(array_column($items, 'n')) > 500) json_response(['error' => 'At most 500 labels at once.'], 422);
            if (!(int)$pdo->query("SELECT GET_LOCK('sku_bc_make', 20)")->fetchColumn()) json_response(['error' => 'Somebody else is making barcodes right now. Try again in a moment.'], 409);
            try {
                $lo = $kind === 'chain' ? 60000000 : 50000000; $q = $pdo->prepare("SELECT COALESCE(MAX(code), ?) FROM sku_bc WHERE code > ? AND code < ?"); $q->execute([$lo, $lo, $lo + 10000000]); $next = (int)$q->fetchColumn() + 1;
                $mfg = $day; $expOf = fn(string $sz) => date('Y-m-d', strtotime($day . (in_array($sz, ['Shower Gel', 'Solid Perfume'], true) ? ' +2 years' : ' +3 years'))); $exp = $expOf(''); $batch = 'TM' . date('dmy', strtotime($day));      // owner, 28 Nov: the batch starts with TM (was B / C)      // owner, 26 Nov: perfume 3 years, shower gel / solid perfume 2 years (labels made before this keep the date printed on them)
                $have = $pdo->prepare("SELECT COUNT(*) FROM sku_bc WHERE day = ? AND kind = ? AND sku = ? AND name = ? AND size = ?"); $haveSku = $pdo->prepare("SELECT COUNT(*) FROM sku_bc WHERE day = ? AND kind = ? AND sku = ? AND size = ?");      // a bottle is known by its SKU + size (its printed name changed from the original to the TM name on 28 Nov)
                $ins = $pdo->prepare("INSERT INTO sku_bc (code, kind, day, sku, name, size, mrp, batch, mfg, exp, by_name, at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())"); $new = []; $pdo->beginTransaction();
                foreach ($items as $it) {
                    $need = $it['n']; if ($kind !== 'manual') { if ($kind === 'bottle' && $it['sku'] !== '') { $haveSku->execute([$day, $kind, $it['sku'], $it['size']]); $got = (int)$haveSku->fetchColumn(); } else { $have->execute([$day, $kind, $it['sku'], $it['name'], $it['size']]); $got = (int)$have->fetchColumn(); } $need = max(0, $it['n'] - $got); }
                    if ($kind !== 'chain' && $it['sku'] !== '') { $tmn = sku_bc_tm_name($it['sku']); if ($tmn !== '') $it['name'] = $tmn; }      // the TM name is what is saved and printed      // 'n' = how many the day has in all: only the missing ones are made, so nothing is ever made twice
                    for ($i = 0; $i < $need; $i++) { if (count($new) >= 6000) break 2; $ex1 = $expOf($it['size']); $ins->execute([$next, $kind, $day, $it['sku'], $it['name'], $it['size'], $it['mrp'], $batch, $mfg, $ex1, $by]); $new[] = ['code' => $next, 'kind' => $kind, 'sku' => $it['sku'], 'name' => $it['name'], 'size' => $it['size'], 'mrp' => $it['mrp'], 'batch' => $batch, 'mfg' => $mfg, 'exp' => $ex1]; $next++; }
                }
                $pdo->commit();
            } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); try { $pdo->query("SELECT RELEASE_LOCK('sku_bc_make')"); } catch (Throwable $e2) { } json_response(['error' => 'The barcodes could not be saved: ' . $e->getMessage()], 500); }
            try { $pdo->query("SELECT RELEASE_LOCK('sku_bc_make')"); } catch (Throwable $e) { }
            json_response(['ok' => true, 'made' => count($new), 'labels' => array_map($out, $new)]);
        }
        json_response(['error' => 'Unknown action.'], 404);
    }
    // ---------------------------------------------------------------- ↩ Return & Exchange orders = the orders of the 4P panel (MySales 4P), by date (owner, 3 Dec)
    if ($action === 'sku.rx4p') {
        $today = gmdate('Y-m-d', time() + 19800); $f = (string)($_GET['from'] ?? ''); $t = (string)($_GET['to'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $f)) $f = $today; if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $t) || $t < $f) $t = $f;
        if ((strtotime($t) - strtotime($f)) / 86400 > 92) json_response(['error' => 'Pick at most 3 months.'], 422);
        $cs = function_exists('custom_stores') ? (custom_stores()['mysales4p'] ?? null) : null; if (!$cs || !function_exists('fetch_custom_store')) json_response(['error' => 'The 4P panel is not set up in the HRMS.'], 500);
        @set_time_limit(90); $res = fetch_custom_store($cs, $f, $t); if (isset($res['error'])) json_response(['error' => (string)$res['error']], 502);
        // 🏠 the customer's address (owner, 3 Dec: "without the address nothing can be done"). The panel shows it under "Location"; where it is stored is found by sku_rx4p_addr().
        $addr = []; $addrHow = ''; $diag = []; $nm4 = [];
        try { $db = function_exists('sales_db') ? sales_db() : null; if ($db) [$addr, $addrHow, $diag, $nm4] = sku_rx4p_addr($db, str_replace('`', '', (string)$cs['table']), $f, $t, (array)($res['orders'] ?? [])); }
        catch (Throwable $e) { error_log('rx4p address: ' . $e->getMessage()); $diag = ['error' => $e->getMessage()]; }
        $rows = []; $sum = 0.0; $pcs = 0;
        foreach ((array)($res['orders'] ?? []) as $o) {
            $at = (string)($o['created_at'] ?? ''); $tot = (float)($o['total'] ?? 0); $sum += $tot; $pcs += (int)($o['items'] ?? 0);
            $rows[] = ['order' => (string)($o['order_name'] ?? ''), 'date' => (string)($o['biz_date'] ?? ''), 'time' => preg_match('/T(\d\d:\d\d)/', $at, $m) ? $m[1] : '', 'customer' => (string)(($nm4[(string)($o['id'] ?? '')] ?? '') ?: ($o['customer'] ?? '')), 'phone' => (string)($o['phone'] ?? ''), 'address' => (string)($addr[(string)($o['id'] ?? '')] ?? ''),
                'qty' => (int)($o['items'] ?? 0), 'total' => round($tot, 2), 'payment' => (string)($o['financial_status'] ?? ''), 'paid' => $o['paid'] ?? null, 'cod' => $o['outstanding'] ?? null, 'status' => (string)($o['fulfillment_status'] ?? ''), 'salesman' => (string)($o['panel_salesman'] ?? '')];
        }
        json_response(['from' => $f, 'to' => $t, 'rows' => $rows, 'count' => count($rows), 'pieces' => $pcs, 'amount' => round($sum, 2), 'addr_cols' => $addrHow !== '' ? [$addrHow] : [], 'addr_how' => $addrHow, 'cols' => $diag]);
    }
    // 🔎 WHERE does the 4P panel keep the details of ONE order? (Admin / HR; owner, 3 Dec: 24 of 38 orders had no address and the place could not be guessed.)
    //    The order's id, its number without "4P_" and the customer's mobile number are searched in EVERY table of the panel; each hit comes back with its table, the columns that matched
    //    and the row (long values cut). Read-only, one order at a time, each table gets at most 8 seconds.
    if ($action === 'sku.rx4p_probe') {
        if (!in_array($role, ['Admin', 'HR'], true)) json_response(['error' => 'Only Admin / HR can run this check.'], 403);
        $id = trim((string)($_GET['order'] ?? '')); $id = ltrim($id, '#'); if ($id === '' || strlen($id) > 40) json_response(['error' => 'Type one order id, e.g. 4P_175835'], 422);
        $cs = function_exists('custom_stores') ? (custom_stores()['mysales4p'] ?? null) : null; $db = function_exists('sales_db') ? sales_db() : null; if (!$cs || !$db) json_response(['error' => 'The 4P panel database cannot be reached.'], 502);
        @set_time_limit(120); $tb = str_replace('`', '', (string)$cs['table']); $bt = fn($c) => '`' . str_replace('`', '', (string)$c) . '`'; $cut = fn($v) => $v === null ? null : mb_substr((string)$v, 0, 90);
        $q = $db->prepare("SELECT * FROM " . $bt($tb) . " WHERE id = ? LIMIT 1"); $q->execute([$id]); $ord = $q->fetch(PDO::FETCH_ASSOC); if (!$ord) json_response(['error' => 'No 4P order with the id ' . $id], 404);
        $ph = substr(preg_replace('/\D+/', '', (string)($ord['customerNumber'] ?? '')), -10); $num = preg_match('/(\d{4,})$/', $id, $m) ? $m[1] : '';
        $terms = array_values(array_unique(array_filter([$id, $num, strlen($ph) === 10 ? $ph : '', strlen((string)($ord['paymentFormId'] ?? '')) >= 4 ? (string)$ord['paymentFormId'] : '']))); $hits = []; $skipped = []; $t0 = microtime(true);
        $extra = array_slice(array_values(array_filter(array_map('trim', explode(',', (string)($_GET['extra'] ?? ''))), fn($v) => mb_strlen($v) >= 4 && mb_strlen($v) <= 40)), 0, 3);
        // every table of the panel's own database, then of any OTHER database this login can read (the payment form the order points to has no table in the panel's database)
        $dbs = []; try { $cur = (string)$db->query("SELECT DATABASE()")->fetchColumn(); foreach (array_map('strval', $db->query("SHOW DATABASES")->fetchAll(PDO::FETCH_COLUMN)) as $d) if (!in_array(strtolower($d), ['information_schema', 'mysql', 'performance_schema', 'sys'], true)) $dbs[] = $d; usort($dbs, fn($a, $b) => ($b === $cur) <=> ($a === $cur)); } catch (Throwable $e) { $cur = ''; $dbs = ['']; }
        if (!$dbs) $dbs = [''];
        foreach (array_slice($dbs, 0, 8) as $d) {
            $pre = $d !== '' ? $bt($d) . '.' : '';
            try { $tabs = array_map('strval', $db->query("SHOW TABLES" . ($d !== '' ? ' FROM ' . $bt($d) : ''))->fetchAll(PDO::FETCH_COLUMN)); } catch (Throwable $e) { $skipped[] = $d . ' (cannot list)'; continue; }
            foreach ($tabs as $x) {
                $label = ($d !== '' && $d !== $cur ? $d . '.' : '') . $x;
                if (microtime(true) - $t0 > 80) { $skipped[] = $label; continue; }
                try { $cols = []; foreach ($db->query("SHOW COLUMNS FROM " . $pre . $bt($x))->fetchAll(PDO::FETCH_ASSOC) as $c) if (preg_match('/char|text|int|decimal|json|enum/i', (string)$c['Type'])) $cols[] = (string)$c['Field']; $cols = array_slice($cols, 0, 45); if (!$cols) continue;
                    $sets = strlen($ph) === 10 ? [[$ph], array_values(array_diff($terms, [$ph]))] : [$terms]; $seenRow = [];      // the customer's number FIRST and alone: a table with many other hits cannot hide it (3 Dec: the 3 rows of `user` were all other people)
                    foreach ($sets as $set) { if (!$set) continue; $w = []; $a = []; foreach ($cols as $c) foreach ($set as $tm) { $w[] = 'CAST(' . $bt($c) . ' AS CHAR) LIKE ?'; $a[] = '%' . $tm . '%'; }
                        try { $st = $db->prepare("SELECT /*+ MAX_EXECUTION_TIME(8000) */ * FROM " . $pre . $bt($x) . " WHERE " . implode(' OR ', $w) . " LIMIT 3"); $st->execute($a); } catch (Throwable $e) { $st = $db->prepare("SELECT * FROM " . $pre . $bt($x) . " WHERE " . implode(' OR ', $w) . " LIMIT 3"); $st->execute($a); }
                        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $sig = md5(json_encode($r)); if (isset($seenRow[$sig])) continue; $seenRow[$sig] = 1; $mc = []; foreach ($r as $c => $v) foreach ($terms as $tm) if ($v !== null && stripos((string)$v, $tm) !== false) $mc[] = $c . ' has ' . $tm; $hits[] = ['table' => $label, 'matched' => array_values(array_unique($mc)), 'row' => array_map($cut, $r)]; } }
                    foreach ($extra as $ex) {      // a NAME (the one the panel shows for this order): "Shubham Rajput" is found also when it is split over firstName + lastName
                        $cc = "CONCAT_WS(' ', " . implode(', ', array_map(fn($c) => 'CAST(' . $bt($c) . ' AS CHAR)', $cols)) . ")"; $st = $db->prepare("SELECT * FROM " . $pre . $bt($x) . " WHERE $cc LIKE ? LIMIT 8"); $st->execute(['%' . preg_replace('/\s+/', '%', $ex) . '%']);
                        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $sig = md5(json_encode($r)); if (isset($seenRow[$sig])) continue; $seenRow[$sig] = 1; $hits[] = ['table' => $label, 'matched' => ['row has ' . $ex], 'row' => array_map($cut, $r)]; } }
                } catch (Throwable $e) { $skipped[] = $label . ' (' . mb_substr($e->getMessage(), 0, 60) . ')'; }
            }
        }
        json_response(['order' => array_map($cut, $ord), 'searched_for' => array_merge($terms, $extra), 'databases' => $dbs, 'hits' => $hits, 'skipped' => $skipped, 'seconds' => round(microtime(true) - $t0, 1)]);
    }
    if ($action === 'sku.list') json_response(['rows' => sku_list(), 'custom' => sku_list_file() !== '']);
    if ($action === 'sku.list_save') {
        if (!in_array($role, ['Admin', 'HR'], true)) json_response(['error' => 'Only Admin / HR can replace the SKU list.'], 403);
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_response(['error' => 'Method not allowed.'], 405);
        $rows = []; $seen = [];
        foreach ((array)(json_input()['rows'] ?? []) as $r) { if (!is_array($r)) continue; $s = trim((string)($r[0] ?? '')); if ($s === '' || isset($seen[mb_strtolower($s)]) || preg_match('/^sku$/i', $s)) continue; $seen[mb_strtolower($s)] = 1; $rows[] = [mb_substr($s, 0, 20), mb_substr(trim((string)($r[1] ?? '')), 0, 160), mb_substr(trim((string)($r[2] ?? '')), 0, 800)]; }
        if (count($rows) < 5) json_response(['error' => 'That file has fewer than 5 SKUs. The first three columns must be: SKU · original name · shop name.'], 422);
        if (count($rows) > 5000) json_response(['error' => 'At most 5,000 SKUs.'], 422);
        $dir = __DIR__ . '/uploads'; if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $old = sku_list_file(); $name = 'skul_' . bin2hex(random_bytes(12)) . '.json';
        if (@file_put_contents($dir . '/' . $name, json_encode($rows, JSON_UNESCAPED_UNICODE), LOCK_EX) === false) json_response(['error' => 'The server could not save the file (uploads folder not writable).'], 500);
        setting_set($pdo, 'sku_list_file', $name); if ($old !== '' && is_file($old)) @unlink($old);
        json_response(['ok' => true, 'message' => count($rows) . ' SKUs saved.', 'count' => count($rows)]);
    }
    json_response(['error' => 'Unknown action.'], 404);
}

}
