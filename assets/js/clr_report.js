/* clr_report.js — 🚨 "Stock clearance — hour by hour" on the Orders page, right under "Where the orders came from" (owner, 30 Nov 2026:
   "every hour a report: how many customers got the stock clearance message, how many of each salesperson's customers, how many replied, how many orders").
   Numbers from wa.clr_report (read-only, admin). Refreshes by itself every 5 minutes while the page is open. */
(function () {
  if (window.__clrRep) return; window.__clrRep = 1;
  const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const fmt = (n) => Number(n || 0).toLocaleString('en-IN'), rs = (n) => '₹' + fmt(Math.round(n || 0));
  const pct = (a, b) => (b > 0 ? (Math.round((1000 * a) / b) / 10) + '%' : '—');
  const S = { mode: 'today', data: null, loading: false, err: '', denied: false, today: '', sec: { emp: true, hour: true, mod: false } };
  const box = document.createElement('div'); box.id = 'clrRepCard'; box.className = 'stat-card'; box.style.cssText = 'grid-column:1 / -1;width:100%;box-sizing:border-box;min-width:0;text-align:left;padding:16px 18px';
  const css = document.createElement('style');
  css.textContent = '#clrRepCard table{border-collapse:collapse;width:100%;font-size:13.5px;font-variant-numeric:tabular-nums}#clrRepCard th{text-align:left;color:var(--muted,#64748b);font-size:11px;text-transform:uppercase;letter-spacing:.03em;padding:5px 7px;border-bottom:1px solid var(--line,#e2e8f0);white-space:nowrap}#clrRepCard td{padding:7px 8px;border-bottom:1px solid var(--line,#e2e8f0)}#clrRepCard .n{text-align:right;white-space:nowrap}#clrRepCard .crc{overflow-x:auto}#clrRepCard .crb{border:1px solid var(--line,#e2e8f0);border-radius:999px;padding:3px 11px;font-size:12px;background:none;cursor:pointer;color:inherit}#clrRepCard .crb.on{background:#b42318;color:#fff;border-color:#b42318}#clrRepCard .crn{color:var(--muted,#64748b);font-size:12.5px}#clrRepCard .crk{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:8px;margin-top:10px}#clrRepCard .crk div{border:1px solid var(--line,#e2e8f0);border-radius:10px;padding:8px 10px}#clrRepCard .crk b{display:block;font-size:20px}#clrRepCard .crk span{font-size:12px;color:var(--muted,#64748b)}#clrRepCard tr.tot td{font-weight:700;background:var(--soft,#f8fafc)}#clrRepCard .crs{margin-top:12px;border:1px solid var(--line,#e2e8f0);border-radius:10px}#clrRepCard .crs>button{display:flex;width:100%;justify-content:space-between;align-items:center;background:none;border:0;padding:10px 12px;font:inherit;font-weight:700;cursor:pointer;color:inherit}#clrRepCard .crs>div{padding:0 10px 10px}';
  const hourLab = (h) => { const t = new Date(String(h).replace(' ', 'T')); if (isNaN(t)) return esc(h); const a = t.toLocaleTimeString('en-IN', { hour: 'numeric', hour12: true }); const b = new Date(t.getTime() + 3600000).toLocaleTimeString('en-IN', { hour: 'numeric', hour12: true }); return a + ' – ' + b; };
  const row = (lab, x, cls) => '<tr' + (cls ? ' class="' + cls + '"' : '') + '><td>' + lab + '</td><td class="n">' + fmt(x.cust) + '</td><td class="n">' + fmt(x.reached) + '</td><td class="n">' + fmt(x.read) + '</td><td class="n">' + fmt(x.replied) + ' <span class="crn">' + pct(x.replied, x.reached) + '</span></td><td class="n">' + fmt(x.interested) + '</td><td class="n">' + fmt(x.stop) + '</td><td class="n"><b>' + fmt(x.orders) + '</b></td><td class="n">' + rs(x.rs) + '</td></tr>';
  const head = (first) => '<tr><th>' + first + '</th><th class="n">Sent to</th><th class="n">Reached</th><th class="n">Read</th><th class="n">Replied</th><th class="n">Want to order</th><th class="n">Stop / not now</th><th class="n">Orders</th><th class="n">₹</th></tr>';
  const sec = (key, title, inner) => '<div class="crs"><button type="button" data-crs="' + key + '"><span>' + title + '</span><span>' + (S.sec[key] ? '▾' : '▸') + '</span></button>' + (S.sec[key] ? '<div>' + inner + '</div>' : '') + '</div>';
  function draw() {
    const chips = [['today', 'Today'], ['yesterday', 'Yesterday']].map(([k, l]) => '<button type="button" class="crb' + (S.mode === k ? ' on' : '') + '" data-crm="' + k + '">' + l + '</button>').join(' ');
    let h = '<div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;justify-content:space-between"><div class="label" style="margin:0"><span>🚨 Stock clearance — hour by hour</span></div><div>' + chips + ' <button type="button" class="crb" data-crr="1" title="Count again now">↻</button></div></div>';
    if (S.loading && !S.data) { box.innerHTML = h + '<div class="crn" style="margin-top:8px">Counting every clearance message of the day, the replies and the orders… (the first time takes up to a minute)</div>'; return; }
    if (S.err) { box.innerHTML = h + '<div class="crn" style="margin-top:8px">Could not load: ' + esc(S.err) + '</div>'; return; }
    const d = S.data; if (!d) { box.innerHTML = h; return; }
    const T = d.tot || {};
    const wl = (x) => { const t = new Date(String(x).replace(' ', 'T')); return isNaN(t) ? esc(x) : t.toLocaleDateString('en-IN', { day: 'numeric', month: 'short' }) + ' ' + t.toLocaleTimeString('en-IN', { hour: 'numeric', minute: '2-digit', hour12: true }); };
    if (d.from && d.to) h += '<div class="crn" style="margin-top:4px">Sales day <b>' + wl(d.from) + '</b> → <b>' + wl(d.to) + '</b> · counted at ' + esc(String(d.at || '').slice(11, 16)) + (S.loading ? ' · counting again…' : '') + '</div>';
    if (!T.cust) { box.innerHTML = h + '<div class="crn" style="margin-top:8px">No stock clearance message went on this day.</div>'; return; }
    h += '<div class="crk">' + [['Customers sent to', fmt(T.cust)], ['Reached (not failed)', fmt(T.reached)], ['Read', fmt(T.read)], ['Replied', fmt(T.replied) + ' · ' + pct(T.replied, T.reached)], ['Want to order', fmt(T.interested)], ['Orders', fmt(T.orders) + ' · ' + rs(T.rs)]].map(([l, v]) => '<div><b>' + v + '</b><span>' + l + '</span></div>').join('') + '</div>';
    const E = d.emps || []; if (E.length) h += sec('emp', 'By salesperson (who holds the customer\'s chat) · ' + fmt(E.length), '<div class="crc"><table>' + head('Salesperson') + E.map((x) => row(esc(x.name), x)).join('') + row('Total', T, 'tot') + '</table></div>');
    const H = d.hours || []; if (H.length) h += sec('hour', 'Hour by hour (sent by the hour of the first message; replies and orders by their own hour)', '<div class="crc"><table>' + head('Hour') + H.map((x) => row(hourLab(x.h), x)).join('') + row('Total', T, 'tot') + '</table></div>');
    const M = d.mods || []; let mi = M.length ? '<div class="crc"><table>' + head('Sent by') + M.map((x) => row(esc(x.name || '—'), x)).join('') + '</table></div>' : '';
    const R = d.replies || []; if (R.length) mi += '<div style="margin-top:10px;font-weight:700">Commonest first replies</div><div class="crc"><table><tr><th>Reply</th><th class="n">Customers</th></tr>' + R.map((x) => '<tr><td>' + esc(x.t) + '</td><td class="n">' + fmt(x.n) + '</td></tr>').join('') + '</table></div>';
    if (mi) h += sec('mod', 'By module, and the commonest replies', mi);
    h += '<div class="crn" style="margin-top:8px">Reached = the message did not fail at Meta. Replied = the customer\'s first message after the clearance message (% of reached). Want to order = he tapped / wrote "Haan, order karo", "Order Now", "I want to order". Orders = website + panel orders of these customers after their first clearance message. The salesperson is the one who holds the chat now.</div>';
    box.innerHTML = h;
  }
  async function load(fresh) {
    if (S.loading || S.denied || typeof api === 'undefined' || !api.get) return; S.loading = true; S.err = ''; draw();
    try { const p = {}; if (S.mode === 'yesterday' && S.today) { const t = new Date(S.today + 'T12:00:00'); t.setDate(t.getDate() - 1); p.day = t.toISOString().slice(0, 10); } if (fresh) p.fresh = 1;
      const d = await api.get('wa.clr_report', p); S.data = d; if (d && d.today) S.today = d.today; }
    catch (e) { const m = String((e && e.message) || e); if (/owner|admin|403/i.test(m)) { S.denied = true; box.remove(); S.loading = false; return; } S.err = m; }
    S.loading = false; draw();
  }
  box.addEventListener('click', (ev) => { const b = ev.target.closest('[data-crm],[data-crr],[data-crs]'); if (!b) return;
    if (b.dataset.crs) { S.sec[b.dataset.crs] = !S.sec[b.dataset.crs]; draw(); return; }
    if (b.dataset.crm) { if (b.dataset.crm === 'yesterday' && !S.today) return; S.mode = b.dataset.crm; S.data = null; load(false); } else if (b.dataset.crr) load(true); });
  function place() { if (S.denied) return; const after = document.getElementById('ordSrcCard') || (document.querySelector('.oh-card') && (document.querySelector('.oh-card').closest('.oh-row') || document.querySelector('.oh-card'))); if (!after || !after.parentNode) return;
    if (box.parentNode === after.parentNode && box.previousElementSibling === after) return; if (!css.parentNode) document.head.appendChild(css); after.parentNode.insertBefore(box, after.nextSibling); if (!S.data && !S.loading) { draw(); load(false); } }
  setInterval(place, 1500); setInterval(() => { if (document.contains(box) && S.mode === 'today' && !document.hidden) load(false); }, 300000);
})();
