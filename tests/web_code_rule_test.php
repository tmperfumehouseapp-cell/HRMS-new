<?php
// Offline check of the start day of the code rule on website orders (cm_web_code_on) and that both commission engines use it. Run: php tests/web_code_rule_test.php
$api = file_get_contents(dirname(__DIR__) . '/empmanagment/api.php'); $cm = file_get_contents(dirname(__DIR__) . '/empmanagment/budget_cm.php');
if (!preg_match('/\nfunction cm_web_code_on\(.*?\n\}\n/s', $api, $m)) { echo "FAIL: cm_web_code_on not found\n"; exit(1); }
$bad = 0; $run = function (string $setting, string $day) use ($m) {      // each case in its own process (the function remembers the setting)
    $f = tempnam(sys_get_temp_dir(), 'wc'); file_put_contents($f, '<?php function setting_get($p, $k, $d = null) { $v = ' . var_export($setting, true) . '; return $v === "(default)" ? $d : $v; }' . $m[0] . ' echo cm_web_code_on(new PDO("sqlite::memory:"), ' . var_export($day, true) . ') ? "on" : "off";');
    $o = trim((string)shell_exec('php ' . escapeshellarg($f))); unlink($f); return $o; };
foreach ([['(default)', '2026-11-28', 'off'], ['(default)', '2026-11-30', 'off'], ['(default)', '2026-12-01', 'on'], ['(default)', '2026-12-15', 'on'], ['off', '2026-12-15', 'off'], ['', '2026-12-15', 'off'], ['2026-12-10', '2026-12-09', 'off'], ['2026-12-10', '2026-12-10', 'on']] as $c)
    if (($g = $run($c[0], $c[1])) !== $c[2]) { echo "FAIL: setting {$c[0]} day {$c[1]} = $g, want {$c[2]}\n"; $bad++; }
// the paying engine: a website order counts for the limit and loses its exemption only when the rule is on
foreach (["strpos((string)(\$o['key'] ?? ''), 'manual|') === 0 && !(\$webRule && !empty(\$o['web']))", "(!empty(\$o['web']) && !\$webRule)) ? 1.0 : \$nocodeF"] as $w) if (strpos($cm, $w) === false) { echo "FAIL: budget_cm.php lacks: $w\n"; $bad++; }
// the salesperson's own screen (coach_day) follows the same rule: no place left that exempts a website order without asking the start day
if (preg_match_all('/empty\(\$o\[\'web\'\]\)(?!\s*(\|\||&&)\s*!?\$webRule)(?!\)\s*\))/', substr($api, strpos($api, 'function coach_day('), 40000), $x) && count($x[0]) > 1) { echo "FAIL: coach_day still exempts website orders in " . count($x[0]) . " places\n"; $bad++; }
// the same decision as the engine, on a small day: 4 website orders, 1 with a code, limit 70%, no-code rate 50%
$orders = [['code' => 'A1', 'web' => 1, 'key' => 'manual|1', 'amt' => 1000], ['code' => '', 'web' => 1, 'key' => 'manual|2', 'amt' => 1000], ['code' => '', 'web' => 1, 'key' => 'manual|3', 'amt' => 1000], ['code' => '', 'web' => 1, 'key' => 'manual|4', 'amt' => 1000]];
$pay = function (bool $webRule) use ($orders) { $n = count($orders); $nCode = 0; $nMan = 0; foreach ($orders as $o) { if ($o['code'] !== '') $nCode++; if (strpos($o['key'], 'manual|') === 0 && !($webRule && !empty($o['web']))) $nMan++; }
    $need = ($n - $nMan) <= 0 ? 0 : (int)max(1, round(($n - $nMan) * 70 / 100)); $codeOk = $need > 0 && $nCode >= $need; $t = 0.0;
    foreach ($orders as $o) { $f = ($o['code'] !== '' || $codeOk || (!empty($o['web']) && !$webRule)) ? 1.0 : 0.5; $t += $o['amt'] * 6 / 100 * $f; } return $t; };
if ($pay(false) !== 240.0) { echo "FAIL: before the start day the 4 orders pay " . $pay(false) . ", want 240\n"; $bad++; }
if ($pay(true) !== 150.0) { echo "FAIL: from the start day the 4 orders pay " . $pay(true) . ", want 150 (3 without a code at half)\n"; $bad++; }
echo $bad ? "web code rule test: $bad problem(s)\n" : "web code rule test: ok\n"; exit($bad ? 1 : 0);
