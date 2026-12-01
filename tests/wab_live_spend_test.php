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
require __DIR__ . '/../empmanagment/wa_bill.php';
$n = 0; $bad = 0; function ok($c, $m) { global $n, $bad; $n++; if (!$c) { $bad++; echo "FAIL: $m\n"; } }
$r = wab_live_spend($pdo, $a, $b); $c = $r['camp'];
ok($c['m'] === 2, 'two marketing messages are paid (delivered + read): ' . $c['m']);
ok($c['u'] === 3, 'utility: the U twin, the one Meta called utility, the rescue: ' . $c['u']);
ok($c['wait'] === 1 && $c['fail'] === 1, 'one not delivered yet, one failed');
ok(abs($c['rs'] - (2 * 1.09 + 3 * 0.15)) < 0.001, 'rupees at the HRMS rates when Meta gives nothing: ' . $c['rs']);
ok($r['meta'] === null && $r['rate']['meta'] === false && $r['gst'] === 18, 'no Meta figure without a token; GST 18%');
echo ($bad ? "$bad of $n FAILED\n" : "all $n passed\n"); exit($bad ? 1 : 0);
