<?php
// Offline check of the Sales page "12 AM – 12 AM" view (cal=1): only the listed read-only GET questions count days from midnight;
// everything else keeps the real Day timing. Run: php tests/cal_view_test.php
$src = file_get_contents(dirname(__DIR__) . '/empmanagment/api.php');
$fn = function ($name) use ($src) { if (!preg_match('/\nfunction ' . $name . '\(.*?\n\}\n/s', $src, $m)) { echo "FAIL: $name not found\n"; exit(1); } return $m[0]; };
$code = $fn('day_start_for') . $fn('biz_day_of') . $fn('biz_window');
$bad = 0;
function run($code, array $get, string $method, array $checks): int {   // each case in its own process (cal_view() remembers its answer)
    $f = tempnam(sys_get_temp_dir(), 'cv');
    file_put_contents($f, '<?php ' . 'function day_timing_get($p){return ["12:00","10:00","10:00","10:00","10:00","10:00","10:00"];} function day_timing_overrides($p){return [];}'
        . $GLOBALS['cv'] . $code . '$_GET=' . var_export($get, true) . '; $_SERVER["REQUEST_METHOD"]="' . $method . '"; $pdo=new PDO("sqlite::memory:"); $o=[];'
        . '$o["sat9"]=biz_day_of($pdo,"2026-11-28 09:00:00"); $o["mon9"]=biz_day_of($pdo,"2026-11-30 09:00:00"); $o["win"]=implode(" | ",biz_window($pdo,"2026-11-28","2026-11-29")); echo json_encode($o);');
    $o = json_decode(shell_exec('php ' . escapeshellarg($f)), true); unlink($f); $b = 0;
    foreach ($checks as $k => $want) if (($o[$k] ?? null) !== $want) { echo "FAIL: " . json_encode($get) . " $method $k = " . json_encode($o[$k] ?? null) . ", want $want\n"; $b++; }
    return $b;
}
$GLOBALS['cv'] = $fn('cal_view');
$real = ['sat9' => '2026-11-27', 'mon9' => '2026-11-29', 'win' => '2026-11-28 10:00:00 | 2026-11-30 09:59:59'];
$cal = ['sat9' => '2026-11-28', 'mon9' => '2026-11-30', 'win' => '2026-11-28 00:00:00 | 2026-11-29 23:59:59'];
$bad += run($code, ['action' => 'shopify.orders'], 'GET', $real);                     // normal page: business day as before
$bad += run($code, ['action' => 'shopify.orders', 'cal' => '1'], 'GET', $cal);        // 12 AM view: midnight to midnight, same as TM Admin
$bad += run($code, ['action' => 'team.sheet', 'cal' => '1'], 'GET', $cal);
$bad += run($code, ['action' => 'shopify.orders', 'cal' => '1'], 'POST', $real);      // never for a save
$bad += run($code, ['action' => 'commission.save', 'cal' => '1'], 'GET', $real);      // never for other questions
echo $bad ? "cal view test: $bad problem(s)\n" : "cal view test: ok\n"; exit($bad ? 1 : 0);
