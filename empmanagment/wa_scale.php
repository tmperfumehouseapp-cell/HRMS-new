<?php
/**
 * wa_scale.php — makes the WhatsApp section fast with a LOT of customers (100,000+ contacts, millions of messages, 1,000–2,000 new queries a day).
 *
 *  1. Indexes the busy tables once (wa_scale_indexes).
 *  2. wa_cust / wa_tagidx: one small summary row per customer (orders, last order, ignored messages, last activity) and one row per customer+tag,
 *     rebuilt in the background every 10 minutes (wa_cust_refresh) — so Contacts, Campaign audiences, Tags and Export are single SQL queries
 *     instead of loading every customer into PHP memory.
 *  3. WaLazyMap: the old "give me the whole map" helpers (orders, results, tags) now fetch only the customers a page really shows.
 */
if (!function_exists('wa_scale_indexes')) {

/** Adds the indexes the busy queries need. Runs once; remembered in the settings table. */
function wa_scale_indexes(PDO $pdo): void
{
    static $done = false; if ($done) return; $done = true;
    try { if ((string)setting_get($pdo, 'wa_idx_v1', '') !== '') return; } catch (Throwable $e) { return; }
    $want = [
        ['wa_contacts', 'k_status_in', '(status, last_in_at)'], ['wa_contacts', 'k_emp_status_in', '(assigned_emp, status, last_in_at)'], ['wa_contacts', 'k_source', '(source)'],
        ['wa_contacts', 'k_out', '(last_out_at)'], ['wa_contacts', 'k_assigned_at', '(assigned_at)'], ['wa_contacts', 'k_first', '(first_seen)'],
        ['wa_messages', 'k_dir_type', '(dir, mtype, phone, ts)'], ['wa_messages', 'k_ts', '(ts)'], ['wa_messages', 'k_phone_dir', '(phone, dir, id)'],
        ['wa_outcomes', 'k_code', '(code, at)'], ['wa_assign_log', 'k_at', '(at)'], ['shop_orders', 'k_phone', '(phone)'],
    ];
    foreach ($want as [$t, $name, $cols]) {
        try { $q = $pdo->query("SHOW INDEX FROM $t WHERE Key_name = '$name'"); if ($q && $q->fetch()) continue; $pdo->exec("ALTER TABLE $t ADD INDEX $name $cols"); } catch (Throwable $e) { }
    }
    try { setting_set($pdo, 'wa_idx_v1', date('Y-m-d H:i:s')); } catch (Throwable $e) { }
}
/** Second set: "covering" indexes so the Overview counters read only the index, not 40,000 rows each. */
function wa_scale_indexes2(PDO $pdo): void
{
    static $done = false; if ($done) return; $done = true;
    try { if ((string)setting_get($pdo, 'wa_idx_v4', '') !== '') return; } catch (Throwable $e) { return; }
    $want = [['wa_contacts', 'k_cov_src', '(status, source, last_in_at, last_out_at, optout)'], ['wa_contacts', 'k_cov_emp', '(status, assigned_emp, last_in_at, last_out_at, optout)'], ['wa_messages', 'k_num_dir', '(number_id, dir, id)'], ['wa_messages', 'k_status_ts', '(status, ts)']];
    foreach ($want as [$t, $name, $cols]) {
        try { $q = $pdo->query("SHOW INDEX FROM $t WHERE Key_name = '$name'"); if ($q && $q->fetch()) continue; $pdo->exec("ALTER TABLE $t ADD INDEX $name $cols"); } catch (Throwable $e) { }
    }
    try { setting_set($pdo, 'wa_idx_v4', date('Y-m-d H:i:s')); } catch (Throwable $e) { }
}

/** Third set: orders of ONE customer by phone. The lookups compare the phone with spaces / + / - removed (last 10 digits), which no normal index can serve, so every opened chat
 *  read the whole orders table (wag_orders, the complaint customer name). MySQL 8 can index the expression itself; the queries stay as they are and simply become a direct lookup. Added once, online. */
function wa_scale_indexes3(PDO $pdo): void
{
    static $done = false; if ($done) return; $done = true;
    try { if ((string)setting_get($pdo, 'wa_idx_v5', '') !== '') return; setting_set($pdo, 'wa_idx_v5', date('Y-m-d H:i:s')); } catch (Throwable $e) { return; }
    try {
        $q = $pdo->query("SHOW INDEX FROM shop_orders WHERE Key_name = 'k_ph10'"); if ($q && $q->fetch()) return;
        $x = "(SUBSTR(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '+', ''), '(', ''), ')', ''), -10))";
        try { $pdo->exec("ALTER TABLE shop_orders ADD INDEX k_ph10 ($x), ALGORITHM=INPLACE, LOCK=NONE"); } catch (Throwable $e) { $pdo->exec("ALTER TABLE shop_orders ADD INDEX k_ph10 ($x)"); }
        if (function_exists('wag_log')) wag_log($pdo, 'engine', true, 'Orders: phone lookup index added.');
    } catch (Throwable $e) { if (function_exists('wag_log')) wag_log($pdo, 'engine', false, 'Orders phone index not added: ' . mb_substr($e->getMessage(), 0, 150)); }
}
/** Fourth set: the same phone lookup for the dispatch parcels (the Orders card of a chat read every parcel). Added once, online; wo_find_parcels() switches to the direct lookup only when the index is really there. */
function wa_scale_indexes4(PDO $pdo): void
{
    static $done = false; if ($done) return; $done = true;
    try { if ((string)setting_get($pdo, 'wo_ph10_parcels', '') === '1') return; if ((int)setting_get($pdo, 'wa_idx_v6_try', '0') > time() - 1800) return; setting_set($pdo, 'wa_idx_v6_try', (string)time()); } catch (Throwable $e) { return; }   // one try per 30 minutes until it is there
    try {
        $has = function () use ($pdo) { $q = $pdo->query("SHOW INDEX FROM dp_dsp_parcels WHERE Key_name = 'k_ph10'"); return (bool)($q && $q->fetch()); };
        if (!$has()) {
            $x = "(SUBSTR(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '+', ''), '(', ''), ')', ''), -10))";
            try { $pdo->exec("ALTER TABLE dp_dsp_parcels ADD INDEX k_ph10 ($x), ALGORITHM=INPLACE, LOCK=NONE"); } catch (Throwable $e) { $pdo->exec("ALTER TABLE dp_dsp_parcels ADD INDEX k_ph10 ($x)"); }
            if (function_exists('wag_log')) wag_log($pdo, 'engine', true, 'Parcels: phone lookup index added.');
        }
        if ($has()) setting_set($pdo, 'wo_ph10_parcels', '1');
    } catch (Throwable $e) { if (function_exists('wag_log')) wag_log($pdo, 'engine', false, 'Parcels phone index not added: ' . mb_substr($e->getMessage(), 0, 150)); }
}
/** Fifth set (14 Nov 2026, measured with EXPLAIN ANALYZE on the live data):
 *  - convo_messages k_cust (upload_id, src, who): the example-chat search ("similar customer words") read EVERY line of every stored chat (customer and salesperson) to test a LIKE on the text — 321 ms;
 *    with 'who' in the index only the customer's lines are read (about half). Same rows, same answer.
 *  - wa_contacts k_wait (status, last_in_at, last_out_at, optout): "how many chats wait for an answer" read 62,000 contact rows one by one (166 ms); with these four columns in the index the count is
 *    answered from the index alone. Same rows, same answer.
 *  Added once, online (ALGORITHM=INPLACE, LOCK=NONE); tried again after 30 minutes if it did not work. */
/** 6th set: the reminder list of a person (every chat-list refresh), and the tag counts (covering: no wide row read). Added once, from the engine only. */
function wa_scale_indexes6(PDO $pdo): void
{
    static $done = false; if ($done) return; $done = true;
    try { if ((string)setting_get($pdo, 'wa_idx_v8', '') !== '') return; if ((int)setting_get($pdo, 'wa_idx_v8_try', '0') > time() - 1800) return; setting_set($pdo, 'wa_idx_v8_try', (string)time()); } catch (Throwable $e) { return; }
    $want = [['wa_contacts', 'k_rem', '(assigned_emp, remind_at)'], ['wa_contacts', 'k_ph_opt', '(phone, optout)'], ['wa_cust', 'k_ph_act', '(phone, act_at)']]; $ok = 0;
    foreach ($want as [$t, $k, $cols]) {
        try {
            $q = $pdo->query("SHOW INDEX FROM $t WHERE Key_name = '$k'"); if ($q && $q->fetch()) { $ok++; continue; }
            try { $pdo->exec("ALTER TABLE $t ADD INDEX $k $cols, ALGORITHM=INPLACE, LOCK=NONE"); } catch (Throwable $e) { $pdo->exec("ALTER TABLE $t ADD INDEX $k $cols"); }
            $ok++; if (function_exists('wag_log')) wag_log($pdo, 'engine', true, "Index $k added on $t.");
        } catch (Throwable $e) { if (function_exists('wag_log')) wag_log($pdo, 'engine', false, "Index $k not added on $t: " . mb_substr($e->getMessage(), 0, 150)); }
    }
    if ($ok === count($want)) { try { setting_set($pdo, 'wa_idx_v8', date('Y-m-d H:i:s')); } catch (Throwable $e) { } }
}
function wa_scale_indexes5(PDO $pdo): void
{
    static $done = false; if ($done) return; $done = true;
    try { if ((string)setting_get($pdo, 'wa_idx_v7', '') !== '') return; if ((int)setting_get($pdo, 'wa_idx_v7_try', '0') > time() - 1800) return; setting_set($pdo, 'wa_idx_v7_try', (string)time()); } catch (Throwable $e) { return; }
    $want = [['convo_messages', 'k_cust', '(upload_id, src, who)'], ['wa_contacts', 'k_wait', '(status, last_in_at, last_out_at, optout)']]; $ok = 0;
    foreach ($want as [$t, $k, $cols]) {
        try {
            $q = $pdo->query("SHOW INDEX FROM $t WHERE Key_name = '$k'"); if ($q && $q->fetch()) { $ok++; continue; }
            try { $pdo->exec("ALTER TABLE $t ADD INDEX $k $cols, ALGORITHM=INPLACE, LOCK=NONE"); } catch (Throwable $e) { $pdo->exec("ALTER TABLE $t ADD INDEX $k $cols"); }
            $ok++; if (function_exists('wag_log')) wag_log($pdo, 'engine', true, "Index $k added on $t.");
        } catch (Throwable $e) { if (function_exists('wag_log')) wag_log($pdo, 'engine', false, "Index $k not added on $t: " . mb_substr($e->getMessage(), 0, 150)); }
    }
    if ($ok === count($want)) { try { setting_set($pdo, 'wa_idx_v7', date('Y-m-d H:i:s')); } catch (Throwable $e) { } }
}

if (!defined('WA_CUST_COLS')) define('WA_CUST_COLS', "phone VARCHAR(12) NOT NULL PRIMARY KEY, name VARCHAR(120) NOT NULL DEFAULT '', n INT NOT NULL DEFAULT 0, last_order DATETIME NULL, spent DECIMAL(12,2) NOT NULL DEFAULT 0, ign INT NOT NULL DEFAULT 0, act_at DATETIME NULL, KEY k_last (last_order), KEY k_act (act_at)");
function wa_cust_tables(PDO $pdo): bool
{
    static $ok = null; if ($ok !== null) return $ok; if (function_exists('schema_done') && schema_done($pdo, __FUNCTION__, __FILE__)) return $ok = true;   // tables already set up for this upload
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS wa_cust (" . WA_CUST_COLS . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS wa_tagidx (phone VARCHAR(12) NOT NULL, tag VARCHAR(40) NOT NULL, PRIMARY KEY (phone, tag), KEY k_tag (tag)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $ok = true; if (function_exists('schema_mark')) schema_mark($pdo, __FUNCTION__, __FILE__);
    } catch (PDOException $e) { $ok = false; }
    return $ok;
}
function wa_cust_age(PDO $pdo): int { $t = (string)setting_get($pdo, 'wa_cust_at', ''); return $t === '' ? 999999 : max(0, time() - (int)strtotime($t)); }

/** Rebuilds the customer summary + tag index. Safe to call often: it does nothing unless the data is older than $maxAge seconds, and only one process does it at a time. */
function wa_cust_refresh(PDO $pdo, int $maxAge = 600, bool $force = false): bool
{
    if (!wa_cust_tables($pdo)) return false;
    wa_scale_indexes($pdo); wa_scale_indexes2($pdo);
    if (!$force && PHP_SAPI !== 'cli' && strpos((string)($_GET['action'] ?? ''), 'wa.cron') === 0) { wa_scale_indexes3($pdo); wa_scale_indexes4($pdo); wa_scale_indexes5($pdo); wa_scale_indexes6($pdo); }   // only from the engine's own run, never while a person waits for a page
    if (!$force && wa_cust_age($pdo) < $maxAge) return true;
    try { $got = (int)$pdo->query("SELECT GET_LOCK('wa_cust_refresh', 0)")->fetchColumn(); } catch (Throwable $e) { return false; }
    if ($got !== 1) return false;
    // 🔓 the rebuild only READS the live tables (INSERT … SELECT from wa_contacts / wa_ctags / wa_messages into the _new tables). Under the default REPEATABLE READ those reads lock every row they pass
    //    until the statement ends (up to 111 s, 30 Nov), so every incoming message's UPDATE wa_contacts and every tag write waited behind it (16-51 s, some until the 50 s limit).
    //    READ COMMITTED reads without those locks. The engine's own run already works this way (wa.cron); this covers the rebuild a PAGE starts (wa_cust_ready). Put back when done.
    $__iso = ''; try { $__iso = (string)$pdo->query('SELECT @@SESSION.transaction_isolation')->fetchColumn(); if ($__iso === 'REPEATABLE-READ' && strtoupper((string)$pdo->query('SELECT @@GLOBAL.binlog_format')->fetchColumn()) !== 'STATEMENT') $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED'); else $__iso = ''; } catch (Throwable $e) { $__iso = ''; }
    $__isoBack = function () use ($pdo, $__iso) { if ($__iso === 'REPEATABLE-READ') { try { $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ'); } catch (Throwable $e) { } } };
    $mark = time();   // changes from this moment on belong to the NEXT light update
    // ⚡ light update: between two full rebuilds (one an hour) only the customers who changed are recomputed — the full rebuild of every customer took ~90 s of each engine round
    // 🛡 owner, 2 Dec 00:55: "Whole WhatsApp is not working". On a loaded server the full rebuild ran over 4 minutes and every incoming message's UPDATE wa_contacts waited 30 s+ behind it.
    //    While the server is busy (hrms_busy) the light update goes on for up to 6 hours, and a full rebuild is not started at all (below).
    $__busy = !$force && function_exists('hrms_busy') && hrms_busy();
    if (!$force && (int)setting_get($pdo, 'wa_cust_full_at', '0') > time() - ($__busy ? 86400 : 3600)) {
        $n = null; $t0 = microtime(true);
        try { $n = wa_cust_patch($pdo, (int)setting_get($pdo, 'wa_cust_mark', '0')); } catch (Throwable $e) { if (function_exists('wag_log')) wag_log($pdo, 'engine', false, 'Customer light update failed (full rebuild instead): ' . mb_substr($e->getMessage(), 0, 160)); }
        if ($n !== null) {
            setting_set($pdo, 'wa_cust_mark', (string)$mark); setting_set($pdo, 'wa_cust_at', date('Y-m-d H:i:s'));
            if (function_exists('wag_log')) wag_log($pdo, 'engine', true, 'Customer summary: light update of ' . $n . ' customer(s) in ' . round(microtime(true) - $t0, 1) . ' s.');
            $__isoBack(); try { $pdo->query("SELECT RELEASE_LOCK('wa_cust_refresh')"); } catch (Throwable $e) { }
            return true;
        }
    }
    $__tried = wa_cust_age($pdo) < 999999 && (int)setting_get($pdo, 'wa_cust_try_at', '0') > time() - 1800;      // a full rebuild was started in the last 30 minutes (it may still run, or it failed): not again yet
    if (($__busy || (!$force && $__tried)) && wa_cust_age($pdo) < 999999) {      // 🛡 a summary exists and the server is busy: keep it, try the full rebuild when the server is calm
        if (function_exists('wag_log') && (int)setting_get($pdo, 'wa_cust_busy_log', '0') < time() - 900) { setting_set($pdo, 'wa_cust_busy_log', (string)time()); wag_log($pdo, 'engine', true, 'Customer summary: the server is busy, the full rebuild waits (the last summary stays).'); }
        $__isoBack(); try { $pdo->query("SELECT RELEASE_LOCK('wa_cust_refresh')"); } catch (Throwable $e) { }
        return true;
    }
    try {
        ignore_user_abort(true); @set_time_limit(300); $t0 = microtime(true);
        try { setting_set($pdo, 'wa_cust_try_at', (string)time()); } catch (Throwable $e) { }      // 🛡 one full-rebuild attempt every 30 minutes at most (see wa_cust_ready)
        $cfg = function_exists('wag_cfg') ? wag_cfg($pdo) : ['vip_orders' => 5, 'vip_ltv' => 15000]; $now = date('Y-m-d H:i:s');
        $pdo->exec("DROP TABLE IF EXISTS wa_cust_new"); $pdo->exec("DROP TABLE IF EXISTS wa_tagidx_new");
        // the new tables take the collation of wa_contacts: a server default (utf8mb4_0900_ai_ci) different from it made every join fail ("Illegal mix of collations")
        $coll = ''; try { $q = $pdo->query("SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wa_contacts' AND COLUMN_NAME = 'phone'"); $cn = (string)$q->fetchColumn(); if (preg_match('/^utf8mb4_[a-z0-9_]+$/', $cn)) $coll = ' COLLATE ' . $cn; } catch (Throwable $e) { }
        $pdo->exec("CREATE TABLE wa_cust_new (" . WA_CUST_COLS . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4" . $coll);
        $pdo->exec("CREATE TABLE wa_tagidx_new (phone VARCHAR(12) NOT NULL, tag VARCHAR(40) NOT NULL, PRIMARY KEY (phone, tag), KEY k_tag (tag)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4" . $coll);
        // 1. orders per customer (phones are normalised to the last 10 digits)
        try {
            $pdo->exec("INSERT IGNORE INTO wa_cust_new (phone, name, n, last_order, spent)
                SELECT k, nm, n, last, total FROM (SELECT SUBSTR(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '+', ''), '(', ''), ')', ''), -10) AS k, MAX(customer) AS nm, COUNT(*) AS n, MAX(created_at) AS last, COALESCE(SUM(total), 0) AS total
                FROM shop_orders WHERE phone IS NOT NULL AND phone != '' GROUP BY k) x WHERE CHAR_LENGTH(k) = 10");
        } catch (Throwable $e) { }
        // 2. every WhatsApp contact is a customer too
        $pdo->exec("INSERT IGNORE INTO wa_cust_new (phone, name) SELECT phone, name FROM wa_contacts");
        // 3. template messages that got no answer
        $pdo->exec("UPDATE wa_cust_new s JOIN (SELECT m.phone, COUNT(*) n FROM wa_messages m JOIN wa_contacts c ON c.phone = m.phone WHERE m.dir = 'out' AND m.mtype = 'template' AND (c.last_in_at IS NULL OR m.ts > c.last_in_at) GROUP BY m.phone) x ON x.phone = s.phone SET s.ign = x.n");
        // 4. last activity (message in, message out, order)
        $pdo->exec("UPDATE wa_cust_new s LEFT JOIN wa_contacts c ON c.phone = s.phone SET s.act_at = NULLIF(GREATEST(COALESCE(c.last_in_at, '1970-01-01'), COALESCE(c.last_out_at, '1970-01-01'), COALESCE(s.last_order, '1970-01-01')), '1970-01-01')");
        // 5. tags (same rules as wag_row_tags, written as SQL)
        $vo = (int)$cfg['vip_orders']; $vl = (int)$cfg['vip_ltv']; $cut30 = date('Y-m-d H:i:s', time() - 30 * 86400);
        $oc = "COALESCE((SELECT o.code FROM wa_outcomes o WHERE o.phone = c.phone ORDER BY o.id DESC LIMIT 1), '')";
        $base = "FROM wa_contacts c LEFT JOIN wa_cust_new s ON s.phone = c.phone";
        $rules = [
            'bought' => "COALESCE(s.n,0) >= 1", 'repeat' => "COALESCE(s.n,0) >= 2", 'vip' => "(COALESCE(s.n,0) >= $vo OR COALESCE(s.spent,0) >= $vl)",
            'not_ordered' => "COALESCE(s.n,0) = 0 AND c.last_in_at IS NOT NULL", 'never_replied' => "c.last_in_at IS NULL AND COALESCE(s.ign,0) >= 1",
            'cold' => "c.last_in_at IS NOT NULL AND c.last_in_at < '$cut30'", 'from_ad' => "c.source = 'query'", 'came_back' => "c.source = 'campaign'",
        ];
        foreach ($rules as $tag => $w) $pdo->exec("INSERT IGNORE INTO wa_tagidx_new (phone, tag) SELECT c.phone, '$tag' $base WHERE $w");
        $outRules = ['wants_buy' => "(c.tag = 'buy' OR $oc = 'later')", 'price_issue' => "(c.tag = 'price' OR $oc = 'price')", 'not_interested' => "($oc = 'no_interest' AND COALESCE(s.n,0) = 0)", 'wrong_number' => "$oc = 'wrong'", 'complaint' => "(c.tag = 'complaint' OR $oc = 'complaint')"];
        foreach ($outRules as $tag => $w) { try { $pdo->exec("INSERT IGNORE INTO wa_tagidx_new (phone, tag) SELECT c.phone, '$tag' $base WHERE $w"); } catch (Throwable $e) { } }
        try { if (function_exists('wag_cod_map')) { $st = $pdo->prepare("INSERT IGNORE INTO wa_tagidx_new (phone, tag) VALUES (?, 'cod_pending')"); foreach (array_keys(wag_cod_map($pdo)) as $k) $st->execute([$k]); } } catch (Throwable $e) { }
        try { $pdo->exec("INSERT IGNORE INTO wa_tagidx_new (phone, tag) SELECT phone, tag FROM wa_ctags"); } catch (Throwable $e) { }
        try { $pdo->exec("INSERT IGNORE INTO wa_tagidx_new (phone, tag) SELECT phone, tag FROM wa_auto_tags WHERE until IS NULL OR until > NOW()"); } catch (Throwable $e) { }   // 🏷 automatic tags (wq_tags.php)
        // 6. swap in one step
        $pdo->exec("DROP TABLE IF EXISTS wa_cust_old"); $pdo->exec("DROP TABLE IF EXISTS wa_tagidx_old");
        $pdo->exec("RENAME TABLE wa_cust TO wa_cust_old, wa_cust_new TO wa_cust, wa_tagidx TO wa_tagidx_old, wa_tagidx_new TO wa_tagidx");
        $pdo->exec("DROP TABLE IF EXISTS wa_cust_old"); $pdo->exec("DROP TABLE IF EXISTS wa_tagidx_old");
        setting_set($pdo, 'wa_cust_at', date('Y-m-d H:i:s')); setting_set($pdo, 'wa_cust_full_at', (string)time()); setting_set($pdo, 'wa_cust_mark', (string)$mark);
        try { if (function_exists('wag_tag_counts')) { setting_set($pdo, 'wa_tag_cache', ''); wag_tag_counts($pdo); } } catch (Throwable $e) { }   // warm the tag-count cache
        if (function_exists('wag_log')) wag_log($pdo, 'engine', true, 'Customer summary rebuilt in ' . round(microtime(true) - $t0, 1) . ' s.');
        $ok = true;
    } catch (Throwable $e) { if (function_exists('wag_log')) wag_log($pdo, 'engine', false, 'Customer summary failed: ' . $e->getMessage()); $ok = false; }
    $__isoBack(); try { $pdo->query("SELECT RELEASE_LOCK('wa_cust_refresh')"); } catch (Throwable $e) { }
    return $ok;
}
/** The phone number of an order as the summary keeps it (last 10 digits). */
if (!defined('WA_ORD_KEY')) define('WA_ORD_KEY', "SUBSTR(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '+', ''), '(', ''), ')', ''), -10)");
/**
 * Light update of the customer summary + tag index: only the customers with a new message, order, chat result or automatic tag since $since.
 * Returns how many customers were updated, or null when a full rebuild is the better choice (never run before / too many changes).
 * Same rules as the full rebuild in wa_cust_refresh. Not touched here (the hourly full rebuild does them): 'cold' by date alone, 'cod_pending', edits of old orders.
 */
function wa_cust_patch(PDO $pdo, int $since): ?int
{
    if ($since <= 0 || $since < time() - 7200) return null;
    $s = date('Y-m-d H:i:s', $since - 120); $sOrd = date('Y-m-d H:i:s', $since - 900);   // orders reach the copy a few minutes after they were placed
    $cfg = function_exists('wag_cfg') ? wag_cfg($pdo) : ['vip_orders' => 5, 'vip_ltv' => 15000];
    $coll = ''; try { $q = $pdo->query("SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wa_contacts' AND COLUMN_NAME = 'phone'"); $cn = (string)$q->fetchColumn(); if (preg_match('/^utf8mb4_[a-z0-9_]+$/', $cn)) $coll = ' COLLATE ' . $cn; } catch (Throwable $e) { }
    $pdo->exec("DROP TABLE IF EXISTS wa_cust_chg");
    $pdo->exec("CREATE TABLE wa_cust_chg (phone VARCHAR(12) NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4" . $coll);
    // who changed
    $pdo->exec("INSERT IGNORE INTO wa_cust_chg (phone) SELECT phone FROM wa_contacts WHERE last_in_at >= '$s' OR last_out_at >= '$s' OR first_seen >= '$s' OR tagged_at >= '$s'");
    try { $pdo->exec("INSERT IGNORE INTO wa_cust_chg (phone) SELECT phone FROM wa_outcomes WHERE id > (SELECT COALESCE(MAX(id), 0) - 5000 FROM wa_outcomes) AND at >= '$s'"); } catch (Throwable $e) { }
    try { $pdo->exec("INSERT IGNORE INTO wa_cust_chg (phone) SELECT phone FROM wa_auto_tags WHERE at >= '$s' OR (until >= '$s' AND until <= NOW())"); } catch (Throwable $e) { }
    $ordKeys = [];
    try { foreach ($pdo->query("SELECT DISTINCT " . WA_ORD_KEY . " k FROM shop_orders WHERE created_at >= '$sOrd' AND phone != ''")->fetchAll(PDO::FETCH_COLUMN) as $k) { $k = (string)$k; if (preg_match('/^\d{10}$/', $k)) $ordKeys[$k] = true; } } catch (Throwable $e) { }
    $ordKeys = array_map('strval', array_keys($ordKeys));
    foreach (array_chunk($ordKeys, 500) as $ch) $pdo->prepare("INSERT IGNORE INTO wa_cust_chg (phone) VALUES " . implode(',', array_fill(0, count($ch), '(?)')))->execute($ch);
    $n = (int)$pdo->query("SELECT COUNT(*) FROM wa_cust_chg")->fetchColumn();
    if ($n > 25000) { $pdo->exec("DROP TABLE IF EXISTS wa_cust_chg"); return null; }
    if ($n === 0) { $pdo->exec("DROP TABLE IF EXISTS wa_cust_chg"); return 0; }
    // 1. orders of the customers with a new order (all their orders, not only the new one)
    foreach (array_chunk($ordKeys, 300) as $ch) {
        $st = $pdo->prepare("INSERT INTO wa_cust (phone, name, n, last_order, spent)
            SELECT k, nm, n, last, total FROM (SELECT " . WA_ORD_KEY . " AS k, MAX(customer) AS nm, COUNT(*) AS n, MAX(created_at) AS last, COALESCE(SUM(total), 0) AS total
            FROM shop_orders WHERE phone IS NOT NULL AND phone != '' AND " . WA_ORD_KEY . " IN (" . implode(',', array_fill(0, count($ch), '?')) . ") GROUP BY k) x
            ON DUPLICATE KEY UPDATE n = x.n, last_order = x.last, spent = x.total");
        $st->execute($ch);
    }
    // 2. new WhatsApp contacts
    $pdo->exec("INSERT IGNORE INTO wa_cust (phone, name) SELECT c.phone, c.name FROM wa_contacts c JOIN wa_cust_chg g ON g.phone = c.phone");
    // 3. template messages that got no answer
    $pdo->exec("UPDATE wa_cust s JOIN wa_cust_chg g ON g.phone = s.phone LEFT JOIN (SELECT m.phone, COUNT(*) n FROM wa_messages m JOIN wa_cust_chg g2 ON g2.phone = m.phone JOIN wa_contacts c ON c.phone = m.phone WHERE m.dir = 'out' AND m.mtype = 'template' AND (c.last_in_at IS NULL OR m.ts > c.last_in_at) GROUP BY m.phone) x ON x.phone = s.phone SET s.ign = COALESCE(x.n, 0)");
    // 4. last activity
    $pdo->exec("UPDATE wa_cust s JOIN wa_cust_chg g ON g.phone = s.phone LEFT JOIN wa_contacts c ON c.phone = s.phone SET s.act_at = NULLIF(GREATEST(COALESCE(c.last_in_at, '1970-01-01'), COALESCE(c.last_out_at, '1970-01-01'), COALESCE(s.last_order, '1970-01-01')), '1970-01-01')");
    // 5. tags of these customers: the worked-out ones are removed and written again, hand-given and automatic tags are put back
    $vo = (int)$cfg['vip_orders']; $vl = (int)$cfg['vip_ltv']; $cut30 = date('Y-m-d H:i:s', time() - 30 * 86400);
    $oc = "COALESCE((SELECT o.code FROM wa_outcomes o WHERE o.phone = c.phone ORDER BY o.id DESC LIMIT 1), '')";
    $base = "FROM wa_cust_chg g JOIN wa_contacts c ON c.phone = g.phone LEFT JOIN wa_cust s ON s.phone = c.phone";
    $rules = [
        'bought' => "COALESCE(s.n,0) >= 1", 'repeat' => "COALESCE(s.n,0) >= 2", 'vip' => "(COALESCE(s.n,0) >= $vo OR COALESCE(s.spent,0) >= $vl)",
        'not_ordered' => "COALESCE(s.n,0) = 0 AND c.last_in_at IS NOT NULL", 'never_replied' => "c.last_in_at IS NULL AND COALESCE(s.ign,0) >= 1",
        'cold' => "c.last_in_at IS NOT NULL AND c.last_in_at < '$cut30'", 'from_ad' => "c.source = 'query'", 'came_back' => "c.source = 'campaign'",
        'wants_buy' => "(c.tag = 'buy' OR $oc = 'later')", 'price_issue' => "(c.tag = 'price' OR $oc = 'price')", 'not_interested' => "($oc = 'no_interest' AND COALESCE(s.n,0) = 0)", 'wrong_number' => "$oc = 'wrong'", 'complaint' => "(c.tag = 'complaint' OR $oc = 'complaint')",
    ];
    $names = "'" . implode("','", array_keys($rules)) . "'";
    $pdo->beginTransaction();
    try {
        $pdo->exec("DELETE t FROM wa_tagidx t JOIN wa_cust_chg g ON g.phone = t.phone WHERE t.tag IN ($names)");
        try { $pdo->exec("DELETE t FROM wa_tagidx t JOIN wa_auto_tags a ON a.phone = t.phone AND a.tag = t.tag WHERE a.until IS NOT NULL AND a.until <= NOW() AND a.until >= '$s'"); } catch (Throwable $e) { }   // automatic tags that ran out
        foreach ($rules as $tag => $w) $pdo->exec("INSERT IGNORE INTO wa_tagidx (phone, tag) SELECT c.phone, '$tag' $base WHERE $w");
        try { $pdo->exec("INSERT IGNORE INTO wa_tagidx (phone, tag) SELECT t.phone, t.tag FROM wa_ctags t JOIN wa_cust_chg g ON g.phone = t.phone"); } catch (Throwable $e) { }
        try { $pdo->exec("INSERT IGNORE INTO wa_tagidx (phone, tag) SELECT t.phone, t.tag FROM wa_auto_tags t JOIN wa_cust_chg g ON g.phone = t.phone WHERE t.until IS NULL OR t.until > NOW()"); } catch (Throwable $e) { }
        $pdo->commit();
    } catch (Throwable $e) { try { $pdo->rollBack(); } catch (Throwable $e2) { } throw $e; }
    $pdo->exec("DROP TABLE IF EXISTS wa_cust_chg");
    return $n;
}
/** A request that needs the summary: builds it right now only if it has never been built; otherwise the cron keeps it fresh. */
function wa_cust_ready(PDO $pdo): void
{
    static $chk = false; if ($chk) return; $chk = true;
    if (!wa_cust_tables($pdo)) return;
    wa_scale_indexes($pdo); wa_scale_indexes2($pdo);
    $age = wa_cust_age($pdo);   // never built (or the cron has been off for an hour)
    // 🛡 2 Dec 01:30 (owner: "Whole WhatsApp is not working"): the summary was 2 hours old, so EVERY page forced a full rebuild here. On the loaded server each one ran 7 minutes,
    //    saved nothing, and incoming messages waited behind it (row locks on wa_contacts) — then the next page started the next one. A summary that exists is now rebuilt from here
    //    only on a calm server, and at most one attempt every 30 minutes (wa_cust_try_at). Never built = built at once, as before.
    if ($age >= 999999) { wa_cust_refresh($pdo, 0, true); return; }
    if ($age > 3600 && !(function_exists('hrms_busy') && hrms_busy()) && (int)setting_get($pdo, 'wa_cust_try_at', '0') < time() - 1800) wa_cust_refresh($pdo, 0, true);
}

/** A read-only "array" that loads rows from the database only when asked, and many at once with prefetch(). Behaves like the old full maps for $map[$key] and isset/??. */
class WaLazyMap implements ArrayAccess, IteratorAggregate, Countable
{
    private array $rows = []; private array $miss = []; private $loader;
    public function __construct(callable $loader) { $this->loader = $loader; }
    public function prefetch(array $keys): void
    {
        $need = []; foreach ($keys as $k) { $k = (string)$k; if ($k !== '' && !isset($this->rows[$k]) && !isset($this->miss[$k])) $need[$k] = true; } $need = array_keys($need);
        foreach (array_chunk($need, 500) as $ch) { $got = ($this->loader)($ch); foreach ($ch as $k) { if (isset($got[$k])) $this->rows[$k] = $got[$k]; else $this->miss[$k] = true; } }
    }
    public function offsetExists(mixed $k): bool { $this->prefetch([$k]); return isset($this->rows[(string)$k]); }
    public function offsetGet(mixed $k): mixed { $this->prefetch([$k]); return $this->rows[(string)$k] ?? null; }
    public function offsetSet(mixed $k, mixed $v): void { }
    public function offsetUnset(mixed $k): void { }
    public function getIterator(): Iterator { return new ArrayIterator($this->rows); }
    public function count(): int { return count($this->rows); }
}
function wa_in(array $ks): string { return implode(',', array_fill(0, count($ks), '?')); }

// ---------------------------------------------------------------------------------------------------------------- audience: one SQL query instead of loading every customer
/** [FROM … WHERE …, params] for the Contacts / Campaign filters (st · ord · dsl · ign · src · wrote · gtag) over the customer summary. $src: contacts | all. */
function wa_aud_where(string $src, array $f, string $q = ''): array
{
    $now = time(); $d = fn(int $n) => date('Y-m-d H:i:s', $now - $n * 86400); $w = []; $p = [];
    // contacts: start from wa_contacts (indexed, newest first) · all: start from the customer summary
    if ($src === 'contacts') { $from = "wa_contacts c LEFT JOIN wa_cust s ON s.phone = c.phone"; $P = 'c.phone'; }
    else { $from = "wa_cust s LEFT JOIN wa_contacts c ON c.phone = s.phone"; $P = 's.phone'; $w[] = "s.phone REGEXP '^[6-9][0-9]{9}$'"; }
    if (!empty($f['q_types']) && is_array($f['q_types'])) {   // 🎯 Queries: customers who sent a query of these types (Meta ad / Campaign / Community / New …) on the picked business days
        $qt = array_values(array_unique(array_filter(array_map('strval', $f['q_types']), fn($x) => preg_match('/^[a-z]{2,12}$/', $x) === 1)));
        if ($qt) {
            $dayWin = function (string $d) { $a = null; $b = null; try { if (function_exists('wq_day_start') && function_exists('wq_day_add')) { $a = (int)wq_day_start($GLOBALS['pdo'], $d); $b = (int)wq_day_start($GLOBALS['pdo'], wq_day_add($d, 1)); } } catch (Throwable $e) { } if (!$a || $b <= $a) { $a = strtotime($d . ' 10:00:00'); $b = $a + 86400; } return [date('Y-m-d H:i:s', $a), date('Y-m-d H:i:s', $b)]; };
            $ok = fn($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 && strtotime($v);
            $wins = [];
            if (is_array($f['q_days'] ?? null) && $f['q_days']) { foreach (array_slice($f['q_days'], 0, 93) as $qd) if ($ok($qd)) $wins[] = $dayWin($qd); }
            elseif ($ok($f['q_from'] ?? '') || $ok($f['q_to'] ?? '')) { $a = $ok($f['q_from'] ?? '') ? $dayWin((string)$f['q_from'])[0] : '1970-01-01 00:00:00'; $b = $ok($f['q_to'] ?? '') ? $dayWin((string)$f['q_to'])[1] : '2999-12-31 00:00:00'; $wins[] = [$a, $b]; }
            $sq = "EXISTS (SELECT 1 FROM wa_queries qq JOIN wq_qtype qy ON qy.query_id = qq.id WHERE qq.phone = $P AND qy.type IN (" . wa_in($qt) . ")"; foreach ($qt as $x) $p[] = $x;
            if ($wins) { $or = []; foreach ($wins as [$a, $b]) { $or[] = '(qq.opened_at >= ? AND qq.opened_at < ?)'; $p[] = $a; $p[] = $b; } $sq .= ' AND (' . implode(' OR ', $or) . ')'; }
            $w[] = $sq . ')';
        }
    }
    if (!empty($f['hist'])) {   // 🕘 History chats: the customer's last message is over 24 h old (or the chat is closed) — the same chats the Chats → History screen lists
        $w[] = "c.last_in_at IS NOT NULL AND (c.status = 'closed' OR c.last_in_at < ?)"; $p[] = $d(1);
        if (!empty($f['h_noreply'])) $w[] = '(c.last_out_at IS NULL OR c.last_out_at < c.last_in_at)';
        if (!empty($f['h_noresult'])) $w[] = 'NOT EXISTS (SELECT 1 FROM wa_outcomes ho WHERE ho.phone = c.phone)';
        if (!empty($f['h_days'])) { $w[] = 'c.last_in_at >= ?'; $p[] = $d(max(1, min(365, (int)$f['h_days']))); }
    }
    // 🔄 7-Day Round (wa_round.php): one or several parts of the customers (r7seg, "a,b,c") x one day of the week (r7day, 1 = Monday … 7 = Sunday, fixed per phone number);
    //    r7date = the sales day the parts are cut for (else the sales day of now). An unknown part or day = nobody (never "everybody").
    if (isset($f['r7seg']) && (string)$f['r7seg'] !== '') {
        $x7 = null;
        if (function_exists('wr7_segs_sql')) { $b7 = isset($f['r7date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$f['r7date']) ? (string)$f['r7date'] : wr7_bizdate(($GLOBALS['pdo'] ?? null) instanceof PDO ? $GLOBALS['pdo'] : null, $now); $x7 = wr7_segs_sql((string)$f['r7seg'], wr7_day0($b7)); }
        if ($x7 === null) $w[] = '1 = 0'; else { $from .= " LEFT JOIN wa_cfun x7 ON x7.phone = $P"; $w[] = $x7; }
    }
    if (isset($f['r7quiet']) && (int)$f['r7quiet'] > 0) $w[] = "(c.last_in_at IS NULL OR c.last_in_at < '" . date('Y-m-d H:i:s', $now - min(30, (int)$f['r7quiet']) * 86400) . "')";   // 🖐 the 2-module rule (owner, 3 Dec): whoever wrote to us in the last N days is in the short lineup, not in the 7-Day Round
    // 🛍 🧵 🆕 the boxes of the 7-Day Round page (wa_round.php, owner 3 Dec 2026), all cut at the midnight of the sales day r7date like the parts themselves:
    //    r7rest N  = nobody who ordered in the last N days · r7lnout N = nobody who wrote to us in the last N days (he is the 7-Day Lineup's) ·
    //    r7new "Y-m-d,Y-m-d" = only the customers we first saw on these days (a wrong list = nobody).
    if (isset($f['r7rest']) || isset($f['r7lnout']) || isset($f['r7new']) || isset($f['r7ln'])) {
        $b7 = isset($f['r7date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$f['r7date']) ? (string)$f['r7date'] : (function_exists('wr7_bizdate') ? wr7_bizdate(($GLOBALS['pdo'] ?? null) instanceof PDO ? $GLOBALS['pdo'] : null, $now) : date('Y-m-d', $now - 36000));
        $z7 = (int)strtotime($b7 . ' 00:00:00'); $c7 = fn(int $n) => "'" . date('Y-m-d H:i:s', $z7 - $n * 86400) . "'";
        if (isset($f['r7rest']) && (int)$f['r7rest'] > 0) { $w[] = '(s.last_order IS NULL OR s.last_order < ' . $c7(min(60, (int)$f['r7rest']) - 1) . ')';
            $w[] = "NOT EXISTS (SELECT 1 FROM wa_r7_ord o7 WHERE o7.phone = $P AND o7.last_at >= " . $c7(min(60, (int)$f['r7rest']) - 1) . ")"; }   // the panel's orders too (wa_r7_ord of wa_round.php: every order book; wa_cust knows only the website's)
        if (isset($f['r7lnout']) && (int)$f['r7lnout'] > 0) $w[] = '(c.last_in_at IS NULL OR c.last_in_at < ' . $c7(min(30, (int)$f['r7lnout']) - 1) . ')';
        // 🧵 r7ln "type,type" = only the writers of the 7-Day Lineup of these types (the night's sorting, table wa_r7_ln; 'fresh' = not sorted yet); r7lnd "0,1,3" = only whose last
        //    message was that many days ago (none = all the lineup's days, r7lndays). A wrong type or day = nobody.
        if (isset($f['r7ln'])) {
            $l7 = max(1, min(30, (int)($f['r7lndays'] ?? 7))); $t7 = []; $fr7 = false; $bad7 = false;
            foreach (explode(',', (string)$f['r7ln']) as $x7t) { $x7t = trim($x7t); if ($x7t === '') continue; if (!preg_match('/^[a-z0-9]{2,10}$/', $x7t)) { $bad7 = true; break; } if ($x7t === 'fresh') $fr7 = true; else $t7[] = "'" . $x7t . "'"; }
            $w[] = 'c.last_in_at >= ' . $c7($l7 - 1);
            if (isset($f['r7lnd']) && (string)$f['r7lnd'] !== '') { $d7w = []; foreach (explode(',', (string)$f['r7lnd']) as $x7k) { if (!preg_match('/^\d{1,2}$/', trim($x7k)) || (int)$x7k >= $l7) { $bad7 = true; break; } $k7 = (int)$x7k; $d7w[] = $k7 === 0 ? '(c.last_in_at >= ' . $c7(0) . ')' : '(c.last_in_at >= ' . $c7($k7) . ' AND c.last_in_at < ' . $c7($k7 - 1) . ')'; } if ($d7w && !$bad7) $w[] = '(' . implode(' OR ', $d7w) . ')'; }
            $e7 = "SELECT 1 FROM wa_r7_ln t7 WHERE (t7.phone COLLATE utf8mb4_unicode_ci) = ($P COLLATE utf8mb4_unicode_ci)"; $o7 = [];
            if ($t7) $o7[] = "EXISTS ($e7 AND t7.typ IN (" . implode(',', $t7) . "))"; if ($fr7) $o7[] = "NOT EXISTS ($e7)";
            $w[] = ($bad7 || !$o7) ? '1 = 0' : '(' . implode(' OR ', $o7) . ')';
        }
        if (isset($f['r7new'])) {
            $n7 = []; foreach (array_slice(explode(',', (string)$f['r7new']), 0, 14) as $x7d) { $x7d = trim($x7d); if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $x7d) && strtotime($x7d)) $n7[] = "(c.first_seen >= '" . $x7d . " 00:00:00' AND c.first_seen < '" . date('Y-m-d', strtotime($x7d . ' 12:00:00') + 86400) . " 00:00:00')"; }
            $w[] = $n7 ? '(' . implode(' OR ', $n7) . ')' : '1 = 0';
        }
    }
    if (isset($f['r7day']) && (string)$f['r7day'] !== '') { $d7 = (int)$f['r7day']; if ($d7 >= 1 && $d7 <= 7) $w[] = "MOD(CRC32($P), 7) = " . ($d7 - 1); else $w[] = '1 = 0'; }
    $st = (string)($f['st'] ?? '');
    if ($st === 'waiting') $w[] = "(c.last_in_at IS NOT NULL AND c.last_in_at > COALESCE(c.last_out_at, '1970-01-01') AND c.optout = 0 AND c.status = 'open')";
    if ($st === 'noreply') $w[] = 'c.last_in_at IS NULL';
    if ($st === 'optout') $w[] = 'c.optout = 1';
    if ($st === 'reach') $w[] = 'COALESCE(c.optout, 0) = 0 AND COALESCE(c.camp_optout, 0) = 0';   // can be messaged
    // the Customers screen (wa_cust.php): all of these tags · none of these tags · last order / got a campaign between two dates · orders / ₹ spent ranges · number · salesperson
    foreach (['tags_all', 'tags_not'] as $k0) { $tl = array_slice(array_values(array_filter(array_map(fn($x) => mb_substr(trim((string)$x), 0, 40), is_array($f[$k0] ?? null) ? $f[$k0] : []), fn($x) => $x !== '')), 0, 30);
        if (!$tl) continue; if ($k0 === 'tags_all') { foreach ($tl as $x) { $w[] = "EXISTS (SELECT 1 FROM wa_tagidx ta WHERE ta.phone = $P AND ta.tag = ?)"; $p[] = $x; } }
        else { $w[] = "NOT EXISTS (SELECT 1 FROM wa_tagidx tn WHERE tn.phone = $P AND tn.tag IN (" . wa_in($tl) . "))"; foreach ($tl as $x) $p[] = $x; } }
    if (isset($f['lo_from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$f['lo_from'])) { $w[] = 's.last_order IS NOT NULL AND s.last_order >= ?'; $p[] = $f['lo_from'] . ' 00:00:00'; }
    if (isset($f['lo_to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$f['lo_to'])) { $w[] = 's.last_order IS NOT NULL AND s.last_order <= ?'; $p[] = $f['lo_to'] . ' 23:59:59'; }
    $cf0 = isset($f['camp_from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$f['camp_from']) ? $f['camp_from'] . ' 00:00:00' : ''; $ct0 = isset($f['camp_to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$f['camp_to']) ? $f['camp_to'] . ' 23:59:59' : '';
    if ($cf0 !== '' || $ct0 !== '') { $w[] = "EXISTS (SELECT 1 FROM wa_messages cm WHERE cm.phone = $P AND cm.dir = 'out' AND cm.who = 'campaign'" . ($cf0 !== '' ? ' AND cm.ts >= ?' : '') . ($ct0 !== '' ? ' AND cm.ts <= ?' : '') . ")"; if ($cf0 !== '') $p[] = $cf0; if ($ct0 !== '') $p[] = $ct0; }
    foreach ([['ord_min', 'COALESCE(s.n, 0) >= ?'], ['ord_max', 'COALESCE(s.n, 0) <= ?'], ['sp_min', 'COALESCE(s.spent, 0) >= ?'], ['sp_max', 'COALESCE(s.spent, 0) <= ?']] as [$k0, $sq0]) if (isset($f[$k0]) && is_numeric($f[$k0])) { $w[] = $sq0; $p[] = (int)$f[$k0]; }
    if (isset($f['num']) && (int)$f['num'] > 0) { $w[] = 'c.last_number_id = ?'; $p[] = (int)$f['num']; }
    $nl0 = array_values(array_unique(array_filter(array_map('intval', is_array($f['nums'] ?? null) ? $f['nums'] : []), fn($x) => $x > 0)));   // 📱 customers who wrote on ANY of these numbers (the number they last used, or any message they ever sent to it)
    if ($nl0) { $in0 = wa_in($nl0); $w[] = "(c.last_number_id IN ($in0) OR EXISTS (SELECT 1 FROM wa_messages mn WHERE mn.phone = $P AND mn.dir = 'in' AND mn.number_id IN ($in0)))"; foreach ($nl0 as $x) $p[] = $x; foreach ($nl0 as $x) $p[] = $x; }
    if (isset($f['emp']) && is_numeric($f['emp']) && (int)$f['emp'] !== 0) { if ((int)$f['emp'] < 0) $w[] = 'COALESCE(c.assigned_emp, 0) = 0'; else { $w[] = 'c.assigned_emp = ?'; $p[] = (int)$f['emp']; } }
    $o = (string)($f['ord'] ?? ''); if ($o === '0') $w[] = 'COALESCE(s.n, 0) = 0'; elseif ($o === '1') $w[] = 's.n = 1'; elseif ($o === '2') $w[] = 's.n = 2'; elseif ($o === '3') $w[] = 's.n >= 3';
    $tr = (string)($f['tier'] ?? '');   // spend per order: premium = the top quarter of buyers, budget = the bottom quarter (the same cut-offs the after-order timelines use, refreshed daily)
    if (in_array($tr, ['prem', 'std', 'bud'], true)) { $cu = ['hi' => 3000, 'lo' => 800]; try { if (function_exists('jn_cuts') && isset($GLOBALS['pdo'])) $cu = jn_cuts($GLOBALS['pdo']); } catch (Throwable $e) { }
        if ($tr === 'prem') { $w[] = 's.n > 0 AND s.spent / s.n >= ?'; $p[] = (float)$cu['hi']; } elseif ($tr === 'bud') { $w[] = 's.n > 0 AND s.spent / s.n <= ?'; $p[] = (float)$cu['lo']; } else { $w[] = 's.n > 0 AND s.spent / s.n > ? AND s.spent / s.n < ?'; $p[] = (float)$cu['lo']; $p[] = (float)$cu['hi']; } }
    $ds = (string)($f['dsl'] ?? '');
    if ($ds === '30') { $w[] = 's.last_order IS NOT NULL AND s.last_order > ?'; $p[] = $d(31); }
    elseif ($ds === '60w') { $w[] = 's.last_order IS NOT NULL AND s.last_order > ?'; $p[] = $d(61); }   // ordered within the last 60 days
    elseif ($ds === '60p') { $w[] = 's.last_order IS NOT NULL AND s.last_order <= ?'; $p[] = $d(61); }   // last order before the last 60 days
    elseif ($ds === '60') { $w[] = 's.last_order IS NOT NULL AND s.last_order <= ? AND s.last_order > ?'; $p[] = $d(31); $p[] = $d(61); }
    elseif ($ds === '90') { $w[] = 's.last_order IS NOT NULL AND s.last_order <= ? AND s.last_order > ?'; $p[] = $d(61); $p[] = $d(91); }
    elseif ($ds === '91') { $w[] = 's.last_order IS NOT NULL AND s.last_order <= ?'; $p[] = $d(91); }
    // 📊 customer funnel + conversation (the table wa_cfun, one row per number): group · counts · import batch · quality · interest · dates of the last message sent / delivered / failed · who wrote last · messages each way
    if (function_exists('cfun_where')) {
        $fx = []; $fp = []; $dts = function ($k, $end) use ($f) { return isset($f[$k]) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$f[$k]) ? $f[$k] . ($end ? ' 23:59:59' : ' 00:00:00') : ''; };
        if (!empty($f['fg']) && is_array($f['fg'])) { $fx[] = 'grp IN (' . wa_in($f['fg']) . ')'; foreach ($f['fg'] as $x) $fp[] = (string)$x; }
        foreach ((array)($f['fc'] ?? []) as $k) $fx[] = '(' . cfun_where((string)$k) . ')';
        foreach (['fq' => 'qual', 'fi' => 'intent', 'fb' => 'batch', 'fh' => 'health', 'fv' => 'val'] as $fk => $col) if (!empty($f[$fk]) && is_array($f[$fk])) { $fx[] = "$col IN (" . wa_in($f[$fk]) . ')'; foreach ($f[$fk] as $x) $fp[] = (string)$x; }
        foreach ([['sent', 'last_out'], ['dlv', 'last_deliv'], ['fl', 'last_fail']] as [$pre, $col]) { $a = $dts($pre . '_from', false); $b = $dts($pre . '_to', true); if ($a !== '') { $fx[] = "$col >= ?"; $fp[] = $a; } if ($b !== '') { $fx[] = "$col <= ?"; $fp[] = $b; } }
        if (($f['lby'] ?? '') === 'them') $fx[] = "last_in IS NOT NULL AND last_in > COALESCE(last_out, '1970-01-01')"; elseif (($f['lby'] ?? '') === 'us') $fx[] = "last_out IS NOT NULL AND (last_in IS NULL OR last_out >= last_in)";
        foreach ([['rin_min', 'in_n >= ?'], ['out_min', 'out_n >= ?'], ['out_max', 'out_n <= ?'], ['sc_min', 'score >= ?'], ['sc_max', 'score <= ?']] as [$k, $sq]) if (isset($f[$k]) && is_numeric($f[$k])) { $fx[] = $sq; $fp[] = (int)$f[$k]; }
        if ($fx) { $w[] = "$P IN (SELECT fx.phone FROM wa_cfun fx WHERE " . implode(' AND ', $fx) . ")"; foreach ($fp as $x) $p[] = $x; }
    }
    $ig = (int)($f['ign'] ?? 0); if ($ig > 0) { $w[] = 's.ign >= ?'; $p[] = $ig; }
    $gt = (string)($f['gtag'] ?? ''); if ($gt !== '') { $w[] = "EXISTS (SELECT 1 FROM wa_tagidx t WHERE t.phone = $P AND t.tag = ?)"; $p[] = $gt; }
    // several tags, "any of these" (the Campaign screen): a customer with at least one of them
    $gts = array_values(array_unique(array_filter(array_map(fn($x) => mb_substr(trim((string)$x), 0, 40), is_array($f['gtags'] ?? null) ? $f['gtags'] : []), fn($x) => $x !== ''))); $gts = array_slice($gts, 0, 30);
    if ($gts) { $w[] = "EXISTS (SELECT 1 FROM wa_tagidx t2 WHERE t2.phone = $P AND t2.tag IN (" . wa_in($gts) . "))"; foreach ($gts as $x) $p[] = $x; }
    $gb = array_slice(array_values(array_filter(array_map(fn($x) => mb_substr(trim((string)$x), 0, 40), is_array($f['gtags_b'] ?? null) ? $f['gtags_b'] : []), fn($x) => $x !== '')), 0, 30);   // a second "any of these" group (both must hold)
    if ($gb) { $w[] = "EXISTS (SELECT 1 FROM wa_tagidx t3 WHERE t3.phone = $P AND t3.tag IN (" . wa_in($gb) . "))"; foreach ($gb as $x) $p[] = $x; }
    // "last wrote between X and Y days ago" — whole days ago, both ends included (0 = today)
    $wf = $f['wrote_from'] ?? ''; $wt = $f['wrote_to'] ?? '';
    if ($wf !== '' && $wf !== null && is_numeric($wf)) { $w[] = 'c.last_in_at IS NOT NULL AND c.last_in_at <= ?'; $p[] = $d(max(0, min(3650, (int)$wf))); }
    if ($wt !== '' && $wt !== null && is_numeric($wt)) { $w[] = 'c.last_in_at IS NOT NULL AND c.last_in_at > ?'; $p[] = $d(max(0, min(3650, (int)$wt)) + 1); }
    // calendar dates (the Campaign / Contacts filters): last wrote between two dates · added (first message or import) between two dates — YYYY-MM-DD, both days included
    foreach ([['in_from', 'c.last_in_at', '>=', ' 00:00:00'], ['in_to', 'c.last_in_at', '<=', ' 23:59:59'], ['added_from', 'c.first_seen', '>=', ' 00:00:00'], ['added_to', 'c.first_seen', '<=', ' 23:59:59']] as [$k0, $col0, $op0, $tm0])
        if (isset($f[$k0]) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$f[$k0])) { $w[] = "$col0 IS NOT NULL AND $col0 $op0 ?"; $p[] = $f[$k0] . $tm0; }
    // has / has not ordered since they last wrote to us
    $os = (string)($f['ords'] ?? '');
    if ($os === 'no') $w[] = "c.last_in_at IS NOT NULL AND (s.last_order IS NULL OR s.last_order <= c.last_in_at)";
    elseif ($os === 'yes') $w[] = "c.last_in_at IS NOT NULL AND s.last_order IS NOT NULL AND s.last_order > c.last_in_at";
    $sc = (string)($f['src'] ?? ''); if ($sc === 'none') $w[] = "COALESCE(c.source, '') = ''"; elseif ($sc !== '') { $w[] = 'c.source = ?'; $p[] = $sc; }
    $wr = (string)($f['wrote'] ?? '');
    if ($wr === '30') { $w[] = 'c.last_in_at > ?'; $p[] = $d(30); } elseif ($wr === '7') { $w[] = 'c.last_in_at > ?'; $p[] = $d(7); } elseif ($wr === 'old') { $w[] = 'c.last_in_at IS NOT NULL AND c.last_in_at <= ?'; $p[] = $d(30); }
    // ---- customer story filters (wa_seg.php) — additive: every key above keeps working exactly as before. See wa_seg_filters_clean() for the list and the meaning.
    //  stage[] value[] source[] language[] first_number[] number_used[] · first_from/first_to · last_in_from/last_in_to (whole days ago, like wrote_from/wrote_to) · first_on_from/first_on_to · last_in_on_from/last_in_on_to (dates)
    //  silent_min_days + returned_within_days (came back after a silence) · asked_days · ordered_from/ordered_to (days ago) · order_count_min/max · spent_min/max · exclude_bought_days · exclude_messaged_days · exclude_complaint · _story (force the story join)
    $has = function ($k) use ($f) { return isset($f[$k]) && $f[$k] !== '' && $f[$k] !== null && $f[$k] !== []; };
    $num = function ($k) use ($f, $has) { return $has($k) && is_numeric($f[$k]) ? (int)$f[$k] : null; };
    $list = function ($k) use ($f, $has) { return $has($k) ? array_values(array_unique(array_map('strval', (array)$f[$k]))) : []; };
    $needSt = false; foreach (['stage', 'value', 'source', 'language', 'first_number', 'number_used', 'first_from', 'first_to', 'first_on_from', 'first_on_to', 'last_in_on_from', 'last_in_on_to', 'silent_min_days', 'returned_within_days', 'asked_days', 'exclude_complaint', 'ordered_from', 'ordered_to', 'order_count_min', 'order_count_max', 'spent_min', 'spent_max', '_story'] as $k) if ($has($k)) { $needSt = true; break; }
    if ($needSt) {
        if (function_exists('wsg_tables') && isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) wsg_tables($GLOBALS['pdo']);
        $from .= " LEFT JOIN wa_cust_story st ON st.phone = $P";
        if ($l = $list('stage')) { $w[] = 'st.stage IN (' . wa_in($l) . ')'; foreach ($l as $x) $p[] = $x; }
        if ($l = $list('value')) { $w[] = 'st.value_tier IN (' . wa_in($l) . ')'; foreach ($l as $x) $p[] = $x; }
        if ($l = $list('source')) { $w[] = 'st.first_source IN (' . wa_in($l) . ')'; foreach ($l as $x) $p[] = $x; }
        if ($l = $list('language')) { $w[] = 'st.language_guess IN (' . wa_in($l) . ')'; foreach ($l as $x) $p[] = $x === 'unknown' ? '' : $x; }
        if ($l = array_values(array_filter(array_map('intval', $list('first_number'))))) { $w[] = 'st.first_number_id IN (' . wa_in($l) . ')'; foreach ($l as $x) $p[] = $x; }
        if ($l = array_values(array_filter(array_map('intval', $list('number_used'))))) { $w[] = 'EXISTS (SELECT 1 FROM wa_cust_sess x WHERE x.phone = st.phone AND x.number_id IN (' . wa_in($l) . '))'; foreach ($l as $x) $p[] = $x; }
        if (($n = $num('first_from')) !== null) { $w[] = 'st.first_seen IS NOT NULL AND st.first_seen <= ?'; $p[] = $d(max(0, min(3650, $n))); }
        if (($n = $num('first_to')) !== null) { $w[] = 'st.first_seen IS NOT NULL AND st.first_seen > ?'; $p[] = $d(max(0, min(3650, $n)) + 1); }
        if ($has('first_on_from') && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$f['first_on_from'])) { $w[] = 'st.first_seen >= ?'; $p[] = $f['first_on_from'] . ' 00:00:00'; }
        if ($has('first_on_to') && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$f['first_on_to'])) { $w[] = 'st.first_seen <= ?'; $p[] = $f['first_on_to'] . ' 23:59:59'; }
        if ($has('last_in_on_from') && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$f['last_in_on_from'])) { $w[] = 'st.last_in_at >= ?'; $p[] = $f['last_in_on_from'] . ' 00:00:00'; }
        if ($has('last_in_on_to') && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$f['last_in_on_to'])) { $w[] = 'st.last_in_at <= ?'; $p[] = $f['last_in_on_to'] . ' 23:59:59'; }
        if ($has('silent_min_days') || $has('returned_within_days')) {   // "was silent for at least X days, then wrote again within the last Y days" (the woke-up rule)
            $sm = max(1, $num('silent_min_days') ?? 60); $rw = max(0, $num('returned_within_days') ?? 3650);
            $w[] = '((st.woke_gap_days >= ? AND st.woke_at > ?) OR (st.last_gap_days >= ? AND st.last_sess_at > ?))'; array_push($p, $sm, $d($rw), $sm, $d($rw));
        }
        if (($n = $num('asked_days')) !== null) { $w[] = 'st.last_ask_at IS NOT NULL AND st.last_ask_at > ?'; $p[] = $d($n); }
        if (!empty($f['exclude_complaint'])) $w[] = "(st.phone IS NULL OR FIND_IN_SET('complaint', st.flags) = 0)";
    }
    // last-wrote ranges read the chat row (always fresh)
    if (($n = $num('last_in_from')) !== null) { $w[] = 'c.last_in_at IS NOT NULL AND c.last_in_at <= ?'; $p[] = $d(max(0, min(3650, $n))); }
    if (($n = $num('last_in_to')) !== null) { $w[] = 'c.last_in_at IS NOT NULL AND c.last_in_at > ?'; $p[] = $d(max(0, min(3650, $n)) + 1); }
    // order history of the customer (lifetime): from the story (copied from the customer summary every night and whenever the customer writes). Exclusions below use the live summary instead.
    if ($needSt) {
        if (($n = $num('ordered_from')) !== null) { $w[] = 'st.last_order_at IS NOT NULL AND st.last_order_at <= ?'; $p[] = $d(max(0, min(3650, $n))); }
        if (($n = $num('ordered_to')) !== null) { $w[] = 'st.last_order_at IS NOT NULL AND st.last_order_at > ?'; $p[] = $d(max(0, min(3650, $n)) + 1); }
        if (($n = $num('order_count_min')) !== null) { $w[] = 'COALESCE(st.orders, 0) >= ?'; $p[] = $n; }
        if (($n = $num('order_count_max')) !== null) { $w[] = 'COALESCE(st.orders, 0) <= ?'; $p[] = $n; }
        if ($has('spent_min') && is_numeric($f['spent_min'])) { $w[] = 'COALESCE(st.spent, 0) >= ?'; $p[] = (float)$f['spent_min']; }
        if ($has('spent_max') && is_numeric($f['spent_max'])) { $w[] = 'COALESCE(st.spent, 0) <= ?'; $p[] = (float)$f['spent_max']; }
    }
    // exclusions read the live summary / chat row, so a customer who ordered or was messaged a minute ago is never missed
    if (($n = $num('exclude_bought_days')) !== null) { $w[] = '(s.last_order IS NULL OR s.last_order < ?)'; $p[] = $d($n); }
    if (($n = $num('exclude_messaged_days')) !== null) { $w[] = '(c.last_out_at IS NULL OR c.last_out_at < ?)'; $p[] = $d($n); }
    if (!empty($f['exclude_lineup'])) $w[] = "NOT EXISTS (SELECT 1 FROM wa_line_cust lc WHERE (lc.phone COLLATE utf8mb4_unicode_ci) = ($P COLLATE utf8mb4_unicode_ci) AND lc.status IN ('active', 'replied'))";   // owner 21 Nov: leave out people who are already in the 30-Day Lineup (they get their follow-ups there)
    if ($q !== '') { $l = '%' . addcslashes($q, '%_\\') . '%'; $w[] = "($P LIKE ? OR COALESCE(c.name, s.name) LIKE ?)"; $p[] = function_exists('wa_q_like') ? wa_q_like($q) : $l; $p[] = $l; }
    return [$from . ($w ? ' WHERE ' . implode(' AND ', $w) : ''), $p, $P];
}
/** How many customers match the filters (optionally only those who can be messaged: not opted out, no campaign message in the last $freq days). One COUNT query. */
function wa_aud_count(PDO $pdo, string $src, array $f, bool $sendable = false, int $freq = 0): int
{
    wa_cust_ready($pdo); [$fq, $p, $P] = wa_aud_where($src, $f, '');
    if ($sendable) {
        $fq .= (strpos($fq, ' WHERE ') === false ? ' WHERE ' : ' AND ') . "COALESCE(c.optout, 0) = 0 AND COALESCE(c.camp_optout, 0) = 0";
        if ($freq > 0) { $fq .= " AND $P NOT IN (SELECT m.phone FROM wa_messages m WHERE m.dir = 'out' AND m.mtype = 'template' AND m.who = 'campaign' AND m.status <> 'failed' AND m.ts >= ?)"; $p[] = date('Y-m-d H:i:s', time() - $freq * 86400); }
    }
    $c = $pdo->prepare("SELECT COUNT(*) FROM $fq"); $c->execute($p); return (int)$c->fetchColumn();
}
/** One row in the shape the screens always had (see wa_aud_rows). */
function wa_aud_shape(array $r, int $now): array
{
    $days = $r['last_order'] ? (int)floor(($now - strtotime((string)$r['last_order'])) / 86400) : null; $known = $r['c_phone'] !== null;
    return ['phone' => (string)$r['phone'], 'name' => $known ? (string)$r['c_name'] : (string)($r['name'] ?? ''), 'known' => $known, 'orders' => (int)$r['n'], 'last_order' => $r['last_order'] ? substr((string)$r['last_order'], 0, 10) : '', 'days' => $days, 'spent' => (int)round((float)$r['spent']),
        'ignored' => (int)$r['ign'], 'optout' => $known ? (int)$r['optout'] === 1 : false, 'last_in_at' => $known ? $r['last_in_at'] : null, 'last_out_at' => $known ? $r['last_out_at'] : null, 'last_number_id' => $known ? (int)$r['last_number_id'] : 0,
        'source' => $known ? (string)$r['source'] : '', 'assigned_emp' => $known ? (int)$r['assigned_emp'] : 0, 'status' => $known ? (string)$r['status'] : '', 'tag' => $known ? (string)$r['ctag'] : '', 'first_seen' => $known ? $r['first_seen'] : null];
}
if (!defined('WA_AUD_SEL')) define('WA_AUD_SEL', "COALESCE(s.phone, c.phone) AS phone, s.name, COALESCE(s.n, 0) AS n, s.last_order, COALESCE(s.spent, 0) AS spent, COALESCE(s.ign, 0) AS ign, c.phone AS c_phone, c.name AS c_name, c.optout, c.last_in_at, c.last_out_at, c.last_number_id, c.source, c.assigned_emp, c.status, c.tag AS ctag, c.first_seen");
/** ORDER BY for the Customers screen's Sort ('' = the usual newest first). Never takes text from outside. */
function wa_aud_order(string $sort, string $src): string
{
    $P = $src === 'contacts' ? 'c.phone' : 's.phone';
    $m = ['latest' => 'c.last_in_at IS NULL, c.last_in_at DESC', 'spent' => 'COALESCE(s.spent, 0) DESC', 'orders' => 'COALESCE(s.n, 0) DESC, s.last_order DESC', 'order_old' => 's.last_order IS NULL, s.last_order ASC', 'order_new' => 's.last_order IS NULL, s.last_order DESC',
        'added' => 'c.first_seen IS NULL, c.first_seen DESC', 'name' => "COALESCE(NULLIF(c.name, ''), s.name, $P) ASC"];
    return isset($m[$sort]) ? $m[$sort] . ', ' . $P : '';
}
/** A page of the audience: [rows, total matching, total customers in this universe]. */
function wa_aud_page(PDO $pdo, string $src, array $f, string $q, int $off, int $lim, string $sort = ''): array
{
    wa_cust_ready($pdo); [$fq, $p, $P] = wa_aud_where($src, $f, $q); $now = time();
    $plain = !array_filter($f) && $q === '';
    [$aq, $ap, $PP] = wa_aud_where($src, [], ''); $a = $pdo->prepare("SELECT COUNT(*) FROM $aq"); $ak = 'wa_aud_all_' . $src; $allN = (int)setting_get($pdo, $ak . '_n', 0); $allAt = (string)setting_get($pdo, $ak . '_at', '');
    if ($allN <= 0 || $allAt !== (string)setting_get($pdo, 'wa_cust_at', '')) { $a->execute($ap); $allN = (int)$a->fetchColumn(); setting_set($pdo, $ak . '_n', (string)$allN); setting_set($pdo, $ak . '_at', (string)setting_get($pdo, 'wa_cust_at', '')); }
    if ($plain) $total = $allN; else { $c = $pdo->prepare("SELECT COUNT(*) FROM $fq"); $c->execute($p); $total = (int)$c->fetchColumn(); }
    $s = $pdo->prepare("SELECT " . WA_AUD_SEL . " FROM $fq ORDER BY " . (wa_aud_order($sort, $src) ?: ($src === 'contacts' ? 'c.last_in_at DESC, c.phone' : 's.act_at DESC, s.phone')) . " LIMIT " . (int)$lim . " OFFSET " . (int)$off); $s->execute($p);
    $rows = array_map(fn($r) => wa_aud_shape($r, $now), $s->fetchAll());
    return [$rows, $total, $allN];
}
/** Every matching customer (for sending a campaign / exporting): a generator, 2,000 rows at a time, so memory stays flat. */
function wa_aud_each(PDO $pdo, string $src, array $f, string $q = '', array $only = []): Generator
{
    wa_cust_ready($pdo); [$fq, $p, $P] = wa_aud_where($src, $f, $q); $now = time(); $last = '';
    if ($only) { $fq .= (strpos($fq, ' WHERE ') === false ? ' WHERE ' : ' AND ') . $P . ' IN (' . wa_in($only) . ')'; $p = array_merge($p, array_values($only)); }
    while (true) {
        $s = $pdo->prepare("SELECT " . WA_AUD_SEL . " FROM $fq" . ($last !== '' ? (strpos($fq, ' WHERE ') === false ? ' WHERE ' : ' AND ') . $P . ' > ?' : '') . " ORDER BY $P LIMIT 2000"); $s->execute($last !== '' ? array_merge($p, [$last]) : $p); $rows = $s->fetchAll(); if (!$rows) return;
        foreach ($rows as $r) { $last = (string)$r['phone']; yield wa_aud_shape($r, $now); } if (count($rows) < 2000) return;
    }
}

}   // function_exists guard
