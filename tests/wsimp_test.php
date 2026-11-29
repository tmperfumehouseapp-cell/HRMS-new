<?php
// Simple orders pilot (wa_simple.php): the pure rules — which chat is simple, what the customer answered, size / quantity next to a perfume name. Run: php tests/wsimp_test.php
require __DIR__ . '/../empmanagment/wa_simple.php';   // without $pdo / json_response the file only defines its functions
$bad = 0; $eq = function ($n, $a, $b) use (&$bad) { if ($a !== $b) { $bad++; echo "FAIL $n: got " . json_encode($a, JSON_UNESCAPED_UNICODE) . " expected " . json_encode($b, JSON_UNESCAPED_UNICODE) . "\n"; } };
$m = function ($dir, $body, $who = '', $mt = 'text', $ago = 0, $emp = 0) { static $id = 0; $id++; return ['id' => $id, 'dir' => $dir, 'mtype' => $mt, 'who' => $who !== '' ? $who : ($dir === 'in' ? 'customer' : 'bot'), 'emp_id' => $emp, 'body' => $body, 'ts' => date('Y-m-d H:i:s', time() - $ago)]; };

// roles
$eq('customer', wsimp_role($m('in', 'hi')), 'C'); $eq('salesperson', wsimp_role($m('out', 'x', 'emp', 'text', 0, 4)), 'S'); $eq('phone app', wsimp_role($m('out', 'x', 'phone')), 'S');
$eq('bot', wsimp_role($m('out', 'x', 'bot')), 'B'); $eq('price offer engine', wsimp_role($m('out', 'x', 'offer')), 'B'); $eq('campaign', wsimp_role($m('out', 'x', 'campaign', 'template')), 'M');
// the conversation starts after a 24 h silence (our templates do not count)
$conv = wsimp_conv([$m('in', 'old', '', 'text', 5 * 86400), $m('out', 'old answer', 'emp', 'text', 5 * 86400 - 60, 3), $m('out', 'campaign', 'campaign', 'template', 86400), $m('in', 'aventus 50 ml', '', 'text', 100), $m('out', 'ok', 'bot', 'text', 90)]);
$eq('old talk is cut off', array_column($conv, 'body'), ['aventus 50 ml', 'ok']);
$eq('reactions are ignored', count(wsimp_conv([$m('in', '👍', '', 'reaction'), $m('in', 'hi')])), 1);
// simple or not
$eq('simple', wsimp_simple([$m('in', 'Aventus 50 ml chahiye'), $m('out', 'Rs 699', 'bot')]), [true, '']);
$eq('salesperson', wsimp_simple([$m('in', 'Aventus 50 ml'), $m('out', '699', 'emp', 'text', 0, 2)])[0], false);
$eq('photo', wsimp_simple([$m('in', '', '', 'image'), $m('in', 'this one')])[1], 'photo / video / document');
$eq('voice', wsimp_simple([$m('in', '', '', 'audio')])[1], 'voice note');
$eq('bargaining', wsimp_simple([$m('in', 'thoda kam karo')])[1], 'bargaining words');
$eq('advice', wsimp_simple([$m('in', 'konsa best hai?')])[1], 'advice words');
$eq('complaint', wsimp_simple([$m('in', 'mera parcel kab aayega')])[1], 'complaint words');
$eq('call', wsimp_simple([$m('in', 'call me please')])[1], 'call words');
$eq('wholesale', wsimp_simple([$m('in', 'wholesale rate?')])[1], 'wholesale words');
$eq('other product', wsimp_simple([$m('in', 'shower gel bhi chahiye')])[1], 'other product words');
$nine = []; for ($i = 0; $i < 9; $i++) $nine[] = $m('in', 'hmm'); $eq('9 messages', wsimp_simple($nine)[1], 'more than 8 customer messages'); $eq('9 messages with slack', wsimp_simple($nine, 4)[0], true);
$eq('3 days', wsimp_simple([$m('in', 'a', '', 'text', 2 * 86400), $m('in', 'b', '', 'text', 86400), $m('in', 'c')])[0], count(array_unique([date('Y-m-d', time() - 2 * 86400), date('Y-m-d', time() - 86400), date('Y-m-d')])) <= 2);
$eq('button words are not judged', wsimp_simple([$m('in', 'Discount chahiye', '', 'button')])[0], true);
$eq('unless / wireless is not "less"', wsimp_simple([$m('in', 'wireless')])[0], true);
// the answer to the summary
foreach (['✅ Haan, link bhejo' => 'yes', 'haan bhejo' => 'yes', 'ok' => 'yes', 'Yes' => 'yes', 'ठीक है' => 'yes', 'હા' => 'yes', '➕ Ek aur add karo' => 'add', 'ek aur add karna hai' => 'add',
    '✏️ Kuch badlna hai' => 'change', 'nahi' => 'change', 'size change karo' => 'change', 'no' => 'change', 'COD milega?' => 'other', 'kitne din me aayega' => 'other'] as $t => $want) $eq('answer: ' . $t, wsimp_answer($t), $want);
// buying words
$eq('wants: order', wsimp_wants('Aventus 50 ml order karna hai'), true); $eq('wants: chahiye', wsimp_wants('2 sauvage chahiye'), true); $eq('wants: hello', wsimp_wants('hello'), false);
// size and quantity next to a name (folded text, like wa_prod_fold)
$f = ' aventus 50 ml 2 bottle '; $eq('size after, qty bottle', wsimp_size_qty($f, 0, 8, strlen($f)), [50, 2]);
$f = ' 2x aventus 100ml '; $eq('2x before', wsimp_size_qty($f, 3, 8, strlen($f)), [100, 2]);
$f = ' aventus 50ml 2 '; $eq('"50ml x 2" (x folded away)', wsimp_size_qty($f, 0, 8, strlen($f)), [50, 2]);
$f = ' 3 aventus 50 ml '; $eq('number before the name', wsimp_size_qty($f, 2, 8, strlen($f)), [50, 3]);
$f = ' aventus chahiye '; $eq('no size', wsimp_size_qty($f, 0, 8, strlen($f)), [null, 1]);
$f = ' aventus 100ml aur ombre nomade 50 ml '; $p2 = strpos($f, ' ombre'); $eq('first of two', wsimp_size_qty($f, 0, 8, $p2), [100, 1]); $eq('second of two', wsimp_size_qty($f, $p2, 13, strlen($f), 14), [50, 1]);
$f = ' aventus aur sauvage 50 ml '; $p2 = strpos($f, ' sauvage'); $eq('one size for both (first)', wsimp_size_qty($f, 0, 8, $p2), [50, 1]);
// the summary text
$t = wsimp_summary_text([['title' => 'Aventus', 'size' => '50 ml', 'qty' => 2]], ['subtotal' => 1998, 'discount' => 699, 'total' => 1299], [550, 1849, 50]);
$eq('summary: line', strpos($t, '• Aventus (50 ml) × 2') !== false, true); $eq('summary: price', strpos($t, '~₹1,998~ *₹1,299*') !== false, true); $eq('summary: add-on', strpos($t, '*₹550* aur dekar ek aur 50 ml') !== false, true);
$t = wsimp_summary_text([['title' => 'Aventus', 'size' => '50 ml', 'qty' => 1]], ['subtotal' => 699, 'discount' => 0, 'total' => 699], null);
$eq('summary: no discount, no add-on', strpos($t, '*Total: ₹699*') !== false && strpos($t, '💡') === false, true);
echo $bad ? "wsimp: $bad FAILED\n" : "wsimp: ok\n"; exit($bad ? 1 : 0);
