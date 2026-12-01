<?php
/**
 * ➕ EXTRA PAY BY HAND (owner 30 Nov): Admin / HR add money to anyone's salary, any time — overtime, a holiday worked (Diwali ₹500 a day),
 * an offer, anything — with the day and the reason. It goes on the salary of that day's month: Final pay = earned − penalties + extras.
 */
function sx_tables(PDO $pdo): bool
{
    static $ok = null; if ($ok !== null) return $ok;
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS salary_extras (id INT AUTO_INCREMENT PRIMARY KEY, employee_id INT NOT NULL, on_date DATE NOT NULL, amount DECIMAL(10,2) NOT NULL,
        reason VARCHAR(200) NOT NULL DEFAULT '', by_name VARCHAR(120) NOT NULL DEFAULT '', created_at DATETIME NOT NULL, KEY k_sx_emp (employee_id, on_date)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); $ok = true; }
    catch (Throwable $e) { error_log('sx_tables: ' . $e->getMessage()); $ok = false; }
    return $ok;
}
/** The extras on one employee's salary month. */
function sx_items(PDO $pdo, int $empId, string $month): array
{
    if (!sx_tables($pdo)) return [];
    try { $q = $pdo->prepare("SELECT id, on_date, amount, reason, by_name FROM salary_extras WHERE employee_id = ? AND on_date BETWEEN ? AND ? ORDER BY on_date, id");
        $q->execute([$empId, $month . '-01', date('Y-m-t', strtotime($month . '-01'))]);
        return array_map(fn($r) => ['id' => (int)$r['id'], 'date' => (string)$r['on_date'], 'amount' => (float)$r['amount'], 'reason' => (string)$r['reason'], 'by' => (string)$r['by_name']], $q->fetchAll()); }
    catch (Throwable $e) { error_log('sx_items: ' . $e->getMessage()); return []; }
}
function sx_handle(PDO $pdo, string $action): void
{
    $auth = require_auth(); require_role(['Admin', 'HR'], $auth);
    if (!sx_tables($pdo)) json_response(['error' => 'Extra pay is not available on this server.'], 500);
    if ($action === 'salary_extra.list') {
        $m = (string)($_GET['month'] ?? date('Y-m')); if (!preg_match('/^\d{4}-\d{2}$/', $m)) $m = date('Y-m');
        $q = $pdo->prepare("SELECT x.id, x.employee_id, x.on_date, x.amount, x.reason, x.by_name, e.full_name FROM salary_extras x LEFT JOIN employees e ON e.employee_id = x.employee_id WHERE x.on_date BETWEEN ? AND ? ORDER BY x.on_date DESC, x.id DESC");
        $q->execute([$m . '-01', date('Y-m-t', strtotime($m . '-01'))]);
        $rows = array_map(fn($r) => ['id' => (int)$r['id'], 'employee_id' => (int)$r['employee_id'], 'name' => (string)($r['full_name'] ?? '—'), 'date' => (string)$r['on_date'], 'amount' => (float)$r['amount'], 'reason' => (string)$r['reason'], 'by' => (string)$r['by_name']], $q->fetchAll());
        $emps = $pdo->query("SELECT e.employee_id, e.full_name, e.employee_code FROM employees e LEFT JOIN departments d ON d.department_id = e.department_id WHERE e.status != 'ex' AND e.monthly_salary > 0 AND COALESCE(d.department_name, '') NOT LIKE '%sales%' ORDER BY e.full_name")->fetchAll();
        json_response(['rows' => $rows, 'total' => round(array_sum(array_column($rows, 'amount')), 2), 'employees' => array_map(fn($e) => ['id' => (int)$e['employee_id'], 'name' => (string)$e['full_name'], 'code' => (string)$e['employee_code']], $emps)]);
    }
    if ($action === 'salary_extra.punched') {      // 🤖 auto: date-wise, who punched in (HRMS) between two days
        $f = (string)($_GET['from'] ?? ''); $t = (string)($_GET['to'] ?? $f); if ($t === '') $t = $f;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $f) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $t) || $t < $f) json_response(['error' => 'Choose the From and To days.'], 422);
        if ((strtotime($t) - strtotime($f)) / 86400 > 31) json_response(['error' => 'At most 31 days at a time.'], 422);
        // owner 1 Dec: only the FIXED-salary staff — the sales team (a department with "sales" in its name) is left out
        $q = $pdo->prepare("SELECT DISTINCT a.punch_date, e.employee_id, e.full_name FROM attendance a JOIN employees e ON e.employee_id = a.employee_id AND e.status != 'ex' AND e.monthly_salary > 0
            LEFT JOIN departments d ON d.department_id = e.department_id
            WHERE a.punch_date BETWEEN ? AND ? AND a.punch_in IS NOT NULL AND COALESCE(d.department_name, '') NOT LIKE '%sales%' ORDER BY a.punch_date, e.full_name"); $q->execute([$f, $t]);
        $why = trim((string)($_GET['reason'] ?? '')); $has = [];
        if ($why !== '') { $h = $pdo->prepare("SELECT employee_id, on_date FROM salary_extras WHERE on_date BETWEEN ? AND ? AND reason = ?"); $h->execute([$f, $t, $why]); foreach ($h->fetchAll() as $r) $has[$r['employee_id'] . '|' . $r['on_date']] = 1; }
        $days = []; for ($d = $f; $d <= $t; $d = date('Y-m-d', strtotime($d . ' +1 day'))) $days[$d] = [];
        foreach ($q->fetchAll() as $r) $days[(string)$r['punch_date']][] = ['id' => (int)$r['employee_id'], 'name' => (string)$r['full_name'], 'done' => isset($has[$r['employee_id'] . '|' . $r['punch_date']]) ? 1 : 0];
        $out = []; foreach ($days as $d => $p) $out[] = ['date' => $d, 'people' => $p];
        json_response(['days' => $out]);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['error' => 'Method not allowed.'], 405);
    $in = json_input();
    if ($action === 'salary_extra.delete') { $pdo->prepare("DELETE FROM salary_extras WHERE id = ?")->execute([(int)($in['id'] ?? 0)]); json_response(['ok' => true, 'message' => 'Removed.']); }
    if ($action === 'salary_extra.edit') {      // fix a mistake: the ₹, the reason or the day
        $id = (int)($in['id'] ?? 0); $q = $pdo->prepare("SELECT * FROM salary_extras WHERE id = ?"); $q->execute([$id]); $r = $q->fetch(); if (!$r) json_response(['error' => 'Not found (maybe already removed).'], 404);
        $amt = round((float)($in['amount'] ?? $r['amount']), 2); $why = trim(mb_substr((string)($in['reason'] ?? $r['reason']), 0, 200)); $d = (string)($in['date'] ?? $r['on_date']);
        if ($amt <= 0 || $amt > 100000) json_response(['error' => 'Type the ₹ amount.'], 422);
        if ($why === '') json_response(['error' => 'Write the reason.'], 422);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) json_response(['error' => 'Choose the day.'], 422);
        $by = (string)($auth['full_name'] ?? $auth['username'] ?? '');
        $pdo->prepare("UPDATE salary_extras SET amount = ?, reason = ?, on_date = ?, by_name = ? WHERE id = ?")->execute([$amt, $why, $d, $by, $id]);
        json_response(['ok' => true, 'message' => 'Changed: ₹' . number_format($amt, 0) . ' · ' . $why . '.']);
    }
    if ($action === 'salary_extra.add') {
        // 🤖 auto (who punched in): exact [employee, day] pairs; the same reason on the same day is never added twice
        if (is_array($in['pairs'] ?? null)) {
            $amt = round((float)($in['amount'] ?? 0), 2); $why = trim(mb_substr((string)($in['reason'] ?? ''), 0, 200));
            if ($amt <= 0 || $amt > 100000) json_response(['error' => 'Type the ₹ amount.'], 422);
            if ($why === '') json_response(['error' => 'Write the reason (like Diwali holiday worked).'], 422);
            if (count($in['pairs']) > 3000) json_response(['error' => 'Too many at once.'], 422);
            $by = (string)($auth['full_name'] ?? $auth['username'] ?? ''); $now = date('Y-m-d H:i:s'); $n = 0; $skip = 0;
            $ex = $pdo->prepare("SELECT 1 FROM salary_extras WHERE employee_id = ? AND on_date = ? AND reason = ? LIMIT 1");
            $ins = $pdo->prepare("INSERT INTO salary_extras (employee_id, on_date, amount, reason, by_name, created_at) VALUES (?, ?, ?, ?, ?, ?)");
            foreach ($in['pairs'] as $pr) { $id = (int)($pr[0] ?? 0); $d = (string)($pr[1] ?? ''); if ($id <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) continue;
                $ex->execute([$id, $d, $why]); if ($ex->fetchColumn()) { $skip++; continue; } $ins->execute([$id, $d, $amt, $why, $by, $now]); $n++; }
            if (!$n && !$skip) json_response(['error' => 'Nobody chosen.'], 422);
            json_response(['ok' => true, 'message' => 'Added: ' . $n . ' × ₹' . number_format($amt, 0) . ' = ₹' . number_format($n * $amt, 0) . ($skip ? ' (' . $skip . ' already had it, skipped)' : '') . '. It is on the salary now.']);
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)($in['employee_ids'] ?? [])))));
        $dates = array_values(array_unique(array_filter(array_map('strval', (array)($in['dates'] ?? [])), fn($d) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d))));
        $amt = round((float)($in['amount'] ?? 0), 2); $why = trim(mb_substr((string)($in['reason'] ?? ''), 0, 200));
        if (!$ids) json_response(['error' => 'Choose who gets it.'], 422);
        if (!$dates) json_response(['error' => 'Choose the day.'], 422);
        if (count($dates) > 31) json_response(['error' => 'At most 31 days at a time.'], 422);
        if ($amt <= 0 || $amt > 100000) json_response(['error' => 'Type the ₹ amount.'], 422);
        if ($why === '') json_response(['error' => 'Write the reason (like Diwali holiday worked, Overtime).'], 422);
        $by = (string)($auth['full_name'] ?? $auth['username'] ?? ''); $now = date('Y-m-d H:i:s'); $n = 0;
        $ins = $pdo->prepare("INSERT INTO salary_extras (employee_id, on_date, amount, reason, by_name, created_at) VALUES (?, ?, ?, ?, ?, ?)");
        foreach ($ids as $id) foreach ($dates as $d) { $ins->execute([$id, $d, $amt, $why, $by, $now]); $n++; }
        json_response(['ok' => true, 'message' => 'Added: ' . $n . ' × ₹' . number_format($amt, 0) . ' = ₹' . number_format($n * $amt, 0) . '. It is on the salary now.']);
    }
    json_response(['error' => 'Unknown action.'], 404);
}
