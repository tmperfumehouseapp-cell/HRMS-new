<?php
// Payout pays what the person's card shows: Total Budgeting's month + extra pay − deductions (PT, PF, advance). On a real test database.
// Run: PO_TEST_DSN='mysql:host=127.0.0.1;dbname=po_test' PO_TEST_USER=t PO_TEST_PASS=t php tests/payout_extra_test.php   (without PO_TEST_DSN it is SKIPPED and says so)
$dsn = getenv('PO_TEST_DSN'); if (!$dsn) { echo "payout extra test: SKIPPED (no PO_TEST_DSN)\n"; exit(0); }
require dirname(__DIR__) . '/empmanagment/payout.php';
$GLOBALS['SET'] = [];
function setting_get($pdo, $k, $def = null) { return $GLOBALS['SET'][$k] ?? $def; }
$bad = 0; $ck = function ($what, $got, $want) use (&$bad) { if ($got != $want) { echo "FAIL: $what = " . json_encode($got) . ', want ' . json_encode($want) . "\n"; $bad++; } };
$pdo = new PDO($dsn, getenv('PO_TEST_USER') ?: 'root', getenv('PO_TEST_PASS') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
foreach (['employees', 'departments', 'salary_extras', 'salary_deductions', 'salary_deduct_rules'] as $t) $pdo->exec("DROP TABLE IF EXISTS $t");
$pdo->exec("CREATE TABLE departments (department_id INT PRIMARY KEY, department_name VARCHAR(80))");
$pdo->exec("CREATE TABLE employees (employee_id INT PRIMARY KEY, full_name VARCHAR(80), status VARCHAR(20), designation VARCHAR(80), mobile VARCHAR(20), employee_code VARCHAR(20), department_id INT, monthly_salary DECIMAL(10,2))");
$pdo->exec("INSERT INTO departments VALUES (1, 'Dispatch'), (2, 'Sales Executive')");
$pdo->exec("INSERT INTO employees VALUES (1, 'Fixed One', 'approved', '', '', 'E1', 1, 30000), (2, 'Sales Two', 'approved', '', '', 'E2', 2, 0), (3, 'Plain Three', 'approved', '', '', 'E3', 1, 15000), (4, 'Pf Four', 'approved', '', '', 'E4', 1, 20000)");
require_once dirname(__DIR__) . '/empmanagment/salary_extra.php'; require_once dirname(__DIR__) . '/empmanagment/salary_deduct.php'; sx_tables($pdo); sd_tables($pdo);
$M = '2026-11';
$GLOBALS['SET']['po_tb_' . $M] = json_encode(['at' => '2026-12-03 10:00:00', 'upto' => '2026-11-30', 'people' => [
    ['id' => 1, 'name' => 'Fixed One', 'dept' => 'Dispatch', 'sal' => 30000, 'pen' => 50, 'total' => 29950],
    ['id' => 2, 'name' => 'Sales Two', 'dept' => 'Sales Executive', 'sal' => 0, 'comm' => 40000, 'pen' => 0, 'total' => 40000],
    ['id' => 3, 'name' => 'Plain Three', 'dept' => 'Dispatch', 'sal' => 15000, 'pen' => 0, 'total' => 15000],
    ['id' => 4, 'name' => 'Pf Four', 'dept' => 'Dispatch', 'sal' => 20000, 'pen' => 0, 'total' => 20000]]]);
$pdo->exec("INSERT INTO salary_extras (employee_id, on_date, amount, reason, by_name, created_at) VALUES (1, '2026-11-09', 500, 'Diwali holiday worked', 't', NOW()), (1, '2026-11-10', 500, 'Diwali holiday worked', 't', NOW()), (1, '2026-11-11', 500, 'Diwali holiday worked', 't', NOW()), (1, '2026-12-01', 900, 'next month', 't', NOW())");
$pdo->exec("INSERT INTO salary_deductions (employee_id, on_date, kind, amount, reason, by_name, created_at) VALUES (2, '2026-11-20', 'advance', 5000, '', 't', NOW()), (4, '2026-11-15', 'advance', 3000, '', 't', NOW())");
$pdo->exec("INSERT INTO salary_deduct_rules (employee_id, pt_off, pf, esic, by_name, updated_at) VALUES (4, 0, 1800, 0, 't', NOW()), (3, 0, 2400, 150, 't', NOW())"); $pdo->exec("UPDATE salary_deduct_rules SET pf = 0, pf_pct = 12 WHERE employee_id = 1");
$pdo->exec("INSERT INTO salary_deduct_rules (employee_id, pt_off, pf, esic, pf_pct, by_name, updated_at) VALUES (1, 0, 0, 150, 12, 't', NOW())");
$by = []; foreach (po_rows($pdo, $M, 'salary') as $r) $by[$r['name']] = $r;
// the owner's case: salary 30,000 − penalty 50 + extra pay 1,500 − PT 200 = 31,250 (Total Budgeting alone said 29,950)
$ck('fixed: extra pay of the month only', $by['Fixed One']['extra'], 1500); $ck('fixed: PT 200 + PF 12% of 30,000 + ESIC 150', $by['Fixed One']['deduct'], 3950); $ck('fixed: paid', $by['Fixed One']['amount'], 29950 + 1500 - 3950);
$ck('commission only: PT and the advance are cut', $by['Sales Two']['deduct'], 5200); $ck('commission only: paid', $by['Sales Two']['amount'], 34800);
$pdo->exec("INSERT INTO employees VALUES (5, 'Idle Five', 'approved', '', '', 'E5', 2, 0)"); $t2 = json_decode($GLOBALS['SET']['po_tb_' . $M], true); $t2['people'][] = ['id' => 5, 'name' => 'Idle Five', 'sal' => 0, 'comm' => 0, 'total' => 0]; $GLOBALS['SET']['po_tb_2026-12'] = json_encode($t2);
$z = []; foreach (po_rows($pdo, '2026-12', 'salary') as $r) $z[$r['name']] = $r; $ck('nothing earned: no PT', $z['Idle Five']['deduct'], 0); $ck('nothing earned: nothing to pay', $z['Idle Five']['amount'], 0);
$ck('PT + PF + ESIC from the saved rule', $by['Plain Three']['deduct'], 2750); $ck('PT + PF + ESIC: paid', $by['Plain Three']['amount'], 12250);
$ck('PT + PF + advance', $by['Pf Four']['deduct'], 5000); $ck('PT + PF + advance: paid', $by['Pf Four']['amount'], 15000);
$GLOBALS['SET']['po_tb_2026-10'] = json_encode(['people' => [['id' => 3, 'name' => 'Plain Three', 'sal' => 15000, 'total' => 15000]]]);
$o = []; foreach (po_rows($pdo, '2026-10', 'salary') as $r) $o[$r['name']] = $r; $ck('a month before the deductions start: unchanged', $o['Plain Three']['amount'], 15000);
echo $bad ? "payout extra test: $bad problem(s)\n" : "payout extra test: ok (with the database)\n"; exit($bad ? 1 : 0);
