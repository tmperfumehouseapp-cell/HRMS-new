<?php
// The MONEY PATH of Payout with cash, on a real test database (MariaDB / MySQL): cash in full, cash in part + the rest by bank, a wrong line removed, who may do it,
// and the saved ticks. Run: PO_TEST_DSN='mysql:host=127.0.0.1;dbname=po_test' PO_TEST_USER=t PO_TEST_PASS=t php tests/payout_cash_test.php
// Without PO_TEST_DSN only the pure split is checked (the database part is skipped and says so).
require dirname(__DIR__) . '/empmanagment/payout.php';
$bad = 0; $ck = function ($what, $got, $want) use (&$bad) { if ($got != $want) { echo "FAIL: $what = " . json_encode($got) . ', want ' . json_encode($want) . "\n"; $bad++; } };
$ck('no cash: all pending', po_split(18000, 0, null, ''), [18000.0, 'pending']);
$ck('all in cash: paid', po_split(18000, 18000, null, ''), [0.0, 'paid']);
$ck('part cash: the rest is pending', po_split(18000, 5000, null, ''), [13000.0, 'pending']);
$ck('more cash than the amount: paid, nothing left', po_split(18000, 20000, null, ''), [0.0, 'paid']);
$ck('a bank row stands as it is', po_split(18000, 5000, 13000.0, 'in_bank'), [13000.0, 'in_bank']);
$ck('nothing to pay, no cash: still pending (not "paid")', po_split(0, 0, null, ''), [0.0, 'pending']);
$dsn = getenv('PO_TEST_DSN');
if (!$dsn) { echo $bad ? "payout cash test: $bad problem(s)\n" : "payout cash test: ok (the split only; no PO_TEST_DSN, the database part was SKIPPED)\n"; exit($bad ? 1 : 0); }

class JR extends Exception { public $d; public $c; function __construct($d, $c) { parent::__construct('jr'); $this->d = $d; $this->c = $c; } }
$GLOBALS['ROLE'] = 'Admin'; $GLOBALS['IN'] = []; $GLOBALS['SET'] = [];
function json_response($d, $c = 200) { throw new JR($d, $c); }
function json_input() { return $GLOBALS['IN']; }
function require_auth() { return ['role' => $GLOBALS['ROLE'], 'full_name' => 'Test ' . $GLOBALS['ROLE']]; }
function setting_get($pdo, $k, $def = null) { return $GLOBALS['SET'][$k] ?? $def; }
function setting_set($pdo, $k, $v) { $GLOBALS['SET'][$k] = $v; }
$pdo = new PDO($dsn, getenv('PO_TEST_USER') ?: 'root', getenv('PO_TEST_PASS') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
foreach (['po_cash', 'po_sel', 'po_pay', 'po_batch', 'po_bank', 'po_link'] as $t) $pdo->exec("DROP TABLE IF EXISTS $t");
$GLOBALS['SET']['budget_cfg'] = json_encode(['expenses' => [['name' => 'Rent', 'amount' => 10000], ['name' => 'Light', 'amount' => 5000]]]);
$M = '2026-11'; $rent = 'x:' . substr(md5('rent'), 0, 16); $light = 'x:' . substr(md5('light'), 0, 16);
$call = function (string $a, array $in = [], string $method = 'POST') use ($pdo, $M) {
    $_SERVER['REQUEST_METHOD'] = $method; $_GET = ['month' => $M, 'kind' => 'expense']; $GLOBALS['IN'] = $in + ['month' => $M, 'kind' => 'expense'];
    try { po_handle($pdo, $a); } catch (JR $e) { return [$e->c, $e->d]; } return [0, null];
};
$list = function () use ($call) { [, $d] = $call('po.list', [], 'GET'); $by = []; foreach ($d['rows'] as $r) $by[$r['name']] = $r; return [$d, $by]; };
$cash = fn($items, $x = []) => $call('po.cash_add', ['items' => $items, 'paid_on' => '2026-12-01', 'given_by' => 'Owner'] + $x);

[$d, $by] = $list(); $ck('start: total', $d['total'], 15000); $ck('start: paid', $d['paid'], 0); $ck('start: cash', $d['cash_total'], 0);
// who may: HR sees, only the Admin pays
$GLOBALS['ROLE'] = 'HR'; [$c] = $cash([['pkey' => $rent, 'amount' => 10000]]); $ck('HR cannot add cash', $c, 403); [$c] = $call('po.list', [], 'GET'); $ck('HR can see the list', $c, 200); $GLOBALS['ROLE'] = 'Admin';
// bad input changes nothing
[$c] = $cash([['pkey' => $rent, 'amount' => 0]]); $ck('amount 0 refused', $c, 422);
[$c] = $cash([['pkey' => $rent, 'amount' => 100], ['pkey' => $rent, 'amount' => 100]]); $ck('the same person twice refused', $c, 422);
[$c] = $call('po.cash_add', ['items' => [['pkey' => $rent, 'amount' => 100]], 'paid_on' => '2026-12-01', 'given_by' => '']); $ck('no giver refused', $c, 422);
[$c] = $cash([['pkey' => 'x:ffff', 'amount' => 100]]); $ck('unknown person refused', $c, 409);
$ck('nothing was saved by the refused calls', (int)$pdo->query("SELECT COUNT(*) FROM po_cash")->fetchColumn(), 0);
// 1. the whole amount in cash
[$c, $r] = $cash([['pkey' => $rent, 'amount' => 10000]]); $ck('full cash saved', $c, 200);
[$d, $by] = $list(); $ck('Rent is paid', $by['Rent']['status'], 'paid'); $ck('Rent: nothing left for the bank', $by['Rent']['pay_amount'], 0); $ck('Rent cash', $by['Rent']['cash'], 10000);
$ck('total stays', $d['total'], 15000); $ck('paid', $d['paid'], 10000); $ck('left', $d['left'], 5000); $ck('cash total', $d['cash_total'], 10000); $ck('people paid', $d['n_paid'], 1);
// 2. a part in cash, the rest by bank
[$c] = $cash([['pkey' => $light, 'amount' => 2000]]); $ck('part cash saved', $c, 200);
[$d, $by] = $list(); $ck('Light still pending', $by['Light']['status'], 'pending'); $ck('Light: rest for the bank', $by['Light']['pay_amount'], 3000); $ck('paid after part cash', $d['paid'], 12000); $ck('left after part cash', $d['left'], 3000);
$GLOBALS['SET']['po_budget_' . date('Y-m-d')] = '100000';
[$c, $r] = $call('po.batch_make', ['items' => [['pkey' => $light, 'amount' => 3000]]]); $ck('no bank details: refused', $c, 422);
$pdo->prepare("INSERT INTO po_bank (pkey, name, holder, account, ifsc, bank_name, upi, updated_at, by_name) VALUES (?, 'Light', 'Power Co', '123456789', 'SBIN0001234', 'SBI', '', NOW(), 't')")->execute([$light]);
[$c, $r] = $call('po.batch_make', ['items' => [['pkey' => $light, 'amount' => 5000]]]); $ck('the bank cannot pay the full amount again after cash', $c, 422);
[$c, $r] = $call('po.batch_make', ['items' => [['pkey' => $light, 'amount' => 3000]]]); $ck('bank file for the rest', $c, 200); $ck('the file has 3000.00', strpos((string)($r['csv'] ?? ''), '3000.00') !== false, true);
[$d, $by] = $list(); $ck('Light in the bank file', $by['Light']['status'], 'in_bank'); $ck('in bank', $d['in_bank'], 3000); $ck('total with a bank file', $d['total'], 15000); $ck('paid with a bank file', $d['paid'], 12000);
[$c] = $cash([['pkey' => $light, 'amount' => 500]]); $ck('no cash on top of a bank file', $c, 409);
[$c] = $call('po.mark', ['pkeys' => [$light], 'status' => 'paid', 'utr' => 'U1']); $ck('mark paid', $c, 200);
[$d, $by] = $list(); $ck('all paid', $d['paid'], 15000); $ck('nothing left', $d['left'], 0); $ck('cash total at the end', $d['cash_total'], 12000); $ck('2 cash lines listed', count($d['cash_rows']), 2); $ck('Light keeps its cash note', $by['Light']['cash'], 2000);
// 3. a wrong cash line is removed: the money is owed again, the line is kept with who removed it
$id = (int)$pdo->query("SELECT id FROM po_cash WHERE amount = 10000")->fetchColumn();
$GLOBALS['ROLE'] = 'HR'; [$c] = $call('po.cash_remove', ['id' => $id]); $ck('HR cannot remove cash', $c, 403); $GLOBALS['ROLE'] = 'Admin';
[$c] = $call('po.cash_remove', ['id' => $id]); $ck('removed', $c, 200); [$c] = $call('po.cash_remove', ['id' => $id]); $ck('cannot remove twice', $c, 404);
[$d, $by] = $list(); $ck('Rent pending again', $by['Rent']['status'], 'pending'); $ck('Rent owed again', $by['Rent']['pay_amount'], 10000); $ck('paid after the removal', $d['paid'], 5000); $ck('left after the removal', $d['left'], 10000);
$ck('the removed line is kept', $pdo->query("SELECT removed_by FROM po_cash WHERE id = $id")->fetchColumn(), 'Test Admin');
// 4. the ticks survive a refresh
[$c] = $call('po.sel_save', ['pkeys' => [$rent, 'bad key', $rent], 'amt' => [$rent => 9000, 'x' => 5]]); $ck('ticks saved', $c, 200);
[$d] = $list(); $ck('ticks come back', $d['sel']['pkeys'], [$rent]); $ck('typed amount comes back', (array)$d['sel']['amt'], [$rent => 9000.0]);
[$c] = $call('po.sel_save', ['pkeys' => [], 'amt' => []]); [$d] = $list(); $ck('cleared ticks stay cleared', $d['sel']['pkeys'], []);
$GLOBALS['ROLE'] = 'HR'; [$c] = $call('po.sel_save', ['pkeys' => [$rent]]); $ck('HR cannot save ticks', $c, 403);
echo $bad ? "payout cash test: $bad problem(s)\n" : "payout cash test: ok (with the database)\n"; exit($bad ? 1 : 0);
