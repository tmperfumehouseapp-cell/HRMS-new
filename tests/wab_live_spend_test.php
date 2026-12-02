<?php
// 💸 wab_live_spend (empmanagment/wa_bill.php): what the campaigns (Module A) cost in a sales-day window — paid = delivered / read and not free, waiting and failed apart, rescue utility counted as utility.
function json_response($d, int $c = 200): void { throw new Exception('no response expected'); }
$pdo = new PDO('sqlite::memory:'); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo->exec("CREATE TABLE wa_messages (id INTEGER PRIMARY KEY, wamid TEXT, dir TEXT, mtype TEXT, status TEXT, who TEXT, ts TEXT, phone TEXT, bill_cat TEXT DEFAULT '', billable INTEGER NULL)");
$pdo->exec("CREATE TABLE wa_camp_items (id INTEGER PRIMARY KEY, wamid TEXT, sent_at TEXT, variant TEXT DEFAULT 'M')");
$pdo->exec("CREATE TABLE wa_arsc (item_id INTEGER PRIMARY KEY, wamid TEXT, at TEXT, ok INTEGER)");
$add = function ($w, $st, $at, $var = 'M', $cat = '', $bill = null, $camp = true) use ($pdo) {
    $pdo->prepare("INSERT INTO wa_messages (wamid, dir, mtype, status, who, ts, phone, bill_cat, billable) VALUES (?, 'out', 'template', ?, 'campaign', ?, '9', ?, ?)")->execute([$w, $st, $at, $cat, $bill]);
    if ($camp) $pdo->prepare("INSERT INTO wa_camp_items (wamid, sent_at, variant) VALUES (?, ?, ?)")->execute([$w, $at, $var]);
};
$a = '2026-12-01 10:00:00'; $b = '2026-12-02 10:00:00';
$add('m1', 'delivered', '2026-12-01 11:00:00'); $add('m2', 'read', '2026-12-01 12:00:00'); $add('m3', 'sent', '2026-12-01 12:30:00');      // 2 paid marketing, 1 waiting
$add('m4', 'failed', '2026-12-01 13:00:00'); $add('m5', 'delivered', '2026-12-01 13:00:00', 'M', '', 0);                                   // failed, free
$add('u1', 'delivered', '2026-12-01 14:00:00', 'U');                                                                                       // utility twin
$add('x1', 'delivered', '2026-12-01 15:00:00', 'M', 'utility');                                                                          // Meta said utility: Meta wins
$add('old', 'delivered', '2026-12-01 09:00:00');                                                                                           // before the day: not counted
$add('r1', 'delivered', '2026-12-01 16:00:00', 'M', '', null, false); $pdo->exec("INSERT INTO wa_arsc (item_id, wamid, at, ok) VALUES (1, 'r1', '2026-12-01 16:00:00', 1), (2, 'r9', '2026-12-01 16:00:00', 0)");   // rescue utility
// other modules: a B re-send (utility template 7, sender 'recover'), a salesperson bulk send (marketing), one by an unknown sender
$pdo->exec("CREATE TABLE wa_templates (id INTEGER PRIMARY KEY, category TEXT)"); $pdo->exec("INSERT INTO wa_templates VALUES (7, 'UTILITY'), (8, 'MARKETING')");
$pdo->exec("CREATE TABLE wa_ru_log (id INTEGER PRIMARY KEY, wamid TEXT, tpl_id INTEGER, at TEXT, kind TEXT, ok INTEGER)");
$pdo->exec("CREATE TABLE wa_bulk_log (wamid TEXT PRIMARY KEY, tpl_id INTEGER, at TEXT)");
$pdo->prepare("INSERT INTO wa_messages (wamid, dir, mtype, status, who, ts, phone) VALUES ('b1', 'out', 'template', 'delivered', 'recover', '2026-12-01 17:00:00', '9'), ('h1', 'out', 'template', 'read', 'emp', '2026-12-01 18:00:00', '9'), ('h2', 'out', 'template', 'failed', 'emp', '2026-12-01 18:00:00', '9'), ('z1', 'out', 'template', 'delivered', 'zzz', '2026-12-01 18:00:00', '9')")->execute();
$pdo->exec("INSERT INTO wa_ru_log (wamid, tpl_id, at, kind, ok) VALUES ('b1', 7, '2026-12-01 17:00:00', 'fail', 1)");
$pdo->exec("INSERT INTO wa_bulk_log (wamid, tpl_id, at) VALUES ('h1', 8, '2026-12-01 18:00:00'), ('h2', 8, '2026-12-01 18:00:00')");
require __DIR__ . '/../empmanagment/wa_bill.php';
$n = 0; $bad = 0; function ok($c, $m) { global $n, $bad; $n++; if (!$c) { $bad++; echo "FAIL: $m\n"; } }
$r = wab_live_spend($pdo, $a, $b); $c = $r['camp'];
ok($c['m'] === 2, 'two marketing messages are paid (delivered + read): ' . $c['m']);
ok($c['u'] === 3, 'utility: the U twin, the one Meta called utility, the rescue: ' . $c['u']);
ok($c['wait'] === 1 && $c['fail'] === 1, 'one not delivered yet, one failed');
ok(abs($c['rs'] - (2 * 1.09 + 3 * 0.15)) < 0.001, 'rupees at the HRMS rates when Meta gives nothing: ' . $c['rs']);
ok($r['meta'] === null && $r['rate']['meta'] === false && $r['gst'] === 18, 'no Meta figure without a token; GST 18%');
$M = []; foreach ($r['mods'] as $x) $M[$x['k']] = $x;
ok($M['B']['u'] === 1 && $M['B']['m'] === 0, 'the B re-send is counted under B, as utility (its template is utility)');
ok($M['H']['m'] === 1 && $M['H']['fail'] === 1, 'the salesperson bulk send: one paid marketing, one failed');
ok($M['X']['m'] === 1, 'an unknown sender goes to Other');
ok($r['all']['m'] === 4 && $r['all']['u'] === 4 && abs($r['all']['rs'] - (4 * 1.09 + 4 * 0.15)) < 0.001, 'all together: 4 marketing + 4 utility');
ok(isset($M['K']) && isset($M['L']) && $M['K']['m'] === 0, 'Cold and Lineup are always listed, even at zero');
echo ($bad ? "$bad of $n FAILED\n" : "all $n passed\n"); exit($bad ? 1 : 0);
