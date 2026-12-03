<?php
// 🖐 The SHORT lineup (owner, 3 Dec 2026: "whoever answers stays 5 days in the lineup, everybody else is in the 7-Day Round"): setting wl_max_days = 5.
// Only the steps of the first 5 days are planned; a customer comes in at his message, comes in AGAIN only with a message after he left; the later steps are cancelled and he leaves a day after his last message. In-memory database.
date_default_timezone_set('Asia/Kolkata');
$src = file_get_contents(__DIR__ . '/../empmanagment/wa_line.php');
foreach (['wl_ist', 'wl_ist_at', 'wl_days', 'wl_steps', 'wl_gap', 'wl_gap_sum', 'wl_key', 'wln_pref_key', 'wl_ordered_after', 'wl_max_days', 'wl_last_step', 'wl_quiet'] as $f) { if (!preg_match('/\nfunction ' . $f . '\([^\n]*\n/', $src, $m)) { echo "FAIL cannot find $f\n"; exit(1); } eval($m[0]); }
foreach (['wl_due_ts', 'wl_orders_since', 'wln_plan', 'wl_enroll_short', 'wl_short_close'] as $f) { if (!preg_match('/\nfunction ' . $f . '\(.*?\n\}\n/s', $src, $m)) { echo "FAIL cannot find $f\n"; exit(1); } eval($m[0]); }
$S = ['wl_max_days' => '5']; function setting_get($p, $k, $d = '') { global $S; return $S[$k] ?? $d; } function setting_set($p, $k, $v) { global $S; $S[$k] = (string)$v; }
function wl_cfg($pdo) { return ['from' => 0, 'to' => 24]; } function wl_classify($t, $b) { return $b ? 'reorder' : 'general'; }
wl_days([1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5, 6 => 7, 7 => 9, 8 => 12, 9 => 16, 10 => 21, 11 => 35, 12 => 60]);
$pdo = new PDO('sqlite::memory:'); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo->exec("CREATE TABLE wa_line_cust (phone TEXT PRIMARY KEY, topic TEXT, anchor_at TEXT, status TEXT DEFAULT 'active', left_why TEXT DEFAULT '', switches INT DEFAULT 0, recheck_at TEXT, created_at TEXT)");
$pdo->exec("CREATE TABLE wa_line_plan (id INTEGER PRIMARY KEY AUTOINCREMENT, phone TEXT, topic TEXT, step INT, tpl_key TEXT, tpl_id INT DEFAULT 0, due_at TEXT, status TEXT DEFAULT 'planned', why TEXT DEFAULT '', sent_at TEXT, wamid TEXT DEFAULT '')");
$pdo->exec("CREATE TABLE wa_contacts (phone TEXT, last_in_at TEXT, optout INT DEFAULT 0, camp_optout INT DEFAULT 0)");
$pdo->exec("CREATE TABLE wa_messages (id INTEGER PRIMARY KEY AUTOINCREMENT, phone TEXT, dir TEXT, ts TEXT, mtype TEXT, body TEXT)");
$pdo->exec("CREATE TABLE wa_cust (phone TEXT, n INT)"); $pdo->exec("CREATE TABLE shop_orders (phone TEXT, created_at TEXT, tags TEXT)");
$now = time(); $d = function ($days) use ($now) { return date('Y-m-d H:i:s', $now - (int)round($days * 86400)); };
$fail = 0; $chk = function ($name, $c) use (&$fail) { if (!$c) { echo "FAIL $name\n"; $fail++; } };
$cust = function ($ph, $status, $why, $created) use ($pdo, $d) { $pdo->prepare("INSERT INTO wa_line_cust (phone, topic, anchor_at, status, left_why, created_at) VALUES (?, 'general', ?, ?, ?, ?)")->execute([$ph, $d($created), $status, $why, $d($created)]); };
$msg = function ($ph, $days) use ($pdo, $d) { $pdo->prepare("INSERT INTO wa_messages (phone, dir, ts, mtype, body) VALUES (?, 'in', ?, 'text', 'price kya hai')")->execute([$ph, $d($days)]); $pdo->prepare("DELETE FROM wa_contacts WHERE phone = ?")->execute([$ph]);
    $pdo->prepare("INSERT INTO wa_contacts (phone, last_in_at) SELECT ?, MAX(ts) FROM wa_messages WHERE phone = ?")->execute([$ph, $ph]); };
$sentRow = function ($ph, $step, $days) use ($pdo, $d) { $pdo->prepare("INSERT INTO wa_line_plan (phone, topic, step, tpl_key, due_at, status, sent_at) VALUES (?, 'general', ?, 'k', ?, 'sent', ?)")->execute([$ph, $step, $d($days), $d($days)]); };
$planned = function ($ph, $step) use ($pdo, $d) { $pdo->prepare("INSERT INTO wa_line_plan (phone, topic, step, tpl_key, due_at) VALUES (?, 'general', ?, 'k', ?)")->execute([$ph, $step, $d(-1)]); };
$ord = function ($ph, $days) use ($pdo, $d) { $pdo->prepare("INSERT INTO shop_orders (phone, created_at, tags) VALUES (?, ?, '')")->execute([$ph, $d($days)]); };
$st = function ($ph) use ($pdo) { $q = $pdo->prepare("SELECT status FROM wa_line_cust WHERE phone = ?"); $q->execute([$ph]); return (string)$q->fetchColumn(); };
$steps = function ($ph) use ($pdo) { $q = $pdo->prepare("SELECT step FROM wa_line_plan WHERE phone = ? AND status = 'planned' ORDER BY step"); $q->execute([$ph]); return implode(',', $q->fetchAll(PDO::FETCH_COLUMN)); };

// --- the last step
$chk('the short lineup ends at step 5', wl_last_step($pdo) === 5);
wl_max_days($pdo, 0); $chk('off = all 12 steps', wl_last_step($pdo) === 12); wl_max_days($pdo, 5);

// --- enrolment
$msg('9000000001', 1);                                                       // A: new, wrote yesterday -> in, 5 steps
$cust('9000000002', 'active', '', 2); $msg('9000000002', 1);                 // B: active now -> untouched
$cust('9000000003', 'done', '5 days over', 9); $sentRow('9000000003', 5, 4); $msg('9000000003', 6);   // C: left; his last message is BEFORE our last lineup message -> stays out
$pdo->exec("UPDATE wa_contacts SET last_in_at = '" . $d(4.5) . "' WHERE phone = '9000000003'");        //    (he is in the 5-day list of contacts, but wrote nothing after our message)
$cust('9000000004', 'done', '5 days over', 9); $sentRow('9000000004', 5, 4); $msg('9000000004', 0.5); $planned('9000000004', 8);   // D: left, wrote AFTER our last message -> comes in again, his old later step is removed
$cust('9000000005', 'done', 'complaint', 9); $msg('9000000005', 0.5);        // E: complaint -> out
$cust('9000000006', 'done', 'ordered', 6); $ord('9000000006', 3); $msg('9000000006', 1);   // F: ordered 3 days ago, wrote 1 day ago (tracking) -> out
$msg('9000000007', 8);                                                       // G: wrote 8 days ago, never in the lineup -> not in the 5 days -> out (the Round has him)
$msg('9000000008', 2); $ord('9000000008', 1);                                // H: wrote, then ordered -> out
$n = wl_enroll_short($pdo, $now - 40 * 86400, $now);
$chk('2 customers come in (' . $n . ')', $n === 2);
$chk('A is active with steps 1-5 (' . $steps('9000000001') . ')', $st('9000000001') === 'active' && $steps('9000000001') === '1,2,3,4,5');
$chk('B is untouched', $st('9000000002') === 'active' && $steps('9000000002') === '');
$chk('C stays out', $st('9000000003') === 'done');
$chk('D is in again with steps 1-5 only (' . $steps('9000000004') . ')', $st('9000000004') === 'active' && $steps('9000000004') === '1,2,3,4,5');
$a4 = (int)strtotime((string)$pdo->query("SELECT anchor_at FROM wa_line_cust WHERE phone = '9000000004'")->fetchColumn()); $chk('D starts at his NEW message', abs($a4 - ($now - 43200)) < 120);
$chk('E, F, G, H stay out', $st('9000000005') === 'done' && $st('9000000006') === 'done' && $st('9000000007') === '' && $st('9000000008') === '');
$chk('a second round brings nobody in again', wl_enroll_short($pdo, $now - 40 * 86400, $now) === 0);

// --- closing
$cust('9000000011', 'active', '', 20); $sentRow('9000000011', 7, 2); $planned('9000000011', 8); $planned('9000000011', 9);   // on step 8 of the old ladder, last message 2 days ago -> the steps are cancelled, he leaves
$cust('9000000012', 'active', '', 20); $sentRow('9000000012', 7, 0.3); $planned('9000000012', 8);                           // last message 7 hours ago -> the step is cancelled, he leaves tomorrow
$cust('9000000013', 'active', '', 3); $sentRow('9000000013', 2, 0.5); $planned('9000000013', 3);                            // inside his 5 days -> stays
$cust('9000000014', 'replied', '', 12);                                                                                    // answered, his message is 12 days old -> leaves
$cust('9000000015', 'replied', '', 3);                                                                                     // answered 3 days ago -> stays for the re-read
$o = wl_short_close($pdo, $now);
$chk('the later steps are cancelled (' . $o['cancelled'] . ')', $o['cancelled'] === 3 && $steps('9000000011') === '' && $steps('9000000012') === '');
$chk('the one whose last message is 2 days old leaves', $st('9000000011') === 'done' && (string)$pdo->query("SELECT left_why FROM wa_line_cust WHERE phone = '9000000011'")->fetchColumn() === '5 days over');
$chk('the one who got a message today stays one more day', $st('9000000012') === 'active');
$chk('inside the 5 days: stays with his step', $st('9000000013') === 'active' && $steps('9000000013') === '3');
$chk('the fresh ones (A, D) stay', $st('9000000001') === 'active' && $st('9000000004') === 'active');
$chk('old answer leaves, new answer stays', $st('9000000014') === 'done' && $st('9000000015') === 'replied');
$chk('not again within 3 minutes', wl_short_close($pdo, $now + 60) === ['cancelled' => 0, 'left' => 0, 'left_replied' => 0]);
// switched off: nothing happens
wl_max_days($pdo, 0); $S['wl_short_at'] = '0'; $chk('off: closes nothing', array_sum(wl_short_close($pdo, $now + 600)) === 0); $chk('off: enrols nothing', wl_enroll_short($pdo, $now - 40 * 86400, $now) === 0);
echo $fail ? "line short FAILED ($fail)\n" : "line short ok\n"; exit($fail ? 1 : 0);
