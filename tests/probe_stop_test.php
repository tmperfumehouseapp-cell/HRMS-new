<?php
// 6 Dec 2026: a "//" comment in the middle of a line swallowed the spam stop check of the probe ($bad was never set) - #9 and #10 got ~2,400 spam receipts.
// The stop check must be real code: $bad has to be assigned and read in non-comment tokens of wa_probe_tick.
$src = file_get_contents(__DIR__ . '/../empmanagment/wa_arescue.php'); $a = strpos($src, 'function wa_probe_tick'); $b = strpos($src, 'function wa_camp_watchdog');
if ($a === false || $b === false) { echo "probe_stop FAIL: function not found\n"; exit(1); }
$code = ''; foreach (token_get_all('<?php ' . substr($src, $a, $b - $a)) as $t) { if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) continue; $code .= is_array($t) ? $t[1] : $t; }
foreach (['$bad = 0;', '$bad += (int)$r[1]', 'if ($bad > 0)', "UPDATE wa_numbers SET camp_ok = 0, `hold` = 1 WHERE id = ?"] as $need) if (strpos($code, $need) === false) { echo "probe_stop FAIL: missing in code (commented out?): $need\n"; exit(1); }
echo "probe_stop ok\n";
