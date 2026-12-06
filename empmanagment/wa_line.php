<?php
/**
 * wa_line.php — 🧵 LINEUP: the 30-day follow-up by TOPIC (12 steps on day 1,2,3,4,6,8,10,15,18,22,26,30) (replaces the one-ladder 7-Day Drip).
 *   · A customer who writes to us is read once (his words): TOPIC = pending (address / payment), price, trust (original? COD? reviews), size (ml), reorder (bought before), general.
 *   · Each topic has its own 7 steps (4 topic messages + 3 shared). Every message is a UTILITY template with ONE quick-reply button and NO offer words:
 *     the offer / reviews / video go FREE as the answer to the button (Button replies cards ln_*) inside the customer's 24 hours.
 *   · The whole lineup of a customer is written down at enrolment (wa_line_plan: 7 rows, each with its own due time = his first message + N × 24 h, inside the 10:00-20:00 IST window),
 *     so the owner can SEE it (wa.line_get) and the engine only sends what is due. Order / opt-out / complaint = out. A reply stops the ladder; after 24 quiet hours he is read again:
 *     a NEW topic = a new ladder (messages already sent are never repeated; at most 2 changes, never beyond 14 days).
 *   · Starting it (wa.line_start) switches the old 7-Day Drip off, makes the templates and sends them to Meta (the existing auto-submit keeps retrying), installs the button cards, and enrols everybody since yesterday 10:00 IST.
 *   It is ALWAYS ON (owner, 21 Nov): the first engine round after the upload starts it by itself, the engine sends inside 10:00-20:00 IST once Meta approved ALL the messages; the screen's Send button is the manual second way (works at any hour, batches of 60). PHP 7.4 safe.
 *   Settings: wl_cfg (mode, cap, from, to, since, offer) · wl_tpls (key => template id). Tables: wa_line_cust, wa_line_plan, wa_line_log.
 */
if (!isset($pdo) || !function_exists('json_response')) { return; }

if (!function_exists('wl_cfg')) {

// ---- pure:begin  (no database here: tests/line_test.php runs this block alone)
function wl_topics(): array
{
    $x = []; foreach (wl_topics_extra_get() as $t) if (!empty($t['key'])) $x[(string)$t['key']] = (string)($t['label'] ?? $t['key']) . ' (new)';
    return $x + ['pending' => 'Address / payment pending', 'price' => 'Price / discount', 'trust' => 'Trust (original, COD, reviews)', 'size' => 'Size / ml', 'reorder' => 'Bought before', 'general' => 'No clear topic', 'campaign' => 'Got a campaign, did not write'];
}
/** Words that say what the customer is worried about, strongest first. Latin (English / Hinglish) and Gujarati / Hindi script. */
function wl_words(): array
{
    $w = [
        'pending' => ['address', 'pincode', 'pin code', 'payment', 'paid', 'upi', 'qr', 'order karna', 'order karo', 'order kar', 'એડ્રેસ', 'પેમેન્ટ', 'ઓર્ડર', 'पता', 'पेमेंट', 'ऑर्डर'],
        'price' => ['price', 'rate', 'kimat', 'kitna', 'kitne', 'kitni', 'kya rate', 'discount', 'costly', 'expensive', 'mehnga', 'mahenga', 'mahnga', 'sasta', 'cheap', 'budget', 'offer', 'ભાવ', 'કિંમત', 'કેટલા', 'સસ્તું', 'મોંઘું', 'कीमत', 'कितना', 'कितने', 'सस्ता', 'महंगा'],
        'trust' => ['original', 'asli', 'real', 'fake', 'genuine', 'review', 'cod', 'cash on delivery', 'trust', 'bharosa', 'vishwas', 'proof', 'guarantee', 'nakli', 'duplicate', 'batch', 'અસલી', 'ઓરિજિનલ', 'નકલી', 'વિશ્વાસ', 'असली', 'ओरिजिनल', 'नकली', 'भरोसा'],
        'size' => ['ml', 'size', 'quantity', 'sample', 'tester', 'bottle', 'ટેસ્ટર', 'સાઇઝ', 'साइज'],
    ];
    $late = []; foreach (wl_topics_extra_get() as $t) { if (empty($t['ready']) || empty($t['key']) || empty($t['words'])) continue; $ws = array_map('strval', (array)$t['words']);
        if (!empty($t['before']) && isset($w[(string)$t['before']])) { $o = []; foreach ($w as $k => $v) { if ($k === (string)$t['before']) $o[(string)$t['key']] = $ws; $o[$k] = $v; } $w = $o; } else $late[(string)$t['key']] = $ws; }   // a theme that beats an older topic ('before'), else new topics come last: only customers with no older topic
    return $w + $late;
}
/** Topic from what the customer wrote. $texts = his messages since he came in; $bought = he has ordered before. */
/** The topic of ONE message ('' = no clear topic). Latin words match as whole words, Gujarati / Hindi script as parts. */
function wl_topic_of(string $text): string
{
    $all = mb_strtolower(trim($text)); if ($all === '') return '';
    $norm = preg_replace('/(?<=\d)(?=\p{L})|(?<=\p{L})(?=\d)/u', ' ', $all); $norm = ' ' . trim((string)preg_replace('/[^\p{L}\p{N}\p{M}]+/u', ' ', (string)$norm)) . ' ';   // "50ml" -> "50 ml"; marks stay (Gujarati / Hindi)
    foreach (wl_words() as $topic => $ws) foreach ($ws as $w) {
        $w = mb_strtolower($w); if (preg_match('/^[a-z ]+$/', $w)) { if (strpos($norm, ' ' . $w . ' ') !== false) return $topic; }   // no "real" inside "really", no "book" inside "facebook"
        elseif (strpos($norm, $w) !== false) return $topic;
    }
    return '';
}
/** The topic of a whole conversation: his messages oldest first. The NEWEST message with a clear topic decides (owner 21 Nov: if his reply changes, the category changes with it); none = bought before -> reorder, else general. */
function wl_classify(array $texts, bool $bought): string
{
    for ($i = count($texts) - 1; $i >= 0; $i--) { $t = wl_topic_of((string)$texts[$i]); if ($t !== '') return $t; }
    return $bought ? 'reorder' : 'general';
}
/** The IST wall clock of a time stamp: [Y-m-d, hour]. */
function wl_ist(int $ts): array { $d = new DateTime('@' . $ts); $d->setTimezone(new DateTimeZone('Asia/Kolkata')); return [$d->format('Y-m-d'), (int)$d->format('G')]; }
function wl_ist_at(string $ymd, int $hour): int { $d = new DateTime($ymd . ' ' . sprintf('%02d', $hour) . ':00:00', new DateTimeZone('Asia/Kolkata')); return $d->getTimestamp(); }
/** When Day N is due: his first message + N × 24 h (his own minute), moved into the sending window (default 10:00-20:00 IST): before it = that morning, after it = next morning. */
function wl_due_ts(int $anchor, int $day, int $from = 10, int $to = 20): int
{
    $t = $anchor + $day * 86400; [$ymd, $h] = wl_ist($t);
    if ($h < $from) return wl_ist_at($ymd, $from);
    if ($h >= $to) return wl_ist_at(date('Y-m-d', strtotime($ymd . ' +1 day')), $from);
    return $t;
}
/** 10:00 IST of the day before today (IST) — the start of "yesterday". */
function wl_yesterday_start(int $now): int { [$ymd] = wl_ist($now); return wl_ist_at(date('Y-m-d', strtotime($ymd . ' -1 day')), 10); }

/** THE MESSAGES. key => [topic, day-in-ladder, body, button, free answer]. Utility only: no offer / discount / sale / free / special in a template (Meta re-labels those to marketing). The offer goes in the FREE answer to the button. */
function wl_pack(): array
{
    $P = [];
    $add = function ($key, $topic, $step, $body, $btn, $free) use (&$P) { if (strpos($body, '{{1}}') === 0) $body = 'Hi ' . $body;   // Meta refuses a message that starts with a blank
        $P[$key] = ['topic' => $topic, 'step' => $step, 'body' => $body, 'button' => $btn, 'free' => $free]; };
    $T = [
        'trust' => [
            ["Namaste {{1}} ji 🙏 Aapne perfume ke original hone ke baare mein poocha tha. Hamare saare perfume original hain aur COD bhi available hai. Parcel khol kar check karke hi payment kar sakte hain.", 'Proof dekhna hai', "Bilkul 🙏 Hamare saare perfume 100% original hain. Parcel aane par khol kar check karein, phir payment karein (COD available hai). Chahen to hamare customers ke real reviews aur photos bhej dete hain — bas 'Reviews' likh dein."],
            ["{{1}} ji, aapke sawal se jude hamare customers ke reviews taiyaar hain. Dekhna chahenge?", 'Reviews dekhna hai', "Ye hain hamare customers ke real reviews aur photos 👇 Aapko kaunsa perfume dekhna hai, bata dein to uski details bhi bhej dete hain."],
            ["{{1}} ji, parcel kaise pack hota hai aur aap tak kaise pahunchta hai, iska ek chhota video taiyaar hai.", 'Packing video dekhna hai', "Ye hai packing aur dispatch ka video 🎥 Parcel sealed aata hai aur aap delivery par khol kar check kar sakte hain. Koi sawal ho to yahin likh dein."],
            ["{{1}} ji, pehli baar le rahe hain to 20 ml se shuru kar sakte hain. Pasand aaye to bada size baad mein. 20 ml ke options bhejun?", '20 ml ke options', "20 ml ek achha shuruaati option hai 🙂 Aapko kaunsa perfume pasand hai bata dein, hum 20 ml ki kimat aur options bhej dete hain."],
        ],
        'price' => [
            ["Namaste {{1}} ji 🙏 Aapne perfume ke rate ke baare mein poocha tha. Hamare paas har budget ke options hain. Budget bata dein to sahi perfume suggest kar dete hain.", 'Budget batana hai', "Zaroor 🙏 Aapka budget kitna hai? Bata dein, hum us mein best perfume aur size suggest karte hain."],
            ["{{1}} ji, 20 ml aur 50 ml dono ka rate aur farak bhejun? Aapke budget ke hisaab se best option dikhate hain.", 'Rate list bhejiye', "Ye lijiye 20 ml aur 50 ml ka rate aur farak 👇 Aapko kaunsa perfume dekhna hai, bata dein."],
            ["{{1}} ji, ek perfume kitne din chalta hai aur roz ka kharch kitna aata hai, ye samjhaun?", 'Kharch samjhaiye', "Ek 50 ml perfume roz ke 2-3 spray par kaafi din chalta hai, isliye roz ka kharch bahut kam aata hai 🙂 Aapko kaunsa perfume chahiye, bata dein to hisaab bhej dete hain."],
            ["{{1}} ji, aapke liye koi chhota pack ya combo ka option dekhna hai?", 'Combo dekhna hai', "Combo ke options ye rahe 👇 Aapko kaunse perfume pasand hain, bata dein to sahi combo suggest karte hain."],
        ],
        'pending' => [
            ["Namaste {{1}} ji 🙏 Aapka order abhi tak confirm nahi hua hai. Address ya payment mein koi madad chahiye?", 'Order confirm karna hai', "Theek hai 🙏 Apna poora naam, address aur pincode bhej dein, hum order confirm karte hain. COD ya online payment, jo aapko theek lage."],
            ["{{1}} ji, aapka perfume abhi bhi aapke naam se taiyaar hai. Address bhej dein ya COD select karein?", 'COD se bhejiye', "Ji, COD se bhej dete hain 🙏 Bas apna naam, address aur pincode likh dein."],
            ["{{1}} ji, aaj order confirm hone par dispatch jaldi ho jata hai. Kisi cheez mein madad chahiye?", 'Dispatch ke baare mein', "Order confirm hote hi dispatch ki process shuru ho jati hai 📦 Naam, address aur pincode bhej dein, hum aaj hi aage badhate hain."],
            ["{{1}} ji, order mein koi dikkat aa rahi ho to bata dijiye, hum seedha solve kar denge.", 'Baat karni hai', "Zaroor 🙏 Aap yahin apni dikkat likh dein, hamari team turant madad karegi."],
        ],
        'size' => [
            ["Namaste {{1}} ji 🙏 Aapne size / ML ke baare mein poocha tha. 20 ml, 50 ml aur 100 ml ka farak aur rate bhejun?", 'Size ka farak batao', "Ye raha 20 ml, 50 ml aur 100 ml ka farak aur rate 👇 Aapko kaunsa perfume dekhna hai, bata dein."],
            ["{{1}} ji, perfume kitne ghante tikta hai aur kaunsa size aapke liye theek rahega, batayein?", 'Mere liye kaunsa size', "Rozmarra ke liye 50 ml sabse zyada pasand kiya jata hai, aur try karne ke liye 20 ml 🙂 Aap kaunsa perfume dekh rahe hain bata dein."],
            ["{{1}} ji, gift ke liye ya apne liye? Us hisaab se size suggest kar denge.", 'Gift ke liye dekhna hai', "Gift ke liye hamare paas achhe options hain 🎁 Kisko dena hai (men / women) aur budget bata dein, hum suggest karte hain."],
            ["{{1}} ji, pehle chhota size try karna chahenge?", 'Chhota size dikhao', "Chhote size ye rahe 👇 Aapko kaunsa perfume pasand hai bata dein, hum 20 ml ki details bhej dete hain."],
        ],
        'reorder' => [
            ["Namaste {{1}} ji 🙏 Aapne pehle hamse perfume liya tha. Kaisa laga? Naya kuch try karna ho to bataiye.", 'Naya perfume dekhna hai', "Dhanyavaad 🙏 Aapko pichhla perfume kaisa laga? Kaisi khushboo pasand hai bata dein, hum naya perfume suggest karte hain."],
            ["{{1}} ji, aapke pehle wale perfume jaisa hi naya option dekhna chahenge?", 'Milta julta dikhao', "Aapke pichhle perfume se milte julte options ye rahe 👇 Bata dein kaunsa dekhna hai."],
            ["{{1}} ji, repeat order par aapke liye alag se dekh lete hain. Dekhna hai?", 'Repeat order ki details', "Repeat customers ke liye hum alag se dekhte hain 🙏 Aapko kaunsa perfume chahiye bata dein."],
            ["{{1}} ji, aapka pichhla perfume khatam hone wala ho to wahi dobara bhej dein?", 'Wahi dobara bhejiye', "Ji, wahi perfume dobara bhej dete hain 🙏 Bas size aur address confirm kar dein."],
        ],
        'general' => [
            ["Namaste {{1}} ji 🙏 Aapne hamse sampark kiya tha. Kaunsa perfume dekh rahe the? Bata dein to turant details bhej dete hain.", 'Perfume batana hai', "Zaroor 🙏 Perfume ka naam ya photo bhej dein, hum details aur size bata dete hain."],
            ["{{1}} ji, men's, women's ya unisex — aapko kaunsi type pasand hai?", 'Type batani hai', "Theek hai 🙂 Bata dein kis type ki khushboo pasand hai (fresh, sweet, woody...), hum 2-3 options bhejte hain."],
            ["{{1}} ji, hamare sabse zyada pasand kiye jaane wale perfumes ki list bhejun?", 'Best sellers dikhao', "Ye hain hamare best sellers 👇 Koi pasand aaye to bata dein, details bhej dete hain."],
            ["{{1}} ji, aapki pasand ke hisaab se 2-3 perfume suggest kar sakte hain. Madad chahiye?", 'Suggest kijiye', "Zaroor 🙏 Aap kisi aur perfume ka naam bata dein jo pasand ho, hum usi jaise 2-3 options bhejte hain."],
        ],
    ];
    foreach ($T as $topic => $rows) foreach ($rows as $i => $r) $add('ln_' . $topic . '_' . ($i + 1), $topic, $i + 1, $r[0], $r[1], $r[2]);
    // second wording of step 1 (everybody passes step 1, so it learns fastest): the engine sends the wording that gets more taps / orders (wl_choose)
    $V = ['trust' => ["Namaste {{1}} ji 🙏 Perfume asli hai ya nahi, ye sabse zaroori sawal hai. Aap parcel khol kar check karke hi payment kar sakte hain (COD). Proof ya reviews dekhna chahenge?", 'Reviews aur proof dekhein'],
        'price' => ["Namaste {{1}} ji 🙏 Rate poochne ke liye shukriya. Perfume aur size ke hisaab se rate alag hota hai. Kaunsa perfume dekh rahe the, bata dein?", 'Perfume ka naam batao'],
        'pending' => ["Namaste {{1}} ji 🙏 Aapka order bas ek step door hai: address aur pincode. Bhej dein to hum confirm kar dete hain.", 'Address bhejna hai'],
        'size' => ["Namaste {{1}} ji 🙏 Size chunna aasan hai: 20 ml try karne ke liye, 50 ml roz ke liye, 100 ml lambe time ke liye. Aapke liye kaunsa theek rahega?", 'Kaunsa size theek hai'],
        'reorder' => ["Namaste {{1}} ji 🙏 Pichhli baar aapne hamse perfume liya tha, shukriya. Is baar kaunsi khushboo try karni hai?", 'Nayi khushboo batayein'],
        'general' => ["Namaste {{1}} ji 🙏 Hamse sampark karne ke liye shukriya. Aap kaunsi khushboo dhoondh rahe hain, bata dein to hum sahi perfume dikhate hain.", 'Khushboo batani hai']];
    foreach ($V as $topic => $r) { $k = 'ln_' . $topic . '_1b'; $add($k, $topic, 1, $r[0], $r[1], $P['ln_' . $topic . '_1']['free']); $P[$k]['of'] = 'ln_' . $topic . '_1'; }
    // 📷 PHOTO WORDINGS (owner 22 Nov: "photo templates can go in utility too, put them in the 30-day plan"): the first message of the busiest topics with a product photo in the header (media library 39 = perfume bottles). Made as UTILITY (informational wording, no price / offer words); used ONLY when Meta kept them UTILITY and approved them everywhere (wln_wide_ok), at first for a small test share, and for more when they beat the plain wordings (wl_pick).
    $PHV = ['general' => ["Namaste {{1}} ji 🙏 Aapne hamse sampark kiya tha. Ye hamare kuch perfumes ki photo hai. Kaunsa pasand aaya, bata dein to uski details bhej dete hain.", 'Details chahiye'],
        'price' => ["Namaste {{1}} ji 🙏 Aapne rate ke baare mein poocha tha. Ye hamare perfumes ki photo hai, kaunsa dekh rahe hain bata dein to uski kimat bata dete hain.", 'Kimat batao'],
        'size' => ["Namaste {{1}} ji 🙏 Aapne size ke baare mein poocha tha. Ye hamari bottles ki photo hai, 20 ml, 50 ml ya 100 ml mein se kaunsa dekhna hai?", 'Bottle size batao'],
        'reorder' => ["Namaste {{1}} ji 🙏 Pichhli baar aapne hamse perfume liya tha, shukriya. Ye hamare perfumes ki photo hai, is baar kaunsi khushboo dekhni hai?", 'Nayi khushboo dekhni hai']];
    foreach ($PHV as $topic => $r) { $k = 'ln_' . $topic . '_1p'; if (!isset($P['ln_' . $topic . '_1'])) continue; $add($k, $topic, 1, $r[0], $r[1], $P['ln_' . $topic . '_1']['free']); $P[$k]['of'] = 'ln_' . $topic . '_1'; $P[$k]['photo'] = 39; }
    // 🛟 UTILITY RESCUE POOL (owner 22 Nov: "13,790 did not reach: send them as utility, make utility alternatives"): eight generic wordings that refer to the customer's own request (so Meta keeps them UTILITY). They are only used as the twin of a message that failed for a marketing-only reason (wln_twins / wln_rescue / wa_aft_rescue), never in the ladder.
    $RSC = [["Namaste {{1}} ji 🙏 Aapne perfume ke baare mein jaankari maangi thi. Aapki request abhi hamare paas hai, kaunsa perfume dekhna hai bata dein.", 'Request jaari rakhein'],
        ["{{1}} ji, aapki perfume ki request ke baare mein hamari team ne details taiyaar ki hain. Dekhna chahenge?", 'Details dekhni hain'],
        ["Namaste {{1}} ji 🙏 Aapne hamare perfumes ke baare mein poocha tha. Aapke sawal ka jawab dene ke liye perfume ka naam ya size bata dein.", 'Naam bata raha hoon'],
        ["{{1}} ji, aapki perfume enquiry par details bhejne ke liye bas ek reply chahiye. Kaunsa perfume pasand hai?", 'Reply kar raha hoon'],
        ["Namaste {{1}} ji 🙏 Aapki pichhli request par hum aapko size aur details bata sakte hain. Kaunsa size dekhna hai?", 'Size ki details'],
        ["{{1}} ji, aapne jo perfume dekha tha uski jaankari bhejni baaki hai. Naam ya photo bhej dein to hum bhej dete hain.", 'Photo bhejta hoon'],
        ["Namaste {{1}} ji 🙏 Aapki enquiry ke hisaab se hum aapko perfume suggest kar sakte hain. Kaisi khushboo pasand hai?", 'Khushboo batata hoon'],
        ["{{1}} ji, aapki perfume ki request abhi open hai. Jaankari ya order ke liye yahin reply kar dijiye.", 'Order dena hai']];
    foreach ($RSC as $__i => $r) { $k = 'ln_rescue_' . ($__i + 1); $add($k, 'all', 5, $r[0], $r[1], "Zaroor 🙏 Aap perfume ka naam ya size bata dein, hum turant details bhej dete hain."); $P[$k]['rescue'] = 1; }
    // 🔥 owner 4 Dec 2026 ("when a campaign's marketing message fails, the UTILITY message that goes instead must have: his NAME, the season, stock clearance, emojis, excitement, a price down, and GOOD buttons - 'I want to order', 'Share me perfume list', 'Give me exclusive discount', '20 / 50 / 100 ml offer'; never 'Theek / Achha hai'"):
    // ten utility wordings, each on its own topic, the customer's name ({{1}}) in every one, three of those buttons each. They speak of his own enquiry (so Meta may keep them UTILITY); only the ones Meta keeps UTILITY are used (wln_twins), and they come FIRST in a rescue (wln_twins_order).
    // A tap on any of the buttons (or any answer) gets the campaign's marketing message at once (the offer run, wof_tap -> wr7_util_reply_body); 'Share me perfume list' gets the perfume list right after it. No button card of their own (free = ''): the offer run answers.
    $BO = 'I want to order'; $BL = 'Share me perfume list'; $BX = 'Share exclusive offer'; $BD = 'Give exclusive discount'; $B20 = '20 ml offer'; $B50 = '50 ml offer'; $B100 = '100 ml offer';
    $HOT = [['season', "Namaste {{1}} ji 🙏❄️ Aapne hamse perfume ke baare mein poocha tha — uska update: sardi ka season aa gaya he aur winter ki garam khushbuyein (oud, amber, musk) ab ready hain 🔥\n\nIs season aapke liye rate bhi kam kar diya he 📉 Neeche se chuniye 👇", [$BL, $B50, $BO]],
        ['stock clearance', "{{1}} ji, aapki perfume enquiry ka update 📦🔥\n\nHamara STOCK CLEARANCE offer chal raha he — kuch best-seller perfumes ka thoda hi stock bacha he aur unka price neeche kar diya he 📉\n\nStock jaane se pehle apna perfume chun lijiye 👇", [$BD, $BL, $BO]],
        ['price down', "Namaste {{1}} ji 🙏 Aapne perfume ka rate poocha tha — naya rate aa gaya he 📉🎉\n\n20 ml, 50 ml aur 100 ml — teeno size ke price kam ho gaye hain. Apna size chuniye, naya rate turant bhej dete hain 👇", [$B20, $B50, $B100]],
        ['excitement', "{{1}} ji 🤩 aapki perfume request ke liye badi khushkhabri he! 🎉\n\nAapke number par ek EXCLUSIVE offer unlock hua he — aisi deal roz nahi aati 🔥💥\n\nAbhi dekhiye, aapko kya mil raha he 👇", [$BX, $BO, $BL]],
        ['emoji', "Namaste {{1}} ji 🙏✨ Aapki perfume enquiry ka update 👇\n\n🌸 Nayi khushbuyein aa gayi\n📉 Rate kam ho gaye\n🎁 Exclusive offer ready\n🚚 Cash on delivery available\n\nAapko kya bhejein? 👇", [$BL, $BX, $BO]],
        ['wedding season', "{{1}} ji 💍✨ Shaadi aur party ka season chal raha he! Aapne perfume ke baare mein poocha tha — party ke liye hamari long-lasting khushbuyein ab kam rate par mil rahi hain 🎉📉\n\nKaunsa size chahiye? 👇", [$B20, $B50, $B100]],
        ['gift season', "Namaste {{1}} ji 🎁 Aapne hamse perfume ke baare mein poocha tha. Gift dene ka season he — gift ke liye hamare perfume combo ab special price par ready hain 💝🔥\n\nDekhna chahenge? 👇", [$BX, $BL, $BO]],
        ['new stock', "{{1}} ji 🆕 aapki perfume request ka update: NAYA STOCK aa gaya he 📦✨\n\nJo khushbuyein out of stock thi wo wapas aa gayi hain — aur pehle order karne walon ke liye rate kam rakha he 📉🎉\n\nList dekhiye 👇", [$BL, $BO, $BD]],
        ['last days price down', "Namaste {{1}} ji ⏰ Aapki perfume enquiry ke liye yaad dila rahe hain — saal ke aakhri dino ka PRICE DOWN offer chal raha he 📉🔥\n\nYe rate sirf kuch hi din ke liye he. Abhi dekh lijiye 👇", [$BX, $B50, $BO]],
        ['size savings', "{{1}} ji 😊 aapne perfume ka size poocha tha — aaj 20 ml, 50 ml aur 100 ml teeno par combo offer he 🎉\n\nJitna bada size, utni zyada bachat 💰📉 Kaunsa size dekhna he? 👇", [$B20, $B50, $B100]]];
    foreach ($HOT as $__i => $r) { $k = 'ln_hot_' . ($__i + 1); $add($k, 'all', 5, $r[1], $r[2][0], ''); $P[$k]['buttons'] = $r[2]; $P[$k]['rescue'] = 1; $P[$k]['hot'] = $r[0]; }
    // the same last three steps for every topic
    $add('ln_all_5', 'all', 5, "{{1}} ji, aapke sawal ka jawab aapko mil gaya? Aur jaankari chahiye to yahin likh dijiye.", 'Aur jaankari chahiye', "Zaroor 🙏 Aap yahin likh dein ki aur kya jaanna hai, hum turant batate hain.");
    $add('ln_all_6', 'all', 6, "{{1}} ji, aapki request ke baare mein final details taiyaar hain. Dekhna chahenge?", 'Final details dekhein', "__OFFER__");
    $add('ln_all_7', 'all', 7, "{{1}} ji, aapki request ka ye aakhri reminder hai. Order karna chahte hain to hum abhi madad kar sakte hain.", 'Order karna chahta hoon', "Ji 🙏 Perfume ka naam, size aur address bhej dein, hum order confirm karte hain.");
    // days 15-30 (own messages, utility) and the price / prepaid messages (marketing, 2 blanks: name + the price text worked out from the shop's price chart at send time; used only when Meta approved them, else the plain message of the same step goes)
    $add('ln_all_8', 'all', 8, "{{1}} ji, pehli baar le rahe hain to 20 ml se shuru karna theek rahega. Pasand aaye to bada size baad mein. Kaunsa perfume dekh rahe the?", 'Chhota size dekhna hai', "Zaroor 🙏 Aapko kaunsa perfume pasand hai bata dein, hum 20 ml ke options aur kimat bhej dete hain.");
    $add('ln_all_9', 'all', 9, "{{1}} ji, aapki request abhi bhi hamare paas hai. Perfume ya size mein kuch badalna ho to bata dijiye.", 'Perfume badalna hai', "Ji 🙏 Aapko kaunsa perfume ya size chahiye, yahin likh dein, hum turant dikhate hain.");
    $add('ln_all_10', 'all', 10, "{{1}} ji, order mein address ya payment ki koi dikkat ho to bata dijiye. COD bhi available hai aur hum seedha madad karenge.", 'Madad chahiye', "Zaroor 🙏 Apna naam, poora address aur pincode bhej dein, hum order confirm kar dete hain.");
    $add('ln_all_11', 'all', 11, "{{1}} ji, aapke liye perfume abhi bhi reserve hai. Order karna ho to bata dijiye, hum dispatch ki taiyari kar dete hain.", 'Order karna hai', "Ji 🙏 Perfume ka naam, size aur address bhej dein, hum order confirm karte hain.");
    $add('ln_all_12', 'all', 12, "{{1}} ji, ye hamara aakhri message hai. Jab bhi perfume chahiye ho, yahin likh dijiye, hum madad karenge. Shukriya 🙏", 'Perfume chahiye', "Ji 🙏 Aapko kaunsa perfume chahiye, bata dein, hum turant madad karte hain.");
    $mk = function ($key, $step, $body, $btn, $free) use ($add, &$P) { $add($key, 'all', $step, $body, $btn, $free); $P[$key]['cat'] = 'MARKETING'; $P[$key]['pref'] = true; $P[$key]['vars'] = ($key === 'ln_pp_6') ? 1 : 2; };
    $px_free = "Ji 🙏 Aapko kaunse perfume chahiye aur kitni bottle? Bata dein, hum isi bhav mein total confirm kar dete hain.";
    $mk('ln_px_5', 5, "Hi {{1}} ji 🙏 Aapke liye {{2}} mein ho sakta hai. Kaunse perfume lene hain, bata dein to hum book kar dete hain.", 'Book karna hai', $px_free);
    $mk('ln_px_7', 7, "{{1}} ji, abhi aapke liye ye rate hai: {{2}}. Perfume chun lein to hum aaj hi dispatch ki taiyari karte hain.", 'Perfume chunna hai', $px_free);
    $mk('ln_px_9', 9, "{{1}} ji, aapke liye khaas rate: {{2}}. Aapko kaunse perfume chahiye, bata dijiye.", 'Rate ok hai', $px_free);
    $mk('ln_px_11', 11, "{{1}} ji, aakhri mauka: {{2}}. Order karna ho to abhi bata dein, hum confirm kar dete hain.", 'Aaj hi order karein', $px_free);
    /* owner 2 Dec 2026: "make the Lineup aggressive and order centric: the salespeople's pattern, the price one point down every time - the Lineup should spend Rs 8-9 thousand, not 5": the price now goes on SIX more days (3, 4, 8, 15, 22, 30), so ten of the twelve steps carry the chart price one step lower than the one before (6.5 -> 6 -> 5.5 -> ... -> 2.8). Each is approved by Meta first; until then the plain message of the step goes as before. */
    $mk('ln_px_3', 3, "Hi {{1}} ji 😊\n\nAapke liye khaas rate ready hai 🎁\n\n{{2}}\n\nSirf selected perfumes aur limited stock ⏳\n\nKaunsa perfume chahiye ?", 'Mujhe ye chahiye', $px_free);
    $mk('ln_px_4', 4, "Hi {{1}} ji 🔥\n\nEk sawal 🤔 abhi tak order kyun nahi hua ?\n\n{{2}}\n\nKoi confusion ho to bata dijiye, hum sort kar dete hain 👍\n\nOrder bana dein ?", 'Order bana do', $px_free);
    $mk('ln_px_6', 6, "Hi {{1}} ji 😎\n\n*Is hafte ka sabse bada price drop !* 🔥\n\n{{2}}\n\nWinter + shaadi season ke liye perfect ❄️💍\n\nKaunsa size chahiye ?", 'Price drop dekho', $px_free);
    $mk('ln_px_8', 8, "Hi {{1}} ji 🎁\n\n🚨 *Stock clearance* chal raha he\n\n{{2}}\n\nSirf selected perfumes, limited stock ⏳\n\nGift ke liye chahiye ya apne liye ?", 'Clearance dekho', $px_free);
    $mk('ln_px_10', 10, "Hi {{1}} ji 🔥\n\nAapka rate abhi bhi ready he 🔒\n\n{{2}}\n\nAaj order karoge to ye rate pakka ✅\n\nOrder bana dein ? 👇", 'Rate ready he', $px_free);
    $mk('ln_px_12', 12, "Hi {{1}} ji 🙏\n\n*FINAL CALL* 🔥\n\n{{2}}\n\nIske baad ye rate nahi milega ❌\n\nBas *haan* likhiye, order hum bana denge ✅", 'Final call', $px_free);
    foreach (['ln_px_3', 'ln_px_4', 'ln_px_6', 'ln_px_8', 'ln_px_10', 'ln_px_12'] as $__ak) if (isset($P[$__ak])) $P[$__ak]['button2'] = 'Dusra size dikhao';
    // the second wording of every price step: the same price, a warmer reason to decide now (no made-up scarcity or deadlines) — the picker splits them, the report counts orders per wording, the stop-loss keeps the better one
    $mv = function ($key, $of, $step, $body, $btn, $btn2 = '') use (&$P, $px_free) { $P[$key] = ['topic' => 'all', 'step' => $step, 'body' => $body, 'button' => $btn, 'free' => $px_free, 'of' => $of, 'cat' => 'MARKETING', 'pref' => true, 'vars' => 2] + ($btn2 !== '' ? ['button2' => $btn2] : []); };
    $mv('ln_px_5b', 'ln_px_5', 5, "Hi {{1}} ji 🙏 Hamare popular perfumes aajkal bahut pasand kiye ja rahe hain. Aapke liye {{2}} mein ho sakta hai. Kaunsa chahiye, bata dein.", 'Popular dekhna hai');
    $mv('ln_px_7b', 'ln_px_7', 7, "Hi {{1}} ji, aapki pasand ke perfume ke liye ye rate hai: {{2}}. Aaj order karenge to hum dispatch ki taiyari shuru kar dete hain.", 'Abhi book karein');
    $mv('ln_px_9b', 'ln_px_9', 9, "Hi {{1}} ji, aapke liye ek aur rate: {{2}}. Pasand ka perfume chun lein, hum aapki madad karenge.", 'Perfume chun leta hoon');
    $mv('ln_px_11b', 'ln_px_11', 11, "Hi {{1}} ji, ye aapke liye hamara sabse achha rate hai: {{2}}. Order karna ho to abhi bata dein, hum confirm kar dete hain.", 'Mujhe yahi chahiye');
    /* owner 27 Nov 2026: a third wording of every price step in the shape that sells in the campaigns: the price AS A QUESTION ("... ka ? Haan ji !") and one easy question at the end. The picker splits the wordings and keeps the one that brings more orders. */
    $mv('ln_px_5c', 'ln_px_5', 5, "Hi {{1}} ji 😳 Aapke liye {{2}} ? Kya sach me ? Haan ji ! 🔥 Apni pasand ke perfumes chuniye. Kaunsi khushbu chahiye - men, women ya unisex ?", 'Mujhe chahiye');
    $mv('ln_px_7c', 'ln_px_7', 7, "Hi {{1}} ji 👋 Ek chhota sa sawal 🤔 Aapke liye {{2}} - chalega ? Aaj order karenge to dispatch ki taiyari abhi shuru. Order bana dein ?", 'Haan, order banao');
    /* ln_px_9c was taken out the same day: its button 'Batata hoon' sits inside the button of ln_rescue_7, so a tap could be answered with the wrong text */
    /* owner 28 Nov 2026: the offer of the NEXT DAY (step 1) goes only in the exciting order pattern - three more wordings of it (the price is the chart's, one column below what he was quoted; the occasion's name comes with the price text) */
    $mv('ln_px_5d', 'ln_px_5', 5, "Hi {{1}} ji 🎁 Aapke size ka best rate nikal aaya: {{2}} 😍 Itne me ? Haan ji, sirf aapke liye ! 🔥 Aaj order karenge to rate pakka. Kaunsi khushbu chahiye - men, women ya unisex ?", 'Haan, yahi rate do');
    $mv('ln_px_5e', 'ln_px_5', 5, "Hi {{1}} ji 👋 Ek sawal 🤔 {{2}} - is rate par aapka order bana dein ? 🔥 COD available hai, parcel khol kar check karke payment kijiye. Bas perfumes ke naam bata dijiye - kaunse chahiye ?", 'Mera combo banao');
    $mv('ln_px_5f', 'ln_px_5', 5, "Hi {{1}} ji 😍 Aapke liye rate ready hai: {{2}} ✅ Aaj book karenge to yahi rate lock 🔒 Strong khushbu chahiye ya soft ? Bata dijiye, combo hum bana dete hain.", 'Aaj hi mangwana hai');
    $mv('ln_px_9c', 'ln_px_9', 9, "Hi {{1}} ji 😍 Aapke liye khaas rate: {{2}} - pasand aaya ? 🔥 Aaj order karenge to dispatch ki taiyari abhi shuru. Gift ke liye chahiye ya apne liye ?", 'Haan, ye rate chalega');
    /* owner 28 Nov 2026 (morning): "SPACING too" - the same exciting price wordings with a blank line between the thoughts (the rest of the modules already have it). These go first: the free text of day 1 uses them at once, the paid steps as soon as Meta approves them. */
    $mv('ln_px_5g', 'ln_px_5', 5, "Hi {{1}} ji 😳\n\nAapke liye {{2}} ?\n\nKya sach me ? 👀 Haan ji ! 🔥\n\nApni pasand ke perfumes chuniye ✨\n\nKaunsi khushbu chahiye - men, women ya unisex ?", 'Rate pakka karo');
    $mv('ln_px_5h', 'ln_px_5', 5, "Hi {{1}} ji 👋\n\nEk sawal 🤔\n\n{{2}} - is rate par aapka order bana dein ? 🔥\n\nCOD available hai, parcel khol kar check karke payment kijiye ✅\n\nBas perfumes ke naam bata dijiye - kaunse chahiye ?", 'Combo bana do');
    $mv('ln_px_5i', 'ln_px_5', 5, "Hi {{1}} ji 🎁\n\nAapke size ka best rate nikal aaya 😍\n\n{{2}}\n\nItne me ? Haan ji, sirf aapke liye ! 🔥\n\nAaj order karenge to rate pakka ✅\n\nKaunsi khushbu chahiye - men, women ya unisex ?", 'Best rate do');
    $mv('ln_px_5j', 'ln_px_5', 5, "Hi {{1}} ji 😍\n\nAapke liye rate ready hai ✅\n\n{{2}}\n\nAaj book karenge to yahi rate lock 🔒\n\nStrong khushbu chahiye ya soft ? Bata dijiye, combo hum bana dete hain.", 'Aaj book karo');
    $mv('ln_px_7d', 'ln_px_7', 7, "Hi {{1}} ji 👋\n\nEk chhota sa sawal 🤔\n\nAapke liye {{2}} - chalega ? 🔥\n\nAaj order karenge to dispatch ki taiyari abhi shuru ✅\n\nOrder bana dein ?", 'Ji haan, bana do');
    $mv('ln_px_9d', 'ln_px_9', 9, "Hi {{1}} ji 😍\n\nAapke liye khaas rate 👇\n\n{{2}}\n\nPasand aaya ? 🔥 Aaj order karenge to dispatch ki taiyari abhi shuru.\n\nGift ke liye chahiye ya apne liye ?", 'Ye rate theek hai');
    $mv('ln_px_11d', 'ln_px_11', 11, "Hi {{1}} ji 🔥\n\nAakhri baar pooch rahe hain 🙏\n\n{{2}}\n\nYe rate aapke naam lock kar dein ? 🔒\n\nBas haan likhiye, order hum bana denge ✅", 'Rate lock kar do');
    $mv('ln_px_11c', 'ln_px_11', 11, "Hi {{1}} ji 🔥 Aakhri baar pooch rahe hain: {{2}} - ye rate aapke naam lock kar dein ? Bas haan likhiye, order hum bana denge ✅", 'Haan, lock karo');
    /* owner 2 Dec 2026: "add the way the salespeople send into the Lineup, a little more aggressive": the shapes that the salespeople's bulk messages sell with (the "kya hua, abhi tak confirm nahi hua ?" follow-up, the deadline, the "is baar ka sabse bada price drop", the stock clearance, the final call) as Lineup wordings - the price is still the chart's {{2}} (one step lower each time); spaced, emoji, one question, one button */
    $mv('ln_px_5k', 'ln_px_5', 5, "Hi {{1}} ji 😊\n\nKya hua, abhi tak order confirm nahi hua ? 🤔\n\nKoi confusion ho to bata dijiye, hum sort kar dete hain 👍\n\n{{2}}\n\nAaj hi confirm karoge to rate pakka 🔒\n\nKaunsa perfume confirm karna hai ?", 'Order confirm karo', 'Dusra size dikhao');
    $mv('ln_px_5l', 'ln_px_5', 5, "Hi {{1}} ji 🔥\n\n⏳ *Aaj ka offer, aaj hi tak !*\n\n{{2}}\n\nAaj raat ke baad ye rate nahi milega, koi extension nahi ❌\n\nAbhi order bana dein ? 👇", 'Haan, abhi banao', 'Dusra size dikhao');
    $mv('ln_px_5m', 'ln_px_5', 5, "Hi {{1}} ji 😎\n\n*Is baar ka sabse bada price drop !* 🔥\n\n{{2}}\n\nSame perfumes, special winter + shaadi season price ❄️💍\n\nKaunsa size chahiye - 20 ml, 50 ml ya 100 ml ?", 'Mujhe offer chahiye', 'Dusra size dikhao');
    $mv('ln_px_7e', 'ln_px_7', 7, "Hi {{1}} ji 👋\n\nBas ek chhota sa follow-up 🙏\n\n{{2}}\n\nAgar abhi tak perfume final nahi kiya, bata dijiye - best option hum suggest karte hain ✨\n\nOrder bana dein ?", 'Best option batao', 'Dusra size dikhao');
    $mv('ln_px_9e', 'ln_px_9', 9, "Hi {{1}} ji 🎁\n\n🚨 *Stock clearance* ka khaas rate\n\n{{2}}\n\nSirf selected perfumes, limited stock ⏳\n\nGift ke liye chahiye ya apne liye ?", 'Haan, ye rate do', 'Dusra size dikhao');
    $mv('ln_px_11e', 'ln_px_11', 11, "Hi {{1}} ji 🔥\n\n*FINAL CALL* 🙏\n\n{{2}}\n\nAaj order karoge to ye rate aapke naam lock 🔒 - uske baad nahi.\n\nBas *haan* likhiye, order hum bana denge ✅", 'Final rate lock karo', 'Dusra size dikhao');
    foreach (['ln_px_5k', 'ln_px_5l', 'ln_px_5m'] as $__pk0) { if (isset($P[$__pk0])) { $P[$__pk0 . 'p'] = $P[$__pk0]; $P[$__pk0 . 'p']['photo'] = 39; $P[$__pk0 . 'p']['of'] = $__pk0; $P[$__pk0 . 'p']['button'] = ['ln_px_5k' => 'Mera order banao', 'ln_px_5l' => 'Abhi book karo', 'ln_px_5m' => 'Offer dikhao'][$__pk0]; } }   // photo twins (owner 2 Dec: a photo where it fits): the same wording with the bottle photo in the header; used as a small test share until one beats the plain ones
    $mk('ln_pp_6', 6, "{{1}} ji, prepaid karne par cart par 2% extra chhoot milti hai. Perfume aur bottle count bata dein to total bata dete hain.", 'Total bataiye', "Zaroor 🙏 Aapko kaunse perfume aur kitni bottle chahiye, bata dein, hum prepaid ke saath total bhej dete hain.");
    foreach (wl_extra_get() as $e) { if (!empty($e['newtopic']) && !empty($e['key']) && !isset($P[$e['key']])) { $P[$e['key']] = ['topic' => (string)$e['topic'], 'step' => (int)$e['step'], 'body' => (string)$e['body'], 'button' => (string)$e['button'], 'free' => (string)$e['free'], 'auto' => 1, 'newtopic' => 1, 'cat' => 'MARKETING']; continue; } if (empty($e['key']) || isset($P[$e['key']]) || empty($e['of']) || !isset($P[$e['of']])) continue; $P[$e['key']] = ['topic' => (string)$e['topic'], 'step' => (int)$e['step'], 'body' => (string)$e['body'], 'button' => (string)$e['button'], 'free' => (string)$e['free'], 'of' => (string)$e['of'], 'auto' => 1]; }
    return $P;
}
/** The wordings of one message: the message itself and its alternatives (key => the keys that can be sent instead). */
function wl_variants(string $key): array { $o = [$key]; foreach (wl_pack() as $k => $m) if (($m['of'] ?? '') === $key) $o[] = $k; return $o; }
/** Which wording goes to this customer. $score = [key => [delivered, score]] (what the last 30 days showed), $ok = keys that Meta approved. Below 40 delivered per wording: an even split (he is placed by his number, so the same customer always gets the same). Then 80% the wording with the best score, 20% the others (keeps learning). */
function wl_pick(string $key, string $phone, array $score, array $ok): string
{
    $v = array_values(array_filter(wl_variants($key), fn($k) => in_array($k, $ok, true)));
    $__pk = wl_pack(); $__vp = array_values(array_filter($v, fn($k) => !empty($__pk[$k]['photo'])));   // photo wordings: a small test share (6 of 100) until one beats the best plain wording by 15% on 100+ delivered
    if ($__vp) { $__bo = 0.0; foreach ($v as $k) if (empty($__pk[$k]['photo'])) $__bo = max($__bo, (float)($score[$k][1] ?? 0)); $__hp = (int)(abs(crc32($phone . '|ph|' . $key)) % 100); $__win = array_values(array_filter($__vp, fn($k) => (int)($score[$k][0] ?? 0) >= 100 && (float)($score[$k][1] ?? 0) > 1.15 * $__bo));
        $v = array_values(array_diff($v, $__vp)); if ($__win) $v = array_values(array_merge($v, $__win)); elseif ($__hp < 6) return $__vp[$__hp % count($__vp)]; if (!$v) return $__vp[0]; }
    if (count($v) < 2) return $v ? $v[0] : $key;
    // STOP-LOSS (owner, 21 Nov): a wording that got NO order in 150+ delivered while the best wording of the same step got 3+ is not used any more; one that is clearly weaker (less than a third of the best's orders per delivered, 150+ delivered) gets only the small test share. Fewer than 2 wordings are never reduced.
    $best = null; foreach ($v as $k) if ($best === null || ($score[$k][1] ?? 0) > ($score[$best][1] ?? 0)) $best = $k;
    if ($best !== null && count($v) > 1 && ($score[$best][2] ?? 0) >= 3) { $keep = []; foreach ($v as $k) { $d0 = (int)($score[$k][0] ?? 0); $o0 = (int)($score[$k][2] ?? 0); if ($k !== $best && $d0 >= 150 && $o0 === 0) continue; $keep[] = $k; } if ($keep) $v = $keep; if (count($v) < 2) return $v[0]; }
    $h = (int)(abs(crc32($phone . '|' . $key)) % 100); $young = false; foreach ($v as $k) if (($score[$k][0] ?? 0) < 40) $young = true;
    if ($young) return $v[$h % count($v)];
    usort($v, fn($a, $b) => ($score[$b][1] ?? 0) <=> ($score[$a][1] ?? 0)); if ($h < 80) return $v[0];
    return $v[1 + ($h % (count($v) - 1))];
}
/** THE 30-DAY LADDER (owner, 21 Nov): twelve steps, on day 1, 2, 3, 4, 6, 8, 10, 15, 18, 22, 26, 30 after the end of his conversation. Step 1 = 24 h after it; every later step = the gap below after the message before it really went. */
function wl_days(?array $set = null): array { static $o = null; if ($set !== null) $o = $set; return $o ?? [1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 6, 6 => 8, 7 => 10, 8 => 15, 9 => 18, 10 => 22, 11 => 26, 12 => 30]; }
/** The day of every step can be changed in the setting wl_days (JSON list of 12 growing numbers, day 1 first, last day at most 60) — the learning report suggests changes; nothing is moved by itself without enough numbers. */
function wl_extra_load(PDO $pdo): void { $j = json_decode((string)setting_get($pdo, 'wl_extra', ''), true); wl_extra_get(is_array($j) ? $j : []); $t = json_decode((string)setting_get($pdo, 'wl_topics_extra', ''), true); wl_topics_extra_get(is_array($t) ? $t : []); }
function wl_days_load(PDO $pdo): void { $j = json_decode((string)setting_get($pdo, 'wl_days', ''), true); if (is_array($j) && count($j) === 12) { $d = []; $prev = 0; foreach (array_values($j) as $i => $v) { $v = (int)$v; if ($v <= $prev || $v > 60) { $d = []; break; } $d[$i + 1] = $v; $prev = $v; } if (count($d) === 12) wl_days($d); } }
function wl_steps(): int { return 12; }
/** The wordings the learning wrote by itself (setting wl_extra; loaded by wl_cfg): [{key, of, topic, step, body, button, free}] — they join wl_pack() as wordings of an existing message and are used by the picker once Meta approved them everywhere. */
function wl_extra_get(?array $set = null): array { static $o = []; if ($set !== null) $o = $set; return $o; }
/** NEW TOPICS found by the learning (setting wl_topics_extra): [{key, label, words[], ready}] — a topic takes part in the classification only when `ready` (its 4 messages are approved on 3+ accounts); until then its customers get the 'general' ladder. */
function wl_topics_extra_get(?array $set = null): array { static $t = []; if ($set !== null) $t = $set; return $t; }
/** Days between step N-1 and step N (step 1 = 1: 24 h after the conversation). */
function wl_gap(int $step): int { $d = wl_days(); return max(1, ($d[$step] ?? 30) - ($d[$step - 1] ?? 0)); }
/** Days from step $from (already sent / the first one planned) up to step $to. */
function wl_gap_sum(int $from, int $to): int { $n = 0; for ($i = $from + 1; $i <= $to; $i++) $n += wl_gap($i); return $n; }
/** The template key of step N (1..12) for a topic. */
function wl_key(string $topic, int $step): string { return $step >= 5 ? 'ln_all_' . $step : 'ln_' . $topic . '_' . $step; }
/** The PRICE / PREPAID message that goes instead of the plain one of this step when Meta approved it everywhere ('' = none): days 6, 10, 18, 26 carry a price, day 8 the 2% prepaid. */
function wln_pref_key(int $step): string { return [3 => 'ln_px_3', 4 => 'ln_px_4', 5 => 'ln_px_5', 6 => 'ln_px_6', 7 => 'ln_px_7', 8 => 'ln_px_8', 9 => 'ln_px_9', 10 => 'ln_px_10', 11 => 'ln_px_11', 12 => 'ln_px_12'][$step] ?? ''; }   // owner (25 Nov 2026): step 6 no longer sends 'ln_pp_6' (the 2% prepaid message) - that discount is gone, the plain message of the step goes instead
/** Words the templates must never contain (Meta would re-label them as marketing). */
function wl_banned(): array { return ['offer', 'discount', 'sale', 'free', 'special', 'khaas', 'chhoot', 'cashback', '%', '₹', 'off ']; }
// ---- pure:end

/** 🔒 Owner, 4 Dec 2026: "switch Module A, B, C, the Lineup, After-Order and Cold off, and keep the switch off so it cannot come on again" - while the setting wa_owner_off
 *  holds on = 1 (written by the workflow auto-off.yml, cleared only by its "undo") the automatic Lineup, After-Order, Cold, Module B and Module C stay OFF whatever their own switch says. */
if (!function_exists('wa_owner_locked')) { function wa_owner_locked(PDO $pdo): bool { static $v = null, $at = 0; if ($v === null || time() - $at > 30) { $at = time(); try { $j = json_decode((string)setting_get($pdo, 'wa_owner_off', ''), true); $v = is_array($j) && !empty($j['on']); } catch (Throwable $e) { $v = false; } } return $v; } }
function wl_cfg(PDO $pdo): array
{
    wl_days_load($pdo); wl_extra_load($pdo); $j = json_decode((string)setting_get($pdo, 'wl_cfg', ''), true); if (!is_array($j)) $j = [];
    $mode = (string)($j['mode'] ?? 'auto'); if (!in_array($mode, ['off', 'manual', 'auto'], true)) $mode = 'auto'; if ((function_exists('wa_owner_locked') && wa_owner_locked($pdo))) $mode = 'off';   // 🔒 the owner's lock   // owner 21 Nov: always on (no switch on the screen); 'off' stays only as an emergency value the API accepts
    // owner 21 Nov: no clock window of its own (the 10-20 one is gone; Module A / B's times do not apply): a step goes when its customer is ready; 'win' = 1 brings a from / to window back
    return ['shards' => max(1, min(8, (int)($j['shards'] ?? 8))), 'mode' => $mode, 'cap' => max(5, min(300, (int)($j['cap'] ?? 60))), 'from' => !empty($j['win']) ? max(0, min(23, (int)($j['from'] ?? 0))) : 0, 'to' => !empty($j['win']) ? max(1, min(24, (int)($j['to'] ?? 24))) : 24, 'win' => !empty($j['win']) ? 1 : 0, 'since' => (int)($j['since'] ?? 0),
        'offer' => (string)($j['offer'] ?? ''), 'started' => (string)($j['started'] ?? ''),
        'camp' => in_array((string)($j['camp'] ?? 'off'), ['off', 'read', 'delivered'], true) ? (string)($j['camp'] ?? 'off') : 'off', 'camp_cap' => max(0, min(20000, (int)($j['camp_cap'] ?? 2000)))];   // campaign recipients: who joins (read = opened the campaign message) and at most how many new ones a day
}
function wl_cfg_put(PDO $pdo, array $c): void { setting_set($pdo, 'wl_cfg', json_encode($c, JSON_UNESCAPED_UNICODE)); }
/** 🖐 THE SHORT LINEUP (owner, 3 Dec 2026: "only 2 modules - the 7-Day Round and a 5-day utility lineup; whoever answers stays 5 days in the lineup, everybody else is in the Round").
 *  Setting wl_max_days: 0 (default) = the long ladder as before; 5 = only the steps of the first 5 days exist. In the short lineup
 *   · a customer is planned only up to that day, the later steps of the customers already inside are cancelled and they LEAVE the lineup ('5 days over') a day after their last message,
 *   · he comes in again (a new Day 0) when he writes again after he left,
 *   · no paid marketing message goes: the first message is the FREE offer text while his 24 hours are open, every other step is a UTILITY message (wl_short_util 1; 0 = the step's own messages as before). */
function wl_max_days(PDO $pdo, ?int $set = null): int { static $v = null; if ($set !== null) $v = max(0, min(30, $set)); if ($v === null) { try { $v = max(0, min(30, (int)setting_get($pdo, 'wl_max_days', '0'))); } catch (Throwable $e) { $v = 0; } } return $v; }
/** The last step that exists: 12, or in the short lineup the last step whose day is inside wl_max_days (the days of the steps are the setting wl_days). */
function wl_last_step(PDO $pdo): int { $m = wl_max_days($pdo); if ($m <= 0) return wl_steps(); static $ld = false; if (!$ld) { $ld = true; if (function_exists('wl_days_load')) { try { wl_days_load($pdo); } catch (Throwable $e) { } } } $n = 0; foreach (wl_days() as $st => $d) if ((int)$d <= $m) $n = max($n, (int)$st); return max(1, $n); }
function wl_offer_text(PDO $pdo): string { $o = trim(wl_cfg($pdo)['offer']); return $o !== '' ? $o : "Aapke liye final details ye hain 🙏 Aapko kaunsa perfume chahiye, bata dein to hum is hafte ki sabse achhi kimat bata dete hain."; }
function wln_tables(PDO $pdo): bool
{
    static $ok = null; if ($ok !== null) return $ok;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS wa_line_cust (phone VARCHAR(12) NOT NULL PRIMARY KEY, topic VARCHAR(12) NOT NULL DEFAULT 'general', anchor_at DATETIME NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'active', left_why VARCHAR(40) NOT NULL DEFAULT '', switches TINYINT NOT NULL DEFAULT 0, recheck_at DATETIME NULL, created_at DATETIME NOT NULL, KEY k_status (status, recheck_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS wa_line_plan (id BIGINT AUTO_INCREMENT PRIMARY KEY, phone VARCHAR(12) NOT NULL, topic VARCHAR(12) NOT NULL, step TINYINT NOT NULL, tpl_key VARCHAR(20) NOT NULL, tpl_id INT NOT NULL DEFAULT 0, due_at DATETIME NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'planned', why VARCHAR(200) NOT NULL DEFAULT '', sent_at DATETIME NULL, wamid VARCHAR(80) NOT NULL DEFAULT '', KEY k_due (status, due_at), KEY k_phone (phone, step)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS wa_line_snap (id BIGINT AUTO_INCREMENT PRIMARY KEY, at DATETIME NOT NULL, j TEXT NOT NULL, KEY k_at (at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS wa_line_log (id BIGINT AUTO_INCREMENT PRIMARY KEY, phone VARCHAR(12) NOT NULL, at DATETIME NOT NULL, what VARCHAR(200) NOT NULL DEFAULT '', KEY k_phone (phone)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        try { $pdo->query("SELECT tpl_id FROM wa_line_plan LIMIT 0"); } catch (Throwable $e) { try { $pdo->exec("ALTER TABLE wa_line_plan ADD COLUMN tpl_id INT NOT NULL DEFAULT 0"); } catch (Throwable $e2) { } }   // the table made before this column existed
        try { $pdo->query("SELECT px FROM wa_line_plan LIMIT 0"); } catch (Throwable $e) { try { $pdo->exec("ALTER TABLE wa_line_plan ADD COLUMN px VARCHAR(8) NOT NULL DEFAULT ''"); } catch (Throwable $e2) { } }   // the price column (%) a price message was worked out at
        $ok = true;
    } catch (PDOException $e) { $ok = false; }
    return $ok;
}
function wl_tpl_ids(PDO $pdo): array { $j = json_decode((string)setting_get($pdo, 'wl_tpls', ''), true); return is_array($j) ? array_map('intval', $j) : []; }
/** THE SHOP'S OWN APPROVED MESSAGES (owner, 21 Nov: "new utility messages cannot be made — use the many messages we already have"). Meta's weekly limit stopped new utility messages on 4 of 6 accounts and re-labelled the first lineup message as marketing,
 *  so every step is now served by a message that is already approved on (almost) every account. Picked from the server's own list (approved, text only, at most one blank = the name, no date words like Sunday / Diwali / Today). No step repeats a message within one ladder.
 *  #386 is utility (cheap); the others are marketing (the shop's rate). The setting wl_map (JSON key => template id, {} = use only the lineup's own messages) overrides this. */
function wln_existing_map(): array
{
    $m = [];
    $by = ['trust' => [386, 336, 31, 3196], 'price' => [386, 2612, 32, 277], 'pending' => [60, 155, 153, 3196], 'size' => [386, 278, 2612, 32], 'reorder' => [288, 395, 277, 386], 'general' => [386, 336, 2612, 32]];
    foreach ($by as $t => $ids) foreach ($ids as $i => $id) $m['ln_' . $t . '_' . ($i + 1)] = $id;
    foreach ([388, 336, 277, 32] as $i => $id) $m['ln_campaign_' . ($i + 1)] = $id;   // for people who got a campaign and did not write: no pretext of an enquiry
    $m['ln_all_5'] = 42; $m['ln_all_6'] = 23; $m['ln_all_7'] = 109;
    return $m;
}
function wln_map(PDO $pdo): array { $j = json_decode((string)setting_get($pdo, 'wl_map', ''), true); return is_array($j) ? array_map('intval', $j) : wln_existing_map(); }
/** key => the template id that really goes out: the shop's approved message where one is mapped, else the lineup's own. */
function wln_eff_ids(PDO $pdo): array
{
    $own = wl_tpl_ids($pdo); $ids = $own; $cand = []; foreach (wln_map($pdo) as $k => $id) if ($id > 0) { $ids[$k] = $id; if (!empty($own[$k]) && (int)$own[$k] !== (int)$id) $cand[$k] = [(int)$id, (int)$own[$k]]; }
    // UTILITY FIRST (owner, 21 Nov: "the idea is done"): where the shop's mapped message is counted as MARKETING by Meta (₹1.09 and ~10% fail with "too many marketing messages") and the Lineup's own message of the same step is UTILITY and approved on 3+ accounts, the own one goes. Marketing stays for the price steps only.
    if ($cand) { try { $all = []; foreach ($cand as [$m, $w]) { $all[$m] = 1; $all[$w] = 1; } $in = implode(',', array_map('intval', array_keys($all))); $cat = []; $ok = [];
            foreach ($pdo->query("SELECT id, category, relabelled_at FROM wa_templates WHERE id IN ($in)")->fetchAll() as $r) $cat[(int)$r['id']] = (strtoupper((string)$r['category']) === 'UTILITY' && empty($r['relabelled_at']));
            foreach ($pdo->query("SELECT tpl_id, SUM(UPPER(status) = 'APPROVED') n FROM wa_tpl_waba WHERE tpl_id IN ($in) GROUP BY tpl_id")->fetchAll() as $r) $ok[(int)$r['tpl_id']] = (int)$r['n'];
            foreach ($cand as $k => [$m, $w]) if (empty($cat[$m]) && !empty($cat[$w]) && ($ok[$w] ?? 0) >= 3) $ids[$k] = $w; } catch (Throwable $e) { } }
    return $ids;
}
function wl_log(PDO $pdo, string $phone, string $what): void { try { $pdo->prepare("INSERT INTO wa_line_log (phone, at, what) VALUES (?, ?, ?)")->execute([$phone, date('Y-m-d H:i:s'), mb_substr($what, 0, 200)]); } catch (Throwable $e) { } }

/** Write the lineup of a customer: one row per step still to go. $skipKeys = messages he already got (never sent again). Returns the number of rows. */
function wln_plan(PDO $pdo, string $phone, string $topic, int $anchor, array $skipKeys = [], int $now = 0): int
{
    $cfg = wl_cfg($pdo); $now = $now ?: time(); $ins = $pdo->prepare("INSERT INTO wa_line_plan (phone, topic, step, tpl_key, due_at) VALUES (?, ?, ?, ?, ?)"); $n = 0; $day = 0; $last = 0;
    for ($s = 1, $__ls = wl_last_step($pdo); $s <= $__ls; $s++) {
        $k = wl_key($topic, $s); if (isset($skipKeys[$k]) || isset($skipKeys[wln_pref_key($s)])) continue; $day = $last === 0 ? 1 : $day + wl_gap_sum($last, $s); $last = $s;   // the first step still to go = 24 h after the end of his conversation, the rest by the 30-day gaps
        $due = wl_due_ts($anchor - (86400 - wl_quiet($pdo)), $day, $cfg['from'], $cfg['to']); if ($due < $now - 86400 * 2) $due = wl_due_ts($now, 0, $cfg['from'], $cfg['to']);
        $ins->execute([$phone, $topic, $s, $k, date('Y-m-d H:i:s', $due)]); $n++;
    }
    return $n;
}
/** Orders placed since $from, as [last-10-digits => [timestamps]] — ONE query for a whole round (the wa_cust table is only refreshed now and then, so it can miss an order from the last hours). */
function wl_orders_since(PDO $pdo, int $from): array
{
    $o = []; try { $q = $pdo->prepare("SELECT phone, created_at FROM shop_orders WHERE COALESCE(tags, '') NOT LIKE '%wa-rx%' AND created_at >= ? AND phone IS NOT NULL AND phone != '' LIMIT 200000"); $q->execute([date('Y-m-d H:i:s', $from)]);
        foreach ($q->fetchAll() as $r) { $k = function_exists('wa_key') ? wa_key($r['phone']) : substr(preg_replace('/\D+/', '', (string)$r['phone']), -10); if ($k !== '') $o[$k][] = (int)strtotime((string)$r['created_at']); } } catch (Throwable $e) { }
    /* 28 Nov 2026: since 24 Nov the orders are typed in the panel (manual_orders, ~285 a day) and no longer come from the website (3 a day) - this place read the website orders only, so it no longer saw who ordered. The panel orders are read too. */
    try { $q = $pdo->prepare("SELECT phone, order_date FROM manual_orders WHERE order_date >= ? AND phone IS NOT NULL AND phone != '' LIMIT 200000"); $q->execute([date('Y-m-d H:i:s', $from)]);
        foreach ($q->fetchAll() as $r) { $k = function_exists('wa_key') ? wa_key($r['phone']) : substr(preg_replace('/\D+/', '', (string)$r['phone']), -10); if ($k !== '') $o[$k][] = (int)strtotime((string)$r['order_date']); } } catch (Throwable $e) { }
    return $o;
}
function wl_ordered_after(array $orders, string $phone, int $t): bool { foreach ($orders[substr(preg_replace('/\D+/', '', $phone), -10)] ?? [] as $x) if ($x >= $t) return true; return false; }
/** Who comes in: every customer who wrote to us (a new query or a REPLY to a campaign, a button tap too) at or after $since, however old the contact is — his FIRST message in that window starts his Day 0.
 *  One lineup per customer per 30 days (an old finished one is replaced). Already ordered since he wrote = not enrolled. Each is read once (topic) and gets his 7 rows. */
function wl_enroll(PDO $pdo, int $since): int
{
    if ($since <= 0) return 0; $n = 0; $orders = wl_orders_since($pdo, $since);
    $have = []; $h = $pdo->prepare("SELECT phone FROM wa_line_cust WHERE created_at >= ? AND NOT (status = 'done' AND left_why = 'ordered')"); $h->execute([date('Y-m-d H:i:s', time() - max(30, (int)setting_get($pdo, 'wl_span_days', '62')) * 86400)]); foreach ($h->fetchAll(PDO::FETCH_COLUMN) as $p) $have[(string)$p] = 1;   // owner 2 Dec 2026: the Lineup lasts 60 days, so a customer stays 'in it' for 62 days
    // owner, 23 Nov ("an order, then 15-20 days later he asks again: he goes into the Lineup again"): a customer who LEFT the Lineup because he ordered is not blocked for 30 days; he comes back as a new Day 0 when he writes again at least wl_reenter_days (10) after his last order (his first message after that); a message in those first days (tracking, thanks, feedback) does not count
    $reDays = max(3, (int)setting_get($pdo, 'wl_reenter_days', '10')); $reen = []; try { $r0 = $pdo->prepare("SELECT phone FROM wa_line_cust WHERE status = 'done' AND left_why = 'ordered' AND created_at >= ?"); $r0->execute([date('Y-m-d H:i:s', time() - max(30, (int)setting_get($pdo, 'wl_span_days', '62')) * 86400)]); foreach ($r0->fetchAll(PDO::FETCH_COLUMN) as $p) $reen[(string)$p] = 1; } catch (Throwable $e) { }
    $q = $pdo->prepare("SELECT c.phone FROM wa_contacts c WHERE c.last_in_at >= ? AND c.optout = 0 AND c.camp_optout = 0 ORDER BY c.last_in_at DESC LIMIT 60000"); $q->execute([date('Y-m-d H:i:s', $since)]);   // newest first: the rounds take 3,000 at a time, and customers who can never be enrolled (ordered since he wrote) must not keep the newest repliers waiting
    $cand = []; foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $p) if (!isset($have[(string)$p])) $cand[] = (string)$p;
    $cand = array_slice($cand, 0, 3000);   // the rest comes in the next rounds
    foreach (array_chunk($cand, 400) as $ch) {
        $in = implode(',', array_fill(0, count($ch), '?'));
        $f = $pdo->prepare("SELECT phone, MIN(ts) t FROM wa_messages WHERE dir = 'in' AND ts >= ? AND phone IN ($in) GROUP BY phone"); $f->execute(array_merge([date('Y-m-d H:i:s', $since)], $ch)); $first = [];
        foreach ($f->fetchAll() as $r) { $t = (int)strtotime((string)$r['t']); if ($t >= $since) $first[(string)$r['phone']] = $t; }
        foreach ($ch as $__rp) { if (!isset($reen[$__rp])) continue; $__ot = 0; foreach ($orders[substr(preg_replace('/\D+/', '', $__rp), -10)] ?? [] as $__ox) $__ot = max($__ot, (int)$__ox);   // came back after an order
            unset($first[$__rp]); if ($__ot <= 0) continue;
            $__f2 = $pdo->prepare("SELECT MIN(ts) FROM wa_messages WHERE dir = 'in' AND phone = ? AND ts >= ?"); $__f2->execute([$__rp, date('Y-m-d H:i:s', $__ot + $reDays * 86400)]); $__t2 = (int)strtotime((string)$__f2->fetchColumn()); if ($__t2 > 0 && $__t2 >= $since) $first[$__rp] = $__t2; }
        /* owner 2 Dec 2026: "664 bulk customers who wrote to us were not in the Lineup" - every one of them had ordered AFTER his first message since the start (1 Nov), and 'ordered since he wrote' kept him out for good although he wrote again later. Now the same re-entry rule as for the ones who left the Lineup by ordering: a customer who wrote again at least wl_reenter_days (10) after his LAST order comes in as a new Day 0 at that message. Off: wl_reenter_all = 0. */
        if ((string)setting_get($pdo, 'wl_reenter_all', '1') !== '0') foreach ($ch as $__rp) { if (isset($reen[$__rp]) || !isset($first[$__rp])) continue; $__os = $orders[substr(preg_replace('/\D+/', '', $__rp), -10)] ?? []; if (!$__os) continue; $__ot = max($__os); if ((int)$first[$__rp] > $__ot) continue;
            $__f3 = $pdo->prepare("SELECT MIN(ts) FROM wa_messages WHERE dir = 'in' AND phone = ? AND ts >= ?"); $__f3->execute([$__rp, date('Y-m-d H:i:s', $__ot + $reDays * 86400)]); $__t3 = (int)strtotime((string)$__f3->fetchColumn()); if ($__t3 > 0 && $__t3 >= $since) $first[$__rp] = $__t3; else unset($first[$__rp]); }
        if (!$first) continue; $ph = array_keys($first); $in2 = implode(',', array_fill(0, count($ph), '?'));
        $b = $pdo->prepare("SELECT phone, n FROM wa_cust WHERE phone IN ($in2)"); $b->execute($ph); $buy = []; foreach ($b->fetchAll() as $r) $buy[(string)$r['phone']] = (int)$r['n'] > 0;
        $m = $pdo->prepare("SELECT phone, body FROM wa_messages WHERE dir = 'in' AND mtype IN ('text','interactive','button') AND phone IN ($in2) AND ts >= ? ORDER BY id"); $m->execute(array_merge($ph, [date('Y-m-d H:i:s', $since)])); $txt = [];
        foreach ($m->fetchAll() as $r) { $k = (string)$r['phone']; $txt[$k][] = (string)$r['body']; if (count($txt[$k]) > 12) array_shift($txt[$k]); }   // the latest 12, oldest first
        foreach ($first as $phone => $anchor) {
            if (wl_ordered_after($orders, $phone, $anchor)) continue;   // ordered since he wrote
            $topic = wl_classify($txt[$phone] ?? [], !empty($buy[$phone]));
            try { $pdo->prepare("DELETE FROM wa_line_cust WHERE phone = ?")->execute([$phone]);
                  $pdo->prepare("INSERT INTO wa_line_cust (phone, topic, anchor_at, status, created_at) VALUES (?, ?, ?, 'active', ?)")->execute([$phone, $topic, date('Y-m-d H:i:s', $anchor), date('Y-m-d H:i:s')]); } catch (Throwable $e) { continue; }
            wln_plan($pdo, $phone, $topic, $anchor); $n++;
        }
    }
    return $n;
}
/** 🖐 THE SHORT LINEUP's enrolment (wl_max_days > 0): everybody who wrote to us in the last wl_max_days days and is not in the lineup now comes in at his message - a new customer at his first message,
 *  one who was in it before at his first message AFTER he left (after his last lineup message / his last enrolment), one who ordered at his first message wl_reenter_days (10) after the order.
 *  Never the customers who are active / replied now, who opted out, or who left for a complaint. At most 3,000 a round. */
function wl_enroll_short(PDO $pdo, int $since, int $now = 0): int
{
    $md = wl_max_days($pdo); if ($since <= 0 || $md <= 0) return 0; $now = $now ?: time(); $from = max($since, $now - $md * 86400); $n = 0;
    $reDays = max(3, (int)setting_get($pdo, 'wl_reenter_days', '10')); $orders = wl_orders_since($pdo, $now - ($reDays + $md + 1) * 86400);
    $q = $pdo->prepare("SELECT c.phone, c.last_in_at FROM wa_contacts c WHERE c.last_in_at >= ? AND c.optout = 0 AND c.camp_optout = 0 ORDER BY c.last_in_at DESC LIMIT 60000"); $q->execute([date('Y-m-d H:i:s', $from)]);
    $li = []; foreach ($q->fetchAll() as $r) $li[(string)$r['phone']] = (int)strtotime((string)$r['last_in_at']);
    foreach (array_chunk(array_keys($li), 400) as $ch) {
        if ($n >= 3000) break; $ch = array_map('strval', $ch); $in = implode(',', array_fill(0, count($ch), '?'));
        $h = $pdo->prepare("SELECT phone, status, left_why, created_at FROM wa_line_cust WHERE phone IN ($in)"); $h->execute($ch); $row = []; foreach ($h->fetchAll() as $r) $row[(string)$r['phone']] = $r;
        $cand = []; foreach ($ch as $p) {   // [phone => his message must be at or after this moment]
            $r = $row[$p] ?? null; $min = $from;
            if ($r) { if (in_array((string)$r['status'], ['active', 'replied'], true) || in_array((string)$r['left_why'], ['complaint', 'opted out'], true)) continue; $min = max($min, (int)strtotime((string)$r['created_at']) + 1); }
            $os = $orders[substr(preg_replace('/\D+/', '', $p), -10)] ?? []; if ($os) $min = max($min, (int)max($os) + $reDays * 86400);   // an order: only a message well after it is a new enquiry (tracking / thanks are not)
            if ($li[$p] >= $min) $cand[$p] = $min;
        }
        if (!$cand) continue; $ph = array_map('strval', array_keys($cand)); $in2 = implode(',', array_fill(0, count($ph), '?'));
        $ls = $pdo->prepare("SELECT phone, MAX(sent_at) t FROM wa_line_plan WHERE status = 'sent' AND phone IN ($in2) GROUP BY phone"); $ls->execute($ph);
        foreach ($ls->fetchAll() as $r) { $p = (string)$r['phone']; if (!isset($row[$p])) continue; $t = (int)strtotime((string)$r['t']) + 1; if ($t > $cand[$p]) $cand[$p] = $t; if ($li[$p] < $cand[$p]) unset($cand[$p]); }   // he was in the lineup: only a message after our last lineup message brings him back
        if (!$cand) continue; $ph = array_map('strval', array_keys($cand)); $in2 = implode(',', array_fill(0, count($ph), '?'));
        $b = $pdo->prepare("SELECT phone, n FROM wa_cust WHERE phone IN ($in2)"); $b->execute($ph); $buy = []; foreach ($b->fetchAll() as $r) $buy[(string)$r['phone']] = (int)$r['n'] > 0;
        $m = $pdo->prepare("SELECT phone, body, mtype, ts FROM wa_messages WHERE dir = 'in' AND phone IN ($in2) AND ts >= ? ORDER BY id"); $m->execute(array_merge($ph, [date('Y-m-d H:i:s', min($cand))])); $txt = []; $first = [];
        foreach ($m->fetchAll() as $r) { $k = (string)$r['phone']; $t = (int)strtotime((string)$r['ts']); if (!isset($cand[$k]) || $t < $cand[$k]) continue; if (!isset($first[$k])) $first[$k] = $t;
            if (in_array((string)$r['mtype'], ['text', 'interactive', 'button'], true)) { $txt[$k][] = (string)$r['body']; if (count($txt[$k]) > 12) array_shift($txt[$k]); } }
        foreach ($first as $phone => $anchor) {
            $phone = (string)$phone; if ($n >= 3000) break; if (wl_ordered_after($orders, $phone, $anchor)) continue;   // ordered since he wrote
            $topic = wl_classify($txt[$phone] ?? [], !empty($buy[$phone]));
            try { $pdo->prepare("DELETE FROM wa_line_plan WHERE phone = ? AND status = 'planned'")->execute([$phone]); $pdo->prepare("DELETE FROM wa_line_cust WHERE phone = ?")->execute([$phone]);
                  $pdo->prepare("INSERT INTO wa_line_cust (phone, topic, anchor_at, status, created_at) VALUES (?, ?, ?, 'active', ?)")->execute([$phone, $topic, date('Y-m-d H:i:s', $anchor), date('Y-m-d H:i:s', $now)]); } catch (Throwable $e) { continue; }
            wln_plan($pdo, $phone, $topic, $anchor, [], $now); $n++;
        }
    }
    return $n;
}
/** 🖐 THE SHORT LINEUP's closing (every 3 minutes, in batches): the planned steps after the last day are cancelled, and a customer with no step left whose last lineup message is a day old LEAVES ('N days over'),
 *  so the 7-Day Round sees him again. A customer who answered and whose message is older than the days + 5 leaves too. Returns [cancelled, left, left_replied]. */
function wl_short_close(PDO $pdo, int $now = 0): array
{
    $md = wl_max_days($pdo); $o = ['cancelled' => 0, 'left' => 0, 'left_replied' => 0]; if ($md <= 0) return $o; $now = $now ?: time();
    if ((int)setting_get($pdo, 'wl_short_at', '0') > $now - 170) return $o; setting_set($pdo, 'wl_short_at', (string)$now);
    wl_cfg($pdo); $last = (int)wl_last_step($pdo); $why = $md . ' days over'; $my = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'; $lim = function (int $n) use ($my) { return $my ? ' LIMIT ' . $n : ''; };
    $o['cancelled'] = (int)$pdo->exec("UPDATE wa_line_plan SET status = 'cancelled', why = 'short lineup: after day " . $md . "' WHERE status = 'planned' AND step > " . $last . $lim(40000));
    $q = $pdo->prepare("UPDATE wa_line_cust SET status = 'done', left_why = ?, recheck_at = NULL WHERE status = 'active' AND created_at < ? AND NOT EXISTS (SELECT 1 FROM wa_line_plan p WHERE p.phone = wa_line_cust.phone AND p.status = 'planned' AND p.step <= " . $last . ") AND NOT EXISTS (SELECT 1 FROM wa_line_plan p2 WHERE p2.phone = wa_line_cust.phone AND p2.status = 'sent' AND p2.sent_at >= ?)" . $lim(10000));
    $q->execute([$why, date('Y-m-d H:i:s', $now - 3600), date('Y-m-d H:i:s', $now - 86400)]); $o['left'] = (int)$q->rowCount();
    $q = $pdo->prepare("UPDATE wa_line_cust SET status = 'done', left_why = ?, recheck_at = NULL WHERE status = 'replied' AND anchor_at < ?" . $lim(10000)); $q->execute([$why, date('Y-m-d H:i:s', $now - ($md + 5) * 86400)]); $o['left_replied'] = (int)$q->rowCount();
    if (($o['cancelled'] + $o['left'] + $o['left_replied']) > 0) { try { $t = json_decode((string)setting_get($pdo, 'wl_short_tot', ''), true); if (!is_array($t)) $t = ['cancelled' => 0, 'left' => 0, 'left_replied' => 0]; foreach ($o as $k => $v) $t[$k] = (int)($t[$k] ?? 0) + (int)$v; $t['at'] = date('Y-m-d H:i:s', $now); setting_set($pdo, 'wl_short_tot', json_encode($t)); } catch (Throwable $e) { } }
    return $o;
}
/** The campaign ladder is switched off (default): whoever was put on it is taken off again, so nobody who only opened a campaign gets a follow-up. Cheap: does nothing when there is nobody. */
function wln_camp_cleanup(PDO $pdo): int
{
    if (wl_cfg($pdo)['camp'] !== 'off') return 0; $n = (int)$pdo->query("SELECT COUNT(*) FROM wa_line_cust WHERE topic = 'campaign' AND status = 'active'")->fetchColumn(); if ($n <= 0) return 0;
    $pdo->exec("UPDATE wa_line_plan SET status = 'cancelled', why = 'campaign list is off' WHERE status = 'planned' AND phone IN (SELECT phone FROM wa_line_cust WHERE topic = 'campaign' AND status = 'active')");
    $pdo->exec("UPDATE wa_line_cust SET status = 'done', left_why = 'campaign list is off' WHERE topic = 'campaign' AND status = 'active'"); return $n;
}
/** Campaign recipients (owner, 21 Nov): customers a campaign message was SENT to since the Lineup's start who opened it (read; or delivered, setting wl_cfg.camp) and have not written, ordered or opted out.
 *  They get the 'campaign' ladder (the shop's own approved messages, no pretext of an enquiry), starting 24 h after the campaign message. At most camp_cap new ones a day (default 2,000), oldest first, so a 60,000-person campaign day never becomes 400,000 follow-ups. */
function wln_enroll_camp(PDO $pdo, int $since): int
{
    $c = wl_cfg($pdo); if ($c['camp'] === 'off' || $c['camp_cap'] <= 0 || $since <= 0) return 0;
    [$td] = wl_ist(time()); $key = (string)setting_get($pdo, 'wl_camp_day', ''); $done = 0; if (strpos($key, $td . '|') === 0) $done = (int)substr($key, strlen($td) + 1);
    $room = $c['camp_cap'] - $done; if ($room <= 0) return 0;
    $st = $c['camp'] === 'delivered' ? "'read','delivered'" : "'read'"; $orders = wl_orders_since($pdo, $since); $n = 0;
    $have = []; $h = $pdo->prepare("SELECT phone FROM wa_line_cust WHERE created_at >= ?"); $h->execute([date('Y-m-d H:i:s', time() - max(30, (int)setting_get($pdo, 'wl_span_days', '62')) * 86400)]); foreach ($h->fetchAll(PDO::FETCH_COLUMN) as $p) $have[(string)$p] = 1;   // owner 2 Dec 2026: the Lineup lasts 60 days, so a customer stays 'in it' for 62 days
    $q = $pdo->prepare("SELECT phone, MIN(sent_at) t FROM wa_camp_items WHERE status = 'sent' AND sent_at >= ? AND last_status IN ($st) GROUP BY phone ORDER BY t LIMIT " . (int)min(20000, $room * 3));
    $q->execute([date('Y-m-d H:i:s', $since)]); $cand = []; foreach ($q->fetchAll() as $r) if (!isset($have[(string)$r['phone']])) $cand[(string)$r['phone']] = (int)strtotime((string)$r['t']);
    foreach (array_chunk(array_keys($cand), 400) as $ch) {
        $in = implode(',', array_fill(0, count($ch), '?')); $bad = [];
        $x = $pdo->prepare("SELECT phone FROM wa_contacts WHERE phone IN ($in) AND (optout = 1 OR camp_optout = 1 OR (last_in_at IS NOT NULL AND last_in_at >= ?))"); $x->execute(array_merge($ch, [date('Y-m-d H:i:s', $since)])); foreach ($x->fetchAll(PDO::FETCH_COLUMN) as $p) $bad[(string)$p] = 1;   // opted out, or he wrote (the normal path enrols him with his own topic)
        foreach ($ch as $phone) {
            if ($n >= $room) break 2; if (isset($bad[$phone]) || wl_ordered_after($orders, $phone, $cand[$phone])) continue;
            try { $pdo->prepare("DELETE FROM wa_line_cust WHERE phone = ?")->execute([$phone]);
                  $pdo->prepare("INSERT INTO wa_line_cust (phone, topic, anchor_at, status, created_at) VALUES (?, 'campaign', ?, 'active', ?)")->execute([$phone, date('Y-m-d H:i:s', $cand[$phone]), date('Y-m-d H:i:s')]); } catch (Throwable $e) { continue; }
            wln_plan($pdo, $phone, 'campaign', $cand[$phone]); $n++;
        }
    }
    if ($n > 0) setting_set($pdo, 'wl_camp_day', $td . '|' . ($done + $n)); return $n;
}
/** Why this customer gets nothing now ('' = fine). 'wait…' = try again later; anything else takes him out of the lineup.
 *  Shop rules that already exist are used as they are: an order that just completed, a ticket, a birthday / review thank-you or a person in Rescue mute him (wa_auto_muted);
 *  a person who wrote in the last 36 h or a campaign in the last 2 days steps the plan aside (wq_plan_paused); a follow-up (Autopilot / Journey) in the last day too. */
/** owner 28 Nov 2026: "the offer must go BEFORE his 24 hours are over, so it costs nothing" - the Lineup's first message goes wl_quiet_h (21) hours after the last message of the conversation: his reply window is still open, the offer goes as a plain text (free, no marketing limit). 24 = the old rule. */
function wl_quiet(PDO $pdo): int { static $q = null; if ($q === null) $q = max(6, min(24, (int)setting_get($pdo, 'wl_quiet_h', '21'))) * 3600; return $q; }
/** The exciting (order pattern) wordings of the price steps - the only ones that go since 28 Nov (owner: "the day 6-26 price messages too"). */
function wl_px_exciting(int $step): array { return [1 => ['ln_px_5c', 'ln_px_5d', 'ln_px_5e', 'ln_px_5f', 'ln_px_5g', 'ln_px_5h', 'ln_px_5i', 'ln_px_5j', 'ln_px_5k', 'ln_px_5l', 'ln_px_5m', 'ln_px_5kp', 'ln_px_5lp', 'ln_px_5mp'], 5 => ['ln_px_5c', 'ln_px_5d', 'ln_px_5e', 'ln_px_5f', 'ln_px_5g', 'ln_px_5h', 'ln_px_5i', 'ln_px_5j', 'ln_px_5k', 'ln_px_5l', 'ln_px_5m', 'ln_px_5kp', 'ln_px_5lp', 'ln_px_5mp'], 7 => ['ln_px_7c', 'ln_px_7d', 'ln_px_7e'], 9 => ['ln_px_9c', 'ln_px_9d', 'ln_px_9e'], 11 => ['ln_px_11c', 'ln_px_11d', 'ln_px_11e'], 3 => ['ln_px_3'], 4 => ['ln_px_4'], 6 => ['ln_px_6'], 8 => ['ln_px_8'], 10 => ['ln_px_10'], 12 => ['ln_px_12']][$step] ?? []; }
/** The SPACED ones among them (owner 28 Nov): when one of these can go, only these go. */
function wl_px_spaced(array $keys): array { $sp = ['ln_px_5g' => 1, 'ln_px_5h' => 1, 'ln_px_5i' => 1, 'ln_px_5j' => 1, 'ln_px_5k' => 1, 'ln_px_5l' => 1, 'ln_px_5m' => 1, 'ln_px_5kp' => 1, 'ln_px_5lp' => 1, 'ln_px_5mp' => 1, 'ln_px_7d' => 1, 'ln_px_7e' => 1, 'ln_px_9d' => 1, 'ln_px_9e' => 1, 'ln_px_11d' => 1, 'ln_px_11e' => 1, 'ln_px_3' => 1, 'ln_px_4' => 1, 'ln_px_6' => 1, 'ln_px_8' => 1, 'ln_px_10' => 1, 'ln_px_12' => 1]; $o = array_values(array_filter($keys, function ($k) use ($sp) { return isset($sp[$k]); })); return $o ?: $keys; }
/** owner 28 Nov 2026 ("he already chose his perfume - why do we ask men / women / unisex ?"): what the chat already tells us: [the perfume he named ('' = none), true when he said men / women / unisex]. */
function wl_knows_choice(PDO $pdo, string $phone): array
{
    $pf = ''; $g = false;
    try { if (!function_exists('wa_prod_last_asked') && is_file(__DIR__ . '/wa_prod.php')) require_once __DIR__ . '/wa_prod.php'; if (function_exists('wa_prod_last_asked')) { $pf = trim((string)wa_prod_last_asked($pdo, $phone)); if (mb_strlen($pf) > 40 || preg_match('/[{}<>\\n]/u', $pf)) $pf = ''; } } catch (Throwable $e) { $pf = ''; }
    try { $q = $pdo->prepare("SELECT body FROM wa_messages WHERE phone = ? AND dir = 'in' AND mtype IN ('text','interactive','button') AND ts >= ? ORDER BY id DESC LIMIT 15"); $q->execute([$phone, date('Y-m-d H:i:s', time() - 30 * 86400)]);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $b) if (preg_match('/(unisex|women|woman|ladies|lady|female|\bmen\b|\bmens\b|\bman\b|gents|male|mahila|purush|महिला|पुरुष|લેડીઝ|જેન્ટ્સ)/iu', (string)$b)) { $g = true; break; } } catch (Throwable $e) { }
    return [$pf, $g];
}
/** owner 28 Nov 2026 (the biggest gap: the Lineup's step-6 message "4700", an old plain list, was 55% of all Lineup sends today): the template that half of the step-6 customers get instead - the first approved message of the order pattern (price as a question, spacing, the two buttons) - found by name, approved on 6+ accounts. 0 = none yet. Setting wl_s6_new = 0 switches the test off; wl_s6_pct = share in percent (default 50). */
function wl_s6_new(PDO $pdo): int
{
    static $c = null, $at = 0; if ($c !== null && time() - $at < 600) return $c; $at = time(); $c = 0; if ((string)setting_get($pdo, 'wl_s6_new', '1') === '0') return $c;
    try { $names = ['tmph_cp_13_bt', 'tmph_cp_14_bt', 'tmph_cp_15_bt', 'tmph_cp_16_bt', 'tmph_cp_17_bt', 'tmph_cp_18_bt', 'tmph_cp_13', 'tmph_cp_14', 'tmph_cp_15', 'tmph_cp_16', 'tmph_cp_17', 'tmph_cp_18']; $in = implode(',', array_fill(0, count($names), '?'));
        $q = $pdo->prepare("SELECT t.id, t.name, (SELECT COUNT(*) FROM wa_tpl_waba w WHERE w.tpl_id = t.id AND UPPER(w.status) = 'APPROVED') n FROM wa_templates t WHERE t.name IN ($in)"); $q->execute($names); $by = []; foreach ($q->fetchAll(PDO::FETCH_NUM) as $r) $by[(string)$r[1]] = [(int)$r[0], (int)$r[2]];
        foreach ($names as $n) if (isset($by[$n]) && $by[$n][1] >= 6) { $c = $by[$n][0]; break; } } catch (Throwable $e) { }
    return $c;
}
/** 🚨 the clearance message for a Lineup step on the clearance day: only when the step's own message is MARKETING (a utility step stays utility); the clearance message approved on the most accounts. 0 = keep the step's message. */
function wl_clr_tid(PDO $pdo, int $tid): int
{
    static $best = null, $at = 0, $cat = [];
    try { if (!function_exists('wa_clr_max') && is_file(__DIR__ . '/wa_style.php')) require_once __DIR__ . '/wa_style.php'; if (!function_exists('wa_clr_max') || !wa_clr_max($pdo)) return 0; } catch (Throwable $e) { return 0; }
    if ($best === null || time() - $at > 300) { $at = time(); $best = 0; try { $r = $pdo->query("SELECT t.id, (SELECT COUNT(*) FROM wa_tpl_waba w WHERE w.tpl_id = t.id AND UPPER(w.status) = 'APPROVED') n FROM wa_templates t WHERE t.name LIKE 'tmph\\_clr\\_%' AND t.body NOT LIKE '%{{2}}%' ORDER BY n DESC, t.id LIMIT 1")->fetch(PDO::FETCH_NUM); if ($r && (int)$r[1] > 0) $best = (int)$r[0]; } catch (Throwable $e) { } }
    if ($best <= 0 || $best === $tid) return 0;
    if (!isset($cat[$tid])) { try { $q = $pdo->prepare("SELECT UPPER(COALESCE(NULLIF(category_now, ''), category)) FROM wa_templates WHERE id = ?"); $q->execute([$tid]); $cat[$tid] = (string)$q->fetchColumn(); } catch (Throwable $e) { $cat[$tid] = ''; } }
    return $cat[$tid] === 'MARKETING' ? $best : 0;
}
function wl_block(PDO $pdo, array $c, string $anchor, array $orders = [], bool $first = false, &$until = null): string
{
    $phone = (string)$c['phone']; $now = time();
    if ((int)($c['optout'] ?? 0) === 1 || (int)($c['camp_optout'] ?? 0) === 1) return 'opted out';
    if ((int)($c['cx_id'] ?? 0) > 0 || (string)($c['tag'] ?? '') === 'complaint') return 'complaint';
    if (wl_ordered_after($orders, $phone, (int)strtotime($anchor))) return 'ordered';
    try { $q = $pdo->prepare("SELECT 1 FROM wa_cust WHERE phone = ? AND n > 0 AND last_order >= ? LIMIT 1"); $q->execute([$phone, $anchor]); if ($q->fetchColumn()) return 'ordered'; } catch (Throwable $e) { }
    try { $q = $pdo->prepare("SELECT MAX(sent_at) FROM wa_line_plan WHERE phone = ? AND status = 'sent'"); $q->execute([$phone]); $last = (string)$q->fetchColumn();
        /* 28 Nov 2026: a customer who answered a Lineup message never got another one - "replied" was true for ever (his message stays newer than our last one), so he went round between replied and active (62 of 400 looked at were stuck, none had come back). Now "replied" only holds while his conversation is going on (wl_quiet hours after his last message); after that the Lineup goes on. Only for replies from wl_rep_from on (the older stuck ones wait for the owner's word: thousands would get a message at once). */
        if ($last !== '' && !empty($c['last_in_at']) && strtotime((string)$c['last_in_at']) > strtotime($last)) { $__li = (int)strtotime((string)$c['last_in_at']); $__rf = (int)strtotime((string)setting_get($pdo, 'wl_rep_from', '2026-11-28 00:00:00')); if ($__li > $now - wl_quiet($pdo) || $__li < $__rf) return 'replied'; } } catch (Throwable $e) { }
    if (function_exists('wa_auto_muted') && wa_auto_muted($pdo, $phone)) { $until = $now + 3600; return 'wait: muted (order / ticket / thank-you)'; }
    // the conversation ends with the last message of EITHER side: a PERSON (salesperson) who wrote in the last 24 hours is still working him: wait (24 h like the customer's own last message). Campaigns (Module A / B) and templates do NOT hold the Lineup any more (owner 21 Nov: it runs as its own module)
    try { $q = $pdo->prepare("SELECT MAX(ts) FROM wa_messages WHERE phone = ? AND dir = 'out' AND who IN ('emp','person','phone') AND status <> 'failed' AND ts >= ?"); $__ph = ($first || (!empty($c['last_in_at']) && strtotime((string)$c['last_in_at']) > $now - 86400)) ? 2 * 3600 : wl_quiet($pdo);   /* also while his own 24-hour window is open (the free offer must not miss it) */   /* owner 28 Nov: the first message counts from HIS message (the 21st hour of his 24-hour window), not from the end of the conversation - a person holds it only while really talking (the last 2 hours) */
        $q->execute([$phone, date('Y-m-d H:i:s', $now - $__ph)]); $pt = (string)$q->fetchColumn(); if ($pt !== '') { $until = (int)strtotime($pt) + $__ph; return 'wait: a person wrote in the last 24 h'; } } catch (Throwable $e) { }
    if ($first && !empty($c['last_in_at']) && strtotime((string)$c['last_in_at']) > $now - wl_quiet($pdo)) { $until = (int)strtotime((string)$c['last_in_at']) + wl_quiet($pdo); return 'wait: conversation not over'; }   // owner 21 Nov: the 24 hours count from the END of the conversation (his last message); only then, with no order, the lineup starts
    if (!$first && !empty($c['last_in_at']) && strtotime((string)$c['last_in_at']) > $now - 6 * 3600) { $until = (int)strtotime((string)$c['last_in_at']) + 6 * 3600; return 'wait: chatting now'; }   // he wrote in the last 6 hours: the chat answers him, not a template
    foreach (['wa_fu_ev', 'wa_wj_ev'] as $t) { try { $q = $pdo->prepare("SELECT 1 FROM $t WHERE phone = ? AND status = 'sent' AND sent_at >= ? LIMIT 1"); $q->execute([$phone, date('Y-m-d H:i:s', $now - 86400)]); if ($q->fetchColumn()) return 'wait: got a follow-up today'; } catch (Throwable $e) { } }
    return '';
}
/** A customer who answered and then went quiet for 24 h is read again: a new topic = a new ladder (what he already got is never repeated; max 2 changes; never beyond 14 days). */
function wl_recheck(PDO $pdo, int $now): int
{
    $q = $pdo->prepare("SELECT * FROM wa_line_cust WHERE status = 'replied' AND recheck_at IS NOT NULL AND recheck_at <= ? LIMIT 400"); $q->execute([date('Y-m-d H:i:s', $now)]); $n = 0;
    foreach ($q->fetchAll() as $r) {
        $phone = (string)$r['phone']; $anchor = (int)strtotime((string)$r['anchor_at']);
        $done = function (string $why) use ($pdo, $phone) { $pdo->prepare("UPDATE wa_line_cust SET status = 'done', left_why = ?, recheck_at = NULL WHERE phone = ?")->execute([$why, $phone]); };
        if (($__md = wl_max_days($pdo)) > 0) { if ($now > $anchor + ($__md + 5) * 86400) { $done($__md . ' days over'); continue; } }
        elseif ($now > $anchor + max(32, (int)setting_get($pdo, 'wl_replied_days', '62')) * 86400) { $done('60 days over'); continue; }   // owner 2 Dec 2026: a customer who replied can come back into the Lineup for 60 days (was 32), so nobody is missed
        $c = function_exists('wa_contact') ? wa_contact($pdo, $phone) : null; if (!$c) { $done('no contact'); continue; }
        if (wl_block($pdo, $c, date('Y-m-d H:i:s', $anchor)) === 'ordered') { $done('ordered'); continue; }
        $li = !empty($c['last_in_at']) ? (int)strtotime((string)$c['last_in_at']) : 0;
        if ($li > $now - wl_quiet($pdo)) { $pdo->prepare("UPDATE wa_line_cust SET recheck_at = ? WHERE phone = ?")->execute([date('Y-m-d H:i:s', $li + wl_quiet($pdo)), $phone]); continue; }   // he wrote again: the conversation is not over; the 24 hours count from his NEW last message
        $o = $pdo->prepare("SELECT n FROM wa_cust WHERE phone = ?"); $o->execute([$phone]); $bought = (int)$o->fetchColumn() > 0;
        $m = $pdo->prepare("SELECT body FROM wa_messages WHERE dir = 'in' AND mtype IN ('text','interactive','button') AND phone = ? AND ts >= ? ORDER BY id DESC LIMIT 12"); $m->execute([$phone, date('Y-m-d H:i:s', $anchor)]);
        $topic = wl_classify(array_reverse($m->fetchAll(PDO::FETCH_COLUMN)), $bought); $sw = (int)$r['switches'];
        if ($topic !== (string)$r['topic']) { if ($sw >= 2) { $done('topic changed too often'); continue; } $sw++; wl_log($pdo, $phone, 'topic ' . $r['topic'] . ' -> ' . $topic); }
        $sent = []; $s = $pdo->prepare("SELECT tpl_key FROM wa_line_plan WHERE phone = ? AND status = 'sent'"); $s->execute([$phone]); foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $k) $sent[(string)$k] = 1;
        if (wl_max_days($pdo) > 0) { $s = $pdo->prepare("SELECT DISTINCT step FROM wa_line_plan WHERE phone = ? AND status IN ('sent', 'skipped')"); $s->execute([$phone]); foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $st) $sent[wl_key($topic, (int)$st)] = 1; }   // 🖐 the short lineup counts STEPS (a step that went as a utility message carries that message's key): after his answer only the steps he did not get yet are planned
        $pdo->prepare("DELETE FROM wa_line_plan WHERE phone = ? AND status = 'planned'")->execute([$phone]);
        $rows = wln_plan($pdo, $phone, $topic, $now - 86400, $sent, $now);   // his 24 quiet hours are already over: the new ladder's first step is due NOW, the next ones 24 h after each message that goes
        if ($rows < 1) { $done('all messages sent'); continue; }
        $pdo->prepare("UPDATE wa_line_cust SET topic = ?, status = 'active', switches = ?, recheck_at = NULL WHERE phone = ?")->execute([$topic, $sw, $phone]); $n++;
    }
    return $n;
}
/** THE START (runs by itself on the first engine round after the upload, and from the button): old 7-Day Drip off, every lineup message made and sent to Meta, button cards, everybody since yesterday 10:00 IST read and planned. Safe to repeat.
 *  Nothing goes to a customer here: sending waits until Meta approved all the messages (wl_ready). */
function wl_start_all(PDO $pdo, int $by = 0): array
{
    $c = wl_cfg($pdo); $dripWas = wl_drip_off($pdo); $tp = wl_make_templates($pdo, $by); $kw = wl_install_kw($pdo);
    if ($c['since'] <= 0) $c['since'] = wl_yesterday_start(time()); if ($c['started'] === '') $c['started'] = date('Y-m-d H:i:s'); if ($c['mode'] === 'off') $c['mode'] = 'auto'; wl_cfg_put($pdo, $c);
    $n = wl_enroll($pdo, $c['since']); wa_log($pdo, 'engine', true, 'Lineup started: ' . $n . ' customers planned, ' . $tp['made'] . ' messages made, ' . $tp['sent'] . ' sent to Meta, old drip ' . ($dripWas ? 'switched off' : 'was already off'));
    return ['drip_was_on' => $dripWas, 'templates' => $tp, 'cards' => $kw, 'enrolled' => $n];
}
/** All templates approved? Until then nothing is sent by itself (a step whose message is still waiting for Meta would be jumped over). */
function wl_ready(PDO $pdo): bool { $P = wl_pack(); $n = 0; $bad = 0; foreach (wl_tpl_status($pdo) as $k => $s) if (empty($P[$k]['of']) && empty($P[$k]['pref']) && empty($P[$k]['newtopic']) && empty($P[$k]['rescue']) && (int)($P[$k]['step'] ?? 1) < 8) { $n++; if ($s !== 'approved') $bad++; } return $n === 0 || $bad <= max(3, (int)floor($n * 0.2)); }   // 22 Nov: ONE wording paused or not yet approved stopped the whole Lineup for 2 hours (nothing sent after 09:30); now a few may be missing - a row whose message is not approved waits by itself (not approved by Meta), the picker only takes approved wordings   // the extra wordings are optional: one that is not approved is simply not used
/** Send one Lineup message. [ok, reason, number id, wamid]. Owner, 21 Nov: the Lineup goes slowly, one message at a time, and Module A / Module B's allowances (hourly speed, the 90% margin, the daily room) do NOT apply to it:
 *  the number is chosen with the "burst" switch of wa_camp_ctx, so only what Meta itself decides (its tier, a Low-quality / disconnected / locked number, a new number's slow start) can stop a message. */
function wln_send(PDO $pdo, array $c, array $step): array
{
    // the message and the numbers' health are looked up ONCE per message and 45 seconds, not for every customer (that took 5-10 s each: 6 messages a minute); burst mode ignores the used / left counters anyway
    static $cache = []; $tid = (int)$step['tpl_id']; $ck = $tid . '|' . intdiv(time(), 45); if (count($cache) > 60) $cache = [];
    if (!isset($cache[$ck])) { $t0 = function_exists('wa_camp_tpl') ? wa_camp_tpl($pdo, $tid, true, 0) : null; $cache[$ck] = $t0 ? [$t0, wa_camp_ctx($pdo, $t0, 2, [], 1000000)] : [null, null]; }
    [$t, $ctx] = [$cache[$ck][0], $cache[$ck][1]]; if (!$t) return [false, 'The message is not approved by Meta (or its photo is missing).'];
    if (!empty($ctx['nums']) && empty($cache[$ck]['dbg'])) { $cache[$ck]['dbg'] = 1; try { $__d2 = json_decode((string)setting_get($pdo, 'wa_ctx_dbg', ''), true); $__d2 = is_array($__d2) ? $__d2 : []; $__x = []; foreach ($ctx['nums'] as $__i => $__n) $__x[] = $__i . ':' . ($__n['q'] ?? '?') . ':' . ($__n['used'] ?? '?') . '/' . ($__n['cap'] ?? '?'); $__d2[] = date('H:i:s') . ' tpl ' . $tid . ' nums ' . implode(' ', $__x) . ' w=' . (empty($ctx['w']) ? 0 : 1); setting_set($pdo, 'wa_ctx_dbg', json_encode(array_slice($__d2, -20))); } catch (Throwable $e) { } }

    $nv = (int)($t['nvars'] ?? 0); $v2 = (string)($step['v2'] ?? ''); if ($nv > 2 || ($nv === 2 && $v2 === '')) return [false, 'This message has ' . $nv . ' blanks.'];
    $nid = 0;
    if (empty($ctx['nums'])) return [false, 'No number can send this message now (' . (function_exists('wd_why_none') ? wd_why_none($pdo, $t) : 'none available') . ')'];
    $pref = (int)($c['last_number_id'] ?? 0);   // owner 21 Nov: the message goes back from the number he wrote to (where his reply came in); another number only if that one cannot send this message
    /* owner 5 Dec 2026 ('the spread is very bad'): most customers' last number is number 8, so 92% of the rescue went from it. The customer's own number is kept only when he wrote in the last 3 days (a live chat); everybody else is spread EQUALLY over the good numbers. Setting wln_pref_days = 0: always spread; large: the old behaviour. */
    $__pd = (int)setting_get($pdo, 'wln_pref_days', '3'); if ($pref > 0 && (empty($c['last_in_at']) || (int)strtotime((string)$c['last_in_at']) < time() - $__pd * 86400)) $pref = 0;
    if ($pref > 0 && isset($ctx['nums'][$pref])) { $nid = $pref; $why = ''; } else { [$nid, $why] = wa_pick_number($pdo, $c, $ctx);
        /* owner 5 Dec 2026: the rescue / Lineup sends must spread EQUALLY over all numbers (number 11 alone took half of the day's sends: the burst mode ignores the used / left counters, so the same 'freest' number won every time). Unless the owner set shares (ctx w): the number is taken from the good numbers by the customer's phone, evenly and always the same for him. */
        if ($nid && empty($ctx['w']) && count($ctx['nums']) > 1) { $__el = array_filter($ctx['nums'], function ($n) { return in_array(($n['q'] ?? ''), ['GREEN', 'YELLOW'], true); }); if (count($__el) < 2) $__el = $ctx['nums']; $__ids = array_map('intval', array_keys($__el)); sort($__ids); $nid = (int)$__ids[abs(crc32((string)$c['phone'])) % count($__ids)]; } }
    if (!$nid && $why === 'ignored every number') { $el = $ctx['nums']; uasort($el, function ($a, $b) { return ($a['used'] / max(1, $a['cap'])) <=> ($b['used'] / max(1, $b['cap'])); }); $nid = (int)(reset($el)['id'] ?? 0); }   // about THIS customer, not about the numbers: the freest number takes him
    if (!$nid || !isset($ctx['nums'][$nid])) return [false, 'No number can send this message now (' . $why . ').'];
    $__nm = function_exists('wd_name') ? wd_name($c) : 'ji';
    /* report 4 Dec 2026 20:13: no name on record gave "Hi ji ji 😊" / "Namaste ji ji 🙏" (the message itself says "{{1}} ji") - then {{1}} is "Sir/Ma'am" ("Namaste Sir/Ma'am ji") */
    if ($__nm === 'ji' && preg_match('/\{\{1\}\}\s*ji\b/iu', (string)($t['body'] ?? ''))) $__nm = "Sir/Ma'am";
    /* owner 5 Dec 2026 (diagnosis 21:41): Meta pauses a message (132015) PER ACCOUNT - #18909 went from number 8 (735) but failed for the customers whose number belonged to the other accounts, and the rescue then moved on to the next message instead of the next NUMBER. Now: a number whose account has the message paused is remembered for 10 minutes (static) and the message is tried from the other numbers that can send it. */
    static $__bad = []; $__args = $nv ? array_slice([$__nm, $v2], 0, $nv) : []; $__tried = [];
    if (!empty($__bad[$tid . '|' . $nid]) && $__bad[$tid . '|' . $nid] > time()) { foreach ($ctx['nums'] as $__i => $__n) if ((int)$__i !== $nid && empty($__bad[$tid . '|' . $__i]) ) { $nid = (int)$__i; break; } }
    for ($__k = 0; $__k < 3; $__k++) {
        $__tried[$nid] = 1; [$ok, $res] = wa_send_tpl_one($pdo, $c, $t, $ctx['nums'][$nid], $__args, 'followup');
        if ($ok) return [true, '', $nid, (string)$res];
        if (!preg_match('/\b132015\b|low quality|temporarily unavailable/i', (string)$res) || preg_match('/bot messages are paused/i', (string)$res)) break;
        $__bad[$tid . '|' . $nid] = time() + 600; $nx = 0; foreach ($ctx['nums'] as $__i => $__n) if (empty($__tried[(int)$__i]) && (empty($__bad[$tid . '|' . $__i]) || $__bad[$tid . '|' . $__i] < time())) { $nx = (int)$__i; break; }
        if (!$nx) break; $nid = $nx;
    }
    return [false, (string)$res, $nid];
}
/** One time, after the 10:00-20:00 window was removed: the steps still waiting for their first message go back to their natural time (his first message + N x 24 h). Only customers who have not been sent anything yet; harmless to repeat. */
function wln_unwindow(PDO $pdo): int
{
    if ((string)setting_get($pdo, 'wl_unwin', '') === '1') return 0; $n = 0;
    $q = $pdo->query("SELECT p.id, p.step, c.anchor_at FROM wa_line_plan p JOIN wa_line_cust c ON c.phone = p.phone WHERE p.status = 'planned' AND c.status = 'active' AND NOT EXISTS (SELECT 1 FROM wa_line_plan s WHERE s.phone = p.phone AND s.status = 'sent')");
    $u = $pdo->prepare("UPDATE wa_line_plan SET due_at = ? WHERE id = ?"); foreach ($q->fetchAll() as $r) { $u->execute([date('Y-m-d H:i:s', (int)strtotime((string)$r['anchor_at']) + (int)$r['step'] * 86400), $r['id']]); $n++; }
    setting_set($pdo, 'wl_unwin', '1'); return $n;
}
/** One time (owner, 21 Nov): the Lineup also catches everybody who wrote since the day BEFORE yesterday 10:00 IST (it started with yesterday 10:00). The new people join through the normal enrolment; their timing is the same rule as everybody's: step 1 only when his last message is more than 24 h old. */
/** Owner, 21 Nov: "take everybody from the 15th" — one time: the Lineup catches every customer who wrote since 15 Nov 10:00 IST (before: 19 Nov 10:00). Those who already are in the Lineup stay as they are; the older ones start at step 1 now (their first step is due at once, the next ones follow by the 30-day gaps). Enrolment takes 3,000 people a round. */
function wln_since_15(PDO $pdo): bool
{
    if ((string)setting_get($pdo, 'wl_since_v3', '') === '1') return false; $c = wl_cfg($pdo); if ($c['started'] === '' || $c['since'] <= 0) return false;
    $to = wl_ist_at('2026-11-15', 10); setting_set($pdo, 'wl_since_v3', '1'); if ($c['since'] <= $to) return false;
    $c['since'] = $to; wl_cfg_put($pdo, $c); wa_log($pdo, 'engine', true, 'Lineup: catching everybody who wrote since ' . date('Y-m-d H:i', $to) . ' (15 Nov 10:00 IST)'); return true;
}
/** Owner, 21 Nov: "today take the 1st to the 14th as well" - one time: the Lineup also catches everybody who wrote since 1 Nov 10:00 IST (the enrolment takes 3,000 a round; the older ones start at step 1 now, like the 15th ones did). */
function wln_since_1(PDO $pdo): bool
{
    if ((string)setting_get($pdo, 'wl_since_v4', '') === '1') return false; $c = wl_cfg($pdo); if ($c['started'] === '' || $c['since'] <= 0) return false;
    $to = wl_ist_at('2026-11-01', 10); setting_set($pdo, 'wl_since_v4', '1'); if ($c['since'] <= $to) return false;
    $c['since'] = $to; wl_cfg_put($pdo, $c); wa_log($pdo, 'engine', true, 'Lineup: catching everybody who wrote since ' . date('Y-m-d H:i', $to) . ' (1 Nov 10:00 IST)'); return true;
}
function wln_since_back(PDO $pdo): bool
{
    if ((string)setting_get($pdo, 'wl_since_v2', '') === '1') return false; $c = wl_cfg($pdo); if ($c['started'] === '' || $c['since'] <= 0) return false;
    $c['since'] = wl_yesterday_start(time()) - 86400; wl_cfg_put($pdo, $c); setting_set($pdo, 'wl_since_v2', '1'); wa_log($pdo, 'engine', true, 'Lineup: catching everybody who wrote since ' . date('Y-m-d H:i', $c['since'])); return true;
}
/** One time: steps that were marked failed only because no number could send the message at that moment ("No number can send…") go back to planned, if the customer has not been sent anything since (so his step 1 is still his first). */
function wln_requeue_failed(PDO $pdo): int
{
    if ((string)setting_get($pdo, 'wl_requeue_v1', '') === '1') return 0;
    $n = $pdo->exec("UPDATE wa_line_plan SET status = 'planned', why = '' WHERE status = 'failed' AND why LIKE 'No number can send%' AND phone NOT IN (SELECT phone FROM (SELECT DISTINCT phone FROM wa_line_plan WHERE status = 'sent') s)");
    setting_set($pdo, 'wl_requeue_v1', '1'); return (int)$n;
}
/** The keys whose message is approved on at least 3 WhatsApp accounts (the shop's own messages are on 5-6; a lineup template that only one account took, one without any number, must never be picked: 40% of the step-1 sends waited for ever on those). */
function wln_wide_ok(PDO $pdo): array
{
    $ids = wln_eff_ids($pdo); $n = []; try { foreach ($pdo->query("SELECT tpl_id, SUM(UPPER(status) = 'APPROVED') ok FROM wa_tpl_waba GROUP BY tpl_id")->fetchAll() as $r) $n[(int)$r['tpl_id']] = (int)$r['ok']; } catch (Throwable $e) { }
    $o = []; foreach ($ids as $k => $id) if (($n[(int)$id] ?? 0) >= 3) $o[] = $k;
    $__pk = wl_pack(); $__pi = []; foreach ($o as $k) if (!empty($__pk[$k]['photo'])) $__pi[(int)$ids[$k]] = $k;
    if ($__pi) { try { $__u = []; foreach ($pdo->query("SELECT id, category FROM wa_templates WHERE id IN (" . implode(',', array_map('intval', array_keys($__pi))) . ")")->fetchAll() as $r) if (strtoupper((string)$r['category']) === 'UTILITY') $__u[(int)$r['id']] = 1; $o = array_values(array_filter($o, fn($k) => empty($__pk[$k]['photo']) || isset($__u[(int)$ids[$k]]))); } catch (Throwable $e) { $o = array_values(array_filter($o, fn($k) => empty($__pk[$k]['photo']))); } }   // a photo wording that Meta made MARKETING is never used by the lineup (it would cost 7x)
    return $o;
}
/** THE PRICE OF THIS CUSTOMER'S NEXT PRICE STEP, worked out from the shop's own price chart (setting ml_slab_chart: rows = total ml, columns = 7 / 6.5 / 6 / 5 / 4 / 3.5 / 3 %; a higher % is a HIGHER price).
 *  The quote is the 4 x 50 ml = 200 ml combo row. Start = the deepest column already quoted in his chat (never above 6.5%); every price step goes ONE column deeper than the one before (never higher than what he was told), the last column of the chart is the floor.
 *  Returns '' when there is no chart or no row (the plain message of the step goes then). */
function wln_price_text(PDO $pdo, string $phone, int $ml = 200): string
{
    $i = wln_price_info($pdo, $phone, $ml); if (!$i) return ''; $t = (string)$i['text'];
    /* 📅 owner 27 Nov 2026 (night): "the Lineup too" - in an occasion's days (and in Black Friday week) the price of the Lineup's price steps names it: "Christmas special: 4 x 50 ml ... sirf Rs 2,280". The price itself is the chart's, unchanged. These steps are marketing messages; the utility steps are not touched. */
    try { $oc = ''; if (!function_exists('wa_bf_on') && is_file(__DIR__ . '/wa_style.php')) require_once __DIR__ . '/wa_style.php'; if (function_exists('wa_bf_on') && wa_bf_on()) $oc = 'Black Friday';
        if ($oc === '') { if (!function_exists('wocc_active') && is_file(__DIR__ . '/wa_occasion.php')) require_once __DIR__ . '/wa_occasion.php'; if (function_exists('wocc_active')) { $a = wocc_active(); if ($a) $oc = (string)reset($a)['t']; } }
        if ($oc !== '') $t = $oc . ' special: ' . $t; } catch (Throwable $e) { }
    return $t;
}
/** [text, pct] of the next price step, or null (see wln_price_text). */
/** owner 28 Nov 2026 ("the offer by his ML"): the size he spoke of in the chat -> [qty, size, total ml] of the combo the price is given for: 20 ml = 8 x 20 (160 ml), 50 ml = 4 x 50 (200 ml), 100 ml = 2 x 100 (200 ml); his own "N x S ml" when the chart has that row; [4, 50, 200] when nothing is known. */
function wln_want_combo(PDO $pdo, string $phone, array $rows): array
{
    $def = [4, 50, 200]; if ((string)setting_get($pdo, 'wl_px_by_ml', '1') !== '1') return $def;
    try { if (!function_exists('wof_want') && is_file(__DIR__ . '/wa_offer.php')) require_once __DIR__ . '/wa_offer.php'; if (!function_exists('wof_want')) return $def;
        $f = date('Y-m-d H:i:s', time() - 30 * 86400); $in = []; $out = [];
        $q = $pdo->prepare("SELECT dir, body FROM wa_messages WHERE phone = ? AND mtype IN ('text','interactive','button') AND ts >= ? ORDER BY id DESC LIMIT 40"); $q->execute([$phone, $f]);
        foreach (array_reverse($q->fetchAll(PDO::FETCH_NUM)) as $r) { if ((string)$r[0] === 'in') $in[] = (string)$r[1]; else $out[] = (string)$r[1]; }
        [$qty, $size] = wof_want($in, []); if ($size < 20) return $def;   // only what HE wrote (our own quotes do not decide his size)
        $has = []; foreach ($rows as $r) if (!empty($r['p'])) $has[(int)($r['ml'] ?? 0)] = 1;
        if ($qty >= 1 && $qty * $size >= 100 && isset($has[$qty * $size])) return [$qty, $size, $qty * $size];
        foreach (([20 => [8, 10, 5], 30 => [5, 4, 10], 50 => [4, 3, 5], 100 => [2, 3]][$size] ?? []) as $n) if (isset($has[$n * $size])) return [$n, $size, $n * $size];
    } catch (Throwable $e) { }
    return $def;
}
function wln_price_info(PDO $pdo, string $phone, int $ml = 200): ?array
{
    $j = json_decode((string)setting_get($pdo, 'ml_slab_chart', ''), true); if (!is_array($j) || empty($j['cols']) || empty($j['rows'])) return null;
    $cols = array_values(array_map('floatval', (array)$j['cols'])); $cq = 4; $cs = 50; if ($ml === 200) { [$cq, $cs, $ml] = wln_want_combo($pdo, $phone, (array)$j['rows']); }   // owner 28 Nov: the combo of HIS size
    $row = null; foreach ((array)$j['rows'] as $r) if ((int)($r['ml'] ?? 0) === $ml) { $row = $r; break; } if (!$row || empty($row['p'])) return null;
    /* owner 2 Dec 2026: "the 24-hour offer and the price steps also go HALF a point down, reading the old chat: from the last price that went (the 10-minute offer or any other), 0.5% lower" - the ladder is the offer engine's (6.5 -> 6 -> 5.5 -> 5 ... -> 3 -> 2.8, prices from the chart's own line); the start is the deepest column already quoted in his chat, every earlier price step of the Lineup counts one column. Off: wo_half_steps = 0 (the old whole-column ladder below). */
    try { if ((string)setting_get($pdo, 'wo_half_steps', '1') !== '0') { if (!function_exists('wof_chart') && is_file(__DIR__ . '/wa_offer.php')) require_once __DIR__ . '/wa_offer.php';
        $ch2 = function_exists('wof_chart') ? wof_chart($pdo) : null;
        if ($ch2 && isset($ch2['rows'][$ml]) && count($ch2['rows'][$ml]) === count($ch2['cols'])) { $c2 = $ch2['cols']; $p2 = $ch2['rows'][$ml];
            $b2 = 0; $bd2 = 1e9; foreach ($c2 as $i => $cv) { $d = abs($cv - 7.0); if ($d < $bd2) { $bd2 = $d; $b2 = $i; } }
            $lv2 = function_exists('wof_level') ? wof_level($pdo, $phone, $ch2) : null; if ($lv2 !== null) foreach ($c2 as $i => $cv) if (abs($cv - $lv2) < 0.01) $b2 = max($b2, $i);
            $k2 = 0; try { $q2 = $pdo->prepare("SELECT COUNT(*) FROM wa_line_plan WHERE phone = ? AND status = 'sent' AND SUBSTR(tpl_key, 1, 6) = 'ln_px_' AND step >= 3"); $q2->execute([$phone]); $k2 = (int)$q2->fetchColumn(); } catch (Throwable $e) { }
            $i2 = min(count($c2) - 1, $b2 + 1 + $k2); $v2 = (int)($p2[$i2] ?? 0);
            if ($v2 > 0) return ['text' => $cq . ' x ' . $cs . ' ml (' . $ml . ' ml) combo sirf Rs ' . number_format($v2), 'pct' => (float)$c2[$i2]]; } } } catch (Throwable $e) { }
    $base = 0; $bb = 1e9; foreach ($cols as $i => $cv) { $d = abs($cv - 7.0); if ($d < $bb) { $bb = $d; $base = $i; } }   // owner, 21 Nov: the first price is the 7% column; the Lineup's price steps then go 6.5% (day 1 evening / night), 6% (next day), 5% (day 5-6), then the deeper columns - one column per price step
    if (function_exists('pc_chat_level')) { try { $lv = pc_chat_level($pdo, $phone); if (empty($lv['default'])) foreach ($cols as $i => $cv) if (abs($cv - (float)$lv['pct']) < 0.01) $base = max($base, $i); } catch (Throwable $e) { } }
    $k = 0; try { $q = $pdo->prepare("SELECT COUNT(*) FROM wa_line_plan WHERE phone = ? AND status = 'sent' AND SUBSTR(tpl_key, 1, 6) = 'ln_px_' AND step >= 3"); $q->execute([$phone]); $k = (int)$q->fetchColumn(); } catch (Throwable $e) { }
    $idx = min(count($cols) - 1, $base + 1 + $k); $v = (int)($row['p'][$idx] ?? 0); if ($v <= 0) return null;
    return ['text' => $cq . ' x ' . $cs . ' ml (' . $ml . ' ml) combo sirf Rs ' . number_format($v), 'pct' => (float)$cols[$idx]];
}
/** One time per customer (idempotent): the old seven-step ladder becomes the 30-day one. The planned steps keep their next time, every later step is re-timed by the new gaps and the missing steps 8-12 are added. 300 customers a round. */
function wln_ladder30(PDO $pdo): int
{
    if (wl_max_days($pdo) > 0) return 0;   // the short lineup has no later steps to add
    $q = $pdo->query("SELECT c.phone, c.topic FROM wa_line_cust c WHERE c.status = 'active' AND EXISTS (SELECT 1 FROM wa_line_plan p WHERE p.phone = c.phone AND p.status IN ('planned','sent')) AND NOT EXISTS (SELECT 1 FROM wa_line_plan p2 WHERE p2.phone = c.phone AND p2.step = 12) LIMIT 300"); $n = 0;
    $ins = $pdo->prepare("INSERT INTO wa_line_plan (phone, topic, step, tpl_key, due_at) VALUES (?, ?, ?, ?, ?)"); $upd = $pdo->prepare("UPDATE wa_line_plan SET due_at = ? WHERE id = ?");
    foreach ($q->fetchAll() as $c) {
        $ph = (string)$c['phone']; $rows = $pdo->prepare("SELECT id, step, status, due_at, sent_at FROM wa_line_plan WHERE phone = ? AND status IN ('planned','sent') ORDER BY step"); $rows->execute([$ph]); $all = $rows->fetchAll();
        $have = []; foreach ($all as $r) $have[(int)$r['step']] = $r; $ref = null; foreach ($all as $r) if ($r['status'] === 'planned') { $ref = $r; break; }
        if ($ref) { $t0 = (int)strtotime((string)$ref['due_at']); $s0 = (int)$ref['step']; } else { $ls = null; foreach ($all as $r) if ($r['status'] === 'sent') $ls = $r; if (!$ls) continue; $t0 = (int)strtotime((string)$ls['sent_at']); $s0 = (int)$ls['step']; }
        for ($s = $s0 + ($ref ? 1 : 1); $s <= wl_steps(); $s++) { $due = date('Y-m-d H:i:s', $t0 + wl_gap_sum($s0, $s) * 86400);
            if (isset($have[$s])) { if ($have[$s]['status'] === 'planned') $upd->execute([$due, $have[$s]['id']]); } else $ins->execute([$ph, (string)$c['topic'], $s, wl_key((string)$c['topic'], $s), $due]); }
        $n++;
    }
    return $n;
}
/** 🧵 For the campaign cards: how many people each campaign SENT TO (last 30 days only) are in the 30-Day Lineup now. Worked out in PHP from the Lineup's own phone list (no slow join), kept 10 minutes in a setting, 8 campaigns per call; {campaign id => n}. */
function wl_camp_lineup_counts(PDO $pdo, array $ids): array
{
    $ids = array_values(array_filter(array_map('intval', $ids))); if (!$ids) return [];
    $cache = json_decode((string)setting_get($pdo, 'wl_camp_lineup', ''), true); if (!is_array($cache)) $cache = [];
    $out = []; $todo = []; foreach ($ids as $id) { $c = $cache[(string)$id] ?? null; if (is_array($c) && (int)($c['at'] ?? 0) > time() - 600) $out[$id] = (int)$c['n']; else $todo[] = $id; }
    if ($todo) {
        $set = []; try { foreach ($pdo->query("SELECT phone FROM wa_line_cust WHERE status IN ('active', 'replied')")->fetchAll(PDO::FETCH_COLUMN) as $ph) $set[(string)$ph] = 1; } catch (Throwable $e) { return $out; }
        $from = date('Y-m-d H:i:s', time() - 30 * 86400); $done = 0;
        foreach ($todo as $id) { if ($done >= 8) { $out[$id] = (int)($cache[(string)$id]['n'] ?? 0); continue; } $done++;
            try { $q = $pdo->prepare("SELECT phone FROM wa_camp_items WHERE camp_id = ? AND status = 'sent' AND sent_at >= ? LIMIT 60000"); $q->execute([$id, $from]); $n = 0; foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $ph) if (isset($set[(string)$ph])) $n++; } catch (Throwable $e) { $n = 0; }
            $out[$id] = $n; $cache[(string)$id] = ['n' => $n, 'at' => time()]; }
        if (count($cache) > 300) $cache = array_slice($cache, -150, null, true); setting_set($pdo, 'wl_camp_lineup', json_encode($cache));
    }
    return $out;
}
/** The plan as the owner reads it: how many customers have each step still to go, on which day of the ladder it goes, and how many go on each calendar day (IST) for the next 31 days. */
function wl_calendar(PDO $pdo): array
{
    $o = ['steps' => [], 'days' => [], 'total' => 0]; $d = wl_days();
    try { foreach ($pdo->query("SELECT p.step, COUNT(*) n FROM wa_line_plan p JOIN wa_line_cust c ON c.phone = p.phone WHERE p.status = 'planned' AND c.status = 'active' GROUP BY p.step ORDER BY p.step")->fetchAll() as $r) { $o['steps'][] = ['step' => (int)$r['step'], 'day' => $d[(int)$r['step']] ?? 0, 'n' => (int)$r['n']]; $o['total'] += (int)$r['n']; } } catch (Throwable $e) { }
    try { foreach ($pdo->query("SELECT DATE(due_at) d, COUNT(*) n FROM wa_line_plan p JOIN wa_line_cust c ON c.phone = p.phone WHERE p.status = 'planned' AND c.status = 'active' GROUP BY DATE(due_at) ORDER BY d LIMIT 40")->fetchAll() as $r) $o['days'][] = ['date' => (string)$r['d'], 'n' => (int)$r['n']]; } catch (Throwable $e) { }
    return $o;
}
/** Send one Lineup message through whatever sender exists (the campaign engine, or the stub of the tests). [ok, reason, number id, wamid]. */
function wln_send_any(PDO $pdo, array $c, int $tid, string $v2 = ''): array
{
    $res = function_exists('wa_camp_ctx') ? wln_send($pdo, $c, ['tpl_id' => $tid, 'number_id' => 0, 'v2' => $v2]) : wd_send($pdo, $c, ['tpl_id' => $tid, 'number_id' => 0]);
    /* owner 27 Nov 2026: a message Meta PAUSED for low quality (132015) is not tried again for 6 hours by any rescue (the same list Module B keeps); the rescues tried it for every customer and each refusal counted as a failure */
    if (empty($res[0]) && preg_match('/\b132015\b|low quality/i', (string)($res[1] ?? '')) && !preg_match('/bot messages are paused/i', (string)($res[1] ?? ''))) {   /* 27 Nov 16:00: the word "paused" alone also matched "Bot messages are paused for this customer", which took two good new messages out for 6 hours */ try { $pp = json_decode((string)setting_get($pdo, 'wa_ru_tpl_pause', ''), true); $pp = is_array($pp) ? $pp : []; if ((int)($pp[$tid] ?? 0) < time()) { $pp[$tid] = time() + 6 * 3600; setting_set($pdo, 'wa_ru_tpl_pause', json_encode($pp)); } } catch (Throwable $e) { } }
    return $res;
}
/** THE UTILITY TWIN (owner, 21 Nov: "not one message may fail — if it fails as marketing, send it again as utility on the spot, within one hour"): the utility messages that can say the same thing as this step —
 *  the lineup's own wordings of the step (made as utility) and the shop's utility message #386 — that Meta still counts as UTILITY, are not the message that failed and were not sent to him yet. [[template id, key]]. */
function wln_twins(PDO $pdo, string $phone, string $topic, int $step, int $failedTid): array
{
    $own = wl_tpl_ids($pdo); $cand = []; foreach (wl_variants(wl_key($topic, $step)) as $k) if (!empty($own[$k]) && empty(wl_pack()[$k]['cat'])) $cand[(int)$own[$k]] = $k;
    $win = []; try { $__sc = json_decode((string)setting_get($pdo, 'wl_scores', ''), true); if (is_array($__sc)) { uasort($__sc, function ($x, $y) { return (float)($y[1] ?? 0) <=> (float)($x[1] ?? 0); }); foreach ($__sc as $__k => $__v) { if (!is_array($__v) || count($win) >= 4) continue; if ((int)($__v[0] ?? 0) >= 400 && (float)($__v[1] ?? 0) >= 0.01 && $__k !== 'ln_util_pool' && !empty($own[$__k]) && empty(wl_pack()[$__k]['cat'])) $win[(int)$own[$__k]] = (string)$__k; } } } catch (Throwable $e) { }
    $cand = $win + $cand;   // owner 22 Nov: the wordings with the best reply rate (reorder / price / size: ~2% vs 0.17% of the shop's old utility pool) come FIRST in a rescue; the pool is the last resort
    foreach (wln_existing_map() as $k => $id) if ((int)$id === 386) { $cand[386] = $k; break; } if (!isset($cand[386])) $cand[386] = 'ln_util_386';
    if (function_exists('wa_util_pool_usable')) { try { /* owner 24 Nov: the pool was rebuilt (dozens of queries) for EVERY rescued message, rescue made ~240 an hour; now once in 90 s per process */ static $__pool = null, $__pool_at = 0; if ($__pool === null || time() - $__pool_at > 90) { $__pool = wa_util_pool_usable($pdo); $__pool_at = time(); } foreach ($__pool as $t0) { $pid = (int)($t0['id'] ?? 0); if ($pid > 0 && (int)($t0['nvars'] ?? 0) <= 1 && (string)($t0['pool_kind'] ?? 'open') === 'open' && !isset($cand[$pid])) $cand[$pid] = 'ln_util_pool'; } } catch (Throwable $e) { } }   // the shop's own older utility follow-ups (name only, approved, not made marketing) when the lineup's own ones are not enough
    foreach (wl_pack() as $__rk => $__rm) if (!empty($__rm['rescue']) && !empty($own[$__rk])) $cand[(int)$own[$__rk]] = $__rk;   // the eight own rescue wordings (utility, refer to his request)
    /* owner 5 Dec 2026 (23:10): Meta paused #18904 / #18909 / #3904 / #3908 on every account and the rescue stopped (no other candidate for people who never ordered). Their approved sister messages were never used (rescued_ever = 0): #18907 and #18906 are the same wording as #18909 / #18904, #4597 / #3383 are enquiry follow-ups. Setting wln_extra_tpls (comma list) - they join every rescue, paused ones are skipped by the rotation below. */
    try { foreach (array_filter(array_map('intval', explode(',', (string)setting_get($pdo, 'wln_extra_tpls', '18907,18906,4597,3383,11501,11500,11499,11497,11494,11492,10973,10968,10965,10745,10736,18939')))) as $__xi) if (!isset($cand[$__xi])) $cand[$__xi] = 'ln_extra'; } catch (Throwable $e) { }
    unset($cand[$failedTid]); if (!$cand) return [];
    $util = []; try { foreach ($pdo->query("SELECT id, category FROM wa_templates WHERE id IN (" . implode(',', array_map('intval', array_keys($cand))) . ")")->fetchAll() as $r) if (strtoupper((string)$r['category']) === 'UTILITY') $util[(int)$r['id']] = 1; } catch (Throwable $e) { return []; }
    /* 🔥 the topic wordings (ln_hot_*) only once Meta approved them somewhere: the rescue does not try ten waiting messages before a usable one */
    $__hid = []; foreach ($cand as $__id => $__k) if (strpos((string)$__k, 'ln_hot_') === 0) $__hid[] = (int)$__id;
    if ($__hid) { try { $__ap = []; foreach ($pdo->query("SELECT DISTINCT tpl_id FROM wa_tpl_waba WHERE status = 'APPROVED' AND tpl_id IN (" . implode(',', $__hid) . ")")->fetchAll(PDO::FETCH_COLUMN) as $__x) $__ap[(int)$__x] = 1; foreach ($__hid as $__x) if (!isset($__ap[$__x])) unset($util[$__x]); } catch (Throwable $e) { foreach ($__hid as $__x) unset($util[$__x]); } }
    $got = []; try { $q = $pdo->prepare("SELECT tpl_id FROM wa_line_plan WHERE phone = ? AND status = 'sent'"); $q->execute([$phone]); foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $t) $got[(int)$t] = 1; } catch (Throwable $e) { }
    $o = []; foreach ($cand as $id => $k) if (isset($util[$id]) && !isset($got[$id])) $o[] = [(int)$id, (string)$k];
    /* owner 25 Nov 2026: a rescue is never a basic customer-care message (the After-Order rescue sent #3055 1,541 times), and the exciting ones come first */
    try { if ($o && (string)setting_get($pdo, 'wa_block_dull', '1') !== '0') { if (!function_exists('wa_rs_dull') && is_file(__DIR__ . '/wa_restyle.php')) require_once __DIR__ . '/wa_restyle.php';
        if (function_exists('wa_rs_dull')) { $bd = []; foreach ($pdo->query("SELECT id, name, body FROM wa_templates WHERE id IN (" . implode(',', array_map(function ($x) { return (int)$x[0]; }, $o)) . ")")->fetchAll(PDO::FETCH_NUM) as $r) $bd[(int)$r[0]] = [(string)$r[1], (string)$r[2]];
            $good = []; $first = []; foreach ($o as $x) { $b = $bd[(int)$x[0]] ?? null; if ($b && wa_rs_dull($b[1])) continue; if ($b && preg_match('/(_ex_|^tmph_hm_|^rs\d+_|_tw[0-9a-f]+$|^tmph_ord_)/', $b[0])) $first[] = $x; else $good[] = $x; } $o = array_merge($first, $good); } } } catch (Throwable $e) { }
    /* owner 27 Nov 2026: "5-6 utility messages in turn in every rescue". The first message of the list went to everybody, so one message carried the whole load and Meta paused it (132015); now the paused ones are left out and each customer starts at his own place in the list, so the load is shared by all the usable messages */
    try { if ($o && (string)setting_get($pdo, 'wln_order_first', '1') !== '0') $o = wln_twins_order($pdo, $phone, $o); } catch (Throwable $e) { }   // 🛒 owner 4 Dec 2026: order-centric choice (below)
    try { if (count($o) > 1 && (string)setting_get($pdo, 'wln_rotate', '1') !== '0') { $pp = json_decode((string)setting_get($pdo, 'wa_ru_tpl_pause', ''), true); if (is_array($pp)) { $o2 = array_values(array_filter($o, function ($x) use ($pp) { return (int)($pp[(int)$x[0]] ?? 0) < time(); })); if ($o2) $o = $o2; }
        $n = min(count($o), wln_never_replied($pdo, $phone) ? 3 : 5); if ($n > 1) { $st = abs(crc32($phone . date('Ymd'))) % $n; $top = array_slice($o, 0, $n); $o = array_merge(array_slice($top, $st), array_slice($top, 0, $st), array_slice($o, $n)); } } } catch (Throwable $e) { }   // the load is shared by the 5 best (not by all: the order-centric order stays)
    return $o;
}
/** 🛒 owner 4 Dec 2026 ("the utility choice must be ORDER-centric; no message that has nothing to do with an order"): the utility messages of a rescue, re-ordered -
 *  a customer who never ordered gets no feedback / experience / star-rating message at all (only enquiry, size, price, order wordings); one who ordered gets the
 *  reorder wordings first, then the rest, the feedback ones last; inside each group the best ORDERS + ANSWERS per delivered message of the last rescues come first (wln_util_scores). */
/** 🛒 owner 4 Dec 2026 ("the ones who ordered must get the REORDER utility messages - we have them"): the shop's approved UTILITY refill / reorder messages ask about
 *  "{{2}}" = the perfume he ordered ("Aapne {{2}} ka order kiya tha ... ek mahina ho gaya"). The rescue could fill only the name, so they were never used. This returns
 *  [[template id, perfume]] for a customer whose last order is 20+ days old and whose perfume is known (WhatsApp order lines, website order notes); [] otherwise.
 *  Only the refill wordings that speak of a PAST order are used. Setting wln_reorder = 0 turns it off. */
function wln_last_perfume(PDO $pdo, string $phone): array
{
    $k = substr(preg_replace('/\D+/', '', $phone), -10); if (strlen($k) < 10) return ['', ''];
    $best = ['', '']; $put = function (string $p, string $at) use (&$best) { $p = trim(preg_replace('/\s+/u', ' ', $p)); if ($p !== '' && $at > $best[1]) $best = [mb_substr($p, 0, 50), $at]; };
    try { $q = $pdo->prepare("SELECT lines_json, COALESCE(confirmed_at, created_at) FROM wmo_order WHERE phone LIKE ? AND status = 'confirmed' ORDER BY id DESC LIMIT 1"); $q->execute(['%' . $k]); $r = $q->fetch(PDO::FETCH_NUM);
        if ($r) { $ls = json_decode((string)$r[0], true); if (is_array($ls) && !empty($ls[0])) { $x = $ls[0]; $nm = trim(preg_replace('/\s*\|.*$/u', '', (string)($x['short'] ?? $x['title'] ?? ''))); $nm = trim(preg_replace('/\s*-\s*(DG|LG|WH)\b.*$/u', '', $nm)); $put($nm . (!empty($x['label']) ? ' ' . $x['label'] : ''), (string)$r[1]); } } } catch (Throwable $e) { }
    try { $q = $pdo->prepare("SELECT remarks, order_date FROM manual_orders WHERE phone LIKE ? AND remarks LIKE '%×%' ORDER BY order_date DESC LIMIT 1"); $q->execute(['%' . $k]); $r = $q->fetch(PDO::FETCH_NUM);
        if ($r && preg_match('/\d+\s*×\s*([^,·]+?\d+\s*ml)/iu', (string)$r[0], $m)) $put($m[1], (string)$r[1]); } catch (Throwable $e) { }
    /* 4 Dec 2026: most buyers in the utility queue are only in the shop's customer list (wa_cust: orders, last order) with no perfume name on record - they get the word "perfume" ("Aapne perfume liya tha") */
    if ($best[0] === '' && (string)setting_get($pdo, 'wln_reorder_any', '1') !== '0') { try { $q = $pdo->prepare("SELECT last_order FROM wa_cust WHERE phone = ? AND n > 0 AND last_order IS NOT NULL"); $q->execute([$k]); $lo = (string)$q->fetchColumn(); if ($lo !== '') $best = ['perfume', $lo]; } catch (Throwable $e) { } }
    return $best;
}
function wln_reorder_pick(PDO $pdo, string $phone): array
{
    if ((string)setting_get($pdo, 'wln_reorder', '1') === '0') return [];
    [$pf, $at] = wln_last_perfume($pdo, $phone); if ($pf === '' || $at === '' || strtotime($at) > time() - 20 * 86400) return [];
    static $ids = null, $at0 = 0; if ($ids === null || time() - $at0 > 300) { $ids = []; $at0 = time();
        try { foreach ($pdo->query("SELECT t.id, t.body FROM wa_templates t WHERE t.category = 'UTILITY' AND t.name REGEXP 'refill|reorder' AND EXISTS (SELECT 1 FROM wa_tpl_waba w WHERE w.tpl_id = t.id AND w.status = 'APPROVED')")->fetchAll(PDO::FETCH_NUM) as $r) {
            $b = (string)$r[1]; preg_match_all('/\{\{(\d+)\}\}/', $b, $mm); $vs = array_unique($mm[1]); sort($vs);
            if ($vs === ['1', '2'] && preg_match('/(mahina|kiya tha|liya tha|pehle ka|કર્યો હતો|लिया था|किया था)/u', $b)) $ids[] = (int)$r[0]; } } catch (Throwable $e) { } }
    if (!$ids) return [];
    $pp = json_decode((string)setting_get($pdo, 'wa_ru_tpl_pause', ''), true); $pp = is_array($pp) ? $pp : [];
    $ok = array_values(array_filter($ids, function ($i) use ($pp) { return (int)($pp[$i] ?? 0) < time(); })); if (!$ok) return [];
    $got = []; try { $q = $pdo->prepare("SELECT tpl_id FROM wa_arsc WHERE phone = ? AND ok = 1"); $q->execute([$phone]); foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $t) $got[(int)$t] = 1; } catch (Throwable $e) { }
    $ok = array_values(array_filter($ok, function ($i) use ($got) { return !isset($got[$i]); })); if (!$ok) return [];
    $st = abs(crc32($phone)) % count($ok); $ok = array_merge(array_slice($ok, $st), array_slice($ok, 0, $st));
    return array_map(function ($i) use ($pf) { return [$i, $pf]; }, array_slice($ok, 0, 3));
}
/** 🛒 owner 5 Dec 2026 ("utility rescue must reach 7,000 an hour"): the shop has ~1,300 approved UTILITY enquiry follow-ups ("Aapne {{2}} ke bare me poocha tha") that no rescue used - they need the perfume he asked about. Returns [[template id, perfume]] (3 at most, each customer starts at his own place) for a customer whose enquiry perfume is known;
 *  only messages with exactly the blanks (name, perfume), approved UTILITY, not paused, not sent to him before. Setting wln_enq_pick = 0 turns it off. */
function wln_enquiry_pick(PDO $pdo, string $phone): array
{
    if ((string)setting_get($pdo, 'wln_enq_pick', '1') === '0') return [];
    $pf = ''; try { if (function_exists('wa_camp_lazy') ? wa_camp_lazy('wa_prod_last_asked', 'wa_prod.php') : function_exists('wa_prod_last_asked')) $pf = trim((string)wa_prod_last_asked($pdo, $phone)); } catch (Throwable $e) { }
    if ($pf === '') return [];
    static $ids = null, $at0 = 0; if ($ids === null || time() - $at0 > 300) { $ids = []; $at0 = time();
        try { foreach ($pdo->query("SELECT t.id, t.body, t.examples FROM wa_templates t WHERE t.category = 'UTILITY' AND t.name REGEXP '^util_(perfume_)?enquiry|^util_order_enquiry' AND EXISTS (SELECT 1 FROM wa_tpl_waba w WHERE w.tpl_id = t.id AND w.status = 'APPROVED') ORDER BY t.id DESC LIMIT 400")->fetchAll(PDO::FETCH_NUM) as $r) {
            $b = (string)$r[1]; preg_match_all('/\{\{(\d+)\}\}/', $b, $mm); $vs = array_unique($mm[1]); sort($vs); if ($vs !== ['1', '2']) continue;
            $x = json_decode((string)$r[2], true); $lb = is_array($x) ? array_map('strtolower', array_map('strval', (array)($x['labels'] ?? []))) : []; if ($lb !== ['name', 'perfume']) continue; $ids[] = (int)$r[0]; } } catch (Throwable $e) { } }
    if (!$ids) return [];
    $pp = json_decode((string)setting_get($pdo, 'wa_ru_tpl_pause', ''), true); $pp = is_array($pp) ? $pp : [];
    $ok = array_values(array_filter($ids, function ($i) use ($pp) { return (int)($pp[$i] ?? 0) < time(); })); if (!$ok) return [];
    $st = abs(crc32($phone . date('Ymd'))) % count($ok); $ok = array_merge(array_slice($ok, $st), array_slice($ok, 0, $st)); $ok = array_slice($ok, 0, 6);
    $got = []; try { $q = $pdo->prepare("SELECT tpl_id FROM wa_arsc WHERE phone = ? AND ok = 1"); $q->execute([$phone]); foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $t) $got[(int)$t] = 1; } catch (Throwable $e) { }
    $ok = array_values(array_filter($ok, function ($i) use ($got) { return !isset($got[$i]); }));
    return array_map(function ($i) use ($pf) { return [$i, mb_substr($pf, 0, 50)]; }, array_slice($ok, 0, 3));
}
/** true = this customer never wrote a single message to us (setting wln_never_best = 0: off). */
function wln_never_replied(PDO $pdo, string $phone): bool
{
    if ((string)setting_get($pdo, 'wln_never_best', '1') === '0') return false;
    try { $q = $pdo->prepare("SELECT 1 FROM wa_messages WHERE phone = ? AND dir = 'in' LIMIT 1"); $q->execute([$phone]); return !$q->fetchColumn(); } catch (Throwable $e) { return false; }
}
/** template id => [delivered, answered, ordered] of the rescue messages (wln_util_scores keeps them) */
function wln_util_counts(PDO $pdo): array
{
    static $v = null; if ($v !== null) return $v; wln_util_scores($pdo);
    $j = json_decode((string)setting_get($pdo, 'wa_util_score', ''), true); $v = []; foreach ((array)($j['n'] ?? []) as $k => $x) if (is_array($x)) $v[(int)$k] = array_map('intval', $x); return $v;
}
function wln_twins_order(PDO $pdo, string $phone, array $o): array
{
    $ids = array_map(function ($x) { return (int)$x[0]; }, $o); if (!$ids) return $o; $tx = [];
    foreach ($pdo->query("SELECT id, name, body FROM wa_templates WHERE id IN (" . implode(',', $ids) . ")")->fetchAll(PDO::FETCH_NUM) as $r) $tx[(int)$r[0]] = mb_strtolower((string)$r[1] . ' ' . (string)$r[2]);
    $fb = '/(feedback|_fb_|_fb\b|experience|_exp|anubhav|review|\bstars?\b|rating|_rate\d|kitne st|shopping ka|kaisa raha|kaisi lagi)/u';
    $re = '/(reorder|re-order|dobara|phir se|fir se|again|refill|khatam|_reord|_ro_)/u';
    $buyer = function_exists('wa_cust_has_order') && wa_cust_has_order($pdo, $phone);
    $sc = wln_util_scores($pdo); $mid = $sc ? array_sum($sc) / count($sc) : 0.0;
    /* 🔥 owner 4 Dec 2026: the topic utility wordings (ln_hot_*: name, season, stock clearance, price down, emojis, order / list / offer buttons) come FIRST - right after the reorder ones for a buyer;
       among them each customer gets his own order (so all ten are used, not the same one for everybody). Setting wln_hot_first = 0: they are ranked like the others */
    $hf = (string)setting_get($pdo, 'wln_hot_first', '1') !== '0'; $ds = date('Ymd');
    $g = []; foreach ($o as $x) { $t = $tx[(int)$x[0]] ?? ''; $isFb = (bool)preg_match($fb, $t); $hot = $hf && strpos((string)$x[1], 'ln_hot_') === 0;
        if (!$hot && !$buyer && preg_match($re, $t)) continue;   // never ordered: no "order again" message. owner 6 Dec 2026: the feedback-type utility ("Share feedback" + the offer after the reply) is the message Meta keeps as utility: it is allowed for everybody, after the enquiry wordings (6 Dec 14:30: all 6 enquiry wordings were Meta-paused and the rescue fell from 7,000 to 300 an hour)
        $tier = $buyer ? ($hot ? 1 : (preg_match($re, $t) ? 0 : ($isFb ? 3 : 2))) : ($hot ? 0 : ($isFb ? 2 : 1)); $g[] = [$tier, -(float)($sc[(int)$x[0]] ?? $mid), $x, $hot ? abs(crc32($phone . $ds . $x[0])) : 0]; }
    if (!$g) return $o;   // nothing order-related left: the old list (never no rescue at all)
    /* owner 4 Dec 2026: "a customer who NEVER replied gets our standard best message - the one that brings the most orders". Rank by orders per message delivered first (then the old reply + order score) */
    if (wln_never_replied($pdo, $phone)) { $nn = wln_util_counts($pdo); foreach ($g as &$__y) { $__c = $nn[(int)$__y[2][0]] ?? null; $__y[1] = [$__c ? -((float)$__c[2] / max(1, (int)$__c[0])) : 0.0, $__y[1]]; } unset($__y); }
    usort($g, function ($a, $b) { return [$a[0], $a[1], $a[3]] <=> [$b[0], $b[1], $b[3]]; });
    return array_map(function ($y) { return $y[2]; }, $g);
}
/** 🛒 Score of each utility message of the rescues: (answers in 24 h + 25 x orders in 48 h) per delivered message, from the last 30,000 rescue messages (wa_arsc).
 *  Worked out by a command-line run at most once in 6 hours (lock), kept in the setting wa_util_score {at, s: {template id: score}}; messages with fewer than 200 delivered get no score (= the middle). */
function wln_util_scores(PDO $pdo): array
{
    static $v = null; if ($v !== null) return $v;
    $j = json_decode((string)setting_get($pdo, 'wa_util_score', ''), true); $v = is_array($j) && is_array($j['s'] ?? null) ? array_map('floatval', $j['s']) : [];
    if (PHP_SAPI !== 'cli' || (is_array($j) && (int)($j['at'] ?? 0) > time() - 6 * 3600) || !function_exists('wa_lock') || !wa_lock($pdo, 'utscore', 1800)) return $v;
    try {
        $t0 = microtime(true); $k10 = function ($p) { return substr(preg_replace('/\D+/', '', (string)$p), -10); };
        $rows = $pdo->query("SELECT phone, at, tpl_id, wamid FROM wa_arsc WHERE ok = 1 AND tpl_id > 0 ORDER BY at DESC LIMIT 30000")->fetchAll(PDO::FETCH_ASSOC); if (!$rows) return $v;
        $from = (string)end($rows)['at']; $wm = []; $ph = [];
        foreach ($rows as $r) { if ((string)$r['wamid'] !== '') $wm[(string)$r['wamid']] = ''; $ph[(string)$r['phone']] = 1; }
        foreach (array_chunk(array_keys($wm), 800) as $ch) { $q = $pdo->prepare("SELECT wamid, status FROM wa_messages WHERE wamid IN (" . implode(',', array_fill(0, count($ch), '?')) . ")"); $q->execute($ch); foreach ($q->fetchAll(PDO::FETCH_NUM) as $x) $wm[(string)$x[0]] = (string)$x[1]; if (microtime(true) - $t0 > 25) return $v; }
        $in = []; foreach (array_chunk(array_keys($ph), 800) as $ch) { $q = $pdo->prepare("SELECT phone, ts FROM wa_messages WHERE dir = 'in' AND ts >= ? AND phone IN (" . implode(',', array_fill(0, count($ch), '?')) . ")"); $q->execute(array_merge([$from], $ch)); foreach ($q->fetchAll(PDO::FETCH_NUM) as $x) $in[(string)$x[0]][] = (string)$x[1]; if (microtime(true) - $t0 > 40) return $v; }
        $ord = []; try { $q = $pdo->prepare("SELECT phone, order_date FROM manual_orders WHERE order_date >= ? AND phone IS NOT NULL AND phone <> ''"); $q->execute([$from]); foreach ($q->fetchAll(PDO::FETCH_NUM) as $x) $ord[$k10($x[0])][] = (string)$x[1]; } catch (Throwable $e) { }
        try { $q = $pdo->prepare("SELECT phone, created_at FROM shop_orders WHERE created_at >= ? AND phone IS NOT NULL AND phone <> ''"); $q->execute([$from]); foreach ($q->fetchAll(PDO::FETCH_NUM) as $x) $ord[$k10($x[0])][] = (string)$x[1]; } catch (Throwable $e) { }
        $hit = function ($list, $a, $b) { foreach ((array)$list as $x) if ($x > $a && $x <= $b) return true; return false; };
        $T = []; foreach ($rows as $r) { $st = $wm[(string)$r['wamid']] ?? ''; if ($st !== 'delivered' && $st !== 'read') continue; $tid = (int)$r['tpl_id']; $a = (string)$r['at']; $ts = (int)strtotime($a);
            $T[$tid]['d'] = ($T[$tid]['d'] ?? 0) + 1; if ($hit($in[(string)$r['phone']] ?? [], $a, date('Y-m-d H:i:s', $ts + 86400))) $T[$tid]['a'] = ($T[$tid]['a'] ?? 0) + 1; if ($hit($ord[$k10($r['phone'])] ?? [], $a, date('Y-m-d H:i:s', $ts + 7 * 86400))) $T[$tid]['o'] = ($T[$tid]['o'] ?? 0) + 1; }
        $S = []; $N = []; foreach ($T as $tid => $x) if ($x['d'] >= 200) { $S[$tid] = round((($x['a'] ?? 0) + 25 * ($x['o'] ?? 0)) / $x['d'], 5); $N[$tid] = [$x['d'], $x['a'] ?? 0, $x['o'] ?? 0]; }
        setting_set($pdo, 'wa_util_score', json_encode(['at' => time(), 'from' => $from, 's' => $S, 'n' => $N])); $v = $S;
    } catch (Throwable $e) { }
    return $v;
}
/** How much of what we sent a customer he actually OPENED: [messages sent, messages read]. A customer who never opened 3+ messages does not get the paid (marketing) price steps — the plain utility message goes instead (cheaper, and it protects the numbers' quality); one who read but did not answer gets the price step. */
function wln_engagement(PDO $pdo, string $phone): array
{
    try { $q = $pdo->prepare("SELECT wamid FROM wa_line_plan WHERE phone = ? AND status = 'sent' AND wamid <> '' ORDER BY id DESC LIMIT 20"); $q->execute([$phone]); $w = $q->fetchAll(PDO::FETCH_COLUMN); if (!$w) return [0, 0];
        $in = implode(',', array_fill(0, count($w), '?')); $r = $pdo->prepare("SELECT COUNT(*) FROM wa_messages WHERE wamid IN ($in) AND status = 'read'"); $r->execute($w); return [count($w), (int)$r->fetchColumn()]; } catch (Throwable $e) { return [0, 0]; }
}
/** Marketing-only blocks (Meta: too many marketing messages to this customer / he stopped marketing / marketing holdback). Utility is not held by them. */
function wln_mkt_codes(): array { return [131049, 131050, 130472]; }
require_once __DIR__ . '/wa_rate.php';   // the hourly speed limit with a ladder (owner, 23 Nov night)
function wln_resc_ladder(): array { return [1000, 1500, 2000, 2500, 3000, 3500, 4000]; }
/** Failure share of the latest 400 rescue sends: [delivered or read, failed]. */
function wln_resc_stats(PDO $pdo): array { try { $r = $pdo->query("SELECT SUM(m.status IN ('delivered','read')), SUM(m.status = 'failed') FROM (SELECT wamid FROM wa_line_plan WHERE status = 'sent' AND why LIKE 'utility rescue%' AND wamid <> '' ORDER BY id DESC LIMIT 400) l JOIN wa_messages m ON (m.wamid COLLATE utf8mb4_unicode_ci) = (l.wamid COLLATE utf8mb4_unicode_ci)")->fetch(PDO::FETCH_NUM); return [(int)($r[0] ?? 0), (int)($r[1] ?? 0)]; } catch (Throwable $e) { return [0, 0]; } }
/** THE RESCUE: a Lineup message whose delivery receipt says FAILED for a marketing-only reason is sent again at once as its utility twin (one rescue per message; not if he wrote since, ordered or opted out).
 *  The rescue is a row of its own (status sent, why 'utility rescue'), so it is counted — and its receipt counts as delivered — like any other message. 40 a round, receipts of the last 3 hours. Returns the number of rescues sent. */
function wln_rescue(PDO $pdo, int $now = 0, int $cap = 150, int $budget = 20, int $k = 0): int   // owner 23 Nov (night): several rescuers at the same time (a row is claimed with one UPDATE before it is sent), a bigger budget; owner 22 Nov: 40 a round / 3 hours rescued only 3,960 of 13,790 failed sends: now 150 a round, receipts of the last 24 hours, 20 s budget
{
    $now = $now ?: time(); $in = implode(',', wln_mkt_codes()); $n = 0; $__t0 = microtime(true);
    // owner, 23 Nov night: not faster than the hourly limit (ladder 1,000 ... 4,000, starts at 1,000); once an hour the failure share of the latest rescues moves it one step
    try { if (wrt_due($pdo, 'resc')) { [$__ok, $__fl] = wln_resc_stats($pdo); wrt_adapt($pdo, 'resc', wln_resc_ladder(), 0, $__ok, $__fl, 8.0, 15.0); } $__room = wrt_room($pdo, 'resc', wln_resc_ladder(), 0, 4); } catch (Throwable $e) { $__room = $cap; }
    if ($__room <= 0) return 0; $cap = min($cap, $__room);
    // once a day: the sends that were marked 'no utility message left / could go' (the pool had 4 wordings) get another try now that the pool is bigger (owner 22 Nov: every blocked message must go out as utility)
    try { if (setting_get($pdo, 'wl_rescue_reopen', '') !== date('Y-m-d', $now)) { setting_set($pdo, 'wl_rescue_reopen', date('Y-m-d', $now)); $pdo->prepare("UPDATE wa_line_plan SET why = '' WHERE status = 'sent' AND (why LIKE 'rescue: no utility message%' OR why = 'rescue: working') AND sent_at >= ?")->execute([date('Y-m-d H:i:s', $now - 36 * 3600)]); } } catch (Throwable $e) { }
    // (no JOIN on the wamids: the two tables have different collations — that threw an error and nothing was rescued; the receipts are read with a bound list instead)
    // (the FAILED receipts are read first, newest first, then their plan rows by a bound wamid list — before, the 4,000 oldest sent rows of the last 3 hours were read and the newer failures were never seen once more than 4,000 had gone)
    $__idleF = rtrim(sys_get_temp_dir(), '/') . '/hrms_wln_resc_idle_' . substr(md5(__DIR__), 0, 6); if ((float)@file_get_contents($__idleF) > microtime(true)) return 0;   // the last look found NOTHING to rescue: nobody looks again for 20 s (every rescuer re-read 1,500 receipts and 400-row lookups each round)
    $rows = []; try { $f = $pdo->prepare("SELECT wamid, err_code FROM wa_messages WHERE dir = 'out' AND mtype = 'template' AND ts >= ? AND status = 'failed' AND err_code IN ($in) ORDER BY id DESC LIMIT 1500"); $f->execute([date('Y-m-d H:i:s', $now - 36 * 3600)]); $bad = [];
        foreach ($f->fetchAll() as $m) $bad[(string)$m['wamid']] = (int)$m['err_code'];
        foreach (array_chunk(array_keys($bad), 400) as $ch) { $x = $pdo->prepare("SELECT id, phone, topic, step, tpl_id, sent_at, wamid FROM wa_line_plan WHERE status = 'sent' AND why = '' AND wamid IN (" . implode(',', array_fill(0, count($ch), '?')) . ")"); $x->execute($ch);
            foreach ($x->fetchAll() as $r) { $r['err_code'] = $bad[(string)$r['wamid']]; $rows[] = $r; if (count($rows) >= $cap) break 2; } } } catch (Throwable $e) { return 0; }
    if (!$rows) { @file_put_contents($__idleF, sprintf('%.3f', microtime(true) + 20)); return 0; }
    $mark = $pdo->prepare("UPDATE wa_line_plan SET why = ? WHERE id = ?"); $ins = $pdo->prepare("INSERT INTO wa_line_plan (phone, topic, step, tpl_key, tpl_id, due_at, status, why, sent_at, wamid) VALUES (?, ?, ?, ?, ?, ?, 'sent', ?, ?, ?)");
    if ($k % 2 === 1) $rows = array_reverse($rows);   // the second rescuer starts from the other end
    $claim = $pdo->prepare("UPDATE wa_line_plan SET why = 'rescue: working' WHERE id = ? AND why = ''");
    foreach ($rows as $r) {
        if (microtime(true) - $__t0 > $budget) break;
        $claim->execute([$r['id']]); if ($claim->rowCount() !== 1) continue;   // another rescuer has this one
        $ph = (string)$r['phone']; $c = function_exists('wa_contact') ? wa_contact($pdo, $ph) : null; if (!$c) { $mark->execute(['rescue: no contact', $r['id']]); continue; }
        if (!empty($c['optout']) || !empty($c['camp_optout'])) { $mark->execute(['rescue: opted out', $r['id']]); continue; }
        if (!empty($c['last_in_at']) && (int)strtotime((string)$c['last_in_at']) > (int)strtotime((string)$r['sent_at'])) { $mark->execute(['rescue not needed: he wrote', $r['id']]); continue; }
        $tw = wln_twins($pdo, $ph, (string)$r['topic'], (int)$r['step'], (int)$r['tpl_id']); if (!$tw) { $mark->execute(['rescue: no utility message left', $r['id']]); wl_log($pdo, $ph, 'failed (' . $r['err_code'] . ') and no utility message to rescue it'); continue; }
        foreach ($tw as [$tid, $key]) {
            $res = wln_send_any($pdo, $c, $tid);
            if ($res[0]) { $ts = date('Y-m-d H:i:s'); $ins->execute([$ph, (string)$r['topic'], (int)$r['step'], $key, $tid, $ts, 'utility rescue of #' . $r['id'] . ' (' . $r['err_code'] . ')', $ts, (string)($res[3] ?? '')]); $mark->execute(['rescued (' . $r['err_code'] . ') as utility #' . $tid, $r['id']]); $n++; wl_log($pdo, $ph, 'marketing failed (' . $r['err_code'] . ') -> utility #' . $tid . ' sent'); continue 2; }
            $why1 = mb_substr((string)$res[1], 0, 60);   // this twin could not go (no number of his account has it approved, no room...): the next twin is tried
        }
        $mark->execute(['rescue: no utility message could go (' . ($why1 ?? '') . ')', $r['id']]);   // marked, so the next rounds go on with OTHER failed messages (before, the oldest unsendable 40 were tried again every minute and blocked all the others)
        unset($why1);
    }
    try { wrt_add($pdo, 'resc', $n); } catch (Throwable $e) { }   // the hour's meter
    return $n;
}
/** A customer who has to wait: his planned steps move to the time the wait ends (the same gap between them), so the engine does not look at him again every minute (2,800 waiting customers used the whole 40 seconds of a round and only 21 messages went). */
function wln_push(PDO $pdo, string $phone, int $until): void
{
    $r = $pdo->prepare("SELECT id, step FROM wa_line_plan WHERE phone = ? AND status = 'planned' ORDER BY step"); $r->execute([$phone]); $rows = $r->fetchAll(); if (!$rows) return;
    $u = $pdo->prepare("UPDATE wa_line_plan SET due_at = ? WHERE id = ?"); foreach ($rows as $i => $x) $u->execute([date('Y-m-d H:i:s', $until + $i * 86400), $x['id']]);
}
/** The engine step. Sends what is due (cap per round), enrols new customers, re-reads the quiet ones. $force = the Send button (ignores the clock window and the "all approved" gate, never the blocks). */
/** One group of customers (by phone) a caller works on: MySQL GET_LOCK per group (atomic, freed by itself if the process dies). -1 = every group is taken. */
function wln_claim_shard(PDO $pdo, int $n): int
{
    $my = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $st0 = mt_rand(0, max(0, $n - 1));   // random start: several callers at once do not all knock on shard 0 first
    for ($j = 0; $j < $n; $j++) { $k = ($st0 + $j) % $n;
        if ($my) { try { $g = $pdo->prepare('SELECT GET_LOCK(?, 0)'); $g->execute(['hrms_wl_shard_' . $k]); if ((int)$g->fetchColumn() === 1) return $k; } catch (Throwable $e) { } }
        elseif (!function_exists('wa_lock') || wa_lock($pdo, 'wlshard' . $k, 50)) return $k;
    }
    return -1;
}
/** FAN-OUT: when hundreds are due, the engine calls the sending job (wa.cron_send) a few more times at the same moment (a request that is not waited for; the job ignores a hung-up caller), so several shards send at once even when the extra cron lines do not fire. At most N-1 calls a minute. */
function wln_fanout(PDO $pdo, int $n, int $now): int
{
    if ((string)setting_get($pdo, 'wl_cli', '') !== '0') return 0;   // the command-line copies (cron_line.php) send: no extra web-server requests (they starved the bot follow-up worker)
    if ($n < 2 || !function_exists('wa_lock') || !wa_lock($pdo, 'wlfan', 40)) return 0;
    try { $q = $pdo->prepare("SELECT COUNT(*) FROM (SELECT 1 FROM wa_line_plan WHERE status = 'planned' AND due_at <= ? LIMIT 300) t"); $q->execute([date('Y-m-d H:i:s', $now)]); if ((int)$q->fetchColumn() < 300) return 0; } catch (Throwable $e) { return 0; }
    $key = (string)setting_get($pdo, 'wa_cron_key', ''); if ($key === '' || !function_exists('stream_socket_client')) return 0; $host = (string)($_SERVER['HTTP_HOST'] ?? 'staging.fourpirates.space'); $sent = 0;
    $ctx = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'SNI_enabled' => true, 'peer_name' => $host]]);
    for ($i = 1; $i < $n; $i++) { $fp = @stream_socket_client('ssl://127.0.0.1:443', $en, $es, 2, STREAM_CLIENT_CONNECT, $ctx); if (!$fp) continue;
        @fwrite($fp, "GET /empmanagment/api.php?action=wa.cron_send&key=" . urlencode($key) . " HTTP/1.1\r\nHost: $host\r\nUser-Agent: wa-line-fanout\r\nConnection: close\r\n\r\n"); @fclose($fp); $sent++; }
    return $sent;
}
function wln_release_shard(PDO $pdo, int $k): void { if ($k < 0 || (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') return; try { $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute(['hrms_wl_shard_' . $k]); } catch (Throwable $e) { } }
function wl_tick(PDO $pdo, array $opt = []): array
{
    $o = ['entered' => 0, 'sent' => 0, 'skipped' => 0, 'failed' => 0, 'waiting' => 0]; if (!wln_tables($pdo)) return $o; $cfg = wl_cfg($pdo); $force = !empty($opt['now']); $sendonly = !empty($opt['sendonly']);   // sendonly = the sending job (wa.cron_send): only the sending round, no bookkeeping
    if ($cfg['mode'] === 'off') {
        /* 🔒 owner 4 Dec 2026: with everything locked off (wa_owner_off) only the 7-Day Round / Lineup page campaigns run - and for them these two keep working:
         *  the offers to everybody who replies (within 10 minutes … inside his 24 hours) and the utility re-send of a campaign message that failed (Module A rescue). The Lineup's own steps, Cold and After-Order stay off. */
        /* owner 4 Dec 2026: "do not stop 3 to 9 at night - keep it running": the utility re-send / hand-over goes through the night too; the offers keep the quiet hours */
        if (!$force && function_exists('wa_owner_locked') && wa_owner_locked($pdo)) { $__qh = function_exists('wa_quiet_hours') && wa_quiet_hours();
            if (!$__qh) try { if (is_file(__DIR__ . '/wa_offer.php') && function_exists('wa_lock') && wa_lock($pdo, 'woflk', 25)) { require_once __DIR__ . '/wa_offer.php'; setting_set($pdo, 'wo_hook', date('Y-m-d H:i:s') . ($sendonly ? ' cli' : ' web') . ' lock'); $__wo = wof_run($pdo, 60); $o['offers'] = (int)$__wo[2]; } } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'offers (lock): ' . $e->getMessage()); }
            if ($sendonly && function_exists('wa_lock')) { try { if (!function_exists('wa_arescue_tick') && is_file(__DIR__ . '/wa_arescue.php')) require_once __DIR__ . '/wa_arescue.php';
                /* owner 4 Dec 2026 ("6,000 an hour, you have 4-5 numbers"): each message takes ~1 s at Meta and one copy sends one after the other (~37 in its 40 s); 4 copies gave ~140 a minute. The cron starts 8 copies a minute, so 8 lanes now (setting wa_arsc_lanes, 1-8) */
                if (function_exists('wa_arescue_tick')) foreach (range(0, max(1, min(8, (int)setting_get($pdo, 'wa_arsc_lanes', '8'))) - 1) as $__rk) if (wa_lock($pdo, 'wlresc' . $__rk, 55)) { $GLOBALS['wa_ru_noquiet'] = true; try { $o['arsc'] = (int)wa_arescue_tick($pdo, time(), 150, 40); } finally { $GLOBALS['wa_ru_noquiet'] = false; } break; } } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'rescue (lock): ' . $e->getMessage()); } }
        }
        return $o;
    }
    $__tm = microtime(true); $__ts = []; $__mk = function (string $k) use (&$__tm, &$__ts, $pdo, $force, $sendonly) { $n = microtime(true); $__ts[$k] = round($n - $__tm, 1); $__tm = $n; if (!$force && !$sendonly) { try { setting_set($pdo, 'wl_tick_parts', json_encode(['at' => date('Y-m-d H:i:s'), 's' => $__ts])); } catch (Throwable $e) { } } };   // ⏱ which part of the engine's Lineup step takes the time (28 Nov: the step took 132 s of the engine's 110 s, so campaigns, auto-assign and the sales tick were skipped and the HRMS was slow)
    if (!$force && function_exists('wa_quiet_hours') && wa_quiet_hours()) { $o['why'] = 'quiet hours (03:00 to 08:00, setting wa_quiet_end_h)'; return $o; }   // universal rule (owner, 21 Nov)
    if (!$force) { try { if (is_file(__DIR__ . '/wa_offer.php')) { require_once __DIR__ . '/wa_offer.php'; setting_set($pdo, 'wo_hook', date('Y-m-d H:i:s') . ($sendonly ? ' cli' : ' web')); $__wo = wof_run($pdo, 60);   /* owner 27 Nov 2026: "the offer within 5 minutes" - 60 customers a minute (was 30), so nobody waits in the line */ $o['offers'] = (int)$__wo[2]; } } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'lineup offer: ' . $e->getMessage()); } }   // 🎯 the price offer to the customers who answered (owner 22 Nov; wo_mode dry / live)   // failed as marketing -> sent again as utility on the spot $__mk('offers');
    // owner, 24 Nov (morning): while Cold runs (09-21) every sending copy was busy with Cold, so the utility rescue got only ~30 a minute-hour: four copies a minute first rescue for 16 s (a send takes ~4 s under load: two rescuers made only ~240 an hour) (10 s gave only ~350 an hour: Cold keeps 30 s, it is held by its own hourly limit) (the hourly rescue speed limit still decides how many), then Cold gets the rest of its time
    $__cbud = 46; if (!$force && $sendonly && function_exists('wa_lock')) { try { foreach ([0, 1, 2, 3] as $__rk) if (wa_lock($pdo, 'wlresc' . $__rk, 55)) { $o['rescued'] = (int)($o['rescued'] ?? 0) + wln_rescue($pdo, time(), 100, 16, $__rk); try { if (!function_exists('wa_arescue_tick') && is_file(__DIR__ . '/wa_arescue.php')) require_once __DIR__ . '/wa_arescue.php'; if (function_exists('wa_arescue_tick')) $o['arsc'] = (int)($o['arsc'] ?? 0) + wa_arescue_tick($pdo, time(), 60, 12); } catch (Throwable $e) { } $__resc = true; $__cbud = 30; break; } } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'lineup rescue first: ' . $e->getMessage()); } }
    if (!$force && ($sendonly || (string)setting_get($pdo, 'wcd_web', '0') === '1')) { try { if (is_file(__DIR__ . '/wa_cold.php')) { require_once __DIR__ . '/wa_cold.php'; setting_set($pdo, 'wcd_hook', date('Y-m-d H:i:s')); $__cr = wcd_tick($pdo, $__cbud); $__coldbusy = isset($__cr['mode']) && isset($__cr['shard']); } } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'cold funnel: ' . $e->getMessage()); } }   /* the cold funnel (owner 22 Nov): delivered, never wrote back */ $__mk('cold');
    /* owner 29 Nov: After-Order sent only ~200 an hour in the afternoon with 3,500 due (it was run only by the engine's web round, which the Cold copies keep slow): a sending copy that did not get a Cold shard runs one After-Order round too (its own lock allows one at a time). Off: wa_aft_cli = 0. */
    if (!$force && $sendonly && empty($__coldbusy) && (string)setting_get($pdo, 'wa_aft_cli', '1') !== '0' && !(function_exists('wa_owner_locked') && wa_owner_locked($pdo)) && function_exists('wa_lock')) { try { if (!function_exists('wa_aft_tick') && is_file(__DIR__ . '/wa_after.php')) require_once __DIR__ . '/wa_after.php'; if (function_exists('wa_aft_tick')) { $__ar = wa_aft_tick($pdo, 30); $o['after'] = (int)($__ar['sent'] ?? 0); } } catch (Throwable $e) { } } $__mk('after');
    // owner, 23 Nov (night): "send the utility messages faster so the 25,000 failed ones are finished": a sending copy that did not run the Cold funnel is a RESCUER (two at a time, 45 s, up to 400 rows), the same rescue as the bookkeeping caller's
    if (!$force && $sendonly && empty($__coldbusy) && function_exists('wa_lock')) { try { foreach ([0, 1] as $__rk) if (wa_lock($pdo, 'wlresc' . $__rk, 55)) { $o['rescued'] = (int)($o['rescued'] ?? 0) + wln_rescue($pdo, time(), 400, 45, $__rk); try { if (!function_exists('wa_arescue_tick') && is_file(__DIR__ . '/wa_arescue.php')) require_once __DIR__ . '/wa_arescue.php'; if (function_exists('wa_arescue_tick')) $o['arsc'] = (int)($o['arsc'] ?? 0) + wa_arescue_tick($pdo, time(), 150, 30); } catch (Throwable $e) { } $__resc = true; break; } } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'lineup rescue copy: ' . $e->getMessage()); } }
    if (!$force && !$sendonly) { setting_set($pdo, 'wl_tick_at', date('Y-m-d H:i:s')); try { wl_snap($pdo); } catch (Throwable $e) { } }   // the 20-minute status line
    if ($sendonly && ($cfg['started'] === '' || $cfg['since'] <= 0)) return $o;
    if ($cfg['started'] === '' || $cfg['since'] <= 0) { if (function_exists('wa_lock') && wa_lock($pdo, 'wlboot', 120)) { try { wl_start_all($pdo); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'lineup start: ' . $e->getMessage()); } } return $o; }   // first round after the upload: start by itself
    if ($book0 = (!$force && !$sendonly && (string)setting_get($pdo, 'wl_topic_mk', '') !== '1')) { try { $__ti = wl_tpl_ids($pdo); foreach (wl_pack() as $__k => $__m) if (!empty($__m['newtopic']) && isset($__ti[$__k])) unset($__ti[$__k]); setting_set($pdo, 'wl_tpls', json_encode($__ti)); setting_set($pdo, 'wl_topic_mk', '1'); wl_learn_log($pdo, 'topics: the Brand / Party messages are made again as MARKETING (Meta stopped the utility ones: weekly creation limit)'); } catch (Throwable $e) { } }   // once: the 8 topic messages that Meta refused as utility are made again as marketing
    if (!$force && !$sendonly && function_exists('wa_lock') && count(wl_tpl_ids($pdo)) < count(wl_pack()) && wa_lock($pdo, 'wlmake', 300)) { try { wl_make_templates($pdo); } catch (Throwable $e) { } }   // a message that did not fit Meta's limit yet: made / sent in a later minute
    $book = !$force && !$sendonly && function_exists('wa_lock') && wa_lock($pdo, 'wlbook', 50);   // the bookkeeping (enrolment, re-reads, rescue) is done by ONE caller a minute; the sending is shared by shards below
    $now = time(); [, $h] = wl_ist($now); if (!$force && ($h < $cfg['from'] || $h >= $cfg['to'])) return $o;   // only inside the sending window (none unless wl_cfg.win = 1)
    if ($book) { try { wln_unwindow($pdo); wln_since_back($pdo); wln_requeue_failed($pdo); wln_ladder30($pdo); wln_since_15($pdo); wln_since_1($pdo); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'lineup unwindow: ' . $e->getMessage()); } } $__mk('unwindow_requeue_ladder');
    $cfg = wl_cfg($pdo);   // (since may just have moved)
    if ($book && function_exists('wa_lock') && wa_lock($pdo, 'wlenrol', 300)) { try { try { wl_recheck($pdo, $now); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'lineup recheck: ' . $e->getMessage()); } /* owner 2 Dec 2026: the re-read of the customers who replied runs FIRST and on its own (8,175 waited while the enrolment, which can take the whole round, went first) */ if (wl_max_days($pdo) > 0) { $o['entered'] = wl_enroll_short($pdo, $cfg['since']); try { $o['short'] = wl_short_close($pdo, $now); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'short lineup close: ' . $e->getMessage()); } } else $o['entered'] = wl_enroll($pdo, $cfg['since']); $o['entered_camp'] = wln_enroll_camp($pdo, $cfg['since']); wln_camp_cleanup($pdo); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'lineup enrol: ' . $e->getMessage()); } } $__mk('enrol_recheck');
    if ($book) { try { $o['rescued'] = wln_rescue($pdo, $now); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'lineup rescue: ' . $e->getMessage()); } } $__mk('rescue');
    $N = 8; $shard = -1;   // 8 groups always (owner 21 Nov: finish the day's plan before the next day's steps are added): cron_line.php runs up to 8 sending copies on the command line
      // SHARDS (owner, 21 Nov: speed): the due customers are split into N groups by their phone; every caller (the engine and the sending job) takes the first group nobody works on, so several run at once
    if (!$force) { $shard = wln_claim_shard($pdo, $N); if ($shard < 0) return $o; }
    if (!$force && !$sendonly) { try { $o['fanout'] = wln_fanout($pdo, $N, $now); } catch (Throwable $e) { } }   // more sending jobs at once while a lot is due $__mk('fanout');
    try { return wln_send_round($pdo, $opt, $cfg, $force, $now, $shard, $N, $o); } finally { wln_release_shard($pdo, $shard); $__mk('send_round'); }
}
/** The sending round of one shard (all of the old wl_tick below the bookkeeping). */
function wln_send_round(PDO $pdo, array $opt, array $cfg, bool $force, int $now, int $shard, int $N, array $o): array
{
    $ids = wln_eff_ids($pdo); if (!$ids) return $o; if (!$force && !wl_ready($pdo)) { $o['why'] = 'waiting for Meta to approve every lineup message'; return $o; }
    $cap = $force ? (int)($opt['cap'] ?? 60) : max((int)$cfg['cap'], 400); $dl = microtime(true) + ($force ? 40 : 52);   // a shard's round may work 52 s
    $my = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'; $shsql = ($shard >= 0 && $N > 1 && $my) ? ' AND MOD(CAST(RIGHT(p.phone, 6) AS UNSIGNED), ' . (int)$N . ') = ' . (int)$shard : '';
    $__short = wl_max_days($pdo) > 0; $__lsq = $__short ? ' AND p.step <= ' . (int)wl_last_step($pdo) : ''; $__sutil = $__short && (string)setting_get($pdo, 'wl_short_util', '1') !== '0';   // 🖐 the short lineup (wl_max_days): only its own steps, and no paid marketing step
    $q = $pdo->prepare("SELECT p.id, p.phone, p.step, p.tpl_key, p.due_at, c.anchor_at, c.topic FROM wa_line_plan p JOIN wa_line_cust c ON c.phone = p.phone WHERE p.status = 'planned' AND p.due_at <= ? AND c.status = 'active'" . $shsql . $__lsq . " ORDER BY p.phone, p.step LIMIT 3000");
    $q->execute([date('Y-m-d H:i:s', $now)]); $rows = $q->fetchAll(); if ($shard >= 0 && $N > 1 && !$my) $rows = array_values(array_filter($rows, fn($r) => ((int)substr(preg_replace('/\\D/', '', (string)$r['phone']), -6)) % $N === $shard)); if (!$rows) return $o; $byPhone = []; foreach ($rows as $r) $byPhone[(string)$r['phone']][] = $r; $sent = 0;
    /* one time (28 Nov): the first messages already planned for 24 h after his message move 3 hours earlier, so they also go while his window is open (free) */
    try { if ((string)setting_get($pdo, 'wl_q21_done', '') !== '1') { setting_set($pdo, 'wl_q21_done', '1'); $sh = 86400 - wl_quiet($pdo); if ($sh > 0) { $nq = $pdo->exec("UPDATE wa_line_plan SET due_at = DATE_SUB(due_at, INTERVAL " . (int)$sh . " SECOND) WHERE step = 1 AND status = 'planned' AND due_at > '" . date('Y-m-d H:i:s', $now) . "'"); if (function_exists('wa_log')) wa_log($pdo, 'engine', true, 'Lineup: ' . (int)$nq . ' first messages moved ' . round($sh / 3600) . ' h earlier (free while the window is open)'); } } } catch (Throwable $e) { }
    /* 28 Nov (night): the free offer stopped after 77 - the waiting first messages had been moved to "24 h after the salesperson's last message" by the old rule, which is after his window closes (1,714 of 4,005). Every 10 minutes: a first message whose customer's window is still open is never due later than the 21st hour after HIS last message. */
    try { if ($my && (int)setting_get($pdo, 'wl_q21_at', '0') < $now - 600 && (string)setting_get($pdo, 'wl_day1_free', '1') === '1') { setting_set($pdo, 'wl_q21_at', (string)$now); $qs = (int)wl_quiet($pdo);
        $nq = $pdo->exec("UPDATE wa_line_plan p JOIN wa_contacts k ON (k.phone COLLATE utf8mb4_unicode_ci) = (p.phone COLLATE utf8mb4_unicode_ci) SET p.due_at = DATE_ADD(k.last_in_at, INTERVAL " . $qs . " SECOND) WHERE p.step = 1 AND p.status = 'planned' AND k.last_in_at >= '" . date('Y-m-d H:i:s', $now - 86400) . "' AND p.due_at > DATE_ADD(k.last_in_at, INTERVAL " . $qs . " SECOND)");
        if ($nq && function_exists('wa_log')) wa_log($pdo, 'engine', true, 'Lineup: ' . (int)$nq . ' first messages brought back inside the open window'); } } catch (Throwable $e) { }
    $orders = wl_orders_since($pdo, $now - 16 * 86400); $scores = json_decode((string)setting_get($pdo, 'wl_scores', ''), true); if (!is_array($scores)) $scores = []; $okKeys = wln_wide_ok($pdo);
    $upd = $pdo->prepare("UPDATE wa_line_plan SET status = ?, why = ?, sent_at = ?, wamid = ?, tpl_key = ? WHERE id = ?");
    $wc = []; $wcn = function (string $k) use (&$wc) { $wc[$k] = ($wc[$k] ?? 0) + 1; };
    foreach ($byPhone as $phone => $list) {
        if ($sent >= $cap || microtime(true) > $dl) { $o['waiting'] += count($list); $wcn('round full or out of time'); continue; }
        $row = $list[0];   // the lowest due step goes (the list is ordered by step); the steps after it are moved to 24 h after the message that really went
        $c = function_exists('wa_contact') ? wa_contact($pdo, (string)$phone) : null; if (!$c) { $upd->execute(['skipped', 'no contact', null, '', $row['tpl_key'], $row['id']]); $o['skipped']++; continue; }
        $fq = $pdo->prepare("SELECT 1 FROM wa_line_plan WHERE phone = ? AND status = 'sent' LIMIT 1"); $fq->execute([$phone]); $isFirst = !$fq->fetchColumn();
        $until = 0; $why = wl_block($pdo, $c, (string)$row['anchor_at'], $orders, $isFirst, $until);
        if ($why !== '') {
            if ($why === 'wait: conversation not over') {   // still talking: wait as long as it takes (up to 14 days from his first message), then drop
                $wcn('conversation not over (last message < 24 h)'); if ($until > $now) wln_push($pdo, (string)$phone, $until + 60);
                if ($now > (int)strtotime((string)$row['anchor_at']) + 14 * 86400) { $pdo->prepare("UPDATE wa_line_plan SET status = 'cancelled', why = 'the conversation never ended' WHERE phone = ? AND status = 'planned'")->execute([$phone]); $pdo->prepare("UPDATE wa_line_cust SET status = 'done', left_why = 'conversation never ended' WHERE phone = ?")->execute([$phone]); $o['skipped']++; } else $o['waiting']++;
                continue; }
            if (strpos($why, 'wait') === 0) {
                $wcn(mb_substr($why, 6, 60)); if ($until > $now) wln_push($pdo, (string)$phone, $until + 60);
                if ((int)strtotime((string)$row['due_at']) < $now - 30 * 3600) { $upd->execute(['skipped', 'too late (' . mb_substr($why, 6, 80) . ')', null, '', $row['tpl_key'], $row['id']]); $o['skipped']++; } else $o['waiting']++;   // waited more than 30 h past its time: dropped, not sent stale
                continue; }
            if ($why === 'replied') { $pdo->prepare("UPDATE wa_line_plan SET status = 'cancelled', why = 'replied' WHERE phone = ? AND status = 'planned'")->execute([$phone]);
                $pdo->prepare("UPDATE wa_line_cust SET status = 'replied', recheck_at = ? WHERE phone = ?")->execute([date('Y-m-d H:i:s', strtotime((string)($c['last_in_at'] ?? 'now')) + wl_quiet($pdo)), $phone]); $o['skipped']++; continue; }
            $pdo->prepare("UPDATE wa_line_plan SET status = 'cancelled', why = ? WHERE phone = ? AND status = 'planned'")->execute([$why, $phone]);
            $pdo->prepare("UPDATE wa_line_cust SET status = 'done', left_why = ? WHERE phone = ?")->execute([$why, $phone]); $o['skipped']++; continue;
        }
        if ($isFirst && (string)$row['topic'] !== 'campaign') {   // owner 21 Nov: the conversation is over: his WHOLE chat is read now (newest message decides) and the ladder is the one of THAT topic
            try { $mq = $pdo->prepare("SELECT body FROM wa_messages WHERE dir = 'in' AND mtype IN ('text','interactive','button') AND phone = ? AND ts >= ? ORDER BY id DESC LIMIT 12"); $mq->execute([$phone, (string)$row['anchor_at']]); $texts = array_reverse($mq->fetchAll(PDO::FETCH_COLUMN));
                $bq = $pdo->prepare("SELECT n FROM wa_cust WHERE phone = ?"); $bq->execute([$phone]); $nt = wl_classify($texts, (int)$bq->fetchColumn() > 0);
                if ($nt !== (string)$row['topic']) { wl_log($pdo, (string)$phone, 'topic ' . $row['topic'] . ' -> ' . $nt . ' (his whole chat, before the first message)'); $pdo->prepare("UPDATE wa_line_cust SET topic = ? WHERE phone = ?")->execute([$nt, $phone]);
                    $pdo->prepare("DELETE FROM wa_line_plan WHERE phone = ? AND status = 'planned'")->execute([$phone]); wln_plan($pdo, (string)$phone, $nt, $now - 86400, [], $now);   // the new ladder starts now (its step 1 is due now)
                    $rq0 = $pdo->prepare("SELECT id, phone, step, tpl_key, due_at FROM wa_line_plan WHERE phone = ? AND status = 'planned' ORDER BY step LIMIT 1"); $rq0->execute([$phone]); $nr = $rq0->fetch(); if (!$nr) continue; $row = $nr + ['anchor_at' => $row['anchor_at'], 'topic' => $nt]; }
            } catch (Throwable $e) { }
        }
        $key = wl_pick((string)$row['tpl_key'], (string)$phone, $scores, $okKeys); $v2 = ''; $pxPct = ''; $pk = wln_pref_key((int)$row['step']);
        /* owner 28 Nov 2026: "everyone who wrote to us today gets the offer message the next day, by his ML" - the first message of the Lineup (24 h after he wrote) is the price message with the combo of the size he spoke of; no price / not approved = the plain message of the step as before. Switch: wl_day1_offer (1). */
        if ($pk === '' && (int)$row['step'] === 1 && (string)setting_get($pdo, 'wl_day1_offer', '1') === '1') $pk = 'ln_px_5';
        if ($pk !== '') { [$es, $er] = wln_engagement($pdo, (string)$phone); if ($es >= 3 && $er === 0) $pk = ''; }   // never opened 3+ messages: no paid price step for him
        if ($pk !== '' && isset($ids[$pk]) && in_array($pk, $okKeys, true)) { if ($pk === 'ln_pp_6') $key = $pk; else { $pi = wln_price_info($pdo, (string)$phone); $v2 = $pi ? (wln_price_text($pdo, (string)$phone) ?: $pi['text']) : '';   /* the text with the occasion's name in its days */ if ($v2 !== '') { $okX = wl_px_spaced(array_values(array_intersect(wl_px_exciting((int)$row['step']), $okKeys)));   /* only the exciting wordings (approved ones); none approved yet = the old pick */
            if (count($okX) > 1) { $kc = wl_knows_choice($pdo, (string)$phone); if ($kc[0] !== '' || $kc[1]) { $okN = array_values(array_filter($okX, function ($k) { return stripos((string)(wl_pack()[$k]['body'] ?? ''), 'unisex') === false; })); if ($okN) $okX = $okN; } }   /* he chose already: not the wording that asks men / women / unisex */
            $key = $okX ? $okX[(int)(abs(crc32((string)$phone . '|px' . $row['step'])) % count($okX))] : wl_pick($pk, (string)$phone, $scores, $okKeys); $pxPct = (string)$pi['pct']; } } }   // the price / prepaid message of this step when Meta approved it everywhere; no chart or no price = the plain message of the step
        /* owner 28 Nov 2026: his 24-hour window is still open -> the day-1 offer goes as a PLAIN TEXT (free: no template, no marketing charge, no marketing limit). Any of the exciting wordings can go (no approval needed for a text). Not sent = the template as before. Switch: wl_day1_free (1). */
        $res = null; $freeSent = false; $backFree = false;
        /* owner 28 Nov 2026: "whoever answers gets an offer inside the 24 hours" - also the customer who is ALREADY in the Lineup and writes again: when his turn comes (the 21st hour after his message, no order) the free offer goes instead of the plain step; one such offer in 3 days. Switch: wl_back_free (1). */
        if ((int)$row['step'] !== 1 && (string)setting_get($pdo, 'wl_back_free', '1') === '1' && function_exists('wa_send_text') && !empty($c['last_in_at']) && strtotime((string)$c['last_in_at']) > time() - 86400 + 300) {
            try { $bq = $pdo->prepare("SELECT MAX(sent_at), MAX(CASE WHEN why LIKE 'free text%' THEN sent_at END) FROM wa_line_plan WHERE phone = ? AND status = 'sent'"); $bq->execute([$phone]); $br = $bq->fetch(PDO::FETCH_NUM);
                if ($br && (string)$br[0] !== '' && (string)$c['last_in_at'] > (string)$br[0] && ((string)($br[1] ?? '') === '' || (string)$br[1] < date('Y-m-d H:i:s', time() - 3 * 86400))) { if ($v2 === '') $v2 = (string)wln_price_text($pdo, (string)$phone); $backFree = $v2 !== ''; } } catch (Throwable $e) { }
        }
        if (((int)$row['step'] === 1 || $backFree) && $v2 !== '' && function_exists('wa_send_text') && (string)setting_get($pdo, 'wl_day1_free', '1') === '1' && !empty($c['last_in_at']) && strtotime((string)$c['last_in_at']) > time() - 86400 + 300) {
            try { $pkAll = wl_pack(); $fx = wl_px_spaced(array_values(array_filter(wl_px_exciting(1), function ($k) use ($pkAll) { return isset($pkAll[$k]); }))); $kc = wl_knows_choice($pdo, (string)$phone);
                if ($fx && ($kc[0] !== '' || $kc[1])) { $fxN = array_values(array_filter($fx, function ($k) use ($pkAll) { return stripos((string)$pkAll[$k]['body'], 'unisex') === false; })); if ($fxN) $fx = $fxN; }   /* he chose already: no "men, women ya unisex ?" */
                if ($fx) { $fk = $fx[(int)(abs(crc32((string)$phone . '|free1')) % count($fx))];
                $body = str_replace(['{{1}}', '{{2}}'], [function_exists('wd_name') ? wd_name($c) : 'ji', $v2], (string)$pkAll[$fk]['body']);
                if ($kc[0] !== '') $body = 'Hi ' . ((function_exists('wd_name') && wd_name($c) !== 'ji') ? wd_name($c) . ' ji' : 'ji') . " 😍\n\nAapne " . $kc[0] . " pasand kiya tha na ? 🔥\n\nAapke liye " . $v2 . " !\n\nAaj order karenge to yahi rate pakka ✅\n\nIske saath aur kaunse perfumes jodne hain ? Naam bata dijiye, order abhi bana dete hain 😊";   /* the perfume he named is in the offer */ try { if (!function_exists('wa_clr_max') && is_file(__DIR__ . '/wa_style.php')) require_once __DIR__ . '/wa_style.php'; if (function_exists('wa_clr_max') && wa_clr_max($pdo)) $body = wa_clr_text(function_exists('wd_name') ? (string)wd_name($c) : ''); } catch (Throwable $e) { }   /* 🚨 the clearance day: the free offer is the clearance */ if (!function_exists('wof_send') && is_file(__DIR__ . '/wa_offer.php')) require_once __DIR__ . '/wa_offer.php'; $s1 = function_exists('wof_send') ? wof_send($pdo, $c, $body) : wa_send_text($pdo, $c, $body, 'offer', 0);   /* with the 2 buttons */
                if (!empty($s1[0])) { $res = [true, '', (int)($c['last_number_id'] ?? 0), (string)($s1[1] ?? '')]; $key = $fk; $freeSent = true; } } } catch (Throwable $e) { }
        }
        $tid = (int)($ids[$key] ?? ($ids[$pk] ?? 0)); $__origTid = $tid; $__s6u = false;
        if ((int)$row['step'] === 6 && !$freeSent && ($__s6 = wl_s6_new($pdo)) > 0 && $tid !== $__s6 && (int)(abs(crc32((string)$phone . '|s6')) % 100) < max(0, min(100, (int)setting_get($pdo, 'wl_s6_pct', '50')))) { $tid = $__s6; $__s6u = true; }   /* the test: half of step 6 gets the order-pattern message (the ledger shows orders per message, tpl_id of the plan row) */
        if (!$freeSent && $tid > 0 && ($__ct = wl_clr_tid($pdo, $tid)) > 0) { $tid = $__ct; $__s6u = true; }   /* 🚨 the clearance day (owner 30 Nov 2026): every MARKETING step of the Lineup sends the clearance; it cannot go from his number = the step's own message goes */
        if (!$freeSent && ($tid <= 0 || (!function_exists('wd_send') && !function_exists('wln_send')))) { $o['waiting']++; continue; }
        $__su = '';
        if ($res === null && $__sutil) {   /* 🖐 the short lineup: the step goes as a UTILITY message (the same list as the rescue: his topic's own utility wordings, the best-answered ones first, never one he already got); no paid price message */
            $__tw = wln_twins($pdo, (string)$phone, (string)$row['topic'], (int)$row['step'], 0); $__tr = 0;
            if (!$__tw) { $upd->execute(['skipped', 'short lineup: no utility message left for him', null, '', $row['tpl_key'], $row['id']]); $o['skipped']++; $wcn('no utility message left for him'); continue; }
            foreach ($__tw as [$__ttid, $__tkey]) { if (++$__tr > 3) break; $__r2 = wln_send_any($pdo, $c, (int)$__ttid); $res = $__r2; $tid = (int)$__ttid; if (!empty($__r2[0])) { $key = (string)$__tkey; $__su = 'utility (short lineup)'; break; } if (preg_match('/^(No number has room|The chosen number has no room)/i', (string)($__r2[1] ?? ''))) break; }
            $__s6u = false; $v2 = '';
        }
        if ($res === null) $res = function_exists('wa_camp_ctx') ? wln_send($pdo, $c, ['tpl_id' => $tid, 'number_id' => 0, 'v2' => $v2]) : wd_send($pdo, $c, ['tpl_id' => $tid, 'number_id' => 0]);   // no Module A / B allowance (wln_send); the stub of the tests has no campaign module
        if (!$res[0] && $__s6u && $__origTid > 0 && preg_match('/not approved|No number can send|blanks/i', (string)$res[1])) { $tid = $__origTid; $res = wln_send($pdo, $c, ['tpl_id' => $tid, 'number_id' => 0, 'v2' => $v2]); $__s6u = false; }   /* the new message cannot go from this customer's number: the old step-6 message goes, he is not held back */
        /* owner 28 Nov 2026: "the offer went inside the 24 hours - then start straight from the 3rd day": after the free offer the day-2 message is not sent (the next one goes on day 3). Switch: wl_day1_skip2 (1). */
        if ($res[0] && $freeSent && (int)$row['step'] === 1 && (string)setting_get($pdo, 'wl_day1_skip2', '1') === '1') { try { $pdo->prepare("UPDATE wa_line_plan SET status = 'skipped', why = 'free offer went on day 1: day 2 is not needed' WHERE phone = ? AND status = 'planned' AND step = 2")->execute([$phone]); } catch (Throwable $e) { } }
        if ($res[0]) { $tn = time(); $rq = $pdo->prepare("SELECT id FROM wa_line_plan WHERE phone = ? AND status = 'planned' AND step > ? ORDER BY step"); $rq->execute([$phone, (int)$row['step']]); $rq = $pdo->prepare("SELECT id, step FROM wa_line_plan WHERE phone = ? AND status = 'planned' AND step > ? ORDER BY step"); $rq->execute([$phone, (int)$row['step']]); foreach ($rq->fetchAll() as $rr) $pdo->prepare("UPDATE wa_line_plan SET due_at = ? WHERE id = ?")->execute([date('Y-m-d H:i:s', wl_due_ts($tn, wl_gap_sum((int)$row['step'], (int)$rr['step']), $cfg['from'], $cfg['to'])), $rr['id']]);   // the next steps: 24 h after THIS message, 24 h after that…
            $upd->execute(['sent', $freeSent ? 'free text (window open)' : $__su, date('Y-m-d H:i:s'), (string)($res[3] ?? ''), $key, $row['id']]); try { $pdo->prepare("UPDATE wa_line_plan SET tpl_id = ?, px = ? WHERE id = ?")->execute([$tid, $pxPct, $row['id']]); } catch (Throwable $e) { } $o['sent']++; $sent++; }
        elseif (stripos((string)$res[1], 'No number has room') === 0 || stripos((string)$res[1], 'The chosen number has no room') === 0) { $o['why'] = (string)$res[1]; $o['waiting']++; break; }   // no number can send now: try again next round, nothing is written
        elseif (stripos((string)$res[1], 'not approved by Meta') !== false) { $o['why'] = (string)$res[1]; $o['waiting']++; }
        elseif (stripos((string)$res[1], 'No number can send') === 0) { $o['why'] = (string)$res[1]; $o['waiting']++; $wcn('no number can send message #' . $tid . ' (not approved on the numbers\' accounts)'); wln_push($pdo, (string)$phone, $now + 600); }   // a passing state, not a failure: the customer keeps his place and is tried again (before, he was marked failed for good and his next step went first)
        else { $twin = null; foreach (wln_twins($pdo, (string)$phone, (string)$row['topic'], (int)$row['step'], $tid) as [$ttid, $tkey]) { if (!preg_match('/\b(131049|131050|130472|132015|132001|132007|132012|132016)\b|marketing|paused|low quality/i', (string)$res[1])) break; $r2 = wln_send_any($pdo, $c, $ttid); if ($r2[0]) { $twin = [$ttid, $tkey, $r2]; break; } }   // the send itself was refused as marketing: the utility twin goes at once
            if ($twin) { $upd->execute(['sent', 'utility rescue (' . mb_substr((string)$res[1], 0, 60) . ')', date('Y-m-d H:i:s'), (string)($twin[2][3] ?? ''), $twin[1], $row['id']]); try { $pdo->prepare("UPDATE wa_line_plan SET tpl_id = ? WHERE id = ?")->execute([$twin[0], $row['id']]); } catch (Throwable $e) { } $o['sent']++; $sent++; continue; }
            $upd->execute(['failed', mb_substr((string)$res[1], 0, 190), null, '', $key, $row['id']]); try { $pdo->prepare("UPDATE wa_line_plan SET tpl_id = ? WHERE id = ?")->execute([$tid, $row['id']]); } catch (Throwable $e) { } $o['failed']++; $wcn('failed: ' . mb_substr((string)$res[1], 0, 50)); }
    }
    try { setting_set($pdo, 'wl_last_round', json_encode(['at' => date('Y-m-d H:i:s'), 'shard' => $shard, 'of' => $N, 'due' => count($byPhone), 'sent' => $o['sent'], 'skipped' => $o['skipped'], 'failed' => $o['failed'], 'waits' => $wc], JSON_UNESCAPED_UNICODE)); } catch (Throwable $e) { }   // why the due customers did not go this round
    return $o;
}
/** The button cards: a tap on a button answers at once with the FREE message (Button replies, wa_kw.php). Our cards are ln_*; the owner's own cards are never touched. */
function wl_install_kw(PDO $pdo): int
{
    if (!function_exists('wkw_cfg') || !function_exists('wkw_clean')) return 0;
    $cfg = wkw_cfg($pdo); $keep = []; foreach ($cfg['rules'] as $r) if (strpos((string)($r['id'] ?? ''), 'ln_') !== 0) $keep[] = $r;
    foreach (wl_pack() as $k => $m) { if ((string)($m['free'] ?? '') === '') continue; /* 🔥 the topic utility wordings (ln_hot_*) have no button card: the offer run answers their taps */ $free = $m['free'] === '__OFFER__' ? wl_offer_text($pdo) : $m['free']; $keep[] = ['id' => $k, 'name' => 'Lineup · ' . $k, 'on' => true, 'words' => [$m['button']], 'text' => $free, 'lib_id' => 0, 'tpl_id' => 0, 'fu' => []]; }
    $clean = wkw_clean(['auto' => $cfg['auto'], 'rules' => $keep]); setting_set($pdo, 'wkw_cfg', json_encode($clean, JSON_UNESCAPED_UNICODE)); return count(wl_pack());
}
/** Make every lineup template and send it to Meta (Utility, one name blank, one quick-reply button). Safe to repeat: a template that exists is not made again.
 *  Uses the same Meta budget as everything else (wa_tpl_try_create); what does not fit now waits in the queue and the existing auto-submit sends it in the next minutes. Returns [made, already, failed[]]. */
function wl_make_templates(PDO $pdo, int $by = 0, string $only = ''): array
{
    $res = ['made' => 0, 'already' => 0, 'sent' => 0, 'failed' => []];
    foreach (['wa_tpl_clean', 'wa_tpl_insert', 'wa_tpl_row'] as $f) if (!function_exists($f)) { $res['failed'][] = 'The WhatsApp template module is not available.'; return $res; }
    $ids = wl_tpl_ids($pdo); $wabas = function_exists('wa_wabas') ? wa_wabas($pdo) : []; $budget = ['left' => 12, 'made' => 0];
    foreach (wl_pack() as $k => $m) {
        if ($only !== '' && strpos($k, $only) !== 0) continue;   // only the wordings whose key starts so (the rescue makes its own ln_hot_* ones)
        if (!empty($ids[$k])) { $res['already']++; continue; }
        $two = (int)($m['vars'] ?? 1) > 1;
        [$t, $err] = wa_tpl_clean(['name' => $k . ((string)($m['cat'] ?? '') === 'MARKETING' && !empty($m['newtopic']) ? '_mk' : ''), 'language' => 'en', 'category' => $m['cat'] ?? 'UTILITY', 'body' => $m['body'], 'footer' => 'TM Perfume House', 'buttons' => !empty($m['buttons']) ? array_map(function ($b) { return ['type' => 'QUICK_REPLY', 'text' => (string)$b]; }, array_slice((array)$m['buttons'], 0, 3)) : array_merge([['type' => 'QUICK_REPLY', 'text' => $m['button']]], !empty($m['button2']) ? [['type' => 'QUICK_REPLY', 'text' => $m['button2']]] : [])] + (!empty($m['photo']) ? ['header_format' => 'IMAGE', 'header_lib_id' => (int)$m['photo']] : []) + [
            'examples' => ['body' => $two ? ['Rahul', '4 x 50 ml (200 ml) combo sirf Rs 2280'] : ['Rahul'], 'labels' => $two ? ['Name', 'Rate'] : ['Name']], 'folder' => 'Lineup']);
        if ($err !== '') { $res['failed'][] = $k . ': ' . $err; continue; }
        $id = wa_tpl_insert($pdo, $t, $by, !empty($m['hot']) ? 'Utility rescue (' . $m['hot'] . '): goes when a campaign\'s marketing message failed; any answer gets the campaign\'s marketing message at once.' : 'Lineup follow-up (' . $m['topic'] . ' step ' . $m['step'] . '): answers what the customer asked; the offer goes free after the button.', !empty($m['hot']) ? 'Update on the perfume enquiry of a customer who asked.' : 'Utility follow-up to a customer who asked.');
        $r = wa_tpl_row($pdo, $id); if (!$r) { $res['failed'][] = $k . ': could not save'; continue; }
        $ids[$k] = (int)$id; setting_set($pdo, 'wl_tpls', json_encode($ids)); $res['made']++;
        foreach ($wabas as $w) {
            if (function_exists('wa_tpl_try_create')) { [$ok, $why] = wa_tpl_try_create($pdo, $r, $w, $budget); } elseif (function_exists('wa_tpl_create_at')) { [$ok, $why] = wa_tpl_create_at($pdo, $r, $w); } else { $ok = false; $why = 'no submit function'; }
            if ($ok) $res['sent']++; else $res['failed'][] = $k . ' → ' . $why;   // "over the limit / no room" = queued, the auto-submit sends it later
        }
    }
    return $res;
}
/** Switch the old 7-Day Drip off (its customers and history stay). */
function wl_drip_off(PDO $pdo): bool
{
    $j = json_decode((string)setting_get($pdo, 'wd_cfg', ''), true); if (!is_array($j)) $j = []; $was = (string)($j['mode'] ?? 'manual'); $j['mode'] = 'off'; $j['on'] = 0; setting_set($pdo, 'wd_cfg', json_encode($j)); return $was !== 'off';
}
/** Template status: [key => 'approved'|'pending'|'rejected'|'missing']. */
function wl_tpl_status(PDO $pdo): array
{
    $ids = wln_eff_ids($pdo); $out = []; $st = [];
    try { foreach ($pdo->query("SELECT tpl_id, status FROM wa_tpl_waba")->fetchAll() as $r) $st[(int)$r['tpl_id']][] = strtoupper((string)$r['status']); } catch (Throwable $e) { }
    foreach (wl_pack() as $k => $m) { $id = (int)($ids[$k] ?? 0); if ($id <= 0) { $out[$k] = 'missing'; continue; } $s = $st[$id] ?? []; $out[$k] = in_array('APPROVED', $s, true) ? 'approved' : (($s && count(array_diff($s, ['REJECTED'])) === 0) ? 'rejected' : 'pending'); }
    return $out;
}
/** The status the owner asked for, in one block: messages made / sent to Meta / approved / utility / still to go · customers identified · customers who got a message · messages sent / delivered · orders. */
function wl_status(PDO $pdo, bool $withOrders = true): array
{
    $pack = wl_pack(); $ids = wl_tpl_ids($pdo); $st = wl_tpl_status($pdo); $c = array_count_values($st); $made = count($ids); $inMeta = 0; $util = 0; $rel = 0;
    if ($ids) { $in = implode(',', array_map('intval', $ids));
        try { $inMeta = (int)$pdo->query("SELECT COUNT(DISTINCT tpl_id) FROM wa_tpl_waba WHERE tpl_id IN ($in)")->fetchColumn(); } catch (Throwable $e) { }
        try { $r = $pdo->query("SELECT category, relabelled_at FROM wa_templates WHERE id IN ($in)")->fetchAll(); foreach ($r as $x) { if (strtoupper((string)$x['category']) === 'UTILITY') $util++; } } catch (Throwable $e) { } }
    $eff = array_values(array_unique(array_filter(array_map('intval', array_values(wln_eff_ids($pdo)))))); if ($eff) { try { $rel = (int)$pdo->query("SELECT COUNT(*) FROM wa_templates WHERE relabelled_at IS NOT NULL AND id IN (" . implode(',', $eff) . ")")->fetchColumn(); } catch (Throwable $e) { } }   // only messages that really go out count (an unused lineup template that Meta made marketing is no problem)
    $o = ['at' => date('Y-m-d H:i:s'), 'started' => wl_cfg($pdo)['started'], 'messages' => ['total' => count($pack), 'made' => $made, 'in_meta' => $inMeta, 'approved' => (int)($c['approved'] ?? 0), 'pending' => (int)($c['pending'] ?? 0), 'existing' => count(array_filter(wln_map($pdo), fn($x) => $x > 0)), 'rejected' => (int)($c['rejected'] ?? 0), 'not_made' => count($pack) - $made, 'utility' => $util, 'relabelled' => $rel, 'left' => count($pack) - (int)($c['approved'] ?? 0)]];
    $o['customers'] = ['identified' => (int)$pdo->query("SELECT COUNT(*) FROM wa_line_cust")->fetchColumn(), 'active' => (int)$pdo->query("SELECT COUNT(*) FROM wa_line_cust WHERE status = 'active'")->fetchColumn(), 'replied' => (int)$pdo->query("SELECT COUNT(*) FROM wa_line_cust WHERE status = 'replied'")->fetchColumn(), 'left' => (int)$pdo->query("SELECT COUNT(*) FROM wa_line_cust WHERE status = 'done'")->fetchColumn(),
        'got_message' => (int)$pdo->query("SELECT COUNT(DISTINCT phone) FROM wa_line_plan WHERE status = 'sent'")->fetchColumn(), 'planned_rows' => (int)$pdo->query("SELECT COUNT(*) FROM wa_line_plan WHERE status = 'planned'")->fetchColumn()];
    $o['sending'] = ['sent' => (int)$pdo->query("SELECT COUNT(*) FROM wa_line_plan WHERE status = 'sent'")->fetchColumn(), 'failed' => (int)$pdo->query("SELECT COUNT(*) FROM wa_line_plan WHERE status = 'failed'")->fetchColumn(), 'delivered' => 0, 'read' => 0, 'buttons' => 0];
    try { $o['sending']['rescued'] = (int)$pdo->query("SELECT COUNT(*) FROM wa_line_plan WHERE status = 'sent' AND why LIKE 'utility rescue%'")->fetchColumn(); } catch (Throwable $e) { }
    $o['round'] = json_decode((string)setting_get($pdo, 'wl_last_round', ''), true) ?: null;
    $o['health'] = json_decode((string)setting_get($pdo, 'wl_issues', ''), true) ?: ['at' => '', 'fixed' => [], 'issues' => []];
    $o['orders'] = ['orders' => 0, 'buyers' => 0, 'revenue' => 0];
    if ($withOrders && $o['sending']['sent'] > 0) { try { $r = wl_report($pdo, 30); foreach ($r['steps'] as $x) { $o['sending']['delivered'] += $x['delivered']; $o['sending']['buttons'] += $x['taps']; $o['orders']['orders'] += $x['orders']; $o['orders']['revenue'] += $x['revenue']; } foreach ($r['topics'] as $t) $o['orders']['buyers'] += $t['buyers']; } catch (Throwable $e) { } }
    return $o;
}
/** The self-check, every 10 minutes. Fixes what can be fixed by itself and writes down what cannot: the list is shown on the screen (wl_status → issues).
 *  fixed: old Drip switched on again by someone · button cards missing / changed · messages not made · customers waiting because a message never reached Meta.
 *  reported: rejected messages (text must be changed), Meta turned a message into marketing, many failed sends, nothing sent for hours although due, the engine not running. */
function wl_heal(PDO $pdo): array
{
    $fix = []; $bad = []; $cfg = wl_cfg($pdo); if ($cfg['started'] === '') return ['fixed' => $fix, 'issues' => [['level' => 'info', 'text' => 'The Lineup has not started yet (it starts by itself on the next engine round).']]];
    $dj = json_decode((string)setting_get($pdo, 'wd_cfg', ''), true); if (is_array($dj) && (string)($dj['mode'] ?? '') !== 'off') { wl_drip_off($pdo); $fix[] = 'The old 7-Day Drip was switched on again: switched off.'; }
    if (count(wl_tpl_ids($pdo)) < count(wl_pack())) { $r = wl_make_templates($pdo); if ($r['made']) $fix[] = $r['made'] . ' missing messages made and sent to Meta.'; }
    if (function_exists('wkw_cfg')) { $have = []; foreach (wkw_cfg($pdo)['rules'] as $x) $have[(string)($x['id'] ?? '')] = !empty($x['on']); $miss = 0; foreach (wl_pack() as $k => $m) if ((string)($m['free'] ?? '') !== '' && empty($have[$k])) $miss++; if ($miss) { wl_install_kw($pdo); $fix[] = $miss . ' button answers were missing or off: put back.'; } }
    $PK = wl_pack(); foreach (wl_tpl_status($pdo) as $k => $st) if ($st === 'rejected') { $extra = !empty($PK[$k]['of']);
        $bad[] = ['level' => 'warn', 'text' => $k . ' was REJECTED by Meta — change its words in Pre-made messages' . ($extra ? ' (only an extra wording: nothing is blocked)' : ' — until then no message is sent')]; }
    $rel = (int)wl_status($pdo, false)['messages']['relabelled']; if ($rel) $bad[] = ['level' => 'info', 'text' => $rel . ' of the shop\'s approved messages the Lineup uses are counted as MARKETING by Meta (₹1.09 instead of ₹0.15 each). An approved message\'s words cannot be changed; a utility one can replace it as soon as Meta lets new utility messages be made.'];
    try { $sc = json_decode((string)setting_get($pdo, 'wl_scores', ''), true); if (is_array($sc)) foreach (wl_pack() as $k => $m) { if (empty($m['of'])) continue; $base = (string)$m['of']; if ((int)($sc[$k][0] ?? 0) >= 150 && (int)($sc[$k][2] ?? 0) === 0 && max((int)($sc[$base][2] ?? 0), 0) >= 3) $bad[] = ['level' => 'info', 'text' => 'Wording ' . $k . ' is not used any more: no order in ' . (int)$sc[$k][0] . ' delivered while ' . $base . ' got ' . (int)$sc[$base][2] . ' (stop-loss).']; } } catch (Throwable $e) { }
    $f = $pdo->prepare("SELECT why, COUNT(*) n FROM wa_line_plan WHERE status = 'failed' AND sent_at IS NULL GROUP BY why ORDER BY n DESC LIMIT 3"); $f->execute(); foreach ($f->fetchAll() as $r) if ((int)$r['n'] >= 5) $bad[] = ['level' => 'warn', 'text' => $r['n'] . ' sends failed: ' . $r['why']];
    $d = $pdo->prepare("SELECT COUNT(*) FROM wa_line_plan p JOIN wa_line_cust c ON c.phone = p.phone WHERE p.status = 'planned' AND c.status = 'active' AND p.due_at <= ?"); $d->execute([date('Y-m-d H:i:s', time() - 3 * 3600)]); $due = (int)$d->fetchColumn();
    if ($due > 0) { $why = wl_ready($pdo) ? 'nobody can send (no number has room, or every customer is waiting for a rule: person chatting / campaign today)' : 'waiting for Meta to approve all the messages'; $bad[] = ['level' => $due > 50 ? 'warn' : 'info', 'text' => $due . ' messages are 3+ hours late: ' . $why]; }
    $last = (int)strtotime((string)setting_get($pdo, 'wl_snap_at', '')); [, $h] = wl_ist(time()); $tk = (int)strtotime((string)setting_get($pdo, 'wl_tick_at', '')); if ($tk > 0 && $tk < time() - 1800 && $h >= $cfg['from'] && $h < $cfg['to']) $bad[] = ['level' => 'warn', 'text' => 'The engine has not run the Lineup for ' . round((time() - $tk) / 60) . ' minutes'];
    setting_set($pdo, 'wl_issues', json_encode(['at' => date('Y-m-d H:i:s'), 'fixed' => $fix, 'issues' => $bad], JSON_UNESCAPED_UNICODE)); if ($fix) wa_log($pdo, 'engine', true, 'Lineup self-check fixed: ' . implode(' | ', $fix));
    return ['fixed' => $fix, 'issues' => $bad];
}
/** The status as one short phone notification (Admin / HR; the same tag replaces the last one, so they do not pile up). */
function wl_push(PDO $pdo, array $st): int
{
    if (!function_exists('ct_push') || !function_exists('wq_admin_ids')) return 0; $c = wl_cfg($pdo); $age = time() - (int)strtotime($c['started']); $bad = 0; foreach (($st['health']['issues'] ?? []) as $x) if (($x['level'] ?? '') === 'warn') $bad++;
    // owner 21 Nov: every 10 minutes at first (the first 6 hours), then every half hour (until 48 hours), then only when the self-check warns
    $gap = $age <= 6 * 3600 ? 9 * 60 : ($age <= 48 * 3600 ? 29 * 60 : ($bad ? 29 * 60 : 0)); if ($gap === 0) return 0;
    if ((int)strtotime((string)setting_get($pdo, 'wl_push_at', '')) > time() - $gap) return 0; setting_set($pdo, 'wl_push_at', date('Y-m-d H:i:s'));
    $M = $st['messages']; $K = $st['customers']; $G = $st['sending']; $O = $st['orders'];
    $body = 'Msgs made ' . $M['made'] . '/' . $M['total'] . ' · in Meta ' . $M['in_meta'] . ' · approved ' . $M['approved'] . ' · utility ' . $M['utility'] . ' · left ' . $M['left'] . "\n" . 'Customers ' . $K['identified'] . ' · got msg ' . $K['got_message'] . ' · sent ' . $G['sent'] . ' · orders ' . $O['orders'] . ' · cost today ₹' . (isset($st['cost_today']) ? $st['cost_today'] : '0') . ($bad ? "\n" . '⚠ ' . $bad . ' issue(s): open Lineup' : '');
    try { return (int)ct_push($pdo, wq_admin_ids($pdo), '🧵 Lineup status', $body, 'campaigns.html', 'hrms-lineup'); } catch (Throwable $e) { return 0; }
}
/** Every 10 minutes the engine writes the status down, so the owner sees the whole day as a table (kept 14 days). */
function wl_snap(PDO $pdo, bool $force = false): bool
{
    $last = (int)strtotime((string)setting_get($pdo, 'wl_snap_at', '')); if (!$force && $last > time() - 10 * 60) return false;
    if (!$force && function_exists('wa_lock') && !wa_lock($pdo, 'wlsnap', 60)) return false; setting_set($pdo, 'wl_snap_at', date('Y-m-d H:i:s'));
    try { $r = wl_report($pdo, 30); $sc = []; foreach ($r['keys'] as $k => $c) $sc[$k] = [(int)$c['delivered'], (float)$c['score'], (int)$c['orders']]; setting_set($pdo, 'wl_scores', json_encode($sc)); } catch (Throwable $e) { }   // what the picker (wl_pick) reads: delivered + score of every wording
    try { wl_suggest($pdo); } catch (Throwable $e) { }   // once a day: the winning sentences of the guidebook
    try { wl_topics_refresh($pdo); } catch (Throwable $e) { }   // a new topic goes live when its 4 messages are approved
    try { wl_learn_night($pdo); } catch (Throwable $e) { }   // once a night: days, new wordings (to Meta), sentences
    try { wl_heal($pdo); } catch (Throwable $e) { wa_log($pdo, 'engine', false, 'lineup heal: ' . $e->getMessage()); }
    $st = wl_status($pdo); try { [$td0] = wl_ist(time()); $st['cost_today'] = wl_summary($pdo, (int)strtotime(function_exists('wa_bizday_start') ? wa_bizday_start($pdo) : date('Y-m-d 00:00:00')))['cost']; } catch (Throwable $e) { }
    $pdo->prepare("INSERT INTO wa_line_snap (at, j) VALUES (?, ?)")->execute([date('Y-m-d H:i:s'), json_encode($st, JSON_UNESCAPED_UNICODE)]);
    try { wl_push($pdo, $st); } catch (Throwable $e) { }
    if (mt_rand(1, 30) === 1) $pdo->prepare("DELETE FROM wa_line_snap WHERE at < ?")->execute([date('Y-m-d H:i:s', time() - 14 * 86400)]); return true;
}
function wl_snaps(PDO $pdo, int $n = 36): array { $o = []; foreach ($pdo->query("SELECT at, j FROM wa_line_snap ORDER BY id DESC LIMIT " . (int)$n)->fetchAll() as $r) { $j = json_decode((string)$r['j'], true); if (is_array($j)) { $j['at'] = (string)$r['at']; $o[] = $j; } } return $o; }
/** A customer's answer that is a "no": Stop / unsubscribe / Not now / No thanks (the whole message). It is not counted as a reply (owner, 20 Nov: "Not now is not wanted in Replies"). */
function wl_is_decline(string $body): bool
{
    return (bool)preg_match('/^\s*(stop|unsubscribe|band karo|band kro|no more|not now|no thanks?|no thank you|abhi nahi|abhi nahin|nahi chahiye|nahin chahiye)\s*[.!]*\s*$/iu', $body);
}
/** The outside look (the card on the Campaigns page): what happened since $from — messages sent / delivered / read / failed, how many people answered (a button tap or any message), orders and revenue credited to the Lineup,
 *  how many went as Utility and how many as plain (marketing) messages, and what they cost (the shop's own rates, wa_team_cfg). */
function wl_summary(PDO $pdo, int $from): array
{
    $o = ['sent' => 0, 'delivered' => 0, 'read' => 0, 'failed' => 0, 'replied' => 0, 'taps' => 0, 'orders' => 0, 'buyers' => 0, 'revenue' => 0, 'utility' => 0, 'plain' => 0, 'cost_utility' => 0.0, 'cost_plain' => 0.0, 'cost' => 0.0, 'rate_u' => 0.0, 'rate_m' => 0.0];
    $tc = function_exists('wa_team_cfg') ? wa_team_cfg($pdo) : ['rate_marketing' => 1.09, 'rate_utility' => 0.15]; $o['rate_u'] = (float)$tc['rate_utility']; $o['rate_m'] = (float)$tc['rate_marketing'];
    $f = date('Y-m-d H:i:s', $from); $ids = wln_eff_ids($pdo); $cat = [];
    $q = $pdo->prepare("SELECT phone, tpl_key, tpl_id, sent_at, wamid, status FROM wa_line_plan WHERE status IN ('sent','failed') AND COALESCE(sent_at, ?) >= ?"); $q->execute([$f, $f]); $rows = $q->fetchAll(); $sent = [];
    $want = array_map('intval', array_values($ids)); foreach ($rows as $r) if ((int)$r['tpl_id'] > 0) $want[] = (int)$r['tpl_id']; $want = array_values(array_unique(array_filter($want)));
    if ($want) { try { foreach ($pdo->query("SELECT id, category, relabelled_at FROM wa_templates WHERE id IN (" . implode(',', $want) . ")")->fetchAll() as $r) $cat[(int)$r['id']] = (strtoupper((string)$r['category']) === 'UTILITY' && empty($r['relabelled_at'])); } catch (Throwable $e) { } }
    foreach ($rows as $r) { if ($r['status'] === 'failed') { $o['failed']++; continue; } $o['sent']++; $tid = (int)$r['tpl_id'] > 0 ? (int)$r['tpl_id'] : (int)($ids[(string)$r['tpl_key']] ?? 0); if (!empty($cat[$tid])) $o['utility']++; else $o['plain']++; $sent[] = $r; }
    $o['cost_utility'] = round($o['utility'] * $o['rate_u'], 2); $o['cost_plain'] = round($o['plain'] * $o['rate_m'], 2); $o['cost'] = round($o['cost_utility'] + $o['cost_plain'], 2);
    $wm = array_filter(array_column($sent, 'wamid')); $st = [];
    foreach (array_chunk($wm, 400) as $ch) { $x = $pdo->prepare("SELECT wamid, status FROM wa_messages WHERE wamid IN (" . implode(',', array_fill(0, count($ch), '?')) . ")"); $x->execute($ch); foreach ($x->fetchAll() as $r) $st[(string)$r['wamid']] = (string)$r['status']; }
    foreach ($sent as $r) { $x = $st[(string)$r['wamid']] ?? ''; if (in_array($x, ['delivered', 'read'], true)) $o['delivered']++; if ($x === 'read') $o['read']++; }
    // Meta does NOT bill a message whose receipt says failed (131049 and the other blocks): the cost counts only the rest (owner 22 Nov: the card said Rs 32,700 for a day that really cost about Rs 13,500)
    $__fu = 0; $__fp = 0; foreach ($sent as $r) { if (($st[(string)$r['wamid']] ?? '') !== 'failed') continue; $tid = (int)$r['tpl_id'] > 0 ? (int)$r['tpl_id'] : (int)($ids[(string)$r['tpl_key']] ?? 0); if (!empty($cat[$tid])) $__fu++; else $__fp++; }
    $o['not_billed'] = $__fu + $__fp; $o['utility'] -= $__fu; $o['plain'] -= $__fp; $o['cost_utility'] = round($o['utility'] * $o['rate_u'], 2); $o['cost_plain'] = round($o['plain'] * $o['rate_m'], 2); $o['cost'] = round($o['cost_utility'] + $o['cost_plain'], 2);
    $byP = []; foreach ($sent as $r) $byP[(string)$r['phone']][] = (int)strtotime((string)$r['sent_at']);
    if ($byP) { $btn = []; foreach (wl_pack() as $k => $m) { $btn[mb_strtolower(trim($m['button']))] = 1; if (!empty($m['button2'])) $btn[mb_strtolower(trim($m['button2']))] = 1; } $rep = []; $tap = [];
        foreach (array_chunk(array_keys($byP), 400) as $ch) { $x = $pdo->prepare("SELECT phone, body, mtype, ts FROM wa_messages WHERE dir = 'in' AND ts >= ? AND phone IN (" . implode(',', array_fill(0, count($ch), '?')) . ")"); $x->execute(array_merge([$f], $ch));
            foreach ($x->fetchAll() as $r) { if (wl_is_decline((string)$r['body'])) continue; $t = (int)strtotime((string)$r['ts']); foreach ($byP[(string)$r['phone']] ?? [] as $st0) if ($t > $st0 && $t <= $st0 + 2 * 86400) { $rep[(string)$r['phone']] = 1; if (isset($btn[mb_strtolower(trim((string)$r['body']))])) $tap[(string)$r['phone'] . '|' . $st0] = 1; break; } } }
        if ($rep) { $__ar = wa_autoreply_phones($pdo, array_keys($rep)); foreach ($__ar as $__p => $__x) { unset($rep[$__p]); foreach (array_keys($tap) as $__k) if (strpos($__k, $__p . '|') === 0) unset($tap[$__k]); } }   // another business's auto-reply is not a customer reply
        $o['replied'] = count($rep); $o['taps'] = count($tap); }
    $ord = []; try { $x = $pdo->prepare("SELECT phone, created_at, total FROM shop_orders WHERE COALESCE(tags, '') NOT LIKE '%wa-rx%' AND created_at >= ? AND phone IS NOT NULL AND phone != '' LIMIT 200000"); $x->execute([$f]);
        foreach ($x->fetchAll() as $r) { $k = function_exists('wa_key') ? wa_key($r['phone']) : substr(preg_replace('/\D+/', '', (string)$r['phone']), -10); if ($k !== '' && isset($byP[$k])) $ord[$k][] = [(int)strtotime((string)$r['created_at']), (float)$r['total']]; } } catch (Throwable $e) { }
    $buy = []; foreach ($ord as $k => $list) foreach ($list as [$ot, $tot]) foreach ($byP[$k] as $st0) if ($st0 < $ot && $ot <= $st0 + 7 * 86400) { $o['orders']++; $o['revenue'] += (int)round($tot); $buy[$k] = 1; break; }
    $o['buyers'] = count($buy); $o['offers'] = 0; $o['offer_orders'] = 0; $o['offer_revenue'] = 0;
    try { $oc = $pdo->prepare("SELECT phone, MIN(at) FROM wa_offer WHERE ok = 1 AND at >= ? GROUP BY phone"); $oc->execute([$f]); $ofr = $oc->fetchAll(PDO::FETCH_NUM); $o['offers'] = count($ofr);   // 🎯 price offers sent (wa_offer.php): customers; and the orders that came AFTER an offer (within 7 days), so they show in the Orders number too
        if ($ofr) { $om = []; foreach ($ofr as $r) $om[substr(preg_replace('/\D+/', '', (string)$r[0]), -10)] = (int)strtotime((string)$r[1]); $x = $pdo->prepare("SELECT phone, created_at, total FROM shop_orders WHERE COALESCE(tags, '') NOT LIKE '%wa-rx%' AND created_at >= ? AND phone IS NOT NULL AND phone != ''"); $x->execute([$f]); $seen = [];
            foreach ($x->fetchAll(PDO::FETCH_ASSOC) as $r) { $k = substr(preg_replace('/\D+/', '', (string)$r['phone']), -10); $ot = (int)strtotime((string)$r['created_at']); if (isset($om[$k]) && !isset($seen[$k]) && $ot > $om[$k] && $ot <= $om[$k] + 7 * 86400) { $seen[$k] = 1; $o['offer_orders']++; $o['offer_revenue'] += (int)round((float)$r['total']); } } }
    } catch (Throwable $e) { }
    return $o;
}
/** Who replied (the same people the Replies number counts: an answer within 2 days of a Lineup message, a "no" like Stop / Not now left out): newest-waiting first. Returns [rows, more]. */
function wl_repliers(PDO $pdo, int $from, int $limit = 600): array
{
    $f = date('Y-m-d H:i:s', $from); $q = $pdo->prepare("SELECT phone, sent_at FROM wa_line_plan WHERE status = 'sent' AND COALESCE(sent_at, ?) >= ?"); $q->execute([$f, $f]); $byP = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $byP[(string)$r['phone']][] = (int)strtotime((string)$r['sent_at']);
    $last = []; foreach (array_chunk(array_keys($byP), 400) as $ch) {
        $x = $pdo->prepare("SELECT phone, body, mtype, ts FROM wa_messages WHERE dir = 'in' AND ts >= ? AND phone IN (" . implode(',', array_fill(0, count($ch), '?')) . ") ORDER BY id"); $x->execute(array_merge([$f], $ch));
        foreach ($x->fetchAll(PDO::FETCH_ASSOC) as $r) { if (wl_is_decline((string)$r['body'])) continue; $t = (int)strtotime((string)$r['ts']); foreach ($byP[(string)$r['phone']] ?? [] as $st0) if ($t > $st0 && $t <= $st0 + 2 * 86400) { $last[(string)$r['phone']] = ['t' => $t, 'b' => (string)$r['body'], 'm' => (string)$r['mtype']]; break; } }
    }
    foreach (wa_autoreply_phones($pdo, array_keys($last)) as $__p => $__x) unset($last[$__p]);   // another business's auto-reply is not a customer reply
    $info = []; foreach (array_chunk(array_keys($last), 400) as $ch) { $c = $pdo->prepare("SELECT phone, name, assigned_emp, last_in_at, last_out_at, status, optout FROM wa_contacts WHERE phone IN (" . implode(',', array_fill(0, count($ch), '?')) . ")"); $c->execute($ch); foreach ($c->fetchAll(PDO::FETCH_ASSOC) as $r) $info[(string)$r['phone']] = $r; }
    $nm = function_exists('employee_names_by_id') ? employee_names_by_id($pdo) : []; $rows = [];
    foreach ($last as $ph => $l) { $c = $info[$ph] ?? []; $answered = !empty($c['last_out_at']) && (string)$c['last_out_at'] >= (string)($c['last_in_at'] ?? ''); $emp = (int)($c['assigned_emp'] ?? 0);
        $rows[] = ['phone' => $ph, 'name' => (string)($c['name'] ?? ''), 'text' => mb_substr(($l['b'] !== '' ? $l['b'] : '[' . $l['m'] . ']'), 0, 90), 'at' => date('Y-m-d H:i:s', $l['t']), 'wait' => !$answered, 'emp' => $emp, 'holder' => $emp > 0 ? (string)($nm[$emp] ?? '') : '', 'closed' => ((string)($c['status'] ?? '') === 'closed')]; }
    usort($rows, function ($a, $b) { return [(int)$b['wait'], $b['at']] <=> [(int)$a['wait'], $a['at']]; });
    return [array_slice($rows, 0, $limit), count($rows) > $limit, count($rows)];
}
/** The picture the owner looks at: customers by topic and status, how many go today / tomorrow (by hour), the templates, the old drip. */
function wl_overview(PDO $pdo, bool $fresh = false): array
{
    // the Lineup page and the Lineup card read it often (wa.line_get / wa.line_card: 3 heavy counts over the whole plan each time): one shared copy per 45 s
    if (!$fresh && function_exists('hrms_memo')) return hrms_memo('wl_overview45', 45, function () use ($pdo) { return wl_overview_calc($pdo); });
    return wl_overview_calc($pdo);
}
function wl_overview_calc(PDO $pdo): array
{
    $cfg = wl_cfg($pdo); $o = ['cfg' => $cfg, 'topics' => wl_topics(), 'by_topic' => [], 'board' => [], 'tomorrow' => ['total' => 0, 'by_topic' => [], 'by_hour' => []], 'today' => ['total' => 0, 'sent' => 0, 'by_topic' => [], 'left_by_hour' => []], 'left' => [], 'tpl' => [], 'now' => date('Y-m-d H:i')];
    foreach ($pdo->query("SELECT topic, status, COUNT(*) n FROM wa_line_cust GROUP BY topic, status")->fetchAll() as $r) $o['by_topic'][$r['topic']][$r['status']] = (int)$r['n'];
    foreach ($pdo->query("SELECT left_why, COUNT(*) n FROM wa_line_cust WHERE left_why <> '' GROUP BY left_why")->fetchAll() as $r) $o['left'][$r['left_why']] = (int)$r['n'];
    foreach ($pdo->query("SELECT p.topic, p.step, COUNT(*) n FROM wa_line_plan p JOIN wa_line_cust c ON c.phone = p.phone WHERE p.status = 'planned' AND c.status = 'active' GROUP BY p.topic, p.step")->fetchAll() as $r) $o['board'][$r['topic']][(int)$r['step']] = (int)$r['n'];
    [$td] = wl_ist(time()); $tm = date('Y-m-d', strtotime($td . ' +1 day'));
    $q = $pdo->prepare("SELECT p.topic, p.due_at, p.status FROM wa_line_plan p JOIN wa_line_cust c ON c.phone = p.phone WHERE p.due_at >= ? AND p.due_at < ? AND p.status IN ('planned','sent') AND (c.status = 'active' OR p.status = 'sent')");
    $q->execute([date('Y-m-d H:i:s', time() - 86400), date('Y-m-d H:i:s', time() + 3 * 86400)]);
    foreach ($q->fetchAll() as $r) { [$d, $hh] = wl_ist((int)strtotime((string)$r['due_at']));
        if ($d === $td) { if ($r['status'] === 'planned') $o['today']['left_by_hour'][$hh] = ($o['today']['left_by_hour'][$hh] ?? 0) + 1; $o['today']['total']++; if ($r['status'] === 'sent') $o['today']['sent']++; $o['today']['by_topic'][$r['topic']] = ($o['today']['by_topic'][$r['topic']] ?? 0) + 1; }
        elseif ($d === $tm) { $o['tomorrow']['total']++; $o['tomorrow']['by_topic'][$r['topic']] = ($o['tomorrow']['by_topic'][$r['topic']] ?? 0) + 1; $o['tomorrow']['by_hour'][$hh] = ($o['tomorrow']['by_hour'][$hh] ?? 0) + 1; } }
    $o['by_day'] = []; try { foreach ($pdo->query("SELECT DATE(anchor_at) d, COUNT(*) n, SUM(status = 'active') a, SUM(status = 'replied') r, SUM(status = 'done') x FROM wa_line_cust GROUP BY DATE(anchor_at) ORDER BY d")->fetchAll() as $r) $o['by_day'][] = ['day' => (string)$r['d'], 'n' => (int)$r['n'], 'active' => (int)$r['a'], 'replied' => (int)$r['r'], 'done' => (int)$r['x']]; } catch (Throwable $e) { }   // customers by the day they came in
    ksort($o['tomorrow']['by_hour']); ksort($o['today']['left_by_hour']); $o['calendar'] = wl_calendar($pdo); $o['suggest'] = json_decode((string)setting_get($pdo, 'wl_suggest', ''), true) ?: ['at' => '', 'items' => []]; $o['learn_log'] = json_decode((string)setting_get($pdo, 'wl_learn_log', ''), true) ?: []; $o['extras'] = array_map(fn($e) => ['key' => $e['key'], 'of' => $e['of'] ?? '', 'body' => $e['body'], 'at' => $e['at'] ?? ''], (array)(json_decode((string)setting_get($pdo, 'wl_extra', ''), true) ?: [])); $o['days_now'] = wl_days(); $o['ready'] = wl_ready($pdo); $o['status'] = wl_status($pdo); [$td0] = wl_ist(time()); $o['summary'] = ['today' => wl_summary($pdo, (int)strtotime(function_exists('wa_bizday_start') ? wa_bizday_start($pdo) : date('Y-m-d 00:00:00'))), 'total' => wl_summary($pdo, (int)strtotime($cfg['started'] ?: 'now') - 60)]; $o['snaps'] = wl_snaps($pdo, 36); $o['tpl'] = wl_tpl_status($pdo); $o['tpl_counts'] = array_count_values($o['tpl']);
    $o['guide'] = ['live' => false, 'excerpt' => '']; try { if (function_exists('wk_guide_text')) { $g = wk_guide_text($pdo, 1500); $o['guide'] = ['live' => $g !== '', 'excerpt' => $g]; } } catch (Throwable $e) { }   // the approved guidebook: the owner reads the lineup messages against it
    $dj = json_decode((string)setting_get($pdo, 'wd_cfg', ''), true); $o['old_drip'] = is_array($dj) ? (string)($dj['mode'] ?? 'manual') : 'manual';
    return $o;
}
/** THE DAILY LEARNING (owner, 21 Nov: "the learning changes the days, the messages and the templates by itself and they go to Meta for approval on their own").
 *  Once a night (02:00-05:00 IST, one round) — nothing here touches a customer directly:
 *   1. DAYS: with 300+ delivered on the steps, a step whose orders per delivered are less than 35% of step 1's moves one day later, one that is more than 1.6x the average of its two neighbours moves one day earlier
 *      (the gap to the next step must stay at least 1 day; one move per step per week; its planned rows move with it). Written to wl_days, logged.
 *   2. WORDS: for the step with the most delivered messages and the fewest wordings (3 at most) Claude writes ONE new wording from the live guidebook's winning lines — a utility message with one name blank, one button, no offer / price words, nothing that repeats an existing wording.
 *      It must pass the same checks as the hand-made ones (wl_check_wording); it is added to wl_extra, made as a template and sent to Meta by the normal template maker. Used only when approved on 3+ accounts; the stop-loss removes it if it brings no orders.
 *   3. The suggestions list is refreshed. Every action is written to wl_learn_log (last 40) and shown on the screen. Setting wl_auto_words = 0 switches the writing of new words off (days and stop-loss stay). */
function wl_learn_log(PDO $pdo, string $what): void { $j = json_decode((string)setting_get($pdo, 'wl_learn_log', ''), true); if (!is_array($j)) $j = []; array_unshift($j, ['at' => date('Y-m-d H:i'), 'what' => mb_substr($what, 0, 300)]); setting_set($pdo, 'wl_learn_log', json_encode(array_slice($j, 0, 40), JSON_UNESCAPED_UNICODE)); }
/** The rules a wording must meet (the same as the tests): [ok, why]. $key = the key it would get, $existing = [key => message] to compare the button with. */
function wl_check_wording(array $w, array $existing): array
{
    $body = trim((string)($w['body'] ?? '')); $btn = trim((string)($w['button'] ?? '')); $free = trim((string)($w['free'] ?? ''));
    if (preg_match_all('/\{\{\d+\}\}/', $body) !== 1 || strpos($body, '{{1}}') === false) return [false, 'it must have exactly one blank {{1}}'];
    if (strpos($body, '{{1}}') === 0 || preg_match('/\{\{1\}\}\s*$/', $body)) return [false, 'the blank must not be first or last'];
    if (mb_strlen($body) < 40 || mb_strlen($body) > 320) return [false, 'body length']; if ($btn === '' || mb_strlen($btn) > 25) return [false, 'button length']; if ($free === '' || mb_strlen($free) > 400) return [false, 'free answer length'];
    foreach (wl_banned() as $b) if (stripos($body . ' ' . $btn, $b) !== false) return [false, "contains '$b'"];
    if (preg_match('/(?:rs\.?|₹|inr)\s*\d|\d\s*%|\d{3,}/iu', $body . ' ' . $btn)) return [false, 'no prices, percentages or big numbers in a utility wording'];
    $n = trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($btn))); foreach ($existing as $m) { $o = trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower((string)$m['button']))); if ($o === '' ) continue; if ($o === $n || strpos($o, $n) !== false || strpos($n, $o) !== false) return [false, 'the button text is too like another one']; }
    foreach ($existing as $m) { similar_text(mb_strtolower((string)$m['body']), mb_strtolower($body), $pc); if ($pc > 82) return [false, 'too like an existing wording']; }
    return [true, ''];
}
function wl_days_auto(PDO $pdo, array $report): string
{
    $at = (int)strtotime((string)setting_get($pdo, 'wl_days_at', '2000-01-01')); if ($at > time() - 7 * 86400) return '';
    $by = []; foreach ((array)($report['steps'] ?? []) as $x) { $k = (int)$x['step']; $by[$k] = $by[$k] ?? ['d' => 0, 'o' => 0]; $by[$k]['d'] += (int)$x['delivered']; $by[$k]['o'] += (int)$x['orders']; }
    foreach ([1, 2, 3, 4] as $k) if (($by[$k]['d'] ?? 0) < 300) return ''; if (($by[1]['o'] ?? 0) < 1) return '';
    $r = []; foreach ($by as $k => $c) $r[$k] = $c['d'] >= 300 ? $c['o'] / $c['d'] : null; $d = wl_days(); $move = null;
    foreach ([2, 3, 4, 5, 6, 7, 8, 9, 10, 11] as $k) { if ($r[$k] === null || !isset($d[$k + 1]) || !isset($d[$k - 1])) continue;
        $nb = array_filter([$r[$k - 1] ?? null, $r[$k + 1] ?? null], fn($x) => $x !== null); $avg = $nb ? array_sum($nb) / count($nb) : null;
        if ($k <= 4 && $r[$k] < $r[1] * 0.35 && $d[$k] + 1 < $d[$k + 1]) { $move = [$k, 1, 'brings ' . round(100 * $r[$k], 2) . ' orders per 100 delivered against ' . round(100 * $r[1], 2) . ' for step 1']; break; }
        if ($avg !== null && $avg > 0 && $r[$k] > $avg * 1.6 && $d[$k] - 1 > $d[$k - 1]) { $move = [$k, -1, 'brings ' . round(100 * $r[$k], 2) . ' orders per 100 delivered, 1.6x its neighbours']; break; } }
    setting_set($pdo, 'wl_days_at', date('Y-m-d')); if (!$move) return 'days: the steps look alike, no day moved';
    [$k, $dl, $why] = $move; $d[$k] += $dl; setting_set($pdo, 'wl_days', json_encode(array_values($d))); wl_days($d);
    try { $pdo->prepare("UPDATE wa_line_plan SET due_at = " . (strpos((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME), 'sqlite') !== false ? "datetime(due_at, ?)" : "DATE_ADD(due_at, INTERVAL ? DAY)") . " WHERE step = ? AND status = 'planned'")->execute([strpos((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME), 'sqlite') !== false ? ($dl . ' day') : $dl, $k]); } catch (Throwable $e) { }
    return 'days: step ' . $k . ' moved to day ' . $d[$k] . ' (' . $why . ')';
}
function wl_new_word(PDO $pdo, array $report): string
{
    if ((string)setting_get($pdo, 'wl_auto_words', '1') === '0') return '';
    if (!function_exists('wcr_ai')) return 'words: Claude is not available on this server';
    $extra = json_decode((string)setting_get($pdo, 'wl_extra', ''), true); if (!is_array($extra)) $extra = []; if (count($extra) >= 30) return 'words: 30 written wordings already, no more';
    $made = 0; foreach ($extra as $e) if (substr((string)($e['at'] ?? ''), 0, 10) === date('Y-m-d')) $made++; if ($made >= 3) return '';
    $P = wl_pack(); $cnt = []; foreach ($P as $k => $m) { $b = $m['of'] ?? $k; $cnt[$b] = ($cnt[$b] ?? 0) + 1; }
    // OWNER 21 Nov: the WEAKEST message gets the new wording (the group whose best wording scores lowest, 150+ delivered, at most 4 wordings), written in the style of the WINNING messages
    $grp = []; foreach ((array)($report['keys'] ?? []) as $k => $c) { $b = $P[$k]['of'] ?? $k; if (!isset($P[$b]) || !empty($P[$b]['pref'])) continue; $grp[$b]['d'] = ($grp[$b]['d'] ?? 0) + (int)$c['delivered']; $grp[$b]['s'] = max($grp[$b]['s'] ?? 0, (float)$c['score']); }
    $best = null; foreach ($grp as $b => $g) { if ($g['d'] < 150 || ($cnt[$b] ?? 1) >= 4) continue; if ($best === null || $g['s'] < $best[1]) $best = [$b, $g['s']]; }
    $win = []; $ks = (array)($report['keys'] ?? []); uasort($ks, fn($x, $y) => $y['score'] <=> $x['score']); foreach ($ks as $k => $c) { if (count($win) >= 3) break; if ((int)$c['delivered'] >= 150 && isset($P[$k]) && empty($P[$k]['pref'])) $win[] = '- ' . $P[$k]['body'] . ' [button: ' . $P[$k]['button'] . ']'; }
    if (!$best) return 'words: no step has 100 delivered yet, nothing new is written';
    $base = $best[0]; $bm = $P[$base]; $ex = []; foreach ($P as $k => $m) if (($m['of'] ?? $k) === $base) $ex[$k] = $m;
    $gb = ''; try { $g = $pdo->query("SELECT body FROM lib_guide WHERE status = 'live' ORDER BY version DESC LIMIT 1")->fetchColumn(); if ($g) { $j = json_decode((string)$g, true); if (is_array($j)) $gb = json_encode(['do' => array_slice((array)($j['do'] ?? []), 0, 8), 'openers' => array_slice((array)($j['openers'] ?? []), 0, 5), 'followups' => array_slice((array)($j['followups'] ?? []), 0, 4)], JSON_UNESCAPED_UNICODE); } } catch (Throwable $e) { }
    $role = [1 => 'the first message, 24 hours after the customer stopped chatting', 2 => 'day 2: a gentle second message', 3 => 'day 3: a question to move the chat on', 4 => 'day 4: a light nudge', 5 => 'day 6', 6 => 'day 8', 7 => 'day 10', 8 => 'day 15: a small first size suggestion', 9 => 'day 18', 10 => 'day 22: help with address / payment', 11 => 'day 26', 12 => 'day 30: the polite last message'][(int)$bm['step']] ?? '';
    $sys = 'You write ONE new WhatsApp UTILITY message wording for a perfume shop (TM Perfume House), in the same Hinglish (Hindi in Roman letters) as the examples. Rules: exactly one blank {{1}} (the customer first name) in the middle of the text, never first or last; 40-300 characters; NO prices, no percentages, no discount / offer / free / sale / special words; it answers or follows up a customer who asked; one quick-reply button text of 2-4 words (max 25 characters) that is different from every existing button; plus the free answer that goes out when the button is tapped (max 350 characters, warm, asks for the perfume name / size, no price). It must NOT repeat any existing wording. META RULE (22 Nov: Meta turned 6 of our step-2 messages into MARKETING because they did not refer to the customer\'s own request): the message MUST start by referring to what HE asked or did ("Aapne ... ke baare mein poocha tha", "Aapke sawal ke jawab mein", "Aapki request par") and then give the information or ask the one question that continues HIS request; never a general promotion, never an invitation to browse. Use what wins in real chats (given). Return only JSON {"body": "...", "button": "...", "free": "..."}.';
    $usr = "Step: " . $bm['topic'] . ' step ' . $bm['step'] . ' (' . $role . ")\nExisting wordings of this step (do not repeat):\n" . implode("\n", array_map(fn($k, $m) => '- ' . $m['body'] . ' [button: ' . $m['button'] . ']', array_keys($ex), $ex)) . "\nAll buttons in use: " . implode(' | ', array_unique(array_map(fn($m) => (string)$m['button'], $P))) . "\nWhat wins in real chats (live guidebook): " . $gb . "\nOur best performing messages (write in this warm, short style, but different words): \n" . implode("\n", $win);
    $r = wcr_ai($sys, $usr, 900); if (!is_array($r)) return 'words: Claude did not answer (' . (string)($GLOBALS['wcr_ai_why'] ?? '') . ')';
    $w = ['body' => (string)($r['body'] ?? ''), 'button' => (string)($r['button'] ?? ''), 'free' => (string)($r['free'] ?? '')]; [$ok, $why] = wl_check_wording($w, $P); if (!$ok) return 'words: the written wording was refused (' . $why . ')';
    $n = 1; foreach ($extra as $e) if (($e['of'] ?? '') === $base) $n++; $key = substr($base, 0, 14) . '_a' . $n; if (isset($P[$key])) $key = substr($base, 0, 13) . '_a' . $n . mt_rand(1, 9);
    $extra[] = ['key' => $key, 'of' => $base, 'topic' => (string)$bm['topic'], 'step' => (int)$bm['step'], 'body' => $w['body'], 'button' => $w['button'], 'free' => $w['free'], 'at' => date('Y-m-d H:i:s')];
    setting_set($pdo, 'wl_extra', json_encode($extra, JSON_UNESCAPED_UNICODE)); wl_extra_get($extra);
    $mk = ['made' => 0]; try { $mk = wl_make_templates($pdo); } catch (Throwable $e) { }   // made and sent to Meta by the normal template maker (what does not fit Meta's limit now waits in the queue)
    return 'words: new wording ' . $key . ' written for ' . $base . ' and sent to Meta for approval (' . (int)$mk['made'] . ' made): "' . mb_substr($w['body'], 0, 90) . '…"';
}
/** The themes the old data showed to convert well (150 days of chats, 21 Nov: everybody who wrote 5.8% ordered; gift 22%, women 20%, men 13.7%, best-selling 12.2%). The learning adds them one at a time. */
/** Is $ts (a timestamp) inside the season [$from, $to] (month-day strings, may wrap over the new year) or at most $lead days before it starts? */
function wl_in_season(string $from, string $to, int $ts, int $lead = 0): bool
{
    $md = date('m-d', $ts); $ld = date('m-d', $ts + $lead * 86400); $in = function (string $x) use ($from, $to) { return $from <= $to ? ($x >= $from && $x <= $to) : ($x >= $from || $x <= $to); };
    return $in($md) || $in($ld);
}
/** The date (Y-m-d) the season that includes $ts ends. */
function wl_season_end(string $to, int $ts): string { $y = (int)date('Y', $ts); $d = $y . '-' . $to; if ($d < date('Y-m-d', $ts)) $d = ($y + 1) . '-' . $to; return $d; }
function wl_topic_candidates(): array
{
    $c = function (string $label, string $brief, array $words, string $before = '') { return ['label' => $label, 'brief' => $brief, 'words' => $words, 'before' => $before]; };
    return [
        'gift' => $c('Gift', 'a customer who is looking for a perfume as a GIFT (birthday, wedding, anniversary, for someone special)', ['gift', 'gifting', 'gifts', 'present', 'birthday', 'wedding', 'anniversary', 'bhet', 'ગિફ્ટ', 'भेंट', 'उपहार']),
        'women' => $c("Women's", 'a customer who is looking for a perfume for a WOMAN (herself, wife, sister, mother)', ['women', 'womens', 'woman', 'ladies', 'lady', 'female', 'girls', 'wife', 'મહિલા', 'महिला']),
        'sample' => $c('Sample / tester', 'a customer who wants to TRY first: a sample, a tester or a small bottle before buying', ['sample', 'samples', 'tester', 'testers', 'trial', 'try', 'mini', 'small bottle'], 'size'),
        'men' => $c("Men's", 'a customer who is looking for a perfume for a MAN (himself, husband, brother, father)', ['men', 'mens', 'gents', 'male', 'gentleman', 'boys', 'પુરુષ', 'पुरुष']),
        'bestsell' => $c('Best-sellers', 'a customer who asks for the BEST / TOP-SELLING / most recommended perfumes and wants a safe choice', ['best selling', 'bestseller', 'bestsellers', 'top selling', 'popular', 'trending', 'recommend', 'recommendation', 'recommendations']),
        'attar' => $c('Attar / oil', 'a customer who is looking for an ATTAR / perfume oil (alcohol-free, traditional)', ['attar', 'attars', 'itra', 'ittar', 'oil', 'oils', 'alcohol free', 'અત્તર', 'इत्र']),
        'lasting' => $c('Long-lasting', 'a customer who wants a perfume that LASTS LONG / has strong projection', ['lasting', 'longest', 'long lasting', 'long-lasting', 'projection', 'strong', 'beast mode', 'stays']),
        'brand' => $c('Brand / inspired by', 'a customer who asks for a particular famous perfume or brand (inspired-by versions) and wants that scent', ['rasasi', 'elixir', 'hawas', 'creed', 'dior', 'tom ford', 'armaf', 'lattafa', 'afnan', 'sauvage', 'aventus', 'bleu', 'oud wood']),
        'party' => $c('Party / occasion', 'a customer who wants a perfume for a PARTY, night out, date or special occasion', ['party', 'night', 'date', 'club', 'occasion', 'function', 'celebration']),
        'office' => $c('Daily / office', 'a customer who wants a light perfume for DAILY use, office or college', ['office', 'daily', 'everyday', 'college', 'work', 'light', 'fresh', 'summer']),
        'travel' => $c('Travel / mini', 'a customer who wants a small TRAVEL / pocket size perfume', ['travel', 'pocket', 'mini', 'compact', 'small size']),
        'collect' => $c('Collection', 'a customer who wants to see the whole COLLECTION / catalogue / list of perfumes', ['collection', 'catalogue', 'catalog', 'exclusive', 'list', 'all perfumes']),
        'wholesal' => $c('Wholesale / resell', 'a customer who wants to buy in BULK / wholesale / to resell', ['wholesale', 'bulk', 'resell', 'reseller', 'dealer', 'business']),
        'combo' => $c('Combo', 'a customer who asks for COMBO / multi-bottle packs', ['combo', 'combos', 'pack of', 'set of', 'bundle']),
        // SEASON topics (owner 22 Nov): made by themselves a few days before the season starts (no data scan needed), live only inside the season window [from, to] (month-day); the brief forbids any invented offer / price / date
        'wedding' => $c('Wedding season', 'a customer who is buying perfumes for a WEDDING / marriage function (himself, the groom or bride, family, return gifts). Speak of the wedding season in a warm natural way; NO invented offer, discount, price, free item or date', ['shaadi', 'shadi', 'wedding', 'marriage', 'lagan', 'lagn', 'vivah', 'baraat', 'dulha', 'dulhan', 'groom', 'bride', 'engagement', 'sagai', 'reception', 'લગ્ન', 'શાદી', 'शादी', 'विवाह', 'सगाई']) + ['season' => ['11-15', '02-28']],
        'newyear' => $c('New Year', 'a customer who wants a perfume for NEW YEAR / New Year party or as a New Year gift. Speak of the New Year in a warm natural way; NO invented offer, discount, price, free item or date', ['new year', 'newyear', 'happy new year', '2027', 'nye', 'new years', 'नया साल', 'નવું વર્ષ']) + ['season' => ['12-05', '01-15']],
    ];
}
/** A new topic becomes live (its words join the classification) when its 4 messages are approved on 3+ accounts. */
function wl_topics_refresh(PDO $pdo): int
{
    $t = json_decode((string)setting_get($pdo, 'wl_topics_extra', ''), true); if (!is_array($t) || !$t) return 0; $ok = wln_wide_ok($pdo); $n = 0;
    foreach ($t as &$x) { if (!empty($x['until']) && date('Y-m-d') > (string)$x['until']) { if (!empty($x['ready'])) { $x['ready'] = false; $n++; wl_learn_log($pdo, 'topic "' . $x['label'] . '" is over (its season ended ' . $x['until'] . ')'); } continue; }   // a season topic ends with its season
        if (!empty($x['ready'])) continue; $all = true; for ($i = 1; $i <= 4; $i++) if (!in_array('ln_' . $x['key'] . '_' . $i, $ok, true)) $all = false;
        if ($all) { $x['ready'] = true; $n++; wl_learn_log($pdo, 'topic "' . $x['label'] . '" is live: its 4 messages are approved, customers who write about it now get its ladder'); } } unset($x);
    if ($n) { setting_set($pdo, 'wl_topics_extra', json_encode($t, JSON_UNESCAPED_UNICODE)); wl_topics_extra_get($t); }
    return $n;
}
/** THE DATA SCAN (owner, 21 Nov: "make topics for all small things, orders are what matters"): once a night the last 120 days of inbound chats are read and, for every theme of wl_topic_candidates(), the customers who wrote its words and the share that ORDERED within 14 days after their last message are written to wl_theme_stats. wl_new_topic takes the themes in the order of that order rate. */
function wl_theme_scan(PDO $pdo): string
{
    $from = date('Y-m-d H:i:s', time() - 120 * 86400); $msgs = []; $last = [];
    try { $q = $pdo->prepare("SELECT phone, body, ts FROM wa_messages WHERE dir = 'in' AND mtype IN ('text','interactive','button') AND ts >= ? AND body <> '' ORDER BY id DESC LIMIT 400000"); $q->execute([$from]);
        foreach ($q as $r) { $p = (string)$r['phone']; if (!isset($msgs[$p])) $msgs[$p] = []; if (count($msgs[$p]) < 25) $msgs[$p][] = (string)$r['body']; if (!isset($last[$p])) $last[$p] = (int)strtotime((string)$r['ts']); } } catch (Throwable $e) { return 'themes: the scan failed (' . mb_substr($e->getMessage(), 0, 80) . ')'; }
    if (count($msgs) < 500) return 'themes: not enough chats yet (' . count($msgs) . ')';
    $ord = []; try { foreach ($pdo->query("SELECT phone, created_at FROM shop_orders WHERE created_at >= '" . date('Y-m-d H:i:s', time() - 140 * 86400) . "' AND phone IS NOT NULL AND phone <> ''") as $o) { $k = function_exists('wa_key') ? wa_key($o['phone']) : substr(preg_replace('/\D+/', '', (string)$o['phone']), -10); $ord[$k][] = (int)strtotime((string)$o['created_at']); } } catch (Throwable $e) { }
    $ordered = []; $nOrd = 0; foreach ($msgs as $p => $t) { $k = function_exists('wa_key') ? wa_key($p) : substr($p, -10); $ok = false; foreach (($ord[$k] ?? []) as $ot) if ($ot >= $last[$p] - 86400 && $ot <= $last[$p] + 14 * 86400) { $ok = true; break; } $ordered[$p] = $ok; if ($ok) $nOrd++; }
    $out = ['at' => date('Y-m-d H:i:s'), 'overall' => ['n' => count($msgs), 'o' => $nOrd, 'rate' => round(100 * $nOrd / max(1, count($msgs)), 2)], 'themes' => []];
    foreach (wl_topic_candidates() as $key => $c) { $n = 0; $o = 0;
        foreach ($msgs as $p => $t) { $hit = false; foreach ($t as $b) { $nb = ' ' . trim((string)preg_replace('/[^\p{L}\p{N}\p{M}]+/u', ' ', mb_strtolower($b))) . ' '; foreach ($c['words'] as $w) { $w = mb_strtolower($w); if (strpos($nb, ' ' . $w . ' ') !== false || (!preg_match('/^[a-z ]+$/', $w) && strpos($nb, $w) !== false)) { $hit = true; break 2; } } } if ($hit) { $n++; if ($ordered[$p]) $o++; } }
        $out['themes'][$key] = ['n' => $n, 'o' => $o, 'rate' => round(100 * $o / max(1, $n), 2)]; }
    setting_set($pdo, 'wl_theme_stats', json_encode($out, JSON_UNESCAPED_UNICODE));
    return 'themes: scanned ' . count($msgs) . ' customers (' . $out['overall']['rate'] . '% ordered): ' . implode(', ', array_map(fn($k, $v) => $k . ' ' . $v['rate'] . '% of ' . $v['n'], array_keys($out['themes']), $out['themes']));
}
/** One new topic a night (setting wl_auto_topics = 0 stops it): the next theme of wl_topic_candidates() that is not there yet; Claude writes its 4 messages (utility, the rules of wl_check_wording), they go to Meta for approval with the normal template maker. Used only when approved. */
function wl_new_topic(PDO $pdo): string
{
    if ((string)setting_get($pdo, 'wl_auto_topics', '1') === '0') return '';
    if (!function_exists('wcr_ai')) return 'topics: Claude is not available on this server';
    $t = json_decode((string)setting_get($pdo, 'wl_topics_extra', ''), true); if (!is_array($t)) $t = [];
    $waiting = []; foreach ($t as $x) if (empty($x['ready']) && time() - (int)strtotime((string)($x['at'] ?? 'now')) < 4 * 86400) $waiting[] = (string)$x['label']; if (count($waiting) >= 2) return 'topics: waiting for Meta to approve the messages of ' . implode(', ', $waiting);
    $have = array_column($t, 'key'); $st = json_decode((string)setting_get($pdo, 'wl_theme_stats', ''), true); $pick = null; $best = -1.0; $sea = false;
    foreach (wl_topic_candidates() as $k => $c) { if (empty($c['season']) || in_array($k, $have, true)) continue; if (wl_in_season($c['season'][0], $c['season'][1], time(), 10)) { $pick = [$k, $c]; $sea = true; break; } }   // a season topic first (owner 22 Nov)
    foreach (wl_topic_candidates() as $k => $c) { if ($sea || !empty($c['season']) || in_array($k, $have, true)) continue; $v = is_array($st) ? ($st['themes'][$k] ?? null) : null;
        if ($v !== null) { if ((int)$v['n'] < 250 || (float)$v['rate'] < 1.3 * (float)($st['overall']['rate'] ?? 0)) continue; if ((float)$v['rate'] > $best) { $best = (float)$v['rate']; $pick = [$k, $c]; } }
        elseif ($pick === null && !is_array($st)) { $pick = [$k, $c]; break; } }   // no scan yet: the list's own order
    if (!$pick) return 'topics: every known theme is added already';
    [$key, $c] = $pick; $P = wl_pack();
    $gb = ''; try { $g = $pdo->query("SELECT body FROM lib_guide WHERE status = 'live' ORDER BY version DESC LIMIT 1")->fetchColumn(); if ($g) { $j = json_decode((string)$g, true); if (is_array($j)) $gb = json_encode(['do' => array_slice((array)($j['do'] ?? []), 0, 8), 'openers' => array_slice((array)($j['openers'] ?? []), 0, 5)], JSON_UNESCAPED_UNICODE); } } catch (Throwable $e) { }
    $sys = 'You write the 4-message follow-up ladder of ONE new topic for a perfume shop (TM Perfume House) on WhatsApp, in Hinglish (Hindi in Roman letters) like the examples. Customer type: ' . $c['brief'] . '. The 4 messages go on day 1, 2, 3, 4 after his chat ended: (1) a warm reply to his interest and one easy question, (2) what makes buying easy (original perfume, packing, COD / delivery), (3) a question that moves the chat on (occasion / who it is for / which fragrance family he likes), (4) a gentle nudge to choose a size (20 ml to start). Every message is a UTILITY message: exactly one blank {{1}} (the first name) in the middle of the text, never first or last; 40-300 characters; NO prices, no percentages, no digits of 3 or more, no discount / offer / free / sale / special words; one quick-reply button of 2-4 words (max 25 characters, different from every existing button and from each other); plus the free answer sent when the button is tapped (max 350 characters, warm, asks for the perfume name / size / address, no price). META RULE (22 Nov): every message must refer to what HE asked or did ("Aapne ... ke baare mein poocha tha", "Aapke sawal ke jawab mein") and continue HIS request, never a general promotion, otherwise Meta turns it into a marketing message. Use what wins in real chats (given). Return only JSON {"messages": [{"body": "...", "button": "...", "free": "..."}, ... 4 items]}.';
    $usr = "Existing messages (do not repeat their words):\n" . implode("\n", array_map(fn($m) => '- ' . $m['body'] . ' [button: ' . $m['button'] . ']', array_slice($P, 0, 30))) . "\nAll buttons in use: " . implode(' | ', array_unique(array_map(fn($m) => (string)$m['button'], $P))) . "\nWhat wins in real chats (live guidebook): " . $gb;
    $r = wcr_ai($sys, $usr, 1800); $ms = is_array($r) ? (array)($r['messages'] ?? []) : []; if (count($ms) < 4) return 'topics: Claude did not write 4 messages (' . (string)($GLOBALS['wcr_ai_why'] ?? '') . ')';
    $extra = json_decode((string)setting_get($pdo, 'wl_extra', ''), true); if (!is_array($extra)) $extra = []; $add = []; $pool = $P;
    for ($i = 0; $i < 4; $i++) { $w = ['body' => (string)($ms[$i]['body'] ?? ''), 'button' => (string)($ms[$i]['button'] ?? ''), 'free' => (string)($ms[$i]['free'] ?? '')]; [$ok, $why] = wl_check_wording($w, $pool); if (!$ok) return 'topics: message ' . ($i + 1) . ' of "' . $c['label'] . '" was refused (' . $why . ')';
        $k = 'ln_' . $key . '_' . ($i + 1); $pool[$k] = ['body' => $w['body'], 'button' => $w['button']]; $add[] = ['key' => $k, 'topic' => $key, 'step' => $i + 1, 'body' => $w['body'], 'button' => $w['button'], 'free' => $w['free'], 'newtopic' => 1, 'at' => date('Y-m-d H:i:s')]; }
    foreach ($add as $e) $extra[] = $e; setting_set($pdo, 'wl_extra', json_encode($extra, JSON_UNESCAPED_UNICODE)); wl_extra_get($extra);
    $t[] = ['key' => $key, 'label' => $c['label'], 'words' => $c['words'], 'before' => $c['before'], 'ready' => false, 'at' => date('Y-m-d H:i:s')] + (!empty($c['season']) ? ['until' => wl_season_end((string)$c['season'][1], time())] : []); setting_set($pdo, 'wl_topics_extra', json_encode($t, JSON_UNESCAPED_UNICODE)); wl_topics_extra_get($t);
    $mk = ['made' => 0]; try { $mk = wl_make_templates($pdo); } catch (Throwable $e) { }
    return 'topics: new topic "' . $c['label'] . '" (the old data: its customers order more than average): 4 messages written and sent to Meta for approval (' . (int)$mk['made'] . ' made); it goes live when approved on 3+ accounts';
}
function wl_learn_night(PDO $pdo): void
{
    // TWICE A DAY (owner, 21 Nov): the night run (02-05 IST) and an afternoon run (14-17 IST); the marker is "date|am" / "date|pm" (the old plain date counts as the night run)
    [$td, $h] = wl_ist(time()); $slot = ($h >= 14 && $h < 17) ? 'pm' : (($h >= 2 && $h < 5) ? 'am' : ''); $__ld = (string)setting_get($pdo, 'wl_learn_day', ''); if ($slot === '' || $__ld === $td . '|' . $slot || ($slot === 'am' && $__ld === $td)) return;
    if (function_exists('wa_lock') && !wa_lock($pdo, 'wllearn', 280)) return; setting_set($pdo, 'wl_learn_day', $td . '|' . $slot);
    try { $rep = wl_report($pdo, 30, 30); } catch (Throwable $e) { return; }
    foreach ([fn() => wl_days_auto($pdo, $rep), fn() => wl_new_word($pdo, $rep), fn() => wl_theme_scan($pdo), fn() => wl_new_topic($pdo), function () use ($pdo) { $x = wl_suggest($pdo, true); return 'sentences: ' . count($x['items']) . ' winning sentences listed'; }] as $step) { try { $m = $step(); if ($m !== '') wl_learn_log($pdo, $m); } catch (Throwable $e) { wl_learn_log($pdo, 'learning step failed: ' . $e->getMessage()); } }
}
/** NEW WINNING SENTENCES (owner, 21 Nov): once a day the live guidebook (and the words of the team's own offers that worked) is read and the sentences that win in real chats are listed as ideas for NEW wordings of the Lineup messages.
 *  They are only listed (screen: "New winning sentences"): a new message goes to Meta for approval and into the Lineup only after it is approved. Returns the stored list. */
function wl_suggest(PDO $pdo, bool $force = false): array
{
    $j = json_decode((string)setting_get($pdo, 'wl_suggest', ''), true); if (!is_array($j)) $j = ['at' => '', 'items' => []];
    if (!$force && substr((string)$j['at'], 0, 10) === date('Y-m-d')) return $j;
    $items = []; $ver = 0; $add = function (string $text, string $kind, string $from) use (&$items) { $text = trim(preg_replace('/\s+/', ' ', $text)); $l = mb_strlen($text); if ($l < 18 || $l > 240) return; foreach ($items as $x) if (mb_strtolower($x['text']) === mb_strtolower($text)) return; $items[] = ['text' => $text, 'kind' => $kind, 'from' => $from]; };
    try { $g = $pdo->query("SELECT version, body FROM lib_guide WHERE status = 'live' ORDER BY version DESC LIMIT 1")->fetch(); if ($g) { $ver = (int)$g['version']; $b = json_decode((string)$g['body'], true); $from = 'guidebook v' . $ver;
        if (is_array($b)) { foreach ((array)($b['openers'] ?? []) as $x) if (is_string($x)) $add($x, 'opener', $from);
            foreach ((array)($b['offers'] ?? []) as $x) if (is_array($x) && !empty($x['offer'])) $add((string)$x['offer'] . (!empty($x['when']) ? ' — ' . $x['when'] : ''), 'offer', $from);
            foreach ((array)($b['objection_replies'] ?? []) as $x) if (is_array($x) && !empty($x['reply'])) $add((string)$x['reply'], 'answer to "' . mb_substr((string)($x['objection'] ?? ''), 0, 40) . '"', $from);
            foreach ((array)($b['do'] ?? []) as $x) if (is_string($x)) $add($x, 'what wins', $from); } } } catch (Throwable $e) { }
    try { foreach ($pdo->query("SELECT tip, COUNT(*) n FROM order_rate_auto WHERE worked = 1 AND tip <> '' AND at >= DATE_SUB(NOW(), INTERVAL 30 DAY) GROUP BY tip ORDER BY n DESC LIMIT 8")->fetchAll() as $r) $add((string)$r['tip'], 'team offer that worked', 'the team (30 days)'); } catch (Throwable $e) { }
    $j = ['at' => date('Y-m-d H:i:s'), 'ver' => $ver, 'items' => array_slice($items, 0, 24)]; setting_set($pdo, 'wl_suggest', json_encode($j, JSON_UNESCAPED_UNICODE)); return $j;
}
/** DAYS FROM THE RESPONSES: the daily steps (1-4) compared by orders per 100 delivered — a step that brings clearly fewer orders than step 1 is suggested to move one day later; nothing is moved by itself (the days are in the setting wl_days) and nothing is suggested before 300 delivered per step. */
function wl_day_hints(array $report): array
{
    $by = []; foreach ((array)($report['steps'] ?? []) as $x) { $s = (int)$x['step']; $by[$s] = $by[$s] ?? ['delivered' => 0, 'orders' => 0, 'taps' => 0]; foreach (['delivered', 'orders', 'taps'] as $f) $by[$s][$f] += (int)$x[$f]; }
    $o = ['steps' => [], 'hints' => [], 'need' => 300]; ksort($by); $d = wl_days();
    foreach ($by as $s => $c) { $c['per100'] = $c['delivered'] >= 300 ? round($c['orders'] * 100 / $c['delivered'], 2) : null; $c['step'] = $s; $c['day'] = $d[$s] ?? 0; $o['steps'][] = $c; }
    $b1 = $by[1] ?? null; if ($b1 && $b1['delivered'] >= 300 && $b1['orders'] > 0) { $r1 = $b1['orders'] / $b1['delivered'];
        foreach ($by as $s => $c) if ($s >= 2 && $s <= 4 && $c['delivered'] >= 300 && ($c['orders'] / $c['delivered']) < $r1 * 0.35) $o['hints'][] = 'Step ' . $s . ' (day ' . ($d[$s] ?? '?') . ') brings ' . round(100 * $c['orders'] / $c['delivered'], 2) . ' orders per 100 delivered against ' . round(100 * $r1, 2) . ' for step 1: consider moving it one day later (setting wl_days).'; }
    if (!$o['hints']) $o['note'] = $b1 && $b1['delivered'] >= 300 ? 'The daily steps look alike: no day is moved.' : 'Not enough numbers yet (300 delivered per step are needed): the days stay as they are.';
    return $o;
}
/** THE LEARNING: which topic and which step bring ORDERS. An order is credited to the last lineup message the customer got in the 7 days before it (same rule as the campaigns' report).
 *  Per topic × step: sent, delivered, button taps, orders, revenue, orders per 100 delivered. Per topic: customers, buyers (ordered after he came in), conversion %. Rates are shown only from $min delivered / customers (small numbers lie). */
function wl_report(PDO $pdo, int $days = 30, int $min = 30): array
{
    $from = date('Y-m-d H:i:s', time() - $days * 86400); $rows = []; $topics = []; $steps = [];
    $q = $pdo->prepare("SELECT phone, topic, step, tpl_key, sent_at, wamid, px FROM wa_line_plan WHERE status = 'sent' AND sent_at >= ?"); $q->execute([$from]); $sent = $q->fetchAll();
    $st = []; foreach (array_chunk(array_filter(array_column($sent, 'wamid')), 400) as $ch) { $x = $pdo->prepare("SELECT wamid, status FROM wa_messages WHERE wamid IN (" . implode(',', array_fill(0, count($ch), '?')) . ")"); $x->execute($ch); foreach ($x->fetchAll() as $r) $st[(string)$r['wamid']] = (string)$r['status']; }
    $pack = wl_pack(); $btn = []; foreach ($pack as $k => $m) $btn[$k] = mb_strtolower(trim($m['button']));
    $tap = []; try { $t = $pdo->prepare("SELECT phone, body, ts FROM wa_messages WHERE dir = 'in' AND mtype IN ('button','interactive') AND ts >= ?"); $t->execute([$from]); foreach ($t->fetchAll() as $r) $tap[(string)$r['phone']][] = [mb_strtolower(trim((string)$r['body'])), (int)strtotime((string)$r['ts'])]; } catch (Throwable $e) { }
    $colc = []; $kc = []; $kcell = function (string $k) use (&$kc) { if (!isset($kc[$k])) $kc[$k] = ['sent' => 0, 'delivered' => 0, 'taps' => 0, 'orders' => 0, 'revenue' => 0]; };
    $ord = []; try { $o = $pdo->prepare("SELECT phone, created_at, total FROM shop_orders WHERE COALESCE(tags, '') NOT LIKE '%wa-rx%' AND created_at >= ? AND phone IS NOT NULL AND phone != '' LIMIT 200000"); $o->execute([$from]);
        foreach ($o->fetchAll() as $r) { $k = function_exists('wa_key') ? wa_key($r['phone']) : substr(preg_replace('/\D+/', '', (string)$r['phone']), -10); if ($k !== '') $ord[$k][] = [(int)strtotime((string)$r['created_at']), (float)$r['total']]; } } catch (Throwable $e) { }
    $byPhone = []; foreach ($sent as $r) { $r['ts'] = (int)strtotime((string)$r['sent_at']); $byPhone[substr(preg_replace('/\D+/', '', (string)$r['phone']), -10)][] = $r; }
    $cell = function (string $t, int $s) use (&$rows) { if (!isset($rows[$t][$s])) $rows[$t][$s] = ['sent' => 0, 'delivered' => 0, 'read' => 0, 'taps' => 0, 'orders' => 0, 'revenue' => 0]; };
    foreach ($sent as $r) { $t = (string)$r['topic']; $s = (int)$r['step']; $cell($t, $s); $rows[$t][$s]['sent']++; $kcell((string)$r['tpl_key']); $kc[(string)$r['tpl_key']]['sent']++; $x = $st[(string)$r['wamid']] ?? ''; $pxk = (string)($r['px'] ?? ''); if ($pxk !== '') { $colc[$pxk] = $colc[$pxk] ?? ['sent' => 0, 'delivered' => 0, 'replied' => 0, 'orders' => 0, 'revenue' => 0]; $colc[$pxk]['sent']++; if (in_array($x, ['delivered', 'read'], true)) $colc[$pxk]['delivered']++; }
        if (in_array($x, ['delivered', 'read'], true)) { $rows[$t][$s]['delivered']++; $kc[(string)$r['tpl_key']]['delivered']++; } if ($x === 'read') $rows[$t][$s]['read']++;
        foreach ($tap[(string)$r['phone']] ?? [] as [$b, $ts]) if ($ts >= (int)strtotime((string)$r['sent_at']) && $ts <= (int)strtotime((string)$r['sent_at']) + 2 * 86400 && $b === ($btn[(string)$r['tpl_key']] ?? '#')) { $rows[$t][$s]['taps']++; $kc[(string)$r['tpl_key']]['taps']++; break; } }
    $credited = [];
    foreach ($byPhone as $k => $list) foreach ($ord[$k] ?? [] as [$ots, $tot]) { $best = null; foreach ($list as $r) if ($r['ts'] < $ots && $ots <= $r['ts'] + 7 * 86400 && ($best === null || $r['ts'] > $best['ts'])) $best = $r;
        if ($best) { $t = (string)$best['topic']; $s = (int)$best['step']; $cell($t, $s); $rows[$t][$s]['orders']++; $rows[$t][$s]['revenue'] += (int)round($tot); $credited[$t][$k] = 1; $kcell((string)$best['tpl_key']); $kc[(string)$best['tpl_key']]['orders']++; $kc[(string)$best['tpl_key']]['revenue'] += (int)round($tot); $bpx = (string)($best['px'] ?? ''); if ($bpx !== '' && isset($colc[$bpx])) { $colc[$bpx]['orders']++; $colc[$bpx]['revenue'] += (int)round($tot); } } }
    foreach ($pdo->query("SELECT topic, COUNT(*) n FROM wa_line_cust GROUP BY topic")->fetchAll() as $r) $topics[$r['topic']] = ['customers' => (int)$r['n'], 'buyers' => count($credited[$r['topic']] ?? []), 'orders' => 0, 'revenue' => 0, 'sent' => 0, 'delivered' => 0];
    foreach ($rows as $t => $ss) foreach ($ss as $s => $c) { $topics[$t] = ($topics[$t] ?? ['customers' => 0, 'buyers' => count($credited[$t] ?? []), 'orders' => 0, 'revenue' => 0, 'sent' => 0, 'delivered' => 0]);
        foreach (['orders', 'revenue', 'sent', 'delivered'] as $f) $topics[$t][$f] += $c[$f]; $c['per100'] = $c['delivered'] >= $min ? round($c['orders'] * 100 / $c['delivered'], 1) : null; $c['tap_pct'] = $c['delivered'] >= $min ? round($c['taps'] * 100 / $c['delivered'], 1) : null; $steps[] = ['topic' => $t, 'step' => $s] + $c; }
    foreach ($topics as $t => &$c) { $c['conv'] = $c['customers'] >= $min ? round($c['buyers'] * 100 / $c['customers'], 1) : null; } unset($c);
    $ranked = array_filter($steps, fn($x) => $x['per100'] !== null); usort($ranked, fn($a, $b) => $b['per100'] <=> $a['per100']);
    $tr = array_filter($topics, fn($x) => $x['conv'] !== null); uasort($tr, fn($a, $b) => $b['conv'] <=> $a['conv']);
    $weak = array_values(array_filter($ranked, fn($x) => $x['orders'] === 0 && $x['delivered'] >= $min * 3));
    foreach ($kc as $k => &$c) { $c['score'] = round(($c['taps'] + 5 * $c['orders'] + 1) / ($c['delivered'] + 20), 4); $c['per100'] = $c['delivered'] >= $min ? round($c['orders'] * 100 / $c['delivered'], 1) : null; $c['tap_pct'] = $c['delivered'] >= $min ? round($c['taps'] * 100 / $c['delivered'], 1) : null; } unset($c);
    // price column (%): which step down the price chart brings the orders — orders and revenue per 100 delivered, and per message sent (a marketing message costs the shop's marketing rate)
    $rm = 1.09; try { $tc = function_exists('wa_team_cfg') ? wa_team_cfg($pdo) : null; if ($tc) $rm = (float)$tc['rate_marketing']; } catch (Throwable $e) { }
    $columns = []; krsort($colc, SORT_NUMERIC); foreach ($colc as $pct => $c) { $c['pct'] = (float)$pct; $c['cost'] = round($c['sent'] * $rm, 2); $c['per100'] = $c['delivered'] >= $min ? round($c['orders'] * 100 / $c['delivered'], 1) : null; $c['rev_per_100'] = $c['delivered'] >= $min ? (int)round($c['revenue'] * 100 / $c['delivered']) : null; $c['net'] = (int)round($c['revenue'] - $c['cost']); $columns[] = $c; }
    $res = ['columns' => $columns, 'days' => $days, 'min' => $min, 'keys' => $kc, 'steps' => $steps, 'topics' => $topics, 'best_topic' => $tr ? array_key_first($tr) : null, 'best_steps' => array_slice(array_values($ranked), 0, 3), 'weak_steps' => array_slice($weak, 0, 5),
        'note' => 'Orders are credited to the last lineup message in the 7 days before the order. A rate shows only after ' . $min . ' delivered / customers — before that it is only a guess.'];
    $res['day_hints'] = wl_day_hints($res); return $res;
}
/** One customer's whole lineup (for the chat / customer card). */
function wl_customer(PDO $pdo, string $phone): array
{
    $c = $pdo->prepare("SELECT * FROM wa_line_cust WHERE phone = ?"); $c->execute([$phone]); $cu = $c->fetch(); if (!$cu) return ['in' => false];
    $p = $pdo->prepare("SELECT id, step, tpl_key, tpl_id, due_at, status, why, sent_at, wamid, px FROM wa_line_plan WHERE phone = ? ORDER BY id"); $p->execute([$phone]); $plan = $p->fetchAll();
    $st = []; foreach ($plan as $r) if (!empty($r['wamid'])) { try { $q = $pdo->prepare("SELECT status, err_code FROM wa_messages WHERE wamid = ?"); $q->execute([$r['wamid']]); $m = $q->fetch(); if ($m) $st[(string)$r['wamid']] = $m; } catch (Throwable $e) { } }
    foreach ($plan as &$r) { $m = $st[(string)$r['wamid']] ?? null; $r['receipt'] = $m ? (string)$m['status'] : ''; $r['err_code'] = $m ? (int)($m['err_code'] ?? 0) : 0; unset($r['wamid']); } unset($r);
    $l = $pdo->prepare("SELECT at, what FROM wa_line_log WHERE phone = ? ORDER BY id"); $l->execute([$phone]);
    $in = []; try { $q = $pdo->prepare("SELECT ts, SUBSTR(body, 1, 90) b FROM wa_messages WHERE phone = ? AND dir = 'in' AND ts >= ? ORDER BY id LIMIT 40"); $q->execute([$phone, (string)$cu['anchor_at']]); $in = $q->fetchAll(); } catch (Throwable $e) { }
    $ord = []; try { $q = $pdo->prepare("SELECT created_at, total FROM shop_orders WHERE phone LIKE ? AND created_at >= ? ORDER BY created_at LIMIT 10"); $q->execute(['%' . substr(preg_replace('/\D+/', '', $phone), -10), (string)$cu['anchor_at']]); $ord = $q->fetchAll(); } catch (Throwable $e) { }
    return ['in' => true, 'customer' => $cu, 'plan' => $plan, 'log' => $l->fetchAll(), 'replies' => $in, 'orders' => $ord, 'days' => wl_days()];
}

}

// ---------------------------------------------------------------------------------------------------------------------- the screen's actions
$__wl = (string)($action ?? ($_GET['action'] ?? ''));
if (strpos($__wl, 'wa.line_') === 0) {
    $auth = require_auth(); $isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    if ($isPost && function_exists('hrms_memo_drop')) hrms_memo_drop('wl_card_v1');      // a change made on the Lineup pages (start, stop, settings) shows on the card at once
    if (!wa_is_admin($pdo, $auth)) json_response(['error' => 'Only the owner / admin can set up the Lineup.'], 403);
    if (!wln_tables($pdo)) json_response(['error' => 'Lineup storage is not available.'], 500);
    switch ($__wl) {
        case 'wa.line_get': json_response(['ok' => true] + wl_overview($pdo));
        case 'wa.line_cold': { if (!function_exists('wcd_card')) require_once __DIR__ . '/wa_cold.php'; json_response(['ok' => true] + wcd_card($pdo)); }   /* the Cold funnel card above the 30-Day Lineup */
        case 'wa.line_cold_save': {   /* POST {mode: off|dry|live, cap} */
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405); if (!function_exists('wcd_card')) require_once __DIR__ . '/wa_cold.php'; $in = json_input();
            if (isset($in['mode']) && in_array((string)$in['mode'], ['off', 'dry', 'live'], true)) setting_set($pdo, 'wcd_mode', (string)$in['mode']); if (isset($in['cap'])) setting_set($pdo, 'wcd_cap', (string)max(0, min(50000, (int)$in['cap']))); setting_set($pdo, 'wcd_card_cache', '');
            json_response(['ok' => true] + wcd_card($pdo));
        }
        case 'wa.line_aft': { if (!function_exists('wa_aft_overview')) require_once __DIR__ . '/wa_after.php'; json_response(['ok' => true] + wa_aft_overview($pdo)); }   // the After-Order plan card under the 30-day plan
        case 'wa.line_replies': {   // 💬 the people behind the Replies number: today or since the start
            $c = wl_cfg($pdo); [$td0] = wl_ist(time()); $from = ((string)($_GET['scope'] ?? 'today')) === 'total' ? (int)strtotime($c['started'] ?: 'now') - 60 : (int)strtotime(function_exists('wa_bizday_start') ? wa_bizday_start($pdo) : date('Y-m-d 00:00:00'));
            [$rows, $more, $n] = wl_repliers($pdo, $from); json_response(['ok' => true, 'rows' => $rows, 'more' => $more, 'count' => $n, 'at' => date('H:i:s')]);
        }
        case 'wa.line_cold_replies': {   // 💬 the people behind the Cold funnel's Replies number: today or all
            if (!function_exists('wcd_repliers')) require_once __DIR__ . '/wa_cold.php';
            $from = ((string)($_GET['scope'] ?? 'today')) === 'all' ? time() - 120 * 86400 : (int)strtotime(function_exists('wa_bizday_start') ? wa_bizday_start($pdo) : date('Y-m-d 00:00:00'));
            [$rows, $more, $n] = wcd_repliers($pdo, $from); json_response(['ok' => true, 'rows' => $rows, 'more' => $more, 'count' => $n, 'at' => date('H:i:s')]);
        }
        case 'wa.line_modc_replies': {   // 💬 the people behind Module C's Replied number: today or the last 30 days
            if (!function_exists('wa_rc_repliers')) require_once __DIR__ . '/wa_modc.php';
            $from = ((string)($_GET['scope'] ?? 'today')) === '30d' ? time() - 30 * 86400 : (int)strtotime(function_exists('wa_bizday_start') ? wa_bizday_start($pdo) : date('Y-m-d 00:00:00'));
            [$rows, $more, $n] = wa_rc_repliers($pdo, $from); json_response(['ok' => true, 'rows' => $rows, 'more' => $more, 'count' => $n, 'at' => date('H:i:s')]);
        }
        case 'wa.line_strip': { if (!function_exists('wa_strip_report')) require_once __DIR__ . '/wa_strip.php'; json_response(['ok' => true] + (!empty($_GET['money']) ? wa_strip_money($pdo, (string)($_GET['mod'] ?? '')) : (!empty($_GET['rep']) ? wa_strip_replies($pdo, (string)($_GET['mod'] ?? '')) : wa_strip_report($pdo, (string)($_GET['mod'] ?? ''))))); }   // one line per module at the top of the Campaigns page
        case 'wa.line_pat': { if (!function_exists('wa_pat_report')) require_once __DIR__ . '/wa_pat.php'; json_response(['ok' => true] + wa_pat_report($pdo, (string)($_GET['scope'] ?? 'today'), !empty($_GET['fresh']), (string)($_GET['mod'] ?? ''))); }   // 🧩 message patterns: topics, styles, samples and replies per module
        case 'wa.line_pat_replies': {   // 💬 the customers behind a module's Replies number today, or behind ONE message type of it (topic): the list for the chat window
            if (!function_exists('wa_pat_repliers')) require_once __DIR__ . '/wa_pat.php';
            [$rows, $more, $n] = wa_pat_repliers($pdo, preg_replace('/\W/', '', (string)($_GET['mod'] ?? '')), mb_substr((string)($_GET['topic'] ?? ''), 0, 80)); json_response(['ok' => true, 'rows' => $rows, 'more' => $more, 'count' => $n, 'at' => date('H:i:s')]);
        }
        case 'wa.line_modc': { if (!function_exists('wa_rc_overview')) require_once __DIR__ . '/wa_modc.php'; json_response(['ok' => true] + wa_rc_overview($pdo)); }   // Module C card under the After-Order card
        case 'wa.line_aft_replies': {   // 💬 the people behind the After-Order Replies number: today or the last 30 days
            if (!function_exists('wa_aft_repliers')) require_once __DIR__ . '/wa_after.php';
            $from = ((string)($_GET['scope'] ?? 'today')) === '30d' ? time() - 30 * 86400 : (int)strtotime(function_exists('wa_bizday_start') ? wa_bizday_start($pdo) : date('Y-m-d 00:00:00'));
            [$rows, $more, $n] = wa_aft_repliers($pdo, $from); json_response(['ok' => true, 'rows' => $rows, 'more' => $more, 'count' => $n, 'at' => date('H:i:s')]);
        }
        case 'wa.line_card': {      // ⚡ the card's numbers are counted ONCE a minute and shared by every open screen (it took ~17 s a load and was 96 loads an hour: every load re-read all sent Lineup messages and their status). Only this report is up to 1 minute old; nothing that is sent changes.
            $calc = function () use ($pdo) { $c = wl_cfg($pdo); [$td0] = wl_ist(time()); $st = wl_status($pdo, false); return ['ok' => true, 'started' => $c['started'], 'ready' => wl_ready($pdo), 'status' => $st, 'today' => wl_summary($pdo, (int)strtotime(function_exists('wa_bizday_start') ? wa_bizday_start($pdo) : date('Y-m-d 00:00:00'))), 'total' => hrms_memo('wl_card_total_v1:' . (string)$c['started'], 300, function () use ($pdo, $c) { return wl_summary($pdo, (int)strtotime($c['started'] ?: 'now') - 60); }), 'tomorrow' => wl_overview($pdo)['tomorrow']]; };      // ⚡ "total since start" re-reads EVERY Lineup message ever sent and its status (the biggest query of the database, 6.8%): counted once in 5 minutes; "today" stays at 1 minute
            json_response(function_exists('hrms_memo') ? hrms_memo('wl_card_v1', 60, $calc) : $calc()); }
        case 'wa.line_report': json_response(['ok' => true] + wl_report($pdo, max(7, min(90, (int)($_GET['days'] ?? 30)))));
        case 'wa.line_customer': json_response(['ok' => true] + wl_customer($pdo, preg_replace('/\D/', '', (string)($_GET['phone'] ?? ''))));
        case 'wa.line_save': {   // POST {mode, cap, offer}
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405); $in = json_input(); $c = wl_cfg($pdo);
            if (isset($in['mode']) && in_array((string)$in['mode'], ['off', 'manual', 'auto'], true)) $c['mode'] = (string)$in['mode'];
            if (isset($in['cap'])) $c['cap'] = max(5, min(300, (int)$in['cap'])); if (isset($in['camp']) && in_array((string)$in['camp'], ['off', 'read', 'delivered'], true)) $c['camp'] = (string)$in['camp']; if (isset($in['camp_cap'])) $c['camp_cap'] = max(0, min(20000, (int)$in['camp_cap'])); if (isset($in['offer'])) $c['offer'] = mb_substr(trim((string)$in['offer']), 0, 900);
            wl_cfg_put($pdo, $c); if (isset($in['offer'])) wl_install_kw($pdo); json_response(['ok' => true, 'cfg' => wl_cfg($pdo)]);
        }
        case 'wa.line_start': {   // POST — the same start the engine does by itself (kept as a button in case the engine has not run yet). Nothing is SENT to a customer here.
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405); @set_time_limit(120);
            json_response(['ok' => true] + wl_start_all($pdo, (int)($auth['employee_id'] ?? 0)) + wl_overview($pdo, true));
        }
        case 'wa.line_run': {   // POST — send what is due now (manual mode), in batches; call again while "waiting" > 0
            if (!$isPost) json_response(['error' => 'Method not allowed.'], 405); if (wl_cfg($pdo)['started'] === '') json_response(['error' => 'The Lineup has not started yet — press Start first.'], 422);
            @set_time_limit(120); json_response(['ok' => true] + wl_tick($pdo, ['now' => 1, 'cap' => 60]));
        }
        default: json_response(['error' => 'Unknown Lineup action.'], 404);
    }
}
