// 🚦 Down watch (Sales → Live → Blocks under the tiles, and Sales → Live → Queries under the Query → order board): one small chip per salesperson.
// Big number = TODAY's conversion (all orders ÷ all queries, %). Small number = his OWN last 5 working days. At or above his own line = green, below = red, far below = dark red.
// Stripes on a chip = today is below the TEAM line (the team's last 5 days), whatever the colour — green with stripes = better than before but still behind the team.
// Third line = how many more orders (and about how much collection, at his own ₹ per order) turn him green with the queries he has now.
// A small number in the corner of a chip = today's rank by ratio among everybody with at least 10 queries (1 = best; ties share a number): more queries go to the low numbers.
// All chips in ONE line in today's rank order (owner, 1 Dec 2026): 1 first, then 2, 3 … ; people without a rank yet after them. 👀 on a chip = on the watch list (lowest 20 of the last 30 days). 10 chips in a line on a computer, 5 on a phone.
// Today's numbers come from the page (ct.tower, every 2 minutes); his own line comes from dw.board (empmanagment/down_watch.php). Read-only.
// 🎫 Fourth line (owner, 1 Dec 2026) = today's ticket (₹ per order): green above today's team ticket, yellow about the same (±5%), red below.
// 🏅 My Sales (owner, 1 Dec 2026): on the salesperson's home (#dwMine) the same board comes from dw.team — his place today, his colour, what he still needs, and the whole team under one tap.
(function () {
  'use strict';
  const BUF = 25, TKB = 2700;
  function cutOf(o) { if (!NOW.team || (o.why && o.why !== 'new') || o.q < MINQ) return 0; const b = o.q * NOW.team / 100 - o.n; if (b <= 0) return 0; const c = b - Math.floor(b) >= 0.4 - 1e-9 ? Math.floor(b) + 1 : Math.floor(b); return c <= 1 ? 0 : Math.min(100, (c - 1) * 10); }   // the team-average cut this person would get now      // 🎯 goal = team ratio + 25% (shown only) · 🎫 ticket bonus from ₹2,700 (owner, 3 Dec 2026)
  const BOXES = '#dwBox, [data-dwbox]', MINQ = 10;      // the strip is drawn in every box of the page (Queries, and Blocks under the tiles) · under 10 queries today a percentage says nothing yet
  const boxes = () => Array.from(document.querySelectorAll(BOXES));
  const LV = [   // from the worst to the best: [key, lowest % of his own line, label]
    ['r2', 0, 'far below'], ['r1', 50, 'below'], ['y', 80, 'just below'], ['g1', 100, 'at his line'], ['g2', 125, 'well above'],
  ];
  let A = null, T = null, BUSY = false, OPEN = 0, HIDE = false, OFFS = false, NOW = { team: null, best: null, bestNames: [], names: {}, teamS: null, bestS: null, bestSNames: [], tk: null };
  let MINE = false, ME = 0, ALL = false, OPENSET = false;      // 🏅 My Sales mode: the salesperson's own phone (ME = his id, ALL = the whole team is open)
  try { ALL = localStorage.getItem('dw_all') !== '0'; } catch (e) { ALL = true; }      // owner 2 Dec 2026: on My Sales the whole team (with everyone's collection) is open by default, like the Live page      // NOW = today's team figure and today's best 3 people (their average and names), worked out at each draw
  try { HIDE = localStorage.getItem('dw_hide') === '1'; } catch (e) { }
  const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const inr = (n) => '₹' + Math.round(Number(n) || 0).toLocaleString('en-IN');
  const p1 = (v) => (v == null ? '–' : (Math.round(v * 10) / 10).toFixed(1));
  const kk = (n) => { n = Number(n) || 0; return n >= 100000 ? '₹' + (n / 100000).toFixed(1) + 'L' : n >= 1000 ? '₹' + (n / 1000).toFixed(n >= 10000 ? 0 : 1) + 'k' : '₹' + Math.round(n); };
  const nick = (name) => { const p = String(name || '').trim().split(/\s+/); return p.length > 1 ? p[0] + ' ' + p[p.length - 1].charAt(0) : (p[0] || ''); };
  // 🎫 ticket = ₹ per order. band: against today's team ticket (NOW.tk) — g = above by more than 5%, y = within 5%, r = below by more than 5%, n = no order yet
  const tkOf = (o) => (o && o.n > 0 ? (Number(o.e.sales) || 0) / o.n : null);
  const tkBand = (v) => (v == null || NOW.tk == null || !(NOW.tk > 0) ? 'n' : v >= NOW.tk * 1.05 ? 'g' : v >= NOW.tk * 0.95 ? 'y' : 'r');
  const tkS = (v) => (v == null ? '–' : v >= 1000 ? (v / 1000).toFixed(1) + 'k' : String(Math.round(v)));

  function css() {
    if (document.getElementById('dwCss')) return;
    const s = document.createElement('style'); s.id = 'dwCss';
    s.textContent = '.dw{margin-bottom:12px;padding:10px 12px}'
      + '.dw-h{display:flex;flex-wrap:wrap;gap:4px 10px;align-items:center}.dw-h h2{margin:0;font-size:15px}.dw-team{font-size:12px;font-weight:700}.dw-team b{font-weight:800}'
      + '.dw-sum{display:flex;flex-wrap:wrap;gap:4px;font-size:11px;font-weight:800;margin-left:auto;align-items:center}.dw-sum span{display:inline-flex;align-items:center;gap:3px;padding:2px 6px;border-radius:999px;background:rgba(127,127,127,.12)}'
      + '.dw-dot{width:9px;height:9px;border-radius:3px;flex:none}'
      + '.dw-g{font-size:11px;font-weight:800;margin:6px 0 3px}.dw-g small{font-weight:600;opacity:.7}'
      + '.dw-grid{display:grid;grid-template-columns:repeat(10,minmax(0,1fr));gap:3px}'
      + '.dw-w{flex:none;font-size:9px;line-height:1;margin-right:1px}'
      + '.dw-c{font:inherit;border:0;border-radius:6px;padding:3px 2px 4px;text-align:center;cursor:pointer;min-width:0;min-height:0;height:auto;width:auto;line-height:1.1;display:block;margin:0}.dw-rk{flex:none;min-width:14px;height:14px;padding:0 2px;box-sizing:border-box;border-radius:999px;background:#fff;color:#111;border:1px solid rgba(0,0,0,.35);font-style:normal;font-size:9px;font-weight:800;line-height:12px;text-align:center;font-variant-numeric:tabular-nums}.dw-rk1{background:#facc15;border-color:#a16207}.dw-rk2{background:#d4d4d8;border-color:#52525b}.dw-rk3{background:#f59e0b;border-color:#92400e}'
      + '.dw-c b{display:flex;justify-content:center;align-items:center;gap:2px;font-size:10.5px;font-weight:700;white-space:nowrap;overflow:hidden}.dw-c b s{text-decoration:none;min-width:0;overflow:hidden;text-overflow:ellipsis}'
      + '.dw-c span{display:block;white-space:nowrap;overflow:hidden;font-variant-numeric:tabular-nums}.dw-c u{display:block;text-decoration:none;font-size:9.5px;font-weight:700;white-space:nowrap;overflow:hidden;font-variant-numeric:tabular-nums;opacity:.95}.dw-c i{font-style:normal;font-size:14px;font-weight:800;display:inline}.dw-c small{font-size:10px;opacity:.85;margin-left:3px}'
      + '.dw-c.on{outline:3px solid #2563eb;outline-offset:1px}.dw-c:focus-visible{outline:3px solid #2563eb;outline-offset:1px}'
      + '.dw-r2{background:#7f1d1d;color:#fff}.dw-r1{background:#dc2626;color:#fff}.dw-y{background:#fbbf24;color:#3b2a00}.dw-g1{background:#4ade80;color:#052e16}.dw-g2{background:#15803d;color:#fff}'
      + '.dw-n{background:rgba(127,127,127,.18);color:inherit}'
      + '.dw-bt{background-image:repeating-linear-gradient(135deg,rgba(255,255,255,.2) 0 3px,transparent 3px 8px)}.dw-y.dw-bt,.dw-g1.dw-bt,.dw-n.dw-bt{background-image:repeating-linear-gradient(135deg,rgba(0,0,0,.16) 0 3px,transparent 3px 8px)}'      // stripes = below the team line
      + '.dw-d{margin-top:6px;padding:7px 10px;border-radius:8px;background:rgba(127,127,127,.1);font-size:12.5px;line-height:1.5}.dw-d b{font-weight:800}'
      + '.dw-tb{display:grid;grid-template-columns:auto auto auto auto;justify-content:start;gap:1px 12px;margin:4px 0 3px;font-variant-numeric:tabular-nums}.dw-tb>div{min-width:0;white-space:nowrap}.dw-th{font-weight:800;font-size:11px;opacity:.8}.dw-me{font-weight:800}.dw-nd{font-weight:700;opacity:.75;font-size:.92em}.dw-2{display:flex;flex-wrap:wrap;gap:4px 34px;align-items:flex-start}.dw-2>div{min-width:0;max-width:100%;overflow-x:auto}'
      + '.dw-abx{margin-top:8px;border:2px solid #3b82f6;background:rgba(59,130,246,.08);border-radius:10px;padding:6px 8px 8px}.dw-abx .dw-g{color:#1d4ed8;margin-top:0}.dw-ab{background:#2563eb;color:#fff}.dw-ab2{background:#1e3a8a;color:#fff}.dw-abw{display:block;font-size:9.5px;font-weight:800;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}'
      + '.dw-k{font-size:11px;opacity:.75;margin-top:5px;line-height:1.4}'
      + '.dw-t{font:inherit;font-size:11px;font-weight:700;border:1px solid rgba(127,127,127,.4);background:transparent;color:inherit;border-radius:999px;padding:2px 9px;cursor:pointer;min-height:0;height:auto;width:auto;line-height:1.4;margin:0}'
      + '.dw-c var{display:block;width:max-content;max-width:100%;margin:2px auto 0;padding:0 4px;border-radius:999px;font-style:normal;font-size:9.5px;font-weight:800;line-height:13px;white-space:nowrap;overflow:hidden;font-variant-numeric:tabular-nums;box-shadow:0 0 0 1px rgba(255,255,255,.85)}'
      + '.dw-tk-g{background:#16a34a;color:#fff}.dw-tk-y{background:#facc15;color:#3b2a00}.dw-tk-r{background:#dc2626;color:#fff}.dw-tk-n{background:rgba(127,127,127,.35);color:inherit}'      // 🎫 ticket: green above the team, yellow about the same, red below
      + '.dw-c.me{outline:3px solid #2563eb;outline-offset:1px}'
      + '.dw-my{display:flex;gap:12px;align-items:center;margin:8px 0 4px}.dw-my .dw-c{width:92px;flex:none;cursor:default}.dw-big{font-size:30px;font-weight:900;line-height:1}.dw-big small{font-size:14px;font-weight:700;opacity:.7}.dw-ln{font-size:13px;line-height:1.45}.dw-ln b{font-weight:800}'
      + '.dw-all{font:inherit;font-size:13px;font-weight:800;border:1px solid rgba(127,127,127,.45);background:transparent;color:inherit;border-radius:10px;padding:8px 12px;cursor:pointer;width:100%;margin:8px 0 2px;min-height:40px}'
      + '.dw4-w{overflow:auto}.dw4{border-collapse:collapse;width:100%;font-size:12.5px}.dw4 th,.dw4 td{padding:5px 7px;text-align:center;border-bottom:1px solid #eef0f4;white-space:nowrap}.dw4 th{font-size:11px;color:#475569;background:#f6f8fb}.dw4 .dw4-n{text-align:left;font-weight:700}.dw4 .dw4-d{border-left:2px solid #e2e8f0}.dw4-col{font-weight:800}.dw4-tk{color:#667781}.dw4 small{color:#667781;font-size:10.5px}'
      + '.dw4-r{display:inline-block;min-width:46px;border-radius:7px;padding:1px 6px;font-weight:800;color:#fff;font-size:12px}.dw4-g1{background:#15803d}.dw4-g2{background:#4ade80;color:#064e1d}.dw4-y{background:#fbbf24;color:#5b3a00}.dw4-o{background:#dc2626}.dw4-dk{background:#7f1d1d}.dw4-x{background:#d1d5db;color:#555}.dw4 .dw4-avg{background:#f0f9ff}.dw4 tr.dw4-team td{background:#14213d;color:#fff;font-weight:800;border:0}.dw4-k{font-size:11.5px;color:#667781;margin:4px 0 8px}'
      + '@media (max-width:900px){.dw-grid{grid-template-columns:repeat(5,minmax(0,1fr))}.dw-sum{margin-left:0}.dw-rk{min-width:13px;height:13px;font-size:8.5px;line-height:11px;padding:0 2px}.dw-tb{gap:1px 9px;font-size:12px}.dw-c i{font-size:12px}.dw-c small{font-size:9px;margin-left:2px}.dw-c b{font-size:10px}}';      // the phone rules come last so they win
    document.head.appendChild(s);
  }

  // 📅 owner 5 Dec 2026: under the board — every salesperson's collection, ratio and ticket for the last 4 days (today first, then the 3 closed days from the server) and the 4-day average; full rupees, no k / L
  const dLab = (d) => { const t = new Date(d + 'T00:00:00Z'); return ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'][t.getUTCDay()] + ' ' + t.getUTCDate() + ' ' + ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][t.getUTCMonth()]; };
  const rCls = (r, tr) => (r == null ? 'x' : !(tr > 0) ? 'g2' : r >= tr * 1.25 ? 'g1' : r >= tr ? 'g2' : r >= tr * 0.8 ? 'y' : r >= tr * 0.5 ? 'o' : 'dk');
  function last4(all) {
    const L = A && A.last; if (!L || !L.days || !L.days.length || !T) return '';
    const cols = [T.day].concat(L.days), R = L.rows || {}, N = cols.length, teamC = cols.map(() => [0, 0, 0]);
    const rows = []; all.forEach((o) => {
      if (o.why === 'off' && !(o.n > 0)) return; const id = o.e.id, per = cols.map((d) => { if (d === T.day) { const s = Number(o.e.sales) || 0; return (o.n > 0 || o.q > 0 || s > 0) ? [s, o.n, o.q] : null; } const x = (R[id] || {})[d]; return x ? [Number(x[0]) || 0, Number(x[1]) || 0, Number(x[2]) || 0] : null; });
      let S = 0, Nn = 0, Q = 0, dn = 0; per.forEach((x, i) => { if (!x) return; S += x[0]; Nn += x[1]; Q += x[2]; dn++; teamC[i][0] += x[0]; teamC[i][1] += x[1]; teamC[i][2] += x[2]; }); if (!dn) return;
      rows.push({ name: o.e.name, per: per, avgS: S / dn, avgR: Q > 0 ? Nn / Q * 100 : null, avgT: Nn > 0 ? S / Nn : null });
    });
    if (!rows.length) return ''; rows.sort((a, b) => b.avgS - a.avgS);
    const tR = teamC.map((x) => (x[2] > 0 ? x[1] / x[2] * 100 : null)), tAll = teamC.reduce((a, x) => [a[0] + x[0], a[1] + x[1], a[2] + x[2]], [0, 0, 0]), tDays = teamC.filter((x) => x[0] > 0 || x[1] > 0 || x[2] > 0).length || 1, tAR = tAll[2] > 0 ? tAll[1] / tAll[2] * 100 : null;
    const chip = (r, tr) => '<span class="dw4-r dw4-' + rCls(r, tr) + '">' + (r == null ? '–' : p1(r) + '%') + '</span>';
    const cell = (x, tr) => x ? '<td class="dw4-d dw4-col">' + inr(x[0]) + '</td><td>' + chip(x[2] > 0 ? x[1] / x[2] * 100 : null, tr) + '<small> ' + x[1] + '/' + x[2] + '</small></td><td class="dw4-tk">' + (x[1] > 0 ? inr(x[0] / x[1]) : '–') + '</td>' : '<td class="dw4-d dw4-col">–</td><td>–</td><td>–</td>';
    const head1 = cols.map((d) => '<th colspan="3" class="dw4-d">' + esc(dLab(d)) + (d === T.day ? ' (આજ)' : '') + '</th>').join('') + '<th colspan="3" class="dw4-d dw4-avg">' + N + ' દિવસની સરેરાશ</th>';
    const head2 = cols.map(() => '<th class="dw4-d">કલેક્શન</th><th>રેશિયો</th><th>ટિકિટ</th>').join('') + '<th class="dw4-d dw4-avg">કલેક્શન / દિવસ</th><th class="dw4-avg">રેશિયો</th><th class="dw4-avg">ટિકિટ</th>';
    const body = rows.map((r) => '<tr><td class="dw4-n">' + esc(nick(r.name)) + '</td>' + r.per.map((x, i) => cell(x, tR[i])).join('') + '<td class="dw4-d dw4-avg dw4-col">' + inr(r.avgS) + '</td><td class="dw4-avg">' + chip(r.avgR, tAR) + '</td><td class="dw4-avg dw4-tk">' + (r.avgT != null ? inr(r.avgT) : '–') + '</td></tr>').join('');
    const team = '<tr class="dw4-team"><td class="dw4-n">ટીમ (કુલ / સરેરાશ)</td>' + teamC.map((x) => '<td class="dw4-d">' + inr(x[0]) + '</td><td>' + (x[2] > 0 ? p1(x[1] / x[2] * 100) + '%' : '–') + '</td><td>' + (x[1] > 0 ? inr(x[0] / x[1]) : '–') + '</td>').join('') + '<td class="dw4-d">' + inr(tAll[0] / tDays) + '</td><td>' + (tAR != null ? p1(tAR) + '%' : '–') + '</td><td>' + (tAll[1] > 0 ? inr(tAll[0] / tAll[1]) : '–') + '</td></tr>';
    return '<div class="card dw"><div class="dw-h"><h2>📅 છેલ્લા ' + N + ' દિવસ · દરેક સેલ્સપર્સન</h2></div><div class="dw4-k">દરેક દિવસે: <b>કલેક્શન ₹</b> · <b>રેશિયો %</b> (ઑર્ડર ÷ ક્વેરી, નાનું = ઑર્ડર/ક્વેરી) · <b>ટિકિટ ₹</b> (કલેક્શન ÷ ઑર્ડર). રંગ = તે દિવસની ટીમ સામે. સરેરાશ = ' + N + ' દિવસનું કુલ કલેક્શન ÷ કામ કરેલા દિવસ; રેશિયો = કુલ ઑર્ડર ÷ કુલ ક્વેરી; ટિકિટ = કુલ કલેક્શન ÷ કુલ ઑર્ડર. રજા/ગેરહાજર દિવસ "–".</div><div class="dw4-w"><table class="dw4"><tr><th rowspan="2" style="text-align:left">સેલ્સપર્સન</th>' + head1 + '</tr><tr>' + head2 + '</tr>' + body + team + '</table></div></div>';
  }

  // One person today against the own line (colour) and against the team line (stripes). ratio = today's conversion ÷ own line, in % (null = cannot be judged).
  function judge(e) {
    // 🧹 campaign / community queries: only the REAL ones count (a wish to buy, an order, or given by hand) — the server sends today's count per person; before it arrives the page's own count is used
    const rt = A && A.real && A.real.today ? (A.real.today[e.id] || { cq: 0, real: 0 }) : null, fq = Number(e.queries) || 0, cqAll = rt ? Number(rt.cq) || 0 : Number(e.cq) || 0, cqReal = rt ? Number(rt.real) || 0 : cqAll;
    const a = A && A.people ? A.people[e.id] : null, n = Number(e.orders) || 0, q = fq + cqReal;
    const base = a ? (a.c5 != null ? a.c5 : a.c30) : null;
    const o = { e: e, a: a, n: n, q: q, today: q > 0 ? n / q * 100 : null, base: base, from5: !!(a && a.c5 != null), lv: 'n', ratio: null, why: '', need: 0, needRs: 0, team: null, needT: 0, needTRs: 0, belowT: false, fq: fq, cqReal: cqReal, cqOut: Math.max(0, cqAll - cqReal) };
    if (e.working === false || e.off_why === 'selling_while_off') { o.why = 'off'; return o; }   // 🔵 owner (2 Dec 2026, choice a): marked Absent / Leave but sold something = still in the Absent / Leave box (no rank, not in the team line)
    if (q < MINQ) { o.why = 'early'; return o; }
    if (base == null || !(base > 0)) { o.why = 'new'; return o; }
    o.ratio = Math.round(o.today / base * 100);
    o.need = Math.max(0, Math.ceil(base * q / 100 - 1e-9) - n);      // orders still missing to stand on his own line with the queries he has now
    o.needRs = o.need * ((a && a.ticket) || 2400);      // the collection those orders bring, at his own ₹ per order
    for (let i = LV.length - 1; i >= 0; i--) if (o.ratio >= LV[i][1]) { o.lv = LV[i][0]; break; }
    if (o.need > 0 && (o.lv === 'g1' || o.lv === 'g2')) o.lv = 'y';      // rounding must never show green while an order is still missing
    const tl = A && A.team && A.team.c5 != null ? Number(A.team.c5) : null;      // the team line = the whole team's last 5 days
    if (tl != null && tl > 0) { o.team = tl; o.needT = Math.max(0, Math.ceil(tl * q / 100 - 1e-9) - n); o.needTRs = o.needT * ((a && a.ticket) || 2400); o.belowT = o.needT > 0; }
    return o;
  }

  // 🔵 owner (2 Dec 2026): the people who are not working today (marked Absent, Leave, Week off, Holiday, no punch-in) sit in their OWN blue box under the ranked chips,
  // always shown (the "N off" button is gone), each with the reason; one who is marked off but sold something is dark blue with his orders / ₹ (still not ranked).
  const OFFW = { admin_off: '🔵 Absent', leave: '🌴 Leave', week_off: '📅 Week off', holiday: '🎉 Holiday', no_punch: '⏰ No punch-in' };
  function offLabel(e) { const w = String(e.off_why || ''); if (w === 'selling_while_off') { const m = String(e.mark || ''); return (e.wm === 'off' ? OFFW.admin_off : (OFFW[m] || OFFW.admin_off)) + ' · sold'; } return OFFW[w] || '🔵 Not working'; }
  function absChip(o) {
    const sold = o.n > 0 || o.q > 0 || (Number(o.e.sales) || 0) > 0, lab = offLabel(o.e);
    return '<button type="button" class="dw-c dw-ab' + (sold ? ' dw-ab2' : '') + (OPEN === Number(o.e.id) ? ' on' : '') + '" data-dw="' + Number(o.e.id) + '" title="' + esc(o.e.name) + ': ' + esc(lab.replace(/^\S+\s/, '')) + '" aria-label="' + esc(o.e.name) + ': ' + esc(lab.replace(/^\S+\s/, '')) + '">'
      + '<b><s>' + esc(nick(o.e.name)) + '</s></b><span class="dw-abw">' + esc(lab) + '</span><u>' + (sold ? o.n + ' order' + (o.n === 1 ? '' : 's') + ' · ' + kk(o.e.sales) : '&nbsp;') + '</u></button>';
  }
  function absBox(offs) {
    const L = offs.slice().sort((x, y) => ((y.n > 0) - (x.n > 0)) || String(x.e.name).localeCompare(String(y.e.name)));
    return '<div class="dw-abx"><div class="dw-g">🔵 Absent / Leave · ' + L.length + ' <small>· not working today (marked Absent, leave, week off, holiday, no punch-in) — not ranked, not in the team line</small></div><div class="dw-grid">' + L.map(absChip).join('') + '</div></div>';
  }
  function chip(o) {
    const main = o.why === 'off' ? 'off' : (o.why === 'early' ? '–' : p1(o.today)), sub = '';   // 🎯 owner, 3 Dec 2026: only today counts (no own 5-day line on the chip)
    const say = o.ratio != null ? 'today ' + p1(o.today) + '%, own line ' + p1(o.base) + '%' + (o.team != null ? ', team line ' + p1(o.team) + '% (' + (o.belowT ? 'below' : 'above') + ')' : '') : (o.why === 'off' ? 'not working today' : o.why === 'early' ? 'under ' + MINQ + ' queries so far' : 'today ' + p1(o.today) + '%, no own line yet');
    // third line: orders still needed today — first to the own line, then (A) to today's TEAM AVERAGE; ✓ = already there. The collection and the 5-day team line are in the tap detail.
    const gA = (NOW.team != null && NOW.team > 0 && o.q >= MINQ && o.why !== 'off') ? Math.max(0, Math.ceil(NOW.team * o.q / 100 - 1e-9) - o.n) : null;
    const ct = cutOf(o), third = (o.why === 'off' || o.why === 'early') ? '&nbsp;' : ((gA == null ? '' : (gA > 0 ? '+' + gA + ' ઓર્ડર' : '✓ ટીમ')) + (ct ? ' · −' + ct + '%' : '')) || '&nbsp;';
    const tk = o.why === 'off' ? null : tkOf(o), tb = o.why === 'off' ? '' : '<var class="dw-tk-' + tkBand(tk) + '" title="Ticket today (₹ per order)">🎫' + tkS(tk) + '</var>';
    return '<button type="button" class="dw-c dw-' + o.lv + (o.belowT ? ' dw-bt' : '') + (OPEN === Number(o.e.id) ? ' on' : '') + (MINE && ME === Number(o.e.id) ? ' me' : '') + '" data-dw="' + Number(o.e.id) + '" title="' + esc(o.e.name) + ': ' + esc(say) + '" aria-label="' + esc(o.e.name) + ': ' + esc(say) + '">'
      + '<b>' + (o.rank ? '<em class="dw-rk' + (o.rank <= 3 ? ' dw-rk' + o.rank : '') + '">' + o.rank + '</em>' : '') + (o.a && o.a.watch > 0 ? '<span class="dw-w" title="On the watch list (lowest 20 of the last 30 days)">👀</span>' : '') + '<s>' + esc(nick(o.e.name)) + '</s></b><span><i>' + main + '</i>' + (sub ? '<small>' + sub + '</small>' : '') + '</span>'
      + '<u>' + third + '</u>' + (o.why === 'off' ? '' : '<var class="dw-qn" style="display:block;font-style:normal;font-size:11px;font-weight:800;margin-top:1px" title="Queries given today / orders from them">📥' + Number(o.q || 0) + ' · 📦' + Number(o.n || 0) + '</var>') + tb + (o.why === 'off' ? '' : '<var class="dw-col" style="display:block;font-style:normal;font-size:11px;font-weight:800;margin-top:2px" title="Collection today">💰' + kk(Number(o.e.sales) || 0) + '</var>') + '</button>';   // owner 2 Dec 2026: the collection of each person on his chip
  }

  function detail(o) {
    const e = o.e, a = o.a;
    let h = '<b>' + esc(e.name) + '</b>' + (o.rank ? ' · 🏅 today #' + o.rank + ' of ' + o.rankOf : '') + (a && a.watch ? ' · watch list #' + a.watch : '');
    if (o.why === 'off') return h + ' · not working today';
    const pc = (v) => (v == null ? '–' : p1(v) + '%'), tm = A.team || {}, bs = A.best || {}, nm = (id) => (id && NOW.names[id] ? nick(NOW.names[id]) : '');
    const own20 = a ? (a.c20 != null ? a.c20 : a.c30) : null;
    const ids = (l, one) => (Array.isArray(l) && l.length ? l : (one ? [one] : [])).map(nm).filter(Boolean).join(', '), b3t = NOW.bestNames.join(', '), b35 = ids(bs.ids5, bs.id5), b320 = ids(bs.ids20, bs.id20);      // the names of the best 3 (an older server answer names one)
    const row = (l, x, y, z, cls) => '<div class="' + cls + '">' + l + '</div><div class="' + cls + '">' + x + '</div><div class="' + cls + '">' + y + '</div><div class="' + cls + '">' + z + '</div>';
    // (+2) beside a figure = the orders still needed TODAY, from the queries held now, to stand on that figure; (✓) = already there
    const gap = (v) => (v == null || !(v > 0) || o.q < MINQ ? 0 : Math.max(0, Math.ceil(v * o.q / 100 - 1e-9) - o.n));
    const nd = (v) => (v == null || !(v > 0) || o.q < MINQ ? '' : ' <span class="dw-nd">(' + (gap(v) > 0 ? '+' + gap(v) : '✓') + ')</span>');
    const cell = (v) => pc(v) + nd(v), tk = (a && a.ticket) || 2400, gT = gap(NOW.team);
    // 💰 the same table for collection (₹ a day): today's rupees against the own, the team's and the best 3's day; (+7.8k) = rupees still to collect today to reach that figure
    const k1 = (n) => { n = Number(n) || 0; return n >= 100000 ? (n / 100000).toFixed(1) + 'L' : n >= 1000 ? (n / 1000).toFixed(1) + 'k' : String(Math.round(n)); };
    const sToday = Number(e.sales) || 0, gS = (v) => (v == null || !(v > 0) ? 0 : Math.max(0, Math.round(v - sToday)));
    const cS = (v) => (v == null || !(v > 0) ? '–' : k1(v) + ' <span class="dw-nd">(' + (gS(v) > 0 ? '+' + k1(gS(v)) : '✓') + ')</span>');
    const sb5 = ids(bs.sids5, 0), sb20 = ids(bs.sids20, 0), sbt = NOW.bestSNames.join(', ');
    const tbS = '<div class="dw-tb">' + row('💰 ₹ a day', 'Today', 'Last 5 days', 'Last 20 days', 'dw-th')
      + row(esc(nick(e.name)), k1(sToday), cS(a ? a.s5 : null), cS(a ? a.s20 : null), 'dw-me')
      + row('Team avg', cS(NOW.teamS), cS(tm.s5), cS(tm.s20), '')
      + row('Best 3 avg', cS(NOW.bestS), cS(bs.s5), cS(bs.s20), '') + '</div>';
    // 🎫 the same for the ticket (₹ per order): today against the team today and the best 3 today; his own average over the window (30 days) beside it
    const tkW = (v) => (v == null ? '–' : inr(v)), myTk = tkOf(o), tkWord = { g: ' <span class="dw-nd">(above)</span>', y: ' <span class="dw-nd">(about the same)</span>', r: ' <span class="dw-nd">(below)</span>', n: '' };
    const tbT = '<div class="dw-tb" style="grid-template-columns:auto auto auto auto">' + '<div class="dw-th">🎫 Ticket</div><div class="dw-th">Today</div><div class="dw-th">3 days</div><div class="dw-th">30 days</div>'
      + '<div class="dw-me">' + esc(nick(e.name)) + '</div><div class="dw-me">' + tkW(myTk) + tkWord[tkBand(myTk)] + '</div><div class="dw-me">' + tkW(a && a.tk3) + '</div><div class="dw-me">' + tkW(a && a.ticket) + '</div>'
      + '<div>Team avg</div><div>' + tkW(NOW.tk) + '</div><div>' + tkW(NOW.tk3) + '</div><div>' + tkW(NOW.tkW) + '</div>'
      + '<div>Best 3 avg</div><div>' + tkW(NOW.tkB) + '</div><div>' + tkW(NOW.tk3B) + '</div><div>' + tkW(NOW.tkBW) + '</div></div>';   // owner 2 Dec 2026: the ticket of the last 3 days too
    h += '<div class="dw-2"><div><div class="dw-tb">' + row('🎯 Ratio %', 'Today', 'Last 5 days', 'Last 20 days', 'dw-th')
      + row(esc(nick(e.name)), pc(o.today), cell(a ? a.c5 : null), cell(own20), 'dw-me')
      + row('Team avg', cell(NOW.team), cell(tm.c5), cell(tm.c20), '')
      + row('Best 3 avg', cell(NOW.best), cell(bs.c5), cell(bs.c20), '') + '</div></div><div>' + tbS + '</div><div>' + tbT + '</div></div>'
      + '<div style="opacity:.75">' + (o.q >= MINQ ? '(+2) = orders still needed today, from the queries held now, to reach that ratio · ' : '') + '(+7.8k) = rupees still to collect today to reach that day · (✓) = already there</div>'
      + '<div style="opacity:.75">Today: ' + o.n + ' order' + (o.n === 1 ? '' : 's') + ' ÷ ' + o.q + ' quer' + (o.q === 1 ? 'y' : 'ies') + ' (' + o.fq + ' fresh + ' + o.cqReal + ' campaign' + (o.cqOut > 0 ? '; ' + o.cqOut + ' more campaign repl' + (o.cqOut === 1 ? 'y' : 'ies') + ' not counted: feedback / not now / only ok / came back by himself with no campaign in the 24 hours before' : '') + ')' + (a && a.d5 ? ' · own 5 days = last ' + a.d5 + ' working days' : '')
      + '</div>'
      + ((b3t || b35 || b320) ? '<div style="opacity:.75">Best 3' + (b3t ? ' · today (' + esc(b3t) + ')' : '') + (b35 ? ' · 5 days (' + esc(b35) + ')' : '') + (b320 ? ' · 20 days (' + esc(b320) + ')' : '') + '</div>' : '')
      + ((sbt || sb5 || sb20) ? '<div style="opacity:.75">Best 3 collection' + (sbt ? ' · today (' + esc(sbt) + ')' : '') + (sb5 ? ' · 5 days (' + esc(sb5) + ')' : '') + (sb20 ? ' · 20 days (' + esc(sb20) + ')' : '') + '</div>' : '');
    if (o.why === 'early') h += '<div>Under ' + MINQ + ' queries so far — too early to judge.</div>';
    else if (o.ratio != null) h += '<div>' + (o.need > 0 ? '<b>' + o.need + ' more order' + (o.need === 1 ? '' : 's') + ' (about ' + inr(o.needRs) + ' collection)</b> from the queries held now reach the own line. More queries without an order raise this number.' : 'On or above the own line.') + '</div>'
      + (NOW.team != null ? '<div>Team average today ' + p1(NOW.team) + '%: ' + (gT > 0 ? '<b>' + gT + ' more order' + (gT === 1 ? '' : 's') + ' (about ' + inr(gT * tk) + ')</b> reach it.' : 'on or above it.') + '</div>' : '')
      + (o.team != null ? '<div>Team line ' + p1(o.team) + '%: ' + (o.belowT ? 'still below it — <b>' + o.needT + ' more order' + (o.needT === 1 ? '' : 's') + ' (about ' + inr(o.needTRs) + ')</b> reach the team line.' : 'on or above it.') + '</div>' : '');
    h += '<div style="opacity:.75">Sales today ' + inr(e.sales) + (a ? ' · average day ' + inr(a.sales) + ', ' + a.orders + ' orders' : '') + (e.arrive ? ' · came in ' + esc(e.arrive) : '') + '</div>';
    return h;
  }

  // 🪜 Rank ladder (Open market): a new query is open to today's ranks 1–10 for its first 2 minutes, then also 11–20 for 2 minutes, then also 21–30 for 2 minutes, then everybody. It starts by itself once the day has formed; this line only shows its state.
  function ladder() {
    const L = A && A.ladder; if (!L) return '';
    const t = L.tiers || [0, 0, 0, 0];
    const st = !L.on ? 'off' : (L.active ? '<b>running</b> · a new query: first 2 minutes ranks 1–10 (' + t[0] + ' people), next 2 minutes + 11–20 (' + t[1] + '), next 2 minutes + 21–30 (' + t[2] + '), after 6 minutes everybody (' + t[3] + ' more)'
      : 'waiting to start: ' + esc(L.why || ''));
    return '<div class="dw-k">🪜 Rank ladder: ' + st + '</div>';
  }

  // 🏅 My Sales: the salesperson's own card — his place today, what he still needs, his ticket; the whole team (the same chips, his own outlined blue) under one tap
  function mine(all, ranked, tToday) {
    const my = all.find((o) => Number(o.e.id) === ME); let top = '';
    if (!my) top = '<div class="dw-ln">આજના તમારા આંકડા હજી આવ્યા નથી.</div>';
    else {
      const gA = (NOW.team != null && NOW.team > 0 && my.q >= MINQ && my.why !== 'off') ? Math.max(0, Math.ceil(NOW.team * my.q / 100 - 1e-9) - my.n) : null;
      const tk = tkOf(my), bd = tkBand(tk), L = [];
      if (my.why === 'off') L.push('આજે તમે કામ પર નથી.');
      else if (my.q < MINQ) L.push('હજી ' + MINQ + ' query થઈ નથી (અત્યારે ' + my.q + ') — ' + MINQ + ' થાય પછી નંબર મળશે.');
      else {
        // 🎯 owner, 3 Dec 2026: no collection target. The goal = today's team ratio + 25% (the buffer, shown only); the cut is worked out on the real team ratio:
        // behind = queries × team − orders; .4 or more counts as the next order; 1 is free; 2 = 10% … 10 = 90%, 11 or more = 100%.
        const tr = NOW.team / 100, goalN = Math.ceil(my.q * tr * (1 + BUF / 100) - 1e-9), left = Math.max(0, goalN - my.n), beh = my.q * tr - my.n;
        const cnt = beh <= 0 ? 0 : (beh - Math.floor(beh) >= 0.4 - 1e-9 ? Math.floor(beh) + 1 : Math.floor(beh)), cut = cnt <= 1 ? 0 : Math.min(100, (cnt - 1) * 10);
        const toFree = cnt <= 1 ? 0 : Math.max(1, Math.ceil(beh - 1.4 + 1e-9));
        L.push('📥 Queries <b>' + my.q + '</b> · 📦 ઓર્ડર <b>' + my.n + '</b> · ratio <b>' + p1(my.today) + '%</b> (<u>ટીમ રેશિયો</u> ' + p1(NOW.team * (1 + BUF / 100)) + '%)');
        L.push(left > 0 ? '🎯 આજનું લક્ષ્ય <b>' + goalN + ' ઓર્ડર</b> → હજી <b>' + left + ' બાકી</b>' : '🏆 આજનું લક્ષ્ય (' + goalN + ' ઓર્ડર) પૂરું!');
        L.push(cut > 0 ? '⚠️ ટીમથી <b>' + beh.toFixed(1) + ' ઓર્ડર પાછળ</b> → આમ જ રહે તો કમિશનમાંથી <b>−' + cut + '%</b> · 👉 ' + toFree + ' ઓર્ડર વધુ = કાપ ઓછો' : (beh > 0 ? '🟡 ટીમથી ' + beh.toFixed(1) + ' પાછળ, હજી કાપ નહીં' : '✅ ટીમ જેટલા કે વધારે, કોઈ કાપ નહીં'));
      }
      if (my.why !== 'off') L.push('💰 તમારું કલેક્શન <b>₹' + Math.round(Number(my.e.sales) || 0).toLocaleString('en-IN') + '</b>');
      if (my.why !== 'off') L.push('🎫 Ticket ' + (tk == null ? 'હજી ઓર્ડર નથી' : '<b>' + inr(tk) + '</b> · ' + (tk >= TKB ? '🟢 ₹' + TKB.toLocaleString('en-IN') + '+ → +10% બોનસ' : '₹' + TKB.toLocaleString('en-IN') + ' થાય તો +10% બોનસ (હજી ' + inr(TKB - tk) + ')')));
      top = '<div class="dw-my">' + chip(my) + '<div><div class="dw-big">' + (my.rank ? '#' + my.rank + ' <small>/ ' + my.rankOf + '</small>' : '–') + '</div><div class="dw-ln" style="opacity:.75">આજનો નંબર (1 = સૌથી સારો ratio)</div></div></div><div class="dw-ln">' + L.join('<br>') + '</div>';
    }
    const open = OPEN ? all.find((o) => Number(o.e.id) === OPEN) : null;
    const key = 'મોટો આંકડો = આજનો ratio (ઓર્ડર ÷ query, %) · <b>રંગ</b> = આજની ટીમ સામે (ઘેરો લીલો ઘણું આગળ, લીલો ટીમ જેટલું, પીળો થોડું પાછળ, લાલ પાછળ, ઘેરો લાલ ઘણું પાછળ) · <b>+2 ઓર્ડર</b> = ટીમ જેટલું થવા હજી કેટલા ઓર્ડર · <b>−10%</b> = આમ જ રહે તો કાપ · 🎫 = આજનો ticket · કોઈના નામ પર tap કરો તો વિગત દેખાશે.';
    return '<div class="card dw"><div class="dw-h"><h2>🏅 આજે મારું સ્થાન</h2><span class="dw-team">💰 કુલ કલેક્શન <b>₹' + Math.round(all.reduce((x, o) => x + (o.why === 'off' ? 0 : (Number(o.e.sales) || 0)), 0)).toLocaleString('en-IN') + '</b> · <u>ટીમ રેશિયો અત્યારે</u> <b>' + (tToday != null ? p1(tToday * (1 + BUF / 100)) + '%' : '–') + '</b>' + (NOW.tk ? ' · <u>ટીમ ટિકિટ સાઇઝ અત્યારે</u> <b>' + inr(NOW.tk) + '</b>' : '') + '</span></div>' + top
      + (open && !ALL ? '<div class="dw-d">' + detail(open) + '</div>' : '')
      + '<button type="button" class="dw-all" data-dwall="1">' + (ALL ? 'આખી ટીમ બંધ કરો ▴' : '👥 આખી ટીમ જુઓ ▾') + '</button>'
      + (ALL ? (ranked.length ? '<div class="dw-grid">' + ranked.map(chip).join('') + '</div>' : '<div class="dw-ln">હજી કોઈ કામ પર નથી.</div>') + (open ? '<div class="dw-d">' + detail(open) + '</div>' : '') + '<div class="dw-k">' + key + '</div>' : '')
      + '</div>';
  }

  function draw() {
    const bx = boxes(); if (!bx.length || !T) return;
    css(); const put = (h) => bx.forEach((b) => { b.innerHTML = h; });
    if (!A) { if (MINE) return; put('<div class="card dw"><div class="dw-h"><h2>🚦 આજે ટીમ સામે</h2><span class="dw-team">Loading…</span></div></div>'); return; }
    const order = { r2: 0, r1: 1, y: 2, g1: 3, g2: 4, n: 5 };
    const all = (T.emps_all || T.emps || []).filter((e) => !e.role_kind || e.role_kind === 'executive').map(judge).filter((o) => o.a || o.n > 0 || o.q > 0 || o.why === 'off');      // sales executives only (a head or a helper has no selling line)
    const offs = all.filter((o) => o.why === 'off'), list = all.filter((o) => o.why !== 'off');
    const sortFn = (x, y) => (order[x.lv] - order[y.lv]) || ((x.ratio == null ? 1e9 : x.ratio) - (y.ratio == null ? 1e9 : y.ratio)) || (y.q - x.q) || String(x.e.name).localeCompare(String(y.e.name));
    // 🏅 today's rank by ratio, for everybody who has at least MINQ queries: 1 = the best today; the same ratio (to one decimal) shares a number
    const rk = list.filter((o) => o.q >= MINQ && o.today != null).sort((x, y) => (y.today - x.today) || (y.q - x.q)); let rN = 0, rLast = null;
    rk.forEach((o) => { const v = p1(o.today); if (v !== rLast) { rN++; rLast = v; } o.rank = rN; }); const rTot = rN;
    all.forEach((o) => { o.rankOf = rTot; });
    // 🏅 owner (1 Dec 2026): ONE line in rank order — 1 first, then 2, 3 … (the same rank: more queries first); people without a rank yet (under MINQ queries) after them. 👀 on a chip = on the watch list.
    const ranked = list.slice().sort((x, y) => (x.rank && y.rank) ? ((x.rank - y.rank) || (y.q - x.q) || String(x.e.name).localeCompare(String(y.e.name))) : (x.rank ? -1 : y.rank ? 1 : sortFn(x, y)));
    const cnt = {}; list.forEach((o) => { cnt[o.lv] = (cnt[o.lv] || 0) + 1; });
    let tn = 0, tq = 0, needN = 0, needRs = 0, needT = 0, needTRs = 0, belowT = 0, outN = 0; list.forEach((o) => { tn += o.n; tq += o.q; outN += o.cqOut; needN += o.need; needRs += o.needRs; if (o.ratio != null && o.belowT) { belowT++; needT += o.needT; needTRs += o.needTRs; } });
    const tm = A.team || {}, tToday = tq > 0 ? tn / tq * 100 : null;
    // 🎯 owner, 3 Dec 2026: the colour is against TODAY's team (not the own last 5 days); no stripes for the old 5-day team line
    if (tToday != null && tToday > 0) list.forEach((o) => { o.belowT = false; if ((o.why && o.why !== 'new') || o.q < MINQ) return; o.why = ''; o.ratio = Math.round(o.today / tToday * 100); o.lv = 'n'; for (let i = LV.length - 1; i >= 0; i--) if (o.ratio >= LV[i][1]) { o.lv = LV[i][0]; break; } const g = Math.ceil(tToday * o.q / 100 - 1e-9) - o.n; if (g > 0 && (o.lv === 'g1' || o.lv === 'g2')) o.lv = 'y'; });
    // counts AFTER the colours above; below the team = still orders short of today's team; in the cut = 2+ orders short (a fraction of .4 counts as the next order)
    Object.keys(cnt).forEach((k) => { delete cnt[k]; }); list.forEach((o) => { cnt[o.lv] = (cnt[o.lv] || 0) + 1; });
    let bT = 0, bCut = 0, bOrd = 0; if (tToday != null && tToday > 0) list.forEach((o) => { if (o.q < MINQ || (o.why && o.why !== 'new')) return; const ex = o.q * tToday / 100 - o.n, g = Math.ceil(ex - 1e-9); if (g > 0) { bT++; bOrd += g; } const f = Math.floor(ex), c = ex <= 0 ? 0 : (ex - f >= 0.4 - 1e-9 ? f + 1 : f); if (c >= 2) bCut++; });
    document.querySelectorAll('[data-dwavg]').forEach((x) => { x.textContent = tToday != null ? p1(tToday * (1 + BUF / 100)) + '%' : '–'; });
    NOW = { team: tToday, best: null, bestNames: [], names: {}, teamS: null, bestS: null, bestSNames: [] }; all.forEach((o) => { NOW.names[o.e.id] = o.e.name; });
    const top3 = all.filter((o) => o.why !== 'off' && o.q >= 20 && o.today != null).sort((x, y) => (y.today - x.today) || (y.q - x.q)).slice(0, 3);      // today's best 3 need at least 20 queries each
    if (top3.length) { NOW.best = top3.reduce((x, o) => x + o.today, 0) / top3.length; NOW.bestNames = top3.map((o) => nick(o.e.name)); }
    // 💰 collection today: the team's average per working person, and the best 3 so far
    const sl = (o) => Number(o.e.sales) || 0; let sSum = 0; list.forEach((o) => { sSum += sl(o); }); NOW.teamS = list.length ? sSum / list.length : null;
    const topS = list.filter((o) => sl(o) > 0).sort((x, y) => sl(y) - sl(x)).slice(0, 3); NOW.bestS = null; NOW.bestSNames = [];
    if (topS.length) { NOW.bestS = topS.reduce((x, o) => x + sl(o), 0) / topS.length; NOW.bestSNames = topS.map((o) => nick(o.e.name)); }
    // 🎫 ticket today: the team's ₹ per order (all its sales ÷ all its orders) and the best 3 tickets (people with 3+ orders); over the window: the team's and the best 3 people's (10+ worked days)
    let sT = 0, nT = 0; list.forEach((o) => { if (o.n > 0) { sT += Number(o.e.sales) || 0; nT += o.n; } }); NOW.tk = nT > 0 ? sT / nT : null;
    const tTop = list.filter((o) => o.n >= 3).map(tkOf).sort((x, y) => y - x).slice(0, 3); NOW.tkB = tTop.length ? tTop.reduce((x, v) => x + v, 0) / tTop.length : null;
    let wS = 0, wN = 0; const wTk = []; all.forEach((o) => { const a = o.a; if (a && a.days > 0 && a.orders > 0) { wS += (Number(a.sales) || 0) * a.days; wN += (Number(a.orders) || 0) * a.days; if (a.days >= 10 && a.ticket) wTk.push(Number(a.ticket)); } });
    { let s3 = 0, n3 = 0; const t3 = []; all.forEach((o) => { const a = o.a; if (a && a.n3 > 0) { s3 += Number(a.s3) || 0; n3 += Number(a.n3) || 0; if (a.n3 >= 3 && a.tk3) t3.push(Number(a.tk3)); } }); NOW.tk3 = n3 > 0 ? s3 / n3 : null; t3.sort((x, y) => y - x); NOW.tk3B = t3.length ? t3.slice(0, 3).reduce((x, v) => x + v, 0) / Math.min(3, t3.length) : null; }
    NOW.tkW = wN > 0 ? wS / wN : null; wTk.sort((x, y) => y - x); NOW.tkBW = wTk.length ? wTk.slice(0, 3).reduce((x, v) => x + v, 0) / Math.min(3, wTk.length) : null;
    if (MINE) { put(mine(all, ranked, tToday)); return; }
    const sum = LV.map((l) => '<span title="' + l[2] + '"><i class="dw-dot dw-' + l[0] + '"></i>' + (cnt[l[0]] || 0) + '</span>').join('')
      + '<span title="under ' + MINQ + ' queries so far, or no line yet"><i class="dw-dot dw-n"></i>' + (cnt.n || 0) + '</span>'
      + (tToday != null ? '<span title="orders short of today\'s team ratio"><i class="dw-dot dw-n dw-bt"></i>' + bT + ' ટીમથી પાછળ</span><span title="2 or more orders behind today\'s team: their day commission is cut">⚠️ ' + bCut + ' કાપમાં</span>' : '')
      + '<button type="button" class="dw-t" data-dwt="1">' + (HIDE ? 'Show' : 'Hide') + '</button>';
    const open = OPEN ? all.find((o) => Number(o.e.id) === OPEN) : null;
    put('<div class="card dw"><div class="dw-h"><h2>🚦 આજે ટીમ સામે</h2>'
      + '<span class="dw-team">💰 Total collection <b>₹' + Math.round(sSum).toLocaleString('en-IN') + '</b> · 📊 <u>ટીમ રેશિયો (સાચો)</u> <b>' + (tToday != null ? p1(tToday) + '%' : '–') + '</b> <small title="team orders ÷ counted queries of the people on this board">(' + tn + '/' + tq + ')</small> · 🎯 <u>લક્ષ્ય (+' + BUF + '%)</u> <b>' + (tToday != null ? p1(tToday * (1 + BUF / 100)) + '%' : '–') + '</b> · 🎫 <u>ટીમ ટિકિટ સાઇઝ અત્યારે</u> <b>' + (NOW.tk ? inr(NOW.tk) : '–') + '</b>' + (bOrd > 0 ? ' · ટીમ સુધી <b>+' + bOrd + ' ઓર્ડર</b>' : '') + '</span>'
      + '<div class="dw-sum">' + sum + '</div></div>'
      + ladder()
      + (HIDE ? '' : (ranked.length ? '<div class="dw-g">🏅 Today\'s rank <small>· 1 = best ratio today · 👀 = watch list (lowest 20 of the last 30 days) · no number = under ' + MINQ + ' queries so far</small></div><div class="dw-grid">' + ranked.map(chip).join('') + '</div>' : '')
        + (offs.length ? absBox(offs) : '')
        + (!list.length ? '<div class="empty">Nobody is working yet.</div>' : '')
        + (open ? '<div class="dw-d">' + detail(open) + '</div>' : '')
        + '<div class="dw-k"><b>Big</b> = today: all orders ÷ the queries that count, %. A campaign or community reply counts only when the customer wants to buy, an order came, or it was given by hand (feedback taps, "not now", only "ok / yes", order status are left out; so is an old customer who comes back by himself with no campaign of ours in the 24 hours before). <b>Small</b> = own last 5 working days. <b>Colour</b> = against the own line (green above, red below, dark red under half). <b>Stripes</b> = below the team line. <b>Number in the corner</b> = today\'s rank by ratio (1 = best, the same ratio shares a number). Third line = orders still needed today: <b>+2</b> to reach the own line, <b>A+3</b> to reach today\'s team average, ✓ = already there. <b>🎫</b> = today\'s ticket (₹ per order): green above today\'s team ticket, yellow about the same (±5%), red below. Tap a name.</div>'
        + (outN > 0 || (A.real && A.real.pending > 0) ? '<div class="dw-k">' + (outN > 0 ? '🧹 Today ' + outN + ' campaign repl' + (outN === 1 ? 'y is' : 'ies are') + ' not counted as queries.' : '') + (A.real && A.real.pending > 0 ? ' Still reading ' + A.real.pending + ' older campaign replies — the lines of the last days settle in a few minutes.' : '') + '</div>' : ''))
      + '</div>' + last4(all));
  }

  async function load() {
    if (BUSY || !T || typeof api === 'undefined') return; BUSY = true;
    try { const r = await api.get('dw.board', { date: T.day }); if (r && r.people) { A = r; draw(); } }
    catch (e) { if (!A) boxes().forEach((b) => { b.innerHTML = ''; }); }      // the old page (before the server file is there) simply shows nothing
    finally { BUSY = false; }
  }

  document.addEventListener('click', (ev) => {
    const cl = (sel) => ev.target.closest && ev.target.closest(sel);
    if (cl('[data-dwt]')) { HIDE = !HIDE; try { localStorage.setItem('dw_hide', HIDE ? '1' : '0'); } catch (e) { } draw(); return; }
    if (cl('[data-dwo]')) { OFFS = !OFFS; draw(); return; }
    if (cl('[data-dwall]')) { ALL = !ALL; try { localStorage.setItem('dw_all', ALL ? '1' : '0'); } catch (e) { } draw(); return; }
    const c = cl('[data-dw]'); if (!c) return;
    const host = c.closest(BOXES), id = Number(c.dataset.dw); OPEN = OPEN === id ? 0 : id; draw();
    const d = host && host.querySelector('.dw-d'); if (d && d.scrollIntoView) d.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
  });

  // called by the Sales page every time the live numbers arrive (ct.tower)
  window.dwRender = function (tower) {
    if (!tower || !tower.emps) return;
    if (A && A.day !== tower.day) A = null;
    T = tower; draw(); load();
  };
  window.dwDraw = draw;      // the Blocks page redraws itself often (filters, sort): it asks for the strip again each time
  window.dwTest = { judge: (e, avg) => { A = avg; return judge(e); }, LV: LV };      // for the checks

  // 🏅 My Sales (my_app.html has <div id="dwMine">): the board comes from dw.team (built once on the server for everybody, kept 90 s); asked again every 2 minutes while Home is open
  async function loadMine() {
    if (BUSY || typeof api === 'undefined') return; BUSY = true;
    try { const r = await api.get('dw.team'); if (r && r.board) { T = { day: r.day, emps: r.emps || [] }; A = r.board; ME = Number(r.me) || 0; draw(); } }
    catch (e) { if (!A) boxes().forEach((b) => { b.innerHTML = ''; }); }      // not a salesperson (or the server file is older): the card simply stays away
    finally { BUSY = false; }
  }
  const mineBox = document.getElementById('dwMine');
  if (mineBox) {
    MINE = true; mineBox.setAttribute('data-dwbox', '');
    loadMine();
    setInterval(() => { if (!document.hidden && (location.hash || '#home') === '#home') loadMine(); }, 120000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden && (location.hash || '#home') === '#home') loadMine(); });
  }
})();
