<?php
/* Module A RESCUE + FLAG WATCHDOG (owner 25 Nov 2026: "every failed message is sent again as utility within 3-4 hours; a flag stops everything for 2 hours").
 *  wa_arescue_tick: a Module A message whose item failed for a marketing-only reason (131049 / 131050 / 130472) is sent again, on the spot, as a UTILITY twin (the same twins as the Lineup / After-Order rescue), newest failures first,
 *  once per item and once per customer a day; never to an opted-out customer or one who wrote since. Own speed ladder (setting wa_arsc_level, 1,000 -> 6,000 an hour, +500 an hour while the last rescues failed under 8%, back to 1,000 above 20%).
 *  Table wa_arsc (item_id). Off: wa_arsc = 0. The 7-Day Lineup's "To utility:" people go at a medium pace of their own: wa_arsc_held_hr an hour (default 8,000 since 4 Dec 2026 19:10, 6,000 since 15:00 (owner: "the day's utility must be done the same day"), at most a 60th of it a minute).
 *  wa_flag_watch: 5 or more receipts of Meta's spam flag (131048) in 30 minutes, anywhere, stop Module A, B, C, the rescue and the Cold funnel for 2 hours (setting wa_flag_pause_until; it uses the native holds of A / B / C). */
if (!function_exists('wa_arescue_tick')) {
    /** owner 5 Dec 2026: a number that gets the spam flag (131048) is taken out of the campaigns for 24 hours (camp_ok = 0, setting wa_num_flag_off_<id> = reopen time) and everything goes on at once from the other numbers; the all-stop only comes when no number is left. Returns the number of usable numbers left. */
    function wa_flag_isolate(PDO $pdo, array $counts, int $min, string $why): int
    {
        try { foreach ($counts as $nid => $n) { $nid = (int)$nid; if ($nid <= 0 || (int)$n < $min) continue;
                $r = $pdo->prepare("SELECT * FROM wa_numbers WHERE id = ?"); $r->execute([$nid]); $x = $r->fetch(PDO::FETCH_ASSOC);
                if (!$x || (int)$x['camp_ok'] !== 1 || !empty($x['retired'])) continue;
                $pdo->prepare("UPDATE wa_numbers SET camp_ok = 0 WHERE id = ?")->execute([$nid]); setting_set($pdo, 'wa_num_flag_off_' . $nid, (string)(time() + 86400));
                if (function_exists('wa_log')) wa_log($pdo, 'campaign', false, 'FLAG: number ' . $nid . ' (' . (string)$x['label'] . ') got ' . (int)$n . ' spam flags (131048) ' . $why . ': it is switched off for campaigns for 24 hours; the other numbers go on at once'); }
            return (int)$pdo->query("SELECT COUNT(*) FROM wa_numbers WHERE camp_ok = 1 AND retired = 0 AND `hold` = 0")->fetchColumn();
        } catch (Throwable $e) { return 1; }
    }
    /** the 24 hours are over: the number is switched on again */
    function wa_flag_reopen(PDO $pdo): void
    {
        try { foreach ($pdo->query("SELECT setting_key, setting_value FROM hrms_settings WHERE setting_key LIKE 'wa_num_flag_off%'")->fetchAll(PDO::FETCH_NUM) as $r) { $t = (int)$r[1]; if ($t > 0 && $t <= time()) { $nid = (int)substr((string)$r[0], strlen('wa_num_flag_off_')); if ($nid > 0) { $pdo->prepare("UPDATE wa_numbers SET camp_ok = 1 WHERE id = ?")->execute([$nid]); setting_set($pdo, (string)$r[0], '0'); if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, 'FLAG: number ' . $nid . ' is switched on again for campaigns (24 hours over)'); } } }
        } catch (Throwable $e) { }
    }
    function wa_flag_paused(PDO $pdo): bool { try { return (int)setting_get($pdo, 'wa_flag_pause_until', '0') > time(); } catch (Throwable $e) { return false; } }
    function wa_flag_watch(PDO $pdo): bool
    {
        if (function_exists('wa_flag_reopen')) wa_flag_reopen($pdo);
        if ((int)setting_get($pdo, 'wa_flag_chk_at', '0') > time() - 120) return wa_flag_paused($pdo); setting_set($pdo, 'wa_flag_chk_at', (string)time());
        try { $q = $pdo->prepare("SELECT COUNT(*) FROM wa_messages WHERE id > (SELECT MAX(id) - 60000 FROM wa_messages) AND dir = 'out' AND status = 'failed' AND err_code = 131048 AND COALESCE(who, '') <> 'emp' AND ts >= ?"); $q->execute([date('Y-m-d H:i:s', time() - 1800)]); $n = (int)$q->fetchColumn();   /* owner 5 Dec 2026: employee chat messages (who = emp) do not count for the flag watch */
            /* owner 5 Dec 2026: the NUMBER that gets the flags is switched off for 24 hours and the others go on at once; the all-stop only comes when no number is left, or when the flags are spread thin over the numbers (20 or more) */
            if ($n >= 5) { $q3 = $pdo->prepare("SELECT number_id, COUNT(*) FROM wa_messages WHERE id > (SELECT MAX(id) - 60000 FROM wa_messages) AND dir = 'out' AND status = 'failed' AND err_code = 131048 AND COALESCE(who, '') <> 'emp' AND ts >= ? GROUP BY number_id"); $q3->execute([date('Y-m-d H:i:s', time() - 1800)]); $per = []; foreach ($q3->fetchAll(PDO::FETCH_NUM) as $r3) $per[(int)$r3[0]] = (int)$r3[1];
                if ($per && max($per) >= 5) { if (wa_flag_isolate($pdo, $per, 5, 'in 30 minutes') > 0) $n = 0; } elseif ($n < 20) $n = 0; }
            if ($n >= 5 && !wa_flag_paused($pdo)) { $u = time() + 50 * 60;   /* owner 5 Dec 2026: a spam flag stops things for 50 minutes at most */ setting_set($pdo, 'wa_flag_pause_until', (string)$u); setting_set($pdo, 'wa_dq_hold_until', (string)max((int)setting_get($pdo, 'wa_dq_hold_until', '0'), $u)); setting_set($pdo, 'wa_ru_pause_until', (string)max((int)setting_get($pdo, 'wa_ru_pause_until', '0'), $u)); setting_set($pdo, 'wa_rc_pause_until', (string)max((int)setting_get($pdo, 'wa_rc_pause_until', '0'), $u)); setting_set($pdo, 'wa_arsc_level', '1000');
                if (function_exists('wa_log')) wa_log($pdo, 'campaign', false, 'FLAG WATCH: ' . $n . ' spam-flag receipts (131048) in 30 minutes: Module A, B, C, the rescue and Cold stop for 2 hours (owner rule)'); } } catch (Throwable $e) { }
        return wa_flag_paused($pdo);
    }
    /** 🧪 owner 5-6 Dec 2026: the locked numbers (wa_probe_nums, default 6,9,10,12) are tested step by step with rescue people: every 20 minutes the batch grows 20 · 50 · 100 · 200 · 500 · 1,000 · 2,000; when the last step starts the number is UNLOCKED and joins the normal line (the 8,000 an hour ladder).
     *  Safety (6 Dec rebuild after 3,000 spam receipts): ONE runner at a time (MySQL lock), the stop check reads the DATABASE - every probe message of the last 3 hours - and one spam (131048) or payment (131042) receipt stops that number for good and locks it again; the step window and its count are counted from the database, 80 messages at most per run.
     *  Setting wa_probe_on = 0 stops everything; wa_probe_after = unix time before which nothing is sent. State: wa_probe_state. */
    function wa_probe_tick(PDO $pdo, int $now): void
    {
        if ((string)setting_get($pdo, 'wa_probe_on', '1') === '0' || (int)setting_get($pdo, 'wa_probe_after', '0') > $now || !function_exists('wln_twins') || !function_exists('wa_send_tpl_one') || !function_exists('wa_camp_tpl')) return;
        $gl = null; try { $gl = $pdo->prepare('SELECT GET_LOCK(?, 0)'); $gl->execute(['wa_probe_run']); if ((int)$gl->fetchColumn() !== 1) return; } catch (Throwable $e) { return; }
        try {
            $ids = array_values(array_filter(array_map('intval', explode(',', (string)setting_get($pdo, 'wa_probe_nums', '6,9,10,12'))))); if (!$ids) return;
            try { $__ret = $pdo->query('SELECT id FROM wa_numbers WHERE retired = 1')->fetchAll(PDO::FETCH_COLUMN); $ids = array_values(array_diff($ids, array_map('intval', $__ret))); } catch (Throwable $e) { }   // a retired number (#6) is never tested
            if (!$ids) return;
            $st = json_decode((string)setting_get($pdo, 'wa_probe_state', ''), true); $st = is_array($st) ? $st : []; $mo = implode(',', wln_mkt_codes()); $lad = [20, 50, 100, 200, 500, 1000, 2000]; $last = count($lad) - 1; $why = 'probe number ';
            foreach ($ids as $id) {
                $s = $st[$id] ?? []; $s += ['stop' => 0, 'lv' => 0, 'win_at' => 0, 'sent' => 0, 'unlocked' => 0, 'note' => '']; if (empty($s['t0'])) $s['t0'] = $now; if (!empty($s['stop']) || !empty($s['unlocked'])) { $st[$id] = $s; continue; }
                try {
                    /* 1) the stop check: the database, every probe message of this number in the last 3 hours */
                    $q = $pdo->prepare("SELECT m.err_code, COUNT(*) FROM wa_arsc a JOIN wa_messages m ON (m.wamid COLLATE utf8mb4_unicode_ci) = (a.wamid COLLATE utf8mb4_unicode_ci) WHERE a.why = ? AND a.at >= ? AND m.id > (SELECT MAX(id) - 600000 FROM wa_messages) AND m.status = 'failed' AND m.err_code IN (131048, 131042) GROUP BY m.err_code"); $q->execute([$why . $id, date('Y-m-d H:i:s', max((int)($s['t0'] ?? 0), $now - 10800))]);
                    /* only messages of THIS run of the ladder (6 Dec: 900 old spam receipts of the earlier test stopped #9 and #10 at the first look) */
                    $bad = 0; $bw = ''; foreach ($q->fetchAll(PDO::FETCH_NUM) as $r) { $bad += (int)$r[1]; $bw = (int)$r[0] === 131048 ? 'spam flag (131048)' : 'payment error (131042)'; }
                    if ($bad > 0) { $s['stop'] = 1; $s['note'] = date('H:i') . ' STOPPED: ' . $bw . ' on ' . $bad . ' probe message(s) at step ' . $lad[min((int)$s['lv'], $last)] . '; the number stays locked'; $st[$id] = $s; try { $pdo->prepare("UPDATE wa_numbers SET camp_ok = 0, `hold` = 1 WHERE id = ?")->execute([$id]); } catch (Throwable $e) { } if (function_exists('wa_log')) wa_log($pdo, 'campaign', false, 'PROBE number ' . $id . ': ' . $s['note']); continue; }
                    /* 2) the step window (20 minutes), counted from the database */
                    if ((int)$s['win_at'] <= 0) { $s['win_at'] = $now; $s['lv'] = 0; $s['t0'] = $now; }
                    $cnt = $pdo->prepare("SELECT COUNT(*) FROM wa_arsc WHERE why = ? AND at >= ?"); $cnt->execute([$why . $id, date('Y-m-d H:i:s', (int)$s['win_at'])]); $done = (int)$cnt->fetchColumn(); $target = $lad[min((int)$s['lv'], $last)];
                    if ($now - (int)$s['win_at'] >= 1200) { if ($done >= (int)ceil($target * 0.5)) { if ((int)$s['lv'] < $last) $s['lv'] = (int)$s['lv'] + 1; } $s['win_at'] = $now; $done = 0; $target = $lad[min((int)$s['lv'], $last)]; }   // fewer than half of the step went (nobody to send to): the same step again
                    if ((int)$s['lv'] >= $last) { try { $pdo->prepare("UPDATE wa_numbers SET camp_ok = 1, `hold` = 0 WHERE id = ?")->execute([$id]); } catch (Throwable $e) { } $s['unlocked'] = 1; setting_set($pdo, 'wa_half_until_' . $id, (string)($now + 86400)); $s['note'] = date('H:i') . ' the last step (' . $target . ') started: UNLOCKED, 50% of its daily limit for 24 hours, then normal'; $st[$id] = $s; if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, 'PROBE number ' . $id . ': ' . $s['note']); continue; }
                    $want = min(80, $target - $done); if ($want <= 0) { $s['note'] = date('H:i') . ' step ' . $target . ': ' . $done . ' sent, waiting for the window'; $st[$id] = $s; continue; }
                    /* 3) send up to $want rescue people from this number */
                    $nr = $pdo->prepare("SELECT * FROM wa_numbers WHERE id = ?"); $nr->execute([$id]); $n = $nr->fetch(PDO::FETCH_ASSOC); if (!$n || trim((string)($n['phone_id'] ?? '')) === '') { $s['note'] = date('H:i') . ' no such number'; $st[$id] = $s; continue; }
                    $wb = function_exists('wa_waba_of') ? wa_waba_of($n) : ''; $sent = 0; $tries = 0;
                    $q = $pdo->prepare("SELECT i.id, i.phone, c.tpl_id FROM wa_camp_items i JOIN wa_campaigns c ON c.id = i.camp_id LEFT JOIN wa_arsc a ON a.item_id = i.id WHERE i.id > (SELECT MAX(id) - 400000 FROM wa_camp_items) AND (i.sent_at >= ? OR i.sent_at IS NULL) AND a.item_id IS NULL AND ((i.status = 'failed' AND i.err_code IN ($mo)) OR (i.status = 'skipped' AND i.err LIKE 'To utility:%')) AND COALESCE(i.variant, 'M') <> 'U' ORDER BY RAND() LIMIT " . ($want * 3)); $q->execute([date('Y-m-d H:i:s', $now - 12 * 3600)]);
                    $pp = json_decode((string)setting_get($pdo, 'wa_ru_tpl_pause', ''), true); $pp = is_array($pp) ? $pp : []; $clm = $pdo->prepare("INSERT IGNORE INTO wa_arsc (item_id, phone, at, ok, tpl_id, code, wamid, why) VALUES (?, ?, ?, 0, 0, 0, '', 'probe')"); $refusal = '';
                    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                        if ($sent >= $want || $tries >= $want * 3) break; $ph = (string)$r['phone']; $clm->execute([(int)$r['id'], $ph, date('Y-m-d H:i:s')]); if ($clm->rowCount() !== 1) continue; $tries++;
                        $c = function_exists('wa_contact') ? wa_contact($pdo, $ph) : null; $ok1 = false;
                        if ($c && empty($c['optout']) && empty($c['camp_optout'])) { foreach (wln_twins($pdo, $ph, 'all', 0, (int)$r['tpl_id']) as [$tid, $key]) { if ((int)($pp[$tid] ?? 0) > $now) continue; $t = wa_camp_tpl($pdo, (int)$tid, true, 0); if (!$t || (int)($t['nvars'] ?? 0) > 1 || !in_array($wb, (array)($t['ok_wabas'] ?? []), true)) continue;
                            $num = ['id' => $id, 'q' => 'GREEN', 'phone_id' => (string)$n['phone_id'], 'cap' => 1000, 'used' => 0, 'left' => 1000]; if (!empty($t['by_waba'][$wb])) $num['tm'] = $t['by_waba'][$wb];
                            $nm = function_exists('wd_name') ? wd_name($c) : 'ji'; if ($nm === 'ji' && preg_match('/\{\{1\}\}\s*ji\b/iu', (string)($t['body'] ?? ''))) $nm = "Sir/Ma'am";
                            $res = wa_send_tpl_one($pdo, $c, $t, $num, (int)($t['nvars'] ?? 0) ? [$nm] : [], 'followup'); if (!empty($res[0])) { $pdo->prepare("UPDATE wa_arsc SET ok = 1, tpl_id = ?, wamid = ?, why = ?, at = ? WHERE item_id = ?")->execute([(int)$tid, (string)($res[1] ?? ''), $why . $id, date('Y-m-d H:i:s'), (int)$r['id']]); $sent++; $ok1 = true; break; }
                            $refusal = mb_substr((string)($res[1] ?? ''), 0, 80); } }
                        if (!$ok1) { try { $pdo->prepare("DELETE FROM wa_arsc WHERE item_id = ? AND why = 'probe'")->execute([(int)$r['id']]); } catch (Throwable $e) { } } }   // not sent: the normal rescue takes him
                    $s['sent'] = (int)$s['sent'] + $sent; $s['note'] = date('H:i') . ' step ' . $target . ': ' . ($done + $sent) . ' sent in this window (this run ' . $sent . ', total ' . $s['sent'] . ')' . ($sent === 0 && $refusal !== '' ? ' · last refusal: ' . $refusal : ''); $st[$id] = $s;
                } catch (Throwable $e) { $s['note'] = date('H:i') . ' error ' . mb_substr($e->getMessage(), 0, 80); $st[$id] = $s; }
            }
            setting_set($pdo, 'wa_probe_state', json_encode($st));
        } finally { try { $rl = $pdo->prepare('SELECT RELEASE_LOCK(?)'); $rl->execute(['wa_probe_run']); $rl->fetchColumn(); } catch (Throwable $e) { } }
    }
    /** 🐕 owner 6 Dec 2026: "no campaign may ever stay stopped: if a message has trouble, take another message; if a number has trouble, take another number - never stop, always change."
     *  Every 2 minutes: a campaign that was paused BY META'S ANSWER (template disabled / paused / not found / policy: 132000 132001 132005 132007 132012 132015 132016) gets the best other template
     *  of the same category (approved on 3+ accounts, nothing paused or disabled, no media, not more blanks than the campaign fills, the one other running campaigns of the day use first) and is started again.
     *  A payment stop (131042) of ONE number: the number is already left out for 3 hours by the sender, so the campaign is started again on the other numbers. Paused by hand (no Meta note) = left alone.
     *  At most 6 changes a day per campaign (then the owner is told in the log). Setting wa_cwd_on = 0 turns it off. */
    function wa_camp_watchdog(PDO $pdo, int $now): void
    {
        if ((string)setting_get($pdo, 'wa_cwd_on', '1') === '0' || (int)setting_get($pdo, 'wa_cwd_at', '0') > $now - 120) return;
        setting_set($pdo, 'wa_cwd_at', (string)$now);
        $rows = $pdo->query("SELECT id, tpl_id, note, vars, created_at FROM wa_campaigns WHERE status = 'paused' AND finished_at IS NULL AND created_at >= NOW() - INTERVAL 4 DAY AND (note LIKE 'Meta stopped the sending:%' OR note LIKE '%131042%') ORDER BY id DESC LIMIT 6")->fetchAll(PDO::FETCH_ASSOC); if (!$rows) return;
        $cnt = json_decode((string)setting_get($pdo, 'wa_cwd_count', ''), true); $cnt = is_array($cnt) ? $cnt : []; $day = date('Ymd', $now); $pp = json_decode((string)setting_get($pdo, 'wa_ru_tpl_pause', ''), true); $pp = is_array($pp) ? $pp : [];
        foreach ($rows as $c) {
            $id = (int)$c['id']; $k = $id . '_' . $day; if ((int)($cnt[$k] ?? 0) >= 6) { continue; }
            $note = (string)$c['note']; $pay = strpos($note, '131042') !== false; $new = 0; $nm = '';
            if (!$pay) {
                if (!preg_match('/\b(132000|132001|132005|132007|132012|132015|132016)\b/', $note)) continue;   // token / account problems (190, 131031) cannot be fixed by another message
                $cur = $pdo->prepare("SELECT UPPER(COALESCE(category, '')) FROM wa_templates WHERE id = ?"); $cur->execute([(int)$c['tpl_id']]); $cat = (string)$cur->fetchColumn(); if ($cat === '') $cat = 'MARKETING';
                $vj = json_decode((string)$c['vars'], true); $nv = is_array($vj) ? count($vj) : 1;
                $used = []; foreach ($pdo->query("SELECT tpl_id, COUNT(*) n FROM wa_campaigns WHERE status = 'running' AND created_at >= CURDATE() GROUP BY tpl_id")->fetchAll(PDO::FETCH_ASSOC) as $r) $used[(int)$r['tpl_id']] = (int)$r['n'];
                $q = $pdo->prepare("SELECT t.id, t.name, t.body, SUM(w.status = 'APPROVED') ap, SUM(w.status IN ('PAUSED', 'DISABLED', 'REJECTED')) bad FROM wa_templates t JOIN wa_tpl_waba w ON w.tpl_id = t.id WHERE UPPER(t.category) = ? AND COALESCE(t.header_format, '') IN ('', 'TEXT') AND t.id <> ? AND t.name NOT LIKE 'tmph_fu_%' AND t.name NOT LIKE 'rs%' GROUP BY t.id HAVING ap >= 3 AND bad = 0 LIMIT 300"); $q->execute([$cat, (int)$c['tpl_id']]);
                $best = null; $bs = -1;
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $t) { $tid = (int)$t['id']; if ((int)($pp[$tid] ?? 0) > $now) continue; preg_match_all('/\{\{(\d+)\}\}/', (string)$t['body'], $m); if (count(array_unique($m[1])) > $nv) continue;
                    $s24 = $pdo->prepare("SELECT COUNT(*) FROM wa_camp_items i JOIN wa_campaigns cc ON cc.id = i.camp_id WHERE cc.tpl_id = ? AND i.sent_at >= NOW() - INTERVAL 24 HOUR AND i.status = 'sent'"); $s24->execute([$tid]); $sc = ((int)($used[$tid] ?? 0)) * 1000000 + (int)$s24->fetchColumn(); if ($sc > $bs) { $bs = $sc; $best = $t; } }
                if (!$best) { if (function_exists('wa_log')) wa_log($pdo, 'campaign', false, '#' . $id . ' stays paused: no other usable ' . strtolower($cat) . ' message found'); $cnt[$k] = 6; continue; }
                $new = (int)$best['id']; $nm = (string)$best['name'];
            }
            $note2 = date('d M H:i') . ' ' . ($pay ? 'payment problem of one number: started again, the other numbers send' : 'the message was stopped by Meta; changed to #' . $new . ' ' . $nm . ' and started again (automatic)');
            if ($new > 0) $pdo->prepare("UPDATE wa_campaigns SET tpl_id = ?, status = 'running', note = ?, last_tick = NULL WHERE id = ? AND status = 'paused'")->execute([$new, mb_substr($note2, 0, 200), $id]);
            else $pdo->prepare("UPDATE wa_campaigns SET status = 'running', note = ?, last_tick = NULL WHERE id = ? AND status = 'paused'")->execute([mb_substr($note2, 0, 200), $id]);
            $cnt[$k] = (int)($cnt[$k] ?? 0) + 1; if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, '#' . $id . ': ' . $note2);
        }
        if (count($cnt) > 60) $cnt = array_slice($cnt, -30, null, true); setting_set($pdo, 'wa_cwd_count', json_encode($cnt));
    }
    function wa_arescue_tick(PDO $pdo, int $now, int $capMax = 120, int $budget = 12): int
    {
        /* 🔥 owner 4 Dec 2026: the topic utility wordings of the rescue (ln_hot_*: name, season, stock clearance, price down, emojis, order / list / offer buttons) are made and sent to Meta from here (at most once in 5 minutes, before any pause: making a template sends nothing) - the Lineup tick that makes the others returns early while the Lineup is off. Each try is noted in wa_arsc_made */
        if ((string)setting_get($pdo, 'wa_arsc', '1') !== '0' && function_exists('wl_make_templates') && function_exists('wl_tpl_ids') && function_exists('wl_pack') && function_exists('wa_lock') && ($__ti = wl_tpl_ids($pdo)) !== null && count(array_filter(array_keys(wl_pack()), function ($k) use ($__ti) { return strpos($k, 'ln_hot_') === 0 && empty($__ti[$k]); })) > 0 && wa_lock($pdo, 'wlmake', 300)) {
            try { $__mk = wl_make_templates($pdo, 0, 'ln_hot_'); setting_set($pdo, 'wa_arsc_made', date('Y-m-d H:i:s') . ' made ' . (int)$__mk['made'] . ', sent ' . (int)$__mk['sent'] . ($__mk['failed'] ? ' · ' . mb_substr(implode(' | ', $__mk['failed']), 0, 600) : '')); } catch (Throwable $e) { try { setting_set($pdo, 'wa_arsc_made', date('Y-m-d H:i:s') . ' error: ' . mb_substr($e->getMessage(), 0, 300)); } catch (Throwable $e2) { } } }
        if ((string)setting_get($pdo, 'wa_arsc', '1') === '0') return 0; if (wa_flag_watch($pdo)) { setting_set($pdo, 'wa_arsc_note', date('H:i') . ' paused: flag watch'); return 0; }
        try { if (function_exists('wa_probe_tick')) wa_probe_tick($pdo, $now); } catch (Throwable $e) { }
        try { if (function_exists('wa_camp_watchdog')) wa_camp_watchdog($pdo, $now); } catch (Throwable $e) { }
        if (!function_exists('wln_twins') || !function_exists('wln_send_any') || !function_exists('wln_mkt_codes')) { setting_set($pdo, 'wa_arsc_note', date('H:i') . ' Lineup functions not loaded here'); return 0; }
        try { $pdo->exec("CREATE TABLE IF NOT EXISTS wa_arsc (item_id BIGINT NOT NULL PRIMARY KEY, phone VARCHAR(20) NOT NULL, at DATETIME NOT NULL, ok TINYINT NOT NULL DEFAULT 0, tpl_id INT NOT NULL DEFAULT 0, code INT NOT NULL DEFAULT 0, wamid VARCHAR(80) NOT NULL DEFAULT '', why VARCHAR(100) NOT NULL DEFAULT '', KEY k_ph (phone), KEY k_at (at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Throwable $e) { return 0; }
        $lvl = max(4000, min(8000, (int)setting_get($pdo, 'wa_arsc_level', '4000')));   /* owner 5 Dec 2026: the ladder starts at 4,000: 4,000 · 4,500 · 5,500 · 7,000 · 8,000 */ $h1 = date('Y-m-d H:i:s', $now - 3600);
        // the hourly step: the receipts of the rescues of 2 hours to 15 minutes ago
        try { if ((int)setting_get($pdo, 'wa_arsc_step_at', '0') < $now - 3600) { setting_set($pdo, 'wa_arsc_step_at', (string)$now); $r = $pdo->prepare("SELECT COUNT(*), SUM(m.status = 'failed') FROM wa_arsc a JOIN wa_messages m ON (m.wamid COLLATE utf8mb4_unicode_ci) = (a.wamid COLLATE utf8mb4_unicode_ci) WHERE a.ok = 1 AND a.at >= ? AND a.at <= ?"); $r->execute([date('Y-m-d H:i:s', $now - 7200), date('Y-m-d H:i:s', $now - 900)]); $x = $r->fetch(PDO::FETCH_NUM); $n = (int)$x[0]; $f = (int)$x[1];
                /* owner 27 Nov 2026: a "utility" message whose receipts fail with Meta's MARKETING limit (131049) is marketing for Meta, whatever our list says (rs3085: 3,583 of 7,447 failed while the other message failed 2 of 10,884): it is taken out of every rescue and of Module B for 24 hours, and the log says so */
                try { $bq = $pdo->prepare("SELECT a.tpl_id, COUNT(*), SUM(m.status = 'failed' AND m.err_code = 131049) FROM wa_arsc a JOIN wa_messages m ON (m.wamid COLLATE utf8mb4_unicode_ci) = (a.wamid COLLATE utf8mb4_unicode_ci) WHERE a.ok = 1 AND a.at >= ? AND a.at <= ? GROUP BY a.tpl_id"); $bq->execute([date('Y-m-d H:i:s', $now - 7200), date('Y-m-d H:i:s', $now - 600)]); $pp = json_decode((string)setting_get($pdo, 'wa_ru_tpl_pause', ''), true); $pp = is_array($pp) ? $pp : []; $chg = false;
                    foreach ($bq->fetchAll(PDO::FETCH_NUM) as $b) if ((int)$b[1] >= 100 && (int)$b[2] / max(1, (int)$b[1]) >= 0.15 && (int)($pp[(int)$b[0]] ?? 0) < $now + 3600) { $pp[(int)$b[0]] = $now + 86400; $chg = true; if (function_exists('wa_log')) wa_log($pdo, 'campaign', false, 'Rescue: utility message #' . (int)$b[0] . ' is counted as marketing by Meta (' . (int)$b[2] . ' of ' . (int)$b[1] . ' failed with 131049 in 2 hours); it is not used for 24 hours'); }
                    if ($chg) setting_set($pdo, 'wa_ru_tpl_pause', json_encode($pp)); } catch (Throwable $e) { }
                if ($n >= 200) { $__lad = [4000, 4500, 5500, 7000, 8000]; $__nx = $lvl; foreach ($__lad as $__v) if ($__v > $lvl) { $__nx = $__v; break; } $new = $f / max(1, $n) >= 0.20 ? 4000 : ($f / max(1, $n) < 0.08 ? $__nx : $lvl); if ($new !== $lvl) { setting_set($pdo, 'wa_arsc_level', (string)$new); $lvl = $new; } setting_set($pdo, 'wa_arsc_last', json_encode(['at' => $now, 'n' => $n, 'failed' => $f, 'level' => $lvl])); } } } catch (Throwable $e) { }
        try { $q = $pdo->prepare("SELECT COUNT(*) FROM wa_arsc WHERE at >= ? AND ok = 1"); $q->execute([$h1]); $used = (int)$q->fetchColumn(); } catch (Throwable $e) { return 0; }
        /* owner 4 Dec 2026 ("the day's utility must be done the same day", 6,000 an hour): the handed-over Meta-held people have their OWN hourly pace (wa_arsc_held_hr, below) - they no longer wait behind the failures' hourly level */
        $usedH = 0; try { $q = $pdo->prepare("SELECT COUNT(*) FROM wa_arsc a JOIN wa_camp_items i ON i.id = a.item_id WHERE a.at >= ? AND a.ok = 1 AND i.status = 'skipped' AND i.err LIKE 'To utility:%'"); $q->execute([$h1]); $usedH = (int)$q->fetchColumn(); } catch (Throwable $e) { }
        $room = max(0, $lvl - max(0, $used - $usedH)); if ($room <= 0) setting_set($pdo, 'wa_arsc_note', date('H:i') . ' hourly level of the failures used (' . $lvl . ')');
        $mo = implode(',', wln_mkt_codes()); $t0 = microtime(true); $n = 0; $nF = 0; $cap = min($room, $capMax);
        /* owner 26 Nov 2026: the campaign's own retry engine turns a failed row into 'retry' (or 'skipped') within minutes; the rescue looked only at 'sent' / 'failed' rows, so 4,000 of 5,700 failed people were never seen */
        try { $q = $pdo->prepare("SELECT i.id, i.camp_id, i.phone, i.err_code, i.sent_at, c.tpl_id FROM wa_camp_items i JOIN wa_campaigns c ON c.id = i.camp_id LEFT JOIN wa_arsc a ON a.item_id = i.id WHERE i.id > (SELECT MAX(id) - 400000 FROM wa_camp_items) AND i.sent_at >= ? AND a.item_id IS NULL AND ((i.status = 'failed' AND i.err_code IN ($mo)) OR (i.status IN ('sent', 'retry', 'skipped') AND i.last_status = 'failed' AND i.err_code IN ($mo))) AND COALESCE(i.variant, 'M') <> 'U' ORDER BY i.id DESC LIMIT " . max(1, $cap * 3)); $q->execute([date('Y-m-d H:i:s', $now - 12 * 3600)]); $rows = $q->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { setting_set($pdo, 'wa_arsc_note', date('H:i') . ' query failed: ' . mb_substr($e->getMessage(), 0, 80)); return 0; }
        /* owner 4 Dec 2026 ("marketing fails -> utility, that is our rule"): the people a 7-Day Lineup campaign handed over without a marketing try - Meta holds marketing to them (131049 / 131050 / 130472), or the
           campaign's message is not approved on the sending numbers - are rows marked "To utility:" (wa_held_util_err) with no send time; they take turns with the failures (from the campaigns of the last 12 hours) */
        try { $q2 = $pdo->prepare("SELECT i.id, i.camp_id, i.phone, i.err_code, c.created_at AS sent_at, c.tpl_id FROM wa_campaigns c JOIN wa_camp_items i ON i.camp_id = c.id LEFT JOIN wa_arsc a ON a.item_id = i.id WHERE c.created_at >= ? AND i.status = 'skipped' AND i.err LIKE 'To utility:%' AND a.item_id IS NULL ORDER BY i.id LIMIT " . ($capMax * 3)); $q2->execute([date('Y-m-d H:i:s', $now - 24 * 3600)]); $hl = $q2->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { $hl = []; }
        /* owner 4 Dec 2026: the Lineup people go at a MEDIUM pace - "not too fast, not too slow": wa_arsc_held_hr an hour (default 1,500), spread evenly (at most a 60th of it a minute) */
        $hHr = max(0, min(12000, (int)setting_get($pdo, 'wa_arsc_held_hr', '8000')));   /* owner 4 Dec 2026 19:10: "6,000 -> 8,000 an hour, so it finishes fast" */ $hRoom = 0; $hUsed = 0; $hn = 0;
        if ($hl) { try { $hq = $pdo->prepare("SELECT COUNT(*), SUM(a.at >= ?) FROM wa_arsc a JOIN wa_camp_items i ON i.id = a.item_id WHERE a.at >= ? AND a.ok = 1 AND i.status = 'skipped' AND i.err LIKE 'To utility:%'"); $hq->execute([date('Y-m-d H:i:00', $now), $h1]);   /* 4 Dec 2026: the minute's share is counted from the start of THIS minute (the last 60 seconds held the whole previous minute, so the lanes that start together found no room every other minute); the rolling hour still stops at wa_arsc_held_hr */ $hx = $hq->fetch(PDO::FETCH_NUM) ?: [0, 0]; $hUsed = (int)$hx[0];
            $__ln = max(1, min(8, (int)setting_get($pdo, 'wa_arsc_lanes', '8'))); $hRoom = max(0, min($hHr - $hUsed, (int)ceil($hHr / 60) - (int)$hx[1], (int)ceil($hHr / 60 / $__ln)));   /* 8 lanes start together: each takes its own share of the minute (6,000 an hour = 100 a minute = 13 a lane), so the hour goes evenly */ } catch (Throwable $e) { $hRoom = 0; }
            foreach ($hl as &$__h) $__h['held'] = 1; unset($__h); }
        if ($hl) { $mx = []; for ($k = 0, $kn = max(count($rows), count($hl)); $k < $kn; $k++) { if (isset($rows[$k])) $mx[] = $rows[$k]; if (isset($hl[$k])) $mx[] = $hl[$k]; } $rows = $mx; }   // one failure, one handed-over person, in turn: a big campaign's failures never starve the Lineup people (they have 12 hours from the making)
        $clm = $pdo->prepare("INSERT IGNORE INTO wa_arsc (item_id, phone, at, ok, tpl_id, code, wamid, why) VALUES (?, ?, ?, 0, 0, ?, '', 'claimed')"); $fin = $pdo->prepare("UPDATE wa_arsc SET ok = ?, tpl_id = ?, wamid = ?, why = ?, at = ? WHERE item_id = ?"); $seen = [];   /* several rescuers at the same time: a row is claimed with one INSERT before anything is sent */
        $day = date('Y-m-d H:i:s', $now - 86400); $dq = $pdo->prepare("SELECT 1 FROM wa_arsc WHERE phone = ? AND ok = 1 AND at >= ? LIMIT 1"); $rq = $pdo->prepare("SELECT 1 FROM wa_ru_log WHERE phone = ? AND ok = 1 AND at >= ? LIMIT 1");
        $__tm = ['prep' => round(microtime(true) - $t0, 2), 'claim' => 0.0, 'chk' => 0.0, 'twins' => 0.0, 'send' => 0.0, 'tries' => 0];   /* 4 Dec 2026: where the 40 seconds go (setting wa_arsc_tm; read-only information) */
        foreach ($rows as $r) {
            if (microtime(true) - $t0 > $budget || $n >= $capMax) break; if (empty($r['held']) && $nF >= $cap) continue;   /* the failures stop at their level; the handed-over people go on at their own pace */ $ph = (string)$r['phone']; $iid = (int)$r['id']; $code = (int)$r['err_code'];
            if (!empty($r['held']) && $hn >= $hRoom) continue;   // the Lineup people's medium pace is used for now: they wait for the next minute (unclaimed)
            $__a = microtime(true); $clm->execute([$iid, $ph, date('Y-m-d H:i:s'), $code]); $__tm['claim'] += microtime(true) - $__a; if ($clm->rowCount() !== 1) continue; $__a = microtime(true);   // another rescuer has it
            $f = function ($ok, $tid, $wamid, $why) use ($fin, $iid) { $fin->execute([$ok, $tid, $wamid, $why, date('Y-m-d H:i:s'), $iid]); };
            if (isset($seen[$ph])) { $f(0, 0, '', 'same customer in this round'); continue; } $seen[$ph] = 1;
            $dq->execute([$ph, $day]); if ($dq->fetchColumn()) { $f(0, 0, '', 'already rescued today'); continue; }
            $rq->execute([$ph, $day]); if ($rq->fetchColumn()) { $f(0, 0, '', 'got a Module B/C utility today'); continue; }
            $c = function_exists('wa_contact') ? wa_contact($pdo, $ph) : null; if (!$c) { $f(0, 0, '', 'no contact'); continue; }
            if (!empty($c['optout']) || !empty($c['camp_optout'])) { $f(0, 0, '', 'opted out'); continue; }
            if (!empty($c['last_in_at']) && (int)strtotime((string)$c['last_in_at']) > (int)strtotime((string)$r['sent_at'])) { $f(0, 0, '', 'he wrote since'); continue; }
            $__tm['chk'] += microtime(true) - $__a; $__a = microtime(true);
            $done = false; $__ro = []; if (function_exists('wln_reorder_pick')) { try { $__ro = wln_reorder_pick($pdo, $ph); if (!$__ro && function_exists('wln_enquiry_pick')) $__ro = wln_enquiry_pick($pdo, $ph); } catch (Throwable $e) { $__ro = []; } }   /* 🛒 owner 4 Dec 2026: a buyer (last order 20+ days ago) gets a REORDER message with his own perfume first */
            foreach ($__ro as [$tid, $pf]) { $__tm['tries']++; $res = wln_send_any($pdo, $c, $tid, (string)$pf); if ($res[0]) { $f(1, $tid, (string)($res[3] ?? ''), (!empty($__ro) && function_exists('wln_enquiry_pick') ? 'rescued (reorder/enquiry)' : 'rescued (reorder)')); $n++; if (!empty($r['held'])) $hn++; else $nF++; $done = true; break; } }
            if ($done) { $__tm['send'] += microtime(true) - $__a; continue; }
            $tw = wln_twins($pdo, $ph, 'all', 0, (int)$r['tpl_id']); $__tm['twins'] += microtime(true) - $__a; if (!$tw) { $f(0, 0, '', 'no utility message left'); continue; }
            $__a = microtime(true); $__tr = []; foreach ($tw as [$tid, $key]) { $__tm['tries']++; $__tr[] = $tid; $res = wln_send_any($pdo, $c, $tid); if ($res[0]) { $f(1, $tid, (string)($res[3] ?? ''), 'rescued'); $n++; if (!empty($r['held'])) $hn++; else $nF++; $done = true; break; } }
            $__tm['send'] += microtime(true) - $__a; if (!$done) $f(0, 0, '', 'no utility message could go' . (isset($res[1]) && (string)$res[1] !== '' ? ': ' . mb_substr(preg_replace('/\d{10,}/', '#', (string)$res[1]), 0, 70) : ''));
            if (!$done) { try { $__dg = json_decode((string)setting_get($pdo, 'wa_arsc_dbg', ''), true); $__dg = is_array($__dg) ? $__dg : []; $__dg[] = date('H:i:s') . ' ' . $ph . ' n' . count($__tr) . ' [' . implode(',', array_slice($__tr, 0, 12)) . '] ' . mb_substr((string)($res[1] ?? ''), 0, 90); setting_set($pdo, 'wa_arsc_dbg', json_encode(array_slice($__dg, -25))); } catch (Throwable $e) { } }   /* 5 Dec 00:45: the reason of the last try is kept (1,182 in an hour, reason unknown) */
        }
        try { foreach (['claim', 'chk', 'twins', 'send'] as $__k) $__tm[$__k] = round($__tm[$__k], 2); setting_set($pdo, 'wa_arsc_tm', json_encode(['at' => date('H:i:s'), 'n' => $n, 'total' => round(microtime(true) - $t0, 2)] + $__tm)); } catch (Throwable $e) { }
        setting_set($pdo, 'wa_arsc_note', date('H:i') . ' rescued ' . $n . ' · level ' . $lvl . ' · used this hour ' . ($used + $n) . ($hl ? ' · Lineup people ' . $hn . ' now, ' . ($hUsed + $hn) . ' this hour (medium ' . $hHr . '/h)' : ''));
        return $n;
    }
}
