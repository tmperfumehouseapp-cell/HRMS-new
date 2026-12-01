<?php
/**
 * 💍 TM4U 15% RULE (owner 1 Dec 2026): Krishna Asti gets 15% of the day's TOTAL PROFIT of TM4U — only on a day the TM4U COLLECTION is MORE than ₹2,500
 * (₹2,501 and up). ₹2,500 or less → ₹0 that day. Each day stands alone.
 * The numbers are the ones written every day in Follow-up → TM4U: "Today's numbers" (Collection today) and "Uploadings" (Total profit).
 * The month goes into Total Budgeting as this person's commission, by itself.
 */
function t4s_cfg(PDO $pdo): array
{
    $min = (float)setting_get($pdo, 'tm4u_share_min', '2500'); $pct = (float)setting_get($pdo, 'tm4u_share_pct', '15');
    $emp = (int)setting_get($pdo, 'tm4u_share_emp', '0');
    if ($emp <= 0) {      // Krishna Asti, found by name once
        try { $q = $pdo->query("SELECT employee_id FROM employees WHERE status != 'ex' AND LOWER(full_name) LIKE '%krishna%' AND LOWER(full_name) LIKE '%asti%' ORDER BY employee_id LIMIT 2"); $ids = $q->fetchAll(PDO::FETCH_COLUMN);
            if (count($ids) === 1) { $emp = (int)$ids[0]; setting_set($pdo, 'tm4u_share_emp', (string)$emp); } } catch (Throwable $e) { }
    }
    return ['min' => $min, 'pct' => $pct, 'emp' => $emp];
}
/** The key of a follow-up topic's field whose name matches. */
function t4s_key(array $topic, string $rx): string
{
    $j = json_decode((string)($topic['fields'] ?? ''), true); if (!is_array($j)) return '';
    foreach ($j as $f) if (is_array($f) && isset($f['k']) && preg_match($rx, (string)($f['label'] ?? ''))) return (string)$f['k'];
    return '';
}
function t4s_num($v): ?float { if ($v === null || $v === '') return null; $s = preg_replace('/[^0-9.\-]/', '', (string)$v); return $s === '' || !is_numeric($s) ? null : (float)$s; }
/** [day => ['collection' => ?, 'profit' => ?, 'pay' => ₹, 'ok' => bool]] between two days. */
function t4s_days(PDO $pdo, string $from, string $to): array
{
    $c = t4s_cfg($pdo); $out = [];
    try {
        $tn = $pdo->query("SELECT id, `fields` FROM fu_topics WHERE title LIKE 'Today_s numbers: queries%' AND active = 1 ORDER BY id LIMIT 1")->fetch();
        $tu = $pdo->query("SELECT id, `fields` FROM fu_topics WHERE title LIKE 'Uploadings:%' AND active = 1 ORDER BY id LIMIT 1")->fetch();
        if (!$tn || !$tu) return [];
        $kc = t4s_key($tn, '/collection/i'); $kp = t4s_key($tu, '/total\s*profit|profit/i'); if ($kc === '' || $kp === '') return [];
        $q = $pdo->prepare("SELECT day, fvals FROM fu_updates WHERE topic_id = ? AND day BETWEEN ? AND ?");
        $q->execute([(int)$tn['id'], $from, $to]); foreach ($q->fetchAll() as $r) { $f = json_decode((string)$r['fvals'], true); $out[(string)$r['day']]['collection'] = t4s_num(is_array($f) ? ($f[$kc] ?? null) : null); }
        $q->execute([(int)$tu['id'], $from, $to]); foreach ($q->fetchAll() as $r) { $f = json_decode((string)$r['fvals'], true); $out[(string)$r['day']]['profit'] = t4s_num(is_array($f) ? ($f[$kp] ?? null) : null); }
    } catch (Throwable $e) { error_log('t4s_days: ' . $e->getMessage()); return []; }
    foreach ($out as $d => &$x) {
        $col = $x['collection'] ?? null; $pr = $x['profit'] ?? null; $ok = $col !== null && $col > $c['min'];
        $x = ['collection' => $col, 'profit' => $pr, 'ok' => $ok, 'pay' => ($ok && $pr !== null && $pr > 0) ? round($pr * $c['pct'] / 100, 2) : 0.0];
    } unset($x);
    ksort($out); return $out;
}
