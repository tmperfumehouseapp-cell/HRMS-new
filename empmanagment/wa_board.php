<?php
/**
 * wa_board.php — 📊 THE DAILY SCOREBOARD (owner, 28 Nov 2026, step 1 of the 10-day plan: "measure first, then change one thing at a time").
 *
 *  One row per day and per key in wa_board_daily (day, k, n, rs). Nothing is sent or changed by it: it only COUNTS.
 *   sent:<A|Cold|Lineup|AfterOrder|BC|Rescue>   messages the module sent that calendar day (from the module's own log)
 *   failed:A                                      Module A messages that failed
 *   offer:instant / offer:free24 / offer:reminder the price offers
 *   orders:<module> / rev:<module>                orders of the order ledger by the module credited (A, A-rescue, B, C, Cold, Lineup, After, none)
 *   repliers                                      customers who wrote to us that day
 *   grp:control:orders / grp:normal:orders        orders by group (control = 10% of the customers by a hash of the phone, normal = the rest)
 *   grp:control:contacts / grp:normal:contacts    contacts in each group (written once a day)
 *  The CONTROL group is only a label today: no customer is treated differently. Later experiments take their test group from it, so a comparison is fair.
 *  The first runs fill the last 10 days one day at a time (the baseline); then today (every 30 minutes) and yesterday (once after midnight) are kept.
 *  Action wa.board (GET, admin): the last N days (?days=10) as rows with orders per 1,000 messages.
 */
if (!function_exists('wab_tick')) {
    function wab_tables(PDO $pdo): bool
    {
        try { $pdo->exec("CREATE TABLE IF NOT EXISTS wa_board_daily (day DATE NOT NULL, k VARCHAR(48) NOT NULL, n BIGINT NOT NULL DEFAULT 0, rs BIGINT NOT NULL DEFAULT 0, at DATETIME NULL, PRIMARY KEY (day, k)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); return true; } catch (Throwable $e) { return false; }
    }
    /** control (10%) or normal (90%), from the last 10 digits of the phone. */
    function wab_grp(string $phone): string { return (crc32(substr(preg_replace('/\D+/', '', $phone), -10)) % 100) < 10 ? 'control' : 'normal'; }
    function wab_one(PDO $pdo, string $sql, array $a): int { try { $q = $pdo->prepare($sql); $q->execute($a); return (int)$q->fetchColumn(); } catch (Throwable $e) { return 0; } }
    /** Count one day (calendar day, server time) and store it. */
    function wab_day(PDO $pdo, string $day, bool $contacts = false): int
    {
        $a = $day . ' 00:00:00'; $b = date('Y-m-d 00:00:00', strtotime($day . ' +1 day')); $now = date('Y-m-d H:i:s'); $K = [];
        $S = ['sent:A' => "SELECT COUNT(*) FROM wa_camp_items WHERE id > (SELECT MAX(id) - 3000000 FROM wa_camp_items) AND sent_at >= ? AND sent_at < ? AND status IN ('sent','delivered','read')",
            'failed:A' => "SELECT COUNT(*) FROM wa_camp_items WHERE id > (SELECT MAX(id) - 3000000 FROM wa_camp_items) AND sent_at >= ? AND sent_at < ? AND status = 'failed'",
            'sent:Cold' => "SELECT COUNT(*) FROM wa_cold_log WHERE id > (SELECT MAX(id) - 1500000 FROM wa_cold_log) AND ok = 1 AND at >= ? AND at < ?",
            'sent:BC' => "SELECT COUNT(*) FROM wa_ru_log WHERE id > (SELECT MAX(id) - 1500000 FROM wa_ru_log) AND ok = 1 AND at >= ? AND at < ?",
            'sent:Lineup' => "SELECT COUNT(*) FROM wa_line_plan WHERE status = 'sent' AND sent_at >= ? AND sent_at < ?",
            'sent:AfterOrder' => "SELECT COUNT(*) FROM wa_aft_plan WHERE status = 'sent' AND sent_at >= ? AND sent_at < ?",
            'sent:Rescue' => "SELECT COUNT(*) FROM wa_arsc WHERE ok = 1 AND at >= ? AND at < ?",
            'offer:instant' => "SELECT COUNT(*) FROM wa_offer WHERE ok = 1 AND kind <> 'follow' AND at >= ? AND at < ?",
            'offer:reminder' => "SELECT COUNT(*) FROM wa_offer WHERE ok = 2 AND kind = 'follow' AND at >= ? AND at < ?",
            'offer:free24' => "SELECT COUNT(*) FROM wa_line_plan WHERE status = 'sent' AND why LIKE 'free text%' AND sent_at >= ? AND sent_at < ?",
            'repliers' => "SELECT COUNT(DISTINCT phone) FROM wa_messages WHERE dir = 'in' AND ts >= ? AND ts < ?"];
        foreach ($S as $k => $sql) $K[$k] = [wab_one($pdo, $sql, [$a, $b]), 0];
        $og = ['control' => [0, 0], 'normal' => [0, 0]];
        try { $q = $pdo->prepare("SELECT phone, total, module FROM wa_order_attr WHERE order_at >= ? AND order_at < ?"); $q->execute([$a, $b]);
            foreach ($q->fetchAll(PDO::FETCH_NUM) as $r) { $m = (string)$r[2]; if ($m === '' || $m === 'no phone') $m = 'nophone'; $K['orders:' . $m][0] = ($K['orders:' . $m][0] ?? 0) + 1; $K['orders:' . $m][1] = ($K['orders:' . $m][1] ?? 0) + (int)round((float)$r[1]); $K['orders:all'][0] = ($K['orders:all'][0] ?? 0) + 1; $K['orders:all'][1] = ($K['orders:all'][1] ?? 0) + (int)round((float)$r[1]);
                if ($m !== 'nophone') { $g = wab_grp((string)$r[0]); $og[$g][0]++; $og[$g][1] += (int)round((float)$r[1]); } } } catch (Throwable $e) { }
        foreach ($og as $g => $v) $K['grp:' . $g . ':orders'] = $v;
        if ($contacts) { try { $r = $pdo->query("SELECT SUM(MOD(CRC32(RIGHT(phone, 10)), 100) < 10), COUNT(*) FROM wa_contacts WHERE optout = 0 AND camp_optout = 0")->fetch(PDO::FETCH_NUM); $K['grp:control:contacts'] = [(int)$r[0], 0]; $K['grp:normal:contacts'] = [(int)$r[1] - (int)$r[0], 0]; } catch (Throwable $e) { } }
        $ins = $pdo->prepare("INSERT INTO wa_board_daily (day, k, n, rs, at) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE n = VALUES(n), rs = VALUES(rs), at = VALUES(at)"); $w = 0;
        foreach ($K as $k => $v) { try { $ins->execute([$day, $k, (int)$v[0], (int)$v[1], $now]); $w++; } catch (Throwable $e) { } }
        return $w;
    }
    /** Called every couple of minutes by the order-pack tick; works at most every 25 minutes and a few seconds each time. */
    function wab_tick(PDO $pdo): int
    {
        if ((string)setting_get($pdo, 'wa_board_on', '1') === '0') return 0; if ((int)setting_get($pdo, 'wa_board_at', '0') > time() - 1500) return 0; setting_set($pdo, 'wa_board_at', (string)time());
        if (!wab_tables($pdo)) return 0; $t0 = microtime(true); $n = 0; $today = date('Y-m-d');
        $fill = (string)setting_get($pdo, 'wa_board_fill', '');   // the oldest day filled so far (the baseline grows backwards, a day a run, to 10 days)
        if ($fill === '') { $n += wab_day($pdo, $today, true); setting_set($pdo, 'wa_board_fill', $today); $fill = $today; }
        else { $n += wab_day($pdo, $today, ((string)setting_get($pdo, 'wa_board_cdate', '') !== $today)); setting_set($pdo, 'wa_board_cdate', $today); }
        $yd = date('Y-m-d', time() - 86400); if ((string)setting_get($pdo, 'wa_board_y', '') !== $today && $fill <= $yd) { $n += wab_day($pdo, $yd); setting_set($pdo, 'wa_board_y', $today); }
        $stop = date('Y-m-d', time() - 10 * 86400);
        if ($fill > $stop && microtime(true) - $t0 < 40) { $d = date('Y-m-d', strtotime($fill . ' -1 day')); $n += wab_day($pdo, $d); setting_set($pdo, 'wa_board_fill', $d); }
        return $n;
    }
    /** The last $days days: [day => [key => [n, rs]]], oldest first. */
    function wab_read(PDO $pdo, int $days = 10): array
    {
        $o = []; try { $q = $pdo->prepare("SELECT day, k, n, rs FROM wa_board_daily WHERE day >= ? ORDER BY day"); $q->execute([date('Y-m-d', time() - ($days - 1) * 86400)]); foreach ($q->fetchAll(PDO::FETCH_NUM) as $r) $o[(string)$r[0]][(string)$r[1]] = [(int)$r[2], (int)$r[3]]; } catch (Throwable $e) { }
        return $o;
    }
    /** The board as rows with orders per 1,000 messages of each module. */
    function wab_rows(array $D): array
    {
        $map = ['A' => ['sent:A', 'orders:A'], 'Cold' => ['sent:Cold', 'orders:Cold'], 'Lineup' => ['sent:Lineup', 'orders:Lineup'], 'After-Order' => ['sent:AfterOrder', 'orders:After'], 'B / C' => ['sent:BC', ''], 'Rescue (A)' => ['sent:Rescue', 'orders:A-rescue']]; $out = [];
        foreach ($D as $day => $K) { $r = ['day' => $day, 'orders' => $K['orders:all'][0] ?? 0, 'rev' => $K['orders:all'][1] ?? 0, 'repliers' => $K['repliers'][0] ?? 0, 'direct_none' => $K['orders:none'][0] ?? 0, 'offers' => ['instant' => $K['offer:instant'][0] ?? 0, 'free24' => $K['offer:free24'][0] ?? 0, 'reminder' => $K['offer:reminder'][0] ?? 0], 'modules' => []];
            foreach ($map as $lab => [$sk, $ok]) { $s = $K[$sk][0] ?? 0; $or = $ok !== '' ? ($K[$ok][0] ?? 0) : (($K['orders:B'][0] ?? 0) + ($K['orders:C'][0] ?? 0)); $r['modules'][$lab] = ['sent' => $s, 'orders' => $or, 'rev' => $ok !== '' ? ($K[$ok][1] ?? 0) : (($K['orders:B'][1] ?? 0) + ($K['orders:C'][1] ?? 0)), 'per1000' => $s > 0 ? round($or * 1000 / $s, 2) : 0]; }
            $r['failed_A_pct'] = ($K['sent:A'][0] ?? 0) + ($K['failed:A'][0] ?? 0) > 0 ? round(($K['failed:A'][0] ?? 0) * 100 / (($K['sent:A'][0] ?? 0) + ($K['failed:A'][0] ?? 0)), 1) : 0;
            $r['changes'] = []; foreach ($K as $kk => $vv) if (strpos($kk, 'chg:') === 0) $r['changes'][] = substr($kk, 4);   // what was changed on that day (the experiments are read against it)
            $cc = $K['grp:control:contacts'][0] ?? 0; $nc = $K['grp:normal:contacts'][0] ?? 0; $co = $K['grp:control:orders'][0] ?? 0; $no = $K['grp:normal:orders'][0] ?? 0;
            $r['groups'] = ['control orders' => $co, 'normal orders' => $no, 'control per 100k contacts' => $cc > 0 ? round($co * 100000 / $cc, 1) : null, 'normal per 100k contacts' => $nc > 0 ? round($no * 100000 / $nc, 1) : null]; $out[] = $r; }
        return $out;
    }
}
if ((string)($action ?? ($_GET['action'] ?? '')) === 'wa.board') {
    $auth = require_auth(); if (!function_exists('wa_is_admin') || !wa_is_admin($pdo, $auth)) json_response(['error' => 'Only the owner / admin can see this.'], 403);
    wab_tables($pdo); json_response(['ok' => true, 'days' => wab_rows(wab_read($pdo, max(1, min(31, (int)($_GET['days'] ?? 10))))), 'fill_from' => (string)setting_get($pdo, 'wa_board_fill', '')]);
}
