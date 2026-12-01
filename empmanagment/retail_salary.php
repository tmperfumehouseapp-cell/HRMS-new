<?php
/**
 * retail_salary.php — Shop wholesale → 🧾 Salary (owner, 2 Dec): the monthly pay of the wholesale salespeople. ONLY Admin / HR (the salespeople never see it).
 *
 *   pay = fixed (₹13,000) + commission % (6%) of the money COLLECTED in the month from the shops of the person's city + adjustments (bonus / advance / fine)
 *   Collection = the Shops ledger payments (retail_payments) dated in the month, of the active and inactive shops of that city.
 *   Krish Patel → Surat, Ravi Kathik → Vadodara (put on the list by themselves the first time when their names are found; changed in ⚙ People).
 *
 *   retail.salary_get     ?month=YYYY-MM          every person: fixed, collection, commission, adjustments, total + visits, new orders, top shops, day by day
 *   retail.salary_person  POST {emp_id, city, fixed, pct, remove?}
 *   retail.salary_adj     POST {month, emp_id, amount, note} | {id, remove: 1}
 * Its own tables: retail_salary_people, retail_salary_adj. Loaded by api.php (one hook line, Admin / HR checked there). PHP 7.4 safe.
 */
if (defined('RSAL_LOADED')) { return; }
define('RSAL_LOADED', 1);

function rsal_all(PDO $pdo, string $sql, array $a = []): array { $st = $pdo->prepare($sql); $st->execute($a); return $st->fetchAll(PDO::FETCH_ASSOC); }
function rsal_ensure(PDO $pdo): void
{
    static $ok = false; if ($ok) return; $ok = true;
    $pdo->exec("CREATE TABLE IF NOT EXISTS retail_salary_people (emp_id INT NOT NULL PRIMARY KEY, city VARCHAR(60) NOT NULL DEFAULT '', fixed DECIMAL(12,2) NOT NULL DEFAULT 13000, pct DECIMAL(5,2) NOT NULL DEFAULT 6, active TINYINT NOT NULL DEFAULT 1, updated_at DATETIME NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS retail_salary_adj (id INT AUTO_INCREMENT PRIMARY KEY, month CHAR(7) NOT NULL, emp_id INT NOT NULL, amount DECIMAL(12,2) NOT NULL, note VARCHAR(160) NOT NULL DEFAULT '', by_name VARCHAR(100) NOT NULL DEFAULT '', at DATETIME NOT NULL, KEY idx_rsal_adj (month, emp_id))");
    // first use: Krish Patel (Surat) and Ravi Kathik (Vadodara), ₹13,000 + 6% of collection — only when the name points at exactly one employee
    if (!rsal_all($pdo, "SELECT 1 FROM retail_salary_people LIMIT 1") && (function_exists('setting_get') ? (string)setting_get($pdo, 'rsal_seeded', '') !== '1' : true)) {
        foreach ([['krish%patel%', 'Surat'], ['ravi%kat%', 'Vadodara']] as [$like, $city]) {
            $m = rsal_all($pdo, "SELECT employee_id FROM employees WHERE LOWER(full_name) LIKE ? AND COALESCE(status, '') <> 'ex'", [$like]);
            if (count($m) === 1) $pdo->prepare("INSERT IGNORE INTO retail_salary_people (emp_id, city, fixed, pct, active, updated_at) VALUES (?, ?, 13000, 6, 1, ?)")->execute([(int)$m[0]['employee_id'], $city, date('Y-m-d H:i:s')]);
        }
        if (function_exists('setting_set')) setting_set($pdo, 'rsal_seeded', '1');
    }
}
function rsal_city_sql(PDO $pdo): string { return function_exists('retail_city_sql') ? retail_city_sql($pdo, 's') : 's.city'; }

/** one month of one person */
function rsal_person(PDO $pdo, array $p, string $from, string $to, string $month): array
{
    $emp = (int)$p['emp_id']; $city = (string)$p['city']; $cs = rsal_city_sql($pdo);
    $name = (string)(rsal_all($pdo, "SELECT full_name FROM employees WHERE employee_id = ?", [$emp])[0]['full_name'] ?? ('#' . $emp));
    $coll = 0.0; $days = []; $byShop = [];
    foreach (rsal_all($pdo, "SELECT p.pay_date, p.amount, p.shop_id, s.shop_name FROM retail_payments p JOIN retail_shops s ON s.shop_id = p.shop_id WHERE $cs = ? AND p.pay_date >= ? AND p.pay_date <= ?", [$city, $from, $to]) as $r) {
        $a = (float)$r['amount']; $coll += $a; $d = substr((string)$r['pay_date'], 0, 10); $days[$d] = ($days[$d] ?? 0) + $a;
        $sid = (int)$r['shop_id']; if (!isset($byShop[$sid])) $byShop[$sid] = ['shop' => (string)$r['shop_name'], 'amount' => 0.0, 'n' => 0]; $byShop[$sid]['amount'] += $a; $byShop[$sid]['n']++;
    }
    usort($byShop, function ($a, $b) { return $b['amount'] <=> $a['amount']; });
    $orders = rsal_all($pdo, "SELECT COUNT(*) AS n, COALESCE(SUM(o.billed_total), 0) AS t FROM retail_orders o JOIN retail_shops s ON s.shop_id = o.shop_id WHERE $cs = ? AND o.order_type IN ('sale','display') AND o.order_date >= ? AND o.order_date <= ?", [$city, $from, $to])[0];
    $vis = rsal_all($pdo, "SELECT COUNT(*) AS n, COUNT(DISTINCT shop_id) AS shops, COUNT(DISTINCT DATE(visit_at)) AS days FROM retail_visits WHERE employee_id = ? AND visit_at >= ? AND visit_at <= ?", [$emp, $from . ' 00:00:00', $to . ' 23:59:59'])[0];
    $adj = array_map(function ($r) { return ['id' => (int)$r['id'], 'amount' => round((float)$r['amount'], 2), 'note' => (string)$r['note'], 'by' => (string)$r['by_name'], 'at' => (string)$r['at']]; }, rsal_all($pdo, "SELECT * FROM retail_salary_adj WHERE month = ? AND emp_id = ? ORDER BY id", [$month, $emp]));
    $adjT = 0.0; foreach ($adj as $x) $adjT += $x['amount'];
    $fixed = round((float)$p['fixed'], 2); $pct = (float)$p['pct']; $comm = round($coll * $pct / 100, 2);
    ksort($days);
    return ['emp_id' => $emp, 'name' => $name, 'city' => $city, 'fixed' => $fixed, 'pct' => $pct, 'collection' => round($coll, 2), 'commission' => $comm, 'adjustments' => $adj, 'adj_total' => round($adjT, 2),
        'total' => round($fixed + $comm + $adjT, 2), 'new_orders' => (int)$orders['n'], 'new_order_amt' => round((float)$orders['t'], 2),
        'visits' => (int)$vis['n'], 'shops_visited' => (int)$vis['shops'], 'days_worked' => (int)$vis['days'],
        'top_shops' => array_slice(array_map(function ($x) { $x['amount'] = round($x['amount'], 2); return $x; }, $byShop), 0, 10), 'shops_paid' => count($byShop),
        'per_day' => array_map(function ($d, $a) { return ['day' => $d, 'amount' => round($a, 2)]; }, array_keys($days), array_values($days))];
}

function rsal_dispatch(PDO $pdo, string $action, array $auth): void
{
    rsal_ensure($pdo);
    $isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'; $in = $isPost ? json_input() : [];
    $err = function ($m, $c = 422) { json_response(['error' => $m], $c); };
    $month = (string)($in['month'] ?? ($_GET['month'] ?? date('Y-m'))); if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) $month = date('Y-m');
    $get = function () use ($pdo, $month) {
        $from = $month . '-01'; $to = date('Y-m-t', strtotime($from)); $out = []; $tot = ['fixed' => 0.0, 'collection' => 0.0, 'commission' => 0.0, 'adj_total' => 0.0, 'total' => 0.0];
        foreach (rsal_all($pdo, "SELECT * FROM retail_salary_people WHERE active = 1 ORDER BY city, emp_id") as $p) { $r = rsal_person($pdo, $p, $from, $to, $month); $out[] = $r; foreach ($tot as $k => $v) $tot[$k] += $r[$k]; }
        $emps = array_map(function ($e) { return ['emp_id' => (int)$e['employee_id'], 'name' => (string)$e['full_name']]; }, rsal_all($pdo, "SELECT employee_id, full_name FROM employees WHERE COALESCE(status, '') <> 'ex' ORDER BY full_name"));
        $cities = function_exists('retail_cities_list') ? array_map(function ($c) { return (string)$c['name']; }, retail_cities_list($pdo)) : ['Surat', 'Vadodara'];
        return ['month' => $month, 'from' => $from, 'to' => $to, 'people' => $out, 'totals' => array_map(function ($v) { return round($v, 2); }, $tot), 'employees' => $emps, 'cities' => $cities,
            'rule' => 'Fixed + commission % of the money collected in the month from the shops of the person\'s city (Shops ledger payments) + adjustments.'];
    };
    switch ($action) {
        case 'retail.salary_get': json_response($get()); break;
        case 'retail.salary_person':
            if (!$isPost) $err('Method not allowed.', 405);
            $emp = (int)($in['emp_id'] ?? 0); if (!$emp || !rsal_all($pdo, "SELECT 1 FROM employees WHERE employee_id = ?", [$emp])) $err('Pick the employee.');
            if (!empty($in['remove'])) { $pdo->prepare("UPDATE retail_salary_people SET active = 0, updated_at = ? WHERE emp_id = ?")->execute([date('Y-m-d H:i:s'), $emp]); json_response(['message' => 'Removed from the salary list.'] + $get()); }
            $city = trim((string)($in['city'] ?? '')); if ($city === '') $err('Pick the city whose collection counts for this person.');
            $fixed = (float)($in['fixed'] ?? 13000); $pct = (float)($in['pct'] ?? 6);
            if ($fixed < 0 || $fixed > 1000000) $err('Fixed pay must be ₹0 to ₹10,00,000.'); if ($pct < 0 || $pct > 50) $err('Commission must be 0% to 50%.');
            $pdo->prepare("INSERT INTO retail_salary_people (emp_id, city, fixed, pct, active, updated_at) VALUES (?, ?, ?, ?, 1, ?) ON DUPLICATE KEY UPDATE city = VALUES(city), fixed = VALUES(fixed), pct = VALUES(pct), active = 1, updated_at = VALUES(updated_at)")
                ->execute([$emp, mb_substr($city, 0, 60), round($fixed, 2), round($pct, 2), date('Y-m-d H:i:s')]);
            json_response(['message' => 'Saved.'] + $get());
            break;
        case 'retail.salary_adj':
            if (!$isPost) $err('Method not allowed.', 405);
            if (!empty($in['remove'])) { $pdo->prepare("DELETE FROM retail_salary_adj WHERE id = ?")->execute([(int)($in['id'] ?? 0)]); json_response(['message' => 'Removed.'] + $get()); }
            $emp = (int)($in['emp_id'] ?? 0); $amt = round((float)($in['amount'] ?? 0), 2); $note = mb_substr(trim((string)($in['note'] ?? '')), 0, 160);
            if (!$emp || !rsal_all($pdo, "SELECT 1 FROM retail_salary_people WHERE emp_id = ? AND active = 1", [$emp])) $err('That person is not on the salary list.');
            if ($amt == 0.0 || abs($amt) > 1000000) $err('Enter the amount (+ bonus, − advance / fine).'); if (mb_strlen($note) < 2) $err('Write what it is for.');
            $pdo->prepare("INSERT INTO retail_salary_adj (month, emp_id, amount, note, by_name, at) VALUES (?, ?, ?, ?, ?, ?)")->execute([$month, $emp, $amt, $note, mb_substr((string)($auth['username'] ?? ''), 0, 100), date('Y-m-d H:i:s')]);
            json_response(['message' => 'Saved.'] + $get());
            break;
        default: $err('Unknown salary action.', 404);
    }
}
