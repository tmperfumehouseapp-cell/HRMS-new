<?php
// Owner, 29 Nov 2026: on 28 Nov a NEW file (the hand-written messages) was saved under the name of an EXISTING one (wa_hand.php). The HOT hand-over
// (wa_hot_intent / wa_hot_flag / wa_hot_scan / wa_next_person, the call-now alert, Accept / Remind / payment-link actions) vanished for 19 hours without
// any error, because every caller checks function_exists() first. This test stops the deploy when that can happen again:
//   1. the critical functions and actions must exist in their own files;
//   2. no function may DISAPPEAR from a WhatsApp module file (the files wa.php / wa_more.php load). Snapshot: tests/wa_funcs.json.
// Removed or moved a function ON PURPOSE? Run   php tests/hand_guard_test.php --update   and commit tests/wa_funcs.json with your change.
$dir = dirname(__DIR__) . '/empmanagment'; $snapF = __DIR__ . '/wa_funcs.json'; $bad = [];
$funcs = function (string $file): array {
    $t = token_get_all(file_get_contents($file)); $o = [];
    for ($i = 0, $n = count($t); $i < $n; $i++) { if (!is_array($t[$i]) || $t[$i][0] !== T_FUNCTION) continue;
        for ($j = $i + 1; $j < $n; $j++) { if (is_array($t[$j]) && $t[$j][0] === T_WHITESPACE) continue; if (is_array($t[$j]) && $t[$j][0] === T_STRING) $o[] = strtolower($t[$j][1]); break; } }   // anonymous functions have no name: skipped
    $o = array_values(array_unique($o)); sort($o); return $o;
};
// the WhatsApp module family: wa.php, wa_more.php and every file they load, plus the files the bot and the checkout link use
$set = ['wa.php' => 1, 'wa_more.php' => 1, 'wa_rs_hand.php' => 1, 'store_orders.php' => 1, 'price_charts.php' => 1];
foreach (['wa.php', 'wa_more.php'] as $f) { preg_match_all("/require(?:_once)?\\s*\\(?\\s*__DIR__\\s*\\.\\s*'\\/([A-Za-z0-9_]+\\.php)'/", (string)@file_get_contents($dir . '/' . $f), $mm); foreach ($mm[1] as $x) $set[$x] = 1; }
$now = []; foreach (array_keys($set) as $f) if (is_file($dir . '/' . $f)) $now[$f] = $funcs($dir . '/' . $f); ksort($now);

// 1. critical pieces, each in its own file
$must = [
    'wa_hand.php' => ['f' => ['wa_hot_intent', 'wa_hot_flag', 'wa_hot_scan', 'wa_hot_clear', 'wa_next_person'], 's' => ["'wa.accept'", "'wa.remind'", "'wa.remind_done'", "'wa.hand_mark'", "'wa.paylink_make'"]],
    'wa_rs_hand.php' => ['f' => ['wa_rs_hand'], 's' => []],
    'wa_simple.php' => ['f' => ['wsimp_try', 'wsimp_refresh', 'wsimp_cart'], 's' => ["'wa.simple_get'", "'wa.simple_cfg'"]],
    'wa_growth.php' => ['f' => ['wag_bot_scan', 'wag_bot_followup'], 's' => ['wsimp_try(']],
    'wa.php' => ['f' => ['wa_send_text', 'wa_send_buttons', 'wa_event', 'wa_contact'], 's' => []],
    'wso.php' => ['f' => ['wso_post', 'wso_body', 'wso_table'], 's' => []],
    'wa_more.php' => ['f' => [], 's' => ["/wa_hand.php'", "/wa_simple.php'", "/wso.php'", "/wa_growth.php'"]],
];
foreach ($must as $f => $m) {
    if (!is_file($dir . '/' . $f)) { $bad[] = "$f is missing"; continue; }
    $have = $now[$f] ?? $funcs($dir . '/' . $f); $src = file_get_contents($dir . '/' . $f);
    foreach ($m['f'] as $fn) if (!in_array($fn, $have, true)) $bad[] = "$f: function $fn() is gone";
    foreach ($m['s'] as $s) if (strpos($src, $s) === false) $bad[] = "$f: $s is gone";
}
// 🤖 the bot's sales lane must be loaded BEFORE wq.php (its wq.* actions answer while it is being included): live 29 Nov 19:05, 17 lane chats were taken from Requests
$__wm = (string)@file_get_contents($dir . '/wa_more.php'); $__p1 = strpos($__wm, 'wa_simple_ensure()'); $__p2 = strpos($__wm, "\nrequire_once __DIR__ . '/wq.php';");   // the top-level load (a function may load it again later)
if ($__p1 === false || $__p2 === false || $__p1 > $__p2) $bad[] = 'wa_more.php: wa_simple_ensure() must run before wq.php is loaded (the bot\'s lane chats would be offered in Requests)';
if (strpos((string)@file_get_contents($dir . '/wa.php'), "wa_simple_ensure() && wsimp_is_reserved(\$pdo, \$key)) return;") === false) $bad[] = 'wa.php wa_assign_to: the lane check must load wa_simple.php itself (wa_simple_ensure)';
if (in_array('wa_rs_hand', $now['wa_hand.php'] ?? [], true)) $bad[] = 'wa_hand.php holds wa_rs_hand(): the hand-written messages belong in wa_rs_hand.php, wa_hand.php is the HOT hand-over';

// 2. nothing disappears from a module file
if (in_array('--update', $argv ?? [], true)) { file_put_contents($snapF, json_encode($now, JSON_PRETTY_PRINT) . "\n"); echo "hand guard: snapshot written (" . count($now) . " files, " . array_sum(array_map('count', $now)) . " functions)\n"; exit($bad ? 1 : 0); }
$snap = json_decode((string)@file_get_contents($snapF), true); if (!is_array($snap)) $bad[] = 'tests/wa_funcs.json is missing: run php tests/hand_guard_test.php --update';
foreach ((array)$snap as $f => $list) {
    if (!isset($now[$f])) { if (!is_file($dir . '/' . $f)) $bad[] = "$f was deleted (it is in the snapshot)"; else $now[$f] = $funcs($dir . '/' . $f); }
    $gone = array_values(array_diff((array)$list, $now[$f] ?? [])); if (!$gone) continue;
    $bad[] = "$f lost " . count($gone) . " function(s): " . implode(', ', array_slice($gone, 0, 12)) . (count($gone) > 12 ? ' …' : '') . (count($gone) >= max(3, (int)(count($list) / 2)) ? '  ← the whole file looks REPLACED by another one (a new file saved under an existing name?)' : '');
}
if ($bad) { echo "hand guard: FAILED\n  " . implode("\n  ", $bad) . "\nRemoved or moved a function on purpose? Run: php tests/hand_guard_test.php --update and commit tests/wa_funcs.json.\n"; exit(1); }
echo "hand guard: ok (" . count($now) . " WhatsApp files, " . array_sum(array_map('count', $now)) . " functions)\n"; exit(0);
