<?php
/**
 * retail_route.php — Shop wholesale → 🛣 Routes: every active shop of a city is put on one of N routes (10 by default), area by area,
 * one route per day, starting tomorrow, and the cycle repeats (day 11 = route 1 again, and so on).
 *
 *   retail.route_board  ?city=&c=     the board of one cycle (c = 0 the cycle of today, 1 the next 10 days, -1 the last one)
 *   retail.route_make   POST {days, start_date, keep_priority}   make (or make again) the routes of the city, area-wise
 *   retail.route_move   POST {shop_id, route_no, index}          drag a shop to another day (or another place in the same day)
 *   retail.route_flag   POST {shop_id, priority?, disp_flag?}    ⭐ top priority (visited first) / "display pending" by hand
 *   retail.route_clear  POST {}                                  remove the routes of the city
 *
 * Colours on the board (for the day of the cycle the card is on):
 *   green  = visited in this cycle · purple = visited but a display is still pending · red = its day has passed, not visited
 *   a red "missing" badge = a perfume of the shop's perfume list is not on its display any more
 * When a salesman visits the shops of a day in another order, the route learns that order (visited first, in the order he walked);
 * ⭐ shops always stay on top. The day's route is copied into the Visits plan (and the Retail Field phone list follows it).
 * Loaded by api.php (one hook line). Its own tables only: retail_route_stop, retail_route_cfg, retail_route_synced. PHP 7.4 safe.
 *
 * 🏢 OFFICE START (1 Dec): every day starts at the office (Surat: Gaurav Path, Pal) and comes back to it.
 *   - Make routes: areas are taken by DIRECTION from the office (a sweep around it), so one day = one side of the city, area after area;
 *     inside a day the shops are ordered as one loop office → nearest … → office (nearest-next, then 2-opt), shops without a pin last.
 *   - Carry forward: a shop whose day has passed without a visit moves to TODAY by itself (orange), put where it fits on today's loop,
 *     and stays there until it is visited. Its old day shows "moved to today".
 *   - Red: the shop owes more than the due limit (₹2,100 = one normal bill, set in Make routes).
 *   - 🔥 Must visit: a shop with many orders (3+ in the last 90 days by default) is visited TWICE a cycle: its own day and half a cycle later.
 *   - retail.route_settings POST {office_link|office_lat+office_lng, office_name, due_limit, must_orders}  saved without making the routes again
 *   - With an office pin the route is no longer re-ordered by the walked order (the map decides the order).
 */
if (defined('RR_LOADED')) { return; }
define('RR_LOADED', 1);

function rr_ensure(PDO $pdo): bool
{
    static $ok = null;
    if ($ok !== null) return $ok;
    if (!empty($GLOBALS['RR_TABLES_READY'])) return $ok = true;   // tests (SQLite) make the tables themselves
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS retail_route_stop (stop_id INT AUTO_INCREMENT PRIMARY KEY, city VARCHAR(60) NOT NULL DEFAULT '', route_no INT NOT NULL DEFAULT 1, shop_id INT NOT NULL, sort_no INT NOT NULL DEFAULT 0, priority TINYINT NOT NULL DEFAULT 0, disp_flag TINYINT NOT NULL DEFAULT 0, updated_at DATETIME NULL, UNIQUE KEY uq_rr_city_shop (city, shop_id))");
        $pdo->exec("CREATE TABLE IF NOT EXISTS retail_route_cfg (city VARCHAR(60) NOT NULL PRIMARY KEY, start_date DATE NOT NULL, days INT NOT NULL DEFAULT 10, learned TEXT NULL, made_by VARCHAR(100) NOT NULL DEFAULT '', made_at DATETIME NULL)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS retail_route_synced (plan_id INT NOT NULL PRIMARY KEY, city VARCHAR(60) NOT NULL DEFAULT '', plan_date DATE NOT NULL)");
        foreach (['office_lat' => 'DECIMAL(10,7) NULL', 'office_lng' => 'DECIMAL(10,7) NULL', 'office_name' => "VARCHAR(120) NOT NULL DEFAULT ''", 'due_limit' => 'DECIMAL(12,2) NULL', 'must_orders' => 'INT NULL'] as $col => $def) {
            try { if (!$pdo->query("SHOW COLUMNS FROM retail_route_cfg LIKE '$col'")->fetch()) $pdo->exec("ALTER TABLE retail_route_cfg ADD COLUMN $col $def"); } catch (PDOException $e) { error_log('retail_route cfg ' . $col . ': ' . $e->getMessage()); }
        }
        $ok = true;
    } catch (PDOException $e) { error_log('retail_route tables: ' . $e->getMessage()); $ok = false; }
    return $ok;
}

function rr_today(): string { return function_exists('rr_today_override') ? rr_today_override() : date('Y-m-d'); }
function rr_add(string $d, int $n): string { return date('Y-m-d', strtotime($d . ' 00:00:00') + $n * 86400 + 7200); }
function rr_diff(string $a, string $b): int { return (int)round((strtotime($b . ' 12:00:00') - strtotime($a . ' 12:00:00')) / 86400); }
function rr_all(PDO $pdo, string $sql, array $a = []): array { $st = $pdo->prepare($sql); $st->execute($a); return $st->fetchAll(PDO::FETCH_ASSOC); }
function rr_akey($a): string { return mb_strtolower(trim((string)$a)); }

/** the city a route belongs to: "All cities" on the page means the default city (a route never mixes cities) */
function rr_city(PDO $pdo, string $raw): string
{
    $raw = trim($raw);
    if ($raw !== '') return mb_substr($raw, 0, 60);
    return function_exists('retail_default_city') ? (string)retail_default_city($pdo) : '';
}
function rr_city_where(PDO $pdo): string { return function_exists('retail_city_sql') ? retail_city_sql($pdo, 's') : 's.city'; }

function rr_cfg(PDO $pdo, string $city): ?array
{
    $r = rr_all($pdo, "SELECT * FROM retail_route_cfg WHERE city = ?", [$city]);
    if (!$r) return null;
    $c = $r[0]; $c['start_date'] = substr((string)$c['start_date'], 0, 10); $c['days'] = max(1, (int)$c['days']);
    $l = json_decode((string)($c['learned'] ?? ''), true); $c['learned'] = is_array($l) ? $l : [];
    return array_merge($c, rr_opts($pdo, $city, $c));   // the raw columns are replaced by their worked-out values (defaults)
}

/** the office (start and end of every day), the due limit (red) and the must-visit rule of a city. The Surat office is known; others are set in Make routes. */
const RR_DEF_OFFICE = ['surat' => ['lat' => 21.1936, 'lng' => 72.7827, 'name' => 'Office · Gaurav Path, Pal (approx. pin)']];
function rr_opts(PDO $pdo, string $city, ?array $row = null): array
{
    if ($row === null) { $x = rr_all($pdo, "SELECT * FROM retail_route_cfg WHERE city = ?", [$city]); $row = $x ? $x[0] : []; }
    $lat = isset($row['office_lat']) && $row['office_lat'] !== null && $row['office_lat'] !== '' ? (float)$row['office_lat'] : null;
    $lng = isset($row['office_lng']) && $row['office_lng'] !== null && $row['office_lng'] !== '' ? (float)$row['office_lng'] : null;
    $name = trim((string)($row['office_name'] ?? '')); $def = RR_DEF_OFFICE[rr_akey($city)] ?? null; $exact = $lat !== null;
    if ($lat === null && $def) { $lat = $def['lat']; $lng = $def['lng']; if ($name === '') $name = $def['name']; }
    $due = isset($row['due_limit']) && $row['due_limit'] !== null && $row['due_limit'] !== '' ? (float)$row['due_limit'] : 2100.0;
    $must = isset($row['must_orders']) && $row['must_orders'] !== null && $row['must_orders'] !== '' ? (int)$row['must_orders'] : 3;
    return ['office' => $lat !== null ? ['lat' => $lat, 'lng' => $lng, 'name' => $name !== '' ? $name : 'Office', 'exact' => $exact] : null, 'due_limit' => $due, 'must_orders' => max(0, $must)];
}
function rr_cfg_all(PDO $pdo): array
{
    $out = [];
    try { foreach (rr_all($pdo, "SELECT city FROM retail_route_cfg") as $r) { $c = rr_cfg($pdo, (string)$r['city']); if ($c) $out[] = $c; } } catch (PDOException $e) {}
    return $out;
}

/** active shops of a city */
function rr_shops(PDO $pdo, string $city): array
{
    $rows = rr_all($pdo, "SELECT s.shop_id, s.shop_name, s.owner_name, s.mobile, s.area, s.lat, s.lng FROM retail_shops s WHERE s.status = 'active' AND " . rr_city_where($pdo) . " = ? ORDER BY s.area, s.shop_name", [$city]);
    foreach ($rows as &$r) { $r['shop_id'] = (int)$r['shop_id']; $r['lat'] = $r['lat'] !== null && $r['lat'] !== '' ? (float)$r['lat'] : null; $r['lng'] = $r['lng'] !== null && $r['lng'] !== '' ? (float)$r['lng'] : null; }
    unset($r);
    return $rows;
}
function rr_km(float $a, float $b, float $c, float $d): float
{
    $r = 6371.0; $x = deg2rad($c - $a); $y = deg2rad($d - $b);
    $h = sin($x / 2) ** 2 + cos(deg2rad($a)) * cos(deg2rad($c)) * sin($y / 2) ** 2;
    return 2 * $r * asin(min(1.0, sqrt($h)));
}

/** all shops in walking order: area after area (nearest area next), and inside an area the nearest shop next (pinned shops first) */
function rr_order(array $shops): array
{
    $areas = [];
    foreach ($shops as $s) { $k = rr_akey($s['area']); if (!isset($areas[$k])) $areas[$k] = ['key' => $k, 'shops' => [], 'lat' => 0.0, 'lng' => 0.0, 'n' => 0]; $areas[$k]['shops'][] = $s; if ($s['lat'] !== null && $s['lng'] !== null) { $areas[$k]['lat'] += $s['lat']; $areas[$k]['lng'] += $s['lng']; $areas[$k]['n']++; } }
    $pinned = []; $other = [];
    foreach ($areas as $k => $a) { if ($a['n'] > 0) { $a['lat'] /= $a['n']; $a['lng'] /= $a['n']; $pinned[] = $a; } else $other[] = $a; }
    $seq = [];
    if ($pinned) {
        $mLa = 0.0; $mLn = 0.0; foreach ($pinned as $a) { $mLa += $a['lat']; $mLn += $a['lng']; } $mLa /= count($pinned); $mLn /= count($pinned);
        $bi = 0; $bd = -1.0; foreach ($pinned as $i => $a) { $d = rr_km($mLa, $mLn, $a['lat'], $a['lng']); if ($d > $bd) { $bd = $d; $bi = $i; } }   // start at the edge of the city
        $cur = $pinned[$bi]; unset($pinned[$bi]); $seq[] = $cur;
        while ($pinned) { $bi = null; $bd = 1e12; foreach ($pinned as $i => $a) { $d = rr_km($cur['lat'], $cur['lng'], $a['lat'], $a['lng']); if ($d < $bd) { $bd = $d; $bi = $i; } } $cur = $pinned[$bi]; unset($pinned[$bi]); $seq[] = $cur; }
    }
    usort($other, function ($a, $b) { return ($a['key'] === '' ? 1 : 0) <=> ($b['key'] === '' ? 1 : 0) ?: strcmp($a['key'], $b['key']); });
    foreach ($other as $a) $seq[] = $a;
    $out = []; $pLa = null; $pLn = null;
    foreach ($seq as $a) {
        $pin = array_values(array_filter($a['shops'], function ($s) { return $s['lat'] !== null && $s['lng'] !== null; }));
        $nop = array_values(array_filter($a['shops'], function ($s) { return $s['lat'] === null || $s['lng'] === null; }));
        while ($pin) {
            $bi = 0;
            if ($pLa !== null) { $bd = 1e12; foreach ($pin as $i => $s) { $d = rr_km($pLa, $pLn, $s['lat'], $s['lng']); if ($d < $bd) { $bd = $d; $bi = $i; } } }
            $s = $pin[$bi]; array_splice($pin, $bi, 1); $out[] = $s; $pLa = $s['lat']; $pLn = $s['lng'];
        }
        usort($nop, function ($x, $y) { return strcasecmp((string)$x['shop_name'], (string)$y['shop_name']); });
        foreach ($nop as $s) $out[] = $s;
    }
    return $out;
}

/** with an office: areas by DIRECTION from the office (a sweep around it, starting after the widest empty gap), so each day is one side of the city */
function rr_order_office(array $shops, array $office): array
{
    $areas = [];
    foreach ($shops as $s) { $k = rr_akey($s['area']); if (!isset($areas[$k])) $areas[$k] = ['key' => $k, 'shops' => [], 'lat' => 0.0, 'lng' => 0.0, 'n' => 0]; $areas[$k]['shops'][] = $s; if ($s['lat'] !== null && $s['lng'] !== null) { $areas[$k]['lat'] += $s['lat']; $areas[$k]['lng'] += $s['lng']; $areas[$k]['n']++; } }
    $pinned = []; $other = []; $cos = cos(deg2rad($office['lat']));
    foreach ($areas as $a) { if ($a['n'] > 0) { $a['lat'] /= $a['n']; $a['lng'] /= $a['n']; $a['ang'] = atan2(($a['lng'] - $office['lng']) * $cos, $a['lat'] - $office['lat']); $pinned[] = $a; } else $other[] = $a; }
    usort($pinned, function ($x, $y) { return $x['ang'] <=> $y['ang']; });
    $n = count($pinned);
    if ($n > 1) {   // start the sweep right after the widest empty direction, so no day is cut across it
        $gi = 0; $gw = -1.0;
        for ($i = 0; $i < $n; $i++) { $next = $pinned[($i + 1) % $n]['ang'] + ($i + 1 === $n ? 2 * M_PI : 0); $w = $next - $pinned[$i]['ang']; if ($w > $gw) { $gw = $w; $gi = $i; } }
        $pinned = array_merge(array_slice($pinned, $gi + 1), array_slice($pinned, 0, $gi + 1));
    }
    usort($other, function ($a, $b) { return ($a['key'] === '' ? 1 : 0) <=> ($b['key'] === '' ? 1 : 0) ?: strcmp($a['key'], $b['key']); });
    $out = [];
    foreach (array_merge($pinned, $other) as $a) {
        usort($a['shops'], function ($x, $y) use ($office) {   // inside an area: nearer to the office first (the day's loop re-orders it anyway)
            $dx = $x['lat'] !== null ? rr_km($office['lat'], $office['lng'], $x['lat'], $x['lng']) : 1e9; $dy = $y['lat'] !== null ? rr_km($office['lat'], $office['lng'], $y['lat'], $y['lng']) : 1e9;
            return $dx <=> $dy ?: strcasecmp((string)$x['shop_name'], (string)$y['shop_name']);
        });
        foreach ($a['shops'] as $s) $out[] = $s;
    }
    return $out;
}

/** one day as a loop office → … → office: nearest-next, then 2-opt; shops without a pin go last (area by area). $fixed = ids that must stay first (⭐) */
function rr_loop(array $list, ?array $office, array $fixed = []): array
{
    if (!$office) return $list;
    $first = []; $pin = []; $nop = [];
    foreach ($list as $s) { if (in_array($s['shop_id'], $fixed, true)) $first[] = $s; elseif ($s['lat'] !== null && $s['lng'] !== null) $pin[] = $s; else $nop[] = $s; }
    $route = []; $cLa = $office['lat']; $cLn = $office['lng'];
    foreach ($first as $s) if ($s['lat'] !== null) { $cLa = $s['lat']; $cLn = $s['lng']; }
    while ($pin) { $bi = 0; $bd = 1e12; foreach ($pin as $i => $s) { $d = rr_km($cLa, $cLn, $s['lat'], $s['lng']); if ($d < $bd) { $bd = $d; $bi = $i; } } $s = $pin[$bi]; array_splice($pin, $bi, 1); $route[] = $s; $cLa = $s['lat']; $cLn = $s['lng']; }
    $n = count($route);
    if ($n > 2) {   // 2-opt on the closed loop (office at both ends): undo crossings
        $P = function ($i) use (&$route, $office, $n, $first) { if ($i < 0) { $l = null; foreach ($first as $f) if ($f['lat'] !== null) $l = $f; return $l ? [$l['lat'], $l['lng']] : [$office['lat'], $office['lng']]; } if ($i >= $n) return [$office['lat'], $office['lng']]; return [$route[$i]['lat'], $route[$i]['lng']]; };
        $D = function ($a, $b) { return rr_km($a[0], $a[1], $b[0], $b[1]); };
        for ($pass = 0, $better = true; $better && $pass < 40; $pass++) {
            $better = false;
            for ($i = 0; $i < $n - 1; $i++) for ($k = $i + 1; $k < $n; $k++) {
                $a = $P($i - 1); $b = $P($i); $c = $P($k); $d = $P($k + 1);
                if ($D($a, $c) + $D($b, $d) < $D($a, $b) + $D($c, $d) - 1e-6) { $seg = array_reverse(array_slice($route, $i, $k - $i + 1)); array_splice($route, $i, $k - $i + 1, $seg); $better = true; }
            }
        }
    }
    usort($nop, function ($x, $y) { return strcasecmp((string)$x['area'], (string)$y['area']) ?: strcasecmp((string)$x['shop_name'], (string)$y['shop_name']); });
    return array_merge($first, $route, $nop);
}
/** the km of a day's loop (pinned shops only): office → shops → office */
function rr_loop_km(array $list, ?array $office): float
{
    if (!$office) return 0.0; $km = 0.0; $la = $office['lat']; $ln = $office['lng'];
    foreach ($list as $s) if ($s['lat'] !== null && $s['lng'] !== null) { $km += rr_km($la, $ln, $s['lat'], $s['lng']); $la = $s['lat']; $ln = $s['lng']; }
    return round($km + rr_km($la, $ln, $office['lat'], $office['lng']), 1);
}
/** where an extra stop (carried forward / 2nd visit) fits best in a day's loop: the place that adds the fewest km (never above a ⭐ shop). Returns the index. */
function rr_best_slot(array $list, array $s, ?array $office): int
{
    $n = count($list); if (!$office || $s['lat'] === null || $s['lng'] === null) return $n;
    $pri = 0; foreach ($list as $x) { if (!empty($x['priority'])) $pri++; else break; }
    $pins = []; foreach ($list as $i => $x) if ($x['lat'] !== null && $x['lng'] !== null) $pins[$i] = [$x['lat'], $x['lng']];
    $o = [$office['lat'], $office['lng']]; $best = $n; $bc = 1e12; $prev = $o; $idx = array_keys($pins); $last = $idx ? end($idx) : -1;
    for ($i = 0; $i <= $last + 1; $i++) {
        if ($i > 0 && isset($pins[$i - 1])) $prev = $pins[$i - 1];
        if ($i < $pri) continue;
        $next = $o; for ($k = $i; $k <= $last; $k++) if (isset($pins[$k])) { $next = $pins[$k]; break; }
        $c = rr_km($prev[0], $prev[1], $s['lat'], $s['lng']) + rr_km($s['lat'], $s['lng'], $next[0], $next[1]) - rr_km($prev[0], $prev[1], $next[0], $next[1]);
        if ($c < $bc - 1e-9) { $bc = $c; $best = $i; }
    }
    return max($best, $pri);
}

/** cut the walking order into $days routes of about the same size, cutting where an area ends when that is close (so an area stays on one day) */
function rr_split(array $ordered, int $days): array
{
    $n = count($ordered); $routes = array_fill(0, $days, []);
    if (!$n) return $routes;
    $keys = array_map(function ($s) { return rr_akey($s['area']); }, $ordered);
    $cuts = []; $prev = 0;
    for ($i = 1; $i < $days; $i++) {
        $avg = ($n - $prev) / ($days - $i + 1); $t = $prev + (int)round($avg); $tol = max(1, (int)round(0.25 * $avg));   // what is left, shared by the days that are left
        $lo = $prev + 1; $hi = $n - ($days - $i);
        if ($hi < $lo) { $cuts[] = min($n, max($prev, $t)); $prev = end($cuts); continue; }
        $best = max($lo, min($hi, $t)); $bd = PHP_INT_MAX;
        for ($b = max($lo, $t - $tol); $b <= min($hi, $t + $tol); $b++) { if ($b > 0 && $b < $n && $keys[$b - 1] !== $keys[$b]) { $d = abs($b - $t); if ($d < $bd) { $bd = $d; $best = $b; } } }
        $cuts[] = $best; $prev = $best;
    }
    $cuts[] = $n; $from = 0;
    foreach ($cuts as $r => $c) { $routes[$r] = array_slice($ordered, $from, max(0, $c - $from)); $from = max($from, $c); }
    return $routes;
}

/** make the routes of a city (again): every active shop on one route. ⭐ flags and "display pending" flags are kept when asked */
function rr_make(PDO $pdo, string $city, int $days, string $start, bool $keep, string $who): array
{
    $days = max(1, min(31, $days));
    $old = []; if ($keep) foreach (rr_all($pdo, "SELECT shop_id, priority, disp_flag FROM retail_route_stop WHERE city = ?", [$city]) as $r) $old[(int)$r['shop_id']] = $r;
    $opt = rr_opts($pdo, $city); $off = $opt['office']; $shops = rr_shops($pdo, $city);
    $routes = rr_split($off ? rr_order_office($shops, $off) : rr_order($shops), $days); $now = date('Y-m-d H:i:s'); $n = 0;
    if ($off) foreach ($routes as $ri => $list) $routes[$ri] = rr_loop($list, $off, array_values(array_filter(array_map(function ($s) use ($old) { return !empty($old[$s['shop_id']]['priority']) ? $s['shop_id'] : 0; }, $list))));
    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM retail_route_stop WHERE city = ?")->execute([$city]);
        $ins = $pdo->prepare("INSERT INTO retail_route_stop (city, route_no, shop_id, sort_no, priority, disp_flag, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)");
        foreach ($routes as $ri => $list) foreach ($list as $i => $s) { $o = $old[$s['shop_id']] ?? null; $ins->execute([$city, $ri + 1, $s['shop_id'], $i + 1, $o ? (int)$o['priority'] : 0, $o ? (int)$o['disp_flag'] : 0, $now]); $n++; }
        if (rr_all($pdo, "SELECT city FROM retail_route_cfg WHERE city = ?", [$city])) $pdo->prepare("UPDATE retail_route_cfg SET start_date = ?, days = ?, learned = '[]', made_by = ?, made_at = ? WHERE city = ?")->execute([$start, $days, mb_substr($who, 0, 100), $now, $city]);   // the office, due limit and must-visit rule stay
        else $pdo->prepare("INSERT INTO retail_route_cfg (city, start_date, days, learned, made_by, made_at) VALUES (?, ?, ?, '[]', ?, ?)")->execute([$city, $start, $days, mb_substr($who, 0, 100), $now]);
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    return ['shops' => $n, 'sizes' => array_map('count', $routes)];
}

/** the stops of each route in the order they are walked: ⭐ first, then the route order */
function rr_stops(PDO $pdo, string $city): array
{
    $out = [];
    foreach (rr_all($pdo, "SELECT shop_id, route_no, sort_no, priority, disp_flag FROM retail_route_stop WHERE city = ? ORDER BY route_no, priority DESC, sort_no, stop_id", [$city]) as $r)
        $out[(int)$r['route_no']][] = ['shop_id' => (int)$r['shop_id'], 'sort_no' => (int)$r['sort_no'], 'priority' => (int)$r['priority'], 'disp_flag' => (int)$r['disp_flag']];
    return $out;
}
function rr_renumber(PDO $pdo, string $city, int $route, array $ids): void
{
    $u = $pdo->prepare("UPDATE retail_route_stop SET route_no = ?, sort_no = ?, updated_at = ? WHERE city = ? AND shop_id = ?"); $now = date('Y-m-d H:i:s');
    foreach (array_values($ids) as $i => $sid) $u->execute([$route, $i + 1, $now, $city, (int)$sid]);
}

/** shops that left the city / became inactive come off; a new shop joins the route that already has most shops of its area (else the shortest one) */
function rr_refresh(PDO $pdo, string $city, array $cfg): array
{
    $shops = rr_shops($pdo, $city); $byId = []; foreach ($shops as $s) $byId[$s['shop_id']] = $s;
    $have = []; foreach (rr_all($pdo, "SELECT shop_id FROM retail_route_stop WHERE city = ?", [$city]) as $r) $have[(int)$r['shop_id']] = 1;
    $gone = array_diff(array_keys($have), array_keys($byId)); $added = 0;
    if ($gone) $pdo->exec("DELETE FROM retail_route_stop WHERE city = " . $pdo->quote($city) . " AND shop_id IN (" . implode(',', array_map('intval', $gone)) . ")");
    $new = array_diff(array_keys($byId), array_keys($have));
    if ($new) {
        $stops = rr_stops($pdo, $city); $days = (int)$cfg['days'];
        foreach ($new as $sid) {
            $k = rr_akey($byId[$sid]['area']); $best = 0; $bestN = -1; $short = 1; $shortN = PHP_INT_MAX;
            for ($r = 1; $r <= $days; $r++) {
                $list = $stops[$r] ?? []; $same = 0;
                foreach ($list as $x) if (isset($byId[$x['shop_id']]) && rr_akey($byId[$x['shop_id']]['area']) === $k) $same++;
                if ($k !== '' && $same > $bestN && $same > 0) { $best = $r; $bestN = $same; }
                if (count($list) < $shortN) { $short = $r; $shortN = count($list); }
            }
            $route = $best ?: $short; $list = $stops[$route] ?? []; $pos = count($list);
            if ($best) { foreach ($list as $i => $x) if (isset($byId[$x['shop_id']]) && rr_akey($byId[$x['shop_id']]['area']) === $k) $pos = $i + 1; }
            array_splice($list, $pos, 0, [['shop_id' => $sid, 'sort_no' => 0, 'priority' => 0, 'disp_flag' => 0]]);
            $pdo->prepare("INSERT INTO retail_route_stop (city, route_no, shop_id, sort_no, priority, disp_flag, updated_at) VALUES (?, ?, ?, 0, 0, 0, ?)")->execute([$city, $route, $sid, date('Y-m-d H:i:s')]);
            rr_renumber($pdo, $city, $route, array_column($list, 'shop_id'));
            $stops[$route] = $list; $added++;
        }
    }
    return ['added' => $added, 'removed' => count($gone)];
}

/** which route is walked on a date (0 = before the routes start) */
function rr_route_for(array $cfg, string $date): int
{
    $d = rr_diff($cfg['start_date'], $date);
    return $d < 0 ? 0 : ($d % (int)$cfg['days']) + 1;
}

/** the first visit of each shop between two dates (photo visits and done plan rows) */
function rr_visits(PDO $pdo, array $ids, string $from, string $to): array
{
    $out = []; if (!$ids) return $out; $in = implode(',', array_map('intval', $ids));
    foreach (rr_all($pdo, "SELECT v.shop_id, v.visit_at, e.full_name FROM retail_visits v LEFT JOIN employees e ON e.employee_id = v.employee_id WHERE v.shop_id IN ($in) AND v.visit_at >= ? AND v.visit_at <= ? ORDER BY v.visit_at", [$from . ' 00:00:00', $to . ' 23:59:59']) as $r) {
        $sid = (int)$r['shop_id']; if (!isset($out[$sid])) $out[$sid] = ['at' => (string)$r['visit_at'], 'by' => (string)($r['full_name'] ?? ''), 'n' => 0]; $out[$sid]['n']++;
    }
    foreach (rr_all($pdo, "SELECT shop_id, plan_date, done_at FROM retail_visit_plan WHERE shop_id IN ($in) AND status = 'done' AND plan_date >= ? AND plan_date <= ?", [$from, $to]) as $r) {
        $sid = (int)$r['shop_id']; if (!isset($out[$sid])) $out[$sid] = ['at' => (string)($r['done_at'] ?: substr((string)$r['plan_date'], 0, 10) . ' 12:00:00'), 'by' => '', 'n' => 1];
    }
    return $out;
}

/** the route learns the order a salesman really walked on a day: ⭐ first, then the shops he visited (in his order), then the rest */
function rr_learn(PDO $pdo, string $city, array &$cfg): int
{
    if (!empty($cfg['office'])) return 0;   // 🏢 with an office pin the map decides the order of the day, not the order somebody walked
    $today = rr_today(); $days = (int)$cfg['days']; $changed = 0; $learned = $cfg['learned'];
    $stops = rr_stops($pdo, $city);
    for ($k = $days; $k >= 0; $k--) {
        $d = rr_add($today, -$k); $r = rr_route_for($cfg, $d); if (!$r || empty($stops[$r])) continue;
        $ids = array_column($stops[$r], 'shop_id'); $in = implode(',', array_map('intval', $ids));
        $seen = [];
        foreach (rr_all($pdo, "SELECT shop_id, MIN(visit_at) AS t FROM retail_visits WHERE shop_id IN ($in) AND visit_at >= ? AND visit_at <= ? GROUP BY shop_id ORDER BY t", [$d . ' 00:00:00', $d . ' 23:59:59']) as $v) $seen[] = (int)$v['shop_id'];
        if (count($seen) < 2) continue;   // one visit says nothing about the order
        $sig = implode(',', $seen);
        if (($learned[$d] ?? '') === $sig) continue;
        $pri = []; $rest = [];
        foreach ($stops[$r] as $x) { if ($x['priority']) $pri[] = $x['shop_id']; elseif (!in_array($x['shop_id'], $seen, true)) $rest[] = $x['shop_id']; }
        $order = array_merge($pri, array_values(array_filter($seen, function ($s) use ($pri) { return !in_array($s, $pri, true); })), $rest);
        rr_renumber($pdo, $city, $r, $order); $learned[$d] = $sig; $changed++;
        $stops = rr_stops($pdo, $city);
    }
    if ($changed) {
        ksort($learned); $learned = array_slice($learned, -40, null, true);
        $pdo->prepare("UPDATE retail_route_cfg SET learned = ? WHERE city = ?")->execute([json_encode($learned), $city]); $cfg['learned'] = $learned;
    }
    return $changed;
}

/** every visit (photo visit or a done plan row) of these shops between two dates: shop => sorted list of 'Y-m-d H:i:s' (with who) */
function rr_visit_list(PDO $pdo, array $ids, string $from, string $to): array
{
    $out = []; if (!$ids) return $out; $in = implode(',', array_map('intval', $ids));
    foreach (rr_all($pdo, "SELECT v.shop_id, v.visit_at, e.full_name FROM retail_visits v LEFT JOIN employees e ON e.employee_id = v.employee_id WHERE v.shop_id IN ($in) AND v.visit_at >= ? AND v.visit_at <= ? ORDER BY v.visit_at", [$from . ' 00:00:00', $to . ' 23:59:59']) as $r) $out[(int)$r['shop_id']][] = ['at' => (string)$r['visit_at'], 'by' => (string)($r['full_name'] ?? '')];
    foreach (rr_all($pdo, "SELECT shop_id, plan_date, done_at FROM retail_visit_plan WHERE shop_id IN ($in) AND status = 'done' AND plan_date >= ? AND plan_date <= ?", [$from, $to]) as $r) $out[(int)$r['shop_id']][] = ['at' => (string)($r['done_at'] ?: substr((string)$r['plan_date'], 0, 10) . ' 12:00:00'), 'by' => ''];
    foreach ($out as &$l) usort($l, function ($a, $b) { return strcmp($a['at'], $b['at']); });
    unset($l);
    return $out;
}
/** the first visit of a shop on or after $from and on or before $to (null = none) */
function rr_seen(array $list, string $from, string $to): ?array
{
    foreach ($list as $v) { $d = substr($v['at'], 0, 10); if ($d >= $from && $d <= $to) return $v; }
    return null;
}
/** 🔥 shops that order often: orders (sale / display) in the last 90 days >= the must-visit number */
function rr_must(PDO $pdo, array $ids, int $min): array
{
    $out = []; if (!$ids || $min <= 0) return $out; $in = implode(',', array_map('intval', $ids)); $today = rr_today();
    foreach (rr_all($pdo, "SELECT shop_id, COUNT(*) AS n FROM retail_orders WHERE shop_id IN ($in) AND order_type IN ('sale','display') AND order_date >= ? AND order_date <= ? GROUP BY shop_id", [rr_add($today, -90), $today]) as $r)
        if ((int)$r['n'] >= $min) $out[(int)$r['shop_id']] = (int)$r['n'];
    return $out;
}
/** the 2nd day of a 🔥 shop: half a cycle after its own day (only for cycles of 4 days or more) */
function rr_second_route(int $r, int $days): int { return $days < 4 ? 0 : ((($r - 1) + intdiv($days, 2)) % $days) + 1; }

/** the stops of each date, in walking order: its own shops + 🔥 2nd visits, and on TODAY the shops carried forward (their day passed, no visit since).
 *  returns [date => [['shop_id', 'kind' => route|second|carry, 'from' => date the shop was due, 'priority', 'disp_flag'], ...]] */
function rr_plan_days(PDO $pdo, string $city, array $cfg, array $dates, array &$ctx = null): array
{
    $D = (int)$cfg['days']; $today = rr_today(); $off = $cfg['office'] ?? null;
    $stops = rr_stops($pdo, $city); $shops = []; foreach (rr_shops($pdo, $city) as $s2) $shops[$s2['shop_id']] = $s2;
    $route = []; foreach ($stops as $r => $l) foreach ($l as $x) $route[$x['shop_id']] = $r + 0;
    $ids = array_keys($route); $must = rr_must($pdo, $ids, (int)($cfg['must_orders'] ?? 3));
    $vfrom = min(array_merge($dates, [rr_add($today, -$D - 1)])); $vis = rr_visit_list($pdo, $ids, $vfrom, $today);
    $ctx = ['stops' => $stops, 'shops' => $shops, 'must' => $must, 'visits' => $vis, 'route_of' => $route];
    $carry = [];
    $tr = rr_route_for($cfg, $today);
    if ($tr && in_array($today, $dates, true)) {   // what is carried to today
        $t = $tr - 1;
        foreach ($route as $sid => $r) {
            $i = $r - 1; if ($i === $t) continue;
            $due = rr_add($today, $i < $t ? -($t - $i) : -($t - $i + $D));
            if ($due < $cfg['start_date']) continue;
            if (!rr_seen($vis[$sid] ?? [], $due, $today)) $carry[$sid] = $due;
        }
    }
    $ctx['carry'] = $carry;
    $out = [];
    foreach ($dates as $date) {
        $r = rr_route_for($cfg, $date); $list = [];
        if (!$r) { $out[$date] = []; continue; }
        foreach ($stops[$r] ?? [] as $x) { if (!isset($shops[$x['shop_id']])) continue; $list[] = $shops[$x['shop_id']] + ['kind' => 'route', 'from' => $date, 'priority' => $x['priority'], 'disp_flag' => $x['disp_flag']]; }
        $extra = [];
        foreach ($must as $sid => $n) { if (!isset($shops[$sid]) || rr_second_route($route[$sid], $D) !== $r || $route[$sid] === $r) continue; $extra[] = $shops[$sid] + ['kind' => 'second', 'from' => $date, 'priority' => 0, 'disp_flag' => 0]; }
        if ($date === $today) foreach ($carry as $sid => $due) { if (!isset($shops[$sid])) continue; foreach ($extra as $k => $e) if ($e['shop_id'] === $sid) unset($extra[$k]); $extra[] = $shops[$sid] + ['kind' => 'carry', 'from' => $due, 'priority' => 0, 'disp_flag' => 0]; }
        foreach ($extra as $e) { $in = false; foreach ($list as $l) if ($l['shop_id'] === $e['shop_id']) $in = true; if ($in) continue; array_splice($list, rr_best_slot($list, $e, $off), 0, [$e]); }
        $out[$date] = $list;
    }
    return $out;
}

/** copy the route of a date into the Visits plan of that date (today or later): missing shops are added as Pending,
 *  pending shops this route added earlier that are no longer on it come off. Visits already done are never touched. */
function rr_sync_day(PDO $pdo, string $city, string $date, $emp = null): int
{
    if (!rr_ensure($pdo)) return 0;
    $cfg = rr_cfg($pdo, $city); if (!$cfg || $date < rr_today()) return 0;
    $r = rr_route_for($cfg, $date); if (!$r) return 0;
    rr_refresh($pdo, $city, $cfg);   // a shop added since then is already on its area's route
    $want = array_column(rr_plan_days($pdo, $city, $cfg, [$date])[$date] ?? [], 'shop_id');   // with the 🔥 2nd visits and (today) the shops carried forward
    $have = []; foreach (rr_all($pdo, "SELECT plan_id, shop_id FROM retail_visit_plan WHERE plan_date = ?", [$date]) as $x) $have[(int)$x['shop_id']] = (int)$x['plan_id'];
    $now = date('Y-m-d H:i:s'); $n = 0;
    foreach (rr_all($pdo, "SELECT y.plan_id, p.shop_id, p.status, p.approval FROM retail_route_synced y JOIN retail_visit_plan p ON p.plan_id = y.plan_id WHERE y.city = ? AND y.plan_date = ?", [$city, $date]) as $x) {
        if (in_array((int)$x['shop_id'], $want, true)) continue;
        if ((string)$x['status'] !== 'pending' || (string)($x['approval'] ?? '') !== '') continue;
        $pdo->prepare("DELETE FROM retail_visit_plan WHERE plan_id = ?")->execute([(int)$x['plan_id']]);
        $pdo->prepare("DELETE FROM retail_route_synced WHERE plan_id = ?")->execute([(int)$x['plan_id']]); unset($have[(int)$x['shop_id']]);
    }
    $ins = $pdo->prepare("INSERT INTO retail_visit_plan (plan_date, shop_id, status, note, created_by, created_at) VALUES (?, ?, 'pending', '', ?, ?)");
    $mark = $pdo->prepare("INSERT INTO retail_route_synced (plan_id, city, plan_date) VALUES (?, ?, ?)");
    $seq = null; try { $pdo->query("SELECT plan_id FROM rf_plan_seq LIMIT 1"); $seq = $pdo->prepare("REPLACE INTO rf_plan_seq (plan_id, seq) VALUES (?, ?)"); } catch (Throwable $e) { $seq = null; }
    foreach ($want as $i => $sid) {
        if (!isset($have[$sid])) { $ins->execute([$date, $sid, $emp ?: null, $now]); $pid = (int)$pdo->lastInsertId(); $mark->execute([$pid, $city, $date]); $have[$sid] = $pid; $n++; }
        if ($seq) { try { $seq->execute([$have[$sid], $i + 1]); } catch (Throwable $e) {} }   // the Retail Field phone list walks the route order
    }
    return $n;
}
/** every city that has routes: copy its route of this date into the Visits plan */
function rr_sync_all(PDO $pdo, string $date): void
{
    if (!rr_ensure($pdo)) return;
    foreach (rr_cfg_all($pdo) as $c) { try { rr_sync_day($pdo, (string)$c['city'], $date); } catch (Throwable $e) { error_log('rr_sync_day: ' . $e->getMessage()); } }
}
/** the Visits plan rows get their place on the route (route, position, ⭐) so the page lists them in route order */
function rr_annotate(PDO $pdo, array $day): array
{
    if (!rr_ensure($pdo) || empty($day['rows'])) return $day;
    $date = (string)($day['date'] ?? rr_today()); $pos = [];
    foreach (rr_cfg_all($pdo) as $c) {
        $r = rr_route_for($c, $date); if (!$r) continue;
        foreach (rr_plan_days($pdo, (string)$c['city'], $c, [$date])[$date] ?? [] as $i => $x) $pos[$x['shop_id']] = ['route' => $r, 'pos' => $i + 1, 'pri' => $x['priority'], 'kind' => $x['kind']];   // with the carried-forward shops and 🔥 2nd visits in their place
    }
    foreach ($day['rows'] as &$row) { $p = $pos[(int)$row['shop_id']] ?? null; $row['route_no'] = $p ? $p['route'] : 0; $row['route_pos'] = $p ? $p['pos'] : 0; $row['route_pri'] = $p ? $p['pri'] : 0; $row['route_kind'] = $p ? $p['kind'] : ''; }
    unset($row);
    return $day;
}

/** what the board shows for each shop: orders, money, display pieces, perfumes missing from the display */
function rr_shop_facts(PDO $pdo, array $ids, string $from, string $to): array
{
    $out = []; if (!$ids) return $out; $in = implode(',', array_map('intval', $ids));
    foreach ($ids as $id) $out[(int)$id] = ['orders' => 0, 'order_amt' => 0.0, 'order_qty' => 0, 'paid' => 0.0, 'balance' => 0.0, 'disp_pcs' => 0, 'disp_todo' => 0, 'missing' => [], 'list_n' => 0];
    foreach (rr_all($pdo, "SELECT shop_id, COUNT(*) AS n, SUM(qty) AS q, SUM(billed_total) AS t FROM retail_orders WHERE shop_id IN ($in) AND order_type IN ('sale','display') AND order_date >= ? AND order_date <= ? GROUP BY shop_id", [$from, $to]) as $r) { $s = (int)$r['shop_id']; $out[$s]['orders'] = (int)$r['n']; $out[$s]['order_qty'] = (int)$r['q']; $out[$s]['order_amt'] = round((float)$r['t'], 2); }
    try { foreach (rr_all($pdo, "SELECT shop_id, SUM(amount) AS a FROM retail_payments WHERE shop_id IN ($in) AND pay_date >= ? AND pay_date <= ? GROUP BY shop_id", [$from, $to]) as $r) $out[(int)$r['shop_id']]['paid'] = round((float)$r['a'], 2); } catch (PDOException $e) {}
    foreach (rr_all($pdo, "SELECT shop_id, SUM(qty - delivered_qty) AS q FROM retail_orders WHERE shop_id IN ($in) AND order_type = 'display' AND qty > delivered_qty AND status <> 'returned' GROUP BY shop_id") as $r) $out[(int)$r['shop_id']]['disp_todo'] = max(0, (int)$r['q']);
    if (function_exists('retail_ledger_balances')) { try { foreach (retail_ledger_balances($pdo, array_map('intval', $ids)) as $sid => $b) if (isset($out[(int)$sid])) $out[(int)$sid]['balance'] = round((float)$b, 2); } catch (Throwable $e) {} }
    $lists = []; try { foreach (rr_all($pdo, "SELECT shop_id, perfume FROM retail_shop_perfumes WHERE shop_id IN ($in) ORDER BY sort_no, id") as $r) $lists[(int)$r['shop_id']][] = trim((string)$r['perfume']); } catch (PDOException $e) {}
    foreach ($ids as $id) {
        $id = (int)$id; $rows = function_exists('retail_display_rows') ? retail_display_rows($pdo, $id) : [];
        $on = []; $pcs = 0; foreach ($rows as $d) { if ((int)$d['qty'] > 0) { $pcs += (int)$d['qty']; $on[mb_strtolower(trim((string)$d['product_name']))] = 1; } }
        $out[$id]['disp_pcs'] = $pcs; $want = array_values(array_unique(array_filter($lists[$id] ?? [], 'strlen'))); $out[$id]['list_n'] = count($want);
        if ($want) foreach ($want as $p) if (!isset($on[mb_strtolower($p)])) $out[$id]['missing'][] = $p;
    }
    return $out;
}

/** one cycle of the board: $c = 0 the cycle of today (or the first one when the routes start later), 1 the next, -1 the last */
function rr_board(PDO $pdo, string $city, int $c): array
{
    $cfg = rr_cfg($pdo, $city); $today = rr_today();
    $base = ['city' => $city, 'today' => $today, 'tomorrow' => rr_add($today, 1), 'has_route' => (bool)$cfg, 'active_shops' => count(rr_shops($pdo, $city))] + rr_opts($pdo, $city, $cfg ?: null);
    if (!$cfg || !rr_all($pdo, "SELECT 1 FROM retail_route_stop WHERE city = ? LIMIT 1", [$city])) return array_merge($base, ['has_route' => false, 'days' => []]);   // settings saved, routes not made yet
    $ch = rr_refresh($pdo, $city, $cfg); $learned = rr_learn($pdo, $city, $cfg);
    try { rr_sync_day($pdo, $city, $today); } catch (Throwable $e) { error_log('rr_sync_day: ' . $e->getMessage()); }
    $D = (int)$cfg['days']; $now = rr_diff($cfg['start_date'], $today); $ci = $now < 0 ? 0 : intdiv($now, $D);
    $cyc = max(0, $ci + $c); $cs = rr_add($cfg['start_date'], $cyc * $D); $ce = rr_add($cs, $D - 1); $off = $cfg['office']; $dueLim = (float)$cfg['due_limit'];
    $dates = []; for ($r = 1; $r <= $D; $r++) $dates[] = rr_add($cs, $r - 1);
    $thisCycle = $today >= $cs && $today <= $ce;
    $ctx = null; $plan = rr_plan_days($pdo, $city, $cfg, $dates, $ctx);
    $ids = array_keys($ctx['route_of']); $vis = $ctx['visits'];
    if ($cs < rr_add($today, -$D - 1)) $vis = rr_visit_list($pdo, $ids, $cs, min($ce, $today));   // an older cycle: its own visits
    $facts = rr_shop_facts($pdo, $ids, $cs, $ce); $carry = $thisCycle ? $ctx['carry'] : [];
    $days = []; $tot = ['shops' => 0, 'visited' => 0, 'missed' => 0, 'carried' => 0, 'orders' => 0, 'order_amt' => 0.0, 'paid' => 0.0, 'balance' => 0.0, 'red' => 0, 'must' => 0, 'km' => 0.0];
    foreach ($dates as $di => $date) {
        $r = $di + 1; $cards = []; $walk = []; $moved = [];
        $sum = ['shops' => 0, 'visited' => 0, 'missed' => 0, 'moved' => 0, 'carried' => 0, 'second' => 0, 'disp' => 0, 'missing' => 0, 'red' => 0, 'orders' => 0, 'order_amt' => 0.0, 'paid' => 0.0, 'balance' => 0.0];
        foreach ($plan[$date] ?? [] as $x) {
            $sid = $x['shop_id']; $f = $facts[$sid] ?? ['orders' => 0, 'order_amt' => 0.0, 'order_qty' => 0, 'paid' => 0.0, 'balance' => 0.0, 'disp_pcs' => 0, 'disp_todo' => 0, 'missing' => [], 'list_n' => 0];
            $kind = $x['kind']; $dispPend = $x['disp_flag'] || $f['disp_todo'] > 0;
            $v = $kind === 'route' ? rr_seen($vis[$sid] ?? [], $cs, min($ce, $today)) : ($kind === 'second' ? rr_seen($vis[$sid] ?? [], $date, min($ce, $today)) : null);
            /* ⏩ carried forward to today: it is shown there */ if ($kind === 'route' && !$v && $date < $today && isset($carry[$sid])) { $moved[] = ['shop_id' => $sid, 'name' => (string)$x['shop_name']]; $sum['moved']++; continue; }
            $st = $v ? ($dispPend ? 'disp' : 'done') : ($kind === 'carry' ? 'carry' : ($date < $today ? 'missed' : ($date === $today ? 'today' : 'next')));
            $high = $f['balance'] > $dueLim + 0.5;
            $cards[] = ['shop_id' => $sid, 'pos' => count($cards) + 1, 'name' => (string)$x['shop_name'], 'owner' => (string)$x['owner_name'], 'mobile' => (string)$x['mobile'], 'area' => (string)$x['area'],
                'lat' => $x['lat'], 'lng' => $x['lng'], 'priority' => (int)$x['priority'], 'disp_flag' => (int)$x['disp_flag'], 'status' => $st, 'kind' => $kind, 'due_date' => $kind === 'carry' ? $x['from'] : null,
                'late_days' => $kind === 'carry' ? rr_diff($x['from'], $today) : 0, 'route_day' => $ctx['route_of'][$sid] ?? $r, 'high_due' => $high, 'must' => isset($ctx['must'][$sid]), 'must_orders' => $ctx['must'][$sid] ?? 0,
                'visited_at' => $v ? $v['at'] : null, 'visited_by' => $v ? $v['by'] : '', 'early' => $v && substr($v['at'], 0, 10) !== $date ? substr($v['at'], 0, 10) : null] + $f;
            $walk[] = $x;
            $sum['shops']++; if ($v) $sum['visited']++; if ($st === 'missed' && $kind === 'route') $sum['missed']++; if ($kind === 'carry') $sum['carried']++; if ($kind === 'second') $sum['second']++;
            if ($dispPend) $sum['disp']++; if ($f['missing']) $sum['missing']++; if ($high) $sum['red']++;
            if ($kind === 'route') { $sum['orders'] += $f['orders']; $sum['order_amt'] += $f['order_amt']; $sum['paid'] += $f['paid']; $sum['balance'] += max(0, $f['balance']); }
        }
        $km = rr_loop_km($walk, $off);
        foreach (['visited', 'missed', 'orders', 'order_amt', 'paid', 'balance', 'red'] as $k) $tot[$k] += $sum[$k];
        $tot['shops'] += $sum['shops'] - $sum['carried'] - $sum['second'] + $sum['moved']; $tot['carried'] += $sum['carried']; $tot['km'] += $km;
        $days[] = ['route_no' => $r, 'date' => $date, 'is_today' => $date === $today, 'past' => $date < $today, 'cards' => $cards, 'moved' => $moved, 'sum' => $sum, 'km' => $km, 'map_url' => rr_map_url($walk, $off)];
    }
    $tot['must'] = count($ctx['must']); $tot['km'] = round($tot['km'], 1);
    return $base + ['start_date' => $cfg['start_date'], 'days_n' => $D, 'cycle' => $cyc + 1, 'cycle_from' => $cs, 'cycle_to' => $ce, 'today_cycle' => $cyc === $ci && $now >= 0,
        'can_prev' => $cyc > 0, 'made_by' => (string)$cfg['made_by'], 'made_at' => $cfg['made_at'], 'days' => $days, 'totals' => $tot, 'changes' => $ch + ['learned' => $learned]];
}
/** Google Maps directions of a day: office → the pinned shops in order → office (Google takes up to about 25 points: longer days are cut) */
function rr_map_url(array $list, ?array $office): string
{
    $pts = []; foreach ($list as $s) if ($s['lat'] !== null && $s['lng'] !== null) $pts[] = round($s['lat'], 6) . ',' . round($s['lng'], 6);
    if (!$pts) return '';
    if ($office) { $o = round($office['lat'], 6) . ',' . round($office['lng'], 6); $pts = array_merge([$o], array_slice($pts, 0, 23), [$o]); }
    return 'https://www.google.com/maps/dir/' . implode('/', $pts);
}

function rr_move(PDO $pdo, string $city, int $sid, int $route, int $index): void
{
    $cfg = rr_cfg($pdo, $city); if (!$cfg) throw new RuntimeException('Make the routes first.');
    if ($route < 1 || $route > (int)$cfg['days']) throw new RuntimeException('That day is not on the route.');
    $chk = rr_all($pdo, "SELECT priority FROM retail_route_stop WHERE city = ? AND shop_id = ?", [$city, $sid]); if (!$chk) throw new RuntimeException('That shop is not on a route.');
    $list = array_values(array_filter(rr_stops($pdo, $city)[$route] ?? [], function ($x) use ($sid) { return $x['shop_id'] !== $sid; }));
    $ids = array_column($list, 'shop_id'); $index = max(0, min(count($ids), $index));
    array_splice($ids, $index, 0, [$sid]);
    rr_renumber($pdo, $city, $route, $ids);
}

/** retail.route_* actions (called from api.php after the login and the 'retail' permission check) */
function rr_dispatch(PDO $pdo, string $action, array $auth): void
{
    if (!rr_ensure($pdo)) json_response(['error' => 'Could not create the route tables.'], 500);
    $in = $_SERVER['REQUEST_METHOD'] === 'POST' ? json_input() : [];
    $city = rr_city($pdo, (string)($_GET['city'] ?? ($in['city'] ?? '')));
    $err = function ($m, $c = 422) { json_response(['error' => $m], $c); };
    try {
        switch ($action) {
            case 'retail.route_board':
                json_response(rr_board($pdo, $city, (int)($_GET['c'] ?? 0)));
                break;
            case 'retail.route_make':
                $days = (int)($in['days'] ?? 10); if ($days < 1 || $days > 31) $err('Days must be 1 to 31.');
                $start = (string)($in['start_date'] ?? ''); if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start)) $start = rr_add(rr_today(), 1);
                if (!rr_shops($pdo, $city)) $err('No active shop in ' . ($city ?: 'this city') . ' yet.');
                $who = (string)($auth['username'] ?? '');
                $r = rr_make($pdo, $city, $days, $start, !array_key_exists('keep_priority', $in) || !empty($in['keep_priority']), $who);
                json_response(['message' => $r['shops'] . ' shops of ' . $city . ' put on ' . $days . ' routes, from ' . date('d M', strtotime($start)) . '.', 'sizes' => $r['sizes']] + rr_board($pdo, $city, 0));
                break;
            case 'retail.route_move':
                rr_move($pdo, $city, (int)($in['shop_id'] ?? 0), (int)($in['route_no'] ?? 0), (int)($in['index'] ?? 0));
                json_response(['message' => 'Moved.'] + rr_board($pdo, $city, (int)($in['c'] ?? 0)));
                break;
            case 'retail.route_flag':
                $sid = (int)($in['shop_id'] ?? 0); $set = []; $a = [];
                if (array_key_exists('priority', $in)) { $set[] = 'priority = ?'; $a[] = !empty($in['priority']) ? 1 : 0; }
                if (array_key_exists('disp_flag', $in)) { $set[] = 'disp_flag = ?'; $a[] = !empty($in['disp_flag']) ? 1 : 0; }
                if (!$set) $err('Nothing to change.');
                $a[] = date('Y-m-d H:i:s'); $a[] = $city; $a[] = $sid;
                $pdo->prepare("UPDATE retail_route_stop SET " . implode(', ', $set) . ", updated_at = ? WHERE city = ? AND shop_id = ?")->execute($a);
                json_response(['message' => 'Saved.'] + rr_board($pdo, $city, (int)($in['c'] ?? 0)));
                break;
            case 'retail.route_settings':   // 🏢 office pin, due limit (red), must-visit rule — saved without making the routes again
                $lat = isset($in['office_lat']) && $in['office_lat'] !== '' ? (float)$in['office_lat'] : null; $lng = isset($in['office_lng']) && $in['office_lng'] !== '' ? (float)$in['office_lng'] : null;
                if (!empty($in['office_link']) && function_exists('retail_parse_location')) { $p = retail_parse_location((string)$in['office_link']); if (!$p) $err('Could not read a location from that link. Paste a Google Maps link of the office, or "21.19, 72.78".'); $lat = (float)$p['lat']; $lng = (float)$p['lng']; }
                if (($lat === null) !== ($lng === null) || ($lat !== null && (abs($lat) > 90 || abs($lng) > 180))) $err('The office pin is not valid.');
                if (!rr_cfg($pdo, $city)) $pdo->prepare("INSERT INTO retail_route_cfg (city, start_date, days, learned, made_by, made_at) VALUES (?, ?, 10, '[]', '', NULL)")->execute([$city, rr_add(rr_today(), 1)]);
                $set = []; $a = [];
                if ($lat !== null) { $set[] = 'office_lat = ?'; $a[] = $lat; $set[] = 'office_lng = ?'; $a[] = $lng; }
                if (array_key_exists('office_name', $in)) { $set[] = 'office_name = ?'; $a[] = mb_substr(trim((string)$in['office_name']), 0, 120); }
                if (array_key_exists('due_limit', $in)) { $v = (float)$in['due_limit']; if ($v < 0) $err('The due limit cannot be below 0.'); $set[] = 'due_limit = ?'; $a[] = $v; }
                if (array_key_exists('must_orders', $in)) { $v = (int)$in['must_orders']; if ($v < 0 || $v > 100) $err('Must visit: 0 (off) to 100 orders.'); $set[] = 'must_orders = ?'; $a[] = $v; }
                if ($set) { $a[] = $city; $pdo->prepare("UPDATE retail_route_cfg SET " . implode(', ', $set) . " WHERE city = ?")->execute($a); }
                json_response(['message' => 'Saved.'] + rr_board($pdo, $city, (int)($in['c'] ?? 0)));
                break;
            case 'retail.route_clear':
                $pdo->prepare("DELETE FROM retail_route_stop WHERE city = ?")->execute([$city]);
                $pdo->prepare("DELETE FROM retail_route_cfg WHERE city = ?")->execute([$city]);
                json_response(['message' => 'Routes of ' . $city . ' removed.'] + rr_board($pdo, $city, 0));
                break;
            default:
                $err('Unknown route action.', 404);
        }
    } catch (RuntimeException $e) { $err($e->getMessage()); }
}
