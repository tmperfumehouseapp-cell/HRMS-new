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
    '✏️ Kuch badlna hai' => 'change', 'nahi' => 'change', 'size change karo' => 'change', 'no' => 'change', 'COD milega?' => 'other', 'kitne din me aayega' => 'other',
    // what customers really wrote before our salespeople's link (29 Nov)
    '👍' => 'yes', 'k' => 'yes', 'oky' => 'yes', 'cod' => 'yes', 'prepaid' => 'yes', 'cash on delivery' => 'yes', 'i want to order' => 'yes', 'order karna hai' => 'yes', 'le lunga' => 'yes', 'final' => 'yes',
    'cod hai?' => 'other', 'cod available' => 'other', 'price kya hai' => 'other', 'this one' => 'other', 'Ravi Kumar, 12 MG road, Surat 395007' => 'yes'] as $t => $want) $eq('answer: ' . $t, wsimp_answer($t), $want);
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
// 🤖 sales lane (owner, 29 Nov): photos / voice notes are read by the AI, videos / documents still go to a person, up to 40 customer messages
$eq('lane: photo ok', wsimp_simple_lane([$m('in', '', '', 'image'), $m('in', 'ye wala chahiye')]), [true, '']);
$eq('lane: voice ok', wsimp_simple_lane([$m('in', '', '', 'audio')]), [true, '']);
$eq('lane: video no', wsimp_simple_lane([$m('in', '', '', 'video')])[1], 'video / document');
$eq('lane: document no', wsimp_simple_lane([$m('in', '', '', 'document')])[1], 'video / document');
$f30 = []; for ($i = 0; $i < 30; $i++) $f30[] = $m('in', 'hmm'); $eq('lane: 30 messages ok', wsimp_simple_lane($f30)[0], true);
$f41 = []; for ($i = 0; $i < 41; $i++) $f41[] = $m('in', 'hmm'); $eq('lane: 41 messages no', wsimp_simple_lane($f41)[1], 'more than 40 customer messages');
$eq('lane: salesperson no', wsimp_simple_lane([$m('in', 'price?'), $m('out', 'x', 'emp', 'text', 0, 3)])[0], false);
// 🎯 a real buyer, not a tap on our feedback message (25 of the first 35 lane chats were feedback taps)
$fb = $m('out', "Hi ji 🙏\n\nTM Perfume House par aapka experience kaisa raha, ye feedback humein chahiye ⭐", 'campaign', 'template'); $c1 = $m('in', 'Very good', '', 'button');
$eq('buyer: feedback tap no', wsimp_lane_buyer($c1, [$fb, $c1]), false);
$rt = $m('out', 'Hello ji ⭐ TM Perfume House ke saath aapka experience kaisa raha ? *1 se 5 me rating dijiye*', 'campaign', 'template'); $c2 = $m('in', 'Price kya hai?', '', 'text');
$eq('buyer: typed after a rating message no', wsimp_lane_buyer($c2, [$rt, $c2]), false);
$pk = $m('out', 'Hi ji 🤔 Aapki purani khushboo khatam hone wali hogi na ? Dekhna chahenge ?', 'campaign', 'template'); $c3 = $m('in', 'Yes, show me', '', 'button');
$eq('buyer: a tap on a sales template is no longer taken (0.4 % even with a salesperson)', wsimp_lane_buyer($c3, [$pk, $c3]), false);
$c9 = $m('in', 'price kya hai 50 ml?'); $eq('buyer: a typed question after a sales template', wsimp_lane_buyer($c9, [$pk, $c9]), true);
$c4 = $m('in', 'Not now', '', 'button'); $eq('buyer: not now no', wsimp_lane_buyer($c4, [$pk, $c4]), false);
$c5 = $m('in', 'Can I get more info on this?'); $eq('buyer: typed question', wsimp_lane_buyer($c5, [$c5]), true);
$c6 = $m('in', 'Thank you'); $eq('buyer: bare thanks no', wsimp_lane_buyer($c6, [$c6]), false);
$c7 = $m('in', '', '', 'image'); $eq('buyer: a photo', wsimp_lane_buyer($c7, [$c7]), true);
$c8 = $m('in', 'not interested'); $eq('buyer: not interested no', wsimp_lane_buyer($c8, [$pk, $c8]), false);
// 🔔 cart / link reminders: five different texts each, the link in every link reminder, the total in the cart ones
$ls = []; $cs = []; for ($i = 0; $i < 5; $i++) { $ls[] = wsimp_nudge_text('link', $i, 2750, 'https://x.test/o/abc123'); $cs[] = wsimp_nudge_text('asked', $i, 2750, ''); }
$eq('nudge: 5 different link texts', count(array_unique($ls)), 5); $eq('nudge: 5 different cart texts', count(array_unique($cs)), 5);
$eq('nudge: link in every link text', count(array_filter($ls, function ($t) { return strpos($t, 'https://x.test/o/abc123') !== false; })), 5);
$eq('nudge: total in the cart texts', strpos($cs[0], '₹2,750') !== false && strpos($cs[3], '₹2,750') !== false, true);
$eq('nudge: no deadline / today-only claim', preg_match('/(today only|aaj hi|expire|khatam ho)/iu', implode(' ', array_merge($ls, $cs))), 0);
$eq('fu note: step 5 special price', strpos(wsimp_lane_fu_note(5), 'ONE chart column lower') !== false, true); $eq('fu note: no CART', strpos(wsimp_lane_fu_note(2), 'No CART line') !== false, true);
// 🤖 lane, 30 Nov (study of the bot's own chats): 5 follow-ups like our salespeople, the pick for him, the cart at once, no 'WhatsApp link' / 'team will confirm'
$eq('lane steps: 15 min, 45 min, 2 h special price (before the 3 h hand-over), 8 h, next day', wsimp_lane_steps(), [900, 2700, 7200, 28800, 64800]);
$cc = ['name' => 'Ravi Kumar']; $eq('lane fu texts: 45 min / 8 h / next day are their words, 15 min and 3 h are the AI', [strpos(wsimp_lane_fu_text(1, $cc), 'Hello Ravi! 😊') === 0, wsimp_lane_fu_text(0, $cc), wsimp_lane_fu_text(2, $cc), strpos(wsimp_lane_fu_text(3, $cc), 'Bas ek chhota sa follow-up') === 0, strpos(wsimp_lane_fu_text(4, $cc, time() - 86400), 'Kal aapko jo offer') !== false], [true, '', '', true, true]);
$eq('lane fu note 1: pick for him, never a bigger combo', [strpos(wsimp_lane_fu_note(1), 'PICK FOR HIM') !== false, strpos(wsimp_lane_fu_note(1), 'Never a bigger combo than his') !== false, strpos(wsimp_lane_fu_note(3), 'SPECIAL PRICE') !== false], [true, true, true]);
$eq('lane clean: WhatsApp link / team / system sentences go', [wsimp_lane_clean('Sir Rs 2,750 hai. Offers ke liye hamara WhatsApp link dekh sakte hain. Done kar du?'), wsimp_lane_clean('Main team se confirm karke batata hoon. Kaunsa size chahiye?'), wsimp_lane_clean('Done kar du sir?')], ['Sir Rs 2,750 hai. Done kar du?', 'Kaunsa size chahiye?', 'Done kar du sir?']);
$eq('lane holdback: a choice goes straight to the link, a question / bargain shows the cart first', [wsimp_lane_holdback('1 aur 2, do do bottle'), wsimp_lane_holdback('aventus 50 ml 2 bottle'), wsimp_lane_holdback('ok'), wsimp_lane_holdback('thoda kam karo'), wsimp_lane_holdback('cod hai?'), wsimp_lane_holdback('baad me batata hu')], [false, false, false, true, true, true]);
$eq('lane emoji cap: at most 3 (our top closers use ~1)', [wsimp_lane_emoji_cap('Sir 😊 ye best hai ✨🔥 aur 🎁 bhi 👍'), wsimp_lane_emoji_cap('Done kar du sir? 😊'), wsimp_lane_emoji_cap('1. Aventus – ⏳ 8-10 hrs')], ['Sir 😊 ye best hai ✨🔥 aur bhi', 'Done kar du sir? 😊', '1. Aventus – ⏳ 8-10 hrs']);
$T = 1796000000; $eq('lane resume: an "all sent" state before 18 h of silence goes on with the new ladder; done stays done', [wsimp_lane_fu_resume(2, 100, 999999, $T), wsimp_lane_fu_resume(9, $T - 300, 80 * 60, $T), wsimp_lane_fu_resume(6, $T - 3000, 10 * 3600, $T), wsimp_lane_fu_resume(8, $T - 15 * 3600, 19 * 3600, $T), wsimp_lane_fu_resume(6, $T - 60, 19 * 3600, $T), wsimp_lane_fu_resume(7, $T - 60, 5 * 60, $T), wsimp_lane_fu_resume(5, $T - 2 * 3600, 9000, $T), wsimp_lane_fu_resume(5, $T - 2 * 3600, 3 * 3600, $T)], [2, 2, 4, 4, 6, 0, 3, 3]);
$__n = 0; for ($__i = 0; $__i < 4000; $__i++) if (wsimp_lane_share_take('98' . sprintf('%08d', $__i * 7919), 25, '2026-11-30')) $__n++;
$eq('lane share 25 %: about a quarter of the customers, the same answer for the same customer, 100 = all, 0 = none', [$__n > 900 && $__n < 1100, wsimp_lane_share_take('9812345678', 25, '2026-11-30') === wsimp_lane_share_take('+91 98123 45678', 25, '2026-11-30'), wsimp_lane_share_take('9812345678', 100, '2026-11-30'), wsimp_lane_share_take('9812345678', 0, '2026-11-30')], [true, true, true, false]);
$eq('lane address: a pincode or a full address line is his address; a phone number, a combo or a short word is not', [wsimp_lane_addr_given('Ramesh Patel, 12 Shanti Nagar, near bus stand, Surat 395006'), wsimp_lane_addr_given('pincode 380015'), wsimp_lane_addr_given('Flat 302, Sai apartment, MG road, Pune'), wsimp_lane_addr_given('9876543210'), wsimp_lane_addr_given('+91 98765 43210'), wsimp_lane_addr_given('5 x 50 ml = 2199'), wsimp_lane_addr_given('ok done'), wsimp_lane_addr_given('near me kab aayega'), wsimp_lane_addr_given('मकान 12, गांधी नगर, स्टेशन रोड, अहमदाबाद')], [true, true, true, false, false, false, false, false, true]);
$eq('lane link text: our salespeople\'s link message by default; "order done" once he gave his address; "order done" + the same link after the link', [strpos(wsimp_lane_link_text('U1'), 'Here is your checkout link 🔗') === 0, strpos(wsimp_lane_link_text('U1'), 'Change / Add New Address') !== false, strpos(wsimp_lane_link_text('U2', 'done'), '✅ Order done ho gaya sir! 🎉') === 0, strpos(wsimp_lane_link_text('U2', 'done'), "\nU2\n") !== false, strpos(wsimp_lane_link_text('U3', 'again'), '✅ Thank you sir, order done ho gaya!') === 0, strpos(wsimp_lane_link_text('U3', 'again'), 'U3') !== false], [true, true, true, true, true, true]);
$__pk = "Sir aapke liye ye 3 best rahenge 👇\n1. Oud De Maracujá – ⏳ 8-10 hrs\n2. Dr Savage Edge – ⏳ 5-8 hrs\n3. Tmfd Oud & Woods – ⏳ 8-10 hrs\n\n*3 × 50 ml = ₹2,249* (offer price) 🎁\n\nDone kar du sir? Checkout link bana deta hun 😊";
$__cv = function ($last, $between = []) use ($__pk) { return array_merge([['dir' => 'in', 'who' => 'customer', 'mtype' => 'text', 'body' => '50 ml price?'], ['dir' => 'out', 'who' => 'bot', 'mtype' => 'text', 'body' => "Ravi sir, offer! 😊\n\n" . $__pk], ['dir' => 'out', 'who' => 'bot', 'mtype' => 'image', 'body' => '📷']], $between, [['dir' => 'in', 'who' => 'customer', 'mtype' => 'text', 'body' => $last]]); };
$eq('lane pick → cart: his yes right after our pick is the CART of that pick; a question, a bargain or another message between is not', [wsimp_lane_pick_cart($__cv('ok'), 'ok'), wsimp_lane_pick_cart($__cv('kitne din me aayega?'), 'kitne din me aayega?'), wsimp_lane_pick_cart($__cv('thoda kam karo'), 'thoda kam karo'), wsimp_lane_pick_cart($__cv('ok', [['dir' => 'in', 'who' => 'customer', 'mtype' => 'text', 'body' => 'women ke liye?']]), 'ok')], ["Okk done sir 👍\nCART: Oud De Maracujá 50ml x1; Dr Savage Edge 50ml x1; Tmfd Oud & Woods 50ml x1 = 2249", '', '', '']);
$eq('lane clean: "I will confirm the price and tell you" goes (our salespeople give the price at once); a normal line stays', [wsimp_lane_clean("Namaste ji 🙏 Aapne 5 x 50 ml combo dekha tha. Bade size ke options ki exact price main abhi confirm karke batata hoon. Bata dijiye 😊"), wsimp_lane_clean('Sir stock check karke batata hu. 5 x 50 ml = ₹2,750 hai.'), wsimp_lane_clean('Sir 5 x 50 ml = ₹2,750 hai 😊 Done kar du?')], ["Namaste ji 🙏 Aapne 5 x 50 ml combo dekha tha. Bata dijiye", '5 x 50 ml = ₹2,750 hai.', 'Sir 5 x 50 ml = ₹2,750 hai 😊 Done kar du?']);
$eq('lane price pairs: each combo price with its total ml; a per-bottle price, the COD fee or an advance carry no size', [wsimp_lane_price_pairs("*4 × 50 ml = ₹2,199* (offer price) 🎁 (ek bottle ₹550)"), wsimp_lane_price_pairs('5 x 50 ml (250 ml) sirf Rs 2,750 hai'), wsimp_lane_price_pairs('50 ml ₹1,050 hai sir'), wsimp_lane_price_pairs('Yes sir, COD available hai — 35% advance, COD par ₹100 courier charge. 50 ml, 100 ml aur 20 ml combo milte hain'), wsimp_lane_price_pairs("10 × 20ml — 200ml — ₹2,349/-")], [[[200, 2199.0]], [[250, 2750.0], [250, 2750.0]], [[50, 1050.0]], [], [[200, 2349.0], [200, 2349.0]]]);
$eq('lane clean: one emoji a message (owner 30 Nov 12:10); "price confirm karke bata dunga" goes too', [wsimp_lane_clean('Sir 😊 ye best hai ✨🔥 aur 🎁 bhi 👍'), wsimp_lane_clean('Sir 20 ml 5 x 20 ml combo me milta hai. Total price main confirm karke bata dunga. Kitni bottles chahiye?')], ['Sir 😊 ye best hai aur bhi', 'Sir 20 ml 5 x 20 ml combo me milta hai. Kitni bottles chahiye?']);
$__pk2 = "Sir aapke liye ye 3 best rahenge 👇\n1. Oud De Maracujá – 8-10 hrs\n2. Dr Savage Edge – 5-8 hrs\n3. Tmfd Oud & Woods – 8-10 hrs\n\n*3 × 50 ml = ₹2,249* (offer price)\n\nDone kar du sir? Checkout link bana deta hun";
$__ai = "Ravi sir 👍 5 x 50 ml (250 ml) Rs 2,750 mein ho jayega. Aapke liye ye 5 best rahenge: Oud De Maracujá, Dr Savage Edge, Tmfd Oud & Woods, Pako 1 Millionaire, Amou Pure Purpose 😊\n\nDone kar du sir? Order bana deta hun";
$__fd = function ($t, $n) { $o = []; foreach (['Oud De Maracujá', 'Dr Savage Edge', 'Tmfd Oud & Woods', 'Pako 1 Millionaire', 'Amou Pure Purpose'] as $x) if (strpos($t, $x) !== false) $o[] = $x; return $o; };
$__c2 = function ($ours, $his) { return [['dir' => 'in', 'who' => 'customer', 'mtype' => 'text', 'body' => 'price?'], ['dir' => 'out', 'who' => 'bot', 'mtype' => 'text', 'body' => $ours], ['dir' => 'in', 'who' => 'customer', 'mtype' => 'text', 'body' => $his]]; };
$eq('lane pick → cart: our new pick (no ⏳), the AI\'s own pick with 5 catalogue names, his address as his yes; a list without a closing question is no pick', [wsimp_lane_pick_cart($__c2($__pk2, 'ok'), 'ok'), wsimp_lane_pick_cart($__c2($__ai, 'haan done'), 'haan done', $__fd), wsimp_lane_pick_cart($__c2($__ai, 'Ramesh, 12 Shanti Nagar, Surat 395006'), 'Ramesh, 12 Shanti Nagar, Surat 395006', $__fd), wsimp_lane_pick_cart($__c2("5 x 50 ml Rs 2,750 hai. Oud De Maracujá, Dr Savage Edge best hain.", 'ok'), 'ok', $__fd)], ["Okk done sir 👍\nCART: Oud De Maracujá 50ml x1; Dr Savage Edge 50ml x1; Tmfd Oud & Woods 50ml x1 = 2249", "Okk done sir 👍\nCART: Oud De Maracujá 50ml x1; Dr Savage Edge 50ml x1; Tmfd Oud & Woods 50ml x1; Pako 1 Millionaire 50ml x1; Amou Pure Purpose 50ml x1 = 2750", "Okk done sir 👍\nCART: Oud De Maracujá 50ml x1; Dr Savage Edge 50ml x1; Tmfd Oud & Woods 50ml x1; Pako 1 Millionaire 50ml x1; Amou Pure Purpose 50ml x1 = 2750", '']);
// the daily quota changes once a day: wsimp_lane_grow marks the day in real code, not inside a comment (a comment once swallowed the call and the quota fell by 5 on every pass)
$__rf = new ReflectionFunction('wsimp_lane_grow'); $__src = implode('', array_slice(file($__rf->getFileName()), $__rf->getStartLine() - 1, $__rf->getEndLine() - $__rf->getStartLine() + 1)); $__code = '';
foreach (token_get_all('<?php ' . $__src) as $__tk) { if (is_array($__tk) && in_array($__tk[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true)) continue; $__code .= is_array($__tk) ? $__tk[1] : $__tk; }
$eq('lane quota: the once-a-day mark is real code (not inside a comment); growing never lowers the quota; no decision on a near-empty team day', [strpos($__code, 'setting_set($pdo,\'wsimp_lane_grow_day\',date(\'Y-m-d\'));') !== false, strpos($__code, '$new=max($old,min(60,$old+5));') !== false, strpos($__code, '(int)$tm[\'q\']<30)return;setting_set($pdo,\'wsimp_lane_grow_day\'') !== false], [true, true, true]);
// the owner's stop (2 Dec): the sweep switches the pilot and the lane off once and gives every held chat back (marker wsimp_stop_1202)
$__rs = new ReflectionFunction('wsimp_sweep'); $__ss = implode('', array_slice(file($__rs->getFileName()), $__rs->getStartLine() - 1, $__rs->getEndLine() - $__rs->getStartLine() + 1)); $__sc = '';
foreach (token_get_all('<?php ' . $__ss) as $__tk) { if (is_array($__tk) && in_array($__tk[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true)) continue; $__sc .= is_array($__tk) ? $__tk[1] : $__tk; }
$eq('owner\'s stop: once, pilot off, lane off, held chats given back', [strpos($__sc, 'setting_set($pdo,\'wsimp_stop_1202\',\'1\');') !== false, strpos($__sc, 'setting_set($pdo,\'wsimp_on\',\'0\');') !== false, strpos($__sc, 'setting_set($pdo,\'wsimp_lane_on\',\'0\');') !== false, strpos($__sc, 'setting_set($pdo,\'wsimp_release_before\',(string)$now);') !== false], [true, true, true, true]);
echo $bad ? "wsimp: $bad FAILED\n" : "wsimp: ok\n"; exit($bad ? 1 : 0);
