<?php
/**
 * wa.php — WhatsApp Cloud API inside the HRMS (Step 1: plumbing).
 * Included from api.php by ONE line (see the install note) and answers only the actions that start with "wa.".
 *
 *   wa.webhook      GET  Meta's "verify" call · POST every incoming message / delivery status (no login; checked with the app secret)
 *   wa.status       GET  config check + counts + log (?test=1 also asks Meta about the number and the webhook)      [Admin / HR]
 *   wa.subscribe    POST connect this WhatsApp account to the webhook                                              [Admin / HR]
 *   wa.register     POST {pin} register the number on the Cloud API                                                [Admin / HR]
 *   wa.quick_list / wa.quick_save / wa.quick_del   quick replies (list: any login · save/delete: Admin / HR)
 *   wa.chats        GET  {scope: mine|unassigned|all|closed|emp, emp, q}  the customer list, newest first (+ counts). A salesperson sees only their own.
 *   wa.chat         GET  {phone}  the full chat of ONE customer — all numbers merged into one timeline
 *   wa.send         POST {phone, text}  reply from the number the customer last used (inside the 24-hour window)
 *   wa.people       GET  salespeople: present today, open chats, and the recommended one                            [Admin / HR / sales head]
 *   wa.assign       POST {phone, emp_id}  hand a chat to a person (0 = unassigned) — logged, the person gets a push   [Admin / HR / sales head]
 *   wa.transfer     POST {phone, emp_id}  the holder of a chat hands it to a colleague
 *   wa.optin        POST {phone, opted_in}  the "Opted in" switch
 *   wa.close / wa.reopen  POST {phone}  close or re-open a chat (the assignee or an admin)
 *   wa.tag          POST {phone, force}  Claude's tag + short summary of the chat
 *   wa.tpl_*        pre-made messages (templates) — see wa_tpl.php
 *   wa.overview / wa.send_media   the WhatsApp console: counters + number health, and photo / video / document sending — see wa_console.php
 *   wa.media        GET  {id}  a photo / voice note / document, fetched through the server (the token never reaches the browser)
 *   wa.numbers … wa.reports   numbers & profile, contacts, team & routing, media library, follow-ups, campaigns, reports — see wa_more.php / wa_media.php / wa_camp.php
 *
 * ONE CUSTOMER = ONE PHONE NUMBER. Customers are keyed by the last 10 digits of their phone, whichever of your numbers they write to,
 * so a chat that started on number A and continues on number B is one conversation, with each message tagged with its own number.
 * Secrets live only in config.php: WA_TOKEN, WA_PHONE_ID, WA_WABA_ID, WA_APP_SECRET, WA_VERIFY_TOKEN (optional: WA_GRAPH, default v21.0).
 */
if (!function_exists('wa_key')) {

if (!function_exists('wa_raw')) { function wa_raw(string $s, int $code = 200): void { http_response_code($code); header('Content-Type: text/plain; charset=utf-8'); echo $s; exit; } }
/** 🛡 Is the server far above its normal load (load average over 4× the CPU cores, at least 8)? Then Meta's webhook gets a quick "busy" (Meta keeps the receipt and sends it again later) and the sending requests skip a turn, so they cannot fill every PHP worker and freeze the whole HRMS. Costs no database call. */
if (!function_exists('wa_overloaded')) { function wa_overloaded(): bool {
    static $r = null; if ($r !== null) return $r; $r = false;
    try { if (!function_exists('sys_getloadavg')) return $r; $l = sys_getloadavg(); if (!$l) return $r; $n = 0; $c = @file_get_contents('/proc/cpuinfo'); if ($c !== false) $n = substr_count($c, "\nprocessor"); $n = max(1, $n + (strpos((string)$c, 'processor') === 0 ? 1 : 0)); $r = (float)$l[0] > max(8.0, 4.0 * $n); } catch (Throwable $e) { }
    return $r;
} }

/** The customer key: last 10 digits of the phone ("+91 97123 59275", "09712359275", "919712359275" → 9712359275). */
/** 🚫 People Meta would not deliver to (held for too many marketing messages, not on WhatsApp, stopped marketing, in an experiment): one row per phone with the newest reason, so campaigns can leave them out. */
function wa_unreach_tables(PDO $pdo): bool
{
    static $ok = null; if ($ok !== null) return $ok;
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS wa_unreach (phone VARCHAR(12) NOT NULL PRIMARY KEY, code INT NOT NULL DEFAULT 0, at DATETIME NOT NULL, KEY k_at (at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); return $ok = true; } catch (Throwable $e) { return $ok = false; }
}
function wa_unreach_note(PDO $pdo, string $phone, int $code): void
{
    if ($phone === '' || !in_array($code, [131049, 131048, 131026, 131050, 130472], true)) return;
    if (!wa_unreach_tables($pdo)) return;
    try { $pdo->prepare("INSERT INTO wa_unreach (phone, code, at) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE code = VALUES(code), at = NOW()")->execute([$phone, $code]); } catch (Throwable $e) { }
}
function wa_key($n): string { $d = preg_replace('/\D+/', '', (string)$n) ?? ''; return strlen($d) > 10 ? substr($d, -10) : $d; }
if (!function_exists('wa_body')) { function wa_body(): string { return (string)file_get_contents('php://input'); } }
function wa_cfg_val(string $k): string { if (!defined($k)) return ''; $v = trim((string)constant($k)); return (stripos($v, 'paste-') === 0 || stripos($v, 'any-long-random') === 0) ? '' : $v; }
function wa_graph(): string { $g = wa_cfg_val('WA_GRAPH'); return $g !== '' ? $g : 'v21.0'; }

function wa_tables(PDO $pdo): bool
{
    static $ok = null; if ($ok !== null) return $ok; if (function_exists('schema_done') && schema_done($pdo, __FUNCTION__, __FILE__)) return $ok = true;   // tables already set up for this upload
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS wa_numbers (
            id INT AUTO_INCREMENT PRIMARY KEY, phone_id VARCHAR(40) NOT NULL, display VARCHAR(30) NOT NULL DEFAULT '', label VARCHAR(60) NOT NULL DEFAULT '',
            panel VARCHAR(20) NOT NULL DEFAULT '', waba_id VARCHAR(30) NOT NULL DEFAULT '', provider VARCHAR(10) NOT NULL DEFAULT 'cloud', created_at DATETIME NULL, UNIQUE KEY uq_phone (phone_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS wa_contacts (
            phone VARCHAR(12) NOT NULL PRIMARY KEY, wa_id VARCHAR(20) NOT NULL DEFAULT '', name VARCHAR(120) NOT NULL DEFAULT '',
            first_seen DATETIME NULL, last_in_at DATETIME NULL, last_out_at DATETIME NULL, last_number_id INT NOT NULL DEFAULT 0,
            assigned_emp INT NOT NULL DEFAULT 0, state VARCHAR(12) NOT NULL DEFAULT 'unassigned', optout TINYINT NOT NULL DEFAULT 0,
            source VARCHAR(12) NOT NULL DEFAULT '', KEY k_last (last_in_at), KEY k_emp (assigned_emp)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS wa_messages (
            id BIGINT AUTO_INCREMENT PRIMARY KEY, wamid VARCHAR(120) NOT NULL DEFAULT '', phone VARCHAR(12) NOT NULL, number_id INT NOT NULL DEFAULT 0,
            dir VARCHAR(3) NOT NULL, mtype VARCHAR(16) NOT NULL DEFAULT 'text', body TEXT NULL, media_id VARCHAR(80) NOT NULL DEFAULT '', media_mime VARCHAR(60) NOT NULL DEFAULT '',
            status VARCHAR(12) NOT NULL DEFAULT 'received', who VARCHAR(10) NOT NULL DEFAULT 'customer', emp_id INT NOT NULL DEFAULT 0, ts DATETIME NULL,
            UNIQUE KEY uq_wamid (wamid), KEY k_phone (phone, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS wa_log (id INT AUTO_INCREMENT PRIMARY KEY, at DATETIME NULL, kind VARCHAR(16) NOT NULL, ok TINYINT NOT NULL DEFAULT 1, info VARCHAR(300) NOT NULL DEFAULT '') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS wa_quick (id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(60) NOT NULL, body TEXT NOT NULL, sort_order INT NOT NULL DEFAULT 0) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS wa_assign_log (id INT AUTO_INCREMENT PRIMARY KEY, phone VARCHAR(12) NOT NULL, from_emp INT NOT NULL DEFAULT 0, to_emp INT NOT NULL DEFAULT 0, by_emp INT NOT NULL DEFAULT 0, how VARCHAR(10) NOT NULL DEFAULT 'manual', at DATETIME NULL, KEY k_phone (phone)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // columns added after the first release — added once, only when missing
        foreach (['tag' => "VARCHAR(20) NOT NULL DEFAULT ''", 'summary' => "VARCHAR(600) NOT NULL DEFAULT ''", 'tagged_at' => 'DATETIME NULL', 'status' => "VARCHAR(8) NOT NULL DEFAULT 'open'",
                  'closed_at' => 'DATETIME NULL', 'assigned_at' => 'DATETIME NULL', 'ref_text' => "VARCHAR(200) NOT NULL DEFAULT ''", 'seen_msg_id' => 'BIGINT NOT NULL DEFAULT 0', 'camp_optout' => 'TINYINT NOT NULL DEFAULT 0'] as $col => $def) {
            try { $pdo->query("SELECT $col FROM wa_contacts LIMIT 0"); }
            catch (PDOException $e) {
                $pdo->exec("ALTER TABLE wa_contacts ADD COLUMN $col $def");
                if ($col === 'seen_msg_id') $pdo->exec("UPDATE wa_contacts SET seen_msg_id = (SELECT COALESCE(MAX(m.id), 0) FROM wa_messages m WHERE m.phone = wa_contacts.phone)");   // chats that already exist start as "read"
            }
        }
        foreach (['err' => "VARCHAR(200) NOT NULL DEFAULT ''", 'err_code' => 'INT NOT NULL DEFAULT 0', 'reply_to' => "VARCHAR(120) NOT NULL DEFAULT ''"] as $col => $def) {   // reply_to: the message the customer swiped to reply to (Meta's context.id)   // why Meta could not deliver a message (filled by the status webhook)
            try { $pdo->query("SELECT $col FROM wa_messages LIMIT 0"); } catch (PDOException $e) { try { $pdo->exec("ALTER TABLE wa_messages ADD COLUMN $col $def"); } catch (PDOException $e2) { } }
        }
        $ok = true; if (function_exists('schema_mark')) schema_mark($pdo, __FUNCTION__, __FILE__);
    } catch (PDOException $e) { $ok = false; }
    return $ok;
}
function wa_log(PDO $pdo, string $kind, bool $ok, string $info): void
{
    try { $pdo->prepare("INSERT INTO wa_log (at, kind, ok, info) VALUES (?, ?, ?, ?)")->execute([date('Y-m-d H:i:s'), $kind, $ok ? 1 : 0, mb_substr($info, 0, 300)]);
          if (mt_rand(1, 20) === 1) $pdo->exec("DELETE FROM wa_log WHERE id < (SELECT m FROM (SELECT MAX(id) - 300 AS m FROM wa_log) t)"); } catch (PDOException $e) { }   // ⚡ trimmed on every 20th line (it ran after EVERY line: the log holds about 300–320 lines instead of 300)
}

/** One HTTP call. Replaceable in tests (defined first by the test harness). Returns [httpCode, decodedJson|null, rawBody]. */
if (!function_exists('wa_http')) {
    function wa_http(string $method, string $url, array $headers = [], ?string $body = null, bool $rawOut = false): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
        if ($raw === false) return [0, ['error' => ['message' => 'Could not reach Meta: ' . $err]], ''];
        return [$code, $rawOut ? null : json_decode((string)$raw, true), (string)$raw];
    }
}
// ---------------------------------------------------------------------------------------------------------------- ⚡ media cache: customer photos / videos / documents
// Meta keeps a customer's file for about 30 days and every view used to download it again from Meta through PHP (slow for a video, and gone after 30 days).
// Now each file is downloaded ONCE to wa_files/cache (not reachable from the web, served only through wa.media with the login check) — new incoming files
// are fetched in the background (wa_mcache_prefetch, from the engine tick), so an unboxing video opens at once and stays available. Old files are removed after 90 days.
function wa_mcache_dir(): string
{
    $base = function_exists('wa_lib_dir') ? wa_lib_dir() : __DIR__ . '/wa_files'; if (!is_dir($base)) @mkdir($base, 0755, true);
    if (is_dir($base) && !is_file($base . '/.htaccess')) @file_put_contents($base . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n");
    $d = $base . '/cache'; if (!is_dir($d)) @mkdir($d, 0755, true); return $d;
}
/** [path, mime, error] — the cached file, downloaded from Meta first when it is not here yet. */
function wa_mcache_get(PDO $pdo, string $id): array
{
    $id = preg_replace('/[^0-9]/', '', $id); if ($id === '') return ['', '', 'No media id.'];
    $dir = wa_mcache_dir(); $f = $dir . '/' . $id . '.bin'; $mf = $dir . '/' . $id . '.mime';
    if (is_file($f) && filesize($f) > 0) { @touch($f); return [$f, is_file($mf) ? trim((string)@file_get_contents($mf)) : 'application/octet-stream', '']; }
    [$cd, $d] = wa_api('GET', '/' . $id); if ($cd < 200 || $cd >= 300 || empty($d['url'])) return ['', '', wa_err($d, 'Meta no longer has this file (WhatsApp keeps customer files for about 30 days).')];
    if ((int)($d['file_size'] ?? 0) > 120 * 1048576) return ['', '', 'This file is too big to open here (over 120 MB).'];
    $tmp = $f . '.part' . getmypid(); $fh = @fopen($tmp, 'wb'); if (!$fh) return ['', '', 'The server cannot save files in the wa_files folder — allow writing (permission 755).'];
    $ch = curl_init((string)$d['url']); curl_setopt_array($ch, [CURLOPT_FILE => $fh, CURLOPT_TIMEOUT => 240, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_FOLLOWLOCATION => true, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . wa_cfg_val('WA_TOKEN')]]);
    $ok = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch); fclose($fh);
    if (!$ok || $code < 200 || $code >= 300 || filesize($tmp) === 0) { @unlink($tmp); return ['', '', 'Could not download the file from Meta — try again.']; }
    @rename($tmp, $f); $mime = preg_match('#^[a-z]+/[a-z0-9.+-]+$#i', (string)($d['mime_type'] ?? '')) ? (string)$d['mime_type'] : 'application/octet-stream'; @file_put_contents($mf, $mime);
    return [$f, $mime, ''];
}
/** The signature of a media link: HMAC of id + expiry with the app secret (or, when config has none, a random key kept in the settings). */
function wa_mfile_sig(PDO $pdo, string $id, int $e): string
{
    $k = defined('APP_SECRET') ? (string)APP_SECRET : ''; if (strlen($k) < 16) { $k = (string)setting_get($pdo, 'wa_mfile_key', ''); if (strlen($k) < 32) { $k = bin2hex(random_bytes(24)); setting_set($pdo, 'wa_mfile_key', $k); } }
    return substr(hash_hmac('sha256', 'wamf|' . $id . '|' . $e, $k), 0, 40);
}
/** Sends a cached file in pieces, with HTTP byte ranges (iPhone / Android play and seek videos only with ranges). */
/** The real type of a cached file. Meta says "audio/ogg; codecs=opus" for voice notes: that was refused as "not a plain type" and saved as application/octet-stream, which (with nosniff) browsers will not PLAY. Strip the parameters, and when the type is unknown read the file's first bytes. */
function wa_mime_fix(string $path, string $mime): string
{
    $m = strtolower(trim(explode(';', $mime)[0]));
    if ($m !== '' && $m !== 'application/octet-stream' && preg_match('#^[a-z]+/[a-z0-9.+-]+$#', $m)) return $m === 'audio/ogg' ? 'audio/ogg; codecs=opus' : $m;
    $h = ''; try { $fh = @fopen($path, 'rb'); if ($fh) { $h = (string)fread($fh, 16); fclose($fh); } } catch (Throwable $e) { }
    if (strncmp($h, 'OggS', 4) === 0) return 'audio/ogg; codecs=opus';
    if (strncmp($h, 'ID3', 3) === 0 || (strlen($h) > 1 && ord($h[0]) === 0xFF && (ord($h[1]) & 0xE0) === 0xE0)) return 'audio/mpeg';
    if (strlen($h) >= 12 && substr($h, 4, 4) === 'ftyp') return 'video/mp4';
    if (strncmp($h, 'RIFF', 4) === 0 && substr($h, 8, 4) === 'WAVE') return 'audio/wav';
    if (strncmp($h, "\x89PNG", 4) === 0) return 'image/png'; if (strncmp($h, "\xFF\xD8", 2) === 0) return 'image/jpeg'; if (strncmp($h, 'RIFF', 4) === 0 && substr($h, 8, 4) === 'WEBP') return 'image/webp'; if (strncmp($h, '%PDF', 4) === 0) return 'application/pdf';
    if (strncmp($h, "\x1A\x45\xDF\xA3", 4) === 0) return 'audio/webm'; if (strncmp($h, '#!AMR', 5) === 0) return 'audio/amr';
    return $mime !== '' ? $mime : 'application/octet-stream';
}
function wa_mcache_send(string $path, string $mime): void
{
    $mime = wa_mime_fix($path, $mime);
    $size = (int)filesize($path); $start = 0; $end = $size - 1;
    while (ob_get_level() > 0) @ob_end_clean();
    header('Content-Type: ' . $mime); header('Accept-Ranges: bytes'); header('Cache-Control: private, max-age=86400'); header('X-Content-Type-Options: nosniff');
    if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', (string)$_SERVER['HTTP_RANGE'], $m)) {
        if ($m[1] === '' && $m[2] !== '') { $start = max(0, $size - (int)$m[2]); } else { $start = (int)$m[1]; if ($m[2] !== '') $end = min($end, (int)$m[2]); }
        if ($start > $end || $start >= $size) { header('HTTP/1.1 416 Range Not Satisfiable'); header('Content-Range: bytes */' . $size); return; }
        header('HTTP/1.1 206 Partial Content'); header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
    }
    header('Content-Length: ' . ($end - $start + 1));
    $fh = fopen($path, 'rb'); fseek($fh, $start); $left = $end - $start + 1;
    while ($left > 0 && !feof($fh)) { $buf = fread($fh, (int)min(262144, $left)); if ($buf === false) break; echo $buf; $left -= strlen($buf); flush(); }
    fclose($fh);
}
/** Background: the newest customer photos / videos / documents / voice notes are downloaded before anyone opens them (3 per run), and files older than 90 days are removed (once a day). */
function wa_mcache_prefetch(PDO $pdo): int
{
    if ((int)setting_get($pdo, 'wa_mcache_at', '0') > time() - 50) return 0; setting_set($pdo, 'wa_mcache_at', (string)time()); $n = 0; $dir = wa_mcache_dir(); $t0 = microtime(true);
    try { $q = $pdo->prepare("SELECT media_id FROM wa_messages WHERE dir = 'in' AND media_id <> '' AND mtype IN ('video','image','document','audio','sticker') AND ts >= ? GROUP BY media_id ORDER BY MAX(id) DESC LIMIT 30"); $q->execute([date('Y-m-d H:i:s', time() - 12 * 3600)]);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $mid) { $mid = preg_replace('/[^0-9]/', '', (string)$mid); if ($mid === '' || is_file($dir . '/' . $mid . '.bin')) continue; if ($n >= 3 || microtime(true) - $t0 > 25) break; [$p] = wa_mcache_get($pdo, $mid); if ($p !== '') $n++; } } catch (Throwable $e) { }
    if ((string)setting_get($pdo, 'wa_mcache_gc', '') !== date('Y-m-d')) { setting_set($pdo, 'wa_mcache_gc', date('Y-m-d')); foreach ((array)glob($dir . '/*') as $f) if (is_file($f) && filemtime($f) < time() - 90 * 86400) @unlink($f); }
    return $n;
}
/** Graph API call with the token. $path like "/123/messages". */
function wa_api(string $method, string $path, ?array $json = null): array
{
    $tok = wa_cfg_val('WA_TOKEN'); if ($tok === '') return [0, ['error' => ['message' => 'WA_TOKEN is missing in config.php.']], ''];
    $h = ['Authorization: Bearer ' . $tok]; $body = null;
    if ($json !== null) { $h[] = 'Content-Type: application/json'; $body = json_encode($json, JSON_UNESCAPED_UNICODE); }
    return wa_http($method, 'https://graph.facebook.com/' . wa_graph() . $path, $h, $body);
}
/** Keeps Meta's EXACT answer for every failure (the send response, or the failed-status webhook) — so a failure is never "no reason". Table wa_fail_raw, newest 5,000 kept. */
function wa_fail_raw(PDO $pdo, string $kind, string $phone, string $wamid, int $code, $payload): void
{
    try {
        static $made = false; if (!$made) { $pdo->exec("CREATE TABLE IF NOT EXISTS wa_fail_raw (id BIGINT AUTO_INCREMENT PRIMARY KEY, at DATETIME NOT NULL, kind VARCHAR(8) NOT NULL, phone VARCHAR(12) NOT NULL DEFAULT '', wamid VARCHAR(120) NOT NULL DEFAULT '', code INT NOT NULL DEFAULT 0, payload TEXT NULL, KEY k_w (wamid), KEY k_p (phone, at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); $made = true; }
        $pdo->prepare("INSERT INTO wa_fail_raw (at, kind, phone, wamid, code, payload) VALUES (?, ?, ?, ?, ?, ?)")->execute([date('Y-m-d H:i:s'), mb_substr($kind, 0, 8), mb_substr($phone, -10), mb_substr($wamid, 0, 120), $code, mb_substr(is_string($payload) ? $payload : (string)json_encode($payload, JSON_UNESCAPED_UNICODE), 0, 4000)]);
        if (random_int(1, 200) === 1) $pdo->exec("DELETE FROM wa_fail_raw WHERE id < (SELECT m FROM (SELECT MAX(id) - 5000 AS m FROM wa_fail_raw) x)");
    } catch (Throwable $e) { }
}
function wa_err(?array $d, string $fallback = 'Meta did not accept this.'): string
{
    $m = is_array($d) && isset($d['error']['message']) ? (string)$d['error']['message'] : $fallback;
    $c = is_array($d) && isset($d['error']['code']) ? ' (code ' . $d['error']['code'] . ')' : '';
    return $m . $c;
}

function wa_number_id(PDO $pdo, string $phoneId, string $display = ''): int
{
    if ($phoneId === '') return 0;
    $q = $pdo->prepare("SELECT id, display FROM wa_numbers WHERE phone_id = ?"); $q->execute([$phoneId]); $r = $q->fetch();
    if ($r) { if ($display !== '' && $r['display'] !== $display) $pdo->prepare("UPDATE wa_numbers SET display = ? WHERE id = ?")->execute([$display, $r['id']]); return (int)$r['id']; }
    $pdo->prepare("INSERT INTO wa_numbers (phone_id, display, created_at) VALUES (?, ?, ?)")->execute([$phoneId, $display, date('Y-m-d H:i:s')]);
    $newId = (int)$pdo->lastInsertId(); if ($phoneId !== wa_cfg_val('WA_PHONE_ID')) try { $pdo->prepare("UPDATE wa_numbers SET camp_ok = 0, `hold` = 1 WHERE id = ?")->execute([$newId]); } catch (Throwable $eL) { }   // owner 20 Nov 2026: a NEW number starts LOCKED (replies only) until the owner unlocks it
    return $newId;
}
/** Makes sure the number from config.php (WA_PHONE_ID) is in the numbers list, named "Main number" until you rename it. */
function wa_numbers_sync(PDO $pdo): void
{
    $pid = wa_cfg_val('WA_PHONE_ID'); if ($pid === '') return;
    $id = wa_number_id($pdo, $pid, '');
    $pdo->prepare("UPDATE wa_numbers SET label = 'Main number' WHERE id = ? AND label = ''")->execute([$id]);
}
function wa_number_row(PDO $pdo, int $id): ?array { $q = $pdo->prepare("SELECT * FROM wa_numbers WHERE id = ?"); $q->execute([$id]); $r = $q->fetch(); return $r ?: null; }
/** Which WhatsApp Business Account holds this Phone number ID? Looks only in the accounts the HRMS already knows (the ones saved on other numbers + WA_WABA_ID), asking Meta for each account's phone numbers. '' = not found. */
function wa_find_waba(PDO $pdo, string $phoneId): string
{
    $cands = [];
    foreach ($pdo->query("SELECT DISTINCT waba_id FROM wa_numbers WHERE waba_id <> ''")->fetchAll() as $r) $cands[(string)$r['waba_id']] = 1;
    $cfg = wa_cfg_val('WA_WABA_ID'); if ($cfg !== '') $cands[$cfg] = 1;
    foreach (array_keys($cands) as $w) {
        [$c, $d] = wa_api('GET', '/' . $w . '/phone_numbers?fields=id&limit=100');
        if ($c >= 200 && $c < 300 && is_array($d)) foreach ((array)($d['data'] ?? []) as $x) if ((string)($x['id'] ?? '') === $phoneId) return $w;
    }
    return '';
}
function wa_waba_of(array $n): string { return trim((string)($n['waba_id'] ?? '')) !== '' ? trim((string)$n['waba_id']) : wa_cfg_val('WA_WABA_ID'); }
/** Asks Meta about one number (name approval, quality, status) and whether its WhatsApp account is connected to the webhook. */
function wa_number_check(array $n): array
{
    $out = ['info' => null, 'error' => '', 'subscribed' => null, 'sub_error' => ''];
    [$c, $d] = wa_api('GET', '/' . $n['phone_id'] . '?fields=display_phone_number,verified_name,name_status,quality_rating,status,platform_type');
    if ($c >= 200 && $c < 300 && is_array($d)) $out['info'] = $d; else $out['error'] = wa_err($d, 'No answer from Meta.');
    $wb = wa_waba_of($n);
    if ($wb !== '') { [$c, $d] = wa_api('GET', '/' . $wb . '/subscribed_apps'); if ($c >= 200 && $c < 300 && is_array($d)) $out['subscribed'] = !empty($d['data']); else $out['sub_error'] = wa_err($d, 'Could not check the webhook.'); }
    else $out['sub_error'] = 'No WhatsApp Business Account ID for this number.';
    return $out;
}
function wa_ts($t): string { $n = (int)$t; return $n > 0 ? date('Y-m-d H:i:s', $n) : date('Y-m-d H:i:s'); }

/** A customer message's readable text + media. */
function wa_parse_msg(array $m): array
{
    $t = (string)($m['type'] ?? 'text'); $body = ''; $mid = ''; $mime = '';
    if ($t === 'text') $body = (string)($m['text']['body'] ?? '');
    elseif (in_array($t, ['image', 'video', 'document', 'audio', 'sticker'], true)) {
        $o = $m[$t] ?? []; $mid = (string)($o['id'] ?? ''); $mime = (string)($o['mime_type'] ?? ''); $cap = (string)($o['caption'] ?? $o['filename'] ?? '');
        $body = ($t === 'audio' ? '🎤 Voice note' : ($t === 'image' ? '📷 Photo' : ($t === 'video' ? '🎬 Video' : ($t === 'sticker' ? 'Sticker' : '📄 Document')))) . ($cap !== '' ? ': ' . $cap : '');
    }
    elseif ($t === 'button') $body = (string)($m['button']['text'] ?? '');
    elseif ($t === 'interactive') $body = (string)($m['interactive']['button_reply']['title'] ?? $m['interactive']['list_reply']['title'] ?? '');
    elseif ($t === 'location') $body = '📍 Location' . (isset($m['location']['name']) ? ': ' . $m['location']['name'] : '');
    elseif ($t === 'reaction') $body = (string)($m['reaction']['emoji'] ?? '👍');
    else $body = '[' . $t . ']';
    return [$t, $body, $mid, $mime];
}

/** Owner (9 Nov): chats are given to salespeople BY HAND only (Waiting → Choose person, the chat's Assign button). While this is on (the default; setting wa_manual_assign = 0 turns the robots back on),
 *  no engine — routing, hot chats, flows, re-assignment — gives a chat to anybody by itself. */
/** 🔀 QUERY MODE (owner, 24 Nov): 'aa' = Auto assign gives the queries by its rules · 'om' = Open market, people take from Requests (query lock, equal share) · 'no' = both off: no rule at all, anybody takes any query.
 *  One setting (wq_mode), changed by an Admin on Team performance; it stays until it is changed (no daily start). Before it was ever set: the old switches decide. */
function wa_query_mode(PDO $pdo): string
{
    try { $m = (string)setting_get($pdo, 'wq_mode', ''); if (in_array($m, ['aa', 'om', 'no'], true)) return $m;
        if ((string)setting_get($pdo, 'wag_open_market', '') === '1') return 'om';
        return (string)setting_get($pdo, 'waa_off', '1') === '0' ? 'aa' : 'no'; } catch (Throwable $e) { return 'om'; }
}
/** 📢 What Auto assign gives (Team performance, owner 4 Dec 2026): 'all' = every query by the rules · 'camp' = ONLY campaign / community queries, split equally among the punched-in salespeople. */
function wa_aa_kind(PDO $pdo): string { try { return (string)setting_get($pdo, 'waa_kind', 'all') === 'camp' ? 'camp' : 'all'; } catch (Throwable $e) { return 'all'; } }
/** Auto assign on "Campaign queries only": a FRESH chat is not given by the system, so anybody may take it from Requests (the Auto assign "taking a new query is closed" rule is only for what the system gives). */
function wa_aa_fresh_free(PDO $pdo, string $phone): bool
{
    if (wa_query_mode($pdo) !== 'aa' || wa_aa_kind($pdo) !== 'camp') return false;
    try { $q = $pdo->prepare("SELECT src FROM wa_queries WHERE phone = ? ORDER BY id DESC LIMIT 1"); $q->execute([$phone]); return !in_array((string)$q->fetchColumn(), ['campaign', 'community'], true); } catch (Throwable $e) { return false; }
}
/** 🕘 Is this a HISTORY chat (the same rule as the History list)? Closed AND (the customer's last message is over 24 hours old, OR he opted out, OR he said Stop / Not now — tag 'declined').
 *  A message WE send to such a chat (a pre-made message, a bulk send) must not put it back in Requests: it comes back only when the customer writes (owner, 25 Nov: 277 "Not now" chats came back into Requests after one bulk pre-made message). */
function wa_is_history_chat(PDO $pdo, array $c): bool
{
    if ((string)($c['status'] ?? '') !== 'closed') return false;
    if (empty($c['last_in_at']) || strtotime((string)$c['last_in_at']) < time() - 86400 || (int)($c['optout'] ?? 0) === 1) return true;
    try { $q = $pdo->prepare("SELECT 1 FROM wa_ctags WHERE phone = ? AND tag = 'declined' LIMIT 1"); $q->execute([(string)($c['phone'] ?? '')]); return (bool)$q->fetchColumn(); } catch (Throwable $e) { return false; }
}
function wa_manual_assign(PDO $pdo): bool { try { return (string)setting_get($pdo, 'wa_manual_assign', '1') !== '0'; } catch (Throwable $e) { return true; } }
/** 🔀 Owner (9 Nov): a customer who writes to a number that has the Meta payment problem (131042) is answered from another number — the chat is switched to it at once.
 *  The new number has no 24-hour window with this customer yet, so the first message from it must be a pre-made message (the chat opens the list by itself). Returns the new number id or 0. */
function wa_redirect_target(PDO $pdo, int $numberId): int
{
    try {
        $pb = (string)setting_get($pdo, 'wa_payblock_' . $numberId, ''); if ($pb === '' || strtotime($pb) < time() - 3 * 3600) return 0;
        // every other number that is not payment-blocked (Main, 3rd, 4th, 5th …) shares the redirected customers: the one holding the fewest of today's chats takes the next
        $cnt = []; foreach ($pdo->query("SELECT last_number_id AS n, COUNT(*) c FROM wa_contacts WHERE last_in_at >= '" . date('Y-m-d 00:00:00') . "' GROUP BY last_number_id")->fetchAll() as $r) $cnt[(int)$r['n']] = (int)$r['c'];
        $best = 0; $bc = PHP_INT_MAX;
        foreach ($pdo->query("SELECT * FROM wa_numbers ORDER BY id")->fetchAll() as $n) {
            $id = (int)$n['id']; if ($id === $numberId || !empty($n['retired']) || !empty($n['hold'])) continue; $b2 = (string)setting_get($pdo, 'wa_payblock_' . $id, ''); if ($b2 !== '' && strtotime($b2) > time() - 3 * 3600) continue;
            $c = $cnt[$id] ?? 0; if ($c < $bc) { $bc = $c; $best = $id; }
        }
        return $best;
    } catch (Throwable $e) { return 0; }
}
/** Stores one incoming message (one customer = one row, whichever number it came on). Returns the customer key. */
/** 🤖 Is this text the AUTOMATIC reply of the customer's own business app ("Thank you for contacting …", "We're unavailable right now, but will respond as soon as possible")?
 *  Short texts only; a person writing "thank you" or a real question never matches. */
function wa_autoreply_text(string $body): bool
{
    $b = trim(preg_replace('/\s+/u', ' ', $body)); if ($b === '' || mb_strlen($b) > 450) return false;
    if (preg_match('/\?|\b(price|prices|rate|send|chahiye|chahie|chahta|want|need|kitna|kitne|how much|cost|order|pls|please)\b/iu', $b) && !preg_match('/automat(ed|ic)|auto[- ]?reply/iu', $b)) return false;   // a customer asking for something is never an automatic reply
    foreach (['/^(thank(s| you)?)( you)? for (contacting|reaching out to|messaging|writing to|getting in touch with|your interest in)\b.{0,80}$/iu',
              '/\b(we\'?re|we’re|we are|i\'?m|i am|am)\s+(currently\s+|presently\s+)?(unavailable|not available|away|closed|out of (the )?office|busy)\b/iu',
              '/\b(will|shall)\s+(respond|reply|get back to you|revert|contact you)\b.{0,50}\b(as soon as|shortly|soon|within|earliest|asap)\b/iu',
              '/\bautomat(ed|ic)\s+(message|reply|response)\b|\bauto[- ]?reply\b/iu',
              '/\b(our|the)\s+(business|working|office|store|shop)\s+hours\b/iu',
              '/\b(we|our team)\s+(will be|are)\s+(back|available)\b/iu',
              '/^(welcome to|hello from|hi,? welcome|hey,? welcome|namaste,? welcome)\b/iu'] as $re) if (preg_match($re, $b)) return true;
    return false;
}
/** an automatic reply only comes right after OUR message (a campaign template…): we wrote in the last 3 hours, and the customer did not really talk to us in the last 24 hours */
function wa_autoreply_ctx(PDO $pdo, string $key, string $now): bool
{
    try {
        $t = strtotime($now) ?: time(); $o = $pdo->prepare("SELECT 1 FROM wa_messages WHERE phone = ? AND dir = 'out' AND ts >= ? LIMIT 1"); $o->execute([$key, date('Y-m-d H:i:s', $t - 3 * 3600)]); if (!$o->fetchColumn()) return false;
        $i = $pdo->prepare("SELECT body, mtype FROM wa_messages WHERE phone = ? AND dir = 'in' AND ts < ? AND ts >= ? ORDER BY id DESC LIMIT 8"); $i->execute([$key, $now, date('Y-m-d H:i:s', $t - 86400)]);
        foreach ($i->fetchAll() as $r) if ((string)$r['mtype'] !== 'text' || !wa_autoreply_text((string)$r['body'])) return false;
        return true;
    } catch (Throwable $e) { return false; }
}
/** 🤖 Is this run of messages — OUR campaign message, then only what the customer's phone sent back — an automatic reply?
 *  $msgs: oldest first, each {dir, who, ts, body, mtype}. True when, after our LAST campaign message, every message is the customer's text and each one either reads like an automatic greeting / away note (and came within 3 hours),
 *  or came within 12 seconds of our message (25 seconds after the message before it, for the next ones of a burst) and is long enough — a person cannot read our message and type that fast, a business app's greeting arrives at once. */
/** Which of these phones are another business's automatic reply (chat tagged business_autoreply): [phone => 1]. Their "answers" are not customer replies. */
function wa_autoreply_phones(PDO $pdo, array $phones): array
{
    $o = []; try { foreach (array_chunk(array_values(array_unique(array_map('strval', $phones))), 800) as $ch) { if (!$ch) continue; $q = $pdo->prepare("SELECT phone FROM wa_ctags WHERE tag = 'business_autoreply' AND phone IN (" . implode(',', array_fill(0, count($ch), '?')) . ")"); $q->execute($ch); foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $p) $o[(string)$p] = 1; } } catch (Throwable $e) { }
    return $o;
}
function wa_autoreply_run(array $msgs): bool
{
    $last = -1; foreach ($msgs as $i => $x) if ((string)$x['dir'] === 'out') $last = $i;
    if ($last < 0 || (string)$msgs[$last]['who'] !== 'campaign') return false;
    $prev = strtotime((string)$msgs[$last]['ts']) ?: 0; $t0 = $prev; $n = 0; if ($prev <= 0) return false;
    foreach (array_slice($msgs, $last + 1) as $x) {
        if ((string)$x['dir'] !== 'in' || (string)$x['mtype'] !== 'text') return false;
        $ts = strtotime((string)$x['ts']) ?: 0; $body = trim((string)$x['body']); $n++;
        if ($ts <= 0 || $ts < $prev) return false;
        if (wa_autoreply_text($body) && $ts - $t0 <= 10800) { $prev = $ts; continue; }
        if (mb_strlen($body) >= ($n === 1 ? 30 : 12) && $ts - $prev <= ($n === 1 ? 12 : 25)) { $prev = $ts; continue; }   // the first one: within 12 s and 30+ characters; the next ones of the same burst: within 25 s and 12+ characters
        return false;
    }
    return $n > 0;
}
function wa_store_in(PDO $pdo, array $m, string $name, int $numberId): string
{
    $key = wa_key($m['from'] ?? ''); if ($key === '') return '';
    $now = wa_ts($m['timestamp'] ?? 0); [$t, $body, $mid, $mime] = wa_parse_msg($m);
    $ref = (array)($m['referral'] ?? []); $refTxt = $ref ? mb_substr(trim((string)($ref['headline'] ?? $ref['body'] ?? $ref['source_url'] ?? '')) ?: 'Meta ad', 0, 200) : '';   // the customer came from a Meta ad → a "Query"
    $q = $pdo->prepare("SELECT phone, source, last_in_at, optout FROM wa_contacts WHERE phone = ?"); $q->execute([$key]); $ex = $q->fetch();
    if (!$ex) $pdo->prepare("INSERT INTO wa_contacts (phone, wa_id, name, first_seen, last_in_at, last_number_id, state, status, source, ref_text) VALUES (?, ?, ?, ?, ?, ?, 'bot', 'open', ?, ?)")->execute([$key, (string)($m['from'] ?? ''), mb_substr($name, 0, 120), $now, $now, $numberId, $ref ? 'query' : '', $refTxt]);
    else {
        $pdo->prepare("UPDATE wa_contacts SET wa_id = ?, name = CASE WHEN name = '' THEN ? ELSE name END, last_in_at = ?, last_number_id = ?, status = 'open', closed_at = NULL WHERE phone = ?")->execute([(string)($m['from'] ?? ''), mb_substr($name, 0, 120), $now, $numberId, $key]);   // a closed chat re-opens when the customer writes again
        if ($ref && (string)$ex['source'] === '') $pdo->prepare("UPDATE wa_contacts SET source = 'query', ref_text = ? WHERE phone = ?")->execute([$refTxt, $key]);
    }
    try { $rt = wa_redirect_target($pdo, $numberId); if ($rt > 0) { $pdo->prepare("UPDATE wa_contacts SET last_number_id = ? WHERE phone = ?")->execute([$rt, $key]); $ln = $pdo->prepare("SELECT label, display FROM wa_numbers WHERE id = ?"); $ln->execute([$rt]); $lr = $ln->fetch(); $dup = $pdo->prepare("SELECT 1 FROM wa_messages WHERE phone = ? AND dir = 'sys' AND body LIKE '🔀%' AND ts >= ? LIMIT 1"); $dup->execute([$key, date('Y-m-d H:i:s', time() - 86400)]); if (!$dup->fetchColumn()) wa_event($pdo, $key, '🔀 The customer wrote to a number with a payment problem — the chat now answers from ' . trim((string)($lr['label'] ?: $lr['display'])) . '. Start with a pre-made message (WhatsApp allows free text there only after the customer answers).'); } } catch (Throwable $e) { }
    try {
        $pdo->prepare("INSERT INTO wa_messages (wamid, phone, number_id, dir, mtype, body, media_id, media_mime, status, who, ts) VALUES (?, ?, ?, 'in', ?, ?, ?, ?, 'received', 'customer', ?)")
            ->execute([(string)($m['id'] ?? ''), $key, $numberId, mb_substr($t, 0, 16), $body, $mid, mb_substr($mime, 0, 60), $now]);
        $ctx = (string)($m['context']['id'] ?? ''); if ($ctx !== '') { try { $pdo->prepare("UPDATE wa_messages SET reply_to = ? WHERE wamid = ?")->execute([mb_substr($ctx, 0, 120), (string)($m['id'] ?? '')]); } catch (PDOException $e) { } }   // ↩ swiped reply: remember which message it answers
    } catch (PDOException $e) { /* the same wamid twice (Meta retries) — already stored */ }
    // 🤖 the customer's business answered our message by itself (owner, 14 Nov): it is not a request. An unassigned chat is resolved at once; no bot / flow / query typing runs on it.
    //    When the customer really writes later, the normal rule re-opens the chat and it is back in Requests.
    $__ar = false;
    if ($t === 'text') { try { $mq = $pdo->prepare("SELECT dir, who, ts, body, mtype FROM wa_messages WHERE phone = ? AND ts <= ? ORDER BY id DESC LIMIT 10"); $mq->execute([$key, $now]); $__ar = wa_autoreply_run(array_reverse($mq->fetchAll(PDO::FETCH_ASSOC))); } catch (Throwable $e) { $__ar = false; } }
    if ($__ar) {
        try { $pdo->prepare("UPDATE wa_contacts SET status = 'closed', closed_at = ? WHERE phone = ? AND assigned_emp = 0")->execute([date('Y-m-d H:i:s'), $key]); } catch (Throwable $e) { }
        return $key;
    }
    // STOP / unsubscribe words → opt out for every number
    $__stopWord = $t === 'text' && preg_match('/^\s*(stop|unsubscribe|band karo|band kro|no more)\s*[.!]*\s*$/iu', $body);
    $__notNow = !$__stopWord && preg_match('/^\s*(not now|no thanks?|no thank you|abhi nahi|abhi nahin|nahi chahiye|nahin chahiye)\s*[.!]*\s*$/iu', $body);
    // 🕘 a customer who says Stop / Not now is finished: the chat goes straight to History (closed) — it no longer jumps to the top of the lists (owner, 20 Nov). Complaint chats are left alone.
    if ($__stopWord || $__notNow) { try { $pdo->prepare("UPDATE wa_contacts SET status = 'closed', closed_at = ? WHERE phone = ? AND (cx_id IS NULL OR cx_id = 0) AND (tag IS NULL OR tag <> 'complaint')")->execute([date('Y-m-d H:i:s'), $key]);
        if ($__notNow) $pdo->prepare("INSERT IGNORE INTO wa_ctags (phone, tag, src, at) VALUES (?, 'declined', 'auto', ?)")->execute([$key, date('Y-m-d H:i:s')]); } catch (Throwable $e) { } }
    elseif ($t !== 'reaction' && $t !== 'system') { try { $pdo->prepare("DELETE FROM wa_ctags WHERE phone = ? AND tag = 'declined'")->execute([$key]); } catch (Throwable $e) { } }   // he wrote something else: no longer "declined"
    if ($__stopWord) $pdo->prepare("UPDATE wa_contacts SET optout = 1, camp_optout = 1 WHERE phone = ?")->execute([$key]);
    elseif ($ex && (int)($ex['optout'] ?? 0) === 1 && !in_array($t, ['reaction', 'system', 'unsupported'], true) && !preg_match('/^\s*(stop|unsubscribe|band karo|band kro|no more)\s*[.!]*\s*$/iu', $body)) {   // owner (13 Nov): a customer who said Stop and then WRITES to us again wants to talk: the conversation starts again
        $pdo->prepare("UPDATE wa_contacts SET optout = 0, camp_optout = 1 WHERE phone = ?")->execute([$key]); if (function_exists('wa_event')) wa_event($pdo, $key, '↩ The customer wrote again after Stop — you can chat with them again. Campaigns / promotional messages stay OFF for this customer.');
    }
    // 🎫 a customer whose complaint was SOLVED writes again (to order, to complain again, anything): the chat opens again with the person who holds it (Requests only when nobody does)
    try { if ($ex && (string)setting_get($pdo, 'cxres_' . $key, '') !== '') {
        setting_set($pdo, 'cxres_' . $key, '');
        $open = $pdo->prepare("SELECT 1 FROM cx_cases WHERE phone = ? AND status IN ('open', 'reopened') LIMIT 1"); $open->execute([$key]);
        if (!$open->fetchColumn()) {
            // owner (25 Nov): a chat that was resolved / whose complaint was solved comes back to the SAME person when the customer writes again — not into Requests for somebody else
            //   (it used to be unassigned here and Auto assign gave it to another salesperson). Only when that person has left, or nobody held it, does it go to Requests.
            $__hq = $pdo->prepare("SELECT c.assigned_emp, e.full_name FROM wa_contacts c LEFT JOIN employees e ON e.employee_id = c.assigned_emp AND e.status != 'ex' WHERE c.phone = ?"); $__hq->execute([$key]); $__h = $__hq->fetch(); $__he = (int)($__h['assigned_emp'] ?? 0);
            if ($__he > 0 && (string)($__h['full_name'] ?? '') !== '') {
                $pdo->prepare("UPDATE wa_contacts SET status = 'open', closed_at = NULL WHERE phone = ?")->execute([$key]); wa_event($pdo, $key, '↩ The customer wrote again after the complaint was solved — the chat is back with ' . (string)$__h['full_name']);
                if (function_exists('ct_push')) { try { ct_push($pdo, [$__he], 'Customer wrote again', 'A customer whose complaint was solved wrote again — the chat is back with you.', '/my_chats.html?phone=' . $key, 'wa-cxback-' . $key); } catch (Throwable $e2) { } }
            } else { $pdo->prepare("UPDATE wa_contacts SET assigned_emp = 0, assigned_at = NULL, state = 'unassigned', status = 'open', closed_at = NULL WHERE phone = ?")->execute([$key]); wa_event($pdo, $key, '↩ The customer wrote again after the complaint was solved — the chat is back in Requests'); }
        }
    } } catch (Throwable $e) { }
    // 🙅 "Not now" (the campaign button, or typed): nothing to answer — if NOBODY holds the chat it is resolved at once, so it never fills Requests and never goes to a salesperson (switch off: setting wa_notnow_auto = 0)
    try { if ($t !== 'reaction' && (string)setting_get($pdo, 'wa_notnow_auto', '1') !== '0' && preg_match('/^\s*(not\s*now|abhi\s*nahi|abhi\s*nahin|hamna\s*nahi|अभी\s*नहीं|હમણાં\s*નહીં|હમણાં\s*નહિ)\s*[.!]*\s*$/iu', $body)) {
        $nc = $pdo->prepare("SELECT assigned_emp, cx_id, status FROM wa_contacts WHERE phone = ?"); $nc->execute([$key]); $nr = $nc->fetch();
        if ($nr && (int)$nr['assigned_emp'] === 0 && (int)($nr['cx_id'] ?? 0) === 0) { $pdo->prepare("UPDATE wa_contacts SET status = 'closed', closed_at = ? WHERE phone = ?")->execute([$now, $key]); if (function_exists('wa_event')) wa_event($pdo, $key, '🙅 The customer said “Not now” — resolved by itself. It opens again when they write something else.'); }
    } } catch (Throwable $e) { }
    if (function_exists('wa_source_hook')) wa_source_hook($pdo, $key, $ex ? (string)$ex['last_in_at'] : null, $body, $now);   // community link / reply to a campaign
    if (function_exists('wag_after_in')) wag_after_in($pdo, $key, $m, !$ex, $ref);   // growth engine: ad id, flows that start or continue
    if (function_exists('wq_after_in')) wq_after_in($pdo, $key, $m, !$ex, $ref);   // WhatsApp Sales: type the query (never blocks)
    if (function_exists('wch_after_in')) wch_after_in($pdo, $key, $m, !$ex, $ref);   // Chain cart: reads the customer's answer to the chain options (never blocks)
    if (function_exists('wa_origin_in')) wa_origin_in($pdo, $key, $m, $ex ? (string)$ex['last_in_at'] : null, $ref);   // 📍 a new enquiry: "where did you find us?" / reads the answer (never blocks)
    return $key;
}
/** 📱 A message from the WhatsApp Business app on the phone (coexistence): an echo of what a salesperson typed in the app (out), or a past message Meta shares (history, in/out).
 *  Stored once (same wamid = skipped). It never starts the bot, the follow-ups or the assignment — it only completes the chat. A history-only customer is added as a closed chat. */
function wa_store_phone_msg(PDO $pdo, array $m, string $key, int $numberId, string $dir, bool $history): string
{
    if ($key === '' || (string)($m['id'] ?? '') === '') return '';
    $ts = wa_ts($m['timestamp'] ?? 0); [$t, $body, $mid, $mime] = wa_parse_msg($m);
    $q = $pdo->prepare("SELECT phone, last_in_at, last_out_at FROM wa_contacts WHERE phone = ?"); $q->execute([$key]); $ex = $q->fetch();
    if (!$ex) { try { $pdo->prepare("INSERT INTO wa_contacts (phone, wa_id, name, first_seen, last_in_at, last_out_at, last_number_id, state, status) VALUES (?, ?, '', ?, ?, ?, ?, 'human', ?)")
        ->execute([$key, $key, $ts, $dir === 'in' ? $ts : null, $dir === 'out' ? $ts : null, $numberId, $history ? 'closed' : 'open']); } catch (PDOException $e) { } }
    try {
        $pdo->prepare("INSERT INTO wa_messages (wamid, phone, number_id, dir, mtype, body, media_id, media_mime, status, who, ts) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([(string)$m['id'], $key, $numberId, $dir, mb_substr($t, 0, 16), $body, $mid, mb_substr($mime, 0, 60), $dir === 'in' ? 'received' : 'sent', $dir === 'in' ? 'customer' : 'phone', $ts]);
    } catch (PDOException $e) { return ''; }   // already stored (Meta repeats) — nothing more to do
    if ($dir === 'out' && $ex && (empty($ex['last_out_at']) || (string)$ex['last_out_at'] < $ts)) $pdo->prepare("UPDATE wa_contacts SET last_out_at = ? WHERE phone = ?")->execute([$ts, $key]);
    if ($dir === 'in' && $ex && $history && (empty($ex['last_in_at']) || (string)$ex['last_in_at'] < $ts)) $pdo->prepare("UPDATE wa_contacts SET last_in_at = ? WHERE phone = ?")->execute([$ts, $key]);
    return $key;
}
function wa_status_rank(string $s): int { return ['sent' => 1, 'delivered' => 2, 'read' => 3, 'failed' => 4][$s] ?? 0; }

/** One delivery receipt from Meta (sent / delivered / read / failed) for a message we sent. Returns 1 when the message's status moved forward, else 0.
 *  ⚡ About half of all the calls to this server are receipts like this. A receipt that carries billing info used to cost TWO updates of the same message row (status, then billing);
 *  now it is ONE. A receipt for a message we do not have no longer tries to save billing info for it. Everything saved is the same as before. */
function wa_webhook_status(PDO $pdo, array $s): int
{
    $new = (string)($s['status'] ?? ''); $id = (string)($s['id'] ?? ''); if ($id === '' || wa_status_rank($new) === 0) return 0;
    $q = $pdo->prepare("SELECT status FROM wa_messages WHERE wamid = ?"); $q->execute([$id]); $old = $q->fetchColumn(); $moved = 0;
    $e0 = (array)($s['errors'][0] ?? []); $ecode = (int)($e0['code'] ?? 0);   // why a message failed: Meta's first error (code + plain text) — kept on the message and on the campaign person
    $et = trim((string)($e0['title'] ?? '')); $em = trim((string)($e0['message'] ?? '')); if ($em === '') $em = trim((string)($e0['error_data']['details'] ?? ''));
    if ($new === 'failed') wa_fail_raw($pdo, 'status', wa_key($s['recipient_id'] ?? ''), $id, $ecode, $s); if ($new === 'failed') wa_unreach_note($pdo, wa_key($s['recipient_id'] ?? ''), $ecode); $etext = mb_substr($et !== '' && $em !== '' && $et !== $em ? $et . ' — ' . $em : ($em !== '' ? $em : $et), 0, 190);
    $advance = $old !== false && wa_status_rank($new) > wa_status_rank((string)$old);
    $bill = null;   // 💰 what Meta bills for this message: its category and whether it is charged (Billing screen)
    if ($old !== false && !empty($s['pricing']) && is_array($s['pricing'])) {
        $pc = mb_substr(strtolower((string)($s['pricing']['category'] ?? '')), 0, 16); $pt = strtolower((string)($s['pricing']['type'] ?? ''));
        $pb = strpos($pt, 'free') === 0 ? 0 : (array_key_exists('billable', $s['pricing']) ? ((bool)$s['pricing']['billable'] ? 1 : 0) : null); $bill = [$pc, $pb];
    }
    $done = false;
    if ($advance && $bill !== null && $new !== 'failed') { try { $pdo->prepare("UPDATE wa_messages SET status = ?, bill_cat = ?, billable = ? WHERE wamid = ?")->execute([$new, $bill[0], $bill[1], $id]); $done = true; $moved = 1; } catch (PDOException $e) { } }   // the usual receipt: one update (if the billing columns are missing, the slow path below makes them)
    if (!$done) {
        if ($advance) {
            if ($new === 'failed') { try { $pdo->prepare("UPDATE wa_messages SET status = ?, err = ?, err_code = ? WHERE wamid = ?")->execute([$new, $etext, $ecode, $id]); } catch (PDOException $e) { $pdo->prepare("UPDATE wa_messages SET status = ? WHERE wamid = ?")->execute([$new, $id]); } }
            else $pdo->prepare("UPDATE wa_messages SET status = ? WHERE wamid = ?")->execute([$new, $id]);
            $moved = 1;
        }
        if ($bill !== null) {
            $sqlB = "UPDATE wa_messages SET bill_cat = ?, billable = ? WHERE wamid = ?";
            try { $pdo->prepare($sqlB)->execute([$bill[0], $bill[1], $id]); }
            catch (PDOException $e) { try { $pdo->exec("ALTER TABLE wa_messages ADD COLUMN bill_cat VARCHAR(16) NOT NULL DEFAULT ''"); } catch (PDOException $e2) { } try { $pdo->exec("ALTER TABLE wa_messages ADD COLUMN billable TINYINT NULL"); } catch (PDOException $e2) { } try { $pdo->prepare($sqlB)->execute([$bill[0], $bill[1], $id]); } catch (PDOException $e2) { } }
        }
    }
    try {   // campaign people: keep the latest delivery state (and the reason when it failed) on the person, so the retry engine and the "who got what" list can use it
        if (function_exists('wa_more_tables')) wa_more_tables($pdo);
        $skip = $new === 'sent' ? "'sent', 'delivered', 'read', 'failed'" : ($new === 'delivered' ? "'delivered', 'read', 'failed'" : ($new === 'read' ? "'read', 'failed'" : "'failed'"));
        if ($new === 'failed') $pdo->prepare("UPDATE wa_camp_items SET last_status = 'failed', err = ?, err_code = ? WHERE wamid = ? AND last_status <> 'failed'")->execute([$etext !== '' ? $etext : 'Meta could not deliver this message.', $ecode, $id]);
        else $pdo->prepare("UPDATE wa_camp_items SET last_status = ? WHERE wamid = ? AND last_status NOT IN ($skip)")->execute([$new, $id]);
    } catch (Throwable $e) { }
    if ($moved && in_array($new, ['delivered', 'read', 'failed'], true) && function_exists('cfun_dirty')) cfun_dirty($pdo, wa_key($s['recipient_id'] ?? ''));   // ⚡ recount this customer within a minute
    if ($new === 'failed') wa_log($pdo, 'status', false, wa_key($s['recipient_id'] ?? '') . ' · ' . ((string)($s['errors'][0]['title'] ?? $s['errors'][0]['message'] ?? 'message failed')) . ($ecode ? ' (code ' . $ecode . ')' : ''));
    return $moved;
}

// ---------------------------------------------------------------------------------------------------------------- ⚡ delivery receipts in blocks
// About half of all calls to this server are Meta's delivery receipts (sent / delivered / read). Each one cost 4-5 database statements (look the message up, update it, update the campaign
// person, mark the customer for a recount). Now a receipt is written to a small waiting list (wa_status_q) and the list is applied as ONE block: when the last block is more than 7 seconds old
// (so a quiet moment is applied at once, the receipt of a single message does not wait), or by the engine every round. A block looks the messages up with one query and updates them in groups.
// FAILED receipts never wait: they go through wa_webhook_status() at once, exactly as before. Kill switch: setting wa_stq = 0 (everything goes the old way).
function wa_stq_ready(PDO $pdo): bool
{
    static $ok = null; if ($ok !== null) return $ok;
    try {
        if (function_exists('schema_ok') && schema_ok($pdo, 'wa_status_q')) return $ok = true;
        $pdo->exec("CREATE TABLE IF NOT EXISTS wa_status_q (id BIGINT AUTO_INCREMENT PRIMARY KEY, wamid VARCHAR(120) NOT NULL, st VARCHAR(10) NOT NULL, phone VARCHAR(20) NOT NULL DEFAULT '', pc VARCHAR(16) NULL, pb TINYINT NULL, at DATETIME NOT NULL, KEY k_at (at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        if (function_exists('schema_set')) schema_set($pdo, 'wa_status_q', ['wa_status_q']);
        return $ok = true;
    } catch (Throwable $e) { return $ok = false; }
}
if (!function_exists('wa_stq_mark_dirty')) {
    /** the customers whose delivery numbers changed are recounted within a minute (cfun_dirty, many at once) */
    function wa_stq_mark_dirty(PDO $pdo, array $phones): void
    {
        if (!$phones || !function_exists('cfun_tables')) return;
        try { if (!cfun_tables($pdo)) return; foreach (array_chunk(array_values($phones), 200) as $ch) $pdo->prepare("INSERT INTO wa_cfun_dirty (phone, at) VALUES " . implode(',', array_fill(0, count($ch), '(?, NOW())')) . " ON DUPLICATE KEY UPDATE at = NOW()")->execute($ch); } catch (Throwable $e) { }
    }
}
/** One receipt as a row of the waiting list [wamid, status, customer phone, billing category, billable]; null when it is not a usable receipt. */
function wa_stq_row(array $s): ?array
{
    $new = (string)($s['status'] ?? ''); $id = (string)($s['id'] ?? ''); if ($id === '' || wa_status_rank($new) === 0) return null;
    $pc = null; $pb = null;
    if (!empty($s['pricing']) && is_array($s['pricing'])) {   // exactly as wa_webhook_status() reads it
        $pc = mb_substr(strtolower((string)($s['pricing']['category'] ?? '')), 0, 16); $pt = strtolower((string)($s['pricing']['type'] ?? ''));
        $pb = strpos($pt, 'free') === 0 ? 0 : (array_key_exists('billable', $s['pricing']) ? ((bool)$s['pricing']['billable'] ? 1 : 0) : null);
    }
    return [mb_substr($id, 0, 120), $new, wa_key($s['recipient_id'] ?? ''), $pc, $pb];
}
/** The receipts of one call: queued, then applied when a block is due. Returns how many messages moved forward right now. */
function wa_status_intake(PDO $pdo, array $list): int
{
    $old = function () use ($pdo, $list) { $n = 0; foreach ($list as $s) $n += wa_webhook_status($pdo, (array)$s); return $n; };
    try { if ((string)setting_get($pdo, 'wa_stq', '1') !== '1' || !wa_stq_ready($pdo)) return $old(); } catch (Throwable $e) { return $old(); }
    $rows = []; foreach ($list as $s) { $r = wa_stq_row((array)$s); if ($r !== null) $rows[] = $r; }
    if (!$rows) return 0;
    try {
        $now = date('Y-m-d H:i:s');
        foreach (array_chunk($rows, 200) as $ch) { $par = []; foreach ($ch as $r) { $par[] = $r[0]; $par[] = $r[1]; $par[] = $r[2]; $par[] = $r[3]; $par[] = $r[4]; $par[] = $now; } $pdo->prepare("INSERT INTO wa_status_q (wamid, st, phone, pc, pb, at) VALUES " . implode(',', array_fill(0, count($ch), '(?, ?, ?, ?, ?, ?)')))->execute($par); }
    } catch (Throwable $e) { return $old(); }   // could not be queued: apply them now, the old way
    return wa_status_flush($pdo, false);
}
/** The last blocks (when, how many receipts, how long they waited, how long the block took): a small file, shown by the 'Receipts speed' button of the Server load page. */
function wa_stq_stats_file(): string { return rtrim(sys_get_temp_dir(), '/') . '/hrms_wa_stq_stats_' . substr(md5(__DIR__), 0, 6) . '.json'; }
function wa_stq_stats_put(int $n, float $avg, float $max, float $secs): void
{
    $f = wa_stq_stats_file(); $j = json_decode((string)@file_get_contents($f), true); $b = is_array($j) ? $j : [];
    $b[] = ['t' => time(), 'n' => $n, 'avg' => round($avg, 1), 'max' => round($max, 1), 'ms' => (int)round($secs * 1000)];
    @file_put_contents($f, json_encode(array_slice($b, -80)), LOCK_EX);
}
function wa_stq_stats_get(): array { $j = json_decode((string)@file_get_contents(wa_stq_stats_file()), true); return is_array($j) ? $j : []; }
/** Applies the waiting block when it is due (last block more than 7 s ago) or $force (the engine). One block at a time (database lock). Returns how many messages moved forward. */
function wa_status_flush(PDO $pdo, bool $force): int
{
    $f = rtrim(sys_get_temp_dir(), '/') . '/hrms_wa_stq_' . substr(md5(__DIR__), 0, 6);
    if (!$force && time() - (int)@filemtime($f) < 7) return 0;
    $got = 0; try { $got = (int)$pdo->query("SELECT GET_LOCK('wa_stq', 0)")->fetchColumn(); } catch (Throwable $e) { return 0; }
    if ($got !== 1) return 0;
    $moved = 0;
    try {
        @touch($f);
        for ($pass = 0; $pass < 4; $pass++) {
            $rs = $pdo->query("SELECT id, wamid, st, phone, pc, pb, at FROM wa_status_q ORDER BY id LIMIT 1500")->fetchAll(PDO::FETCH_ASSOC);
            if (!$rs) break;
            $__t0 = microtime(true); $moved += wa_status_apply($pdo, $rs);
            try { $__now = time(); $__d = array_map(function ($r) use ($__now) { return max(0, $__now - (int)strtotime((string)$r['at'])); }, $rs); wa_stq_stats_put(count($rs), array_sum($__d) / max(1, count($__d)), max($__d), microtime(true) - $__t0); } catch (Throwable $e) { }   // for the 'Receipts speed' check on the Server load page
            foreach (array_chunk(array_column($rs, 'id'), 400) as $ch) $pdo->prepare("DELETE FROM wa_status_q WHERE id IN (" . implode(',', array_fill(0, count($ch), '?')) . ")")->execute($ch);   // exactly the rows that were applied
            if (count($rs) < 1500) break;
        }
        if (mt_rand(1, 50) === 1) $pdo->exec("DELETE FROM wa_status_q WHERE at < DATE_SUB(NOW(), INTERVAL 1 DAY)");   // a stuck row never piles up
    } catch (Throwable $e) { error_log('wa_status_flush: ' . $e->getMessage()); }
    finally { try { $pdo->query("SELECT RELEASE_LOCK('wa_stq')"); } catch (Throwable $e) { } }
    return $moved;
}
/** One block of receipts ([id, wamid, st, phone, pc, pb] in arrival order): the same end state as wa_webhook_status() applied one by one, with a few grouped statements. */
function wa_status_apply(PDO $pdo, array $rs): int
{
    $by = [];
    foreach ($rs as $r) {
        $id = (string)$r['wamid']; $st = (string)$r['st'];
        if (!isset($by[$id])) $by[$id] = ['st' => $st, 'ph' => (string)$r['phone'], 'bill' => false, 'pc' => null, 'pb' => null];
        elseif (wa_status_rank($st) > wa_status_rank($by[$id]['st'])) $by[$id]['st'] = $st;
        if ($by[$id]['ph'] === '' && (string)$r['phone'] !== '') $by[$id]['ph'] = (string)$r['phone'];
        if ($r['pc'] !== null) { $by[$id]['bill'] = true; $by[$id]['pc'] = (string)$r['pc']; $by[$id]['pb'] = $r['pb'] === null ? null : (int)$r['pb']; }   // the last receipt with billing info wins
    }
    if (!$by) return 0;
    $marks = function (array $ids) { return implode(',', array_fill(0, count($ids), '?')); };
    $old = [];
    foreach (array_chunk(array_keys($by), 400) as $ch) { $q = $pdo->prepare("SELECT wamid, status FROM wa_messages WHERE wamid IN (" . $marks($ch) . ")"); $q->execute($ch); foreach ($q->fetchAll(PDO::FETCH_NUM) as $x) $old[(string)$x[0]] = (string)$x[1]; }
    $g1 = []; $g2 = []; $g3 = []; $camp = []; $dirty = []; $moved = 0;
    foreach ($by as $id => $b) {
        $new = $b['st']; $camp[$new][] = $id;   // the campaign person is updated whether or not the message row is here
        if (!array_key_exists($id, $old)) continue;
        $bk = json_encode([$b['pc'], $b['pb']]);
        if (wa_status_rank($new) > wa_status_rank($old[$id])) {
            $moved++;
            if ($b['bill']) $g1[$new . '|' . $bk][] = $id; else $g2[$new][] = $id;
            if (in_array($new, ['delivered', 'read'], true) && $b['ph'] !== '') $dirty[$b['ph']] = $b['ph'];
        } elseif ($b['bill']) $g3[$bk][] = $id;
    }
    $skipM = ['sent' => "'sent', 'delivered', 'read', 'failed'", 'delivered' => "'delivered', 'read', 'failed'", 'read' => "'read', 'failed'"];
    $run = function (string $sql, array $ids, array $lead = []) use ($pdo, $marks) { foreach (array_chunk($ids, 400) as $ch) $pdo->prepare(str_replace('{IN}', $marks($ch), $sql))->execute(array_merge($lead, $ch)); };
    $billed = function () use ($g1, $g3, $skipM, $run) {
        foreach ($g1 as $k => $ids) { [$st, $bk] = explode('|', $k, 2); [$pc, $pb] = json_decode($bk, true); $run("UPDATE wa_messages SET status = ?, bill_cat = ?, billable = ? WHERE wamid IN ({IN}) AND status NOT IN (" . ($skipM[$st] ?? "'failed'") . ")", $ids, [$st, $pc, $pb]); }
        foreach ($g3 as $bk => $ids) { [$pc, $pb] = json_decode($bk, true); $run("UPDATE wa_messages SET bill_cat = ?, billable = ? WHERE wamid IN ({IN})", $ids, [$pc, $pb]); }
    };
    try { $billed(); }
    catch (PDOException $e) {   // the billing columns are missing (as in the single path): add them once, then do it again; status alone if that still fails
        try { $pdo->exec("ALTER TABLE wa_messages ADD COLUMN bill_cat VARCHAR(16) NOT NULL DEFAULT ''"); } catch (PDOException $e2) { }
        try { $pdo->exec("ALTER TABLE wa_messages ADD COLUMN billable TINYINT NULL"); } catch (PDOException $e2) { }
        try { $billed(); } catch (PDOException $e3) { foreach ($g1 as $k => $ids) { $st = explode('|', $k, 2)[0]; $g2[$st] = array_merge($g2[$st] ?? [], $ids); } }
    }
    foreach ($g2 as $st => $ids) $run("UPDATE wa_messages SET status = ? WHERE wamid IN ({IN}) AND status NOT IN (" . ($skipM[$st] ?? "'failed'") . ")", $ids, [$st]);
    try {   // campaign people keep the latest delivery state
        if (function_exists('wa_more_tables')) wa_more_tables($pdo);
        foreach ($camp as $st => $ids) $run("UPDATE wa_camp_items SET last_status = ? WHERE wamid IN ({IN}) AND last_status NOT IN (" . ($skipM[$st] ?? "'failed'") . ")", $ids, [$st]);
    } catch (Throwable $e) { }
    wa_stq_mark_dirty($pdo, array_values($dirty));
    return $moved;
}

function wa_sig_ok(string $raw): bool
{
    $sec = wa_cfg_val('WA_APP_SECRET'); if ($sec === '') return false;
    $h = (string)($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? ''); if (stripos($h, 'sha256=') !== 0) return false;
    return hash_equals('sha256=' . hash_hmac('sha256', $raw, $sec), $h);
}

/** 🏪 While Auto assign runs, the admin panel (Admin / HR / control tower) and a Sales Head (designation lead / head / manager in a sales department)
 *  still give, take and move chats freely. Everyone else: only Take over and handing over their own chats. */
function wa_boss_ok(PDO $pdo, array $auth): bool
{
    if (wa_is_admin($pdo, $auth)) return true; $e = (int)($auth['employee_id'] ?? 0); if ($e <= 0 || !function_exists('sales_role_kind')) return false;
    try { $q = $pdo->prepare("SELECT d.department_name, e.designation FROM employees e LEFT JOIN departments d ON d.department_id = e.department_id WHERE e.employee_id = ?"); $q->execute([$e]); $r = $q->fetch(); return $r && sales_role_kind((string)$r['department_name'], (string)$r['designation']) === 'head'; } catch (Throwable $x) { return false; }
}
function wa_guard_admin(PDO $pdo, array $auth): void { if (!convo_is_admin($auth) && !ct_admin_ok($pdo, $auth)) require_role(['Admin', 'HR'], $auth); }
function wa_is_admin(PDO $pdo, array $auth): bool { return convo_is_admin($auth) || ct_admin_ok($pdo, $auth) || in_array((string)($auth['role'] ?? ''), ['Admin', 'HR'], true); }
/** May this login read / write the chat? Admin / HR / control tower: all. A salesperson: only chats assigned to them. */
/** TAKING OVER CHATS — everyone in a Sales department may open the 👥 Team list (every live chat, filter by person, search) and TAKE OVER any chat
 *  ("Y took it from X"; X's copy locks at once). The admin only ticks the few people who must NOT (Team & rules → Team & routing → Taking over chats),
 *  so nobody has to be set up one by one. Complaint chats are never taken over by a salesperson. Watching = read only; replying needs Take over. */
function wa_sales_ids(PDO $pdo): array { static $s = null; if ($s !== null) return $s; $s = []; try { $s = array_map('intval', $pdo->query("SELECT e.employee_id FROM employees e LEFT JOIN departments d ON d.department_id = e.department_id WHERE e.status != 'ex' AND d.department_name LIKE '%sales%'")->fetchAll(PDO::FETCH_COLUMN)); } catch (Throwable $e) { } return $s; }
function wa_to_blocked(PDO $pdo): array { static $b = null; if ($b !== null) return $b; $v = json_decode((string)setting_get($pdo, 'wa_to_block', '[]'), true); return $b = array_values(array_filter(array_map('intval', is_array($v) ? $v : []))); }
function wa_to_only(PDO $pdo): array { static $o = null; if ($o !== null) return $o; $v = json_decode((string)setting_get($pdo, 'wa_to_allow', '[]'), true); return $o = array_values(array_filter(array_map('intval', is_array($v) ? $v : []))); }
function wa_to_mode(PDO $pdo): string { return (string)setting_get($pdo, 'wa_to_mode', 'all') === 'only' ? 'only' : 'all'; }   // 'all' = everyone in Sales except the blocked · 'only' = just the ticked people (change it any day)
function wa_can_takeover(PDO $pdo, array $auth): bool { if (wa_is_admin($pdo, $auth)) return true; $e = (int)($auth['employee_id'] ?? 0); if ($e <= 0) return false; if (wa_to_mode($pdo) === 'only') return in_array($e, wa_to_only($pdo), true); return in_array($e, wa_sales_ids($pdo), true) && !in_array($e, wa_to_blocked($pdo), true); }
function wa_as_set(PDO $pdo, string $k): array { $v = json_decode((string)setting_get($pdo, $k, '[]'), true); return array_values(array_filter(array_map('intval', is_array($v) ? $v : []))); }
/** ASSIGN (give a chat to anybody) is its own right. Until the admin saves it separately, it follows the Take over rule. */
function wa_can_assign(PDO $pdo, array $auth): bool
{
    if (wa_is_admin($pdo, $auth)) return true; $m = (string)setting_get($pdo, 'wa_as_mode', ''); if ($m === '') return wa_can_takeover($pdo, $auth);
    $e = (int)($auth['employee_id'] ?? 0); if ($e <= 0) return false;
    if ($m === 'only') return in_array($e, wa_as_set($pdo, 'wa_as_allow'), true);
    return in_array($e, wa_sales_ids($pdo), true) && !in_array($e, wa_as_set($pdo, 'wa_as_block'), true);
}
function wa_is_manager(PDO $pdo, array $auth): bool { return wa_can_takeover($pdo, $auth) || wa_can_assign($pdo, $auth); }   // (old name, used by the team list)
function wa_can_chat(PDO $pdo, array $auth, array $contact): bool
{
    if (wa_is_admin($pdo, $auth)) return true;
    $e = (int)($auth['employee_id'] ?? 0); if ($e > 0 && (int)$contact['assigned_emp'] === $e) { if (wa_cx_hidden($pdo, $contact)) return wa_cx_owner($pdo, $auth, $contact); return true; }   // 🎫 an open complaint: the salesperson who holds the chat cannot open or write it until Customer Care solves it
    if (wa_fb_writer($pdo, $auth, $contact)) return true;   // 💬 the Feedback team writes to a customer inside the feedback flow (the chat stays with its holder)
    return wa_cx_owner($pdo, $auth, $contact);   // 🎫 the complaint team member who owns this customer's open ticket uses the same chat box (voice notes, photos, "/", pre-made messages)
}
/** May READ this chat (the 👥 Team list): its holder, an admin, or anyone allowed to take over. Sending still needs wa_can_chat. */
/** 🎫 owner, 1 Dec 2026: "a complaint chat must not be in the salesperson's chats - only the admin panel / Customer Care; when Customer Care solves it, it comes back to the
 *  salesperson by itself". While the chat has an open ticket (cx_id) it is hidden from its holder's lists and the holder cannot open or write it; the chat stays HIS
 *  (assigned_emp is not touched), so when the ticket is solved (cx_unlink_chat sets cx_id = 0) it is back in his list at once. Switch: wa_cx_hide_sales = 0. */
function wa_cx_hidden(PDO $pdo, array $c): bool { return (int)($c['cx_id'] ?? 0) > 0 && (string)setting_get($pdo, 'wa_cx_hide_sales', '1') !== '0'; }
/** The SQL condition that leaves complaint chats out of a salesperson's list (his own tickets as Customer Care stay in). '' = nothing to add. */
function wa_cx_hide_sql(PDO $pdo, int $emp, string $alias = 'c'): string
{
    if ((string)setting_get($pdo, 'wa_cx_hide_sales', '1') === '0') return '';
    $own = []; if ($emp > 0) { try { $q = $pdo->prepare("SELECT id FROM cx_cases WHERE owner_emp = ? AND status IN ('open', 'reopened')"); $q->execute([$emp]); $own = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)); } catch (Throwable $e) { } }
    return '(' . $alias . '.cx_id IS NULL OR ' . $alias . '.cx_id = 0' . ($own ? ' OR ' . $alias . '.cx_id IN (' . implode(',', $own) . ')' : '') . ')';
}
function wa_can_watch(PDO $pdo, array $auth, array $contact): bool { return wa_can_chat($pdo, $auth, $contact) || wa_can_takeover($pdo, $auth) || wa_can_assign($pdo, $auth); }
/** 🙋 A chat in the Requests list may be OPENED (read only) by any salesperson before taking it: 'req' = nobody has it yet, 'grab' = its person has not
 *  answered the customer for the late-reply minutes. '' = not a Requests chat. Sending still needs the chat (Take over). */
function wa_req_peek(PDO $pdo, array $c): string
{
    if ((int)($c['cx_id'] ?? 0) > 0 || (string)($c['tag'] ?? '') === 'complaint' || (int)($c['optout'] ?? 0) === 1 || (string)($c['status'] ?? '') !== 'open') return '';
    $in = strtotime((string)($c['last_in_at'] ?? '')) ?: 0; if ($in < time() - 86400) return '';
    if ((int)($c['assigned_emp'] ?? 0) <= 0) return 'req';
    $out = strtotime((string)($c['last_out_at'] ?? '')) ?: 0; $min = function_exists('wq_late_min') ? wq_late_min($pdo) : (function_exists('wag_cfg') ? max(1, (int)(wag_cfg($pdo)['unans_min'] ?? 4)) : 4);
    return ($out < $in && $in <= time() - $min * 60) ? 'grab' : '';
}
/** 🔒 owner (4 Dec 2026): "the salesperson may not see the chat until he takes it over". A NEW Requests chat ('req' = given to nobody yet) stays CLOSED for a salesperson
 *  (Sales Executive / Helper / Retailer) until ✋ Take over: no messages, no photos. Not locked: Admin, Sales Head, the chat's own person, a Rescue chat of the Rescue team,
 *  and everybody outside sales (Feedback, Complaints…). Switch: wq_req_hide = 0 opens it again.
 *  owner (4 Dec 2026, later): a chat that already has a person ('grab' = that person did not answer) is NOT locked — the Team list opens it, read it, ✋ Take over as before. */
function wa_req_locked(PDO $pdo, array $auth, array $c): bool
{
    $e = (int)($auth['employee_id'] ?? 0); if ($e <= 0 || (int)($c['assigned_emp'] ?? 0) === $e) return false;
    try { if ((string)setting_get($pdo, 'wq_req_hide', '1') !== '1') return false; } catch (Throwable $x) { }
    if (wa_req_peek($pdo, $c) !== 'req') return false;   // only a chat given to nobody; a colleague's chat (Team list, 'grab') opens as before
    static $kind = [];
    if (!isset($kind[$e])) { $kind[$e] = ''; try { if (function_exists('sales_role_kind')) { $q = $pdo->prepare("SELECT d.department_name, e.designation FROM employees e LEFT JOIN departments d ON d.department_id = e.department_id WHERE e.employee_id = ?"); $q->execute([$e]); $r = $q->fetch(); $kind[$e] = $r ? sales_role_kind((string)$r['department_name'], (string)$r['designation']) : ''; } } catch (Throwable $x) { $kind[$e] = ''; } }
    if ($kind[$e] === '' || $kind[$e] === 'head' || wa_is_admin($pdo, $auth)) return false;
    if (function_exists('wq_rescue_may_read') && wq_rescue_may_read($pdo, $auth, (string)($c['phone'] ?? ''))) return false;   // 🛟 Rescue works as before
    return true;
}
/** Once: an index so "every chat this person ever had" stays fast. */
function wa_assign_idx(PDO $pdo): void
{
    static $d = false; if ($d) return; $d = true;
    try { if ((string)setting_get($pdo, 'wa_assign_idx', '') === '1') return; $pdo->exec("ALTER TABLE wa_assign_log ADD INDEX k_to (to_emp, phone)"); } catch (Throwable $e) { }
    try { setting_set($pdo, 'wa_assign_idx', '1'); } catch (Throwable $e) { }
}
/** 🔎 A phone search pattern: "+91 98791 94711", "919879194711" or "98791-94711" all find the chat (numbers are kept as the last 10 digits). */
function wa_q_like(string $q): string
{
    $q = trim($q); $d = preg_replace('/\D+/', '', $q);
    if (strlen($d) >= 10) return '%' . substr($d, -10) . '%';
    if (strlen($d) >= 4 && !preg_match('/\p{L}/u', $q)) return '%' . $d . '%';
    return '%' . addcslashes($q, '%_\\') . '%';
}
/** 🏷 The person's tag: true when this chat was ever given to $emp (the assign log keeps every move), so they may READ it even after someone else took it over. */
function wa_was_mine(PDO $pdo, string $key, int $emp): bool
{
    if ($emp <= 0 || $key === '') return false;
    try { $q = $pdo->prepare("SELECT 1 FROM wa_assign_log WHERE phone = ? AND to_emp = ? LIMIT 1"); $q->execute([$key, $emp]); return (bool)$q->fetchColumn(); } catch (Throwable $e) { return false; }
}
/** 🏷 First person each chat was given to (their name tag) + everyone it was with. [phone => ['first' => emp, 'all' => [emp, …]]] */
function wa_owner_tags(PDO $pdo, array $phones): array
{
    wa_assign_idx($pdo);
    $phones = array_values(array_unique(array_filter(array_map('strval', $phones)))); if (!$phones) return []; $o = [];
    try { $q = $pdo->prepare("SELECT phone, to_emp FROM wa_assign_log WHERE to_emp > 0 AND phone IN (" . implode(',', array_fill(0, count($phones), '?')) . ") ORDER BY id"); $q->execute($phones);
        foreach ($q->fetchAll() as $r) { $k = (string)$r['phone']; $e = (int)$r['to_emp']; if (!isset($o[$k])) $o[$k] = ['first' => $e, 'all' => []]; $o[$k]['all'][$e] = 1; } } catch (Throwable $e) { }
    foreach ($o as &$x) $x['all'] = array_keys($x['all']); unset($x); return $o;
}
/** 🎫 The Complaint team may open a customer's photos / videos when that customer has a complaint ticket: the person who owns or raised one of
 *  this customer's tickets, or anyone who handled a ticket in the last 90 days (the Complaint team), for a customer with a ticket in the last 90 days. */
if (!function_exists('cx_can_media')) {
function cx_can_media(PDO $pdo, array $auth, array $phones): bool
{
    $me = (int)($auth['employee_id'] ?? 0); if ($me <= 0 || !$phones) return false; $since = date('Y-m-d H:i:s', time() - 90 * 86400);
    try {
        $in = implode(',', array_fill(0, count($phones), '?'));
        $q = $pdo->prepare("SELECT owner_emp, raised_by FROM cx_cases WHERE phone IN ($in) AND raised_at >= ?"); $q->execute(array_merge(array_values($phones), [$since])); $rows = $q->fetchAll();
        if (!$rows) return false;
        foreach ($rows as $r) if ((int)$r['owner_emp'] === $me || (int)$r['raised_by'] === $me) return true;
        $t = $pdo->prepare("SELECT 1 FROM cx_cases WHERE owner_emp = ? AND raised_at >= ? LIMIT 1"); $t->execute([$me, $since]); if ($t->fetchColumn()) return true;
        $t = $pdo->prepare("SELECT 1 FROM cx_events WHERE emp_id = ? AND at >= ? LIMIT 1"); $t->execute([$me, $since]); return (bool)$t->fetchColumn();
    } catch (Throwable $e) { return false; }
}
}
/** ⚠ A chat with an OPEN complaint: the complaint team speaks to the customer (one voice). The salesperson keeps the chat, reads it and writes NOTES
 *  for the team (wa.cx_note). Returns '' when this person may send, otherwise the reason. Admins and the case owner may always send. */
function wa_cx_lock(PDO $pdo, array $auth, array $c): string
{
    $id = (int)($c['cx_id'] ?? 0); if ($id <= 0 || wa_is_admin($pdo, $auth)) return '';
    if ((string)setting_get($pdo, 'wa_cx_lock', '0') !== '1') return '';   // the owner's rule: a salesperson may answer a complaint chat too (set wa_cx_lock = 1 to bring back "one voice")
    try { $q = $pdo->prepare("SELECT id, owner_emp, status FROM cx_cases WHERE id = ?"); $q->execute([$id]); $k = $q->fetch(); } catch (Throwable $e) { return ''; }
    if (!$k || !in_array((string)$k['status'], ['open', 'reopened'], true)) return '';
    if ((int)$k['owner_emp'] > 0 && (int)$k['owner_emp'] === (int)($auth['employee_id'] ?? 0)) return '';
    return 'This customer has an open complaint (C-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT) . ') — the complaint team answers them now, so the customer hears one voice. Write a 📝 note for the team instead.';
}
/** The person who owns this chat's open complaint (the complaint team member) — they may message the customer even though the chat stays with the salesperson. */
function wa_cx_owner(PDO $pdo, array $auth, array $c): bool
{
    $me = (int)($auth['employee_id'] ?? 0); if ($me <= 0 || (string)($c['phone'] ?? '') === '') return false;
    // owner (13 Nov): the ticket decides, not the mark on the chat — whoever owns an OPEN ticket of this customer's number opens and answers the chat
    // (a ticket raised from a call / IVR / Tracking never marked the chat, so Customer Care got "This chat is assigned to someone else")
    try { $q = $pdo->prepare("SELECT 1 FROM cx_cases WHERE phone = ? AND owner_emp = ? AND status IN ('open', 'reopened') LIMIT 1"); $q->execute([(string)$c['phone'], $me]); return (bool)$q->fetchColumn(); } catch (Throwable $e) { return false; }
}
/** 💬 Someone with the 'Feedback' tick (Roles page) may open and answer this chat while the customer is inside the feedback flow (feedback.php → fb_active). The chat is not moved to them. */
function wa_fb_writer(PDO $pdo, array $auth, array $c): bool
{
    if ((int)($auth['employee_id'] ?? 0) <= 0 || (string)($c['phone'] ?? '') === '' || !function_exists('user_can') || !user_can($auth, 'feedback')) return false;
    if (!function_exists('fb_active') && is_file(__DIR__ . '/feedback.php')) { try { require_once __DIR__ . '/feedback.php'; } catch (Throwable $e) { return false; } }
    return function_exists('fb_active') && fb_active($pdo, (string)$c['phone']);
}
function wa_contact(PDO $pdo, string $key): ?array { $q = $pdo->prepare("SELECT * FROM wa_contacts WHERE phone = ?"); $q->execute([$key]); $r = $q->fetch(); return $r ?: null; }

/** Sends a text from the number the customer last used. Inside the 24-hour window only (templates come with the campaign step). */
/** 🌙 UNIVERSAL QUIET HOURS (owner, 21 Nov): NO automatic message (campaign, marketing, follow-up, Lineup, recovery, drip) goes between 03:00 and 09:00 IST; follow-ups may run until 03:00. Replies to a customer who wrote, and order messages, are not touched. */
if (!function_exists('wa_quiet_hours')) { function wa_quiet_hours($ts = null, $who = ''): bool { $h = (int)date('G', $ts === null ? time() : (int)$ts); $end = 9;   /* owner 3 Dec 2026: "so that the load does not come at 9": the automatic follow-ups (60-Day Follow-up, After-Order, their rescue) start at 08:00; Cold, the campaigns (Module A) and their rescue stay at 09:00 - the morning pile of the night no longer starts together with them. Back to 9: setting wa_quiet_end_h = 9. */
    if (!in_array($who, ['campaign', 'recover'], true)) { static $e = null; if ($e === null) { $e = 8; try { global $pdo; if ($pdo instanceof PDO && function_exists('setting_get')) $e = max(6, min(9, (int)setting_get($pdo, 'wa_quiet_end_h', '8'))); } catch (Throwable $x) { $e = 8; } } $end = $e; }
    return $h >= 3 && $h < $end; } }
/** ⏸ owner (22 Nov): a salesperson (or admin) can STOP BOT MESSAGES for one customer for a time ("I will send the address in the evening"): returns the end time (Y-m-d H:i:s) while the pause runs, else null. Stored in wq_meta 'botpause:<10 digits>'. No automatic message (bot, follow-up, flow, recovery, campaign) goes meanwhile; a person can always write. */
function wa_bot_paused(PDO $pdo, string $key): ?string
{
    static $m = []; $k = substr(preg_replace('/\D+/', '', $key), -10); if (strlen($k) < 10) return null; if (array_key_exists($k, $m)) return $m[$k];
    $r = null; try { $q = $pdo->prepare("SELECT v FROM wq_meta WHERE k = ?"); $q->execute(['botpause:' . $k]); $v = (string)$q->fetchColumn(); if ($v !== '' && strtotime($v) > time()) $r = $v; } catch (Throwable $e) { }
    return $m[$k] = $r;
}
function wa_send_text(PDO $pdo, array $c, string $text, string $who, int $empId, string $replyTo = ''): array   // $replyTo: the wamid of the customer's / our message this one answers (↩ swipe to reply)
{
    if (in_array($who, ['followup', 'campaign', 'recover'], true) && wa_quiet_hours(null, $who)) return [false, 'Quiet hours: no automatic message goes.'];   // 🌙 universal rule (owner, 21 Nov)
    if ((int)$c['optout'] === 1) return [false, 'This customer opted out — do not message them.'];
    if ($empId === 0 && in_array($who, ['bot', 'auto', 'flow', 'campaign', 'followup', 'recover'], true) && ($__bp = wa_bot_paused($pdo, (string)$c['phone']))) return [false, 'Bot messages are paused for this customer until ' . date('g:i a', strtotime($__bp)) . '.'];   // ⏸ stopped by the salesperson
    if ($empId === 0 && in_array($who, ['bot', 'auto', 'flow', 'campaign'], true) && function_exists('wa_auto_muted') && wa_auto_muted($pdo, (string)$c['phone'])) return [false, 'Order completed — automatic messages are off for this customer until tomorrow night.'];   // ✅ one lock for every engine
    if (empty($c['last_in_at']) || strtotime((string)$c['last_in_at']) < time() - 86400) return [false, 'The 24-hour reply window is closed. Only an approved template can be sent now.'];
    $q = $pdo->prepare("SELECT phone_id FROM wa_numbers WHERE id = ?"); $q->execute([(int)$c['last_number_id']]); $pid = (string)$q->fetchColumn();
    if ($pid === '') $pid = wa_cfg_val('WA_PHONE_ID'); if ($pid === '') return [false, 'WA_PHONE_ID is missing in config.php.'];
    if ((int)$c['last_number_id'] > 0) {   // WhatsApp's 24-hour window belongs to ONE number: a chat moved to another number has no window there yet → only a pre-made message can open it
        try { $wq = $pdo->prepare("SELECT SUM(number_id = ?) AS here, COUNT(*) AS tot FROM wa_messages WHERE phone = ? AND dir = 'in' AND ts >= ?"); $wq->execute([(int)$c['last_number_id'], $c['phone'], date('Y-m-d H:i:s', time() - 86400)]); $wr = $wq->fetch();
            if ($wr && (int)$wr['tot'] > 0 && (int)$wr['here'] === 0) return [false, 'This customer has not written to this number in the last 24 hours — send a pre-made message from it first (WhatsApp only allows that here).']; } catch (Throwable $e) { }
    }
    if ($who !== 'emp') {   // the bot / flows / auto-replies: never the same words to the same customer twice within a minute (two engines answering one message)
        try { $q = $pdo->prepare("SELECT wamid FROM wa_messages WHERE phone = ? AND dir = 'out' AND body = ? AND ts >= ? LIMIT 1"); $q->execute([$c['phone'], $text, date('Y-m-d H:i:s', time() - 60)]); $w = $q->fetchColumn(); if ($w !== false) return [true, (string)$w]; } catch (Throwable $e) { }
    }
    [$code, $d] = wa_api('POST', '/' . $pid . '/messages', ['messaging_product' => 'whatsapp', 'to' => (string)($c['wa_id'] ?: '91' . $c['phone']), 'type' => 'text', 'text' => ['body' => $text, 'preview_url' => false]] + ($replyTo !== '' ? ['context' => ['message_id' => $replyTo]] : []));
    $wamid = (string)($d['messages'][0]['id'] ?? '');
    $useNum = (int)$c['last_number_id'];
    if ($code < 200 || $code >= 300 || $wamid === '') {
        $e = wa_err($d); $ec = (int)($d['error']['code'] ?? 0); wa_log($pdo, 'send', false, $c['phone'] . ' · ' . $e);
        if ($ec === 131042) {   // Meta: the WhatsApp account of this number has a payment problem — every message from it fails
            $lab = ''; try { $q2 = $pdo->prepare("SELECT label, display FROM wa_numbers WHERE id = ?"); $q2->execute([$useNum]); $r2 = $q2->fetch(); $lab = $r2 ? trim((string)($r2['label'] ?: $r2['display'])) : ''; } catch (Throwable $e2) { }
            try { setting_set($pdo, 'wa_payblock_' . $useNum, date('Y-m-d H:i:s')); } catch (Throwable $e2) { }   // the Numbers page shows a red 'Payment problem' tag on this number
            $alt = null;   // another number the customer wrote to in the last 24 hours can still answer (WhatsApp allows free text only inside that window, per number)
            try { $q3 = $pdo->prepare("SELECT n.id, n.phone_id FROM wa_messages m JOIN wa_numbers n ON n.id = m.number_id WHERE m.phone = ? AND m.dir = 'in' AND m.number_id <> ? AND m.ts >= ? ORDER BY m.ts DESC LIMIT 1"); $q3->execute([$c['phone'], $useNum, date('Y-m-d H:i:s', time() - 86400)]); $alt = $q3->fetch() ?: null; } catch (Throwable $e2) { }
            if ($alt) {
                [$code2, $d2] = wa_api('POST', '/' . $alt['phone_id'] . '/messages', ['messaging_product' => 'whatsapp', 'to' => (string)($c['wa_id'] ?: '91' . $c['phone']), 'type' => 'text', 'text' => ['body' => $text, 'preview_url' => false]] + ($replyTo !== '' ? ['context' => ['message_id' => $replyTo]] : []));
                $wamid2 = (string)($d2['messages'][0]['id'] ?? '');
                if ($code2 >= 200 && $code2 < 300 && $wamid2 !== '') { $wamid = $wamid2; $useNum = (int)$alt['id']; $replyTo = ''; $pdo->prepare("UPDATE wa_contacts SET last_number_id = ? WHERE phone = ?")->execute([$useNum, $c['phone']]); wa_log($pdo, 'send', true, $c['phone'] . ' · answered from another number because ' . ($lab !== '' ? $lab : 'the first number') . ' has a payment problem'); }
            }
            if ($wamid === '') return [false, 'Payment problem on ' . ($lab !== '' ? '“' . $lab . '”' : 'this number') . ' (Meta code 131042): its WhatsApp account has no working payment method. Fix it in Meta → WhatsApp Manager → that account → Settings → Payment settings. This customer has not written to another number in the last 24 hours, so it cannot be answered from another number yet.'];
        } else return [false, $e];
    }
    $now = date('Y-m-d H:i:s');
    try { if ((string)setting_get($pdo, 'wa_payblock_' . $useNum, '') !== '') setting_set($pdo, 'wa_payblock_' . $useNum, ''); } catch (Throwable $e2) { }   // a message went out: the payment problem is gone
    $pdo->prepare("INSERT INTO wa_messages (wamid, phone, number_id, dir, mtype, body, status, who, emp_id, ts) VALUES (?, ?, ?, 'out', 'text', ?, 'sent', ?, ?, ?)")->execute([$wamid, $c['phone'], $useNum, $text, $who, $empId, $now]);
    if ($replyTo !== '') { try { $pdo->prepare("UPDATE wa_messages SET reply_to = ? WHERE wamid = ?")->execute([mb_substr($replyTo, 0, 120), $wamid]); } catch (Throwable $e) { } }
    $pdo->prepare("UPDATE wa_contacts SET last_out_at = ? WHERE phone = ?")->execute([$now, $c['phone']]);
    return [true, $wamid];
}

/** A message with up to 3 quick-reply buttons (inside the 24-hour window, free): the customer answers with ONE tap and his tap arrives as a normal text (the button's title). Used by the bot's follow-ups (wording B). Returns [ok, wamid|error]. */
function wa_send_buttons(PDO $pdo, array $c, string $text, array $buttons, string $who, int $empId, int $imgLib = 0): array
{
    if (in_array($who, ['followup', 'campaign', 'recover'], true) && wa_quiet_hours(null, $who)) return [false, 'Quiet hours: no automatic message goes.'];   // 🌙 universal rule (owner, 21 Nov)
    if ((int)$c['optout'] === 1) return [false, 'This customer opted out.'];
    if ($empId === 0 && in_array($who, ['bot', 'auto', 'flow', 'campaign', 'followup', 'recover'], true) && ($__bp = wa_bot_paused($pdo, (string)$c['phone']))) return [false, 'Bot messages are paused for this customer until ' . date('g:i a', strtotime($__bp)) . '.'];   // ⏸ stopped by the salesperson
    if ($empId === 0 && in_array($who, ['bot', 'auto', 'flow', 'campaign'], true) && function_exists('wa_auto_muted') && wa_auto_muted($pdo, (string)$c['phone'])) return [false, 'Order completed — automatic messages are off.'];
    if (empty($c['last_in_at']) || strtotime((string)$c['last_in_at']) < time() - 86400) return [false, 'The 24-hour reply window is closed.'];
    $text = mb_substr(trim($text), 0, 1000); $btn = []; foreach (array_slice(array_values($buttons), 0, 3) as $i => $t) $btn[] = ['type' => 'reply', 'reply' => ['id' => 'fu_' . ($i + 1), 'title' => mb_substr((string)$t, 0, 20)]]; if ($text === '' || !$btn) return [false, 'Nothing to send.'];
    $q = $pdo->prepare("SELECT phone_id FROM wa_numbers WHERE id = ?"); $q->execute([(int)$c['last_number_id']]); $pid = (string)$q->fetchColumn(); if ($pid === '') $pid = wa_cfg_val('WA_PHONE_ID'); if ($pid === '') return [false, 'WA_PHONE_ID is missing.'];
    $__hdr = null; if ($imgLib > 0) { try { if (!function_exists('wa_lib_row') && is_file(__DIR__ . '/wa_media.php')) require_once __DIR__ . '/wa_media.php'; $__lr = function_exists('wa_lib_row') ? wa_lib_row($pdo, $imgLib) : null; if ($__lr && (string)$__lr['kind'] === 'image') { [$__mid] = wa_lib_media_id($pdo, $__lr, $pid); if ($__mid !== '') $__hdr = ['type' => 'image', 'image' => ['id' => $__mid]]; } } catch (Throwable $e) { $__hdr = null; } }   /* owner 29 Nov: the offer goes with a photo on top (inside the 24-hour window, free) */
    $__iv = ['type' => 'button', 'body' => ['text' => $text], 'action' => ['buttons' => $btn]]; if ($__hdr) $__iv['header'] = $__hdr;
    [$code, $d] = wa_api('POST', '/' . $pid . '/messages', ['messaging_product' => 'whatsapp', 'to' => (string)($c['wa_id'] ?: '91' . $c['phone']), 'type' => 'interactive', 'interactive' => $__iv]);
    if ($__hdr && ($code < 200 || $code >= 300)) { unset($__iv['header']); $__hdr = null; [$code, $d] = wa_api('POST', '/' . $pid . '/messages', ['messaging_product' => 'whatsapp', 'to' => (string)($c['wa_id'] ?: '91' . $c['phone']), 'type' => 'interactive', 'interactive' => $__iv]); }   // the photo was refused: the same offer without it
    $wamid = (string)($d['messages'][0]['id'] ?? ''); if ($code < 200 || $code >= 300 || $wamid === '') return [false, wa_err($d)];
    $now = date('Y-m-d H:i:s'); $shown = ($__hdr ? "[Photo]\n" : '') . $text . "\n▫ " . implode(' · ', array_map(fn($b) => (string)$b['reply']['title'], $btn));
    $pdo->prepare("INSERT INTO wa_messages (wamid, phone, number_id, dir, mtype, body, status, who, emp_id, ts) VALUES (?, ?, ?, 'out', 'text', ?, 'sent', ?, ?, ?)")->execute([$wamid, $c['phone'], (int)$c['last_number_id'], $shown, $who, $empId, $now]);
    $pdo->prepare("UPDATE wa_contacts SET last_out_at = ? WHERE phone = ?")->execute([$now, $c['phone']]);
    return [true, $wamid];
}

/** Answer the browser now and keep working (LiteSpeed on Hostinger / PHP-FPM). Without either, it is a normal answer at the end. */
function wa_reply_early(array $data): void
{
    if (!function_exists('litespeed_finish_request') && !function_exists('fastcgi_finish_request')) { echo json_encode($data); return; }
    http_response_code(200); if (!headers_sent()) header('Content-Type: application/json'); echo json_encode($data);
    ignore_user_abort(true); if (function_exists('litespeed_finish_request')) litespeed_finish_request(); else fastcgi_finish_request();
}
/** Duplicate stop for wa.send. Returns the wamid of the first send when this is a repeat, else null (and claims the tap id). */
function wa_send_dup(PDO $pdo, string $key, string $text, string $cid): ?string
{
    try {
        if (!(function_exists('schema_done') && schema_done($pdo, 'wa_send_ids', __FILE__))) { $pdo->exec("CREATE TABLE IF NOT EXISTS wa_send_ids (cid VARCHAR(40) NOT NULL PRIMARY KEY, phone VARCHAR(12) NOT NULL, wamid VARCHAR(120) NOT NULL DEFAULT '', at DATETIME NOT NULL, KEY k_at (at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); if (function_exists('schema_mark')) schema_mark($pdo, 'wa_send_ids', __FILE__); }
        if ($cid !== '') {
            $q = $pdo->prepare("INSERT IGNORE INTO wa_send_ids (cid, phone, at) VALUES (?, ?, ?)"); $q->execute([$cid, $key, date('Y-m-d H:i:s')]);
            if ($q->rowCount() === 0) { $w = $pdo->prepare("SELECT wamid FROM wa_send_ids WHERE cid = ?"); $w->execute([$cid]); return (string)$w->fetchColumn() ?: 'pending'; }   // the same tap again
            if (mt_rand(1, 200) === 1) $pdo->exec("DELETE FROM wa_send_ids WHERE at < '" . date('Y-m-d H:i:s', time() - 2 * 86400) . "'");
        }
        $q = $pdo->prepare("SELECT wamid FROM wa_messages WHERE phone = ? AND dir = 'out' AND body = ? AND ts >= ? ORDER BY id DESC LIMIT 1"); $q->execute([$key, $text, date('Y-m-d H:i:s', time() - 20)]);
        $w = $q->fetchColumn(); if ($w !== false) { wa_send_claim_done($pdo, $cid, (string)$w); return (string)$w; }   // the same words to the same customer a moment ago
    } catch (Throwable $e) { }
    return null;
}
function wa_send_claim_done(PDO $pdo, string $cid, string $wamid): void { if ($cid === '') return; try { $pdo->prepare("UPDATE wa_send_ids SET wamid = ? WHERE cid = ?")->execute([$wamid, $cid]); } catch (Throwable $e) { } }
function wa_send_claim_drop(PDO $pdo, string $cid): void { if ($cid === '') return; try { $pdo->prepare("DELETE FROM wa_send_ids WHERE cid = ?")->execute([$cid]); } catch (Throwable $e) { } }   // it failed: a retry with the same id may go

if (!defined('WA_MAX_OPEN')) define('WA_MAX_OPEN', 8);   // one salesperson holds at most 8 open chats
if (!defined('WA_TAGS')) define('WA_TAGS', ['price' => 'Price', 'buy' => 'Wants to buy', 'order_status' => 'Order status', 'complaint' => 'Complaint', 'other' => 'Other']);

/** Sales people (department name contains "sales"), who is present today, how many open chats each has — best pick first. */
function wa_people(PDO $pdo, int $numId = 0): array
{
    $maxOpen = function_exists('wa_team_cfg') ? (int)wa_team_cfg($pdo)['max_open'] : WA_MAX_OPEN;
    $handlers = []; if ($numId > 0) { $hq = $pdo->prepare("SELECT handlers FROM wa_numbers WHERE id = ?"); try { $hq->execute([$numId]); $handlers = array_values(array_filter(array_map('intval', explode(',', (string)$hq->fetchColumn())))); } catch (PDOException $e) { } }   // the people who handle this number come first
    $stats = function_exists('wa_person_stats') ? wa_person_stats($pdo) : [];
    $rows = $pdo->query("SELECT e.employee_id, e.full_name FROM employees e LEFT JOIN departments d ON d.department_id = e.department_id WHERE e.status != 'ex' AND d.department_name LIKE '%sales%' ORDER BY e.full_name")->fetchAll();
    $since = date('Y-m-d H:i:s', time() - 20 * 3600); $out = [];   // same rule as attendance_open_row(): punched in within 20 h, not out yet
    foreach ($rows as $r) {
        $id = (int)$r['employee_id'];
        $q = $pdo->prepare("SELECT COUNT(*) FROM attendance WHERE employee_id = ? AND punch_in IS NOT NULL AND punch_out IS NULL AND punch_in >= ?"); $q->execute([$id, $since]); $present = (int)$q->fetchColumn() > 0;   // open shift of the last 20 h, not "today's row": shifts run past midnight
        $q = $pdo->prepare("SELECT COUNT(*) FROM wa_contacts WHERE assigned_emp = ? AND status = 'open'"); $q->execute([$id]); $open = (int)$q->fetchColumn();
        $q = $pdo->prepare("SELECT MAX(at) FROM wa_assign_log WHERE to_emp = ?"); $q->execute([$id]); $last = (string)$q->fetchColumn();
        $out[] = ['emp_id' => $id, 'name' => (string)$r['full_name'], 'present' => $present, 'open' => $open, 'full' => $open >= $maxOpen, 'last_assigned' => $last, 'handler' => in_array($id, $handlers, true), 'median' => $stats[$id]['median'] ?? null];
    }
    // present first, not full first, fewest open chats, then the one who has waited longest since the last assignment
    // present first, not full first, the number's own handlers, fewest open chats, the quicker replier (median minutes), then the one who has waited longest since the last assignment
    usort($out, fn($a, $b) => [(int)$b['present'], (int)!$b['full'], (int)$b['handler'], $a['open'], $a['median'] ?? 99999, $a['last_assigned'], $a['name']] <=> [(int)$a['present'], (int)!$a['full'], (int)$a['handler'], $b['open'], $b['median'] ?? 99999, $b['last_assigned'], $b['name']]);
    $best = true;
    foreach ($out as &$o) {
        $o['best'] = $best && $o['present'] && !$o['full']; if ($o['best']) $best = false;
        $o['why'] = !$o['present'] ? 'Offline · not punched in' : ($o['full'] ? 'Has ' . $o['open'] . ' open chats (full)' : ($o['best'] ? 'Present · ' . ($o['handler'] ? 'handles this number · ' : '') . 'fewest open chats (' . $o['open'] . ')' : 'Present · ' . ($o['handler'] ? 'handles this number · ' : '') . $o['open'] . ' open chat' . ($o['open'] === 1 ? '' : 's')));
    } unset($o);
    return $out;
}
/** Everyone who is not in sales (for an admin's Assign search): at work or not, open chats. Sorted: at work first, then by name. */
function wa_people_others(PDO $pdo, array $skip): array
{
    $maxOpen = function_exists('wa_team_cfg') ? (int)wa_team_cfg($pdo)['max_open'] : WA_MAX_OPEN; $since = date('Y-m-d H:i:s', time() - 20 * 3600); $out = [];
    try { $rows = $pdo->query("SELECT e.employee_id, e.full_name, d.department_name FROM employees e LEFT JOIN departments d ON d.department_id = e.department_id WHERE e.status != 'ex' ORDER BY e.full_name")->fetchAll(); } catch (PDOException $e) { return []; }
    // people who work on the floor, not on chats (owner, 20 Nov: "dispatch and cleaning sit and pack, they do not take chats"): they are not offered in the Assign list
    $rows = array_values(array_filter($rows, function ($r) { return !preg_match('/dispatch|clean|housekeep|packing|packer|warehouse|security|driver|maintenance|courier|delivery/i', (string)($r['department_name'] ?? '')); }));
    $pq = $pdo->prepare("SELECT COUNT(*) FROM attendance WHERE employee_id = ? AND punch_in IS NOT NULL AND punch_out IS NULL AND punch_in >= ?");
    $oq = $pdo->prepare("SELECT COUNT(*) FROM wa_contacts WHERE assigned_emp = ? AND status = 'open'");
    foreach ($rows as $r) {
        $id = (int)$r['employee_id']; if (in_array($id, $skip, true)) continue;
        $present = false; try { $pq->execute([$id, $since]); $present = (int)$pq->fetchColumn() > 0; } catch (PDOException $e) { }
        $oq->execute([$id]); $open = (int)$oq->fetchColumn();
        $out[] = ['emp_id' => $id, 'name' => (string)$r['full_name'], 'present' => $present, 'open' => $open, 'full' => $open >= $maxOpen, 'best' => false, 'other' => true, 'why' => $present ? 'Online · not in sales' : 'Offline · not in sales'];
    }
    usort($out, fn($a, $b) => [(int)$b['present'], $a['name']] <=> [(int)$a['present'], $b['name']]);
    return $out;
}
function wa_counts(PDO $pdo, bool $adm, int $emp): array
{
    $one = function (string $where, array $p = []) use ($pdo) { $q = $pdo->prepare("SELECT COUNT(*) FROM wa_contacts WHERE $where"); $q->execute($p); return (int)$q->fetchColumn(); };
    $wait = "last_in_at IS NOT NULL AND (last_out_at IS NULL OR last_out_at < last_in_at) AND optout = 0 AND status = 'open'";
    if ($emp <= 0) $emp = -1;   // an admin login that is not an employee has no chats of their own
    $hist = "status = 'closed' AND last_in_at IS NOT NULL AND (last_in_at < '" . date('Y-m-d H:i:s', time() - 86400) . "' OR optout = 1 OR EXISTS (SELECT 1 FROM wa_ctags gd WHERE gd.phone = wa_contacts.phone AND gd.tag = 'declined'))";   // 🕘 History: closed chats whose last customer message is more than 24 hours old
    if (!$adm) return ['mine' => $one("assigned_emp = ? AND status = 'open'", [$emp]), 'closed' => $one("assigned_emp = ? AND status = 'closed'", [$emp]), 'history' => $one("assigned_emp = ? AND $hist", [$emp]), 'waiting' => $one("assigned_emp = ? AND $wait", [$emp])];
    return ['mine' => $one("assigned_emp = ? AND status = 'open'", [$emp]), 'unassigned' => $one("assigned_emp = 0 AND status = 'open' AND optout = 0 AND last_in_at IS NOT NULL AND (cx_id IS NULL OR cx_id = 0) AND (tag IS NULL OR tag <> 'complaint') AND NOT EXISTS (SELECT 1 FROM wa_ctags ctx WHERE ctx.phone = wa_contacts.phone AND ctx.tag = 'complaint')"), 'all' => $one("status = 'open' AND last_in_at IS NOT NULL"), 'closed' => $one("status = 'closed' AND last_in_at IS NOT NULL"), 'history' => $one($hist), 'waiting' => $one($wait)];
}
/** Stage B: open chats per feed (query / assigned / community / campaign) — the whole team for an admin, only your own for a salesperson. */
/** When the bot's rules (Teach by talking / facts) were last changed, so an open WhatsApp inbox can refresh its suggestions on the spot. */
function wa_rules_state(PDO $pdo): array
{
    $o = ['at' => '', 'age' => 0, 'lines' => []];
    try {
        $r = $pdo->query("SELECT MAX(updated_at) FROM lib_facts WHERE k IN ('style', 'prices', 'offers', 'rules', 'budget', 'pl', 'limits')")->fetchColumn();
        $kb = function_exists('setting_get') ? json_decode((string)setting_get($pdo, 'kb_changed', ''), true) : null;   // prices / store info / company brain / products (kb_touch)
        if (is_array($kb) && !empty($kb['at']) && (!$r || strcmp((string)$kb['at'], (string)$r) > 0)) { $r = (string)$kb['at']; foreach (array_slice((array)($kb['what'] ?? []), 0, 3) as $w) $o['lines'][] = 'Updated: ' . $w; }
        if (!$r) return $o;
        $o['at'] = (string)$r; $o['age'] = max(0, time() - (int)strtotime((string)$r));
        $b = (string)$pdo->query("SELECT body FROM lib_facts WHERE k = 'style'")->fetchColumn();
        $sl = []; foreach (array_reverse(preg_split('/\R/u', trim($b))) as $l) if (preg_match('/^\s*\d+[.)]\s*(.+)$/u', $l, $m)) { $sl[] = mb_substr(trim($m[1]), 0, 140); if (count($sl) >= 3) break; }
        $o['lines'] = array_slice(array_merge($o['lines'], array_reverse($sl)), 0, 4);
    } catch (Throwable $e) { }
    return $o;
}
/** When this business day started (10:00 → 10:00, the same day as attendance), as 'Y-m-d H:i:s'. */
function wa_bizday_start(PDO $pdo): string
{
    $now = time(); $day = function_exists('biz_day_of') ? biz_day_of($pdo, $now) : (date('H') < 10 ? date('Y-m-d', $now - 86400) : date('Y-m-d', $now));
    $st = function_exists('day_start_for') ? (string)day_start_for($pdo, $day) : '10:00'; if (!preg_match('/^\d{1,2}:\d{2}$/', $st)) $st = '10:00';
    return date('Y-m-d H:i:s', strtotime($day . ' ' . $st . ':00'));
}
function wa_src_counts(PDO $pdo, bool $adm, int $emp): array
{
    $o = wa_src_counts_base($pdo, $adm, $emp);
    if (function_exists('wq_rescue_chip_count')) { try { $rc = wq_rescue_chip_count($pdo, $emp, $adm); if ($rc !== null) $o['rescue'] = $rc; } catch (Throwable $e) { } }   // 🛟 only people who see the Rescue chip get a number
    return $o;
}
/** The heavy count behind the per-number chips (customers who ever wrote to each number). Called by the engine tick, never while a person waits for the chat list. */
function wa_numq_refresh(PDO $pdo): array
{
    $per = []; try { @set_time_limit(120); foreach ($pdo->query("SELECT number_id, COUNT(DISTINCT phone) n FROM wa_messages WHERE dir = 'in' AND number_id > 0 GROUP BY number_id")->fetchAll() as $r) $per[(int)$r['number_id']] = (int)$r['n']; setting_set($pdo, 'wa_numq_cache', json_encode(['t' => time(), 'v' => $per])); } catch (Throwable $e) { }
    return $per;
}
function wa_src_counts_base(PDO $pdo, bool $adm, int $emp): array
{
    $base = "status = 'open' AND last_in_at IS NOT NULL" . ($adm ? '' : ' AND assigned_emp = ' . ($emp > 0 ? $emp : -1)); $o = [];
    try {
        foreach (['community', 'campaign'] as $s) { $q = $pdo->prepare("SELECT COUNT(*) FROM wa_contacts WHERE $base AND source = ?"); $q->execute([$s]); $o[$s] = (int)$q->fetchColumn(); }
        if (function_exists('wa_ad_backfill')) wa_ad_backfill($pdo); $q = $pdo->prepare("SELECT COUNT(*) FROM wa_contacts WHERE $base AND source = 'query' AND last_in_at >= ?"); $q->execute([wa_bizday_start($pdo)]); $o['query'] = (int)$q->fetchColumn();
        $o['assigned'] = (int)$pdo->query("SELECT COUNT(*) FROM wa_contacts WHERE $base AND assigned_emp > 0")->fetchColumn();
        // 📱 queries of this business day per WhatsApp number (TM Perfume House Main / Second …) — a permanent row of chips beside Query / Assigned / Community / Campaign
        // since the number was deployed: every customer who EVER wrote to the number (all-time, open or closed). Counting them is heavy, so it is cached for 5 minutes.
        // ⚡ the list must never wait for this count: an OLD value is shown at once (any age); the engine tick (wa_numq_refresh) renews it every 10 minutes. Only the very first time (no value yet) is it counted here.
        $per = []; $cache = json_decode((string)setting_get($pdo, 'wa_numq_cache', ''), true);
        if (is_array($cache) && is_array($cache['v'] ?? null)) { foreach ($cache['v'] as $k => $v) $per[(int)$k] = (int)$v; }
        else $per = wa_numq_refresh($pdo);
        $o['nums'] = []; foreach ($pdo->query("SELECT id, label, display FROM wa_numbers ORDER BY id")->fetchAll() as $n) $o['nums'][] = ['id' => (int)$n['id'], 'label' => trim((string)$n['label']) !== '' ? (string)$n['label'] : (string)$n['display'], 'n' => $per[(int)$n['id']] ?? 0];
    } catch (Throwable $e) { }
    return $o;
}
/** ↩ Swiped replies: each message that answers an earlier one gets 'quote' = that message (id, dir, type, a short text), so the chat can show it on top and jump to it. */
function wa_add_quotes(PDO $pdo, array &$msgs): void
{
    $ids = []; foreach ($msgs as $m) if (!empty($m['reply_to'])) $ids[(string)$m['reply_to']] = 1; if (!$ids) return; $ids = array_keys($ids); $map = [];
    try { $q = $pdo->prepare("SELECT id, wamid, dir, mtype, body FROM wa_messages WHERE wamid IN (" . implode(',', array_fill(0, count($ids), '?')) . ")"); $q->execute($ids);
        foreach ($q->fetchAll() as $r) { $b = trim((string)$r['body']); $lab = ['image' => '📷 Photo', 'video' => '🎥 Video', 'audio' => '🎤 Voice note', 'voice' => '🎤 Voice note', 'document' => '📄 Document', 'sticker' => '🙂 Sticker', 'template' => ''][(string)$r['mtype']] ?? '';
            $map[(string)$r['wamid']] = ['id' => (int)$r['id'], 'dir' => (string)$r['dir'], 'text' => mb_substr($b !== '' ? ($lab !== '' && $lab !== $b ? $lab . ' · ' . $b : $b) : ($lab !== '' ? $lab : 'Message'), 0, 160)]; } } catch (Throwable $e) { }
    foreach ($msgs as &$m) { if (!empty($m['reply_to'])) $m['quote'] = $map[(string)$m['reply_to']] ?? ['id' => 0, 'dir' => '', 'text' => 'An earlier message']; } unset($m);
}
/** A line in the chat timeline ("Given to Priya by Admin") — not a WhatsApp message, never sent to the customer. */
function wa_event(PDO $pdo, string $key, string $text): void
{
    try { $pdo->prepare("INSERT INTO wa_messages (wamid, phone, number_id, dir, mtype, body, status, who, ts) VALUES (?, ?, 0, 'sys', 'event', ?, 'sent', 'system', ?)")->execute(['sys.' . uniqid('', true), $key, mb_substr($text, 0, 300), date('Y-m-d H:i:s')]); } catch (PDOException $e) { }
}
/** 🔔 In-app notices for a salesperson (e.g. "Rahul took over Priya's chat"): one row per event, shown to that person only, until they close it. */
function wa_notice_table(PDO $pdo): bool
{
    static $ok = null; if ($ok !== null) return $ok;
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS wa_notices (id INT AUTO_INCREMENT PRIMARY KEY, to_emp INT NOT NULL, by_emp INT NOT NULL DEFAULT 0, phone VARCHAR(12) NOT NULL DEFAULT '', cname VARCHAR(120) NOT NULL DEFAULT '', kind VARCHAR(12) NOT NULL DEFAULT '', at DATETIME NOT NULL, seen TINYINT NOT NULL DEFAULT 0, KEY k_to (to_emp, seen, at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); return $ok = true; }
    catch (Throwable $e) { return $ok = false; }
}
function wa_notice_add(PDO $pdo, int $to, int $by, string $phone, string $cname, string $kind): void
{
    if (!wa_notice_table($pdo)) return;
    try { $pdo->prepare("INSERT INTO wa_notices (to_emp, by_emp, phone, cname, kind, at, seen) VALUES (?, ?, ?, ?, ?, ?, 0)")->execute([$to, $by, $phone, mb_substr($cname, 0, 120), $kind, date('Y-m-d H:i:s')]); } catch (Throwable $e) { }
}
/** 🏪 OPEN MARKET track record (owner, 21 Nov): who was offered a chat, who took it and after how long, who dropped it. kind: offered | taken | dropped | released. */
/** 🟠 owner, 1 Dec 2026: "a query that is in OPEN (its holder did not answer, a hot customer waits, the bot handed it back) may be picked up by a salesperson even in Auto assign mode".
 *  true = the chat was put in OPEN in the last 24 hours (wa_mkt 'offered' for nobody, or the orange / red open-market mark) and nobody has taken it since. */
function wa_is_open_chat(PDO $pdo, string $phone): bool
{
    try {
        $q = $pdo->prepare("SELECT MAX(at) FROM wa_mkt WHERE phone = ? AND kind = 'offered' AND at >= ?"); $q->execute([$phone, date('Y-m-d H:i:s', time() - 86400)]); $off = (string)$q->fetchColumn();
        if ($off === '') { $t = $pdo->prepare("SELECT 1 FROM wa_ctags WHERE phone = ? AND tag IN ('orange', 'red') LIMIT 1"); $t->execute([$phone]); return (bool)$t->fetchColumn(); }
        $k = $pdo->prepare("SELECT 1 FROM wa_mkt WHERE phone = ? AND kind = 'taken' AND at > ? LIMIT 1"); $k->execute([$phone, $off]); return !$k->fetchColumn();
    } catch (Throwable $e) { return false; }
}
function wa_mkt_note(PDO $pdo, string $phone, int $emp, string $kind, int $waitS = -1, string $note = ''): void
{
    static $ok = null; if ($ok === null) { $ok = true; try { $pdo->exec("CREATE TABLE IF NOT EXISTS wa_mkt (id INT AUTO_INCREMENT PRIMARY KEY, phone VARCHAR(12) NOT NULL, emp_id INT NOT NULL DEFAULT 0, kind VARCHAR(10) NOT NULL, at DATETIME NOT NULL, wait_s INT NOT NULL DEFAULT -1, note VARCHAR(80) NOT NULL DEFAULT '', KEY k_emp (emp_id, at), KEY k_ph (phone, id), KEY k_kind (kind, at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Throwable $e) { $ok = false; } }
    if (!$ok) return; if ($kind === 'taken' && $emp > 0) { try { $dq = $pdo->prepare("SELECT 1 FROM wa_mkt WHERE phone = ? AND emp_id = ? AND kind = 'taken' AND at >= ? LIMIT 1"); $dq->execute([$phone, $emp, date('Y-m-d 00:00:00')]); if ($dq->fetchColumn()) return; } catch (Throwable $e) { } }   // the same chat taken again by the same person today is one query
    try { $pdo->prepare("INSERT INTO wa_mkt (phone, emp_id, kind, at, wait_s, note) VALUES (?, ?, ?, ?, ?, ?)")->execute([$phone, $emp, $kind, date('Y-m-d H:i:s'), $waitS, mb_substr($note, 0, 80)]); } catch (Throwable $e) { }
}
/** 🤖 wa_simple.php (the bot's sales lane) loaded now if it is not yet: the wq.* actions answer while wq.php is being included, BEFORE wa_more.php reached wa_simple.php,
 *  so every "is this a chat the bot keeps?" check was skipped there (live 29 Nov 19:05: 17 lane chats were taken from Requests in 5 minutes). The wa.simple_* page actions load it
 *  at their own place (its router answers them). true = the lane functions are there. */
function wa_simple_ensure(): bool
{
    if (function_exists('wsimp_is_reserved')) return true;
    $a = (string)($GLOBALS['action'] ?? ($_GET['action'] ?? '')); if (strpos($a, 'wa.simple_') === 0 || !is_file(__DIR__ . '/wa_simple.php')) return false;
    try { require_once __DIR__ . '/wa_simple.php'; } catch (Throwable $e) { error_log('wa_simple_ensure: ' . $e->getMessage()); return false; }
    return function_exists('wsimp_is_reserved');
}
function wa_assign_to(PDO $pdo, string $key, int $emp, int $by, string $how): void
{
    $c = wa_contact($pdo, $key); if (!$c) return; $now = date('Y-m-d H:i:s');
    if ($emp > 0 && (int)$c['assigned_emp'] <= 0 && wa_simple_ensure() && wsimp_is_reserved($pdo, $key)) return;   // 🤖 a chat the bot keeps (sales lane, wa_simple.php) is never given by anyone (owner, 29 Nov: "nobody interferes"); the bot frees it itself the moment a person is needed (handoff, 3 min waiting, 60 min quiet) — switch the lane off on the Simple orders page to stop
    if ($emp > 0 && $how === 'auto' && (int)$c['assigned_emp'] <= 0 && function_exists('wsimp_held') && wsimp_held($pdo, $key)) return;   // 🟠 the owner's open day (30 Nov): a salesperson may take a lane chat himself, but nothing gives it automatically
    if ($how === 'auto' && $by === 0 && (int)$c['assigned_emp'] > 0 && $emp !== (int)$c['assigned_emp'] && function_exists('wag_meta_get')) { $__mk = wag_meta_get($pdo, 'mklink:' . $key, ''); if ($__mk !== '' && strtotime($__mk) > time() - 3600) return; }   // "Make mine": the holder pressed it after the address — the system never moves this chat for 1 hour (owner, 21 Nov)
    if ($how === 'auto' && $by === 0 && (int)$c['assigned_emp'] > 0 && $emp !== (int)$c['assigned_emp'] && function_exists('wag_order_settled') && wag_order_settled($pdo, $key)) return;   // the order is settled: the system never moves this chat away from its holder (owner, 21 Nov)
    if ($emp > 0 && $by === $emp && in_array($how, ['takeover', 'grab', 'request', 'take', 'rescue'], true)) { try { $pdo->exec("CREATE TABLE IF NOT EXISTS wq_meta (k VARCHAR(40) NOT NULL PRIMARY KEY, v TEXT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); $pdo->prepare("INSERT INTO wq_meta (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")->execute(['botoff:' . $key, $now]); } catch (Throwable $e) { } }   // 🤖 the salesperson took the chat (Take over / grab / pick): the bot stops answering it
    try {   // 🏪 open market: a person took the chat (how long it had waited in OPEN) / a person gave it back to OPEN
        if ($emp > 0 && $by === $emp && in_array($how, ['takeover', 'grab', 'request', 'take', 'rescue'], true)) { $w = -1; try { $q0 = $pdo->prepare("SELECT at FROM wa_mkt WHERE phone = ? AND kind = 'offered' ORDER BY id DESC LIMIT 1"); $q0->execute([$key]); $t0 = $q0->fetchColumn(); if ($t0) $w = max(0, time() - (int)strtotime((string)$t0)); } catch (Throwable $e) { } wa_mkt_note($pdo, $key, $emp, 'taken', $w, $how); }
        elseif ($emp <= 0 && (int)$c['assigned_emp'] > 0 && $by > 0) wa_mkt_note($pdo, $key, (int)$c['assigned_emp'], 'released', -1, 'by ' . $by);
    } catch (Throwable $e) { }
    $pdo->prepare("UPDATE wa_contacts SET assigned_emp = ?, assigned_at = ?, state = ?, status = 'open', closed_at = NULL WHERE phone = ?")->execute([$emp, $emp > 0 ? $now : null, $emp > 0 ? 'human' : 'unassigned', $key]);
    $pdo->prepare("INSERT INTO wa_assign_log (phone, from_emp, to_emp, by_emp, how, at) VALUES (?, ?, ?, ?, ?, ?)")->execute([$key, (int)$c['assigned_emp'], $emp, $by, $how, $now]);
    $nm = employee_names_by_id($pdo); $to = $emp > 0 ? ($nm[$emp] ?? 'someone') : ''; $from = (int)$c['assigned_emp'] > 0 ? ($nm[(int)$c['assigned_emp']] ?? 'someone') : ''; $who = $by > 0 ? ($nm[$by] ?? 'Admin') : ($how === 'auto' ? 'the system (automatic)' : 'Admin');
    if (function_exists('wag_q_moved')) wag_q_moved($pdo, $key, (int)$c['assigned_emp'], $emp);   // the query ledger follows the chat
    if (function_exists('wq_after_assign')) wq_after_assign($pdo, $key, (int)$c['assigned_emp'], $emp, $by, $how);   // WhatsApp Sales: clears Attention needed
    if (function_exists('wa_callnow_open')) wa_callnow_open($pdo, $key, $emp, $by);   // the "call this customer now" alert
    // 🔔 someone took this chat from its holder (take over / grab): the holder sees a small notice at the top of THEIR WhatsApp (only theirs)
    // 📲 owner (23 Nov): EVERY time a chat leaves its holder he gets a phone notification — also when a third person / the admin gave it to somebody else, or the system put it back in Open (until now only take over / grab told him). Not when he moved it himself.
    try { $old = (int)$c['assigned_emp']; if ($old > 0 && $old !== $emp && $by !== $old && !($emp > 0 && $by === $emp && in_array($how, ['takeover', 'grab'], true)) && function_exists('ct_push')) {
        $cu = trim((string)($c['name'] ?? '')) !== '' ? (string)$c['name'] : '+91 ' . $key;
        if ($emp > 0) ct_push($pdo, [$old], 'Chat moved', $cu . '\'s chat is now with ' . ($nm[$emp] ?? 'a colleague') . ($by > 0 && $by !== $emp ? ' (given by ' . ($nm[$by] ?? 'Admin') . ')' : '') . '.', '/my_chats.html', 'wa-lost-' . $key);
        else ct_push($pdo, [$old], 'Chat went back to Open', $cu . '\'s chat is no longer yours' . ($how === 'auto' ? ' — it was not answered in time, anybody can take it now.' : '.'), '/my_chats.html', 'wa-lost-' . $key);
    } } catch (Throwable $e) { }
    if ($emp > 0 && (int)$c['assigned_emp'] > 0 && (int)$c['assigned_emp'] !== $emp && $by === $emp && in_array($how, ['takeover', 'grab'], true)) { wa_notice_add($pdo, (int)$c['assigned_emp'], $emp, $key, (string)($c['name'] ?? ''), $how);
        if (function_exists('ct_push')) { try { ct_push($pdo, [(int)$c['assigned_emp']], 'Chat taken over', ($nm[$emp] ?? 'A colleague') . ' took over ' . (trim((string)($c['name'] ?? '')) !== '' ? $c['name'] : '+91 ' . $key) . '\'s chat. You can no longer reply to it.', '/my_chats.html', 'wa-lost-' . $key); } catch (Throwable $e) { } } }   // 📲 and a phone notification to the person who lost it (works even when the app is closed)
    wa_event($pdo, $key, $emp <= 0 ? 'Taken off ' . ($from ?: 'the team') . ' by ' . $who : ($how === 'transfer' ? $from . ' transferred this chat to ' . $to : ($from !== '' ? 'Moved from ' . $from . ' to ' . $to . ' by ' . $who : 'Given to ' . $to . ' by ' . $who)));
    if ($emp > 0 && $emp !== $by && function_exists('ct_push')) { try { ct_push($pdo, [$emp], 'New WhatsApp chat', trim(($c['name'] !== '' ? $c['name'] : '+91 ' . $key) . ' was given to you.'), '/my_chats.html?phone=' . $key, 'wa-' . $key); } catch (Throwable $e) { } }
}
/** Claude reads the last messages and writes a tag + a 1–2 line summary. Skipped when nothing new came in since the last time (unless $force). */
function wa_tag_contact(PDO $pdo, array $c, bool $force): array
{
    $last = $c['last_in_at'] ? strtotime((string)$c['last_in_at']) : 0;
    if (!$force && $c['tag'] !== '' && $c['tagged_at'] && strtotime((string)$c['tagged_at']) >= $last) return [true, ['tag' => $c['tag'], 'summary' => $c['summary'], 'fresh' => false]];
    if (!function_exists('convo_ai')) return [false, 'The AI is not available.'];
    $st = $pdo->prepare("SELECT dir, body, ts FROM wa_messages WHERE phone = ? ORDER BY id DESC LIMIT 30"); $st->execute([$c['phone']]); $rows = array_reverse($st->fetchAll());
    if (!$rows) return [false, 'No messages yet.'];
    $txt = ''; foreach ($rows as $r) $txt .= ($r['dir'] === 'in' ? 'CUSTOMER' : 'SHOP') . ': ' . mb_substr((string)$r['body'], 0, 400) . "\n";
    if ($c['ref_text'] !== '') $txt = "(The customer came from a Meta ad: " . $c['ref_text'] . ")\n" . $txt;
    $sys = "You read a WhatsApp chat between a customer and a perfume shop (perfumes, attars, shower gel, wax). The customer may write in English, Hindi, Gujarati or a mix. Give: tag = the ONE best label of price (asking price/discount), buy (ready to order or choosing a product), order_status (asks about delivery or an existing order), complaint (unhappy, return, refund, damaged), other. summary = at most 2 short plain-English sentences: what the customer wants and where the chat stands. Use only what is in the chat.";
    $schema = ['type' => 'OBJECT', 'properties' => ['tag' => ['type' => 'STRING', 'enum' => array_keys(WA_TAGS)], 'summary' => ['type' => 'STRING']], 'required' => ['tag', 'summary']];
    try { [$ok, $v, $why] = convo_ai($sys, [['text' => "The chat:\n" . $txt]], $schema, false, 1200, 'claude'); } catch (Throwable $e) { return [false, 'The AI could not read this chat.']; }
    if (!$ok || !is_array($v)) return [false, (string)($why ?: 'The AI could not read this chat.')];
    $tag = isset(WA_TAGS[(string)($v['tag'] ?? '')]) ? (string)$v['tag'] : 'other'; $sum = mb_substr(trim((string)($v['summary'] ?? '')), 0, 600);
    if ($tag === 'complaint' && (int)($c['cx_id'] ?? 0) === 0) { $tag = 'other'; $sum = trim('Possible complaint — read it. ' . $sum); }   // the AI never marks a chat as a complaint by itself: a complaint chat leaves the sales queues; only a sales person raises a complaint
    $pdo->prepare("UPDATE wa_contacts SET tag = ?, summary = ?, tagged_at = ? WHERE phone = ?")->execute([$tag, $sum, date('Y-m-d H:i:s'), $c['phone']]);
    return [true, ['tag' => $tag, 'summary' => $sum, 'fresh' => true]];
}
/** The soft colour of a chat row, from live data. hot (ready to buy) · late (customer waiting longer than the alert) · active (talking now)
 *  · slow (we answered, the customer went quiet 3 h+) · cx (complaint) · biz (an auto-reply from another business). '' = nothing to show. */
function wa_heat(array $r, array $flags = [], int $lateMin = 5): string
{
    $now = time(); $in = !empty($r['last_in_at']) ? strtotime((string)$r['last_in_at']) : 0; $o = !empty($r['last_out_at']) ? strtotime((string)$r['last_out_at']) : 0;
    if (!empty($flags['biz'])) return 'biz';
    if ((int)($r['cx_id'] ?? 0) > 0 || (string)($r['tag'] ?? '') === 'complaint' || !empty($flags['cx'])) return 'cx';
    if ((int)($r['hot'] ?? 0) === 1 || (string)($r['tag'] ?? '') === 'buy' || !empty($flags['hot'])) return 'hot';
    if (!empty($flags['orange'])) return 'orange';   // 🟠 interested (the bot saw a price / offer question): everyone sees it and picks it up
    $waiting = $in > $o && (int)($r['optout'] ?? 0) === 0 && $in > $now - 86400;
    if ($waiting && $now - $in >= $lateMin * 60) return 'late';
    if ($waiting || ($in && $now - $in < 3 * 3600)) return 'active';
    if ($o > $in && $now - $o >= 3 * 3600 && $in > $now - 7 * 86400) return 'slow';
    return '';
}
/** Which of these chats are a business auto-reply / a complaint, from the customer tags (one query for the whole list). */
function wa_heat_flags(PDO $pdo, array $phones): array
{
    $out = []; $phones = array_values(array_unique(array_filter(array_map('strval', $phones)))); if (!$phones) return $out;
    try {
        $st = $pdo->prepare("SELECT phone, tag FROM wa_ctags WHERE tag IN ('business_autoreply', 'complaint', 'hot', 'orange') AND phone IN (" . implode(',', array_fill(0, count($phones), '?')) . ")"); $st->execute($phones);
        foreach ($st->fetchAll() as $t) $out[(string)$t['phone']][$t['tag'] === 'business_autoreply' ? 'biz' : ($t['tag'] === 'complaint' ? 'cx' : ($t['tag'] === 'orange' ? 'orange' : 'hot'))] = true;
    } catch (Throwable $e) { }
    return $out;
}
/* ───────────── 🚨 NOT REPLIED: the customer wrote last and nobody ANSWERED (any age, also past the 24-hour window) ─────────────
 * Answered = after the customer's last message a salesperson wrote, OR the AI / bot / a flow replied, OR an automatic order update went out AND the customer had asked about the order
 * ("where is my tracking ID?" → "Shipped, tracking 7802…" is an answer; "my bottle is broken" → "Delivered" is not). A campaign, a follow-up reminder and a recovery message never count. */
function wa_unans_ask_re(): string { return 'track|awb|courier|parcel|order|deliver|dispatch|shipp|shipment|status|kab |kab\\?|kaha|kahan|kidhar|kyare|kya re|pahunch|pohch|pohoch|nahi mila|nathi mal|ट्रैक|ऑर्डर|आर्डर|पार्सल|कूरियर|कब|कहाँ|कहां|ઓર્ડર|પાર્સલ|કુરિયર|ક્યારે|ક્યાં'; }
/** [SQL condition on wa_contacts c, its parameters] for customers written between $from and $to and still not answered */
function wa_unans_cond(string $from, string $to): array
{
    $c = "(c.last_in_at IS NOT NULL AND c.optout = 0 AND c.last_in_at >= ? AND c.last_in_at < ? AND ((c.last_out_at IS NULL OR c.last_out_at < c.last_in_at) OR NOT EXISTS (SELECT 1 FROM wa_messages um WHERE um.phone = c.phone AND um.dir = 'out' AND um.ts >= c.last_in_at"
       . " AND (um.who NOT IN ('campaign', 'followup', 'recover', 'test', 'order') OR (um.who = 'order' AND COALESCE((SELECT lm.body FROM wa_messages lm WHERE lm.phone = c.phone AND lm.dir = 'in' ORDER BY lm.id DESC LIMIT 1), '') REGEXP ?)))))";
    return [$c, [$from, $to, wa_unans_ask_re()]];
}
/** 🟣 a complaint chat: it has a complaint ticket, the complaint tag, or the complaint customer-tag */
function wa_unans_cx_sql(): string { return "(COALESCE(c.cx_id, 0) > 0 OR COALESCE(c.tag, '') = 'complaint' OR EXISTS (SELECT 1 FROM wa_ctags uct WHERE uct.phone = c.phone AND uct.tag = 'complaint'))"; }
/** the days a button means: today · yest · 7 · 15 · 20 · 30 · 60 (days back from now) · or two dates. Returns [from, to] */
/** 🟣 a complaint nobody is handling: the chat is a complaint, and no OPEN ticket of this number has an owner (no ticket at all counts too) */
function wa_unans_cxfree_sql(): string { return "(" . wa_unans_cx_sql() . " AND NOT EXISTS (SELECT 1 FROM cx_cases ucx WHERE ucx.phone = c.phone AND ucx.status IN ('open','reopened') AND ucx.owner_emp > 0))"; }
/** the open tickets of these numbers: phone => ['id','code','owner','owner_emp','days','more'] (the newest ticket; 'more' = how many other open ones) */
function wa_unans_tickets(PDO $pdo, array $phones, array $names): array
{
    $phones = array_values(array_unique(array_filter(array_map('strval', $phones)))); $out = [];
    foreach (array_chunk($phones, 400) as $ch) {
        try {
            $q = $pdo->prepare("SELECT id, phone, owner_emp, raised_at FROM cx_cases WHERE status IN ('open','reopened') AND phone IN (" . implode(',', array_fill(0, count($ch), '?')) . ") ORDER BY id DESC"); $q->execute($ch);
            foreach ($q->fetchAll() as $t) {
                $ph = (string)$t['phone']; if (isset($out[$ph])) { $out[$ph]['more']++; continue; }
                $oe = (int)$t['owner_emp']; $ts = strtotime((string)$t['raised_at']);
                $out[$ph] = ['id' => (int)$t['id'], 'code' => 'C-' . str_pad((string)(int)$t['id'], 4, '0', STR_PAD_LEFT), 'owner_emp' => $oe, 'owner' => $oe > 0 ? (string)($names[$oe] ?? ('#' . $oe)) : '', 'days' => $ts ? (int)floor((time() - $ts) / 86400) : 0, 'more' => 0];
            }
        } catch (Throwable $e) { return $out; }
    }
    return $out;
}
function wa_unans_range(string $d, string $f = '', string $t = ''): array
{
    $now = time(); $to = date('Y-m-d H:i:s', $now + 60);
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $f) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $t)) { if ($f > $t) { $x = $f; $f = $t; $t = $x; } return [max($f, date('Y-m-d', $now - 90 * 86400)) . ' 00:00:00', date('Y-m-d 00:00:00', strtotime($t) + 86400)]; }
    if ($d === 'today') return [date('Y-m-d 00:00:00', $now), $to];
    if ($d === 'yest') return [date('Y-m-d 00:00:00', $now - 86400), date('Y-m-d 00:00:00', $now)];
    $n = in_array((int)$d, [7, 15, 20, 30, 60], true) ? (int)$d : 7;
    return [date('Y-m-d 00:00:00', $now - ($n - 1) * 86400), $to];
}
/** every not-replied customer of the last 60 days as [last_in_at, assigned_emp] — one read, shared for 60 s; the page counts every button from it. $emp > 0 = only that person's chats. */
function wa_unans_rows(PDO $pdo, int $emp = 0): array
{
    $run = function () use ($pdo, $emp) {
        [$cond, $par] = wa_unans_cond(date('Y-m-d 00:00:00', time() - 59 * 86400), date('Y-m-d H:i:s', time() + 60));
        $sql = "SELECT /*+ MAX_EXECUTION_TIME(20000) */ c.last_in_at t, c.assigned_emp e, IF(" . wa_unans_cx_sql() . ", 1, 0) x, IF(" . wa_unans_cxfree_sql() . ", 1, 0) xf FROM wa_contacts c WHERE " . $cond . ($emp > 0 ? " AND c.assigned_emp = " . (int)$emp : "");
        try { $q = $pdo->prepare($sql); $q->execute($par); return $q->fetchAll(PDO::FETCH_NUM); } catch (Throwable $e) { error_log('wa_unans_rows: ' . $e->getMessage()); return []; }
    };
    return function_exists('hrms_memo') ? hrms_memo('wa_unans_rows3:' . $emp, 60, $run) : $run();
}

function wa_contact_row(array $r, array $names): array
{
    $in = $r['last_in_at'] ? strtotime((string)$r['last_in_at']) : 0; $o = $r['last_out_at'] ? strtotime((string)$r['last_out_at']) : 0;
    return ['phone' => $r['phone'], 'name' => $r['name'], 'assigned_emp' => (int)$r['assigned_emp'], 'assigned_name' => $names[(int)$r['assigned_emp']] ?? '', 'state' => $r['state'], 'status' => $r['status'], 'optout' => (int)$r['optout'] === 1,
        'source' => $r['source'], 'ref_text' => $r['ref_text'], 'unread' => (int)($r['unread'] ?? 0), 'tag' => $r['tag'], 'tag_label' => WA_TAGS[$r['tag']] ?? '', 'summary' => $r['summary'],
        'hot' => (int)($r['hot'] ?? 0), 'hot_age' => !empty($r['hot_at']) ? max(0, time() - (int)strtotime((string)$r['hot_at'])) : 0, 'remind_at' => $r['remind_at'] ?? null, 'pay_at' => $r['pay_at'] ?? null,
        'is_cx' => (int)($r['cx_id'] ?? 0) > 0 || (string)($r['tag'] ?? '') === 'complaint', 'last_at' => $r['last_in_at'] ?: $r['last_out_at'], 'waiting' => $in > 0 && $in > $o && (int)$r['optout'] === 0, 'window_open' => $in > time() - 86400, 'window_left_min' => $in > time() - 86400 ? (int)floor(($in + 86400 - time()) / 60) : 0];
}

// ------------------------------------------------------------------------------------------------------------------------ router
$__wa = (string)($action ?? ($_GET['action'] ?? ''));
if (preg_match('/^(wa|fu|learn|wq|wch|wl|wmo|wso|team)\./', $__wa)) {
    $isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    require_once __DIR__ . '/wa_tpl.php';   // pre-made messages (templates): defines its helpers and answers the wa.tpl_* actions
    require_once __DIR__ . '/wa_console.php';   // the WhatsApp console: wa.overview (counters + number health) and wa.send_media (photo / video / document from a chat)
    require_once __DIR__ . '/wa_more.php';   // numbers & profile, contacts, team & routing, media library, follow-ups, campaigns, reports (wa_media.php + wa_camp.php come with it)

    // ---- Meta calls this one without a login
    if ($__wa === 'wa.webhook') {
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && wa_overloaded()) { header('Retry-After: 60'); wa_raw('busy', 503); }   // server overloaded: Meta keeps the receipt and sends it again later
        if (!wa_tables($pdo)) wa_raw('storage not ready', 500);
        if (!$isPost) {   // "verify" handshake
            $vt = wa_cfg_val('WA_VERIFY_TOKEN');
            if (($_GET['hub_mode'] ?? $_GET['hub.mode'] ?? '') === 'subscribe' && $vt !== '' && hash_equals($vt, (string)($_GET['hub_verify_token'] ?? $_GET['hub.verify_token'] ?? ''))) {
                wa_log($pdo, 'verify', true, 'Meta verified the webhook.'); wa_raw((string)($_GET['hub_challenge'] ?? $_GET['hub.challenge'] ?? ''));
            }
            wa_log($pdo, 'verify', false, 'Verify failed — the verify token does not match WA_VERIFY_TOKEN.'); wa_raw('forbidden', 403);
        }
        if (!defined('WA_IN_WEBHOOK')) define('WA_IN_WEBHOOK', true);   // heavy AI work waits for the next tick, never inside Meta's request
        $raw = wa_body();
        if (!wa_sig_ok($raw)) { wa_log($pdo, 'webhook', false, 'Rejected: the signature does not match WA_APP_SECRET.'); wa_raw('bad signature', 403); }
        $j = json_decode($raw, true); $n = 0; $st = 0; $__keys = [];
        if (!headers_sent() && (function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request'))) { @set_time_limit(120); wa_reply_early(['ok' => true]); $GLOBALS['__wa_early'] = 1; }   // ⚡ answer Meta at once and do the work after: a slow server no longer makes Meta time out and send the same receipts again (the 499 flood)
        try {
            foreach ((array)($j['entry'] ?? []) as $en) foreach ((array)($en['changes'] ?? []) as $ch) {
                $v = (array)($ch['value'] ?? []); $md = (array)($v['metadata'] ?? []);
                if (($ch['field'] ?? '') === 'message_template_status_update') { if (wa_tpl_tables($pdo)) wa_tpl_status_event($pdo, $v); continue; }   // Meta approved / rejected a pre-made message
                if (($ch['field'] ?? '') === 'template_category_update') { if (wa_tpl_tables($pdo)) wa_tpl_category_event($pdo, $v); continue; }   // Meta changed the category of a pre-made message (Utility → Marketing: the mix stops using it as Utility)
                if (($ch['field'] ?? '') === 'message_template_quality_update') { if (wa_tpl_tables($pdo)) wa_tpl_quality_event($pdo, $v); continue; }   // the quality rating of a pre-made message changed
                $nid = wa_number_id($pdo, (string)($md['phone_number_id'] ?? ''), (string)($md['display_phone_number'] ?? ''));
                $__swNum = false; try { if (is_file(__DIR__ . '/store_wa.php')) { require_once __DIR__ . '/store_wa.php'; $__swNum = sw_is_number($pdo, $nid); } } catch (Throwable $e) { $__swNum = false; }   // 🏪 the STORE's own number: its chats belong to the Store team only and never go through the sales pipeline (no bot, no assignment)
                if ($__swNum && in_array((string)($ch['field'] ?? ''), ['smb_message_echoes', 'history'], true)) continue;
                // 📱 the WhatsApp Business APP on the phone (coexistence): messages a salesperson types in the app (echoes) and the chat history Meta shares — kept like any other message
                if (($ch['field'] ?? '') === 'smb_message_echoes') { foreach ((array)($v['message_echoes'] ?? []) as $m) { $k = wa_store_phone_msg($pdo, (array)$m, wa_key($m['to'] ?? ''), $nid, 'out', false); if ($k !== '') { $n++; } } continue; }
                if (($ch['field'] ?? '') === 'history') { foreach ((array)($v['history'] ?? []) as $hh) foreach ((array)($hh['threads'] ?? []) as $th) { $ck = wa_key($th['id'] ?? ''); if ($ck === '') continue;
                    foreach ((array)($th['messages'] ?? []) as $m) { $out = wa_key($m['from'] ?? '') !== $ck; if (wa_store_phone_msg($pdo, (array)$m, $ck, $nid, $out ? 'out' : 'in', true) !== '') $n++; } } continue; }
                $names = []; foreach ((array)($v['contacts'] ?? []) as $ct) $names[wa_key($ct['wa_id'] ?? '')] = (string)($ct['profile']['name'] ?? '');
                foreach ((array)($v['messages'] ?? []) as $m) { if ($__swNum) { try { sw_in($pdo, (array)$m, $names[wa_key($m['from'] ?? '')] ?? '', $nid); } catch (Throwable $e) { error_log('sw_in: ' . $e->getMessage()); } continue; } $k = wa_store_in($pdo, (array)$m, $names[wa_key($m['from'] ?? '')] ?? '', $nid); if ($k !== '') { $n++; $__keys[$k] = true; } }
                if ($__swNum) { foreach ((array)($v['statuses'] ?? []) as $s) { try { $st += sw_status($pdo, (array)$s); } catch (Throwable $e) { error_log('sw_status: ' . $e->getMessage()); } } continue; }   // the Store's receipts stay in the Store's own table
                $__pend = []; foreach ((array)($v['statuses'] ?? []) as $s) { if ((string)(((array)$s)['status'] ?? '') === 'failed') $st += wa_webhook_status($pdo, (array)$s); else $__pend[] = (array)$s; }   // a FAILED receipt is handled at once, as before
                if ($__pend) $st += wa_status_intake($pdo, $__pend);   // sent / delivered / read receipts: queued and applied as one block (every 7 s when busy, at once when quiet)
            }
            if ($n && function_exists('wa_tick')) { try { wa_more_tables($pdo); wa_tick($pdo); } catch (Throwable $e) { } }   // assignment + call-now alerts react right away
            if ($n && !empty($GLOBALS['__wa_early']) && function_exists('waa_catchup')) waa_catchup($pdo);   // 🏪 Auto assign catch-up (Meta already has its answer): what the instant give could not place (a burst waits 5 s for the lock and gives up) goes within seconds, not at the next minute job (owner, 4 Dec: "auto transfer was slow") · one pass every 8 s at most for the whole server
            if ($n || $st) wa_log($pdo, 'webhook', true, $n . ' message' . ($n === 1 ? '' : 's') . ', ' . $st . ' status update' . ($st === 1 ? '' : 's'));
        } catch (Throwable $e) { wa_log($pdo, 'webhook', false, 'Error: ' . $e->getMessage()); }
        try { require_once __DIR__ . '/wa_ctwa.php'; $__cf = wa_ctwa_forward($raw, (string)($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '')); if ($__cf !== '' && $__cf !== 'ok') wa_log($pdo, 'ctwa', false, 'Ad-click copy to the CTWA service failed: ' . $__cf); } catch (Throwable $e) { }   // 📣 a customer who came from a click-to-WhatsApp ad: a copy goes to the ad tracking service (after the HRMS kept the message)
        if ($__keys && function_exists('wag_prebuild')) {   // write the reply for each waiting customer NOW, after Meta has its 200 — it is ready before the salesperson even opens the chat
            $__k = array_slice(array_keys($__keys), 0, 5);
            register_shutdown_function(function () use ($pdo, $__k) {
                if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request(); elseif (function_exists('litespeed_finish_request')) @litespeed_finish_request();
                @ignore_user_abort(true); @set_time_limit(60);
                try { foreach ($__k as $key) wag_prebuild($pdo, (string)$key); } catch (Throwable $e) { }
            });
        }
        if (!empty($GLOBALS['__wa_early'])) exit;   // already answered
        wa_raw('ok');   // always 200 once the signature is right, so Meta does not retry forever
    }

    if ($__wa === 'wa.mfile') {   // ⚡ a customer photo / video / document by a SIGNED link (made by wa.media_link for a logged-in person who may see that chat, valid 3 hours):
        // the browser can stream it with byte ranges, so a video starts in a second instead of downloading first. The login token never goes into a link.
        $id = preg_replace('/[^0-9]/', '', (string)($_GET['id'] ?? '')); $e = (int)($_GET['e'] ?? 0); $sg = (string)($_GET['s'] ?? '');
        if ($id === '' || $e < time() || !hash_equals(wa_mfile_sig($pdo, $id, $e), $sg)) { http_response_code(403); header('Content-Type: text/plain'); echo 'This link has expired — open the chat again.'; exit; }
        @set_time_limit(300); [$path, $mime, $err] = wa_mcache_get($pdo, $id); if ($path === '') { http_response_code(502); header('Content-Type: text/plain'); echo $err; exit; }
        wa_mcache_send($path, $mime); exit;
    }
    $auth = require_auth();
    if (!wa_tables($pdo)) json_response(['error' => 'WhatsApp storage is not available — check database permissions.'], 500);
    switch ($__wa) {
        case 'wa.media_link': {   // a signed link to one customer file (see wa.mfile) — the same check as wa.media: any chat that has this file must be yours
            $id = preg_replace('/[^0-9]/', '', (string)($_GET['id'] ?? '')); if ($id === '') json_response(['error' => 'No media id.'], 422);
            $q = $pdo->prepare("SELECT DISTINCT phone FROM wa_messages WHERE media_id = ? LIMIT 50"); $q->execute([$id]); $phs = $q->fetchAll(PDO::FETCH_COLUMN); if (!$phs) json_response(['error' => 'Media not found.'], 404);
            $okc = false; foreach ($phs as $ph0) { $c = wa_contact($pdo, (string)$ph0); if ($c && wa_can_watch($pdo, $auth, $c) && !wa_req_locked($pdo, $auth, $c)) { $okc = true; break; } }   // 🔒 a Requests chat's photos open only after Take over
            if (!$okc && function_exists('cx_can_media')) $okc = cx_can_media($pdo, $auth, $phs);
            if (!$okc) foreach ($phs as $ph0) { $c0 = wa_contact($pdo, (string)$ph0); if ($c0 && wa_req_peek($pdo, $c0) !== '' && !wa_req_locked($pdo, $auth, $c0)) { $okc = true; break; } }
            if (!$okc) json_response(['error' => 'This chat is assigned to someone else.'], 403);
            $e = time() + 3 * 3600; json_response(['ok' => true, 'id' => $id, 'e' => $e, 's' => wa_mfile_sig($pdo, $id, $e), 'cached' => is_file(wa_mcache_dir() . '/' . $id . '.bin')]);   // the page builds the link with api.buildUrl('wa.mfile', {id, e, s})
        }
        case 'wa.status': {
            wa_guard_admin($pdo, $auth);
            $cfg = ['token' => wa_cfg_val('WA_TOKEN') !== '', 'phone_id' => wa_cfg_val('WA_PHONE_ID') !== '', 'waba_id' => wa_cfg_val('WA_WABA_ID') !== '', 'secret' => wa_cfg_val('WA_APP_SECRET') !== '', 'verify' => wa_cfg_val('WA_VERIFY_TOKEN') !== ''];
            $scheme = 'https';   // Meta only accepts https
            $out = ['config' => $cfg, 'webhook_url' => $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'fourpirates.space') . '/empmanagment/api.php?action=wa.webhook'];
            $lw = $pdo->query("SELECT MAX(at) FROM wa_log WHERE kind = 'webhook' AND ok = 1")->fetchColumn(); $out['last_webhook'] = $lw ?: null;
            $out['counts'] = ['contacts' => (int)$pdo->query("SELECT COUNT(*) FROM wa_contacts")->fetchColumn(), 'messages' => (int)$pdo->query("SELECT COUNT(*) FROM wa_messages WHERE dir != 'sys'")->fetchColumn(),
                'waiting' => (int)$pdo->query("SELECT COUNT(*) FROM wa_contacts WHERE last_in_at IS NOT NULL AND (last_out_at IS NULL OR last_out_at < last_in_at) AND optout = 0")->fetchColumn()];
            $out['log'] = $pdo->query("SELECT at, kind, ok, info FROM wa_log ORDER BY id DESC LIMIT 15")->fetchAll();
            wa_numbers_sync($pdo);
            $out['numbers'] = $pdo->query("SELECT id, phone_id, display, label, panel, waba_id, provider FROM wa_numbers ORDER BY id")->fetchAll();
            foreach ($out['numbers'] as &$nn) { $nn['id'] = (int)$nn['id']; $nn['pay_blocked'] = (string)setting_get($pdo, 'wa_payblock_' . (int)$nn['id'], '') !== ''; $nn['messages'] = (int)$pdo->query("SELECT COUNT(*) FROM wa_messages WHERE number_id = " . (int)$nn['id'])->fetchColumn(); } unset($nn);
            if (!empty($_GET['test'])) {
                foreach ($out['numbers'] as &$nn) $nn['check'] = wa_number_check($nn); unset($nn);
                $f = $out['numbers'][0] ?? null;   // the first number also fills the older single-number fields
                if ($f) { $ck = $f['check']; if ($ck['info']) $out['phone'] = $ck['info']; else $out['phone_error'] = $ck['error']; if ($ck['subscribed'] !== null) $out['subscribed'] = $ck['subscribed']; elseif ($ck['sub_error']) $out['subscribed_error'] = $ck['sub_error']; }
                else $out['phone_error'] = 'No number yet — add WA_PHONE_ID to config.php or add a number below.';
            }
            json_response($out);
        }
        case 'wa.subscribe': {
            wa_guard_admin($pdo, $auth); if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $nid = (int)(json_input()['id'] ?? 0); $nr = $nid > 0 ? wa_number_row($pdo, $nid) : null;
            $wb = $nr ? wa_waba_of($nr) : wa_cfg_val('WA_WABA_ID'); if ($wb === '') json_response(['error' => 'No WhatsApp Business Account ID — set WA_WABA_ID in config.php or fill it for this number.'], 422);
            [$c, $d] = wa_api('POST', '/' . $wb . '/subscribed_apps', []);
            if ($c < 200 || $c >= 300) { $e = wa_err($d); wa_log($pdo, 'subscribe', false, $e); if ($nr && ($wb === (string)$nr['phone_id'] || stripos($e, 'nonexisting field') !== false || stripos($e, 'does not exist') !== false)) $e = 'The WhatsApp Business Account ID saved for this number (' . $wb . ') is not an account. Fix the second box: it must be the account ID from Meta (Business settings → Messaging accounts), not the Phone number ID. (Meta said: ' . mb_substr($e, 0, 120) . ')'; json_response(['error' => $e], 502); }
            try { $__hc = json_decode((string)setting_get($pdo, 'wa_health', ''), true); if (is_array($__hc) && $nid > 0 && isset($__hc[$nid])) { unset($__hc[$nid]); setting_set($pdo, 'wa_health', json_encode($__hc, JSON_UNESCAPED_UNICODE)); } } catch (Throwable $e) { }   // the card must not keep showing the OLD red answer for up to 10 minutes after "Connect"
            wa_log($pdo, 'subscribe', true, 'This WhatsApp account is now connected to the webhook.'); json_response(['ok' => true, 'message' => 'Connected. Messages to this number now reach the HRMS.']);
        }
        case 'wa.register': {
            wa_guard_admin($pdo, $auth); if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $in = json_input(); $pin = trim((string)($in['pin'] ?? '')); if (!preg_match('/^\d{6}$/', $pin)) json_response(['error' => 'The PIN must be exactly 6 digits.'], 422);
            $nid = (int)($in['id'] ?? 0); $nr = $nid > 0 ? wa_number_row($pdo, $nid) : null; $pid = $nr ? (string)$nr['phone_id'] : wa_cfg_val('WA_PHONE_ID');
            if ($pid === '') json_response(['error' => 'WA_PHONE_ID is missing in config.php.'], 422);
            [$c, $d] = wa_api('POST', '/' . $pid . '/register', ['messaging_product' => 'whatsapp', 'pin' => $pin]);
            if ($c < 200 || $c >= 300) { $e = wa_err($d); wa_log($pdo, 'register', false, $e); json_response(['error' => $e], 502); }
            try { $__hc = json_decode((string)setting_get($pdo, 'wa_health', ''), true); if (is_array($__hc) && $nid > 0 && isset($__hc[$nid])) { unset($__hc[$nid]); setting_set($pdo, 'wa_health', json_encode($__hc, JSON_UNESCAPED_UNICODE)); } } catch (Throwable $e) { }
            wa_log($pdo, 'register', true, 'Number registered on the Cloud API.'); json_response(['ok' => true, 'message' => 'Number registered. Press “Check now” to see its status.']);
        }
        case 'wa.number_save': {
            wa_guard_admin($pdo, $auth); if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $in = json_input(); $id = (int)($in['id'] ?? 0); $label = trim(mb_substr((string)($in['label'] ?? ''), 0, 60)); $panel = trim(mb_substr((string)($in['panel'] ?? ''), 0, 20));
            $pid = preg_replace('/\D+/', '', (string)($in['phone_id'] ?? '')); $wb = preg_replace('/\D+/', '', (string)($in['waba_id'] ?? ''));
            if ($id > 0) {
                $cur = wa_number_row($pdo, $id); if (!$cur) json_response(['error' => 'Number not found.'], 404);
                if ($wb !== '' && $wb === (string)$cur['phone_id']) json_response(['error' => 'The WhatsApp Business Account ID cannot be the same as the Phone number ID. Use the account ID from Meta (Business settings → Messaging accounts → the long ID under the account name).'], 422);
                if ($wb === '') $wb = wa_find_waba($pdo, (string)$cur['phone_id']);
                $pdo->prepare("UPDATE wa_numbers SET label = ?, panel = ?, waba_id = ? WHERE id = ?")->execute([$label, $panel, $wb, $id]);   // the Phone number ID of a saved number never changes
            } else {
                if (strlen($pid) < 8 || strlen($pid) > 20) json_response(['error' => 'Paste the Phone number ID from Meta (digits only, about 15 long) — not the phone number itself.'], 422);
                if ($wb !== '' && $wb === $pid) json_response(['error' => 'The WhatsApp Business Account ID is the same as the Phone number ID — they are two different numbers. The account ID is the one shown under the account name in Meta (Business settings → Messaging accounts). Leave that box empty and the HRMS will try to find the account by itself.'], 422);
                if ($wb === '') $wb = wa_find_waba($pdo, $pid);   // not typed: find the account among the ones already known
                $q = $pdo->prepare("SELECT id FROM wa_numbers WHERE phone_id = ?"); $q->execute([$pid]); if ($q->fetch()) json_response(['error' => 'This number is already in the list.'], 422);
                if ($label === '') json_response(['error' => 'Give the number a name, e.g. “TM Perfume House One”.'], 422);
                $pdo->prepare("INSERT INTO wa_numbers (phone_id, label, panel, waba_id, created_at) VALUES (?, ?, ?, ?, ?)")->execute([$pid, $label, $panel, $wb, date('Y-m-d H:i:s')]); $id = (int)$pdo->lastInsertId(); try { $pdo->prepare("UPDATE wa_numbers SET camp_ok = 0, `hold` = 1 WHERE id = ?")->execute([$id]); } catch (Throwable $eL) { }   // owner 20 Nov 2026: a NEW number starts LOCKED (replies only) until the owner unlocks it
            }
            json_response(['ok' => true, 'id' => $id]);
        }
        case 'wa.number_del': {
            wa_guard_admin($pdo, $auth); if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $id = (int)(json_input()['id'] ?? 0); $n = $id > 0 ? wa_number_row($pdo, $id) : null; if (!$n) json_response(['error' => 'Number not found.'], 404);
            if ((int)$pdo->query("SELECT COUNT(*) FROM wa_messages WHERE number_id = " . $id)->fetchColumn() > 0) json_response(['error' => 'This number already has chats, so it cannot be removed. Rename it instead.'], 422);
            if ((string)$n['phone_id'] === wa_cfg_val('WA_PHONE_ID')) json_response(['error' => 'This is the main number from config.php — remove WA_PHONE_ID there first.'], 422);
            $pdo->prepare("DELETE FROM wa_numbers WHERE id = ?")->execute([$id]); json_response(['ok' => true]);
        }
        case 'wa.number_check': {
            wa_guard_admin($pdo, $auth); $n = wa_number_row($pdo, (int)($_GET['id'] ?? 0)); if (!$n) json_response(['error' => 'Number not found.'], 404);
            json_response(['check' => wa_number_check($n)]);
        }
        case 'wa.quick_list': {
            $rows = $pdo->query("SELECT id, title, body FROM wa_quick ORDER BY sort_order, id")->fetchAll();
            json_response(['items' => array_map(fn($r) => ['id' => (int)$r['id'], 'title' => $r['title'], 'body' => $r['body']], $rows)]);
        }
        case 'wa.quick_save': {
            wa_guard_admin($pdo, $auth); if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $in = json_input(); $id = (int)($in['id'] ?? 0); $t = trim(mb_substr((string)($in['title'] ?? ''), 0, 60)); $b = trim(mb_substr((string)($in['body'] ?? ''), 0, 1500));
            if ($t === '' || $b === '') json_response(['error' => 'Write both a title and a message.'], 422);
            if ($id > 0) $pdo->prepare("UPDATE wa_quick SET title = ?, body = ? WHERE id = ?")->execute([$t, $b, $id]);
            else { $pdo->prepare("INSERT INTO wa_quick (title, body, sort_order) VALUES (?, ?, ?)")->execute([$t, $b, (int)$pdo->query("SELECT COALESCE(MAX(sort_order), 0) + 1 FROM wa_quick")->fetchColumn()]); $id = (int)$pdo->lastInsertId(); }
            json_response(['ok' => true, 'id' => $id]);
        }
        case 'wa.quick_del': {
            wa_guard_admin($pdo, $auth); if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $pdo->prepare("DELETE FROM wa_quick WHERE id = ?")->execute([(int)(json_input()['id'] ?? 0)]); json_response(['ok' => true]);
        }
        case 'wa.quick_starter': {   // Admin: adds the starter quick replies (greetings + common questions) that are not there yet — never changes or removes yours
            wa_guard_admin($pdo, $auth); if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $set = [
                ['Hi / Hello', "Hi {name}! 🙏 Welcome to TM Perfume House. Which fragrance are you looking for?"],
                ['Good morning', "Good morning {name}! ☀️ Welcome to TM Perfume House. How can I help you today?"],
                ['Good afternoon', "Good afternoon {name}! Welcome to TM Perfume House. How can I help you today?"],
                ['Good evening', "Good evening {name}! 🌙 Welcome to TM Perfume House. How can I help you today?"],
                ['Namaste', "Namaste {name}! 🙏 Welcome to TM Perfume House. Which fragrance would you like to see?"],
                ['Price', "Hi {name}! Tell me the perfume and size you like and I'll share the exact price right away 🙏"],
                ['Discount', "Thank you {name}! Tell me what you would like to order and I'll check the best offer for you 🙏"],
                ['COD', "Hi {name}! Please share your pincode and I'll confirm if Cash on Delivery is available there."],
                ['Delivery', "Hi {name}! Please share your pincode and I'll tell you the delivery time for your area 🚚"],
                ['Original?', "All our perfumes are made with 30% oil, so they stay long on skin and clothes. Would you like to try one, {name}?"],
                ['Payment link', "Sure {name}! Sending you the payment link now 🙏 Please confirm the perfume, size and delivery address."],
                ['Photos', "Sending photos now 📸 Which fragrance would you like to see, {name}?"],
                ['Return / problem', "Sorry about that, {name}! Please send your order number and a photo, and I'll look into it right away."],
                ['Store address', "Our store: TMPerfumehouse Store, G8, Eco Commerz, Vesu Canal Rd, opposite Rajhans Zion, Vesu, Surat 395007. You are welcome to visit! 🙏"],
            ];
            $have = []; foreach ($pdo->query("SELECT title FROM wa_quick")->fetchAll() as $r) $have[mb_strtolower(trim((string)$r['title']))] = true;
            $n = 0; $so = (int)$pdo->query("SELECT COALESCE(MAX(sort_order), 0) FROM wa_quick")->fetchColumn();
            foreach ($set as [$t, $b]) { if (isset($have[mb_strtolower($t)])) continue; $pdo->prepare("INSERT INTO wa_quick (title, body, sort_order) VALUES (?, ?, ?)")->execute([$t, $b, ++$so]); $n++; }
            json_response(['ok' => true, 'added' => $n, 'total' => count($set)]);
        }
        case 'wa.hour_counts': {   // how many chats of a feed came in each hour of a business day (today by default, or ?date=Y-m-d) — for the ▾ hour picker
            $src = (string)($_GET['src'] ?? ''); $adm = wa_is_admin($pdo, $auth) && empty($_GET['mine']); $emp = (int)($auth['employee_id'] ?? 0);
            $hd = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['date'] ?? '')) ? (string)$_GET['date'] : biz_day_of($pdo, time()); $isToday = $hd === biz_day_of($pdo, time()); [$w0, $w1] = biz_window($pdo, $hd, $hd);
            $hx = $src === 'query' ? "IF(c.source = 'query' AND c.first_seen >= ?, c.first_seen, c.last_in_at)" : 'c.last_in_at';   // a query counts at the hour it CAME, the other feeds at the hour of the last customer message
            $w = []; $p = []; if ($src === 'query') { $w[] = "$hx >= ?"; $p[] = $w0; $p[] = $w0; $w[] = "$hx <= ?"; $p[] = $w0; $p[] = $w1; } else { $w[] = 'c.last_in_at >= ?'; $p[] = $w0; $w[] = 'c.last_in_at <= ?'; $p[] = $w1; }
            if (!$adm) { $w[] = 'c.assigned_emp = ?'; $p[] = $emp > 0 ? $emp : -1; }
            if ($src === 'query') $w[] = "c.source = 'query'"; elseif ($src === 'community' || $src === 'campaign') { $w[] = 'c.source = ?'; $p[] = $src; } elseif ($src === 'assigned') $w[] = 'c.assigned_emp > 0';
            $rows = []; try { $q = $pdo->prepare("SELECT HOUR($hx) AS h, COUNT(*) AS n FROM wa_contacts c WHERE " . implode(' AND ', $w) . " GROUP BY h"); $q->execute($src === 'query' ? array_merge([$w0], $p) : $p); foreach ($q->fetchAll() as $r) $rows[(int)$r['h']] = (int)$r['n']; } catch (Throwable $e) { }
            $sh = (int)date('G', strtotime($w0)); $nowH = (int)date('G'); $out = []; for ($i = $sh, $k = 0; $k < 24; $i = ($i + 1) % 24, $k++) { $out[] = ['h' => $i, 'n' => (int)($rows[$i] ?? 0)]; if ($isToday && $i === $nowH) break; }
            json_response(['ok' => true, 'date' => $hd, 'today' => biz_day_of($pdo, time()), 'rows' => $out]);
        }
        case 'wa.chats': {
            // one-time clean-up (16 Nov): chats that a pre-made message re-opened into Requests although the customer never replied go back to Closed (History). Only: open, nobody has it, our template was the last thing, the customer's last message is over 24 hours old.
            try { if (setting_get($pdo, 'wa_tplfix_16nov', '') === '') { setting_set($pdo, 'wa_tplfix_16nov', date('Y-m-d H:i:s')); $pdo->exec("UPDATE wa_contacts c SET c.status = 'closed', c.closed_at = NOW() WHERE c.status = 'open' AND c.assigned_emp = 0 AND c.optout = 0 AND c.last_in_at IS NOT NULL AND c.last_in_at < DATE_SUB(NOW(), INTERVAL 1 DAY) AND c.last_out_at > c.last_in_at AND c.last_out_at >= DATE_SUB(NOW(), INTERVAL 3 DAY) AND EXISTS (SELECT 1 FROM wa_messages m WHERE m.phone = c.phone AND m.dir = 'out' AND m.mtype = 'template' AND m.who = 'emp' AND m.ts = c.last_out_at)"); } } catch (Throwable $e) { }
            // one-time clean-up (18 Nov): chats nobody holds whose LAST message from the customer is just "Not now" are resolved (they were filling Requests). Same rule as the live one above.
            try { if (setting_get($pdo, 'wa_notnow_back_18nov', '') === '') { setting_set($pdo, 'wa_notnow_back_18nov', date('Y-m-d H:i:s'));
                $nq = $pdo->query("SELECT c.phone FROM wa_contacts c WHERE c.status = 'open' AND c.assigned_emp = 0 AND c.optout = 0 AND (c.cx_id IS NULL OR c.cx_id = 0) AND c.last_in_at >= '" . date('Y-m-d H:i:s', time() - 5 * 86400) . "' AND (SELECT m.body FROM wa_messages m WHERE m.phone = c.phone AND m.dir = 'in' ORDER BY m.id DESC LIMIT 1) REGEXP '^[[:space:]]*(not[[:space:]]*now)[[:space:][:punct:]]*$' LIMIT 3000");
                $nps = $nq->fetchAll(PDO::FETCH_COLUMN); foreach (array_chunk($nps, 400) as $ch) { $pdo->prepare("UPDATE wa_contacts SET status = 'closed', closed_at = NOW() WHERE assigned_emp = 0 AND phone IN (" . implode(',', array_fill(0, count($ch), '?')) . ")")->execute($ch); foreach ($ch as $ph) wa_event($pdo, (string)$ph, '🙅 “Not now” — resolved by itself (clean-up).'); }
            } } catch (Throwable $e) { error_log('notnow clean-up: ' . $e->getMessage()); }
            $scope = (string)($_GET['scope'] ?? 'mine'); $q = trim((string)($_GET['q'] ?? '')); $emp = (int)($auth['employee_id'] ?? 0); $adm = wa_is_admin($pdo, $auth) && empty($_GET['mine']);   // mine=1 → the My Chats page: even an admin sees only their own
            $w = []; $p = []; $srcQ = (string)($_GET['src'] ?? ''); $numFeed = $adm && preg_match('/^num:(\d+)$/', $srcQ, $numM) ? (int)$numM[1] : 0;
            $rescueFeed = $srcQ === 'rescue' && function_exists('wq_rescue_chat_phones') ? wq_rescue_chat_phones($pdo, $emp, $adm) : null;   // 🛟 the Rescue chip: interested customers nobody followed up
            if ($rescueFeed !== null) { if ($rescueFeed) { $w[] = 'c.phone IN (' . implode(',', array_fill(0, count($rescueFeed), '?')) . ')'; foreach ($rescueFeed as $rp) $p[] = $rp; } else $w[] = '1 = 0'; }
            elseif ($numFeed) { $w[] = 'c.phone IN (SELECT m0.phone FROM wa_messages m0 WHERE m0.dir = \'in\' AND m0.number_id = ?)'; $p[] = $numFeed; }   // 📱 everybody who ever wrote to this number (since it was deployed), open or closed
            elseif ($q !== '' && !empty($_GET['wide']) && in_array($scope, ['mine', 'unassigned', 'closed', 'history', 'all', 'open', ''], true)) { if (!$adm) { $w[] = 'c.assigned_emp = ?'; $p[] = $emp > 0 ? $emp : -1; } }   // 🔎 owner (25 Nov): a search looks in EVERY list at once — open, closed and History — whichever tab is open (a customer in History was "not found" from the open tab). A salesperson still finds only their own chats. Only the list asks for it (wide=1): a bulk send keeps its tab.
            elseif ($scope === 'unans') {   // 🚨 Not replied: open or closed, inside or past the 24 hours — everybody who wrote last in these days and got no answer. A salesperson sees only their own chats.
                [$uf, $ut] = wa_unans_range((string)($_GET['ud'] ?? '7'), (string)($_GET['uf'] ?? ''), (string)($_GET['ut'] ?? '')); [$uc, $up] = wa_unans_cond($uf, $ut); $w[] = $uc; foreach ($up as $x) $p[] = $x;
                $uw = (string)($_GET['uw'] ?? ''); if ($uw === 'now') { $w[] = 'c.last_in_at >= ?'; $p[] = date('Y-m-d H:i:s', time() - 86400); } elseif ($uw === 'past') { $w[] = 'c.last_in_at < ?'; $p[] = date('Y-m-d H:i:s', time() - 86400); }
                $uk = (string)($_GET['uk'] ?? ''); if ($uk === 'cx') $w[] = wa_unans_cx_sql(); elseif ($uk === 'sales') $w[] = 'NOT ' . wa_unans_cx_sql(); elseif ($uk === 'cxfree') $w[] = wa_unans_cxfree_sql();   // 🟣 complaints only / everything else
                if (!$adm) { $w[] = 'c.assigned_emp = ?'; $p[] = $emp > 0 ? $emp : -1; } else { $ue = (int)($_GET['ue'] ?? 0); if ($ue > 0) { $w[] = 'c.assigned_emp = ?'; $p[] = $ue; } elseif ($ue === -1) $w[] = 'c.assigned_emp = 0'; }
            }
            elseif (!$adm) { $w[] = 'c.assigned_emp = ?'; $p[] = $emp; $w[] = in_array($scope, ['closed', 'history'], true) ? "c.status = 'closed'" : "c.status = 'open'"; if ($scope === 'history') { $w[] = '(c.last_in_at < ? OR c.optout = 1 OR EXISTS (SELECT 1 FROM wa_ctags gd WHERE gd.phone = c.phone AND gd.tag = \'declined\'))'; $p[] = date('Y-m-d H:i:s', time() - 86400); } }
            elseif ($scope === 'mine') { $w[] = 'c.assigned_emp = ?'; $p[] = $emp > 0 ? $emp : -1; $w[] = "c.status = 'open'"; }
            elseif ($scope === 'unassigned') { if (wa_simple_ensure() && ($__kp = array_keys(wsimp_hidden_set($pdo)))) { $w[] = 'c.phone NOT IN (' . implode(',', array_fill(0, count($__kp), '?')) . ')'; foreach ($__kp as $__x) $p[] = (string)$__x; }   /* 🤖 chats the bot keeps are on the Simple orders page, not here */ $w[] = 'c.assigned_emp = 0'; $w[] = "c.status = 'open'"; $w[] = 'c.optout = 0'; $w[] = "(c.cx_id IS NULL OR c.cx_id = 0) AND (c.tag IS NULL OR c.tag <> 'complaint') AND NOT EXISTS (SELECT 1 FROM wa_ctags ctx WHERE ctx.phone = c.phone AND ctx.tag = 'complaint')"; }   // 🙋 Requests: a complaint chat (ticket, complaint tag or complaint customer-tag) is never a request — it belongs to the Complaints desk
            elseif ($scope === 'closed') $w[] = "c.status = 'closed'";
            elseif ($scope === 'history') { $w[] = "c.status = 'closed'"; $w[] = "(c.last_in_at < ? OR c.optout = 1 OR EXISTS (SELECT 1 FROM wa_ctags gd WHERE gd.phone = c.phone AND gd.tag = 'declined'))"; $p[] = date('Y-m-d H:i:s', time() - 86400); }   // 🕘 History: closed + the customer's last message is over 24 hours old (only a template can go now)
            elseif ($scope === 'emp') { $ee = (int)($_GET['emp'] ?? 0); if (!empty($_GET['tag'])) { $w[] = '(c.assigned_emp = ? OR c.phone IN (SELECT l.phone FROM wa_assign_log l WHERE l.to_emp = ?))'; $p[] = $ee; $p[] = $ee; } else { $w[] = 'c.assigned_emp = ?'; $p[] = $ee; $w[] = "c.status = 'open'"; } }   // 🏷 tag=1: every chat this person ever had, wherever it is now
            else $w[] = "c.status = 'open'";
            if (!$adm && ($__cxh = wa_cx_hide_sql($pdo, $emp)) !== '') $w[] = $__cxh;   // 🎫 a chat with an open complaint is not in the salesperson's list (only admin / Customer Care); solved = back
            if ($adm && $scope !== 'mine') $w[] = 'c.last_in_at IS NOT NULL';   // people a campaign reached but who never wrote are in Contacts, not in Chats
            if (!$numFeed && $rescueFeed === null && $scope !== 'closed' && $scope !== 'history' && trim((string)($_GET['q'] ?? '')) === '') { $w[] = 'COALESCE(c.last_in_at, c.last_out_at) >= ?'; $p[] = date('Y-m-d H:i:s', time() - 90 * 86400); }   // the list sorts only the last 90 days (it sorted every open contact ever); search still finds anyone
            $src = (string)($_GET['src'] ?? '');   // Stage B: feed filter — query | community | campaign | assigned
            if (strpos($src, ',') !== false) {   // several feeds ticked at once (Community + Campaign ...): a chat in ANY of them
                $or = []; foreach (array_unique(array_map('trim', explode(',', $src))) as $one) {
                    if ($one === 'query') { $or[] = "(c.source = 'query' AND c.last_in_at >= ?)"; $p[] = wa_bizday_start($pdo); }
                    elseif ($one === 'community' || $one === 'campaign') { $or[] = 'c.source = ?'; $p[] = $one; }
                    elseif ($one === 'assigned') $or[] = 'c.assigned_emp > 0';
                }
                if ($or) $w[] = '(' . implode(' OR ', $or) . ')';
            }
            elseif ($src === 'query') { if (function_exists('wa_ad_backfill')) wa_ad_backfill($pdo); $w[] = "c.source = 'query'"; if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['hdate'] ?? '')) || (string)($_GET['hrs'] ?? '') === '') { $w[] = 'c.last_in_at >= ?'; $p[] = wa_bizday_start($pdo); } }   // 📢 fresh Meta-ad queries of this business day (10:00 → 10:00); campaign / community have their own feeds
            elseif (in_array($src, ['community', 'campaign'], true)) { $w[] = 'c.source = ?'; $p[] = $src; } elseif ($src === 'assigned') $w[] = 'c.assigned_emp > 0';
            // 🕐 hour filter (the ▾ on the Query / Assigned / Community / Campaign chips): chats whose last customer message came in the picked hours of the CURRENT business day
            $__hrs = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_GET['hrs'] ?? ''))), fn($x) => $x >= 0 && $x <= 23)));
            if ($__hrs && (string)($_GET['hrs'] ?? '') !== '') {
                $__hd = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['hdate'] ?? '')) ? (string)$_GET['hdate'] : ''; [$__w0, $__w1] = $__hd !== '' ? biz_window($pdo, $__hd, $__hd) : [wa_bizday_start($pdo), '2999-12-31 23:59:59'];
                $__hx = (string)($_GET['src'] ?? '') === 'query' ? 'IF(c.source = \'query\' AND c.first_seen >= ?, c.first_seen, c.last_in_at)' : 'c.last_in_at';   // a query counts at the hour it CAME (first message), the other feeds at the hour of the last customer message
                if ($__hx === 'c.last_in_at') { $w[] = 'c.last_in_at >= ?'; $p[] = $__w0; $w[] = 'c.last_in_at <= ?'; $p[] = $__w1; $w[] = 'HOUR(c.last_in_at) IN (' . implode(',', $__hrs) . ')'; }
                else { $w[] = 'IF(c.source = \'query\' AND c.first_seen >= ?, c.first_seen, c.last_in_at) >= ?'; $p[] = $__w0; $p[] = $__w0; $w[] = 'IF(c.source = \'query\' AND c.first_seen >= ?, c.first_seen, c.last_in_at) <= ?'; $p[] = $__w0; $p[] = $__w1; $w[] = 'HOUR(IF(c.source = \'query\' AND c.first_seen >= ?, c.first_seen, c.last_in_at)) IN (' . implode(',', $__hrs) . ')'; $p[] = $__w0; }
            }
            // ☑ Select-chats filters: day of the query · ordered or not · numbers (admin)
            if ($adm) {
                $bd = (string)($_GET['bd'] ?? ''); $bs = wa_bizday_start($pdo); $__srcChip = (string)($_GET['src'] ?? '') !== '';   // a Query / Community / Campaign chip is already on: "Today's / Yesterday's" then means "wrote that business day" inside THAT chip (forcing source = query made Campaign / Community come out empty)
                if (isset($_GET['bt'])) {   // 📅 the new Select-chats filter (18 Nov): All / Query / Campaign (+ Community = the same kind of customer) and, for the last two, a day: Today / Yesterday / Last 7 days / a custom date or range
                    $bt = (string)$_GET['bt'];
                    if ($bt === 'query') $w[] = "c.source = 'query'"; elseif ($bt === 'camp') $w[] = "c.source IN ('campaign', 'community')";
                    {   // 📅 owner (1 Dec 2026): Today / Yesterday / Last 7 days / a date work with All too (the customer wrote that day), not only with Query / Campaign
                        if ($bd === 'today') { $w[] = 'c.last_in_at >= ?'; $p[] = $bs; }
                        elseif ($bd === 'yesterday') { $w[] = 'c.last_in_at >= ?'; $p[] = date('Y-m-d H:i:s', strtotime($bs) - 86400); $w[] = 'c.last_in_at < ?'; $p[] = $bs; }
                        elseif ($bd === '7d') { $w[] = 'c.last_in_at >= ?'; $p[] = date('Y-m-d H:i:s', time() - 7 * 86400); }
                        elseif ($bd === 'custom') {
                            $f1 = (string)($_GET['bdf'] ?? ''); $f2 = (string)($_GET['bdt'] ?? ''); if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $f1)) $f1 = ''; if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $f2)) $f2 = $f1; if ($f2 < $f1) $f2 = $f1;
                            if ($f1 !== '') { [$__c0, $__c1] = biz_window($pdo, $f1, $f2); $w[] = 'c.last_in_at >= ?'; $p[] = $__c0; $w[] = 'c.last_in_at <= ?'; $p[] = $__c1; }
                        }
                    }
                } else
                if ($bd === 'today') { if (!$__srcChip) $w[] = "c.source = 'query'"; $w[] = 'c.last_in_at >= ?'; $p[] = $bs; }
                elseif ($bd === 'yesterday') { if (!$__srcChip) $w[] = "c.source = 'query'"; $w[] = 'c.last_in_at >= ?'; $p[] = date('Y-m-d H:i:s', strtotime($bs) - 86400); $w[] = 'c.last_in_at < ?'; $p[] = $bs; }
                elseif ($bd === '7d') { $w[] = 'c.last_in_at >= ?'; $p[] = date('Y-m-d H:i:s', time() - 7 * 86400); }
                elseif ($bd === 'camp') { if (!$__srcChip) $w[] = "c.source = 'campaign'"; }
                $ob = (string)($_GET['ob'] ?? '');
                if ($ob === 'no') $w[] = "NOT EXISTS (SELECT 1 FROM wa_cust so WHERE so.phone = c.phone AND so.n > 0)";
                elseif ($ob === 'yes') $w[] = "EXISTS (SELECT 1 FROM wa_cust so WHERE so.phone = c.phone AND so.n > 0)";
                $bn = array_values(array_filter(array_map('intval', explode(',', (string)($_GET['bn'] ?? ''))), fn($x) => $x > 0));
                if ($bn) { $w[] = 'c.last_number_id IN (' . implode(',', $bn) . ')'; }
            }
            if ($q !== '') { $w[] = '(c.phone LIKE ? OR c.name LIKE ?)'; $p[] = wa_q_like($q); $p[] = '%' . addcslashes($q, '%_\\') . '%'; }
            // 🔽 the Filter menu: show only … (any mix) and the order
            $wBase = $w; $pBase = $p;   // the view without the Filter menu: tab (All open / Closed / …) + chip (Query / Community / …) + person + search — the Not-responded count is for THIS view
            $flt = array_flip(array_filter(explode(',', (string)($_GET['flt'] ?? '')))); $noRep = "(c.last_in_at IS NOT NULL AND c.last_in_at >= '" . date('Y-m-d H:i:s', time() - 86400) . "' AND NOT EXISTS (SELECT 1 FROM wa_messages hm WHERE hm.phone = c.phone AND hm.dir = 'out' AND hm.emp_id > 0 AND hm.ts >= c.last_in_at))";   // 🙅 not responded: the customer wrote (last 24 h) and no SALESPERSON answered after it (a bot / auto message does not count)
            if (isset($flt['waiting'])) $w[] = "(c.last_in_at IS NOT NULL AND (c.last_out_at IS NULL OR c.last_out_at < c.last_in_at) AND c.optout = 0)";   // ⏳ exactly what the "Waiting for a reply" counter counts: the customer wrote last
            if (isset($flt['noreply'])) $w[] = $noRep;
            if (isset($flt['unassigned'])) { $w[] = 'c.assigned_emp = 0'; if (wa_simple_ensure() && ($__kp = array_keys(wsimp_hidden_set($pdo)))) { $w[] = 'c.phone NOT IN (' . implode(',', array_fill(0, count($__kp), '?')) . ')'; foreach ($__kp as $__x) $p[] = (string)$__x; } }   // 🤖 not the chats the bot keeps
            if (isset($flt['hot'])) $w[] = "(c.hot = 1 OR c.tag = 'buy' OR EXISTS (SELECT 1 FROM wa_ctags ht WHERE ht.phone = c.phone AND ht.tag = 'hot')) AND (c.cx_id IS NULL OR c.cx_id = 0) AND (c.tag IS NULL OR c.tag <> 'complaint')";   // 🔥 every chat that shows the hot colour: the flag, the ready-to-buy tag, or hot marked by the bot
            if (isset($flt['late'])) { $w[] = $noRep; $w[] = 'c.last_in_at <= ?'; $p[] = date('Y-m-d H:i:s', time() - 60 * (function_exists('wa_team_cfg') ? max(1, (int)(wa_team_cfg($pdo)['unans_min'] ?? 5)) : 5)); }
            if (isset($flt['complaint'])) $w[] = "(c.cx_id > 0 OR c.tag = 'complaint')";
            // 📅 Today's chats / Yesterday's chats (the customer wrote that calendar day); both ticked = today AND yesterday together
            { $dC = []; $d0 = date('Y-m-d 00:00:00'); $d1 = date('Y-m-d 00:00:00', strtotime('-1 day'));
              if (isset($flt['today'])) $dC[] = "c.last_in_at >= '$d0'"; if (isset($flt['yesterday'])) $dC[] = "(c.last_in_at >= '$d1' AND c.last_in_at < '$d0')"; if ($dC) $w[] = '(' . implode(' OR ', $dC) . ')'; }
            if (!empty($_GET['ids'])) {   // ☑ "Select all" in the bulk bar: EVERY chat of the view (up to 50,000), phone + name only — no last-message lookups, so it stays fast
                $st = $pdo->prepare("SELECT c.phone, c.name, c.optout, (c.cx_id > 0 OR c.tag = 'complaint') AS cx FROM wa_contacts c WHERE " . implode(' AND ', $w) . " ORDER BY c.last_in_at DESC LIMIT 50000"); $st->execute($p);
                $__all = $st->fetchAll(); $__ids = array_values(array_filter($__all, fn($r) => (int)$r['optout'] !== 1));   // 🚫 a customer who opted out / wrote STOP is never part of a bulk selection
                $__on = count($__all) - count($__ids); $__cn = 0;
                if (!isset($flt['complaint'])) { $__k = array_values(array_filter($__ids, fn($r) => (int)$r['cx'] !== 1)); $__cn = count($__ids) - count($__k); $__ids = $__k; }   // 🎫 owner (28 Nov): a customer with a complaint is left out of "Select all" by itself — everybody else can get the bulk message. (With the Complaint filter ticked the complaint chats ARE the view, e.g. to transfer them; a bulk message to them is still refused at sending.)
                json_response(['ids' => array_map(fn($r) => ['phone' => (string)$r['phone'], 'name' => (string)($r['name'] ?? '')], $__ids), 'total' => count($__ids), 'optout_n' => $__on, 'complaint_n' => $__cn]);
            }
            $sort = (string)($_GET['sort'] ?? '');
            $ord = ['new' => 'COALESCE(c.last_in_at, c.last_out_at) DESC', 'old' => 'COALESCE(c.last_in_at, c.last_out_at) ASC', 'az' => "(c.name = '') ASC, c.name ASC, c.phone ASC", 'za' => "(c.name = '') ASC, c.name DESC, c.phone DESC"][$sort] ?? null;
            if (!empty($rescueFeed)) { $ord = 'FIELD(c.phone, ' . implode(',', array_fill(0, count($rescueFeed), '?')) . ')'; $p = array_merge($p, $rescueFeed); }   // 🛟 the Rescue chip is listed in priority order (urgency → how hot → time)
            // a chat that was just GIVEN to this person (transfer, take over, admin assign) and not answered by them yet sits at the very top, like a fresh customer message
            $boost = "(c.assigned_emp > 0 AND c.assigned_at IS NOT NULL AND c.assigned_at >= '" . date('Y-m-d H:i:s', time() - 86400) . "' AND NOT EXISTS (SELECT 1 FROM wa_messages hm WHERE hm.phone = c.phone AND hm.dir = 'out' AND hm.who IN ('emp','phone') AND hm.ts >= c.assigned_at))";   // 🟢 given to a person, and no PERSON has written in it since (bots do not count)
            $boostOrd = (!$adm || $scope === 'mine') ? $boost : '0';
            // 🎫 owner (1 Dec 2026): "whatever filter I open, the complaints come up first — push every complaint chat right to the bottom, show the queries without a complaint first".
            // Every view (any tab, chip, filter or sort) lists the chats without a complaint first; the Complaint filter itself (all complaints) keeps its own order. Setting wa_cx_last = '0' turns it off.
            if (!isset($flt['complaint']) && $rescueFeed === null && (string)setting_get($pdo, 'wa_cx_last', '1') !== '0') $ord = "IF(c.cx_id > 0 OR c.tag = 'complaint', 1, 0)" . ($ord ? ', ' . $ord : '');
            $sql = "SELECT c.*, IF(" . $boost . ", 1, 0) AS fresh_agent, (SELECT body FROM wa_messages m WHERE m.phone = c.phone AND m.dir != 'sys' ORDER BY m.id DESC LIMIT 1) AS last_body, (SELECT m2.ts FROM wa_messages m2 WHERE m2.phone = c.phone AND m2.dir != 'sys' ORDER BY m2.id DESC LIMIT 1) AS last_ts,
                    (SELECT COUNT(*) FROM wa_messages u WHERE u.phone = c.phone AND u.dir = 'in' AND u.id > c.seen_msg_id) AS unread
                    FROM wa_contacts c WHERE " . implode(' AND ', $w) . " ORDER BY " . ($ord ? $ord . ', ' : '') . "CASE WHEN (c.last_in_at IS NOT NULL AND (c.last_out_at IS NULL OR c.last_out_at < c.last_in_at) AND c.last_in_at >= '" . date('Y-m-d H:i:s', time() - 86400) . "') OR " . $boostOrd . " THEN 0 ELSE 1 END, GREATEST(COALESCE(c.last_in_at, c.last_out_at, '1970-01-01'), IF(" . $boostOrd . ", c.assigned_at, '1970-01-01')) DESC LIMIT " . (!empty($_GET['ids']) ? 3000 : (!empty($_GET['hrs']) ? 1500 : (isset($flt['today']) || isset($flt['yesterday']) ? 1500 : ($rescueFeed !== null ? 1500 : ($flt || $ord ? 400 : 150)))));   // a customer waiting for a reply first; our own sends / campaigns never move a chat
            // ⚡ the three per-chat subqueries (last message, its time, unread) were worked out for EVERY open chat (10,000+) before the sort cut the list to 150-400 — that is why Chats sat on "Loading…" more every day.
            // The chats are now picked and cut first (inner query), and only those few get the subqueries.
            $__sqlOld = $sql;
            if ($rescueFeed === null && preg_match('/^(SELECT c\.\*.*?)\s+FROM wa_contacts c WHERE (.*) ORDER BY (.*?) LIMIT (\d+)$/s', $sql, $__mm)) {
                $sql = $__mm[1] . " FROM wa_contacts c JOIN (SELECT c.phone AS kp, ROW_NUMBER() OVER (ORDER BY " . $__mm[3] . ") AS rn FROM wa_contacts c WHERE " . $__mm[2] . " ORDER BY " . $__mm[3] . " LIMIT " . $__mm[4] . ") x ON x.kp = c.phone ORDER BY x.rn";
            }
            try { $st = $pdo->prepare($sql); $st->execute($p); } catch (Throwable $__e) { if ($__sqlOld === $sql) throw $__e; $st = $pdo->prepare($__sqlOld); $st->execute($p); }   // (a database without window functions: the old statement)
            $rows = $st->fetchAll(); $names = employee_names_by_id($pdo);
            $fl = wa_heat_flags($pdo, array_column($rows, 'phone')); $lm = function_exists('wa_team_cfg') ? max(1, (int)(wa_team_cfg($pdo)['unans_min'] ?? 5)) : 5;
            if (!empty($_GET['ids'])) json_response(['ids' => array_map(fn($r) => ['phone' => (string)$r['phone'], 'name' => (string)($r['name'] ?? '')], $rows)]);   // ☑ "Select all" in the bulk bar: just the phones of the whole view
            $ot = wa_owner_tags($pdo, array_column($rows, 'phone'));
            $out = array_map(function ($r) use ($names, $fl, $lm, $ot) { $x = wa_contact_row($r, $names); $f = (int)($ot[(string)$r['phone']]['first'] ?? 0); $x['first_emp'] = $f; $x['first_name'] = $f ? ($names[$f] ?? '') : ''; $x['preview'] = mb_substr((string)$r['last_body'], 0, 90); $x['last_msg_at'] = (string)($r['last_ts'] ?? ''); $x['fresh_agent'] = (int)($r['fresh_agent'] ?? 0) === 1; $x['heat'] = wa_heat($r, $fl[(string)$r['phone']] ?? [], $lm); $x['biz'] = !empty($fl[(string)$r['phone']]['biz']); if (!empty($x['is_cx'])) { $x['hot'] = 0; $x['heat'] = 'cx'; $x['biz'] = false; $x['source'] = ''; } return $x; }, $rows);   // 🎫 a complaint chat is never hot / query / campaign on the list
            if ($rescueFeed !== null && function_exists('wq_rescue_tier_map')) { $tm = wq_rescue_tier_map($pdo, array_column($out, 'phone')); foreach ($out as &$ox) $ox['rescue'] = $tm[(string)$ox['phone']] ?? null; unset($ox); }   // the label of each rescue chat
            if (function_exists('ora_phone_map')) { try { $em = ora_phone_map($pdo, array_column($out, 'phone')); foreach ($out as &$ox3) { if (isset($em[(string)$ox3['phone']])) $ox3['eff'] = $em[(string)$ox3['phone']]; } unset($ox3); } catch (Throwable $e) { } }   // ➕ add-on effort mark per chat (read from the chat after the order)
            if (function_exists('wq_lifecycle_map')) { $lm = wq_lifecycle_map($pdo, array_column($out, 'phone')); foreach ($out as &$ox2) $ox2['life'] = $lm[(string)$ox2['phone']] ?? null; unset($ox2); }   // one stage per chat (new · waiting · hot · bot · rescue · ordered …)
            $cn = wa_counts($pdo, $adm, $emp); $cn['src'] = wa_src_counts($pdo, $adm, $emp);
            try { $__ur = wa_unans_rows($pdo, $adm ? 0 : max(1, $emp)); $__u7 = strtotime(date('Y-m-d 00:00:00', time() - 6 * 86400)); $cn['unans'] = count(array_filter($__ur, fn($x) => strtotime((string)$x[0]) >= $__u7)); } catch (Throwable $e) { }   // 🚨 Not replied (7 days): shared read, refreshed once a minute
            // ⚡ Server load (15 Nov): these two counts of ONE person's chats (the second reads their whole assignment history) ran on every 5-second refresh of the list while an admin
            // had that person selected (4% of the database work). The pair is now counted once per person and shared for 30 s.
            if ($adm && $scope === 'emp') { try { $ee = (int)($_GET['emp'] ?? 0); $__ec = function () use ($pdo, $ee) { $a = $pdo->prepare("SELECT COUNT(*) FROM wa_contacts WHERE assigned_emp = ? AND status = 'open' AND COALESCE(last_in_at, last_out_at) >= ?"); $a->execute([$ee, date('Y-m-d H:i:s', time() - 90 * 86400)]); $n1 = (int)$a->fetchColumn();
                // ⚡ the same count, asked in two parts that each use an index: "OR … IN (subquery)" made the database read all 850,000 contacts (1 s); the two parts together (UNION removes a chat that is in both) give the same number in a few ms
                $b = $pdo->prepare("SELECT COUNT(*) FROM (SELECT c.phone FROM wa_contacts c WHERE c.assigned_emp = ? AND COALESCE(c.last_in_at, c.last_out_at) >= ? UNION SELECT c.phone FROM wa_contacts c WHERE c.phone IN (SELECT l.phone FROM wa_assign_log l WHERE l.to_emp = ?) AND COALESCE(c.last_in_at, c.last_out_at) >= ?) t"); $d90 = date('Y-m-d H:i:s', time() - 90 * 86400); $b->execute([$ee, $d90, $ee, $d90]); return [$n1, (int)$b->fetchColumn()]; };
                $__e2 = function_exists('hrms_memo') ? hrms_memo('wa_emp_counts:' . $ee, 30, $__ec) : $__ec(); $cn['emp_now'] = (int)$__e2[0]; $cn['emp_tag'] = (int)$__e2[1]; } catch (Throwable $e) { } }
            if ($adm) { try { $nq = $pdo->prepare("SELECT COUNT(*) FROM wa_contacts c WHERE " . implode(' AND ', array_merge($wBase, [$noRep]))); $nq->execute($pBase); $cn['noresp'] = (int)$nq->fetchColumn(); } catch (Throwable $e) { } }
            json_response(['chats' => $out, 'counts' => $cn, 'admin' => $adm, 'rules' => wa_rules_state($pdo) + ['auto' => function_exists('wa_auto_state') ? wa_auto_state($pdo) : ['on' => false, 'secs' => 20]]]);
        }
        case 'wa.chat': {
            $key = wa_key($_GET['phone'] ?? ''); $c = $key !== '' ? wa_contact($pdo, $key) : null;
            if (!$c) json_response(['error' => 'Chat not found.'], 404);
            if (wa_req_locked($pdo, $auth, $c)) json_response(['error' => '✋ Take over first — this chat opens after you take it over.', 'locked' => 1], 403);   // 🔒 owner (4 Dec 2026): a Requests chat is not shown to a salesperson before Take over
            $peek = ''; if (!wa_can_watch($pdo, $auth, $c)) { $peek = wa_req_peek($pdo, $c); if ($peek === '' && function_exists('wq_rescue_may_read') && wq_rescue_may_read($pdo, $auth, $key)) $peek = 'rescue'; if ($peek === '' && wa_was_mine($pdo, $key, (int)($auth['employee_id'] ?? 0))) $peek = 'tag'; if ($peek === '') json_response(['error' => 'This chat is assigned to someone else.'], 403); }   // 🙋 a Requests chat may be READ before taking it; replying needs Take over
            // 🙋 owner (22 Nov): a Requests chat ('req' = nobody has it · 'grab' = nobody replied for N min) AND a Rescue chat may be READ by the salespeople who may see it first (sending still needs ✋ Take over)
            // "anything new?" — one small query: the newest message, the delivery ticks and the chat's own fields. Same as the page has → {same:1} (the 10-second
            // refresh of an open chat used to re-load 100 messages and ~11 queries every time)
            $sq = $pdo->prepare("SELECT MAX(id) mx, COUNT(*) n, SUM(status = 'read') r, SUM(status = 'delivered') dl, SUM(status = 'failed') f FROM wa_messages WHERE phone = ?"); $sq->execute([$key]); $sg = $sq->fetch() ?: [];
            $sig = md5(json_encode([$sg, $c['assigned_emp'] ?? 0, $c['status'] ?? '', $c['tag'] ?? '', $c['optout'] ?? 0, $c['cx_id'] ?? 0, $c['hot'] ?? 0, $c['summary'] ?? '', $c['last_in_at'] ?? '', $c['state'] ?? '', $c['remind_at'] ?? '']));
            if (empty($_GET['before']) && (string)($_GET['sig'] ?? '') === $sig) json_response(['same' => 1, 'sig' => $sig]);
            $lim = max(1, min(300, (int)($_GET['limit'] ?? 100))); $before = (int)($_GET['before'] ?? 0);
            $st = $pdo->prepare("SELECT m.id, m.dir, m.mtype, m.body, m.media_id, m.media_mime, m.status, m.who, m.emp_id, m.ts, m.number_id, m.reply_to, m.err, m.err_code FROM wa_messages m WHERE m.phone = ?" . ($before ? ' AND (m.ts < ? OR (m.ts = ? AND m.id < ?))' : '') . " ORDER BY m.ts DESC, m.id DESC LIMIT " . ($lim + 1));   // by time: past chats Meta shares later (📱 phone app history) sit in their right place
            $bts = ''; if ($before) { $bq = $pdo->prepare("SELECT ts FROM wa_messages WHERE id = ? AND phone = ?"); $bq->execute([$before, $key]); $bts = (string)$bq->fetchColumn(); }   // page by (time, id) — the same order the chat is shown in, so old messages Meta shared later are not skipped
            $st->execute($before ? [$key, $bts, $bts, $before] : [$key]); $msgs = $st->fetchAll(); $more = count($msgs) > $lim; if ($more) array_pop($msgs); $msgs = array_reverse($msgs);   // one extra row tells the page that older messages exist ("Load older messages")
            $nums = []; foreach ($pdo->query("SELECT id, display, label, panel FROM wa_numbers")->fetchAll() as $n) $nums[(int)$n['id']] = $n['label'] !== '' ? $n['label'] : ($n['display'] !== '' ? $n['display'] : 'Number ' . $n['id']);
            $names = employee_names_by_id($pdo);
            foreach ($msgs as &$m) { $m['id'] = (int)$m['id']; $m['number'] = $nums[(int)$m['number_id']] ?? ''; $m['emp_name'] = $names[(int)$m['emp_id']] ?? ''; } unset($m); wa_add_quotes($pdo, $msgs);
            $emp0 = (int)($auth['employee_id'] ?? 0);
            if (($emp0 > 0 && (int)$c['assigned_emp'] === $emp0) || ((int)$c['assigned_emp'] === 0 && wa_is_admin($pdo, $auth))) {   // the owner of the chat opened it → read ( an admin peeking at someone else's chat does not clear their unread )
                $sq = $pdo->prepare("SELECT COALESCE(MAX(id), 0) FROM wa_messages WHERE phone = ? AND dir = 'in'"); $sq->execute([$key]); $mx = (int)$sq->fetchColumn(); if ($mx !== (int)$c['seen_msg_id']) $pdo->prepare("UPDATE wa_contacts SET seen_msg_id = ? WHERE phone = ? AND seen_msg_id <> ?")->execute([$mx, $key, $mx]);   // write only when something new was read: the same result, no write lock on every open / poll $c['unread'] = 0;
            } else { $q3 = $pdo->prepare("SELECT COUNT(*) FROM wa_messages WHERE phone = ? AND dir = 'in' AND id > ?"); $q3->execute([$key, (int)$c['seen_msg_id']]); $c['unread'] = (int)$q3->fetchColumn(); }
            $ct = wa_contact_row($c, $names); $ct['numbers_used'] = count(array_unique(array_filter(array_column(array_filter($msgs, fn($m) => $m['dir'] !== 'sys'), 'number_id')))); $ct['last_number'] = $nums[(int)$c['last_number_id']] ?? '';
            try { $ct['last_number_retired'] = false; $ct['shift_to'] = ''; $act = []; foreach ($pdo->query("SELECT * FROM wa_numbers ORDER BY id")->fetchAll() as $n9) { if ((int)$n9['id'] === (int)$c['last_number_id'] && !empty($n9['retired'])) $ct['last_number_retired'] = true; if (empty($n9['retired']) && empty($n9['hold'])) $act[] = trim(($n9['label'] !== '' ? $n9['label'] : 'Number ' . $n9['id']) . ' ' . (string)$n9['display']); } if ($ct['last_number_retired']) $ct['shift_to'] = implode(' · ', $act); } catch (Throwable $e9) { }   // owner 20 Nov 2026: a chat on a number that is being closed shows where to shift the customer (the numbers with their digits, so they can be said on a call)
            $one = function (string $sql) use ($pdo, $key) { $q4 = $pdo->prepare($sql); $q4->execute([$key]); return $q4->fetchColumn(); };
            $ct['session_msgs'] = (int)$one("SELECT COUNT(*) FROM wa_messages WHERE phone = ? AND dir != 'sys' AND mtype != 'template'"); $ct['template_msgs'] = (int)$one("SELECT COUNT(*) FROM wa_messages WHERE phone = ? AND mtype = 'template'");
            $ct['first_message'] = mb_substr((string)$one("SELECT body FROM wa_messages WHERE phone = ? AND dir = 'in' ORDER BY id LIMIT 1"), 0, 120); $ct['first_seen'] = $c['first_seen'];
            try { $__lq = $pdo->prepare("SELECT opened_at, src, emp_id, again FROM wa_queries WHERE phone = ? ORDER BY id DESC LIMIT 1"); $__lq->execute([$key]); $__q1 = $__lq->fetch(PDO::FETCH_ASSOC); if ($__q1) $ct['query'] = ['at' => (string)$__q1['opened_at'], 'src' => (string)$__q1['src'], 'emp' => (string)($names[(int)$__q1['emp_id']] ?? ''), 'again' => (int)$__q1['again']]; } catch (Throwable $e) { }   // 🕒 when his latest query came (shown on top of the read-only chat beside Orders / Allocation)
            $log = []; if (wa_is_admin($pdo, $auth)) { $q2 = $pdo->prepare("SELECT from_emp, to_emp, by_emp, how, at FROM wa_assign_log WHERE phone = ? ORDER BY id DESC LIMIT 10"); $q2->execute([$key]);
                foreach ($q2->fetchAll() as $l) $log[] = ['at' => $l['at'], 'how' => $l['how'], 'from' => $names[(int)$l['from_emp']] ?? '', 'to' => $names[(int)$l['to_emp']] ?? '', 'by' => $names[(int)$l['by_emp']] ?? '']; }
            if (function_exists('wq_lifecycle_map') && is_array($ct)) { $lf = wq_lifecycle_map($pdo, [$key]); $ct['life'] = $lf[$key] ?? null; }
            if (function_exists('ora_phone_map') && is_array($ct)) { try { $em = ora_phone_map($pdo, [$key]); if (isset($em[$key])) $ct['eff'] = $em[$key]; } catch (Throwable $e) { } }   // ➕ the add-on effort of this customer's last read order
            json_response(['contact' => $ct, 'messages' => $msgs, 'more' => $more, 'assign_log' => $log, 'sig' => $sig, 'peek' => $peek]);
        }
        case 'wa.cx_note': {   // 📝 the salesperson's note for the complaint team (goes into the case history; the customer never sees it)
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $in = json_input(); $key = wa_key($in['phone'] ?? ''); $text = trim(mb_substr((string)($in['text'] ?? ''), 0, 600));
            $c = $key !== '' ? wa_contact($pdo, $key) : null; if (!$c || (int)($c['cx_id'] ?? 0) <= 0) json_response(['error' => 'This chat has no open complaint.'], 404);
            if (!wa_can_chat($pdo, $auth, $c)) json_response(['error' => 'This chat is assigned to someone else.'], 403);
            if (mb_strlen($text) < 2) json_response(['error' => 'Write the note first.'], 422);
            $me = (int)($auth['employee_id'] ?? 0); $now = date('Y-m-d H:i:s');
            try { $pdo->prepare("INSERT INTO cx_events (case_id, at, emp_id, kind, text) VALUES (?, ?, ?, 'note', ?)")->execute([(int)$c['cx_id'], $now, $me, '📝 From the salesperson: ' . $text]); }
            catch (Throwable $e) { json_response(['error' => 'The note could not be saved.'], 500); }
            try { $o = $pdo->prepare("SELECT owner_emp FROM cx_cases WHERE id = ?"); $o->execute([(int)$c['cx_id']]); $ow = (int)$o->fetchColumn(); if ($ow > 0 && $ow !== $me && function_exists('ct_push')) ct_push($pdo, [$ow], 'Note on C-' . str_pad((string)$c['cx_id'], 4, '0', STR_PAD_LEFT), mb_substr($text, 0, 120), 'complaints.html', 'cxnote'); } catch (Throwable $e) { }
            json_response(['ok' => true]);
        }
        case 'wa.send': {
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $in = json_input(); $key = wa_key($in['phone'] ?? ''); $text = trim((string)($in['text'] ?? ''));
            $c = $key !== '' ? wa_contact($pdo, $key) : null; if (!$c) json_response(['error' => 'Chat not found.'], 404);
            if (!wa_can_chat($pdo, $auth, $c)) json_response(['error' => 'This chat is assigned to someone else.'], 403);
            if (($__cx = wa_cx_lock($pdo, $auth, $c)) !== '') json_response(['error' => $__cx, 'complaint' => (int)$c['cx_id']], 423);
            if (empty($in['auto']) && function_exists('wag_bot_block_msg') && ($__bm = wag_bot_block_msg($pdo, $c)) !== '') json_response(['error' => $__bm, 'bot_bad' => 1, 'bot_lock' => 1], 423);   // 🤖 the bot is answering: a person's message would talk over it
            if ($text === '') json_response(['error' => 'Write a message first.'], 422); if (mb_strlen($text) > 4000) json_response(['error' => 'The message is too long (max 4000 characters).'], 422);
            if (empty($in['auto']) && function_exists('wq_grow_is_pay_link') && wq_grow_is_pay_link($pdo, $text)) { $__gg = wq_grow_check($pdo, $auth, $key, $in); if ($__gg['gate'] !== '') json_response(['error' => $__gg['error'], 'grow_gate' => $__gg['gate'], 'grow_missing' => $__gg['missing'], 'grow_ideas' => $__gg['ideas'] ?? null], 409); }   // 🔗 payment link: both efforts first (warning, later strict) — wq_grow_check in tk_goal.php
            // never twice: the same tap arriving again (slow network, double tap, a retry) or the same text to the same customer within 20 seconds → answered with the first send, nothing goes out
            $cid = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($in['cid'] ?? '')); $dup = wa_send_dup($pdo, $key, $text, $cid);
            if ($dup !== null) json_response(['ok' => true, 'wamid' => $dup, 'duplicate' => true]);
            if (function_exists('wq_send_guard') && ($__g = wq_send_guard($pdo, $c, $text, $in)) !== '') { wa_send_claim_drop($pdo, $cid); json_response(['error' => $__g, 'already_answered' => true], 409); }   // the bot / holding message / countdown already answered this message
            $__cxFirst = 0; if (empty($in['auto']) && (int)($c['cx_id'] ?? 0) > 0) { try { $q0 = $pdo->prepare("SELECT id FROM cx_cases WHERE id = ? AND first_reply_at IS NULL AND status IN ('open','reopened')"); $q0->execute([(int)$c['cx_id']]); $__cxFirst = (int)$q0->fetchColumn(); } catch (Throwable $e) { } }
            if ($__cxFirst) { $__code = 'C-' . str_pad((string)$__cxFirst, 4, '0', STR_PAD_LEFT); if (strpos($text, $__code) === false) $text .= "\n\nYour complaint number is " . $__code . " — please mention it if you write to us again."; }   // 🎫 the ticket ID goes with the FIRST reply on a complaint
            $__rt = ''; if (!empty($in['reply_id'])) { try { $q9 = $pdo->prepare("SELECT wamid FROM wa_messages WHERE id = ? AND phone = ? AND dir IN ('in','out')"); $q9->execute([(int)$in['reply_id'], $key]); $__rt = (string)$q9->fetchColumn(); } catch (Throwable $e) { } }   // ↩ swiped: answer that message
            [$ok, $r] = wa_send_text($pdo, $c, $text, !empty($in['auto']) ? 'bot' : 'emp', !empty($in['auto']) ? 0 : (int)($auth['employee_id'] ?? 0), $__rt);   // the browser countdown (auto:true) is the bot's reply, not a person's
            if (!$ok) { wa_send_claim_drop($pdo, $cid); json_response(['error' => $r], 422); }
            wa_send_claim_done($pdo, $cid, (string)$r);
            if ($__cxFirst) { try { $pdo->prepare("UPDATE cx_cases SET first_reply_at = ?, updated_at = ? WHERE id = ? AND first_reply_at IS NULL")->execute([date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), $__cxFirst]); } catch (Throwable $e) { } }
            if (empty($in['auto']) && function_exists('wq_tag_drop')) { try { wq_tag_drop($pdo, $key, 'orange'); } catch (Throwable $e) { } }   // a person answered: the orange mark is done
            if (empty($in['auto']) && strpos($cid, 'bk') === 0 && wa_is_history_chat($pdo, $c)) { /* 📨 a BULK message to a History chat (Stop / Not now, closed): it stays in History until the customer writes */ }
            elseif (empty($in['auto'])) $pdo->prepare("UPDATE wa_contacts SET state = 'human', status = 'open', closed_at = NULL, remind_at = NULL WHERE phone = ?")->execute([$key]);   // replied → the reminder is done   // a person replied → the bot stays quiet, a closed chat re-opens
            else $pdo->prepare("UPDATE wa_contacts SET status = 'open', closed_at = NULL WHERE phone = ?")->execute([$key]);
            wa_reply_early(['ok' => true, 'wamid' => $r]);   // the phone gets its answer now; the bookkeeping below runs after
            if (empty($in['auto']) && function_exists('wa_learn_log')) wa_learn_log($pdo, $c, $text, (int)($auth['employee_id'] ?? 0));   // used / edited / own reply → the Learning queue
            exit;
        }
        case 'wa.unans_stats': {   // 🚨 the numbers on the Not-replied bar: every day button, "can reply now / past 24 hours", and one count per salesperson for the chosen days
            $emp = (int)($auth['employee_id'] ?? 0); $adm = wa_is_admin($pdo, $auth) && empty($_GET['mine']);
            $rows = wa_unans_rows($pdo, $adm ? 0 : max(1, $emp)); $now = time(); $day0 = strtotime(date('Y-m-d 00:00:00', $now));
            [$f, $t] = wa_unans_range((string)($_GET['ud'] ?? '7'), (string)($_GET['uf'] ?? ''), (string)($_GET['ut'] ?? '')); $f = strtotime($f); $t = strtotime($t);
            $rg = ['today' => 0, 'yest' => 0, '7' => 0, '15' => 0, '20' => 0, '30' => 0, '60' => 0]; $tot = 0; $nowN = 0; $by = []; $uk = (string)($_GET['uk'] ?? ''); $cxN = 0; $allN = 0; $cxfN = 0;
            foreach ($rows as $r) { $ts = strtotime((string)$r[0]); $e = (int)$r[1]; $isCx = (int)($r[2] ?? 0) === 1; $isFree = (int)($r[3] ?? 0) === 1;
                if ($ts >= $f && $ts < $t) { $allN++; if ($isCx) $cxN++; if ($isFree) $cxfN++; }                    // the kind buttons always show all three numbers for the chosen days
                if (($uk === 'cx' && !$isCx) || ($uk === 'sales' && $isCx) || ($uk === 'cxfree' && !$isFree)) continue;
                if ($ts >= $day0) $rg['today']++; elseif ($ts >= $day0 - 86400) $rg['yest']++;
                foreach ([7, 15, 20, 30, 60] as $n) if ($ts >= $day0 - ($n - 1) * 86400) $rg[(string)$n]++;
                if ($ts >= $f && $ts < $t) { $tot++; $open = $ts >= $now - 86400; if ($open) $nowN++; if (!isset($by[$e])) $by[$e] = [0, 0]; $by[$e][0]++; if ($open) $by[$e][1]++; } }
            $names = employee_names_by_id($pdo); $list = [];
            if ($adm) { foreach ($by as $e => $v) $list[] = ['emp' => $e === 0 ? -1 : $e, 'name' => $e === 0 ? 'Nobody' : ($names[$e] ?? ('#' . $e)), 'n' => $v[0], 'now' => $v[1]]; usort($list, fn($a, $b) => $b['n'] <=> $a['n']); }
            json_response(['ranges' => $rg, 'total' => $tot, 'now' => $nowN, 'past' => $tot - $nowN, 'by' => $list, 'admin' => $adm, 'kind' => ['all' => $allN, 'cx' => $cxN, 'sales' => $allN - $cxN, 'cxfree' => $cxfN]]);
        }
        case 'wa.unans_export': {   // ⬇ the same list for Excel (up to 5,000 customers): name, number, last message, since when, who has the chat
            $emp = (int)($auth['employee_id'] ?? 0); $adm = wa_is_admin($pdo, $auth) && empty($_GET['mine']);
            [$uf, $ut] = wa_unans_range((string)($_GET['ud'] ?? '7'), (string)($_GET['uf'] ?? ''), (string)($_GET['ut'] ?? '')); [$uc, $up] = wa_unans_cond($uf, $ut); $w = [$uc]; $p = $up;
            $uw = (string)($_GET['uw'] ?? ''); if ($uw === 'now') { $w[] = 'c.last_in_at >= ?'; $p[] = date('Y-m-d H:i:s', time() - 86400); } elseif ($uw === 'past') { $w[] = 'c.last_in_at < ?'; $p[] = date('Y-m-d H:i:s', time() - 86400); }
                $uk = (string)($_GET['uk'] ?? ''); if ($uk === 'cx') $w[] = wa_unans_cx_sql(); elseif ($uk === 'sales') $w[] = 'NOT ' . wa_unans_cx_sql(); elseif ($uk === 'cxfree') $w[] = wa_unans_cxfree_sql();   // 🟣 complaints only / everything else
            if (!$adm) { $w[] = 'c.assigned_emp = ?'; $p[] = $emp > 0 ? $emp : -1; } else { $ue = (int)($_GET['ue'] ?? 0); if ($ue > 0) { $w[] = 'c.assigned_emp = ?'; $p[] = $ue; } elseif ($ue === -1) $w[] = 'c.assigned_emp = 0'; }
            $q = $pdo->prepare("SELECT /*+ MAX_EXECUTION_TIME(25000) */ c.phone, c.name, c.assigned_emp, c.last_in_at, c.status, IF(" . wa_unans_cx_sql() . ", 1, 0) is_cx, (SELECT lm.body FROM wa_messages lm WHERE lm.phone = c.phone AND lm.dir = 'in' ORDER BY lm.id DESC LIMIT 1) body FROM wa_contacts c WHERE " . implode(' AND ', $w) . " ORDER BY c.last_in_at DESC LIMIT " . (($__lim = (int)($_GET['limit'] ?? 0)) > 0 ? min(1000, $__lim) : 5000)); $q->execute($p);
            $names = employee_names_by_id($pdo); $out = []; $__ur = $q->fetchAll();
            $__tk = wa_unans_tickets($pdo, array_map(function ($r) { return (int)$r['is_cx'] === 1 ? (string)$r['phone'] : ''; }, $__ur), $names);   // 🟣 which ticket, and who is handling it
            foreach ($__ur as $r) { $ts = strtotime((string)$r['last_in_at']); $h = (int)floor((time() - $ts) / 3600); $tk = $__tk[(string)$r['phone']] ?? null;
                $out[] = ['name' => (string)$r['name'], 'phone' => (string)$r['phone'], 'last_message' => mb_substr(preg_replace('/\s+/', ' ', (string)$r['body']), 0, 300), 'wrote_at' => (string)$r['last_in_at'], 'waiting' => $h >= 48 ? floor($h / 24) . ' days' : $h . ' hours', 'can_reply' => $ts >= time() - 86400 ? 'Yes - normal reply' : 'No - template only', 'with' => (int)$r['assigned_emp'] ? ($names[(int)$r['assigned_emp']] ?? '') : 'Nobody', 'chat' => (string)$r['status'], 'kind' => (int)$r['is_cx'] === 1 ? 'Complaint' : 'Sales',
                    'ticket' => $tk ? $tk['code'] : '', 'ticket_id' => $tk ? $tk['id'] : 0, 'ticket_owner' => $tk ? ($tk['owner'] !== '' ? $tk['owner'] : 'Nobody') : '', 'ticket_days' => $tk ? $tk['days'] : 0, 'ticket_more' => $tk ? $tk['more'] : 0]; }
            json_response(['rows' => $out]);
        }
        case 'wa.people': {   // salespeople with today's presence + open chats; the first "best" one is the recommendation (a salesperson gets the short list for "Transfer to")
            if (function_exists('wa_more_tables')) wa_more_tables($pdo);
            $pk = wa_key($_GET['phone'] ?? ''); $pc = $pk !== '' ? wa_contact($pdo, $pk) : null;   // for one chat: the people of the number the customer last used come first
            $pp = wa_people($pdo, $pc ? (int)$pc['last_number_id'] : 0);
            if (!empty($_GET['all']) && wa_is_admin($pdo, $auth)) $pp = array_merge($pp, wa_people_others($pdo, array_column($pp, 'emp_id')));   // the header Assign search: every employee, not only sales
            if (!wa_is_admin($pdo, $auth)) $pp = array_map(fn($x) => ['emp_id' => $x['emp_id'], 'name' => $x['name'], 'present' => $x['present'], 'full' => $x['full']], $pp);
            json_response(['people' => $pp, 'max_open' => function_exists('wa_team_cfg') ? wa_team_cfg($pdo)['max_open'] : WA_MAX_OPEN]);
        }
        case 'wa.transfer': {   // the person who holds a chat hands it to a colleague (an admin can move any chat)
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $in = json_input(); $key = wa_key($in['phone'] ?? ''); $to = (int)($in['emp_id'] ?? 0); $me = (int)($auth['employee_id'] ?? 0);
            $c = $key !== '' ? wa_contact($pdo, $key) : null; if (!$c) json_response(['error' => 'Chat not found.'], 404);
            if (!wa_is_admin($pdo, $auth) && (int)$c['assigned_emp'] !== $me) json_response(['error' => 'Only the person who holds this chat can transfer it.'], 403);
            $ids = array_column(wa_people($pdo), 'emp_id'); if (!in_array($to, $ids, true)) json_response(['error' => 'Pick a salesperson from the list.'], 422);
            if ($to === (int)$c['assigned_emp']) json_response(['error' => 'The chat is already with this person.'], 422);
            wa_assign_to($pdo, $key, $to, $me, 'transfer'); json_response(['ok' => true]);
        }
        case 'wa.bulk_ordered': {   // ☑ which of these chats already ordered (the bulk-send safety): returns their phones
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $adm = wa_is_admin($pdo, $auth); $me = (int)($auth['employee_id'] ?? 0); if (!$adm && $me <= 0) json_response(['error' => 'Only an admin can bulk send.'], 403);
            $in = json_input(); $phones = array_slice(array_values(array_unique(array_filter(array_map(fn($p) => wa_key($p), (array)($in['phones'] ?? []))))), 0, 3000); $out = [];
            if (!$adm) { $own = []; foreach (array_chunk($phones, 400) as $ch) { $q = $pdo->prepare("SELECT phone FROM wa_contacts WHERE assigned_emp = ? AND phone IN (" . implode(',', array_fill(0, count($ch), '?')) . ")"); $q->execute(array_merge([$me], $ch)); foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $ph) $own[] = (string)$ph; } $phones = $own; }   // a salesperson: only the chats they hold (History bulk send)
            foreach (array_chunk($phones, 400) as $ch) { try { $q = $pdo->prepare("SELECT phone FROM wa_cust WHERE n > 0 AND phone IN (" . implode(',', array_fill(0, count($ch), '?')) . ")"); $q->execute($ch); foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $ph) $out[(string)$ph] = 1; } catch (Throwable $e) { } }
            $oq = []; foreach (array_chunk($phones, 400) as $ch) { try { $q = $pdo->prepare("SELECT phone, optout, (cx_id > 0 OR tag = 'complaint') AS cx FROM wa_contacts WHERE (optout = 1 OR cx_id > 0 OR tag = 'complaint') AND phone IN (" . implode(',', array_fill(0, count($ch), '?')) . ")"); $q->execute($ch); foreach ($q->fetchAll() as $r) $oq[(string)$r['phone']] = ((int)$r['optout'] === 1 ? 'optout' : 'complaint'); } catch (Throwable $e) { } }
            json_response(['ok' => true, 'ordered' => array_keys($out), 'blocked' => $oq]);
        }
        case 'wa.bulk_number': {   // 📱 many chats → answer from ANOTHER of our numbers (e.g. the Second number has a payment problem → move them to Main). Admin only.
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            if (!wa_is_admin($pdo, $auth)) json_response(['error' => 'Only an admin can move chats to another number.'], 403);
            $in = json_input(); $nid = (int)($in['number_id'] ?? 0); $nq = $pdo->prepare("SELECT id, label, display FROM wa_numbers WHERE id = ?"); $nq->execute([$nid]); $nr = $nq->fetch(); if (!$nr) json_response(['error' => 'Pick one of your numbers.'], 422);
            $lab = trim((string)($nr['label'] ?: $nr['display']));
            $phones = array_slice(array_values(array_unique(array_filter(array_map(fn($p) => wa_key($p), (array)($in['phones'] ?? []))))), 0, 1500); if (!$phones) json_response(['error' => 'Select at least one chat.'], 422);
            $moved = 0; $same = 0; $up = $pdo->prepare("UPDATE wa_contacts SET last_number_id = ? WHERE phone = ? AND last_number_id <> ?");
            foreach ($phones as $key) { $c = wa_contact($pdo, $key); if (!$c) continue; if ((int)$c['last_number_id'] === $nid) { $same++; continue; } $up->execute([$nid, $key, $nid]); if ($up->rowCount() > 0) { $moved++; try { wa_event($pdo, $key, '📱 Moved to ' . $lab . ' by ' . ($auth['username'] ?? 'Admin') . ' — replies now go from it. The customer has not written to this number yet, so start with a pre-made message.'); } catch (Throwable $e) { } } }
            json_response(['ok' => true, 'moved' => $moved, 'same' => $same, 'number' => $lab]);
        }
        case 'wa.move_all': {   // 🚚 EVERY chat one person holds → another person (Admin/HR only). dry=1 only counts. History (messages) follows the phone number; the query ledger follows via wa_assign_to. Max 400 per call - the page repeats.
            wa_guard_admin($pdo, $auth); if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $in = json_input(); $from = (int)($in['from_emp'] ?? 0); $to = (int)($in['to_emp'] ?? 0); $me = (int)($auth['employee_id'] ?? 0);
            if ($from <= 0 || $to <= 0 || $from === $to) json_response(['error' => 'Pick two different people.'], 422);
            $nm = employee_names_by_id($pdo);
            $cq = $pdo->prepare("SELECT COUNT(*) FROM wa_contacts WHERE assigned_emp = ?"); $cq->execute([$from]); $left = (int)$cq->fetchColumn();
            if (!empty($in['dry'])) json_response(['ok' => true, 'dry' => true, 'chats' => $left, 'from' => $nm[$from] ?? '', 'to' => $nm[$to] ?? '']);
            $q = $pdo->prepare("SELECT phone FROM wa_contacts WHERE assigned_emp = ? ORDER BY phone LIMIT 400"); $q->execute([$from]); $moved = 0; $skipped = 0;
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $key) { try { wa_assign_to($pdo, (string)$key, $to, $me, 'manual'); $moved++; } catch (Throwable $e) { $skipped++; } }
            $cq->execute([$from]); $now = (int)$cq->fetchColumn();
            json_response(['ok' => true, 'moved' => $moved, 'skipped' => $skipped, 'left' => $now, 'from' => $nm[$from] ?? '', 'to' => $nm[$to] ?? '']);
        }
        case 'wa.bulk_assign': {   // ☑ many chats at once → one person. Admin: any chat. A salesperson: only the chats they hold (same rule as Transfer). Max 1500 per call.
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $in = json_input(); $to = (int)($in['emp_id'] ?? 0); $me = (int)($auth['employee_id'] ?? 0); $adm = wa_is_admin($pdo, $auth);
            $ids = array_column(wa_people($pdo), 'emp_id'); if ($adm) $ids = array_merge($ids, array_column(wa_people_others($pdo, $ids), 'emp_id'));
            if (!in_array($to, array_map('intval', $ids), true)) json_response(['error' => 'Pick a person from the list.'], 422);
            $phones = array_slice(array_values(array_unique(array_filter(array_map(fn($p) => wa_key($p), (array)($in['phones'] ?? []))))), 0, 1500); if (!$phones) json_response(['error' => 'Select at least one chat.'], 422);
            $moved = 0; $skipped = []; $nm = employee_names_by_id($pdo);
            foreach ($phones as $key) {
                $c = wa_contact($pdo, $key); if (!$c) { $skipped[] = ['phone' => $key, 'why' => 'chat not found']; continue; }
                if (!$adm && (int)$c['assigned_emp'] !== $me) { $skipped[] = ['phone' => $key, 'why' => 'not your chat']; continue; }
                if ((int)$c['assigned_emp'] === $to) { $skipped[] = ['phone' => $key, 'why' => 'already with ' . ($nm[$to] ?? 'them')]; continue; }
                try { wa_assign_to($pdo, $key, $to, $me, $adm ? 'manual' : 'transfer'); $moved++; } catch (Throwable $e) { $skipped[] = ['phone' => $key, 'why' => 'could not move']; }
            }
            json_response(['ok' => true, 'moved' => $moved, 'skipped' => array_slice($skipped, 0, 30), 'skipped_n' => count($skipped), 'to' => $nm[$to] ?? '']);
        }
        case 'wa.notices': {   // 🔔 my own unseen notices (someone took my chat): only the logged-in person's, last 3 days
            $me = (int)($auth['employee_id'] ?? 0); if ($me <= 0 || !wa_notice_table($pdo)) json_response(['notices' => []]);
            $q = $pdo->prepare("SELECT id, by_emp, phone, cname, kind, at FROM wa_notices WHERE to_emp = ? AND seen = 0 AND at >= ? ORDER BY id DESC LIMIT 20"); $q->execute([$me, date('Y-m-d H:i:s', time() - 3 * 86400)]); $nm = employee_names_by_id($pdo);
            json_response(['notices' => array_map(fn($r) => ['id' => (int)$r['id'], 'by' => (string)($nm[(int)$r['by_emp']] ?? 'Someone'), 'phone' => (string)$r['phone'], 'name' => (string)$r['cname'], 'kind' => (string)$r['kind'], 'at' => (string)$r['at']], $q->fetchAll())]);
        }
        case 'wa.notice_seen': {
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405); $me = (int)($auth['employee_id'] ?? 0); if ($me <= 0 || !wa_notice_table($pdo)) json_response(['ok' => true]);
            $in = json_input(); $ids = array_values(array_filter(array_map('intval', (array)($in['ids'] ?? [])))); if (!empty($in['all'])) $pdo->prepare("UPDATE wa_notices SET seen = 1 WHERE to_emp = ?")->execute([$me]);
            elseif ($ids) $pdo->prepare("UPDATE wa_notices SET seen = 1 WHERE to_emp = ? AND id IN (" . implode(',', $ids) . ")")->execute([$me]);
            json_response(['ok' => true]);
        }
        case 'wa.takeover': {   // a manager (or admin) takes a chat from whoever has it — at any time, no waiting rule. The salesperson's app locks that chat at once.
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            if (!wa_can_takeover($pdo, $auth)) json_response(['error' => 'You are not allowed to take over chats. Ask the admin (Team & rules → Taking over chats).'], 403);
            $me = (int)($auth['employee_id'] ?? 0); if ($me <= 0) json_response(['error' => 'Your login has no employee profile.'], 422);
            $key = wa_key(json_input()['phone'] ?? ''); $c = $key !== '' ? wa_contact($pdo, $key) : null; if (!$c) json_response(['error' => 'Chat not found.'], 404);
            if (!wa_is_admin($pdo, $auth) && ((int)($c['cx_id'] ?? 0) > 0 || (string)($c['tag'] ?? '') === 'complaint')) json_response(['error' => 'This is a complaint chat — it stays with its person. Ask the admin.'], 409);
            $from = (int)$c['assigned_emp']; if ($from === $me) json_response(['ok' => true, 'already' => true]);
            if (function_exists('wag_bot_block_msg') && ($__bm = wag_bot_block_msg($pdo, $c)) !== '') json_response(['error' => $__bm, 'bot_lock' => 1], 423);   // 🤖 the bot is answering
            if (!wa_is_admin($pdo, $auth) && function_exists('wag_mkt_gate_msg') && ($__gm = wag_mkt_gate_msg($pdo, $me, $c)) !== '') json_response(['error' => $__gm, 'gate' => 1], 423);   // 🏪 performance gate
            wa_assign_to($pdo, $key, $me, $me, 'takeover');
            $nm = employee_names_by_id($pdo); $who = $nm[$me] ?? 'Manager'; $was = $from > 0 ? ($nm[$from] ?? 'someone') : '';
            wa_event($pdo, $key, '🔄 ' . $who . ' took over this chat' . ($was !== '' ? ' from ' . $was : ''));
            if ($from > 0 && function_exists('ct_push')) { try { ct_push($pdo, [$from], 'Chat taken over', $who . ' took over ' . ((string)$c['name'] !== '' ? (string)$c['name'] : '+91 ' . $key) . '.', '/my_chats.html', 'wa-to-' . $key); } catch (Throwable $e) { } }
            json_response(['ok' => true, 'from' => $was]);
        }
        case 'wa.to_get': case 'wa.to_save': {   // who may NOT take over chats (everyone else in Sales may)  [Admin / HR]
            wa_guard_admin($pdo, $auth);
            if ($__wa === 'wa.to_save') { if (!$isPost) json_response(['error' => 'Method not allowed.'], 405); $in0 = json_input(); $ids = array_values(array_unique(array_filter(array_map('intval', (array)($in0['blocked'] ?? []))))); $al = array_values(array_unique(array_filter(array_map('intval', (array)($in0['allowed'] ?? []))))); $md = (string)($in0['mode'] ?? 'all') === 'only' ? 'only' : 'all'; if (isset($in0['as_mode'])) { setting_set($pdo, 'wa_as_mode', (string)$in0['as_mode'] === 'only' ? 'only' : 'all'); setting_set($pdo, 'wa_as_allow', json_encode(array_values(array_unique(array_filter(array_map('intval', (array)($in0['as_allowed'] ?? []))))))); setting_set($pdo, 'wa_as_block', json_encode(array_values(array_unique(array_filter(array_map('intval', (array)($in0['as_blocked'] ?? []))))))); } setting_set($pdo, 'wa_to_block', json_encode($ids)); setting_set($pdo, 'wa_to_allow', json_encode($al)); setting_set($pdo, 'wa_to_mode', $md); json_response(['ok' => true, 'blocked' => $ids, 'allowed' => $al, 'mode' => $md]); }
            $nm = employee_names_by_id($pdo); $sales = []; foreach (wa_sales_ids($pdo) as $i) $sales[] = ['emp_id' => $i, 'name' => (string)($nm[$i] ?? ('#' . $i))];
            usort($sales, fn($a, $b) => strcmp($a['name'], $b['name'])); $asm = (string)setting_get($pdo, 'wa_as_mode', ''); json_response(['blocked' => wa_to_blocked($pdo), 'allowed' => wa_to_only($pdo), 'mode' => wa_to_mode($pdo), 'as_mode' => $asm === '' ? wa_to_mode($pdo) : $asm, 'as_allowed' => $asm === '' ? wa_to_only($pdo) : wa_as_set($pdo, 'wa_as_allow'), 'as_blocked' => $asm === '' ? wa_to_blocked($pdo) : wa_as_set($pdo, 'wa_as_block'), 'sales' => $sales]);
        }
        case 'wa.price_photo': {   // 💰 the customer price photo (made on the Price charts page: sizes + one column's price, no %)
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $in = json_input(); $key = wa_key($in['phone'] ?? ''); $c = $key !== '' ? wa_contact($pdo, $key) : null; if (!$c) json_response(['error' => 'Chat not found.'], 404);
            if (!wa_can_chat($pdo, $auth, $c)) json_response(['error' => 'This chat is assigned to someone else.'], 403);
            // 💰 the photo is drawn at the price level THIS chat has reached (the deepest column already quoted; 6.5% when nothing was quoted yet)
            $lv = function_exists('pc_chat_level') ? pc_chat_level($pdo, $key) : ['pct' => 6.5, 'quoted' => 0, 'ladder' => [], 'default' => true];
            $u = function_exists('pc_photo_url') ? pc_photo_url($pdo, (float)$lv['pct']) : ''; if ($u === '') json_response(['error' => 'The price photo cannot be made yet: fill the Price chart (it needs a ' . rtrim(rtrim(number_format((float)$lv['pct'], 2), '0'), '.') . '% column) on the Price charts page.'], 422);
            $lvTxt = rtrim(rtrim(number_format((float)$lv['pct'], 2), '0'), '.') . '%'; $why = $lv['default'] ? 'No discount was given in this chat yet, so it is the starting price (' . $lvTxt . ').' : 'This chat has already been quoted down to the ' . $lvTxt . ' price, so the sizes are shown at that price.';
            if (!empty($in['preview'])) json_response(['ok' => true, 'preview' => true, 'level' => $lvTxt, 'why' => $why, 'url' => $u]);
            // 🔒 owner's rule (10 Nov): the price chart is NEVER sent to a customer — not by a salesperson, not by the bot. The salesperson only SEES it (preview).
            json_response(['ok' => true, 'preview' => true, 'sent' => false, 'level' => $lvTxt, 'why' => $why, 'url' => $u, 'message' => 'The price chart is only for you to look at — it is never sent to the customer.']);
        }
        case 'wa.optin': {   // the "Opted in" switch: off = the customer is never messaged (same as the customer sending STOP)
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $in = json_input(); $key = wa_key($in['phone'] ?? ''); $c = $key !== '' ? wa_contact($pdo, $key) : null; if (!$c) json_response(['error' => 'Chat not found.'], 404);
            if (!wa_can_chat($pdo, $auth, $c)) json_response(['error' => 'This chat is assigned to someone else.'], 403);
            $out = empty($in['opted_in']) ? 1 : 0; $pdo->prepare("UPDATE wa_contacts SET optout = ?, camp_optout = ? WHERE phone = ?")->execute([$out, $out, $key]);
            wa_event($pdo, $key, $out ? 'Marked as opted out — no messages will be sent' : 'Opted back in'); json_response(['ok' => true, 'optout' => $out === 1]);
        }
        case 'wa.assign': {
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $in = json_input(); $key = wa_key($in['phone'] ?? ''); $emp = max(0, (int)($in['emp_id'] ?? 0)); $c0 = $key ? wa_contact($pdo, $key) : null;
            if (!$c0) json_response(['error' => 'Chat not found.'], 404);
            if ($emp > 0 && (int)$c0['assigned_emp'] <= 0 && wa_simple_ensure() && wsimp_is_reserved($pdo, $key)) json_response(['error' => '🤖 The bot is selling in this chat (Sales lane). It comes back to the team by itself the moment a person is needed.', 'bot_lane' => 1], 423);
            // 🪜 Rank ladder (owner, 1 Dec): a salesperson taking a NEW unassigned chat for himself waits for his turn (best ratios of today first). Giving a chat to somebody else by hand is not touched.
            if (!wa_is_admin($pdo, $auth) && $emp > 0 && $emp === (int)($auth['employee_id'] ?? 0) && (int)$c0['assigned_emp'] <= 0) { try { if (!function_exists('wql_block_msg') && is_file(__DIR__ . '/wq_ladder.php')) require_once __DIR__ . '/wq_ladder.php';
                $__lm = function_exists('wql_block_msg') ? wql_block_msg($pdo, $emp, !empty($c0['last_in_at']) ? time() - (int)strtotime((string)$c0['last_in_at']) : 9999) : ''; } catch (Throwable $e) { $__lm = ''; }
                if ($__lm !== '') json_response(['error' => $__lm, 'ladder' => 1], 409); }
            if (!wa_is_admin($pdo, $auth) && $emp > 0 && wa_can_assign($pdo, $auth) && !((int)($c0['cx_id'] ?? 0) > 0)) { if (!isset(employee_names_by_id($pdo)[$emp])) json_response(['error' => 'That person was not found.'], 422); wa_assign_to($pdo, $key, $emp, (int)($auth['employee_id'] ?? 0), 'manual'); json_response(['ok' => true]); }   // 👤 the people who may ASSIGN give any chat to anybody (no Take over needed)
            if (!wa_is_admin($pdo, $auth)) {   // a salesperson may only take an unassigned chat for themselves ("Take it")
                $me = (int)($auth['employee_id'] ?? 0);
                if ($me <= 0 || $emp !== $me) json_response(['error' => 'Only an admin can assign a chat to someone else. Use Transfer for your own chats.'], 403);
                if ((int)$c0['assigned_emp'] > 0) json_response(['error' => 'This chat is already with ' . (employee_names_by_id($pdo)[(int)$c0['assigned_emp']] ?? 'someone') . '.'], 409);
                if (wa_query_mode($pdo) === 'aa' && (string)setting_get($pdo, 'wq_aa_req_take', '0') !== '1' && !wa_is_open_chat($pdo, $key) && !wa_aa_fresh_free($pdo, $key)) json_response(['error' => '🔒 Auto assign is on: the system gives the queries one by one. Taking a chat yourself (Take it) is closed for salespeople (owner\'s rule). Wait for your next query.'], 409);   // owner, 1 Dec 2026: the same rule as Requests
                if (function_exists('wag_bot_block_msg') && ($__bm = wag_bot_block_msg($pdo, $c0)) !== '') json_response(['error' => $__bm, 'bot_lock' => 1], 423);
                if (function_exists('wag_mkt_gate_msg') && ($__gm = wag_mkt_gate_msg($pdo, $me, $c0)) !== '') json_response(['error' => $__gm, 'gate' => 1], 423);
                wa_assign_to($pdo, $key, $me, $me, 'take'); json_response(['ok' => true]);
            }
            if ($emp > 0 && !isset(employee_names_by_id($pdo)[$emp])) json_response(['error' => 'That person was not found.'], 422);
            wa_assign_to($pdo, $key, $emp, (int)($auth['employee_id'] ?? 0), !empty($in['auto']) ? 'auto' : 'manual');
            json_response(['ok' => true]);
        }
        case 'wa.close': case 'wa.reopen': {
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $key = wa_key(json_input()['phone'] ?? ''); $c = $key !== '' ? wa_contact($pdo, $key) : null; if (!$c) json_response(['error' => 'Chat not found.'], 404);
            $__boss = wa_boss_ok($pdo, $auth);   // ✅ owner (3 Dec 2026): a Sales Head may resolve / re-open any salesperson's chat from 👥 Team (not a complaint chat — that is Customer Care's)
            if (!wa_can_chat($pdo, $auth, $c) && !($__boss && (int)($c['cx_id'] ?? 0) === 0 && (string)($c['tag'] ?? '') !== 'complaint')) json_response(['error' => 'This chat is assigned to someone else.'], 403);
            $nm0 = employee_names_by_id($pdo)[(int)($auth['employee_id'] ?? 0)] ?? 'Admin';
            if ($__wa === 'wa.close' && empty(json_input()['quick']) && function_exists('wag_close_guard') && ($why = wag_close_guard($pdo, $auth, $c)) !== '') json_response(['error' => $why, 'need_result' => true], 422);   // every chat ends with a result
            if ($__wa === 'wa.close') {
                // owner (25 Nov): the person who RESOLVES a chat gets it back when the customer writes again. A chat nobody held (resolved straight from Requests by a salesperson) is therefore kept under that
                // salesperson's name while it sleeps in History — it used to come back into Requests and go to somebody else. Not for Admin / HR (they clean lists) and not for complaint chats.
                $__me = (int)($auth['employee_id'] ?? 0); $__keep = false;
                try { $__keep = $__me > 0 && (int)($c['assigned_emp'] ?? 0) === 0 && (int)($c['cx_id'] ?? 0) === 0 && (string)($c['tag'] ?? '') !== 'complaint' && !wa_is_admin($pdo, $auth) && in_array($__me, wa_sales_ids($pdo), true); } catch (Throwable $e) { $__keep = false; }
                if ($__keep) $pdo->prepare("UPDATE wa_contacts SET status = 'closed', closed_at = ?, assigned_emp = ?, assigned_at = ?, state = 'human' WHERE phone = ? AND assigned_emp = 0")->execute([date('Y-m-d H:i:s'), $__me, date('Y-m-d H:i:s'), $key]);
                else $pdo->prepare("UPDATE wa_contacts SET status = 'closed', closed_at = ? WHERE phone = ?")->execute([date('Y-m-d H:i:s'), $key]);
                wa_event($pdo, $key, 'Resolved by ' . $nm0 . ($__keep ? ' — if the customer writes again, the chat comes back to ' . $nm0 : ''));
                // ✅ owner (3 Dec 2026): Admin / Sales Head resolving a SALESPERSON's chat takes today's query off that person's count (fresh or campaign; not when it ended in an order)
                $__h = (int)($c['assigned_emp'] ?? 0);
                if ($__boss && $__h > 0 && $__h !== $__me && (int)($c['cx_id'] ?? 0) === 0 && function_exists('wag_q_resolve_minus') && ($__k = wag_q_resolve_minus($pdo, $key, $__h, $__me)) !== '')
                    wa_event($pdo, $key, '➖ Today\'s ' . ($__k === 'camp' ? 'campaign ' : '') . 'query taken off ' . (employee_names_by_id($pdo)[$__h] ?? 'the salesperson') . '\'s count (resolved by ' . $nm0 . '). Re-open gives it back.');
            }
            else { $pdo->prepare("UPDATE wa_contacts SET status = 'open', closed_at = NULL WHERE phone = ?")->execute([$key]); wa_event($pdo, $key, 'Re-opened by ' . $nm0);
                if (function_exists('wag_q_resolve_back') && wag_q_resolve_back($pdo, $key) > 0) wa_event($pdo, $key, '➕ The query is back in ' . (employee_names_by_id($pdo)[(int)($c['assigned_emp'] ?? 0)] ?? 'the salesperson') . '\'s count (re-opened).'); }
            json_response(['ok' => true]);
        }
        case 'wa.tag': {   // Claude's tag + summary for one chat (re-reads only when something new arrived, unless force)
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405);
            $in = json_input(); $key = wa_key($in['phone'] ?? ''); $c = $key !== '' ? wa_contact($pdo, $key) : null; if (!$c) json_response(['error' => 'Chat not found.'], 404);
            if (!wa_can_chat($pdo, $auth, $c)) json_response(['error' => 'This chat is assigned to someone else.'], 403);
            ignore_user_abort(true);
            [$ok, $r] = wa_tag_contact($pdo, $c, !empty($in['force']));
            if (!$ok) json_response(['error' => (string)$r], 502);
            json_response(['ok' => true, 'tag' => $r['tag'], 'tag_label' => WA_TAGS[$r['tag']] ?? '', 'summary' => $r['summary'], 'fresh' => $r['fresh']]);
        }
        case 'wa.img_link': {   // the web address of a photo that was sent BY LINK (collage / product card): so the chat can open it
            $k = preg_replace('/[^a-z0-9:]/i', '', (string)($_GET['id'] ?? '')); $k = preg_replace('/^link:/', '', $k); $u = '';
            try { $q = $pdo->prepare("SELECT url FROM wa_img_links WHERE k = ?"); $q->execute([$k]); $u = (string)$q->fetchColumn(); } catch (Throwable $e) { }
            json_response(['ok' => $u !== '', 'url' => $u]);
        }
        case 'wa.media': {
            $id = preg_replace('/[^0-9]/', '', (string)($_GET['id'] ?? '')); if ($id === '') json_response(['error' => 'No media id.'], 422);
            // a library photo keeps the same Meta id for 25 days and goes to many customers: allowed when ANY chat that has it is yours (not just the first one found)
            $q = $pdo->prepare("SELECT DISTINCT phone FROM wa_messages WHERE media_id = ? LIMIT 50"); $q->execute([$id]); $phs = $q->fetchAll(PDO::FETCH_COLUMN); if (!$phs) json_response(['error' => 'Media not found.'], 404);
            $okc = false; foreach ($phs as $ph0) { $c = wa_contact($pdo, (string)$ph0); if ($c && wa_can_watch($pdo, $auth, $c) && !wa_req_locked($pdo, $auth, $c)) { $okc = true; break; } }   // 🔒 a Requests chat's photos open only after Take over
            if (!$okc) $okc = cx_can_media($pdo, $auth, $phs);   // 🎫 the Complaint team sees the customer's photos / videos of a ticket
            if (!$okc) foreach ($phs as $ph0) { $c0 = wa_contact($pdo, (string)$ph0); if ($c0 && wa_req_peek($pdo, $c0) !== '' && !wa_req_locked($pdo, $auth, $c0)) { $okc = true; break; } }   // 🙋 a Requests chat being read before Take over
            if (!$okc) json_response(['error' => 'This chat is assigned to someone else.'], 403);
            @set_time_limit(300); [$path, $mime, $err] = wa_mcache_get($pdo, $id); if ($path === '') json_response(['error' => $err], 502);
            wa_mcache_send($path, $mime); exit;   // ⚡ from our own server (cached), with byte ranges so phones can play / seek videos at once
        }
        default: json_response(['error' => 'Unknown WhatsApp action.'], 404);
    }
}
}
