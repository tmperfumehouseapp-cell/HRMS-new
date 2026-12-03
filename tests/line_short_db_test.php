<?php
// 🖐 The SHORT lineup on the real engine (wa_line.php on an in-memory copy of its tables; wd_send is a stub): with wl_max_days = 5 a customer gets 5 steps, each one a UTILITY message (no paid price message), and leaves a day after the last one.
date_default_timezone_set('Asia/Kolkata');
class T extends PDO { public function exec($q) { $q = preg_replace('/\)\s*ENGINE=InnoDB[^;]*$/', ')', $q); $q = str_replace('BIGINT AUTO_INCREMENT PRIMARY KEY', 'INTEGER PRIMARY KEY AUTOINCREMENT', $q); $q = preg_replace('/,\s*KEY\s+\w+\s*\([^)]*\)/', '', $q); return parent::exec($q); } }
$pdo = new T('sqlite::memory:'); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
foreach (["CREATE TABLE wa_contacts (phone TEXT PRIMARY KEY, name TEXT DEFAULT '', last_in_at TEXT, optout INT DEFAULT 0, camp_optout INT DEFAULT 0, source TEXT DEFAULT 'query', tag TEXT DEFAULT '', cx_id INT DEFAULT 0)",
 "CREATE TABLE wa_messages (id INTEGER PRIMARY KEY AUTOINCREMENT, wamid TEXT DEFAULT '', phone TEXT, dir TEXT, mtype TEXT DEFAULT 'text', body TEXT, status TEXT DEFAULT 'received', who TEXT DEFAULT 'customer', ts TEXT, err_code INT DEFAULT 0)",
 "CREATE TABLE wa_cust (phone TEXT PRIMARY KEY, n INT DEFAULT 0, last_order TEXT)", "CREATE TABLE shop_orders (id INTEGER PRIMARY KEY AUTOINCREMENT, phone TEXT, created_at TEXT, total REAL, tags TEXT DEFAULT '')",
 "CREATE TABLE wa_templates (id INTEGER PRIMARY KEY AUTOINCREMENT, category TEXT DEFAULT 'UTILITY', relabelled_at TEXT)", "CREATE TABLE wa_tpl_waba (tpl_id INT, waba_id TEXT, status TEXT)",
 "CREATE TABLE wa_camp_items (id INTEGER PRIMARY KEY AUTOINCREMENT, camp_id INT DEFAULT 0, phone TEXT, status TEXT, last_status TEXT, sent_at TEXT)", "CREATE TABLE wa_fu_ev (phone TEXT, status TEXT, sent_at TEXT)", "CREATE TABLE wa_wj_ev (phone TEXT, status TEXT, sent_at TEXT)"] as $q) $pdo->exec($q);
$S = []; function setting_get($p, $k, $d = '') { global $S; return $S[$k] ?? $d; } function setting_set($p, $k, $v) { global $S; $S[$k] = (string)$v; }
$__t = time() + 19800; $S['wl_learn_day'] = gmdate('Y-m-d', $__t) . '|' . (((int)gmdate('G', $__t) >= 14 && (int)gmdate('G', $__t) < 17) ? 'pm' : 'am');   // the learning run is not part of these cases (it would add topics when the test runs in a learning window)
function json_response($a, $c = 200) { throw new Exception('json_response'); } function wa_log($p, $k, $ok, $i) { }
function wa_key($n) { $d = preg_replace('/\D+/', '', (string)$n); return strlen($d) > 10 ? substr($d, -10) : $d; }
function wa_contact($p, $k) { $q = $p->prepare("SELECT * FROM wa_contacts WHERE phone = ?"); $q->execute([$k]); return $q->fetch() ?: null; }
function wa_lock($p, $n, $s) { return true; }
$SENT = []; function wd_send($pdo, $c, $step) { global $SENT; if (!empty($GLOBALS['FAILSEND'])) return [false, 'No number can send this message now (test)']; $SENT[] = [$c['phone'], $step['tpl_id']]; return [true, '', 1, 'wamid' . count($SENT)]; }
function ok($c, $m) { if (!$c) { echo "FAIL: $m\n"; exit(1); } }
$S['wl_max_days'] = '5'; $S['wa_block_dull'] = '0'; $S['wl_days'] = '[1,2,3,4,5,7,9,12,16,21,35,60]';
$S['wl_map'] = '{}'; $GLOBALS['pdo'] = $pdo;
require dirname(__DIR__) . '/empmanagment/wa_line.php';
$now = time(); $f = fn($t) => date('Y-m-d H:i:s', $t); $since = $now - 30 * 86400;
ok(wln_tables($pdo), 'tables');
foreach (['9810000001' => 'price kya hai', '9810000002' => 'hello', '9810000003' => 'asli hai kya?'] as $ph => $x) { $pdo->prepare("INSERT INTO wa_contacts (phone, name, last_in_at) VALUES (?, 'C', ?)")->execute([$ph, $f($now - 30 * 3600)]); $pdo->prepare("INSERT INTO wa_messages (phone, dir, body, ts) VALUES (?, 'in', ?, ?)")->execute([$ph, $x, $f($now - 30 * 3600)]); }
$ids = []; $k = 0; foreach (wl_pack() as $key => $m) { $k++; $ids[$key] = $k; $pdo->exec("INSERT INTO wa_templates (id, category) VALUES ($k, '" . (!empty($m['cat']) ? 'MARKETING' : 'UTILITY') . "')"); $pdo->exec("INSERT INTO wa_tpl_waba VALUES ($k, 'w1', 'APPROVED')"); } setting_set($pdo, 'wl_tpls', json_encode($ids));
wl_cfg_put($pdo, ['mode' => 'auto', 'cap' => 60, 'from' => 0, 'to' => 24, 'since' => $since, 'started' => '2026-11-21 00:00:00', 'offer' => '']);
ok(wl_last_step($pdo) === 5, 'last step 5: ' . wl_last_step($pdo));
ok(wl_enroll_short($pdo, $since, $now) === 3, 'three come in');
ok((int)$pdo->query("SELECT COUNT(*) FROM wa_line_plan")->fetchColumn() === 15, 'five rows each: ' . $pdo->query("SELECT COUNT(*) FROM wa_line_plan")->fetchColumn());
$pdo->exec("UPDATE wa_contacts SET last_in_at = '2000-01-01 00:00:00'");   // every conversation is over, the 24-hour window is closed (no free text)
$util = []; foreach ($pdo->query("SELECT id FROM wa_templates WHERE category = 'UTILITY'")->fetchAll(PDO::FETCH_COLUMN) as $i) $util[(int)$i] = 1;
for ($day = 1; $day <= 5; $day++) {
    $pdo->exec("UPDATE wa_line_plan SET due_at = '" . $f($now - 60) . "' WHERE status = 'planned'"); $before = count($SENT);
    $r = wl_tick($pdo, ['now' => 1, 'cap' => 60]);
    ok(count($SENT) - $before === 3, "day $day: one message each (" . (count($SENT) - $before) . ') ' . json_encode($r));
    foreach (array_slice($SENT, $before) as $x) ok(isset($util[(int)$x[1]]), "day $day: a UTILITY message went (#" . $x[1] . ')');
    $pdo->exec("UPDATE wa_line_plan SET sent_at = '" . $f($now - 2 * 86400) . "' WHERE status = 'sent'");   // the next day
}
ok((int)$pdo->query("SELECT COUNT(*) FROM wa_line_plan WHERE status = 'sent' AND why = 'utility (short lineup)'")->fetchColumn() === 15, 'all 15 are marked as utility of the short lineup');
$per = $pdo->query("SELECT COUNT(DISTINCT tpl_id) FROM wa_line_plan WHERE phone = '9810000001' AND status = 'sent'")->fetchColumn(); ok((int)$per === 5, 'never the same message twice to one customer: ' . $per);
ok((int)$pdo->query("SELECT COUNT(*) FROM wa_line_plan WHERE status = 'planned'")->fetchColumn() === 0, 'nothing is left to send');
$pdo->exec("UPDATE wa_line_cust SET created_at = '" . $f($now - 6 * 86400) . "'"); $o = wl_short_close($pdo, $now);
ok($o['left'] === 3 && (int)$pdo->query("SELECT COUNT(*) FROM wa_line_cust WHERE status = 'done' AND left_why = '5 days over'")->fetchColumn() === 3, 'all three leave after the 5 days ' . json_encode($o));
// he writes again after he left -> a new Day 0
$pdo->prepare("INSERT INTO wa_messages (phone, dir, body, ts) VALUES ('9810000002', 'in', 'rate?', ?)")->execute([$f($now - 3600)]); $pdo->prepare("UPDATE wa_contacts SET last_in_at = ? WHERE phone = '9810000002'")->execute([$f($now - 3600)]);
ok(wl_enroll_short($pdo, $since, $now) === 1 && $pdo->query("SELECT status FROM wa_line_cust WHERE phone = '9810000002'")->fetchColumn() === 'active', 'he writes again: back in the lineup');
echo "line short db ok\n";
