<?php
// 🧾 Aditya did not answer, Irfan took the query (owner, 5 Dec 2026): the query COUNT stays with Aditya, the ORDER goes to Irfan.
// Run: php tests/wq_count_owner_test.php
if (!extension_loaded('pdo_sqlite')) { echo "wq count owner: skipped (no sqlite)\n"; exit(0); }
define('WQ_NOW', strtotime('2026-12-05 16:40:00'));
if (!function_exists('json_response')) { function json_response($d, int $c = 200): void { } }
$action = '';
$pdo = new PDO('sqlite::memory:'); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo->exec("CREATE TABLE wa_queries (id INTEGER PRIMARY KEY AUTOINCREMENT, phone TEXT, opened_at TEXT, last_in_at TEXT, src TEXT DEFAULT '', again INT DEFAULT 0, emp_id INT DEFAULT 0, first_emp INT DEFAULT 0)");   // an OLD table: no cred_emp yet
$pdo->exec("CREATE TABLE wq_qtype (query_id INT, type TEXT)"); $pdo->exec("CREATE TABLE wq_qstat (query_id INT, answered INT DEFAULT 0, first_person_min REAL, orders INT DEFAULT 0, revenue REAL DEFAULT 0)");
$pdo->exec("CREATE TABLE wa_query_moves (id INTEGER PRIMARY KEY AUTOINCREMENT, query_id INT, from_emp INT, to_emp INT, late INT, at TEXT)");
require __DIR__ . '/../empmanagment/wq.php';
$src = file_get_contents(__DIR__ . '/../empmanagment/wa_growth.php'); preg_match('/function wag_cred\(PDO.*?\n}\n/s', $src, $m); eval($m[0]);   // the real function, without loading the whole file
$fail = 0; $ok = function ($n, $c) use (&$fail) { if (!$c) { $fail++; echo "FAIL: $n\n"; } };
$A = 5; $I = 9; $t = '2026-12-05 12:00:00';
$pdo->exec("INSERT INTO wa_queries (id, phone, opened_at, emp_id, first_emp) VALUES (1, 'p1', '$t', $I, $A), (2, 'p2', '$t', $A, $A)");   // query 1: Aditya's, now held by Irfan (before the column exists: old rows follow the holder)
$ok('old table: wag_cred adds the column and falls back to the holder', strpos(wag_cred($pdo, 'q'), 'cred_emp') !== false);
$ok('not moved with cred 0: the count follows the holder (as before)', wq_new_day($pdo, '2026-12-05') == [$I => 1, $A => 1]);
$pdo->exec("UPDATE wa_queries SET cred_emp = $A WHERE id = 1");   // what wag_q_moved writes when Aditya's query goes to Irfan
$day = wq_new_day($pdo, '2026-12-05'); $ok('both queries count for Aditya, none for Irfan', ($day[$A] ?? 0) === 2 && ($day[$I] ?? 0) === 0);
$ok('fresh count the same', (wq_new_day_fresh($pdo, '2026-12-05')[$A] ?? 0) === 2);
$pdo->exec("INSERT INTO wq_qstat (query_id, answered, first_person_min, orders, revenue) VALUES (1, 1, 2.0, 1, 2500), (2, 1, 1.0, 0, 0)");   // Irfan closed query 1: an order of Rs 2,500
$S = wq_people_stats($pdo, strtotime('2026-12-05 00:00:00'), strtotime('2026-12-06 00:00:00')); $R = $S['rows'];
$ok('board: queries 2 for Aditya', ($R[$A]['queries'] ?? 0) === 2);
$ok('board: the order and the money go to Irfan, not Aditya', ($R[$I]['orders'] ?? 0) === 1 && ($R[$I]['revenue'] ?? 0) == 2500 && ($R[$A]['orders'] ?? 0) === 0 && ($R[$A]['revenue'] ?? 0) == 0);
$ok('board: Irfan has no query count of his own for it', ($R[$I]['queries'] ?? 0) === 0);
$ok('board: team total is not doubled', $S['total']['queries'] === 2 && $S['total']['orders'] === 1);
echo $fail ? "wq count owner: $fail FAILED\n" : "wq count owner: ok\n"; exit($fail ? 1 : 0);
