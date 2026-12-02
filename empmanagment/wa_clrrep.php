<?php
/**
 * wa_clrrep.php — 🚨 STOCK CLEARANCE REPORT, HOUR BY HOUR (owner, 30 Nov 2026: "every hour a report: how many customers got the stock clearance message,
 * how many of each salesperson's customers, how many replied and how many orders came from them").
 *
 *  wa.clr_report (GET, admin; ?day=YYYY-MM-DD, ?fresh=1): for the sales day (the Day timing window):
 *    - every message of ours with the clearance text (Module A campaigns, Cold / Lineup / After-Order templates, the free offers in the chat, salespeople)
 *      -> the customers it went to, their best delivery status (failed / sent / delivered / read) and the hour of their first clearance message;
 *    - the customer's FIRST message after it (a reply): the order buttons ("Haan, order karo" / "Order Now" / "I want to order"), the size / list buttons, stop / not now, other;
 *    - the orders of the order ledger (wa_order_attr: website + panel) placed by those customers after their first clearance message;
 *    - per HOUR (sent by the hour of the first message, replies and orders by their own hour) and per SALESPERSON (the one who holds the customer's chat now).
 *  Read-only. Kept in a file of the temp folder (today 5 minutes, a past day 6 hours). No phone number leaves the server.
 */
if (!function_exists('wclr_day')) {
    function wclr_k10($p): string { return substr(preg_replace('/\D+/', '', (string)$p), -10); }
    /** the first wa_messages id at or after $ts (there is no index on ts: walk back by id from the end) */
    function wclr_first_id(PDO $pdo, string $ts): int
    {
        $max = (int)$pdo->query("SELECT MAX(id) FROM wa_messages")->fetchColumn(); if ($max <= 0) return 0; $q = $pdo->prepare("SELECT id, ts FROM wa_messages WHERE id >= ? ORDER BY id LIMIT 1");
        $lo = $max; for ($step = 20000; $lo > 1; $lo -= $step) { $q->execute([max(1, $lo - $step)]); $r = $q->fetch(PDO::FETCH_NUM); if ($r && (string)$r[1] !== '' && (string)$r[1] < $ts) return max(1, $lo - $step); }
        return 1;
    }
    function wclr_reply_kind(string $t): string
    {
        $t = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $t)));
        if (preg_match('/^(order now|haan,? order karo|yes,? order|book my combo|i want to order|order karna (hai|he)|order|haan|yes)$/u', $t)) return 'order';
        if (preg_match('/^(send details|dusra size dikhao|show perfume list|show me your perfume list|perfume list|send the list|yes,? share it|show more combos|20 ?ml|50 ?ml|100 ?ml|list|price)$/u', $t)) return 'details';
        if (preg_match('/\bstop\b|unsubscribe|not now|no thanks|nahi chahiye|mat bhejo|band karo/u', $t)) return 'stop';
        return 'other';
    }
    function wclr_day(PDO $pdo, string $day, bool $fresh = false): array
    {
        $today = function_exists('biz_today') ? biz_today($pdo) : date('Y-m-d'); $isToday = $day >= $today;
        $file = rtrim(sys_get_temp_dir(), '/') . '/wa_clrrep1_' . preg_replace('/[^0-9-]/', '', $day) . '.json';
        if (!$fresh && is_file($file) && filemtime($file) > time() - ($isToday ? 300 : 6 * 3600)) { $j = json_decode((string)@file_get_contents($file), true); if (is_array($j) && isset($j['hours'])) return $j + ['cached' => 1]; }
        [$from, $to] = function_exists('biz_window') ? biz_window($pdo, $day, $day) : [$day . ' 10:00:00', date('Y-m-d 09:59:59', strtotime($day . ' +1 day'))];
        $R = ['day' => $day, 'from' => $from, 'to' => $to, 'at' => date('Y-m-d H:i:s'), 'tot' => [], 'hours' => [], 'emps' => [], 'mods' => [], 'replies' => []];
        $first = []; $best = []; $mods = []; $in = [];   // phone10 => first clearance ts | best status | module of the first one
        $rank = ['failed' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3];
        $who = ['campaign' => 'Module A (campaign)', 'followup' => 'Cold / Lineup / After-Order', 'recover' => 'Module B / C', 'offer' => 'Free offer in the chat', 'emp' => 'Salesperson', 'bot' => 'Bot'];
        try {
            $lo = wclr_first_id($pdo, $from); $max = (int)$pdo->query("SELECT MAX(id) FROM wa_messages")->fetchColumn();
            $q = $pdo->prepare("SELECT phone, dir, mtype, who, status, ts, LEFT(COALESCE(body, ''), 80) b FROM wa_messages WHERE id >= ? AND id < ? AND ts >= ? AND ts <= ?
                                AND (dir = 'in' OR (dir = 'out' AND (body LIKE '%STOCK CLEARANCE%' OR body LIKE '%NO RESTOCK%' OR body LIKE '%restock nahi%' OR body LIKE '%final clearance%')))");
            for ($a = $lo; $a <= $max; $a += 50000) { $q->execute([$a, $a + 50000, $from, $to]);
                while ($r = $q->fetch(PDO::FETCH_ASSOC)) { $p = wclr_k10($r['phone']); if (strlen($p) < 10) continue; $ts = (string)$r['ts'];
                    if ($r['dir'] === 'out') { $st = strtolower((string)$r['status']); $st = isset($rank[$st]) ? $st : 'sent';
                        if (!isset($first[$p]) || $ts < $first[$p]) { $first[$p] = $ts; $mods[$p] = $who[(string)$r['who']] ?? ucfirst((string)$r['who']); }
                        if (!isset($best[$p]) || $rank[$st] > $rank[$best[$p]]) $best[$p] = $st; }
                    else $in[] = [$p, $ts, (string)$r['b']]; } }
        } catch (Throwable $e) { return $R + ['error' => 'Could not read the messages: ' . mb_substr($e->getMessage(), 0, 120)]; }
        // replies: the customer's first message after his first clearance message
        $rep = []; $txt = [];
        foreach ($in as [$p, $ts, $b]) { if (!isset($first[$p]) || $ts <= $first[$p] || isset($rep[$p])) continue; $k = wclr_reply_kind($b); $rep[$p] = [$ts, $k];
            $t = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $b))); if ($t !== '' && !preg_match('/\d{6,}/', $t)) { $t = mb_substr($t, 0, 30); $txt[$t] = ($txt[$t] ?? 0) + 1; } }
        unset($in); arsort($txt); foreach (array_slice($txt, 0, 12, true) as $t => $n) if ($n >= 2) $R['replies'][] = ['t' => $t, 'n' => $n];
        // orders of the ledger after his first clearance message
        $ord = [];
        try { $q = $pdo->prepare("SELECT phone, order_at, total FROM wa_order_attr WHERE order_at >= ? AND order_at <= ?"); $q->execute([$from, $to]);
            foreach ($q->fetchAll(PDO::FETCH_NUM) as $o) { $p = wclr_k10($o[0]); if (!isset($first[$p]) || (string)$o[1] < $first[$p]) continue; $ord[$p][] = [(string)$o[1], (float)$o[2]]; } } catch (Throwable $e) { $R['note'] = 'orders: ' . mb_substr($e->getMessage(), 0, 80); }
        // the salesperson who holds the chat now
        $emp = []; $names = function_exists('employee_names_by_id') ? employee_names_by_id($pdo) : [];
        try { foreach (array_chunk(array_keys($first), 800) as $ch) { $ph = []; foreach ($ch as $p) { $ph[] = (string)$p; $ph[] = '91' . $p; }
                $q = $pdo->prepare("SELECT phone, assigned_emp FROM wa_contacts WHERE phone IN (" . implode(',', array_fill(0, count($ph), '?')) . ")"); $q->execute($ph);
                foreach ($q->fetchAll(PDO::FETCH_NUM) as $r) { $p = wclr_k10($r[0]); if ((int)$r[1] > 0) $emp[$p] = (int)$r[1]; } } } catch (Throwable $e) { }
        // per hour (from the start of the sales day to its end / now) and per salesperson
        $H = []; $E = []; $M = [];
        $blank = function () { return ['cust' => 0, 'reached' => 0, 'read' => 0, 'replied' => 0, 'interested' => 0, 'stop' => 0, 'orders' => 0, 'rs' => 0]; };
        $T = $blank();
        foreach ($first as $p => $ts) { $h = substr($ts, 0, 13); $H[$h] = $H[$h] ?? $blank(); $e = $emp[$p] ?? 0; $E[$e] = $E[$e] ?? $blank(); $m = $mods[$p] ?? ''; $M[$m] = $M[$m] ?? $blank();
            $ok = ($best[$p] ?? 'sent') !== 'failed'; $rd = ($best[$p] ?? '') === 'read';
            foreach ([&$H[$h], &$E[$e], &$M[$m], &$T] as &$x) { $x['cust']++; if ($ok) $x['reached']++; if ($rd) $x['read']++; } unset($x);
            if (isset($rep[$p])) { [$rts, $k] = $rep[$p]; $rh = substr($rts, 0, 13); $H[$rh] = $H[$rh] ?? $blank();
                foreach ([&$H[$rh], &$E[$e], &$M[$m], &$T] as &$x) { $x['replied']++; if ($k === 'order') $x['interested']++; if ($k === 'stop') $x['stop']++; } unset($x); }
            foreach ($ord[$p] ?? [] as [$ots, $rs]) { $oh = substr($ots, 0, 13); $H[$oh] = $H[$oh] ?? $blank();
                foreach ([&$H[$oh], &$E[$e], &$M[$m], &$T] as &$x) { $x['orders']++; $x['rs'] += $rs; } unset($x); } }
        ksort($H); foreach ($H as $h => $x) $R['hours'][] = ['h' => $h . ':00:00'] + $x;
        uasort($E, function ($a, $b) { return $b['cust'] <=> $a['cust']; }); foreach ($E as $e => $x) $R['emps'][] = ['name' => $e ? ($names[$e] ?? ('#' . $e)) : 'No salesperson (chat not given)'] + $x;
        uasort($M, function ($a, $b) { return $b['cust'] <=> $a['cust']; }); foreach ($M as $m => $x) $R['mods'][] = ['name' => $m] + $x;
        $R['tot'] = $T;
        @file_put_contents($file, json_encode($R, JSON_UNESCAPED_UNICODE));
        return $R;
    }
}
if ((string)($action ?? ($_GET['action'] ?? '')) === 'wa.clr_report') {
    $auth = require_auth(); if (!function_exists('wa_is_admin') || !wa_is_admin($pdo, $auth)) json_response(['error' => 'Only the owner / admin can see this.'], 403);
    @set_time_limit(180); $today = function_exists('biz_today') ? biz_today($pdo) : date('Y-m-d');
    $day = (string)($_GET['day'] ?? $today); if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) $day = $today;
    json_response(['ok' => true, 'today' => $today] + wclr_day($pdo, $day, !empty($_GET['fresh'])));
}
