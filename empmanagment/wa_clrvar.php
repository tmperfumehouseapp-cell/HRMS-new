<?php
/**
 * wa_clrvar.php — 🚨 CLEARANCE VARIANTS (owner, 30 Nov 2026: "change ALL the messages again: the season stays, and add 15-20 words like stock clearance / clear-out; send everything to approval").
 * The AI budget is used up, so this is made by rule, not by Claude: the best-used MARKETING messages (one blank {{1}}, quick-reply buttons only) get a CLEARANCE twin, named tmph_clr_v<id>:
 *     🚨 *<one of 20 clearance words, rotating>* 🚨      (STOCK CLEARANCE, CLEAR-OUT SALE, MEGA CLEARANCE SALE, WINTER CLEARANCE, MONTH-END CLEARANCE ...)
 *     <the season line: Winter + shaadi / the occasion of these days>
 *     <the old message as it is: its photo, its price, its words>
 *     buttons: Haan, order karo / Dusra size dikhao
 * The name tmph_clr_ is the existing clearance hook: the Cold funnel, Lineup and After-Order send these ONLY while the stock clearance is on (wa_clr_on) and first, and never otherwise.
 * No price, number or promise is invented: only the old message's own. At most wa_clrvar_max (40) twins, 3 a round. Off: wa_clrvar_on = 0.
 */
if (!function_exists('wcl_words')) {
    function wcl_words(): array
    {
        return ['STOCK CLEARANCE', 'CLEAR-OUT SALE', 'CLEARANCE OFFER', 'MEGA CLEARANCE SALE', 'WINTER CLEARANCE', 'MONTH-END CLEARANCE', 'FINAL CLEARANCE', 'STOCK MUST GO', 'LAST FEW PIECES', 'LIMITED STOCK CLEARANCE',
            'BIG CLEARANCE DEAL', 'CLEAR-OUT DEAL', 'BUMPER CLEARANCE', 'FLASH CLEARANCE', 'CLEAR-OUT SPECIAL', 'CLEARANCE DHAMAKA', 'GRAB BEFORE IT IS GONE', 'HURRY, STOCK IS LIMITED', 'SELECTED PERFUMES CLEARANCE', 'END-OF-SEASON CLEARANCE'];
    }
    function wcl_season_line(): string
    {
        try { if (!function_exists('wocc_active') && is_file(__DIR__ . '/wa_occasion.php')) require_once __DIR__ . '/wa_occasion.php'; if (function_exists('wocc_active')) { $o = wocc_active(); if ($o) { $x = reset($o); return $x['e'] . ' ' . $x['t'] . ' special'; } } } catch (Throwable $e) { }
        $m = (int)date('n'); if ($m === 11 || $m === 12 || $m === 1 || $m === 2) return '❄️ Winter + 💍 shaadi season special'; if ($m >= 3 && $m <= 6) return '☀️ Summer season special'; return '🌧️ Season special';
    }
    /** The body of the clearance twin of $body (pure: no database). '' = this message is not suitable. */
    function wcl_body(string $body, int $seed): string
    {
        $b = trim($body); if ($b === '' || preg_match('/clearance|clear-out|clear out/i', $b) || preg_match('/black friday/i', $b)) return '';
        preg_match_all('/\{\{(\d+)\}\}/', $b, $vm); $v = array_values(array_unique(array_map('intval', $vm[1]))); if ($v !== [1]) return '';
        $w = wcl_words(); $word = $w[abs($seed) % count($w)]; $season = wcl_season_line();
        $n = "🚨 *" . $word . "* 🚨\n\n" . $season . "\n\n" . $b;
        if (function_exists('wa_space_body')) $n = wa_space_body($n);
        return mb_strlen($n) > 1000 ? '' : $n;
    }
    /** One round: up to $max twins. Returns how many were made. */
    function wcl_tick(PDO $pdo, array $wabas, array &$budget, int $max = 3): int
    {
        if ((string)setting_get($pdo, 'wa_clrvar_on', '1') === '0') return 0;
        foreach (['wa_tpl_clean', 'wa_tpl_insert', 'wa_tpl_row', 'wa_tpl_media_check', 'wa_btn_two'] as $f) if (!function_exists($f)) return 0;
        $done = json_decode((string)setting_get($pdo, 'wa_clrvar_done', '{}'), true); if (!is_array($done)) $done = [];
        $cap = max(0, (int)setting_get($pdo, 'wa_clrvar_max', '40')); if (count(array_filter($done, function ($v) { return $v > 0; })) >= $cap) return 0;
        $ok = []; try { foreach ($pdo->query("SELECT DISTINCT tpl_id FROM wa_tpl_waba WHERE UPPER(status) = 'APPROVED'")->fetchAll(PDO::FETCH_COLUMN) as $x) $ok[(int)$x] = true; } catch (Throwable $e) { return 0; }
        try { $rows = $pdo->query("SELECT id FROM wa_templates WHERE UPPER(category) = 'MARKETING' AND name NOT LIKE 'tmph\\_clr\\_%' AND name NOT LIKE 'tmph\\_bf\\_%' AND body NOT LIKE '%{{2}}%' ORDER BY used DESC, id DESC LIMIT 400")->fetchAll(PDO::FETCH_COLUMN); } catch (Throwable $e) { return 0; }
        $made = 0;
        foreach ($rows as $id) {
            $id = (int)$id; if ($made >= $max || $budget['left'] < max(1, count($wabas))) break; if (isset($done[$id]) || !isset($ok[$id])) continue;
            $row = wa_tpl_row($pdo, $id); if (!$row) { $done[$id] = -1; continue; } $x = is_array($row['extra'] ?? null) ? $row['extra'] : [];
            if (!empty($x['util_pool']) || !empty($x['utility_of']) || !empty($x['unsupported']) || !empty($x['clr_of'])) { $done[$id] = -1; continue; }
            $bt = (array)($row['buttons'] ?? []); $only = true; foreach ($bt as $b) if (strtoupper((string)($b['type'] ?? '')) !== 'QUICK_REPLY') $only = false; if (!$only) { $done[$id] = -1; continue; }
            $nb = wcl_body((string)$row['body'], $id); if ($nb === '') { $done[$id] = -1; continue; }
            $name = 'tmph_clr_v' . $id; $d = $row; unset($d['id']); $d['name'] = $name; $d['category'] = 'MARKETING'; $d['body'] = $nb; $d['buttons'] = wa_btn_two(); $d['examples'] = $row['examples'] ?? [];
            [$cd, $err] = wa_tpl_clean($d); if ($err === '') $err = wa_tpl_media_check($pdo, $cd); if ($err !== '') { $done[$id] = -1; continue; }
            $cd['extra'] = array_merge(is_array($cd['extra']) ? $cd['extra'] : [], ['clr_of' => $id]);
            try { $nid = wa_tpl_insert($pdo, $cd, 0, (string)($row['purpose'] ?? ''), 'Clearance variant of #' . $id . ' (owner 30 Nov 2026)'); } catch (Throwable $e) { $done[$id] = -1; continue; } $nrow = wa_tpl_row($pdo, $nid); if (!$nrow) { $done[$id] = -1; continue; }
            $made++; $done[$id] = $nid; foreach ($wabas as $w) { if (function_exists('wa_tpl_try_create')) wa_tpl_try_create($pdo, $nrow, $w, $budget); }
        }
        setting_set($pdo, 'wa_clrvar_done', json_encode($done)); if ($made && function_exists('wa_log')) wa_log($pdo, 'template', true, 'Clearance variants: ' . $made . ' made and sent to Meta (' . count(array_filter($done, function ($v) { return $v > 0; })) . ' in all)');
        return $made;
    }
}

/**
 * wa_clrvar.php, part 2 — "SIX-POINT TWINS" (owner, 2 Dec 2026: "find the engine's blocker and start the photo messages; you have my full permission, solve the issues and send").
 * The restyle engine only works on its own 93 targets (almost all done); the 300 messages that Cold / After-Order / Lineup really send without the six points were outside its list.
 * So, by rule (no AI): of the best-used MARKETING messages (one blank {{1}}, quick-reply buttons only) a twin named <name>_g6 is made with the six points:
 *   photo in the header (the bottle photo, media library wa_g6_photo = 39, unless the message has a photo already) · the two buttons · spacing · emoji · excitement (🔥) ·
 *   an order question at the end (+ a "khaas combo" hook) · the season line. The price stays what the old message says; a stock-clearance headline is NOT added (that is wcl_tick's job, and only while it is on).
 * The Cold funnel picks them up by the name (tmph_cp_ / tmph_new_ / tmph_ord_ / tmph_style_ prefix), After-Order and the learning compare them with the original. At most 4 a round, wa_g6_max (300) in all. Off: wa_g6_on = 0.
 */
if (!function_exists('wg6_body')) {
    function wg6_body(string $body): string
    {
        $b = trim($body); if ($b === '' || preg_match('/black\s*friday/iu', $b)) return '';
        preg_match_all('/\{\{(\d+)\}\}/', $b, $vm); if (array_values(array_unique(array_map('intval', $vm[1]))) !== [1]) return '';
        if (!preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B50}]/u', $b)) $b = "🎁 " . $b;
        if (strpos($b, "\n\n") === false) $b = function_exists('wa_space_body') ? wa_space_body($b) : preg_replace('/\n+/', "\n\n", $b);
        if (!preg_match('/(winter|shaadi|wedding|christmas|new year|season|festival|diwali|weekend)/iu', $b)) { $b = rtrim($b) . "\n\n" . (function_exists('wcl_season_line') ? wcl_season_line() : '❄️ Winter + 💍 shaadi season special'); }
        if (!preg_match('/\?\s*[^\w]*$/u', $b) || !preg_match('/(naya|nayi|naye|khaas|special|combo|offer|deal|sirf|flat|aaj hi|abhi order|jaldi|surprise|₹)/iu', $b)) { $b = rtrim($b) . "\n\n🔥 Aaj ka khaas combo ready he, order bana dein ? 👇"; }
        if (!preg_match('/(!|🔥|🚨|💥|😍|😳|👀)/u', $b)) $b = rtrim($b) . ' 🔥';
        return mb_strlen($b) > 1000 ? '' : $b;
    }
    /** The photo that fits a message (owner 2 Dec 2026): by the words of the message / its name, from the media library by TITLE (the "Needed photo: ..." titles and any photo titled with the theme); 0 = none found. */
    function wg6_photo_for(PDO $pdo, string $name, string $body): int
    {
        static $L = null; if ($L === null) { $L = []; try { foreach ($pdo->query("SELECT id, LOWER(title) t FROM wa_media_lib WHERE kind = 'image' ORDER BY id DESC LIMIT 400")->fetchAll(PDO::FETCH_NUM) as $r) $L[] = [(int)$r[0], (string)$r[1]]; } catch (Throwable $e) { } }
        $txt = mb_strtolower($name . ' ' . $body); $themes = [['/clearance|last few|stock must go|clear-out|clear out/', ['clearance', 'last piece']], ['/price drop|dhamaka|sabse bada/', ['price drop', 'deal']], ['/shaadi|wedding/', ['shaadi']], ['/new\s*year|newyear/', ['new year']], ['/christmas|xmas/', ['christmas']], ['/winter|gift/', ['gift pack', 'winter']], ['/best|favourite|customer favourite/', ['best sellers']], ['/20\s*ml|50\s*ml|100\s*ml|size/', ['three sizes', 'sizes']]];
        foreach ($themes as $th) if (preg_match($th[0], $txt)) foreach ($th[1] as $w) foreach ($L as $x) if (strpos($x[1], $w) !== false) return $x[0];
        return 0;
    }
    function wg6_tick(PDO $pdo, array $wabas, array &$budget, int $max = 4): int
    {
        if ((string)setting_get($pdo, 'wa_g6_on', '1') === '0') return 0;
        foreach (['wa_tpl_clean', 'wa_tpl_insert', 'wa_tpl_row', 'wa_tpl_media_check', 'wa_btn_two'] as $f) if (!function_exists($f)) return 0;
        $done = json_decode((string)setting_get($pdo, 'wa_g6_done', '{}'), true); if (!is_array($done)) $done = [];
        $cap = max(0, (int)setting_get($pdo, 'wa_g6_max', '300')); if (count(array_filter($done, function ($v) { return $v > 0; })) >= $cap) return 0;
        $ok = []; try { foreach ($pdo->query("SELECT DISTINCT tpl_id FROM wa_tpl_waba WHERE UPPER(status) = 'APPROVED'")->fetchAll(PDO::FETCH_COLUMN) as $x) $ok[(int)$x] = true; } catch (Throwable $e) { return 0; }
        try { $rows = $pdo->query("SELECT id FROM wa_templates WHERE UPPER(category) = 'MARKETING' AND name NOT LIKE '%\\\\_g6' AND name NOT LIKE '%\\\\_bt' AND name NOT LIKE 'tmph\\\\_clr\\\\_%' AND name NOT LIKE 'tmph\\\\_bf\\\\_%' AND name NOT LIKE '%black%friday%' AND (name LIKE 'tmph\\\\_cp\\\\_%' OR name LIKE 'tmph\\\\_ord\\\\_%' OR name LIKE 'tmph\\\\_style\\\\_%' OR name REGEXP '^tmph_new_[0-9]+_m[0-9]') AND body NOT LIKE '%{{2}}%' ORDER BY used DESC, id DESC LIMIT 600")->fetchAll(PDO::FETCH_COLUMN); } catch (Throwable $e) { return 0; }
        $photo = (int)setting_get($pdo, 'wa_g6_photo', '39'); $made = 0;
        foreach ($rows as $id) {
            $id = (int)$id; if ($made >= $max || $budget['left'] < max(1, count($wabas))) break; if (isset($done[$id]) || !isset($ok[$id])) continue;
            $row = wa_tpl_row($pdo, $id); if (!$row) { $done[$id] = -1; continue; } $x = is_array($row['extra'] ?? null) ? $row['extra'] : [];
            if (!empty($x['util_pool']) || !empty($x['utility_of']) || !empty($x['unsupported']) || !empty($x['g6_of']) || !empty($x['clr_of'])) { $done[$id] = -1; continue; }
            $bt = (array)($row['buttons'] ?? []); $only = true; foreach ($bt as $b) if (strtoupper((string)($b['type'] ?? '')) !== 'QUICK_REPLY') $only = false; if (!$only) { $done[$id] = -1; continue; }
            $nb = wg6_body((string)$row['body']); if ($nb === '') { $done[$id] = -1; continue; }
            $name = function_exists('wa_mix_name') ? wa_mix_name((string)$row['name'], '_g6') : substr((string)$row['name'], 0, 50) . '_g6';
            $d = $row; unset($d['id']); $d['name'] = $name; $d['category'] = 'MARKETING'; $d['body'] = $nb; $d['buttons'] = wa_btn_two(); $d['examples'] = $row['examples'] ?? [];
            $__ph = $photo; try { $__f = wg6_photo_for($pdo, (string)$row['name'], (string)$row['body']); if ($__f > 0) $__ph = $__f; } catch (Throwable $e) { }   // the photo of the message's own theme (shaadi, gift, clearance, price drop ...), else the bottle photo
            if (strtoupper((string)($row['header_format'] ?? '')) !== 'IMAGE' && $__ph > 0) { $d['header_format'] = 'IMAGE'; $d['header_lib_id'] = $__ph; }
            [$cd, $err] = wa_tpl_clean($d); if ($err === '') $err = wa_tpl_media_check($pdo, $cd); if ($err !== '' && isset($d['header_lib_id']) && (int)($row['header_lib_id'] ?? 0) !== (int)$d['header_lib_id']) { unset($d['header_format'], $d['header_lib_id']); [$cd, $err] = wa_tpl_clean($d); if ($err === '') $err = wa_tpl_media_check($pdo, $cd); }   // no photo possible: the twin goes without
            if ($err !== '') { $done[$id] = -1; continue; }
            $cd['extra'] = array_merge(is_array($cd['extra']) ? $cd['extra'] : [], ['g6_of' => $id]);
            try { $nid = wa_tpl_insert($pdo, $cd, 0, (string)($row['purpose'] ?? ''), 'Six-point twin of #' . $id . ' (owner 2 Dec 2026)'); } catch (Throwable $e) { $done[$id] = -1; continue; } $nrow = wa_tpl_row($pdo, $nid); if (!$nrow) { $done[$id] = -1; continue; }
            $made++; $done[$id] = $nid; foreach ($wabas as $w) { if (function_exists('wa_tpl_try_create')) wa_tpl_try_create($pdo, $nrow, $w, $budget); }
        }
        setting_set($pdo, 'wa_g6_done', json_encode($done)); if ($made && function_exists('wa_log')) wa_log($pdo, 'template', true, 'Six-point twins: ' . $made . ' made and sent to Meta (' . count(array_filter($done, function ($v) { return $v > 0; })) . ' in all)');
        return $made;
    }
}
