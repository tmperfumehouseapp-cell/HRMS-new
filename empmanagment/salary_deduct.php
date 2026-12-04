<?php
/**
 * ➖ SALARY DEDUCTIONS (owner 2 Dec 2026): what is cut from a salary besides penalties, so the Salary page gives the same figure as the HR sheet.
 *   - PT (Professional Tax): the same ₹ for everybody, every month, by itself (₹200; Admin / HR can change the amount or switch one person off).
 *   - PF (Provident Fund) and ESIC: only for the people who have them; a ₹ amount a month each, set per person.
 *   - Advance / anything else typed by hand, with the day and a note: cut from the salary of that day's month.
 * Final pay = earned − penalties + extra pay − PT − PF − advances (never below ₹0). PT and PF start from the month in the setting
 * salary_deduct_from (2026-11) and are cut only in a month the person earned something.
 */
function sd_tables(PDO $pdo): bool
{
    static $ok = null; if ($ok !== null) return $ok;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS salary_deductions (id INT AUTO_INCREMENT PRIMARY KEY, employee_id INT NOT NULL, on_date DATE NOT NULL, kind VARCHAR(20) NOT NULL DEFAULT 'advance', amount DECIMAL(10,2) NOT NULL,
            reason VARCHAR(200) NOT NULL DEFAULT '', by_name VARCHAR(120) NOT NULL DEFAULT '', created_at DATETIME NOT NULL, KEY k_sd_emp (employee_id, on_date)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS salary_deduct_rules (employee_id INT NOT NULL PRIMARY KEY, pt_off TINYINT NOT NULL DEFAULT 0, pf DECIMAL(10,2) NOT NULL DEFAULT 0,
            by_name VARCHAR(120) NOT NULL DEFAULT '', updated_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // ESIC (owner 3 Dec): a ₹ amount a month for the people who have it, next to PF
        try { $pdo->exec("ALTER TABLE salary_deduct_rules ADD COLUMN esic DECIMAL(10,2) NOT NULL DEFAULT 0"); } catch (Throwable $e) { /* the column is already there */ }
        // PF as a % of the monthly salary (owner 3 Dec: "12% fixed, so it follows the salary by itself"); when set it wins over the ₹ amount
        try { $pdo->exec("ALTER TABLE salary_deduct_rules ADD COLUMN pf_pct DECIMAL(5,2) NOT NULL DEFAULT 0"); } catch (Throwable $e) { /* the column is already there */ }
        // 💵 ADVANCE LEDGER (owner 4 Dec): an advance given is NOT cut by itself; it waits as a balance. A "cut" is taken from that day's month salary and lowers the balance.
        $pdo->exec("CREATE TABLE IF NOT EXISTS salary_advances (id INT AUTO_INCREMENT PRIMARY KEY, employee_id INT NOT NULL, on_date DATE NOT NULL, kind VARCHAR(10) NOT NULL DEFAULT 'given', amount DECIMAL(10,2) NOT NULL,
            reason VARCHAR(200) NOT NULL DEFAULT '', by_name VARCHAR(120) NOT NULL DEFAULT '', created_at DATETIME NOT NULL, KEY k_sa_emp (employee_id, on_date), KEY k_sa_day (on_date)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $ok = true;
    } catch (Throwable $e) { error_log('sd_tables: ' . $e->getMessage()); $ok = false; }
    return $ok;
}
/** The shared settings: ['pt' => ₹ a month for everybody, 'from' => first month (YYYY-MM) PT / PF are cut]. */
function sd_cfg(PDO $pdo): array
{
    $pt = 200.0; $from = '2026-11';
    try { $pt = max(0.0, round((float)setting_get($pdo, 'salary_pt_amount', '200'), 2)); } catch (Throwable $e) { }
    try { $f = trim((string)setting_get($pdo, 'salary_deduct_from', '2026-11')); if (preg_match('/^\d{4}-\d{2}$/', $f)) $from = $f; } catch (Throwable $e) { }
    return ['pt' => $pt, 'from' => $from];
}
/** PURE: the deduction lines of one person for one month. $rule = ['pt_off' => 0/1, 'pf' => ₹], $rows = the hand-typed deductions of that month. */
function sd_calc(array $cfg, array $rule, array $rows, string $month, float $earned, float $monthly = 0.0): array
{
    $out = [];
    if ($earned > 0 && $month >= (string)($cfg['from'] ?? '2026-11')) {
        $pt = (float)($cfg['pt'] ?? 0); $pf = (float)($rule['pf'] ?? 0); $pfLabel = 'Provident Fund (PF)';
        $pct = (float)($rule['pf_pct'] ?? 0); if ($pct > 0) { $pf = $monthly > 0 ? round($monthly * $pct / 100) : 0.0; $pfLabel = 'Provident Fund (PF) ' . rtrim(rtrim(number_format($pct, 2, '.', ''), '0'), '.') . '% of ₹' . number_format($monthly, 0); }      // the % follows the monthly salary on the profile
        if ($pt > 0 && empty($rule['pt_off'])) $out[] = ['id' => 0, 'kind' => 'pt', 'label' => 'Professional Tax (PT)', 'date' => '', 'amount' => round($pt, 2)];
        if ($pf > 0) $out[] = ['id' => 0, 'kind' => 'pf', 'label' => $pfLabel, 'date' => '', 'amount' => round($pf, 2)];
        $es = (float)($rule['esic'] ?? 0); if ($es > 0) $out[] = ['id' => 0, 'kind' => 'esic', 'label' => 'ESIC', 'date' => '', 'amount' => round($es, 2)];
    }
    foreach ($rows as $r) {
        $k = (string)($r['kind'] ?? 'advance'); $why = trim((string)($r['reason'] ?? ''));
        $out[] = ['id' => (int)($r['id'] ?? 0), 'kind' => $k, 'label' => $k === 'advance' ? 'Advance' . ($why !== '' ? ' — ' . $why : '') : ($k === 'adv_cut' ? 'Advance cut' . ($why !== '' ? ' — ' . $why : '') : ($why !== '' ? $why : 'Deduction')), 'date' => (string)($r['on_date'] ?? ''), 'amount' => round((float)($r['amount'] ?? 0), 2)];
    }
    return $out;
}
/** The deductions on one employee's salary month (rules and rows are read once a request, for everybody). */
function sd_items(PDO $pdo, int $empId, string $month, float $earned, float $monthly = 0.0): array
{
    static $rules = null, $byMonth = [];
    if (!preg_match('/^\d{4}-\d{2}$/', $month) || !sd_tables($pdo)) return [];
    try {
        if ($rules === null) { $rules = []; foreach ($pdo->query("SELECT employee_id, pt_off, pf, esic, pf_pct FROM salary_deduct_rules")->fetchAll() as $r) $rules[(int)$r['employee_id']] = ['pt_off' => (int)$r['pt_off'], 'pf' => (float)$r['pf'], 'esic' => (float)$r['esic'], 'pf_pct' => (float)$r['pf_pct']]; }
        if (!isset($byMonth[$month])) {
            $byMonth[$month] = []; $q = $pdo->prepare("SELECT id, employee_id, on_date, kind, amount, reason FROM salary_deductions WHERE on_date BETWEEN ? AND ? ORDER BY on_date, id");
            $q->execute([$month . '-01', date('Y-m-t', strtotime($month . '-01'))]);
            foreach ($q->fetchAll() as $r) $byMonth[$month][(int)$r['employee_id']][] = $r;
            // the advance cuts of that month come out of the salary too (owner 4 Dec)
            $q = $pdo->prepare("SELECT id, employee_id, on_date, 'adv_cut' AS kind, amount, reason FROM salary_advances WHERE kind = 'cut' AND on_date BETWEEN ? AND ? ORDER BY on_date, id");
            $q->execute([$month . '-01', date('Y-m-t', strtotime($month . '-01'))]);
            foreach ($q->fetchAll() as $r) $byMonth[$month][(int)$r['employee_id']][] = $r;
        }
        return sd_calc(sd_cfg($pdo), $rules[$empId] ?? [], $byMonth[$month][$empId] ?? [], $month, $earned, $monthly);
    } catch (Throwable $e) { error_log('sd_items: ' . $e->getMessage()); return []; }
}
function sd_handle(PDO $pdo, string $action): void
{
    $auth = require_auth(); require_role(['Admin', 'HR'], $auth);
    if (!sd_tables($pdo)) json_response(['error' => 'Deductions are not available on this server.'], 500);
    $by = (string)($auth['full_name'] ?? $auth['username'] ?? ''); $now = date('Y-m-d H:i:s');
    if ($action === 'salary_deduct.list') {
        $m = (string)($_GET['month'] ?? date('Y-m')); if (!preg_match('/^\d{4}-\d{2}$/', $m)) $m = date('Y-m');
        $q = $pdo->prepare("SELECT x.id, x.employee_id, x.on_date, x.kind, x.amount, x.reason, x.by_name, e.full_name FROM salary_deductions x LEFT JOIN employees e ON e.employee_id = x.employee_id WHERE x.on_date BETWEEN ? AND ? ORDER BY x.on_date DESC, x.id DESC");
        $q->execute([$m . '-01', date('Y-m-t', strtotime($m . '-01'))]);
        $rows = array_map(fn($r) => ['id' => (int)$r['id'], 'employee_id' => (int)$r['employee_id'], 'name' => (string)($r['full_name'] ?? '—'), 'date' => (string)$r['on_date'], 'kind' => (string)$r['kind'], 'amount' => (float)$r['amount'], 'reason' => (string)$r['reason'], 'by' => (string)$r['by_name']], $q->fetchAll());
        $emps = $pdo->query("SELECT employee_id, full_name, employee_code FROM employees WHERE status != 'ex' ORDER BY full_name")->fetchAll();
        $people = $pdo->query("SELECT r.employee_id, r.pt_off, r.pf, r.esic, r.pf_pct, e.full_name, e.monthly_salary FROM salary_deduct_rules r JOIN employees e ON e.employee_id = r.employee_id WHERE (r.pt_off = 1 OR r.pf > 0 OR r.esic > 0 OR r.pf_pct > 0) AND e.status != 'ex' ORDER BY e.full_name")->fetchAll();
        $cfg = sd_cfg($pdo);
        json_response(['pt' => $cfg['pt'], 'from' => $cfg['from'], 'rows' => $rows, 'total' => round(array_sum(array_column($rows, 'amount')), 2),
            'people' => array_map(fn($p) => ['id' => (int)$p['employee_id'], 'name' => (string)$p['full_name'], 'pt_off' => (int)$p['pt_off'], 'pf' => (float)$p['pf'], 'esic' => (float)$p['esic'], 'pf_pct' => (float)$p['pf_pct'], 'monthly' => (float)$p['monthly_salary']], $people),
            'employees' => array_map(fn($e) => ['id' => (int)$e['employee_id'], 'name' => (string)$e['full_name'], 'code' => (string)$e['employee_code']], $emps)]);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['error' => 'Method not allowed.'], 405);
    $in = json_input();
    if ($action === 'salary_deduct.pt_save') {      // the PT amount for everybody
        $amt = round((float)($in['amount'] ?? -1), 2); if ($amt < 0 || $amt > 5000) json_response(['error' => 'Type the PT amount (0 to switch PT off for everybody).'], 422);
        setting_set($pdo, 'salary_pt_amount', (string)$amt);
        json_response(['ok' => true, 'message' => $amt > 0 ? 'PT is ₹' . number_format($amt, 0) . ' a month for everybody.' : 'PT is switched off for everybody.']);
    }
    if ($action === 'salary_deduct.rule_save') {      // one person: PT on / off and the PF amount
        $id = (int)($in['employee_id'] ?? 0); $off = !empty($in['pt_off']) ? 1 : 0; $pf = round((float)($in['pf'] ?? 0), 2); $es = round((float)($in['esic'] ?? 0), 2); $pct = round((float)($in['pf_pct'] ?? 0), 2);
        $q = $pdo->prepare("SELECT full_name FROM employees WHERE employee_id = ?"); $q->execute([$id]); $name = $q->fetchColumn(); if ($name === false) json_response(['error' => 'Choose the employee.'], 422);
        if ($pf < 0 || $pf > 100000) json_response(['error' => 'Type the PF amount a month (0 = no PF).'], 422);
        if ($pct < 0 || $pct > 50) json_response(['error' => 'Type the PF % (like 12; 0 = no %).'], 422);
        if ($es < 0 || $es > 100000) json_response(['error' => 'Type the ESIC amount a month (0 = no ESIC).'], 422);
        $pdo->prepare("INSERT INTO salary_deduct_rules (employee_id, pt_off, pf, esic, pf_pct, by_name, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE pt_off = VALUES(pt_off), pf = VALUES(pf), esic = VALUES(esic), pf_pct = VALUES(pf_pct), by_name = VALUES(by_name), updated_at = VALUES(updated_at)")->execute([$id, $off, $pf, $es, $pct, $by, $now]);
        json_response(['ok' => true, 'message' => $name . ': PT ' . ($off ? 'not cut' : 'cut') . ', PF ' . ($pct > 0 ? rtrim(rtrim(number_format($pct, 2, '.', ''), '0'), '.') . '% of the monthly salary' : ($pf > 0 ? '₹' . number_format($pf, 0) . ' a month' : 'none')) . ', ESIC ' . ($es > 0 ? '₹' . number_format($es, 0) . ' a month' : 'none') . '.']);
    }
    if ($action === 'salary_deduct.delete') { $pdo->prepare("DELETE FROM salary_deductions WHERE id = ?")->execute([(int)($in['id'] ?? 0)]); json_response(['ok' => true, 'message' => 'Removed.']); }
    if ($action === 'salary_deduct.add') {      // an advance (or another deduction) typed by hand
        $id = (int)($in['employee_id'] ?? 0); $d = (string)($in['date'] ?? ''); $amt = round((float)($in['amount'] ?? 0), 2); $why = trim(mb_substr((string)($in['reason'] ?? ''), 0, 200));
        $kind = (string)($in['kind'] ?? 'advance') === 'other' ? 'other' : 'advance';
        $q = $pdo->prepare("SELECT full_name FROM employees WHERE employee_id = ?"); $q->execute([$id]); $name = $q->fetchColumn(); if ($name === false) json_response(['error' => 'Choose who.'], 422);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) json_response(['error' => 'Choose the day.'], 422);
        if ($amt <= 0 || $amt > 500000) json_response(['error' => 'Type the ₹ amount.'], 422);
        if ($kind === 'other' && $why === '') json_response(['error' => 'Write what it is for.'], 422);
        $pdo->prepare("INSERT INTO salary_deductions (employee_id, on_date, kind, amount, reason, by_name, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)")->execute([$id, $d, $kind, $amt, $why, $by, $now]);
        json_response(['ok' => true, 'message' => $name . ': ₹' . number_format($amt, 0) . ' ' . ($kind === 'advance' ? 'advance' : 'deduction') . ' will be cut from the ' . date('F Y', strtotime($d)) . ' salary.']);
    }
    json_response(['error' => 'Unknown action.'], 404);
}

/** PURE: the advance balance still to be cut = everything given − everything cut. */
function sd_adv_balance(array $rows): float
{
    $b = 0.0; foreach ($rows as $r) $b += ((string)($r['kind'] ?? '') === 'cut' ? -1 : 1) * (float)($r['amount'] ?? 0);
    return round($b, 2);
}
/** 💵 The advance ledger of one person (person card): advance.list / advance.add / advance.delete — Admin / HR. */
function sd_adv_handle(PDO $pdo, string $action): void
{
    $auth = require_auth(); require_role(['Admin', 'HR'], $auth);
    if (!sd_tables($pdo)) json_response(['error' => 'Advances are not available on this server.'], 500);
    $rowsOf = function (int $id) use ($pdo): array { $q = $pdo->prepare("SELECT id, on_date, kind, amount, reason, by_name FROM salary_advances WHERE employee_id = ? ORDER BY on_date DESC, id DESC"); $q->execute([$id]); return $q->fetchAll(); };
    if ($action === 'advance.list') {
        $id = (int)($_GET['employee_id'] ?? 0); $rows = $rowsOf($id);
        $given = 0.0; $cut = 0.0; foreach ($rows as $r) { if ($r['kind'] === 'cut') $cut += (float)$r['amount']; else $given += (float)$r['amount']; }
        json_response(['given' => round($given, 2), 'cut' => round($cut, 2), 'balance' => sd_adv_balance($rows),
            'rows' => array_map(fn($r) => ['id' => (int)$r['id'], 'date' => (string)$r['on_date'], 'kind' => (string)$r['kind'], 'amount' => (float)$r['amount'], 'reason' => (string)$r['reason'], 'by' => (string)$r['by_name']], $rows)]);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['error' => 'Method not allowed.'], 405);
    $in = json_input(); $by = (string)($auth['full_name'] ?? $auth['username'] ?? '');
    if ($action === 'advance.add') {
        $id = (int)($in['employee_id'] ?? 0); $kind = (string)($in['kind'] ?? '') === 'cut' ? 'cut' : 'given'; $d = (string)($in['date'] ?? ''); $amt = round((float)($in['amount'] ?? 0), 2); $why = trim(mb_substr((string)($in['reason'] ?? ''), 0, 200));
        $q = $pdo->prepare("SELECT full_name FROM employees WHERE employee_id = ?"); $q->execute([$id]); $name = $q->fetchColumn(); if ($name === false) json_response(['error' => 'Choose who.'], 422);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) json_response(['error' => 'Choose the day.'], 422);
        if ($amt <= 0 || $amt > 500000) json_response(['error' => 'Type the ₹ amount.'], 422);
        $bal = sd_adv_balance($rowsOf($id));
        if ($kind === 'cut' && $amt > $bal + 0.001) json_response(['error' => 'Only ₹' . number_format($bal, 0) . ' advance is still due. A cut cannot be more than that.'], 422);
        $pdo->prepare("INSERT INTO salary_advances (employee_id, on_date, kind, amount, reason, by_name, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)")->execute([$id, $d, $kind, $amt, $why, $by, date('Y-m-d H:i:s')]);
        $nb = $kind === 'cut' ? $bal - $amt : $bal + $amt;
        json_response(['ok' => true, 'message' => $name . ': ' . ($kind === 'cut' ? '₹' . number_format($amt, 0) . ' will be cut from the ' . date('F Y', strtotime($d)) . ' salary.' : '₹' . number_format($amt, 0) . ' advance added.') . ' Still due: ₹' . number_format($nb, 0) . '.']);
    }
    if ($action === 'advance.delete') {
        $q = $pdo->prepare("SELECT employee_id, kind FROM salary_advances WHERE id = ?"); $q->execute([(int)($in['id'] ?? 0)]); $r = $q->fetch(); if (!$r) json_response(['error' => 'Already removed.'], 404);
        $rest = array_values(array_filter($rowsOf((int)$r['employee_id']), fn($x) => (int)$x['id'] !== (int)($in['id'] ?? 0)));
        if ($r['kind'] !== 'cut' && sd_adv_balance($rest) < -0.001) json_response(['error' => 'More has already been cut than the other advances. Remove a cut first.'], 422);
        $pdo->prepare("DELETE FROM salary_advances WHERE id = ?")->execute([(int)($in['id'] ?? 0)]);
        json_response(['ok' => true, 'message' => 'Removed. Still due: ₹' . number_format(sd_adv_balance($rest), 0) . '.']);
    }
    json_response(['error' => 'Unknown action.'], 404);
}
