<?php
// Shop wholesale → Routes (empmanagment/retail_route.php): area-wise split into 10 days, new shops join their area, drag, ⭐, learning, colours, plan sync. SQLite.
class JrOut extends Exception { public $data; public $http; function __construct($d, $c) { parent::__construct('jr'); $this->data = $d; $this->http = $c; } }
function json_response($d, int $c = 200): void { throw new JrOut($d, $c); }
function json_input(): array { return $GLOBALS['IN']; }
function rr_today_override() { return $GLOBALS['TODAY']; }
function retail_default_city($pdo) { return 'Surat'; }
function retail_city_sql($pdo, $a = 's') { return "(CASE WHEN $a.city = '' THEN 'Surat' ELSE $a.city END)"; }
function retail_ledger_balances($pdo, $ids) { return [1 => 1500.0]; }
function retail_parse_location($t) { return preg_match('/(-?\d+\.\d+)\s*,\s*(-?\d+\.\d+)/', $t, $m) ? ['lat' => (float)$m[1], 'lng' => (float)$m[2]] : null; }
function retail_display_rows($pdo, $id) { return $id === 1 ? [['product_name' => 'Oud', 'qty' => 3]] : []; }
$GLOBALS['RR_TABLES_READY'] = 1; $GLOBALS['TODAY'] = '2026-11-25';
$pdo = new PDO('sqlite::memory:'); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
foreach ([
    "CREATE TABLE retail_shops (shop_id INTEGER PRIMARY KEY, shop_name TEXT, owner_name TEXT DEFAULT '', mobile TEXT DEFAULT '', area TEXT DEFAULT '', lat REAL, lng REAL, status TEXT DEFAULT 'active', city TEXT DEFAULT '', created_at TEXT DEFAULT '2026-11-20')",
    "CREATE TABLE retail_route_stop (stop_id INTEGER PRIMARY KEY AUTOINCREMENT, city TEXT, route_no INT, shop_id INT, sort_no INT, priority INT DEFAULT 0, disp_flag INT DEFAULT 0, updated_at TEXT, UNIQUE (city, shop_id))",
    "CREATE TABLE retail_route_cfg (city TEXT PRIMARY KEY, start_date TEXT, days INT, learned TEXT, made_by TEXT DEFAULT '', made_at TEXT, office_lat REAL, office_lng REAL, office_name TEXT DEFAULT '', due_limit REAL, must_orders INT, gps_max INT, carry_max INT, tier_c_days INT, collect_pct INT)",
    "CREATE TABLE retail_route_synced (plan_id INT PRIMARY KEY, city TEXT, plan_date TEXT)",
    "CREATE TABLE retail_route_call (day TEXT, shop_id INT, outcome TEXT DEFAULT '', note TEXT DEFAULT '', by_name TEXT DEFAULT '', at TEXT, photo TEXT DEFAULT '', photo_at TEXT, call_shot TEXT DEFAULT '', call_shot_at TEXT, PRIMARY KEY (day, shop_id))",
    "CREATE TABLE retail_route_skip (day TEXT, shop_id INT, reason TEXT DEFAULT '', by_name TEXT DEFAULT '', at TEXT, photo TEXT DEFAULT '', lat REAL, lng REAL, distance_m INT, PRIMARY KEY (day, shop_id))",
    "CREATE TABLE retail_visit_plan (plan_id INTEGER PRIMARY KEY AUTOINCREMENT, plan_date TEXT, shop_id INT, status TEXT DEFAULT 'pending', approval TEXT DEFAULT '', done_at TEXT, note TEXT DEFAULT '', created_by INT, created_at TEXT, UNIQUE (plan_date, shop_id))",
    "CREATE TABLE retail_visits (visit_id INTEGER PRIMARY KEY AUTOINCREMENT, shop_id INT, employee_id INT, visit_at TEXT, lat REAL, lng REAL, distance_m INT)",
    "CREATE TABLE employees (employee_id INTEGER PRIMARY KEY, full_name TEXT)",
    "CREATE TABLE retail_orders (order_id INTEGER PRIMARY KEY, shop_id INT, order_type TEXT, order_date TEXT, qty INT, delivered_qty INT, billed_total REAL, status TEXT DEFAULT 'delivered')",
    "CREATE TABLE retail_payments (payment_id INTEGER PRIMARY KEY, shop_id INT, pay_date TEXT, amount REAL)",
    "CREATE TABLE retail_shop_perfumes (id INTEGER PRIMARY KEY, shop_id INT, perfume TEXT, sort_no INT DEFAULT 0)",
] as $q) $pdo->exec($q);
require __DIR__ . '/../empmanagment/retail_route.php';
$fail = 0; function ok($c, $m) { global $fail; echo ($c ? 'ok   ' : 'FAIL ') . $m . "\n"; if (!$c) $fail++; }
function call($a, $in = [], $get = []) { global $pdo; $GLOBALS['IN'] = $in; $_GET = $get; $_SERVER['REQUEST_METHOD'] = $in ? 'POST' : 'GET'; try { rr_dispatch($pdo, $a, ['username' => 'boss']); } catch (JrOut $e) { return [$e->http, $e->data]; } return [0, null]; }

// 120 Surat shops in 12 areas of 10 (pinned along a line), 5 Vadodara shops, 1 inactive
$ins = $pdo->prepare("INSERT INTO retail_shops (shop_id, shop_name, area, lat, lng, city, status) VALUES (?, ?, ?, ?, ?, ?, ?)");
for ($i = 1; $i <= 120; $i++) { $a = intdiv($i - 1, 10); $ins->execute([$i, "Shop $i", "Area $a", 21.0 + $a * 0.02 + ($i % 10) * 0.0005, 72.8, $i % 3 ? '' : 'Surat', 'active']); }
for ($i = 201; $i <= 205; $i++) $ins->execute([$i, "Vad $i", 'Alkapuri', null, null, 'Vadodara', 'active']);
$ins->execute([300, 'Closed', 'Area 1', null, null, '', 'inactive']);

[$c, $b] = call('retail.route_board'); ok($c === 200 && !$b['has_route'] && $b['city'] === 'Surat' && $b['active_shops'] === 120, 'no route yet; "All cities" means the default city');
[$c, $b] = call('retail.route_make', ['days' => 10]);
ok($c === 200 && array_sum($b['sizes']) === 120 && count($b['sizes']) === 10, 'every active Surat shop on one of 10 routes: ' . implode(',', $b['sizes']));
ok(min($b['sizes']) >= 8 && max($b['sizes']) <= 16, 'routes are about the same size');
ok($b['start_date'] === '2026-11-26' && $b['days'][0]['date'] === '2026-11-26' && $b['days'][3]['date'] === '2026-11-30' && $b['days'][9]['date'] === '2026-12-07', 'starts tomorrow, 10 working days: Sunday 29 Nov is a holiday');
$split = 0; $areaDays = []; foreach ($b['days'] as $d) foreach ($d['cards'] as $x) $areaDays[$x['area']][$d['route_no']] = 1; foreach ($areaDays as $a => $ds) if (count($ds) > 1) $split++;
ok($split <= 6, "areas mostly stay on one day ($split of 12 split: an area bigger than 3/4 of a day is cut in two)");
[$c, $b2] = call('retail.route_board', [], ['c' => '1']); ok($b2['days'][0]['date'] === '2026-12-08' && $b2['days'][0]['route_no'] === 1, 'next cycle: route 1 again after 10 working days');
ok(rr_route_for(rr_cfg($pdo, 'Surat'), '2026-11-29') === 0 && rr_route_for(rr_cfg($pdo, 'Surat'), '2026-11-28') === 3 && rr_route_for(rr_cfg($pdo, 'Surat'), '2026-11-30') === 4, 'Sunday has no route; Saturday Day 3 → Monday Day 4');
[$c, $v] = call('retail.route_make', ['days' => 10, 'city' => 'Vadodara']); ok($v['city'] === 'Vadodara' && array_sum($v['sizes']) === 5, 'Vadodara has its own route');

// new shop joins the route of its area, right after its area mates
$pdo->exec("INSERT INTO retail_shops (shop_id, shop_name, area, lat, lng, city) VALUES (121, 'New one', 'Area 5', NULL, NULL, '')");
[$c, $b] = call('retail.route_board'); $r5 = null; $rNew = null;
$a5 = []; foreach ($b['days'] as $d) foreach ($d['cards'] as $x) { if ($x['shop_id'] === 121) $rNew = $d['route_no']; if ($x['area'] === 'Area 5' && $x['shop_id'] !== 121) $a5[$d['route_no']] = 1; }
ok($rNew !== null && isset($a5[$rNew]) && $b['changes']['added'] === 1, 'a new shop goes on its area\'s route');

// drag to another day, ⭐ to the top
$day3 = $b['days'][2]['cards']; $mv = $b['days'][0]['cards'][0]['shop_id'];
[$c, $b] = call('retail.route_move', ['shop_id' => $mv, 'route_no' => 3, 'index' => 1]); ok($c === 200 && $b['days'][2]['cards'][1]['shop_id'] === $mv, 'dragged to day 3, 2nd place');
$last = end($b['days'][2]['cards'])['shop_id'];
[$c, $b] = call('retail.route_flag', ['shop_id' => $last, 'priority' => 1]); ok($b['days'][2]['cards'][0]['shop_id'] === $last && $b['days'][2]['cards'][0]['priority'] === 1, '⭐ shop is visited first');

// colours: today = day 1 (move the start back one day)
$pdo->exec("UPDATE retail_route_cfg SET start_date = '2026-11-24', made_at = '2026-11-20 10:00:00' WHERE city = 'Surat'");
[$c, $b] = call('retail.route_board'); $d1 = $b['days'][0]['cards']; $d2 = $b['days'][1]['cards'];
$carried = array_values(array_filter($d2, function ($x) { return $x['kind'] === 'carry'; }));
$od = $b['days'][1]['overdue'];
ok($b['days'][1]['is_today'] && count($b['days'][0]['moved']) === count($carried) && count($carried) === 6 && $carried[0]['status'] === 'carry' && $carried[0]['due_date'] === '2026-11-24', 'yesterday not visited = carried forward to today (orange), at most 6; its old day says moved');
ok(count($od) === count($d1) && count($od) > 0 && $d1[0]['status'] === 'missed' && $b['totals']['overdue'] === count($od), '🛡 the rest is OVERDUE (manager list), not piled onto today (' . count($od) . ')');
$rt = array_values(array_filter($d2, function ($x) { return $x['kind'] === 'route'; })); ok($rt && $rt[0]['status'] === 'today' && $b['days'][3]['cards'][0]['status'] === 'next', 'today, later');
$d2 = array_values(array_filter($d2, function ($x) { return $x['kind'] === 'route'; }));
$a = $d2[0]['shop_id']; $bq = $d2[1]['shop_id']; $cq = $d2[2]['shop_id'];
$pdo->exec("INSERT INTO retail_visits (shop_id, employee_id, visit_at) VALUES ($cq, 1, '2026-11-25 10:00:00'), ($a, 1, '2026-11-25 11:00:00')");
$pdo->exec("INSERT INTO retail_orders (shop_id, order_type, order_date, qty, delivered_qty, billed_total) VALUES ($a, 'display', '2026-11-25', 10, 6, 2000)");
$pdo->exec("INSERT INTO retail_shop_perfumes (shop_id, perfume) VALUES (1, 'Oud'), (1, 'Rose')");
[$c, $b] = call('retail.route_board'); $byId = []; foreach ($b['days'] as $d) foreach ($d['cards'] as $x) $byId[$x['shop_id']] = $x;
ok($byId[$cq]['status'] === 'done' && $byId[$a]['status'] === 'disp', 'visited = green; visited with display pieces still to give = purple');
ok($byId[$a]['orders'] === 1 && $byId[$a]['order_amt'] == 2000 && $byId[$a]['disp_todo'] === 4, 'order of the cycle and display still to give on the card');
ok($byId[1]['missing'] === ['Rose'] && $byId[1]['disp_pcs'] === 3 && $byId[1]['balance'] == 1500, 'perfume missing from the display + outstanding');
$ord = array_column(array_filter($b['days'][1]['cards'], function ($x) { return $x['kind'] === 'route'; }), 'shop_id'); ok(array_search($a, $ord) < array_search($cq, $ord) || array_search($cq, $ord) > 0, 'with an office pin the walked order does not change the route (the map decides)');

// Visits plan sync: today's route is in the plan, in order; a moved pending shop leaves it; done visits stay
$n = rr_sync_day($pdo, 'Surat', '2026-11-25'); $plan = array_map('intval', $pdo->query("SELECT shop_id FROM retail_visit_plan WHERE plan_date = '2026-11-25'")->fetchAll(PDO::FETCH_COLUMN));
ok(count($plan) === count($b['days'][1]['cards']), 'today\'s route copied into the Visits plan (' . count($plan) . ')');
call('retail.route_move', ['shop_id' => $bq, 'route_no' => 7, 'index' => 0]); rr_sync_day($pdo, 'Surat', '2026-11-25');
ok(!in_array($bq, array_map('intval', $pdo->query("SELECT shop_id FROM retail_visit_plan WHERE plan_date = '2026-11-25'")->fetchAll(PDO::FETCH_COLUMN)), true), 'a shop moved to another day leaves today\'s plan');
ok(rr_sync_day($pdo, 'Surat', '2026-11-20') === 0, 'past days are never changed');
$ann = rr_annotate($pdo, ['date' => '2026-11-25', 'rows' => [['shop_id' => $cq], ['shop_id' => 999]]]); ok($ann['rows'][0]['route_pos'] >= 1 && $ann['rows'][0]['route_no'] === 2 && $ann['rows'][1]['route_no'] === 0, 'Visits rows get their place on the route');
[$c, $b] = call('retail.route_clear', ['city' => 'Vadodara']); ok(!$b['has_route'] && rr_cfg($pdo, 'Surat'), 'clear one city only');

// 🏢 office start: a city with its office in the middle and 4 areas, one in each direction (N, E, S, W), 6 shops each
$GLOBALS['TODAY'] = '2026-12-01';
$dirs = ['North' => [0.03, 0], 'East' => [0, 0.03], 'South' => [-0.03, 0], 'West' => [0, -0.03]]; $id = 400;
foreach ($dirs as $ar => $d) for ($k = 0; $k < 6; $k++) { $id++; $ins->execute([$id, "$ar $k", $ar, 21.19 + $d[0] * (1 + $k * 0.3) + ($k % 2) * 0.002, 72.78 + $d[1] * (1 + $k * 0.3) + ($k % 2) * 0.002, 'Pal', 'active']); }
[$c, $b] = call('retail.route_settings', ['city' => 'Pal', 'office_link' => '21.19, 72.78', 'office_name' => 'Pal office', 'due_limit' => 1000, 'must_orders' => 3]);
ok($c === 200 && !$b['has_route'] && $b['office']['name'] === 'Pal office' && $b['office']['exact'] && $b['due_limit'] == 1000, 'office pin + due limit saved before the routes are made');
[$c, $b] = call('retail.route_make', ['city' => 'Pal', 'days' => 4, 'start_date' => '2026-12-02']);
$pdo->exec("UPDATE retail_route_cfg SET made_at = '2026-12-01 10:00:00' WHERE city = 'Pal'");
$oneDir = 0; foreach ($b['days'] as $d) { $ars = array_unique(array_column($d['cards'], 'area')); if (count($ars) === 1) $oneDir++; }
ok($oneDir === 4, 'each day is one side of the city (one direction from the office)');
$d0 = $b['days'][0]['cards']; $dist = function ($x) { return rr_km(21.19, 72.78, $x['lat'], $x['lng']); };
ok($dist($d0[0]) < $dist($d0[2]) && $b['days'][0]['km'] > 0 && strpos($b['days'][0]['map_url'], 'maps/dir/21.19,72.78/') !== false && substr($b['days'][0]['map_url'], -12) === '/21.19,72.78', 'the day starts near the office, km of the loop, Google Maps route office → shops → office');
// red when the due is above the limit (the ledger stub gives shop 1 ₹1,500): shop 1 is in Surat, limit there is ₹2,100 → not red; Pal limit 1000
$sur = call('retail.route_board')[1]; $one = null; foreach ($sur['days'] as $d) foreach ($d['cards'] as $x) if ($x['shop_id'] === 1) $one = $x;
ok($one && !$one['high_due'] && $sur['due_limit'] == 2100, 'Surat: ₹1,500 due is under ₹2,100 → not red');
call('retail.route_settings', ['due_limit' => 1000]); $sur = call('retail.route_board')[1]; foreach ($sur['days'] as $d) foreach ($d['cards'] as $x) if ($x['shop_id'] === 1) $one = $x;
ok($one['high_due'] && $sur['totals']['red'] >= 1, 'above the limit → red');
// 🔥 must visit: 3 orders in 90 days → a 2nd stop half a cycle later
$m = $b['days'][0]['cards'][1]['shop_id'];
$pdo->exec("INSERT INTO retail_orders (shop_id, order_type, order_date, qty, delivered_qty, billed_total) VALUES ($m, 'sale', '2026-11-01', 2, 2, 1000), ($m, 'sale', '2026-11-10', 2, 2, 1000), ($m, 'display', '2026-11-20', 2, 2, 1000)");
[$c, $b] = call('retail.route_board', [], ['city' => 'Pal']); $seen = [];
foreach ($b['days'] as $d) foreach ($d['cards'] as $x) if ($x['shop_id'] === $m) $seen[] = [$d['route_no'], $x['kind'], $x['must']];
ok(count($seen) === 2 && $seen[0][0] === 1 && $seen[1][0] === 3 && $seen[1][1] === 'second' && $seen[0][2], '🔥 a shop with many orders is on its day and again half a cycle later');
// carry forward: day 1 (2 Dec) passes without visits → on 3 Dec they are on today, orange; one visited on day 1 stays green there
$v1 = $b['days'][0]['cards'][0]['shop_id']; $pdo->exec("INSERT INTO retail_visits (shop_id, employee_id, visit_at) VALUES ($v1, 1, '2026-12-02 11:00:00')");
$GLOBALS['TODAY'] = '2026-12-03';
[$c, $b] = call('retail.route_board', [], ['city' => 'Pal']); $t = $b['days'][1];
$car = array_filter($t['cards'], function ($x) { return $x['kind'] === 'carry'; });
ok($t['is_today'] && count($car) === 5 && count($b['days'][0]['cards']) === 1 && $b['days'][0]['cards'][0]['status'] === 'done' && count($b['days'][0]['moved']) === 5, 'not visited on day 1 → carried to today (5), the visited one stays green');
$plan = array_map('intval', $pdo->query("SELECT shop_id FROM retail_visit_plan WHERE plan_date = '2026-12-03'")->fetchAll(PDO::FETCH_COLUMN));
ok(count($plan) === count($t['cards']), 'today\'s Visits plan has the carried shops too (' . count($plan) . ')');


// 🧭 compact days: 4 blobs, two near and two far in the SAME directions (north near / north far, east near / east far): each day = one blob
$GLOBALS['TODAY'] = '2026-12-01'; $blobs = ['NorthNear' => [0.02, 0], 'NorthFar' => [0.09, 0.004], 'EastNear' => [0, 0.02], 'EastFar' => [0.004, 0.09]]; $id = 600;
foreach ($blobs as $ar => $d) for ($k = 0; $k < 8; $k++) { $id++; $ins->execute([$id, "$ar $k", $ar, 21.19 + $d[0] + ($k % 3) * 0.002, 72.78 + $d[1] + intdiv($k, 3) * 0.002, 'Blob', 'active']); }
call('retail.route_settings', ['city' => 'Blob', 'office_link' => '21.19, 72.78']);
[$c, $b] = call('retail.route_make', ['city' => 'Blob', 'days' => 4, 'start_date' => '2026-12-02']); $pure = 0;
foreach ($b['days'] as $d) { $ars = array_unique(array_column($d['cards'], 'area')); if (count($ars) === 1) $pure++; }
ok($pure === 4, 'near and far areas in the same direction are NOT mixed: each day one compact group (' . $pure . '/4)');
// 🚶 strict order + skip (Pal, today 3 Dec = Day 2)
$GLOBALS['TODAY'] = '2026-12-03'; $cfgP = rr_cfg($pdo, 'Pal'); $line = rr_line($pdo, 'Pal', $cfgP);
$firstOpen = null; foreach ($line as $x) if (!$x['cleared']) { $firstOpen = $x; break; } $later = null; foreach ($line as $x) if (!$x['cleared'] && $x['shop_id'] !== $firstOpen['shop_id']) { $later = $x; break; }
ok($firstOpen && $firstOpen['next'] && $later && rr_order_check($pdo, $later['shop_id']) !== null && rr_order_check($pdo, $firstOpen['shop_id']) === null, 'only the NEXT stop can be visited; a later one is refused');
[$c, $r] = call('retail.route_skip', ['shop_id' => $firstOpen['shop_id'], 'reason' => 'x']); ok($c === 422, 'a skip needs a reason');
[$c, $r] = call('retail.route_skip', ['shop_id' => $firstOpen['shop_id'], 'reason' => 'Shop closed']);
$line2 = rr_line($pdo, 'Pal', $cfgP); $nx = null; foreach ($line2 as $x) if ($x['next']) $nx = $x;
ok($c === 200 && $nx && $nx['shop_id'] !== $firstOpen['shop_id'], 'skipped (shop closed) → the next stop opens');
$GLOBALS['TODAY'] = '2026-12-06'; ok(rr_line($pdo, 'Pal', $cfgP) === [] && rr_order_check($pdo, $later['shop_id']) === null, 'Sunday: no route, no order check');


// 🛡 GPS: a visit only at the shop (Pal shop 401 is pinned), settings saved
$GLOBALS['TODAY'] = '2026-12-03';
$p401 = $pdo->query("SELECT lat, lng FROM retail_shops WHERE shop_id = 401")->fetch();
ok(rr_gps_check($pdo, 401, $p401['lat'], $p401['lng'], 10) === null && strpos((string)rr_gps_check($pdo, 401, $p401['lat'] + 0.01, $p401['lng'], 10), 'm from the shop') !== false && strpos((string)rr_gps_check($pdo, 401, null, null), 'Location') !== false, 'GPS: at the shop ok · 1 km away refused · no location refused');
[$c, $b] = call('retail.route_settings', ['city' => 'Pal', 'gps_max' => 0, 'carry_max' => 3, 'tier_c_days' => 60, 'collect_pct' => 40]);
ok($c === 200 && $b['gps_max'] === 0 && $b['carry_max'] === 3 && $b['collect_pct'] === 40 && rr_gps_check($pdo, 401, null, null) === null, 'settings saved; GPS rule off when 0');
// 🅲 C shops: no order in 60 days → a phone call every 2nd cycle; 💰 target on the day
$pdo->exec("UPDATE retail_shops SET created_at = '2026-01-01' WHERE city = 'Pal'");
[$c, $b] = call('retail.route_board', [], ['city' => 'Pal']); $calls = 0; $tc = 0; foreach ($b['days'] as $d) { $calls += count($d['calls']); foreach ($d['cards'] as $x) if ($x['tier'] === 'C') $tc++; }
ok($b['totals']['tier_c'] > 0 && $calls > 0 && $calls + $tc >= $b['totals']['tier_c'], 'C shops: some walked this cycle, the others a 📞 call (' . $calls . ' calls)');
ok(isset($b['days'][1]['target'], $b['days'][1]['collected']), 'each day has a collection target and what was collected');


// 📞 COLLECTION FIRST: a week from Monday (6 days, Sunday off), morning calls, advance visits
$id = 700; foreach (['A' => [0.01, 0], 'B' => [0, 0.01], 'C' => [-0.01, 0], 'D' => [0, -0.01], 'E' => [0.02, 0.02], 'F' => [-0.02, -0.02]] as $ar => $d) for ($k = 0; $k < 5; $k++) { $id++; $ins->execute([$id, "Wk $ar$k", "W$ar", 21.19 + $d[0] + $k * 0.001, 72.78 + $d[1], 'Week', 'active']); }
$GLOBALS['TODAY'] = '2026-12-03';   // Thursday: made in the middle of the week, starting this Monday
call('retail.route_settings', ['city' => 'Week', 'office_link' => '21.19, 72.78', 'tier_c_days' => 0, 'must_orders' => 0]);
[$c, $b] = call('retail.route_make', ['city' => 'Week', 'days' => 6, 'start_date' => '2026-11-30']);
ok($b['days'][0]['date'] === '2026-11-30' && $b['days'][5]['date'] === '2026-12-05' && rr_route_for(rr_cfg($pdo, 'Week'), '2026-12-07') === 1 && rr_route_for(rr_cfg($pdo, 'Week'), '2026-12-06') === 0, 'a week: Mon 30 Nov – Sat 5 Dec, Sunday off, again Day 1 on Monday 7 Dec');
$today = $b['days'][3]; ok($today['is_today'] && $b['totals']['carried'] === 0 && !array_filter($today['cards'], function ($x) { return $x['kind'] === 'carry'; }), 'made on Thursday: Mon–Wed are not carried onto today');
$cfgW = rr_cfg($pdo, 'Week'); $line = rr_line($pdo, 'Week', $cfgW); $first = $line[0]['shop_id']; $n0 = count($line);
[$c, $r] = call('retail.route_call', ['city' => 'Week', 'shop_id' => $first, 'outcome' => 'no_order']);
$line = rr_line($pdo, 'Week', $cfgW); $second = $line[1]['shop_id'];
ok($c === 200 && count($line) === $n0 && $line[0]['shop_id'] === $first && $line[0]['next'] && !$line[0]['cleared'] && $line[0]['need'] === 'upload the display photo the shop sent' && !$line[0]['walk'], '🚫 no order: still stop 1 (not walked) until the display photo comes');
ok(strpos((string)rr_order_check($pdo, $second), 'Close stop 1') !== false, '🔒 stop 2 stays locked until stop 1 is closed');
[$c, $r] = call('retail.route_call_photo', ['city' => 'Week', 'shop_id' => $first]);
$vl = rr_visit_list($pdo, [$first], '2026-12-03', '2026-12-03'); ok($c === 200 && !empty($vl[$first]), '📷 the display photo the shop sent counts as the visit');
$line = rr_line($pdo, 'Week', $cfgW); ok($line[0]['cleared'] && $line[1]['next'] && rr_order_check($pdo, $second) === null, '… and closes stop 1: stop 2 opens');
// 🧾 an "order" stop closes only with the visit AND an order or payment written today
[$c, $r] = call('retail.route_call', ['city' => 'Week', 'shop_id' => $second, 'outcome' => 'order']);
$pdo->exec("INSERT INTO retail_visits (shop_id, employee_id, visit_at) VALUES ($second, 1, '2026-12-03 11:00:00')");
$line = rr_line($pdo, 'Week', $cfgW); ok(!$line[1]['cleared'] && $line[1]['need'] === 'write the order or the payment taken today', 'order stop visited but no order / payment yet → still open');
$pdo->exec("INSERT INTO retail_payments (shop_id, pay_date, amount) VALUES ($second, '2026-12-03', 500)");
$line = rr_line($pdo, 'Week', $cfgW); ok($line[1]['cleared'] && $line[2]['next'], '… payment written → closed, the next opens');
// 📅 a 6-day route made on a Friday is still Day 1 = Monday
[$c, $b6] = call('retail.route_make', ['city' => 'Week', 'days' => 6, 'start_date' => '2026-12-04']); ok($b6['start_date'] === '2026-11-30' && $b6['days'][4]['date'] === '2026-12-04' && $b6['days'][0]['date'] === '2026-11-30', '📅 6 days made from a Friday: Day 1 = Monday 30 Nov, Friday = Day 5');
// advance visit: a shop of Saturday's route is visited today → on Saturday it is "already visited" and not walked
$sat = $b['days'][5]['cards'][0]['shop_id']; $pdo->exec("INSERT INTO retail_visits (shop_id, employee_id, visit_at) VALUES ($sat, 1, '2026-12-03 15:00:00')");
[$c, $b] = call('retail.route_board', [], ['city' => 'Week']); $sc = null; foreach ($b['days'][5]['cards'] as $x) if ($x['shop_id'] === $sat) $sc = $x;
ok($sc && $sc['early'] === '2026-12-03' && $sc['status'] === 'done', '✓ visited in advance on Thursday → Saturday shows it as already visited');
$GLOBALS['TODAY'] = '2026-12-05'; $l6 = array_column(rr_line($pdo, 'Week', $cfgW), 'shop_id'); ok(!in_array($sat, $l6, true) && count($l6) > 0, '… and it is not on Saturday\'s walking line');
[$c, $cl] = call('retail.route_calls'); ok($c === 200 && count($cl['morning']) > 0, 'the morning-call list of today');

echo $fail ? "\n$fail FAILED\n" : "\nall passed\n"; exit($fail ? 1 : 0);
