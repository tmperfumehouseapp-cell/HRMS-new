/**
 * 📉 Team-average cut — one card on the Commission Rules page (layout.js loads this file there). Owner, 2 Dec 2026.
 * After every other rule, a salesperson's day commission is cut when he is behind the TEAM's day: orders (at the team's conversion) and ticket (₹ per order).
 * Settings: budget.cm_tc_get / budget.cm_tc_save. Day report (also a preview while the rule is off): budget.cm_tc_day. Server: empmanagment/team_cut.php.
 */
(function () {
  if (window.__teamCutLoaded) return;
  window.__teamCutLoaded = true;
  const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const f = (n) => Math.round(Number(n) || 0).toLocaleString('en-IN');
  const css = `
#tcc{margin-top:20px;background:#fff;border:1px solid var(--line);border-radius:var(--radius,18px);padding:18px 22px 20px}
#tcc h3{margin:0 0 4px;font-size:17px}#tcc .sub{font-size:12.5px;color:var(--muted);line-height:1.5;margin:0 0 12px;max-width:900px}
#tcc .row{display:flex;flex-wrap:wrap;gap:10px 18px;align-items:center;margin:8px 0}#tcc label{font-size:13px}
#tcc input[type=number],#tcc input[type=date]{font:inherit;padding:5px 8px;border:1px solid var(--line);border-radius:8px;width:92px}
#tcc .box{border:1px solid #e6e9ee;border-radius:14px;background:#fafbfc;padding:12px 14px;margin:10px 0}
#tcc table{border-collapse:collapse;font-size:12.5px;width:auto}#tcc td,#tcc th{padding:4px 8px;border-bottom:1px solid #eef0f3;text-align:right;white-space:nowrap}#tcc th{background:#f6f7f9}
#tcc td.l,#tcc th.l{text-align:left}#tcc .scroll{overflow-x:auto;max-width:100%}
#tcc .btn2{border:1px solid var(--line);background:#fff;border-radius:999px;padding:6px 14px;font-weight:700;cursor:pointer;font-size:12.5px;min-height:0}
#tcc .go{background:#111827;color:#fff;border-color:#111827}#tcc .msg{font-size:12.5px;margin-top:6px}#tcc .bad{color:#b91c1c}#tcc .ok{color:#047857}
#tcc .on{color:#047857;font-weight:800}#tcc .off{color:#6b7280;font-weight:800}#tcc .cut{color:#b91c1c;font-weight:700}`;
  const st = document.createElement('style'); st.textContent = css; document.head.appendChild(st);
  const mount = document.querySelector('.content') || document.querySelector('.main') || document.body;
  const root = document.createElement('div'); root.id = 'tcc'; mount.appendChild(root);
  let C = null, MSG = '', BAD = false, REP = null, BUSY = false;
  const bizToday = () => { const n = new Date(Date.now() + (330 + new Date().getTimezoneOffset()) * 6e4); if (n.getHours() < 10) n.setDate(n.getDate() - 1); return n.getFullYear() + '-' + String(n.getMonth() + 1).padStart(2, '0') + '-' + String(n.getDate()).padStart(2, '0'); };
  let DAY = (() => { const d = new Date(bizToday() + 'T12:00:00'); d.setDate(d.getDate() - 1); return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); })();

  const stepRows = (k, a, b) => (C[k] || []).map((s, i) => `<tr><td class="l">${a} <input type="number" step="0.01" data-s="${k}|${i}|0" value="${esc(s[0])}"> ${b}</td><td class="l">→ cut <input type="number" step="0.5" min="0" max="100" data-s="${k}|${i}|1" value="${esc(s[1])}"> %</td><td><button type="button" class="btn2" data-rm="${k}|${i}">✕</button></td></tr>`).join('');
  function draw() {
    if (!C) { root.innerHTML = '<h3>📉 Team-average cut</h3><div class="sub">Loading…</div>'; return; }
    const tot = REP && REP.total ? REP.total : null;
    root.innerHTML = `<h3>📉 Team-average cut <span class="${C.on ? 'on' : 'off'}">${C.on ? '● ON from ' + esc(C.from) : '● OFF'}</span></h3>
      <div class="sub">After every other rule (chart, offers, code rule, ticket bonus, typed by hand), a salesperson's <b>whole-day</b> commission (10 AM to 10 AM) is cut when he is behind the team's day.
      <b>A. Orders:</b> orders needed = his queries × the team's conversion that day (team orders ÷ team queries, the "Team today" of Sales → Live → Blocks); behind = needed − made; a fraction of the "count from" point or more counts as the next order (1.4 → 2).
      <b>B. Ticket:</b> his ticket (sales ÷ orders, big orders and Myntra / Amazon / Flipkart left out) against the team's ticket counted the same way. A and B add up, never above 100% (100% = no commission that day).
      The cut follows codes added late: today and the 3 days before are worked out again every 10 minutes.</div>
      <div class="row"><label><input type="checkbox" id="tcOn" ${C.on ? 'checked' : ''}> <b>Cut is ON</b></label><label>from the business day <input type="date" id="tcFrom" value="${esc(C.from)}"></label></div>
      <div class="box"><b>A. Orders behind the team</b>
        <div class="row"><label>Judged from <input type="number" id="tcMinq" min="0" value="${esc(C.minq)}"> queries a day</label><label>A fraction from <input type="number" id="tcRound" step="0.05" min="0.05" max="1" value="${esc(C.round)}"> counts as the next order</label></div>
        <table><tbody>${stepRows('steps', 'Behind', 'orders or more')}</tbody></table><button type="button" class="btn2" data-add="steps" style="margin-top:6px">+ step</button></div>
      <div class="box"><b>B. Ticket below the team</b> <label style="margin-left:10px"><input type="checkbox" id="tcTk" ${C.tk_on ? 'checked' : ''}> on</label>
        <div class="row"><label>Judged from <input type="number" id="tcTkMin" min="1" value="${esc(C.tk_min)}"> orders a day</label><label>Orders above ₹ <input type="number" id="tcBig" min="0" value="${esc(C.tk_big)}"> are left out</label></div>
        <table><tbody>${stepRows('tk_steps', 'More than ₹', 'below the team')}</tbody></table><button type="button" class="btn2" data-add="tk_steps" style="margin-top:6px">+ step</button>
        <div class="sub" style="margin-top:6px">Up to the first step (₹${esc((C.tk_steps[0] || [0])[0])}) below the team = no cut.</div></div>
      <div class="row"><button type="button" class="btn2 go" id="tcSave">Save</button><button type="button" class="btn2" id="tcDef">Back to the owner's rule</button></div>
      <div class="msg ${BAD ? 'bad' : 'ok'}">${esc(MSG)}</div>
      <div class="box"><b>One day, person by person</b> ${C.on ? '' : '<span class="off">(preview: the cut is OFF, nothing is taken)</span>'}
        <div class="row"><input type="date" id="tcDay" value="${esc(DAY)}"><button type="button" class="btn2 go" id="tcShow">${BUSY ? 'Working it out… (up to a minute)' : 'Show'}</button></div>
        ${REP && REP.error ? '<div class="bad">' + esc(REP.error) + '</div>' : ''}
        ${tot ? `<div class="row" style="font-size:13px">Team that day: <b>${esc(REP.rate)}%</b> (orders ÷ queries) · team ticket <b>₹${f(REP.team_ticket)}</b> · commission <b>₹${f(tot.commission)}</b> · cut <b class="cut">₹${f(tot.cut)}</b> · pays <b>₹${f(tot.pays)}</b> · ${tot.n_cut} people cut${tot.n_zero ? ' · ' + tot.n_zero + ' at 0' : ''}</div>
        <div class="scroll"><table><thead><tr><th class="l">Person</th><th>Queries</th><th>Orders</th><th>Needed</th><th>Behind (counted)</th><th>A %</th><th>Ticket</th><th>Below team</th><th>B %</th><th>Cut %</th><th>Commission</th><th>Cut</th><th>Pays</th></tr></thead><tbody>
        ${REP.people.map((p) => `<tr><td class="l">${esc(p.name)}</td><td>${f(p.q)}</td><td>${f(p.n)}</td><td>${p.need}</td><td>${p.behind > 0 ? p.behind + ' (' + p.cnt + ')' : '-'}</td><td>${p.c1 || '-'}</td><td>${p.ticket ? f(p.ticket) : '-'}</td><td>${p.gap > 0 ? f(p.gap) : '-'}</td><td>${p.c2 || '-'}</td><td class="${p.pct ? 'cut' : ''}">${p.pct || '-'}</td><td>${f(p.commission)}</td><td class="${p.cut ? 'cut' : ''}">${p.cut ? f(p.cut) : '-'}</td><td><b>${f(p.pays)}</b></td></tr>`).join('')}
        </tbody></table></div>` : ''}</div>`;
  }
  const read = () => {
    const v = (id) => document.getElementById(id);
    C.on = v('tcOn').checked ? 1 : 0; C.from = v('tcFrom').value; C.minq = Number(v('tcMinq').value); C.round = Number(v('tcRound').value);
    C.tk_on = v('tcTk').checked ? 1 : 0; C.tk_min = Number(v('tcTkMin').value); C.tk_big = Number(v('tcBig').value);
    root.querySelectorAll('[data-s]').forEach((el) => { const [k, i, j] = el.dataset.s.split('|'); if (C[k][i]) C[k][i][j] = Number(el.value); });
  };
  async function load() { try { const r = await api.get('budget.cm_tc_get'); C = r.cfg; C.__def = r.default; } catch (e) { root.innerHTML = '<h3>📉 Team-average cut</h3><div class="sub bad">' + esc(e.message || 'Could not load.') + '</div>'; return; } draw(); }
  root.addEventListener('click', async (e) => {
    const b = e.target.closest('button'); if (!b || !C) return;
    if (b.dataset.add) { read(); const L = C[b.dataset.add], last = L[L.length - 1] || [0, 0]; L.push([Number(last[0]) + (b.dataset.add === 'steps' ? 1 : 100), Math.min(100, Number(last[1]) + 10)]); draw(); return; }
    if (b.dataset.rm) { read(); const [k, i] = b.dataset.rm.split('|'); C[k].splice(Number(i), 1); draw(); return; }
    if (b.id === 'tcDef') { const d = C.__def; read(); C.steps = d.steps; C.tk_steps = d.tk_steps; C.minq = d.minq; C.round = d.round; C.tk_min = d.tk_min; C.tk_big = d.tk_big; MSG = 'The owner\'s rule is filled in. Press Save to keep it.'; BAD = false; draw(); return; }
    if (b.id === 'tcSave') { read(); const def = C.__def; delete C.__def; try { const r = await api.post('budget.cm_tc_save', { cfg: C }); C = r.cfg; MSG = r.message || 'Saved.'; BAD = false; } catch (x) { MSG = x.message || 'Could not save.'; BAD = true; } C.__def = def; draw(); return; }
    if (b.id === 'tcShow') { read(); DAY = document.getElementById('tcDay').value || DAY; BUSY = true; draw(); try { REP = await api.get('budget.cm_tc_day', { day: DAY }); } catch (x) { REP = { error: x.message || 'Could not work the day out.' }; } BUSY = false; draw(); }
  });
  draw(); load();
})();
