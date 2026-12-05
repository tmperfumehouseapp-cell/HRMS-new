<?php
/**
 * 💰 PAYOUT (owner 1 Dec 2026): Budgeting → Payout. The month's salaries and fixed expenses in one list, with each person's / payee's bank details.
 *  - Bank details: a link (WhatsApp) where the employee or payee types them; only the Admin sees them (the list shows the last 4 digits).
 *  - Today's budget (₹5,00,000 …): the Admin picks people, the total cannot pass the budget left; "Make bank file" gives a CSV for the bank's bulk upload.
 *  - After the bank approves: "Mark paid" (with the UTR) — the row turns green. The owner sees paid / left at a glance. Only the Admin pays; Admin and HR see.
 * Actions po.* (loaded by api.php). po.bank_form / po.bank_save are PUBLIC (a token), everything else needs a login.
 */
function po_tables(PDO $pdo): bool
{
    static $ok = null; if ($ok !== null) return $ok;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS po_bank (pkey VARCHAR(80) PRIMARY KEY, name VARCHAR(160) NOT NULL DEFAULT '', holder VARCHAR(160) NOT NULL DEFAULT '', account VARCHAR(40) NOT NULL DEFAULT '',
            ifsc VARCHAR(16) NOT NULL DEFAULT '', bank_name VARCHAR(120) NOT NULL DEFAULT '', upi VARCHAR(120) NOT NULL DEFAULT '', updated_at DATETIME NOT NULL, by_name VARCHAR(120) NOT NULL DEFAULT '') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS po_link (token CHAR(40) PRIMARY KEY, pkey VARCHAR(80) NOT NULL, name VARCHAR(160) NOT NULL DEFAULT '', created_at DATETIME NOT NULL, used_at DATETIME NULL, KEY k_pl (pkey)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS po_pay (id INT AUTO_INCREMENT PRIMARY KEY, month CHAR(7) NOT NULL, kind VARCHAR(10) NOT NULL, pkey VARCHAR(80) NOT NULL, name VARCHAR(160) NOT NULL DEFAULT '',
            amount DECIMAL(12,2) NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'in_bank', batch_id INT NOT NULL DEFAULT 0, utr VARCHAR(60) NOT NULL DEFAULT '', paid_on DATE NULL, by_name VARCHAR(120) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL, UNIQUE KEY uq_pp (month, kind, pkey)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // 💵 cash given by hand (owner 2 Dec): one line per payment; a person can get part in cash and the rest by bank. A removed line is kept (who, when).
        $pdo->exec("CREATE TABLE IF NOT EXISTS po_cash (id INT AUTO_INCREMENT PRIMARY KEY, month CHAR(7) NOT NULL, kind VARCHAR(10) NOT NULL, pkey VARCHAR(80) NOT NULL, name VARCHAR(160) NOT NULL DEFAULT '',
            amount DECIMAL(12,2) NOT NULL, paid_on DATE NOT NULL, given_by VARCHAR(120) NOT NULL DEFAULT '', note VARCHAR(200) NOT NULL DEFAULT '', by_name VARCHAR(120) NOT NULL DEFAULT '', created_at DATETIME NOT NULL,
            removed_at DATETIME NULL, removed_by VARCHAR(120) NOT NULL DEFAULT '', KEY k_pc (month, kind, pkey)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // ✂ "close the difference": the sheet says this person is fully paid (by cash) though the app's total is higher; the gap is set aside for this page only
        $pdo->exec("CREATE TABLE IF NOT EXISTS po_adj (month CHAR(7) NOT NULL, kind VARCHAR(10) NOT NULL, pkey VARCHAR(80) NOT NULL, amount DECIMAL(12,2) NOT NULL, by_name VARCHAR(120) NOT NULL DEFAULT '', created_at DATETIME NOT NULL, PRIMARY KEY (month, kind, pkey)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // ☑ the ticks (and typed amounts) the Admin has made, kept so a refresh does not lose them
        $pdo->exec("CREATE TABLE IF NOT EXISTS po_sel (month CHAR(7) NOT NULL, kind VARCHAR(10) NOT NULL, data MEDIUMTEXT NOT NULL, by_name VARCHAR(120) NOT NULL DEFAULT '', updated_at DATETIME NOT NULL, PRIMARY KEY (month, kind)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS po_batch (id INT AUTO_INCREMENT PRIMARY KEY, month CHAR(7) NOT NULL, kind VARCHAR(10) NOT NULL, total DECIMAL(12,2) NOT NULL, n INT NOT NULL, csv MEDIUMTEXT NOT NULL,
            day DATE NOT NULL, by_name VARCHAR(120) NOT NULL DEFAULT '', created_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $ok = true;
    } catch (Throwable $e) { error_log('po_tables: ' . $e->getMessage()); $ok = false; }
    return $ok;
}
function po_mask(string $a): string { $a = preg_replace('/\s+/', '', $a); return $a === '' ? '' : '••' . substr($a, -4); }
/** ➕ extra pay typed on the Salary page in a month: [employee id => ₹]. */
function po_extras(PDO $pdo, string $month): array
{
    $out = [];
    try { if (is_file(__DIR__ . '/salary_extra.php')) { require_once __DIR__ . '/salary_extra.php'; if (!sx_tables($pdo)) return []; }
        $q = $pdo->prepare("SELECT employee_id, SUM(amount) AS a FROM salary_extras WHERE on_date BETWEEN ? AND ? GROUP BY employee_id"); $q->execute([$month . '-01', date('Y-m-t', strtotime($month . '-01'))]);
        foreach ($q->fetchAll() as $r) $out[(int)$r['employee_id']] = (float)$r['a']; } catch (Throwable $e) { error_log('po_extras: ' . $e->getMessage()); }
    return $out;
}
/** ➖ the deductions of one person's month (PT and PF only when the month pays them something: salary or commission; advances always): ₹. */
function po_deducts(PDO $pdo, int $empId, string $month, float $salEarned, float $monthly = 0.0): float
{
    try { require_once __DIR__ . '/salary_deduct.php'; return round(array_sum(array_column(sd_items($pdo, $empId, $month, $salEarned, $monthly), 'amount')), 2); } catch (Throwable $e) { error_log('po_deducts: ' . $e->getMessage()); return 0.0; }
}
/** 👋 the Ex-employees of one month, typed by hand: [['id','name','post','amount','phone'], ...] (setting po_ex_YYYY-MM). */
function po_ex_list(PDO $pdo, string $month): array
{
    $j = json_decode((string)setting_get($pdo, 'po_ex_' . $month, '[]'), true); $out = [];
    foreach ((array)$j as $x) { if (!is_array($x) || empty($x['id'])) continue; $out[] = ['id' => (string)$x['id'], 'name' => (string)($x['name'] ?? ''), 'post' => (string)($x['post'] ?? ''), 'amount' => round((float)($x['amount'] ?? 0), 2), 'phone' => (string)($x['phone'] ?? ''),
        'leave' => round((float)($x['leave'] ?? 0), 2), 'leave_cut' => round((float)($x['leave_cut'] ?? 0), 2), 'pen' => round((float)($x['pen'] ?? 0), 2), 'pt' => round((float)($x['pt'] ?? 0), 2), 'pf' => round((float)($x['pf'] ?? 0), 2), 'adv' => round((float)($x['adv'] ?? 0), 2)]; }
    return $out;
}
/** ➖ only the Professional Tax (PT) of one person's month: ₹ (the PT card of the Payout page). */
function po_pt(PDO $pdo, int $empId, string $month, float $salEarned, float $monthly = 0.0): float
{
    try { require_once __DIR__ . '/salary_deduct.php'; $t = 0.0; foreach (sd_items($pdo, $empId, $month, $salEarned, $monthly) as $it) if (($it['kind'] ?? '') === 'pt') $t += (float)$it['amount']; return round($t, 2); } catch (Throwable $e) { return 0.0; }
}
/** The month's list: salaries (Salary page's final pay) or fixed expenses (Total Budgeting). */
function po_rows(PDO $pdo, string $month, string $kind): array
{
    $rows = [];
    if ($kind === 'ex') {      // owner 5 Dec: people who left; typed here by hand for the month they worked, only to show their salary in Payout (not in Total Budgeting, not in HRMS)
        foreach (po_ex_list($pdo, $month) as $x) $rows[] = ['pkey' => 'z:' . $x['id'], 'name' => $x['name'], 'group' => $x['post'] !== '' ? $x['post'] : 'Ex-employee', 'amount' => $x['amount'], 'phone' => $x['phone'], 'out' => '', 'ex_id' => $x['id'], 'ex' => ['leave' => $x['leave'], 'leave_cut' => $x['leave_cut'], 'pen' => $x['pen'], 'pt' => $x['pt'], 'pf' => $x['pf'], 'adv' => $x['adv']]];
        return $rows;
    }
    if ($kind === 'salary') {
        // ✅ owner 1 Dec: the month of each person comes from TOTAL BUDGETING (salary + every commission + leader / helper − penalties), so both totals are the same
        $tb = json_decode((string)setting_get($pdo, 'po_tb_' . $month, ''), true);
        if (is_array($tb) && !empty($tb['people'])) {
            $info = []; foreach ($pdo->query("SELECT e.employee_id, e.full_name, e.status, e.designation, e.mobile, e.employee_code, e.monthly_salary, d.department_name FROM employees e LEFT JOIN departments d ON d.department_id = e.department_id")->fetchAll() as $e) $info[(int)$e['employee_id']] = $e;
            $seen = [];
            // owner 3 Dec: what is PAID = Total Budgeting's month + the extra pay typed on the Salary page (overtime, holiday worked) − the deductions (PT, PF, advance),
            // the same final pay the person's card shows. Total Budgeting itself counts none of these, so Payout showed ₹29,950 where the card said ₹31,250.
            $xtra = po_extras($pdo, $month);
            foreach ((array)$tb['people'] as $p) { $id = (int)($p['id'] ?? 0); if ($id <= 0) continue; $e = $info[$id] ?? []; $seen[$id] = 1;
                $ex = (float)($xtra[$id] ?? 0); $dd = po_deducts($pdo, $id, $month, max((float)($p['sal'] ?? 0), (float)($p['total'] ?? 0)), (float)($e['monthly_salary'] ?? 0));      // owner 3 Dec: PT is cut from everybody the month pays, the commission-only sales people too
                $rows[] = ['pkey' => 'e:' . $id, 'name' => (string)($p['name'] ?? ''), 'group' => (string)(($e['department_name'] ?? '') ?: ($p['dept'] ?? '')), 'amount' => max(0, round((float)($p['total'] ?? 0) + $ex - $dd, 2)), 'extra' => round($ex, 2), 'deduct' => round($dd, 2), 'pt' => po_pt($pdo, $id, $month, max((float)($p['sal'] ?? 0), (float)($p['total'] ?? 0)), (float)($e['monthly_salary'] ?? 0)), 'phone' => (string)($e['mobile'] ?? ''), 'code' => (string)($e['employee_code'] ?? ''),
                    'tb' => ['sal' => (float)($p['sal'] ?? 0), 'comm' => (float)($p['comm'] ?? 0), 'store' => (float)($p['store'] ?? 0), 'retail' => (float)($p['retail'] ?? 0), 'lead' => (float)($p['lead'] ?? 0), 'pen' => (float)($p['pen'] ?? 0)], 'out' => '',
                    'desig' => (string)($e['designation'] ?? ''), 'rank' => po_rank((string)($e['designation'] ?? ''), (string)($e['department_name'] ?? ''))];
            }
            // owner 1 Dec: EVERY employee is in the list (₹0 when the month pays them nothing)
            foreach ($info as $id => $e) { if (isset($seen[$id]) || (string)$e['status'] === 'ex') continue;
                $rows[] = ['pkey' => 'e:' . $id, 'name' => (string)$e['full_name'], 'group' => (string)($e['department_name'] ?? ''), 'amount' => 0.0, 'phone' => (string)($e['mobile'] ?? ''), 'code' => (string)($e['employee_code'] ?? ''),
                    'tb' => ['sal' => 0, 'comm' => 0, 'store' => 0, 'retail' => 0, 'lead' => 0, 'pen' => 0], 'out' => '', 'zero' => 1, 'desig' => (string)($e['designation'] ?? ''), 'rank' => po_rank((string)($e['designation'] ?? ''), (string)($e['department_name'] ?? ''))]; }
            usort($rows, fn($a, $b) => [$a['rank'], strcasecmp($a['group'], $b['group']), strcasecmp($a['name'], $b['name'])] <=> [$b['rank'], 0, 0]);
            return po_section_groups($rows);
        }
        // the same people Total Budgeting pays a salary: NOT the leaders (paid by the leader commission), the Leaders Helper people (paid by their own payout)
        // or anyone set "no pay" in Total Budgeting — they are listed apart, with the reason, and are not in the total
        $cfg = json_decode((string)setting_get($pdo, 'budget_cfg', '{}'), true); $cfg = is_array($cfg) ? $cfg : [];
        $why = [];
        foreach ((array)($cfg['leader_map'] ?? []) as $ln => $eid) if ((int)$eid > 0) $why[(int)$eid] = 'Leader — paid by the leader commission';
        foreach ((array)($cfg['people'] ?? []) as $eid => $pp) if (is_array($pp) && !empty($pp['np'])) $why[(int)$eid] = $why[(int)$eid] ?? 'Set "no pay" in Total Budgeting';
        try { if (!function_exists('lh_people') && is_file(__DIR__ . '/leader_helper.php')) require_once __DIR__ . '/leader_helper.php'; if (function_exists('lh_people')) foreach (lh_people($pdo) as $hp) $why[(int)$hp['id']] = $why[(int)$hp['id']] ?? 'Leaders Helper — paid by the helper payout'; } catch (Throwable $x) { }
        $rules = function_exists('salary_rules_load') ? salary_rules_load($pdo) : [];
        foreach ($pdo->query("SELECT e.*, d.department_name FROM employees e LEFT JOIN departments d ON d.department_id = e.department_id WHERE e.status != 'ex' ORDER BY e.full_name")->fetchAll() as $e) {
            if ((float)$e['monthly_salary'] <= 0) { $rows[] = ['pkey' => 'e:' . (int)$e['employee_id'], 'name' => (string)$e['full_name'], 'group' => (string)($e['department_name'] ?? ''), 'amount' => 0.0, 'phone' => (string)($e['mobile'] ?? ''), 'code' => (string)($e['employee_code'] ?? ''), 'out' => '', 'zero' => 1, 'desig' => (string)($e['designation'] ?? ''), 'rank' => po_rank((string)($e['designation'] ?? ''), (string)($e['department_name'] ?? ''))]; continue; }
            $net = 0.0; $earned = 0.0; $pen = 0.0; $dp = 0; $ext = 0.0;
            try { if (function_exists('salary_calc')) { $r = salary_calc($pdo, $e, $month, $rules); $net = (float)($r['net_pay'] ?? 0); $earned = (float)($r['earned'] ?? 0); $pen = (float)($r['penalty_total'] ?? 0); $dp = (float)($r['pay_days'] ?? 0); $ext = (float)($r['extra_total'] ?? 0); } } catch (Throwable $x) { }
            $id = (int)$e['employee_id'];
            $rows[] = ['pkey' => 'e:' . $id, 'name' => (string)$e['full_name'], 'group' => (string)($e['department_name'] ?? ''), 'amount' => round($net, 2), 'phone' => (string)($e['mobile'] ?? ''),
                'monthly' => (float)$e['monthly_salary'], 'earned' => round($earned, 2), 'penalty' => round($pen, 2), 'pay_days' => $dp, 'extra' => round($ext, 2), 'code' => (string)($e['employee_code'] ?? ''), 'out' => $why[$id] ?? '', 'desig' => (string)($e['designation'] ?? ''), 'rank' => po_rank((string)($e['designation'] ?? ''), (string)($e['department_name'] ?? ''))];
        }
        usort($rows, fn($a, $b) => [$a['rank'], strcasecmp($a['group'], $b['group']), strcasecmp($a['name'], $b['name'])] <=> [$b['rank'], 0, 0]);
    } else {
        $j = json_decode((string)setting_get($pdo, 'budget_cfg', '{}'), true);
        foreach ((array)($j['expenses'] ?? []) as $x) { $nm = trim((string)($x['name'] ?? '')); if ($nm === '') continue;
            // 4 Dec: "Section › Item" shows as its own section (picking the section in the list shows its items under it)
            $sec = 'Fixed expense'; $item = $nm;
            if (strpos($nm, ' › ') !== false) { [$sec, $item] = array_map('trim', explode(' › ', $nm, 2)); }
            $rows[] = ['pkey' => 'x:' . substr(md5(mb_strtolower($nm)), 0, 16), 'name' => $item, 'group' => $sec, 'amount' => round((float)($x['amount'] ?? 0), 2), 'phone' => '']; }
    }
    return po_section_groups($rows);
}
/** owner 4 Dec: these people sit in their own group on Payout (shown apart in the top summary): Third party and TM Store */
function po_section_groups(array $rows): array
{
    $own = ['Third party' => ['Rudra Modi', 'Anish Patel'], 'TM Store' => ['Neel Bhatiya', 'Anil Sunar', 'Krish Champeneria', 'Krish Champaneria'], 'Surat Wholesale' => ['Krish Patel']];
    foreach ($rows as &$r) {
        $k = preg_replace('/[^a-z]/', '', mb_strtolower((string)($r['name'] ?? '')));
        foreach ($own as $g => $ns) foreach ($ns as $n) if ($k === preg_replace('/[^a-z]/', '', mb_strtolower($n))) $r['group'] = $g;
    }
    unset($r);
    return $rows;
}
/** 🔢 the order of the list: top of the company first (CEO, director, GM, managers, heads, leaders …), then by department and name. Lower = higher up. */
function po_rank(string $desig, string $dept): int
{
    $t = mb_strtolower($desig . ' ' . $dept);
    $L = ['/\b(ceo|founder|owner|chairman|managing director|\bmd\b)/' => 1, '/\bdirector\b/' => 2, '/general manager|\bgm\b/' => 3, '/\bcoo\b|\bcfo\b|\bcto\b|vice president|\bvp\b/' => 4,
          '/hr manager|\bhr\b.*(head|manager)|human resource/' => 5, '/\bmanager\b/' => 6, '/\bhead\b/' => 7, '/accountant|accounts/' => 8, '/\blead(er)?\b|supervisor|team lead|incharge|in-charge/' => 9,
          '/senior|\bsr\b/' => 10, '/executive|associate|coordinator/' => 12, '/intern|trainee|helper|peon|office boy/' => 15];
    foreach ($L as $rx => $n) if (preg_match($rx, $t)) return $n;
    return 13;
}
/** 🏦 owner 3 Dec: the bank's OWN bulk-payment sheet (IDFC FIRST Bank "SalaryTemplate"), filled — upload it as it is.
 *  Rows 1-2 (headings + help) stay exactly as the bank made them; from row 3 one line per person:
 *  A name · B account (TEXT, so Excel never rounds a long number) · C IFSC · D type (NEFT, fixed) · E our debit account (fixed) · F date DD/MM/YYYY · G amount · H INR · J remarks.
 *  The two fixed values are settings po_bank_txn / po_bank_debit (Admin can change). Returns '' when the server can't build it (then the CSV is used). */
function po_bank_cfg(PDO $pdo): array
{
    $d = trim((string)setting_get($pdo, 'po_bank_debit', '')); $t = strtoupper(trim((string)setting_get($pdo, 'po_bank_txn', '')));
    return ['debit' => preg_match('/^\d{6,20}$/', $d) ? $d : '10176303443', 'txn' => in_array($t, ['NEFT', 'RTGS', 'IFT'], true) ? $t : 'NEFT'];
}
function po_xml(string $v): string { return htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8'); }
function po_idfc_xlsx(PDO $pdo, array $lines, string $remark): string
{
    $tpl = __DIR__ . '/templates/idfc_salary_template.xlsx';
    if (!class_exists('ZipArchive') || !is_file($tpl)) return '';
    $tmp = tempnam(sys_get_temp_dir(), 'idfc'); if (!$tmp || !copy($tpl, $tmp)) return '';
    try {
        $z = new ZipArchive(); if ($z->open($tmp) !== true) return '';
        $x = (string)$z->getFromName('xl/worksheets/sheet1.xml'); if ($x === '' || !preg_match('#(<row r="1".*?</row>\s*<row r="2".*?</row>)#s', $x, $m)) { $z->close(); return ''; }
        $cfg = po_bank_cfg($pdo); $day = date('d/m/Y'); $rows = ''; $r = 2;
        $is = fn(string $ref, string $st, string $v) => '<c r="' . $ref . '"' . ($st !== '' ? ' s="' . $st . '"' : '') . ' t="inlineStr"><is><t xml:space="preserve">' . po_xml($v) . '</t></is></c>';
        foreach ($lines as $L) { $r++;
            $rows .= '<row r="' . $r . '" spans="1:15">'
                . $is('A' . $r, '17', (string)$L['name']) . $is('B' . $r, '12', preg_replace('/\s+/', '', (string)$L['account'])) . $is('C' . $r, '12', strtoupper(trim((string)$L['ifsc'])))
                . $is('D' . $r, '12', $cfg['txn']) . $is('E' . $r, '', $cfg['debit']) . $is('F' . $r, '', $day)
                . '<c r="G' . $r . '" s="18"><v>' . number_format((float)$L['amount'], 2, '.', '') . '</v></c>' . $is('H' . $r, '', 'INR') . $is('J' . $r, '', $remark) . '</row>'; }
        $x = preg_replace('#<sheetData>.*</sheetData>#s', '<sheetData>' . $m[1] . $rows . '</sheetData>', $x, 1);
        $x = preg_replace('#<dimension ref="[^"]*"/>#', '<dimension ref="A1:O' . max(3, $r) . '"/>', $x, 1);
        $z->addFromString('xl/worksheets/sheet1.xml', $x); $z->close();
        return (string)file_get_contents($tmp);
    } catch (Throwable $e) { error_log('po_idfc_xlsx: ' . $e->getMessage()); return ''; }
    finally { @unlink($tmp); }
}
/** the people of a stored batch, read back from its CSV (Beneficiary Name, Account Number, IFSC, Bank Name, Amount, Narration) */
function po_batch_lines(string $csv): array
{
    $out = []; $ls = preg_split('/\r?\n/', trim($csv)); array_shift($ls);
    foreach ($ls as $l) { if (trim($l) === '') continue; $c = str_getcsv($l); if (count($c) < 5) continue; $acc = ltrim((string)$c[1], "'");
        $out[] = ['name' => ltrim((string)$c[0], "'"), 'account' => $acc, 'ifsc' => (string)$c[2], 'amount' => (float)$c[4], 'remark' => (string)($c[5] ?? '')]; }
    return $out;
}
function po_csv_cell(string $v): string { $v = str_replace('"', '""', $v); if (preg_match('/^[=+\-@]/', $v)) $v = "'" . $v; return '"' . $v . '"'; }

/** The bank file's name: short (the bank does not accept long names). Salary_Dec05.xlsx = what, the month's name and the day the file was made. */
function po_file_name(string $kind, string $day): string
{
    $t = strtotime($day) ?: time();
    return ($kind === 'expense' ? 'Expense' : ($kind === 'ex' ? 'ExSalary' : 'Salary')) . '_' . date('M', $t) . date('d', $t) . '.xlsx';
}
/** PURE: what is still to go by bank, and the row's status. $full = the month's amount, $cash = cash already given, $bankAmt / $bankSt = the bank row (null / '' when there is none).
 *  With a bank row its amount and status stand. Without one: the rest after the cash is pending; nothing left after cash = paid (in cash). */
function po_split(float $full, float $cash, ?float $bankAmt, string $bankSt): array
{
    if ($bankAmt !== null) return [round($bankAmt, 2), $bankSt !== '' ? $bankSt : 'pending'];
    $rest = max(0.0, round($full - $cash, 2));
    return [$rest, ($cash > 0 && $rest < 0.5) ? 'paid' : 'pending'];
}
/** The cash given in a month: [pkey => ₹ total, the lines newest first] (removed lines are left out). */
function po_cash_load(PDO $pdo, string $month, string $kind): array
{
    $by = []; $rows = [];
    $q = $pdo->prepare("SELECT id, pkey, name, amount, paid_on, given_by, note, by_name, created_at FROM po_cash WHERE month = ? AND kind = ? AND removed_at IS NULL ORDER BY paid_on DESC, id DESC"); $q->execute([$month, $kind]);
    foreach ($q->fetchAll() as $c) { $by[(string)$c['pkey']] = ($by[(string)$c['pkey']] ?? 0) + (float)$c['amount'];
        $rows[] = ['id' => (int)$c['id'], 'pkey' => (string)$c['pkey'], 'name' => (string)$c['name'], 'amount' => (float)$c['amount'], 'paid_on' => (string)$c['paid_on'], 'given_by' => (string)$c['given_by'], 'note' => (string)$c['note'], 'by' => (string)$c['by_name'], 'at' => (string)$c['created_at']]; }
    return [$by, $rows];
}
/** The saved ticks of a month: ['pkeys' => [...], 'amt' => [pkey => ₹ typed]]. */
function po_sel_get(PDO $pdo, string $month, string $kind): array
{
    try { $q = $pdo->prepare("SELECT data FROM po_sel WHERE month = ? AND kind = ?"); $q->execute([$month, $kind]); $j = json_decode((string)$q->fetchColumn(), true); } catch (Throwable $e) { $j = null; }
    return ['pkeys' => array_values(array_filter(array_map('strval', (array)($j['pkeys'] ?? [])))), 'amt' => (object)array_map('floatval', (array)($j['amt'] ?? []))];
}

function po_handle(PDO $pdo, string $action): void
{
    if (!po_tables($pdo)) json_response(['error' => 'Payout is not available on this server.'], 500);
    $post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';

    // ---------- PUBLIC: the bank-details form behind a link ----------
    if ($action === 'po.bank_form' || $action === 'po.bank_save') {
        $tok = preg_replace('/[^a-f0-9]/', '', (string)($_GET['t'] ?? (json_input()['t'] ?? '')));
        $q = $pdo->prepare("SELECT * FROM po_link WHERE token = ?"); $q->execute([$tok]); $l = $q->fetch();
        if (!$l || strtotime((string)$l['created_at']) < time() - 30 * 86400) json_response(['error' => 'This link is not valid or has expired. Ask the office for a new one.'], 404);
        $b = $pdo->prepare("SELECT * FROM po_bank WHERE pkey = ?"); $b->execute([(string)$l['pkey']]); $cur = $b->fetch();
        if ($action === 'po.bank_form') json_response(['name' => (string)$l['name'], 'has' => $cur ? 1 : 0, 'account_end' => $cur ? po_mask((string)$cur['account']) : '']);
        if (!$post) json_response(['error' => 'Method not allowed.'], 405);
        $in = json_input();
        $holder = trim(mb_substr((string)($in['holder'] ?? ''), 0, 160)); $acc = preg_replace('/\s+/', '', (string)($in['account'] ?? '')); $acc2 = preg_replace('/\s+/', '', (string)($in['account2'] ?? ''));
        $ifsc = strtoupper(preg_replace('/\s+/', '', (string)($in['ifsc'] ?? ''))); $bank = trim(mb_substr((string)($in['bank_name'] ?? ''), 0, 120)); $upi = trim(mb_substr((string)($in['upi'] ?? ''), 0, 120));
        if ($holder === '') json_response(['error' => 'Write the account holder\'s name (as in the bank).'], 422);
        if (!preg_match('/^\d{6,20}$/', $acc)) json_response(['error' => 'The account number has only digits (6 to 20).'], 422);
        if ($acc !== $acc2) json_response(['error' => 'The two account numbers are not the same. Type it again.'], 422);
        if (!preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', $ifsc)) json_response(['error' => 'The IFSC code looks wrong (like SBIN0001234: 4 letters, 0, then 6).'], 422);
        if ($upi !== '' && !preg_match('/^[\w.\-]{2,}@[a-zA-Z]{2,}$/', $upi)) json_response(['error' => 'The UPI ID looks wrong (like name@okhdfcbank). Leave it empty if you do not have one.'], 422);
        $pdo->prepare("INSERT INTO po_bank (pkey, name, holder, account, ifsc, bank_name, upi, updated_at, by_name) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'link') ON DUPLICATE KEY UPDATE holder = VALUES(holder), account = VALUES(account), ifsc = VALUES(ifsc), bank_name = VALUES(bank_name), upi = VALUES(upi), updated_at = VALUES(updated_at), by_name = 'link'")
            ->execute([(string)$l['pkey'], (string)$l['name'], $holder, $acc, $ifsc, $bank, $upi, date('Y-m-d H:i:s')]);
        $pdo->prepare("UPDATE po_link SET used_at = ? WHERE token = ?")->execute([date('Y-m-d H:i:s'), $tok]);
        json_response(['ok' => true, 'message' => 'Thank you! Your bank details are saved (account ending ' . substr($acc, -4) . ').']);
    }

    // ---------- the office: Admin and HR see, only the Admin pays ----------
    $auth = require_auth(); $role = strtolower((string)($auth['role'] ?? '')); $admin = $role === 'admin' || $role === 'finance';      // owner 5 Dec: the Finance person does the salary work here too (bank file, upload the bank result, mark paid, cash)
    // owner 5 Dec: a role that has the Commission permission (it opens all of Budgeting: Total Budgeting, Commission, Leaders, Day sheet), e.g. the Finance person, can OPEN Payout too and see everything; only the Admin pays / changes things
    $viewOnly = false;
    if (!in_array($role, ['admin', 'hr', 'finance'], true)) {
        try { $viewOnly = function_exists('role_permissions') && in_array('commission', role_permissions($pdo, (string)($auth['role'] ?? '')), true); } catch (Throwable $e) { $viewOnly = false; }
        if (!$viewOnly) json_response(['error' => 'Only the Admin, HR and people with the Commission permission can open Payout.'], 403);
    }
    $by = (string)($auth['full_name'] ?? $auth['username'] ?? '');
    $month = (string)($_GET['month'] ?? (json_input()['month'] ?? date('Y-m'))); if (!preg_match('/^\d{4}-\d{2}$/', $month)) $month = date('Y-m');
    $kind = (string)($_GET['kind'] ?? (json_input()['kind'] ?? 'salary')); $kind = in_array($kind, ['expense', 'ex'], true) ? $kind : 'salary';      // 'ex' = the Ex-employees typed by hand for one month (only shown in Payout)
    $today = function_exists('biz_today') ? biz_today($pdo) : date('Y-m-d');
    $budLeft = function () use ($pdo, $today) { $b = (float)setting_get($pdo, 'po_budget_' . $today, '0'); $s = $pdo->prepare("SELECT COALESCE(SUM(total), 0) FROM po_batch WHERE day = ?"); $s->execute([$today]); return [$b, (float)$s->fetchColumn()]; };

    if ($action === 'po.list') {
        $rows = po_rows($pdo, $month, $kind);
        $bank = []; foreach ($pdo->query("SELECT pkey, holder, account, ifsc, bank_name, upi, updated_at FROM po_bank")->fetchAll() as $b) $bank[(string)$b['pkey']] = $b;
        $pay = []; $q = $pdo->prepare("SELECT * FROM po_pay WHERE month = ? AND kind = ?"); $q->execute([$month, $kind]); foreach ($q->fetchAll() as $p) $pay[(string)$p['pkey']] = $p;
        $links = []; foreach ($pdo->query("SELECT pkey, MAX(created_at) AS at FROM po_link GROUP BY pkey")->fetchAll() as $l) $links[(string)$l['pkey']] = (string)$l['at'];
        [$cashBy, $cashRows] = po_cash_load($pdo, $month, $kind);
        $adjBy = []; $aq = $pdo->prepare("SELECT pkey, amount FROM po_adj WHERE month = ? AND kind = ?"); $aq->execute([$month, $kind]); foreach ($aq->fetchAll() as $x) $adjBy[(string)$x['pkey']] = (float)$x['amount'];
        $out = []; $tot = 0; $paid = 0; $inb = 0; $nPaid = 0; $noBank = 0; $cashTot = 0.0;
        foreach ($rows as $r) {
            $b = $bank[$r['pkey']] ?? null; $p = $pay[$r['pkey']] ?? null; $cash = (float)($cashBy[$r['pkey']] ?? 0);
            $adj = (float)($adjBy[$r['pkey']] ?? 0); [$amt, $st] = po_split((float)$r['amount'] - $adj, $cash, $p ? (float)$p['amount'] : null, $p ? (string)$p['status'] : '');
            if (!empty($r['out']) && !$p && $cash <= 0) { $out[] = $r + ['bank' => null, 'status' => 'out', 'pay_amount' => $amt, 'utr' => '', 'paid_on' => '', 'batch_id' => 0, 'link_sent' => '', 'cash' => 0, 'bank_row' => 0]; continue; }
            $tot += $amt + $cash; $paid += $cash; $cashTot += $cash; if ($st === 'paid') { $paid += $amt; $nPaid++; } elseif ($st === 'in_bank') $inb += $amt; if (!$b && !($st === 'paid' && !$p)) $noBank++;
            $out[] = $r + ['bank' => $b ? ['bank' => (string)$b['bank_name'], 'end' => po_mask((string)$b['account']), 'ifsc' => (string)$b['ifsc'], 'holder' => (string)$b['holder'], 'upi' => (string)$b['upi']] : null,
                'status' => $st, 'pay_amount' => $amt, 'utr' => $p ? (string)$p['utr'] : '', 'paid_on' => $p ? (string)$p['paid_on'] : '', 'batch_id' => $p ? (int)$p['batch_id'] : 0, 'link_sent' => $links[$r['pkey']] ?? '', 'cash' => round($cash, 2), 'adj' => round($adj, 2), 'bank_row' => $p ? 1 : 0];
        }
        $groups = []; foreach ($out as $o) { if ($o['status'] === 'out') continue; $g = $o['group'] !== '' ? $o['group'] : 'Other'; $groups[$g] = ($groups[$g] ?? ['n' => 0, 'amount' => 0.0, 'paid' => 0.0]); $groups[$g]['n']++; $groups[$g]['amount'] += $o['pay_amount'] + $o['cash']; $groups[$g]['paid'] += $o['cash']; if ($o['status'] === 'paid') $groups[$g]['paid'] += $o['pay_amount']; }
        uasort($groups, fn($a, $b) => $b['amount'] <=> $a['amount']);
        [$bud, $used] = $budLeft();
        $bs = $pdo->prepare("SELECT id, kind, total, n, day, by_name, created_at FROM po_batch WHERE month = ? ORDER BY id DESC LIMIT 20"); $bs->execute([$month]);
        $tbi = json_decode((string)setting_get($pdo, 'po_tb_' . $month, ''), true); $src = $kind === 'salary' && is_array($tbi) && !empty($tbi['people']) ? ['from' => 'tb', 'at' => (string)($tbi['at'] ?? ''), 'upto' => (string)($tbi['upto'] ?? '')] : ['from' => $kind === 'salary' ? 'salary' : 'budget'];
        json_response(['source' => $src, 'month' => $month, 'kind' => $kind, 'admin' => $admin, 'rows' => $out, 'total' => round($tot, 2), 'paid' => round($paid, 2), 'in_bank' => round($inb, 2), 'left' => round($tot - $paid, 2), 'n_paid' => $nPaid, 'n' => count(array_filter($out, fn($o) => $o['status'] !== 'out')), 'no_bank' => $noBank, 'groups' => $groups,
            'today' => $today, 'bank_cfg' => po_bank_cfg($pdo), 'budget' => $bud, 'budget_used' => $used, 'batches' => $bs->fetchAll(), 'cash_total' => round($cashTot, 2), 'cash_rows' => $cashRows, 'sel' => po_sel_get($pdo, $month, $kind)]);
    }
    if ($action === 'po.batch_csv') {
        if (!$admin) json_response(['error' => 'Only the Admin.'], 403);
        $q = $pdo->prepare("SELECT * FROM po_batch WHERE id = ?"); $q->execute([(int)($_GET['id'] ?? 0)]); $b = $q->fetch(); if (!$b) json_response(['error' => 'Not found.'], 404);
        $L = po_batch_lines((string)$b['csv']); $xl = po_idfc_xlsx($pdo, $L, (string)($L[0]['remark'] ?? ''));
        json_response(['name' => 'payout_' . $b['month'] . '_' . $b['kind'] . '_' . $b['id'] . '.csv', 'csv' => (string)$b['csv'], 'xlsx_name' => po_file_name((string)$b['kind'], (string)$b['day']), 'xlsx_b64' => $xl !== '' ? base64_encode($xl) : '']);
    }
    if (!$post) json_response(['error' => 'Method not allowed.'], 405);
    if (!$admin) json_response(['error' => 'Only the Admin can do this.'], 403);
    $in = json_input();
    if ($action === 'po.tb_snap') {      // Total Budgeting (opened by the Admin) hands over each person's month
        $ps = (array)($in['people'] ?? []); if (!$ps || count($ps) > 1000) json_response(['error' => 'Nothing to keep.'], 422);
        $clean = []; foreach ($ps as $p) { $id = (int)($p['id'] ?? 0); if ($id <= 0) continue; $c = ['id' => $id, 'name' => mb_substr((string)($p['name'] ?? ''), 0, 160), 'dept' => mb_substr((string)($p['dept'] ?? ''), 0, 120)];
            foreach (['sal', 'comm', 'store', 'retail', 'lead', 'pen', 'total'] as $k) $c[$k] = round((float)($p[$k] ?? 0), 2); $clean[] = $c; }
        $upto = (string)($in['upto'] ?? ''); if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $upto)) $upto = '';
        setting_set($pdo, 'po_tb_' . $month, json_encode(['at' => date('Y-m-d H:i:s'), 'upto' => $upto, 'people' => $clean], JSON_UNESCAPED_UNICODE));
        json_response(['ok' => true, 'n' => count($clean)]);
    }
    if ($action === 'po.link') {      // a bank-details link for one person / payee
        $pk = (string)($in['pkey'] ?? ''); $nm = trim(mb_substr((string)($in['name'] ?? ''), 0, 160)); if (!preg_match('/^[ex]:[0-9a-f]{1,16}$/', $pk)) json_response(['error' => 'Bad person.'], 422);
        $tok = bin2hex(random_bytes(20)); $pdo->prepare("INSERT INTO po_link (token, pkey, name, created_at) VALUES (?, ?, ?, ?)")->execute([$tok, $pk, $nm, date('Y-m-d H:i:s')]);
        json_response(['ok' => true, 'token' => $tok]);
    }
    if ($action === 'po.bank_cfg') {      // the two fixed values of the bank file: our debit account + NEFT/RTGS/IFT
        $d = preg_replace('/\s+/', '', (string)($in['debit'] ?? '')); $t = strtoupper(trim((string)($in['txn'] ?? 'NEFT')));
        if (!preg_match('/^\d{6,20}$/', $d)) json_response(['error' => 'The company account number has only digits.'], 422);
        if (!in_array($t, ['NEFT', 'RTGS', 'IFT'], true)) json_response(['error' => 'Type NEFT, RTGS or IFT.'], 422);
        setting_set($pdo, 'po_bank_debit', $d); setting_set($pdo, 'po_bank_txn', $t); json_response(['ok' => true, 'message' => 'Bank file: from A/c ' . $d . ' · ' . $t . '.']);
    }
    if ($action === 'po.bank_preview') {      // owner 5 Dec: the bank's result file (Excel) -> who got paid (UTR), who failed. Matched by ACCOUNT NUMBER + AMOUNT; nothing is changed here.
        if (!$admin) json_response(['error' => 'Only the Admin can read the bank file.'], 403);
        $fr = (array)($in['rows'] ?? []); if (count($fr) > 3000) json_response(['error' => 'The file is too big (3000 lines at most).'], 422);
        $by_acc = []; $q = $pdo->query("SELECT p.id, p.month, p.kind, p.pkey, p.name, p.amount, p.status, p.utr, b.account FROM po_pay p LEFT JOIN po_bank b ON b.pkey = p.pkey WHERE p.status IN ('in_bank', 'paid')");
        foreach ($q->fetchAll() as $r) { $a = preg_replace('/\D/', '', (string)$r['account']); if ($a === '') continue; $by_acc[$a][] = $r; }
        $used = []; $paid = []; $failed = []; $review = []; $already = 0; $wait = 0;
        foreach ($fr as $f) {
            $acc = preg_replace('/\D/', '', (string)($f['acc'] ?? '')); $amt = round((float)($f['amount'] ?? 0), 2); $st = (string)($f['st'] ?? ''); $utr = trim(mb_substr((string)($f['utr'] ?? ''), 0, 60)); $dt = (string)($f['date'] ?? ''); $nm = mb_substr((string)($f['name'] ?? ''), 0, 80);
            $cand = $acc !== '' ? ($by_acc[$acc] ?? []) : []; $hit = null; $anyAmt = null;
            foreach ($cand as $c) { if (isset($used[$c['id']])) continue; if (abs((float)$c['amount'] - $amt) < 0.51) { $hit = $c; break; } $anyAmt = $anyAmt ?? $c; }
            $row = ['name' => $nm, 'acc4' => $acc !== '' ? substr($acc, -4) : '', 'amount' => $amt, 'utr' => $utr, 'date' => $dt, 'bank_status' => mb_substr((string)($f['status_text'] ?? ''), 0, 60)];
            if (!$hit) { $row['why'] = $anyAmt ? 'amount differs: Payout has ₹' . number_format((float)$anyAmt['amount'], 2) . ' for ' . $anyAmt['name'] : ($acc === '' ? 'no account number in this line' : 'this account is not in a Payout bank file'); $row['payout_name'] = $anyAmt ? (string)$anyAmt['name'] : ''; $review[] = $row; continue; }
            $used[$hit['id']] = 1; $row += ['id' => (int)$hit['id'], 'payout_name' => (string)$hit['name'], 'kind' => (string)$hit['kind'], 'month' => (string)$hit['month']];
            if ((string)$hit['status'] === 'paid') { $already++; continue; }
            if ($st === 'ok') $paid[] = $row; elseif ($st === 'fail') $failed[] = $row; else { $row['why'] = 'status not clear: ' . $row['bank_status']; $review[] = $row; $wait++; }
        }
        json_response(['paid' => $paid, 'failed' => $failed, 'review' => $review, 'already' => $already]);
    }
    if ($action === 'po.bank_apply') {      // after the preview: Admin confirms -> paid (UTR, date) or back to pending (the bank refused)
        if (!$admin) json_response(['error' => 'Only the Admin can do this.'], 403);
        $np = 0; $nb = 0;
        $u = $pdo->prepare("UPDATE po_pay SET status = 'paid', utr = ?, paid_on = ?, by_name = ? WHERE id = ? AND status = 'in_bank'");
        foreach ((array)($in['paid'] ?? []) as $x) { $on = (string)($x['date'] ?? ''); if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $on)) $on = $today; $u->execute([trim(mb_substr((string)($x['utr'] ?? ''), 0, 60)), $on, $by, (int)($x['id'] ?? 0)]); $np += $u->rowCount(); }
        $d = $pdo->prepare("DELETE FROM po_pay WHERE id = ? AND status = 'in_bank'");
        foreach ((array)($in['back'] ?? []) as $id) { $d->execute([(int)$id]); $nb += $d->rowCount(); }
        json_response(['ok' => true, 'message' => $np . ' marked paid' . ($nb ? ', ' . $nb . ' back to pending' : '') . '.']);
    }
    if ($action === 'po.ex_pool') {      // every person known in HRMS (the Ex ones first), so typing a name fills the department and mobile by itself; nobody is added back to HRMS
        $o = []; try { foreach ($pdo->query("SELECT e.full_name, e.designation, e.mobile, e.status, d.department_name FROM employees e LEFT JOIN departments d ON d.department_id = e.department_id ORDER BY (e.status = 'ex') DESC, e.full_name LIMIT 1500")->fetchAll() as $e) $o[] = ['name' => trim((string)$e['full_name']), 'post' => trim((string)($e['department_name'] ?? '')) !== '' ? trim((string)$e['department_name']) : trim((string)($e['designation'] ?? '')), 'phone' => (string)($e['mobile'] ?? ''), 'ex' => (string)$e['status'] === 'ex' ? 1 : 0]; } catch (Throwable $x) { }
        json_response(['pool' => $o]);
    }
    if ($action === 'po.ex_save') {      // add / change / remove one Ex-employee of the month (Admin only)
        if (!$admin) json_response(['error' => 'Only the Admin can change the Ex-employees list.'], 403);
        $list = po_ex_list($pdo, $month); $op = (string)($in['op'] ?? 'add'); $id = (string)($in['id'] ?? '');
        if ($op === 'del') {
            $q = $pdo->prepare("SELECT COUNT(*) FROM po_pay WHERE month = ? AND kind = 'ex' AND pkey = ?"); $q->execute([$month, 'z:' . $id]); if ((int)$q->fetchColumn() > 0) json_response(['error' => 'This person is already in a bank file / paid. Mark it pending first.'], 422);
            $list = array_values(array_filter($list, fn($x) => $x['id'] !== $id)); setting_set($pdo, 'po_ex_' . $month, json_encode($list, JSON_UNESCAPED_UNICODE)); json_response(['ok' => true, 'message' => 'Removed.']);
        }
        $name = trim((string)($in['name'] ?? '')); $amt = round((float)($in['amount'] ?? 0), 2); $post = trim((string)($in['post'] ?? '')); $ph = preg_replace('/\D/', '', (string)($in['phone'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120) json_response(['error' => 'Type the name.'], 422);
        if ($post === '' || $ph === '') { try { $q = $pdo->prepare("SELECT e.designation, e.mobile, d.department_name FROM employees e LEFT JOIN departments d ON d.department_id = e.department_id WHERE LOWER(TRIM(e.full_name)) = ? ORDER BY (e.status = 'ex') DESC LIMIT 1"); $q->execute([mb_strtolower($name)]); $f = $q->fetch();
            if ($f) { if ($post === '') $post = trim((string)($f['department_name'] ?? '')) !== '' ? trim((string)$f['department_name']) : trim((string)($f['designation'] ?? '')); if ($ph === '') $ph = preg_replace('/\\D/', '', (string)($f['mobile'] ?? '')); } } catch (Throwable $x) { } }
        if ($amt < 0 || $amt > 10000000) json_response(['error' => 'Type the November salary in rupees.'], 422);
        $nums = []; foreach (['leave', 'leave_cut', 'pen', 'pt', 'pf', 'adv'] as $k) { $v = round((float)($in[$k] ?? 0), 2); if ($v < 0 || $v > 10000000) json_response(['error' => 'Check the numbers.'], 422); $nums[$k] = $v; }
        if ($op === 'upd') { $f = false; foreach ($list as &$x) if ($x['id'] === $id) { $x['name'] = $name; $x['post'] = mb_substr($post, 0, 80); $x['amount'] = $amt; if ($ph !== '') $x['phone'] = substr($ph, -10); foreach ($nums as $k => $v) if (array_key_exists($k, $in)) $x[$k] = $v; $f = true; } unset($x); if (!$f) json_response(['error' => 'Not found.'], 404); }
        else { if (count($list) >= 300) json_response(['error' => 'Too many.'], 422); $list[] = ['id' => substr(md5(uniqid((string)mt_rand(), true)), 0, 10), 'name' => $name, 'post' => mb_substr($post, 0, 80), 'amount' => $amt, 'phone' => substr($ph, -10)] + $nums; }
        setting_set($pdo, 'po_ex_' . $month, json_encode($list, JSON_UNESCAPED_UNICODE)); json_response(['ok' => true, 'message' => 'Saved.']);
    }
    if ($action === 'po.budget') { $v = round((float)($in['amount'] ?? 0), 2); if ($v < 0 || $v > 100000000) json_response(['error' => 'Type the budget in rupees.'], 422); setting_set($pdo, 'po_budget_' . $today, (string)$v); json_response(['ok' => true, 'message' => 'Today\'s budget: ₹' . number_format($v, 0) . '.']); }
    if ($action === 'po.batch_make') {      // the bank file for the people picked; their rows wait for the bank ("in bank")
        $items = (array)($in['items'] ?? []); if (!$items || count($items) > 300) json_response(['error' => 'Pick the people to pay.'], 422);
        $rows = []; foreach (po_rows($pdo, $month, $kind) as $r) $rows[$r['pkey']] = $r;
        $bk = $pdo->prepare("SELECT * FROM po_bank WHERE pkey = ?"); $pp = $pdo->prepare("SELECT status FROM po_pay WHERE month = ? AND kind = ? AND pkey = ?");
        $lines = []; $tot = 0.0; $list = []; [$cashBy] = po_cash_load($pdo, $month, $kind);
        foreach ($items as $it) {
            $pk = (string)($it['pkey'] ?? ''); $amt = round((float)($it['amount'] ?? 0), 2); if (!isset($rows[$pk])) json_response(['error' => 'Someone in the list is not in this month any more. Reload.'], 409);
            if ($amt <= 0) json_response(['error' => $rows[$pk]['name'] . ': the amount must be more than ₹0.'], 422);
            $bk->execute([$pk]); $b = $bk->fetch(); if (!$b) json_response(['error' => $rows[$pk]['name'] . ' has no bank details yet. Send the link first.'], 422);
            $pp->execute([$month, $kind, $pk]); $s = (string)$pp->fetchColumn(); if ($s === 'paid' || $s === 'in_bank') json_response(['error' => $rows[$pk]['name'] . ' is already ' . ($s === 'paid' ? 'paid' : 'in a bank file') . ' for this month.'], 409);
            $cg = (float)($cashBy[$pk] ?? 0); if ($cg > 0 && $amt > max(0, (float)$rows[$pk]['amount'] - $cg) + 0.5) json_response(['error' => $rows[$pk]['name'] . ' already got ₹' . number_format($cg, 0) . ' in cash: at most ₹' . number_format(max(0, (float)$rows[$pk]['amount'] - $cg), 0) . ' is left for the bank.'], 422);
            $tot += $amt; $list[] = [$pk, $rows[$pk]['name'], $amt, $b];
        }
        [$bud, $used] = $budLeft(); if ($bud <= 0) json_response(['error' => 'Set today\'s budget first.'], 422);
        if ($tot > $bud - $used + 0.01) json_response(['error' => 'This is ₹' . number_format($tot, 0) . ' but only ₹' . number_format(max(0, $bud - $used), 0) . ' of today\'s budget is left.'], 422);
        $csv = "Beneficiary Name,Account Number,IFSC,Bank Name,Amount,Narration\n";
        $nar = ($kind === 'salary' ? 'Salary ' : 'Payment ') . date('M Y', strtotime($month . '-01'));
        foreach ($list as [$pk, $nm, $amt, $b]) $csv .= implode(',', [po_csv_cell((string)$b['holder']), po_csv_cell((string)$b['account']), po_csv_cell((string)$b['ifsc']), po_csv_cell((string)$b['bank_name']), number_format($amt, 2, '.', ''), po_csv_cell($nar)]) . "\n";
        $pdo->beginTransaction();
        try {
            $pdo->prepare("INSERT INTO po_batch (month, kind, total, n, csv, day, by_name, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")->execute([$month, $kind, round($tot, 2), count($list), $csv, $today, $by, date('Y-m-d H:i:s')]);
            $bid = (int)$pdo->lastInsertId(); $ins = $pdo->prepare("INSERT INTO po_pay (month, kind, pkey, name, amount, status, batch_id, by_name, created_at) VALUES (?, ?, ?, ?, ?, 'in_bank', ?, ?, ?) ON DUPLICATE KEY UPDATE amount = VALUES(amount), status = 'in_bank', batch_id = VALUES(batch_id), utr = '', paid_on = NULL, by_name = VALUES(by_name)");
            foreach ($list as [$pk, $nm, $amt]) $ins->execute([$month, $kind, $pk, $nm, $amt, $bid, $by, date('Y-m-d H:i:s')]);
            $pdo->commit();
        } catch (Throwable $e) { $pdo->rollBack(); json_response(['error' => 'Could not make the file: ' . $e->getMessage()], 500); }
        $xl = po_idfc_xlsx($pdo, array_map(fn($x) => ['name' => (string)$x[3]['holder'], 'account' => (string)$x[3]['account'], 'ifsc' => (string)$x[3]['ifsc'], 'amount' => $x[2]], $list), $nar);
        json_response(['ok' => true, 'batch_id' => $bid, 'name' => 'payout_' . $month . '_' . $kind . '_' . $bid . '.csv', 'csv' => $csv, 'xlsx_name' => po_file_name($kind, $today), 'xlsx_b64' => $xl !== '' ? base64_encode($xl) : '', 'message' => count($list) . ' people · ₹' . number_format($tot, 0) . ': upload the file in the bank, then press "Mark paid".']);
    }
    if ($action === 'po.sel_save') {      // ☑ keep the ticks and the typed amounts, so a refresh (or another device) shows them again
        $pk = []; foreach ((array)($in['pkeys'] ?? []) as $x) { $x = (string)$x; if (preg_match('/^[ex]:[0-9a-f]{1,16}$/', $x)) $pk[$x] = 1; } if (count($pk) > 600) json_response(['error' => 'Too many.'], 422);
        $am = []; foreach ((array)($in['amt'] ?? []) as $k => $v) { $k = (string)$k; if (preg_match('/^[ex]:[0-9a-f]{1,16}$/', $k) && (float)$v >= 0 && (float)$v <= 100000000 && count($am) < 600) $am[$k] = round((float)$v, 2); }
        $pdo->prepare("INSERT INTO po_sel (month, kind, data, by_name, updated_at) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE data = VALUES(data), by_name = VALUES(by_name), updated_at = VALUES(updated_at)")
            ->execute([$month, $kind, json_encode(['pkeys' => array_keys($pk), 'amt' => (object)$am]), $by, date('Y-m-d H:i:s')]);
        json_response(['ok' => true, 'n' => count($pk)]);
    }
    if ($action === 'po.cash_add') {      // 💵 paid in cash: the whole amount or a part (the rest stays for the bank)
        $items = (array)($in['items'] ?? []); if (!$items || count($items) > 300) json_response(['error' => 'Tick who got cash.'], 422);
        $on = (string)($in['paid_on'] ?? $today); if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $on)) json_response(['error' => 'Choose the day the cash was given.'], 422);
        if ($on > date('Y-m-d', strtotime('+1 day'))) json_response(['error' => 'The day cannot be in the future.'], 422);
        $giver = trim(mb_substr((string)($in['given_by'] ?? ''), 0, 120)); if ($giver === '') json_response(['error' => 'Write who gave the cash.'], 422);
        $note = trim(mb_substr((string)($in['note'] ?? ''), 0, 200));
        $rows = []; foreach (po_rows($pdo, $month, $kind) as $r) $rows[$r['pkey']] = $r;
        $pp = $pdo->prepare("SELECT status FROM po_pay WHERE month = ? AND kind = ? AND pkey = ?"); $list = []; $tot = 0.0; $seen = [];
        foreach ($items as $it) {
            $pk = (string)($it['pkey'] ?? ''); $amt = round((float)($it['amount'] ?? 0), 2); if (!isset($rows[$pk])) json_response(['error' => 'Someone in the list is not in this month any more. Reload.'], 409);
            if (isset($seen[$pk])) json_response(['error' => $rows[$pk]['name'] . ' is in the list twice.'], 422); $seen[$pk] = 1;
            if ($amt <= 0 || $amt > 5000000) json_response(['error' => $rows[$pk]['name'] . ': type the cash amount.'], 422);
            $pp->execute([$month, $kind, $pk]); $s = (string)$pp->fetchColumn(); if ($s === 'paid' || $s === 'in_bank') json_response(['error' => $rows[$pk]['name'] . ' is already ' . ($s === 'paid' ? 'paid by bank' : 'in a bank file') . ' for this month. Undo that first.'], 409);
            $list[] = [$pk, (string)$rows[$pk]['name'], $amt]; $tot += $amt;
        }
        $pdo->beginTransaction();
        try { $ins = $pdo->prepare("INSERT INTO po_cash (month, kind, pkey, name, amount, paid_on, given_by, note, by_name, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            foreach ($list as [$pk, $nm, $amt]) $ins->execute([$month, $kind, $pk, $nm, $amt, $on, $giver, $note, $by, date('Y-m-d H:i:s')]); $pdo->commit(); }
        catch (Throwable $e) { $pdo->rollBack(); json_response(['error' => 'Could not save the cash: ' . $e->getMessage()], 500); }
        json_response(['ok' => true, 'message' => '💵 Cash saved: ' . count($list) . ' ' . (count($list) === 1 ? 'person' : 'people') . ' · ₹' . number_format($tot, 0) . ' (given by ' . $giver . ').']);
    }
    if ($action === 'po.adj_save') {      // ✂ close / reopen the difference left after cash (Admin only; changes only this page, never the salary pages)
        $undo = !empty($in['undo']); $pks = array_values(array_unique(array_map('strval', (array)($in['pkeys'] ?? [])))); if (!$pks || count($pks) > 300) json_response(['error' => 'Tick who to close.'], 422);
        $rows = []; foreach (po_rows($pdo, $month, $kind) as $r) $rows[$r['pkey']] = $r;
        [$cashBy] = po_cash_load($pdo, $month, $kind);
        $pp = $pdo->prepare("SELECT COUNT(*) FROM po_pay WHERE month = ? AND kind = ? AND pkey = ?"); $n = 0; $sum = 0.0;
        foreach ($pks as $pk) {
            if (!isset($rows[$pk])) json_response(['error' => 'Someone is not in this month any more. Reload.'], 409);
            if ($undo) { $d = $pdo->prepare("DELETE FROM po_adj WHERE month = ? AND kind = ? AND pkey = ?"); $d->execute([$month, $kind, $pk]); $n += $d->rowCount(); continue; }
            $cash = (float)($cashBy[$pk] ?? 0); $pp->execute([$month, $kind, $pk]);
            if ($cash <= 0) json_response(['error' => $rows[$pk]['name'] . ': no cash is recorded. Record the cash first.'], 422);
            if ((int)$pp->fetchColumn() > 0) json_response(['error' => $rows[$pk]['name'] . ' is in a bank file; close is only for cash-paid people.'], 422);
            $adj = round((float)$rows[$pk]['amount'] - $cash, 2); if ($adj < 0.5) continue;      // nothing left to close
            $pdo->prepare("REPLACE INTO po_adj (month, kind, pkey, amount, by_name, created_at) VALUES (?, ?, ?, ?, ?, ?)")->execute([$month, $kind, $pk, $adj, $by, date('Y-m-d H:i:s')]); $n++; $sum += $adj;
        }
        json_response(['ok' => true, 'message' => $undo ? ('Reopened: ' . $n) : ('✂ Closed ' . $n . ' · ₹' . number_format($sum, 0) . ' difference set aside (shown as Paid).')]);
    }
    if ($action === 'po.cash_remove') {      // a wrong cash line: taken off, but kept with who removed it and when
        $u = $pdo->prepare("UPDATE po_cash SET removed_at = ?, removed_by = ? WHERE id = ? AND removed_at IS NULL"); $u->execute([date('Y-m-d H:i:s'), $by, (int)($in['id'] ?? 0)]);
        if (!$u->rowCount()) json_response(['error' => 'Not found (maybe already removed).'], 404);
        json_response(['ok' => true, 'message' => 'Cash entry removed.']);
    }
    if ($action === 'po.mark') {      // after the bank: paid (with the UTR), or back to pending (the bank refused / a mistake)
        $ids = array_values(array_filter(array_map('strval', (array)($in['pkeys'] ?? [])))); $st = (string)($in['status'] ?? 'paid'); if (!$ids) json_response(['error' => 'Pick who.'], 422);
        if ($st === 'pending') { $d = $pdo->prepare("DELETE FROM po_pay WHERE month = ? AND kind = ? AND pkey = ?"); foreach ($ids as $pk) $d->execute([$month, $kind, $pk]); json_response(['ok' => true, 'message' => 'Back to pending.']); }
        $utr = trim(mb_substr((string)($in['utr'] ?? ''), 0, 60)); $on = (string)($in['paid_on'] ?? $today); if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $on)) $on = $today;
        $u = $pdo->prepare("UPDATE po_pay SET status = 'paid', utr = ?, paid_on = ?, by_name = ? WHERE month = ? AND kind = ? AND pkey = ?"); $n = 0;
        foreach ($ids as $pk) { $u->execute([$utr, $on, $by, $month, $kind, $pk]); $n += $u->rowCount(); }
        json_response(['ok' => true, 'message' => $n . ' marked paid.']);
    }
    if ($action === 'po.bank_set') {      // the Admin types someone's bank details himself
        $pk = (string)($in['pkey'] ?? ''); if (!preg_match('/^[ex]:[0-9a-f]{1,16}$/', $pk)) json_response(['error' => 'Bad person.'], 422);
        $acc = preg_replace('/\s+/', '', (string)($in['account'] ?? '')); $ifsc = strtoupper(preg_replace('/\s+/', '', (string)($in['ifsc'] ?? ''))); $holder = trim(mb_substr((string)($in['holder'] ?? ''), 0, 160));
        if (array_key_exists('account2', $in) && preg_replace('/\s+/', '', (string)$in['account2']) !== $acc) json_response(['error' => 'The two account numbers are not the same — check the digits.'], 422);      // typed twice: checked here too
        if ($holder === '' || !preg_match('/^\d{6,20}$/', $acc) || !preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', $ifsc)) json_response(['error' => 'Check the name, the account number (digits) and the IFSC (like SBIN0001234).'], 422);
        $pdo->prepare("INSERT INTO po_bank (pkey, name, holder, account, ifsc, bank_name, upi, updated_at, by_name) VALUES (?, ?, ?, ?, ?, ?, '', ?, ?) ON DUPLICATE KEY UPDATE holder = VALUES(holder), account = VALUES(account), ifsc = VALUES(ifsc), bank_name = VALUES(bank_name), updated_at = VALUES(updated_at), by_name = VALUES(by_name)")
            ->execute([$pk, trim(mb_substr((string)($in['name'] ?? ''), 0, 160)), $holder, $acc, $ifsc, trim(mb_substr((string)($in['bank_name'] ?? ''), 0, 120)), date('Y-m-d H:i:s'), $by]);
        json_response(['ok' => true, 'message' => 'Bank details saved.']);
    }
    json_response(['error' => 'Unknown Payout action.'], 404);
}
