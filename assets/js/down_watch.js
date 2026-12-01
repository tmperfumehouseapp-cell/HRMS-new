// 🚦 Down watch (Sales → Live → Blocks under the tiles, and Sales → Live → Queries under the Query → order board): one small chip per salesperson.
// Big number = TODAY's conversion (all orders ÷ all queries, %). Small number = his OWN last 5 working days. At or above his own line = green, below = red, far below = dark red.
// Stripes on a chip = today is below the TEAM line (the team's last 5 days), whatever the colour — green with stripes = better than before but still behind the team.
// Third line = how many more orders (and about how much collection, at his own ₹ per order) turn him green with the queries he has now.
// The lowest 20 of the last 30 days sit first (the watch list). 10 chips in a line on a computer, 6 on a phone.
// Today's numbers come from the page (ct.tower, every 2 minutes); his own line comes from dw.board (empmanagment/down_watch.php). Read-only.
// Σ All / 🆕 Query / 📣 Campaign (owner, 1 Dec 2026): the same strip for fresh queries only (query orders ÷ fresh queries, Query ₹) or for campaign + community only
// (campaign orders ÷ campaign + community queries, Campaign ₹) — own line, team line, watch list, colours, +2 / A+1 and the tap table all follow the picked view. The pick is remembered.
(function () {
  'use strict';
  const BOXES = '#dwBox, [data-dwbox]', MINQ = 10;      // the strip is drawn in every box of the page (Queries, and Blocks under the tiles) · under 10 queries today a percentage says nothing yet
  const boxes = () => Array.from(document.querySelectorAll(BOXES));
  const LV = [   // from the worst to the best: [key, lowest % of his own line, label]
    ['r2', 0, 'far below'], ['r1', 50, 'below'], ['y', 80, 'just below'], ['g1', 100, 'at his line'], ['g2', 125, 'well above'],
  ];
  let A = null, T = null, BUSY = false, OPEN = 0, HIDE = false, OFFS = false, NOW = { team: null, best: null, bestNames: [], names: {}, teamS: null, bestS: null, bestSNames: [] };      // NOW = today's team figure and today's best 3 people (their average and names), worked out at each draw
  let MODE = 'a';      // 'a' = Σ All · 'q' = 🆕 Query · 'c' = 📣 Campaign
  try { HIDE = localStorage.getItem('dw_hide') === '1'; const m = localStorage.getItem('dw_mode'); if (m === 'q' || m === 'c') MODE = m; } catch (e) { }
  // what one view counts today (from ct.tower's row of the person): orders, queries, ₹
  const MD = {
    a: { lab: 'All', ico: 'Σ', n: (e) => Number(e.orders) || 0, q: (e) => (Number(e.queries) || 0) + (Number(e.cq) || 0), s: (e) => Number(e.sales) || 0, on: 'order', qn: 'quer', qw: 'all orders ÷ all queries' },
    q: { lab: 'Query', ico: '🆕', n: (e) => Number(e.qo) || 0, q: (e) => Number(e.queries) || 0, s: (e) => Number(e.qsales) || 0, on: 'query order', qn: 'fresh quer', qw: 'query orders ÷ fresh queries' },
    c: { lab: 'Campaign', ico: '📣', n: (e) => Number(e.co) || 0, q: (e) => Number(e.cq) || 0, s: (e) => Number(e.csales) || 0, on: 'campaign order', qn: 'campaign / community quer', qw: 'campaign + community orders ÷ campaign + community queries' },
  };
  const mq = () => (MODE === 'q' ? 5 : MINQ);      // 🆕 Query: a % from 5 fresh queries today (owner, 1 Dec 2026: ~8 fresh queries a person a day, 10 left most chips grey)
  const pm = (a) => (!a ? null : MODE === 'a' ? a : ((a.m && a.m[MODE]) || null));      // a person's past figures for the open view
  const TM = () => (!A ? {} : MODE === 'a' ? (A.team || {}) : ((A.team_m || {})[MODE] || {}));
  const BS = () => (!A ? {} : MODE === 'a' ? (A.best || {}) : ((A.best_m || {})[MODE] || {}));
  const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const inr = (n) => '₹' + Math.round(Number(n) || 0).toLocaleString('en-IN');
  const p1 = (v) => (v == null ? '–' : (Math.round(v * 10) / 10).toFixed(1));
  const kk = (n) => { n = Number(n) || 0; return n >= 100000 ? '₹' + (n / 100000).toFixed(1) + 'L' : n >= 1000 ? '₹' + (n / 1000).toFixed(n >= 10000 ? 0 : 1) + 'k' : '₹' + Math.round(n); };
  const nick = (name) => { const p = String(name || '').trim().split(/\s+/); return p.length > 1 ? p[0] + ' ' + p[p.length - 1].charAt(0) : (p[0] || ''); };

  function css() {
    if (document.getElementById('dwCss')) return;
    const s = document.createElement('style'); s.id = 'dwCss';
    s.textContent = '.dw{margin-bottom:12px;padding:10px 12px}'
      + '.dw-h{display:flex;flex-wrap:wrap;gap:4px 10px;align-items:center}.dw-h h2{margin:0;font-size:15px}.dw-team{font-size:12px;font-weight:700}.dw-team b{font-weight:800}'
      + '.dw-sum{display:flex;flex-wrap:wrap;gap:4px;font-size:11px;font-weight:800;margin-left:auto;align-items:center}.dw-sum span{display:inline-flex;align-items:center;gap:3px;padding:2px 6px;border-radius:999px;background:rgba(127,127,127,.12)}'
      + '.dw-dot{width:9px;height:9px;border-radius:3px;flex:none}'
      + '.dw-g{font-size:11px;font-weight:800;margin:6px 0 3px}.dw-g small{font-weight:600;opacity:.7}'
      + '.dw-grid{display:grid;grid-template-columns:repeat(10,minmax(0,1fr));gap:3px}'
      + '.dw-c{font:inherit;border:0;border-radius:6px;padding:3px 2px 4px;text-align:center;cursor:pointer;min-width:0;min-height:0;height:auto;width:auto;line-height:1.1;display:block;margin:0}'
      + '.dw-c b{display:block;font-size:10.5px;font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}'
      + '.dw-c span{display:block;white-space:nowrap;overflow:hidden;font-variant-numeric:tabular-nums}.dw-c u{display:block;text-decoration:none;font-size:9.5px;font-weight:700;white-space:nowrap;overflow:hidden;font-variant-numeric:tabular-nums;opacity:.95}.dw-c i{font-style:normal;font-size:14px;font-weight:800;display:inline}.dw-c small{font-size:10px;opacity:.85;margin-left:3px}'
      + '.dw-c.on{outline:3px solid #2563eb;outline-offset:1px}.dw-c:focus-visible{outline:3px solid #2563eb;outline-offset:1px}'
      + '.dw-r2{background:#7f1d1d;color:#fff}.dw-r1{background:#dc2626;color:#fff}.dw-y{background:#fbbf24;color:#3b2a00}.dw-g1{background:#4ade80;color:#052e16}.dw-g2{background:#15803d;color:#fff}'
      + '.dw-n{background:rgba(127,127,127,.18);color:inherit}'
      + '.dw-bt{background-image:repeating-linear-gradient(135deg,rgba(255,255,255,.2) 0 3px,transparent 3px 8px)}.dw-y.dw-bt,.dw-g1.dw-bt,.dw-n.dw-bt{background-image:repeating-linear-gradient(135deg,rgba(0,0,0,.16) 0 3px,transparent 3px 8px)}'      // stripes = below the team line
      + '.dw-d{margin-top:6px;padding:7px 10px;border-radius:8px;background:rgba(127,127,127,.1);font-size:12.5px;line-height:1.5}.dw-d b{font-weight:800}'
      + '.dw-seg{display:inline-flex;border:1.5px solid rgba(127,127,127,.45);border-radius:999px;overflow:hidden}.dw-seg button{font:inherit;font-size:11.5px;font-weight:800;border:0;background:transparent;color:inherit;padding:2px 10px;cursor:pointer;min-height:0;height:auto;width:auto;line-height:1.5;margin:0;border-radius:0}.dw-seg button.on{background:#0f172a;color:#fff}.dw-seg button.on[data-dwm="q"]{background:#2563eb}.dw-seg button.on[data-dwm="c"]{background:#ea580c}'
      + '.dw-ml{display:inline-block;font-size:10.5px;font-weight:800;padding:0 7px;border-radius:999px;margin-right:5px}.dw-ml.q{background:#dbeafe;color:#1d4ed8}.dw-ml.c{background:#ffedd5;color:#c2410c}'
      + '.dw-oq{font-size:.86em;font-weight:600;opacity:.7;margin-left:3px}'
      + '.dw-tb{display:grid;grid-template-columns:auto auto auto auto auto;justify-content:start;gap:1px 12px;margin:4px 0 3px;font-variant-numeric:tabular-nums}.dw-tb>div{min-width:0;white-space:nowrap}.dw-th{font-weight:800;font-size:11px;opacity:.8}.dw-me{font-weight:800}.dw-nd{font-weight:700;opacity:.75;font-size:.92em}.dw-2{display:flex;flex-wrap:wrap;gap:4px 34px;align-items:flex-start}.dw-2>div{min-width:0;max-width:100%;overflow-x:auto}'
      + '.dw-k{font-size:11px;opacity:.75;margin-top:5px;line-height:1.4}'
      + '.dw-t{font:inherit;font-size:11px;font-weight:700;border:1px solid rgba(127,127,127,.4);background:transparent;color:inherit;border-radius:999px;padding:2px 9px;cursor:pointer;min-height:0;height:auto;width:auto;line-height:1.4;margin:0}'
      + '@media (max-width:900px){.dw-grid{grid-template-columns:repeat(6,minmax(0,1fr))}.dw-sum{margin-left:0}.dw-tb{gap:1px 9px;font-size:12px}.dw-c i{font-size:12px}.dw-c small{font-size:9px;margin-left:2px}.dw-c b{font-size:10px}}';      // the phone rules come last so they win
    document.head.appendChild(s);
  }

  // One person today against the own line (colour) and against the team line (stripes). ratio = today's conversion ÷ own line, in % (null = cannot be judged).
  function judge(e) {
    const a0 = A && A.people ? A.people[e.id] : null, a = pm(a0), D = MD[MODE], n = D.n(e), q = D.q(e);
    const base = a ? (a.c5 != null ? a.c5 : a.c30) : null;
    const o = { e: e, a: a, a0: a0, s: D.s(e), n: n, q: q, today: q > 0 ? n / q * 100 : null, base: base, from5: !!(a && a.c5 != null), lv: 'n', ratio: null, why: '', need: 0, needRs: 0, team: null, needT: 0, needTRs: 0, belowT: false };
    if (e.working === false) { o.why = 'off'; return o; }
    if (q < mq()) { o.why = 'early'; return o; }
    if (base == null || !(base > 0)) { o.why = 'new'; return o; }
    o.ratio = Math.round(o.today / base * 100);
    o.need = Math.max(0, Math.ceil(base * q / 100 - 1e-9) - n);      // orders still missing to stand on his own line with the queries he has now
    o.needRs = o.need * ((a && a.ticket) || 2400);      // the collection those orders bring, at his own ₹ per order
    for (let i = LV.length - 1; i >= 0; i--) if (o.ratio >= LV[i][1]) { o.lv = LV[i][0]; break; }
    if (o.need > 0 && (o.lv === 'g1' || o.lv === 'g2')) o.lv = 'y';      // rounding must never show green while an order is still missing
    const tl = TM().c5 != null ? Number(TM().c5) : null;      // the team line = the whole team's last 5 days (of the open view)
    if (tl != null && tl > 0) { o.team = tl; o.needT = Math.max(0, Math.ceil(tl * q / 100 - 1e-9) - n); o.needTRs = o.needT * ((a && a.ticket) || 2400); o.belowT = o.needT > 0; }
    return o;
  }

  function chip(o) {
    const main = o.why === 'off' ? 'off' : (o.why === 'early' ? '–' : p1(o.today)), sub = o.why === 'off' ? '' : (o.base != null ? p1(o.base) : 'new');
    const say = o.ratio != null ? 'today ' + p1(o.today) + '%, own line ' + p1(o.base) + '%' + (o.team != null ? ', team line ' + p1(o.team) + '% (' + (o.belowT ? 'below' : 'above') + ')' : '') : (o.why === 'off' ? 'not working today' : o.why === 'early' ? 'under ' + mq() + ' queries so far' : 'today ' + p1(o.today) + '%, no own line yet');
    // third line: orders still needed today — first to the own line, then (A) to today's TEAM AVERAGE; ✓ = already there. The collection and the 5-day team line are in the tap detail.
    const gA = (NOW.team != null && NOW.team > 0 && o.q >= mq() && o.why !== 'off') ? Math.max(0, Math.ceil(NOW.team * o.q / 100 - 1e-9) - o.n) : null;
    const third = (o.why === 'off' || o.why === 'early') ? '&nbsp;' : [o.ratio != null ? (o.need > 0 ? '+' + o.need : '✓') : '', gA == null ? '' : 'A' + (gA > 0 ? '+' + gA : '✓')].filter(Boolean).join(' · ') || '&nbsp;';
    return '<button type="button" class="dw-c dw-' + o.lv + (o.belowT ? ' dw-bt' : '') + (OPEN === Number(o.e.id) ? ' on' : '') + '" data-dw="' + Number(o.e.id) + '" title="' + esc(o.e.name) + ': ' + esc(say) + '" aria-label="' + esc(o.e.name) + ': ' + esc(say) + '">'
      + '<b>' + esc(nick(o.e.name)) + '</b><span><i>' + main + '</i>' + (sub ? '<small>' + sub + '</small>' : '') + '</span>'
      + '<u>' + third + '</u></button>';
  }

  function detail(o) {
    const e = o.e, a = o.a;
    let h = '<b>' + esc(e.name) + '</b>' + (a && a.watch ? ' · watch list #' + a.watch : '');
    if (o.why === 'off') return h + ' · not working today';
    const pc = (v) => (v == null ? '–' : p1(v) + '%'), tm = TM(), bs = BS(), nm = (id) => (id && NOW.names[id] ? nick(NOW.names[id]) : ''), D = MD[MODE];
    if (MODE !== 'a') h += ' · <span class="dw-ml ' + MODE + '">' + D.ico + ' ' + D.lab + '</span>';
    const own20 = a ? (a.c20 != null ? a.c20 : a.c30) : null;
    const ids = (l, one) => (Array.isArray(l) && l.length ? l : (one ? [one] : [])).map(nm).filter(Boolean).join(', '), b3t = NOW.bestNames.join(', '), b35 = ids(bs.ids5, bs.id5), b37 = ids(bs.ids7, bs.id7), b320 = ids(bs.ids20, bs.id20);      // the names of the best 3 (an older server answer names one)
    const row = (l, x, y, w, z, cls) => '<div class="' + cls + '">' + l + '</div><div class="' + cls + '">' + x + '</div><div class="' + cls + '">' + y + '</div><div class="' + cls + '">' + w + '</div><div class="' + cls + '">' + z + '</div>';
    // (+2) beside a figure = the orders still needed TODAY, from the queries held now, to stand on that figure; (✓) = already there
    const gap = (v) => (v == null || !(v > 0) || o.q < mq() ? 0 : Math.max(0, Math.ceil(v * o.q / 100 - 1e-9) - o.n));
    const nd = (v) => (v == null || !(v > 0) || o.q < mq() ? '' : ' <span class="dw-nd">(' + (gap(v) > 0 ? '+' + gap(v) : '✓') + ')</span>');
    // 🧮 owner (1 Dec 2026): beside each % the orders ÷ queries it comes from ("13/20"), so it reads clear-cut
    const oq = (n, q) => (n == null || !(Number(q) > 0) ? '' : ' <span class="dw-oq">' + Number(n).toLocaleString('en-IN') + '/' + Number(q).toLocaleString('en-IN') + '</span>');
    const cell = (v, n, q) => pc(v) + oq(n, q) + nd(v), tk = (a && a.ticket) || 2400, gT = gap(NOW.team);
    const o20 = a ? (a.c20 != null ? [a.o20, a.q20] : [a.o30, a.q30]) : [null, null];
    // 💰 the same table for collection (₹ a day): today's rupees against the own, the team's and the best 3's day; (+7.8k) = rupees still to collect today to reach that figure
    const k1 = (n) => { n = Number(n) || 0; return n >= 100000 ? (n / 100000).toFixed(1) + 'L' : n >= 1000 ? (n / 1000).toFixed(1) + 'k' : String(Math.round(n)); };
    const sToday = Number(o.s) || 0, gS = (v) => (v == null || !(v > 0) ? 0 : Math.max(0, Math.round(v - sToday)));
    const cS = (v) => (v == null || !(v > 0) ? '–' : k1(v) + ' <span class="dw-nd">(' + (gS(v) > 0 ? '+' + k1(gS(v)) : '✓') + ')</span>');
    const sb5 = ids(bs.sids5, 0), sb7 = ids(bs.sids7, 0), sb20 = ids(bs.sids20, 0), sbt = NOW.bestSNames.join(', ');
    const tbS = '<div class="dw-tb">' + row('💰 ' + (MODE === 'a' ? '' : D.lab + ' ') + '₹ a day', 'Today', 'Last 5 days', 'Last 7 days', 'Last 20 days', 'dw-th')
      + row(esc(nick(e.name)), k1(sToday), cS(a ? a.s5 : null), cS(a ? a.s7 : null), cS(a ? a.s20 : null), 'dw-me')
      + row('🥇 Top 3 avg', cS(NOW.bestS), cS(bs.s5), cS(bs.s7), cS(bs.s20), '')
      + row('👥 Team avg', cS(NOW.teamS), cS(tm.s5), cS(tm.s7), cS(tm.s20), '') + '</div>';
    h += '<div class="dw-2"><div><div class="dw-tb">' + row('🎯 ' + (MODE === 'a' ? 'Ratio' : D.lab + ' ratio') + ' %', 'Today', 'Last 5 days', 'Last 7 days', 'Last 20 days', 'dw-th')
      + row(esc(nick(e.name)), pc(o.today) + oq(o.n, o.q), cell(a ? a.c5 : null, a && a.o5, a && a.q5), cell(a ? a.c7 : null, a && a.o7, a && a.q7), cell(own20, o20[0], o20[1]), 'dw-me')
      + row('🥇 Top 3', cell(NOW.best, NOW.bestN, NOW.bestQ), cell(bs.c5, bs.bn5, bs.bq5), cell(bs.c7, bs.bn7, bs.bq7), cell(bs.c20, bs.bn20, bs.bq20), '')
      + row('👥 Team', cell(NOW.team, NOW.tn, NOW.tq), cell(tm.c5, tm.n5, tm.q5), cell(tm.c7, tm.n7, tm.q7), cell(tm.c20, tm.n20, tm.q20), '') + '</div></div><div>' + tbS + '</div></div>'
      + '<div style="opacity:.75">13/20 = ' + D.on + 's ÷ ' + D.qn + 'ies in that time, the % comes from them (Top 3 and Team = all their ' + D.on + 's ÷ all their ' + D.qn + 'ies) · ' + (o.q >= mq() ? '(+2) = orders still needed today, from the queries held now, to reach that ratio · ' : '') + '(+7.8k) = rupees still to collect today to reach that day · (✓) = already there</div>'
      + '<div style="opacity:.75">Today: ' + o.n + ' ' + D.on + (o.n === 1 ? '' : 's') + ' ÷ ' + o.q + ' ' + D.qn + (o.q === 1 ? 'y' : 'ies') + (a && a.d5 ? ' · own 5 days = last ' + a.d5 + ' working days' : '')
      + '</div>'
      + ((b3t || b35 || b37 || b320) ? '<div style="opacity:.75">Top 3' + (b3t ? ' · today (' + esc(b3t) + ')' : '') + (b35 ? ' · 5 days (' + esc(b35) + ')' : '') + (b37 ? ' · 7 days (' + esc(b37) + ')' : '') + (b320 ? ' · 20 days (' + esc(b320) + ')' : '') + '</div>' : '')
      + ((sbt || sb5 || sb7 || sb20) ? '<div style="opacity:.75">Top 3 collection' + (sbt ? ' · today (' + esc(sbt) + ')' : '') + (sb5 ? ' · 5 days (' + esc(sb5) + ')' : '') + (sb7 ? ' · 7 days (' + esc(sb7) + ')' : '') + (sb20 ? ' · 20 days (' + esc(sb20) + ')' : '') + '</div>' : '');
    if (o.why === 'early') h += '<div>Under ' + mq() + ' queries so far — too early to judge.</div>';
    else if (o.ratio != null) h += '<div>' + (o.need > 0 ? '<b>' + o.need + ' more ' + D.on + (o.need === 1 ? '' : 's') + ' (about ' + inr(o.needRs) + ' collection)</b> from the queries held now reach the own line. More queries without an order raise this number.' : 'On or above the own line.') + '</div>'
      + (NOW.team != null ? '<div>Team average today ' + p1(NOW.team) + '%: ' + (gT > 0 ? '<b>' + gT + ' more ' + D.on + (gT === 1 ? '' : 's') + ' (about ' + inr(gT * tk) + ')</b> reach it.' : 'on or above it.') + '</div>' : '')
      + (o.team != null ? '<div>Team line ' + p1(o.team) + '%: ' + (o.belowT ? 'still below it — <b>' + o.needT + ' more ' + D.on + (o.needT === 1 ? '' : 's') + ' (about ' + inr(o.needTRs) + ')</b> reach the team line.' : 'on or above it.') + '</div>' : '');
    h += '<div style="opacity:.75">' + (MODE === 'a' ? 'Sales' : D.lab + ' ₹') + ' today ' + inr(o.s) + (a && a.sales != null ? ' · average day ' + inr(a.sales) + ', ' + a.orders + ' ' + D.on + 's' : '') + (e.arrive ? ' · came in ' + esc(e.arrive) : '') + '</div>';
    return h;
  }

  function draw() {
    const bx = boxes(); if (!bx.length || !T) return;
    css(); const put = (h) => bx.forEach((b) => { b.innerHTML = h; });
    const segH = '<span class="dw-seg" role="group" aria-label="Which queries">' + ['a', 'q', 'c'].map((k) => '<button type="button" data-dwm="' + k + '" class="' + (MODE === k ? 'on' : '') + '" aria-pressed="' + (MODE === k) + '">' + MD[k].ico + ' ' + MD[k].lab + '</button>').join('') + '</span>';
    if (!A) { put('<div class="card dw"><div class="dw-h"><h2>🚦 Today vs own line</h2>' + segH + '<span class="dw-team">Loading…</span></div></div>'); return; }
    const order = { r2: 0, r1: 1, y: 2, g1: 3, g2: 4, n: 5 };
    const all = (T.emps_all || T.emps || []).filter((e) => !e.role_kind || e.role_kind === 'executive').map(judge).filter((o) => o.a0 || (Number(o.e.orders) || 0) > 0 || ((Number(o.e.queries) || 0) + (Number(o.e.cq) || 0)) > 0);      // the same people in every view      // sales executives only (a head or a helper has no selling line)
    const offs = all.filter((o) => o.why === 'off'), list = all.filter((o) => o.why !== 'off');
    const sortFn = (x, y) => (order[x.lv] - order[y.lv]) || ((x.ratio == null ? 1e9 : x.ratio) - (y.ratio == null ? 1e9 : y.ratio)) || (y.q - x.q) || String(x.e.name).localeCompare(String(y.e.name));
    const isW = (o) => o.a && o.a.watch > 0;
    const watch = list.filter(isW).sort(sortFn), rest = list.filter((o) => !isW(o)).sort(sortFn);
    const cnt = {}; list.forEach((o) => { cnt[o.lv] = (cnt[o.lv] || 0) + 1; });
    let tn = 0, tq = 0, needN = 0, needRs = 0, needT = 0, needTRs = 0, belowT = 0; list.forEach((o) => { tn += o.n; tq += o.q; needN += o.need; needRs += o.needRs; if (o.ratio != null && o.belowT) { belowT++; needT += o.needT; needTRs += o.needTRs; } });
    const tm = TM(), tToday = tq > 0 ? tn / tq * 100 : null, D = MD[MODE], noM = MODE !== 'a' && !A.team_m;
    NOW = { team: tToday, tn: tn, tq: tq, best: null, bestN: null, bestQ: null, bestNames: [], names: {}, teamS: null, bestS: null, bestSNames: [] }; all.forEach((o) => { NOW.names[o.e.id] = o.e.name; });
    const top3 = all.filter((o) => o.why !== 'off' && o.q >= 2 * mq() && o.today != null).sort((x, y) => (y.today - x.today) || (y.q - x.q)).slice(0, 3);      // today's best 3 need at least 20 queries each
    if (top3.length) { NOW.bestN = top3.reduce((x, o) => x + o.n, 0); NOW.bestQ = top3.reduce((x, o) => x + o.q, 0); NOW.best = NOW.bestQ > 0 ? NOW.bestN / NOW.bestQ * 100 : null; NOW.bestNames = top3.map((o) => nick(o.e.name)); }      // the three together: their orders ÷ their queries
    // 💰 collection today: the team's average per working person, and the best 3 so far
    const sl = (o) => Number(o.s) || 0; let sSum = 0; list.forEach((o) => { sSum += sl(o); }); NOW.teamS = list.length ? sSum / list.length : null;
    const topS = list.filter((o) => sl(o) > 0).sort((x, y) => sl(y) - sl(x)).slice(0, 3); NOW.bestS = null; NOW.bestSNames = [];
    if (topS.length) { NOW.bestS = topS.reduce((x, o) => x + sl(o), 0) / topS.length; NOW.bestSNames = topS.map((o) => nick(o.e.name)); }
    const sum = LV.map((l) => '<span title="' + l[2] + '"><i class="dw-dot dw-' + l[0] + '"></i>' + (cnt[l[0]] || 0) + '</span>').join('')
      + '<span title="under ' + mq() + ' queries so far, or no line yet"><i class="dw-dot dw-n"></i>' + (cnt.n || 0) + '</span>'
      + (tm.c5 != null ? '<span title="below the team line"><i class="dw-dot dw-n dw-bt"></i>' + belowT + ' below team</span>' : '')
      + (offs.length ? '<button type="button" class="dw-t" data-dwo="1">' + offs.length + ' off ' + (OFFS ? '▴' : '▾') + '</button>' : '')
      + '<button type="button" class="dw-t" data-dwt="1">' + (HIDE ? 'Show' : 'Hide') + '</button>';
    const open = OPEN ? all.find((o) => Number(o.e.id) === OPEN) : null;
    put('<div class="card dw"><div class="dw-h"><h2>🚦 Today vs own line</h2>' + segH
      + '<span class="dw-team">' + (MODE !== 'a' ? '<span class="dw-ml ' + MODE + '">' + D.lab + '</span>' : '') + 'Team today <b>' + (tToday != null ? p1(tToday) + '%' : '–') + '</b>' + (MODE !== 'a' && tq > 0 ? ' (' + tn + ' / ' + tq.toLocaleString('en-IN') + ')' : '') + ' · team line <b>' + (tm.c5 != null ? p1(tm.c5) + '%' : '–') + '</b>' + (needN > 0 ? ' · to own line <b>+' + needN + ' ≈ ' + kk(needRs) + '</b>' : '') + (needT > 0 ? ' · to team line <b>+' + needT + ' ≈ ' + kk(needTRs) + '</b>' : '') + '</span>'
      + '<div class="dw-sum">' + sum + '</div></div>'
      + (noM ? '<div class="dw-k">The ' + D.lab + ' figures of the past days are being counted — open again in a minute.</div>' : (MODE !== 'a' && A.partial ? '<div class="dw-k">' + D.lab + ' ₹ of some older days is still being counted (a few minutes) — the ratios are complete.</div>' : ''))
      + (HIDE ? '' : (watch.length ? '<div class="dw-g">👀 Watch list <small>· lowest 20 of the last 30 days' + (MODE !== 'a' ? ' in ' + D.lab : '') + '</small></div><div class="dw-grid">' + watch.map(chip).join('') + '</div>' : '')
        + (rest.length ? '<div class="dw-g">Everyone else</div><div class="dw-grid">' + rest.map(chip).join('') + '</div>' : '')
        + (OFFS && offs.length ? '<div class="dw-g">Not working today</div><div class="dw-grid">' + offs.sort(sortFn).map(chip).join('') + '</div>' : '')
        + (!list.length ? '<div class="empty">Nobody is working yet.</div>' : '')
        + (open ? '<div class="dw-d">' + detail(open) + '</div>' : '')
        + '<div class="dw-k"><b>Big</b> = today: ' + D.qw + ', %. <b>Small</b> = own last 5 working days' + (MODE !== 'a' ? ' (' + D.lab + ')' : '') + '. <b>Colour</b> = against the own line (green above, red below, dark red under half). <b>Stripes</b> = below the team line. Third line = orders still needed today: <b>+2</b> to reach the own line, <b>A+3</b> to reach today\'s team average, ✓ = already there. Tap a name.</div>')
      + '</div>');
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
    const mb = cl('[data-dwm]'); if (mb) { const m = mb.dataset.dwm; if (m === MODE || !MD[m]) return; MODE = m; try { localStorage.setItem('dw_mode', m); } catch (e) { } draw(); return; }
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
})();
