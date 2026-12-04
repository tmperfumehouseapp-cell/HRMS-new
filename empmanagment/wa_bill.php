<?php
/**
 * wa_bill.php — 💰 Billing & spend (WhatsApp → Results → Billing). Admin only.
 *   wa.bill        GET from, to (Y-m-d), by = day | month, src = all | campaign | followup | order | flow | other
 *                  → what the paid WhatsApp messages (templates) cost per day / month and what they brought back:
 *                    sent, delivered, read, failed, paid marketing / utility, free, cost (₹, per source), replies within 2 days,
 *                    orders within 7 days (Shopify, matched by phone, credited to the LAST template that customer got before ordering), revenue,
 *                    return per ₹1 and cost per order; best / least effective day; every campaign in the range; Meta's own figures when Meta gives them.
 * How Meta bills: one charge per template message DELIVERED (marketing, utility, authentication; utility inside an open 24-hour chat is free).
 * The exact category / free flag Meta sends with each status (pricing) is kept on the message by the webhook (wa.php → wa_messages.bill_cat / billable);
 * older messages are estimated: order updates and the utility versions of campaigns = utility, everything else = marketing.
 */
if (!isset($pdo) || !function_exists('json_response')) { return; }

if (!function_exists('wab_report')) {

function wab_cols(PDO $pdo): bool
{
    static $ok = null; if ($ok !== null) return $ok;
    foreach (['bill_cat' => "VARCHAR(16) NOT NULL DEFAULT ''", 'billable' => 'TINYINT NULL'] as $c => $def) {
        try { $pdo->query("SELECT $c FROM wa_messages LIMIT 0"); } catch (PDOException $e) { try { $pdo->exec("ALTER TABLE wa_messages ADD COLUMN $c $def"); } catch (PDOException $e2) { return $ok = false; } }
    }
    return $ok = true;
}
function wab_rates(PDO $pdo): array
{
    $c = function_exists('wa_team_cfg') ? wa_team_cfg($pdo) : [];
    $m = (float)($c['rate_marketing'] ?? 1.09); $u = (float)($c['rate_utility'] ?? 0.15);
    return ['marketing' => $m, 'utility' => $u, 'authentication' => $u, 'marketing_lite' => $m, 'service' => 0.0];
}
/** Meta's own cost per day (pricing analytics of every WhatsApp account), cached for an hour. ['days' => [Y-m-d => ₹], 'error' => ''] */
function wab_meta(PDO $pdo, string $from, string $to): array
{
    $key = 'wab_meta_' . md5($from . $to); $c = null; try { $c = json_decode((string)setting_get($pdo, $key, ''), true); } catch (Throwable $e) { }
    if (is_array($c) && (int)($c['at'] ?? 0) > time() - 3600) return $c;
    $o = ['at' => time(), 'days' => [], 'error' => '', 'currency' => ''];
    $tok = function_exists('wa_cfg_val') ? wa_cfg_val('WA_TOKEN') : ''; $wabas = function_exists('wa_wabas') ? wa_wabas($pdo) : [];
    if ($tok === '' || !$wabas || !function_exists('wa_http')) { $o['error'] = 'No WhatsApp account is connected.'; return $o; }
    $s = strtotime($from . ' 00:00:00'); $e = min(time(), strtotime($to . ' 23:59:59') + 1); $got = false;
    foreach ($wabas as $w) {
        $f = 'pricing_analytics.start(' . $s . ').end(' . $e . ').granularity(DAILY).dimensions(["PRICING_CATEGORY","PRICING_TYPE"])';
        try { [$code, $d] = wa_http('GET', 'https://graph.facebook.com/' . (function_exists('wa_graph') ? wa_graph() : 'v21.0') . '/' . rawurlencode($w) . '?fields=' . rawurlencode($f), ['Authorization: Bearer ' . $tok]); } catch (Throwable $ex) { $code = 0; $d = null; }
        if ($code < 200 || $code >= 300 || !is_array($d)) { $o['error'] = 'Meta did not share its cost figures' . (is_array($d) && !empty($d['error']['message']) ? ': ' . mb_substr((string)$d['error']['message'], 0, 160) : ' (HTTP ' . $code . ')'); continue; }
        foreach ((array)($d['pricing_analytics']['data'] ?? []) as $blk) foreach ((array)($blk['data_points'] ?? []) as $p) {
            $day = date('Y-m-d', (int)($p['start'] ?? 0)); $o['days'][$day] = round(($o['days'][$day] ?? 0) + (float)($p['cost'] ?? 0), 2); $got = true;
        }
    }
    if ($got) $o['error'] = '';
    try { setting_set($pdo, $key, json_encode($o)); } catch (Throwable $e2) { }
    return $o;
}
function wab_src(string $who): string { return in_array($who, ['campaign', 'followup', 'order', 'flow', 'bulk'], true) ? $who : 'other'; }   // 'bulk' = sent from Chats → Select chats (wa_bulk_log), owner 28 Nov 2026

function wab_report(PDO $pdo, string $from, string $to, string $by = 'day', string $src = 'all'): array
{
    $hasCols = wab_cols($pdo); $R = wab_rates($pdo); $by = $by === 'month' ? 'month' : 'day';
    $f0 = $from . ' 00:00:00'; $t0 = $to . ' 23:59:59';
    $sql = "SELECT m.phone, m.wamid, m.status, m.who, m.ts, " . ($hasCols ? 'm.bill_cat, m.billable' : "'' AS bill_cat, NULL AS billable") . ", COALESCE(i.camp_id, 0) AS camp_id, COALESCE(i.variant, '') AS variant
            FROM wa_messages m LEFT JOIN wa_camp_items i ON i.wamid = m.wamid AND m.wamid <> '' WHERE m.dir = 'out' AND m.mtype = 'template' AND m.ts BETWEEN ? AND ? ORDER BY m.ts";
    try { $q = $pdo->prepare($sql); $q->execute([$f0, $t0]); $msgs = $q->fetchAll(); }
    catch (PDOException $e) { $q = $pdo->prepare(str_replace(["LEFT JOIN wa_camp_items i ON i.wamid = m.wamid AND m.wamid <> '' ", 'COALESCE(i.camp_id, 0)', "COALESCE(i.variant, '')"], ['', '0', "''"], $sql)); $q->execute([$f0, $t0]); $msgs = $q->fetchAll(); }
    // 📨 owner (28 Nov 2026): the bulk sends from Chats → Select chats (wa_bulk_log) are their own source "Bulk send from Chats" instead of "Other templates"
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS wa_bulk_log (wamid VARCHAR(120) NOT NULL PRIMARY KEY, phone VARCHAR(12) NOT NULL, tpl_id INT NOT NULL DEFAULT 0, emp_id INT NOT NULL DEFAULT 0, at DATETIME NOT NULL, KEY k_at (at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $bq = $pdo->prepare("SELECT wamid FROM wa_bulk_log WHERE at BETWEEN ? AND ?"); $bq->execute([date('Y-m-d H:i:s', strtotime($f0) - 7200), $t0]); $bk = array_flip(array_map('strval', $bq->fetchAll(PDO::FETCH_COLUMN)));
        if ($bk) foreach ($msgs as $i => $m) if ((string)$m['who'] === 'emp' && isset($bk[(string)($m['wamid'] ?? '')])) $msgs[$i]['who'] = 'bulk';
    } catch (Throwable $e) { error_log('wab bulk: ' . $e->getMessage()); }
    if ($src !== 'all') $msgs = array_values(array_filter($msgs, fn($m) => wab_src((string)$m['who']) === $src));
    $exact = 0;
    // replies: the customer wrote within 2 days after the message
    $in = []; $q = $pdo->prepare("SELECT phone, ts FROM wa_messages WHERE dir = 'in' AND ts BETWEEN ? AND ? ORDER BY ts"); $q->execute([$f0, date('Y-m-d H:i:s', strtotime($t0) + 2 * 86400)]);
    foreach ($q->fetchAll() as $r) $in[(string)$r['phone']][] = strtotime((string)$r['ts']);
    // orders: within 7 days after a delivered message, credited to the last message before the order
    $byPhone = []; foreach ($msgs as $i => $m) { $msgs[$i]['t'] = strtotime((string)$m['ts']); $byPhone[(string)$m['phone']][] = $i; }
    $credit = [];
    try {
        $q = $pdo->prepare("SELECT phone, created_at, total, financial_status FROM shop_orders WHERE COALESCE(tags, '') NOT LIKE '%wa-rx%' AND created_at BETWEEN ? AND ? AND phone <> ''"); $q->execute([$f0, date('Y-m-d H:i:s', strtotime($t0) + 7 * 86400)]);
        foreach ($q->fetchAll() as $o) {
            if (preg_match('/void|refund/i', (string)$o['financial_status'])) continue;
            $k = function_exists('wa_key') ? wa_key($o['phone']) : substr(preg_replace('/\D/', '', (string)$o['phone']), -10); if (!isset($byPhone[$k])) continue; $ot = strtotime((string)$o['created_at']); $best = -1;
            foreach ($byPhone[$k] as $i) { $m = $msgs[$i]; if (!in_array($m['status'], ['delivered', 'read'], true)) continue; if ($m['t'] < $ot && $m['t'] >= $ot - 7 * 86400) $best = $i; }
            if ($best >= 0) { $credit[$best]['n'] = ($credit[$best]['n'] ?? 0) + 1; $credit[$best]['rev'] = ($credit[$best]['rev'] ?? 0) + (float)$o['total']; }
        }
    } catch (PDOException $e) { }
    $blank = ['sent' => 0, 'delivered' => 0, 'read' => 0, 'failed' => 0, 'paid_m' => 0, 'paid_u' => 0, 'free' => 0, 'cost' => 0.0, 'cost_src' => ['campaign' => 0.0, 'followup' => 0.0, 'order' => 0.0, 'flow' => 0.0, 'bulk' => 0.0, 'other' => 0.0], 'replied' => 0, 'orders' => 0, 'revenue' => 0.0];
    $rows = []; $camps = []; $srcT = []; $tot = $blank;
    $add = function (array &$a, array $x) { foreach ($x as $k => $v) { if ($k === 'cost_src') { foreach ($v as $s => $c) $a['cost_src'][$s] += $c; } else $a[$k] += $v; } };
    foreach ($msgs as $i => $m) {
        $st = (string)$m['status']; $dl = in_array($st, ['delivered', 'read'], true); $s = wab_src((string)$m['who']);
        $cat = strtolower(trim((string)$m['bill_cat'])); if ($cat !== '') $exact++;
        if ($cat === '') $cat = ($s === 'order' || $m['variant'] === 'U') ? 'utility' : 'marketing';
        $free = $m['billable'] !== null && (int)$m['billable'] === 0; $paid = $dl && !$free; $cost = $paid ? (float)($R[$cat] ?? $R['marketing']) : 0.0;
        $rep = 0; foreach ($in[(string)$m['phone']] ?? [] as $t) { if ($t > $m['t'] && $t <= $m['t'] + 2 * 86400) { $rep = 1; break; } }
        $x = ['sent' => 1, 'delivered' => $dl ? 1 : 0, 'read' => $st === 'read' ? 1 : 0, 'failed' => $st === 'failed' ? 1 : 0, 'paid_m' => $paid && !in_array($cat, ['utility', 'authentication'], true) ? 1 : 0, 'paid_u' => $paid && in_array($cat, ['utility', 'authentication'], true) ? 1 : 0,
            'free' => $dl && !$paid ? 1 : 0, 'cost' => $cost, 'cost_src' => [$s => $cost], 'replied' => $rep, 'orders' => (int)($credit[$i]['n'] ?? 0), 'revenue' => (float)($credit[$i]['rev'] ?? 0)];
        $x['cost_src'] += ['campaign' => 0.0, 'followup' => 0.0, 'order' => 0.0, 'flow' => 0.0, 'bulk' => 0.0, 'other' => 0.0];
        $key = $by === 'month' ? substr((string)$m['ts'], 0, 7) : substr((string)$m['ts'], 0, 10);
        if (!isset($rows[$key])) $rows[$key] = $blank; $add($rows[$key], $x); $add($tot, $x);
        if (!isset($srcT[$s])) $srcT[$s] = $blank; $add($srcT[$s], $x);
        if ((int)$m['camp_id']) { $cid = (int)$m['camp_id']; if (!isset($camps[$cid])) $camps[$cid] = $blank + ['first' => (string)$m['ts']]; $add($camps[$cid], $x); }
    }
    $fin = function (array $a) { $a['cost'] = round($a['cost'], 2); foreach ($a['cost_src'] as $k => $v) $a['cost_src'][$k] = round($v, 2); $a['revenue'] = round($a['revenue']);
        $a['roas'] = $a['cost'] > 0 ? round($a['revenue'] / $a['cost'], 1) : null; $a['cpo'] = $a['orders'] > 0 ? round($a['cost'] / $a['orders'], 2) : null;
        $a['reply_pct'] = $a['delivered'] > 0 ? round(100 * $a['replied'] / $a['delivered'], 1) : null; $a['read_pct'] = $a['delivered'] > 0 ? round(100 * $a['read'] / $a['delivered'], 1) : null; return $a; };
    // every day / month of the range is shown, also the quiet ones
    $list = []; $cur = strtotime($from . ' 00:00:00'); $end = strtotime($to . ' 00:00:00'); $seen = [];
    while ($cur <= $end) { $k = $by === 'month' ? date('Y-m', $cur) : date('Y-m-d', $cur); if (!isset($seen[$k])) { $seen[$k] = 1; $list[] = ['key' => $k] + $fin($rows[$k] ?? $blank); } $cur = strtotime('+1 day', $cur); }
    // best / least effective: among the rows that really spent (at least ₹20 or a tenth of the average spend)
    $spent = array_values(array_filter($list, fn($r) => $r['cost'] > 0)); $avg = $spent ? array_sum(array_column($spent, 'cost')) / count($spent) : 0;
    $cand = array_values(array_filter($spent, fn($r) => $r['cost'] >= max(20, $avg * 0.1))); $best = $worst = null;
    if ($cand) {
        usort($cand, fn($a, $b) => [($b['revenue'] / $b['cost']), $b['orders'], $a['cost']] <=> [($a['revenue'] / $a['cost']), $a['orders'], $b['cost']]); $best = $cand[0];
        $w = $cand; usort($w, fn($a, $b) => [($a['revenue'] / $a['cost']), -$a['cost']] <=> [($b['revenue'] / $b['cost']), -$b['cost']]); $worst = count($cand) > 1 ? $w[0] : null;
    }
    $cl = [];
    if ($camps) {
        $ids = array_keys($camps); $nm = [];
        try { $q = $pdo->prepare("SELECT id, name, status FROM wa_campaigns WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")"); $q->execute($ids); foreach ($q->fetchAll() as $r) $nm[(int)$r['id']] = $r; } catch (PDOException $e) { }
        foreach ($camps as $id => $c) $cl[] = ['id' => $id, 'name' => (string)($nm[$id]['name'] ?? ('Campaign #' . $id)), 'status' => (string)($nm[$id]['status'] ?? ''), 'first' => $c['first']] + $fin($c);
        usort($cl, fn($a, $b) => strcmp($b['first'], $a['first']));
    }
    $sl = []; foreach (['campaign' => 'Campaigns', 'followup' => 'Follow-ups', 'order' => 'Order updates', 'flow' => 'Flows', 'bulk' => 'Bulk send from Chats', 'other' => 'Other templates'] as $k => $t) if (isset($srcT[$k])) $sl[] = ['key' => $k, 'label' => $t] + $fin($srcT[$k]);
    return ['ok' => true, 'from' => $from, 'to' => $to, 'by' => $by, 'src' => $src, 'rates' => $R, 'rows' => $list, 'total' => $fin($tot), 'best' => $best, 'worst' => $worst, 'campaigns' => $cl, 'sources' => $sl,
        'exact_share' => $msgs ? round(100 * $exact / count($msgs)) : 0];
}

}   // function_exists guard

if (!function_exists('wab_live_spend')) {
/** Meta's own cost of the window [$a, $b) (India time), every WhatsApp account, in half-hour steps: marketing / utility / service volume and ₹. null = Meta gave nothing. */
function wab_meta_window(PDO $pdo, string $a, string $b): ?array
{
    $tok = defined('WA_TOKEN') ? trim((string)WA_TOKEN) : ''; if ($tok === '' || stripos($tok, 'paste-') === 0) return null;
    $gv = defined('WA_GRAPH') && trim((string)WA_GRAPH) !== '' ? trim((string)WA_GRAPH) : 'v21.0';
    $w = []; if (function_exists('wa_wabas')) { try { $w = array_flip((array)wa_wabas($pdo)); } catch (Throwable $e) { $w = []; } }
    if (!$w) { if (defined('WA_WABA_ID') && trim((string)WA_WABA_ID) !== '') $w[trim((string)WA_WABA_ID)] = 1; try { foreach ($pdo->query("SELECT DISTINCT waba_id FROM wa_numbers WHERE waba_id <> ''")->fetchAll() as $r) $w[trim((string)$r['waba_id'])] = 1; } catch (Throwable $e) { } }
    if (!$w) return null;
    $s0 = strtotime($a); $s0 -= $s0 % 1800; $e0 = min(time(), strtotime($b)) + 1800; $o = ['m_v' => 0, 'm_c' => 0.0, 'u_v' => 0, 'u_c' => 0.0, 's_v' => 0, 's_c' => 0.0, 'all_c' => 0.0]; $got = false; $dl = microtime(true) + 25;
    foreach (array_keys($w) as $id) {
        if (microtime(true) > $dl) break;
        $f = 'pricing_analytics.start(' . $s0 . ').end(' . $e0 . ').granularity(HALF_HOUR).dimensions(["PRICING_CATEGORY"])';
        $ctx = stream_context_create(['http' => ['method' => 'GET', 'header' => 'Authorization: Bearer ' . $tok, 'timeout' => 8, 'ignore_errors' => true]]);
        $j = json_decode((string)@file_get_contents('https://graph.facebook.com/' . $gv . '/' . rawurlencode((string)$id) . '?fields=' . rawurlencode($f), false, $ctx), true);
        if (!is_array($j) || isset($j['error'])) continue;
        foreach ((array)($j['pricing_analytics']['data'] ?? []) as $blk) foreach ((array)($blk['data_points'] ?? []) as $p) {
            $t = (int)($p['start'] ?? 0); if ($t < $s0 || $t >= strtotime($b)) continue;
            $k = strtolower((string)($p['pricing_category'] ?? '')); $k = strpos($k, 'marketing') === 0 ? 'm' : (in_array($k, ['utility', 'authentication', 'authentication_international'], true) ? 'u' : 's');
            $o[$k . '_v'] += (int)($p['volume'] ?? 0); $o[$k . '_c'] += (float)($p['cost'] ?? 0); $o['all_c'] += (float)($p['cost'] ?? 0); $got = true;
        }
    }
    if (!$got) return null;
    foreach (['m_c', 'u_c', 's_c', 'all_c'] as $k) $o[$k] = round($o[$k], 2);
    return $o;
}
/**
 * 💸 Live page (owner, 1–2 Dec 2026): what WhatsApp cost in a sales-day window [$a, $b), EVERY module apart:
 *   A = campaigns · Chats = templates salespeople send (mostly Chats → Select chats bulk) · B = re-send utility · C · After-Order · 60-Day Follow-up · Cold funnel · Follow-ups · Recover (other) · Order updates · Other.
 *   paid = delivered / read and not marked free (Meta bills a template when it is DELIVERED) · wait = not delivered yet (paid only if delivered later) · fail = failed (not paid).
 *   The module of a message = the module log that holds its message id (B, C, After-Order, Lineup, Cold), else its sender (campaign → A, emp → Chats, …).
 *   Category = Meta's own (from the status webhook) when it is there, else the template's category; ₹ at Meta's own price of the window when Meta gives one, else the HRMS rates.
 *   meta = Meta's own bill of ALL messages of every account in the same window (exact, lags up to an hour). The page adds 18% GST.
 */
function wab_live_spend(PDO $pdo, string $a, string $b): array
{
    @set_time_limit(120); $R = wab_rates($pdo); $hasCols = wab_cols($pdo); $meta = null;
    try { $meta = wab_meta_window($pdo, $a, $b); } catch (Throwable $e) { error_log('wab_meta_window: ' . $e->getMessage()); }
    $rm = $meta && $meta['m_v'] > 0 ? $meta['m_c'] / $meta['m_v'] : (float)$R['marketing']; $ru = $meta && $meta['u_v'] > 0 ? $meta['u_c'] / $meta['u_v'] : (float)$R['utility'];
    $cat = []; try { foreach ($pdo->query("SELECT id, category FROM wa_templates")->fetchAll(PDO::FETCH_NUM) as $r) $cat[(int)$r[0]] = in_array(strtolower((string)$r[1]), ['utility', 'authentication'], true) ? 'u' : 'm'; } catch (Throwable $e) { }
    $from = date('Y-m-d H:i:s', strtotime($a) - 1800); $K = [];      // message id → module letter + category letter (only what the sender alone cannot tell)
    $newest = function (string $tb, int $back) use ($pdo) { try { return max(0, (int)$pdo->query("SELECT MAX(id) FROM $tb")->fetchColumn() - $back); } catch (Throwable $e) { return 0; } };
    $logs = [['C', "SELECT wamid, tpl_id FROM wa_ru_log WHERE id > ? AND at >= ? AND at < ? AND kind = 'cnev' AND wamid <> ''", 'wa_ru_log', 120000],
             ['B', "SELECT wamid, tpl_id FROM wa_ru_log WHERE id > ? AND at >= ? AND at < ? AND kind <> 'cnev' AND wamid <> ''", 'wa_ru_log', 120000],
             // After-Order and Lineup rows are written days BEFORE they are sent (a plan), so they are not looked up by their newest ids: After-Order by its send time,
             // the big Lineup plan through its (status, due_at) index — a row is sent at or after its due time, so due in the 3 days before is enough
             ['F', "SELECT wamid, tpl_id FROM wa_aft_plan WHERE 0 < ? AND sent_at >= ? AND sent_at < ? AND wamid <> ''", '', 0],
             ['L', "SELECT wamid, tpl_id FROM wa_line_plan WHERE 0 < ? AND status = 'sent' AND due_at >= DATE_SUB(?, INTERVAL 3 DAY) AND due_at < ? AND wamid <> ''", '', 0],
             ['K', "SELECT wamid, tpl_id FROM wa_cold_log WHERE id > ? AND at >= ? AND at < ? AND wamid <> ''", 'wa_cold_log', 400000],
             ['a', "SELECT wamid, 0 FROM wa_arsc WHERE 0 < ? AND at >= ? AND at < ? AND ok = 1 AND wamid <> ''", '', 0],      // Module A's rescue utility
             ['A', "SELECT wamid, 0 FROM wa_camp_items WHERE 0 < ? AND variant = 'U' AND sent_at >= ? AND sent_at < ? AND wamid <> ''", '', 0],      // (its variant index)      // Module A's utility twins
             ['H', "SELECT wamid, tpl_id FROM wa_bulk_log WHERE 0 < ? AND at >= ? AND at < ? AND wamid <> ''", '', 0]];      // Chats → Select chats (only the utility ones need remembering)
    // 🔄 7-Day Round (owner 3 Dec 2026): the campaigns that module made are shown on a line of their own, not inside Module A (their messages, their utility twins and the utility re-send of the failed ones)
    try { $r7s = date('Y-m-d H:i:s', strtotime($a) - 4 * 86400); if (function_exists('wr7_camp_ids')) $r7 = wr7_camp_ids($pdo, $r7s); else { $q7 = $pdo->prepare("SELECT id FROM wa_campaigns WHERE created_at >= ? AND name LIKE ?"); $q7->execute([$r7s, '🔄 %']); $r7 = array_map('intval', $q7->fetchAll(PDO::FETCH_COLUMN)); }   // the 7-Day page's campaigns (wa_round.php is not loaded on every request)
        if ($r7) { $in7 = implode(',', array_map('intval', $r7));
            $q = $pdo->prepare("SELECT wamid, variant FROM wa_camp_items WHERE camp_id IN ($in7) AND sent_at >= ? AND sent_at < ? AND wamid <> ''"); $q->execute([$from, $b]); while ($r = $q->fetch(PDO::FETCH_NUM)) $K[(string)$r[0]] = 'D' . ((string)$r[1] === 'U' ? 'u' : 'm');
            $q = $pdo->prepare("SELECT x.wamid FROM wa_arsc x JOIN wa_camp_items i ON i.id = x.item_id WHERE i.camp_id IN ($in7) AND x.at >= ? AND x.at < ? AND x.ok = 1 AND x.wamid <> ''"); $q->execute([$from, $b]); while ($r = $q->fetch(PDO::FETCH_NUM)) $K[(string)$r[0]] = 'Du'; } }
    catch (Throwable $e) { error_log('wab_live_spend D: ' . $e->getMessage()); }
    $recent = strtotime($a) > time() - 3 * 86400;
    foreach ($logs as $L) {
        try { $q = $pdo->prepare($L[1]); $q->execute([$L[2] !== '' && $recent ? $newest($L[2], $L[3]) : 1, $from, $b]);
            while ($r = $q->fetch(PDO::FETCH_NUM)) { $w = (string)$r[0]; if (isset($K[$w])) continue; $c = in_array($L[0], ['a', 'A'], true) ? 'u' : ($cat[(int)$r[1]] ?? '');
                if ($L[0] === 'H') { if ($c === 'u') $K[$w] = 'Hu'; continue; } if ($L[0] === 'A' || $L[0] === 'a') { $K[$w] = 'Au'; continue; } $K[$w] = $L[0] . $c; } }
        catch (Throwable $e) { error_log('wab_live_spend ' . $L[0] . ': ' . $e->getMessage()); }
    }
    $byWho = ['campaign' => 'A', 'emp' => 'H', 'bulk' => 'H', 'recover' => 'R', 'followup' => 'U', 'order' => 'O', 'flow' => 'W'];
    $mods = []; foreach (['A', 'B', 'C', 'D', 'H', 'F', 'L', 'K', 'U', 'R', 'O', 'W', 'X'] as $k) $mods[$k] = ['m' => 0, 'u' => 0, 'wait' => 0, 'fail' => 0];
    $sel = $hasCols ? 'bill_cat, billable' : "'' AS bill_cat, NULL AS billable";
    // one pass over the day's templates, read row by row (about 150,000 a day: never all held in memory)
    $buf = null; try { $buf = $pdo->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY); $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false); } catch (Throwable $e) { $buf = null; }
    try { $q = $pdo->prepare("SELECT wamid, who, status, $sel FROM wa_messages WHERE dir = 'out' AND mtype = 'template' AND ts >= ? AND ts < ?"); $q->execute([$a, $b]);
        while ($r = $q->fetch(PDO::FETCH_NUM)) {
            $k = $K[(string)$r[0]] ?? ''; $md = $k !== '' && $k[0] !== 'H' ? ($k[0] === 'a' ? 'A' : $k[0]) : ($byWho[(string)$r[1]] ?? 'X'); if ($k !== '' && $k[0] === 'H') $md = 'H';
            $st = (string)$r[2]; if ($st === 'failed') { $mods[$md]['fail']++; continue; }
            if ($r[4] !== null && (int)$r[4] === 0) continue;      // Meta marked it free
            $c = strtolower(trim((string)$r[3])); $u = $c !== '' ? in_array($c, ['utility', 'authentication'], true) : (strlen($k) > 1 ? $k[1] === 'u' : $md === 'O');
            if (in_array($st, ['delivered', 'read'], true)) $mods[$md][$u ? 'u' : 'm']++; else $mods[$md]['wait']++;
        }
        $q->closeCursor();
    } catch (Throwable $e) { error_log('wab_live_spend pass: ' . $e->getMessage()); }
    if ($buf !== null) { try { $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $buf); } catch (Throwable $e) { } }
    $names = ['A' => 'A · Campaign', 'D' => '🔄 7-Day Lineup', 'H' => 'Chats (salesperson bulk)', 'B' => 'B · Re-send', 'C' => 'C', 'F' => 'After-Order', 'L' => '60-Day Follow-up', 'K' => 'Cold funnel', 'U' => 'Follow-ups', 'R' => 'Recover (other)', 'O' => 'Order updates', 'W' => 'Flows', 'X' => 'Other'];
    $out = []; $all = ['m' => 0, 'u' => 0, 'wait' => 0, 'fail' => 0, 'rs' => 0.0];
    foreach ($mods as $k => $x) { $x['rs'] = round($x['m'] * $rm + $x['u'] * $ru, 2); foreach ($all as $kk => $v) $all[$kk] += $x[$kk]; if ($x['m'] + $x['u'] + $x['wait'] + $x['fail'] === 0 && !in_array($k, ['A', 'B', 'C', 'D', 'F', 'L', 'K', 'H'], true)) continue; $out[] = ['k' => $k, 'name' => $names[$k]] + $x; }
    $all['rs'] = round($all['rs'], 2);
    return ['from' => $a, 'to' => $b, 'camp' => $mods['A'] + ['rs' => round($mods['A']['m'] * $rm + $mods['A']['u'] * $ru, 2)], 'mods' => $out, 'all' => $all,
        'rate' => ['m' => round($rm, 4), 'u' => round($ru, 4), 'meta' => $meta !== null], 'meta' => $meta, 'gst' => 18, 'at' => date('H:i')];
}
}

/** 💸 Live page extras (owner 2 Dec 2026): the offers of the sales day and the estimated rupees still to be spent until 10 AM tomorrow. Returns ['offers' => [...], 'est' => [...]|null]. */
if (!function_exists('wab_live_extra')) {
function wab_live_extra(PDO $pdo, string $day, string $today, string $sa, string $sb, array $r): array
{
    /* owner 2 Dec 2026: the offers of this sales day next to the money - how many went within 10 minutes of the customer's reply, how many later (still inside his 24 hours), the free 21st-hour offer of the Lineup, and the light reminders */
    $off = function () use ($pdo, $sa, $sb) {
        $o = ['all' => 0, 'min10' => 0, 'later' => 0, 'free21' => 0, 'follow' => 0];
        try { $q = $pdo->prepare("SELECT COUNT(*), COALESCE(SUM(TIMESTAMPDIFF(MINUTE, reply_at, at) <= 10), 0) FROM wa_offer WHERE mode = 'live' AND ok = 1 AND at >= ? AND at < ?"); $q->execute([$sa, $sb]); $x = $q->fetch(PDO::FETCH_NUM); $o['all'] = (int)$x[0]; $o['min10'] = (int)$x[1]; $o['later'] = $o['all'] - $o['min10']; } catch (Throwable $e) { }
        try { $q = $pdo->prepare("SELECT COUNT(*) FROM wa_offer WHERE mode = 'live' AND ok = 2 AND kind = 'follow' AND at >= ? AND at < ?"); $q->execute([$sa, $sb]); $o['follow'] = (int)$q->fetchColumn(); } catch (Throwable $e) { }
        try { $q = $pdo->prepare("SELECT COUNT(*) FROM wa_line_plan WHERE status = 'sent' AND due_at >= DATE_SUB(?, INTERVAL 3 DAY) AND due_at < ? AND why LIKE 'free text%' AND sent_at >= ? AND sent_at < ?"); $q->execute([$sa, $sb, $sa, $sb]); $o['free21'] = (int)$q->fetchColumn();   /* the (status, due_at) index: a row is sent at or after its due time (the same trick as the cost counter) - the old query read the whole plan table */ } catch (Throwable $e) { }
        return $o;
    };
    $offers = function_exists('hrms_memo') ? hrms_memo('wab_offers_' . $day, 120, $off) : $off();
    /* owner 2 Dec 2026: "put the estimated cost there: what will still be spent until 10 AM tomorrow" - a plain count: for each module, today's rupees so far x (active hours still to come / active hours already gone), Cold only inside its 09:00-23:00 window, the others except the 03:00-09:00 quiet hours; Module A only what is queued in its RUNNING campaigns (a campaign nobody starts costs nothing). Only for the running day. */
    $est = null;
    if ($day === $today) { try {
        $t0 = strtotime($sa); $t1 = strtotime($sb); $now = time();
        $act = function (int $from, int $to, bool $cold) { $h = 0.0; for ($t = $from; $t < $to; $t += 300) { $hr = (int)date('G', $t); $ok = $cold ? ($hr >= 9 && $hr < 23) : !($hr >= 3 && $hr < 9); if ($ok) $h += 300 / 3600; } return $h; };
        $items = []; $tot = 0.0;
        foreach ((array)($r['mods'] ?? []) as $x) { $k = (string)($x['k'] ?? ''); if (!in_array($k, ['K', 'L', 'F', 'B', 'C'], true)) continue; $cold = $k === 'K';
            $so = $act($t0, $now, $cold); $re = $act($now, $t1, $cold); $rs = (float)($x['rs'] ?? 0); $v = $so > 0.25 ? $rs * $re / $so : 0.0; $tot += $v; $items[] = ['k' => $k, 'name' => (string)$x['name'], 'rs' => round($v, 0)]; }
        $q = 0; try { $ids = array_map('intval', $pdo->query("SELECT id FROM wa_campaigns WHERE status = 'running'")->fetchAll(PDO::FETCH_COLUMN)); if ($ids) { $qq = $pdo->query("SELECT COUNT(*) FROM wa_camp_items WHERE camp_id IN (" . implode(',', $ids) . ") AND status IN ('queued', 'retry')"); $q = (int)$qq->fetchColumn(); } } catch (Throwable $e) { }
        $am = null; foreach ((array)($r['mods'] ?? []) as $x) if (($x['k'] ?? '') === 'A') $am = $x;
        $avg = $am && ($am['m'] + $am['u'] + $am['wait'] + $am['fail']) > 100 ? (float)$am['rs'] / ($am['m'] + $am['u'] + $am['wait'] + $am['fail']) : 0.4; $va = $q * $avg; $tot += $va; $items[] = ['k' => 'A', 'name' => 'A · Campaign (' . $q . ' queued)', 'rs' => round($va, 0)];
        $est = ['rs' => round($tot, 0), 'items' => $items, 'until' => date('H:i', $t1)];
    } catch (Throwable $e) { $est = null; } }
    return ['offers' => $offers, 'est' => $est];
}
}

/** 💸 Keeps the Live page's cost count warm (owner 2 Dec 2026): called by the template/offer round every ~75 s; when the 5-minute copy has run out it is counted here, in the background, so the page never has to wait for it. */
if (!function_exists('wab_warm')) {
function wab_warm(PDO $pdo): void
{
    try { if ((string)setting_get($pdo, 'wab_warm', '1') === '0' || !function_exists('hrms_memo') || !function_exists('wab_live_spend')) return;
        $today = function_exists('biz_today') ? biz_today($pdo) : date('Y-m-d');
        if (!function_exists('dw_day_window') && is_file(__DIR__ . '/down_watch.php')) { $GLOBALS['dw_funcs_only'] = true; require_once __DIR__ . '/down_watch.php'; unset($GLOBALS['dw_funcs_only']); }
        [$sa, $sb] = function_exists('dw_day_window') ? dw_day_window($pdo, $today) : [$today . ' 10:00:00', date('Y-m-d', strtotime($today . ' +1 day')) . ' 10:00:00'];
        $r = hrms_memo('wab_live4_' . $today, 600, function () use ($pdo, $sa, $sb) { return wab_live_spend($pdo, $sa, $sb); });
        if (is_array($r) && function_exists('wab_live_extra')) hrms_memo('wab_extra_' . $today, 120, function () use ($pdo, $today, $sa, $sb, $r) { return wab_live_extra($pdo, $today, $today, $sa, $sb, (array)$r); });
    } catch (Throwable $e) { error_log('wab_warm: ' . $e->getMessage()); }
}
}

$__wab = (string)($action ?? ($_GET['action'] ?? ''));
if ($__wab === 'wa.bill') {
    $auth = require_auth();
    if (!function_exists('wa_tables') || !wa_tables($pdo)) json_response(['error' => 'WhatsApp storage is not available.'], 500);
    if (function_exists('wa_guard_admin')) wa_guard_admin($pdo, $auth);
    if (function_exists('wa_more_tables')) { try { wa_more_tables($pdo); } catch (Throwable $e) { } }
    @set_time_limit(120);
    $d = fn($v, $def) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v) && strtotime((string)$v) ? (string)$v : $def;
    $to = $d($_GET['to'] ?? '', date('Y-m-d')); $from = $d($_GET['from'] ?? '', date('Y-m-01', strtotime($to)));
    if ($from > $to) [$from, $to] = [$to, $from];
    if (strtotime($to) - strtotime($from) > 731 * 86400) $from = date('Y-m-d', strtotime($to) - 731 * 86400);   // two years at most
    $src = in_array($_GET['src'] ?? 'all', ['all', 'campaign', 'followup', 'order', 'flow', 'bulk', 'other'], true) ? (string)$_GET['src'] : 'all';
    $r = wab_report($pdo, $from, $to, (string)($_GET['by'] ?? 'day'), $src);
    if (!empty($_GET['meta'])) { $m = wab_meta($pdo, $from, $to); $r['meta'] = ['error' => $m['error'], 'total' => round(array_sum($m['days']), 2), 'days' => $m['days']]; }
    json_response($r);
}
// 💸 Live page (owner, 2 Dec 2026): the spend of a sales day, every module apart — asked by the page on its own (it takes up to half a minute to count), kept 5 minutes for everybody
if ($__wab === 'wa.live_spend') {
    ignore_user_abort(true); @set_time_limit(120);   /* owner 2 Dec 2026: the cost vanished again from the Campaign tile - the count takes 11-13 s (more under load) and the page gave up before it ended, so the answer was never kept and every try started again. The count now finishes and is kept for 5 minutes even if the page has gone; the next ask is instant. */
    $auth = require_auth();
    $ok = function_exists('ct_admin_ok') ? ct_admin_ok($pdo, $auth) : in_array(($auth['role'] ?? ''), ['Admin', 'HR'], true);
    if (!$ok) json_response(['error' => 'Not allowed.'], 403);
    $today = function_exists('biz_today') ? biz_today($pdo) : date('Y-m-d'); $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['date'] ?? '')) ? (string)$_GET['date'] : $today; if ($day > $today) $day = $today;
    if (!function_exists('dw_day_window') && is_file(__DIR__ . '/down_watch.php')) { $GLOBALS['dw_funcs_only'] = true; require_once __DIR__ . '/down_watch.php'; unset($GLOBALS['dw_funcs_only']); }
    [$sa, $sb] = function_exists('dw_day_window') ? dw_day_window($pdo, $day) : [$day . ' 10:00:00', date('Y-m-d', strtotime($day . ' +1 day')) . ' 10:00:00'];
    $r = function_exists('hrms_memo') ? hrms_memo('wab_live4_' . $day, $day === $today ? 600 : 3600, function () use ($pdo, $sa, $sb) { return wab_live_spend($pdo, $sa, $sb); }) : wab_live_spend($pdo, $sa, $sb);
    $__x = ['offers' => null, 'est' => null];
    try { $__rr = (array)$r; $__t0 = microtime(true); $__fx = function () use ($pdo, $day, $today, $sa, $sb, $__rr) { return wab_live_extra($pdo, $day, $today, $sa, $sb, $__rr); };
        $__x = function_exists('hrms_memo') ? hrms_memo('wab_extra_' . $day, 120, $__fx) : $__fx(); if (!is_array($__x)) $__x = ['offers' => null, 'est' => null]; } catch (Throwable $e) { error_log('wab_live_extra: ' . $e->getMessage()); }   // owner 2 Dec 2026: the extras (offers, estimate) can never hold the cost back
    $offers = $__x['offers'] ?? null; $est = $__x['est'] ?? null;
    /* owner 4 Dec 2026: "colour the box when A, B, C are switched off - everything is shut down, nothing runs now": what runs RIGHT NOW (read live, not kept), per module key; true = running */
    $sw = null; try { $lk = function_exists('wa_owner_locked') && wa_owner_locked($pdo); $sg = function ($k, $d) use ($pdo) { $v = (string)setting_get($pdo, $k, $d); return $v === '' ? $d : $v; };
        $lc = json_decode($sg('wl_cfg', ''), true); $cnt = function ($sql) use ($pdo) { try { return (int)$pdo->query($sql)->fetchColumn(); } catch (Throwable $e) { return 0; } };
        $sw = ['A' => $cnt("SELECT COUNT(*) FROM wa_campaigns WHERE status IN ('running', 'scheduled', 'sending') AND name NOT LIKE '🔄%'") > 0, 'B' => !$lk && $sg('wa_ru_on', '1') !== '0', 'C' => !$lk && $sg('wa_rc_on', '1') !== '0',
            'F' => !$lk && $sg('wa_aft_on', '1') !== '0', 'L' => !$lk && (string)((is_array($lc) ? $lc['mode'] ?? 'auto' : 'auto')) !== 'off', 'K' => !$lk && $sg('wcd_mode', 'live') !== 'off',
            'D' => $cnt("SELECT COUNT(*) FROM wa_campaigns WHERE status IN ('running', 'scheduled', 'sending') AND name LIKE '🔄%'") > 0, 'lock' => $lk]; } catch (Throwable $e) { $sw = null; }
    json_response(['ok' => true, 'day' => $day, 'offers' => $offers, 'est' => $est, 'sw' => $sw] + (array)$r);
}
