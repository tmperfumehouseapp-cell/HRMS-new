<?php
// 🧹 Down watch: which campaign / community queries are REAL (a wish to buy, an order, or given by hand) — the word rules, the reading of the chats, the counts, and the own line built from them. SQLite + small stand-ins.
class JrOut extends Exception { public $data; public $http; function __construct($d, $c) { parent::__construct('jr'); $this->data = $d; $this->http = $c; } }
function json_response($d, int $c = 200): void { throw new JrOut($d, $c); }
function require_auth(): array { return ['role' => 'Admin']; }
function setting_get($pdo, $k, $d = null) { return $GLOBALS['SET'][$k] ?? $d; }
function setting_set($pdo, $k, $v): void { $GLOBALS['SET'][$k] = $v; }
function biz_today($pdo): string { return '2026-11-26'; }
function qb_ok($pdo, array $auth): bool { return true; }
function qa_cut($pdo): string { return '2026-11-21'; }
function day_start_for($pdo, string $d): string { return '10:00'; }
ini_set('error_log', '/dev/null');
$pdo = new PDO('sqlite::memory:'); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$n = 0; $bad = 0; function ok($c, $m) { global $n, $bad; $n++; if (!$c) { $bad++; echo "FAIL: $m\n"; } }
function call($act, $get = []) { global $pdo; $_GET = $get; $action = $act; try { require __DIR__ . '/../empmanagment/down_watch.php'; } catch (JrOut $o) { return [$o->http, json_decode(json_encode($o->data), true)]; } return [0, null]; }
[$c] = call('dw.none'); ok($c === 404, 'the file loads');

// ---- the word rules, on the replies really seen on campaigns (26–30 Nov)
$want = [
    'buy' => ['Size ki details', '20ml', '100ml', 'I want to order', 'View combo details', 'Show my surprise', 'Share 20ml combo', 'Need 100ml offers', 'I want this offer', 'Haan dikhao', 'Send list', 'Haan order karo', 'Dusra size dikhao', 'Men',
        'Select fragrances', 'Popular dekhna hai', 'Book my combo', 'Reveal offer', 'Yes i want it', 'Price chart dekho', 'Call me', 'Black friday', 'price?', 'kitna hai', 'Mujhe 50ml chahiye', 'Ok i want to order', 'COD available?', 'Rose wala hai kya'],
    'fb' => ['Share feedback', 'Very good', 'Could be better', '3 ya kam', 'Theek thaak', '5 star', 'Bahut badhiya', 'Share experience', '1 kharab', 'Bahut achha', '5 bahut achha', 'Achha nahi', '4 star', 'All good', '3 theek', 'Sab badhiya', 'Ek dikkat thi', '5', 'good'],
    'no' => ['Not now', 'Stop', 'No', 'Baad me', 'Not interested', 'nahi', 'Nahi chahiye', "don't message", 'No need'],
    'ack' => ['ok', 'Okay', 'Yes', 'hi', 'Hello', 'Thank you', 'haan', 'Good morning', 'Jai shree krishna', 'theek hai', '👍', ''],
    'after' => ['Where is my order', 'tracking id do', 'Already ordered', 'refund kab milega', 'parcel nahi mila'],
];
foreach ($want as $cls => $list) foreach ($list as $t) { $g = dw_msg_class('text', $t); ok($g === $cls, '"' . $t . '" should be ' . $cls . ', got ' . $g); }
ok(dw_msg_class('button', 'Not now') === 'no' && dw_msg_class('button', 'I want to order') === 'buy', 'a button tap is read by its words');
ok(dw_msg_class('image', '') === 'buy' && dw_msg_class('audio', '') === 'buy', 'a photo or a voice note is a real question');
ok(dw_msg_class('sticker', 'sticker') === 'ack' && dw_msg_class('reaction', '👍') === 'ack', 'a sticker or a reaction says nothing');
ok(dw_query_class([['mtype' => 'button', 'body' => 'Not now'], ['mtype' => 'text', 'body' => 'accha price kya hai']]) === 'buy', 'one buying message makes the whole query real');
ok(dw_query_class([['mtype' => 'text', 'body' => 'ok'], ['mtype' => 'button', 'body' => 'Very good']]) === 'fb' && dw_query_class([]) === '', 'no buying message: the strongest other class; no message: nothing');

// ---- reading the chats and counting
$pdo->exec("CREATE TABLE wa_queries (id INTEGER PRIMARY KEY, phone TEXT, opened_at TEXT, last_in_at TEXT, emp_id INT)");
$pdo->exec("CREATE TABLE wq_qtype (query_id INTEGER PRIMARY KEY, type TEXT)");
$pdo->exec("CREATE TABLE wq_qstat (query_id INTEGER PRIMARY KEY, orders INT)");
$pdo->exec("CREATE TABLE wa_messages (id INTEGER PRIMARY KEY AUTOINCREMENT, phone TEXT, dir TEXT, mtype TEXT, body TEXT, ts TEXT)");
$pdo->exec("CREATE TABLE wa_assign_log (id INTEGER PRIMARY KEY AUTOINCREMENT, phone TEXT, from_emp INT, to_emp INT, by_emp INT, how TEXT, at TEXT)");
$Q = function ($id, $emp, $type, $at, $msg, $mtype = 'button') use ($pdo) { $ph = '9' . str_pad((string)$id, 9, '0', STR_PAD_LEFT);
    $pdo->prepare("INSERT INTO wa_queries VALUES (?,?,?,?,?)")->execute([$id, $ph, $at, $at, $emp]); $pdo->prepare("INSERT INTO wq_qtype VALUES (?,?)")->execute([$id, $type]);
    if ($msg !== null) $pdo->prepare("INSERT INTO wa_messages (phone, dir, mtype, body, ts) VALUES (?,?,?,?,?)")->execute([$ph, 'in', $mtype, $msg, $at]); return $ph; };
$D = '2026-11-25';      // the sales day 25 Nov runs 10:00 → 26 Nov 10:00 (in the past, like real chats: a reading is always later than the message it read)
$Q(1, 1, 'campaign', "$D 11:00:00", 'Not now');                       // not counted
$Q(2, 1, 'campaign', "$D 11:05:00", 'Size ki details');               // counted: wants to buy
$Q(3, 1, 'community', "$D 12:00:00", 'Very good'); $pdo->exec("INSERT INTO wq_qstat VALUES (3, 1)");      // feedback, but an order came: counted
$p4 = $Q(4, 1, 'campaign', "$D 13:00:00", 'ok', 'text'); $pdo->prepare("INSERT INTO wa_assign_log (phone, from_emp, to_emp, by_emp, how, at) VALUES (?,0,1,99,'manual',?)")->execute([$p4, "$D 13:00:30"]);      // given by somebody else: counted
$p5 = $Q(5, 1, 'campaign', "$D 14:00:00", 'ok', 'text'); $pdo->prepare("INSERT INTO wa_assign_log (phone, from_emp, to_emp, by_emp, how, at) VALUES (?,0,1,1,'request',?)")->execute([$p5, "$D 14:00:30"]);      // taken by himself: not "given"
$Q(6, 1, 'new', "$D 15:00:00", 'ok', 'text');                         // a fresh query: not a campaign query at all
$Q(7, 2, 'campaign', "$D 16:00:00", 'Stop');                          // not counted
$Q(8, 1, 'campaign', '2026-11-26 09:30:00', 'Share feedback');        // still the sales day 25 Nov (before 10:00): not counted
$Q(9, 1, 'campaign', '2026-11-26 10:30:00', 'Stop');                  // the next sales day
[$a, $b] = dw_day_window($pdo, $D); ok($a === '2026-11-25 10:00:00' && $b === '2026-11-26 10:00:00', 'the clock window of a sales day');
$c0 = dw_real_counts($pdo, $a, $b); ok($c0[1] === [6, 6, 6] && $c0[2] === [1, 1, 1], 'not read yet: every campaign query still counts');
$did = dw_real_fill($pdo, $a, $b, microtime(true) + 5); ok($did === 7, 'the 7 campaign queries of the day are read (the fresh one and the next day are not)');
$c1 = dw_real_counts($pdo, $a, $b); ok($c1[1] === [6, 3, 0], 'person 1: 6 campaign queries, 3 count (wants to buy, order came, given by hand)'); ok($c1[2] === [1, 0, 0], 'person 2: "Stop" does not count');
ok(dw_real_fill($pdo, $a, $b, microtime(true) + 5) === 0, 'nothing is read twice');
$pdo->exec("INSERT INTO wa_messages (phone, dir, mtype, body, ts) VALUES ('9000000001', 'in', 'text', 'accha price batao', '$D 11:30:00')"); $pdo->exec("UPDATE wa_queries SET last_in_at = '2099-01-01 00:00:00' WHERE id = 1");
ok(dw_real_fill($pdo, $a, $b, microtime(true) + 5) === 1 && dw_real_counts($pdo, $a, $b)[1] === [6, 4, 0], 'a new message of the customer is read again: "Not now" then a price question now counts');
ok($pdo->query("SELECT cls FROM wq_real WHERE query_id = 7")->fetchColumn() === 'no' && (int)$pdo->query("SELECT hand FROM wq_real WHERE query_id = 4")->fetchColumn() === 1 && (int)$pdo->query("SELECT hand FROM wq_real WHERE query_id = 5")->fetchColumn() === 0, 'what was said and "given by hand" are kept per query');

// ---- the own line uses the queries that count: 40 fresh + 4 real campaign (not the 6 the day row holds)
$GLOBALS['SET'] = ['cp_d_2026-11-25' => json_encode(['at' => time(), 'rows' => [1 => ['off' => 0, 'n' => 11, 's' => 27500, 'q' => 40, 'cq' => 6, 'qo' => 8], 2 => ['off' => 0, 'n' => 3, 's' => 6000, 'q' => 30, 'cq' => 1, 'qo' => 3]]])];
[$people] = dw_avg($pdo, '2026-11-26', '2026-11-26', '2026-11-21');
ok($people[1]['q5'] === 44 && $people[1]['c5'] == 25.0, 'own line: 11 orders ÷ (40 fresh + 4 real campaign) = 25%');
ok($people[2]['q5'] === 30 && $people[2]['c5'] == 10.0, 'person 2: the "Stop" is not in his queries (3 ÷ 30)');
[$people0] = dw_avg($pdo, '2026-11-26', '2026-11-26', '');
ok($people0[1]['q5'] === 46, 'before the cut-over (no cut date) the day row is used as it is (40 + 6)');
[$c, $r] = call('dw.board', ['date' => '2026-11-25']);
ok($c === 200 && $r['real']['today']['1'] === ['cq' => 6, 'real' => 4] && $r['real']['today']['2'] === ['cq' => 1, 'real' => 0] && $r['real']['pending'] === 0, 'the page gets the day\'s campaign queries per person: all of them and the ones that count');
echo ($bad ? "$bad of $n FAILED\n" : "all $n passed\n"); exit($bad ? 1 : 0);
