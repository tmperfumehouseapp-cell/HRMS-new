<?php
// owner 4 Dec: Amazon + Myntra + Flipkart become one "Marketplace" section; every topic moves as it is, the old sections are only hidden
$GLOBALS['SET'] = [];
function setting_get($pdo, $k, $d = '') { return $GLOBALS['SET'][$k] ?? $d; }
function setting_set($pdo, $k, $v) { $GLOBALS['SET'][$k] = $v; }
require __DIR__ . '/../empmanagment/followup.php';
$n = 0; $bad = 0; function ok($c, $m) { global $n, $bad; $n++; if (!$c) { $bad++; echo "FAIL: $m\n"; } }
$pdo = new PDO('sqlite::memory:'); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo->exec("CREATE TABLE fu_sections (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, owner_emp INT DEFAULT 0, owner_dept INT DEFAULT 0, sort_no INT DEFAULT 0, active INT DEFAULT 1, created_at TEXT)");
$pdo->exec("CREATE TABLE fu_topics (id INTEGER PRIMARY KEY AUTOINCREMENT, section_id INT, title TEXT, assignee_emp INT DEFAULT 0, viewers TEXT DEFAULT '', status TEXT DEFAULT 'open', sort_no INT DEFAULT 0, active INT DEFAULT 1)");
$pdo->exec("CREATE TABLE fu_updates (id INTEGER PRIMARY KEY AUTOINCREMENT, topic_id INT, day TEXT, txt TEXT)");
$pdo->exec("INSERT INTO fu_sections (name, owner_emp, sort_no, active) VALUES ('Amazon', 7, 5, 1), ('Myntra', 7, 6, 1), ('Flipkart', 7, 3, 1), ('TM Store', 9, 1, 1), ('Listing Checklist', 0, 9, 1)");
$pdo->exec("INSERT INTO fu_topics (section_id, title, assignee_emp, viewers, sort_no) VALUES (1, 'Amazon review', 11, '12', 1), (1, 'Ads: what is running', 11, '', 2), (2, 'Myntra update', 13, '', 1), (3, 'Flipkart update', 14, '', 1), (4, 'Store sale', 15, '', 1), (5, 'Amazon listing', 0, '', 1)");
$pdo->exec("INSERT INTO fu_updates (topic_id, day, txt) VALUES (1, '2026-12-03', 'two 1-star'), (3, '2026-12-03', 'done')");
fup_market_merge($pdo); fup_market_merge($pdo);
$secs = $pdo->query("SELECT * FROM fu_sections ORDER BY id")->fetchAll(); $new = end($secs);
ok(count($secs) === 6 && $new['name'] === 'Marketplace (Amazon · Myntra · Flipkart)' && (int)$new['active'] === 1 && (int)$new['owner_emp'] === 7 && (int)$new['sort_no'] === 5, 'one new section, the Amazon boss and place, made once');
ok((int)$pdo->query("SELECT COUNT(*) FROM fu_sections WHERE active = 0")->fetchColumn() === 3 && (int)$pdo->query("SELECT COUNT(*) FROM fu_sections WHERE name IN ('Amazon','Myntra','Flipkart')")->fetchColumn() === 3, 'the three old sections are hidden, not deleted');
$t = []; foreach ($pdo->query("SELECT * FROM fu_topics")->fetchAll() as $r) $t[$r['title']] = $r;
ok((int)$t['Amazon review']['section_id'] === (int)$new['id'] && $t['Amazon review']['grp'] === 'Amazon' && (int)$t['Amazon review']['assignee_emp'] === 11 && $t['Amazon review']['viewers'] === '12', 'a topic moves with its person and viewers, and keeps where it came from');
ok($t['Myntra update']['grp'] === 'Myntra' && $t['Flipkart update']['grp'] === 'Flipkart' && (int)$t['Flipkart update']['section_id'] === (int)$new['id'], 'Myntra and Flipkart topics move too');
ok((int)$t['Store sale']['section_id'] === 4 && $t['Store sale']['grp'] === '' && (int)$t['Amazon listing']['section_id'] === 5, 'other sections (even with Amazon in a topic name) are not touched');
ok((int)$pdo->query("SELECT COUNT(*) FROM fu_updates WHERE topic_id IN (1, 3)")->fetchColumn() === 2, 'the old updates stay on the same topics');
ok(fup_is_market($new['name']), 'the new section still counts as a marketplace (no website numbers on it)');
echo $bad ? "fup_market_merge_test: $bad of $n FAILED\n" : "fup_market_merge_test: all $n passed\n"; exit($bad ? 1 : 0);
