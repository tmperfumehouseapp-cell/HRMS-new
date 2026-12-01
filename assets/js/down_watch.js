// 🚦 Down watch (Sales → Live → Queries, on top): one small chip per salesperson — TODAY's sales against his OWN average for this time of the day.
// Dark red = far below his average, green = at or above it. The lowest 20 of the last 30 days sit first (the watch list), 10 chips in a line.
// Today's numbers come from the page (ct.tower, every 2 minutes); the averages come from dw.board (empmanagment/down_watch.php). Read-only.
(function () {
  'use strict';
  const BOX = 'dwBox';
  const LV = [   // from the worst to the best: [key, lowest %, label]
    ['r2', 0, 'Far below (under 50%)'], ['r1', 50, 'Below (50–69%)'], ['y', 70, 'A little below (70–89%)'], ['g1', 90, 'On his average (90–109%)'], ['g2', 110, 'Above (110% +)'],
  ];
  let A = null, T = null, BUSY = false, OPEN = 0, HIDE = false;
  try { HIDE = localStorage.getItem('dw_hide') === '1'; } catch (e) { }
  const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const inr = (n) => '₹' + Math.round(Number(n) || 0).toLocaleString('en-IN');
  const short = (n) => { n = Number(n) || 0; return n >= 100000 ? '₹' + (n / 100000).toFixed(1) + 'L' : n >= 1000 ? '₹' + (n / 1000).toFixed(n >= 10000 ? 0 : 1) + 'k' : '₹' + Math.round(n); };
  const nick = (name) => { const p = String(name || '').trim().split(/\s+/); return p.length > 1 ? p[0] + ' ' + p[p.length - 1].charAt(0) : (p[0] || ''); };

  function css() {
    if (document.getElementById('dwCss')) return;
    const s = document.createElement('style'); s.id = 'dwCss';
    s.textContent = '.dw{margin-bottom:14px}.dw-sub{font-size:12px;opacity:.75;margin-top:2px;line-height:1.4}.dw-h{display:flex;flex-wrap:wrap;gap:6px 12px;align-items:center;justify-content:space-between}.dw-h h2{margin:0}'
      + '.dw-sum{display:flex;flex-wrap:wrap;gap:6px;font-size:12px;font-weight:700}.dw-sum span{display:inline-flex;align-items:center;gap:5px;padding:3px 8px;border-radius:999px;background:rgba(127,127,127,.12)}'
      + '.dw-dot{width:10px;height:10px;border-radius:3px;flex:none}'
      + '.dw-g{font-size:12px;font-weight:800;margin:10px 0 5px}.dw-g small{font-weight:600;opacity:.7}'
      + '.dw-grid{display:grid;grid-template-columns:repeat(10,minmax(0,1fr));gap:5px}'
      + '@media (max-width:900px){.dw-grid{grid-template-columns:repeat(5,minmax(0,1fr))}}'
      + '.dw-c{font:inherit;border:0;border-radius:8px;padding:5px 4px;text-align:center;cursor:pointer;min-width:0;line-height:1.15;display:flex;flex-direction:column;gap:1px}'
      + '.dw-c b{display:block;font-size:11px;font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.dw-c i{display:block;font-style:normal;font-size:15px;font-weight:800;font-variant-numeric:tabular-nums}'
      + '.dw-c small{display:block;font-size:10px;opacity:.9;font-variant-numeric:tabular-nums;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}'
      + '.dw-c.on{outline:3px solid #2563eb;outline-offset:1px}.dw-c:focus-visible{outline:3px solid #2563eb;outline-offset:1px}'
      + '.dw-r2{background:#7f1d1d;color:#fff}.dw-r1{background:#dc2626;color:#fff}.dw-y{background:#fbbf24;color:#3b2a00}.dw-g1{background:#4ade80;color:#052e16}.dw-g2{background:#15803d;color:#fff}'
      + '.dw-n{background:rgba(127,127,127,.18);color:inherit}'
      + '.dw-d{margin-top:8px;padding:9px 11px;border-radius:10px;background:rgba(127,127,127,.1);font-size:13px;line-height:1.5}.dw-d b{font-weight:800}.dw-tb{display:grid;grid-template-columns:auto auto 1fr;gap:2px 14px;margin:5px 0;font-variant-numeric:tabular-nums}.dw-tb>div{min-width:0}.dw-th{font-weight:800}'
      + '.dw-t{font:inherit;font-size:12px;font-weight:700;border:1px solid rgba(127,127,127,.4);background:transparent;color:inherit;border-radius:999px;padding:3px 10px;cursor:pointer}';
    document.head.appendChild(s);
  }

  // One person today against his own average. ratio = today's sales ÷ what he normally has by this time (null = cannot be judged yet).
  function judge(e, exp) {
    const a = A && A.people ? A.people[e.id] : null, sales = Number(e.sales) || 0;
    const o = { e: e, a: a, sales: sales, lv: 'n', ratio: null, why: '', expNow: 0 };
    if (e.working === false) { o.why = 'off'; return o; }
    if (!a || a.days < 5 || !(a.sales > 0)) { o.why = 'new'; return o; }
    const pct = typeof e.exp_arr === 'number' ? e.exp_arr : exp;      // counted from the time he came in
    o.expNow = a.sales * pct / 100;
    const floor = Math.max(1500, (a.ticket || 2400) * 0.6);      // about one order
    if (o.expNow < floor && sales < floor) { o.why = 'early'; return o; }      // he normally has under one order by now, and has none yet: too early to judge
    o.ratio = Math.round(sales / Math.max(o.expNow, floor) * 100);      // already selling before his usual time counts as ahead, never as "not judged"
    for (let i = LV.length - 1; i >= 0; i--) if (o.ratio >= LV[i][1]) { o.lv = LV[i][0]; break; }
    return o;
  }

  function chip(o) {
    const main = o.ratio != null ? o.ratio + '%' : (o.why === 'off' ? 'off' : o.why === 'new' ? 'new' : '–');
    const sub = o.why === 'off' ? '' : short(o.sales) + (o.expNow > 0 ? '/' + short(o.expNow).slice(1) : '');      // today's ₹ / the ₹ he normally has by now
    const say = o.ratio != null ? o.ratio + '% of his average for this time' : (o.why === 'off' ? 'not working today' : o.why === 'new' ? 'no average yet' : 'too early to judge');
    return '<button type="button" class="dw-c dw-' + o.lv + (OPEN === Number(o.e.id) ? ' on' : '') + '" data-dw="' + Number(o.e.id) + '" title="' + esc(o.e.name) + ': ' + esc(say) + '" aria-label="' + esc(o.e.name) + ': ' + esc(say) + '">'
      + '<b>' + esc(nick(o.e.name)) + '</b><i>' + main + '</i><small>' + (sub || '&nbsp;') + '</small></button>';
  }

  function detail(o) {
    const e = o.e, a = o.a;
    const head = '<b>' + esc(e.name) + '</b>' + (a && a.watch ? ' · watch list #' + a.watch : '');
    if (o.why === 'off') return head + '<div>Not working today.</div>';
    if (!a || o.why === 'new') return head + '<div>No average yet (fewer than 5 worked days in the last 30). Today: ' + inr(o.sales) + ' · ' + (Number(e.orders) || 0) + ' orders.</div>';
    const cv = e.conv != null ? e.conv + '%' : '—', verdict = o.ratio != null ? '<b>' + o.ratio + '%</b> of his own average for this time of the day' : 'Too early to judge (he normally has under one order by now)';
    const row = (l, x, y, hd) => '<div' + (hd ? ' class="dw-th"' : '') + '>' + l + '</div><div' + (hd ? ' class="dw-th"' : '') + '>' + x + '</div><div' + (hd ? ' class="dw-th"' : '') + '>' + y + '</div>';
    return head + '<div>' + verdict + '</div><div class="dw-tb">'
      + row('', 'Today', 'His average', true)
      + row('Sales by now', inr(o.sales), inr(o.expNow) + ' <span style="opacity:.7">(day ' + inr(a.sales) + ')</span>')
      + row('Orders', (Number(e.orders) || 0), a.orders + ' a day')
      + row('Query orders ÷ queries', (Number(e.qo) || 0) + ' / ' + (Number(e.queries) || 0) + ' = ' + cv, a.conv != null ? a.conv + '%' : '—')
      + row('₹ per order', Number(e.orders) > 0 ? inr(o.sales / Number(e.orders)) : '—', a.ticket ? inr(a.ticket) : '—') + '</div>'
      + '<div style="opacity:.7">Average = his ' + a.days + ' worked days between ' + esc(A.window[0]) + ' and ' + esc(A.window[1]) + '.' + (e.arrive ? ' Came in at ' + esc(e.arrive) + ', so the pace is counted from then.' : '') + '</div>';
  }

  function draw() {
    const box = document.getElementById(BOX); if (!box || !T) return;
    css();
    if (!A) { box.innerHTML = '<div class="card dw"><div class="card-head"><div><h2>🚦 Today vs own average</h2><div class="dw-sub">Loading the averages…</div></div></div></div>'; return; }
    const exp = Number(A.exp) || 0, order = { r2: 0, r1: 1, y: 2, g1: 3, g2: 4, n: 5 };
    const list = (T.emps_all || T.emps || []).filter((e) => !e.role_kind || e.role_kind === 'executive').map((e) => judge(e, exp)).filter((o) => o.a || o.sales > 0);      // sales executives only (a head or a helper has no selling average)
    const sortFn = (x, y) => (order[x.lv] - order[y.lv]) || ((x.ratio == null ? 1e9 : x.ratio) - (y.ratio == null ? 1e9 : y.ratio)) || String(x.e.name).localeCompare(String(y.e.name));
    const watch = list.filter((o) => o.a && o.a.watch > 0).sort(sortFn), rest = list.filter((o) => !(o.a && o.a.watch > 0)).sort(sortFn);
    const cnt = {}; list.forEach((o) => { cnt[o.lv] = (cnt[o.lv] || 0) + 1; });
    const sum = LV.map((l) => '<span><i class="dw-dot dw-' + l[0] + '"></i>' + (cnt[l[0]] || 0) + ' ' + l[2] + '</span>').join('') + (cnt.n ? '<span><i class="dw-dot dw-n"></i>' + cnt.n + ' not judged</span>' : '');
    const open = OPEN ? list.find((o) => Number(o.e.id) === OPEN) : null;
    const isToday = T.day === T.today;
    box.innerHTML = '<div class="card dw"><div class="card-head dw-h"><div><h2>🚦 Today vs own average</h2>'
      + '<div class="dw-sub">' + (isToday ? 'Sales so far ÷ what each person normally has by this time (' + exp + '% of a day is normally done by now).' : 'The whole day of ' + esc(T.day) + ' ÷ each person\'s average day.') + ' Average = the last 30 sales days. Tap a name for the numbers.</div></div>'
      + '<button type="button" class="dw-t" data-dwt="1">' + (HIDE ? 'Show' : 'Hide') + '</button></div>'
      + '<div class="dw-sum">' + sum + '</div>'
      + (HIDE ? '' : (watch.length ? '<div class="dw-g">👀 Watch list <small>· the lowest ' + watch.length + ' of the last 30 days · worst today first</small></div><div class="dw-grid">' + watch.map(chip).join('') + '</div>' : '')
        + (rest.length ? '<div class="dw-g">Everyone else <small>· worst today first</small></div><div class="dw-grid">' + rest.map(chip).join('') + '</div>' : '')
        + (!list.length ? '<div class="empty">No salesperson to show yet.</div>' : '')
        + (open ? '<div class="dw-d" id="dwDet">' + detail(open) + '</div>' : ''))
      + '</div>';
  }

  async function load() {
    if (BUSY || !T || typeof api === 'undefined') return; BUSY = true;
    try { const r = await api.get('dw.board', { date: T.day }); if (r && r.people) { A = r; draw(); } }
    catch (e) { if (!A) { const box = document.getElementById(BOX); if (box) box.innerHTML = ''; } }      // the old page (before the server file is there) simply shows nothing
    finally { BUSY = false; }
  }

  document.addEventListener('click', (ev) => {
    const t = ev.target.closest && ev.target.closest('[data-dwt]');
    if (t) { HIDE = !HIDE; try { localStorage.setItem('dw_hide', HIDE ? '1' : '0'); } catch (e) { } draw(); return; }
    const c = ev.target.closest && ev.target.closest('[data-dw]'); if (!c) return;
    const id = Number(c.dataset.dw); OPEN = OPEN === id ? 0 : id; draw();
    const d = document.getElementById('dwDet'); if (d && d.scrollIntoView) d.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
  });

  // called by the Sales page every time the live numbers arrive (ct.tower)
  window.dwRender = function (tower) {
    if (!tower || !tower.emps) return;
    if (A && A.day !== tower.day) A = null;
    T = tower; draw(); load();
  };
  window.dwTest = { judge: (e, exp, avg) => { A = avg; return judge(e, exp); }, LV: LV };      // for the checks
})();
