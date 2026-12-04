<?php
// 🔄 7-Day Round (owner, 3 Dec 2026): every customer is in exactly ONE part and ONE day of the week; the campaign filter (r7seg + r7day) picks exactly that slice; an unknown part = nobody;
// nothing is made by the minute job (it only counts); a campaign the owner starts is a copy of his campaign for "parts x day"; the sales day (10 AM to 10 AM) decides the day;
// a customer whose Round message failed gets the campaign's own message as the answer. In-memory database.
date_default_timezone_set('Asia/Kolkata');
$src = file_get_contents(__DIR__ . '/../empmanagment/wa_round.php');
foreach (['wr7_groups', 'wr7_segs', 'wr7_bizdate', 'wr7_day0', 'wr7_part', 'wr7_phone_part', 'wr7_seg_sql', 'wr7_segs_sql', 'wr7_cfg', 'wr7_held', 'wr7_rest_days', 'wr7_ln_days', 'wr7_ln_types', 'wr7_ln_type', 'wr7_ln_sort', 'wr7_make_ln', 'wr7_ord_tables', 'wr7_ord_sync', 'wr7_count', 'wr7_log_add', 'wr7_job_make', 'wr7_plan', 'wr7_plan_save', 'wr7_plan_drop', 'wr7_plan_run', 'wr7_make', 'wr7_make_new', 'wr7_make_f', 'wr7_tick', 'wr7_camp_ids', 'wr7_reply_body', 'wr7_reply_render', 'wr7_rates', 'wr7_hours', 'wr7_got_today', 'wr7_ln_cols', 'wr7_lad_map', 'wr7_lad_label', 'wr7_lad_info', 'wr7_held_put', 'wr7_held_keep', 'wr7_held_mark', 'wr7_held_fill'] as $f) { if (!preg_match('/\nfunction ' . $f . '\(.*?\n\}\n/s', $src, $m)) { echo "FAIL cannot find $f\n"; exit(1); } eval($m[0]); }
function wr7_src_name($pdo, $from) { return $from < 0 ? 'tpl' . -$from : 'camp' . $from; }
if (!preg_match('/\nfunction wr7_short_days\([^\n]*\n/', $src, $m)) { echo "FAIL cannot find wr7_short_days\n"; exit(1); } eval($m[0]);
$cs = file_get_contents(__DIR__ . '/../empmanagment/wa_camp.php'); if (!preg_match('/\nfunction wa_held_util_err\(.*?\n\}\n/s', $cs, $m)) { echo "FAIL cannot find wa_held_util_err\n"; exit(1); } eval($m[0]);
$sc = file_get_contents(__DIR__ . '/../empmanagment/wa_scale.php'); if (!preg_match('/\nfunction wa_aud_where\(.*?\n\}\n/s', $sc, $m)) { echo "FAIL cannot find wa_aud_where\n"; exit(1); } eval($m[0]);
function wa_in(array $ks): string { return implode(',', array_fill(0, count($ks), '?')); }
$S = ['wa_r7_rest_days' => '0', 'wa_r7_ln_days' => '0'];   /* the first checks are about the parts alone; the boxes (rest 15 days, lineup 7 days) are checked at the end */ function setting_get($p, $k, $d = '') { global $S; return $S[$k] ?? $d; } function setting_set($p, $k, $v) { global $S; $S[$k] = (string)$v; }
function wa_lock($p, $n, $s) { return true; } function wa_log($p, $k, $ok, $i) { global $LOG; $LOG[] = $i; }
$fail = function ($m) { echo "FAIL: $m\n"; exit(1); };
$pdo = new PDO('sqlite::memory:'); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo->sqliteCreateFunction('CRC32', fn($x) => sprintf('%u', crc32((string)$x)), 1);   /* as text: pdo_sqlite cuts a big number to 32 bits; MySQL's CRC32 is unsigned */ $pdo->sqliteCreateFunction('MOD', fn($a, $b) => (int)$a % (int)$b, 2);
$pdo->exec("CREATE TABLE wa_contacts (phone TEXT PRIMARY KEY, name TEXT DEFAULT '', last_in_at TEXT, last_out_at TEXT, optout INT DEFAULT 0, camp_optout INT DEFAULT 0, status TEXT DEFAULT 'open', source TEXT DEFAULT '', first_seen TEXT)");
$pdo->exec("CREATE TABLE wa_cust (phone TEXT PRIMARY KEY, name TEXT DEFAULT '', n INT DEFAULT 0, last_order TEXT, spent REAL DEFAULT 0, ign INT DEFAULT 0)");
$pdo->exec("CREATE TABLE wa_cfun (phone TEXT PRIMARY KEY, in_n INT DEFAULT 0, out_n INT DEFAULT 0, deliv_n INT DEFAULT 0, orders_n INT DEFAULT 0, intent TEXT DEFAULT '')");
$pdo->exec("CREATE TABLE wa_campaigns (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, tpl_id INT, audience TEXT, vars TEXT, rate INT, win_end TEXT, start_at TEXT, freq_days INT, switch_after INT, media_lib_id INT, media_folder TEXT, push TEXT, retry INT, own_hour INT, def_hour INT, extra TEXT, status TEXT, created_by INT, created_at TEXT, started_at TEXT, finished_at TEXT, note TEXT DEFAULT '')");
$pdo->exec("CREATE TABLE wa_camp_items (id INTEGER PRIMARY KEY AUTOINCREMENT, camp_id INT, phone TEXT, name TEXT, send_at TEXT, status TEXT DEFAULT 'queued', last_status TEXT, err TEXT DEFAULT '')");
$now = strtotime('2026-12-03 10:50:00'); $biz = wr7_bizdate(null, $now); $d0 = wr7_day0($biz);
if ($biz !== '2026-12-03' || wr7_bizdate(null, strtotime('2026-12-03 09:59:00')) !== '2026-12-02' || wr7_part('2026-12-03') !== 4 || wr7_part('2026-12-06') !== 7) $fail('the sales day runs 10 AM to 10 AM; Thursday = day 4'); $ago = fn($days, $h = 12) => date('Y-m-d H:i:s', $d0 - $days * 86400 + $h * 3600);
// ---- 1) every part has a condition, the keys are unique, and a set of made-up customers falls into exactly one part each
$segs = wr7_segs(); if (count($segs) !== 48) $fail('parts: ' . count($segs)); foreach ($segs as $k => $x) { if (wr7_seg_sql($k, $d0) === null) $fail("no sql for $k"); if (!isset(wr7_groups()[$x[1]])) $fail("group of $k"); }
if (wr7_seg_sql('nope', $d0) !== null) $fail('unknown part must be null');
$n = 0; $ph = function () use (&$n) { return (string)(9000000000 + (++$n)); }; $exp = [];
$add = function (?float $ord, int $on, ?float $in, array $fx, string $want, int $opt = 0) use ($pdo, $ph, $ago, &$exp) {
    $p = $ph(); $pdo->prepare("INSERT INTO wa_contacts (phone, name, last_in_at, optout) VALUES (?, ?, ?, ?)")->execute([$p, 'C' . $p, $in === null ? null : $ago($in), $opt]);
    if ($ord !== null || $on > 0) $pdo->prepare("INSERT INTO wa_cust (phone, n, last_order) VALUES (?, ?, ?)")->execute([$p, $on, $ord === null ? null : $ago($ord)]);
    if ($fx) $pdo->prepare("INSERT INTO wa_cfun (phone, in_n, out_n, deliv_n, orders_n, intent) VALUES (?, ?, ?, ?, ?, ?)")->execute([$p, $fx['in'] ?? 0, $fx['out'] ?? 0, $fx['del'] ?? 0, $fx['ord'] ?? 0, $fx['intent'] ?? '']);
    $exp[$p] = $want; return $p;
};
$add(0, 1, 1, [], 'b1_7'); $add(6, 1, null, [], 'b1_7'); $add(7, 3, 2, [], 'b2_15'); $add(14, 1, 2, [], 'b1_15'); $add(15, 2, 2, [], 'b2_30'); $add(29, 1, 2, [], 'b1_30'); $add(30, 1, 2, [], 'b1_60'); $add(59, 5, 2, [], 'b2_60');
$add(60, 1, 2, [], 'b1_90'); $add(100, 2, 2, [], 'b2_180'); $add(200, 1, 2, [], 'b1_365'); $add(364, 1, 2, [], 'b1_365'); $add(365, 1, 2, [], 'b1_old'); $add(900, 4, null, [], 'b2_old');
$add(null, 0, 3, ['ord' => 2, 'in' => 5], 'bx');
$add(null, 0, 0, ['in' => 6, 'intent' => 'hot'], 'hot_7'); $add(null, 0, 10, ['in' => 1, 'intent' => 'hot'], 'hot_30'); $add(null, 0, 45, ['in' => 4, 'intent' => 'interested'], 'int_60'); $add(null, 0, 300, ['in' => 4, 'intent' => 'considering'], 'con_old');
$add(null, 0, 6, ['in' => 3], 'talk_7'); $add(null, 0, 7, ['in' => 9], 'talk_30'); $add(null, 0, 2, ['in' => 2], 'hello_7'); $add(null, 0, 31, ['in' => 1], 'hello_60'); $add(null, 0, 61, [], 'hello_old'); $add(null, 0, 20, ['in' => 7, 'intent' => 'not_interested'], 'not_30');
$add(null, 0, null, ['out' => 3, 'del' => 2], 'n_s3'); $add(null, 0, null, ['out' => 1, 'del' => 1], 'n_s1'); $add(null, 0, null, ['out' => 9, 'del' => 4], 'n_s4'); $add(null, 0, null, ['out' => 2], 'n_f3'); $add(null, 0, null, ['out' => 1], 'n_f1'); $add(null, 0, null, ['out' => 6], 'n_f4'); $add(null, 0, null, [], 'n_untried'); $add(null, 0, null, ['out' => 0], 'n_untried', 1);
foreach ($exp as $p => $want) {
    $hit = []; foreach ($segs as $k => $x) { $q = $pdo->query("SELECT COUNT(*) AS n FROM wa_contacts c LEFT JOIN wa_cust s ON s.phone = c.phone LEFT JOIN wa_cfun x7 ON x7.phone = c.phone WHERE c.phone = '$p' AND " . wr7_seg_sql($k, $d0)); if ((int)$q->fetch()['n'] === 1) $hit[] = $k; }
    if ($hit !== [$want]) $fail("customer $p should be in $want, is in " . json_encode($hit));
}
// ---- 2) the count: everybody once, the 7 days add up, the opted-out customer is not in "can be messaged"
$c = wr7_count($pdo, 'contacts', $biz); if (array_sum($c['days']) !== $c['ok']) $fail('the 7 days of everybody do not add up'); if ($c['total'] !== count($exp) || $c['ok'] !== count($exp) - 1) $fail('count total ' . json_encode([$c['total'], $c['ok']]));
$sum = 0; foreach ($c['segs'] as $k => $x) { $sum += $x['n']; if (array_sum($x['parts']) !== $x['ok']) $fail("days of $k do not add up"); } if ($sum !== count($exp)) $fail('parts do not add up to the total: ' . $sum);
if ($c['segs']['b1_7']['n'] !== 2 || $c['segs']['n_untried']['n'] !== 2 || $c['segs']['n_untried']['ok'] !== 1) $fail('count of single parts');
// ---- 3) the campaign filter: parts x day = that slice only; the 7 days of a part = the whole part, nobody twice; PHP and SQL agree on the day of a phone; unknown part / day = nobody
for ($i = 0; $i < 300; $i++) $add(40, 1, 50, [], 'b1_60');
$all = []; for ($d = 1; $d <= 7; $d++) { [$fq, $p] = wa_aud_where('contacts', ['r7seg' => 'b1_60', 'r7day' => $d, 'r7date' => $biz]); $q = $pdo->prepare("SELECT c.phone FROM $fq"); $q->execute($p); foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $x) { if (isset($all[$x])) $fail("$x is in two days"); if (wr7_phone_part((string)$x) !== $d) $fail("day of $x differs between PHP and SQL"); $all[$x] = $d; } }
if (count($all) !== 301) $fail('7 days of b1_60 give ' . count($all) . ' customers, not 301'); $per = array_count_values($all); if (min($per) < 20) $fail('a day is almost empty: ' . json_encode($per));
[$fq, $p] = wa_aud_where('contacts', ['r7seg' => 'b1_60,b2_60,n_s3', 'r7date' => $biz]); $q = $pdo->prepare("SELECT COUNT(*) AS n FROM $fq"); $q->execute($p); if ((int)$q->fetch()['n'] !== 301 + 1 + 1) $fail('several parts in one filter = all of them, once');
foreach ([['r7seg' => 'nope'], ['r7seg' => 'b1_60,nope'], ['r7seg' => 'b1_60', 'r7day' => 9]] as $bad) { [$fq, $p] = wa_aud_where('contacts', $bad); $q = $pdo->prepare("SELECT COUNT(*) AS n FROM $fq"); $q->execute($p); if ((int)$q->fetch()['n'] !== 0) $fail('a wrong filter must match nobody: ' . json_encode($bad)); }
[$fq, $p] = wa_aud_where('contacts', []); if (strpos($fq, 'x7') !== false || strpos($fq, 'CRC32') !== false) $fail('a campaign without the Round filters must not change');
// ---- 4) the minute job only counts; a start = ONE campaign, a copy of the owner's campaign for parts x day, running at once
function wa_camp_tpl($pdo, $id, $m = false, $lib = 0) { return $id === 77 ? ['id' => 77, 'nvars' => 1, 'header_text' => '', 'body' => 'Hi {{1}}, winter clearance 🎉', 'footer' => '', 'header_format' => 'IMAGE', 'header_lib_id' => 39, 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Haan batao'], ['type' => 'URL', 'text' => 'Shop']]] : null; }
function wa_camp_user_hours($pdo, $phones) { return []; } function wa_camp_send_at($pdo, $base, $h, $ph) { return $base; }
function wa_camp_audience($pdo, $aud, $freq) { global $AUD, $HELD, $NOSEND; $AUD = $aud; [$fq, $p] = wa_aud_where((string)$aud['src'], (array)$aud['f']); $q = $pdo->prepare("SELECT c.phone, c.name FROM $fq AND COALESCE(c.optout, 0) = 0"); $q->execute($p); $r = empty($NOSEND) ? $q->fetchAll() : []; $st = ['matched' => count($r)]; if (!empty($aud['held_list'])) $st['held_list'] = (array)($HELD ?? []); return [$r, $st]; }
$pdo->prepare("INSERT INTO wa_campaigns (name, tpl_id, audience, vars, rate, freq_days, switch_after, media_lib_id, media_folder, push, retry, own_hour, def_hour, extra, status, created_by, created_at) VALUES ('My offer', 77, ?, '[{\"src\":\"name\"}]', 240, 0, 2, 5, '', 'normal', 1, 0, 19, '{\"u_pct\":20,\"mix\":true}', 'done', 3, '2026-12-01 10:00:00')")->execute([json_encode(['src' => 'paste', 'paste' => '9999999999', 'f' => ['dsl' => '30'], 'skip_got' => 0, 'gap_days' => 0])]);
if (wr7_cfg($pdo)['skip_lineup'] !== 1) $fail('default: people in the 60-Day Follow-up are left out');
$cfg = ['skip_lineup' => 0, 'src' => 'contacts']; $cnt = fn() => (int)$pdo->query("SELECT COUNT(*) AS n FROM wa_campaigns")->fetch()['n'];
$S['wa_r7_counts'] = ''; $r = wr7_tick($pdo, $now); $cn = json_decode($S['wa_r7_counts'], true); if ($cnt() !== 1 || empty($cn['total']) || $cn['for'] !== '2026-12-03') $fail('the minute job counts and makes no campaign: ' . json_encode($r));
$S['wa_r7_tick_at'] = '0'; wr7_tick($pdo, $now + 3600); if ((int)json_decode($S['wa_r7_counts'], true)['at'] !== $now) $fail('the count runs once a day, not every hour');
if (wr7_held($pdo) !== '') $fail('nothing is held'); $S['wa_load_pause'] = json_encode(['on' => 1, 'ids' => [5, 6]]); if (wr7_held($pdo) === '') $fail('the server-load pause is seen'); $S['wa_load_pause'] = '';
$today = wr7_part($biz); $r = wr7_make($pdo, ['b1_60', 'b2_60'], 1, $cfg, $biz, $today, $now);
$c2 = $pdo->query("SELECT * FROM wa_campaigns WHERE id = 2")->fetch(); $a2 = json_decode($c2['audience'], true);
if ($r['st'] !== 'done' || $c2['status'] !== 'running' || (int)$c2['tpl_id'] !== 77 || (int)$c2['rate'] !== 240 || (int)$c2['media_lib_id'] !== 5 || $c2['extra'] !== '{"u_pct":20,"mix":true}' || $c2['vars'] !== '[{"src":"name"}]') $fail('the copy differs from the owner\'s campaign: ' . json_encode($r) . json_encode($c2));
if ($a2['src'] !== 'contacts' || isset($a2['paste']) || $a2['f'] !== ['r7seg' => 'b1_60,b2_60', 'r7day' => $today, 'r7date' => $biz] || ($a2['skip_got'] ?? 1) !== 0 || ($a2['r7']['from'] ?? 0) !== 1) $fail('audience of the copy: ' . json_encode($a2));
$items = $pdo->query("SELECT phone FROM wa_camp_items WHERE camp_id = 2")->fetchAll(PDO::FETCH_COLUMN); [$fq, $p] = wa_aud_where('contacts', ['r7seg' => 'b1_60,b2_60', 'r7day' => $today, 'r7date' => $biz]); $q = $pdo->prepare("SELECT c.phone FROM $fq"); $q->execute($p); $want = $q->fetchAll(PDO::FETCH_COLUMN); sort($items); sort($want);
if ($items !== $want || count($items) < 20) $fail('the list of the campaign is not "the parts x today": ' . count($items) . ' vs ' . count($want)); if ($r['n'] !== count($items)) $fail('people counted');
if (strpos($c2['name'], '🔄 ') !== 0 || mb_strlen($c2['name']) > 80 || wr7_camp_ids($pdo, '2026-12-01 00:00:00') !== [2]) $fail('the Round campaigns are found by their name: ' . $c2['name']);
$r = wr7_make($pdo, ['hot_60'], 1, $cfg, $biz, $today, $now); $c3 = $pdo->query("SELECT * FROM wa_campaigns WHERE id = 3")->fetch(); if ($r['st'] !== 'empty' || $c3['status'] !== 'cancelled') $fail('a part with nobody: nothing runs, the campaign is cancelled ' . json_encode($r));
foreach ([[['nope'], 1], [['b1_60'], 999], [[], 1]] as $bad) { $r = wr7_make($pdo, $bad[0], $bad[1], $cfg, $biz, $today, $now); if ($r['st'] !== 'error') $fail('a wrong start must be refused: ' . json_encode($bad)); } if ($cnt() !== 3) $fail('a refused start leaves no campaign');
$other = $today % 7 + 1; $r = wr7_make($pdo, ['b1_60'], 1, $cfg, $biz, $other, $now); $i4 = $pdo->query("SELECT phone FROM wa_camp_items WHERE camp_id = " . (int)$r['cid'])->fetchAll(PDO::FETCH_COLUMN); if ($r['st'] !== 'done' || array_intersect($i4, $items)) $fail('another day of the week holds other customers');
// ---- 5) his Round message FAILED and he writes: the answer is the campaign's own message (words, the quick-reply button, the photo); a delivered one / another campaign = the usual offer
function wa_camp_vars_norm($v, $n) { return $v; } function wa_camp_resolve_vars($pdo, $n, $specs, $ct, $nm, $id, &$used) { return [$nm !== '' ? $nm : 'ji']; } function wa_tpl_shown($t, $vars) { return str_replace('{{1}}', $vars[0] ?? '', $t['body']); }
$pA = $items[0]; $pB = $items[1]; $pdo->exec("UPDATE wa_camp_items SET status = 'sent', last_status = 'failed', name = 'Ravi' WHERE camp_id = 2 AND phone = '$pA'"); $pdo->exec("UPDATE wa_camp_items SET status = 'sent', last_status = 'delivered' WHERE camp_id = 2 AND phone = '$pB'");
$rb = wr7_reply_body($pdo, $pA, ['phone' => $pA, 'name' => 'Ravi'], $now + 600);
if (!$rb || $rb['body'] !== 'Hi Ravi, winter clearance 🎉' || $rb['btn'] !== ['Haan batao'] || $rb['img'] !== 5 || $rb['cid'] !== 2) $fail('the answer after a failed Round message is the campaign\'s own message: ' . json_encode($rb, JSON_UNESCAPED_UNICODE));
if (wr7_reply_body($pdo, $pB, ['phone' => $pB, 'name' => ''], $now + 600) !== null) $fail('he HAS the campaign message: the usual offer answers him');
if (wr7_reply_body($pdo, $items[2], ['phone' => $items[2], 'name' => ''], $now + 600) !== null) $fail('still queued: nothing special');
if (wr7_reply_body($pdo, $pA, ['phone' => $pA, 'name' => ''], $now + 6 * 86400) !== null) $fail('older than 4 days: the usual offer');
// owner 4 Dec 2026: Meta held marketing to him, a utility message went instead ('skipped', "To utility: …") - or it failed and waits for a later try ('retry') - he answers: the campaign's own message
$pdo->prepare("UPDATE wa_camp_items SET status = 'skipped', last_status = NULL, err = 'To utility: held by Meta for marketing (131049)' WHERE phone = ?")->execute([$pA]);
$rb = wr7_reply_body($pdo, $pA, ['phone' => $pA, 'name' => 'Ravi'], $now + 600); if (!$rb || empty($rb['body'])) $fail('held by Meta, a utility message went instead: his answer gets the campaign message');
$pdo->prepare("UPDATE wa_camp_items SET status = 'retry', last_status = 'failed', err = '' WHERE phone = ?")->execute([$pA]);
$rb = wr7_reply_body($pdo, $pA, ['phone' => $pA, 'name' => 'Ravi'], $now + 600); if (!$rb || empty($rb['body'])) $fail('failed and put back for a later try: his answer gets the campaign message');
$pdo->prepare("UPDATE wa_camp_items SET status = 'skipped', last_status = NULL, err = 'Ignored the last 2 campaigns' WHERE phone = ?")->execute([$pA]);
if (wr7_reply_body($pdo, $pA, ['phone' => $pA, 'name' => ''], $now + 600) !== null) $fail('left out for another reason: the usual offer');
$pdo->prepare("UPDATE wa_camp_items SET status = 'sent', last_status = 'failed', err = '' WHERE phone = ?")->execute([$pA]);
// 🎁 a UTILITY campaign with an offer chosen beside it: whoever answers it (delivered, or reached by the utility re-send) gets that offer; queued = nothing yet
$a0 = $pdo->query("SELECT audience FROM wa_campaigns WHERE id = 2")->fetchColumn(); $aj = json_decode($a0, true); $aj['r7']['roff'] = 1; $pdo->prepare("UPDATE wa_campaigns SET audience = ? WHERE id = 2")->execute([json_encode($aj)]);
$rb = wr7_reply_body($pdo, $pB, ['phone' => $pB, 'name' => 'Mina'], $now + 600); if (!$rb || (int)($rb['roff'] ?? 0) !== 1 || strpos($rb['body'], 'winter clearance') === false || $rb['cid'] !== 2) $fail('the offer chosen with the utility message answers who replied: ' . json_encode($rb, JSON_UNESCAPED_UNICODE));
$rb = wr7_reply_body($pdo, $pA, ['phone' => $pA, 'name' => 'Ravi'], $now + 600); if (!$rb || (int)($rb['roff'] ?? 0) !== 1) $fail('the chosen offer answers the rescued one too: ' . json_encode($rb));
if (wr7_reply_body($pdo, $items[2], ['phone' => $items[2], 'name' => ''], $now + 600) !== null) $fail('still queued: no offer yet');
$pdo->prepare("UPDATE wa_campaigns SET audience = ? WHERE id = 2")->execute([$a0]);
$S['wa_r7_reply'] = '0'; if (wr7_reply_body($pdo, $pA, ['phone' => $pA, 'name' => ''], $now + 600) !== null) $fail('the switch wa_r7_reply = 0 brings back the usual offer'); $S['wa_r7_reply'] = '1';
$of = file_get_contents(__DIR__ . '/../empmanagment/wa_offer.php'); if (strpos($of, 'wr7_reply_body($pdo, $ph, $c, $now)') === false || strpos($of, 'wr7_reply_body') > strpos($of, "\$why = ''; \$o = wof_make(")) $fail('the offer run asks the Round first, before it makes the usual offer');
// 🖐 2-module mode (wl_max_days = 5): whoever wrote to us in the last 5 days is in the short lineup - he is not counted as audience of the Round and no Round campaign takes him
$cOff = wr7_count($pdo, 'contacts', $biz); if (($cOff['quiet_days'] ?? -1) !== 0) $fail('off: no quiet rule in the count');
$S['wl_max_days'] = '5'; $cOn = wr7_count($pdo, 'contacts', $biz);
$rec = (int)$pdo->query("SELECT COUNT(*) FROM wa_contacts WHERE last_in_at >= '" . date('Y-m-d H:i:s', time() - 5 * 86400) . "' AND optout = 0 AND camp_optout = 0")->fetchColumn();
if ($rec < 1 || $cOn['quiet_days'] !== 5 || $cOn['ok'] !== $cOff['ok'] - $rec || $cOn['total'] !== $cOff['total']) $fail('2-module count ' . json_encode([$rec, $cOn['ok'], $cOff['ok'], $cOn['quiet_days']]));
[$fq, $pq] = wa_aud_where('contacts', ['r7quiet' => 5]); $nq = $pdo->prepare("SELECT COUNT(*) FROM $fq"); $nq->execute($pq); $all = (int)$pdo->query("SELECT COUNT(*) FROM wa_contacts")->fetchColumn(); $recAll = (int)$pdo->query("SELECT COUNT(*) FROM wa_contacts WHERE last_in_at >= '" . date('Y-m-d H:i:s', time() - 5 * 86400) . "'")->fetchColumn();
if ((int)$nq->fetchColumn() !== $all - $recAll) $fail('the campaign filter r7quiet must leave out exactly the people who wrote in the last 5 days');
unset($S['wl_max_days']);
// ---- the boxes (owner, 3 Dec): ordered in the last 15 days = no campaign · wrote in the last 7 days = the Lineup's · the automatic lineup's people out while the tick is on · the rest = the Round. They add up.
$S['wa_r7_rest_days'] = '15'; $S['wa_r7_ln_days'] = '7'; $pdo->sqliteCreateCollation('utf8mb4_unicode_ci', 'strcmp');
$pdo->exec("CREATE TABLE wa_line_cust (phone TEXT PRIMARY KEY, status TEXT)");
$oldP = $pdo->query("SELECT c.phone FROM wa_contacts c LEFT JOIN wa_cust s ON s.phone = c.phone WHERE COALESCE(c.optout, 0) = 0 AND c.last_in_at IS NOT NULL AND c.last_in_at < '" . date('Y-m-d H:i:s', $d0 - 20 * 86400) . "' AND s.last_order IS NULL LIMIT 3")->fetchAll(PDO::FETCH_COLUMN);
if (count($oldP) < 3) $fail('test data: 3 old writers are needed'); foreach ($oldP as $i => $ph1) $pdo->prepare("INSERT INTO wa_line_cust (phone, status) VALUES (?, ?)")->execute([$ph1, $i === 2 ? 'done' : 'active']);
$pdo->prepare("INSERT INTO wa_contacts (phone, name, first_seen) VALUES (?, 'New A', ?), (?, 'New B', ?), (?, 'New C', ?)")->execute(['9111111111', date('Y-m-d 09:00:00', $d0), '9111111112', date('Y-m-d 23:00:00', $d0 - 86400), '9111111113', date('Y-m-d 12:00:00', $d0 - 9 * 86400)]);
$S['wa_r7_cfg'] = json_encode(['skip_lineup' => 1, 'src' => 'contacts']); $cb = wr7_count($pdo, 'contacts', $biz); $sm = $cb['sum'];
if ($sm['total'] !== $sm['cant'] + $sm['rest'] + $sm['ln'] + $sm['old'] + $sm['round'] || $sm['total'] !== (int)$pdo->query("SELECT COUNT(*) AS n FROM wa_contacts")->fetch()['n']) $fail('the boxes must add up to everybody: ' . json_encode($sm));
if ($sm['rest'] < 1 || $sm['ln'] < 1 || $sm['old'] !== 2 || $sm['cant'] < 1 || $sm['round'] !== $cb['ok'] || array_sum($cb['days']) !== $cb['ok']) $fail('boxes: ' . json_encode($sm) . ' ' . json_encode($cb['old_err'] ?? ''));
foreach (['b1_7', 'b1_15', 'b2_7', 'b2_15', 'hot_7', 'hello_7'] as $k) if ($cb['segs'][$k]['ok'] !== 0) $fail("$k: people who ordered in 15 days / wrote in 7 days are not the Round's");
if (array_sum(array_column($cb['rest'], 1)) !== $sm['rest'] || array_sum(array_column($cb['ln'], 1)) !== $sm['ln']) $fail('the day lists of rest / lineup must add up to their boxes ' . json_encode([$cb['rest'], $cb['ln'], $sm]));
// 🛍 an order typed in the PANEL (manual_orders) counts like a website order: the customer summary does not know it, the order book of the page (wa_r7_ord) does
$panP = $pdo->query("SELECT c.phone FROM wa_contacts c LEFT JOIN wa_cust s ON s.phone = c.phone LEFT JOIN wa_r7_ord o7 ON o7.phone = c.phone WHERE COALESCE(c.optout, 0) = 0 AND COALESCE(c.camp_optout, 0) = 0 AND s.last_order IS NULL AND (c.last_in_at IS NULL OR c.last_in_at < '" . date('Y-m-d H:i:s', $d0 - 30 * 86400) . "') AND c.phone NOT IN (SELECT phone FROM wa_line_cust) AND c.phone NOT LIKE '91111%' LIMIT 1")->fetchColumn();
if (!$panP) $fail('test data: a quiet customer without an order is needed');
$pdo->exec("CREATE TABLE manual_orders (manual_order_id INTEGER PRIMARY KEY, phone TEXT, order_date TEXT)"); $pdo->exec("CREATE TABLE shop_orders (phone TEXT, created_at TEXT)");
$pdo->prepare("INSERT INTO manual_orders (phone, order_date) VALUES (?, ?), (?, ?), ('', ?)")->execute(['+91 ' . substr($panP, 0, 5) . ' ' . substr($panP, 5), date('Y-m-d H:i:s', time() - 2 * 86400), $panP, date('Y-m-d H:i:s', time() - 5 * 86400), date('Y-m-d H:i:s')]);
$pdo->prepare("INSERT INTO shop_orders (phone, created_at) VALUES (?, ?)")->execute(['91' . $panP, date('Y-m-d H:i:s', time() - 40 * 86400)]);
$c2 = wr7_count($pdo, 'contacts', $biz); $s2 = $c2['sum'];
if ($s2['rest'] !== $sm['rest'] + 1 || $s2['round'] !== $sm['round'] - 1 || $s2['total'] !== $sm['total'] || ($c2['ord']['panel'] ?? 0) !== 1 || ($c2['ord']['web'] ?? 0) !== 1) $fail('an order typed in the panel puts the customer in rest: ' . json_encode([$sm, $s2, $c2['ord'] ?? null]));
if (array_sum(array_column($c2['rest'], 1)) !== $s2['rest'] || !in_array(date('Y-m-d', time() - 2 * 86400), array_column($c2['rest'], 0), true)) $fail('rest by day with the panel order (his LAST order counts): ' . json_encode([$c2['rest'], $c2['rest_err'] ?? '']));
if ((string)$pdo->query("SELECT last_at FROM wa_r7_ord WHERE phone = '$panP'")->fetchColumn() !== date('Y-m-d H:i:s', time() - 2 * 86400)) $fail('the order book keeps the last order of both books');
$cb = $c2; $sm = $s2;
// 🆕 new customers = the files the team inserted: one row per file
$tg = function (int $ago, string $hm) use ($d0) { return 'import_' . strtolower(date('jMy', $d0 - $ago * 86400)) . '_' . $hm; }; $fA = $tg(0, '0900'); $fB = $tg(1, '2300'); $fOld = $tg(9, '1200');
$pdo->exec("CREATE TABLE IF NOT EXISTS wa_ctags (phone TEXT, tag TEXT, src TEXT DEFAULT 'person', at TEXT, PRIMARY KEY (phone, tag))"); $pdo->exec("CREATE TABLE IF NOT EXISTS wa_tagidx (phone TEXT, tag TEXT, PRIMARY KEY (phone, tag))");
foreach ([['9111111111', $fA, 0, 9], ['9111111112', $fB, 1, 23], ['9111111113', $fOld, 9, 12], [$panP, $fA, 0, 9], ['9111111111', 'campaign', 0, 9]] as [$ph1, $t1, $ag, $hr]) { $pdo->prepare("INSERT INTO wa_ctags (phone, tag, src, at) VALUES (?, ?, 'import', ?)")->execute([$ph1, $t1, date('Y-m-d H:i:s', $d0 - $ag * 86400 + $hr * 3600)]); $pdo->prepare("INSERT OR IGNORE INTO wa_tagidx (phone, tag) VALUES (?, ?)")->execute([$ph1, $t1]); }
$c0 = wr7_count($pdo, 'contacts', $biz); if ($c0['imp'] !== [] || ($S['wa_r7_new_from'] ?? '') === '') $fail('the files inserted before the start moment are not new customers (0 at the start): ' . json_encode($c0['imp']));
$S['wa_r7_new_from'] = '2000-01-01 00:00:00'; $c3 = wr7_count($pdo, 'contacts', $biz); $im = array_column($c3['imp'], null, 'b');
if (count($c3['imp']) !== 2 || ($im[$fA]['n'] ?? 0) !== 2 || ($im[$fA]['free'] ?? 0) !== 1 || ($im[$fA]['rest'] ?? 0) !== 1 || ($im[$fB]['free'] ?? 0) !== 1 || $c3['imp'][0]['b'] !== $fA) $fail('new customers = the inserted files of the last 7 days: ' . json_encode([$c3['imp'], $c3['imp_err'] ?? '']));
// the campaign filter cuts the same people as the count
$inF = function (array $f) use ($pdo) { [$fq, $pq] = wa_aud_where('contacts', $f); $q = $pdo->prepare("SELECT COUNT(*) AS n FROM $fq AND COALESCE(c.optout, 0) = 0"); $q->execute($pq); return (int)$q->fetch()['n']; };
if ($inF(['r7rest' => 15, 'r7lnout' => 7, 'r7date' => $biz]) !== $sm['round'] + $sm['old']) $fail('filter r7rest + r7lnout = the Round and the old lineup people: ' . $inF(['r7rest' => 15, 'r7lnout' => 7, 'r7date' => $biz]) . ' vs ' . json_encode($sm));
if ($inF(['r7new' => date('Y-m-d', $d0) . ',' . date('Y-m-d', $d0 - 86400), 'r7date' => $biz]) !== 2 || $inF(['r7new' => 'x', 'r7date' => $biz]) !== 0) $fail('filter r7new');
$r = wr7_make_new($pdo, [$fA], 1, ['skip_lineup' => 1, 'src' => 'contacts'], $biz, $now); $it = $pdo->query("SELECT phone FROM wa_camp_items WHERE camp_id = " . (int)($r['cid'] ?? 0))->fetchAll(PDO::FETCH_COLUMN);
if ($r['st'] !== 'done' || $it !== ['9111111111'] || empty($AUD['f']['r7rest']) || empty($AUD['f']['r7lnout']) || empty($AUD['f']['exclude_lineup']) || ($AUD['f']['gtags'] ?? null) !== [$fA]) $fail('a campaign for an inserted file (the one who ordered in the panel is left out): ' . json_encode([$r, $it, $AUD['f'] ?? null]));
if (wr7_make_new($pdo, ['nope'], 1, $cfg, $biz, $now)['st'] !== 'error' || wr7_make_new($pdo, ["import_x' OR 1=1"], 1, $cfg, $biz, $now)['st'] !== 'error') $fail('new customers: a wrong file name is refused');
$r = wr7_make($pdo, ['b1_60'], 1, ['skip_lineup' => 0, 'src' => 'contacts'], $biz, $today, $now); if (($AUD['f']['r7rest'] ?? 0) !== 15 || ($AUD['f']['r7lnout'] ?? 0) !== 7) $fail('every Round campaign carries the 15-day and the 7-day rule');

// ---- the TYPES of the 7-Day Lineup: one type per writer from what he wrote; sorted at night into wa_r7_ln; counted type x day; a campaign per type (and day)
foreach ([[['Hi'], false, 'hello'], [['hi', 'ok', 'send list'], false, 'talk'], [['50ml ka price?'], false, 'ml50'], [['20ML'], false, 'ml20'], [['100 ml chahiye', 'price kitna'], false, 'ml100'], [['price kya hai'], false, 'price'],
    [['winter ke liye best?'], false, 'season'], [['original hai?'], false, 'trust'], [['sample milega'], false, 'size'], [['my address is surat 395006'], false, 'pend'], [['price?'], true, 're'], [['price?', 'nahi chahiye'], false, 'notpx'], [['50 ml', 'not interested'], false, 'notpx'], [['price?', 'stop'], false, 'not'], [['hi', 'not interested'], false, 'not'],
    [['લગ્ન માટે જોઈએ'], false, 'season'], [['ભાવ કેટલા'], false, 'price'], [[], false, 'hello'], [['really nice'], false, 'hello']] as $cse) { $got = wr7_ln_type($cse[0], $cse[1]); if ($got !== $cse[2]) $fail('type of ' . json_encode($cse[0], JSON_UNESCAPED_UNICODE) . ': ' . $got . ' (want ' . $cse[2] . ')'); if (!isset(wr7_ln_types()[$got])) $fail('unknown type ' . $got); }
$pdo->exec("CREATE TABLE wa_messages (id INTEGER PRIMARY KEY AUTOINCREMENT, phone TEXT, dir TEXT, body TEXT, ts TEXT)");
$wr = function (string $ph1, int $daysAgo, array $msgs) use ($pdo, $d0) { $ts = date('Y-m-d H:i:s', $d0 - $daysAgo * 86400 + 15 * 3600); $pdo->prepare("INSERT INTO wa_contacts (phone, name, last_in_at) VALUES (?, ?, ?)")->execute([$ph1, 'L' . $ph1, $ts]); foreach ($msgs as $b) $pdo->prepare("INSERT INTO wa_messages (phone, dir, body, ts) VALUES (?, 'in', ?, ?)")->execute([$ph1, $b, $ts]); };
$wr('9222222221', 0, ['50 ml price']); $wr('9222222222', 1, ['50ML']); $wr('9222222223', 1, ['price kitna']); $wr('9222222224', 3, ['hi']); $wr('9222222225', 12, ['50 ml']);   // the last one wrote 12 days ago: not the lineup's
$so = wr7_ln_sort($pdo, $d0); $ty = $pdo->query("SELECT phone, typ FROM wa_r7_ln")->fetchAll(PDO::FETCH_KEY_PAIR);
if (($ty['9222222221'] ?? '') !== 'ml50' || ($ty['9222222222'] ?? '') !== 'ml50' || ($ty['9222222223'] ?? '') !== 'price' || ($ty['9222222224'] ?? '') !== 'hello' || isset($ty['9222222225']) || $so['n'] < 4) $fail('the night sorting: ' . json_encode([$so, $ty]));
$wr('9222222226', 0, ['100 ml']);   // wrote after the sorting: 'fresh' until tonight
$cl = wr7_count($pdo, 'contacts', $biz); $mx = []; foreach ($cl['lnt'] as $x) $mx[$x[0]][$x[1]] = $x[2];
if (array_sum(array_column($cl['lnt'], 2)) !== $cl['sum']['ln'] || ($mx['ml50'][date('Y-m-d', $d0)] ?? 0) !== 1 || ($mx['ml50'][date('Y-m-d', $d0 - 86400)] ?? 0) !== 1 || ($mx['fresh'][date('Y-m-d', $d0)] ?? 0) < 1) $fail('types x day must add up to the lineup box: ' . json_encode([$cl['lnt'], $cl['sum'], $cl['lnt_err'] ?? '']));
$phF = function (array $f) use ($pdo) { [$fq, $pq] = wa_aud_where('contacts', $f); $q = $pdo->prepare("SELECT c.phone FROM $fq AND COALESCE(c.optout, 0) = 0 ORDER BY c.phone"); $q->execute($pq); return $q->fetchAll(PDO::FETCH_COLUMN); };
if ($phF(['r7ln' => 'ml50', 'r7lndays' => 7, 'r7date' => $biz]) !== ['9222222221', '9222222222'] || $phF(['r7ln' => 'ml50', 'r7lnd' => '1', 'r7lndays' => 7, 'r7date' => $biz]) !== ['9222222222'] || $phF(['r7ln' => 'ml50,price', 'r7lnd' => '0,1', 'r7lndays' => 7, 'r7date' => $biz]) !== ['9222222221', '9222222222', '9222222223']) $fail('filter r7ln / r7lnd');
if (!in_array('9222222226', $phF(['r7ln' => 'fresh', 'r7lndays' => 7, 'r7date' => $biz]), true) || in_array('9222222221', $phF(['r7ln' => 'fresh', 'r7lndays' => 7, 'r7date' => $biz]), true) || $phF(['r7ln' => 'x;y', 'r7lndays' => 7, 'r7date' => $biz]) !== [] || $phF(['r7ln' => 'ml50', 'r7lnd' => '9', 'r7lndays' => 7, 'r7date' => $biz]) !== []) $fail('filter r7ln: fresh / a wrong type or day = nobody');
$r = wr7_make_ln($pdo, ['ml50'], [1], 1, ['skip_lineup' => 1, 'src' => 'contacts'], $biz, $now); $it = $pdo->query("SELECT phone FROM wa_camp_items WHERE camp_id = " . (int)($r['cid'] ?? 0))->fetchAll(PDO::FETCH_COLUMN);
if ($r['st'] !== 'done' || $it !== ['9222222222'] || isset($AUD['f']['r7lnout']) || isset($AUD['f']['exclude_lineup']) || empty($AUD['f']['r7rest'])) $fail('a campaign for one type x one day of the lineup: ' . json_encode([$r, $it, $AUD['f'] ?? null]));
if (($AUD['skip_talking'] ?? null) !== 0 || ($AUD['gap_days'] ?? null) !== 0) $fail('a Lineup campaign is not held back by "chatting in the last 3 days" / "a campaign in the last 3 days" (it is FOR the people who wrote lately): ' . json_encode($AUD));
$r2 = wr7_make_ln($pdo, ['ml50'], [1], 1, ['skip_lineup' => 1, 'src' => 'contacts'], $biz, $now); if ($r2['st'] !== 'empty') $fail('the same person does not get two Lineup messages in one sales day: ' . json_encode($r2));
$pdo->exec("ALTER TABLE wa_messages ADD COLUMN mtype TEXT DEFAULT 'text'"); $pdo->exec("ALTER TABLE wa_messages ADD COLUMN who TEXT DEFAULT ''"); $pdo->exec("ALTER TABLE wa_messages ADD COLUMN status TEXT DEFAULT 'sent'");
$pdo->prepare("INSERT INTO wa_messages (phone, dir, body, ts, mtype, who, status) VALUES ('9222222223', 'out', 'x', ?, 'template', 'campaign', 'sent'), ('9222222224', 'out', 'x', ?, 'template', 'campaign', 'failed'), ('9222222221', 'out', 'x', ?, 'template', 'campaign', 'sent')")->execute([date('Y-m-d H:i:s', $now - 600), date('Y-m-d H:i:s', $now - 600), date('Y-m-d H:i:s', $d0 + 9 * 3600)]);
$g0 = wr7_got_today($pdo, $biz, $now); if (empty($g0['9222222223']) || isset($g0['9222222224']) || isset($g0['9222222221']) || empty($g0['9222222222'])) $fail('got a campaign message in this sales day (from 10 AM; a failed one does not count) or waits in one: ' . json_encode($g0));
// 🔁 replied to a Lineup message and did not order = 'rply' from the next sorting (his days count from the reply); did not reply = his own type, day by day; said no / address first
foreach ([[['ok'], false, true, 'rply'], [['50 ml', 'thoda kam karo'], false, true, 'rply'], [['ok'], true, true, 'rply'], [['price?', 'nahi chahiye'], false, true, 'notpx'], [['hi', 'not interested'], false, true, 'not'], [['my address is surat 395006'], false, true, 'pend'], [['50 ml'], false, false, 'ml50']] as $cse) { $got = wr7_ln_type($cse[0], $cse[1], $cse[2]); if ($got !== $cse[3]) $fail('type of a replier ' . json_encode($cse) . ': ' . $got); }
$pdo->exec("ALTER TABLE wa_camp_items ADD COLUMN sent_at TEXT"); $pdo->prepare("INSERT INTO wa_campaigns (name, status, created_at) VALUES ('🔄 Lineup · Asked for 50 ml · 2 days ago', 'done', ?)")->execute([date('Y-m-d H:i:s', $d0 - 86400 + 9 * 3600)]); $lcid = (int)$pdo->lastInsertId();
foreach (['9222222231' => 'sent', '9222222232' => 'sent', '9222222233' => 'failed'] as $ph1 => $st1) { $pdo->prepare("INSERT INTO wa_camp_items (camp_id, phone, name, status, sent_at) VALUES (?, ?, '', ?, ?)")->execute([$lcid, $ph1, $st1, date('Y-m-d H:i:s', $d0 - 86400 + 10 * 3600)]); $wr($ph1, 2, ['50 ml']); }
foreach (['9222222231', '9222222233'] as $ph1) { $ts1 = date('Y-m-d H:i:s', $d0 - 86400 + 15 * 3600); $pdo->prepare("INSERT INTO wa_messages (phone, dir, body, ts) VALUES (?, 'in', 'ok bhejo', ?)")->execute([$ph1, $ts1]); $pdo->prepare("UPDATE wa_contacts SET last_in_at = ? WHERE phone = ?")->execute([$ts1, $ph1]); }
$so = wr7_ln_sort($pdo, $d0); $ty = $pdo->query("SELECT phone, typ FROM wa_r7_ln")->fetchAll(PDO::FETCH_KEY_PAIR);
if (($ty['9222222231'] ?? '') !== 'rply' || ($ty['9222222232'] ?? '') !== 'ml50' || ($ty['9222222233'] ?? '') !== 'ml50' || ($ty['9222222222'] ?? '') !== 'ml50' || ($so['lnsent'] ?? 0) !== 2) $fail('the night sorting: replied after our Lineup message = rply; not replied / our message failed = his own type: ' . json_encode([$so, $ty]));
if ($phF(['r7ln' => 'rply', 'r7lnd' => '1', 'r7lndays' => 7, 'r7date' => $biz]) !== ['9222222231'] || $phF(['r7ln' => 'ml50', 'r7lnd' => '2', 'r7lndays' => 7, 'r7date' => $biz]) !== ['9222222232']) $fail('the replier is at day 1 of rply (from his reply), the one who did not reply at day 2 of ml50');
foreach ([[['nope'], []], [[], []], [['ml50'], [7]]] as $bad) if (wr7_make_ln($pdo, $bad[0], $bad[1], 1, $cfg, $biz, $now)['st'] !== 'error') $fail('lineup: a wrong type / day is refused ' . json_encode($bad));
// the Round does not take the lineup's people
if (array_intersect(['9222222221', '9222222222', '9222222223', '9222222224'], $phF(['r7rest' => 15, 'r7lnout' => 7, 'r7date' => $biz]))) $fail('the writers of the last 7 days are not in the Round');

// ---- 🪜 the LADDER (owner, 3 Dec 2026): inside a type, who already got which message of this page's Lineup, in order; a step = its own campaign; a failed one counts only when
//      the utility rescue reached him; his type changes = a new ladder; he writes again inside the 7 days = the ladder goes on; who got one today moves up tomorrow
$pdo->exec("CREATE TABLE wa_arsc (item_id INT PRIMARY KEY, phone TEXT, ok INT, at TEXT)");
$S['wa_r7_ord_at'] = date('Y-m-d H:i');
$lad = function () use ($pdo, $biz, $now) { return wr7_lad_map($pdo, $biz, $now, ['ml20', 'rply'])['ph']; };
foreach (['9333333301', '9333333302', '9333333303', '9333333304', '9333333305'] as $ph1) $wr($ph1, 2, ['20 ml price?']);
$so = wr7_ln_sort($pdo, $d0); $ty = $pdo->query("SELECT phone, typ, since FROM wa_r7_ln WHERE phone LIKE '93333333%'")->fetchAll(PDO::FETCH_ASSOC);
if (count($ty) !== 5 || array_unique(array_column($ty, 'typ')) !== ['ml20'] || in_array(null, array_column($ty, 'since'), true)) $fail('ladder: the sorting keeps the start of the stay: ' . json_encode($ty));
$L = $lad(); foreach (['9333333301', '9333333305'] as $ph1) if (($L[$ph1]['k'] ?? '') !== '0' || !empty($L[$ph1]['today'])) $fail('ladder: nothing sent yet = step 0: ' . json_encode($L[$ph1] ?? null));
// day 1 (yesterday): the 20 ml offer (-501) went to 01..04: 01 / 02 got it, 03 failed and the rescue reached him, 04 failed and was not rescued
$mkL = function (string $t, int $from, string $at) use ($pdo) { $pdo->prepare("INSERT INTO wa_campaigns (name, audience, status, created_at) VALUES (?, ?, 'done', ?)")->execute(['🔄 Lineup · ' . $t, json_encode(['r7' => ['ln' => 1, 'types' => [$t], 'from' => $from]]), $at]); return (int)$pdo->lastInsertId(); };
$y = date('Y-m-d H:i:s', $d0 - 86400 + 11 * 3600); $c1 = $mkL('ml20', -501, $y);
$it = function (int $c, string $ph1, string $st, string $ls, string $at) use ($pdo) { $pdo->prepare("INSERT INTO wa_camp_items (camp_id, phone, name, status, last_status, sent_at) VALUES (?, ?, '', ?, ?, ?)")->execute([$c, $ph1, $st, $ls, $at]); return (int)$pdo->lastInsertId(); };
$it($c1, '9333333301', 'sent', 'read', $y); $it($c1, '9333333302', 'sent', 'delivered', $y); $i3 = $it($c1, '9333333303', 'sent', 'failed', $y); $it($c1, '9333333304', 'failed', 'failed', $y);
$pdo->prepare("INSERT INTO wa_arsc (item_id, phone, ok) VALUES (?, '9333333303', 1)")->execute([$i3]);
$L = $lad();
if (($L['9333333301']['k'] ?? '') !== '-501' || ($L['9333333302']['k'] ?? '') !== '-501' || ($L['9333333303']['k'] ?? '') !== '-501' || (int)($L['9333333303']['u'] ?? 0) !== 1 || ($L['9333333304']['k'] ?? '') !== '0' || ($L['9333333305']['k'] ?? '') !== '0')
    $fail('ladder after day 1: got it / rescued as utility = step 1, failed and not rescued = still step 0: ' . json_encode(array_intersect_key($L, array_flip(['9333333301', '9333333302', '9333333303', '9333333304', '9333333305']))));
// a campaign for step 1 only ("excitement", -502): 01, 02, 03 - not 04 / 05 (step 0)
$r = wr7_make_ln($pdo, ['ml20'], [], 1, ['skip_lineup' => 1, 'src' => 'contacts'], $biz, $now, '-501'); $got = $pdo->query("SELECT phone FROM wa_camp_items WHERE camp_id = " . (int)($r['cid'] ?? 0) . " ORDER BY phone")->fetchAll(PDO::FETCH_COLUMN);
if (($r['st'] ?? '') !== 'done' || $got !== ['9333333301', '9333333302', '9333333303'] || strpos((string)$pdo->query("SELECT name FROM wa_campaigns WHERE id = " . (int)$r['cid'])->fetchColumn(), 'step 2') === false) $fail('a campaign for step 1 of the ladder = only who got the 20 ml offer: ' . json_encode([$r, $got]));
$L = $lad(); if (empty($L['9333333301']['today']) || !empty($L['9333333304']['today'])) $fail('ladder: who waits in a campaign is "today" (moves up tomorrow): ' . json_encode($L['9333333301'] ?? null));
$r2 = wr7_make_ln($pdo, ['ml20'], [], 1, ['skip_lineup' => 1, 'src' => 'contacts'], $biz, $now, '0'); $got = $pdo->query("SELECT phone FROM wa_camp_items WHERE camp_id = " . (int)($r2['cid'] ?? 0) . " ORDER BY phone")->fetchAll(PDO::FETCH_COLUMN);
if (($r2['st'] ?? '') !== 'done' || $got !== ['9333333304', '9333333305']) $fail('step 0 of the ladder = nothing from this page yet (the failed, not rescued one too): ' . json_encode([$r2, $got]));
foreach ([['ml20', 'rply'], ['ml20']] as $i => $tt) if (wr7_make_ln($pdo, $tt, [], 1, ['skip_lineup' => 1, 'src' => 'contacts'], $biz, $now, $i ? 'x;1' : '0')['st'] !== 'error') $fail('ladder: a step is for ONE type, and a wrong step is refused');
// the next day: the queued ones were sent (excitement = campaign 1); 01 got the 20 ml offer + excitement = step 2; the heavy offer goes to step 2 only
$pdo->exec("UPDATE wa_camp_items SET status = 'sent', last_status = 'delivered', sent_at = '" . date('Y-m-d H:i:s', $now - 3 * 86400 + 3600) . "' WHERE status = 'queued' AND phone LIKE '93333333%'");
$pdo->exec("UPDATE wa_camp_items SET sent_at = '" . date('Y-m-d H:i:s', $now - 3 * 86400 + 3600) . "' WHERE camp_id = " . (int)$r['cid']); $pdo->exec("UPDATE wa_camp_items SET sent_at = '" . date('Y-m-d H:i:s', $now - 3 * 86400 + 3600) . "' WHERE camp_id = " . (int)$r2['cid']);
$pdo->exec("UPDATE wa_camp_items SET sent_at = '" . date('Y-m-d H:i:s', $now - 4 * 86400) . "' WHERE camp_id = $c1");   // order: the 20 ml offer first, then excitement
$pdo->exec("UPDATE wa_r7_ln SET since = '" . date('Y-m-d H:i:s', $now - 5 * 86400) . "' WHERE phone LIKE '93333333%'");
$L = $lad(); if (($L['9333333301']['k'] ?? '') !== '-501>1' || ($L['9333333304']['k'] ?? '') !== '1' || !empty($L['9333333301']['today'])) $fail('ladder the next day: 20 ml offer -> excitement = step 2 (in order); who got only excitement is on his own step: ' . json_encode(array_intersect_key($L, array_flip(['9333333301', '9333333304']))));
if (wr7_lad_label($pdo, '-501>1') !== '2 got: tpl501 → camp1' || wr7_lad_label($pdo, '0') !== 'nothing from this page yet') $fail('the step in words: ' . wr7_lad_label($pdo, '-501>1'));
// his stay: messages before the start of his current stay in the Lineup do not count (he was 7+ days quiet and came back)
$pdo->exec("UPDATE wa_r7_ln SET since = '" . date('Y-m-d H:i:s', $now - 2 * 86400) . "' WHERE phone = '9333333302'"); $L = $lad(); if (($L['9333333302']['k'] ?? '') !== '0') $fail('ladder: a new stay starts at step 0: ' . json_encode($L['9333333302'] ?? null));
// his type changes = a new ladder: 01 becomes 'rply' -> nothing of the ml20 campaigns counts there
$pdo->exec("UPDATE wa_r7_ln SET typ = 'rply' WHERE phone = '9333333301'"); $L = $lad(); if (($L['9333333301']['t'] ?? '') !== 'rply' || ($L['9333333301']['k'] ?? '') !== '0') $fail('ladder: another type = a new ladder: ' . json_encode($L['9333333301'] ?? null));
$I = wr7_lad_info($pdo, $biz, $now); $st20 = $I['types']['ml20']['steps'] ?? []; if (!$st20 || $st20[0]['k'] !== '0' || array_sum(array_column($st20, 'n')) < 3 || !isset($I['types']['rply'])) $fail('the ladder for the page, per type and step: ' . json_encode($I));
// the stay: the night sorting keeps "since" while he keeps writing, a new one after 7+ quiet days
$pdo->exec("UPDATE wa_r7_ln SET since = '2026-01-01 10:00:00', li = '" . date('Y-m-d H:i:s', $d0 - 3 * 86400) . "' WHERE phone = '9333333305'"); $pdo->exec("UPDATE wa_r7_ln SET since = '2026-01-01 10:00:00', li = '" . date('Y-m-d H:i:s', $d0 - 20 * 86400) . "' WHERE phone = '9333333304'");
wr7_ln_sort($pdo, $d0); $sn = $pdo->query("SELECT phone, since FROM wa_r7_ln WHERE phone IN ('9333333304', '9333333305')")->fetchAll(PDO::FETCH_KEY_PAIR);
if (($sn['9333333305'] ?? '') !== '2026-01-01 10:00:00' || ($sn['9333333304'] ?? '') === '2026-01-01 10:00:00') $fail('the stay: kept while he writes within the days, new after a long quiet: ' . json_encode($sn));

// ---- ⏰ timed starts: made by the minute job when their time comes, with the people of that moment; never twice; too late / already sent = not started
$S['wa_r7_log'] = '[]'; $S['wa_load_pause'] = ''; $S['wa_load_pause_sched'] = '';
$mk = function (string $id, int $at, array $x = []) use ($today) { return $x + ['id' => $id, 'at' => $at, 'st' => 'wait', 'kind' => 'round', 'camp' => 1, 'keys' => ['b1_60'], 'segs' => ['b1_60'], 'part' => $today, 'files' => [], 'types' => [], 'days' => [], 'by' => 7]; };
wr7_plan_save($pdo, [$mk('later', time() + 3600), $mk('due', time() - 60), $mk('old', time() - 7 * 3600, ['keys' => ['b2_60'], 'segs' => ['b2_60']])]);
if ((int)$S['wa_r7_plan_next'] !== time() - 7 * 3600 && abs((int)$S['wa_r7_plan_next'] - (time() - 7 * 3600)) > 2) $fail('the next timed start is the earliest waiting one');
$before = (int)$pdo->query("SELECT COUNT(*) AS n FROM wa_campaigns")->fetch()['n']; $pr = wr7_plan_run($pdo, time(), 40); $lg = json_decode($S['wa_r7_log'], true); $left = wr7_plan($pdo);
$made = (int)$pdo->query("SELECT COUNT(*) AS n FROM wa_campaigns")->fetch()['n'] - $before; $bySt = array_column($pr, 1, 0);
if (($bySt['due'] ?? '') !== 'done' || ($bySt['old'] ?? '') !== 'missed' || isset($bySt['later']) || $made !== 1 || count($left) !== 1 || $left[0]['id'] !== 'later') $fail('timed starts: the due one is made, the 7-hours-late one is not, the later one waits: ' . json_encode([$pr, $made, $left]));
$dn = array_values(array_filter($lg, function ($x) { return ($x['st'] ?? '') === 'done'; })); if (count($dn) !== 1 || empty($dn[0]['timed']) || (int)$dn[0]['n'] < 1 || $dn[0]['segs'] !== ['b1_60']) $fail('a timed start is in the report with its time: ' . json_encode($lg));
wr7_plan_save($pdo, [$mk('twice', time() - 30)]); $pr = wr7_plan_run($pdo, time(), 40); if (($pr[0][1] ?? '') !== 'skipped' || wr7_plan($pdo)) $fail('the same part is not sent twice in a sales day by a timed start: ' . json_encode($pr));
$S['wa_load_pause'] = json_encode(['on' => 1, 'ids' => [5, 6]]); wr7_plan_save($pdo, [$mk('held', time() - 30, ['keys' => ['b2_60'], 'segs' => ['b2_60']])]); $pr = wr7_plan_run($pdo, time(), 40);
if (($pr[0][1] ?? '') !== 'held') $fail('campaigns held for the server load: a timed start he was not asked about does not start by itself: ' . json_encode($pr)); $S['wa_load_pause'] = '';
wr7_plan_save($pdo, [$mk('cut', time() - 30, ['st' => 'making', 't' => time() - 1000, 'keys' => ['b2_30'], 'segs' => ['b2_30']])]); $before = (int)$pdo->query("SELECT COUNT(*) AS n FROM wa_campaigns")->fetch()['n']; $pr = wr7_plan_run($pdo, time(), 40);
if (($pr[0][1] ?? '') !== 'error' || (int)$pdo->query("SELECT COUNT(*) AS n FROM wa_campaigns")->fetch()['n'] !== $before) $fail('a timed start that was cut off is reported, never made a second time: ' . json_encode($pr));
// ---- 🛟 owner 4 Dec 2026: who a Lineup campaign leaves out ONLY because Meta holds marketing to him gets a utility message instead ("To utility:" rows for the utility rescue)
$pdo->exec("ALTER TABLE wa_camp_items ADD COLUMN err_code INT DEFAULT 0");
$HELD = [['phone' => '9333333331', 'name' => 'H1', 'code' => 131049], ['phone' => '9222222223', 'name' => 'H2', 'code' => 131050]]; $NOSEND = true;
$r3 = wr7_make_ln($pdo, ['ml50'], [0], 1, ['skip_lineup' => 1, 'src' => 'contacts'], $biz, $now); $c3 = (int)($r3['cid'] ?? 0);
$hr = $pdo->query("SELECT phone, status, err, err_code FROM wa_camp_items WHERE camp_id = " . $c3)->fetchAll(); $cs3 = (string)$pdo->query("SELECT status FROM wa_campaigns WHERE id = " . $c3)->fetchColumn();
if (($r3['st'] ?? '') !== 'done' || (int)($r3['held'] ?? 0) !== 1 || count($hr) !== 1 || $hr[0]['phone'] !== '9333333331' || $hr[0]['status'] !== 'skipped' || strpos((string)$hr[0]['err'], 'To utility:') !== 0 || (int)$hr[0]['err_code'] !== 131049 || $cs3 !== 'done' || empty($AUD['held_list']))
    $fail('all held by Meta: nothing goes as marketing, a utility row for each who got no campaign message today (9222222223 got one): ' . json_encode([$r3, $hr, $cs3]));
$S['wr7_held_util'] = '0'; $r4 = wr7_make_ln($pdo, ['ml50'], [0], 1, ['skip_lineup' => 1, 'src' => 'contacts'], $biz, $now); if (($r4['st'] ?? '') !== 'empty' || !empty($AUD['held_list'])) $fail('wr7_held_util = 0 switches the utility hand-over off: ' . json_encode($r4)); unset($S['wr7_held_util']);
$lmT = ['9333333331' => ['k' => '0', 'today' => false], '9333333332' => ['k' => '-5', 'today' => false], '9333333333' => ['k' => '0', 'today' => true]];
if (array_column(wr7_held_keep([['phone' => '9333333331'], ['phone' => '9333333332'], ['phone' => '9333333333'], ['phone' => '9333333334']], ['9333333334' => 1], $lmT, '0'), 'phone') !== ['9333333331']) $fail('held people keep the ladder step and the one-message-a-day rule');
// the catch-up: a Lineup campaign made before the rule hands its held people over once
$pdo->prepare("INSERT INTO wa_campaigns (name, tpl_id, audience, status, created_at) VALUES ('🔄 Lineup · Asked for 50 ml · today (before the rule)', 0, ?, 'done', ?)")->execute([json_encode(['src' => 'contacts', 'f' => ['r7ln' => 'ml50', 'r7lndays' => 7, 'r7date' => $biz], 'r7' => ['ln' => 1, 'types' => ['ml50']]]), date('Y-m-d H:i:s', $now - 3600)]); $c5 = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO wa_camp_items (camp_id, phone, name, status) VALUES (?, '9333333336', '', 'sent')")->execute([$c5]);
$HELD = [['phone' => '9333333335', 'name' => 'H5', 'code' => 130472], ['phone' => '9333333336', 'name' => 'H6', 'code' => 131049]]; $S['wr7_held_fill_at'] = '0'; $fo = wr7_held_fill($pdo, $now, 15);
$h5 = $pdo->query("SELECT phone, err_code FROM wa_camp_items WHERE camp_id = $c5 AND status = 'skipped' AND err LIKE 'To utility:%'")->fetchAll(); $tot = fn() => (int)$pdo->query("SELECT COUNT(*) FROM wa_camp_items WHERE err LIKE 'To utility:%'")->fetchColumn(); $t1 = $tot();
if (count($h5) !== 1 || $h5[0]['phone'] !== '9333333335' || (int)$h5[0]['err_code'] !== 130472 || $fo['n'] < 1 || isset($fo['err'])) $fail('the catch-up hands the held people of an earlier Lineup campaign over (not who is in it already): ' . json_encode([$fo, $h5]));
$S['wr7_held_fill_at'] = '0'; $fo2 = wr7_held_fill($pdo, $now, 15); if ($tot() !== $t1 || $fo2['c'] !== 0) $fail('the catch-up does each campaign once: ' . json_encode($fo2));
$S['wr7_held_fill_at'] = (string)($now - 60); $fo3 = wr7_held_fill($pdo, $now, 15); if ($fo3['c'] !== 0) $fail('the catch-up runs at most once in 3 minutes');
$HELD = []; $NOSEND = false;
echo "round7 ok (" . count($segs) . " parts, " . count($exp) . " customers each in one part, 7 days = the whole part, manual start, failed -> own message, 2-module mode leaves out recent writers, the boxes add up, panel orders rest too, new customers = inserted files, lineup types sorted and sent by type, the ladder by what was sent, timed starts)\n";
