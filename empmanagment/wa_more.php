<?php
if (!defined('WA_TIER_MARGIN')) define('WA_TIER_MARGIN', 100.0);   // owner 18 Nov 2026: no 24-hour new-people gate of our own (it was 0.9 of Meta's limit); only the hourly plan number (15,000) holds campaigns back, Meta's own refusals are handled by the spam stop
/**
 * wa_more.php — add-on for the WhatsApp console. Loaded by wa.php (no change to api.php). Loads wa_media.php and wa_camp.php too.
 *
 *   wa.numbers            GET   every number: health, who handles it, today's sending room, messages this week                       [Admin / HR]
 *   wa.num_profile        GET   {id}  the business profile at Meta: about, description, address, email, websites, photo               [Admin / HR]
 *   wa.num_profile_save   POST  {id, about, description, address, email, websites[], vertical}                                      [Admin / HR]
 *   wa.num_photo          POST  multipart {id, file}  the profile photo (JPG / PNG)                                                 [Admin / HR]
 *   wa.num_set            POST  {id, label, camp_ok, handlers[]}  name, "use for campaigns", the people who handle this number      [Admin / HR]
 *   wa.team               GET   routing rules, people with their reply speed, the engine (cron) command                             [Admin / HR]
 *   wa.team_save          POST  the routing rules                                                                                   [Admin / HR]
 *   wa.callnow            GET   "call this customer now" alerts for the logged-in salesperson (also keeps the routing engine running)
 *   wa.callnow_done       POST  {phone}
 *   wa.suggest            POST  {phone, avoid}  a private reply suggestion for ONE chat — shown only to staff, never sent by itself
 *   wa.contacts           GET   one list of every customer, all numbers together, with order tags                                   [Admin / HR]
 *   wa.contact_import     POST  {text, consent}  add customers from a pasted list                                                   [Admin / HR]
 *   wa.cron               GET   ?key=…  the engine: assignment, call-now alerts, follow-ups, campaign sending (Hostinger cron, every minute)
 *
 * Nothing here reads from or writes to AiSensy or to any older HRMS panel.
 */
if (!function_exists('wa_more_tables')) {

function wa_more_tables(PDO $pdo): bool
{
    static $ok = null; if ($ok !== null) return $ok; if (function_exists('schema_done') && schema_done($pdo, __FUNCTION__, __FILE__)) return $ok = true;   // tables already set up for this upload
    $colsOk = true;   /* the numbers' columns must ALL exist before this set-up is marked done — otherwise it is tried again on the next request */
    try {
        foreach (['camp_ok' => 'TINYINT NOT NULL DEFAULT 1', 'handlers' => "VARCHAR(300) NOT NULL DEFAULT ''", 'camp_tag' => 'TINYINT NOT NULL DEFAULT 0', 'retired' => 'TINYINT NOT NULL DEFAULT 0', 'tier_manual' => 'INT NOT NULL DEFAULT 0', 'hold' => 'TINYINT NOT NULL DEFAULT 0', 'waba_name' => "VARCHAR(80) NOT NULL DEFAULT ''", 'biz_name' => "VARCHAR(80) NOT NULL DEFAULT ''", 'portfolio' => "VARCHAR(30) NOT NULL DEFAULT ''"] as $col => $def) {   // tier_manual (owner 20 Nov 2026): the daily limit the owner types for a number when Meta does not tell it yet (0 = not set) · portfolio: a short tag of the Meta business portfolio the number belongs to · retired (owner 20 Nov 2026): a number that is being closed: no campaign / follow-up / complaint message goes from it, the chats stay visible and can be answered · camp_tag: 📢 every chat on this number is a Campaign chat
            try { $pdo->query("SELECT `$col` FROM wa_numbers LIMIT 0"); } catch (PDOException $e) { try { $pdo->exec("ALTER TABLE wa_numbers ADD COLUMN `$col` $def"); } catch (PDOException $e2) { $colsOk = false; try { setting_set($pdo, 'wa_more_schema_err', mb_substr($col . ': ' . $e2->getMessage(), 0, 300)); } catch (Throwable $e3) { } } }   /* owner 20 Nov 2026: every column on its own try (a failing one never stops the next ones), names in backticks (hold is a keyword in some MySQL versions), the error is kept in wa_more_schema_err */
        }
        try { if ((string)setting_get($pdo, 'wa_open11_2211', '') === '') { $pdo->exec("UPDATE wa_numbers SET `hold` = 0, camp_ok = 1, tier_manual = 250 WHERE phone_id = '1561947433664883'"); setting_set($pdo, 'wa_open11_2211', '1'); } } catch (Throwable $e) { }   // owner 22 Nov 2026: "open number 11 if you want" - opened for campaigns with a slow start of 250 a day (tier_manual); wa_ru_new_ramp doubles the daily limit while the number stays GREEN and uses it
        try { if ((string)setting_get($pdo, 'wa_hold_seed_1120', '') === '') { $pdo->exec("UPDATE wa_numbers SET `hold` = 1, camp_ok = 0 WHERE phone_id IN ('1503802359479664', '1489908264204455')"); setting_set($pdo, 'wa_hold_seed_1120', '1'); } } catch (Throwable $e) { }   // owner 20 Nov 2026: the 2nd and 3rd numbers (other portfolios) are locked once, now; the owner unlocks them
        foreach (['callnow' => 'TINYINT NOT NULL DEFAULT 0', 'callnow_at' => 'DATETIME NULL', 'hot' => 'TINYINT NOT NULL DEFAULT 0', 'hot_at' => 'DATETIME NULL', 'hot_why' => "VARCHAR(40) NOT NULL DEFAULT ''", 'remind_at' => 'DATETIME NULL', 'pay_at' => 'DATETIME NULL', 'accepted_at' => 'DATETIME NULL', 'reassigns' => 'TINYINT NOT NULL DEFAULT 0'] as $col => $def) {
            try { $pdo->query("SELECT $col FROM wa_contacts LIMIT 0"); } catch (PDOException $e) { $pdo->exec("ALTER TABLE wa_contacts ADD COLUMN $col $def"); }
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS wa_media_lib (id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(80) NOT NULL, kind VARCHAR(10) NOT NULL, mime VARCHAR(60) NOT NULL DEFAULT '', filename VARCHAR(120) NOT NULL DEFAULT '',
            size INT NOT NULL DEFAULT 0, path VARCHAR(120) NOT NULL DEFAULT '', mids TEXT NULL, created_by INT NOT NULL DEFAULT 0, created_at DATETIME NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS wa_fu_rules (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(60) NOT NULL DEFAULT '', after_min INT NOT NULL DEFAULT 120, tpl_id INT NOT NULL DEFAULT 0,
            active TINYINT NOT NULL DEFAULT 0, tag VARCHAR(20) NOT NULL DEFAULT '', created_at DATETIME NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS wa_fu_log (id INT AUTO_INCREMENT PRIMARY KEY, phone VARCHAR(12) NOT NULL, rule_id INT NOT NULL, in_at DATETIME NULL, sent_at DATETIME NULL,
            status VARCHAR(10) NOT NULL DEFAULT 'sent', KEY k_pr (phone, rule_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS wa_campaigns (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(80) NOT NULL, tpl_id INT NOT NULL DEFAULT 0, status VARCHAR(10) NOT NULL DEFAULT 'draft', audience TEXT NULL, vars TEXT NULL,
            rate INT NOT NULL DEFAULT 60, win_end DATETIME NULL, start_at DATETIME NULL, freq_days INT NOT NULL DEFAULT 3, switch_after INT NOT NULL DEFAULT 2, created_by INT NOT NULL DEFAULT 0,
            created_at DATETIME NULL, started_at DATETIME NULL, finished_at DATETIME NULL, last_tick DATETIME NULL, note VARCHAR(200) NOT NULL DEFAULT '') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS wa_camp_items (id BIGINT AUTO_INCREMENT PRIMARY KEY, camp_id INT NOT NULL, phone VARCHAR(12) NOT NULL, name VARCHAR(120) NOT NULL DEFAULT '',
            status VARCHAR(8) NOT NULL DEFAULT 'queued', number_id INT NOT NULL DEFAULT 0, wamid VARCHAR(120) NOT NULL DEFAULT '', err VARCHAR(200) NOT NULL DEFAULT '', sent_at DATETIME NULL, KEY k_camp (camp_id, status)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // columns added by the new campaign engine (own send time, retries, exact wording sent) — each added once, only when missing
        foreach (['media_lib_id' => 'INT NOT NULL DEFAULT 0', 'media_folder' => "VARCHAR(40) NOT NULL DEFAULT ''", 'push' => "VARCHAR(10) NOT NULL DEFAULT 'normal'", 'retry' => 'TINYINT NOT NULL DEFAULT 1',
                  'own_hour' => 'TINYINT NOT NULL DEFAULT 0', 'def_hour' => 'TINYINT NOT NULL DEFAULT 19', 'extra' => 'TEXT NULL', 'aud_type' => "VARCHAR(60) NOT NULL DEFAULT ''", 'aud_from' => 'DATE NULL', 'aud_to' => 'DATE NULL'] as $col => $def) {
            try { $pdo->query("SELECT $col FROM wa_campaigns LIMIT 0"); } catch (PDOException $e) { try { $pdo->exec("ALTER TABLE wa_campaigns ADD COLUMN $col $def"); } catch (PDOException $e2) { } }
        }
        foreach (['send_at' => 'DATETIME NULL', 'tries' => 'TINYINT NOT NULL DEFAULT 1', 'next_try' => 'DATETIME NULL', 'err_code' => 'INT NOT NULL DEFAULT 0', 'last_status' => "VARCHAR(12) NOT NULL DEFAULT ''", 'vars_json' => 'TEXT NULL',
                  'variant' => "VARCHAR(1) NOT NULL DEFAULT 'M'", 'tpl_used' => 'INT NOT NULL DEFAULT 0'] as $col => $def) {   // variant: M = the campaign's marketing message, U = its utility twin (tpl_used = the message really sent, 0 = the campaign's own)
            try { $pdo->query("SELECT $col FROM wa_camp_items LIMIT 0"); }
            catch (PDOException $e) {
                try { $pdo->exec("ALTER TABLE wa_camp_items ADD COLUMN $col $def"); } catch (PDOException $e2) { }
                try { if ($col === 'last_status') $pdo->exec("ALTER TABLE wa_camp_items ADD INDEX k_ls (last_status, status)"); if ($col === 'send_at') $pdo->exec("ALTER TABLE wa_camp_items ADD INDEX k_due (camp_id, status, send_at)"); } catch (PDOException $e3) { }
            }
        }
        try { $q = $pdo->query("SHOW INDEX FROM wa_camp_items WHERE Key_name = 'k_wamid'"); if ($q && !$q->fetch()) $pdo->exec("ALTER TABLE wa_camp_items ADD INDEX k_wamid (wamid)"); } catch (PDOException $e) { }
        try { $q = $pdo->query("SHOW INDEX FROM wa_camp_items WHERE Key_name = 'k_var'"); if ($q && !$q->fetch()) $pdo->exec("ALTER TABLE wa_camp_items ADD INDEX k_var (variant, number_id, sent_at)"); } catch (PDOException $e) { }   // the utility sends of a number (share judging, "what Claude learned")
        $ok = true; if ($colsOk && function_exists('schema_mark')) schema_mark($pdo, __FUNCTION__, __FILE__);
    } catch (PDOException $e) { $ok = false; }
    return $ok;
}

/** 🎫 owner 4 Dec 2026 ("whoever has the complaint tag: after 15 days take it off, for everybody - put it in the system"): a chat marked as a complaint gets no
 *  automatic offer and no bot answer. The mark now goes by itself 15 days (setting wa_cx_tag_days; 0 = never) after it was set. The day it was set is the newest of
 *  its complaint tag (wa_ctags.at) and its last complaint ticket (cx_cases.raised_at); a chat where neither is known starts its 15 days now (wa_cx_tagclock).
 *  An OPEN ticket is not touched (the chat stays with the complaint desk: cx_id) - only the tag. Runs once an hour from the sending job. Returns how many were freed. */
function wa_cx_tag_expire(PDO $pdo): int
{
    $days = (int)setting_get($pdo, 'wa_cx_tag_days', '15'); if ($days <= 0 || !wa_lock($pdo, 'cxtagexp', 3600)) return 0; $n = 0;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS wa_cx_tagclock (phone VARCHAR(12) NOT NULL PRIMARY KEY, since DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $now = date('Y-m-d H:i:s'); $lim = date('Y-m-d H:i:s', time() - $days * 86400); $tag = []; $ct = []; $cx = [];
        foreach ($pdo->query("SELECT phone FROM wa_contacts WHERE tag = 'complaint' AND (cx_id IS NULL OR cx_id = 0)")->fetchAll(PDO::FETCH_COLUMN) as $p) $tag[(string)$p] = 1;
        foreach ($pdo->query("SELECT phone, at FROM wa_ctags WHERE tag = 'complaint' AND at IS NOT NULL")->fetchAll(PDO::FETCH_NUM) as $r) $ct[(string)$r[0]] = (string)$r[1];
        try { foreach ($pdo->query("SELECT phone, MAX(raised_at) FROM cx_cases WHERE phone <> '' GROUP BY phone")->fetchAll(PDO::FETCH_NUM) as $r) $cx[(string)$r[0]] = (string)$r[1]; } catch (Throwable $e) { }
        $clk = []; foreach ($pdo->query("SELECT phone, since FROM wa_cx_tagclock")->fetchAll(PDO::FETCH_NUM) as $r) $clk[(string)$r[0]] = (string)$r[1];
        $put = $pdo->prepare("INSERT INTO wa_cx_tagclock (phone, since) VALUES (?, ?) ON DUPLICATE KEY UPDATE since = VALUES(since)"); $del = $pdo->prepare("DELETE FROM wa_cx_tagclock WHERE phone = ?");
        foreach ($clk as $p => $x) if (!isset($tag[$p])) $del->execute([$p]);   // the tag went another way (ticket solved, a person took it off)
        $free = [];
        foreach ($tag as $p => $one) {
            $known = max($ct[$p] ?? '', $cx[$p] ?? '');
            $since = isset($clk[$p]) ? max($clk[$p], $known) : ($known !== '' ? $known : $now);
            if (!isset($clk[$p]) || $since !== $clk[$p]) $put->execute([$p, $since]);
            if ($since < $lim) $free[] = $p;
        }
        $u = $pdo->prepare("UPDATE wa_contacts SET tag = '' WHERE phone = ? AND tag = 'complaint' AND (cx_id IS NULL OR cx_id = 0)");
        foreach ($free as $p) { $u->execute([$p]); if ($u->rowCount() < 1) continue; $n++;
            try { $pdo->prepare("DELETE FROM wa_ctags WHERE phone = ? AND tag = 'complaint'")->execute([$p]); $pdo->prepare("DELETE FROM wa_tagidx WHERE phone = ? AND tag = 'complaint'")->execute([$p]); } catch (Throwable $e) { }
            $del->execute([$p]); if (function_exists('wa_event')) { try { wa_event($pdo, $p, '🎫 The complaint mark went by itself (' . $days . ' days old, no open ticket): offers and the bot answer this chat again'); } catch (Throwable $e) { } } }
        setting_set($pdo, 'wa_cx_tag_last', json_encode(['at' => $now, 'tagged' => count($tag), 'freed' => $n]));
        if ($n > 0 && function_exists('wa_log')) wa_log($pdo, 'engine', true, 'Complaint marks older than ' . $days . ' days taken off: ' . $n);
    } catch (Throwable $e) { if (function_exists('wa_log')) wa_log($pdo, 'engine', false, 'complaint mark expiry: ' . $e->getMessage()); }
    return $n;
}

function wa_lock(PDO $pdo, string $name, int $sec): bool
{
    $k = 'wa_lock_' . $name; $t = (int)setting_get($pdo, $k, '0'); if ($t > time() - $sec) return false;
    setting_set($pdo, $k, (string)time()); return true;
}

// ---------------------------------------------------------------------------------------------------------------- rules (Team & routing)
function wa_team_defaults(): array
{
    return ['auto_assign' => true, 'max_open' => 8, 'after_msgs' => 4, 'after_min' => 3, 'callnow' => true, 'escalate_min' => 2, 'alert_emps' => [], 'community_kw' => '',
            'ramp' => true, 'rate_marketing' => 1.09, 'rate_utility' => 0.15];
}
function wa_team_cfg(PDO $pdo): array
{
    $d = wa_team_defaults();
    try { $j = json_decode((string)setting_get($pdo, 'wa_team', ''), true); } catch (Throwable $e) { $j = null; }
    if (is_array($j)) foreach ($d as $k => $v) if (array_key_exists($k, $j)) $d[$k] = $j[$k];
    $d['max_open'] = max(1, min(50, (int)$d['max_open'])); $d['after_msgs'] = max(1, min(20, (int)$d['after_msgs'])); $d['after_min'] = max(1, min(60, (int)$d['after_min'])); $d['escalate_min'] = max(1, min(30, (int)$d['escalate_min']));
    $d['alert_emps'] = array_values(array_unique(array_filter(array_map('intval', (array)$d['alert_emps']), fn($x) => $x > 0)));
    return $d;
}

/** First-reply speed per salesperson over the last N days: the minutes between a customer's message and the first answer. Kept 10 minutes for the usual 30 days. */
function wa_person_stats(PDO $pdo, int $days = 30): array
{
    if ($days === 30) { try { $c = json_decode((string)setting_get($pdo, 'wa_pstats', ''), true); } catch (Throwable $e) { $c = null; }
        if (is_array($c) && (int)($c['at'] ?? 0) > time() - 600) return $c['d'];
        try { if (is_array($c) && isset($c['d']) && (int)setting_get($pdo, 'wa_pstats_lock', '0') > time() - 120) return $c['d']; setting_set($pdo, 'wa_pstats_lock', (string)time()); } catch (Throwable $e) { } }   // one 30-day recount at a time (ten copies at once were freezing the database): the others use the last copy
    $st = $pdo->prepare("SELECT phone, dir, emp_id, who, ts FROM wa_messages WHERE dir IN ('in','out') AND ts >= ? ORDER BY phone, id LIMIT 400000"); $st->execute([date('Y-m-d H:i:s', time() - $days * 86400)]);
    $pend = []; $res = []; $sent = [];
    foreach ($st->fetchAll() as $m) {
        $p = $m['phone'];
        if ($m['dir'] === 'in') { if (!isset($pend[$p])) $pend[$p] = strtotime((string)$m['ts']); continue; }
        $e = (int)$m['emp_id']; if ($e > 0) $sent[$e] = ($sent[$e] ?? 0) + 1;
        if ($e > 0 && isset($pend[$p])) { $res[$e][] = max(0, (strtotime((string)$m['ts']) - $pend[$p]) / 60); }
        if ($m['who'] === 'emp' || $m['who'] === 'campaign' || $m['who'] === 'followup') unset($pend[$p]);   // someone answered: the next customer message starts a new wait
    }
    $out = [];
    foreach ($sent as $e => $n) {
        $a = $res[$e] ?? []; sort($a); $c = count($a);
        $out[$e] = ['replies' => $n, 'answered' => $c, 'median' => $c ? round($a[(int)floor(($c - 1) / 2)], 1) : null, 'avg' => $c ? round(array_sum(array_map(fn($x) => min($x, 1440), $a)) / $c, 1) : null, 'fast' => $c ? (int)round(100 * count(array_filter($a, fn($x) => $x <= 5)) / $c) : null];
    }
    if ($days === 30) { try { setting_set($pdo, 'wa_pstats', json_encode(['at' => time(), 'd' => $out])); } catch (Throwable $e) { } }
    return $out;
}

// ---------------------------------------------------------------------------------------------------------------- routing engine
/** A chat nobody has taken: after N customer messages or M minutes it goes to the best present salesperson (the number's own handlers first). */
function wa_auto_assign(PDO $pdo): int
{
    if (wa_manual_assign($pdo)) return 0;
    $cfg = wa_team_cfg($pdo); if (!$cfg['auto_assign']) return 0;
    $st = $pdo->prepare("SELECT phone, last_number_id, last_out_at, hot FROM wa_contacts WHERE assigned_emp = 0 AND (cx_id IS NULL OR cx_id = 0) AND status = 'open' AND optout = 0 AND last_in_at IS NOT NULL AND last_in_at >= ? AND (last_out_at IS NULL OR last_out_at < last_in_at) ORDER BY last_in_at LIMIT 40");
    $st->execute([date('Y-m-d H:i:s', time() - 2 * 86400)]); $n = 0;
    $cnt = $pdo->prepare("SELECT COUNT(*) n, MIN(ts) t FROM wa_messages WHERE phone = ? AND dir = 'in' AND ts > ?");
    foreach ($st->fetchAll() as $r) {
        $cnt->execute([$r['phone'], $r['last_out_at'] ?: '1970-01-01 00:00:00']); $x = $cnt->fetch();
        $due = (int)$r['hot'] === 1 || (int)$x['n'] >= $cfg['after_msgs'] || ($x['t'] && time() - strtotime((string)$x['t']) >= $cfg['after_min'] * 60);
        if (!$due) continue;
        if (function_exists('wsimp_reserve_check') && wsimp_reserve_check($pdo, (string)$r['phone'])) continue;   // 🔒 Simple orders KEEP trial: the bot keeps this chat
        $pick = null; foreach (wa_people($pdo, (int)$r['last_number_id']) as $p) if (!empty($p['best'])) { $pick = $p; break; }
        if (!$pick) continue;   // nobody is present and free — the chat stays in the unassigned list and the Overview shows it
        wa_assign_to($pdo, (string)$r['phone'], (int)$pick['emp_id'], 0, 'auto'); $n++;
    }
    return $n;
}
/** The "call this customer now" alert opens when a chat is given to someone. */
function wa_callnow_open(PDO $pdo, string $key, int $emp, int $by): void
{
    try {
        $on = $emp > 0 && $emp !== $by && wa_team_cfg($pdo)['callnow'];
        $pdo->prepare("UPDATE wa_contacts SET callnow = ?, callnow_at = ? WHERE phone = ?")->execute([$on ? 1 : 0, $on ? date('Y-m-d H:i:s') : null, $key]);
    } catch (Throwable $e) { }
}
/** Closes alerts that were answered; pushes to the chosen people when nobody has reacted within the set minutes. */
function wa_callnow_scan(PDO $pdo): void
{
    $cfg = wa_team_cfg($pdo); $names = employee_names_by_id($pdo);
    $rows = $pdo->query("SELECT phone, name, assigned_emp, callnow, callnow_at, reassigns, cx_id, tag FROM wa_contacts WHERE callnow IN (1, 2)")->fetchAll();
    $out = $pdo->prepare("SELECT COUNT(*) FROM wa_messages WHERE phone = ? AND dir = 'out' AND ts >= ?");
    foreach ($rows as $r) {
        $out->execute([$r['phone'], $r['callnow_at'] ?: '1970-01-01 00:00:00']);
        if ((int)$out->fetchColumn() > 0 || (int)$r['assigned_emp'] <= 0) { $pdo->prepare("UPDATE wa_contacts SET callnow = 9 WHERE phone = ?")->execute([$r['phone']]); continue; }
        if (function_exists('wag_hot_is_done') && wag_hot_is_done($pdo, (string)$r['phone'])) { $pdo->prepare("UPDATE wa_contacts SET callnow = 9 WHERE phone = ?")->execute([$r['phone']]); continue; }   // the customer already ordered / says it is done / got his delivery and only writes about it: no "nobody has reacted" alert and no "Call this customer NOW" push (owner, 21 Nov)
        if ((int)$r['callnow'] === 1 && $r['callnow_at'] && time() - strtotime((string)$r['callnow_at']) >= $cfg['escalate_min'] * 60) {
            $isCx = (int)($r['cx_id'] ?? 0) > 0 || (string)($r['tag'] ?? '') === 'complaint';   // a complaint chat stays with its person — it is never moved by itself (the alert still goes up)
            if (!$isCx && !wa_manual_assign($pdo) && (string)setting_get($pdo, 'wa_reassign', '0') === '1' && (int)$r['reassigns'] < 2 && function_exists('wa_next_person')) {   // not accepted in time → the next present person gets it
                $nx = wa_next_person($pdo, (int)$r['assigned_emp']);
                if ($nx) {
                    $from = $names[(int)$r['assigned_emp']] ?? 'the salesperson'; wa_assign_to($pdo, (string)$r['phone'], (int)$nx['emp_id'], 0, 'auto');
                    $pdo->prepare("UPDATE wa_contacts SET reassigns = ? WHERE phone = ?")->execute([(int)$r['reassigns'] + 1, $r['phone']]);
                    wa_event($pdo, (string)$r['phone'], $from . ' did not accept in ' . $cfg['escalate_min'] . ' min — given to ' . $nx['name']); continue;
                }
            }
            $pdo->prepare("UPDATE wa_contacts SET callnow = 2 WHERE phone = ?")->execute([$r['phone']]);
            if (function_exists('ct_push')) {
                $who = $names[(int)$r['assigned_emp']] ?? 'the salesperson'; $cu = ($r['name'] !== '' ? $r['name'] : '+91 ' . $r['phone']);
                try {
                    if ($cfg['alert_emps']) ct_push($pdo, $cfg['alert_emps'], 'WhatsApp: nobody has reacted', $cu . ' was given to ' . $who . ' ' . $cfg['escalate_min'] . ' min ago and is still waiting.', '/whatsapp.html#chats', 'wa-esc-' . $r['phone']);
                    ct_push($pdo, [(int)$r['assigned_emp']], 'Call this customer NOW', $cu . ' is waiting for you.', '/my_chats.html?phone=' . $r['phone'], 'wa-call-' . $r['phone']);
                } catch (Throwable $e) { }
            }
            wa_event($pdo, (string)$r['phone'], 'No reaction for ' . $cfg['escalate_min'] . ' min — the admin was alerted');
        }
    }
}
/** 🤖 Orders → the salesperson who holds the customer's WhatsApp chat, by themselves (every few minutes, from wa_tick).
 *  Only orders nobody allocated yet; the customer wrote to us in the 7 days before the order; the chat is with a salesperson.
 *  Type: chat source query / '' (direct) → Query · campaign / community → Campaign. Panel: TM Perfume House. The rule itself is order_auto_alloc() in api.php (also run the moment an order arrives and when the Allocation page loads).
 *  ₹0 orders (replacements) are skipped. The order code stays manual. Returns how many were allocated. */
function wa_auto_alloc(PDO $pdo): int
{
    if ((int)setting_get($pdo, 'wa_alloc_at', '0') > time() - 240) return 0; setting_set($pdo, 'wa_alloc_at', (string)time());
    if (!function_exists('order_auto_alloc') || !function_exists('ensure_order_allocations_table')) return 0;
    try { ensure_order_allocations_table($pdo); if (function_exists('ensure_shop_orders_table')) ensure_shop_orders_table($pdo); } catch (Throwable $e) { return 0; }
    $since = date('Y-m-d H:i:s', time() - 2 * 86400);   // the last 2 days
    try { $st = $pdo->prepare("SELECT o.shopify_id AS id, o.store_key, o.order_name, o.created_at, o.phone, o.total, o.tags FROM shop_orders o LEFT JOIN order_allocations a ON a.source = o.store_key AND a.order_id = CAST(o.shopify_id AS CHAR)
            WHERE o.created_at >= ? AND a.order_id IS NULL ORDER BY o.created_at LIMIT 300"); $st->execute([$since]); $rows = $st->fetchAll(PDO::FETCH_ASSOC); }
    catch (Throwable $e) { return 0; }
    setting_set($pdo, 'wa_alloc_seen', (string)count($rows));
    $n = 0; foreach ($rows as $o) { try { if (is_array(order_auto_alloc($pdo, (string)$o['store_key'], $o))) $n++; } catch (Throwable $e) { } }   // the same rule as a new order (api.php)
    if ((string)setting_get($pdo, 'camp2_off_v2', '') !== '1') {   // 📢 owner (6 Nov, evening): the second number is NOT "everything = Campaign" — only a customer we really sent a campaign to is Campaign; website / ad texts are New queries
        setting_set($pdo, 'camp2_off_v2', '1');
        try { wa_camp_unmark($pdo); } catch (Throwable $e) { error_log('camp2 off: ' . $e->getMessage()); }
    }
    try { wa_camp_requery($pdo, 30); } catch (Throwable $e) { }
    try { if (function_exists('order_gel_fix')) $n += order_gel_fix($pdo); } catch (Throwable $e) { }
    try { if (function_exists('order_type_fill')) $n += order_type_fill($pdo); } catch (Throwable $e) { }   // a hand-allocated order with no Query / Campaign type is typed from the chat
    try { if (function_exists('ora_tick')) ora_tick($pdo); } catch (Throwable $e) { }
    try { if (function_exists('grow_learn_tick')) grow_learn_tick($pdo); } catch (Throwable $e) { }   // 📚 15-minute learning pulse + hourly digest for the guidebook   // ⭐ the stars of new orders are worked out from the chat   // 🧴 shower-gel orders of the month belong to TM Shower Gel
    return $n;
}
/** 📢 Did we really send this customer a campaign (our campaign template, or a sent campaign item) in the $days days before $before? */
function wa_got_campaign(PDO $pdo, string $key, string $before, int $days = 7): bool
{
    $from = date('Y-m-d H:i:s', strtotime($before) - $days * 86400);
    try { $q = $pdo->prepare("SELECT 1 FROM wa_messages WHERE phone = ? AND dir = 'out' AND who = 'campaign' AND status <> 'failed' AND ts BETWEEN ? AND ? LIMIT 1"); $q->execute([$key, $from, $before]); if ($q->fetchColumn()) return true; } catch (Throwable $e) { }   // a failed send never reached the customer
    try { $q = $pdo->prepare("SELECT 1 FROM wa_camp_items WHERE phone = ? AND status = 'sent' AND COALESCE(last_status, '') <> 'failed' AND sent_at BETWEEN ? AND ? LIMIT 1"); $q->execute([$key, $from, $before]); if ($q->fetchColumn()) return true; } catch (Throwable $e) { }
    return false;
}
/** Undo "every chat on the campaign number = Campaign" (6 Nov): the switch goes off; a chat it marked Campaign WITHOUT a real campaign sent to it goes back to a New query,
 *  and the robot's Campaign allocations of those chats (last 30 days) go back to Query. Hand-made allocations are never touched. */
function wa_camp_unmark(PDO $pdo): array
{
    $ids = array_map('intval', $pdo->query("SELECT id FROM wa_numbers WHERE camp_tag = 1")->fetchAll(PDO::FETCH_COLUMN)); $back = 0; $alloc = 0;
    if (!$ids) return ['contacts' => 0, 'orders' => 0];
    $pdo->exec("UPDATE wa_numbers SET camp_tag = 0 WHERE id IN (" . implode(',', $ids) . ")");
    $st = $pdo->query("SELECT phone, COALESCE(last_in_at, NOW()) li FROM wa_contacts WHERE source = 'campaign' AND last_number_id IN (" . implode(',', $ids) . ")");
    $up = $pdo->prepare("UPDATE wa_contacts SET source = 'query' WHERE phone = ? AND source = 'campaign'");
    foreach ($st->fetchAll() as $r) { $k = (string)$r['phone']; if (wa_got_campaign($pdo, $k, (string)$r['li'], 30)) continue;
        $up->execute([$k]); if ($up->rowCount() > 0) { $back++; try { $pdo->prepare("DELETE FROM wa_ctags WHERE phone = ? AND tag = 'campaign' AND src = 'auto'")->execute([$k]); $pdo->prepare("DELETE FROM wa_tagidx WHERE phone = ? AND tag = 'campaign'")->execute([$k]); } catch (Throwable $e) { } } }
    try { $st = $pdo->prepare("SELECT a.alloc_id, o.phone, o.created_at FROM order_allocations a JOIN shop_orders o ON o.store_key = a.source AND CAST(o.shopify_id AS CHAR) COLLATE utf8mb4_unicode_ci = a.order_id WHERE a.allocated_by = 'auto (WhatsApp)' AND a.order_type = 'campaign' AND o.created_at >= ?"); $st->execute([date('Y-m-d H:i:s', time() - 30 * 86400)]);
        $src = $pdo->prepare("SELECT source FROM wa_contacts WHERE phone = ?"); $fix = $pdo->prepare("UPDATE order_allocations SET order_type = 'query' WHERE alloc_id = ? AND allocated_by = 'auto (WhatsApp)' AND order_type = 'campaign'");
        foreach ($st->fetchAll() as $r) { $d = preg_replace('/\D+/', '', (string)$r['phone']); $k = strlen($d) > 10 ? substr($d, -10) : $d; if (strlen($k) !== 10) continue;
            $src->execute([$k]); if (in_array((string)$src->fetchColumn(), ['campaign', 'community'], true)) continue; if (wa_got_campaign($pdo, $k, (string)$r['created_at'], 30)) continue;
            $fix->execute([(int)$r['alloc_id']]); $alloc += $fix->rowCount(); } } catch (Throwable $e) { }
    return ['contacts' => $back, 'orders' => $alloc];
}
/** 📢 Orders the robot typed "Query" for a customer whose chat is Campaign / Community (a real campaign reply) become "Campaign".
 *  Only the robot's own allocations of the last $days days — an allocation made by a person is never changed. Returns how many were changed. */
function wa_camp_requery(PDO $pdo, int $days = 7): int
{
    $ids = []; try { $ids = array_map('intval', $pdo->query("SELECT id FROM wa_numbers WHERE camp_tag = 1")->fetchAll(PDO::FETCH_COLUMN)); } catch (Throwable $e) { }
    try { $st = $pdo->prepare("SELECT a.alloc_id, a.source, a.order_id, o.phone, o.order_name, o.created_at FROM order_allocations a JOIN shop_orders o ON o.store_key = a.source AND CAST(o.shopify_id AS CHAR) COLLATE utf8mb4_unicode_ci = a.order_id
            WHERE a.allocated_by = 'auto (WhatsApp)' AND a.order_type = 'query' AND o.created_at >= ? LIMIT 500"); $st->execute([date('Y-m-d H:i:s', time() - $days * 86400)]); $rows = $st->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { return 0; }
    if (!$rows) return 0; $since = date('Y-m-d H:i:s', time() - 60 * 86400); $n = 0;
    $src = $pdo->prepare("SELECT source FROM wa_contacts WHERE phone = ?");
    $cn = $ids ? $pdo->prepare("SELECT 1 FROM wa_messages WHERE phone = ? AND dir = 'in' AND number_id IN (" . implode(',', $ids) . ") AND ts >= ? LIMIT 1") : null;
    $up = $pdo->prepare("UPDATE order_allocations SET order_type = 'campaign' WHERE alloc_id = ? AND order_type = 'query' AND allocated_by = 'auto (WhatsApp)'");
    foreach ($rows as $r) { $d = preg_replace('/\D+/', '', (string)$r['phone']); $k = strlen($d) > 10 ? substr($d, -10) : $d; if (strlen($k) !== 10) continue;
        $src->execute([$k]); $sv = (string)$src->fetchColumn(); $camp = in_array($sv, ['campaign', 'community'], true);
        if (!$camp && function_exists('order_chat_type')) { try { $camp = order_chat_type($pdo, ['phone' => $k, 'source' => $sv], (int)strtotime((string)$r['created_at'])) === 'campaign'; } catch (Throwable $e) { } }   // repeat customer / campaign sent / latest query typed Campaign
        if (!$camp) continue; $up->execute([(int)$r['alloc_id']]);
        if ($up->rowCount() > 0) { $n++; if (function_exists('wa_event')) { try { wa_event($pdo, $k, '📢 Order ' . $r['order_name'] . ' counted as Campaign (the customer came on the campaign number)'); } catch (Throwable $e) { } } } }
    return $n;
}
function wa_tick(PDO $pdo, bool $force = false): array
{
    if (!$force && !wa_lock($pdo, 'tick', 8)) return ['skipped' => true];
    try { if (function_exists('wa_status_flush')) wa_status_flush($pdo, true); } catch (Throwable $e) { }   // ⚡ whatever delivery receipts still wait (the block is normally applied by the webhook itself every 7 s)
    $__ts = []; $__lt = microtime(true); $__mk = function (string $k) use (&$__ts, &$__lt) { $n = microtime(true); $d = $n - $__lt; $__lt = $n; if ($d >= 0.5) $__ts[$k] = round(($__ts[$k] ?? 0) + $d, 1); };   // ⏱ which part of the tick takes the time (only parts of 0.5 s and more are kept)
    if ($force && !defined('WA_IN_WEBHOOK') && (int)date('G') >= 3 && (string)setting_get($pdo, 'pvb_day', '') !== date('Y-m-d') && function_exists('wcr_pvb_run')) { try { wcr_pvb_run($pdo); } catch (Throwable $e) { } } $__mk('wcr_pvb_run');   // person vs bot: once a day, early morning
    // 🕘 one time: chats of customers who already said Stop are still open at the top of the lists: close them (they show in History). Complaint chats stay.
    try { if ((string)setting_get($pdo, 'wa_stop_sweep', '') !== '1') { setting_set($pdo, 'wa_stop_sweep', '1'); $sw = $pdo->prepare("UPDATE wa_contacts SET status = 'closed', closed_at = ? WHERE optout = 1 AND status = 'open' AND (cx_id IS NULL OR cx_id = 0) AND (tag IS NULL OR tag <> 'complaint')"); $sw->execute([date('Y-m-d H:i:s')]); if (function_exists('wa_log')) wa_log($pdo, 'engine', true, 'Stop chats moved to History: ' . (int)$sw->rowCount()); } } catch (Throwable $e) { }
    $o = ['assigned' => 0]; $__late = function (): bool { return !empty($GLOBALS['__wa_dl']) && microtime(true) > (float)$GLOBALS['__wa_dl']; };   // ⏱ the engine run has a time budget: after its deadline the non-essential jobs below wait for the next run
    try { if (function_exists('wa_hot_scan')) $o['hot'] = wa_hot_scan($pdo); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'hot chats: ' . $e->getMessage()); } $__mk('wa_hot_scan');   // a customer who asks to pay is given to a person at once
    if (!$__late()) try { if (function_exists('wa_tpl_autosync') && !defined('WA_IN_WEBHOOK')) $o['tpl'] = wa_tpl_autosync($pdo, 1800); } catch (Throwable $e) { } $__mk('wa_tpl_autosync');   // waiting templates: ask Meta every 30 min (Meta's webhook may not tell us)
    try { if (function_exists('wa_late_scan')) $o['late'] = wa_late_scan($pdo); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'late replies: ' . $e->getMessage()); } $__mk('wa_late_scan');   // ⏰ mark chats waiting 10+ min
    if (!$__late()) try { if (function_exists('wa_mcache_prefetch') && !defined('WA_IN_WEBHOOK')) $o['media'] = wa_mcache_prefetch($pdo); } catch (Throwable $e) { } $__mk('wa_mcache_prefetch');   // ⚡ new customer photos / videos saved on our server before anyone opens them
    if (!$__late()) try { if (function_exists('wa_done_scan') && !defined('WA_IN_WEBHOOK')) { $o['done'] = wa_done_scan($pdo); if ((int)date('G') >= 3) wa_done_learn($pdo); } } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'order completed: ' . $e->getMessage()); } $__mk('wa_done_scan');   // ✅ Shopify orders → order completed
    try { $o['assigned'] = wa_auto_assign($pdo); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'auto-assign: ' . $e->getMessage()); } $__mk('wa_auto_assign');
    try { if (function_exists('cfun_fast') && !defined('WA_IN_WEBHOOK')) $o['cfun_fast'] = cfun_fast($pdo, 2000, 8, 20); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'funnel fast: ' . $e->getMessage()); }   // ⚡ customers whose status changed are recounted every run
    try { if (function_exists('waa_tick') && !defined('WA_IN_WEBHOOK')) $o['auto'] = waa_tick($pdo); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'auto assign (new): ' . $e->getMessage()); } $__mk('waa_tick');   // 🏪 new queries → salespeople by the rules
    if (!$__late()) try { if (!defined('WA_IN_WEBHOOK')) $o['alloc'] = wa_auto_alloc($pdo); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'auto-allocate: ' . $e->getMessage()); } $__mk('wa_auto_alloc');   // 🤖 orders → the salesperson of the chat
    if (!$__late()) try { if (!defined('WA_IN_WEBHOOK') && is_file(__DIR__ . '/store_orders.php')) { require_once __DIR__ . '/store_orders.php'; if (function_exists('tms_auto_tick')) $o['tms'] = tms_auto_tick($pdo); } } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'website orders: ' . $e->getMessage()); }   // 🛍 new website orders go to the salesperson who holds the customer's chat (same rules as a Shopify order)
    if (!$__late()) try { if (function_exists('wag_cx_btn_close') && !defined('WA_IN_WEBHOOK')) $o['cxbtn'] = wag_cx_btn_close($pdo); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'experience buttons: ' . $e->getMessage()); }   // ✅ a button tap under our experience message resolves the chat by itself
    if (!$__late()) try { if (function_exists('must3_push_tick') && !defined('WA_IN_WEBHOOK')) $o['m3n'] = must3_push_tick($pdo); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'must-send reminder: ' . $e->getMessage()); }   // 📲 20 minutes after an order: its salesperson is told what is still missing
    try { if (function_exists('must3_photo_tick') && !defined('WA_IN_WEBHOOK')) $o['m3p'] = must3_photo_tick($pdo); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'chain photos: ' . $e->getMessage()); }   // 📷 chain photos sent without words are looked at for the must-send check — its OWN engine step (inside wa_auto_alloc it was never reached: 8 photos waited, none read)
    if (!$__late()) try { if (function_exists('ora_catchup') && !defined('WA_IN_WEBHOOK')) $o['ora'] = ora_catchup($pdo); } catch (Throwable $e) { } $__mk('ora_catchup');   // 📈 today's unread orders are read by themselves (growth effort): nobody has to press Read chats now
    try { wa_callnow_scan($pdo); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'call-now: ' . $e->getMessage()); } $__mk('wa_callnow_scan');
    if (!$__late()) try { if (function_exists('wq_urgent_push') && !defined('WA_IN_WEBHOOK')) $o['urgent'] = wq_urgent_push($pdo); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'urgent: ' . $e->getMessage()); } $__mk('wq_urgent_push');   // 🔴 nobody answered a ready-to-pay chat in time: everyone present is told at once
    if (!$__late()) try { if (function_exists('wa_proof_scan')) { $pr = wa_proof_scan($pdo); $o['proofs'] = $pr['made']; } } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'order proof: ' . $e->getMessage()); } $__mk('wa_proof_scan');
    if (!$__late()) try { if (function_exists('wag_tick')) $o['growth'] = wag_tick($pdo); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'growth: ' . $e->getMessage()); } $__mk('wag_tick');
    if (!$__late()) try { if (function_exists('wq_tick')) $o['wq'] = wq_tick($pdo, ['light' => true]); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'whatsapp sales: ' . $e->getMessage()); } $__mk('wq_tick');   // no-answer flow + typing of new queries
    if (!$__late()) try { if (function_exists('wch_tick')) $o['wch'] = wch_tick($pdo, ['light' => true]); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'chain cart: ' . $e->getMessage()); } $__mk('wch_tick');   // chain cart: reminders
    if (!$__late()) try { if (function_exists('wa_ord_tick')) $o['orders'] = wa_ord_tick($pdo); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'orders: ' . $e->getMessage()); } $__mk('wa_ord_tick');   // order-update messages (and the one-time template setup)
    if (!$__late()) try { if (function_exists('jt_tick') && $force && !defined('WA_IN_WEBHOOK')) $o['tags'] = jt_tick($pdo); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'tags: ' . $e->getMessage()); } $__mk('jt_tick');
    if (!$__late()) try { if (function_exists('wa_numq_refresh') && $force && !defined('WA_IN_WEBHOOK')) { $nq = json_decode((string)setting_get($pdo, 'wa_numq_cache', ''), true); if (!is_array($nq) || (int)($nq['t'] ?? 0) < time() - 600) wa_numq_refresh($pdo); } } catch (Throwable $e) { } $__mk('wa_numq_refresh');   // ⚡ the per-number chip counts are renewed here, not while the chat list loads
    if (!$__late()) try { if (!defined('WA_IN_WEBHOOK') && (int)setting_get($pdo, 'wa_ar_at', '0') < time() - 300) { setting_set($pdo, 'wa_ar_at', (string)time()); $o['autoreply'] = wa_autoreply_sweep($pdo); } } catch (Throwable $e) { } $__mk('wa_autoreply_sweep');   // 🤖 customers' automatic replies leave Requests
    if (!$__late()) try { if (!defined('WA_IN_WEBHOOK') && (int)setting_get($pdo, 'wa_pbf_at', '0') < time() - 600) { setting_set($pdo, 'wa_pbf_at', (string)time()); $o['pbuyer'] = wa_prior_buyer_fix($pdo); $o['optin'] = wa_optin_again_fix($pdo); } } catch (Throwable $e) { } $__mk('wa_prior_buyer_fix');   // a customer who already ordered is not a New query
    if (!$__late()) try { if (function_exists('wkw_fu_tick') && !defined('WA_IN_WEBHOOK')) $o['kwfu'] = wkw_fu_tick($pdo); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'button follow-ups: ' . $e->getMessage()); } $__mk('wkw_fu_tick');   // ↪ Button replies: the follow-up when the customer does not answer
    if (!$__late()) try { if (function_exists('wd_tick') && $force && !defined('WA_IN_WEBHOOK')) $o['drip'] = wd_tick($pdo); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'drip: ' . $e->getMessage()); } $__mk('wd_tick');   // 🔁 7-Day Drip
    if (!$__late()) try { if (function_exists('wl_tick') && $force && !defined('WA_IN_WEBHOOK')) $o['lineup'] = wl_tick($pdo); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'lineup: ' . $e->getMessage()); } $__mk('wl_tick');   // 🧵 Lineup
    if (!$__late()) try { if (function_exists('wj_tick') && $force && !defined('WA_IN_WEBHOOK')) $o['journey'] = wj_tick($pdo); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'journey: ' . $e->getMessage()); } $__mk('wj_tick');   // 🗓 60-day Journey: today's messages, the night's topic learning, festival watch
    if (!$__late()) try { if (function_exists('wtp_gen_tick') && $force && !defined('WA_IN_WEBHOOK')) { $f0 = ai_feat('wa_topics'); try { wtp_gen_tick($pdo); } finally { ai_feat($f0); } } } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'topics: ' . $e->getMessage()); } $__mk('wtp_gen_tick');   // 🧭 Claude writes the topic messages one topic at a time and sends them to Meta
    if (!$__late()) try { if (function_exists('wlr_nightly') && $force && !defined('WA_IN_WEBHOOK')) { $f0 = ai_feat('wa_learn'); try { wlr_nightly($pdo); } finally { ai_feat($f0); } } } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'learning: ' . $e->getMessage()); } $__mk('wlr_nightly');   // 🧠 after 02:00, once a day: lost chats saved, guidebook rewritten from won + lost chats
    if ($force) { try { setting_set($pdo, 'wa_tick_steps', json_encode(['at' => date('Y-m-d H:i:s'), 's' => $__ts])); } catch (Throwable $e) { } }
    setting_set($pdo, 'wa_tick_at', date('Y-m-d H:i:s'));
    return $o;
}

/** True for the ready-made text of our Meta ads: "Hi TMPH", "I want to buy …", "7 x 20 ml in 2170". */
function wa_is_ad_text(string $t): bool
{
    $t = mb_strtolower(trim($t)); if ($t === '' || mb_strlen($t) > 300) return false;
    return (bool)(preg_match('/more info(rmation)? (on|about) this|interested in this|saw (your|this) ad|\btmph\b|tm\s*perfume\s*house|\bwant to (buy|order)\b|placing my first order|free\s*10\s*ml|extra discount|\bi\s*want\b.*\bml\b/u', $t) || preg_match('/\d+\s*ml\b.*\b(in|at|for|@|rs\.?|₹)\s*\d{3,5}\b/u', $t));
}
/** Once: chats of the last 2 days whose first words were an ad's ready-made text, before this rule existed, are marked as ad queries too. */
function wa_ad_backfill(PDO $pdo): void
{
    static $done = false; if ($done) return; $done = true;
    try { if ((string)setting_get($pdo, 'wa_ad_backfill', '') === '1') return; setting_set($pdo, 'wa_ad_backfill', '1');
        $st = $pdo->prepare("SELECT phone FROM wa_contacts WHERE (source IS NULL OR source = '') AND last_in_at >= ? LIMIT 3000"); $st->execute([date('Y-m-d H:i:s', time() - 2 * 86400)]);
        $m = $pdo->prepare("SELECT body FROM wa_messages WHERE phone = ? AND dir = 'in' AND ts >= ? ORDER BY id LIMIT 3"); $u = $pdo->prepare("UPDATE wa_contacts SET source = 'query' WHERE phone = ? AND (source IS NULL OR source = '')");
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $ph) { $m->execute([$ph, date('Y-m-d H:i:s', time() - 2 * 86400)]); foreach ($m->fetchAll(PDO::FETCH_COLUMN) as $b) if (wa_is_ad_text((string)$b)) { $u->execute([$ph]); break; } }
    } catch (Throwable $e) { }
}
/** Where a new customer came from: a community-link keyword, or a reply to our broadcast. Called right after a customer message is stored. */
/** 📢 A "campaign number" (Numbers → the number → "Every chat on this number is Campaign"): every customer who writes to it is a Campaign customer. */
function wa_camp_number(PDO $pdo, int $numId): bool
{
    return false;   // owner (7 Nov): a number is NEVER "everything = Campaign". A customer who writes first (website, ad, offer text, anything) is a New query; only a real reply to a campaign we sent is Campaign.
    static $ids = null; if ($numId <= 0) return false;
    if ($ids === null) { $ids = []; try { foreach ($pdo->query("SELECT id FROM wa_numbers WHERE camp_tag = 1")->fetchAll(PDO::FETCH_COLUMN) as $i) $ids[(int)$i] = true; } catch (Throwable $e) { } }
    return isset($ids[$numId]);
}
/** Marks one chat as Campaign: source + the 'campaign' tag (the chips, the query type and the order allocation all read these). */
function wa_camp_mark(PDO $pdo, string $key, string $now): void
{
    $pdo->prepare("UPDATE wa_contacts SET source = 'campaign' WHERE phone = ? AND source <> 'campaign'")->execute([$key]);
    try { $pdo->prepare("INSERT IGNORE INTO wa_ctags (phone, tag, src, at) VALUES (?, 'campaign', 'auto', ?)")->execute([$key, $now]); $pdo->prepare("INSERT IGNORE INTO wa_tagidx (phone, tag) VALUES (?, 'campaign')")->execute([$key]); } catch (Throwable $e) { }
}
/** The latest campaign template we sent this customer in the last 3 days: its time, or '' when none. */
function wa_camp_sent_ts(PDO $pdo, string $key): string
{
    try { $q = $pdo->prepare("SELECT MAX(ts) FROM wa_messages WHERE phone = ? AND dir = 'out' AND mtype = 'template' AND who = 'campaign' AND status <> 'failed' AND ts >= ?"); $q->execute([$key, date('Y-m-d H:i:s', time() - 3 * 86400)]); return (string)$q->fetchColumn(); } catch (Throwable $e) { return ''; }
}
/** True when the customer wrote in the 30 hours before that campaign (a query stays a New query for 30 hours): their query was still open, so the campaign does not make it a Campaign chat. */
function wa_camp_in_live_chat(PDO $pdo, string $key, string $campTs): bool
{
    if ($campTs === '') return false; $t = strtotime($campTs); if (!$t) return false;
    try { $q = $pdo->prepare("SELECT 1 FROM wa_messages WHERE phone = ? AND dir = 'in' AND ts BETWEEN ? AND ? LIMIT 1"); $q->execute([$key, date('Y-m-d H:i:s', $t - 30 * 3600), $campTs]); return (bool)$q->fetchColumn(); } catch (Throwable $e) { return false; }
}
/** True when this phone has an order from before $t (a customer who bought already). */
function wa_prior_buyer(PDO $pdo, string $key, int $t): bool
{
    try {
        if (!function_exists('order_is_repeat_customer')) return false;
        $k = substr(preg_replace('/\D+/', '', $key), -10); if (strlen($k) < 10) return false;
        // ⚡ the exact check reads the whole orders table: first the customer list (indexed by phone) — nobody without an order is a repeat buyer, so most chats never reach the slow query
        try { $q = $pdo->prepare("SELECT n FROM wa_cust WHERE phone = ? LIMIT 1"); $q->execute([$k]); $n = $q->fetchColumn(); if ($n === false || (int)$n <= 0) return false; } catch (Throwable $e) { }
        return order_is_repeat_customer($pdo, $key, $t);
    } catch (Throwable $e) { return false; }
}
/** Chats typed "New query" in the last 2 days whose customer had ordered BEFORE they first wrote: they become Campaign (a few per engine run). */
/** 🤖 Chats waiting in Requests whose every message since our last one is the customer's AUTOMATIC reply: resolved (they come back when the customer really writes). At most 3 seconds per run. */
function wa_autoreply_sweep(PDO $pdo): int
{
    $n = 0; $t0 = microtime(true);
    try {
        $st = $pdo->prepare("SELECT phone, last_out_at FROM wa_contacts WHERE status = 'open' AND assigned_emp = 0 AND optout = 0 AND last_out_at IS NOT NULL AND last_in_at >= ? AND last_out_at <= last_in_at ORDER BY last_in_at DESC LIMIT 250"); $st->execute([date('Y-m-d H:i:s', time() - 3 * 86400)]);
        $ms = $pdo->prepare("SELECT dir, who, ts, body, mtype FROM wa_messages WHERE phone = ? AND ts >= ? ORDER BY id ASC LIMIT 14"); $cl = $pdo->prepare("UPDATE wa_contacts SET status = 'closed', closed_at = ? WHERE phone = ? AND status = 'open' AND assigned_emp = 0");
        foreach ($st->fetchAll() as $r) {
            if (microtime(true) - $t0 > 3) break;
            $ms->execute([(string)$r['phone'], date('Y-m-d H:i:s', (strtotime((string)$r['last_out_at']) ?: 0) - 1)]);
            if (wa_autoreply_run($ms->fetchAll(PDO::FETCH_ASSOC))) { $cl->execute([date('Y-m-d H:i:s'), (string)$r['phone']]); $n++; }
        }
    } catch (Throwable $e) { }
    return $n;
}
function wa_prior_buyer_fix(PDO $pdo): int
{
    $n = 0;
    try {
        $st = $pdo->prepare("SELECT phone, first_seen FROM wa_contacts WHERE source = 'query' AND last_in_at >= ? ORDER BY last_in_at DESC LIMIT 40"); $st->execute([date('Y-m-d H:i:s', time() - 2 * 86400)]); $t0 = microtime(true);
        $up = $pdo->prepare("UPDATE wa_contacts SET source = 'campaign' WHERE phone = ? AND source = 'query'");
        foreach ($st->fetchAll() as $r) { if (microtime(true) - $t0 > 3) break; $t = strtotime((string)$r['first_seen']) ?: 0; if ($t > 0 && wa_prior_buyer($pdo, (string)$r['phone'], $t)) { $up->execute([(string)$r['phone']]); $n++; } }   // at most 3 seconds per run
    } catch (Throwable $e) { }
    return $n;
}
/** Chats marked opted-out whose customer wrote AGAIN after saying Stop (before this rule existed): the chat opens again. */
function wa_optin_again_fix(PDO $pdo): int
{
    $n = 0; $stop = '/^\s*(stop|unsubscribe|band karo|band kro|no more)\s*[.!]*\s*$/iu';
    try {
        $st = $pdo->prepare("SELECT phone FROM wa_contacts WHERE optout = 1 AND last_in_at >= ? ORDER BY last_in_at DESC LIMIT 40"); $st->execute([date('Y-m-d H:i:s', time() - 3 * 86400)]);
        $mq = $pdo->prepare("SELECT mtype, body FROM wa_messages WHERE phone = ? AND dir = 'in' ORDER BY id DESC LIMIT 8"); $up = $pdo->prepare("UPDATE wa_contacts SET optout = 0, camp_optout = 1 WHERE phone = ? AND optout = 1");
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $ph) {
            $mq->execute([$ph]); $rows = $mq->fetchAll(); if (!$rows) continue;
            $newest = $rows[0]; if (preg_match($stop, (string)$newest['body']) || in_array((string)$newest['mtype'], ['reaction', 'system', 'unsupported'], true)) continue;
            $hadStop = false; foreach (array_slice($rows, 1) as $r) if (preg_match($stop, (string)$r['body'])) { $hadStop = true; break; }
            if ($hadStop) { $up->execute([$ph]); $n++; if (function_exists('wa_event')) wa_event($pdo, (string)$ph, '↩ The customer wrote again after Stop — you can chat with them again. Campaigns / promotional messages stay OFF for this customer.'); }
        }
    } catch (Throwable $e) { }
    return $n;
}
function wa_source_hook(PDO $pdo, string $key, ?string $prevIn, string $text, string $now): void
{
    if (function_exists('wa_seg_touch')) { try { wa_seg_touch($pdo, $key, $prevIn, $now); } catch (Throwable $e) { } }
    if (function_exists('wa_util_offer_reply')) wa_util_offer_reply($pdo, $key, $text);
    try { if (!function_exists('wof_tap') && is_file(__DIR__ . '/wa_offer.php')) require_once __DIR__ . '/wa_offer.php'; if (function_exists('wof_tap')) wof_tap($pdo, $key, $text); } catch (Throwable $e) { }   // a button tap on an automatic message: the price offer answers, not the bot
    if (function_exists('wa_bday_hook')) { try { if (wa_bday_hook($pdo, $key, $text)) return; } catch (Throwable $e) { error_log('wa_bday: ' . $e->getMessage()); } }   // 🎂 the customer answered our birthday question
    if (function_exists('wa_review_hook')) { try { if (wa_review_hook($pdo, $key, $text)) return; } catch (Throwable $e) { error_log('wa_review: ' . $e->getMessage()); } }   // ⭐ the 1-5 answer to our rating request
    if (function_exists('wa_cxself_hook')) { try { wa_cxself_hook($pdo, $key, $text); } catch (Throwable $e) { error_log('wa_cxself: ' . $e->getMessage()); } }   // 🎫 "complaint" → issue list → description → ticket   // 🎁 a reply to a utility follow-up → the campaign's offer goes free in the open chat
    try {
        $c = wa_contact($pdo, $key); if (!$c) return;
        if ($prevIn === null || $prevIn === '') $pdo->prepare("UPDATE wa_contacts SET first_seen = ? WHERE phone = ?")->execute([$now, $key]);   // the first time THEY wrote to us
        if (wa_camp_number($pdo, (int)($c['last_number_id'] ?? 0))) { wa_camp_mark($pdo, $key, $now); return; }   // 📢 wrote to the campaign number → Campaign, before every other guess
        // 👥 the customer SAYS they come from our community ("community se order", "કમ્યુનિટી", "कम्युनिटी", typos) → Community, even when an ad / campaign guess was set before:
        //    their own words beat our guess. Also tags the chat 'community' so the query is typed Community (wq_decide).
        if ((string)$c['source'] !== 'community' && preg_match('/c[o0]m+[u]+n+[i1]t[iy]e?|comunity|kam+y?u+ni+t+i|कम्यु?निटी|कमुनिटी|કમ્યુ?નિટી|કોમ્યુનિટી/iu', $text)) {
            $pdo->prepare("UPDATE wa_contacts SET source = 'community' WHERE phone = ?")->execute([$key]);
            try { $pdo->prepare("INSERT IGNORE INTO wa_ctags (phone, tag, src, at) VALUES (?, 'community', 'auto', ?)")->execute([$key, $now]); $pdo->prepare("INSERT IGNORE INTO wa_tagidx (phone, tag) VALUES (?, 'community')")->execute([$key]); } catch (Throwable $e) { }
            return;
        }
        // 📢 the words a Meta ad puts in the box ("I want to buy 7 × 20 ml in 2170 Hi TMPH") at the START of a new query (first message ever, or 24 h quiet) → a fresh ad query,
        //    even when this customer came from a campaign / an ad before; a campaign reply (our template in the last 3 days) stays Campaign
        $fresh = $prevIn === null || $prevIn === '' || strtotime((string)$prevIn) < time() - 86400;
        if ($fresh && in_array((string)$c['source'], ['', 'query'], true) && wa_prior_buyer($pdo, $key, time())) { $pdo->prepare("UPDATE wa_contacts SET source = 'campaign' WHERE phone = ?")->execute([$key]); return; }   // owner (12 Nov): a customer who already ORDERED is never a New query — counted as Campaign (same rule as the order allocation)
        // 🔁 owner (27 Nov 2026, Kamal: tapped "Share feedback" on a Module B message and showed as New query): a chat that was QUIET for 24 h+ and an OLD 'query' mark, where the customer now answers
        //    an AUTOMATIC message of ours (Campaign / Follow-up / Module B, not failed, last 3 days, sent after his query had closed) and NOT with an ad's ready-made text → a Campaign chat, not a New query.
        if ($fresh && $prevIn !== null && $prevIn !== '' && (string)$c['source'] === 'query' && !wa_is_ad_text($text)) {
            $q = $pdo->prepare("SELECT MAX(ts) FROM wa_messages WHERE phone = ? AND dir = 'out' AND mtype = 'template' AND emp_id = 0 AND who IN ('campaign', 'followup', 'recover') AND status <> 'failed' AND ts >= ?"); $q->execute([$key, date('Y-m-d H:i:s', time() - 3 * 86400)]); $ours = (string)$q->fetchColumn();
            if ($ours !== '' && !wa_camp_in_live_chat($pdo, $key, $ours)) { $pdo->prepare("UPDATE wa_contacts SET source = 'campaign' WHERE phone = ?")->execute([$key]); return; }
        }
        if ($fresh && (string)$c['source'] !== 'query' && wa_is_ad_text($text)) {
            // An ad's / a website button's ready-made text. Owner (26 Nov): when a campaign / follow-up of ours really REACHED this customer it is a Campaign chat, ready-made text or not; when nothing reached him
            // (no send, or every send failed) he is a new customer → a fresh query. (Before: fresh unless he swiped a reply — and a failed send counted as "sent".)
            if (!function_exists('wq_we_wrote_first') && is_file(__DIR__ . '/wq.php')) require_once __DIR__ . '/wq.php';
            $q = $pdo->prepare("SELECT COUNT(*) FROM wa_messages WHERE phone = ? AND dir = 'out' AND mtype = 'template' AND who = 'campaign' AND status <> 'failed' AND ts >= ?"); $q->execute([$key, date('Y-m-d H:i:s', time() - 3 * 86400)]);
            $reached = (int)$q->fetchColumn() > 0 || (($prevIn === null || $prevIn === '') && function_exists('wq_we_wrote_first') && wq_we_wrote_first($pdo, $key, time()));
            if (!$reached) { $pdo->prepare("UPDATE wa_contacts SET source = 'query' WHERE phone = ?")->execute([$key]); return; }
        }
        if ((string)$c['source'] !== '') return;
        $kw = trim((string)wa_team_cfg($pdo)['community_kw']);
        if ($kw !== '' && stripos($text, $kw) !== false) { $pdo->prepare("UPDATE wa_contacts SET source = 'community' WHERE phone = ?")->execute([$key]); return; }
        $q = $pdo->prepare("SELECT COUNT(*) FROM wa_messages WHERE phone = ? AND dir = 'out' AND mtype = 'template' AND who = 'campaign' AND status <> 'failed' AND ts >= ?"); $q->execute([$key, date('Y-m-d H:i:s', time() - 3 * 86400)]);
        if ((int)$q->fetchColumn() > 0) {
            // a campaign we sent while their query was still inside its 24 hours does not turn it into a Campaign chat: it stays a Query
            $live = wa_camp_in_live_chat($pdo, $key, wa_camp_sent_ts($pdo, $key));
            $pdo->prepare("UPDATE wa_contacts SET source = ? WHERE phone = ?")->execute([$live ? 'query' : 'campaign', $key]);
            return;
        }
        // WE WROTE FIRST (owner, 26 Nov): a customer who had never written to us answers a campaign / follow-up / win-back message of ours (any day) → a Campaign chat, given through the campaign line and
        // counted as a Campaign query (wq_decide has the same rule). The follow-up module's replies used to come in as fresh queries. A send that failed never reached him and does not count.
        if ($prevIn === null || $prevIn === '') {
            if (!function_exists('wq_we_wrote_first') && is_file(__DIR__ . '/wq.php')) require_once __DIR__ . '/wq.php';
            if (function_exists('wq_we_wrote_first') && wq_we_wrote_first($pdo, $key, time())) $pdo->prepare("UPDATE wa_contacts SET source = 'campaign' WHERE phone = ?")->execute([$key]);
        }
    } catch (Throwable $e) { }
}

// ---------------------------------------------------------------------------------------------------------------- customers & tags
/** Orders per phone (last 10 digits) from the Shopify order cache: count, last order day, total, name. */
function wa_order_map(PDO $pdo)   // lazy: $map[$phone10] → ['n','last','total','name'] (reads the customer summary, only the customers asked for)
{
    static $m = null; if ($m !== null) return $m; wa_cust_ready($pdo);
    return $m = new WaLazyMap(function (array $ks) use ($pdo) {
        $o = []; try { $st = $pdo->prepare("SELECT phone, n, last_order, spent, name FROM wa_cust WHERE n > 0 AND phone IN (" . wa_in($ks) . ")"); $st->execute($ks);
            foreach ($st->fetchAll() as $r) $o[(string)$r['phone']] = ['n' => (int)$r['n'], 'last' => (string)$r['last_order'], 'total' => (int)round((float)$r['spent']), 'name' => (string)$r['name']]; } catch (Throwable $e) { }
        return $o; });
}
function wa_valid_phone(string $k): bool { return (bool)preg_match('/^[6-9]\d{9}$/', $k); }
/** One phone cell from an Excel / CSV import -> the 10-digit Indian mobile, or '' when it is not one. Handles +91 / 91 / 0 / 0091 in front, spaces, dashes, dots,
 *  a trailing '.0' (Excel number), two numbers in one cell (first mobile wins). Never guesses: 9.19876E+11 (Excel cut the digits) and foreign numbers give ''. */
function wa_imp_phone($v): string
{
    $v = trim((string)$v); if ($v === '' || preg_match('/\d[.,]\d+e\+?\d+/i', $v)) return '';
    foreach (preg_split('/\s*[\/,;|&]\s*|\s+or\s+/i', $v) as $p) {
        $p = preg_replace('/\.0+$/', '', trim($p)) ?? ''; $d = preg_replace('/\D+/', '', $p) ?? '';
        if (strlen($d) === 14 && strpos($d, '0091') === 0) $d = substr($d, 4); elseif (strlen($d) === 13 && strpos($d, '091') === 0) $d = substr($d, 3);
        elseif (strlen($d) === 12 && strpos($d, '91') === 0) $d = substr($d, 2); elseif (strlen($d) === 11 && $d[0] === '0') $d = substr($d, 1);
        if (strlen($d) === 10 && wa_valid_phone($d)) return $d;
    }
    return '';
}
/** Tags from an import: "VIP, Diwali 2026; retail" -> ['vip', 'diwali_2026', 'retail'] (lower case, a-z 0-9 _, 28 letters, at most 8). */
function wa_imp_tags($v): array
{
    $a = is_array($v) ? $v : preg_split('/[,;|]/', (string)$v); $o = [];
    foreach ($a as $t) { $t = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower(trim((string)$t))) ?? '', '_'); $t = rtrim(substr($t, 0, 28), '_'); if ($t !== '') $o[$t] = true; }
    return array_slice(array_keys($o), 0, 8);
}
/** How many of our template messages the customer has not answered (sent after their last message). */
function wa_ignored_map(PDO $pdo)   // lazy: $map[$phone10] → how many of our template messages got no answer
{
    static $m = null; if ($m !== null) return $m; wa_cust_ready($pdo);
    return $m = new WaLazyMap(function (array $ks) use ($pdo) {
        $o = []; try { $st = $pdo->prepare("SELECT phone, ign FROM wa_cust WHERE ign > 0 AND phone IN (" . wa_in($ks) . ")"); $st->execute($ks); foreach ($st->fetchAll() as $r) $o[(string)$r['phone']] = (int)$r['ign']; } catch (Throwable $e) { }
        return $o; });
}
/** The universe of customers: src = contacts (people who wrote to us) · all (+ every Shopify customer with a phone) · paste (a typed list). */
function wa_aud_rows(PDO $pdo, string $src, array $paste = [], string $q = ''): array
{
    // Only for a typed list (small). Contacts / Campaigns / Tags / Export read the customer summary with SQL (wa_aud_page / wa_aud_each) — nothing loads every customer into memory any more.
    wa_cust_ready($pdo); $rows = []; $now = time();
    if ($src === 'paste') {
        $want = []; foreach ($paste as $k) { $k = wa_key($k); if (wa_valid_phone($k)) $want[$k] = true; }
        foreach (wa_aud_each($pdo, 'all', [], '', array_keys($want)) as $r) { $rows[$r['phone']] = $r; }
        foreach (array_keys($want) as $k) if (!isset($rows[$k])) $rows[$k] = ['phone' => $k, 'name' => '', 'known' => false, 'orders' => 0, 'last_order' => '', 'days' => null, 'spent' => 0, 'ignored' => 0, 'optout' => false, 'last_in_at' => null, 'last_out_at' => null, 'last_number_id' => 0, 'source' => '', 'assigned_emp' => 0, 'status' => '', 'tag' => '', 'first_seen' => null];
        return $rows;
    }
    foreach (wa_aud_each($pdo, $src === 'all' ? 'all' : 'contacts', [], $q) as $r) $rows[$r['phone']] = $r;
    return $rows;
}
/** The filters used by Contacts and Campaigns: st · ord · dsl · ign · src · wrote. */
function wa_aud_apply(array $rows, array $f): array
{
    $now = time(); $out = [];
    foreach ($rows as $r) {
        $st = (string)($f['st'] ?? ''); $in = $r['last_in_at'] ? strtotime((string)$r['last_in_at']) : 0; $o = $r['last_out_at'] ? strtotime((string)$r['last_out_at']) : 0;
        if ($st === 'waiting' && !($in > 0 && $in > $o && !$r['optout'] && $r['status'] === 'open')) continue;
        if ($st === 'noreply' && $in > 0) continue;
        if ($st === 'optout' && !$r['optout']) continue;
        $ord = (string)($f['ord'] ?? ''); if ($ord !== '') { $n = $r['orders']; if ($ord === '0' && $n !== 0) continue; if ($ord === '1' && $n !== 1) continue; if ($ord === '2' && $n !== 2) continue; if ($ord === '3' && $n < 3) continue; }
        $dsl = (string)($f['dsl'] ?? ''); if ($dsl !== '') { $d = $r['days']; if ($d === null) continue; if ($dsl === '30' && $d > 30) continue; if ($dsl === '60' && ($d < 31 || $d > 60)) continue; if ($dsl === '90' && ($d < 61 || $d > 90)) continue; if ($dsl === '91' && $d <= 90) continue; }
        $ign = (int)($f['ign'] ?? 0); if ($ign > 0 && $r['ignored'] < $ign) continue;
        $gt = (string)($f['gtag'] ?? ''); if ($gt !== '' && function_exists('wag_row_tags') && !in_array($gt, wag_row_tags($r), true)) continue;   // a tag from the Tags screen (auto tags, people's tags, Claude's tags)
        $src = (string)($f['src'] ?? ''); if ($src !== '') { if ($src === 'none') { if ($r['source'] !== '') continue; } elseif ($r['source'] !== $src) continue; }
        $wr = (string)($f['wrote'] ?? ''); if ($wr === '30' && !($in > $now - 30 * 86400)) continue; if ($wr === '7' && !($in > $now - 7 * 86400)) continue; if ($wr === 'old' && ($in === 0 || $in > $now - 30 * 86400)) continue;
        $out[] = $r;
    }
    return $out;
}

// ---------------------------------------------------------------------------------------------------------------- business profile at Meta
function wa_profile_fields(): string { return 'about,address,description,email,profile_picture_url,websites,vertical'; }
function wa_profile_get(array $n): array
{
    [$c, $d] = wa_api('GET', '/' . $n['phone_id'] . '/whatsapp_business_profile?fields=' . wa_profile_fields());
    if ($c < 200 || $c >= 300 || !is_array($d)) return [false, wa_err($d, 'Meta did not answer.')];
    $p = (array)($d['data'][0] ?? []);
    return [true, ['about' => (string)($p['about'] ?? ''), 'address' => (string)($p['address'] ?? ''), 'description' => (string)($p['description'] ?? ''), 'email' => (string)($p['email'] ?? ''), 'photo' => (string)($p['profile_picture_url'] ?? ''),
        'websites' => array_values(array_map('strval', (array)($p['websites'] ?? []))), 'vertical' => (string)($p['vertical'] ?? '')]];
}
function wa_verticals(): array
{
    return ['BEAUTY' => 'Beauty, spa and salon', 'RETAIL' => 'Shopping and retail', 'APPAREL' => 'Clothing and apparel', 'GROCERY' => 'Grocery and retail', 'OTHER' => 'Other', 'AUTO' => 'Automotive', 'EDU' => 'Education', 'ENTERTAIN' => 'Entertainment', 'EVENT_PLAN' => 'Event planning',
        'FINANCE' => 'Finance and banking', 'HEALTH' => 'Medical and health', 'HOTEL' => 'Hotel and lodging', 'NONPROFIT' => 'Non-profit', 'PROF_SERVICES' => 'Professional services', 'RESTAURANT' => 'Restaurant', 'TRAVEL' => 'Travel and transportation'];
}
/** Checks the profile fields against Meta's limits. Returns [clean, error]. */
function wa_profile_clean(array $in): array
{
    $about = trim((string)($in['about'] ?? '')); $desc = trim((string)($in['description'] ?? '')); $addr = trim((string)($in['address'] ?? '')); $mail = trim((string)($in['email'] ?? '')); $vert = strtoupper(trim((string)($in['vertical'] ?? '')));
    if ($about === '') return [null, 'The bio (About) cannot be empty — WhatsApp needs at least one character.'];
    if (mb_strlen($about) > 139) return [null, 'The bio can be up to 139 characters (now ' . mb_strlen($about) . ').'];
    if (mb_strlen($desc) > 512) return [null, 'The description can be up to 512 characters (now ' . mb_strlen($desc) . ').'];
    if (mb_strlen($addr) > 256) return [null, 'The address can be up to 256 characters.'];
    if ($mail !== '' && (!filter_var($mail, FILTER_VALIDATE_EMAIL) || mb_strlen($mail) > 128)) return [null, 'That email address does not look right.'];
    $web = []; foreach ((array)($in['websites'] ?? []) as $w) { $w = trim((string)$w); if ($w === '') continue; if (!preg_match('#^https?://[^\s]+\.[^\s]+$#i', $w) || mb_strlen($w) > 256) return [null, 'A website must start with http:// or https:// — “' . mb_substr($w, 0, 40) . '” does not.']; $web[] = $w; }
    if (count($web) > 2) return [null, 'WhatsApp allows up to 2 websites.'];
    if (!isset(wa_verticals()[$vert])) $vert = 'BEAUTY';
    return [['about' => $about, 'description' => $desc, 'address' => $addr, 'email' => $mail, 'websites' => $web, 'vertical' => $vert], ''];
}
/** The app id that the permanent token belongs to (needed for the photo upload). WA_APP_ID in config.php wins. */
function wa_app_id(PDO $pdo): string
{
    $c = wa_cfg_val('WA_APP_ID'); if ($c !== '') return $c;
    $s = trim((string)setting_get($pdo, 'wa_app_id', '')); if ($s !== '') return $s;
    [$cd, $d] = wa_api('GET', '/app'); $id = is_array($d) ? (string)($d['id'] ?? '') : '';
    if ($cd >= 200 && $cd < 300 && $id !== '') { setting_set($pdo, 'wa_app_id', $id); return $id; }
    return '';
}
/** Profile photo: Meta's resumable upload (3 calls), then the handle goes to the number. Returns [ok, message]. */
function wa_profile_photo(PDO $pdo, array $n, string $path, string $mime): array
{
    $app = wa_app_id($pdo); if ($app === '') return [false, 'Could not find the Meta app id for the token. Add  define(\'WA_APP_ID\', \'your app id\');  to config.php (Meta app → Settings → Basic → App ID).'];
    $bytes = (string)file_get_contents($path); $len = strlen($bytes); if ($len === 0) return [false, 'The photo is empty.'];
    $tok = wa_cfg_val('WA_TOKEN'); $base = 'https://graph.facebook.com/' . wa_graph();
    [$c1, $d1] = wa_http('POST', $base . '/' . $app . '/uploads?file_length=' . $len . '&file_type=' . rawurlencode($mime) . '&file_name=' . rawurlencode('profile.' . ($mime === 'image/png' ? 'png' : 'jpg')), ['Authorization: Bearer ' . $tok]);
    $uid = is_array($d1) ? (string)($d1['id'] ?? '') : ''; if ($c1 < 200 || $c1 >= 300 || $uid === '') return [false, 'Meta did not start the upload: ' . wa_err($d1)];
    [$c2, $d2] = wa_http('POST', $base . '/' . $uid, ['Authorization: OAuth ' . $tok, 'file_offset: 0', 'Content-Type: application/octet-stream'], $bytes);
    $h = is_array($d2) ? (string)($d2['h'] ?? '') : ''; if ($c2 < 200 || $c2 >= 300 || $h === '') return [false, 'Meta did not take the photo: ' . wa_err($d2)];
    [$c3, $d3] = wa_api('POST', '/' . $n['phone_id'] . '/whatsapp_business_profile', ['messaging_product' => 'whatsapp', 'profile_picture_handle' => $h]);
    if ($c3 < 200 || $c3 >= 300) return [false, 'Meta did not set the photo: ' . wa_err($d3)];
    return [true, ''];
}

// ---------------------------------------------------------------------------------------------------------------- sending room of each number
function wa_ramp_cap(int $ageDays): int { return $ageDays < 3 ? 250 : ($ageDays < 7 ? 500 : ($ageDays < 14 ? 1000 : ($ageDays < 21 ? 2500 : ($ageDays < 28 ? 5000 : ($ageDays < 42 ? 10000 : 1000000))))); }
require_once __DIR__ . '/wa_lim.php';
/** 📈 The owner's growing HOURLY cap for a trusted account (Meta's limit 10,000+): starts at 1,000 new people an hour; every hour it looks at the campaign sends of the
 *  hour before last (their delivery receipts have arrived by then) — enough sent (half the cap or more), 80%+ delivered, 10% or fewer failed and every connected number still
 *  High quality → the cap doubles (Meta's per-customer refusals — 131049 marketing limit, 131026 not on WhatsApp, 130472 experiment — say nothing about the account and are left out); 20%+ failed or a number dropped to Medium / Low → it halves (never below 1,000); otherwise it stays. Meta's 24-hour limit (90% of it) stays the ceiling.
 *  Setting wa_camp_auto = {cap, hour, hist[]}; wa_camp_auto_on = 0 turns it off. */
function wa_camp_auto_cap(PDO $pdo, int $tier, array $health): array
{
    // 📈 ONE hourly speed PER NUMBER (owner's rule: 1,000 an hour per number, campaigns on that number share it). Each number grows on its own:
    // every hour it looks at that number's campaign sends of the hour before last — Meta's per-customer refusals (131049 held, 131026 not on WhatsApp,
    // 130472 experiment) are left out: enough sent (half its speed or more), 80%+ delivered, 10% or fewer failed and the number still High → doubles;
    // the number dropped to Medium / Low or 20%+ failed → halves (never below 1,000); else it stays. Ceiling: 90% of Meta's daily limit.
    $max = (int)floor($tier * 0.9); $A = json_decode((string)setting_get($pdo, 'wa_camp_auto', ''), true); if (!is_array($A)) $A = [];
    $caps = is_array($A['caps'] ?? null) ? $A['caps'] : []; $hour = date('Y-m-d H'); $hist = array_values((array)($A['hist'] ?? []));
    $START = 15000;   // owner (11 Nov 2026): every number runs 15,000 new people an hour (was 5,000, then 10,000), the Medium one too — it does not grow while quality is not High
    $old0 = (int)($A['start'] ?? 0) === $START ? max($START, (int)($A['cap'] ?? $START)) : $START;
    if ((int)($A['start'] ?? 0) !== $START) { foreach ($caps as $k => $v) $caps[$k] = $START; $A['start'] = $START; $A['caps'] = $caps; $A['cap'] = $old0; try { setting_set($pdo, 'wa_camp_auto', json_encode($A)); } catch (Throwable $e) { } }   // once: lift the old 1,000 to 3,500
    $hq = []; foreach ($health as $h) $hq[(int)$h['id']] = $h;
    try { foreach ($pdo->query("SELECT id, label, display, camp_ok FROM wa_numbers")->fetchAll() as $n) if (isset($hq[(int)$n['id']])) { $hq[(int)$n['id']]['label'] = (string)$n['label'] !== '' ? (string)$n['label'] : (string)$n['display']; if ((int)$n['camp_ok'] !== 1) unset($hq[(int)$n['id']]); } } catch (Throwable $e) { }
    foreach ($hq as $nid => $h) if (($h['status'] ?? '') !== '' && $h['status'] !== 'CONNECTED') unset($hq[$nid]);   // a number that cannot send (pending at Meta / switched off for campaigns) is not listed
    if (($A['hour'] ?? '') !== $hour) {
        $from = date('Y-m-d H:i:s', time() - 7200); $to = date('Y-m-d H:i:s', time() - 3600); $st = [];
        try { $q = $pdo->prepare("SELECT number_id, status, COUNT(*) AS c FROM wa_messages WHERE dir = 'out' AND who = 'campaign' AND ts >= ? AND ts < ? AND err_code NOT IN (131049, 131026, 130472, 131042, 131031) GROUP BY number_id, status"); $q->execute([$from, $to]);
            foreach ($q->fetchAll() as $r) { $nid = (int)$r['number_id']; $st[$nid] = $st[$nid] ?? [0, 0, 0]; $c = (int)$r['c']; $st[$nid][0] += $c; if (in_array($r['status'], ['delivered', 'read'], true)) $st[$nid][1] += $c; if ($r['status'] === 'failed') $st[$nid][2] += $c; } } catch (Throwable $e) { }
        foreach ($hq as $nid => $h) {
            if (($h['status'] ?? '') !== '' && $h['status'] !== 'CONNECTED') continue;
            $old = max($START, (int)($caps[$nid] ?? $old0)); $cap = $old; [$n, $del, $fail] = $st[$nid] ?? [0, 0, 0]; $why = 'kept';
            if (($h['quality'] ?? '') === 'RED') { $cap = max($START, (int)floor($old / 2)); $why = 'quality dropped to Low — halved'; }
            elseif ($n >= 50 && $fail / $n > 0.2) { $cap = max($START, (int)floor($old / 2)); $why = round($fail * 100 / $n) . '% failed — halved'; }
            elseif ($n >= $old * 0.5 && $del / max(1, $n) >= 0.8 && $fail / max(1, $n) <= 0.1) { $cap = $old * 2; $why = round($del * 100 / max(1, $n)) . '% delivered — doubled'; }
            elseif ($n < $old * 0.5) $why = $n . ' sent in that hour — kept (it grows after a full good hour)';
            $cap = min($cap, max(1000, $max)); $caps[$nid] = $cap;
            if (!empty($A['hour'])) $hist[] = ['hour' => $hour, 'nid' => $nid, 'sent' => $n, 'delivered' => $del, 'failed' => $fail, 'from' => $old, 'to' => $cap, 'why' => $why];
        }
        $A = ['caps' => $caps, 'cap' => $old0, 'start' => $START, 'hour' => $hour, 'hist' => array_slice($hist, -48)]; try { setting_set($pdo, 'wa_camp_auto', json_encode($A)); } catch (Throwable $e) { }
    }
    // ⚡ Server load (15 Nov): "how many customers each number messaged in the last hour" read an hour of campaign messages on every call of every campaign worker (3.4% of the database work). One count serves all for 5 s.
    $usedBy = []; try { $__ub = function () use ($pdo) { $q = $pdo->prepare("SELECT number_id, COUNT(DISTINCT phone) AS n FROM wa_messages WHERE dir = 'out' AND who = 'campaign' AND mtype = 'template' AND status <> 'failed' AND ts >= ? GROUP BY number_id"); $q->execute([date('Y-m-d H:i:s', time() - 3600)]); return $q->fetchAll(PDO::FETCH_ASSOC); };
        foreach ((function_exists('hrms_memo') ? hrms_memo('wa_camp_used_hour', 5, $__ub) : $__ub()) as $r) $usedBy[(int)$r['number_id']] = (int)$r['n']; } catch (Throwable $e) { }
    $nums = []; foreach ($hq as $nid => $h) { $cap = min(max(1000, (int)($caps[$nid] ?? $old0)), max(1000, $max)); $u = $usedBy[$nid] ?? 0; $nums[$nid] = ['cap' => $cap, 'used_hour' => $u, 'left_hour' => max(0, $cap - $u), 'label' => (string)($h['label'] ?? ('Number ' . $nid))]; }
    $all = array_sum(array_column($nums, 'cap')); $usedAll = array_sum(array_column($nums, 'used_hour'));
    return ['nums' => $nums, 'cap' => $all, 'used_hour' => $usedAll, 'left_hour' => max(0, $all - $usedAll), 'max' => $max, 'hist' => $hist];
}
/** For each number: today's cap (slow ramp-up, quality, Meta's daily limit), what is used in the last 24 h and what is left. Also the shared portfolio limit. */
function wa_number_caps(PDO $pdo, array $health): array
{
    try { if (function_exists('wa_more_tables')) wa_more_tables($pdo); } catch (Throwable $e) { }   // owner 20 Nov 2026: the numbers' columns (hold, retired, tier_manual …) are made BEFORE anything reads them, in whatever request comes first after a deploy
    // owner 20 Nov 2026: a number whose limit Meta does not tell yet (new number, name in review) must NOT borrow the biggest limit of the other numbers (1 lakh) — it uses the limit the owner typed, else a low 250
    $anyKnown = false; foreach ($health as $h) if ($h['tier'] !== null) { $anyKnown = true; break; }
    $man = []; try { foreach ($pdo->query("SELECT * FROM wa_numbers")->fetchAll() as $r) $man[(int)$r['id']] = (int)($r['tier_manual'] ?? 0); } catch (Throwable $e) { }
    $tsrc = []; foreach ($health as $k => $h) { $id0 = (int)$h['id']; $m0 = $man[$id0] ?? 0; if ($m0 > 0) { $health[$k]['tier'] = $m0; $tsrc[$id0] = 'manual'; } elseif ($h['tier'] === null) { $health[$k]['tier'] = 250; $tsrc[$id0] = 'assumed'; } else $tsrc[$id0] = 'meta'; }   // a limit the owner typed for a number ALWAYS wins over what Meta's API says
    $tier = null; foreach ($health as $h) if ($h['tier'] !== null) { if ($h['tier'] === -1) { $tier = 1000000; break; } $tier = max((int)$tier, (int)$h['tier']); }
    $tierAssumed = !$anyKnown; if ($tier === null) $tier = 250;
    // owner 20 Nov 2026: numbers of ONE WhatsApp account share Meta's limit (the highest of them); a number of ANOTHER account / portfolio has its OWN limit — it must never take the biggest limit of the other accounts (1 lakh), also not when the mode went back to 'shared'
    $wb = []; try { foreach ($pdo->query("SELECT id, waba_id FROM wa_numbers")->fetchAll() as $r) { $w = trim((string)$r['waba_id']); $wb[(int)$r['id']] = $w !== '' ? $w : wa_cfg_val('WA_WABA_ID'); } } catch (Throwable $e) { }
    $gT = []; foreach ($health as $h) { $w = $wb[(int)$h['id']] ?? ''; $t = $h['tier'] === -1 ? 1000000 : (int)$h['tier']; $gT[$w] = max($gT[$w] ?? 0, $t); }
    $gUsed = [];
    $perNum = (string)setting_get($pdo, 'wa_limit_mode', 'per_number') === 'per_number';   // (14 Nov: unset now means per number — one shared pool of 90% of the tier blocked every normal campaign while Meta kept accepting messages; the guard in wa_limit_guard() goes back to 'shared' by itself if Meta really refuses)
    $sumT = 0;   // 'shared': Meta's limit is ONE pool for the whole business account (the highest number's limit) · 'per_number': every number has its own limit (guarded: see wa_limit_guard)
    $cfg = wa_team_cfg($pdo); $since = date('Y-m-d H:i:s', time() - 86400);
    $lu = wa_lim_used($pdo, $since); $used = $lu['by'];
    // each number's first template send never moves, so it is looked up once and remembered (the full scan of wa_messages took seconds and ran every time the Campaign panel opened)
    $first = []; $fc = json_decode((string)setting_get($pdo, 'wa_first_tpl_cache', ''), true); $fc = is_array($fc) ? $fc : [];
    $needScan = false; foreach ($health as $h) { if (empty($fc[(int)$h['id']]) && (int)($fc['_t'] ?? 0) < time() - 86400) $needScan = true; }   // 1 h -> 1 day (2 Dec 00:50: a number that never sent a template made this scan of ALL messages run every hour: 6 minutes on a loaded server)
    if ($needScan && isset($fc['_t']) && function_exists('hrms_busy') && hrms_busy()) $needScan = false;   // 🛡 busy server: what is remembered is used
    if ($needScan) {
        // ONE scan at a time on the whole server (30 Nov: 12 copies of 5 minutes each). A named database lock is asked for without waiting: whoever does not get it uses what is remembered.
        // The stamp alone was not enough: a request that had read the settings before the stamp was saved still started its own copy.
        $__lk = 1; try { $__lk = (int)$pdo->query("SELECT GET_LOCK('hrms_wa_first_tpl', 0)")->fetchColumn(); } catch (Throwable $e) { $__lk = 1; }
        if ($__lk === 1) {
            try {
                $__fresh = null; try { $__q = $pdo->prepare("SELECT setting_value FROM hrms_settings WHERE setting_key = ?"); $__q->execute(['wa_first_tpl_cache']); $__fresh = json_decode((string)$__q->fetchColumn(), true); } catch (Throwable $e) { }
                if (is_array($__fresh) && (int)($__fresh['_t'] ?? 0) >= time() - 3600) $fc = $__fresh;   // somebody finished (or started) the scan since this request read the settings
                else {
                    $fc['_t'] = time();
                    try { setting_set($pdo, 'wa_first_tpl_cache', json_encode($fc)); } catch (Throwable $e) { }   // the stamp is saved BEFORE the scan
                    foreach ($pdo->query("SELECT number_id, MIN(ts) AS t FROM wa_messages WHERE dir = 'out' AND mtype = 'template' GROUP BY number_id")->fetchAll() as $r) $fc[(int)$r['number_id']] = (string)$r['t'];
                    try { setting_set($pdo, 'wa_first_tpl_cache', json_encode($fc)); } catch (Throwable $e) { }
                }
            } finally { try { $pdo->query("SELECT RELEASE_LOCK('hrms_wa_first_tpl')"); } catch (Throwable $e) { } }
        }
    }
    foreach ($fc as $k => $v) if ($k !== '_t' && $v) $first[(int)$k] = (string)$v;
    $port = $lu['all'];
    $rows = $pdo->query("SELECT * FROM wa_numbers")->fetchAll(); $camp = []; $holdM = []; foreach ($rows as $r) { $camp[(int)$r['id']] = (int)($r['camp_ok'] ?? 1) === 1; $holdM[(int)$r['id']] = (int)($r['hold'] ?? 0) === 1; }   /* owner 20 Nov 2026: SELECT * and ?? — a column that is added in a later deploy (hold, retired …) must never break this page when the table is not updated yet (it did: 'Unknown column hold' on the Campaigns page) */
    $allBlocked = true; foreach ($health as $h0) { $pb0 = (string)setting_get($pdo, 'wa_payblock_' . (int)$h0['id'], ''); if ($pb0 === '' || strtotime($pb0) <= time() - 3 * 3600) { $allBlocked = false; break; } }   // EVERY number marked → none is skipped (each is still tried; Meta decides) so a campaign never sits idle behind my own rule
    $out = [];
    foreach ($health as $h) {
        $id = (int)$h['id']; $age = isset($first[$id]) ? (int)floor((time() - strtotime($first[$id])) / 86400) : 0;
        $ownT = $perNum ? ($h['tier'] === -1 ? 1000000 : (int)$h['tier']) : ($gT[$wb[$id] ?? ''] ?? $tier);   // per number: its own limit · shared: the limit of ITS OWN WhatsApp account (never another portfolio's)
        // slow start protects a NEW account only: once Meta itself trusts the account (limit 10,000 or more) Meta's own limit is the cap; owner 20 Nov 2026: in per-number mode it is the NUMBER's own limit that counts, so a new number of another portfolio (limit 2,000) gets the slow start (250 / 500 / 1,000 … a day by its age) although the old numbers are trusted
        $young = $ownT < 10000 && $age < 42;   // owner 20 Nov 2026: a YOUNG number with a small own limit (a new number of another portfolio) ALWAYS gets the slow start, whatever the team setting says — the 2nd port number got 835 campaign + 2,086 follow-up messages in its first hours and its rating fell to Yellow
        $own11 = $id === 11 && ($man[$id] ?? 0) > 0; if ($own11) { $young = false; }   // owner 23 Nov 2026: "loosen the 3-day rule for number 11" - its day limit is the one typed for it (tier_manual: 500, doubling once a day by Module B), not the 250 / 500 / 1,000 age steps
        $ramp = !$own11 && (($cfg['ramp'] && $ownT < 10000) || $young);
        $cap = $ramp ? wa_ramp_cap($age) : 1000000; $why = $ramp && $cap < $ownT ? 'slow start (day ' . ($age + 1) . ')' : '';
        $cap = min($cap, max(1, (int)$ownT));   // owner 20 Nov 2026: the full limit of the number (2,000 = 2,000), no 90% gate of our own
        if (($young || $own11) && $cap > 0) $cap = max(1, intdiv($cap, 2));   // owner 23 Nov 2026: a small NEW number uses only HALF of the limit that opens for it (number 11: 1,000 -> 500; a new number on its slow start / small Meta limit: half)
        // owner (11 Nov 2026): a Medium quality number counts as High (no half speed); only Low stops it
        try { $hu = (int)setting_get($pdo, 'wa_half_until_' . $id, '0'); if ($hu > time() && $cap > 1) { $cap = max(1, intdiv($cap, 2)); $why = trim($why . ' · 50% of the limit until ' . date('d M H:i', $hu) . ' (24 hours after the unlock)'); } } catch (Throwable $e) { }   // owner 6 Dec 2026: a number opened after the step ladder runs at HALF of its daily limit for 24 hours, then normal
        if ($h['quality'] === 'RED') { $cap = 0; $why = 'quality is Low — stopped'; }
        if ($h['status'] !== '' && $h['status'] !== 'CONNECTED') { $cap = 0; $why = 'not connected'; }
        if (($h['subscribed'] ?? null) === false && !isset($first[$id])) { $cap = 0; $why = 'webhook not connected — replies to its messages would not arrive; connect the app to this WhatsApp account first'; }   // owner 20 Nov 2026: a new number that has not sent anything yet is not used while its webhook is not connected
        if ((string)($h['status'] ?? '') === '' && empty($h['stale'])) { $cap = 0; $why = 'not checked at Meta yet (no status could be read) — not used for campaigns until it shows CONNECTED'; }   // owner 20 Nov 2026: a brand-new number (e.g. from another portfolio / token) is never used before Meta confirms it is connected
        if (empty($camp[$id])) { $cap = 0; $why = 'switched off for campaigns'; }
        if (!empty($holdM[$id])) { $cap = 0; $why = '🔒 locked — replies only (no campaigns, follow-ups or complaint messages) until you unlock it'; }   // owner 20 Nov 2026: a new number stays locked until its messages are approved and its Meta limit is checked
        try { $pb = (string)setting_get($pdo, 'wa_payblock_' . $id, ''); if ($allBlocked === false && $pb !== '' && strtotime($pb) > time() - 3 * 3600) { $cap = 0; $why = 'payment problem at Meta (131042) — campaigns go through the other number(s) now; tried again after 3 hours'; } } catch (Throwable $e) { }   // owner (9 Nov): when one number has the payment problem, everything moves to the other number by itself
        // 🛑 Meta spam limit (131048) hit on THIS number: it rests (default 3 hours, setting wa_spam_hours) while the other numbers send; the campaign is not paused. Every number resting = nothing sends until the first one is back.
        try { $sbk = (string)setting_get($pdo, 'wa_spamblock_' . $id, ''); $sph = max(1, min(24, (int)(setting_get($pdo, 'wa_spam_hours', '3') ?: 3))); if ($sbk !== '' && strtotime($sbk) > time() - $sph * 3600) { $cap = 0; $why = 'Meta spam limit on this number (131048) — it rests for ' . $sph . ' hours, the other numbers send'; } } catch (Throwable $e) { }
        if ($cap > 0) { $sumT += $ownT; if (!$perNum) $gUsed[$wb[$id] ?? ''] = $ownT; }
        $u = $used[$id] ?? 0; $out[$id] = ['cap' => $cap, 'used' => $u, 'left' => max(0, $cap - $u), 'why' => $why, 'age' => $age, 'tier' => $ownT, 'tier_src' => $tsrc[$id] ?? 'meta'];
    }
    $pT = $perNum ? ($sumT > 0 ? $sumT : $tier) : ($gUsed ? array_sum($gUsed) : $tier);   // shared: one pool PER WhatsApp account, added up
    $out['_port'] = ['tier' => $pT, 'assumed' => $tierAssumed, 'used' => $port, 'left' => max(0, (int)floor($pT * WA_TIER_MARGIN) - $port), 'mode' => $perNum ? 'per_number' : 'shared'];
    if ($tier >= 10000 && (string)setting_get($pdo, 'wa_camp_auto_on', '1') === '1') {   // trusted account: the owner's growing hourly cap (1,000 an hour → doubles each good hour)
        $au = wa_camp_auto_cap($pdo, $tier, $health); $out['_port']['auto'] = $au;   // this hour's speed is PER NUMBER (applied by the campaign sender only); order updates, tickets and follow-ups never wait for it
    }
    return $out;
}
}

// ---------------------------------------------------------------------------------------------------------------- add-ons (media library, campaigns / follow-ups / reports)
require_once __DIR__ . '/wa_scale.php';   // speed at 100,000+ customers: indexes, customer summary, lazy maps
require_once __DIR__ . '/wa_media.php';
require_once __DIR__ . '/wa_camp.php';
require_once __DIR__ . '/wa_learn.php';   // shared brain: guidebook suggestions + the learning queue
require_once __DIR__ . '/wa_proof.php';   // Stage C: automatic order proof + chat library feed
require_once __DIR__ . '/wa_hand.php';    // hand-over: HOT chats, Accept, reminders, payment link
require_once __DIR__ . '/wa_sales.php';   // WhatsApp Sales: Board, Give queries, Focus (new-number data only)
require_once __DIR__ . '/wa_growth.php';  // growth engine: phone panel, results, tags, History, signals, bot, builder, flows (wa_flows.php)
require_once __DIR__ . '/wa_brain.php';   // follow-up plans + engine (wa_follow.php), template ladder, quality guard, Learning & Improvement endpoints (learn.*)
require_once __DIR__ . '/wa_fu_coach.php';   // 🔁 Learning → Follow-ups: Claude builds the whole follow-up plan from one summary (fu.coach_*) — after wa_brain.php (needs the follow-up engine)
require_once __DIR__ . '/wa_autopilot.php';   // 🔁 Follow-up Autopilot: 6 paths, offers on day 2/4/7/10, festival box, teach each day, results (fu.ap_*) — after wa_fu_coach.php
require_once __DIR__ . '/wa_journey.php';   // 🗓 60-day Journey: two tracks, rolling entry / exit, central offer registry, nightly topics, festival watcher, general brain (fu.wj_*) — after wa_autopilot.php
require_once __DIR__ . '/wa_orders.php';   // live orders in the chat, Needs attention cases for Dispatch, order-update messages, Store info (wa.ord_*, wa.store_*)
if (is_file(__DIR__ . '/cust_bday.php')) require_once __DIR__ . '/cust_bday.php';   // 🎂 birthdays collected at ordering
if (is_file(__DIR__ . '/wa_review.php')) require_once __DIR__ . '/wa_review.php';   // ⭐ rating request 5 days after delivery → Judge.me (5) or a complaint (lower)
require_once __DIR__ . '/wa_smart.php';    // Smart campaigns (Claude plans a campaign from one line) + the Normal-campaign upgrade (wa.smart_*, wa.camp_suggest POST, wa.camp_speed)
require_once __DIR__ . '/wa_util.php';
require_once __DIR__ . '/wa_done.php';
require_once __DIR__ . '/wa_cxself.php';   // 🎫 a customer raises a complaint ticket themselves on WhatsApp    // ✅ order completed: one thank-you, then no automatic messages today and tomorrow (wa.order_done)    // ✨ utility versions of a campaign message (wa.tpl_make_utility, wa.tpl_utility_list)
require_once __DIR__ . '/wa_diag.php';    // 🩺 Diagnose a campaign: why it failed, from the database + Meta live (wa.camp_diagnose)
require_once __DIR__ . '/wa_origin.php';  // 📍 "Where did you find us?" asked when a new enquiry starts; the answer tags the chat (wa.origin_save)
require_once __DIR__ . '/wa_kw.php';   // keyword auto-replies: 20 / 50 / 100 ML combo, offer
require_once __DIR__ . '/wa_greet.php';   // Greetings: decided greeting per customer type + fixed replies, Claude writes from the Teach brain, synced into the Selling rules (wa.greet_*)
require_once __DIR__ . '/wa_lists.php';   // 📋 Lists: ready perfume lists from live sales (Top 5 winter, Best sellers…), Claude builds and edits them (wl.*)
require_once __DIR__ . '/wa_cust.php';    // 👥 Customers screen: date range first, tags any / all / not, pages, select all, bulk tag, 📁 segments, picked people for campaigns (wa.cs_*)
require_once __DIR__ . '/wa_cmpx.php';    // 🧪 test send · 🔁 no-reply follow-ups · 🚨 delivery alerts (wa.cx_*)
require_once __DIR__ . '/wa_cfun.php';    // 📊 Customer funnel: one row per number (replied / failed / delivered / untried + orders), hourly job, Excel download (wa.cf_*)
require_once __DIR__ . '/wa_kflow.php';   // 🔑 Key flows: fixed answers for fixed messages, built on a canvas (wa.kf_*); answers before the old flows, greetings and the bot
require_once __DIR__ . '/wa_camp_report.php';   // 📊 campaign report card + learnings of all campaigns + person-vs-bot replies that win orders (wa.camp_report, wa.camp_advice, wa.camp_learn, wa.pvb_run)
require_once __DIR__ . '/wa_late.php';     // ⏰ late replies: every chat that waits 10+ minutes for its salesperson is marked (wa_late)
require_once __DIR__ . '/wa_bill.php';     // 💰 Billing & spend: what WhatsApp cost per day / month and what it brought back (wa.bill)
if (function_exists('wa_simple_ensure')) wa_simple_ensure();   // 🤖 the sales lane's checks BEFORE wq.php: its wq.* actions (Requests, take, assign) answer while it is being included
require_once __DIR__ . '/wq.php';         // WhatsApp Sales (query types, tags, no-answer flow, board, cut-over adapter): wq.* — BEFORE wa_seg.php
require_once __DIR__ . '/wq_rescue.php';   // 🛟 Rescue queries: effort-missed queries, a daily rescue team, +2% bonus on won orders (wq.rescue_*) - BEFORE wa_seg.php
require_once __DIR__ . '/wq_rescue_more.php';   // 🛟 Rescue part 2: ready messages for Meta, AI draft, per-person table, alerts, AI check (wq.rescue_tpl_*, wq.rescue_stats …) - BEFORE wa_seg.php
require_once __DIR__ . '/wq_topics.php';   // 🧭 follow-up topics, time ladder, Ask Claude for every message (wq.topics*)
require_once __DIR__ . '/wq_learn.php';   // 🧠 lost chats saved for the guidebook, the nightly study pass from the engine, learning status
require_once __DIR__ . '/wq_speed.php';   // ⚡ timing of the WhatsApp calls, server health, live switch (wq.speed, wa.g_wait)
require_once __DIR__ . '/wq_tags.php';   // 🏷 One tag system: registry, automatic tags with why / until, patterns of staff-made tags, Claude's own new tags (wq.tags_*)
require_once __DIR__ . '/wq_pace.php';   // ⚡ Reply pace of every salesperson: per-message pace, 7-day comparison, after-taking-a-query pace, fast reply vs order closing (wq.pace) - BEFORE wa_seg.php
require_once __DIR__ . '/tk_goal.php';   // 🎯 ticket-size goal: wq.tk_cfg (admin) · wq.tk_me (the salesperson's own chip)
require_once __DIR__ . '/wq_auto.php';   // 🏪 Auto assign (Sales → Team performance): queries go by themselves to punched-in salespeople by the owner's rules (wq.aa_get / wq.aa_set) - rules in wq_auto_rules.php
require_once __DIR__ . '/wq_manager.php';   // 🧭 Team manager (Autobot): Claude decides who sees new orange / red chats first, from every number together (wq.mgr_*)
require_once __DIR__ . '/team_board.php';   // 👥 Team board: one row per salesperson with everything in one place (team.board)
require_once __DIR__ . '/wch.php';        // Chain + perfume cart, GST bill, catalog sync (wch.*) - BEFORE wa_seg.php
require_once __DIR__ . '/wa_planner.php';   // 🗓 Campaign Planner: files + messages planned the day before, started by themselves one after another (wa.pl_*)
require_once __DIR__ . '/wa_plan.php';   // 🎯 Daily budget planner (wa.plan_get) - needs wa_bill.php and wa_camp.php
require_once __DIR__ . '/wa_drip.php';   // 🔁 7-Day Drip: a pre-made message per day for new queries / campaign repliers (wa.drip_*) - BEFORE wa_seg.php
require_once __DIR__ . '/wa_line.php';   // 🧵 Lineup: the 7-day follow-up by topic (replaces the 7-Day Drip when started; wa.line_*) - AFTER wa_drip.php (uses wd_send), BEFORE wa_seg.php
require_once __DIR__ . '/wa_after.php';   // 🛍 After-Order plan: delivered customers get a 365-day ladder (care, soft offers, reorder); runs from wa.cron_send
require_once __DIR__ . '/wso.php';        // 🛒 Website order from a chat: the website's Create order + payment link, sent in the chat (wso.*) - BEFORE wa_seg.php
if (is_file(__DIR__ . '/wa_simple.php')) require_once __DIR__ . '/wa_simple.php';   // 🤖 Simple orders pilot: the bot sends the checkout link itself in simple chats (wa.simple_*) - AFTER wso.php
require_once __DIR__ . '/wmo.php';        // 🧾 Manual order from a chat: QR / UPI payment first, customer address link, the order lands in Orders + Dispatch (wmo.*) - BEFORE wa_seg.php
if (is_file(__DIR__ . '/wa_occasion.php')) require_once __DIR__ . '/wa_occasion.php';   // 📅 the occasion calendar (functions only; used by Needed photos, the Cold funnel, After-Order, the order pack and the offer)
if (is_file(__DIR__ . '/wa_needphoto.php')) require_once __DIR__ . '/wa_needphoto.php';   // 📷 Needed photos on top of the Campaigns page (wa.need_photos, wa.need_photo_add) - BEFORE wa_seg.php
if (is_file(__DIR__ . '/wa_board.php')) require_once __DIR__ . '/wa_board.php';   // 📊 the daily scoreboard (wa.board; step 1 of the 10-day plan, owner 28 Nov): only counts
if (is_file(__DIR__ . '/wa_ordersrc.php')) require_once __DIR__ . '/wa_ordersrc.php';   // 🧭 where the orders came from: trigger, module, campaign, message per order (wa.order_source) - BEFORE wa_seg.php
if (is_file(__DIR__ . '/wa_clrrep.php')) require_once __DIR__ . '/wa_clrrep.php';   // 🚨 stock clearance report, hour by hour and per salesperson (wa.clr_report)
if (is_file(__DIR__ . '/wa_round.php')) require_once __DIR__ . '/wa_round.php';   // 🔄 7-Day Round: all customers in parts x 7 days, the owner's own campaign on each part (wa.r7_*) - BEFORE wa_seg.php
require_once __DIR__ . '/wa_seg.php';      // customer journey, stage / value filters, Claude context pack, decisions (wa.seg_*, wa.dec_*) — MUST stay the LAST require: its router runs at include time

// ---------------------------------------------------------------------------------------------------------------- router
$__wm = (string)($action ?? ($_GET['action'] ?? ''));
if (in_array($__wm, ['wa.numbers', 'wa.num_profile', 'wa.num_profile_save', 'wa.num_photo', 'wa.num_set', 'wa.team', 'wa.team_save', 'wa.callnow', 'wa.callnow_done', 'wa.suggest', 'wa.contacts', 'wa.contact_import', 'wa.contact_fix', 'wa.cron', 'wa.cron_send', 'wa.bot_run', 'wa.bot_tick', 'wa.alloc_why', 'wa.alloc_run'], true)) {
    $isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    if ($__wm === 'wa.bot_tick') {   // 🤖 ONE short bot tick (cron_bot.php fires five a second): returns at once when all five slots are busy
        ignore_user_abort(true); @set_time_limit(((string)($_GET['role'] ?? '') === 'fuw') ? 75 : 40);
        if (!wa_tables($pdo) || !wa_more_tables($pdo)) json_response(['error' => 'storage'], 500);
        $key = (string)setting_get($pdo, 'wa_cron_key', ''); if ($key === '' || !hash_equals($key, (string)($_GET['key'] ?? ''))) json_response(['error' => 'Wrong key.'], 403);
        try { $pdo->exec('SET SESSION innodb_lock_wait_timeout = 5'); } catch (Throwable $e) { }
        $r = ['ok' => true]; try { if (function_exists('wag_bot_tick')) $r['bot'] = wag_bot_tick($pdo, 6, (string)($_GET['role'] ?? '')); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'bot tick: ' . $e->getMessage()); }
        json_response($r);
    }
    if ($__wm === 'wa.bot_run') {   // 🤖 a fast bot worker (3-8 s answers): ~55 s, under its own slot lock; the sending job starts three of them every minute
        ignore_user_abort(true); @set_time_limit(90);
        if (!wa_tables($pdo) || !wa_more_tables($pdo)) json_response(['error' => 'storage'], 500);
        $key = (string)setting_get($pdo, 'wa_cron_key', ''); if ($key === '' || !hash_equals($key, (string)($_GET['key'] ?? ''))) json_response(['error' => 'Wrong key.'], 403);
        try { $pdo->exec('SET SESSION innodb_lock_wait_timeout = 5'); } catch (Throwable $e) { }
        $r = ['ok' => true]; try { if (function_exists('wag_bot_run')) $r['bot'] = wag_bot_run($pdo); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'bot worker: ' . $e->getMessage()); }
        json_response($r);
    }
    if ($__wm === 'wa.cron_send') {   // ⚡ the SENDING job: only campaigns + recovery, under their own locks, so it runs every minute and never waits behind the heavy engine (wa.cron)
        ignore_user_abort(true); @set_time_limit(100);
        if (!wa_tables($pdo) || !wa_more_tables($pdo)) json_response(['error' => 'storage'], 500);
        $key = (string)setting_get($pdo, 'wa_cron_key', ''); if ($key === '' || !hash_equals($key, (string)($_GET['key'] ?? ''))) json_response(['error' => 'Wrong key.'], 403);
        try { $pdo->exec('SET SESSION innodb_lock_wait_timeout = 5'); } catch (Throwable $e) { }
        $r = ['ok' => true];
        try { wa_cx_tag_expire($pdo); } catch (Throwable $e) { }   /* 🎫 owner 4 Dec 2026: complaint marks go after 15 days (once an hour, under its own lock) */
        $__cli = !empty($_GET['cli']) && PHP_SAPI === 'cli';   // cron_line.php (command line): ONLY the Lineup round - no bot workers, campaigns or recovery (they would take web-server workers from the bot)
        try { if (!$__cli && function_exists('wag_bot_spawn') && function_exists('wa_lock') && wa_lock($pdo, 'wagspawn', 15)) $r['bot_workers'] = wag_bot_spawn($pdo, 5); } catch (Throwable $e) { }   // 🤖 fast bot workers: answers within seconds, whoever calls first
        if ($__cli && !empty($_GET['aft'])) { $r['after'] = function_exists('wa_aft_tick') ? wa_aft_tick($pdo, 40) : 'no module'; $r['aft_dbg'] = setting_get($pdo, 'wa_aft_dbg', '-'); json_response($r); }   // diag: one After-Order tick by hand (php cron_line.php test aft)
        if ($__cli && function_exists('wl_tick')) {   // a command-line copy works until ~50 s: an empty shard ends at once, so it takes the next one (shards are tried from a random start)
            $__t0 = microtime(true); $__tot = ['sent' => 0, 'rounds' => 0];
            try { for ($__k = 0; $__k < 10 && microtime(true) - $__t0 < 45; $__k++) { $__o = wl_tick($pdo, ['sendonly' => 1]); $__tot['rounds']++; $__tot['sent'] += (int)($__o['sent'] ?? 0); if (!empty($__o['why'])) $__tot['why'] = mb_substr((string)$__o['why'], 0, 160); if (isset($__o['cfg']) && empty($__o['sent']) && empty($__o['waiting']) && empty($__o['skipped']) && empty($__o['failed'])) { usleep(200000); } } } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'cli lineup: ' . $e->getMessage()); }
            $r['lineup'] = $__tot; try { setting_set($pdo, 'wa_cli_at', date('Y-m-d H:i:s')); } catch (Throwable $e) { } json_response($r);
        }
        try { $r['lineup'] = function_exists('wl_tick') ? wl_tick($pdo, ['sendonly' => 1]) : null; } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'send job lineup: ' . $e->getMessage()); }   // 🧵 the Lineup's sending round first: it works a shard of the due customers of its own (several callers at once = faster)
        if ($__cli) { try { setting_set($pdo, 'wa_cli_at', date('Y-m-d H:i:s')); } catch (Throwable $e) { } json_response($r); }
        try { $r['after'] = function_exists('wa_aft_tick') ? wa_aft_tick($pdo, 35) : null; } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'after-order: ' . $e->getMessage()); }   // 🛍 the After-Order plan
        try { $r['campaigns'] = wa_camp_tick($pdo); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'send job campaigns: ' . $e->getMessage()); $r['campaigns'] = 'error'; }
        try { $r['recover'] = wa_rec_tick($pdo); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'send job recovery: ' . $e->getMessage()); }
        try { setting_set($pdo, 'wa_send_at', date('Y-m-d H:i:s')); } catch (Throwable $e) { }
        json_response($r);
    }
    if ($__wm === 'wa.cron') {   // Hostinger cron: no login, a secret key instead
        ignore_user_abort(true); @set_time_limit(280);   // the caller may hang up (the heartbeat does): the run still finishes
        if (!wa_tables($pdo) || !wa_more_tables($pdo)) json_response(['error' => 'storage'], 500);
        $key = (string)setting_get($pdo, 'wa_cron_key', ''); if ($key === '' || !hash_equals($key, (string)($_GET['key'] ?? ''))) json_response(['error' => 'Wrong key.'], 403);
        // speed indexes, added ONCE by the cron (never inside someone's page request): template counts, the call-now scan, per-customer
        // "since" counts and campaign look-ups by phone. Online (no table lock where the database allows it); an index that exists is skipped.
        if ((string)setting_get($pdo, 'wa_idx_v1', '') !== '1') {
            setting_set($pdo, 'wa_idx_v1', '1'); @set_time_limit(600); ignore_user_abort(true);   // marked first: a slow index build is never started twice by the next minute's cron
            foreach (["ALTER TABLE wa_messages ADD INDEX k_dir_type_ts (dir, mtype, ts, phone)", "ALTER TABLE wa_contacts ADD INDEX k_callnow (callnow, assigned_emp)",
                      "ALTER TABLE wa_messages ADD INDEX k_pdt (phone, dir, ts)", "ALTER TABLE wa_camp_items ADD INDEX k_phone (phone)"] as $ix) {
                try { $pdo->exec($ix . ", ALGORITHM=INPLACE, LOCK=NONE"); } catch (Throwable $e) { if (stripos($e->getMessage(), 'Duplicate key name') === false) { try { $pdo->exec($ix); } catch (Throwable $e2) { } } }
            }
        }
        // ⚡ speed indexes, round 2 (23 Nov, Server load: the database was 30% of the server). Same answers, found faster; added ONCE, online:
        //    wa_tpl_waba (waba_id, meta_id)      — "how many templates has this WhatsApp account" read the whole table (its key starts with tpl_id)
        //    wa_messages (dir, who, ts, phone)   — "chats where the BOT spoke last" (the follow-up scan) read every outgoing message of the period to find the bot's
        if ((string)setting_get($pdo, 'wa_idx_v2', '') !== '1') {
            setting_set($pdo, 'wa_idx_v2', '1'); @set_time_limit(900); ignore_user_abort(true);
            foreach (["ALTER TABLE wa_tpl_waba ADD INDEX k_waba (waba_id, meta_id)", "ALTER TABLE wa_messages ADD INDEX k_dir_who_ts (dir, who, ts, phone)"] as $ix) {
                try { $pdo->exec($ix . ", ALGORITHM=INPLACE, LOCK=NONE"); } catch (Throwable $e) { if (stripos($e->getMessage(), 'Duplicate key name') === false) { try { $pdo->exec($ix); } catch (Throwable $e2) { try { wa_log($pdo, 'engine', false, 'index v2: ' . $e2->getMessage()); } catch (Throwable $e3) { } } } }
            }
        }
        // ⚡ speed indexes, round 3 (23 Nov, from the 25 queries of Server load). Same answers, found faster; added ONCE, online:
        //    wa_contacts (assigned_emp, status)            — "how many open chats has this person" and the per-person list check
        //    wa_line_plan (wamid)                          — Lineup: plans found by their WhatsApp message id (read every plan of a status before)
        //    wa_line_plan (status, step, topic, phone)     — Lineup counts by step / topic
        //    wa_line_plan (status, due_at, phone)          — Lineup counts by day
        //    wa_messages (number_id, ts, dir)              — messages in / out of ONE WhatsApp number since a time (runs of 8 s were seen)
        if ((string)setting_get($pdo, 'wa_idx_v3', '') !== '1') {
            setting_set($pdo, 'wa_idx_v3', '1'); @set_time_limit(1200); ignore_user_abort(true);
            foreach (["ALTER TABLE wa_contacts ADD INDEX k_emp_status (assigned_emp, status)", "ALTER TABLE wa_line_plan ADD INDEX k_wamid (wamid)", "ALTER TABLE wa_line_plan ADD INDEX k_st_step (status, step, topic, phone)",
                      "ALTER TABLE wa_line_plan ADD INDEX k_st_due_ph (status, due_at, phone)", "ALTER TABLE wa_messages ADD INDEX k_num_ts (number_id, ts, dir)"] as $ix) {
                try { $pdo->exec($ix . ", ALGORITHM=INPLACE, LOCK=NONE"); } catch (Throwable $e) { if (stripos($e->getMessage(), 'Duplicate key name') === false) { try { $pdo->exec($ix); } catch (Throwable $e2) { try { wa_log($pdo, 'engine', false, 'index v3: ' . $e2->getMessage()); } catch (Throwable $e3) { } } } }
            }
        }
        // ⚡ one cron at a time: a slow run (Meta, Shopify) is never joined by the next minute's run — they used to pile up and slow every page
        try { if (!(int)$pdo->query("SELECT GET_LOCK('hrms_wa_cron', 0)")->fetchColumn()) {
            // 🛟 watchdog: a run that has not finished for 15+ minutes is stuck (a hung call to Meta / AI never ends by itself and blocked every later run) — its database connection is closed, the lock is free for the next minute
            $st0 = (int)setting_get($pdo, 'wa_cron_start', '0'); $fin = (int)strtotime((string)setting_get($pdo, 'wa_cron_at', ''));
            if ($st0 > 0 && $st0 > $fin && time() - $st0 > 900) { try { $cid = (int)$pdo->query("SELECT IS_USED_LOCK('hrms_wa_cron')")->fetchColumn(); if ($cid > 0) { $pdo->exec('KILL ' . $cid); wa_log($pdo, 'engine', false, 'A cron run was stuck for ' . (int)((time() - $st0) / 60) . ' minutes — it was stopped.'); setting_set($pdo, 'wa_cron_start', '0'); } } catch (Throwable $e) { } }
            json_response(['ok' => true, 'skipped' => 'the previous cron run is still working']); } } catch (Throwable $e) { }
        setting_set($pdo, 'wa_cron_start', (string)time());
        // 🔓 the engine's own database session only: reading rows (the customer summary's INSERT … SELECT) must not lock them against the tag writes (READ COMMITTED), and a blocked write gives up after 5 s
        // instead of waiting 50 s each (hundreds of tag writes waiting 50 s each is why a run never finished). Skipped when the binary log is statement based (it needs the default locking).
        try { $__bf = strtoupper((string)$pdo->query('SELECT @@GLOBAL.binlog_format')->fetchColumn()); if ($__bf !== 'STATEMENT') $pdo->exec("SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED"); } catch (Throwable $e) { }
        try { $pdo->exec('SET SESSION innodb_lock_wait_timeout = 5'); } catch (Throwable $e) { }
        if ((string)setting_get($pdo, 'wa_idx_v3', '') !== '1') {   // ⚡ every index the chat screens need — also the first set, which was skipped when the cron ran before it (both used the flag wa_idx_v1)
            setting_set($pdo, 'wa_idx_v3', '1'); @set_time_limit(900); ignore_user_abort(true);
            foreach ([['wa_contacts', 'k_status_in', '(status, last_in_at)'], ['wa_contacts', 'k_emp_status_in', '(assigned_emp, status, last_in_at)'], ['wa_contacts', 'k_source', '(source)'],
                      ['wa_contacts', 'k_out', '(last_out_at)'], ['wa_contacts', 'k_assigned_at', '(assigned_at)'], ['wa_messages', 'k_ts', '(ts)'], ['wa_messages', 'k_phone_dir', '(phone, dir, id)'],
                      ['wa_messages', 'k_media', '(media_id)'], ['wa_outcomes', 'k_code', '(code, at)'], ['wa_assign_log', 'k_at', '(at)'], ['wa_assign_log', 'k_to_at', '(to_emp, at)'], ['shop_orders', 'k_phone', '(phone)']] as [$t, $n, $c]) {
                try { $q = $pdo->query("SHOW INDEX FROM $t WHERE Key_name = '$n'"); if ($q && $q->fetch()) continue; } catch (Throwable $e) { continue; }   // no such table on this install
                try { $pdo->exec("ALTER TABLE $t ADD INDEX $n $c, ALGORITHM=INPLACE, LOCK=NONE"); } catch (Throwable $e) { try { $pdo->exec("ALTER TABLE $t ADD INDEX $n $c"); } catch (Throwable $e2) { } }
            }
        }
        // ⏱ every run has a time budget (110 s of the 180 s it is allowed): campaign sending and recovery go FIRST, then the heavy jobs take turns (a different one starts each run),
        // and a job that no longer fits in the budget waits for the next run. Before this a run that took over 180 s was cut off every time, so it never finished and the same first steps repeated forever.
        $__t0 = microtime(true); $__BUD = 110; $__st = [];
        $__T = function (string $k, callable $f) use (&$__st, $pdo, $__t0, $__BUD) {
            if (microtime(true) - $__t0 > $__BUD) { $__st[$k] = 'skipped'; return null; }
            $t0 = microtime(true); try { setting_set($pdo, 'wa_cron_step', $k . ' @ ' . date('H:i:s')); } catch (Throwable $e) { }
            try { return $f(); } finally { $__st[$k] = round(microtime(true) - $t0, 1); }
        };
        $GLOBALS['__wa_dl'] = $__t0 + $__BUD;   // the soft deadline for the non-essential jobs inside the tick
        $r = [];
        try { $r['drip'] = $__T('drip', fn() => function_exists('wd_tick') ? wd_tick($pdo) : null); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'drip: ' . $e->getMessage()); }
        // 🔄 7-Day Round page, two things a person is waiting for: a timed start that is due (wa_r7_plan_next) and a count a person asked for ("Count again", a file of new customers inserted).
        //    They go right after the drip, BEFORE lineup and campaign sending. Where they were (after the sending steps, inside the time budget) they were skipped whenever sending used the budget up:
        //    on 3 Dec 2026 16:29 lineup took 49 s and campaigns 176 s, every later step was skipped — a campaign timed for 10:00 would not have started. Nothing runs here on a normal minute (two settings are read).
        try { $__pn = (int)setting_get($pdo, 'wa_r7_plan_next', '0'); if (((string)setting_get($pdo, 'wa_r7_count_ask', '') === '1' || ($__pn > 0 && $__pn <= time())) && function_exists('wr7_tick')) { $__v = $__T('round7_asked', fn() => wr7_tick($pdo)); if ($__v !== null) $r['round7'] = $__v; } } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'round7: ' . $e->getMessage()); }
        // 🏪 Auto assign BEFORE the sending steps (owner, 4 Dec: "auto transfer was slow"). It sat inside the tick, after Lineup (50 s) and campaign sending (up to 176 s): the tick waited or was
        //    skipped for the run's time budget, and waiting queries were given minutes late (12:47:33 switched on → 12:56:24 given). A pass takes about 1 s; with a backlog at most 25 s.
        try { $__v = $__T('auto_assign', fn() => function_exists('waa_tick') ? waa_tick($pdo, 0, 45, 25) : null); if ($__v !== null) $r['auto_assign'] = $__v; } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'auto assign (first): ' . $e->getMessage()); }
        try { $r['lineup'] = $__T('lineup', fn() => function_exists('wl_tick') ? wl_tick($pdo) : null); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'lineup: ' . $e->getMessage()); }   // 🧵 Lineup (topic follow-up) goes right after the old drip
        // (the old drip note:) 🔁 the 7-Day Drip goes FIRST of all (owner, 20 Nov: it must never be skipped): it used to sit at the end of the tick and was left out whenever the run's time budget was used up
        try { $r['campaigns'] = $__T('campaigns', fn() => wa_camp_tick($pdo)); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'campaigns: ' . $e->getMessage()); $r['campaigns'] = 'error'; }   // sending goes FIRST: the tick below took the whole budget and campaigns were skipped
        try { if (!function_exists('fb_tick') && is_file(__DIR__ . '/feedback.php')) require_once __DIR__ . '/feedback.php'; $r['feedback'] = $__T('feedback', fn() => function_exists('fb_tick') ? fb_tick($pdo) : null); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'feedback: ' . $e->getMessage()); }   // 💬 Feedback page: enrol delivered parcels, send what is due (only when Admin switched it on), read the answers / screenshots
        try { $r['recover'] = $__T('recovery', fn() => wa_rec_tick($pdo)); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'recovery: ' . $e->getMessage()); }   // 🔁 failed messages from another number / an alternative wording, slowly
        try { $r['fbres'] = $__T('fb_resolve', fn() => function_exists('wag_fb_resolve') ? wag_fb_resolve($pdo) : null); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'feedback resolve: ' . $e->getMessage()); }   // 🌟 an opinion / a no to our message: one offer, then resolved after a minute — its own step every run (inside the tick it was skipped whenever the tick ran late)
        try { $r['tick'] = $__T('tick', fn() => wa_tick($pdo, true)); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'tick: ' . $e->getMessage()); $r['tick'] = 'error'; }
        $__heavy = [
            ['cust_refresh', fn() => wa_cust_refresh($pdo, 600)],   // customer summary + tag index (every 10 minutes)
            ['followups', function () use ($pdo) { return wa_lock($pdo, 'fu', 240) ? wa_fu_scan($pdo) : null; }],
            ['fu_engine', fn() => fu_engine($pdo)],   // the new follow-up plans (does nothing while the mode is Off)
            ['housekeeping', fn() => fu_housekeeping($pdo)],
            ['wq_tick', fn() => function_exists('wq_tick') ? wq_tick($pdo) : null],   // WhatsApp Sales: backfill, summaries, orders, no-answer flow, daily summary, questions
            ['wch_tick', fn() => function_exists('wch_tick') ? wch_tick($pdo) : null],   // chain cart: reminders, catalog refresh, payment polling, bills
            ['seg_tick', fn() => function_exists('wa_seg_tick') ? wa_seg_tick($pdo, ['inline' => true]) : null],
            ['cx_alert', fn() => function_exists('cx_alert_tick') ? cx_alert_tick($pdo) : null],   // 🚨 delivery alerts (every 5 minutes at most)
            ['cx_fu', fn() => function_exists('cx_fu_tick') ? cx_fu_tick($pdo) : null],
            ['cx_roi', fn() => function_exists('cx_roi_tick') ? cx_roi_tick($pdo) : null],   // 📋 the 30-day study behind the daily plan (once a day, quiet hours)   // 🔁 no-reply follow-ups of campaigns (10:00–20:00, small batches)
            ['cust_funnel', fn() => function_exists('cfun_tick') ? cfun_tick($pdo) : null],   // 📊 customer funnel numbers (at most once an hour, 25 s budget)
            ['cust_segs', fn() => function_exists('wcs_tick') ? wcs_tick($pdo) : null],   // live segments take in new matches (hourly)
            ['round7', fn() => function_exists('wr7_tick') ? wr7_tick($pdo) : null],   // 🔄 7-Day Round: ONLY its daily count (about 7 s, once a day); it sends and makes nothing by itself
        ];
        $__rot = 0; try { $__rot = (int)setting_get($pdo, 'wa_cron_rot', '0'); setting_set($pdo, 'wa_cron_rot', (string)($__rot + 1)); } catch (Throwable $e) { }
        for ($__i = 0; $__i < count($__heavy); $__i++) {
            [$__k, $__f] = $__heavy[($__rot + $__i) % count($__heavy)];
            try { $__v = $__T($__k, $__f); if ($__v !== null) $r[$__k] = $__v; } catch (Throwable $e) { wa_log($pdo, 'engine', false, $__k . ': ' . $e->getMessage()); $r[$__k] = 'error'; }
        }
        try { setting_set($pdo, 'wa_cron_steps', json_encode(['at' => date('Y-m-d H:i:s'), 's' => $__st])); } catch (Throwable $e) { }
        setting_set($pdo, 'wa_cron_at', date('Y-m-d H:i:s')); json_response(['ok' => true] + $r);
    }
    $auth = require_auth();
    if (!wa_tables($pdo) || !wa_more_tables($pdo)) json_response(['error' => 'WhatsApp storage is not available — check database permissions.'], 500);
    $me = (int)($auth['employee_id'] ?? 0);
    switch ($__wm) {
        case 'wa.alloc_why':   // 🤖 Allocation page: why the robot left each pending order for a person
        case 'wa.alloc_run': { // 🤖 Allocation page button: run the auto-allocation now (same people who may allocate orders)
            require_role(['Admin', 'HR'], $auth);
            $ran = null;
            if ($__wm === 'wa.alloc_run') { if (!$isPost) json_response(['error' => 'Method not allowed.'], 405); 
                // first bring today's + yesterday's Shopify orders into the order copy, so a brand-new order is never "not checked yet"
                if (function_exists('orders_sync_range') && function_exists('biz_today')) { $e0 = []; try { $bt = biz_today($pdo); orders_sync_range($pdo, date('Y-m-d', strtotime($bt . ' -1 day')), $bt, 8, $e0); } catch (Throwable $e) { } }
                setting_set($pdo, 'wa_alloc_at', '0'); $ran = wa_auto_alloc($pdo); }
            $out = []; try { foreach ($pdo->query("SELECT source, order_id, why, at FROM wa_auto_alloc_why WHERE at >= '" . date('Y-m-d H:i:s', time() - 14 * 86400) . "'")->fetchAll() as $r) $out[$r['source'] . '|' . $r['order_id']] = ['why' => (string)$r['why'], 'at' => (string)$r['at']]; } catch (Throwable $e) { }
            json_response(['ok' => true, 'allocated' => $ran, 'checked' => $ran === null ? null : (int)setting_get($pdo, 'wa_alloc_seen', '0'), 'reasons' => $out, 'last_run' => (int)setting_get($pdo, 'wa_alloc_at', '0'), 'cron_at' => (string)setting_get($pdo, 'wa_cron_at', '')]);
        }
        case 'wa.callnow': {
            $cronOk = (string)setting_get($pdo, 'wa_cron_at', '') >= date('Y-m-d H:i:s', time() - 150);   // the minute cron is running: pages never run the engine
            // ⚡ the stand-in engine run (only when the cron's last FINISHED run is older than 150 s) starts only when no engine run holds the cron's own lock — the same rule wa.g_inbox has.
            //    Before: on a slow server the cron's run took longer than 150 s, so every open phone started ANOTHER full engine run next to it (27-77 s each, 30 Nov) and made the server slower still.
            $__standIn = function () use ($pdo) { try { if ((int)$pdo->query("SELECT GET_LOCK('hrms_wa_cron', 0)")->fetchColumn()) wa_tick($pdo); } catch (Throwable $e) { } };
            if ($me <= 0) { wa_reply_early(['items' => []]); if (!$cronOk) $__standIn(); exit; }
            $st = $pdo->prepare("SELECT phone, name, summary, callnow, callnow_at FROM wa_contacts WHERE assigned_emp = ? AND callnow IN (1, 2) AND status = 'open' ORDER BY callnow_at"); $st->execute([$me]);
            $items = array_map(fn($r) => ['phone' => $r['phone'], 'name' => $r['name'], 'summary' => $r['summary'], 'tel' => '+91' . $r['phone'], 'since_sec' => max(0, time() - strtotime((string)$r['callnow_at'])), 'escalated' => (int)$r['callnow'] === 2], $st->fetchAll());
            try {   // reminders that are due ("Remind me in 1 h")
                $rq = $pdo->prepare("SELECT phone, name, summary, remind_at FROM wa_contacts WHERE assigned_emp = ? AND remind_at IS NOT NULL AND remind_at <= ? ORDER BY remind_at LIMIT 5"); $rq->execute([$me, date('Y-m-d H:i:s')]);
                foreach ($rq->fetchAll() as $r) $items[] = ['phone' => $r['phone'], 'name' => $r['name'], 'summary' => $r['summary'], 'tel' => '+91' . $r['phone'], 'since_sec' => max(0, time() - (int)strtotime((string)$r['remind_at'])), 'escalated' => false, 'remind' => true];
            } catch (Throwable $e) { }
            wa_reply_early(['items' => $items, 'escalate_min' => wa_team_cfg($pdo)['escalate_min']]);
            if (function_exists('cfun_fast')) { try { cfun_fast($pdo, 1500, 5, 25); } catch (Throwable $e) { } }   // ⚡ the funnel follows delivered messages / replies within seconds while people are online
            if (function_exists('waa_catchup')) waa_catchup($pdo);   // 🏪 Auto assign: a query nobody could take yet is given within seconds (answered first; at most one pass every 8 s)
            if (!$cronOk) $__standIn();   // only when the cron is NOT running (a backup) — and AFTER the answer, so the page never waits for it
            exit;
        }
        case 'wa.suggest': {
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $in = json_input(); $key = wa_key($in['phone'] ?? ''); $c = $key !== '' ? wa_contact($pdo, $key) : null; if (!$c) json_response(['error' => 'Chat not found.'], 404);
            if (!wa_can_chat($pdo, $auth, $c)) json_response(['error' => 'This chat is assigned to someone else.'], 403);
            if ((int)$c['optout'] === 1) json_response(['error' => 'This customer opted out.'], 422);
            if (function_exists('wa_sugg_ms_add')) { $__sg0 = microtime(true); register_shutdown_function(function () use ($pdo, $__sg0) { wa_sugg_ms_add($pdo, (int)round((microtime(true) - $__sg0) * 1000)); }); }   // ⏱ the PC chat's "write a reply": how long it took (the guided answer exits inside, so it is noted at the end of the request)
            if (function_exists('wa_suggest_guided')) { wa_learn_tables($pdo); $f0 = ai_feat('wa_sugg'); try { wa_suggest_guided($pdo, $c, $key, $in); } finally { ai_feat($f0); } }   // answers and exits when an approved guidebook exists; otherwise the generic suggestion below
            if (!function_exists('convo_ai')) json_response(['error' => 'The AI is not available.'], 502);
            $st = $pdo->prepare("SELECT dir, body, ts, who FROM wa_messages WHERE phone = ? AND dir != 'sys' ORDER BY id DESC LIMIT 25"); $st->execute([$key]); $rows = array_reverse($st->fetchAll());
            $txt = ''; foreach ($rows as $r) $txt .= ($r['dir'] === 'in' ? 'CUSTOMER' : 'SHOP') . ': ' . mb_substr((string)$r['body'], 0, 400) . "\n";
            $o = wa_order_map($pdo)[$key] ?? null;
            $facts = 'Orders so far: ' . ($o ? $o['n'] . ' (last on ' . substr($o['last'], 0, 10) . ', total Rs ' . $o['total'] . ')' : 'none') . '. ' . ($c['source'] === 'query' ? 'Came from a Meta ad: ' . $c['ref_text'] . '.' : '');
            $qk = ''; foreach ($pdo->query("SELECT title, body FROM wa_quick ORDER BY sort_order, id LIMIT 20")->fetchAll() as $q) $qk .= '- ' . $q['title'] . ': ' . mb_substr(str_replace("\n", ' ', (string)$q['body']), 0, 300) . "\n";
            $avoid = trim(mb_substr((string)($in['avoid'] ?? ''), 0, 500));
            $sys = "You help a salesperson at a perfume shop (perfumes, attars, shower gel, wax; Surat, India) reply on WhatsApp. Write ONE short reply the salesperson can send now, in the customer's own style — Hinglish (Hindi in English letters) by default, English if the customer writes English, Gujarati if they write Gujarati. Warm, 1–3 short lines, at most one emoji, ask one clear next question. NEVER invent a price, discount, stock, delivery date or link: use only what is in the chat or in the shop's saved quick replies below; if a price is needed and not known, ask which product and size. why = one short plain-English sentence on why this reply. call_now = true only when a phone call would clearly work better (angry customer, big order, long confusing back-and-forth, customer asks to call)."; if (function_exists('tk_hint')) $sys .= tk_hint($pdo);   // 🎯 lift the order towards the ticket goal
            $ctx = "CUSTOMER FACTS: " . $facts . "\n\nTHE SHOP'S SAVED QUICK REPLIES (facts you may use):\n" . ($qk !== '' ? $qk : "(none)\n") . "\nTHE CHAT:\n" . $txt . ($avoid !== '' ? "\nDO NOT repeat this earlier suggestion, write a different one:\n" . $avoid . "\n" : '');
            $sch = ['type' => 'OBJECT', 'properties' => ['suggestion' => ['type' => 'STRING'], 'why' => ['type' => 'STRING'], 'call_now' => ['type' => 'BOOLEAN']], 'required' => ['suggestion', 'why', 'call_now']];
            ignore_user_abort(true);
            // what the owner taught in Learn & Setup (rules / facts from "Teach by talking", limits, lessons) - the same knowledge the main bot uses
            $taughtT = ''; try { require_once __DIR__ . '/wa_hist.php';
                $lastIn = ''; foreach (array_reverse($rows) as $r0) if ($r0['dir'] === 'in') { $lastIn = (string)$r0['body']; break; }
                if (function_exists('teach_facts_prompt')) { $tm = []; foreach ($rows as $r0) $tm[] = ['who' => $r0['dir'] === 'in' ? 'customer' : 'bot', 'text' => (string)$r0['body']]; $taughtT .= trim((string)teach_facts_prompt($pdo, $tm)[0]) . "\n"; }
                if (function_exists('teach_limits_text')) $taughtT .= trim((string)teach_limits_text($pdo)) . "\n";
                if (function_exists('teach_lessons') && function_exists('teach_lessons_text') && $lastIn !== '') $taughtT .= trim((string)teach_lessons_text(teach_lessons($pdo, $lastIn, false))) . "\n";
            } catch (Throwable $e) { }
            if (trim($taughtT) !== '') $ctx = "THE OWNER'S RULES, LIMITS AND LESSONS (always follow these; they win over everything else):\n" . mb_substr(trim($taughtT), 0, 6000) . "\n\n" . $ctx;
            try { [$ok, $v, $why] = convo_ai($sys, [['text' => $ctx]], $sch, false, 1200, 'claude'); } catch (Throwable $e) { json_response(['error' => 'The AI could not read this chat.'], 502); }
            if ($ok && is_array($v) && function_exists('learn_enforce_v')) { try { $ev = learn_enforce_v($pdo, ['reply' => (string)($v['suggestion'] ?? '')] + $v); $v['suggestion'] = (string)($ev['reply'] ?? $v['suggestion']); } catch (Throwable $e) { } }   // the owner's hard limits are checked in code, as for the main bot
            if (!$ok || !is_array($v) || trim((string)($v['suggestion'] ?? '')) === '') json_response(['error' => (string)($why ?: 'The AI could not write a reply.')], 502);
            $sgT = mb_substr(trim((string)$v['suggestion']), 0, 1500); if (function_exists('wa_sugg_save')) wa_sugg_save($pdo, $key, $sgT, 'basic', 0);
            json_response(['ok' => true, 'suggestion' => $sgT, 'why' => mb_substr(trim((string)($v['why'] ?? '')), 0, 300), 'call_now' => !empty($v['call_now']), 'source' => 'basic', 'ver' => 0]);
        }
        case 'wa.callnow_done': {
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $key = wa_key(json_input()['phone'] ?? ''); $c = $key !== '' ? wa_contact($pdo, $key) : null; if (!$c) json_response(['error' => 'Chat not found.'], 404);
            if (!wa_can_chat($pdo, $auth, $c)) json_response(['error' => 'This chat is assigned to someone else.'], 403);
            $pdo->prepare("UPDATE wa_contacts SET callnow = 9 WHERE phone = ?")->execute([$key]); wa_event($pdo, $key, 'Called by ' . (employee_names_by_id($pdo)[$me] ?? 'the salesperson')); json_response(['ok' => true]);
        }
    }
    wa_guard_admin($pdo, $auth);
    switch ($__wm) {
        case 'wa.numbers': {
            $GLOBALS['__wa_lim_cache_ok'] = empty($_GET['live']);   // ⚡ screen only: the heavy 24-hour count is remembered for 30 s (the campaign sender never sets this and counts fresh)
            $health = wa_health_all($pdo, !empty($_GET['live'])); $caps = wa_number_caps($pdo, $health); $names = employee_names_by_id($pdo); $week = date('Y-m-d H:i:s', time() - 7 * 86400);
            $rows = $pdo->query("SELECT * FROM wa_numbers ORDER BY id")->fetchAll(); $by = []; foreach ($rows as $r) $by[(int)$r['id']] = $r; $out = [];
            foreach ($health as $h) {
                $r = $by[(int)$h['id']] ?? null; if (!$r) continue; $id = (int)$r['id'];
                $m = null; $mk = 'wa_num7_' . $id; { try { $hit = json_decode((string)setting_get($pdo, $mk, ''), true); if (is_array($hit) && isset($hit['i']) && ((int)($hit['t'] ?? 0) > time() - 3600 || ((int)($hit['t'] ?? 0) > time() - 86400 && function_exists('hrms_busy') && hrms_busy()))) $m = ['i' => $hit['i'], 'o' => $hit['o']]; /* 🛡 15 min -> 1 h, and on a busy server the last copy up to a day old (1 Dec 23:55: this 7-day count ran over 3 minutes) */ elseif (is_array($hit) && isset($hit['i']) && (int)setting_get($pdo, $mk . '_lk', '0') > time() - 600) $m = ['i' => $hit['i'], 'o' => $hit['o']]; /* another request is already counting: use the last copy */ } catch (Throwable $e) { } }   // ⚡ the 7-day count of a big table: remembered for 2 minutes, one counter at a time (also when the panel refreshes 'live': that refresh is about the number's health, not this 7-day total)
                if ($m === null) { try { setting_set($pdo, $mk . '_lk', (string)time()); } catch (Throwable $e) { } $q = $pdo->prepare("SELECT SUM(CASE WHEN dir = 'in' THEN 1 ELSE 0 END) AS i, SUM(CASE WHEN dir = 'out' THEN 1 ELSE 0 END) AS o FROM wa_messages WHERE number_id = ? AND ts >= ?"); $q->execute([$id, $week]); $m = $q->fetch(); try { setting_set($pdo, $mk, json_encode(['t' => time(), 'i' => (int)$m['i'], 'o' => (int)$m['o']])); } catch (Throwable $e) { } }
                $hid = array_values(array_filter(array_map('intval', explode(',', (string)$r['handlers'])))); $c = $caps[$id] ?? ['cap' => 0, 'used' => 0, 'left' => 0, 'why' => '', 'age' => 0];
                $out[] = ['id' => $id, 'label' => $h['label'], 'raw_label' => (string)$r['label'], 'display' => $h['display'] ?: (string)$r['display'], 'phone_id' => (string)$r['phone_id'], 'waba_id' => wa_waba_of($r), 'verified_name' => $h['verified_name'], 'name_status' => $h['name_status'],
                    'quality' => $h['quality'], 'status' => $h['status'], 'subscribed' => $h['subscribed'], 'error' => $h['error'], 'tier' => $h['tier'], 'tier_api' => $h['tier_api'] ?? null, 'tier_mgr' => $h['tier_mgr'] ?? null, 'level' => $h['level'] ?? 'ok', 'checked_at' => $h['at'] ?? '', 'stale' => !empty($h['stale']),
                    'camp_ok' => (int)$r['camp_ok'] === 1, 'retired' => !empty($r['retired']), 'camp_tag' => (int)($r['camp_tag'] ?? 0) === 1, 'tier_manual' => (int)($r['tier_manual'] ?? 0), 'portfolio' => (string)($r['portfolio'] ?? ''), 'portfolio_auto' => (string)(($r['biz_name'] ?? '') !== '' ? $r['biz_name'] : ($r['waba_name'] ?? '')), 'hold' => (int)($r['hold'] ?? 0) === 1, 'handlers' => $hid, 'handler_names' => array_values(array_filter(array_map(fn($x) => $names[$x] ?? '', $hid))), 'in_7d' => (int)$m['i'], 'out_7d' => (int)$m['o'], 'cap' => $c, 'is_main' => (string)$r['phone_id'] === wa_cfg_val('WA_PHONE_ID')];
            }
            json_response(['numbers' => $out, 'portfolio' => $caps['_port'] ?? null, 'people' => array_map(fn($p) => ['emp_id' => $p['emp_id'], 'name' => $p['name']], wa_people($pdo))]);
        }
        case 'wa.num_profile': {
            $n = wa_number_row($pdo, (int)($_GET['id'] ?? 0)); if (!$n) json_response(['error' => 'Number not found.'], 404);
            [$ok, $p] = wa_profile_get($n); if (!$ok) json_response(['error' => $p], 502);
            json_response(['profile' => $p, 'verticals' => wa_verticals()]);
        }
        case 'wa.num_profile_save': {
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $in = json_input(); $n = wa_number_row($pdo, (int)($in['id'] ?? 0)); if (!$n) json_response(['error' => 'Number not found.'], 404);
            [$p, $err] = wa_profile_clean($in); if ($err !== '') json_response(['error' => $err], 422);
            [$c, $d] = wa_api('POST', '/' . $n['phone_id'] . '/whatsapp_business_profile', ['messaging_product' => 'whatsapp'] + $p);
            if ($c < 200 || $c >= 300) { $e = wa_err($d); wa_log($pdo, 'profile', false, $n['phone_id'] . ' · ' . $e); json_response(['error' => $e], 502); }
            wa_log($pdo, 'profile', true, 'Profile of ' . ($n['label'] ?: $n['phone_id']) . ' saved at Meta.'); json_response(['ok' => true]);
        }
        case 'wa.num_photo': {
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $n = wa_number_row($pdo, (int)($_POST['id'] ?? 0)); if (!$n) json_response(['error' => 'Number not found.'], 404);
            $f = $_FILES['file'] ?? null; if (!$f || (int)($f['error'] ?? 0) !== UPLOAD_ERR_OK || !wa_is_upload((string)$f['tmp_name'])) json_response(['error' => 'Pick a photo first (JPG or PNG).'], 422);
            $tmp = (string)$f['tmp_name']; $det = ''; if (function_exists('finfo_open')) { $fi = finfo_open(FILEINFO_MIME_TYPE); if ($fi) { $det = (string)finfo_file($fi, $tmp); finfo_close($fi); } }
            if (!in_array($det, ['image/jpeg', 'image/png'], true)) json_response(['error' => 'The profile photo must be a JPG or PNG.'], 422);
            if (filesize($tmp) > 5 * 1048576) json_response(['error' => 'The photo is over 5 MB.'], 422);
            $is = @getimagesize($tmp); if ($is && ($is[0] < 192 || $is[1] < 192)) json_response(['error' => 'The photo is too small. Use at least 192 × 192 pixels (640 × 640 is best).'], 422);
            ignore_user_abort(true); [$ok, $e] = wa_profile_photo($pdo, $n, $tmp, $det);
            if (!$ok) { wa_log($pdo, 'profile', false, $n['phone_id'] . ' · photo · ' . $e); json_response(['error' => $e], 502); }
            wa_log($pdo, 'profile', true, 'Profile photo of ' . ($n['label'] ?: $n['phone_id']) . ' changed.'); json_response(['ok' => true]);
        }
        case 'wa.num_set': {
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $in = json_input(); $id = (int)($in['id'] ?? 0); $n = wa_number_row($pdo, $id); if (!$n) json_response(['error' => 'Number not found.'], 404);
            $label = array_key_exists('label', $in) ? trim(mb_substr((string)$in['label'], 0, 60)) : (string)$n['label']; if ($label === '') json_response(['error' => 'Give the number a name.'], 422);
            $camp = array_key_exists('camp_ok', $in) ? (empty($in['camp_ok']) ? 0 : 1) : (int)$n['camp_ok'];
            $ctag = array_key_exists('camp_tag', $in) ? (empty($in['camp_tag']) ? 0 : 1) : (int)($n['camp_tag'] ?? 0);
            $valid = array_column(wa_people($pdo), 'emp_id'); $h = array_key_exists('handlers', $in) ? array_values(array_unique(array_filter(array_map('intval', (array)$in['handlers']), fn($x) => in_array($x, $valid, true)))) : array_values(array_filter(array_map('intval', explode(',', (string)$n['handlers']))));
            $tm = array_key_exists('tier_manual', $in) ? (int)preg_replace('/\D+/', '', (string)$in['tier_manual']) : (int)($n['tier_manual'] ?? 0); if ($tm > 10000000) json_response(['error' => 'The daily limit looks too big. Type a number such as 2000 (0 = not set).'], 422);
            $hold = array_key_exists('hold', $in) ? (empty($in['hold']) ? 0 : 1) : (int)($n['hold'] ?? 0); if ($hold) $camp = 0;   // locked = no campaigns either
            $pf = array_key_exists('portfolio', $in) ? trim(mb_substr((string)$in['portfolio'], 0, 30)) : (string)($n['portfolio'] ?? '');
            $pdo->prepare("UPDATE wa_numbers SET label = ?, camp_ok = ?, handlers = ?, camp_tag = ?, tier_manual = ?, portfolio = ?, `hold` = ? WHERE id = ?")->execute([$label, $camp, implode(',', $h), $ctag, $tm, $pf, $hold, $id]);
            $marked = 0;
            if ($ctag && !(int)($n['camp_tag'] ?? 0)) {   // just switched on: the chats already on this number (the customer's last message came to it) become Campaign too
                $now = date('Y-m-d H:i:s'); $st = $pdo->prepare("SELECT phone FROM wa_contacts WHERE last_number_id = ? AND last_in_at IS NOT NULL"); $st->execute([$id]);
                foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $ph) { wa_camp_mark($pdo, (string)$ph, $now); $marked++; }
                try { wa_camp_requery($pdo, 30); } catch (Throwable $e) { }   // their orders of the last 30 days the robot typed "Query" become Campaign too
            }
            json_response(['ok' => true, 'marked' => $marked]);
        }
        case 'wa.team': {
            $key = (string)setting_get($pdo, 'wa_cron_key', ''); if ($key === '') { $key = bin2hex(random_bytes(12)); setting_set($pdo, 'wa_cron_key', $key); }
            $stats = wa_person_stats($pdo); $people = wa_people($pdo); $names = employee_names_by_id($pdo);
            foreach ($people as &$p) { $s = $stats[$p['emp_id']] ?? null; $p['median'] = $s['median'] ?? null; $p['fast'] = $s['fast'] ?? null; $p['replies'] = $s['replies'] ?? 0; } unset($p);
            $host = $_SERVER['HTTP_HOST'] ?? 'fourpirates.space'; $url = 'https://' . $host . '/empmanagment/api.php?action=wa.cron&key=' . $key;
            $all = []; foreach ($names as $i => $nm) $all[] = ['emp_id' => (int)$i, 'name' => (string)$nm];
            json_response(['cfg' => wa_team_cfg($pdo), 'people' => $people, 'employees' => $all, 'cron' => ['url' => $url, 'command' => 'wget -q -O /dev/null "' . $url . '"', 'last' => (string)setting_get($pdo, 'wa_cron_at', ''), 'tick' => (string)setting_get($pdo, 'wa_tick_at', '')]]);
        }
        case 'wa.team_save': {
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $in = json_input(); $c = wa_team_cfg($pdo);
            foreach (['max_open', 'after_msgs', 'after_min', 'escalate_min'] as $k) if (isset($in[$k])) $c[$k] = (int)$in[$k];
            foreach (['auto_assign', 'callnow', 'ramp'] as $k) if (array_key_exists($k, $in)) $c[$k] = !empty($in[$k]);
            if (isset($in['alert_emps'])) $c['alert_emps'] = array_values(array_filter(array_map('intval', (array)$in['alert_emps'])));
            if (isset($in['community_kw'])) $c['community_kw'] = trim(mb_substr((string)$in['community_kw'], 0, 60));
            foreach (['rate_marketing', 'rate_utility'] as $k) if (isset($in[$k])) $c[$k] = max(0, min(50, round((float)$in[$k], 3)));
            setting_set($pdo, 'wa_team', json_encode($c)); setting_set($pdo, 'wa_pstats', ''); json_response(['ok' => true, 'cfg' => wa_team_cfg($pdo)]);
        }
        case 'wa.contacts': {
            $f = ['st' => (string)($_GET['st'] ?? ''), 'ord' => (string)($_GET['ord'] ?? ''), 'dsl' => (string)($_GET['dsl'] ?? ''), 'ign' => (int)($_GET['ign'] ?? 0), 'src' => (string)($_GET['src'] ?? ''), 'wrote' => (string)($_GET['wrote'] ?? ''), 'gtag' => (string)($_GET['gtag'] ?? '')];
            foreach (['in_from', 'in_to', 'added_from', 'added_to'] as $k0) { $v0 = (string)($_GET[$k0] ?? ''); if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v0)) $f[$k0] = $v0; }
            if (isset($_GET['cf']) && function_exists('wcs_clean')) { $cf = json_decode((string)$_GET['cf'], true); $f = array_merge(array_filter($f, fn($v) => $v !== '' && $v !== 0), wcs_clean(is_array($cf) ? $cf : [])); }   // the Customers screen: date range first, tags any / all / not, ranges
            $off = max(0, (int)($_GET['off'] ?? 0)); $lim = max(1, min(500, (int)($_GET['lim'] ?? 50))); $names = employee_names_by_id($pdo);
            [$pageRows, $total, $allN] = wa_aud_page($pdo, 'contacts', $f, trim((string)($_GET['q'] ?? '')), $off, $lim, (string)($_GET['sort'] ?? ''));
            $nums = []; foreach ($pdo->query("SELECT id, label, display FROM wa_numbers")->fetchAll() as $n) $nums[(int)$n['id']] = $n['label'] !== '' ? $n['label'] : $n['display'];
            $page = array_map(function ($r) use ($names, $nums) { $r['assigned_name'] = $names[$r['assigned_emp']] ?? ''; $r['last_number'] = $nums[$r['last_number_id']] ?? ''; return $r; }, $pageRows);
            // every stored tag of the customers on this page (imported list tags, campaign, query types, people's and Claude's tags) — one query
            $ph = array_values(array_unique(array_map(fn($r) => (string)$r['phone'], $page))); $tg = [];
            if ($ph) { try { $tq = $pdo->prepare("SELECT phone, tag FROM wa_ctags WHERE phone IN (" . implode(',', array_fill(0, count($ph), '?')) . ") ORDER BY tag"); $tq->execute($ph); foreach ($tq->fetchAll() as $t) $tg[(string)$t['phone']][] = (string)$t['tag']; } catch (Throwable $e) { } }
            $fxm = []; if ($ph && function_exists('cfun_tables')) { try { $fq = $pdo->prepare("SELECT phone, score, val, health, grp, last_deliv, last_in, last_out, out_n, deliv_n, fail_n, in_n FROM wa_cfun WHERE phone IN (" . implode(',', array_fill(0, count($ph), '?')) . ")"); $fq->execute($ph); foreach ($fq->fetchAll(PDO::FETCH_ASSOC) as $x) $fxm[(string)$x['phone']] = $x; } catch (Throwable $e) { } }   // 📊 the funnel facts of these customers (one indexed read)
            $lab = (function_exists('wq_tag_labels') ? wq_tag_labels() : []) + (function_exists('wcs_seg_names') ? wcs_seg_names($pdo) : []);
            foreach ($page as &$r) { $r['fx'] = $fxm[(string)$r['phone']] ?? null; $r['tags'] = array_map(fn($t) => ['k' => $t, 't' => $lab[$t] ?? (strpos($t, 'import_') === 0 ? 'Imported ' . substr($t, 7) : str_replace('_', ' ', $t))], $tg[(string)$r['phone']] ?? []); } unset($r);
            json_response(['contacts' => $page, 'total' => $total, 'all' => $allN]);
        }
        case 'wa.contact_import': {
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $in = json_input(); if (empty($in['consent'])) json_response(['error' => 'Tick the box to confirm these customers agreed to get WhatsApp messages from you.'], 422);
            // every imported customer gets 'campaign' (we reach them with campaigns) + one tag for this import (so a campaign can pick exactly this file) + the tags typed for everyone + the tags in their own row
            $batch = 'import_' . strtolower(date('jMy')) . '_' . date('Hi');   // one batch per upload (the time makes two uploads on the same day different)
            if (preg_match('/^import_[a-z0-9]{4,10}_[0-9]{4}$/', (string)($in['batch'] ?? ''))) $batch = (string)$in['batch'];   // a big file arrives in several calls: they all share the batch name the page made
            $common = array_merge(['campaign', $batch], wa_imp_tags($in['tags'] ?? []));
            $rows = [];
            if (is_array($in['rows'] ?? null)) foreach (array_slice($in['rows'], 0, 20000) as $r) $rows[] = ['phone' => (string)($r['phone'] ?? ''), 'name' => (string)($r['name'] ?? ''), 'tags' => wa_imp_tags($r['tags'] ?? [])];
            else foreach (preg_split('/\r?\n/', (string)($in['text'] ?? '')) as $line) { $line = trim($line); if ($line === '') continue; preg_match_all('/\+?\d[\d\s\-()]{8,}\d/', $line, $m); $ph = $m[0][0] ?? ''; $rows[] = ['phone' => $ph, 'name' => preg_replace('/[\d+()\-,;:|]+/', ' ', str_replace($ph, '', $line)), 'tags' => []]; }
            $add = 0; $dup = 0; $bad = 0; $tagged = 0; $now = date('Y-m-d H:i:s'); $seen = []; $leftN = 0;
            $tagQ = $pdo->prepare("INSERT IGNORE INTO wa_ctags (phone, tag, src, at) VALUES (?, ?, 'import', ?)"); $idxQ = null; try { $idxQ = $pdo->prepare("INSERT IGNORE INTO wa_tagidx (phone, tag) VALUES (?, ?)"); } catch (Throwable $e) { }
            foreach ($rows as $r) {
                $k = wa_imp_phone($r['phone']); if ($k === '') { $bad++; continue; } if (isset($seen[$k])) { $dup++; continue; } $seen[$k] = true;
                $name = mb_substr(trim(preg_replace('/\s+/u', ' ', (string)$r['name']) ?? ''), 0, 120);
                if (($ex = wa_contact($pdo, $k))) { $dup++; if ($name !== '' && trim((string)($ex['name'] ?? '')) === '') $pdo->prepare("UPDATE wa_contacts SET name = ? WHERE phone = ?")->execute([$name, $k]); }
                else { $pdo->prepare("INSERT INTO wa_contacts (phone, wa_id, name, first_seen, state, status, source) VALUES (?, ?, ?, ?, 'unassigned', 'open', '')")->execute([$k, '91' . $k, $name, $now]); $add++; }
                foreach (array_unique(array_merge($common, $r['tags'])) as $t) { try { $tagQ->execute([$k, $t, $now]); if ($idxQ) $idxQ->execute([$k, $t]); } catch (Throwable $e) { } }
                $tagged++;
            }
            // numbers the owner chose to LEAVE OUT in the check: saved (so they can be brought back in one tap) with the tag left_<file>, but NOT given 'campaign' or the file's tag — a campaign for this file never picks them
            if (is_array($in['left'] ?? null) && !empty($in['left'])) {
                $lt = 'left_' . substr($batch, 7); $ls = [];
                foreach (array_slice($in['left'], 0, 20000) as $x) { $k = wa_imp_phone((string)$x); if ($k === '' || isset($seen[$k]) || isset($ls[$k])) continue; $ls[$k] = true;
                    try { if (!wa_contact($pdo, $k)) $pdo->prepare("INSERT INTO wa_contacts (phone, wa_id, name, first_seen, state, status, source) VALUES (?, ?, '', ?, 'unassigned', 'open', '')")->execute([$k, '91' . $k, $now]);
                        $tagQ->execute([$k, $lt, $now]); if ($idxQ) $idxQ->execute([$k, $lt]); $leftN++; } catch (Throwable $e) { } }
            }
            try { setting_set($pdo, 'wa_tag_cache', ''); } catch (Throwable $e) { }
            // 📊 the customer numbers (Customers at a glance, the funnel, the filters) must see the new file within minutes, not hours: every imported number is queued for the funnel recount (cfun_fast does it within a minute),
            // the saved summary is dropped, and the funnel's totals are made due again in about 5 minutes
            try {
                if (function_exists('cfun_dirty')) { foreach (array_keys($seen) as $k9) cfun_dirty($pdo, (string)$k9); if (!empty($ls)) foreach (array_keys($ls) as $k9) cfun_dirty($pdo, (string)$k9); }
                if (function_exists('wa_cpc_table') && wa_cpc_table($pdo)) $pdo->prepare("DELETE FROM wa_cp_cache WHERE k IN ('cust_sum2')")->execute();
                setting_set($pdo, 'wa_cfun_at', date('Y-m-d H:i:s', time() - 3300 + 300));
            } catch (Throwable $e) { }
            // "Try these people again": people Meta held (131049 / 131048 = too many marketing messages lately, 130472 = in a Meta experiment) are marked "do not message now" for a few days,
            // so every campaign skips them. When the owner adds them again on purpose, that mark is removed so a campaign sends to them. People who are not on WhatsApp (131026)
            // or stopped marketing messages (131050) stay left out — they cannot be reached / asked not to be messaged.
            $released = 0;
            if (!empty($in['retry']) && $seen) { try { foreach (array_chunk(array_keys($seen), 1000) as $ch) { $st = $pdo->prepare("DELETE FROM wa_unreach WHERE code IN (131049, 131048, 130472) AND phone IN (" . implode(',', array_fill(0, count($ch), '?')) . ")"); $st->execute(array_map('strval', $ch)); $released += $st->rowCount(); } if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, 'import ' . $batch . ': ' . $released . ' people released from the "held by Meta" list (added again on purpose)'); } catch (Throwable $e) { } }
            if (is_array($in['summary'] ?? null)) { try {   // what the owner decided for this file (kept / left out per group) — shown later in the campaign "Who" step
                $S = $in['summary']; $g = []; foreach ((array)($S['groups'] ?? []) as $k => $v) if (preg_match('/^[a-z0-9]{2,8}$/', (string)$k) && is_array($v)) $g[(string)$k] = [(int)($v[0] ?? 0), (int)($v[1] ?? 0)];
                $log = json_decode((string)setting_get($pdo, 'wa_imp_log', ''), true); if (!is_array($log)) $log = [];
                $log[$batch] = ['at' => $now, 'total' => (int)($S['total'] ?? 0), 'kept' => (int)($S['kept'] ?? 0), 'left' => (int)($S['left'] ?? 0), 'groups' => $g]; if (count($log) > 40) $log = array_slice($log, -40, null, true);
                setting_set($pdo, 'wa_imp_log', json_encode($log)); } catch (Throwable $e) { } }
            try { if ($tagged > 0) setting_set($pdo, 'wa_r7_count_ask', '1'); } catch (Throwable $e) { }   // 🆕 the 7-Day Round page shows the inserted files: count again soon (the minute job does it, at most every 10 minutes)
            json_response(['ok' => true, 'added' => $add, 'already' => $dup, 'invalid' => $bad, 'tagged' => $tagged, 'released' => $released, 'left' => $leftN, 'batch_tag' => $batch, 'tags' => array_values(array_unique($common))]);
        }
        case 'wa.contact_fix': {   // rows the import could not read: Claude finds the Indian mobile number + name in each, the server checks every number again
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $in = json_input(); $bad = array_slice(is_array($in['rows'] ?? null) ? $in['rows'] : [], 0, 150); if (!$bad) json_response(['fixed' => [], 'left' => []]);
            $lines = []; foreach ($bad as $i => $r) $lines[] = $i . ': ' . mb_substr(implode(' | ', array_map('strval', (array)$r)), 0, 240);
            $sys = "You clean a customer list for WhatsApp. Each line is one spreadsheet row (cells split by |). Find the customer's INDIAN mobile number (10 digits, starts with 6, 7, 8 or 9; it may be written with +91, 91, 0, spaces, dashes, dots, '.0' at the end, or two numbers in one cell - take the first mobile) and their name. "
                 . "Never invent digits: if the number is cut short or shown like 9.19876E+11 (Excel scientific format), or it is a landline or a foreign number, leave phone empty and say why in a few words. Answer {\"rows\":[{\"i\":0,\"phone\":\"9876543210\",\"name\":\"\",\"why\":\"\"}]} with one item per line.";
            $j = function_exists('brain_ai_json') ? brain_ai_json('internal', 'whatsapp', $sys, implode("\n", $lines), 3000, ['ctx' => false]) : null;
            if (!is_array($j)) json_response(['error' => 'Claude could not check these rows right now. Fix them in the file and upload again.'], 502);
            $fixed = []; $left = []; $done = [];
            foreach ((array)($j['rows'] ?? []) as $x) {
                $i = (int)($x['i'] ?? -1); if (!isset($bad[$i]) || isset($done[$i])) continue; $done[$i] = true;
                $k = wa_imp_phone((string)($x['phone'] ?? ''));
                $raw = preg_replace('/\D+/', '', implode(' ', array_map('strval', (array)$bad[$i]))) ?? '';
                if ($k !== '' && strpos($raw, $k) !== false) $fixed[] = ['i' => $i, 'phone' => $k, 'name' => mb_substr(trim((string)($x['name'] ?? '')), 0, 120)];   // the 10 digits really are in the row - nothing made up
                else $left[] = ['i' => $i, 'why' => mb_substr(trim((string)($x['why'] ?? '')) ?: 'no Indian mobile number found', 0, 120)];
            }
            foreach ($bad as $i => $r) if (!isset($done[$i])) $left[] = ['i' => $i, 'why' => 'not checked'];
            json_response(['fixed' => $fixed, 'left' => $left]);
        }
    }
}
