<?php
/** wa_offer.php — the PRICE OFFER to the customers who answered a 30-day Lineup message (owner 22 Nov).
 *  Who: a customer who wrote after a Lineup message, whose reply is a real one (not another business's auto-reply, not stop / no / thanks), who has not ordered since, whom a person is not talking to right now.
 *  What: ONE free-text message (the 24-hour window is open, so it costs nothing) with a price taken ONLY from our price chart (ml_slab_chart):
 *    - he was already quoted a price in the chat  -> the NEXT LOWER chart column than the deepest one he has seen (never up, never below the last column of the chart);
 *    - he was not quoted / did not ask            -> the 6% column, for what the chat shows he wants (else a combo that reaches Rs 2,700+ at that price).
 *  Mode (setting wo_mode): 'dry' = work out and record, send nothing (the default until the owner's samples were checked) · 'live' = send · 'off'. Never between 21:30 and 09:00 (quiet hours 03-09 are universal).
 *  Functions only (PHP 7.4 safe); called once a minute from the Lineup round (wl_round: the bookkeeping caller) and by diag_ask.php (read-only dry check). */
if (!function_exists('wof_run')) {
    function wof_tables(PDO $pdo): void
    {
        static $done = false; if ($done) return; $done = true;
        try { $pdo->exec("CREATE TABLE IF NOT EXISTS wa_offer (id BIGINT AUTO_INCREMENT PRIMARY KEY, phone VARCHAR(20) NOT NULL, reply_at DATETIME NULL, kind VARCHAR(8) NOT NULL DEFAULT '', pct DECIMAL(5,2) NOT NULL DEFAULT 0, qty INT NOT NULL DEFAULT 0, ml INT NOT NULL DEFAULT 0, price INT NOT NULL DEFAULT 0, asked TINYINT NOT NULL DEFAULT 0, mode VARCHAR(6) NOT NULL DEFAULT '', ok TINYINT NOT NULL DEFAULT 0, why VARCHAR(160) NOT NULL DEFAULT '', body TEXT NULL, at DATETIME NOT NULL, KEY k_phone (phone, at), KEY k_at (at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Throwable $e) { }
    }
    /** The chart: ['cols' => [floats], 'rows' => [ml => [prices by column]]] or null. */
    function wof_chart(PDO $pdo): ?array
    {
        $j = json_decode((string)setting_get($pdo, 'ml_slab_chart', ''), true); if (!is_array($j) || empty($j['cols']) || empty($j['rows'])) return null;
        $cols = array_values(array_map('floatval', (array)$j['cols'])); $rows = []; foreach ((array)$j['rows'] as $r) { $ml = (int)($r['ml'] ?? 0); $p = array_map('intval', array_values((array)($r['p'] ?? []))); if ($ml > 0 && $p && $p[0] > 0) $rows[$ml] = $p; }
        if (!$rows) return null;
        /* owner 2 Dec 2026: "6% -> 5.5% -> 5% -> ... down to 2.8%": between two chart columns the offer goes down in steps of 0.5%, and below the last column to the floor (2.8%). The price of a step in between is the straight line between the two chart prices (rounded to Rs 10), below the last column the same slope goes on; nothing outside the chart's own price range is made up above, and the last column's price is never undercut by more than the floor's step. Off: wo_half_steps = 0. */
        try { if ((string)setting_get($pdo, 'wo_half_steps', '1') !== '0' && count($cols) >= 2) {
            $n = count($cols); $ok = true; foreach ($cols as $i => $cv) if ($i > 0 && $cv >= $cols[$i - 1] - 0.001) $ok = false;   // columns must go from high to low
            if ($ok) { $floor = (float)($j['floor'] ?? 0); $nc = []; $nr = []; foreach ($rows as $ml => $pp) if (count($pp) === $n) $nr[$ml] = []; $nc = [];
                for ($i = 0; $i < $n; $i++) { $nc[] = $cols[$i]; foreach ($nr as $ml => $_) $nr[$ml][] = $rows[$ml][$i];
                    if ($i + 1 < $n) for ($c = $cols[$i] - 0.5; $c > $cols[$i + 1] + 0.001; $c -= 0.5) { $nc[] = round($c, 2); foreach ($nr as $ml => $_) { $p1 = $rows[$ml][$i]; $p2 = $rows[$ml][$i + 1]; $nr[$ml][] = (int)(round(($p1 - ($p1 - $p2) * (($cols[$i] - $c) / ($cols[$i] - $cols[$i + 1]))) / 10) * 10); } } }
                if ($floor > 0.01 && $floor < $cols[$n - 1] - 0.001) { $nc[] = $floor; foreach ($nr as $ml => $_) { $pl = $rows[$ml][$n - 1]; $pq = $rows[$ml][$n - 2]; $pf = (int)(round(($pl - ($pq - $pl) * (($cols[$n - 1] - $floor) / ($cols[$n - 2] - $cols[$n - 1]))) / 10) * 10); $nr[$ml][] = $pf > 0 && $pf < $pl ? $pf : $pl; } }
                if ($nr) return ['cols' => $nc, 'rows' => $nr]; } } } catch (Throwable $e) { }
        return ['cols' => $cols, 'rows' => $rows];
    }
    /** The deepest chart column (percent) whose price OUR side already wrote in this chat (30 days); null = nothing quoted. */
    function wof_level(PDO $pdo, string $phone, array $ch): ?float
    {
        try { $q = $pdo->prepare("SELECT body FROM wa_messages WHERE phone = ? AND dir = 'out' AND mtype = 'text' AND ts >= ? ORDER BY id DESC LIMIT 80"); $q->execute([$phone, date('Y-m-d H:i:s', time() - 30 * 86400)]); $msgs = $q->fetchAll(PDO::FETCH_COLUMN); } catch (Throwable $e) { return null; }
        $am = []; foreach ($msgs as $m) if (preg_match_all('/\d{1,3}(?:,\d{2,3})+|\d{3,6}/', (string)$m, $mm)) foreach ($mm[0] as $n) $am[(int)str_replace(',', '', $n)] = 1;
        if (!$am) return null; $deep = null;
        foreach ($ch['rows'] as $ml => $p) foreach ($p as $i => $v) if ($v > 0 && isset($am[$v]) && isset($ch['cols'][$i])) { $c = $ch['cols'][$i]; if ($deep === null || $c < $deep) $deep = $c; }
        return $deep;
    }
    /** What he wants: [qty, size] from the chat (his own "N x S ml", else our last quote, else his size word), [0, 0] when unknown. */
    function wof_want(array $in, array $out): array
    {
        $cust = mb_strtolower(implode(' ', $in)); $our = mb_strtolower(implode(' ', $out));
        if (preg_match_all('/(\d{1,2})\s*[x×*]\s*(20|30|50|100)\s*ml/u', $cust, $m, PREG_SET_ORDER)) { $l = end($m); return [(int)$l[1], (int)$l[2]]; }
        if (preg_match_all('/(?<![\d.])(\d{1,2})\s*(?:pice|piece|pieces|pcs|pc|bottles?|nang|nag)\b/u', $cust, $a) && preg_match_all('/\b(20|30|50|100)\s*ml\b/u', $cust, $b)) return [(int)end($a[1]), (int)end($b[1])];
        if (preg_match_all('/(\d{1,2})\s*[x×*]\s*(20|30|50|100)\s*ml/u', $our, $m, PREG_SET_ORDER)) { $l = end($m); return [(int)$l[1], (int)$l[2]]; }
        if (preg_match_all('/\b(20|30|50|100)\s*ml\b/u', $cust, $b)) return [0, (int)end($b[1])];
        return [0, 0];
    }
    /** Work out the offer of one customer; [] = no offer (with why in $why). $c = wa_contact row. */
    function wof_make(PDO $pdo, array $c, array $ch, array $in, array $out, bool $asked, ?string &$why = null): array
    {
        $why = ''; $cols = $ch['cols']; $lvl = wof_level($pdo, (string)$c['phone'], $ch);
        [$qty, $size] = wof_want($in, $out);
        if (!function_exists('wa_clr_deal') && is_file(__DIR__ . '/wa_style.php')) { try { require_once __DIR__ . '/wa_style.php'; } catch (Throwable $e) { } }
        $__cd = function_exists('wa_clr_deal') ? wa_clr_deal(in_array($size, [20, 50, 100], true) ? $size : 50, $pdo) : null;   // 🚨 owner 30 Nov 2026 14:45: while the stock clearance is on, the offer IS its deal of his size (else 50 ml): Rs 1,999
        /* owner 2 Dec 2026: the clearance deal's Rs 1,999 is now a VARIABLE: the same 200 ml deal, at the price of the column this customer is on (the first offer 6%, then one column lower each time, down to the 2.8% floor); the chart's 200 ml row gives the price, and only if the chart has no 200 ml row the old fixed price stays */
        if ($lvl !== null && $lvl <= 6.0 + 0.001) {   // he has seen 6% or lower: the NEXT LOWER column (only for the one who asked; an offer that goes lower for nobody who asked is not made)
            /* owner 27 Nov 2026: EVERY customer who answers gets an offer. The one who did not ask for less, and the one who is at the last column already, get the price they saw ONCE MORE (kind 'again'); a lower price is still only for the one who asked */
            $same = -1; $sd0 = 1e9; foreach ($cols as $i => $cv) { $d = abs($cv - $lvl); if ($d < $sd0) { $sd0 = $d; $same = $i; } }
            $tc = -1; $tp = -1.0; foreach ($cols as $i => $cv) if ($cv < $lvl - 0.001 && $cv > $tp) { $tp = $cv; $tc = $i; }   // owner 2 Dec 2026: a customer who answers AGAIN after a price (the follow-up offer within minutes, and the next within 24 h) gets ONE chart column lower every time, whether he asked or not; never below the last column, prices only from the chart
            if ($tc >= 0) $kind = 'lower'; else { if ($same < 0) { $why = $asked ? 'already at the last column' : 'seen 6% already, did not ask'; return []; } $tc = $same; $kind = 'again'; }
        } elseif ($lvl !== null && $asked) { $tc = -1; $tp = -1.0; foreach ($cols as $i => $cv) if ($cv < $lvl - 0.001 && $cv > $tp) { $tp = $cv; $tc = $i; } if ($tc < 0) { $why = 'no lower column'; return []; } $kind = 'lower'; }
        else { $tc = -1; $bd = 1e9; foreach ($cols as $i => $cv) { $d = abs($cv - 6.0); if ($d < $bd) { $bd = $d; $tc = $i; } } if ($tc < 0) { $why = 'no 6% column'; return []; } $kind = 'six'; }
        $pct = (float)$cols[$tc];
        if ($__cd) { $__p = (int)($ch['rows'][$__cd['qty'] * $__cd['ml']][$tc] ?? 0); return ['kind' => 'clear', 'pct' => $pct, 'qty' => $__cd['qty'], 'ml' => $__cd['ml'], 'price' => $__p > 0 ? $__p : $__cd['price'], 'online' => ([20 => 499, 50 => 1199, 100 => 1810][$__cd['ml']] ?? 0) * $__cd['qty']]; }
        if ($qty < 1 || $size < 20) {   // nothing named: a combo of his size (else 50 ml) that reaches Rs 2,700+ at this price
            $sz = $size >= 20 ? $size : 50; $qty = 0;
            for ($q = 3; $q <= 12; $q++) { $t = $q * $sz; if (isset($ch['rows'][$t]) && (int)($ch['rows'][$t][$tc] ?? 0) >= 2700) { $qty = $q; break; } }
            /* owner 27 Nov 2026: the 20 ml customer (25-35 a day tap "20ML") got nothing because no 20 ml combo reaches Rs 2,700: he gets the 160 ml combo (8 x 20 ml, the campaign that sells) or the biggest combo of his size the chart has */
            if ($qty < 1) { foreach ([8, 12, 10, 6, 5] as $q) { $t = $q * $sz; if (isset($ch['rows'][$t]) && (int)($ch['rows'][$t][$tc] ?? 0) > 0) { $qty = $q; break; } } }
            if ($qty < 1) { $why = 'no combo reaches 2700'; return []; } $size = $sz;
        }
        if ($qty * $size < 100) $qty = (int)ceil(100 / $size);   // our combo minimum (5 x 20 ml = 100 ml): never an offer below 100 ml
        $total = $qty * $size; if (!isset($ch['rows'][$total]) || (int)($ch['rows'][$total][$tc] ?? 0) <= 0) { $why = 'no chart row for ' . $total . ' ml'; return []; }
        $price = (int)$ch['rows'][$total][$tc]; $online = [20 => 499, 50 => 1199, 100 => 1810][$size] ?? 0; $onl = $online > 0 ? $online * $qty : 0;
        return ['kind' => $kind, 'pct' => $pct, 'qty' => $qty, 'ml' => $size, 'price' => $price, 'online' => $onl];
    }
    /** owner 28 Nov 2026 ("why no button to select, 2 options below?"): every offer goes with TWO quick-reply buttons under it (inside the open 24-hour window, so it stays free): "Haan, order karo" / "Dusra size dikhao" (reminder: "Haan, order karo" / "Baad mein"). A tap comes back as his message and the chat bot / salesperson answers it. If the button message cannot be sent, the plain text goes as before. Off: wo_buttons = 0. */
    /** owner 29 Nov 2026: "the offer goes with the photo": the uploaded photo that fits the combo in the offer text (5 x 50 / 3 x 50 / 160 ml / a size), from the "Needed photos" list; 0 = no photo uploaded for it. Off: wo_photo = 0. */
    function wof_photo(PDO $pdo, string $body): int
    {
        $st = json_decode((string)setting_get($pdo, 'wa_needphoto', ''), true); if (!is_array($st)) return 0; $keys = []; if (preg_match('/(\d+)\s*x\s*(\d+)\s*ml\s*\((\d+)\s*ml\)/iu', $body, $m)) { $q = (int)$m[1]; $ml = (int)$m[2]; $tot = (int)$m[3]; if ($q === 5 && $ml === 50) $keys[] = 'combo5x50'; if ($q === 3 && $ml === 50) $keys[] = 'combo3x50'; if ($tot === 160) $keys[] = 'combo160'; }
        $keys[] = 'combo160'; $keys[] = 'sizes'; foreach ($keys as $k) if (!empty($st[$k]['lib'])) return (int)$st[$k]['lib']; return 0;
    }
    function wof_send(PDO $pdo, array $c, string $body, string $kind = 'offer'): array
    {
        if ((string)setting_get($pdo, 'wo_buttons', '1') !== '0' && function_exists('wa_send_buttons')) {
            $btn = ['I want to order', 'Show perfume list'];   // owner 2 Dec 2026: only these two under every offer and its reminder (no 'Dusra size dikhao', no 'Baad mein'); 20 characters at most per button
            $__img = 0; try { if ((string)setting_get($pdo, 'wo_photo', '1') !== '0' && $kind !== 'follow') $__img = wof_photo($pdo, $body); } catch (Throwable $e) { }
            try { $r = wa_send_buttons($pdo, $c, $body, $btn, 'offer', 0, $__img); if (!empty($r[0])) return $r; } catch (Throwable $e) { }
        }
        return wa_send_text($pdo, $c, $body, 'offer', 0);
    }
    function wof_text(array $o): string
    {
        try { if (!function_exists('wa_clr_max') && is_file(__DIR__ . '/wa_style.php')) require_once __DIR__ . '/wa_style.php'; if (function_exists('wa_clr_max') && wa_clr_max()) return wa_clr_text((string)($o['name'] ?? '')); } catch (Throwable $e) { }   /* 🚨 the clearance day: the free offer is the clearance (owner 30 Nov 2026) */
        $n = function (int $v) { return '₹' . number_format($v); }; $total = $o['qty'] * $o['ml']; $pb = (int)round($o['price'] / max(1, $o['qty']));
        $dt = (int)date('md'); $season = ($dt >= 1115 || $dt <= 228) ? 'Shaadi season special 💍' : 'Special offer 🎁'; if ($dt >= 1205 || $dt <= 115) $season = 'New Year special 🎊';
        /* owner 27 Nov 2026 (night): "Black Friday is on everywhere and our offer does not say so" - in Black Friday week the offer's heading says Black Friday (the price stays the chart's price) */
        try { if (!function_exists('wa_bf_on') && is_file(__DIR__ . '/wa_style.php')) require_once __DIR__ . '/wa_style.php'; if (function_exists('wa_bf_on') && wa_bf_on()) $season = 'Black Friday special 🖤🔥'; } catch (Throwable $e) { }
        try { if (!function_exists('wocc_active') && is_file(__DIR__ . '/wa_occasion.php')) require_once __DIR__ . '/wa_occasion.php'; if (function_exists('wocc_active')) { $__oc = wocc_active(); if ($__oc) { $__o1 = reset($__oc); $season = $__o1['t'] . ' special ' . $__o1['e']; } } } catch (Throwable $e) { }   /* 📅 the occasion of these days names the offer */
        if (($o['kind'] ?? '') === 'clear' || (function_exists('wa_clr_on') && wa_clr_on())) $season = '🚨 Final Stock Clearance — no restock';   // owner 30 Nov 2026 14:45: the clearance names the offer (in place of Black Friday)
        /* owner 25 Nov 2026: a proper "crazy pricing" message, shaped by his size (20 / 50 / 100 ml): spacing, emojis, the price per bottle, what he saves against the online price, and the lock-in; prices come from the chart only */
        $ml = (int)$o['ml']; $hook = $ml >= 100 ? '100 ml ki shaan 👑' : ($ml >= 50 ? '50 ml ki asli value 🔥' : '20 ml ki pocket-size khushboo 🌸');
        $save = $o['online'] > $o['price'] ? "\n💰 Online price " . $n($o['online']) . " — aapko seedha " . $n($o['online'] - $o['price']) . " ki bachat!" : '';
        $line = "🎁 " . $o['qty'] . ' x ' . $ml . ' ml (' . $total . " ml)\n💥 Sirf " . $n($o['price']) . ' (ek bottle ' . $n($pb) . ')' . $save;
        /* owner 26 Nov: the first line answers what HE wrote (men / women / unisex, a gift, a size, a price question) */
        $sd = (string)($o['said'] ?? ''); $op = '';
        if (preg_match('/(gift|shaadi|shadi|wedding|birthday|anniversary|गिफ्ट|ગિફ્ટ)/iu', $sd)) $op = 'Ji bilkul, gift ke liye ye perfect rahega 🎁';
        elseif (preg_match('/(women|ladies|lady|female|wife|girl|महिला|લેડીઝ)/iu', $sd)) $op = 'Ji, ladies ke liye hamare best perfumes isi offer mein hain 🌸';
        elseif (preg_match('/(unisex)/iu', $sd)) $op = 'Ji, unisex perfumes isi offer mein mil jayenge ✨';
        elseif (preg_match('/(\bmen\b|\bmens\b|gents|male|husband|\bboy|पुरुष|જેન્ટ્સ)/iu', $sd)) $op = 'Ji, gents ke liye hamare best perfumes isi offer mein hain 👔';
        elseif (preg_match('/\b(20|30|50|100)\s*ml\b/iu', $sd)) $op = 'Ji, aapne jo size bataya usi ka best price ye raha 👇';
        elseif (preg_match('/(order|book|kharid|lena h|leni h|\bbuy\b|mangwa|mangana|chahiye|ऑर्डर|ઓર્ડર)/iu', $sd)) $op = 'Ji bilkul, aapka order abhi bana dete hain ✅';
        elseif (!empty($o['asked'])) $op = 'Ji, aapne price pucha tha, ye raha aaj ka best price 👇';
        elseif ($sd !== '') $op = 'Ji, aapke reply ke liye shukriya 🙏 Ye raha aapke liye 👇';
        $op = $op !== '' ? $op . "\n\n" : '';
        if ($o['kind'] === 'again') return $op . "Sir, aapka khaas price abhi bhi aapke liye ready hai 🎉\n\n" . $hook . "\n\n" . $line . "\n\n⏰ Aaj order karoge to yahi price pakka.\n\nKaunse perfumes chahiye? Bata dijiye, order abhi bana deta hoon 😊✅";
        if ($o['kind'] === 'lower') return $op . "Sir, aapke liye aur bhi khaas price 🎉\n\n" . $hook . "\n\n" . $line . "\n\n⏰ Ye price abhi aapke liye lock hai — aaj hi order karoge to hi.\n\nOrder bana dun? ✅";
        return $op . $season . "\n\n" . $hook . "\n\n" . $line . "\n\n⏰ Ye price aaj ke liye hi — abhi order karoge to hi milega.\n\nKaunse perfumes chahiye? Bata dijiye, order abhi bana deta hoon 😊✅";
    }
    /** owner 26 Nov 2026: he TAPS A BUTTON of one of our automatic messages ("Share feedback", "Haan batao" …): the price offer is what must answer him, not the chat bot's thank-you. The tap is noted here (called when his message comes in); the chat bot stays silent for 4 minutes (wag_bot_off reads 'offerhold:<phone>') and the offer run sends the offer 1-3 minutes after the tap. When no offer can be made, the bot answers after the 4 minutes as before. */
    function wof_tap(PDO $pdo, string $key, string $text): void
    {
        try {
            if ((string)setting_get($pdo, 'wo_tap', '1') === '0' || (string)setting_get($pdo, 'wo_mode', 'live') !== 'live') return;
            if (function_exists('wag_fb_on') && wag_fb_on($pdo, $key)) return;   // 💬 feedback mode: a tap on our feedback message gets the feedback answer, never a price offer
            $t = trim(preg_replace('/\s+/u', ' ', $text)); if ($t === '') return;
            if (preg_match('/(not now|\bno\b|nope|stop|unsubscribe|don.?t|nahi|nahin|abhi nahi|baad me|नहीं|ના)/iu', $t)) return;
            if (preg_match('/(parcel|courier|deliver|tracking|\btrack|return|refund|replace|damage|leak|complain|cancel|order status|पार्सल|પાર્સલ|રિફંડ)/iu', $t) || !preg_match('/[\p{L}\p{N}]/u', $t)) return;   // a parcel / return question or only an emoji: the bot (or a person) answers at once, no offer
            $h = (int)(new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('G'); if (($h < 9 || $h >= 22) && (string)setting_get($pdo, 'wo_night', '1') === '0') return;   /* owner 27 Nov 2026 (night): "at night too, send the offer on the spot" - the offer answers a customer who has just written, at any hour; wo_night = 0 brings back 09:00-22:00 */
            $q = $pdo->prepare("SELECT who, mtype, ts FROM wa_messages WHERE phone = ? AND dir = 'out' ORDER BY id DESC LIMIT 1"); $q->execute([$key]); $m = $q->fetch(PDO::FETCH_ASSOC);
            if (!$m || (string)$m['mtype'] !== 'template' || !in_array((string)$m['who'], ['followup', 'campaign', 'recover'], true) || (string)$m['ts'] < date('Y-m-d H:i:s', time() - 72 * 3600)) return;
            $k = substr(preg_replace('/\D+/', '', $key), -10); if (strlen($k) < 10) return;
            /* owner 26 Nov 2026 (13:00): "when a reply to a utility message comes, the offer must go AT ONCE". One customer, one try in 2 minutes (two taps in a row do not make two offers); the offer is worked out and sent right here. When it went, the chat bot waits 4 minutes; when no offer could be made, the bot answers at once as before, and the minute run tries again later. */
            $lk = $pdo->prepare("INSERT INTO wq_meta (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = IF(CAST(v AS UNSIGNED) < ?, VALUES(v), v)"); $lk->execute(['offernow:' . $k, (string)time(), time() - 120]); if ($lk->rowCount() === 0) return;
            $sent = 0; if ((string)setting_get($pdo, 'wo_now', '1') !== '0') { $GLOBALS['wo_only'] = $key; $GLOBALS['wo_only_text'] = $t; try { $r = wof_run($pdo, 1); $sent = (int)($r[2] ?? 0); } finally { unset($GLOBALS['wo_only'], $GLOBALS['wo_only_text']); } }
            if ($sent > 0 || (string)setting_get($pdo, 'wo_now', '1') === '0') $pdo->prepare("INSERT INTO wq_meta (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")->execute(['offerhold:' . $k, (string)(time() + 240)]);
        } catch (Throwable $e) { try { setting_set($pdo, 'wo_tap_err', date('H:i:s') . ' ' . mb_substr($e->getMessage(), 0, 120)); } catch (Throwable $e2) { } }
    }
    /** owner 27 Nov 2026: "after the offer ONE follow-up, very light, when no answer comes". 2 hours after an offer that he did not answer (no message of his, no person of ours wrote, no order), one short free text goes inside his 24-hour window: the price is still ready, a 'haan' is enough. One per offer, 09:00-21:30, at most 40 a minute. A night offer is followed up in the morning. Off: wo_follow = 0; the wait in minutes: wo_follow_min (120). Kept in wa_offer as kind 'follow', ok = 2 (so the offer counts stay what they were). Returns the number sent. */
    function wof_follow(PDO $pdo, int $now): int
    {
        if ((string)setting_get($pdo, 'wo_follow', '1') === '0') return 0; $hm = (int)date('G', $now) * 60 + (int)date('i', $now); if ($hm < 9 * 60 || $hm >= 21 * 60 + 30) return 0;
        $wait = max(30, (int)setting_get($pdo, 'wo_follow_min', '120')) * 60; $n = 0; $t0 = microtime(true);
        $q = $pdo->prepare("SELECT o.id, o.phone, o.at FROM wa_offer o WHERE o.ok = 1 AND o.mode = 'live' AND o.kind <> 'follow' AND o.at >= ? AND o.at <= ? AND NOT EXISTS (SELECT 1 FROM wa_offer f WHERE f.phone = o.phone AND f.kind = 'follow' AND f.at >= o.at) ORDER BY o.at DESC LIMIT 200");
        $q->execute([date('Y-m-d H:i:s', $now - 13 * 3600), date('Y-m-d H:i:s', $now - $wait)]); $rows = $q->fetchAll(PDO::FETCH_ASSOC); if (!$rows) return 0;   // an offer older than 13 hours is not followed up (13 h covers a late-evening offer followed up at 09:00)
        $emp = $pdo->prepare("SELECT 1 FROM wa_messages WHERE phone = ? AND dir = 'out' AND who = 'emp' AND ts > ? LIMIT 1"); $ord = $pdo->prepare("SELECT 1 FROM wa_order_attr WHERE phone IN (?, ?) AND order_at >= ? LIMIT 1");
        $ins = $pdo->prepare("INSERT INTO wa_offer (phone, reply_at, kind, pct, qty, ml, price, asked, mode, ok, why, body, at) VALUES (?, ?, 'follow', 0, 0, 0, 0, 0, 'live', ?, ?, ?, ?)"); $seen = [];
        $T = ["Sir 😊 upar jo price bheja he wo aapke liye abhi bhi ready he.\n\nKoi sawal ho to bataiye, ya bas *haan* likh dijiye — order hum bana denge ✅", "Ji 🙏 bas yaad dila rahe hain: upar wala price aaj aapke liye ready he.\n\nPerfume chunne me madad chahiye to bataiye, ya *haan* likh dijiye ✅"];
        foreach ($rows as $r) { if ($n >= 40 || microtime(true) - $t0 > 12) break; $ph = (string)$r['phone']; if (isset($seen[$ph])) continue; $seen[$ph] = 1; $at = (string)$r['at'];
            $c = function_exists('wa_contact') ? wa_contact($pdo, $ph) : null; if (!$c || !empty($c['optout']) || !empty($c['camp_optout'])) { $ins->execute([$ph, $at, 0, 'no contact / opted out', '', date('Y-m-d H:i:s')]); continue; }
            $li = (string)($c['last_in_at'] ?? ''); if ($li === '' || (int)strtotime($li) < $now - 23 * 3600) { $ins->execute([$ph, $at, 0, 'his 24-hour window is over', '', date('Y-m-d H:i:s')]); continue; }
            if ((int)strtotime($li) > (int)strtotime($at) + 60) { $ins->execute([$ph, $at, 0, 'he wrote after the offer', '', date('Y-m-d H:i:s')]); continue; }
            $emp->execute([$ph, $at]); if ($emp->fetchColumn()) { $ins->execute([$ph, $at, 0, 'a person of ours wrote after the offer', '', date('Y-m-d H:i:s')]); continue; }
            $k10 = substr(preg_replace('/\D+/', '', $ph), -10); $ord->execute([$k10, '91' . $k10, $at]); if ($ord->fetchColumn()) { $ins->execute([$ph, $at, 0, 'ordered', '', date('Y-m-d H:i:s')]); continue; }
            if (function_exists('wa_auto_muted') && wa_auto_muted($pdo, $ph)) { $ins->execute([$ph, $at, 0, 'muted (order / ticket)', '', date('Y-m-d H:i:s')]); continue; }
            $body = $T[abs(crc32($ph)) % count($T)]; $s = wof_send($pdo, $c, $body, 'follow');
            if (!empty($s[0])) { $n++; $ins->execute([$ph, $at, 2, 'follow-up sent', $body, date('Y-m-d H:i:s')]); } else $ins->execute([$ph, $at, 0, 'not sent: ' . mb_substr((string)($s[1] ?? ''), 0, 100), '', date('Y-m-d H:i:s')]); }
        return $n;
    }
    /** 🎁 THE REPLY-OFFER LIST (owner, 4 Dec 2026: "the marketing templates have different offers - why does every customer get the same one? Every customer must see
     *  another offer, by what he wants; I will send you the offers one by one, keep adding them"). A customer who answers one of our messages gets ONE offer of this list,
     *  written out as a free chat message inside his 24 hours (its words and its quick-reply buttons, as the 7-Day answer does): the one that fits what he wants and that he
     *  has not seen yet; between customers the offers go in turn (the one sent least today first), so neighbours get different offers. When he has seen every offer that fits
     *  him, the price-chart offer below goes as before (and its lower price for the one who asks).
     *  'n' = the template's name as the Templates page shows it · 'for' = who it fits: any (size not known) / ml20 / ml50 / ml100 (the size he asked for, in this chat or in
     *  the Lineup sorting) / re (bought from us before) / price (asked the price, or said no to a price) · 'h' = [from, to] minutes of the day it may go (its words name a time).
     *  The owner's list is kept here; setting wo_list (JSON of the same shape) replaces it. Off: wo_list_on = 0. */
    function wof_list(PDO $pdo): array
    {
        $j = json_decode((string)setting_get($pdo, 'wo_list', ''), true); if (is_array($j) && $j) return $j;
        return [
            ['n' => '160ml at 1999', 'for' => ['any', 'ml20', 'ml50', 'ml100', 'price']],                                   // any 1 of 5 combos (20 / 50 / 100 ml) Rs 1,999
            ['n' => 'today is not a regular day', 'for' => ['any', 'ml20', 'ml50', 'ml100']],                              // 9x20 2,099 · 5x50 2,499 · 6x50 2,899 · 4x100 3,599 (+ 2x10 ml)
            ['n' => 'today specail offer', 'for' => ['ml50', 'ml100']],                                                    // 50 / 100 ml combos 2,099 - 4,799
            ['n' => 'special combo deals 1', 'for' => ['ml50', 'ml100', 'price']],                                         // 2x100 or 4x50 Rs 1,999 …
            ['n' => 'naked', 'for' => ['any', 'ml50']],                                                                    // 3 / 5 x 50 ml + free 20 ml / 10 ml, Rs 2,140 - 3,000
            ['n' => 'perfume sirf 500', 'for' => ['re']],                                                                  // old TMPH bottle photo: 4x50 ml Rs 2,000
            ['n' => 'surprise deal', 'for' => ['any']],                                                                    // "a surprise deal - DM to know"
            ['n' => 'history offer', 'for' => ['ml20', 'ml50', 'price'], 'h' => [540, 1410]],                             // 8-10 x 20 ml, 6-8 x 50 ml · "deadline today 11:59 PM"
            ['n' => 'special midnight deal order', 'for' => ['any', 'ml20', 'ml50', 'ml100'], 'h' => [1200, 210]],        // "order before 4:00 AM" - 20:00 to 03:30 only
            ['n' => 'mix match offer', 'for' => ['any', 'ml20', 'ml50', 'ml100', 'price'], 'h' => [540, 1410]],           // 100 / 200 / 300 ml combos Rs 1,499 - 2,499 · "till 12 tonight"
        ];
    }
    /** The template of a list name (as the Templates page shows it: the name with '_' as spaces), approved on at least one number; 0 = not found. */
    function wof_list_tpl(PDO $pdo, string $n): int
    {
        static $m = []; $k = mb_strtolower(trim($n)); if (isset($m[$k])) return $m[$k];
        try { $q = $pdo->prepare("SELECT t.id FROM wa_templates t WHERE (LOWER(t.name) = ? OR LOWER(REPLACE(t.name, '_', ' ')) = ?) AND EXISTS (SELECT 1 FROM wa_tpl_waba w WHERE w.tpl_id = t.id AND w.status = 'APPROVED') ORDER BY t.id DESC LIMIT 1");
            $q->execute([$k, $k]); return $m[$k] = (int)$q->fetchColumn(); } catch (Throwable $e) { return $m[$k] = 0; }
    }
    /** What he wants: ['ml' => 20 / 50 / 100 / 0, 're' => bought before, 'price' => asked the price / said no to one, 'ty' => his Lineup type]. */
    function wof_list_prefs(PDO $pdo, string $ph, array $in, bool $asked): array
    {
        $ml = (int)(wof_want($in, [])[1] ?? 0); $ty = '';   // his own words only (our earlier offers name sizes too)
        try { $q = $pdo->prepare("SELECT typ FROM wa_r7_ln WHERE phone = ?"); $q->execute([$ph]); $ty = (string)$q->fetchColumn(); } catch (Throwable $e) { }
        if ($ml === 0 && preg_match('/^ml(20|50|100)$/', $ty, $m)) $ml = (int)$m[1];
        if (!in_array($ml, [20, 50, 100], true)) $ml = 0;
        $re = $ty === 're'; if (!$re) { try { $q = $pdo->prepare("SELECT 1 FROM wa_r7_ord WHERE phone = ?"); $q->execute([substr(preg_replace('/\D+/', '', $ph), -10)]); $re = (bool)$q->fetchColumn(); } catch (Throwable $e) { } }
        return ['ml' => $ml, 're' => $re, 'price' => $asked || in_array($ty, ['price', 'notpx'], true), 'ty' => $ty];
    }
    /** His offer of the list, ready to send (['body', 'btn', 'img', 'n', 'tpl', 'for']), or null (list off / nothing fits that he has not seen). */
    function wof_list_pick(PDO $pdo, string $ph, array $c, array $in, bool $asked, int $now): ?array
    {
        if ((string)setting_get($pdo, 'wo_list_on', '1') === '0' || !function_exists('wr7_reply_render')) return null;
        $L = wof_list($pdo); if (!$L) return null; $P = wof_list_prefs($pdo, $ph, $in, $asked); $hm = (int)date('G', $now) * 60 + (int)date('i', $now);
        $seen = []; try { $q = $pdo->prepare("SELECT why FROM wa_offer WHERE phone = ? AND kind = 'list' AND ok = 1 AND at >= ?"); $q->execute([$ph, date('Y-m-d H:i:s', $now - 30 * 86400)]); foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $w) $seen[mb_strtolower(substr((string)$w, 5))] = 1; } catch (Throwable $e) { }
        $got = []; try { $q = $pdo->prepare("SELECT DISTINCT c.tpl_id FROM wa_camp_items i JOIN wa_campaigns c ON c.id = i.camp_id WHERE i.phone = ? AND i.status = 'sent' AND c.created_at >= ?"); $q->execute([$ph, date('Y-m-d H:i:s', $now - 14 * 86400)]); foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $t) $got[(int)$t] = 1; } catch (Throwable $e) { }   // the same offer reached him as a campaign in these 2 weeks
        static $cnt = null; if ($cnt === null) { $cnt = []; try { $q = $pdo->prepare("SELECT why, COUNT(*) FROM wa_offer WHERE kind = 'list' AND ok = 1 AND at >= ? GROUP BY why"); $q->execute([date('Y-m-d H:i:s', $now - 86400)]); foreach ($q->fetchAll(PDO::FETCH_NUM) as $r) $cnt[mb_strtolower(substr((string)$r[0], 5))] = (int)$r[1]; } catch (Throwable $e) { } }
        $cand = [];
        foreach ($L as $i => $o) {
            $n = trim((string)($o['n'] ?? '')); if ($n === '') continue; $k = mb_strtolower($n); $f = array_flip(array_map('strval', (array)($o['for'] ?? []))); if (isset($seen[$k])) continue;
            $fit = ($P['ml'] > 0 ? isset($f['ml' . $P['ml']]) : isset($f['any'])) || ($P['re'] && isset($f['re'])) || ($P['price'] && $P['ml'] === 0 && isset($f['price']));
            if (!$fit) continue;
            if (!empty($o['h']) && count((array)$o['h']) === 2) { [$a, $b] = array_map('intval', (array)$o['h']); if ($a <= $b ? ($hm < $a || $hm > $b) : ($hm < $a && $hm > $b)) continue; }   // its words name a time ("till 12 tonight", "before 4 AM")
            $tid = wof_list_tpl($pdo, $n); if ($tid <= 0 || isset($got[$tid])) continue;
            $rank = (($P['re'] && isset($f['re'])) || ($P['price'] && isset($f['price'])) ? 0 : 1);   // what he is: an old customer gets the old-customer offer first, a price asker the cheaper ones first
            $cand[] = [$rank, $cnt[$k] ?? 0, abs(crc32($ph . '|' . $k)) % 1000, $i, $n, $tid, array_keys($f)];
        }
        if (!$cand) return null; usort($cand, function ($a, $b) { return [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]; });
        foreach ($cand as $x) {
            $nv = 0; try { $t = function_exists('wa_tpl_row') ? wa_tpl_row($pdo, $x[5]) : null; $nv = $t && function_exists('wa_tpl_vars') ? count(wa_tpl_vars((string)$t['body'])) : 0; } catch (Throwable $e) { }
            $rb = null; try { $rb = wr7_reply_render($pdo, $x[5], json_encode($nv > 0 ? [['src' => 'name', 'val' => '', 'slot' => '']] : []), 0, $c, (string)($c['name'] ?? ''), 0); } catch (Throwable $e) { $rb = null; }
            if ($rb) { $cnt[mb_strtolower($x[4])] = ($cnt[mb_strtolower($x[4])] ?? 0) + 1; return $rb + ['n' => $x[4], 'tpl' => $x[5], 'for' => $x[6], 'p' => $P]; }
        }
        return null;
    }
    /** The 7-Day page's view of the list: each offer, who it fits, its hours, whether its template is found, how many got it since $from. */
    function wof_list_info(PDO $pdo, string $from): array
    {
        $n = []; try { $q = $pdo->prepare("SELECT why, COUNT(*) FROM wa_offer WHERE kind = 'list' AND ok = 1 AND at >= ? GROUP BY why"); $q->execute([$from]); foreach ($q->fetchAll(PDO::FETCH_NUM) as $r) $n[mb_strtolower(substr((string)$r[0], 5))] = (int)$r[1]; } catch (Throwable $e) { }
        $out = []; foreach (wof_list($pdo) as $o) { $nm = trim((string)($o['n'] ?? '')); if ($nm === '') continue; $tid = wof_list_tpl($pdo, $nm); $b = '';
            if ($tid > 0) { try { $q = $pdo->prepare("SELECT body FROM wa_templates WHERE id = ?"); $q->execute([$tid]); $b = mb_substr(trim(preg_replace('/\s+/u', ' ', (string)$q->fetchColumn())), 0, 140); } catch (Throwable $e) { } }
            $out[] = ['n' => $nm, 'for' => array_values(array_map('strval', (array)($o['for'] ?? []))), 'h' => isset($o['h']) ? array_map('intval', (array)$o['h']) : null, 'tpl' => $tid, 'body' => $b, 'sent' => $n[mb_strtolower($nm)] ?? 0]; }
        return ['on' => (string)setting_get($pdo, 'wo_list_on', '1') !== '0', 'items' => $out];
    }
    /** 💬 owner 4 Dec 2026 ("he tapped 'I Want 300ml Combo' on the Mix & Match offer and you sent '10 x 20 ml Rs 1,600' - that is not even in the offer above; the offer says
     *  300 ml Rs 2,499 - tell him 'Sir, aaj ye offer me hai, le lijiye'"). The customer's newest message and the message of OURS it answers (a button tap or a swipe reply):
     *  ['in' => his message, 'q' => our message it answers | null, 'own' => it answers the utility re-send / the 🔄 campaign message itself (the 7-Day answer belongs to those),
     *   'other' => it answers ANOTHER message of ours]. null = no message / cannot read. */
    function wof_quote_ctx(PDO $pdo, string $ph): ?array
    {
        try {
            $q = $pdo->prepare("SELECT id, mtype, body, COALESCE(reply_to, '') rt, ts FROM wa_messages WHERE phone = ? AND dir = 'in' ORDER BY id DESC LIMIT 1"); $q->execute([$ph]); $m = $q->fetch(PDO::FETCH_ASSOC); if (!$m) return null;
            $o = ['in' => $m, 'q' => null, 'own' => false, 'other' => false]; $rt = (string)$m['rt']; if ($rt === '') return $o;
            $w = $pdo->prepare("SELECT id, who, mtype, body, ts FROM wa_messages WHERE wamid = ? AND phone = ? AND dir = 'out' LIMIT 1"); $w->execute([$rt, $ph]); $x = $w->fetch(PDO::FETCH_ASSOC); if (!$x) return $o;
            $o['q'] = $x;
            $a = $pdo->prepare("SELECT 1 FROM wa_arsc WHERE phone = ? AND wamid = ? LIMIT 1"); $a->execute([$ph, $rt]); if ($a->fetchColumn()) { $o['own'] = true; return $o; }
            $i = $pdo->prepare("SELECT 1 FROM wa_camp_items i JOIN wa_campaigns c ON c.id = i.camp_id WHERE i.phone = ? AND i.wamid = ? AND c.name LIKE ? LIMIT 1"); $i->execute([$ph, $rt, '🔄 %']); if ($i->fetchColumn()) { $o['own'] = true; return $o; }
            $o['other'] = true; return $o;
        } catch (Throwable $e) { return null; }
    }
    /** The lines of OUR offer message that answer what he picked: his message names a total ("I Want 300ml Combo", "300 ml") or a pack ("6 x 50") and the offer has a price line for it.
     *  A size line without a price takes the next line when that one has the price ("🎁 3 x 100 ml (300 ml)" / "💥 Sirf ₹3,000"). [] = none, or unclear (more than 4 lines). */
    function wof_quote_lines(string $ask, string $offer): array
    {
        $a = mb_strtolower($ask); $hasP = function (string $s): bool { return (bool)preg_match('/(₹|rs\.?|inr)\s*[\d,]{3,6}|[\d,]{3,6}\s*\/-|[=➔→]\s*\*?\s*[\d,]{3,6}\b/iu', $s); };
        $L = array_values(array_map('trim', preg_split('/\R/u', $offer) ?: []));
        $pk = []; if (preg_match_all('/(?<!\d)(\d{1,2})\s*[x×*]\s*(\d{2,3})(?!\d)/u', $a, $mm, PREG_SET_ORDER)) foreach ($mm as $x) $pk[] = [(int)$x[1], (int)$x[2]];
        $ml = []; if (!$pk && preg_match_all('/(?<![\d×x*])(\d{2,4})\s*ml/u', $a, $mm)) foreach ($mm[1] as $x) $ml[] = (int)$x;
        if (!$pk && !$ml) return [];
        $take = function (callable $hit) use ($L, $hasP): array { $out = []; $n = count($L); for ($i = 0; $i < $n; $i++) { $s = $L[$i]; if ($s === '' || !$hit($s)) continue; if ($hasP($s)) $out[] = $s; elseif ($i + 1 < $n && $hasP($L[$i + 1])) { $out[] = $s . "\n" . $L[$i + 1]; $i++; } } return $out; };
        if ($pk) $r = $take(function (string $s) use ($pk): bool { foreach ($pk as [$q, $m]) if (preg_match('/(?<!\d)' . $q . '\s*[x×*]\s*' . $m . '\s*ml/iu', $s)) return true; return false; });
        else {
            $r = $take(function (string $s) use ($ml): bool { foreach ($ml as $m) if (preg_match('/(?<![\d×x*])(?<![x×*]\s)' . $m . '\s*ml/iu', $s)) return true; return false; });   // a TOTAL ("300ml Combo", "(300 ml)")
            if (!$r) $r = $take(function (string $s) use ($ml): bool { foreach ($ml as $m) if (preg_match('/[x×*]\s*' . $m . '\s*ml/iu', $s)) return true; return false; });   // else a bottle size ("2 × 100ml")
        }
        return count($r) <= 4 ? $r : [];
    }
    function wof_quote_text(array $lines): string
    {
        return "Sir 😊 aaj ke offer me ye aapke liye ready he 👇\n\n" . implode("\n", $lines) . "\n\nYe offer aaj ke liye he — le lijiye ✅\nKaunse perfumes chahiye? Naam bata dijiye, ya neeche list dekhiye 👇";
    }
    /** Answers his pick of a line of our offer (wof_quote_lines) with that same line: "aaj ye offer me he, le lijiye" + the two buttons. No 7-Day message, no other price.
     *  1 = sent · 2 = someone else already answers this message · 0 = not such a message (nothing sent). $who = who claims the message ('offer' run / 'bot'). Setting wo_quote = 0: off. */
    function wof_quote_send(PDO $pdo, array $c, string $ph, string $who = 'offer'): int
    {
        if ((string)setting_get($pdo, 'wo_quote', '1') === '0') return 0;
        $x = wof_quote_ctx($pdo, $ph); if (!$x || empty($x['q']) || empty($x['other'])) return 0;
        if (!in_array((string)$x['in']['mtype'], ['text', 'button', 'interactive'], true) || (int)strtotime((string)$x['in']['ts']) < time() - 6 * 3600) return 0;
        $L = wof_quote_lines((string)$x['in']['body'], (string)$x['q']['body']); if (!$L) return 0;
        try { $p = $pdo->prepare("SELECT 1 FROM wa_messages WHERE phone = ? AND dir = 'out' AND id > ? LIMIT 1"); $p->execute([$ph, (int)$x['in']['id']]); if ($p->fetchColumn()) return 0; } catch (Throwable $e) { }   // somebody already answered it
        if (function_exists('wq_guard') && !wq_guard($pdo, $ph, (int)$x['in']['id'], 'reply', $who)) return 2;   // one answer per customer message
        $txt = wof_quote_text($L); $btn = function_exists('wa_btn_texts') ? wa_btn_texts() : ['I want to order', 'Show perfume list'];
        $r = [false, '']; if (function_exists('wa_send_buttons')) { try { $r = wa_send_buttons($pdo, $c, $txt, $btn, 'offer', 0); } catch (Throwable $e) { $r = [false, $e->getMessage()]; } }
        if (empty($r[0])) $r = wa_send_text($pdo, $c, $txt, 'offer', 0);
        if (empty($r[0])) { if (function_exists('wq_guard_release')) wq_guard_release($pdo, $ph, (int)$x['in']['id'], 'reply'); return 0; }
        if (function_exists('wa_event')) { try { wa_event($pdo, $ph, '💬 He picked “' . mb_substr(trim((string)$x['in']['body']), 0, 40) . '” from our offer: the same offer line went back (“aaj ye offer me he, le lijiye”), no other price'); } catch (Throwable $e) { } }
        try { wof_tables($pdo); $pdo->prepare("INSERT INTO wa_offer (phone, reply_at, kind, pct, qty, ml, price, asked, mode, ok, why, body, at) VALUES (?, ?, 'quote', 0, 0, 0, 0, 1, 'live', 1, ?, ?, ?)")->execute([$ph, (string)$x['in']['ts'], mb_substr('quote: ' . trim((string)$x['in']['body']), 0, 150), $txt, date('Y-m-d H:i:s')]); } catch (Throwable $e) { }
        return 1;
    }
    /** One run (about a minute): up to $cap customers. Returns [candidates looked at, offers made, sent, notes]. */
    function wof_run(PDO $pdo, int $cap = 30, ?array &$samples = null, bool $simulate = false): array
    {
        $tz0 = date_default_timezone_get(); date_default_timezone_set('Asia/Kolkata');   // the shop's clock (the command-line default is Europe/Berlin)
        try { return wof_run0($pdo, $cap, $samples, $simulate); } finally { date_default_timezone_set($tz0); }
    }
    function wof_run0(PDO $pdo, int $cap, ?array &$samples, bool $simulate): array
    {
        $mode = (string)setting_get($pdo, 'wo_mode', 'live'); /* owner 22 Nov, 19:45: switched on (the samples and the 188 were shown to him) */ if ($mode === 'off') return [0, 0, 0, 'off']; if (!$simulate && $mode !== 'live') return [0, 0, 0, 'not live (' . $mode . ')']; if (!$simulate) { wof_tables($pdo); try { setting_set($pdo, 'wo_last', json_encode(['at' => date('Y-m-d H:i:s'), 'mode' => $mode, 'cap' => $cap])); } catch (Throwable $e) { } } $now = time(); $t0 = microtime(true);
        $only = $simulate ? '' : (string)($GLOBALS['wo_only'] ?? '');   /* owner 26 Nov: the offer goes AT ONCE when his reply comes in (wof_tap): this run then looks at that one customer only, no waiting time */
        $res = [0, 0, 0, '']; $h = (int)date('G', $now); if (!$simulate && ($h < 9 || $h >= 22) && (string)setting_get($pdo, 'wo_night', '1') === '0') { $res[3] = 'outside 09-22'; return $res; }   // owner 27 Nov: the offer goes at night too (it answers a customer who just wrote); the light follow-up keeps its 09:00-21:30
        if (!$simulate && $only === '' && function_exists('wa_lock') && !wa_lock($pdo, 'wooffer', 55)) { $res[3] = 'locked'; return $res; }
        $ch = wof_chart($pdo); if (!$ch) { $res[3] = 'no chart'; return $res; }
        $maxAge = 23 * 3600; $minAge = ((string)setting_get($pdo, 'wo_fast', '1') !== '0') ? 30 : 20 * 60;   /* owner 27 Nov 2026 (evening): "make the offer speed 5 minutes" - an offer within 5 minutes brings 34% of the customers back, one after an hour 10%; the minute run now waits 30-90 seconds (was 1-3 minutes) */   /* owner 26 Nov 2026: the offer goes 1-3 minutes after his reply (was 20-60): a button tap or a reply is answered while he is still on his phone; wo_fast = 0 brings back the 20-60 minutes */ $fastMax = max(30, (int)setting_get($pdo, 'wo_max_min2', '60')) * 60;   /* owner 25 Nov: the offer goes 20-60 minutes (setting wo_max_min2); before it was 20-120 after his reply (was 20-90); a reply that came while nothing is sent (before 09:00 or after 21:40) is answered when the morning starts, inside the 24-hour window */ if ($simulate && !empty($GLOBALS['wo_win'])) { $maxAge = (int)$GLOBALS['wo_win'][0]; $minAge = (int)$GLOBALS['wo_win'][1]; }   // (the dry run of the diagnostic may look at another window, e.g. yesterday's customers)   // the first day: everyone who answered in the last 23 h; afterwards the first hour (and a half)
        /* owner 25 Nov 2026: the list was the OLDEST 1,500 of the day's writers (now 5,000+ with Cold / B / C / campaigns), all of them daytime replies older than 2 hours that the rule below skips: nobody was ever looked at. Only the ones that can still get an offer are listed: a reply of the last 2 hours or one that came at night (before 09:00 / after 21:40). */
        /* owner 4 Dec 2026 ("the 177 not sent yet - send them"): a customer who got a utility rescue (wa_arsc) in the last 24 h and answered it is answered even after the 60 minutes (inside his 24-hour window); setting wo_util_late = 0 brings back the 60-minute rule for them */ $__ul = !$simulate && (string)setting_get($pdo, 'wo_util_late', '1') !== '0'; $__us = date('Y-m-d H:i:s', $now - 86400);
        $__tw = $simulate ? '' : " AND (last_in_at >= '" . date('Y-m-d H:i:s', $now - $fastMax) . "' OR TIME(last_in_at) < '09:00:00' OR TIME(last_in_at) >= '21:40:00'" . ($__ul ? " OR (phone COLLATE utf8mb4_unicode_ci) IN (SELECT (phone COLLATE utf8mb4_unicode_ci) FROM wa_arsc WHERE ok = 1 AND at >= '$__us')" : '') . ")";
        $st = $pdo->prepare("SELECT phone, last_in_at FROM wa_contacts WHERE last_in_at >= ? AND last_in_at <= ? AND optout = 0 AND camp_optout = 0 AND (cx_id IS NULL OR cx_id = 0) AND (tag IS NULL OR tag <> 'complaint')" . $__tw . ($only !== '' ? ' AND phone = ' . $pdo->quote($only) : '') . " ORDER BY last_in_at DESC LIMIT 1500");   /* owner 26 Nov: NEWEST replies first (it was the oldest first: with 30 a minute the fresh reply waited behind the whole queue, so the 1-3 minutes could not happen) */
        $st->execute([date('Y-m-d H:i:s', $now - $maxAge), date('Y-m-d H:i:s', $now - ($only !== '' ? -5 : $minAge))]); $cont = $st->fetchAll(PDO::FETCH_ASSOC); if (!$cont) return $res;
        $ordK = []; try { foreach ($pdo->query("SELECT phone, created_at FROM shop_orders WHERE created_at >= '" . date('Y-m-d H:i:s', $now - 2 * 86400) . "' AND phone IS NOT NULL AND phone <> ''")->fetchAll(PDO::FETCH_NUM) as $r) $ordK[substr(preg_replace('/\D+/', '', (string)$r[0]), -10)][] = (int)strtotime((string)$r[1]); } catch (Throwable $e) { }
        /* 28 Nov 2026: since 24 Nov the orders are typed in the panel (manual_orders, ~285 a day) and no longer come from the website (3 a day) - this place read the website orders only, so it no longer saw who ordered. The panel orders are read too. */ try { foreach ($pdo->query("SELECT phone, order_date FROM manual_orders WHERE order_date >= '" . date('Y-m-d H:i:s', $now - 2 * 86400) . "' AND phone IS NOT NULL AND phone <> ''")->fetchAll(PDO::FETCH_NUM) as $r) $ordK[substr(preg_replace('/\D+/', '', (string)$r[0]), -10)][] = (int)strtotime((string)$r[1]); } catch (Throwable $e) { }
        $pr = '/(price|rate|kitn|kimat|cost|offer|discount|combo|\bml\b|size|chahiye|\d+\s*[x*]\s*\d+|कीमत|कितना|ભાવ|કિંમત)/iu'; $dc = '/(nahi|nahin|\bno\b|not interested|not now|abhi nahi|baad me|stop|band kar|mat bhej|unsubscribe|don.?t|bye|नहीं|मत)/iu';
        $triv = '/^\W*(ok+|okay|okk+|k|thanks?|thank you|thanku|thx|ty|done|got it|noted|fine|nice|good|great|cool|welcome|hmm+|theek( hai)?|thik( hai)?|shukriya|dhanyawad|धन्यवाद|शुक्रिया|ठीक( है)?|ओके)\W*$/iu';   /* owner 26 Nov: a plain yes / haan / ji / sure is an answer to our question, he gets the offer */
        $svc = '/(kharab|kharaab|ghatiya|bekar|bakwas|\bbad\b|worst|not good|not satisf|disappoint|could be better|thoda alag|aur behtar|parcel|courier|deliver|tracking|\btrack|return|refund|replace|damage|leak|complain|kab aa|nahi mila|nahi aaya|not received|wrong (item|product|perfume)|cancel|पार्सल|डिलीवरी|પાર્સલ|ડિલિવરી|રિફંડ)/iu';   /* he writes about a parcel / return / complaint: a person answers, a price offer would be the wrong reply; owner 29 Nov: a BAD answer to our experience question (kharab / could be better / thoda alag ...) is a complaint, no price offer goes to him */
        // who got a Lineup message after which he wrote: the LAST Lineup message of each customer must be older than his last message
        $lp = []; foreach (array_chunk(array_column($cont, 'phone'), 400) as $chk) { $x = $pdo->prepare("SELECT l.phone, MAX(l.sent_at) FROM wa_line_plan l JOIN wa_contacts cc ON cc.phone COLLATE utf8mb4_unicode_ci = l.phone COLLATE utf8mb4_unicode_ci WHERE l.status = 'sent' AND l.sent_at >= ? AND l.sent_at < cc.last_in_at AND l.phone IN (" . implode(',', array_fill(0, count($chk), '?')) . ") GROUP BY l.phone"); $x->execute(array_merge([date('Y-m-d H:i:s', $now - $maxAge - 2 * 86400)], $chk)); foreach ($x->fetchAll(PDO::FETCH_NUM) as $r) $lp[(string)$r[0]] = (string)$r[1]; }
        /* owner 22 Nov: a customer who answers a COLD-funnel message gets the same price offer (his reply came after one of our messages: the Cold funnel's counts as well as the Lineup's) */ try { foreach (array_chunk(array_column($cont, 'phone'), 400) as $chk) { $x = $pdo->prepare("SELECT l.phone, MAX(l.at) FROM wa_cold_log l JOIN wa_contacts cc ON cc.phone COLLATE utf8mb4_unicode_ci = l.phone COLLATE utf8mb4_unicode_ci WHERE l.ok = 1 AND l.at >= ? AND l.at < cc.last_in_at AND l.phone IN (" . implode(',', array_fill(0, count($chk), '?')) . ") GROUP BY l.phone"); $x->execute(array_merge([date('Y-m-d H:i:s', $now - $maxAge - 2 * 86400)], $chk)); foreach ($x->fetchAll(PDO::FETCH_NUM) as $r) if (!isset($lp[(string)$r[0]]) || (string)$r[1] > $lp[(string)$r[0]]) $lp[(string)$r[0]] = (string)$r[1]; } } catch (Throwable $e) { /* no cold table yet: nothing to add */ }
        /* owner 25 Nov 2026: a customer who answers a Module B / Module C utility message gets the price offer too (they were never looked at: 4,400 wrote a day, ~80 were looked at) */ try { foreach (array_chunk(array_column($cont, 'phone'), 400) as $chk) { $x = $pdo->prepare("SELECT l.phone, MAX(l.at) FROM wa_ru_log l JOIN wa_contacts cc ON cc.phone COLLATE utf8mb4_unicode_ci = l.phone COLLATE utf8mb4_unicode_ci WHERE l.ok = 1 AND l.at >= ? AND l.at < cc.last_in_at AND l.phone IN (" . implode(',', array_fill(0, count($chk), '?')) . ") GROUP BY l.phone"); $x->execute(array_merge([date('Y-m-d H:i:s', $now - $maxAge - 2 * 86400)], $chk)); foreach ($x->fetchAll(PDO::FETCH_NUM) as $r) if (!isset($lp[(string)$r[0]]) || (string)$r[1] > $lp[(string)$r[0]]) $lp[(string)$r[0]] = (string)$r[1]; } } catch (Throwable $e) { /* no utility log yet */ }
        /* owner 25 Nov 2026: and a customer who answers a Module A campaign message (or a recovery message) gets it too */ try { foreach (array_chunk(array_column($cont, 'phone'), 400) as $chk) { $x = $pdo->prepare("SELECT l.phone, MAX(l.ts) FROM wa_messages l JOIN wa_contacts cc ON cc.phone = l.phone WHERE l.dir = 'out' AND l.who IN ('campaign', 'recover', 'followup') AND l.mtype = 'template' AND l.ts >= ? AND l.ts < cc.last_in_at AND l.phone IN (" . implode(',', array_fill(0, count($chk), '?')) . ") GROUP BY l.phone"); $x->execute(array_merge([date('Y-m-d H:i:s', $now - $maxAge - 2 * 86400)], $chk)); foreach ($x->fetchAll(PDO::FETCH_NUM) as $r) if (!isset($lp[(string)$r[0]]) || (string)$r[1] > $lp[(string)$r[0]]) $lp[(string)$r[0]] = (string)$r[1]; } } catch (Throwable $e) { /* nothing to add */ }
        /* owner 25 Nov 2026: and the After-Order messages too (his chat is read the same way; a customer who ordered in the last 2 days still gets no lower price) */ try { foreach (array_chunk(array_column($cont, 'phone'), 400) as $chk) { $x = $pdo->prepare("SELECT l.phone, MAX(l.sent_at) FROM wa_aft_plan l JOIN wa_contacts cc ON cc.phone COLLATE utf8mb4_unicode_ci = l.phone COLLATE utf8mb4_unicode_ci WHERE l.status = 'sent' AND l.sent_at >= ? AND l.sent_at < cc.last_in_at AND l.phone IN (" . implode(',', array_fill(0, count($chk), '?')) . ") GROUP BY l.phone"); $x->execute(array_merge([date('Y-m-d H:i:s', $now - $maxAge - 2 * 86400)], $chk)); foreach ($x->fetchAll(PDO::FETCH_NUM) as $r) if (!isset($lp[(string)$r[0]]) || (string)$r[1] > $lp[(string)$r[0]]) $lp[(string)$r[0]] = (string)$r[1]; } } catch (Throwable $e) { /* no After-Order table yet */ }
        /* owner 27 Nov 2026: one offer in 24 hours stays; but a customer whose earlier reply got only a note ('thanks', 'no combo' …) is read AGAIN when he writes something new (he was skipped for a whole day: "not looked at by the offer run") */
        $done = []; try { $d = $pdo->prepare("SELECT phone, MAX(ok), MAX(reply_at) FROM wa_offer WHERE at >= ? AND mode = 'live' GROUP BY phone"); $d->execute([date('Y-m-d H:i:s', $now - 86400)]); $doneAt = []; foreach ($d->fetchAll(PDO::FETCH_NUM) as $p) { $done[(string)$p[0]] = (int)$p[1] > 0 ? '9' : (string)$p[2]; $doneAt[(string)$p[0]] = (string)$p[2]; } } catch (Throwable $e) { }
        $r7got = []; try { $d = $pdo->prepare("SELECT DISTINCT phone FROM wa_offer WHERE at >= ? AND mode = 'live' AND ok = 1 AND kind = 'round'"); $d->execute([date('Y-m-d H:i:s', $now - 4 * 86400)]); foreach ($d->fetchAll(PDO::FETCH_COLUMN) as $p) $r7got[(string)$p] = 1; } catch (Throwable $e) { }   // got the 7-Day answer already (once is enough)
        $__u7 = []; if ($__ul) try { foreach (array_chunk(array_column($cont, 'phone'), 400) as $chk) { $x = $pdo->prepare("SELECT DISTINCT phone FROM wa_arsc WHERE ok = 1 AND at >= ? AND phone IN (" . implode(',', array_fill(0, count($chk), '?')) . ")"); $x->execute(array_merge([$__us], $chk)); foreach ($x->fetchAll(PDO::FETCH_COLUMN) as $p) $__u7[(string)$p] = 1; } } catch (Throwable $e) { }   // the utility-rescued customers among them
        foreach ($cont as $r) {
            if ($res[0] >= $cap || microtime(true) - $t0 > 40) break; $ph = (string)$r['phone']; if (!isset($lp[$ph]) || $lp[$ph] >= (string)$r['last_in_at']) continue;
            /* owner 4 Dec 2026 ("whoever answers must get the message I chose"): one offer a day stays, but the 7-Day page's own answer (the campaign message / the offer chosen with the utility) still goes ONCE to a customer who already got an offer today - only that, no second price offer */
            $r7only = false; if (isset($done[$ph]) && ($done[$ph] === '9' || $done[$ph] >= (string)$r['last_in_at'])) { if ($done[$ph] !== '9' || isset($r7got[$ph]) || (string)($doneAt[$ph] ?? '') >= (string)$r['last_in_at'] || !function_exists('wr7_reply_body')) continue; $r7only = true; }   // this answer not looked at yet
            if (!$simulate && $only === '' && (string)setting_get($pdo, 'wo_fast', '1') !== '0' && $now - (int)strtotime((string)$r['last_in_at']) < 30 + (int)(abs(crc32($ph)) % 61)) continue;   // each customer has his own wait between 1 and 3 minutes (so they do not all go at the same second)
            if (!$simulate) { $__t1 = (int)strtotime((string)$r['last_in_at']); if ($now - $__t1 > $fastMax && !isset($__u7[$ph])) { $__hm = (int)date('G', $__t1) * 60 + (int)date('i', $__t1); if (!($__hm < 9 * 60 || $__hm >= 21 * 60 + 40)) continue; } }   // older than 2 h and it came in the daytime: too late (a lowered price after hours is no longer 'the same conversation'); a night reply is not too late
            $res[0]++;
            /* report 4 Dec 2026 21:55: 9 of 946 offers went TWICE in the same second - the minute's run and the run started by his message (webhook, $only) took the same customer
             *  together. One customer, one run: a MySQL lock per customer (held until this run ends), and an offer that went in the last 2 minutes is not sent again. Off: wof_phone_lock = 0 */
            if (!$simulate && (string)setting_get($pdo, 'wof_phone_lock', '1') !== '0' && (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') { try { $__gl = $pdo->prepare('SELECT GET_LOCK(?, 0)'); $__gl->execute(['wof_' . $ph]); if ((int)$__gl->fetchColumn() !== 1) continue; $__held[] = 'wof_' . $ph;
                $__rc = $pdo->prepare("SELECT 1 FROM wa_offer WHERE phone = ? AND ok = 1 AND kind <> 'follow' AND at >= ? LIMIT 1"); $__rc->execute([$ph, date('Y-m-d H:i:s', time() - 120)]); if ($__rc->fetchColumn()) continue; } catch (Throwable $e) { } }
            $note = function (string $why, int $ok = 0, array $o = [], string $body = '', int $asked = 0) use ($pdo, $ph, $r, $mode, $simulate) { $GLOBALS['wo_stat']['r:' . mb_substr($why, 0, 28)] = ($GLOBALS['wo_stat']['r:' . mb_substr($why, 0, 28)] ?? 0) + 1; if ($simulate) return; try { $pdo->prepare("INSERT INTO wa_offer (phone, reply_at, kind, pct, qty, ml, price, asked, mode, ok, why, body, at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")->execute([$ph, (string)$r['last_in_at'], (string)($o['kind'] ?? ''), (float)($o['pct'] ?? 0), (int)($o['qty'] ?? 0), (int)($o['ml'] ?? 0), (int)($o['price'] ?? 0), $asked, $mode, $ok, mb_substr($why, 0, 150), $body, date('Y-m-d H:i:s')]); } catch (Throwable $e) { } };
            $m = $pdo->prepare("SELECT dir, who, body, ts FROM wa_messages WHERE phone = ? AND ts >= ? AND dir IN ('in', 'out', 'sys') ORDER BY id DESC LIMIT 60"); $m->execute([$ph, date('Y-m-d H:i:s', $now - 3 * 86400)]); $ms = array_reverse($m->fetchAll(PDO::FETCH_ASSOC)); $in = []; $out = []; $first = ''; $emp = 0; $auto = false; $ordered = false;
            foreach ($ms as $x) { if ($x['dir'] === 'sys' && strpos((string)$x['body'], 'Auto-reply from another business') === 0 && (string)$x['ts'] >= $lp[$ph]) $auto = true; if ($x['dir'] === 'in' && (string)$x['ts'] > $lp[$ph]) { if ($first === '') $first = trim(preg_replace('/\s+/u', ' ', (string)$x['body'])); $in[] = (string)$x['body']; } if ($x['dir'] === 'out') { $out[] = (string)$x['body']; if ($x['who'] === 'emp' && (string)$x['ts'] >= date('Y-m-d H:i:s', $now - 30 * 60)) $emp++; } }
            if (!$in && $only !== '' && trim((string)($GLOBALS['wo_only_text'] ?? '')) !== '') $in = [(string)$GLOBALS['wo_only_text']];   // his message is being stored right now: the text that just came in is used
            if ($auto) { $note('other business auto-reply'); continue; } /* owner 26 Nov: the offer is made after reading ALL he wrote since our message (not only his first line) */ $real = []; $decl = false; $serv = false; foreach ($in as $b) { $b1 = trim(preg_replace('/\s+/u', ' ', (string)$b)); if ($b1 === '') continue; if (preg_match($svc, $b1)) $serv = true; if (preg_match($dc, $b1)) $decl = true; if (mb_strlen($b1) > 1 && !preg_match($triv, $b1) && !preg_match('/^[\p{So}\p{Sk}\p{P}\s]+$/u', $b1)) $real[] = $b1; }
            $__force = !empty($GLOBALS['wo_force']);   // 🌟 owner (1 Dec 2026): an opinion / a no to our message still gets ONE offer first (wag_fb_resolve) — parcel / complaint words never
            if ($serv && !($__force && !preg_match('/(parcel|courier|deliver|tracking|track|return|refund|replace|damage|leak|complain|cancel|nahi mila|nahi aaya|not received|wrong)/iu', implode(' ', $in)))) { $note('parcel / return / complaint: a person answers'); continue; } if (($decl || (!$real && !isset($__u7[$ph]))) && !$__force) { $note('decline / thanks / empty'); continue; }   /* owner 4 Dec 2026: a customer who answered a UTILITY re-send gets the marketing message even for a plain "ok / thanks / 👍" (a real no / stop still gets nothing) */
            if ($emp > 0) { continue; } if (!$in) continue;   // a person talked to him in the last 30 minutes: not now (tried again next minute)
            $k10 = substr(preg_replace('/\D+/', '', $ph), -10); $t1 = (int)strtotime((string)$r['last_in_at']); foreach ($ordK[$k10] ?? [] as $ot) if ($ot >= $t1 - 6 * 3600) { $ordered = true; break; } if ($ordered) { $note('ordered'); continue; }
            if (function_exists('wa_auto_muted') && wa_auto_muted($pdo, $ph)) { $note('muted (order / ticket)'); continue; }
            $asked = false; foreach ($in as $b) if (preg_match($pr, $b)) { $asked = true; break; }
            $c = function_exists('wa_contact') ? wa_contact($pdo, $ph) : null; if (!$c) { $note('no contact'); continue; }
            /* 🔄 7-Day Round (owner 3 Dec 2026): "after the utility, the campaign message we chose must go" - his campaign message of the Round failed (he got the utility message instead) and now he writes: the answer is the campaign's OWN message, not the general price offer. When it cannot go, the usual offer below answers him. Off: wa_r7_reply = 0 */
            /* 💬 owner 4 Dec 2026: his message ANSWERS ANOTHER message of ours (a button tap / swipe reply on an offer, not the utility re-send): he picked a line of that offer ("I Want 300ml Combo")
               -> that line goes back ("aaj ye offer me he, le lijiye"); a "Show perfume list" tap -> the bot sends the list; and the 7-Day campaign message is never the answer to it */
            $__qx = function_exists('wof_quote_ctx') ? wof_quote_ctx($pdo, $ph) : null; $__qo = $__qx && !empty($__qx['other']);
            if ($__qo && !$simulate && $mode === 'live') { $__qs = wof_quote_send($pdo, $c, $ph, 'offer'); if ($__qs === 1) { $res[1]++; $res[2]++; continue; } if ($__qs === 2) { $note('his pick of our offer is answered by the bot'); continue; } }
            /* 📋 owner 4 Dec 2026: "Share me perfume list" on one of our UTILITY re-sends (or typed after it): the bot is silent on that answer (wag_util_first), so the campaign's marketing message goes first and the list right after it, here */
            $__lt = $__qx && function_exists('wag_list_tap') && wag_list_tap((string)$__qx['in']['body']); $__lu = $__lt && !$__qo && isset($__u7[$ph]) && function_exists('wag_list_tap_send');
            if ($__lt && !$__lu) { $note('list tap: the bot sends the perfume list'); continue; }
            $__ls1 = function () use ($pdo, $c, $ph, $__qx, $simulate, $mode) { if ($simulate || $mode !== 'live') return 0; try { usleep(700000); return (int)wag_list_tap_send($pdo, $c, $ph, (array)$__qx['in']); } catch (Throwable $e) { return 0; } };
            if (!$__qo && function_exists('wr7_reply_body')) { $__rb = null; try { $__rb = wr7_reply_body($pdo, $ph, $c, $now); } catch (Throwable $e) { $__rb = null; }
                /* owner 4 Dec 2026: every customer who answers a utility re-send gets a MARKETING message - the campaign's own one (any module), else a similar one of today's campaigns */
                if (!$__rb && isset($__u7[$ph]) && function_exists('wr7_util_reply_body')) { try { $__rb = wr7_util_reply_body($pdo, $ph, $c, $now); } catch (Throwable $e) { $__rb = null; } }
                if ($__rb) { if ($simulate || $mode !== 'live') { $res[1]++; continue; } $__rs = [false, '']; try { $__rs = wr7_reply_send($pdo, $c, $__rb); } catch (Throwable $e) { $__rs = [false, $e->getMessage()]; }
                    if (!empty($__rs[0])) { $res[1]++; $res[2]++; $note('sent round #' . (int)$__rb['cid'] . ' ' . (string)($__rs[1] ?? '') . ($__lu && $__ls1() === 1 ? ' + perfume list' : ''), 1, ['kind' => 'round'], (string)$__rb['body'], (int)$asked); if (function_exists('wa_event')) { try { wa_event($pdo, $ph, !empty($__rb['roff']) ? '🎁 The offer chosen with the 7-Day utility message sent as the answer' : (($__rb['src'] ?? '') === 'similar' ? '🔄 A similar campaign message (#' . (int)$__rb['cid'] . ') sent as the answer to the utility message' : (($__rb['src'] ?? '') === 'own' ? '🔄 The campaign\'s own marketing message (#' . (int)$__rb['cid'] . ') sent as the answer to the utility message' : '🔄 Campaign message of the 7-Day Round sent as the answer (its marketing message had failed)'))); } catch (Throwable $e) { } } continue; } } }
            if ($__lu) $__ls1();   // no marketing message for him: the list he asked for still goes (the offer below follows)
            if ($r7only) { $note('one offer a day: got one today, no 7-Day message to send'); continue; }   // only the 7-Day answer could go, and there is none
            /* 🎁 owner 4 Dec 2026: the REPLY-OFFER LIST - one of the owner's offers, the one that fits what he wants and that he has not seen (wof_list_pick); when none is left for him, the price-chart offer below goes as before */
            if (function_exists('wof_list_pick')) { $__lo = null; try { $__lo = wof_list_pick($pdo, $ph, $c, $in, $asked, $now); } catch (Throwable $e) { $__lo = null; }
                if ($__lo) { $res[1]++; $GLOBALS['wo_stat']['list ' . $__lo['n']] = ($GLOBALS['wo_stat']['list ' . $__lo['n']] ?? 0) + 1; if ($samples !== null && count($samples) < 6) $samples[] = 'list ' . $__lo['n'] . ' :: ' . str_replace("\n", ' / ', mb_substr((string)$__lo['body'], 0, 200)); if ($simulate || $mode !== 'live') continue;
                    $__ls = [false, '']; try { $__ls = wr7_reply_send($pdo, $c, $__lo); } catch (Throwable $e) { $__ls = [false, $e->getMessage()]; }
                    if (!empty($__ls[0])) { $res[2]++; $note('list:' . $__lo['n'], 1, ['kind' => 'list'], (string)$__lo['body'], (int)$asked); if (function_exists('wa_event')) { try { $__pf = []; if ($__lo['p']['ml'] > 0) $__pf[] = $__lo['p']['ml'] . ' ml'; if ($__lo['p']['re']) $__pf[] = 'bought before'; if ($__lo['p']['price']) $__pf[] = 'asked the price'; wa_event($pdo, $ph, '🎁 Offer from the reply-offer list sent: ' . $__lo['n'] . ($__pf ? ' (he: ' . implode(', ', $__pf) . ')' : '')); } catch (Throwable $e) { } } continue; }
                    $res[1]--; } }   // it could not go: the price-chart offer below tries
            $why = ''; $o = wof_make($pdo, $c, $ch, $in, $out, $asked, $why); if (!$o) { $note($why, 0, [], '', (int)$asked); continue; } $o['said'] = mb_strtolower(implode(' ', $real)); $o['asked'] = $asked; $body = wof_text($o); $res[1]++; $sk = 'made ' . $o['kind'] . ($asked ? ' asked' : ' not-asked'); $GLOBALS['wo_stat'][$sk] = ($GLOBALS['wo_stat'][$sk] ?? 0) + 1; $GLOBALS['wo_stat']['sum price'] = ($GLOBALS['wo_stat']['sum price'] ?? 0) + $o['price']; if ($samples !== null && count($samples) < 6) $samples[] = $o['kind'] . ' ' . $o['pct'] . '% ' . $o['qty'] . 'x' . $o['ml'] . ' ' . ($asked ? 'asked' : 'not-asked') . ' :: ' . str_replace("\n", ' / ', $body);
            if ($simulate || $mode !== 'live') continue;
            $s = wof_send($pdo, $c, $body); if (!empty($s[0])) { $res[2]++; $note('sent ' . (string)($s[1] ?? ''), 1, $o, $body, (int)$asked); if (function_exists('wa_event')) { try { wa_event($pdo, $ph, '🎯 Price offer sent (' . $o['kind'] . ', ' . $o['pct'] . '% column, ' . $o['qty'] . ' x ' . $o['ml'] . ' ml)'); } catch (Throwable $e) { } } } else $note('not sent: ' . (string)($s[1] ?? ''), 0, $o, $body, (int)$asked);
        }
        if (!$simulate && $only === '' && $mode === 'live') { try { wof_follow($pdo, $now); } catch (Throwable $e) { } }
        if (!$simulate) { try { setting_set($pdo, 'wo_last_res', json_encode(['at' => date('Y-m-d H:i:s'), 'looked' => $res[0], 'made' => $res[1], 'sent' => $res[2]])); } catch (Throwable $e) { } }
        foreach (($__held ?? []) as $__ln) { try { $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$__ln]); } catch (Throwable $e) { } }
        return $res;
    }
}
