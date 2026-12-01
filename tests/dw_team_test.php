<?php
// 🏅 dw.team (empmanagment/down_watch.php): the board for the salesperson's own My Sales. Who may open it, what is sent (and what is NOT), the same board as dw.board.
class JrOut extends Exception { public $data; public $http; function __construct($d, $c) { parent::__construct('jr'); $this->data = $d; $this->http = $c; } }
function json_response($d, int $c = 200): void { throw new JrOut($d, $c); }
function require_auth(): array { return $GLOBALS['AUTH']; }
function setting_get($pdo, $k, $d = null) { return $GLOBALS['SET'][$k] ?? $d; }
function setting_set($pdo, $k, $v): void { $GLOBALS['SET'][$k] = $v; }
function biz_today($pdo): string { return '2026-12-01'; }
function qb_ok($pdo, array $auth): bool { return ($auth['role'] ?? '') === 'Admin'; }
function rating_emps($pdo): array { return [1 => ['department_name' => 'Sales Executive', 'designation' => ''], 2 => ['department_name' => 'Sales Executive', 'designation' => '']]; }
function sales_role_kind($d, $g = '') { return stripos((string)$d, 'head') !== false ? 'head' : 'executive'; }
function cp_day_rows($pdo, $day) { return []; }
function ensure_ct_tables($pdo) { return true; }
function ct_snapshot($pdo, $day) { $GLOBALS['SNAP']++; return ['emps' => [
    1 => ['id' => 1, 'name' => 'Asha Patel', 'role_kind' => 'executive', 'queries' => 40, 'cq' => 5, 'orders' => 9, 'sales' => 23400.4, 'working' => true, 'target' => 50000, 'pct' => 47, 'arrive' => '10:02', 'pre' => ['amt' => 1]],
    2 => ['id' => 2, 'name' => 'Ravi Shah', 'role_kind' => 'executive', 'queries' => 30, 'cq' => 0, 'orders' => 3, 'sales' => 6000, 'working' => false, 'target' => 40000, 'arrive' => null]]]; }
$pdo = new PDO('sqlite::memory:');
$pdo->exec("CREATE TABLE departments (department_id INTEGER, department_name TEXT)");
$pdo->exec("CREATE TABLE employees (employee_id INTEGER, department_id INTEGER, status TEXT)");
$pdo->exec("INSERT INTO departments VALUES (1, 'Sales'), (2, 'Dispatch')");
$pdo->exec("INSERT INTO employees VALUES (1, 1, 'active'), (2, 1, 'active'), (5, 2, 'active'), (9, 1, 'ex')");
$n = 0; $bad = 0; function ok($c, $m) { global $n, $bad; $n++; if (!$c) { $bad++; echo "FAIL: $m\n"; } }
function call($act, $auth) { global $pdo; $GLOBALS['AUTH'] = $auth; $_GET = []; $action = $act;
    try { require __DIR__ . '/../empmanagment/down_watch.php'; } catch (JrOut $o) { return [$o->http, json_decode(json_encode($o->data), true)]; } return [0, null]; }
$GLOBALS['SET'] = []; $GLOBALS['SNAP'] = 0;

[$c] = call('dw.team', ['role' => 'Employee', 'employee_id' => 5]); ok($c === 403, 'a person outside Sales cannot open it');
[$c] = call('dw.team', ['role' => 'Employee', 'employee_id' => 9]); ok($c === 403, 'a person who left cannot open it');
[$c] = call('dw.team', ['role' => 'Employee', 'employee_id' => 0]); ok($c === 403, 'no employee: not allowed');
[$c, $b] = call('dw.team', ['role' => 'Employee', 'employee_id' => 1]);
ok($c === 200 && $b['me'] === 1 && $b['day'] === '2026-12-01', 'a salesperson opens it and is told who he is');
ok(count($b['emps']) === 2 && $b['emps'][0]['orders'] === 9 && $b['emps'][0]['sales'] === 23400 && $b['emps'][0]['queries'] === 40 && $b['emps'][0]['cq'] === 5, 'everybody\'s today figures are there (whole rupees)');
ok($b['emps'][1]['working'] === false, 'a person not working today is marked so');
ok(!isset($b['emps'][0]['target']) && !isset($b['emps'][0]['arrive']) && !isset($b['emps'][0]['pre']) && !isset($b['emps'][0]['pct']), 'no target, punch time or payment details go to the phone');
ok(isset($b['board']['team']) && isset($b['board']['best']) && array_key_exists('people', $b['board']) && $b['board']['day'] === '2026-12-01', 'the same board as dw.board comes with it');
[$c, $b2] = call('dw.team', ['role' => 'Admin', 'employee_id' => 0]); ok($c === 200 && $b2['me'] === 0, 'Admin may open it too');
[$c, $b3] = call('dw.board', ['role' => 'Employee', 'employee_id' => 1]); ok($c === 403, 'the admin board stays closed for a salesperson');
echo ($bad ? "$bad of $n FAILED\n" : "all $n passed\n"); exit($bad ? 1 : 0);
