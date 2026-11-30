<?php
/**
 * 🎁 HOLIDAY WORK OFFER (owner 30 Nov): "work all 5 Diwali holiday days → ₹500 extra with the salary".
 * Admin / HR make an offer in Salary: name, from–to dates, ₹, "all days" (₹ once if he came on EVERY day) or "per day" (₹ for each day he came),
 * the salary month it is paid in, and who it is for (everyone or chosen people). "Came" = a punch-in that day.
 * The money is added on the salary by itself (Salary, My salary): Final pay = earned − penalties + offers.
 */
function ho_tables(PDO $pdo): bool
{
    static $ok = null; if ($ok !== null) return $ok;
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS hol_offers (id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(120) NOT NULL, date_from DATE NOT NULL, date_to DATE NOT NULL,
        amount DECIMAL(10,2) NOT NULL DEFAULT 0, mode VARCHAR(10) NOT NULL DEFAULT 'all', pay_month CHAR(7) NOT NULL, emp_ids TEXT NULL, by_name VARCHAR(120) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL, KEY k_ho_month (pay_month)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); $ok = true; }
    catch (Throwable $e) { error_log('ho_tables: ' . $e->getMessage()); $ok = false; }
    return $ok;
}
function ho_emps(array $o): array { $a = json_decode((string)($o['emp_ids'] ?? ''), true); return is_array($a) ? array_values(array_map('intval', $a)) : []; }
function ho_days(array $o): array { $d = []; for ($x = (string)$o['date_from']; $x <= (string)$o['date_to']; $x = date('Y-m-d', strtotime($x . ' +1 day'))) $d[] = $x; return $d; }
/** One employee against one offer: ['days' => came, 'of' => total, 'missed' => [dates], 'amount' => ₹ (0 = not earned yet / not earned)]. */
function ho_eval(PDO $pdo, array $o, int $empId): array
{
    $all = ho_days($o); $q = $pdo->prepare("SELECT DISTINCT punch_date FROM attendance WHERE employee_id = ? AND punch_date BETWEEN ? AND ? AND punch_in IS NOT NULL");
    $q->execute([$empId, $o['date_from'], $o['date_to']]); $came = array_flip(array_map('strval', $q->fetchAll(PDO::FETCH_COLUMN)));
    $n = 0; $missed = []; foreach ($all as $d) { if (isset($came[$d])) $n++; else $missed[] = $d; }
    $amt = (float)$o['amount']; $pay = (string)$o['mode'] === 'per_day' ? round($amt * $n, 2) : ($n === count($all) && $all ? $amt : 0.0);
    return ['days' => $n, 'of' => count($all), 'missed' => $missed, 'amount' => $pay];
}
/** The offer lines paid on one employee's salary month. */
function ho_items(PDO $pdo, int $empId, string $month): array
{
    if (!ho_tables($pdo)) return []; $out = [];
    try { $q = $pdo->prepare("SELECT * FROM hol_offers WHERE pay_month = ? ORDER BY date_from, id"); $q->execute([$month]);
        foreach ($q->fetchAll() as $o) { $em = ho_emps($o); if ($em && !in_array($empId, $em, true)) continue; $e = ho_eval($pdo, $o, $empId); if ($e['amount'] <= 0) continue;
            $out[] = ['id' => (int)$o['id'], 'title' => (string)$o['title'], 'days' => $e['days'], 'of' => $e['of'], 'mode' => (string)$o['mode'], 'amount' => $e['amount']]; } }
    catch (Throwable $e) { error_log('ho_items: ' . $e->getMessage()); }
    return $out;
}
function ho_handle(PDO $pdo, string $action): void
{
    $auth = require_auth(); require_role(['Admin', 'HR'], $auth);
    if (!ho_tables($pdo)) json_response(['error' => 'Holiday offers are not available on this server.'], 500);
    if ($action === 'hol_offer.list') {
        $emps = $pdo->query("SELECT employee_id, full_name, employee_code FROM employees WHERE status != 'ex' ORDER BY full_name")->fetchAll();
        $offers = [];
        foreach ($pdo->query("SELECT * FROM hol_offers ORDER BY date_from DESC, id DESC LIMIT 40")->fetchAll() as $o) {
            $em = ho_emps($o); $people = [];
            foreach ($emps as $e) { $id = (int)$e['employee_id']; if ($em && !in_array($id, $em, true)) continue; $v = ho_eval($pdo, $o, $id);
                if (!$em && $v['days'] === 0) continue;      // everyone: only the people who came at least one day are listed
                $people[] = ['id' => $id, 'name' => (string)$e['full_name'], 'days' => $v['days'], 'of' => $v['of'], 'missed' => $v['missed'], 'amount' => $v['amount']]; }
            usort($people, fn($a, $b) => [$b['amount'] > 0, $b['days']] <=> [$a['amount'] > 0, $a['days']]);
            $offers[] = ['id' => (int)$o['id'], 'title' => (string)$o['title'], 'from' => (string)$o['date_from'], 'to' => (string)$o['date_to'], 'amount' => (float)$o['amount'], 'mode' => (string)$o['mode'],
                'pay_month' => (string)$o['pay_month'], 'emp_ids' => $em, 'people' => $people, 'total' => round(array_sum(array_column($people, 'amount')), 2), 'earned_n' => count(array_filter($people, fn($p) => $p['amount'] > 0))];
        }
        json_response(['offers' => $offers, 'employees' => array_map(fn($e) => ['id' => (int)$e['employee_id'], 'name' => (string)$e['full_name'], 'code' => (string)$e['employee_code']], $emps)]);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['error' => 'Method not allowed.'], 405);
    $in = json_input();
    if ($action === 'hol_offer.delete') { $pdo->prepare("DELETE FROM hol_offers WHERE id = ?")->execute([(int)($in['id'] ?? 0)]); json_response(['ok' => true, 'message' => 'Offer removed.']); }
    if ($action === 'hol_offer.save') {
        $t = trim(mb_substr((string)($in['title'] ?? ''), 0, 120)); $f = (string)($in['from'] ?? ''); $to = (string)($in['to'] ?? ''); $amt = round((float)($in['amount'] ?? 0), 2);
        $mode = ($in['mode'] ?? '') === 'per_day' ? 'per_day' : 'all'; $pm = (string)($in['pay_month'] ?? '');
        if ($t === '') json_response(['error' => 'Give the offer a name (like Diwali 5 days).'], 422);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $f) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $to < $f) json_response(['error' => 'Choose the From and To dates (To on or after From).'], 422);
        if ((strtotime($to) - strtotime($f)) / 86400 > 40) json_response(['error' => 'An offer can be at most 40 days long.'], 422);
        if ($amt <= 0 || $amt > 100000) json_response(['error' => 'Type the ₹ amount.'], 422);
        if (!preg_match('/^\d{4}-\d{2}$/', $pm)) $pm = substr($to, 0, 7);
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)($in['emp_ids'] ?? [])))));
        $id = (int)($in['id'] ?? 0); $by = (string)($auth['full_name'] ?? $auth['username'] ?? '');
        if ($id > 0) $pdo->prepare("UPDATE hol_offers SET title = ?, date_from = ?, date_to = ?, amount = ?, mode = ?, pay_month = ?, emp_ids = ? WHERE id = ?")->execute([$t, $f, $to, $amt, $mode, $pm, json_encode($ids), $id]);
        else $pdo->prepare("INSERT INTO hol_offers (title, date_from, date_to, amount, mode, pay_month, emp_ids, by_name, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")->execute([$t, $f, $to, $amt, $mode, $pm, json_encode($ids), $by, date('Y-m-d H:i:s')]);
        json_response(['ok' => true, 'message' => 'Offer saved. It is added on the ' . date('F Y', strtotime($pm . '-01')) . ' salary of everyone who earned it.']);
    }
    json_response(['error' => 'Unknown action.'], 404);
}
