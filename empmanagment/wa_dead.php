<?php
/**
 * wa_dead.php — 💀 THE DEAD CUSTOMERS (owner, 29 Nov 2026: "the people who never reply at all, from Cold, After-Order, Module A / B / C: put them under 'Did not reply' so I can wake them up").
 * The first version read wa_contacts.last_out_at and found 47: the bulk modules (Cold, Module A, B, C) do not write it (857,059 contacts never wrote, 856,520 of them "never messaged" there).
 * So the list is built from the SEND LOGS: a table wa_dead (phone, where we reached him, how many messages, our last message, read / unread), filled one source a step by wdd_tick() from the
 * 2-minute order-pack round (a source is rebuilt at most every 3 hours, ~150 s of work per step at most; one row per phone and source):
 *   · Cold      — wa_cold_cust: status active / done, at least one message sent, last message 3+ days ago (seg read / unread kept)
 *   · After     — wa_aft_plan: at least 2 messages sent in 60 days (the ladder itself stops after 4 unanswered)
 *   · B / C     — wa_ru_log: at least 2 sends in 30 days
 *   · Module A  — wa_camp_items: at least 2 sends (sent / delivered / read) in the latest 1.5 million rows
 * Out of the list: anybody who ever wrote to us (wa_contacts.last_in_at), opted out, ordered in 60 days. The Campaigns card (wa.dead_list in wa_needphoto.php) reads this table:
 * total, by where, by days since our last message, and a CSV in pieces (?size=1000&part=2). A customer who writes leaves the list at the next step. Setting wa_dead_days (3). Off: wa_dead_on = 0.
 */
if (!function_exists('wdd_tables')) {
    function wdd_tables(PDO $pdo): bool
    {
        static $ok = null; if ($ok !== null) return $ok;
        try { $pdo->exec("CREATE TABLE IF NOT EXISTS wa_dead (phone VARCHAR(12) NOT NULL, src VARCHAR(8) NOT NULL DEFAULT '', n INT NOT NULL DEFAULT 0, last_at DATETIME NULL, seg VARCHAR(8) NOT NULL DEFAULT '', built_at DATETIME NULL, PRIMARY KEY (phone, src), KEY k_src (src, built_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); return $ok = true; } catch (Throwable $e) { return $ok = false; }
    }
    function wdd_k10($p): string { return substr(preg_replace('/\D+/', '', (string)$p), -10); }
    /** The people to keep out: wrote to us, opted out, ordered in 60 days. */
    function wdd_out(PDO $pdo): array
    {
        $o = []; $d60 = date('Y-m-d H:i:s', time() - 60 * 86400);
        foreach (["SELECT phone FROM wa_contacts WHERE last_in_at IS NOT NULL OR optout = 1 OR camp_optout = 1", "SELECT phone FROM shop_orders WHERE created_at >= '$d60' AND phone IS NOT NULL AND phone <> ''", "SELECT phone FROM manual_orders WHERE order_date >= '$d60' AND phone IS NOT NULL AND phone <> ''"] as $sql) { try { foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN) as $p) $o[wdd_k10($p)] = 1; } catch (Throwable $e) { } }
        return $o;
    }
    function wdd_source_sql(string $src, string $d3): string
    {
        $d30 = date('Y-m-d H:i:s', time() - 30 * 86400); $d60 = date('Y-m-d H:i:s', time() - 60 * 86400);
        switch ($src) {
            case 'Cold': return "SELECT phone, n_sent n, last_sent_at last_at, seg FROM wa_cold_cust WHERE status IN ('active','done') AND n_sent >= 1 AND last_sent_at IS NOT NULL AND last_sent_at < '$d3'";
            case 'After': return "SELECT phone, COUNT(*) n, MAX(sent_at) last_at, '' seg FROM wa_aft_plan WHERE status = 'sent' AND sent_at >= '$d60' GROUP BY phone HAVING COUNT(*) >= 2 AND MAX(sent_at) < '$d3'";
            case 'B/C': return "SELECT phone, COUNT(*) n, MAX(at) last_at, '' seg FROM wa_ru_log WHERE ok = 1 AND at >= '$d30' AND id > (SELECT MAX(id) - 400000 FROM wa_ru_log) GROUP BY phone HAVING COUNT(*) >= 2 AND MAX(at) < '$d3'";
            case 'A': return "SELECT phone, COUNT(*) n, MAX(sent_at) last_at, '' seg FROM wa_camp_items WHERE status IN ('sent','delivered','read') AND sent_at >= '$d30' AND id > (SELECT MAX(id) - 1500000 FROM wa_camp_items) GROUP BY phone HAVING COUNT(*) >= 2 AND MAX(sent_at) < '$d3'";
        }
        return '';
    }
    /** One step: rebuilds ONE source (the oldest one that is 3+ hours old); the people who wrote since are dropped every step. Returns a note. */
    function wdd_tick(PDO $pdo): string
    {
        if ((string)setting_get($pdo, 'wa_dead_on', '1') === '0' || !wdd_tables($pdo)) return 'off';
        if ((int)setting_get($pdo, 'wdd_at', '0') > time() - 110) return 'wait'; setting_set($pdo, 'wdd_at', (string)time());
        if (!function_exists('wa_lock') || !wa_lock($pdo, 'wdd', 300)) return 'busy';
        @set_time_limit(130); $t0 = microtime(true); $st = json_decode((string)setting_get($pdo, 'wdd_state', ''), true); if (!is_array($st)) $st = []; $now = time(); $pick = ''; $oldest = $now;
        foreach (['Cold', 'After', 'B/C', 'A'] as $s) { $at = (int)($st[$s]['at'] ?? 0); if ($at < $now - 3 * 3600 && $at < $oldest) { $oldest = $at; $pick = $s; } }
        $out = wdd_out($pdo);
        // everybody who wrote / ordered / opted out leaves the list at once (every step)
        try { $gone = $pdo->query("SELECT phone FROM wa_dead")->fetchAll(PDO::FETCH_COLUMN); $del = $pdo->prepare("DELETE FROM wa_dead WHERE phone = ?"); $n = 0; foreach ($gone as $p) if (isset($out[wdd_k10($p)])) { $del->execute([$p]); $n++; } } catch (Throwable $e) { }
        if ($pick === '') return 'nothing to rebuild';
        $dd = max(1, (int)setting_get($pdo, 'wa_dead_days', '3')); $d3 = date('Y-m-d H:i:s', $now - $dd * 86400); $sql = wdd_source_sql($pick, $d3); $n = 0; $err = '';
        try { $q = $pdo->query($sql); $batch = []; $bt = date('Y-m-d H:i:s', $now);
            $ins = function (array $rows) use ($pdo, $pick, $bt) { if (!$rows) return; $v = []; foreach ($rows as $r) { $v[] = $r[0]; $v[] = substr($pick, 0, 8); $v[] = (int)$r[1]; $v[] = $r[2]; $v[] = (string)$r[3]; $v[] = $bt; }
                $pdo->prepare("REPLACE INTO wa_dead (phone, src, n, last_at, seg, built_at) VALUES " . implode(',', array_fill(0, count($rows), '(?, ?, ?, ?, ?, ?)')))->execute($v); };
            while ($r = $q->fetch(PDO::FETCH_NUM)) { $k = wdd_k10($r[0]); if (strlen($k) < 10 || isset($out[$k])) continue; $batch[] = [$k, $r[1], $r[2], $r[3]]; $n++; if (count($batch) >= 400) { $ins($batch); $batch = []; } if (microtime(true) - $t0 > ($pick === 'A' ? 110 : 45)) { $err = 'time'; break; } } if ($batch) $ins($batch);
            if ($err === '') $pdo->prepare("DELETE FROM wa_dead WHERE src = ? AND built_at < ?")->execute([substr($pick, 0, 8), $bt]);   // the people of an earlier build who are no longer in the source
        } catch (Throwable $e) { $err = substr($e->getMessage(), 0, 120); }
        $st[$pick] = ['at' => $now, 'n' => $n, 'secs' => round(microtime(true) - $t0, 1), 'err' => $err]; setting_set($pdo, 'wdd_state', json_encode($st));
        return $pick . ' ' . $n . ($err !== '' ? ' (' . $err . ')' : '');
    }
}
