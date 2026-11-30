<?php
/**
 * 🎁 FLYER FREE 20 ml (owner 29 Nov): the printed ₹500 flyers are all the same, so the customer's WhatsApp number is the "code".
 *  - At the counter one QR opens WhatsApp to the Store number with "FREE20". The bot answers with the customer's own code:
 *    first 2 letters of the WhatsApp name + last 4 digits of the number (RI-3210; -2, -3 … if taken). One number = one gift, ever.
 *  - Billing → "🎁 Flyer code": the cashier types it, scans ONE 20 ml bottle, a ₹0 bill is made, the bottle leaves stock, the code is used.
 *  - A code is good for 30 days (setting st_flyer_days).
 */
function sfl_tables(PDO $pdo): bool
{
    static $ok = null; if ($ok !== null) return $ok;
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS st_flyer_claim (id INT AUTO_INCREMENT PRIMARY KEY, phone VARCHAR(20) NOT NULL, name VARCHAR(120) NOT NULL DEFAULT '', code VARCHAR(16) NOT NULL,
        status VARCHAR(10) NOT NULL DEFAULT 'open', created_at DATETIME NOT NULL, used_at DATETIME NULL, bill_id INT NULL, UNIQUE KEY uq_sfl_code (code), UNIQUE KEY uq_sfl_phone (phone)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); $ok = true; }
    catch (Throwable $e) { error_log('sfl_tables: ' . $e->getMessage()); $ok = false; }
    return $ok;
}
function sfl_days(PDO $pdo): int { return max(1, (int)(function_exists('setting_get') ? setting_get($pdo, 'st_flyer_days', '30') : 30)); }
function sfl_is_ask(string $body): bool { return (bool)preg_match('/^\s*free\s*-?\s*20\b/iu', $body); }
/** The claim of a phone (10 digits), making it the first time: [row, made_now]. */
function sfl_claim(PDO $pdo, string $phone, string $name): array
{
    $p = substr(preg_replace('/\D/', '', $phone), -10); if (strlen($p) !== 10 || !sfl_tables($pdo)) return [null, false];
    $q = $pdo->prepare("SELECT * FROM st_flyer_claim WHERE phone = ?"); $q->execute([$p]); $r = $q->fetch(); if ($r) return [$r, false];
    $l = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $name), 0, 2)); if (strlen($l) < 2) $l = str_pad($l, 2, 'X');
    $base = $l . '-' . substr($p, -4);
    for ($i = 1; $i < 30; $i++) { $c = $i === 1 ? $base : $base . '-' . $i;
        try { $pdo->prepare("INSERT INTO st_flyer_claim (phone, name, code, status, created_at) VALUES (?, ?, ?, 'open', ?)")->execute([$p, mb_substr($name, 0, 120), $c, date('Y-m-d H:i:s')]);
            $q->execute([$p]); return [$q->fetch(), true]; }
        catch (PDOException $e) { $q->execute([$p]); $r = $q->fetch(); if ($r) return [$r, false]; }      // a code taken: the next number
    }
    return [null, false];
}
/** Billing check of a typed code: ['ok' => true, 'claim' => [...]] or ['ok' => false, 'error' => ...]. */
function sfl_check(PDO $pdo, string $code): array
{
    if (!sfl_tables($pdo)) return ['ok' => false, 'error' => 'Flyer codes are not available.'];
    $c = strtoupper(trim(preg_replace('/\s+/', '', $code))); if ($c === '') return ['ok' => false, 'error' => 'Type the flyer code (like RI-3210).'];
    $q = $pdo->prepare("SELECT * FROM st_flyer_claim WHERE code = ?"); $q->execute([$c]); $r = $q->fetch();
    if (!$r) return ['ok' => false, 'error' => 'Code ' . $c . ' was not found. The customer gets it by sending FREE20 on WhatsApp (the counter QR).'];
    if ((string)$r['status'] === 'used') return ['ok' => false, 'error' => 'Code ' . $c . ' is already used (' . date('d M, h:i A', strtotime((string)$r['used_at'])) . ').'];
    if (strtotime((string)$r['created_at']) < time() - sfl_days($pdo) * 86400) return ['ok' => false, 'error' => 'Code ' . $c . ' has expired (' . sfl_days($pdo) . ' days).'];
    return ['ok' => true, 'claim' => ['id' => (int)$r['id'], 'code' => (string)$r['code'], 'name' => (string)$r['name'], 'phone' => (string)$r['phone']]];
}
/** WhatsApp: the customer wrote FREE20 → the code (the 24-hour window is open, a plain text goes free). Returns true when handled. */
function sfl_on_msg(PDO $pdo, string $key, string $type, string $body, string $name): bool
{
    if ($type !== 'text' || !sfl_is_ask($body)) return false;
    [$r, $new] = sfl_claim($pdo, $key, $name); if (!$r) return false;
    $first = trim((string)preg_split('/\s+/u', trim($name))[0]); $hi = $first !== '' ? 'Hi ' . $first . '! ' : 'Hi! ';
    if ((string)$r['status'] === 'used') $text = $hi . "You have already taken your FREE 20 ml 🎁 Thank you for visiting TM Perfume House! 💛";
    elseif (strtotime((string)$r['created_at']) < time() - sfl_days($pdo) * 86400) $text = $hi . "Sorry, this flyer offer has ended for your number. Visit us for our latest offers! 💛";
    else $text = $hi . "🎁 Your FREE 20 ml perfume is ready!\n\nShow this code at the counter:\n*" . $r['code'] . "*\n\nOne time only · valid " . sfl_days($pdo) . " days\n— TM Perfume House";
    try { $num = sw_number($pdo); if (!$num) return true;
        [$cd, $d] = wa_api('POST', '/' . $num['phone_id'] . '/messages', ['messaging_product' => 'whatsapp', 'to' => sw_to($key), 'type' => 'text', 'text' => ['body' => $text, 'preview_url' => false]]); $w = (string)($d['messages'][0]['id'] ?? '');
        if ($cd >= 200 && $cd < 300 && $w !== '') $pdo->prepare("INSERT INTO st_wa_msg (wamid, phone, dir, mtype, body, status, who, emp_id, ts) VALUES (?, ?, 'out', 'text', ?, 'sent', 'bot', 0, ?)")->execute([$w, $key, $text, date('Y-m-d H:i:s')]);
        try { $pdo->prepare("INSERT IGNORE INTO st_wa_tag (phone, tag) VALUES (?, 'Flyer FREE20')")->execute([$key]); } catch (Throwable $e) { }
    } catch (Throwable $e) { error_log('sfl_on_msg: ' . $e->getMessage()); }
    return true;
}
/** Counts for the Billing card: made, used, open. */
function sfl_counts(PDO $pdo): array
{
    if (!sfl_tables($pdo)) return ['made' => 0, 'used' => 0];
    $r = $pdo->query("SELECT COUNT(*) made, COALESCE(SUM(status = 'used'), 0) used FROM st_flyer_claim")->fetch(); return ['made' => (int)$r['made'], 'used' => (int)$r['used']];
}

/* ⭐ GOOGLE REVIEW → FREE 10 ml (owner 30 Nov). The customer writes a Google review at the counter (the counter QR opens the Store's review page),
 * shows it on his phone; the cashier pastes a screenshot of it, the customer's number is the key: ONE free 10 ml per number, ever. A ₹0 bill for one 10 ml
 * bottle (barcode scanned → the bottle leaves stock), the screenshot is kept with the bill. */
function srg_tables(PDO $pdo): bool
{
    static $ok = null; if ($ok !== null) return $ok;
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS st_review_gift (id INT AUTO_INCREMENT PRIMARY KEY, phone VARCHAR(20) NOT NULL, name VARCHAR(120) NOT NULL DEFAULT '', gname VARCHAR(120) NOT NULL DEFAULT '',
        proof MEDIUMTEXT NULL, bill_id INT NOT NULL DEFAULT 0, by_name VARCHAR(120) NOT NULL DEFAULT '', created_at DATETIME NOT NULL, UNIQUE KEY uq_srg_phone (phone)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); $ok = true; }
    catch (Throwable $e) { error_log('srg_tables: ' . $e->getMessage()); $ok = false; }
    return $ok;
}
function srg_check(PDO $pdo, string $phone): array
{
    $p = substr(preg_replace('/\D/', '', $phone), -10); if (strlen($p) !== 10) return ['ok' => false, 'error' => 'Type the customer\'s 10-digit mobile number.'];
    if (!srg_tables($pdo)) return ['ok' => false, 'error' => 'Review gifts are not available.'];
    $q = $pdo->prepare("SELECT r.created_at, b.bill_no FROM st_review_gift r LEFT JOIN st_bills b ON b.bill_id = r.bill_id WHERE r.phone = ?"); $q->execute([$p]); $r = $q->fetch();
    if ($r) return ['ok' => false, 'error' => 'This number already got the Google review gift on ' . date('d M Y', strtotime((string)$r['created_at'])) . ($r['bill_no'] ? ' (' . $r['bill_no'] . ')' : '') . '. One per number.'];
    return ['ok' => true, 'phone' => $p];
}
function srg_counts(PDO $pdo): int { if (!srg_tables($pdo)) return 0; return (int)$pdo->query("SELECT COUNT(*) FROM st_review_gift")->fetchColumn(); }
