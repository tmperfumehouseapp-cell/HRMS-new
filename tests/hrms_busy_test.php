<?php
// 🛡 hrms_busy(): heavy counts that already have a stored answer give that answer while the server is busy, instead of starting another long scan
// (owner, 1 Dec 2026 23:55: "HRMS is not working" — two 7-day counts over the WhatsApp messages ran 6 minutes each, again and again, at load 47 on 8 cores).
// Run: php tests/hrms_busy_test.php
$api = file_get_contents(__DIR__ . '/../empmanagment/api.php');
if (!preg_match('/function hrms_busy\(.*?\n}/s', $api, $m)) { echo "hrms_busy not found in api.php\n"; exit(1); }
eval($m[0]);
$n = 0; $bad = 0; function ok($c, $t) { global $n, $bad; $n++; if (!$c) { $bad++; echo "FAIL: $t\n"; } }
ok(hrms_busy(2.0, [47.5, 35.0, 25.0], 8) === true, 'load 47 on 8 cores: busy');
ok(hrms_busy(2.0, [16.1, 9.0, 8.0], 8) === true && hrms_busy(2.0, [16.0, 9.0, 8.0], 8) === false, 'the line is 2 × the cores (16 on 8 cores): above it busy, at it not');
ok(hrms_busy(2.0, [9.0, 9.0, 9.0], 8) === false, 'a normal working load is not "busy"');
ok(hrms_busy(2.0, [5.0, 1.0, 1.0], 1) === false && hrms_busy(2.0, [6.5, 1.0, 1.0], 1) === true, 'a small server: never under load 6');
ok(hrms_busy(2.0, [50.0], 0) === true && hrms_busy(2.0, [3.0], 0) === false, 'cores not readable: counted as 1 (the line is 6)');
ok(hrms_busy(2.0, [], 8) === false, 'no load figure: not busy (the count runs as before)');
ok(hrms_busy(2.0, [12.0, 24.9, 26.0], 8) === true && hrms_busy(2.0, [12.0, 15.9, 26.0], 8) === false, 'a short dip of the 1-minute load does not count: the 5-minute load is looked at too (the 15-minute one is not)');
ok(strpos(file_get_contents(__DIR__ . '/../empmanagment/wq_pace.php'), "strtotime((string)\$l) > time() - 3600") !== false, 'reply pace: a scan that ran out of time is tried again after an hour, not every 15 minutes');
ok(hrms_busy(4.0, [20.0], 8) === false && hrms_busy(1.0, [20.0], 8) === true, 'the line can be set by the caller');
ok(is_bool(hrms_busy()), 'with nothing given it reads the real server and answers yes / no');
// the wiring: the heavy counts ask it, always with a stored copy in hand, and always behind function_exists (the files are also loaded without api.php in tests)
$pace = file_get_contents(__DIR__ . '/../empmanagment/wq_pace.php'); $dq = file_get_contents(__DIR__ . '/../empmanagment/wa_dq.php'); $more = file_get_contents(__DIR__ . '/../empmanagment/wa_more.php');
ok(strpos($pace, "if (function_exists('hrms_busy') && hrms_busy() && wq_pace_tables(\$pdo))") !== false && strpos($pace, "(\$days === 30 ? 21600 : (\$days === 7 ? 10800 : 1800))") !== false, 'reply pace: stored copy while busy; kept 6 h / 3 h / 30 min');
ok(strpos($pace, "strtotime((string)\$r['at']) > time() - 86400") !== false, 'reply pace: the copy given while busy is at most a day old');
ok(strpos($dq, "> time() - 86400 && function_exists('hrms_busy') && hrms_busy()) return \$hit;") !== false && strpos($dq, "(\$hit['t'] ?? 0) > time() - 10800) return \$hit;") !== false, 'delivery range: kept 3 h; stored copy while busy');
ok(strpos($dq, "wa_dq_hours(\$pdo, (function_exists('hrms_busy') && hrms_busy()) ? 900 : 120)") !== false, 'hourly delivery: the background refresh waits while busy, never longer than the 15 minutes a page accepts');
ok(strpos($dq, "hrms_memo('wa_dq_week_old:' . \$from, 3600, \$__old)") !== false, 'the days before today are read once an hour');
ok(strpos($more, "function_exists('hrms_busy') && hrms_busy()") !== false, 'per-number 7-day totals: stored copy while busy');
ok(substr_count($pace . $dq . $more, 'hrms_busy()') === substr_count($pace . $dq . $more, "function_exists('hrms_busy') && hrms_busy()"), 'every call is behind function_exists');
$sc = file_get_contents(__DIR__ . '/../empmanagment/wa_scale.php');
ok(strpos($sc, "\$__busy = !\$force && function_exists('hrms_busy') && hrms_busy();") !== false && strpos($sc, "time() - (\$__busy ? 86400 : 3600)") !== false, 'customer summary: while busy the light update goes on (up to a day)');
ok(strpos($sc, "if (\$age >= 999999) { wa_cust_refresh(\$pdo, 0, true); return; }") !== false && strpos($sc, "if (\$age > 3600 && !(function_exists('hrms_busy') && hrms_busy()) && (int)setting_get(\$pdo, 'wa_cust_try_at', '0') < time() - 1800) wa_cust_refresh(\$pdo, 0, true);") !== false, 'a page no longer forces a full rebuild of an existing summary on a busy server, nor within 30 minutes of the last attempt; a summary never built is built at once');
ok(strpos($sc, "setting_set(\$pdo, 'wa_cust_try_at', (string)time());") !== false && strpos($sc, "setting_set(\$pdo, 'wa_cust_try_at', (string)time());") < strpos($sc, 'DROP TABLE IF EXISTS wa_cust_new'), 'the attempt is stamped before the rebuild starts (a rebuild that dies half-way still counts)');
ok(strpos($sc, "if ((\$__busy || (!\$force && \$__tried)) && wa_cust_age(\$pdo) < 999999) {") !== false, 'the engine does not start another full rebuild within 30 minutes of the last attempt either');
ok(strpos($more, "< time() - 86400) \$needScan = true;") !== false && strpos($more, "if (\$needScan && isset(\$fc['_t']) && function_exists('hrms_busy') && hrms_busy()) \$needScan = false;") !== false, 'first template of each number: the scan of all messages at most once a day, never on a busy server');
echo ($bad ? "$bad of $n FAILED\n" : "all $n passed\n"); exit($bad ? 1 : 0);
