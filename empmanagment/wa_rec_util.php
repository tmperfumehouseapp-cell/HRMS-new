<?php
/**
 * wa_rec_util.php — 🔁➡️💸 MODULE B: a marketing message that FAILED gets a UTILITY follow-up (owner, 17 Nov 2026).
 *
 * THE IDEA IN PLAIN WORDS
 *  - Module A (wa_mix / wa_camp) already sends marketing when a utility message cannot go. This is the other way round.
 *  - A person whose MARKETING campaign message failed gets one of the approved utility follow-up messages (the same pool the Utility campaign uses: wa_util_pick),
 *    but ONLY if they qualify for utility — they asked about a perfume on WhatsApp in the last 30 days, or ordered inside the order window (Meta's rule for utility).
 *    Everyone else is left alone ("no enquiry / order").
 *  - Which failures: 131049 (Meta held it: this customer got too many marketing messages), 131050 (the customer stopped marketing messages) and 130472 (Meta marketing experiment holdback) are marketing-only blocks,
 *    utility is not subject to them → tried after wa_ru_wait_min (default 10) minutes. Any other failure that another number / wording could fix goes to utility only AFTER
 *    Module A's recovery (wa_rec) used its tries on that person. NEVER: not on WhatsApp, own number, test group, spam flag, a wrong request.
 *  - Never to: opted out, wrote back since, delivered another way today, already got a utility follow-up for this item, already got one in the last 24 hours (any item),
 *    items whose failed message was itself a utility one (variant U).
 *  - One utility message per item. Every attempt is written to wa_ru_log (who, which number, which message, when). "Recovered" only ever means Meta said delivered / read.
 *  - When the utility message is delivered, the campaign's own later retry of that person is cancelled (no double message).
 *  - Which utility message: first the utility version of the campaign's OWN message (wa_util_usable: the owner's words, approved at Meta, filled by wa_mix_u_vars), then the 6 standard follow-ups (wa_util_pick).
 *  - ROUTE (known before sending): people the campaign skipped because Meta had already held / stopped marketing to them are NOT dropped: the same utility follow-up goes to them (if they asked / ordered recently).
 *  - Brakes: quiet hours, an hourly pool, a pause for an hour when 60%+ of the utility messages fail, 4 hours when Meta flags spam (131048).
 *  - Nothing is sent until at least one utility follow-up message is approved at Meta (Utility campaign → make the 6 follow-ups).
 * Settings: wa_ru_on 1 · wa_ru_hourly 1500 (calm) · wa_ru_wait_min 10 · wa_ru_ord_days 180 · wa_ru_ask_days 90 (asked / wrote to us within N days) · wa_ru_make_on 1 (make + send utility versions to Meta by itself) · wa_ru_pause_until (set by itself) · wa_ru_cursor (set by itself)
 * Routes (wa_camp.php): wa.ru_status GET · wa.ru_run POST · wa.ru_set POST {on, hourly?, wait_min?, ord_days?}
 * PHP 7.4 safe.
 */
if (!function_exists('wa_ru_tick')) {

/** Failures only marketing suffers from: utility is not held or blocked by them. */
if (!defined('WA_RU_MARKETING_ONLY')) { define('WA_RU_MARKETING_ONLY', [131049, 131050, 130472]); }

function wa_ru_tables(PDO $pdo): bool
{
    static $ok = null; if ($ok !== null) return $ok;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS wa_ru_log (id BIGINT AUTO_INCREMENT PRIMARY KEY, camp_id INT NOT NULL, item_id BIGINT NOT NULL, phone VARCHAR(20) NOT NULL, kind VARCHAR(10) NOT NULL DEFAULT '',
            number_id INT NOT NULL DEFAULT 0, tpl_id INT NOT NULL DEFAULT 0, wamid VARCHAR(120) NOT NULL DEFAULT '', ok TINYINT NOT NULL DEFAULT 1, err_code INT NOT NULL DEFAULT 0, first_code INT NOT NULL DEFAULT 0,
            err VARCHAR(200) NOT NULL DEFAULT '', at DATETIME NOT NULL, UNIQUE KEY u_item (item_id), KEY k_camp (camp_id, at), KEY k_at (at), KEY k_wamid (wamid), KEY k_phone (phone, at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        try { $c = (string)$pdo->query("SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wa_ru_log'")->fetchColumn(); if ($c !== '' && $c !== 'utf8mb4_unicode_ci') $pdo->exec("ALTER TABLE wa_ru_log CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"); } catch (Throwable $e2) { }   // same collation as wa_messages, or the joins fail (error 1267)
        if ((string)setting_get($pdo, 'wa_ru_schema', '') !== '2') {   // v2: a second try from another number needs the words again (vars_json) and one row per (item, attempt)
            try { $has = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wa_ru_log' AND COLUMN_NAME = 'attempt'")->fetchColumn();
                if (!$has) { $pdo->exec("ALTER TABLE wa_ru_log ADD COLUMN attempt TINYINT NOT NULL DEFAULT 1, ADD COLUMN vars_json TEXT NULL"); try { $pdo->exec("ALTER TABLE wa_ru_log DROP INDEX u_item"); } catch (Throwable $e3) { } $pdo->exec("ALTER TABLE wa_ru_log ADD UNIQUE KEY u_item2 (item_id, attempt)"); }
                setting_set($pdo, 'wa_ru_schema', '2'); } catch (Throwable $e4) { }
        }
        return $ok = true;
    } catch (Throwable $e) { return $ok = false; }
}
function wa_ru_cfg(PDO $pdo): array
{
    $g = function (string $k, string $d) use ($pdo) { try { $v = setting_get($pdo, $k, $d); return ($v === null || $v === '') ? $d : (string)$v; } catch (Throwable $e) { return $d; } };
    return ['on' => $g('wa_ru_on', '1') !== '0' && !(function_exists('wa_owner_locked') && wa_owner_locked($pdo)), 'hourly' => max(10, min(1000000, (int)$g('wa_ru_hourly', '1000000'))), 'wait_min' => max(5, min(1440, (int)$g('wa_ru_wait_min', '10'))),
            'ord_days' => in_array((int)$g('wa_ru_ord_days', '180'), [30, 60, 90, 120, 180], true) ? (int)$g('wa_ru_ord_days', '180') : 180, 'pause_until' => (int)$g('wa_ru_pause_until', '0'),
            'ask_days' => in_array((int)$g('wa_ru_ask_days', '90'), [30, 60, 90, 120, 180], true) ? (int)$g('wa_ru_ask_days', '90') : 90, 'make_on' => $g('wa_ru_make_on', '1') !== '0'];
}
/** Can utility fix this failure? 'now' = marketing-only block · 'after_rec' = a generic failure, utility only once Module A used its tries · 'never'. */
/** owner 21 Nov 2026 (21:15 IST): people who are in the LINE-UP of a running / scheduled campaign (queued or sending: today's line-up, the 30-day campaign, a new line-up) are never sent a Module B follow-up: the campaign goes first. Returns phone => 1. Uses the k_phone index. Switch off: wa_ru_lineup_skip = 0. */
function wa_ru_lineup(PDO $pdo, array $phones): array
{
    $o = []; $phones = array_values(array_unique(array_filter(array_map('strval', $phones), fn($x) => $x !== ''))); if (!$phones || (string)setting_get($pdo, 'wa_ru_lineup_skip', '1') === '0') return $o;
    try { foreach (array_chunk($phones, 1500) as $ch) { $in = implode(',', array_map(fn($x) => $pdo->quote($x), $ch));
            foreach ($pdo->query("SELECT DISTINCT i.phone FROM wa_camp_items i JOIN wa_campaigns c ON c.id = i.camp_id WHERE i.phone IN ($in) AND i.status IN ('queued', 'sending') AND c.status IN ('running', 'scheduled')")->fetchAll(PDO::FETCH_COLUMN) as $p) $o[(string)$p] = 1; } }
    catch (Throwable $e) { }
    return $o;
}
function wa_ru_class(int $ec): string
{
    if (in_array($ec, WA_RU_MARKETING_ONLY, true)) return 'now';
    if (function_exists('wa_rec_class') && wa_rec_class($ec) === 'never') return 'never';
    return 'after_rec';
}
/** The utility message + the numbers that may send it (cached by the caller per message). [$tpl, $ctx] or [null, null]. */
function wa_ru_tpl_ctx(PDO $pdo, array $t): array
{
    $ok = array_map('strval', (array)($t['ok_wabas'] ?? [])); if (!$ok) return [null, null];
    $by = []; foreach ($ok as $wb) $by[$wb] = $t; $base = $t; $base['by_waba'] = $by; $base['ok_wabas'] = $ok;
    return [$base, wa_camp_ctx($pdo, $base, 99, [], 1000000, true)];
}
/** The utility module (wa_util.php) is loaded by the engine, but not on every route (the campaign routes did not have it, so "Start as utility" showed no messages). Loaded from here, inside a function that has $pdo. */
function wa_ru_load_util(PDO $pdo): void
{
    if (function_exists('wa_util_list') || !is_file(__DIR__ . '/wa_util.php')) return;
    try { require_once __DIR__ . '/wa_util.php'; } catch (Throwable $e) { }
}
function wa_ru_pool(PDO $pdo): array
{
    wa_ru_load_util($pdo);
    if (!function_exists('wa_util_pool_usable') && is_file(__DIR__ . '/wa_util.php')) { try { require_once __DIR__ . '/wa_util.php'; } catch (Throwable $e) { } }
    $u = function_exists('wa_util_pool_usable') ? wa_util_pool_usable($pdo, true) : [];   // true: also the self-written messages that name an enquiry / order (wa_util_pick sends them only to customers for whom it is true)
    if (function_exists('wa_util_pool_fallback')) { try { foreach (wa_util_pool_fallback($pdo) as $f) $u[] = $f; } catch (Throwable $e) { } }   // the welcome message Meta moved to marketing still goes as a last resort (owner's rule)
    return $u;
}

/** The utility follow-up messages that exist in HRMS (made, maybe still waiting for Meta). */
function wa_ru_pool_made(PDO $pdo): array
{
    if (!function_exists('wa_util_pool_rows') && is_file(__DIR__ . '/wa_util.php')) { try { require_once __DIR__ . '/wa_util.php'; } catch (Throwable $e) { } }
    try { return function_exists('wa_util_pool_rows') ? wa_util_pool_rows($pdo) : []; } catch (Throwable $e) { return []; }
}


/** Per number, how the utility messages of the last 3 hours did (only messages older than 15 minutes count: Meta's receipts need a little time). A number whose delivery stalls
 *  (40+ messages, under 35% delivered or 30%+ failed) RESTS for 2 hours: the other numbers take over; if every number rests, the sending simply waits. */
function wa_ru_numbers(PDO $pdo, int $nowTs, bool $update = true): array
{
    $rest = json_decode((string)setting_get($pdo, 'wa_ru_rest', ''), true); $rest = is_array($rest) ? $rest : []; $o = [];
    try {
        /* owner 27 Nov 2026: a number is judged by the UTILITY messages that really WENT from it. Until now a refusal at sending (no message left: a paused message, a customer whose bot is paused) and the marketing last-resort messages (which fail with Meta's marketing limit, 131049) counted as the number's failures: 33% "failed" in an hour and every number rested for 2 hours, so Module B sent nothing while it had six usable utility messages */
        $q = $pdo->prepare("SELECT r.number_id, COUNT(*) AS n, SUM(m.status IN ('delivered', 'read')) AS d, SUM(m.status = 'failed') AS f FROM wa_ru_log r JOIN wa_templates tz ON tz.id = r.tpl_id AND UPPER(tz.category) = 'UTILITY' AND COALESCE(tz.category_now, '') <> 'MARKETING' LEFT JOIN wa_messages m ON m.wamid = r.wamid AND r.wamid <> '' WHERE r.at >= ? AND r.at <= ? AND r.ok = 1 GROUP BY r.number_id");
        $q->execute([date('Y-m-d H:i:s', max($nowTs - 3 * 3600, (int)setting_get($pdo, 'wa_ru_brake_since', '0'))), date('Y-m-d H:i:s', $nowTs - 900)]);
        foreach ($q->fetchAll() as $r) { $id = (int)$r['number_id']; $n = (int)$r['n']; $d = (int)$r['d']; $f = (int)$r['f'];
            if ($update && $n >= 40 && ((float)$d / $n < 0.35 || (float)$f / $n >= 0.3) && (int)($rest[$id] ?? 0) <= $nowTs) { $rest[$id] = $nowTs + 7200; wa_log($pdo, 'campaign', false, 'Utility follow-up: number #' . $id . ' rests for 2 hours (' . $d . ' of ' . $n . ' delivered, ' . $f . ' failed)'); }
            $o[$id] = ['n' => $n, 'd' => $d, 'f' => $f, 'pct' => $n ? (int)round($d * 100 / $n) : null]; }
        if ($update) { try { $q2 = $pdo->prepare("SELECT r.number_id, COUNT(*) AS n FROM wa_ru_log r JOIN wa_messages m ON m.wamid = r.wamid AND r.wamid <> '' WHERE r.at >= ? AND m.status = 'failed' AND m.err_code = 131048 GROUP BY r.number_id"); $q2->execute([date('Y-m-d H:i:s', max($nowTs - 4 * 3600, (int)setting_get($pdo, 'wa_ru_brake_since', '0')))]);
            foreach ($q2->fetchAll() as $r2) { $id2 = (int)$r2['number_id']; if ((int)$r2['n'] >= 5 && (int)($rest[$id2] ?? 0) <= $nowTs) { $rest[$id2] = $nowTs + 4 * 3600; wa_log($pdo, 'campaign', false, 'Utility follow-up: number #' . $id2 . ' rests for 4 hours (Meta spam flag 131048 on ' . (int)$r2['n'] . ' messages)'); } } } catch (Throwable $e8) { } }
        if ($update) setting_set($pdo, 'wa_ru_rest', json_encode((object)array_filter($rest, fn($u) => (int)$u > $nowTs)));
    } catch (Throwable $e) { }
    foreach ($o as $id => $x) $o[$id]['rest_until'] = (int)($rest[$id] ?? 0) > $nowTs ? (int)$rest[$id] : 0;
    foreach ($rest as $id => $u) if ((int)$u > $nowTs && !isset($o[(int)$id])) $o[(int)$id] = ['n' => 0, 'd' => 0, 'f' => 0, 'pct' => null, 'rest_until' => (int)$u];
    return $o;
}
/** The plan the owner sees: how many are waiting, the calm speed, when it should be done (only hours inside the sending window count). */
function wa_ru_plan(PDO $pdo, array $cfg, array $diag): array
{
    $done = (int)($diag['done'] ?? 0); $left = max(0, (int)($diag['util_ok'] ?? 0) + (int)($diag['util_known_ok'] ?? 0) - $done); $per = max(1, (int)$cfg['hourly']);
    $now = time(); $t = $now; $need = $left; $guard = 0;
    while ($need > 0 && $guard++ < 24 * 14) { if (function_exists('wa_camp_in_window') && wa_camp_in_window($pdo, $t)) $need -= $per; if ($need <= 0) break; $t += 3600; }
    return ['left' => $left, 'per_hour' => $per, 'eta' => $left > 0 ? date('Y-m-d H:i', $t + ($t === $now ? 3600 : 0)) : null, 'hours' => $left > 0 ? (int)ceil($left / $per) : 0];
}
/** The marketing messages that get utility versions: originals (not versions / alternatives), approved by Meta or made in the last 14 days and not rejected. One `?` = the 14-day date. */
function wa_ru_mkt_where(): string
{
    return "t.category = 'MARKETING' AND (t.family_id IS NULL OR t.family_id = 0 OR t.family_id = t.id) AND (t.extra IS NULL OR (t.extra NOT LIKE '%utility_for%' AND t.extra NOT LIKE '%\\\"alt_of\\\"%'))
      AND (EXISTS (SELECT 1 FROM wa_tpl_waba w WHERE w.tpl_id = t.id AND w.status = 'APPROVED') OR (t.created_at >= ? AND NOT EXISTS (SELECT 1 FROM wa_tpl_waba w2 WHERE w2.tpl_id = t.id AND w2.status = 'REJECTED')))";
}
/** ⚡ Server load (2 Dec 2026): how many utility versions every marketing message has — [id => [have (still usable), total (ever made)]] for the messages of wa_ru_mkt_where().
 *  Three plain reads (the marketing messages, and two counts grouped by family) instead of counting wa_templates again for EVERY marketing message
 *  (that one query ran 60-90 s, every minute). Same numbers: for these messages the family is always the message's own id. Throws on a database error (the callers then use the old query). */
function wa_ru_fam_counts(PDO $pdo, string $since14): array
{
    $q = $pdo->prepare("SELECT t.id FROM wa_templates t WHERE " . wa_ru_mkt_where()); $q->execute([$since14]); $ids = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    $tot = []; foreach ($pdo->query("SELECT u2.family_id AS f, COUNT(*) AS n FROM wa_templates u2 WHERE u2.category = 'UTILITY' GROUP BY u2.family_id")->fetchAll() as $r) $tot[(int)$r['f']] = (int)$r['n'];
    $have = []; foreach ($pdo->query("SELECT u.family_id AS f, COUNT(*) AS n FROM wa_templates u WHERE u.category = 'UTILITY' AND u.relabelled_at IS NULL AND (NOT EXISTS (SELECT 1 FROM wa_tpl_waba x WHERE x.tpl_id = u.id) OR EXISTS (SELECT 1 FROM wa_tpl_waba x2 WHERE x2.tpl_id = u.id AND x2.status IN ('APPROVED', 'PENDING', 'IN_APPEAL', 'ERROR'))) GROUP BY u.family_id")->fetchAll() as $r) $have[(int)$r['f']] = (int)$r['n'];
    $o = []; foreach ($ids as $id) $o[$id] = [$have[$id] ?? 0, $tot[$id] ?? 0];
    return $o;
}
/** How many utility versions every marketing message should have (setting wa_ru_make_n, 2-12, default 10) — one place for the sender, the maker and the screens. */
function wa_ru_want(PDO $pdo): int { return max(2, min(12, (int)setting_get($pdo, 'wa_ru_make_n', '10'))); }
/** 🛠 Utility versions of EVERY marketing message are made and sent to Meta for approval by themselves (owner, 17 Nov 2026):
 *  - a marketing message that was just made gets its utility versions at once (newest first, today's campaigns first); then every older marketing message that has fewer than wa_ru_make_n (10) is filled up, a few per minute, until all are done;
 *  - each one is made AND sent to Meta in the same step; a draft that did not go through is sent again every minute (a Meta limit pauses it for 30 minutes) — nothing stays "not sent";
 *  - one round = at most 3 messages / about 25 seconds (each is a Claude call); a message whose try failed is left for 30 minutes;
 *  - the standard follow-ups (+ the welcome one) are made once if any is missing. */
function wa_ru_make_tick(PDO $pdo): array
{
    $o = ['made' => 0, 'note' => '']; wa_ru_load_util($pdo);
    if (!wa_ru_cfg($pdo)['make_on'] || !function_exists('wa_util_make') || !function_exists('wa_tpl_row')) { $o['note'] = 'off'; return $o; }
    $t0 = microtime(true); $now = time();
    // 0) one-time repair: the old submit used the wrong account ids and wrote "REJECTED — Unsupported post request" rows for accounts that do not exist; remove them so those messages are sent to Meta for real
    try { if ((string)setting_get($pdo, 'wa_ru_waba_fix', '') !== '2') { $real = array_map('strval', function_exists('wa_wabas') ? wa_wabas($pdo) : []);
            if ($real) { $in = implode(',', array_map(fn($w) => $pdo->quote($w), $real)); $n9 = $pdo->exec("DELETE w FROM wa_tpl_waba w JOIN wa_templates t ON t.id = w.tpl_id WHERE t.category = 'UTILITY' AND w.status = 'REJECTED' AND w.reason LIKE 'Unsupported post request%' AND w.waba_id NOT IN ($in)");
                foreach (['wa_util_learn', 'wa_ru_fail', 'wa_ru_bf', 'wa_ru_fam', 'wa_ru_submit_pause'] as $k9) setting_set($pdo, $k9, ''); if (function_exists('hrms_memo_drop')) hrms_memo_drop('wa_ru_fam');
                setting_set($pdo, 'wa_ru_waba_fix', '2'); if (function_exists('wa_log')) wa_log($pdo, 'template', true, 'Utility repair: ' . (int)$n9 . ' wrong "rejected" rows (accounts that do not exist) removed — those messages are now sent to Meta'); } } } catch (Throwable $e) { }
    // 0b) the "put back" marker moved from the err column (overwritten when a batch is taken) to the variant 'R': move the people already put back, 20,000 at a time
    try { if ((string)setting_get($pdo, 'wa_ru_marker_fix', '') !== '1') { $n8 = (int)$pdo->exec("UPDATE wa_camp_items SET variant = 'R', err = '' WHERE (err = 'restart-utility' OR (status = 'sending' AND camp_id IN (SELECT id FROM wa_campaigns WHERE extra LIKE '%u_restart%'))) AND COALESCE(variant, 'M') <> 'U' LIMIT 20000"); if ($n8 === 0) setting_set($pdo, 'wa_ru_marker_fix', '1'); } } catch (Throwable $e) { }
    // 0c) one-time: the people left out as "No chosen utility message fits this person" only because a chosen message wrote its variable as "Name" (capital N) are put back, 20,000 at a time
    try { if ((string)setting_get($pdo, 'wa_ru_ord180', '') !== '1') { setting_set($pdo, 'wa_ru_ord_days', '180'); setting_set($pdo, 'wa_ru_ord180', '1'); } } catch (Throwable $e) { }   // owner 17 Nov 2026: order window 180 days (one time)
    try { if ((string)setting_get($pdo, 'wa_ru_openex_2511', '') !== '1') { setting_set($pdo, 'wa_ru_openex_2511', '1');   /* owner 25 Nov 2026: no basic "madad chahiye" utility messages - the old open_hi_* / ask_hi_checked drafts that never reached Meta are removed; the pool makes them again from the new exciting wording */
            $pdo->exec("DELETE FROM wa_templates WHERE (name LIKE 'tmph\\_fu\\_open\\_hi\\_%' OR name = 'tmph_fu_ask_hi_checked' OR name = 'tmph_fu_ask_hi_checked_s') AND used = 0 AND id NOT IN (SELECT tpl_id FROM wa_tpl_waba)"); } } catch (Throwable $e) { }
    try { if ((string)setting_get($pdo, 'wa_ru_gotsql_2511b', '') !== '1') { setting_set($pdo, 'wa_ru_got_sql', '1'); setting_set($pdo, 'wa_ru_gotsql_2511b', '1'); } } catch (Throwable $e) { }   // 25 Nov 2026: it had switched itself off again - the list looked at the template messages of the last 9 days (the campaign window) instead of TODAY only; now today only (and the newest 700,000 rows), so the filter is fast
    try { if ((string)setting_get($pdo, 'wa_ru_gotsql_2511', '') !== '1') { setting_set($pdo, 'wa_ru_got_sql', '1'); setting_set($pdo, 'wa_ru_gotsql_2511', '1'); } } catch (Throwable $e) { }   // 25 Nov 2026: the filter had switched itself off (one slow query) and 1,900 of 2,000 looked-at people were skipped every round (819 sent/h at level 2,800): on again once; it switches itself off again if a query takes over 12 s
    try { if ((string)setting_get($pdo, 'wa_ru_hourly60', '') !== '1') { setting_set($pdo, 'wa_ru_hourly', '3600'); setting_set($pdo, 'wa_ru_hourly60', '1'); } } catch (Throwable $e) { }   // owner 17 Nov 2026: Module B 60 a minute = 3,600 an hour (it was 1,500 an hour)
    try { if ((string)setting_get($pdo, 'wa_ru_nolimit', '') !== '1') { setting_set($pdo, 'wa_ru_hourly', '1000000'); setting_set($pdo, 'wa_u_per_min', '100000'); setting_set($pdo, 'wa_ru_pause_until', '0'); setting_set($pdo, 'wa_ru_rest', '{}'); setting_set($pdo, 'wa_ru_cursor', '0'); setting_set($pdo, 'wa_ru_on', '1'); setting_set($pdo, 'wa_ru_nolimit', '1'); } } catch (Throwable $e) { }   // owner 17 Nov 2026: no own speed / hourly / number limits for utility (Meta's own limit still decides), and start again from the beginning: pause and rest cleared, cursor back to 0
    try { if ((string)setting_get($pdo, 'wa_ru_welcome8', '') !== '1') { setting_set($pdo, 'wa_ru_pool_at', '0'); setting_set($pdo, 'wa_ru_cursor', '0'); setting_set($pdo, 'wa_ru_welcome8', '1'); } } catch (Throwable $e) { }   // owner 17 Nov 2026: 8 versions of the welcome message are made now (the pool check runs at once) and Module B starts the list again
    try { if ((string)setting_get($pdo, 'wa_ru_held_off', '') !== '1') { setting_set($pdo, 'wa_ru_pause_until', '0'); setting_set($pdo, 'wa_ru_rest', '{}'); setting_set($pdo, 'wa_ru_brake_since', (string)time()); setting_set($pdo, 'wa_ru_held_off', '1'); } } catch (Throwable $e) { }   // owner 17 Nov 2026: Meta-held people are left for tomorrow's try; the pause their failures caused is cleared and the failure brake starts counting afresh
    try { if ((string)setting_get($pdo, 'wa_ru_perm60', '') !== '1') { setting_set($pdo, 'wa_u_per_min', '60'); setting_set($pdo, 'wa_ru_perm60', '1'); } } catch (Throwable $e) { }   // owner 17 Nov 2026: utility limit 60 a minute (one time)
    try { if ((string)setting_get($pdo, 'wa_ru_fit_fix', '') !== '1') { $n7 = (int)$pdo->exec("UPDATE wa_camp_items SET status = 'queued', variant = 'R', err = '' WHERE status = 'skipped' AND err = 'No chosen utility message fits this person' LIMIT 20000");
            if ($n7 > 0) { $pdo->exec("UPDATE wa_campaigns SET status = 'running', finished_at = NULL, note = 'Started again with utility — people put back after a fix.' WHERE status = 'done' AND extra LIKE '%u_restart%' AND id IN (SELECT camp_id FROM wa_camp_items WHERE status = 'queued' AND variant = 'R')"); if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, 'Utility: ' . $n7 . ' people put back (they were left out only because a chosen message wrote its variable as \"Name\")'); }
            else setting_set($pdo, 'wa_ru_fit_fix', '1'); } } catch (Throwable $e) { }
    // 1) utility messages that exist but are not at Meta yet: sent now, 8 per round (every minute)
    try {
        if (function_exists('wa_util_submit') && (int)setting_get($pdo, 'wa_ru_submit_pause', '0') < $now && (int)setting_get($pdo, 'wa_ru_draft_at', '0') < $now - 50) {
            setting_set($pdo, 'wa_ru_draft_at', (string)$now);
            $dq = $pdo->prepare("SELECT t.id, t.name FROM wa_templates t WHERE t.category = 'UTILITY' AND (t.name LIKE 'util\\_%' OR t.name LIKE 'tmph\\_fu\\_%') AND t.created_at >= ? AND t.relabelled_at IS NULL AND NOT EXISTS (SELECT 1 FROM wa_tpl_waba w WHERE w.tpl_id = t.id) ORDER BY t.id DESC LIMIT 8"); $dq->execute([date('Y-m-d H:i:s', $now - 7 * 86400)]); $drafts = $dq->fetchAll();
            if ($drafts) { $sent = 0; $err = '';
                foreach ($drafts as $d) { $r = wa_util_submit($pdo, (int)$d['id']); if (isset($r['error'])) { $err = (string)$r['error']; continue; } $okAny = false; foreach ((array)($r['submitted'] ?? []) as $x) { if (!empty($x['ok'])) $okAny = true; elseif ($err === '' && !empty($x['note'])) $err = (string)$x['note']; } if ($okAny) $sent++; }
                $o['made'] += $sent; if (!$sent && $err !== '' && preg_match('/limit|quota|too many|rate|exceed/i', $err)) setting_set($pdo, 'wa_ru_submit_pause', (string)($now + 1800));   // Meta's template limit: wait half an hour, then try again by itself
                try { setting_set($pdo, 'wa_ru_make_last', json_encode(['at' => $now, 'tpl' => 0, 'made' => $sent, 'error' => $sent ? '' : mb_substr($err, 0, 160), 'skipped' => []], JSON_UNESCAPED_UNICODE)); } catch (Throwable $e9) { }
                if (function_exists('wa_log')) wa_log($pdo, 'template', $sent > 0, 'Utility messages sent to Meta by themselves: ' . $sent . ' of ' . count($drafts) . ($err !== '' && !$sent ? ' — ' . $err : ''));
                return $o; }
        }
    } catch (Throwable $e) { }
    // 2) make the missing utility versions of the marketing messages (newest / today's first)
    if (!function_exists('wa_lock') || !wa_lock($pdo, 'rumake', 55)) { $o['note'] = 'recent'; return $o; }
    try {
        if ((string)setting_get($pdo, 'wa_ru_pool_auto', '1') !== '0' && function_exists('wa_util_pool_make') && function_exists('wa_util_pool_defs') && (int)setting_get($pdo, 'wa_ru_pool_at', '0') < $now - 600) {   // setting wa_ru_pool_auto = 0 switches the automatic making of missing standard messages off   // a missing standard follow-up (e.g. the welcome message) is made within 10 minutes, not 6 hours; a complete set costs one count query
            setting_set($pdo, 'wa_ru_pool_at', (string)$now);
            if (array_diff(array_keys(wa_util_pool_defs()), array_keys(wa_util_pool_rows($pdo, true)))) { $r = wa_util_pool_make($pdo, 0); $o['made'] += count($r['made'] ?? []); if (!empty($r['made'])) return $o; }
        }
        if (function_exists('wa_util_pool_learn') && (int)setting_get($pdo, 'wa_ru_learn_at', '0') < $now - 600) {   // 🧠 a follow-up that Meta moved to marketing gets a new utility replacement written like the ones Meta kept (setting wa_ru_learn = 0 switches it off)
            setting_set($pdo, 'wa_ru_learn_at', (string)$now); $lr = wa_util_pool_learn($pdo, 0); $o['made'] += count($lr['made'] ?? []); if (!empty($lr['made'])) return $o;
        }
        $want = wa_ru_want($pdo); $from = function_exists('wa_bizday_start') ? wa_bizday_start($pdo) : date('Y-m-d 10:00:00');
        $fail = json_decode((string)setting_get($pdo, 'wa_ru_fail', ''), true); $fail = is_array($fail) ? array_filter($fail, fn($t) => (int)$t > $now - 1800) : [];
        $__rows = null;   // ⚡ the same 12 messages (most used today first, then the newest), from plain grouped counts — see wa_ru_fam_counts()
        try { $__fc = wa_ru_fam_counts($pdo, date('Y-m-d H:i:s', $now - 14 * 86400)); $__td = []; $q = $pdo->prepare("SELECT c.tpl_id AS t, COUNT(*) AS n FROM wa_campaigns c WHERE COALESCE(c.started_at, c.created_at) >= ? GROUP BY c.tpl_id"); $q->execute([$from]); foreach ($q->fetchAll() as $r) $__td[(int)$r['t']] = (int)$r['n'];
            $__rows = []; foreach ($__fc as $__id => $__x) if ($__x[0] < $want && $__x[1] < $want * 2) $__rows[] = ['id' => $__id, 'have' => $__x[0], 'today' => $__td[$__id] ?? 0];
            usort($__rows, fn($a, $b) => ($b['today'] <=> $a['today']) ?: ($b['id'] <=> $a['id'])); $__rows = array_slice($__rows, 0, 12);
        } catch (Throwable $e) { $__rows = null; }
        if ($__rows === null) {   // any database error above: the old query, as before
        $q = $pdo->prepare("SELECT t.id, (SELECT COUNT(*) FROM wa_templates u WHERE u.category = 'UTILITY' AND u.relabelled_at IS NULL AND u.family_id = COALESCE(NULLIF(t.family_id, 0), t.id) AND (NOT EXISTS (SELECT 1 FROM wa_tpl_waba x WHERE x.tpl_id = u.id) OR EXISTS (SELECT 1 FROM wa_tpl_waba x2 WHERE x2.tpl_id = u.id AND x2.status IN ('APPROVED', 'PENDING', 'IN_APPEAL', 'ERROR')))) AS have, (SELECT COUNT(*) FROM wa_templates u2 WHERE u2.category = 'UTILITY' AND u2.family_id = COALESCE(NULLIF(t.family_id, 0), t.id)) AS total_made,
              (SELECT COUNT(*) FROM wa_campaigns c WHERE c.tpl_id = t.id AND COALESCE(c.started_at, c.created_at) >= ?) AS today
            FROM wa_templates t WHERE " . wa_ru_mkt_where() . "
            HAVING have < ? AND total_made < ? ORDER BY today DESC, t.id DESC LIMIT 12");   // rejected / moved / paused versions do not count: they are replaced by new ones, but never more than twice the target in all (Meta's template allowance)
        $q->execute([$from, date('Y-m-d H:i:s', $now - 14 * 86400), $want, $want * 2]); $__rows = $q->fetchAll(); }
        foreach ($__rows as $r) {
            if ($o['made'] >= 3 * 2 || microtime(true) - $t0 > 22) break;
            $tid = (int)$r['id']; if (isset($fail[$tid])) continue;
            $res = wa_util_make($pdo, $tid, min(6, $want - (int)$r['have']), 0, true);   // made AND sent to Meta in the same step
            $n = count($res['made'] ?? []); $o['made'] += $n; if (isset($res['error']) || $n === 0) $fail[$tid] = $now;
            try { setting_set($pdo, 'wa_ru_make_last', json_encode(['at' => $now, 'tpl' => $tid, 'made' => $n, 'error' => isset($res['error']) ? mb_substr((string)$res['error'], 0, 160) : '', 'skipped' => array_slice((array)($res['skipped'] ?? []), 0, 2)], JSON_UNESCAPED_UNICODE)); } catch (Throwable $e9) { }
            if (function_exists('wa_log')) wa_log($pdo, 'template', !isset($res['error']) && $n > 0, 'Utility versions for marketing message #' . $tid . ' (auto): ' . (isset($res['error']) ? $res['error'] : $n . ' made and sent to Meta'));
        }
        setting_set($pdo, 'wa_ru_fail', json_encode((object)$fail));
    } catch (Throwable $e) { $o['note'] = 'error: ' . mb_substr($e->getMessage(), 0, 120); }
    return $o;
}
/** How far the filling-up of ALL marketing messages is: [done, total] (remembered for 2 minutes). */
function wa_ru_backfill_counts(PDO $pdo): array
{
    $c = json_decode((string)setting_get($pdo, 'wa_ru_bf', ''), true); if (is_array($c) && (int)($c['at'] ?? 0) > time() - 120) return $c;
    $want = wa_ru_want($pdo); $o = ['done' => 0, 'total' => 0, 'want' => $want, 'at' => time()];
    try { $__d = 0; $__fc = wa_ru_fam_counts($pdo, date('Y-m-d H:i:s', time() - 14 * 86400)); foreach ($__fc as $__x) if ($__x[0] >= $want || $__x[1] >= $want * 2) $__d++; $o['total'] = count($__fc); $o['done'] = $__d;   // ⚡ same two numbers from grouped counts
        try { setting_set($pdo, 'wa_ru_bf', json_encode($o)); } catch (Throwable $e) { } return $o; } catch (Throwable $e) { }   // a database error: the old query below
    try {
        $q = $pdo->prepare("SELECT COUNT(*) AS n, SUM(x.have >= ? OR x.total_made >= ?) AS d FROM (SELECT (SELECT COUNT(*) FROM wa_templates u WHERE u.category = 'UTILITY' AND u.relabelled_at IS NULL AND u.family_id = COALESCE(NULLIF(t.family_id, 0), t.id) AND (NOT EXISTS (SELECT 1 FROM wa_tpl_waba x WHERE x.tpl_id = u.id) OR EXISTS (SELECT 1 FROM wa_tpl_waba x2 WHERE x2.tpl_id = u.id AND x2.status IN ('APPROVED', 'PENDING', 'IN_APPEAL', 'ERROR')))) AS have, (SELECT COUNT(*) FROM wa_templates u2 WHERE u2.category = 'UTILITY' AND u2.family_id = COALESCE(NULLIF(t.family_id, 0), t.id)) AS total_made FROM wa_templates t
            WHERE " . wa_ru_mkt_where() . ") x");
        $q->execute([$want, $want * 2, date('Y-m-d H:i:s', time() - 14 * 86400)]); $r = $q->fetch(); $o['total'] = (int)$r['n']; $o['done'] = (int)$r['d'];
    } catch (Throwable $e) { }
    try { setting_set($pdo, 'wa_ru_bf', json_encode($o)); } catch (Throwable $e) { }
    return $o;
}
/** A utility message that FAILED (not delivered by Meta) is tried once more from a DIFFERENT number (never one that is resting, High / Medium quality only). If that fails too, it is left. */
function wa_ru_retry_tick(PDO $pdo, int $nowTs, int &$left, float $t0): array
{
    $o = ['sent' => 0, 'failed' => 0];
    if ($left <= 0) return $o;
    try {
        $never = implode(',', array_diff(defined('WA_REC_NEVER') ? WA_REC_NEVER : [0], WA_RU_MARKETING_ONLY)) ?: '0';
        $q = $pdo->prepare("SELECT l.item_id, l.camp_id, l.phone, l.number_id, l.tpl_id, l.kind, l.vars_json, l.first_code, l.err_code AS uerr FROM wa_ru_log l LEFT JOIN wa_messages m ON m.wamid = l.wamid AND l.wamid <> ''
            WHERE l.attempt = 1 AND l.at <= ? AND l.at >= ? AND (l.ok = 0 OR m.status = 'failed') AND l.err_code NOT IN ($never) AND l.vars_json IS NOT NULL AND NOT EXISTS (SELECT 1 FROM wa_ru_log l2 WHERE l2.item_id = l.item_id AND l2.attempt = 2) ORDER BY l.id LIMIT 60");
        $q->execute([date('Y-m-d H:i:s', $nowTs - 1800), date('Y-m-d H:i:s', $nowTs - 8 * 3600)]); $rows = $q->fetchAll(); if (!$rows) return $o;
        $rest = wa_ru_numbers($pdo, $nowTs, false); $cache = [];
        /* owner 22 Nov 2026: "if a utility message fails with a small error, make / pick another utility message and send it, no permission needed": when the failed message itself is the problem (Meta paused it, wrong blanks, not found ...) the second try goes out with ANOTHER approved utility message */
        $tpp = json_decode((string)setting_get($pdo, 'wa_ru_tpl_pause', ''), true); $tpp = is_array($tpp) ? array_filter($tpp, fn($u) => (int)$u > $nowTs) : []; $tplErr = [132000, 132001, 132005, 132007, 132012, 132015, 132016, 131009]; $poolAlt = null; $cfgR = wa_ru_cfg($pdo); $rotR = 0;
        foreach ($rows as $r) {
            if ($left <= 0 || microtime(true) - $t0 > 40) break;
            if (wa_ru_lineup($pdo, [(string)$r['phone']])) continue;   // in a campaign line-up: the campaign goes first
            $ct = wa_contact($pdo, (string)$r['phone']); if (!$ct || (int)($ct['optout'] ?? 0) === 1) continue;
            $tid = (int)$r['tpl_id']; $vars = json_decode((string)$r['vars_json'], true); if (!is_array($vars)) continue; $kindR = (string)$r['kind'];
            if (isset($tpp[$tid]) || in_array((int)$r['uerr'], $tplErr, true)) {
                try { if ($poolAlt === null) { $poolAlt = array_values(array_filter(wa_ru_pool($pdo), fn($z) => !isset($tpp[(int)($z['id'] ?? 0)]))); }
                    $pa = array_values(array_filter($poolAlt, fn($z) => (int)($z['id'] ?? 0) !== $tid)); $pk = $pa ? wa_util_pick($pdo, $pa, ['phone' => (string)$r['phone'], 'name' => (string)($ct['name'] ?? ''), 'optout' => 0, 'last_in_at' => $ct['last_in_at'] ?? null], $cfgR['ord_days'], $nowTs, ++$rotR, $cfgR['ask_days'], true) : null; } catch (Throwable $e) { $pk = null; }
                if (!$pk) continue; $tid = (int)$pk['t']['id']; $vars = $pk['vars']; $kindR = (string)$pk['kind']; if (!array_key_exists($tid, $cache)) $cache[$tid] = wa_ru_tpl_ctx($pdo, $pk['t']);
            } elseif (!array_key_exists($tid, $cache)) { $tp = function_exists('wa_camp_tpl') ? wa_camp_tpl($pdo, $tid, true, 0) : null; $cache[$tid] = $tp ? wa_ru_tpl_ctx($pdo, $tp) : [null, null]; }
            [$tUse, $ctx] = $cache[$tid]; if (!$tUse || !$ctx) continue;
            $cand = array_filter($ctx['nums'], fn($x) => $x['left'] > 0 && (int)$x['id'] !== (int)$r['number_id'] && empty($rest[(int)$x['id']]['rest_until']) && in_array(($x['q'] ?? ''), ['GREEN', 'YELLOW'], true));
            if (!$cand) continue; $hi = array_filter($cand, fn($x) => ($x['q'] ?? '') === 'GREEN'); $cand = $hi ?: $cand;
            uasort($cand, fn($x, $y) => ($x['used'] / max(1, $x['cap'])) <=> ($y['used'] / max(1, $y['cap']))); $num = reset($cand); $nid = (int)$num['id']; $tSend = $num['tm'] ?? $tUse;
            [$ok, $rr, $ecs] = wa_send_tpl_one($pdo, ['phone' => (string)$r['phone'], 'wa_id' => (string)($ct['wa_id'] ?? ''), 'camp_optout' => (int)($ct['camp_optout'] ?? 0)], $tSend, $num, $vars, 'recover');
            try { $pdo->prepare("INSERT IGNORE INTO wa_ru_log (camp_id, item_id, phone, kind, number_id, tpl_id, wamid, ok, err_code, first_code, err, at, attempt, vars_json) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 2, ?)")
                ->execute([(int)$r['camp_id'], (int)$r['item_id'], (string)$r['phone'], $kindR, $nid, (int)$tSend['id'], $ok ? (string)$rr : '', $ok ? 1 : 0, $ok ? 0 : (int)$ecs, (int)$r['first_code'], $ok ? '' : mb_substr((string)$rr, 0, 190), date('Y-m-d H:i:s', $nowTs), json_encode($vars, JSON_UNESCAPED_UNICODE)]); } catch (Throwable $e) { }
            $ctx['nums'][$nid]['left']--; $ctx['nums'][$nid]['used']++; $ctx['port_left']--; $cache[$tid][1] = $ctx; $left--;
            if ($ok) $o['sent']++; else $o['failed']++;
        }
    } catch (Throwable $e) { }
    return $o;
}

/** ♻ Approved utility versions made for ANY marketing message (the newest $limit that no campaign has used up): they say "thanks for asking about {{perfume}} …" without an offer, so they fit any campaign.
 *  Same shape as wa_util_usable() (approved on a WhatsApp account, examples with the variable labels). Remembered for the request. */
function wa_ru_global_usable(PDO $pdo, int $limit = 12): array
{
    static $memo = null; if ($memo !== null) return array_slice($memo, 0, $limit);
    wa_ru_load_util($pdo); $o = [];
    try {
        $q = $pdo->query("SELECT t.id, t.examples FROM wa_templates t WHERE t.category = 'UTILITY' AND t.name LIKE 'util\\_%' AND t.relabelled_at IS NULL AND (t.category_now IS NULL OR t.category_now = '' OR t.category_now <> 'MARKETING')
            AND EXISTS (SELECT 1 FROM wa_tpl_waba w WHERE w.tpl_id = t.id AND w.status = 'APPROVED') ORDER BY t.id DESC LIMIT 40");
        foreach ($q->fetchAll() as $r) { if (count($o) >= 12) break; $t = function_exists('wa_camp_tpl') ? wa_camp_tpl($pdo, (int)$r['id'], true, 0) : null; if (!$t || empty($t['ok_wabas'])) continue;
            if (!is_array($t['examples'] ?? null)) $t['examples'] = json_decode((string)($r['examples'] ?? ''), true) ?: []; $o[] = $t; }
    } catch (Throwable $e) { }
    $memo = $o; return array_slice($o, 0, $limit);
}
/** One round (≤ 40 s) of the utility follow-up for failed marketing messages. */
/** One-time resets that must run even while Module B is paused (they were inside the making round, which is never reached while paused: the pause could not be cleared). */
function wa_ru_reset_once(PDO $pdo): void
{
    try { if ((string)setting_get($pdo, 'wa_ru_got_on_2311', '') === '') { setting_set($pdo, 'wa_ru_got_sql', '1'); setting_set($pdo, 'wa_ru_got_on_2311', '1'); } } catch (Throwable $e) { }   /* 23 Nov: the 'already delivered today' filter was switched off by its own 4-second guard; it is a derived-table join now, switched on again once */
    try { if ((string)setting_get($pdo, 'wa_open11b_2211', '') === '') {   /* owner 22 Nov 2026: "open number 11 if you want" - the same opening as in wa_more_tables, done here too because this runs every minute (the first one did not take effect after the deploy): campaigns on, hold off, slow start 250 a day */
            $pdo->exec("UPDATE wa_numbers SET `hold` = 0, camp_ok = 1, tier_manual = 250 WHERE phone_id = '1561947433664883'"); setting_set($pdo, 'wa_open11b_2211', '1'); setting_set($pdo, 'wa_open11_2211', '1'); try { wa_log($pdo, 'campaign', true, 'Number 11 is opened for campaigns (owner, 22 Nov 2026): slow start of 250 a day'); } catch (Throwable $e) { }
        } } catch (Throwable $e) { }
    try { if ((string)setting_get($pdo, 'wa_ru_ladder4_1430', '') !== '1') {   // owner 19 Nov 2026 (14:30): the ladder is 4 / 8 / 12 / 24 hours; the 8-hour stop that is running now counts as step 2, so the next stop is 12 hours, then 24
            setting_set($pdo, 'wa_ru_ladder4_1430', '1'); if ((int)setting_get($pdo, 'wa_ru_spam_n', '0') < 2) setting_set($pdo, 'wa_ru_spam_n', '2');
        } } catch (Throwable $e) { }
    try { if ((string)setting_get($pdo, 'wa_ru_stop8_1330', '') !== '1') {   // owner 19 Nov 2026 (13:30): Module B stops now for 8 hours (first step of the 8 / 12 / 24 hour ladder), then restarts at the base speed
            setting_set($pdo, 'wa_ru_stop8_1330', '1'); $t8 = time(); $u8 = $t8 + 8 * 3600; $b8 = max(10, (int)setting_get($pdo, 'wa_ru_ramp_base', '200') ?: 200);
            setting_set($pdo, 'wa_ru_pause_until', (string)$u8); setting_set($pdo, 'wa_ru_ramp_hold', (string)$u8); setting_set($pdo, 'wa_ru_ramp_at', (string)$u8); setting_set($pdo, 'wa_ru_brake_since', (string)$t8); setting_set($pdo, 'wa_ru_hourly', (string)$b8); setting_set($pdo, 'wa_ru_spam_n', '1'); setting_set($pdo, 'wa_ru_spam_last', (string)$t8);
            if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, 'Utility follow-up (Module B) stopped for 8 hours (owner order; next stops: 12 hours, then 24 hours)');
        } } catch (Throwable $e) { }
    try { if ((string)setting_get($pdo, 'wa_ru_hold260', '') !== '1') {   // owner 19 Nov 2026 (02:50): Module B stays at 260 while Meta's spam flag is on (9 of 10 on Module B, marketing flags came back); no climbing, and no extra sending for the delivered share. Growth to 280, 300 … comes later, step by step, when everything runs well
            setting_set($pdo, 'wa_ru_hold260', '1'); setting_set($pdo, 'wa_ru_ramp_max', '260'); setting_set($pdo, 'wa_ru_cap_on', '0');
            if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, 'Utility follow-up (Module B) held at 260 an hour while the Meta spam flag is on');
        } } catch (Throwable $e) { }
    try { if ((string)setting_get($pdo, 'wa_ru_to320', '') !== '1') {   /* owner 19 Nov 2026 (23:05): Module B is counted separately from the 700 utility limit; the top goes 260 -> 300 -> 320 and the speed is looked at every 10 minutes (+20 each time while it runs well) */
            setting_set($pdo, 'wa_ru_to320', '1'); setting_set($pdo, 'wa_ru_ramp_max', '320'); setting_set($pdo, 'wa_ru_ramp_every', '600'); setting_set($pdo, 'wa_ru_ramp_step', '20');
            if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, 'Utility follow-up (Module B): looked at every 10 minutes, +20 each time while it runs well, up to 320 an hour (owner)');
        } } catch (Throwable $e) { }
    try { if ((string)setting_get($pdo, 'wa_ru_grid30', '') !== '1') {   /* owner 19 Nov 2026 (23:20): Module B in steps of 10 minutes: 30, 40, 50, 60 messages per 10 minutes = 180, 240, 300, 360 an hour; a look every 10 minutes; when failures start to rise it stays where it is, a second bad look in a row sends it back to 30 */
            $c0 = (int)setting_get($pdo, 'wa_ru_hourly', '260'); $g0 = max(180, min(350, $c0));   /* it starts from where it is now (owner: 260), no cut */
            setting_set($pdo, 'wa_ru_grid30', '1'); setting_set($pdo, 'wa_ru_ramp_base', '180'); setting_set($pdo, 'wa_ru_ramp_step', '60'); setting_set($pdo, 'wa_ru_ramp_max', '350'); setting_set($pdo, 'wa_ru_ramp_every', '600'); setting_set($pdo, 'wa_ru_hourly', (string)$g0); setting_set($pdo, 'wa_ru_ramp_at', (string)time()); setting_set($pdo, 'wa_ru_freeze_n', '0');
            if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, 'Utility follow-up (Module B): steps of steps 180 / 240 / 300 / 350 an hour (' . $g0 . ' an hour now, it goes on from there), a look every 10 minutes; rising failures hold it, a second bad look sends it back to 30 (owner)');
        } } catch (Throwable $e) { }
    try { if ((string)setting_get($pdo, 'wa_ru_to510', '') !== '1') {   /* owner 19 Nov 2026 (00:55): above 350 the next levels 410, 450, 510 come one by one, each after 2 good hours */
            setting_set($pdo, 'wa_ru_to510', '1'); setting_set($pdo, 'wa_ru_ramp_max', '510');
            if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, 'Utility follow-up (Module B): above 350 the levels 410, 450, 510 an hour follow, each after 2 good hours (owner)');
        } } catch (Throwable $e) { }
    try { if ((string)setting_get($pdo, 'wa_ru_l100', '') !== '1') {   /* owner 20 Nov 2026 (06:30): per 10 minutes 40, 50, 60 ... up to 100; floor 60 (360 an hour); after a bad stretch it restarts from 60 */
            setting_set($pdo, 'wa_ru_l100', '1'); setting_set($pdo, 'wa_ru_ramp_base', '360'); setting_set($pdo, 'wa_ru_ramp_max', '600'); setting_set($pdo, 'wa_ru_ramp_at', (string)time()); setting_set($pdo, 'wa_ru_freeze_n', '0');
            if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, 'Utility follow-up (Module B): ladder per 10 minutes 40, 50, 60 ... 100 (240 to 600 an hour), floor 60 (360 an hour), now ' . setting_get($pdo, 'wa_ru_hourly', '360') . ' an hour (owner)');
        } } catch (Throwable $e) { }
    try { if ((string)setting_get($pdo, 'wa_ru_l700', '') !== '1') {   /* owner 20 Nov 2026 (15:20): Module B slots 550 / 600 / 700 an hour: floor 550, top 700 (never 800), now 600 */
            setting_set($pdo, 'wa_ru_l700', '1'); setting_set($pdo, 'wa_ru_ramp_base', '550'); setting_set($pdo, 'wa_ru_ramp_max', '700'); setting_set($pdo, 'wa_ru_hourly', '600'); setting_set($pdo, 'wa_ru_ramp_at', (string)time()); setting_set($pdo, 'wa_ru_freeze_n', '0');
            if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, 'Utility follow-up (Module B): slots 550 / 600 / 700 an hour (floor 550, top 700), now 600 an hour (owner)');
        } } catch (Throwable $e) { }
    try { if ((string)setting_get($pdo, 'wa_ru_l1000', '') !== '1') {   /* owner 20 Nov 2026 (18:55): Module B 700 -> 800 -> 900 -> 1,000, two hours at each level (failed under 2%, delivered 85%+); the first two hours at 700 start now */
            setting_set($pdo, 'wa_ru_l1000', '1'); setting_set($pdo, 'wa_ru_ramp_max', '1000'); setting_set($pdo, 'wa_ru_lvl_at', (string)time());
            if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, 'Utility follow-up (Module B): ladder up to 1,000 an hour (owner): 700 now, then 800 / 900 / 1,000, two hours at each level while failed stays under 2% and delivered 85% or more');
        } } catch (Throwable $e) { }
    try { if ((string)setting_get($pdo, 'wa_ru_to1000_2111', '') !== '1') {   /* owner 21 Nov 2026 (03:50 IST): Module B runs at 1,000 an hour now; the ladder is 500 -> 600 -> 700 -> 800 -> 900 -> 1,000, ONE hour at each level (a bad stretch restarts from the 500 floor) */
            setting_set($pdo, 'wa_ru_to1000_2111', '1'); setting_set($pdo, 'wa_ru_ramp_base', '500'); setting_set($pdo, 'wa_ru_ramp_max', '1000'); setting_set($pdo, 'wa_ru_hourly', '1000'); setting_set($pdo, 'wa_ru_ramp_at', (string)time()); setting_set($pdo, 'wa_ru_lvl_at', (string)time()); setting_set($pdo, 'wa_ru_freeze_n', '0');
            if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, 'Utility follow-up (Module B): 1,000 an hour now (owner); ladder after a bad stretch 500 / 600 / 700 / 800 / 900 / 1,000, one hour at each level');
        } } catch (Throwable $e) { }
    try { if ((string)setting_get($pdo, 'wa_ru_to1200_2111', '') !== '1') {   /* owner 21 Nov 2026 (10:40 IST): Module B up to 1,200 an hour: 1,000 -> 1,100 -> 1,200, one hour at each level (failed under 2%, delivered 85%+); the first step may come at the next look because 1,000 has run well for hours */
            setting_set($pdo, 'wa_ru_to1200_2111', '1'); setting_set($pdo, 'wa_ru_ramp_max', '1200'); setting_set($pdo, 'wa_ru_lvl_at', (string)(time() - 3600)); setting_set($pdo, 'wa_ru_freeze_n', '0');
            if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, 'Utility follow-up (Module B): ceiling 1,200 an hour (owner): 1,000 now, then 1,100 and 1,200, one hour at each level while failed stays under 2% and delivered 85% or more');
        } } catch (Throwable $e) { }
    try { if ((string)setting_get($pdo, 'wa_ru_to1500_2111', '') !== '1') {   /* owner 21 Nov 2026 (17:05 IST): Module B ceiling 1,500 an hour: 1,200 -> 1,300 -> 1,400 -> 1,500, one hour at each level (failed under 2%, delivered 85%+) */
            setting_set($pdo, 'wa_ru_to1500_2111', '1'); setting_set($pdo, 'wa_ru_ramp_max', '1500'); setting_set($pdo, 'wa_ru_freeze_n', '0');
            if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, 'Utility follow-up (Module B): ceiling 1,500 an hour (owner): 1,200 now, then 1,300 / 1,400 / 1,500, one hour at each level while failed stays under 2% and delivered 85% or more');
        } } catch (Throwable $e) { }
    try { if ((string)setting_get($pdo, 'wa_ru_now1500_2111', '') !== '1') {   /* owner 21 Nov 2026 (18:05 IST): Module B speed straight to 1,500 an hour now (no waiting at 1,400) */
            setting_set($pdo, 'wa_ru_now1500_2111', '1'); setting_set($pdo, 'wa_ru_ramp_max', '1500'); setting_set($pdo, 'wa_ru_hourly', '1500'); setting_set($pdo, 'wa_ru_lvl_at', (string)time()); setting_set($pdo, 'wa_ru_freeze_n', '0');
            if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, 'Utility follow-up (Module B): speed set to 1,500 an hour now (owner)');
        } } catch (Throwable $e) { }
    try { if ((string)setting_get($pdo, 'wa_ru_now1700_2111', '') !== '1') {   /* owner 21 Nov 2026 (21:00 IST): Module B maximum 1,700 an hour (the pool decides the real speed) */
            setting_set($pdo, 'wa_ru_now1700_2111', '1'); setting_set($pdo, 'wa_ru_ramp_max', '1700'); setting_set($pdo, 'wa_ru_hourly', '1700'); setting_set($pdo, 'wa_ru_lvl_at', (string)time()); setting_set($pdo, 'wa_ru_freeze_n', '0');
            if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, 'Utility follow-up (Module B): the maximum is now 1,700 an hour (owner); the real speed follows the people still to reach');
        } } catch (Throwable $e) { }
    try { if ((string)setting_get($pdo, 'wa_ru_to2000_2311', '') !== '1') {   /* owner 23 Nov 2026 (night): Module B maximum 2,000 an hour (was 1,700); it still starts low and the pool decides the real speed */
            setting_set($pdo, 'wa_ru_to2000_2311', '1'); setting_set($pdo, 'wa_ru_ramp_max', '2000');
            if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, 'Utility follow-up (Module B): the maximum is now 2,000 an hour (owner)');
        } } catch (Throwable $e) { }
    try { if ((string)setting_get($pdo, 'wa_ru_to4000_2411', '') !== '1') {   /* owner 24 Nov 2026: Module B maximum doubled, 2,000 -> 4,000 an hour; it climbs by the same good-delivery rules, the pool decides the real speed */
            setting_set($pdo, 'wa_ru_to4000_2411', '1'); setting_set($pdo, 'wa_ru_ramp_max', '4000');
            if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, 'Utility follow-up (Module B): the maximum is now 4,000 an hour (owner)');
        } } catch (Throwable $e) { }
    try { if ((string)setting_get($pdo, 'wa_ru_base260', '') !== '1') {   /* owner 20 Nov 2026 (02:00): Module B must not run at 180; the floor is 260 an hour (it starts again from 260 after a bad stretch, never lower) */
            setting_set($pdo, 'wa_ru_base260', '1'); setting_set($pdo, 'wa_ru_ramp_base', '260'); if ((int)setting_get($pdo, 'wa_ru_hourly', '260') < 260) setting_set($pdo, 'wa_ru_hourly', '260'); setting_set($pdo, 'wa_ru_ramp_at', (string)time()); setting_set($pdo, 'wa_ru_freeze_n', '0');
            if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, 'Utility follow-up (Module B): the floor is now 260 an hour (it never goes lower), it runs at ' . setting_get($pdo, 'wa_ru_hourly', '260') . ' now (owner)');
        } } catch (Throwable $e) { }
    try { if ((string)setting_get($pdo, 'wa_trim_517_518', '') !== '1') {   // owner 18 Nov 2026: Meta paused #517 / #518 as spam (131048). Fewer people: only those who were REACHED (a delivered message) in the last 30 days stay; the others are held back (they can be sent later with "Send to skipped"). The campaigns start again by themselves at 10:00, the start of the business day.
            setting_set($pdo, 'wa_trim_517_518', '1');
            $n = (int)$pdo->exec("UPDATE wa_camp_items i SET i.status = 'skipped', i.err = 'Held back: not reached in the last 30 days (Meta spam flag)', i.err_code = 0 WHERE i.camp_id IN (517, 518) AND i.status = 'queued' AND NOT EXISTS (SELECT 1 FROM wa_messages m WHERE m.phone COLLATE utf8mb4_unicode_ci = i.phone COLLATE utf8mb4_unicode_ci AND m.dir = 'out' AND m.status IN ('delivered', 'read') AND m.ts >= DATE_SUB(NOW(), INTERVAL 30 DAY))");
            $at = date('Y-m-d 10:00:00'); if (date('G') >= 10) $at = date('Y-m-d 10:00:00', time() + 86400);
            $pdo->prepare("UPDATE wa_campaigns SET status = 'scheduled', start_at = ?, finished_at = NULL, note = 'Audience cut to the people reached in the last 30 days after Meta flagged spam — starts again at 10:00.' WHERE id IN (517, 518) AND status = 'paused'")->execute([$at]);
            if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, '#517 / #518: ' . $n . ' people held back (not reached in 30 days); the campaigns start again at ' . $at);
        } } catch (Throwable $e) { }
    try { if ((string)setting_get($pdo, 'wa_start_517_518_9', '') !== '1') {   // owner 18 Nov 2026: #517 / #518 start at 09:00 instead of 10:00 (only while they are still scheduled; the Meta spam stop pauses them again by itself if the flag is still on)
            setting_set($pdo, 'wa_start_517_518_9', '1');
            $at9 = date('Y-m-d 09:00:00'); if ((int)date('G') >= 9) $at9 = date('Y-m-d 09:00:00', time() + 86400);
            $pdo->prepare("UPDATE wa_campaigns SET start_at = ?, note = 'Audience cut to the people reached in the last 30 days after Meta flagged spam — starts at 9:00.' WHERE id IN (517, 518) AND status = 'scheduled'")->execute([$at9]);
            if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, '#517 / #518 now start at ' . $at9);
        } } catch (Throwable $e) { }
    try { if ((string)setting_get($pdo, 'wa_swap_517_518', '') !== '1' && function_exists('wa_camp_tpl')) {   // owner 18 Nov 2026: #517 / #518 get another approved message (the best delivering ones of the last 14 days: post_diwali_v2 50 %, long_time_no_see_v2 35 %, ml_wise_v2 34 %, ml_wise_v3 29 %), only while they are still scheduled / paused; the people stay the same
            setting_set($pdo, 'wa_swap_517_518', '1');
            foreach ([517, 518] as $cid) {
                $cr = $pdo->query("SELECT id, tpl_id, media_lib_id, status FROM wa_campaigns WHERE id = " . (int)$cid)->fetch(PDO::FETCH_ASSOC);
                if (!$cr || !in_array($cr['status'], ['scheduled', 'paused'], true)) continue;
                foreach ([201, 59, 40, 58] as $nt) {
                    if ($nt === (int)$cr['tpl_id']) continue;
                    $t = wa_camp_tpl($pdo, $nt, true, (int)$cr['media_lib_id']);
                    if (!$t || (int)($t['nvars'] ?? 0) > 1) continue;
                    $pdo->prepare("UPDATE wa_campaigns SET tpl_id = ? WHERE id = ? AND status IN ('scheduled', 'paused')")->execute([$nt, $cid]);
                    if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, '#' . $cid . ' message changed to ' . (string)($t['name'] ?? $nt) . ' (best delivering approved message)');
                    break;
                }
            }
        } } catch (Throwable $e) { }
    try { if ((string)setting_get($pdo, 'wa_ru_from17', '') !== '1') { setting_set($pdo, 'wa_ru_from', '2026-11-17 00:00:00'); setting_set($pdo, 'wa_ru_cursor', '0'); setting_set($pdo, 'wa_ru_hourly', '150'); setting_set($pdo, 'wa_ru_ramp_base', '150'); setting_set($pdo, 'wa_ru_ramp_good', '150'); setting_set($pdo, 'wa_ru_ramp_at', (string)time()); setting_set($pdo, 'wa_ru_from17', '1');
            if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, 'Utility follow-up (Module B): 150 an hour, and the failed people of all campaigns since 17 Nov 00:00 get it automatically (owner, 18 Nov 2026)'); } } catch (Throwable $e) { }
    try { if ((string)setting_get($pdo, 'wa_ru_ramp100', '') !== '1') { setting_set($pdo, 'wa_ru_hourly', '100'); setting_set($pdo, 'wa_ru_ramp_base', '100'); setting_set($pdo, 'wa_ru_ramp_step', '50'); setting_set($pdo, 'wa_ru_ramp_good', '100'); setting_set($pdo, 'wa_ru_ramp_hold', '0'); setting_set($pdo, 'wa_ru_ramp_at', (string)time()); setting_set($pdo, 'wa_ru_ramp100', '1'); } } catch (Throwable $e) { }   // owner 18 Nov 2026: Module B starts at 100 and grows 100 → 150 → 200 … by itself while it runs well; failures stop it for 4 hours and it starts again at 100
    try { if ((string)setting_get($pdo, 'wa_ru_brake2h', '') !== '1') { $bs = (int)setting_get($pdo, 'wa_ru_brake_since', '0'); $pu = (int)setting_get($pdo, 'wa_ru_pause_until', '0'); $nu = $bs + 2 * 3600;   // the failure stop that is running now (since 20:51 IST) becomes 2 hours instead of 4 (owner 18 Nov 2026)
        if ($bs > 0 && $pu > time() && $pu - $bs === 4 * 3600 && (int)setting_get($pdo, 'wa_ru_ramp_hold', '0') === $pu) { $nu = max($nu, time()); setting_set($pdo, 'wa_ru_pause_until', (string)$nu); setting_set($pdo, 'wa_ru_ramp_hold', (string)$nu); setting_set($pdo, 'wa_ru_ramp_at', (string)$nu); if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, 'Utility follow-up (Module B): the stop after failures is now 2 hours (owner), it restarts at ' . date('H:i', $nu)); }
        setting_set($pdo, 'wa_ru_brake2h', '1'); } } catch (Throwable $e) { }
    try { if ((string)setting_get($pdo, 'wa_ru_ladder200', '') !== '1') {   // owner 19 Nov 2026 (00:50): the ladder is now 200 -> 250 -> 300 (floor 200, step 50, up to 300); the speed goes to 200 now and the next step needs one good hour from now
        setting_set($pdo, 'wa_ru_ramp_base', '200'); setting_set($pdo, 'wa_ru_ramp_step', '50'); setting_set($pdo, 'wa_ru_ramp_max', '300'); if ((int)setting_get($pdo, 'wa_ru_hourly', '100') < 200) setting_set($pdo, 'wa_ru_hourly', '200'); setting_set($pdo, 'wa_ru_ramp_at', (string)time()); setting_set($pdo, 'wa_ru_ladder200', '1');
        if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, 'Utility follow-up (Module B): the speed ladder is now 200 -> 250 -> 300 an hour (floor 200, up to 300), now at ' . setting_get($pdo, 'wa_ru_hourly', '200')); } } catch (Throwable $e) { }
    try { if ((string)setting_get($pdo, 'wa_ru_fast20', '') !== '1') {   // owner 19 Nov 2026 (01:00): ladder 200 -> 400, +20 every 20 minutes (200, 220, 240, 260 …), after a failure two-and-a-bit steps down (100 below, never under 200)
        setting_set($pdo, 'wa_ru_ramp_base', '200'); setting_set($pdo, 'wa_ru_ramp_step', '20'); setting_set($pdo, 'wa_ru_ramp_every', '1200'); setting_set($pdo, 'wa_ru_ramp_max', '400'); setting_set($pdo, 'wa_ru_ramp_drop', '100'); setting_set($pdo, 'wa_ru_fast20', '1');
        if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, 'Utility follow-up (Module B): the speed now grows by 20 every 20 minutes from 200 up to 400; after a failure it goes 100 lower (not under 200)'); } } catch (Throwable $e) { }
    try { if ((string)setting_get($pdo, 'wa_ru_calm', '') !== '1') { setting_set($pdo, 'wa_ru_hourly', '30000'); setting_set($pdo, 'wa_ru_parallel', '30'); setting_set($pdo, 'wa_ru_calm', '1'); } } catch (Throwable $e) { }   // owner 18 Nov 2026 gave Module B's pace to Claude: about 500 a minute (30,000 an hour, 30 at a time) — at 2,000 a minute a template Meta paused made 1,700 refusals per 5 minutes and Meta flagged the numbers for spam; the brakes (refused / failed 60 %, number rest, 131048 six-hour pause, 132015 template skip) stay
    try { if ((string)setting_get($pdo, 'wa_ru_calm2', '') !== '1') { setting_set($pdo, 'wa_ru_hourly', '12000'); setting_set($pdo, 'wa_ru_parallel', '15'); setting_set($pdo, 'wa_ru_calm2', '1'); } } catch (Throwable $e) { }   // owner 18 Nov 2026: Module B even calmer after Meta's spam flag hit it at 06:15: about 200 a minute (12,000 an hour, 15 at a time)
    try { if ((string)setting_get($pdo, 'wa_ru_calm3', '') !== '1') { setting_set($pdo, 'wa_ru_hourly', '360'); setting_set($pdo, 'wa_ru_parallel', '5'); setting_set($pdo, 'wa_ru_pause_until', (string)(time() + 12 * 3600)); setting_set($pdo, 'wa_ru_calm3', '1'); if (function_exists('wa_log')) wa_log($pdo, 'campaign', false, 'Utility follow-up (Module B) paused for 12 hours, then only 360 messages an hour = 6 a minute (owner, 18 Nov 2026: Meta spam flag 131048 on all numbers)'); } } catch (Throwable $e) { }   // owner 18 Nov 2026: Module B stops for 12 hours and afterwards sends only 360 an hour (6 a minute), 5 at a time
    try { if ((string)setting_get($pdo, 'wa_ru_calm4', '') !== '1') { setting_set($pdo, 'wa_ru_hourly', '100'); setting_set($pdo, 'wa_ru_parallel', '5'); setting_set($pdo, 'wa_ru_pause_until', '0'); setting_set($pdo, 'wa_ru_brake_since', (string)time()); setting_set($pdo, 'wa_ru_calm4', '1'); if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, 'Utility follow-up (Module B) started again: only 100 messages an hour (owner, 18 Nov 2026); the spam brakes count only from now on'); } } catch (Throwable $e) { }   // owner 18 Nov 2026: Module B runs again right away, 100 an hour, 5 at a time; the 6-hour spam stop / 60 % brake / number rest stay and count only what is sent from now on
    try { if ((string)setting_get($pdo, 'wa_dq_nolimit', '') !== '1') { foreach (['wa_dq_daily' => '1000000', 'wa_dq_budget' => '0', 'wa_dq_auto' => '0', 'wa_dq_hourly' => '60000', 'wa_dq_pace' => '0', 'wa_dq_daily_auto' => '0', 'wa_dq_stat' => ''] as $k => $v) setting_set($pdo, $k, $v); setting_set($pdo, 'wa_dq_nolimit', '1'); } } catch (Throwable $e) { }   // owner 18 Nov 2026: the shared marketing plan has no day number, no money limit, no even-pace brake and the hour number at its top (60,000); Meta's own limit per number (3,00,000) and a number that is off / Low quality still decide
    try { if ((string)setting_get($pdo, 'wa_ru_held_off2', '') !== '1') { setting_set($pdo, 'wa_ru_pause_until', '0'); setting_set($pdo, 'wa_ru_rest', '{}'); setting_set($pdo, 'wa_ru_brake_since', (string)time()); setting_set($pdo, 'wa_ru_cursor', '0'); setting_set($pdo, 'wa_ru_held_off2', '1'); } } catch (Throwable $e) { }   // owner 17 Nov 2026: the pause caused by the held people's failures is cleared; the failure brake counts only messages sent from now on
}
/**
 * Module B ramp (owner idea, 18 Nov 2026): it starts at 100 an hour; every good hour it grows by 50 (100 → 150 → 200 … up to 600 an hour); when failures start it STOPS for 2 hours (4 hours for Meta's spam flag) and then starts again at 100 and grows again.
 * Good hour = the limit is really used (60%+ of it sent), 5% or fewer failed, 70%+ delivered (a message that is only 'sent' is not a failure; only messages 15-65 minutes old, their receipts have come). Failures = 10%+ failed (20+ messages) or a Meta spam flag (131048).
 * Looked at most once in 10 minutes. Settings: wa_ru_ramp_on (1) · wa_ru_ramp_base 100 · wa_ru_ramp_step 50 · wa_ru_ramp_max 600 · wa_ru_ramp_at (last change) · wa_ru_ramp_hold.
 */
/** 🪜 owner 19 Nov 2026 (13:30): after a Meta spam flag (131048) the stop of Module B grows with every repeat: first 4 hours, then 8, then 12, then 24 hours (and 24 hours for every further one; owner, 19 Nov 2026, 14:30). Marketing (module A) is not touched by these stops. After 3 calm days the ladder starts again at 4 hours. Returns the hours for THIS stop and moves the ladder one step up. */
function wa_ru_spam_hours(PDO $pdo, int $now): int
{
    $n = 0; try { $n = (int)setting_get($pdo, 'wa_ru_spam_n', '0'); $last = (int)setting_get($pdo, 'wa_ru_spam_last', '0'); if ($last > 0 && $now - $last > 3 * 86400) $n = 0;
        $h = $n <= 0 ? 4 : ($n === 1 ? 8 : ($n === 2 ? 12 : 24)); setting_set($pdo, 'wa_ru_spam_n', (string)($n + 1)); setting_set($pdo, 'wa_ru_spam_last', (string)$now); return $h; } catch (Throwable $e) { return 24; }
}
function wa_ru_ramp_back(PDO $pdo, string $why): void
{
    try { $base = max(10, (int)setting_get($pdo, 'wa_ru_ramp_base', '100') ?: 100); $cur = (int)setting_get($pdo, 'wa_ru_hourly', (string)$base); $now = time(); $hrs = $why === 'spam' ? wa_ru_spam_hours($pdo, $now) : 2; $until = $now + $hrs * 3600; $stp = max(10, (int)setting_get($pdo, 'wa_ru_ramp_step', '50') ?: 50); $drop = (int)setting_get($pdo, 'wa_ru_ramp_drop', '0'); if ($drop <= 0) $drop = 2 * $stp; $back = $why === 'spam' ? $base : max($base, $cur - $drop);   // owner 18 Nov 2026 (night): after failures it does not fall to the bottom — it restarts two steps below where it failed (failed at 300 → restarts at 200); the spam flag still goes back to the base   // owner 18 Nov 2026 (evening): the stop after failures is 2 hours (was 4); the Meta spam flag (131048) keeps its 4 hours
        setting_set($pdo, 'wa_ru_hourly', (string)$back); setting_set($pdo, 'wa_ru_pause_until', (string)$until); setting_set($pdo, 'wa_ru_ramp_hold', (string)$until); setting_set($pdo, 'wa_ru_ramp_at', (string)$until); setting_set($pdo, 'wa_ru_brake_since', (string)$now);
        if (function_exists('wa_log')) wa_log($pdo, 'campaign', false, 'Utility follow-up (Module B): ' . $cur . ' an hour → stopped for ' . $hrs . ' hours (' . ($why === 'spam' ? 'Meta spam flag' : 'failures started') . '), then it starts again at ' . $back . ' an hour'); } catch (Throwable $e) { }
}
function wa_ru_ramp(PDO $pdo, array $cfg): void
{
    try { if ((string)setting_get($pdo, 'wa_ru_ramp_on', '1') !== '1') return; $now = time();
        $every = (int)setting_get($pdo, 'wa_ru_ramp_every', '3600'); if ($every < 600 || $every > 3600) $every = 3600; if ((int)setting_get($pdo, 'wa_ru_ramp_chk', '0') > $now - ($every <= 600 ? 50 : ($every < 3600 ? 300 : 600))) return; setting_set($pdo, 'wa_ru_ramp_chk', (string)$now);   // owner 19 Nov 2026: with wa_ru_ramp_every (seconds, default one hour) the speed grows in small steps, e.g. +20 every 20 minutes
        $base = max(10, (int)setting_get($pdo, 'wa_ru_ramp_base', '100') ?: 100); $step = max(5, (int)setting_get($pdo, 'wa_ru_ramp_step', '50') ?: 50); $max = max($base, (int)setting_get($pdo, 'wa_ru_ramp_max', '600') ?: 600);
        $cur = (int)$cfg['hourly']; if ($cur > $max) { setting_set($pdo, 'wa_ru_hourly', (string)$max); return; }
        $since = max($now - 3900, (int)setting_get($pdo, 'wa_ru_brake_since', '0')); $q = $pdo->prepare("SELECT COUNT(*) AS n, SUM(r.ok = 0 OR m.status = 'failed') AS f, SUM(m.status IN ('delivered', 'read')) AS d FROM wa_ru_log r JOIN wa_templates tz ON tz.id = r.tpl_id AND tz.category = 'UTILITY' LEFT JOIN wa_messages m ON m.wamid = r.wamid AND r.wamid <> '' WHERE r.at >= ? AND r.at <= ?");   /* owner 26 Nov: only utility-category sends are judged (old marketing-category sends kept tripping the brake) */
        $q->execute([date('Y-m-d H:i:s', $since), date('Y-m-d H:i:s', $now - 900)]); $r = $q->fetch(); $n = (int)$r['n']; $f = (int)$r['f']; $d = (int)$r['d'];   // messages 15 minutes to 65 minutes old: their receipts have come
        if ($n >= 20 && $f / max(1, $n) >= 0.10) { wa_ru_ramp_back($pdo, 'fail'); return; }
        if ((int)setting_get($pdo, 'wa_ru_ramp_hold', '0') > $now) return;
        $rat = (int)setting_get($pdo, 'wa_ru_ramp_at', '0'); if ($rat === 0) { setting_set($pdo, 'wa_ru_ramp_at', (string)$now); return; }   // the first look only starts the hour
        if ($now - $rat < $every - ($every <= 600 ? 20 : 0)) return;   /* 10-minute looks: a look a few seconds early must not wait for the next look */
        $gn = $n; $gf = $f; $gd = $d; $need = (int)floor($cur * max(0.1, min(1.0, (float)setting_get($pdo, 'wa_ru_need_pct', '40') / 100)));
        if ($every < 3600) {   // short steps: judge only the messages sent since the last change (15 minutes to one step-length old), the limit used in proportion to the length of that look
            $gs = max($now - $every - 900, ($every <= 600 ? 0 : $rat), (int)setting_get($pdo, 'wa_ru_brake_since', '0'));   /* 10-minute looks: the receipts are 15 minutes late, so every look judges the messages 15 to 25 minutes old (not only those after the last change) */ $q2 = $pdo->prepare("SELECT COUNT(*) AS n, SUM(r.ok = 0 OR m.status = 'failed') AS f, SUM(m.status IN ('delivered', 'read')) AS d FROM wa_ru_log r JOIN wa_templates tz ON tz.id = r.tpl_id AND tz.category = 'UTILITY' LEFT JOIN wa_messages m ON m.wamid = r.wamid AND r.wamid <> '' WHERE r.at >= ? AND r.at <= ?");   /* owner 26 Nov: only utility-category sends are judged (old marketing-category sends kept tripping the brake) */
            $q2->execute([date('Y-m-d H:i:s', $gs), date('Y-m-d H:i:s', $now - 900)]); $r2 = $q2->fetch(); $gn = (int)$r2['n']; $gf = (int)$r2['f']; $gd = (int)$r2['d']; $span = max(600, ($now - 900) - $gs); $need = max(10, (int)floor($cur * max(0.1, min(1.0, (float)setting_get($pdo, 'wa_ru_need_pct', '40') / 100)) * $span / 3600)); }
        $dmin = $every < 3600 ? 0.5 : 0.7;   // at night many phones are off: a third of the messages stay 'sent' for a long time without any failure; for the small steps the delivered share needs to be 50% (failures still must be 5% or less and the 10% failure brake is unchanged)
        if ($every <= 600 && $gn >= max(10, (int)floor($need * 0.5)) && $gf / max(1, $gn) > 0.05) {   /* owner 20 Nov 2026 (02:30): a bad look is ONLY more than 5% failed; a low delivered share (phones off at night) just does not let it grow */   /* owner 19 Nov 2026 (23:20): failures start to rise -> it stays where it is; a second bad look in a row sends it back to the floor (30 per 10 minutes) */
            $fz = (int)setting_get($pdo, 'wa_ru_freeze_n', '0') + 1; setting_set($pdo, 'wa_ru_ramp_at', (string)$now);
            if ($fz >= 3) { $until = $now + 3 * 3600; setting_set($pdo, 'wa_ru_hourly', (string)$base); setting_set($pdo, 'wa_ru_freeze_n', '0'); setting_set($pdo, 'wa_ru_pause_until', (string)$until); setting_set($pdo, 'wa_ru_ramp_hold', (string)$until); setting_set($pdo, 'wa_ru_ramp_at', (string)$until); setting_set($pdo, 'wa_ru_brake_since', (string)$now); if (function_exists('wa_log')) wa_log($pdo, 'campaign', false, 'Utility follow-up (Module B): third bad look in a row (' . $gn . ' sent, ' . $gf . ' failed, ' . $gd . ' delivered): rest for 3 hours, then it starts again at ' . $base . ' an hour'); }   /* owner 20 Nov 2026 (02:15): the third bad look in a row means a rest (3 hours since 06:40, owner) */
            elseif ($fz >= 2 && $cur > $base) { setting_set($pdo, 'wa_ru_hourly', (string)$base); setting_set($pdo, 'wa_ru_freeze_n', (string)$fz); if (function_exists('wa_log')) wa_log($pdo, 'campaign', false, 'Utility follow-up (Module B): second bad look in a row (' . $gn . ' sent, ' . $gf . ' failed, ' . $gd . ' delivered): ' . $cur . ' -> back to ' . $base . ' an hour'); }
            else { setting_set($pdo, 'wa_ru_freeze_n', (string)$fz); if (function_exists('wa_log')) wa_log($pdo, 'campaign', false, 'Utility follow-up (Module B): failures rising (' . $gn . ' sent, ' . $gf . ' failed, ' . $gd . ' delivered): it stays at ' . $cur . ' an hour'); }
            return; }
        /* owner 20 Nov 2026 (06:30): no 2-hour wait any more; the ladder moves at every 10-minute look (40, 50, 60, 70, 80, 90, 100 per 10 minutes) */
        /* owner 20 Nov 2026 (18:55): above 700 the ladder is 800 / 900 / 1,000 and each level needs TWO HOURS at that level with failed under 2%, delivered 85% or more (no failed look in between: a bad look already holds / goes back / rests above); the first two hours at 700 start from the deploy */
        $hi = $cur >= 700; $hiOk = true; if ($hi) { $la = (int)setting_get($pdo, 'wa_ru_lvl_at', '0'); if ($la <= 0) { setting_set($pdo, 'wa_ru_lvl_at', (string)$now); $la = $now; } $hiOk = ($now - $la >= 3600) && $gf / max(1, $gn) < 0.02 && $gd / max(1, $gn) >= 0.85; }
        if ($cur < $max && $hiOk && $gn >= $need && $gf / max(1, $gn) <= 0.05 && $gd / max(1, $gn) >= $dmin) {
            setting_set($pdo, 'wa_ru_freeze_n', '0');
            $to = min($max, $cur + $step); if ($every <= 600) { $to = $max; foreach ([240, 300, 360, 420, 480, 500, 540, 550, 600, 700, 800, 900, 1000, 1100, 1200, 1300, 1400, 1500, 1600, 1700, 1800, 1900, 2000, 2400, 2800, 3200, 3600, 4000] as $lv) { if ($lv > $cur) { $to = min($max, $lv); break; } } }   /* owner 20 Nov 2026: 40 / 50 / 60 / 70 / 80 / 90 / 100 messages per 10 minutes = 240 ... 600 an hour; owner 20 Nov 2026 (15:20): from now the slots are 550 / 600 / 700 an hour (floor 550, top 700, never 800) */
            setting_set($pdo, 'wa_ru_hourly', (string)$to); setting_set($pdo, 'wa_ru_ramp_at', (string)$now); if ($to >= 700) setting_set($pdo, 'wa_ru_lvl_at', (string)$now);   // the 2-hour clock of a level from 700 up starts when it is reached
            if (function_exists('wa_log')) wa_log($pdo, 'campaign', true, 'Utility follow-up (Module B) runs well (' . $gn . ' sent, ' . $gf . ' failed, ' . $gd . ' delivered in the last look): ' . $cur . ' → ' . $to . ' an hour'); } } catch (Throwable $e) { }
}
/** 🛤 owner, 18 Nov 2026 (night): two lanes. Lane A = the safest people (wrote to us within the asked-days, or ordered within the order-days): about one third of the sends. Lane B = people to whom NOTHING has ever been delivered (every message to them failed): about two thirds. Everybody else (lane C) comes after both. Inside a lane the order stays oldest first. Pattern B, B, A, B, B, A … (when one lane is empty the other goes on).
 *  $ever = phones that already got any message delivered / read; $ordMap = phones with an order in the window; $askCut = unix time: wrote to us after this = safe. */
function wa_ru_lane_order(array $items, array $ct, array $ever, array $ordMap, int $askCut): array
{
    $A = []; $B = []; $C = [];
    foreach ($items as $it) { $ph = (string)$it['phone']; $c = $ct[$ph] ?? null;
        $safe = ($c && !empty($c['last_in_at']) && strtotime((string)$c['last_in_at']) >= $askCut) || isset($ordMap[$ph]);
        if ($safe) $A[] = $it; elseif (!isset($ever[$ph])) $B[] = $it; else $C[] = $it; }
    $mix = []; $ia = 0; $ib = 0; $na = count($A); $nb = count($B);
    while ($ia < $na || $ib < $nb) {
        for ($k = 0; $k < 2 && $ib < $nb; $k++) $mix[] = $B[$ib++];
        if ($ia < $na) $mix[] = $A[$ia++];
        if ($ib >= $nb) while ($ia < $na) $mix[] = $A[$ia++];
    }
    return array_merge($mix, $C);
}
/** 🎯 owner 19 Nov 2026 (night): the hourly number (240 …) means DELIVERED messages, not messages sent. When only some of the messages arrive (the share that was delivered or read among those 15–75 minutes old), more are sent so that about `hourly` arrive: e.g. 240 delivered at a delivered share of 80% = 300 sent. Never more than 1.5 times the number (the share counts at least 67%), absolute 600 an hour; with fewer than 30 messages to judge by it stays 1 : 1. The failure brakes are unchanged. */
function wa_ru_send_cap(PDO $pdo, int $hourly, int $nowTs): int
{
    $cap = $hourly; if ((string)setting_get($pdo, 'wa_ru_cap_on', '0') !== '1') return $hourly;   // switched off by the owner on 19 Nov 2026 until the spam flag is quiet
    try { $q = $pdo->prepare("SELECT COUNT(*) AS n, SUM(m.status IN ('delivered', 'read')) AS d FROM wa_ru_log r JOIN wa_templates tz ON tz.id = r.tpl_id AND tz.category = 'UTILITY' LEFT JOIN wa_messages m ON m.wamid = r.wamid AND r.wamid <> '' WHERE r.at >= ? AND r.at <= ?");   /* owner 26 Nov: only utility-category sends are judged (old marketing-category sends kept tripping the brake) */
        $q->execute([date('Y-m-d H:i:s', $nowTs - 4500), date('Y-m-d H:i:s', $nowTs - 900)]); $r = $q->fetch(); $n = (int)$r['n'];
        if ($n >= 30) { $rate = max(0.67, min(1.0, (int)$r['d'] / $n)); $cap = (int)ceil($hourly / $rate); } } catch (Throwable $e) { }
    return max($hourly, min($cap, 600));
}
/** Owner 23 Nov 2026: "Module A may rest at night, Module B's utility keeps going 24 hours". While Module B's own tick runs, the universal quiet hours (03:00-09:00) do not stop its utility messages (flag read by wa_send_tpl_one); every other module keeps its rest. Switch back: wa_ru_quiet = 1. */
function wa_ru_tick(PDO $pdo): array
{
    return ['off' => 'Module B deleted (owner, 5 Dec 2026)'];   /* owner 5 Dec 2026: Module B removed; only the 7-Day Round runs */
    $GLOBALS['wa_ru_noquiet'] = ((string)setting_get($pdo, 'wa_ru_quiet', '0') !== '1');
    try { return wa_ru_tick_inner($pdo); } finally { $GLOBALS['wa_ru_noquiet'] = false; }
}
function wa_ru_in_window(PDO $pdo, int $ts): bool { [$o, $c] = wa_camp_window($pdo); $h = (int)date('G', $ts); return $h >= $o && $h < $c && (!empty($GLOBALS['wa_ru_noquiet']) || !wa_quiet_hours($ts, 'campaign')); }
function wa_ru_tick_inner(PDO $pdo): array
{
    wa_ru_load_util($pdo); wa_ru_reset_once($pdo);
    if (function_exists('wa_camp_swap_paused')) { try { wa_camp_swap_paused($pdo); } catch (Throwable $e) { } }   /* owner 22 Nov 2026: campaigns Meta paused for low quality (132015) carry on with another approved version by themselves */
    $res = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'looked' => 0, 'note' => '', 'why' => []];
    if (!wa_ru_tables($pdo)) { $res['note'] = 'no table'; return $res; }
    $cfg = wa_ru_cfg($pdo); if (!$cfg['on']) { $res['note'] = 'off'; return $res; } if ($cfg['pause_until'] > time()) {
        // the 4-hour stop only holds back SENDING to customers: the standard follow-up messages that are missing (e.g. the new welcome / experience / request ones) are still made and sent to Meta for approval, so they are ready when sending restarts (owner, 18 Nov 2026)
        try { if ((string)setting_get($pdo, 'wa_ru_pool_auto', '1') !== '0' && function_exists('wa_util_pool_make') && function_exists('wa_util_pool_defs') && (int)setting_get($pdo, 'wa_ru_pool_at', '0') < time() - 600) { setting_set($pdo, 'wa_ru_pool_at', (string)time()); if (array_diff(array_keys(wa_util_pool_defs()), array_keys(wa_util_pool_rows($pdo, true)))) { $mk = wa_util_pool_make($pdo, 0); $res['made'] = count($mk['made'] ?? []); } } } catch (Throwable $e) { }
        try { if (function_exists('wa_util_pool_learn') && (int)setting_get($pdo, 'wa_ru_learn_at', '0') < time() - 600) { setting_set($pdo, 'wa_ru_learn_at', (string)time()); $lr = wa_util_pool_learn($pdo, 0); $res['made'] = (int)($res['made'] ?? 0) + count($lr['made'] ?? []); } } catch (Throwable $e) { }
        $res['note'] = 'paused after a Meta warning'; return $res; }
    try { if ((int)setting_get($pdo, 'wa_dq_hold_until', '0') > time()) { $res['note'] = 'marketing hold (131048) running: Module B waits too'; return $res; } } catch (Throwable $e) { }   /* owner 19 Nov 2026, 16:20: while the marketing hold runs, Module B sends nothing; it restarts when the hold ends */
    wa_ru_ramp($pdo, $cfg);   // grows / shrinks the hourly number (checked at most once in 10 minutes)
    if (!function_exists('wa_lock') || !wa_lock($pdo, 'ru', 50)) { $res['note'] = 'busy'; return $res; }
    $t0 = microtime(true); $nowTs = wa_camp_now(); $now = date('Y-m-d H:i:s', $nowTs); $why = [];
    try { $res['made'] = wa_ru_make_tick($pdo)['made']; } catch (Throwable $e) { }   // utility versions of today's campaign messages → Meta
    $t0 = microtime(true) - 8;   // the making / sending of templates above can take 20+ seconds: it must not eat the time of the sending loop below (it did: every round broke off at the first person and Module B never sent anything)
    try {
        if (!wa_ru_in_window($pdo, $nowTs)) { $res['note'] = 'quiet hours'; return $res; }
        try { $wm = wa_ru_warm_tick($pdo, $cfg, $nowTs); $res['sent'] += $wm['sent']; $res['failed'] += $wm['failed']; } catch (Throwable $ew) { }   /* owner 20 Nov 2026: the first 10 messages of each new number (counted allowance, see wa_ru_warm_tick) */
        $tpp = json_decode((string)setting_get($pdo, 'wa_ru_tpl_pause', ''), true); $tpp = is_array($tpp) ? array_filter($tpp, fn($u) => (int)$u > $nowTs) : [];   // templates Meta paused for low quality (132015): not used again for 6 hours
        $notPaused = fn(array $L) => array_values(array_filter($L, fn($t0) => !isset($tpp[(int)($t0['id'] ?? 0)])));
        $pool = $notPaused(wa_ru_pool($pdo)); $famU = [];   // 1) the utility version(s) of the campaign's OWN message (the owner's words, approved at Meta), 2) the 6 standard follow-ups
        $q = $pdo->prepare("SELECT COUNT(*) FROM wa_ru_log WHERE at >= ?"); $q->execute([date('Y-m-d H:i:s', $nowTs - 3600)]); $sendCap = wa_ru_send_cap($pdo, (int)$cfg['hourly'], $nowTs); $left = min($sendCap - (int)$q->fetchColumn(), max(20, (int)ceil($sendCap / 20))); if ($left <= 0) { $res['note'] = 'this hour\'s pool is used'; return $res; }
        // owner 18 Nov 2026: spread the hour evenly: in any 2 minutes at most 1/30 of the hour's pool (100 an hour = 4 every 2 minutes), not a burst
        try { $q = $pdo->prepare("SELECT COUNT(*) FROM wa_ru_log WHERE at >= ?"); $q->execute([date('Y-m-d H:i:s', $nowTs - 300)]); $left = min($left, max(0, (int)ceil($sendCap / 12) - (int)$q->fetchColumn())); if ($left <= 0) { $res['note'] = 'spread evenly: this 5-minute slot is used'; return $res; } } catch (Throwable $e7) { }   // calm: about 1/45 of the hour's pool per round, never a burst
        // a round that mostly fails pauses itself for an hour
        $q = $pdo->prepare("SELECT COUNT(*) AS n, SUM(r.ok = 0 OR m.status = 'failed') AS f FROM wa_ru_log r JOIN wa_templates tz ON tz.id = r.tpl_id AND tz.category = 'UTILITY' LEFT JOIN wa_messages m ON m.wamid = r.wamid AND r.wamid <> '' WHERE r.at >= ?"); $q->execute([date('Y-m-d H:i:s', max($nowTs - 7200, (int)setting_get($pdo, 'wa_ru_brake_since', '0')))]); $hr = $q->fetch();   // only messages sent after the last reset count
        if ((int)$hr['n'] >= 60 && (int)$hr['f'] / max(1, (int)$hr['n']) >= 0.6) { setting_set($pdo, 'wa_ru_pause_until', (string)($nowTs + 3600)); wa_log($pdo, 'campaign', false, 'Utility follow-up paused for an hour: ' . (int)$hr['f'] . ' of ' . (int)$hr['n'] . ' failed'); $res['note'] = 'paused: too many failures'; return $res; }
        // Meta's spam flag (131048) usually arrives LATER, as a delivery failure of a message we sent (owner 18 Nov 2026: 304 of them came that way at 06:15 and the old brake only saw an hour of failures): 10 or more in the last 4 hours → pause for 4 hours
        try { $q = $pdo->prepare("SELECT COUNT(*) FROM wa_ru_log r JOIN wa_messages m ON m.wamid = r.wamid AND r.wamid <> '' WHERE r.at >= ? AND m.status = 'failed' AND m.err_code = 131048"); $q->execute([date('Y-m-d H:i:s', max($nowTs - 4 * 3600, (int)setting_get($pdo, 'wa_ru_brake_since', '0')))]);
            $spam = (int)$q->fetchColumn(); if ($spam >= 10) { wa_ru_ramp_back($pdo, 'spam'); wa_log($pdo, 'campaign', false, 'Utility follow-up stopped (4 / 8 / 12 / 24 hours, each repeat longer): Meta flagged ' . $spam . ' utility messages as spam (131048)'); $res['note'] = 'paused: Meta spam flag'; return $res; } } catch (Throwable $e9) { }
        // somebody got the utility message → the campaign's own retry of that person must not send a second one
        try { $pdo->exec("UPDATE wa_camp_items i JOIN wa_ru_log r ON r.item_id = i.id JOIN wa_messages m ON m.wamid = r.wamid SET i.status = 'skipped' WHERE (i.status = 'retry' OR (i.status = 'sent' AND i.last_status = 'failed')) AND r.ok = 1 AND r.wamid <> '' AND m.status IN ('delivered', 'read')"); } catch (Throwable $e) { }
        $from = function_exists('wa_bizday_start') ? wa_bizday_start($pdo) : date('Y-m-d 10:00:00'); $fx = (string)setting_get($pdo, 'wa_ru_from', ''); if (preg_match('/^\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2}$/', $fx) && $fx < $from) $from = $fx;   // owner 18 Nov 2026: failed people of every campaign since this moment (17 Nov 00:00) get the utility message, not only today's
        $cursor = (int)setting_get($pdo, 'wa_ru_cursor', '0'); $lim = 2000; $recOn = function_exists('wa_rec_cfg') ? !empty(wa_rec_cfg($pdo)['on']) : false; $recTries = function_exists('wa_rec_cfg') ? max(1, (int)wa_rec_cfg($pdo)['max_attempts'] - 1) : 2;
        $mo = implode(',', WA_RU_MARKETING_ONLY);
        $nvr = implode(',', array_map('intval', array_diff(defined('WA_REC_NEVER') ? WA_REC_NEVER : [0], WA_RU_MARKETING_ONLY))) ?: '0';   /* owner 21 Nov 2026: people Meta will never deliver to (not on WhatsApp, spam flag, ...) are left out in SQL, so the 2,000-person look is filled with people who can really get a message (1,455 of 2,000 were skipped one by one) */
        // 💸 marketing FIRST (owner, 17 Nov 2026): a person whose marketing message FAILED gets utility the same day (after the short wait / recovery); only draft / scheduled campaigns are skipped. Held people still waiting for their extra marketing try (status retry) are left alone until that try has been made
        $dn = $pdo->prepare("SELECT c.id FROM wa_campaigns c WHERE COALESCE(c.started_at, c.created_at) >= ? AND c.status NOT IN ('draft', 'scheduled')"); $dn->execute([date('Y-m-d H:i:s', $nowTs - max(4, (int)setting_get($pdo, 'wa_ru_camp_days', '8')) * 86400)]);   /* owner 23 Nov: maximum delivery - the failed people of campaigns up to 8 days old are looked at (was 4); setting wa_ru_camp_days */
        $doneIds = array_map('intval', $dn->fetchAll(PDO::FETCH_COLUMN)); if (!$doneIds) { $res['note'] = 'no campaign in the last 4 days'; return $res; }
        $doneIn = implode(',', $doneIds);
        /* owner 22 Nov 2026 (speed): people whose phone already got a delivered / read template message since the day start (the 'delivered another way today' skip: 1,866 of 2,000 in one pass) are left out in SQL, so the 2,000-person look is filled with people who can really get a message. Uses the k_pdt (phone, dir, ts) index. Switch off: wa_ru_got_sql = 0 (the PHP check below stays as the safety net). */
        /* the people who already got a delivered / read template message since the day start: ONE derived table (one pass over today's receipts, then a hash join) instead of a lookup per candidate - with 8 days of campaigns the lookups took more than 4 s and switched the filter off */
        $gotOn = ((string)setting_get($pdo, 'wa_ru_got_sql', '1') !== '0'); $gotJoin = $gotOn ? " LEFT JOIN (SELECT DISTINCT phone FROM wa_messages WHERE dir = 'out' AND mtype = 'template' AND status IN ('delivered', 'read') AND id > (SELECT MAX(id) - 700000 FROM wa_messages) AND ts >= '" . date('Y-m-d H:i:s', strtotime(function_exists('wa_bizday_start') ? wa_bizday_start($pdo) : date('Y-m-d 10:00:00')) - 86400) . "') gm ON gm.phone = i.phone" : ''; $gotSql = $gotOn ? ' AND gm.phone IS NULL' : '';
        $q = $pdo->prepare("SELECT i.id, i.camp_id, c.tpl_id AS ctpl, i.phone, i.name, i.err_code, i.status, i.sent_at FROM wa_camp_items i JOIN wa_campaigns c ON c.id = i.camp_id" . $gotJoin . "
            WHERE ((i.status = 'failed' AND i.err_code <> 131049 AND i.err_code NOT IN ($nvr)) OR (i.status = 'sent' AND i.last_status = 'failed' AND i.err_code IN ($mo) AND i.err_code <> 131049) OR " . wa_ru_known_sql() . ") AND i.camp_id IN ($doneIn) AND COALESCE(i.variant, 'M') <> 'U' AND COALESCE(c.extra, '') NOT LIKE '%\"kind\":\"util\"%'
              AND (c.started_at >= ? OR i.sent_at >= ? OR (i.status = 'skipped' AND COALESCE(c.started_at, c.created_at) >= '" . date('Y-m-d H:i:s', $nowTs - 3 * 86400) . "')) AND i.id > ?" . $gotSql . " AND NOT EXISTS (SELECT 1 FROM wa_ru_log l WHERE l.item_id = i.id) ORDER BY i.id LIMIT " . $lim);
        try { $tq = microtime(true); $q->execute([$from, $from, $cursor]); $items = $q->fetchAll();
            if ($gotSql !== '' && microtime(true) - $tq > 12.0) { setting_set($pdo, 'wa_ru_got_sql', '0'); wa_log($pdo, 'campaign', false, 'Utility follow-up: the "already delivered today" filter made the list query take ' . round(microtime(true) - $tq, 1) . ' s, so it is switched off again (wa_ru_got_sql = 0)'); } }   /* self-protection: a slow filter never slows Module B */
        catch (Throwable $e1) {   // e.g. error 1267 (collations): the round still runs, without the people skipped before sending
            wa_log($pdo, 'campaign', false, 'Utility follow-up: the list query failed (' . mb_substr($e1->getMessage(), 0, 120) . ') — running without the "skipped before sending" group');
            $q = $pdo->prepare(str_replace(wa_ru_known_sql(), '0', $q->queryString)); $q->execute([$from, $from, $cursor]); $items = $q->fetchAll(); }
        if (!$items) { if ($cursor > 0) setting_set($pdo, 'wa_ru_cursor', '0'); $rt = wa_ru_retry_tick($pdo, $nowTs, $left, $t0); $res['sent'] += $rt['sent']; $res['failed'] += $rt['failed']; $res['note'] = 'nothing new to follow up' . ($rt['sent'] + $rt['failed'] ? ' · retried ' . ($rt['sent'] + $rt['failed']) . ' from another number' : ''); return $res; }
        foreach (array_unique(array_map(fn($x) => (int)$x['ctpl'], $items)) as $tp) { try { $famU[$tp] = function_exists('wa_util_usable') ? $notPaused(wa_util_usable($pdo, $tp)) : []; } catch (Throwable $e) { $famU[$tp] = []; } }
        if (!array_filter($famU) && (string)setting_get($pdo, 'wa_u_reuse', '1') !== '0') { $gl = $notPaused(wa_ru_global_usable($pdo, 12)); if ($gl) foreach ($famU as $tp0 => $_v) if (!$_v) $famU[$tp0] = $gl; }   // ♻ versions made for other marketing messages
        if (!$pool && !array_filter($famU)) { $res['note'] = 'no approved utility message yet (waiting for Meta)'; return $res; }
        $res['looked'] = count($items); $in = implode(',', array_map(fn($x) => (int)$x['id'], $items));
        $phones = array_values(array_unique(array_map(fn($x) => (string)$x['phone'], $items))); $pin = implode(',', array_map(fn($p) => $pdo->quote($p), $phones));
        $ct = []; foreach ($pdo->query("SELECT phone, wa_id, name, optout, camp_optout, last_in_at, last_number_id FROM wa_contacts WHERE phone IN ($pin)")->fetchAll() as $r) $ct[(string)$r['phone']] = $r;
        $got = []; $q3 = $pdo->prepare("SELECT DISTINCT phone FROM wa_messages WHERE phone IN ($pin) AND dir = 'out' AND mtype = 'template' AND status IN ('delivered', 'read') AND ts >= ?"); $q3->execute([date('Y-m-d H:i:s', strtotime(function_exists('wa_bizday_start') ? wa_bizday_start($pdo) : date('Y-m-d 10:00:00')) - 86400)]); foreach ($q3->fetchAll(PDO::FETCH_COLUMN) as $p) $got[(string)$p] = 1;
        $lineup = wa_ru_lineup($pdo, $phones);
        $recent = []; $q4 = $pdo->prepare("SELECT DISTINCT phone FROM wa_ru_log WHERE at >= ?"); $q4->execute([date('Y-m-d H:i:s', $nowTs - 86400)]); foreach ($q4->fetchAll(PDO::FETCH_COLUMN) as $p) $recent[(string)$p] = 1;
        $rec = []; if (function_exists('wa_rec_tables') && wa_rec_tables($pdo)) { foreach ($pdo->query("SELECT item_id, COUNT(*) AS n, MAX(at) AS last FROM wa_rec_log WHERE item_id IN ($in) GROUP BY item_id")->fetchAll() as $r) $rec[(int)$r['item_id']] = $r; }
        if ((string)setting_get($pdo, 'wa_ru_lanes', '1') !== '0') { try {   // 🛤 safest people and never-reached people first (see wa_ru_lane_order)
            $ever = []; $qe = $pdo->query("SELECT DISTINCT phone FROM wa_messages WHERE phone IN ($pin) AND dir = 'out' AND status IN ('delivered', 'read')"); foreach ($qe->fetchAll(PDO::FETCH_COLUMN) as $p) $ever[(string)$p] = 1;
            $ordMap = function_exists('wa_util_orders') ? wa_util_orders($pdo, max(1, (int)$cfg['ord_days'])) : [];
            $items = wa_ru_lane_order($items, $ct, $ever, is_array($ordMap) ? $ordMap : [], $nowTs - max(1, (int)$cfg['ask_days']) * 86400);
        } catch (Throwable $e) { } }
        $cache = []; $seen = []; $rot = 0; $lastId = $cursor; $broke = false; $numSt = wa_ru_numbers($pdo, $nowTs); $mixDays = function_exists('wa_mix_cfg') ? (int)wa_mix_cfg($pdo, 'wa_mix_days', 30) : 30; $shift = max(0, $cfg['ask_days'] - $mixDays) * 86400;
        $sk = function (string $k) use (&$res, &$why) { $res['skipped']++; $why[$k] = ($why[$k] ?? 0) + 1; };
        $batch = []; $bsz = max(5, min(100, (int)setting_get($pdo, 'wa_ru_parallel', '40')));
        // 🕰 owner, 24 Nov: people who asked 90 - 180 days ago (older than the normal window; Meta sees them as riskier) may get the standard follow-up too, but never more than wa_ru_old_pct (20) % of an hour's Module B messages (switch: wa_ru_old_on = 0; window: wa_ru_old_days 180)
        $oldOn = (string)setting_get($pdo, 'wa_ru_old_on', '1') !== '0'; $oldPct = max(0, min(50, (int)setting_get($pdo, 'wa_ru_old_pct', '20'))); $oldDays = max((int)$cfg['ask_days'], (int)setting_get($pdo, 'wa_ru_old_days', '180')); $oldBatch = 0; $oldUsed = 0; $sentHour = 0;
        try { $oh = json_decode((string)setting_get($pdo, 'wa_ru_old_h', ''), true); if (is_array($oh) && ($oh['h'] ?? '') === date('YmdH', $nowTs)) $oldUsed = (int)($oh['n'] ?? 0); $qh = $pdo->prepare("SELECT COUNT(*) FROM wa_ru_log WHERE at >= ?"); $qh->execute([date('Y-m-d H:i:s', $nowTs - 3600)]); $sentHour = (int)$qh->fetchColumn(); } catch (Throwable $e) { }
        // 🚀 sends a batch of Module B messages at the same time (the old way: one after the other, about 1 a second = 17 a minute). Returns true when the round must stop (Meta flagged spam / throughput limit).
        $flush = function () use (&$batch, &$res, $pdo, $now, $nowTs): bool {
            $stop = false; $reqs = []; $out = [];
            foreach ($batch as $k => $j) {
                $t = $j['t']; $hf = strtoupper((string)($t['header_format'] ?? ''));
                $mk = !in_array(strtolower((string)($t['category'] ?? 'marketing')), ['utility', 'authentication'], true);   // the welcome message that Meta moved to marketing: never to a customer who said Stop to promotions
                if ($mk && (int)$j['c']['camp_optout'] === 1) { $out[$k] = [false, 'This customer asked to stop promotional messages.', 0]; continue; }
                if (!in_array($hf, ['', 'TEXT'], true) || !function_exists('wa_http_multi') || !function_exists('wa_tpl_request') || (function_exists('wa_tpl_is_parcel') && wa_tpl_is_parcel($t))) { $out[$k] = wa_send_tpl_one($pdo, $j['c'], $t, $j['num'], $j['vars'], 'recover'); continue; }   // photo / video / PDF on top: the old one-by-one way · 📦 a parcel / tracking message too (owner 27 Nov: no order = the ML-wise offer goes instead, decided in wa_send_tpl_one)
                $rq = wa_tpl_request($t, $j['num'], (string)($j['c']['wa_id'] ?: '91' . $j['c']['phone']), $j['vars']); $reqs[$k] = ['path' => $rq['path'], 'json' => $rq['json']];
            }
            if ($reqs) { $ans = wa_http_multi(array_values($reqs)); $ks = array_keys($reqs); foreach ($ks as $n => $k) { [$code, $d] = $ans[$n] ?? [0, ['error' => ['message' => 'No answer from Meta.']]]; $j = $batch[$k]; $wamid = (string)(is_array($d) ? ($d['messages'][0]['id'] ?? '') : '');
                if ($code < 200 || $code >= 300 || $wamid === '') { $out[$k] = [false, wa_err(is_array($d) ? $d : null), (int)(is_array($d) ? ($d['error']['code'] ?? 0) : 0)]; }
                else { try { wa_log_template_msg($pdo, $wamid, (string)$j['c']['phone'], (int)$j['nid'], wa_tpl_shown($j['t'], $j['vars']), 'recover'); } catch (Throwable $e) { } $out[$k] = [true, $wamid, 0]; } } }
            foreach ($batch as $k => $j) { [$ok, $rr, $ecs] = $out[$k] ?? [false, 'No answer.', 0];
                try { $pdo->prepare("INSERT IGNORE INTO wa_ru_log (camp_id, item_id, phone, kind, number_id, tpl_id, wamid, ok, err_code, first_code, err, at, attempt, vars_json) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)")
                    ->execute([(int)$j['it']['camp_id'], (int)$j['it']['id'], (string)$j['c']['phone'], $j['kind'], (int)$j['nid'], (int)$j['t']['id'], $ok ? (string)$rr : '', $ok ? 1 : 0, $ok ? 0 : (int)$ecs, (int)$j['ec'], $ok ? '' : mb_substr((string)$rr, 0, 190), $now, json_encode($j['vars'], JSON_UNESCAPED_UNICODE)]); } catch (Throwable $e) { }
                if ($ok) $res['sent']++; else { $res['failed']++;
                    if ((int)$ecs === 131048) { wa_ru_ramp_back($pdo, 'spam'); setting_set($pdo, 'wa_ru_pause_until', (string)($nowTs + 4 * 3600)); wa_log($pdo, 'campaign', false, 'Utility follow-up paused for 4 hours: Meta flagged messages as spam (131048)'); $stop = true; }
                    if (in_array((int)$ecs, [130429, 131056], true)) $stop = true;
                    if ((int)$ecs === 132015) { try { $pp = json_decode((string)setting_get($pdo, 'wa_ru_tpl_pause', ''), true); $pp = is_array($pp) ? $pp : []; $pp[(int)$j['pid']] = $nowTs + 6 * 3600; setting_set($pdo, 'wa_ru_tpl_pause', json_encode($pp)); } catch (Throwable $e) { } } } }
            $batch = []; return $stop;
        };
        foreach ($items as $it) {
            if (microtime(true) - $t0 > 38 || $left <= 0) { $broke = true; break; }
            $ph = (string)$it['phone']; $iid = (int)$it['id']; $lastId = max($lastId, $iid); $ec = (int)$it['err_code']; if ((string)$it['status'] === 'skipped' && $ec === 131026) $ec = 131050;   // skipped before sending because Meta had already stopped marketing to them (the skip text says 131026)
            $cls = wa_ru_class($ec);
            if ($cls === 'never') { $sk('Meta will not deliver this one'); continue; }
            if (isset($recent[$ph]) || isset($seen[$ph])) { $sk('already got a utility message in the last 24 hours'); continue; }
            if (isset($lineup[$ph])) { $sk('in the line-up of a campaign (the campaign goes first)'); continue; }
            if (isset($got[$ph])) { $sk('delivered another way today'); continue; }
            $c = $ct[$ph] ?? null; if (!$c) { $sk('no contact record'); continue; } if ((int)$c['optout'] === 1) { $sk('opted out'); continue; }
            if (!empty($c['last_in_at']) && !empty($it['sent_at']) && strtotime((string)$c['last_in_at']) > strtotime((string)$it['sent_at'])) { $sk('wrote back'); continue; }
            $failedAt = !empty($it['sent_at']) ? strtotime((string)$it['sent_at']) : 0;
            if ($cls === 'now') { if ($failedAt > $nowTs - $cfg['wait_min'] * 60) { $sk('waiting a little first'); continue; } }
            else {   // a generic failure: Module A (recovery) goes first
                $r = $rec[$iid] ?? null; $n = $r ? (int)$r['n'] : 0;
                if ($recOn && $n < $recTries) { $sk('recovery from another number goes first'); continue; }
                if ($r && strtotime((string)$r['last']) > $nowTs - 3600) { $sk('recovery tried in the last hour'); continue; }
            }
            $rot++; $pk = null; $ctm = ['phone' => $ph, 'name' => (string)($c['name'] ?? $it['name'] ?? ''), 'optout' => 0, 'last_in_at' => $c['last_in_at'] ?? null];
            if (!empty($famU[(int)$it['ctpl']]) && function_exists('wa_mix_u_vars') && function_exists('wa_mix_cheap_ok')) {   // 1) the utility version of this campaign's own message (same words as the owner's marketing, no offer)
                $om = null; try { $om = wa_order_map($pdo)[$ph] ?? null; } catch (Throwable $e) { }
                if (wa_mix_cheap_ok($pdo, $ctm, $om, $nowTs - $shift)) { $fl = array_values($famU[(int)$it['ctpl']]); for ($fi = 0; $fi < count($fl); $fi++) { $u0 = $fl[($rot + $fi) % count($fl)]; $uv = wa_mix_u_vars($pdo, $u0, $ctm, $om, $nowTs - $shift); if (is_array($uv) && count($uv) >= count(wa_tpl_vars((string)$u0['body']))) { if ((string)setting_get($pdo, 'wa_block_dull', '1') !== '0' && function_exists('wa_rs_dull') && wa_rs_dull((string)$u0['body'])) continue;   /* owner 26 Nov: a basic message is not picked here either (5 'No rush at all' follow-ups went at 11:36); the standard follow-ups go instead */ $pk = ['t' => $u0, 'vars' => $uv, 'kind' => 'fam']; break; } } }   // the asked / ordered window is the owner's (30 / 60 / 90 days …), the words stay true: the real dates are shown
            }
            if (!$pk && $pool) $pk = wa_util_pick($pdo, in_array($ec, WA_RU_MARKETING_ONLY, true) ? array_values(array_filter($pool, fn($z) => empty($z['as_marketing']))) : $pool, $ctm, $cfg['ord_days'], $nowTs, $rot, $cfg['ask_days'], true);   // 2) the standard follow-ups
            if (!$pk && $pool && $oldOn && $oldPct > 0 && (int)floor($oldPct / 100 * ($sentHour + count($batch) + 1)) - ($oldUsed + $oldBatch) > 0) {   // the older lane (at most 20 % of the hour)
                $pk = wa_util_pick($pdo, in_array($ec, WA_RU_MARKETING_ONLY, true) ? array_values(array_filter($pool, fn($z) => empty($z['as_marketing']))) : $pool, $ctm, $cfg['ord_days'], $nowTs, $rot, $oldDays, true);
                if ($pk) { $oldBatch++; try { setting_set($pdo, 'wa_ru_old_h', json_encode(['h' => date('YmdH', $nowTs), 'n' => $oldUsed + $oldBatch])); } catch (Throwable $e) { } } }
            if (!$pk) { $sk('no approved utility message fits this person yet'); continue; }
            $tid = (int)$pk['t']['id']; if (!array_key_exists($tid, $cache)) $cache[$tid] = wa_ru_tpl_ctx($pdo, $pk['t']);
            [$tUse, $ctx] = $cache[$tid]; if (!$tUse || !$ctx) { $sk('utility message not approved on a number with room'); continue; }
            $cand = array_filter($ctx['nums'], fn($x) => $x['left'] > 0 && empty($numSt[(int)$x['id']]['rest_until'])); if (!$cand || $ctx['port_left'] <= 0) { $sk(array_filter($numSt, fn($z) => !empty($z['rest_until'])) ? 'numbers resting (delivery stalled)' : 'no number with room'); continue; }
            $hi = array_filter($cand, fn($x) => ($x['q'] ?? '') === 'GREEN'); $md = array_filter($cand, fn($x) => ($x['q'] ?? '') === 'YELLOW');   // best delivery first: High (green) quality numbers, then Medium; a Low / unknown number never sends these
            $own = (int)($c['last_number_id'] ?? 0); $cand = ($own > 0 && (isset($hi[$own]) || isset($md[$own]))) ? [$own => ($hi[$own] ?? $md[$own])] : ($hi ?: $md);   // the number this customer already chats with (if it is High / Medium and has room) keeps the conversation in one place; else the best High number, then Medium
            if (!$cand) { $sk('no High / Medium quality number with room'); continue; }
            uasort($cand, fn($x, $y) => ($x['used'] / max(1, $x['cap'])) <=> ($y['used'] / max(1, $y['cap']))); $num = reset($cand); $nid = (int)$num['id']; $tSend = $num['tm'] ?? $tUse;
            $seen[$ph] = 1; $ctx['nums'][$nid]['left']--; $ctx['nums'][$nid]['used']++; $ctx['port_left']--; $cache[$tid][1] = $ctx; $left--;
            $batch[] = ['c' => ['phone' => $ph, 'wa_id' => (string)($c['wa_id'] ?? ''), 'camp_optout' => (int)($c['camp_optout'] ?? 0)], 't' => $tSend, 'num' => $num, 'vars' => $pk['vars'], 'kind' => (string)$pk['kind'], 'nid' => $nid, 'it' => $it, 'ec' => $ec, 'pid' => (int)$pk['t']['id']];
            if (count($batch) >= $bsz && $flush()) { $broke = true; break; }   // 40 messages go out at the same time (curl_multi), the answers are processed together
        }
        if ($batch && $flush()) $broke = true;   // the last, shorter batch
        $rt = wa_ru_retry_tick($pdo, $nowTs, $left, $t0); $res['sent'] += $rt['sent']; $res['failed'] += $rt['failed']; $res['retried'] = $rt['sent'] + $rt['failed'];   // failed ones: one more try from another number
        setting_set($pdo, 'wa_ru_cursor', (string)(count($items) >= $lim || $broke ? $lastId : 0));   // a lap that read the whole list starts again from the first person
        arsort($why); $res['why'] = array_slice($why, 0, 6, true);
        if ($res['sent'] > 0) wa_log($pdo, 'campaign', true, 'Utility follow-up for failed marketing: ' . $res['sent'] . ' sent, ' . $res['failed'] . ' failed, ' . $res['skipped'] . ' left out');
    } catch (Throwable $e) { wa_log($pdo, 'campaign', false, 'Utility follow-up error: ' . $e->getMessage()); $res['note'] = 'error: ' . mb_substr($e->getMessage(), 0, 140); }
    try { setting_set($pdo, 'wa_ru_last', json_encode(['at' => time(), 'note' => $res['note'], 'sent' => $res['sent'], 'failed' => $res['failed'], 'skipped' => $res['skipped'], 'looked' => $res['looked'], 'why' => $res['why']])); } catch (Throwable $e) { }
    return $res;
}

/**
 * 🔥 First messages from a NEW number (owner 20 Nov 2026): "send 10 messages from number 9 and from number 10 to the normal Module B customers".
 * The numbers stay locked for everything else (campaigns, Module B's own rounds); this is the ONE exception, a small counted allowance in the setting
 * wa_ru_warm = {"9": 10, "10": 10} (number id => messages still to send). It uses the same people, the same safety checks and the same approved utility
 * messages as Module B, is logged in wa_ru_log like any Module B message, sends at most 3 per number per round, and stops when the count is 0.
 * The setting is created once (marker wa_ru_warm_seed_2011) and counts down by itself. Returns ['sent', 'failed', 'note'].
 */
function wa_ru_warm_tick(PDO $pdo, array $cfg, int $nowTs): array
{
    $o = ['sent' => 0, 'failed' => 0, 'note' => ''];
    try { if ((string)setting_get($pdo, 'wa_ru_warm_seed_2011', '') === '') { setting_set($pdo, 'wa_ru_warm', '{"9":10,"10":10}'); setting_set($pdo, 'wa_ru_warm_seed_2011', '1'); } } catch (Throwable $e) { return $o; }
    /* owner 20 Nov 2026, 23:40: "number 10: add it to Module B every hour" — a NEW number takes part in Module B with a small hourly allowance (setting wa_ru_new_hourly = {"10": 10}: messages an hour), never more than a tenth of an hour in any 10 minutes and never above 90% of its 250-a-day slow start; it stays locked for campaigns and for Module B's normal rounds (the lock is for those) */
    try { if ((string)setting_get($pdo, 'wa_ru_new_hourly_seed_2011', '') === '') { setting_set($pdo, 'wa_ru_new_hourly', '{"10":10}'); setting_set($pdo, 'wa_ru_new_hourly_seed_2011', '1'); } } catch (Throwable $e) { return $o; }
    /* owner 22 Nov 2026: "9, 10 and 6: stop making utility messages there, start SENDING; send few, raise the limit slowly" - numbers 9 and 6 join number 10 with 10 an hour (number 11 stays closed until the owner says); the limit then climbs by itself (wa_ru_new_ramp) */
    try { if ((string)setting_get($pdo, 'wa_ru_new_all_2211', '') === '') { $h0 = json_decode((string)setting_get($pdo, 'wa_ru_new_hourly', ''), true); $h0 = is_array($h0) ? $h0 : []; foreach ([9, 10, 6] as $k) if (empty($h0[$k])) $h0[$k] = 10; setting_set($pdo, 'wa_ru_new_hourly', json_encode((object)$h0)); setting_set($pdo, 'wa_tpl_util_off_wabas', '["1163092816071689","29716648784615015","2170501657190685","3059322737742478"]'); setting_set($pdo, 'wa_ru_new_all_2211', '1'); } } catch (Throwable $e) { return $o; }
    try { wa_ru_new_ramp($pdo, $nowTs); } catch (Throwable $e) { }
    $w = json_decode((string)setting_get($pdo, 'wa_ru_warm', ''), true); if (!is_array($w)) $w = [];
    $w = array_filter(array_map('intval', $w), fn($n) => $n > 0);
    $hrly = json_decode((string)setting_get($pdo, 'wa_ru_new_hourly', ''), true); $hrly = is_array($hrly) ? array_filter(array_map('intval', $hrly), fn($n) => $n > 0) : [];
    if (!$w && !$hrly) return $o;
    $pool = wa_ru_pool($pdo); if (!$pool) { $o['note'] = 'no approved utility message yet'; return $o; }
    if (!function_exists('wa_health_all') && is_file(__DIR__ . '/wa_console.php')) require_once __DIR__ . '/wa_console.php';
    $st = []; $ql = []; $tier = []; if (function_exists('wa_health_all')) { foreach (wa_health_all($pdo, false) as $h) { $st[(int)$h['id']] = (string)($h['status'] ?? ''); $ql[(int)$h['id']] = (string)($h['quality'] ?? ''); $tier[(int)$h['id']] = (int)($h['tier'] ?? 0); } }
    $targets = $w; $hr = [];
    foreach ($hrly as $hn => $hv) {
        if (!in_array($ql[$hn] ?? '', ['GREEN', 'YELLOW'], true)) continue;   /* only a number with good rating takes part every hour */
        $q6 = $pdo->prepare("SELECT SUM(at >= ?) h1, SUM(at >= ?) m10 FROM wa_ru_log WHERE number_id = ? AND at >= ?"); $q6->execute([date('Y-m-d H:i:s', $nowTs - 3600), date('Y-m-d H:i:s', $nowTs - 600), $hn, date('Y-m-d H:i:s', $nowTs - 3600)]); $r6 = $q6->fetch();
        $q7 = $pdo->prepare("SELECT COUNT(*) FROM wa_messages WHERE number_id = ? AND dir = 'out' AND mtype = 'template' AND ts >= ?"); $q7->execute([$hn, date('Y-m-d H:i:s', $nowTs - 86400)]); $d24 = (int)$q7->fetchColumn();
        $tr = $tier[$hn] ?? 0; $dcap = $tr > 0 ? (int)floor($tr * 0.45) : 2500;   /* 90% of Meta's own 24-hour tier of that number (250 -> 225; a higher tier gives more room); unknown / unlimited = 5000 */
        $room = min($hv - (int)($r6['h1'] ?? 0), max(1, (int)ceil($hv / 6)) - (int)($r6['m10'] ?? 0), $dcap - $d24);
        if ($room > 0) { $targets[$hn] = max((int)($targets[$hn] ?? 0), $room); $hr[$hn] = 1; }
    }
    if (!$targets) return $o;
    $from = function_exists('wa_bizday_start') ? wa_bizday_start($pdo) : date('Y-m-d 10:00:00'); $mo = implode(',', WA_RU_MARKETING_ONLY);
    $dn = $pdo->prepare("SELECT c.id FROM wa_campaigns c WHERE COALESCE(c.started_at, c.created_at) >= ? AND c.status NOT IN ('draft', 'scheduled')"); $dn->execute([date('Y-m-d H:i:s', $nowTs - max(4, (int)setting_get($pdo, 'wa_ru_camp_days', '8')) * 86400)]);   /* owner 23 Nov: maximum delivery - the failed people of campaigns up to 8 days old are looked at (was 4); setting wa_ru_camp_days */
    $doneIds = array_map('intval', $dn->fetchAll(PDO::FETCH_COLUMN)); if (!$doneIds) return $o; $doneIn = implode(',', $doneIds);
    $nvr = implode(',', array_map('intval', array_diff(defined('WA_REC_NEVER') ? WA_REC_NEVER : [0], WA_RU_MARKETING_ONLY))) ?: '0';   /* owner 22 Nov 2026: the new numbers' look is filled with people who can really get a message (105 of 130 were 'Meta will not deliver') - same SQL filter as Module B */
    $q = $pdo->prepare("SELECT i.id, i.camp_id, i.phone, i.name, i.err_code, i.status, i.sent_at FROM wa_camp_items i JOIN wa_campaigns c ON c.id = i.camp_id
        WHERE ((i.status = 'failed' AND i.err_code <> 131049 AND i.err_code NOT IN ($nvr)) OR (i.status = 'sent' AND i.last_status = 'failed' AND i.err_code IN ($mo) AND i.err_code <> 131049)) AND i.camp_id IN ($doneIn) AND COALESCE(i.variant, 'M') <> 'U' AND COALESCE(c.extra, '') NOT LIKE '%\"kind\":\"util\"%'
          AND (c.started_at >= ? OR i.sent_at >= ?) AND NOT EXISTS (SELECT 1 FROM wa_ru_log l WHERE l.item_id = i.id) ORDER BY i.id DESC LIMIT 2000");
    $q->execute([$from, $from]); $items = $q->fetchAll(); if (!$items) return $o;
    $phones = array_values(array_unique(array_map(fn($x) => (string)$x['phone'], $items))); $pin = implode(',', array_map(fn($p) => $pdo->quote($p), $phones));
    $ct = []; foreach ($pdo->query("SELECT phone, wa_id, name, optout, camp_optout, last_in_at, last_number_id FROM wa_contacts WHERE phone IN ($pin)")->fetchAll() as $r) $ct[(string)$r['phone']] = $r;
    $got = []; $q3 = $pdo->prepare("SELECT DISTINCT phone FROM wa_messages WHERE phone IN ($pin) AND dir = 'out' AND mtype = 'template' AND status IN ('delivered', 'read') AND ts >= ?"); $q3->execute([date('Y-m-d H:i:s', strtotime($from) - 86400)]); foreach ($q3->fetchAll(PDO::FETCH_COLUMN) as $p) $got[(string)$p] = 1;
    $lineup = wa_ru_lineup($pdo, $phones);
    $recent = []; $q4 = $pdo->prepare("SELECT DISTINCT phone FROM wa_ru_log WHERE at >= ?"); $q4->execute([date('Y-m-d H:i:s', $nowTs - 86400)]); foreach ($q4->fetchAll(PDO::FETCH_COLUMN) as $p) $recent[(string)$p] = 1;
    $in = implode(',', array_map(fn($x) => (int)$x['id'], $items)); $rec = [];
    if (function_exists('wa_rec_tables') && wa_rec_tables($pdo)) { foreach ($pdo->query("SELECT item_id, COUNT(*) AS n, MAX(at) AS last FROM wa_rec_log WHERE item_id IN ($in) GROUP BY item_id")->fetchAll() as $r) $rec[(int)$r['item_id']] = $r; }
    $recOn = function_exists('wa_rec_cfg') ? !empty(wa_rec_cfg($pdo)['on']) : false; $recTries = function_exists('wa_rec_cfg') ? max(1, (int)wa_rec_cfg($pdo)['max_attempts'] - 1) : 2;
    try { $ever = []; $qe = $pdo->query("SELECT DISTINCT phone FROM wa_messages WHERE phone IN ($pin) AND dir = 'out' AND status IN ('delivered', 'read')"); foreach ($qe->fetchAll(PDO::FETCH_COLUMN) as $p) $ever[(string)$p] = 1;
        $ordMap = function_exists('wa_util_orders') ? wa_util_orders($pdo, max(1, (int)$cfg['ord_days'])) : [];
        $items = wa_ru_lane_order($items, $ct, $ever, is_array($ordMap) ? $ordMap : [], $nowTs - max(1, (int)$cfg['ask_days']) * 86400);
    } catch (Throwable $e) { }
    $now = date('Y-m-d H:i:s', $nowTs); $seen = []; $rot = 0; $stop = false; $sw = [];
    foreach ($targets as $nid => $left) {
        if ($stop) break;
        $q5 = $pdo->prepare("SELECT * FROM wa_numbers WHERE id = ?"); $q5->execute([$nid]); $n = $q5->fetch(); if (!$n || !empty($n['retired'])) continue;
        if (($st[$nid] ?? '') !== 'CONNECTED') { $o['note'] = 'number #' . $nid . ' is not connected at Meta'; continue; }
        $waba = wa_waba_of($n); $poolN = array_values(array_filter($pool, fn($z) => in_array($waba, array_map('strval', (array)($z['ok_wabas'] ?? [])), true)));
        if (!$poolN) { $o['note'] = 'number #' . $nid . ': no utility message approved on its WhatsApp account yet'; continue; }
        $num = ['id' => (int)$n['id'], 'phone_id' => (string)$n['phone_id']]; $round = 0; $rcap = max(3, min(20, (int)ceil(((int)($hrly[$nid] ?? 0)) / 6)));
        foreach ($items as $it) {
            if ($left <= 0 || $round >= $rcap) break;
            $ph = (string)$it['phone']; $iid = (int)$it['id']; $ec = (int)$it['err_code']; if ((string)$it['status'] === 'skipped' && $ec === 131026) $ec = 131050;
            if (isset($lineup[$ph])) { $sw['in the line-up of a campaign'] = ($sw['in the line-up of a campaign'] ?? 0) + 1; continue; }
            if (isset($seen[$ph]) || isset($recent[$ph]) || isset($got[$ph])) { $sw[isset($got[$ph]) ? 'delivered another way' : 'already a message in 24 h'] = ($sw[isset($got[$ph]) ? 'delivered another way' : 'already a message in 24 h'] ?? 0) + 1; continue; }
            $cls = wa_ru_class($ec); if ($cls === 'never') { $sw['Meta will not deliver'] = ($sw['Meta will not deliver'] ?? 0) + 1; continue; }
            $c = $ct[$ph] ?? null; if (!$c || (int)$c['optout'] === 1) { $sw['no contact / opted out'] = ($sw['no contact / opted out'] ?? 0) + 1; continue; }
            if (!empty($c['last_in_at']) && !empty($it['sent_at']) && strtotime((string)$c['last_in_at']) > strtotime((string)$it['sent_at'])) { $sw['wrote back'] = ($sw['wrote back'] ?? 0) + 1; continue; }
            $failedAt = !empty($it['sent_at']) ? strtotime((string)$it['sent_at']) : 0;
            if ($cls === 'now') { if ($failedAt > $nowTs - $cfg['wait_min'] * 60) { $sw['waiting a little first'] = ($sw['waiting a little first'] ?? 0) + 1; continue; } }
            else { $r = $rec[$iid] ?? null; $rn = $r ? (int)$r['n'] : 0; if (($recOn && $rn < $recTries) || ($r && strtotime((string)$r['last']) > $nowTs - 3600)) { $sw['recovery from another number goes first'] = ($sw['recovery from another number goes first'] ?? 0) + 1; continue; } }
            $rot++; $ctm = ['phone' => $ph, 'name' => (string)($c['name'] ?? $it['name'] ?? ''), 'optout' => 0, 'last_in_at' => $c['last_in_at'] ?? null];
            $pk = wa_util_pick($pdo, in_array($ec, WA_RU_MARKETING_ONLY, true) ? array_values(array_filter($poolN, fn($z) => empty($z['as_marketing']))) : $poolN, $ctm, $cfg['ord_days'], $nowTs, $rot, $cfg['ask_days'], true);
            if (!$pk) { $sw['no approved utility message fits'] = ($sw['no approved utility message fits'] ?? 0) + 1; continue; }
            $seen[$ph] = 1; $round++; $left--;
            [$ok, $rr, $ecs] = wa_send_tpl_one($pdo, ['phone' => $ph, 'wa_id' => (string)($c['wa_id'] ?? ''), 'camp_optout' => (int)($c['camp_optout'] ?? 0)], $pk['t'], $num, $pk['vars'], 'recover');
            try { $pdo->prepare("INSERT IGNORE INTO wa_ru_log (camp_id, item_id, phone, kind, number_id, tpl_id, wamid, ok, err_code, first_code, err, at, attempt, vars_json) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)")
                ->execute([(int)$it['camp_id'], $iid, $ph, (string)$pk['kind'], (int)$nid, (int)$pk['t']['id'], $ok ? (string)$rr : '', $ok ? 1 : 0, $ok ? 0 : (int)$ecs, $ec, $ok ? '' : mb_substr((string)$rr, 0, 190), $now, json_encode($pk['vars'], JSON_UNESCAPED_UNICODE)]); } catch (Throwable $e) { }
            if ($ok) $o['sent']++; else { $o['failed']++; if (in_array((int)$ecs, [131048, 130429, 131056], true)) { if ((int)$ecs === 131048) { wa_ru_ramp_back($pdo, 'spam'); setting_set($pdo, 'wa_ru_pause_until', (string)($nowTs + 4 * 3600)); } $stop = true; break; } }
        }
        if (isset($w[$nid])) $w[$nid] = max(0, (int)$w[$nid] - $round);
    }
    try { setting_set($pdo, 'wa_ru_warm', json_encode((object)$w)); } catch (Throwable $e) { }
    try { setting_set($pdo, 'wa_ru_warm_last', json_encode(['at' => $nowTs, 'targets' => $targets, 'looked' => count($items), 'sent' => $o['sent'], 'failed' => $o['failed'], 'why' => $sw])); } catch (Throwable $e) { }   /* what the last round saw, for the 20-minute report */
    if ($o['sent'] || $o['failed']) { try { wa_log($pdo, 'campaign', $o['sent'] > 0, 'First messages from the new numbers: ' . $o['sent'] . ' sent, ' . $o['failed'] . ' failed (left: ' . json_encode((object)$w) . ')'); } catch (Throwable $e) { } }
    return $o;
}

/**
 * Slow climb of the hourly allowance of NEW numbers (setting wa_ru_new_hourly = {"10": 10, ...}); owner 22 Nov 2026: "send few, raise the limit slowly".
 * Every 30 minutes: when a number used at least 70% of its hour (>= 7 sent in the last hour) and at most 5% failed, it goes up by half (at least +10), never above
 * 1,700 an hour; with 20+ sent and more than 5% failed it is halved (never below 10). Setting wa_ru_new_ramp_off=1 switches the climb off.
 */
function wa_ru_new_ramp(PDO $pdo, int $nowTs): void
{
    if ((string)setting_get($pdo, 'wa_ru_new_ramp_off', '0') === '1') return;
    if ((int)setting_get($pdo, 'wa_ru_new_ramp_at', '0') > $nowTs - 1800) return;
    setting_set($pdo, 'wa_ru_new_ramp_at', (string)$nowTs);
    try {   /* owner 22 Nov 2026: number 11 (opened with 250 messages a day, tier_manual): once a day, when the number is GREEN and used 70%+ of its day, the daily limit doubles (max 10,000) */
        if ((int)setting_get($pdo, 'wa_t11_at', '0') < $nowTs - 22 * 3600 && (string)setting_get($pdo, 'wa_open11_2211', '') === '1') {
            $hj = json_decode((string)setting_get($pdo, 'wa_health', ''), true); $q11 = strtoupper((string)(($hj[11]['quality'] ?? ($hj['11']['quality'] ?? '')))); $n11 = $pdo->query("SELECT * FROM wa_numbers WHERE id = 11")->fetch(); $tm = (int)($n11['tier_manual'] ?? 0);
            if ($tm > 0 && $tm < 10000 && $q11 === 'GREEN') { $u = $pdo->prepare("SELECT COUNT(*) FROM wa_messages WHERE number_id = 11 AND dir = 'out' AND mtype = 'template' AND ts >= ?"); $u->execute([date('Y-m-d H:i:s', $nowTs - 86400)]);
                if ((int)$u->fetchColumn() >= (int)ceil($tm * 0.7)) { $pdo->prepare("UPDATE wa_numbers SET tier_manual = ? WHERE id = 11")->execute([min(10000, $tm * 2)]); setting_set($pdo, 'wa_t11_at', (string)$nowTs); try { wa_log($pdo, 'campaign', true, 'Number 11: the daily limit is now ' . min(10000, $tm * 2)); } catch (Throwable $e) { } } }
        }
    } catch (Throwable $e) { }
    $h = json_decode((string)setting_get($pdo, 'wa_ru_new_hourly', ''), true); if (!is_array($h) || !$h) return; $ch = false;
    foreach ($h as $nid => $hv) {
        $hv = (int)$hv; if ($hv <= 0) continue;
        $q = $pdo->prepare("SELECT COUNT(*) n, SUM(ok = 0) f FROM wa_ru_log WHERE number_id = ? AND at >= ?"); $q->execute([(int)$nid, date('Y-m-d H:i:s', $nowTs - 3600)]); $r = $q->fetch();
        $n = (int)($r['n'] ?? 0); $f = (int)($r['f'] ?? 0); $nh = $hv;
        if ($n >= 20 && $f * 20 > $n) $nh = max(10, (int)floor($hv / 2));
        elseif ($n >= (int)ceil($hv * 0.7) && $f * 20 <= $n) $nh = min(4000, $hv + max(10, (int)floor($hv / 2)));
        if ($nh !== $hv) { $h[$nid] = $nh; $ch = true; }
    }
    if ($ch) { setting_set($pdo, 'wa_ru_new_hourly', json_encode((object)$h)); try { wa_log($pdo, 'campaign', true, 'New numbers: hourly allowance now ' . json_encode((object)$h)); } catch (Throwable $e) { } }
}

/** ROUTE: people the campaign already KNEW Meta would hold or block for marketing (held in the last days / stopped marketing) are skipped before sending: they get the utility follow-up instead of nothing. */
function wa_ru_known_sql(): string
{
    return "(i.status = 'skipped' AND ((i.err_code = 131049 AND i.err LIKE 'Held by Meta again%') OR (i.err_code = 131026 AND EXISTS (SELECT 1 FROM wa_unreach u WHERE u.phone COLLATE utf8mb4_unicode_ci = i.phone COLLATE utf8mb4_unicode_ci AND u.code = 131050) AND NOT EXISTS (SELECT 1 FROM wa_unreach u2 WHERE u2.phone COLLATE utf8mb4_unicode_ci = i.phone COLLATE utf8mb4_unicode_ci AND u2.code = 131026))))";
}
/** Per campaign, for the colour line: utility sent by Module B, utility delivered (Module B + the campaign's own utility share). */
function wa_ru_counts(PDO $pdo, array $ids): array
{
    $ids = array_values(array_filter(array_map('intval', $ids))); if (!$ids || !wa_ru_tables($pdo)) return [];
    $in = implode(',', $ids); $o = []; $z = ['ru_sent' => 0, 'ru_del' => 0, 'ru_fail' => 0, 'mix_sent' => 0, 'mix_del' => 0, 'ru_replied' => 0, 'ru_recent' => 0, 'ru_wait' => 0];
    try { foreach ($pdo->query("SELECT r.camp_id, COUNT(*) AS n, SUM(m.status IN ('delivered', 'read')) AS d, SUM(r.ok = 0 OR m.status = 'failed') AS f, SUM(r.at >= DATE_SUB(NOW(), INTERVAL 30 MINUTE)) AS rec FROM wa_ru_log r LEFT JOIN wa_messages m ON m.wamid = r.wamid AND r.wamid <> '' WHERE r.camp_id IN ($in) GROUP BY r.camp_id")->fetchAll() as $r) $o[(int)$r['camp_id']] = ['ru_sent' => (int)$r['n'], 'ru_del' => (int)$r['d'], 'ru_fail' => (int)$r['f'], 'ru_recent' => (int)$r['rec']] + $z; } catch (Throwable $e) { }
    try { foreach ($pdo->query("SELECT l.camp_id, COUNT(DISTINCT l.phone) AS n FROM wa_ru_log l JOIN wa_messages m ON m.phone COLLATE utf8mb4_unicode_ci = l.phone COLLATE utf8mb4_unicode_ci AND m.dir = 'in' AND m.ts > l.at AND m.ts <= DATE_ADD(l.at, INTERVAL 2 DAY) WHERE l.camp_id IN ($in) AND l.ok = 1 GROUP BY l.camp_id")->fetchAll() as $r) { $c = (int)$r['camp_id']; $o[$c] = ($o[$c] ?? $z); $o[$c]['ru_replied'] = (int)$r['n']; } } catch (Throwable $e) { }   // 💬 people who wrote back within 2 days of the Module B utility message (counted from the utility, not from the marketing)
    try { foreach ($pdo->query("SELECT i.camp_id, COUNT(*) AS n FROM wa_camp_items i WHERE i.camp_id IN ($in) AND i.status = 'failed' AND i.err_code NOT IN (131049, 131026, 131021, 131051, 100, 131008, 131009, 131047, 131048) AND i.sent_at >= DATE_SUB(NOW(), INTERVAL 90 MINUTE) AND COALESCE(i.variant, 'M') <> 'U' AND NOT EXISTS (SELECT 1 FROM wa_ru_log l WHERE l.item_id = i.id) GROUP BY i.camp_id")->fetchAll() as $r) { $c = (int)$r['camp_id']; $o[$c] = ($o[$c] ?? $z); $o[$c]['ru_wait'] = (int)$r['n']; } } catch (Throwable $e) { }   // 💸 failed people (last 90 minutes, not Meta-held, reachable) who have not got the utility message yet: their campaign is still "in process"
    try { foreach ($pdo->query("SELECT i.camp_id, COUNT(*) AS n, SUM(m.status IN ('delivered', 'read')) AS d FROM wa_camp_items i LEFT JOIN wa_messages m ON m.wamid = i.wamid AND i.wamid <> '' WHERE i.camp_id IN ($in) AND i.variant = 'U' AND i.status = 'sent' GROUP BY i.camp_id")->fetchAll() as $r) { $c = (int)$r['camp_id']; $o[$c] = ($o[$c] ?? $z); $o[$c]['mix_sent'] = (int)$r['n']; $o[$c]['mix_del'] = (int)$r['d']; } } catch (Throwable $e) { }
    try { foreach ($pdo->query("SELECT i.camp_id, SUM(i.status = 'sent') AS sn, SUM(i.status = 'sent' AND m.status IN ('delivered', 'read')) AS d, SUM(i.status = 'failed') AS f FROM wa_camp_items i JOIN wa_templates t ON t.id = i.tpl_used AND t.category = 'UTILITY' LEFT JOIN wa_messages m ON m.wamid = i.wamid AND i.wamid <> '' WHERE i.camp_id IN ($in) AND i.tpl_used > 0 AND COALESCE(i.variant, 'M') <> 'U' GROUP BY i.camp_id")->fetchAll() as $r) { $c = (int)$r['camp_id']; $o[$c] = ($o[$c] ?? $z); $o[$c]['ut_del'] = (int)$r['d']; $o[$c]['ut_wait'] = max(0, (int)$r['sn'] - (int)$r['d']); $o[$c]['ut_fail'] = (int)$r['f']; } } catch (Throwable $e) { }   /* campaign messages sent with a UTILITY template (marked in tpl_used): delivered / sent-not-confirmed / failed, for the blue part of the colour line */
    return $o;
}
/** Where the utility messages are at Meta (made in the last 3 days): approved / waiting / rejected / not sent yet, with the newest ones listed. */
function wa_ru_approval(PDO $pdo): array
{
    $o = ['total' => 0, 'approved' => 0, 'waiting' => 0, 'error' => 0, 'rejected' => 0, 'draft' => 0, 'list' => [], 'last_make' => (int)setting_get($pdo, 'wa_ru_draft_at', '0'), 'backfill' => wa_ru_backfill_counts($pdo), 'eta' => wa_ru_eta($pdo), 'learn' => (function () use ($pdo) { wa_ru_load_util($pdo); if (!function_exists('wa_util_learn')) return null; $l = wa_util_learn($pdo); return ['appr' => $l['appr'], 'rej' => $l['rej'], 'rate' => $l['rate'], 'strict' => $l['strict'], 'bad' => $l['bad']]; })(), 'make_last' => json_decode((string)setting_get($pdo, 'wa_ru_make_last', ''), true)];
    try {
        $q = $pdo->prepare("SELECT t.id, t.name, t.created_at, t.relabelled_at, GROUP_CONCAT(w.status) AS st FROM wa_templates t LEFT JOIN wa_tpl_waba w ON w.tpl_id = t.id WHERE t.category = 'UTILITY' AND t.created_at >= ? GROUP BY t.id ORDER BY t.id DESC LIMIT 60");
        $q->execute([date('Y-m-d H:i:s', time() - 3 * 86400)]);
        foreach ($q->fetchAll() as $r) {
            $st = array_filter(explode(',', strtoupper((string)$r['st']))); $o['total']++;
            if (!empty($r['relabelled_at'])) $k = 'rejected'; elseif (!$st) $k = 'draft'; elseif (in_array('APPROVED', $st, true)) $k = 'approved'; elseif (array_intersect(['PENDING', 'IN_APPEAL'], $st)) $k = 'waiting'; elseif (in_array('ERROR', $st, true)) $k = 'error'; else $k = 'rejected';
            $o[$k]++; if (count($o['list']) < 10) $o['list'][] = ['name' => (string)$r['name'], 'state' => $k, 'at' => (string)$r['created_at']];
        }
    } catch (Throwable $e) { }
    return $o;
}
/** Per campaign message: where its utility versions are at Meta — [tpl_id => ['approved' => n, 'waiting' => n, 'rejected' => n, 'draft' => n]]. */
function wa_ru_fam_states(PDO $pdo, array $tplIds): array
{
    wa_ru_load_util($pdo);
    $ids = array_values(array_unique(array_filter(array_map('intval', $tplIds)))); if (!$ids) return [];
    $o = []; foreach ($ids as $i) $o[$i] = ['approved' => 0, 'waiting' => 0, 'error' => 0, 'rejected' => 0, 'moved' => 0, 'paused' => 0, 'draft' => 0, 'items' => []];
    try {
        $q = $pdo->query("SELECT m.id AS tid, t.id AS uid, t.name AS nm, t.created_at AS ca, t.relabelled_at AS rl, GROUP_CONCAT(CONCAT(w.status, ':', LEFT(w.reason, 140)) SEPARATOR '|') AS st FROM wa_templates m JOIN wa_templates t ON t.category = 'UTILITY' AND t.family_id = COALESCE(NULLIF(m.family_id, 0), m.id)
            LEFT JOIN wa_tpl_waba w ON w.tpl_id = t.id WHERE m.id IN (" . implode(',', $ids) . ") GROUP BY m.id, t.id, t.name, t.created_at, t.relabelled_at ORDER BY t.id DESC");
        foreach ($q->fetchAll() as $r) {
            $rows = array_filter(explode('|', (string)$r['st'])); $stt = []; $why = '';
            foreach ($rows as $x) { $p2 = explode(':', $x, 2); $stt[] = strtoupper($p2[0]); }
            $reasonOf = function (array $want) use ($rows) { foreach ($rows as $x) { $p2 = explode(':', $x, 2); if (in_array(strtoupper($p2[0]), $want, true) && trim((string)($p2[1] ?? '')) !== '') return trim((string)$p2[1]); } return ''; };
            if (!empty($r['rl'])) { $k = 'moved'; }
            elseif (!$stt) { $k = 'draft'; }
            elseif (in_array('APPROVED', $stt, true)) { $k = 'approved'; }
            elseif (array_intersect(['PENDING', 'IN_APPEAL'], $stt)) { $k = 'waiting'; }
            elseif (in_array('ERROR', $stt, true)) { $k = 'error'; $why = $reasonOf(['ERROR']); }
            elseif (in_array('REJECTED', $stt, true)) { $why = $reasonOf(['REJECTED']); $k = (function_exists('wa_util_is_creation_error') && wa_util_is_creation_error($why)) || stripos($why, 'Unsupported post request') === 0 ? 'error' : 'rejected'; }
            else { $k = 'paused'; $why = $reasonOf(['PAUSED', 'DISABLED', 'FLAGGED']); }
            $o[(int)$r['tid']][$k]++; if (count($o[(int)$r['tid']]['items']) < 8) $o[(int)$r['tid']]['items'][] = ['name' => (string)$r['nm'], 'state' => $k, 'at' => (string)$r['ca'], 'why' => mb_substr($why, 0, 140)];
        }
    } catch (Throwable $e) { }
    return $o;
}
/** How many of the people a utility message could really be sent to (its variables must be true for them): an order message needs an order, a perfume message an enquiry, a name-only message fits everybody.
 *  $sp = wa_util_split() of the people: ask / order / none. $mine = a version of the campaign's own message (it may use an enquiry OR an order). */
function wa_ru_fit(array $labels, int $nvars, array $sp, int $tot, bool $mine): int
{
    $labels = array_map('strtolower', array_map('strval', $labels)); $ask = (int)($sp['ask'] ?? 0); $ord = (int)($sp['order'] ?? 0);
    if ($nvars <= 0 || ($nvars === 1 && (!$labels || $labels === ['name']))) return $tot;   // only the name (or nothing): everybody
    if (in_array('order', $labels, true)) return $ord;
    if (in_array('perfume', $labels, true)) return $mine ? $ask + $ord : $ask;
    if (in_array('date', $labels, true)) return $ask;
    return $mine ? $ask + $ord : $ask;
}
/** Campaigns started again "as utility": what happened since — waiting, utility sent / delivered, left out because no chosen message fits. [camp_id => [...]] */
function wa_ru_restart_stats(PDO $pdo, array $ids): array
{
    $ids = array_values(array_filter(array_map('intval', $ids))); if (!$ids) return []; $o = [];
    try {
        foreach ($pdo->query("SELECT id, extra FROM wa_campaigns WHERE id IN (" . implode(',', $ids) . ") AND extra LIKE '%u_restart%'")->fetchAll() as $r) {
            $x = json_decode((string)$r['extra'], true); $rs = is_array($x) ? ($x['u_restart'] ?? null) : null; if (!is_array($rs) || empty($rs['at'])) continue; $cid = (int)$r['id']; $at = (string)$rs['at'];
            $q = $pdo->prepare("SELECT SUM(status IN ('queued', 'sending')) AS w, SUM(variant = 'U' AND status = 'sent' AND sent_at >= ?) AS us, SUM(COALESCE(variant, 'M') <> 'U' AND status = 'sent' AND sent_at >= ? AND tries <= 1 AND 0) AS ms, SUM(status = 'skipped' AND err IN ('No chosen utility message fits this person', 'Already delivered a message of ours')) AS k, SUM(status = 'failed' AND variant = 'U' AND sent_at >= ?) AS uf FROM wa_camp_items WHERE camp_id = ?");
            $q->execute([$at, $at, $at, $cid]); $a = $q->fetch();
            $d = $pdo->prepare("SELECT COUNT(*) FROM wa_camp_items i JOIN wa_messages m ON m.wamid = i.wamid AND i.wamid <> '' WHERE i.camp_id = ? AND i.variant = 'U' AND i.sent_at >= ? AND m.status IN ('delivered', 'read')"); $d->execute([$cid, $at]);
            $o[$cid] = ['at' => $at, 'n' => (int)($rs['n'] ?? 0), 'waiting' => (int)$a['w'], 'u_sent' => (int)$a['us'], 'u_del' => (int)$d->fetchColumn(), 'left_out' => (int)$a['k']];
        }
    } catch (Throwable $e) { }
    return $o;
}
/** ⏱ How long Meta really takes to approve a utility message in THIS account: made → approved, over the utility messages of the last 14 days that were approved (minutes). Remembered for 5 minutes.
 *  Returns ['n' => how many measured, 'median' => minutes, 'p90' => minutes, 'fast' => % approved within 10 minutes]; n < 5 means "not enough data yet". */
function wa_ru_eta(PDO $pdo): array
{
    $c = json_decode((string)setting_get($pdo, 'wa_ru_eta', ''), true); if (is_array($c) && (int)($c['at'] ?? 0) > time() - 300) return $c;
    $o = ['n' => 0, 'median' => null, 'p90' => null, 'fast' => null, 'at' => time()]; $m = [];
    try {
        $q = $pdo->prepare("SELECT TIMESTAMPDIFF(MINUTE, t.created_at, MIN(w.updated_at)) AS m FROM wa_templates t JOIN wa_tpl_waba w ON w.tpl_id = t.id AND w.status = 'APPROVED' WHERE t.category = 'UTILITY' AND t.created_at >= ? GROUP BY t.id HAVING m BETWEEN 0 AND 2880");
        $q->execute([date('Y-m-d H:i:s', time() - 14 * 86400)]); foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $v) $m[] = (int)$v;
    } catch (Throwable $e) { }
    if ($m) { sort($m); $n = count($m); $o['n'] = $n; $o['median'] = $m[(int)floor(($n - 1) * 0.5)]; $o['p90'] = $m[(int)floor(($n - 1) * 0.9)]; $o['fast'] = (int)round(100 * count(array_filter($m, fn($x) => $x <= 10)) / $n); }
    try { setting_set($pdo, 'wa_ru_eta', json_encode($o)); } catch (Throwable $e) { }
    return $o;
}
/** For the screen: each number with its utility delivery of the last 3 hours and whether it is resting. */
function wa_ru_number_view(PDO $pdo): array
{
    $st = wa_ru_numbers($pdo, time(), false); $o = [];
    try { foreach ($pdo->query("SELECT id, label, display FROM wa_numbers ORDER BY id")->fetchAll() as $n) { $id = (int)$n['id']; if (!isset($st[$id])) continue; $o[] = ['label' => (string)($n['label'] !== '' ? $n['label'] : ($n['display'] ?: 'Number ' . $id)), 'n' => $st[$id]['n'], 'pct' => $st[$id]['pct'], 'rest_until' => $st[$id]['rest_until'] ?? 0]; } } catch (Throwable $e) { }
    return $o;
}
/** Approved utility versions of the messages used by today's campaigns (remembered for 2 minutes). */
function wa_ru_fam_count(PDO $pdo): int
{
    wa_ru_load_util($pdo);
    return (int)hrms_memo('wa_ru_fam', 120, function () use ($pdo) { return wa_ru_fam_calc($pdo); });
}
function wa_ru_fam_calc(PDO $pdo): int
{
    $n = 0; $from = function_exists('wa_bizday_start') ? wa_bizday_start($pdo) : date('Y-m-d 10:00:00');
    try { $q = $pdo->prepare("SELECT DISTINCT tpl_id FROM wa_campaigns WHERE COALESCE(started_at, created_at) >= ? LIMIT 30"); $q->execute([$from]);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $tp) if (function_exists('wa_util_usable')) $n += count(wa_util_usable($pdo, (int)$tp)); } catch (Throwable $e) { }
    return $n;
}
/** What is waiting today (the business day), by reason — remembered for 15 minutes. */
function wa_ru_diag(PDO $pdo, int $ordDays): array
{
    // ⚡ remembered 2 minutes, in a shared file: ONE request works it out (14 s on a busy day); the others use the last copy meanwhile (it was kept in the settings table: every save made every page read the whole table again)
    return hrms_memo('wa_ru_diag_' . $ordDays . '_' . (function_exists('wa_bizday_start') ? md5(wa_bizday_start($pdo)) : date('Ymd')), 900, function () use ($pdo, $ordDays) { return wa_ru_diag_calc($pdo, $ordDays); });   // ⚡ 5 → 15 minutes: it is only the 'waiting today, by reason' panel; the count takes 14 s on a busy day
}
function wa_ru_diag_calc(PDO $pdo, int $ordDays): array
{
    $from = function_exists('wa_bizday_start') ? wa_bizday_start($pdo) : date('Y-m-d 10:00:00');
    $o = ['failed_total' => 0, 'never' => 0, 'now' => 0, 'after_rec' => 0, 'util_ok' => 0, 'util_no' => 0, 'done' => 0, 'from' => $from, 'at' => time()];
    try {
        // ⚡ the OR across two tables made MySQL read all 2 million rows of wa_camp_items (EXPLAIN: ALL). Two separate reads (campaigns started today via camp_id, items sent today via the new index k_sent) joined with UNION give the same rows.
        $__rest = "COALESCE(i.variant, 'M') <> 'U' AND (i.status = 'failed' OR (i.status IN ('retry', 'sent') AND i.last_status = 'failed') OR " . wa_ru_known_sql() . ")";
        $q = $pdo->prepare("SELECT x.err_code, COUNT(*) AS n FROM (SELECT i.id, i.err_code FROM wa_camp_items i JOIN wa_campaigns c ON c.id = i.camp_id WHERE c.started_at >= ? AND " . $__rest . " UNION SELECT i.id, i.err_code FROM wa_camp_items i JOIN wa_campaigns c ON c.id = i.camp_id WHERE i.sent_at >= ? AND " . $__rest . ") x GROUP BY x.err_code"); $q->execute([$from, $from]);
        foreach ($q->fetchAll() as $r) { $n = (int)$r['n']; $o['failed_total'] += $n; $cl = wa_ru_class((int)$r['err_code']); if ($cl === 'never') $o['never'] += $n; elseif ($cl === 'now') $o['now'] += $n; else $o['after_rec'] += $n; }
        if (wa_ru_tables($pdo)) { $q = $pdo->prepare("SELECT COUNT(*) FROM wa_ru_log WHERE at >= ?"); $q->execute([$from]); $o['done'] = (int)$q->fetchColumn(); }
        $__rest2 = "COALESCE(i.variant, 'M') <> 'U' AND (i.status = 'failed' OR (i.status IN ('retry', 'sent') AND i.last_status = 'failed')) AND i.err_code NOT IN (" . (function_exists('wa_rec_never_sql') ? implode(',', array_diff(WA_REC_NEVER, WA_RU_MARKETING_ONLY)) : '0') . ")";
        $q = $pdo->prepare("SELECT x.p FROM (SELECT i.phone AS p FROM wa_camp_items i JOIN wa_campaigns c ON c.id = i.camp_id WHERE c.started_at >= ? AND " . $__rest2 . " UNION SELECT i.phone AS p FROM wa_camp_items i JOIN wa_campaigns c ON c.id = i.camp_id WHERE i.sent_at >= ? AND " . $__rest2 . ") x LIMIT 6000"); $q->execute([$from, $from]);
        $ph = array_map('strval', $q->fetchAll(PDO::FETCH_COLUMN));
        if ($ph && function_exists('wa_util_split')) { $sp = wa_util_split($pdo, $ph, $ordDays, (int)wa_ru_cfg($pdo)['ask_days']); $o['util_ok'] = (int)$sp['ask'] + (int)$sp['order'] + (int)$sp['none']; $o['util_no'] = 0; }
    } catch (Throwable $e) { }
    return $o;
}
/** Everything the status line / card shows: settings, the last round, and how it did in a time range (default: the business day). */
function wa_ru_status(PDO $pdo, string $from = '', string $to = ''): array
{
    $cfg = wa_ru_cfg($pdo); $last = null; try { $l = json_decode((string)setting_get($pdo, 'wa_ru_last', ''), true); if (is_array($l)) $last = $l; } catch (Throwable $e) { }
    $from = $from !== '' ? $from : (function_exists('wa_bizday_start') ? wa_bizday_start($pdo) : date('Y-m-d 10:00:00')); $to = $to !== '' ? $to : date('Y-m-d H:i:s', time() + 60);
    $o = ['tried' => 0, 'delivered' => 0, 'failed' => 0, 'waiting' => 0, 'by_kind' => ['ask' => 0, 'order' => 0]];
    if (wa_ru_tables($pdo)) {
        try { $q = $pdo->prepare("SELECT r.kind, COUNT(*) AS n, SUM(m.status IN ('delivered', 'read')) AS d, SUM(r.ok = 0 OR m.status = 'failed') AS f FROM wa_ru_log r LEFT JOIN wa_messages m ON m.wamid = r.wamid AND r.wamid <> '' WHERE r.at >= ? AND r.at < ? GROUP BY r.kind"); $q->execute([$from, $to]);
            foreach ($q->fetchAll() as $r) { $o['tried'] += (int)$r['n']; $o['delivered'] += (int)$r['d']; $o['failed'] += (int)$r['f']; if (isset($o['by_kind'][(string)$r['kind']])) $o['by_kind'][(string)$r['kind']] = (int)$r['n']; } } catch (Throwable $e) { }
        $o['waiting'] = max(0, $o['tried'] - $o['delivered'] - $o['failed']);
    }
    return ['on' => $cfg['on'], 'paused' => $cfg['pause_until'] > time(), 'hourly' => $cfg['hourly'], 'wait_min' => $cfg['wait_min'], 'ord_days' => $cfg['ord_days'], 'pool' => count(wa_ru_pool($pdo)), 'fam' => wa_ru_fam_count($pdo), 'pool_made' => count(wa_ru_pool_made($pdo)), 'pool_total' => function_exists('wa_util_pool_defs') ? count(wa_util_pool_defs()) : 6, 'diag' => ($dg = wa_ru_diag($pdo, $cfg['ord_days'])), 'plan' => wa_ru_plan($pdo, $cfg, $dg), 'numbers' => wa_ru_number_view($pdo), 'approval' => wa_ru_approval($pdo), 'ask_days' => $cfg['ask_days'], 'make_on' => $cfg['make_on'], 'range' => $o, 'last' => $last, 'now' => time()];
}

}   // function_exists guard
